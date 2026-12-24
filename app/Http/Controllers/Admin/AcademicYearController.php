<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin;

use App\Actions\Roster\DeactivateStudents;
use App\Actions\Roster\EndTeacherLogins;
use App\Http\Controllers\Concerns\UsesClock;
use App\Http\Controllers\Controller;
use App\Http\Requests\Admin\AcademicYearRequest;
use App\Models\AcademicYear;
use App\Models\Classroom;
use App\Models\Department;
use App\Models\Enrollment;
use App\Models\Teacher;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Illuminate\View\View;
use Psr\Clock\ClockInterface;

// 年度の一覧と、年度更新（管理者のみ）
// 年度更新：新しい年度を作り、在校生の進級と、教師の引き継ぎ、クラス・授業の名前のコピーをまとめて行う
//   ・クラスと出席番号は、決まっていないので空のまま登録する（あとで生徒ごとに設定する）
//   ・新入生は、ここでは登録しない（あとで生徒の画面から登録する）
//   ・教師は年度ごとに作り直さない。「教師コピー」のチェックを外した教師を、ログインできない設定にするだけ
//   ・クラスは名前・学年・ホームルームの教室、授業は名前・学年・クラスごとの時間割にするか を、新しい行としてコピーする（担任・時間割・期間はあとで登録する）
//   ・年度が終わる前に年度更新をしても、コピー元の年度の最終日までは、残りの授業をこれまでどおりできるようにする。次の日に、
//       卒業・退学（個別調整）する生徒 … 照合の対象から外して、入校証も使用停止にする（DeactivateStudents）
//       「教師コピー」のチェックを外した教師 … ログインできない設定にする（EndTeacherLogins）
//     もう終わった年度からの年度更新なら、どちらもすぐにする
class AcademicYearController extends Controller
{
    use UsesClock; // now()・calendarToday()（いまの時刻は、受付と同じ時計から）

    public function __construct(
        protected readonly ClockInterface $clock, // いまの時刻（テストでは、固定した時計を結びつけられる）
    ) {}

    // 年度の画面（?year=2026 で表示する年度を選ぶ。指定がなければ今年度）
    public function index(Request $request): View
    {
        $years = AcademicYear::query()->orderByDesc('year')->get();

        $selected = $years->firstWhere('year', $request->integer('year'))
            ?? $years->firstWhere('id', AcademicYear::current()?->id)
            ?? $years->first(); // 今年度がまだないときは、いちばん新しい年度

        // その年度のクラス・授業・在籍の件数（$selected->school_classes_count などで使える）
        $selected?->loadCount(['schoolClasses', 'subjects', 'enrollments']);

        return view('admin.years.index', compact('years', 'selected'));
    }

    // 年度更新の画面
    public function create(): View
    {
        $from = AcademicYear::newest(); // コピー元の年度（最初の年度を作るときは null）

        return view('admin.years.create', [
            'from' => $from,
            // 新年度の初期値：コピー元の次の年度。最初の年度なら、今日を含む年度
            'newYear' => $from ? $from->year + 1 : AcademicYear::yearOf($this->now()),
            'maxGrade' => Department::maxYears(),
            // クラスコピーの「ホームルームの教室」の選択肢（階 → 教室名の順。クラスの画面と同じ）
            'classrooms' => Classroom::query()->orderBy('floor')->orderBy('name')->get(),
            // 進級の対象の生徒（画面の検索と人数の集計に使う。必要な項目だけ渡す）
            'students' => ($from?->promotionTargets() ?? new Collection)
                ->map(fn (Enrollment $enrollment) => [
                    'id' => $enrollment->student_id,
                    'name' => $enrollment->student->name,
                    'furigana' => $enrollment->student->furigana,
                    'number' => $enrollment->student->student_number,
                    'class' => $enrollment->schoolClass->name ?? '未定', // クラスがまだ決まっていない生徒もいる（?? の左は、途中が null でもエラーにならない）
                    'grade' => $enrollment->grade,
                    'years' => $enrollment->department->years, // 今の年度の学科の修業年限
                ])
                ->sortBy('number')
                ->values(),
            // 教師コピーの表に出す教師（今ログインできる教師だけ。すでにログインできない教師は出さない）
            'teachers' => Teacher::query()->where('can_login', true)->orderBy('name')->orderBy('id')->get(['id', 'name', 'login_id']),
            // 卒業・退学する生徒と、続けない教師を、いつまでこれまでどおりにしておくか（null なら、登録するとすぐに停止する）
            'activeUntil' => self::lastDayOf($from, $this->now()),
            // コピー元のクラスと授業（クラスは名前・学年・ホームルームの教室、授業は名前・学年と、クラスごとの時間割にするか（rooms_by_class）を使う）
            'classes' => $from ? $from->schoolClasses()->orderBy('grade')->orderBy('name')->get(['name', 'grade', 'classroom_id']) : collect(),
            'subjects' => $from ? $from->subjects()->orderBy('grade')->orderBy('name')->get(['name', 'grade', 'rooms_by_class']) : collect(),
        ]);
    }

    // 年度更新の登録（途中で1つでも失敗したら、何も登録しない）
    //   入力のチェックは AcademicYearRequest（コピー元の年度と進級の対象も、そこで求めたものを使う）
    public function store(AcademicYearRequest $request, DeactivateStudents $deactivateStudents, EndTeacherLogins $endTeacherLogins): RedirectResponse
    {
        $from = $request->from(); // コピー元の年度（最初の年度を作るときは null）
        $targets = $request->targets();
        $data = $request->validated();

        $now = $this->now();
        // 卒業・退学する生徒と、続けない教師を、いつまでこれまでどおりにしておくか（もう終わった年度なら null … すぐに停止する）
        $until = self::lastDayOf($from, $now);

        [$year, $leavingCount, $teachersOff] = DB::transaction(function () use ($data, $targets, $now, $until, $deactivateStudents, $endTeacherLogins) {
            // 1. 年度を作る
            $year = AcademicYear::create(Arr::only($data, ['year', 'start_date', 'end_date']));

            // 2. 在校生の進級（生徒ID => 個別調整）
            $adjustments = collect(is_array($data['adjustments'] ?? null) ? $data['adjustments'] : [])->keyBy('student_id');
            $results = [];  // 年度末の結果 => 在籍IDの一覧（コピー元の年度の在籍に書き込む）
            $next = [];     // 新しい年度の在籍
            $leaving = [];  // 卒業・退学する生徒のID（年度が終わったら、照合の対象から外す）

            foreach ($targets as $enrollment) {
                $adjustment = $adjustments->get($enrollment->student_id);

                [$result, $grade] = Enrollment::decideNext(
                    $enrollment->grade,
                    $enrollment->department->years, // 何年で卒業かは学科で決まる（今の年度の学科）
                    $adjustment['action'] ?? null,
                    isset($adjustment['grade']) ? (int) $adjustment['grade'] : null,
                );

                $results[$result][] = $enrollment->id;

                // 卒業・退学の生徒は、新しい年度には在籍を作らない
                if ($grade === null) {
                    $leaving[] = $enrollment->student_id;
                } else {
                    $next[] = [
                        'student_id' => $enrollment->student_id,
                        'academic_year_id' => $year->id,
                        'department_id' => $enrollment->department_id, // 学科は前の年度のまま（転科するなら、あとで生徒の画面で変える）
                        'grade' => $grade,
                        // school_class_id と attend_number は入れない（＝ null。まだ決まっていない）
                        'created_at' => $now,
                        'updated_at' => $now,
                    ];
                }
            }

            foreach ($results as $result => $ids) {
                Enrollment::query()->whereKey($ids)->update(['result' => $result]);
            }
            foreach (array_chunk($next, 500) as $chunk) { // 人数が多くても1回のSQLが長くなりすぎないように分ける
                Enrollment::query()->insert($chunk);
            }
            // 卒業・退学した生徒は、顔照合の対象から外して、入校証も使用停止にする（記録は残す。生徒の画面で戻せる。DeactivateStudents）
            //   コピー元の年度の最終日までは、そのまま受付できる（外すのは次の日）。もう終わった年度なら、すぐに外す
            if ($until !== null) {
                $deactivateStudents->schedule($leaving, $until->addDay());
            } else {
                $deactivateStudents->at($leaving, $now);
            }

            // 3. 教師：「教師コピー」のチェックを外した教師を、ログインできない設定にする
            //    （教師の行や、過去の受け持ち・担当の記録は消さない。教師の画面の「ログイン可」でいつでも戻せる。EndTeacherLogins）
            //    生徒と同じく、コピー元の年度の最終日までは、そのままログインできる。もう終わった年度なら、すぐに変える
            $offIds = array_values(array_map(intval(...), array_filter((array) ($data['teachers_off'] ?? []), is_numeric(...))));
            $teachersOff = $until !== null
                ? $endTeacherLogins->schedule($offIds, $until->addDay())
                : $endTeacherLogins->immediately($offIds);

            // 4. クラスと授業（新しい行として作る。コピー元とは別のクラス・授業になる）
            //    クラスは名前・学年・ホームルームの教室、授業は名前・学年と、クラスごとの時間割にするか（rooms_by_class）だけ
            $year->schoolClasses()->createMany(array_values($data['classes'] ?? []));
            $year->subjects()->createMany(array_values($data['subjects'] ?? []));

            return [$year, count($leaving), $teachersOff];
        });

        return redirect()
            ->route('admin.years.index', ['year' => $year->year])
            ->with('status', "{$year->label}を登録しました。在校生のクラスと出席番号は未定の状態です。"
                .($until !== null && $leavingCount > 0 ? "卒業・退学する生徒は、{$until->format('Y/m/d')}までは、これまでどおり出席の受付ができます（次の日に停止します）。" : '')
                .match (true) {
                    $teachersOff === 0 => '',
                    $until !== null => "続けない教師{$teachersOff}人は、{$until->format('Y/m/d')}まではログインできます（次の日から、ログインできなくなります）。",
                    default => "教師{$teachersOff}人をログインできない設定にしました。",
                });
    }

    // コピー元の年度の最終日（まだ終わっていなければ。もう終わった年度・最初の年度なら null）
    private static function lastDayOf(?AcademicYear $from, CarbonImmutable $now): ?CarbonImmutable
    {
        return $from === null || $from->isPast($now) ? null : CarbonImmutable::instance($from->end_date)->startOfDay();
    }

    // 過去の年度の編集を許可する（読み取り専用を解除する）
    public function unlock(AcademicYear $academicYear): RedirectResponse
    {
        // 今年度・これからの年度は、もともと編集できる（ここで許可すると、年度が終わっても読み取り専用にならなくなる）
        abort_unless($academicYear->isPast(), 404);

        $academicYear->forceFill(['unlocked_at' => $this->now()])->save();

        return redirect()
            ->route('admin.years.index', ['year' => $academicYear->year])
            ->with('status', "{$academicYear->label}の編集を許可しました。修正が終わったら「読み取り専用に戻す」を押してください。");
    }

    // 読み取り専用に戻す
    public function lock(AcademicYear $academicYear): RedirectResponse
    {
        $academicYear->forceFill(['unlocked_at' => null])->save();

        return redirect()
            ->route('admin.years.index', ['year' => $academicYear->year])
            ->with('status', "{$academicYear->label}を読み取り専用に戻しました。");
    }
}

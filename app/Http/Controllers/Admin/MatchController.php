<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin;

use App\Enums\AttendanceMethod;
use App\Http\Controllers\Concerns\ReadsSearchTerm;
use App\Http\Controllers\Concerns\SortsList;
use App\Http\Controllers\Concerns\UsesAcademicYear;
use App\Http\Controllers\Controller;
use App\Models\AcademicYear;
use App\Models\Attendance;
use App\Models\Camera;
use App\Models\CardRead;
use App\Models\Department;
use App\Models\MatchLog;
use App\Models\Student;
use App\Models\Subject;
use App\Models\Teacher;
use App\Support\Like;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\View\View;

class MatchController extends Controller
{
    use ReadsSearchTerm; // searchTerm()（検索の文字は URL に出さない）
    use SortsList; // applySort()
    use UsesAcademicYear; // yearOrFail()

    // 照合方法での絞り込みの選択肢
    //   card_face・face … 照合ログを、その照合で記録した出席の method で絞り込む
    //   card           … 入校証だけの受付は顔認証をしない（照合ログが残らない）ので、
    //                    照合ログの代わりに、入校証をタッチした記録（card_reads）を出す
    private const METHODS = [
        AttendanceMethod::CardFace->value => '顔認証＋入校証',
        AttendanceMethod::Face->value => '顔認証',
        AttendanceMethod::Card->value => '入校証',
    ];

    // 結果での絞り込みの選択肢
    private const RESULTS = [
        'accepted' => '成功',
        'rejected' => '失敗',
    ];

    // 類似度での絞り込みの選択肢（min 以上・max 未満。null なら下限・上限なし）
    //   本人と認める類似度（しきい値）は config の face.threshold（ふつうは 75%）
    private const SIMILARITY_RANGES = [
        '90-' => ['label' => '90%以上', 'min' => 0.9, 'max' => null],
        '75-90' => ['label' => '75〜90%', 'min' => 0.75, 'max' => 0.9],
        '50-75' => ['label' => '50〜75%', 'min' => 0.5, 'max' => 0.75],
        '-50' => ['label' => '50%未満', 'min' => null, 'max' => 0.5],
    ];

    // margin（いちばん近い生徒と、2番目に近い生徒の類似度の差）での絞り込みの選択肢
    //   差が小さいほど、ほかの生徒とまぎらわしい（照合で求める差は config の face.margin。ふつうは 5%）
    private const MARGIN_RANGES = [
        '-5' => ['label' => '5%未満（まぎらわしい）', 'min' => null, 'max' => 0.05],
        '5-10' => ['label' => '5〜10%', 'min' => 0.05, 'max' => 0.1],
        '10-' => ['label' => '10%以上', 'min' => 0.1, 'max' => null],
    ];

    public function link(): View
    {
        return view('admin.matches.link');
    }

    // 照合ログの一覧（選んだ年度の照合だけ。検索・絞り込み・並び替え。最初は新しい順）
    //   学科・学年・クラス・生徒・授業は、その年度の在籍・授業で絞り込む
    public function index(Request $request): Response|RedirectResponse
    {
        if (! AcademicYear::query()->exists()) {
            return redirect()->route('admin.years.index')->with('status', '先に「年度更新」から年度を登録してください。');
        }
        $year = $this->yearOrFail($request);

        // 検索の文字（URL には出さない。ReadsSearchTerm）
        $q = $this->searchTerm($request, 'matches');
        // 数字で選ぶもの（選んでいなければ 0）
        $departmentId = $request->integer('department_id');
        $grade = $request->integer('grade');
        $classId = $request->integer('class_id');
        $studentId = $request->integer('student_id');
        $subjectId = $request->integer('subject_id');
        $teacherId = $request->integer('teacher_id');
        $cameraId = $request->integer('camera_id');
        // 選択肢のキーで選ぶもの（選択肢にない値は「すべて」）
        $method = $this->choice($request, 'method', self::METHODS);
        $result = $this->choice($request, 'result', self::RESULTS);
        $similarity = $this->choice($request, 'similarity', self::SIMILARITY_RANGES);
        $margin = $this->choice($request, 'margin', self::MARGIN_RANGES);

        // 入校証を選んだときは、照合ログではなく、入校証をタッチした記録（card_reads）を出す
        //   どちらも「いつ（created_at）・どの生徒（student_id）」を持っているので、日時・生徒・検索の絞り込みは同じ書き方でできる
        $isCard = $method === AttendanceMethod::Card->value;
        /** @var Builder<Model> $query */
        $query = $isCard
            ? CardRead::query()->with('student')
            : MatchLog::query()->with(['student', 'teacher', 'camera.classroom', 'attendance']);
        $table = $isCard ? 'card_reads' : 'match_logs';

        $query
            // 選んだ年度の記録だけ（年度の開始日の0時 〜 終了日の翌日の0時より前）
            //   列を DATE() で包まずに比べる（包むと (created_at, id) の索引が使えず、照合ログを全部読むことになる）
            ->where("{$table}.created_at", '>=', $year->start_date->copy()->startOfDay())
            ->where("{$table}.created_at", '<', $year->end_date->copy()->addDay()->startOfDay())
            // 学科・学年・クラス：その生徒（照合ログはいちばん近かった生徒）の、その年度の在籍で絞り込む
            ->when($departmentId > 0 || $grade > 0 || $classId > 0, fn ($w) => $w->whereHas('student.enrollments', fn ($e) => $e
                ->where('academic_year_id', $year->id)
                ->when($departmentId > 0, fn ($e) => $e->where('department_id', $departmentId))
                ->when($grade > 0, fn ($e) => $e->where('grade', $grade))
                ->when($classId > 0, fn ($e) => $e->where('school_class_id', $classId))))
            ->when($studentId > 0, fn ($w) => $w->where("{$table}.student_id", $studentId))
            // キーワード：その生徒の名前・フリガナ・学籍番号、その年度の出席番号・クラス名
            ->when($q !== '', fn ($w) => $w->whereHas('student', fn ($s) => $s->where(fn ($s) => $s
                ->whereRaw(Like::sql('name'), [Like::contains($q)])
                ->orWhereRaw(Like::sql('furigana'), [Like::contains($q)])
                ->orWhereRaw(Like::sql('student_number'), [Like::contains($q)])
                ->orWhereHas('enrollments', fn ($e) => $e
                    ->where('academic_year_id', $year->id)
                    ->where(fn ($e) => $e
                        ->whereRaw(Like::sql('attend_number'), [Like::contains($q)])
                        ->orWhereHas('schoolClass', fn ($c) => $c->whereRaw(Like::sql('name'), [Like::contains($q)])))))));

        if ($isCard) {
            $query
                // 結果：登録されている入校証（持ち主がいる）なら成功、登録されていない入校証なら失敗
                ->when($result === 'accepted', fn ($w) => $w->whereNotNull('card_reads.student_id'))
                ->when($result === 'rejected', fn ($w) => $w->whereNull('card_reads.student_id'))
                // 授業：そのタッチ（同じ request_id）で「入校証」の出席を記録した授業（attendances の request_id の索引で探す）
                ->when($subjectId > 0, fn ($w) => $w->whereExists(fn (QueryBuilder $a) => $a
                    ->from('attendances')
                    ->whereColumn('attendances.request_id', 'card_reads.request_id')
                    ->whereColumn('attendances.student_id', 'card_reads.student_id')
                    ->where('attendances.method', AttendanceMethod::Card)
                    ->where('attendances.subject_id', $subjectId)))
                // 教師・カメラ・類似度・margin は、入校証のタッチの記録にはないので、選んでいたら1件も出さない
                ->when($teacherId > 0 || $cameraId > 0 || $similarity !== '' || $margin !== '', fn ($w) => $w->whereRaw('1 = 0'));
        } else {
            $query
                // 授業・照合方法：その照合で記録した出席で絞り込む（出席を記録しなかった照合は当てはまらない）
                ->when($subjectId > 0, fn ($w) => $w->whereHas('attendance', fn ($a) => $a->where('subject_id', $subjectId)))
                ->when($method !== '', fn ($w) => $w->whereHas('attendance', fn ($a) => $a->where('method', $method)))
                ->when($teacherId > 0, fn ($w) => $w->where('teacher_id', $teacherId))
                ->when($cameraId > 0, fn ($w) => $w->where('camera_id', $cameraId))
                ->when($result !== '', fn ($w) => $w->where('accepted', $result === 'accepted'))
                ->when($similarity !== '', fn ($w) => $this->whereRange($w, 'similarity', self::SIMILARITY_RANGES[$similarity]))
                ->when($margin !== '', fn ($w) => $this->whereRange($w, 'margin', self::MARGIN_RANGES[$margin]));
        }

        // 並び替え（何も指定がなければ、日時の新しい順）
        [$sort, $direction] = $this->applySort($query, $request, $this->sortColumns($table), 'created', 'desc');

        $logs = $query
            ->orderByDesc("{$table}.created_at") // 同じ値どうしは新しい順
            ->orderBy("{$table}.id", $sort === 'created' ? $direction : 'desc') // 同じ時刻なら、あとに記録したほうが先（古い順のときは逆）
            ->paginate(config('app.per_page'))
            ->withQueryString(); // ページ送り・並び替えのリンクにも、年度・検索・絞り込みの条件を付ける

        // 入校証のタッチには「出席記録」の列がないので、そのタッチで記録した出席を探して付ける
        if ($isCard) {
            /** @var Collection<int, CardRead> $reads */
            $reads = $logs->getCollection();
            $this->attachCardAttendances($reads);
        }

        $filtering = $q !== '' || $departmentId > 0 || $grade > 0 || $classId > 0 || $studentId > 0 || $subjectId > 0
            || $teacherId > 0 || $cameraId > 0 || $method !== '' || $result !== '' || $similarity !== '' || $margin !== '';

        // Ajax（並び替え・ページ送り）のときは、一覧の表の部分だけを返す
        if ($request->ajax()) {
            return response()
                ->view('admin.matches.partials.list', compact('logs', 'filtering', 'sort', 'direction'))
                ->header('Vary', 'X-Requested-With');
        }

        return response()
            ->view('admin.matches.index', [
                'year' => $year,
                'logs' => $logs,
                // 絞り込みの選択肢
                'departments' => Department::orderBy('id')->get(),
                'maxGrade' => Department::maxYears(),
                'classes' => $year->schoolClasses()->orderBy('grade')->orderBy('name')->get(),
                // 生徒：その年度に在籍している生徒（学科・学年・クラスを選んでいたら、その生徒だけ）
                'students' => Student::query()
                    ->whereHas('enrollments', fn ($e) => $e
                        ->where('academic_year_id', $year->id)
                        ->when($departmentId > 0, fn ($e) => $e->where('department_id', $departmentId))
                        ->when($grade > 0, fn ($e) => $e->where('grade', $grade))
                        ->when($classId > 0, fn ($e) => $e->where('school_class_id', $classId)))
                    ->orderBy('furigana')
                    ->get(['id', 'name', 'student_number']),
                'subjects' => Subject::with('schedules')->where('academic_year_id', $year->id)->orderBySchedule()->get(),
                'teachers' => Teacher::orderBy('name')->get(['id', 'name']),
                'cameras' => Camera::with('classroom')->get()->sortBy(fn (Camera $camera) => $camera->classroom->name ?? '')->values(),
                'methods' => self::METHODS,
                'results' => self::RESULTS,
                'similarityRanges' => self::SIMILARITY_RANGES,
                'marginRanges' => self::MARGIN_RANGES,
                ...compact('q', 'departmentId', 'grade', 'classId', 'studentId', 'subjectId', 'teacherId', 'cameraId',
                    'method', 'result', 'similarity', 'margin', 'filtering', 'sort', 'direction'),
            ])
            ->header('Vary', 'X-Requested-With');
    }

    // 一覧で並び替えできる列（URL の ?sort= に使うキー => 並び替えに使う列）
    //   $table … match_logs（照合ログ）か card_reads（入校証のタッチ）
    /** @return array<string, mixed> */
    private function sortColumns(string $table): array
    {
        return [
            'created' => "{$table}.created_at",
            // 生徒：その生徒のフリガナ（生徒は別のテーブルなので、サブクエリで取り出す。該当なしは昇順で先頭）
            'student' => Student::select('furigana')->whereColumn('students.id', "{$table}.student_id"),
            // 類似度：入校証のタッチには類似度がないので、日時の順にする
            'similarity' => $table === 'card_reads' ? 'card_reads.created_at' : 'match_logs.similarity',
        ];
    }

    // 入校証のタッチ（表に出す分）に、そのタッチで記録した出席を付ける（$read->attendance。表の「出席記録」に使う）
    //   入校証のみの受付は、タッチしたその場で、タッチと同じ request_id で出席を記録する（RecordAttendance）。
    //   なので、同じ request_id・同じ生徒の「入校証」の出席を、そのタッチの出席とする（時刻の近さでは推測しない）
    //   表に出す分の request_id だけを、attendances の request_id の索引で1回で読む（受付が重なって2つの授業を記録したときは、早い時限）
    /** @param  Collection<int, CardRead>  $reads */
    private function attachCardAttendances(Collection $reads): void
    {
        $requestIds = $reads->pluck('request_id')->filter()->unique()->values();
        $attendances = $requestIds->isEmpty()
            ? new Collection
            : Attendance::query()
                ->where('method', AttendanceMethod::Card)
                ->whereIn('request_id', $requestIds)
                ->orderBy('period')
                ->get();

        foreach ($reads as $read) {
            $read->setRelation('attendance', $read->request_id === null ? null : $attendances->first(
                fn (Attendance $attendance) => $attendance->request_id === $read->request_id && $attendance->student_id === $read->student_id,
            ));
        }
    }

    // URL の値が選択肢のキーなら、その値。そうでなければ ''（すべて）
    /** @param  array<array-key, mixed>  $options */
    private function choice(Request $request, string $key, array $options): string
    {
        $value = $request->query($key);

        return is_string($value) && array_key_exists($value, $options) ? $value : '';
    }

    // 列の値が範囲（min 以上・max 未満）に入っている照合だけにする
    /**
     * @param  Builder<Model>  $query
     * @param  array{label: string, min: float|null, max: float|null}  $range
     */
    private function whereRange(Builder $query, string $column, array $range): void
    {
        if ($range['min'] !== null) {
            $query->where($column, '>=', $range['min']);
        }
        if ($range['max'] !== null) {
            $query->where($column, '<', $range['max']);
        }
    }
}

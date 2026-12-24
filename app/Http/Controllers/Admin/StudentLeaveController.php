<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin;

use App\Enums\EnrollmentResult;
use App\Enums\StudentLeaveType;
use App\Http\Controllers\Concerns\RedirectsToLeaveForm;
use App\Http\Controllers\Concerns\UsesAcademicYear;
use App\Http\Controllers\Concerns\UsesClock;
use App\Http\Controllers\Controller;
use App\Http\Requests\Admin\StudentLeaveEndDateRequest;
use App\Http\Requests\Admin\StudentLeaveRequest;
use App\Models\AcademicYear;
use App\Models\Student;
use App\Models\StudentLeave;
use Carbon\CarbonImmutable;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Psr\Clock\ClockInterface;

// 年度の途中の休学・退学の登録・休学の最終日の変更・取り消し（生徒の編集画面の下の「休学・退学」）
//   期間中の生徒は、授業を受けるはずの生徒に入れない（欠席に数えない・受付しない・出席一覧に出さない。StudentLeave）
//   退学を登録すると、年度末の年度更新でする退学と同じことをする
//     ・その年度の在籍の結果を「退学」にする（年度更新の進級の対象に入らない）
//     ・照合の対象から外す（顔写真は、保持期間がたつと消える）。入校証も使用停止にする
//   どちらも、その日を含む年度が読み取り専用なら変更できない
//   入力エラーは、エラーの袋 leave に入れて、生徒の編集画面に戻す（入力した値は leave_input に入れる。RedirectsToLeaveForm）
//     ふつうの入力エラー（withInput）にすると、編集画面の授業・照合の対象のチェックが「さっきの入力」として空になってしまうため
//   入力の形のチェックは StudentLeaveRequest・StudentLeaveEndDateRequest。年度・期間の重なりなど、データベースを見て確かめることはここでする
//   期間の重なりは、生徒の行をロックしてから確かめて、同じトランザクションで保存する
//     （ロックしないと、同時に2つ登録したときに、どちらも「重なりなし」になって、重なった期間が両方とも入ってしまうため）
//     取り消しも、同じロックをしてからする（同じ退学を2回取り消したり、取り消している間の登録と重なったりして、在籍の結果と照合の対象が食い違わないように）
class StudentLeaveController extends Controller
{
    use RedirectsToLeaveForm; // leaveEditUrl()・backToLeaveForm()
    use UsesAcademicYear;
    use UsesClock; // now()・calendarToday()（いまの時刻は、受付と同じ時計から）

    public function __construct(
        protected readonly ClockInterface $clock, // いまの時刻（テストでは、固定した時計を結びつけられる）
    ) {}

    // 入力のチェック（エラーは生徒の編集画面の「休学・退学」の欄に戻す）は StudentLeaveRequest
    public function store(StudentLeaveRequest $request, Student $student): RedirectResponse
    {
        $data = $request->validated();

        $type = $request->type();
        $withdrawal = $type === StudentLeaveType::Withdrawal;
        $start = CarbonImmutable::parse($data['start_date']);
        $end = ! $withdrawal && filled($data['end_date'] ?? null) ? CarbonImmutable::parse($data['end_date']) : null;

        // 初日は、生徒が在籍している年度の中の日（その年度の在籍の結果を書き換えるため。休学は、次の年度にまたがってもよい）
        $year = AcademicYear::containing($start);
        $enrollment = $year === null ? null : $student->enrollments()->where('academic_year_id', $year->id)->first();
        if ($year === null || $enrollment === null) {
            return $this->backToLeaveForm($request, $student, ['start_date' => '初日（退学日）は、この生徒が在籍している年度の中の日にしてください。']);
        }
        if (! $year->isEditable()) {
            return $this->backToLeaveForm($request, $student, ['start_date' => "{$year->label}は読み取り専用のため、この日からの休学・退学は登録できません。"]);
        }

        if ($withdrawal) {
            // 先の日付の退学は登録しない（その日になるまでは受付できる生徒なので、照合の対象から外せない）
            if ($start->isAfter($this->now()->startOfDay())) {
                return $this->backToLeaveForm($request, $student, ['start_date' => '退学日は、今日か、今日より前の日にしてください（先の日付の退学は、その日になってから登録してください）。']);
            }
        }

        // 生徒の行をロックしてから、いまの記録で確かめて、保存する。断るときは、その返事（登録したら null）
        $refused = DB::transaction(function () use ($request, $student, $year, $enrollment, $data, $type, $start, $end, $withdrawal): ?RedirectResponse {
            $this->lockStudent($student);

            // 年度更新で結果（進級・卒業など）が決まった在籍は、書き換えない（ロックを待つ間に決まっていることもあるので、読み直す）
            $enrollment->refresh();
            if ($withdrawal && $enrollment->result !== null) {
                return $this->backToLeaveForm($request, $student, ['start_date' => "{$year->label}の在籍は、年度末の結果（{$enrollment->result->label()}）が決まっているため、退学を登録できません。"]);
            }

            // ほかの休学・退学と期間が重ならないように（退学の後ろに休学を入れることもできない）
            $overlap = $student->leaves()->overlapping($start, $end)->orderBy('start_date')->first();
            if ($overlap !== null) {
                return $this->backToLeaveForm($request, $student, ['start_date' => "ほかの記録（{$overlap->typeLabel()}：{$overlap->periodLabel()}）と期間が重なっています。"]);
            }

            $student->leaves()->create([
                'type' => $type,
                'start_date' => $start->toDateString(),
                'end_date' => $end?->toDateString(),
                'note' => $data['note'] ?? null,
            ]);

            if ($withdrawal) {
                $enrollment->update(['result' => EnrollmentResult::Withdrawn]);
                // 照合の対象から外す（Student::booted() が外した日時を入れ、FaceIndexObserver が照合の索引の版を上げる）
                $student->update(['is_active' => false]);
                $student->cards()->update(['is_active' => false]); // 入校証も使用停止（入校証そのものとタッチの記録は残す）
            }

            return null;
        });
        if ($refused !== null) {
            return $refused;
        }

        $label = $type->label();

        return redirect()
            ->to($this->leaveEditUrl($request, $student))
            ->with('status', $withdrawal
                ? "{$label}を登録しました。照合の対象から外し、入校証を使用停止にしました。"
                : "{$label}を登録しました。");
    }

    // 休学の最終日を入れる・変える（復学の日が決まったとき。空にすると「未定」に戻す）
    //   前の年度から続いている休学でも、最終日を入れられるように、確かめるのは最終日（前と後）を含む年度だけ
    //   入力のチェック（退学なら 404。エラーは「休学・退学」の欄に戻す）は StudentLeaveEndDateRequest
    public function update(StudentLeaveEndDateRequest $request, StudentLeave $studentLeave): RedirectResponse
    {
        $student = $studentLeave->student()->firstOrFail(); // 休学・退学の記録には、必ず生徒がいる（外部キー）
        $end = filled($request->input('end_date')) ? CarbonImmutable::parse($request->string('end_date')->toString()) : null;

        // 生徒の行をロックしてから、いまの記録で確かめて、保存する。断るときは、その返事（変えたら null）
        $refused = DB::transaction(function () use ($request, $student, $studentLeave, $end): ?RedirectResponse {
            $this->lockStudent($student);
            $studentLeave->refresh(); // ロックを待つ間に、ほかの管理者が変えた最終日を読み直す（取り消されていたら 404）

            // 変わる日を含む年度が、読み取り専用でないこと（前の最終日と、新しい最終日）
            foreach ([$studentLeave->end_date, $end] as $date) {
                $year = $date === null ? null : AcademicYear::containing($date);
                if ($year !== null && ! $year->isEditable()) {
                    return $this->backToLeaveForm($request, $student, ['end_date' => "{$year->label}は読み取り専用のため、この最終日には変えられません。"], keepInput: false);
                }
            }

            // 延ばした分が、ほかの休学・退学と重ならないように
            $overlap = $student->leaves()
                ->whereKeyNot($studentLeave->id)
                ->overlapping($studentLeave->start_date, $end)
                ->orderBy('start_date')
                ->first();
            if ($overlap !== null) {
                return $this->backToLeaveForm($request, $student, ['end_date' => "ほかの記録（{$overlap->typeLabel()}：{$overlap->periodLabel()}）と期間が重なっています。"], keepInput: false);
            }

            $studentLeave->update(['end_date' => $end?->toDateString()]);

            return null;
        });
        if ($refused !== null) {
            return $refused;
        }

        return redirect()
            ->to($this->leaveEditUrl($request, $student))
            ->with('status', $end === null ? '休学の最終日を「未定」にしました。' : '休学の最終日を'.$end->format('Y/m/d').'にしました。');
    }

    // 取り消し（記録を消す）。退学を取り消したときは、在籍の結果を「未定」に戻し、照合の対象に戻す
    //   入校証は、使用停止のまま（紛失などで止めていた入校証まで使えるようにしないため）。必要なら入校証の画面で戻す
    public function destroy(Request $request, StudentLeave $studentLeave): RedirectResponse
    {
        $student = $studentLeave->student()->firstOrFail(); // 休学・退学の記録には、必ず生徒がいる（外部キー）
        $withdrawal = $studentLeave->isWithdrawal(); // 種類は、登録したあとで変わらない

        // 生徒の行をロックしてから、いまの記録で確かめて、消す
        DB::transaction(function () use ($studentLeave, $student, $withdrawal): void {
            $this->lockStudent($student);
            $student->refresh();
            $studentLeave->refresh(); // ロックを待つ間に、ほかの管理者が取り消していたら 404
            $year = AcademicYear::containing($studentLeave->start_date);
            if ($year !== null) {
                $this->ensureEditable($year);
            }

            if ($withdrawal) {
                if ($year !== null) {
                    $student->enrollments()
                        ->where('academic_year_id', $year->id)
                        ->where('result', EnrollmentResult::Withdrawn)
                        ->update(['result' => null]);
                }
                $student->update(['is_active' => true]);
            }
            $studentLeave->delete();
        });

        $label = $studentLeave->typeLabel();

        return redirect()
            ->to($this->leaveEditUrl($request, $student))
            ->with('status', $withdrawal
                ? "{$label}を取り消しました。照合の対象に戻しました（入校証は使用停止のままです。使うときは、入校証の画面で戻してください）。"
                : "{$label}を取り消しました。");
    }

    // 生徒の行をロックする（トランザクションが終わるまで。同じ生徒の休学・退学の登録と変更が、1つずつ順番に進むように）
    private function lockStudent(Student $student): void
    {
        Student::query()->whereKey($student->id)->lockForUpdate()->firstOrFail(['id']);
    }
}

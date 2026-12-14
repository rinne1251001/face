<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Concerns\UsesAcademicYear;
use App\Http\Controllers\Controller;
use App\Models\AcademicYear;
use App\Models\Enrollment;
use App\Models\Student;
use App\Models\StudentLeave;
use Carbon\CarbonImmutable;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;

// 年度の途中の休学・退学の登録・休学の最終日の変更・取り消し（生徒の編集画面の下の「休学・退学」）
//   期間中の生徒は、授業を受けるはずの生徒に入れない（欠席に数えない・受付しない・出席一覧に出さない。StudentLeave）
//   退学を登録すると、年度末の年度更新でする退学と同じことをする
//     ・その年度の在籍の結果を「退学」にする（年度更新の進級の対象に入らない）
//     ・照合の対象から外す（顔写真は、保持期間がたつと消える）。入校証も使用停止にする
//   どちらも、その日を含む年度が読み取り専用なら変更できない
//   入力エラーは、エラーの袋 leave に入れて、生徒の編集画面に戻す（入力した値は leave_input に入れる）
//     ふつうの入力エラー（withInput）にすると、編集画面の授業・照合の対象のチェックが「さっきの入力」として空になってしまうため
class StudentLeaveController extends Controller
{
    use UsesAcademicYear;

    private const FIELDS = ['type', 'start_date', 'end_date', 'note'];

    public function store(Request $request, Student $student): RedirectResponse
    {
        $validator = Validator::make($request->all(), [
            'type' => ['required', Rule::in(array_keys(StudentLeave::TYPES))],
            'start_date' => ['required', 'date_format:Y-m-d'],
            // 休学の最終日（空なら未定）。退学のときは使わない
            'end_date' => ['exclude_unless:type,leave', 'nullable', 'date_format:Y-m-d', 'after_or_equal:start_date'],
            'note' => ['nullable', 'string', 'max:100'],
        ], [
            'end_date.after_or_equal' => '休学の最終日は、初日と同じか、それより後の日にしてください。',
        ], [
            'type' => '種類',
            'start_date' => '初日（退学日）',
            'end_date' => '休学の最終日',
            'note' => 'メモ',
        ]);
        if ($validator->fails()) {
            return $this->backWithErrors($request, $student, $validator->errors()->toArray());
        }
        $data = $validator->validated();

        $withdrawal = $data['type'] === 'withdrawal';
        $start = CarbonImmutable::parse($data['start_date']);
        $end = ! $withdrawal && filled($data['end_date'] ?? null) ? CarbonImmutable::parse($data['end_date']) : null;

        // 初日は、生徒が在籍している年度の中の日（その年度の在籍の結果を書き換えるため。休学は、次の年度にまたがってもよい）
        $year = AcademicYear::containing($start);
        $enrollment = $year === null ? null : $student->enrollments()->where('academic_year_id', $year->id)->first();
        if ($year === null || $enrollment === null) {
            return $this->backWithErrors($request, $student, ['start_date' => '初日（退学日）は、この生徒が在籍している年度の中の日にしてください。']);
        }
        if (! $year->isEditable()) {
            return $this->backWithErrors($request, $student, ['start_date' => "{$year->label}は読み取り専用のため、この日からの休学・退学は登録できません。"]);
        }

        if ($withdrawal) {
            // 先の日付の退学は登録しない（その日になるまでは受付できる生徒なので、照合の対象から外せない）
            if ($start->isAfter(today())) {
                return $this->backWithErrors($request, $student, ['start_date' => '退学日は、今日か、今日より前の日にしてください（先の日付の退学は、その日になってから登録してください）。']);
            }
            // 年度更新で結果（進級・卒業など）が決まった在籍は、書き換えない
            if ($enrollment->result !== null) {
                $result = Enrollment::RESULTS[$enrollment->result] ?? $enrollment->result;
                return $this->backWithErrors($request, $student, ['start_date' => "{$year->label}の在籍は、年度末の結果（{$result}）が決まっているため、退学を登録できません。"]);
            }
        }

        // ほかの休学・退学と期間が重ならないように（退学の後ろに休学を入れることもできない）
        $overlap = $student->leaves()->overlapping($start, $end)->orderBy('start_date')->first();
        if ($overlap !== null) {
            return $this->backWithErrors($request, $student, ['start_date' => "ほかの記録（{$overlap->typeLabel()}：{$overlap->periodLabel()}）と期間が重なっています。"]);
        }

        DB::transaction(function () use ($student, $enrollment, $data, $start, $end, $withdrawal): void {
            $student->leaves()->create([
                'type' => $data['type'],
                'start_date' => $start->toDateString(),
                'end_date' => $end?->toDateString(),
                'note' => $data['note'] ?? null,
            ]);

            if ($withdrawal) {
                $enrollment->update(['result' => 'withdrawn']);
                // 照合の対象から外す（Student::booted() が外した日時を入れ、FaceIndexObserver が照合の索引の版を上げる）
                $student->update(['is_active' => false]);
                $student->cards()->update(['is_active' => false]); // 入校証も使用停止（入校証そのものとタッチの記録は残す）
            }
        });

        $label = StudentLeave::TYPES[$data['type']];

        return redirect()
            ->to($this->editUrl($request, $student))
            ->with('status', $withdrawal
                ? "{$label}を登録しました。照合の対象から外し、入校証を使用停止にしました。"
                : "{$label}を登録しました。");
    }

    // 休学の最終日を入れる・変える（復学の日が決まったとき。空にすると「未定」に戻す）
    //   前の年度から続いている休学でも、最終日を入れられるように、確かめるのは最終日（前と後）を含む年度だけ
    public function update(Request $request, StudentLeave $studentLeave): RedirectResponse
    {
        $student = $studentLeave->student;
        abort_if($studentLeave->isWithdrawal(), 404); // 退学には最終日がない（取り消して登録し直す）

        $validator = Validator::make($request->all(), [
            'end_date' => ['nullable', 'date_format:Y-m-d', 'after_or_equal:'.$studentLeave->start_date->toDateString()],
        ], [
            'end_date.after_or_equal' => '休学の最終日は、初日（'.$studentLeave->start_date->format('Y/m/d').'）と同じか、それより後の日にしてください。',
        ], [
            'end_date' => '休学の最終日',
        ]);
        if ($validator->fails()) {
            return $this->backWithErrors($request, $student, $validator->errors()->toArray(), keepInput: false);
        }
        $end = filled($request->input('end_date')) ? CarbonImmutable::parse($request->string('end_date')->toString()) : null;

        // 変わる日を含む年度が、読み取り専用でないこと（前の最終日と、新しい最終日）
        foreach ([$studentLeave->end_date, $end] as $date) {
            $year = $date === null ? null : AcademicYear::containing($date);
            if ($year !== null && ! $year->isEditable()) {
                return $this->backWithErrors($request, $student, ['end_date' => "{$year->label}は読み取り専用のため、この最終日には変えられません。"], keepInput: false);
            }
        }

        // 延ばした分が、ほかの休学・退学と重ならないように
        $overlap = $student->leaves()
            ->whereKeyNot($studentLeave->id)
            ->overlapping($studentLeave->start_date, $end)
            ->orderBy('start_date')
            ->first();
        if ($overlap !== null) {
            return $this->backWithErrors($request, $student, ['end_date' => "ほかの記録（{$overlap->typeLabel()}：{$overlap->periodLabel()}）と期間が重なっています。"], keepInput: false);
        }

        $studentLeave->update(['end_date' => $end?->toDateString()]);

        return redirect()
            ->to($this->editUrl($request, $student))
            ->with('status', $end === null ? '休学の最終日を「未定」にしました。' : '休学の最終日を'.$end->format('Y/m/d').'にしました。');
    }

    // 取り消し（記録を消す）。退学を取り消したときは、在籍の結果を「未定」に戻し、照合の対象に戻す
    //   入校証は、使用停止のまま（紛失などで止めていた入校証まで使えるようにしないため）。必要なら入校証の画面で戻す
    public function destroy(Request $request, StudentLeave $studentLeave): RedirectResponse
    {
        $student = $studentLeave->student;
        $year = AcademicYear::containing($studentLeave->start_date);
        if ($year !== null) {
            $this->ensureEditable($year);
        }
        $withdrawal = $studentLeave->isWithdrawal();

        DB::transaction(function () use ($studentLeave, $student, $year, $withdrawal): void {
            if ($withdrawal) {
                if ($year !== null) {
                    $student->enrollments()
                        ->where('academic_year_id', $year->id)
                        ->where('result', 'withdrawn')
                        ->update(['result' => null]);
                }
                $student->update(['is_active' => true]);
            }
            $studentLeave->delete();
        });

        $label = $studentLeave->typeLabel();

        return redirect()
            ->to($this->editUrl($request, $student))
            ->with('status', $withdrawal
                ? "{$label}を取り消しました。照合の対象に戻しました（入校証は使用停止のままです。使うときは、入校証の画面で戻してください）。"
                : "{$label}を取り消しました。");
    }

    // 戻る先：さっき開いていた生徒の編集画面（フォームの year。なければ年度を付けずに開く）
    private function editUrl(Request $request, Student $student): string
    {
        $year = $request->integer('year');

        return route('admin.students.edit', $year > 0 ? [$student, 'year' => $year] : [$student]);
    }

    /**
     * 入力エラーで、生徒の編集画面に戻す（エラーの袋 leave と、入力した値 leave_input）
     * 最終日の変更（update）のときは、入力した値を「登録」の欄に戻さない（keepInput: false）
     *
     * @param  array<string, string|array<string>>  $errors  項目 => メッセージ（Validator の errors()->toArray() もそのまま渡せる）
     */
    private function backWithErrors(Request $request, Student $student, array $errors, bool $keepInput = true): RedirectResponse
    {
        $redirect = redirect()
            ->to($this->editUrl($request, $student).'#leaves')
            ->withErrors($errors, 'leave');

        return $keepInput ? $redirect->with('leave_input', $request->only(self::FIELDS)) : $redirect;
    }
}
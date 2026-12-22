<?php

declare(strict_types=1);

namespace App\Http\Requests\Teacher;

use App\Http\Requests\Concerns\ReadsCheckinMeta;
use App\Models\StudentCard;
use App\Models\Teacher;
use App\Services\SchoolPeriods;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

// 先生の受付で入校証がかざされたとき（Teacher\CheckinController::card）に送られてくる値のチェック
//   担当の授業かは、ルートの ->can('takeAttendance', 'subject') で確かめ済み
//   ここで確かめる時限は「学校の時限の設定（config/school.php の periods）にある時限か」だけ
//   その日のその時限にこの授業があるかは、コントローラで判定に使う時刻（$occurred->at）の日で確かめる（CheckinController::gate()）
//   （ここで今日の時間割と比べて 422 にすると、端末にためておいた受付が送り直されずに捨てられてしまうため）
class TeacherCardRequest extends FormRequest
{
    use ReadsCheckinMeta; // requestId()・capturedAt()

    public function authorize(): bool
    {
        return $this->user('teacher') instanceof Teacher;
    }

    /** @return array<string, list<mixed>> */
    public function rules(SchoolPeriods $periods): array
    {
        return [
            'idm' => ['required', 'string', 'regex:'.StudentCard::IDM_PATTERN],
            // 何限の出席か（受付画面の URL の ?period= で送られてくる。学校の時限の設定にある時限だけ）
            'period' => ['required', 'integer', Rule::in(array_keys($periods->periods))],
            // 入校証のみの受付か（受付画面で「入校証のみ」に切り替えたときに true が送られてくる）
            'card_only' => ['sometimes', 'boolean'],
            ...$this->checkinMetaRules(),
        ];
    }

    /** @return array<string, string> */
    public function messages(): array
    {
        return [
            'idm.required' => '入校証を読み取れませんでした。もう一度かざしてください。',
            'idm.regex' => '入校証を正しく読み取れませんでした。もう一度かざしてください。',
            // 時限の設定にない時限（URL を書き換えた・時限の設定を減らした）。送り直しても通らないので、画面を開き直してもらう
            'period.in' => 'この時限は、学校の時限の設定にありません。ページを再読み込みしてください。',
            ...$this->checkinMetaMessages(),
        ];
    }

    // 何限の出席か
    public function period(): int
    {
        return $this->integer('period');
    }

    // 入校証の IDm（大文字の16進数にそろえたもの）
    public function idm(): string
    {
        return StudentCard::normalizeIdm($this->string('idm')->toString()) ?? ''; // 検証済みなので空にはならない
    }

    // 入校証のみの受付か（顔認証をしないで、かざした時点で記録する）
    public function cardOnly(): bool
    {
        return $this->boolean('card_only');
    }
}

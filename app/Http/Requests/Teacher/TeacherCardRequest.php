<?php

declare(strict_types=1);

namespace App\Http\Requests\Teacher;

use App\Http\Requests\Concerns\ReadsCheckinMeta;
use App\Models\StudentCard;
use App\Models\Subject;
use App\Models\Teacher;
use App\Services\Checkin\SubjectLessonCache;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

// 先生の受付で入校証がかざされたとき（Teacher\CheckinController::card）に送られてくる値のチェック
//   担当の授業かは、ルートの ->can('takeAttendance', 'subject') で確かめ済み
class TeacherCardRequest extends FormRequest
{
    use ReadsCheckinMeta; // requestId()・capturedAt()

    public function authorize(): bool
    {
        return $this->user('teacher') instanceof Teacher;
    }

    // 今日の時限は SubjectLessonCache から読む（受付のたびに、受講生全員と在籍を読まないように）
    /** @return array<string, list<mixed>> */
    public function rules(SubjectLessonCache $lessons): array
    {
        return [
            'idm' => ['required', 'string', 'regex:'.StudentCard::IDM_PATTERN],
            // 何限の出席か（受付画面の URL の ?period= で送られてくる。今日この授業がある時限だけ）
            'period' => ['required', 'integer', Rule::in($lessons->periodsOn($this->subject(), CarbonImmutable::now()->startOfDay()))],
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
            // 今日この時限にこの授業がない（祝日・休校・日曜・授業の期間の外・過去の年度の授業・全クラスが授業変更でやめた時限）
            'period.in' => '今日のこの時限に、この授業はありません。出席は記録できません。',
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

    // URL の {subject}（ルートモデル結合で Subject になっている）
    private function subject(): Subject
    {
        $subject = $this->route('subject');
        if (! $subject instanceof Subject) {
            throw new NotFoundHttpException();
        }

        return $subject;
    }
}
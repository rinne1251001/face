<?php

declare(strict_types=1);

namespace App\Http\Requests\Teacher;

use App\Models\RemoteLink;
use App\Models\Subject;
use App\Models\Teacher;
use App\Services\Checkin\LessonGate;
use App\Services\SchoolPeriods;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;

// 出席URLの発行・編集（Teacher\RemoteLinkController の store・update）に送られてくる値のチェック
//   ・授業は、自分が担当している授業だけ
//   ・その日のその時限に、この授業があること（曜日・祝日・休校・クラスの授業変更。生徒の受付と同じ LessonGate::hasRemoteLesson()）
//     授業の期間（前期など）の外でも、曜日と時限が時間割どおりなら発行できる（補講など）
//     ただし、日付の間違いのこともあるので、そのまま発行せずに画面で確かめる（outside_term のエラーで戻すと、form.blade.php が確認を出す）
//       確認で「発行する」を押すと、outside_term_ok に「授業ID|日付」（outsideTermKey()）が入って、もう一度送られてくる
//       編集で、コマ（授業・日付・時限）を変えていないときは、発行したときに確かめてあるので、聞かない
//   ・1コマ（授業・日付・時限）に1本
//   ・受付時間（opens_at 〜 closes_at）は先生が自由に決める（教室のカメラの受付時間とは別）。終わりは始まりより後
//   ・この出席URLで記録した出席があるときは、授業・日付・時限を変えられない（記録が別のコマの出席URLにつながってしまうため）
//     受付時間とキーワードは変えられる
//     これだけは、ここでは確かめない。確かめてから保存するまでの間に記録が入ることがあるので、
//     出席URLの行をロックしてから、コントローラーで確かめる（RemoteLinkController::update()）
//   編集のときに、ほかの先生の授業の出席URLでないかは、ルートの ->can('update', 'remoteLink')（RemoteLinkPolicy）で確かめ済み
class RemoteLinkRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user('teacher') instanceof Teacher;
    }

    /** @return array<string, list<mixed>> */
    public function rules(SchoolPeriods $periods): array
    {
        return [
            'subject_id' => ['required', 'integer', Rule::exists('subjects', 'id')],
            'date' => ['required', 'date_format:Y-m-d'],
            'period' => ['required', 'integer', Rule::in(array_keys($periods->periods))],
            'opens_at' => ['required', 'date_format:H:i'],
            'closes_at' => ['required', 'date_format:H:i', 'after:opens_at'],
            'keyword' => ['required', 'string', 'max:'.RemoteLink::KEYWORD_MAX],
            'outside_term_ok' => ['nullable', 'string', 'max:50'], // 授業の期間の外の日でもよいと、確かめた印
        ];
    }

    /** @return array<string, string> */
    public function messages(): array
    {
        return [
            'closes_at.after' => '受付の終わりは、始まりより後の時刻にしてください。',
            'period.in' => 'この時限は、学校の時限の設定にありません。',
        ];
    }

    /** @return array<string, string> */
    public function attributes(): array
    {
        return [
            'subject_id' => '授業',
            'date' => '日付',
            'period' => '時限',
            'opens_at' => '受付の始まり',
            'closes_at' => '受付の終わり',
            'keyword' => 'キーワード',
        ];
    }

    /**
     * ほかのルールを通ったあとで、担当の授業か・授業があるコマか・1コマに1本か・授業の期間の外でもよいかを確かめる
     *
     * @return list<callable(Validator): void>
     */
    public function after(LessonGate $lessonGate): array
    {
        return [
            function (Validator $validator) use ($lessonGate): void {
                if ($validator->errors()->isNotEmpty()) {
                    return;
                }

                $subject = Subject::query()->findOrFail($this->integer('subject_id'));
                $teacher = $this->user('teacher');
                if (! $teacher instanceof Teacher || ! $teacher->teachesSubject($subject)) {
                    $validator->errors()->add('subject_id', 'この授業の担当ではありません。');

                    return;
                }

                $date = $this->string('date')->toString();
                $period = $this->integer('period');
                $day = CarbonImmutable::parse($date);
                if (! $lessonGate->hasRemoteLesson($subject, $day, $period)) {
                    $validator->errors()->add('period', sprintf(
                        '%s（%s）の%d限に、この授業はありません。この授業の時間割は「%s」です（祝日・休校・授業変更でなくなった日は発行できません）。',
                        $day->format('n/j'),
                        Subject::DAYS[$day->dayOfWeekIso],
                        $period,
                        $subject->schedule_label,
                    ));

                    return;
                }

                $current = $this->currentLink();
                $taken = RemoteLink::query()
                    ->where('subject_id', $subject->id)
                    ->where('date', $date)
                    ->where('period', $period)
                    ->when($current !== null, fn ($query) => $query->whereKeyNot($current?->id))
                    ->exists();
                if ($taken) {
                    $validator->errors()->add('period', 'このコマの出席URLは、もう発行されています。一覧から編集してください。');

                    return;
                }

                if (! $lessonGate->hasLesson($subject, $day, $period)
                    && ! ($current?->isForLesson($subject->id, $date, $period) ?? false)
                    && $this->string('outside_term_ok')->toString() !== self::outsideTermKey($subject->id, $date)) {
                    $validator->errors()->add('outside_term', sprintf(
                        '%s（%s）は、「%s」の授業の期間（%s）の外です。',
                        $day->format('Y/n/j'),
                        Subject::DAYS[$day->dayOfWeekIso],
                        $subject->name,
                        $subject->term_label,
                    ));
                }
            },
        ];
    }

    // 授業の期間の外の日でもよいと確かめた印（ほかの授業・日付に変えて送ったら、もう一度確かめるように、授業と日付を入れる）
    public static function outsideTermKey(int $subjectId, string $date): string
    {
        return "{$subjectId}|{$date}";
    }

    /**
     * 保存する値
     *
     * @return array{subject_id: int, date: string, period: int, opens_at: string, closes_at: string, keyword: string}
     */
    public function linkAttributes(): array
    {
        return [
            'subject_id' => $this->integer('subject_id'),
            'date' => $this->string('date')->toString(),
            'period' => $this->integer('period'),
            'opens_at' => $this->string('opens_at')->toString(),
            'closes_at' => $this->string('closes_at')->toString(),
            'keyword' => $this->string('keyword')->trim()->toString(),
        ];
    }

    // 編集している出席URL（発行のときは null）
    private function currentLink(): ?RemoteLink
    {
        $link = $this->route('remoteLink');

        return $link instanceof RemoteLink ? $link : null;
    }
}

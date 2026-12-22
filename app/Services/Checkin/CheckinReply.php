<?php

declare(strict_types=1);

namespace App\Services\Checkin;

use App\Models\Student;

/**
 * 受付の返事の中身（CheckinResource が JSON にする）
 *   student … 画面に出す生徒（名前とクラスだけ。CheckinResponse::student()）
 *   extra   … 結果ごとの追加の値（status_label・lesson_label・hint・recorded_count など）
 */
final readonly class CheckinReply
{
    /**
     * @param  array{id: int, name: string, class_name: string|null}|null  $student
     * @param  array<string, scalar|null>  $extra
     */
    public function __construct(
        public CheckinResult $result,
        public string $message,
        public ?array $student = null,
        public array $extra = [],
    ) {}

    public static function of(CheckinResult $result, string $message, ?Student $student = null): self
    {
        return new self($result, $message, $student !== null ? CheckinResponse::student($student) : null);
    }

    // 届くのが遅すぎた打刻（教室のカメラ・先生の受付で同じ文。生徒はまだ調べていないので、名前は入らない）
    //   最初の送信は記録できていて、返事だけが失われていたこともあるので、「この送信では」と言う
    public static function expired(): self
    {
        return self::of(CheckinResult::Expired, '届くまでに時間がたちすぎたため、この送信では記録しませんでした。出席一覧で確かめてください。');
    }

    /** @param  array<string, scalar|null>  $extra */
    public function with(array $extra): self
    {
        return new self($this->result, $this->message, $this->student, $extra + $this->extra);
    }
}

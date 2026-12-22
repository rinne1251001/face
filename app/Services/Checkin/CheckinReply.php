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

    /** @param  array<string, scalar|null>  $extra */
    public function with(array $extra): self
    {
        return new self($this->result, $this->message, $this->student, $extra + $this->extra);
    }
}

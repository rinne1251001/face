<?php

declare(strict_types=1);

namespace App\Enums;

// 出席の状態（attendances.status に入る値）
enum AttendanceStatus: string
{
    case Present = 'present';
    case Late = 'late';
    case Excused = 'excused';
    case Absent = 'absent';

    // 出欠の表（授業の出席一覧・担任のクラスの表）の選択肢の「未記録」
    //   attendances.status には入らない値（記録がない、または記録を消して未記録に戻す）
    //   表の検証・変換・画面の選択肢・人数の集計は、この値を使う（'none' と直接書かない）
    public const UNRECORDED = 'none';

    public function label(): string
    {
        return match ($this) {
            self::Present => '出席',
            self::Late => '遅刻',
            self::Excused => '公欠',
            self::Absent => '欠席',
        };
    }

    // 値 => 表示名（例：['present' => '出席', ...]）。前の Attendance::STATUSES の代わり（表の選択肢・入力のチェックに使う）
    /** @return array<string, string> */
    public static function labels(): array
    {
        $labels = [];
        foreach (self::cases() as $case) {
            $labels[$case->value] = $case->label();
        }

        return $labels;
    }

    // 出欠の表（授業の出席一覧・担任のクラスの表）の選択肢の順（未記録 UNRECORDED は、表の先頭に別で出す）
    //   出席 → 欠席 → 公欠 → 遅刻（よく使う順。cases() の順とは違う）
    /** @return list<self> */
    public static function tableOrder(): array
    {
        return [self::Present, self::Absent, self::Excused, self::Late];
    }

    // 出欠の表の選択肢（値 => 表示。tableOrder() の順）
    /** @return array<string, string> */
    public static function tableOptions(): array
    {
        $options = [];
        foreach (self::tableOrder() as $status) {
            $options[$status->value] = $status->label();
        }

        return $options;
    }

    // 出欠の表から送られてくる値として受け付けるもの（4つの状態と、未記録）
    /** @return list<string> */
    public static function formValues(): array
    {
        return [...array_keys(self::labels()), self::UNRECORDED];
    }

    // 出欠の表から送られてきた値を、状態にする（未記録なら null）
    //   formValues() で検証したあとの値を渡す（それ以外の値なら ValueError）
    public static function fromForm(string $value): ?self
    {
        return $value === self::UNRECORDED ? null : self::from($value);
    }

    // 出欠の表の選択肢で、いま選ばれている値（記録がなければ未記録）
    public static function formValueOf(?self $status): string
    {
        return $status->value ?? self::UNRECORDED;
    }
}

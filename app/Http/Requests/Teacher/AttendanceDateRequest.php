<?php

declare(strict_types=1);

namespace App\Http\Requests\Teacher;

use Carbon\CarbonImmutable;
use Illuminate\Foundation\Http\FormRequest;
use Psr\Clock\ClockInterface;

/**
 * 出欠の表の「この日」を送ってくる操作（教師の担当授業の表・担任のクラスの表）
 *   日付は今日まで（未来の日の出欠は変えられない）
 *   「今日」は時計（ClockInterface）から1回だけ取り、コントローラーにも today() で渡す
 *   （入力の日付の確認と、読み取り専用の年度の判定で、同じ「今日」を使う。0 時ちょうどをまたいでも食い違わないように）
 *   授業・クラスの担当かは、ルートの ->can(...)（SubjectPolicy・SchoolClassPolicy）で、このチェックの前に確かめる
 */
abstract class AttendanceDateRequest extends FormRequest
{
    private ?CarbonImmutable $today = null;

    public function authorize(): bool
    {
        return true; // 担当の授業・受け持ちのクラスかは、ルートの ->can(...) で確かめ済み
    }

    /** @return array<string, array<int, mixed>> */
    public function rules(): array
    {
        return [
            'date' => ['required', 'date_format:Y-m-d', 'before_or_equal:'.$this->today()->toDateString()],
        ];
    }

    // このリクエストの「今日」（0 時）
    public function today(): CarbonImmutable
    {
        return $this->today ??= CarbonImmutable::instance($this->container->make(ClockInterface::class)->now())->startOfDay();
    }

    // 送られてきた日（チェックを通った 'Y-m-d' の 0 時）
    public function attendanceDate(): CarbonImmutable
    {
        return CarbonImmutable::parse($this->string('date')->toString())->startOfDay();
    }
}

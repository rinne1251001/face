<?php

declare(strict_types=1);

namespace App\Actions\Attendance;

use App\Enums\AttendanceStatus;

/**
 * 表から変えた出欠を保存した結果（ApplyManualChanges が返す）
 *   applied   … 変更した件数
 *   conflicts … 画面を開いたあとで、受付やほかの先生が記録を変えていたため、反映しなかったセルと、いまの記録（null は未記録）
 */
final readonly class ManualChangeResult
{
    /** @param  list<array{change: ManualChange, current: AttendanceStatus|null}>  $conflicts */
    public function __construct(
        public int $applied,
        public array $conflicts = [],
    ) {}
}

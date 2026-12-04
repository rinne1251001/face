<?php

declare(strict_types=1);

namespace App\Services\Checkin;

// 記録の結果（画面に返す result の値。face-checkin.js の RESULT_VIEW / RESULT_NOTICE のキーと同じ）
enum CheckinResult: string
{
    case Recorded = 'recorded'; // 今回の受付で記録した（同じ request_id の再送も含む）
    case Already = 'already';   // 先に別の受付や手動で記録済みだった
    case Closed = 'closed';     // どの授業も受付時間の外だった
}
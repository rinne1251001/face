<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use App\Services\Retention\RecordPruning;
use Carbon\CarbonImmutable;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * ふつうのリクエストをきっかけにして、保持期間を過ぎた記録を1日1回消す（RecordPruning）
 *   cron で schedule:run を動かせない環境でも、古い記録が残り続けないようにする
 *   出席受付の通信（入校証・顔認証・使い捨ての値・いまの授業）では、きっかけにしない
 *   （lazy のときは、きっかけのリクエストの中で消すので、受付の返事を遅らせないように）
 *   web グループの最後に入れる（bootstrap/app.php）
 */
final readonly class TriggerRecordPruning
{
    private const SKIP_ROUTES = ['camera.checkin.*', 'camera.lessons', 'teacher.checkin.card', 'teacher.checkin.store', 'teacher.checkin.challenges'];

    public function __construct(private RecordPruning $pruning) {}

    public function handle(Request $request, Closure $next): Response
    {
        $response = $next($request);

        if (! $request->routeIs(...self::SKIP_ROUTES)) {
            $this->pruning->maybeTrigger(CarbonImmutable::now());
        }

        return $response;
    }
}
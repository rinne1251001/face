<?php

declare(strict_types=1);

namespace App\Http\Controllers\Concerns;

use App\Http\Resources\CheckinResource;
use App\Models\Student;
use App\Services\Checkin\CheckinAudit;
use App\Services\Checkin\CheckinReply;
use App\Services\Checkin\OccurredAt;
use Illuminate\Http\JsonResponse;

/**
 * 受付の返事を JSON にする（教室のカメラ・先生の受付で共通）
 *   出席を記録しないで断った返事（CheckinResult::isRefused()）は、受付の監査ログにも残す
 *   （端末の「記録されなかった受付」の一覧は、数日たつかログアウトすると消えるので、あとから調べられるようにサーバーにも残す）
 *   使うクラスは、コンストラクタで private readonly CheckinAudit $audit を受け取る
 */
trait AnswersCheckin
{
    /**
     * @param  string  $requestId  再送を見分けるキー（端末の「記録されなかった受付」と突き合わせられる）
     * @param  array{camera_id: int}|array{teacher_id: int}  $source  受付をした端末
     * @param  OccurredAt  $occurred  かざした・写した時刻（受付時間で決め直す前のもの）
     * @param  Student|null  $student  断った生徒（わからなければ null。監査ログには ID だけを残す）
     */
    private function answer(CheckinReply $reply, string $requestId, array $source, OccurredAt $occurred, ?Student $student, ?string $ip): JsonResponse
    {
        if ($reply->result->isRefused()) {
            $this->audit->refused($reply->result, $requestId, $source, $occurred, $student?->id, $ip);
        }

        return CheckinResource::reply($reply);
    }
}

<?php

declare(strict_types=1);

namespace App\Http\Resources;

use App\Services\Checkin\CheckinReply;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * 受付の返事（先生の受付・教室のカメラの受付で共通の JSON）
 *   { result, message, student?, ...extra }
 *   face-checkin.js は一番上の階層を読むので、data で包まない（$wrap = null）
 *
 * @property CheckinReply $resource
 */
final class CheckinResource extends JsonResource
{
    /** @var string|null */
    public static $wrap = null;

    public function __construct(CheckinReply $reply)
    {
        parent::__construct($reply);
    }

    // コントローラーから使う：return CheckinResource::reply($reply);
    public static function reply(CheckinReply $reply, int $status = 200): JsonResponse
    {
        return (new self($reply))->response()->setStatusCode($status);
    }

    /** @return array<string, mixed> */
    public function toArray(Request $request): array
    {
        $reply = $this->resource;

        return [
            'result' => $reply->result->value,
            'message' => $reply->message,
            // 生徒が分からない結果（登録されていない入校証・該当者なし など）では、student を出さない
            ...($reply->student !== null ? ['student' => $reply->student] : []),
            ...$reply->extra,
        ];
    }
}

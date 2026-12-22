<?php

declare(strict_types=1);

namespace App\Services\Retention;

use App\Models\FaceSample;
use App\Services\Face\FaceImageStore;
use Illuminate\Support\Facades\Log;
use Psr\Clock\ClockInterface;

/**
 * データベースに行がない顔写真のファイルを消す（1日1回。RecordPruner）
 *   顔写真は、行を保存するより前にファイルを置き、行を消したあとでファイルを消す。その間にプロセスが止まる
 *   （時間切れ・メモリ不足・サーバーの再起動など）と、だれのものでもないファイルが残り、保持期間を過ぎても消えない
 *   ・GRACE_SECONDS 秒より新しいファイルは消さない（いま登録している途中かもしれない）
 *   ・写真の行が1つもないときは、何も消さずにログに残す（つなぐデータベースを間違えた・作り直した直後に、写真を全部消してしまわないように）
 */
final readonly class OrphanFaceImages
{
    private const GRACE_SECONDS = 24 * 3600;

    public function __construct(
        private FaceImageStore $images,
        private ClockInterface $clock,
    ) {}

    // 消した数を返す
    public function prune(): int
    {
        // ファイルの一覧を先に読む（あとから読むと、そのあいだに登録された写真が「行がない」ように見える）
        $files = $this->images->paths();
        if ($files === []) {
            return 0;
        }

        $known = array_fill_keys(
            array_filter(FaceSample::query()->whereNotNull('image_path')->pluck('image_path')->all(), is_string(...)),
            true,
        );
        if ($known === []) {
            Log::warning('顔写真のファイルがありますが、データベースに写真の行が1つもないため、消しませんでした。データベースを作り直したのなら、手で消してください。', [
                'files' => count($files),
            ]);

            return 0;
        }

        $limit = $this->clock->now()->getTimestamp() - self::GRACE_SECONDS;
        $orphans = array_values(array_filter($files, function (string $path) use ($known, $limit): bool {
            if (isset($known[$path])) {
                return false;
            }
            $modifiedAt = $this->images->modifiedAt($path);

            return $modifiedAt !== null && $modifiedAt < $limit;
        }));
        if ($orphans !== []) {
            $this->images->delete($orphans);
            Log::warning('データベースに行がない顔写真のファイルを消しました。', ['files' => count($orphans)]);
        }

        return count($orphans);
    }
}

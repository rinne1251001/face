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
 *   ・時間切れ（$deadline）になったら、そこでやめる。残りは、次に呼ばれたときに続ける（消し終えた分は、もうファイルがないので進む）
 *   ・写真の行が1つもないときは、何も消さずにログに残す（つなぐデータベースを間違えた・作り直した直後に、写真を全部消してしまわないように）
 */
final readonly class OrphanFaceImages
{
    private const GRACE_SECONDS = 24 * 3600;

    private const CHUNK = 100; // 何ファイルごとに消して、時間切れか調べるか

    public function __construct(
        private FaceImageStore $images,
        private ClockInterface $clock,
    ) {}

    /**
     * @param  float|null  $deadline  この時刻（microtime(true)）を過ぎたらやめる（null なら、すべて調べ終えるまで）
     * @return bool すべて調べ終えたか
     */
    public function prune(?float $deadline = null): bool
    {
        if (self::expired($deadline)) {
            return false;
        }

        // ファイルの一覧を先に読む（あとから読むと、そのあいだに登録された写真が「行がない」ように見える）
        $files = $this->images->paths();
        if ($files === []) {
            return true;
        }

        $known = array_fill_keys(
            array_filter(FaceSample::query()->whereNotNull('image_path')->pluck('image_path')->all(), is_string(...)),
            true,
        );
        if ($known === []) {
            Log::warning('顔写真のファイルがありますが、データベースに写真の行が1つもないため、消しませんでした。データベースを作り直したのなら、手で消してください。', [
                'files' => count($files),
            ]);

            return true;
        }

        $unknown = array_values(array_filter($files, static fn (string $path): bool => ! isset($known[$path])));
        $limit = $this->clock->now()->getTimestamp() - self::GRACE_SECONDS;
        $deleted = 0;
        $done = true;
        foreach (array_chunk($unknown, self::CHUNK) as $chunk) {
            if (self::expired($deadline)) {
                $done = false;
                break;
            }
            $orphans = array_values(array_filter($chunk, function (string $path) use ($limit): bool {
                $modifiedAt = $this->images->modifiedAt($path);

                return $modifiedAt !== null && $modifiedAt < $limit;
            }));
            $this->images->delete($orphans);
            $deleted += count($orphans);
        }
        if ($deleted > 0) {
            Log::warning('データベースに行がない顔写真のファイルを消しました。', ['files' => $deleted]);
        }

        return $done;
    }

    /** @phpstan-impure 時刻で決まるので、同じ引数でも結果が変わる */
    private static function expired(?float $deadline): bool
    {
        return $deadline !== null && microtime(true) >= $deadline;
    }
}

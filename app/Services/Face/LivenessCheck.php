<?php

declare(strict_types=1);

namespace App\Services\Face;

// なりすまし対策の判定（写真・スマホの画面・録画をカメラに向けたものを断る）
//   real … 本物の顔らしさ（Human の antispoof。0〜1）／ live … 生きた顔らしさ（Human の liveness。0〜1）
//   ブラウザ（face-engine.js）も同じ基準で判定するが、判定を飛ばした古い画面や書き換えた画面からの送信もあるので、サーバーでも確かめる
//   基準は config/face.php の min_real・min_live（ブラウザの face-quality.js の minReal・minLive と同じ値にする）
final readonly class LivenessCheck
{
    private float $minReal;

    private float $minLive;

    // 引数を省くと config の値を使う（テストでは値を直接渡せる）
    public function __construct(?float $minReal = null, ?float $minLive = null)
    {
        $this->minReal = $minReal ?? config()->float('face.min_real', 0.6);
        $this->minLive = $minLive ?? config()->float('face.min_live', 0.6);
    }

    // #[\NoDiscard] … 戻り値を使わずに呼ぶと、PHP 8.5 が警告を出す（判定の結果を見落とさないように）
    #[\NoDiscard('なりすまし対策の判定結果を見ないと、判定を飛ばしてしまいます')]
    public function passes(float $real, float $live): bool
    {
        return $real >= $this->minReal && $live >= $this->minLive;
    }
}

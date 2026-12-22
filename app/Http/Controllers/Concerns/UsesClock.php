<?php

declare(strict_types=1);

namespace App\Http\Controllers\Concerns;

use Carbon\CarbonImmutable;
use Illuminate\Support\Carbon;

/**
 * 判定に使う「いま」と、入力の日付の読み方（出欠の表を扱うコントローラーで共通）
 *   使うクラスは、コンストラクタで private readonly ClockInterface $clock を受け取る
 *   （テストでは、固定した時計をコンテナに結びつければ、その時刻で動く）
 *   now() は1回のリクエストで1回だけ呼び、変数に入れて使う（受付終了の分や 0 時ちょうどをまたいでも、同じ画面の中で判定が食い違わないように）
 *   日付は CarbonImmutable で扱う（変更できる Carbon は、addDay() などで元の日付まで書き換えてしまう）
 *   週のカレンダー（WeekTimetable）だけは、変更できる Carbon を受け取るので calendarToday() を使う
 */
trait UsesClock
{
    // いまの時刻（PSR-20 の時計から）
    private function now(): CarbonImmutable
    {
        return CarbonImmutable::instance($this->clock->now());
    }

    // 週のカレンダー（WeekTimetable::build() など）に渡す、今日の 0 時（変更できる Carbon。呼ぶたびに別のもの）
    private function calendarToday(): Carbon
    {
        return Carbon::instance($this->now())->startOfDay();
    }

    // 'Y-m-d' の文字列を、その日の 0 時にする（入力のチェックで date_format:Y-m-d を確かめたあとの値を渡す）
    private static function day(string $date): CarbonImmutable
    {
        return CarbonImmutable::parse($date)->startOfDay();
    }
}

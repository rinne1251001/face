<?php

declare(strict_types=1);

namespace App\Casts;

use Carbon\CarbonImmutable;
use DateTimeInterface;
use Illuminate\Contracts\Database\Eloquent\CastsAttributes;
use Illuminate\Database\Eloquent\Model;
use InvalidArgumentException;

/**
 * ミリ秒まで残す日時（timestamp(3)・dateTime(3) の列）
 *   Eloquent の 'immutable_datetime' は、保存するときに秒までの形（Y-m-d H:i:s）にするので、列がミリ秒まで持てても .000 になる
 *   モデルの $dateFormat を変えると、秒までの列（created_at など）にもミリ秒を送ることになり、MySQL が四捨五入して
 *   1秒先の時刻になることがあるので、ミリ秒の列だけにこのキャストを付ける
 *   モデルを通さずに保存・比較するとき（insert()・クエリの update()・where()）は、キャストが効かないので format() を使う
 *
 * @implements CastsAttributes<CarbonImmutable|null, mixed>
 */
final class MillisecondDateTime implements CastsAttributes
{
    private const FORMAT = 'Y-m-d H:i:s.v';

    public static function format(DateTimeInterface $value): string
    {
        return $value->format(self::FORMAT);
    }

    /** @param  array<string, mixed>  $attributes */
    public function get(Model $model, string $key, mixed $value, array $attributes): ?CarbonImmutable
    {
        return is_string($value) ? CarbonImmutable::parse($value) : null;
    }

    /** @param  array<string, mixed>  $attributes */
    public function set(Model $model, string $key, mixed $value, array $attributes): ?string
    {
        return match (true) {
            $value === null => null,
            $value instanceof DateTimeInterface => self::format($value),
            is_string($value) => self::format(CarbonImmutable::parse($value)),
            default => throw new InvalidArgumentException("{$key} は日時にしてください。"),
        };
    }
}

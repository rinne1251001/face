<?php

declare(strict_types=1);

namespace App\Http\Requests\Concerns;

use Illuminate\Support\Arr;

/**
 * チェックを通った ID の配列（class_ids[]・subject_ids[] など）を、数字の配列で取り出す
 *   チェックボックスを1つも選んでいなければ送られてこないので、空の配列にする
 *   使うクラスは FormRequest（safe() を使う）
 */
trait ReadsIds
{
    /** @return list<int> */
    protected function validatedIds(string $key): array
    {
        return array_values(array_map('intval', array_filter(Arr::wrap($this->safe()->input($key, [])), 'is_numeric')));
    }
}

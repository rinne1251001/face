<?php

declare(strict_types=1);

namespace App\Support;

use Illuminate\Contracts\Validation\Validator;
use Illuminate\Http\Request;
use Illuminate\Support\Arr;
use Illuminate\Support\Str;
use Illuminate\Validation\Validator as LaravelValidator;

// 入力エラーで前の画面に戻すときの「前回の入力」（画面の old('name') で使うもの）
//   文字や数字が入るはずの欄に配列が送られてきたら（ブラウザの開発ツールで name[]=x のように書き換えたときなど）、
//   その欄は前回の入力として戻さない。戻すと、画面の {{ old('name') }} が配列を表示しようとして 500 エラーになるため
//   配列を受け付ける欄（ルールに 'array' がある欄。授業のチェックボックスなど）は、そのまま戻す
class OldInput
{
    // 前回の入力として戻さない欄（Laravel の標準と同じ。パスワードは戻さない）
    public const DONT_FLASH = ['current_password', 'password', 'password_confirmation'];

    /** @return array<string, mixed> */
    public static function from(Request $request, Validator $validator): array
    {
        $input = Arr::except($request->input(), self::DONT_FLASH);

        // その欄のルール（students.*.name のような * は、送られた行の数だけ students.0.name … に展開する）
        //   入力エラーになった検証そのものからは、exclude_if などで飛ばした欄のルールが消えているので、
        //   コピーに送られた入力を入れ直して、ルールを作り直す（もとの検証やエラーの文には影響しない）
        $rules = [];
        if ($validator instanceof LaravelValidator) {
            $rules = (clone $validator)->setData($input)->getRules();
        }
        foreach ($rules as $key => $keyRules) {
            if (is_array(Arr::get($input, $key)) && ! self::acceptsArray($keyRules)) {
                Arr::forget($input, $key);
            }
        }

        return $input;
    }

    // ルールに 'array'（または 'list'）があるか
    /** @param  array<int, mixed>  $rules */
    private static function acceptsArray(array $rules): bool
    {
        foreach ($rules as $rule) {
            if (is_string($rule) && in_array(Str::before($rule, ':'), ['array', 'list'], true)) {
                return true;
            }
        }

        return false;
    }
}

<?php

declare(strict_types=1);

namespace App\Support;

use InvalidArgumentException;

/**
 * LIKE 検索のパターンと SQL（入力の % と _ を、ワイルドカードではなく「その文字」として探す）
 *   where('name', 'like', "%{$q}%") のままだと、「_」1文字の検索で全件に当たり、「%」で検索の意味が変わる。
 *   エスケープ文字は「!」にする。MySQL・PostgreSQL・SQLite のどれでも ESCAPE '!' と同じ書き方で使えるため
 *   （「\」は SQLite の ESCAPE に書けず、MySQL では文字列の中でさらにエスケープが要る）
 *
 * 使い方：
 *   $like = Like::contains($q);
 *   $query->whereRaw(Like::sql('name'), [$like])->orWhereRaw(Like::sql('furigana'), [$like]);
 */
final class Like
{
    public const ESCAPE = '!';

    // 列名として受け付ける形（「列」か「テーブル.列」。SQL に埋め込むので、それ以外は例外にする）
    private const COLUMN_PATTERN = '/^[A-Za-z_][A-Za-z0-9_]*(\.[A-Za-z_][A-Za-z0-9_]*)?$/';

    // 部分一致のパターン（例：「1_A」→「%1!_A%」）
    public static function contains(string $value): string
    {
        return '%'.self::escape($value).'%';
    }

    // 前方一致のパターン（例：「2026_」→「2026!_%」）
    public static function startsWith(string $value): string
    {
        return self::escape($value).'%';
    }

    // %・_・エスケープ文字そのものを、エスケープする（strtr は置き換えた結果を置き換え直さない）
    public static function escape(string $value): string
    {
        return strtr($value, [
            self::ESCAPE => self::ESCAPE.self::ESCAPE,
            '%' => self::ESCAPE.'%',
            '_' => self::ESCAPE.'_',
        ]);
    }

    /**
     * whereRaw()・orWhereRaw() に渡す SQL（値は ? にバインドする）
     *   列名は、コードに書いた文字だけを渡す（画面からの値を渡さない）
     *
     * @param  literal-string  $column
     * @return literal-string
     */
    public static function sql(string $column): string
    {
        if (preg_match(self::COLUMN_PATTERN, $column) !== 1) {
            throw new InvalidArgumentException("LIKE の列名が正しくありません：{$column}");
        }

        return $column." like ? escape '".self::ESCAPE."'";
    }
}

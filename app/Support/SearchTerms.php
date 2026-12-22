<?php

declare(strict_types=1);

namespace App\Support;

use Illuminate\Contracts\Session\Session;
use Illuminate\Support\Str;

/**
 * 一覧の検索の文字（生徒の名前・学籍番号・IDm など）を、URL に出さずに、セッションに置いておく
 *   URL に入れると、Web サーバーのアクセスログ・ブラウザの履歴・共有したリンクに、個人情報が残ってしまう
 *   検索フォームは POST で送り（Admin\SearchController）、URL には、ここが返すキー（?search=乱数）だけを付ける
 *   キーで引けるのは、そのログイン（セッション）の中だけ。ほかの人にリンクを渡しても、検索の文字はわからない
 *   新しいものから MAX 件だけ残す（いくつかの画面を開いたまま、ブラウザの「戻る」で戻っても、しばらくは使える）
 */
final readonly class SearchTerms
{
    // 検索の文字の長さの上限（入力のチェックで使う）
    public const MAX_LENGTH = 100;

    private const SESSION_KEY = 'search_terms';

    private const MAX = 20;

    public function __construct(private Session $session) {}

    /**
     * 検索の文字を置いて、URL に付けるキーを返す（同じ一覧で同じ文字なら、同じキー）
     *
     * @param  string  $list  どの一覧か（ほかの一覧のキーでは引けない）
     */
    public function remember(string $list, string $term): string
    {
        $terms = $this->all();
        $key = array_search([$list, $term], $terms, true);
        $key = is_string($key) ? $key : Str::random(16);

        unset($terms[$key]); // 使ったものを、いちばん新しい位置に置き直す
        $terms[$key] = [$list, $term];
        $this->session->put(self::SESSION_KEY, array_slice($terms, -self::MAX, null, true));

        return $key;
    }

    // キーの検索の文字（ない・ほかの一覧のキー・古くて消えた なら null）
    public function find(string $list, string $key): ?string
    {
        [$owner, $term] = $this->all()[$key] ?? [null, null];

        return $owner === $list ? $term : null;
    }

    /** @return array<string, array{string, string}> キー => [一覧, 検索の文字]（古い順） */
    private function all(): array
    {
        $terms = [];
        foreach ((array) $this->session->get(self::SESSION_KEY, []) as $key => $value) {
            if (is_array($value) && is_string($value[0] ?? null) && is_string($value[1] ?? null)) {
                $terms[(string) $key] = [$value[0], $value[1]];
            }
        }

        return $terms;
    }
}

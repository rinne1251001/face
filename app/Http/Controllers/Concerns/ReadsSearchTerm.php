<?php

declare(strict_types=1);

namespace App\Http\Controllers\Concerns;

use App\Support\SearchTerms;
use Illuminate\Http\Request;
use Illuminate\Support\Arr;

/**
 * 一覧の検索の文字を、URL のキー（?search=）から読む（Admin\SearchController が置いたもの）
 */
trait ReadsSearchTerm
{
    private const NOT_KEPT = '検索の条件が残っていないため、検索しないで表示しています。もう一度検索してください。';

    /**
     * @param  'students'|'cards'|'faces'|'lookalikes'|'matches'  $list
     * @return string 検索の文字（検索していなければ ''）
     */
    private function searchTerm(Request $request, string $list): string
    {
        // 前の版の URL（?q=文字。ブックマークなど）：文字を取り除いた URL で開き直す（リンクや履歴に引き継がない）
        if ($request->query->has('q')) {
            $filters = Arr::query(Arr::except($request->query->all(), ['q', 'page']));
            abort(redirect()->to($request->url().($filters === '' ? '' : "?{$filters}"))->with('status', self::NOT_KEPT));
        }

        $key = $request->query('search');
        if (! is_string($key) || $key === '') {
            return '';
        }

        $term = app(SearchTerms::class)->find($list, $key);
        if ($term === null && ! $request->ajax()) {
            // ログインし直した・前に保存したリンクから開いた など（黙って全員を出すと、検索の結果だと思ってしまうため）
            $request->session()->now('status', self::NOT_KEPT);
        }

        return $term ?? '';
    }
}

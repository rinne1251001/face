<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Http\Requests\Admin\SearchRequest;
use App\Support\SearchTerms;
use Illuminate\Http\RedirectResponse;
use Symfony\Component\HttpFoundation\Response;

// 個人情報で検索する一覧（生徒・入校証・顔写真・そっくり・照合ログ）の、検索フォームの送り先
//   検索の文字はセッションに置き（SearchTerms）、URL にはキーと絞り込みだけを付けて、一覧へ移る
//   一覧は、キーから検索の文字を読む（ReadsSearchTerm）
class SearchController extends Controller
{
    // {list}（ルートの引数） => 一覧のルート名
    public const LISTS = [
        'students' => 'admin.students.index',
        'cards' => 'admin.cards.index',
        'faces' => 'admin.faces.index',
        'lookalikes' => 'admin.faces.lookalikes',
        'matches' => 'admin.matches.index',
    ];

    public function store(SearchRequest $request, SearchTerms $terms, string $list): RedirectResponse
    {
        $route = self::LISTS[$list] ?? abort(404);
        $term = $request->term();
        $query = $request->filters();
        if ($term !== '') {
            $query['search'] = $terms->remember($list, $term);
        }

        // 303：移る先は GET で開く（再読み込みしても、検索を送り直さない）
        return redirect()->route($route, $query, Response::HTTP_SEE_OTHER);
    }
}

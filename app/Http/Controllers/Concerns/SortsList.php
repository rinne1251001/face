<?php

declare(strict_types=1);

namespace App\Http\Controllers\Concerns;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;

// 一覧の並び替え（URL の ?sort=キー&direction=asc|desc を読んで orderBy する）
// 使い方：コントローラーで use SortsList; と書いて、$this->applySort(...) を呼ぶ
trait SortsList
{
    /**
     * @template TModel of \Illuminate\Database\Eloquent\Model
     *
     * @param  Builder<TModel>  $query  並び替えるクエリ（どのモデルのクエリでも使える）
     * @param  array<string, mixed>  $columns  並び替えできる列（キー => 列名 または サブクエリ。null なら、比べる値がないので並び替えを付けない）
     * @param  string  $defaultDirection  URL に向きがないときの向き（照合ログのように「新しい順」から始めたいときは 'desc'）
     * @return array{0: string, 1: 'asc'|'desc'} [実際に使った列のキー, 'asc' か 'desc']
     */
    protected function applySort(Builder $query, Request $request, array $columns, string $default, string $defaultDirection = 'asc'): array
    {
        // $columns にあるキーしか使わない（URL に好きな列名を書かれても大丈夫なように）
        $sort = $request->query('sort');
        if (! is_string($sort) || ! array_key_exists($sort, $columns)) {
            $sort = $default;
        }
        // 向き：URL の値が asc か desc ならそれ。なければ（または、ほかの値なら）$defaultDirection
        $direction = match ($request->query('direction')) {
            'asc' => 'asc',
            'desc' => 'desc',
            default => $defaultDirection === 'desc' ? 'desc' : 'asc',
        };

        if ($columns[$sort] !== null) {
            $query->orderBy($columns[$sort], $direction);
        }

        return [$sort, $direction];
    }
}

<?php

declare(strict_types=1);

namespace App\Http\Requests\Admin;

use App\Support\SearchTerms;
use Illuminate\Foundation\Http\FormRequest;

/**
 * 一覧の検索フォームから送られてくる値のチェック（Admin\SearchController）
 *   q … 検索の文字（個人情報なので、URL には出さない）
 *   ほかの値（年度・絞り込み・並び順）は、一覧の URL にそのまま付ける。正しい値かは、一覧の画面が確かめる
 */
class SearchRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true; // 管理者かは、ルートの auth:admin で確かめ済み
    }

    /** @return array<string, list<string>> */
    public function rules(): array
    {
        return ['q' => ['nullable', 'string', 'max:'.SearchTerms::MAX_LENGTH]];
    }

    /** @return array<string, string> */
    public function attributes(): array
    {
        return ['q' => '検索の文字'];
    }

    public function term(): string
    {
        return trim($this->string('q')->toString());
    }

    /**
     * 一覧の URL に付ける絞り込み（空の値・ページは付けない。検索・絞り込みを変えたら、1ページ目から出す）
     *
     * @return array<string, string>
     */
    public function filters(): array
    {
        $filters = [];
        foreach ($this->except(['_token', '_method', 'q', 'search', 'page']) as $name => $value) {
            if (is_string($value) && $value !== '') {
                $filters[(string) $name] = $value;
            }
        }

        return $filters;
    }
}

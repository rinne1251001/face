<?php

declare(strict_types=1);

namespace Tests\Feature\Security;

use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * 画面（resources/views）に、CSP で止められるインラインのコードを書いていないか（config/security.php を enforce にできるように）
 *   ・<script>・<style> を直接書くときは nonce="{{ Vite::cspNonce() }}" を付ける
 *   ・onclick・onsubmit・onchange などは書かない（data-confirm-message・data-submit-on-change。resources/js/app.js）
 *   試作の画面（resources/views/tests と、そこでだけ使うレイアウト）はルートがないので除く
 */
class InlineCodeTest extends TestCase
{
    private const SKIP = ['tests/', 'layouts/marumo.blade.php', 'layouts/toduka.blade.php'];

    /** @return iterable<string, array{0: string}> */
    public static function views(): iterable
    {
        $root = dirname(__DIR__, 3).'/resources/views/';
        $files = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($root, \FilesystemIterator::SKIP_DOTS));
        foreach ($files as $file) {
            $path = $file instanceof \SplFileInfo ? $file->getPathname() : '';
            // Windows では区切りが \ になるので、/ にそろえてから比べる（SKIP は / で書いてある）
            $relative = str_replace('\\', '/', substr($path, strlen($root)));
            if (! str_ends_with($relative, '.blade.php') || array_filter(self::SKIP, fn (string $skip) => str_starts_with($relative, $skip)) !== []) {
                continue;
            }
            yield $relative => [$path];
        }
    }

    #[DataProvider('views')]
    public function test_view_has_no_inline_code_without_nonce(string $path): void
    {
        $html = (string) file_get_contents($path);

        preg_match_all('/<(script|style)\b[^>]*>/i', $html, $tags);
        foreach ($tags[0] as $tag) {
            if (str_contains($tag, ' src=')) {
                continue; // ファイルを読む <script src> は、読み込み先の決まりで扱う
            }
            $this->assertStringContainsString('nonce="{{ Vite::cspNonce() }}"', $tag, "nonce がない：{$tag}");
        }

        $this->assertDoesNotMatchRegularExpression('/\son[a-z]+\s*=/i', $html, 'onclick などのインラインのイベントは書かない（data 属性にする）');
        $this->assertStringNotContainsString('javascript:', $html);
    }
}

<?php

declare(strict_types=1);

namespace App\Logging;

/**
 * ログに書く文から、個人を特定できる値を伏せる（RedactingLineFormatter・RedactingFormatter が、書く直前の文に使う。Slack などは RedactingProcessor）
 *   ・入校証の IDm（16桁の16進数）
 *       例外のスタックトレースでは、引数の文字列が15文字で切られる（'0123456789ABCDE...'）ので、15桁も伏せる
 *       前後に英数字が続く値（sha256 などの長いハッシュ・UUID の一部）は伏せない
 *   ・MySQL・MariaDB の一意制約違反のメッセージに入る値（Duplicate entry '…' for key …）
 *   SQL に埋め込まれる値（氏名など）は、データベースの設定で、例外のメッセージに入れないようにしている
 *   （config/database.php の mask_bindings_in_exception_messages）
 */
final class SensitiveText
{
    public const IDM_MASK = '[IDm]';

    public const VALUE_MASK = '[値]';

    private const IDM_PATTERN = '/(?<![0-9A-Za-z])[0-9A-Fa-f]{15,16}(?![0-9A-Za-z])/';

    private const DUPLICATE_ENTRY_PATTERN = "/Duplicate entry '.*?' for key/s";

    public static function redact(string $text): string
    {
        $text = preg_replace(self::IDM_PATTERN, self::IDM_MASK, $text) ?? $text;

        return preg_replace(self::DUPLICATE_ENTRY_PATTERN, "Duplicate entry '".self::VALUE_MASK."' for key", $text) ?? $text;
    }

    // 配列なら、中の文（キーも）を全部伏せる。文でない値（数字など）は、そのまま
    public static function redactAll(mixed $value): mixed
    {
        if (is_string($value)) {
            return self::redact($value);
        }
        if (! is_array($value)) {
            return $value;
        }

        $redacted = [];
        foreach ($value as $key => $item) {
            $redacted[is_string($key) ? self::redact($key) : $key] = self::redactAll($item);
        }

        return $redacted;
    }
}

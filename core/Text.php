<?php
declare(strict_types=1);

namespace MF;

/**
 * 日本語（UTF-8）の文字列処理。バイト単位の関数（trim・substr・strlen）を日本語に使わないための窓口。
 */
final class Text
{
    /** 前後の空白を取り除く。PHP の trim() が取らない全角スペース（U+3000）やノーブレークスペースも取る */
    public static function trim(string $s): string
    {
        return preg_replace('/^[\s\x{3000}\x{00A0}\x{FEFF}]+|[\s\x{3000}\x{00A0}\x{FEFF}]+$/u', '', $s) ?? trim($s);
    }

    /** 文字数（バイト数ではない） */
    public static function length(string $s): int
    {
        return mb_strlen($s, 'UTF-8');
    }

    /** 文字単位で切り出す。切った場合は末尾に $ellipsis を付ける（文字化けしない） */
    public static function truncate(string $s, int $max, string $ellipsis = '…'): string
    {
        if (mb_strlen($s, 'UTF-8') <= $max) {
            return $s;
        }
        $keep = max(0, $max - mb_strlen($ellipsis, 'UTF-8'));
        return self::trim(mb_substr($s, 0, $keep, 'UTF-8')) . $ellipsis;
    }

    /**
     * 改行を含む文章を1行にする。日本語（非 ASCII 文字）どうしの間の改行・空白は詰め、英数字の間だけ半角スペースにする
     * （YAML の折り返し `>` で「提供する。 特定の」のような余計な空白が入るのを防ぐ）
     */
    public static function oneLine(string $s): string
    {
        $s = preg_replace('/(?<=[^\x00-\x7F])[ \t\r\n]+(?=[^\x00-\x7F])/u', '', $s) ?? $s;
        $s = preg_replace('/[ \t\r\n]+/u', ' ', $s) ?? $s;
        return self::trim($s);
    }

    /** 空でない（空白だけでもない）か */
    public static function filled(string $s): bool
    {
        return self::trim($s) !== '';
    }
}

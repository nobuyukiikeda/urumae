<?php
declare(strict_types=1);

namespace MF;

/**
 * 文字 bigram の Jaccard 係数による類似度（日本語でも形態素解析なしで使える）。
 */
final class Similarity
{
    public static function normalize(string $s): string
    {
        $s = mb_convert_kana($s, 'asKV', 'UTF-8');
        $s = mb_strtolower($s, 'UTF-8');
        // 記号・空白を除く（文字と数字だけ残す）
        return preg_replace('/[^\p{L}\p{N}]+/u', '', $s) ?? $s;
    }

    /** @return array<string,true> */
    public static function bigrams(string $s): array
    {
        $chars = mb_str_split(self::normalize($s), 1, 'UTF-8');
        $n = count($chars);
        $set = [];
        if ($n === 1) {
            $set[$chars[0]] = true;
        }
        for ($i = 0; $i < $n - 1; $i++) {
            $set[$chars[$i] . $chars[$i + 1]] = true;
        }
        return $set;
    }

    public static function score(string $a, string $b): float
    {
        return self::jaccard(self::bigrams($a), self::bigrams($b));
    }

    /**
     * $query の bigram のうち $other にも含まれる割合（短いタイトル案と長い既存タイトルの比較向け）。
     */
    public static function coverage(string $query, string $other): float
    {
        $a = self::bigrams($query);
        $b = self::bigrams($other);
        return $a === [] ? 0.0 : count(array_intersect_key($a, $b)) / count($a);
    }

    /**
     * @param array<string,true> $a
     * @param array<string,true> $b
     */
    public static function jaccard(array $a, array $b): float
    {
        if ($a === [] || $b === []) {
            return 0.0;
        }
        $inter = count(array_intersect_key($a, $b));
        $union = count($a + $b);
        return $union === 0 ? 0.0 : $inter / $union;
    }
}

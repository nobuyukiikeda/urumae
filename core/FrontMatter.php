<?php
declare(strict_types=1);

namespace MF;

use Symfony\Component\Yaml\Exception\ParseException;
use Symfony\Component\Yaml\Yaml;

/**
 * YAML front matter 付き Markdown の読み書き。
 */
final class FrontMatter
{
    /**
     * @return array{0: array<string,mixed>, 1: string, 2: ?string} [meta, body, parseError]
     */
    public static function parse(string $raw): array
    {
        if (!mb_check_encoding($raw, 'UTF-8')) {
            // u フラグ付きの正規表現は不正な UTF-8 を扱えないため、先にはっきりエラーにする
            return [[], '', 'ファイルが UTF-8 ではありません（文字コードを UTF-8 にして保存してください）'];
        }
        $raw = str_replace("\r\n", "\n", $raw);
        $raw = preg_replace('/^\x{FEFF}/u', '', $raw) ?? $raw; // BOM
        if (!preg_match('/\A---\n(.*?)\n---[ \t]*(?:\n|\z)(.*)\z/su', $raw, $m)) {
            return [[], $raw, 'front matter がありません'];
        }
        try {
            $meta = Yaml::parse($m[1]);
        } catch (ParseException $ex) {
            return [[], $m[2], 'front matter の YAML が不正です: ' . $ex->getMessage()];
        }
        return [is_array($meta) ? $meta : [], $m[2], null];
    }

    /**
     * front matter のうち指定キーの行だけを書き換える（他の行と書式は保つ）。
     * キーが無ければ front matter の末尾に追加する。
     * @param array<string,string> $fields key => YAML 表現済みの値
     */
    public static function updateFields(string $raw, array $fields): string
    {
        $nl = str_contains($raw, "\r\n") ? "\r\n" : "\n";
        $norm = str_replace("\r\n", "\n", $raw);
        if (!preg_match('/\A---\n(.*?)\n---[ \t]*(\n|\z)/su', $norm, $m, PREG_OFFSET_CAPTURE)) {
            throw new \RuntimeException('front matter がありません');
        }
        $fm = $m[1][0];
        $rest = substr($norm, strlen($m[0][0]));
        foreach ($fields as $key => $value) {
            $re = '/^' . preg_quote($key, '/') . ':[^\n]*$/mu';
            $line = $key . ': ' . $value;
            if (preg_match($re, $fm)) {
                $fm = preg_replace($re, str_replace(['\\', '$'], ['\\\\', '\\$'], $line), $fm, 1) ?? $fm;
            } else {
                $fm .= "\n" . $line;
            }
        }
        $out = "---\n" . $fm . "\n---" . $m[2][0] . $rest;
        return $nl === "\n" ? $out : str_replace("\n", "\r\n", $out);
    }

    /** YAML の日時（int / DateTime / 文字列）を UNIX 時刻に */
    public static function toTimestamp(mixed $v): ?int
    {
        if ($v === null || $v === '') {
            return null;
        }
        if (is_int($v)) {
            return $v;
        }
        if ($v instanceof \DateTimeInterface) {
            return $v->getTimestamp();
        }
        if (is_string($v)) {
            $ts = strtotime($v);
            return $ts === false ? null : $ts;
        }
        return null;
    }
}

<?php
declare(strict_types=1);

/**
 * CLI 共通処理。各ツールは `php tools/<name>.php ...` で実行する。
 */

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

require_once dirname(__DIR__) . '/core/bootstrap.php';

/**
 * 引数を [位置引数, --オプション] に分ける。
 * @return array{0:list<string>,1:array<string,string|bool>}
 */
function mf_args(array $argv): array
{
    $pos = [];
    $opt = [];
    foreach (array_slice($argv, 1) as $a) {
        if (preg_match('/^--([a-z0-9-]+)(?:=(.*))?$/su', $a, $m)) {
            $opt[$m[1]] = $m[2] ?? true;
        } else {
            $pos[] = $a;
        }
    }
    $GLOBALS['mf_json'] = isset($opt['json']);
    return [$pos, $opt];
}

function mf_fail(string $msg, int $code = 1): never
{
    fwrite(STDERR, $msg . PHP_EOL);
    exit($code);
}

/**
 * 作業対象のサイトを読み込む。$slug が null・空なら .mf-site → sites/ に1つだけのサイト の順に決める（core/Sites.php）。
 * $writes が true（ファイルを書き換えるツール）なら、最初に「対象サイト：<サイト名>（<slug>）」を表示する。
 * 読むだけのツールでも、slug を省略したときは同じ表示を STDERR に出す（どのサイトを見ているか取り違えないように）。
 */
function mf_site(?string $slug, string $usage, bool $writes = false): MF\Site
{
    try {
        $r = MF\Sites::resolve($slug, MF_ROOT);
        $site = MF\Site::load($r['slug']);
    } catch (Throwable $e) {
        mf_fail($e->getMessage() . "\n使い方: {$usage}");
    }
    if ($writes || $r['source'] !== MF\Sites::SOURCE_ARG) {
        mf_announce($site, $r['source'], $writes && empty($GLOBALS['mf_json']) ? STDOUT : STDERR);
    }
    return $site;
}

/**
 * 位置引数の先頭が slug かどうかを $hasSlug で受け取り、省略されていれば決めた slug を先頭に補う
 * （slug の後ろにも位置引数があるツール用。以降は $pos[0] を slug として扱える）。
 * @param list<string> $pos
 */
function mf_site_pos(array &$pos, bool $hasSlug, string $usage, bool $writes = false): MF\Site
{
    $site = mf_site($hasSlug ? $pos[0] : null, $usage, $writes);
    if (!$hasSlug) {
        array_unshift($pos, $site->slug);
    }
    return $site;
}

/** @param resource $to */
function mf_announce(MF\Site $site, string $source = MF\Sites::SOURCE_ARG, $to = STDOUT): void
{
    $note = $source === MF\Sites::SOURCE_ARG ? '' : '　※ ' . MF\Sites::sourceLabel($source);
    fwrite($to, "対象サイト：{$site->name()}（{$site->slug}）{$note}" . PHP_EOL);
}

/** Windows のコンソールでも文字化けしにくいよう UTF-8 を宣言 */
if (DIRECTORY_SEPARATOR === '\\' && function_exists('sapi_windows_cp_set')) {
    @sapi_windows_cp_set(65001);
}

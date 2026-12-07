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
    return [$pos, $opt];
}

function mf_fail(string $msg, int $code = 1): never
{
    fwrite(STDERR, $msg . PHP_EOL);
    exit($code);
}

function mf_site(?string $slug, string $usage): MF\Site
{
    if ($slug === null || $slug === '') {
        mf_fail("使い方: {$usage}");
    }
    try {
        return MF\Site::load($slug);
    } catch (Throwable $e) {
        mf_fail($e->getMessage());
    }
}

/** Windows のコンソールでも文字化けしにくいよう UTF-8 を宣言 */
if (DIRECTORY_SEPARATOR === '\\' && function_exists('sapi_windows_cp_set')) {
    @sapi_windows_cp_set(65001);
}

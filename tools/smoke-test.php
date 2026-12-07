<?php
// 使い方: php tools/smoke-test.php [slug] [--initial-url=https://アカウント名.sakura.ne.jp/media-factory] [--timeout=10] [--cainfo=CAバンドル] [--json]
// 本番の URL（site.yml の domain）に実際にリクエストを送り、公開後の状態を確かめる（core/SmokeTest.php）。
//  - https のトップ・記事・カテゴリ・タグ・検索・ツール・sitemap.xml・robots.txt が 200
//  - http は https へ 301 が1回だけ（ループしない）
//  - 初期ドメイン経由の URL は本来のドメインへ 301（--initial-url を指定したとき）
//  - core/・vendor/・tools/・site.yml・state/live.json・cache/index.json・content/ が 403 か 404 で、中身が返らない
//  - 存在しない記事・予約中/ブロック中の記事・サンプル記事が 404
//  - ads.mode が none なら、HTML に adsbygoogle が無い
// 1つでも失敗があれば終了コード 1。どの記事を使うかは、ローカルの cache/index.json（アップロードしたもの）で決める。
// deploy.bat は同期と mark-deployed の後に、これを自動で実行する。
declare(strict_types=1);
require dirname(__DIR__) . '/core/php_check.php';
require __DIR__ . '/_cli.php';

[$pos, $opt] = mf_args($argv);
$site = mf_site($pos[0] ?? null, 'php tools/smoke-test.php [slug] [--initial-url=URL] [--timeout=10] [--cainfo=path] [--json]');
if (!function_exists('curl_init')) {
    mf_fail('PHP の curl 拡張が必要です（php.ini で extension=curl を有効にしてください）');
}
$timeout = max(1, (int)($opt['timeout'] ?? 10));
$cainfo = is_string($opt['cainfo'] ?? null) ? $opt['cainfo'] : null;
$initial = is_string($opt['initial-url'] ?? null) ? $opt['initial-url'] : null;

$fetch = static function (string $url) use ($timeout, $cainfo): array {
    $ch = curl_init($url);
    $location = null;
    curl_setopt_array($ch, [
        CURLOPT_HTTPGET => true,
        CURLOPT_FOLLOWLOCATION => false, // 転送は自分で確かめる
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_CONNECTTIMEOUT => min(5, $timeout),
        CURLOPT_TIMEOUT => $timeout,
        CURLOPT_SSL_VERIFYPEER => true,
        CURLOPT_USERAGENT => 'Mozilla/5.0 (compatible; media-factory-smoketest/1.0)',
        CURLOPT_HTTPHEADER => ['Accept: text/html,application/xhtml+xml,*/*;q=0.8', 'Cache-Control: no-cache'],
        CURLOPT_ENCODING => '',
        CURLOPT_PROTOCOLS => CURLPROTO_HTTP | CURLPROTO_HTTPS,
        CURLOPT_HEADERFUNCTION => static function ($ch, string $line) use (&$location): int {
            if (preg_match('/^Location:\s*(\S+)/iu', $line, $m)) {
                $location = $m[1];
            }
            return strlen($line);
        },
    ]);
    if ($cainfo !== null) {
        curl_setopt($ch, CURLOPT_CAINFO, $cainfo);
    } elseif (ini_get('curl.cainfo') === '' && ini_get('openssl.cafile') === '' && defined('CURLSSLOPT_NATIVE_CA')) {
        curl_setopt($ch, CURLOPT_SSL_OPTIONS, CURLSSLOPT_NATIVE_CA); // Windows の PHP は OS の証明書ストアを使う
    }
    $body = curl_exec($ch);
    $status = (int)curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
    $error = curl_errno($ch) !== 0 ? curl_error($ch) : null;
    curl_close($ch);
    return ['status' => $body === false ? 0 : $status, 'location' => $location, 'body' => is_string($body) ? $body : '', 'error' => $error];
};

$rows = (new MF\SmokeTest($site, $fetch, $initial))->run();
$failed = MF\SmokeTest::failed($rows);
if (isset($opt['json'])) {
    echo json_encode(['site' => $site->slug, 'failed' => $failed, 'results' => $rows],
        JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR), "\n";
    exit($failed > 0 ? 1 : 0);
}
echo "【{$site->slug}】本番の確認（smoke-test）: {$site->baseUrl()}/\n";
foreach ($rows as $r) {
    $mark = $r['ok'] === null ? '[--]' : ($r['ok'] ? '[OK]' : '[NG]');
    echo "{$mark} {$r['item']}" . ($r['url'] !== '' ? "  {$r['url']}" : '') . "\n      {$r['detail']}\n";
}
$skipped = count(array_filter($rows, static fn($r) => $r['ok'] === null));
$passed = count($rows) - $failed - $skipped;
echo "\n成功 {$passed} 件、失敗 {$failed} 件、確かめていない項目 {$skipped} 件\n";
exit($failed > 0 ? 1 : 0);

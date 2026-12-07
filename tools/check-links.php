<?php
// 使い方: php tools/check-links.php [slug] [--timeout=10] [--cainfo=CAバンドルのパス] [--json]
// 記事（draft・予約を含む）・固定ページ・ツールページの外部リンクに HEAD リクエストを送り（だめなら GET）、
// 4xx/5xx・タイムアウト・接続エラー・リダイレクト先を一覧にする。問題があれば終了コード 1。
declare(strict_types=1);
require dirname(__DIR__) . '/core/php_check.php';
require __DIR__ . '/_cli.php';

[$pos, $opt] = mf_args($argv);
$site = mf_site($pos[0] ?? null, 'php tools/check-links.php [slug] [--timeout=10] [--json]');
if (!function_exists('curl_init')) {
    mf_fail('PHP の curl 拡張が必要です');
}
$timeout = max(1, (int)($opt['timeout'] ?? 10));
$GLOBALS['mf_cainfo'] = is_string($opt['cainfo'] ?? null) ? $opt['cainfo'] : null;
$links = (new MF\LinkCollector($site))->collect();

/**
 * @return array{status:int,final:string,redirects:int,error:string,method:string,time:float}
 */
function mf_check_url(string $url, string $method, int $timeout): array
{
    $ch = curl_init($url);
    curl_setopt_array($ch, [
        CURLOPT_NOBODY => $method === 'HEAD',
        CURLOPT_HTTPGET => $method === 'GET',
        CURLOPT_FOLLOWLOCATION => true,
        CURLOPT_MAXREDIRS => 10,
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_CONNECTTIMEOUT => min(5, $timeout),
        CURLOPT_TIMEOUT => $timeout,
        CURLOPT_SSL_VERIFYPEER => true,
        CURLOPT_USERAGENT => 'Mozilla/5.0 (compatible; media-factory-linkcheck/1.0)',
        CURLOPT_HTTPHEADER => ['Accept: text/html,application/xhtml+xml,*/*;q=0.8', 'Accept-Language: ja,en;q=0.5'],
        CURLOPT_ENCODING => '',
        CURLOPT_PROTOCOLS => CURLPROTO_HTTP | CURLPROTO_HTTPS,
        CURLOPT_REDIR_PROTOCOLS => CURLPROTO_HTTP | CURLPROTO_HTTPS,
    ]);
    // 証明書の検証は無効にしない。php.ini に CA バンドル（curl.cainfo）がなければ OS の証明書ストアを使う
    if (ini_get('curl.cainfo') === '' || ini_get('curl.cainfo') === false) {
        if (is_string($GLOBALS['mf_cainfo'] ?? null)) {
            curl_setopt($ch, CURLOPT_CAINFO, $GLOBALS['mf_cainfo']);
        } elseif (defined('CURLSSLOPT_NATIVE_CA')) {
            curl_setopt($ch, CURLOPT_SSL_OPTIONS, CURLSSLOPT_NATIVE_CA);
        }
    }
    curl_exec($ch);
    $errno = curl_errno($ch);
    $r = [
        'status' => (int)curl_getinfo($ch, CURLINFO_RESPONSE_CODE),
        'final' => (string)curl_getinfo($ch, CURLINFO_EFFECTIVE_URL),
        'redirects' => (int)curl_getinfo($ch, CURLINFO_REDIRECT_COUNT),
        'error' => $errno === 0 ? '' : ($errno === CURLE_OPERATION_TIMEDOUT ? 'タイムアウト' : curl_error($ch)),
        'method' => $method,
        'time' => round((float)curl_getinfo($ch, CURLINFO_TOTAL_TIME), 2),
    ];
    curl_close($ch);
    return $r;
}

$rows = [];
foreach ($links as $url => $where) {
    $r = mf_check_url($url, 'HEAD', $timeout);
    // HEAD を受け付けないサーバーがあるので、エラー・4xx/5xx なら GET でやり直す
    if ($r['error'] !== '' || $r['status'] >= 400 || $r['status'] === 0) {
        $r = mf_check_url($url, 'GET', $timeout);
    }
    if ($r['error'] !== '') {
        $kind = $r['error'] === 'タイムアウト' ? 'timeout' : 'error';
    } elseif ($r['status'] >= 500) {
        $kind = '5xx';
    } elseif ($r['status'] >= 400) {
        $kind = '4xx';
    } elseif ($r['redirects'] > 0 && rtrim($r['final'], '/') !== rtrim($url, '/')) {
        $kind = 'redirect';
    } else {
        $kind = 'ok';
    }
    $rows[] = ['url' => $url, 'kind' => $kind] + $r + ['where' => $where];
    usleep(200000); // 相手のサーバーに負荷をかけないよう間隔を空ける
}

if (isset($opt['json'])) {
    echo json_encode($rows, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR), "\n";
} else {
    $label = ['ok' => 'OK', 'redirect' => 'リダイレクト', '4xx' => '4xx', '5xx' => '5xx', 'timeout' => 'タイムアウト', 'error' => '接続エラー'];
    foreach (['4xx', '5xx', 'timeout', 'error', 'redirect', 'ok'] as $k) {
        $list = array_filter($rows, static fn($r) => $r['kind'] === $k);
        if ($list === []) {
            continue;
        }
        echo "■ {$label[$k]}（" . count($list) . " 件）\n";
        foreach ($list as $r) {
            echo "  {$r['url']}\n";
            echo '    ' . ($r['error'] !== '' ? $r['error'] : "HTTP {$r['status']}") . "（{$r['method']}、{$r['time']}秒）\n";
            if ($k === 'redirect') {
                echo "    → {$r['final']}（{$r['redirects']} 回）\n";
            }
            foreach ($r['where'] as $w) {
                echo "    場所: {$w}\n";
            }
        }
        echo "\n";
    }
}
$bad = count(array_filter($rows, static fn($r) => in_array($r['kind'], ['4xx', '5xx', 'timeout', 'error'], true)));
fwrite(STDERR, sprintf("外部リンク %d 件：問題あり %d 件、リダイレクト %d 件\n", count($rows), $bad,
    count(array_filter($rows, static fn($r) => $r['kind'] === 'redirect'))));
exit($bad > 0 ? 1 : 0);

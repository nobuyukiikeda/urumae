<?php
// PHP のバージョン確認。古い PHP でも構文エラーにならないよう、このファイルでは新しい構文を使わない。
if (PHP_VERSION_ID < 80300) {
    $mfMessage = 'media-factory は PHP 8.3 以上が必要です（現在の PHP: ' . PHP_VERSION . '）。'
        . (PHP_SAPI === 'cli'
            ? 'php -v でバージョンを確認し、8.3 以上の PHP で実行してください。'
            : 'サーバーのコントロールパネルで PHP 8.3 以上を選んでください。');
    if (PHP_SAPI === 'cli') {
        fwrite(STDERR, $mfMessage . PHP_EOL);
        exit(1);
    }
    if (!headers_sent()) {
        http_response_code(500);
        header('Content-Type: text/plain; charset=UTF-8');
    }
    echo $mfMessage;
    exit;
}

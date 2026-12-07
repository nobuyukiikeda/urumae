<?php
// front controller：サイトのディレクトリを伝えて core/bootstrap.php を読むだけ
if (PHP_SAPI === 'cli-server' && is_file(__DIR__ . parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH))
    && basename(parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH)) !== 'index.php') {
    return false; // ビルトインサーバーでは実ファイルをそのまま返す
}
define('MF_SITE_DIR', dirname(__DIR__));
require dirname(__DIR__, 3) . '/core/bootstrap.php';

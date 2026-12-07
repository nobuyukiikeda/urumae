<?php
declare(strict_types=1);

require_once __DIR__ . '/php_check.php';

/**
 * 共通の起動処理。
 * - Web：sites/<slug>/public/index.php が MF_SITE_DIR を定義してから読み込む
 * - CLI：tools/*.php が読み込む（MF_SITE_DIR は定義しない）
 * PHP 8.3 未満なら php_check.php がメッセージを出して終了する
 */

define('MF_ROOT', dirname(__DIR__));
date_default_timezone_set('Asia/Tokyo');
mb_internal_encoding('UTF-8');

require_once MF_ROOT . '/vendor/autoload.php';

spl_autoload_register(static function (string $class): void {
    if (str_starts_with($class, 'MF\\')) {
        $file = __DIR__ . '/' . substr($class, 3) . '.php';
        if (is_file($file)) {
            require $file;
        }
    }
});

if (PHP_SAPI !== 'cli' && defined('MF_SITE_DIR')) {
    $site = new MF\Site(MF_SITE_DIR);
    $app = new MF\App($site);
    $method = $_SERVER['REQUEST_METHOD'] ?? 'GET';
    // 初期ドメインや www 付きなど、site.yml の domain 以外からのアクセスは https://<domain> へ 301（本番のみ）
    $res = $app->canonicalRedirect($_SERVER) ?? $app->handle($method, $_SERVER['REQUEST_URI'] ?? '/', $_GET);
    $res->headers['X-Content-Type-Options'] = 'nosniff';
    $res->headers['Referrer-Policy'] = 'strict-origin-when-cross-origin';
    if ($method === 'HEAD') {
        $res->body = '';
    }
    $res->send();
}

<?php
/**
 * 手書きの最小オートローダー（composer を使わずにアップロードだけで動かすため）。
 * 同梱ライブラリ:
 *   erusev/parsedown 1.7.4
 *   symfony/yaml 6.4.13（Command/ と Resources/ は不要なので削除済み）
 *   symfony/polyfill-ctype 1.31.0
 *   symfony/deprecation-contracts 3.5.0
 */
declare(strict_types=1);

require_once __DIR__ . '/symfony/deprecation-contracts/function.php';
require_once __DIR__ . '/symfony/polyfill-ctype/bootstrap.php';

spl_autoload_register(static function (string $class): void {
    if ($class === 'Parsedown') {
        require __DIR__ . '/erusev/parsedown/Parsedown.php';
        return;
    }
    $prefixes = [
        'Symfony\\Component\\Yaml\\' => __DIR__ . '/symfony/yaml/',
        'Symfony\\Polyfill\\Ctype\\' => __DIR__ . '/symfony/polyfill-ctype/',
    ];
    foreach ($prefixes as $prefix => $dir) {
        if (str_starts_with($class, $prefix)) {
            $file = $dir . str_replace('\\', '/', substr($class, strlen($prefix))) . '.php';
            if (is_file($file)) {
                require $file;
            }
            return;
        }
    }
});

<?php
declare(strict_types=1);

namespace MF;

/**
 * 本番・開発の切り替え（環境変数 MF_ENV）。
 *
 * - development：content が更新されたら index.json を自動で作り直す（validate を実行し、state/live.json も更新する）
 * - production ：index.json を作り直さない。無い・読めないときは記事を表示せずにエラー（fail closed）
 *
 * MF_ENV が未設定のときは、CLI（tools/）と PHP のビルトインサーバー（php -S）だけを development とみなし、
 * それ以外（Apache などの本番サーバー）は production とみなす。
 * site.yml はサーバーにもアップロードするため、切り替えには使わない。
 */
final class Env
{
    public static function isDevelopment(): bool
    {
        $env = getenv('MF_ENV');
        if (!is_string($env) || $env === '') {
            $env = (string)($_SERVER['MF_ENV'] ?? '');
        }
        if ($env !== '') {
            return strtolower($env) === 'development';
        }
        return PHP_SAPI === 'cli' || PHP_SAPI === 'cli-server';
    }
}

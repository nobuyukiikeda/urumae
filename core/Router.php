<?php
declare(strict_types=1);

namespace MF;

/**
 * URL → [ハンドラ名, 引数]。slug は英小文字・数字・ハイフンのみ受け付ける（パストラバーサル対策）。
 */
final class Router
{
    private const S = '([a-z0-9]+(?:-[a-z0-9]+)*)';

    /** @return array{0:string,1:array<string,string>} */
    public static function match(string $path): array
    {
        $routes = [
            '#^/$#u' => 'home',
            '#^/posts/' . self::S . '/$#u' => 'post',
            '#^/category/$#u' => 'categories',
            '#^/category/' . self::S . '/$#u' => 'category',
            '#^/tag/([^/]{1,100})/$#u' => 'tag',
            '#^/search/$#u' => 'search',
            '#^/tools/' . self::S . '/$#u' => 'tool',
            '#^/sitemap\.xml$#u' => 'sitemap',
            '#^/robots\.txt$#u' => 'robots',
            '#^/feed\.xml$#u' => 'feed',
            '#^/assets/style\.css$#u' => 'css',
            '#^/' . self::S . '/$#u' => 'page',
        ];
        foreach ($routes as $re => $name) {
            if (preg_match($re, $path, $m)) {
                return [$name, ['p' => $m[1] ?? '']];
            }
        }
        // 末尾スラッシュなしは付けてリダイレクト
        if (preg_match('#^/(?:posts/|category/|tools/)?[a-z0-9-]+$#u', $path) || preg_match('#^/(category|search)$#u', $path)) {
            return ['redirect', ['p' => $path . '/']];
        }
        return ['notFound', []];
    }
}

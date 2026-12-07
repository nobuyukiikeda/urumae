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
            '#^/$#' => 'home',
            '#^/posts/' . self::S . '/$#' => 'post',
            '#^/category/$#' => 'categories',
            '#^/category/' . self::S . '/$#' => 'category',
            '#^/tag/([^/]{1,100})/$#' => 'tag',
            '#^/search/$#' => 'search',
            '#^/tools/' . self::S . '/$#' => 'tool',
            '#^/sitemap\.xml$#' => 'sitemap',
            '#^/robots\.txt$#' => 'robots',
            '#^/feed\.xml$#' => 'feed',
            '#^/assets/style\.css$#' => 'css',
            '#^/' . self::S . '/$#' => 'page',
        ];
        foreach ($routes as $re => $name) {
            if (preg_match($re, $path, $m)) {
                return [$name, ['p' => $m[1] ?? '']];
            }
        }
        // 末尾スラッシュなしは付けてリダイレクト
        if (preg_match('#^/(?:posts/|category/|tools/)?[a-z0-9-]+$#', $path) || preg_match('#^/(category|search)$#', $path)) {
            return ['redirect', ['p' => $path . '/']];
        }
        return ['notFound', []];
    }
}

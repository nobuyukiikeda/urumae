<?php
// 使い方: php tools/redirect-map.php [slug] <新ドメイン> [--keep-paths]
// 旧サイトの public/.htaccess の先頭に貼る 301 リダイレクトを出力する。
// 既定：WordPress の「投稿名」パーマリンク（/%postname%/）に合わせて URL を変換する。
//   /posts/<slug>/ → /<slug>/、/category/<slug>/ → /category/<slug>/、/tag/<名前>/ → /tag/<名前>/、固定ページはそのまま
// --keep-paths：パスを変えずにドメインだけ移す。
declare(strict_types=1);
require dirname(__DIR__) . '/core/php_check.php';
require __DIR__ . '/_cli.php';

[$pos, $opt] = mf_args($argv);
$site = mf_site_pos($pos, count($pos) >= 2, 'php tools/redirect-map.php [slug] <新ドメイン> [--keep-paths]');
$new = strtolower(trim($pos[1] ?? ''));
$new = preg_replace('#^https?://#u', '', rtrim($new, '/')) ?? '';
if (!preg_match('/^[a-z0-9.-]+\.[a-z]{2,}$/u', $new)) {
    mf_fail('新ドメインを example.com の形で指定してください');
}
$to = 'https://' . $new;
$repo = new MF\PostRepository($site);
$repo->rebuild();

$q = static fn(string $s): string => preg_quote($s, '#');
$lines = [];
$lines[] = '# ---- redirect-map: ' . $site->slug . ' → ' . $new . ' (' . date('Y-m-d H:i') . ') ----';
$lines[] = '<IfModule mod_rewrite.c>';
$lines[] = 'RewriteEngine On';
if (isset($opt['keep-paths'])) {
    $lines[] = 'RewriteRule ^(.*)$ ' . $to . '/$1 [R=301,L]';
} else {
    foreach ($repo->published(time()) as $p) {
        $lines[] = 'RewriteRule ^posts/' . $q($p['slug']) . '/?$ ' . $to . '/' . $p['slug'] . '/ [R=301,L]';
    }
    foreach (array_keys($site->categories()) as $c) {
        $lines[] = 'RewriteRule ^category/' . $q($c) . '/?$ ' . $to . '/category/' . $c . '/ [R=301,L]';
    }
    foreach ($repo->tagCounts(time()) as $tag => $_) {
        $enc = rawurlencode((string)$tag);
        // Apache は %XX をデコードしてから照合するので、元の文字で書く
        $lines[] = 'RewriteRule ^tag/' . $q((string)$tag) . '/?$ ' . $to . '/tag/' . $enc . '/ [R=301,L,NE]';
    }
    foreach ($repo->pages() as $pg) {
        $lines[] = 'RewriteRule ^' . $q($pg['slug']) . '/?$ ' . $to . '/' . $pg['slug'] . '/ [R=301,L]';
    }
    $lines[] = 'RewriteRule ^feed\.xml$ ' . $to . '/feed/ [R=301,L]';
    $lines[] = 'RewriteRule ^sitemap\.xml$ ' . $to . '/wp-sitemap.xml [R=301,L]';
    $lines[] = '# 上記以外（ツールページなど）はトップへ';
    $lines[] = 'RewriteRule ^ ' . $to . '/ [R=301,L]';
}
$lines[] = '</IfModule>';
$lines[] = '# ---- /redirect-map ----';
echo implode("\n", $lines), "\n";

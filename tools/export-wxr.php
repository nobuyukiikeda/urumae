<?php
// 使い方: php tools/export-wxr.php <slug> [--out=ファイル] [--all]
// WordPress の「ツール → インポート → WordPress」で読める WXR 1.2 を書き出す。
// 既定では公開中の記事と固定ページだけ。--all で draft・予約も含める（status をそのまま反映）。
declare(strict_types=1);
require dirname(__DIR__) . '/core/php_check.php';
require __DIR__ . '/_cli.php';

use MF\Markdown;
use MF\PostRepository;

[$pos, $opt] = mf_args($argv);
$site = mf_site($pos[0] ?? null, 'php tools/export-wxr.php <slug> [--out=file] [--all]');
$repo = new PostRepository($site);
$now = time();
$repo->rebuild();
$posts = isset($opt['all']) ? $repo->all() : $repo->published($now);

$x = static fn($v): string => htmlspecialchars((string)$v, ENT_XML1 | ENT_QUOTES, 'UTF-8');
$cdata = static fn($v): string => '<![CDATA[' . str_replace(']]>', ']]]]><![CDATA[>', (string)$v) . ']]>';
$gmt = static fn(int $ts): string => gmdate('Y-m-d H:i:s', $ts);
$loc = static fn(int $ts): string => date('Y-m-d H:i:s', $ts);
$base = $site->baseUrl();
$author = 'admin';

$out = '<?xml version="1.0" encoding="UTF-8"?>' . "\n";
$out .= '<rss version="2.0" xmlns:excerpt="http://wordpress.org/export/1.2/excerpt/" xmlns:content="http://purl.org/rss/1.0/modules/content/" xmlns:wfw="http://wellformedweb.org/CommentAPI/" xmlns:dc="http://purl.org/dc/elements/1.1/" xmlns:wp="http://wordpress.org/export/1.2/">' . "\n";
$out .= "<channel>\n";
$out .= '<title>' . $x($site->name()) . "</title>\n<link>" . $x($base) . "</link>\n";
$out .= '<description>' . $x($site->str('tagline')) . "</description>\n<language>ja</language>\n";
$out .= "<wp:wxr_version>1.2</wp:wxr_version>\n";
$out .= '<wp:base_site_url>' . $x($base) . '</wp:base_site_url><wp:base_blog_url>' . $x($base) . "</wp:base_blog_url>\n";
$out .= '<wp:author><wp:author_id>1</wp:author_id><wp:author_login>' . $cdata($author) . '</wp:author_login>'
    . '<wp:author_display_name>' . $cdata($site->str('operator.name', $site->name())) . "</wp:author_display_name></wp:author>\n";

$termId = 1;
foreach ($site->categories() as $slug => $name) {
    $out .= '<wp:category><wp:term_id>' . $termId++ . '</wp:term_id><wp:category_nicename>' . $cdata($slug)
        . '</wp:category_nicename><wp:category_parent></wp:category_parent><wp:cat_name>' . $cdata($name) . "</wp:cat_name></wp:category>\n";
}
$tags = [];
foreach ($posts as $p) {
    foreach ($p['tags'] as $t) {
        $tags[$t] = true;
    }
}
foreach (array_keys($tags) as $t) {
    $out .= '<wp:tag><wp:term_id>' . $termId++ . '</wp:term_id><wp:tag_slug>' . $cdata(rawurlencode((string)$t))
        . '</wp:tag_slug><wp:tag_name>' . $cdata($t) . "</wp:tag_name></wp:tag>\n";
}

$id = 1;
$item = static function (array $p, string $html, string $type) use (&$id, $x, $cdata, $gmt, $loc, $base, $author, $site, $now): string {
    $ts = $p['published_ts'] ?? $now;
    $status = $type === 'page' ? 'publish'
        : ($p['status'] !== 'published' ? 'draft' : (($p['published_ts'] ?? 0) > $now ? 'future' : 'publish'));
    $s = "<item>\n";
    $s .= '<title>' . $x($p['title']) . "</title>\n";
    $s .= '<link>' . $x($base . ($type === 'page' ? '/' : '/posts/') . $p['slug'] . '/') . "</link>\n";
    $s .= '<pubDate>' . date(DATE_RSS, $ts) . "</pubDate>\n";
    $s .= '<dc:creator>' . $cdata($author) . "</dc:creator>\n";
    $s .= '<guid isPermaLink="false">' . $x($base . '/?mf=' . $p['slug']) . "</guid>\n";
    $s .= '<description></description>' . "\n";
    $s .= '<content:encoded>' . $cdata($html) . "</content:encoded>\n";
    $s .= '<excerpt:encoded>' . $cdata($p['description'] ?? '') . "</excerpt:encoded>\n";
    $s .= '<wp:post_id>' . $id++ . "</wp:post_id>\n";
    $s .= '<wp:post_date>' . $cdata($loc($ts)) . '</wp:post_date><wp:post_date_gmt>' . $cdata($gmt($ts)) . "</wp:post_date_gmt>\n";
    $s .= '<wp:comment_status>' . $cdata('closed') . '</wp:comment_status><wp:ping_status>' . $cdata('closed') . "</wp:ping_status>\n";
    $s .= '<wp:post_name>' . $cdata($p['slug']) . '</wp:post_name><wp:status>' . $cdata($status) . "</wp:status>\n";
    $s .= '<wp:post_parent>0</wp:post_parent><wp:menu_order>0</wp:menu_order><wp:post_type>' . $cdata($type) . "</wp:post_type>\n";
    $s .= '<wp:post_password></wp:post_password><wp:is_sticky>0</wp:is_sticky>' . "\n";
    if ($type === 'post') {
        $s .= '<category domain="category" nicename="' . $x($p['category']) . '">' . $cdata($site->categoryName($p['category'])) . "</category>\n";
        foreach ($p['tags'] as $t) {
            $s .= '<category domain="post_tag" nicename="' . $x(rawurlencode($t)) . '">' . $cdata($t) . "</category>\n";
        }
        if (!empty($p['sources'])) {
            $s .= '<wp:postmeta><wp:meta_key>' . $cdata('mf_sources') . '</wp:meta_key><wp:meta_value>'
                . $cdata(implode("\n", $p['sources'])) . "</wp:meta_value></wp:postmeta>\n";
        }
    }
    return $s . "</item>\n";
};

foreach ($posts as $p) {
    $p = $repo->withBody($p);
    $html = Markdown::render($p['body'], $p['sponsored'], $site->host())['html'];
    if ($p['sources'] !== []) {
        $html .= "\n<h2>参考にした情報</h2>\n<ul>"
            . implode('', array_map(static fn($u) => '<li><a href="' . htmlspecialchars($u, ENT_QUOTES) . '" rel="noopener">'
                . htmlspecialchars($u, ENT_QUOTES) . '</a></li>', $p['sources'])) . '</ul>';
    }
    $out .= $item($p, $html, 'post');
}
foreach ($repo->pages() as $pg) {
    $full = $repo->page($pg['slug']);
    $html = Markdown::render((string)$full['body'], false, $site->host())['html'];
    $pg['published_ts'] = $pg['updated_ts'];
    $out .= $item($pg, $html, 'page');
}
$out .= "</channel>\n</rss>\n";

if (is_string($opt['out'] ?? null)) {
    file_put_contents($opt['out'], $out);
    fwrite(STDERR, "書き出しました: {$opt['out']}（記事 " . count($posts) . " 本）\n");
} else {
    echo $out;
}

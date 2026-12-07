<?php
// 使い方: php tools/list-posts.php [slug] [--status=published|draft] [--category=] [--json]
// 既存記事を index.json から1行ずつ出す（本文は読まない）。スキルが既存記事を把握するときに使う。
// 表示: 状態（公開中／予約／draft／エラー）、カテゴリ、slug、キーワード、切り口、タイトル、タグ
declare(strict_types=1);
require dirname(__DIR__) . '/core/php_check.php';
require __DIR__ . '/_cli.php';

[$pos, $opt] = mf_args($argv);
$site = mf_site($pos[0] ?? null, 'php tools/list-posts.php [slug] [--status=] [--category=] [--json]');
$repo = new MF\PostRepository($site);
$now = time();
$rows = [];
foreach ($repo->all() as $p) {
    if (is_string($opt['status'] ?? null) && $p['status'] !== $opt['status']) {
        continue;
    }
    if (is_string($opt['category'] ?? null) && $p['category'] !== $opt['category']) {
        continue;
    }
    $state = $p['errors'] !== [] ? 'エラー' : ($p['status'] !== 'published' ? 'draft'
        : (($p['published_ts'] ?? PHP_INT_MAX) <= $now ? '公開中' : '予約'));
    $rows[] = [
        'state' => $state, 'category' => $p['category'], 'slug' => $p['slug'], 'keyword' => $p['keyword'],
        'angle' => $p['angle'], 'type' => $p['type'], 'title' => $p['title'], 'tags' => $p['tags'],
        'published_at' => $p['published_at'], 'quality' => $p['quality_total'],
    ];
}
if (isset($opt['json'])) {
    echo json_encode($rows, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR), "\n";
    exit(0);
}
if ($rows === []) {
    echo "記事はありません\n";
    exit(0);
}
foreach ($rows as $r) {
    printf("%s  %-9s %s  [%s／%s]\n      %s%s\n", $r['state'], $r['category'], $r['slug'], $r['keyword'], $r['angle'], $r['title'],
        $r['tags'] === [] ? '' : '  #' . implode(' #', $r['tags']));
}
echo "\n" . count($rows) . " 本\n";

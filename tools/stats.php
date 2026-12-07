<?php
// 使い方: php tools/stats.php [slug] [--json]
// 公開済み・予約済み・draft の本数、月別の公開数、カテゴリ別の本数
declare(strict_types=1);
require dirname(__DIR__) . '/core/php_check.php';
require __DIR__ . '/_cli.php';

[$pos, $opt] = mf_args($argv);
$site = mf_site($pos[0] ?? null, 'php tools/stats.php [slug] [--json]');
$posts = (new MF\PostRepository($site))->rebuild();
$now = time();

$s = ['site' => $site->slug, 'generated_at' => date('c', $now),
    'counts' => ['published' => 0, 'scheduled' => 0, 'draft' => 0, 'blocked' => 0, 'total' => count($posts)],
    'monthly' => [], 'categories' => []];
foreach ($site->categories() as $slug => $name) {
    $s['categories'][$slug] = ['name' => $name, 'published' => 0, 'scheduled' => 0, 'draft' => 0];
}
foreach ($posts as $p) {
    if ($p['status'] === 'published' && $p['errors'] !== []) {
        $k = 'blocked';                     // published だが validate エラーで止まっている
    } elseif (MF\PostRepository::isPublic($p, $now)) {
        $k = 'published';
        $m = date('Y-m', $p['published_ts']);
        $s['monthly'][$m] = ($s['monthly'][$m] ?? 0) + 1;
    } elseif ($p['status'] === 'published') {
        $k = 'scheduled';
    } else {
        $k = 'draft';
    }
    $s['counts'][$k]++;
    if (isset($s['categories'][$p['category']]) && $k !== 'blocked') {
        $s['categories'][$p['category']][$k]++;
    }
}
ksort($s['monthly']);

if (isset($opt['json'])) {
    echo json_encode($s, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR), "\n";
    exit(0);
}
$c = $s['counts'];
echo "{$site->name()}（{$site->slug}） {$s['generated_at']} 時点\n\n";
echo "公開済み {$c['published']} 本 ／ 予約済み {$c['scheduled']} 本 ／ draft {$c['draft']} 本 ／ エラーで停止 {$c['blocked']} 本\n\n";
echo "■ 月別の公開数\n";
foreach ($s['monthly'] as $m => $n) {
    printf("  %s  %3d\n", $m, $n);
}
echo "\n■ カテゴリ別（公開／予約／draft）\n";
foreach ($s['categories'] as $slug => $r) {
    printf("  %-10s %3d / %3d / %3d  %s\n", $slug, $r['published'], $r['scheduled'], $r['draft'], $r['name']);
}

<?php
// 使い方: php tools/schedule.php [slug] --start=YYYY-MM-DD --time=08:00 [--dry-run]
declare(strict_types=1);
require dirname(__DIR__) . '/core/php_check.php';
require __DIR__ . '/_cli.php';

[$pos, $opt] = mf_args($argv);
$usage = 'php tools/schedule.php [slug] --start=YYYY-MM-DD --time=08:00 [--dry-run]';
$site = mf_site($pos[0] ?? null, $usage, true);
if (!is_string($opt['start'] ?? null)) {
    mf_fail("使い方: {$usage}");
}
$repo = new MF\PostRepository($site);
$scheduler = new MF\Scheduler($site, $repo);
try {
    $plan = $scheduler->plan($opt['start'], is_string($opt['time'] ?? null) ? $opt['time'] : '08:00');
} catch (InvalidArgumentException $e) {
    mf_fail($e->getMessage());
}
if ($plan === []) {
    echo "割り振れる draft がありません（validate のエラーなし・quality 合格の draft が対象）\n";
    exit(0);
}
$dry = isset($opt['dry-run']);
echo $dry ? "【dry-run】次のように予約します（ファイルは変更しません）\n" : "次のように予約しました\n";
foreach ($plan as $row) {
    printf("  %s  %s  (%s)\n", $row['published_at'], $row['title'], $row['file']);
}
if (!$dry) {
    $scheduler->apply($plan);
    echo count($plan) . " 本を published にしました。index.json も更新済みです。\n";
}

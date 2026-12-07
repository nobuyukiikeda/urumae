<?php
// 使い方:
//   php tools/use-site.php <slug>    作業対象のサイトを .mf-site に記録する（git 管理外。この PC だけの設定）
//   php tools/use-site.php           現在の作業対象のサイトと、サイトの一覧を表示する
//   php tools/use-site.php --clear   .mf-site を消す
// slug を受け取るツールは、slug を省略すると「.mf-site → sites/ に1つだけのサイト」の順に対象を決める。
// 終了コード: 0 成功 / 1 サイトが無い・決まらない
declare(strict_types=1);
require dirname(__DIR__) . '/core/php_check.php';
require __DIR__ . '/_cli.php';

use MF\Sites;

[$pos, $opt] = mf_args($argv);
$slug = $pos[0] ?? '';

if (isset($opt['clear'])) {
    if (!Sites::forget(MF_ROOT)) {
        mf_fail('削除できません: ' . Sites::STATE_FILE);
    }
    echo Sites::STATE_FILE . " を削除しました（slug を省略したときは、sites/ にサイトが1つだけならそれを使います）\n";
    exit(0);
}

if ($slug !== '') {
    try {
        Sites::remember(MF_ROOT, $slug);
        $site = MF\Site::load($slug);
    } catch (Throwable $e) {
        mf_fail($e->getMessage());
    }
    echo "作業対象のサイトを {$site->name()}（{$site->slug}）にしました（" . Sites::STATE_FILE . "）\n";
    exit(0);
}

$current = null;
try {
    $r = Sites::resolve(null, MF_ROOT);
    $current = MF\Site::load($r['slug']);
    echo "対象サイト：{$current->name()}（{$current->slug}）　※ " . Sites::sourceLabel($r['source']) . "\n";
} catch (Throwable $e) {
    fwrite(STDERR, $e->getMessage() . PHP_EOL);
}
$slugs = Sites::slugs(MF_ROOT);
if ($slugs !== []) {
    echo "\nサイトの一覧（切り替え: php tools/use-site.php <slug>）\n";
    foreach ($slugs as $s) {
        try {
            $name = MF\Site::load($s)->name();
        } catch (Throwable) {
            $name = '（site.yml を読めません）';
        }
        printf("  %s %s  %s\n", $current?->slug === $s ? '*' : ' ', $s, $name);
    }
}
exit($current === null ? 1 : 0);

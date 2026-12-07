<?php
// 使い方: php tools/mark-deployed.php [slug ...] | --all
// アップロードが成功した後に deploy.bat が呼ぶ。各サイトの cache/index.json を
// deploy/last-deployed/<slug>.index.json にコピーし、次回の validate --deploy の比較に使う。
declare(strict_types=1);
require dirname(__DIR__) . '/core/php_check.php';
require __DIR__ . '/_cli.php';

[$pos, $opt] = mf_args($argv);
$slugs = $pos;
if (isset($opt['all'])) {
    $slugs = array_values(array_filter(
        array_map('basename', glob(MF_ROOT . '/sites/*', GLOB_ONLYDIR) ?: []),
        static fn($s) => $s !== '_template' && is_file(MF_ROOT . "/sites/{$s}/site.yml")
    ));
}
if ($slugs === [] && !isset($opt['all'])) {
    try {
        $slugs = [MF\Sites::resolve(null, MF_ROOT)['slug']]; // 省略時は作業対象のサイト
    } catch (RuntimeException $e) {
        mf_fail($e->getMessage() . "\n使い方: php tools/mark-deployed.php [slug ...] | --all");
    }
}
if ($slugs === []) {
    mf_fail('使い方: php tools/mark-deployed.php [slug ...] | --all');
}
$dir = MF_ROOT . '/deploy/last-deployed';
if (!is_dir($dir) && !mkdir($dir, 0755, true)) {
    mf_fail("作れません: {$dir}");
}
$failed = 0;
foreach ($slugs as $slug) {
    $site = mf_site($slug, 'php tools/mark-deployed.php [slug ...] | --all', true);
    $src = $site->cacheDir() . '/index.json';
    $dst = MF\DeployCheck::lastDeployedPath($site);
    if (!is_file($src) || !copy($src, $dst)) {
        fwrite(STDERR, "コピーできません: {$src}\n");
        $failed++;
        continue;
    }
    echo "控えを更新しました: deploy/last-deployed/{$slug}.index.json\n";
}
if ($failed === 0) {
    // 前回のデプロイ日時（tools/changed-files.php が使う）
    if (file_put_contents(MF_ROOT . '/deploy/last-deploy.txt', date('c') . "\n") === false) {
        fwrite(STDERR, "deploy/last-deploy.txt を書き込めません\n");
        exit(1);
    }
    echo "deploy/last-deploy.txt を更新しました\n";
}
exit($failed > 0 ? 1 : 0);

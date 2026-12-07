<?php
// 使い方: php tools/remove-samples.php [slug] [--dry-run]
// サンプル記事（slug・ファイル名が sample- で始まる記事）を削除し、build-index と同じ処理で index.json と
// state/live.json を作り直す（ファイルが無くなった記事は live.json からも消える）。
// 本番への初回アップロードの前に実行する。サンプルが残っていると validate --deploy が止める。
// 削除したファイルは git の履歴から戻せる（コミット前なら git checkout -- <ファイル>）。
declare(strict_types=1);
require dirname(__DIR__) . '/core/php_check.php';
require __DIR__ . '/_cli.php';

[$pos, $opt] = mf_args($argv);
$site = mf_site($pos[0] ?? null, 'php tools/remove-samples.php [slug] [--dry-run]', true);
$dry = isset($opt['dry-run']);
$prefix = MF\DeployCheck::SAMPLE_PREFIX;

$targets = [];
$others = [];
if (is_dir($site->postsDir())) {
    $it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($site->postsDir(), FilesystemIterator::SKIP_DOTS));
    foreach ($it as $f) {
        /** @var SplFileInfo $f */
        if (!$f->isFile() || strtolower($f->getExtension()) !== 'md') {
            continue;
        }
        [$meta] = MF\FrontMatter::parse((string)file_get_contents($f->getPathname()));
        $slug = (string)($meta['slug'] ?? $f->getBasename('.md'));
        if (str_starts_with($f->getBasename(), $prefix) || str_starts_with($slug, $prefix)) {
            $targets[$slug] = $f->getPathname();
        } else {
            $others[] = $f->getPathname();
        }
    }
}
$rel = static fn(string $abs): string => ltrim(substr(str_replace('\\', '/', $abs), strlen(str_replace('\\', '/', $site->dir))), '/');

if ($targets === []) {
    echo "サンプル記事はありません\n";
} else {
    echo $dry ? "【dry-run】次のサンプル記事を削除します（ファイルは変更しません）\n" : "サンプル記事を削除します\n";
    foreach ($targets as $abs) {
        echo '  ' . $rel($abs) . "\n";
        if (!$dry && !unlink($abs)) {
            mf_fail('削除できません: ' . $rel($abs));
        }
    }
}

// 残る記事・固定ページから、サンプル記事へのリンクを探す（削除後にリンク切れになる）
$linkers = [];
$scan = array_merge($others, glob($site->pagesDir() . '/*.md') ?: []);
foreach ($scan as $abs) {
    if (preg_match_all('#/posts/(' . preg_quote($prefix, '#') . '[a-z0-9-]+)/?#u', (string)file_get_contents($abs), $m)) {
        $linkers[$rel($abs)] = array_values(array_unique($m[1]));
    }
}
if ($linkers !== []) {
    echo "\n注意：次のファイルにサンプル記事へのリンクがあります（リンク切れになるので直してください）\n";
    foreach ($linkers as $file => $slugs) {
        echo "  {$file} → " . implode(', ', $slugs) . "\n";
    }
}

if ($dry) {
    exit(0);
}
try {
    $posts = (new MF\PostRepository($site, null, true))->rebuild();
} catch (Throwable $e) {
    mf_fail('index.json を生成できません: ' . $e->getMessage());
}
$left = array_values(array_filter(array_keys((new MF\LiveState($site))->all()), static fn($s) => str_starts_with($s, $prefix)));
echo "\nindex.json を作り直しました: " . count($posts) . " 本\n";
echo $left === [] ? "state/live.json にサンプル記事は残っていません\n" : '注意：state/live.json に残っています: ' . implode(', ', $left) . "\n";
echo "削除と state/live.json の変更を git にコミットしてください\n";
exit($linkers === [] ? 0 : 1);

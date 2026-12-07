<?php
// 使い方: php tools/validate.php [slug] [--json] [--quiet]
// エラーがあれば終了コード 1。エラーのある未公開記事は公開されない。
// 公開済みの記事に見つかったエラーは、表示を続けたまま「公開中のため表示を継続」の警告として出す（--quiet でも出す）。
declare(strict_types=1);
require dirname(__DIR__) . '/core/php_check.php';
require __DIR__ . '/_cli.php';

use MF\PostRepository;

[$pos, $opt] = mf_args($argv);
$site = mf_site($pos[0] ?? null, 'php tools/validate.php [slug] [--json] [--quiet] [--deploy]');

// ---- --deploy：アップロードしてよいかの判定（core/DeployCheck.php）----
if (isset($opt['deploy'])) {
    $last = is_string($opt['last-deployed'] ?? null) ? $opt['last-deployed'] : MF\DeployCheck::lastDeployedPath($site);
    $r = MF\DeployCheck::run($site, $last);
    if (isset($opt['json'])) {
        echo json_encode($r, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR), "\n";
        exit($r['ok'] ? 0 : 1);
    }
    $label = ['live_error' => '公開中の記事のエラー', 'page' => '固定ページのエラー', 'index' => 'index.json の問題',
        'newly_blocked' => '今回のデプロイで表示されなくなる記事（前回デプロイ時は表示できた）', 'sample' => 'サンプル記事'];
    echo "【{$site->slug}】デプロイ前の確認\n";
    if ($r['blockers'] !== []) {
        echo "\n■ アップロードを止めます\n";
        foreach ($r['blockers'] as $b) {
            echo "  [{$label[$b['type']]}] {$b['target']}\n";
            foreach ($b['reasons'] as $why) {
                echo "      - {$why}\n";
            }
        }
    }
    if ($r['notices'] !== []) {
        echo "\n■ 表示されなくなる記事（削除・draft への変更。意図した変更か確認してください。アップロードは止めません）\n";
        foreach ($r['notices'] as $n) {
            echo "  {$n['target']}：" . implode(' / ', $n['reasons']) . "\n";
        }
    }
    if ($r['pending'] !== []) {
        echo "\n■ 公開を止めている記事（アップロードは続けます。公開されません）\n";
        foreach ($r['pending'] as $pd) {
            echo "  {$pd['target']}（{$pd['status']}）\n";
            foreach ($pd['reasons'] as $why) {
                echo "      - {$why}\n";
            }
        }
    }
    if (!$r['compared']) {
        echo "\n（前回デプロイした index.json の控え {$last} が無いため、表示されなくなる記事の比較は行っていません）\n";
    }
    fwrite(STDERR, $r['ok'] ? "\nOK：アップロードできます\n" : "\nNG：アップロードを止めます（" . count($r['blockers']) . " 件）\n");
    exit($r['ok'] ? 0 : 1);
}
$repo = new PostRepository($site);
$posts = $repo->rebuild();
$pageErrors = $repo->pageErrors();
$isLiveWarn = static fn(string $w): bool => str_starts_with($w, PostRepository::LIVE_PREFIX);
$siteWarnings = array_merge(MF\Validator::siteWarnings($site, $posts),
    MF\Validator::crossSiteLinks($site, MF\Sites::domains(MF_ROOT)));
$pendingLinks = MF\Validator::pendingLinks($posts, time());

if (isset($opt['json'])) {
    $out = ['posts' => array_map(static fn($p) => ['file' => $p['file'], 'slug' => $p['slug'], 'status' => $p['status'],
        'errors' => $p['errors'], 'warnings' => $p['warnings']], $posts), 'pages' => $pageErrors, 'site' => $siteWarnings, 'pending_links' => $pendingLinks];
    echo json_encode($out, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR), "\n";
} else {
    foreach ($posts as $p) {
        $warnings = isset($opt['quiet']) ? array_values(array_filter($p['warnings'], $isLiveWarn)) : $p['warnings'];
        if ($p['errors'] === [] && $warnings === []) {
            continue;
        }
        echo "■ {$p['file']}（{$p['status']}）\n";
        foreach ($p['errors'] as $e) {
            echo "  [エラー] {$e}\n";
        }
        foreach ($warnings as $w) {
            echo $isLiveWarn($w) ? "  [警告！] {$w}\n" : "  [警告]   {$w}\n";
        }
    }
    foreach ($pageErrors as $pe) {
        echo "■ content/pages/{$pe['slug']}.md（固定ページ）\n";
        foreach ($pe['errors'] as $e) {
            echo "  [エラー] {$e}\n";
        }
    }
    if ($pendingLinks !== [] && !isset($opt['quiet'])) {
        echo "■ 情報：公開されるまでリンクを外して表示中（リンク先が公開されると自動でリンクになります）\n";
        foreach ($pendingLinks as $pl) {
            echo "  {$pl['file']} → /posts/{$pl['to']}/（{$pl['state']}）\n";
        }
    }
    if ($siteWarnings !== [] && !isset($opt['quiet'])) {
        echo "■ サイト全体\n";
        foreach ($siteWarnings as $sw) {
            echo "  [警告]   {$sw}\n";
        }
    }
}
$e = count(array_filter($posts, static fn($p) => $p['errors'] !== [])) + count($pageErrors);
$w = count(array_filter($posts, static fn($p) => $p['warnings'] !== []));
$live = count(array_filter($posts, static fn($p) => array_filter($p['warnings'], $isLiveWarn) !== []));
fwrite(STDERR, sprintf("\n%d 本をチェック：エラー %d 件、警告 %d 本（うち公開中の記事のエラー %d 本）、サイト全体の警告 %d 件\n", count($posts), $e, $w, $live, count($siteWarnings)));
exit($e > 0 ? 1 : 0);

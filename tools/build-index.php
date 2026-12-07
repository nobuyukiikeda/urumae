<?php
// 使い方: php tools/build-index.php [slug]
// validate を実行して cache/index.json を作り直し、state/live.json を更新する。デプロイ（アップロード）の前に必ず実行する。
declare(strict_types=1);
require dirname(__DIR__) . '/core/php_check.php';
require __DIR__ . '/_cli.php';

[$pos] = mf_args($argv);
$site = mf_site($pos[0] ?? null, 'php tools/build-index.php [slug]', true);
$repo = new MF\PostRepository($site);
$posts = $repo->rebuild();
$errors = count(array_filter($posts, static fn($p) => $p['errors'] !== []));
printf("index.json を生成しました: %d 本（エラーあり %d 本）\n%s\n", count($posts), $errors, $repo->indexFile());

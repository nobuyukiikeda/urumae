<?php
// 使い方: php tools/changed-files.php [--since="YYYY-MM-DD HH:MM"] [--json]
// 前回のデプロイ（deploy/last-deploy.txt の日時。mark-deployed が書く）より後に更新された、
// アップロード対象のファイルを一覧にする。除外ルールは deploy の同期と同じ
// （.git、.claude、deploy、docs、prompts、tests、ideas.yml、keywords.yml、cache/ の中身。ただし cache/index.json は対象）。
// 削除したファイルは更新日時では分からないので、WinSCP の同期（プレビュー）で確認する。
declare(strict_types=1);
require dirname(__DIR__) . '/core/php_check.php';
require __DIR__ . '/_cli.php';

[, $opt] = mf_args($argv);
$stamp = MF_ROOT . '/deploy/last-deploy.txt';
$since = null;
$label = '';
if (is_string($opt['since'] ?? null)) {
    $since = strtotime($opt['since']);
    if ($since === false) {
        mf_fail("--since の日時を読めません: {$opt['since']}");
    }
    $label = date('Y-m-d H:i:s', $since) . '（--since で指定）';
} elseif (is_file($stamp)) {
    $line = MF\Text::trim((string)strtok((string)file_get_contents($stamp), "\n"));
    $since = strtotime($line);
    if ($since === false) {
        mf_fail("deploy/last-deploy.txt の日時を読めません: {$line}");
    }
    $label = date('Y-m-d H:i:s', $since) . '（deploy/last-deploy.txt）';
}

const MF_SKIP_TOP = ['.git', '.gitignore', '.gitattributes', '.claude', 'deploy', 'docs', 'prompts', 'tests'];

/** アップロード対象か（パスは MF_ROOT からの相対、/ 区切り） */
function mf_upload_target(string $rel): bool
{
    $parts = explode('/', $rel);
    if (in_array($parts[0], MF_SKIP_TOP, true)) {
        return false;
    }
    if (preg_match('#(^|/)(\.DS_Store|Thumbs\.db|desktop\.ini)$|\.(tmp|bak|swp)$|~$#u', $rel)) {
        return false;
    }
    if ($parts[0] === 'sites' && count($parts) >= 3) {
        if (in_array($parts[2], ['ideas.yml', 'keywords.yml'], true)) {
            return false;
        }
        if ($parts[2] === 'cache') {
            return in_array($parts[3] ?? '', ['index.json', '.htaccess'], true);
        }
    }
    return true;
}

$rows = [];
$it = new RecursiveIteratorIterator(
    new RecursiveCallbackFilterIterator(
        new RecursiveDirectoryIterator(MF_ROOT, FilesystemIterator::SKIP_DOTS),
        static function (SplFileInfo $f): bool {
            $rel = ltrim(substr(str_replace('\\', '/', $f->getPathname()), strlen(str_replace('\\', '/', MF_ROOT))), '/');
            return !in_array(explode('/', $rel)[0], MF_SKIP_TOP, true);
        }
    )
);
foreach ($it as $f) {
    /** @var SplFileInfo $f */
    if (!$f->isFile()) {
        continue;
    }
    $rel = ltrim(substr(str_replace('\\', '/', $f->getPathname()), strlen(str_replace('\\', '/', MF_ROOT))), '/');
    if (!mf_upload_target($rel) || ($since !== null && $f->getMTime() <= $since)) {
        continue;
    }
    $rows[] = ['file' => $rel, 'mtime' => date('Y-m-d H:i:s', $f->getMTime())];
}
usort($rows, static fn($a, $b) => strcmp($a['file'], $b['file']));

if (isset($opt['json'])) {
    echo json_encode(['since' => $since === null ? null : date('c', $since), 'files' => $rows],
        JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR), "\n";
    exit(0);
}
if ($since === null) {
    echo "前回のデプロイ記録（deploy/last-deploy.txt）がありません。初回として、アップロード対象の全 " . count($rows) . " ファイルを数えました。\n";
    $byTop = [];
    foreach ($rows as $r) {
        $parts = explode('/', $r['file']);
        $key = $parts[0] === 'sites' ? 'sites/' . ($parts[1] ?? '') : $parts[0];
        $byTop[$key] = ($byTop[$key] ?? 0) + 1;
    }
    foreach ($byTop as $k => $n) {
        printf("  %-24s %d\n", $k, $n);
    }
    exit(0);
}
echo "前回のデプロイ: {$label}\n";
if ($rows === []) {
    echo "それ以降に更新されたアップロード対象のファイルはありません\n";
    exit(0);
}
foreach ($rows as $r) {
    echo "  {$r['mtime']}  {$r['file']}\n";
}
echo count($rows) . " ファイル（削除したファイルは含みません。WinSCP のプレビューで確認してください）\n";

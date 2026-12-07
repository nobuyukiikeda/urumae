<?php
// 使い方: php tools/similar.php <slug> "<タイトル案>" [--limit=10] [--min=0.3] [--json]
// 既存の記事（draft 含む）と ideas.yml のネタから、似ているものを返す。
// 並び順は「タイトル案の文字 bigram が相手に含まれる割合（coverage）」。jaccard は validate がエラーにする基準。
declare(strict_types=1);
require dirname(__DIR__) . '/core/php_check.php';
require __DIR__ . '/_cli.php';

use Symfony\Component\Yaml\Yaml;

[$pos, $opt] = mf_args($argv);
$site = mf_site($pos[0] ?? null, 'php tools/similar.php <slug> "<タイトル案>"');
$title = MF\Text::trim($pos[1] ?? '');
if ($title === '') {
    mf_fail('タイトル案を指定してください');
}
$limit = max(1, (int)($opt['limit'] ?? 10));
$min = (float)($opt['min'] ?? 0.3);

$rows = [];
foreach ((new MF\PostRepository($site))->all() as $p) {
    $rows[] = ['kind' => 'post', 'id' => $p['slug'], 'status' => $p['status'], 'title' => $p['title']];
}
$ideasFile = $site->dir . '/ideas.yml';
if (is_file($ideasFile)) {
    $ideas = (array)((Yaml::parseFile($ideasFile) ?? [])['ideas'] ?? []);
    foreach ($ideas as $i => $idea) {
        if (is_array($idea) && !empty($idea['title'])) {
            $rows[] = ['kind' => 'idea', 'id' => (string)($idea['slug'] ?? '#' . ($i + 1)), 'status' => (string)($idea['status'] ?? 'idea'),
                'title' => (string)$idea['title']];
        }
    }
}
foreach ($rows as &$r) {
    $r['score'] = round(MF\Similarity::coverage($title, $r['title']), 3);
    $r['jaccard'] = round(MF\Similarity::score($title, $r['title']), 3);
}
unset($r);
$rows = array_values(array_filter($rows, static fn($r) => $r['score'] >= $min));
usort($rows, static fn($a, $b) => $b['score'] <=> $a['score']);
$rows = array_slice($rows, 0, $limit);

if (isset($opt['json'])) {
    echo json_encode($rows, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR), "\n";
    exit(0);
}
if ($rows === []) {
    echo "類似候補はありません（しきい値 {$min}）\n";
    exit(0);
}
$errAt = (float)$site->get('validate.similarity_title', MF\Validator::DEFAULTS['similarity_title']);
foreach ($rows as $r) {
    $flag = $r['jaccard'] >= $errAt ? '！' : '  ';
    printf("%s%.2f (j %.2f)  [%s/%s] %s  (%s)\n", $flag, $r['score'], $r['jaccard'], $r['kind'], $r['status'], $r['title'], $r['id']);
}
echo "\n左の数値＝タイトル案の文字が相手に含まれる割合、j＝validate が使う類似度。\n！ は validate でエラーになる（j が {$errAt} 以上）\n";

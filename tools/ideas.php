<?php
// 使い方:
//   php tools/ideas.php [slug] list [--status=idea] [--json]
//   php tools/ideas.php [slug] coverage            キーワードごとの記事数・ネタ数・使った切り口
//   php tools/ideas.php [slug] add --title= --keyword= --angle= --layer=顕在|潜在 --category= --length=short|standard|long [--type=research|column] [--reader=] [--accept-similar]
//   php tools/ideas.php [slug] set <id> [--length=short|standard|long] [--order=N|none]
//       length：長さの目標を変える（目標に届かず short にするときなど）
//       order：書く順・公開する順（小さいほど先。write-articles と schedule が使う）。none で外す
//   php tools/ideas.php [slug] start <id> --slug=<記事slug>   status を writing にし、draft の雛形を作る
//   php tools/ideas.php [slug] finish <id> --result=done|failed|idea [--reason=]
// ideas.yml を直接編集せず、このツールで追記・更新する（スキルの手作業を減らすため）。
// 終了コード: 0 成功 / 1 使い方・入力の誤り / 2 類似しすぎ（validate でエラーになる） / 3 似たものがある（要確認）
//           / 4 short を足すと、standard・long がサイト全体の半数（site.yml の validate.standard_ratio）を下回る
declare(strict_types=1);
require dirname(__DIR__) . '/core/php_check.php';
require __DIR__ . '/_cli.php';

[$pos, $opt] = mf_args($argv);
$usage = 'php tools/ideas.php [slug] list|coverage|add|set|start|finish ...（先頭のコメント参照）';
$lengthHelp = '--length は short（1,000〜1,500字）/ standard（2,000〜3,000字）/ long（3,000字以上）です';
// slug を省略したとき（先頭がコマンド名）は、作業対象のサイトを使う。書き換えるコマンドでは対象サイトを表示する
$commands = ['list', 'coverage', 'add', 'set', 'start', 'finish'];
$hasSlug = isset($pos[0]) && !in_array($pos[0], $commands, true);
$site = mf_site_pos($pos, $hasSlug, $usage, in_array($pos[$hasSlug ? 1 : 0] ?? '', ['add', 'set', 'start', 'finish'], true));
$cmd = $pos[1] ?? '';
$store = new MF\Ideas($site);
$json = isset($opt['json']);

$str = static fn(string $k): string => is_string($opt[$k] ?? null) ? MF\Text::trim($opt[$k]) : '';
$printSimilar = static function (array $rows, float $hard): void {
    foreach (array_slice($rows, 0, 8) as $r) {
        printf("    %s%.2f (j %.2f)  [%s/%s] %s  (%s)\n", $r['jaccard'] >= $hard ? '！' : '  ', $r['score'], $r['jaccard'],
            $r['kind'], $r['status'], $r['title'], $r['id']);
    }
};

try {
    switch ($cmd) {
        case 'list':
            $status = $str('status');
            $rows = MF\Ideas::byOrder(array_values(array_filter($store->load(), static fn($i) => $status === '' || $i['status'] === $status)));
            if ($json) {
                echo json_encode($rows, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR), "\n";
                break;
            }
            if ($rows === []) {
                echo "該当するネタはありません\n";
                break;
            }
            foreach ($rows as $i) {
                printf("%s#%-3d %-7s %-9s %s／%s／%s／%s／%s\n      %s%s\n",
                    MF\Ideas::orderOf($i) === PHP_INT_MAX ? '' : '[順' . $i['order'] . '] ', $i['id'], $i['status'], $i['category'] ?? '',
                    $i['keyword'] ?? '', $i['angle'] ?? '', $i['layer'] ?? '', $i['type'] ?? '?', $i['length'] ?? 'length未設定', $i['title'],
                    !empty($i['slug']) ? "  → {$i['slug']}" : '');
                if (!empty($i['reason'])) {
                    echo "      理由: {$i['reason']}\n";
                }
            }
            break;

        case 'coverage':
            $rows = $store->coverage();
            if ($json) {
                echo json_encode($rows, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR), "\n";
                break;
            }
            $order = ['high' => 0, 'mid' => 1, 'low' => 2];
            usort($rows, static fn($a, $b) => [$order[$a['priority']] ?? 3, $a['posts'] + array_sum($a['ideas'])]
                <=> [$order[$b['priority']] ?? 3, $b['posts'] + array_sum($b['ideas'])]);
            echo "priority  記事  ネタ(未着手/執筆中/済/不合格)  カテゴリ   キーワード  ／ 使った切り口\n";
            foreach ($rows as $r) {
                $i = $r['ideas'];
                printf("%-8s  %3d   %d/%d/%d/%d                    %-9s  %s  ／ %s\n", $r['priority'], $r['posts'],
                    $i['idea'] ?? 0, $i['writing'] ?? 0, $i['done'] ?? 0, $i['failed'] ?? 0, $r['category'], $r['kw'],
                    $r['angles'] === [] ? '—' : implode('、', $r['angles']));
            }
            echo "\n切り口の候補: " . implode('、', $store->angles()) . "\n";
            echo MF\Ideas::balanceLine($store->balance()) . "\n";
            break;

        case 'add':
            $idea = [
                'title' => $str('title'), 'keyword' => $str('keyword'), 'angle' => $str('angle'), 'layer' => $str('layer'),
                'category' => $str('category'), 'type' => $str('type'), 'length' => $str('length'), 'reader' => $str('reader'),
            ];
            foreach (['title', 'keyword', 'angle', 'layer', 'category', 'length'] as $k) {
                if ($idea[$k] === '') {
                    mf_fail("--{$k} を指定してください" . ($k === 'length' ? "（{$lengthHelp}）" : ''));
                }
            }
            if (!isset(MF\Ideas::LENGTHS[$idea['length']])) {
                mf_fail($lengthHelp);
            }
            if (!in_array($idea['layer'], MF\Ideas::LAYERS, true)) {
                mf_fail('--layer は 顕在 か 潜在 です');
            }
            if (!isset($site->categories()[$idea['category']])) {
                mf_fail("category が site.yml にありません: {$idea['category']}（" . implode(', ', array_keys($site->categories())) . '）');
            }
            $forced = $site->requiresSources(['type' => 'column', 'category' => $idea['category']]);
            if ($idea['type'] === '') {
                $idea['type'] = $forced ? 'research' : '';
            } elseif (!in_array($idea['type'], ['research', 'column'], true)) {
                mf_fail('--type は research か column です');
            } elseif ($forced && $idea['type'] === 'column') {
                echo "注意: このカテゴリは research 扱いです（出典必須）。type を research にしました\n";
                $idea['type'] = 'research';
            }
            $known = array_map(static fn($r) => MF\Ideas::normKw($r['kw']), $store->coverage());
            if (!in_array(MF\Ideas::normKw($idea['keyword']), $known, true)) {
                mf_fail("keyword が keywords.yml にありません: {$idea['keyword']}（新しいキーワードは提案にとどめ、keywords.yml は勝手に変えない）");
            }
            if (!in_array($idea['angle'], $store->angles(), true)) {
                echo "注意: 切り口「{$idea['angle']}」は keywords.yml の angles にありません\n";
            }
            $ideas = $store->load();
            $sim = $store->similar($idea['title'], $ideas);
            $hard = $store->hardThreshold();
            $tooClose = array_values(array_filter($sim, static fn($r) => $r['jaccard'] >= $hard));
            if ($tooClose !== []) {
                echo "追加しません：タイトルが似すぎています（validate でエラーになる類似度 {$hard} 以上）\n";
                $printSimilar($sim, $hard);
                exit(2);
            }
            $near = array_values(array_filter($sim, static fn($r) => $r['score'] >= MF\Ideas::COVERAGE_WARN));
            if ($near !== [] && !isset($opt['accept-similar'])) {
                echo "保留：似たタイトルがあります。検索意図（読者の悩み・答える内容）が違うならタイトルを変えるか、\n"
                    . "違いがはっきりしているときだけ --accept-similar を付けて再実行してください\n";
                $printSimilar($sim, $hard);
                exit(3);
            }
            $idea['id'] = array_reduce($ideas, static fn($m, $i) => max($m, (int)$i['id']), 0) + 1;
            $idea['status'] = 'idea';
            $idea['created'] = date('Y-m-d');
            $after = $store->balance([...$ideas, $idea]);
            if ($idea['length'] === 'short' && $after['ratio'] < $after['min_ratio']) {
                echo "追加しません：short を足すと、standard・long がサイト全体の " . (int)round($after['min_ratio'] * 100) . "% を下回ります。\n"
                    . "  このネタが本当に short でよいか見直すか、先に standard・long のネタを足してください\n  "
                    . MF\Ideas::balanceLine($store->balance($ideas)) . "\n";
                exit(4);
            }
            $ideas[] = $idea;
            $store->save($ideas);
            echo "追加しました: #{$idea['id']} [{$idea['length']}] {$idea['title']}\n" . MF\Ideas::balanceLine($after) . "\n";
            break;

        case 'set':
            $id = (int)($pos[2] ?? 0);
            $len = $str('length');
            $ord = $str('order');
            if ($len === '' && $ord === '') {
                mf_fail('--length か --order を指定してください');
            }
            if ($len !== '' && !isset(MF\Ideas::LENGTHS[$len])) {
                mf_fail($lengthHelp);
            }
            if ($ord !== '' && $ord !== 'none' && !preg_match('/^[1-9]\d*$/', $ord)) {
                mf_fail('--order は 1 以上の整数か none です');
            }
            $ideas = $store->load();
            $idx = MF\Ideas::find($ideas, $id);
            if ($idx === null) {
                mf_fail("ネタ #{$id} がありません");
            }
            if ($ord !== '') {
                if ($ord === 'none') {
                    unset($ideas[$idx]['order']);
                } else {
                    $ideas[$idx]['order'] = (int)$ord;
                }
                $store->save($ideas);
                echo "#{$id} の order を " . ($ord === 'none' ? '外しました' : "{$ord} にしました") . "\n";
                if ($len === '') {
                    break;
                }
            }
            $old = (string)($ideas[$idx]['length'] ?? '未設定');
            $ideas[$idx]['length'] = $len;
            $store->save($ideas);
            // 記事ファイルがあれば front matter の length も合わせる
            $slug = (string)($ideas[$idx]['slug'] ?? '');
            foreach ((new MF\PostRepository($site))->all() as $p) {
                if ($slug !== '' && $p['slug'] === $slug) {
                    $file = $site->dir . '/' . $p['file'];
                    $raw = (string)file_get_contents($file);
                    $new = MF\FrontMatter::updateFields($raw, ['length' => $len]);
                    if ($new !== $raw && file_put_contents($file, $new) === false) {
                        mf_fail("書き込めません: {$file}");
                    }
                }
            }
            $b = $store->balance($ideas);
            echo "#{$id} の length を {$old} → {$len} にしました\n" . MF\Ideas::balanceLine($b) . "\n";
            if ($b['ratio'] < $b['min_ratio']) {
                echo "注意: standard・long が目標を下回っています。次の plan-ideas で standard・long のネタを足してください\n";
            }
            break;

        case 'start':
            $id = (int)($pos[2] ?? 0);
            $ideas = $store->load();
            $idx = MF\Ideas::find($ideas, $id);
            if ($idx === null) {
                mf_fail("ネタ #{$id} がありません");
            }
            $idea = $ideas[$idx];
            if (!in_array($idea['status'], ['idea', 'writing'], true)) {
                mf_fail("ネタ #{$id} は {$idea['status']} です（idea か writing のものだけ着手できます）");
            }
            $slug = $str('slug') !== '' ? $str('slug') : (string)($idea['slug'] ?? '');
            if (!preg_match(MF\Site::SLUG_RE, $slug)) {
                mf_fail('--slug に英小文字・数字・ハイフンの slug を指定してください（例: kihei-necklace-uru）');
            }
            $repo = new MF\PostRepository($site);
            $existing = null;
            foreach ($repo->all() as $p) {
                if ($p['slug'] === $slug) {
                    $existing = $p;
                }
            }
            if ($existing !== null && ($idea['slug'] ?? '') !== $slug) {
                mf_fail("slug {$slug} は既に使われています（{$existing['file']}）");
            }
            foreach ($ideas as $other) {
                if ((int)$other['id'] !== $id && ($other['slug'] ?? '') === $slug) {
                    mf_fail("slug {$slug} はネタ #{$other['id']} が使っています");
                }
            }
            // 執筆前の最終確認（記事だけと比べる。ネタ同士は追加時に確認済み）
            $sim = array_values(array_filter($store->similar((string)$idea['title'], [], $id, $slug), static fn($r) => $r['kind'] === 'post'));
            $hard = $store->hardThreshold();
            if (array_filter($sim, static fn($r) => $r['jaccard'] >= $hard) !== []) {
                echo "着手しません：既存の記事とタイトルが似すぎています。ネタを finish --result=failed にして次へ進んでください\n";
                $printSimilar($sim, $hard);
                exit(2);
            }
            $forced = $site->requiresSources(['type' => 'column', 'category' => (string)$idea['category']]);
            $type = $forced ? 'research' : (string)($idea['type'] ?? '');
            $ideas[$idx]['status'] = 'writing';
            $ideas[$idx]['slug'] = $slug;
            $store->save($ideas);

            $file = $existing !== null ? $site->dir . '/' . $existing['file']
                : $site->postsDir() . '/' . date('Y') . '/' . $slug . '.md';
            $created = false;
            if (!is_file($file)) {
                if (!is_dir(dirname($file)) && !mkdir(dirname($file), 0755, true)) {
                    mf_fail('ディレクトリを作れません: ' . dirname($file));
                }
                $fm = [
                    'title' => (string)$idea['title'], 'slug' => $slug, 'description' => '', 'category' => (string)$idea['category'],
                    'tags' => [], 'type' => $type === '' ? 'column' : $type, 'length' => (string)($idea['length'] ?? 'standard'),
                    'status' => 'draft', 'published_at' => null, 'updated_at' => null,
                    'keyword' => (string)$idea['keyword'], 'angle' => (string)$idea['angle'], 'sources' => [],
                    'summary' => [],
                    'quality' => ['intent' => 0, 'originality' => 0, 'accuracy' => 0, 'readability' => 0, 'total' => 0],
                    'sponsored' => false, 'noindex' => false,
                ];
                $yaml = Symfony\Component\Yaml\Yaml::dump($fm, 2, 2, Symfony\Component\Yaml\Yaml::DUMP_EMPTY_ARRAY_AS_SEQUENCE);
                $yaml = preg_replace('/^(published_at|updated_at): null$/mu', '$1:', $yaml) ?? $yaml;
                if (file_put_contents($file, "---\n{$yaml}---\n") === false) {
                    mf_fail("書き込めません: {$file}");
                }
                $created = true;
            }
            $rel = ltrim(substr(str_replace('\\', '/', $file), strlen($site->dir)), '/');
            echo "着手: #{$id} {$idea['title']}\n";
            echo "  ファイル: sites/{$site->slug}/{$rel}" . ($created ? '（雛形を作成）' : '（既存）') . "\n";
            echo "  keyword: {$idea['keyword']} ／ 切り口: {$idea['angle']} ／ 読者: {$idea['layer']}"
                . (!empty($idea['reader']) ? "（{$idea['reader']}）" : '') . "\n";
            $len = (string)($idea['length'] ?? '');
            if (isset(MF\Ideas::LENGTHS[$len])) {
                [$lo, $hi] = MF\Ideas::LENGTHS[$len];
                echo "  length: {$len}（目標 " . number_format($lo) . '字' . ($hi === null ? '以上' : '〜' . number_format($hi) . '字') . "。水増しはしない）\n";
            } else {
                echo "  length: 未設定（先に php tools/ideas.php {$site->slug} set {$id} --length=… で決める）\n";
            }
            echo '  type: ' . ($forced ? 'research（このサイト・カテゴリは必ず research。出典必須）'
                : ($type === '' ? '未定（数値・制度・価格・仕様・税金・法律に触れるなら research）' : $type)) . "\n";
            if ($sim !== []) {
                echo "  参考：タイトルが近い既存記事（内容が重ならないようにする）\n";
                $printSimilar($sim, $hard);
            }
            break;

        case 'finish':
            $id = (int)($pos[2] ?? 0);
            $result = $str('result');
            if (!in_array($result, ['done', 'failed', 'idea'], true)) {
                mf_fail('--result は done / failed / idea です');
            }
            $ideas = $store->load();
            $idx = MF\Ideas::find($ideas, $id);
            if ($idx === null) {
                mf_fail("ネタ #{$id} がありません");
            }
            if ($result === 'failed' && $str('reason') === '') {
                mf_fail('failed にするときは --reason で理由を書いてください');
            }
            if ($result === 'done') {
                $slug = (string)($ideas[$idx]['slug'] ?? '');
                $found = false;
                foreach ((new MF\PostRepository($site))->all() as $p) {
                    $found = $found || $p['slug'] === $slug;
                }
                if (!$found) {
                    mf_fail("記事ファイル（slug: {$slug}）が見つかりません");
                }
            }
            $ideas[$idx]['status'] = $result;
            if ($str('reason') !== '') {
                $ideas[$idx]['reason'] = $str('reason');
            } elseif ($result !== 'failed') {
                unset($ideas[$idx]['reason']);
            }
            $store->save($ideas);
            echo "#{$id} を {$result} にしました\n";
            break;

        default:
            mf_fail("使い方: {$usage}");
    }
} catch (Symfony\Component\Yaml\Exception\ParseException $e) {
    mf_fail('YAML を読めません: ' . $e->getMessage());
}

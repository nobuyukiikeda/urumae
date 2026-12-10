<?php
// 簡易テスト。使い方: php tests/run.php
// 一時ディレクトリにテスト用のサイトを作って、App・Validator・Scheduler を直接呼ぶ。
declare(strict_types=1);
require dirname(__DIR__) . '/core/php_check.php';

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}
require dirname(__DIR__) . '/core/bootstrap.php';

// E_ALL で実行し、Deprecated・Notice・Warning が1件でも出たらテスト失敗にする（vendor/ のライブラリも対象）
error_reporting(E_ALL);
$GLOBALS['mf_php_errors'] = [];
set_error_handler(static function (int $no, string $msg, string $file, int $line): bool {
    if (!(error_reporting() & $no)) {
        return false; // @ で意図的に抑止したもの
    }
    $GLOBALS['mf_php_errors'][] = sprintf('[%d] %s (%s:%d)', $no, $msg, str_replace('\\', '/', $file), $line);
    return true;
});

use MF\App;
use MF\PostRepository;
use MF\Scheduler;
use MF\Site;
use Symfony\Component\Yaml\Yaml;

// ---------------------------------------------------------------- 小さなテストランナー
$GLOBALS['mf_pass'] = 0;
$GLOBALS['mf_fail'] = [];
$GLOBALS['mf_group'] = '';

function group(string $name): void
{
    $GLOBALS['mf_group'] = $name;
    echo "\n■ {$name}\n";
}

function ok(bool $cond, string $label): void
{
    if ($cond) {
        $GLOBALS['mf_pass']++;
        echo "  ✓ {$label}\n";
    } else {
        $GLOBALS['mf_fail'][] = $GLOBALS['mf_group'] . ' / ' . $label;
        echo "  ✗ {$label}\n";
    }
}

function has(string $hay, string $needle): bool
{
    return str_contains($hay, $needle);
}

// ---------------------------------------------------------------- フィクスチャ
const NOW = 1796000000; // 固定の「現在時刻」
$tmpRoot = sys_get_temp_dir() . '/mf-test-' . getmypid() . '-' . bin2hex(random_bytes(3));

function rrmdir(string $d): void
{
    if (!is_dir($d)) {
        return;
    }
    foreach (scandir($d) ?: [] as $f) {
        if ($f !== '.' && $f !== '..') {
            is_dir("$d/$f") ? rrmdir("$d/$f") : unlink("$d/$f");
        }
    }
    rmdir($d);
}

register_shutdown_function(static fn() => rrmdir($GLOBALS['tmpRoot']));

/** @param array<string,mixed> $override */
function makeSite(string $name, array $override = []): Site
{
    $dir = $GLOBALS['tmpRoot'] . '/' . $name;
    mkdir($dir . '/content/posts/2026', 0777, true);
    mkdir($dir . '/content/pages', 0777, true);
    mkdir($dir . '/content/tools', 0777, true);
    mkdir($dir . '/cache', 0777, true);
    $config = array_replace_recursive([
        'slug' => $name,
        'name' => 'テストサイト',
        'tagline' => 'テスト用',
        'domain' => 'test.example',
        'concept' => 'テスト',
        'ymyl' => false,
        'research_categories' => ['zeikin'],
        'categories' => [['slug' => 'item', 'name' => 'アイテム'], ['slug' => 'zeikin', 'name' => '税金'], ['slug' => 'hinni', 'name' => '品位']],
        'operator' => ['name' => 'テスト編集部', 'contact_url' => null, 'related_businesses' => []],
        'ads' => ['mode' => 'none', 'adsense_client' => 'ca-pub-1234567890'],
        'analytics' => ['ga4_id' => null, 'gsc_verification' => null],
        'publish_per_day' => 1,
        'quality_threshold' => 15,
        'preview_token' => 'secret-token-123',
        'theme' => ['primary_color' => '#8a6d1f', 'logo_text' => 'テスト'],
        'tools' => [],
    ], $override);
    file_put_contents($dir . '/site.yml', Yaml::dump($config, 4));
    return new Site($dir);
}

/** @param array<string,mixed> $meta */
function writePost(Site $site, string $slug, array $meta = [], ?string $body = null): void
{
    $meta = array_merge([
        'title' => "記事 {$slug}",
        'slug' => $slug,
        'description' => "{$slug} の説明",
        'category' => 'item',
        'tags' => ['ネックレス'],
        'type' => 'column',
        'status' => 'published',
        'published_at' => date('c', NOW - 86400 * 3),
        'sources' => [],
        'quality' => ['intent' => 5, 'originality' => 4, 'accuracy' => 4, 'readability' => 4, 'total' => 17],
        'sponsored' => false,
        'noindex' => false,
    ], $meta);
    $body ??= defaultBody($slug);
    $yaml = Yaml::dump($meta, 2, 2);
    file_put_contents($site->postsDir() . "/2026/{$slug}.md", "---\n{$yaml}---\n{$body}");
    @touch($site->postsDir(), time() + 1); // index.json の再生成を確実にする
}

/** 記事ごとに見出しが重ならない本文（見出しの類似チェックに引っかからないように） */
function defaultBody(string $slug): string
{
    $h = static fn(int $i): string => substr(md5($slug . $i), 0, 10);
    return "導入文です。\n\n## {$h(1)}\n\n本文。\n\n## {$h(2)}\n\n本文。\n\n## {$h(3)}\n\n本文。\n";
}

function get(App $app, string $uri, array $query = []): MF\Response
{
    return $app->handle('GET', $uri, $query);
}

/** @return array<string,array<string,mixed>> slug => post */
function bySlug(array $posts): array
{
    $out = [];
    foreach ($posts as $p) {
        $out[$p["slug"]] ??= $p; // 重複 slug は最初のファイルを採る
    }
    return $out;
}

/**
 * kikinzoku のテスト用の複製（sites/zz-test-kin-<pid>）。設定・固定ページ・ツール・public は本物を使い、
 * 記事は tests/fixtures/kikinzoku-samples のサンプル（公開・予約中・draft・不合格）だけにする。
 * 本物の記事は増えたり消えたりするので、記事に依存するテストはこちらを使う。
 * 公開日は実行時の現在時刻から決める（CLI の validate は実際の現在時刻で判定するため）。
 */
function makeKinFixture(): Site
{
    $slug = 'zz-test-kin-' . getmypid();
    $dst = MF_ROOT . '/sites/' . $slug;
    register_shutdown_function(static fn() => rrmdir($dst));
    $src = MF_ROOT . '/sites/kikinzoku';
    $copy = static function (string $from, string $to) use (&$copy): void {
        @mkdir($to, 0777, true);
        foreach (scandir($from) ?: [] as $f) {
            if ($f !== '.' && $f !== '..') {
                is_dir("$from/$f") ? $copy("$from/$f", "$to/$f") : copy("$from/$f", "$to/$f");
            }
        }
    };
    foreach (['content/pages', 'content/tools', 'public'] as $d) {
        $copy("{$src}/{$d}", "{$dst}/{$d}");
    }
    @mkdir("{$dst}/cache", 0777, true);
    @mkdir("{$dst}/state", 0777, true);
    copy(MF_ROOT . '/sites/_template/state/live.json', "{$dst}/state/live.json");
    // slug をフォルダ名に合わせ、launch（初日の例外）は外す（サンプルの公開日は実行日によって変わるため）
    $yml = (string)file_get_contents("{$src}/site.yml");
    $yml = preg_replace(['/^slug: .*$/mu', '/^launch: .*$/mu'], ["slug: {$slug}", ''], $yml);
    file_put_contents("{$dst}/site.yml", $yml);
    $offsetDays = ['sample-kokuin-mikata' => -6, 'sample-tesuryo-kakunin' => -4, 'sample-houmon-kounyu' => 18, 'sample-ihin-kikinzoku' => 21];
    @mkdir("{$dst}/content/posts/2026", 0777, true);
    foreach (glob(__DIR__ . '/fixtures/kikinzoku-samples/*.md') ?: [] as $f) {
        $name = basename($f, '.md');
        $body = (string)file_get_contents($f);
        if (isset($offsetDays[$name])) {
            $at = date('Y-m-d\T08:00:00P', strtotime(date('Y-m-d')) + 86400 * $offsetDays[$name]);
            $body = preg_replace('/^published_at: .*$/mu', "published_at: {$at}", $body, 1);
        }
        file_put_contents("{$dst}/content/posts/2026/{$name}.md", $body);
    }
    return new Site($dst);
}

$kin = makeKinFixture();

// ================================================================ 1. 公開判定
group('公開判定（未来日付・draft・quality 不合格の予約記事は表示されず 404）');
$s = makeSite('visibility');
writePost($s, 'visible-post', ['title' => '公開中の記事 ネックレス', 'tags' => ['ネックレス', '共通タグ']]);
writePost($s, 'future-post', ['title' => '未来の記事 ネックレス', 'tags' => ['ネックレス', '共通タグ'], 'published_at' => date('c', NOW + 86400)]);
writePost($s, 'draft-post', ['title' => '下書きの記事 ネックレス', 'tags' => ['ネックレス', '共通タグ'], 'status' => 'draft', 'published_at' => date('c', NOW - 86400 * 5)]);
writePost($s, 'lowq-post', ['title' => '品質不合格の予約記事 ネックレス', 'tags' => ['ネックレス', '共通タグ'], 'published_at' => date('c', NOW + 86400 * 6),
    'quality' => ['intent' => 3, 'originality' => 3, 'accuracy' => 3, 'readability' => 3, 'total' => 12]]);
$app = new App($s, NOW);

$home = get($app, '/')->body;
ok(has($home, '/posts/visible-post/'), 'トップに公開記事が出る');
foreach (['future-post', 'draft-post', 'lowq-post'] as $hidden) {
    ok(!has($home, "/posts/{$hidden}/"), "トップに {$hidden} が出ない");
    ok(get($app, "/posts/{$hidden}/")->status === 404, "/posts/{$hidden}/ は 404");
}
ok(get($app, '/posts/visible-post/')->status === 200, '/posts/visible-post/ は 200');
$lists = [
    'カテゴリ' => get($app, '/category/item/')->body,
    'タグ' => get($app, '/tag/' . rawurlencode('共通タグ') . '/')->body,
    '検索' => get($app, '/search/', ['q' => 'ネックレス'])->body,
    'sitemap' => get($app, '/sitemap.xml')->body,
    'RSS' => get($app, '/feed.xml')->body,
];
foreach ($lists as $label => $html) {
    ok(has($html, 'visible-post'), "{$label} に公開記事が出る");
    ok(!has($html, 'future-post') && !has($html, 'draft-post') && !has($html, 'lowq-post'), "{$label} に非公開記事が出ない");
}
writePost($s, 'visible-two', ['title' => '公開中の記事その2', 'tags' => ['共通タグ'], 'published_at' => date('c', NOW - 86400 * 10)]);
$app = new App($s, NOW);
$detail = get($app, '/posts/visible-two/')->body;
ok(has($detail, '/posts/visible-post/'), '関連記事に公開記事が出る');
ok(!has($detail, 'future-post') && !has($detail, 'draft-post') && !has($detail, 'lowq-post'), '関連記事に非公開記事が出ない');
ok((new App($s, NOW + 86400 * 2))->handle('GET', '/posts/future-post/')->status === 200, '公開日時を過ぎると未来日付の記事が表示される');
ok(PostRepository::isPublic(['status' => 'published', 'published_ts' => NOW, 'errors' => []], NOW), 'published_at = 現在時刻 ちょうどは公開');
ok(!PostRepository::isPublic(['status' => 'published', 'published_ts' => NOW + 1, 'errors' => []], NOW), '1秒先は非公開');

group('パストラバーサル・不正な URL');
foreach (['/posts/../site.yml', '/posts/..%2F..%2Fsite.yml/', '/posts/Visible-Post/', '/posts/visible_post/', '/%2e%2e/site.yml', '/content/posts/2026/visible-post.md', '/cache/index.json', '/site/'] as $u) {
    ok(get($app, $u)->status === 404, "{$u} は 404");
}
ok(get($app, '/posts/visible-post')->status === 301, '末尾スラッシュなしは 301');

// ================================================================ 2. プレビュー
group('プレビュー（?preview=token で表示され noindex が付く）');
foreach (['future-post', 'draft-post', 'lowq-post'] as $slug) {
    $r = get($app, "/posts/{$slug}/", ['preview' => 'secret-token-123']);
    ok($r->status === 200, "{$slug} はプレビューで 200");
    ok(has($r->body, '<meta name="robots" content="noindex,nofollow">'), "{$slug} のプレビューに meta robots noindex");
    ok(($r->headers['X-Robots-Tag'] ?? '') === 'noindex, nofollow', "{$slug} のプレビューに X-Robots-Tag");
    ok(!has($r->body, 'rel="canonical"'), "{$slug} のプレビューに canonical を出さない");
}
ok(get($app, '/posts/draft-post/', ['preview' => 'wrong'])->status === 404, 'トークン違いは 404');
ok(get($app, '/posts/draft-post/', ['preview' => ''])->status === 404, '空のトークンは 404');
ok(get($app, '/posts/draft-post/', ['preview' => ['secret-token-123']])->status === 404, '配列で渡されたトークンは 404');
$normal = get($app, '/posts/visible-post/');
ok(!has($normal->body, 'noindex'), '通常表示の公開記事に noindex は付かない');
ok(has($normal->body, '<link rel="canonical" href="https://test.example/posts/visible-post/">'), '通常表示に canonical');
$s2 = makeSite('notoken', ['preview_token' => '']);
writePost($s2, 'draft-a', ['status' => 'draft']);
ok((new App($s2, NOW))->handle('GET', '/posts/draft-a/', ['preview' => ''])->status === 404, 'preview_token が空ならプレビューは無効');

// ================================================================ 3. タグ・カテゴリ・検索
group('タグ・カテゴリでの絞り込みと検索');
$s = makeSite('filter');
writePost($s, 'gold-ring', ['title' => '金の指輪を売る前に', 'description' => '指輪の査定ポイント', 'category' => 'item', 'tags' => ['指輪', '18金'], 'published_at' => date('c', NOW - 86400 * 1)]);
writePost($s, 'tax-guide', ['title' => '売却時の税金の基本', 'description' => '確定申告が必要なケース', 'category' => 'zeikin', 'type' => 'research', 'tags' => ['税金'], 'sources' => ['https://www.nta.go.jp/'], 'published_at' => date('c', NOW - 86400 * 2)]);
writePost($s, 'kokuin-basic', ['title' => '刻印の読み方', 'description' => 'K18 と Pt900 の意味', 'category' => 'hinni', 'tags' => ['刻印', '18金'], 'published_at' => date('c', NOW - 86400 * 3)]);
$app = new App($s, NOW);
$cat = get($app, '/category/item/')->body;
ok(has($cat, 'gold-ring') && !has($cat, 'tax-guide') && !has($cat, 'kokuin-basic'), 'カテゴリ item には gold-ring だけ');
ok(get($app, '/category/unknown/')->status === 404, '未定義カテゴリは 404');
$tag = get($app, '/tag/' . rawurlencode('18金') . '/')->body;
ok(has($tag, 'gold-ring') && has($tag, 'kokuin-basic') && !has($tag, 'tax-guide'), 'タグ 18金 には2本');
ok(get($app, '/tag/' . rawurlencode('存在しない') . '/')->status === 404, '記事のないタグは 404');
$cats = get($app, '/category/')->body;
ok(has($cats, '/category/zeikin/') && has($cats, '（1）'), 'カテゴリ一覧に件数');
$search = static fn(string $q) => get($app, '/search/', ['q' => $q])->body;
ok(has($search('指輪'), 'gold-ring') && !has($search('指輪'), 'tax-guide'), '検索：タイトルの部分一致');
ok(has($search('確定申告'), 'tax-guide'), '検索：description の部分一致');
ok(has($search('刻印'), 'kokuin-basic'), '検索：タグの一致');
$both = $search('18金 刻印');
ok(has($both, 'kokuin-basic') && !has($both, 'gold-ring'), '検索：スペース区切りは AND');
ok(has($search('k18'), 'kokuin-basic'), '検索：英字の大文字小文字を区別しない');
ok(has($search('存在しない語'), '0件'), '検索：該当なしは0件');
ok(has(get($app, '/search/', ['q' => '刻印'])->body, 'noindex'), '検索結果ページは noindex');

// ================================================================ 4. validate
group('validate のチェック');
$s = makeSite('validate');
writePost($s, 'base-article', ['title' => '喜平ネックレスを売る前に確認したいこと', 'published_at' => date('c', NOW - 86400 * 10)]);
(new PostRepository($s, NOW))->rebuild(); // ここまでが公開済み。以降に追加する記事は「初回公開前」として検査される
writePost($s, 'research-nosrc', ['type' => 'research', 'title' => '金の売却と税金のしくみ']);
writePost($s, 'rescat-nosrc', ['category' => 'zeikin', 'type' => 'column', 'title' => '確定申告が必要になるケース', 'published_at' => date('c', NOW - 86400 * 20)]);
writePost($s, 'research-ok', ['type' => 'research', 'title' => 'プラチナ相場の見方', 'sources' => ['https://example.com/a'], 'published_at' => date('c', NOW - 86400 * 30)]);
$day = strtotime('2027-01-10 08:00:00');
writePost($s, 'same-day-1', ['title' => '片方だけのピアスの扱い方', 'published_at' => date('c', $day)]);
writePost($s, 'same-day-2', ['title' => '金歯は買い取ってもらえるのか', 'published_at' => date('c', $day + 3600)]);
writePost($s, 'similar-title', ['title' => '喜平ネックレスを売る前に確認したいこと！', 'status' => 'draft', 'published_at' => null]);
writePost($s, 'experience', ['title' => '指輪の査定ポイント', 'status' => 'draft', 'published_at' => null],
    "## はじめに\n\n実際に使ってみたところ、査定は早かったです。私が売ったときは本人確認がありました。\n\n## まとめ\n\n以上です。\n\n## 補足\n\nなし。\n");
writePost($s, 'neutral-ng', ['title' => 'インゴット売却の流れ', 'status' => 'draft', 'published_at' => null],
    "## はじめに\n\nおすすめ業者ランキングを紹介します。今が売り時です。\n\n## 手順\n\nなし。\n\n## まとめ\n\nなし。\n");
writePost($s, 'hedged', ['title' => 'ダイヤ付き指輪の査定', 'status' => 'draft', 'published_at' => null],
    "## はじめに\n\n試してみたい方は、まず刻印を見ましょう。\n\n## 手数料\n\n手数料は10%程度が目安です。\n\n## まとめ\n\nなし。\n");
writePost($s, 'missing-req', ['description' => '', 'title' => '金貨を売る方法', 'status' => 'draft', 'published_at' => null]);
writePost($s, 'bad-category', ['category' => 'nope', 'title' => '銀食器の売り方', 'status' => 'draft', 'published_at' => null]);
mkdir($s->postsDir() . '/2027');
file_put_contents($s->postsDir() . '/2027/base-article.md', str_replace('喜平ネックレスを売る前に確認したいこと', '重複スラッグの別記事', (string)file_get_contents($s->postsDir() . '/2026/base-article.md')));
writePost($s, 'similar-h2', ['title' => 'まったく別のタイトル', 'status' => 'draft', 'published_at' => null],
    defaultBody('base-article'));

$repo = new PostRepository($s, NOW);
$all = bySlug($repo->rebuild());
$errs = static fn(string $slug) => implode("\n", $all[$slug]['errors'] ?? []);
$warns = static fn(string $slug) => implode("\n", $all[$slug]['warnings'] ?? []);
ok($all["base-article"]["errors"] === [], "基準記事はエラーなし" . ($all["base-article"]["errors"] ? "（" . implode(" / ", $all["base-article"]["errors"]) . "）" : ""));
ok(has($errs('research-nosrc'), 'sources が空'), 'type=research で出典なし → エラー');
ok(has($errs('rescat-nosrc'), 'sources が空'), 'research_categories のカテゴリで出典なし → エラー');
ok($all['research-ok']['errors'] === [], '出典ありの research はエラーなし');
ok($all['same-day-1']['errors'] === [], '同じ日の1本目はエラーなし');
ok(has($errs('same-day-2'), 'publish_per_day'), '同じ日の2本目 → エラー');
ok(has($errs('similar-title'), 'タイトルが base-article と似ています'), '類似タイトル → エラー');
ok(has($errs('similar-h2'), '見出し構成が'), '見出し構成の類似 → エラー');
ok(has($warns('experience'), '実体験を装う表現') && has($warns('experience'), '使ってみた') && has($warns('experience'), '私が売った'), '実体験を装う表現 → 警告');
ok($all['experience']['errors'] === [], '実体験の表現は警告のみ（エラーにはしない）');
ok(has($warns('neutral-ng'), 'おすすめ業者') && has($warns('neutral-ng'), 'ランキング') && has($warns('neutral-ng'), '今が売り時'), '中立性ルールに反しそうな表現 → 警告');
ok(!has($warns('hedged'), '実体験') && !has($warns('hedged'), '出典のない数値'), '「試してみたい」「目安」は警告しない');
ok(has($errs('missing-req'), '必須項目 description'), '必須項目の欠け → エラー');
ok(has($errs('bad-category'), 'category が site.yml に定義されていません'), '未定義カテゴリ → エラー');
$dupe = array_values(array_filter($repo->all(), static fn($p) => $p['file'] === 'content/posts/2027/base-article.md'))[0];
ok(has(implode("\n", $dupe['errors']), 'slug が重複'), 'slug の重複 → エラー');
ok(has($warns('base-article'), '本文が短すぎます'), '本文が 1,000字未満 → 「短すぎる」警告');
ok(!isset($all['same-day-2']) || !PostRepository::isPublic($all['same-day-2'], $day + 7200), 'validate エラーの記事は公開日を過ぎても非公開');

// CLI の終了コード
$cliOut = [];
exec(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg(MF_ROOT . '/tools/validate.php') . ' ' . $kin->slug . ' --quiet 2>&1', $cliOut, $code);
ok($code === 1 && has(implode("\n", $cliOut), 'sample-ihin-kikinzoku'), 'tools/validate.php は不合格サンプルを検出して終了コード 1（kikinzoku の複製）');

// ================================================================ 5. schedule
group('schedule（1日 publish_per_day 本を守る）');
$s = makeSite('schedule');
$start = '2027-02-01';
writePost($s, 'already', ['title' => '予約済みの記事', 'published_at' => '2027-02-02T08:00:00+09:00']);
writePost($s, 'draft-a', ['title' => '下書きA 金貨', 'status' => 'draft', 'published_at' => null]);
writePost($s, 'draft-b', ['title' => '下書きB 銀食器', 'status' => 'draft', 'published_at' => null]);
writePost($s, 'draft-c', ['title' => '下書きC インゴット', 'status' => 'draft', 'published_at' => null]);
writePost($s, 'draft-lowq', ['title' => '下書きD 不合格', 'status' => 'draft', 'published_at' => null, 'quality' => ['total' => 10]]);
writePost($s, 'draft-err', ['title' => '下書きE 出典なし', 'type' => 'research', 'status' => 'draft', 'published_at' => null]);
$repo = new PostRepository($s);
$sch = new Scheduler($s, $repo);
$before = (string)file_get_contents($s->postsDir() . '/2026/draft-a.md');
$plan = $sch->plan($start, '08:00', strtotime('2027-01-31 12:00'));
$dates = array_map(static fn($r) => substr($r['published_at'], 0, 10), $plan);
ok(count($plan) === 3, '対象は合格した draft の3本だけ（不合格・エラーは除外）');
ok($dates === ['2027-02-01', '2027-02-03', '2027-02-04'], '予約済みの 2/2 を飛ばして 1日1本で割り振る（' . implode(', ', $dates) . '）');
ok(count($dates) === count(array_unique($dates)), '同じ日に2本入らない');
ok(substr($plan[0]['published_at'], 11, 5) === '08:00', '--time の時刻で予約');
ok((string)file_get_contents($s->postsDir() . '/2026/draft-a.md') === $before, 'plan（dry-run 相当）ではファイルを変えない');
$sch->apply($plan);
$after = bySlug($repo->rebuild());
ok($after['draft-a']['status'] === 'published' && $after['draft-a']['published_at'] === '2027-02-01T08:00:00+09:00', 'apply で status と published_at を書き換える');
ok(has((string)file_get_contents($s->postsDir() . '/2026/draft-a.md'), "title: '下書きA 金貨'") || has((string)file_get_contents($s->postsDir() . '/2026/draft-a.md'), 'title: 下書きA 金貨'), '他の front matter の行はそのまま');
ok(array_sum(array_map(static fn($p) => count($p['errors']), [$after['draft-a'], $after['draft-b'], $after['draft-c'], $after['already']])) === 0, '割り振り後に validate エラーなし');
ok($after['draft-lowq']['status'] === 'draft' && $after['draft-err']['status'] === 'draft', '不合格・エラーの draft は draft のまま');
ok($sch->plan('2027-02-01', '08:00', strtotime('2027-01-31 12:00')) === [], '2回目は対象なし');
$threw = false;
try {
    $sch->plan('2020-01-01', '08:00', strtotime('2027-01-31 12:00'));
} catch (InvalidArgumentException) {
    $threw = true;
}
ok($threw, '過去の開始日は拒否する');

$s = makeSite('schedule2', ['publish_per_day' => 2]);
foreach (['x1', 'x2', 'x3'] as $i => $slug) {
    writePost($s, "draft-{$slug}", ['title' => "記事{$slug} " . ['金', '銀', '白金'][$i], 'status' => 'draft', 'published_at' => null]);
}
$plan = (new Scheduler($s, new PostRepository($s)))->plan('2027-03-01', '09:00', strtotime('2027-02-01'));
ok(array_map(static fn($r) => substr($r['published_at'], 0, 16), $plan) === ['2027-03-01T09:00', '2027-03-01T10:00', '2027-03-02T09:00'], 'publish_per_day=2 なら1日2本（時刻を1時間ずらす）');

// ================================================================ 5b. 初日の例外（launch）
group('初日の例外（launch: { date, count }）');
$launchDrafts = static function (Site $s, int $n): void {
    $words = ['金貨', '銀食器', 'インゴット', '喜平', '指輪', '時計', '歯科', '仏具'];
    for ($i = 0; $i < $n; $i++) {
        writePost($s, "ld-{$i}", ['title' => "下書き{$i} {$words[$i]}", 'status' => 'draft', 'published_at' => null]);
    }
};
$hm = static fn(array $plan) => array_map(static fn($r) => substr($r['published_at'], 0, 16), $plan);

// schedule：launch.date の日に count 本、翌日から1日1本
$s = makeSite('launch1', ['launch' => ['date' => '2027-04-01', 'count' => 3]]);
$launchDrafts($s, 5);
$plan = (new Scheduler($s, new PostRepository($s)))->plan('2027-04-01', '08:00', strtotime('2027-03-31 12:00'));
ok($hm($plan) === ['2027-04-01T08:00', '2027-04-01T08:01', '2027-04-01T08:02', '2027-04-02T08:00', '2027-04-03T08:00'],
    '初日は count 本（同じ時刻から1分ずつ）、翌日から1日1本（' . implode(', ', $hm($plan)) . '）');

// 引用符付きの日付でも同じ。開始日が launch.date より前なら、その日までは1日1本
$s = makeSite('launch2', ['launch' => ['date' => '2027-04-03', 'count' => 3]]);
file_put_contents($s->dir . '/site.yml', str_replace("date: '2027-04-03'", 'date: 2027-04-03', (string)file_get_contents($s->dir . '/site.yml')));
$s = new Site($s->dir);
ok($s->launch() === ['date' => '2027-04-03', 'count' => 3], '引用符なしの日付（YAML のタイムスタンプ）も読める');
$launchDrafts($s, 6);
$plan = (new Scheduler($s, new PostRepository($s)))->plan('2027-04-01', '08:00', strtotime('2027-03-31 12:00'));
ok($hm($plan) === ['2027-04-01T08:00', '2027-04-02T08:00', '2027-04-03T08:00', '2027-04-03T08:01', '2027-04-03T08:02', '2027-04-04T08:00'],
    'launch.date より前の日は1日1本のまま（' . implode(', ', $hm($plan)) . '）');

// 過去の launch.date は新しい割り振りに効かない
$s = makeSite('launch3', ['launch' => ['date' => '2027-03-01', 'count' => 10]]);
$launchDrafts($s, 3);
$plan = (new Scheduler($s, new PostRepository($s)))->plan('2027-04-01', '08:00', strtotime('2027-03-31 12:00'));
ok($hm($plan) === ['2027-04-01T08:00', '2027-04-02T08:00', '2027-04-03T08:00'], '過去の launch.date は割り振りに使わない');
ok($s->dayLimit('2027-03-01', '2027-03-31') === 1 && $s->dayLimit('2027-03-01') === 10, 'dayLimit：今日を渡すと過去の launch は 1、渡さなければ 10');

// validate：launch.date の日は count 本まで、それ以外の日は publish_per_day
$s = makeSite('launch4', ['launch' => ['date' => '2027-05-01', 'count' => 3]]);
foreach (['金貨', '銀食器', 'インゴット', '喜平'] as $i => $w) {
    writePost($s, "lv-{$i}", ['title' => "初日の記事{$i} {$w}", 'published_at' => sprintf('2027-05-01T08:%02d:00+09:00', $i)]);
}
writePost($s, 'lv-next-1', ['title' => '翌日の記事 指輪', 'published_at' => '2027-05-02T08:00:00+09:00']);
writePost($s, 'lv-next-2', ['title' => '翌日の記事2 時計', 'published_at' => '2027-05-02T09:00:00+09:00']);
$all = bySlug((new PostRepository($s, NOW))->rebuild());
ok($all['lv-0']['errors'] === [] && $all['lv-1']['errors'] === [] && $all['lv-2']['errors'] === [], 'launch.date の日は count（3）本までエラーなし');
ok(has(implode('', $all['lv-3']['errors']), 'launch.count（3）を超えています'), '初日の count+1 本目 → エラー');
ok($all['lv-next-1']['errors'] === [] && has(implode('', $all['lv-next-2']['errors']), 'publish_per_day（1）'), '翌日は publish_per_day のまま');

// launch.date が過ぎて index を作り直しても、初日に公開した記事は止まらない
$all = bySlug((new PostRepository($s, strtotime('2027-06-01')))->rebuild());
ok($all['lv-0']['errors'] === [] && $all['lv-2']['errors'] === [], 'launch.date を過ぎて再生成しても、初日の記事はエラーにならない');

// ideas.yml の order の順に割り振る（order の無い記事は後ろにファイル名順）
$s = makeSite('launch-order', ['launch' => ['date' => '2027-04-01', 'count' => 2]]);
$launchDrafts($s, 4);
file_put_contents($s->dir . '/ideas.yml', "ideas:\n"
    . "  - { id: 1, title: 一, keyword: k, angle: a, layer: 潜在, category: item, status: done, slug: ld-3, order: 1 }\n"
    . "  - { id: 2, title: 二, keyword: k, angle: a, layer: 潜在, category: item, status: done, slug: ld-1, order: 2 }\n");
$plan = (new Scheduler($s, new PostRepository($s)))->plan('2027-04-01', '08:00', strtotime('2027-03-31 12:00'));
ok(array_column($plan, 'slug') === ['ld-3', 'ld-1', 'ld-0', 'ld-2'] && $hm($plan)[1] === '2027-04-01T08:01',
    'order の付いた記事を初日に先に割り振り、残りはファイル名順（' . implode(', ', array_column($plan, 'slug')) . '）');

// 書式が正しくない launch は使わず、警告する
$s = makeSite('launch5', ['launch' => ['date' => '4月1日', 'count' => 10]]);
ok($s->launch() === null && $s->dayLimit('2027-04-01') === 1, '書式が正しくない launch は使わない');
writePost($s, 'lw', ['title' => '警告確認']);
ok(has(implode("\n", MF\Validator::siteWarnings($s, (new PostRepository($s, NOW))->rebuild())), 'launch の書式が正しくない'), '書式が正しくない launch → サイト単位の警告');
$s = makeSite('launch6', ['launch' => ['date' => '2027-04-01', 'count' => 0]]);
ok($s->launch() === null, 'count が 0 の launch は使わない');

// ================================================================ 6. エスケープ
group('出力のエスケープ');
$s = makeSite('escape', ['name' => 'サイト<b>名</b>']);
writePost($s, 'xss', [
    'title' => '<script>alert("t")</script>タイトル',
    'description' => '"><img src=x onerror=alert(1)>',
    'tags' => ['<i>tag</i>', 'a"b'],
    'sources' => ['javascript:alert(1)', 'https://example.com/?a=1&b=<2>'],
    'type' => 'column',
], "## 見出し<script>alert('h')</script>\n\n<script>alert('body')</script>\n\n<img src=x onerror=alert(2)>\n\n[click](javascript:alert(3))\n\n## 次\n\n**太字** とリンク [外部](https://example.org/)\n\n## 最後\n\n</script><script>alert(4)</script>\n");
$app = new App($s, NOW);
$html = get($app, '/posts/xss/')->body;
ok(!preg_match('/<script>alert/iu', $html), '<script>alert がそのまま出ない');
ok(!preg_match('/<img[^>]+onerror/iu', $html), 'onerror 付きの img タグが出ない');
ok(!has($html, 'href="javascript:'), 'javascript: の href が出ない');
ok(has($html, '&lt;script&gt;alert(&quot;t&quot;)&lt;/script&gt;タイトル'), 'タイトルはエスケープされて表示');
ok(has($html, 'サイト&lt;b&gt;名&lt;/b&gt;'), 'サイト名もエスケープ');
ok(has($html, '&lt;i&gt;tag&lt;/i&gt;'), 'タグ名もエスケープ');
ok(has($html, '<strong>太字</strong>'), '通常の Markdown は HTML になる');
preg_match_all('#<script type="application/ld\+json">(.*?)</script>#su', $html, $m);
ok(count($m[1]) === 2 && !has(implode('', $m[1]), '<'), 'JSON-LD は2つ（Article・BreadcrumbList）で < を含まない');
ok(is_array(json_decode($m[1][0] ?? '', true)), 'JSON-LD は正しい JSON');
$q = '"><script>alert(9)</script>';
$sr = get($app, '/search/', ['q' => $q])->body;
ok(!has($sr, '<script>alert(9)') && has($sr, '&quot;&gt;&lt;script&gt;'), '検索語の反射はエスケープ');
$tagPage = get($app, '/tag/' . rawurlencode('<i>tag</i>') . '/')->body;
ok(!has($tagPage, '<i>tag</i>'), 'タグページの見出しもエスケープ');
$feed = get($app, '/feed.xml')->body;
ok(!has($feed, '<script>') && @simplexml_load_string($feed) !== false, 'RSS は正しい XML で script を含まない');
ok(@simplexml_load_string(get($app, '/sitemap.xml')->body) !== false, 'sitemap は正しい XML');

group('sponsored（PR 表記と rel="sponsored"）');
writePost($s, 'pr-post', ['title' => 'PR記事', 'sponsored' => true, 'published_at' => date('c', NOW - 86400 * 7)], "## A\n\n[外部](https://shop.example.net/) と [内部](https://test.example/posts/xss/)\n\n## B\n\nx\n\n## C\n\nx\n");
$app = new App($s, NOW);
$pr = get($app, '/posts/pr-post/')->body;
ok(has($pr, 'class="pr-label"'), 'PR 表記を出す');
ok(has($pr, 'href="https://shop.example.net/" rel="sponsored noopener"'), '外部リンクに rel="sponsored"');
ok(!has($pr, 'href="https://test.example/posts/xss/" rel='), '自サイトへのリンクには付けない');
ok(!has(get($app, '/posts/xss/')->body, 'sponsored'), 'sponsored でない記事には付けない');

// ================================================================ 7. 広告
group('広告（ads.mode）');
$long = "## 長い記事の導入\n\n" . str_repeat('あ', 2500) . "\n\n## 長い記事の本題\n\n" . str_repeat('い', 2500) . "\n\n## 長い記事のまとめ\n\nう\n";
$short = "## 短文の始まり\n\n短い。\n\n## 短文の中ほど\n\n短い。\n\n## 短文の終わり\n\n短い。\n";
$adMarkers = ['adsbygoogle', 'pagead', 'googlesyndication', 'スポンサーリンク', 'ad-slot', 'data-ad-client', 'ca-pub-'];
foreach (['none', 'minimal', 'standard'] as $mode) {
    $s = makeSite("ads-{$mode}", ['ads' => ['mode' => $mode, 'adsense_client' => 'ca-pub-1234567890']]);
    writePost($s, 'long-post', ['title' => '長い記事'], $long);
    writePost($s, 'short-post', ['title' => '短い記事', 'published_at' => date('c', NOW - 86400 * 9)], $short);
    $app = new App($s, NOW);
    $longHtml = get($app, '/posts/long-post/')->body;
    $shortHtml = get($app, '/posts/short-post/')->body;
    $countSlots = static fn(string $h) => substr_count($h, '<aside class="ad-slot');
    if ($mode === 'none') {
        $pages = [$longHtml, $shortHtml, get($app, '/')->body, get($app, '/category/item/')->body, get($app, '/search/', ['q' => '記事'])->body,
            get($app, '/nothing-here/')->body, get($app, '/sitemap.xml')->body, get($app, '/feed.xml')->body, get($app, '/assets/style.css')->body];
        $found = [];
        foreach ($pages as $h) {
            foreach (array_diff($adMarkers, ['ad-slot']) as $mk) {
                if (has($h, $mk)) {
                    $found[] = $mk;
                }
            }
            if (has($h, 'class="ad-slot')) {
                $found[] = 'ad-slot';
            }
        }
        ok($found === [], 'none：adsense_client が設定されていても広告関連の出力がない' . ($found ? '（' . implode(',', array_unique($found)) . '）' : ''));
    } elseif ($mode === 'minimal') {
        ok($countSlots($shortHtml) === 1 && strpos($shortHtml, 'ad-bottom') !== false, 'minimal：短い記事は記事下の1枠');
        ok($countSlots($longHtml) === 2 && strpos($longHtml, 'ad-middle') < strpos($longHtml, 'id="h-2"'), 'minimal：4,000字超は2つ目の h2 の直前に1枠追加');
        ok(has($longHtml, 'スポンサーリンク') && has($longHtml, 'min-height'), '枠に「スポンサーリンク」と高さの予約');
        ok(substr_count($longHtml, 'adsbygoogle.js') === 1, 'ローダーは1回だけ');
        ok(!has(get($app, '/')->body, 'adsbygoogle'), 'トップページには広告を出さない');
    } else {
        ok($countSlots($shortHtml) === 3, 'standard：記事上・記事中・記事下の3枠');
    }
    ok(!has($longHtml, 'enable_page_level_ads') && !has($longHtml, 'data-ad-format="autorelaxed"') && !has($longHtml, 'overlays'), "{$mode}：自動広告・アンカー・ビネットのコードがない");
}

// ================================================================ 8. 同梱サイト kikinzoku
group('sites/kikinzoku（設定・固定ページ・ツールは本物、記事はテスト用のサンプル）');
$k = $kin;
$app = new App($k, time());
ok(get($app, '/')->status === 200, 'トップ 200');
ok(get($app, '/posts/sample-kokuin-mikata/')->status === 200, 'sample-kokuin-mikata（column・公開）200');
ok(get($app, '/posts/sample-tesuryo-kakunin/')->status === 200, 'sample-tesuryo-kakunin（research・公開）200');
ok(get($app, '/posts/sample-houmon-kounyu/')->status === 404, 'sample-houmon-kounyu（未来日付）404');
ok(get($app, '/posts/sample-kireta-necklace/')->status === 404, 'sample-kireta-necklace（draft）404');
ok(get($app, '/posts/sample-ihin-kikinzoku/')->status === 404, 'sample-ihin-kikinzoku（予約中・quality 不合格）404');
foreach (['about', 'privacy', 'disclaimer', 'contact'] as $pg) {
    ok(get($app, "/{$pg}/")->status === 200, "固定ページ /{$pg}/ 200");
}
$about = get($app, '/about/')->body;
ok(has($about, '特定の買取業者とは関係がない、中立の立場で運営しています'), '運営者情報に中立の明記');
ok(has($about, '貴金属売る前に読むサイト編集部'), '運営者情報に operator.name');
ok(has(get($app, '/contact/')->body, '準備中'), 'contact_url が空ならお問い合わせは「準備中」');
ok(get($app, '/tools/kokuin-hayamihyo/')->status === 200 && has(get($app, '/tools/kokuin-hayamihyo/')->body, 'K18GP'), '刻印の早見表 200');
$sim = get($app, '/tools/kaitori-simulator/', ['grade' => 'K18', 'weight' => '10', 'price' => '20000']);
ok($sim->status === 200 && has($sim->body, '150,000円') && has($sim->body, '127,500円'), 'シミュレーター：K18 10g 相場20,000円 → 150,000円、手数料15%で127,500円');
ok(has(get($app, '/tools/kaitori-simulator/', ['grade' => '<x>', 'weight' => 'abc', 'price' => '-1'])->body, '品位を選んでください'), 'シミュレーター：不正な入力はエラー表示');
ok(get($app, '/tools/unknown/')->status === 404, '未定義のツールは 404');
$all = '';
foreach (['/', '/posts/sample-kokuin-mikata/', '/posts/sample-tesuryo-kakunin/', '/about/', '/privacy/', '/tools/kaitori-simulator/', '/category/hinni/'] as $u) {
    $all .= get($app, $u)->body;
}
$hit = array_filter(['adsbygoogle', 'pagead', 'googlesyndication', 'スポンサーリンク', 'ad-slot', 'data-ad-client'], static fn($mk) => has($all, $mk));
ok($hit === [], 'kikinzoku（ads.mode: none）の各ページに広告関連の出力がない');
ok(trim((string)file_get_contents(MF_ROOT . '/sites/kikinzoku/public/ads.txt')) === '', 'kikinzoku の ads.txt は空');

// ================================================================ 9. 公開済み記事の扱い
group('公開済みの記事は、エラーが出ても表示を続ける');
$s = makeSite('sticky');
writePost($s, 'live-a', ['title' => '喜平ネックレスを売る前に確認したいこと', 'published_at' => date('c', NOW - 86400 * 10)]);
writePost($s, 'live-b', ['title' => '金貨の買取で確認すること', 'published_at' => date('c', NOW - 86400 * 5)]);
$app = new App($s, NOW);
ok(get($app, '/posts/live-a/')->status === 200 && get($app, '/posts/live-b/')->status === 200, '既存の2本は公開中');

// 似たタイトルの予約記事を追加
writePost($s, 'similar-future', ['title' => '喜平ネックレスを売る前に確認したいこと（改訂）', 'published_at' => date('c', NOW + 86400 * 2)]);
$app = new App($s, NOW);
$idx = bySlug($app->repo()->all());
ok(get($app, '/posts/live-a/')->status === 200, '似た予約記事を追加しても、公開済みの live-a は 200 のまま');
ok($idx['live-a']['errors'] === [] && !has(implode('', $idx['live-a']['warnings']), '似ています'), '類似エラーは live-a には付かない');
ok(has(implode('', $idx['similar-future']['errors']), 'live-a と似ています'), '類似エラーは published_at が新しい予約記事に付く');
ok((new App($s, NOW + 86400 * 3))->handle('GET', '/posts/similar-future/')->status === 404, '予約記事は公開日を過ぎてもエラーがあれば 404');
// 公開日を過ぎてから index を作り直しても、止まっていた記事は止まったまま
$later = new PostRepository($s, NOW + 86400 * 3);
$later->rebuild();
$idx = bySlug($later->all());
ok($idx['similar-future']['errors'] !== [] && !PostRepository::isPublic($idx['similar-future'], NOW + 86400 * 3), '公開日を過ぎて再生成しても、エラーで止まっていた記事は止まったまま');
ok(PostRepository::isPublic($idx['live-a'], NOW + 86400 * 3), 'その再生成でも live-a は公開のまま');

// 公開済みより古い日付（バックデート）で似た記事を追加しても、エラーは新しく追加した方に付く
$s = makeSite('sticky2');
writePost($s, 'live-a', ['title' => '喜平ネックレスを売る前に確認したいこと', 'published_at' => date('c', NOW - 86400 * 10)]);
(new PostRepository($s, NOW))->rebuild();
writePost($s, 'backdated', ['title' => '喜平ネックレスを売る前に確認したいこと！', 'published_at' => date('c', NOW - 86400 * 30)]);
writePost($s, 'same-day-new', ['title' => '銀のスプーンの売り方', 'published_at' => date('c', NOW - 86400 * 10 + 3600)]);
$app = new App($s, NOW);
$idx = bySlug($app->repo()->all());
ok(get($app, '/posts/live-a/')->status === 200, 'バックデートの似た記事を追加しても live-a は 200');
ok(get($app, '/posts/backdated/')->status === 404 && has(implode('', $idx['backdated']['errors']), 'live-a と似ています'), '類似エラーは新しく追加した（未公開の）記事に付く');
ok(get($app, '/posts/same-day-new/')->status === 404 && has(implode('', $idx['same-day-new']['errors']), 'publish_per_day'), '公開済みと同じ日に追加した記事の方が本数超過になる');
ok($idx['live-a']['errors'] === [], 'live-a にはエラーが付かない');

// 公開済みの記事自体を編集してエラーになった場合：表示を続け、警告として報告
writePost($s, 'live-a', ['title' => '喜平ネックレスを売る前に確認したいこと', 'published_at' => date('c', NOW - 86400 * 10),
    'quality' => ['total' => 9], 'type' => 'research']);
$app = new App($s, NOW);
$idx = bySlug($app->repo()->all());
$liveWarn = implode("\n", $idx['live-a']['warnings']);
ok(get($app, '/posts/live-a/')->status === 200, '公開済みの記事が quality 不合格・出典なしになっても 200 のまま');
ok($idx['live-a']['errors'] === [] && has($liveWarn, PostRepository::LIVE_PREFIX . 'quality.total') && has($liveWarn, PostRepository::LIVE_PREFIX . 'research 扱い'), 'そのエラーは「公開中のため表示を継続」の警告になる');

// state/live.json の中身
$liveFile = $s->dir . '/state/live.json';
$liveJson = json_decode((string)file_get_contents($liveFile), true);
ok(($liveJson['posts']['live-a']['live_since'] ?? '') === date('c', NOW - 86400 * 10)
    && ($liveJson['posts']['live-a']['file'] ?? '') === 'content/posts/2026/live-a.md', 'live.json に公開済みの記事の slug・公開日時・ファイルが記録される');
ok(isset($liveJson['posts']['live-a']), '公開済みの記事がエラーになっても live.json から消えない');
ok(!isset($liveJson['posts']['backdated']) && !isset($liveJson['posts']['same-day-new']), 'エラーで止めた記事は live.json に載らない');

// cache を消して作り直しても、live.json を基準に判定する
@unlink($app->repo()->indexFile());
$app = new App($s, NOW);
ok(get($app, '/posts/live-a/')->status === 200, 'cache を消して作り直しても、live.json にある公開済みの記事は 200');
ok(get($app, '/posts/backdated/')->status === 404 && get($app, '/posts/same-day-new/')->status === 404, 'cache を消して作り直しても、エラーで止めていた過去日付の記事は 404');

group('live.json があれば、cache を消しても止めていた予約記事は表示されない');
$s = makeSite('sticky3');
writePost($s, 'live-a', ['title' => '喜平ネックレスを売る前に確認したいこと', 'published_at' => date('c', NOW - 86400 * 10)]);
(new PostRepository($s, NOW))->rebuild();
writePost($s, 'reserved-ng', ['title' => '喜平ネックレスを売る前に確認したいこと（改訂版）', 'published_at' => date('c', NOW + 86400 * 2)]);
(new PostRepository($s, NOW))->rebuild();
ok(!isset(json_decode((string)file_get_contents($s->dir . '/state/live.json'), true)['posts']['reserved-ng']), 'エラーのある予約記事は live.json に載らない');
@unlink($s->cacheDir() . '/index.json');
$app = new App($s, NOW + 86400 * 3); // 公開日を過ぎてから、cache なしで作り直す
ok(get($app, '/posts/reserved-ng/')->status === 404, 'cache を消し、公開日を過ぎてから作り直しても、エラーで止めていた予約記事は 404');
ok(get($app, '/posts/live-a/')->status === 200, '同じ再生成で live-a は 200');
ok(!has(get($app, '/')->body, 'reserved-ng') && !has(get($app, '/sitemap.xml')->body, 'reserved-ng'), '一覧・sitemap にも出ない');

// live.json も cache も無い状態（初めての生成）：過去日付でもエラーがあれば表示しない
$s = makeSite('fresh');
writePost($s, 'ok-post', ['title' => '問題のない記事']);
writePost($s, 'ng-post', ['title' => '品質が足りない過去日付の記事', 'published_at' => date('c', NOW - 86400 * 4), 'quality' => ['total' => 8]]);
$app = new App($s, NOW);
ok(get($app, '/posts/ok-post/')->status === 200 && get($app, '/posts/ng-post/')->status === 404, 'live.json が無いとき、過去日付でもエラーのある記事は 404（fail closed）');
$liveJson = json_decode((string)file_get_contents($s->dir . '/state/live.json'), true);
ok(isset($liveJson['posts']['ok-post']) && !isset($liveJson['posts']['ng-post']), 'エラーのない過去日付の記事だけが live.json に追加される');

// 記事ファイルを消したときだけ live.json から削除。ファイルの移動は付け替え
mkdir($s->postsDir() . '/2025');
rename($s->postsDir() . '/2026/ok-post.md', $s->postsDir() . '/2025/ok-post.md');
touch($s->postsDir(), time() + 5);
(new PostRepository($s, NOW))->rebuild();
$liveJson = json_decode((string)file_get_contents($s->dir . '/state/live.json'), true);
ok(($liveJson['posts']['ok-post']['file'] ?? '') === 'content/posts/2025/ok-post.md', 'ファイルを別の年のフォルダへ移しても、記録は付け替えて残る');
unlink($s->postsDir() . '/2025/ok-post.md');
(new PostRepository($s, NOW))->rebuild();
$liveJson = json_decode((string)file_get_contents($s->dir . '/state/live.json'), true);
ok(!isset($liveJson['posts']['ok-post']), '記事ファイルを消すと live.json から削除される');

group('本番モード（サーバーでは判定し直さない・fail closed）');
$s = makeSite('prod');
writePost($s, 'prod-post', ['title' => '本番の記事']);
(new PostRepository($s, NOW, true))->rebuild(); // ローカルで生成したものをアップロードした想定
$prod = new App($s, NOW, false);
ok(get($prod, '/posts/prod-post/')->status === 200, '本番：アップロードした index.json で表示する');
$indexFile = $s->cacheDir() . '/index.json';
clearstatcache();
$before = filemtime($indexFile) . md5_file($indexFile);
writePost($s, 'added-on-server', ['title' => 'サーバーで直接追加した記事', 'published_at' => date('c', NOW - 86400 * 2)]);
touch($s->postsDir(), time() + 30);
$prod = new App($s, NOW, false);
ok(get($prod, '/posts/added-on-server/')->status === 404, '本番：content が更新されても index.json を作り直さない（新しい記事は出ない）');
clearstatcache();
ok(filemtime($indexFile) . md5_file($indexFile) === $before, '本番：index.json は書き換えない');
ok(!is_file($s->dir . '/state/live.json') || !has((string)file_get_contents($s->dir . '/state/live.json'), 'added-on-server'), '本番：live.json も書き換えない');

unlink($indexFile);
$prod = new App($s, NOW, false);
foreach (['/', '/posts/prod-post/', '/category/item/', '/tag/' . rawurlencode('ネックレス') . '/', '/search/?q=記事', '/sitemap.xml', '/feed.xml', '/category/'] as $u) {
    $r = get($prod, $u, $u === '/search/?q=記事' ? ['q' => '記事'] : []);
    ok($r->status === 503 && !has($r->body, 'prod-post') && !has($r->body, '本番の記事'), "本番・index.json なし：{$u} は 503 で記事を出さない");
}
$r = get($prod, '/');
ok(has($r->body, 'noindex') && ($r->headers['Retry-After'] ?? '') !== '', '503 ページは noindex・Retry-After 付き');
ok(!is_file($indexFile), '本番：index.json が無くても作り直さない');
ok(get($prod, '/robots.txt')->status === 200, 'robots.txt は返す');
file_put_contents($indexFile, '{"version":');
ok(get(new App($s, NOW, false), '/posts/prod-post/')->status === 503, '本番：壊れた index.json も 503');
file_put_contents($indexFile, json_encode(['version' => 1, 'posts' => []], JSON_THROW_ON_ERROR));
ok(get(new App($s, NOW, false), '/')->status === 503, '本番：形式の古い index.json も 503');
ok(get(new App($s, NOW, true), '/posts/prod-post/')->status === 200, '開発モードなら作り直して表示する');

$saved = getenv('MF_ENV');
putenv('MF_ENV=production');
ok(MF\Env::isDevelopment() === false, 'MF_ENV=production なら本番モード');
putenv('MF_ENV=development');
ok(MF\Env::isDevelopment() === true, 'MF_ENV=development なら開発モード');
putenv('MF_ENV');
ok(MF\Env::isDevelopment() === true, 'MF_ENV 未設定の CLI は開発モード');
if ($saved !== false) {
    putenv('MF_ENV=' . $saved);
}

group('validate はリクエストごとに実行しない');
$s = makeSite('noreval');
writePost($s, 'one', ['title' => '記事ひとつめ']);
$repo = new PostRepository($s, NOW);
$repo->rebuild();
$file = $repo->indexFile();
touch($file, time() + 60);
clearstatcache();
$builtAt = json_decode((string)file_get_contents($file), true)['built_at'];
$mtime = filemtime($file);
$app = new App($s, NOW + 999);
foreach (['/', '/posts/one/', '/category/item/', '/search/?q=記事', '/sitemap.xml'] as $u) {
    get($app, $u);
}
clearstatcache();
ok(filemtime($file) === $mtime && json_decode((string)file_get_contents($file), true)['built_at'] === $builtAt, 'content が変わらなければ index.json は作り直さない（validate を実行しない）');
writePost($s, 'two', ['title' => '記事ふたつめ', 'published_at' => date('c', NOW - 86400 * 8)]);
touch($s->postsDir() . '/2026/two.md', time() + 120);
touch($s->postsDir(), time() + 120);
ok(get(new App($s, NOW), '/posts/two/')->status === 200, 'content が更新されたら次のアクセスで作り直す');

// ================================================================ 10. 固定ページの slug
group('固定ページの slug が予約済みのパスと衝突したらエラー');
$s = makeSite('pages');
foreach (['search', 'rss', 'posts', 'sitemap', 'feed', 'Bad_Name', 'about'] as $pg) {
    file_put_contents($s->pagesDir() . "/{$pg}.md", "---\ntitle: {$pg}\n---\n本文\n");
}
$repo = new PostRepository($s, NOW);
$repo->rebuild();
$pe = [];
foreach ($repo->pageErrors() as $row) {
    $pe[$row['slug']] = implode(' ', $row['errors']);
}
foreach (['search', 'rss', 'posts', 'sitemap', 'feed'] as $pg) {
    ok(has($pe[$pg] ?? '', '予約済みのパスと衝突'), "固定ページ {$pg}.md → エラー");
}
ok(has($pe['Bad_Name'] ?? '', '英小文字・数字・ハイフン'), '不正な slug の固定ページ → エラー');
ok(!isset($pe['about']), 'about.md はエラーなし');
$app = new App($s, NOW);
ok(get($app, '/rss/')->status === 404, '衝突した固定ページ（/rss/）は表示しない');
ok(!has(get($app, '/about/')->body, 'href="/rss/"'), 'フッターにも出さない');
$cliOut = [];
exec(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg(MF_ROOT . '/tools/validate.php') . ' kikinzoku --json 2>&1', $cliOut);
ok(has(implode('', $cliOut), '"pages": []'), 'kikinzoku の固定ページは衝突なし');

// ================================================================ 11. Markdown の表
group('Markdown の表');
$md = MF\Markdown::render("前の段落。\n\n| 刻印 | 純度 | 金額 |\n|:---|:---:|---:|\n| K18 / 750 | 75% | **1,000**円 |\n| <b>x</b> | [a](javascript:alert(1)) | `c` |\n\n後の段落。\n")['html'];
ok(has($md, '<table>') && substr_count($md, '<tr>') === 3, '表（見出し1行＋データ2行）になる');
ok(has($md, '<th style="text-align: left;">刻印</th>') && has($md, '<th style="text-align: center;">純度</th>') && has($md, '<td style="text-align: right;"><strong>1,000</strong>円</td>'), '列の揃えとセル内の強調');
ok(has($md, '&lt;b&gt;x&lt;/b&gt;') && !has($md, 'javascript:'), 'セル内の HTML・危険なリンクも無害化');
$k = $kin;
$app = new App($k, time());
$kokuin =get($app, '/posts/sample-kokuin-mikata/')->body;
ok(has($kokuin, '<th>刻印</th>') && has($kokuin, '<td>K18 / 750</td>') && has($kokuin, '<td>58.5%</td>'), 'sample-kokuin-mikata の表が表示される');
$tesuryo = get($app, '/posts/sample-tesuryo-kakunin/')->body;
preg_match('#<table>.*?</table>#su', $tesuryo, $tm);
ok(isset($tm[0]) && has($tm[0], '<th>手数料</th>') && substr_count($tm[0], '<tr>') === 4, 'sample-tesuryo-kakunin の表（見出し＋3行）が表示される');
ok(!has($kokuin, '|---|') && !has($tesuryo, '|---|'), '表の区切り行が文字のまま残っていない');

// ================================================================ 11b. 本文の囲み・アイコン・summary
group('本文の囲み・アイコン・summary');
$co = MF\Markdown::render("前。\n\n> [!WARN] GPは**地金**ではない\n> 本文1。\n>\n> - A\n> - B\n\n> [!POINT]\n> 結論。\n\n> [!FOO] x\n\n> 普通の引用\n> 2行目\n\n> [!NOTE] <script>alert(1)</script>\n> [a](javascript:alert(1))\n")['html'];
ok(has($co, '<div class="callout callout-warn">') && has($co, '<span>GPは<strong>地金</strong>ではない</span>') && has($co, '<div class="callout-body">'), '[!WARN] 見出し付きの囲みになり、見出しの中の Markdown も効く');
ok(has($co, '<li>A</li>') && has($co, '<p>本文1。</p>'), '囲みの中の段落・リストも Markdown になる');
ok(has($co, '<div class="callout callout-point">') && has($co, '<span>ポイント</span>') && has($co, '<p>結論。</p>'), '見出しを省略すると種類の名前になり、空行をはさんだ次の引用と混ざらない');
ok(has($co, "<blockquote>\n<p>[!FOO] x</p>") && has($co, "<blockquote>\n<p>普通の引用\n2行目</p>"), '知らない種類とふつうの引用は blockquote のまま');
ok(has($co, '&lt;script&gt;') && !has($co, '<script') && !has($co, 'javascript:'), '囲みの見出し・本文の HTML と危険なリンクも無害化');
ok(substr_count($co, '<svg class="icon"') === 3 && has($co, 'aria-hidden="true"'), '囲みにはアイコン（装飾、aria-hidden）が付く');
$task = MF\Markdown::render("> [!CHECK] 確認\n> - [ ] 刻印\n> - [x] 重さ\n\n- [ ] 外\n- ふつう\n")['html'];
ok(substr_count($task, '<li class="task">') === 3 && !has($task, '[ ]') && !has($task, '[x]') && has($task, '<li>ふつう</li>'), 'チェックリスト（- [ ]）は四角の印付きの項目になる');
ok(MF\Markdown::unknownCallouts("> [!FOO] x\n> [!point] y\n") === ['FOO'], '知らない種類の囲みを validate 用に検出（大文字小文字は区別しない）');
ok(MF\Markdown::plain("> [!POINT] 見出し\n> 本文") === "見出し\n本文", '文字数・抜粋では [!POINT] を数えない');
ok(MF\Icons::svg('nope') === '' && has(MF\Icons::svg('chart'), '<polyline'), '知らないアイコン名は空、知っている名前は SVG');
ok($k->categoryIcon('souba') === 'chart' && $k->categoryIcon('nope') === '', 'site.yml の categories[].icon を返す（未定義なら空）');
$kinHome = get($app, '/')->body;
ok(has($kinHome, '<svg class="icon"') && has($kinHome, 'class="cat-label"'), 'カテゴリナビとカードにアイコンが出る');

// ================================================================ 12. check-links のリンク収集（通信はしない）
group('check-links のリンク収集');
$lc = new MF\LinkCollector($k);
$ext = $lc->extract('<a href="https://example.com/a?x=1&amp;y=2">a</a> <a href="https://kin-urumae.com/about/">self</a> <a href="/posts/x/">rel</a> <a href="mailto:a@b">m</a>');
ok($ext === ['https://example.com/a?x=1&y=2'], '外部の http(s) リンクだけを取り出し、&amp; を戻す');
$links = $lc->collect();
ok(isset($links['https://gold.tanaka.co.jp/commodity/souba/']) && in_array('content/tools/kaitori-simulator.php', $links['https://gold.tanaka.co.jp/commodity/souba/'], true), 'ツールページのリンクを集める');
ok(isset($links['https://www.no-trouble.caa.go.jp/']), '予約中の記事の sources も集める');
ok(!array_filter(array_keys($links), static fn($u) => has($u, '{{')), 'プレースホルダーが壊れたリンクがない');
ok(has(get($app, '/about/')->body, '<td><a href="https://kin-urumae.com/">https://kin-urumae.com/</a></td>'), '運営者情報の URL 欄が正しいリンクになる');

// ================================================================ 13. 日本語の見出しと index.json
group('日本語の見出しを壊さず、index.json を正しく書き出す');
$s = makeSite('utf8');
writePost($s, 'jp-heading', ['title' => '日本語見出しの記事'], "## 訪問購入とは\n\n本文。\n\n## 困ったときの相談先\n\n本文。\n\n## 引き渡し\u{3000}拒絶権\n\n本文。\n");
$repo = new PostRepository($s, NOW, true);
$repo->rebuild();
$raw = (string)file_get_contents($repo->indexFile());
$json = json_decode($raw, true);
ok(is_array($json) && json_last_error() === JSON_ERROR_NONE, 'index.json は正しい JSON（空ファイルにならない）');
ok(($json['posts'][0]['h2'] ?? []) === ['訪問購入とは', '困ったときの相談先', "引き渡し\u{3000}拒絶権"], '「入」（E5 85 A5）などを含む見出しが途中で切れない');
ok(get(new App($s, NOW, false), '/posts/jp-heading/')->status === 200, '本番モードでその index.json を読める');
$k = $kin;
(new PostRepository($k, time(), true))->rebuild();
$kp = new App($k, time(), false);
ok(get($kp, '/posts/sample-kokuin-mikata/')->status === 200 && get($kp, '/posts/sample-ihin-kikinzoku/')->status === 404, 'kikinzoku（複製）の index.json を本番モードで読める');

// ================================================================ 14. validate --deploy
group('validate --deploy（アップロードしてよいかの判定）');
$s = makeSite('deploy');
writePost($s, 'live-post', ['title' => '公開中の記事', 'published_at' => date('c', NOW - 86400 * 10)]);
writePost($s, 'reserved-ok', ['title' => '予約中で問題のない記事', 'published_at' => date('c', NOW + 86400 * 3)]);
writePost($s, 'reserved-ng', ['title' => '予約中で出典のない記事', 'type' => 'research', 'published_at' => date('c', NOW + 86400 * 4)]);
writePost($s, 'draft-ng', ['title' => '品質の足りない下書き', 'status' => 'draft', 'published_at' => null, 'quality' => ['total' => 5]]);
$snapshot = $GLOBALS['tmpRoot'] . '/deploy-last.index.json';
$r = MF\DeployCheck::run($s, $snapshot, NOW);
$pendingTargets = array_map(static fn($x) => basename($x['target']), $r['pending']);
ok($r['ok'] && !$r['compared'], '控えがない初回は比較せず、draft・予約中のエラーだけなら通る');
ok(in_array('reserved-ng.md', $pendingTargets, true) && in_array('draft-ng.md', $pendingTargets, true), 'draft・予約中のエラーは一覧に出す');
copy($s->cacheDir() . '/index.json', $snapshot); // アップロード成功 → 控えを保存（mark-deployed 相当）

writePost($s, 'draft-ng2', ['title' => '別の不合格の下書き', 'status' => 'draft', 'published_at' => null, 'quality' => ['total' => 3]]);
$r = MF\DeployCheck::run($s, $snapshot, NOW);
ok($r['ok'] && $r['compared'], '控えと比べても、draft・予約中のエラーだけなら --deploy は通る');

// 前回は表示できた予約記事を、編集ミスでエラーにした
writePost($s, 'reserved-ok', ['title' => '予約中で問題のない記事', 'published_at' => date('c', NOW + 86400 * 3), 'quality' => ['total' => 9]]);
$r = MF\DeployCheck::run($s, $snapshot, NOW);
$newly = array_values(array_filter($r['blockers'], static fn($b) => $b['type'] === 'newly_blocked'));
ok(!$r['ok'] && count($newly) === 1 && basename($newly[0]['target']) === 'reserved-ok.md', '前回は表示できた記事が編集でエラーになると --deploy が止まる');
ok(has(implode('', $newly[0]['reasons']), 'quality.total'), '止める理由（エラーの内容）を出す');
// サーバー上で公開日を過ぎて表示が始まっていても（live.json に未記録でも）同じ
ok(!MF\DeployCheck::run($s, $snapshot, NOW + 86400 * 5)['ok'], 'サーバーで表示が始まった後（live.json 未記録）でも止まる');
writePost($s, 'reserved-ok', ['title' => '予約中で問題のない記事', 'published_at' => date('c', NOW + 86400 * 3)]);
ok(MF\DeployCheck::run($s, $snapshot, NOW)['ok'], '直せば通る');

// 公開中の記事のエラー
writePost($s, 'live-post', ['title' => '公開中の記事', 'published_at' => date('c', NOW - 86400 * 10), 'category' => 'nope']);
$r = MF\DeployCheck::run($s, $snapshot, NOW);
ok(!$r['ok'] && $r['blockers'][0]['type'] === 'live_error' && has(implode('', $r['blockers'][0]['reasons']), PostRepository::LIVE_PREFIX), '公開中の記事のエラーで --deploy が止まる');
writePost($s, 'live-post', ['title' => '公開中の記事', 'published_at' => date('c', NOW - 86400 * 10)]);

// 削除・draft への変更は意図した変更として止めない（一覧には出す）
unlink($s->postsDir() . '/2026/live-post.md');
touch($s->postsDir(), time() + 10);
$r = MF\DeployCheck::run($s, $snapshot, NOW);
ok($r['ok'] && count($r['notices']) === 1 && has($r['notices'][0]['reasons'][0], '削除'), '記事の削除は止めずに一覧に出す');

// 固定ページの slug の衝突
file_put_contents($s->pagesDir() . '/search.md', "---\ntitle: x\n---\nx\n");
$r = MF\DeployCheck::run($s, $snapshot, NOW);
ok(!$r['ok'] && $r['blockers'][0]['type'] === 'page', '固定ページの slug の衝突で止まる');
unlink($s->pagesDir() . '/search.md');

// 控えが壊れている
file_put_contents($snapshot . '.bad', '{');
ok(!MF\DeployCheck::run($s, $snapshot . '.bad', NOW)['ok'], '控えが読めないときは止まる');

// index.json を生成できない
$s2 = makeSite('deploy-noindex');
writePost($s2, 'a-post', ['title' => '記事']);
rrmdir($s2->cacheDir());
file_put_contents($s2->cacheDir(), 'これはディレクトリではない');
set_error_handler(static fn() => true); // この確認で意図的に起こす書き込み失敗の警告は数えない
$r = MF\DeployCheck::run($s2, null, NOW);
restore_error_handler();
ok(!$r['ok'] && $r['blockers'][0]['type'] === 'index', 'index.json を生成できないときは止まる');

// CLI（kikinzoku の複製。前回の控えは --last-deployed で渡し、本物の deploy/last-deployed には触れない）
$cli = static function (string $args) use ($kin) {
    $out = [];
    exec(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg(MF_ROOT . '/tools/validate.php') . ' ' . $kin->slug . ' --deploy ' . $args . ' 2>&1', $out, $code);
    return [$code, implode("\n", $out)];
};
[$code, $out] = $cli('--last-deployed=' . escapeshellarg($GLOBALS['tmpRoot'] . '/none.json'));
ok(has($out, '公開を止めている記事') && has($out, '（予約中）'), 'kikinzoku：予約中の不合格記事は「公開を止めている記事」に一覧で出す');
ok($code === 1 && has($out, '[サンプル記事] content/posts/2026/sample-kokuin-mikata.md') && !has($out, '[サンプル記事] content/posts/2026/sample-kireta-necklace.md'),
    'kikinzoku：published のサンプル記事があるので止まる（draft のサンプルは止めない）');
$fake = json_decode((string)file_get_contents($k->cacheDir() . '/index.json'), true);
foreach ($fake['posts'] as &$fp) {
    if ($fp['slug'] === 'sample-ihin-kikinzoku') {
        $fp['errors'] = []; // 前回のデプロイ時は表示できた、という控え
    }
}
unset($fp);
file_put_contents($GLOBALS['tmpRoot'] . '/kikinzoku-last.json', json_encode($fake, JSON_THROW_ON_ERROR));
[$code, $out] = $cli('--last-deployed=' . escapeshellarg($GLOBALS['tmpRoot'] . '/kikinzoku-last.json'));
ok($code === 1 && has($out, '今回のデプロイで表示されなくなる記事') && has($out, 'sample-ihin-kikinzoku'), 'kikinzoku：前回は表示できた記事がブロックされると終了コード 1 で一覧を出す');

// ================================================================ 15. 日本語（UTF-8）の扱い
group('日本語の文字数は文字単位で数える');
$jp = static fn(int $n): string => str_repeat('金', $n); // 1文字 = 3バイト
ok(MF\Markdown::charCount("## 見出し\n\n" . $jp(1000)) === 1003, '本文の文字数は文字単位（「金」×1000＋見出し3文字＝1003字。バイト数なら3009）');
ok(MF\Markdown::charCount("絵文字🙂と　全角スペース") === 11, '4バイト文字（絵文字）も1文字、全角スペースも1文字');
$s = makeSite('jpcount');
writePost($s, 'just-1000', ['title' => 'ちょうど千字の記事'], "## 一の章\n\n" . $jp(990) . "\n\n## 二の章\n\nあ\n\n## 三の章\n\n"); // 見出し9字＋本文991字
writePost($s, 'under-1000', ['title' => '九百九十九字の記事', 'published_at' => date('c', NOW - 86400 * 4)], "## 一の章\n\n" . $jp(989) . "\n\n## 二の章\n\nあ\n\n## 三の章\n\n");
$idx = bySlug((new PostRepository($s, NOW))->rebuild());
ok($idx['just-1000']['char_count'] === 1000 && !has(implode('', $idx['just-1000']['warnings']), '本文が短すぎ'), 'validate：日本語1,000字ちょうどは下限を満たす');
ok($idx['under-1000']['char_count'] === 999 && has(implode('', $idx['under-1000']['warnings']), '999字 < 1,000字'), 'validate：日本語999字は「短すぎる」の警告（バイト数なら約3,000で警告が出ない）');
$s = makeSite('jpads', ['ads' => ['mode' => 'minimal', 'adsense_client' => 'ca-pub-1234567890']]);
writePost($s, 'jp-1500', ['title' => '千五百字の記事'], "## 前半の話\n\n" . $jp(750) . "\n\n## 後半の話\n\n" . $jp(744) . "\n\n## 結び\n\n");
writePost($s, 'jp-4001', ['title' => '四千一字の記事', 'published_at' => date('c', NOW - 86400 * 4)], "## 前半の話題\n\n" . $jp(2000) . "\n\n## 後半の話題\n\n" . $jp(1995) . "\n\n## 結びの言葉\n\n");
$app = new App($s, NOW);
$h1500 = get($app, '/posts/jp-1500/')->body;
$h4001 = get($app, '/posts/jp-4001/')->body;
ok(substr_count($h1500, '<aside class="ad-slot') === 1, 'ads minimal：日本語1,500字（約4,500バイト）は記事中の枠を出さない');
ok(substr_count($h4001, '<aside class="ad-slot') === 2 && has($h4001, 'ad-middle'), 'ads minimal：日本語4,001字は記事中の枠を出す');

group('日本語の description を切り出しても文字化けしない');
$long = str_repeat('金の買取で損をしないための確認ポイント。', 12) . '🙂終わり';
$cut = MF\Text::truncate($long, 160);
ok(mb_check_encoding($cut, 'UTF-8') && mb_strlen($cut) === 160 && str_ends_with($cut, '…'), 'Text::truncate：160文字（末尾…）で、正しい UTF-8');
ok(MF\Text::truncate('短い説明', 160) === '短い説明', '短ければそのまま');
$emojiCut = MF\Text::truncate(str_repeat('あ', 158) . '🙂🙂🙂', 160);
ok(mb_check_encoding($emojiCut, 'UTF-8') && str_contains($emojiCut, '🙂') && mb_strlen($emojiCut) === 160, '4バイト文字の境目でも壊れない');
$s = makeSite('jpdesc');
writePost($s, 'long-desc', ['title' => '説明の長い記事', 'description' => $long]);
$html = get(new App($s, NOW), '/posts/long-desc/')->body;
preg_match('/<meta name="description" content="([^"]*)">/u', $html, $dm);
preg_match('/<meta property="og:description" content="([^"]*)">/u', $html, $om);
$desc = html_entity_decode($dm[1] ?? '', ENT_QUOTES, 'UTF-8');
ok(mb_check_encoding($html, 'UTF-8'), 'ページ全体が正しい UTF-8');
ok(mb_strlen($desc) === 160 && str_ends_with($desc, '…') && ($om[1] ?? '') === ($dm[1] ?? 'x'), 'meta description・og:description は文字単位で160文字');

group('日本語タイトルの類似度は文字単位の n-gram で計算する');
ok(array_keys(MF\Similarity::bigrams('金の買取')) === ['金の', 'の買', '買取'], '「金の買取」の bigram は 金の・の買・買取（文字単位）');
ok(array_keys(MF\Similarity::bigrams('ｷﾝ　の 売却！')) === ['キン', 'ンの', 'の売', '売却'], '半角カナは全角に、空白・記号は除いてから n-gram を作る');
ok(abs(MF\Similarity::score('切れたネックレス', '切れたネックレスの買取') - 0.7) < 1e-9, '「切れたネックレス」と「切れたネックレスの買取」の類似度は 7/10 = 0.7');
ok(abs(MF\Similarity::coverage('切れた18金ネックレスの買取', '切れた金のネックレスは売れる？') - 6 / 13) < 1e-9, 'similar の coverage も文字単位（6/13）');
ok(MF\Similarity::score('金', '金') === 1.0 && MF\Similarity::score('金', '銀') === 0.0, '1文字のタイトルも文字単位で比べる');

group('そのほかの日本語の扱い');
ok(MF\Text::trim("　\u{00A0} 金の売却 　") === '金の売却', 'Text::trim は全角スペースも取り除く');
ok(MF\Text::oneLine("金・プラチナ・銀を売る人に向けて、\n  中立な立場から伝える。\nUse the\nchecklist.") === '金・プラチナ・銀を売る人に向けて、中立な立場から伝える。 Use the checklist.', 'Text::oneLine：日本語どうしの改行は空白なしでつなぎ、英字が絡む改行は半角スペース1つ');
ok(!has(get(new App(Site::load('kikinzoku'), strtotime('2026-12-07 12:00:00')), '/')->body, '提供する。 特定の'), 'kikinzoku のトップの紹介文に、改行由来の余計な空白がない');
$s = makeSite('jpmisc');
$longTag = str_repeat('金', 40);
writePost($s, 'tagged', ['title' => 'タグの記事', 'tags' => ['　全角スペース付き　', $longTag]]);
$app = new App($s, NOW);
$idx = bySlug($app->repo()->all());
ok($idx['tagged']['tags'] === ['全角スペース付き', $longTag], 'front matter のタグの全角スペースを取り除く');
ok(get($app, '/tag/' . rawurlencode($longTag) . '/')->status === 200, '40文字（120バイト）の日本語タグのページも開ける（ルートは文字数で判定）');
ok(has(get($app, '/search/', ['q' => '　タグ　記事　'])->body, '/posts/tagged/'), '全角スペース区切りの検索語も AND 検索になる');
file_put_contents($s->postsDir() . '/2026/sjis.md', "---\ntitle: " . "\x8B\xE0\x82\xCC\x94\x83\x8E\xE6" . "\nslug: sjis\n---\n本文\n"); // Shift_JIS の「金の買取」
touch($s->postsDir(), time() + 30);
$idx = bySlug((new PostRepository($s, NOW))->rebuild());
ok(has(implode('', $idx['sjis']['errors'] ?? []), 'UTF-8 ではありません'), 'UTF-8 でない記事ファイルは、壊れずに「UTF-8 ではありません」のエラーになる');
ok(get(new App($s, NOW), '/')->status === 200, 'そのファイルがあってもサイトは表示できる');

// ================================================================ 16. スキル用の補助ツール
group('quality の採点（各0〜5の整数、total は4項目の合計）');
$s = makeSite('quality');
writePost($s, 'q-ok', ['quality' => ['intent' => 5, 'originality' => 4, 'accuracy' => 4, 'readability' => 4, 'total' => 17]]);
writePost($s, 'q-sum', ['quality' => ['intent' => 5, 'originality' => 4, 'accuracy' => 4, 'readability' => 4, 'total' => 19]]);
writePost($s, 'q-range', ['quality' => ['intent' => 6, 'originality' => 4, 'accuracy' => 4, 'readability' => 4, 'total' => 18]]);
$idx = bySlug((new PostRepository($s, NOW))->rebuild());
ok($idx['q-ok']['errors'] === [], '合計が合っていればエラーなし');
ok(has(implode('', $idx['q-sum']['errors']), '4項目の合計（17）と一致しません'), 'total が4項目の合計と違えばエラー');
ok(has(implode('', $idx['q-range']['errors']), 'quality.intent は 0〜5 の整数'), '5点を超える採点はエラー');

group('ideas.yml の読み書きと tools/ideas.php');
$ideaSlug = 'zz-test-ideas-' . getmypid();
$ideaDir = MF_ROOT . '/sites/' . $ideaSlug;
register_shutdown_function(static fn() => rrmdir($ideaDir));
$tmpSite = makeSite('ideas-src');
rename($tmpSite->dir, $ideaDir);
file_put_contents($ideaDir . '/keywords.yml', "angles: [悩み・疑問, 手順, 比較]\nkeywords:\n  item:\n    - { kw: 喜平ネックレス 売る, priority: high }\n    - { kw: 片方 ピアス 売る, priority: mid }\n  zeikin:\n    - { kw: 金 売却 税金, priority: mid }\n");
file_put_contents($ideaDir . '/ideas.yml', "# テスト用のコメント\nideas: []\n");
$s = new Site($ideaDir);
writePost($s, 'kihei-uru', ['title' => '喜平ネックレスを売る前に確認したい3つのこと', 'keyword' => '喜平ネックレス 売る', 'angle' => '手順']);
$ideasCli = static function (string $args) use ($ideaSlug): array {
    exec(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg(MF_ROOT . '/tools/ideas.php') . ' ' . $ideaSlug . ' ' . $args . ' 2>&1', $out, $code);
    return [$code, implode("\n", $out)];
};
[$code, $out] = $ideasCli('add --title="片方だけのピアスは売れる？買取の可否と出し方" --keyword="片方 ピアス 売る" --angle=悩み・疑問 --layer=潜在 --category=item --length=standard');
ok($code === 0 && has($out, '#1'), 'add でネタを追加できる（#1）');
[$code, $out] = $ideasCli('add --title="喜平ネックレスを売る前に確認したい3つのこと" --keyword="喜平ネックレス 売る" --angle=手順 --layer=顕在 --category=item --length=standard');
ok($code === 2, '既存記事と同じタイトルは追加しない（終了コード 2）');
[$code, $out] = $ideasCli('add --title="喜平ネックレスを売る前に確認したいこと" --keyword="喜平ネックレス 売る" --angle=比較 --layer=顕在 --category=item --length=standard');
ok($code === 2 || $code === 3, '既存記事に近いタイトルは追加せず止まる（終了コード 2 か 3）');
[$code, $out] = $ideasCli('add --title="金を売ったら税金はかかる？" --keyword="金 売却 税金" --angle=比較 --layer=顕在 --category=zeikin --type=column --length=standard');
ok($code === 0 && has($out, 'research'), 'research 扱いのカテゴリは type が research になる');
[$code, $out] = $ideasCli('add --title="プラチナの相場の見方" --keyword="プラチナ 相場" --angle=比較 --layer=顕在 --category=item --length=standard');
ok($code === 1 && has($out, 'keywords.yml にありません'), 'keywords.yml にないキーワードは追加しない（keywords.yml は変えない）');
$ideasList = (new MF\Ideas($s))->load();
ok(count($ideasList) === 2 && $ideasList[1]['type'] === 'research' && $ideasList[1]['status'] === 'idea', 'ideas.yml に2件、status=idea で保存される');
ok(str_starts_with((string)file_get_contents($ideaDir . '/ideas.yml'), "# テスト用のコメント\n"), 'ideas.yml の先頭のコメントを残す');
[$code, $out] = $ideasCli('add --title="金の指輪のサイズ直し跡は査定に影響する？" --keyword="片方 ピアス 売る" --angle=手順 --layer=潜在 --category=item');
ok($code === 1 && has($out, '--length'), 'length を指定しないネタは追加しない');
[$code, $out] = $ideasCli('add --title="小さなプラチナのチャームの扱い方" --keyword="片方 ピアス 売る" --angle=手順 --layer=潜在 --category=item --length=short');
ok($code === 0 && has($out, '2 / 4'), 'short を足しても半数以上を保てるなら追加し、配分を表示する（standard・long 2 / 4）');
[$code, $out] = $ideasCli('add --title="ばらばらのチェーン部品を手放すときの考え方" --keyword="片方 ピアス 売る" --angle=比較 --layer=潜在 --category=item --length=short');
ok($code === 4, 'short を足すと standard・long が半数を下回るなら追加しない（終了コード 4）');
[$code, $out] = $ideasCli('set 3 --length=long');
ok($code === 0 && ((new MF\Ideas($s))->load()[2]['length'] ?? '') === 'long', 'set で length を変えられる');
[$code, $out] = $ideasCli('set 2 --order=1');
[$code2, $out2] = $ideasCli('list --status=idea');
ok($code === 0 && ((new MF\Ideas($s))->load()[1]['order'] ?? null) === 1 && preg_match('/^\[順1\] #2 /u', $out2) === 1, 'set --order で順番を付け、list はその順で先頭に出す');
[$code, $out] = $ideasCli('set 2 --order=0');
ok($code === 1, 'order は 1 以上の整数');
[$code, $out] = $ideasCli('set 2 --order=none');
ok($code === 0 && !isset((new MF\Ideas($s))->load()[1]['order']), 'set --order=none で順番を外す');
[$code, $out] = $ideasCli('start 1 --slug=kihei-uru');
ok($code === 1 && has($out, '既に使われています'), '既存記事の slug では着手できない');
[$code, $out] = $ideasCli('start 1 --slug=kataho-piasu');
ok($code === 0 && is_file($s->postsDir() . '/' . date('Y') . '/kataho-piasu.md'), 'start で status=writing になり、draft の雛形ができる');
$draft = (new PostRepository($s, NOW))->rebuild();
$draft = bySlug($draft)['kataho-piasu'] ?? null;
ok($draft !== null && $draft['status'] === 'draft' && $draft['keyword'] === '片方 ピアス 売る', '雛形は status=draft で keyword を引き継ぐ');
$skel = (string)file_get_contents($s->postsDir() . '/' . date('Y') . '/kataho-piasu.md');
ok(has($skel, "tags: []\n") && has($skel, "sources: []\n") && has($skel, "published_at:\n"), '雛形の空の項目は tags: [] / published_at: の形で書く');
ok(has($skel, "length: standard\n"), '雛形にネタの length を書く');
ok(((new MF\Ideas($s))->load()[0]['status'] ?? '') === 'writing', 'ideas.yml の status が writing になる');
[$code, $out] = $ideasCli('finish 2 --result=failed');
ok($code === 1, 'failed にするときは理由が必要');
[$code, $out] = $ideasCli('finish 2 --result=failed --reason="出典が見つからない"');
[$code2, $out2] = $ideasCli('finish 1 --result=done');
$ideasList = (new MF\Ideas($s))->load();
ok($code === 0 && $code2 === 0 && $ideasList[0]['status'] === 'done' && $ideasList[1]['reason'] === '出典が見つからない', 'finish で done / failed（理由つき）にできる');
$cov = [];
foreach ((new MF\Ideas($s))->coverage() as $r) {
    $cov[$r['kw']] = $r;
}
ok($cov['喜平ネックレス 売る']['posts'] === 1 && ($cov['片方 ピアス 売る']['ideas']['done'] ?? 0) === 1, 'coverage でキーワードごとの記事数・ネタ数を数える');
exec(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg(MF_ROOT . '/tools/list-posts.php') . ' ' . $ideaSlug . ' 2>&1', $lp);
ok(has(implode("\n", $lp), 'kihei-uru') && has(implode("\n", $lp), 'kataho-piasu'), 'list-posts で既存記事を1行ずつ出す');

group('サイト全体の字数の配分（警告のみ）');
$s = makeSite('lenratio');
$longBody = static fn(string $k): string => "## {$k}の一\n\n" . str_repeat('金', 2100) . "\n\n## {$k}の二\n\n本文\n\n## {$k}の三\n\n本文\n";
writePost($s, 'long-one', ['title' => '長い記事の例', 'published_at' => date('c', NOW - 86400 * 5)], $longBody('甲'));
writePost($s, 'short-one', ['title' => '短い記事の例その一', 'published_at' => date('c', NOW - 86400 * 4)]);
$siteW = static fn(Site $site): array => MF\Validator::siteWarnings($site, (new PostRepository($site, NOW))->rebuild());
ok($siteW($s) === [], '2,000字以上が半数（1 / 2）なら警告しない');
writePost($s, 'short-future', ['title' => '予約中の短い記事', 'published_at' => date('c', NOW + 86400 * 2)]);
writePost($s, 'short-draft', ['title' => '下書きの短い記事', 'status' => 'draft', 'published_at' => null]);
$w = $siteW($s);
ok(count($w) === 1 && has($w[0], '3 本のうち、2,000字以上の記事が 1 本'), '予約中を含めて半数未満なら警告する（draft は数えない）');
$idx = bySlug((new PostRepository($s, NOW))->rebuild());
ok(PostRepository::isPublic($idx['short-one'], NOW) && $idx['short-one']['errors'] === [], 'サイト全体の警告があっても記事は公開のまま（警告のみ）');
$s = makeSite('lenratio2', ['validate' => ['standard_ratio' => 0.3, 'min_chars' => 5]]);
writePost($s, 'long-two', ['title' => '長い記事の例その二', 'published_at' => date('c', NOW - 86400 * 5)], $longBody('乙'));
writePost($s, 'short-two', ['title' => '短い記事の例その二', 'published_at' => date('c', NOW - 86400 * 4)]);
writePost($s, 'short-three', ['title' => '短い記事の例その三', 'published_at' => date('c', NOW - 86400 * 3)]);
$idx = bySlug((new PostRepository($s, NOW))->rebuild());
ok($siteW($s) === [], 'site.yml の validate.standard_ratio で割合を変えられる（0.3 なら 1 / 3 で警告しない）');
ok(!has(implode('', $idx['short-two']['warnings']), '短すぎ'), 'site.yml の validate.min_chars で「短すぎる」の字数を変えられる');
$s = makeSite('lenratio3', ['validate' => ['standard_chars' => 100]]);
writePost($s, 'mid-one', ['title' => '中くらいの記事', 'published_at' => date('c', NOW - 86400 * 5)], "## 見出しA\n\n" . str_repeat('銀', 150) . "\n\n## 見出しB\n\n本文\n\n## 見出しC\n\n本文\n");
writePost($s, 'short-four', ['title' => '短い記事の例その四', 'published_at' => date('c', NOW - 86400 * 4)]);
ok($siteW($s) === [], 'site.yml の validate.standard_chars で「長い記事」の字数を変えられる');
$s = makeSite('lenratio4');
writePost($s, 'short-five', ['title' => '短い記事の例その五', 'published_at' => date('c', NOW - 86400 * 4)]);
writePost($s, 'short-six', ['title' => '短い記事の例その六', 'published_at' => date('c', NOW - 86400 * 3)]);
ok($siteW($s) !== [] && MF\DeployCheck::run($s, null, NOW)['ok'] === true, 'サイト全体の字数の警告があっても validate --deploy は通る');

group('サンプル記事を本番に出さない（validate --deploy と remove-samples）');
$s = makeSite('samples');
writePost($s, 'sample-live', ['title' => '公開中のサンプル']);
writePost($s, 'sample-future', ['title' => '予約中のサンプル', 'published_at' => date('c', NOW + 86400 * 3)]);
writePost($s, 'sample-draft', ['title' => '下書きのサンプル', 'status' => 'draft', 'published_at' => null]);
writePost($s, 'real-post', ['title' => '本番に出す記事']);
$r = MF\DeployCheck::run($s, null, NOW);
$sampleTargets = array_map(static fn($b) => basename($b['target']), array_values(array_filter($r['blockers'], static fn($b) => $b['type'] === 'sample')));
sort($sampleTargets);
ok($r['ok'] === false && $sampleTargets === ['sample-future.md', 'sample-live.md'], 'status=published のサンプル記事は、公開中・予約中ともにアップロードを止める');
ok(!in_array('sample-draft.md', $sampleTargets, true) && !in_array('real-post.md', $sampleTargets, true), 'draft のサンプルと、サンプル以外の記事では止めない');

$smSlug = 'zz-test-samples-' . getmypid();
$smDir = MF_ROOT . '/sites/' . $smSlug;
register_shutdown_function(static fn() => rrmdir($smDir));
rename(makeSite('samples-src')->dir, $smDir);
$s = new Site($smDir);
writePost($s, 'sample-live', ['title' => '公開中のサンプル記事', 'published_at' => date('c', NOW - 86400 * 6)]);
writePost($s, 'sample-draft', ['title' => '下書きのサンプル記事', 'status' => 'draft', 'published_at' => null]);
writePost($s, 'real-post', ['title' => 'サンプルにリンクする記事', 'published_at' => date('c', NOW - 86400 * 5)], "導入文。[参考](/posts/sample-live/)\n\n" . defaultBody('real-post'));
writePost($s, 'real-post-2', ['title' => 'リンクしない記事']);
(new PostRepository($s, NOW, true))->rebuild();
ok(isset((new MF\LiveState($s))->all()['sample-live']), '（準備）公開中のサンプルは live.json に記録されている');
$rmCli = static function (string $args) use ($smSlug): array {
    exec(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg(MF_ROOT . '/tools/remove-samples.php') . ' ' . $smSlug . ' ' . $args . ' 2>&1', $out, $code);
    return [$code, implode("\n", $out)];
};
[$code, $out] = $rmCli('--dry-run');
ok($code === 0 && has($out, 'sample-live.md') && has($out, 'sample-draft.md') && is_file($s->postsDir() . '/2026/sample-live.md'), '--dry-run は削除する記事を出すだけで、ファイルは消さない');
ok(has($out, 'content/posts/2026/real-post.md → sample-live') && !has($out, 'real-post-2'), 'サンプルへのリンクが残る記事を一覧にする');
[$code, $out] = $rmCli('');
ok(!is_file($s->postsDir() . '/2026/sample-live.md') && !is_file($s->postsDir() . '/2026/sample-draft.md') && is_file($s->postsDir() . '/2026/real-post.md'), 'サンプル記事だけを削除する');
ok(!isset((new MF\LiveState($s))->all()['sample-live']) && isset((new MF\LiveState($s))->all()['real-post']), 'live.json からサンプル記事が消え、ほかの記事は残る');
$idx = bySlug((new PostRepository($s, NOW, false))->all());
ok(!isset($idx['sample-live']) && isset($idx['real-post']), 'index.json も作り直される（本番と同じ読み方で確認）');
ok($code === 1, 'サンプルへのリンクが残っていれば終了コード 1');
ok(MF\DeployCheck::run($s, null, NOW)['ok'] === true, '削除後は validate --deploy が通る');

group('内部リンク（非公開の記事へのリンクは、公開されるまで文字だけにする）');
$s = makeSite('links');
writePost($s, 'live-target', ['title' => '公開中のリンク先', 'published_at' => date('c', NOW - 86400 * 6)]);
writePost($s, 'future-target', ['title' => '予約中のリンク先', 'published_at' => date('c', NOW + 86400 * 2)]);
writePost($s, 'draft-target', ['title' => '下書きのリンク先', 'status' => 'draft', 'published_at' => null]);
writePost($s, 'blocked-target', ['title' => '不合格のリンク先', 'published_at' => date('c', NOW - 86400 * 4),
    'quality' => ['intent' => 2, 'originality' => 2, 'accuracy' => 2, 'readability' => 2, 'total' => 8]]);
writePost($s, 'linker', ['title' => 'いろいろな記事にリンクする記事', 'published_at' => date('c', NOW - 86400 * 5)],
    "[公開中へ](/posts/live-target/)、[予約中へ](/posts/future-target/)、[絶対URLで予約中へ](https://test.example/posts/future-target/#h-1)、"
    . "[下書きへ](/posts/draft-target/)、[不合格へ](/posts/blocked-target/)、[タイプミス](/posts/no-such-post/)、[外部](https://other.example/posts/live-target/)\n\n"
    . defaultBody('linker'));
file_put_contents($s->pagesDir() . '/about.md', "---\ntitle: 運営者情報\n---\n[予約中の記事](/posts/future-target/) と [公開中の記事](/posts/live-target/)\n");
$idx = bySlug((new PostRepository($s, NOW))->rebuild());
$html = get(new App($s, NOW), '/posts/linker/')->body;
ok(has($html, 'href="/posts/live-target/"'), '公開中の記事へのリンクはそのまま');
ok(!has($html, 'href="/posts/future-target/"') && !has($html, 'href="https://test.example/posts/future-target/') && has($html, '予約中へ') && has($html, '絶対URLで予約中へ'),
    '予約中の記事へのリンクは外して文字だけを表示する（自サイトの絶対 URL も同じ）');
ok(!has($html, 'href="/posts/draft-target/"') && !has($html, 'href="/posts/blocked-target/"') && !has($html, 'href="/posts/no-such-post/"') && has($html, 'タイプミス'),
    'draft・ブロック中・存在しない記事へのリンクも文字だけ');
ok(has($html, 'href="https://other.example/posts/live-target/"'), '他サイトの /posts/ へのリンクは対象外');
ok(!has($html, 'link-pending'), '本番の表示では印（link-pending）を付けない');
$html = get(new App($s, NOW + 86400 * 3), '/posts/linker/')->body;
ok(has($html, 'href="/posts/future-target/"') && has($html, 'href="https://test.example/posts/future-target/#h-1"'), '公開日を過ぎると、自動でリンクになる');
ok(!has($html, 'href="/posts/draft-target/"'), '公開日を過ぎても draft へのリンクは外したまま');
$page = get(new App($s, NOW), '/about/')->body;
ok(!has($page, 'href="/posts/future-target/"') && has($page, 'href="/posts/live-target/"'), '固定ページの内部リンクも同じ扱い');
writePost($s, 'draft-linker', ['title' => '下書きからリンクする記事', 'status' => 'draft', 'published_at' => null],
    "[予約中へ](/posts/future-target/)\n\n" . defaultBody('draft-linker'));
(new PostRepository($s, NOW))->rebuild();
ok(has(get(new App($s, NOW), '/posts/draft-linker/', ['preview' => 'secret-token-123'])->body, 'class="link-pending"'), 'プレビューでは、外したリンクに点線の印を付ける');
$idx = bySlug((new PostRepository($s, NOW))->rebuild());
ok(has(implode('', $idx['linker']['warnings']), 'リンク先の記事がありません：/posts/no-such-post/'), '存在しない slug へのリンクは警告');
ok(!has(implode('', $idx['linker']['warnings']), 'future-target') && $idx['linker']['errors'] === [], '非公開の記事へのリンクは警告にもエラーにもしない');
$pl = MF\Validator::pendingLinks(array_values($idx), NOW);
$plMap = [];
foreach ($pl as $r) {
    $plMap[$r['slug'] . '→' . $r['to']] = $r['state'];
}
ok(isset($plMap['linker→future-target']) && str_starts_with($plMap['linker→future-target'], '予約中') && ($plMap['linker→draft-target'] ?? '') === 'draft'
    && ($plMap['linker→blocked-target'] ?? '') === 'ブロック中', '公開中の記事から非公開の記事へのリンクを「情報」として一覧にする（予約中・draft・ブロック中）');
ok(!isset($plMap['linker→no-such-post']) && !isset($plMap['linker→live-target']) && !isset($plMap['draft-linker→future-target']), '一覧には存在しない slug・公開中の記事・非公開の記事からのリンクを含めない');
ok(!array_filter(MF\Validator::pendingLinks(array_values($idx), NOW + 86400 * 3), static fn($r) => $r['to'] === 'future-target'), '公開日を過ぎた記事は一覧から消える');
ok(MF\Markdown::postSlugFromHref('/posts/abc-1/') === 'abc-1' && MF\Markdown::postSlugFromHref('https://www.test.example/posts/abc/', 'test.example') === 'abc'
    && MF\Markdown::postSlugFromHref('/posts/abc/extra/') === null && MF\Markdown::postSlugFromHref('mailto:/posts/abc/') === null, 'リンク先の slug の判定');

group('URL は site.yml の domain から常に https で組み立てる');
$s = makeSite('httpsurl', ['domain' => 'http://test.example/']);
ok($s->baseUrl() === 'https://test.example', 'domain に http:// が書いてあっても https:// にする');
writePost($s, 'url-post', ['title' => 'URL を確かめる記事']);
(new PostRepository($s, NOW))->rebuild();
$app = new App($s, NOW);
$html = get($app, '/posts/url-post/')->body;
ok(has($html, '<link rel="canonical" href="https://test.example/posts/url-post/">') && has($html, 'content="https://test.example/posts/url-post/"'), 'canonical と og:url は https://<domain>');
ok(has($html, '"mainEntityOfPage":"https://test.example/posts/url-post/"') || has($html, 'https:\/\/test.example\/posts\/url-post\/'), 'JSON-LD の URL も https://<domain>');
ok(has(get($app, '/sitemap.xml')->body, '<loc>https://test.example/posts/url-post/</loc>') && has(get($app, '/feed.xml')->body, '<link>https://test.example/posts/url-post/</link>'), 'sitemap と RSS も https://<domain>');

group('domain 以外のホスト・初期ドメイン経由のアクセスは https://<domain> へ 301（本番のみ）');
$prod = new App($s, NOW, false);
$redir = static fn(App $a, string $host, string $uri, string $script = '/index.php') => $a->canonicalRedirect(['HTTP_HOST' => $host, 'REQUEST_URI' => $uri, 'SCRIPT_NAME' => $script]);
ok($redir($prod, 'test.example', '/posts/url-post/') === null, '正しいドメインなら転送しない');
$r = $redir($prod, 'acct.sakura.ne.jp', '/media-factory/sites/httpsurl/public/posts/url-post/?a=1', '/media-factory/sites/httpsurl/public/index.php');
ok($r !== null && $r->status === 301 && $r->headers['Location'] === 'https://test.example/posts/url-post/?a=1', '初期ドメイン経由のパスは、前の部分を取り除いて同じパスへ 301（クエリも残す）');
$r = $redir($prod, 'acct.sakura.ne.jp', '/media-factory/sites/httpsurl/public/', '/media-factory/sites/httpsurl/public/index.php');
ok($r !== null && $r->headers['Location'] === 'https://test.example/', '初期ドメイン経由のトップはトップへ');
$r = $redir($prod, 'www.test.example:443', '/tag/abc/');
ok($r !== null && $r->status === 301 && $r->headers['Location'] === 'https://test.example/tag/abc/', 'www 付きなど別のホスト名も 301');
ok($redir($prod, 'TEST.EXAMPLE', '/') === null, 'ホスト名の大文字・小文字は区別しない');
ok($redir(new App($s, NOW, true), 'localhost:8080', '/posts/url-post/') === null, '開発モードでは転送しない');
ok($redir(new App(makeSite('nodomain', ['domain' => '']), NOW, false), 'acct.sakura.ne.jp', '/') === null, 'domain が未設定なら転送しない');

group('smoke-test（本番の確認。通信は代役のサーバー）');
$s = makeSite('smoke', ['tools' => [['slug' => 'calc', 'name' => '計算ツール', 'spec' => 'テスト']]]);
file_put_contents($s->toolsDir() . '/calc.php', "<p>計算ツール</p>\n");
writePost($s, 'smoke-live', ['title' => '公開中の記事その一', 'tags' => ['金'], 'published_at' => date('c', NOW - 86400 * 3)]);
writePost($s, 'smoke-future', ['title' => '来週に公開する予定の別テーマ', 'published_at' => date('c', NOW + 86400 * 3)]);
writePost($s, 'sample-smoke', ['title' => '下書きのサンプル記事', 'status' => 'draft', 'published_at' => null]);
(new PostRepository($s, NOW))->rebuild();
$prod = new App($s, NOW, false);
/** 本番の Apache ＋ さくらのプロキシの代わり。$bug で壊れた状態を再現する */
$server = static function (string $bug = '') use ($prod): Closure {
    return static function (string $url) use ($prod, $bug): array {
        $u = parse_url($url);
        $path = ($u['path'] ?? '/') . (isset($u['query']) ? '?' . $u['query'] : '');
        $res = static fn(int $st, string $body = '', ?string $loc = null): array => ['status' => $st, 'location' => $loc, 'body' => $body, 'error' => null];
        if (($u['host'] ?? '') === 'test.example') {
            if ($u['scheme'] === 'http') {
                return $bug === 'loop' ? $res(301, '', $url) : $res(301, '', 'https://test.example' . $path);
            }
            if (($u['path'] ?? '') === '/.htaccess') {
                return $res(403, 'Forbidden');
            }
            parse_str($u['query'] ?? '', $q);
            $r = $prod->handle('GET', $path, $q);
            if ($bug === 'ads' && ($u['path'] ?? '') === '/') {
                $r->body .= '<ins class="adsbygoogle"></ins>';
            }
            if ($bug === 'future' && ($u['path'] ?? '') === '/posts/smoke-future/') {
                return $res(200, '予約中の記事');
            }
            return $res($r->status, $r->body, $r->headers['Location'] ?? null);
        }
        if (($u['host'] ?? '') === 'acct.sakura.ne.jp') {
            $prefix = '/media-factory/sites/smoke/public';
            if (str_starts_with($u['path'] ?? '', $prefix . '/')) {
                $r = $prod->canonicalRedirect(['HTTP_HOST' => 'acct.sakura.ne.jp', 'REQUEST_URI' => $path, 'SCRIPT_NAME' => $prefix . '/index.php']);
                return $r === null ? $res(200, 'not redirected') : $res($r->status, '', $r->headers['Location']);
            }
            if ($bug === 'leak' && str_ends_with($u['path'] ?? '', '/site.yml')) {
                return $res(200, "slug: smoke\npreview_token: secret\n");
            }
            return $res(403, '<h1>403 Forbidden</h1>');
        }
        return ['status' => 0, 'location' => null, 'body' => '', 'error' => 'unknown host'];
    };
};
$smoke = static fn(Closure $fetch, ?string $initial = 'https://acct.sakura.ne.jp/media-factory') => (new MF\SmokeTest($s, $fetch, $initial, NOW))->run();
$ng = static fn(array $rows): array => array_values(array_map(static fn($r) => $r['item'] . ' ' . $r['url'], array_filter($rows, static fn($r) => $r['ok'] === false)));
$rows = $smoke($server());
ok(MF\SmokeTest::failed($rows) === 0, '正しく設定された本番なら、失敗 0 件' . ($ng($rows) ? "\n    " . implode("\n    ", $ng($rows)) : ''));
$items = implode("\n", array_map(static fn($r) => $r['item'] . ' ' . $r['url'], $rows));
foreach (['トップ が 200', '記事 が 200 https://test.example/posts/smoke-live/', 'カテゴリ が 200', 'タグ が 200', '検索 が 200', 'ツール が 200 https://test.example/tools/calc/',
    'sitemap.xml が 200', 'robots.txt が 200', 'http → https の 301 が1回だけ', '初期ドメイン経由 → 本来のドメインへ 301 https://acct.sakura.ne.jp/media-factory/sites/smoke/public/posts/smoke-live/',
    '中身が見えない（403 か 404） https://acct.sakura.ne.jp/media-factory/core/bootstrap.php', '中身が見えない（403 か 404） https://acct.sakura.ne.jp/media-factory/vendor/autoload.php',
    '中身が見えない（403 か 404） https://acct.sakura.ne.jp/media-factory/sites/smoke/site.yml', '中身が見えない（403 か 404） https://acct.sakura.ne.jp/media-factory/sites/smoke/state/live.json',
    '中身が見えない（403 か 404） https://acct.sakura.ne.jp/media-factory/sites/smoke/cache/index.json', '存在しない記事が 404', '予約中の記事が 404 https://test.example/posts/smoke-future/',
    'サンプル記事が 404 https://test.example/posts/sample-smoke/', '広告 none：トップに adsbygoogle が無い'] as $want) {
    if (!has($items, $want)) {
        ok(false, "smoke-test の確認項目：{$want}");
    }
}
ok(true, 'smoke-test は 200・301・403/404・404・広告の各項目を確かめる');
$rows = $smoke($server('loop'));
ok(MF\SmokeTest::failed($rows) >= 1 && has(implode("\n", $ng($rows)), 'http → https の 301'), 'http → https が自分自身へ転送（ループ）していたら失敗');
$rows = $smoke($server('leak'));
ok(has(implode("\n", $ng($rows)), 'sites/smoke/site.yml'), 'site.yml の中身が返ってきたら失敗');
$rows = $smoke($server('ads'));
ok(has(implode("\n", $ng($rows)), '広告 none：トップ'), '広告 none なのに adsbygoogle があれば失敗');
$rows = $smoke($server('future'));
ok(has(implode("\n", $ng($rows)), 'smoke-future'), '予約中の記事が表示されていたら失敗');
$rows = $smoke($server(), null);
ok(MF\SmokeTest::failed($rows) === 0 && has(implode('', array_map(static fn($r) => $r['ok'] === null ? $r['item'] : '', $rows)), '初期ドメイン経由'), 'INITIAL_URL が未設定なら、初期ドメインの確認は「確かめていない」として飛ばす');
$rows = $smoke(static fn(string $url): array => ['status' => 0, 'location' => null, 'body' => '', 'error' => 'Could not resolve host']);
ok(MF\SmokeTest::failed($rows) >= 10, 'サーバーに接続できなければ、すべて失敗');

group('deploy.bat の中身（deploy/deploy.php。WinSCP は代役のスクリプト）');
$dpSlug = 'zz-test-deploy-' . getmypid();
$dpDir = MF_ROOT . '/sites/' . $dpSlug;
$stamp = MF_ROOT . '/deploy/last-deploy.txt';
$stampBackup = is_file($stamp) ? (string)file_get_contents($stamp) : null;
$snap = MF_ROOT . '/deploy/last-deployed/' . $dpSlug . '.index.json';
register_shutdown_function(static function () use ($dpDir, $stamp, $stampBackup, $snap): void {
    rrmdir($dpDir);
    @unlink($snap);
    $stampBackup === null ? @unlink($stamp) : file_put_contents($stamp, $stampBackup);
});
rename(makeSite('deploy-src', ['slug' => $dpSlug, 'domain' => '127.0.0.1:9'])->dir, $dpDir); // smoke-test がすぐ接続失敗するように
$s = new Site($dpDir);
writePost($s, 'deploy-ok', ['title' => 'デプロイできる記事']);
file_put_contents($GLOBALS['tmpRoot'] . '/empty-stdin.txt', ''); // y の入力待ちで止まらないように
$fake = $GLOBALS['tmpRoot'] . '/fake-winscp.php';
$fakeLog = $GLOBALS['tmpRoot'] . '/fake-winscp.log';
file_put_contents($fake, "<?php file_put_contents(getenv('MF_FAKE_WINSCP_LOG'), json_encode(array_slice(\$argv, 1), JSON_UNESCAPED_UNICODE) . \"\n\", FILE_APPEND); exit((int)getenv('MF_FAKE_WINSCP_RC'));\n");
$conf = $GLOBALS['tmpRoot'] . '/deploy.conf';
$writeConf = static fn(string $remote) => file_put_contents($conf, "WINSCP = \"{$fake}\"\nSESSION = \"test-session\"\nREMOTE_ROOT = \"{$remote}\"\n");
$deploy = static function (string $args, int $winscpRc = 0) use ($conf, $fakeLog, $dpSlug): array {
    @unlink($fakeLog);
    putenv('MF_FAKE_WINSCP_LOG=' . $fakeLog);
    putenv('MF_FAKE_WINSCP_RC=' . $winscpRc);
    exec(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg(MF_ROOT . '/deploy/deploy.php') . ' --config=' . escapeshellarg($conf)
        . ' --site=' . $dpSlug . ' ' . $args . ' < ' . escapeshellarg($GLOBALS['tmpRoot'] . '/empty-stdin.txt') . ' 2>&1', $out, $code);
    $calls = is_file($fakeLog) ? array_map(static fn($l) => json_decode($l, true), file($fakeLog, FILE_IGNORE_NEW_LINES)) : [];
    return [$code, implode("\n", $out), $calls];
};
[$code, $out] = (static function () use ($dpSlug): array {
    exec(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg(MF_ROOT . '/deploy/deploy.php') . ' --config=none.conf --site=' . $dpSlug . ' < ' . escapeshellarg($GLOBALS['tmpRoot'] . '/empty-stdin.txt') . ' 2>&1', $o, $c);
    return [$c, implode("\n", $o)];
})();
ok($code === 1 && has($out, 'deploy.local.conf'), '設定ファイルが無ければ、作り方を案内して止まる');
$writeConf('/home/acct/www');
[$code, $out, $calls] = $deploy('-yes');
ok($code === 1 && has($out, 'REMOTE_ROOT') && $calls === [], 'REMOTE_ROOT が www の直下なら同期しない（-delete で他のファイルを消さないため）');
$writeConf('/home/acct/www/media-factory');
[$code, $out, $calls] = $deploy('-preview');
ok($code === 0 && has($out, 'build-index') && has($out, 'validate --deploy') && count($calls) === 1 && in_array('-preview', $calls[0], true),
    '-preview：build-index・validate --deploy のあと、WinSCP を -preview で呼ぶ');
ok(!is_file($snap), '-preview では mark-deployed を実行しない');
ok(in_array('test-session', $calls[0], true) && in_array('/home/acct/www/media-factory', $calls[0], true) && in_array(MF_ROOT, $calls[0], true)
    && (bool)array_filter($calls[0], static fn($a) => str_ends_with((string)$a, 'winscp-sync.txt')), 'WinSCP にはスクリプト・セッション名・ローカルとサーバーのフォルダを渡す');
[$code, $out, $calls] = $deploy('-yes', 1);
ok($code === 1 && count($calls) === 1 && !is_file($snap), 'WinSCP が失敗したら、控えを更新しない');
[$code, $out, $calls] = $deploy('');
ok(count($calls) === 1 && in_array('-criteria=time', $calls[0], true) && !in_array('-preview', $calls[0], true), '本番：y の入力なしで、WinSCP を同期モードで呼ぶ');
ok($code === 2 && has($out, '5. 本番の確認（smoke-test）') && has($out, '【警告】アップロードは終わりましたが、本番の確認（smoke-test）で失敗があります'),
    'mark-deployed の後に smoke-test を実行し、失敗したら大きく警告して終了コード 2');
ok(is_file($snap) && is_file($stamp) && strtotime(trim((string)file_get_contents($stamp))) >= time() - 60, '成功したら mark-deployed（控えと deploy/last-deploy.txt を更新）');
[$code, $out, $calls] = $deploy('-confirm', 0);
ok($code === 1 && $calls === [] && has($out, '中止しました'), '-confirm のときは y の入力が無ければ同期しない');
writePost($s, 'sample-oops', ['title' => '消し忘れのサンプル', 'published_at' => date('c', NOW - 86400 * 8)]);
[$code, $out, $calls] = $deploy('-yes');
ok($code === 1 && $calls === [] && has($out, 'サンプル記事'), 'validate --deploy で止まったら、WinSCP を呼ばない');

// ================================================================ 作業対象のサイト（slug の省略）
group('作業対象のサイト（引数 → .mf-site → サイトが1つだけ → エラー）');
$selRoot = $GLOBALS['tmpRoot'] . '/select-root';
$mkSel = static function (string $slug, string $domain = '') use ($selRoot): void {
    mkdir("{$selRoot}/sites/{$slug}", 0777, true);
    file_put_contents("{$selRoot}/sites/{$slug}/site.yml", "slug: {$slug}\nname: サイト{$slug}\ndomain: '{$domain}'\n");
};
$resolveErr = static function (?string $arg) use ($selRoot): string {
    try {
        MF\Sites::resolve($arg, $selRoot);
        return '';
    } catch (RuntimeException $e) {
        return $e->getMessage();
    }
};
mkdir("{$selRoot}/sites/_template", 0777, true);
file_put_contents("{$selRoot}/sites/_template/site.yml", "slug: __SLUG__\n");
ok(has($resolveErr(null), 'サイトがありません'), 'サイトが無ければエラー（_template は数えない）');
$mkSel('alpha', 'alpha-site.jp');
ok(MF\Sites::resolve(null, $selRoot) === ['slug' => 'alpha', 'source' => 'only'], 'sites/ にサイトが1つだけなら、それを使う');
$mkSel('beta', 'www.beta-site.jp');
ok(has($resolveErr(null), '作業対象のサイトが決まっていません') && has($resolveErr(null), 'alpha, beta'), 'サイトが2つ以上で .mf-site が無ければ、一覧を付けてエラー');
ok(MF\Sites::resolve('beta', $selRoot) === ['slug' => 'beta', 'source' => 'arg'], '引数の slug がいちばん優先');
MF\Sites::remember($selRoot, 'beta');
ok(trim((string)file_get_contents("{$selRoot}/.mf-site")) === 'beta' && MF\Sites::resolve(null, $selRoot)['source'] === 'file', '.mf-site に記録したサイトを使う');
ok(MF\Sites::resolve('alpha', $selRoot)['slug'] === 'alpha', '.mf-site があっても、引数の slug が優先');
rrmdir("{$selRoot}/sites/beta");
ok(has($resolveErr(null), '.mf-site に記録したサイト「beta」がありません'), '.mf-site のサイトが消えていたら、サイトが1つでもエラー（取り違え防止）');
ok((static function () use ($selRoot): bool {
    try {
        MF\Sites::remember($selRoot, 'nope');
        return false;
    } catch (RuntimeException) {
        return true;
    }
})(), '存在しないサイトは記録しない');
MF\Sites::forget($selRoot);
ok(!is_file("{$selRoot}/.mf-site") && MF\Sites::resolve(null, $selRoot)['slug'] === 'alpha', 'forget で .mf-site を消す');
$mkSel('gamma', 'test.example');
$mkSel('delta', '127.0.0.1:9');
ok(MF\Sites::domains($selRoot) === ['alpha' => 'alpha-site.jp'], 'domains：example・IP・未設定は除き、www. を外す');

// tools/use-site.php と slug の省略（リポジトリの .mf-site を使うので、元に戻す）
$mfSiteFile = MF_ROOT . '/.mf-site';
$mfSiteBackup = is_file($mfSiteFile) ? (string)file_get_contents($mfSiteFile) : null;
$restoreMfSite = static function () use ($mfSiteFile, $mfSiteBackup): void {
    $mfSiteBackup === null ? @unlink($mfSiteFile) : file_put_contents($mfSiteFile, $mfSiteBackup);
};
register_shutdown_function($restoreMfSite);
$cli = static function (string $tool, string $args = ''): array {
    exec(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg(MF_ROOT . '/tools/' . $tool . '.php') . ' ' . $args . ' 2>&1', $out, $code);
    return [$code, implode("\n", $out)];
};
// （準備）tools/ideas.php のテストで作ったサイトを使う。site.yml の slug をフォルダ名に合わせる（表示する slug は site.yml のもの）
file_put_contents($ideaDir . '/site.yml', preg_replace('/^slug: .*$/mu', "slug: {$ideaSlug}", (string)file_get_contents($ideaDir . '/site.yml')));
[$code, $out] = $cli('use-site', $ideaSlug);
ok($code === 0 && trim((string)file_get_contents($mfSiteFile)) === $ideaSlug && has($out, "（{$ideaSlug}）にしました"), 'use-site <slug> で .mf-site に記録する');
[$code, $out] = $cli('use-site');
ok($code === 0 && has($out, "対象サイト：テストサイト（{$ideaSlug}）") && has($out, '.mf-site で選択中') && has($out, "* {$ideaSlug}"), '引数なしの use-site は、現在のサイトと一覧を表示する');
[$code, $out] = $cli('use-site', 'zz-no-such-site');
ok($code === 1 && trim((string)file_get_contents($mfSiteFile)) === $ideaSlug, '存在しないサイトを指定したら、エラーで .mf-site は変えない');
[$code, $out] = $cli('ideas', 'list');
ok($code === 0 && has($out, "対象サイト：テストサイト（{$ideaSlug}）") && has($out, '片方だけのピアス'), 'ideas：slug を省略すると .mf-site のサイト（コマンド名は slug と取り違えない）');
[$code, $out] = $cli('similar', escapeshellarg('喜平ネックレスを売る前に確認したい3つのこと'));
ok($code === 0 && has($out, 'kihei-uru'), 'similar：位置引数が1つならタイトルとみなし、slug は .mf-site のサイト');
[$code, $out] = $cli('list-posts', '--json');
$lpJson = json_decode(substr($out, (int)strpos($out, '[')), true);
ok($code === 0 && is_array($lpJson) && has($out, '対象サイト：'), '読むだけのツールも、省略時は対象サイトを（STDERR に）表示する');
[$code, $out] = $cli('schedule', '--start=2030-01-01 --dry-run');
ok($code === 0 && str_starts_with($out, "対象サイト：テストサイト（{$ideaSlug}）"), '書き込むツール（schedule）は最初に「対象サイト：<サイト名>（<slug>）」を表示する');
[$code, $out] = $cli('schedule', 'kikinzoku --start=2030-01-01 --dry-run');
ok(str_starts_with($out, '対象サイト：貴金属売る前に読むサイト（kikinzoku）') && !has($out, '※'), '引数の slug が .mf-site より優先（書き込むツールは引数でも表示する）');
[$code, $out] = $cli('remove-samples', $ideaSlug . ' --dry-run');
ok(str_starts_with($out, "対象サイト：テストサイト（{$ideaSlug}）"), 'remove-samples も対象サイトを最初に表示する');
file_put_contents($mfSiteFile, "zz-deleted-site\n");
[$code, $out] = $cli('stats');
ok($code === 1 && has($out, '「zz-deleted-site」がありません'), '.mf-site のサイトが無ければ、ほかのサイトに切り替えずエラー');
[$code, $out] = $cli('use-site', '--clear');
ok($code === 0 && !is_file($mfSiteFile), 'use-site --clear で .mf-site を消す');
$restoreMfSite();

// ================================================================ サイトどうしの相互リンク
group('ほかのサイトの domain へのリンクは警告（validate）');
$s = makeSite('xsite', ['domain' => 'own-site.jp']);
writePost($s, 'x-ok', ['title' => '自サイトと無関係な外部リンク'], "導入。[自分](https://own-site.jp/posts/a/) [外部](https://www.gov-example.jp/x)\n\n" . defaultBody('x-ok'));
ok(MF\Validator::crossSiteLinks($s, ['own' => 'own-site.jp', 'other' => 'other-site.jp']) === [], '自サイトと無関係なドメインへのリンクは警告しない');
writePost($s, 'x-ng', ['title' => 'ほかのサイトにリンクする記事'], "導入。[姉妹サイト](https://www.other-site.jp/posts/b/)\n\n" . defaultBody('x-ng'));
file_put_contents($s->pagesDir() . '/about.md', "---\ntitle: 運営者情報\n---\n関連：https://other-site.jp\n");
file_put_contents($s->pagesDir() . '/contact.md', "---\ntitle: お問い合わせ\n---\nother-site.jpeg と not-other-site.jp は別物\n");
$xw = MF\Validator::crossSiteLinks($s, ['other' => 'other-site.jp']);
ok(count($xw) === 2 && has(implode("\n", $xw), 'content/posts/2026/x-ng.md') && has(implode("\n", $xw), 'content/pages/about.md') && has($xw[0], 'other：other-site.jp'),
    '記事・固定ページの //<domain>（www. 付きを含む）を、ファイルごとに警告する');
$xsSlug = 'zz-test-xsite-' . getmypid();
$xsDir = MF_ROOT . '/sites/' . $xsSlug;
register_shutdown_function(static fn() => rrmdir($xsDir));
rename(makeSite('xsite-src', ['slug' => $xsSlug, 'domain' => 'zz-xsite.jp'])->dir, $xsDir);
writePost(new Site($xsDir), 'link-kin', ['title' => '同じ持ち主の別サイトにリンクする記事'], "導入。[別サイト](https://" . Site::load('kikinzoku')->host() . "/)\n\n" . defaultBody('link-kin'));
[$code, $out] = $cli('validate', $xsSlug);
ok(has($out, "■ サイト全体\n") && has($out, 'ほかのサイト（kikinzoku：' . Site::load('kikinzoku')->host() . '）へのリンクがあります：content/posts/2026/link-kin.md'), 'validate は sites/ のほかのサイトの domain へのリンクを「サイト全体」の警告にする');
ok($code === 0, '警告だけなので終了コードは 0（公開・デプロイは止めない）');

// ================================================================ 売却用の切り出し
group('package-site（そのサイトだけのフォルダ・zip）');
$pkSlug = 'zz-test-pkg-' . getmypid();
$pkDir = MF_ROOT . '/sites/' . $pkSlug;
register_shutdown_function(static fn() => rrmdir($pkDir));
rename(makeSite('pkg-src', ['slug' => $pkSlug, 'name' => '切り出しテスト', 'domain' => 'zz-pkg-site.jp'])->dir, $pkDir);
$s = new Site($pkDir);
writePost($s, 'pkg-post', ['title' => '切り出す記事']);
file_put_contents($s->pagesDir() . '/about.md', "---\ntitle: 運営者情報\n---\n{{site.name}} の運営者情報です。\n");
(new PostRepository($s, NOW, true))->rebuild();
ok(is_file($s->cacheDir() . '/index.json'), '（準備）コピー元には cache/index.json がある');
$pkOut = $GLOBALS['tmpRoot'] . '/package';
$otherSlugs = array_values(array_filter(MF\Sites::slugs(MF_ROOT), static fn($x) => $x !== $pkSlug));
$otherHosts = array_values(array_diff_key(MF\Sites::domains(MF_ROOT), [$pkSlug => true]));
ok(in_array('kikinzoku', $otherSlugs, true) && in_array(Site::load('kikinzoku')->host(), $otherHosts, true), '（準備）ほかのサイト（kikinzoku など）が sites/ にある');
$pkg = static function (string $slug, string $out, string $args = '') use ($cli): array {
    return $cli('package-site', $slug . ' --out=' . escapeshellarg($out) . ' ' . $args);
};
[$code, $out] = $pkg($pkSlug, $pkOut, '--zip');
ok($code === 0 && str_starts_with($out, "対象サイト：切り出しテスト（{$pkSlug}）") && has($out, 'ほかのサイトの slug・ドメインは含まれていません'), '切り出しが成功し、最初に対象サイトを表示する');
$pkFiles = [];
foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($pkOut, FilesystemIterator::SKIP_DOTS)) as $f) {
    $pkFiles[ltrim(substr(str_replace('\\', '/', $f->getPathname()), strlen(str_replace('\\', '/', $pkOut))), '/')] = (string)file_get_contents($f->getPathname());
}
foreach (['.htaccess', 'core/bootstrap.php', 'core/App.php', 'vendor/autoload.php', 'tools/build-index.php', 'tools/_cli.php', 'deploy/deploy.php', 'deploy/winscp-sync.txt',
          'sites/.htaccess', "sites/{$pkSlug}/site.yml", "sites/{$pkSlug}/content/posts/2026/pkg-post.md", 'README.md'] as $need) {
    ok(isset($pkFiles[$need]), "含む：{$need}");
}
$sitesIn = array_values(array_unique(array_map(static fn($p) => explode('/', $p)[1], array_filter(array_keys($pkFiles), static fn($p) => preg_match('#^sites/[^/]+/#', $p) === 1))));
ok($sitesIn === [$pkSlug], 'sites/ の下はこのサイトだけ（_template・ほかのサイトを含まない）');
ok(!isset($pkFiles["sites/{$pkSlug}/cache/index.json"]) && !isset($pkFiles['tools/new-site.php']) && !isset($pkFiles['tools/package-site.php'])
    && !array_filter(array_keys($pkFiles), static fn($p) => preg_match('#^(tests|prompts|\.claude|deploy/last-deployed)/|deploy\.local\.conf|\.log$|\.mf-site$#', $p) === 1),
    '生成物（index.json）・テスト・プロンプト・スキル・デプロイの設定と控え・new-site・package-site は含まない');
$leaks = [];
foreach ($pkFiles as $path => $body) {
    if (str_starts_with($path, 'vendor/')) {
        continue;
    }
    foreach ($otherSlugs as $o) {
        if (preg_match('/(?<![a-z0-9-])' . preg_quote($o, '/') . '(?![a-z0-9-])/', $path . "\n" . $body)) {
            $leaks[] = "{$path}: {$o}";
        }
    }
    foreach ($otherHosts as $h) {
        if (stripos($path . "\n" . $body, $h) !== false) {
            $leaks[] = "{$path}: {$h}";
        }
    }
}
ok($leaks === [], 'ほかのサイトの slug・ドメインがどのファイル（パスと中身）にも含まれない' . ($leaks ? "\n    " . implode("\n    ", array_slice($leaks, 0, 10)) : ''));
$readme = $pkFiles['README.md'] ?? '';
ok(has($readme, '# 切り出しテスト') && has($readme, "php -S localhost:8080 -t sites/{$pkSlug}/public sites/{$pkSlug}/public/index.php")
    && has($readme, 'zz-pkg-site.jp') && has($readme, "/sites/{$pkSlug}/public") && has($readme, 'deploy.local.conf') && has($readme, 'php tools/build-index.php'),
    'README に、このサイト用の起動手順とデプロイ手順がある');
$zip = new ZipArchive();
$zipNames = [];
if ($zip->open($pkOut . '.zip') === true) {
    for ($i = 0; $i < $zip->numFiles; $i++) {
        $zipNames[] = (string)$zip->getNameIndex($i);
    }
    $zipLeak = false;
    for ($i = 0; $i < $zip->numFiles; $i++) {
        $n = (string)$zip->getNameIndex($i);
        $zipLeak = $zipLeak || (!str_starts_with($n, "{$pkSlug}/vendor/") && str_contains((string)$zip->getFromIndex($i), 'kikinzoku'));
    }
    $zip->close();
}
ok(in_array("{$pkSlug}/core/bootstrap.php", $zipNames, true) && in_array("{$pkSlug}/sites/{$pkSlug}/site.yml", $zipNames, true)
    && count($zipNames) === count($pkFiles) - 1 && !($zipLeak ?? true), '--zip：同じ中身の zip（<slug>/ の下）を作り、ほかのサイトを含まない');
// 切り出したフォルダだけで動く（slug を省略しても、サイトが1つなのでそれを使う）
exec(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg($pkOut . '/tools/build-index.php') . ' 2>&1', $o1, $c1);
exec(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg($pkOut . '/tools/validate.php') . ' 2>&1', $o2, $c2);
ok($c1 === 0 && $c2 === 0 && is_file("{$pkOut}/sites/{$pkSlug}/cache/index.json") && has(implode("\n", $o1), 'sites/ にあるサイトが1つだけ'),
    '切り出したフォルダで build-index・validate が slug なしで動く');
$probe = $GLOBALS['tmpRoot'] . '/pkg-probe.php';
file_put_contents($probe, '<?php require $argv[1] . "/core/bootstrap.php"; $app = new MF\App(new MF\Site($argv[1] . "/sites/" . $argv[2]));'
    . ' $r = $app->handle("GET", "/posts/pkg-post/", []); echo $r->status, " ", str_contains($r->body, "切り出す記事") ? "ok" : "ng";');
exec(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg($probe) . ' ' . escapeshellarg($pkOut) . ' ' . $pkSlug . ' 2>&1', $o3);
ok(trim(implode('', $o3)) === '200 ok', '切り出したフォルダのエンジンで記事ページが表示される（200）');
[$code, $out] = $pkg($pkSlug, $pkOut);
ok($code === 1 && has($out, '--force'), '出力先が既にあれば、--force なしでは上書きしない');
[$code, $out] = $pkg($pkSlug, $pkOut, '--zip --force');
ok($code === 0 && !is_file("{$pkOut}/sites/{$pkSlug}/cache/index.json"), '--force でこのツールが作ったフォルダを作り直す');
mkdir($GLOBALS['tmpRoot'] . '/not-a-package');
file_put_contents($GLOBALS['tmpRoot'] . '/not-a-package/keep.txt', 'x');
[$code, $out] = $pkg($pkSlug, $GLOBALS['tmpRoot'] . '/not-a-package', '--force');
ok($code === 1 && is_file($GLOBALS['tmpRoot'] . '/not-a-package/keep.txt'), '--force でも、このツールが作ったフォルダでなければ消さない');
[$code, $out] = $pkg($pkSlug, MF_ROOT . '/sites/' . $pkSlug . '/out');
ok($code === 1 && !is_dir(MF_ROOT . '/sites/' . $pkSlug . '/out'), 'リポジトリの中は dist/ の下にしか出力しない');
// kikinzoku を切り出したときも、テスト用のほかのサイトが混ざらない
$pkOut2 = $GLOBALS['tmpRoot'] . '/package-kin';
[$code, $out] = $pkg('kikinzoku', $pkOut2);
$kinLeak = [];
foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($pkOut2, FilesystemIterator::SKIP_DOTS)) as $f) {
    $body = str_replace('\\', '/', $f->getPathname()) . "\n" . file_get_contents($f->getPathname());
    if (str_contains($body, 'zz-test-') || str_contains($body, 'zz-pkg-site.jp') || str_contains($body, 'zz-xsite.jp')) {
        $kinLeak[] = $f->getPathname();
    }
}
ok($code === 0 && is_file("{$pkOut2}/sites/kikinzoku/site.yml") && is_file("{$pkOut2}/sites/kikinzoku/public/index.php") && is_file("{$pkOut2}/sites/kikinzoku/public/.htaccess")
    && is_file("{$pkOut2}/sites/kikinzoku/cache/.htaccess") && !is_file("{$pkOut2}/sites/kikinzoku/cache/index.json") && $kinLeak === [], 'kikinzoku を切り出しても、ほかのサイト（テスト用）を含まない' . ($kinLeak ? "\n    " . implode("\n    ", array_slice($kinLeak, 0, 5)) : ''));

// ================================================================ 17. PHP の警告
group('PHP の Deprecated・Notice・Warning（E_ALL）');
ok($GLOBALS['mf_php_errors'] === [], 'テスト全体で PHP の警告が0件' . ($GLOBALS['mf_php_errors'] ? "\n    " . implode("\n    ", array_unique($GLOBALS['mf_php_errors'])) : ''));
ok(error_reporting() === E_ALL, 'error_reporting は E_ALL');

// ================================================================ 結果
$fail = $GLOBALS['mf_fail'];
printf("\n%d 件成功、%d 件失敗\n", $GLOBALS['mf_pass'], count($fail));
foreach ($fail as $f) {
    echo "  ✗ {$f}\n";
}
exit($fail === [] ? 0 : 1);

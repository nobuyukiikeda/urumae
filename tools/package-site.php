<?php
// 使い方: php tools/package-site.php [slug] [--out=フォルダ] [--zip] [--force]
// 売却用に、そのサイトだけで動くフォルダを作る（既定: dist/<slug>/。dist/ は git・デプロイの対象外）。
//   入れるもの：.htaccess、core/、vendor/、tools/、deploy/（スクリプトと設定の見本）、docs/THIRD_PARTY.md、
//              sites/.htaccess、sites/<slug>/（cache/ は .htaccess と .gitkeep だけ）、README.md（このサイト用に生成）
//   入れないもの：ほかのサイト、sites/_template、tests/、prompts/、.claude/、git の管理外のファイル（deploy の設定・ログ・控えなど）
// 最後に中身を調べ、ほかのサイトの slug（sites/<slug> の形）やドメインが含まれていれば終了コード 1。
// --zip：フォルダに加えて <フォルダ>.zip も作る。--force：出力先が前回このツールで作ったフォルダなら作り直す。
declare(strict_types=1);
require dirname(__DIR__) . '/core/php_check.php';
require __DIR__ . '/_cli.php';

use MF\Sites;

const MF_PACKAGE_MARK = '.mf-package';

[$pos, $opt] = mf_args($argv);
$usage = 'php tools/package-site.php [slug] [--out=フォルダ] [--zip] [--force]';
$site = mf_site($pos[0] ?? null, $usage, true);
$slug = $site->slug;
$out = is_string($opt['out'] ?? null) && $opt['out'] !== '' ? $opt['out'] : MF_ROOT . '/dist/' . $slug;
$out = rtrim(str_replace('\\', '/', $out), '/');

// ---- 出力先 ----
$rrmdir = static function (string $d) use (&$rrmdir): void {
    foreach (scandir($d) ?: [] as $f) {
        if ($f !== '.' && $f !== '..') {
            is_dir("$d/$f") && !is_link("$d/$f") ? $rrmdir("$d/$f") : unlink("$d/$f");
        }
    }
    rmdir($d);
};
$root = str_replace('\\', '/', MF_ROOT);
if ($out === $root || str_starts_with($root . '/', $out . '/')) {
    mf_fail("出力先にリポジトリ（またはその親）は指定できません: {$out}");
}
if (str_starts_with($out . '/', $root . '/') && !str_starts_with($out . '/', $root . '/dist/')) {
    mf_fail("リポジトリの中に出力するときは dist/ の下にしてください（コピー元と重ならないように）: {$out}");
}
if (file_exists($out)) {
    if (!isset($opt['force'])) {
        mf_fail("出力先が既にあります: {$out}\n作り直すときは --force を付けてください");
    }
    // 取り違えて別のフォルダを消さないよう、このツールが作ったフォルダ（印のファイルがある）だけを消す
    if (!is_file($out . '/' . MF_PACKAGE_MARK)) {
        mf_fail("このツールで作ったフォルダではないため、消しません: {$out}");
    }
    $rrmdir($out);
}

// ---- コピー ----
/** 入れないファイル（.gitignore と同じ考え方） */
$skip = static function (string $name): bool {
    return in_array($name, ['.DS_Store', 'Thumbs.db', 'desktop.ini', 'ehthumbs.db', Sites::STATE_FILE], true)
        || (bool)preg_match('/(\.tmp|\.bak|\.swp|\.swo|~)$/u', $name);
};
$count = 0;
$copyFile = static function (string $from, string $to) use (&$count): void {
    if (!is_dir(dirname($to)) && !mkdir(dirname($to), 0755, true)) {
        mf_fail('フォルダを作れません: ' . dirname($to));
    }
    if (!copy($from, $to)) {
        mf_fail("コピーできません: {$from}");
    }
    $count++;
};
$copyDir = static function (string $from, string $to, ?callable $filter = null) use (&$copyDir, $copyFile, $skip): void {
    foreach (scandir($from) ?: [] as $f) {
        if ($f === '.' || $f === '..' || $skip($f) || ($filter !== null && !$filter("$from/$f"))) {
            continue;
        }
        is_dir("$from/$f") ? $copyDir("$from/$f", "$to/$f", $filter) : $copyFile("$from/$f", "$to/$f");
    }
};

if (!mkdir($out, 0755, true)) {
    mf_fail("フォルダを作れません: {$out}");
}
file_put_contents($out . '/' . MF_PACKAGE_MARK, "{$slug}\n");
foreach (['.htaccess', '.gitattributes', '.gitignore'] as $f) {
    if (is_file("{$root}/{$f}")) {
        $copyFile("{$root}/{$f}", "{$out}/{$f}");
    }
}
$copyDir("{$root}/core", "{$out}/core");
$copyDir("{$root}/vendor", "{$out}/vendor");
// new-site（sites/_template が要る）と package-site（複数サイト用）は入れない
$copyDir("{$root}/tools", "{$out}/tools", static fn(string $p): bool => !in_array(basename($p), ['new-site.php', 'package-site.php'], true));
foreach (['deploy.bat', 'deploy-preview.bat', 'deploy.php', 'winscp-sync.txt', 'deploy.example.conf'] as $f) {
    $copyFile("{$root}/deploy/{$f}", "{$out}/deploy/{$f}");
}
foreach (['.htaccess', 'THIRD_PARTY.md'] as $f) {
    $copyFile("{$root}/docs/{$f}", "{$out}/docs/{$f}");
}
$copyFile("{$root}/sites/.htaccess", "{$out}/sites/.htaccess");
$siteSrc = str_replace('\\', '/', $site->dir);
$copyDir($siteSrc, "{$out}/sites/{$slug}", static function (string $p) use ($siteSrc): bool {
    // cache/ の中身は生成物（build-index で作り直す）。.htaccess と .gitkeep だけ入れる
    $p = str_replace('\\', '/', $p);
    return !str_starts_with($p, $siteSrc . '/cache/') || in_array(basename($p), ['.htaccess', '.gitkeep'], true);
});
file_put_contents("{$out}/README.md", mf_package_readme($site));
$count++;

// ---- 確認：ほかのサイトの slug・ドメインが含まれていないこと ----
$others = array_values(array_filter(Sites::slugs(MF_ROOT), static fn($s) => $s !== $slug));
$domains = array_diff_key(Sites::domains(MF_ROOT), [$slug => true]);
$ownHost = preg_replace('/^www\./u', '', strtolower($site->host())) ?? '';
$problems = [];
$it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($out, FilesystemIterator::SKIP_DOTS));
foreach ($it as $f) {
    /** @var SplFileInfo $f */
    $rel = ltrim(substr(str_replace('\\', '/', $f->getPathname()), strlen($out)), '/');
    if (str_starts_with($rel, 'vendor/')) {
        continue; // 外部ライブラリ
    }
    if (preg_match('#^sites/([^/]+)/#u', $rel, $m) && $m[1] !== $slug) {
        $problems[] = "ほかのサイトのファイル: {$rel}";
        continue;
    }
    $text = $f->isFile() ? (string)file_get_contents($f->getPathname()) : '';
    foreach ($others as $o) {
        if (preg_match('#sites/' . preg_quote($o, '#') . '(?![a-z0-9-])#u', $text)) {
            $problems[] = "ほかのサイト（{$o}）のパス: {$rel}";
        }
    }
    foreach ($domains as $o => $host) {
        if ($host !== $ownHost && preg_match('#(?<![a-z0-9.-])' . preg_quote($host, '#') . '(?![a-z0-9-])#iu', $text)) {
            $problems[] = "ほかのサイト（{$o}）のドメイン {$host}: {$rel}";
        }
    }
}

echo "作成しました: {$out}（{$count} ファイル）\n";
if (isset($opt['zip'])) {
    if (!class_exists(ZipArchive::class)) {
        mf_fail('zip 拡張が無いため、zip は作れません（フォルダはできています）');
    }
    $zipFile = $out . '.zip';
    if (is_file($zipFile)) {
        if (!isset($opt['force'])) {
            mf_fail("zip が既にあります: {$zipFile}\n作り直すときは --force を付けてください");
        }
        unlink($zipFile);
    }
    $zip = new ZipArchive();
    if ($zip->open($zipFile, ZipArchive::CREATE) !== true) {
        mf_fail("zip を作れません: {$zipFile}");
    }
    $it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($out, FilesystemIterator::SKIP_DOTS));
    foreach ($it as $f) {
        /** @var SplFileInfo $f */
        $rel = ltrim(substr(str_replace('\\', '/', $f->getPathname()), strlen($out)), '/');
        if ($f->isFile() && $rel !== MF_PACKAGE_MARK) {
            $zip->addFile($f->getPathname(), $slug . '/' . $rel);
        }
    }
    $zip->close();
    echo "zip を作成しました: {$zipFile}\n";
}
if ($problems !== []) {
    fwrite(STDERR, "\n【要確認】ほかのサイトの情報が含まれています（売却先に渡す前に直してください）\n  " . implode("\n  ", array_unique($problems)) . "\n");
    exit(1);
}
echo "確認：ほかのサイトの slug・ドメインは含まれていません\n";
echo "次に、中の README.md の手順で動くことを確かめてください（php tools/build-index.php → php -S …）\n";
exit(0);

/** 切り出したサイト用の README */
function mf_package_readme(MF\Site $site): string
{
    $slug = $site->slug;
    $name = $site->name();
    $domain = $site->str('domain') !== '' ? $site->host() : '（site.yml の domain）';
    $date = date('Y-m-d');
    return <<<MD
# {$name}

{$name}（{$domain}）のサイト一式です。{$date} に切り出しました。
WordPress などの CMS やデータベースは使っていません。記事は Markdown ファイル、設定は YAML ファイルで、PHP だけで動きます。

## 中身

```
README.md                   このファイル
.htaccess                   全体を Web から見えないようにする（sites/{$slug}/public だけを公開する）
core/                       表示のエンジン（ルーティング、記事の読み込み、公開判定、テンプレート）
vendor/                     ライブラリ（Markdown 変換と YAML。ライセンスは docs/THIRD_PARTY.md）
tools/                      コマンドラインのツール（記事の検証・予約・集計・書き出しなど）
deploy/                     さくらのレンタルサーバへのアップロード（Windows ＋ WinSCP）
sites/{$slug}/
  site.yml                  サイトの設定（サイト名、ドメイン、カテゴリ、広告、計測など）
  keywords.yml、ideas.yml   キーワードと記事ネタのストック
  content/posts/YYYY/*.md   記事（front matter に title・status・published_at など）
  content/pages/*.md        固定ページ（運営者情報、プライバシーポリシー、免責事項、お問い合わせ）
  content/tools/*.php       ツールページ
  public/                   ドキュメントルート（index.php・.htaccess・ads.txt・assets/）
  state/live.json           一度公開した記事の記録（消さない）
  cache/                    index.json（tools/build-index.php で作る）
```

## 必要なもの

- PHP 8.3 以上（拡張：mbstring。check-links を使うなら curl）
- composer は不要です（vendor/ に同梱しています）

## ローカルで動かす

このフォルダ（README.md がある場所）で、次のコマンドを実行します。

```
php tools/build-index.php
php -S localhost:8080 -t sites/{$slug}/public sites/{$slug}/public/index.php
```

ブラウザで http://localhost:8080/ を開きます。サイトは1つだけなので、ツールの slug は省略できます（`php tools/validate.php` など）。
下書き（draft）や予約中の記事は、`http://localhost:8080/posts/<記事のslug>/?preview=<site.yml の preview_token>` で確認できます。

## 記事の公開のしくみ

- 記事が表示されるのは、`status: published` かつ `published_at` が現在時刻以前で、検証（validate）のエラーがないときだけです
- 公開してよいかの判定はローカルで行い、結果（`sites/{$slug}/cache/index.json`、`sites/{$slug}/state/live.json`）をアップロードします。サーバーでは判定し直しません
- **アップロードの前に、必ず `php tools/build-index.php` を実行してください**（index.json が無いと、本番は 503 を返します）

| コマンド | 内容 |
|---|---|
| `php tools/validate.php` | 記事のエラーと警告を出す |
| `php tools/build-index.php` | index.json を作り直し、live.json を更新する（アップロード前に必ず実行） |
| `php tools/schedule.php --start=YYYY-MM-DD --time=08:00 --dry-run` | 合格した draft に公開日を割り振る（--dry-run を外すと書き込む） |
| `php tools/stats.php` | 公開済み・予約済み・draft の本数、月別・カテゴリ別の集計 |
| `php tools/list-posts.php` | 記事の一覧 |
| `php tools/check-links.php` | 外部リンクの確認 |
| `php tools/export-wxr.php --out=export.xml` | WordPress の WXR 形式で書き出す |
| `php tools/redirect-map.php <新ドメイン>` | ドメインや CMS を移すときの 301 リダイレクトを .htaccess 形式で出す |

## デプロイ（さくらのレンタルサーバ）

### 初回の設定

1. コントロールパネルで PHP のバージョンを 8.3 以上にする
2. 「ドメイン/SSL」で {$domain} を追加し、無料 SSL（Let's Encrypt）を設定する
3. このフォルダ全体を `/home/アカウント名/www/<フォルダ名>/` に置く（例：`/home/アカウント名/www/{$slug}`）
4. {$domain} の『Web公開フォルダー』を `/<フォルダ名>/sites/{$slug}/public` にする（先頭に / を付ける）
   - 公開フォルダは www の下にしか置けないため、それ以外のフォルダは .htaccess（`Require all denied`）で Web から見えないようにしています。
     .htaccess は消したり書き換えたりしないでください
5. https://{$domain}/ が表示されること、https://{$domain}/site.yml などが表示されない（403・404）ことを確かめる

### deploy.bat でのアップロード（Windows）

1. WinSCP をインストールし、サーバーへの SFTP 接続をセッションとして保存する（パスワードや鍵はセッション側に保存）
2. `deploy/deploy.example.conf` を `deploy/deploy.local.conf` にコピーし、WINSCP（WinSCP.com の場所）、SESSION（セッション名）、
   REMOTE_ROOT（上の 3 のフォルダ。例：`/home/アカウント名/www/{$slug}`）、INITIAL_URL を書く
3. `deploy\\deploy-preview.bat` で差分を確認する（サーバーは変更しません）
4. `deploy\\deploy.bat` を実行する。build-index → validate --deploy → WinSCP で同期 → 控えの更新 → 本番の確認（smoke-test）の順に動きます
   - 同期は一方向で、サーバーにだけあるファイルは削除します（.well-known/ と google*.html は残します）。REMOTE_ROOT は、このサイト専用のフォルダにしてください

### ほかのサーバー（Apache 2.4）

- ドキュメントルートを `sites/{$slug}/public` に向け、.htaccess が効くようにします（`AllowOverride All`、mod_rewrite）
- このフォルダのほかの場所は、ドキュメントルートの外に置くか、.htaccess で拒否したままにします
- アップロードは FTP・SFTP などでフォルダごと送ります。送る前に `php tools/build-index.php` を実行してください

## 引き継ぎのときに確認すること

- `sites/{$slug}/site.yml` の operator（運営者情報）、analytics（GA4・Search Console）、ads（AdSense）を新しい運営者のものに書き換える
- 中立性をうたう表現（tagline、運営者情報、neutrality_rules に基づく記述）は、運営者が事業者になるなら見直す
- `preview_token` を新しいランダムな文字列に変える
MD;
}

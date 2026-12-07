<?php
// デプロイ本体。deploy\deploy.bat（ダブルクリック）から呼ぶ。直接実行するなら:
//   php deploy/deploy.php [-preview] [-confirm] [--config=ファイル] [--site=<slug>]
//
// 次の順に実行する。どこかで失敗したら、そこで止まる。
//   1. 全サイトの php tools/build-index.php <slug>（必ず実行する。省略するオプションは作らない）
//   2. 全サイトの php tools/validate.php <slug> --deploy（1サイトでも終了コード 1 ならアップロードしない）
//   3. WinSCP で同期（deploy/winscp-sync.txt）
//   4. 成功したら php tools/mark-deployed.php（index.json の控えと deploy/last-deploy.txt を更新）
//   5. 全サイトの php tools/smoke-test.php（本番の URL に実際にアクセスして確認）。失敗したら大きく警告し、終了コード 2
// -preview：1・2 と、前回のデプロイからの変更ファイル・WinSCP の差分の表示だけを行う（同期も mark-deployed もしない）
// -confirm：同期の前に y の入力を求める（既定では確認せずに同期する。-yes は以前の名残で、指定しても何もしない）
declare(strict_types=1);
require dirname(__DIR__) . '/core/php_check.php';
require dirname(__DIR__) . '/tools/_cli.php';

$preview = false;
$confirm = false;
$opt = [];
foreach (array_slice($argv, 1) as $a) {
    $l = strtolower($a);
    if ($l === '-preview' || $l === '--preview' || $l === '/preview') {
        $preview = true;
    } elseif ($l === '-confirm' || $l === '--confirm') {
        $confirm = true;
    } elseif ($l === '-yes' || $l === '--yes') {
        // 以前は確認を省くオプションだった。今は既定で省くので何もしない
    } elseif (preg_match('/^--([a-z-]+)=(.*)$/su', $a, $m)) {
        $opt[$m[1]] = $m[2];
    } else {
        mf_fail("不明な引数です: {$a}\n使い方: deploy.bat [-preview] [-confirm]");
    }
}

/** 子プロセスを実行し、出力はそのまま画面に出す。終了コードを返す */
function mf_run(array $cmd): int
{
    $p = proc_open($cmd, [0 => STDIN, 1 => STDOUT, 2 => STDERR], $pipes, MF_ROOT);
    if (!is_resource($p)) {
        return 255;
    }
    return proc_close($p);
}

function mf_step(string $title): void
{
    echo "\n==== {$title} ====\n";
}

// ---- 設定 ----
$configFile = $opt['config'] ?? MF_ROOT . '/deploy/deploy.local.conf';
if (!is_file($configFile)) {
    mf_fail("設定ファイルがありません: {$configFile}\n"
        . "deploy/deploy.example.conf を deploy/deploy.local.conf にコピーして、WinSCP のセッション名とサーバーのフォルダを書いてください。");
}
$conf = parse_ini_file($configFile, false, INI_SCANNER_RAW);
if ($conf === false) {
    mf_fail("設定ファイルを読めません: {$configFile}");
}
$winscp = trim((string)($conf['WINSCP'] ?? 'C:\Program Files (x86)\WinSCP\WinSCP.com'), " \"'");
$session = trim((string)($conf['SESSION'] ?? ''), " \"'");
$remote = rtrim(trim((string)($conf['REMOTE_ROOT'] ?? ''), " \"'"), '/');
$initialUrl = rtrim(trim((string)($conf['INITIAL_URL'] ?? ''), " \"'"), '/');
if ($session === '') {
    mf_fail('設定ファイルの SESSION（WinSCP に保存したセッション名）が空です');
}
// 同期は -delete 付き。間違ったフォルダを指定すると、そこにある他のファイルを消してしまうため厳しめに確かめる
if (!preg_match('#^/home/[a-z0-9_.-]+/www(/[A-Za-z0-9_.-]+)+$#u', $remote) || preg_match('#/\.\.?(/|$)#u', $remote)) {
    mf_fail("REMOTE_ROOT が正しくありません: {$remote}\n"
        . "例: /home/アカウント名/www/media-factory（www の直下ではなく、このキット専用のフォルダを指定してください）");
}
if (!is_file($winscp)) {
    mf_fail("WinSCP.com が見つかりません: {$winscp}\n設定ファイルの WINSCP に WinSCP.com の場所を書いてください。");
}

// ---- 対象サイト ----
$sites = [];
foreach (glob(MF_ROOT . '/sites/*/site.yml') ?: [] as $yml) {
    $slug = basename(dirname($yml));
    if ($slug !== '_template') {
        $sites[] = $slug;
    }
}
if (isset($opt['site'])) {
    $sites = array_values(array_intersect($sites, explode(',', $opt['site'])));
}
if ($sites === []) {
    mf_fail('対象のサイトがありません（sites/<slug>/site.yml）');
}
echo ($preview ? '【プレビュー】' : '') . '対象のサイト: ' . implode(', ', $sites) . "\n";

// ---- 1. build-index（必ず実行）----
mf_step('1. index.json と state/live.json を作り直す（build-index）');
foreach ($sites as $slug) {
    if (mf_run([PHP_BINARY, 'tools/build-index.php', $slug]) !== 0) {
        mf_fail("\n【中止】{$slug} の build-index に失敗しました。アップロードしません。");
    }
}

// ---- 2. validate --deploy ----
mf_step('2. アップロードしてよいかの確認（validate --deploy）');
$ng = [];
foreach ($sites as $slug) {
    echo "\n";
    if (mf_run([PHP_BINARY, 'tools/validate.php', $slug, '--deploy']) !== 0) {
        $ng[] = $slug;
    }
}
if ($ng !== []) {
    mf_fail("\n【中止】次のサイトで、アップロードを止める理由があります: " . implode(', ', $ng)
        . "\n上の「アップロードを止めます」の一覧を直してから、もう一度実行してください。");
}

// ---- live.json の変更（git へのコミットを案内）----
$gitNote = '';
$out = [];
exec('git -C ' . escapeshellarg(MF_ROOT) . ' status --porcelain -- sites 2>&1', $out, $code);
if ($code === 0) {
    $changed = array_values(array_filter($out, static fn($l) => str_contains($l, 'state/live.json')));
    if ($changed !== []) {
        $gitNote = "state/live.json が更新されています。公開済みの記録なので git にコミットしてください:\n  " . implode("\n  ", $changed) . "\n";
    }
}

// ---- 3. 同期 ----
if ($preview) {
    mf_step('3. 前回のデプロイからの変更ファイル（changed-files）');
    mf_run([PHP_BINARY, 'tools/changed-files.php']);
    mf_step('4. WinSCP の差分（プレビュー。サーバーは変更しません）');
} else {
    mf_step('3. WinSCP で同期');
    echo "接続先: セッション「{$session}」の {$remote}\n";
    echo "サーバーのファイルを、このフォルダの内容に合わせます（サーバーにだけあるファイルは削除されます）。\n";
    if ($confirm) {
        echo '続けるには y を入力して Enter（中止は Enter だけ）: ';
        $answer = strtolower(trim((string)fgets(STDIN)));
        if ($answer !== 'y') {
            mf_fail('中止しました。サーバーは変更していません。');
        }
    }
}
$cmd = str_ends_with(strtolower($winscp), '.php') ? [PHP_BINARY, $winscp] : [$winscp]; // .php はテスト用の代役
array_push($cmd, '/log=' . MF_ROOT . DIRECTORY_SEPARATOR . 'deploy' . DIRECTORY_SEPARATOR . 'winscp.log',
    '/script=' . MF_ROOT . DIRECTORY_SEPARATOR . 'deploy' . DIRECTORY_SEPARATOR . 'winscp-sync.txt',
    '/parameter', '//', $session, MF_ROOT, $remote, $preview ? '-preview' : '-criteria=time');
$rc = mf_run($cmd);
if ($rc !== 0) {
    mf_fail("\n【失敗】WinSCP が終了コード {$rc} で終わりました。deploy/winscp.log を確認してください。"
        . ($preview ? '' : "\n控え（mark-deployed）は更新していません。"));
}
if ($preview) {
    echo "\nプレビューが終わりました（サーバーは変更していません）。問題なければ deploy.bat を実行してください。\n";
    echo $gitNote;
    exit(0);
}

// ---- 4. 控えの更新 ----
mf_step('4. 控えの更新（mark-deployed）');
if (mf_run(array_merge([PHP_BINARY, 'tools/mark-deployed.php'], $sites)) !== 0) {
    mf_fail('【注意】アップロードは成功しましたが、控えの更新に失敗しました。php tools/mark-deployed.php --all を実行してください。');
}
// ---- 5. 本番の確認 ----
mf_step('5. 本番の確認（smoke-test）');
$smokeNg = [];
foreach ($sites as $slug) {
    $args = [PHP_BINARY, 'tools/smoke-test.php', $slug];
    if ($initialUrl !== '') {
        $args[] = '--initial-url=' . $initialUrl;
    }
    echo "\n";
    if (mf_run($args) !== 0) {
        $smokeNg[] = $slug;
    }
}
if ($smokeNg !== []) {
    $bar = str_repeat('!', 64);
    fwrite(STDERR, "\n{$bar}\n!!\n!!  【警告】アップロードは終わりましたが、本番の確認（smoke-test）で失敗があります\n"
        . '!!  対象: ' . implode(', ', $smokeNg) . "\n"
        . "!!  上の [NG] の行を確認してください。表示されない・中身が見えている などの可能性があります\n"
        . "!!  直したら deploy.bat をもう一度実行するか、php tools/smoke-test.php <slug> で確かめ直してください\n!!\n{$bar}\n");
    echo $gitNote;
    exit(2);
}
if ($initialUrl === '') {
    echo "\n（deploy.local.conf の INITIAL_URL が未設定のため、初期ドメイン経由の確認はしていません）\n";
}
echo "\nデプロイが終わりました。本番の確認もすべて通りました。\n" . $gitNote;
exit(0);

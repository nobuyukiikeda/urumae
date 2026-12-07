# デプロイ手順書（さくらのレンタルサーバ ＋ WinSCP）

作業する PC は Windows、サーバーは さくらのレンタルサーバ スタンダード以上です。
コントロールパネルの手順は、さくらの公式マニュアル（help.sakura.ad.jp、2026年12月に確認）に合わせています。
画面の名前は変わることがあるので、見つからないときは各節の「公式」のページを開いてください。

全体の流れ：

1. コントロールパネルで、ドメイン・公開フォルダ・SSL・PHP・SSH を設定する（1章）
2. WinSCP で接続できるようにし、`deploy/deploy.local.conf` を作る（2章）
3. サンプル記事を消してから、`deploy\deploy-preview.bat` → `deploy\deploy.bat` でアップロードする（3章）
4. deploy.bat が自動で実行する smoke-test の結果と、目で見る項目を確認する（4章）。初日に Search Console と GA4 も設定する（5章）

---

## 1. さくらのコントロールパネルでの作業

### 1-1. サーバー上の置き場所（最初に決める）

さくらでは、ドメインの公開フォルダ（ドキュメントルート）を **`/home/アカウント名/www/` の下にしか指定できません**
（公式：<https://help.sakura.ad.jp/domain/2149/>）。そこで、このキット全体を www の下の専用フォルダに置き、
各サイトの `public` フォルダだけを公開フォルダにします。

```
/home/アカウント名/www/media-factory/          ← このキット全体（REMOTE_ROOT）
├─ core/  tools/  vendor/                       ← Web からは見えない（.htaccess で拒否）
└─ sites/
   ├─ kikinzoku/
   │  ├─ public/        ← kin-urumae.com の公開フォルダ（/media-factory/sites/kikinzoku/public）
   │  ├─ site.yml  content/  cache/  state/     ← Web からは見えない
   └─ 2つ目のサイト/public/  ← そのサイトの独自ドメインの公開フォルダ
```

注意：www の下にあるので、**初期ドメイン（`アカウント名.sakura.ne.jp`）からは `core/` や `site.yml` の URL を作れてしまいます**。
キットのルート、`core/`、`vendor/`、`tools/`、`sites/`、各サイトの `content/`・`cache/`・`state/` に置いた `.htaccess`（`Require all denied`）で拒否しています。
この拒否は下のフォルダにも継承されるので、各サイトの `public/.htaccess` だけは `Require all granted` で明示的に許可しています。

また、初期ドメイン経由で公開フォルダを開いた場合（`https://アカウント名.sakura.ne.jp/media-factory/sites/kikinzoku/public/...`）や、
`www.` 付きなど site.yml の `domain` と違うホスト名で来たアクセスは、`https://<domain>` の同じパスへ 301 で転送します
（`public/.htaccess` と `core/App.php` の `canonicalRedirect()`。開発モードでは転送しません）。同じ内容が別の URL で見えるのを防ぐためです。

どちらも、アップロード後に deploy.bat が実行する smoke-test（4章）で自動的に確かめます。

### 1-2. ドメインの追加と公開フォルダの設定

**独自ドメイン（kikinzoku 用の kin-urumae.com など）**

全サイトを独自ドメインにします（共通ドメインのサブドメインは使いません。サイト単位で売却・移管できるようにするため）。サイトを増やすたびに、次の手順でドメインを追加します。

1. 「ドメイン/SSL」→『ドメイン/SSL』→『ドメイン新規追加』
2. さくらで取得したドメインなら「さくらインターネットで取得の独自ドメインを使う」で選んで『追加』
   （他社で取得したドメインは、同じ画面の他社ドメインの項目から追加し、ドメイン側の DNS をさくらに向けます）
3. 反映まで数時間かかることがあります
4. さくらのサブドメイン（〜.sakura.ne.jp など）は無料 SSL の対象外なので使いません

**公開フォルダ（ドキュメントルート）の設定**（公式：<https://help.sakura.ad.jp/domain/2149/>）

1. 先にフォルダを作る：3章の初回アップロードで `/home/アカウント名/www/media-factory/` ができます。
   アップロード前に設定したい場合は、ファイルマネージャーの『フォルダ作成』か WinSCP で作っておきます
2. 「ドメイン/SSL」→ 対象ドメインの『設定』→『基本設定』
3. 「ドメイン利用設定」で『マルチドメインとして利用する』にチェック
4. 『Web公開フォルダー』に **先頭に / を付けて** 入力し、『保存する』
   - kin-urumae.com → `/media-factory/sites/kikinzoku/public`
   - 2つ目以降のサイト → `/media-factory/sites/<slug>/public`
   - 大文字・小文字も一致させます

### 1-3. 無料 SSL と https への統一

1. 「ドメイン/SSL」→ 対象ドメインの『設定』→『SSL設定』→『登録設定を始める』
2. 「Let's Encrypt (無料SSL)」の『利用する』→ 利用ポリシーに同意して『無料SSL証明書登録』
3. 発行まで数十分〜数時間。完了のメールが届きます（公式：<https://help.sakura.ad.jp/rs/2153/>）
   - 独自ドメインと、そのサブドメインが対象です。ドメインの A レコードがさくらを向いている必要があります

**http → https のリダイレクト**は、各サイトの `public/.htaccess` に入れてあります（301）。

さくらのレンタルサーバは前段にプロキシがあり、https のアクセスもサーバーには http で届きます。そのため `%{HTTPS}` や
PHP の `$_SERVER['HTTPS']` では https かどうかを判定できません（`%{HTTPS} off` だけで判定すると、https でも転送してループします）。
そこで、プロキシ経由（https）のときに付く **`X-Sakura-Forwarded-For` ヘッダーが無いときだけ** 転送します。

```apache
RewriteCond %{HTTP:X-Sakura-Forwarded-For} ^$
RewriteCond %{HTTPS} !=on
RewriteRule ^ https://%{HTTP_HOST}%{REQUEST_URI} [R=301,L]
```

- canonical、OGP、sitemap、RSS、JSON-LD の URL は、リクエストからは判定せず、site.yml の `domain` から常に `https://` で組み立てます
- **証明書が有効になってから**アップロードしてください。先にアップロードすると、https に飛ばされて表示できません
- さくらのマニュアルは、環境変数 `X_SAKURA_FORWARDED_FOR` を使う書き方を非推奨としています。上の書き方はリクエストのヘッダーを見るものですが、
  サーバーの OS の更新などで動きが変わる可能性はあります。**毎回のデプロイ後に smoke-test が「http → https の 301 が1回だけ」を確かめる**ので、
  失敗したらこの3行を見直してください

**さくらのコントロールパネルで .htaccess を書き換える機能（常時SSL化、HTTPS転送設定 など）は使いません。.htaccess は git で管理します。**
コントロールパネルが .htaccess を書き換えると、次の deploy.bat でローカルの内容に戻され、設定が二重になったり消えたりするためです。

### 1-4. PHP のバージョン（8.3 以上）

このキットは **PHP 8.3 以上** が必要です。8.3 未満のままだと、サイトを開いたときに
「media-factory は PHP 8.3 以上が必要です（現在の PHP: 8.x.x）。サーバーのコントロールパネルで PHP 8.3 以上を選んでください。」
と表示されて止まります（`core/php_check.php`）。

**Web の PHP を変える**（公式：<https://help.sakura.ad.jp/rs/2241/>）

1. 「スクリプト設定」→『言語バージョン設定』
2. 「PHPのバージョン」で **8.3 以上** を選び、『保存する』
3. 画面の「現在のバージョン」が選んだバージョンに変わったら完了です

**Web 側のバージョンを確かめる**（CLI と Web でバージョンが違うことがあるため、両方確かめます）

1. 確認用のファイルを一時的に置きます。WinSCP で `/home/アカウント名/www/media-factory/sites/kikinzoku/public/` に
   `v.php` という名前で、次の1行だけのファイルを作ります
   ```php
   <?php echo PHP_VERSION;
   ```
2. ブラウザで `https://kin-urumae.com/v.php` を開き、8.3 以上の数字が出ることを確かめる
3. **確かめたら、すぐに v.php を削除します**（次の deploy.bat でも、ローカルにないファイルとして削除されます）

**SSH（コマンドライン）の PHP を確かめる**

```
php -v
```

- `php -v` が 8.3 未満でも、Web 側が 8.3 以上ならサイトは動きます。このキットはサーバー上でツールを実行しない
  （公開判定は PC で行い、結果をアップロードする）ので、CLI の PHP は通常使いません
- サーバーでツールを試すことがあれば、`ls /usr/local/bin/ | grep php` で入っている PHP を調べ、8.3 以上のものを使います

### 1-5. SSH の有効化と接続情報

SSH・SFTP は **スタンダード以上** のプランで、初期アカウントで使えます（公式：<https://help.sakura.ad.jp/rs/2247/>）。

| 項目 | 値 |
|---|---|
| ホスト名 | 初期ドメイン（`アカウント名.sakura.ne.jp`） |
| ユーザー名 | アカウント名 |
| ポート | 22 |
| パスワード | サーバーパスワード（鍵認証を使う場合は 2章） |

SSH で接続できない場合は、コントロールパネルで SSH の利用設定がオフになっていないか確認してください。

### 1-6. 本番モードの確認

サーバーには環境変数 `MF_ENV` を**設定しません**。未設定なら本番モードです（index.json を作り直さず、無ければ 503 を返す）。
`.htaccess` に `SetEnv MF_ENV development` などを書かないでください。

---

## 2. WinSCP の設定

### 2-1. 鍵を作る（PuTTYgen）

パスワードより安全なので、鍵認証をおすすめします。

1. WinSCP をインストールすると、PuTTYgen も一緒に入ります（WinSCP の「ツール」→「PuTTYgen を実行」からも開けます）
2. 「Type of key to generate」で **EdDSA（Ed25519）** を選び、『Generate』を押してマウスを動かす
3. 「Key passphrase」にパスフレーズを入れる（空にしない）
4. 『Save private key』で秘密鍵（.ppk）を保存する。**保存先はこのキットのフォルダの外**にする（例：`C:\Users\あなた\.ssh\sakura.ppk`）
5. 画面上部の「Public key for pasting into OpenSSH authorized_keys file」の文字列をすべてコピーする

### 2-2. 公開鍵をさくらに登録する（公式：<https://help.sakura.ad.jp/rs/2804/>）

1. コントロールパネル「サーバー情報」→［SSH公開鍵］→［新規追加］
2. 「作成済みの公開鍵を登録」を選び、2-1 でコピーした文字列を貼り付けて登録
   - さくらでは、パスワード認証を止めることはできません（鍵とパスワードの両方が使えます）

### 2-3. セッションを保存する

1. WinSCP を起動 →「新しいサイト」
2. 転送プロトコル：**SFTP**、ホスト名：`アカウント名.sakura.ne.jp`、ポート：22、ユーザー名：アカウント名
3. 『設定』→「SSH」→「認証」→「秘密鍵」に 2-1 の .ppk を指定
4. 『保存』でセッション名を付ける（例：`sakura-media`）。**パスワードは保存しない**
5. 『ログイン』で接続できることを確かめる（初回はホスト鍵の確認が出るので『はい』）

WinSCP のセッションは、通常 Windows のレジストリに保存されます（リポジトリには入りません）。
WinSCP.ini にエクスポートした場合や、.ppk・鍵のファイルは**このキットのフォルダに置かないでください**
（念のため `.gitignore` で `*.ini`、`*.ppk`、`*.key`、`id_rsa*`、`id_ed25519*`、`deploy/*.local.*` を除外しています）。

### 2-4. deploy.bat の設定ファイルを作る

`deploy/deploy.example.conf` を `deploy/deploy.local.conf` という名前でコピーし、書き換えます（git には入りません）。

```ini
WINSCP = "C:\Program Files (x86)\WinSCP\WinSCP.com"   ; WinSCP.exe ではなく WinSCP.com
SESSION = "sakura-media"                              ; 2-3 で付けたセッション名
REMOTE_ROOT = "/home/アカウント名/www/media-factory"   ; 1-1 で決めた置き場所
INITIAL_URL = "https://アカウント名.sakura.ne.jp/media-factory"  ; 初期ドメインで REMOTE_ROOT を開く URL（smoke-test 用）
```

- `INITIAL_URL` を書くと、smoke-test が初期ドメイン経由で `core/` や `site.yml` が見えないこと、本来のドメインへ転送されることも確かめます
  （書かないと、その項目は「確かめていない」として飛ばします）

- `REMOTE_ROOT` には **www の直下そのものは指定できません**（同期はサーバーにだけあるファイルを削除するため、
  ほかのファイルを消さないよう、deploy.php が `/home/アカウント名/www/フォルダ名` の形かを確かめます）
- PC に PHP 8.3 以上が入っていて、コマンドプロンプトで `php -v` が動くことも確かめておきます

---

## 3. アップロード

### 3-1. 初回のアップロードの前に：サンプル記事を削除する

kikinzoku には、動作確認用のサンプル記事（slug が `sample-` で始まる）が入っています。本番には出しません。

1. 削除する記事と、サンプルへのリンクが残っている記事を確認する
   ```
   php tools/remove-samples.php kikinzoku --dry-run
   ```
2. 削除する（index.json と state/live.json も作り直されます）
   ```
   php tools/remove-samples.php kikinzoku
   ```
   サンプルへのリンクが残っていると一覧が出ます（終了コード 1）。リンクを直してください
3. 削除と state/live.json の変更を git にコミットする
   ```
   git add -A sites/kikinzoku
   git commit -m "サンプル記事を削除"
   ```

サンプル記事が status=published のままだと、`validate --deploy` がアップロードを止めます。

あわせて、site.yml の `domain`（本番のドメイン）と `analytics`（5章）も確認しておきます。

### 3-2. 初回のアップロード

1. 1-3 の無料 SSL が有効になっていることを確かめる
2. **`deploy\deploy-preview.bat` をダブルクリック**
   - build-index と validate --deploy を実行し、変更ファイルの一覧と WinSCP の差分を表示します。サーバーは変更しません
   - 初回はすべてのファイルが「アップロード予定」として出ます
   - `REMOTE_ROOT` のフォルダがまだ無い場合は、WinSCP でサーバーに `media-factory` フォルダを作ってから実行します
3. 一覧に問題がなければ、**`deploy\deploy.bat` をダブルクリック**
   - 確認なしでそのまま同期します（毎回 y で確かめたいときは `deploy\deploy.bat -confirm` をコマンドプロンプトから実行）
4. 1-2 の公開フォルダを設定し、smoke-test（4章）を実行し直して、すべて [OK] になることを確かめる
   ```
   php tools/smoke-test.php kikinzoku --initial-url=https://アカウント名.sakura.ne.jp/media-factory
   ```

### 3-3. パーミッションの確認（初回のあと）

WinSCP の同期で、ファイルは 604、フォルダは 705 になるように設定しています（`-permissions=604`。フォルダには実行権が付きます）。
初回のあとに SSH で確かめ、違っていれば直します。

```sh
cd ~/www/media-factory
find . -type d ! -perm 705 | head      # 何も出なければ OK
find . -type f ! -perm 604 | head      # 何も出なければ OK
# 直すとき
find . -type d -exec chmod 705 {} +
find . -type f -exec chmod 604 {} +
```

### 3-4. 2回目以降（差分同期）

記事を足したり予約したりしたら、次の順に実行します。

1. （Claude Code で）`/deploy-prep` … 全サイトの build-index と validate --deploy、変更ファイルの一覧
2. `deploy\deploy-preview.bat` … 差分の確認（サーバーは変更しない）
3. `deploy\deploy.bat` … 本番に同期

deploy.bat が行うこと（中身は `deploy/deploy.php`）：

| 順 | 内容 | 失敗したとき |
|---|---|---|
| 1 | 全サイトの `php tools/build-index.php <slug>`（必ず実行） | 止まる |
| 2 | 全サイトの `php tools/validate.php <slug> --deploy` | 1サイトでも終了コード 1 なら、理由を表示して止まる |
| 3 | `winscp.com /script=deploy\winscp-sync.txt`（ローカル → サーバーの一方向。サーバーにだけあるファイルは削除） | 止まる。控えは更新しない |
| 4 | `php tools/mark-deployed.php`（index.json の控えを deploy/last-deployed/ に、日時を deploy/last-deploy.txt に） | 手で再実行するよう表示 |
| 5 | 全サイトの `php tools/smoke-test.php <slug>`（本番の URL に実際にアクセスして確認。4章） | 大きく警告を出し、終了コード 2 |

2 で止まるのは、次のどれかがあるときだけです。draft・予約中の記事のエラーは一覧に出るだけで、先に進みます。

- 公開中の記事のエラー
- 固定ページの slug の衝突
- index.json の生成に失敗した、または読めない
- 前回のデプロイ時は表示できたのに、今回ブロックされる記事
- status=published のサンプル記事（`sample-`）

WinSCP のログは `deploy/winscp.log` に残ります（git には入りません）。
build-index で `state/live.json` が更新されたら、最後に案内が出るので git にコミットしてください。

### 3-5. アップロードするもの・しないもの

| | 対象 |
|---|---|
| アップロードしない | `.git/`、`.gitignore`、`.gitattributes`、`.claude/`、`deploy/`（last-deployed/ を含む）、`docs/`、`prompts/`、`tests/`、`sites/_template/`、`ideas.yml`、`keywords.yml`、`cache/` の一時ファイル（`*.tmp`、`.gitkeep`）、OS やエディタのファイル |
| 必ずアップロードする | `sites/<slug>/cache/index.json` と `sites/<slug>/state/live.json`（公開判定の結果。サーバーでは判定し直さない。index.json が無いと記事が 503 になる） |
| そのほか | `core/`、`tools/`、`vendor/`、`sites/<slug>/`（site.yml、content/、public/ など） |

| 削除しない（サーバーにだけあるもの） | `.well-known/`（SSL 証明書の発行・更新）、`google*.html`（Search Console の確認用ファイル） |

除外のルールは `deploy/winscp-sync.txt` の `-filemask` にあります。除外したものは、アップロードも削除もしません。
cache/ に置くのは index.json（と .htaccess）だけの設計です。

---

## 4. 公開後の確認

### 4-1. smoke-test（自動）

deploy.bat は、同期と mark-deployed の後に、全サイトで smoke-test を自動で実行します。手で実行するときは：

```
php tools/smoke-test.php kikinzoku --initial-url=https://アカウント名.sakura.ne.jp/media-factory
```

本番の URL（site.yml の `domain`）に実際にリクエストを送り、次をすべて確かめます。結果は [OK] / [NG] / [--]（確かめていない）の一覧で出て、
1つでも [NG] があれば終了コード 1 です（deploy.bat では大きな警告になります）。

| 確かめること | 期待する結果 |
|---|---|
| https のトップ、記事、カテゴリ、タグ、検索、ツールページ、sitemap.xml、robots.txt | 200 |
| http のトップと記事 | https の同じ URL へ 301 が1回だけ（転送先が 200。ループしない） |
| 初期ドメイン経由の公開フォルダ（`/media-factory/sites/<slug>/public/…`） | 本来のドメインの同じパスへ 301 |
| `core/`、`vendor/`、`tools/`、`site.yml`、`state/live.json`、`cache/index.json`、`content/` の URL（初期ドメイン経由）、`/.htaccess` | 403 か 404 で、中身が返らない |
| 存在しない記事、予約中・ブロック中の記事、サンプル記事 | 404 |
| ads.mode が none のとき、トップと記事の HTML | `adsbygoogle` が含まれない |

使う記事・カテゴリ・タグは、ローカルの `cache/index.json`（アップロードしたもの）から選びます。

### 4-2. [NG] が出たときの、主な原因と直し方

[NG] の行には、確かめた URL と結果（`HTTP 500`、`HTTP 302 → …`、`接続できません` など）が出ます。上から順に直してください
（https や公開フォルダが直っていないと、後ろの項目もまとめて NG になります）。直したら smoke-test だけを実行し直せば確かめられます。

```
php tools/smoke-test.php kikinzoku --initial-url=https://アカウント名.sakura.ne.jp/media-factory
```

**どの項目でも「接続できません」**

| 主な原因 | 直し方 |
|---|---|
| ドメインの DNS がまだ浸透していない（ドメインを追加した直後） | 数時間〜1日待ってから実行し直す。ブラウザで `https://kin-urumae.com/` が開けるかも確かめる |
| SSL 証明書がまだ発行されていない（`SSL certificate problem` など） | 1-3 で証明書の状態が「発行済み」になるまで待つ |
| 手元の PHP に curl の証明書の設定がない（`unable to get local issuer certificate`） | `--cainfo=C:\path\to\cacert.pem` を付けて実行する（さくら側の問題ではない） |

**「トップ が 200」などのページの項目（https のページ）**

| 結果 | 主な原因 | 直し方 |
|---|---|---|
| `HTTP 404`（すべてのページ） | 公開フォルダが `/media-factory/sites/kikinzoku/public` になっていない | 1-2 の公開フォルダの設定を直す |
| `HTTP 403`（すべてのページ） | 公開フォルダが親の `.htaccess`（`Require all denied`）を継承している。`public/.htaccess` がアップロードされていない | `public/.htaccess` がサーバーにあるか WinSCP で確かめる。無ければ deploy.bat を実行し直す |
| `HTTP 500`（すべてのページ） | PHP のバージョンが 8.3 未満、または .htaccess に使えない書き方がある | 1-4 で PHP 8.3 以上にする。コントロールパネルのエラーログ（ログファイル）を見る |
| `HTTP 503`（すべてのページ） | サーバーに `sites/kikinzoku/cache/index.json` が無い（本番モードでは index.json を作らず 503 を返す） | deploy.bat を実行し直す（build-index で作った index.json がアップロードされる） |
| `HTTP 500`（記事など一部のページ） | `cache/index.json` が古い・壊れている、パーミッションが違う | deploy.bat を実行し直す（build-index からやり直す）。3-3 のパーミッションを確かめる |
| `HTTP 404`（記事・カテゴリ・タグ） | 手元の記事がアップロードされていない、または手元とサーバーの index.json が違う | deploy-preview.bat で差分を確かめ、deploy.bat を実行し直す |
| `HTTP 301 → https://kin-urumae.com/…`（https なのに転送される） | https 判定のヘッダー `X-Sakura-Forwarded-For` が届いていない | 下の「http → https」の項目を参照 |
| `HTTP 301 → https://kin-urumae.com/…`（パスが同じで転送が続く） | site.yml の `domain` と実際のドメインが違う（`www.` の有無など） | site.yml の `domain` を実際に使うドメインに合わせ、deploy.bat を実行し直す |
| sitemap.xml、robots.txt だけ `HTTP 404` | 同じ名前の静的ファイルが `public/` に置かれていない（置くと PHP の出力より優先される）こと、もしくは古いファイルが残っている | `public/` に sitemap.xml・robots.txt を置かない。サーバーに残っていれば WinSCP で消す |
| ツールだけ `HTTP 404` | site.yml の `tools:` の slug と `content/tools/` のファイル名が違う | site.yml とツールのファイル名を合わせる |

**「http → https の 301」「http → https の 301 が1回だけ」**

| 結果 | 主な原因 | 直し方 |
|---|---|---|
| `HTTP 200`（転送されない） | `public/.htaccess` の転送の3行が効いていない（mod_rewrite が無効、.htaccess が無い） | `public/.htaccess` がサーバーにあるか確かめる |
| `HTTP 302` | コントロールパネルの「HTTPS転送設定」や「常時SSL化」が有効になっている | コントロールパネル側の設定を無効にする（1-3。.htaccess は git で管理する） |
| 転送先が `HTTP 301` に戻る（ループ） | https のアクセスにも `X-Sakura-Forwarded-For` が付かなくなった（さくらの仕様変更など）。コントロールパネルが .htaccess を書き換えた | WinSCP でサーバーの `public/.htaccess` を開き、手元と同じか確かめる。同じなら、転送の条件（1-3 の3行）をさくらの最新のマニュアルに合わせて直す |
| Location が `https://kin-urumae.com/` で始まらない | site.yml の `domain` が違う | site.yml の `domain` を直す |

**「初期ドメイン経由 → 本来のドメインへ 301」**

| 結果 | 主な原因 | 直し方 |
|---|---|---|
| `HTTP 200` | MF_ENV=development がサーバーで設定されている（開発モードでは転送しない） | 1-6。.htaccess などに `SetEnv MF_ENV development` が無いか確かめる |
| `HTTP 404` | `INITIAL_URL` が違う（アカウント名・フォルダ名）、またはキットの置き場所が `www/media-factory` ではない | deploy.local.conf の `INITIAL_URL` を `https://アカウント名.sakura.ne.jp/media-factory` の形に直す |
| `HTTP 403` | 1-1 の場所に置いていない、または `public/.htaccess` の `Require all granted` が無い | `public/.htaccess` がサーバーにあるか確かめる |

**「中身が見えない（403 か 404）」**

ここが NG のときは、**設定ファイルや非公開の記事が誰でも見られる状態**です。最優先で直してください。

| 結果 | 主な原因 | 直し方 |
|---|---|---|
| `HTTP 200`（`中身が返っています: …`） | 拒否用の `.htaccess`（`Require all denied`）がサーバーに無い。WinSCP の除外設定で消えた | WinSCP でそのフォルダに `.htaccess` があるか確かめる。無ければ deploy.bat を実行し直す。それでも無ければ `deploy/winscp-sync.txt` の `-filemask` に `.htaccess` が含まれていないか確かめる |
| `HTTP 500` | `.htaccess` の `Require` がサーバーで使えない | コントロールパネルのエラーログを見る |

**「…が 404」（存在しない記事、予約中・ブロック中の記事、サンプル記事）**

| 結果 | 主な原因 | 直し方 |
|---|---|---|
| `HTTP 200`（予約中・ブロック中） | サーバーの `cache/index.json` が手元と違う（古い index.json が残っている） | deploy.bat を実行し直す。公開日時の直前に実行した場合は、その間に公開日時を過ぎただけのこともある（もう一度 smoke-test を実行すると、この項目から外れる） |
| `HTTP 200`（サンプル記事） | サンプル記事を削除しないままアップロードした | 3-1 の remove-samples を実行し、deploy.bat を実行し直す（同期で、サーバーの記事ファイルも消える） |
| `HTTP 200`（存在しない記事） | 404 のページを 200 で返している | `core/` が手元と同じか確かめる（deploy.bat を実行し直す） |

**「広告 none：…に adsbygoogle が無い」**

| 結果 | 主な原因 | 直し方 |
|---|---|---|
| `広告のタグが含まれています` | site.yml の `ads.mode` が none なのに、テンプレートや記事本文に広告のタグを直接書いている。サーバーの site.yml が古い | 記事やテンプレートを `adsbygoogle` で検索して消す。deploy.bat を実行し直す |

**[--]（確かめていない）について**

[--] は NG ではありません。`INITIAL_URL` が未設定、公開中の記事が無い、予約中の記事が無い、などで確かめられなかった項目です。
初回は、`INITIAL_URL` を設定して、初期ドメイン経由の項目が [--] にならないようにしてください。

### 4-3. smoke-test では確かめられないこと（目で見る）

- [ ] トップ・記事・ツールページの見た目（スマートフォンとパソコンの両方で、崩れ・文字化けがないか）
- [ ] 記事中の、まだ公開されていない記事へのリンクが文字だけになっている
- [ ] 運営者情報・プライバシーポリシー・免責事項・お問い合わせの文面（ドメイン、運営者名、問い合わせ先が正しいか）
- [ ] サーバーに `MF_ENV=development` を設定していない（未設定なら本番モード。.htaccess に SetEnv を書いていない）
- [ ] 初回だけ：3-3 のパーミッション（ファイル 604、フォルダ 705）
- [ ] 初回だけ：Search Console と GA4（5章）

---
## 5. Search Console と GA4 の設定（公開初日）

### 5-1. Search Console

1. Search Console で「プロパティを追加」→「URL プレフィックス」に `https://kin-urumae.com/` を入力
2. 確認方法で「HTML タグ」を選び、`content="…"` の中の文字列だけをコピー
3. site.yml の `analytics.gsc_verification` に貼り付け、`deploy\deploy.bat` でアップロード
4. Search Console に戻って『確認』
5. 「サイトマップ」に `sitemap.xml` を入力して送信（`https://kin-urumae.com/sitemap.xml`）

ドメインプロパティ（DNS の TXT レコードで確認）を使う場合は、さくらのドメインの DNS 設定に TXT レコードを追加します。
その場合 `gsc_verification` は空のままで構いません。

### 5-2. GA4

1. Google アナリティクスでプロパティを作り、「ウェブ」のデータストリームに `https://kin-urumae.com` を追加
2. 測定 ID（`G-` で始まる）を site.yml の `analytics.ga4_id` に書き、アップロード
3. 自分でサイトを開き、GA4 の「リアルタイム」に表示されることを確かめる
4. プライバシーポリシー（固定ページ privacy）に、アクセス解析を使う旨が表示されていることを確かめる
   （`{{analytics.policy}}` が ga4_id の有無で文面を切り替えます）

---

## 6. AdSense（広告を ON にするサイトのみ）

1. AdSense の「サイト」にドメインを追加する
2. AdSense に表示される ads.txt の1行を、`sites/<slug>/public/ads.txt` に書く
   ```
   google.com, pub-0000000000000000, DIRECT, f08c47fec0942fa0
   ```
   （pub- の番号は自分のものに置き換える）
3. site.yml を変える
   ```yaml
   ads:
     mode: minimal              # none / minimal / standard
     adsense_client: ca-pub-0000000000000000
   ```
4. アップロードして、`https://ドメイン/ads.txt` が表示されることを確かめ、AdSense で審査をリクエストする
5. 広告を止めるときは `mode: none` に戻してアップロードする（広告のタグは一切出なくなります）

---

## 7. ドメイン移転と売却

### 7-1. ドメインを移すとき（tools/redirect-map）

1. 新しいドメインでサイトを公開する（1〜4章）。WordPress に移す場合は 7-2 の export-wxr で書き出して取り込む
2. 旧ドメイン用の 301 リダイレクトを作る
   ```
   php tools/redirect-map.php kikinzoku 新しいドメイン.com > redirect.txt
   ```
   - 既定：WordPress の「投稿名」パーマリンク（`/%postname%/`）に合わせて、`/posts/<slug>/` → `/<slug>/` に変換します
   - `--keep-paths`：パスを変えずにドメインだけ移す（移転先もこのキットの場合）
3. 出力を旧サイトの `public/.htaccess` の**先頭**に貼り、アップロードする。旧ドメインの URL が新ドメインに 301 で飛ぶことを確かめる
4. Search Console で、旧ドメインのプロパティの「設定」→「アドレス変更」から新ドメインを指定する（新旧どちらのプロパティも所有権の確認が必要）
5. 新ドメインのサイトマップを送信する。旧ドメインは、少なくとも 1 年はリダイレクトを残す

### 7-2. 売却のとき

渡す資料：

- `php tools/stats.php <slug>`：公開済み・予約済み・draft の本数、月別の公開数、カテゴリ別の本数
- `php tools/export-wxr.php <slug> --out=<slug>.xml`：WordPress に取り込める WXR 形式（`--all` で draft も含める）
- Search Console（検索パフォーマンス）と GA4 の推移

サイト一式（このキットのまま引き継ぐ場合）：

```
php tools/package-site.php <slug> --zip
```

`dist/<slug>/` と `dist/<slug>.zip` ができます。core・vendor・tools・deploy と `sites/<slug>/` だけが入り、ほかのサイトのファイルは入りません
（最後に、ほかのサイトの slug・ドメインが紛れていないかを自動で調べます）。中の README.md に、そのサイト用の起動手順とさくらへのデプロイ手順があります。
渡す前に、展開したフォルダで `php tools/build-index.php` と `php -S …`（README のとおり）を実行し、表示できることを確かめてください。

あわせて `docs/SPEC.md` の「11. 売却時の引き継ぎ事項」を確認します。
- 買い手が事業者（買取業者など）の場合、引き渡し後は「事業者自身の表示」になるので、中立性をうたう表現（tagline、運営者情報、
  neutrality_rules に基づく記述）を書き換える必要があることを伝える
- AI で記事を作成していることは、デューデリジェンスで聞かれたら正直に開示する

# media-factory キット

Claude Code にメディアサイト量産基盤を作ってもらうための仕様書とプロンプト一式です。

## 中身

```
README.md                      このファイル
docs/SPEC.md                   仕様書（決定事項をすべて記載）
sites/kikinzoku/site.yml       1つ目のサイト「貴金属売る前に読むサイト」の設定
sites/kikinzoku/keywords.yml   初期キーワード28個と切り口
prompts/phase1_engine.md       フェーズ1：エンジンの構築
prompts/phase2_skills.md       フェーズ2：スキルの作成
prompts/phase3_deploy.md       フェーズ3：デプロイ手順書とスクリプト
```

## 使い方

1. 空のフォルダ（例：`C:\work\media-factory`）を作り、このキットの中身をそのまま置く
2. そのフォルダで Claude Code を起動する
3. `prompts/phase1_engine.md` の内容を貼り付けて実行する
   - 最初に実装計画が出てくるので、確認してから進めてもらう
4. フェーズ1が終わって動作を確認できたら、`prompts/phase2_skills.md` を貼り付ける
5. 続けて `prompts/phase3_deploy.md` を貼り付ける

一度に全部を渡すと精度が落ちるため、フェーズごとに分けて渡してください。

## 着手前にやること

- サイトごとに独自ドメインを取得し、site.yml の `domain` に書く（共通ドメインのサブドメインは使わない。売却時にサイト単位で切り出すため）
- site.yml の `preview_token` に、推測されにくいランダムな文字列を入れる

## 日々の運用イメージ

```
/use-site kikinzoku           作業対象のサイトを選ぶ（切り替えるときだけ。サイトが1つだけなら不要）
/plan-ideas 20                ネタを20件ためる
/write-articles 10            10本を下書きにする（不合格は draft のまま）
/publish-plan                 1日1本ずつ予約公開の日付を割り振る
/deploy-prep                  検証して変更ファイルを確認（全サイト）
deploy\deploy.bat             WinSCP で同期
```

slug を省略すると、スキルもツールも「引数の slug → `.mf-site`（`/use-site` で記録。git 管理外）→ `sites/` にサイトが1つだけならそれ」の順で対象のサイトを決めます。どれでも決まらなければエラーで止まります。
ファイルを書き換える操作（write-articles、publish-plan、schedule、remove-samples など）は、最初に「対象サイト：<サイト名>（<slug>）」と表示します。別のサイトを触るときは `/use-site <slug>` で切り替えるか、slug を指定してください（例：`/write-articles kikinzoku 3`）。

## デプロイ（フェーズ3で作成）

手順書は [docs/deploy-sakura-winscp.md](docs/deploy-sakura-winscp.md)（さくらのコントロールパネル、WinSCP、初回アップロード、公開後のチェックリスト、Search Console・GA4、AdSense、ドメイン移転と売却）。

| ファイル | 内容 |
|---|---|
| `deploy/deploy.bat` | ダブルクリックでデプロイ。build-index → validate --deploy → WinSCP で同期 → mark-deployed → smoke-test（本番の確認）。同期の前に y の確認がある。smoke-test が失敗すると大きく警告する |
| `deploy/deploy-preview.bat` | 同期せず、build-index・validate --deploy・変更ファイル・WinSCP の差分の表示だけ |
| `deploy/deploy.php` | 上の2つの中身 |
| `deploy/winscp-sync.txt` | WinSCP のスクリプト（除外ルール付きの synchronize remote） |
| `deploy/deploy.example.conf` | 設定の見本。`deploy/deploy.local.conf` にコピーして使う（git には入れない） |

## Claude Code スキル（フェーズ2で作成、.claude/skills/）

| スキル | すること | 主に使うツール |
|---|---|---|
| `/use-site [slug]` | 作業対象のサイトを切り替える（.mf-site に記録）。slug なしなら現在のサイトと一覧を表示 | use-site |
| `/new-site <slug> <テーマ>` | 雛形を作り、コンセプト・ペルソナ・カテゴリ・キーワード・固定ページを書く。サイトどうしの相互リンクは作らない。検索数は推測せず、貼り付けてもらってから priority を調整する | new-site、build-index、validate |
| `/plan-ideas [件数]` | 「キーワード × 切り口 × 顕在/潜在」でネタを作り、ideas.yml に追記する。切り口が尽きたら提案して止まる（keywords.yml は変えない） | ideas（coverage・add）、list-posts |
| `/write-articles <本数>` | 調査・執筆・セルフチェック（4項目×5点）をして draft で保存する。公開はしない | ideas（start・finish）、validate |
| `/publish-plan [開始日] [時刻]` | validate → schedule --dry-run → 承認 → 本実行 | validate、schedule |
| `/deploy-prep` | 全サイトで build-index と validate --deploy、live.json のコミット案内、変更ファイルの一覧 | build-index、validate --deploy、changed-files |

plan-ideas・write-articles・publish-plan は、先頭に slug を付けるとそのサイトを対象にします（例：`/plan-ideas kikinzoku 20`）。付けなければ作業対象のサイトです。
各スキルは SKILL.md を短くし、採点基準や書き方は別ファイル（write-articles/scoring.md、writing.md など）に分けています。
既存記事の把握は index.json（list-posts）で行い、記事の本文は全件読み込みません。
use-site・publish-plan・deploy-prep は、ユーザーが呼んだときだけ動きます（Claude が自動で呼びません）。

---

# エンジン（フェーズ1で実装）

## 必要なもの

- PHP 8.3 以上（拡張：mbstring、check-links を使うなら curl。ctype がなくても同梱の polyfill で動きます）
  - 8.3 未満で動かすと、`core/php_check.php` が「PHP 8.3 以上が必要です」と表示して止まります
- composer は不要です。`vendor/` に必要なライブラリを同梱しています

| ライブラリ | バージョン | 用途 |
|---|---|---|
| erusev/parsedown | 1.7.4 | Markdown 変換（セーフモードで生 HTML をエスケープ） |
| symfony/yaml | 6.4.13 | site.yml・front matter の読み込み |
| symfony/polyfill-ctype、symfony/deprecation-contracts | 1.31.0 / 3.5.0 | symfony/yaml の依存 |

`vendor/autoload.php` は手書きの最小オートローダーです。`vendor/` ごとアップロードすれば動きます。ライセンスと確認結果は [docs/THIRD_PARTY.md](docs/THIRD_PARTY.md) にあります。

## ローカルで sites/kikinzoku を確認する

リポジトリのルート（この README がある場所）で、次のコマンドを実行します。

```powershell
php -S localhost:8080 -t sites/kikinzoku/public sites/kikinzoku/public/index.php
```

ブラウザで http://localhost:8080/ を開きます。確認したい URL は次のとおりです。

| URL | 内容 |
|---|---|
| `/` | 新着記事（公開済みのサンプル2本だけが出る） |
| `/posts/sample-kokuin-mikata/` | 記事詳細（目次・パンくず・関連記事・構造化データ） |
| `/posts/sample-kireta-necklace/` | draft のため 404 |
| `/category/`、`/category/hinni/`、`/tag/18金/` | カテゴリ一覧、カテゴリ別、タグ別 |
| `/search/?q=刻印` | サイト内検索 |
| `/about/`、`/privacy/`、`/disclaimer/`、`/contact/` | 固定ページ |
| `/tools/kaitori-simulator/`、`/tools/kokuin-hayamihyo/` | ツールページ |
| `/sitemap.xml`、`/robots.txt`、`/feed.xml` | 自動生成 |

### プレビュー（draft・未来日付の記事を見る）

1. `sites/kikinzoku/site.yml` の `preview_token` を確認する（48文字のランダムな文字列を設定済み。空にするとプレビューは無効になります）
2. `http://localhost:8080/posts/sample-kireta-necklace/?preview=<トークン>` を開く

プレビュー中は画面上部に赤い帯が出て、`noindex` が付きます。validate のエラーも画面に表示されます。

## 公開の判定

記事が表示されるのは、次の3つをすべて満たすときだけです（`core/PostRepository.php` の `isPublic()` に集約しています）。

1. `status: published`
2. `published_at` が現在時刻以前
3. index.json に「公開を止めるエラー」がない

一覧、詳細、検索、カテゴリ、タグ、関連記事、sitemap、RSS のすべてが、この判定を通ります。

本文や固定ページの内部リンク（`/posts/<slug>/`）も同じ判定を使います。リンク先が非公開（draft・予約中・ブロック中・存在しない）ならリンクを外して文字だけを表示し、リンク先が公開されると自動でリンクになります。validate は、公開中の記事から非公開の記事へのリンクを「情報」として一覧にし（警告にもエラーにもしません）、存在しない slug へのリンクは警告にします。

### 公開判定はローカルで行い、結果をアップロードする

公開してよいかどうかの判定（validate）は、**ローカルだけ**で行います。結果は次の2つのファイルに書き出し、デプロイでサーバーにアップロードします。**サーバーでは判定し直しません。**

| ファイル | 中身 | git |
|---|---|---|
| `sites/<slug>/cache/index.json` | 全記事のメタ情報と validate の結果（公開を止めるエラー・警告） | 管理しなくてよい（毎回作り直す） |
| `sites/<slug>/state/live.json` | 一度公開状態になった記事の slug・公開日時・ファイル | **管理する** |

- validate を実行するのは、`build-index`・`validate`・`schedule` を実行したとき（開発モードでは、content 更新後の最初のアクセスのときも）だけです。リクエストのたびには実行しません
- **エラーで止めるのは、live.json に載っていない記事だけです**（draft・予約中・初回公開前）。quality 不合格、出典なしの research、1日の本数超過、類似タイトルなどが対象です
- **live.json に載っている記事**（一度公開状態になった記事）は、編集などでエラーになっても表示を続けます。`validate` で「[警告！] 公開中のため表示を継続：…」と報告するので、直してください
- live.json への追加は、published_at が過去でエラーのない記事だけです。削除は、記事ファイルを消したときだけです（別のフォルダへの移動は付け替え）
- エラーで止めていた記事は、公開日を過ぎても、`cache/` を消して作り直しても、エラーが直るまで止まったままです
- 類似・slug 重複・本数超過のエラーは、published_at が新しいほう（未公開のほう）にだけ付きます。似た記事を追加しても、既存の公開記事は 404 になりません
- build-index で live.json が変わったら、git にコミットしてください

### 本番モードと開発モード（環境変数 MF_ENV）

| モード | いつ | index.json の扱い |
|---|---|---|
| 開発 | `MF_ENV=development`。未設定なら CLI（tools/）とビルトインサーバー（php -S） | content・site.yml・live.json が更新されたら、次のアクセスで自動的に作り直す |
| 本番 | `MF_ENV=production`。未設定なら Apache などの通常の Web サーバー | **作り直さない。** index.json が無い・壊れている・形式が古いときは、記事を表示せずに 503 を返す（fail closed） |

本番サーバーでは MF_ENV を設定する必要はありません（未設定なら本番モード）。**アップロードの前に、必ずローカルで `php tools/build-index.php [slug]` を実行してください。**

サーバーで記事ファイルだけを直接書き換えても、index.json をアップロードし直すまで表示は変わりません。

## CLI ツール

すべて、リポジトリのルートで `php tools/<名前>.php` の形で実行します。

`[slug]` は省略できます。省略すると「`.mf-site`（`php tools/use-site.php <slug>` で記録）→ `sites/` にサイトが1つだけならそれ」の順で対象を決め、どれでも決まらなければエラーで止まります。
ファイルを書き換えるツール（build-index、schedule、remove-samples、ideas の add・set・start・finish、mark-deployed、package-site）は、最初に「対象サイト：<サイト名>（<slug>）」と表示します。読むだけのツールも、slug を省略したときは同じ表示を STDERR に出します。

| コマンド | 内容 |
|---|---|
| `php tools/use-site.php [slug] [--clear]` | 作業対象のサイトを `.mf-site`（git 管理外）に記録する。引数なしなら現在のサイトと一覧を表示、`--clear` で記録を消す |
| `php tools/new-site.php <slug>` | `sites/_template` をコピーし、preview_token をランダムに設定する（slug は省略できない） |
| `php tools/package-site.php [slug] [--out=フォルダ] [--zip] [--force]` | 売却用に、そのサイトだけで動くフォルダ（既定 `dist/<slug>/`。git・デプロイの対象外）を作る。core・vendor・tools・deploy・`sites/<slug>` と、そのサイト用の README（起動手順・デプロイ手順）を入れ、ほかのサイトのファイルは入れない。最後にほかのサイトの slug・ドメインが紛れていないかを調べ、あれば終了コード 1 |
| `php tools/build-index.php [slug]` | validate を実行して cache/index.json を作り直し、state/live.json を更新する（アップロード前に必ず実行） |
| `php tools/validate.php [slug] [--json] [--quiet]` | エラーと警告を出す。エラーがあれば終了コード 1 |
| `php tools/validate.php [slug] --deploy [--last-deployed=path]` | アップロードしてよいかを判定する（下記）。止めるべき問題があるときだけ終了コード 1 |
| `php tools/mark-deployed.php [slug]\|--all` | アップロード成功後に、index.json を `deploy/last-deployed/<slug>.index.json` に控え、`deploy/last-deploy.txt` に日時を書く（deploy.bat が実行する） |
| `php tools/smoke-test.php [slug] [--initial-url=URL]` | 本番の URL にアクセスし、主要ページが 200、http→https が 301 1回、初期ドメイン経由が本来のドメインへ 301、core/・site.yml などが 403/404、非公開記事が 404、広告オフ時に広告タグがないことを確かめる。失敗があれば終了コード 1（deploy.bat が実行する） |
| `php tools/similar.php [slug] "<タイトル案>" [--min=0.3]` | 既存の記事と ideas.yml のネタから、似ているものを出す |
| `php tools/schedule.php [slug] --start=YYYY-MM-DD --time=08:00 [--dry-run]` | 合格した draft に、1日 publish_per_day 本ずつ日付を割り振る（site.yml の launch.date の日だけ launch.count 本） |
| `php tools/stats.php [slug] [--json]` | 公開済み・予約済み・draft の本数、月別、カテゴリ別の集計 |
| `php tools/export-wxr.php [slug] [--out=file.xml] [--all]` | WordPress の WXR 形式で書き出す |
| `php tools/redirect-map.php [slug] <新ドメイン> [--keep-paths]` | 移転用の 301 を .htaccess 形式で出力する |
| `php tools/check-links.php [slug] [--timeout=10] [--cainfo=path] [--json]` | 記事（draft・予約を含む）・固定ページ・ツールページの外部リンクを HEAD（だめなら GET）で確認し、4xx/5xx・タイムアウト・接続エラー・リダイレクト先を一覧にする。問題があれば終了コード 1 |
| `php tools/ideas.php [slug] list\|coverage\|add\|start\|finish …` | ideas.yml（記事ネタ）の追記・状態の更新。add は既存の記事・ネタとの類似を確認し、似すぎなら終了コード 2、似たものがあれば 3 で止まる。start は status=writing にして draft の雛形を作る |
| `php tools/list-posts.php [slug] [--status=] [--category=] [--json]` | 既存記事を index.json から1行ずつ出す（本文は読まない） |
| `php tools/remove-samples.php [slug] [--dry-run]` | サンプル記事（slug が `sample-` で始まる）を削除し、index.json と state/live.json を作り直す。残る記事・固定ページにサンプルへのリンクがあれば一覧にして終了コード 1 |
| `php tools/changed-files.php [--since=日時] [--json]` | 前回のデプロイ（deploy/last-deploy.txt）以降に更新された、アップロード対象のファイルを一覧にする |

validate は、固定ページの slug が予約済みのパス（posts、category、tag、tools、search、sitemap、rss、feed など）と衝突していないかも確認します。衝突したページは表示されません。

check-links は証明書の検証を無効にしません。PHP に CA バンドルが設定されていない環境（Windows の PHP など）では OS の証明書ストアを使います。それでも SSL エラーになる場合は、`--cainfo=` で CA バンドルのパスを指定してください。

validate は、記事（draft・予約を含む）・固定ページ・ツールページ・site.yml に、`sites/` のほかのサイトの domain へのリンクがあれば「サイト全体」の警告にします（全サイトが独自ドメインで、売却時にサイト単位で切り出すため、サイトどうしの相互リンクは原則として作りません。公開やデプロイは止めません）。

validate の閾値は、site.yml に任意で `validate:` を書くと変えられます（既定値は `core/Validator.php` の `DEFAULTS`）。

```yaml
validate:
  similarity_title: 0.6      # タイトルの類似度（文字 bigram の Jaccard 係数）。これ以上でエラー
  similarity_headings: 0.7   # h2 見出し構成の類似度。これ以上でエラー
  min_chars: 1000            # 記事単位：本文の文字数がこれ未満で「短すぎる」警告
  standard_chars: 2000       # サイト単位：これ以上の字数を standard 以上の記事として数える
  standard_ratio: 0.5        # サイト単位：公開済み＋予約中のうち standard 以上がこの割合未満で警告
  min_h2: 3                  # h2 の数。これ未満で警告
  neutrality_words: []       # 中立性の警告に追加する語
```

字数の警告はどちらも警告だけで、公開やデプロイは止めません。字数は記事ごとに検索意図から決めます（ideas.yml の `length`：short 1,000〜1,500字／standard 2,000〜3,000字／long 3,000字以上）。plan-ideas は standard と long の合計がサイト全体（公開済み＋予約中＋ネタ）の半数以上になるように配分し、`tools/ideas.php add` は short を足すと半数を下回る場合に止まります（終了コード 4）。

### デプロイ前の確認（validate --deploy）

アップロードを止める（終了コード 1）のは、次のどれかがあるときだけです。

- 公開中の記事のエラー（「公開中のため表示を継続」の警告）
- 固定ページの slug の衝突
- index.json の生成に失敗した、または読めない
- **今回のデプロイで表示されなくなる記事**：前回デプロイした index.json の控え（`deploy/last-deployed/<slug>.index.json`）では「ブロックされておらず status=published」だったのに、今回はブロックされる記事。live.json に記録される前にサーバーで表示が始まった予約記事を、編集ミスで消してしまう事故を防ぎます
- **サンプル記事**：slug が `sample-` で始まる記事が status=published になっている（予約中・エラーでも止めます）。初回アップロードの前に `php tools/remove-samples.php [slug]` で削除してください

draft・予約中の記事のエラーは一覧に出すだけで、アップロードは続けます（index.json で止まっているので公開されません）。記事ファイルの削除や draft への変更で表示されなくなる記事も、一覧に出すだけです。控えは、アップロードが成功したあとに `mark-deployed` で更新します。控えがない初回は比較しません。

## テスト

```powershell
php tests/run.php
```

一時ディレクトリにテスト用のサイトを作って検証します。外部への通信はしません。テストの対象は次のとおりです。

- 公開判定
- 公開済み記事の扱い（似た記事を追加しても 404 にならないこと）
- validate をリクエストごとに実行しないこと
- プレビュー
- 絞り込みと検索
- validate
- 固定ページの slug の衝突
- schedule
- エスケープ
- Markdown の表
- 広告の各モード（none では広告関連の出力がないこと）
- check-links のリンク収集
- 本番モード（index.json を作り直さない・無ければ 503）と state/live.json
- 日本語の見出しを壊さずに index.json を書き出すこと
- validate --deploy（前回は表示できた記事がブロックされると止まる・draft や予約中のエラーだけなら通る）
- 同梱の kikinzoku（設定・固定ページ・ツールは本物を使い、記事は tests/fixtures/kikinzoku-samples のサンプルを入れた複製で確かめる。本物の記事が増減してもテストは変わらない）
- 作業対象のサイトの決め方（引数 → .mf-site → サイトが1つだけ → エラー）、slug を省略したツールの動き、書き込むツールの「対象サイト」の表示
- ほかのサイトの domain へのリンクの警告
- package-site（ほかのサイトの slug・ドメインを含まないこと、切り出したフォルダだけで build-index・validate・記事の表示ができること、zip）

テストは E_ALL で実行し、PHP の Deprecated・Notice・Warning が1件でも出たら失敗にします。

## サンプル記事の削除

動作確認用のサンプル記事は、slug がすべて `sample-` で始まります。本番への初回アップロードの前に削除します（published のまま残っていると validate --deploy が止めます）。

```powershell
php tools/remove-samples.php --dry-run
```

```powershell
php tools/remove-samples.php
```

削除と state/live.json の変更は git にコミットしてください。

## Web から見えないようにしている場所

- ルートと `core/`、`tools/`、`vendor/`、`docs/`、`tests/`、`sites/`、`sites/<slug>/`、`content/`、`cache/`、`state/` には、`Require all denied` の .htaccess を置いています
- `sites/<slug>/public/.htaccess` だけが `Require all granted` で上書きして公開します
- 実機での確認手順は、フェーズ3の deploy 手順書に書きます

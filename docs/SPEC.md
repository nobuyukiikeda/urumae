# media-factory 仕様書

テーマ別メディアサイトを低コストで量産・運用するための基盤。
この仕様書はリポジトリの `docs/SPEC.md` に置き、Claude Code が各フェーズで参照する。

---

## 1. 目的

- テーマごとにメディアサイトを多数立ち上げ、反応の良いものを残して育てる
- 収益化の手段は「広告収入」または「メディアの売却」。サイトごとに方針を変える
- 記事の調査・執筆・予約公開は Claude Code のスキルで行う。管理画面は作らない
- 横展開しやすいように、エンジンは1つ、サイト固有の部分は「設定ファイル＋記事ファイル」だけにする
- 機械的な作業は CLI スクリプトに任せ、LLM のトークンは中身を考える部分にだけ使う

## 2. 運用方針（決定事項）

| 項目 | 決定内容 |
|---|---|
| サーバー | さくらのレンタルサーバ スタンダード（共有ホスティング） |
| 言語 | PHP 8.3 以上（コントロールパネルで選択） |
| CMS | WordPress は使わない。Markdown＋YAML front matter のフラットファイル型を自作する |
| DB | 使わない |
| 予約投稿 | 「status=published かつ published_at <= 現在時刻」で表示を判定する。cron は使わない |
| 公開ペース | 1サイトにつき1日1本まで（site.yml の publish_per_day で設定、初期値1）。例外として launch: { date, count } の日だけ count 本まで（launch.date が過ぎたら新しい割り振りには使わない） |
| 人によるレビュー | 行わない。自動の品質チェックで代替する |
| 品質チェックで不合格の記事 | draft のまま止める（公開しない） |
| ドメイン | 全サイトを最初から独自ドメインにする（共通ドメインのサブドメインは使わない）。どのサイトも、反応が良ければそのまま売却できるようにするため |
| サイトどうしの関係 | 相互リンクは原則として作らない（validate が、ほかのサイトの domain へのリンクを警告する）。売却時は tools/package-site でサイト単位に切り出す |
| 作業対象のサイト | tools とスキルの slug は省略できる。「引数の slug → .mf-site（tools/use-site で記録。git 管理外）→ sites/ にサイトが1つだけならそれ」の順で決め、決まらなければエラー。書き込む操作では最初に「対象サイト：<サイト名>（<slug>）」と表示する |
| 広告 | 少なめを基本とする。サイトごとに none / minimal / standard を切り替える |
| デプロイ | Windows ＋ WinSCP（SFTP）。差分同期をスクリプト化する |
| 売却への備え | サイト単位の切り出し（tools/package-site）、WordPress 形式（WXR）へのエクスポート、301 リダイレクトの生成機能を持つ |

## 3. Google のスパムポリシーへの対策

大量の AI 生成ページは「scaled content abuse」とみなされるリスクがある。以下を仕組みとして組み込む。

1. **公開ペースの上限**：1サイト1日1本。schedule ツールと validate の両方で守らせる
2. **近い記事を作らない**：ネタ出しと執筆前に、既存の記事・ネタとの類似をチェックする（tools/similar）
3. **記事の種類で出典の扱いを分ける**
   - `type: research`：数値・制度・価格・仕様・税金・法律を扱う。出典 URL が必須
   - `type: column`：考え方・コツ・アイデアを扱う。出典は任意。ただし数値や制度に触れる文には出典を付けるか、「目安」とぼかす
   - site.yml の `ymyl: true` のサイトでは、全記事を research 扱いにする
   - site.yml の `research_categories` に含まれるカテゴリの記事は、常に research 扱いにする
4. **独自性を入れる**：次のうち最低1つ（できれば2つ）を入れる
   - 複数の情報源を比較表や判断基準として再構成する
   - 条件別に分岐させる（予算・経験・状況ごと）
   - チェックリスト、手順テンプレート、計算例
   - よくある失敗パターンとその対策
   - モデルケース（架空でよい）
5. **モデルケースのルール**：必ず「モデルケース」「想定例」と明示する。実在の人の体験談、口コミ、レビューのようには書かない（一人称の「使ってみた」や架空の利用者の声は禁止）
6. **セルフチェック**：執筆後に、次の4項目を各5点で採点する。合格ライン（site.yml の quality_threshold）に届かなければ弱い項目を直して採点し直す。2回直しても届かなければ draft のまま止める
   - 検索意図に答えているか
   - 独自の要素があるか
   - 事実関係は妥当か
   - 読みやすいか

## 4. ディレクトリ構成

```
media-factory/
  .htaccess               # 全体を Require all denied（public 以外を守る保険）
  core/                   # 共通エンジン（全サイト共有）
    bootstrap.php
    Router.php
    PostRepository.php    # 記事の読み込み、公開判定（判定はこの1か所に集約）
    Markdown.php          # Markdown 変換とサニタイズ
    templates/            # 共通テンプレート
    assets/               # 共通の CSS
  sites/
    _template/            # new-site がコピーする雛形
    <slug>/
      site.yml            # サイトの設定
      keywords.yml        # キーワードと切り口
      ideas.yml           # 記事ネタのストック
      content/
        posts/YYYY/<slug>.md
        pages/            # 運営者情報、プライバシーポリシー、免責事項、お問い合わせ
        tools/<slug>.php  # 計算機などのツールページ
      public/             # ドキュメントルート
        index.php         # front controller（core/bootstrap.php を読むだけ）
        .htaccess
        ads.txt
        assets/
      state/
        live.json         # 一度公開状態になった記事の記録（git で管理し、アップロードする）
      cache/              # index.json（ローカルで生成し、アップロードする）
  tools/                  # CLI スクリプト（PHP CLI で実行）
  vendor/                 # Parsedown などの最小限のライブラリ。そのままアップロードできる形にする
  docs/
    SPEC.md
    deploy-sakura-winscp.md
  deploy/
    deploy.bat
    winscp-sync.txt
  .claude/skills/         # Claude Code 用スキル
```

- 各サイトの独自ドメインのドキュメントルートは `sites/<slug>/public` に向ける（1サイト＝1ドメイン）
- ルートの `.mf-site`（作業対象のサイト）と `dist/`（package-site の出力）は git・デプロイの対象外
- さくらではドキュメントルートを `~/www` 配下にしか置けない可能性がある。その場合、media-factory 全体が `~/www` 配下に入るため、ルートの .htaccess と各ディレクトリの .htaccess でアクセスを拒否し、public 以外が Web から見えないようにする。実装時に実機での確認手順を deploy 手順書に書くこと

## 5. 記事ファイルの形式

```markdown
---
title: 切れた金のネックレスは売れる？査定への影響と売る前の確認ポイント
slug: broken-gold-necklace
description: 120字程度の要約
category: item
tags: [ネックレス, 18金, 喜平]
type: research            # research | column
length: standard          # short | standard | long（任意。字数の目標。ideas.yml のネタから引き継ぐ）
status: draft             # draft | published
published_at: 2026-12-20T08:00:00+09:00
updated_at:
keyword: 切れたネックレス 買取
angle: 失敗例
sources:
  - https://example.com/...
summary:                # 任意。記事冒頭の「この記事でわかること」（3〜4項目）
  - 切れたままでも、地金として買取に出せる
quality:
  intent: 5
  originality: 4
  accuracy: 4
  readability: 5
  total: 18
sponsored: false
noindex: false
---
本文（Markdown）。引用の1行目を `> [!POINT]`・`[!NOTE]`・`[!WARN]`・`[!EXAMPLE]`・`[!CHECK]` にするとアイコン付きの囲みになる
```

## 6. 機能要件

### 6.1 画面
- トップ：新着記事の一覧、ページング
- 記事詳細：パンくず、h2/h3 から自動で作る目次、関連記事（同じタグ・カテゴリから）、構造化データ（Article / BreadcrumbList）、OGP、canonical
- カテゴリ一覧、カテゴリ別の記事一覧、タグ別の記事一覧
- サイト内検索：タイトル、description、タグの部分一致
- 固定ページ（content/pages）
- ツールページ（content/tools）：共通レイアウトの中で動かす。JS は最小限
- 404 ページ

### 6.2 自動生成
- sitemap.xml、robots.txt、RSS

### 6.3 公開判定
- 公開する条件は「status=published かつ published_at <= 現在時刻」
- この判定は PostRepository の1か所に集約し、一覧・詳細・検索・sitemap・RSS・関連記事のすべてで使う
- 条件を満たさない記事の URL は 404 を返す
- 本文・固定ページの内部リンク（/posts/<slug>/、自サイトの絶対 URL を含む）の先が非公開（draft・予約中・ブロック中・存在しない）なら、
  リンクを外して文字だけを表示する。表示のたびに判定するので、リンク先が公開されると自動でリンクになる（プレビューでは点線の印を付ける）
- `?preview=<site.yml の preview_token>` を付けたときだけ、draft や未来日付の記事を表示する。そのとき noindex を付ける
- 判定はローカルだけで行い、結果をファイルとしてサーバーに送る。サーバーでは判定し直さない
  - validate は build-index・validate・schedule の実行時（開発モードでは content 更新後の最初のアクセス時も）にだけ実行し、結果を cache/index.json に持たせる。リクエストのたびには実行しない
  - サーバー側の判定は「index.json でブロックされていない」かつ「status=published」かつ「published_at <= 現在時刻」だけ
- 一度公開状態になった記事は sites/<slug>/state/live.json（git で管理）に slug と公開日時を記録する
  - build-index・validate・schedule の実行時に、published_at が過去でエラーのない記事を追加する
  - live.json から削除するのは、記事ファイルを消したときだけ
- validate のエラーによる非表示は、live.json に載っていない記事（draft・予約中・初回公開前）にだけ適用する
  - live.json に載っている記事は、エラーになっても表示を続け、validate で警告として報告する
  - エラーで止まっていた記事は、公開日を過ぎてもエラーが直るまで止めたままにする（cache を消して作り直しても同じ）
  - 類似・slug 重複・1日の本数超過のエラーは、2つの記事のうち published_at が新しいほう（未公開のほう）にだけ付ける

### 6.4 広告（site.yml の ads.mode）
- `none`：広告コードを一切出力しない
- `minimal`：記事下に1枠。本文がおよそ4,000字を超える記事に限り、記事中（2つ目の h2 の直前）に1枠を追加する
- `standard`：記事上・記事中・記事下の3枠
- 共通：AdSense の自動広告、アンカー広告、全画面広告（ビネット）は使わない。広告枠には「スポンサーリンク」と表示し、高さを予約して CLS を防ぐ。サイドバーは作らない

### 6.5 PR 表記（ステマ規制への対応）
- front matter に `sponsored: true` がある記事は、冒頭に「PR」表記を出し、本文中の外部リンクに `rel="sponsored"` を付ける
- site.yml の `operator` に書いた運営者情報を、運営者情報ページに表示する

### 6.6 デザイン
- 全サイトで共通のシンプルなテンプレートを使う。配色とロゴ文字だけ site.yml で変えられる
- モバイル優先。JS はほぼ使わない。表示を速くする
- 読みやすさを最優先する（本文の文字サイズは 16px 以上、行間は広め、1行の文字数は適度に）

### 6.7 計測
- site.yml に GA4 の ID と Search Console の確認用メタタグを設定でき、全ページに出力する

### 6.8 index.json と live.json
- tools/build-index で生成する（validate の結果を含む）。cache/index.json と state/live.json はローカルで作り、デプロイでアップロードする
- 開発モード（環境変数 MF_ENV=development。未設定なら CLI とビルトインサーバー）では、content/ の更新日時が index.json より新しければ自動で再生成する
- 本番モード（MF_ENV=production。未設定の Apache など）では、index.json を作り直さない。index.json が無い・読めない場合は記事を表示せず 503 を返す（fail closed）

### 6.9 セキュリティ
- 出力はすべてエスケープする
- パストラバーサルを防ぐ（slug は英数字とハイフンのみ）
- Markdown 内の生 HTML はサニタイズする
- content/、cache/、state/、site.yml は Web から見えないようにする

## 7. site.yml の項目

```yaml
slug:
name:
tagline:
domain:
concept:
personas: { 顕在層: [], 潜在層: [] }
neutrality_rules: []       # 任意。記事作成スキルが必ず守るルール
ymyl: false
research_categories: []
categories: [ { slug:, name:, icon: } ]   # icon は core/Icons.php の名前（省略可）
operator: { name:, contact_url:, related_businesses: [] }
ads: { mode: none, adsense_client: }
analytics: { ga4_id:, gsc_verification: }
publish_per_day: 1
# launch: { date: 2027-01-10, count: 10 }   # 初日だけ count 本まで公開できる（任意）
quality_threshold: 15
preview_token:
theme: { primary_color:, logo_text: }
tools: []
style: []
validate: {}               # 任意。閾値の上書き（min_chars: 1000、standard_chars: 2000、standard_ratio: 0.5 など）
```

## 8. CLI ツール（tools/）

`<slug>` を受け取るツールは slug を省略できる（new-site を除く）。決め方は「2. 運用方針」の「作業対象のサイト」のとおり。

| コマンド | 内容 |
|---|---|
| `use-site [slug]` | 作業対象のサイトを .mf-site に記録する。引数なしなら現在のサイト（と決まった理由）とサイトの一覧を表示する |
| `new-site <slug>` | sites/_template から雛形をコピーする |
| `package-site <slug> [--out=] [--zip]` | 売却用に、そのサイトだけで動くフォルダ（または zip）を作る。中身は 11 章 |
| `build-index <slug>` | validate を実行して index.json を生成し、state/live.json を更新する |
| `validate <slug> [--deploy]` | 下記のチェックを行う。--deploy はアップロードしてよいかを判定する（下記） |
| `mark-deployed <slug>\|--all` | アップロード成功後に index.json を deploy/last-deployed/<slug>.index.json に控える |
| `smoke-test <slug> [--initial-url=URL]` | 本番の URL で、表示（200）・https への 301・初期ドメインからの 301・非公開ファイルの拒否・非公開記事の 404・広告オフを確かめる。失敗で終了コード 1 |
| `similar <slug> "<タイトル案>"` | 既存の記事・ネタとの類似候補を返す |
| `schedule <slug> --start=YYYY-MM-DD --time=08:00 [--dry-run]` | validate を通過し、quality が合格している draft に、1日 publish_per_day 本ずつ（launch.date の日は launch.count 本まで、1分ずつずらす）日付を割り振って published にする。予約済みの日はスキップする。今日より前の launch.date は使わない |
| `stats <slug>` | 公開済み・予約済み・draft の本数、月別の公開数、カテゴリ別の本数を出力する（売却時の資料にも使う） |
| `export-wxr <slug>` | WordPress にインポートできる WXR 形式で書き出す |
| `redirect-map <slug> <新ドメイン>` | ドメイン移転用の 301 リダイレクトを .htaccess 形式で生成する |
| `check-links <slug>` | 記事・固定ページ・ツールページの外部リンクに HEAD（だめなら GET）を送り、4xx/5xx・タイムアウト・リダイレクト先を一覧にする |
| `ideas <slug> list\|coverage\|add\|start\|finish` | ideas.yml の追記と状態の更新（スキルが使う。add は類似を確認してから追記する） |
| `list-posts <slug>` | 既存記事のタイトル・カテゴリ・タグ・キーワードを index.json から一覧にする |
| `remove-samples <slug> [--dry-run]` | サンプル記事（sample-）を削除して index.json と live.json を作り直す。残る記事・固定ページにサンプルへのリンクがあれば一覧にする。本番への初回アップロードの前に実行する |
| `changed-files` | 前回のデプロイ（deploy/last-deploy.txt）以降に更新されたアップロード対象のファイルを一覧にする |

### validate のチェック項目
- エラー（公開対象から外す）
  - front matter の必須項目が欠けている
  - category が site.yml に定義されていない
  - slug が重複している
  - type=research（または research 扱いのカテゴリ）なのに sources が空
  - quality.total が quality_threshold 未満、quality の各項目が 0〜5 の整数でない、total が4項目の合計と一致しない
  - 既存記事とのタイトル・見出しの類似度が閾値を超えている
  - 同じ日の published_at が publish_per_day を超えている（launch.date の日は launch.count）
  - 固定ページの slug が予約済みのパス（posts、category、tag、tools、search、sitemap.xml、rss など）と衝突している
- 警告
  - 本文が 1,000字（validate.min_chars）未満（「短すぎる」）、h2 の数が下限より少ない
  - サイト単位：公開済み＋予約中の記事のうち、2,000字（validate.standard_chars）以上の記事が半数（validate.standard_ratio）未満
  - 字数の警告は、公開やデプロイを止めない
  - 存在しない slug へのリンク（/posts/<slug>/）がある
  - サイト単位：sites/ のほかのサイトの domain へのリンクがある（記事・固定ページ・ツールページ・site.yml の //<domain>）
- 情報（警告にもエラーにもしない）
  - 公開中の記事から非公開（draft・予約中・ブロック中）の記事へのリンク。表示時はリンクを外して文字だけにしており、リンク先が公開されると自動でリンクになる
  - 本文に「実際に使ってみた」「私が売ったときは」など、実体験を装う表現がある
  - neutrality_rules に反しそうな表現（「おすすめ業者」「ランキング」など）がある

### validate --deploy（アップロードしてよいかの判定）
- アップロードを止める（終了コード 1）のは、次のどれかがあるときだけ
  - 公開中の記事のエラー（「公開中のため表示を継続」の警告）
  - 固定ページの slug の衝突
  - index.json の生成に失敗した、または読めない
  - 今回のデプロイで表示されなくなる記事：前回デプロイした index.json の控え（deploy/last-deployed/<slug>.index.json）では
    「ブロックされておらず status=published」だったのに、今回はブロックされる記事。対象と理由を一覧で表示する
  - サンプル記事（slug が sample- で始まる）が status=published になっている。tools/remove-samples で削除する
- draft・予約中の記事のエラーは一覧を表示するだけで、アップロードは続ける
- 記事ファイルの削除や draft への変更で表示されなくなる記事は、意図した変更として一覧に出すだけにする
- 控えは、アップロード成功後に tools/mark-deployed で更新する。控えがない初回は比較しない

## 9. Claude Code スキル（.claude/skills/）

共通方針：SKILL.md は短く書き、テンプレートや例は別ファイルに分けて必要なときだけ読ませる。記事の本文を全件読み込まない。
slug を受け取るスキルは slug を省略でき（tools/use-site で対象を確かめる）、書き込む作業の前に「対象サイト：<サイト名>（<slug>）」と表示する。

| スキル | 内容 |
|---|---|
| `use-site [slug]` | 作業対象のサイトを切り替える・表示する（tools/use-site） |
| `new-site <slug> <テーマ>` | tools/new-site で雛形を作り、コンセプト、ペルソナ、カテゴリ5〜8個、キーワード10〜30個、固定ページの文面を作る。domain はそのサイトの独自ドメイン。サイトどうしの相互リンクは原則として作らない |
| `plan-ideas [slug] [件数]` | 「キーワード × 切り口 × 潜在/顕在」でネタを作り、tools/similar で重複を確認して ideas.yml に追記する。各ネタに length（short 1,000〜1,500字／standard 2,000〜3,000字／long 3,000字以上）を検索意図から割り当て、standard と long の合計がサイト全体（公開済み＋予約中＋ネタ）の半数以上になるようにする。切り口が尽きたら新しいキーワードや角度を提案して止まる |
| `write-articles [slug] <本数>` | ネタを選び、調査・執筆・セルフチェックを経て draft として保存する。字数はネタの length を目標にし、水増しはしない。届かなければ役に立つ情報を足すか、length を short に変える（詳細はフェーズ2のプロンプト） |
| `publish-plan [slug]` | validate → schedule --dry-run → ユーザーの承認 → 本実行 |
| `deploy-prep` | 全サイトで build-index と validate --deploy を必ず実行し（index.json と live.json を最新にする）、前回デプロイからの変更ファイル一覧を出す |

## 10. サイトの展開計画

全サイトを独自ドメインで立ち上げる（共通ドメインのサブドメインは使わない）。サイトどうしは相互リンクせず、それぞれ単独で評価・売却できるようにする。

| 順番 | テーマ | ドメイン | 方針 |
|---|---|---|---|
| 1 | 貴金属買取（貴金属売る前に読むサイト） | 独自ドメイン | どこにも肩入れしない中立メディア。広告なしでアクセスを育てる |
| 2 | 住まいの不具合・メンテナンス | 独自ドメイン | 業者に頼む前の判断材料で勝負 |
| 3 | 小さなお店の業務改善 | 独自ドメイン | 業種×業務の切り口で勝負 |
| 4 | ニッチ資格の取り方 | 独自ドメイン（資格ごとに1サイト） | テンプレートとして量産 |

## 11. 売却時の引き継ぎ事項
- 買い手が事業者（買取業者など）の場合、引き渡し後は「事業者自身の表示」になる。中立性をうたう表現（tagline、運営者情報、neutrality_rules に基づく記述）を書き換える必要があることを伝える
- AI で記事を作成していることは、デューデリジェンスで聞かれたら正直に開示する
- tools/stats の出力、Search Console と GA4 の推移、export-wxr の出力を資料として渡す
- サイト一式は tools/package-site で切り出して渡す。core・vendor・tools・deploy と sites/<slug> だけを入れ、ほかのサイトのファイル・slug・ドメインを含めない。
  そのサイト用の README（ローカルでの起動手順、さくらへのデプロイ手順、引き継ぎで書き換える項目）を生成する。
  ドメインは独自ドメインなので、そのまま買い手に移管できる（サブドメインの移転や 301 は要らない）

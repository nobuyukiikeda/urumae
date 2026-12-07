# フェーズ3：デプロイ手順書とスクリプトの作成

docs/deploy-sakura-winscp.md と、deploy/ 配下のスクリプトを作成してください。
作業する PC は Windows です。

## 手順書に書くこと

### 1. さくらのコントロールパネルでの作業
- 独自ドメイン（kikinzoku 用）と、共通ドメインのサブドメインの追加
- ドキュメントルートを sites/<slug>/public に設定する方法。
  ~/www 配下にしか置けない場合の配置方法と、public 以外が Web から見えないことの確認方法
  （ブラウザで core/ や sites/<slug>/site.yml の URL を開き、403 か 404 になることを確かめる）
- 無料 SSL の有効化と、http から https へのリダイレクト
- PHP バージョンの選択：コントロールパネルで PHP 8.3 以上を選ぶ手順（メニューの場所、選んだ後の反映の確認方法）。
  8.3 未満のままだと core/php_check.php が「PHP 8.3 以上が必要です」と表示して止まることも書く。
  SSH の `php -v` と、Web 側の PHP（CLI と Web でバージョンが違う場合がある）の両方を確認する手順を入れる
- SSH の有効化

### 2. WinSCP の設定
- SFTP での接続設定と、鍵認証の作り方（PuTTYgen を使う手順）
- 接続情報をセッションとして保存する方法。
  パスワードや秘密鍵はリポジトリに含めないこと（.gitignore にも追加する）

### 3. アップロード
- 初回のアップロードの前に、サンプル記事を削除する
  - `php tools/remove-samples.php <slug> --dry-run` で削除する記事と、サンプルへのリンクが残っている記事を確認する
  - `php tools/remove-samples.php <slug>` で削除する（index.json と state/live.json も作り直される）。リンクが残っていれば直す
  - 削除と state/live.json の変更を git にコミットする
  - サンプル記事（sample-）が published のままだと、validate --deploy がアップロードを止める
- 初回のアップロード
- 2回目以降の差分同期（ローカルからリモートへの一方向）
- 除外するもの：.git、.gitignore、.claude、deploy（last-deployed/ を含む）、docs、prompts、tests、ideas.yml、keywords.yml、cache/ の中身（ただし下記を除く）
- アップロードするもの：sites/<slug>/cache/index.json と sites/<slug>/state/live.json。
  公開判定はローカルで行い、その結果をこの2つのファイルで送る（サーバーでは判定し直さない。本番では index.json が無いと記事が 503 になる）
- パーミッション（PHP ファイル 604、ディレクトリ 705）

### 4. 公開後の確認チェックリスト
- トップ、記事、カテゴリ、タグ、検索、ツールページ、404 の表示
- sitemap.xml と robots.txt
- 未来日付の記事が表示されないこと
- サンプル記事（/posts/sample-…/）が表示されないこと
- sites/<slug>/cache/index.json がアップロードされていること（無いと記事が 503 になる）
- 本番サーバーに MF_ENV=development を設定していないこと（未設定なら本番モード）
- site.yml、content/、cache/、state/ に Web からアクセスできないこと

### 5. Search Console と GA4 の設定
- 公開初日に設定する手順
- sitemap.xml の送信

### 6. AdSense（広告を ON にするサイトのみ）
- サイトの追加、ads.txt の設置、site.yml の ads.mode の切り替え

### 7. ドメイン移転と売却の手順
- tools/redirect-map の使い方と、移転後に Search Console で行う作業（アドレス変更ツール）
- 売却時に渡す資料（tools/stats、export-wxr、Search Console と GA4 の推移）と、SPEC.md「11. 売却時の引き継ぎ事項」

## 作成するスクリプト
- deploy/winscp-sync.txt：WinSCP のスクリプトモード用。保存済みのセッション名を参照して接続し、
  除外ルールを付けて synchronize remote を実行する
- deploy/deploy.bat：ダブルクリックで、次の順に実行する
  1. 全サイトの `php tools/build-index.php <slug>`（必ず実行。省略できないようにする）
  2. 全サイトの `php tools/validate.php <slug> --deploy`。1サイトでも終了コード 1 なら、その出力を表示してアップロードしない
     （止まるのは、公開中の記事のエラー・固定ページの slug の衝突・index.json の問題・前回のデプロイ時は表示できたのに今回ブロックされる記事、のどれかがあるときだけ。
     draft・予約中の記事のエラーは一覧が出るだけで先に進む）
  3. winscp.com /script=winscp-sync.txt
  4. アップロードが成功したら `php tools/mark-deployed.php --all`（各サイトの index.json を deploy/last-deployed/<slug>.index.json に控える。
     次回の validate --deploy の比較に使う。控えがない初回は比較しない）と、deploy/last-deploy.txt の更新
  - プレビュー（-preview）のときは 1・2 と差分の表示だけを行い、mark-deployed は実行しない
- いきなり本番に同期しないよう、deploy.bat に「プレビュー（-preview）で差分だけ表示する」モードを付ける

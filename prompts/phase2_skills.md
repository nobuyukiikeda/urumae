# フェーズ2：Claude Code スキルの作成

docs/SPEC.md の「3. スパムポリシーへの対策」と「9. Claude Code スキル」に沿って、
.claude/skills/ にスキルを作成してください。

## 共通方針
- 機械的な作業（雛形のコピー、類似チェック、日付の割り振り、検証）は tools/ のスクリプトに任せる。
  LLM は中身を考える部分だけを担当する
- SKILL.md は短く書く。テンプレート、採点基準、例は別ファイルに分け、必要なときだけ読ませる
- 読み込むファイルを最小限にするよう、各スキルに明記する。記事の本文を全件読み込まない
  （既存記事の把握は index.json のタイトル・カテゴリ・タグで行う）
- site.yml の neutrality_rules と style は、執筆系のスキルで必ず守る

## 作成するスキル

### new-site <slug> <テーマ>
- tools/new-site で雛形を作る
- コンセプト、ペルソナ（顕在層・潜在層）、カテゴリ5〜8個、キーワード10〜30個、切り口、
  固定ページの文面を作り、site.yml / keywords.yml / content/pages に書く
- 検索ボリュームは推測しない。主要キーワードの一覧を出し、
  ラッコキーワードや Google キーワードプランナーで調べた数値を私が貼り付けたら priority を調整する、という手順にする

### plan-ideas <slug> [件数]
- 読むもの：site.yml、keywords.yml、ideas.yml、index.json（タイトル一覧）だけ
- 「キーワード × 切り口 × 顕在/潜在」でネタを作る。priority が high のキーワードを優先する
- 1件ごとに tools/similar で既存の記事・ネタとの重複を確認し、類似していればネタを変える
- ideas.yml に追記する（title案、keyword、angle、category、想定type、狙う読者）
- 切り口が尽きたら、新しいキーワードや角度の候補を提案して止まる（勝手に keywords.yml を変えない）

### write-articles <slug> <本数>
1本ずつ、次の手順を繰り返す。
1. ideas.yml の status=idea から1件選び、status を writing にする。tools/similar で最終確認する
2. type を決める。数値・制度・価格・仕様・税金・法律に触れるなら research、考え方やコツが中心なら column。
   site.yml の ymyl=true のサイト、または research_categories に含まれるカテゴリなら必ず research
3. research の場合は Web で調査し、実際に確認した URL だけを sources に書く。
   出典を付けられない数値は書かないか、「目安」とぼかす
4. 独自の要素を最低1つ、できれば2つ入れる（SPEC.md の 3-4 を参照）
5. モデルケースは「モデルケース」「想定例」と明示する。体験談・口コミ・レビューのようには書かない
6. セルフチェック：4項目を各5点で採点して quality に記録する。
   quality_threshold 未満なら弱い項目を直して採点し直す。2回直しても届かなければ、draft のまま次の記事へ進む
7. status=draft で保存し、ideas.yml を done にする（不合格の場合は failed にし、理由を書く）
8. 全部終わったら、本数・合格数・不合格の理由を一覧で報告する

### publish-plan <slug>
- tools/validate を実行し、エラーがあれば一覧を出して止まる
- tools/schedule --dry-run の結果（どの記事を何日に公開するか）を表示し、私の承認を待つ
- 承認後に本実行する。1サイト1日1本を超える割り振りは行わない

### deploy-prep
- 全サイトで `php tools/build-index.php <slug>` と `php tools/validate.php <slug> --deploy` を必ず実行する
  （アップロードする cache/index.json と state/live.json を最新にするため。省略させない）
- validate --deploy が終了コード 1 のサイトがあれば、止める理由（公開中の記事のエラー、固定ページの slug の衝突、index.json の問題、
  前回のデプロイ時は表示できたのに今回ブロックされる記事）を一覧で示し、「deploy.bat を実行しないでください」と案内して止まる
- draft・予約中の記事のエラーは一覧に出すだけで、デプロイは止めない
- build-index で state/live.json が変わったら、その変更も git にコミットするよう案内する
- 前回のデプロイ以降に変更されたファイルの一覧を出す（前回の日時は deploy/last-deploy.txt に記録する）
- 最後に「deploy/deploy.bat を実行してください」と案内する

## 確認
sites/kikinzoku で plan-ideas を10件、write-articles を3本実行し、動作と出力を報告してください。
作成した3本は draft のままにしてください。

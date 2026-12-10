---
name: write-articles
description: ideas.yml のネタから記事を調査・執筆し、セルフチェックで採点して draft として保存する。「write-articles <本数>」で使う（slug を省略すると作業対象のサイト。「write-articles <slug> <本数>」も可）。公開（published）にはしない。
argument-hint: [slug] <本数>
---

# write-articles [slug] <本数>

ネタの状態管理・雛形・類似チェック・検証は tools に任せる。あなたは調査と執筆と採点だけを行う。
**記事は必ず status: draft のまま保存する。published にしない・published_at を入れない**（公開は publish-plan で行う）。

## 対象サイト（最初に必ず）
- 引数が数字1つだけなら本数。slug は省略されている
- slug が指定されたら、そのサイトを使う（.mf-site は変えない。`use-site <slug>` は実行しない）
- slug が無ければ `php tools/use-site.php` を実行して対象を確かめる
  （.mf-site → sites/ にサイトが1つだけならそれ。決まらなければ出力の一覧を見せて、どのサイトか聞いて止まる）
- **作業を始める前に「対象サイト：<サイト名>（<slug>）」と表示する**。以下の `<slug>` は、ここで確かめた slug をそのまま渡す

## 読むもの（これ以外は読まない。既存記事の本文は全件読まない）
- `sites/<slug>/site.yml` の concept、personas、neutrality_rules、style、research_categories、ymyl、categories、quality_threshold
- `php tools/ideas.php <slug> list --status=idea`
- 執筆前に1回ずつ：[writing.md](writing.md)（書き方・独自性・モデルケース）、[scoring.md](scoring.md)（採点基準）
- 内容が重なりそうな既存記事があるときだけ、その記事の見出し（`## ` の行）を Grep で確認してよい

## 1本ごとの手順（本数ぶん繰り返す）
1. **選ぶ**：status=idea から1件選ぶ。`[順N]` の付いたネタ（ideas.yml の order）があれば、**N の小さい順に必ずそれを選ぶ**。
   order の付いたネタが無くなったら、keywords.yml の priority が高いもの、まだ記事がないキーワードを優先する。
   （list は order の小さい順に並ぶ。order は公開する順でもあり、schedule がこの順で割り振る）
   英小文字・ハイフンの slug を決め、`php tools/ideas.php <slug> start <id> --slug=<記事slug>` を実行する。
   status が writing になり、`content/posts/<年>/<記事slug>.md` に draft の雛形ができる。
   終了コード 2（既存記事と似すぎ）なら `finish <id> --result=failed --reason="…"` にして次のネタへ
2. **type を決める**：start の出力に「必ず research」と出たら research。そうでなければ、数値・制度・価格・仕様・税金・法律に
   触れるなら research、考え方やコツが中心なら column
3. **調べる**（research は必須、column も数値や制度に触れるなら）：Web で調べ、実際に開いて内容を確認した URL だけを sources に書く。
   公的機関・業界団体・公表ページを優先する。出典を付けられない数値は書かないか「目安」とぼかす
4. **書く**：writing.md に沿って、雛形の front matter（description、tags、type、sources）と本文を書く。
   site.yml の neutrality_rules と style は必ず守る。独自の要素を最低1つ、できれば2つ入れる。
   front matter の summary（3〜4項目）と、本文の囲み（2〜4個）も書く（writing.md の「囲み」）。
   **字数はネタの length を目標にする**（start の出力に表示される。short 1,000〜1,500字／standard 2,000〜3,000字／long 3,000字以上）。
   水増しは禁止（writing.md の「字数と水増し」）。目標に届かないときは、読者の役に立つ情報（条件別の分岐、具体例、注意点など）を足す。
   それが無理なら `php tools/ideas.php <slug> set <id> --length=short` にして、短いまま出す
5. **採点する**：scoring.md で4項目を各5点で採点し、front matter の quality に書く（total は4項目の合計）。
   total が quality_threshold 未満なら、低い項目を直して採点し直す（最大2回）
6. **検証する**：`php tools/validate.php <slug>` を実行し、この記事の行だけ見る。
   エラー（警告ではない）が出たら直す。警告（短め・実体験風・中立性）も原則として直す
7. **記録する**：合格なら `php tools/ideas.php <slug> finish <id> --result=done`。
   2回直しても合格ラインに届かなければ draft のまま残し、`finish <id> --result=failed --reason="弱い項目と理由"`

## 最後の報告
`php tools/list-posts.php <slug> --status=draft` を実行したうえで、一覧で報告する：
本数、合格数、各記事（slug、type、length と実際の字数、quality の内訳、独自の要素、sources の数）、
length を short に変えた記事とその理由、不合格の記事と理由、validate に残った警告（サイト全体の警告を含む）。

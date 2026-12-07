---
name: plan-ideas
description: サイトの記事ネタを「キーワード × 切り口 × 顕在/潜在」で作り、既存の記事・ネタとの重複を確認して ideas.yml に追記する。「plan-ideas [件数]」で使う（slug を省略すると作業対象のサイト。「plan-ideas <slug> [件数]」も可）。
argument-hint: [slug] [件数（省略時 10）]
---

# plan-ideas [slug] [件数]

重複チェックと ideas.yml への書き込みは `tools/ideas.php` に任せる。あなたはタイトル案を考えるだけ。

## 対象サイト（最初に必ず）
- 引数が数字1つだけなら件数。slug は省略されている
- slug が指定されたら、そのサイトを使う（.mf-site は変えない。`use-site <slug>` は実行しない）
- slug が無ければ `php tools/use-site.php` を実行して対象を確かめる
  （.mf-site → sites/ にサイトが1つだけならそれ。決まらなければ出力の一覧を見せて、どのサイトか聞いて止まる）
- **作業を始める前に「対象サイト：<サイト名>（<slug>）」と表示する**。以下の `<slug>` は、ここで確かめた slug をそのまま渡す

## 読むもの（これ以外は読まない。記事の本文は開かない）
- `sites/<slug>/site.yml` の concept、personas、neutrality_rules、categories、research_categories
- `php tools/ideas.php <slug> coverage`（キーワードごとの記事数・ネタ数・使った切り口、切り口の候補、長さの配分）
- `php tools/list-posts.php <slug>`（既存記事のタイトル一覧。index.json から出す）
- `php tools/ideas.php <slug> list --status=idea`（未着手のネタ）

## 手順
1. 上の4つを確認し、件数（省略時 10）だけネタを作る
2. キーワードの選び方：priority high で、記事・ネタが少ないものから。同じキーワードは同じ回で2件まで。
   high が尽きたら mid。low は使わない
3. 1件ずつ「キーワード × 切り口（coverage にまだ出ていないもの）× 顕在/潜在」を決め、タイトル案を作る
   - タイトルにキーワードの語を自然に含める。32〜40字程度。読者の悩みが分かる言い方にする
   - neutrality_rules に反するネタ（ランキング、おすすめ業者、「今が売り時」）は作らない
   - 体験談・口コミ・レビュー風のネタは作らない
4. **length（字数の目標）を検索意図から決める**。字数は記事ごとに決め、一律にしない
   - short（1,000〜1,500字）：答えがシンプルで、長く書くと水増しになるもの（「〇〇は売れる？」で答えが一言で済み、補足が少ないもの）
   - standard（2,000〜3,000字）：通常の記事
   - long（3,000字以上）：比較・手順・条件分岐が多いもの（売り方の比較、手続きの流れ、状況別の判断）
   - 配分：standard と long の合計が、サイト全体（公開済み＋予約中＋ネタ）の半数以上になるようにする。
     coverage と add の出力の「長さの配分」を見て、下回りそうなら standard・long のネタを先に作る
5. 追加する：
   ```
   php tools/ideas.php <slug> add --title="…" --keyword="…" --angle=… --layer=顕在|潜在 --category=… --length=short|standard|long --type=research|column --reader="…"
   ```
   - `--keyword` は keywords.yml の表記どおり。`--reader` は狙う読者を1文で
   - `--type`：数値・制度・価格・仕様・税金・法律に触れるなら research、考え方やコツなら column
   - 終了コード 2（似すぎ）→ 別の切り口か別のキーワードで作り直す
   - 終了コード 3（似たものがある）→ 検索意図が明らかに違うときだけ `--accept-similar` を付ける。迷ったら作り直す
   - 終了コード 4（short を足すと半数を下回る）→ short でよいか見直すか、先に standard・long のネタを足す
   - 終了コード 1 → メッセージに従って直す（keywords.yml に無いキーワードは使わない）
6. 件数に達したら `php tools/ideas.php <slug> list --status=idea` を表示して報告する

## 切り口が尽きたら
high・mid のキーワードで使える切り口がなくなったら、そこで止まる。keywords.yml は変更しない。
代わりに「追加したいキーワード案（カテゴリ・priority 案つき）」と「新しい切り口案」をそれぞれ5〜10個提案し、
ユーザーに keywords.yml への追加を判断してもらう。

## 報告
追加した件数、ネタ一覧（#id、キーワード、切り口、層、length、タイトル）、長さの配分、作り直した件数とその理由。

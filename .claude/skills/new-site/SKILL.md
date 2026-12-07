---
name: new-site
description: 新しいメディアサイトの雛形を作り、コンセプト・ペルソナ・カテゴリ・キーワード・固定ページを書く。「new-site <slug> <テーマ>」で使う。
argument-hint: <slug> <テーマ>
---

# new-site <slug> <テーマ>

雛形のコピーと token の生成は tools に任せる。あなたは中身（設定値と文面）だけを考える。

## 読むもの（これ以外は読まない）
- docs/SPEC.md の「3.」と「7.」だけ（Grep で見出しを探し、その範囲だけ Read）
- 作った sites/<slug>/ の site.yml、keywords.yml、content/pages/*.md
- 書き方の基準：同じフォルダの [guide.md](guide.md)

## 手順
1. `php tools/new-site.php <slug>` を実行する（既にあれば止まって報告）
2. guide.md を読み、site.yml を埋める：name、tagline、domain（未定なら example.com のまま）、concept、
   personas（顕在層・潜在層 各2〜5）、neutrality_rules、ymyl、research_categories、categories（5〜8個）、
   operator、theme、tools（作るなら spec だけ書く）、style（4〜6行）。preview_token と slug は変えない
3. keywords.yml を埋める：カテゴリ slug ごとに、キーワードを合計10〜30個。priority は仮置きでよい
4. content/pages の about / privacy / disclaimer / contact をサイトに合わせて書き換える。
   about には guide.md の「必ず入れる文」を入れる
5. `php tools/build-index.php <slug>` と `php tools/validate.php <slug>` を実行し、エラーがあれば直す
6. 報告する（下記）

## 検索ボリュームについて
数値を推測で書かない。報告の最後に、主要キーワードの一覧をコピーしやすい形（1行1キーワード）で出し、
「ラッコキーワードや Google キーワードプランナーで調べた月間検索数を貼り付けてください。priority を調整します」と案内して止まる。
数値が貼られたら、keywords.yml の priority だけを更新する（目安：競合が強い大キーワードは low、
ロングテールで検索数があるものは high）。

## 報告
作ったファイル、カテゴリ一覧、キーワード数、validate の結果、主要キーワード一覧。

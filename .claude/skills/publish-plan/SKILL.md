---
name: publish-plan
description: 合格した draft に公開日を割り振る。validate → schedule --dry-run → ユーザーの承認 → 本実行。「publish-plan」で使う（slug を省略すると作業対象のサイト）。
argument-hint: [slug] [開始日 YYYY-MM-DD] [時刻 HH:MM]
disable-model-invocation: true
---

# publish-plan [slug] [開始日] [時刻]

日付の割り振りは `tools/schedule.php` が行う（1日 publish_per_day 本まで、site.yml の launch.date の日だけ launch.count 本まで、予約済みの日はスキップ）。
割り振る順は ideas.yml の order（小さいほど先）。order の無い記事はその後ろにファイル名順。
あなたは結果を見せて承認をもらうだけ。記事ファイルの日付や status を手で書き換えない。

## 対象サイト（最初に必ず）
- 引数が YYYY-MM-DD・HH:MM の形なら開始日・時刻。slug は省略されている
- slug が指定されたら、そのサイトを使う（.mf-site は変えない。`use-site <slug>` は実行しない）
- slug が無ければ `php tools/use-site.php` を実行して対象を確かめる
  （.mf-site → sites/ にサイトが1つだけならそれ。決まらなければ出力の一覧を見せて、どのサイトか聞いて止まる）
- **作業を始める前に「対象サイト：<サイト名>（<slug>）」と表示する**。承認を求めるときも、どのサイトの予約かを添える。
  以下の `<slug>` は、ここで確かめた slug をそのまま渡す

## 読むもの
ツールの出力だけ。記事の本文は読まない。

## 手順
1. `php tools/validate.php <slug>` を実行する。
   - エラーがあれば、記事ごとにエラーの一覧を出して**止まる**。
     エラーのある記事は schedule の対象にならないことを伝え、
     「直してから再実行する」か「エラーのある記事は対象外のまま進める」かをユーザーに聞く
   - エラーがなければ（または、ユーザーが対象外のまま進めると答えたら）次へ
2. 開始日：指定がなければ明日、時刻は 08:00。
   `php tools/schedule.php <slug> --start=<開始日> --time=<時刻> --dry-run` を実行し、
   どの記事を何日の何時に公開するかを表で示す
3. 「<サイト名>（<slug>）をこの予定で予約してよいですか？」と聞き、**ユーザーが承認するまで本実行しない**
4. 承認されたら `--dry-run` を外して同じコマンドを実行する。dry-run と結果が違えば報告する
5. 案内：予約した記事が本番に出るには、deploy-prep → deploy/deploy.bat でのアップロードが必要
   （サーバーでは判定し直さないため、index.json を作り直してアップロードする）

## 守ること
- 1サイト1日 publish_per_day 本（launch.date の日は launch.count 本）を超える割り振りをしない（schedule.php に任せ、手で日付を足さない）
- quality 不合格や validate エラーの記事を公開しない

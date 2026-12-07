---
name: use-site
description: 作業対象のサイトを切り替える・確かめる。「use-site <slug>」で切り替え、「use-site」で現在のサイトを表示する。記録はローカルの .mf-site（git 管理外）。
argument-hint: [slug]
disable-model-invocation: true
---

# use-site [slug]

記録と表示は `tools/use-site.php` が行う。あなたは実行して結果を伝えるだけ。

## 手順
- slug を指定されたら `php tools/use-site.php <slug>` を実行し、「作業対象のサイトを <サイト名>（<slug>）にしました」と伝える。
  サイトが無いとエラーになったら、出力のサイトの一覧を見せて止まる（新しく作るなら /new-site）
- slug がなければ `php tools/use-site.php` を実行し、現在の対象サイトと、決まった理由（.mf-site で選択中／サイトが1つだけ）、サイトの一覧を伝える
- 「選択を外して」と言われたら `php tools/use-site.php --clear`

## 補足（聞かれたら伝える）
- slug を受け取るツールとスキル（/plan-ideas、/write-articles、/publish-plan）は、slug を省略すると
  「引数の slug → .mf-site → sites/ にサイトが1つだけならそれ」の順で対象を決める。どれもなければエラー
- .mf-site はこの PC だけの設定。git にもサーバーにも上げない

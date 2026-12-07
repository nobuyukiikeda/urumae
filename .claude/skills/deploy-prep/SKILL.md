---
name: deploy-prep
description: デプロイ前の準備。全サイトで build-index と validate --deploy を実行し、アップロードしてよいかを判定して、前回のデプロイからの変更ファイルを一覧にする。「deploy-prep」で使う。
disable-model-invocation: true
---

# deploy-prep

判定はすべて tools が行う。あなたは実行して結果をまとめるだけ。記事やファイルを直さない（直すかどうかはユーザーが決める）。
**build-index と validate --deploy は、どのサイトも省略しない**（アップロードする cache/index.json と state/live.json を最新にするため）。

## 手順
1. 対象サイト：`sites/` の下で site.yml があるフォルダ（`_template` は除く）
2. サイトごとに、順に実行する：
   ```
   php tools/build-index.php <slug>
   php tools/validate.php <slug> --deploy
   ```
   build-index が失敗したサイトは「index.json の問題」として止める理由に入れる
3. validate --deploy の終了コードが 1 のサイトが1つでもあれば：
   - サイトごとに、止める理由を一覧で示す（出力の「アップロードを止める理由」の部分）：
     公開中の記事のエラー／固定ページの slug の衝突／index.json の問題／
     前回のデプロイ時は表示できたのに今回ブロックされる記事（対象と理由）／
     published のサンプル記事（sample-。`php tools/remove-samples.php <slug>` で削除するよう案内する。削除はユーザーの判断で行う）
   - 「**deploy.bat を実行しないでください**」と案内して止まる（4〜6 は行わない）
4. draft・予約中の記事のエラーは「参考：公開前の記事のエラー」として一覧に出すだけにする（デプロイは止めない）
5. `git status --short -- sites/*/state/live.json` を確認し、変更があれば
   「state/live.json が更新されました。git にコミットしてください（公開済みの記録です）」と案内する
6. `php tools/changed-files.php` で、前回のデプロイ（deploy/last-deploy.txt）以降に更新されたアップロード対象を一覧にする。
   記録がない初回は、その旨と対象の件数を示す
7. 最後に「**deploy/deploy.bat を実行してください**（先に `deploy.bat -preview` で差分を確認できます）」と案内する

## 報告の形
- サイトごとに：記事数（index.json）、判定（OK／止める）、止める理由、公開前の記事のエラー数
- live.json の変更の有無
- 変更ファイルの一覧（多ければ件数とフォルダ別の内訳）

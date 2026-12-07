# 同梱しているサードパーティ製ライブラリ

`vendor/` に次のライブラリを同梱しています（composer は使わず、GitHub のタグ版ソースをそのまま配置）。
`vendor/autoload.php` は media-factory 側で書いた最小のオートローダーです。

| ライブラリ | バージョン | ライセンス | 入手元 | 配置先 | 用途 |
|---|---|---|---|---|---|
| erusev/parsedown | 1.7.4 | MIT | https://github.com/erusev/parsedown/releases/tag/1.7.4 | vendor/erusev/parsedown | Markdown 変換 |
| symfony/yaml | 6.4.13 | MIT | https://github.com/symfony/yaml/releases/tag/v6.4.13 | vendor/symfony/yaml | YAML の読み込み |
| symfony/polyfill-ctype | 1.31.0 | MIT | https://github.com/symfony/polyfill-ctype/releases/tag/v1.31.0 | vendor/symfony/polyfill-ctype | symfony/yaml の依存 |
| symfony/deprecation-contracts | 3.5.0 | MIT | https://github.com/symfony/deprecation-contracts/releases/tag/v3.5.0 | vendor/symfony/deprecation-contracts | symfony/yaml の依存 |

- 各ライブラリの LICENSE ファイルは、配置先のディレクトリにそのまま残しています。
- symfony/yaml からは、使わない `Command/`（yaml-lint コマンド。symfony/console が必要）と `Resources/`（bin スクリプト）を削除しています。
- 著作権表示
  - Parsedown：Copyright (c) 2013-2018 Emanuil Rusev, erusev.com
  - symfony/*：Copyright (c) Fabien Potencier

## PHP 8.3 での確認

2026-12-07 に PHP 8.3.36 で確認しました。

- `php -d error_reporting=-1 -l` で全ファイルを構文チェックし、警告は出ませんでした。
- `tests/run.php` を `E_ALL` で実行しました。テスト中に出た Deprecated・Notice・Warning は、0件でした。
  - `tests/run.php` 自体がエラーハンドラーで警告を数え、1件でも出ればテスト失敗にします。

## 更新するとき

1. 新しいタグのソースを取得して、配置先を差し替える
2. 上の表のバージョンを書き換える
3. `php tests/run.php` で、テストと警告0件を確認する

symfony/yaml を 7.x に上げる場合は、依存の構成を確認してください（7.x は PHP 8.2 以上が必要で、8.3 の要件は満たしています）。

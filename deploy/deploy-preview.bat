@echo off
rem プレビュー：build-index と validate --deploy を実行し、変更ファイルと WinSCP の差分を表示するだけ（サーバーは変更しない）
call "%~dp0deploy.bat" -preview

@echo off
chcp 65001 >nul
rem デプロイ：ダブルクリックで実行する。差分だけ見るときは deploy-preview.bat
rem 中身は deploy\deploy.php（build-index → validate --deploy → WinSCP → mark-deployed）
cd /d "%~dp0.."
where php >nul 2>nul
if errorlevel 1 goto nophp
php deploy\deploy.php %*
set RC=%ERRORLEVEL%
echo.
if "%RC%"=="0" goto ok
echo 止まりました。上のメッセージを確認してください。終了コード %RC%
goto end
:ok
echo 終わりました。
goto end
:nophp
echo PHP が見つかりません。PHP 8.3 以上をインストールして、PATH を通してください。
set RC=1
:end
pause
exit /b %RC%

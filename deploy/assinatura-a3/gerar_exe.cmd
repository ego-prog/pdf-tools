@echo off
rem Monta o AssinarTiroATiro.exe e instala (docs/estudos/assinatura-a3.md). Usa o ambiente %USERPROFILE%\assinar-a3 do teste.
set "D=%USERPROFILE%\assinar-a3"
cd /d "%D%" || goto erro

echo [1/5] Copiando o programa do servidor...
scp ego@tiroserver.local:/var/www/projetos/pdf-tools/deploy/assinatura-a3/assinar.py "%D%\assinar.py" || goto erro

echo [2/5] Instalando o PyInstaller...
"%D%\Scripts\python.exe" -m pip install --quiet pyinstaller || goto erro

echo [3/5] Montando o .exe (leva alguns minutos)...
"%D%\Scripts\python.exe" -m PyInstaller --noconfirm --log-level WARN --onefile --noconsole --name AssinarTiroATiro --collect-all pkcs11 --collect-all pyhanko --collect-all pyhanko_certvalidator --collect-all reportlab --distpath "%D%\exe" --workpath "%D%\montagem" --specpath "%D%\montagem" "%D%\assinar.py" || goto erro

echo [4/5] Instalando...
"%D%\exe\AssinarTiroATiro.exe"

echo [5/5] Enviando o .exe ao sistema (para baixar em outros computadores)...
scp "%D%\exe\AssinarTiroATiro.exe" ego@tiroserver.local:/var/www/projetos/tiroAtiro/deploy/assinatura-a3/dist/ || goto erro
echo.
echo Pronto. O arquivo para levar a outros computadores: %D%\exe\AssinarTiroATiro.exe
pause
exit /b 0

:erro
echo.
echo FALHOU no passo acima. Copie a mensagem e mande no chat.
pause
exit /b 1

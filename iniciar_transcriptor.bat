@echo off
cd /d "%~dp0"
echo Iniciando Transcriptor Local Sumapaz (http://127.0.0.1:8765)...
echo La primera vez descargara el modelo de Hugging Face (puede tardar unos minutos).
python tools\transcriber_local.py
pause

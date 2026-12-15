@echo off
cd /d "%~dp0"
echo Iniciando Bot Autonomo de Reuniones Sumapaz (segundo plano, sin ventanas ni audio)...
python tools\bot_reuniones.py
pause

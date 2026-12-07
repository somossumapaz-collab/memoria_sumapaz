@echo off
cd /d "%~dp0"
echo Iniciando Puente IA Sumapaz en http://127.0.0.1:8765...
python tools\ia_bridge_local.py
pause

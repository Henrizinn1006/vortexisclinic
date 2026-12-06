@echo off
cd /d "%~dp0"
echo Vortexis Clinic 2.0
echo Iniciando PHP e MySQL locais para o site e o sistema.
powershell -NoProfile -ExecutionPolicy Bypass -File "%~dp0INICIAR-SISTEMA.ps1"
pause

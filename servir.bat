@echo off
REM ---------------------------------------------------------------------------
REM  Arranca el aplicativo con el PHP de Laragon.
REM
REM  POR QUE EXISTE ESTE ARCHIVO
REM  En esta maquina hay dos PHP instalados y el de XAMPP es el que resuelve
REM  primero en el PATH:
REM
REM     XAMPP    PHP 8.2.12   post_max_size = 40M    <- rechaza el archivo de micro
REM     Laragon  PHP 8.3.33   post_max_size = 2G     <- lo admite sin problema
REM
REM  El archivo de microbiologia pesa unos 42 MB, asi que con el de XAMPP el
REM  navegador recibe "The POST data is too large" antes de que la pagina
REM  alcance a ver nada. Este archivo arranca el servidor con el de Laragon.
REM
REM  Ojo: no sirve hacer "php -d post_max_size=256M artisan serve". Ese comando
REM  lanza un proceso hijo (php -S) al que NO le pasa los parametros
REM  (ver ServeCommand.php:200-212 de Laravel). Por eso aqui se arranca el
REM  servidor directamente.
REM
REM  Uso:  doble clic, o desde la consola:  servir.bat
REM  Para detenerlo: Ctrl+C
REM ---------------------------------------------------------------------------

setlocal

set PHP=C:\laragon\bin\php\php-8.3.33-Win32-vs16-x64\php.exe
set HOST=127.0.0.1
set PUERTO=8000
set ROUTER=vendor\laravel\framework\src\Illuminate\Foundation\resources\server.php

if not exist "%PHP%" (
    echo No se encontro el PHP de Laragon en:
    echo   %PHP%
    echo Si actualizo Laragon, ajuste la ruta de la variable PHP en este archivo.
    pause
    exit /b 1
)

if not exist "%ROUTER%" (
    echo Ejecute este archivo desde la carpeta del proyecto.
    pause
    exit /b 1
)

echo.
echo   ProAHUV en http://%HOST%:%PUERTO%
for /f "delims=" %%v in ('"%PHP%" -r "echo PHP_VERSION;"') do echo   PHP %%v ^(Laragon^)
for /f "delims=" %%l in ('"%PHP%" -r "echo ini_get(''post_max_size'');"') do echo   Limite de subida: %%l
echo   Ctrl+C para detener
echo.

"%PHP%" -S %HOST%:%PUERTO% -t public "%ROUTER%"

endlocal

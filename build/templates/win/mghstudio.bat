@echo off
setlocal
for %%I in ("%~dp0..") do set "MGH_INSTALL_DIR=%%~fI"
set "PHPRC=%MGH_INSTALL_DIR%\runtime\php"
set "PHP_INI_SCAN_DIR="
"%MGH_INSTALL_DIR%\runtime\php\php.exe" "%MGH_INSTALL_DIR%\mghstudio\index.php" %*
exit /b %ERRORLEVEL%

@echo off
setlocal EnableExtensions

REM ============================================================
REM Kyna Quiz Platform - Full System Starter
REM Starts: Docker MySQL + Redis, Node WebSocket, Yii2 PHP backend
REM Location: D:\eWeb\Yii2\start.bat
REM ============================================================

set "ROOT=%~dp0"
set "WEBLEARN=%ROOT%weblearn"
set "WEBSOCKET=%ROOT%websocket"
set "WS_PORT=3001"
set "PHP_PORT=8080"

cd /d "%ROOT%"

echo.
echo ========================================
echo   Kyna Quiz Platform - Starting System
echo ========================================
echo Root: %ROOT%
echo.

if not exist "%WEBLEARN%\runtime" mkdir "%WEBLEARN%\runtime"
if not exist "%WEBSOCKET%" (
    echo [ERROR] Missing websocket directory: %WEBSOCKET%
    pause
    exit /b 1
)
if not exist "%WEBLEARN%" (
    echo [ERROR] Missing weblearn directory: %WEBLEARN%
    pause
    exit /b 1
)

REM ------------------------------------------------------------
REM 1) Start Docker services: MySQL + Redis
REM ------------------------------------------------------------
echo [1/4] Starting Docker services MySQL + Redis...
docker compose up -d
if errorlevel 1 (
    echo.
    echo [ERROR] Docker compose failed. Please make sure Docker Desktop is running.
    pause
    exit /b 1
)
echo [OK] Docker services started.
echo.

REM ------------------------------------------------------------
REM 2) Start WebSocket server if port is free
REM ------------------------------------------------------------
echo [2/4] Checking WebSocket port %WS_PORT%...
powershell -NoProfile -ExecutionPolicy Bypass -Command "if (Get-NetTCPConnection -LocalPort %WS_PORT% -State Listen -ErrorAction SilentlyContinue) { exit 0 } else { exit 1 }"
if errorlevel 1 (
    echo [START] WebSocket server on http://localhost:%WS_PORT%
    start "Kyna WebSocket :%WS_PORT%" /min cmd /k "cd /d "%WEBSOCKET%" && npm start 1^> server.out.log 2^> server.err.log"
    timeout /t 2 /nobreak >nul
) else (
    echo [SKIP] Port %WS_PORT% already listening. WebSocket may already be running.
)
echo.

REM ------------------------------------------------------------
REM 3) Start Yii2 PHP backend if port is free
REM ------------------------------------------------------------
echo [3/4] Checking Yii2 backend port %PHP_PORT%...
powershell -NoProfile -ExecutionPolicy Bypass -Command "if (Get-NetTCPConnection -LocalPort %PHP_PORT% -State Listen -ErrorAction SilentlyContinue) { exit 0 } else { exit 1 }"
if errorlevel 1 (
    echo [START] Yii2 backend on http://localhost:%PHP_PORT%
    start "Kyna Yii2 Backend :%PHP_PORT%" /min cmd /k "cd /d "%WEBLEARN%" && php yii serve --port=%PHP_PORT% 1^> runtime\yii-serve.out.log 2^> runtime\yii-serve.err.log"
    timeout /t 3 /nobreak >nul
) else (
    echo [SKIP] Port %PHP_PORT% already listening. Yii2 backend may already be running.
)
echo.

REM ------------------------------------------------------------
REM 4) Quick health checks
REM ------------------------------------------------------------
echo [4/4] Quick health checks...
echo.

echo Docker containers:
docker compose ps
echo.

echo WebSocket health: http://localhost:%WS_PORT%/health
powershell -NoProfile -ExecutionPolicy Bypass -Command "try { $r=Invoke-WebRequest -Uri 'http://localhost:%WS_PORT%/health' -UseBasicParsing -TimeoutSec 5; Write-Host ('[OK] WebSocket HTTP ' + $r.StatusCode) } catch { Write-Host '[WARN] WebSocket health check failed:' $_.Exception.Message }"

echo Yii2 backend API: http://localhost:%PHP_PORT%/quizzes
powershell -NoProfile -ExecutionPolicy Bypass -Command "try { $r=Invoke-WebRequest -Uri 'http://localhost:%PHP_PORT%/quizzes' -UseBasicParsing -TimeoutSec 5; Write-Host ('[OK] Yii2 API HTTP ' + $r.StatusCode) } catch { Write-Host '[WARN] Yii2 API check failed:' $_.Exception.Message }"

echo.
echo ========================================
echo   System started
echo ========================================
echo Backend:    http://localhost:%PHP_PORT%
echo API test:   http://localhost:%PHP_PORT%/quizzes
echo WebSocket:  http://localhost:%WS_PORT%/health
echo.
echo Logs:
echo   %WEBSOCKET%\server.out.log
echo   %WEBSOCKET%\server.err.log
echo   %WEBLEARN%\runtime\yii-serve.out.log
echo   %WEBLEARN%\runtime\yii-serve.err.log
echo.

start "" "http://localhost:%PHP_PORT%"

echo You can close this window. Service windows are minimized.
pause
endlocal

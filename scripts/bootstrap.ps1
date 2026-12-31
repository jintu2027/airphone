$ErrorActionPreference = "Stop"
function Require-Command([string]$Name, [string]$Hint) {
    if (-not (Get-Command $Name -ErrorAction SilentlyContinue)) { throw "$Name is required. $Hint" }
}
Require-Command "php" "Install PHP 8.3+ and add it to PATH."
Require-Command "composer" "Install Composer 2."
Require-Command "node" "Install Node.js 20+."
Require-Command "npm" "Install Node.js 20+."
if (-not (Test-Path "backend")) { composer create-project laravel/laravel:^12.0 backend }
else { Write-Host "backend directory exists; skipping Laravel creation." }
if (-not (Test-Path "frontend")) { npm create vite@latest frontend -- --template vue-ts }
else { Write-Host "frontend directory exists; skipping Vite creation." }
Push-Location frontend
try { npm install; npm install element-plus pinia vue-router axios }
finally { Pop-Location }
if (-not (Test-Path "backend/.env") -and (Test-Path ".env.example")) { Copy-Item ".env.example" "backend/.env" }
if (Test-Path "backend/.env") {
    Push-Location backend
    try { php artisan key:generate }
    finally { Pop-Location }
}
Write-Host "Bootstrap completed."
Write-Host "Start infrastructure: docker compose up -d"
Write-Host "Start Laravel: cd backend; php artisan serve"
Write-Host "Start Vue: cd frontend; npm run dev"

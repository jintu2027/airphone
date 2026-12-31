$ErrorActionPreference = "Stop"
if (-not (Get-Command "node" -ErrorAction SilentlyContinue)) { throw "Install Node.js 20+." }
if (-not (Get-Command "npm" -ErrorAction SilentlyContinue)) { throw "Install npm." }
if (-not (Test-Path "frontend/package.json")) {
    if (Test-Path "frontend") { throw "frontend directory exists but is not a Vite project; inspect it before continuing." }
    npm create vite@latest frontend -- --template vue-ts
}
Push-Location frontend
try {
    npm install
    npm install element-plus pinia vue-router axios
} finally { Pop-Location }
Write-Host "Vue 3 + TypeScript frontend initialized."
Write-Host "Backend API runs in Docker Compose at the configured domain."

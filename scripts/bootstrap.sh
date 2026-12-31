#!/usr/bin/env bash
set -euo pipefail
command -v php >/dev/null || { echo "PHP 8.3+ is required"; exit 1; }
command -v composer >/dev/null || { echo "Composer 2 is required"; exit 1; }
command -v node >/dev/null || { echo "Node.js 20+ is required"; exit 1; }
command -v npm >/dev/null || { echo "npm is required"; exit 1; }
if [ ! -d backend ]; then composer create-project laravel/laravel:^12.0 backend; else echo "backend exists; skipping"; fi
if [ ! -d frontend ]; then npm create vite@latest frontend -- --template vue-ts; else echo "frontend exists; skipping"; fi
(cd frontend && npm install && npm install element-plus pinia vue-router axios)
if [ ! -f backend/.env ] && [ -f .env.example ]; then cp .env.example backend/.env; fi
if [ -f backend/.env ]; then (cd backend && php artisan key:generate); fi
echo "Bootstrap completed."
echo "Start infrastructure: docker compose up -d"
echo "Start Laravel: cd backend && php artisan serve"
echo "Start Vue: cd frontend && npm run dev"

#!/usr/bin/env bash
set -euo pipefail
command -v node >/dev/null || { echo "Node.js 20+ is required"; exit 1; }
command -v npm >/dev/null || { echo "npm is required"; exit 1; }
if [ ! -f frontend/package.json ]; then
  if [ -e frontend ]; then echo "frontend exists but is not a Vite project; inspect it first"; exit 1; fi
  npm create vite@latest frontend -- --template vue-ts
fi
(cd frontend && npm install && npm install element-plus pinia vue-router axios)
echo "Vue 3 + TypeScript frontend initialized."
echo "Backend API runs in Docker Compose at the configured domain."

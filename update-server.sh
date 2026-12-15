#!/usr/bin/env bash
set -euo pipefail

# Engineering Tracks – Server Update Script
# Usage: ./update-server.sh [branch]

BRANCH="${1:-main}"
ROOT_DIR="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"

echo "=================================================="
echo " Engineering Tracks – Updating Server (${BRANCH})"
echo "=================================================="

cd "${ROOT_DIR}"

echo ""
echo "[1/5] Pulling latest changes from origin/${BRANCH}..."
git fetch origin "${BRANCH}"
git pull --ff-only origin "${BRANCH}"

echo ""
echo "[2/5] Updating Laravel backend dependencies & migrations..."
cd "${ROOT_DIR}/backend"

if command -v composer >/dev/null 2>&1; then
  composer install --no-dev --optimize-autoloader --no-interaction
else
  echo "Warning: 'composer' not found in PATH. Skipping composer install."
fi

php artisan migrate --force
php artisan optimize:clear
php artisan config:cache
php artisan route:cache
php artisan view:cache

chmod -R ug+rwX storage bootstrap/cache 2>/dev/null || true

echo ""
echo "[3/5] Checking MXC Vision environment & Python Pillow..."
if [ -f ".env" ]; then
  if ! grep -Eq '^(MXC_GEMINI_API_KEY|GEMINI_API_KEY|MXC_OPENAI_API_KEY|OPENAI_API_KEY)=.+' .env; then
    echo "Notice: No GEMINI_API_KEY or OPENAI_API_KEY found in backend/.env."
    echo "        Add GEMINI_API_KEY=<your-key> and run 'php artisan config:cache' to enable AI Vision extraction."
  fi
fi

PYTHON_BIN="${MXC_PYTHON_BINARY:-python3}"
if command -v "${PYTHON_BIN}" >/dev/null 2>&1; then
  if "${PYTHON_BIN}" -c "import PIL" 2>/dev/null; then
    echo "Python + Pillow detected (${PYTHON_BIN}) – dynamic visual card detector ready."
  else
    echo "Installing Pillow for visual card detector..."
    pip3 install --user pillow || echo "Warning: Could not auto-install Pillow; AI Vision will still work without local pre-detection."
  fi
else
  echo "Notice: ${PYTHON_BIN} not found. AI Vision extraction will still run via Gemini/OpenAI API."
fi

echo ""
echo "[4/5] Building React + TypeScript frontend..."
cd "${ROOT_DIR}/frontend"
npm install --no-audit --no-fund
npm run build

echo ""
echo "[5/5] Update complete!"
echo " - Backend migrated & cached: ${ROOT_DIR}/backend"
echo " - Frontend built to:         ${ROOT_DIR}/frontend/dist"
echo " - Ensure Laravel Scheduler cron is active for weekly Sunday 03:00 AM screenshot cleanup:"
echo "   * * * * * cd ${ROOT_DIR}/backend && php artisan schedule:run >> /dev/null 2>&1"
echo "=================================================="

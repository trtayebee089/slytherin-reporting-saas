#!/usr/bin/env bash
# Runs ON the Hostinger server (hPanel SSH) from the folder holding the uploaded packages.
# Installs/updates the API and the panel, then the caller deletes the uploaded packages.
#
#   bash remote-install.sh <api_app_dir> <api_docroot> <panel_docroot>
#
#   api_app_dir    Laravel app, outside any web root   e.g. ~/domains/zonhack.com/zonalytics-api
#   api_docroot    analyticsapi.zonhack.com web root    (replaced by a symlink to <api_app_dir>/public)
#   panel_docroot  analytics.zonhack.com web root       (contents replaced by the SPA)
#
# Env: PHP (default: php), COMPOSER (default: composer)
set -euo pipefail

UPLOAD_DIR="$(cd "$(dirname "$0")" && pwd)"
APP="$1"; API_ROOT="$2"; PANEL_ROOT="$3"
PHP="${PHP:-php}"; COMPOSER="${COMPOSER:-composer}"

echo "› API → $APP"
mkdir -p "$APP"
tar -xzf "$UPLOAD_DIR/api.tar.gz" -C "$APP"
cd "$APP"
mkdir -p storage/app/private storage/framework/{cache/data,sessions,views} storage/logs bootstrap/cache
chmod -R u+rwX,go-w storage bootstrap/cache

FIRST_INSTALL=0
if [ ! -f .env ]; then
  cp "$UPLOAD_DIR/api.env.production" .env
  chmod 600 .env
  FIRST_INSTALL=1
fi

$COMPOSER install --no-dev --optimize-autoloader --no-interaction --no-progress
grep -q '^APP_KEY=base64:' .env || "$PHP" artisan key:generate --force

if grep -qE '^DB_DATABASE=$' .env; then
  echo "!! DB_* is empty in $APP/.env: fill it in, then run: $PHP artisan migrate --force --seed"
else
  if [ "$FIRST_INSTALL" = 1 ]; then "$PHP" artisan migrate --force --seed; else "$PHP" artisan migrate --force; fi
  # optimize:clear touches the database cache store, so it only runs once the DB is configured
  "$PHP" artisan optimize:clear >/dev/null
  "$PHP" artisan config:cache && "$PHP" artisan route:cache && "$PHP" artisan event:cache
fi

# Point the subdomain's web root at Laravel's public/ (keeps .env and the app out of the web root)
if [ ! -L "$API_ROOT" ]; then
  [ -e "$API_ROOT" ] && mv "$API_ROOT" "$API_ROOT.bak-$(date +%Y%m%d%H%M%S)"
  ln -s "$APP/public" "$API_ROOT"
fi

echo "› Panel → $PANEL_ROOT"
mkdir -p "$PANEL_ROOT"
find "$PANEL_ROOT" -mindepth 1 -maxdepth 1 ! -name '.well-known' -exec rm -rf {} +
tar -xzf "$UPLOAD_DIR/panel.tar.gz" -C "$PANEL_ROOT"

echo "✓ Installed"

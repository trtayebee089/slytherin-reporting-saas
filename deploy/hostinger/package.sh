#!/usr/bin/env bash
# Build the two deploy packages for Hostinger into deploy/hostinger/dist/:
#   panel.tar.gz  static Nuxt SPA for analytics.zonhack.com (public_html contents)
#   api.tar.gz    Laravel app for analyticsapi.zonhack.com (no vendor/, no .env, no local data)
# Usage (Git Bash, from saas/):  bash deploy/hostinger/package.sh
set -euo pipefail

ROOT="$(cd "$(dirname "$0")/../.." && pwd)"
DIST="$ROOT/deploy/hostinger/dist"
API_URL="${NUXT_PUBLIC_API_BASE_URL:-https://analyticsapi.zonhack.com/api}"
rm -rf "$DIST" && mkdir -p "$DIST"

echo "› Building the panel (static SPA, API: $API_URL)"
cd "$ROOT/frontend"
corepack pnpm install --frozen-lockfile
NUXT_PUBLIC_API_BASE_URL="$API_URL" corepack pnpm generate:hostinger
cp "$ROOT/deploy/hostinger/frontend.htaccess" .output/public/.htaccess
tar -czf "$DIST/panel.tar.gz" -C .output/public .

echo "› Packaging the API"
cd "$ROOT/backend"
tar -czf "$DIST/api.tar.gz" \
  --exclude='./vendor' --exclude='./node_modules' --exclude='./tests' \
  --exclude='./.env' --exclude='./.env.*' --exclude='./.phpunit.result.cache' \
  --exclude='./storage/logs/*.log' --exclude='./storage/app/private/*' \
  --exclude='./storage/framework/cache/data/*' --exclude='./storage/framework/sessions/*' \
  --exclude='./storage/framework/views/*.php' --exclude='./bootstrap/cache/*.php' \
  --exclude='./storage/framework/testing/disks' \
  .
cp "$ROOT/deploy/hostinger/api.env.production" "$ROOT/deploy/hostinger/remote-install.sh" "$DIST/"

ls -lh "$DIST"

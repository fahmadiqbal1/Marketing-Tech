#!/bin/bash
# MIRROR of /home/marketing.avivahealthcare.org/deploy.sh on the production VPS.
# Deploys the `release` branch (promoted by CI only after tests pass).
# Invoked by marketing-autodeploy.timer (see files in this directory) or manually.
# If you change this file, copy it to the server path above.
set -euo pipefail
APP=/home/marketing.avivahealthcare.org/public_html
PHP=/usr/local/lsws/lsphp84/bin/php
cd "$APP"
echo "[$(date)] === deploy start ==="

[ -f .env ] && cp .env /tmp/marketing-env-current
[ -f storage/oauth-private.key ] && cp storage/oauth-private.key /tmp/marketing-oauth-private.key
[ -f storage/oauth-public.key ] && cp storage/oauth-public.key /tmp/marketing-oauth-public.key

git fetch --depth 30 origin release
git reset --hard origin/release
git clean -fd -e .env -e storage -e bootstrap/cache -e .ssh -e resources/remotion/build -e resources/remotion/node_modules

[ -f /tmp/marketing-env-current ] && cp /tmp/marketing-env-current .env && chmod 640 .env
[ -f /tmp/marketing-oauth-private.key ] && cp /tmp/marketing-oauth-private.key storage/oauth-private.key
[ -f /tmp/marketing-oauth-public.key ] && cp /tmp/marketing-oauth-public.key storage/oauth-public.key

mkdir -p storage/framework/{sessions,views,cache,testing} storage/logs storage/app/public bootstrap/cache
chmod -R 775 storage bootstrap/cache 2>/dev/null || true

$PHP /usr/bin/composer install --no-dev --optimize-autoloader --no-interaction 2>&1 | tail -5

# Clear caches BEFORE rebuilding (cached files fail to load after code changes)
$PHP artisan config:clear || true
$PHP artisan route:clear || true
$PHP artisan view:clear || true

$PHP artisan migrate --force 2>&1 | tail -5
$PHP artisan db:seed --class=PlanSeeder --force 2>&1 | tail -3 || true
$PHP artisan db:seed --class=AgentSkillsSeeder --force 2>&1 | tail -8
$PHP artisan config:cache
$PHP artisan route:cache
$PHP artisan view:cache
$PHP artisan horizon:terminate || true
$PHP -r 'function_exists("opcache_reset") && opcache_reset();' 2>/dev/null || true

# Expose the deployed SHA so CI's verify job can confirm convergence
git rev-parse HEAD > public/version.txt

touch "$APP/public/index.php"
/usr/local/lsws/bin/lswsctrl restart >/dev/null 2>&1 || true
echo "[$(date)] === deploy done ==="

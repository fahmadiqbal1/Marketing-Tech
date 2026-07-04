#!/usr/bin/env bash
# MIRROR of /usr/local/bin/marketing-autodeploy.sh on the production VPS.
# Polls origin/release (promoted by CI after green tests) and deploys on change.
# Runs as marke8170 via marketing-autodeploy.timer every 2 minutes.
set -uo pipefail
APP=/home/marketing.avivahealthcare.org/public_html
LOGDIR=/home/marketing.avivahealthcare.org/logs
mkdir -p "$LOGDIR"
exec >> "$LOGDIR/autodeploy.log" 2>&1

cd "$APP" || { echo "[$(date -u +%FT%TZ)] no app dir"; exit 9; }
git fetch --depth 30 origin release --quiet \
    || { echo "[$(date -u +%FT%TZ)] fetch failed (no release branch yet?)"; exit 0; }
LOCAL=$(git rev-parse HEAD)
REMOTE=$(git rev-parse origin/release 2>/dev/null) || exit 0
[ "$LOCAL" = "$REMOTE" ] && exit 0

echo "[$(date -u +%FT%TZ)] release moved: $LOCAL -> $REMOTE"
bash /home/marketing.avivahealthcare.org/deploy.sh

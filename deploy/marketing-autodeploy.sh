#!/usr/bin/env bash
# MIRROR of /usr/local/bin/marketing-autodeploy.sh on the production VPS.
# Runs as marke8170 via marketing-autodeploy.timer every 2 minutes. deploy.sh does the fetch, compare, lock,
# deploy, health check and rollback; it exits quietly when origin/release has not moved.
set -uo pipefail
LOGDIR=/home/marketing.avivahealthcare.org/logs
mkdir -p "$LOGDIR"
exec >> "$LOGDIR/autodeploy.log" 2>&1
exec bash /home/marketing.avivahealthcare.org/deploy.sh

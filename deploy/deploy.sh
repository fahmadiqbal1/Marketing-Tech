#!/bin/bash
# Marketing-Tech deploy v2 (2026-12-17). Installed at /home/marketing.avivahealthcare.org/deploy.sh, mirrored in the repo.
# Runs as the site user (marke8170) from marketing-autodeploy.timer, or by hand / from the Contabo Panel.
#
#   deploy.sh               deploy origin/release (what CI promoted after green tests)
#   deploy.sh --rollback [--allow-schema-ahead]
#                           put the PREVIOUS deployed commit back (code only; the database is never restored)
#   deploy.sh --deploy-now  deploy origin/release immediately, even if that release is on hold; if the last deploy FAILED
#                           part-way (code already switched) it is finished, not skipped because HEAD already matches
#   deploy.sh --status      print state as JSON
#
# A release that failed or was rolled back is put on HOLD: the 2-minute poll will not retry it. A newer release (or
# --deploy-now from the panel) lifts the hold. Test hooks (DEPLOY_SIMULATE_FAILURE, DEPLOY_REF) work only while the file
# deploy-state/allow-simulation exists, which is never present in normal operation.
#
# Safety rules:
#   * one deploy at a time (flock); a second caller exits 75
#   * the previous commit is recorded before anything changes
#   * if the new code has pending migrations, a database dump is taken FIRST (root-owned helper); no dump, no deploy
#   * after switching, /health must be ok and /version.txt must equal the new commit, else:
#       - no migration ran  -> the previous code is put back automatically and verified
#       - a migration ran   -> NOTHING is restored automatically (a code rollback could break the newer schema and the
#                              database is never restored automatically); the dump path is logged for the owner, and the
#                              predecessor is recorded as previous.sha so --rollback targets it
#   * a manual rollback refuses when migrations were added since the target commit unless --allow-schema-ahead is given
set -uo pipefail
BASE=/home/marketing.avivahealthcare.org
APP=$BASE/public_html
STATE=$BASE/deploy-state
PHP=/usr/local/lsws/lsphp84/bin/php
HEALTH=https://marketing.avivahealthcare.org/health
VERSION_URL=https://marketing.avivahealthcare.org/version.txt
mkdir -p "$STATE"
now() { date -u +%FT%TZ; }
log() { echo "[$(now)] $*"; }
json_escape() { printf '%s' "$1" | tr '\n"\\' '   ' | cut -c1-300; }

status_json() {
  local cur prev
  cur=$(cd "$APP" && git rev-parse HEAD 2>/dev/null); prev=$(cat "$STATE/previous.sha" 2>/dev/null)
  printf '{"current":"%s","previous":"%s","state":"%s","last":%s}\n' "$cur" "$prev" "$(cat "$STATE/state" 2>/dev/null || echo idle)" \
    "$(tail -n 1 "$STATE/history.jsonl" 2>/dev/null || echo null)"
}
if [ "${1:-}" = "--status" ]; then status_json; exit 0; fi

exec 9>"$STATE/lock"
flock -n 9 || { echo "another deploy is already running"; exit 75; }

hist() {   # action from to status detail
  printf '{"at":"%s","action":"%s","from":"%s","to":"%s","status":"%s","detail":"%s"}\n' "$(now)" "$1" "$2" "$3" "$4" "$(json_escape "$5")" >> "$STATE/history.jsonl"
  tail -n 200 "$STATE/history.jsonl" > "$STATE/history.tmp" && mv "$STATE/history.tmp" "$STATE/history.jsonl"
}
setstate() { echo "$1" > "$STATE/state"; }

# put_file SRC DST MODE: copy through a temp file beside DST, set the mode, then rename over DST. A kill mid-copy leaves DST
# (or the backup it came from) intact instead of truncated, so a resumed run never backs up a half-written file.
put_file() {
  local tmp="$2.deploy-tmp.$$"
  if cp "$1" "$tmp" && chmod "$3" "$tmp" && mv -f "$tmp" "$2"; then return 0; fi
  rm -f "$tmp"; return 1
}

# The code switch: everything that makes the working tree equal to $1, without touching the database.
code_switch() {
  local sha=$1
  cd "$APP" || return 1
  # Preserve the live config before touching the tree. Copies left by an earlier run are discarded first so they can never
  # be restored as if this run's copy had succeeded, and a failed copy stops the switch before anything changes.
  rm -f "$STATE/env.keep" "$STATE/oauth-private.keep" "$STATE/oauth-public.keep"
  if [ -f .env ]; then
    put_file .env "$STATE/env.keep" 600 || { log "could not preserve the environment file"; return 1; }
  fi
  if [ -f storage/oauth-private.key ]; then
    put_file storage/oauth-private.key "$STATE/oauth-private.keep" 600 || { log "could not preserve the OAuth private key"; return 1; }
  fi
  if [ -f storage/oauth-public.key ]; then
    put_file storage/oauth-public.key "$STATE/oauth-public.keep" 644 || { log "could not preserve the OAuth public key"; return 1; }
  fi
  git fetch --depth 30 origin release --quiet 2>/dev/null || true
  git cat-file -e "$sha^{commit}" 2>/dev/null || git fetch --quiet origin "$sha" 2>/dev/null || { log "commit $sha is not available"; return 1; }
  git reset --hard "$sha" --quiet || return 1
  git clean -fd -e .env -e storage -e bootstrap/cache -e .ssh -e resources/remotion/build -e resources/remotion/node_modules >/dev/null
  if [ -f "$STATE/env.keep" ]; then
    put_file "$STATE/env.keep" .env 640 || { log "could not restore the environment file"; return 1; }
  fi
  if [ -f "$STATE/oauth-private.keep" ]; then
    put_file "$STATE/oauth-private.keep" storage/oauth-private.key 600 || { log "could not restore the OAuth private key"; return 1; }
  fi
  if [ -f "$STATE/oauth-public.keep" ]; then
    put_file "$STATE/oauth-public.keep" storage/oauth-public.key 644 || { log "could not restore the OAuth public key"; return 1; }
  fi
  mkdir -p storage/framework/{sessions,views,cache,testing} storage/logs storage/app/public bootstrap/cache
  chmod -R 775 storage bootstrap/cache 2>/dev/null || true
  # the recursive chmod above leaves the restored OAuth keys group/world readable (and executable)
  if [ -f storage/oauth-private.key ]; then chmod 600 storage/oauth-private.key; fi
  if [ -f storage/oauth-public.key ]; then chmod 644 storage/oauth-public.key; fi
  $PHP /usr/bin/composer install --no-dev --optimize-autoloader --no-interaction 2>&1 | tail -3
  [ "${PIPESTATUS[0]}" -eq 0 ] || return 1
  $PHP artisan config:clear >/dev/null 2>&1; $PHP artisan route:clear >/dev/null 2>&1; $PHP artisan view:clear >/dev/null 2>&1
  return 0
}
finish_switch() {   # caches, workers, version marker, web server
  local sha=$1
  cd "$APP" || return 1
  $PHP artisan config:cache >/dev/null && $PHP artisan route:cache >/dev/null && $PHP artisan view:cache >/dev/null || return 1
  $PHP artisan horizon:terminate >/dev/null 2>&1 || true
  $PHP -r 'function_exists("opcache_reset") && opcache_reset();' 2>/dev/null || true
  printf '%s' "$sha" > public/version.txt
  touch "$APP/public/index.php"
  /usr/local/lsws/bin/lswsctrl restart >/dev/null 2>&1 || true
}
health_ok() {   # $1 expected sha; retries for about 75 seconds
  local i body ver
  if [ "${DEPLOY_SIMULATE_FAILURE:-}" = "health" ] && [ -f "$STATE/allow-simulation" ] && [ "${2:-}" != "no-simulate" ]; then
    log "SIMULATED health failure (test mode)"; return 1
  fi
  for i in $(seq 1 15); do
    body=$(curl -fsS -m 10 "$HEALTH" 2>/dev/null); ver=$(curl -fsS -m 10 "$VERSION_URL" 2>/dev/null)
    if printf '%s' "$body" | grep -q '"status":"healthy"' && printf '%s' "$body" | grep -q '"ok":true' && [ "$ver" = "$1" ]; then return 0; fi
    sleep 5
  done
  return 1
}
restore_previous() {   # automatic code rollback: only ever called when no migration ran
  local prev=$1
  log "restoring previous code $prev"
  code_switch "$prev" && finish_switch "$prev" && health_ok "$prev" no-simulate
}

# ---------------------------------------------------------------- manual rollback
if [ "${1:-}" = "--rollback" ]; then
  allow=0; [ "${2:-}" = "--allow-schema-ahead" ] && allow=1
  cd "$APP" || exit 9
  CUR=$(git rev-parse HEAD); TARGET=$(cat "$STATE/previous.sha" 2>/dev/null)
  # A rollback that failed part-way (the code may already be at the target) is finished from its recorded source and target.
  RB_RESUME=0
  # (state is "rolling-back" when the run was killed mid-way; the flock above rules out one still running)
  RB_STATE=$(cat "$STATE/state" 2>/dev/null)
  if { [ "$RB_STATE" = failed ] || [ "$RB_STATE" = rolling-back ]; } && [ -s "$STATE/rollback.pending" ]; then
    read -r RB_SRC RB_DST < "$STATE/rollback.pending"
    if [ "$CUR" = "$RB_SRC" ] || [ "$CUR" = "$RB_DST" ]; then
      CUR=$RB_SRC; TARGET=$RB_DST; RB_RESUME=1; log "resuming the failed rollback $CUR -> $TARGET"
    fi
  fi
  [ -n "$TARGET" ] || { echo "no previous release is recorded"; exit 3; }
  [ "$RB_RESUME" -eq 1 ] || [ "$TARGET" != "$CUR" ] || { echo "already on the previous release"; exit 3; }
  git cat-file -e "$TARGET^{commit}" 2>/dev/null || git fetch --quiet origin "$TARGET" 2>/dev/null || true
  # a failed comparison must not read as "no migrations were added"
  if DIFF=$(git diff --name-only --diff-filter=A "$TARGET" "$CUR" -- database/migrations 2>/dev/null); then
    AHEAD=$(printf '%s' "$DIFF" | grep -c . || true)
  else
    AHEAD=unknown
  fi
  if [ "$AHEAD" != 0 ] && [ "$allow" -ne 1 ]; then
    if [ "$AHEAD" = unknown ]; then
      echo "REFUSED: could not compare migrations between $TARGET and $CUR, so the schema guard cannot be checked. Use --allow-schema-ahead only if you accept that."
    else
      echo "REFUSED: $AHEAD migration(s) were added since $TARGET. The database schema is newer than that code. Use --allow-schema-ahead only if you accept that."
    fi
    hist rollback "$CUR" "$TARGET" refused "schema ahead by $AHEAD migration(s)"; exit 4
  fi
  # without the record an interrupted rollback could not be resumed, so do not start one
  # Hold the release being left BEFORE the code moves: if this run is killed mid-way, the next 2-minute poll must not
  # redeploy it (a deploy would also discard rollback.pending, so the rollback could no longer be resumed).
  { echo "$CUR $TARGET" > "$STATE/rollback.pending" && echo "$CUR" > "$STATE/hold"; } || { echo "could not record the rollback; nothing was changed"; exit 5; }
  setstate rolling-back; log "=== rollback $CUR -> $TARGET ==="
  if code_switch "$TARGET" && finish_switch "$TARGET" && health_ok "$TARGET" no-simulate; then
    echo "$CUR" > "$STATE/previous.sha"; echo "$TARGET" > "$STATE/current.sha"; echo "$CUR" > "$STATE/hold"
    rm -f "$STATE/previous.sha.pending" "$STATE/migrated.pending" "$STATE/rollback.pending"; setstate idle
    hist rollback "$CUR" "$TARGET" ok "code only; schema ahead by $AHEAD"; log "=== rollback done, health ok ==="; exit 0
  fi
  # a failed rollback still holds the release we tried to leave, or the next poll would simply redeploy it
  echo "$CUR" > "$STATE/hold"; setstate failed; hist rollback "$CUR" "$TARGET" failed "health check did not pass after rollback"; log "=== ROLLBACK FAILED ==="; exit 1
fi

# ---------------------------------------------------------------- normal deploy
cd "$APP" || { log "no app dir"; exit 9; }
git fetch --depth 30 origin release --quiet || { log "fetch failed (GitHub unreachable?)"; exit 0; }
REF=origin/release
if [ -n "${DEPLOY_REF:-}" ] && [ -f "$STATE/allow-simulation" ]; then REF=$DEPLOY_REF; log "TEST MODE: deploying $REF"; git fetch --depth 30 origin "$REF" --quiet 2>/dev/null || true; fi
PREV=$(git rev-parse HEAD); TARGET=$(git rev-parse "$REF" 2>/dev/null) || exit 0
RESUME=0
if [ "$PREV" = "$TARGET" ]; then
  # Already on the target, so normally nothing to do. After a deploy that failed part-way the code switch (and maybe the
  # migrations) already happened and only the finish/health step did not, so an explicit --deploy-now finishes it.
  # (state is "deploying" when the run was killed mid-way; the flock above rules out one still running)
  DEPLOY_STATE=$(cat "$STATE/state" 2>/dev/null)
  if [ "${1:-}" = "--deploy-now" ] && { [ "$DEPLOY_STATE" = failed ] || [ "$DEPLOY_STATE" = deploying ]; } && [ -s "$STATE/previous.sha.pending" ]; then
    RESUME=1; PREV=$(cat "$STATE/previous.sha.pending"); log "resuming the failed deploy of $TARGET (predecessor $PREV)"
  else
    exit 0
  fi
fi
if [ "${1:-}" = "--deploy-now" ]; then rm -f "$STATE/hold"; elif [ -f "$STATE/hold" ] && [ "$(cat "$STATE/hold")" = "$TARGET" ]; then
  [ -f "$STATE/hold.logged" ] && [ "$(cat "$STATE/hold.logged")" = "$TARGET" ] || { log "release $TARGET is on hold (it failed or was rolled back); waiting for a newer release or a manual Deploy"; echo "$TARGET" > "$STATE/hold.logged"; }
  exit 0
fi
PRIOR_STATE=$(cat "$STATE/state" 2>/dev/null)
if [ "$RESUME" -eq 0 ] && [ "$PRIOR_STATE" = deploying ] && ! echo 1 > "$STATE/schema-unknown"; then
  # An earlier deploy was killed part-way and this is a newer release. Without the record we could not remember that the
  # schema is unknown, so change nothing: the state stays "deploying" (the condition is detected again on the next run) and
  # the target is not recorded as current.
  log "an earlier deploy was interrupted but the unknown-schema record could not be written; nothing was changed"
  echo "$TARGET" > "$STATE/hold"
  hist deploy "$PREV" "$TARGET" failed "could not record the unknown-schema condition; nothing was changed"; exit 4
fi
log "=== deploy start $PREV -> $TARGET ==="; setstate deploying
rm -f "$STATE/rollback.pending"   # a deploy supersedes any rollback that was left unfinished
echo "$PREV" > "$STATE/previous.sha.pending"
MIGRATED=0; FAIL=""
if [ "$RESUME" -eq 1 ]; then
  # a migration that ran in the failed attempt means the schema is ahead of any older code, whatever this attempt does
  if [ "$(cat "$STATE/migrated.pending" 2>/dev/null)" = 1 ]; then MIGRATED=1; fi
else
  rm -f "$STATE/migrated.pending"
fi
# schema-unknown: an earlier deploy was killed part-way and a newer release arrived before anyone finished it. The code on
# disk may have migrations that never ran, so restoring any code automatically could run it against the wrong schema. The
# record outlives failed deploys (unlike migrated.pending) and is cleared only by a successful deploy or by the operator
# deleting the file after inspecting the database.
if [ -f "$STATE/schema-unknown" ]; then
  MIGRATED=1
  log "the database schema is unknown (an earlier deploy was interrupted): no automatic restore if this deploy fails"
fi

if ! code_switch "$TARGET"; then FAIL="code switch / composer failed"; fi
if [ -z "$FAIL" ]; then
  # an unreadable migration status must never count as "nothing pending": that would skip both the dump and the migrations
  STATUS_OUT=$($PHP artisan migrate:status --pending 2>&1); STATUS_RC=$?
  if [ "$STATUS_RC" -ne 0 ]; then
    printf '%s\n' "$STATUS_OUT" | tail -3
    FAIL="could not read migration status (exit $STATUS_RC); nothing was migrated"
  else
    PENDING=$(printf '%s\n' "$STATUS_OUT" | grep -c 'Pending' || true)
    if [ "${PENDING:-0}" -gt 0 ]; then
      log "$PENDING pending migration(s): taking a database dump first"
      sudo -n /usr/local/sbin/marketing-predeploy-dump "$TARGET" > "$STATE/dump.out" 2>&1; DUMP_RC=$?
      tail -2 "$STATE/dump.out"
      if [ "$DUMP_RC" -ne 0 ]; then
        FAIL="pre-migration dump failed; nothing was migrated"
      elif ! echo 1 > "$STATE/migrated.pending"; then
        # without the marker a later retry could not tell the schema had moved, and might restore old code over it
        FAIL="could not record the migration marker; nothing was migrated"
      else
        MIGRATED=1
        $PHP artisan migrate --force 2>&1 | tail -5
        [ "${PIPESTATUS[0]}" -eq 0 ] || FAIL="migration failed"
      fi
    fi
  fi
fi
if [ -z "$FAIL" ]; then
  $PHP artisan db:seed --class=PlanSeeder --force 2>&1 | tail -2 || true
  finish_switch "$TARGET" || FAIL="cache/finish step failed"
fi
if [ -z "$FAIL" ] && ! health_ok "$TARGET"; then FAIL="health check failed after the switch"; fi

if [ -z "$FAIL" ]; then
  mv "$STATE/previous.sha.pending" "$STATE/previous.sha"; echo "$TARGET" > "$STATE/current.sha"; rm -f "$STATE/hold" "$STATE/hold.logged" "$STATE/migrated.pending" "$STATE/schema-unknown"; setstate idle
  hist deploy "$PREV" "$TARGET" ok "healthy"; log "=== deploy done, health ok ==="; exit 0
fi

log "DEPLOY FAILED: $FAIL"
if [ "$MIGRATED" -eq 0 ]; then
  if restore_previous "$PREV"; then
    rm -f "$STATE/previous.sha.pending" "$STATE/migrated.pending"; echo "$TARGET" > "$STATE/hold"; setstate idle
    hist deploy "$PREV" "$TARGET" rolled_back "$FAIL; previous code restored and healthy"; log "=== rolled back to $PREV, health ok ==="; exit 1
  fi
  echo "$TARGET" > "$STATE/hold"; setstate failed; hist deploy "$PREV" "$TARGET" failed "$FAIL; automatic restore ALSO failed"; log "=== RESTORE FAILED: needs attention ==="; exit 2
fi
# The migrated release is what is on disk now, so it is "current" and its predecessor is what --rollback must target
# (previous.sha otherwise only advances on success and would still name the release before that one).
cp "$STATE/previous.sha.pending" "$STATE/previous.sha"; echo "$TARGET" > "$STATE/current.sha"
echo "$TARGET" > "$STATE/hold"; setstate failed
hist deploy "$PREV" "$TARGET" failed_after_migration "$FAIL; migrations ran or may still be pending, so nothing was restored automatically. Dump kept by marketing-predeploy-dump."
log "=== FAILED AFTER MIGRATION: no automatic restore (database is never restored automatically) ==="; exit 3

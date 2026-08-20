#!/usr/bin/env bash
# Provisions/verifies the local Postgres + Redis that `vendor/bin/phpunit`
# needs. Idempotent — safe to run before every test session.
#
# Until now this was a comment in phpunit.xml ("one-off setup: createdb
# marketing_tech_test + CREATE EXTENSION vector") with nothing automating it —
# a developer without that exact manual setup got 55/55 tests erroring before
# a single assertion ran, for reasons unrelated to the code under test.
#
# Usage:  bash deploy/test-preflight.sh
# Then:   DB_HOST=127.0.0.1 REDIS_HOST=127.0.0.1 vendor/bin/phpunit
set -euo pipefail

DB_HOST="${DB_HOST:-127.0.0.1}"
DB_PORT="${DB_PORT:-5432}"
DB_USER="${DB_USER:-postgres}"
DB_PASSWORD="${DB_PASSWORD:-admin}"
TEST_DB="marketing_tech_test"
REDIS_HOST="${REDIS_HOST:-127.0.0.1}"
REDIS_PORT="${REDIS_PORT:-6379}"

cd "$(dirname "$0")/.."

echo "== Test environment preflight =="

# 1. Postgres reachable? If not, start the same compose stack production uses.
if ! PGPASSWORD="$DB_PASSWORD" pg_isready -h "$DB_HOST" -p "$DB_PORT" -U "$DB_USER" >/dev/null 2>&1; then
    echo "Postgres not reachable at ${DB_HOST}:${DB_PORT} — starting docker-compose.postgres.yml..."
    docker compose -f docker-compose.postgres.yml up -d
    echo "Waiting for Postgres to become healthy..."
    for _ in $(seq 1 30); do
        PGPASSWORD="$DB_PASSWORD" pg_isready -h "$DB_HOST" -p "$DB_PORT" -U "$DB_USER" >/dev/null 2>&1 && break
        sleep 1
    done
fi

if ! PGPASSWORD="$DB_PASSWORD" pg_isready -h "$DB_HOST" -p "$DB_PORT" -U "$DB_USER" >/dev/null 2>&1; then
    echo "ERROR: Postgres still not reachable at ${DB_HOST}:${DB_PORT}. Check docker-compose.postgres.yml manually." >&2
    exit 1
fi

# 2. Test database + extensions exist?
# Plain SELECT against pg_database, not `psql -l` (\l) — \l's own formatting
# query references locale columns (e.g. daticulocale) that differ across
# Postgres versions, so it can fail with a client/server version mismatch
# even though the actual database lookup we need is trivial. Found 2026-08-20
# running this script for the first time in a session with a real Postgres.
DB_EXISTS=$(PGPASSWORD="$DB_PASSWORD" psql -h "$DB_HOST" -p "$DB_PORT" -U "$DB_USER" -d postgres -tAc \
    "SELECT 1 FROM pg_database WHERE datname = '${TEST_DB}'")
if [ "$DB_EXISTS" != "1" ]; then
    echo "Creating database ${TEST_DB}..."
    PGPASSWORD="$DB_PASSWORD" createdb -h "$DB_HOST" -p "$DB_PORT" -U "$DB_USER" "$TEST_DB"
fi

PGPASSWORD="$DB_PASSWORD" psql -h "$DB_HOST" -p "$DB_PORT" -U "$DB_USER" -d "$TEST_DB" -v ON_ERROR_STOP=1 -q -c \
    "CREATE EXTENSION IF NOT EXISTS vector; CREATE EXTENSION IF NOT EXISTS pg_trgm;"

# 3. Redis reachable? No compose service exists for it anywhere in this repo —
#    start a throwaway container rather than requiring a manual local install.
if ! redis-cli -h "$REDIS_HOST" -p "$REDIS_PORT" ping >/dev/null 2>&1; then
    if docker ps -a --format '{{.Names}}' | grep -qx 'marketing-test-redis'; then
        echo "Starting existing marketing-test-redis container..."
        docker start marketing-test-redis >/dev/null
    else
        echo "Starting a throwaway Redis container (marketing-test-redis) on ${REDIS_PORT}..."
        docker run -d --name marketing-test-redis -p "127.0.0.1:${REDIS_PORT}:6379" redis:7-alpine >/dev/null
    fi
    for _ in $(seq 1 15); do
        redis-cli -h "$REDIS_HOST" -p "$REDIS_PORT" ping >/dev/null 2>&1 && break
        sleep 1
    done
fi

if ! redis-cli -h "$REDIS_HOST" -p "$REDIS_PORT" ping >/dev/null 2>&1; then
    echo "ERROR: Redis still not reachable at ${REDIS_HOST}:${REDIS_PORT}." >&2
    exit 1
fi

echo "== Ready. Run: DB_HOST=${DB_HOST} REDIS_HOST=${REDIS_HOST} vendor/bin/phpunit =="

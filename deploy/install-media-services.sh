#!/bin/bash
# Idempotent installer for the local media stack (OmniVoice-Studio + OpenMontage)
# on the production VPS. Safe to re-run — every step checks before acting.
#
# Run manually on the VPS (as the deploy user, with docker + sudo access):
#   bash deploy/install-media-services.sh
#
# See docs/media-services.md for the full runbook, exact endpoints used, and
# why OpenMontage is wired the way it is (no headless full-pipeline CLI exists
# upstream — see app/Services/Media/OpenMontageService.php).
set -uo pipefail

REPO_ROOT="$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)"
OPENMONTAGE_PATH="${OPENMONTAGE_PATH:-/opt/openmontage}"
OPENMONTAGE_REPO="${OPENMONTAGE_REPO:-https://github.com/calesthio/OpenMontage.git}"

echo "=== install-media-services.sh start ($(date)) ==="

# ── 1. OmniVoice-Studio (docker) ────────────────────────────────────────────
echo "--- [1/5] OmniVoice-Studio (docker compose) ---"
if command -v docker >/dev/null 2>&1; then
    if docker compose -f "$REPO_ROOT/docker-compose.omnivoice.yml" up -d; then
        echo "    OK: omnivoice container is up (127.0.0.1:3900)."
    else
        echo "    WARN: docker compose failed — check Docker is installed and the daemon is running." >&2
    fi
else
    echo "    SKIP: docker not found on this host. Install Docker, then re-run this script." >&2
fi

# ── 2. Clone/update OpenMontage ─────────────────────────────────────────────
echo "--- [2/5] OpenMontage source (${OPENMONTAGE_PATH}) ---"
if [ -d "$OPENMONTAGE_PATH/.git" ]; then
    echo "    Found existing checkout — pulling latest."
    if git -C "$OPENMONTAGE_PATH" pull --ff-only; then
        echo "    OK: OpenMontage updated."
    else
        echo "    WARN: git pull failed — leaving existing checkout in place." >&2
    fi
else
    echo "    No checkout found — cloning."
    if sudo mkdir -p "$(dirname "$OPENMONTAGE_PATH")" 2>/dev/null || mkdir -p "$(dirname "$OPENMONTAGE_PATH")"; then :; fi
    if git clone --depth 1 "$OPENMONTAGE_REPO" "$OPENMONTAGE_PATH"; then
        echo "    OK: OpenMontage cloned to ${OPENMONTAGE_PATH}."
    else
        echo "    FAIL: could not clone OpenMontage. Check network access and permissions on $(dirname "$OPENMONTAGE_PATH")." >&2
        echo "=== install-media-services.sh done with errors ($(date)) ==="
        exit 1
    fi
fi

# ── 3. Python venv + requirements ───────────────────────────────────────────
echo "--- [3/5] Python venv + requirements ---"
if [ -d "$OPENMONTAGE_PATH" ]; then
    (
        cd "$OPENMONTAGE_PATH" || exit 1
        PY_BIN="$(command -v python3.10 || command -v python3 || command -v python)"
        if [ -z "$PY_BIN" ]; then
            echo "    FAIL: no python3 interpreter found." >&2
            exit 1
        fi
        if [ ! -x ".venv/bin/python" ]; then
            echo "    Creating venv with ${PY_BIN}..."
            "$PY_BIN" -m venv .venv || { echo "    FAIL: venv creation failed." >&2; exit 1; }
        else
            echo "    venv already exists — reusing."
        fi
        ./.venv/bin/python -m pip install --upgrade pip >/dev/null 2>&1
        if ./.venv/bin/python -m pip install -r requirements.txt; then
            echo "    OK: Python requirements installed."
        else
            echo "    WARN: pip install -r requirements.txt reported errors — check output above." >&2
        fi
        # Free offline TTS fallback (same as OpenMontage's own `make setup` step).
        ./.venv/bin/python -m pip install piper-tts \
            && echo "    OK: piper-tts installed." \
            || echo "    SKIP: piper-tts install failed — OpenMontage will use cloud TTS providers instead." >&2
    )
else
    echo "    SKIP: ${OPENMONTAGE_PATH} not present — step 2 must succeed first." >&2
fi

# ── 4. remotion-composer (npm) ──────────────────────────────────────────────
echo "--- [4/5] remotion-composer (npm install) ---"
if [ -d "$OPENMONTAGE_PATH/remotion-composer" ]; then
    if command -v npm >/dev/null 2>&1; then
        (
            cd "$OPENMONTAGE_PATH/remotion-composer" || exit 1
            if npm install; then
                echo "    OK: remotion-composer dependencies installed."
            else
                echo "    WARN: npm install failed in remotion-composer." >&2
            fi
        )
    else
        echo "    SKIP: npm not found on this host. Install Node.js 18+, then re-run this script." >&2
    fi
else
    echo "    SKIP: remotion-composer/ not found under ${OPENMONTAGE_PATH}." >&2
fi

# ── 5. .env scaffold ─────────────────────────────────────────────────────────
echo "--- [5/5] OpenMontage .env ---"
if [ -d "$OPENMONTAGE_PATH" ]; then
    if [ -f "$OPENMONTAGE_PATH/.env" ]; then
        echo "    .env already exists — leaving it alone."
    elif [ -f "$OPENMONTAGE_PATH/.env.example" ]; then
        cp "$OPENMONTAGE_PATH/.env.example" "$OPENMONTAGE_PATH/.env"
        echo "    OK: created .env from .env.example — add OPENAI_API_KEY (and any other provider keys) there."
    else
        echo "    WARN: no .env.example found to copy from." >&2
    fi
fi

echo ""
echo "Reminder: OpenMontage has NO non-interactive full-pipeline CLI entry point —"
echo "it is driven turn-by-turn by an AI coding assistant reading its own"
echo "AGENT_GUIDE.md. OpenMontageService::renderShortClip() writes production"
echo "briefs into ${OPENMONTAGE_PATH}/projects/marketing-tech/<run-id>/brief.json"
echo "for an operator/agent session to execute. See docs/media-services.md."
echo ""
echo "=== install-media-services.sh done ($(date)) ==="

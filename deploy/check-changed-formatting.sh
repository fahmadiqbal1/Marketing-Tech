#!/usr/bin/env bash
set -euo pipefail

base="${GITHUB_BASE_REF:-}"
if [[ -n "$base" ]] && git rev-parse "origin/$base" >/dev/null 2>&1; then
  range="origin/$base...HEAD"
elif git rev-parse HEAD^ >/dev/null 2>&1; then
  range="HEAD^...HEAD"
else
  exit 0
fi

files=()
while IFS= read -r file; do
  files+=("$file")
done < <(git diff --name-only --diff-filter=ACMR "$range" -- '*.php')
if [[ ${#files[@]} -eq 0 ]]; then
  exit 0
fi

php vendor/bin/pint --test "${files[@]}"

#!/usr/bin/env bash
set -euo pipefail

plugin_dir="$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)"
count=0

while IFS= read -r -d '' file; do
  php -l "$file" >/dev/null
  count=$((count + 1))
done < <(
  find "$plugin_dir" \
    -path "$plugin_dir/vendor" -prune -o \
    -type f -name '*.php' -print0
)

printf 'PHP syntax is valid in %d files.\n' "$count"

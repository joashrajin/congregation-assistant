#!/usr/bin/env bash
# Fail when an Android lint SARIF report contains any result, listing each
# finding (rule, location, message) so CI logs are self-explanatory.
set -euo pipefail

readonly sarif="${1:?usage: assert_no_lint_findings.sh <lint-results.sarif>}"

if [[ ! -s "$sarif" ]]; then
    echo "Lint SARIF report is missing or empty: $sarif" >&2
    exit 1
fi

count="$(jq '[.runs[]?.results[]?] | length' "$sarif")"
if [[ "$count" == '0' ]]; then
    echo 'Lint reported no findings.'
    exit 0
fi

echo "Lint reported ${count} finding(s):" >&2
jq -r '
  .runs[]?.results[]?
  | (.locations[0].physicalLocation // {}) as $loc
  | "\(.ruleId // "unknown"): \($loc.artifactLocation.uri // "?"):\($loc.region.startLine // "?"): \(.message.text // "")"
' "$sarif" | while IFS= read -r line; do
    echo "::error::${line}"
done
exit 1

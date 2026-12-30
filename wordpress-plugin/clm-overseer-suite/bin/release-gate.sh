#!/usr/bin/env bash
set -euo pipefail

plugin_dir="$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)"
repository_dir="$(dirname "$(dirname "$plugin_dir")")"
composer_command="${COMPOSER_BIN:-composer}"

fail() {
  printf 'Release gate failed: %s\n' "$1" >&2
  exit 1
}

if ! command -v php >/dev/null 2>&1; then
  fail 'PHP is required.'
fi
if ! command -v node >/dev/null 2>&1; then
  fail 'Node.js is required for JavaScript syntax checks.'
fi
if ! command -v "$composer_command" >/dev/null 2>&1; then
  fail 'Composer is required.'
fi

composer_bin="$(command -v "$composer_command")"
if ! "$composer_bin" help audit >/dev/null 2>&1; then
  fail 'Composer 2.4 or newer with the audit command is required.'
fi

export COMPOSER_NO_INTERACTION=1

printf '%s\n' 'Validating the locked Composer dependency graph...'
(
	cd "$plugin_dir"
	"$composer_bin" validate --strict
	"$composer_bin" install \
		--prefer-dist \
		--no-progress \
		--no-plugins \
		--no-scripts
	vendor/bin/phpcs --config-set installed_paths \
		"$plugin_dir/vendor/wp-coding-standards/wpcs,$plugin_dir/vendor/phpcompatibility/php-compatibility,$plugin_dir/vendor/phpcompatibility/phpcompatibility-paragonie,$plugin_dir/vendor/phpcompatibility/phpcompatibility-wp,$plugin_dir/vendor/phpcsstandards/phpcsextra,$plugin_dir/vendor/phpcsstandards/phpcsutils"
	"$composer_bin" audit
)

for executable in phpcs phpstan phpunit; do
  if [[ ! -x "$plugin_dir/vendor/bin/$executable" ]]; then
    fail "vendor/bin/$executable is unavailable after Composer install."
  fi
done

printf '%s\n' 'Checking PHP syntax...'
bash "$plugin_dir/bin/php-lint.sh"

printf '%s\n' 'Running WordPress Coding Standards and PHPCompatibility...'
(
  cd "$plugin_dir"
  "$composer_bin" lint
)

printf '%s\n' 'Running PHPStan...'
(
  cd "$plugin_dir"
  "$composer_bin" analyse
)

printf '%s\n' 'Running PHPUnit...'
(
  cd "$plugin_dir"
  "$composer_bin" test
)

printf '%s\n' 'Checking JavaScript syntax...'
for javascript_file in "$plugin_dir"/assets/*.js "$plugin_dir"/assets/*.mjs "$plugin_dir"/tests/*.node-test.mjs; do
  node --check "$javascript_file"
done

printf '%s\n' 'Running plugin Node.js behavior tests...'
node --test "$plugin_dir"/tests/*.node-test.mjs

if [[ -f "$repository_dir/package.json" && -f "$repository_dir/package-lock.json" ]]; then
  if ! command -v npm >/dev/null 2>&1; then
    fail 'npm is required for JavaScript behavior checks.'
  fi
  for executable in eslint tsc vitest; do
    if [[ ! -x "$repository_dir/node_modules/.bin/$executable" ]]; then
      fail "repository node_modules/.bin/$executable is unavailable; run npm ci at the repository root."
    fi
  done
  if [[ ! -f "$repository_dir/tsconfig.wordpress-tests.json" || ! -f "$repository_dir/vitest.wordpress.config.ts" ]]; then
    fail 'repository WordPress JavaScript test configuration is missing.'
  fi
  printf '%s\n' 'Running ESLint and TypeScript checks for plugin JavaScript...'
  (
    cd "$repository_dir"
    node_modules/.bin/eslint \
      wordpress-plugin/clm-overseer-suite/assets \
      wordpress-plugin/clm-overseer-suite/tests \
      vitest.wordpress.config.ts
    node_modules/.bin/tsc --noEmit --project tsconfig.wordpress-tests.json
    npm run test:wordpress-js
  )
fi

printf '%s\n' 'All release gates passed.'

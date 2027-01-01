# Repository guide for agents

This repository holds **Congregation Assistant**: a WordPress plugin, the
Android app that pairs with it, and the iPhone/iPad web app the plugin serves.

## This repository is public

Everything here can be read by anyone: files, commits, branches, issues, pull
requests and their comments. Never put any of this in one of them:

- a real person's name, a congregation's name, an address, a phone number, an
  email address, or a real place on a map. Tests, examples, screenshots and
  the changelog use made-up people and places;
- the address of a congregation's own site, or a server's sign-in name;
- keys, passwords, one-time codes, database exports or logs from a real site;
- a folder of somebody's computer (`/Users/…`, `/home/…`).

Commit with your GitHub no-reply address, not your own email address. A name
that has been pushed stays in the history, so look at the diff before you push.
Enable the repository's pre-commit hook once after cloning with
`git config core.hooksPath .githooks` so staged private keys, forbidden secret
filenames, local machine paths, and personal commit email addresses are blocked
before commit creation. The hooks in that folder also run a `pre-commit` or
`pre-push` hook you already have in `.git/hooks`.

## Products and folders

| Folder | What it is |
| --- | --- |
| `wordpress-plugin/clm-overseer-suite/` | The WordPress plugin (PHP). It is the server for everything else: the WordPress console, the public forms, the mobile REST API (`/clm-mobile/v1`) and the participant/administrator web app at `/clm/app/`. Its own docs are in `docs/` and `readme.txt`. |
| `android-app/` | The native Android app (Kotlin, Jetpack Compose). It talks only to the plugin's mobile API. See `android-app/README.md` and `DISTRIBUTION.md`. |
| `contracts/fixtures/` | JSON fixtures of the mobile API. The plugin's PHPUnit and JS tests and the Android unit tests all read them, so a change to the API changes a fixture and both sides. |
| `docs/` | `WORDPRESS-ARCHITECTURE.md`, the plugin's architecture and threat model. |
| Root `package.json`, `package-lock.json`, `eslint.config.mjs`, `tsconfig.wordpress-tests.json`, `vitest.wordpress.config.ts` | JavaScript tooling for the plugin's assets, tests, `bin/` scripts, and root ESLint configuration. The plugin's Vitest tests read files relative to the repository root, so these stay at the root. |
| `.github/workflows/` | `wordpress-plugin.yml`, `android-app.yml`, and `privacy-guardrails.yml`. |

## Running the checks

GitHub Actions runs every check on a pull request. On your own computer:

- Privacy guardrails, from the repository root: enable the pre-commit hook once
  with `git config core.hooksPath .githooks`, run the scanner manually with
  `python3 scripts/check_privacy_guardrails.py --staged` (or `--working-tree`),
  and run its unit tests with
  `python3 -m unittest discover -s scripts -p 'test_*.py'`.

- JavaScript, from the repository root: `npm ci --ignore-scripts`, then `npm
  run lint` (enforces zero warnings across plugin assets, tests, `bin/`
  scripts, and root ESLint configuration; keep that script name because CI and
  `wordpress-plugin/clm-overseer-suite/bin/release-gate.sh` call it), `npm run
  typecheck`, `npm run test:wordpress-js` (keep that script name: CI and
  `wordpress-plugin/clm-overseer-suite/bin/release-gate.sh` call it) and `npm
  run test:node`.
- PHP, in `wordpress-plugin/clm-overseer-suite`: `composer install`, then
  `composer lint`, `composer analyse` and `composer test`.
- Android, in `android-app`: `./gradlew testDebugUnitTest lintDebug lintRelease`
  (fails on Android lint warnings and Kotlin compiler warnings),
  `bash scripts/assert_no_lint_findings.sh app/build/reports/lint-results-debug.sarif`,
  `bash scripts/assert_no_lint_findings.sh app/build/reports/lint-results-release.sarif`,
  and `python3 -m unittest discover -s scripts -p 'test_*.py'`. For the full CI
  verification suite, run
  `./gradlew --no-daemon --stacktrace testDebugUnitTest assembleDebugAndroidTest lintDebug lintRelease verifyVerificationApk bundleVerification`.
- The production ZIP is built by `wordpress-plugin/clm-overseer-suite/bin/build-zip.sh`
  into `wordpress-plugin/dist/` and must be reproducible (two builds give the
  same SHA-256). Local builds run `bin/release-gate.sh` by default; pass
  `--skip-release-gate` (alone or with `--wporg`) to bypass it when quality
  checks have already run, as in CI.
- `bin/build-zip.sh --wporg` builds `clm-overseer-suite-wporg.zip` for
  WordPress.org: the same plugin without the `Update URI` header. Never
  install that one on a real site, and never remove the header from the
  source: it stops WordPress.org offering updates by folder name.

## Versions

A change that ships in the plugin or the app bumps its version in the same
commit, and the commit title ends with, for example, `(plugin 0.1.181, app
0.30.0)`. The plugin bumps its patch version; the app bumps the minor version
for a feature and the patch version for a fix.

- Plugin, in `wordpress-plugin/clm-overseer-suite/` (tests pin all seven
  copies): `clm-overseer-suite.php` (the `Version:` header and
  `CLM_OVERSEER_SUITE_VERSION`), `readme.txt` (`Stable tag:` and a new
  changelog entry at the top), the `CLM_OVERSEER_SUITE_VERSION` fallbacks in
  `includes/Admin.php`, `templates/public-form.php` and
  `templates/participant-web-app.php`, and `tests/PluginTest.php`.
  The same changelog entry also goes at the top of `changelog.txt`, which
  holds every release. `readme.txt` keeps only the ten newest, so remove its
  oldest entry in the same commit (a test compares the two files).
- Android: `android-app/app/build.gradle.kts` (`versionCode` and
  `versionName`), `android-app/scripts/verify_distributable_apk.py` and
  `android-app/scripts/test_verify_distributable_apk.py`.

Everything under `wordpress-plugin/clm-overseer-suite/` except `bin/`,
`tests/` and the PHP tool configs ships in the ZIP (with a production-only
`vendor/`), including `docs/` and `readme.txt`, so editing a plugin doc is a
plugin change too. Two open branches that claim
the same version can merge without a conflict; the second to merge re-bumps.

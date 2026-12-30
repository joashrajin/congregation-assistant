# Congregation Assistant

Congregation Assistant runs one congregation's Christian Life and Ministry
meeting schedules, service groups, field-service reports, support rosters,
public talks, emergency contacts, and territory cards from a dedicated
WordPress site. This repository holds:

| Part | Folder |
| --- | --- |
| The WordPress plugin, which is the server for everything below | [`wordpress-plugin/clm-overseer-suite`](wordpress-plugin/clm-overseer-suite) |
| The Android app | [`android-app`](android-app) |
| The participant and administrator web app for iPhone and iPad, served by the plugin | part of the plugin |
| The mobile API fixtures both sides are tested against | [`contracts/fixtures`](contracts/fixtures) |

## WordPress plugin

The native plugin in
[`wordpress-plugin/clm-overseer-suite`](wordpress-plugin/clm-overseer-suite)
brings the scheduler, groups, participants, field-service reports, support,
analysis, public talks, emergency, and territory workflows into one dedicated
WordPress site. Its console is limited to explicitly provisioned WordPress
users with a Congregation Assistant role; the only logged-out pages are
object-specific, expiring emergency and visiting-speaker invitation forms plus
the data-empty web-app shell at `/clm/app/`. Assignment data is returned only
after that browser has been explicitly paired.

Start with the plugin's [`readme.txt`](wordpress-plugin/clm-overseer-suite/readme.txt),
the [privacy/security operating guide](wordpress-plugin/clm-overseer-suite/docs/PRIVACY-SECURITY.md),
the [migration/cutover guide](wordpress-plugin/clm-overseer-suite/docs/MIGRATION.md),
and the [WordPress backup/restore runbook](wordpress-plugin/clm-overseer-suite/docs/BACKUP-RESTORE.md).
The mobile REST API is documented in
[`docs/MOBILE-API.md`](wordpress-plugin/clm-overseer-suite/docs/MOBILE-API.md).
The architecture and threat-model decisions are summarized in
[`docs/WORDPRESS-ARCHITECTURE.md`](docs/WORDPRESS-ARCHITECTURE.md).

The production ZIP is built with
`wordpress-plugin/clm-overseer-suite/bin/build-zip.sh` into
`wordpress-plugin/dist/`; the build is reproducible and runs the release gate
(PHP and JavaScript checks) first.

## Android app

The native companion in [`android-app`](android-app) pairs directly with the
plugin. It shows minimized meeting schedules and, for explicitly authorized
administrator devices, supports narrow last-minute assignment changes without
exposing the wider WordPress console. See the
[Android README](android-app/README.md) and the
[distribution guide](android-app/DISTRIBUTION.md).

## iPhone and iPad web app

Participants on iPhone, iPad, or another supported browser can instead install
the plugin's same-origin web app at `/clm/app/`. A participant pairing shows
only that participant's assignment overview, stores no assignment list
persistently, and has no administrator controls. An administrator pairing of
the same installed web app opens a separate administrator shell with only the
sections that administrator's roles allow. See the
[participant web-app guide](wordpress-plugin/clm-overseer-suite/docs/PARTICIPANT-WEB-APP.md).

## Contracts

[`contracts/fixtures`](contracts/fixtures) holds JSON examples of the mobile
API. The plugin's PHPUnit and JavaScript tests and the Android unit tests read
the same files, so a change to the API shows up on both sides.

## Checks

CI is in [`.github/workflows`](.github/workflows): `wordpress-plugin.yml` and
`android-app.yml`. The root `package.json` holds only the plugin's JavaScript
tooling (ESLint, TypeScript and Vitest), which runs from the repository root:

```bash
npm ci --ignore-scripts
npm run lint               # ESLint on the plugin's assets and tests
npm run typecheck          # tsc on the plugin's TypeScript tests
npm run test:wordpress-js  # Vitest (jsdom)
npm run test:node          # node --test on the plugin's *.node-test.mjs files
```

The PHP checks run inside the plugin folder:

```bash
cd wordpress-plugin/clm-overseer-suite
composer install
composer lint && composer analyse && composer test
```

## Privacy

This repository is public. The people, congregations and places in the tests,
examples and screenshots are made up. Please keep real ones out of issues and
pull requests too, and never attach an export or a log from a real site.

## License

GPL-2.0-or-later, see [`LICENSE`](LICENSE). The libraries it uses keep their
own licenses.

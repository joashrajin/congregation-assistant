# Congregation Assistant

Congregation Assistant runs one congregation's midweek and weekend meeting
schedules, service groups, field-service meetings and reports, support rosters,
public talks, public witnessing, notice board, hall cleaning, shepherding
calls, emergency contacts, and territory cards from a dedicated WordPress site.

**It is open source and completely free.** All of the code is here: the server,
the Android app and the iPhone/iPad web app. Anyone can read how it handles a
congregation's information, run it on their own site, change it, and share it
under the same license. We will never ask for any payment: there is no paid
version, no subscription and no advertising. You only need your own WordPress
hosting. Everyone is welcome to [contribute](#contributing).

It is an independent project. It isn't made, endorsed or supported by any
religious organization.

This repository holds:

| Part | Folder |
| --- | --- |
| The WordPress plugin, which is the server for everything below | [`wordpress-plugin/clm-overseer-suite`](wordpress-plugin/clm-overseer-suite) |
| The Android app | [`android-app`](android-app) |
| The participant and administrator web app for iPhone and iPad, served by the plugin | part of the plugin |
| The mobile API fixtures both sides are tested against | [`contracts/fixtures`](contracts/fixtures) |

## Self-hosted or hosted for you

**This repository is the self-hosted version.** Your congregation chooses the
WordPress host, decides who can manage the server, and keeps the database and
the encryption keys itself. Choose it if you want the most control over your
security. The site is then also yours to look after: it is only as safe as its
hosting, its updates and its backups.

**A hosted version is in beta:** the
[Congregation Assistant Platform](https://github.com/joashrajin/congregation-assistant-platform),
powered by Spacefast. It will let approved congregations connect easily: a
congregation applies, and once approved it gets its own separate workspace and
database, with no WordPress site to set up. The servers are then run for you, by
the platform's operator and Spacefast, and not by your congregation. It is open
source too, and does not have everything the plugin has yet.

## WordPress plugin

The native plugin in
[`wordpress-plugin/clm-overseer-suite`](wordpress-plugin/clm-overseer-suite)
brings all of these workflows, with records, analysis and exports, into one
dedicated WordPress site. Its console is limited to explicitly provisioned
WordPress users with a Congregation Assistant role; a site Administrator
without one can only open the screen that gives out access. These pages open
without a login:

- the emergency-information form, for one family, through an expiring
  invitation link. The visiting-speaker form works the same way, but is
  switched off unless a site turns it on;
- the web-app shell at `/clm/app/`, which holds no data. Assignment data is
  returned only after that browser has been explicitly paired;
- the connect page at `/clm/connect/`, which opens a one-time connect link in
  the Android app; and
- the hall rota at `/clm/hall-rota/`, which shows congregation names and
  cleaning and gardening dates to whoever has its private link, while the
  Coordinator has that link turned on.

It needs WordPress 6.9 or newer (a single site with HTTPS, not Multisite), PHP
8.2 or newer, and two secret keys of your own in `wp-config.php` before you
activate it. To install it, build the production ZIP as described below and
follow **Installation** in the plugin's
[`readme.txt`](wordpress-plugin/clm-overseer-suite/readme.txt).

Then read the [privacy/security operating guide](wordpress-plugin/clm-overseer-suite/docs/PRIVACY-SECURITY.md),
the [migration/cutover guide](wordpress-plugin/clm-overseer-suite/docs/MIGRATION.md),
and the [WordPress backup/restore runbook](wordpress-plugin/clm-overseer-suite/docs/BACKUP-RESTORE.md).
The mobile REST API is documented in
[`docs/MOBILE-API.md`](wordpress-plugin/clm-overseer-suite/docs/MOBILE-API.md).
The architecture and threat-model decisions are summarized in
[`docs/WORDPRESS-ARCHITECTURE.md`](docs/WORDPRESS-ARCHITECTURE.md).

The production ZIP is built with
`wordpress-plugin/clm-overseer-suite/bin/build-zip.sh` into
`wordpress-plugin/dist/`; the build is reproducible and runs the release gate
(PHP and JavaScript checks) first. It needs PHP, Composer 2.4 or newer, Node.js
24 or newer, `rsync` and `zip`, and `npm ci --ignore-scripts` run once in the
repository root.

## Android app

The native companion in [`android-app`](android-app) pairs directly with the
plugin and needs Android 10 or newer. It is on
[Google Play](https://play.google.com/store/apps/details?id=com.congregation_assistant).
It shows the meeting schedules, the person's own assignments and the notice
board, and sends their monthly field-service report, away dates and notices to
the scheduler. Explicitly authorized administrator devices also get the tools
their role allows, such as assignment changes, public talks, attendance,
territory cards, publishers and emergency contacts, without exposing the wider
WordPress console. See the
[Android README](android-app/README.md) and the
[distribution guide](android-app/DISTRIBUTION.md).

## iPhone and iPad web app

Participants on iPhone, iPad, or another supported browser can instead install
the plugin's same-origin web app at `/clm/app/`. An iPhone or iPad needs iOS or
iPadOS 16.4 or newer. A participant pairing shows that participant's own
assignments, the read-only congregation schedule and the notice board, sends
their field-service report, and has no administrator controls. For weak
connections it keeps an encrypted copy of the last Overview, schedule and
notices on the device for up to 30 days, which can be turned off in Settings.
An administrator pairing of the same installed web app opens a separate
administrator shell with only the sections that administrator's role allows.
See the
[participant web-app guide](wordpress-plugin/clm-overseer-suite/docs/PARTICIPANT-WEB-APP.md).

## Contracts

[`contracts/fixtures`](contracts/fixtures) holds JSON examples of the mobile
API. The plugin's PHPUnit and JavaScript tests and the Android unit tests read
the same files, so a change to the API shows up on both sides.

## Checks

CI is in [`.github/workflows`](.github/workflows): `wordpress-plugin.yml` and
`android-app.yml`. The root `package.json` holds only the plugin's JavaScript
tooling (ESLint, TypeScript and Vitest), which needs Node.js 24 or newer and
runs from the repository root:

```bash
npm ci --ignore-scripts
npm run lint               # ESLint on the plugin's assets and tests
npm run typecheck          # tsc on the plugin's TypeScript tests
npm run test:wordpress-js  # Vitest (jsdom)
npm run test:node          # node --test on the plugin's *.node-test.mjs files
```

The PHP checks need PHP 8.2 or newer and run inside the plugin folder:

```bash
cd wordpress-plugin/clm-overseer-suite
composer install
composer lint && composer analyse && composer test
```

The Android checks need JDK 17 and the Android SDK and run inside the app
folder:

```bash
cd android-app
./gradlew testDebugUnitTest lintDebug
python3 -m unittest discover -s scripts -p 'test_*.py'
```

## Contributing

Everyone is welcome to contribute. Report a mistake or suggest an idea by
[opening an issue](https://github.com/joashrajin/congregation-assistant/issues),
or fork the repository and send a pull request. [`AGENTS.md`](AGENTS.md)
explains the folders, the checks and how versions are numbered. It is written
for coding agents, and is just as useful to people.

If you find a security problem, please don't describe it in a public issue.
Open one that only asks for a private way to report it.

## Privacy

This repository is public. The people, congregations and places in the tests,
examples and screenshots are made up. Please keep real ones out of issues and
pull requests too, and never attach an export or a log from a real site.

## License

Congregation Assistant is free software. You can redistribute it and/or modify
it under the terms of the GNU General Public License as published by the Free
Software Foundation, either version 2 of the License, or (at your option) any
later version (`GPL-2.0-or-later`). It comes without any warranty. See
[`LICENSE`](LICENSE) for the full text of version 2.

This covers the plugin, the Android app and the web app. The libraries they use
keep their own licenses. Some of those fit only version 3 of the GPL, which "any
later version" allows.

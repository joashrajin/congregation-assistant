# WordPress consolidation architecture

The original CLM Tool was designed for one congregation on a LAN-only Raspberry
Pi (that Next.js app was retired on 2026-11-15). The WordPress version changes that threat model: every module is now
internet-reachable even when authorization prevents anonymous access. The
conversion is therefore a native PHP/MySQL rebuild with server-side group
authorization, not a wrapper or iframe around the Next.js process.

## What moves into WordPress

* Dashboard, participants, service groups, field-service reports.
* Meeting workbook import, weeks, parts, assignments, comparisons, analysis,
  support rosters, schedules, and document exports.
* Public talks, speaker invitation/confirmation, media, and reminders.
* Emergency families, invitation/intake, consent, deletion requests, maps, and
  exports.
* Territory records, geometry, assignments, cards, analysis, and overseer
  workflows from the separate `SERVICE-OVERSEER` source.
* WordPress-native users, capabilities, REST nonces, privacy hooks, cron, audit,
  retention, and WP-CLI migration.

Cloud D1/R2 mirrors, cloud admin accounts, sync endpoints/tokens, arbitrary
remote API URLs, and the raw SQLite backup download do not move across.

## Authorization model

`clm_group_overseer` is a minimal role. Primitive capabilities separately
control group members, reports, emergency records, meeting programs, support,
talks, territories, exports, security, access administration, and audit review.
The authoritative `clm_overseer_groups` table maps a WordPress user to explicit
group scopes.

One narrower authority comes from the group record instead of a WordPress
account (since plugin 0.1.226): the publisher named as a group's overseer or
assistant overseer (`clm_groups.primary_participant_id` /
`assistant_participant_id`) reads that group's field-service reports, prints
its PDF and fills in missing reports, for last month or this month only, on
his publisher connection. `Groups::led_groups()` reads it live on every
request (group active, not deleted, not merged; publisher active, not
departed, in that group, an elder or ministerial servant) and throws when it
cannot be read, so the request (`GET /me` included) fails closed with a 500
rather than a 403, or a `GET /me` without `groupLeader`, that would read as
lost leadership. `Field_Service::as_device_leader()` limits the domain to
exactly those groups. His fill-ins carry no remarks (400
`remarks_not_allowed`), and on his own row and the rows of the people he may
report for from his own app (`Self_Reports::reporting_ids()`) remarks follow
`GET /reports`' rule, so a secretary's notes on them never reach his device.
A change of overseer or assistant is audited
per publisher (`participant.group_leader_changed`). It is separate from `clm_overseer_groups`;
nothing syncs the two.

Every list query includes authorized group IDs in SQL. Every detail/mutation
rechecks ownership inside the operation. The browser never supplies an
authoritative group/family/talk mapping. Congregation-wide meeting-program,
support-roster, public-talk, and global-security/settings operations require
their own capability plus an authoritative assignment to every active group;
they are not implied by ordinary group access.

The privacy notice people confirm reading in the apps (since plugin 0.1.239)
adds no capability and no device scope. The Secretary and the Coordinator
write it through `GET`/`PUT /clm/v1/privacy-notice`, behind
`clm_manage_group_members` and, to save, every active group; the Secretary
does not hold `clm_manage_security`, so it is not part of the settings
routes. Every connected device confirms through
`POST /clm-mobile/v1/privacy-notice/acknowledgement` under the scopes of
`GET /me`.

Pioneer hours and auxiliary pioneer applications (since plugin 0.1.240) add no
capability and no device scope either. A regular pioneer's own hours are
reached only through `/clm-mobile/v1/pioneer-hours` under `assignments:self`,
and the server reads the publisher's record to decide who is a regular
pioneer. A publisher applies to auxiliary pioneer through
`/clm-mobile/v1/auxiliary-pioneer` under `assignments:self`. Applications are
answered by an account that is exactly the Coordinator, the Secretary or the
Service Overseer (`Capabilities::exact_messaging_role()`, read fresh on every
call): on an administrator device through
`/clm-mobile/v1/auxiliary-pioneer/applications` under `schedule:read`, and in
WordPress through `/clm/v1/auxiliary-pioneer/applications` behind
`clm_access_console` plus the same role check and a browser session.

The notice board adds none either. Only the exact Coordinator or Secretary
(`Capabilities::exact_notice_board_role()`, read fresh on every call) posts,
changes, pins and turns off notices, adds files and approves what others send
(since plugin 0.1.322; the Service Overseer posted too before). The Service
Overseer still opens the Notice Board page and sees every notice
(`Announcements::can_open_board()`). Every current active elder, from any
connected device of theirs, and the Service Overseer send a new notice or a
change for approval through `/clm-mobile/v1/messages/proposals`, under
`schedule:read` or `session:self`; that they are an elder now is read from the
publisher's record on every request, and under the access lock for a write. In
WordPress the same goes through `/clm/v1/announcements/proposals`.

Emergency export and reveal are independently granted and audited. WordPress
Administrator/Editor roles do not automatically receive operational or
emergency capabilities, although infrastructure administrators remain part of
the technical trust boundary.

## Storage model

Private `{$wpdb->prefix}clm_*` relational tables are used instead of posts,
postmeta, or Media Library records. This avoids revisions, feeds, search,
generic REST exposure, and third-party post hooks.

High-risk notes, contacts, addresses, speaker details, deletion-request text,
territory geometry, secrets, and private media are encrypted. Structured fields
needed for authorization, scheduling, reporting, uniqueness, and sorting remain
queryable. These include participant names, group and assignment eligibility,
field-service counts, schedule/assignment data, family labels/relationships,
talk dates/titles/status, territory locality/type/status/assignment history, opaque
IDs, hashes, and timestamps. Application encryption therefore limits a
database-only disclosure but does not make the database anonymous. The exact
inventory and operational threat model are documented in
`wordpress-plugin/clm-overseer-suite/docs/PRIVACY-SECURITY.md`.

`clm_privacy_notice_reads` (schema 1.0.71) records who has confirmed reading
the privacy notice: one row per publisher and notice revision, with a hash of
the text WordPress held for that revision at that moment, the time, and the device's ID and platform. It holds no free
text. It is a record that a notice was read, not consent. The notice itself
is one row of `clm_settings`.

`clm_field_service_reports.credit_hours` (schema 1.0.86) is a nullable number
beside `hours` and never part of it. Null means none was recorded. A save that
does not mention credit hours leaves the column alone, so older apps, pages and
imports cannot erase it.

`clm_branch_reports` and `clm_branch_report_entries` (schema 1.0.87) record each
monthly branch report (S-1) that was marked as sent, and exactly which reports
(person and month) were counted in it. `Domain\Branch_Report` is the only place
that counts an S-1. Months are sent in order. A report for a sent month that has
no entry is late and counts in the next S-1 that is not sent; the primary key
(person, report year, report month) keeps it from being counted twice. Entries
with sent year 0 mark reports that existed before the first S-1 marked here; they
count as sent. When that first S-1 is opened again they stay, and an entry with an
empty `participant_id` marks each month they cover, with the time of that first
marking in `category`, so a report that came in since
is still late after a first S-1 is marked anew. Without a Join date, a person added
after the first S-1 was marked has no late report for a month earlier than the one
before they were added. A Join date after the month also keeps a report out of that
month's own S-1. The sent totals are stored and never calculated again.

`clm_pioneer_hours` (schema 1.0.72) holds a regular pioneer's own day-by-day
hours: one row per publisher and day, with the minutes, the credit minutes,
the kind of approved assignment the credit time was for (a closed list) and
an encrypted optional note. Only that publisher's own connected device reads
or writes it (`/clm-mobile/v1/pioneer-hours`, under the existing
`assignments:self` scope); no WordPress screen, administrator route or export
does. Rows go once their day is before the previous service year, and with
the publisher's record. Since schema 1.0.73 an auxiliary pioneer keeps the
same log for the months they are approved (time in the ministry only):
`clm_pioneer_hours_goals` holds the goal they chose for a month (15 or 30
hours, one row per publisher and month, kept and deleted by the same rules),
and `continuous_auxiliary_since` on `clm_participants` holds the month a
continuous auxiliary pioneer's service began, set with the tick and cleared
with it. `GET /me` names an auxiliary pioneer under `pioneerHoursAuxiliary`,
not `pioneerHours`, and the auxiliary answer is sent only to a client that
asks with `auxiliary=1`, so apps from before plugin 0.1.269 are told exactly
what they were told before.

`clm_auxiliary_pioneer_applications` (schema 1.0.72) holds applications for
auxiliary pioneer service (S-205b): the publisher, the month, whether
continuous service was asked for, the status (`open`, `approved`, `declined`
or `withdrawn`), the times, and the WordPress user who answered. It holds no
free text, and only an `open` row is ever answered. Rows go two years after
they were answered, and with the publisher's record. An approved row marks
that month as an approved auxiliary pioneer month in the report forms; it
never writes a field service report. `continuous_applied_at` records when an
approved application's wish to serve continuously was dealt with: the
per-person tick `participants.is_continuous_auxiliary` is set only once the
approved month has begun, at approval for the current month and otherwise by
the daily job (`Auxiliary_Pioneer::apply_due_continuous()`). The same daily
job closes an application nobody answered, as `withdrawn`, once its month is
over (`Auxiliary_Pioneer::close_lapsed()`). Approval reads the applicant's
record again, nobody answers the application of the publisher linked to
their own account, and a person can apply for one month at most three times.

`clm_watchtower_conductors` (schema 1.0.87) says who conducts the Watchtower
study: a `regular` row from each day somebody became the regular conductor (or,
with `switched_off`, the day conductors ended), and a `week` row for a week in
which somebody else does. It is apart from `clm_public_talks` so that a weekend
without a talk has a conductor and an older app that saves a talk cannot erase
him. Who conducts is worked out on every read
(`Watchtower_Conductors::for_dates()`): when the brother is away, has left, is no
elder any more or is the chairman or the reader that day, nobody does, and the
weekend says so to whoever manages the talks. `Weekend_Meetings` puts him and the
programme of a circuit overseer's visit (three columns of
`clm_congregation_events`, the same schema) together for every surface.

`clm_schedule_publications` (schema 1.0.89) says which months of the four
schedules (midweek, support roster, field service schedule, public talks) are
published: one row per schedule and month, with when, by which WordPress user, and
which reminder its planners had. It only decides whether the next name chosen by
hand waits. What is seen is decided by the row that holds the name: `is_draft` on
the assignments of the first three and on `clm_watchtower_conductors`, and
`draft_roles` on `clm_public_talks`, whose chairman can be published while its
speaker waits. So a name that was published is never hidden again, whatever
happens to its month. What auto-fill chooses always waits. A saved version of the
first three schedules keeps the flag with each name, so putting it back publishes
no name that waited; a version from before the update has none, and follows the
month.
`Domain\Schedule_Drafts` holds the rules, the reminders and Publish, which takes
the locks every write of the four schedules takes and publishes only the draft the
caller was shown. Every reader that answers a publisher or writes to one leaves
waiting names out on the server; planners, clash checks, auto-fill and history
count them. The tests keep a list of all readers
(`tests/ScheduleDraftsCensusTest.php`), and one that is not in it fails. The
upgrade marks the months that had names as published, so nobody loses sight of a
name.

`clm_announcement_proposals` (schema 1.0.84) holds what elders send for the
notice board until the Coordinator or the Secretary answers: a new notice, or a
change to one in `clm_announcements` with the revision it was written on. It is
a table of its own so that nothing that lists, counts or sends notices can show
one before it is approved, and the board's version, which any phone may ask for
unsigned, does not change with it. What was sent is never edited: its author
takes it back and sends it again, so the words that are approved are the words
that were read. `decision_note` (schema 1.0.88) is the reason when it was not
approved; only the author and who approves are ever sent it, never the Inbox.
`revises` (also 1.0.88) is the declined row whose text a row is again; it is
checked inside the lock on that row, so the text goes once. The title and the text are not encrypted, as in
`clm_announcements`. Only an `open` row is answered; approving writes to
`clm_announcements` in the same transaction, and a change whose notice says
something else by now is refused. Rows go 30 days after the answer, 90 days
after they were sent without one, and with their author's record. Since plugin
0.1.330 a new notice can wait with files: rows of `clm_private_media` with the
owner type `announcement_proposal`, which approving changes to `announcement` and
the notice's id. What encrypts a file names the file and not its owner, so
nothing is encrypted again.
`clm_announcements.author_participant_id` (also 1.0.84) is the publisher who
wrote a notice, so that their own phones know it is theirs; it is cleared, and
the notice stays, when that publisher is deleted.

`clm_private_media_parts` (schema 1.0.90) holds the files of notices: the
ciphertext in pieces of 512 KiB, keyed by the file and the number of the piece,
so that no single query comes near a host's `max_allowed_packet`. The file's row
in `clm_private_media` has an empty storage locator then. The pieces are written
in the transaction that saves the notice, read back only for somebody who may
see that notice, and deleted with the file. Files of visiting speakers, and
notice files from before 1.0.90, are in the private folder and have a locator.

The data key is a dedicated 32-byte secret outside the database. Purpose keys
are derived with HKDF. Every AEAD envelope binds the site, purpose/table,
record ID, group, schema version, and key ID as additional authenticated data.
Missing keys and authentication failures fail closed and never trigger silent
replacement key generation.

## Public forms

Raw invite tokens are 32 random bytes and stored only as domain-separated
digests. Links place the token after `#`, so browsers do not send it in the
initial request or Referer header. Self-hosted JavaScript exchanges it once via
HTTPS for a short-lived, purpose/object/group-bound HttpOnly session cookie and
a distinct form CSRF value, then removes the fragment from the address bar.

The server ignores any client-supplied object ID. It enforces origin,
content-type, byte limits, strict field schemas, capped invite lifetime,
expiry/revocation/use counts, atomic consumption, idempotency, per-session
attempt budgets, and per-invite active-session caps. Counters are not shared
across unrelated invitees merely because they use the same public IP. Public
responses are generic. Pages use a restrictive CSP, no-store/noindex,
`frame-ancestors 'none'`, `nosniff`, and `Referrer-Policy: no-referrer`.

No public form loads remote scripts, fonts, analytics, geocoders, or map tiles.

## Participant web app

The plugin also serves a standalone progressive web app from `/clm/app/` for
people who cannot use the native Android app, such as participants and
administrators on an iPhone or iPad. It is not a wrapper around
the legacy Next.js service and does not load the active WordPress theme,
`wp_head`, analytics, or third-party scripts. The initial logged-out document
is an inert, data-empty shell with `no-store`, `noindex`, same-origin resource
isolation, and a nonce-based Content Security Policy.
The shell uses `/clm/app/`; its canonical manifest, service worker, app module,
and core module use the exact extensionless routes `/clm/app/manifest`,
`/clm/app/service-worker`, `/clm/app/app`, and `/clm/app/core`. The four original
dotted routes remain exact compatibility aliases on hosts that forward them to
WordPress. WordPress serves the modules as `application/javascript` instead of
relying on hosting-specific `.mjs` MIME mappings. The shell, connect and
hall-rota pages and the service worker keep the `no-store` policy. The
data-empty modules (app, core, admin, admin-ops) and the manifest are served
with `Cache-Control: private, no-cache` and a strong SHA-256 `ETag`: the
browser may keep its own copy but asks WordPress before every use, and gets
`304 Not Modified` with no body when the file has not changed. The console's
`admin-app.js` and `admin.css`, served only to signed-in console users, carry
the same kind of `ETag` with `private, max-age=3600, must-revalidate`.
A fixed, allowlisted PHP wrapper streams those immutable sources
because WordPress 6.9 and newer include only `.php` and `.html`
templates. The plugin verifies the persisted, independently versioned rewrite
contract before marking the route upgrade complete.

On WordPress.com, the plugin overrides public Coming Soon rendering only after
an allowlisted resource query is bound to its byte-exact request path. The two
invitation forms are bound to their paths in the same way (a query string may
follow), and the Privacy Policy page counts only when it is published, has no
password and is the one post the main query loaded
(`Public_Forms::filter_coming_soon_page`). It does not make any other page
public. Truly Private Atomic sites block the request
before this application boundary and also block the signed REST API, so they
cannot host the participant app.

An administrator creates a `clientType: web` pairing grant for one of two
kinds of connection. Either grant is server-bound to that client type, so the
Android client cannot exchange it, and the exchange and every later signed
request must come from the site's own origin. Like every one-time code made on
the Mobile App page (since plugin 0.1.220), it works once within 24 hours, is
bound to its maker's account, password and authority rather than the browser
session, and can be revoked under **Waiting one-time codes** until it is used.
Since plugin 0.1.230 the Coordinator or the Secretary can also make a
participant web grant on any of their administrator devices
(`POST /clm-mobile/v1/connect-links` with `clientType: web`; the Android app
offers it under More > Connect phones, and the iPhone/iPad administrator web app,
which already makes connect links there, may call it too). It is the same
participant web grant, but made, bound, counted, listed and revoked as a
connect link (`source = 'link'`): the issuer check is the connect links'
(the exact Coordinator or Secretary who still sees the participant's group),
and it is revoked under **Connect links**.

Since plugin 0.1.230 nobody chooses the kind of a code or link. The maker
picks the person and the device, and one server rule decides
(`Mobile::connect_person()`, `connect_account()`): an administrator when the
publisher is linked to a Coordinator, Secretary or Service Overseer account
that `admin_pairing_plan()` accepts, or to a Group Overseer who coordinates
public talks (his phone carries the public-talk scopes), and a publisher
otherwise (every other Group Overseer included). WordPress's **Create one-time
code** sends `{mode: "auto"}` with the person, and its **Connect links**, the
phone's More > Connect phones and the iPhone/iPad web code all follow the same rule.
An administrator's code or link is an administrator grant with that account's
plan; only the account itself or the exact Coordinator may make one, from
WordPress or an Android administrator phone (never from the iPhone/iPad
administrator web app), and the phone's one is made under the access lock
after the phone, the maker and the plan are read again. The phone's one is also bound to that phone
(`issuer_device_hash()`), so it connects only while that phone is still
connected: disconnecting a lost phone ends every administrator's link and code
it made. Its link carries `m=a`, which the connect page passes on as
`mode=admin`, and works only in the Android app. A publisher's link may be used
by the same-origin web app too, which then gets the web participant scopes
(`is_cross_platform_connect_link_grant()`). A publisher's code or link is refused to a maker whose own role
opens less than that publisher's app would (since plugin 0.1.333,
`publisher_refusal()`): an elder's is for the Coordinator and the Secretary to
make, a family contact's needs the emergency permissions. The same check runs again
when the grant is used.

Since plugin 0.1.221 a web code is 12 characters of Crockford base32 (60 bits
from `random_int`, shown as `XXXX-XXXX-XXXX`) instead of a 256-bit secret, so
it can be typed on an iPhone. `Mobile::pairing_code_or_null()` and the web
app's `normalizePairingCode()` read it the same way: case, spaces and dashes
do not matter, and `O`, `I` and `L` read as `0`, `1` and `1`. A 43-character
code (Android, connect links, older web codes) is used exactly as given. Only
the HMAC keyed with `CLM_TOKEN_KEY` is stored, so a database copy alone cannot
be searched offline; a hash clash at creation is refused by the unique index
and a new code is drawn. Wrong guesses get the generic `invalid_pairing` (a
web request without a `Sec-Fetch-Site` header gets the old-browser 400 for
any well-formed code, since 0.1.236) and count against the
20-per-15-minutes pairing allowance per source. A full
allowance still lets a real code through, but a 12-character code only within
a second ceiling of 200 checks per 15 minutes per source
(`PAIR_SHORT_CODE_OVERFLOW_LIMIT`); past it a short code is a 429. With 1,000
web codes waiting, that is about 1.8 × 10^-11 per day per source, and about
1.8 × 10^-6 per day for 100,000 sources together. The full figures are in
`PRIVACY-SECURITY.md`.

A participant grant (`mode: participant`) gives the browser exactly
`session:self assignments:self`. The first scope allows token refresh,
disconnect, the minimal binding view, and the participant self-service routes
that are also open to every Android participant (`schedule:read`), such as
messages and hall cleaning for a cleaning coordinator. The second allows only
the linked participant's assignment overview. Since plugin 0.1.221 the
participant web app also reads the congregation-wide schedule projection an
Android participant reads: `GET /schedule` accepts `session:self`, and
`Mobile::schedule_response()` answers it only for a `participant` `web` device
with exactly `session:self assignments:self` (any other `session:self` device,
such as a territory-only Group Overseer device, gets 403
`mobile_scope_forbidden` before the schedule is read). The view is the
Android participant's, read-only: no change policy, notice, weekly support
message or manager field. It does not grant candidates, changes, WordPress
cookies, or console access. A group overseer's or assistant's connection also
reaches his group's field-service reports through `assignments:self` (since
plugin 0.1.226), checked live in the handler; no scope changes.

An administrator grant (`mode: admin`) opens the administrator web app. It
carries the same role-derived scopes as the matching Android administrator
grant, so the web app shows only the sections that account's role allows,
such as schedule changes, public talks, territory cards, field-service
reports, the directory and emergency information. Emergency information is
read-only family contacts, unless the account holds
`clm_manage_emergency`: since plugin 0.1.237 such an administrator device
(Android app or web app) can manage families and members, open and edit the
full decrypted family record, create and revoke invite links, and open and
resolve deletion requests. The signed device request stands in for the
browser session those actions need in WordPress; the live capability and
group are checked again under the access lock on every call, every reveal is
audited, and no new scope was added. Since plugin 0.1.336 the **Families** tab
of the apps, for the same accounts, has routes of its own (`/families`), which
read no emergency record and no invite link. WordPress
rechecks the account's live capabilities, scopes and participant link on
every request, as it does for Android. It still gets no WordPress cookies or
console access. Since plugin 0.1.345 it also lists and disconnects the app
connections its account may manage (More > Connect phones), by the same server rule
as the Android app and WordPress; making an administrator's code or link stays on
an Android administrator phone and WordPress.

The territory servant routes (`/clm-mobile/v1/territory-servant`, since plugin
0.1.184) also take `session:self` or `schedule:read`, so no new scope is
needed. They answer only while the device belongs to a territory servant: the
linked publisher is ticked "Territory servant" (and is active, not departed,
and in an active group), or the device is the Coordinator's, the Service
Overseer's, or a ticked publisher's linked administrator phone. That is
checked again on every request, and again under the access lock before every
write. A territory servant's phone or web app then gets every territory card's
current holder and the card requests, can give cards out, mark them returned,
and approve or decline requests, and can download the S-13 territory record
PDF (the assignment history for a service year with every holder's name).
Each of these actions is audited with the device ID; a give-out, return or
approval is written in the same transaction as its audit event. Every other
device gets `isTerritoryServant: false` and 403 `territory_servant_required`.

The attendance routes (`/clm-mobile/v1/attendance*`, updated in plugin 0.1.215)
also accept `schedule:read` or `session:self` so any active elder (whose linked
publisher is ticked "Elder", is active, not departed, and in an active group),
even in participant or territory-only mode, can view and record meeting
attendance and view attendance graphs alongside Congregation Records
administrators (`attendance:read`/`attendance:write`). `/clm-mobile/v1/me`
exposes `canViewAttendance` and `canEditAttendance`, rechecked live from the
publisher record on every read and again under the provisioning lock before
saving. Since plugin 0.1.307 each meeting has a count in person and a count
online, and approved hall attendants and sound operators may enter them for
this week and last week, by the same live check (`attendanceEntry` in `/me`).
Since schema 1.0.85 `/attendance/memorial` keeps the Memorial's attendance for
the same people, apart from the meetings. Only the Coordinator and the
Secretary enter the number of partakers; other elders and records
administrators read it, and an attendant is never sent it or the earlier years.
WordPress stores which publisher entered each count and lets an attendant
change only an empty count or their own. Every save names what the app had
read, so two people cannot overwrite each other unseen.

The hall rota's view-only link (since plugin 0.1.200) is the one page outside
the signed API that shows congregation data to someone without a pairing:
`/clm/hall-rota/#k=<key>`, served like the connect page (exact path, no theme,
`no-store`, `noindex`, no referrer, a nonce CSP whose `connect-src` is this
site only). The key is a 256-bit capability the Coordinator turns on, renews
or turns off; it is stored encrypted, compared in constant time, and carried
after "#" and then in a POST body, so it never reaches access logs or Referer
headers. The unsigned `POST /clm-mobile/v1/hall-rota` answers only the next 26
weeks as congregation names and dates, never a group or person, so a leaked
link discloses which congregation cleans which week and nothing else.

The private P-256 signing key and the key used to encrypt session credentials
are created as non-extractable WebCrypto keys and retained in IndexedDB.
When offline copies are enabled, encrypted 30-day read-only snapshots of
the Overview (own assignments and public witnessing shifts, the next public
talk, the group's meetings for field service and group visits), schedules, minimal profile identity, and
user-selected S-12 territory maps are stored in IndexedDB
(`clm-participant-offline-v1`) while sensitive operational modules (Emergency,
Field Service reports, Directory, Attendance, Shepherding visits and notes,
notices for the elders, notices that wait for approval, S-13 PDFs) stay in
memory only. Turning offline copies off deletes the snapshots and the maps. The
service worker caches only the static, data-empty app shell on the
same origin (`clm-app-shell-v1`) and never caches `/clm-mobile/v1/` API
responses. Owner-bound enrollment and refresh journals use conditional
IndexedDB updates so delayed tabs cannot overwrite or erase a newer
connection; disconnect cleanup is bound to the original device ID. These
controls reduce casual disclosure, but browser storage is not equivalent to
Android Keystore: same-origin script compromise or a compromised
device/browser may still use the keys. That is why administrator web pairing
should be given only to known overseers on personally controlled devices with
a screen lock, and connected web devices reviewed regularly under Mobile App.

When notifications are turned on in the installed PWA (**Settings →
Notifications**), or while **Instant alerts** are on in the Android app (since
0.77.0: on by default, on a phone that has Google Play services and allows the
app's notifications), the browser or the app sends a Web Push subscription
(`GET/PUT/DELETE /clm-mobile/v1/web-push/subscription`, `POST
/clm-mobile/v1/web-push/test`),
validated against an allowlist of push vendors and encrypted at rest in
`wp_clm_web_push_subscriptions`. WordPress delivers RFC 8291 (`aes128gcm`) + RFC
8292 (`VAPID` ES256) notices directly to the push service. The Android app gets a
generic wake-up signal without participant names, assignment details, or message
bodies. The web app's notice can hold, inside the encryption, the person's own new
assignment or the title of a notice, never anything about another publisher
(`Notifications::alert_for_participant()`, `Announcements::alert_titles()`); every
notice has one size, so the push service learns nothing from it. WordPress deletes subscriptions immediately on
HTTP `404`/`410`, opt-out, disconnect, or device revocation, and after three
refusals in a row by the push service. Posting a notice on the notice board, or
approving a new one, only queues the pushes. They are sent after the sender has
the answer (PHP-FPM), or by WP-Cron (the `clm_overseer_web_push_message` event, or the hourly job), so the
sender never waits for a push service.

## Online hosting baseline

Use a dedicated, single-site HTTPS WordPress installation with PHP 8.3+, MySQL 8.0+ or
MariaDB 10.11+, MFA, minimal plugins/themes, disabled public registration,
restricted administrator access, encrypted off-site backups, monitoring, and a
real cron trigger. WordPress documents cookie authentication plus `X-WP-Nonce`
for same-site REST clients, and requires an explicit `permission_callback` for
custom routes. Nonces provide CSRF protection; capability and row-scope checks
provide authorization.

Multisite/network activation is deliberately unsupported. This avoids future
subsites silently missing bootstrap scopes, cron/rewrite provisioning, and a
non-atomic network-wide destructive purge.

Official references:

* [WordPress requirements](https://wordpress.org/about/requirements/)
* [Roles and capabilities](https://developer.wordpress.org/plugins/users/roles-and-capabilities/)
* [REST authentication](https://developer.wordpress.org/rest-api/using-the-rest-api/authentication/)
* [Custom endpoint permissions](https://developer.wordpress.org/rest-api/extending-the-rest-api/adding-custom-endpoints/)
* [Nonces](https://developer.wordpress.org/apis/security/nonces/)
* [Creating plugin tables](https://developer.wordpress.org/plugins/creating-tables-with-plugins/)
* [Plugin privacy guidance](https://developer.wordpress.org/plugins/privacy/)
* [Uninstall lifecycle](https://developer.wordpress.org/plugins/plugin-basics/uninstall-methods/)

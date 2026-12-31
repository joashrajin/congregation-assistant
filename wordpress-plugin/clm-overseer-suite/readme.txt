=== Congregation Assistant ===
Contributors: joashrajin
Tags: congregation, scheduling, privacy, field-service, territory
Requires at least: 6.9
Tested up to: 7.0
Requires PHP: 8.2
Stable tag: 0.1.337
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

A private, capability-scoped congregation operations suite for WordPress.

== Description ==

Congregation Assistant consolidates the existing CLM Tool scheduler, service
groups, field-service reporting, support roster, public talks, emergency
contacts, and territory workflows into a native WordPress plugin.

Historical `clm` prefixes remain in internal identifiers so upgrades preserve
encrypted data, database tables, capabilities, REST clients, and automation.

The plugin is intended for a dedicated, HTTPS-only, single-site WordPress
installation. WordPress Multisite/network activation is deliberately refused.
There is no public directory. WordPress users must be explicitly provisioned
with exactly one Congregation Assistant role: Coordinator, Service Overseer,
Secretary, or Group Overseer. Every sensitive query is scoped on the server to
the user's assigned groups; congregation-wide records require verified access
to every active group. Coordinator, Service Overseer, and Secretary
require an authoritative assignment to every active group; Group Overseer is
limited to explicitly selected groups. A Group Overseer receives a read-only
view of direct open territory assignments for that WordPress account plus open
group allocations in those explicitly selected groups, can request a card for
those groups, and can mark that work complete. A card in those groups that is
assigned to another overseer or a circuit overseer stays closed: when
requesting a card, the Group Overseer sees only its number, locality, holder's
name, and assignment date. Private notes, assignment history, and
territory-management actions remain unavailable. A Group Overseer also arranges
his groups' meetings for field service, and to choose a conductor sees the
names, groups and appointments of all the congregation's elders and
ministerial servants.

The plugin supports a dedicated single-site WordPress installation on any host
that meets its security and runtime requirements. It detects verified
WordPress.com hosts only to select accurate provider-specific privacy wording;
other installations use neutral wording and must identify their actual hosting,
backup, mail, and security providers. Hosting safeguards reduce risk but cannot
guarantee absolute security.

The only logged-out surfaces are expiring, revocable invitation forms for a
specific emergency family or visiting public speaker and the data-empty
participant web-app shell. Invitation secrets are placed in URL fragments so
normal web-server access logs do not receive them. The web app receives
assignment data only after explicit device pairing.

On WordPress.com, public Coming Soon mode is bypassed only for the participant
app's exact standalone routes, the two invitation forms, and the published
Privacy Policy page. A truly Private Atomic site still blocks both the app and
its signed REST API and is not a supported participant-app host.

Privacy defaults:

* No analytics, remote fonts, CDN scripts, or automatic geocoder calls. The
  authenticated territory-card editor loads only the OpenStreetMap viewport an
  overseer opens. For a user-requested road lookup, the browser sends only one
  enclosing bounding rectangle per drawn boundary section to WordPress and
  WordPress relays those rectangles to the configured road provider. If the
  expanded lookup fails transiently, WordPress may relay the same rectangles
  once more in a named-road-only fallback; exact vertices stay local, and
  assigned card views and PDFs use the encrypted saved snapshot instead.
* No Cloudflare D1/R2 mirror and no second admin/password system.
* Public invitation workflows fail closed until a public, unpassworded,
  canonical same-origin HTTPS Privacy Policy is published.
* Sensitive records are encrypted with a dedicated key kept outside the
  WordPress database.
* Emergency access, reveals, exports, deletions, access changes, and key events
  are audited without recording decrypted payloads.
* Sensitive REST responses are non-cacheable.
* Public invitation and mobile-authentication failure budgets use keyed,
  non-identifying source buckets: exact IPv4 (including IPv4-mapped IPv6) and
  native IPv6 /64 prefixes. The /64 boundary prevents ordinary IPv6 privacy
  address rotation from resetting a budget, at the deliberate cost of sharing
  one allowance among legitimate clients on the same delegated /64. Forwarded
  addresses are considered only through explicitly configured exact proxies.
* Optional connected-device clients use short-lived, device-bound
  credentials. Android exposes only minimized midweek, support, service, and
  weekend schedule data, a participant-scoped assignment overview for local
  reminders, capability-scoped last-minute meeting, service, weekend, or
  support-roster swaps, and role-scoped territory-card allocation metadata,
  highlighted-road names, and the validated saved S-12 JPEG downloaded only
  when opened. Depending on the account's fixed role, an administrator device
  can also request territory cards, mark assigned cards complete, approve or
  decline card requests, enter monthly field-service reports for its groups,
  read the current-publisher directory (names and groups; gender only for
  accounts that may edit it) and add or edit a publisher's name, group, and
  gender, and read emergency family summaries without contact details.
  Participant devices bind directly to the selected participant record
  and do not need WordPress accounts. A group's overseer and assistant overseer
  also see their group's field service reports on that connection (since
  0.1.226), checked against the group record on every request. A newly paired administrator device also
  receives **My assignments** when Roles & Access explicitly links that
  account to its participant record. Logging out of WordPress does not
  disconnect a paired phone, and neither does leaving it unused: its login
  never expires. Revoke it under **Mobile App**, disconnect it from the phone,
  or change the account password. Removing a role, capability, group
  scope, or participant link also stops the affected functions on the next
  request. The participant web app shows
  that person's assignment overview and the read-only congregation schedule
  (what an Android participant phone sees: no candidates or private notes, and
  no contact details apart from the family's own emergency record), and lets them send their monthly field-service report (and the
  report of anyone they have been allowed to report for). If the person turns on notifications in its Settings, the
  plugin stores that device's encrypted Web Push subscription and sends
  notices that only that device can read: they can name the person's own assignment or
  public witnessing shift and its date, or the title of a new notice on the notice board. An
  Android phone (app 0.77.0 or newer) is only told that something is new, while
  **Instant alerts** are on, which they are from the start (see External
  services). Unless
  **Keep a saved copy** is turned off in its Settings, it keeps an encrypted
  copy of the last Overview and the last schedule and
  any territory maps the person chooses to save in the browser for up to 30
  days; report details stay in memory. The plugin
  stores no reminder content. These projections do not grant a
  WordPress module or edit capability excluded from the account's fixed role.
* A territory servant's phone or participant web app (a publisher ticked
  "Territory servant"), and the Coordinator's and Service Overseer's phones
  and administrator web apps, also get every territory card's current holder and the card requests, can
  give cards out, mark them returned, and approve or decline requests, and
  can download the S-13 territory record PDF, which is the assignment history
  for a service year with every holder's name. Each of these actions is
  audited with the device, and the tick is checked again on every request,
  so unticking someone stops the tools on their next request.
* Source workbooks and generated exports are not published through the Media
  Library.
* Weekly support email is off by default. Copying a minimized assignment
  message is a deliberate operator action; the plugin does not contact a
  messaging provider.
* Deactivation keeps data; destructive uninstall is disabled unless explicitly
  armed in advance by a Coordinator.

This plugin cannot protect data from the WordPress hosting/root administrator,
malicious PHP running on the same site, or loss of the encryption key. Use a
dedicated installation with a minimal plugin/theme set, MFA, encrypted backups,
and restricted hosting access.

== Installation ==

1. Create a dedicated WordPress installation using HTTPS and disable public
   registration, comments, XML-RPC, and unused Application Passwords.
2. Use PHP 8.3+, MySQL 8.0+ or MariaDB 10.11+ where possible, and select
   any non-plain structure under **Settings → Permalinks**.
3. Generate two independent 32-byte secrets and place them in `wp-config.php`
   or environment-backed constants before activating:

       define( 'CLM_DATA_KEY',  'base64:<32-byte-random-value>' );
       define( 'CLM_TOKEN_KEY', 'base64:<different-32-byte-random-value>' );

   Generate each value with:

       php -r 'echo base64_encode(random_bytes(32)), PHP_EOL;'

4. Keep the data key separate from database backups. Losing it makes encrypted
   records unrecoverable. Storing it in the same unencrypted backup defeats
   database encryption.
   Known `*.wordpress.com` and `*.wpcomstaging.com` hosts are detected for
   provider-specific disclosures. If a genuine WordPress.com site uses a custom
   domain, also set:

       define( 'CLM_HOSTED_ON_WORDPRESS_COM', true );

   Leave this false or undefined on Studio and other hosts. It controls wording
   only and does not weaken any security requirement.
5. To enable encrypted visiting-speaker media, create a private directory
   outside `ABSPATH` and every web document root, owned by the PHP service
   account with mode `0700`, then add for example:

       define( 'CLM_PRIVATE_MEDIA_PATH', '/srv/private/clm-media' );

   The feature remains safely disabled if this is absent. Allow at least a
   16 MiB PHP POST body and 192 MiB available PHP memory for the 8 MiB file cap.
   The files of the Notice Board need the same limits but no folder: they are
   kept encrypted in the database.
6. Before using the one-time WP-CLI importer or reconciliation CSV exporter,
   create a separate non-web-served directory owned by the WP-CLI operating-
   system account with mode `0700`, then configure for example:

       define( 'CLM_PRIVATE_MIGRATION_DIR', '/srv/private/clm-migration' );

   Frozen SQLite databases, their `-wal`/`-shm` companions, and generated CSVs
   must be direct children. Source files must be owner-only and the exporter
   creates new files atomically with mode `0600`. Do not map this directory in
   the web server, a CDN, a backup browser, or a file-sharing service.
7. Install and activate the plugin while signed in as the initial accountable
   operator. If activation runs through WP-CLI, pass that account with `--user`;
   command-line activation stores only a non-authorizing marker. The same user
   can bind the one-hour setup window by visiting Congregation Assistant over
   HTTPS while setup is still empty. If an import creates real groups or scopes
   first, the stale marker is ignored and cannot block normally authorized
   access. The activating user is provisioned with the exact Coordinator role
   profile; the setup marker grants no additional capability. Operational
   modules remain group-scoped while that Coordinator creates the real groups
   and deliberately saves the required scopes.
8. Before entering live schedules, open Congregation Assistant settings and
   verify the site timezone, congregation name, midweek and weekend meeting
   weekdays, midweek start time, default country, support-role definitions,
   service-schedule labels and enabled kinds, cart weekday, reminder lead days,
   support-section headings, support-digest lead time, cancelling event types, territory service-year
   start month, mail-delivery-metadata retention, import-metadata retention, and
   other retention settings. The
   supplied values preserve historical upgrade behavior and are only starting
   values for a fresh install. Create the congregation's actual groups and
   participants; none are seeded.
9. If an authorized operator normally signs in through WordPress.com SSO,
   verify that
   their provider-backed session can open WordPress administration. Congregation
   Assistant uses the current cookie-authenticated browser session together
   with request nonces, required capabilities, and authoritative group scope;
   it does not require a separate local-password or plugin unlock.
10. Assign exactly one Congregation Assistant role to each operational account.
   Assign Coordinator, Service Overseer, and Secretary to every active group;
   assign Group Overseer only to the groups that person oversees. Require MFA
   for every such account, provision a second Coordinator or other effective
   access manager for recovery, and then downgrade or remove the initial
   operator's Coordinator role if it is no longer appropriate.
11. Complete and publish the site's personal-information notice under Settings
   > Privacy, including the responsible party, approved purposes and lawful
   bases, retention/backup periods, actual hosting and international processing,
   rights/contact procedure, and each enabled provider. Review and, when
   required, execute the applicable provider agreement. The plugin supplies
   suggested policy text but does not publish it automatically.
   Emergency and visiting-speaker invitation workflows remain unavailable
   until a public, unpassworded, canonical same-origin HTTPS policy is
   published. See
   `docs/PRIVACY-NOTICE-TEMPLATE.md`.
12. Install, activate, and configure WP Mail SMTP. Congregation Assistant sends
   public-talk and weekly support reminders only through WordPress `wp_mail()`,
   does not override the SMTP sender or transport, and pauses reminders unless a
   complete, non-default WP Mail SMTP mailer is available and its Do Not Send
   option is clear. Send a successful test from WP Mail SMTP > Tools > Email
   Test before go-live.
13. Configure a real system cron to call WordPress cron for time-sensitive talk
   and support reminders; WP-Cron alone is traffic-dependent.
14. After old reminder jobs are disabled and test-email inbox receipt is
    confirmed, a Coordinator may separately enable public-talk reminders
    and the weekly support digest in Congregation Assistant settings. Both are
    off by default. The weekly digest must target an approved Coordinator with
    explicit access to every active group.

Do not migrate live data through a browser upload. Use the bundled WP-CLI
migration command from a protected local path after following the cutover guide.

== Congregation profile ==

Settings are congregation-owned rather than inferred from the plugin author's
deployment. Calendar settings control the midweek and weekend weekdays,
midweek export start time, cart weekday, territory service-year start month,
and event types that cancel both meetings of a week unless the event itself
says otherwise. A circuit-visit event is a
reschedule rather than a cancellation: that week's midweek meeting is treated
as the configured circuit-visit weekday (Tuesday by default) for availability,
assignments, reminders, mobile views, and exports. Address forms use the
configured default country; leaving it blank requires the operator to enter one.

Support roles are configured as a JSON object keyed by a stable alphanumeric
role ID. Each entry keeps a display `label`, `enabled` state, one supported
participant `approvalField`, a stable lowercase `kind`, a `security` or `sound`
digest `section`, compatibility `genders` metadata, a `midweek`, `weekend`, or
`both` meeting scope, and a zero-to-twelve-week cooldown. Support assignments
are always restricted to male participants regardless of that legacy metadata.
The two stable digest section IDs keep configurable display labels, which also
label their optional contact fields. Disable a role instead of deleting it when
its history must remain readable.

Service-schedule configuration retains the three stable workflow IDs
`cart_group`, `weekday_group_lead`, and `first_week_afternoon_lead`; each can be
renamed or disabled without changing its server-validated recurrence and
eligibility rules. Public-talk reminder lead days and the weekly support-digest
lead day/hour are configurable, as is the 1-to-365-day source-free workbook
import-metadata retention period. Existing `thursday`/`sunday` availability
aliases and historical database identifiers remain readable for compatibility,
but new screens describe them semantically as midweek/weekend.

The workbook importer currently supports the official English Meeting Workbook
EPUB structure. Calendar configuration changes date normalization; it does not
translate workbook headings or add another source format.

== Access model ==

Every active operational account has exactly one fixed, mutually exclusive
Congregation Assistant role:

* `clm_coordinator` receives every active Congregation Assistant capability and
  explicit scope over every active group. It does not receive WordPress core
  Administrator powers.
* `clm_service_overseer` receives group-roster visibility, field-service,
  territory, and Service Schedule access across every active group. It does not
  receive Meeting Schedule or Support Roster access.
* `clm_secretary` receives group and participant maintenance, field-service,
  emergency management and export, group-data export, and Meeting and Service
  Schedule access across every active group. It does not receive Support Roster,
  Public Talks, territory, security, or access-management access.
* `clm_group_overseer` receives group-roster visibility and field-service
  report input only for explicitly selected groups, plus a read-only view of
  direct open territory assignments for that account and open group allocations
  in those groups, with the ability to request cards and mark completed work.
  A card in those groups assigned to another overseer or a circuit overseer
  shows only its number, locality, holder's name, and assignment date in the
  request picker. Private notes, assignment history, and territory-management
  actions remain unavailable. A Group Overseer also arranges his groups'
  meetings for field service; to choose a conductor he sees the names, groups
  and appointments of all the congregation's elders and ministerial servants,
  as every account that arranges these meetings does.
* Only `clm_coordinator` holds `clm_manage_shepherding`. WordPress's
  Shepherding screen stays Coordinator-only; since 0.1.235 every current
  active elder also reads, adds and changes shepherding calls and their notes
  (never a call that visits him) from a connected phone or the iPhone/iPad web
  app, and only the Coordinator deletes a call.

Two congregation-wide duties sit on top of the fixed roles:

* Public Talk Coordinator is a special duty the Coordinator grants under Roles
  & Access to an elder or ministerial servant with every active group. It
  inputs Sunday public-talk information, speaker names and visiting-speaker
  details in WordPress and on an administrator phone.
* Territory servant is a tick on the publisher record (Participants), set by
  the Coordinator or the Service Overseer (under Edit in either publisher
  list; since 0.1.215 the tick is in the Edit participant dialog). Any
  publisher can be ticked, with
  or without a WordPress account. Their Android phone and the iPhone/iPad web
  app then show every territory card and who has it, and let them give cards
  out to a group or the circuit overseer, mark cards returned, approve or
  decline card requests, and download the S-13 territory record. A WordPress
  login linked to a ticked publisher, with every active group, manages
  territories in WordPress too. The Coordinator's and Service Overseer's
  phones get the same tools. A territory servant cannot tick others. Each
  action is audited with the device, and the tick is checked again on every
  request.

Both are rechecked on every request and end when the tick, link, office or
scope lapses, or the publisher becomes inactive or leaves.

Role capabilities are fixed server-side and cannot be combined or supplemented
with an arbitrary plugin-capability selection. The protected access API rejects
multiple or unknown roles, an active request that omits the current role
contract, and any supplied capability list that does not exactly match the
selected role. Assign these roles only from Congregation Assistant's Roles &
Access screen; they are hidden from WordPress's generic role selector because
that flow cannot save authoritative group scope or the required audit record.
Generic WordPress role changes are blocked while an account holds a managed
Congregation Assistant role; remove or change it through Roles & Access first.
The verified schema upgrade maps a legacy state to a fixed role only when every
capability in that target profile was already effective. A non-Administrator
access manager can become Coordinator because that authority already permits
provisioning it; arbitrary partial grants and plugin capabilities inherited
from custom WordPress roles are removed fail closed for deliberate review.

The Service Schedule provides three stable workflow kinds whose labels and
enabled states are congregation-configurable: a weekly cart group, a weekly
appointed group lead, and a monthly first-week afternoon lead. The cart
weekday is configurable. The appointed-lead eligibility and date constraints
remain server-enforced for each stable workflow kind. A participant's
membership dates must cover the assignment date. The server derives the
selected participant's current group under a row lock, and every edit uses an
optimistic record version. The console returns only eligible names/group IDs,
provides responsive edit and clear controls, and creates a minimized copy-ready
summary for deliberate sharing in the approved congregation chat. Existing
assignments are rechecked against current group, participant, appointment, and
membership status when read; stale rows are visibly marked and copied with
`REVIEW REQUIRED`. Weekly reads include adjacent-month rows whose ISO week
overlaps the displayed month, preventing an invisible occupied slot at month
boundaries.

The WordPress Administrator role receives only Congregation Assistant
access-management recovery, not operational or emergency-record capabilities.
That recovery capability remains present when an Administrator is assigned a
lower operational role or no operational role. Plugin-managed role changes
remove direct per-user overrides that could cancel recovery; removing the
WordPress Administrator role removes recovery. It still grants no
congregation-record access.
The WordPress Editor role receives no Congregation Assistant capabilities
automatically. A site/hosting administrator remains part of the technical trust
boundary because they can change PHP code or read server secrets.

Meeting-program, support-roster, public-talk, service-schedule, and global-security/settings
responsibilities operate across the congregation. Those capabilities are
accepted only when the user also has an explicit authoritative scope for every
active group. Creating or reactivating a group adds it automatically to every
Coordinator, Service Overseer, and Secretary account that already covers all
the other active groups and still has exactly its role's fixed permissions,
so those accounts keep their congregation-wide modules. Any other account is
left unchanged and must be updated in Roles & Access before its
congregation-wide modules become available again.

Accounts with effective console or access-management authority cannot use
WordPress Application
Passwords. Reading the access directory requires a current cookie-authenticated
WordPress browser session, a valid request nonce, the access-management
capability, and applicable authoritative group scope. If site-level MFA is
configured, WordPress or its identity provider applies it while establishing
that session rather than through a second plugin password prompt. A verifiably empty new
install gives only its accountable activating operator a one-hour setup window
bound to that exact browser session and provisions that account with the fixed
Coordinator profile. WP-CLI activation creates only a non-authorizing marker
in addition to that role. The marker can bind only while setup remains verifiably empty;
after an import or other configuration it is ignored and cannot deny normally
authorized access. The window permits creating the congregation's actual
number of groups and is permanently consumed when that operator's first
role scope is saved. If that exceptional window expires, it is not renewed:
the accountable administrator can resume and finalize setup from a new
cookie-authenticated WordPress browser session without a separate local
password challenge, subject to the same capability, scope, and nonce checks.
Manager recovery checks use effective WordPress authorization rather
than capability-key searches, and access provisioning verifies persisted roles
and direct/effective Congregation Assistant capabilities before adding group
scope and again before reporting success. A mismatch revokes scopes and
sessions instead of leaving partial access active.

== External services ==

The selected WordPress host necessarily processes hosted requests, site
content, and backups according to its configuration and terms. Identify the
actual host and any separately acting provider in the site's privacy review.
Congregation Assistant itself makes no optional outbound provider call merely
by loading its public forms or ordinary administration screens. Opening the
authenticated territory-card editor requests the visible viewport from the
configured OpenStreetMap-compatible tile provider; choosing **Find roads inside
boundary** sends only one smallest latitude/longitude bounding rectangle for
each drawn boundary section to the authenticated WordPress endpoint, which
relays those rectangles to the configured Overpass service. If the expanded
lookup fails transiently, WordPress may relay the same rectangles once more in
a named-road-only fallback. Exact boundary vertices remain in the browser,
returned roads are clipped locally, and no WordPress cookie, nonce, or browser
referrer is forwarded to that provider. The tile service receives the browser's
ordinary network metadata and viewport; the road service receives the hosting
server's ordinary network metadata and bounding rectangles. No tiles are
prefetched or offered for offline download, and
the saved encrypted snapshot is used for assigned-card views and PDFs. An
overseer authorized for every active group can load one congregation master
KML/KMZ reference from the Territory Admin screen for the current authenticated
browser session. It is reused across S-12 card editors, parsed without remote
links, and its source file and reference layer are not retained after parsing.

The default browser tile provider is
`https://tile.openstreetmap.org/{z}/{x}/{y}.png`; the default server-side road
provider is `https://overpass-api.de/api/interpreter`. Operators may replace them with
the `CLM_TERRITORY_TILE_URL` and `CLM_TERRITORY_OVERPASS_URL` constants or the
`clm_overseer_territory_tile_url` and
`clm_overseer_territory_overpass_url` filters. The tile value must be an HTTPS
template containing exactly one `{z}`, `{x}`, and `{y}` placeholder and no
other placeholder; the road-data value must be an HTTPS URL without embedded
credentials or a fragment. An invalid override disables that service instead
of silently falling back to a public default.
Public-talk reminders and weekly support digests
remain off until a Coordinator enables them and are paused unless WP Mail
SMTP has a complete non-default mailer. Once an operator enables an SMTP relay
or API mailer, the recipient address and minimal reminder content leave
WordPress, and that provider becomes an additional data processor/operator. The
same review applies to an additional WAF/challenge service, replacement map
tile or road-data provider, geocoder, malware scanner, monitoring service,
backup service, or object-storage
provider. Document enabled providers in the site's privacy notice.

The Support Roster can also produce copy-ready messages for configured role
sections. Congregation Assistant does not call a messaging provider or include
a recipient phone number. If an overseer pastes the text into a messaging
service, its site/date context, configured role labels, and participant names
leave WordPress and become subject to that service, the selected chat
membership, device backups, and its retention terms. Copy also uses the device
clipboard, whose history or synchronization features may retain the text. Use
only the approved congregation chat.

Summary of the third-party services the plugin can contact:

* **OpenStreetMap standard tile server** (`tile.openstreetmap.org`, run by
  the OpenStreetMap Foundation), by default. Used to show the map background
  in the authenticated territory-card editor. When: only while that editor is open.
  Sent: the visitor's browser requests the map tiles for the visible
  viewport, with its ordinary network metadata (IP address, user agent). No
  congregation data is sent. Terms:
  [Tile Usage Policy](https://operations.osmfoundation.org/policies/tiles/)
  and [Terms of Use](https://osmfoundation.org/wiki/Terms_of_Use). Privacy:
  [OSMF Privacy Policy](https://osmfoundation.org/wiki/Privacy_Policy).
* **Overpass API** (`overpass-api.de`, run by FOSSGIS e.V.), by default. Used
  to find road names inside a territory boundary. When: only when an authorized overseer
  chooses **Find roads inside boundary**. Sent: from the WordPress server, one
  latitude/longitude bounding rectangle for each drawn boundary section, with
  the server's ordinary network metadata. No names, notes, cookies or nonces
  are sent. Terms:
  [FOSSGIS OSM server terms of use](https://www.fossgis.de/arbeitsgruppen/osm-server/nutzungsbedingungen/).
  Privacy:
  [FOSSGIS privacy policy](https://www.fossgis.de/datenschutzerkl%C3%A4rung/).
* **Push services** (Web Push). Used to deliver notifications to a participant
  web-app device and, with Android app 0.77.0 or newer, to an Android phone.
  When: on a web-app device only after a person turns on notifications on that
  device; on an Android phone from the first connection, without asking again,
  when the phone has Google Play services and allows the app's notifications,
  until the person turns **Instant alerts** off in the app's Settings. The
  plugin then sends test notifications, assignment and report reminders, and
  new-message or inbox alerts to the push address that the device's browser,
  or Google Play services on the phone, created. Sent: from the WordPress
  server, an encrypted message of one fixed size, signed with the site's own
  VAPID key, and this website's address. For the Android app the message holds
  only the notification type and the app path. For a web-app device it can also
  hold the words of the alert: the person's own assignment or public witnessing
  shift (new, changed or cancelled) with its date, time and place, how many names wait
  in a schedule the person plans, the title of a new notice, or what kind of update it is. Only that device
  has the key to it; the push service cannot read it. The push
  service is chosen by the device's browser, not by the plugin (for the
  Android app it is Google's), and by default only these providers are
  accepted:
  * Apple Push Notification service (`push.apple.com`):
    [terms](https://www.apple.com/legal/internet-services/terms/site.html),
    [privacy](https://www.apple.com/legal/privacy/).
  * Google Firebase Cloud Messaging (`fcm.googleapis.com`,
    `jmt17.google.com`): [terms](https://firebase.google.com/terms),
    [privacy](https://policies.google.com/privacy).
  * Mozilla Push Service (`push.services.mozilla.com`):
    [terms](https://www.mozilla.org/about/legal/terms/services/),
    [privacy](https://www.mozilla.org/privacy/firefox/).
  * Microsoft Windows Push Notification Services (`notify.windows.com`):
    [terms](https://www.microsoft.com/servicesagreement),
    [privacy](https://privacy.microsoft.com/privacystatement).
* **A replacement map tile or road-data provider**, only when the site
  operator sets one with the constants or filters described above. It then
  receives what the default provider would have received, and its own terms
  and privacy policy apply instead. In the same way, custom code on the site
  can accept another browser push service with the
  `clm_web_push_allowed_endpoint_hosts` filter.
* **Email delivery provider**, only when a Coordinator turns on reminder or
  digest email and WP Mail SMTP is configured with a provider. That provider
  is chosen and configured by the site operator, whose terms and privacy
  policy apply.

== Public-talk reminder email ==

When explicitly enabled, Congregation Assistant creates plain-text reminders
on the configured lead days before an invited or confirmed public talk. Planned
talks are excluded. The neutral email subject does not identify the
organization or event; the body contains the congregation name (from
Settings, or the WordPress site title when none is set) and talk date, but no
private notes, confirmation token, or private link. It is handed to `wp_mail()`
so WP Mail SMTP remains the approved authority for the From address, mailer,
credentials, routing, alerts, and provider-side logging on the required
dedicated site. Remove other mail-transport plugins and resolve every WP Mail
SMTP conflict warning before enabling reminders.

A successful `wp_mail()` return means the configured transport accepted the
message for processing; it is not proof that the recipient received it. Verify
delivery using WP Mail SMTP and the selected provider. Keep email-content
logging disabled where possible, restrict access to metadata logs, and use the
shortest approved retention. Do not grant WP Mail SMTP's site-wide mail-log
access merely because an account has a Congregation Assistant role. See
`docs/EMAIL-DELIVERY.md`.

== Weekly support-assignment digest ==

An authorized Support Roster user can preview and copy the configured role
sections or a combined message for a selected week. Every enabled role is shown
in its configured order; gaps are marked `UNASSIGNED`. Personal data in the
text is limited to the congregation name (from Settings, or the WordPress site
title when none is set), meeting dates, configured role
labels, assigned participant names, and `UNASSIGNED` warnings. It excludes
group IDs, contact details, private notes, availability, approval flags, and
admin links.

Automated weekly email is independently off by default. When enabled by a
Coordinator, the hourly job sends one summary on the configured lead day
before the resolved midweek meeting, after the configured site-local hour. It
rechecks that the selected WordPress recipient still has console and Support
Roster capabilities plus authoritative scope for every active group. A
week in which special events cancel both meetings is suppressed; with one
cancelled, only the duties of the other are sent. The deduplication log stores only
week/occurrence/recipient IDs, included block keys, a keyed content hash, state,
attempt count, timestamps, and fixed local error codes; it stores no message
body, participant name, email address, or provider error text. Send hours are
limited to 00:00–23:00 site time.

== Migration ==

Before cutover, freeze writes and fully pull pending emergency submissions,
deletion requests, talk confirmations, edits, and media from the existing
online modules. See `docs/MIGRATION.md` in the plugin source.

Do not migrate the old custom user/password tables. Create fresh WordPress
accounts, require secure sign-in and MFA, assign exactly one of the four fixed
roles to each approved user, and explicitly apply the role's required group
scope.

== Secure browser exports ==

Schedule, support-roster, territory-map-card, field-service, and emergency
exports are available only to explicitly capable overseers. Every download
requires HTTPS, one
explicit active group scope, a current cookie-authenticated WordPress browser
session, a valid request nonce, and a second authorization check at stream
time. If site-level MFA is configured, WordPress or its identity provider
applies it while establishing the session; the export does not ask for a
second plugin password. Parameters and nonces are submitted
by POST; personal data is never put into a download URL.

Exports are streamed with no-store headers and are never placed in the Media
Library. Spreadsheet cells are protected against formula injection. The
browser's downloaded copy is outside WordPress control and must be moved to an
approved encrypted location or securely deleted under the local retention
policy. See `docs/EXPORTS.md` for the format and field boundaries.

Territory-card PDFs are printable copies rather than backups. The CLI territory
CSV deliberately excludes saved JPEG snapshots and editor metadata; preserve
the encrypted map-card table through an approved full database/site backup and
retain the matching key escrow.

== Uninstall ==

Deactivation preserves all records. Normal uninstall also preserves records.
Destructive removal requires both an explicit, short-lived purge setting and a
server-side opt-in constant set to the boolean `true`:

    define( 'CLM_ALLOW_DATA_PURGE', true );

Always verify an encrypted backup and key escrow before arming a purge. A failed
table drop retains the site UUID/options/capabilities so removal can be safely
diagnosed and retried; WordPress Multisite purge is not supported.

== Changelog ==

The ten most recent releases are listed here. The full release history is in `changelog.txt`, included with the plugin.

= 0.1.337 =

* **A livestream from the branch office on a Sunday.** Under **Public Talks** a weekend can now be a **Livestream from the branch office** instead of a public talk. Choose it at the top of **Add talk** or **Edit**. It has a title, an opening prayer and a closing prayer, and nothing else: no speaker, chairman, Watchtower conductor or reader is asked for or shown as missing.
* Left without a title, it is called like the special event of that day, and of several like the shortest. When it moves to another date it is called like the event there, unless you chose the title yourself.
* For the two prayers you can choose the brothers who are approved for prayer and free on that date, two different ones. They see it among their own parts in the app and are reminded of it, and it is on the schedule and in the PDF for the hall. It waits as a draft until the month is published, as every name does.
* When a talk becomes a livestream, the brothers whose part falls away are told, the Watchtower conductor too. Tell a visiting speaker yourself. A livestream can become a talk again in WordPress.
* Coordinators can also add and change a livestream in the web app. The Android app, 0.99.2 and earlier, shows it with both names after the title, but cannot change it.
* A brother can say **I can't do this part** for a prayer as for any other part, on Android from app 0.99.2. That version also shows such a request to the coordinators; an older one leaves it out.
* The database gets three new columns (schema 1.0.94). Goes with Android app 0.99.2 and earlier.

= 0.1.336 =

* **Families have a place of their own.** In WordPress there is a **Families** tab under People & Groups, and in both apps under People. It lists the families of each service group with their members, the primary contact and who can send reports, and there you add, change and delete a family. It does not load or show any emergency details. Only the Coordinator and the Secretary have it at first, as before.
* **Emergency** still does everything it did: the emergency information, the invitation links, the requests to delete and the export.
* **Ask the families to look at their emergency information.** On the Emergency screen in WordPress, **Emergency info request** asks every family at once. The primary contact, and whoever may send the family's reports, gets one notification and a card on the Overview of the app. They change the details, or press **Still up to date**. The card goes away once the family has answered.
* The same page shows which families have answered and how to reach the others: in the app, with a secure link, or by asking them yourself.
* The apps and WordPress now say "family" everywhere, no longer "household".
* Small repairs in WordPress: the preview of **Auto-fill** for talks and the page with the hall cleaning plan no longer show the word "null", and on a phone a page with a table is no longer wider than the screen.
* Goes with Android app 0.99.0. The database does not change.

= 0.1.335 =

* The examples in the documentation and in this change history use made-up names. Nothing works differently.

= 0.1.334 =

* **Cart Witnessing: groups take turns.** A repeating Cart Witnessing meeting can now go from group to group: Group 1 this week, Group 2 next week, and so on. On **Field service meetings**, add or edit the meeting, choose Cart Witnessing and then **Groups take turns** under **Who goes**, put the groups in order and choose the first turn. It works for weekly and monthly meetings, in WordPress, in the web app and in the Android app.
* **Special weeks:** when an event cancels the weekend meeting, such as an assembly, a Cart Witnessing meeting on a Saturday or Sunday of that week is skipped by itself, and the group whose turn it was goes the next time. From Monday to Friday an event that cancels the midweek meeting counts. **Hold it anyway** keeps the date.
* **Whose turn:** a new button on the meeting shows the next 13 dates (six for a monthly meeting) with the group that goes and the events of each week. There you can skip any other week and undo it again. The group of a skipped week goes the next time, unless you choose that it misses its turn.
* **Another group for one date:** **Change this date** gives one date to another group. Nobody else's turn moves.
* **Who can change it:** the Coordinator, the Service Overseer and the Secretary, because the turns are of every group. A Group Overseer sees them all. A publisher's Overview has only the dates of their own group.
* **Field service meetings PDF:** it has the group that goes on each date, and "Not held" with the event for a week that is skipped.
* A Cart Witnessing meeting for one group stays as it is until you change it. Android apps before 0.98.0 do not list a meeting whose groups take turns, because they would show it as one group's.
* Goes with Android app 0.98.0. Upgrades the database to schema 1.0.93.

= 0.1.333 =

* **Connecting an elder's phone** is now for the Coordinator and the Secretary only. An elder's app opens shepherding notes, and whoever makes a code or link can also use it himself. The Service Overseer and a Group Overseer who coordinates public talks could make one for an elder, and so read notes that their own role may not see.
* **Connecting a household's contact,** or somebody who may report for the family, is for the Coordinator and the Secretary only, because that app opens the household's emergency details. The Service Overseer and a Group Overseer who coordinates public talks can still connect every other publisher they could connect before.
* **Whom you cannot connect** stays in the list on the **Mobile App** page, with the reason. Everybody can still connect their own phone.
* **Codes and links that still wait** are checked again when they are used: one that its maker could no longer make connects nobody. Phones and tablets that are connected already stay connected, so look through **Connected devices** once for an elder's or a contact's device that somebody else connected.
* **Shepherding calls to an elder's own family:** an elder no longer sees, adds or changes a call that visits his wife, his child or anyone else in his family under **Emergency**, on his phone or in the web app. Until now this held only for a call that visits himself, so he could read the private notes about his family. The Coordinator still sees every call and gives these to another elder.
* **Last visits** already left the elder's family out. A call that visits one of them together with somebody else now counts for nobody there, as a call that visits him does.
* **Before you publish a month:** in WordPress, in the web app and in the Android app, the Publish window now starts with the names that **need a look**, because somebody is away or has left, and with everyone who has no app: **No app: tell them yourself**. **Copy list** copies whom to tell of which date and part. All names by date are under it, behind **Show all names by date**.
* **After you publish it:** when somebody in it has no app, the window stays open with that list until you choose **Done**, so that you can still copy it. The Android app can also share it. A regular Watchtower conductor who is replaced for a week is in the list too, with "no longer assigned".
* **Publish without an answer:** when the connection drops while you publish in WordPress or the web app, the window asks WordPress what happened instead of publishing again, and **Check status** asks once more. A month that is archived meanwhile can't be published.
* **Drafts in the Android app:** an administrator's Overview has one line for each schedule with names that must go out soon, and the Schedule has all its **Publish** bars together at the top, under **Drafts to publish**.
* **Remind a publisher of a report:** on the Field service page in WordPress, in the web app and in the Android app, a publisher whose report for last month is not in yet has a **Remind** button. The publisher gets "Please send your field service report for November 2026." in the Inbox, with the usual alert. A group's overseer and assistant can remind the publishers of their own group, and whoever manages the reports in WordPress those of their groups. Nobody gets more than one such reminder in 24 hours, whoever sends it. A publisher who does not use the app gets none, and you are told so. The audit log has "Field service report reminder sent", without a name.
* **Branch report:** the lists of what is missing have buttons to open the S-21, enter the report or edit the publisher. When a month does not load, the page stays and offers to try again. The Android app shows the S-1 note for a month without reports too.
* **Regular Watchtower conductor in Settings:** a change that is not saved yet now shows on **Schedules & Ratings** and in the bar at the bottom, and leaving the page warns about it. **Save settings** saves it too, before the other settings, and still asks when he is already the chairman or reader on a coming weekend. If he cannot be saved, the other settings are not saved either, and your choice stays.
* **Watchtower conductor for one weekend:** the chairman and the reader of that day are greyed out in the list. After you choose another weekend, **Save conductor** waits until the brothers for that weekend have loaded.
* **Complete departure:** the button beside somebody whose last day has passed now opens the same list as **Mark departed**: duties to give to somebody else first, reminders, and the S-21 PDF of the last two service years. The last day that was recorded is filled in. Before, it only asked "Complete participant departure?".
* **Chairman and reader for the circuit overseer's visit:** **Choose chairman and reader** opens a small window for only that, in WordPress and in the apps. The whole talk is still under **Edit**.
* **Business and letter-writing cards** now say so in more places. In WordPress: under **Card requests**, in both lists under **History**, and on **Territory Progress**. In the Android app and in both web apps: on a request for such a card. A house-to-house card has no label, as before.
* **Territory Progress:** when there is more than one type of card, **Type** shows only the cards of one type. The search also finds a type, such as "letter writing".
* **Choosing several files for a notice, in the web app:** a file that can't be added, because it is of another kind, too large or empty, no longer stops the files after it. The app adds the others and says of each one what is wrong with it.
* **A notice you took back or revise, in the administrators' web app:** when its file does not open, or needs a second tap on an iPhone or iPad, the form says so itself. The message was behind the form.
* **Notice Board in WordPress:** while a file is being added to a notice, its button says "Adding file…" and waits, so a second file is not chosen for nothing.
* **Files while you edit a notice:** you can add and remove files in the form itself, in WordPress and in the web app. A change that waits for approval also shows the files that the notice already has.
* **VoiceOver says how many cards or notices a filter shows:** in the web app, choosing a type of territory card, or a category on the Notice Board, now also says for example "3 Business territories shown" or "2 Letters notices shown". The focus stays on the button you chose.
* **Keyboard and screen readers:** the focus stays where it was after you save maps for offline use and after you use the pioneer log.
* **Faster:** the Territory tab, searching names in **Swap** and in **Last visits**, opening the Android app, saving an event, going back to an earlier version of a month, and the Groups page.
* **Behind the scenes:** the emergency form, the visiting speaker's form and the upload of a speaker's file now share the code that opens and saves what was sent. Nothing changes in what people see or do, or in the checks.
* Goes with Android app 0.97.0. Upgrades the database to schema 1.0.92.

= 0.1.332 =

* **Archiving a month too early:** the question before you archive a month now warns when it still has meetings or service dates to come, and names the next one. An archived month is locked, so a late swap would not be possible. A month's last week can run into the next month: the support roster for December ends with the meeting on Sunday 3 January. You can still archive the month.
* **A locked month is easier to see:** in Edit mode, the Android app and the web app now show "December 2026 is locked" above the names of an archived meeting schedule or support roster, and how to open it again: on **Meeting Schedule** or **Support Roster** in WordPress, choose **View archived months**, then **Restore month**. A service duty says which month of the **Service Schedule** is archived. Older Android apps get new words too, without the panel.
* **Change history** of an archived meeting schedule or support roster in the apps now says that the month is archived, and no longer offers to go back to an earlier version, which WordPress refuses. **Undo** says it too: it said that the schedule had changed.
* **Files of a notice** are shown without their names. Open a notice, and a picture shows itself, and of a PDF you see the first page, also in the lists of notices that wait for approval. A tap opens the whole file, as before. A closed notice without a text says "Picture", "PDF document" or "2 pictures". On an iPhone or iPad this needs only the plugin; in other browsers a PDF stays a line to tap. Files over 2 MB stay a line too, so that nobody downloads them without asking for it. The names are still there for who adds or removes a file, and on the file itself when it is opened. The audit log calls it "File of a notice shown or opened", and has it once a day for each file and account. Publishers have no account, so those on the same network share one entry.
* A library that helps to make the PDFs (html5-php) is updated to 2.13.1, which closes a security hole in it. The plugin did not use the part that had it.
* Goes with Android app 0.96.0. The database does not change.

= 0.1.331 =

* **Do not use for meeting parts** now also sets the auto-assignment frequency to 0%. In the publisher's form it changes as soon as you tick it, and it stays at 0% while the tick is on. The bulk change and the CSV import do the same.
* **Everyone who already has it** goes to 0% with this update.
* **Auto-fill leaves them out of the support roster too**, because the frequency counts there as well. You can still choose them for a support duty yourself.
* **When you clear it,** the frequency goes back to Normal (100%), unless you choose another one in the form.
* **Participants list:** people who have departed are no longer in the list, nor under **Dates & availability**. The line above the list says how many are left out. To see or restore them, choose **Departed** under Status; the list stays on it while you edit or delete somebody.
* **Groups page:** people who have departed are no longer listed or counted under a group, except a group overseer or assistant who still has to be replaced.
* **Talk by chairman:** when the Meeting Workbook says "Talk by chairman" for a part of Apply Yourself to the Field Ministry, the import now names the part "Talk by chairman", without an assistant, and gives it to the chairman of the week. The name follows the chairman, as it does for the opening and concluding comments. For a week you imported earlier, open **Edit part details** on the schedule board and choose the part type **Talk by chairman**; that sets the title and the assistant too.
* Upgrades the database to schema 1.0.91. The Android app does not change.

= 0.1.330 =

* **Documents and pictures on the Notice Board:** a notice can now be only a title and a file: a PDF, such as a letter or the schedule, or a picture (JPEG, PNG or WebP). In the form the file comes before the text, and with a file the text is optional. In the apps the file is at the top of the notice, with a button to open it. A photo in another format is refused as soon as it is chosen.
* **A photo does not tell where it was taken.** The place, the time, the phone and a film that some phones hide in a photo are taken out before it is saved. The picture itself stays as it is.
* **Files work without a private folder.** The files of notices are now kept in the site's database, encrypted as before, so nothing has to be set up on the server and files can be added on WordPress.com too. A file is deleted 30 days after its notice ended or was turned off, or as soon as you remove it. The site needs HTTPS; if anything else is missing, the Notice Board in WordPress says what. A file that was stored in the folder before still opens. Visiting-speaker media still needs `CLM_PRIVATE_MEDIA_PATH`.
* **Older Android apps** show such a notice with "See the attached file." as its text.
* **An elder who sends a new notice for approval** can add the file too, and then needs no text. The Coordinator or the Secretary opens it before approving, and it goes on the board with the notice. In a notice that was taken back or not approved the file is still there when it is sent again. A change to a notice cannot bring a file, but needs no text when the notice has one. To approve a notice with a file in the Android app, update it to 0.95.0.
* **iPhone and iPad web app:** when the device's date or time was wrong by more than a few minutes, the app could think that it was disconnected and had to be connected again. It now stays connected and says that the date and time look wrong. When an administrator's app cannot start, it offers **Try again** and no longer looks as if the connection were lost.
* Goes with Android app 0.95.0. Upgrades the database to schema 1.0.90.

= 0.1.329 =

* **Draft and publish:** the midweek schedule, the support roster, the field service schedule and the public talks stay a draft until you publish them, one month at a time. Until then publishers see "Not published yet" where a name would be, and nobody gets a notice or a reminder. Everyone who plans one of these schedules sees the names, marked **Draft**. **Publish** first shows every name that will go out, who is away or has left since, and who does not use the app and so has to be told by you; then everyone with the app gets a notice as usual.
* **Auto-fill** no longer tells the people it chooses. Their names wait for **Publish**, also in a month that was published already. A speaker whose published talk it gives to somebody else is still told at once. A name you choose by hand in a published month still goes out at once.
* **Months that already have names stay as they are.** Nothing disappears with this update. Only months without names start as a draft.
* **Reminders:** if names still wait 14, 7, 3 or 1 days before their first date, whoever plans that schedule gets a notice in the app, if their WordPress account is linked to their publisher record, and WordPress shows a warning. Archiving a month whose names still wait warns first. Nothing is ever published by itself.
* **Notifications on iPhone, iPad and computers** now say what is new: your own new assignment and its date, or the title of a new notice, instead of only "You have new updates in your inbox". A reminder says "Assignment tomorrow" or "Assignment today". The words are encrypted for your device alone, so Apple and Google cannot read them. An update about somebody else still says only what kind it is. Your device's settings decide what shows while it is locked. Android already names your assignments. If your congregation has its own privacy notice, check what it says about alerts.
* **Pinned notice:** it now stands open at the top of the Overview in the apps, with its whole text and its files, until you unpin it or it ends. A tap closes it for that visit. One for the elders alone still opens with a tap, because others may be looking at the screen. Only one notice can be pinned: pinning another one unpins the first, which stays on the board. If several are pinned now, the newest stays pinned.
* **Importing a Meeting Workbook:** the year now comes from the file name, such as 2027 for `mwb_E_202701.epub`. Without one it is this year, as before.
* Goes with Android app 0.94.0. In older Android apps the names stay hidden too, and planners see "(draft)" behind them, but these apps have no Publish: do that in WordPress, in the iPhone and iPad web app or in Android app 0.94.0. Upgrades the database to schema 1.0.89.

= 0.1.328 =

* **Territory types:** a card can be **Business** or **Letter writing** besides house-to-house. The type is a label on the cards you have now, chosen under Edit in WordPress. Both apps show it on the card and can list one type. S-12 prints it only on these cards, and S-13 keeps all cards in one list.
* **A publisher moves away:** before you mark somebody as departed, WordPress lists what still has to be done: duties to give to somebody else first, and reminders such as talks at other congregations, territory cards, shepherding visits and a login. Reminders never stop it. The same window makes one S-21 PDF of the last two service years.
* **Notice Board:** a notice that is not approved can carry a reason, and its author can correct the text and send it again with **Revise and resend**. Closing a form with changes asks first.
* **More, in the Android app:** a publisher's phone now has the same headings in the same order as administrators' phones and the iPhone/iPad web app: Meetings, Field service, Congregation, For you and This app. Administrators also find My report and Auxiliary pioneer under For you.
* **Reports:** administrators who are pioneers can fill in the hours from their pioneer log in their own report too, as publishers already could.
* **Audit Log:** entries are in plain words, and the search also finds names with accents.
* **Memorial attendance:** emptying all counts says that the record will be removed, before it is saved.
* **Special events:** the warning that a talk is still planned on that weekend stays until you dismiss it.
* **Small things:** choices on the Statistics page keep the keyboard focus, the hall rota can be shared again after a failed try, screen readers hear whose S-89 slip a button is for, and an empty box on the Watchtower conductor card is gone.
* Goes with Android app 0.93.0. Upgrades the database to schema 1.0.88.


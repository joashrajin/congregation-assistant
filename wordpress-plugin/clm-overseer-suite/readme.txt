=== Congregation Assistant ===
Contributors: joashrajin
Tags: congregation, scheduling, privacy, field-service, territory
Requires at least: 6.9
Tested up to: 7.0
Requires PHP: 8.2
Stable tag: 0.1.355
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

== Bundled third-party libraries ==

* **PDF.js 4.10.38** (Apache-2.0, https://github.com/mozilla/pdf.js), which includes **OpenJPEG** (BSD-2-Clause, https://github.com/uclouvain/openjpeg): bundled locally under `assets/pdfjs/` (`pdf.min.mjs`, `pdf.worker.min.mjs`, `LICENSE` for PDF.js and `LICENSE_OPENJPEG` for OpenJPEG) to read task card PDFs in the administrator's own browser, without a request to another site.

== Changelog ==

The ten most recent releases are listed here. The full release history is in `changelog.txt`, included with the plugin.

= 0.1.355 =

* **Moving from the hosted platform** (`wp clm import-migration`, added in 0.1.353, is rewritten): the import only adds. People, groups, weeks, parts and settings that WordPress already has stay as they are. A dry run makes the same checks, lists where the bundle differs and names everything that is left out.
* New people are no longer stored as brothers when the bundle doesn't say. The import stops, and a dry run with `--write-people-file` writes a list in which you mark each person brother or sister. Elders and ministerial servants are marked only where the bundle says so.
* Names in imported weeks are a draft until you publish the month under **Meeting Program**.
* Correction to 0.1.353: phones and web apps are not taken over. Connect them again after moving.
* If the database connection is lost, nothing is imported and the same file can be used again. A bundle that isn't newer than the last one is refused. `--skip-unknown` leaves out parts that WordPress does not know and names them.
* `wp clm export-migration` now includes brother or sister, the right meeting dates and the reader of the Congregation Bible Study.
* Goes with Android app 0.103.0. Older apps keep working. The database does not change.

= 0.1.354 =

* **Field service:** an overseer can remind everybody on the page whose report is missing in one step (**Remind all missing**), after a confirmation, in WordPress, the web app and the Android app. Whoever has a report typed there or just saved is left out, and what is typed for others stays. **Copy no-app list** copies the names of those without a report and without the app, to ask them yourself.
* If sending reminders fails before anybody was told, they can be sent again at once instead of after 24 hours.
* **Choosing a brother for a weekend or support duty:** the list now says when he last had one, for example "Last weekend duty: 12 Jan 2026". It starts with those who are free and had none for the longest time; a brother who has one the week after comes later and says so. The Support roster page in WordPress offers only the brothers approved for each role, and puts a brother who already has a support duty that week last. Auto-fill chooses as before.
* **Away dates:** they are now saved also when you already have parts on those days. Your parts stay yours until a planner replaces you. The app then lists those parts, each with **Can't do this part?** to tell whoever schedules it. Older Android apps, and web pages opened before the update, can't show that list; they still refuse such dates and name the part.
* When two brothers with a part on the same weekend are both away, each can be replaced by himself, also from a phone. An earlier version of a midweek or support month can be restored although somebody who still has the same part is away by now.
* **Connect links also work on iPhone and iPad for publishers:** copy the link and paste it in the web app on the Home Screen. The app shows the website first and connects after you confirm. Each link still works once. An administrator's link still works only on an Android phone; for an iPhone or iPad, make a connection code.
* **Scan a QR code in the web app:** when a connect link is open on a computer, the web app on an iPhone or iPad can read its QR code with the camera. The pictures are read on the device and are not saved or sent.
* Opening a connect link on an iPhone or iPad now shows three short steps.
* Goes with Android app 0.103.0. Older apps keep working. The database does not change.

= 0.1.353 =

* Add `wp clm import-migration` (`CLM\OverseerSuite\Migration_Import`) to dry-run or atomically import encrypted `clm-migration-v1` bundles exported from Congregation Assistant Platform (`/workspace/export`), with strict envelope/key/schema/role-plan validation, symlink and web-root path checks, owner-only key-file enforcement, and audit logging without secrets (`migration.bundle_imported`).
* Existing `CLM_TOKEN_KEY` carryover remains manual outside the bundle so connected mobile devices can keep authenticating without re-pairing. Newly inserted participants default to gender `M` because `clm-migration-v1` does not export gender and should be reviewed in WordPress; existing participants keep their stored gender on update.

= 0.1.351 =

* Add the Hall Bridge REST API (`clm-hall-bridge/v1`), encrypted `clm-migration-v1` CLI export, and a **Hall Bridge** tab in **Privacy & Access** for pairing, linking congregations by stable ID, and disconnecting partners.
* Hardened Hall Bridge pairing, storage, and signing: reject conflicting active peer IDs (`409`), fail closed (`503`) on unreadable peer or pairing stores, persist peers before consuming pairing codes, return `501` when no push handler is registered, emit cleared cleaning week tombstones, validate outbound HTTPS partner URLs, use atomic nonce replay protection, and verify HMAC signatures against the full subfolder request path.
* Hardened `wp clm export-migration` with capability checks, private non-web-root non-symlink path validation, exclusive `0600` file creation, and audit logging with rollback cleanup, and updated exported bundles to include `meetingParts`, real `sourceSite` and `roleKind` values, `meetingWeeks`, device metadata, and `deferredModules` counts.

= 0.1.350 =

* **Less waiting in WordPress and the apps:** Field Service Meetings, Group Visits, the Service Schedule, Cart Witnessing, Public Talks and the group list as a PDF open without waiting for a large save by somebody else or for the hourly job. Shepherding does too, for the Coordinator and in WordPress. Who may see what is still checked every time.
* **Meeting Program:** filling a month automatically is faster, and others wait less for it.
* **WordPress pages** open faster after you sign in again, because the browser keeps the plugin's script and stylesheet until the next update.
* **Web app:** on a first visit its two main scripts load side by side.
* **Field service and Directory in the web app:** typing in the search box stays quick in a large congregation. What you typed on a report stays there when a search hides it, also when you tap **Refresh list** while a save is still on its way.
* When the website's database stops answering in the middle of a clean-up or of erasing somebody's data, that is now reported as failed instead of passed over.
* Tidying inside the plugin, with no change in how it works. The database does not change.

= 0.1.349 =

* **Connected phones:** a phone or web app no longer loses its connection when the website's database has a short problem just while it checks the login. The app keeps the login and tries again. Before, WordPress could answer as if the login had ended, and the app then asked for a new code. Works with the apps people have now.
* The same when a phone asks twice because the first answer takes too long: it keeps its connection.
* A phone that was disconnected, and a person who left or lost their access, are refused as before.
* The database does not change.

= 0.1.348 =

* **Field Service Meetings:** when you change the day of a meeting whose groups take turns, from a page you opened before the last meeting, the group that went is no longer put first again. This happened on servers with some versions of PHP, such as 8.3.6.

= 0.1.347 =

* **Pinned notice:** the picture or PDF of the pinned notice is there as soon as the app opens, also without a connection (the administrator web app needs one to open). The apps keep only the files of the pinned notice, encrypted on the device, and delete them when the notice is no longer pinned or when saved copies are turned off.
* Goes with Android app 0.101.2. The database does not change.

= 0.1.346 =

* **Maintenance:** a new page under **Meetings** in WordPress for the yearly maintenance plan of the Kingdom Hall. The Coordinator or Secretary chooses a Kingdom Hall Contact and an optional Assistant. In the Android app and the web app they give out cards, take a card back, answer requests for helpers, skip a month, and mark cards as done and recorded, without a WordPress login. Cards are added, imported and changed in WordPress, and so is the team of a card that was given out.
* **Task cards:** the plan starts empty. Add your own cards, or import PDF cards you have: the PDF is read in your own browser and shown for you to check before anything is saved. When a PDF can't be kept, its text is saved and the page says why.
* **Due and overdue:** a planned month that was not done stays on the **Due** list, marked overdue with its month, until the card is done or the month is skipped, also when somebody has the card. The Contact and the Assistant get one Inbox reminder a month. A card is not overdue for months before it was added.
* **Work through a card together:** the person responsible and the helpers tick the same checklist in the app, under **More**. Only the person responsible and those who look after Maintenance can report it done and write what still needs repair. After that, only those who look after Maintenance can change the ticks.
* **Asking for helpers:** elders and ministerial servants can ask for somebody by name; other publishers describe whom they need. Whoever asked gets an Inbox message with the answer. When a card is taken back, its team is told too, and so is somebody who is taken off the team.
* **Print:** a task card as it was filled in, and the yearly plan, where a month that was skipped has its own mark.
* **Shared Kingdom Halls:** a card can be given to another congregation from **Other congregations at the Kingdom Hall** in Settings. It then sends no reminders here.
* Goes with Android app 0.101.0. Older apps keep working. Upgrades the database to schema 1.0.95.

= 0.1.345 =

* Notifications on phones no longer wait for emails. Every hour they go out first, and sending reminders for public talks stops after 20 seconds when the mail server is slow. What is left is sent an hour later.
* The schedule and "My assignments" open faster on phones, because the server works out only the weeks the phone asks for.
* **Families** and **Emergency** in the web app: after you choose another primary contact, the keyboard and a screen reader stay at that choice.
* Shepherding in the web app and the **Territory Dashboard** in WordPress are easier to follow with a screen reader. "Mark done", "Edit" and "Delete" also say whose call it is.
* **Emergency** in the web app: the contacts of a family have a button to call, as in the Android app, and "Try again" when they could not be loaded.
* **Attendance** and **Hall cleaning** in WordPress warn you before you leave with something not saved. While they save, the page waits, so nothing typed in between gets lost. "Download S-88" asks first when there are counts that are not saved.
* The iPhone and iPad web app stays connected and shows its saved copy when a firewall, or the hosting in front of the site, answers instead of WordPress.
* When something is missing or wrong in a form of the web app, the field to correct is marked, and a screen reader says what is wrong. It also says which question a group of choices belongs to.
* **Connect phones** in the web app for administrators now lists the connected phones and web apps your account looks after, and you can disconnect one there, as in the Android app.
* A screen reader says how many results a search or a filter shows, once, when you stop typing.
* The iPhone and iPad web app follows the text size that is set in the browser.
* When a page of the web app for administrators cannot be loaded, it says why and offers "Try again", which loads only that page.
* In the web app, the windows of **Hall cleaning** and **Territories** stay open with what you typed until WordPress has saved it. If that fails, the window says why.
* In the web app, approving a territory request for the service group works again. Dates in the territory windows are chosen from a calendar, and the circuit overseer's name is only asked for when it is needed.
* **Reports & Analysis** in WordPress: **Statistics** is a tab of its own for the Coordinator, the Secretary and the Service Overseer. Each page of the congregation records has its own address, so Back, Forward and a bookmark open the right page.
* The points on a territory map in WordPress can be used with a screen reader.
* Whoever uses the keyboard in WordPress, or in the window to swap an assignment, always sees the field they are in: the bar at the top no longer covers it.
* On the public forms a screen reader reads the name of a field, the hint and the error separately, and each message once. The star for "required" stands beside the name. A file that is too large is shown at the field of the file.
* When the connection drops, the site is busy, or a page was open for too long, WordPress and the invitation forms say in plain words what happened and what to do next.
* The warnings before a schedule is published and the boxes of the emergency form have borders that are easier to see, and the buttons of the public forms keep their border in high contrast mode.

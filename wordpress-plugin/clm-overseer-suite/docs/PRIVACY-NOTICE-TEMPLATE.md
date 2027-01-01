# Personal-information notice template

This is a copy-ready starting point for a dedicated WordPress deployment of
Congregation Assistant. It can support a jurisdiction-specific review, but it
is not legal advice and is not a substitute for the responsible party's own
assessment. Replace every provider placeholder with verified information.
Retain the optional WordPress.com wording only when that is the live host.

Replace every `[bracketed item]`, remove modules that are not used, and verify
the final notice against the live configuration. Do not claim that a Data
Processing Agreement (DPA) is in place until it has been executed. WordPress's
Privacy Policy Guide can copy the plugin's matching suggested text, but it does
not publish or update the site's Privacy Policy automatically.

## Personal-information notice

### 1. Responsible party and contact

`[Congregation or responsible legal entity]` determines why and how information
in Congregation Assistant is used. The responsible party or information officer
can be contacted at:

- Name or role: `[name or role]`
- Email: `[email]`
- Telephone: `[telephone]`
- Postal or physical address: `[address]`
- Privacy complaint route: `[internal and regulator details]`

### 2. What the tool is used for

We use Congregation Assistant only for approved congregation operations. The
purposes and applicable lawful justification must be recorded before the
corresponding module is used.

| Module | Typical purpose | Lawful justification to approve |
| --- | --- | --- |
| Groups and participants | Maintain service groups, participation status, eligibility, availability, and congregation assignments | `[basis and authority]` |
| Meeting and support schedules | Prepare, review, distribute, and retain assignment history | `[basis and authority]` |
| Service schedule | Coordinate weekly cart groups and eligible group leads, distribute the schedule, and retain assignment history | `[basis and authority]` |
| Field service | Record and review congregation reporting information | `[basis and authority]` |
| Meetings for field service | Arrange each group's meetings for field service (type, day or day of the month, time, place, conductor, optional Zoom link and location notes) and show each publisher their own group's coming meetings and any they conduct in another group | `[basis and authority]` |
| Public witnessing | Arrange public witnessing shifts (place, day, time, number of places), let approved publishers book and cancel places on their own phone, and remind them | `[basis and authority]` |
| Shepherding calls | Plan and record shepherding visits: which publisher is visited, when, by which elders and ministerial servants, the status, and confidential notes, and show each visiting brother his own coming visits | `[basis and authority]` |
| Public talks | Arrange local and visiting speakers, weekend chairmen, Watchtower conductors and readers, hospitality, optional media, confirmations, and reminders | `[basis and authority]` |
| Emergency preparedness | Maintain family and emergency-contact information for preparation and response | Explicit form consent and `[any additional basis]` |
| Territories | Administer territory boundaries, assignments, exceptions, and service history | `[basis and authority]` |
| Access and security | Authorize overseers, investigate misuse, maintain audit evidence, and recover the service | `[basis and authority]` |
| Optional connected-device access | Let specifically paired Android participants view the minimized schedule and their assignments, let paired web-app participants view the minimized schedule and their own assignment overview, let paired participants send their own monthly field-service report (and the report of anyone they have been allowed to report for), let the overseer and assistant overseer named on a group review that group's monthly field-service reports and enter a missing one on their own participant phone or web app, and let paired Android administrators make capability-scoped last-minute swaps | `[basis and authority]` |

The emergency invitation records the displayed notice version, notice hash,
name, acceptance, and time of submission. Other operational records may have
been entered by an overseer or imported from a legacy tool and do not, merely
by existing, prove agreement to the current emergency notice.

### 3. Information we process

Depending on the enabled modules, we may process:

- names, telephone numbers, email addresses, congregation or group membership,
  participation status, and relevant dates;
- gender, religious appointment or responsibility, assignment approvals,
  ratings, availability, away periods, notes, and prior assignments;
- for the congregation's publisher records: date of birth, baptism date,
  anointed or other-sheep hope, pioneer service, and whether a publisher is
  deaf (depends on sign language), blind, or incarcerated or confined;
- meeting weeks, parts, schedules, support roles, special events, and assignment
  history;
- for the monthly branch report (S-1): the totals that were sent, when and by
  which account they were marked as sent, and for each counted report the
  publisher, month, category, Bible studies and hours. Clearing a field-service
  report that was already counted does not remove these figures; they stay until
  the publisher record is deleted, or until that S-1 is opened again, which is
  possible only for the last one sent;
- which publisher entered a meeting's attendance count (in person or online),
  only so that a hall attendant or sound operator can correct their own count;
  the counts themselves name nobody;
- a publisher's notice from the app that they cannot do a part, with an
  optional reason, which is stored encrypted, and a notice about it, without
  the reason, to the overseers who schedule that kind of part;
- service-schedule dates, groups, eligible assigned elders or ministerial
  servants, and change versions;
- field-service participation, Bible studies, hours and credit hours where
  applicable,
  auxiliary-pioneer status, and remarks;
- for a regular pioneer who keeps the hours log in the app: for each day the
  hours, the credit hours with the kind of approved assignment they were
  for, and an optional short note, which is stored encrypted;
- for a special pioneer or field missionary who keeps the same log: the same
  details, kept, shown and deleted in the same way;
- for an auxiliary pioneer who keeps the hours log in the app: for each day
  in a month they are approved the hours and an optional short note, which
  is stored encrypted; the goal they choose for the month (30 or 15 hours);
  and, for continuous auxiliary service, the month it began;
- for applications to auxiliary pioneer sent from the app: who applied, the
  month, whether continuous service was asked for, the answer, when it was
  sent and answered, and who answered it (no free text);
- for meetings for field service: each group's type of meeting, weekday or
  date (weekly or monthly), start time, place, the brother conducting (an
  elder or ministerial servant), and an optional Zoom link and location notes,
  which are stored encrypted;
- for public witnessing: whether a publisher is approved for it, and the
  shifts they are booked on (place, date and times); the other publishers
  approved for public witnessing see their name on each coming shift, and
  those who arrange the shifts see it afterwards too;
- for shepherding calls: which publisher is visited, the visit date and
  status, the visiting elders and ministerial servants, and optional free-text
  notes, which are stored encrypted and may describe the publisher's spiritual
  or personal circumstances;
- local-speaker links, weekend chairman and Watchtower-reader assignments, visiting-speaker identity, congregation and contact details, talk and song
  details, hospitality, confirmations, notes, reminder state, and optional
  encrypted media;
- family members, relationships, current and emergency addresses, optional
  precise coordinates, emergency contacts, free-text notes, minor-child details,
  consent evidence, and deletion requests;
- territory geometry, roads, notes, status, assignment holders (including a
  publisher given a card of their own, with their requests for one, the notice
  of such a request to those who give out cards, the
  reminders sent about it, and a notice to the territory servants (or, when
  there are none, the Coordinator and the Service Overseer) if the publisher
  holding a card leaves or becomes inactive), exceptions, and history;
- WordPress account identifiers, display names, roles, group scopes,
  Congregation Assistant permissions, special servant duties (Public Talk
  Coordinator, and Territory servant, which is a tick on the publisher
  record), login/session state, and privacy-request actions;
- for an optionally paired Android or participant web app, the participant or
  WordPress-account binding, fixed client type/app permissions, device
  label/platform/app version (refreshed while the app is used), P-256 public key and fingerprint,
  credential/nonce hashes, expiries, revocation, and last-seen time; the web
  app stores no assignment cache on the server. While notifications are on for
  a web app, or **Instant alerts** for the Android app (on by default; both are
  described below), the server also stores that device's encrypted push
  subscription and its notification choices; and
- audit information such as actor, action, object, group, outcome, time, and a
  rotating keyed IP pseudonym. Audit records do not contain decrypted record
  contents or raw credentials.

Some of this information may reveal or imply religious affiliation,
organizational responsibilities, family relationships, location, or other
sensitive circumstances. We limit collection to what the approved purpose
requires.

### 4. Where information comes from

Information may be supplied by authorized overseers, invited emergency
families, invited visiting speakers, WordPress account holders, and reviewed
legacy imports. A person who supplies information about a minor child or a
third-party emergency contact must be authorized to do so and should tell that
person how their details will be used.

### 5. Who can access information

Operational access is limited to individual WordPress accounts explicitly
authorized for Congregation Assistant. Access is restricted by service group or
separately granted responsibility. Sensitive reveals, exports, deletions,
security settings, and access changes require a current authenticated WordPress
browser session, valid request nonce, exact permission, and applicable group
scope, and are audited. If site-level MFA is configured, WordPress or its
identity provider applies it while establishing the session rather than
through a second plugin password prompt.

Each active operational account receives exactly one fixed Congregation
Assistant role. Coordinator has all Congregation Assistant administration
across every active group but does not receive WordPress core Administrator
powers. Service Overseer has group-roster, field-service, territory, and
Service Schedule access across every active group, without Meeting Schedule or
Support Roster access. Secretary has group and participant maintenance,
field-service, emergency management and export, and Meeting and Service
Schedule access across every active group, without Support Roster, Public
Talks, territory, security, or access-management access. Group Overseer has
group-roster and field-service report input only for explicitly selected
groups, and arranges those groups' meetings for field service; to choose a
conductor, a Group Overseer (like every account that arranges these meetings)
sees the names, groups and appointments of all the congregation's elders and
ministerial servants. Only the Coordinator manages shepherding calls and reads
their notes in WordPress; on their own phone or web app every active elder can
also read the calls and their notes and add or change calls, but never a call
that visits him or anyone in his Emergency family, and only the Coordinator
deletes a call. A Group Overseer may view direct open territory assignments for that
WordPress account and open group allocations in those explicitly selected
groups, with card requests and completion for eligible cards. When requesting
a card, a Group Overseer also sees who holds each checked-out card in those
groups (name and assignment date only); the view excludes private notes,
assignment history, and territory-management actions. Map geometry is
read-only on devices. These roles cannot
be combined or supplemented
with arbitrary plugin permissions. Creating or reactivating a group extends
access automatically only for Coordinator, Service Overseer, and Secretary
accounts that already have every other active group, so their
congregation-wide access carries on; any other account must be given the
group deliberately.

Authorized hosting-provider personnel, the limited site or hosting
administrators who can manage code and server secrets, and other trusted PHP
code running on the same site remain inside the technical service boundary.

An optional paired Android device receives only minimized midweek, support,
service, and weekend public-talk schedules and assignment display names. An
Android participant device can also retrieve that person's own assignments; a
paired Android WordPress-account device can retrieve minimized eligible
candidates and make a capability-scoped last-minute midweek, service, or
weekend assignment change. Each WordPress-account device additionally
receives only what the account's fixed role allows: territory cards with
request and completion actions (and, for a Coordinator or Service Overseer,
approving or declining card requests), field-service reports, the participant
directory, and emergency family summaries. A Coordinator or Service Overseer
can receive minimized metadata for every active non-exception territory, while
a Group Overseer receives only current service-group allocations inside that
account's verified active groups. A saved S-12 JPEG and highlighted road names
are downloaded only when one card is opened and remain in app memory, unless
the person chooses "Save maps offline", which keeps the listed cards on the
phone. Unless the person turns off "Keep a copy for offline use" in Settings,
the Android app also keeps a copy of the last schedule and assignments it
loaded, and of the notices of the notice board except those for the elders and
the files, so they open without a connection. Saved maps and that copy are
encrypted on the phone, excluded from backups, and erased when the phone
disconnects; the copy is also erased after 30 days, and either can be erased
at any time under Settings > Storage on this phone. Except for the territory
servant tools below, Android receives no boundary coordinates, editor
geometry, private notes, exception reason, assignment history, do-not-call
data, emergency records, or exports; role, group scope, and current
allocation are rechecked on each request.
Viewing this minimized published schedule does not grant a WordPress
administration module or an edit capability excluded from the account's fixed
role.

The optional installable participant web app receives the same minimized,
read-only schedule as an Android participant device and the linked
participant's assignment overview, and can send that participant's monthly
field-service report, and the report of anyone a Secretary or Coordinator has
allowed the participant to report for (for example a parent for a child), for
last month and this month only. For those people it receives their names and
their reports for those two months, with comments only for reports sent from
an app; comments the secretary recorded are never sent to that device for
them. For a group overseer's group reports these limits apply only as
described below. Except for the territory servant tools and a group
overseer's group reports below, a participant's web app has no administrator
mode, candidate list, or assignment-edit operation; its schedule is
read-only. An administrator can instead pair the web app to
a WordPress account (the administrator web app); it then receives the same
role-limited information and actions as that account's Android device,
described above, including the list of the phones and web apps the account may
manage (names, device names and when each was last used), which the web app
never saves on the device. Unless the person turns off "Keep a saved copy" in the web app's
Settings, the web app keeps an encrypted copy of the last Overview it loaded
(the person's own assignments, the next public talk, their group's meetings
for field service and group visits), the last schedule it loaded too, and any
territory maps the person chooses to save, in IndexedDB for up to
30 days, so they open without a connection. Turning that setting off,
disconnecting, or a revoked connection erases the copy and the maps. The saved
copy also has the notices of the notice board, except those for the elders, and
of their files only those of the pinned notice, until it is no longer pinned. Report
details, notices for the elders, the other files of notices, shepherding visits, the directory, attendance, and
emergency information remain in browser memory and are not stored in
IndexedDB, local storage, Cache Storage, or the service worker; the service
worker saves only the data-empty app page, its scripts, stylesheet, and icons.
Encrypted session credentials
and non-extractable browser keys remain in IndexedDB until the app clears them
after disconnect or detected invalidity, or until local browser data is
removed. Server-side expiry or revocation rejects them even if an offline
browser has not yet cleared that local record. Browser key storage does not
provide the same hardware-backed assurance as Android Keystore: same-origin
script compromise, browser extensions, profile extraction, screenshots,
device compromise, and operating-system backup behavior remain relevant.

A publisher ticked "Territory servant" on the publisher record (by the
Coordinator or the Service Overseer) gets the territory servant tools on
their phone or in the web app, with or without a WordPress account; the
Coordinator's and Service Overseer's phones and administrator web apps get
the same tools. These tools
receive every territory card's current holder (a group, the circuit
overseer, or a named overseer, with the date given out) and the card
requests, can give cards out, mark them returned, and approve or decline
requests, and can download the S-13 Territory Assignment Record PDF, which is
the assignment history for a service year with every holder's name. Each of
these actions is audited with the device, and whether the publisher is still
ticked (and active, and in an active group) is checked again on every
request, so unticking someone stops the tools on their next request.

The overseer and assistant overseer named on a group also receive that
group's field-service reports on their own participant phone or web app,
with or without a WordPress account: each publisher's name and figures, and
the comments, including comments the secretary recorded, for any month they
open, and that month's report PDF for the group. Comments the secretary
recorded on their own report, or on the report of someone they may report
for, are not sent to them. They can enter a report, without comments, for a
publisher in the group who has none for last month or this month, which is
recorded as sent by them. They cannot change or clear a saved report. Each read, entry,
and PDF is audited with the device, and whether they still lead the group
(the group and the publisher active, the publisher still in the group and an
elder or ministerial servant) is checked again on every request, so a change
of overseer stops the access on the next request. These reports are not kept
on the phone or in the web app's saved copy.

A regular pioneer's day-by-day hours log is shown only on that pioneer's own
paired phone or web app; no overseer, administrator or WordPress screen shows
it. The same is true of an auxiliary pioneer's hours log and the goal they
chose. If a month stops being an approved auxiliary pioneer month, the hours
already logged for it stay readable in that person's own app, and they can
delete them there. An application to auxiliary pioneer sent from the app is seen and
answered only by the Coordinator, the Secretary and the Service Overseer, in
WordPress or on their own paired devices, and they are sent an alert naming
the applicant and the month. Once a month is approved, everyone who can
already see that person's field-service report row for that month, including
the overseer and assistant overseer of their group, sees there that the
person is an approved auxiliary pioneer for that month, and nothing else
about the application.

Each publisher's paired phone or web app receives their own group's coming
meetings for field service, including the Zoom link and location notes. A
brother who conducts a coming meeting of another group receives that meeting
too, with the same details. An
account that arranges these meetings receives, on its paired phone or
administrator web app, its groups' meetings with those details and the names
of the elders and ministerial servants who may conduct. Each visiting elder or
ministerial servant's phone or web app receives his own coming shepherding
visits: the date (or that it is still to be decided), the visited
publishers' names and the other visiting brothers' names, never the notes. The publisher who is visited receives
nothing about the call. The Coordinator's paired Android phone or
administrator web app, and the phone or web app of every active elder, receive
the shepherding calls with their notes, and each publisher's Emergency family
name to choose whom to visit; an elder never receives a call that visits him
or anyone in his Emergency family.
Those devices can also show the date of each publisher's last completed visit
and whether one is planned, without the notes, and what an elder receives
leaves out himself and anyone in his Emergency family. They also show until when
a publisher is skipped there, which the Coordinator and the elders decide.

Visiting-speaker contact, congregation, notes, confirmations, invitations, and
media details are not sent to either app. Apart from that S-13 record and the
shepherding notes shown to the Coordinator's and the elders' devices, connected-device
interfaces do not provide emergency records, private notes, exports, access,
or security-setting records. Depending on the account's fixed role they may provide
field-service reports for authorized groups, a group overseer's participant
device receives the reports of the groups he leads as described above, and
every participant device can send its own monthly report as described above. Information displayed or retained on a
device is subject to that device's lock, operating-system, browser, backup,
notification, and local-retention safeguards and access must be revoked when
the device is lost or no longer authorized.

### 6. WordPress hosting and other providers

Congregation Assistant is hosted on our dedicated HTTPS WordPress site by
`[hosting provider and service]`. The provider may process hosted site content,
backups, and necessary technical or security information. `[Describe applicable
terms or DPA, provider purposes, locations, subprocessors, retention, transfer
safeguards, and the responsible contracting entity.]`

If the verified host is WordPress.com, the following can replace that
placeholder after review: WordPress.com is a managed hosting service operated
by Automattic and processes hosted site content and backups on our behalf under
its applicable terms and, once completed, its DPA. Automattic may separately
process account, support, service-usage, and security or technical information
for its own documented purposes under its Privacy Policy. Those separate
purposes should not be described as processing on our behalf under the DPA.

Provider details should be checked against the live documents before this
notice is published:

- [WordPress.com security controls](https://wordpress.com/support/security/)
- [Automattic privacy notice for visitors to users' sites](https://automattic.com/privacy-notice/)
- [Automattic privacy policy](https://automattic.com/privacy/)
- [Automattic subprocessor list](https://automattic.com/subprocessor-list/)
- [WordPress.com DPA process](https://wordpress.com/support/data-processing-agreements/)

Congregation Assistant's invitation forms load no analytics, mapping,
geocoding, remote-font, remote-script, or third-party challenge service. This
does not prevent the selected host from processing necessary hosting and
security logs.

The authenticated territory-card editor loads only the OpenStreetMap-compatible
tiles visible in the viewport selected by an authorized overseer. When the
overseer chooses **Find roads inside boundary**, the browser sends one smallest
latitude/longitude bounding rectangle for each drawn boundary section to the
authenticated WordPress endpoint, which relays those rectangles to the configured Overpass
road-data service. If the expanded lookup fails transiently, WordPress may relay
the same rectangles once more in a named-road-only fallback. Exact boundary
vertices remain in the browser; returned roads are clipped locally, and
WordPress does not forward the browser's cookie, nonce, or referrer to the road
provider. The tile service receives the browser's ordinary network metadata and
viewport; the road service receives the hosting server's ordinary network
metadata and bounding rectangles.
The editor does not preload maps, create an offline tile archive, or send
participant records. Congregation Assistant encrypts the resulting card
snapshot and editor geometry in WordPress; assigned-card views and PDF exports
use that saved snapshot rather than recontacting the map services. An overseer
authorized for every active group may load one bounded congregation master KML/KMZ
reference from the Territory Admin screen for reuse across card editors in the current
browser session. The server parses it without remote links and returns the geometry
without retaining the source file or reference layer after parsing. Name the actual tile and road-data
providers, purposes, locations, retention, and policy links here before
enabling the editor.

- [OpenStreetMap copyright and licence](https://www.openstreetmap.org/copyright)
- [OpenStreetMap tile usage policy](https://operations.osmfoundation.org/policies/tiles/)
- [Overpass API service information](https://wiki.openstreetmap.org/wiki/Overpass_API)

Public-talk reminders are disabled by default. If they are enabled, WordPress
passes the recipient address and minimal reminder content to the mail transport
configured through WP Mail SMTP. Add the actual provider here before enabling
mail: `[provider, purpose, data, location, retention, and privacy-policy link]`.
Also name every separately enabled backup, WAF/CDN, monitoring, malware-scanning,
mapping, object-storage, or support provider.

The installed Home Screen web app (iOS/iPadOS 16.4+ or supported desktop
browsers) offers notifications with a card until they are on. When the person
turns them on, or straight after a new connection when the installed web app
already has the device's permission to show notifications, WordPress stores
that device's encrypted Web Push subscription and sends
notifications (for example, that there is a new notice or an upcoming
assignment, or, if the congregation switches it on, that a monthly field
service report is still due) through the browser's push
delivery network (such as Apple Push Notification service, Google FCM, Mozilla
autopush, or Windows WNS). A notification can name the person's own assignment
or public witnessing shift (new, changed or cancelled) with its date, time and place, how
many names wait in a schedule the person plans, or the title of a notice. It is encrypted so that only that device can
read it, never the push delivery network. An update about somebody else says only
what kind of update it is. The device's settings decide whether a notification shows
while the device is locked. Turning off notifications, disconnecting the device,
or revoking access deletes the subscription immediately; a subscription the
push service reports as expired, or keeps refusing, is deleted as well.

The Android app (since version 0.77.0) offers the same as **Instant alerts**,
on by default, on phones that have Google Play services and allow the app's
notifications: the app sends WordPress a push address that Google gives the
phone, WordPress stores it encrypted, and sends wake-up notifications without
names or content through Google's push service. Google learns the address of this
website, that something new arrived for that phone, and when, never what it is
or any name. The person can turn it off in the app's Settings; that,
disconnecting the phone, or revoking its access deletes the address.

Congregation Assistant does not contact a messaging provider. If an authorized
overseer copies a minimized support or service-schedule summary into an
approved chat,
the displayed dates, group labels, role labels, and assigned names leave
WordPress and become subject to the device clipboard, chat membership,
messaging provider, participant devices/backups, and their retention terms.
Service-schedule lines whose current group or participant eligibility changed
are visibly prefixed `REVIEW REQUIRED`; the overseer must resolve or explain
that warning before sharing the schedule.
`[Name the approved chat/provider, purpose, recipients, and retention controls.]`

### 7. International processing

`[Hosting provider]` and its approved service providers may process or store
information in `[verified locations]`. State the reviewed safeguard here:
`[DPA/SCC or other applicable safeguard and date]`. Do not promise
single-country-only storage or a single data-centre location unless the
provider contract and current technical controls guarantee it.

### 8. Security safeguards

`[Hosting provider]` documents safeguards including `[verified HTTPS/TLS,
platform update, scanning, firewall, monitoring, backup, and recovery
controls]`. Congregation Assistant adds individual
accounts, least-privilege and group-scoped permissions, authenticated-session
and request-nonce checks, audit logging, private file handling, no-store
responses, and application-layer
AES-256-GCM encryption for selected high-risk fields.

Structured information needed for authorization, sorting, scheduling,
reporting, and uniqueness remains queryable in the WordPress database. Ordinary
overseer-console traffic is protected in transit by HTTPS but is not
end-to-end encrypted from the WordPress server. These safeguards reduce risk;
no Internet service or electronic storage method can guarantee absolute
security.

### 9. Cookies and technical logs

Overseers use WordPress login or SSO cookies. An invitation creates a strictly
necessary, short-lived Secure, HttpOnly, SameSite=Strict session cookie after
the invitation secret is exchanged. Congregation Assistant does not use that
cookie for advertising or analytics.

The hosting provider may separately process IP address, browser or device
information, login/activity events, and server/security logs under its terms
and privacy notices. `[Describe any additional cookies, analytics, or logs
enabled elsewhere on the WordPress site.]`

### 10. Retention and deletion

Approve and publish concrete periods rather than using an unexamined
"indefinitely" default.

| Information | Approved live retention | Backup/export/legacy treatment |
| --- | --- | --- |
| Public form sessions and failed/pending uploads | Automatically short-lived | `[provider log period]` |
| Source-free workbook import provenance | `[configured 1-to-365-day period; source file is deleted after parsing]` | `[backup period]` |
| Expired invitation metadata | `[configured days and reason]` | `[backup period]` |
| Security audit events | `[configured days and reason]` | `[backup period]` |
| Connected-device grants, credentials, replay state, and device records | `[configured expiry/revocation and cleanup periods]` | `[backup and browser-profile period]` |
| Participant and group records | `[period/review trigger]` | `[backup and legacy period]` |
| Field-service records | `[period/review trigger]` | `[backup/export period]` |
| A regular pioneer's own hours log | Deleted automatically once older than the previous service year, and with the publisher's record | `[backup period]` |
| An auxiliary pioneer's own hours log and monthly goals | Deleted automatically once older than the previous service year, and with the publisher's record | `[backup period]` |
| Auxiliary pioneer applications | Deleted automatically two years after they were answered or withdrawn, and with the publisher's record | `[backup period]` |
| Meetings for field service and their changed or cancelled dates | `[period/review trigger]` | `[backup period]` |
| Public witnessing bookings | Deleted automatically 12 months after the shift, and with the publisher's record; the security audit events about them (shift, date and the publisher's internal identifier, not the name) stay for the audit period above | `[backup period]` |
| Shepherding calls and their notes | `[period/review trigger; the calls list goes back a year, but the date of each publisher's last completed visit stays visible to the Coordinator and the elders for as long as the call is kept; deleting a completed call removes that visit from Last visits; a call more than a year old can no longer be opened to delete it]` | `[backup period]` |
| Publishers skipped in Last visits until a date | Deleted automatically once that date is over, when the skip is undone, and with the publisher's record | `[backup period]` |
| Schedules and assignment history | `[period/review trigger]` | `[backup/export period]` |
| Service-schedule history | `[period/review trigger]` | `[backup/export and messaging-copy period]` |
| Public-talk records, confirmations, mail metadata, and media | `[period/review trigger]` | `[mail-provider and backup period]` |
| Emergency records and deletion requests | `[period/review trigger]` | `[backup and frozen-source period]` |
| Territory records and history | `[period/review trigger]` | `[backup/export period]` |

The participant-retention setting is a manual review target, not an automatic
eraser. Deactivation and ordinary uninstall preserve records. Deleting a live
record may not immediately remove protected backup copies, provider logs,
downloaded exports, or frozen legacy databases; those copies follow their own
documented erasure schedules.

### 11. Your choices and rights

Providing information through an emergency or visiting-speaker invitation is
voluntary. Declining an optional field has no effect beyond that information
not being available. If required information is withheld, we may be unable to
record or complete the requested emergency-preparedness or speaker-confirmation
workflow. Subject to applicable law, you may ask us to explain the processing
and request access, correction, restriction, objection, portability where
applicable, or deletion. Contact the responsible party listed in section 1. We
verify identity and authority before acting, especially where a record includes
family members, minor children, third-party contacts, organizational duties,
or historical records.

You may also complain to `[name of the privacy or data-protection regulator
that applies in your jurisdiction]` through its current official
`[complaints channel]`.
Using `[internal complaint route]` first may help us resolve the concern, but
the notice must not misstate or waive any independent right to approach the
Regulator.

WordPress's email-based exporter and eraser cover an overseer account, its group
scopes, and its Congregation Assistant permissions only. They do not
automatically identify or erase participant, family, field-service,
pioneer-hours, auxiliary pioneer application, schedule, public-talk,
emergency, or territory records. Those requests require a separate
verified review. An emergency deletion form submits a request for review; it is
not immediate self-service deletion.

### 12. Scheduling assistance and automated decisions

Congregation Assistant may rank or suggest meeting and support assignments
using approved eligibility, ratings, availability, and recent-assignment data.
An authorized overseer reviews and controls the final schedule. The tool is not
used to make legal or similarly significant decisions solely by automated
means.

### 13. Incidents and changes to this notice

Suspected privacy or security incidents should be reported to `[incident
contact]`. We will investigate, contain, document, and notify affected people,
the hosting provider, organizational contacts, or regulators when required.

This notice is version `[version]`, effective `[date]`. Material changes will be
reviewed, approved, and communicated through `[method]`. Historical emergency
submissions retain the consent notice version and hash shown when they were
submitted.

## Operator publication checklist

1. Confirm the accountable legal entity and information officer rather than
   assuming the congregation name is the controller/responsible party.
2. Record the purpose and lawful justification for every enabled module; do not
   treat emergency-form consent as consent for unrelated operational records.
3. Request, sign, and retain the hosting provider's DPA if the review requires
   it, and distinguish processing performed on the responsible party's behalf
   from any separately documented provider purposes.
4. Confirm the actual hosting plan, backup access, provider retention,
   contracting entity, transfer safeguards, and subprocessor list. For a
   verified WordPress.com deployment, review the linked Automattic documents.
5. Name the mail provider before enabling reminders and keep mail-content
   logging off where possible.
6. Approve live, backup, provider, export, and frozen-legacy retention periods.
7. Publish the completed notice under WordPress **Settings → Privacy** and test
   its link from both public invitation forms in a private browser window.
   Invitations intentionally fail closed until a canonical HTTPS policy is
   published.
8. Retire or redirect the legacy Cloudflare privacy pages only after cutover,
   then remove old databases, media, exports, and backups under the approved
   schedule.

## Kingdom Hall maintenance task cards

If your congregation enables Maintenance Task Cards, we record Kingdom Hall Contact and Assistant appointments, task card assignments (main assignee, team helpers, due dates, checklist ticks), completion notes, and helper requests. Notes and uploaded original PDFs are encrypted at rest; only your own task team and authorized maintenance managers can view an assignment and its filled-in PDF. Completed, recorded or cancelled assignments are purged after 18 months, and deleting a publisher record removes or anonymizes their maintenance references.

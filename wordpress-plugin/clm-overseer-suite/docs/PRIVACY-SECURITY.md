# Privacy and security operations

Congregation Assistant is designed for a dedicated HTTPS WordPress site on any
host that meets its runtime and security requirements. It reduces exposure and
enforces least privilege, but it does not turn a WordPress host into a
zero-trust system. Hosting/site administrators, a database administrator
together with the separately stored data key, and any PHP code running in the
same WordPress process remain inside the technical trust boundary.

The selected host's patching, backups, HTTPS, and other verified safeguards
form part of that boundary; they do not replace the organization's access,
retention, processor, and incident responsibilities. Hosting safeguards no
longer cover data deliberately emailed through a configured provider or copied
into a messaging service.

This document is operational guidance, not a legal conclusion. Before using
the system with real people, the responsible organization should document its
purposes, lawful basis, required fields, retention, subject-request process,
incident contact, processors, and any local requirements concerning religious,
medical, location, family, or minor-related information.

## Hosting and policy responsibility

The congregation or other approved legal entity remains responsible for
deciding why Congregation Assistant records are processed, who may access them,
how long they are retained, and how subject requests are handled. Identify the
actual hosting provider, processing roles, terms or DPA, locations,
subprocessors, retention, incident route, and transfer safeguards. Do not
describe all provider data as processor data handled under a DPA.

For a verified WordPress.com deployment, WordPress.com documents HTTPS/TLS,
automatic platform updates, daily security scanning, web-application
firewalling, suspicious-activity monitoring, and backup/recovery controls.
Automattic may also process account, support, service-usage, and security or
technical information for separately documented purposes. These are meaningful
safeguards, not an absolute security guarantee. Other hosts require their own
verified description. Do not describe the service as end-to-end encrypted,
claim that every live database field is encrypted at rest, or imply that
authorized hosting administrators are outside the service boundary. For
WordPress.com, see its current
[security documentation](https://wordpress.com/support/security/) and
[HTTPS/TLS documentation](https://wordpress.com/support/domains/https-ssl/).

Before production use:

1. Identify the responsible party/information officer and publish a completed
   notice based on [`PRIVACY-NOTICE-TEMPLATE.md`](PRIVACY-NOTICE-TEMPLATE.md).
   The plugin adds suggested content to WordPress's Privacy Policy Guide, but it
   cannot approve or publish the real policy page.
2. Review and, when required, execute the selected provider's Data Processing
   Agreement. For WordPress.com, see its
   [DPA process](https://wordpress.com/support/data-processing-agreements/).
   Record the actual contracting entity and do not state that a DPA is active
   until the completed agreement is retained.
3. Document international processing and the applicable transfer safeguard
   using current information from the selected provider. For WordPress.com,
   review its current [privacy notice](https://automattic.com/privacy-notice/)
   and [subprocessor list](https://automattic.com/subprocessor-list/) rather
   than freezing a provider list into an operational assumption.
4. Verify the site's actual plan, backup availability and retention, incident
   contact, and account recovery controls. Provider backups and logs have their
   own erasure windows; deleting a live plugin row is not a promise that every
   protected copy disappears immediately.
5. Publish the policy under WordPress **Settings → Privacy** and test the link
   from both public invitation forms. Complete the bracketed purposes, lawful
   bases, retention periods, contact details, optional processors, and rights
   procedure before real personal information is entered. Invitation issuance,
   exchange, upload, and submission fail closed while that public, unpassworded,
   canonical HTTPS policy is absent or unsafe.
6. The plugin identifies `*.wordpress.com` and `*.wpcomstaging.com` hosts
   automatically. For a genuine WordPress.com site using a custom domain, add
   `define( 'CLM_HOSTED_ON_WORDPRESS_COM', true );` to `wp-config.php`. Leave it
   false or undefined on all other hosts. This controls disclosure text
   only and never weakens a security check.

## Access boundary

* There is no public directory or public registration flow in the plugin.
* Every active operational account has exactly one fixed, mutually exclusive
  Congregation Assistant role:
  * `clm_coordinator` receives every active Congregation Assistant capability
    and requires authoritative scope over every active group. It does not
    receive WordPress core Administrator powers. It is the only role with
    `clm_manage_shepherding` (shepherding calls, since 0.1.204); roles fix
    their capabilities, so no other account can be given it.
  * `clm_service_overseer` receives group-roster visibility, field-service,
    territory, and Service Schedule access and requires authoritative scope
    over every active group. It does not receive Meeting Schedule or Support
    Roster access. In Reports & Analysis it also reads the Statistics page,
    for the whole congregation: `GET /clm/v1/statistics` checks for exactly
    this role and every active group, so a group overseer who looks after every
    group is still refused. The page changes nothing and has no download, and
    each view is audited as `statistics.view`. The publisher records (S-21),
    the branch report page (S-1), the attendance and the S-10 stay with the
    Coordinator and the Secretary.
  * `clm_secretary` receives group and participant maintenance, field-service,
    emergency management and export, group-data export, and Meeting and Service
    Schedule access and requires authoritative scope over every
    active group. It does not receive Support Roster, Public Talks, territory,
    security, or access-management access.
  * `clm_group_overseer` receives group-roster visibility and field-service
    report input only for explicitly selected groups, and arranges those
    groups' meetings for field service; to choose a conductor it sees the
    names, groups and appointments of all the congregation's elders and
    ministerial servants, and on which of the coming meeting dates each is
    away. Its territory-card
    view includes direct open assignments for that WordPress account and open
    group allocations in those groups, with card requests and completion for
    eligible cards. A card in those groups assigned to another overseer or
    a circuit overseer shows only its number, locality, holder's name, and
    assignment date in the request picker. Private notes, assignment
    history, and territory-management actions remain unavailable.
    This role's group scope (`clm_overseer_groups`) is separate from the
    overseer and assistant named on each group record
    (`primary_participant_id`, `assistant_participant_id`); nothing syncs
    them. Since plugin 0.1.226 the publisher named there also sees that
    group's reports on his publisher connection, without this role (see
    "Group overseers' reports on publisher connections" below).
* Role capabilities are fixed server-side. They cannot be combined or
  supplemented with arbitrary plugin capabilities. The protected access API
  rejects multiple or unknown roles, active writes that omit the current role
  contract, mismatched capability payloads, and incomplete scope for a
  congregation-wide role. One supplementary special duty may be granted on
  top of any fixed role through the audited Roles & Access screen
  (`PUT /clm/v1/access/users/{id}/special-assignment`, table
  `special_assignments` keeping only the user, duty, granter, and timestamp),
  and a second follows a tick on the linked publisher:
  * `public_talk_coordinator` inputs Sunday public-talk information, speaker
    names, and visiting-speaker details in WordPress and on an administrator
    phone, and may delete a talk in either (the phone runs the same delete and
    audit as WordPress, at the version it showed). The Coordinator holds this
    duty implicitly; any other holder must stay linked to an active elder or
    ministerial servant and keep every active group. A Group Overseer with
    this duty pairs a schedule-reading phone that keeps his groups' territory
    cards but never territory management.
  * `territory_servant` coordinates territory cards (giving out, marking
    returned, answering requests), opens Territory Admin and the S-13
    territory record, and exports the S-13. Since plugin 0.1.184 (schema
    1.0.61) it is not granted in Roles & Access (409
    `assignment_moved_to_publisher`): a WordPress account holds it while its
    active linked publisher is ticked "Territory servant" and it keeps every
    active group. The upgrade ticked the active linked publisher of each
    former holder whose duty was in force and removed every duty row. See
    "Territory servants" below.
  Both are rechecked live on every request and end when the tick, link,
  office, or scope lapses; granting or revoking the talk duty, or a tick that
  changes an account's territory management, disconnects that account's
  phones and browser sessions so widened scopes cannot linger.
  Plugin roles are hidden from WordPress's generic
  role selector and must be assigned through the audited Roles & Access screen,
  where authoritative group scope is saved with the role. Generic WordPress
  role changes are blocked while an account holds a managed plugin role, so the
  role cannot be detached while direct capabilities and scope remain active.
  The verified upgrade selects a fixed role only when the full target profile
  was already effective. A non-Administrator access manager may map to
  Coordinator because that authority already permits provisioning it; other
  partial grants and plugin capabilities inherited from custom WordPress roles
  are removed fail closed for deliberate review before the schema advances.
* `clm_overseer_groups` is the authoritative user-to-group mapping. User meta is
  only a cache and is never trusted to grant access.
* Group builder drafts are congregation-wide encrypted ID mappings
  (`participant_id` → proposed `group_id`), not names. Saving a draft does not
  change live membership. Pushing updates current `participants.group_id` and
  re-encrypts that person's private payload for the new group AAD. Historical
  field-service reports, meeting assignments, support rows, service-schedule
  lines, and public-talk records keep the `group_id` they already have. An
  emergency family is relocated only when every linked member is placed in
  the same proposed group; a split family fails closed. Drafts are deleted
  after a successful push or an explicit discard. Builder writes require
  membership access to every active group.
* `clm_user_links` stores an optional, explicit one-to-one mapping between a
  WordPress user and an existing participant record. Access managers make this
  choice in **Roles & Access**; the plugin never guesses from a matching name
  or email. The link does not grant a role, capability, group scope, or record
  access. An active operational account may link only within its authoritative
  groups, and an access manager may see/select participants only in groups
  where that manager already has participant-directory access.
  Access-recovery-only Administrators can see that a restricted link exists
  and can remove it, but cannot use this screen to reveal participant details.
  Link changes are audited without participant names and revoke only the
  affected account's administrator mobile grants/devices; participant devices
  issued by that administrator are separate identities and remain valid. A
  minimized association status, display name, group label, and update timestamp
  are included in that WordPress account's personal-data export without the
  participant ID or full participant record. Erasure, account deletion, and
  multisite removal from this site remove the link and revoke site-local access.
* List queries are restricted to active authorized groups and detail/mutation
  operations recheck their owning group. Meeting-program, support-roster,
  public-talk, service-schedule, and global-security/settings capabilities are congregation-wide
  and are accepted only when the user also has an explicit scope for every
  active group.
* Creating or reactivating a group adds it automatically, in the same audited
  change, to every Coordinator, Service Overseer, and Secretary account that
  already covers all the other active groups and still has exactly its role's
  fixed permissions, so those accounts keep their congregation-wide modules.
  No other account is changed: a Group Overseer, or an account with partial,
  mixed, or altered access, must be updated deliberately in Roles & Access
  before its congregation-wide modules become available again.
* Emergency reveals, participant private detail, field-service reports,
  confirmation review, private media download, security settings, exports,
  deletions, access directories, and access changes require a current
  cookie-authenticated WordPress browser session, request nonce, exact
  capability, and applicable authoritative group scope, and are audited.
  Connected devices are the exception described under "Connected devices":
  administrator devices read and enter field-service reports by device
  signature with a capability recheck on every request, and since plugin
  0.1.226 a group's overseer and assistant overseer read their own group's
  reports, its PDF, and fill in missing reports on their publisher connection,
  with their leadership checked live on every request (see "Group overseers'
  reports on publisher connections"). Since plugin 0.1.237 an administrator
  device whose account holds `clm_manage_emergency` for the group also opens
  and changes families, emergency records, invite links and deletion
  requests by device signature (see "Emergency management on administrator
  devices").
  If site-level MFA is configured, WordPress or its identity provider applies
  it while establishing that session rather than through a second plugin
  password prompt. Operators should require MFA for every account with
  console access.
* Application Passwords are disabled for every account with effective console
  or access-management authority. Access-directory reads additionally require
  cookie-authenticated browser and nonce checks, so long-lived API credentials
  cannot enumerate overseer names, email addresses, scopes, or capability maps.
* Optional connected-device clients do not reuse WordPress passwords, cookies,
  or Application Passwords. An administrator creates a single-use grant for one
  explicit client type from a browser request checked against the current,
  bound WordPress session, REST nonce, capability, and group scope. The grant
  expires 24 hours after it is made unless it is used or revoked first. A
  one-way binding to the maker's account and current password hash (not the
  browser session, which a 24-hour grant would outlive) protects the pending
  grant: exchange is refused if the password changed, the maker was deleted,
  or the maker no longer holds the authority that was needed to make that
  grant. Grants made before plugin 0.1.220 lasted 10 minutes and stay bound to
  the exact issuing session until they expire. WordPress
  renders the exact
  pairing payload locally as a bounded SVG data URI using the pinned library
  shipped in the plugin; it neither contacts a QR service nor loads a remote
  image. The large server-address and grouped-code controls remain available if
  QR generation fails. The version-2 pairing payload and exchange bind the
  selected mode and client type before consuming the grant. The only accepted
  combinations are participant Android, participant web, and administrator
  Android. The enrolled client then uses a non-exportable P-256 key and
  short-lived, rotating credentials restricted to its fixed mobile scopes.
  An exact Group Overseer's own phone receives only
  `session:self territories:cards:read territories:request territories:complete
  field-service:read field-service:write`; this does not grant schedule,
  participant-directory, participant-device, or territory management access.
  A valid servant duty (Public Talk Coordinator, or a linked publisher ticked
  Territory servant with every active group) pairs his phone with a
  schedule-reading administrator set instead, which includes `schedule:read`
  and `participants:read`; only the territory servant adds territory
  management. Without every active group, a ticked publisher's territory
  tools reach his territory-only phone through the routes below instead.
  Coordinators and Service Overseers may receive the same territory-card scope
  alongside their existing schedule scopes, plus request, completion, and
  management scopes where their role allows.
  Participant keys support explicitly opted-in own-assignment reminders after
  the first post-boot unlock. Administrator pairing requires Android 10+ and a
  secure screen lock. On Android 15 or newer its signing and session-encryption
  keys are unavailable while the device is locked; on Android 10-14 the signing
  key works only within an hour of the last device unlock. The participant web app accepts its code only at
  the canonical same-origin HTTPS page. A participant grant cannot receive
  administrator mode and is fixed to `session:self assignments:self`; since
  plugin 0.1.221 that set also reads the Android participant view of
  `GET /schedule`, which the handler allows only for a participant web
  device (no new scope). An
  administrator web grant carries the same role-derived scopes as Android and
  is exchanged only over the same origin with browser same-origin metadata. Participant devices bind
  directly to participant records and do not require WordPress accounts. Their
  scopes never change; a group overseer's or assistant's group reports ride on
  `assignments:self` with a live leadership check (since plugin 0.1.226). A
  newly paired administrator device receives `assignments:self` only when its
  WordPress account has a current active participant link in an authorized
  group. That binding is revalidated on every request; changing or removing
  the link requires administrator-device re-pairing and never widens the
  account's edit scopes.
* The WordPress Administrator role receives only Congregation Assistant
  access-management recovery, not operational congregation-record
  capabilities. Recovery remains present when an Administrator has a lower
  operational role or no operational role. Plugin-managed role changes remove
  direct per-user overrides that could cancel recovery; removing the WordPress
  Administrator role removes recovery. The WordPress Editor role receives no
  Congregation Assistant capabilities automatically. A WordPress/hosting
  administrator can still alter PHP or read configured secrets and is therefore
  trusted technically.

Provision a second Coordinator or other effective access manager before
downgrading or removing the activating operator's Coordinator role. Require
MFA at the identity provider or WordPress layer, use individual accounts, and
remove access as soon as a responsibility ends.

Role-profile changes and authoritative group-scope changes share a
site-specific database mutex. This prevents concurrent managers or privacy
erasers from accidentally combining one request's high-risk capability with a
different request's group scopes. The sole recovery manager cannot be silently
removed by an account erasure; candidate managers are paginated and verified
with WordPress's effective `user_can()` decision, including explicit denials.
A second manager must be provisioned first. Before group scope is expanded and
again before success is returned, the plugin re-reads the exact WordPress role,
direct plugin capability, and effective capability state. A mismatch revokes
the account's group scopes and sessions instead of leaving a partially
provisioned account active.

## What is encrypted and what remains queryable

Application-layer AES-256-GCM encryption is used for high-risk free text and
payloads. Each purpose receives an HKDF-derived key, and every envelope binds
the site UUID, key ID, purpose, record ID, group, algorithm, and envelope
version as authenticated context. `CLM_DATA_KEY` is never stored in the
database. Invite/session credentials use a separate `CLM_TOKEN_KEY`; only
domain-separated HMAC values are stored.

Some structured fields must remain clear so WordPress/MySQL can authorize,
sort, schedule, report, and enforce uniqueness. A database-only disclosure can
therefore still reveal meaningful information. The principal categories are:

| Module | Encrypted at rest | Clear/queryable examples |
| --- | --- | --- |
| Participants | private notes, away-period details, and publisher-record details (date of birth, baptism date, hope, deaf/blind/confinement flags) | names, group, gender, assignment approvals (including separate weekend chairman and Watchtower reader approvals), appointment flags, pioneer status and continuous-auxiliary flag, rating, status, join/leave and last-assigned dates |
| Congregation records | none | meeting attendance counts (in person and online), the Memorial's attendance and number of partakers (since schema 1.0.85), which publisher entered each count, and skip reasons; S-10 figures, overrides, congregation number and name, secretary name, and submission date |
| Branch report (S-1) (from schema 1.0.87) | none | `clm_branch_reports`: per month marked as sent, the totals that were sent, when, and which account marked it. `clm_branch_report_entries`: per counted report the publisher id, the report's month, the S-1 it was counted in, the category, Bible studies and hours, without names or remarks. Read with `clm_manage_group_members` and `clm_manage_field_service` in every active group; marked as sent or opened again only by an account with the Coordinator or Secretary role. Audited as `branch_report.view`, `.sent` and `.reopened` with the month and a count, never a name. Clearing a field-service report that was already counted does not remove these figures; they stay until the publisher record is deleted, or until that S-1 is opened again, which is possible only for the last one sent. A person's entries are deleted with the publisher record; the sent totals stay. An entry without a publisher id only marks a month, with the time a first S-1 was marked. Uninstalling with data deletion drops both tables |
| Field service | remarks | participant/group, month/year, ministry flag, studies, hours, credit hours (a number only, kept apart from the hours), auxiliary-pioneer flag, which publisher sent the report from the participant app; "Report for someone else" permissions (both publishers, who granted it, when, and when it was removed) |
| Meeting and support | none of the operational schedule | workbook-derived titles/readings, dates, parts, the workbook's study point of a student part (no counsel or progress of any person), participant assignments, support roles and events, including circuit-visit external overseer name, Service Talk title, the titles of his weekend talks, and closing songs |
| Service schedule | none of the operational schedule | exact dates, assignment kind, service group, eligible assigned participant and record version |
| Public talks | speaker identity/contact/congregation, coordinator/media notes, confirmations, private media bytes and metadata | date, number, title, linked local speaker, weekend chairman and Watchtower reader participant links, the two brothers who pray at a livestream from the branch office (since plugin 0.1.337), the regular Watchtower conductor since which day and another one for a single week (`wp_clm_watchtower_conductors`, since plugin 0.1.325), song, hospitality/media flags, workflow status and reminder timestamps |
| Emergency | response payload, family notes and deletion-request text | family name/label, group, member relationships, record source, public-form consent/version timestamps, record/invite/request status and token HMACs |
| Territories | geometry, highlighted roads, notes, exception reason, rendered JPEG map-card snapshot, and map-card editor metadata | number, locality, type, group, status, exception flag, assignment holder/history and service year, map-card byte dimensions, creator/updater IDs, and capture timestamp |
| Notice board | each file's bytes and name, a picture's width and height, and the place on disk of a file from before plugin 0.1.330 | title, text, category, whether it is pinned, who it is for (everyone, the elders, the ministerial servants, the pioneers or a group), the author's name as it was when they wrote it, author and turned-off-by WordPress user IDs, since schema 1.0.84 the publisher who wrote it, posted, changed, end and turned-off times; each file's type and size |
| Notices that wait for approval (`wp_clm_announcement_proposals`, since plugin 0.1.322) | since plugin 0.1.330 each file's bytes and name | title, text, category, who it is for and how long it is to show; whether it is new or a change, and to which notice in which revision; the author's name, publisher and WordPress user ID; the status (open, approved, declined or withdrawn), when it was sent and answered, the WordPress user who answered, and (since plugin 0.1.328) the reason of up to 300 characters when it was not approved, and which one that was not approved it is the corrected text of |
| Meetings for field service | the Zoom link and location notes | group, type (Midweek, Cart Witnessing or Afternoon Witnessing), weekly or monthly pattern (weekly, or the week of the month), weekday or date, start time, location label, conductor, status (scheduled or cancelled), whether a date changes more than its status, row version, and the WordPress users who created and last changed each row |
| Public witnessing (since plugin 0.1.308) | the notes of a location and of a shift | location name and address, weekday or date, times, number of places, group, status; for each booking the publisher, the shift, its date and times, when it was made and the WordPress user who made it when it was not the publisher; on the publisher record, whether they are approved |
| Shepherding calls | the notes | visit date, the publisher visited, the visiting brothers, status, row version, and the WordPress users who created and last changed each call |
| "Can't do this part" notices | the optional reason | the publisher, the kind of part and its assignment or talk, the part's date, and when the notice was sent, withdrawn or handled and by which WordPress user |
| Settings | support contact names and phone numbers | operational preferences, current circuit overseer name used as the default for new visit snapshots, retention values, consent version, and (since plugin 0.1.239) the privacy notice's text, button label, on/off state and revision |
| Privacy notice read records (`wp_clm_privacy_notice_reads`, since plugin 0.1.239) | none; no free text is stored | the publisher, the notice revision, a SHA-256 hash of the notice text WordPress held for that revision when the button was pressed, the time it was pressed (UTC), and the device's ID and platform (`android` or `web`) |
| Pioneer hours (`wp_clm_pioneer_hours`, since plugin 0.1.240) | the optional note of each day | the regular, special or auxiliary pioneer or field missionary, the day, the minutes and credit minutes entered for it, the kind of approved assignment the credit time was for (one of six fixed choices, such as LDC or Bethel service), and when the entry was created and last changed |
| Auxiliary pioneer applications (`wp_clm_auxiliary_pioneer_applications`, since plugin 0.1.240) | none; no free text is stored | the publisher, the month and year applied for, whether continuous service was asked for, the status (open, approved, declined or withdrawn), when it was sent and answered, the WordPress user who answered, and when the wish to serve continuously was dealt with |
| Audit/security | no decrypted payloads or raw credentials are recorded | actor/object/group IDs, allowlisted event metadata, outcome, timestamps and a rotating keyed IP pseudonym |
| Notifications | no message body, participant name, recipient address or provider error is stored | week/occurrence/recipient IDs, included block keys, notification kind, keyed content hash, bounded attempt/state timestamps and fixed local error code |
| Personal inbox (`wp_clm_notifications`, since plugin 0.1.224) | each item's title and body (which can name the publisher who sent a report, a part or talk title and theme, an away congregation and dates), its target and its dates | recipient publisher ID, the publisher a report alert or a request names, kind (report sent, assigned, removed, moved, auxiliary pioneer application or answer, territory card reminder, request waiting, notice waiting for approval or its answer, a schedule that waits to be published, the request to look at the emergency information), category (report, midweek part, support duty, meeting for field service, public talk, away talk, auxiliary pioneer, territory, notice board, emergency), occurrence date, created and read times. Deleted 30 days after creation, with the recipient or the named publisher, and, for a request waiting (since plugin 0.1.297), as soon as it is answered or withdrawn if it was not read yet |
| Connected-device access | no raw pairing, access, refresh, nonce, inbox check token, private-key material, or web assignment cache is stored | participant/WordPress user binding, fixed client type/scopes, device label/platform/app version (refreshed while the app is used), P-256 public key and fingerprint, credential/nonce HMACs, a keyed hash of the device's inbox check token (since plugin 0.1.224), expiry/revocation and last-seen timestamps; only once notifications are on for a web app (the person turned them on, or a new connection in an installed web app that already had the device's permission), or while **Instant alerts** are on in the Android app (by default, on a phone that has Google Play services and allows the app's notifications), that device's encrypted Web Push subscription, its four notification choices (messages, assignments, inbox, monthly report reminders), the last assignment reminder date, the month and day of the last report reminder, waiting-notice marks for messages and the inbox, and a refused-notice count |

Who entered an attendance count (since plugin 0.1.307) is kept only so that a
hall attendant or sound operator can correct their own count and nobody
else's. No page or app shows it. The WordPress personal-data export says how
many counts the person entered and between which dates; the eraser, and
deleting the publisher, empty the field. The counts themselves are
congregation records and stay.

The number of partakers at the Memorial is a number only: no name is asked for
or kept with it. Only the Coordinator and the Secretary enter it, by the check
that also decides who approves notices. The elders and others who may see all
meeting attendance can read it. A hall attendant or sound operator enters the
attendance of a Memorial of this week or last week, but never gets the number
of partakers or the earlier years. It is in no graph, export or publisher view,
and the audit log leaves the numbers out.

Legacy plaintext compatibility columns exist in the schema so frozen source
data can be migrated safely. New writes set the corresponding sensitive legacy
columns to `NULL` or empty values and use encrypted envelopes. Reconciliation
must confirm this after migration.

Encryption is defense in depth for a database-only leak or a database backup
separated from its key. It does not conceal queryable fields, prevent an
authorized screen user from seeing permitted data, or protect against hostile
PHP, a compromised hosting account, browser malware, screenshots, copied
exports, or a server holding both the database and key.

## Connected devices

The connected-device API is optional and deliberately limited to minimized
schedules, self assignments, narrowly scoped territory cards with request and
completion actions, field-service reports, the participant directory,
emergency family summaries and contacts, full emergency family
management for an account that holds `clm_manage_emergency` (since plugin
0.1.237, below), publishers' "can't do" notices for those who
schedule the parts, meetings for field service and shepherding calls (below),
and, on an administrator device, the app connections its account may manage
(below).
Participant Android devices, and since plugin 0.1.221 participant web-app
devices, may view minimized midweek, support, service, and weekend public-talk
schedules and their own assignments. Linked, newly paired
Android administrators may also see their own assignment overview; unlinked
administrators receive no participant identity or `assignments:self` scope.
Paired Android administrators may additionally fetch a minimized
eligible-candidate list and make a last-minute midweek, service, or weekend slot
change only when the corresponding WordPress responsibility is current; all
eligibility and scope decisions remain on the server. Support duties remain
read-only. An exact Group Overseer may list and preview only active,
non-exception territory cards with a current durable allocation in one of that
account's authoritative groups, request cards, and mark its own visible
assignments complete. Coordinators and Service Overseers may list and
preview all eligible active cards and decide card requests. Territory map
geometry stays read-only on devices. Visiting-speaker contact, congregation,
notes, confirmations, invitations, and media details are omitted from the
ordinary schedule. Since plugin 0.1.321 an administrator device that manages the
midweek schedule for the whole congregation also receives each week's S-89
student slips as text and may prepare the PDF of one slip (`GET
/schedule/slip-pdf`, audited as `mobile.schedule.slip_pdf`); both apps leave
the slips out of the saved copy. In WordPress, whoever manages the midweek
schedule sees which of its students have an app connected, to know who needs a
slip. A phone that manages public talks can read the visiting
speaker directory, including the encrypted contact after the server decrypts
it for that request, and away-talk notes, only on `GET /public-talk-programme`
after a fresh `clm_manage_public_talks` check. Publishers never receive that
payload. An approved speaker who is allowed to suggest outlines receives only
the active catalogue and their own selection. Since plugin 0.1.204 every
publisher's phone or web app receives their own group's coming meetings for
field service with the Zoom link and location notes, and since plugin 0.1.312
a brother who conducts a coming meeting of another group receives that meeting
with the same details; an account that manages
those meetings receives its groups' meetings with the same details and the
names, groups and appointments of every elder and ministerial servant who may
conduct and, since plugin 0.1.321, on which of the coming meeting dates each of
them is away (the dates only, never the period or its reason); each visiting elder or ministerial servant receives his own coming
shepherding visits (the date or that it is still to be decided, the visited
publishers' names and the other visitors' names, never the notes); and the Coordinator's paired Android phone
or administrator web app receives the shepherding calls with their notes
after a fresh `clm_manage_shepherding` check, as does (since 0.1.235) the
phone or web app of every current active elder after a fresh elder check,
without the calls that visit him. Apart from those shepherding
notes and the emergency management described next,
private notes, exports, Roles & Access directories, security settings,
territory history, and map-geometry edits have no connected-device
endpoint; family summaries, field-service reports, and the participant
directory are provided per the account's fixed role.

An administrator's phone or web app also asks for a few numbers for its
Overview and More screens (`GET /overview/admin`): how many of last month's
field-service reports are in and how many are expected, in the account's own
groups; how many meetings have no attendance yet, or only one of its two
counts, and the date of the latest;
and how many notices are showing to that person. The answer holds numbers and
dates only, never a name, a publisher, a group, a report or a notice. Each
number is given only to an account that may open the screen it stands for, and
that is decided again on every request; publishers' devices, an elder's
included, are refused. Because the reports are only counted in the database and
none is read, no audit event is written, unlike for the Field service list
itself.

### Emergency management on administrator devices

Until plugin 0.1.237 an administrator device received only family
summaries and, for one family at a time, its read-only contacts (names,
the emergency contact's relationship, and phone numbers). Since plugin
0.1.237 an administrator device (the Android app or the iPhone/iPad web app)
whose account holds `clm_manage_emergency` for the group can do what the
WordPress Emergency screen does:

* read and change families and their members (name, notes, group, each
  member's relationship, the primary contact, and who may send the family's
  reports);
* open the full decrypted family record (both addresses, with coordinates
  when they were entered, emails and notes), and enter, correct or delete it;
* create and revoke family invite links (the link is shown once, when it
  is made);
* open and resolve deletion requests, including the requester's name, contact
  and reason.

In WordPress these actions need a current browser session. On a device the
signed request stands in for it: the device, its `emergency:read` scope, its
signature, the timestamp and the one-use nonce. Nothing else is relaxed. The
account's live `clm_manage_emergency` capability and the family's group
are checked again under the access lock on every call, the same rules apply
as in WordPress (a record with consent evidence cannot be overwritten by
hand, one active invite per family, a published Privacy Policy before an
invite, and field-service access before a member is newly allowed to send
someone else's report), and every reveal and change is audited as it is in
WordPress (`emergency.family.reveal`, `emergency.record.reveal`,
`emergency.deletion_request.reveal`, and the write, invite and resolve
events). No new device scope was added, so existing connections are not
affected. A device whose account does not hold that capability keeps the
read-only contacts and is refused everything else (403).

This means decrypted family data now leaves the server for these devices.
Both apps hold it in memory only and never save it on the device; see
`android-app/DATA-SAFETY.md` in the repository and
[`PARTICIPANT-WEB-APP.md`](PARTICIPANT-WEB-APP.md). Give
`clm_manage_emergency` only to people who need it (by default the Secretary
and the Coordinator), require a screen lock on their phones, and disconnect a
lost device at once on the Mobile App page. The answers and request bodies
are fixed by `contracts/fixtures/mobile-emergency-management-v1.json`.

Since plugin 0.1.336 the apps also have a **Families** tab, for the same
accounts. It lists who is in which family and changes it, through routes of its
own (`/families`) that never read an emergency record, an invite link or a
deletion request. The list leaves out the notes about a family; opening one
family gives them and is audited (`emergency.family.reveal`), and so is every
change and every time the list is loaded.

Since plugin 0.1.188 an Android administrator phone, and since plugin 0.1.345
the administrator web app too, lists the phones and web apps its account
may manage on the Mobile App page, by the same rules (`GET /devices`), and can
disconnect one (`POST /devices/{id}/revoke`). The list carries each
connection's device ID (to disconnect it), its publisher's name, its account's
name and the name of the account that paired it, kind of app, device name,
last use and status, never its scopes, account IDs or credentials. Disconnecting rechecks
the account under the access lock, as WordPress's Disconnect does; it never
disconnects the device asking, and it is audited (`mobile.device.revoke`, with
`source` `app` and the asking device's `deviceId`). The app asks twice first, the
second time for the person's name to be typed. Before 0.1.345 the web app was
refused, because its browser key is not hardware-backed. What a stolen web
session could do here is see that list and disconnect devices, which then need
new codes; it gives nobody access, and making an administrator's code or link
is still refused to the web app. The web app keeps the list in memory only, and
clears it when it is disconnected or its connection ends.

Only domain-separated HMACs of pairing/access/refresh credentials and request
nonces are stored. Each request is bound to the enrolled P-256 public key,
method, route, canonical query, exact body, bearer token, timestamp, and one-use
nonce. Participant and administrator state is revalidated on every request.
Participant deactivation, effective departure dates, group deactivation, password
change or demotion, explicit device revocation, access-token expiry, and refresh
rotation therefore cut off access without relying on the phone to cooperate.
A login itself never expires: since schema 1.0.60 a phone or web app stays
connected, however long it goes unused, until it is disconnected or one of
those checks fails (before, it ended 30 days after its last renewal).
A check that could not be finished because the database failed refuses that one
request with a 503 and ends nothing (since plugin 0.1.349).
A device may retry one refresh with the token its last rotation retired, only
while the credentials that rotation issued have never been used, so a lost
answer does not force re-pairing; every other signed reuse of a refresh token
retired in the last 30 days revokes the device (see MOBILE-API.md).
Browser logout does not disconnect paired phones; revoke lost or replaced
devices explicitly under Mobile App, or from an administrator phone or web app
under More > Connect phones. Signing out of WordPress or destroying its sessions no longer
ends a pending one-time code or connect link: each is bound to its maker's
account and password hash and is rechecked at exchange against the maker's
current authority, so a changed password, lost authority, a deleted maker,
revocation on the Mobile App page, or expiry ends it even if physical
mobile-table revocation is delayed. Codes made before plugin 0.1.220 remain
bound to the exact issuing session until they expire.
Authentication abuse control uses a keyed, domain-separated one-way source
bucket for a rolling budget before normal authentication; raw client addresses
and plain unsalted address hashes are not stored. If that bucket is already
full, an unknown credential or invalid signature remains a generic HTTP 429,
while a current or retired stored credential may continue only by proving its
enrolled device signature. A proved request releases its own in-flight source
reservation, when one exists, and must consume a separate keyed per-device
allowance before nonce insertion or endpoint work. Reads (GET and HEAD), token
refreshes and writes (every other method) have distinct allowances. Each
retains every verified attempt of its class, including successes and replay or
lifecycle denials. A device may make at most 480 reads, 20 token refreshes and
60 writes per 15 minutes. The allowances do not share slots. Their locks and stored
state fail closed. A distinct per-device failure ceiling remains in place for
repeated expired, revoked, under-scoped, or inactive-target requests. Valid
devices sharing one office or carrier NAT do not consume one another's device
budget.

Pairing uses a separate 20-failure shared-source allowance. Once full, only an
exact indexed, unexpired and unconsumed grant may proceed to the normal
row-locked issuer, target, key and single-use checks; guesses stay at HTTP 429.
Long 256-bit codes past the allowance are still checked; short 60-bit web-app
codes are checked only within a second ceiling of 200 per 15 minutes per
source; see **One-time codes** below for what that means.
For a single compromised device, the ceilings permit a sustained maximum of
1,920 verified reads, 240 verified writes and 80 token refreshes per hour,
2,240 in all, below the
bounded 5,000-row hourly expired-nonce cleanup pass; the daily job retries
cleanup as well. Multiple compromised devices still require prompt operator
revocation and incident handling.

The Android schedule still contains clear names, assignments, dates, and
program text. Once displayed or cached on a phone, that copy is outside
WordPress control. Require a device screen lock and supported Android security
updates; exclude tokens and schedule data from logs, analytics, notifications,
and cloud backup. Since Android app 0.39.0 the app does not block screenshots
or the recent-apps preview, so a screenshot or the task switcher can show the
names and assignments on screen. Revoke lost or transferred devices promptly,
and define a local mobile-cache retention rule.

The Android territory-card list contains minimized allocation metadata. The
saved 1600×800 S-12 JPEG and de-duplicated highlighted-road names are revealed
only after the user opens one currently authorized card. Every list, detail,
and binary-preview request rechecks the exact WordPress role, authoritative
active group scopes, and current durable territory allocation. The binary is
served no-store, verified by byte length, dimensions, JPEG structure, and
SHA-256 revision before decode, and discarded when the card closes, the app
backgrounds, the session changes, or authorization is lost. Boundary
coordinates, editor payload, private notes, exception reasons, assignment
history, do-not-call records, and all territory mutations remain outside the
mobile contract; Android does not contact a map-tile or road-lookup service.

### Participant web app

The installable web app at `/clm/app/` serves two same-origin clients.
A participant web pairing grant is bound server-side to `client_type: web`,
requires a same-origin exchange, and cannot be created for administrator mode. Its scopes are exactly
`session:self assignments:self`: lifecycle access plus the linked
participant's own assignment overview, away dates and "can't do this part"
notices (only their own), monthly field-service report
(`GET`/`PUT /reports`, limited to last month and this month, the participant,
and the people a Secretary or Coordinator has allowed them to report for),
and, for a family's primary contact or a member ticked to report for the
family, the family's own emergency record (`GET`/`PUT
/self-emergency-info`; anyone else in the family learns only whether a
record exists).
Since plugin 0.1.221 it also reads `GET /schedule`: the route accepts
`session:self`, and `Mobile::schedule_response()` answers it only for a
`participant` `web` device holding exactly those two scopes, with the same
read-only projection an Android participant phone gets (every change policy
off, no notices from publishers, no weekly support message, no manager
fields). Every other `session:self` device, such as a territory-only Group
Overseer device, gets 403 `mobile_scope_forbidden` before the schedule is
read. It cannot list candidates, mutate an assignment, inherit a WordPress
login, or open an administration module. The exceptions are a territory
servant's tools and, since plugin 0.1.226, a group overseer's or assistant's
"Group N reports" card on the Service view (see "Group overseers' reports on
publisher connections"); both are checked live on every request.

**Personal territory cards.** A publisher given a card of their own, and each
territory servant, are reminded in the Inbox 90 and 120 days after it was given
out. If that publisher is made inactive, leaves or is removed, the territory
servants alone are told once, by name and card number, so that the card can be
collected. When no publisher is ticked Territory servant, the Coordinator and
the Service Overseer are told in their place, through the publisher record
their WordPress account is linked to. These notices are sent between 07:00 and
20:59 site time. The stored inbox text is encrypted and the push notice names
nobody.

An administrator web pairing grant carries the same role-derived scopes as
the matching Android grant (schedule, candidates and swaps, territory cards
and management, field-service reports, directory, and emergency visibility,
each only where the account's fixed role allows). The administrator web app
renders the matching sections — schedule with compare-and-swap changes and
the notices from publishers (Requests), territory cards with request,
completion, and approval actions, field-service reports, meetings for field
service, shepherding calls and group visits, participant connect links
(Connect), the public talks programme, the participant directory with name
and group edits, emergency information (read-only contacts, or full
family management where the account holds `clm_manage_emergency`; see
"Emergency management on administrator devices"), publisher roster
maintenance (adding publishers, and name and group edits), and My Assignments
for linked administrators (with their own away dates, notices, report, talk
outlines and family emergency record) — with a confirm step (a second tap,
a question or a dialog) before every change and the exact server error on
failure. A few changes save on one tap, as they do on Android: **Mark handled**
on a notice from a publisher (the app cannot reopen it), **Undo** after a
schedule change, **Mark done** on a shepherding call or a group visit, and
**Undo skip** in Shepherding's last visits.
The Android app and the administrator web app send whether a publisher is a
brother or sister (gender) only when adding them, where it must be chosen;
an edit never sends it, and it is changed only on WordPress's own pages. The
server refuses a gender change from a phone (403 `gender_wordpress_only`). Scope loss hides the affected sections without
pairing again where the remaining scopes still validate. Administrator web
use requires a personally controlled device with a screen lock and current
system and browser updates; disconnect it when the device is lost, shared,
repaired, or no longer authorized.

On WordPress.com, public Coming Soon mode is bypassed only for the shell and its
exact allowlisted resources, for the two invitation forms at their exact
addresses (`/clm/emergency/` and `/clm/talk-confirmation/`), and for the page
chosen under **Settings > Privacy**, because the forms and the apps' privacy
notice send people there. The policy page must be published without a password,
and the plugin checks the page WordPress has actually loaded, not only the
address: `?page_id=` added to the policy's address would load another page, and
another page's name in `pagename` would choose that page's template. All
unrelated pages retain the provider's Coming Soon decision. Whoever chooses the
privacy page therefore also decides which one page visitors can read. The policy
is shown in the site's theme, so its header, menu (with the titles of other
pages) and footer can be seen as well. This narrow exception does not apply to a
truly Private Atomic site, which blocks the participant routes and signed REST API and is therefore
not a supported deployment mode for this client.

The browser generates non-extractable P-256 and AES-GCM WebCrypto keys. It
encrypts session credentials in IndexedDB (`clm-participant-web-v1`) and, when
offline copies are enabled, stores AES-GCM encrypted, 30-day expiring read-only
snapshots of the Overview (the person's own assignments, the next public talk,
their group's meetings for field service and group visits), schedules, minimal
profile identity, and user-selected S-12 territory maps in IndexedDB
(`clm-participant-offline-v1`) bound to the device's storage key, origin, and
device ID (snapshots and maps alike are wiped automatically on revocation,
disconnect, opt-out, or scope loss, and a map is deleted 30 days after it was
saved). Only that allow-listed part of the assignments answer is saved:
shepherding visits (the visited publisher and the other visitors) and the
person's notices are not. Of a participant's schedule answer only the
schedule itself is saved: notices from publishers, the weekly support message
and the hospitality groups an editor may choose from are not. The notices of the
notice board are saved too, except those for the elders. Of their files only those of
the pinned notice are (up to 2 MB each, in the administrator web app too, and in the
browser only what it can draw), so that they show as soon as the app opens. They are
encrypted as the snapshots are, bound to the device ID and to the route that has the
ids of the notice and the file, and are wiped with them. They are also deleted as soon as
an answer of WordPress, or the saved notices, no longer has them in a pinned notice that
still shows: it was unpinned, turned off or changed, or it ended. WordPress never changes
the content of a file, so a saved one is not read again while its id is the same. The
other files that an open notice shows are in memory only (since plugin 0.1.332 and app
0.96.0: up to 2 MB each, the last six, dropped when the connection ends). The Android app
does the same in its own encrypted saved copy.
Emergency details, Field Service reports, Directory contacts, Attendance,
Shepherding visits and notes, notices for the elders, the other files of
notices, and S-13 PDFs remain strictly memory-only.

The web app also remembers a few things for its Overview beside the connection,
not encrypted, and also when no offline copy is kept (a participant's since
plugin 0.1.310, an administrator's since 0.1.321): for each notice opened on this device its id and a short code made
from its title, its text and its files' ids, so that a notice that is changed
afterwards shows again; the month for which the person hid the report reminder;
the month for which a report was still due; and the month for which an
administrator hid the congregation's missing reports. The words of a notice, a report
and any name are not in them. They belong to one device ID, leave out a notice
that no longer shows, and are erased on disconnect, reset or loss of the
connection. The Android app keeps the same in private app preferences: the ids
and codes of the notices, and the months the report reminder and an
administrator's missing reports are hidden for.

The service worker caches only the static, data-empty app shell, manifest, scripts, styles, and icons on the same origin
(`clm-app-shell-v1`), deletes only its own older caches, and never caches
`/clm-mobile/v1/` API responses. The standalone page excludes the theme and third-party scripts
and applies no-store/noindex headers, a nonce-based Content Security Policy,
same-origin resource isolation, and a privacy cover when backgrounded.

These controls do not make browser storage as strong as Android Keystore.
Same-origin script compromise can use a non-extractable browser key without
exporting it, and browser extensions, profile extraction, screenshots, device
compromise, or operating-system backup behavior remain outside the plugin's
control. Require an OS passcode, current browser/OS updates, a non-shared
browser profile, and prompt server-side revocation when the device is lost,
transferred, repaired, or no longer authorized. The participant client keeps
its assignment overview and has no administrator controls, except that a
territory servant's participant client also gets the territory servant tools
(every card's holder, the card requests, give out, mark returned, approve,
decline and the S-13 PDF; see "Territory servants" below), each action
audited with the device and the tick checked again on every request, and a
group overseer's or assistant's participant client also gets his group's
reports (see "Group overseers' reports on publisher connections" below). The
administrator web app has the administrator controls described above, but the
web client cannot match the native app's Keystore assurance (neither client
blocks screenshots or the task switcher), so restrict administrator web pairing
to known overseers on personally controlled devices and review connected web
devices regularly under Mobile App.

The Android app (since 0.77.0, plugin 0.1.298) uses the same routes, storage and
delivery for **Instant alerts**: its subscription is a Google push address
(`https://fcm.googleapis.com/fcm/send/…`) that the phone's own Google Play
services gave it for this site's key, with a key pair made on the phone. It is
on by default, on a phone that allows the app's notifications, with a switch in
the app's Settings, and no Firebase project or SDK is involved.

The installed web app (Home Screen installation on iOS/iPadOS 16.4+) offers
notifications with a card until they are on. When the person turns them on (the
card or **Settings → Notifications**), or straight after a new connection when
the installed web app already has the device's permission to show
notifications, the browser pushes its
subscription (`endpoint`, `p256dh`, `auth`) to WordPress over the signed mobile
REST API. WordPress validates endpoints against an allowlist of known push
vendors (never IP literals or arbitrary hosts), encrypts both the subscription
and the site's P-256 VAPID private key at rest via `Crypto`, and sends RFC 8291
`aes128gcm` encrypted alerts straight to the push service, with no
third-party intermediary, using RFC 8292 ES256 VAPID authorization. The test
notice goes out through `wp_safe_remote_post`. Background notices (messages,
inbox, assignment reminders) go out at most 10 at a time through
`WpOrg\Requests\Requests::request_multiple()`, the HTTP library inside
WordPress, with the WordPress certificate bundle, full TLS verification, the
WordPress User-Agent and no redirects. That call does not pass through the
WordPress HTTP API, so before every request, on either path, the plugin checks
the stored endpoint against the same vendor allowlist again and passes it
through `wp_http_validate_url()`; an endpoint that fails either check is never
contacted. On a site with a WordPress HTTP proxy, with `WP_HTTP_BLOCK_EXTERNAL`
set, with a `pre_http_request` filter, or with TLS verification turned off by
the `https_ssl_verify` filter, background notices are sent one at a time
through `wp_safe_remote_post` instead, so those settings keep applying. One
WP-Cron run spends at most about 20 seconds sending (3 seconds per request); in
the hourly job, message and inbox notices share one 20-second budget and
assignment reminders have 20 seconds of their own. The payload for the Android app
contains zero participant names, assignment titles, or message bodies (only
`{ type, tag, url }`). The payload for the web app can also hold the words of the
alert (since plugin 0.1.329): the person's own assignment, given, moved or
removed, and its date, whether one is today or tomorrow, a public witnessing shift, how many names wait in a schedule they plan, or the title
of a new notice. It is encrypted for the key pair of that one subscription, whose
private key never leaves the device, so no push service can read it, and nothing of
it is stored or logged when it is sent. It names nobody else: an update about
another publisher, an answer to the person and a notice for the elders only say what
kind they are, because the server cannot tell a phone to hide an alert while it is
locked, as the Android app does. That is the device's own setting ("Show Previews"
on an iPhone). Payloads are padded to one size for each app, with words or without,
so the size does not tell a push
service which kind of notice it is. What every push does show the service is
this site's address (the VAPID token's `sub` and the User-Agent), the push
address and the time. Expired (`404`/`410`), unsubscribed, disconnected, or revoked
device subscriptions are deleted immediately, and one the push service refuses
three times in a row (`400`/`401`/`403`) or that can no longer be decrypted is
deleted too (for background notices Google must say `410` three times in a row,
because it sometimes says it wrongly). Posting a notice never contacts a push service
before the sender has the answer: the notices are queued, and sent straight
after it where PHP can finish the answer first, or by WP-Cron. Site Health shows
daily totals of accepted, failed and given-up notices for the last seven days
with notices; no device, person or text is counted. The
VAPID pair is created once under a database lock and a saved pair that cannot
be read is never replaced; the Web Push routes fail closed with `503` instead.
An administrator device in the web app is treated exactly as a publisher
device: the same stored row (the device id, its encrypted subscription and its
four choices, nothing about the account or its role), the same
wording, and the same deletion on disconnect or revoke. Notices about a
person's own assignments, report or Inbox follow the publisher the device is
linked to, never the account's role, so a device with no linked publisher gets
message notices only.
See [`MOBILE-API.md`](MOBILE-API.md) and
[`PARTICIPANT-WEB-APP.md`](PARTICIPANT-WEB-APP.md).

### Connect links

A connect link is a credential: whoever uses it first connects a device as the
person it names: an Android phone, or, for a publisher's link, the web app on
an iPhone or iPad (since plugin 0.1.230 as an administrator when the person is
one, and then only an Android phone; see Administrators' codes and links
below). Only an exact
Coordinator or Secretary can make or revoke one, in WordPress or on their own
phone. A link names one
active participant, carries a 256-bit random code, works once, expires 24 hours
after it is made, and can be revoked until it is used. WordPress stores only
the code's HMAC. The code travels after `#`, so the web server and its access
logs never receive it, and the `/clm/connect/` page sends nothing anywhere; it
hands the code to the app through an `intent:` link that names the app's
package. Redemption is the ordinary pairing exchange, with its rate limit and
generic errors, and ends in the same device-bound pairing as a one-time code:
an Android phone creates its own Keystore key, and the web app its own
non-exportable browser key, as with a web code. Both show the website and
connect only after a tap. A publisher's link used in the web app must come from
the site's own origin, gives the web app's publisher scopes, never more than a
web code does, and is refused on the device, without sending its code, when it
belongs to another site. The audit entry for its use names the app that used it
(`participant:web:link`), while the entry for making it says `android`. A link stops working when its maker's password changes, when
they lose the Coordinator or Secretary role, or when the participant departs or
is deactivated. Making, using and revoking a link is audited without the link
or the participant's name. The Mobile App page lists links of about the last
day with who each is for, who made it, when it expires and whether it was used;
the hourly clean-up then removes them with other expired grants.

Since plugin 0.1.230 the same two people can also make a one-time code for a
participant's iPhone/iPad web app on one of their own administrator devices:
More > Connect phones in the Android app (0.64.0), or the same request from the
iPhone/iPad administrator web app. Neither gains a new power: both already make
connect links for the same people. A publisher's code is made only for an
active participant in a group the maker sees (an administrator's, below, only
on an Android phone). The code is bound exactly as a link is: to the maker's account and
password (the same issuer check, with the connect links' purpose), so it stops
working when the maker's password changes, when they lose the Coordinator or
Secretary role or no longer see the participant's group, or when the
participant departs or is deactivated. It works once, expires 24 hours after it
is made, counts with the maker's links (at most 50 waiting), can be revoked
until it is used, and is listed with the links on the Mobile App page and on
administrator devices (never under Waiting one-time codes). It is a
12-character code (60 random bits) like WordPress's web codes, with the same
guessing limits (see One-time codes below), and it connects only the installed
web app on the site's own HTTPS origin: the Android app cannot use it.
WordPress stores only its HMAC and returns the code once, to the device that
asked, with the web app's address; making, using and revoking it is audited
(`kind` `participant:web:link`) without the code or the participant's name. A site that cannot serve the web app refuses to make one.
Like a link, it is a credential: whoever enters it first connects as the person
it names, so it should go only to that person, directly.

The web app can read a connect link's QR code with the camera (the connect page
draws it when a link is opened on a computer). It asks for the camera only when
somebody taps **Scan pairing QR code**. The pictures are read on the device and
are neither kept nor sent, and the camera is turned off once a code is read,
scanning is cancelled or the app is left. Only the `/clm/app/` page may ask for
it (`Permissions-Policy: camera=(self)`); every other page and file of the web
app, the connect page included, keeps `camera=()`.

#### Codes and links for publishers whose app opens more

Whoever makes a code or link can also use it, and the device then opens what
the person it names may see, not what the maker's role allows. So since plugin
0.1.333 only the Coordinator and the Secretary can make one for an elder
(shepherding notes), and only who holds the emergency permissions, again these
two, for a family contact or somebody who may report for the family (its
emergency details). Before, a Service Overseer and a Group Overseer who
coordinates public talks could make one for any publisher they see. The
Secretary's own role does not open shepherding notes, so for him this is a
matter of trust: he connects elders' phones for the congregation. The rule holds for one-time
codes, connect links and codes made on a phone, and is checked again when one
is used; everyone may still connect himself. It goes by the **Elder** tick and
the family's settings as they are at that moment. Devices connected before
the update stay connected: the Mobile App page lists under **Connected
devices** who connected each.

#### Administrators' codes and links

Since plugin 0.1.230 nobody chooses whether a code or link is an
administrator's or a publisher's. The maker picks the person and the device,
and WordPress decides: an administrator when the publisher is linked to an
account whose role is the Coordinator, the Secretary or the Service Overseer
and WordPress accepts that account (its exact plan of scopes), or to a Group
Overseer who coordinates public talks (his phone carries the public-talk
scopes); a publisher in every other case, every other Group Overseer
included. An administrator's code or link
gives a device that account's administrator powers, so it is guarded as an
administrator code made in WordPress is, and every rule is the server's:

- Only the account itself, or the exact Coordinator for anyone, may make one.
  A Secretary who names another administrator is refused (403), and that
  person is listed as unavailable. Nothing is stored or audited for a refusal.
- WordPress's **Create one-time code** and **Connect links** need a live,
  bound browser session as before. A phone needs none: its own authority
  stands in for one. The request must be signed by a live-checked
  administrator Android phone whose account is an exact Coordinator or
  Secretary; the iPhone/iPad administrator web app, whose browser key is not
  hardware-backed, cannot make one (it can only disconnect devices).
  The phone, the maker's role and the person's plan are read again under the
  lock every role or duty change takes before the grant is stored.
- The grant carries exactly that account's plan, computed from that account
  and never from the maker, plus the publisher's own scopes through the
  account link. It is bound to the maker's account and password like a
  connect link (and, made on a phone, to that phone; see below), works once,
  expires 24 hours after it is made, counts with
  the maker's links (at most 50 waiting) and can be revoked until it is used.
  At exchange the maker must still have the same password and be an exact
  Coordinator or Secretary who sees the publisher's group, and still the
  Coordinator for another person's (or still a mobile administrator for his
  own); the account is rechecked as for every administrator pairing.
- An Android administrator link carries `m=a` after `#`, so the connect page
  asks the app for administrator mode, and the app then applies its
  administrator screen-lock rules. A browser can check neither a screen lock
  nor a hardware-backed key, so the web app cannot use an administrator's
  link: it does not send the code, and WordPress refuses it from a web client
  in either mode without using it up. An administrator's iPhone or iPad is
  connected with a web code, which its maker chooses for that device. A code or link connects only in its own
  mode: a publisher-mode attempt is refused without using it up.
- An app before 0.64.0 cannot pair from an administrator's link, so it is
  refused one (426 `administrator_needs_new_app`, which those apps show as
  "update the app") and told to update or to use the Mobile App page. A
  Mobile App page opened before the update cannot show one either, so it is
  refused one the same way and told to reload the page; nothing is made for
  either refusal.
- Making, using and revoking one is audited as WordPress audits its
  administrator codes (`kind` `admin:android` or `admin:web`, `:for_other`
  and the target role when it is someone else's, `source` `app` or
  `wp_admin`), without the code or the person's name. Every link or code
  made on a phone is audited with that phone's device ID (`deviceId`).
- One made on a phone is bound to that phone as well as to the maker's
  account and password, because the phone made it without a WordPress
  sign-in. Once that phone is disconnected (in WordPress, on another
  administrator phone, on the phone itself, or by a role or duty change),
  every administrator's link and code it made stops working at once, even
  while the maker's other phones stay connected, so a lost or stolen phone's
  administrator links need no second step (the Connect links list still shows
  them as waiting until they expire, but they cannot be used). One made in
  WordPress is bound to the maker's account and password only.
- A publisher's link or code made on a phone keeps the account binding links
  have always had, so it outlives a disconnection of the phone until it is
  used, revoked or expires. If an administrator phone is lost, disconnect it
  and revoke its waiting links and codes under **Connect links** (WordPress or
  another administrator phone; the audit log's `deviceId` says which phone
  made each), or change the maker's password, which ends every link and code
  that account made.

### One-time codes

A one-time code (a typed code, or the QR square that carries it) is also a
credential: whoever enters it first connects as the participant or account it
was made for. Since plugin 0.1.230 the Mobile App page's one **Create one-time
code** names only the person and the device, and WordPress decides the kind
as for links (see Administrators' codes and links above); the page offers
other administrator accounts only to the Coordinator. An Android code carries 256 random bits. Since plugin 0.1.221 an
iPhone/iPad web-app code is 12 characters of Crockford base32 (60 random bits,
drawn with `random_int`), short enough to type, shown as `XXXX-XXXX-XXXX`;
codes made before then are 43 characters and still work until they expire.
Every code works once, and expires 24 hours after it is made; WordPress stores
only its HMAC and shows the code once, when it is made.

The HMAC is keyed with `CLM_TOKEN_KEY`, which is not in the database, so a
copy of the database alone cannot be used to guess a code offline. Wrong
guesses get the generic `invalid_pairing` and count against the pairing
allowance of 20 per 15 minutes per IPv4 address or IPv6 /64 (a web request
without a `Sec-Fetch-Site` header gets the old-browser 400 for every
well-formed code instead, and counts the same way), and a code
that is already used, revoked or expired never pairs. A full allowance still
lets a real code through (so a congregation behind one address is not locked
out), but for 12-character codes only within a second ceiling of 200 checks
per 15 minutes per source; past both, a short code is refused with HTTP 429
until slots age out, and one that pairs gives its slot back. So one source can
have at most 21,120 short codes checked a day. With 2^60 (about 1.15 × 10^18)
possible codes and a generous 1,000 web codes waiting at once (made in
WordPress or on a phone), the chance of hitting any of them is about
1.8 × 10^-11 per day per address (about 6.7 × 10^-9 over a year), and about
1.8 × 10^-6 per day for 100,000 addresses guessing together. A clash with a
stored code at creation is refused by the unique index and a new code is
drawn. Send it only to the person it is for, directly (for example by
WhatsApp or SMS), never to a group, a website or a QR service. The Mobile App
page lists the codes still waiting to be used, with who and which app each is
for, who made it and when it expires, but never the code. A code's maker, and
anyone who manages such codes now (a schedule administrator who sees
the participant's group, also for a publisher he may not connect himself; for an administrator phone, the Coordinator or the
person it is for), can revoke it there; revoking is audited
(`mobile.pairing.revoke`) without the code or the participant's name. If a code
went to the wrong person or may have been seen, revoke it. Each person may have
at most 50 waiting codes. Codes made in WordPress never appear on an
administrator phone's More > Connect phones; the iPhone/iPad codes made on a phone
are listed and revoked with the connect links instead (see Connect links).

### Personal inbox

Since plugin 0.1.224 WordPress keeps a short personal inbox for each
publisher: a notice when one of his assignments is given, moved or removed
(midweek parts, support duties, conducting a meeting for field service, public
talks here and talks away), and, for a group's overseer and assistant, a notice
naming a group member who sent or updated a field-service report and the
month, never the figures or remarks. Since plugin 0.1.240 it also tells an
applicant whether their auxiliary pioneer application was approved, and tells
the publishers linked to the Coordinator's, Secretary's and Service
Overseer's accounts that an application is waiting, naming the applicant and
the month. Since plugin 0.1.297 it also tells the people who can answer a
request that one arrived: that a publisher can't do a part (the publisher, the
part and its day) or that a group or a publisher asked for a territory card
(who asked, and the card if one was named). The congregation chooses who is
told, for each of the two kinds, under Settings > Email & Contacts > Request
notices; the choice can only leave people out. Each recipient is checked when
the request is saved, with the same capability and groups that let them open
it, so nobody learns of a request they could not read. The reason a publisher
gave, and the note on a territory request, are never in the notice, and no
audit event names the people told or what they were told. Since plugin 0.1.322
it also tells the publishers linked to the Coordinator's and the Secretary's
accounts that a notice for the notice board, or a change to one, waits for
their approval, naming who wrote it, and tells the author whether it was
approved; never the notice's title or text, whom it is for, or why it was not
approved. Since plugin 0.1.329 it also reminds the publishers linked to the accounts
that plan one of the four schedules that names still wait to be published in it: how
many, in which month and for which first date, never whose. It is deleted when the
month is published, if it was not read yet. Since plugin 0.1.336 it also asks a
family's primary contact, and whoever may send the family's reports, to look at
the family's emergency information, when the Coordinator or the Secretary asks
every family. It holds the message they wrote and nothing from the family's
details. Titles and
bodies are encrypted at rest; the queryable columns and retention are listed in
the table above. At most the newest 100 are served, and each is deleted 30 days
after it is created.

Only a device that holds `assignments:self` and is linked to the recipient
lists them, shows the badge, gets the inbox Web Push or polls for changes: a
participant connection for that publisher, or an administrator connection
whose WordPress user is linked to him. An administrator connection with only
the Group Overseer territory set has no publisher and no inbox; a Group
Overseer who uses one sees his report alerts in a participant connection for
himself. The notices are recorded either way.

Web Push for the inbox tells the Android app only that something is new. The web
app's alert can say in full what is the person's own: an assignment given, moved or
removed, a public witnessing shift booked, changed or cancelled, and how many names wait
in a schedule they plan (see Web Push above); for every other kind it says only the kind. Android's background check sends an inbox check token to the
unsigned `POST /inbox/version` and gets back only an opaque version. The token
is an HMAC of the device ID under `CLM_TOKEN_KEY`; the database keeps only a
keyed hash of it, so a database copy cannot be used to watch whether a
person's inbox changed. It stays the same until the device is disconnected,
when the hash is cleared, or until `CLM_TOKEN_KEY` is rotated, after which the
device's next signed inbox request stores and returns the new one.

## Public invitation forms

Emergency-family and visiting-speaker forms are the only logged-out surfaces
that accept or display object-specific personal information before connected-
device authentication. The participant web-app route is also logged out, but
its initial shell contains no participant or assignment data.
An invite uses 32 random bytes placed after the URL `#`; the server stores only
a purpose-separated HMAC. Self-hosted JavaScript exchanges the fragment over
HTTPS for a short-lived HttpOnly, Secure, SameSite=Strict, target-bound session
and a separate CSRF token, then removes the fragment.

The server ignores client-supplied target IDs and enforces the invite's stored
purpose, object, group, expiry, revocation, and use count under an InnoDB row
lock. Origin, media type, request size, field allowlists, per-session attempt
budgets, per-invite live-session caps, consent evidence, and replay state are
checked. The counters are invite/session bound rather than IP-wide, so one
person behind a shared proxy cannot lock out unrelated invitees. Pages are
`no-store`, `noindex`, framed by nobody, and load no analytics, remote fonts,
maps, geocoders, or CDN script. A public, unpassworded, same-origin HTTPS
Privacy Policy is a prerequisite: without it, overseers cannot issue new invitations and
existing public workflows return unavailable before accepting personal
information.

Files on the notice board (since plugin 0.1.306) are kept in the database, in
pieces in `clm_private_media_parts` (since plugin 0.1.330, schema 1.0.90; before,
in the private folder below, where a file from then is still read and deleted).
They need no folder, because some hosts, WordPress.com among them, show the
website no folder outside the public web folder. Only the Coordinator and the Secretary can add them to the board (until plugin 0.1.322 the
Service Overseer too). Since plugin 0.1.330 an elder can send files with a new
notice for approval; see [below](#notices-that-wait-for-approval). A file is a
PDF, JPEG, PNG or WebP of up to 8 MB whose own bytes say so, at most three and
11 MB for one notice, and is encrypted with `CLM_DATA_KEY` before it is stored,
its name too. What a picture says besides its image is blanked before that: the
place, the time, the phone, the person's notes, and the film that some phones
hide in a photo. Only its colours and which side of a photo is up stay. At most
256 MB and 150 files are kept, of which 96 MB and 60 files
may wait for approval. The ciphertext is written in
the same transaction as the notice. It is deleted as soon as somebody removes the
file, and 30 days after the notice ended or was turned off. Each download
checks that the person is among those the notice is for, and is answered
`private, no-store`. It is audited (`private_media.announcement_download`), also
when an open notice reads the file only to show it: since plugin 0.1.332 one row
in 24 hours for each file, account and network address, because the apps read a
picture again each time they start. A publisher's phone has no account and is not
named, so phones on the same network share one row. The text of a notice is not encrypted in the
database, also while it waits for approval, so anyone who can read the database
or a backup can read it: put what is confidential in a file, or leave it out.

Speaker media is optional. Supported content is bounded and encrypted in the
browser before upload. The server stores ciphertext with mode `0600` in
`CLM_PRIVATE_MEDIA_PATH`, which must be an absolute local POSIX path outside
every web root, owned by the effective PHP user with exact mode `0700`.
It is activated only when the associated public confirmation is submitted.
Only one pending upload may exist per talk across repeated sessions, and hard
per-talk plus site-wide live row/byte quotas bound storage abuse. Rejected,
cancelled, replaced, expired, and orphaned media is tombstoned and cleaned up.
After verified ciphertext removal, the matching metadata row is hard-deleted;
failed filesystem or conditional database deletion retains a retryable
tombstone for a later bounded job, moves that failure behind other eligible
rows, and emits a failure audit. File type controls reduce risk but do not
replace endpoint protection on a device that opens a downloaded file.

## Host baseline

Use a fresh, dedicated WordPress site rather than a mixed public marketing site.
WordPress Multisite is intentionally unsupported and activation fails closed.
At minimum:

1. Enforce TLS at the origin and proxy, set the canonical WordPress URLs to
   HTTPS, and redirect HTTP before WordPress. Do not issue invites until Site
   Health detects HTTPS correctly.
   If a trusted proxy terminates TLS, define `CLM_TRUSTED_PROXY_IPS` as an array
   of its exact IP addresses in `wp-config.php`. Only those immediate peers may
   assert an exact `X-Forwarded-Proto: https` value. The same exact allowlist
   controls whether mobile abuse buckets may use `X-Forwarded-For`; otherwise
   the immediate peer address is deliberately used. Forwarded headers from
   unlisted clients remain untrusted.
2. Use a supported WordPress release, PHP 8.3 or newer, and MySQL 8.0 or MariaDB
   10.11 or newer. All plugin tables must remain InnoDB. Site Health should
   report an `utf8mb4` connection and WordPress table collations; if it does
   not, take a verified backup and use a host-assisted, byte-preserving
   migration rather than a blind table conversion.
3. Define `CLM_DATA_KEY` and `CLM_TOKEN_KEY` as different random 32-byte values
   outside the database. Set `CLM_PRIVATE_MEDIA_PATH` outside `ABSPATH` and
   every web root if private media is enabled; the effective PHP user must own
   that local POSIX directory and its exact mode must be `0700`.
4. Set `DISALLOW_FILE_EDIT` to `true`; disable public registration, comments,
   XML-RPC, debug display, unused themes/plugins, analytics, and remote embeds.
   The plugin itself rejects Application Password authentication for effective
   overseer-console and access-management accounts; disable the feature site-wide
   as well when no other trusted workflow requires it.
5. Restrict administrator and hosting access, require MFA, patch promptly, scan
   dependencies and uploads, monitor authentication/audit events, and use a
   real system cron trigger.
6. Keep operator-created database copies and exports encrypted and
   physically/logically separate from the data key. The selected host remains
   inside the hosting trust boundary and may process both runtime secrets and
   managed backups. Back up the stable `clm_overseer_suite_site_uuid` option
   with the database because it is authenticated encryption context.
7. Test restore and decryption in a disposable environment. A backup that has
   not been restored is not evidence of recoverability.

Congregation Assistant makes no optional outbound provider call merely by
loading its public forms or ordinary administration screens. The selected host
necessarily processes requests, hosted content, and backups according to its
configuration and terms. Opening the authenticated territory-card editor asks
the configured tile provider for only the visible viewport. Choosing **Find
roads inside boundary** sends one bounding rectangle for each drawn boundary
section, not its vertices or participant records, to an authenticated WordPress endpoint, which
relays those rectangles to the configured Overpass provider without the browser's cookie,
nonce, or referrer. If the expanded lookup fails transiently, WordPress may
relay the same rectangles once more in a named-road-only fallback. Tile requests
expose the browser's ordinary network metadata and viewed area to the tile
provider; the road lookup exposes the hosting server's ordinary network metadata
and queried rectangles to the road provider.
Assigned-card views and PDFs use the saved
encrypted snapshot without contacting them. Enabling those mapping calls,
SMTP, an additional WAF/challenge, object storage, monitoring, malware
scanning, or off-site backups adds another processor/operator that must be
reviewed and named where required.

Copying a support-assignment message is a deliberate disclosure outside the
plugin. The preview is generated inside the authenticated WordPress site and
Congregation Assistant does not contact a messaging provider. Copying asks the user's
browser/device clipboard to hold the text; operating-system, browser, keyboard,
device-management, or clipboard-history/sync features may retain or synchronize
it. After an overseer pastes it, the site/date context, role labels, and
participant names are subject to the messaging provider, the selected chat
membership, participant devices/backups, and that provider's terms. Approve the
congregation chat, review its members, and share only the minimized generated
text.

The Android and iPhone/iPad administrator apps copy the same generated text.
The mobile schedule carries it only for a device paired with the
`support-roster:swap` scope whose WordPress user may manage the support roster
for every active group, which is the same gate as the WordPress preview. Other
devices, including participant devices, receive no copy text.

The Service Schedule copy workflow has the same clipboard and messaging
boundary. Its minimized output contains only the selected month, exact dates,
service-group labels, eligible assigned names, and `UNASSIGNED` warnings. It
does not include contact details, notes, appointment flags, ratings, or admin
links. Review the output and approved chat membership before sharing.

## Service schedule integrity

The service schedule exposes three stable workflow kinds whose labels and
enabled states are congregation-configurable: a weekly cart-group slot, a
weekly appointed group-lead slot, and a monthly first-week afternoon-lead slot.
The cart weekday is configurable. Appointed group leads are limited to active
elders or ministerial servants and must use a Monday-through-Friday date.
First-week afternoon leads are limited to active elders and a date from the 1st
through 7th. Disabling a workflow prevents new assignments but retains existing
history for review and clearing. Membership dates must cover the exact
assignment date. Candidate reads join only active, non-deleted groups,
exclude membership intervals that cannot overlap the requested month, and
return only participant ID, group ID, and display name. Stored assignments
remain available as history, but every read derives a `needsReview` flag from
the group's current state and the participant's current active, appointment,
assignment-date membership, and full-day availability state. Legacy and
encrypted away data are consulted internally but never enter the projection;
malformed availability fails closed. The console displays that warning and
prefixes the copy-ready line with `REVIEW REQUIRED` so stale assignments are
not shared as current without review.

Every write locks the active group, eligible participant where applicable, and
unique schedule slot in a stable order. The participant's group is derived
again from the locked server row rather than trusted from the browser. An
`expectedVersion` prevents lost updates, unique indexes enforce slot identity,
and the audit append occurs inside the same transaction. Participant moves,
participant deletion, and group deletion remain blocked while a service
schedule reference exists so schedule history cannot be silently orphaned.
Group deactivation preserves the historical row. A congregation-wide Service
Overseer may clear an exact versioned slot belonging to a live but inactive
group; the inactive group and slot are locked in canonical order and no new
assignment may be created in that group. Weekly reads extend only to the ISO
weeks overlapping the selected calendar month and visibly identify
adjacent-month dates; monthly-kind reads remain strictly inside the requested
calendar month.

In the midweek and support schedules the parts and duties of a group that is
retired or deactivated, and its rows in their saved versions, go to the active
group each person is in, inside the same transaction. Those of somebody who is
still in the deactivated group go to the first active group. Their months would
otherwise be refused as outside the active group scope.

## Schedules that are not published yet

Since plugin 0.1.329 (schema 1.0.89) the midweek schedule, the support roster, the
field service schedule and the public talks stay a draft until whoever plans them
publishes a month. A name that waits is marked in the row that holds it: `is_draft`
on `assignments`, `support_assignments`, `service_schedule_assignments` and
`watchtower_conductors`, and `draft_roles` (which roles, no names) on
`public_talks`. The table `schedule_publications` has one row for each schedule and
month: when it was published, the WordPress user ID of who published it, and for
which date and how many days ahead its planners were last reminded. It holds no
publisher and no name, and no other personal data. When a user is deleted the ID
stays, as in the audit log. A row is kept, because it says that a month may be
seen.

A name that waits is sent only to accounts that plan at least one of the four
schedules (`clm_manage_meeting_program`, `clm_manage_support_roster`,
`clm_manage_service_schedule` or `clm_manage_public_talks`) and to their
administrator devices, on which it is marked. The server leaves it out for
everybody else: from the schedule, a person's own parts and reminders, the Inbox,
Web Push and speaker e-mails. It does not depend on the app that asks. Three things
are the same as for any other name: whoever may record that a publisher leaves,
moves to another group or is deleted is told of a waiting duty in the way, meeting
analysis counts it, and a printed schedule shows it, with "Draft, not published
yet".

Publish needs the capability of that schedule in every active group, is checked
again under the access lock, and publishes only what was shown (`expectedToken`).
The audit log has `schedule_draft.publish` with the schedule, the month and the
number of names, and no name. The reminder that a draft waits says how many names
wait, and none of them.

`tests/ScheduleDraftsCensusTest.php` keeps a list of every file that reads one of
these tables, with the reason why it is safe. A new reader fails the tests until
it is in it.

## Public-talk hospitality

A publisher may offer, from the Android app or the participant web app, to
host a visiting speaker. The table `public_talk_hosts` keeps only the talk,
the publisher and when they offered: one host per talk. Other publishers see
only that hospitality is arranged; administrators who manage public talks see
the host's name (in WordPress and on their phones). An offer is deleted when
the host withdraws it, when the talk is cancelled or deleted or its speaker
changes, when the publisher is deleted, and 30 days after the talk.

Since plugin 0.1.192 a talk may name the groups whose publishers may offer
(`public_talks.hospitality_group_ids`, group ids only). Every device is told
those groups' labels, as the hall cleaning plan already names groups; no
publisher's name is added. The offer is checked against the publisher's own
group on the server.

## The Watchtower conductor

Since plugin 0.1.325 the table `watchtower_conductors` keeps who is the regular
conductor of the Watchtower study, from which day, and who conducts instead in a
single week: a publisher's identifier, a date and the time of the change. It keeps
no reason. Every phone that reads the schedule gets the conductor's name, as it
gets the chairman's, once it is published (see
[Schedules that are not published yet](#schedules-that-are-not-published-yet)). That a weekend still needs a conductor, and why (for example
that the regular one is away), goes only to accounts that manage public talks,
who see the same in the choice of a chairman. When a publisher is deleted, their
link is taken out of every row. Past weeks keep their conductor as past talks keep
their chairman. The audit log records that a conductor was chosen, not who.

## Away dates and "can't do this part" notices

A publisher may add their own away dates from the Android app. They are
stored in the same encrypted private payload, through the same validation,
as the away dates the secretary enters; a top-level list of hashes (of
each period's dates, meetings and note) marks which were added in the app.
The app shows the publisher their current and upcoming away dates. The
secretary's entries, including a copy of the same days or a period whose
note the secretary changed, come without their notes, and only the
publisher's own entries can be removed from the app. A period that covers a
part the publisher already holds is saved as well: the answer names those
parts to the publisher only, and the schedule is not changed by it. An app
that can't show them (before Android app 0.103.0, or a web page opened before
plugin 0.1.354) is refused instead, as before.
Audit events (`participant.away_self_add`, `participant.away_self_remove`)
name only the publisher, never the dates.

A publisher may also tell whoever schedules one of their parts that they
can't do it, more than two days before the part, with an optional reason
of up to 200 characters. The table `assignment_notices` keeps the
publisher, the part, its date and when the notice was sent, withdrawn or
handled; the reason is encrypted. Sending again after withdrawing reuses
the same notice and replaces its reason and time. Only those who schedule that kind of
part see the notices and reasons: in WordPress on the Overview page, and
on their phones above the schedule (where they are kept in the phone's
encrypted saved copy of the schedule until it is replaced). The
publisher's own phone is never sent the reason back. Since plugin 0.1.297
those of them the congregation chose also get an Inbox notice that names the
publisher, the part and its day, but not the reason (see Personal inbox). A
notice never
unassigns anyone. Notices and reasons are deleted 30 days after the part
by the daily cleanup, and when the publisher is deleted. Audit events
(`assignment_notice.send`, `.withdraw`, `.handled`) carry the kind of part
and its id, never the reason.

## Hall cleaning and gardening

The table `hall_duties` keeps, for each week and duty (cleaning or gardening),
only who does it, one of our groups (`group_id`) or another congregation that
uses the Kingdom Hall (`congregation_id`), and when it last changed. It holds
no person's name. The other congregations are listed under Settings & Privacy
(`hallCongregations`: up to four names, each with a stable ID); the list is
congregation names only, and it is not encrypted, like the rest of the
congregation profile. Every connected phone and web app may read the plan and
learns its own publisher's group, so the Overview can say when that group
cleans. Only the Coordinator (anyone who manages the support roster) and
publishers ticked as cleaning coordinators may change it, including the other
congregations' weeks until those congregations have their own sites; every
change is audited as `hall_duties.update`, the rotation helper as
`hall_duties.fill`, and removing a listed congregation as
`hall_duties.congregation_removed`. A phone or web app bound to a publisher
goes by that publisher's tick. An administrator phone without one, such as a
Group Overseer's territory-only phone, goes by its WordPress account's
publisher link, as the Hall Cleaning screen in WordPress does. Only the
Coordinator may tick or clear `participants.is_cleaning_coordinator`, and the
right stops when the publisher is inactive or has departed.

### The printable rota and the view-only link

The rota PDF and the view-only link are for congregations at the hall that
have no site of their own. Both show each week's dates and the name of the
congregation that cleans or gardens, our own groups' weeks as our
congregation's name. Neither shows a group name or anyone's name. Hall editors
make the PDF in WordPress or from their phones and web apps (audited as
`hall_duties.rota_pdf` and `mobile.hall_duties.rota_pdf`); it is built in
memory and never stored.

The view-only link, `https://<site>/clm/hall-rota/#k=<key>`, is an unsigned
capability URL: anyone who has it can read the next 26 weeks, and nothing
else. Only the Coordinator can turn it on, renew it (the old link stops
working at once) or turn it off (`hall_duties.view_link_on`, `_renewed`,
`_off`); it does not expire on its own. Cleaning coordinators can see and copy
it in Hall Cleaning. The key is 32 random bytes, kept encrypted in the
settings table (`hallRotaLink`, with the site's data key) and compared in
constant time. It follows "#", so browsers never send it to the server, its
access logs or another site's Referer header; the page posts it in a request
body to `POST /clm-mobile/v1/hall-rota`. The page and the answer are served
`no-store`, `noindex` and with no referrer, and the page loads no theme or
plugin scripts. Turn the link off, or renew it, when it may have reached
someone it should not.

## Notices that wait for approval

Since plugin 0.1.322 (schema 1.0.84) every elder can write for the notice
board, and the Coordinator or the Secretary approves it. Posting at once,
pinning, turning a notice off and the files of a notice that is up are for those
two alone. The Service
Overseer's notices wait like those of the other elders.

- **Who writes.** A publisher who is an active elder, on their own phone or web
  app or on an administrator device linked to them, and the Service Overseer,
  on an administrator device or in WordPress. WordPress reads this again on
  every request, so somebody who is no longer an elder sends nothing more.
  They can send a new notice, or a change to a notice they can read themselves.
  A notice that is not for them answers as if it did not exist.
- **Who can read it before it is approved.** Its author, and an account that is
  exactly the Coordinator or the Secretary, with that role's complete fixed
  profile. Not the other elders, not the Service Overseer when somebody else
  wrote it, and not a WordPress administrator without one of those two roles. It
  is kept in a table of its own, apart from the notices, so nothing that lists,
  counts or alerts about notices can show it or give away that it is there. The
  notice board of an app from before this version does not show it; the people
  told of it (see **Alerts** below) are told there too, as an "Update". A notice
  somebody wants to change keeps its old text until the change is approved.
- **What is stored.** Its title and text in plain text, as for a notice that is
  up, with the fields in the table above, and since plugin 0.1.328 (schema
  1.0.88) the reason when it was not approved, in plain text too. Anyone who can read the database or a
  backup can therefore read what waits, and what was declined, until it is
  deleted.
- **Its files.** Since plugin 0.1.330 a new notice can bring up to three files,
  checked, encrypted and stored as those of a notice are. The same people can
  open them, nobody else is told that they exist, and reading them is audited as
  for a notice that is up. An app from before cannot approve a notice whose file
  it did not show. Approving gives the files to the notice, and from then on its
  audience can open them. A change brings no file.
- **What the answer shows.** An approved notice is on the board under its
  author's name. For 30 days its author, the Coordinator and the Secretary see
  its title, the answer, when it was given and the display name of the account
  that gave it. Since plugin 0.1.328 the same people also see the text of one
  that was not approved, and the reason if one was written, so that its author
  can correct it and send it again. The reason is optional; for a change that
  came too late WordPress says that itself. They also see whether it was sent
  again. One that was taken back is not listed.
- **Alerts.** The Coordinator and the Secretary get an Inbox item that names who
  wrote it, and the author one with the answer; neither has the title or the
  text, whom it is for, or the reason: it only says that there is one to read. The
  push tells the Android app only that there is something new in the Inbox; on the web
  app it says "A notice waits for approval" or "Your notice", never who wrote it or the
  answer. Nobody else hears of a notice before it is approved.
- **On the devices.** The answers are `private, no-store`, and both apps hold
  them in memory only: they are not in the saved copy, in a database or in a
  backup, and go when the connection ends. A file is read when it is opened and,
  since plugin 0.1.332 and app 0.96.0, one of up to 2 MB also to show it where
  the notice stands, as for a notice that is up.
- **Deletion.** The daily job deletes it 30 days after it was approved, declined
  or taken back, and 90 days after it was sent when nobody answered, with its
  files. The files of one that was taken back go after one day: until then its
  author can send it again without uploading them. All of it
  goes with its author's publisher record. A notice that was approved stays up
  then, under the name it was posted with, but no longer says which publisher
  wrote it. As for the notices themselves, WordPress's export and erasure tools
  do not cover it.
- **Audit.** `announcement.propose`, `.withdraw`, `.approve` and `.decline`, with
  the identifier and never the words. When the audit entry cannot be written,
  nothing is saved.

## Meetings for field service

Since plugin 0.1.204 (schema 1.0.64), `field_service_meeting_arrangements`
keeps each group's weekly meeting for field service and
`field_service_meeting_occurrences` one row per changed or cancelled date and
per one-off meeting. Both are group-owned tables: a group with meetings cannot
be deleted, combining groups moves them to the group kept, and meetings of
retired or merged groups are never shown. The optional Zoom link and location
notes are encrypted (`field_service_meeting.details`) bound to the row id with
no group, so a group move never needs a rewrap. Accounts with
`clm_manage_field_service` read and change only their own active groups'
meetings, and a save is checked against both the stored and the requested
group; a change that removes or brings back another group's meeting as a side
effect needs that group too. To choose a conductor, every such account, a
Group Overseer included, receives the names, groups and appointments of all
the congregation's active elders and ministerial servants. Each publisher's
device receives only their own group's meetings, the whole congregation's and,
since plugin 0.1.312, those the publisher conducts in other groups while they
are not away, for the next 14 days (`GET /assignments`), Zoom link and location
notes included; once another brother conducts such a meeting, it is no longer
sent. A Group
Overseer's territory-only phone reads `canManageFieldServiceMeetings` from
`GET /field-service`. A publisher who conducts a stored meeting, past dates
included, cannot be hard-deleted. Retiring a weekly meeting or removing a
date from a phone rechecks the phone under the access lock. Audit events
carry ids, dates, statuses and whether a date's details changed, never the
Zoom link or notes. Since plugin 0.1.207 (schema 1.0.66) a meeting may be for
the whole congregation (`group_id` 0, managed only by accounts that hold every
active group) and `field_service_meeting_rotations` keeps the ordered brothers
who take turns to conduct a weekly meeting (ids only; no group). A brother in
any rotation cannot be hard-deleted. Every publisher's device also receives
the whole congregation's meetings for the next 14 days. Audit events record
only how many brothers take turns, never who. Since plugin 0.1.219 (schema
1.0.68) each meeting also stores its type and, for a repeating meeting,
whether it is weekly or monthly and which week of the month; none of these is
personal data. Since plugin 0.1.334 (schema 1.0.93)
`field_service_meeting_group_turns` keeps the groups that take turns on a
repeating Cart Witnessing meeting, in order (group ids only, no person); it is
a group-owned table too, so a listed group cannot be deleted. Such a meeting and
every date of it is changed only by an account that holds every active group,
checked against the meeting and not against the group a date shows; a Group
Overseer's account reads its dates with every group's name, the names of the
week's events included. A publisher's device receives only the dates their own
group goes. Audit events carry how many groups take turns and whether a skipped
date moved the turn on. Accounts with
`clm_manage_field_service` can export the coming meetings of one to three
months as a PDF, from the WordPress page and from an administrator phone
(existing `field-service:read` scope, the shared per-phone PDF allowance):
dates, times, groups, places and conductors' names for the account's own
groups and the whole congregation, never a date before today, and never a Zoom
link or location notes, which are not read for it. Each export is audited
(`field_service_meetings.schedule_pdf` from WordPress,
`mobile.field_service_meetings.schedule_pdf` from a phone) with the month, the
number of rows and the file size only.

## Public witnessing

Since plugin 0.1.308. [PUBLIC-WITNESSING.md](PUBLIC-WITNESSING.md) describes
the feature.

- **Who sees names.** On WordPress, whoever holds
  `clm_manage_service_schedule` sees who is booked on every shift, the
  approved publishers they can choose from, and (since plugin 0.1.318) the
  names and groups of the other publishers in the congregation, to approve
  one. On a phone, a publisher who is
  approved now sees the names of the others booked on each shift in their
  list: coming shifts, for everyone or for their own group, until the shift is
  over. Names only, never contact details or away dates. The page says so
  beside the button that books. `Public_Witnessing::visible_names()` is the
  one place that decides this, on the server.
- **Who gets in.** The approval is checked on every request, not only when the
  page opens. There is no new device scope.
- **Away dates.** The WordPress page shows that a booked person is away on the
  day, never the period or its reason. Since plugin 0.1.321 whoever holds
  `clm_manage_service_schedule` also sees in **Book someone** which approved
  publishers are away, or have left, on the day of the shift. The page is sent
  each approved publisher's away dates within the period shown and their leave
  date for this, never a reason.
- **Notes** are encrypted and shown to every approved publisher, which the
  page says beside each notes field. Do not write anything private in them.
- **Notices.** The Inbox item about a changed booking names the place, the day
  and the time; the late-cancellation item names the publisher too. Both are
  encrypted like every Inbox item, and an alert on Android has no content. Since plugin 0.1.329 the web
  app's alert gives the place, day and time of the person's own booking; for a late
  cancellation it says only that a place is free.
- **On the phone.** The page itself is kept in memory only. The publisher's
  own coming shifts (place, address, day and time, nobody's name) come with
  their assignments and are part of the same encrypted saved copy.
- **Audit.** Adding, changing, ending and cancelling, and each booking made or
  ended, are audited with identifiers and dates, never with names or notes. A
  approval given or taken back on that page is audited too
  (`public_witnessing.approval.give` and `.remove`). A
  booking's entry has the shift, `shiftDate` and `witnessingParticipantId`,
  the publisher's internal identifier. Only these entries use that key; the
  audit log still drops the publisher from the personal territory entries.
- **Requests from a person.** WordPress's export and erasure tools do not
  cover bookings. Include them in the manual, verified review of a publisher's
  access or deletion request.
- **Retention.** A booking is deleted 12 months after its shift by the daily
  clean-up, and with the publisher's record. Its audit entries are not deleted
  with it: they stay for the audit log's own period (`auditRetentionDays`: 365
  days unless changed, from 90 days up to 10 years), counted from the day the
  booking was made or ended.

## Shepherding calls

Since plugin 0.1.204 (schema 1.0.64), `shepherding_calls` keeps each call's
visit date (none for a Date TBD call, since 0.1.232), the primary publisher
visited, its status and its notes, `shepherding_call_households` (since
schema 1.0.70) every publisher the call visits, and
`shepherding_call_visitors` the visiting brothers. The notes are encrypted
(`shepherding.notes`) bound to the call id with no group; they are decrypted
only for an account holding `clm_manage_shepherding` (the Coordinator role,
with every active group) or, since 0.1.235, for the connected phone or web app
of a current active elder (active, in an active group and not left, through
his publisher connection or an administrator connection whose account is
linked to him), read fresh under the access lock for each request, and are
never written to the audit log. The Coordinator's and those elders' devices
receive the calls with their decrypted notes, and, to offer a tick for a
whole family, each publisher's Emergency family id and name. An elder's
device never receives a call that visits him or anyone in his Emergency family
(the family since 0.1.333), is not offered them as publishers to visit, and
cannot add or change such a call; only the
Coordinator deletes a call. An elder's add or change is audited with the
phone as `deviceId`, since a publisher connection has no WordPress user. A visiting
brother's device receives his own coming planned or postponed visits (date or
Date TBD, the publishers' names and the other visitors' names) and never the
notes; the publishers who are visited receive nothing, and are never accepted
as one of the visitors. A dated call can only be saved with a visit date from
a year before today to six months after it, the window every managing screen
lists. A call with no date can only be planned or postponed, so it is never
kept as a finished call with no date; such calls do not age out of the lists
and are deleted by hand like any other. No device scope was added:
phones reach the calls through `schedule:read` or `session:self` and the
server checks the capability or the elder; deleting from a phone rechecks the phone under the
access lock. A publisher who is visited or visits on a stored call cannot be
hard-deleted. The schema 1.0.64 upgrade writes an
explicit `clm_manage_shepherding` entry (on for Coordinators, off otherwise)
for every account that already stores Congregation Assistant permissions, so
existing accounts keep their exact profiles, sessions and phones; only the
Coordinators' entries are audited (`access.shepherding_capability_added`).

Since plugin 0.1.323 the people who can open the calls can also see when each
publisher was last visited (`GET /shepherding-calls/overview`), under the same
scopes and the same fresh check. It holds names, groups, the last visit's date
and whether a visit is planned, never notes or who went, and reaches back past
the year the calls list shows. For an elder who is not the Coordinator the
server leaves out him and his Emergency family and ignores every call that
visits any of them, so neither a date nor a planned visit tells him of one. Devices
keep it in memory only.

There a publisher who is due can be skipped for 12 months.
`shepherding_visit_skips` (schema 1.0.86) keeps one row for him: his identifier,
the last day, when it was made and, as for a call, the WordPress account that
made it (none for a publisher's phone), and never a reason.

- **Who.** The same people may skip and undo it, checked in the same way on
  every request, and only for a publisher the list shows them. They see until
  when he is skipped, not who did it. The publisher is told nothing.
- **Audit.** `shepherding.visit_skip` and `shepherding.visit_skip_undo`, with
  the row's own identifier and an elder's phone as `deviceId`; never the
  publisher or the date.
- **Requests from a person.** WordPress's export and erasure tools do not cover
  skips. Include them in the manual, verified review of a publisher's access or
  deletion request.
- **Retention.** A row is deleted when the skip is undone, by the daily
  clean-up once its last day is over, and with the publisher's record. It does
  not keep a publisher from being deleted.

## Privacy notice read records

Since plugin 0.1.239 (schema 1.0.71) the Secretary or Coordinator can write a
privacy notice in WordPress (Congregation Assistant > Privacy & Access > Privacy Notice) and
switch it on. Each connected Android app and iPhone/iPad web app then shows
the notice, with one button, to a person who has not yet confirmed reading
its current revision.

**It is a record that a notice was read. It is not consent.** Pressing the
button does not give permission for anything, and the congregation must not
rely on it as agreement or as a lawful basis. The responsible party still
decides and documents why each kind of information is processed. The screen
always offers Disconnect, so nobody has to press the button to leave.

- **Who manages it.** Accounts holding `clm_manage_group_members` with every
  active group: by default the Secretary and the Coordinator. No capability
  was added. The Secretary does not hold `clm_manage_security`, so the notice
  has its own screen and routes (`GET` and `PUT /clm/v1/privacy-notice`)
  instead of living in Settings & Privacy. Reading the screen needs the same
  capability and a current WordPress browser login; the list shows only the
  current publishers of the viewer's groups.
- **The notice.** One row of `wp_clm_settings` (`privacyNotice`): on or off,
  the plain text (up to 6000 characters), the button label (up to 40), and
  the revision. The text is kept as typed ("<", "&" and "%" are not removed
  or changed; the apps show it as plain text, never as HTML); only invisible
  marks, tabs and white space at either end are tidied. It is not encrypted; it is the congregation's own wording and
  holds nobody's personal details. The revision becomes 1 the first time a
  notice with text is saved and goes up only when "Ask everyone to read it
  again" is ticked, so a typo fix does not ask everyone again. Text written
  after the notice had been emptied counts as a new notice and also gets a
  new revision. A save from a page opened before someone else changed the
  revision is refused (409 `privacy_notice_out_of_date`). Every save
  is audited (`privacy_notice.update`, with the revision and on/off, never
  the text).
- **The record.** `wp_clm_privacy_notice_reads` keeps one row per person and
  revision, for all that person's devices: the publisher's ID, the revision,
  a SHA-256 hash of the notice text WordPress held for that revision at that
  moment, the UTC time, and the device's ID and platform. The device sends
  only the revision number. So when the text is corrected without "Ask
  everyone to read it again", a device that loaded the notice just before
  the correction still confirms the same revision, and its record carries
  the hash of the corrected text, not of the wording on that screen. Tick
  "Ask everyone to read it again" for anything more than a typo. It holds no free text, no name and no device
  label. Each new record is audited (`privacy_notice.read`, with the revision
  and device ID). Earlier revisions stay as history.
- **No new device scope.** Phones reach
  `POST /clm-mobile/v1/privacy-notice/acknowledgement` through `schedule:read`
  or `session:self`, as for `GET /me`. A device with no linked publisher is
  never asked and is refused (403 `participant_required`).
- **Older apps.** An app from before this feature ignores the notice and is
  not refused anything; the server does not block other requests until the
  button is pressed. Those people stay under "Not yet read".
- **People without a device.** Someone who does not use the app is never
  shown the notice and stays under "Not yet read". Give them the notice
  another way (for example on paper); the plugin does not record that.
- **Offline.** An app opened without a connection shows its saved copy and
  asks only when it next reaches the server.
- **Retention.** A person's records are deleted with their publisher record;
  they never block that deletion. Otherwise they are kept, including for
  earlier revisions and for people who have become inactive or left, until
  the responsible party removes them. Switching the notice off deletes
  nothing. Uninstalling the plugin drops the table. Decide and document how
  long the congregation needs this history.
- **Requests from a person.** WordPress's export and erasure tools do not
  cover these records. Include them in the manual, verified review of a
  publisher's access or deletion request.

## Pioneer hours

Since plugin 0.1.240 (schema 1.0.72) a regular pioneer can keep their hours
day by day in the Android app and the iPhone/iPad web app, to see how the
service year is going: one entry per day with the time in the ministry, the
credit time, the kind of approved assignment the credit time was for, and an
optional short note. The apps show the log as a calendar, as a month-by-month
table and as a list of credit hours by assignment; all three are drawn on the
device from the same entries.

**The log is private to the pioneer.** No administrator, group overseer or
WordPress screen reads it, and no export, statistic or report includes it.
Only the pioneer's own connected device reads and writes it.

- **Who has it.** A current publisher whose record says Regular pioneer,
  for the whole service year. Since plugin 0.1.269 also a current publisher
  who is not a pioneer, for the months they are approved to auxiliary
  pioneer (see "Auxiliary pioneers" below).
  From schema 1.0.86 also a special pioneer and a field missionary, with the
  same log but no goal. Nobody else: everyone else is told only that they are
  not eligible. The check is made on the server for every request, from the publisher's record and their approved
  applications.
- **Own entries only.** The routes (`GET /clm-mobile/v1/pioneer-hours`,
  `PUT` and `DELETE /clm-mobile/v1/pioneer-hours/{date}`, and since plugin
  0.1.269 `PUT /clm-mobile/v1/pioneer-hours/goal/{YYYY-MM}` and since plugin
  0.1.275 `POST /clm-mobile/v1/pioneer-hours/carry-forward`) take no publisher
  ID: they act on the publisher the device is connected for. "Report for
  someone else" and family reporting do not apply. An administrator device
  gets it only when its account is linked to a publisher who has the log
  (see "Who has it"), and then only that publisher's own log.
- **No new device scope.** The routes reuse `assignments:self`.
- **What is stored.** `wp_clm_pioneer_hours` keeps one row per pioneer and
  day: the publisher's ID, the day, the minutes and credit minutes, the kind
  of assignment when the day has credit time, the note and the times the
  entry was created and changed. The kind is one of six fixed choices (LDC,
  Bethel service, assembly or convention work, theocratic school, Hospital
  Liaison Committee, other approved assignment), never free text. The note
  (up to 190 characters) is encrypted for its row; the day, the minutes and
  the kind of assignment are clear so totals can be added up. A database
  administrator or someone holding a database copy can therefore read the
  days, the minutes and the kind of assignment, though no screen shows them.
  For a regular pioneer the server accepts at most 55 hours of credit time in
  one calendar month (409 `pioneer_hours_credit_limit`); a special pioneer and
  a field missionary have no such limit. Time in the ministry is not limited.
- **It does not feed anything.** The log never changes the monthly field
  service report, the publisher record (S-21), the statistics or the S-10.
  The pioneer still sends their monthly report as before.
- **Audit.** Each save and delete is audited (`pioneer_hours.save`,
  `pioneer_hours.delete`) with the publisher's ID only: no day, hours,
  assignment or note.
- **Retention.** Entries from before the previous service year (1 September
  to 31 August) are deleted by the daily job. All of a person's entries are
  deleted with their publisher record; they never block that deletion.
  Someone whose record no longer says regular pioneer, special pioneer or
  field missionary can no longer change their entries or see their credit
  time; the entries are not deleted at once and go by the same rule. A change
  between those three keeps the whole log readable and changeable. While their record says they are not a pioneer, an
  app from plugin 0.1.269 on still shows them the kept days that have time
  in the ministry, read-only, and lets them delete those days (see
  "Auxiliary pioneers" below). An older app shows them nothing.
  Uninstalling the plugin drops the tables.
- **Requests from a person.** WordPress's export and erasure tools do not
  cover these entries. The person can read all of them in their own app.
  Include them in the manual, verified review of a publisher's access or
  deletion request; reading them for that purpose needs database access.
- **Auxiliary pioneers (since plugin 0.1.269, schema 1.0.73).** A current
  publisher who is not a pioneer can keep the same log for the months they
  are approved to auxiliary pioneer: a month with an approved application,
  and, while "Continuous auxiliary pioneer" is ticked on their record, every
  month from the one that service began. They enter time in the ministry
  only (no credit time) and can choose a goal of 30 or 15 hours for each
  approved month.
  - **What is stored for them.** The days are rows of `wp_clm_pioneer_hours`
    as above, with no credit time. A chosen goal is a row of
    `wp_clm_pioneer_hours_goals`: the publisher's ID, the year, the month,
    the goal (15 or 30) and when it was set; nothing is encrypted there and
    no screen shows it. The month the continuous service began is kept on
    the publisher's own row (`continuous_auxiliary_since`), set when the
    tick is set and cleared when it is removed; someone already ticked by
    hand when 0.1.269 was installed got the month of that upgrade.
  - **A month that is no longer approved.** When an approved month stops
    being one (for example the continuous tick is removed), the hours the
    person logged for it are kept. They can still read that month in their
    own app and delete its days; they cannot add or change days there or
    change its goal. They keep access to Pioneer hours for as long as such a
    month, or an approved month, is inside the current and the previous
    service year.
  - **Credit time kept from regular pioneering** is never shown or changed
    in this mode: saving a day changes only the time in the ministry and the
    note, and deleting a day that also holds credit time clears those two
    and keeps the credit.
  - **Older apps.** An app from before 0.1.269 is told nothing about an
    auxiliary pioneer's log: `GET /me` names it under its own key
    (`pioneerHoursAuxiliary`) and the log is sent only to an app that asks
    for it (`auxiliary=1`).
  - **Audit and retention.** A goal change is audited as `pioneer_hours.goal`
    with the publisher's ID only: no month and no goal. Goals from before
    the previous service year are deleted by the same daily job, and all of
    a person's goals are deleted with their publisher record. Everything
    else in this section applies unchanged: the log is private to the
    person, feeds nothing, and is not covered by WordPress's export and
    erasure tools.

## Auxiliary pioneer applications

Since plugin 0.1.240 (schema 1.0.72) a publisher can send the application for
auxiliary pioneer service (S-205b) from the Android app or the iPhone/iPad
web app, and the Coordinator, the Secretary or the Service Overseer answers
it in the administrator apps or in WordPress.

- **Who applies.** A current, baptized publisher who is not a pioneer and is
  not already a continuous auxiliary pioneer, for themselves only, for next
  month, or for this month up to the 7th. The server decides this from the
  publisher's record. The applicant ticks the declaration ("I am of good
  moral standing and habits. I have made plans that will enable me to meet
  the hour requirement.") and may ask to serve continuously until further
  notice.
- **Who sees and answers.** Only an account with exactly one Congregation
  Assistant role, Coordinator, Secretary or Service Overseer, with that
  role's complete fixed profile; the role is read again on every request. No
  capability was added. They see the applicant's name and service group, the
  month, whether continuous service was asked for, when it was sent, and for
  60 days who answered and when. Nobody else sees the applications, who
  answered them, or one that was not approved: not group overseers, not
  other publishers, not plain WordPress administrators. The applicant sees
  only their own applications.
- **What others see of an approval.** One thing: the mark "approved
  auxiliary pioneer" on that month's field service row of that publisher.
  Everyone who can already read that row sees it, because the report form
  ticks **Auxiliary pioneer** from it: accounts with field-service access to
  the publisher's group in WordPress and on their administrator devices
  (a Group Overseer included), and the phone or web app of the overseer and
  assistant overseer named on the group. The publisher, and anyone allowed
  to send their report, see the same mark on that month in their own report
  form. So a group overseer does learn that a month was approved; he does
  not learn when it was applied for, who approved it, or whether continuous
  service was asked for.
- **Nobody answers their own application.** An approver whose account is
  linked to the applicant's publisher record is refused (403
  `auxiliary_pioneer_own_application`) and sees the application marked as
  their own without buttons; one of the other two roles answers it.
- **Approval reads the record again.** An applicant who is no longer a
  current publisher, is not baptized or is now a pioneer cannot be approved
  (409 `auxiliary_pioneer_not_eligible`), and neither can a month that is
  over (409 `auxiliary_pioneer_month_passed`). "Not approved" stays possible.
- **A limit on repeats.** A person can apply for the same month three times
  in all, withdrawn and declined ones included (then 409
  `auxiliary_pioneer_too_many`), so the approvers' inboxes cannot be filled
  by applying and withdrawing over and over.
- **No new device scope.** Publishers use `assignments:self`; approvers use
  `schedule:read` on an administrator device plus the role check.
- **What is stored.** `wp_clm_auxiliary_pioneer_applications` keeps one row
  per application: the publisher's ID, the month and year, whether continuous
  service was asked for, the status, the times it was sent and answered,
  the WordPress user ID of whoever answered, and the time the wish to serve
  continuously was dealt with. No free text is stored, and the declaration
  is not stored as text: a row exists only when it was ticked.
- **What approval changes.** An approved month is ticked as Auxiliary pioneer
  when that month's report is filled in; no report is created. The mark that
  does this is visible as described under "What others see of an approval".
  When continuous service was asked for, "Continuous auxiliary pioneer" (the
  same field the Secretary can change in WordPress) is ticked on the
  publisher's record only once the approved month has begun: at approval
  when that month is the current one, otherwise by the daily job on the
  first day of that month, and only if the record allows it then (a current,
  baptized publisher who is not a pioneer). It is not ticked earlier because
  the tick is per person, not per month, and would tick "Auxiliary pioneer"
  on earlier months' unsent reports.
- **Unanswered applications.** An application nobody answered is closed by
  the daily job, as withdrawn, once its month is over. Nobody is told. From
  the first day of the next month it no longer shows as waiting.
- **Inbox.** The applicant is told the answer, and approvers whose account
  is linked to a publisher are told that an application is waiting. These
  inbox items name the applicant and the month, are encrypted like every
  inbox item, and are deleted after 30 days.
- **Audit.** Sending, withdrawing, approving, declining and the daily job's
  closing of an unanswered one are audited (`auxiliary_pioneer.apply`,
  `.withdraw`, `.approve`, `.decline`, `.lapse`) with the application's ID,
  the month and the year, never a name. A tick set on the record, at
  approval or by the daily job, is audited as `participant.update`.
- **Retention.** An application is deleted by the daily job two years after
  it was answered, withdrawn or closed as unanswered (the fallback for one
  still open: two years after it was sent). All of a person's applications
  are deleted with their publisher
  record; they never block that deletion. Decide whether the congregation
  also keeps the paper form, and for how long.
- **Requests from a person.** WordPress's export and erasure tools do not
  cover these rows. Include them in the manual, verified review of a
  publisher's access or deletion request.

## Territory servants

Since plugin 0.1.184 `participants.is_territory_servant` marks a publisher as
a territory servant. Only an account that manages territories through its own
role (the Coordinator or the Service Overseer) with every active group may
tick or clear it; a territory servant cannot choose others, and anyone else
who edits the publisher may only send the stored value back (403). It is not
changed in bulk edits or from phones. The Service Overseer, who cannot edit
publishers, ticks it from the Participants list through
`PUT /clm/v1/participants/{id}/territory-servant` (exactly
`{"isTerritoryServant": bool}`), which needs the WordPress browser login and
checks the right again under the access lock before it locks the publisher's
row and writes only the tick. The right stops when the box is
cleared, the publisher becomes inactive or passes their last day in the
congregation, or their group closes, on the next request, without anyone
disconnecting their phone.

A territory servant, with or without a WordPress account, uses the territory
tools on their Android phone or in the iPhone/iPad web app
(`/clm-mobile/v1/territory-servant`, existing scopes, see `MOBILE-API.md`).
The Coordinator's and Service Overseer's administrator phones get the same
tools, and so does a WordPress login linked to a ticked publisher. The tools
show the whole congregation: every active card with its locality, type, responsible
group, allocation dates and S-12 picture; who holds each card (a group, the
circuit overseer's name, or an overseer's name) and since when; the card
requests with their notes; and the S-13 PDF, which names every holder for the
service year. They let the servant give a card out to its group or the
circuit overseer, mark any card returned, approve or decline requests. Editing
territories, maps, boundaries, allocations, road progress, history and giving
a card to a named overseer stay in WordPress. Private territory notes,
geometry and do-not-call data are never sent.

Every read and write from these tools is audited (`mobile.territory_servant.*`,
`mobile.territory_record.pdf`, `territory.assignment.create`,
`territory.assignment.return`, `territory.request.approve`,
`territory.request.decline`). A publisher's device has no WordPress account,
so its events have no actor and carry the device ID (`deviceId`, an
allowlisted audit field) instead; a request it answers has no `resolved_by`.
A give-out, return, approval or decline from a device is written in the same
transaction as its audit event, so it is undone if the event cannot be saved.
The tick is checked again on every request, and again under the access lock
before every write.

Every tick or untick is audited as `participant.territory_servant_changed`
(`assigned`), in the same transaction as the write, whether or not the
publisher has a WordPress login. For a publisher with a linked WordPress
account that does not manage territories through its role, when the change
alters that account's territory management, the same transaction also
disconnects the account's administrator phones and pairing links
(`access.territory_servant_changed`); a failure there undoes the tick. A
publisher edit that makes the publisher inactive, gives a last day, or moves
them does the same when it ends that account's territory management. The
account's browser sessions are closed after the change is saved. The upgrade
to schema 1.0.61 ticked a publisher only for a Territory Servant duty that
was in force (exactly one plugin role, every active group, an active link to
that publisher) and audits each tick as
`participant.territory_servant_migrated`.

## When a publisher moves away

"Mark departed" on the Participants list opens a checklist for the chosen last
day (`GET /clm/v1/participants/{id}/departure-readiness?leaveDate=`, which needs
`clm_manage_group_members` in the publisher's group). It only reads.

- Duties to reassign first refuse the departure, here and again when it is
  saved: group overseer or assistant, and after the last day midweek parts, the
  support roster, the service schedule, public talks (speaker, chairman,
  Watchtower reader) and hosting a visiting speaker. If one of these cannot be
  read, the button stays off and the window offers "Try again".
- Reminders never refuse it: the Watchtower conductor, talks at other
  congregations, conductors and turns of
  field service meetings, the ticks Cleaning coordinator and Territory servant,
  public witnessing bookings, territory cards (also those given to his
  WordPress login as an overseer), open shepherding visits,
  reporting for others, the emergency family record, a WordPress login and
  connected phones. These meetings show by themselves that a conductor is
  needed, often only another overseer may change them, and a publisher who has
  already moved must always be recordable. A reminder that cannot be read says
  "This could not be checked", never that nothing was found.

A reminder is read only for an account that may open its subject: territory
cards need `clm_manage_territories`, shepherding visits
`clm_manage_shepherding`,
emergency records `clm_view_emergency`, WordPress logins `clm_manage_access`,
and reporting for others the rights of the S-21. The window names what was left
out for that reason. Recording the departure disconnects the phones and removes
later public witnessing bookings; the territory servant is told about open
cards held as a publisher. A WordPress login keeps working until its access is removed.

## Group overseers' reports on publisher connections

Since plugin 0.1.226 (Android app 0.63.0; the iPhone/iPad web app ships with
the plugin) the publisher named as a group's overseer or assistant overseer on
the group record sees that group's field-service reports on his ordinary
publisher (participant) connection. No WordPress account and no new device
scope is involved: the field-service routes also accept `assignments:self`,
which every publisher connection already holds, and the server decides on
every request whether the device's publisher leads a group now. He must be
named overseer or assistant of a group that is active, not deleted and not
merged, and must himself be active, not past his last day in the congregation
(site time zone), still in that group, and still an elder or a ministerial
servant. Removing him as overseer, moving him, ending his appointment, a last
day, or closing or merging the group stops the access on the next request,
without anyone disconnecting his phone. A database error reading leadership
refuses the request with a 500 (fail closed), `GET /me` included, rather than
a 403 or a `GET /me` without his group, so the apps keep what he typed and
offer to try again instead of treating it as lost leadership.

What he gets is the group's month as the Secretary sees it (names, figures and
remarks of the group's publishers) for any month, its printable PDF, and the
right to fill in a report only for a publisher with none saved, and only for
last month or this month in the site time zone, the months a publisher's own
app may send (another month is 409 `report_month_closed`). Saved reports are
read-only for him and he cannot clear one (409 `report_already_sent`);
publishers outside his group are refused (403 `group_leader_outside_group`).
His fill-in is recorded as sent by him: for another publisher's report, that
publisher's own app shows it as sent by someone else and WordPress as sent for
the publisher (his own report reads as sent by him), and the group's
other leader gets a report alert that names him (his own report, or one he
may send from his own app, reads as an ordinary report sent). A fill-in
carries no remarks: the server refuses any (400 `remarks_not_allowed`), and he
tells the secretary anything directly. On his own row, and on the rows of the
people he may report for from his own app, remarks follow `GET /reports`'
rule: only those sent from an app, never notes the secretary recorded, in the
list and in the PDF. The group's directory,
emergency information, attendance changes (unless he is an elder, a hall
attendant or a sound operator), meetings for field service and territory cards
are not part of this. Existing WordPress Group Overseer
accounts and their territory-only phones are unchanged.

Every read, PDF and fill-in is audited as the Field service screen's are
(`field_service.list_sensitive`, `mobile.field_service.report_pdf`,
`field_service.write`, `field_service.batch_write`). The device has no
WordPress account, so these events have no actor and carry `deviceId` and
`leaderRole` (`overseer` or `assistant`, allowlisted audit fields). A fill-in
reads the device and the leadership again under the access lock that a change
of leadership also takes, and the batch is written in one transaction with its
audit events. Because naming a leader grants this access, naming, changing or
removing a group's overseer or assistant (on the Groups screen or through the
Group Builder) writes a `participant.group_leader_changed` event for each
publisher who gained or lost the role, with the publisher as the object,
`assigned` true or false and `leaderRole`, in the same transaction as the
change. Access that starts or stops for another reason, with the named leaders
unchanged, has no event of its own: deactivating or reactivating a group is
audited only as `group.update`, merging, retiring or deleting it only as
`group.combine`, `group.deactivate` or `group.delete`, and a leader who stops or starts again being active, an elder or
a ministerial servant only as the `participant.update` of his record.

Risks to weigh: the access needs no password or MFA, so whoever holds the
leader's paired phone or browser sees the group's reports; naming a group
overseer is in effect granting that access. Pair a group overseer's
connection only with his own personally controlled device, prefer the Android
app (it shows the group's reports only while the phone has a secure screen
lock), and revoke the connection under Mobile App when the device is lost or
he stops leading. Neither client saves the group's reports offline.

## Public-talk reminder email

Visiting speakers are entered by hand in WordPress or on an administrator
phone and are never emailed: reminders go only to local speakers, and speaker
invitation links are switched off (`clm_overseer_speaker_invites_enabled`,
false by default), so no invitation is issued and links sent earlier no longer
open the confirmation form. Confirmations received before the switch stay
viewable in WordPress.

Reminder delivery is off by default and requires an explicit security-overseer
setting. Once enabled, it remains paused unless WP Mail SMTP reports a complete,
non-default primary mailer and its Do Not Send option is clear. Congregation
Assistant then calls only the standard WordPress `wp_mail()` function, leaving
the From identity, credentials, mailer, routing, and provider configuration to
WP Mail SMTP. This avoids a second SMTP secret store and prevents WP Mail SMTP's
own default-mailer fallback. This guarantee assumes the required dedicated,
minimal WordPress site:
another active mail plugin or trusted-code hook could replace the transport, so
remove conflicting mail plugins and resolve WP Mail SMTP conflict warnings.

Only invited or confirmed talks are eligible; a merely planned record cannot
trigger mail, and neither can a talk whose speaker is not published yet. The subject is the neutral text “Schedule reminder.” The plain-text
body contains only the congregation name (the **Congregation name** in
Congregation Assistant's settings, or the WordPress site title when that is
empty), scheduled talk date, and coordinator-contact instruction. It contains
no private notes, confirmation credential, or
invitation link. The recipient address and that minimal content still leave
WordPress when a remote SMTP/API provider is used; record that provider and its
retention/subprocessor terms in the privacy review.

Congregation Assistant's own message log stores talk ID, reminder kind,
attempt/state timestamps, and one of a few fixed failure codes. It never copies
provider error text into the Congregation Assistant database because such text
can include recipient addresses, server details, or credentials. If WP Mail
SMTP logging is enabled, keep content/body logging off where possible, restrict
access, and set the shortest approved retention. WP Mail SMTP logs cover all
WordPress mail, not only Congregation Assistant reminders; never grant that
global log access merely because an account has a Congregation Assistant role.
A successful
`wp_mail()` result confirms only that WordPress handed the
message to its configured mail transport or queue, not inbox delivery. Complete
the Email Test and provider-side verification described in
[`EMAIL-DELIVERY.md`](EMAIL-DELIVERY.md) before production.

Enabling and disabling the global reminder switch requires a current
cookie-authenticated WordPress browser session, REST nonce, security
capability, and authoritative group scope, and produces a dedicated
privacy-safe audit event. An unusable or undecryptable speaker address is
claimed as a failed attempt with only the fixed `talk_email_unavailable` code;
no address or provider error text enters Congregation Assistant's message or
audit logs.

## Weekly support-assignment email and copy workflow

Weekly support email is independently off by default. A Coordinator must
select an eligible WordPress user, the included configured role sections, and
a site-local send hour. Enabling it requires the same current
browser session, nonce, capability, and authoritative group-scope checks. On
every run the plugin resolves the account's current email address and rechecks
console access, Support Roster capability, and authoritative scope for every
active group. Revocation, deletion, an invalid address, a missing group scope,
or incomplete SMTP configuration stops delivery.

Personal data in the plain-text message is limited to the congregation name
(from settings, or the WordPress site title when none is set), meeting
dates, configured support role labels, assigned participant names, and visible
`UNASSIGNED` warnings. It excludes contact details, group IDs, gender,
recommendation/approval fields, away periods, private notes, admin URLs, and
security procedures. An event that cancels both meetings of the week suppresses
automated delivery; with only one cancelled, the message has only the duties of
the meeting that is held. An authorized overseer may still review the current
roster manually.

The hourly job permits a same-day catch-up after the selected hour and bounded
retries of explicit failures, but never backfills on a later date. Selectable
hours are limited to 00:00–23:00 site time. A
unique meeting-week ID plus resolved-date claim permits deliberate date edits
without allowing configuration or recipient changes to resend the same accepted
or ambiguous occurrence. Stale `sending` claims become
terminal `manual_review`. The notification log contains no body, names, email
address, or provider-controlled error text and is purged on the configured
mail-metadata retention schedule, whose starting default is 90 days.

## Retention and safe exports

Approve concrete retention periods; do not use "forever" as an unexamined
default. The plugin automatically cleans short-lived sessions, disabled,
consumed, or expired invite metadata, orphan media, and audit metadata
according to their implemented jobs/settings. Source-free workbook import
metadata is deleted after the configured 1-to-365-day period. A notice on the
notice board shows for 7 to 365 days, or until somebody turns it off, and is
deleted with its files 30 days after it ends or is turned off. A file somebody
removes from a notice is deleted by the next clean-up. What an elder sent for
approval (since plugin 0.1.322) is deleted 30 days after it was approved,
declined or taken back, 90 days after it was sent when nobody answered, and
with its author's publisher record. "Can't do this part" notices and their
reasons are deleted 30 days after the part. Personal inbox items are deleted 30
days after they are created (by the daily job), and at once when the recipient
or the publisher a report alert or a request names is deleted. An unread notice
about a request is deleted as soon as the request is answered or withdrawn.
Privacy notice read records (since plugin 0.1.239) are not cleaned
automatically: they are deleted with the publisher's record, and otherwise
kept until the responsible party removes them.
A regular pioneer's own hours (since plugin 0.1.240) are deleted once their
day is before the previous service year, and with the publisher's record.
An auxiliary pioneer's own hours (since plugin 0.1.269) go by the same rule,
and the goal they chose for a month is deleted once that month is before the
previous service year, and with the publisher's record.
Auxiliary pioneer applications (since plugin 0.1.240) are deleted two years
after they were answered or withdrawn (one nobody answered is closed as
withdrawn by the daily job once its month is over), and with the publisher's
record. The same daily job ticks "Continuous auxiliary pioneer" for an
approved application that asked for it, on the first day of the approved
month.
Each recurring maintenance task is isolated from the others, records only a
fixed privacy-safe health code, and is surfaced through Site Health when it
fails or stops running. `participantRetentionDays` is currently a policy review target,
not an automatic eraser: participant, report, emergency, talk, service-schedule, and assignment
history requires a verified manual review because identity, relationships,
organizational obligations, and legal holds cannot be inferred safely. Source
EPUB files are deleted immediately after parsing; PDF workbook imports are
rejected. Document schedules for
the live database, copied exports, provider data, frozen legacy systems, and
backup-erasure windows.

An emergency record manually entered by an overseer is stamped
`source=overseer_entry` and stores no invented data-subject consent evidence.
Only the invite form can produce `source=public_form` consent version, notice
hash, name, acceptance, and timestamp evidence. Since plugin 0.1.213 the
family's primary contact (or a member ticked to report for the family) can
also view and edit the family's own record on their paired phone (the
Android app, or the iPhone/iPad participant web app, which use the same signed
mobile API; `GET`/`PUT /self-emergency-info`). Such a save is stamped
`source=publisher_app`; it never creates consent evidence, but keeps the
public-form consent evidence already on the record (columns and encrypted
copy), so a later correction invitation can still replace it. Other family
members see only whether a record exists, a publisher in no family cannot
create one from a phone, a save must name the version it read (stale writes
are refused), and every read and write is audited without content. The
console's manual editor refuses any record that carries consent evidence and
may still update a phone record without it. The console labels the three
provenances separately ("Public invitation form", "Manual overseer entry",
"Publisher (app)").

Since plugin 0.1.336 the Coordinator or the Secretary can ask every family to look
at its emergency information (**Emergency** in WordPress). A person who may
change it on their phone can save it or say that it is still right. Confirming changes only
the time on the record, reads and sends no details, and is audited without content
(`mobile.emergency.self_confirm`); it is no new consent. WordPress shows, for each
family in the account's groups, whether it answered, when, and what is next:
the app of a named contact, the secure link, or an overseer. A family whose
members have all left is left out. For that it reads
the time and the source of a record, never the details in it. The request itself (on
or off, the message, when it was asked) is one row in the settings, and each
change is audited as `emergency_info_request.update`, without the message.

Browser exports are generated only for a current cookie-authenticated WordPress
browser session after capability, group-scope, and nonce checks. If site-level
MFA is configured, WordPress or its identity provider applies it while
establishing the session; the plugin does not request a second password.
Responses are private/no-store and never enter the Media
Library. Spreadsheet cells that could become formulas are neutralized. An
export is decrypted data: save it only to approved encrypted storage, share it
with named recipients through an approved channel, and delete it promptly.

WP-CLI migration and CSV export must run from a trusted shell account. Configure
one non-web-served, effective-user-owned `CLM_PRIVATE_MIGRATION_DIR` with mode
`0700`; frozen SQLite sources and generated CSVs must be owner-only direct
children. The commands reject unsafe owners, modes, links, ancestors, and known
WordPress/document roots, but the hosting operator must also ensure that no
unseen web-server alias, CDN, file browser, or sharing service maps the directory.
Never put secrets in command arguments or terminal history.

## Key loss, rotation, and incident response

Losing `CLM_DATA_KEY` or the site UUID makes encrypted records and media
unrecoverable. Replacing either value silently is prohibited. Losing
`CLM_TOKEN_KEY` invalidates verification of existing invite/session material
and any incomplete participant-group migration checkpoint; rotate it only with
a planned revocation and reissue. If it is lost or changed during a staged
migration, restore the escrowed original key. If that is impossible, recover an
appropriate verified pre-stage site backup, or perform the documented
destructive purge/reinstall procedure only after its data-loss impact is
explicitly approved; there is no in-place checkpoint reset. Persistent media
storage namespaces and fingerprints use separate `CLM_DATA_KEY` subkeys, so
routine token-key rotation does not move or invalidate retained media.

A data-key rotation requires an offline/maintenance migration that keeps the old
key available, decrypts each envelope with its original authenticated context,
reencrypts with a new key ID, verifies counts and representative records, and
only then retires the old key. Merely changing the constant will lock records.
Territory road-progress identifiers are intentionally keyed by `CLM_DATA_KEY`,
so an open allocation will show its saved S-12 source as changed after that
verified re-encryption. Use the allocation's source-refresh action before
completion. The server translates Worked and Partially worked marks only when
the old and new roads have the exact same OSM way ID, name, and point sequence
(either direction), pairing exact duplicates by source occurrence. Any actual
road-name, reference, or geometry change remains blocked from silently carrying
progress forward. Do not rewrite progress identifiers by hand during rotation.

### Reading the Audit Log

The Audit Log screen shows each entry in plain words: the time, the person, what
happened, the group and the result. The time is the reader's local time, with
the recorded UTC time under it. The recorded action code, such as
`attendance.save`, stands under the event.

* The words come from `includes/Audit_Labels.php`. A new audited action needs a
  label there; `tests/AuditLabelsTest.php` fails without one. An action that
  belongs to no other category is in "System".
* The search looks in what the page shows and in the recorded codes: person,
  event, category, group and result. Every word typed has to be found, capitals
  and accents make no difference, and at most 100 characters are accepted. The
  typed words are compared in PHP and never put into a database query, because
  WordPress refuses a query with an accented letter on these tables.
* The date filter counts days in the site's time zone, including today.
* The count stops at 10,000 ("10,000+"); older entries can still be paged to.
* A failed database read is an error with "Try again", never an empty log.
* Someone with `clm_view_audit` sees the entries of their own groups and their
  own entries without a group. Only with `clm_manage_access` as well do they see
  the whole log. Search and filters never widen this.

### Internal error records

When the plugin hits an unexpected internal error, people see only "The
request could not be completed." The plugin also writes one line to the PHP
error log, `Congregation Assistant internal error: stage=<stage>
source=<source>`, and adds a `system.internal_error` row to the Audit Log
screen at most every ten minutes per kind of error. The stage says where it
failed, such as `authenticated_rest`. The source names the error's class, plus a
cause category for a failed database write: `wpdb_refused` when WordPress
refused the query, or `mysql_<number>` for a MySQL error. Both are reduced to
short codes. Messages, request data, names, and database error text (which can
quote row data) are never recorded, a value that is not a plain code is
replaced by `unrecognized`, and any run of five or more digits becomes `N`.
On WordPress.com the PHP error log can be read over SSH; it follows the host's
retention, and the audit row follows the audit retention setting.

For a suspected incident:

1. Preserve relevant logs and timestamps without copying decrypted payloads.
2. Revoke affected WordPress sessions, mobile devices, application passwords,
   invites, and hosting credentials; isolate the site if code or key access is
   suspected.
3. Determine whether the attacker obtained the database, `CLM_DATA_KEY`,
   `CLM_TOKEN_KEY`, media ciphertext, queryable fields, exports, or the live PHP
   runtime. Those cases have materially different impact.
4. Engage the responsible information/security officer, hosting provider, and
   any legally required notification process.
5. Patch/rebuild from known-good code, rotate exposed secrets with a verified
   migration, restore if needed, and record the decision and remaining backup
   erasure dates.

## Destructive uninstall

Deactivation and normal uninstall preserve data. Purge is allowed only when the
database option `clm_overseer_suite_purge_on_uninstall` is deliberately set and
the server configuration also defines the boolean constant:

```php
define('CLM_ALLOW_DATA_PURGE', true);
```

Arm both controls only for the short uninstall window, after a verified
encrypted backup and key escrow. Removing plugin tables does not erase copied
exports, mail-provider data, proxy logs, browser caches, old backups, or frozen
legacy systems; retire those separately under the approved schedule.
Multisite/network purge is refused. If any single-site table drop fails, the
site UUID, options, and capabilities remain in place so the partial purge can
be investigated and retried without silently stranding encrypted tables. The
same named media mutex used by uploads and cleanup is held continuously across
the private-directory purge and every plugin-table drop. An active upload or
unavailable mutex therefore aborts the destructive uninstall instead of
allowing ciphertext to appear after its metadata table has been removed.

## Maintenance Task Cards

- **Appointment and live checks:** `maintenanceContacts` (up to one Kingdom Hall Contact and one optional Assistant) is encrypted at rest (`maintenance.contacts`) and editable only by an exact congregation-wide Coordinator or Secretary covering every active group. Access is verified live against active status, active group, and leave date.
- **Encrypted fields and files:** Assignment instructions (`maintenance.instructions_note`), completion repair notes (`maintenance.repair_notes`), and helper request notes (`maintenance.request_note`) are encrypted with distinct AEAD contexts bound to each row ID. Optional original PDFs (up to 4 MB each) are encrypted under `CLM_PRIVATE_MEDIA_PATH` via `Private_Media` (`owner_type = 'maintenance_card'`).
- **Publisher name minimization:** Only managers and live-checked Elders / Ministerial Servants who are the main assignee receive name-only publisher candidates (`{ participantId, displayName }`). All other publishers receive HTTP `403` on `/maintenance/candidates` and on `requestedParticipantIds` and submit a plain-text note instead. Names somebody asked for are shown only to that publisher and to managers.
- **Retention and deletion:** Completed, recorded and cancelled assignments (and their helper requests) are deleted 18 months after their last change by the daily job (`Jobs::run_daily()`). Deleting a publisher removes them from `maintenanceContacts`, helper lists, checklist ticks and helper requests, cancels the task cards they had not finished, and anonymizes historical references; if that fails, the publisher is not deleted.

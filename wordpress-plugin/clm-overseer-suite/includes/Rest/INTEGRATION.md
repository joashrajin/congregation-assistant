# Authenticated domain/REST integration

The plugin bootstrap loads `includes/Rest/Routes.php` and calls:

```php
\CLM\OverseerSuite\Rest\Routes::register();
```

`Routes::register()` registers the `clm/v1` endpoints on `rest_api_init`, and
the plugin autoloader loads the authenticated domain classes on demand. The bootstrap also
loads/registers `Public_Forms` and the session-hardening services. Emergency
record reveals, deletion-request reveals, and visiting-speaker confirmation
reveals use the same cookie-authenticated WordPress session, REST nonce, exact
capability, and authoritative group-scope checks as the rest of the overseer
API.

The separate `Rest\Mobile_Routes` service registers administrator-managed
pairing under `clm/v1` and a device-bound API under `clm-mobile/v1` for
minimized schedules, self assignments, narrowly scoped schedule changes, and
read-only territory cards. Its P-256 signing, token rotation, replay
protection, scopes, and minimized response contract are specified in
[`docs/MOBILE-API.md`](../../docs/MOBILE-API.md). Mobile bearer credentials are
accepted only by that isolated namespace and cannot authenticate other
WordPress or plugin routes.

## Fixed access-role contract

The protected access-management routes use one server-authoritative role
profile per active account:

| Role slug | Included Congregation Assistant access | Required scope |
| --- | --- | --- |
| `clm_coordinator` | Every active plugin capability, including access, security, audit, exports, emergency records, schedules, support, public talks, territories, groups, and field service | Every active group |
| `clm_service_overseer` | Group rosters, field service, territories, and Service Schedule | Every active group |
| `clm_secretary` | Group and participant maintenance, field service, and Meeting Schedule | Every active group |
| `clm_group_overseer` | Group rosters, field service, and a read-only view of direct open territory assignments plus open group allocations in explicitly selected groups | One or more explicitly selected groups |

Coordinator does not grant WordPress core Administrator powers. Conversely,
the WordPress Administrator role receives access-management recovery only and
does not receive operational congregation-record capabilities automatically.
Recovery remains orthogonal when an Administrator has a lower operational role
or no operational role. Plugin-managed role changes remove direct per-user
overrides that could cancel it, and removing Administrator removes recovery.
Plugin roles are hidden from WordPress's generic role selector and must be
provisioned through the Roles & Access flow so role, authoritative group scope,
session revocation, and audit state remain one operation. Generic WordPress role
changes are blocked while a managed plugin role is attached.

`GET /clm/v1/access/users` returns the four role definitions, their exact
capability lists, scope requirements, and each user's current role/scope
projection. Its `hasAccessRecovery` flag identifies role-derived WordPress
Administrator recovery without exposing it as an operational role.
`PUT /clm/v1/access/users/{user_id}` accepts `roles` and `groups`;
an active account must submit exactly one known role. A supplied
`capabilities` list is accepted only when it exactly matches that role's
server-defined profile. Multiple roles, unknown roles, omitted role contracts
for an active write, mismatched capabilities, and incomplete scope for a
congregation-wide role are rejected. An empty role/group request deactivates
the account.

Access changes run under the provisioning mutex, revoke the target account's
WordPress and paired-administrator sessions, persist and reread the exact role
and capability state, update authoritative group scopes, and require audit
writes before success. Creating or reactivating a group automatically extends
only healthy Coordinator, Service Overseer, and Secretary accounts whose
authoritative scope covered every previously active group. Partial, ambiguous,
or drifted accounts remain unchanged and must be repaired deliberately.

The verified policy upgrade maps any existing effective access manager to
Coordinator. Arbitrary partial direct grants and plugin capabilities inherited
from custom WordPress roles are removed fail closed, with existing group-scope
rows retained only as inert history until an administrator deliberately assigns
one of the fixed profiles.

## Required schema constraints

The domain layer uses the tables installed as `$wpdb->prefix . 'clm_*'` and
expects the column names in the current `Installer::SCHEMA_VERSION`, including:

- `overseer_groups.assigned_at`, `revoked_at`, `assigned_by`, and `created_at`;
- `participants.private_payload_encrypted` for encrypted notes/away periods;
- `participants.is_approved_sunday_chairman` (a legacy compatibility name) and
  `is_approved_watchtower_reader` for independent weekend-role eligibility,
  plus `is_approved_what_would_you_say` for the appointed-brother discussion;
- `field_service_reports.private_payload_encrypted` for encrypted remarks;
- `public_talks.speaker_payload_encrypted`, `confirmation_encrypted`, and the
  `confirmation_review_*` columns, plus `speaker_participant_id`,
  `chairman_participant_id`, and `watchtower_reader_participant_id` links;
- `watchtower_conductors.kind`, `starts_on`, `participant_id` and
  `switched_off`, and `congregation_events.public_talk_title`,
  `concluding_talk_title` and `weekend_closing_song_number`;
- emergency record/invite group columns and consent/hash columns;
- `territories.group_id`, `geometry_encrypted`, and
  `private_payload_encrypted`;
- `territory_assignments.group_id`, `assignee_type`, and `overseer_user_id`;
- `congregation_boundaries.scope_key`, nullable legacy `group_id`, and
  `geometry_encrypted`; the unique `scope_key` stores one congregation-wide
  boundary and its encrypted geometry uses no service-group AAD.
- mobile pairing grants, device public keys/token HMACs, and request-nonce
  replay markers;
- `service_schedule_assignments.kind`, byte-exact `slot_key`, exact
  `assignment_date`, `group_id`, byte-exact `participant_id`, and `row_version`;
- `is_draft` on `assignments`, `support_assignments`,
  `service_schedule_assignments` and `watchtower_conductors`,
  `public_talks.draft_roles`, and the table `schedule_publications`.

Add a unique key on `territories (group_id, number)` so concurrent requests
cannot create duplicate territory numbers inside a group. The existing unique
keys on meeting/support slots and monthly participant reports are authoritative;
duplicate writes are surfaced as HTTP 409.

`GET /clm/v1/service-schedule?month=M&year=Y` is bounded to one validated
calendar month and returns only active groups plus a minimal eligible
participant directory. The directory covers every ISO week rendered for the
month and returns only an `eligibleFrom`/`eligibleThrough` range clipped to that
display window, so the UI can filter an exact slot date without exposing
membership dates outside it. Returned assignment projections include
server-derived `needsReview` when the stored
group or participant is no longer currently active, appointed, or a member on
the assignment date. Weekly kinds include adjacent-month rows whose ISO week
overlaps the requested month, while the monthly kind remains calendar-month
exact. `PUT /clm/v1/service-schedule` requires an exact kind, date, group, and
optimistic `expectedVersion`; participant group ownership, appointment status,
and membership dates are re-derived under transactional row locks. Both routes
require `clm_manage_service_schedule`, which is congregation-wide. Exact
versioned clears may lock a live inactive historical group, but creates and
replacements continue to require an active group.

`GET /clm/v1/schedule-drafts` answers the months in which names wait to be
published, for the schedules the user plans; with `kind` and `month` it answers
that month with the names. `POST /clm/v1/schedule-drafts/publish` publishes one
(exactly `kind`, `month`, `expectedToken`). Both need `clm_access_console`, a
browser session and the capability of at least one of the four schedules, and
`Domain\Schedule_Drafts` checks the one that is asked for in every active group.
Rows of the console's schedule answers carry `draft: true`, and talks
`draftRoles`, while a name waits. The shapes and error codes are in
[`docs/MOBILE-API.md`](../../docs/MOBILE-API.md) (Schedules that stay a draft).

All custom tables must use InnoDB-compatible transactional semantics. The
assignment services use `SELECT ... FOR UPDATE` plus transactions; do not
replace those tables with non-transactional engines.

`GET /clm/v1/territories/map-card-boundaries` is an authenticated manager-only
projection for the map editor and coverage explorer. By default it decrypts no
saved JPEGs and returns only the territory label plus bounded boundary sections
from cards in the current user's authoritative group scope, so other S-12 areas
can be drawn as faint local reference overlays. Saved road names, road geometry,
OSM way IDs, editor view state, and rendered image bytes remain excluded.

## Deliberately unsupported endpoints

This layer intentionally exposes no raw database backup, cloud synchronization,
arbitrary remote URL, or public media endpoint. Workbook EPUB imports and
schedule/support/field-service/emergency exports are separate reviewed modules:
they use bounded, authenticated POST requests with capability, group-scope,
and nonce checks. They must never be reintroduced as unauthenticated or
unbounded REST stubs. The territory road-lookup endpoint is not a general
proxy: it accepts only an authorized territory ID and a bounded list of small
validated boundary-section rectangles, constructs one fixed Overpass query
server-side, and returns a bounded minimized road projection. Existing parsed weeks and parts can be
managed through the authenticated week/part endpoints.

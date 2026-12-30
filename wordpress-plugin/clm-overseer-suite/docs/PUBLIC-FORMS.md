# Public forms integration contract

`includes/Public_Forms.php` owns the only intentionally logged-out application
surface. It is standalone: it does not load the active theme, `wp_head()`,
analytics, remote fonts, maps, a geocoder, Turnstile, or Media Library code.
The hosting provider may still process necessary platform and security data.
Identify the actual host and distinguish processing performed on the
responsible party's behalf from any separately documented provider purposes.
For a verified WordPress.com deployment, this includes distinguishing hosted
content and backups from Automattic's separately documented service-usage and
security processing. Do not turn the standalone-page statement into a claim
that the provider receives no technical data.

Both forms show the verified hosting boundary and link the published site
Privacy Policy only when WordPress returns a public, unpassworded, canonical
same-origin HTTPS policy URL. An absent or unsafe policy is a fail-closed condition: invitation issuance,
exchange, media upload, and submission are unavailable. Publish and test the
policy under WordPress **Settings → Privacy** before issuing live invitations.

Public-talk speaker invitations are switched off: visiting speakers are entered
by hand in WordPress or on an administrator phone. Issuing a talk invitation
is refused and the talk-confirmation form no longer opens, including from
links sent earlier. A site that wants the workflow back can return `true` from
the `clm_overseer_speaker_invites_enabled` filter.

## Bootstrap

The plugin autoloader resolves application services from `includes/`.
`Plugin::boot()` registers `Private_Media` and then registers `Public_Forms`
with the configured `Crypto` service.

On activation, register and then flush the two rewrite rules once:

```php
\CLM\OverseerSuite\Public_Forms::add_rewrite_rules();
flush_rewrite_rules(false);
```

Do not flush on ordinary requests. Exclude `/clm/emergency/`,
`/clm/talk-confirmation/`, and `/wp-json/clm/v1/public/` from page/CDN caches.
The implementation also emits `no-store`, but an edge cache can run before
WordPress.

`CLM_DATA_KEY` and `CLM_TOKEN_KEY` must both be configured. The token key must
be `base64:` followed by exactly 32 decoded random bytes. They must be
independent.

## Issuing invitations

Use the public-form helper so issuance and exchange cannot drift:

```php
$secret = Public_Forms::generate_invite_secret();
// Persist $secret['token_hash']; never persist $secret['token'].
$url = Public_Forms::emergency_invite_url($secret['token']);
// Or Public_Forms::talk_invite_url(...).
```

Show the raw token/link once. Do not pass it to an audit event, email delivery
metadata, PHP log, option, transient, or REST response after issuance. Existing
domain invite services that use `Crypto::token_hash()` or `?token=` must be
changed to these helpers.

Helpers refuse to issue a link unless both the current request and canonical
WordPress origin are HTTPS, the URL is same-origin, and a public, unpassworded,
canonical same-origin HTTPS Privacy Policy is published. Emergency links expire within 30 days. Talk
links expire no later than both 30 days and the talk date.

Each exchange creates a 15-minute form session. An active session may be
extended via `POST /wp-json/clm/v1/public/session/extend` using the same
HttpOnly session cookie and `X-CLM-CSRF` header. Each extension sets the
expiry to 15 minutes from the current server time, never past
`created_at + 11 * 15 minutes` (165 minutes) or the invitation's `expires_at`,
without rotating the transport key or AAD. A session may be extended at most
10 times: every extension is counted in the abuse-control store under a key
derived from the session hash, and `extensionsRemaining` in the response is
the counted allowance that is left. The cookie and CSRF pair is first checked
without a transaction or row lock, so a guessed, expired, or consumed pair
never opens a transaction or creates an abuse-control bucket. A call made
while the session still has more than 10 minutes left would add less than
five minutes (for example a repeat straight after an extension, or a retry
whose first reply was lost), so it extends nothing and is not counted: it is
answered with the current expiry, the counted allowance left and a renewed
cookie, using reads only (no budget slot, transaction or row lock). If that
read finds the invitation unavailable or cannot read the count, the call takes
the counted path instead, which checks everything again under its locks and
budgets. The form offers the Extend button only in a session's last five
minutes, including after an extension. Once a
session's 10 extensions are used, further calls are refused (`403`) before
any transaction. Rejected calls from an authenticated session share a rolling
budget of five per 15 minutes, after which the endpoint answers `429` before
any transaction; only a successful extension gives its slot back. If the
abuse-control store is unavailable, extension fails closed (`429`). Session
extensions do not consume the ten-attempt submission budget. A form session
permits one successful final submission. A talk session may first stage
bounded private media, but staging neither consumes the session nor
increments the invite. At most three sessions opened in the last 15 minutes
may be live for one invitation: a session holds one of those places only
during its first 15 minutes, even when it has been extended, so extending can
never keep a family out of its own link for longer than that. Expired or
consumed sessions are deleted; an extended session stays usable until it
expires. Each session has an atomic ten-attempt budget shared by
upload/submission work. Reopening a still-usable invitation may create a new
session only within that bound.
`max_uses` counts
successful emergency submissions, deletion requests, or talk confirmations—not
page views, media staging, or failed validation.

## Required InnoDB schema

All timestamps are UTC `DATETIME`. IDs may be `CHAR(36)` UUIDs or another
opaque string type that safely holds 64 characters. Tables must use InnoDB;
the expiry/revocation/use-count guarantees depend on transactions and
`SELECT ... FOR UPDATE`.

### `{$wpdb->prefix}clm_emergency_invites`

- `id` primary key
- `family_id` indexed, non-null
- `group_id` indexed, non-null
- `token_hash CHAR(64)` unique, non-null
- `expires_at DATETIME` non-null
- `disabled TINYINT(1)` non-null default `0`
- `max_uses UNSIGNED INT` non-null and at least `1`
- `use_count UNSIGNED INT` non-null default `0`
- `last_used_at DATETIME` nullable
- `created_at`, `updated_at`

Deleting or moving a family must revoke its invitations in the same
transaction. The public client never supplies a family or group ID.

### `{$wpdb->prefix}clm_public_talk_invites`

Same columns, except `talk_id` replaces `family_id` and no `group_id` is
required. Deleting/cancelling a talk must revoke its invitations.

### `{$wpdb->prefix}clm_public_sessions`

- `id CHAR(36)` primary key
- `session_hash CHAR(64)` unique, non-null
- `csrf_hash CHAR(64)` non-null
- `purpose VARCHAR(16)` non-null (`emergency` or `talk`)
- `invite_id`, `target_id` non-null
- `group_id` nullable
- `transport_key_encrypted LONGTEXT` non-null
- `expires_at` indexed, non-null
- `consumed_at` nullable
- `created_at` non-null
- `last_seen_at` nullable and `attempts` non-null default `0`

The transport key is derived from the raw invitation with HKDF and immediately
wrapped through `Crypto`. Raw token/session/CSRF values and raw client IPs are
never stored. The hourly job should delete expired sessions.

### `{$wpdb->prefix}clm_emergency_records`

- `id` primary key
- `family_id` unique, non-null
- `group_id` indexed, non-null
- `encrypted_payload LONGTEXT` non-null
- `source VARCHAR(32)` non-null (`public_form`, `overseer_entry`, or, since
  plugin 0.1.213, `publisher_app` for the family's own edit from a phone)
- `consent_version VARCHAR(80)`, `consent_hash CHAR(64)`, and `consented_at`
  nullable; written only by the public form, and kept (never created) when the
  family edits a public-form record from a phone
- A public submission may replace a `public_form` or `publisher_app` record
  (both are the family's own data) but not an `overseer_entry` one; the
  console's manual editor refuses any record that carries consent evidence
- `submitted_at`, `created_at`, `updated_at`

The encrypted envelope purpose is `emergency_record`; its record ID and group
are AEAD-bound. Updating a family reuses the record ID.

### `{$wpdb->prefix}clm_emergency_deletion_requests`

- `id` primary key
- `family_id`, `group_id` indexed, non-null
- `encrypted_payload LONGTEXT` non-null
- `status VARCHAR(20)` non-null default `open`
- `requested_at`, `created_at` non-null
- `resolved_at` nullable

The encrypted purpose is `emergency_deletion_request`.

### `{$wpdb->prefix}clm_public_talks`

The invite landing response reads `id`, `date`, `talk_number`, `title`,
`speaker_name`, `speaker_congregation`, and `status`. Confirmation writes:

- `confirmation_encrypted LONGTEXT` nullable
- `confirmed_at DATETIME` nullable
- `status`, `updated_at`

The confirmation purpose is `talk_confirmation` and the talk ID is the bound
record ID. If a dedicated confirmations table is adopted instead, adapt only
`persist_talk_confirmation()` and keep the invite/session transaction intact.

## Integration hooks

These actions run after a successful commit and contain opaque IDs only:

- `clm_public_emergency_record_saved`
- `clm_public_emergency_deletion_requested`
- `clm_public_talk_confirmation_saved`

Arguments are result metadata, target ID, and nullable group ID. Audit listeners
must not attempt to add decrypted payloads.

`clm_public_forms_security_event` reports generic rejection categories and
purpose only. It must remain free of tokens, addresses, request bodies, and
exception messages.

After a successful submission, the client overwrites/removes every form
control, selected file, target summary, CSRF value, AAD, and in-memory key
reference. The same scrub runs on `pagehide` so a shared device's back/forward
cache does not retain the entered contacts, addresses, notes, or filename.
The Extend button is hidden and disabled while a submission is in flight, and
a session-extension reply that arrives after the scrub (the form was sent or
the page was left) is ignored: it neither shows an error nor restarts the
countdown.

Filters:

- `clm_public_emergency_consent_version`
- `clm_public_emergency_consent_text`

Attempt limits are bound to an authenticated form session and invitation, not
to a raw or forwarded client IP. This prevents one person on a shared proxy
from exhausting a counter used by unrelated invitees. Deployments may still
apply generic edge/web-server request limits, but those are infrastructure
policy and must account for shared networks.

## Private media

This is about visiting speakers' media. The files of the notice board need no
folder: they are kept encrypted in the database (see
[Privacy and security](PRIVACY-SECURITY.md)).

Visiting-speaker media remains disabled unless all of these conditions hold:

- HTTPS and both required plugin keys are available;
- PHP Fileinfo is available, `post_max_size` is at least 16 MiB, and at least
  192 MiB remains under `memory_limit` for the bounded double-encryption path;
  and
- `CLM_PRIVATE_MEDIA_PATH` names an absolute POSIX directory outside `ABSPATH`,
  `WP_CONTENT_DIR`, and every server document root. The effective PHP user must
  own it and its exact mode must be `0700`.

Example server-only configuration:

```php
define('CLM_PRIVATE_MEDIA_PATH', '/srv/clm-private-media');
```

Create the configured base directory at deployment time on a local POSIX
filesystem. It must be owned by the effective PHP service account with exact
mode `0700`; ancestors must be owned by that account or root and cannot be
replaceable by another user. It must not be a public URL, a WordPress uploads
directory, a network share used by unrelated applications, or a symlink. The
service derives a domain-migration-safe randomized child from the stable site
UUID, blog ID, and a purpose-separated `CLM_DATA_KEY` subkey, then creates it
with mode `0700`. The keyed content fingerprint uses a different data-key
subkey. Routine `CLM_TOKEN_KEY` rotation therefore revokes public credentials
without renaming or invalidating retained media. It accepts one file up to 8
MiB and only a narrow raster-image/audio/video allowlist; SVG, HTML,
XML, PDF, office, archive, executable, and script formats are rejected. The
browser reads the file and packs its base64url bytes inside the existing
session AES-GCM envelope. After authentication and Fileinfo validation, PHP
re-encrypts the bytes with purpose `talk_media.content` and atomically writes
only the ciphertext envelope with mode `0600`. The random storage reference
and original filename are separately encrypted in `clm_private_media`; there
is no filesystem URL.

`POST /wp-json/clm/v1/public/talk-media` uses the same HttpOnly session cookie,
`X-CLM-CSRF`, invite expiry/revocation checks, same-origin check, and transport
AAD as confirmation. Uploading does not consume the invitation. Exact replays
from the same session are idempotent. A later upload replaces the prior pending
file even across repeated sessions, so a talk has at most one pending plus one
active file. Per-talk limits are two live rows/16 MiB; the site-wide live-media
limits are 1,000 rows/512 MiB. Only confirmation can activate a pending file.
The daily retention job purges unconfirmed rows and also reconciles old
crash-created `.tmp`/`.clmenc` files under the same upload mutex. A final file
is removed only when no retained database row references it, and both classes
must be at least 24 hours old before reconciliation can delete them. For
tombstoned media, cleanup verifies that the ciphertext path is absent and then
hard-deletes the one matching metadata row; it does not retain encrypted
filenames, storage references, content fingerprints, MIME types, or sizes in a
`purged` row. A failed unlink or conditional row deletion leaves the tombstone
eligible for the next bounded cleanup run and records a deletion-failure audit.

Authenticated retrieval is deliberately a POST rather than a filesystem or
REST download URL. After revealing a confirmation, its `mediaDownload` member
contains the `admin-post.php` action and fields for
`clm_private_media_download`. The handler requires a logged-in user, WordPress
nonce, `clm_manage_public_talks`, and an authoritative group assignment. It
rechecks the active talk/media rows, decrypts
and verifies size plus the keyed content fingerprint, sends `no-store` and
`nosniff`, and forces an attachment. Audits contain only the opaque media ID;
they never contain the filename, request body, token, or storage path.

An explicitly authorized uninstall purge retains the media table, both keys,
and `CLM_PRIVATE_MEDIA_PATH` until `Private_Media::purge_for_uninstall()` has
preflighted every encrypted reference, rejected unexpected directory entries,
unlinked and verified every ciphertext/temp file, and removed the now-empty
site directory. The installer holds the same site media mutex across that
complete filesystem purge and all plugin-table drops, so an in-flight upload
must finish first and no new upload can create an untracked file in between.
Failure to acquire the mutex or any later failure aborts fail closed. Ordinary
deactivation or uninstall without both purge gates does not remove media or
database records.

# Congregation Assistant migration and cutover

This guide moves the LAN-only CLM Tool and its emergency/public-talk cloud
companions into one dedicated WordPress installation. It deliberately does not
move the existing custom login databases: WordPress accounts and capabilities
replace them.

## Security boundary

The dedicated WordPress site is the new application and data host. The selected
hosting provider is inside the technical and processing boundary and may
process hosted content, backups, and necessary service or security information
according to its configuration and terms. Document the actual provider's roles
instead of assuming WordPress.com or any other host. The separate Cloudflare
admin pages, D1 mirrors, sync bearer tokens,
bootstrap/pull/ack endpoints, and R2 workflow are retired. Cloudflare may remain
in front of WordPress as separately reviewed DNS/CDN or WAF infrastructure, but
it is no longer a second application database.

The overseer console is private. Only two narrowly scoped public pages remain:
an emergency-family response form and a visiting-speaker confirmation form.
Both exchange a strong invite secret for a short-lived, object-bound form
session and reveal no directory data.

Application-layer encryption protects a database-only leak or database backup.
It does not protect against a compromised WordPress PHP runtime, hosting/root
administrator, or malicious plugin capable of reading `CLM_DATA_KEY`. Keep the
site dedicated and minimal.

## Before migration

1. Choose the responsible party/information officer and approve the purpose,
   lawful basis, required fields, retention periods, deletion behavior, backup
   erasure window, incident contact, and operator list for every module.
2. Complete and publish the WordPress Privacy Policy using
   [`PRIVACY-NOTICE-TEMPLATE.md`](PRIVACY-NOTICE-TEMPLATE.md). Review and, when
   required, execute the selected hosting provider's DPA; document the actual
   contracting entity, international-transfer safeguard, subprocessors,
   provider retention, and incident contact. Test the policy link from both
   invitation forms.
   Invitation issuance and all public form processing intentionally fail closed
   until the canonical HTTPS policy is published.
3. Provision HTTPS, PHP 8.3+, MySQL 8/MariaDB 10.11+, MFA, encrypted off-site
   backups, monitoring, and a real cron trigger.
   When TLS terminates at a reverse proxy, define `CLM_TRUSTED_PROXY_IPS` in
   `wp-config.php` as the exact IP addresses permitted to supply
   `X-Forwarded-Proto`. The same exact list controls whether
   `X-Forwarded-For` may select a mobile abuse bucket; otherwise the plugin
   deliberately uses the immediate peer. It never trusts either header from
   other peers.
4. Define independent `CLM_DATA_KEY` and `CLM_TOKEN_KEY` values outside the
   database. Escrow the data key separately from backups. Keep the same
   `CLM_TOKEN_KEY` available and unchanged from the committed participant stage
   through full-import completion: the source-bound review checkpoint uses it
   to authenticate participant identifiers and cannot be resumed after an
   unplanned token-key change.
5. Disable public registration, comments, analytics, Gravatar-dependent UI,
   XML-RPC, unused Application Passwords, unused themes, and unrelated plugins.
6. Create fresh WordPress accounts for approved operators. Do not import
   bcrypt/PBKDF2 hashes, old sessions, or legacy role/capability records.
7. Configure the congregation profile before importing: verify the WordPress
   timezone, meeting weekdays and start time, default country, support roles,
   service-schedule kinds and cart day, reminder timing, cancelling event
   types, territory service-year start, and retention settings. Create the
   congregation's actual groups; the plugin does not assume a group count.
   Assign exactly one fixed Congregation Assistant role to each approved
   operator:
   * Coordinator receives every Congregation Assistant capability and must be
     explicitly assigned to every active group. It does not receive WordPress
     core Administrator powers.
   * Service Overseer receives group-roster, field-service, territory, and
     Service Schedule access, must be explicitly assigned to every active
     group, and does not receive Meeting Schedule or Support Roster access.
   * Secretary receives group and participant maintenance, field-service, and
     Meeting Schedule access, must be explicitly assigned to every active
     group, and does not receive Support Roster or territory access.
   * Group Overseer receives group-roster and field-service access only for
     explicitly selected groups. Its read-only territory-card view includes
     direct open assignments for that WordPress account and open group
     allocations in those groups. A card in those groups assigned to another
     overseer or a circuit overseer shows only its number, locality, holder's
     name, and assignment date in the request picker. It excludes private
     notes, assignment history, and territory-management actions.
   Role capabilities are server-fixed and cannot be combined or granted
   separately. Assign them from Congregation Assistant's Roles & Access screen,
   not WordPress's generic role editor, so role and authoritative group scope
   are saved and audited together. The verified upgrade selects a fixed role
   only when every capability in that target profile was already effective; a
   non-Administrator access manager may map to Coordinator because that
   authority already permits provisioning it. Other arbitrary partial grants
   and plugin capabilities inherited from custom WordPress roles are removed
   fail closed for deliberate review. Provision a second Coordinator or other
   effective access manager before downgrading or removing the initial
   operator's Coordinator role. Creating or reactivating a group later adds
   it automatically only to Coordinator, Service Overseer, and Secretary
   accounts that already hold every other active group with exactly their
   role's permissions; update any other account deliberately.
8. Install and configure WP Mail SMTP with the approved mail provider, document
   that provider in the privacy review, and send a successful Email Test to an
   internal mailbox. Congregation Assistant reminder processing is off by
   default and remains paused unless WP Mail SMTP has a complete non-default
   mailer and is not blocked. Keep both public-talk reminders and the weekly
   support digest disabled throughout migration; select and verify the support
   recipient only after access and every active group scope have been reconciled.

## Freeze and collect the sources of truth

1. Stop issuing old invites and announce a maintenance window.
2. Pull all pending emergency submissions and deletion requests to the Pi.
3. Pull all pending public-talk confirmations, coordinator edits, and R2 media.
4. Disable both legacy reminder jobs so WordPress cannot double-send email.
5. Put the Pi app and Territory Assistant into read-only mode.
6. Take a consistent SQLite backup (including committed WAL content), D1
   exports, an R2 inventory, and an encrypted Territory Assistant backup.
7. Verify that the original `EMERGENCY_DATA_KEY` can decrypt representative
   emergency records and the stored emergency/talk private keys before any
   destructive step.

## WP-CLI importer

The plugin has no browser database-upload route. Migration is available only
through WP-CLI, requires an explicit WordPress operator via the global `--user`
option, and checks that operator's `clm_manage_security` capability and assigned
group scopes. Create one dedicated POSIX directory owned by the WP-CLI
operating-system account with mode `0700`, ensure it is not mapped by any web
server, CDN, file browser, or sharing service, and configure it in
`wp-config.php`:

```php
define( 'CLM_PRIVATE_MIGRATION_DIR', '/srv/private-migration' );
```

The importer and reconciliation exporter accept only direct children of that
canonical directory. Make frozen SQLite files readable only by the migration
account (for example, mode `0600`) and keep any `-wal`/`-shm` files beside the
main file when the source was copied in WAL mode. The directory and its files
must be owned by the effective WP-CLI account; unsafe owners, modes, symlinks,
hard links, and replaceable ancestors are rejected. The one-time importer
requires PHP's SQLite3 extension and verifies that all Congregation Assistant
destination tables use InnoDB in both modes. Dry-run executes the real writes
and constraints in a transaction, then verifies rollback before it can report
success. Commit keeps the writes and required audit events atomic. Run it only
from a trusted host account: WP-CLI's `--user` selects the WordPress
authorization identity but is not a substitute for shell access control.

Before either a dry-run or commit reaches the destination write boundary, the
importer validates the complete frozen source schedule. It rejects unresolved
or duplicate meeting/weekend dates, more than one support duty for one person
in a week, meeting-program/support overlap, duplicate public-talk duties within
or across records on one date, chairman/Watchtower-reader assignments outside
the configured weekend meeting day, and support/public-talk overlap. Cancelled
public talks remain non-blocking, but their within-record structure must still
be valid. The source fingerprint is
rechecked immediately after this preflight. Malformed source is never accepted,
even when `--conflict=skip` would later preserve a destination row with the same
identifier.

The source and merged-destination integrity scans are bounded to 50,000 rows
per relevant schedule table and fail closed on a read error or incomplete set.
Inside the access-provisioning lock, support-digest mutation lock, and one
destination transaction, the importer validates only rows it actually inserted
or updated plus relationships affected by an imported week-date change. This
means an unrelated pre-existing destination defect does not block a safe
`--conflict=skip` import, while a changed row cannot bypass the live scheduling
invariants. Dry-run exercises this same merged-state check before its verified
rollback.

Dry-run is the default; `--dry-run` may also be written explicitly:

```bash
wp --user=overseer-login clm import \
	--clm-db=clm-tool.db \
	--territory-db=territories.db \
  --default-group=1 \
  --territory-group=1 \
  --dry-run
```

The legacy application serialized five blank group slots even when they were
unused. The importer therefore derives groups from participant assignments,
meaningful labels/primary assignments, `--default-group`, and the territory
group rather than counting those slots. If a real legacy group is currently
empty, retain it explicitly with a comma-separated option such as
`--source-groups=1,2,3`. The list must include every group referenced by source
data. A fully authorized Coordinator may provision missing groups atomically
on an otherwise empty installation. Older untouched setup placeholders are
adopted when selected and safely retired when unused; configured groups are
never overwritten under the default `--conflict=skip` policy. Editing a setup
group or deliberately assigning it to an overseer also makes it configured, so
the importer will not retire it later.

### Two-stage participant grouping

Some legacy databases have participants whose `service_group` is `NULL`, blank,
or whitespace. Every such participant requires review, even when that person
has no assignment history. Do not run a full import and then try to reorganize
them: imported relationships intentionally prevent unsafe cross-group moves. A
direct full import therefore fails closed whenever any source participant lacks
a group.

Use the participant staging mode instead. Supply the congregation's complete
set of real group IDs explicitly; the importer never assumes five groups (or
any other fixed count). The following example uses the non-contiguous list
`2,4,7`; replace it with the installation's actual IDs:

```bash
wp --user=overseer-login clm import \
	--clm-db=clm-tool.db \
	--default-group=2 \
	--source-groups=2,4,7 \
	--participants-only \
	--dry-run
```

Reconcile the dry-run, repeat it with `--commit`, and then review **every**
staged participant on the Participants screen. Choose **All statuses** under
Status first: people who have departed are not listed otherwise, and they need
confirming too. Moving one person to another
group automatically confirms that person's reviewed assignment. When the
fallback group is already correct, select the person and use **Confirm current
group**; bulk selection makes both actions practical for a large directory. The
full import remains blocked until the checkpoint reports zero pending people.

The staging pass imports only selected groups, safe group metadata, and
participants. It deliberately defers field-service reports, schedules,
assignments, support rosters, talks, emergency relationships/records, settings,
and Territory Assistant data, so those relationships cannot block manual group
placement. A source primary-overseer participant whose group is not yet known is
also deferred; an unambiguous primary may be applied safely.

The committed stage binds its checkpoint to the exact source fingerprint,
complete ambiguous-participant set, `--source-groups` plan, and
`--default-group`. The fingerprint covers the validated SQLite main database
plus the validated `-wal` bytes when a WAL exists; transient `-shm` bytes are
never part of the identity. Keep the main database and WAL frozen. A changed
source, participant set, group plan, or default group is rejected rather than
silently treated as the same migration. Re-running a pending participant stage
preserves existing group choices and confirmations, but it fails if a staged
participant has been deleted; it never recreates a previously confirmed person
in the fallback group.

After group placement is verified, run the full dry-run with the **same**
`--source-groups` list and the default `--conflict=skip` policy, then commit the
same command. Do not use `--conflict=update` for this resume:

```bash
wp --user=overseer-login clm import \
	--clm-db=clm-tool.db \
	--default-group=2 \
	--source-groups=2,4,7 \
	--conflict=skip \
	--dry-run
```

On the resumed run, an explicit source group remains authoritative. For a
legacy participant whose `service_group` is empty, however, `skip` locks and
preserves the reviewed destination group and uses it for imported
relationships. Every staged row must still exist and belong to the exact,
authorized group plan; the full import never falls back to the default group.
A safely matching deferred group primary is filled only on the first ready
full import and only when the destination primary is still empty. An existing
configured primary is never overwritten, and a completed full-import retry
does not refill a primary that was deliberately cleared later. Keep the frozen
SQLite main/WAL files and all group-related options identical between both
passes.

If legacy emergency records or deletion requests exist, provision the old key
in an environment variable through the host's secret mechanism and name that
variable; never put the key itself in a command argument:

```bash
wp --user=overseer-login clm import \
	--clm-db=clm-tool.db \
	--territory-db=territories.db \
  --default-group=1 \
  --legacy-key-env=EMERGENCY_DATA_KEY \
  --dry-run
```

After reconciling the dry-run counts, repeat with `--commit`. The default
`--conflict=skip` makes retries non-destructive. Use `--conflict=update` only
after reviewing existing WordPress rows because it replaces matching imported
fields. Modern weekend chairman/Watchtower-reader fields (whose stored source
names retain the historical `Sunday` compatibility term) and their participant
approval flags are omitted when an older source schema does not contain them,
so `update` preserves values configured in WordPress; an explicit value from a
newer source is imported. A stale participant link on a visiting speaker is
ignored (the encrypted visiting-speaker identity remains available).
`--skip-emergency` deliberately excludes all emergency tables when the
old key is unavailable; it is not a way to copy still-encrypted legacy blobs.

The importer covers:

* service-group labels/primary participant metadata;
* participants, availability and approvals, with notes/away periods
  re-encrypted under `participant.private`;
* field-service reports, with remarks re-encrypted;
* meeting weeks/parts/assignments, support assignments, upload metadata and
  congregation events;
* public talks, with speaker/contact/notes re-encrypted and legacy media paths
  excluded;
* emergency families/members and locally stored records/deletion requests,
  decrypted using the legacy key and immediately re-encrypted with
  `CLM_DATA_KEY` plus record/group-bound AAD;
* territories, assignment history and boundaries from the separate Territory
  Assistant database, with geometry and private notes re-encrypted; and
* only the safe operational settings `chairmanOrder`, `cbsConductorOrder`,
  `partTypeMinRatings`, `supportDefaultMonth`, `showPreviousMonthInline`, and
  `scheduleArchivedMonths`.

It intentionally does **not** import WordPress/legacy users, password hashes,
admin records, sessions, invite/token hashes, raw invite links, sync passwords,
remote URLs, Territory Assistant tokens/phone numbers, cloud credentials,
media files/paths, D1 rows, or R2 objects. Pull and verify cloud submissions in
the legacy application before freezing its SQLite database. Generate fresh
WordPress accounts and fresh public invites after cutover. The legacy emergency
table stored consent version and timestamps but not the exact rendered notice
hash; imported rows retain the available evidence and leave `consent_hash`
empty rather than inventing one.

## Guarded territory-number compaction

`bin/wp-territory-delete-and-compact.php` is an operator-only maintenance tool
for removing one verified empty territory and closing the resulting numbering
gap. It is deliberately excluded from the production plugin ZIP and must never
be placed under the web root. Use it only from a reviewed checkout, with a full
database backup and an explicit WordPress operator who has congregation-wide
territory authority.

The tool requires the immutable territory ID, current number, and exact locality.
It refuses a target with a saved card, geometry, roads, notes, allocation, or any
assignment history. It locks the shared unassigned-number namespace, validates a
globally unique contiguous sequence, fingerprints every affected card and
assignment, then exercises the complete delete-and-renumber transaction before
rolling it back. Dry-run returns a keyed plan token bound to the current site and
the byte-exact protected state:

```bash
wp --user=overseer-login eval-file /private/path/wp-territory-delete-and-compact.php \
  territory-uuid 6 'Expected locality' dry-run
```

After reconciling the dry-run mapping, repeat the command with `commit` and the
exact token it returned:

```bash
wp --user=overseer-login eval-file /private/path/wp-territory-delete-and-compact.php \
  territory-uuid 6 'Expected locality' commit 64-character-plan-token
```

Commit recomputes the plan under the same locks and aborts if any territory,
card, assignment, or configuration field changed after dry-run. Surviving IDs,
encrypted geometry, saved snapshots, allocations, dates, and history remain
byte-identical; only `territories.number` changes. A replay with the deleted ID
fails closed instead of deleting the territory that inherited its old number.

## Importing a bundle from the hosted platform

`wp clm import-migration` reads the encrypted `clm-migration-v1` file that the
hosted platform or `wp clm export-migration` makes. It is a different tool from
`wp clm import` above, for moving a congregation to its own, new WordPress site.

It only adds. People, groups, weeks, parts and settings WordPress already has
are never changed. Run it as the Coordinator, or as another account that has
the same rights and every active group. Keep the file, the key file and the
list of people outside the web roots, and the last two at mode `0600`.

```bash
# 1. Look first. This changes nothing and writes the list of new people.
wp --user=coordinator-login clm import-migration \
	--in=/srv/private-migration/riverside.clm-migration.enc \
	--key-file=/srv/private-migration/transfer.key \
	--dry-run --write-people-file=/srv/private-migration/people.csv

# 2. Write brother or sister in the last column of the list, and look again.
wp --user=coordinator-login clm import-migration \
	--in=/srv/private-migration/riverside.clm-migration.enc \
	--key-file=/srv/private-migration/transfer.key \
	--people-file=/srv/private-migration/people.csv --dry-run

# 3. The same without --dry-run imports. Then delete the three files.
```

The dry run makes the same checks as the import and names everything that would
stop it. Nothing is stored unless everything is.

- **Brother or sister** is never guessed. A bundle from WordPress says it; one
  from the platform does not, so the list is needed. What the list says wins
  over the bundle.
- **Groups** are matched by name. A missing one is created. People without a
  group stop the import until you add `--default-group=<name>`.
- **The same name** under another id stops the import, because it may be the
  same person. `--allow-same-names` adds them all the same.
- **Elders and ministerial servants** are marked only where the bundle says so.
  Coordinator, secretary and group overseer are login roles there; the summary
  says how many people to check.
- **The congregation's name and meeting days** are taken only where WordPress
  has none stored. The days also stay when WordPress already has schedules.
- **Midweek weeks** WordPress does not have are added with their parts and
  names. The names are a draft, also in months that are over: publish each month
  under Meeting schedule. Weekend parts and weeks of an archived month are left
  out.
- **Parts WordPress does not know** stop the import, and so do a week whose
  heading is no date and a second week with the same dates. Each one is named.
  Every part that was added by hand on the platform is of this kind (type
  `standard`), and it cannot be changed there. Add `--skip-unknown` to import
  everything else. The summary names what was left out; add it under Meeting
  schedule. A later bundle does not bring these parts, because WordPress has
  their week by then.
- **Phones and web apps** are never taken over. Connect them again.
- **The privacy notice** is never taken over, and neither are reports,
  attendance, notices, talks, territories, emergency records and the other
  modules. The summary counts what the bundle says about them.

After an import the same bundle, or an older one, is refused. A newer one adds
only what WordPress does not have. Somebody deleted in WordPress who is still on
the platform would be added again, so look at the dry run before you import.

## Exports after cutover

The overseer console provides browser exports for schedules (HTML/DOCX),
support rosters (HTML), field service (XLSX), and emergency data (CSV/XLSX).
They require a current cookie-authenticated WordPress browser session, nonce,
capability, and authoritative group scope, are authorized again when streamed,
use POST-only parameters, carry no personal data in the URL, set no-store
headers, and are never saved in the Media Library. See `EXPORTS.md`.

The following general migration/reconciliation CSV exports remain CLI-only.
They require an explicit operator with
`clm_export_group_data` and an authoritative assignment to the requested group.
`--output` must be a new `.csv` filename without directory components. The
command creates it directly in `CLM_PRIVATE_MIGRATION_DIR` with mode `0600`,
verifies its device/inode and owner, never overwrites a file, and removes only
the exact inode it created after a failure. Cells beginning with spreadsheet
formula markers, including after leading Unicode whitespace, are neutralized.

```bash
wp --user=overseer-login clm export \
	--type=participants --group=1 \
	--output=group-1-participants.csv

wp --user=overseer-login clm export \
	--type=field-service --group=1 --month=6 --year=2026 \
	--output=group-1-2026-06.csv
```

Supported types are `participants`, `field-service`, `territories`, and
`territory-assignments`. Private notes, participant away periods, report
remarks, and territory geometry are omitted by default. Adding
`--include-private` remains Coordinator-only and requires the canonical
`clm_export_group_data` capability; the retired `clm_export_sensitive`
capability is not accepted. Emergency records are never emitted by this general
CSV command. Move exports to approved encrypted storage and delete them under
the retention schedule; the plugin does not keep an export copy.

## Import order

Run the WP-CLI importer from a private filesystem path. Start with `--dry-run`.

1. Groups and group labels.
2. Participants, availability, approval flags, and group assignments.
3. Group-overseer WordPress-user mappings (manual confirmation required).
4. Field-service reports.
5. Meeting weeks, parts, assignments, uploads metadata, and special events.
6. Support assignments.
7. Public talks and reminder timestamps. Reconcile confirmation-derived talk
   details into the frozen legacy records first; raw confirmation payloads,
   sessions, and invite credentials are not migrated.
8. Emergency families, memberships, records, consent evidence, deletion
   requests. Legacy invites are excluded; issue fresh WordPress invites.
9. Territory geometry, assignment history, and boundaries from the separate
   Territory Assistant source. Confirm WordPress overseer-account mappings
   manually; legacy Territory Assistant settings/credentials are excluded.
10. Safe allowlisted application settings. Do not import cloud URLs, sync
    tokens, custom admin sessions, or obsolete credentials.

Preserve opaque UUIDs. Convert SQLite integer booleans, ISO date strings, and
JSON text explicitly. Re-encrypt decrypted legacy values under the new
purpose/record/group-bound envelope. Never silently replace a missing key.

## Reconciliation checks

Before DNS or link cutover, verify:

* Row counts and relationship counts per source table.
* One field-service report per participant/month.
* One assignment per meeting-part role and one support assignee per week/role.
* No orphan participant, part, family, talk, or territory references.
* Representative emergency records decrypt and are visible only to the mapped
  group plus explicitly authorized Coordinators.
* Cross-group object IDs return 403/404 and never leak object existence.
* Revoked, expired, consumed, malformed, and replayed invite tokens fail.
* Schedule auto-assignment and support rotation match retained fixtures.
* Generated CSV/XLSX/DOCX/print output matches representative legacy output and
  neutralizes spreadsheet formulas.
* Sensitive reveal/export/delete/access-change actions appear in the audit log
  without decrypted payloads.
* Backups restore into a disposable site and require the separately escrowed
  key to decrypt sensitive records.

## Cutover

1. Revoke legacy sessions, setup tokens, sync tokens, and active invite links.
2. Generate new WordPress-hosted invite links. A stored hash cannot recreate a
   lost raw token, and the old links point at different domains.
3. Switch the operator's bookmarked console URL and any public-form domain.
4. Repeat the WP Mail SMTP Email Test and confirm inbox receipt, then enable
   public-talk reminders in Congregation Assistant settings only after the old
   jobs are disabled. Activation schedules the shared cleanup cron, but the
   separate reminder setting prevents mail during migration.
5. Publish the current and each finished coming month of the midweek schedule,
   the support roster, the field service schedule and the public talks. Imported
   names wait like any others: until then publishers read "Not published yet" and
   nobody is reminded.
6. Keep the old systems read-only for a defined rollback window.
7. Monitor authorization failures, public-form session/attempt limits, email
   delivery, key health, cron health, storage quota, and backup results.

## Retirement

After the acceptance window and a tested WordPress restore:

1. Purge D1 tables, R2 objects, Cloudflare admin accounts/sessions, and sync
   secrets, subject to provider retention/backups.
2. Remove obsolete Pi environment secrets and securely archive or destroy old
   databases, media, and backups under the approved retention schedule.
3. Remove redirects that would preserve raw legacy query-string invite tokens.
4. Record the retirement and remaining backup-erasure dates in the audit and
   data-processing records.

## Suggested technical retention defaults

These are starting points for approval, not legal conclusions:

| Data | Default |
| --- | --- |
| Source workbook after parsing | Immediate deletion |
| Failed temp uploads | Within 24 hours |
| Public form sessions | 15 minutes |
| Orphan speaker media | 24 hours |
| Generated import/export files | At most 24 hours |
| Expired/consumed invite metadata | 30 days |
| Import metadata | 30 days, no source payload |
| Mail delivery metadata | 90 days, no message body |
| Security/audit events | 12 months, no decrypted PII |
| Emergency information | Review periodically; erase when no longer needed |

Field-service and assignment-history periods require an explicit organizational
decision. Do not use an unbounded “forever” default.

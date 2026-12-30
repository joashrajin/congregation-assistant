# WordPress backup and restore runbook

This runbook applies to the WordPress plugin. The repository-level
`docs/BACKUP.md` documents only the retired Raspberry Pi/SQLite application.

## Recovery contract

A recoverable Congregation Assistant installation needs all of the following:

- a consistent WordPress database snapshot containing every `clm_` table, the
  durable schema-version option, and `clm_overseer_suite_site_uuid`. The files of
  the notice board are in it too, encrypted, which can add up to about 350 MB;
- the exact `CLM_DATA_KEY` value escrowed separately from the database backup;
- `wp-content` and any private-media directory configured outside the web root;
- the plugin release that created the snapshot, or a newer release whose
  migration has been rehearsed against a restored copy; and
- a separately protected record of hosting, DNS, mail, cron, and secret
  configuration needed to rebuild the site.

`CLM_TOKEN_KEY` should also be escrowed for operational recovery. Rotating it
after a restore deliberately invalidates outstanding tokens and paired-device
credentials; it cannot replace a missing `CLM_DATA_KEY` for encrypted data.

## Before every plugin deployment

1. Confirm the managed backup/activity screen shows a recent successful backup
   with no warnings or errors. Do not rely on the presence of an old SQL file.
2. Confirm the backup includes custom plugin tables and WordPress options.
3. Run `wp clm schema-check` with the release being deployed.
4. Record only the backup timestamp, provider recovery identifier, plugin
   version, schema version, and check outcome. Do not put participant data or
   encryption keys in the deployment record.
5. Stop if the backup is stale, incomplete, or its status cannot be verified.

If an operator creates an additional database dump, create it outside every
web root, give it mode `0600`, encrypt it before copying it off the host, and
remove the plaintext copy promptly. Store its encryption credential separately
from both the dump and `CLM_DATA_KEY`.

## Disposable restore rehearsal

Run this after material schema or hosting changes and on an approved recurring
schedule. Never rehearse by overwriting the live site.

1. Create an isolated, access-restricted disposable WordPress environment with
   outbound mail, reminders, public forms, mobile pairing, and real cron
   delivery disabled.
2. Restore the database, `wp-content`, private media, and the stable site UUID.
   Supply the escrowed `CLM_DATA_KEY` through the same protected configuration
   mechanism used in production; never paste it into a database row or log.
3. Install the recorded plugin release, then the proposed release if the
   rehearsal is for an upgrade.
4. Run `wp clm schema-check`. Verify the durable schema option advances only
   after every declared table exists, uses InnoDB, and has the declared columns
   and indexes.
5. Verify aggregate row counts and ownership relationships for participants,
   groups, reports, schedules, revisions, emergency families, public talks,
   territories, and mobile devices. The checks must not print decrypted values.
6. Through the application, reveal one approved representative encrypted
   record and confirm that authentication succeeds with the restored site UUID
   and key. Confirm a deliberately wrong key fails closed.
7. Confirm logged-out, cross-group, retired-group, revoked-token, and replayed
   mobile requests remain denied.
8. Record the snapshot identifier, restore date, release/schema versions,
   aggregate checks, and result. Destroy the disposable copy and revoke any
   temporary credentials under the approved retention process.

A successful snapshot notification is evidence that backup ingestion ran. Only
a completed disposable restore and decryption check is evidence that the site
is recoverable.

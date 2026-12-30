# Congregation Assistant foundation

This directory is a conventional single-site WordPress plugin targeting
WordPress 6.9+ and PHP 8.2+. It does not load or modify the original Next.js
application. Multisite/network activation is intentionally refused.

Historical `clm` prefixes remain in internal identifiers so upgrades preserve
encrypted data, database tables, capabilities, REST clients, and automation.

## Required secrets

Sensitive operations fail closed until two independent 256-bit random keys are
defined outside the database, normally in `wp-config.php` or a secrets include:

```php
define('CLM_DATA_KEY', 'base64:<base64 for exactly 32 random bytes>');
define('CLM_DATA_KEY_ID', 'production-2026-01'); // optional, but recommended
define('CLM_TOKEN_KEY', 'base64:<different 32 random bytes>');
```

`CLM_DATA_KEY` encrypts private records and metadata. `CLM_TOKEN_KEY` creates
domain-separated HMACs for invite/session credentials; raw tokens must never be
stored. There is no fallback to WordPress salts and no automatic key generation.
Back up the keys and the `clm_overseer_suite_site_uuid` option together. Restore
that UUID rather than generating a new one because it is part of encryption AAD.

## Access model

Every active operational account has exactly one fixed, mutually exclusive
Congregation Assistant role:

* `clm_coordinator` receives every active plugin capability and requires
  explicit scope over every active group. It does not receive WordPress core
  Administrator powers.
* `clm_service_overseer` receives group-roster visibility, field-service,
  territory, and Service Schedule access, requires explicit scope over every
  active group, and does not receive Meeting Schedule or Support Roster access.
* `clm_secretary` receives group and participant maintenance, field-service,
  and Meeting Schedule access, requires explicit scope over every active group,
  and does not receive Support Roster or territory access.
* `clm_group_overseer` receives group-roster visibility and field-service
  access only for explicitly selected groups, plus a read-only view of direct
  open territory assignments for that account and open group allocations in
  those groups. A card in those groups assigned to another overseer or a
  circuit overseer shows only its number, locality, holder's name, and
  assignment date in the request picker. Private notes, assignment history,
  and territory-management actions remain unavailable.

Role capabilities are server-fixed and cannot be combined or supplemented.
The WordPress Administrator role receives access-management recovery only, not
operational congregation-record access. Recovery remains orthogonal when an
Administrator has a lower operational role or no operational role, and a
plugin-managed role change removes any direct per-user override that could
cancel it. Removing the WordPress Administrator role removes recovery.
Creating or reactivating a group adds it,
in the same transaction, to every Coordinator, Service Overseer, and Secretary
account that already holds every other active group (every such account when
there were none) and still has exactly one plugin role with its complete fixed
capability profile, so congregation-wide access carries on. The group's
`group.create` or `group.update` audit event records how many accounts were
extended (`added_count`). Group Overseers and partial, mixed, or drifted
accounts are never extended; they must be updated deliberately.
Plugin roles are assigned only through the Roles & Access
screen and are hidden from WordPress's generic role selector because role and
authoritative group scope must be saved and audited together. On upgrade,
effective access managers map to Coordinator; arbitrary partial plugin grants
and plugin capabilities inherited from custom WordPress roles are removed fail
closed for deliberate review. The activating user receives a direct bootstrap grant so
the first operator can configure access. WP-CLI activation stores only a
non-authorizing marker for the explicit `--user`; the same operator must return
through HTTPS with a real browser session before the one-hour setup window can
begin.

The `${wpdb->prefix}clm_overseer_groups` table is the sole authorization source
for group scope. Usermeta `clm_overseer_group_scopes` is only a mirror/cache.
Every query of a group-owned row with `group_id` must enforce both a capability
and `Access::user_can_group()` server-side. The congregation boundary is the
deliberate exception: its nullable legacy `group_id` is cleared by schema 1.0.30,
its unique `scope_key` is congregation-wide, and access requires the territory
management capability plus explicit access to every active app group.

## Data lifecycle

Activation creates/upgrades prefixed custom tables without foreign keys. Groups
are created explicitly or provisioned from a migration; no fixed group count is
assumed. Unique indexes enforce one assignee per meeting-part
role, one support assignee per week/role, one cart group and weekday lead per
ISO week, and one first-week afternoon lead per calendar month. Service
schedule writes derive participant group ownership from the locked participant
row and use optimistic versions. Participant/group deletion is blocked while
these assignments reference them. Deactivation only unschedules jobs
and retains data. `uninstall.php` drops tables, roles, capabilities, and scope
metadata only when `clm_overseer_suite_purge_on_uninstall` was explicitly set to
true for that site and `CLM_ALLOW_DATA_PURGE` is set to boolean `true` outside
the database.

The encrypted files of the notice board are in `clm_private_media_parts` and
need no folder.

Private media filenames/storage locators belong inside the encrypted columns in
`clm_private_media`. For visiting-speaker media, define `CLM_PRIVATE_MEDIA_PATH` as an absolute local POSIX
directory outside every web root, owned by the effective PHP user with exact
mode `0700`, and do not use a public uploads path. Its ancestors must be owned
by that user or root and must not be replaceable by another user. Audit metadata is
allowlisted and must never contain personal data, token
values, decrypted payloads, encryption keys, or free-form notes.

The per-site media directory and keyed content fingerprint use distinct,
purpose-separated `CLM_DATA_KEY` subkeys. They deliberately do not depend on
`CLM_TOKEN_KEY`, so revoking invitation/session credentials cannot strand
persistent ciphertext. Daily cleanup also age-gates and reconciles bounded
untracked temp/final files left by a terminated upload worker.

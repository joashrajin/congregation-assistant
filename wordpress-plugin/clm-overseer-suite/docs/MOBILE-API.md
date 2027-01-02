# Connected-device API

The connected-device API is a separate, deliberately narrow trust boundary for
the native Congregation Assistant Android app and the same-origin participant
web app. A participant Android device can read the minimized midweek, support,
service, and weekend public-talk schedule plus that participant's assignments.
The participant web app receives that participant's assignment overview and,
since plugin 0.1.221, the same read-only schedule an Android participant
phone reads. Administrator
access is available on Android and on the same-origin web app: an administrator device can read the minimized schedule
and make narrowly scoped last-minute changes only for scheduling
responsibilities the account currently holds. When an access manager explicitly
links that WordPress account to its participant record, a newly paired
administrator device also receives the same participant-scoped assignment
overview. The account link does not grant a WordPress role, capability, group
scope, or schedule-edit permission.
Exact Coordinator and Service Overseer accounts can also read every active,
non-exception static territory card. An exact Group Overseer can read only
cards whose current durable allocation is `service_group` in one of that
account's verified active groups. Territory access is metadata and saved-card
preview only; Android cannot edit map geometry, reallocate, or add
do-not-call data. Narrow request and completion actions are available to
roles holding the matching scopes, and Coordinator and Service Overseer
devices can approve (creating the assignment) or decline card requests.
The minimized published schedule is a device-scoped projection also available
to Android participant devices and (since plugin 0.1.221) participant web-app
devices; seeing it does not grant a WordPress
administration module or an edit capability the account's fixed role does not
hold.
Emergency data reaches a device in three ways only: an administrator with
`emergency:read` sees one family's contacts (names, relationship, phone
numbers); since plugin 0.1.237 an administrator device whose account holds
`clm_manage_emergency` for the group manages families, members, full
decrypted records, invite links and deletion requests (the `emergency-*`
rows marked `clm_manage_emergency` below, and since plugin 0.1.336 the
`/families` rows, which hold no emergency details; the signed device request stands in
for the WordPress browser session, the capability and group are checked
again under the access lock on every call, and every reveal is audited); and
a family's primary contact (or a member ticked to report for
the family) views and edits that family's own emergency record through
`/self-emergency-info` (since plugin 0.1.213). Field-service reports reach
administrator devices whose account holds `clm_manage_field_service`, and
(since plugin 0.1.226) the publisher connection of a group's overseer or
assistant overseer, for the group he leads only (see
[Group overseers' reports on the publisher connection](#group-overseers-reports-on-the-publisher-connection)).
Beyond that, the API does not expose emergency records, field-service reports,
territory geometry or private fields, participant notes, exports, security
settings, or access-management data.

All production requests require HTTPS. Responses use `Cache-Control: private,
no-store, max-age=0`; every client must apply the same rule to logs, crash
reports, backups, and any local cache containing names or assignments. The
Android app does not block screenshots or the recent-apps preview (since app
0.39.0): a screenshot or the task switcher can show names that are on screen.
The participant web app additionally keeps assignment records in
memory; only while **Keep a saved copy** is on does it save an encrypted,
allow-listed copy of the Overview and (since plugin 0.1.221) the schedule in
IndexedDB, never in local storage, Cache Storage, or the service worker (see
`docs/PARTICIPANT-WEB-APP.md`).

## Pairing flow

1. An authorized connected-device operator opens **Congregation Assistant →
   Privacy & Access → Mobile App** in a current cookie-authenticated WordPress browser session.
   Schedule administrators can create participant and administrator clients.
   An exact Group Overseer without schedule authority can create only a
   territory-authority administrator connection (Android app or web app) for
   cards allocated to that account's verified active groups. Pairing
   authorization also checks the REST
   nonce, the applicable current schedule or territory authority, and
   authoritative group scope. If site-level MFA is configured,
   WordPress or its identity provider applies it while establishing the
   session; there is no second plugin password prompt.
   A WordPress Administrator holding only access-management recovery (no
   operational role) cannot create pairings: recovery stays browser-only.
   The opaque mobile binding is attached when WordPress creates that login
   session. After first enabling or upgrading to this protection, sign out and
   sign in once before creating a pairing; the plugin deliberately does not
   rewrite an older live session.
2. Since plugin 0.1.230 the console has one **Create one-time code**: the
   operator chooses only the person and the device (**Android phone**, or
   **iPhone or iPad** when the site can serve the web app), and WordPress
   decides from the person whether the code is an administrator's or a
   publisher's (see [Who is an administrator](#who-is-an-administrator)).
   Nobody chooses the kind. The people come from
   `GET /wp-json/clm/v1/mobile/pairing-people`, which returns `{people,
   accounts}`:

   - `people`: the active publishers a schedule administrator sees, each
     `{id, displayName, groupLabel, kind, roleLabel?, available, reason?,
     scopes?}`, the same people and keys as the connect links list (below),
     plus `scopes` for an available administrator: exactly the scopes the
     code will carry (`admin_pairing_plan()`), so the page says what it can
     do and checks the answer against it;
   - `accounts`: the Coordinator, Secretary and Service Overseer accounts
     linked to no listed publisher, as administrators,
     `{userId, displayName, kind, roleLabel, available, reason?, scopes?}`.
     The exact Coordinator sees every one; anyone else only his own, so no
     other account is revealed. An account WordPress refuses is listed as
     unavailable with the refusal's words.

   The console then calls `POST /wp-json/clm/v1/mobile/pairings` with
   `{"mode":"auto","clientType":"android"|"web","participantId":"participant-id"}`
   for a publisher, or `{"mode":"auto","clientType":…,"wpUserId":21}` for an
   account: exactly one person (400 otherwise). A publisher's code follows
   the participant rules below and
   [Whom a maker may connect as a publisher](#whom-a-maker-may-connect-as-a-publisher); an administrator's code is made for that
   account with its own plan, by the account itself or by the exact
   Coordinator for anyone else (403 `clm_connect_administrator_forbidden`
   otherwise). A `wpUserId` other than the maker's own is refused that way
   to anyone but the exact Coordinator before the account is read, so the
   answer says nothing about it. For the Coordinator (or the account
   itself), an account that holds none of those roles, or has no
   responsibility the administrator app can use, gets 409
   `clm_pairing_target_unavailable`; an administrator account WordPress
   refuses for its publisher link gets that refusal (409
   `clm_participant_link_inactive` or `clm_participant_link_scope`), and a
   missing account 404 `clm_not_found`. The answer has every key
   below plus `kind` (`publisher` or `administrator`) and, for an
   administrator, `roleLabel`. A territory-only Group Overseer, who has no
   schedule authority, now connects as a publisher and is offered nobody; a
   Group Overseer who coordinates public talks is an administrator (see
   below) and may make his own code.
   `contracts/fixtures/mobile-pairing-codes-v1.json` (`createSince0_1_230`)
   holds the list, the requests, the answers and the refusals.

   Older pages may still send an explicit body, and WordPress makes exactly
   what it names, as before (a schedule administrator chose **Participant
   Android app**, **Participant web app (iPhone/iPad)**, **Administrator
   Android app**, or **Administrator web app (iPhone/iPad)**; a
   territory-authority Group Overseer only the two administrator options,
   which give a territory connection: cards, requests, completion, and
   field-service reports; no schedule). Its answer has no `kind`:

   ```json
   {"mode":"participant","participantId":"participant-id","clientType":"android"}
   ```

   ```json
   {"mode":"participant","participantId":"participant-id","clientType":"web"}
   ```

   ```json
   {"mode":"admin","clientType":"android"}
   ```

   ```json
   {"mode":"admin","clientType":"web"}
   ```

   `clientType` is stored in the grant and checked again during exchange. A web
   grant uses `mode: participant` for assignment overviews or `mode: admin`
   for the administrator web app; an administrator web grant carries the same
   role-derived scopes as the matching Android grant.

   Ordinary participants do not need WordPress accounts. Their one-time grant
   is bound directly to the selected participant record and gives only the
   participant client scopes. A group's overseer or assistant overseer also
   needs no WordPress account to see his group's reports (since plugin
   0.1.226): his ordinary participant connection keeps the same two scopes,
   and the server checks his group leadership on every request. An administrator who also wants **My
   assignments** on the administrator Android app or web app must first use
   **Roles & Access → Linked participant** to select their exact participant
   record. Name or email similarity is never used to guess a link. Link changes revoke
   only administrator grants and devices whose assignment access depends on
   that link, so create a new link-dependent administrator pairing after
   linking, changing, or removing it. Exact territory-authority Group Overseer
   connections are independent of participant links and remain connected; use
   **Mobile App** to disconnect them explicitly when required.
3. Every grant returns one canonical version-2 `pairingPayload`. The valid
   mode/client combinations are `participant`/`android`, `participant`/`web`,
   `admin`/`android`, and `admin`/`web`; unknown values are rejected before a
   grant is created.

   ```json
   {
     "version":2,
     "server":"https://example.org/wp-json/clm-mobile/v1",
     "pairingCode":"one-time-secret",
     "mode":"admin",
     "clientType":"android"
   }
   ```

   `pairingCode` is canonical: an Android grant carries a 43-character
   base64url code (256 bits); since plugin 0.1.221 a web grant carries a
   12-character Crockford base32 code (`0-9` and `A-Z` without `I`, `L`, `O`
   and `U`, 60 bits, drawn with `random_int`), with no dashes. WordPress shows
   a web code grouped as `XXXX-XXXX-XXXX`. If a new code's HMAC is already
   stored, the unique index refuses the insert and a new code is drawn (up to
   five times); the answer always carries the code that was stored.

   For Android, WordPress displays a large QR square plus the mobile server
   address and a grouped manual code. It renders that exact five-field payload
   into a bounded SVG data URI with the plugin's pinned, bundled QR library.
   Generation happens locally in PHP.
   WordPress does not send the payload to a QR website or load a remote image.
   The QR output is validated on the server and again by the console before it
   is placed in an `img` element; raw SVG is never inserted into the page.
   If generation or validation fails, the manual server address and large,
   grouped code remain available.

   The grant works once and expires 24 hours after it is made (10 minutes
   before plugin 0.1.220), unless it is revoked first; only its
   domain-separated HMAC is stored. Since plugin 0.1.220 it is stored with
   `source = 'account_code'`, and its `issuer_session_hash` binds the maker's
   account and password hash (as for a connect link), not the browser session,
   which a 24-hour code would outlive: signing out of WordPress does not end
   it. Exchange is refused if the maker's password changed, the maker was
   deleted, or the maker no longer holds the authority that was needed to make
   that code (a participant code: schedule authority that can see the
   participant's current group; an administrator code for another person: the
   exact Coordinator role; an administrator code for the maker: mobile
   administrator access). Codes made before plugin 0.1.220 (`source = 'code'`)
   keep their binding to the exact issuing session until they expire. Scan the
   square only inside Congregation Assistant, never with an external QR
   scanner or third-party QR service. Send the code (and, for manual Android
   setup, the server address) only to the person it is for, directly (for
   example by WhatsApp or SMS); if it went to the wrong person or may have been
   seen, revoke it under **Waiting one-time codes** (below). A connect link
   (below) is the alternative a participant can open with one tap.

   For the web app, participant or administrator, WordPress shows no QR code
   with the code, and the web app refuses the Android square above. Open the
   canonical app address shown by WordPress in Safari, use **Share → Add to
   Home Screen**, leave **Open as Web App** on if that option is shown, and
   open the installed icon. When the person is with you, complete
   installation before creating the code. Otherwise send them the non-secret
   app address, then send the 24-hour code only to them, directly. The code is
   entered only in that same-origin app, never into another site.

4. A scanned QR selects its bound connection mode automatically. During manual
   Android setup, the user must select the same **Participant** or
   **Administrator** type displayed by WordPress. The Android parser accepts
   only `clientType: "android"`. Administrator pairing requires Android 10 or
   newer and a configured PIN, pattern, or password; the app checks both before
   the one-time grant can be consumed. On Android 10-14 the administrator
   signing key works only within an hour of the last device unlock; on
   Android 15 or newer the key is unavailable while the phone is locked
   instead. Neither adds a prompt before changes. The same-origin web app
   always sends client type web, and the same code box takes either kind of
   code. It sends mode participant first; when WordPress refuses that because
   the code is an administrator code (HTTP 401, without consuming the grant),
   it tries once more with mode admin.

   Each client creates a non-exportable P-256 signing key and sends its base64
   DER SubjectPublicKeyInfo to
   `POST /wp-json/clm-mobile/v1/pair`:

   ```json
   {
     "pairingCode":"one-time-secret",
     "pairingVersion":2,
     "mode":"admin",
     "publicKey":"base64-spki-der",
     "deviceName":"Mary's phone",
     "platform":"android",
     "appVersion":"1.0.0"
   }
   ```

   The code is read as it was hashed when it was made
   (`contracts/fixtures/mobile-web-pairing-codes-v1.json` holds the cases the
   server and the web app share). After spaces of any kind and invisible
   Unicode format marks (Cf, such as direction marks; since plugin 0.1.231) are
   removed, a 43-character base64url code is used exactly as given (Android codes, connect
   links, and web codes made before plugin 0.1.221, which still pair until they
   expire). Anything else is read as a 12-character web code: dashes of any
   kind are ignored, ASCII letters are upper-cased, and `O` reads as `0` and
   `I` or `L` as `1`. Input over 64 bytes, or that is not one of the two
   shapes, is the generic HTTP 401 `invalid_pairing`. The web app sends the
   canonical form.

   This is the exact request-key set: extra or missing keys are rejected. An
   Android app uses Android Keystore and `platform: "android"`; the web app
   sends `platform: "web"` with `mode: "participant"` (or `mode: "admin"` on
   its retry for an administrator code) and uses a non-extractable WebCrypto
   key. `pairingVersion` must be `2`, the mode must
   equal the stored grant mode, and `platform` must equal the grant's
   `clientType`. A web exchange is accepted only from the canonical same-origin
   page with same-origin fetch metadata. A web exchange that sends no
   `Sec-Fetch-Site` header at all comes from a browser too old to send it
   (Safari before iOS/iPadOS 16.4). Since plugin 0.1.236 it gets HTTP 400
   `clm_invalid_request` with a message asking for iOS or iPadOS 16.4 or newer,
   instead of `invalid_pairing`. The check comes after the request shape is
   checked (a malformed code is still a 401 `invalid_pairing`) and before the
   grant is read, so a well-formed valid or wrong code gets the same answer
   and the code is not used up. Like any refusal, the attempt counts against
   the source's pairing allowance and is audited as `mobile.pairing.failed`;
   once the allowance is full, the 429 rules above apply first, as they did
   to the old 401. Any other `Sec-Fetch-Site` value than `same-origin` still gets
   `invalid_pairing`. The exact answer is `oldBrowserRefusal` in
   `contracts/fixtures/mobile-web-pairing-codes-v1.json`.

   WordPress compares the echoed version and mode to the locked grant before it
   inserts a device or consumes the code. A legacy client receives HTTP 426
   `clm_mobile_client_update_required`; a mode, platform, or client-type mismatch is
   rejected without consuming the grant.

5. The response contains the access and refresh credentials exactly once and
   echoes the authoritative mode. The app rejects a different response mode.
   Android stores them with Keystore-backed encrypted storage. The web app
   encrypts them with a non-extractable WebCrypto AES-GCM key in IndexedDB,
   bound to its origin and device ID. Never place credentials in logs,
   analytics, crash reports, URLs, browser local storage, intents visible to
   other apps, or cloud backup.

The access credential expires after 15 minutes. The refresh credential never
expires: a login lasts until the device is disconnected (by an administrator
under Mobile App in WordPress, or from the device itself) or is cut off by the
checks every request makes again (the participant made inactive or departed, a
password change, a lost role, scope or participant link, or a signed reuse of a
retired refresh token). It never ends because the device went unused. Its
`refreshExpiresAt` is always `9999-12-31 23:59:59`, the last time a DATETIME
column can hold; treat it as a timestamp, never as a deadline to warn about.
Before plugin 0.1.183 (schema 1.0.60) a refresh credential expired 30 days after
the last refresh; that upgrade gave every live login the never-expiring value.
WordPress's own device list sends `refreshExpiresAt: null` for such a login and
shows "Never". The shared fixture `contracts/fixtures/mobile-login-v1.json`
holds an Android, a web-app and an administrator login as WordPress sends them;
the plugin's tests check its pairing and renewal answers against it, and the
Android and web-app tests parse it.

A successful refresh rotates both, invalidating the previous refresh credential.
WordPress remembers each retired refresh token for 30 days after it was retired:
a signed refresh with one in that time revokes the device, and an older one is
refused like an unknown token. Every client must serialize refresh attempts.

**Recovering a lost refresh answer.** A refresh can reach WordPress and rotate the
credentials while its answer never reaches the client (a dropped connection, a
killed process, or an administrator phone that locked before it could store the
answer). The server therefore remembers the refresh token each rotation retired
(`previous_refresh_token_hash`) and allows one signed refresh with it while the
credentials that rotation issued have never been used (`refresh_recovery_until`).
Like the login, that window has no time limit since schema 1.0.60 (it was seven
days), so a phone that lost the answer and then lay unused for months still
renews; the device row alone decides it, after the retired token's 30-day
history row is gone. That refresh retires the unused credentials and
issues fresh ones; it is audited as `mobile.refresh.recovered`. The first request
made with the new credentials closes the window. Any other signed use of a
retired refresh token, including the previous one once the new credentials have
been used, still revokes the device. Every request also needs the device's
signature, so a copied token alone cannot use this.

The Android app keeps its credentials and its refresh journal when a refresh's
outcome is unknown, and retries with the same token; only the plugin's own
`401 clm_mobile_auth_failed` answer to a refresh, with a right clock, erases the
connection. Reusing a public key for a second live device is
rejected.

Since plugin 0.1.349 a login check that WordPress could not finish, because a
read or write in the database failed, answers `503 clm_mobile_auth_unavailable`
instead of that refusal. Access is refused all the same and nothing is revoked.
When the failure is in the request counters themselves, the answer is the
`429 clm_rate_limited` described below, which keeps the login too. `401 clm_mobile_auth_failed` means that the
check was finished: no such login, a wrong signature, a request number that was
used before, or a person or account that may no longer use the device. For an
administrator's device WordPress looks a second time, without its cached copy
of the account, before it refuses. A check that was not finished gives back the
device's allowances it had taken. Apps need no change: every Android version
since the recovery above (plugin 0.1.148), and the web app since plugin
0.1.149, keeps its login on a 503 and tries again.

Two renewals with the same token can meet when a phone gives up waiting for the
first and sends a second. If the first one was just stored and nobody has used
its login, the second gets that same 503 and the next try is an ordinary
recovery. A request that was under way during a renewal does not close the
recovery window, and a renewal whose COMMIT went to a replaced database
connection is answered with a 500, because it may not have been stored.

The web app writes its signing and encryption keys to IndexedDB, reads them
back, and exercises both keys before it consumes the one-time grant. This is a
real persistence round trip in the running app, not a guarantee against later
browser or operating-system eviction. It claims a short-lived, owner-bound
enrollment journal before consuming a pairing code, then journals one-use
refresh rotation before the request. Both paths use conditional IndexedDB
updates so a losing or delayed tab cannot erase another tab's connection. The
web app has the same rule as Android: when a refresh gets no answer, any other
answer than that refusal (a `401` or `403` from something in front of WordPress,
a 5xx, an unexpected 2xx, credentials that are malformed or not new), or its
answer cannot be saved, it stores nothing from it, keeps the connection and
later retries with the same refresh token, which the recovery window above
accepts because the new credentials were never stored or used. Only the
plugin's own refusal with a right clock, or a damaged refresh journal, clears
its owned record and requires re-pairing. These controls do not make browser storage equivalent to
Android Keystore:
same-origin script compromise, malicious browser extensions, device
compromise, or browser-profile extraction remain relevant threats. The
participant web client therefore holds no scope of its own beyond
`session:self assignments:self`: since plugin 0.1.221 it reads the read-only
schedule an Android participant phone reads (with no change policy, notice or
manager field) and nothing else of the congregation's. Administrator web access is offered with the same role-derived scopes
as Android, restricted to the site's own HTTPS origin, and every signed
request rechecks live capabilities, scopes, and the participant link; use it
only on a personally controlled device with a screen lock, and disconnect it
when the device is lost, shared, or no longer authorized.

Participant signing and storage keys remain usable after the first post-boot
unlock so an explicitly enabled own-assignment reminder can run while the
screen is locked. Administrator signing and storage keys use Android 15's
unlocked-device-required policy and are unavailable whenever the device locks.
On Android 10-14 the administrator signing key is device-credential bound with
a one-hour validity window after the last unlock, and the storage key follows
the participant policy there. The app asks for no extra confirmation before
changes.
That temporary lock state must prompt the user to unlock; it must never be
treated as credential corruption or consume/replay a refresh credential.

### Who is an administrator

Since plugin 0.1.230 nobody chooses whether a code or link is an
administrator's or a publisher's: the maker picks the person and the device,
and WordPress decides, in WordPress's **Create one-time code** and **Connect
links** and on the Coordinator's or Secretary's phone alike
(`Mobile::connect_person()`, and `connect_account()` for an administrator
account linked to no publisher). Clients only show the decision.

- **Administrator** when the publisher is linked (Roles & Access → Linked
  participant) to an account whose congregation role is the Coordinator, the
  Secretary or the Service Overseer, and `admin_pairing_plan()` accepts that
  account for that same publisher. The code or link then carries that
  account's administrator scopes, plus the publisher's own
  (`assignments:self`) through the link, exactly as a WordPress administrator
  code does, and the device acts as that account.
- **Administrator** too when that account is a Group Overseer who
  coordinates public talks (a valid Public Talk Coordinator duty, which
  needs the account linked to an active elder or ministerial servant), with
  `roleLabel` `Group Overseer`: his phone carries the public-talk scopes
  (`group_overseer_phone_is_territory_only()` is false for him), which a
  publisher's connection cannot. `Mobile::administrator_kind_role()` holds
  the rule.
- **Publisher** in every other case, the old Group Overseer role included
  (since plugin 0.1.226 a group overseer's group reports come through his
  publisher connection), and also a Coordinator, Secretary or Service
  Overseer whose account WordPress refuses (for example one that lost its
  schedule permissions).
- **Who may make an administrator's code or link:** the account itself, or
  the exact Coordinator for anyone. Anyone else, the Secretary included, gets
  403 `clm_connect_administrator_forbidden` ("Only the Coordinator can
  connect another administrator's app."), and the person is listed as
  unavailable with that reason. From a device only an Android administrator
  phone may: the iPhone/iPad administrator web app's key is not
  hardware-backed, so administrators are
  unavailable there (403 `clm_forbidden`). Publishers' codes and links have
  their own rule, below.

### Whom a maker may connect as a publisher

Whoever holds a code can use it himself, and the device then opens what that
publisher may see, read live on every request. So since plugin 0.1.333 nobody
gets a publisher's code or link that opens more than his own role does, with
one exception for the Secretary (`Mobile::publisher_refusal()`):

- **An elder** (`GET /shepherding-calls`): the Coordinator and the Secretary,
  who also make the connect links (`Capabilities::exact_connect_link_role()`).
  The Secretary's own role does not open the notes; he may connect elders all
  the same.
- **A family's contact, or who may report for the family**
  (`GET /self-emergency-info`): a maker with the emergency permissions for the
  family's group, so the Coordinator and the Secretary.
- **A group's overseer or assistant** (the group's field-service reports): a
  maker with the field-service permission for that group. Every role that
  makes codes has it today.
- Everyone may still make his own.

The refusal is 403 `clm_forbidden` with the reason as its message, and the
people lists show that person as `kind` `publisher`, `available` false, with
the same `reason` (`refusals.publisherOpensMore` and `elderAsServiceOverseer` in the
fixtures). Clients from before 0.1.333 already show both. It holds for every
way to make one: `auto`, the older `participant` body (which since then also
refuses another administrator, 403 `clm_connect_administrator_forbidden`),
connect links and a phone's iPhone/iPad codes. It is checked again when the
code or link is used, so one already waiting that its maker could no longer
make answers 401 `clm_invalid_pairing` and is not used up. Devices already
connected are not touched.

### Connect links

A connect link is a pairing grant that travels as a link, so a person
connects without scanning or typing. Only an exact Coordinator or Secretary
may make, list or revoke links, checked on the server for every request; no
mobile scope was added. Since plugin 0.1.230 their administrator devices can
also make a one-time code for an iPhone/iPad web app through the same route
(see [iPhone/iPad codes from a phone](#iphoneipad-codes-from-a-phone)), and a
link or code for an administrator is an administrator's (see
[Administrators' links and codes](#administrators-links-and-codes)).

- WordPress: `GET /clm/v1/mobile/connect-links` returns
  `{people, links, webCodes}`, `POST /clm/v1/mobile/connect-links` with exactly
  `{participantId, clientType: "android"}` returns the link once, and
  `DELETE /clm/v1/mobile/connect-links/{id}` revokes an unused link or code.
  Since plugin 0.1.230 its answer is a new app's:
  `{id, url, expiresAt, participantName, clientType: "android", kind}`, plus
  `roleLabel` for an administrator's link. Making a link needs a live, bound
  browser session (403 `clm_cookie_session_required`), as a one-time code
  does. A page opened before 0.1.230 sends exactly `{participantId}` and reads
  only a publisher's link: it is answered as an app before 0.64.0 is, with a
  publisher's link in the first four keys and, for an administrator, 426
  `clm_administrator_needs_new_app` ("WordPress was updated since this page
  loaded. Reload the page, then create <name>'s link again."); nothing is made
  then. Any other `clientType` is 400.
- Phone (signed, `schedule:read`, administrator device only):
  `GET /clm-mobile/v1/connect-links`, `POST /clm-mobile/v1/connect-links`
  with exactly `{participantId}` or, since plugin 0.1.230,
  `{participantId, clientType}` (201), and
  `POST /clm-mobile/v1/connect-links/{id}/revoke`, which answers the new
  `{people, links, webCodes}`. These call the same server code as WordPress.
- Each row of `links` is `{id, participantId, participantName, groupLabel,
  createdByName, createdAt, expiresAt, usedAt, revokedAt, revokedByName,
  status, clientType, kind, roleLabel?}`, newest first; `status` is
  `waiting`, `used`, `revoked` or `expired`. Since plugin 0.1.230 `clientType`
  says what the row is (`android` for a link, `web` for an iPhone/iPad code),
  `kind` whose it is (`administrator` from the grant's mode, otherwise
  `publisher`), and an administrator's row has `roleLabel`, the role its
  account holds now, while that is still an administrator's role (an account
  that has since become, say, a Group Overseer gets none, and its link can no
  longer connect it as an administrator). `webCodes` says
  whether the site can serve the web app, so a phone offers iPhone/iPad codes
  only then; reading it never fails the list. Clients read a missing
  `clientType` as `android`, a missing `kind` as `publisher` and a missing
  `webCodes` as false, and read named keys only, so older apps ignore them.
- Each person in `people` is `{id, displayName, groupLabel, kind,
  roleLabel?, available, reason?}` since plugin 0.1.230: `kind` as decided
  above, `roleLabel` for an administrator, `available` whether this maker may
  connect him, and `reason` when he may not. Older apps read the first three
  keys only.
- The link is `https://<site>/clm/connect/#c=<43-character code>&r=<url-encoded
  REST path>`, with `&m=a` added for an administrator's link (since plugin
  0.1.230). Browsers never send the part after `#`, so the code does not
  reach the web server or its access logs; WordPress stores only its HMAC, in
  `mobile_pairing_grants` with `source = 'link'`. The page and the REST API
  must share one HTTPS origin, so the link's own website is the one the app
  connects to.
- A link is single use, expires 24 hours after it is made, and is refused
  unless its maker is still an exact Coordinator or Secretary with the same
  password who can see the participant's group: the grant's
  `issuer_session_hash` binds the maker's account and password hash instead of
  a browser session, which a 24-hour link would outlive. Each maker may have at
  most 50 waiting links and iPhone/iPad codes together (429 `rate_limited`).
  Making, using and revoking a link is audited
  (`mobile.connect_link.create`, `.redeem`, `.revoke`, with `source`
  `wp_admin` or `app`, and `kind` `participant:android:link`, or an
  administrator's as below; since plugin 0.1.230 a link or code made on a
  phone is created with that phone's `deviceId`); the link and its code are
  never logged.
- Redeeming uses the ordinary `POST /clm-mobile/v1/pair` exchange with
  `mode: "participant"` and `platform: "android"`, so its rate limit, generic
  errors and the phone's own Keystore key are the same as for a code.
- A publisher's link (`source = 'link'`, `client_type = 'android'`, `mode =
  'participant'`) may be redeemed with `platform: "web"` instead, by the
  installed web app on the same origin. The device then gets the web app's
  publisher scopes (`session:self assignments:self`), not the grant's Android
  ones, and the `.redeem` audit says `participant:web:link`. The link still
  works once, on one device. An administrator's link is refused for `web` in
  either mode (401 `clm_invalid_pairing`, and the grant stays unused). No
  other kind crosses over: a WordPress one-time code for Android works only in
  the Android app, and a web code only in the web app. An older plugin refuses
  every link from the web app.
- `/clm/connect/` is a standalone page (no theme, no `wp_head`) with a
  per-response CSP nonce and `connect-src 'none'`. Its script removes the code
  from the address bar and history and offers
  `intent://connect?server=…&code=…#Intent;scheme=congregation-assistant;package=com.congregation_assistant;S.browser_fallback_url=<Google Play>;end`,
  with `&mode=admin` after the code for an administrator's link (`m=a`), so
  the app pairs in administrator mode; any other `m` value, a second `m`, or
  another key is a changed link the page refuses. For an administrator's link
  the page (and WordPress, when it shows one) asks the person to update the
  app first: an app before 0.64.0 reads only a publisher's link and refuses
  `mode=admin` as an invalid link.
  Naming the package means Chrome starts only Congregation Assistant, never
  another app claiming the scheme. Each congregation runs its own domain, so
  verified App Links are not possible. The app accepts only
  `congregation-assistant://connect`, shows the website, and pairs only after
  a tap; a link can also be pasted under **Advanced**.
- The shared fixture `contracts/fixtures/mobile-connect-links-v1.json` holds
  the link formats and payloads; the server, the WordPress page, the landing
  page and the Android app are each tested against it.

#### iPhone/iPad codes from a phone

Since plugin 0.1.230 (Android app 0.64.0) the Coordinator or the Secretary can
make a one-time code for the iPhone/iPad web app on an administrator device
(a publisher's on any of them; an administrator's on an Android phone only,
see [Administrators' links and codes](#administrators-links-and-codes)). The Android app offers it under More > Connect phones; the
iPhone/iPad administrator web app, which already makes connect links on this
route, may ask for one too. Opening a link cannot do this: iOS keeps a Home
Screen web app's storage apart from Safari's, so a code, or a publisher's
copied link, has to be entered in the installed app. The person gets the web app's address and a code, as WordPress's **Copy
address and code** gives them.

- Request: `POST /clm-mobile/v1/connect-links` with exactly
  `{participantId, clientType: "web"}`. `clientType` is `android` or `web`.
  Anything else, or another key, is 400. The same people as for links may
  ask, from any of their administrator devices (403 for anyone else and for
  participant devices). WordPress's own `POST /clm/v1/mobile/connect-links`
  takes only `clientType: "android"`: WordPress makes web codes under
  **Create one-time code**.
- Answer (201), once, for a publisher: exactly `{id, clientType: "web", kind:
  "publisher", code, appUrl, expiresAt, participantName}` (`createdWeb`).
  `code` is the 12-character Crockford base32 code, without dashes (clients
  show it as `XXXX-XXXX-XXXX`); `appUrl` is the web app's address
  (`Participant_Web_App::app_url()`), on the site's own HTTPS origin.
- A new app (0.64.0) sends `clientType` on every create, `android` or `web`,
  once the list carries `webCodes` (any 0.1.230 plugin), and a link's answer
  then also says `clientType: "android"` and its `kind`
  (`createdPublisherLink`). An app before 0.64.0 sends exactly
  `{participantId}`, and a publisher's link answers exactly its four keys,
  which that app checks; for an administrator it gets 426
  `clm_administrator_needs_new_app` ("Update the app, or make <name>'s code
  on the Mobile App page in WordPress."; older apps show any 426 as "update
  the app"), since it cannot pair in administrator mode from a link, and
  nothing is made.
- The code is an ordinary participant grant for the web app (`client_type =
  'web'`, scopes `session:self assignments:self`) with `source = 'link'`. It is
  drawn as a WordPress web code is (`random_web_code()`, a new code when its
  HMAC is already stored, up to five times) and handled as a connect link: the
  same issuer binding (the maker's account and password, with the connect
  links' hash purpose, rechecked at exchange against the maker's role and the
  participant's group), the same 24 hours, the same 50 waiting per maker
  (links and codes counted together), the same list and the same revoke. It
  is audited as `mobile.connect_link.create`, `.redeem` and `.revoke` with
  `kind` `participant:web:link`; the code is never logged.
- When the site cannot serve the web app (no canonical HTTPS address, the REST
  API on another origin, or plain permalinks: the check a web code made in
  WordPress passes), the request answers 409
  `clm_participant_web_configuration_required` before anything is stored, and
  `webCodes` is false.
- Using it is the ordinary `POST /clm-mobile/v1/pair` exchange from the
  installed web app (`platform: "web"`), with the web app's same-origin rules
  and the short-code guessing limits. The Android app cannot use a web code
  (401 `clm_invalid_pairing`, and the grant stays unused).
- These codes are not WordPress one-time codes: they are never listed under
  **Waiting one-time codes**, and `DELETE /clm/v1/mobile/pairings/{id}`
  answers 404 for them. A used code cannot be revoked (409
  `clm_connect_link_used`): disconnect the device instead.
- The fixture holds the request (`webRequest`), the answer (`createdWeb`),
  the list (`overviewSince0_1_230`) and the exact messages that are shared or
  copied. WordPress and the administrator web app say `Connection code:` before
  the code (`iphoneShareText`). The Android app makes the same message with
  `One-time code:` (`iphoneShareTextFromAndroid`), because the web
  app of plugin 0.1.299 and older reads only that line, and the app and each
  site's plugin are updated separately. The web app of newer plugins
  reads both, and no other line contains `connection code:` or `one-time code:`.

#### Administrators' links and codes

Since plugin 0.1.230 a link or code made for an administrator (see
[Who is an administrator](#who-is-an-administrator)) is an administrator's,
on the phone (`POST /clm-mobile/v1/connect-links` with `clientType`) and in
WordPress's **Connect links**. (WordPress's **Create one-time code** makes a
WordPress administrator code for him instead.)

- Phone answers (201), once: an Android link is `{id, url, expiresAt,
  participantName, clientType: "android", kind: "administrator", roleLabel}`
  (`createdAdminLink`), where `url` ends in `&m=a`; a web code is `{id,
  clientType: "web", kind: "administrator", roleLabel, code, appUrl,
  expiresAt, participantName}` (`createdAdminWeb`). The phone shares a web
  code in the same message as a publisher's (`adminShareTextFromAndroid`).
- The grant is an administrator grant, exactly as a WordPress administrator
  code is: `mode = 'admin'`, the account the device will act as
  (`wp_user_id`), its linked publisher (`participant_id`), and exactly the
  scopes of that account's plan (`admin_pairing_plan()`), computed from that
  account and never from the maker. It is stored, counted, listed and revoked
  as a connect link (`source = 'link'`, at most 50 waiting per maker, 24
  hours, works once), with the connect links' issuer binding. At exchange the
  maker must still have the same password and be an exact Coordinator or
  Secretary who sees the publisher's group, and, as for an administrator
  code, still the exact Coordinator for another person's, or still a mobile
  administrator for his own. The account the device will act as is rechecked
  as for every administrator pairing (its permissions, scopes and
  participant link).
- Made on a phone, it is bound to that phone as well: its
  `issuer_session_hash` covers the maker's account, password and the phone's
  device ID, with its own purpose (`mobile.connect-link-issuer-device`). At
  exchange WordPress accepts it only while that phone is still connected
  (one of the maker's administrator Android phones, not disconnected), so
  disconnecting the phone in any way (WordPress, another phone, the phone
  itself, or a role or duty change) ends every administrator's link and code
  it made: 401 `clm_invalid_pairing`, and nothing is used up. The Connect
  links lists still show such a link or code as waiting until it expires or
  is revoked; it cannot be used. One made in WordPress keeps the account
  binding only, and so do publishers' links and codes made on a phone. No
  schema change: the grant stores only the hash.
- A phone needs no WordPress browser session: its own authority stands in for
  one. The request must come from a signed, live-checked administrator
  Android phone whose account is an exact Coordinator or Secretary, and the
  grant is made under the access-provisioning lock after the phone (401 when
  it was disconnected meanwhile), the maker's role and the person's plan are
  read again, as WordPress does for its codes. The iPhone/iPad administrator
  web app gets 403 `clm_forbidden`.
- Pairing: the Android app (0.64.0) pairs an administrator's link in
  administrator mode (`mode: "admin"`), as its manual **WordPress account**
  setup does, with the same screen-lock rules; a publisher-mode pairing is
  refused with the generic 401 and uses nothing up. The web app cannot use an
  administrator's link (see [Connect links](#connect-links)). It tries
  publisher, then administrator, with the same code, so a web code needs no
  marker.
- Audits: `mobile.connect_link.create` with `kind` `admin:android` or
  `admin:web`, plus `:for_other` when the account is not the maker's,
  `source` (`app` or `wp_admin`), `count` (the scopes) and `target_role` (the
  account's role, when it is someone else's), as WordPress audits its
  administrator codes; `.redeem` and `.revoke` with the same `kind`. Every
  `mobile.connect_link.create` made on a phone (any kind) also names the
  phone (`deviceId`). The code is never logged.
- Revoking works for every kind, as for any link: any Coordinator or
  Secretary who sees the publisher's group may revoke a waiting one.
- The connect links fixture's `combined` section holds the list as the
  Secretary sees it (`overviewAsSecretary`), the requests and answers, the
  app link (`adminAppLink`) and both refusals.

### Waiting one-time codes

Since plugin 0.1.220, WordPress's **Mobile App** page lists the one-time codes
that are still waiting to be used (not used, revoked or expired), so a code
sent to the wrong person can be stopped. These routes are WordPress-only:
phones never receive the codes made in WordPress, and
`GET /clm-mobile/v1/connect-links` lists only connect links and, since plugin
0.1.230, the iPhone/iPad codes made on a phone (`source = 'link'`).

- `GET /clm/v1/mobile/pairings` returns `{codes}`: newest first, at most 200,
  each with `id`, `mode`, `clientType`, `participantName` (participant codes)
  or `personName` (the account an administrator code is for), `groupLabel`,
  `forOther`, `createdByName`, `createdAt` and `expiresAt`. It never returns
  the code, its hash or the issuer binding.
- `DELETE /clm/v1/mobile/pairings/{id}` revokes one waiting code. A used code
  answers 409 `pairing_used` (disconnect the device instead); a code the
  caller may not see, or a connect link, answers 404. Revoking an already
  revoked or expired code changes nothing.
- Who sees and revokes a code: its maker, and anyone who manages such codes
  now. For a participant code that is a schedule administrator who can see the
  participant's group, also for a publisher he may not connect himself; for an
  administrator code, the exact Coordinator or the person the phone is for. Both routes need the WordPress mobile console
  permission and a live, bound browser session; revoking also runs under the
  access-provisioning lock with a fresh permission check.
- Each maker may have at most 50 waiting codes (429 `rate_limited`), counted
  under a lock on the maker's account row; connect links and the iPhone/iPad
  codes made on a phone have their own limit.
- Making and revoking are audited (`mobile.pairing.create`,
  `mobile.pairing.revoke` with `kind` and `source: "wp_admin"`); the code is
  never logged. The shared fixture `contracts/fixtures/mobile-pairing-codes-v1.json`
  holds the list payload; the server and the WordPress page are tested
  against it.

### App connections on an administrator device

Since plugin 0.1.188 (app 0.35.0) an administrator phone, and since plugin
0.1.345 the iPhone/iPad administrator web app, lists and
disconnects the app connections its account may manage on WordPress's
**Mobile App** page, in the app's More > Connect phones. No mobile scope was added:
both routes take `schedule:read`, or `session:self` for a territory-only
Group Overseer's device. The server refuses participant devices (403
`clm_forbidden`), and every account `admin_permission` refuses, as WordPress
does. A plugin before 0.1.345 refuses administrator web apps the same way. The Coordinator is recognised
by his role even when his own publisher is ticked as territory servant (before
0.1.188 that tick made WordPress treat him as a territory servant here, so he
saw and managed only his own administrator devices).

- `GET /clm-mobile/v1/devices` returns `{contractVersion: 1, devices}`: the
  devices `GET /clm/v1/mobile/devices` lists for the same account (the same
  server code, `Mobile::manageable_devices()`), so the Coordinator sees every
  administrator device and the participant devices in his groups, a schedule
  manager the participant devices in his groups and his own administrator
  devices, and a Group Overseer only his own. Each device is
  `{id, mode, platform, deviceName, participantName, ownerName, pairedByName,
  lastSeenAt, connectionStatus, thisDevice}`; the device gets no scopes,
  account IDs or credential times. `thisDevice` marks the device asking.
- `POST /clm-mobile/v1/devices/{id}/revoke` (empty body) disconnects one
  device exactly as WordPress's Disconnect does: under the access lock, the
  account's permission is checked afresh, the device asking is read again (a
  device revoked meanwhile revokes nothing: 401), and the device must still be
  one the account may manage (403 `clm_forbidden`; 404 `clm_not_found` when
  it is gone). The device asking is refused with 409 `clm_current_device`:
  Settings > Disconnect disconnects it. A device already disconnected stays
  as it was (who disconnected it and when) and nothing more is audited; this
  holds for WordPress's Disconnect too. Answers the list after the change.
  Audited as `mobile.device.revoke` with `source` `app` and the asking
  device's `deviceId`; WordPress's own Disconnect now records `source`
  `wp_admin`.
- The app asks twice before revoking a connection or a connect link: a first
  warning says the person is signed out (or the link stops working) at once
  and needs a new connect link or one-time code; the second keeps the revoke
  off until the person's name is typed.
- The shared fixture `contracts/fixtures/mobile-app-connections-v1.json`
  holds the routes, payload and error codes; the server, the Android app and
  the web app are tested against it. An older plugin answers 404 `rest_no_route`, and the
  app says to update the plugin.

### Pairing compatibility and upgrade

The canonical five-field payload is emitted by plugin 0.1.63 and applies to new
enrollments after upgrade. Android app 0.3.2 requires at least that plugin
version and rejects a payload without the exact `clientType: "android"`
binding. Linked-administrator **My assignments** additionally requires plugin
0.1.66, schema 1.0.27, and a fresh administrator pairing after the explicit
account link is saved. Earlier
0.1.62 development branches used incompatible pairing contracts under the same
plugin version number and are not a supported enrollment boundary. Version-1
or incomplete version-2 pairing clients cannot consume a new grant and must
update first.

Already enrolled devices retain their current credentials and scopes until
expiry, revocation, or normal refresh lifecycle checks require re-pairing.
When schema 1.0.26 upgrades an installation older than schema 1.0.25, it reruns
the one-time version-2 cleanup: legacy administrator devices and participant
devices without issuer-session binding are revoked and must be paired again.
Devices and unconsumed grants already migrated to the reviewed schema 1.0.25
contract are preserved.
Devices that need a scope introduced after their original pairing must be
revoked and paired again; upgrading never broadens an existing device's scopes.
This includes administrator devices paired before an account received an
explicit participant link: link the account and the next refresh adds
`assignments:self` without a re-pair. It also includes devices paired before
`territories:cards:read`: the next refresh adds the card scope once the
account is entitled to it.

## Signed requests

Every authenticated request supplies:

- `Authorization: Bearer <access-token>` (or the refresh token only on the
  refresh route);
- `X-CLM-Device-ID: <device-id>`;
- `X-CLM-Timestamp: <10-digit Unix seconds>`;
- `X-CLM-Nonce: <22-86 character random base64url value>`; and
- `X-CLM-Signature: <base64url DER ECDSA signature>`.

Clients may also send the optional unsigned header
`X-CLM-App-Version: <version>` (since plugin 0.1.319 and Android app 0.88.0).
It is not part of the signed string below, is used for display only, and is
stored on the device row only when it matches `/^\d{1,4}(\.\d{1,4}){1,3}$/D`
and differs from the stored value. Missing or invalid values are ignored.

Android creates the signature with
`Signature.getInstance("SHA256withECDSA")` and its non-exportable Keystore
private key. The web client signs with WebCrypto P-256/SHA-256 and strictly
converts the browser's fixed-width `r || s` result to canonical DER before
base64url encoding it. The signed UTF-8 byte string is:

```text
CLM-MOBILE-V1
METHOD
/clm-mobile/v1/route
CANONICAL_QUERY_JSON
SHA256_HEX(EXACT_RAW_BODY)
UNIX_TIMESTAMP
NONCE
SHA256_HEX(EXACT_RAW_BEARER_TOKEN)
```

Rules:

- uppercase the HTTP method;
- use the WordPress REST route beginning `/clm-mobile/v1/`, not the full URL;
- recursively sort JSON object/query keys lexicographically while preserving
  list order;
- encode canonical query JSON without optional whitespace and without escaping
  slashes or Unicode;
- hash the exact request-body bytes (`""` for an empty body);
- use a new cryptographically random nonce for every attempt, including retry;
  and
- keep the device clock within five minutes of the server.

The server verifies the token, live device/participant/account state,
capability, scope, timestamp, ECDSA signature, and one-use nonce. Nonces are
stored as keyed hashes until the complete accepted timestamp window has ended.
That is normally five minutes and is at most ten minutes from receipt when the
device clock is five minutes ahead. Authentication failures are intentionally
generic. Keyed, one-way source-bound abuse limits count malformed,
unknown-token, and invalid-signature attempts. If that shared-source budget is
already full, a request may continue only by proving a current or retired
stored credential with the enrolled device signature. A proved request does
not consume another shared-source failure slot, so phones behind one carrier or
office NAT cannot consume one another's allowance; an unknown credential or
invalid signature remains a generic HTTP 429.

Every such verified-device request must first consume one of three distinct
keyed per-device rolling allowances. A GET or HEAD consumes the read
allowance: 480 requests per 15 minutes. A token refresh consumes the refresh
allowance: 20 per 15 minutes. Every other method consumes the write
allowance: 60 requests per 15 minutes. The allowances do not share slots, so
reading the schedule cannot use up the budget for a save, and a burst of saves
cannot use up the budget for reading or for renewing the phone's credentials. The server checks the allowance for that request
before inserting the one-use nonce or invoking the endpoint, and fails closed
with HTTP 429 if its lock or state is unavailable. Successful requests, nonce
replays, lifecycle denials, and signed retired-token reuse all consume the
allowance for their class (a check that the database could not finish does not); the first proven retired-token reuse still revokes
the device. A second per-device failure ceiling separately limits repeated
expired, revoked, under-scoped, or inactive-target requests. Report and
schedule PDFs (the field service meetings PDF among them) keep their own
allowance of 20 renders per 15 minutes on top of whichever class the request
is.

The unauthenticated pairing exchange has a separate shared-source allowance of
20 failed attempts per 15 minutes. Once it is full, only an exact, indexed,
unexpired and unconsumed pairing grant may continue to the normal row-locked
exchange and all of its session, target, key and single-use checks. Rotating
guesses remain a generic HTTP 429, while one legitimate person behind the same
office or carrier NAT is not locked out by those guesses.

Once that allowance is full, a 43-character code (256 bits) is still looked
up on every try. A 12-character web code (60 bits) is looked up only while the
source has room in a second rolling ceiling of 200 short-code checks per 15
minutes; past it a short code, right or wrong, is a generic HTTP 429 until
slots age out. A short code that pairs gives its slot back. So one source can
have at most 20 + 200 short codes checked per 15 minutes, 21,120 a day. With
60-bit web codes (32^12 = 2^60, about 1.15 × 10^18) and a generous 1,000 live
web codes, the chance of hitting any of them is about 21,120 × 1,000 / 2^60 ≈
1.8 × 10^-11 per day per source (about 6.7 × 10^-9 over a year), and about
1.8 × 10^-6 per day for 100,000 addresses guessing together. The WordPress.com
edge already refuses more than about 10 requests in flight per address. The web
app tries a code as participant and then as administrator, so one mistyped code
uses two of the 20 failures.

Expired nonce rows are purged by an hourly bounded job, with a daily retry. The
retained allowances limit one device to a sustained maximum of 1,920 verified
reads, 240 verified writes and 80 token refreshes per hour, 2,240 in all,
below the 5,000-row
nonce cleanup batch. This relationship bounds the single compromised or
malfunctioning-device case; operators must still monitor unexpected HTTP 429
responses and promptly revoke every affected device if multiple phones are
compromised.

Example canonical query: parameters equivalent to `z=last&a[x]=1&a[y]=2`
encode as:

```json
{"a":{"x":"1","y":"2"},"z":"last"}
```

## Device endpoints

| Method and route | Required scope | Purpose |
| --- | --- | --- |
| `POST /pair` | pairing code | Enroll one P-256 public key |
| `POST /token/refresh` | refresh token + `schedule:read` or `session:self` | Rotate both credentials |
| `POST /disconnect` | `schedule:read` or `session:self` | Revoke the current device |
| `GET /me` | `schedule:read` or `session:self` | Return minimal binding, role label, and expiry state. Since plugin 0.1.226 a participant device whose publisher leads a group now also gets `groupLeader: {groups: [{id, label, role}], canReadReports: true, canEnterMissingReports: true}` (`role` is `overseer` or `assistant`); it is absent, never null or empty, for everyone else and on every administrator device. When leadership cannot be read, `GET /me` answers 500 `clm_internal_error` instead. See [Group overseers' reports](#group-overseers-reports-on-the-publisher-connection). Since plugin 0.1.235 it also carries `canManageShepherding`, true for the Coordinator's administrator device and any current active elder's device (false when it cannot be read); see [Shepherding calls](#shepherding-calls). Since plugin 0.1.239 it carries `privacyNotice: {revision, text, buttonLabel}` only while the congregation's privacy notice is on and the device's person has not yet confirmed reading its current revision; it is absent, never null, in every other case; see [Privacy notice](#privacy-notice). Since plugin 0.1.240 it carries `pioneerHours: true` only when the device's publisher is a current regular pioneer; since plugin 0.1.269 it carries `pioneerHoursAuxiliary: true` instead (never both) when the device's publisher is not a pioneer and has an approved auxiliary pioneer month, or a month that still holds their own hours, in this or the previous service year (see [Pioneer hours](#pioneer-hours)); and `canDecideAuxiliaryPioneer: true` only on an administrator device whose account is exactly the Coordinator, Secretary or Service Overseer (see [Auxiliary pioneer applications](#auxiliary-pioneer-applications)); each is absent, never false or null, in every other case and when it cannot be read. Since plugin 0.1.336 it carries `emergencyInfoRequest` while the device's person is asked to look at their family's emergency information; see [Emergency info request](#emergency-info-request) |
| `POST /privacy-notice/acknowledgement` | `schedule:read` or `session:self` | Since plugin 0.1.239: record that the device's person has read the privacy notice (exact key: `revision`, a whole number). Answers `{acknowledged: true, revision}`; sending it again changes nothing. 409 `privacy_notice_changed` when `revision` is not the current one or the notice is off; 403 `participant_required` on a device with no person. Contract: `contracts/fixtures/mobile-privacy-notice-v1.json` |
| `GET /messages[?board=1]` | `schedule:read` or `session:self` | Return the notice board's notices for this device's person, `canSend`, and `version`. Since plugin 0.1.306 `board=1` gives the whole notices; without it, the short list an older app accepts. Since plugin 0.1.322 `board=1` also says `canPropose` or `canApprove`, each only when true, and since plugin 0.1.330 `textOptional`. See [Notice board](#notice-board) |
| `POST /messages[?board=1]` | `schedule:read` (administrator device) | Post a notice, with its files. An older app's `{body}` still works |
| `PATCH /messages/{id}` | `schedule:read` (administrator device) | Since plugin 0.1.306: change a notice that is showing. Since plugin 0.1.318 it needs the notice's `revision`; see [Notice board](#notice-board) |
| `POST /messages/{id}/pin` | `schedule:read` (administrator device) | Since plugin 0.1.306: pin or unpin a notice (exact key: `pinned`). Since plugin 0.1.329 pinning one unpins the others |
| `POST /messages/{id}/attachments` | `schedule:read` (administrator device) | Since plugin 0.1.306: add one file (exact keys: `fileName`, `mimeType`, `contentBase64` and, since plugin 0.1.318, the notice's `revision`) |
| `DELETE /messages/{id}/attachments/{mediaId}` | `schedule:read` (administrator device) | Since plugin 0.1.306: remove one file. Since plugin 0.1.330 a notice without a text keeps its last one (409 `clm_file_required`) |
| `GET /messages/{id}/attachments/{mediaId}` | `schedule:read` or `session:self` | Since plugin 0.1.306: the file itself (`private, no-store`), only for a person the notice is for |
| `POST /messages/{id}/turn-off[?board=1]` | `schedule:read` (administrator device) | Take a notice off the board |
| `GET /messages/version` | none (HTTPS only) | Return an opaque value that changes whenever anything on the notice board changes |
| `GET /messages/proposals` | `schedule:read` or `session:self` | Since plugin 0.1.322: the notices, and changes to notices, that wait for approval, and those answered in the last 30 days: everybody's for the Coordinator and Secretary, their own for an elder or the Service Overseer; 403 `forbidden` for anyone else. See [Notice board](#notice-board). Contract: `contracts/fixtures/mobile-notice-proposals-v1.json` |
| `POST /messages/proposals` | `schedule:read` or `session:self` | Send a notice, or a change to one, for approval (keys: `id`, `noticeId`, `revision`, `title`, `body`, `category`, `audienceType`, `audienceGroupId`, `isStanding`, `expiryDays`, since plugin 0.1.328 optionally `revises`, and since plugin 0.1.330 optionally `attachments`, the files of a new notice). Answers 201 with the list. Only an elder's device or the Service Overseer's |
| `GET /messages/proposals/{id}/attachments/{mediaId}` | `schedule:read` or `session:self` | Since plugin 0.1.330: a file of one that waits or was not approved (`private, no-store`), for its author and for the Coordinator and Secretary; 404 `clm_not_found` for anyone else, and once it was approved |
| `POST /messages/proposals/{id}/withdraw` | `schedule:read` or `session:self` | Take back one's own notice while it waits. Answers the list |
| `POST /messages/proposals/{id}/approve` | `schedule:read` (administrator device) | Put what waits on the board; only an account that is exactly the Coordinator or Secretary (403 `forbidden` otherwise). Since plugin 0.1.330 with `{attachmentIds}`, the files that were shown, when it has any; otherwise no body. Answers the list |
| `POST /messages/proposals/{id}/decline` | `schedule:read` (administrator device) | Answer "Not approved"; same accounts. Since plugin 0.1.328 optionally `{note}`, the reason (up to 300 characters); before that no body. Answers the list |
| `GET /schedule?from=YYYY-MM-DD&to=YYYY-MM-DD[&classrooms=1][&slips=1][&meetings=1][&drafts=1]` | `schedule:read`, or `session:self` for a participant web-app device only | Return a maximum 120-day minimized schedule. Since plugin 0.1.321, `slips=1` (exactly `1`) adds each open week's `studentSlips` (the text of its S-89 slips) for an administrator device that manages the midweek schedule in every group. An app sends it only when it leaves the slips out of its saved copy, so older apps get none. Since plugin 0.1.221 the route also accepts `session:self` (no new scope); `Mobile::schedule_response()` then answers only a device holding `schedule:read` or a `participant` `web` device with exactly `session:self assignments:self`, which gets the Android participant view. Since plugin 0.1.234, answers also carry `specialEvents` (only `id`, `type`, `label`, `startDate` and `endDate` of the events overlapping the requested range, at most 60; never `notes` or circuit-visit programme fields) and `canManageSpecialEvents` (`true` only for a Coordinator admin device). Every connected publisher sees these titles. Any other device holding `session:self` (a territory-only Group Overseer device, Android or web) gets 403 `mobile_scope_forbidden` before the schedule is read. `classrooms=1` adds the auxiliary classrooms' slots (see [Auxiliary classrooms](#auxiliary-classrooms)). `meetings=1` says that the app knows a week with one cancelled meeting (see [Which meetings an event cancels](#which-meetings-an-event-cancels)). `drafts=1` says that it knows names that wait to be published (see [Schedules that stay a draft](#schedules-that-stay-a-draft)). Shared fixture of the participant view: `contracts/fixtures/mobile-schedule-participant-v1.json` |
| `GET /schedule/slip-pdf?month=&year=&weekId=&partId=&classroom=[&fingerprint=]` | `schedule:swap` | Since plugin 0.1.321: stream one student's S-89 slip as a one-page PDF, for an administrator device that manages the midweek schedule in every group (403 `forbidden` or `congregation_scope_required` otherwise). The values are those of a `studentSlips` row: `{weekId, partId, partNumber, title, classroom, classroomLabel, studentName, assistantName, month, year, message, fingerprint}`, where `month` and `year` are the schedule's (its Monday's) and `classroom` is `main`, `aux_1` or `aux_2`. 409 `slip_changed` when the week was cancelled or is gone, the classroom is no longer used, nobody has the part, or `fingerprint` is sent and the student, assistant or title is another now. At most 60 in 15 minutes per device, counted apart from the other PDFs (429 `rate_limited`). `application/pdf`, `no-store`, never saved by the server; audited as `mobile.schedule.slip_pdf` without names |
| `GET /schedule-drafts[?kind=&month=YYYY-MM]` | `schedule:read` (administrator device) | Since plugin 0.1.329: the months in which names wait to be published, of the schedules this account plans; with `kind` and `month`, that month with the names (see [Schedules that stay a draft](#schedules-that-stay-a-draft)). An older plugin answers 404 `rest_no_route` |
| `POST /schedule-drafts/publish` | the schedule's own: `schedule:swap`, `support-roster:swap`, `service-schedule:swap` or `public-talks:swap` | Since plugin 0.1.329: publish one month of one schedule, exactly `{kind, month, expectedToken}`; answers that month afterwards, with `told`. The phone is rechecked under the access lock (401 `mobile_auth_failed` once disconnected) |
| `GET /overview/admin` | `schedule:read` or `session:self`, then an administrator device | The numbers on an administrator's Overview and More screens: `{contractVersion: 1, today, reports?, attendance?, notices?}`, numbers and dates only (see [The administrator's Overview](#the-administrators-overview)). No parameters and no new scope. A publisher's device holds these scopes too and gets 403 `mobile_scope_forbidden` before anything is read. A block that is left out is not allowed or could not be read, never zero. An older plugin answers 404 `rest_no_route`. Shared fixture `contracts/fixtures/mobile-admin-overview-v1.json` |
| `GET /assignments?from=...&to=...[&undated=1][&compact=1]` | `assignments:self` | Return only the linked participant's assignments and occurrence overview; `undated=1` (since plugin 0.1.232) adds the Date TBD shepherding visits to `shepherdingVisits`; `compact=1` (since plugin 0.1.260) leaves out the five older lists that `overview` replaces (see Participant assignment overview); since plugin 0.1.234, `specialEvents` lists up to 24 upcoming congregation special events within 180 days, with the same fields as on `GET /schedule` (never `notes`) |
| `GET /reports` | `assignments:self` | Return last month's and this month's field service reports for the linked participant and anyone they may report for, with whether each month is `due` and its `dueFrom` date |
| `PUT /reports` | `assignments:self` | Send or correct one of those reports (exact keys: `participantId`, `month`, `year`, `sharedInMinistry`, `bibleStudies`, `auxiliaryPioneer`, `hours`, `remarks`; and, only from a form that has the box, `creditHours`: see [Credit hours](#credit-hours-on-the-monthly-report)) |
| `GET /pioneer-hours[?serviceYear=YYYY]` | `assignments:self` | Since plugin 0.1.240: one service year of the device's own regular pioneer hours, day by day; `{contractVersion: 1, eligible: false}` and nothing else for anyone who is not a current regular pioneer. Since plugin 0.1.269 a client that adds `auxiliary=1` gets an auxiliary pioneer's year instead of that refusal (`mode: "auxiliary"`); a regular pioneer's answer is the same with or without it. From schema 1.0.86 a client that adds `totals=1` gets a special pioneer's or field missionary's year, without a goal (`mode: "totals"`). See [Pioneer hours](#pioneer-hours). Contract: `contracts/fixtures/mobile-pioneer-hours-v1.json` |
| `PUT /pioneer-hours/{date}` | `assignments:self` | Save one day (`YYYY-MM-DD`) of that log, replacing what the day held (keys: `minutes`, `creditMinutes`, `note`, and `creditKind` when there is credit time). Answers the changed month and the year's totals. 403 `pioneer_hours_forbidden` unless a current regular pioneer or, since plugin 0.1.269, an auxiliary pioneer, who can save only in an approved month and without credit time |
| `DELETE /pioneer-hours/{date}` | `assignments:self` | Delete one day of that log; a day with no entry answers the same way. An auxiliary pioneer can delete in an approved month, and their own days in a month that is no longer approved |
| `PUT /pioneer-hours/goal/{period}` | `assignments:self` | Since plugin 0.1.269: an auxiliary pioneer chooses the goal of one approved month (`period` is `YYYY-MM`; body exactly `{"goalHours": 30}` or `{"goalHours": 15}`). Answers the changed month and the year's totals. 400 `pioneer_hours_goal_not_changeable` for a regular pioneer |
| `POST /pioneer-hours/carry-forward` | `assignments:self` | Since plugin 0.1.275: move a month's left-over minutes to the 1st of the next month (exact keys: `year`, `month`). Answers the changed target month, its service year's totals, `carriedMinutes` and `targetDate` |
| `GET /auxiliary-pioneer` | `assignments:self` | Since plugin 0.1.240: the device's own application form for auxiliary pioneer service: whether its publisher may apply (`eligible`, `reason`), the months offered now (`openMonths`), and their recent applications. See [Auxiliary pioneer applications](#auxiliary-pioneer-applications). Contract: `contracts/fixtures/mobile-auxiliary-pioneer-v1.json` |
| `POST /auxiliary-pioneer` | `assignments:self` | Apply for one offered month (exact keys: `year`, `month`, `continuous`, `declared`). Answers 201 with the form and the `application` |
| `POST /auxiliary-pioneer/{id}/withdraw` | `assignments:self` | Withdraw the publisher's own application while it is waiting |
| `GET /auxiliary-pioneer/applications` | `schedule:read` (administrator device) | The applications waiting for an answer (for this month or a later one) and those answered in the last 60 days; only an account that is exactly the Coordinator, Secretary or Service Overseer (403 `auxiliary_pioneer_forbidden` otherwise). The approver's own waiting application carries `own: true` |
| `POST /auxiliary-pioneer/applications/{id}/approve` | `schedule:read` (administrator device) | Approve a waiting application; same accounts, never one's own (403 `auxiliary_pioneer_own_application`). The applicant's record and the month are checked again (409 `auxiliary_pioneer_not_eligible`, 409 `auxiliary_pioneer_month_passed`). Answers the lists, the `application` and, when it asked for continuous service, `continuousPending` or `continuousSet` |
| `POST /auxiliary-pioneer/applications/{id}/decline` | `schedule:read` (administrator device) | Decline a waiting application ("Not approved"); same accounts, never one's own |
| `GET /territory-cards` | `territories:cards:read` | List metadata for every currently authorized static card |
| `GET /territory-cards/{territoryId}` | `territories:cards:read` | Return one metadata-only card detail and saved-preview reference |
| `GET /territory-cards/{territoryId}/preview` | `territories:cards:read` | Stream the exact saved 1600 x 800 JPEG on demand |
| `POST /territory-cards/{territoryId}/complete` | `territories:complete` | Stamp completion on the caller's open assignment for one card |
| `GET /territory-requests` | `territories:request` | List the device groups' card requests with decision state, plus each group's requestable cards and current holders |
| `POST /territory-requests` | `territories:request` | Request a specific card issued by that group, or any available card for one group |
| `POST /territory-requests/{id}/approve` | `territories:manage` | Approve an open request by creating its assignment (service year and date default server-side) |
| `POST /territory-requests/{id}/decline` | `territories:manage` | Decline an open request |
| `GET /field-service[?month=&year=][&groupId=][&includeInactive=1]` | `field-service:read`, or `assignments:self` for a group leader | Return one month of field-service reports for the device's groups; each row carries the publisher's `pioneerStatus` (so Hours is offered only to pioneers or once Auxiliary pioneer is ticked) and `participantActive` (since plugin 0.1.223, app 0.61.0; absent before: `true`). With `includeInactive=1` (since plugin 0.1.223; app 0.61.0 and the iPhone/iPad web app send it) inactive non-departed publishers (Active off, no last day) who have not reported are included too, and every inactive publisher comes after the active ones in each group, with `participantActive: false`, so they can still report. Without it the answer is as before 0.1.223 (apps before 0.61.0 show no Inactive label): an inactive publisher is listed only with a saved report for the month, and rows stay in surname order. Without `month` and `year` (since plugin 0.1.186) it returns the latest month whose reports are due, last month, by the same rule and site time zone as `GET /reports`' `due` (`Self_Reports::latest_due_period()`); the answer's `month` and `year` say which, and the Field service screens on administrator phones (app 0.32.2) and in the iPhone/iPad web app open on it. Only one of the two is refused (400 `invalid_request`), as a missing month always was before 0.1.186, so app 0.32.2 and the web app then ask for the device's own month, as earlier versions did; the app remembers that answer for the connection for an hour. Older apps always send both. Since plugin 0.1.204 the answer also carries `canManageFieldServiceMeetings`, the same flag as `GET /schedule`'s (absent before: false), because a Group Overseer's territory-only phone has the field-service scopes but no `schedule:read`; the apps OR the two. Since plugin 0.1.226 every row carries `canEdit` (always `true` on the administrator path; on a group leader's path `true` only for a row with no saved report, `id` null, in last month or this month in the site time zone, and `false` on every row of any other month; clients read a missing one as `true`), since plugin 0.1.333 the rows that `POST /field-service/remind` can remind carry `canRemind: true` (absent on every other row), and the route also accepts `assignments:self` for a group leader's publisher connection (see [Group overseers' reports](#group-overseers-reports-on-the-publisher-connection)) |
| `PUT /field-service` | `field-service:write`, or `assignments:self` for a group leader | Save or clear a bounded batch of monthly field-service reports. A group leader's publisher connection only fills in missing reports in his group, for last month or this month (409 `report_month_closed` otherwise), under the rules of `PUT /reports` and with no remarks (400 `remarks_not_allowed`). Since plugin 0.1.340 each report may carry `expectedUpdatedAt`, the `updatedAt` its row was read with (null: no report was there). When a report in the batch was sent, changed or cleared since, nothing is saved: 409 `report_changed`, with `data.participantIds`. Without the key it saves over whatever is there, as before. WordPress and the web app send it; the Android app does not yet |
| `POST /field-service/remind` | `field-service:write`, or `assignments:self` for a group leader | Since plugin 0.1.333 (app 0.97.0): put a reminder in the Inbox of publishers whose report is due and not in yet (exact keys: `month`, `year`, `participantIds`, up to 250). Only last month (409 `report_month_closed` otherwise). Answers `{sent, skipped, rateLimited, results}`, each result `{participantId, status}` with `status` `sent`, `rate_limited` (reminded of that month in the last 24 hours, by anybody), `no_app` (no connected app, so no Inbox), `already_reported`, `inactive` or `self`. Audited as `field_service.remind` with the groups, the month and how many, never a name. The WordPress console uses `POST /clm/v1/field-service/remind`, with the same rules Since plugin 0.1.344 a row of `GET /field-service` that is due also says `remindStatus`: `ready`, `reminded` (in the last 24 hours, by anybody) or `no_app`; only `ready` also has `canRemind`. |
| `GET /field-service/report?month=&year=[&groupId=]` | `field-service:read`, or `assignments:self` for a group leader | Stream the month's saved reports as a PDF (one bordered sheet per group, in the secretary's layout) on demand: one group, or every group the device may report on. `application/pdf`, `no-store`, served once on this exact route like the territory preview. It reads through `Field_Service::list()` with `$include_inactive = false` (so unreported inactive publishers stay off the printed PDF while inactive publishers who saved a report remain included, in surname order), rechecks the field-service capability and group scope per request, and writes a metadata-only `mobile.field_service.report_pdf` audit event. No new scope exists for it: older apps reject unknown scopes on refresh. A device may prepare 20 per 15 minutes (429 `rate_limited`), and a selection over 1,200 publishers, 40 groups or about 60 pages answers 413 (choose one group) |
| `GET /attendance?month=&year=` | `schedule:read` or `session:self`, then `attendance:read`, an active elder's device, or an attendant's (below) | Return one month's midweek and weekend meetings as `{month, year, meetings, graphs}`, each meeting `{kind, weekStart, date, attendance, skipped, manualSkip, skipReason, automaticSkip, automaticReason, circuitVisit}`. `graphs: true` (since plugin 0.1.181) says the plugin also answers the two graph routes below; an older plugin leaves it out. Since plugin 0.1.307 also `split: true` and each meeting's `inPersonAttendance`, `onlineAttendance` and `onlineExpected` (see below) |
| `PUT /attendance` | `schedule:read` or `session:self`, then `attendance:write`, an active elder's device, or an attendant's (below) | Record, skip or clear up to 20 meetings of one month: exactly `{month, year, meetings}`, each meeting exactly `{kind, weekStart, attendance, skipped, skipReason}`, or since plugin 0.1.307 the same with `inPersonAttendance`, `onlineAttendance` and `expected`. Answers the month as `GET /attendance` does, `graphs` included |
| `GET /attendance/service-year[?serviceYear=YYYY]` | `schedule:read` or `session:self`, then `attendance:read` or an active elder's device | One service year's S-88 monthly averages, exactly as WordPress's Meeting attendance page reads them, plus `currentServiceYear` (the congregation's): `{serviceYear, months, averageAttendanceMonth, currentServiceYear}`; since plugin 0.1.311 each kind of a month also has `inPerson` and `online` (see below). Without `serviceYear`, the current one; otherwise 2000–2200 (400 `invalid_request`). Since plugin 0.1.181 (app 0.30.0); an older plugin answers 404 `rest_no_route` |
| `GET /attendance/recent` | `schedule:read` or `session:self`, then `attendance:read` or an active elder's device | Every meeting of the last 12 months up to the congregation's today, for the graph: `{today, from, to, meetings}`, each meeting `{kind, weekStart, date, attendance, skipped, circuitVisit}`, and since plugin 0.1.311 also `inPersonAttendance` and `onlineAttendance`. No parameters. Since plugin 0.1.181 (app 0.30.0); an older plugin answers 404 `rest_no_route` |
| `GET /attendance/memorial?year=YYYY` | as `GET /attendance` | Since schema 1.0.85: attendance and partakers at one year's Memorial, 2000–2200 (see [Attendance at the Memorial](#attendance-at-the-memorial)). An older plugin answers 404 `rest_no_route`, and leaves `memorial` out of `GET /attendance` |
| `PUT /attendance/memorial` | as `PUT /attendance` | Save that year's Memorial: exactly `{year, date, inPersonAttendance, onlineAttendance, partakers, expected}`. Answers as the `GET` does |
| `GET /participants` | `participants:read` | Return the directory of current publishers (names and groups; gender too for `participants:write` devices). Current means active and not past the last day: a leave date is the inclusive last day in the site's time zone, so someone whose leave date has passed is left out even while their Active tick is still on (since plugin 0.1.193) |
| `POST /participants` | `participants:write` | Create a publisher: exactly names, group and `gender` (`M` for a brother, `F` for a sister), which the Android app and the iPhone/iPad admin web app make the person choose. Afterwards gender is changed only in WordPress |
| `PATCH /participants/{id}` | `participants:write` | Update a publisher's names or group. Gender (brother or sister) is changed only in WordPress: a `gender` equal to the stored one is ignored (older apps send it back with every edit), a different one is refused with 403 `gender_wordpress_only` |
| `GET /families` | `emergency:read` (`clm_manage_emergency`) | Since plugin 0.1.336 (app 0.99.0): the Families tab. Every family with its members (`{groups, families}`), without the notes and without anything from an emergency record; see [Families](#families) |
| `GET /families/{id}` | `emergency:read` (`clm_manage_emergency`) | One family as in the list, with its `notes` (null when there are none); audited |
| `POST /families` | `emergency:read` (`clm_manage_emergency`) | Create a family (`groupId`, `name`, `notes`, `members`); 201, answers as the detail |
| `PATCH /families/{id}` | `emergency:read` (`clm_manage_emergency`) | Change a family's name, group, notes or members; answers as the detail |
| `POST /families/{id}/delete` | `emergency:read` (`clm_manage_emergency`) | Delete a family with its emergency record and invite links (`{success: true}`) |
| `GET /emergency-families` | `emergency:read` | Return emergency family summaries (`{canManageEmergency, groups, families}`) |
| `GET /emergency-families/{id}/contacts` | `emergency:read` | Return one family's contacts read-only (`familyId`, `familyName`, `household`, `emergency`, `updatedAt`); emails, addresses and notes stay in WordPress; every read is audited |
| `GET /emergency-participants` | `emergency:read` (`clm_manage_emergency`) | Return current publishers across the user's groups to choose the members of a family from (Secretary & Coordinator; since plugin 0.1.237, app 0.68.0) |
| `POST /emergency-families` | `emergency:read` (`clm_manage_emergency`) | Create a family with optional notes and linked members (`groupId`, `name`, `notes`, `members`) |
| `GET /emergency-families/{id}` | `emergency:read` (`clm_manage_emergency`) | Return one family's details (`notes`, `members`, `record` metadata, and `invites`) |
| `PATCH /emergency-families/{id}` | `emergency:read` (`clm_manage_emergency`) | Update a family's name, group (when no dependent data conflicts), notes, or linked members; with `expectedUpdatedAt` as for [Families](#families) |
| `POST /emergency-families/{id}/delete` | `emergency:read` (`clm_manage_emergency`) | Delete a family with its emergency record and invite links |
| `PUT /emergency-families/{id}/record` | `emergency:read` (`clm_manage_emergency`) | Create or update a manual encrypted emergency record of a family (`{payload}`, and since plugin 0.1.342 `expectedUpdatedAt`: the record's `updatedAt` as it was opened, null when there was none; 409 `stale_row` when the family itself or another overseer saved one since); refuses with 409 `public_record_immutable` when consent evidence is present |
| `GET /emergency-records/{id}` | `emergency:read` (`clm_manage_emergency`) | Decrypt and return one full emergency record (`payload`, consent provenance, timestamps); audited |
| `POST /emergency-records/{id}/delete` | `emergency:read` (`clm_manage_emergency`) | Delete an encrypted emergency record |
| `POST /emergency-families/{id}/invites` | `emergency:read` (`clm_manage_emergency`) | Create the secure link with which a family enters its own emergency information (`label`, `expiresAt`, `maxUses`). `expiresAt` is a plain `YYYY-MM-DD` date, the last day the link works, from today up to 30 days ahead (400 `invalid_expiry` outside that; 14 days ahead when left out); `maxUses` is 1 to 10 (1 when left out). Answers `{id, token, link, expiresAt, maxUses}` once; the link is never returned again. 409 `active_invite_exists` while the family has an active invite; 409 `privacy_policy_required` until the site has a published Privacy Policy |
| `POST /emergency-invites/{id}/revoke` | `emergency:read` (`clm_manage_emergency`) | Revoke an open emergency invite |
| `GET /emergency-deletion-requests` | `emergency:read` (`clm_manage_emergency`) | List emergency record deletion requests across the user's groups (`{requests: [{id, familyId, groupId, status, requestedAt, createdAt, resolvedAt, resolvedBy}]}`). `familyId` can be null, here and in the detail below, so clients must not require it |
| `GET /emergency-deletion-requests/{id}` | `emergency:read` (`clm_manage_emergency`) | Decrypt and return one deletion request (`payload`, `status`, timestamps); audited |
| `POST /emergency-deletion-requests/{id}/resolve` | `emergency:read` (`clm_manage_emergency`) | Resolve a deletion request and optionally delete the family's current record (`{deleteRecord}`). Contract for all the `clm_manage_emergency` rows above (answers, request bodies and limits): `contracts/fixtures/mobile-emergency-management-v1.json` |
| `GET /self-emergency-info` | `assignments:self` | The emergency record of the device's own family: `{familyId, familyName, hasFamily, canEdit, hasRecord, payload, updatedAt}`. Only the family's primary contact, or a member ticked to report for the family, gets `canEdit: true`, the ten-field `payload` (empty fields are null) and `updatedAt`; any other member gets `payload` and `updatedAt` null (`hasRecord` still says whether one exists); someone in no family gets `hasFamily: false`. The publisher must be current (active, leave date not passed; 403 `participant_required`). Consent evidence never leaves WordPress. Every read is audited without content (`mobile.emergency.self_read`). Contract: `contracts/fixtures/mobile-self-emergency-info-v1.json` (since plugin 0.1.213) |
| `PUT /self-emergency-info` | `assignments:self` | Save that record: exactly the ten payload fields plus `expectedUpdatedAt` (the GET's `updatedAt`, null when there was no record). 409 `stale_row` when the record changed since; 403 `emergency_not_primary` for a member who may not edit; 409 `emergency_no_family` when the publisher is in no family (the phone never creates one: the group overseer adds the family). Saved as `source=publisher_app`; consent evidence from the public form is kept, so correction invitations keep working. Answers as the GET. Audited without content (`mobile.emergency.self_write`) |
| `POST /self-emergency-info/confirm` | `assignments:self` | Since plugin 0.1.336 (app 0.99.0): say that the record is still right, exactly `{expectedUpdatedAt}`. Answers `{confirmed: true, familyId, updatedAt}`; see [Emergency info request](#emergency-info-request) |
| `GET /parts/{id}/candidates?role=...[&classroom=...][&includeSameWeekConflicts=1]` | `schedule:candidates` | Return eligible replacements; reviewed same-week conflicts are opt-in. Without `classroom` the main hall is meant. Since plugin 0.1.316 (app 0.87.0) each has, looking back six months from the week: `lastAssignedForPartType` (when they last had this kind of part in this role), and, when someone has the other half of the part, `counterpartName`, `counterpartPairCount` and `lastPairedWithCounterpartDate`. `counterpartPairCount` is null when nobody has the other half, and `counterpartName` is null when that person has left the congregation (inactive, or past their leave date) or is in none of the account's groups. Contract: `contracts/fixtures/mobile-outline-and-part-history-v1.json` |
| `PUT /assignment-slots` | `schedule:swap` | Create, replace, or clear one assignment slot. Without `classroom` the main hall is meant |
| `GET /service-schedule/candidates?kind=...&date=...` | `service-schedule:candidates` | Return eligible service groups or appointed participants |
| `PUT /service-schedule/assignment-slots` | `service-schedule:swap` | Replace or clear one versioned service-schedule slot |
| `GET /support-roster/candidates?weekId=...&role=...` | `support-roster:candidates` | Return basic-eligible support publishers (conflicts enforced on write). Since plugin 0.1.351 each also says when he last had a support duty; see [Recent weekend and support duties](#recent-weekend-and-support-duties) |
| `PUT /support-roster/assignment-slots` | `support-roster:swap` | Assign, replace, or clear one support slot with holder comparison |
| `GET /public-talks/{id}/candidates?role=...` | `public-talks:candidates` | Return eligible local speaker, chairman, or reader candidates; of a livestream (since plugin 0.1.337) `opening_prayer` or `closing_prayer`, and nothing else. Since plugin 0.1.351 each also says when he last had a weekend duty; see [Recent weekend and support duties](#recent-weekend-and-support-duties) |
| `PUT /public-talks/{id}/assignment-slot` | `public-talks:swap` | Replace or clear one versioned weekend public-talk assignment; a local speaker may replace a visiting one. Since plugin 0.1.337 also `opening_prayer` and `closing_prayer` of a livestream; a speaker, chairman or reader for a livestream is refused (409 `talk_assignment_conflict`). Since plugin 0.1.351 only who gets a role is checked for his approval and away dates: a brother who keeps another role that day, and is away by now, does not stop the change |
| `POST /public-talks/{id}/hospitality` | `assignments:self` | Offer (`{"offer": true}`) or withdraw your own offer (`{"offer": false}`) to host a visiting speaker; the first offer wins |
| `GET /public-talks/schedule-pdf?month=&year=[&months=]` | `public-talks:swap` | Stream the public talk schedule PDF that WordPress's Public Talks export makes, for 1, 2 or 3 months (`months`, default 1) from that month: one row per weekend meeting. `application/pdf`, `no-store`, served once on this exact route like the field-service report. The scope's live permission (or a valid Public Talk Coordinator duty) is checked again, `Public_Talks::between()` checks it once more, and a metadata-only `mobile.public_talks.schedule_pdf` audit event is written. It shares the field-service report's allowance of 20 PDFs per device per 15 minutes (429 `rate_limited`). Since plugin 0.1.182 (app 0.31.0): the app offers it only when `/schedule` says `canExportPublicTalks`; an older plugin answers 404 `rest_no_route` |
| `GET /public-talks/speakers?date=YYYY-MM-DD` | `public-talks:candidates` | Return `{candidates, chairmen, readers}` for a new talk on that date: the local speakers, approved chairmen and Watchtower readers eligible and free that day. Each is `{id, displayName, workedPreviousWeek, onSupportRoster}`; a brother on that Sunday's support roster is listed, marked, and may be chosen. Since plugin 0.1.325 a chairman and a reader also have `conductsWatchtower`: he conducts the Watchtower study that day, so choosing him is refused until another conductor is chosen. A local speaker has `alsoConductsWatchtower` instead: he may do both, and the app only says so. Since plugin 0.1.337 also `prayers`: who may pray at a livestream that day; without that list an app offers no livestream. `talkId`, also since plugin 0.1.337, is the talk that a livestream takes the place of: whoever has a part in it is then listed too. Since plugin 0.1.351 each also says when he last had a weekend duty; see [Recent weekend and support duties](#recent-weekend-and-support-duties) |
| `GET /public-talks/conductor-candidates?date=YYYY-MM-DD` | `public-talks:candidates` | Since plugin 0.1.325. Who may conduct the Watchtower study on that weekend: `{date, conductor, regularName, candidates}`. `conductor` is the one in `weekends` of `GET /schedule`; each candidate is `{id, displayName, regular, duty, givesPublicTalk, onSupportRoster}`, where `duty` is `chairman`, `watchtower_reader` or null: a brother with a duty is listed, but choosing him is refused. `givesPublicTalk` is only a note: he is the local speaker that day and may do both. 409 `conductor_not_set` without a regular conductor, 409 `conductor_no_meeting` on a date without a weekend meeting, 400 `conductor_date_past` |
| `PUT /public-talks/conductor` | `public-talks:swap` | Since plugin 0.1.325. Choose who conducts on one weekend: `{date, participantId, expectedVersion}`. `participantId` null means the regular conductor. Answers `{conductor}`. 409 `talk_assignment_conflict` when he is the chairman or the reader that day, 409 `talk_assignee_ineligible` when he is away or no longer an elder, 409 `version_conflict` when somebody else changed it meanwhile |
| `POST /public-talks` | `public-talks:swap` | Add a talk from a phone that manages public talks: `{date, talkNumber, title, songNumber, speakerParticipantId, speaker, hasMedia, speakerStays}`, plus optional `chairmanParticipantId` and `watchtowerReaderParticipantId` (null or omitted: chosen later) and, for a visiting speaker, `hospitalityGroupIds` (since plugin 0.1.192). A local talk sends `speakerParticipantId` (from `/public-talks/speakers`) and `speaker: null`; a visiting one sends `speakerParticipantId: null` and `speaker: {name, congregation}`. Neither is refused (400 `local_speaker_required`), both too (400 `invalid_speaker`). Refuses a past date and a date with a talk that is not cancelled (409 `talk_date_taken`). Answers 201 with `{talk}`. Since plugin 0.1.337 a livestream is exactly `{kind: "livestream", date, title, openingPrayerParticipantId, closingPrayerParticipantId}`; see [A livestream from the branch office](#a-livestream-from-the-branch-office) |
| `GET /hall-duties` | `schedule:read` or `session:self` | The hall cleaning and gardening plan (optional `from` and `weeks`, 26 weeks from this week by default), this device's own group, and whether it may edit |
| `PUT /hall-duties` | `schedule:read` or `session:self` | Save weeks of the plan (`{"weeks": [...]}`); only the Coordinator's phone or a cleaning coordinator's device |
| `POST /hall-duties/fill` | `schedule:read` or `session:self` | The rotation helper: fill unplanned weeks with a repeating pattern, exactly `{from, weeks, duties, pattern}`; answers the plan from `from` plus `filled`; hall editors only. Since plugin 0.1.200 |
| `GET /hall-duties/rota-pdf[?from=&weeks=]` | `schedule:read` or `session:self` | Stream the hall rota PDF (`clm-hall-rota-<Monday>-<n>-weeks.pdf`), congregation names only, served once on this exact route; hall editors only. Since plugin 0.1.200 |
| `GET /field-service-meetings[?from=&to=&wholeCongregation=1&monthly=1&groupTurns=1]` | `field-service:read` | Meetings for field service as the manager screens show them: `{today, from, to, canManageAllGroups, groups, arrangements, meetings, candidates}` for the account's own active groups, with `wholeCongregation=1` (since plugin 0.1.207) the whole congregation's (`groupId` 0) too, with `monthly=1` (since plugin 0.1.219) the monthly meetings and their dates too, and with `groupTurns=1` (since plugin 0.1.334) meetings whose groups take turns, with `groupTurnsSupported: true` and `now`, the congregation's time of day (today to six weeks on by default, at most 120 days: 400 `range_too_long`). Administrator devices whose account holds `clm_manage_field_service` now; otherwise 403. Since plugin 0.1.204 (app 0.45.0); see [Meetings for field service](#meetings-for-field-service) |
| `PUT /field-service-meetings/arrangements` | `field-service:write` | Add a repeating meeting (no `id`) or change one (`id` and `rowVersion`): keys `id, rowVersion, groupId, weekday, startTime, locationLabel, conductorParticipantId, zoomUrl, locationNotes, conductorRotation, rotationStartDate, type, repeat, monthWeek, groupTurns, groupTurnsStartDate` (`type`, `repeat` and `monthWeek` since plugin 0.1.219, the last two since 0.1.334); answers the arrangement. The phone is rechecked under the access lock, since a change of weekday, repeat or week of the month removes coming stored dates (401 `mobile_auth_failed` once disconnected) |
| `POST /field-service-meetings/arrangements/{id}/delete` | `field-service:write` | Retire a repeating meeting and its stored dates: exactly `{rowVersion}`; answers `{success: true}`. The phone is rechecked under the access lock (401 `mobile_auth_failed` once disconnected) |
| `PUT /field-service-meetings/dates` | `field-service:write` | Change or cancel one date of a repeating meeting (`arrangementId` and `date`), add a one-off meeting (no `arrangementId`), or change a stored date (`overrideId` and `rowVersion`, also `status: "scheduled"` to restore a cancelled date that has `detailsChanged`); a one-off may carry `type` (since plugin 0.1.219), and a date that is cancelled where groups take turns `turnMovesOn` (since 0.1.334), and a date of such a meeting `turnGroupId`, whose turn the person was shown; answers the meeting |
| `POST /field-service-meetings/dates/{overrideId}/delete` | `field-service:write` | Remove a stored date: the repeating meeting comes back, a one-off is deleted. `{rowVersion}`, where groups take turns also `turnGroupId` as above (since 0.1.334); answers `{success: true}`. The phone is rechecked under the access lock |
| `GET /field-service-meetings/schedule-pdf?month=&year=[&months=]` | `field-service:read` | Stream the field service meetings PDF that WordPress's Field Service Meetings page downloads, for 1, 2 or 3 months (`months`, default 1) from that month, never a date before today (`clm-field-service-meetings-YYYY-MM.pdf`, or `…-YYYY-MM-to-YYYY-MM.pdf`). Administrator devices whose account holds `clm_manage_field_service` now (403 `forbidden` otherwise, also for an account with no active group, which the managing screen refuses too); it lists that account's own groups and the whole congregation's meetings. A period that is already past is 400 `invalid_period`, checked before the phone's PDF allowance is spent (429 `rate_limited` once that is used up). Since plugin 0.1.219 (app 0.59.0) |
| `GET /shepherding-calls[?from=&to=&undated=1]` | `schedule:read` or `session:self` | Shepherding calls with visitors, visited publishers/families and notes, plus the publishers who can be visited (`firstName`, `lastName`, `familyId`, `familyName`) and the brothers who can visit: `{today, from, to, canDelete, calls, households, visitors}` (365 days back to 180 days on by default, at most 550 days). Date TBD calls (`visitDate: null`) are included only with `undated=1` (since plugin 0.1.232), so older apps never receive them. Allowed for administrator accounts holding `clm_manage_shepherding` (Coordinator, `canDelete: true`, every call) or any linked active elder on an administrator or participant device (`canDelete: false`, without the calls that visit him or him among `households`, since plugin 0.1.235, app 0.67.0); otherwise 403 `shepherding_forbidden`. Since plugin 0.1.204 (app 0.45.0; updated plugin 0.1.235, app 0.67.0); see [Shepherding calls](#shepherding-calls) |
| `GET /shepherding-calls/overview` | `schedule:read` or `session:self` | When each publisher was last visited: `{today, dueAfterMonths, ownFamilyLeftOut, skipUntil, publishers}`, never notes. The same callers and refusals as `GET /shepherding-calls`. Since plugin 0.1.323 (app 0.91.0); an older plugin answers 404 `rest_no_route`; see [Shepherding calls](#shepherding-calls) |
| `PUT /shepherding-calls/skips/{publisherId}` | `schedule:read` or `session:self` | Skip a publisher who is due in the last visits for 12 months, or undo that: exactly `{skip, skippedUntil}`; answers the last visits after it, as the read above. The same callers and refusals as that read; a publisher who is not listed for the caller is 404 `not_found`, and a request that no longer fits is 409 `stale_row`. Since plugin 0.1.323 (app 0.91.0) |
| `PUT /shepherding-calls` | `schedule:read` or `session:self` | Add a call (no `id`) or change one (`id` and `rowVersion`): keys `id, rowVersion, visitDate, householdParticipantId, householdParticipantIds, status, visitorParticipantIds, notes`; answers the call. Same gate as the read; an elder who is not the Coordinator cannot add or change a call that visits him or his Emergency family (409 `shepherding_own_call`, "Another elder must arrange a call that visits you or your family."; clients show it and reload, keeping Shepherding open) |
| `POST /shepherding-calls/{id}/delete` | `schedule:read` (administrator device) | Delete a call: exactly `{rowVersion}`; answers `{success: true}`; an unknown id is 404 `not_found`. Coordinator only (`clm_manage_shepherding`), rechecked under the access lock (403 `shepherding_forbidden` for non-Coordinator elders) |
| `GET /special-events` | `schedule:read` (administrator device) | List congregation special events from 365 days before `today`: `{today, events}` (`assembly`, `convention`, `circuit-visit`, `memorial`, `branch-visit`, `other` with editable `label`, dates, `notes` up to 2000 characters, and circuit-visit fields; since schema 1.0.85 also `cancelsMidweek`, `cancelsWeekend` and, beside `events`, `cancellingTypes`: see [Which meetings an event cancels](#which-meetings-an-event-cancels)). At most 200 events, ordered by start date: upcoming events are kept first, then the most recent past ones. `notes` are never shown to publishers; in WordPress everyone who manages the meeting programme (the Coordinator and the Secretary) can read and edit them under Events. Only a Coordinator administrator device (`clm_manage_shepherding` + `clm_manage_meeting_program`); otherwise 403 `special_events_forbidden`. The Android app leaves out rows it cannot read (for example a type from a newer plugin), while the iPhone/iPad web app shows them read-only with Delete; edit those in WordPress. Since plugin 0.1.234 (app 0.66.0); contract fixture `contracts/fixtures/mobile-special-events-v1.json` |
| `POST /special-events` | `schedule:read` (administrator device) | Add a special event: keys `type, label, startDate, endDate, notes, circuitOverseerName, serviceTalkTitle, closingSongNumber`, and since schema 1.0.85 optionally `cancelsMidweek, cancelsWeekend`. Same Coordinator gate. A second circuit visit in one week is 409 `circuit_visit_week_conflict`; a circuit visit across two weeks is 409 `circuit_visit_week_span`; a change to a week with saved meeting or support assignments is 409 `calendar_assignments_locked`. Since schema 1.0.87 also `publicTalkTitle, concludingTalkTitle, weekendClosingSongNumber`, for a circuit visit only |
| `PUT /special-events/{id}` | `schedule:read` (administrator device) | Update a special event (`type, label, startDate, endDate, notes, circuitOverseerName, serviceTalkTitle, closingSongNumber`, and since schema 1.0.85 optionally `cancelsMidweek, cancelsWeekend`). Same Coordinator gate and the same 409 errors; an unknown id is 404 `not_found`. Since schema 1.0.87 also `publicTalkTitle, concludingTalkTitle, weekendClosingSongNumber`, for a circuit visit only |
| `POST /special-events/{id}/delete` | `schedule:read` (administrator device) | Delete a special event: answers `{success: true}`. Rechecks the Coordinator device under the provisioning lock before deleting (401 `mobile_auth_failed` if revoked); an unknown id is 404 `not_found`, and a week with saved assignments is 409 `calendar_assignments_locked` |
| `POST /hall-rota` | none (unsigned) | The view-only link's page reads the rota: exactly `{key}`; congregation names and dates only, or 404 `hall_rota_link_invalid`. Since plugin 0.1.200 |
| `GET /territory-servant` | `schedule:read` or `session:self` | The territory servant tools: `{contractVersion: 1, isTerritoryServant: false}` for everyone else; for a territory servant's device every card, who holds each, and the card requests (see [Territory servant tools](#territory-servant-tools)). Since plugin 0.1.184 |
| `GET /territory-servant/cards/{territoryId}` | `schedule:read` or `session:self` | One card, as `GET /territory-cards/{territoryId}` shows it with access `all`; territory servants only (403 `territory_servant_required`) |
| `GET /territory-servant/cards/{territoryId}/preview` | `schedule:read` or `session:self` | The card's saved S-12 JPEG, as `GET /territory-cards/{territoryId}/preview` serves it; territory servants only |
| `POST /territory-servant/cards/{territoryId}/issue` | `schedule:read` or `session:self` | Give a card out: `{assigneeType, circuitOverseerName, participantId, dateAssigned}` (`assigneeType` is `group`, `publisher`, or `circuit_overseer`); answers `{assignment}`; territory servants only |
| `POST /territory-servant/cards/{territoryId}/return` | `schedule:read` or `session:self` | Mark the card's open assignment returned: exactly `{dateCompleted}`; answers `{assignment}`; territory servants only |
| `POST /territory-servant/requests/{id}/approve` | `schedule:read` or `session:self` | Approve an open request: `{assigneeType, circuitOverseerName, participantId, dateAssigned, territoryId}`; answers `{assignment}`; territory servants only |
| `POST /territory-servant/requests/{id}/decline` | `schedule:read` or `session:self` | Decline an open request; no body; answers `{request}`; territory servants only |
| `GET /territory-servant/record[?serviceYear=YYYY]` | `schedule:read` or `session:self` | Stream the S-13 Territory Assignment Record PDF WordPress exports (`clm-s13-service-year-YYYY.pdf`), served once on this exact route; territory servants only |
| `GET /my-territories` | `schedule:read` or `session:self` | Open personal territory cards (`assigneeType: "publisher"`) with assignment date, 120-day due date, overdue/due-soon flags, and the publisher's own personal territory requests. Active publishers only (403 `publisher_inactive`). Since plugin 0.1.290 |
| `GET /my-territories/{territoryId}` | `schedule:read` or `session:self` | Minimized S-12 card metadata (saved JPEG dimensions/revision, highlighted roads, assignment date, 120-day due date) for an open personal assignment held by the authenticated publisher (404 `not_found` otherwise). Never returns raw geometry, notes, exception reasons, or other holders |
| `GET /my-territories/{territoryId}/preview` | `schedule:read` or `session:self` | The card's saved S-12 JPEG snapshot for an open personal assignment held by the authenticated publisher (`Cache-Control: private, no-store`) |
| `POST /my-territories/{territoryId}/return` | `schedule:read` or `session:self` | Self-return an open personal territory card: `{dateCompleted}` (the apps always send it; `{}` or `null` means today); answers `{assignment}`. Immediately ends further reads on `/my-territories/{territoryId}` |
| `POST /my-territories/requests` | `schedule:read` or `session:self` | Submit a personal territory card request: `{note}`, or `{}` without a note, which is what the apps send; answers `{request}` (201) |
| `PUT /public-talks/{id}/details` | `public-talks:swap` | Change a talk's number, title and song (each may be unknown), set a visiting speaker by hand, whether the speaker brings media or stays for hospitality, and (optional `hospitalityGroupIds`, since plugin 0.1.192) which groups may offer hospitality. Since plugin 0.1.337 also exactly `{kind: "livestream", title, openingPrayerParticipantId, closingPrayerParticipantId, expectedVersion}`; see [A livestream from the branch office](#a-livestream-from-the-branch-office) |
| `GET /public-talk-programme` | `public-talks:swap` | Outlines, local speakers and their outlines, visiting speakers (contact included), away talks, and pending outline suggestions. Since plugin 0.1.201 (app 0.43.0). Since plugin 0.1.316 (app 0.87.0) each outline has `uses`, the talks here that used it, newest first (`{talkId, date, given, speakerName}`; only the last one given names its speaker), and the answer has `repeatWeeks`, the gap under which the apps note a repeat (contract: `contracts/fixtures/mobile-outline-and-part-history-v1.json`). Writes use the routes below and recheck `clm_manage_public_talks` |
| `POST /public-talk-outlines`, `PUT /public-talk-outlines/{id}` | `public-talks:swap` | Add or rename/retire a catalogue outline |
| `PUT /public-talk-speakers/{id}` | `public-talks:swap` | `{approved, outlineIds}` for one local brother, each optional. App 0.43.1 and later send only `outlineIds`; approval is set in WordPress. A brother past his leave date (or inactive) is listed only while he holds an approval or outlines, with `active: false`; his pending outline suggestions are not listed. Newly approving him is refused (400 `speaker_not_eligible`), and so is giving him outlines, here or by accepting a suggestion (409 `participant_inactive`) |
| `POST /public-talk-visiting-speakers`, `PUT /public-talk-visiting-speakers/{id}` | `public-talks:swap` | Visiting speaker directory and outline links |
| `POST /public-talk-away`, `PUT /public-talk-away/{id}`, `POST /public-talk-away/{id}/delete` | `public-talks:swap` | Away talks. A brother with one is not offered for a local duty that date |
| `POST /public-talk-auto-fill/preview`, `POST /public-talk-auto-fill/apply` | `public-talks:swap` | Preview writes nothing. Since plugin 0.1.325 each proposal has `note`, a sentence to show beside it or null. Apply saves only when the recomputed plan matches `proposals`; otherwise 409 `plan_changed` |
| `POST /public-talk-import` | `public-talks:swap` | `{csv, mode: preview\|commit, conflictPolicy: reject\|skip}`. See docs/PUBLIC-TALKS.md |
| `PUT /public-talk-outline-suggestions/setting` | `public-talks:swap` | `{enabled}`. Default off |
| `POST /public-talk-outline-suggestions/{id}/review` | `public-talks:swap` | `{decision: accept\|reject}` |
| `GET /my-public-talk-outlines`, `POST /my-public-talk-outlines` | `assignments:self` | The signed-in approved speaker only, and only while suggestions are on. POST `{outlineIds}` replaces their pending suggestion and does not change the schedule |
| `POST /public-talks/{id}/delete` | `public-talks:swap` | Delete a talk as WordPress's Delete does: `{"expectedVersion": n}` (the talk's `rowVersion` the phone showed). Answers `{"success": true}`; 409 `clm_version_conflict` when the talk changed since, 404 `clm_not_found` when it is gone. Since plugin 0.1.176, WordPress reads the phone and the duty again under the access lock first, so a phone revoked meanwhile deletes nothing (401). Since plugin 0.1.175 (app 0.26.0); an older plugin answers 404 `rest_no_route` |
| `GET /away-dates` | `assignments:self` | The linked publisher's current and upcoming away dates (since plugin 0.1.177) |
| `POST /away-dates` | `assignments:self` | Add an away period: exactly `{start, end, days, note}`. Answers 200 with the away dates plus an additive `clashes` list (`{date, label, noticeTarget, canNotify, alreadyNotified, isHospitalityHost}`) for any overlapping published parts; existing parts are never unassigned. An app that can't show them gets 409 `away_period_clashes` instead |
| `POST /away-dates/remove` | `assignments:self` | Remove an away period the publisher added in the app: exactly `{key}`, the period's `key` from `GET /away-dates` |
| `POST /assignment-notices` | `assignments:self` | Tell whoever schedules a part that the publisher can't do it: exactly `{target, reason}`. Answers 201 with `{notices}` |
| `POST /assignment-notices/{id}/withdraw` | `assignments:self` | Withdraw the publisher's own open notice ("I can do it after all" in the Android app) while its part is at least 7 days after the congregation's today; later: 409 `notice_too_late`. Since plugin 0.1.181; before that any open notice could be withdrawn |
| `POST /assignment-notices/{id}/handled` | `schedule:read` (administrator device) | Mark a notice handled; only a device whose account schedules that kind of part (a device with no scope to change any kind of part: 403 before a notice is read; otherwise a kind the account doesn't schedule answers 403). Answers `{publisherNotices}` |
| `GET /assignment-notices` | `schedule:read` (administrator device) | The app's More > Requests (since plugin 0.1.188): `{contractVersion: 1, kinds, handledDays: 14, publisherNotices, handledNotices}`, gated exactly like marking a notice handled. `publisherNotices` is the open list `/schedule` carries; `handledNotices` are those marked handled in the last 14 days (at most 50, most recent first), each `{id, kind, target, date, participantId, participantName, part, role, sentAt, handledAt, handledByName}` and never the reason. Shared fixture `contracts/fixtures/mobile-publisher-requests-v1.json` |
| `GET /devices` | `schedule:read` or `session:self` (administrator device; the web app since plugin 0.1.345) | The app connections this account may manage, as WordPress's Mobile App page lists them (since plugin 0.1.188); see "App connections on an administrator device" |
| `POST /devices/{id}/revoke` | `schedule:read` or `session:self` (administrator device; the web app since plugin 0.1.345) | Disconnect one of them as WordPress does; never the device asking (409 `clm_current_device`) |

Each talk in `/schedule` carries `hospitality`: `canOffer` (an upcoming,
not cancelled talk by a visiting speaker, on a weekend whose meeting is held,
on a device linked to a publisher),
`arranged` (someone offered) and `mine` (this device's publisher offered).
Phones that manage public talks also get `hostName`, null until someone
offers (a phone "manages" them when it holds `public-talks:swap` and its
account has the Public Talks permission now: the Coordinator, and an elder or
ministerial servant with the Public Talk Coordinator duty, whatever his role);
others never get the key, so they never learn who offered. The apps show the
host, or "No hospitality offer yet", on each visiting talk and in a
Hospitality summary of the visiting speakers to come; the shared fixture
`contracts/fixtures/mobile-public-talk-hospitality-v1.json` holds each
device's view. One host per talk: the first offer wins, a second gets 409
`hospitality_arranged`, and withdrawing reopens it. An offer is released when
the talk is cancelled or deleted or its speaker changes, when the publisher is
deleted, and 30 days after the talk. Every offer, withdrawal or other change of
the host raises the talk's `rowVersion`, so an edit sent with an older
`expectedVersion` gets 409 `clm_version_conflict` instead of undoing it.
A host must be with the congregation and not away on the talk's date (and not
giving a talk elsewhere that day), by the rule for a talk's other roles. An
offer that breaks it answers 409 `clm_talk_assignee_ineligible`, and the apps
show its message. `/assignments` also carries
`nextPublicTalk` (the congregation's next talk from today with its
hospitality, or null) for the participant web app; it reuses
`assignments:self`, so no scope is added.

Since plugin 0.1.192 a visiting talk may name the groups whose publishers
may offer hospitality ("Hospitality from" in WordPress's talk dialog and in
the apps' talk editors). With none named, or only groups no longer active,
anyone may offer, as before. Then:

- `hospitality.groups` lists the talk's active named groups as `{id, label}`
  in display order, for every device; it is absent when anyone may offer.
  `canOffer` is false for a publisher of another group, or of none. An offer
  made before the groups were named stays, and its host can withdraw it; a
  host outside the named groups then can't offer again, which Android and the
  participant web app say when they ask to confirm, and the administrator web
  app on the host's card.
- `POST /public-talks/{id}/hospitality` from a publisher of another group
  answers 403 `clm_hospitality_group_only` ("Only publishers in Group 2 can
  offer hospitality for this speaker."), checked under the talk's row lock.
- A managing device's talks carry `hospitalityGroupIds` (the stored ids,
  possibly including groups no longer active), and its `GET /schedule`
  carries `hospitalityGroupChoices` (the active groups, `{id, label}`). An
  editor ticks the stored ids that are still choices. Android (app 0.37.0)
  and the administrator web app leave `hospitalityGroupIds` out of an edit
  that didn't change them; Android also drops a ticked group that is no
  longer a choice. Adding a visiting talk sends its ticked groups (possibly
  `[]`).
- `PUT /public-talks/{id}/details` and `POST /public-talks` take an optional
  `hospitalityGroupIds` (a list of active group ids, at most 40; an empty
  list lets anyone offer). Without the key (from apps older than 0.37.0, or
  when the groups weren't changed) they stay as they are. A group no longer
  active gets 400 `clm_invalid_hospitality_groups`. The apps show WordPress's
  message for it and for the 403. After the 403 they load the talks again;
  after the 400 Android loads the schedule again with the editor still open,
  while the administrator web app's editor keeps its boxes, and the message
  asks to refresh. A local talk names no groups.
- Combining two groups moves a talk's named group to the group it joined.

A device that manages public talks can also choose the host. Its talks carry
`hospitalityHostId` (null when nobody hosts), `GET /public-talks/speakers`
lists `hospitalityHosts` (every publisher who can host on that date), and
`PUT /public-talks/{id}/details` and `POST /public-talks` take an optional
`hospitalityHostId` for a visiting speaker (null for nobody). Without the key a
host stays, except when the speaker changes: the offer was for the speaker who
was coming, so an editor sends the host with every change of speaker, also when
the same host is chosen again. A host who is not available on the talk's date
gets 409 `clm_talk_assignee_ineligible`, also when WordPress moves a talk to a
date on which the host it keeps is not available. An edit that changes neither
the date nor the host keeps a host who could no longer be chosen.

The shared fixture `contracts/fixtures/mobile-public-talk-hospitality-groups-v1.json`
holds each device's view and the editor's choices.

### Meeting attendance and its graphs

Attendance follows WordPress's Congregation Records: only a device whose
account manages the roster and field service in every active group (the
Secretary, the Coordinator) holds `attendance:read`/`attendance:write`, and
each request checks that again (otherwise 403
`congregation_scope_required`). Dates are the congregation's (site time zone),
never the phone's.

Since plugin 0.1.215 (app 0.58.0) every elder may also read and record
attendance. No scope was added, because older apps reject unknown scopes on
refresh: the four routes accept `schedule:read` or `session:self` at the
route, and the server then requires either the scopes above or a connected
device whose publisher is an elder, active, not past a leave date and in an
active group. That is read from the publisher record on every request, and
again under the lock before a save, so it stops as soon as the record
changes; anything else answers 403. The rule is about the publisher, not the
platform: the Android app shows the screens, and since plugin 0.1.307 an
elder's iPhone/iPad web app has **Attendance** under **More**. An
elder's save from a phone with no WordPress account has no user to record, so
its `attendance.save` audit row carries the device as `deviceId`. `GET /me`
says what the device may do in `canViewAttendance` and `canEditAttendance`
(absent before 0.1.215: false), and the apps show Attendance from those.

Since plugin 0.1.307 (app 0.82.0) a meeting has two counts, in person and
online, and `split: true` on the month answers says so:

- `attendance` is their sum. A meeting saved before that, or by an older app,
  has only `attendance`; the two counts are then null. The S-88 and the graphs
  use the sum, as before.
- Neither count is required, and null is not zero. `onlineExpected` is true
  when anyone was counted online in the 56 days up to that meeting; only then
  do the apps say "Online not entered yet". A meeting with an online count, 0
  included, and none in person always says "In person not entered yet".
- A save names all eight keys. `expected` is `{attendance,
  inPersonAttendance, onlineAttendance, skipped, skipReason}` as the app last
  read them. If the meeting changed in the meantime, a count this app left
  alone keeps what is stored now, so two people can each fill in one of the
  two. A change of the same count, of a total, or of "not held" gets 409
  `attendance_changed` and nothing is saved, unless WordPress already holds
  exactly what is being saved.
- With either count, WordPress adds up the total itself and does not use the
  `attendance` sent. With both null, `attendance` is a total without the two
  counts, and null clears the meeting. A sum above 9999 gets 400
  `attendance_total_too_high`.
- An older app still sends its five keys. The same total keeps the two counts;
  a different total replaces them.

**Attendants.** Since plugin 0.1.307 a publisher approved as hall attendant or
sound operator (active, not past a leave date, in an active group) may enter
the counts too. As for elders, no scope was added, and the rule is read from
the publisher record on every request and again under the lock. `GET /me` then
carries `attendanceEntry: {from, to}`: last week's Monday to today in the
congregation's time zone. Somebody with fuller access never has it. For an
attendant:

- the answers list only meetings dated in those days, carry the same
  `attendanceEntry`, say `graphs: false`, and leave out every skip reason and
  event label; the two graph routes answer 403;
- only an empty count, or one this publisher entered, can be changed. Each
  count is decided by itself; `inPersonLocked` and `onlineLocked` say which are
  closed. A total without the two counts and a meeting that was not held are
  closed as well (403 `attendance_locked`);
- a meeting outside those days gets 403 `attendance_outside_days`, and a save
  with only the five older keys 400 `attendance_split_required`.

WordPress stores which publisher entered each count, only to decide this. No
app or page shows it, and it is emptied when the publisher is deleted. The
shared fixture is `contracts/fixtures/mobile-attendance-entry-v1.json`.

Since plugin 0.1.181 (app 0.30.0) the Android app and the iPhone/iPad admin
web app draw two attendance graphs from two reads that reuse
`attendance:read`, so no scope is added. The phone's `GET` and `PUT
/attendance` answers carry `graphs: true` on such a plugin; an older plugin
leaves it out and answers the graph routes with 404 `rest_no_route`, and the
app hides the graph. Each view is one request: never read `GET /attendance`
month by month for a graph.

- `GET /attendance/service-year` is the "Monthly averages" view. `months`
  is the 12 months from September to August, each `{month, year, midweek:
  {meetings, total, average}, weekend: {…}}`: `meetings` counts the meetings
  with a headcount, and `average` is null for a month without one.
  `averageAttendanceMonth` is `{midweek, weekend}`, the rounded mean of the
  months that have an average (null without any). Apps offer
  `currentServiceYear` and the five years before it, as WordPress does.
- `GET /attendance/recent` is the "Every meeting" view. `to` is the
  congregation's today (also `today`) and `from` the day after the same date
  12 months earlier, the day clamped to that month's length: 2026-11-15
  gives 2025-11-16 and 2028-02-29 gives 2027-03-01. `meetings` lists every
  midweek and weekend meeting from `from` to today (none later), by date and
  then kind, at most about 112. `attendance` null with `skipped` false means
  not recorded; `skipped` true means skipped by hand or by an event such as a
  convention; `circuitVisit` marks the moved midweek meeting of a circuit
  visit week. Skip reasons and event labels are left out. Apps cut the last
  3 or 6 months from this one answer by the same rule (keep meetings dated
  from today minus N months plus one day, the day clamped, through today;
  2026-05-31 and 3 months gives 2026-03-01) instead of asking again.

Since plugin 0.1.311 (app 0.85.0) both answers also carry the counts in person
and online. Keys are only added, with no new route or scope: older apps ignore
them, and newer apps read an answer without them as "no counts apart".

- In `GET /attendance/service-year` each month's `midweek` and `weekend` also
  have `inPerson` and `online`, each `{meetings, total, average}` over only the
  meetings where that count was entered; `average` is null when there were
  none. So the two need not add up to the kind's own `average`, which stays the
  S-88's. `averageAttendanceMonth` has only the totals.
- In `GET /attendance/recent` each meeting also has `inPersonAttendance` and
  `onlineAttendance`: null when that count was not entered, as for every
  meeting from before the counts were split. An entered 0 is 0. Neither is ever
  worked out from the total, and who entered a count is never answered.

When the shown period (the service year, or the last 3, 6 or 12 months) has at
least one such count, the apps draw two graphs, Midweek and Weekend, on one
scale from 0, each with Total, In person and Online, and leave a gap where a
count is missing. Otherwise they draw the single graph of the totals.

The answers are kept in memory only: no offline copy, export or share. The
shared fixture `contracts/fixtures/mobile-attendance-graphs-v1.json` holds
one answer of each; the plugin's tests check the server's keys against it
and the apps' tests parse it.

### Attendance at the Memorial

Since schema 1.0.85 the attendance and the number of partakers at the Memorial
are kept, one record for each year, in `memorial_attendance`. They are not
meetings of a month: `meetings` in `GET /attendance` still has only the kinds
`midweek` and `weekend`, because apps from before this refuse a whole month
with a kind they do not know. The averages, the S-88, the graphs and the
Overview's meetings to enter never count them.

- `GET` and `PUT /attendance` add `memorial: {year, date}`, the year to open
  and the date, only to the month the Memorial falls in, and only from the
  Monday of its week (the congregation's date). Without the key an app offers
  no Memorial. The date is that of the `memorial` special event, or the one
  saved with the counts; while neither is there, no month has the key, and the
  counts can be entered in WordPress. Plugins 0.1.323 to 0.1.326 added the key
  to every month, with `date` null outside the Memorial's own; the Android app
  shows the Memorial only with its own week since 0.92.2, whatever the plugin.
- The answer of `/attendance/memorial` is `{today, year, date, dateFromEvent,
  inPersonAttendance, onlineAttendance, attendance, partakers,
  canWritePartakers, previous}`.
  `attendance` is the sum of the two counts. `date` comes from the first
  `memorial` special event of that year, and `dateFromEvent` is then true; the
  person chooses the date only when there is no such event. `previous` has up
  to ten earlier years, the latest first.
- The same people as `GET` and `PUT /attendance`, by the same checks and with
  no new scope. A hall attendant or sound operator gets only a Memorial of
  this week or last week (403 `attendance_outside_days` otherwise), no earlier
  years, and `inPersonLocked` and `onlineLocked` for the numbers somebody else
  entered (403 `attendance_locked`).
- **The number of partakers** is entered only by the Coordinator and the
  Secretary, on an administrator device whose account passes the exact check
  that approves notices; `canWritePartakers` is true only for them, and an app
  that does not get the key takes it as false. The others read `partakers`. An
  attendant's answer has no `partakers`. Anyone else who sends a number other
  than the expected one gets 403 `memorial_partakers_forbidden` and nothing is
  saved. Sent unchanged, or left out, the stored number stays and the
  attendance is saved.
- `expected` is `{date, inPersonAttendance, onlineAttendance, partakers}` as
  the app last read them. A number this app left alone keeps what is stored
  now; one that somebody else changed gets 409 `attendance_changed`.
- 400 `memorial_partakers_too_many` for more partakers than attendance (an
  attendant who lowers the attendance too far gets
  `memorial_attendance_too_low`, which does not mention partakers),
  `memorial_date_required` for numbers without a date,
  `memorial_date_outside_year`, `memorial_not_held_yet` before the day itself
  (the congregation's date), and `attendance_total_too_high` above 9999.

The audit log says that a year was saved, never the numbers. Apps read it when
it is opened and keep it in memory only. The shared fixture is
`contracts/fixtures/mobile-memorial-attendance-v1.json`.

### The administrator's Overview

What needs an administrator's attention comes from the reads that have it:
open requests, open parts and parts somebody can't do from `GET /schedule`,
map card requests from `GET /territory-servant`. `GET /overview/admin` adds
the figures that would otherwise take a whole list with names in it, one block
each:

- `reports`: `{month, year, received, expected}` for the month whose reports
  are due (`Self_Reports::latest_due_period()`: last month, from the 1st), in
  the account's own groups. The same people as `GET /field-service`, active
  publishers only, so it is the "x of y" of the Field service screen. It is
  counted in the database: no report is read or decrypted, and no
  `field_service.list_sensitive` audit event is written. For an account that
  manages field service.
- `attendance`: `{toEnter, latestDate, latestWeekStart}`, the meetings from the
  1st of last month to yesterday without a headcount and not marked as not
  held (by hand or by an event such as an assembly). A meeting with only one of
  its two counts is one of them too, exactly where the attendance screens say
  "In person not entered yet" or "Online not entered yet" (see
  `onlineExpected` above); a total without the two counts is entered.
  `latestDate` is the latest
  of them and `latestWeekStart` its Monday; both are null when there are none.
  A kind of meeting (midweek or weekend) counts only while its attendance is
  kept here, which is when its latest headcount is from the last 6 months, and
  only from the week of its first headcount on. A month that was not entered at
  all is therefore still asked for. For a device that may record attendance, by
  the rules of the attendance routes above.
- `notices`: `{showing}`, the notices `GET /messages?board=1` would list for
  the same person now. Since plugin 0.1.322 the Coordinator's and Secretary's
  answer also has `waiting`, how many notices wait for their approval, also
  when that is 0. For anyone else the key is not there.

A block the account may not have is left out. So is one that cannot be read;
the server notes that as an internal error (`mobile_admin_overview`) and still
sends the others. An app shows neither as zero.

The cards of the week's two meetings are not on the server: both apps work out
what is still open from `GET /schedule?classrooms=1` by one set of rules,
written down with worked cases in
`contracts/fixtures/mobile-overview-meeting-cards-v1.json`. In short, at the
midweek meeting every assignment slot, in every classroom, of the parts that
are not delegated can be open, and the support duties of that meeting; on the
weekend the speaker, chairman and Watchtower reader of the talk and the support
duties. A part is open when nobody has it, or when whoever has it has said they
can't do it. In the week of a circuit overseer's visit an empty Watchtower
reader is not open, because that study is held without one. The Watchtower
conductor of `weekends` is open when it says `needed`. A talk with
`displacedByVisit` has no speaker to choose. A visit weekend without a talk has
one empty part, its chairman, whom the apps let a manager choose by adding the
circuit overseer's own talk (`POST /public-talks`). Nothing is open in a
cancelled meeting. Until plugin 0.1.325 and app 0.92.0 the cards also said how
many parts were filled.

`GET /schedule` sends only the weeks WordPress has stored. For a week it does
not have, the apps go by the same answer's `specialEvents` (since plugin
0.1.310): since schema 1.0.85 each says in `cancelsMidweek` and
`cancelsWeekend` which meetings it cancels. An older plugin leaves both out;
an assembly or a convention with a day in that week then cancels both meetings.
A circuit overseer's visit counts in the week it starts in. The day the midweek
meeting moves to in a visit week is not in the answer.

A support duty for both meetings is one choice for the week. When somebody
can't do it at one meeting only, the row is on that meeting's card alone and
says that a change also changes the other meeting, while that one is still to
come (`alsoChanges` in the fixture).

The rest of the Overview is worked out in the apps too, by rules both are
tested with: what is next and which rows of **Coming up** show at first
(`contracts/fixtures/mobile-overview-coming-up-v1.json`), and which notices
count as opened on a device (`mobile-overview-notices-v1.json`). The server is
not told which notices somebody opened.

What is open on a card is on purpose not what is left over from the "X of Y
roles assigned" that WordPress's Schedule page shows above a week, which:

- counts the chairman again on the opening and concluding comments, where he
  follows the meeting's chairman by himself (`derived_assignment`);
- leaves out the support duties, which have their own page there;
- counts a part as assigned when the person who has it can't do it.

### Away dates and "can't do this part" notices

Since plugin 0.1.177 a publisher can add their own away dates from the app
and tell whoever schedules one of their parts that they can't do it. Both
reuse `assignments:self` (and the handled action `schedule:read` with a
capability check), so no scope is added. `/assignments` carries
`selfService` when the plugin offers them; an older plugin leaves it out
and the app hides both:

- `today`: the congregation's date.
- `awayDates`: true.
- `noticeMinDays` (3) and `reasonMaxLength` (200).
- `noticeTargets`: an object keyed by Overview item id (`meeting:{id}`,
  `support:{id}:{midweek|weekend}`, `service:{id}`,
  `talk:{id}:{speaker|chairman|watchtower_reader}`, and since plugin 0.1.325
  `talk:{YYYY-MM-DD}:watchtower_conductor`), each `{until}`: the last
  day a notice can be sent. Every active personal part from today on is
  listed. A group's cart duty and hall duties are not personal and take none.
  Since plugin 0.1.312 also `fsm:{meeting}:{YYYY-MM-DD}`, the `noticeTarget`
  of a meeting for field service this person conducts (see
  [Meetings for field service](#meetings-for-field-service)); an app before
  0.86.0 leaves it out.
- `notices`: the publisher's notices for parts from today on, each
  `{id, target, date, status, sentAt, withdrawUntil}`, where `status` is
  `sent`, or `seen` once a scheduler marked it handled, and `withdrawUntil`
  is the last day an open notice can be withdrawn (the part's date minus 7
  days, which has already passed for a part less than a week away), or null
  once seen. `withdrawUntil` is there since plugin 0.1.181; an app talking to
  an older plugin uses the part's date minus 7 days. The reason is not sent
  back.

**Away dates.** `GET /away-dates` answers `today`, `periods`, `canAdd`,
`maxLengthDays` (366), `latestStart` (two years from today) and
`noteMaxLength` (200). Each period is `{key, start, end, days, note,
addedInApp}`; `days` is `both`, `midweek` or `weekend`, and periods that
ended before today are left out. `key` identifies one of the publisher's
own periods for removal (64 hex characters); the secretary's periods come
with `key: null` and without their note, and can't be removed from the
app. `POST /away-dates`
checks the period exactly as WordPress does, and also refuses:

- a start before today (400 `away_start_past`), or more than two years ahead
  (400 `away_start_too_far`);
- more than 366 days (400 `away_period_too_long`);
- the same start, end and days again (409 `away_period_exists`), unless the
  saved period is the publisher's own with the same note: that is the same
  request after a lost answer, and it gets the same answer, `clashes`
  included, without writing anything.

Since plugin 0.1.351 (app 0.103.0), a period covering a part the publisher already holds is
saved immediately instead of being refused, and the HTTP 200 response includes
an additive `clashes` list (soonest first) computed by the schedulers' own
rules: a midweek part on its meeting's actual date, a support duty on the
meetings its role covers, a public-talk role (hosting a visiting speaker too)
on the weekend meeting day, and a field-service lead only for an absence from
both meetings. Cancelled meetings and talks don't count, nor does a Bible Study
part kept aside during a circuit visit or the opening and concluding comments
that come with being chairman. Each clash entry carries `{date, label,
noticeTarget, canNotify, alreadyNotified, isHospitalityHost}`. Existing
published assignments are never unassigned or altered, and nobody is told;
publishers can open "Can't do this part?" for eligible clashes or withdraw
hospitality on the talk.

An Android app before 0.103.0, or a web page opened before plugin 0.1.351
(WordPress goes by the version in `X-CLM-App-Version`), would only say that the
dates were saved. It still gets the refusal: 409 `away_period_clashes`, whose
message names up to four parts and says to choose other dates, or to tell the
scheduler with "Can't do this part?", and nothing is saved.

An unreadable availability record answers 409 `away_dates_unreadable`
instead of showing no away dates. Periods are stored in the encrypted
private payload exactly as WordPress stores them. A top-level
`appAddedAwayPeriods` list marks which were added in the app: one hash of
the period's dates, meetings and note per period, so a copy the secretary
entered, or a period whose note the secretary changed, is never the
publisher's. WordPress's participant form sends back the
`awayPeriodsVersion` it was opened with, and saving away dates that
changed since then is refused (409 `away_periods_changed`), so a form
opened before the publisher added dates can't remove them unseen. Once a
publisher has dates from the app, saving away dates without that version
(a page loaded before plugin 0.1.177) is refused the same way until the page
is reloaded. Every change writes a
`participant.away_self_add` or `participant.away_self_remove` audit event
that names only the publisher, never the dates.

**Notices.** `POST /assignment-notices` takes a `target` from
`noticeTargets` and an optional `reason` of up to 200 characters, kept as
plain text (line breaks made uniform and invisible characters removed;
longer: 400 `notice_reason_too_long`). It is
refused within 2 days of the part: the part's date must be at least 3
calendar days after the congregation's today (409 `notice_too_late`), so a
Thursday part can be flagged until Monday 23:59 and a Sunday part until
Thursday 23:59. Also refused: a part the publisher doesn't hold (404
`notice_part_not_found`), a cancelled meeting or talk (409
`notice_part_cancelled`) and a second open notice for the same part (409
`notice_exists`). Sending again after withdrawing reuses the withdrawn
notice. A notice never unassigns anyone. It stays open until a scheduler
marks it handled or the publisher withdraws it (refused once handled: 409
`notice_handled`). Since plugin 0.1.181 withdrawing also needs the part to
be at least 7 calendar days after the congregation's today, counted on the
notice's date (which moves with a talk), so a Thursday part can be taken
back until the Thursday before at 23:59. Later it is refused with 409
`notice_too_late`, the code sending uses, so installed apps already show its
message: the part is less than 7 days away, so the notice can't be taken
back in the app, and to tell whoever schedules it directly. A notice sent 3
to 6 days before its part can therefore never be taken back in the app. A
notice already withdrawn still answers quietly however late (a retry whose
first answer was lost), and a handled one still answers `notice_handled`.
While someone else holds the part it is left out of
`publisherNotices`, and it shows again if the part goes back to the
publisher. A public talk's notices move with the talk when its date changes.
Every self-service change reads the phone again under the access lock, so a
phone disconnected meanwhile changes nothing (401), and a publisher who is
no longer active, or has left, is refused (403 `participant_required`).

The reason is encrypted. Only those who schedule that kind of part see it:
midweek parts the Coordinator and Secretary, support duties the
Coordinator, service leads the Coordinator, Secretary and Service
Overseer, and public-talk roles the Coordinator and the Public Talk
Coordinator. Those of them the congregation chose are also told in their
Inbox, without the reason (since plugin `0.1.297`, see
[Request notices](#request-notices)). For a phone whose account schedules any of these,
`/schedule` carries `publisherNotices`: the open notices, each `{id, kind,
target, date, participantId, participantName, part, role, reason,
sentAt}`. WordPress shows the same list on its Overview page. Notices and
their reasons are deleted 30 days after the part, and when the publisher
is deleted. Sending, withdrawing and handling write
`assignment_notice.send`, `.withdraw` and `.handled` audit events without
the reason.

`GET /hall-duties` answers `canEdit`, `ownGroupId` (the device's publisher's
group, or null: also null once that publisher is past their last day, since
plugin 0.1.193, even while their Active tick is still on), `thisWeek` and `from` (Mondays), `groups` (the active groups
an editor can choose, `{id, label}`), `congregations` (since plugin 0.1.200:
the other congregations at the hall, `{id, name}`, in their Settings order, up
to four), `sharedCongregation` and `weeks`. Each week has `weekStart` (its
Monday) and `cleaning` and `gardening`: null when not planned, or `{groupId,
shared, label, congregationId}`. One of our groups has its `groupId`, `shared`
false and `congregationId` null. Another congregation at the hall has
`groupId` null, `shared` true, its own name as `label`, and its
`congregationId`. Each congregation's ID is stable: renaming keeps it, and an
ID is never given to another congregation, even after its congregation is
removed. Settings removes a congregation only once it holds no week from this
week on (409 `hall_congregation_has_weeks` until those weeks move), and its
earlier weeks are then cleared, so they read as not planned. A planned week
whose ID is not listed (which should not happen) reads "Other congregation".

Apps before 0.42.0 know one other congregation and read only `groupId`,
`shared` and `label`, so they still show each week's congregation by name.
`sharedCongregation` is the name they give their single "other congregation"
choice: the only congregation listed, "Other congregation" when none is, or
"Another congregation (update the app)" when several are.

`PUT /hall-duties` takes up to 60 weeks, each exactly `{weekStart, cleaning,
gardening}`, where a duty is an active group id, `{"congregationId": n}` for a
listed congregation, or null to clear it, and answers the plan from this week.
A group that has since closed may be sent back unchanged while the other duty
changes. The choices are checked against the
congregation list under the same lock a Settings save takes, so a week is
never saved for a congregation that has just been removed. `"shared"` from an older app is accepted only when it leaves
the duty with the congregation that already has it, or when exactly one other
congregation is listed (it then means that one); otherwise the save is refused
with 409 `app_update_required` ("Update Congregation Assistant to choose which
congregation does this week"), or 409 `no_hall_congregation` when none is
listed. Only a device whose WordPress account manages the support roster (the
Coordinator, with `support-roster:swap`) or whose publisher is ticked as a
current cleaning coordinator may save; others get 403. Until the other
congregations have their own sites, the same editors plan their weeks too. An
administrator phone without a publisher of its own (a Group Overseer's
territory-only phone) goes by its WordPress account's publisher link, as
WordPress does, since plugin 0.1.175.

`POST /hall-duties/fill` (the rotation helper) takes exactly `from` (a
Monday), `weeks` (1–60), `duties` (`["cleaning"]`, `["gardening"]` or both)
and `pattern` (1–10 turns, each an active group id or `{"congregationId":
n}`). Week n of the run takes turn n of the pattern, round and round, so the
pattern keeps to the calendar; only duties nobody planned are filled, and a
duty saved at the same moment keeps its holder. It answers the plan from
`from`, as `GET /hall-duties` does, plus `filled` (how many duties it set),
and writes a `hall_duties.fill` audit event.

`GET /hall-duties/rota-pdf` (optional `from` and `weeks`, 26 weeks from this
week by default) streams the printable rota for the other congregations: each
week's cleaning and gardening by congregation name, our own groups' weeks as
our congregation's name, never a group's. Hall editors only; it shares the
field-service report's allowance of 20 PDFs per device per 15 minutes (429
`rate_limited`) and writes a metadata-only `mobile.hall_duties.rota_pdf` audit
event.

`POST /hall-rota` is unsigned: it serves the view-only link's page,
`https://<site>/clm/hall-rota/#k=<key>`, which the Coordinator turns on,
renews or turns off in WordPress (see PRIVACY-SECURITY.md). It takes exactly
`{key}` (43 base64url characters) and answers the next 26 weeks as names and
dates only: `{congregation, congregations, from, thisWeek, weeks}`, each week
`{weekStart, cleaning, gardening}` with a congregation's name or null. A wrong,
renewed or turned-off key gets 404 `hall_rota_link_invalid`. Responses are
`no-store` and `noindex`.

Every route but `/hall-rota` reuses existing scopes, like `/messages`, so no
scope is added. The shared fixture is `contracts/fixtures/mobile-hall-duties-v2.json`.

`PUT /public-talks/{id}/details` takes exactly `talkNumber` (1–999 or null),
`title`, `songNumber` (1–999 or null), `speaker` (null to leave the speaker
alone, or `{name, congregation}` to set a visiting speaker, replacing a local
one), `hasMedia`, `speakerStays` and `expectedVersion`, and optionally
`hospitalityGroupIds` (since plugin 0.1.192; without it the groups stay as
they are). The overseer's private notes stay when a visiting speaker's name or
congregation changes (since plugin 0.1.341), because it can be a correction
and a phone does not show them. It reuses `public-talks:swap` and rechecks the user's live
public-talk capability, like the slot change. Visiting speakers are entered
by hand: there is no email field, and nothing is sent to them. A phone that
manages public talks also gets each talk's `speakerCongregation` (visiting
speakers only), `hasMedia`, `speakerStays` and `hospitalityGroupIds` in
`/schedule`, with the schedule's `hospitalityGroupChoices`, for its edit
screen; other phones do not.

`POST /public-talks/{id}/delete` takes exactly `expectedVersion` and runs
`Public_Talks::delete()`, the same delete as WordPress's Delete button: the
talk's invitations, form sessions, reminder history, hospitality offer and
private media go with it, and the Audit Log records `talk.delete`. The version
is compared while the talk is locked, so a talk someone changed after the
phone showed it is kept (409 `clm_version_conflict`); a talk already gone
answers 404 `clm_not_found`. It reuses `public-talks:swap` and rechecks the
user's live public-talk capability. Since plugin 0.1.176 that recheck, and a
fresh read of the phone's own record, run under the access lock that duty
changes hold, so a duty removed or a phone revoked while the request waited
deletes nothing.

Monthly reports deliberately reuse `assignments:self` instead of adding a
scope: participant clients pin their exact scope set, so a new scope would
disconnect every existing install. The server limits `/reports` to the
device's linked participant plus the people a Secretary or Coordinator has
allowed it to report for (**Report for someone else**), to last month and this
month in the site timezone, and to months the congregation has not recorded
in WordPress. Remarks are returned only for reports sent from an app, so notes
a secretary recorded never reach a phone. A group overseer's fill-in (since
plugin 0.1.226) carries no remarks; it is recorded as sent by him, so the
publisher can still correct it from the publisher's app. A congregation save
(browser or administrator device) takes the report back from the app.

Since plugin 0.1.185 each month in `GET /reports` also carries `due` and
`dueFrom`, so the apps follow one server rule for when to ask. A month's report
is due from the 1st of the next month in the site timezone (`dueFrom`, as
`YYYY-MM-DD`), and only from a publisher who was in the congregation that month
(the same membership rule `PUT /reports` applies). `due` is true once that day
has come; `dueFrom` is null when no report is expected because the publisher
joined after the month. The apps ask only for a due month with no report (the
Android Overview card and the "Not sent yet" rows). This month is never due
while it runs, but `PUT /reports` still accepts it, so it stays available as
**Send early**. Older apps ignore both keys and keep their earlier prompts. The
shared fixture is `contracts/fixtures/mobile-self-reports-v1.json`.

Since plugin 0.1.289 both `GET /reports` and `PUT /reports` also carry
`reminderSchedule: {enabled, days, hour}`: the congregation's monthly report
reminder switch (off by default), the days of the month (1 to 10 days from 1
to 28, default 1, 8 and 15) and the hour in the site timezone (7 to 20, default
19). The Android app (0.74.0) posts its own reminder only while `enabled` is
true and the person has switched it on; a missing or malformed object counts as
off and never stops the report form. It applies the days and hour on the
phone's clock. Older apps and the web app ignore the key. The plugin's Web Push
reminder (`report_reminder`, payload with no personal data) is sent by the
hourly job from that hour until 20:59 on those days, once per device and day,
to subscriptions with `notifyReports` on whose person, or someone they may
report for, has no report for last month.

Since plugin 0.1.240 a month in `GET /reports` that an approved auxiliary
pioneer application covers also carries `auxiliaryApproved: true`, for the
device's own publisher and for anyone it may report for. The key is left out
on every other month, never false. The apps tick **Auxiliary pioneer** for a
report of that month that has not been sent yet, the way
`isContinuousAuxiliary` already does; the publisher can still clear the tick,
and `PUT /reports` is unchanged. Approval never writes a report. Each row of
`GET /field-service` carries the same optional `auxiliaryApproved: true`, so
the forms where a group overseer or the secretary enters that person's report
can tick it too. If the applications cannot be read, both answers are sent
without the key. Older apps ignore it. See
[Auxiliary pioneer applications](#auxiliary-pioneer-applications).

<a id="branch-report"></a>
**Branch report (S-1)** (from schema 1.0.87). The answer of an administrator's
`GET /field-service` without `groupId` can carry one more optional key:

```json
"branchReport": { "state": "open", "lateReports": 2, "note": "..." }
```

`state` is `sent`, `open` (the next one to mark as sent), `waiting` (an earlier
month comes first) or `running` (the month is not over). `lateReports` is the
number of reports for earlier months that count in this month's S-1. `note` is a
finished English sentence for the **Monthly summary (S-1)** card; an app shows it
as it is. The month's rows do not change and do not contain the late reports, so
the card's own totals stay those of the month itself. There are no names in it.
For a sent month the sentence gives the number of reports that were sent. The web
app shows it since plugin 0.1.325, the Android app since the version that reads
this key. The shared fixture is `contracts/fixtures/mobile-branch-report-v1.json`.
The key is left out when there is nothing to say, for a group leader, for a
device without every active group, and when it cannot be read. Older apps ignore
it. Marking an S-1 as sent is possible only in WordPress.

<a id="credit-hours-on-the-monthly-report"></a>
**Credit hours on the monthly report** (from schema 1.0.86). Credit hours are
kept beside the ministry hours and are never part of them: `hours` means what
it always meant. They are reported by a regular pioneer, a special pioneer and
a field missionary (`Field_Service::CREDIT_PIONEER_STATUSES`), not by an
auxiliary pioneer.

- `GET /reports` adds `reportsCredit: true` to such a person (left out for
  everyone else, never false) and `creditHours` (a number, or null for none)
  to every report. Each row of `GET /field-service` carries `creditHours` too.
  An app shows the **Credit hours** box only where `reportsCredit` is true, or
  on a field service row that has the key and whose publisher reports credit
  or whose saved report holds some. An older plugin sends neither key, so
  there is no box.
- `PUT /reports` and each item of `PUT /field-service` take an optional
  `creditHours`: a number from 0 to 744 with at most two decimals, like
  `hours`; null, `""` and 0 mean none. **A request without the key leaves the
  saved credit hours as they are.** Older apps and pages never send it, so
  they cannot erase it. An app that shows no box must not send the key.
- Credit hours alone do not tick **Shared in the ministry**.
- 400 `credit_not_reported`: credit hours above 0 for a publisher who does not
  report them, on the paths that follow the app rules. 409
  `report_has_credit`: a `clear` that does not mention credit hours, for a
  report that holds some; nothing is erased.

`isContinuousAuxiliary` in `GET /reports` is the tick on the person's record,
with one exception since plugin 0.1.240. The tick is per person, not per
month, and an approved continuous application sets it on the first day of the
approved month, which is the day the month before falls due. So while an open
month lies before the month that application was for, `GET /reports` answers
`isContinuousAuxiliary: false` for that person and marks the open months from
that month on `auxiliaryApproved: true` instead. Example: with continuous
service approved for January, in January the December entry is not ticked and
the January entry is; from February, when both open months are January or
later, `isContinuousAuxiliary` is true again. The latest approved continuous
application that was dealt with decides the month. A tick set by hand in
WordPress, with no such application, is answered as it is stored. So is a
tick that was on the record before an application for a month still to come
was approved, and every tick when the applications cannot be read. Only this answer is
adjusted: the record, the publisher lists and the statistics keep the stored
tick. The apps need no change.

### Notice board

Until plugin 0.1.306 (schema 1.0.80, app 0.81.0) these were congregation
messages: a text of up to 500 characters for everyone, for seven days. The
routes keep their `/messages` names, and no scope was added. Shared fixture:
`contracts/fixtures/mobile-notice-board-v1.json`.

A notice has a `title` (up to 120 characters), a `body` (up to 4,000, with line
breaks; optional with a file, see below), a `category` (`general`, `letters`, `accounts`, `schedules` or
`field_service`), and up to three files. One notice at a time can be pinned to
the top (before plugin 0.1.329, several): posting, changing or pinning one with
the pin takes it off the others, which stay on the board. It shows
for `expiryDays` (7 to 365), or with `isStanding` until somebody turns it off;
then `expiresAt` is `9999-12-31 23:59:59`. Up to 50 show at once.

**Who may post.** Posting, changing, pinning, files and turning off need an
administrator device whose account is exactly a Coordinator or a Secretary
(the full fixed role profile, like territory access). The Service Overseer
could do it too until plugin 0.1.322; now their notices wait for approval, as
every other elder's do (see below). `canSend` is true only on such a device; a
participant device always gets `false`. With `canSend` and `board=1` the answer
also has `canApprove`, `textOptional`, `groups`, `attachmentsEnabled`,
`attachmentsSetupMessage`, `attachmentMaxBytes`, `attachmentMaxTotalBytes`,
`maxAttachments` and `acceptedAttachmentTypes`.

A notice is `mine` on an administrator device of the account that wrote it.
With `board=1`, since plugin 0.1.322, it is also `mine` on every device of the
publisher who wrote it, their own phone included; a notice from before that
version does not know its publisher.

**Who sees it.** `audienceType` is `all`, `elders`, `ministerial_servants`,
`pioneers` or `group` (with `audienceGroupId`). The server compares it with the
publisher the device is linked to on every request, for the list and for each
file: nobody else receives the notice, its title or that it exists. Elders do
not see a notice for the ministerial servants. Regular pioneers and publishers
in continuous auxiliary service count as pioneers; one approved month of
auxiliary service does not. Somebody whose last day in the congregation has
passed counts as nobody. The Coordinator, the Secretary and the Service
Overseer see every notice on their administrator devices, whomever it is for.

**Files.** PDF, JPEG, PNG or WebP, up to 8 MB each and 11 MB for one notice.
They travel in the same `POST /messages`, as `attachments` with `fileName`,
`mimeType` and `contentBase64`. When one is refused, nothing is posted and
nobody is notified. The type is checked from the file's own bytes. What a
picture says besides its image, such as the place, the time and the phone, is
blanked before it is saved (since plugin 0.1.330). `byteSize` stays the same, so
an app still knows a file that it sent by its size. Since plugin
0.1.330 files need no folder on the server (see
[Privacy and security](PRIVACY-SECURITY.md)). While the site cannot take files,
for example because PHP has too little memory or `post_max_size` is too small,
`attachmentsEnabled` is false and `attachmentsSetupMessage` sends the person to
the Notice Board page in WordPress, which says what is missing. Notices without
files work.

**Only a title and a file.** Since plugin 0.1.330 and app 0.95.0 a notice with
a file needs no text. `textOptional: true` in the list, for who posts or sends
for approval, says that the plugin takes one; an older plugin has no such key and
answers an empty `body` with 400 `clm_message_required`, as this one does when
there is no file either. An app from before refuses its whole list when one
notice has an empty `body`. So the list never has one: such a notice says "See
the attached file." and has `noText: true`. Nobody wrote these words: an app
that knows the key shows no text and offers none to edit. Sent back by an older
app, they count as no text. `noText` is left out, never false, for every other
notice. Removing the only file of a notice without a text is refused with 409
`clm_file_required`: the new file is added first, or a text is written.

**Changing a notice.** `PATCH` takes any of the fields except the files, which
have their own routes. Without `expiryDays` the notice keeps its end date.
Without `isPinned` the pin stays as it is.

Since plugin 0.1.318 a change names the notice it was made on, so that a form
opened before somebody else limited the notice to the elders cannot show it to
everyone again. Each notice in the list has a `revision`, only for an account
that may post; who sends a change for approval reads it from
`GET /messages/proposals`. `PATCH` and adding a file send it back. Without it
the answer is 400 `clm_revision_required`; when the title, text, category,
audience or end date changed since, it is 409 `clm_stale_row`, nothing is
saved, and `message` says what to do. The app then reads the list again. A
change that the notice already says is answered as saved, so sending it again
after a lost answer is safe; a client that sent `isPinned` once sends it again.
The `revision` (up to 64 characters) also says which files the notice had. That
counts only for a change of who sees it: when somebody else added a file since,
the answer is 409 as well, because that file may not be for everyone. Pinning a
notice, removing a file and turning a notice off need no `revision`. No
released app sent these changes before 0.1.318.

A change does not notify anybody again. Since app 0.84.0 and plugin 0.1.310 a
notice whose title, text or files changed is new again on the Overview
for those who had opened it; that is decided on the device, from what it showed.

**Notices that wait for approval.** Since plugin 0.1.322 (schema 1.0.84, app
0.90.0) every elder can write for the board, and the Coordinator or the
Secretary approves it. Shared fixture:
`contracts/fixtures/mobile-notice-proposals-v1.json`. No scope was added.

- **Who sends.** Any device of a publisher who is an active elder now, their
  own phone or an administrator device linked to them, and the Service
  Overseer's administrator device. `GET /messages?board=1` then has
  `canPropose: true`. The Coordinator and the Secretary post at once, so on
  their administrator devices it has `canApprove: true` instead, always
  together with `canSend`. A Coordinator who writes on their own publisher
  phone is an elder there: that notice waits too. A key that is not true is
  left out, never false, and an app asks for `/messages/proposals` only when
  one of the two is there.
- **What they may send.** A new notice, or a change to one that is up and that
  they can see. Only the text, category, audience, how long it shows and, for a
  new notice, its files; there is no key for the pin or turning off, and an
  unknown key is refused. Since plugin 0.1.330 the `body` may be empty when a new
  notice has a file, or when a change is to a notice that has one; in the lists
  below it then has `noText: true` like a notice, in `current` too.
  `noticeId` and `revision` belong to a change, and every device that sends
  reads the revisions under `notices` of the list. `expiryDays` is 7 to 365,
  null with `isStanding`, and null in a change that keeps the end date. A new
  notice with neither shows for 7 days.
- **Who sees what waits.** Its author, the Coordinator and the Secretary, and
  nobody else. It has a table of its own (`wp_clm_announcement_proposals`):
  `GET /messages` never holds it, `version` does not change with it, it does
  not count among the 50 notices that can show, and a notice keeps its old
  text until a change to it is approved.

Every one of these routes, except the one for a file, answers with the whole list
as it is afterwards:

- `canPropose` and `canApprove`, here always there, true or false;
- `waiting`, oldest first: the reader's own, or everybody's for who approves.
  Each has what was sent, `kind` (`new` or `change`), `noticeId` for a change,
  `audienceLabel`, `authorName`, `mine` and `createdAt`. `current` is what the
  notice says now, for a change; it is null for a new notice, and when the
  notice is off the board or its author cannot see it any more. `outdated` is
  true when the change can no longer be made, because the notice was changed
  or is off the board: it can only be declined, or taken back. `revises` (since
  plugin 0.1.328) is the `id` of the declined one whose text it is, or null.
  `attachments` (since plugin 0.1.330) are its files, `[]` for a change;
- `answered`, newest first: what was approved or declined in the last
  `answeredDays` (30) days, at most 20. `resolvedByName` is
  the display name of the account that answered, or null. One that was taken
  back is not listed. An approved one has no text. Since plugin 0.1.328 one that
  was declined also has every key of `waiting` (its text, `current` and
  `outdated` as they are now), so that its author can send it again,
  `decisionNote`, the reason or null, and `resent`, whether its text was sent
  again by one that was not taken back. An older plugin leaves these keys out;
- `decisionNoteMaxChars` (since plugin 0.1.328): how long a reason may be, 300,
  for who approves; null for everybody else. An app offers no reason without it,
  because an older plugin would lose it;
- `groups`, the field service groups to choose from, and `notices`, the `id`
  and `revision` of every notice this person sees. Both are empty for who
  approves;
- since plugin 0.1.330, only for who sends: `maxAttachments`,
  `attachmentMaxBytes`, `attachmentMaxTotalBytes`, `acceptedAttachmentTypes`,
  `attachmentsEnabled` and `attachmentsSetupMessage`, as `GET /messages` has them
  for who posts. An app offers files in the form only when they are there,
  because an older plugin refuses `attachments`.

**Sending, and taking back.** The device makes the `id` (16 to 64 letters,
digits, `-` and `_`) and keeps it until the answer is there, so a notice sent
again after a lost answer is not a second one: the same words under the same
`id` are answered 201 as before, also when they were approved or declined
meanwhile. The same `id` with other words is 409 `clm_proposal_exists` while the
first still waits, and 409 `clm_proposal_not_open` after its answer. One that was
taken back is 409 `clm_proposal_not_open` with any words. All of these need a new
`id`. What was sent is never edited. The author takes it back and sends it again, so the words
that are approved are the words that were read. Taking back twice is answered
quietly. Somebody who is no longer an elder may still take theirs back, but
`GET` refuses them.

A change is held to the rules of `PATCH`: 409 `clm_stale_row` when the notice
was changed since its `revision` was read, 404 `clm_not_found` when it is off
the board or not for this person, 400 `clm_revision_required` without a
revision, and also 400 `clm_nothing_changed` when it would leave the notice as
it is. A missing field is 400 `clm_invalid_payload`. An author can have one
change to the same notice waiting (409 `clm_proposal_waiting`) and ten notices
in all, and 50 can wait for the congregation (409 `clm_too_many_proposals`).

**Files with a new notice** (since plugin 0.1.330 and app 0.95.0). `attachments`
holds up to three, with the limits and checks of `POST /messages`: each
`fileName`, `mimeType` and `contentBase64`, or only `{"id": "…"}` for one that the
author already sent with a notice that was taken back or not approved. That file
is moved to the new notice and not uploaded again, so the earlier one no longer
lists it. When the new one names one that was not approved in `revises` and is
taken back, that one gets its files back. When a file is not there any more the
answer is 409 `clm_attachment_gone`, nothing is sent, and the app takes it out of
its form. Files count for "the same words under the same `id`": with others it is
another notice. A change with files
is 400 `clm_invalid_input`: it leaves those of the notice as they are, and the
Coordinator or the Secretary changes them. What waits may take 60 of the board's
150 files and 96 of its 256 MB, then 409 `clm_attachment_quota_exceeded`.

Who approves is shown the files, and `POST /messages/proposals/{id}/approve` sends
their ids back as `{"attachmentIds": […]}`. Without all of them the answer is 409
`clm_attachments_not_shown` and it still waits. So an app from before, which shows
nothing of a file, cannot put one on the board unseen. Approving moves the files
to the notice; nothing is uploaded or encrypted again.

**The answer.** Approving a new notice posts it as if it was written at that
moment, under its author's name: its days count from then, it is not pinned,
and the people it is for are alerted as for any new notice. Approving a change
puts it on the notice and alerts nobody. When the notice was changed or went
off the board, when a group it would newly go to was closed, when the change
keeps an end date the notice no longer has, or when it takes away the text of a
notice that has no file any more, the answer is 409
`clm_proposal_outdated`, nothing is changed and it still waits; so it does when
the board is full (409 `clm_too_many_messages`). The same answer again is
quiet; an answer to one that was already answered otherwise, or taken back, is
409 `clm_proposal_not_open`. So is a second "Not approved" with a reason other
than the one that is kept, because it would be lost.

**The reason.** `POST /messages/proposals/{id}/decline` takes `{"note": "…"}`,
`{}` or no body (since plugin 0.1.328, schema 1.0.88). It is optional, may have
line breaks, and one of more than 300 characters is 400 `clm_invalid_input` with
nothing answered. When a change came too late and no reason was written,
WordPress writes one: that the notice was changed, or is off the board. The
status stays `declined`, so older apps go on as before. Nothing is reopened: the
author sends the corrected text with a new `id`, and for a change with the
`revision` that `notices` has now.

**The same text once.** Whoever sends the text of a declined one again names
that one in `revises`, so that two devices do not send it twice. It has to be
the author's own and declined, else 400 `clm_invalid_input`; one that was
deleted after its 30 days is taken as if it was not named. When it was sent
again already, and that one was not taken back, the answer is 409
`clm_proposal_resent`. That does not ask for a new `id`: a client reads the list
again, keeps the words and says what WordPress says. An app shows "Sent again" in
place of its button while `resent` is true. One that is taken back gives its
`revises` to the form, and it goes along when that is sent. Send the key only
when the declined one has the key `resent`: an older plugin refuses a key it does
not know. Without it everything is as before.

WordPress does not check again whether the author is still an elder: whoever
approves decides. An answer cannot be undone, but a notice that is up can be
changed or turned off like any other.

The Coordinator and Secretary, and the author, are told in the Inbox (see
[Personal Notification Inbox](#personal-notification-inbox-inbox-inboxversion)),
without the title, the text or the reason; since plugin 0.1.328 the author is told
when there is a reason to read. Audit events are `announcement.propose`,
`.withdraw`, `.approve` and `.decline`, with the id and never the words or the reason; an
approved change also writes `announcement.update`. What was answered or taken
back is deleted 30 days later, what nobody answers after 90 days, and all of it
with its author's publisher record, each with its files. The files of one that
was taken back go after one day, except those it gave back. Combining two groups addresses what waits
for the one to the other.

**In WordPress.** The Notice Board page opens for the Coordinator, the
Secretary and the Service Overseer. `GET /clm/v1/announcements` says `canPost`,
true for the first two, and has the same list under `proposals`. `POST
/clm/v1/announcements/proposals`, and `/{id}/withdraw`, `/approve` and
`/decline` under it, follow the same rules and answer with that whole page's
data. The console's Overview says how many wait to the two who approve, and
nothing while none does. An elder without one of these accounts writes in the
app.

**At the top of the Overview.** Since app 0.90.0 and plugin 0.1.322 the apps show
up to three notices right under the header of the Overview: the new ones, then
the one with `isPinned`, which stays until it is unpinned or ends. Since app
0.94.0 and plugin 0.1.329 that one stands open there, with its whole text and its
files, unless it is for the elders alone. A notice with
`mine` is never new. The server says nothing more for this; the rules and worked
cases are in `contracts/fixtures/mobile-overview-notices-v1.json`.

**Older apps.** An app from before the notice board refuses its whole list when
one message is longer than 500 characters or an eleventh shows. So without
`board=1` the answer has the old shape: the first ten notices with the title in
the text, cut to 500 characters, and a line such as "(Update the app to read the
rest and open its file.)". Those apps put every message's text in the phone's
notification, so an elders notice says only "There is a notice for the elders.
(Update the app to read it.)".

An app from before 0.90.0, or a web page loaded before the update, shows the
board as before and knows nothing of approval. The Service Overseer's has no
form to post any more once it has read the list again, because `canSend` is
false; what is sent from a form that was still open is refused with 403
`clm_forbidden`. A WordPress page that was still open shows the words of that
answer, which say to reload it; an older app or web app shows its own general
refusal, and the form goes once the list is read again. An older plugin sends neither `canPropose` nor `canApprove`, and an app then shows
no button for it.

**The check.** `GET /messages/version` is one of two unsigned reads; the other
is `POST /hall-rota`, the view-only link's page (see above). Android checks it
about every 15 minutes in the background and fetches `GET /messages` only when
the value changes, so the check never spends a one-use refresh credential. The
value is an HMAC over the notices showing, their files, who the elders are
(since plugin 0.1.322: they may write notices for approval, which `canPropose`
in the list says) and, while a notice is for some people only, who those people
are. It is the same for every phone and the same as `version` in the list: it
says that something changed, never what or for whom. A phone the change is not for reads its list once and finds
nothing new.

Notices that were turned off or have ended are deleted 30 days later, with
their files.

Android participant scopes are fixed to `schedule:read assignments:self`.
Participant web-app scopes are fixed to `session:self assignments:self`;
`session:self` is accepted by the lifecycle endpoints above and, since plugin
0.1.221, by `GET /schedule` for a participant web-app device only (the
handler refuses every other `session:self` device with 403
`mobile_scope_forbidden`). It does not authorize candidates or writes. A
group leader's reports ride on `assignments:self` with a live check in the
handler instead of a new scope (since plugin 0.1.226; see below). Administrator scopes are derived
by the server, are available only to Android, and cannot be requested by the
client:

- every paired schedule administrator receives `schedule:read`;
- `clm_manage_meeting_program` grants `schedule:candidates schedule:swap`;
- `clm_manage_service_schedule` grants
  `service-schedule:candidates service-schedule:swap`; and
- `clm_manage_support_roster` grants
  `support-roster:candidates support-roster:swap`; and
- `clm_manage_public_talks` grants
  `public-talks:candidates public-talks:swap`; and
- a valid Public Talk Coordinator assignment grants the same two scopes to an
  elder or ministerial servant with every active group, rechecked on every
  request (the Coordinator holds them by capability); and
- exact Coordinator and Service Overseer profiles receive
  `territories:cards:read` in addition to their schedule scopes.
- an account whose active linked publisher is ticked "Territory servant"
  (since plugin 0.1.184; before that a Territory Servant special duty) gets
  the full territory set below while it holds every active group; and
- `clm_manage_field_service` grants `field-service:read field-service:write`;
  exact Coordinator, Service Overseer, and Secretary profiles therefore
  carry field-service scopes alongside their schedule scopes.
- `clm_view_group_members` grants `participants:read` on schedule-holding
  devices, and `clm_manage_group_members` adds `participants:write` there.
  `clm_view_emergency` grants `emergency:read` on the same devices. Group
  Overseer territory-authority devices intentionally carry neither:
  their publishers already appear by name in the field-service month.
- exact Coordinator and Service Overseer profiles also receive
  `territories:request territories:complete` for the request and
  completion actions below, plus `territories:manage` for approving
  and declining requests from a manager device.

An exact Group Overseer administrator pairing is territory-authority and receives
exactly `session:self territories:cards:read territories:request
territories:complete field-service:read field-service:write`. It never receives
`schedule:read`, candidate, swap, or participant scopes through that pairing,
unless a special servant duty moves the account onto a schedule-reading admin
set. A servant phone pairs with the account's participant link like any
administrator's and receives `schedule:read`, the duty's scopes, and
`participants:read` instead of `session:self`. An account whose linked
publisher is ticked "Territory servant" gets the full territory set,
`territories:manage` included. A Public Talk Coordinator
(since plugin 0.1.175) gets `public-talks:candidates public-talks:swap` and
keeps his groups' `territories:cards:read territories:request
territories:complete`, never `territories:manage`. Granting or revoking a
duty disconnects the account's phones, so the next pairing carries the new set;
ticking or unticking a linked publisher does the same when it changes the
account's territory management (since plugin 0.1.184).
A territory-only phone works by the territory-only rule alone, so one paired
while no duty was valid keeps working until he pairs it again. Since plugin
0.1.176 WordPress's device list judges it by that same rule and lists it as
connected.
`session:self` permits only refresh, disconnect, `/me`, the congregation
messages, and (since plugin 0.1.239) the privacy-notice acknowledgement. `GET /schedule`
accepts `session:self` (since plugin 0.1.221) from a participant web-app
device only, so a territory-only device still gets 403
`mobile_scope_forbidden` there. Participant Android and web pairings never
receive `territories:cards:read`.

Support-roster authority lets Android assign, replace, or clear support duties
through the compare-and-swap slot above. Every signed write request rechecks its
matching WordPress capability. A device paired before a scope existed gains it
on its next token refresh while the account still holds the matching
capability; it does not need to be paired again.

### Territory servant tools

Since plugin 0.1.184 (schema 1.0.61) "Territory servant" is a tick on the
publisher (participant) record, set in WordPress by the Coordinator or the
Service Overseer (from either Participants list, through
`PUT /clm/v1/participants/{id}/territory-servant`); it replaced the Territory
Servant special duty, and the upgrade ticked the active linked publisher of
each duty holder whose duty was in force. The contract is
`contracts/fixtures/mobile-territory-servant-v1.json`, shared by the plugin,
the Android app and the iPhone/iPad web app.

No scope is added: every route takes `schedule:read` or `session:self`, which
every Android participant, web participant and administrator device holds.
Each request decides again, live, whether the device belongs to a territory
servant (`Mobile::device_is_territory_servant()`), in this order:

1. an administrator phone with `territories:manage` whose account still has
   `clm_manage_territories` in every active group: the Coordinator, the
   Service Overseer, or a WordPress login linked to a ticked publisher;
2. a device bound to a publisher who is ticked, active, not past their last
   day in the congregation (site time), and in an active group;
3. an administrator phone with no publisher of its own (a Group Overseer's
   territory-only phone) whose account's active linked publisher is ticked.

Unticking someone, making them inactive or their leaving stops the tools on
the next request; their own phones stay connected. Every other device gets
`{"contractVersion": 1, "isTerritoryServant": false}` from `GET
/territory-servant` and 403 `territory_servant_required` ("Only territory
servants can do this.") from the other routes. Writes run under the access
lock, where the phone (revoked or not) and the tick are read again.

For a servant `GET /territory-servant` answers:

- `today` (site time), `currentServiceYear` and `recordServiceYears` (the
  current territory service year and the five before it, newest first), by
  the congregation's territory service-year start month;
- `timeZone`: the site's time zone exactly as WordPress's
  `wp_timezone_string()` gives it: an IANA name such as `Africa/Johannesburg`
  or `UTC`, or a fixed offset such as `+02:00` or `-05:30` when the site is set
  to a UTC offset. Request `createdAt`, `updatedAt` and `resolvedAt` are UTC
  (`Y-m-d H:i:s`); clients convert each one through this zone to show it as
  the site's calendar day, so daylight-saving changes are followed. Clients
  accept it only when it is non-empty, at most 64 characters, and either a
  fixed offset matching `^[+-](0\d|1[0-4]):[0-5]\d$` or a name matching
  `^[A-Za-z][A-Za-z0-9_+-]*(/[A-Za-z0-9_+-]+)*$`; otherwise, or when their
  runtime does not know the zone, they show the UTC day;
- `portfolio`: exactly what `GET /territory-cards` returns with `accessMode`
  `all` and every active group;
- `cardStates`: one per portfolio card, in the same order: `territoryId`,
  `groupId` (the responsible service group while it is active, else null),
  `issuable` (a responsible group and nobody holding it) and `holder`
  (`{type, name, since, isYou}` as in card requests, or null);
- `requests`: every open request, oldest first, then requests answered in the
  last 30 days (at most 50), newest first, each as `GET /territory-requests`
  shapes it. A note may contain line breaks. There are never more than 500
  in all, the most the apps accept: more than 500 open requests answer 413
  `too_many_territory_requests`, and answered requests fill only the room
  left under 500. There are at most 500 cards (the fixture's `limits`).

Giving out (`issue`) takes `assigneeType` `group` (the card's responsible
group) or `circuit_overseer` (with `circuitOverseerName`); a named overseer is
chosen in WordPress (422 `overseer_in_wordpress`). `dateAssigned` defaults to
today, may not be in the future and must fall in service year 2000 or later
(422 `invalid_assignment_date`), and gives the service year. A card already out answers 409 `slot_conflict`, and one no
service group is responsible for 409 `territory_unassigned`. Marking returned
completes the card's open assignment whoever holds it (409
`territory_not_issued` when none). The apps always send `dateCompleted`
(`{"dateCompleted": "YYYY-MM-DD"}`); `null` means today. The body must be a
JSON object with that key: an empty object `{}` is refused (400). The date
may be neither in the future nor before the card was given out (422
`invalid_completion_date`). Approving a request for any card needs
`territoryId` (422 `territory_required`). For a group's request it must be a
free card of that group (a card of another group: 409
`request_group_mismatch`). For a publisher's own request (one with
`participantId`) it may be a free card of any group, as when a card is given
to that publisher directly (since plugin 0.1.291). A request naming a card
gives that card, and `territoryId` may then be left out or must be the same
card (422 `territory_not_allowed`). A request already answered is 409
`request_not_open`. Decline works as in WordPress.

`GET /territory-servant/record` builds the same PDF as the WordPress export
(`Territory_Record_Export::record()` then `render()`). `serviceYear` is
optional (2000–2200, the current one by default). A record longer than 60
pages (one row per four assignments of each card, 20 rows a page) answers 413
`record_too_large` ("This S-13 is too long for a phone. Download it in
WordPress.") first, without spending anything. Otherwise it shares the
field-service report's allowance of 20 PDFs per device per 15 minutes (429
`rate_limited`), taken before anything is drawn.

Every servant read and write is audited, and because a publisher's device has
no WordPress account, each event carries `deviceId`:
`mobile.territory_servant.state`, `.card` and `.preview`,
`mobile.territory_record.pdf`, `territory.assignment.create`,
`territory.assignment.return`, `territory.request.approve` and
`territory.request.decline`. A give-out, return, approval or decline is saved
in the same transaction as its audit event, so it is undone (500) if the event
cannot be saved, and trying again is safe. A request answered from a publisher's
device has no `resolved_by`.

### Personal territory cards for publishers

Since plugin 0.1.290 (schema 1.0.75, Android app 0.75.0), a territory servant,
the Coordinator or the Service Overseer can give a card to one active publisher
(`assigneeType: "publisher"` with `participantId`). The one-open-assignment rule
is the same, and the publisher's name is what the S-13 shows. The publisher uses
the `/my-territories` routes with the scopes every connection already has
(`schedule:read` or `session:self`); no new scope was added. The server takes the
publisher from the connection, never from the request, and every read checks that
they are active and hold the card.

- **Off until used.** Until any card has been given to a publisher, `GET /me`
  omits `personalTerritories` and the routes answer 403
  `personal_territories_off`, so a congregation that does not use this sees no
  change.
- **Older apps.** A card held by a publisher is reported to phones as holder or
  assignee type `overseer` with the publisher's name, because apps installed
  earlier refuse a whole list that carries an unknown type.
- **Requests.** A publisher may have one open request. The note is optional:
  without one the apps send the empty object `{}`, which
  `POST /my-territories/requests` accepts (so does
  `POST /my-territories/{territoryId}/return`, where no date means today).
  Requests carry `participantId` and `requesterName` (absent on a group's
  request). Approving one gives the card to that publisher: `assigneeType`
  `group` (what older apps send) means the same, and any other holder is
  refused with 422 `request_for_publisher`. The card may be a free card of any
  group; the group-equality rule (409 `request_group_mismatch`) applies only to
  a group's request.
- **Audit.** Card and picture reads, requests and returns are recorded with the
  device ID; the list is recorded only when it shows a card or a request.
- **Reminders.** The hourly job records one inbox reminder 90 days and one 120
  days after a card was given out, for the publisher and each territory servant,
  with a Web Push that names no card. Changing who has the card or its date starts
  them again. They are sent only between 07:00 and 20:59 site time, like the
  assignment and report reminders: a card that comes due at night is sent by
  the first pass after 07:00.
- **Nobody ticked Territory servant.** The servants' copy of the reminders,
  and the notice below, then go to the publishers linked to the accounts whose
  own role manages territories for every active group (Coordinator, Service
  Overseer). The server works this out from the roles and group scopes it
  already holds; no scope or setting was added.
- **A holder who leaves.** When the publisher holding a card is made inactive,
  is past their last day or is removed, the same job records one inbox item
  (`territory_holder_left`, category `territory`) for each territory servant,
  naming the card and the holder; the push names neither. No reminder is sent to
  anyone for that card. It too is sent only between 07:00 and 20:59 site time.
  While there is nobody to tell, the card stays unmarked, so the first person
  ticked Territory servant (or given one of the two roles) is told. A holder
  who becomes current again is re-armed, at any hour. Apps and pages that do
  not know the kind skip it or show it without a special screen.

The shapes are in `contracts/fixtures/mobile-personal-territories-v1.json`.

### Group overseers' reports on the publisher connection

Since plugin 0.1.226 (Android app 0.63.0; the iPhone/iPad web app ships with
the plugin) a group's overseer and assistant overseer (the group's
`primary_participant_id` and `assistant_participant_id`) see their group's
field-service reports on their ordinary participant connection, with no
WordPress account. The contract is
`contracts/fixtures/mobile-group-leader-v1.json`, shared by the plugin, the
Android app and the iPhone/iPad web app.

No scope is added: `GET /field-service` and `GET /field-service/report`
accept `field-service:read` then `assignments:self`, and `PUT /field-service`
and `POST /field-service/remind` accept `field-service:write` then
`assignments:self`. The field-service scope stays first, so an
administrator device holding it matches it, keeps the `clm_manage_field_service` recheck and is answered exactly as before. An
administrator device that matched only `assignments:self` gets 403
`group_leader_required`; so does a participant device whose publisher leads
no group now. WordPress Group Overseer accounts and their territory-only
phones are unchanged.

Leadership is read live on every request (`Groups::led_groups()`), and nothing
about it is stored on the device or the pairing. The device's publisher must
be the overseer or the assistant of a group that is active, not deleted and
not merged, and must be active, not past their last day in the congregation
(site time zone), still in that group, and still an elder or a ministerial
servant. A leader leads at most his own group in practice, because leadership
can name only a member of the group. When leadership cannot be read (a
database error), `GET /me` and the field-service routes answer 500
`clm_internal_error`: never a 403, and never a `GET /me` without
`groupLeader`, which both mean he no longer leads. The clients keep the group
section and the typed rows and offer to try again; only 403
`group_leader_required` takes them away. Naming, changing or removing a group's overseer or assistant, on
the Groups screen or through the Group Builder, is audited for each publisher
who gained or lost the role (`participant.group_leader_changed`, with the
publisher as the object, `assigned` true or false and `leaderRole`).

What he may do:

- `GET /field-service` answers his group's month as an administrator phone
  sees it, with `groups` listing only the groups he leads, `groupLeaderAccess:
  true` (absent on the administrator path), `canManageFieldServiceMeetings:
  false`, and on each row `canEdit`, true only for a row with no saved report
  (`id` null) in last month or this month (site time zone). He can read any
  month, but every row of another month has `canEdit` false. A `groupId`
  outside his groups is 403 `group_leader_outside_group`. His own row, and
  the rows of the people he may report for from his own app (family, or
  **Report for someone else**), follow `GET /reports`' remarks rule: remarks
  only for a report sent from an app, and `remarks` null for one the
  secretary recorded, so her notes on them never reach his device. Every
  other row carries its remarks as on the administrator path.
- `GET /field-service/report` prints only the groups he leads (one group, or
  all of them), with the same remarks as `GET /field-service`; another `groupId` is 403 `group_leader_outside_group` before
  the PDF allowance is spent.
- `POST /field-service/remind` (since plugin 0.1.333) reminds a publisher of
  a group he leads whose report for last month is not in yet, once in 24
  hours, and never himself.
- `PUT /field-service` takes the administrator body, but only for last month
  or this month in the site time zone, the months a publisher's own app may
  send: any other month is 409 `report_month_closed` before anything is read
  or written (the secretary changes older months). Every item must name
  a publisher in a group he leads (403 `group_leader_outside_group`) who has
  no saved report for the month. An unknown `participantId`, and a publisher
  with no valid group, get the same 403, so the answer tells him nothing about
  anyone outside his groups. An item whose values match the saved report
  exactly is skipped without an error, as before; any other item for a saved
  report, and any `clear` of one, is 409 `report_already_sent` (a `clear` with
  nothing saved does nothing). His fill-in meets the rules of a report sent
  from a publisher's app (`PUT /reports`): 400 `report_needs_ministry` for
  Bible studies, hours or auxiliary pioneering without `ministry`, 400
  `hours_not_reported` for hours from a publisher who is not a pioneer and
  not ticked `pioneerAux`, and at most 744 hours (400 `invalid_request`). The
  batch is one transaction, so a refused item saves nothing. His fill-in is
  recorded as sent by him (`submitted_by_participant_id`). For another
  publisher's report, that publisher's own app shows it as sent by someone
  else (`GET /reports` `sentBy` `someone-else`, and the publisher can still
  correct it), and WordPress as sent for the publisher; his own report reads
  as sent by him, like any report sent from his app. The report alert goes to the group's other leader
  and names him: "Philip Palmer filled in Sipho Zulu's report for November
  2026." His own report, or one he may send from his own app (family, or
  **Report for someone else**), reads as an ordinary report sent: "Philip
  Palmer sent his report for November 2026." His fill-in carries no remarks:
  any non-empty `remarks` is 400 `remarks_not_allowed` ("Comments can't be
  added to a report you fill in. Tell the secretary directly."), so the
  clients show no comments box on the rows he fills in and send `remarks`
  `""`. The device and the leadership are read again under the access lock
  that a change of leadership also takes (401 `mobile_auth_failed` once
  disconnected, 403 `group_leader_required` once he no longer leads).

Meetings for field service, the group's directory, emergency information and
territory cards are not on this path. Every leader read, write and PDF is
audited as the administrator events are (`field_service.list_sensitive`,
`field_service.write`, `field_service.batch_write`,
`mobile.field_service.report_pdf`); because the device has no WordPress
account the actor is empty and each event carries `deviceId` and `leaderRole`
(`overseer` or `assistant`).

Clients treat a missing or malformed `groupLeader` as "leads no group" and a
missing `canEdit` as true, so older plugins and older apps keep working; older
apps never ask. The Android app shows the group's reports only while the phone
has a secure screen lock, and neither client saves them offline.

### Card requests

`GET /territory-requests` returns `groups`, `requests`, and `cards`. `cards`
lists every active, non-exception card whose current responsibility is one of
the device's groups where it may enter field-service reports:

```json
{
  "territoryId": "…",
  "territoryNumber": 14,
  "territoryLocality": "North",
  "territoryType": "business",
  "groupId": 7,
  "holder": { "type": "overseer", "name": "Brother Smith", "since": "2030-08-03", "isYou": false },
  "requestPending": false
}
```

`holder` is `null` while the card is free. Otherwise `type` is `overseer`,
`group`, or `circuit_overseer`, `name` is the name stored on the open
assignment (or `null`), and `since` is its assignment date. No notes, geometry,
or assignment history are included. `requestPending` is true while the group
already has an open request for that card. Clients that predate `cards` ignore
it. `territoryType` is described under the next heading.

`POST /territory-requests` with a `territoryId` accepts only a card currently
issued by the requesting group (`409 territory_not_in_group` otherwise) that has
no open assignment (`409 slot_conflict`) or open request from that group
(`409 duplicate_request`). The allocation is rechecked under a row lock.

### Read-only territory cards

The territory-card list contract is version 1:

```json
{
  "contractVersion": 1,
  "congregationName": "Example Congregation",
  "accessMode": "allocated",
  "cards": [
    {
      "territoryId": "territory-id",
      "number": 5,
      "locality": "Ardley North",
      "territoryType": "house_to_house",
      "allocationType": "service_group",
      "allocationPurpose": "convention_campaign",
      "responsibleLabel": "Group 3",
      "assignedDate": "2030-08-05",
      "estimatedCompletionDate": "2030-08-19",
      "hasPreview": true
    }
  ]
}
```

`territoryType` (from schema 1.0.88) is `house_to_house`, `business` or
`letter_writing`. It is a label only: it changes nothing about who may see,
request or be given a card. It is sent wherever a card is described: this list
and its detail, `cards` of `GET /territory-requests`, the
`/territory-servant` answers and the `/my-territories` answers. The apps show it
only when it is not `house_to_house`, treat a missing or malformed value (an
older plugin) as `house_to_house`, and show a value they do not know from its own
words, so a type added later never closes the list. It is set in WordPress; no
mobile route writes it.

`accessMode: all` is limited to an exact Coordinator or Service Overseer whose
verified scope still covers every active group. It includes every active,
non-exception static territory, including unassigned, Midweek Group, Circuit
Overseer, undated, and not-yet-previewed cards. `accessMode: allocated` is
limited to an exact Group Overseer and includes only current
`service_group` allocations in that account's verified active groups. Historic
Issue-territory assignment rows do not grant access.

Detail repeats the summary fields, adds a de-duplicated `highlightedRoads`
array of names, and returns either `mapCard: null` or this reference:

```json
{
  "revision": "64-character SHA-256 digest of the exact JPEG",
  "byteSize": 312345,
  "width": 1600,
  "height": 800,
  "capturedAt": "2030-08-05 10:20:30"
}
```

`capturedAt` is the validated WordPress UTC database timestamp for the saved
snapshot. `byteSize` and the raw JPEG body are both bounded to 1 through
2,000,000 bytes inclusive.

The preview endpoint returns raw `image/jpeg`, not JSON or a data URL. The
server decrypts and validates the saved image only after repeating exact-role,
live session, scope, active-group, durable-allocation, active-territory, and
non-exception checks. An absent preview or any card outside current authority
returns the same HTTP 404 shape. Responses are `private, no-store`, use
`nosniff`, contain the exact byte length and revision, and are mandatory-audit
events. List and detail are also no-store and mandatory-audit events. No route
returns boundary coordinates, highlighted-road points, editor state,
assignment history, do-not-call records, exception reasons, or private notes.

The additive schedule contract is currently `contractVersion: 2`. It retains
all version-1 fields and adds:

- configured, non-sensitive `terminology`, `supportRoles`, and `serviceKinds`
  display metadata so clients do not guess weekday or operator-owned labels;
- top-level `congregationName` from the validated congregation profile, with
  the sanitized WordPress site title as its server-side fallback, so connected
  clients can identify the congregation without storing a separate local name;
- top-level `today` and `timezone` values from the WordPress site calendar so
  clients can select the congregation's current week without trusting the
  phone's timezone;
- top-level `canManagePublicTalks`, derived from the admin device's stored
  `public-talks:swap` scope and the WordPress user's current live capability;
- top-level `canExportPublicTalks` (since plugin 0.1.182), the same value,
  telling the app this plugin can make the talk schedule PDF;
- top-level `canManagePublicTalkProgramme` (since plugin 0.1.201), the same
  value, telling the app this plugin has the outlines, speakers, auto-fill and
  import routes (`/public-talk-programme`); an older plugin leaves it out;
- top-level `canManageFieldServiceMeetings` and `canManageShepherding` (since
  plugin 0.1.204; absent means false). The first is true for an administrator
  device with `field-service:write` whose account holds
  `clm_manage_field_service` for at least one active group; the second for an
  administrator device whose account holds `clm_manage_shepherding` (the
  Coordinator; it stays Coordinator-only because Android before 0.67.0 shows
  Delete on every call when it is true). `GET /me` carries
  `canManageShepherding` too since plugin 0.1.235, true also for any current
  active elder's device; the apps OR the two. The
  meetings and calls themselves come from their own routes, never from
  `/schedule`. `GET /field-service` carries `canManageFieldServiceMeetings`
  too, for the territory-only Group Overseer phones that cannot read
  `/schedule`; the apps OR the two;
- canonical `weekendDate` while retaining `sundayDate` as a compatibility
  alias;
- `nominalMeetingDate`, `meetingDate`, `circuitVisit`, and `rescheduled` event
  context;
- week `readOnly`, `canEdit`, `canClear`, `actionReasonCode`, and
  plain-language `actionReason` fields derived from current device authority,
  cancellation state, and schedule-month archives;
- week `supportPolicy` (since plugin 0.1.191): `{canEdit, canClear,
  actionReasonCode, actionReason}` for the week's support team, worked out by
  `Support_Roster::mobile_week_policies()` as
  `PUT /support-roster/assignment-slots` checks a change rather than by the
  meeting programme's rules: the device's `support-roster:swap` scope with the
  user's live Support roster capability, and the support roster's own month
  archive. A week's support can therefore be open while its schedule month is
  archived, or the other way round (`support_month_archived`). A cancelled week
  takes nobody new (`canEdit: false`, `support_week_cancelled`), but a kept
  assignment can still be cleared (`canClear: true`), as on WordPress's
  Support roster. Only a device that may change support reads the support
  archive; every other device gets `device_read_only`. The Android app, which
  can meet an older plugin, follows the week's `canEdit`, `cancelled` and
  `archived` when there is no `supportPolicy`, as before; the iPhone/iPad web
  app, which the plugin itself serves, changes nothing without one. Restoring
  a support month checks every assignment again, so a role cleared where
  nobody new can take it can't be put back, and the apps offer no Undo then;
- per-part `assignmentSlots` with the authoritative role, nullable displayed
  assignment, and action policy, allowing an empty required slot to be filled
  without Android hardcoding part-role rules;
- circuit-visit program rows use additive `circuitVisitRole` metadata. The
  canonical tail is Concluding Comments, Service Talk, closing song, then
  Closing Prayer. Any valid `HH:MM` `startTimeOverride` moved onto Concluding
  Comments is displayed as the exceptional start time. The projected Service
  Talk carries the event's snapshotted
  `externalSpeakerName` for read-only display and deliberately has empty
  `assignments` and `assignmentSlots`, because the circuit overseer is an
  external speaker rather than a participant candidate. A null closing-song
  number is displayed as `TBD` until the event is updated in WordPress; Closing
  Prayer remains an ordinary local prayer assignment;
- per-part `delegated` state; delegated slots reject new/replacement
  assignments while permitting an existing assignment to be cleared when the
  week itself is clearable, using `part_delegated` and a plain-language reason;
- read-only assignment slots for derived opening/concluding chairman rows, so
  their displayed name remains visible without offering an invalid action;
- configured `roleLabel` and `meetingScope` on support rows, and (since plugin
  0.1.191) `roleEnabled`: false for a role disabled or removed in settings,
  which takes no new name (its candidates answer 409 `role_disabled`) while
  its holder can still be cleared, as on WordPress's Support roster. A client
  that finds no `roleEnabled` keeps the role open, as before; and
- service `kindLabel`, `kindEnabled`, owner/archive state, action policy, row
  version, and an opaque owner-month `expectedToken` only for devices currently
  allowed to manage that schedule. View-only projections return it as `null`.

The shared privacy-safe example at
`contracts/fixtures/mobile-schedule-v2.json` is parsed by both backend and
Android regression tests. Parts use the same canonical order as the board and
print export, including placing the transition song first in Living as
Christians even when imported part numbers put it later. Its circuit-visit
Service Talk demonstrates the external read-only speaker and zero-slot shape;
clients must not synthesize an assign/change action for that row. The fixture
also covers the moved Concluding Comments start time, TBD closing song, local
Closing Prayer, and the ordinary server-authoritative `whatWouldYouSay`
speaker slot.

The current Android build may continue displaying a version-1 response, but it
must refuse every administrator mutation unless `contractVersion >= 2` and
show a plain-language request to update the WordPress plugin. This prevents a
new app from acting without archive, empty-slot, and action-policy metadata.
The version-2 backend remains readable by older Android builds because all new
response fields are additive and same-week conflict candidates remain opt-in.

The schedule projection includes midweek week/part IDs, public program text and
dates, support roles, service slot/group labels, weekend public-talk duties,
participant display names, cancellation/review state, and optimistic versions.
It includes a complete meeting week when either its operational midweek date
or configured weekend date is inside the requested interval. The
`/assignments` response remains duty-specific: midweek parts and support roles
are included only when their applicable meeting date is inside that interval.
It excludes gender, eligibility flags, ratings, recommendations, historical
frequency, contact details, notes, away-period details, visiting-speaker
congregation/email, confirmation/invitation state, media notes, and internal
reminder metadata. Candidate responses contain only the IDs, display labels,
previous-week indicator, same-week conflict boolean, and (only for a conflict)
an opaque review token. They never return the richer WordPress-console
assignment context. Public-talk candidate responses also omit group IDs and
labels because the app needs neither to select a local speaker, chairman, or
reader.

Public-talk status is reduced to the operational values `planned` and
`cancelled`; internal invitation and confirmation workflow states never enter
the mobile response.

### Auxiliary classrooms

A congregation may give the student parts of the midweek meeting in up to three
rooms. `classroomCount` (1 to 3) on `GET /schedule` says how many are in use.
Every item of a part's `assignments` and `assignmentSlots` has a `classroom`:
`main` (Main hall), `aux_1` (Auxiliary classroom 1) or `aux_2` (Auxiliary
classroom 2). Bible Reading, the ministry demonstrations and a ministry talk
have their slots once per room. The chairman part (or the week's own
`counselor` part) also has one `counselor` slot per auxiliary classroom.

An app that shows the room and sends it back with a save says so with
`classrooms=1` on `GET /schedule` (exactly `1`). Any other value, or none, is an
app from before auxiliary classrooms, which shows no room and saves without
one. In its answer:

- an empty slot in an auxiliary classroom is left out;
- a filled one stays, but with `canChange` and `canClear` false. On a device
  that may change the schedule its `actionReasonCode` is `assignment_read_only`
  and `actionReason` names the room; and
- the room is added to that person's `displayName`, in `assignments` too, for
  example "Riley Example (Auxiliary classroom 1)". The name is the one field
  every older app and web page shows.

Everything else in the answer is the same with or without `classrooms=1`, the
week's `rowVersion` too.

#### Which meetings an event cancels

Since schema 1.0.85 each special event says which meetings it cancels in every
week it touches. The congregation's setting of cancelling event types (an
assembly and a convention, unless it was changed) is only the default: an event
without a choice of its own follows it and cancels both meetings, as every
event did before. A circuit visit never cancels a meeting.

- `GET /special-events` adds `cancellingTypes` (the types of that setting) and
  `cancelsMidweek` and `cancelsWeekend` on each event, as they work out now.
  `POST` and `PUT` take the last two as optional booleans, both or neither. An
  app sends them only when `cancellingTypes` was in the answer, because an
  older plugin refuses unknown keys. Left out, an edit keeps the event's
  choice while its type stays the same, and goes back to the default when the
  type changes. `true` on a circuit visit is 400.
- `specialEvents` on `GET /schedule` and `GET /assignments` have the same two.
- Each week of `GET /schedule` has `midweekCancelled` and `weekendCancelled`.
  `cancelled` stays true only when both are.
- **Older apps** know only `cancelled`. Without `meetings=1` (exactly `1`) a
  week with one cancelled meeting is therefore not cancelled for them, and its
  `bibleReading` line says in words which meeting there is not. When that is
  the midweek meeting, `parts` is empty as well, so nobody prepares a part.
  With `meetings=1` the parts and `bibleReading` come as they are stored.
- The support duties of the meeting that is held stay open. A duty of the
  cancelled one takes nobody new, but whoever has it can be cleared; a duty of
  both goes on for the meeting that is held.
- A change to an event is refused (409 `calendar_assignments_locked`) only
  when a meeting it cancels, moves or gives back has saved assignments. The
  message names that meeting and its date, and says whether people are still
  assigned in its programme, its support team or both.
- **Public talks.** Since plugin 0.1.323 a talk on the date of a cancelled
  weekend meeting does not take place, but it stays in WordPress so that it can
  be moved. A device that manages public talks gets it in `publicTalks` of
  `GET /schedule` with `weekendCancelled: true` (each of its talks has the key).
  Any other device does not get it. In `GET /assignments` the people in it get
  their part with status `cancelled`, so older apps too stop showing it as the
  next part and stop reminding of it, and `nextPublicTalk` is the next talk that
  takes place. Nobody can offer hospitality (409 `hospitality_unavailable`; an
  offer already made can be withdrawn) or send an assignment notice (409
  `notice_part_cancelled`). A talk on another day of that week is not affected.
- When a talk is planned for a weekend meeting that the event cancels, the
  answer to `POST` or `PUT` also has `talkNotice`, a sentence that names the
  dates and asks to move the talk. The event is saved all the same.
- In `overview.items` a support duty of both meetings is listed only at the
  meeting that is held. When both are cancelled it is listed as `cancelled`.

Since plugin 0.1.325 (schema 1.0.87):

- `GET /special-events` adds `weekendProgramme: true`. A circuit visit then has
  `publicTalkTitle`, `concludingTalkTitle` and `weekendClosingSongNumber`, null
  until they are known. An app sends the three only to a server that says
  `weekendProgramme`, and only for a circuit visit.
- `GET /schedule` adds `weekends`, soonest first: `{date, circuitVisit,
  conductor}` for each weekend that has one of the two.
  - `circuitVisit` is null or `{eventId, label, overseerName, publicTalkTitle,
    concludingTalkTitle, closingSongNumber, watchtowerMinutes, talkId}`. An app
    shows "Title to be announced" for a title that is null. `talkId` is the
    planned talk that is the circuit overseer's own, or null: a visiting
    speaker with his name in the event (or, when it has none, the name in
    Settings), or called "Circuit overseer". An app fills in "Circuit overseer"
    for a new one, and shows `overseerName` and `publicTalkTitle` for it.
  - `conductor` is null or `{participantId, name}`. Whoever manages public talks
    also gets `regular`, `needed`, `reason` and `version`; only then can `name`
    be null, with `needed` true. Without a regular conductor it is always null.
- A talk of `GET /schedule` that somebody else would give on the weekend of a
  visit has `displacedByVisit: true` for whoever manages public talks. Other
  phones, also older ones, get the circuit overseer's talk in its place, once
  and without the hospitality arranged for that speaker.
- `POST /public-talks` refuses a second talk of the circuit overseer on that
  weekend with HTTP 409 `clm_talk_date_taken`. Read the schedule again then.
- `talkNotice` also comes with a circuit visit that is saved while somebody
  else's talk is planned for its weekend.
- `overview.items` of `GET /assignments` has the conductor's own weekends as
  `talk:{YYYY-MM-DD}:watchtower_conductor` (type `public_talk`). That date is not
  the identifier of a talk.

`GET /parts/{id}/candidates` takes the slot's room as `classroom`, and
`PUT /assignment-slots` takes it in the body. When it is missing, both mean the
main hall. A save without it never touches an auxiliary slot: the expected IDs
of one do not match the main hall's, so it is refused with HTTP 409
`clm_stale_assignment`. An empty slot in a room outside `classroomCount` cannot
be filled (HTTP 400 `clm_invalid_classroom`). Someone still assigned in such a
room, or in the main hall in a role the part no longer has (the `speaker` of an
old `counselor` part), stays visible. His slot has `canChange` false and
`canClear` true: he can be cleared, and nobody new can be assigned. An app
without `classrooms=1` can clear only the main hall's. The setting cannot be
lowered while this or a coming week has an assignment in a room that would go.

A version that has people in a room that is no longer used cannot be restored,
by Undo either: HTTP 409 `clm_revision_classroom_closed`. The message names the
room and the setting to change first, so an app shows it as it is. Someone who
still has that assignment does not stop the restore.

Since plugin 0.1.351 nor do the away dates of someone who still has that very
midweek part or support duty. Everybody else in the version is checked as before.
When somebody is away, or no longer approved for the part, the 409
`clm_revision_participant_unavailable` (for the support roster
`clm_support_revision_participant_unavailable`) names the week and the person.

During the student parts one person cannot be in two rooms: the students, the
counselor of a room, and the chairman in the main hall. A counselor can also not
be the chairman or a second counselor. These saves are refused with HTTP 409
`clm_not_eligible`, also after a review. Everything before and after the student
parts is in the main hall for everyone, so a counselor who also has a Treasures
part, a Living as Christians part or the Congregation Bible Study is the
ordinary same-week conflict, as the chairman is: a candidate with
`sameWeekConflict`, saved after the review.

On `GET /assignments` an own assignment carries `classroom` and
`classroomLabel`, and the overview item's `contextLabel` ends with the name of
an auxiliary classroom. A counselor's `title` is the role label ("Auxiliary
Classroom Counselor"), not the title of the chairman part it is stored on.

From schema 1.0.87 the student's own assignment, and its overview item, may
carry `studyPoint`: what the workbook prints for the student to work on in that
part, in the workbook's own words (`th study 10`, `lmd lesson 1 point 3`), 1 to
120 characters. The key is left out where there is none: every part that is not
a student's, a part the workbook prints none for, and a week imported before
this version, until somebody types one in under "Edit part details" in
WordPress. The assistant of a part does not get it, because it is the student's.
Every classroom has the same one. It is not in `GET /schedule`, in the slips or
in any notification, and it is outside the item's `revision`, so an update sends
no new reminders. An app shows it as `Study point: ` and the text; a value it
cannot read is left out, never the assignment. There is no record of who worked
on what.

An app that keeps an answer to show offline must not show one it saved without
`classrooms=1` after it starts sending it, unless the congregation has one
classroom: both answers are then the same.

`contracts/fixtures/mobile-schedule-classrooms-v1.json` holds both answers for
one week, the counselor's and a student's own `GET /assignments`, and the exact
request keys.

### Recent weekend and support duties

Since plugin 0.1.351 (app 0.103.0) whoever chooses a brother for a weekend duty
or a support duty sees when he last had one. Each candidate of
`GET /public-talks/{id}/candidates`, of every list of `GET /public-talks/speakers`
and of `GET /support-roster/candidates` has four more keys:

| Key | Meaning |
| --- | --- |
| `lastAssignedDate` | `YYYY-MM-DD` of his last weekend duty (support duty for the support roster) in the six months before; null when he had none |
| `lastAssignedForRole` | The same for the role that is being chosen; an opening and a closing prayer are one role |
| `recentCount` | How many he had in that time. It only decides the order; no screen shows it |
| `weekendDutyNextWeek`, or `supportDutyNextWeek` for the support roster | Whether he has such a duty in the week after |

- A weekend duty is giving the public talk here, the chairman, the Watchtower
  reader, a prayer at a livestream, or hosting. Midweek parts, talks in other
  congregations and conducting the Watchtower study do not count. The six months
  end the day before the talk's date, and that talk itself never counts.
- A support duty is any role of the support roster. The six months end before the
  week that is being filled. The date is that of the meeting the duty was for.
- A duty that did not take place does not count: a meeting that an event cancels,
  and the local speaker and the host of a circuit overseer's weekend.
- Names that are still a draft count too. Only an account that plans the schedule
  may ask for these lists.

The server's order is the order to show. First come the brothers who are free,
then those with a duty in the week after, then those on that Sunday's support
roster or who conduct the Watchtower study and may give the talk too, and last
the conductor, who can't be chosen. Within each of these: who never had one in
that time, then whose last one is longest ago, then who had the fewest, then by
name. It changes nothing in Auto-fill.

WordPress, the web app and Android show the same lines under a name: "Last weekend
duty: 12 Jan 2026" (or "Last support duty"), "Last in this role: 4 Jan 2026" only
when that is another date, and "Has a weekend duty the next weekend" (or "Has a
support duty the next week"). Without a date there is no line, and nothing is said
about whoever has the duty now. An app older than 0.103.0 ignores the keys; with an
older plugin they are missing, and the app shows the names as before.

WordPress's own Support roster page reads `GET /clm/v1/support/candidates?month=&year=`
for the same keys, which also says who is away, has a part in that week's
meetings or has another support duty that week. It lists the brothers approved for each role and whoever has it now. Its
Public Talks page asks without a date while none is chosen, and then no candidate
has these keys and the names are in alphabetical order.

Contract: `contracts/fixtures/mobile-recent-duties-v1.json`.

### A branch programme, as a livestream or a recording

Since plugin 0.1.337 a weekend can have a livestream from the branch office
instead of a public talk and the Watchtower study: a title and two prayers, and
nothing else. Since plugin 0.1.338 WordPress and the apps call it "Branch
programme", because a congregation may watch the recording; the API keeps the name
`livestream` for both. `contracts/fixtures/mobile-livestream-weekend-v1.json` has a row for
each kind of device, the bodies an app sends and the rules.

- It comes among `publicTalks` of `GET /schedule`, and as `nextPublicTalk`, with
  `livestream`: `{title, openingPrayerParticipantId, openingPrayerName,
  closingPrayerParticipantId, closingPrayerName}`. A talk has no such key. An app
  that knows it reads only `id`, `date`, `status`, `rowVersion`, `draftRoles` and
  `livestream`. The other fields are worded for apps that show the row as a talk:
  `title` ends with both names (at most 200 characters together), `speakerName` is
  "Branch programme", and `chairmanName` and `watchtowerReaderName` are "Not needed".
- The weekend has no `conductor` and no `circuitVisit` in `weekends`, and only the
  two prayers can be open.
- An own prayer is in `GET /assignments` as `talk:{id}:opening_prayer` or
  `talk:{id}:closing_prayer`, type `public_talk`, with that role and the
  livestream's own title. The same targets are used for "I can't do this part",
  on Android since app 0.99.2: an older one leaves such a request out.
- A device that manages public talks makes a livestream of a talk, or changes one,
  with `PUT /public-talks/{id}/details`, adds one with `POST /public-talks`, and
  changes one prayer with `PUT /public-talks/{id}/assignment-slot`. Only WordPress
  makes a talk of a livestream again: on a phone it is deleted and the talk added.
- An app older than livestreams is refused with 409 `talk_assignment_conflict` when
  it changes the row as a talk. The message says where to change it, so an app shows
  it as it is.

### Schedules that stay a draft

Since plugin 0.1.329 (schema 1.0.89, app 0.94.0) four schedules are published
one month at a time: `midweek`, `support` (the support roster), `service` (the
field service schedule) and `publicTalks`, which has the Watchtower conductor
of single weekends too. A week belongs to the month of its Monday, as
`scheduleMonth` says, a public talk to the month of the Monday of its week, and
only the service kind `first_week_afternoon_lead` to the month of its own date.

A name that **waits** is seen by whoever plans at least one of the four, and by
nobody else:

- In a month that is not published every new name waits, also one chosen by
  hand. After Publish a change by hand goes out at once.
- What auto-fill chooses always waits, in a published month too.
- A name that was published is never hidden again. Months that had names before
  the update to schema 1.0.89 count as published, and so does a month that is
  over.
- Nobody is told of a name that waits: no Inbox item, no reminder, no speaker
  e-mail. When it is changed or removed nobody is told either. A published name
  that is taken away is still news for the person who had it.
- Nothing is published by itself.

**`GET /schedule`** has, for every device, `unpublishedMonths`: the months of
each schedule in the range that are not published, never null.
`{"midweek": ["2030-02"], "support": [], "service": [], "publicTalks": []}`. An
empty place in one says "Not published yet"; elsewhere "Not assigned", as
before. An older plugin leaves the key out: read that as empty.

A device that plans none of the four gets no name that waits. A midweek slot is
then empty, a support or service assignment is not in the answer, and a weekend
whose own conductor waits has the regular one. A talk whose speaker waits has
its number, title, song and speaker empty and says so in `draftRoles`. A talk of
which nothing is published is not sent at all.

An administrator device that plans at least one of the four gets the names of
all four, marked:

- `draft: true` on a midweek assignment, a support assignment, a service
  assignment and the `conductor` of `weekends`. The key is left out when the
  name does not wait.
- `draftRoles` on a public talk: which of `speaker`, `chairman`,
  `watchtowerReader` and `host` wait. `speaker` stands for the talk itself, so
  for its number, title and song too. Of a livestream (since plugin 0.1.337)
  `speaker`, `openingPrayer` and `closingPrayer`. Left out when none waits.
- `drafts`: one summary for each month of the range and each schedule this
  account plans, also when nothing waits: `{kind, month, published, publishedAt,
  waiting, people, firstDate, daysLeft, urgent}`. `firstDate` is the first
  coming date with a name that waits (null when all are over), and `urgent` is
  true from 14 days before it, unless the month is archived. `people` is how many have a
  coming part among those names: each publisher once, and nobody for a cancelled
  meeting, a date that is over, a visiting speaker or a cart group. It can be 0
  while names wait.

**`GET /assignments`** has published parts only, for everybody, also for whoever
plans the schedule. `nextPublicTalk` is null while the congregation's next talk
is not published; it never jumps to a later one. A clash of new away dates with
a name that waits is not mentioned: whoever publishes it is told instead. "Can't
do this part" is refused for one as for a part that is no longer theirs, and
hospitality can be offered only for a talk whose speaker is published (409
`hospitality_unavailable`).

**`GET /schedule-drafts`** is for administrator devices only (403 otherwise).
Without `kind` and `month` it answers `{drafts: [...]}` with every coming month
in which names wait, of the schedules this account plans. With both it answers
that summary with `archived`, `stateToken`, `withoutApp` and `picks`: `{date, held,
participantId, name, label, context, problem, noApp}` for each name. `withoutApp` is how
many of `people` have no phone or web app connected: they get no notice, so whoever
publishes has to tell them, and `noApp` is true on their coming parts. A brother
chosen to conduct the Watchtower Study in place of the regular conductor has
`context` "In place of" and that name: that brother hears of it too, so he counts
in `people`, and without a phone in `withoutApp`, with "(no app)" behind his name.
`label` can be
longer than a part's title, which has up to 500 characters: the server adds the
role and the classroom. `held` is false
when that meeting is cancelled: nobody is told then. `problem` is `left` (no
longer in the congregation on that date), `away` or null; it does not stop
publishing. A schedule the account does not plan is 403.

**`POST /schedule-drafts/publish`** takes the `stateToken` that was shown as
`expectedToken`. What goes out is what was shown, or nothing:

- 409 `draft_changed`: a name was added, changed or removed since. Read the
  month again and show it before asking again.
- 409 `nothing_to_publish`: somebody else published it.
- 409 `month_archived`: restore the month in WordPress first.

Everybody then sees the names, and each person gets the same notice of a coming
part as when it is chosen by hand. `told` is how many people with the app get one. It is
audited as `schedule_draft.publish` with the month and the number of names, and
there is no way back to a draft. No scope was added.

**Older apps** do not send `drafts=1` (exactly `1`), so the server says it in the
texts they show. For whoever plans a schedule a name that waits ends in
" (draft)". For everybody else the `bibleReading` line of a week ends in " (names
not published yet)" when the midweek month is not published and the week has
parts.

The WordPress console has the same two as `GET /clm/v1/schedule-drafts` and
`POST /clm/v1/schedule-drafts/publish`. The shared fixture is
`contracts/fixtures/mobile-schedule-drafts-v1.json`, with the words all surfaces
use.

### Participant assignment overview

`GET /assignments` retains its original domain-specific arrays for older apps
and additively returns `overview.contractVersion: 1`. The overview is the
canonical source for participant cards and local reminders.

Since plugin 0.1.260 a client that reads only `overview` can ask for a shorter
answer with `compact=1`. Exactly the value `1` leaves out five keys:
`assignments`, `supportAssignments`, `serviceAssignments`,
`publicTalkAssignments` and `awayTalkAssignments`. Every other key is
unchanged, and `overview.revision` is the same with or without it. Any other
value, or no `compact` at all, keeps the five lists, so the answer older apps
read has not changed. The Android app and the administrator web app do not
send `compact`; the participant web app does. An older plugin ignores the
parameter and sends the full answer.

Also since plugin 0.1.260 the route reads only the device's own publisher's
rows from the database (his meeting parts, support duties, service duties with
his group's cart duties, and public talks, plus the congregation's one next
talk) instead of cutting them out of the whole `GET /schedule` answer. The
weeks in the range are resolved by the same code as `GET /schedule`, and a
circuit-visit week is still projected whole, so a duplicate circuit-visit
event or a stored circuit-visit week the projection cannot use still fails
this route for every device, as it fails `GET /schedule`. One thing is more
tolerant than before: an invalid stored service-duty row or public-talk status
that belongs to someone else no longer fails this publisher's
`GET /assignments` (it still fails `GET /schedule`).

```text
GET /clm-mobile/v1/assignments?from=2030-01-08&to=2030-04-26&undated=1&compact=1
```

The overview:

```json
{
  "overview": {
    "contractVersion": 1,
    "generatedAt": "2030-01-10T08:30:00+02:00",
    "timezone": "Africa/Johannesburg",
    "from": "2030-01-10",
    "to": "2030-04-10",
    "today": "2030-01-10",
    "weekStart": "2030-01-07",
    "weekEnd": "2030-01-13",
    "revision": "64-character SHA-256 snapshot revision",
    "counts": {
      "today": 1,
      "restOfWeek": 2,
      "thisWeek": 3,
      "upcoming": 4,
      "past": 0,
      "cancelled": 1,
      "needsReview": 1,
      "total": 9
    },
    "items": [
      {
        "id": "meeting:opaque-assignment-id",
        "occurrenceDate": "2030-01-10",
        "type": "meeting_part",
        "title": "Sample assignment",
        "role": "speaker",
        "roleLabel": "Speaker",
        "status": "active",
        "contextLabel": "Thursday meeting",
        "rescheduled": false,
        "circuitVisit": false,
        "previousDate": null,
        "bucket": "today",
        "revision": "64-character SHA-256 item revision"
      }
    ]
  }
}
```

All dates and buckets use the WordPress site calendar. A week starts Monday and
ends Sunday. The site should be configured with an IANA timezone; `timezone`
returns that WordPress timezone identifier. Item buckets are mutually
exclusive:

- `today` is the site-local current date;
- `thisWeek` is a future date after today through the current Sunday;
- `upcoming` is after the current Sunday; and
- `past` is before today.

`type` is one of `meeting_part`, `support`, `service`, or `public_talk`.
`status` is one of `active`, `cancelled`, or `needs_review`. Raw role/kind
values remain in `role`; `roleLabel` and `contextLabel` are the
operator-configured, participant-facing labels. The response fails closed
rather than returning a partial overview if expansion would exceed 1,000
occurrences.

Only `status: active` contributes to the date-bucket counts.
`counts.thisWeek` includes today plus `counts.restOfWeek`;
`counts.cancelled` and `counts.needsReview` report their respective
non-actionable states, and `counts.total` reports every returned item. A
`needs_review` item is a stale or currently invalid service-schedule row: the
overview must distinguish it for administrator review, but the participant
must not receive an assignment reminder for it.

Each item represents one real occurrence. A support role configured for
`meetingScope: both` therefore produces stable `:midweek` and `:weekend`
occurrence IDs with their respective dates. Derived opening/concluding
chairman rows are intentionally absent because they are not separate duties.
If legacy data assigns the same person more than one public-talk role, each
role is returned separately. A group cart assignment is returned to every
currently paired participant in that group, matching the existing
`serviceAssignments` behavior.

For a rescheduled midweek occurrence, `previousDate` is its distinct nominal
meeting date. The midweek item also carries `rescheduled` and `circuitVisit`;
those midweek event flags are never copied onto the separate weekend support
occurrence.

An item `id` stays stable when its date, title, status, or label changes. Its
`revision` changes only when its participant-visible reminder content changes;
it deliberately does not hash whole-week or private workflow versions. The
top-level `revision` changes when the requested range, timezone, item set, or
any item revision changes; `generatedAt` is not part of that revision. Clients
use the stable ID to replace/cancel local alarms and the revisions to avoid
unnecessary rescheduling.

Since plugin 0.1.204 `GET /assignments` also carries two lists next to the
overview (absent from older plugins: read as empty). The participant and its
group are always the device's link, never a request value, and both reads are
bounded; a read that fails leaves its list empty instead of failing the
response.

- `fieldServiceMeetings`: the linked publisher's own group's meetings for
  field service, with the whole congregation's (`groupName` "Whole
  congregation", since plugin 0.1.207) and, since plugin 0.1.312, those of
  other groups the publisher conducts while they are not away, from the
  congregation's today for 14 days, scheduled and cancelled, in date and time
  order, at most 8 (the ones the publisher conducts are kept first). A meeting
  whose conductor is away on its date has `conductorName: null`: since plugin
  0.1.312 any conductor, before that only a rotation's brother on a date with
  no change of its own. Each is `{key, date, status,
  groupName, startTime, locationLabel, conductorName, youConduct, zoomUrl,
  locationNotes, type, noticeTarget}` (`noticeTarget` since plugin 0.1.312, see
  **Can't make it** under
  [Meetings for field service](#meetings-for-field-service))
  (no row version, override id or conductor id). `zoomUrl` is free text; show
  it as a link only when it is an `https://` URL. `youConduct` (since plugin
  0.1.310) is `true` when the linked publisher himself conducts that meeting,
  by a dated change or his turn in a rotation too, and `false` for everyone
  else, on a date he is away on and without a conductor. A cancelled
  meeting keeps the answer it had, so an app that says "You conduct" checks
  `status` as well. A missing `youConduct` (an older plugin) means `false`.
- `shepherdingVisits`: the shepherding calls this publisher goes on as a
  visitor, planned or postponed, from today to the end of the requested
  range, in date order, at most 20. Since plugin 0.1.232 a query with
  `undated=1` (exactly `1`; any other value, or none, leaves them out) also
  gets the calls with no date (Date TBD, `visitDate: null`): the 20 places go
  to the dated visits first and Date TBD visits fill the rest, and the list is
  then Date TBD first (by id), then by date and id. Without `undated=1` the
  list holds only dated visits, so Android before 0.65.0 and iPhone/iPad pages
  loaded before 0.1.232 never receive a visit with no date; Android 0.65.0 and
  the web app (with a core from 0.1.232) send `undated=1` on every
  `GET /assignments`. Each is `{id, visitDate, status,
  householdName, otherVisitors}` (the names of the other visiting brothers;
  `householdName` is the at most 200-character summary described under
  [Shepherding calls](#shepherding-calls)). The notes and the
  visited publisher's id are never sent, and the visited publisher's own
  device gets nothing about the call.

Since plugin 0.1.208 `GET /assignments` also carries `awayTalkAssignments`
(absent from older plugins: read as empty). Shared fixture:
`contracts/fixtures/mobile-away-talk-assignments-v1.json`.

- `awayTalkAssignments`: the away public talks the linked brother gives at
  other congregations, dated inside the requested range, soonest first, at
  most 200 (a larger or failed read leaves the list empty). Each is `{id, date,
  talkNumber, title, destination}`; `talkNumber` is null for a custom title or
  a talk still to be announced, and `title` may be empty. The overseer's
  private notes are never read or sent.
- Each also becomes one `overview.items` entry with `id` `away-talk:{id}`,
  `type` `public_talk`, `role` `away_speaker`, `status` `active`,
  `contextLabel` null and `roleLabel` `Away speaker · {destination}` (`Away
  speaker` without one). Its `title` is `No. {talkNumber} · {title}`, `Talk
  No. {talkNumber}`, the title alone, or `Away public talk`. The apps label
  the card "Away public talk" and offer no "Show in schedule", since the talk
  is not on this congregation's schedule. Apps before this version show it as
  one of the congregation's own public talks.

Since plugin 0.1.308 `GET /assignments` also carries `witnessingShifts`
(absent from older plugins: read as empty): the public witnessing shifts the
linked publisher is booked on that are not over, for 90 days, by date and
time, at most 120. Each is `{shiftId, date, startTime, endTime, locationName,
locationAddress, away}`; `away` is true when the publisher's away dates
include that day. Never notes or anybody else's name. They are not
`overview.items`, so they do not change its counts and are never the next part; the apps list them
among everything coming up (`witnessingShift` in
`contracts/fixtures/mobile-overview-coming-up-v1.json`) and remind of them like
other assignments. See [Public witnessing](#public-witnessing).

The overview never contains a participant/device ID, participant name, contact
detail, availability note, or another person's assignment. The route still
requires a signed device request with `assignments:self`, and an administrator
device without a participant binding receives `participant_required`. The
server does not store notification text or write participant reminders to
`notification_log`. The Android app schedules its reminders locally and must
not persist assignment title/role/name arrays; only minimal alarm identity,
date, and revision metadata may survive process death. The web app schedules
no reminders itself: once the person turns on notifications in its Settings,
the server stores that device's encrypted Web Push subscription and two
notification choices and sends encrypted notices (see
[Web Push subscriptions](#web-push-subscriptions-web-pushsubscription-web-pushtest)).
Unless "Keep a saved copy" is turned off in its Settings, it keeps an
encrypted copy of the allow-listed part of this answer (the person's own
assignments and public witnessing shifts, the next public talk, their group's
meetings for field service and group visits) in IndexedDB for up to 30 days, erased on turning the
setting off, disconnecting or revocation; everything else in the answer stays
in memory only. Existing connected-device HTTP `no-store` policy remains in
force.

### Meetings for field service

Since plugin 0.1.204 (app 0.45.0). Shared fixture:
`contracts/fixtures/mobile-field-service-meetings-v1.json`. No device scope
was added: a new scope would erase older apps' pairings on refresh. The routes
use the existing `field-service:read` and `field-service:write`, allow only
administrator devices, and recheck `clm_manage_field_service` read fresh under
the access lock; the browser routes under `/clm/v1` take the same bodies and
answer the same shapes. Error codes arrive prefixed `clm_` on both
`/clm-mobile/v1` and `/clm/v1` (`clm_stale_row`); clients compare them with
the prefix removed. Whether a
device may manage the meetings is `canManageFieldServiceMeetings` in
`GET /schedule` and in `GET /field-service` (a Group Overseer's
territory-only phone holds `field-service:read`/`write` but never reads
`/schedule`).

- An **arrangement** is one group's repeating meeting: `weekday` (ISO, 1 Monday
  to 7 Sunday), `startTime` (site-local `HH:MM`, 400 `invalid_time`; a weekday
  outside 1–7 is 400 `invalid_weekday`), `locationLabel` (required, 1–120
  characters: 400 `location_required`), an optional `conductorParticipantId`,
  and optional `zoomUrl` (free text, up to 500 characters) and `locationNotes`
  (up to 1,000). Text limits count characters; a longer value is 400
  `details_too_long`. A congregation keeps at most 60 (409
  `too_many_arrangements`).
- Every date of the arrangement (every matching weekday, or one date a month
  for a monthly one) is a **meeting**, keyed `arrangementId|date`. A
  stored **dated row** (`overrideId`) replaces one date with its own complete
  values, or cancels it (`status: "cancelled"`); a **one-off** is a dated row
  with no arrangement, keyed by its `overrideId`. The bundle lists cancelled
  dates (`status: "cancelled"`, `changed: true`) so they can be restored, and
  at most 1,000 meetings (a longer range is 400 `range_too_long`; a reversed
  one 400 `invalid_request`).
- Each meeting has `detailsChanged` (since the same release): true when its
  stored row changes anything other than the status (time, place, group,
  conductor, Zoom link or notes); a one-off always has it, and once set it
  stays set. **Restoring a cancelled date:** when `detailsChanged` is false,
  `POST …/dates/{overrideId}/delete` removes the stored change and the weekly
  meeting comes back with its current details; when it is true,
  `PUT …/dates {overrideId, rowVersion, status: "scheduled"}` keeps that
  date's changes (the conductor is checked again). A cancelled one-off is
  restored by the same `PUT`. Clients always ask first and say which of the
  two happens. A change to a weekly meeting (time, place, conductor, Zoom link
  or notes) is copied into its coming dates. Since plugin 0.1.318 that includes
  those whose `detailsChanged` is true: such a date takes over each value that
  was the same as the meeting's, unless it was given to another group or was
  already held today. Each date that changes gets a new `rowVersion`.
- `PUT …/dates` with `arrangementId` and `date` (a date on the meeting's
  weekday) stores a change that starts from the weekly meeting's values; if a
  change is already stored for that date the answer is 409 `stale_row`, so a
  second client never overwrites the first. With `overrideId` and
  `rowVersion` it changes the stored row (a weekly meeting's date cannot move;
  a one-off's can). `POST …/dates/{overrideId}/delete` removes the stored row,
  which restores the weekly meeting or deletes the one-off. There are no
  synthetic ids.
- On every save an absent key keeps the stored value; `null` or `""` clears
  `conductorParticipantId`, `zoomUrl` or `locationNotes` (only these three).
  Every stored row has a `rowVersion` that each write increases. A change or
  removal must send the `rowVersion` it read (missing: 400; another: 409
  `stale_row`).
- **Groups.** An account manages only its own active groups: congregation-wide
  roles hold every one, a Group Overseer his groups. The bundle lists only
  those groups' meetings (`canManageAllGroups` says whether that is every
  group), and a write must be allowed for the stored row's group and for the
  requested `groupId` (403 `group_forbidden`; a group no longer active is 409
  `group_inactive`). Moving a weekly meeting to another group moves its stored
  coming dates with it; changing its weekday removes them. A write that
  removes or brings back another active group's meeting as a side effect needs
  that group too (403 `group_forbidden`): retiring a weekly meeting or changing
  its weekday when one of its dates was given to another group, and removing
  such a date, which brings back the weekly meeting's group's meeting.
  Meetings of retired or merged groups never show, and combining groups moves
  both tables' rows to the group kept.
- **Conductor.** Optional. When one is named he must be an active brother who
  is an elder or ministerial servant, of any group, a member on the date
  (joined by it, not left before it: 409 `conductor_not_eligible`) and not away
  on it for the whole week (409 `conductor_away`, the same reading as the
  Service Schedule's weekday lead). A weekly meeting is checked against its
  next date on or after today, a date change against its date, and only when
  the conductor, the weekday or date, or a cancelled date's status changes. A
  cancellation never checks him. `candidates` lists the brothers who may be
  picked, `{id, displayName, groupId, appointment, awayDates}`, every active elder
  and ministerial servant of the congregation (a Group Overseer's bundle too), the
  manager's own groups first; more than 500 is 413 `too_many_candidates`.
  `awayDates` (since plugin 0.1.321) lists only the meeting dates of the bundle
  on which he is away, never why.
- The Zoom link and location notes are encrypted (`field_service_meeting.details`)
  bound to the row id with no group, so moving a meeting never rewraps them.
  Details that cannot be decrypted are listed as `null`; a date of that
  meeting can still be cancelled or changed, but a save that sends only one of
  `zoomUrl` and `locationNotes` for that row is 409 `details_unreadable` (send
  both). Audit events (`field_service_meeting.arrangement_create`, `…_update`,
  `…_retire`, `field_service_meeting.date_create`, `…_update`, `…_remove`) carry
  ids, dates, statuses and `detailsChanged` only.
- Retiring a weekly meeting and removing a stored date from a phone recheck,
  under the access lock, that the phone is still connected (401
  `mobile_auth_failed`).
- **Whole congregation** (since plugin 0.1.207, schema 1.0.66, app 0.47.0;
  fixture `wholeCongregation`). A meeting for the whole congregation is
  stored and sent with `groupId` 0 and `groupName` `"Whole congregation"`
  (weekly meetings, dated changes and one-offs alike). Only accounts with
  `canManageAllGroups` (Coordinator, Service Overseer, Secretary) may create,
  change, move to or from, cancel or remove one (403 `group_forbidden`); a
  Group Overseer's bundle lists them read-only. `groups` holds real groups
  only: clients add the "Whole congregation" choice when `canManageAllGroups`
  is true. Apps before 0.47.0 reject `groupId` 0, so the bundle leaves every
  group 0 arrangement and meeting out unless the request has
  `wholeCongregation=1` (new clients always send it). `GET /assignments`
  lists them for every linked publisher with his own group's meetings, in date
  and time order within the same cap of 8. Whole-congregation meetings count
  towards the 60 weekly meetings; combining or deleting groups never touches
  them.
- **Conductor rotation** (since the same release; fixture `rotation`). A
  weekly meeting has one conductor (`conductorParticipantId`) or a rotation
  (`conductorRotation`: 2 to 12 different eligible brothers in order), never
  both. Every arrangement in an answer carries `conductorRotation`
  (`[{participantId, name}]`, empty when there is none) and
  `rotationStartDate` (the date of the first turn, `null` with no rotation).
  Saving a non-empty `conductorRotation` sets it and clears
  `conductorParticipantId`; saving `conductorParticipantId` (a brother or
  `null`) clears the rotation, so an older app that picks one conductor
  replaces it; an empty list or `null` clears it. Both non-empty, fewer than
  2, more than 12, a brother twice, or `rotationStartDate` without
  `conductorRotation` is 400 `rotation_invalid`. `rotationStartDate` is
  optional with a rotation: absent, it is the meeting's next date on or after
  today; given, it must fall on the meeting's weekday (400 `invalid_weekday`).
  Each brother is checked on save to be an active elder or ministerial
  servant who is a member on `rotationStartDate` (or the next meeting once it is past) (409 `conductor_not_eligible`);
  being away is not checked. The brother for a date is
  `conductorRotation[((weeks from rotationStartDate) mod n + n) mod n]`,
  strictly by calendar, so a cancelled week still uses its turn. When the
  weekday changes, `rotationStartDate` moves to the new day's next date on or
  after today and the list turns so the brother due next stays next. Every
  meeting carries `conductorFromRotation` (true for a weekly date of a
  rotating meeting with no stored change of its own, or one only cancelled)
  and `conductorAway` (true when that brother is away on the date by the
  whole-week reading; always false otherwise). An away brother is never
  replaced automatically: the screens show "Away — change overseer" and the
  manager saves a dated change naming another conductor. Since plugin 0.1.312
  `conductorAway` is true for any conductor who is away on a meeting that takes
  place, whether he takes turns, conducts every week or was chosen for the
  date. A dated change of a
  rotating meeting starts from that date's brother, so `detailsChanged`
  compares against him; saving such a date with only its time changed while
  he is away is 409 `conductor_away`. In `GET /assignments` a meeting whose
  conductor is away shows `conductorName: null`. The order is kept in
  `field_service_meeting_rotations` and the first turn in the arrangement's
  `rotation_start_date`; retiring the meeting removes them, and a brother in
  any rotation cannot be deleted (`participant_has_history`).
- **Change overseer** (since plugin 0.1.312, app 0.86.0; fixture
  `changeOverseer`). No new route: `PUT /field-service-meetings/dates` with
  only the conductor, as exactly `{arrangementId, date,
  conductorParticipantId}`, or `{overrideId, rowVersion,
  conductorParticipantId}` when the date has a stored change. It never touches
  the arrangement or its rotation, so every other date keeps its brother.
  Since the same release every meeting carries `started` (`true` from its
  start time on, by the congregation's clock; missing means `false`). For a
  repeating meeting the apps offer the dates that have not started; opened
  from one date, they keep that date.
- **Can't make it** (since the same release; fixture `cannotMakeIt`).
  `GET /assignments` also lists the meetings of other groups the person
  conducts (kept first when there are more than 8), and every item carries
  `noticeTarget`: `fsm:{arrangementId, or a one-off's overrideId}:{date}` on a
  meeting they conduct that takes place while they are not away and has not
  started, else `null`.
  It is sent with `POST /assignment-notices` and withdrawn like any other
  notice, under the same time limits. The notice's `kind` is `field_service`;
  `part` reads "Field service meeting — Group 1, 08:30". It is listed and
  marked handled only on an administrator device that holds
  `field-service:write` and whose account manages every active group. It is
  hidden while someone else has the date.
- **Types** (since plugin 0.1.219, schema 1.0.68, app 0.59.0; fixture
  `types`). Every arrangement, meeting and `GET /assignments` item carries
  `type`: `midweek`, `cart_witnessing` or `afternoon_witnessing` (shown as
  Midweek, Cart Witnessing, Afternoon Witnessing, in that order). Rows from
  before the release are `midweek`. A save without `type` creates `midweek`
  and keeps the stored type on a change; new clients send `type` only when it
  is not `midweek` (create) or when it changed, so a plain Midweek weekly
  meeting is sent exactly as an older app sends it. A repeating meeting's type
  lives on the meeting and its stored dates always have the same type: a
  different `type` on one date is 400 `invalid_request`; a one-off has its
  own type, which may be changed. **Cart Witnessing** is for a real group and
  has no conductor and no rotation, and these rules follow the type after the
  save, read from the stored row when the request has no `type`: `groupId` 0
  is 403 `group_forbidden`, and a save that names a `conductorParticipantId`,
  a non-empty `conductorRotation` or a `rotationStartDate` is 409
  `conductor_not_eligible` (null, `""` and `[]` are accepted). Changing a
  meeting to `cart_witnessing` clears its conductor, its rotation and the
  conductors of its stored dates, and is 403 `group_forbidden` while one of
  its dates from today on is for the whole congregation. Types are never
  hidden from older apps.
- **Monthly meetings** (since the same release; fixture `monthly`). An
  arrangement carries `repeat` (`weekly` or `monthly`) and `monthWeek` (`null`
  for weekly; 1 to 4 for the first to fourth, 5 for the last such weekday of
  the month); `weekday` stays 1 to 7. A save without `repeat` creates a weekly
  meeting and keeps the stored repeat on a change; `monthWeek` is required for
  monthly and must be `null` or absent for weekly (400 `invalid_request`). A
  monthly meeting is held once in every calendar month: day = 1 + ((weekday −
  weekday of the 1st + 7) mod 7) + 7 × (`monthWeek` − 1), or for the last:
  days in the month − ((weekday of the last day − weekday + 7) mod 7). Months
  are stepped as whole numbers, never by adding a month to a date. Every
  meeting carries `repeat`: `once` for a one-off, else its arrangement's.
  **The bundle lists monthly arrangements and their meetings (generated dates
  and stored changes, also one that sits in the caller's group while its
  meeting belongs to another) only when the request has `monthly=1`**,
  because apps before 0.59.0 read every arrangement as weekly; new clients
  always send it. `GET /assignments` has no such flag and lists monthly dates
  for everyone. A date that is not a date of the meeting is 400
  `invalid_weekday`, for both repeats. A rotation works as for a weekly
  meeting, one brother per meeting: the brother for a date is
  `conductorRotation[(months from rotationStartDate's month to the date's
  month) mod n]`; `rotationStartDate` defaults to the next date on or after
  today and must be a date of the meeting (400 `invalid_weekday`). Changing
  `weekday`, `repeat` or `monthWeek` moves `rotationStartDate` to the next
  meeting and turns the list so the brother due next stays next; a client
  that changed neither the list nor the first turn sends neither key. A new
  weekday removes the meeting's stored dates from today on; a change of
  `repeat` or `monthWeek` on the same weekday removes only the stored dates
  that are no longer dates of the meeting, so a cancelled or changed date
  that still fits stays as it is. Every save of an arrangement raises its
  `rowVersion`, so a client whose list is from before the change gets 409
  `stale_row` on Edit and Retire.
- **Groups take turns** (since plugin 0.1.334, schema 1.0.93, app 0.98.0;
  fixture `groupTurns`). A repeating `cart_witnessing` arrangement may have 2
  to 12 different active groups in order from `groupTurnsStartDate`. Every
  arrangement carries `groupTurns` (`null`, or `{startDate, groups, dates}`)
  and every meeting `groupTurn` (`null`, or `{turnGroupId, turnGroupName,
  chosen, skipped, movesOn, specialWeek, events}`). The arrangement has
  `groupId` 0 and `groupName` "Groups take turns".
  - Turns are counted: the turn's group of a date is `groups[(dates from
    startDate up to, not including, this one that use a turn) mod n]`. A held
    date uses a turn, also when another group was chosen for it; so does a
    cancelled one whose group misses its turn (`movesOn` false). Any other
    skipped date does not, and its `turnGroupId` goes on the next date.
  - `skipped` is `none`, `cancelled` (by hand) or `special_week`: nothing is
    stored for the date and an event of its Monday-to-Sunday week cancels the
    weekend meeting (Saturday and Sunday) or the midweek meeting (Monday to
    Friday). Such a date has `status: "cancelled"`, no `overrideId` and
    `changed` false. `events` names every event of the week, and `specialWeek`
    says whether one of them cancels, also when the date is held.
  - `groupId` and `groupName` of a date are who goes: the chosen group, else
    the turn's; on a skipped date who would have gone.
  - `groups` lists only active groups, from the one due on `startDate`, which
    is never before today: what is over is left behind, so a past week can
    never move a turn to come. Once today's meeting has begun, `startDate` and
    `groups` are those of the date after it (fixture `arrangementOnceBegun`),
    while `dates` still begins with today's. `dates` has the next 13 dates (6 of a monthly
    meeting) from today in the full meeting shape, skipped ones too, whatever
    `from` and `to` ask for. The answer to a save has them too.
  - **Without `groupTurns=1` the bundle has nothing of these meetings**, not
    even a date with a chosen group, because apps before 0.98.0 would show
    them as one group's. They are group 0, so a client also sends
    `wholeCongregation=1` (and `monthly=1`).
  - Only an account that holds every active group may add, change or retire
    such a meeting or change, cancel or remove a date of it, whatever group
    the date shows (403 `group_forbidden`). Others get all its dates with
    every group's name, to read.
  - Saving the arrangement: `groupTurns` with `groupTurnsStartDate` starts or
    replaces the turns, with `groupId` 0 or absent. The first turn must be a
    date of the meeting (400 `invalid_weekday`), and may be `null` only when
    the turns start: then it is the next date. On a meeting that has turns a
    list without it is 400 `invalid_request`, since the stored one may have
    moved on since the form was opened. A first turn today, once that meeting
    has begun, is the next date instead, unless the list still begins with the
    group that went (fixture `reorderOnceBegun`). On a later day too, a list
    whose first turn is over by then goes on after the groups that went last
    when it begins with them; any other list, a new meeting and one whose groups
    start to take turns begin at the next date (fixture `reorderDaysLater`). The
    bundle's `now` lets a form show the right one (fixture `formFirstTurn`). An absent list stays as it is. An empty
    list or `null`, or another `type`, ends the turns and needs `groupId`. Too
    few or too many groups, a group twice, a list for another type and a list
    with a real `groupId` are 400 `invalid_request`; a group that is not active
    is 409 `group_inactive`.
  - Saving a date: `groupId` 0 is whoever's turn it is, another id is chosen
    for this date only. `status: "cancelled"` moves the turn on unless
    `turnMovesOn` is false; while the date stays cancelled an absent
    `turnMovesOn` keeps what was said. The key is only for a save that cancels a
    date of such a meeting (400 `invalid_request` otherwise). `status:
    "scheduled"` for a date in a special week holds it. `detailsChanged` is
    worked out afresh on each save: true when the time, place, link, notes or a
    chosen group differ from the meeting. A held date that no longer differs in
    any of them is not stored any more, except in a special week: the answer has
    no `overrideId` then. A date before today is 400 `invalid_weekday`; so is
    one before the first turn when `turnGroupId` is absent.
  - Every skip, hold and undo sends `turnGroupId`, the date's `turnGroupId` as
    the person saw it. When it is another group's turn by now, groups no longer
    take turns there, the meeting or the stored date named by `overrideId` is
    gone, the meeting is held on another day, or its first turn was put off past
    the date, nothing is saved (409 `stale_row`, fixture `turnSeenHasChanged`): a
    skip of an earlier week or a new event changes whose turn a date is, but not
    its `rowVersion`. Absent, it is not checked, and what is gone is 404
    `not_found` or 400 `invalid_weekday` as for any other meeting.
  - `GET /assignments` has no flag: it lists a date to the group in `groupId`
    only, one cancelled by hand as cancelled, and a `special_week` one not at
    all.
- **Start time** (since plugin 0.1.219). `startTime` is stored and sent as
  `HH:MM`; a save also accepts `H:MM`, `H.MM`, `HhMM`, `HMM` and `HHMM`
  ("8.30", "830" and "0830" are all 08:30). Anything else is 400
  `invalid_time`.
- **Schedule PDF** (since plugin 0.1.219; fixture `schedulePdf`).
  `GET /field-service-meetings/schedule-pdf?month=&year=[&months=]` answers
  the PDF for 1 to 3 months. It only looks forward: no date before the
  congregation's today is printed, and a period that ends before today is
  400 `invalid_period`, answered before the PDF allowance is spent. It lists
  what the caller's managing screen lists (the account's active groups and
  the whole congregation, monthly meetings included), under the three types
  in order, without Zoom links or location notes. Where groups take turns, a
  date whose turn moved on has "Not held" in place of a group. An account with
  no active
  group is refused like that screen: 403 `forbidden` here, 403
  `clm_group_scope_required` on the browser route. The browser route under
  `/clm/v1` answers `{fileName, mimeType, pdf}` with the PDF in base64. Audit
  events `mobile.field_service_meetings.schedule_pdf` and
  `field_service_meetings.schedule_pdf` carry the month, the row count and
  the byte size.
- **Older apps** (before 0.59.0: 0.57.5 to 0.58.1) send no `type`, `repeat`
  or `monthWeek` and no `monthly=1`: they list no monthly meeting, add only
  Midweek meetings,
  and are held to a stored Cart Witnessing meeting's rules. The exact bodies
  and answers are the fixture's `olderApps` section; what their screens then
  show is in [FIELD-SERVICE-MEETINGS.md](FIELD-SERVICE-MEETINGS.md#older-apps).

### Privacy notice

Since plugin 0.1.239 (schema 1.0.71, app 0.69.0). Shared fixture:
`contracts/fixtures/mobile-privacy-notice-v1.json`. No device scope was
added: `POST /privacy-notice/acknowledgement` accepts `schedule:read` or
`session:self`, the same as `GET /me`, so every connected device can send it
and no installed app is disconnected.

The Secretary or Coordinator writes the notice in WordPress (Congregation
Assistant > Privacy & Access > Privacy Notice) and switches it on. It is a notice that a person
confirms they have read. It is not a request for permission, and nothing in
the API or the apps calls it one.

- **`GET /me`** adds `privacyNotice` only when all three are true: the notice
  is on, the device has a linked person (`participant.participantId` is not
  null), and that person has no record for the current revision. Otherwise the
  key is left out; it is never null.
  - `revision`: whole number, 1 to 999999. The server sets it.
  - `text`: plain text, 1 to 6000 characters, line breaks as `\n` only, no
    tabs. It is never HTML: show it as plain text. Characters such as `<`,
    `&` and `%` arrive as the Secretary typed them. It never starts or ends
    with white space, including a no-break space.
  - `buttonLabel`: 1 to 40 characters, one line, plain text under the same
    rules. The default is "I have read and understand".
  - The server counts these lengths in UTF-16 units (an emoji counts as two).
    The apps count code points (an emoji counts as one), which is the looser
    rule, so they accept everything the server sends.
  - If the notice cannot be read, the server logs it and leaves the key out.
    `GET /me` never fails because of the notice.
- **`POST /privacy-notice/acknowledgement`** takes exactly
  `{"revision": N}` and answers 200 `{"acknowledged": true, "revision": N}`.
  - The body names only the revision. The record's hash is of the text
    WordPress holds for that revision when the request arrives, so after a
    correction saved without "Ask everyone to read it again" it is the
    corrected text's hash even for a device still showing the earlier wording.
  - The record is per person, once for all their devices. A second request,
    from the same device or another of the person's devices, answers the same
    200 and writes nothing. Two devices at once leave one record: the person's
    row is locked first, and the table is unique on person and revision.
  - 409 `privacy_notice_changed` when `N` is not the current revision, or the
    notice has been switched off. The app loads `GET /me` again and shows
    whatever it now says.
  - 403 `participant_required` when the device has no person (an
    administrator device whose account is not linked to a publisher, or a
    territory-only device). Such a device is never sent `privacyNotice`.
  - 400 `invalid_request` when the body is not exactly one whole number from
    1 to 999999.
  - Error bodies are the usual WordPress shape: `{"code": "clm_<code>",
    "message": "...", "data": {"status": N}}`.
- **What the apps do.** While `GET /me` carries `privacyNotice`, the app shows
  the text with one button and nothing else, apart from Disconnect, so nobody
  is held on the screen. On 200 the app clears the notice at once. A missing,
  null or malformed `privacyNotice` means "no notice": the app never blocks or
  fails on it.
- **Older servers and older apps.** A plugin before 0.1.239 never sends the
  key. An app from before the feature ignores the key and never shows the
  screen; the server does not refuse its other requests. Those people stay
  under "Not yet read" in WordPress, as do people with no connected device.
- **Offline.** An app that opens without a fresh `GET /me` (offline, or from
  its saved copy) does not show the notice until it next reaches the server.
- **The revision.** It becomes 1 the first time a notice with text is saved.
  It goes up by one only when the Secretary ticks "Ask everyone to read it
  again", so correcting a typo does not ask everyone again. Text written
  after the notice had been emptied is a new notice and also gets the next
  revision. Earlier records stay as history.

What is stored is in
[PRIVACY-SECURITY.md](PRIVACY-SECURITY.md#privacy-notice-read-records).

### Families

Since plugin 0.1.336 (app 0.99.0). Shared fixture:
`contracts/fixtures/mobile-families-v1.json`. No device scope was added: the
routes use `emergency:read`, and the device's account must hold
`clm_manage_emergency`, checked on every call (403 `forbidden`).

The apps' **Families** tab shows who is in which family. It never opens the
emergency details, so its routes read no emergency record, no invite link and
no deletion request; those stay under `/emergency-families`.

- **`GET /families`** answers `{groups, families}`: the groups of the account
  in the congregation's own order, and the families of each group by name.
  Each family is `{id, groupId, groupLabel, name, memberCount, createdAt,
  updatedAt, members}`, each member `{id, participantId, firstName, lastName,
  relationship, isPrimaryContact, canReportForFamily, current}`. `current` is
  false when the publisher is inactive or has left. The list has no notes.
  Audited as `mobile.families.list`, with how many.
- **`GET /families/{id}`** is the same with `notes`. Audited as
  `emergency.family.reveal`, because the notes are private.
- **Changes** follow the rules of `/emergency-families`: every member is in the
  family's group, a family has at most one primary contact, and letting a
  member send reports for somebody new also needs `clm_manage_field_service`
  (403 `group_forbidden`). Leave `notes` out of a change to keep them. Since
  plugin 0.1.342 the detail says `checksVersion: true`, and a change may carry
  the `updatedAt` it read as `expectedUpdatedAt`: a family that somebody changed
  since is left as it is (409 `stale_row`). Without the key nothing is compared,
  and an older plugin refuses it. A family
  with members or emergency information cannot change its `groupId` (409
  `rekey_required`): the Group Builder in WordPress moves the whole family.
- **Deleting a family** also deletes its emergency record and invite links.
- The people who can be members come from `GET /emergency-participants`.
- A plugin before 0.1.336 answers 404 `rest_no_route`.

### Emergency info request

Since plugin 0.1.336 (app 0.99.0). Shared fixture:
`contracts/fixtures/mobile-emergency-info-request-v1.json`. The Coordinator or
the Secretary asks every family in WordPress (Congregation Assistant >
Emergency) to look at its emergency information. No device scope was added.

- **Who is asked.** The family's primary contact, and every member who may send
  the family's reports: whoever may change the details in the app
  (`Emergency::can_edit_household()`). Not somebody inactive or who has left.
- **`GET /me`** adds `emergencyInfoRequest` while the request is on and the
  family has not answered it: `{revision, message, requestedAt, familyId,
  familyName, hasRecord}`. Otherwise the key is left out, never null. When the request
  cannot be read, the server logs it and leaves the key out.
- **An answer** is anything that saves the record after `requestedAt`: a save
  in the app (`PUT /self-emergency-info`), the family's secure link, an
  overseer who enters it, or **`POST /self-emergency-info/confirm`** when
  nothing changed. One answer is for the whole family.
- **Confirming** takes exactly `{"expectedUpdatedAt": "..."}`, the `updatedAt`
  of the details that were shown, and answers `{"confirmed": true,
  "familyId": "...", "updatedAt": "..."}`. That `updatedAt` is the record's new
  version: the next save must send it as `expectedUpdatedAt`. Refused with 409 `stale_row` (somebody changed the
  record since), 409 `emergency_record_missing` (there is nothing to confirm
  yet), 409 `emergency_no_family` and 403 `emergency_not_primary`. Audited
  without content (`mobile.emergency.self_confirm`).
- **The notification** is sent when the request is switched on, and again with
  **Ask everyone again**. An unread one is marked read when the family answers,
  when the request is switched off, and when everyone is asked again; and for a
  person who may no longer answer, because the family was deleted, they were
  taken out of it or somebody else is its primary contact. See
  [the Inbox](#personal-notification-inbox-inbox-inboxversion).
- **The message** has at most 480 characters, as many as a notification holds
  (`limits.messageMaxLength` for the console), because an older app shows only
  the notification. A longer one is refused with 400.
- Moving a family to another group, or combining groups, is no answer: the
  record keeps its `updatedAt`.
- An app from before the feature ignores the key and shows the notification as
  a plain "Update".

The console's `GET` and `PUT /clm/v1/emergency/info-request` say for every
family what is next (`done`, `app`, `link` or `overseer`), with `counts` that
add up. A family whose members are all inactive or have left is in neither the
list nor the counts, since nobody in it can answer; a family without any members
is in both. `primaryContactName` is null when the primary contact is inactive or
has left. `PUT` takes `{enabled, message, askAgain, expectedVersion}`, where
`expectedVersion` is the `request.version` the page was shown (409
`emergency_info_request_out_of_date` after any change since), and also answers
`notified`, how many people got the notification.

### Pioneer hours

Since plugin 0.1.240 (schema 1.0.72, app 0.70.0). Shared fixture:
`contracts/fixtures/mobile-pioneer-hours-v1.json`. No device scope was added:
the three routes reuse `assignments:self`, like the monthly report, so every
participant device and every administrator device linked to a publisher can
call them and no installed app is disconnected. Since plugin 0.1.269 (schema
1.0.73, app 0.71.0) auxiliary pioneers use it too, with a fourth route under
the same scope; see [Auxiliary pioneers](#pioneer-hours-for-auxiliary-pioneers)
below. Everything up to that part describes the regular pioneer's log, which
0.1.269 did not change.

A regular pioneer keeps their hours day by day, to see how the service year
is going. The log is private to the pioneer:

- A current publisher (active, not past a leave date) whose record says
  **Regular pioneer** (`pioneer_status` is `regular`) has the log described
  here. A current publisher who is not a pioneer has the auxiliary log for
  the months they are approved to auxiliary pioneer (below). From schema
  1.0.86 a special pioneer and a field missionary have the log without a goal
  ([below](#pioneer-hours-without-a-goal)). Every other publisher has none.
- Only the device's own publisher is ever read or written. Nobody keeps it
  for someone else: **Report for someone else** and family reporting do not
  apply, and the routes take no participant id.
- No administrator, group overseer, WordPress screen, export or other route
  reads it. It never changes the monthly report (`GET`/`PUT /reports`).

A service year runs from 1 September to 31 August and is named by the year it
ends in. The current service year and the one before are open, up to the
congregation's today (site time zone). Times are whole minutes; the apps show
them as hours and minutes ("12 h 30 min").

Credit time is for an approved assignment, so a day with credit time also
says which kind of assignment it was. The kinds are a closed list the server
owns (`Pioneer_Hours::CREDIT_KINDS`), in the order the apps show them:

| `creditKind` | Label |
| --- | --- |
| `ldc` | LDC (construction or maintenance) |
| `bethel` | Bethel service |
| `assembly` | Assembly or convention work |
| `school` | Theocratic school |
| `hlc` | Hospital Liaison Committee |
| `other` | Other approved assignment |

The apps keep their own copy of the labels (the fixture's `wording` block,
tied by contract tests) and show a kind they do not know, from a newer
plugin, as "Other approved assignment". The server sends no totals by kind:
the apps' **Credit** view adds up the entries of the service year shown. The
apps' **Calendar** view needs nothing more than the answers below.

**Credit limit per month.** The credit time of all days of one calendar
month together can be at most 55 hours (3300 minutes,
`Pioneer_Hours::MONTH_CREDIT_LIMIT_HOURS`), whatever the assignments. Time in
the ministry (`minutes`) is not limited by it. The server checks it on every
`PUT`, under the same lock as the write: it adds the credit time of the
month's other days to the day's new `creditMinutes` and refuses with 409
`pioneer_hours_credit_limit` when the sum is over the limit. Less credit time
than the day held, or the same amount (a retry, other hours, another
assignment or note), is never refused, also when the stored month is already
over the limit; neither is a `DELETE`. Reading never fails because of it. The
apps show "Credit this month: {used} of 55 hours." in the day form, with the
month's credit time as it would be after saving, and show the refusal
sentence and disable **Save** before anything is sent when it would pass the
limit (the fixture's `wording.creditThisMonth`, `wording.creditLimit` and
`creditLimitExamples`). They take the limit from `monthCreditLimitHours`;
when an older plugin does not send it they check nothing.

- **`GET /me`** adds `pioneerHours: true` only for a current regular pioneer.
  The key is left out otherwise (never false), and also when it cannot be
  read: `GET /me` never fails because of it. A plugin before 0.1.240 never
  sends it. An auxiliary pioneer never gets this key: they get
  `pioneerHoursAuxiliary: true` (since plugin 0.1.269, below). The apps show
  the **Pioneer hours** entry point only while one of the two is there; apps
  from before 0.1.269 know only `pioneerHours`.
- **`GET /pioneer-hours`** (optional `?serviceYear=YYYY`, the current service
  year when left out) answers:
  - `contractVersion`: 1.
  - `eligible`: true.
  - `serviceYear`: the year shown; `serviceYears`: `[current, previous]`, the
    only two that can be asked for.
  - `yearGoalHours`: 600; `monthGoalHours`: 50.
  - `monthCreditLimitHours`: 55, the most credit time one calendar month can
    hold (see above). Not sent by a plugin copy from before the limit.
  - `creditKinds`: the six kinds above as `[{kind, label}]`, in display
    order, so the apps do not hard-code the order.
  - `today`: the congregation's date, `YYYY-MM-DD`. A later day cannot be
    saved.
  - `months`: always twelve, September first:
    `{year, month, minutes, creditMinutes, entries}`. `minutes` and
    `creditMinutes` are the month's sums. `entries` are that month's days in
    date order: `{date, minutes, creditMinutes, creditKind, note}`.
    `creditKind` is one of the kinds when `creditMinutes` is above 0 and
    null when it is 0. A stored day that has credit time and no kind, or a
    kind this plugin version does not know, is answered as `"other"` (never
    an error, never left out), so the pioneer can open the day and choose
    the assignment; the stored row changes only when the day is saved.
    `note` is `""` when there is none, never null.
  - `totalMinutes`, `totalCreditMinutes`: the year's sums.
  - Someone who is not a current regular pioneer gets 200
    `{"contractVersion": 1, "eligible": false}` and nothing else, whatever
    `serviceYear` says, unless the request carries `auxiliary=1` and the
    person is an auxiliary pioneer (below).
  - 400 `pioneer_hours_year_out_of_range` for any other service year; 400
    `invalid_request` when `serviceYear` is not a whole number.
- **`PUT /pioneer-hours/{date}`** (`date` is `YYYY-MM-DD`) takes
  `{"minutes": N, "creditMinutes": N, "creditKind": "..." or null,
  "note": "..."}`. `minutes`, `creditMinutes` and `note` are always
  required, and no other key is accepted:
  - `minutes` and `creditMinutes` are whole numbers from 0 to 1440 (JSON
    numbers, not text), and not both 0.
  - `creditKind` is required when `creditMinutes` is above 0 and must be one
    of the kinds above. When `creditMinutes` is 0 it must be null or left
    out, and nothing is stored for it. The apps send all four keys, with
    `"creditKind": null` for a day with no credit time.
  - `note` is text of at most 190 characters, `""` or null for none. It is
    kept as one line of plain text: line breaks and tabs become spaces, and
    control and invisible formatting characters are removed.
  - There is one entry per day: saving a day again replaces it. Saving the
    same values again writes nothing, so a retry after a lost answer is safe.
    The same day with another `creditKind` is a change.
  - Answers 200 `{contractVersion, serviceYear, today, month, totalMinutes,
    totalCreditMinutes}`: `serviceYear` is the day's service year, `today` is
    the congregation's date at that moment, `month` is that day's month in
    the shape `months` uses, and the totals are that service year's.
  - Clients take `today` from every answer, so a screen left open past
    midnight learns the new day, and read `GET /pioneer-hours` again when the
    open view comes back to the foreground.
- **`DELETE /pioneer-hours/{date}`** takes no body and answers the same
  shape. A day with no entry answers the same way and changes nothing.
- **`POST /pioneer-hours/carry-forward`** (since plugin 0.1.275) takes
  `{"year": YYYY, "month": M}` (both whole numbers, no other keys). Under the
  pioneer's row lock it takes `leftoverMinutes = total % 60` of that calendar
  month, where `total` is the time in the ministry plus, for a regular
  pioneer, the credit time. The minutes are moved, not copied: they come off
  the source month's `minutes`, latest day first, and are added to `minutes`
  on the 1st of the next month, whose credit time and note stay. Credit time
  is never turned into time in the ministry, a day with a note keeps at least
  one minute, and a day left with nothing is removed. Asking again therefore
  finds nothing left (400 `pioneer_hours_no_leftover`), so a repeated request
  cannot count the minutes twice. An auxiliary pioneer needs both months
  approved (403 `pioneer_hours_month_not_approved`). From schema 1.0.86 the
  body may also hold `separateCredit: true`, from an app whose monthly report
  has the **Credit hours** box: `total` is then the time in the ministry only.
  An app sends it only when `GET /reports` said `reportsCredit`, because an
  older plugin refuses the key. Answers 200 with the same
  shape as `PUT`/`DELETE` for the target month plus `carriedMinutes` and
  `targetDate`; the source month changed too, so read the log again.
- **Refusals** (the usual shape, `{"code": "clm_<code>", "message": "...",
  "data": {"status": N}}`):
  - 403 `pioneer_hours_forbidden` on `PUT`, `DELETE` and `POST /carry-forward`
    when the publisher is not a regular or special pioneer, a field missionary
    or an auxiliary pioneer (read again under the lock).
  - 403 `participant_required` when the device has no publisher, or its
    publisher is no longer current.
  - 400 `pioneer_hours_future_date` on `PUT` or `POST /carry-forward` when the
    target day is after the congregation's today.
  - 400 `pioneer_hours_date_out_of_range` for a day outside the current and
    the previous service year.
  - 400 `pioneer_hours_empty` when both numbers are 0 ("Enter the hours or
    the credit hours for this day."; for someone who is not a pioneer, who
    has no credit hours to enter, "Enter the hours for this day.").
  - 400 `pioneer_hours_no_leftover` ("There are no leftover minutes to carry
    forward for this month.") on `POST /carry-forward` when the source month
    is whole hours already, or its left-over minutes are not time in the
    ministry that can be moved.
  - 400 `pioneer_hours_note_too_long` for a note over 190 characters.
  - 400 `pioneer_hours_credit_kind_required` ("Choose the assignment for the
    credit hours.") when `creditMinutes` is above 0 and `creditKind` is
    missing or null.
  - 409 `pioneer_hours_credit_limit` ("Credit hours cannot be more than 55
    hours in a month.") on `PUT` when the day's new credit time, added to the
    credit time of the other days of its calendar month, is over 55 hours.
    Nothing is written. Not sent when the day's credit time stays the same
    or goes down.
  - 409 `pioneer_hours_day_limit` ("Carrying these minutes forward would pass
    24 hours on the 1st of the next month.") on `POST /carry-forward` when
    adding the leftover minutes would exceed 1440 minutes on the 1st of the
    next month. Nothing is written.
  - 400 `invalid_request` for any other bad value: a missing or unknown key,
    a number that is not a whole number from 0 to 1440, a `creditKind` that
    is not one of the kinds, a `creditKind` other than null with no credit
    time, a note that is not text, or a date that is not a real day.
- **Limits.** Writes count toward the device's ordinary limit of 60 writes in
  15 minutes (429 `rate_limited`), so the apps save one day per request as
  the person enters it and do not replay a backlog in a burst.
- **Older servers and older apps.** A plugin before 0.1.240 has no such
  routes (404) and never sends `pioneerHours`; the apps then show no entry
  point. An app from before the feature never calls them. An app from before
  0.1.269 gets exactly the answers described up to here: it never sees
  `pioneerHours` for an auxiliary pioneer and never sends `auxiliary=1`.
- **Offline.** Nothing is saved for later: a save that does not reach the
  server is shown as failed and the person tries again.
- **What is kept.** One row per pioneer and day, with the kind of
  assignment when the day has credit time; the note is encrypted.
  Entries from before the previous service year are deleted each day, and all
  of a person's entries are deleted with their record. Someone who stops
  being a regular pioneer gets `eligible: false` from then on when the
  client does not send `auxiliary=1`, and their entries go by the same rule;
  a special pioneer or field missionary keeps the whole log through `totals=1`
  ([below](#pioneer-hours-without-a-goal)).
  If their record then says they are not a pioneer, a client that sends
  `auxiliary=1` shows the kept days that have time in the ministry as
  read-only months (below): they can read and delete them, never the credit
  time. Each save and delete is audited as `pioneer_hours.save` or
  `pioneer_hours.delete` with no day, hours, assignment or note.
  See [PRIVACY-SECURITY.md](PRIVACY-SECURITY.md#pioneer-hours).
<a id="pioneer-hours-without-a-goal"></a>
**Special pioneers and field missionaries** (from schema 1.0.86) keep the same
log without any goal, only totals.

- `GET /me` adds `pioneerHoursTotals: true` for them, and never together with
  `pioneerHours` or `pioneerHoursAuxiliary`. The key is left out otherwise.
- `GET /pioneer-hours?totals=1` (`totals` is exactly `1`; `serviceYear` as
  above) answers `mode: "totals"`, `yearGoalHours: null`,
  `monthGoalHours: null`, `allowCredit: true` and no `monthCreditLimitHours`:
  the 55-hour limit belongs to the regular pioneer's goal. The months are
  those of a regular pioneer. Without the parameter they get
  `eligible: false`, as before, so an older app shows nothing it cannot read.
  Everyone else's answer is the same with or without it.
- `PUT`, `DELETE` and carry-forward work as for a regular pioneer.
  `PUT /pioneer-hours/goal/{period}` is refused (400
  `pioneer_hours_goal_not_changeable`).
- The log follows what the person's record says now. After a change between
  regular pioneer, special pioneer and field missionary during the service
  year the same days are shown, with or without the goal.

<a id="pioneer-hours-for-auxiliary-pioneers"></a>
**Auxiliary pioneers** (since plugin 0.1.269, schema 1.0.73, app 0.71.0).
A current publisher who is not a pioneer (`pioneer_status` is `none`) uses
Pioneer hours in auxiliary mode: time in the ministry only, for the months
they are approved to auxiliary pioneer, with a goal of 30 or 15 hours for
each month. The log is as private as a regular pioneer's, and no device scope
was added.

- **Which months are approved.** A month with an approved application; and,
  while **Continuous auxiliary pioneer** is ticked on the record, every month
  from the one the continuous service began. That start is stored when the
  tick is set (`continuous_auxiliary_since` on the publisher's row: the
  approved month when an application set the tick, this month when it was
  ticked by hand in WordPress) and cleared when the tick is removed. For a
  record ticked before 0.1.269, the upgrade stored the month of the latest
  approved continuous application as the start, and someone ticked by hand
  got the month of the upgrade.
  Months before the first known start are never approved. Only the current
  and the previous service year are open, as for a regular pioneer.
- **Who is in auxiliary mode.** Someone who has, in those two service years,
  an approved month, or a month that is not approved but still holds their
  own time in the ministry (a *read-only* month, below). Once neither is
  left they are not eligible.
- **`GET /me`** adds `pioneerHoursAuxiliary: true` for such a person and never
  `pioneerHours`; a regular pioneer gets `pioneerHours` and never
  `pioneerHoursAuxiliary`. The key is left out otherwise (never false), and
  when it cannot be read.
- **Older apps are told nothing new.** An app or page from before 0.1.269
  shows the regular log whenever it sees `pioneerHours` and cannot read the
  auxiliary answer (`yearGoalHours` is null there). So `pioneerHours` stays
  for regular pioneers only, and `GET /pioneer-hours` gives the auxiliary
  answer only when the request carries the query parameter `auxiliary=1`
  (exactly `1`). Without it, someone who is not a regular pioneer gets
  `{"contractVersion": 1, "eligible": false}`, exactly as before 0.1.269.
  A regular pioneer always gets the regular answer, byte for byte the same
  with or without the parameter. New clients send `auxiliary=1` only when
  `GET /me` said `pioneerHoursAuxiliary`. `PUT` and `DELETE` need no
  parameter.
- **`GET /pioneer-hours?auxiliary=1`** (optional `serviceYear=YYYY`) answers
  an auxiliary pioneer with:
  - `contractVersion`: 1; `eligible`: true; `mode`: `"auxiliary"`. A regular
    pioneer's answer has no `mode`. A client that meets a `mode` it does not
    know treats Pioneer hours as not available and shows no error.
  - `serviceYears`: only the open service years that have an approved or a
    read-only month, newest first; `serviceYear`: the first of them unless
    asked for. Any other year is 400 `pioneer_hours_year_out_of_range`.
  - `yearGoalHours`: null; `monthGoalHours`: 30 (the default goal);
    `monthGoalOptions`: `[30, 15]`; `allowCredit`: false. There is no
    `monthCreditLimitHours` and no `creditKinds`.
  - `today`, `totalMinutes`, and `totalCreditMinutes` (always 0).
  - `months`: always twelve, September first. Each has `approved` (always a
    boolean):
    - an approved month: `{year, month, minutes, creditMinutes: 0, entries,
      approved: true, goalHours}`, with `goalHours` 30, or 15 once chosen;
    - a **read-only** month, one that is not approved but holds the person's
      own time in the ministry (for example after the continuous tick was
      removed): `{year, month, minutes, creditMinutes: 0, entries,
      approved: false, readOnly: true, goalHours}`. Its days can be read and
      deleted; nothing in it can be added or changed, and its goal cannot be
      changed. `readOnly` is only ever true and is left out of every other
      month;
    - every other month: `{year, month, minutes: 0, creditMinutes: 0,
      entries: [], approved: false}`.
    Entries are `{date, minutes, creditMinutes: 0, creditKind: null, note}`.
    A day that holds credit time only (kept from when the person was a
    regular pioneer) is not sent. `totalMinutes` adds the approved and the
    read-only months.
- **`PUT /pioneer-hours/{date}`** takes the same body. It is accepted only in
  an approved month, with `creditMinutes` 0 and `creditKind` null or left
  out. The answer has the shape above, with the auxiliary month fields.
- **`DELETE /pioneer-hours/{date}`** is accepted in an approved month (a day
  with no entry answers the unchanged month) and, in a month that is not
  approved, only for a day that holds the person's own time. A repeat of
  such a delete is therefore refused (403 `pioneer_hours_month_not_approved`,
  or 403 `pioneer_hours_forbidden` when it removed the last thing that kept
  the person eligible).
- **`PUT /pioneer-hours/goal/{period}`** (`period` is `YYYY-MM`) takes exactly
  `{"goalHours": 30}` or `{"goalHours": 15}` (a JSON number) and answers the
  changed month and the totals, like a save. It is accepted only in an
  approved month. The same goal again writes nothing. The lower goal is for
  months such as the Memorial season, the circuit overseer's visit or a
  special or convention campaign; the server does not check which month it
  is.
- **Credit time is never touched in auxiliary mode.** A save writes only the
  time in the ministry and the note and leaves stored credit time and its
  assignment as they are. A delete of a day that also holds credit time
  clears the time in the ministry and the note and keeps the row; a day
  without credit time is deleted. If the person is a regular pioneer again
  within the two service years, the credit time is still there.
- **Refusals** added for auxiliary mode:
  - 403 `pioneer_hours_month_not_approved` ("You can only enter hours for
    months you are approved to auxiliary pioneer.") on a save or a goal
    change in a month that is not approved, a read-only month included, and
    on a delete of a day without the person's own time in such a month.
  - 400 `pioneer_hours_credit_not_allowed` when an auxiliary pioneer sends
    credit time or a `creditKind`.
  - 400 `pioneer_hours_empty` ("Enter the hours for this day.") for a day
    with no time.
  - 400 `pioneer_hours_goal_not_changeable` when a regular or special pioneer
    or a field missionary calls
    `PUT /pioneer-hours/goal/{period}`.
  - 400 `pioneer_hours_invalid_goal` when `goalHours` is a number other than
    30 or 15; 400 `invalid_request` when it is not a JSON number, another
    key is sent, or `period` is not a real month.
  - 400 `pioneer_hours_date_out_of_range` when the month of a goal is
    outside the two open service years.
  - 403 `pioneer_hours_forbidden` when the person is not a regular or special
    pioneer, a field missionary or an auxiliary pioneer; 403 `participant_required` as above.
- **What is kept.** The days are rows of the same table. A chosen goal is one
  row of `pioneer_hours_goals` per person and month (publisher, year, month,
  15 or 30, and when it was set); no row means 30. Goals older than the
  previous service year are deleted by the same daily job, and all of a
  person's goals are deleted with their record. A goal change is audited as
  `pioneer_hours.goal` with no month and no value.

### Auxiliary pioneer applications

Since plugin 0.1.240 (schema 1.0.72, app 0.70.0). Shared fixture:
`contracts/fixtures/mobile-auxiliary-pioneer-v1.json`. No device scope was
added: the publisher's routes reuse `assignments:self`, and the approvers'
routes use `schedule:read`, which every administrator phone holds, with the
account's role checked on every call.

This is the application for auxiliary pioneer service (S-205b). A publisher
sends it from their own device; the Coordinator, the Secretary or the Service
Overseer answers it, on an administrator device or in WordPress.

**Who may apply.** The device's own publisher, for themselves only, when they
are current (active, not past a leave date), baptized, not a pioneer
(`pioneer_status` is `none`) and not already a continuous auxiliary pioneer.
Otherwise `eligible` is false and `reason` says why: `not_active`,
`not_baptized`, `already_pioneer` or `already_continuous`.

**Which months.** The server decides, in the congregation's time: next month
always, and this month while the date is the 1st to the 7th. A month that
already has a waiting or approved application is not offered. A declined or
withdrawn month can be applied for again, but a person can apply for the same
month at most three times in all (`maxPerMonth` in the fixture's `limits`):
after the third application the month is no longer offered and a fourth is
refused with 409 `auxiliary_pioneer_too_many`. Whether a month is offered is
read from the table for the offered months, not from the `applications` list
shown, which holds at most 50 rows.

- **`GET /auxiliary-pioneer`** answers:
  - `contractVersion`: 1.
  - `eligible`: whether the publisher may apply now.
  - `reason`: only when `eligible` is false.
  - `openMonths`: `[{year, month}]`, the months that can be applied for now;
    empty when not eligible or when every offered month is covered.
  - `applicantName`, `today` (`YYYY-MM-DD`): what the form shows beside the
    declaration.
  - `applications`: the publisher's applications for last month and later,
    latest month first: `{id, year, month, continuous, status, createdAt,
    resolvedAt}`. `status` is `open` (waiting for approval), `approved`,
    `declined` (not approved) or `withdrawn`. Times are UTC,
    `YYYY-MM-DDTHH:MM:SSZ`; `resolvedAt` is null while open.
- **`POST /auxiliary-pioneer`** takes exactly `{"year": N, "month": N,
  "continuous": true|false, "declared": true}` and answers 201 with the form
  as `GET` gives it after the change, plus `application`, the one just sent.
  - `continuous` is the tick "I wish to serve continuously as an auxiliary
    pioneer until further notice".
  - `declared` must be `true`: the applicant confirms "I am of good moral
    standing and habits. I have made plans that will enable me to meet the
    hour requirement."
  - Sending the same application again while it is waiting answers the same
    201 and writes nothing, so a retry after a lost answer is safe.
- **`POST /auxiliary-pioneer/{id}/withdraw`** takes no body and answers 200
  in the same shape. One already withdrawn answers the same way.
- **`GET /auxiliary-pioneer/applications`** (approvers) answers
  `{contractVersion: 1, recentDays: 60, open, recent}`:
  - `open`: applications waiting, oldest first: `{id, participantId,
    displayName, groupName, year, month, continuous, createdAt}`. Only
    applications for this month (the congregation's) or a later one are
    listed; see "Unanswered applications" below.
  - An `open` item of the publisher linked to the reading account also
    carries `own: true` (left out otherwise, never false). The apps and the
    WordPress panel then show "Another approver must answer your own
    application." in place of the two buttons.
  - `recent`: applications approved or declined in the last 60 days, newest
    answer first (at most 50): the same keys plus `status`, `resolvedAt` and
    `resolvedByName` (the answering account's display name, or null).
    Withdrawn applications are never listed here.
- **`POST /auxiliary-pioneer/applications/{id}/approve`** and
  **`/decline`** take no body and answer 200 with those lists after the
  change, plus `application` (the answered one, in the `recent` shape).
  - **Nobody answers their own application.** When the application is that
    of the publisher linked to the answering account, both routes refuse with
    403 `auxiliary_pioneer_own_application` ("Another approver must answer
    your own application."). The applicant can still withdraw it.
  - **Approving checks again.** The applicant's record and the calendar are
    read again under the lock. 409 `auxiliary_pioneer_not_eligible` when the
    person is no longer a current publisher, is not baptized, or is now a
    pioneer, with one sentence per reason ("This application cannot be
    approved: the person is no longer a current publisher." / "... is not a
    baptized publisher." / "... is now a pioneer."). 409
    `auxiliary_pioneer_month_passed` when the month applied for is earlier
    than the congregation's current month ("This application cannot be
    approved: the month applied for is over."). **Not approved** stays
    possible in both cases. Already being a continuous auxiliary pioneer does
    not stop approving the month.
  - **Continuous service.** **Continuous auxiliary pioneer** is a tick on the
    person, not on a month, and the report forms tick **Auxiliary pioneer**
    from it for every report not sent yet. So it is ticked only once the
    approved month has begun. Approving an application with `continuous` true
    adds exactly one of two keys:
    - `continuousPending: true` when the approved month has not started. The
      daily job ticks the record on the first day of that month (the
      congregation's date), by the same rules: a current, baptized publisher
      who is not a pioneer. The apps say "“Continuous auxiliary pioneer” will
      be ticked on {name}’s record when {month} starts."
    - `continuousSet` when the approved month is the current one: true, the
      record is ticked now. False means the tick is not on the record; after
      the checks above that is only seen when the same approval is sent again
      after the record changed, and the app then says the tick must be set in
      WordPress.
    Both keys are left out for every other answer. The month before the
    approved one is still open when the tick is set, so `GET /reports` holds
    the person's `isContinuousAuxiliary` back until that month has closed
    (see `isContinuousAuxiliary` in `GET /reports` above).
  - Answering the same way twice answers the same 200 and writes nothing.
- **Unanswered applications.** An application nobody answered is closed by
  the daily job once its month is over: its status becomes `withdrawn`, it is
  audited (`auxiliary_pioneer.lapse`) and nobody is told. From the first day
  of the next month it is already left out of `open` and of
  `auxiliaryPioneerOpenCount`, and approving it is refused (409
  `auxiliary_pioneer_month_passed`).
- **What approval does.** The approved person, year and month is an approved
  auxiliary pioneer month. `GET /reports` and `GET /field-service` mark it
  `auxiliaryApproved: true` (see above) so the report forms tick **Auxiliary
  pioneer**. No field service report is created or changed.
- **Who answers.** An administrator device (`mode` is `admin`) holding
  `schedule:read` whose WordPress account has exactly one Congregation
  Assistant role, Coordinator, Secretary or Service Overseer, with that
  role's complete fixed profile, read fresh on every call. Everyone else gets
  403 `auxiliary_pioneer_forbidden`: a publisher's device, a group overseer,
  a plain WordPress administrator, and an account that has drifted from its
  profile. A Secretary or Service Overseer connected only as a publisher has
  no account behind the device and answers in WordPress or on an
  administrator device.
- **Flags.** `GET /me` and `GET /schedule` add `canDecideAuxiliaryPioneer:
  true` for such a device, and `GET /schedule` then also adds
  `auxiliaryPioneerOpenCount`, the number waiting for this month or a later
  one (the approver's own application included). Both keys are left out for
  everyone else (never false) and when they cannot be read. The apps show
  Requests to such a device even when it has no notices from publishers to
  handle, and count the waiting applications in its summary. They show the
  buttons from the flag, never from a scope; every route checks again.
  `GET /assignment-notices` is unchanged.
- **Inbox.** Three inbox kinds, all with category `auxiliary_pioneer` and
  `targetTab` `field_service`, carrying the `month` and `year` applied for:
  `auxiliary_pioneer_application` to each approver account's linked publisher
  ("Anele Dube applied to auxiliary pioneer in January 2027."; never to the
  applicant), and `auxiliary_pioneer_approved` or
  `auxiliary_pioneer_declined` to the applicant. They are recorded after the
  change commits and wake devices like every inbox item. Withdrawing tells
  nobody. An Android app from before the feature labels them generically; an
  iPhone/iPad page cached from before it leaves them out.
- **Refusals** (the usual shape):
  - 403 `auxiliary_pioneer_forbidden` on the three approver routes.
  - 403 `auxiliary_pioneer_own_application` on approve and decline when the
    application is that of the publisher linked to the answering account.
  - 403 `participant_required` on the three publisher routes when the device
    has no publisher, or its publisher is no longer current.
  - 409 `auxiliary_pioneer_not_eligible` on `POST /auxiliary-pioneer`, with a
    sentence for the reason, and on approve when the applicant may no longer
    auxiliary pioneer, with a sentence for the approver.
  - 409 `auxiliary_pioneer_month_passed` on approve when the month applied
    for is over.
  - 409 `auxiliary_pioneer_month_closed` when the month is not offered today.
  - 409 `auxiliary_pioneer_exists` when a waiting or approved application
    already covers the month (and is not the same waiting application).
  - 409 `auxiliary_pioneer_too_many` when the person has already applied for
    that month three times ("You have applied for this month too many times.
    Speak to the secretary.").
  - 400 `auxiliary_pioneer_declaration_required` when `declared` is not
    `true`.
  - 400 `invalid_request` for a missing or unknown key, a `year` or `month`
    that is not a whole number, or a `continuous` that is not true or false.
  - 404 `not_found` for an application that does not exist, or is not the
    publisher's own on the withdraw route.
  - 409 `auxiliary_pioneer_not_open` when withdrawing an answered
    application, or answering one that was withdrawn or answered the other
    way.
  - 409 `auxiliary_pioneer_changed` when the application changed while it
    was being answered. The app loads the list again.
- **WordPress.** `GET /clm/v1/auxiliary-pioneer/applications` and
  `POST /clm/v1/auxiliary-pioneer/applications/{id}/approve` and `/decline`
  give the WordPress screen the same answers, for a signed-in browser session
  of the same three roles (403 `clm_auxiliary_pioneer_forbidden` otherwise),
  with the same refusals, `own` mark and `continuousPending` key.
  The page configuration carries `canDecideAuxiliaryPioneer`. When it is
  true, the **Field Service** page shows the panel **Auxiliary pioneer
  applications** above the reports: the waiting applications, each with
  **Approve** and **Not approved** (both ask first), and below them the
  answers of the last 60 days. The same page ticks **Pioneer / Aux** (called
  **P/AP** before plugin 0.1.300) for a row that
  carries `auxiliaryApproved` and has no saved report yet (never for a
  pioneer); that tick alone is not saved, so no report is written until
  something is entered for the publisher. The Congregation Records S-21 card
  shows only saved reports and is not ticked.
- **Older servers and older apps.** A plugin before 0.1.240 has no such
  routes (404) and sends none of the keys; the apps then show no form and no
  section. An app from before the feature ignores the keys.
- **What is kept.** One row per application: the publisher, the month,
  whether continuous service was asked for, the status, when it was sent and
  answered, the answering account, and when the wish to serve continuously
  was dealt with. No free text. Applications are deleted two years after they
  were answered, withdrawn or closed by the daily job, and with the
  publisher's record. Audited as `auxiliary_pioneer.apply`, `.withdraw`,
  `.approve`, `.decline` and `.lapse` with only the month and year; a tick
  set on the record, at approval or by the daily job, is also audited as
  `participant.update`. See
  [PRIVACY-SECURITY.md](PRIVACY-SECURITY.md#auxiliary-pioneer-applications).

### Shepherding calls

Since plugin 0.1.204 (app 0.45.0). Shared fixture:
`contracts/fixtures/mobile-shepherding-v1.json`. No device scope was added:
`GET /shepherding-calls` and `PUT /shepherding-calls` accept `schedule:read`
(administrator devices) or `session:self` (participant devices since plugin
0.1.235), and answer 403 `shepherding_forbidden` unless the caller holds
`clm_manage_shepherding` (Coordinator) or is a linked active elder, read fresh
under the access lock (a phone disconnected meanwhile is 401
`mobile_auth_failed`). `POST /shepherding-calls/{id}/delete` still requires
`schedule:read` plus `clm_manage_shepherding` (Coordinator only; bundle carries
`canDelete`). An elder who is not the Coordinator never receives a call that
visits him or anyone in his Emergency family (the family since plugin
0.1.333), neither he nor they are listed in `households`, and he is refused
(409 `shepherding_own_call`, "Another elder must arrange a call that visits
you or your family.") when a save would add or change such a call. That is not 403: clients read
`shepherding_forbidden` as access lost and leave Shepherding, while this elder
keeps it, so they show the message and reload the list. A save
from an elder's phone puts the phone in its audit row as `deviceId`. Apps open
Shepherding when `GET /me` or `GET /schedule` says `canManageShepherding`;
the `/schedule` flag is the Coordinator's alone. Error codes arrive prefixed `clm_` on both `/clm-mobile/v1`
and `/clm/v1` (`clm_stale_row`); clients compare them with the prefix removed.

- A call is `{id, rowVersion, visitDate, status, householdParticipantId,
  householdName, households, visitors, notes}`. `visitDate` is either `YYYY-MM-DD`
  or `null` (**Date TBD**, sorted first on Upcoming, All, and `GET /assignments`,
  omitted from Past). `status` is `planned`, `completed`, `postponed` or
  `cancelled` (400 `invalid_status`). `households` lists 1 to 20 visited
  publishers (`{participantId, name}`, sorted by surname); `householdParticipantId`
  (the primary publisher: the first one sent) and `householdName` remain
  populated for older apps.
- `householdName` is at most 200 characters (`householdNameMaxChars`), since
  older apps drop a call whose name is longer: one publisher's name as it is;
  for several, whole names in order while the text still fits, then the rest
  counted: `"A and B"`, `"A, B and C"`, `"A, B and 9 others"`, `"A and 1
  other"`. The full list is always in `households`.
- **Date TBD and older apps.** `GET /shepherding-calls` adds the calls with no
  date only when the query has `undated=1` (exactly `1`; any other value, or
  none, leaves them out). Without it the bundle holds only dated calls in the
  range, as before 0.1.232: Android before 0.65.0 and iPhone/iPad pages loaded
  before 0.1.232 cannot read a call with no date (the page would fail the
  whole list). Android 0.65.0, the web app and the WordPress screen always send
  `undated=1`. The room check below counts every Date TBD call either way.
- A call with no date can only be `planned` or `postponed`: adding or changing
  a call so that it has no date and is `completed` or `cancelled` is 400
  `date_required` ("Choose the visit date before marking the call done or
  cancelled."). Clients offer no "Mark done" on a call with no date, and their
  editor refuses Completed or Cancelled with Date TBD ticked before sending.
- `visitors` requires **2 brothers** (`minVisitors: 2, maxVisitors: 2`) on all
  new calls and whenever `visitorParticipantIds` changes: `{participantId,
  name, appointment}` (`elder`, `ministerial_servant`, or `publisher`). Each
  must be an active elder or ministerial servant who has not left before the
  visit date (or congregation today when Date TBD) (409 `visitor_not_eligible`),
  and **at least one must be an elder** (`2 elders` or `1 elder + 1 ministerial
  servant`; 409 `elder_required`). A list that, without repeats, does not hold
  exactly two (none, one, a missing list on a new call, or three or more) is
  refused with the message "Choose two visiting brothers.": 400
  `visitors_required` for fewer than two, 400 `too_many_visitors` for more.
  These codes stay (rather than a new one) because Android before 0.65.0 shows
  a generic text for a 400 code it does not know. The count is checked only
  when `visitorParticipantIds` is sent; eligibility and the elder rule are
  checked when the visitors or the date change, including a dated call set to
  Date TBD (checked against today). Historical calls stored with 1–6 visitors
  (`maxStoredVisitors: 6`) stay readable, can be marked done and can have
  their date changed without re-picking visitors. None of the visited publishers may be among the
  visitors, checked on every save (409 `visitor_not_eligible`).
- `visitDate`, when non-null, must be in the bundle's default window (365 days
  before the congregation's today to 180 days after it) when a call is added or
  its date changes (400 `date_out_of_range`). `visitDate: null` (or `""`)
  arranges a call with **Date TBD** first, to be dated later; a value that is
  not a real `YYYY-MM-DD` date is 400 `invalid_request`.
- Older apps send only `householdParticipantId`, and only when the publisher
  picker changed. On a change of a call that visits more than one publisher,
  a body with `householdParticipantId` and no `householdParticipantIds`
  replaces only the stored primary publisher: the new one becomes the primary
  and the others stay, in order (if the new one was already among them, he is
  listed once). On a call that visits one publisher it replaces him, as
  before. The usual publisher checks then apply. A save that sends neither
  key keeps the stored primary publisher (`householdParticipantId`), even
  when he is not first by surname in `households`.
- Visited publishers (`householdParticipantIds`, or legacy single
  `householdParticipantId`, 1–20 distinct publishers) may be any publisher,
  active or not, who has not left before the visit date or today when Date TBD
  (404 `household_not_found`, 409 `household_unavailable`). `bundle.households`
  also exposes `firstName`, `lastName`, `familyId`, and `familyName` so clients
  sort by surname and offer family/shared-surname checkboxes.
- `notes` are optional, up to 4,000 characters (400 `notes_too_long`),
  encrypted (`shepherding.notes`) bound to the call id with no group, returned
  only in this bundle and never written to the audit log. Absent keeps them;
  `null` or `""` clears them.
- Every write increases `rowVersion`; a change or deletion must send the one
  it read (409 `stale_row`); a missing one, or a reversed range, is 400
  `invalid_request`. Deleting an unknown call is 404 `not_found` and writes no
  audit event; deleting from a phone rechecks, under the access lock, that
  the phone is still connected (401 `mobile_auth_failed`). A range holding
  more than 800 calls, or a new call (or one moved into the default window
  from outside it) when that window, with every Date TBD call, already holds
  800, is 409 `too_many_calls`; moving a call within the window is never refused for room. More than 2,000 households or visiting
  brothers to list is 413 `too_many_people` (not `too_many_visitors`, which is
  the save refusal).
- Each visiting brother sees his own coming visits in `GET /assignments`
  (`shepherdingVisits`, above); the Date TBD ones only with `undated=1` there
  too.
- **Last visits** (since plugin 0.1.323, app 0.91.0), fixture
  `contracts/fixtures/mobile-shepherding-overview-v1.json`.
  `GET /shepherding-calls/overview` takes no parameters; clients ask for it only
  when that view is opened. Each of `publishers` (active and not left) has `id,
  displayName, firstName, lastName, groupName, lastVisitDate, due,
  skippedUntil, visitPlanned, plannedVisitDate`: those due, then those skipped,
  then the rest, in each with no record first and then the oldest visit.
  `lastVisitDate` is the latest completed call up to today, or
  `null`, which clients show as exactly "No visit recorded". `due` is true when
  it was more than `dueAfterMonths` (12) calendar months ago or is `null`.
  `visitPlanned` with a `plannedVisitDate` of `null` is a Date TBD call. For an
  elder who is not the Coordinator, he and his Emergency family are left out
  (`ownFamilyLeftOut: true`) and calls that visit him are not counted. Reading
  it writes no audit event, as for the calls. The rules are in
  [SHEPHERDING.md](SHEPHERDING.md#last-visits).
- **Skipping in the last visits** (since plugin 0.1.323, app 0.91.0), same
  fixture. `skippedUntil` is the last day a publisher who would be due is
  skipped, and `null` for everybody else; `due` is false until that day is
  over, so an app that does not know skips shows him simply as not due.
  `skipUntil` is the last day of a skip made today; an app offers no skip when
  it is missing. `PUT /shepherding-calls/skips/{publisherId}` takes
  `skip: true` with the `skipUntil` the person was shown, or `skip: false` with
  the publisher's `skippedUntil`. A repeated request changes nothing and
  succeeds. A publisher who is no longer due, a skip until another day, or a
  day that has changed is 409 `stale_row`: clients read the list again. The
  audit events `shepherding.visit_skip` and `shepherding.visit_skip_undo` name
  neither the publisher nor the date.

### Public witnessing

Since plugin 0.1.308 (Android app 0.83.0). What the shifts are and who
arranges them is in [PUBLIC-WITNESSING.md](PUBLIC-WITNESSING.md). There is no
new scope: the routes need `assignments:self` and a device linked to a
publisher who is approved for public witnessing now, which WordPress checks on
every request. `GET /me` carries `publicWitnessing: true` only for such a
publisher and leaves the key out otherwise; the apps offer the page on it.
Shared fixture: `contracts/fixtures/mobile-public-witnessing-v1.json`.

| Request | Body | Answer |
| --- | --- | --- |
| `GET /clm-mobile/v1/public-witnessing` | | `{today, to, lateNoticeHours, shifts}` |
| `POST /clm-mobile/v1/public-witnessing/shifts/{id}/book` | `{date, awayConfirmed?}` | `{shift}` |
| `POST /clm-mobile/v1/public-witnessing/shifts/{id}/cancel` | `{date}` | `{shift}` |

- `shifts` holds one entry for each date from `today` to `to` (28 days), by
  date and time, at most 1,000; a shift the publisher is booked on further
  ahead is listed too. A weekly shift has the same `shiftId` on every date, so
  an entry is `shiftId` with `date`. A shift for another group, a cancelled
  date and a shift that is over are left out.
- Each is `{shiftId, date, startTime, endTime, locationName, locationAddress,
  locationNotes, shiftNotes, groupName, freePlaces, booked, names, overlapsOwn,
  away, canBook, canCancel, lateToCancel}`. `groupName` is set when the shift
  is for one group only.
- `names` is `null` when the publisher is not told who is booked, and
  otherwise the list of the others, which may be empty. Today it is a list on
  every shift. An app shows what it is sent and never works the rule out
  itself; an entry without the key is invalid. Beside the button that books,
  an app says that other approved publishers will see the person's name.
- `canBook` and `canCancel` say what the publisher may do. An app does not
  work them out from the other fields. `overlapsOwn` explains why a shift with
  free places cannot be booked. `lateToCancel` is true under `lateNoticeHours`
  before the start.
- `awayConfirmed: true` says that the publisher was asked about their away
  dates and went on. Without it a day in their away dates is refused (409
  `clm_public_witnessing_away`), which the app turns into the question.
- `shift` in an answer is the entry as it is now, or `null` when the publisher
  no longer sees it. Booking a shift they already have, and cancelling one
  they do not, answer 200, so a repeated request is harmless. Cancelling works
  without the approval too.

Refusals, whose `message` the apps show as it is:

| Status and code | When |
| --- | --- |
| 403 `clm_public_witnessing_not_approved` | The publisher is not approved (any more): the app closes the page |
| 409 `clm_public_witnessing_full` | Someone else took the last place |
| 409 `clm_public_witnessing_overlap` | They have another shift at that time |
| 409 `clm_public_witnessing_away` | See `awayConfirmed` |
| 409 `clm_public_witnessing_group_only` | The shift is for another group now |
| 409 `clm_public_witnessing_unavailable` | The shift is not there on that date any more |
| 409 `clm_public_witnessing_too_early` | More than 28 days ahead |
| 409 `clm_public_witnessing_started` | The shift has started |
| 409 `clm_public_witnessing_left` | The publisher leaves the congregation before that date |

After any other 409 than `_away` the app reads the list again.

## Safe last-minute swaps

The app must submit the state it displayed:

```json
{
  "meetingPartId":"part-id",
  "role":"student",
  "classroom":"main",
  "participantId":"replacement-id",
  "expectedAssignmentId":"current-assignment-id",
  "expectedParticipantId":"current-participant-id"
}
```

`classroom` is the slot's own `classroom`; when it is missing the main hall is
meant (see [Auxiliary classrooms](#auxiliary-classrooms)).

Use JSON `null` for both expected values when the displayed slot was empty. Use
`null` for `participantId` to clear a filled slot. Both expected fields are
mandatory. The server locks the week, part, and unique slot; if the live IDs no
longer match, it returns HTTP 409 `clm_stale_assignment`. The app should display
a large, plain-language “Schedule changed—reload before trying again” message.
Eligibility, availability, support conflicts, role rules, group scope, and
audit logging remain server-authoritative.

An existing client receives only ordinary eligible replacements because
`includeSameWeekConflicts` defaults to false. A version-2 client may request
`includeSameWeekConflicts=1`. If the user explicitly reviews and accepts a
candidate whose `sameWeekConflict` is true, submit both values returned for
that exact candidate:

```json
{
  "meetingPartId":"part-id",
  "role":"student",
  "classroom":"main",
  "participantId":"replacement-id",
  "expectedAssignmentId":"current-assignment-id",
  "expectedParticipantId":"current-participant-id",
  "allowSameWeekConflict":true,
  "sameWeekConflictToken":"64-character-opaque-hex-token"
}
```

Never infer an override or reuse its token for another candidate or slot. The
server recomputes the complete conflict state while locked and returns HTTP 409
`clm_same_week_conflict_changed` if the reviewed state changed.

Service-schedule changes submit the exact kind, date, group, participant,
displayed `expectedVersion`, owner-month `expectedToken`, and `clear` state:

```json
{
  "kind":"weekday_group_lead",
  "date":"2030-01-07",
  "groupId":1,
  "participantId":"replacement-id",
  "expectedVersion":3,
  "expectedToken":"64-character-opaque-hex-token",
  "clear":false
}
```

The row version prevents overwriting the selected slot, while the month token
binds the write to the complete revisioned owner-month state. Older clients may
omit `expectedToken`; version-2 clients must return the projected non-null value
when the action policy permits a change. View-only devices receive no token.
Archived months, disabled kinds, and stale configured cart-day rows are
projected before the user acts. The server still repeats every check and may
reject a raced request.

Weekend public-talk changes
submit the talk ID, exact compatibility role (`speaker`, `chairman`, or
`watchtower_reader`), replacement participant, and displayed
`expectedVersion`. The server uses the same locked domain services as the
WordPress console. A mismatched version returns HTTP 409
`clm_version_conflict`; visiting-speaker details cannot be changed in the app,
the local speaker cannot be cleared, and canceled talks cannot be changed.
Candidate lists omit anyone already holding either of the other two duties on
that same talk, preventing the app from offering a replacement the locked write
would reject.
Clients must hide all public-talk mutation controls unless
`canManagePublicTalks` is true; the server recomputes this value from live
WordPress authority on every schedule read and still rechecks it on every
signed candidate or write request.

## Administration and revocation

- **Congregation Assistant → Privacy & Access → Mobile App** lists connected devices and provides
  the pairing/disconnect controls without requiring hand-written REST calls.
- `GET /wp-json/clm/v1/mobile/participants` returns only active participant ID,
  display name, and group label after the browser-session, REST-nonce,
  capability, and group-scope checks so the administrator can select the
  correct pairing target.
- `GET /wp-json/clm/v1/mobile/devices` lists only participant devices inside
  the administrator's active schedule scope, their own admin devices, or admin
  devices visible to an access manager. It never returns keys or token hashes.
  Its `connectionStatus` is `connected`, `inactive`, `expired`, or `revoked`.
  Since schema 1.0.60 a login never expires, so `expired` is only seen on a
  login that had already expired before that upgrade, and `refreshExpiresAt`
  is `null` for a login that never expires (the page shows "Never").
  `inactive` means the unexpired, unrevoked device no longer has every function
  assigned when it was paired because its stored identity,
  participant link, group scope, or granted capability changed. It may retain
  narrower access, so WordPress shows it under **Disconnected** as **Needs
  attention** rather than assuming that re-pairing is the correct remedy.
- `DELETE /wp-json/clm/v1/mobile/devices/{id}` requires the same schedule
  capability, browser session, REST nonce, and authoritative group scope, and
  revokes both credentials.
- Participant deactivation or an effective (today or past) departure date revokes
  participant devices. Recording a future departure date keeps the device
  connected through its inclusive last day; the device fails closed on and
  after that date. Clearing the departure later does not restore already-revoked
  credentials; the participant must be paired again. Group deactivation also makes participant
  devices fail live-state authentication. Combining or retiring a group
  revokes affected administrator devices whose active group scope is removed.
- Administrator app devices hold their own rotating P-256 credentials and stay
  valid across browser logout: logging out of WordPress does not disconnect
  phones, so revoke lost devices explicitly under **Mobile App**. Password
  change, capability/scope loss, participant-link change, or explicit
  revocation still fails closed on the next request even if a physical
  revocation write is delayed. Creating a pairing grant always requires a
  live, MFA-checked browser session bound to that exact session; since plugin
  0.1.220 the grant itself is bound to the maker's account, password and
  authority, so exchanging it no longer needs that session. Plugin-managed identity changes also revoke that administrator's
  unconsumed pairing grants and app devices. Every admin app request additionally
  rechecks the exact current WordPress capability for the requested action.
- Expired replay records, grants, and old revoked/expired devices are removed by
  bounded hourly WordPress cron retention jobs with a daily retry.

Pairing, enrollment, administrator revocation, disconnects, and assignment
changes are audited without raw tokens, keys, names, request bodies, or
signature material.

## Deployment checklist

1. Keep `CLM_DATA_KEY` and the different random `CLM_TOKEN_KEY` outside the
   database. A database-only leak must not permit offline token verification.
2. Preserve the `Authorization` header through the HTTPS reverse proxy, but
   redact it and every `X-CLM-*` header from proxy/application logs.
3. Do not enable intermediary caching for `/wp-json/clm-mobile/`.
4. Rate-limit failed pairing/authentication attempts at the edge without
   logging credentials or blocking unrelated users behind a shared address.
5. Require Android screen lock and current OS security updates. Prefer
   StrongBox-backed keys when available, but support normal hardware-backed
   Keystore where StrongBox is unavailable.
6. For Android and the web app, enable non-plain WordPress permalinks so the
   mobile REST root is a canonical HTTPS path rather than a query-style URL.
   For the web app, keep `/clm/app/`, its resources, and
   `/wp-json/clm-mobile/` on the exact canonical HTTPS origin. Preserve the
   strict security headers, retain the plugin-served JavaScript MIME responses,
   and never add a service-worker cache/fetch handler for participant data.
7. On device loss, revoke the device from WordPress immediately. A server-side
   revocation remains authoritative even if the device is offline.
8. Test clock drift, token rotation, replay rejection, stale midweek/service/
   weekend swaps, participant deactivation, administrator demotion, and proxy
   header redaction before production rollout.

## The hosting provider's request limit

WordPress.com answers HTTP 429 itself, with an HTML page, when one network
address has about ten requests in progress. Phones on the same Wi-Fi (the
Kingdom Hall) share an address. That refusal comes before WordPress runs, so
the request was never seen: its nonce and any one-use refresh token are still
unused. The Android app (0.17.3) therefore keeps at most four requests in
flight per phone, and both apps send a refused request again after a random
0.5–2.5 s pause, up to three times. The plugin's own 429 (JSON,
`clm_rate_limited`) is final and is never resent.

Measured on 2026-10-12, a local load test with 40 Android phones, 10 web apps
and 2 Coordinator phones refreshing at once from one address saw no plugin
errors (3,987 requests across a burst, a login-renewal storm, a 30-second
spread and 5 busy minutes). The live site's database answered in about 0.1 ms
per query.

## Web Push subscriptions (`/web-push/subscription`, `/web-push/test`)

Added in plugin `0.1.218` using the existing `schedule:read` / `session:self`
scopes (no new scope token claim is introduced):

- `GET /clm-mobile/v1/web-push/subscription`: Returns `{ vapidPublicKey, subscribed, notifyMessages, notifyAssignments, notifyInbox, notifyReports, reportRemindersAvailable }` (`notifyInbox` since plugin `0.1.224`, `notifyReports` and `reportRemindersAvailable` since `0.1.289`). `reportRemindersAvailable` is the congregation's `reportRemindersEnabled` setting, not a choice of the device: while it is false no report reminder is sent whatever `notifyReports` says, and the web app says so under the tick box. A page treats a missing key as true. The `PUT` answers with the same object. The site's VAPID pair is created once, under a database lock, on the first request; a saved pair that cannot be read or decrypted is never replaced, and every Web Push route then answers `503 web_push_unavailable`.
- `PUT /clm-mobile/v1/web-push/subscription`: Accepts `{ endpoint, keys: { p256dh, auth }, notifyMessages, notifyAssignments, notifyInbox, notifyReports }` (maximum 4096 bytes; `notifyReports` optional: left out, a stored choice is kept and a new subscription takes the `notifyAssignments` value, which the schema `1.0.74` upgrade also copied, once, into each existing subscription; `notifyMessages` and `notifyAssignments` optional, default `true`; `notifyInbox` optional, default the `notifyAssignments` value, so a page from before the inbox keeps its assignment choice; the schema `1.0.69` upgrade likewise copied each existing subscription's assignment choice into its inbox choice, once); validates strict HTTPS push-vendor URLs (hosts under `push.apple.com`, `fcm.googleapis.com`, `jmt17.google.com`, `push.services.mozilla.com` or `notify.windows.com`; otherwise `400 untrusted_push_endpoint`), a 65-byte uncompressed `p256dh` that is a point on the P-256 curve, and a 16-byte `auth` (otherwise `400 invalid_push_keys`), and encrypts the subscription per device in `wp_clm_web_push_subscriptions`.
- `DELETE /clm-mobile/v1/web-push/subscription`: Removes the calling device's stored subscription. The web app sends this before it drops the browser's own subscription.
- `POST /clm-mobile/v1/web-push/test`: Rate-limited to 5 requests/hour per device; sends a generic test Web Push notification and waits up to 8 seconds for the push service. `404 web_push_not_subscribed` when the device has no stored subscription, `410 web_push_subscription_gone` when the subscription was just removed because it no longer works (one `404`/`410` is enough here, also from Google: the person is watching and can turn notifications on again), `502 web_push_delivery_failed` otherwise.

Since app `0.77.0` the Android app uses these routes too, for **Instant
alerts** (shared fixture `contracts/fixtures/mobile-android-push-v1.json`). Its
endpoint is an ordinary `https://fcm.googleapis.com/fcm/send/…` Web Push address
that Google Play services made for this site's VAPID key, so the address
does not tell the two apart. Since plugin `0.1.329` the device's platform does: only a
web app device can get the words of an alert (see below). The app sends `notifyReports` only to a plugin whose
answer has that key, asks for its state at most every 6 hours unless something
changed, and registers again when the answer says `subscribed: false` for an
address it had sent. An `assignment` or `report_reminder` push only wakes the
phone's own reminder check.

An administrator device uses these routes exactly as a publisher device does
(every administrator scope set carries `schedule:read` or `session:self`), and
the stored row is the same. Devices are never chosen by `mode`, account or
scopes, with one exception: message notices go to every subscribed device with
`notifyMessages` on, except (since plugin `0.1.298`) the administrator devices
of the account that sent the message, where the app shows it as the person's
own. For a notice that was approved (since plugin `0.1.322`) those are the
administrator devices of the account that approved it, and every device of the
publisher who wrote it is left out too: they get the answer in their Inbox.
Assignment reminders, report reminders and inbox wake-ups go to the devices
whose stored `participant_id` is a recipient. An administrator device
whose account has no linked publisher (or a Group Overseer's territory-only
device) therefore gets message and test notices only; since plugin `0.1.296`
the web app's administrator Settings says so and shows only that choice. The
notification payloads are unchanged; the web app's service worker now opens
`#messages` (or posts `clm-open-messages`) for a tapped `message` notice and
`#assignments` (`clm-open-assignments`) for an `assignment` one. The first opens
the notice board, on a participant's web app too since plugin `0.1.310`.

`POST /messages` does not send the notices itself, and neither does approving a
new notice: it marks the subscribed devices, except those named above, as
waiting and queues the WP-Cron event `clm_overseer_web_push_message`, so its
answer never waits for a push service. Since plugin `0.1.298`, where PHP
can finish the answer first (`fastcgi_finish_request`, PHP-FPM), the same request
then sends the waiting notices itself, for at most about 10 seconds. WP-Cron
(that event, or the hourly job) sends whatever is left, at most 10 at a time,
spending at most about 20 seconds per run with a 3-second timeout per request.
Inbox notices work the same way.

Since plugin `0.1.298` a message or inbox notice that the push service does not
take (a timeout, `429` or `5xx`) is tried again after about 1 and then 5 minutes,
three tries in all. A timeout can hide a notice that did arrive, so a device can
now and then be alerted twice. `message_pending` and `inbox_pending` hold the
number of the try that is due. Each kind and try has a WP-Cron event of its own
(`clm_overseer_web_push_retry` with the kind and the number), and nothing else
takes those notices, so a try is not used up early. A notice that fails while
the event is already queued for sooner puts it off, so it keeps its wait too; the
hourly job sends these notices only when their event is gone. Before inbox notices go, people with nothing
unread any more are taken off the list.
Every notice asks for `Urgency: high`: Google holds a `normal` one back while an
Android phone sleeps.

A subscription is
deleted at once on `404`/`410` from the push service, and after three refusals
in a row (`400`/`401`/`403`, or a stored subscription the site cannot read);
`GET` then reports `subscribed: false`. Google (`fcm.googleapis.com`) sometimes
answers `410` for an address it accepts a moment later, so for a background
notice it counts as a refusal there and the notice is tried again; a message or
inbox notice counts its own tries, which are minutes apart.

Site Health shows how many notices were accepted, failed and given up over the
last seven days with notices: totals only, with no device or person
(option `clm_overseer_web_push_stats`). It recommends a look when more tries
failed than notices were accepted, or too many were given up.

All server-initiated pushes (`message`, `assignment`, `inbox`, `report_reminder`,
`test`) encrypt a `{ type, tag, url }` JSON payload using RFC 8291 (`aes128gcm`)
and RFC 8292 (`VAPID` ES256), never disclosing participant names, assignment
details, field service reports, or the text of a notice to push relays.

**An Android device gets only those three keys.** It reads what is new itself,
with a signed request. **A web app device** (`platform` `web`) can also get the
words of the alert, since plugin `0.1.329`, because an iPhone has to show an alert
before the page can ask WordPress anything:

- `inbox`: `title` and `body`, made from the unread Inbox items of the last day,
  newest first, when the push is sent. A part that was given and taken away again is
  named only by what came last. One item about the person's own part, public
  witnessing shift or schedule to publish has its own title and text. Every other
  kind has a fixed heading and "Open the app to read it.": it may be about somebody
  else, or be an answer to the person, and an iPhone may be set to show alerts while
  it is locked. Two or more items give "3 new assignments" or "3 new inbox updates",
  up to four lines, and how many more there are.
- `message`: `title` is that of the newest notice of the last day that the person sees
  and did not write. When there are others, `body` says so: "Also in the last day: " with
  up to three titles and how many more there are, as two notices posted together make one
  alert. No words when the newest is for the elders or has no title, or for a device
  without a linked publisher.
- `assignment`: which day it is: "Assignment today", "Assignment tomorrow" or
  "Assignments today and tomorrow", with "Open the app to see it." It does not name the
  assignment; neither does the Android app's own reminder.
- `report_reminder` and `test` never have them.

`title` is at most 120 characters and `body` about 500; both are plain text, with
line breaks in `body`. A page without them (an older plugin), or a service worker
that does not know them (an older page), shows the fixed text of the kind.

The payload is padded with its delimiter (RFC 8188) to 128 bytes for Android and to
2,560 bytes for the web app, whether it has words or not, so every kind has the same
size. (Mozilla passes a notice for Firefox on Android on through Google in base64, where
about 3,000 bytes is the most.) A push service does learn the site's address, from the VAPID token's `sub` and
the User-Agent.

## Personal Notification Inbox (`/inbox`, `/inbox/version`)

Added in plugin `0.1.224` (schema `1.0.69`, Android `0.62.0`; shared fixtures
`contracts/fixtures/mobile-inbox-v1.json` and, for the cases a client must
survive, `contracts/fixtures/mobile-inbox-edge-v1.json`) for both participant
devices and linked administrator devices holding `assignments:self`.

Which devices get inbox items: a device that holds `assignments:self` and is
linked to the recipient, that is a participant-mode device (Android or the
iPhone/iPad web app) connected for that publisher, or an administrator device
whose WordPress user is linked to that publisher. Only those devices list the
items, show the badge, get the inbox Web Push and (Android) poll
`/inbox/version`. An administrator device paired with only the Group Overseer
territory set (`session:self territories:cards:read territories:request
territories:complete field-service:read field-service:write`) has no publisher
and no inbox: a Group Overseer who uses such a phone or iPad sees his group's
report alerts in a participant-mode connection for himself. The items are
recorded whether or not the recipient has such a device, and are deleted with
the rest after 30 days.

- `GET /clm-mobile/v1/inbox` (`assignments:self`): Decrypts and returns the
  caller participant's newest inbox items (at most 100) with
  `{ items, unreadCount, version, versionToken }`. Items are deleted 30 days
  after they are created, and at once when the recipient, or the publisher a
  report alert names, is deleted. The title, body, dates and target of each
  item are encrypted at rest in `wp_clm_notifications` (`Security::encrypt_json`,
  purpose `notifications.payload`); the recipient, the publisher a report alert
  names, the kind, the category, the occurrence date and the created/read
  times stay clear so the list can be read and purged.
  - `title` is at most 120 and `body` at most 480 Unicode characters: longer
    text (a long imported part title, a long name) is cut and ends with `…`,
    and the part label and context are cut first so the date stays. Rows are
    clipped again when read. `targetTab` is `assignments` or `field_service`;
    a stored value the server does not know is sent as `assignments`, never
    `null`. The Android app and the iPhone/iPad web app leave out a single
    item they cannot read instead of failing the whole list
    (`contracts/fixtures/mobile-inbox-edge-v1.json`). A kind or category they
    do not know is no reason to: it shows as a plain "Update" that opens the
    Overview, on Android since `0.62.0` and in the web app since plugin
    `0.1.297`. A web page opened before that, and not loaded again since,
    leaves the item out while its badge counts it.
  - **Field service reports**: When a publisher (or their delegate) submits or
    updates a self-report, WordPress records, after the report's transaction
    commits (`Db::after_commit`), a notification to the group's overseer and
    assistant (excluding the submitter and the publisher the report is for)
    stating only who sent/updated it and for which month — never hours,
    studies, or remarks. Sending a report that already holds the same values
    again (a retry, or Send tapped twice) writes nothing and notifies nobody.
    When a different device sends the same values (the publisher confirming
    what a delegate sent), only the sender and `updated_at` change, the
    `field_service.self_report` audit row is written and nobody is notified.
    Since plugin `0.1.333` kind `report_reminder_nudge` asks a publisher for
    the report that is due (`POST /field-service/remind`): only the publisher
    himself, never whoever may report for him, and it names nobody.
  - **Assignment updates**: Notifications for newly assigned, moved, or removed
    parts across midweek meeting parts, support duties, conducting field
    service meetings (excluding Cart Witnessing), public talks here, and talks
    given away. Every one is recorded only after the outermost database
    transaction commits (`Db::after_commit`, or
    `Notifications::queue_assignment_events()`), so a batch such as a
    public-talk Autofill, a talk import or a roster auto-fill writes no inbox
    row, push mark or WP-Cron event while it is open, and a row the batch rolls
    back (including one savepoint among several) sends nothing. A name that
    waits to be published records nothing until it is published (see
    [Schedules that stay a draft](#schedules-that-stay-a-draft)).
  - **Auxiliary pioneer applications** (since plugin 0.1.240): kinds
    `auxiliary_pioneer_application` (to the publishers linked to the
    Coordinator's, Secretary's and Service Overseer's accounts, when one is
    sent), `auxiliary_pioneer_approved` and `auxiliary_pioneer_declined` (to
    the applicant), category `auxiliary_pioneer`, `targetTab` `field_service`,
    with the `month` and `year` applied for. Recorded after the change
    commits. See
    [Auxiliary pioneer applications](#auxiliary-pioneer-applications).
  - **Public witnessing** (since plugin 0.1.308): kinds
    `public_witnessing_assigned`, `public_witnessing_changed` and
    `public_witnessing_cancelled` tell a publisher that someone else booked
    them on a shift, moved it or ended it; `public_witnessing_late_cancel`
    tells the publishers linked to the Service Overseer's and the
    Coordinator's accounts that somebody cancelled within 48 hours of the
    start. Category `public_witnessing`, `targetTab` `field_service`,
    `occurrenceDate` the shift's day. The apps open Public Witnessing for the
    first three, and the Overview for the last. Booking or cancelling for
    oneself sends that person nothing.
  - **Requests waiting for an answer** (since plugin `0.1.297`, Android
    `0.76.0`): kind `publisher_request` when a publisher says they can't do a
    part (`POST /assignment-notices`; the category is the part's own:
    `midweek_part`, `support_duty`, `field_service_meeting` or `public_talk`,
    and `occurrenceDate` the part's day), and kind `territory_request`
    (category `territory`) when a group or a publisher asks for a territory
    card (`POST /territory-requests`, `POST /my-territories/requests`).
    `targetTab` is `assignments`, so an app from before these kinds opens the
    Overview. See [Request notices](#request-notices).
  - **Notice board** (since plugin `0.1.322`, Android `0.90.0`): kind
    `notice_proposal` when an elder's notice, or a change to one, waits for
    approval, to the publishers linked to the Coordinator's and Secretary's
    accounts, except its author; and `notice_approved` or `notice_declined` to
    the author, unless they answered it themselves. An author whose account is
    linked to no publisher has no Inbox and sees the answer on the Notice
    board. Category `notice_board`, `targetTab` `assignments`, no
    `occurrenceDate`, `month` or `year`. The first names who wrote it and says
    whether it is a new notice or a change; none of them has the notice's title
    or text, whom it is for, or why it was not approved. An app from before these kinds shows "Update"
    and opens the Overview. `notice_proposal` is a request like the two above:
    one alert for several, and every unread copy goes when it is answered or
    taken back.
  - **A schedule that is not published yet** (since plugin `0.1.329`, Android
    `0.94.0`): kind `schedule_draft`, to the publishers linked to the accounts
    that plan that schedule, 14, 7, 3 and 1 days before the first date with a
    name that waits, between 8:00 and 20:00. While somebody changed the draft in
    the last 20 hours it waits, but not on the last day. It says which schedule
    and month, how many names wait and the first date, and names nobody. The
    category is the schedule's own (`midweek_part`, `support_duty`,
    `field_service_meeting` or `public_talk`), `targetTab` is `assignments`,
    `occurrenceDate` the first date, `month` and `year` the month. An app from
    before this kind shows "Update" and opens the Overview.
  - **Emergency information** (since plugin `0.1.336`, Android `0.99.0`): kind
    `emergency_info_request` asks a family's primary contact, and whoever may
    send the family's reports, to look at the family's emergency information.
    The body is the message the Secretary or the Coordinator wrote. Category
    `emergency`, `targetTab` `assignments`, no `occurrenceDate`, `month` or
    `year`. An unread one is marked read, not deleted, once the family has
    answered, the request is switched off or the person may no longer answer. An
    app from before this kind shows "Update" and opens the Overview. See
    [Emergency info request](#emergency-info-request).
  - **Maintenance task cards** (since plugin `0.1.346`, Android `0.101.0`):
    kind `maintenance_assigned` tells a publisher that they got a card or were
    added to its team, that an assignment they were on was cancelled, that they
    were taken off its team, or how their request for helpers was answered; `maintenance_completed` tells the
    Kingdom Hall Contact and the Assistant that a card was reported done;
    `maintenance_helper_request` is a request like those above; and
    `maintenance_due` is the monthly reminder. Category `maintenance`,
    `targetTab` `assignments`. An item about one assignment has its
    `assignmentId` (the `id` in `myAssignments` and `managedAssignments`), so
    the app can open exactly that card. The field is left out for
    `maintenance_due`, for a cancelled assignment, for somebody taken off the
    team and for every other kind. The earlier `maintenance_assigned` items
    about the assignment are then deleted, read or not: for everybody when it
    is cancelled, otherwise for whoever was taken off or changed between main
    assignee and helper. Whoever cancels, changes
    the team or answers gets no item about what they did.
  - **Events send nothing**: Adding, changing or deleting a congregation
    event records no inbox item. WordPress refuses an event change that would
    cancel, reinstate or move a week that already has assignments or support
    duties (`calendar_assignments_locked`), so no holder's date changes that
    way.
- `POST /clm-mobile/v1/inbox/{id}/read` (`assignments:self`): Marks one item
  read (idempotent) and returns the updated `{ items, unreadCount, version, versionToken }`.
- `POST /clm-mobile/v1/inbox/read-all` (`assignments:self`): Marks all unread
  items for the caller participant read and returns the updated inbox payload.
- `POST /clm-mobile/v1/inbox/version` (public, no device signature): Accepts
  `{ token }` (the per-device 64-hex `versionToken` returned by `GET /inbox` and
  the read routes) and returns `{ version }` (changes only when that
  participant's inbox changes; `""` for an unknown, revoked or expired token).
  The token is an HMAC of the device ID under the site's token key, so a
  device gets the same token on every answer until it is disconnected. Only a
  keyed hash of it (`Crypto::token_hash`, purpose `mobile.inbox-check`) is
  kept, in `mobile_devices.inbox_check_token`, and the route looks the device
  up by that hash; the column is cleared on disconnect or revocation. After a
  `CLM_TOKEN_KEY` rotation the old token answers `""` until the device's next
  signed inbox request stores and returns the new one. Android background polling (~15 min via
  WorkManager) checks this route first so unchanged background polls never
  spend or contend with one-use refresh credentials. A `""` answer (which a
  database error also gives) makes Android load the inbox with a signed
  request, like a new version, but at most once per check token in 12 hours,
  until an inbox answer is saved: a revoked device's `401` ends its connection
  and removes its inbox notifications, and after a key rotation that answer
  saves the new token. Further `""` answers for the same token within the 12
  hours change nothing; opening the app still loads the inbox.
- Writing inbox items marks subscribed devices `inbox_pending = 1` (for devices
  with `notify_inbox = 1`) and queues WP-Cron (`clm_overseer_web_push_inbox`) to
  send a `{ type: "inbox", tag: "clm-inbox" }` push, to the web app with the words of
  the alert (see [Web Push subscriptions](#web-push-subscriptions-web-pushsubscription-web-pushtest)).

### Request notices

Since plugin `0.1.297` the people who can answer a request are told in their
Inbox when it arrives. No scope, route or table was added; only the two inbox
kinds above.

- **Who is told** is chosen in WordPress under **Settings > Email & Contacts >
  Request notices** (`PUT /clm/v1/settings`, `requestNotices`): for
  `publisherRequests` any of `coordinator` and `serviceOverseer`, for
  `territoryRequests` also `territoryServant`. Everything offered is chosen
  until a congregation saves something else, also after an upgrade; an empty
  list turns that kind off. `GET /clm/v1/settings` adds
  `requestNoticeRecipients`, how many people each choice would tell now (null
  when it cannot be read).
- **The choice never widens what anyone sees.** When the request is saved, each
  account is checked as when it opens the request itself
  (`Access::accounts_permitted()`, the rule of `Access::permission()`): for a
  part, the capability for that kind of part in every active group; for a
  territory request, territory management and the request's group. So the
  Service Overseer is told about field service parts only (and public talks
  when he holds that duty too), and the Secretary and the Public Talk
  Coordinator, who may answer some requests, are not told unless they also
  hold a chosen role. A territory servant
  is a publisher ticked as one (active, not departed, in an active group).
  Recipients are publishers: an account with no active publisher link, or whose
  publisher has left, gets nothing. The requester is left out, and a person who
  qualifies twice gets one item.
- **What it says.** "Ada Example can't do Bible Reading (Student) on Thu 24 Jan
  2030." or "Group 1 asked for Territory 11 (Oak Ridge).": what the Requests
  and Card requests lists show the same people. Never the reason, the note or
  that there is one. The push says only "A publisher can't do a part" or "Territory
  card request" on the web app, and nothing on Android.
- **Once per request.** The items are written after the request's transaction
  commits; a failure is logged and never reaches the requester. An item's `id`
  is made from the request and the recipient (64 characters), so one request
  never tells a person twice. A retried `POST` is refused (409) before that.
- **Gone when there is nothing to answer.** Withdrawing, marking handled,
  approving or declining deletes every copy not yet read. A part whose day
  has passed closes its notice without any write, so `GET /inbox` and the
  hourly job look again and delete those. Marking a deleted item read answers
  404 `not_found`; the apps then read the Inbox again. Items already read stay
  until the 30-day clean-up.
- **Left out while somebody else has the part.** A publisher's notice is then
  hidden from the Requests list, and shows again if the part goes back to the
  publisher (a wrong pick corrected, a revision restored). Its unread Inbox
  copies follow it: `GET /inbox`, `unreadCount`, `version` and the push leave
  them out, **Mark all read** does not touch them, and they are there again,
  still unread, when the request is.
- **A public talk's notice follows the talk.** When the talk moves to another
  day, unread copies are written again with the new day, as the same items for
  the same people, so nobody is alerted twice. A copy already read keeps what
  it said. The new day changes `version`, so a phone's `/inbox/version` check
  reads the Inbox again; Android `0.76.0` then writes the new text in the
  notification that is still showing, silently, under the same id.
- **One alert for several requests.** The web push for these items waits two
  minutes, so requests sent one after the other give one push; it is dropped
  when everything it was for has been answered or hidden meanwhile. Any other
  inbox push is still sent at once, and takes the waiting ones along. When
  WP-Cron depends on visits, the push leaves with the first request WordPress
  gets after the two minutes. Android's 15-minute check posts one notification
  per item, grouped, as for every inbox item.
- **Not covered.** Away dates are written straight to the publisher's record
  and need no answer, so nobody is told. Someone who already has a part on
  those days is asked to send "Can't do this part?" for it, which does tell
  whoever schedules it. Auxiliary pioneer applications tell
  their own approvers, whatever is chosen here, and so do notices that wait for
  approval: always the Coordinator and the Secretary. The WordPress console has
  no Inbox: there, requests show on the Overview and under Territory Admin as
  before.

## Maintenance Task Cards (plugin 0.1.346, schema 1.0.95)

`GET /clm-mobile/v1/me` includes `"maintenance": true` only when the signed-in device's publisher is assigned to a maintenance task card or manages maintenance (active Kingdom Hall Contact, active Assistant, Coordinator, or Secretary). It is omitted otherwise.

All endpoints accept existing scopes (`assignments:self`, `schedule:read`, `session:self`) and enforce live authorization inside `Domain\Maintenance`:

- `GET /maintenance` — overview (`currentMonth`, `isManager`, `canPickHelperNames`, `contacts`, `categories`, `congregations` for managers from `hallCongregations`, `myAssignments`, `dueCards`, `managedAssignments`, `openRequests`, `cards`). `cards` is empty until the congregation adds its own. `contacts` is filled in only for managers and for people with a task card. An assignment's `helperRequests` has all requests for a manager, and for anybody else only their own. Each assignment and card includes nullable `congregationId` and `congregationName` when assigned to another congregation at a shared Kingdom Hall. `myAssignments` leaves out cancelled assignments.
- Each entry of `dueCards` has `overdue` (`true` or `false`) and `dueMonth` (`YYYY-MM`, the oldest planned month that was not done yet). A card is listed once, overdue cards first and the oldest on top. `scheduledMonth` is the current month. `assignedTo` (a name) and `assignmentId` are filled in when somebody has an overdue card: it stays on the list until it is done, and is opened from there instead of given out again. They are `null` when nobody has it, also when it was only given out for its next planned month. A card that is due this month is left out when somebody has it.
- `POST /maintenance/cards/{id}/skip-month` — manager only. `{ "month": "YYYY-MM", "rowVersion": 3 }`, where `month` is the card's `dueMonth` and `rowVersion` (optional) is the card's. Answers with the card. `409 month_not_due` when the card is not waiting for that month (checked first), `409 stale_version` when the card was changed meanwhile.
- `GET /maintenance/candidates[?assignmentId=...]` — name-only active publishers (`{ participantId, displayName }`). Strictly `403` for anyone except managers or active Elders / Ministerial Servants who are the main assignee.
- `POST /maintenance/assignments` / `PATCH /maintenance/assignments/{id}` / `POST /maintenance/assignments/{id}/record` / `POST /maintenance/assignments/{id}/cancel` — manager only. Create and update accept optional `congregationId` (reusing `hallCongregations`) to assign an occurrence to another congregation without a local publisher team. Create answers `409 already_assigned` when somebody has the card for that `scheduledMonth`, and `409 card_archived` for an archived card. Cancel takes an optional body `{ "rowVersion": 2 }`. What became of the assignment is checked first: `409 assignment_cancelled` when it was cancelled already, `409 assignment_locked` when it is recorded, and `409 assignment_completed` when it was reported done and `rowVersion` is missing or not the newest. Any other change meanwhile is `409 stale_version`.
- `POST /maintenance/assignments/{id}/checklist` — `{ itemId, status }` (`done`, `na`, or `""`). Main assignee, team helpers, or managers; locked per-item merge. After the card is reported done only managers can still change it (`409 assignment_completed` for the others), and `canTickChecklist` says so.
- `POST /maintenance/assignments/{id}/complete` — main assignee or manager only (`403` for helpers). A `completedDate` after today is refused (`422 completed_in_future`). Optional `rowVersion`. `409 assignment_cancelled` when it was cancelled, `409 assignment_locked` when it is recorded, and `409 assignment_completed` when somebody else already reported the card done and `rowVersion` is missing or not the newest. Any other change meanwhile is `409 stale_version`. The messages of these answers say that the newest version is shown, so an app reads the page again after a `409`.
- `POST /maintenance/assignments/{id}/helper-requests` — main assignee only. `requestedParticipantIds` returns `403` unless live-checked as Elder, Ministerial Servant, or manager; other publishers submit a plain-text `note`.
- `POST /maintenance/helper-requests/{id}/handle` — manager only (`decision`: `approve` or `decline`, optional `addHelperIds`). The publisher who asked gets an Inbox item with the answer.
- `GET /maintenance/assignments/{id}/pdf` — filled-in task card PDF (binary `application/pdf`, managers + main assignee + helpers).
- `GET /maintenance/cards/{id}/pdf` — original task card PDF (binary `application/pdf`, managers + assigned members).
- `GET /maintenance/yearly-schedule/pdf[?year=...]` — yearly plan PDF (binary `application/pdf`, manager only). A month that was skipped has its own mark.

Contract fixture: `contracts/fixtures/mobile-maintenance-v1.json`.

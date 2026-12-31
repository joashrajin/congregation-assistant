# Secure browser exports

Browser exports are generated on demand and returned as attachments. The
plugin does not create a Media Library item, public file URL, scheduled export,
or server-side archive.

## Available formats

| Export | Required capability | Scope | Format |
| --- | --- | --- | --- |
| Meeting schedule | `clm_manage_meeting_program` | One group and month | PDF, DOCX |
| S-89 student assignment slips | `clm_manage_meeting_program` | One group and month (4-up printable A4 slips for eligible non-delegated student parts from non-cancelled weeks) | PDF |
| One S-89 student assignment slip | `clm_manage_meeting_program` with every active group | One student part of one week, in one classroom | PDF |
| Support roster | `clm_manage_support_roster` | One group and month | PDF |
| Territory map cards | `clm_manage_territories` | One individual card, all active non-exception cards up to the server-enforced batch limit, or active cards currently assigned to one responsible service group up to that same limit, within the 24 MiB saved-image budget | PDF |
| Field-service report | `clm_export_group_data` | One group and month | XLSX |
| Field-service report sheets (secretary's layout) | `clm_manage_field_service` in each group printed | One group, or every group the account may report on, and one month | PDF |
| Field-service group roster (notice board) | `clm_export_group_data` | Active participants in every active group on one effective date | PDF |
| Field-service group roster (elders copy) | `clm_export_group_data` | Active and inactive current participants in every active group on one effective date | PDF |
| Field-service group roster (saved Builder draft) | `clm_export_group_data` and `clm_manage_group_members` | One exact saved shared-draft version, current eligible participants, and every active group on a planned effective date | PDF |
| Emergency records | `clm_export_emergency` | One group, current records | CSV, XLSX |
| Congregation’s Publisher Record (S-21) | `clm_manage_group_members` and `clm_manage_field_service` in every active group | One publisher, or every publisher with a card, for one September–August service year; for one publisher who moves away, the service year of the last day and the one before in one PDF | PDF |
| Congregation Meeting Attendance Record (S-88) | `clm_manage_group_members` and `clm_manage_field_service` in every active group | The selected service year beside the previous one | PDF |
| Congregation Analysis Report (S-10) | `clm_manage_group_members` and `clm_manage_field_service` in every active group | One service year | PDF |
| Branch report (S-1) (from schema 1.0.87) | `clm_manage_group_members` and `clm_manage_field_service` in every active group | One month: the numbers as they were sent, or as they stand now | PDF |
| Territory Assignment Record (S-13) | `clm_manage_territories` in every active group (a WordPress login linked to a publisher ticked Territory servant counts) | Every active territory for one territory service year | PDF |
| Public talk schedule | `clm_manage_public_talks` (or a valid Public Talk Coordinator assignment) | 1, 2 or 3 whole months from the month chosen: one row per weekend meeting (a blank row when it has no talk yet; the event's name on a weekend the calendar cancels, such as an assembly or convention, after "Cancelled" when a talk is still planned for that date) with the date, number and title, speaker (and visiting congregation), song, chairman and Watchtower reader, and the Watchtower conductor when the congregation has a regular one. The weekend of a circuit overseer's visit shows his two talks, the 30-minute Watchtower study and the closing song; another talk still planned for it is left out. A livestream from the branch office (since plugin 0.1.337) shows its title and the two prayers, and no other role. Only the congregation's name and the months head the page; empty roles stay blank and there is no footer. Phones that manage talks share the same PDF (`GET /clm-mobile/v1/public-talks/schedule-pdf`) | PDF |
| Field service meetings (since plugin 0.1.219) | `clm_manage_field_service` | The coming meetings of 1, 2 or 3 months, from this month or one of the next five, and never a date before today: one section for each type that has a meeting (Midweek, Cart Witnessing, Afternoon Witnessing) with the date, time, group, place and, except for Cart Witnessing, the conductor; a cancelled date says so. It lists the account's own groups and the whole congregation's meetings, so a Group Overseer's sheet holds his group or groups only; an account with no active group is refused (403), as on the page itself. Zoom links and location notes are never printed. It is not one of the signed export links below: the Field Service Meetings page asks its own route (`GET /clm/v1/field-service-meetings/schedule-pdf`) and phones that manage the meetings share the same PDF (`GET /clm-mobile/v1/field-service-meetings/schedule-pdf`) | PDF |

The selected group must be an active row in the current user's authoritative
`clm_overseer_groups` scope. All three field-service group roster variants are
deliberately congregation-wide and are available only when that user currently
has access to every active group; the saved Builder draft additionally requires
congregation-wide Group Builder membership permission. Other browser exports
have no “all groups” mode.
An individual territory card uses its unchanged static storage scope; a card
stored in congregation scope may be exported only by a manager who currently
has access to every active group. Responsible-group batch PDFs also require
access to every active group because one batch can combine cards whose static
storage scopes differ. The all-card PDF has the same full-congregation access
requirement and rechecks every selected card's active status, exception flag,
and static storage scope before decrypting it.

Schedule and support documents contain meeting rows for the selected month,
but include names only for assignments whose participant currently belongs to
the selected group. Field-service exports include active publishers (and any
stored report for the period) in that group. The notice-board group roster
includes active participants whose membership covers its selected effective
date. The separately labelled elders copy additionally includes inactive
participants whose membership still covers that date, marks them `INACTIVE`,
and continues to exclude future joins, departed people, retired groups, and
merged groups. Both variants use configured group display order. Their
headings use the
explicit participant-level Group Overseer and Assistant assignments configured
on the Groups page; these are separate from WordPress access accounts. Elder,
ministerial-servant, and explicitly unbaptized publisher statuses are rendered
as `ELDER`, `MS`, and `UBP` markers. Emergency exports include only
families currently in that group and only non-deleted records bound to the same
group. Territory-card exports bind the exact sorted territory IDs into the
authorization nonce and put one landscape S-12-style card on each page. An
individual export rechecks only the selected card's unchanged static storage
scope and does not depend on its current responsibility or campaign purpose. A
single-card download name includes its territory number and a bounded ASCII
locality slug when one is available. A card whose type is not house-to-house
says so in its title ("Territory Map Card – Business"); every other card is
printed exactly as before the types (schema 1.0.88). The all-card batch
rechecks that every selected card is active and non-exception, rejects inactive
static scopes, and decrypts each card with its own authenticated storage
context. A
responsible-group batch additionally binds the responsible service-group ID,
rechecks that every selected card is active, non-exception, and still assigned
to that group, then rechecks every card's separate static scope before
decrypting it with that scope's own authenticated context. Campaign purpose is
not a batch selector. A saved card's capture date is printed in site-local
calendar time when that timestamp is available; a page using current-geometry
fallback has no capture date. A damaged or unauthentic encrypted envelope fails
the whole export.

Since plugin 0.1.329 a schedule stays a draft until it is published, and whoever
plans it may print it before that. When a name on it still waits to be published,
the meeting schedule, the support roster, the service schedule and the public talk
schedule say "Draft, not published yet" near the title: on every page of the last
three, and above every week of the meeting schedule. The line is not there when
the only name that waits is not printed. S-89 slips and the other official forms
never have it, and a schedule without waiting names is printed exactly as before.

For a circuit-visit week, the meeting-schedule PDF and DOCX use the projected
visit program without rewriting the imported schedule: the Congregation Bible
Study is omitted, Concluding Comments occupies its place, the 30-minute Service
Talk follows with the circuit overseer's event-snapshotted external name, and
then the closing song and prayer follow. The song is printed as `TBD` while the
visit event has no song number. The external name is not a participant or group
assignment and is never filtered through selected-group membership.

The saved Builder draft variant is an elders-only working copy, not a live
roster. It uses the proposed placements and planned leadership from one exact
saved shared-draft version after reconciling that draft to the current eligible
Builder participant list. It includes inactive participants who have no
recorded departure date, omits groups staged for retirement, and prints any
incomplete placements under `UNASSIGNED - REVIEW REQUIRED` rather than hiding
them. Missing or invalid planned leadership is also marked for review. The
selected planned effective date labels the document but does not change Group
Builder eligibility. The filename, heading, and page banner include the saved
draft version and state `DRAFT` and `NOT LIVE`.

The field-service report sheets PDF prints a month of reports the way a group
overseer hands them to the secretary: one bordered page per group (a long group
continues on a second page with the headings repeated) titled with the group and
the month, with each publisher as `SURNAME FIRSTNAME` and `(E)` for an elder or
`(MS)` for a ministerial servant, then Ministry (1/0), Bible studies, Hours, P/AP
and Remarks. Hours show for pioneers and for a publisher auxiliary pioneering that
month (the same rule as the Field service forms; hours already saved stay shown),
and P/AP is 1 for a pioneer or an auxiliary pioneer that month. Credit hours stand in Remarks, before the
publisher's own remarks ("Credit: 12.5 h; ..."), and are never part of Hours; the
group total row gives their sum the same way. The S-21 record does the same, and the
XLSX and CSV exports have a "Credit hours" column of their own. Below the rows,
Group total sums each column and Group average is the Bible studies per publisher
on the sheet to one decimal, with a short legend. A publisher with no saved report
is listed and counted as 0, and a note says how many. It uses the Field service
screen's own rules (`Field_Service::list()`: the field-service capability in every
group it prints, current group scope, decrypted remarks, and its audit event), so
it is available to anyone who can open that screen, including a Group Overseer for
their own groups, and the phone and web apps fetch the same PDF from
`GET /field-service/report` under the existing `field-service:read` scope. The
PDF is meant to be passed on to the secretary, so the apps hand it to the phone's
share sheet; it holds names and remarks, so send it only to the secretary. The
Android app keeps the file in its cache only until the next report, the next app
start, or disconnect. One PDF holds at most 1,200 publishers, 40 groups and about
60 printed pages (a group longer than a page counts for each of its pages); a
larger selection is refused with a request to choose one group, before any report
is decrypted or audited where the limit can be known in advance. A phone may
prepare 20 report PDFs per 15 minutes.

S-21 PDFs redraw the official card layout, one A4 page per publisher. They
include the decrypted date of birth, baptism date, hope, and monthly remarks,
so they are limited to accounts that manage both the roster and field service
in every active group (Secretary, Coordinator). A publisher has a card when
their membership overlaps the service year or they reported in it.

The window that marks a publisher as departed offers the S-21 for the new
congregation: one PDF with a page for the service year of the chosen last day
and a page for the year before. A year that ended before the publisher joined
and has no report is left out, so nobody receives an empty page. It has the
same rights as the other S-21 PDFs, needs its own signed link
(`include_prior_year`, only together with one publisher), and its audit event
says that two years were asked for. The rows of Congregation Records keep the
one-year PDF only.

The S-88 PDF redraws the official layout with the midweek and weekend tables.
Each month shows the number of meetings with a recorded count, their total,
and the weekly average rounded to a whole number; the bottom row averages the
months that had meetings. Skipped meetings (automatic when a special event
cancels that meeting, or marked by hand) are left out, and so is the Memorial.

The S-10 PDF prints the reported figures (calculated, or the saved override)
with a short description of each calculation instead of the official
instructions. It contains counts only; no publisher is named.

The S-1 PDF (`branch-report-pdf`, with `month` and `year`) prints the numbers of
the page **Branch report (S-1)**: reports, Bible studies and hours per category,
credit hours on their own line, active publishers, the average weekend
attendance, how many late reports are counted and how many are missing. A month
marked as sent prints the numbers that were sent. It contains counts only; no
publisher is named.

The S-13 PDF redraws the official grid, twenty territories per page and four
assignment slots per territory row, continuing on a “(cont.)” row when a
territory had more assignments that year. It lists the last completion date
before the year and every assignment that was open during it; campaign
assignments are marked. The service year follows the territory service-year
start month in Settings. Since plugin 0.1.184 a territory servant's phone or
the iPhone/iPad web app downloads the same PDF from `GET
/clm-mobile/v1/territory-servant/record` (see `MOBILE-API.md`); a record longer
than 60 pages is refused there and downloaded in WordPress instead.

Support-roster PDFs also decrypt the four configured support-contact settings
at export time and print the contact names and optional phone numbers beneath
the roster. A phone is omitted when its matching name is blank; missing names
use the generic brother-on-duty wording. These contacts are not included in
Service Schedule exports or the non-sensitive console preferences payload.

## Authorization and delivery

1. The overseer chooses an explicit group or card scope, period when relevant,
   and format.
2. A cookie-authenticated REST `POST` checks HTTPS, the exact canonical
   capability, current group scope, and WordPress REST nonce. If site-level MFA
   is configured, WordPress or its identity provider applies it while
   establishing the browser session; the plugin does not ask for a second
   password.
3. The response contains only the same-origin `admin-post.php` action and a
   WordPress nonce bound to user, type, exact scope, period or effective date,
   selected card IDs when relevant, and the saved Builder version plus current
   live revision for a draft roster.
4. The browser submits those non-personal parameters by `POST`; no export data
   or token is placed in a query string.
5. The admin-post handler repeats every check, verifies the nonce, decrypts
   only matching rows, creates the attachment in memory, writes a metadata-only
   audit event, and streams with `no-store` headers.

The stream fails closed if the required audit event cannot be written.
Emergency exports use a distinct `emergency.export` event. Audit metadata
contains only group ID or group count, export kind/format, period or effective
date, row count, saved Builder revision number when relevant, and—for territory
cards—a one-way hash of the exact selected IDs plus the responsible group for a
batch. It contains no names, addresses, notes, decrypted content, credentials,
or encrypted envelopes.

## Output safety

CSV and XLSX text cells that could be interpreted as formulas after leading
whitespace (`=`, `+`, `-`, or `@`) are prefixed with an apostrophe. XLSX uses
inline-string cells and emits no formula nodes. HTML, Word XML, and spreadsheet
XML and PDF markup escape user-supplied values and strip characters XML cannot represent.
Printable HTML contains no script or remote asset and is served with a
restrictive Content Security Policy.

The exports intentionally exclude raw database rows, record IDs, WordPress
credentials, invitation/session hashes, audit IP hashes, encryption keys/key
IDs, and ciphertext envelopes. XLSX and DOCX archives are assembled in memory;
there is no request-time persisted export file. PDF rendering may briefly use
the server's private temporary directory for font and renderer caches. Territory
cards use an unpredictable mode-0700 request directory below the canonical OS
temporary directory; WordPress public/content roots and symbolic links are
rejected. The renderer releases its canvas, clears Dompdf's materialized
data-URI image cache, and removes the request directory in a `finally` path
after both successful and failed renders. A request-scoped shutdown fallback
retries those same cleanup steps for fatal paths that bypass `finally`; it can
remove only that render's exact randomized directory and becomes a no-op after
normal cleanup succeeds. The domain layer checks the stored
byte-size metadata for the complete selection before decrypting any saved
image; a selection over 24 MiB is rejected with the territory that crosses the
limit so the operator can make a smaller export. Row and byte limits stop
unexpectedly large downloads before any attachment bytes are sent.

Territory-card PDFs are printable delivery copies, not backups or editable
map sources. The territories CSV ends with the column `territory_type`
(`house_to_house`, `business` or `letter_writing`, from schema 1.0.88). The
S-13 lists every type together by territory number and does not name the type.
The `wp clm export --type=territories --include-private` CSV is a
bounded reconciliation/migration export and deliberately excludes the rendered
S-12 JPEG, editor metadata, and encrypted map-card table. Preserve those records
with an approved encrypted full-site/database backup together with the required
key escrow; test restoration before relying on it.

## Operator responsibility

The browser will normally place an attachment in the overseer's Downloads
folder. The one deliberate exception to "avoid email/chat attachments" is the
field-service report sheets PDF, which exists to be sent to the secretary
(for example by WhatsApp) from the phone or web app's share sheet. Check the
recipient before you send it, and delete the sent copy from the chat and the
phone when the secretary has it. WordPress cannot erase or encrypt that copy after delivery. Use a
managed device, move the file immediately to an approved encrypted location,
avoid email/chat attachments, and delete working copies under the approved
retention schedule. Re-run the export when needed instead of keeping a broad,
long-lived local archive.

Automated tests cover CSV formula neutralization, XLSX inline-string/no-formula
construction, valid OOXML ZIP packaging, and Word XML escaping. Production
acceptance should additionally open representative files in the supported
versions of Excel/LibreOffice and Word/LibreOffice, verify group isolation with
two overseer accounts, revoke a scope between authorization and streaming, and
confirm that the second check blocks the download.

# Shepherding calls

Since plugin 0.1.204 (schema 1.0.64, app 0.45.0). A schedule of shepherding
calls: the visit date (or Date TBD), the publishers visited, the status, the
two visiting brothers, and optional notes. Since plugin 0.1.232 (schema
1.0.70, app 0.65.0) a call can wait for its date (Date TBD), visits one or
several publishers (a whole family can be ticked at once) and takes exactly
two visiting brothers. Since plugin 0.1.235 (app 0.67.0), all active elders
can open Shepherding on Android and in the iPhone/iPad web app, and filter by
**Completed**. On a publisher (participant) connection in the iPhone/iPad web
app, an elder reaches Shepherding through **More**, under **Congregation**.

The shared contract is `contracts/fixtures/mobile-shepherding-v1.json`; the
routes and every rule are described in
[MOBILE-API.md](MOBILE-API.md#shepherding-calls).

## Who manages them

In WordPress, only the **Coordinator** (`clm_manage_shepherding`, which roles
& access give to no one else). Since plugin 0.1.235 (app 0.67.0) every current
**active elder** may also view the calls and their notes, add calls, change
them and mark them done from a connected phone or the iPhone/iPad web app (an
administrator connection whose account is linked to the elder, or his
publisher connection). **Deleting** a call stays with the Coordinator: other
elders get `canDelete: false` in the bundle and the apps hide **Delete**.

An elder never sees, adds or changes a call that visits him or, since plugin
0.1.333, anyone in his Emergency family: his list leaves those calls out, none
of them is offered as a publisher to visit, and a save that would touch such a
call is refused (409 `shepherding_own_call`, "Another elder must arrange a call
that visits you or your family."). The family is read again for every request.
An elder with no Emergency family record is kept only from his own calls, so
keep the elders' families complete under **Emergency**. It is not 403
`shepherding_forbidden`, which the apps read as access lost: he keeps
Shepherding, and the apps show the message and reload the list. Only the
Coordinator sees every call.

`GET /me` says `canManageShepherding` for the Coordinator and for every
active elder. `GET /schedule` says it for the Coordinator only, because
Android before 0.67.0 and older web pages show **Delete** wherever it is true;
new apps open Shepherding when either says so. Phones use the existing
`schedule:read` or `session:self` scope (no new scope). Every read and save is
checked again under the access lock: the phone must still be connected (401
`mobile_auth_failed`) and its elder still active, in an active group and not
left (403 `shepherding_forbidden`). `POST /shepherding-calls/{id}/delete`
still requires `schedule:read` plus `clm_manage_shepherding`. A save from an
elder's phone records the phone as `deviceId` in its audit row, since a
publisher connection has no WordPress account.

## Last visits

Since plugin 0.1.323 (app 0.91.0). **Last visits**, beside the calls in
WordPress, the web app and the Android app, shows when each publisher was last
visited. The same people see it as see the calls, checked again on every read,
and it is read only when it is opened (`GET /shepherding-calls/overview`,
fixture `contracts/fixtures/mobile-shepherding-overview-v1.json`). It has no
notes and does not say who went, and phones do not keep it offline.

- Listed: everyone in the congregation now (active, and not left before
  today).
- A visit is a call marked **completed** with a date up to today. It counts for
  every publisher the call visited, however long ago it was: a call too old for
  the calls list still counts here.
- **Due**: the last visit was more than 12 months ago, by the calendar and the
  site's timezone. A visit exactly 12 months ago is not due yet; one on
  29 February is due from 1 March the next year.
- With no completed call the page says **No visit recorded**, never that the
  publisher was never visited. These publishers are counted with those due and
  listed first; then come the oldest visits.
- **Visit planned** shows a planned call from today on, or one with no date yet
  (Date TBD). A postponed call, or a planned one whose date has passed without
  being marked done, shows nothing: mark it done and it counts as the visit.
- An elder who is not the Coordinator is not listed himself, nor is anyone in
  his Emergency family. The page says "You and anyone in your emergency family
  are not listed." A call that visits any of them counts for nobody in what he sees.
  So somebody visited together with one of them can show an older date there, or none; the
  Coordinator sees every call. An elder with no Emergency family record leaves
  out only himself: his relatives are listed.
- **Add call** opens the usual form with that publisher already chosen.
- **Skip for 12 months**, on every publisher who is due, asks first (who, and
  until which date). Until that date, that day included, the publisher is not
  due: he is counted as skipped, and shown under **Everyone** with **Skipped
  until** and the date, after those who are due. The day after, he is due again
  by the rules above. **Undo skip** ends it at once.
  - It is one answer for the whole congregation, not one for each elder. Anyone
    who can open Last visits can skip or undo, but only for a publisher listed
    for him: an elder cannot skip himself or his Emergency family.
  - A skip is never a visit. The last visit stays as it is, and a call that is
    completed during the skip counts as always: the next visit is then due 12
    months after it, and the skip is no longer shown.
  - There is no reason or note. WordPress keeps the publisher, the date and,
    like a call, the account that did it (none for a publisher's phone).
  - When two people do the same, the second changes nothing. When what someone
    was shown no longer fits (a visit was recorded, the skip is another one, or
    the day has changed), WordPress refuses it (409 `stale_row`) and the page
    shows the latest list.

## Rules

- Visitors: exactly two brothers, each an active elder or ministerial servant
  who has not left before the visit date (today for a call with no date), and
  at least one an elder: two elders, or an elder and a ministerial servant.
  Any other number is refused with "Choose two visiting brothers." (400
  `visitors_required` or `too_many_visitors`). The number is checked when the
  list of brothers is changed; who they are is checked when the list or the
  date changes (setting a call to Date TBD counts as a date change). So a past
  call of an elder who later stepped down can still be marked completed, and
  a call saved before 0.1.232 with one brother, or three to six, keeps them
  until its brothers are changed.
- Publishers visited: one to twenty, any publisher, active or not, who has not
  left before the visit date (today for a call with no date). The screens
  offer a tick for each publisher and, for publishers in the same Emergency
  family (or with the same surname), one tick for the whole family. The first
  publisher chosen is the call's primary publisher, which older apps show and
  change. When an older app changes the publisher of a call that visits
  several, only that primary publisher is replaced; the others stay. A save
  that does not change the publishers (Mark done, a date, notes) keeps the
  primary publisher as it is. A
  publisher visited is never one of the visitors: this is checked on every
  save, even one that changes only the publishers (409
  `visitor_not_eligible`).
- The name shown for a call is the publishers' names, kept to 200 characters
  so older apps can still show the call: "Ann Smith, Bob Smith and Carl
  Smith", or "Ann Smith, Bob Smith and 9 others" for a long list.
- Visit date: the screens list calls from a year before today to six months
  after it (the bundle's default range, `defaultPastDays` 365 and
  `defaultFutureDays` 180). A call can only be added, or moved, to a date in
  that window (400 `date_out_of_range`), so every dated call can be seen,
  changed and deleted until it is a year old; the date pickers offer only that
  window. A dated call older than that is no longer listed, so correct or
  delete a wrong call within that year. Keep completed calls: deleting one also
  takes that visit out of **Last visits**.
- Date TBD: a call can be arranged before its date is known (tick **Date
  TBD**) and dated later. It is listed first under Upcoming, and last in the
  list on the visiting brothers' Overview, where **See all** may be needed to
  reach it. Unticking Date TBD brings back the call's stored date, if
  it had one. Calls with no date are sent only to the apps and pages that ask
  for them (`undated=1`, on both the calls list and the visiting brothers'
  `GET /assignments`); Android before 0.65.0 and iPhone/iPad pages opened
  before 0.1.232 do not see them until they are updated or reopened. On the
  Overview, which shows at most 20 visits, the visits that have a date are
  kept first, so Date TBD visits never push them out.
- Status: planned, completed, postponed or cancelled. A call with no date can
  only be planned or postponed: choose the visit date before marking it done
  or cancelled (400 `date_required`), so a finished call never stays at the
  top of the coming calls. The screens offer no "Mark done" on a call with no
  date.
- Every write increases the call's row version, and a change or deletion must
  name the version it read (409 `stale_row`).
- At most 800 calls fall in the listed window, counting every call with no
  date; a new call beyond that, or one moved into the window from outside it,
  is refused (409 `too_many_calls`).
  Moving a call to another date inside the window is never refused for room. A list of households or visitors too long
  to send is refused with 413 `too_many_people`.

## Privacy

- Notes (up to 4,000 characters) are encrypted in `notes_encrypted` (purpose
  `shepherding.notes`) bound to the call id with no group. Only the managing
  screens receive them: WordPress's Shepherding page, and the Shepherding
  screen of the Coordinator's or an active elder's Android phone or web app
  (never for a call that visits that elder). They are never written to the
  audit log, which records only ids, counts and the phone.
- Each visiting brother sees his own coming planned or postponed visits on his
  Overview (Android and the iPhone/iPad web app, from `GET /assignments`'
  `shepherdingVisits`): the date (or Date TBD), the publishers' names and who
  else is going, never the notes.
- The publishers who are visited are never shown the call, even when one of
  them is an elder.
- The screens that arrange calls also receive each publisher's Emergency
  family (its id and name), only to offer the family tick.
- A publisher who is visited or visits on a stored call cannot be deleted,
  like other history; delete the call first while it is still listed, or
  untick Active or set a leave date instead.
- Deleting a call from a phone rechecks, under the access lock, that the
  phone is still connected.

See [PRIVACY-SECURITY.md](PRIVACY-SECURITY.md).

## Service Overseer group visits

Since plugin 0.1.206 (schema 1.0.65, app 0.46.0). A schedule of when the
Service Overseer visits each field service group: the active group, start and
end dates (defaulting to a Saturday–Sunday weekend, up to 7 days), status
(`planned`, `completed`, `postponed`, `cancelled`), and optional private notes.

The shared contract is `contracts/fixtures/mobile-group-visits-v1.json`.

### Who manages them

Exact **Coordinator** and **Service Overseer** accounts holding every active
group (`Capabilities::exact_group_visit_role`). Both may schedule, generate,
edit, delete, and export group visits; the Service Overseer always conducts the
visits. Service Overseers see only the **Group visits** view under
**Shepherding** and never see individual shepherding calls.

Administrator phones use the existing `schedule:read` scope (no new scope) and
are allowed only when the account matches the exact Coordinator or Service
Overseer policy (403 `group_visits_forbidden`); `GET /schedule` advertises
`canManageGroupVisits`.

### Future rotation generator and notice-board PDF

- `POST /group-visits/generate` previews (`save: false`) or saves (`save: true`)
  a future rotation across active groups (monthly, every 2/3/4 weeks, in group
  order or reverse order, up to 24 visits), optionally skipping assembly,
  convention, and circuit-visit weekends.
- `GET /group-visits/schedule-pdf` builds a printable notice-board PDF listing
  planned and postponed group visits in the chosen date range along with the
  preparation notes for Group Overseers and the Secretary. Private visit notes
  are never printed.

### Privacy and Overview visibility

- Notes (up to 4,000 characters) are encrypted in `notes_encrypted` (purpose
  `group_visit.notes`) bound to the visit id with no group, so combining groups
  moves visits without rewrapping. Only Coordinators and Service Overseers
  receive them in the managing bundle.
- `GET /assignments` (`groupVisits`, never including notes) shows upcoming
  planned or postponed visits (ending on or after today, starting within 180
  days, up to 12 visits):
  - Publishers in the visited group see their own group's upcoming visit.
  - Group Overseers (primary/assistant overseer or linked Group Overseer
    account) also see the pre-visit reminder to meet with the Service Overseer
    the week before and review service records.
  - Secretaries see all upcoming group visits with the reminder to make service
    records available.
  - Service Overseers see all upcoming group visits across every group.

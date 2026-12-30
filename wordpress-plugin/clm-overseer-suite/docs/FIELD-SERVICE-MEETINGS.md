# Meetings for field service

Since plugin 0.1.204 (schema 1.0.64, app 0.45.0). Each group's weekly meeting
for field service: the weekday, start time, place, an optional conductor, and
an optional Zoom link and location notes. Single dates can be changed or
cancelled, and one-off meetings added.

Since plugin 0.1.207 (schema 1.0.66, app 0.47.0) a meeting may be for the
**whole congregation**, and a weekly meeting may have brothers who **take
turns** to conduct it (see [Whole congregation](#whole-congregation) and
[Taking turns](#taking-turns)).

Since plugin 0.1.219 (schema 1.0.68, app 0.59.0) every meeting has a **type**
(Midweek, Cart Witnessing or Afternoon Witnessing), a repeating meeting is
**weekly or monthly**, the coming meetings can be exported as a **PDF**, and
a start time may be typed without a colon (see [Types](#types),
[Monthly meetings](#monthly-meetings), [Schedule PDF](#schedule-pdf),
[Start time](#start-time) and [Older apps](#older-apps)).

Since plugin 0.1.334 (schema 1.0.93, app 0.98.0) **groups may take turns** on
a repeating Cart Witnessing meeting: Group 1 this week, Group 2 next week, and
so on. Weeks with an assembly are skipped by themselves, and any other week can
be skipped by hand (see [Groups take turns](#groups-take-turns)).

This is separate from the **Service Schedule** (cart group, weekday group lead,
first-week afternoon lead) and from **field-service reports** (monthly
publisher activity). The Service Schedule's Cart group and First-week
afternoon lead, its export and its settings are unchanged: a Cart Witnessing
or Afternoon Witnessing meeting here is a meeting with a place and a time,
not an entry in that schedule.

The shared contract is `contracts/fixtures/mobile-field-service-meetings-v1.json`;
the routes and every rule are described in
[MOBILE-API.md](MOBILE-API.md#meetings-for-field-service).

## Who manages them

Accounts with `clm_manage_field_service`, for their own groups only:

- Coordinator, Service Overseer and Secretary hold every active group, so they
  manage every group's meetings.
- A Group Overseer manages only his groups' meetings. He sees the whole
  congregation's meetings, read-only.

A save must be allowed both for the group the meeting is stored in and for the
group it is saved to, so nobody can take over, or move a meeting into, a group
they do not manage. A change that removes or brings back another group's
meeting as a side effect needs that group too: retiring a weekly meeting, or
moving it to another weekday, when one of its dates was given to another
group; and removing such a date, which brings the weekly meeting back
(403 `group_forbidden`; retired groups are not checked). The managing screens
list only the manager's groups. Meetings of retired or merged groups never
show; combining two groups moves the meetings to the group kept.

A meeting whose groups take turns, and every date of it, is changed only by
someone who looks after every group, whatever group a date shows: skipping or
holding one date moves everyone's turn. A Group Overseer sees it and all its
dates, with every group's name, but cannot change anything of it, not even a
date for which his own group was chosen (403 `group_forbidden`).

To choose a conductor, every manager, a Group Overseer included, sees the
names, groups and appointments of all the congregation's active elders and
ministerial servants (his own groups' brothers first).

WordPress shows them under **Field Service Meetings**. Administrator phones
use the existing `field-service:read` and `field-service:write` scopes (no new
scope); the Android app shows its screen when `GET /schedule` or
`GET /field-service` says `canManageFieldServiceMeetings`. A Group Overseer's
usual territory-only phone has the field-service scopes but no
`schedule:read`, so it learns this from `GET /field-service`.

## What is stored

| Table | Holds |
| --- | --- |
| `clm_field_service_meeting_arrangements` | One row per repeating meeting: group, ISO weekday, `HH:MM` start time, location (1–120 characters), optional conductor, encrypted details, row version. Since schema 1.0.68: `meeting_type` (`midweek`, `cart_witnessing` or `afternoon_witnessing`), `repeat_kind` (`weekly` or `monthly`) and `month_week` (0 for weekly; 1 to 4 for the first to fourth, 5 for the last such weekday of the month). Since schema 1.0.93: `group_turns_start_date`, the first turn while groups take turns; the meeting then has `group_id` 0 |
| `clm_field_service_meeting_occurrences` | One row per changed or cancelled date of a repeating meeting (unique per meeting and date), and one per one-off meeting; each keeps its own complete values, and `details_changed` says whether it changes more than the status. Since schema 1.0.68: `meeting_type`, a one-off's own type, or a copy of its meeting's type that is kept equal to it from today on (a past date keeps the type it had). Since schema 1.0.93: `turn_moves_on`, read only where groups take turns: 1 on a cancelled date moves the turn on to the next date, 0 means its group misses the turn; there `group_id` 0 means whoever's turn it is, and a group's id that it was chosen for the date |
| `clm_field_service_meeting_rotations` | Since schema 1.0.66: the brothers who take turns on a repeating meeting, one row per brother (`arrangement_id`, `position`, `participant_id`); the first turn is the arrangement's `rotation_start_date` |
| `clm_field_service_meeting_group_turns` | Since schema 1.0.93: the groups that take turns on a repeating Cart Witnessing meeting, one row per group (`arrangement_id`, `position`, `group_id`), in order from the arrangement's `group_turns_start_date`. Whose turn a later date is, is counted (`Field_Service_Group_Turns`), never stored |

A whole-congregation meeting is stored with `group_id` 0; there is no group
row for it. The upgrade to schema 1.0.68 only adds the columns: every meeting
that existed before reads as Midweek and weekly through their defaults, and a
stored value the plugin does not know is read the same way. The upgrade to
schema 1.0.93 only adds one table and two columns: no meeting that existed
before has groups that take turns.

The Zoom link (free text up to 500 characters) and location notes (up to 1,000)
are encrypted in `details_encrypted` (purpose `field_service_meeting.details`)
bound to the row id with no group, so moving a meeting never needs a rewrap.

- A date change starts from the weekly meeting's values. Removing it brings
  the weekly meeting back for that date; removing a one-off deletes it.
- A stored date has `detailsChanged` (column `details_changed`) when it
  changes anything other than the status: time, place, group, conductor, Zoom
  link or notes. A one-off always has it, and once set it stays set.
- Restoring a cancelled date: when `detailsChanged` is false the date was only
  cancelled, so the screens remove the stored change and the weekly meeting
  comes back with its current details. When it is true the screens save the
  date with status `scheduled`, which keeps that date's own changes (the
  conductor is checked again). A cancelled one-off is restored the same way.
  Every screen asks first and says which of the two happens.
- A change to a repeating meeting (time, place, conductor, Zoom link or notes)
  is copied into its coming stored dates. A date that was only cancelled takes
  all of it, so it shows, and comes back with, the meeting's current details.
  Since plugin 0.1.318 a date with changes of its own keeps only what is its
  own and takes over the rest: with another conductor chosen for one date and
  the meeting then moved from 08:30 to 09:15, he conducts at 09:15. Before that
  such a date kept everything it had. A value counts as the date's own when it
  differs from what the meeting had before the change; for the conductor, from
  the brother the meeting had for that very date. A date given to another
  group, a one-off, past dates and a changed date already held today keep theirs, and so do a Zoom link and notes
  that cannot be decrypted.
- A brother who conducts one date only gets no notice about the repeating
  meeting. Since plugin 0.1.318 he is told when his date starts at another time
  because the meeting changed, or is gone because the meeting was retired,
  became Cart Witnessing or is no longer held that day. A brother
  who is taken off the meeting and still has one of its dates is told that
  this date stays his.
- Retiring a repeating meeting removes it and all its stored dates, past ones
  included. Moving it to another weekday removes its stored dates from today
  on; changing only whether it is weekly or monthly, or the week of the
  month, removes only those that are no longer dates of the meeting (see
  [Changing when a meeting repeats](#changing-when-a-meeting-repeats)).
  One-off meetings are not affected.
- If the stored Zoom link and notes cannot be decrypted (for example after a
  restore with other keys), the meeting is listed without them and can still
  be cancelled or changed. On the weekly meeting, or on a date already
  changed, saving only one of the two is refused (409 `details_unreadable`)
  so the other is not lost: enter both again. A first change to one date
  starts from empty details instead, because the weekly meeting's own are
  left as they are; re-enter them on the weekly meeting to fix every date.
- Every write increases the row's `row_version`, and a change or removal must
  name the version it read (409 `stale_row`).

## Types

Every meeting is **Midweek**, **Cart Witnessing** or **Afternoon Witnessing**.
The managing screens list the repeating meetings under those three headings,
in that order; the list of coming dates stays one list in date order with the
type on each date, and a publisher's Overview shows the type on each meeting.

- A repeating meeting's type is chosen on the meeting. Every date of it has
  that type: one date cannot be another type (400 `invalid_request`). To hold
  another kind of meeting on a day, cancel that date and add a one-off.
- Changing a meeting's type changes its stored dates from today on. Past
  dates keep the type and the conductor they had, so only the groups of the
  coming dates are checked: a past date given to the whole congregation or to
  another group never stops its own group's overseer changing the type.
- A one-off has its own type, which can be changed.
- Midweek and Afternoon Witnessing follow the same rules. A meeting saved
  with no type is Midweek, which is what every meeting was before 0.1.219 and
  what an older app still adds.

### Cart Witnessing

For a group going out together. Shifts that approved publishers book for
themselves are on another page: [Public witnessing](PUBLIC-WITNESSING.md).

A Cart Witnessing meeting names only the group, the time and the place.

- It is for **one group**, or its [groups take turns](#groups-take-turns) when
  it repeats. "Whole congregation" is not offered, and a save
  that asks for it is refused (403 `group_forbidden`: "Cart Witnessing is for
  one group. Choose a group, not the whole congregation."). On the screens a
  whole-congregation meeting switched to Cart Witnessing shows no group
  chosen and asks for one; it is never moved to a group by itself.
- It has **no conductor** and no brothers who take turns. A save that names
  one is refused (409 `conductor_not_eligible`: "Cart Witnessing has no
  conductor. Only the group is chosen."), so the rule is never hidden by a
  save that seems to work. Saying "no conductor" is accepted.
- These rules follow the meeting's type as it is stored, not what a save
  happens to send, so an older app that sends no type is held to them too.
- Changing a meeting to Cart Witnessing removes its conductor, its brothers
  who take turns and the conductors chosen for its changed dates from today
  on. In the form,
  choosing Cart Witnessing by mistake and choosing the old type again loses
  nothing; only saving does.
- A meeting cannot become Cart Witnessing while one of its dates from today
  on is for the whole congregation (403 `group_forbidden`: "A date of this
  meeting is for the whole congregation. Change that date first."). Give that
  date back to the group, or remove it, first.

## Monthly meetings

A repeating meeting is held **weekly** (every Saturday) or **monthly**: once
in every calendar month, on the first, second, third, fourth or **last** such
weekday (first Saturday of the month). There is no "fifth": every month has
exactly one first to fourth and one last such weekday, so a monthly meeting
is held exactly once a month.

The date in a month is found from the month's own first or last day, never by
adding a month to the previous date (30 January plus a month is 2 March,
which would skip February):

- first to fourth: the first such weekday on or after the 1st, plus one week
  for each further position;
- last: the last such weekday on or before the month's last day.

Months are counted as whole numbers, December going on to January of the
next year. One class, `Field_Service_Meeting_Pattern`, computes every date
and every turn for weekly and monthly meetings alike; the Android app and the
WordPress page follow the same rules and are tested with the same examples
(the contract fixture's `monthly` section).

- The managing screens list six weeks. Two dates of a monthly meeting are at
  most five weeks apart, so every monthly meeting always has a date in the
  list, where it can be changed or cancelled.
- A publisher's Overview lists the next 14 days, so a monthly meeting appears
  there from 13 days before; the PDF is the long view.
- A date that is not a date of the meeting cannot be changed or cancelled
  (400 `invalid_weekday`, for weekly and monthly meetings alike).

### Changing when a meeting repeats

- **Another weekday:** the meeting's stored dates from today on are removed,
  as none can fall on the new day.
- **The same weekday, but weekly instead of monthly, monthly instead of
  weekly, or another week of the month:** only the stored dates that are no
  longer dates of the meeting are removed. A date that was cancelled or
  changed and is still a date of the meeting stays cancelled or changed. For
  example, "every Saturday" becoming "first Saturday of the month" keeps a
  cancellation already made for a first Saturday and removes what was stored
  for the other Saturdays.
- Either change needs the manager to look after every group that holds one of
  those coming dates (403 `group_forbidden`).
- Brothers who take turns keep their order: the first turn moves to the
  meeting's next date and the brother who was due next stays next.
- Dates before today are history and are never touched.

## Conductor

Optional, and never on a Cart Witnessing meeting. When one is named he must be
an active brother who is an elder or ministerial servant (of any group), a
member on the date (joined by it, not left before it), and not away on it for
the whole week, the same away reading as the Service Schedule's weekday lead.
A repeating meeting is checked against its next date on or after today, and
again when the weekday, the repeat or the week of the month changes. A
cancellation never checks him, and an edit that keeps the conductor and the
date is not checked again.

## Whole congregation

Choose **Whole congregation** as the group of a weekly meeting or a one-off
meeting. Only the Coordinator, Service Overseer and Secretary, who look after
every group, see that choice and may add, change, move, cancel or remove such
a meeting (403 `group_forbidden` for anyone else). A Group Overseer sees them
in his lists, marked "Only the Coordinator, Service Overseer or Secretary can change it". A group's
meeting may be moved to the whole congregation, and back, by someone allowed
both. Combining or deleting groups never touches them.

Android apps before 0.47.0 do not know this, so the server lists
whole-congregation meetings to the managing screens only when they ask for
them (`wholeCongregation=1`); older apps simply do not see them.

## Taking turns

Under **Conductor** choose **One brother** or **Take turns** (Midweek and
Afternoon Witnessing meetings, weekly or monthly; never Cart Witnessing).
Taking turns needs 2 to 12 different elders or ministerial servants, in order,
and the date of the first turn (by default the meeting's next date; a date
that is chosen must be a date the meeting is held, 400 `invalid_weekday`).
Each meeting, by the calendar, the next brother in the list conducts: one
brother each week for a weekly meeting, one each month for a monthly one. A
cancelled week or month still uses that brother's turn, so the order never
slips. Each brother is checked when
the list is saved (active, appointed, a member on the first turn, or on the next meeting once the first turn is past), but not for
being away. Dates before a first turn that is still ahead have no conductor
yet.

A brother who is away on his date is **not replaced automatically**. The
meeting lists show the date's brother and "Away — change overseer"; use
**Change overseer** (below) for that date. Since plugin 0.1.312 this is said
for every conductor who is away, not only one who takes turns. A change to one
date of a rotating meeting starts from that date's brother. Publishers'
Overviews show no conductor for an away brother's date until it is changed.

Choosing **One brother** (or no conductor) again ends the turns; an older app
that names one conductor does the same. If the meeting moves to another day,
or changes between weekly and monthly, or to another week of the month, the
first turn moves to the meeting's next date and the brother who was due next
stays next; a meeting already held earlier today counts as held. Looking at
another choice in the form and going back to the stored one changes nothing. Adding,
removing or reordering brothers while keeping a first turn that is already
past works the same way: the first turn moves to the next meeting and the
brother who was due then stays next (if he was taken off, the next brother
after him who is still on the list). Choosing a new first-turn date keeps the
list exactly as saved. Retiring the meeting removes its list.

## Groups take turns

Since plugin 0.1.334 (schema 1.0.93, app 0.98.0). On a repeating Cart
Witnessing meeting, weekly or monthly, choose **Groups take turns** instead of
one group: 2 to 12 different active groups in order, and the date of the first
turn. Only the Coordinator, Service Overseer and Secretary can. Midweek and
Afternoon Witnessing meetings and one-offs have no such turns.

**Turns are counted, not stored.** Each date that is held uses a turn, and the
next date is the next group's. A date that is skipped is nobody's, and the
group whose turn it was goes on the next date instead, so nobody loses a turn
to an assembly:

| A date | Who goes | The turns after it |
| --- | --- | --- |
| is held, also at another time or place | The group whose turn it is | Go on |
| has another group chosen for it | The chosen group | Go on as if the first group had gone. Nobody else's turn moves |
| is skipped by hand | Nobody | Every later turn comes one week later (the default), or the group misses its turn and the later turns stay (`turnMovesOn` false) |
| is in a special week and nothing is stored for it | Nobody | Every later turn comes one week later |
| is in a special week and is held anyway | The group whose turn it is | Go on |

- **A special week** is one in which an event cancels that part of the week's
  meetings: the weekend meeting for a meeting on a Saturday or Sunday, the
  midweek meeting for one from Monday to Friday. An assembly on Sunday skips
  the Saturday before it. The event's own choice counts, then the setting for
  its type. A circuit visit never skips a week, but every event of the week is
  named beside the date, so it can be skipped with one tap.
- **Only a date with nothing stored is skipped by itself.** "Hold it anyway"
  stores the date as scheduled, and it is held whatever events are added later.
- **There is no meeting before the first turn**, and a stored date before it or
  on another day is not listed anywhere.
- The managing screens show the next 13 dates (6 of a monthly meeting) under
  **Whose turn**, whatever range is listed.
- **Groups that change.** A deactivated group has no turn and keeps its place
  for when it is active again. A date it was chosen for reads as whoever's turn
  it is. A listed group cannot be deleted. When two groups are combined, the
  group kept takes the old one's place, or the earlier place when both were in
  the list. A list may be left with one group; that group then goes every time.
- **A stored date** starts from the meeting's values and follows the meeting's
  later changes, also when a group was chosen for it. Whether it counts as
  changed is worked out afresh on each save: with the meeting's own time,
  place, link, notes and no chosen group it does not. A date that is given back
  to whoever's turn it is, with nothing else of its own, is no longer stored
  (except in a special week, where the stored date is what holds the meeting),
  so an assembly entered later skips it like any other.

**What is over never moves a turn to come.** The stored first turn is moved
forward to the meeting's next date, with the list turned so that the group due
then is first: hourly (`Field_Service_Meetings::roll_group_turns()`), on every
save of the meeting or one of its dates, when groups are combined, and just
before a group is made inactive or active again. Every
read counts as if that was just done, so nobody sees a difference, the row
version stays as it is and nothing is written to the audit log. Only a group
that is made inactive or active again raises the row version: who went before
can then no longer be read back from the list, so a form that was opened before
is refused (409 `stale_row`) and takes the newer list. After it, an
event removed from last week or a group deactivated today changes nothing that
is past. A date before today can no longer be
changed or skipped (400 `invalid_weekday`: "That date is over. If its group
should still get a turn, move the group to the top of the list on the
repeating meeting."). Nor can one before a first turn that is still ahead
("There is no meeting before the first turn.").

**On the day itself** a meeting that has begun has used its group's turn. From
then on the form shows the next date as the first turn, with the group due then
at the top. A list saved from a form that was opened before still begins with
today's date: when it begins with the group that went today, that turn is used
and the next group is due next; any other list starts at the next date, exactly
as it was sent. The same holds on later days for a form or page that was opened
before the meeting: a list that begins with the groups that went last goes on
after them, and any other starts at the next date. That is also so when the
form moves the meeting to another day. A new meeting whose first turn is over
starts at its next date too, and so does a list for a meeting none of whose
groups is active. A date with a time of its own begins
at that time.

**Two people at once.** Skipping an earlier week, or an event that is entered,
gives the later dates to other groups without changing those dates. So a skip,
a hold and an undo say whose turn the person was shown (`turnGroupId`). When it
is another group's turn by now, or the meeting no longer has that date, nothing
is saved (409 `stale_row`) and the screen loads the list again. A form of the
meeting that is refused this way in one of the apps keeps a list the person
changed. It keeps the first turn of that list only when the stored one moved on
because a meeting was held, not when someone else chose another date or day.
When the groups themselves are others by now, the newer list is taken.

**After a rollback.** A plugin from before 0.1.334 does not know the turns: it
leaves their rows behind when it retires such a meeting or gives it to one
group. The hourly job removes rows without such a meeting, and combining groups,
switching one off and retiring a meeting skip or clear them.

The count always needs every stored date and event since the first turn, not
only the range a screen asks for. If there were ever more than can be read at
once (1,000 dates or 200 events) the request is refused (400 `range_too_long`)
instead of counting from some of them.

**Starting and ending the turns.** When a meeting of one group gets turns, its
stored dates from today on go along: a date of that group becomes whoever's
turn it is, a date given to another group keeps it, and a cancelled one moves
the turn on. When the turns end, with one group again or another type, the
save must name the group (400 `invalid_request`), and every stored date without
a chosen group becomes that group's, past ones too.

**Another day.** When the weekday, the repeat or the week of the month changes
and no new list is sent, the group that is due next stays next and goes on the
first date of the new day; a meeting that already began today counts as held. A
first turn that was chosen to be later than the meeting's next date stays a
first turn: it moves to the first new date on or after it.

## Change overseer for one date

Since plugin 0.1.312 (Android app 0.86.0). For a brother who can't come once:
**Change overseer** is on every repeating meeting, on each coming date and on
one-off meetings, in WordPress, in the web app and in the Android app. On a
repeating meeting, choose the date (the coming six weeks are listed with who
has them, from the first meeting that has not started) and then the brother;
on a date, only the brother. A cancelled date
and Cart Witnessing have no such button.

- **Only that date changes.** Nothing but the conductor is saved, so the
  date keeps its time, place, link and notes.
- **The order of the brothers never changes.** With turns A, B, C and B away
  once, the date goes to the brother chosen, C still has his own week, and B's
  next turn comes when it always would. Nobody moves up, and nothing is made
  up later. (Tests: `FieldServiceConductorNoticesTest`, and `changeOverseer`
  in the shared fixture.)
- **Back to weekly** (or monthly) on that date gives it back to the brother
  whose turn it is.

## When the conductor can't make it

Since plugin 0.1.312 a brother sees every meeting he conducts on his own
Overview, also when it is another group's, with **Can't make it?** until three
days before. A publisher finds the meeting under **Coming up** and an
administrator under **Your own week**. The Android app has the button under
the row; in the web app, tap the row first. It is the notice "Can't do this
part?" sends for any other part, and it takes nobody off: he stays the
conductor until someone else is chosen.

- It goes to those who plan every group's meetings: the Coordinator, the
  Service Overseer and the Secretary. In the apps they see it under
  **Requests**, with **Change overseer** on his date. In WordPress it is on the
  Overview under "Notices from publishers", and the overseer is changed under
  Field Service > Meetings. A Group Overseer's account does not see it.
- He can take it back ("I can do it after all") until a week before.
- On a date he is away on, the meeting is not listed as his: another group's
  is left out, and his own group's shows no conductor.
- Once another brother has the date, or it is cancelled, the notice is hidden.
  A notice is about one day: when a one-off moves to another day, it no longer
  applies, and he can send a new one.

## What publishers see

Each publisher's Overview (Android and the iPhone/iPad web app) lists their
own group's meetings, the whole congregation's and, since plugin 0.1.312, those
they conduct in other groups, for the next 14 days from
`GET /assignments` (`fieldServiceMeetings`): the type, date, time, place,
conductor, Zoom link and notes; cancelled dates say so. Monthly meetings are
listed there like any other date, on every app version. A Cart Witnessing
meeting has no conductor line. Since plugin 0.1.310 the row of a meeting the
publisher conducts himself starts with "You conduct" and has the dark day of
his own parts, also when a change to that one date gave it to him
(`youConduct`; the conductor's id is never sent).

Where groups take turns, a publisher sees a date only when his own group goes:
the group chosen for it, else the one whose turn it is. A date skipped by hand
is shown to that same group as cancelled. One that is skipped by itself is not
shown at all.

## Schedule PDF

**Export PDF** on the WordPress page, and in the Android app, makes a PDF of
the coming meetings of one, two or three months, starting this month or one
of the next five.

- One section for each type that has a meeting, in the order Midweek, Cart
  Witnessing, Afternoon Witnessing; each row has the date, time, group and
  place, and (except for Cart Witnessing) the conductor. A sheet of several
  months starts each month with its name.
- **It only looks forward.** No date before the congregation's today is
  printed, and past months are not offered (a period that is already past is
  400 `invalid_period`). The plugin does not record when a meeting began or
  who really conducted, so an earlier date would be made up from the meetings
  as they are now: a meeting added yesterday would be printed for all of last
  month. When this month is chosen part-way through, a line under the title
  says from when ("From 20 January 2027").
- **It holds what the person's own screen holds.** A Coordinator, Service
  Overseer or Secretary gets every group; a Group Overseer gets his own group
  or groups and the whole congregation's meetings. An account with no active
  group gets no sheet, not even the whole congregation's meetings: it is
  refused with 403, as the Field Service Meetings page itself is
  (`clm_group_scope_required` in WordPress, `forbidden` on a phone).
- A cancelled date stays on the sheet, marked "Cancelled". When the brother
  whose turn it is is away, the conductor is left empty; no other name is
  printed.
- Where groups take turns each date has the group that goes. A date whose turn
  moved on has no group: "Not held" is printed in its place, with the week's
  events when one of them cancels it ("Not held: Circuit assembly"). A date
  whose group misses its turn is marked "Cancelled" like any other.
- Zoom links, location notes and how a meeting repeats are never printed.
- A period with no meeting gives a sheet that says so.

The file is `clm-field-service-meetings-YYYY-MM.pdf`, or
`…-YYYY-MM-to-YYYY-MM.pdf` for several months. A phone uses the existing
`field-service:read` scope and the shared allowance of 20 PDFs in 15 minutes;
both exports are audited (`field_service_meetings.schedule_pdf`,
`mobile.field_service_meetings.schedule_pdf`) with the month, the number of
rows and the size only.

## Start time

A start time is stored and sent as `HH:MM`. A save also accepts `8:30`,
`8.30`, `8h30`, `830` and `0830` and stores `08:30`, because some phone
keyboards for numbers have no ":" key. App 0.59.0 asks for the time in a small
dialog with one box for the hours and one for the minutes.

## Older apps

Android apps before 0.59.0 (0.57.5 to 0.58.1) keep working with plugin
0.1.219, with limits that only app 0.59.0 removes. They send only the keys
that changed and never a type or a repeat.

**Field service meetings (the managing screen)**

| Case | What happens on an older app |
| --- | --- |
| Monthly meetings | Not listed: neither the meeting nor its dates. It cannot be changed or cancelled from that phone; WordPress or an updated phone can |
| Adding a meeting | Only a Midweek meeting, weekly or one-off. The same meeting can be added again as weekly or one-off although it already exists as monthly; WordPress cannot know and accepts it |
| A weekly or one-off Cart Witnessing or Afternoon Witnessing meeting | Listed like any weekly meeting or date, with nothing to tell the types apart; a Cart Witnessing meeting shows "No conductor chosen yet" |
| Changing a weekly meeting of any type (time, day, place, group) | Saved; the stored type and repeat are kept |
| Choosing a conductor, or brothers who take turns, for a Cart Witnessing meeting or one of its dates | Refused; the app says "That brother can't conduct on this date. Choose someone else, or no conductor." Nothing is saved. Choosing "No conductor" again is accepted |
| Moving a Cart Witnessing meeting to Whole congregation | Refused; the app shows WordPress's sentence |
| Cancelling or changing a date of a Cart Witnessing meeting (time, place) | Saved; the date stays Cart Witnessing |
| Reaching the limit of 60 meetings | Monthly meetings count although that app does not list them; its message speaks of "weekly meetings" |
| Typing a time without ":" | "830" and "8.30" already become "08:30" in that app; WordPress now accepts them too |
| A list loaded before a meeting became monthly (the same for a WordPress page left open): Edit or Retire | Refused with "Someone else changed this. Refresh and try again.", because every save of a meeting raises its row version; after the reload the meeting is gone from that list |
| The same older list: Cancel or Change a date | Refused the same way when that date is no longer a date of the meeting, and the list reloads. When the date happens to be one of the monthly dates, that date is changed, which is what was asked |

| A meeting whose groups take turns (apps before 0.98.0) | Not listed, and neither is any date of it, also one with a chosen group: that app would show it as one group's. WordPress, the web app or an updated phone can change it |

**Overview (every publisher on an older app)**

| Case | What happens on an older app |
| --- | --- |
| Monthly meetings | Shown as ordinary dates when they are within the next two weeks |
| The type | Not shown: every card is headed "FIELD SERVICE" |
| Cart Witnessing | The card shows the line "No conductor chosen yet", because that app always prints a conductor line |
| A manager | Sees a monthly meeting on his own Overview but not under Field service meetings |
| Groups that take turns (apps before 0.98.0) | Each date is on the Overview of the group that goes, as an ordinary Cart Witnessing date |

None of this can be changed from WordPress without a new kind of answer, which
is what app 0.59.0 asks for (`monthly=1`) and app 0.98.0 for groups that take
turns (`groupTurns=1`).

**App 0.59.0 on a plugin before 0.1.219** adds and changes Midweek weekly and
one-off meetings as before, because it sends no new key for them. A save that
needs a type, a monthly meeting or the PDF is refused by the older plugin, and
the app says to update the WordPress plugin. Update the plugin first.

## History and privacy

A publisher named as conductor on a weekly meeting, in a list of brothers who
take turns, or on any stored date, past dates included, cannot be deleted (`participant_has_history`, like other
history). Choosing another conductor for the weekly meeting also changes its
coming dates that had the same one, but a date with another conductor, a
one-off, and every past date keep the conductor they had, and the screens list
only dates from today on. So:

- For the weekly meeting and its coming dates, choose another conductor (or no
  conductor) on the meeting and on each coming changed date or one-off, or
  remove those dates.
- Past dates are the record of who conducted. Do not delete the publisher:
  untick Active or set his leave date (he then drops out of every list and can
  no longer be chosen), as WordPress suggests when it refuses the deletion; a
  privacy request follows the congregation's documented process. Retiring the
  weekly meeting would remove the reference too, but it also removes every
  changed or cancelled date of that meeting, so keep that for a meeting that
  has really ended.

A group that has meetings cannot be deleted, only deactivated. Audit events
record ids, dates and statuses, how many groups take turns and whether a
skipped date moved the turn on, never a name, the Zoom link or notes. See
[PRIVACY-SECURITY.md](PRIVACY-SECURITY.md).

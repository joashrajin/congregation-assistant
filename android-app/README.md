# Congregation Assistant for Android

Native Android companion for the WordPress Congregation Assistant plugin. The
participant experience shows midweek meetings, support duties, service
assignments, weekend public talks, and the linked person's own assignments.
The schedule shows each week's support team once, for both of its meetings:
one **Support team** card, each role on one row, and a role for one meeting
only marked with it (for example "Thursday meeting only"). The Overview and
reminders still list a support duty per meeting. An editor's support changes
follow the support roster's own archive and rights, which the plugin sends for
each week from 0.1.191, not the meeting schedule's; a cancelled week's kept
roles, and the holder of a role disabled in WordPress's settings, can only be
cleared.
While the first load has nothing to show, a thin bar under the loading line
fills as the connection, the saved copy, the schedule and this phone's own
assignments each finish. When only the rest of that load is left, or the
connection is still being read, the bar runs without a share. A saved copy
still replaces the line at once, and with Android's animations off the bar
does not travel on its own. Since app 0.102.0 that load shows its first answers
at once: the schedule, this phone's own assignments and the notices take the
place of the line (or of the saved copy) while the rest is still on its way.
A privacy notice that waits to be read still comes before all of them.
Until the load ends the app says that it loads and the schedule can't be changed,
as in any refresh, and the phone's rights and tabs, and the notices that wait for
approval, wait for that end too. If the profile, the schedule or the assignments
can't be read, everything waits for the end, which says what went wrong; notices
that can't be read are only left out.
As the app opens it reads the connection saved on the phone, and its
reminder settings, off the main thread (Android's Keystore can take seconds on
a cold start). Meanwhile it keeps its first frame back, so Android's own
start-up screen with the app's icon stays up (Android 12 and later; 0.43.2
drew a plain background at once instead, which ended that screen early). After
2 s it draws anyway: the mark with "Checking the connection…" until the
connection has been read. A connect link, a
notification tap or a return to the app meanwhile is kept until then, and
pairing waits for it. After an update, Android 17 starts the app again with
whatever first opened it, without saying that it comes from Recents. Since app
0.97.1 `MainActivity` recognises that (System UI, on a cleared task), so a
connect link used long ago no longer says that the phone is already connected,
and an old notification no longer opens its page again. `app/src/main/baseline-prof.txt` has Android compile the
app's own code when it is installed.
The **Overview** opens with the person's next part in a navy header. Right
under it, on everybody's Overview, are up to three notices of the notice board:
those not yet opened on this phone, in amber (one whose title, text or files
were changed since counts as not opened, and the person's own never count), then
the pinned one, which stays until it is unpinned or ends. That one stands open,
with its whole text and its files, unless it is for the elders alone; a tap closes
it until the next visit, or until the app was away for half an hour. A tap opens
one of the others there; it keeps its place until the person leaves
the Overview. **To do** follows only when a month's field service report is
due, when there is a question or a note about notifications, or when some
assignments could not be read. **Coming up** is one list by
date: their other parts, the next public talk, their group's meetings and
visits, the public witnessing shifts they booked (opening one shows its address
and **See all shifts**), special events and their group's hall cleaning, five of
them until **See all**, and always what is their own this week (parts, field
service meetings they conduct, which the row then says, booked shifts,
hospitality they give, hall cleaning and shepherding visits); with
nothing assigned in the next 3 months it has the next
midweek meeting too. It comes from what the app already loads. The rules, with
worked cases the web app is tested with too, are in
`contracts/fixtures/mobile-overview-coming-up-v1.json` and
`mobile-overview-notices-v1.json`. An
administrator's Overview, also on a phone linked to nobody, opens with what
**needs you** instead (what waits, with its number, each row opening its
page; for the Coordinator and the Secretary also the notices to approve), then
this week's meetings with the parts nobody has, and the person's own week when
the phone is linked to a publisher. **Reports missing** has
**Hide until next month** for everyone but the Secretary, whose work the
congregation's reports are; this phone remembers the month, and **More** still
says how many are in. A number that is not known
is never shown as zero, and one that was changed on this phone is not shown,
here or on More, until it has been read again. Opening More asks once more for
what the last load did not get. Tapping an assignment on the **Overview** opens the schedule on its week, scrolled to that
part or support role, which is highlighted for a few seconds and takes the
focus, so TalkBack starts on it; the next meetings open at the meeting or talk,
and hosting a visiting speaker opens at the talk. Back from a page the
Overview opened, it is where it was left; its button in the bar starts it at
the top.
The bottom bar has at most five places: **Overview**, **Schedule**,
**Service**, **Maps**, **People** and, always last, **More**, each only on a
phone that has it. On a phone with all six, Service gives way and Field
service is the **Reports** row of More. **More** lists everything else under
the same headings in the same order on every phone, as in the web app
(`contracts/fixtures/more-order-v1.json`): **Meetings**, **Field service**,
**Congregation**, **For you** and **This app**; a heading with nothing under it
is left out. Each row has what is known about it now (how many requests wait,
how many notices are up, whose turn it is to clean the hall), never a name.
Under **For you** are **Away dates**, **Talk outlines**, **Pioneer hours** and
**Emergency info** (the person's own family), when WordPress offers them; an
administrator linked to a publisher also has **My report**, which opens the
form of the month that is due, or the report as it was sent, and **Auxiliary
pioneer**, which opens the application, or says why there is none to send. A
publisher has those two on the Service page, and under **This app** also
**Reminders** and **Text size**, which open Settings there. **Notice
board** has every notice for the person, opened or not, and the Coordinator and
the Secretary post, edit, pin and turn off notices there. Since app 0.90.0
(plugin 0.1.322) every elder can write for it too, the Service Overseer among
them, who could post at once before: **Write a notice**, or **Change** on a
notice, and **Send for approval**. What is sent stands under **Waiting for
approval** until the Coordinator or the Secretary taps **Approve** or **Not
approved** there; until then only they and its author see it, a notice keeps
its old text, and the author can take theirs back. An elder's form has no pin
and no way to turn a notice off. Since app 0.95.0 (plugin 0.1.330) a new notice
brings its own documents and pictures, as on the Coordinator's phone, and then
needs no text; whoever approves opens them there first. Since app 0.96.0 an open
notice shows its pictures and the first page of its PDFs in place of their names
(`NoticeFileViews`), up to 2 MB, read one at a time and kept in memory only, except those of the
pinned notice, which the saved copy keeps encrypted (since app 0.101.2). A change leaves the files
of its notice as they are. The app holds picked files in memory only: when
Android closes it in the background, the form comes back with the text, names
the files that have to be added again, and says when the notice may have been
sent already. Since app 0.93.0 (plugin 0.1.328)
**Not approved** has room for a reason, which the author reads under
**Answered in the last 30 days** with the text and files they sent, and **Revise and
resend** opens them in the form again, until it says **Sent again**. That
list starts open while one of the person's own is still to be corrected. What
any of them has typed on this page stays while another screen is open, until it
is sent or discarded, and a change to one notice stays when another one is
opened; when its notice goes off the board, what was typed is a new notice. The app asks WordPress for this list
(`GET /messages/proposals`) only when the notices say that this phone sends or
approves, and keeps it in memory only. With an older plugin the page is as it
was. **Attendance** never has a place in the bar: it is a row of More
under **Meetings** for everybody WordPress lets open it. On an administrator
phone it says **To enter** while a meeting has no count; on a publisher's phone
it is there for an elder and, since app 0.82.0 (plugin 0.1.307), for a hall attendant or sound operator, who
enters the counts of this week and last week only. A count that was typed and
not saved stays while the app is open, also on another screen, until it is
saved or discarded, WordPress has another one for that meeting, or the
connection or the access ends; it is in memory only. **Public witnessing**
(since app 0.83.0, plugin 0.1.308) is a row of More too, only for a publisher
approved for it: after **Notice board**, or under **Field service** on an
administrator phone. It says how many shifts they have booked.
**Maintenance** (since app 0.101.0, plugin 0.1.346) is a row of More for the
Kingdom Hall Contact, the Assistant, the Coordinator, the Secretary and
whoever has a task card. **My tasks** opens a card: its items are ticked,
helpers asked for and the work reported as completed; after that only a
manager can change the ticks, until it is recorded. **Manage** has what is due,
with a planned month that was not done first, as **Overdue** with its month,
until the card is done or a manager skips that month. A card somebody has says
so, and is opened there instead of given out again; on its page a manager can
cancel the assignment. Changing the team stays in WordPress. A helper request is
approved with a list of names, as one with only a note names nobody. Cards are
added and imported in WordPress only, and with none the page says so.
**Field service meetings**, on the phone of whoever arranges them, has the
repeating meetings by type and the dates of the next six weeks. Since app
0.98.0 (plugin 0.1.334) the groups can take turns at a repeating **Cart
Witnessing** meeting. Whoever manages every group (the Coordinator, the Service
Overseer and the Secretary) chooses **Groups take turns** under **Who goes** in
its form, puts the groups in order and picks the first turn. The meeting's card
then says who goes next, and **Whose turn** (`FieldServiceGroupTurns.kt`) lists
its coming dates, also those after the six weeks, each with who goes and the
events of that week. There, and in the list of dates, a date is changed for once
(another group, time or place), skipped, or held after all; the question before a
date is skipped asks whether its group goes next time instead or misses its turn.
What was opened from **Whose turn** closes to it again. A group overseer reads the
turns and changes nothing. WordPress counts the turns; the app works out only the
first turn that the form suggests.
**People** has the **Directory**, **Families** (since app 0.99.0, plugin 0.1.336)
and **Emergency info**, each only for an account that may open it, with a
switcher above the page when there is more than one. **Families** is there only
for an account that may manage them: every service group, in the congregation's own
order, with its families, their members, who is the primary contact, who can
send reports, and who is inactive or has left. A family is added, changed and
deleted there. The page asks only for `/families`, never for an emergency record or
an invitation; the notes are read when a family is opened to change it. With an
older plugin it says that WordPress needs an update.
When the congregation asks its families to look at their emergency information
(`emergencyInfoRequest` in `/me`, also since app 0.99.0), the **Overview** of
whoever may correct the family's record has a card with its message, a part of
the list it scrolls with. Its button opens **Emergency info** over the Overview,
with every detail that is filled in;
there the person corrects it, enters it, or taps **Still up to date**, which is
offered only when there is a record, and the card goes at once, with the unread
Inbox item and its notification. A correction typed while somebody else in the
family only confirmed the record is saved over it; over changed details the form
starts again and says so. Tapping the
Inbox item opens the same form. The contracts are
`contracts/fixtures/mobile-families-v1.json` and
`mobile-emergency-info-request-v1.json`.
The app's main write is the monthly field service report: the **Field service**
page opens on the linked person's own
report for last month and this month, followed by everyone they may report
for: the rest of their family when an overseer ticked **Can send reports** for
them in the family's form (**People > Families**), and anyone a Secretary or Coordinator
allowed one to one (**Report for someone else**). Months the secretary has
recorded in WordPress are read-only. WordPress says when each month is due
(from the 1st of the next month in the congregation's time zone), so the
**Overview** asks for a report only for a due month that was not sent, and
this month, still running, is offered only as **Send early**. On an administrator phone the same page
then shows the reports of every group, the person's own group first, with
chips to narrow the list to one group (since app 0.68.0). A group overseer's
publisher connection keeps the other groups he manages behind **Show other
groups**. Those group reports open on the latest
month whose reports are due (last month), which WordPress names by the
same rule, and the month arrows reach any other month, this one included.
A group's overseer or assistant overseer sees his group's reports on his
ordinary publisher connection too (since app 0.63.0, with plugin 0.1.226),
with no WordPress account and no new scope: WordPress says in `/me` which
group he leads and checks it again on every request. He can share the
month's PDF and fill in a report only for a publisher who has not sent one,
for last month or this month (it is recorded as sent by him, with no
comments: anything else he tells the secretary directly); sent reports,
and older months, are read-only. On either phone the person's own row is
listed with their group and marked **You**. For a month that **My report** at
the top of the page can send or correct, the row is read-only and points
there; on an administrator phone it is changed like any other row in older
months and in months the secretary recorded. The group's
reports show only while the phone has a screen lock (a card asks for one
otherwise), stay in memory only, and are never in the saved copy. They are
read only while the Field service page is open, so opening the app waits for
nothing extra; losing the screen lock or the leadership also stops a report
PDF being prepared.
Since app 0.73.0 what is typed into a report and not yet saved or sent
stays while the app is open: turning the phone, scrolling or visiting another
tab no longer loses it. While group reports are unsaved a bar at the foot of
the page counts them, with **Save reports** and **Discard**, and changing
month asks first. A draft is dropped rather than sent when WordPress has
another report for that row by then, and all of them go with the connection:
on disconnect, when another connection takes over, and (the group's) when the
screen lock or the permission to see the group's reports goes. **Use my
pioneer log** changes only the hours of the open form, as the form is when
the log arrives. Drafts are in memory only, never in the saved copy.

Since app 0.70.0 (plugin 0.1.240) the Field service page has two more things
under **My report**, on a publisher or an administrator connection linked to a
person, with no new scope:

- **Pioneer hours**, for a regular pioneer (WordPress says so in `/me`
  with `pioneerHours`) and, since app 0.71.0, for an approved auxiliary
  pioneer (see below). For a regular pioneer it opens a screen with **This service year** and
  **Last service year**, the progress toward the yearly goal ("21 h 30 min of
  600 hours", what is left to go, and this month's "5 h of 50 hours"; hours
  and credit hours count together), and three views in one switch:
  - **Calendar** (shown first): one month as a grid of days, Monday first,
    with ‹ › to page through the service year shown (September to August).
    It opens on the congregation's month, or on August of last service year.
    A day shows its number, its time in short form ("2 h 30") and a small
    diamond when it has credit hours; today has a frame. A day to come is
    dimmed and cannot be tapped. Tapping a day opens the day form for it,
    filled in when the day has hours. Under the grid are the month's totals
    ("Hours 23 h 30 min · Credit 8 h"). TalkBack reads each day whole
    ("Tuesday 8 December, 2 h 30 min, credit 1 h", or "…, no hours").
  - **Table**: one row per month from September to August (Month, Hours,
    Credit) and a Total row, and the days of a month once it is tapped.
  - **Credit**: the credit hours of the service year shown by approved
    assignment (only those with time) with the total, then the days with
    credit hours, newest first (date, assignment, time, note); tapping one
    opens its day form. Without any it says "No credit hours yet. Add them
    with a day’s hours."

  **Add hours** (and a tapped day) asks for the day (today at first, never a
  day to come), hours and minutes, optional credit hours and minutes, and an
  optional note. Once credit hours or minutes are typed, **Assignment** asks
  what they were for: LDC (construction or maintenance), Bethel service,
  Assembly or convention work, Theocratic school, Hospital Liaison Committee
  or Other approved assignment. WordPress sends that list (`creditKinds`)
  and the app keeps its own copy for an answer without one. The choice
  starts on the assignment used most recently; with none chosen, **Save**
  waits and the form says "Choose the assignment for the credit hours." A
  kind from a newer plugin that the app is not told about shows as "Other
  approved assignment". The credit hours of one calendar month can be at
  most 55 hours together (WordPress sends `monthCreditLimitHours`; time in
  the ministry is not limited). Under the credit fields the form says what
  the month would hold after saving ("Credit this month: 5 h of 55 hours.").
  When that would pass the limit it says "Credit hours cannot be more than
  55 hours in a month." and **Save** waits, so nothing is sent; credit that
  is not more than the day already held can always be saved. WordPress
  checks again on every save, and its refusal is shown as it words it,
  after which the screen is read again. An older plugin sends no limit:
  the form then shows no such line and checks nothing. A day has
  one entry, which **Change** and **Remove** act on (**Remove** is in the
  day form too). A new day starts empty; a day that already has hours
  shows them and says saving replaces them. The congregation's date comes
  with every answer, and the open screen is read again when the app comes
  back to the front, so a screen left open overnight offers the new day.
  Only the pioneer's own devices read the log: it is not
  the monthly report, no administrator or group leader sees it, and the phone
  keeps it in memory only, while this screen is open.

  Since app 0.71.0 (plugin 0.1.269) a publisher who is not a regular pioneer
  has the same screen for the months they are approved to auxiliary pioneer
  in: an approved application, or continuous auxiliary service. WordPress
  says so in `/me` with its own key, `pioneerHoursAuxiliary` (never together
  with `pioneerHours`, and with no new scope), and only then does the app
  ask `GET /pioneer-hours` with `auxiliary=1`. Without that parameter
  WordPress answers as it always did, so older apps and regular pioneers
  are not affected; a regular pioneer's request never carries it. If a
  request sent without it is answered "no log" (a regular pioneer who has
  since become an auxiliary pioneer, also after "Credit hours are for
  regular pioneers only"), the app reads `/me` once more and asks again
  with `auxiliary=1` only if `/me` now says `pioneerHoursAuxiliary`. What is
  different for an auxiliary pioneer:
  - There is no yearly goal and there are no credit hours: the day form asks
    only for the time in the ministry and a note, the Credit view and the
    credit totals are not shown, and a day saved with no time says "Enter
    the hours for this day."
  - The calendar pages through, and the table lists, only the months that
    are approved. Hours can be entered only in those, up to today.
  - The card at the top shows the month on screen ("6 h of 15 hours", "9 h
    to go") with **Monthly goal**: 30 hours or 15 hours, as WordPress offers
    them (`monthGoalOptions`). Tapping the other one saves it
    (`PUT /pioneer-hours/goal/{YYYY-MM}`); the buttons wait while it is
    sent, and a refusal is shown on the screen.
  - A month the person is no longer approved for (for example, continuous
    service was ended) that still holds their own hours stays on the screen
    read-only: "You are no longer approved to auxiliary pioneer in this
    month. You can still read these hours and delete them." A day with
    hours opens to be read and has **Remove**; there is no **Change**, no
    **Add hours** and no goal to choose. Once its last day is removed the
    month is no longer shown. WordPress shows the time a former regular
    pioneer logged in the two open service years the same way (never their
    credit hours).
  - When WordPress refuses a save, a removal or a goal because the month is
    no longer approved (or because the person's standing changed), its
    sentence is shown and the screen is read again, as after the credit
    limit refusal.
  - An answer in a `mode` the app does not know (a newer plugin) is treated
    as "no Pioneer hours": the entry is hidden and nothing fails.

  Since app 0.70.6 the **Ministry Goal & Progress** card above it shows the
  same pioneer's running month from this log, in the screen's own words
  ("32 h 30 min of 50 hours", "17 h 30 min to go" or "Goal reached"). For
  that the page reads `GET /pioneer-hours` once each time it opens, is
  pulled down to refresh or comes back to the front, and only when `/me`
  says `pioneerHours` (once more if `/me` first says so while the page is
  already open, so the card never waits for a read nobody sent); it keeps just the month's total (the month, the
  minutes with credit time, the goal) in memory while connected, never the
  days or notes. Until the first answer the card says "Loading your logged
  hours…" and shows no figure; when the read fails it says "Your logged
  hours could not be loaded. Pull down to try again." (or "…could not be
  updated…" under a total read earlier), so an unknown total is never shown
  as 0. When a report was already sent for the running month the card shows
  the larger of the two, never the sum. With nothing logged this month, and
  for everyone else the card is shown for (someone the phone reports for, a
  special pioneer or field missionary, an auxiliary pioneer), it shows a
  sent report instead, named by its month ("November report: 62 of 50
  hours"): the newest month that has a report, else 0 against the first
  month listed. That month also decides whether an auxiliary pioneer's
  card (30 hours) is shown.

  Since app 0.71.0 the same rules hold for the phone's own approved
  auxiliary pioneer (`/me` says `pioneerHoursAuxiliary`). With time logged
  in the running month, and that month approved, the card shows it against
  the goal chosen for the month ("6 h of 15 hours", "9 h to go"); only time
  in the ministry counts. A report already sent for that month is shown
  instead when it holds more, against the same goal, never the sum. With
  nothing logged the card shows the sent report as before; a report for the
  very month a goal was chosen for is measured against that goal, any other
  auxiliary month against 30. A running month that is not approved (also a
  read-only one) gives nothing from the log. An auxiliary pioneer's card
  never says "Loading your logged hours…": until the log is read it shows
  what it showed before this version.
- **Auxiliary pioneer**, for a baptized publisher who is not a pioneer. **Apply
  to auxiliary pioneer** opens the "Application for auxiliary pioneer service":
  the month (next month, and this month during its first week, as WordPress
  offers them), a tick to serve continuously until further notice, the
  declaration to tick, the name and the date, and **Send**. The section then
  shows the application as **Waiting for approval** with **Withdraw**, and
  later **Approved** or **Not approved**; the Inbox says when it is answered.
  An approved month starts that month's report with **Auxiliary pioneer**
  ticked, on My report and, for a publisher with no saved report, on the
  group reports of an administrator or group leader. Nothing is sent by the
  tick alone.

On the Coordinator's, the Secretary's or the Service Overseer's administrator
phone, **More > Requests** lists the **Auxiliary pioneer applications** first:
those waiting, each with **Approve** and **Not approved** behind a question
that names the person and the month, then those answered in the last 60 days.
WordPress says with `/me` and the schedule (`canDecideAuxiliaryPioneer`)
whether the phone answers them, and checks the account's exact role on every
request, so such a phone has Requests even when its account schedules no part.
The count beside Requests on the More page adds the waiting applications to the
open notices. When WordPress could not read the notices, Requests stays with a way
to try again, and no number shows beside it. An application that asked for continuous service has
Continuous auxiliary pioneer ticked on the publisher's record when the approved
month starts: approving one for the current month ticks it at once, and one
for a month still to come answers "“Continuous auxiliary pioneer” will be
ticked on {name}’s record when {month} starts." When the record does not allow
the tick, the answer says to set it in WordPress. WordPress refuses to approve
an application whose publisher may no longer auxiliary pioneer, or whose month
is over, and says why; **Not approved** still answers it. An approver's own
application shows "Another approver must answer your own application."
instead of the two buttons. A publisher can apply for one month at most three
times.

An
administrator pairing exposes large, plain-language change controls only for
the meeting, service, or public-talk responsibilities granted by WordPress.
A talk coordinator's talk editor can also tick, under **Hospitality from**,
the groups whose publishers may offer a visiting speaker hospitality (since
app 0.37.0, with plugin 0.1.192); with none ticked anyone may. A publisher of
another group is then told which groups look after it instead of being asked.
The same WordPress-account connection can expose a read-only Territory Cards
tab: Coordinators and Service Overseers can browse every active static card,
while Group Overseers receive only cards allocated to their active groups.
Ordinary participants do not need WordPress user accounts: their pairing is
bound directly to the participant record selected by an administrator. A
WordPress administrator who is also a participant can be explicitly linked to
that participant record under **Roles & Access**. A new administrator pairing
then includes **My Assignments** in the app's **Overview** alongside the
administrator schedule tools.

## Security boundary

- Production server URLs must be HTTPS and end in `/clm-mobile/v1`.
- A non-exportable P-256 Android Keystore key signs every authenticated request.
- Access and rotating refresh credentials are encrypted with an independent
  Android Keystore AES-GCM key.
- Participant Keystore keys remain usable after the phone's first unlock
  following a reboot when the screen later relocks. This is required for an
  explicitly enabled own-assignment reminder. An administrator phone linked to
  a person (`assignments:self`) can enable the same reminders; because its keys
  stay locked with the screen, a locked check never contacts the server and
  instead retries every 15 minutes while that day's alert window is open, so
  the reminder appears soon after the next unlock.
- New administrator pairings require Android 10 or newer plus a PIN, pattern,
  or password. On Android 15 or newer their signing and AES keys use Android's
  unlocked-device-required policy, so schedule reads and changes cannot be
  decrypted or signed while the phone is locked. On Android 10-14 the signing
  key works only within an hour of the last phone unlock; there is no extra
  prompt before changes. A normal lock transition is
  treated as temporary and never erases the connection.
- While a phone is connected, the app also keeps the decrypted session
  (including the access and refresh credentials) in its own process memory, so
  a burst of requests decrypts once instead of once per request. That copy is
  never written to storage or logged, and it is erased on disconnect, on a
  revoked or replaced connection and when the stored credentials are damaged.
  On an Android 15 or newer administrator phone it is dropped on the first read
  after the phone locks, or as soon as the signing key refuses to sign because
  the phone is locked; it is not cleared at the moment of locking, and the part of the app that
  sends requests keeps its own copy in memory while the app runs, as it did
  before. The signing
  key remains the hardware gate: without it the credentials cannot authenticate
  a request.
- The app detects aliases created under an older or mismatched key policy
  before signing. Legacy participant aliases remain usable where their
  background-compatible policy is known; a hardened Android 15+ administrator
  key is never accepted below its platform, and a legacy biometric
  administrator key is never promoted without a secure re-pair.
  Whether an administrator phone may show its data goes by what the Keystore
  last said about these keys, so that check does not wait for it. (To show the
  state of the assignment reminders, the app does still ask the Keystore on the
  main thread, for example on each return to the app.) Any answer but a good one
  is asked for again, off the main thread and with the screens hidden, before an
  administrator phone is blocked, so a moment's Keystore failure locks nobody
  out. A signature that fails because no key was found leaves the last answer as
  it was; the next return to the app asks again.
- Refreshes are single-flight. If a one-use refresh response is lost, malformed,
  or cannot be saved durably, the app discards the uncertain credentials and
  requires re-pairing instead of replaying a token that the server may have
  retired.
- Android backup, cleartext traffic, in-app request logging, and analytics are
  disabled. Screenshots and recent-app previews are allowed: the app does not
  set a secure window flag, so a system screenshot or the task switcher can
  show what is on screen (see [Store screenshots](#store-screenshots)).
- Saved copy for weak connections (on by default; Settings > Storage on this
  phone > "Keep a copy for offline use"): the last schedule and Overview
  responses are stored as WordPress sent them, with this phone's participant
  ID from its last profile (so the schedule still marks its own rows),
  encrypted with an AES-GCM Android Keystore key, in no-backup app storage,
  bound to the paired connection. The key works only while the phone is unlocked when it has a
  screen lock or runs Android 15+; before Android 15 such a key needs a screen
  lock, so on a phone without one (never locked anyway) the rule is left off
  rather than leaving the phone without a saved copy. They are shown on
  start while the app refreshes, with a "Saved copy" note giving when it was
  saved (on the Overview one slim line in the header's own colours); offline,
  the no-connection banner shows above it. **More** then says
  instead that what needs a connection is not listed. Changes still need
  fresh data. A copy older than 30 days is erased, and everything is erased
  with the key on Clear saved copy, turning the setting off, disconnect,
  re-pairing, or loss of schedule access.
- Territory lists contain minimized allocation metadata. A saved S-12 JPEG is
  downloaded only after an authorized user opens that card, is verified before
  decoding, remains in memory only, and is discarded when the card closes, the
  app backgrounds, or the connection changes. The native app never loads map
  tiles or receives boundary coordinates, editor geometry, private notes,
  assignment history, or territory-management controls.
  The one exception is opt-in: "Save maps offline" on the Territories screen
  stores the listed cards' details and S-12 JPEGs on the phone (at most 20
  cards per tap, to stay inside the per-phone request limit), encrypted with
  an AES-GCM Android Keystore key that works only while the phone is
  unlocked, in no-backup app storage. They are shown only when a card or the
  list can't be loaded, are pruned when a card leaves the list, and are
  erased with the key on Remove (or Settings > Delete downloaded maps),
  disconnect, re-pairing, or loss of territory access.
- **Monthly field service report** (app 0.74.0) is its own switch. Since app
  0.75.2 it starts on for a phone linked to a person, as it does in the
  iPhone/iPad web app: the first load that reads the phone's assignments
  switches it on once per connection, for a new connection and for a phone
  connected before 0.75.2 alike, without a notice and without asking for
  anything. On a phone connected before 0.75.2 that is not opened after the
  update, the phone's own daily assignment check switches it on in the same
  way, when at least one assignment reminder is on. A phone with every
  assignment reminder off has no such check: it gets the report reminder once
  the app has been opened after the update. A marker stored with the
  connection records that this happened,
  or that the person changed the switch, so a switch the person turned off
  stays off. (A switch turned on and off again in 0.74.0 to 0.75.1 cannot be
  told from one never touched, so it is switched on that one time.) Android's
  notification dialog keeps its one ask after connecting; while notifications
  are not allowed the switch is on and nothing shows.
  It works only while the congregation has report reminders on (plugin
  0.1.289); with them off nothing is sent. On the congregation's days, from its
  hour to 8:59 PM on the phone's clock, the app reads `GET /reports` and posts
  one fixed notice if a due report is missing. A locked administrator phone
  tries again every 15 minutes while those hours are open, and opening the app
  in them checks at once.
  The phone learns the congregation's days, hour and switch from every answer
  of `GET /reports`: a full load of the app that reads the reports for the
  Overview card, the report form, and each of its own checks. A check is
  planned at most 7 days ahead, so a phone that is not opened learns a change
  made in WordPress within a week, not only on its next reminder day. Coming
  back to the app, or changing a reminder switch, sends a `GET /reports` of its
  own only when a reminder may be owed (the reminder day that counts is not
  finished and the hours are open), or once to read the days and hour.
  When the daily assignment check finds notifications turned off in Android,
  it plans the report reminder's check again, so the reminder (and a day that
  is owed) comes back by itself once notifications are allowed, without the
  app being opened.
  **Catch-up (app 0.75.2):** when the phone could not show a reminder day's
  notice (its check ran after 8:59 PM, it was offline or locked, or
  notifications were off just then), that day stays owed. The check is planned
  again for the next time the hours open, once a day, and the notice shows
  then, on a following day, between the congregation's hour and 8:59 PM. It
  shows once for a reminder day, never at night, never after the report was
  sent, and only for the latest reminder day: once the next reminder day has
  come, an earlier missed one is dropped, and nothing is carried into the next
  month. A phone switched on between two reminder days is treated the same
  way, so it shows the latest day's notice at the next opening of the hours
  if the report is still missing.
- **Instant alerts (app 0.77.0, plugin 0.1.298).** WordPress pushes to the
  phone the moment there is a new message or inbox update, through Google's
  push service. The app has no Firebase or Google SDK and no Firebase project:
  UnifiedPush's embedded distributor, a small open-source Kotlin library, asks
  the phone's own Google Play services for a push address that works only with
  the site's key, and WordPress sends to Google directly with standard Web
  Push (RFC 8291/8292). It is on by default and has a switch, **Settings >
  Instant alerts**.
  - A push carries only its kind (`message`, `inbox`, `assignment`,
    `report_reminder`), encrypted so that Google cannot read even that. Google
    sees the phone's push address, the time and the site's address.
  - The phone then reads what is new from WordPress and shows it as before.
    When it cannot (a locked administrator phone, no network, the phone is
    asleep, or Android 10 or 11, where an app cannot ask to run at once), a
    general card without any names shows first, and gives way silently to the
    real notification once it has been read. Each push alerts once: a later one
    the phone cannot read posts the card again, and one it can read makes its
    own sound, also while an older card still shows. While the phone is in use
    and can read its connection, it first asks WordPress, unsigned and for
    5 seconds at most, whether there is anything it has not read; if not, it
    shows nothing. With the screen off the card never waits. Tapping the message
    card opens the Notice board and reads the messages, however recent the last
    load is. On a phone that posts notices the board then moves past the form to
    the notices, unless something is typed there or the person scrolls first.
  - An `assignment` or `report_reminder` push shows nothing itself: it wakes
    the phone's own reminder check, so the person's days and hour still count.
  - The address is sent with the person's notification choices when the phone
    connects and again only when something changed, which every return to the
    app checks, as channels and the permission are changed in Android's
    settings. A phone that may show no notifications has no address, also when
    a reminder switch is on; a push it may not show makes it give the address
    back. The phone asks WordPress at
    most every 6 hours whether it still has the address, and gets a new one
    when WordPress had to drop it. Disconnecting gives it back to Google. An
    administrator phone that cannot sign because it is locked keeps its change
    for the unlock, the next check on the unlocked phone, or the app being opened.
    With the switch off, a push that still arrives is ignored.
  - Measured on 2026-12-20 with a test app on Android 14 and 15 emulators:
    1 to 3 seconds, also with the app closed and the phone locked and in Doze.
    Not yet measured on a real phone. A force-stopped app gets no push until
    it is next opened.
- **The phone's own checks stay.** Without Google Play services, with instant
  alerts off, or when a push is lost, every
  notification (assignment reminders, the monthly report reminder,
  notices, and inbox updates, which include territory card
  reminders) still comes from the phone's own WorkManager checks of the paired
  site. Android decides when background work runs, so a notification can be
  late, by minutes or by hours, when the phone is in battery saver or Doze,
  has no network, has restricted the app's background use, or the app was
  force-stopped (then until it is next opened). An administrator phone on
  Android 15 or newer cannot sign a request while it is locked; its checks
  then wait for an unlock.
- **Inbox updates** (territory card reminders at 90 and 120 days, the notice
  that a card's holder has left, assignment changes, a group member's report,
  and, for those who answer them, a request that is waiting)
  need no visit to the Inbox. The connected load of a phone that reads its
  person's assignments reads the inbox too (a signed request the first time
  in each run of the app, after that only when an unsigned check says it
  changed), records what is already there without notifying, and plans the
  15-minute check, so they start when the phone connects and continue after
  an app update. Only items that arrive after a connection's first answer
  notify. Since app 0.75.2 the check is planned by every load that read the
  assignments, even when its inbox request failed, and a check that met a
  locked administrator phone leaves a mark: the next time the app is opened
  one extra check runs at once, and, as a best effort, so does one at the
  unlock itself when Android still has the app's process (a receiver
  registered in the process, with no permission and no manifest entry;
  Android may hold the broadcast back while the app is cached). The receiver
  is registered as exported, because Android's lock screen, which is not the
  system process, sends that broadcast; no ordinary app may send it, and the
  receiver only asks for checks that run at most once. This unlock path has
  not been confirmed on a device, and nothing relies on it: otherwise the
  next 15-minute check after the unlock does it.
- **A waiting request** (app 0.76.0, plugin 0.1.297): the people the
  congregation chose in WordPress get an Inbox item when a publisher can't do a
  part (`publisher_request`) or a territory card is asked for
  (`territory_request`). Tapping the item opens **Requests**, or **Territories**
  with **Card requests** first and read again (a card left open there closes);
  until they have been read it says so instead of "No card requests". The app
  opened from the notification does not know yet what this phone may answer:
  the item then waits, unread, for the connected load, and a phone without the
  territory tools asks WordPress before anything is said. A copy of the
  schedule saved on the phone does not count as loaded. A phone that cannot
  answer it, such as an overseer's second phone connected as a publisher, opens
  the Overview and says where to answer it; when WordPress cannot be reached
  the Inbox stays open and the item unread, and tapping it again starts the
  connected load again, once for each tap. An item that WordPress no longer
  has, because the request was answered meanwhile, leaves the Inbox when it is
  tapped, and its notification at the next check; after an answer given on this
  phone both go at once. When a public talk moves to another day, a
  notification about it that is still showing is written again with the new day
  by the next check, or as soon as the app reads the Inbox, without sound; the
  text it shows is read back from Android, never saved. Apps from before 0.76.0
  show these items and open the Overview, and keep the old day in such a
  notification.
- Assignment reminders are opt-in per kind. Weekly overview, 7 days before,
  1 day before, and on-the-day choices can be enabled independently. Since app
  0.27.0, a phone that gets assignments starts with "1 day before" and "On the
  day" on when its first load after connecting that reads its assignments
  finds notifications allowed, or when the person taps Allow in the
  notification dialog shown after connecting. Both wait for a load that read
  the assignments, which says whether the plugin sends "1 day before", and the
  wait is stored with the connection, so the app being ended doesn't lose it.
  Choices already made are never changed, and a notice says when this happens.
  One WorkManager chain fetches
  only the paired person's fresh assignment overview near the chosen local
  time (7:00 AM unless changed in Settings), stores no schedule content, and posts count-only
  notifications that are hidden on a securely locked screen and expire
  automatically. Upgrades migrate reminders to a secret-visibility v2 Android
  channel only when the earlier v1 channel was not explicitly disabled, so a
  participant's system-level opt-out is preserved. Android/OEM/user settings
  remain the ultimate display authority, so this is not treated as a
  confidentiality boundary. Since app 0.77.0 a push may wake this check
  (see "Instant alerts"); WordPress stores no
  notification copy or delivery history, and, only with instant alerts on,
  which kinds of notice the phone wants.
- QR scanning uses CameraX and the open-source ZXing decoder entirely on the
  phone. Camera permission is requested only when scanning; frames are not
  photographed, stored, transmitted, or passed to a scanner service. Pairing
  also has a manual fallback under Advanced, and participants can connect by
  opening a connect link (since 0.64.0 an administrator can too, with an
  administrator's link).
- The phone cannot edit program content, participants, support rosters,
  permissions, visiting-speaker details, or other plugin records. Admin UI
  exposes only version-guarded last-minute assignment replacement/clearing,
  behind an Edit mode switch that is off each time the app opens. An
  administrator can undo a change made in the app, or restore a saved version
  from the WordPress revision history (midweek weeks, support and service
  months), with the same state-token, structure, and capability checks as the
  Schedule page; the signed device request replaces only the browser login.

When the secretary has switched on the congregation's privacy notice in
WordPress (app 0.69.0, plugin 0.1.239), a connected phone whose person has not
yet read the current text shows a "Privacy notice" screen in place of its
pages, for participant and administrator connections alike: the text, one
button with WordPress's wording ("I have read and understand" by default) and
"Disconnect this phone", which asks first as Settings does. Tapping the button
tells WordPress the person has read it, once for all their devices, and the
app opens as usual. It is a notice that was read, nothing more. `GET /me`
carries the notice only while it is waiting, so the screen shows after a load
that reached WordPress; a start from the saved copy shows none, and nothing of
the notice is kept on the phone. If the text was changed meanwhile, the phone
shows the new one. Android's back gesture leaves the app without closing the
screen. No dialog of the app's own, and not the notification question below,
shows until it is done.

The app's own privacy policy is something else: the public page named on Google
Play. Since app 0.88.1 a **Privacy policy** button in Settings and at the end
of the connect screen opens it in the phone's browser; a phone without a
browser shows its address instead.

On Android 13 and later, the app shows Android's notification dialog once per
install by itself: after the phone connects to its congregation's site and the
first load finishes (a phone already connected sees it on its first open after
updating to 0.27.0). It never shows on the connect screen, so it can't meet the
camera prompt for QR codes, and the Overview's "Get a notification for new
messages?" card stays away in that run. It waits while any of the app's own
dialogs is open, including ones a screen keeps to itself. After that, the
dialog shows only when the person asks for it: Settings > Notifications, a
reminder or message switch, or the Overview card; one asked for that way
before the one-time ask takes its place. Android shows it again after one
"Don't allow" and stops after the second; once the app sees that, Settings >
Notifications opens Android's notification settings for the app instead (its
app-details page on a phone without that screen). Android tells an app only
about the first refusal, and a dialog closed with Back changes nothing, so
until then the app asks, and when Android shows nothing (two refusals before
this version) it opens Android's settings for the person. The card also says
when assignment reminders or
notices were turned off on their own in Android's settings, opens
that channel's settings, and updates when the person comes back. When the ask
after connecting gets "no" without Android showing its dialog (two refusals
before this version) or the dialog is closed unanswered, the Overview shows a
one-time "Notifications are off" card that opens Android's settings (a phone
without an Overview shows it above its screens, where the banners take at most
half the space and scroll at large text sizes). Either of its buttons, or
notifications being allowed, ends it for good. Android 10 to 12 have no dialog,
so nothing is asked there, and nothing is recorded: after an update to Android
13 the phone still gets the one-time ask. Android may defer
background work to protect battery life, so the configured time is a target
rather than an exact alarm. The configured phone-local reminder time is
combined with the congregation site's signed calendar date/week when deciding
what is due. An independent chain also wakes near each verified site midnight
and keeps a bounded, date-only reconciliation cursor, so an existing phone-time
job, travel, or a daylight-saving shift cannot permanently skip a congregation
day. A same-date seven-day or one-day check that first succeeds late retains its
exact lead-time wording but is silent. Catch-up for a skipped site date instead
uses generic upcoming-assignment wording and is silent. Both expire at the next
site midnight. On-the-day and weekly alerts retain the morning delivery window
for a new alert; a later change to an already-visible count is refreshed
silently.
The exact lead-time choices require that signed site date. Against an older
server response without it, the app preserves the existing on-the-day/weekly
fallback but does not guess a seven-day or one-day boundary from a travelling
phone's calendar.

The matching protocol is documented in
`../wordpress-plugin/clm-overseer-suite/docs/MOBILE-API.md`.
The Play/privacy engineering inventory is in `DATA-SAFETY.md`.

## Compatibility

New pairing or re-pairing with Android app 0.3.3 requires Congregation Assistant
plugin 0.1.63 or newer. The canonical version-two QR payload binds both the
selected mode and `clientType: "android"` before credentials are issued, so the
Android and participant web clients cannot exchange each other's grants.
Linked-administrator **My assignments** additionally requires plugin 0.1.66,
schema 1.0.27, and a fresh administrator pairing after the explicit account
link is saved. Earlier 0.1.62 development branches used incompatible contracts
under the same version number and are deliberately rejected. Devices that were
already paired can continue to read older schedule responses when their mobile
contract version remains compatible; that read compatibility does not permit a
new 0.3.3 pairing against a plugin older than 0.1.63.

Plugin 0.1.67 adds the authoritative WordPress site date and timezone used by
the week filter. The app remains read-compatible with older version-two
responses and falls back to the phone calendar when either additive field is
absent. While the app remains open, it advances the filter and refreshes at the
congregation site's midnight, including daylight-saving transitions.

Android app 0.3.4 adds the congregation identity header, a compact accessible
refresh action with pull-to-refresh, and safer current-week navigation.
Displaying the configured congregation name requires plugin 0.1.68 or newer;
older compatible responses fall back to the Congregation Assistant app name.

Android app 0.3.5 keeps every assignee selection control aligned with its name,
even when large text wraps a name or adds a multi-line scheduling warning.

Android app 0.3.6 makes QR re-pairing finish where the user needs it: a valid
scan clears the superseded recovery warning and brings the phone-name and
Connect controls into view. WordPress fixes the scanned connection type, so
the app displays it without asking the user to choose or permitting a scanned
participant code to be changed into an administrator request. Manual setup
remains available and now defaults to the administrator connection type.

Android app 0.3.7 keeps the weekly overview reminder and adds independent
7-days-before, 1-day-before, and on-the-day choices. Exact lead reminders use
the signed congregation calendar, never guess against an older server, and
remain count-only with no assignment details stored on the phone.

Android app 0.4.0 adds read-only, on-demand saved S-12 territory cards for
eligible WordPress accounts. Coordinators and Service Overseers can preview all
active cards; Group Overseers see only current service-group allocations inside
their verified active groups. This requires plugin 0.1.97 or newer and a fresh
pairing so the fixed territory-card read scope is granted explicitly.

Android app 0.4.1 pins the saved S-12 preview limit to the server's exact
2,000,000-byte contract. Access, pairing, and territory-card response formats
are unchanged from 0.4.0; plugin 0.1.97 or newer remains compatible.

Android app 0.4.2 displays the complete circuit-visit program projected by
plugin 0.1.120: rescheduled Concluding Comments with their exceptional start
time, the circuit overseer's read-only Service Talk, a closing song shown as
`TBD` until it is configured, and Closing Prayer. The external speaker is never
treated as a participant or offered an assignment action. The release also
pins the ordinary server-authoritative `What Would You Say?` speaker flow;
candidate eligibility, including an eligible chairman, remains a server rule.
Older compatible plugins remain usable, but do not provide the circuit-visit
projection.

With plugin 0.1.325 or later the Schedule also shows the weekend of such a
visit: the circuit overseer's public talk, a Watchtower study of 30 minutes, his
concluding talk and the closing song, on the talk's card or, when no talk is
held for it, on a card of its own. The titles and the song are typed under
More > Special events, only when the plugin's answer has `weekendProgramme`. A
talk somebody else would give that weekend stays, with a request to move it.
Without a talk, a phone that manages public talks has **Choose chairman and
reader** on that card (the chairman's row of the Schedule, in Edit mode) and
**Choose** beside the empty chairman on the Overview. Both open Add public talk
filled in with the date, "Circuit overseer" as the visiting speaker and the title
from Special events. His own talk is shown with his name and its title from Special
events. When somebody else planned a talk for that date meanwhile, WordPress refuses
the new one and the app loads the schedule again.

A congregation with a Watchtower conductor in WordPress's Settings has him on
each weekend. A phone that manages public talks chooses another brother for one
weekend on the Schedule or on the Overview's weekend card; that day's chairman
and reader are listed but cannot be chosen. An older plugin sends no
`weekends`, and nothing about either shows.

With plugin 0.1.329 or later a schedule stays a draft until its month is
published, each of the four apart: the midweek schedule, the support roster, the
field service schedule and the public talks. The app asks with `drafts=1`.
WordPress sends the names that wait only to whoever plans one of them; there they
have a **Draft** badge, also in the calendar entry and as the first line of a
copied text. What waits stands at the top of the Schedule under **Drafts to
publish** (since app 0.97.0; in the list of public talks above the month's rows),
a bar for each schedule and month, with **Publish** on a phone that may change
that schedule; the dialog lists every name with who is away and
how many people get a notice, and sends back the token of the list it showed, so
a draft that changed meanwhile is shown again first. When no answer comes the app
reads the month again before it says anything. Everybody else reads **Not
published yet** in an empty place, once for a schedule with nothing in that month
(but nothing about a schedule that has nobody in the loaded dates, as a
congregation may not use it), and is never offered a later talk as the next one.
A week belongs to the month of its Monday, an afternoon lead to the month of his
own date. Each month that waits and starts soon has a row under **needs you** on the
planner's Overview, which opens the Schedule at its first date; its Inbox item (`schedule_draft`) and that item's
notification open the Schedule at that week. The reminders on the phone come from
`GET /assignments`, which has published parts only. The rules are in
`contracts/fixtures/mobile-schedule-drafts-v1.json`. An older plugin sends none
of this, and nothing of it shows.

The server also treats membership lifecycle changes as credential boundaries.
Recording a participant departure date revokes that participant's paired
devices immediately, even when the date is in the future and the participant
remains marked active. Retiring a group revokes affected WordPress group scopes
and administrator devices. After either change, the Android app rejects the
retired session and requires a new authorized pairing; departure and retired
group records themselves are never sent to the app.

## Build

Open `android-app` in Android Studio, or run:

```sh
./gradlew testDebugUnitTest lintDebug assembleDebug assembleDebugAndroidTest
```

Every plugin and library Gradle downloads must match a SHA-256 in
`gradle/verification-metadata.xml`; a file that is missing from the list or
differs from it stops the build with "Dependency verification failed". After
changing a dependency or plugin version, run
`scripts/update-dependency-verification.sh` and review the diff. See
[`DISTRIBUTION.md`](DISTRIBUTION.md), "Pinned build dependencies".

The app targets Android 17 (API 37), compiles against API 37.1 (which Compose
1.13 needs) with JDK 17, and supports Android 10 and later (API 29+). Android 12 adds the
complete platform fixes for the
StrandHogg task-hijacking family plus the system overlay-hiding control used by
every administrator surface; on Android 10-11 the obscured-touch rejection
compensates. Connected instrumentation tests exercise the
replacement and QR-scanner layouts at 200% font scale. CI runs the complete
matrix on Android 12, Android 15, and the Android 17 target OS;
Android-15-only credential tests are expected to skip below Android 15:

```sh
./gradlew connectedDebugAndroidTest
```

The debug variant is deliberately a different app,
`com.congregation_assistant.debug`. It is debuggable, includes Compose
preview/test activities, uses the standard Android debug certificate, and is
only for local development and automated tests. **Never enter a real
administrator pairing code, connect it to the production WordPress site, or
store real administrator credentials in a debug build.**

Ordinary CI builds an unsigned `verification` variant instead of `release`:

```sh
./gradlew verifyVerificationApk bundleVerification
```

That variant is non-debuggable, minified, resource-shrunk, and excludes
debug/test activities. The APK policy verifier checks the packaged manifest,
permissions, exported components, backup and cleartext settings, R8 mapping,
and confirms the artifact is unsigned. It is an inspection artifact only:
never sign, install, or distribute it.

The real administrator `release` refuses to assemble, bundle, or install until
protected signing is explicitly enabled and all four values are supplied as
environment variables. Gradle properties and command-line `-P` values are
deliberately ignored for signing:

- `CA_ANDROID_KEYSTORE_FILE` (prefer an absolute path)
- `CA_ANDROID_KEYSTORE_PASSWORD`
- `CA_ANDROID_KEY_ALIAS`
- `CA_ANDROID_KEY_PASSWORD`

The certificate the build accepts is not a fifth value. Its SHA-256 is committed
in `scripts/release-signing-certificate.sha256`, and Gradle and the APK and AAB
verifier both read it from there, so a keystore with any other certificate
stops the build.

Set `CA_ANDROID_REQUIRE_SIGNING=true`, then run:

```sh
./gradlew --no-configuration-cache verifyReleaseApk bundleRelease
```

The protected GitHub workflow performs this only from `main` through the
`android-production` environment. Configure that environment with required
reviewers and the matching protected secrets before using it. Never put the
keystore or passwords in this repository or Gradle's configuration cache. See
[`DISTRIBUTION.md`](DISTRIBUTION.md) for the release and sideloading runbook.

## Store screenshots

Screenshots work on every build. Take them against the demo WordPress site
only, never production, and use fictional data. A debug build is the usual
choice: it is a separate app (`com.congregation_assistant.debug`) and its
version name ends in `-local-debug`, which should stay out of listing shots.

Use an emulator and pair it with the demo site. Set `S` to the emulator's
serial from `adb devices`:

```sh
S=emulator-5554
P=com.congregation_assistant.debug
./gradlew assembleDebug
adb -s $S install -r app/build/outputs/apk/debug/app-debug.apk
adb -s $S shell am start -n $P/za.org.congregationassistant.MainActivity
# Open each screen, then:
adb -s $S exec-out screencap -p > schedule.png
```

The Play listing itself is in [`store-listing/`](store-listing/listing.md): the
text to paste, the icon, the feature graphic and the framed screenshots. To
replace a screenshot, cut the status and gesture bars off the capture into
`store-listing/src/raw/` (the defaults fit the CLM_API_37 emulator's 66 px bars;
pass `--top`/`--bottom` for other devices), rebuild everything, then check it
against Play's limits:

```sh
python3 store-listing/src/make_graphics.py crop schedule.png store-listing/src/raw/04-schedule-next.png
python3 store-listing/src/make_graphics.py
python3 store-listing/src/check_assets.py
```

`make_graphics.py` also renders the icon from `src/icon.svg`, and it only
replaces the published images once all of them have rendered.

## Pair a device

1. In WordPress, open **Congregation Assistant → Privacy & Access → Mobile App** and create a
   participant or administrator pairing from your authenticated HTTPS WordPress
   browser session. WordPress or your identity provider applies MFA at sign-in;
   Congregation Assistant does not show a second password prompt. The person
   receiving a participant pairing does not need a WordPress account.
2. In the app, select **Scan pairing QR code**, or open **Advanced** and enter
   the HTTPS server and grouped code manually. Scanning selects the
   server-bound connection type; for manual setup, choose the connection
   type WordPress shows: **Participant**, or **WordPress account** for an
   administrator code.
3. Give the phone a recognisable name and select **Connect securely**.

A code works once and expires 24 hours after it is made (plugin 0.1.220 and
later), so it can be sent to the person directly (for example by WhatsApp or
SMS) together with the server address and the connection type. **Copy
address and code** on the code screen copies all three: the copied message
tells the person to tap **Advanced** in the app, choose **Participant** (or
**WordPress account** for an administrator code), then enter the server
address and code. Until it is used, it is listed under **Mobile App → Waiting
one-time codes**, where it can be revoked.

### Connect links

The Coordinator or the Secretary can instead send a participant a link: in
WordPress under **Mobile App → Connect links**, or on their own phone under
**More → Connect phones**, which shares it through Android's share sheet
(WhatsApp, SMS, email). Opening it on the participant's Android phone opens a
page on the congregation's site (`/clm/connect/`) with an **Open in the app**
button. The app then shows the website and the phone name, and connects as a
participant after one tap on **Connect securely**; it never connects by
itself. A link is for one person, works once, stops working 24 hours after it
was made, and can be revoked until it is used. If the button does nothing,
copy the link and paste it in the app under **Advanced → Paste a connect
link**.

Since app 0.64.0, with plugin 0.1.230, nobody chooses between an
administrator's link and a publisher's: WordPress decides from the person.
Someone whose publisher record is linked to the WordPress account of the
Coordinator, the Secretary, the Service Overseer or a Group Overseer who
coordinates public talks (role label Group Overseer) gets an administrator
link, with that account's administrator access; everyone else, every other
Group Overseer included, gets a publisher's, as before. An administrator's link carries `m=a` after "#"
(the connect page passes `mode=admin` in the app link), and the app reviews
it as a **WordPress account connection** ("Your WordPress permissions. Needs
a screen lock.") and pairs it exactly as a typed administrator code, screen
lock and all. A link without the mark stays a participant's, and any other
mark is refused as a changed link. WordPress pairs a code only in the mode it
was made for, so a mark added or removed by hand only makes the link fail.
Apps before 0.64.0 refuse an administrator's link ("This connect link is
incomplete or was changed"), so wherever the app offers or shows one it says
the phone needs Congregation Assistant 0.64.0 or newer. When an app before
0.64.0 asks for a link for an administrator, WordPress refuses
(`administrator_needs_new_app`, 426, which that app shows as "update the
app"); this app also reads that refusal with 409, as WordPress answered while
0.1.230 was being built.

On the Coordinator's or Secretary's phone, **More → Connect phones** has one action,
**Connect someone**: first the person, then, where WordPress says the site
can serve the participant web app (HTTPS and a permalink setting other than
Plain), their device, **Android phone** or **iPhone or iPad**, Android first.
In the list of people, an administrator says so ("Administrator · Secretary"), and someone
this phone may not connect is shown but can't be chosen, with WordPress's
reason: only the Coordinator may make an administrator's link or code for
another person, so on the Secretary's phone the Coordinator reads "Only the
Coordinator can connect another administrator's app.", while the Secretary
may make his own. Such a row keeps the person's name and the reason at full
contrast; only its radio button is dimmed. The device step says what it
makes, and that an administrator's carries their WordPress account's
administrator access, and its button names it ("Create administrator link").
Where there is no device step (a site without the web app), the same note
shows under the people once an administrator is chosen. Android's Back on the
device step returns to the people with the person still chosen; a tap outside
closes the dialog.
WordPress checks all of this again on every request: a refusal ("Nothing was
made. Only the Coordinator can connect another administrator's app.") reads
the list again, so the person then shows as unavailable.

Opening a link can't carry a code into the installed web app, as iOS keeps a
Home Screen web app's storage apart from Safari's (a publisher can copy his link
and paste it there; an administrator's link works only on Android), so for an iPhone or iPad the
card (announced by TalkBack when it appears) shows the web app's address and
a 12-character code (`XXXX-XXXX-XXXX`, spelled out for TalkBack) with the
steps WordPress gives: open the address in Safari, tap Share then Add to
Home Screen, then open Cong. Assistant and enter the code, or copy the
message, press and hold in the code box and tap **Paste**. The web app tries a publisher's connection, then
an administrator's, with the same code, so an administrator's code needs no
mark and is shared in the same words. Like WordPress, the card says the web
app needs iOS or iPadOS 16.4 or newer. **Share** sends one message with the
address and the code; **Copy address and code** copies the same message,
marked sensitive so Android keeps the code out of its clipboard preview and
keyboard suggestions (Android 13 and later say it was copied; on older phones
the app does). A link or code is for one person, works once, expires 24
hours after it was made, and is never shown again once its card is closed.

The card names what WordPress made ("Link for Thandi Dube is ready",
"Administrator code for Sam Secretary (Secretary) is ready"); an
administrator's says whoever uses it first gets their administrator access,
and an administrator link's card that the phone needs a screen lock and
Congregation Assistant 0.64.0 or newer. Recent links and codes say which each
is ("Connect link", "Connection code", "Administrator Android link
(Secretary)"), and each waiting one is revoked with the same two warnings, in
the same words ("Revoke the administrator link for Sam Secretary?").

The app names the device in its request (`clientType`) only once the list
says `webCodes`, true or false, which every plugin from 0.1.230 does; an
older plugin is sent the participant alone, which it requires, makes
publisher links only, and is never sent a code request. The app reads each
answer exactly, for the request it sent, and never shows, and asks WordPress
to revoke, a link or code whose answer it can't read, whose address is on
another site than the phone's, or whose link says otherwise than the answer
about whose it is (an administrator's without `m=a`, a publisher's with it),
then reads the list again.

**More → Connect phones** also lists, on every administrator phone, the phones and
web apps its account may manage on WordPress's Mobile App page, and
disconnects one after two warnings: the first says what happens, the second
keeps **Disconnect** off until the person's name is typed. It never
disconnects the phone it's on (**Settings → Disconnect** does). Revoking a
connect link asks the same two questions.
4. Administrator mode requires Android 10 or newer and a PIN, pattern, or
   password configured in Android's Screen lock settings.
5. Revoke a lost or replaced phone immediately from WordPress, or from an
   administrator phone under **More → Connect phones**. If the app
   reports an interrupted secure refresh, revoke that device entry and issue a
   fresh pairing code before reconnecting.

Administrator scopes are fixed when the device is paired and are rechecked
against WordPress for every signed request. To show an administrator's own
parts, first link their WordPress account to the exact participant under
**Roles & Access**, then create a new administrator pairing. Existing
administrator phones must be re-paired after adding, changing, or removing that
link. Re-pair an older administrator device to grant newly introduced
service-schedule, public-talk, or own-assignment scopes.

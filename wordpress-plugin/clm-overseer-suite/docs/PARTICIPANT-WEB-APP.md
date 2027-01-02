# Participant web app

The participant web app is an installable view for an iPhone, iPad, or another
supported browser. It is served by the WordPress plugin at the
site's canonical `/clm/app/` HTTPS address, so it does not require a separate
iOS application or App Store release.

This first phase is deliberately participant-only. It has:

- an **Overview** of what the linked participant has coming up: their next
  part, what is still to be done, and everything else by date (see below);
- **Away dates** (since plugin 0.1.227) in **More**, when WordPress offers
  them: the person's coming away periods (those recorded in WordPress say so), adding one
  (first and last day, which meetings, an optional note), and removing one
  added in the app (`GET`/`POST /away-dates`, `POST /away-dates/remove`).
  Since plugin 0.1.354 dates over a part the person already has are saved
  too, and the dialog then lists those parts, each with **Can’t do this
  part?** where it can still be sent; sending or closing that comes back to
  the list;
- **Can’t do this part?** on an assignment (since plugin 0.1.227), while it is
  at least three days away in the congregation's time: it tells whoever
  schedules the part, with an optional reason, and does not unassign the
  person (`POST /assignment-notices`). The part then says "Notice sent to
  scheduler." or "Notice seen by scheduler.", and **I can do it after all**
  withdraws a notice not yet handled while the part is at least seven days
  away (`POST /assignment-notices/{id}/withdraw`). Only the person's own
  notices are sent to the browser. Since plugin 0.1.312 a field service
  meeting the person conducts has the same, as **Can’t make it?**, in the
  dialog its row on the Overview opens;
- a read-only **Schedule** view (since plugin 0.1.221; see below);
- a **Service** view for sending or correcting last month's and this month's
  field service report, for the participant and for anyone a Secretary or
  Coordinator has allowed them to report for (**Report for someone else** in
  Congregation Records). A month is asked for ("Not sent yet.") only from the
  1st of the next month in the site's time zone; this month shows when it is
  due, behind a **Send early** button, and a month before someone joined the
  congregation needs no report. A group overseer or assistant overseer also
  gets his group's reports there (since plugin 0.1.226; see below);
- a **Maps** view, for a territory servant (see below) and, once the
  congregation gives cards to publishers, for every publisher;
- **More**, with everything else in groups (see below);
- **Family emergency info** in **More** (since plugin 0.1.229): the
  family's primary contact, or a member ticked to send reports for the family,
  sees and changes the family's own record (contact, current address,
  emergency contact and notes; `GET`/`PUT /self-emergency-info`). As on
  WordPress's own form, each box takes no more than WordPress keeps and the
  ones it needs are required; a missing or too long one is named before
  anything is sent. Anyone else in the family is told only whether the
  family has a record on file. While the elders ask families to look at it,
  a card on the **Overview** opens it too (see "The request to look at the
  family's emergency info"); and
- a disconnect control.

Away dates, **Can’t do this part?** and the family record work only online,
never over the saved copy, and nothing of them is saved on the device. Their
dialogs start at their heading (where VoiceOver and the keyboard go), say
inside themselves what went wrong or that a change was saved, stay open while
a change is being saved (even when another tab opens behind them, as a tapped
notification opens the Inbox), and give the focus back to the button that
opened them. Each request is signed by the connection whose views are shown; a
request that finds WordPress has ended the connection removes every view and
offers **Reset**, and an answer that arrives after a disconnect or reset is
dropped.

Months the secretary has recorded or changed in WordPress are shown read-only
and without the secretary's remarks.

The meetings for field service and the shepherding visits in **Coming up** come
from `GET /assignments` (`fieldServiceMeetings`, `shepherdingVisits`), so the
browser receives the group's Zoom links and location notes, and a visiting
brother receives the visited publisher's name and his companions' names; an
older plugin sends neither and they are left out. The web app asks with
`undated=1` (since plugin 0.1.232), so his visits with no date yet are listed
too, last.
The web app also asks with `compact=1` (since plugin 0.1.260): it draws the
Overview from `overview` alone, so WordPress leaves out the five older lists
(`assignments`, `supportAssignments`, `serviceAssignments`,
`publicTalkAssignments`, `awayTalkAssignments`) and the answer, and the copy
saved for offline use, is smaller. A page opened before that update does not
ask and gets the full answer, which it reads the same way.

It does not show candidates, private notes, or other publishers' notices, and
no contact details apart from the family's own emergency record (see
above). Other publishers' assignments appear only as names on the read-only
**Schedule**, as they do on an Android participant phone. It cannot make swaps
or open any WordPress administrator function. Administrators who need those on iPhone or
iPad pair an administrator web app instead (see Administrator mode below),
which carries the same role-derived scopes as the native Android app.

### Overview

From top to bottom, with nothing where there is nothing to say:

- **Your next part**, in the navy header: the first assignment from today on
  that goes ahead, with its date ("Thursday 10 January, tomorrow"), the
  person's role when the title does not say it, what is different about it (a
  moved meeting, a circuit overseer's visit) and what the scheduler was told.
  **See schedule** opens the Schedule on that row, and **Can’t do this part?**
  or **I can do it after all** is beside it when WordPress offers it. Two on
  one day: the one WordPress lists first. Without one it says "Nothing coming
  up", or, when the person's group cleans the hall this week or next week,
  "Coming up for you", **Hall cleaning**, "Your group, this week".
- **Notices**, right under the header (since plugin 0.1.322; rows of **To do**
  before): the ones not opened yet on this device, in amber, then the pinned
  one, three at most. The pinned one stands open, with its whole text, on every
  visit (since plugin 0.1.329, where one is pinned at a time), and a tap closes
  it until the next one (the Overview left, or the app in the background for half
  an hour); one for the elders alone stays closed until it is
  tapped, as others may be looking at the screen. Each is a card with its title and, while it is new, the
  first two lines of its text, or "Picture", "PDF document" or how many of
  them when it has no text (since plugin 0.1.332; the name of the file before; "Elders" in place of either for a notice for the
  elders), and a tap opens the whole notice where it stands, with who it is from and its
  files. One that was opened keeps its place until the person leaves the
  Overview, also when newer ones come in while it is open; then it is on the Notice board only, unless it is pinned. The pinned
  notice stays until it is unpinned or ends. The person's own notices never
  count as new. **See all notices** opens the Notice board, whose
  button at the top then goes back to the **Overview**, and is there when the
  board has more than the cards show. A notice also stops being new once it is
  opened or marked as read on the Notice board. When its title, its text or its
  files are changed afterwards it is new again; a new pin, category, audience
  or date does not do that. The rules, with worked cases Android is tested with
  too, are in `contracts/fixtures/mobile-overview-notices-v1.json`.
- **Family emergency info**, only while the elders ask for it (since plugin
  0.1.336): see "The request to look at the family's emergency info".
- **To do**: a field service report that is due and not sent, as a row that
  opens **Service**. **Hide until next month** takes it
  away for the rest of the month. The device remembers that a report
  was still due, so the row is there at once at the next start and goes when
  WordPress says otherwise.
- **Coming up**: everything else from today on in one list by date, each once:
  the person's other parts, the congregation's next public talk (with a part of
  their own in it, "Your part, Speaker" and the talk's title), **Hall
  cleaning** and gardening when the person's own group has it this week or next
  week (first on that week's Monday, or today), the meetings for field service
  of the next 14 days (their own group's, the whole congregation's and, since
  plugin 0.1.312, those they conduct in other groups), the
  public witnessing shifts they booked, the Service Overseer's visit to their group, special events, and an elder's or
  ministerial servant's own coming
  shepherding visits (a visit with no date yet is last, "No date yet"). The
  first five rows show until **See all** is tapped, and with them what is the
  person's own up to the end of this week: every part, hospitality they give,
  their group's hall cleaning, a field service meeting they conduct, a public
  witnessing shift and a shepherding visit with a date. Those are never behind
  **See all**. A meeting they conduct starts with "You conduct" and has the dark
  day tile of their own parts (`youConduct`, since plugin 0.1.310). A shift has
  that tile too, with its times and place, and says "During your away dates"
  when it is. The device remembers the choice, also for
  the saved copy offline. **See the full schedule** opens the Schedule. A visit
  or an event of several days says its days without the year ("9–10 January");
  its dialog has the year. What is next, what shows at first and which notices
  count as opened are written down, with worked cases that the Android app is
  tested with too, in
  `contracts/fixtures/mobile-overview-coming-up-v1.json` and
  `mobile-overview-notices-v1.json`.

Somebody's own part in a talk he does not give (the chairman, the Watchtower
reader or the hospitality host) is called by what he does, in the header, in
**Coming up** and in the dialogs: "Chairman", with "Public talk:" and the
talk's title beside it, or nothing when the talk has no title yet. His own talk,
here or in another congregation, is called by its title. The Watchtower
conductor's part (since plugin 0.1.325) belongs to the weekend and not to a
talk: "Watchtower study", with "Watchtower conductor" beside it.

A row says when it is in the congregation's time ("Tomorrow at 10:00") and what
it is, and opens the rest in a dialog: who speaks, takes the lead or goes
along, the place, the Zoom link (shown as a link only when it is an
`https://` address), a meeting that was moved or cancelled, **See schedule**
and **Can’t do this part?**. The dialog of a public witnessing shift has the
place's address and **See all shifts**, which opens the page they are booked
on. In the dialog of a visiting speaker's talk is
**Provide hospitality** (to take the speaker for coffee or a meal): the first
offer wins, others then see that hospitality is arranged, and the host can
withdraw. The host's own **Hospitality host** assignment comes and goes with
it, without a refresh. When the talk names the groups whose publishers may
offer (since plugin 0.1.192), only they are offered it, told that their group
is looking after hospitality; anyone else sees which groups are, and a host
outside them (who offered before they were named) is told before withdrawing
that they couldn't offer again. The notes of a shepherding visit are never sent
to the browser, and the publisher who is visited sees nothing about it.

Whether a report is due is read on its own, after the Inbox
(`GET /reports`, not while **Service** is open, which reads it itself). Until
it has answered, or when it does not, there is no report row and nothing is
said about it. The same refresh serves the whole Overview; an app left open
overnight moves on to the new day when it comes back on the screen.

The bell in the top bar opens the **Inbox** and shows how many of its updates
are new.

### The request to look at the family's emergency info

Since plugin 0.1.336 the elders can ask every family to look at its emergency
information. `GET /me` then carries `emergencyInfoRequest` for the family's
primary contact, and for a member ticked to send its reports, until the family
has answered (`contracts/fixtures/mobile-emergency-info-request-v1.json`). A
missing value, or one that is not the contract's, counts as no request.

- The **Overview** shows a card with the elders' message, the name of the
  family and one button, **Review emergency info** or, without a record,
  **Enter emergency info**. It opens the person's own **Family emergency
  info**.
- There **Still up to date** answers without changing anything
  (`POST /self-emergency-info/confirm`). It is offered only while the request
  waits, when there is a record, and while nothing in the form was changed;
  what was changed is saved instead, and saving answers the request too. After
  **Still up to date** the form stays open and works on with the version
  WordPress answered.
- The card goes as soon as the family has answered, and comes back only for a
  new request. When somebody else in the family was first, the form says so
  and shows what is saved.
- When a save is refused because the record has a new version, the form reads
  it. If the details are the same (somebody only confirmed them, or this form
  had sent them and the answer was lost), what was typed stays and is saved
  once more by itself. If they were really changed or deleted, the form shows
  what is saved and says that the typing was not saved.
- It is not shown over the saved copy, as answering needs WordPress, and it is
  never saved on the device.
- An administrator linked to a publisher has the same card, form and Inbox
  notice. A page still running an older core module leaves the card and
  **Still up to date** out.

### More

The last button of the bar, for everyone. Its rows stand under the same
headings, in the same order, for every person in both apps: **Meetings**,
**Field service**, **Congregation**, **For you** and **This app**
(`contracts/fixtures/more-order-v1.json`). A row is there only when it is this
person's to use, and a heading with nothing under it is left out. A publisher
connection can have:

- **Meetings**: **Attendance**, for an elder, a hall attendant or a sound
  operator (since plugin 0.1.307);
- **Field service**: **Public witnessing**, for a publisher approved for it,
  with how many shifts they have ("2 shifts booked"). A group overseer's
  reports are not a row: **Service** in the bar has them;
- **Congregation**: the **Notice board** with how many notices are up now;
  **Hall cleaning** with whose turn it is this week, for a cleaning coordinator
  or the Coordinator; and **Shepherding**, for an active elder;
- **For you**: **Away dates**; **Talk outlines**; **Pioneer hours** with this
  month's hours ("32 of 50"), read each time More opens; and **Emergency info**
  for the family. The person's report and the application for auxiliary
  pioneer service are under **Service**, in the bar;
- **This app**: **Reminders** (On or Off) and **Text size**, which open
  Settings at that card, and **Settings**. Where the browser allows alerts, More
  asks WordPress each time it opens whether the reminders are on: since plugin
  0.1.314 Settings is drawn, and asks this itself, only while it is open.

An administrator connection's rows are under "Administrator mode" below.

What is not known is left out, never shown as none, and no row names a person.
Over the saved copy only the rows that work without WordPress are there, under
a note which says that what needs a connection is not shown. (The Overview has
only a short line in its header, "Saved copy from 10:00".) The page a row opens has a **More** button at the top that goes back (only
its arrow on a narrow phone), and **More** stays marked in the bar.

- **Notice board**: every notice for this person, opened or not, with its
  categories and files. The files are above the text (since plugin 0.1.330).
  Since plugin 0.1.332 an open notice shows a picture itself, here, on the Overview
  and where notices wait for approval, and of a PDF the first page where the browser
  draws one as a picture (Safari, so every iPhone and iPad); a tap opens the file.
  Names are only for who adds or removes a file. A file over 2 MB, or one that
  can't be read or drawn, is a line that says what it is. They are read one at a
  time, once they are nearly on the screen, and the last six are held in memory
  until the connection ends. Those of the pinned notice are read as soon as the
  notices have come, before the page is drawn, and are saved encrypted with the
  saved copy, so that the next start shows them at once and the saved copy has
  them too (see PRIVACY-SECURITY.md for when they are deleted; the administrator
  app saves them as well, but not the text of the notices, so that a start without
  a connection shows none). While one is read, its place on the page is kept free:
  WordPress says how large a picture is, and a PDF counts as an upright A4 page. A short one that is not opened yet shows whole, with
  **Mark as read**; one that was opened says "Read". A board that could not be loaded says so and offers
  **Try again**. A refresh and a tapped alert may ask for the notices at the
  same time: the ones asked for last count, whichever answer comes first.
  An elder can also write for the board; see
  [Notices for approval](#notices-for-approval).
- **Hall cleaning**: **Plan hall cleaning and gardening**, to choose one of our
  groups, or one of the other congregations at the hall (since plugin 0.1.200),
  for each duty week by week. Below the weeks, **Fill weeks with a pattern**
  gives unplanned weeks to groups and congregations in turn, and **Share rota
  (PDF)** shares the next 26 weeks with congregation names only, for the other
  congregations. **Refresh** keeps what was chosen and not saved, and shows
  the rest as WordPress has it now. Saving sends both duties of each week that
  was changed, the one not touched as the newest plan has it. When a duty
  chosen here was changed elsewhere too, the choice stays and the page says
  that saving will keep it.
- **Talk outlines**, when the public talk overseer has turned on outline
  suggestions and this publisher is an approved public speaker: the list is
  sent as a suggestion (`POST /my-public-talk-outlines`). It does not change
  the schedule or anyone else's outlines. **Refresh** leaves ticks that were
  changed and not sent. See `docs/PUBLIC-TALKS.md`.

### Notices for approval

Since plugin 0.1.322 every elder can write for the Notice board, and the
Coordinator or the Secretary approves it. WordPress says who: `GET
/messages?board=1` has `canPropose` for who sends and `canApprove` for who
approves. Everybody else sees the board as before, and the page never asks for
`GET /messages/proposals`.

- **Write a notice**, at the top of the Notice board, opens a form with the
  title, the text, the category, who it is for and how long it shows. **Change**
  on a notice opens the same form with what the notice says, and **Keep the end
  date** chosen. The form has no pin and no way to turn a notice off, because the
  Coordinator and the Secretary do that. Since plugin 0.1.330 a new notice can
  bring documents and pictures, up to three files with the limits of the
  administrators' form; they come before the text, which is then optional. A
  change brings no file, and its text is optional when the notice has one. The
  form says that one of the two reads the notice first, and for a change that the
  notice stays as it is until then.
- **Send for approval** sends it (`POST /messages/proposals`). When the answer
  does not come, or WordPress refuses, the form stays with everything in it; the
  same words are sent again under the same `id`, so a second try is never a
  second notice.
- **Waiting for approval** stands above the notices while something waits. An
  elder sees their own there, with **Take back**, which puts the words and the
  files in the form again. Below it, **Answered in the last 30 days** has the title, "Approved"
  or "Not approved", by whom and when.
- Since plugin 0.1.328 one that was not approved also shows the reason, when
  there is one, and **What was sent**, folded. **Revise and resend** opens that
  text in the form with the reason above it, and sends it as another notice. For
  a change it stands beside what the notice says now when that is something else
  than it was written on, and it becomes a new notice when that one is off the
  board. A second press opens what was corrected already, not the first text;
  **Start again** does that. It is not offered for a change while another change
  to that notice waits. Once the text was sent again, "Sent again" stands there,
  on every device; taking that one back brings the button back, with the words
  that were taken back. The list starts open while one of the person's own is
  still to be corrected, and otherwise folded; it stays as they fold it until
  another one is not approved.
- The Coordinator and the Secretary see everybody's, on the administrator page:
  who wrote it, whether it is new or a change, who it is for, how long, and the
  whole text; for a change also what the notice says now. **Approve** and **Not
  approved** each ask once. The files of a new notice are listed with it and open
  as those of a notice do; since plugin 0.1.330 WordPress approves one with files
  only when the page says that it showed them. Since plugin 0.1.328 the second has room for a reason
  (`decisionNoteMaxChars`), which stays when the answer does not go through. When the notice was changed or taken down meanwhile
  the page says so, and only **Not approved** is left.
- The list is read when the Notice board opens, on **Refresh**, after each of
  these actions and after a change to the board, not on a timer. It is held in memory only and never in the
  saved copy, so without a connection there is no such section.

The routes, shapes and error codes are in
`contracts/fixtures/mobile-notice-proposals-v1.json` and in
[MOBILE-API.md](MOBILE-API.md#notice-board).

### Privacy notice

Since plugin 0.1.239. When the Secretary or Coordinator has switched on the
congregation's privacy notice, and this person has not yet confirmed reading
it, the web app (participant or administrator) shows the notice before
anything else, with one button and Disconnect. Pressing the button records
that the person has read it, once for all their devices; it is not a request
for permission. The notice arrives in `GET /me` (`privacyNotice`) and the
button sends `POST /privacy-notice/acknowledgement`; no scope was added. An
app opened from its saved copy without a connection asks only when it next
reaches the server. Both apps look for a notice at every start and on every
Refresh, so one switched on (or sent out again) while the app stayed open is
shown at the next Refresh; a `GET /me` that asks for the notice is honoured
even when another request of the same refresh failed. What a group overseer
had typed and not yet sent is kept, hidden, while the notice is up. See [MOBILE-API.md](MOBILE-API.md#privacy-notice).

### Schedule

Since plugin 0.1.221 the bottom bar has **Schedule** after **Overview**: the
same read-only congregation schedule an Android participant phone shows. It
is loaded when the tab is opened (and on **Refresh assignments** while it is
open), with one signed `GET /schedule` for the same dates as the Overview (two
days back, about 15 weeks on); it is never one of the Overview's own reads.

- One week at a time, from Monday, starting at the congregation's current week
  (the site's date in the answer). ‹ and › move a week (up to the loaded
  dates), and **Back to this week** and **Show all dates** do what they say.
- The week's midweek meeting (its date, "Meeting cancelled", "Meeting moved
  from …" or "Circuit overseer visit this week.", the Bible reading, each part
  with its section, minutes, song and start time, and who has each role, or
  "Not assigned"; a circuit overseer's service talk names him), the **Support
  team** (each role held, "Sunday meeting only" for a one-meeting role), the
  weekend **Public talk** (title, song, speaker, chairman and Watchtower
  reader, with **Provide hospitality** for a visiting speaker as on the
  Overview) and the **Service schedule** duties.
- Since plugin 0.1.325 a weekend with a **Watchtower conductor** names him on
  the talk's card, or on a card of its own when no talk is planned. The weekend
  of a circuit overseer's visit shows his public talk, the 30-minute Watchtower
  study, his concluding talk and the closing song, with "Title to be announced"
  until a title is typed; a Watchtower reader shows there only when one is
  named. Nothing about a conductor shows while none is chosen in WordPress.
- Since plugin 0.1.337 a weekend with a **livestream or recording from the branch
  office** has a card **Branch programme** (**Livestream** before 0.1.338) with its
  title, the opening prayer and the closing prayer, and nothing of a talk. The
  Overview calls an own prayer by what it is, with "Branch programme:" and the title
  beside it.
- Since plugin 0.1.329 the names of a month are there once whoever plans that
  schedule has published them. Until then an empty place says "Not published
  yet" in place of "Not assigned", a midweek programme without any name says
  "Names not published yet" once, and a section the week has nothing of yet says
  so under its heading. The Overview, the reminders and the Inbox say nothing of
  a part that is not published, and the next public talk shows once it is. The
  rules are in `MOBILE-API.md` (Schedules that stay a draft).
- A special event says which meetings it cancels, here and on the Overview. A
  cancelled weekend meeting has a card of its own, "Meeting cancelled", in the
  place of its talk; a part in that talk opens the schedule there. A cancelled
  midweek meeting's programme is listed only while somebody is still assigned
  in it.
- The person's own rows are tinted and marked **You** (VoiceOver: "Your
  assignment"), matched by their linked publisher, never by name.
- Nothing on it can be changed: the web app shows no Assign, Change or Clear
  button whatever the answer says. WordPress sends this device the Android
  participant view, with every change policy off, no notices from publishers,
  no weekly support message and no manager fields.
- A site with an older plugin answers `404` (or `403`
  `mobile_scope_forbidden`): the app says "Schedule isn't available on this
  site yet.", hides the tab and deletes only the saved schedule; the Overview
  and its saved copy stay, without **See schedule**.
- **See schedule** on the Overview opens it at the week of that part, scrolled
  to its row, which takes the focus and is highlighted for about 3 seconds, as
  **Show in schedule** does in administrator mode (see below). The schedule is
  loaded again first, so a part that has moved to another week is found there,
  and one that has gone says so at the top.

### A publisher's own territory cards

Once any card has been given to a publisher (plugin 0.1.290), every publisher's
**Maps** view lists the cards they hold with the date each is due (120
days), lets them open the saved S-12 map, return the card, and ask for one. The
app asks for `GET /my-territories` only when `GET /me` offers it. An opened map
is saved encrypted on the device like a servant's, while **Keep a copy** is on,
and removed at the next successful refresh after the card is returned.

A return or request that WordPress refuses (the card is already returned, a
request is already waiting) loads the list again before the reason is shown.
When WordPress answers that the person has no such page (403 or 404, for
example after their last day), the Maps button is left out until a
refresh is answered. Someone who stops being the territory servant keeps only
the saved maps of the cards they hold themselves.

**Return card** asks once more, with the day the card was completed, before
anything is sent; **Cancel** brings the button back. While a request for a card
of their own waits for an answer, it is shown in place of **Request a personal
territory**.

In the administrator shell the linked publisher's own cards are under **My
territory cards** on the Overview, with the same map, roads, two-step return
and request (since plugin 0.1.304), and a tapped
reminder about such a card opens it. For a territory servant a territory
reminder opens the **Maps** tab, and **Give out** offers **Publisher** when
`GET /territory-servant` lists publishers.

### Territories, for a territory servant

When the Coordinator or the Service Overseer ticks **Territory servant** on a
publisher's record, that publisher's web app shows a **Maps** button
(no WordPress login is needed). It has:

- **Card requests**: open requests first, each with **Approve** or
  **Decline**, the group's note (line breaks kept) and the day it was asked.
  A request for any free card asks which of that group's free cards to give;
  when the group has none it says to choose one in WordPress. A publisher's
  request for a card of their own asks which free card to give, of any group
  the servant may give out. A request for a
  named card offers **Approve** only while that card is in and belongs to the
  request's group; otherwise it says why (for example "Territory 3 is out.
  Decline it, or mark the card returned first.") and keeps **Decline**.
  Requests decided in the last 30 days are listed under **Decided recently**.
  Request times are stored in UTC; the app shows them as the congregation's
  dates in the site's time zone (`timeZone`) from the answer, using the
  offset in force on each time's own day, so daylight saving is followed. A
  fixed offset such as `+02:00` is added directly; if the browser does not
  know a named zone, the UTC date is shown.
- **All cards**, each with who has it ("Out: Group 1 since 2 Nov 2029",
  "Out: circuit overseer …", "Available" or "Not given out by a group").
  **Open card** shows the saved S-12 map and its roads, **Give out** (to the
  card's group or the circuit overseer, dated today unless changed) and
  **Mark returned** (dated today unless changed; the date is always sent).
  The map fills in when it arrives without closing a form that is open.
  A card that is not house-to-house says so ("Business", "Letter writing"), here,
  among a publisher's own cards and wherever a card is chosen. When the list has
  more than one type, buttons above it ("All 14", "House-to-house 12",
  "Business 2") show one type at a time.
- **S-13 territory record**: choose a service year (the current one and the
  five before it, shown as "Service year 2030", since WordPress sets the month
  a service year starts) and **Share S-13 PDF** to send it with the share
  sheet, or download it where sharing files is not available.

Adding, editing or deleting territories, maps, which group a card belongs to,
road progress, boundaries, history, and giving a card to a named overseer stay
in WordPress. The app asks for `GET /territory-servant` with the existing
scopes (no new scope). Older plugins do not answer it (404), and the Overview
loads without it. WordPress checks the tick on every request, so unticking the
publisher, or making them inactive, removes the view at the next request with
"This device can no longer manage territories." Any other failure to load the
territory tools on **Refresh assignments** keeps the last list and says the
territory tools could not be refreshed. If someone else changed a card or
request first, the list is loaded again and WordPress's reason is shown (for
example "Territory is already assigned."). The answer never has more than 500
cards or 500 requests; a larger one is refused. The routes and shapes are in
`contracts/fixtures/mobile-territory-servant-v1.json`.

### Group reports, for a group overseer or assistant overseer

Since plugin 0.1.226 the overseer and the assistant overseer of an active
group (the group's **Overseer** and **Assistant** in WordPress) see their
group's field service reports on their ordinary publisher connection, with no
WordPress login and no new scope. `GET /me` then carries `groupLeader` (the
groups he leads, each `{id, label, role}`, with `canReadReports` and
`canEnterMissingReports`); when he leads no group the key is absent, and older
plugins never send it, so the page shows nothing new. A missing or malformed
`groupLeader` counts as leading no group.

- The **Service** view adds a card after his own report, named for his group
  (for example **Group 2 reports**). It is the administrator web app's Field
  service section (`./admin-ops`), loaded when the Service view first opens and
  kept while he switches tabs: **Previous** and **Next** for any month (it
  opens on the latest month whose reports are due), **Refresh**, and **Share
  PDF** for one of his groups (no "All groups"), shared with the share sheet or
  downloaded.
- Reports already saved for the month are read-only, marked **Saved** with who
  sent them, with the remarks WordPress sends; he asks the secretary to change
  one. On his own row, and on the rows of people he may report for from his
  own app (family, **Report for someone else**), WordPress sends remarks only
  when the report was sent from an app, as `GET /reports` does; notes the
  secretary recorded there are not sent. For a publisher with no saved report
  in last month or this month (in the site's time zone; the months a
  publisher's own app may send) he can fill in the report (`canEdit: true` on
  that row). **Send reports** sends only the rows he filled in, as
  `{participantId, ministry, bibleStudies, hours, pioneerAux, remarks: ""}`
  (no group, never a clear); WordPress records it as sent by him. When every publisher has a saved report, the card says **All
  reports sent** and offers nothing to send.
- A report he fills in carries no remarks: those rows have no **Remarks** box,
  and the card says "Comments can't be added to a report you fill in. Tell the
  secretary directly." WordPress refuses any other remarks on this path with
  `400` `remarks_not_allowed`, whose message the card shows.
- In a month where nothing can be filled in, a missing report reads **Not
  sent.** and the card says, in Android's words, either **This month has not
  started** ("Reports for this month can be filled in from the 1st.") for this
  device's month or a later one, or **This month is closed** ("Only last
  month's and this month's reports can be filled in here. Ask the secretary
  about any still missing.") for an earlier one. Near midnight on the 1st the
  site's day may differ from the device's, so a month WordPress has not opened
  yet still reads as not started.
- His fill-in follows the rules of a report sent from an app, as the
  publisher's own form does: Bible studies, hours or **Auxiliary pioneer**
  tick **Shared in the ministry**; **Hours** shows only for a pioneer or when
  **Auxiliary pioneer** is ticked; at most 744 hours. Each row is checked
  before sending, and the message names the publisher. WordPress's own
  refusal (`400` `report_needs_ministry`, `hours_not_reported`,
  `remarks_not_allowed` or a general validation error, `409`
  `report_month_closed`) is shown in its words, and nothing he typed is lost.
- If someone sent one of those reports first, WordPress answers `409`
  `report_already_sent` (or `403` `group_leader_outside_group` when a
  publisher has left his groups): nothing is sent, the month is loaded again
  and the card says why. What he typed for publishers still missing is kept,
  in memory only, across every reload of the card (this one, **Refresh**, his
  own report sent above, a report alert opened, or a month that failed to
  load), keyed by publisher, group and month; a row saved meanwhile shows
  what WordPress saved. A `500` (WordPress could not read his leadership, or
  another failure) keeps the card and what he typed, and says to try again.
- When he sends his own report, or one for someone he may report for (family,
  **Report for someone else**), from its card, the report cards above are read
  again and only that month is drawn again, so it shows as sent; what he
  typed in the other forms above, and a form opened with **Send early**, stay
  as they are.
- WordPress checks his leadership on every request. `403`
  `group_leader_required` (he no longer leads an active group, has left, or is
  no longer an elder or ministerial servant) removes the card with "This device
  can no longer show your group's reports."; a refresh whose `GET /me`
  answers without `groupLeader` removes it too. A `GET /me` sent before that
  refusal but answered after it does not bring the group back (as on
  Android); the next refresh reads `GET /me` again. A refresh that fails
  (WordPress answers `GET /me` with `500` when it cannot read his leadership,
  or the network or another request fails) keeps the card and what he typed
  in memory: it is hidden, and sends nothing, while the page shows the saved
  copy or the emptied views, and shows again as it was when a refresh
  succeeds. A request after WordPress ended the connection removes every
  view, as elsewhere.
- The card sends only `GET /field-service`, `PUT /field-service` and `GET
  /field-service/report`, signed by this device; a month's list is shown only
  when the answer says `groupLeaderAccess: true`. If his own report or the
  Service view finds the connection ended, the group's card goes with every
  other view.
- Nothing about the group is saved on the device: not in the saved copy, not
  in local or session storage, not in the service worker. The card is cleared
  with the other private views (disconnect, reset, a connection WordPress
  ended, the administrator hand-over) and is not shown with the offline saved
  copy (it waits in memory for the next refresh that succeeds); like every
  view it is hidden while the page is in the background.
- An Inbox **Field service report** alert (`targetTab: field_service`) opens
  the Service view, moves to the group's card and shows the alert's month,
  unless the card holds reports he typed and has not sent for the month it
  shows; then it keeps that month and what he typed.
- Group directory, emergency information, meetings for field service and
  territory cards are not on this path. The routes, shapes and error codes are
  in `contracts/fixtures/mobile-group-leader-v1.json`. A browser key is weaker
  than an Android Keystore key, so a group overseer should use the web app
  only on his own device with a screen lock.

### Public witnessing

Since plugin 0.1.308, for a publisher approved for it (`publicWitnessing` in
`GET /me`): **More > Public witnessing**, in both modes. It lists the shifts of
the next four weeks by day, with **All**, **Free places** and **My shifts**.
**Book this shift** books at once, except on a day in the person's away dates,
when it asks first. **Cancel my booking** always asks, and says when the
Service Overseer and the Coordinator will be told (under 48 hours before the
start). Another shift at the same time and a full shift have no button. Each
shift shows the names of the others booked on it, as WordPress sends them, and
says above **Book this shift** that other approved publishers will see the
person's name. After a refusal the page says why and reads the list again; when the person is no
longer approved, the page closes. The list is kept in memory only. The routes
and refusals are in [MOBILE-API.md](MOBILE-API.md#public-witnessing), and the
rules in [PUBLIC-WITNESSING.md](PUBLIC-WITNESSING.md).

### Pioneer hours, for a regular pioneer

Since plugin 0.1.240 a current publisher whose record says **Regular pioneer**
keeps their hours day by day, on their ordinary publisher connection, with no
WordPress login and no new scope (`assignments:self`). `GET /me` then carries
`pioneerHours: true`; the key is absent for everyone else (a special pioneer
and a field missionary included), and older plugins never send it, so the page
shows nothing new. Since plugin 0.1.269 an auxiliary pioneer has the section
too, for the months they are approved: `GET /me` then carries
`pioneerHoursAuxiliary: true` instead (never both). What differs for them is
in the last point of this list; everything else is the same.

From schema 1.0.86 a special pioneer and a field missionary have the section
as well (`pioneerHoursTotals: true`, read with `totals=1`), without any goal:
the top says "Hours 16 h 30 min · Credit 8 h", "Together: 24 h 30 min" and
"This month: Hours 6 h 30 min · Credit 8 h", there is no 55-hour limit, and
the row in **More** shows "6 h, credit 8 h".

The monthly report of a regular pioneer, special pioneer or field missionary
then has a **Credit hours (optional)** box under the hours ("Not part of the
hours above."), shown only when WordPress says `reportsCredit`; the
**Field service** card has it on the same publishers' rows and on a saved
report that holds credit hours. A page without the box never sends the key, so
WordPress keeps what it has. **Use my pioneer log** puts the time in the
ministry into **Hours** and the credit time into **Credit hours**. Both boxes
become what the log holds: a kind of time with nothing logged empties its box,
and the note says so when the box held a figure. A month with nothing logged at
all changes neither. From a WordPress without the box the credit time is left
out, and the page says so. The button, and **Carry forward** for the minutes
left over, are the same in an administrator's own **My report**
(`pioneerLogReportBlock` in `./core` draws both); each tap reads the log again.

- The **Service** view shows a **Pioneer hours** button above the report cards,
  and **More** has a row that opens the same section, with this month's hours.
  Nothing about the hours is read at start-up or when the Service view opens:
  the section loads when the button is tapped (`GET /pioneer-hours`), and
  **Back to my report** closes it.
- It is drawn by `./admin-ops` (the same section the administrator web app
  shows) and says what the Android app says: **This service year** / **Last
  service year**, the year ("September 2026 to August 2027"), "21 h 30 min of
  600 hours" with "578 h 30 min to go" or "Goal reached", "This month: 5 h of
  50 hours" when the year shown holds today, and "Hours and credit hours count
  together." Then **Add hours** and a switch between three views of the year
  shown, **Calendar** (the one it opens on), **Table** and **Credit**. The
  lines above stay in each view, and the view chosen stays while the section
  is open (it is not saved on the device).
- **Calendar** shows one month as a table of weeks, Monday first, with
  **Previous** and **Next** ("Previous month", "Next month") that stop at the
  service year's September and August. It opens on the month of the
  congregation's today, or on August for last service year. A day shows its
  number, its time in the ministry in short form ("2 h 30", "2 h", "45 min")
  and a diamond when it has credit hours ("Day with credit hours" under the
  grid); today has a thick border and an underlined number. "Today" and the
  days that can be opened come from WordPress's `today`, never from the
  device's clock. A day up to today is a button that opens the form for that
  day, filled in when the day has hours; a day still to come is dimmed and is
  not a button. Each day says its date and time in words to VoiceOver
  ("Tuesday 8 December, 2 h 30 min, credit 1 h", or "…, no hours"), today is
  `aria-current="date"`, the arrow keys move between the days, and nothing is
  told by colour alone. Under the grid are the month's totals ("Hours 23 h 30
  min · Credit 8 h").
- **Table** is the **Month by month** table (Month, Hours, Credit, with a
  Total row); tapping a month that has started shows its days.
- **Credit** shows **Credit hours** for the year shown: a table by assignment
  (only the assignments that have time, in the order they are offered) with
  the Total, then the days with credit hours, newest first (date, assignment
  and time, note). A day opens its form. With none it says "No credit hours
  yet. Add them with a day’s hours." WordPress sends no totals by assignment:
  the days shown are added up. The view says nothing about the month's
  limit on credit hours; that is the day form's.
- In the table a day shows its date, its time ("2 h 30 min", "Credit 1 h") and
  its note, with **Change** and **Remove** (two taps: **Confirm remove**).
  **Add hours**, **Change** and a day of the calendar or of the Credit view
  open a form: Day (the days of the year shown, never after the
  congregation's today, fixed when changing), Hours and Minutes, Credit hours
  and Credit minutes (optional), and a Note (optional, at most 190
  characters). Once there is credit time the form asks for the
  **Assignment**, one of the approved assignments WordPress lists
  (`creditKinds` of `GET /pioneer-hours`, in its order and words; the page's
  own copy of the six stands in when an answer has none). It starts on the
  day's own assignment, or on the one saved last on this page, or on that of
  the latest day with credit hours; with none chosen **Save** waits and the
  form says "Choose the assignment for the credit hours." The credit hours of
  one calendar month can be at most 55 hours together, whatever the
  assignments (`monthCreditLimitHours` of `GET /pioneer-hours`; time in the
  ministry is not limited). Under the credit boxes the form says what the
  day's month would hold after saving, counting the month's other days and
  the credit time typed ("Credit this month: 5 h of 55 hours."). When that
  would pass the limit it says "Credit hours cannot be more than 55 hours in
  a month." instead and **Save** waits, so nothing is sent; credit time that
  is not more than the day already held can always be saved, also in a month
  that is already over. An answer without `monthCreditLimitHours` (an older
  plugin) shows no line and checks nothing. WordPress checks again on every
  save: its refusal (409 `pioneer_hours_credit_limit`, when another device
  added credit time meanwhile) is shown as it words it, and the year is read
  again so the form counts with the days as they now are. It says "This day
  already has hours. Saving replaces them." when that is so. **Save** sends
  `PUT /pioneer-hours/{date}` with exactly `{minutes, creditMinutes,
  creditKind, note}` (`creditKind` is `null` when there is no credit time);
  **Remove**, also in the form of a saved day, sends `DELETE
  /pioneer-hours/{date}`. The answer's month and totals replace what is shown.
  A day whose assignment the list does not offer (a newer plugin) is kept and
  counts as "Other approved assignment".
- The last day that can be entered is the congregation's date as WordPress
  last sent it (`today`, which every answer carries, a save's and a removal's
  included). A page left open is read again (`GET /pioneer-hours`, without
  clearing what is shown) when it comes back in front, so the next morning
  offers the new day, also in a form left open. **Refresh** reads the open
  section again in place, after `GET /me`.
- WordPress checks on every request that the person is still a regular
  pioneer, a special pioneer or a field missionary (or, in auxiliary mode,
  still an auxiliary pioneer).
  `eligible: false`, or `403` `pioneer_hours_forbidden` on a write, shows
  "Pioneer hours are for regular and special pioneers, field missionaries and
  approved auxiliary pioneers." and takes
  the button away until `GET /me` says otherwise. Any other refusal is shown
  in WordPress's words, and a form keeps what was typed.
- The section sends only those three requests (and, for an auxiliary pioneer,
  the goal request below), signed by this device. Nothing about the hours is saved on the device (not in the saved copy, local or
  session storage, or the service worker), nothing is queued while offline,
  and the button is not offered over the offline saved copy: a refresh that
  falls back to the saved copy closes an open section. The section is
  cleared with the other private views (disconnect, reset, a connection
  WordPress ended, the administrator hand-over). Nobody else can read the log:
  see PRIVACY-SECURITY.md. The routes and shapes are in
  `contracts/fixtures/mobile-pioneer-hours-v1.json`.
- Since plugin 0.1.269 an auxiliary pioneer (an approved application for a
  month, or continuous auxiliary service from the month it began) shares
  this section for the months they are approved.
  - The page asks for the auxiliary answer only when `GET /me` said
    `pioneerHoursAuxiliary`: it then reads `GET /pioneer-hours?auxiliary=1`.
    For a regular pioneer it sends no such parameter. A page from before
    0.1.269 never sees the button for an auxiliary pioneer, because
    `pioneerHours` is still sent for regular pioneers only. An answer whose
    `mode` the page does not know is treated as "not available", not as an
    error.
  - The **Credit** view and the credit fields are not shown
    (`allowCredit: false`), there is no 600-hour year goal, and each approved
    month can be switched between a **30-hour** and a **15-hour** goal with
    `PUT /pioneer-hours/goal/{YYYY-MM}` (for months such as the Memorial
    season, the circuit overseer's visit, or a special or convention
    campaign).
  - The summary above the views shows the month, its hours against its goal
    and the goal choice. It follows the calendar's month, and in the
    **Table** view the month that is open; there the goal choice is shown
    once, in the open month's panel. **Previous** and **Next** redraw only
    the calendar and the summary, so the button tapped keeps the focus.
  - A goal is changed one request at a time. The buttons keep showing the
    stored goal until WordPress answers and take no tap meanwhile; if the
    change fails the page says so and the same goal can be tried again.
    After a change the focus returns to the goal buttons. An answer that
    arrives after the page moved on (a day was saved, another year opened)
    is dropped and the year is read again.
  - Only approved months can be filled in (`approved: true`). A month marked
    `readOnly: true` is one that is no longer approved but still holds the
    person's own hours: its days are shown and can be deleted, and nothing
    in it can be added or changed, the goal included. The page says "You
    are no longer approved to auxiliary pioneer in this month. You can still
    read these hours and delete them." A day opens with **Close** and
    **Remove** only, and the Table view's cards have **Remove** only. Every
    other month is empty and closed. When the last day of a read-only month
    is removed, the section is read again and the month is gone.
  - WordPress refuses anything else in its own words: `403`
    `pioneer_hours_month_not_approved` for a month that is not approved,
    `400` `pioneer_hours_credit_not_allowed` for credit hours, and "Enter
    the hours for this day." for a day with no time. After
    `pioneer_hours_month_not_approved`, `pioneer_hours_credit_not_allowed`
    or `pioneer_hours_goal_not_changeable` the open form closes and the
    section is read again, with WordPress's words above it, so it stops
    offering what was refused.
  - The section's requests are checked by the page before they are sent:
    `GET /pioneer-hours` may carry only `serviceYear` (four digits) and, from
    a section opened for an auxiliary pioneer, `auxiliary` with exactly `1`;
    every other request carries no query.

### Application for auxiliary pioneer service

Since plugin 0.1.240 a publisher applies to auxiliary pioneer from the app,
for themselves, with no new scope (`assignments:self`).

- Once `GET /reports` has said the person is not a pioneer, the **Service**
  view shows an **Auxiliary pioneer** button above the report cards. It opens
  the form over them (`GET /auxiliary-pioneer`, read only then); **Back to my
  report** closes it. Someone recorded as a pioneer since applying has no
  button; the answer in the Inbox still opens their applications (below).
- The form is the S-205b's: "Application for auxiliary pioneer service", the
  month (WordPress decides which: next month, and this month while the
  congregation's date is the 1st to the 7th; two months are offered as a
  choice; the months offered are `openMonths` as sent, never worked out from
  the applications listed), the tick "I wish to serve continuously as an auxiliary pioneer
  until further notice", the declaration that must be ticked ("I am of good
  moral standing and habits. I have made plans that will enable me to meet the
  hour requirement."), the person's name and today's date, and **Send**
  (`POST /auxiliary-pioneer` with exactly `{year, month, continuous,
  declared: true}`). Without the declaration nothing is sent: "Tick the box to
  confirm the declaration."
- **Your applications** lists last month's and later ones with their status:
  **Waiting for approval**, **Approved**, **Not approved** or **Withdrawn**.
  One that is waiting has **Withdraw** (two taps; `POST
  /auxiliary-pioneer/{id}/withdraw`). **Withdrawn** is also what an
  application nobody answered shows once its month is over (WordPress closes
  it). With no month offered (approved already, or the month applied for
  three times) the page says "Your application is waiting for an answer." or
  "There is no month you can apply for right now."
- Someone who may not apply sees WordPress's reason instead of the form (not a
  current publisher, not baptized, already a pioneer, already a continuous
  auxiliary pioneer). A `409` while sending or withdrawing (the month closed,
  the application was answered meanwhile, or the month was applied for too
  often: "You have applied for this month too many times. Speak to the
  secretary.") loads the form again and shows WordPress's words.
- The answer arrives in the **Inbox** (category **Auxiliary pioneer**);
  tapping it opens the Service view on the application, whatever the person's
  pioneer status is now. These Inbox items name the month applied for, not a
  report's month: for a group overseer they never move his group's card to
  that month or to the top, as a report alert does. An approved month's
  report form starts with **Auxiliary pioneer this month** ticked
  (`auxiliaryApproved: true` on that month in `GET /reports`), as it does for
  a continuous auxiliary pioneer. Nothing is sent until the person sends the
  report.
- Nothing about the application is saved on the device, and the button is not
  offered over the offline saved copy. The routes, shapes, wording and error
  codes are in `contracts/fixtures/mobile-auxiliary-pioneer-v1.json`.

## Administrator mode

Entering an administrator one-time code in the same installed web app hands
over to the administrator shell once the connection strictly validates as
`mode: admin` with a canonical role scope set. The shell renders one section
per granted responsibility:

- **Overview** — for every administrator device that reads the schedule, linked
  to a publisher or not. From top to bottom:
  - **Needs you**, in the navy header: how many kinds of things wait ("4 things
    to sort out") and when the next meeting is. Under it is one row for each:
    **Requests** (notices from publishers and auxiliary pioneer applications),
    **Map card requests** for a territory servant, **Notices to approve** for
    the Coordinator and the Secretary (since plugin 0.1.322), which opens the
    **Notice board**, **Reports missing** (counted from the 1st, for last
    month), and **Attendance to enter**, which opens the month of the latest
    meeting without one, or with only one of its two counts. Open parts of the
    coming meetings count as one kind and have no row of their own. "Nothing waiting" is said
    only when every number was read; until then it says "Checking what needs
    you…", and when one could not be read "Some numbers could not be loaded.".
    What is not known is never shown as 0. A number that is out of date after a
    change made on this device (attendance saved, a report or a notice to the
    scheduler sent, the person's own application for auxiliary pioneer service
    sent or taken back, a talk changed under Talk details), or that may be
    because WordPress did not answer when a request was dealt with or the
    schedule changed, has no row until it is read again. **Reports missing**
    has **Hide until next month** (since plugin 0.1.322), except for a
    Secretary, whose work the congregation's reports are: the row is gone on
    this device, and not counted, until the congregation's date is in another
    month. **More > Reports** still says how many are in.
  - **Notices**, under the header, as a participant has them (since plugin
    0.1.322), read with `GET /messages?board=1` after the numbers: every notice
    for the Coordinator, the Secretary and the Service Overseer, and for another
    account the ones its own publisher may see. What waits for approval is never
    among them. A change made on the
    **Notice board** shows here at once. When they cannot be read the last ones
    stay. They are not saved on the device, so after a start without a
    connection there are none until there is one again. A page opened
    before the update has none.
  - **This week’s meetings** (next week's once both are over): a card for each
    meeting with its date and up to three parts that nobody has, or whose
    holder can't do them; beside the heading, how many are open in all. The
    words of a part open the **Schedule** there; **Choose** or **Replace**, for
    whoever may change that part, opens the Schedule's own dialog over the
    Overview. A support duty for
    both meetings that is open at one of them only says "Also changes the
    Thursday meeting", on the row and before the change is confirmed. After a
    change the cards are drawn again, and **Undo** waits on the **Schedule**.
  - **Your own week**, for a linked administrator (`assignments:self`): the
    list a participant has in **Coming up**, by the same rules until **See all**
    is tapped, and always with the person's next part, whatever its date,
    because the header here does not have it, each opening the same dialog,
    with **"Can’t do this part?"** / **"I
    can do it after all"** when online. Below it are **My report**, **Pioneer
    hours** or **Auxiliary pioneer**, **My territory cards** and **My talk
    outlines**. An account that is not linked has no such section and no bell,
    and never asks for `GET /assignments` or `GET /inbox`.
  - **To do** (since plugin 0.1.321), for a linked administrator whose own
    field service report is due and not sent: the row a participant has, with
    **Hide until next month**. It opens **My report**.

  A start sends `GET /me`, `GET /territory-servant` and, for a linked
  administrator, `GET /assignments` together. The page is drawn from those, and
  then the schedule, `GET /overview/admin` (reports, attendance and notices:
  numbers only), `GET /messages`, `GET /hall-duties` and, for a linked
  administrator, `GET /reports` follow, two at a time, and
  fill it in.
  None of the last four is saved on the device. Without a connection the
  saved Overview and schedule show with a line in the header that says when
  they were saved, and with no button that changes anything in WordPress. When only `GET /assignments` fails, **Your own week** alone is the
  saved copy, and says so ("Your own week could not be loaded. Showing the
  saved copy (10:00)."); nothing in it can be changed, so a talk that was there
  only to offer hospitality for is left out. The rest of the page works as
  always. A plugin without `GET /overview/admin` (404) has no rows for reports
  and attendance.

  **See schedule** in a row's dialog opens the Schedule tab on that
  assignment's week, which loads the schedule again, scrolled to that
  assignment's row. The row takes the focus, so VoiceOver reads it, and is
  highlighted for about 3 seconds; with Reduce Motion on, the page jumps to it
  instead of scrolling smoothly. Each row carries the Overview item id that
  names it (`meeting:{assignmentId}`, `support:{id}:midweek` or `:weekend`,
  `talk:{talkId}:{role}`, `service:{id}`), so no text is matched. A row that is
  still there opens even if it changed, and shows who has it now: a part or
  duty given to someone else, or a public-talk role that was cleared or
  reassigned. When no row is left (the part, week or talk was removed, or a
  meeting part or support duty was cleared), the schedule opens at its top
  under a note saying so, which takes the focus. The Overview and the Schedule
  both cover two days back to 106 days ahead;
- **More** — every section without a button of its own in the bar, in groups:
  **Meetings** (Requests, Public talks, Attendance, Special events), **Field
  service** (Reports, Field service meetings, and Public witnessing for an
  administrator linked to a publisher approved for it), **Congregation** (Notice board,
  Hall cleaning, Shepherding), **For you** (My report, Away dates, Talk
  outlines, Pioneer hours, Auxiliary pioneer, My territory cards and the
  family's Emergency info, each for a linked administrator who may use it) and
  **This app** (Connect phones, Settings). A row says how things stand where
  that is known ("3 waiting", "61 of 79 in", "To enter", "2 up now" (or, for who
  approves notices, "2 waiting" while some wait), "1 shift booked", the next date, or the group whose turn it is) and nothing where it is not, or where a
  change made on this device (a count saved, a notice posted or turned off, the
  hall plan changed) has put it out of date, until it is read again. It never
  names a person. **Refresh** reads the same as on the Overview, and says "Some
  of More could not be loaded." when a part of it did not come;
- **Schedule** — week-by-week congregation schedule (**Previous**, **Next**,
  **Back to this week**, **Show all dates**) with an **Edit mode** switch
  (off by default) gating compare-and-swap Assign/Change/Clear actions per swap
  scope, candidate conflict warnings, for a midweek part when each person last
  had it and how often with the same partner (since plugin 0.1.316),
  **Undo** banner & **Change history**
  restore dialog (since plugin 0.1.227), **Notices from publishers** with
  **Mark handled**, visiting speaker **Provide hospitality** / **Withdraw my
  offer**, and freshness rechecks. Since plugin 0.1.190 each week's card lists
  its support team once, under **Support team** with both meeting dates: each
  role is one row, which carries the id of each meeting it serves at
  (space-separated), and a role for one meeting says which ("Thursday meeting
  only"). Since plugin 0.1.191 its Change and Clear buttons follow the week's
  `supportPolicy`, the support roster's own archive and rights, not the meeting
  schedule's. Since plugin 0.1.194 an editor in Edit mode also sees each
  enabled role nobody holds, with Assign, including a role never filled or one
  cleared in WordPress or on a phone, and the Support team section shows
  whenever there is such a role. The open week's Change dialog offers Clear
  again, because the role stays listed and can be filled afterwards. Clear
  remains the only action where nobody new can be given the role (a cancelled
  week, or a role disabled in settings), with a confirmation that names the
  week. A device that cannot change support still sees only roles someone
  holds. On a device that manages public talks each visiting talk also says
  who offered hospitality, or "No hospitality offer yet.". Since plugin
  0.1.203 the rows and service cards this device's own person holds (matched by
  the linked participant id from GET me, never by name) are tinted and carry a
  "You" chip, which VoiceOver reads as "Your assignment". Since plugin
  0.1.325 the weekend's **Watchtower conductor** is a row of the talk's card,
  or "Conductor needed" with the reason; a device that manages public talks
  changes him for that weekend in Edit mode (`GET
  /public-talks/conductor-candidates`, `PUT /public-talks/conductor`), and a
  brother who is chairman or reader that day is listed but cannot be chosen.
  The circuit overseer's weekend has a card of its own beside a talk that has
  to be moved, which says "Circuit Overseer visit: move this talk" and keeps
  its buttons. Without a planned talk that card has **Choose chairman and
  reader**, as the visit has in Public talks: it opens Add public talk filled in
  with the date, "Circuit overseer" as the visiting speaker and the title from
  Special events. When somebody else planned a talk for that date meanwhile, the
  dialog closes, says so and shows that talk.
  The Overview's weekend card lists the empty chairman as an open part, with the
  same dialog.
  Since plugin 0.1.337 a weekend with a branch programme has only its two prayers to
  assign or change. **Add talk** and a talk's **Edit** offer **Branch programme
  (livestream or recording)** instead of a public talk; it is a talk again only in WordPress, or by deleting it and adding the talk.
  Since plugin 0.1.329 a schedule stays a draft until it is published, one month
  at a time. On a device that plans one of the four schedules a name that waits
  has a **Draft** badge, and a card above the week says which of its months are
  not published and how many names wait, in a warning colour from 14 days before
  the first one. **Publish** reads the names again and lists them by date, with
  who is away or no longer in the congregation on that day, how many people get a
  notice, and who has no app and so has to be told in another way. When the draft changed meanwhile the new list is shown and
  nothing was published. There is no way back to a draft. The same card is on
  **Public talks**, a month whose first name is near is a row on the Overview,
  and the reminder in the Inbox opens the Schedule at that week. A device that
  plans none of the four reads "Not published yet", as a publisher does;
- **Requests** (`schedule:read` plus at least one schedule swap scope, since
  plugin 0.1.227) — open "can’t do this part" notices from publishers
  (`GET /assignment-notices`), grouped by week with a summary card, **Show in
  schedule** (returning via the top-bar **Requests** back button; since plugin
  0.1.312 a field service meeting has **Change overseer** instead, which opens
  that date under Field service meetings), **Mark
  handled** (`POST /assignment-notices/{id}/handled`), and recently handled
  history. Since plugin 0.1.240 Requests also shows for an account that
  answers applications for auxiliary pioneer service (exactly the Coordinator,
  the Secretary or the Service Overseer: `canDecideAuxiliaryPioneer: true` in
  `GET /me` or `GET /schedule`, absent otherwise), even on a device with no
  swap scope. **Auxiliary pioneer applications (N)** comes first (`GET
  /auxiliary-pioneer/applications`, read when Requests opens): each waiting
  application with the publisher, "Auxiliary pioneer in January 2027",
  "Wishes to serve continuously, until further notice" when asked for, the
  group and when it was sent, and **Approve** and **Not approved**, each
  behind a question (`POST /auxiliary-pioneer/applications/{id}/approve` or
  `/decline`); then **Answered in the last 60 days**. The waiting list holds
  this month's and later applications only. Approving one that asked to serve
  continuously says what happens to the record, as the answer says:
  "“Continuous auxiliary pioneer” will be ticked on {name}’s record when
  {month} starts." (`continuousPending`, a month still to come), that it is
  now ticked (`continuousSet: true`), or that it could not be ticked
  (`continuousSet: false`). The approver's own application (`own: true`)
  shows "Another approver must answer your own application." in place of the
  two buttons and still counts; `403` `auxiliary_pioneer_own_application`
  shows the same words and loads the list again, without touching the
  device's scopes. A device with no swap scope is never sent `GET
  /assignment-notices` and shows the applications only. `403`
  `auxiliary_pioneer_forbidden` takes that part away until `GET /me` is read
  again; `404` or `409` on an answer (answered or withdrawn meanwhile, the
  person may no longer auxiliary pioneer, or the month is over) loads the
  list again and shows WordPress's words; **Not approved** stays possible. On
  **More** and the Overview, the Requests row says how many wait (notices and
  applications) by whichever of the schedule and Requests answered last;
- **Public talks** (`public-talks:candidates`, the Coordinator and the Public
  Talk Coordinator) — upcoming talks with **Edit talk details** and **Add
  talk**. Since plugin 0.1.188 it opens with a **Hospitality** summary of the
  visiting speakers still to come, each with its host or "No offer yet" (and
  whether the speaker stays for hospitality), and each talk says who hosts,
  even on a device not linked to a publisher, which can't offer itself.
  WordPress tells only devices that manage public talks who hosts. Since
  plugin 0.1.192 the talk editors have **Hospitality from**, to tick the
  groups whose publishers may offer (none ticked lets anyone; an edit that
  doesn't change them leaves them as they are), and the summary says which
  groups may. A host outside the named groups is told on the card that they
  couldn't offer again, and an offer refused because someone offered first or
  the groups changed reloads the talks before the reason is shown;
- **Maps** (**Territory** before) — allocated or congregation-wide cards with request,
  completion, and approval actions per territory scope. When WordPress says
  the device's person is a territory servant (the Coordinator, the Service
  Overseer, or a WordPress login whose linked publisher is ticked), the tab
  appears even without a territory scope and uses the territory servant tools
  described above: who has each card, approving any request (choosing the card
  for a request for any free card), **Give out**, **Mark returned** and the
  **S-13 territory record**. **Request a territory card** still offers only
  the device's own groups (from `GET /territory-requests`), and a refused group
  shows WordPress's reason. The servant tools do not depend on that list: if
  WordPress refuses or fails it, the button is hidden and the servant list
  and tools still load. If `GET /territory-servant` fails when the shell
  starts, it is asked again on **Refresh section** and when Maps opens;
- **Field service**, **Directory** (add publishers, and edit names and group; **Roster** was merged into Directory in plugin 0.1.216), and **Emergency**
  maintenance per matching scopes. **Field service**
  opens on the latest month whose reports are due (last month), which
  WordPress names (`GET /field-service` with no month), and **Previous** and
  **Next** reach any other month, this one included. Every read sends
  `includeInactive=1`, so inactive publishers (Active off, no last day) are
  listed after the active publishers with an **Inactive** label, as in
  WordPress; administrators also get an **All groups** / per-group selector,
  **All / Missing / Reported** filters preserving unsaved edits, group badges,
  and a live **Monthly summary (S-1)** totals card (since plugin 0.1.237).
  For **All groups** the card also shows the server's sentence about the branch
  report when there is one, such as "2 late reports from earlier months also count in this S-1"
  (`branchReport.note`, from schema 1.0.87); the card's own totals do not change.
  **Emergency** shows read-only family contacts for `emergency:read` devices,
  and when `canManageEmergency` is true (Secretary and Coordinator, since plugin
  0.1.237) opens full read/write management of families/members, encrypted
  records, family invites, and deletion requests.
- **Families** (since plugin 0.1.336), beside **Directory** and **Emergency**
  under **People**, for the Coordinator and the Secretary only: the families
  under their service group, in the congregation's own order, each with its
  members, who is the **Primary contact**, who **Can send reports** for the
  others, and who is **No longer current**. **Add family**, **Edit** and
  **Delete** work in a dialog that also says what went wrong. **Edit** reads
  the family with its notes first, as the list leaves them out, and a member
  who is no longer current stays in it until someone takes them out. **Delete**
  asks first: the family's emergency record and invitations go too. It uses
  only the `/families` routes, and `GET /emergency-participants` for who can
  be a member, so nothing here reads an emergency record or an invitation;
  those are on **Emergency**, and a button on each page leads to the other.
  The contract is `contracts/fixtures/mobile-families-v1.json`.
- **Notice board** (since plugin 0.1.306; **Messages** before) — the notices,
  each with **Mark as read** until it was read on this device (since plugin
  0.1.322; not on the person's own), and for the Coordinator and Secretary
  posting, editing, pinning, files and turning off (since plugin 0.1.328 closing
  the form of **Edit** asks before it discards what was changed). Since plugin
  0.1.330 **Document or picture** comes before the text in the form, and with a
  file the text is optional. Since plugin 0.1.322 they
  also approve what the elders write, and the Service Overseer, who could post
  until then, sends notices for approval like an administrator linked to any
  other elder (see [Notices for approval](#notices-for-approval)).
- **Hall cleaning** — the cleaning plan with per-week editing for the
  Coordinator and cleaning coordinators, choosing among our groups and the other
  congregations at the hall, with **Fill weeks with a pattern** and **Share rota
  (PDF)**.
- **Field service meetings** (`field-service:read` and `field-service:write`,
  since plugin 0.1.228) — add, edit, and retire weekly or monthly repeating
  arrangements (including Midweek, Cart Witnessing, and Afternoon Witnessing,
  whole-congregation meetings when allowed, and brother rotations), cancel,
  change, or restore individual dates across the coming 6 weeks or add one-off
  meetings (`GET/PUT /field-service-meetings`), choose another brother for one
  date with **Change overseer** (since plugin 0.1.312; the order of the
  brothers stays as it is), let groups take turns on a Cart Witnessing meeting
  and skip or hold its dates under **Whose turn** (since plugin 0.1.334, only
  for an account that looks after every group; others read it; asked for with
  `groupTurns=1` once the loaded core module knows it), and share a 1–3 month schedule
  PDF (`GET /field-service-meetings/schedule-pdf`). The first turn a form offers is
  never today once today's meeting is over by WordPress's clock (`now`). Each skip,
  hold and undo says whose turn was shown (`turnGroupId`); when the turns have moved
  since, WordPress refuses it and **Whose turn** opens again with the new ones, the
  focus on the sentence that says so;
- **Shepherding / Group visits** (`schedule:read`, or `session:self` for active elders since plugin 0.1.235) — the
  Coordinator and active elders can view all shepherding calls (including a dedicated **Completed** filter alongside **Upcoming**, **Past**, and **All**, excluding completed calls from **Upcoming**), add/edit calls with **Date TBD** support, surname-sorted family/publisher multi-select, exact-2 visitors (at least one elder), encrypted notes, and **Mark done** (`GET/PUT /shepherding-calls`); **Delete** stays Coordinator-only (`canDelete`). Participant-mode active elders access **Shepherding** through **More**. Since plugin 0.1.323 **Last visits** beside the calls shows when each publisher was last visited, read when it is opened (`GET /shepherding-calls/overview`), with **Add call** for each and, for who is due, **Skip for 12 months** (`PUT /shepherding-calls/skips/{id}`); a page that still holds an older core module leaves it out. Service Overseers continue to open directly on **Group visits** with schedule generation preview/save and PDF export
  (`GET/PUT/POST .../group-visits`, `GET /group-visits/schedule-pdf`);
- **Special events** (`schedule:read`, Coordinator only, since plugin 0.1.234)
  — under **More > Special events**, only the Coordinator adds, edits
  (with editable titles across `assembly`, `convention`, `circuit-visit`,
  `memorial`, `branch-visit`, and `other`), and deletes special events and
  weeks (`GET/POST /special-events`, `PUT /special-events/{id}`,
  `POST /special-events/{id}/delete`). Since schema 1.0.85 the dialog asks
  which meetings the event cancels, the midweek meeting, the weekend meeting,
  both or neither, and the schedule, the support duties and the Overview's
  meeting cards follow that for each meeting. All connected publishers see
  the title and dates of upcoming special events on **Overview**
  (`GET /assignments`) and as banners on overlapping **Schedule** weeks
  (`GET /schedule`); the dialog says titles are shown to all publishers.
  Notes are never shown to publishers; in WordPress they are visible to
  those who manage the meeting programme (Coordinator and Secretary). A
  blank Circuit Overseer name on a new circuit visit takes the name saved
  in WordPress Settings. An event this app cannot fully read (for example
  a newer event type) is listed with **Delete** only, to be edited in
  WordPress, and one it cannot read at all is left out of the list. Since
  plugin 0.1.325 (`weekendProgramme: true` in the answer) a circuit visit also
  has the titles of the weekend's public talk and concluding talk and the
  weekend's closing song; an older plugin is never sent these three fields;
- **Public talks & Talk programme** (`public-talks:swap`, since plugin 0.1.229)
  — from the **Public talks** section, the window for a talk offers the outline catalogue and shows when an outline was last given and is planned at the hall (since plugin 0.1.316), the **Schedule** view exports a public talk schedule PDF (`GET /public-talks/schedule-pdf`), **Away talks** lists (`awayTalks` from `GET /public-talk-programme`), adds (`POST /public-talk-away`), edits (`PUT /public-talk-away/{id}`), removes (`POST /public-talk-away/{id}/delete`), and exports (`GET /public-talk-away/schedule-pdf`) away speaker assignments, and **Programme** manages outlines, local speakers, visiting speakers, incoming outline suggestion settings and accept/reject reviews (`POST /public-talk-outline-suggestions/{id}/review`), auto-fill preview/apply (`POST /public-talk-auto-fill/preview` and `/apply`), and talk CSV import (`POST /public-talk-import`);
- **Overview & More self-service on administrator devices** (`assignments:self`, since plugin 0.1.229)
  — linked administrators have **My report** (`GET/PUT /reports`, also surfaced at the top of **Field service**), **My talk outlines** (`GET/POST /my-public-talk-outlines`) on **Overview** (and **Talk outlines** in **More**), and **Family emergency info** (`GET/PUT /self-emergency-info`) as **Emergency info** in **More**, as a participant has it, when online, with the same card on the **Overview** while the elders ask for it (see "The request to look at the family's emergency info"); none of those personal payloads are saved to IndexedDB. Since plugin 0.1.240, beside each **My report** button a linked administrator who is a regular pioneer (`pioneerHours: true` in `GET /me`) has **Pioneer hours**, and every other linked administrator has **Auxiliary pioneer**; since plugin 0.1.269 a linked administrator who is an approved auxiliary pioneer (`pioneerHoursAuxiliary: true` in `GET /me`) has both, **Pioneer hours** first: the same two sections as on a publisher connection (see "Pioneer hours, for a regular pioneer" and "Application for auxiliary pioneer service"), opened over the section with **Back to Overview** or **Back to Field service**, and never saved on the device. An approved month is ticked in **My report**, and in the **Field service** list a publisher with an approved month and no saved report starts with **Auxiliary pioneer** ticked and the line "Approved as an auxiliary pioneer for this month." (`auxiliaryApproved: true` on that row); a row nobody touched is still not sent;
- **Connect phones** (every administrator; the links and codes `schedule:read`, Coordinator or Secretary, since plugin 0.1.228; **Connect** before)
  — create single-use, 24-hour participant connect links (`POST /connect-links`),
  view recent link status (`GET /connect-links`), and revoke waiting links
  after the two-step typed-name confirmation (`POST /connect-links/{id}/revoke`).
  Since plugin 0.1.230 the section follows Android's More > Connect phones
  "Connect someone" flow, as far as a web device may. The list's people
  carry `kind`, `roleLabel`, `available` and `reason`, its rows
  `clientType`, `kind` and `roleLabel`, and the list `webCodes`
  (contracts/fixtures/mobile-connect-links-v1.json, `combined`). The person
  comes first; when `webCodes` is true, the device next: **Android phone**
  (a connect link, which a publisher can also paste in this web app) or
  **iPhone or iPad** (a one-time code for this web app).
  WordPress decides the kind from the person. This web app makes
  publishers' links and codes only: the server never lets an administrator
  web app make an administrator's code or link (its browser key is not
  hardware-backed) and refuses with 403 `forbidden` ("An administrator's
  code or link is made on an Android administrator phone or on the Mobile
  App page in WordPress."), whatever the body, before the 426
  `administrator_needs_new_app` an older Android app gets. So administrators
  are listed but cannot be chosen, with WordPress's reason under them, as
  is anyone WordPress lists with `available` false.
  Once the list carries the `webCodes` key at all (true or false), a create
  sends `{participantId, clientType}`, and the answer is read with exactly
  the contract's keys (`createdPublisherLink` for a link, `createdWeb` for a
  code; an administrator's answer is not read), as Android's JsonCodec reads
  them. A link must lead back to this site's connect page and mobile REST
  path, with no `m=a`, and a code's `appUrl` must be on this site; an answer
  that cannot be read or points at another site is revoked
  (`POST /connect-links/{id}/revoke`) and not shown. A new code shows the
  web app's address, the code as `XXXX-XXXX-XXXX`, the three steps and "Send
  it only to <name>…", with **Share** and **Copy address and code**, whose
  text is exactly the fixture's `iphoneShareText` (the web app's code
  box reads its "Connection code:" line). Rows say "Connect link" or "Connection
  code" ("Administrator Android link (Secretary)" for an administrator's),
  a used code says the web app is connected, and revoking a code says
  "code" throughout. 403 `forbidden` and `connect_administrator_forbidden`,
  409 `participant_web_configuration_required` (codes are then no longer
  offered), 426 and 429 are explained in plain words; the list is read
  again after a refusal that may have changed it. With an older plugin (no
  `webCodes`), or while the page still holds a core from before 0.1.230
  (its new helpers are read through the core's namespace), the section
  works exactly as before: `{participantId}` only, links only.
  Since plugin 0.1.345 **Connected devices** below them lists the phones and
  web apps the account may manage (`GET /devices`), the same ones as WordPress →
  **Privacy & Access → Mobile App** and Android's More → Connect phones show it:
  every administrator's for the Coordinator, publishers' in his groups for whoever
  plans a schedule, and for a Group Overseer only his own. Each card has the
  person, the kind of app, the device's name, who paired it, when it was last
  used and its status; those not connected any more are behind **Show
  disconnected**. **Disconnect** (`POST /devices/{id}/revoke`) asks twice, the
  second time for the name to be typed, and then shows the list WordPress sent;
  after a failure the list is read again. This device has no such button:
  **Settings → Disconnect this device** is for that. The section needs a
  connection: the list is never saved on the device, and it leaves the memory
  when the connection ends. A failure of the links leaves the devices usable, and the
  other way round;
- **Attendance** (`attendance:read`, held by the Secretary and the
  Coordinator; saving also needs `attendance:write`) — **Record** enters a
  month's midweek and weekend headcounts, **In person** and **Online** apart
  since plugin 0.1.307, with their total. An empty box means not counted, not
  zero. A total entered before the two counts stays until a count replaces it.
  Somebody else's change in the meantime is never overwritten: WordPress says
  which meeting changed, and what was typed stays on the page. Since plugin
  0.1.307 an elder's publisher connection has the same section under **More**,
  and a hall attendant or sound operator has a short form of it there: the
  meetings of this week and last week, without skip reasons or graphs, where
  only empty counts and their own can be changed. What was typed is kept while
  another section is open, but never offline. Since schema 1.0.85 a **Memorial**
  card opens the attendance and the number of partakers of that year's
  Memorial (`GET` and `PUT /attendance/memorial`), with a line for each
  earlier year under it except for a hall attendant or sound operator; it is
  read only when opened. Since plugin 0.1.327 the card is only in the month the
  Memorial falls in, and there from the Monday of its week; a hall attendant or
  sound operator has it from the day itself, that week and the next. Only the
  Coordinator and the Secretary have a box for the partakers: other elders read
  the number, and an attendant does not see it.
  **Graph** draws them as a line graph
  in two views: **Monthly averages** for a chosen service year (September to
  August, the current one and the five before it), with the S-88 table under
  it, and **Every meeting**, each meeting's headcount over the last 3, 6 or 12
  months, with every meeting listed (newest first, including meetings that
  were not held or not recorded). Each view loads once when it is first shown
  (`GET /attendance/service-year`, or `GET /attendance/recent`, which returns
  12 months that the 3- and 6-month views are cut from) and again on its
  Refresh or after attendance is saved. Dates are the congregation's (the site
  time zone), not the device's. Midweek is a solid line with round points and
  weekend a dashed line with square points, so colour is never the only cue;
  since plugin 0.1.311 a period with any count in person or online gets two
  graphs instead, **Midweek** and **Weekend** on one scale, each with a solid
  Total, a dashed In person and a dotted Online line (round, square and diamond
  points), a gap where a count was not entered, the three counts in the list of
  meetings, and a small table of the averages in person and online under the
  S-88 table. Since plugin 0.1.319 the numbers and months on a graph grow with
  the text size, up to a tenth of the graph's width, and are thinned so that
  none overlap;
  tapping the graph reads out that month or meeting; the graph is also one
  keyboard stop (a slider: the arrow keys move one month or meeting, Home and
  End go to the ends, Page Up and Page Down move in bigger steps, and Escape
  clears the choice, and is left alone when nothing is chosen), and the table
  and list carry every number. The figures stay in memory only.

- **Settings** — shows the signed-in role, linked publisher (if any), app version, a four-step **Text size** control (`Small`, `Default`, `Large`, `Extra large`), and **Disconnect this device**. Answering **Cancel** to the disconnect question leaves the sections as they were. The bottom bar's labels grow no further than the `Default` size and wrap onto a second line when they do not fit. At `Small`, the styled form fields keep a 16px floor, so iOS does not zoom in when one takes the focus.

Both participant and administrator modes use a fixed bottom navigation bar. A participant device's bar has **Overview**, **Schedule** (since plugin 0.1.221), **Service**, **Maps** (for a territory servant, and for everyone once the congregation gives cards to publishers) and **More**, the same for everyone else; the **Inbox** is the bell in the top bar. A page opened from **More** has a **More** button at the top that goes back to the list, and the Notice board opened with **See all notices**, or **Public witnessing** with **See all shifts**, an **Overview** button. When a refresh says an elder no longer manages shepherding, or the saved copy is shown offline, the calls leave the page and **Shepherding** goes from **More**. The same goes for **Attendance**, which is a row of **More** and never a button of the bar: it goes when WordPress says the person may no longer see or record it, and over the saved copy. So does **Public witnessing** (since plugin 0.1.308), for a publisher approved for it. A save or **Mark done** that WordPress refuses because the call visits that elder himself or his family (409 `shepherding_own_call`, which only another elder may arrange) is not such a refusal: both web modes show WordPress's message and load the calls again, and he keeps **Shepherding**. With five buttons, the most a bar has, it packs tighter and its labels shrink a little, so every label stays on one line from a 320-point screen. Questions such as **Disconnect this device?** are asked in the app's own dialog, not the browser's (since plugin 0.1.304). An administrator device's bar has at most five buttons too, those it may use of **Overview**, **Schedule**, **Service**, **Maps** and **People** (with a **Directory** / **Families** / **Emergency** switcher of those it has, or only the one of them), and always **More** last, with a Back button in the top bar of a page opened from it. When that would make six, **Service** gives way and is **Reports** in **More**.

Every change to the congregation's records has a confirm step (a second tap, a
question or a dialog) and surfaces the exact server error, except these, which
save on one tap as they do on Android:
**Mark handled** on a notice from a publisher (on the Schedule and in
Requests; the app cannot reopen it), **Undo** after a schedule change, and
**Mark done** on a shepherding call or a group visit. A dialog
covers the whole screen, so nothing behind it can be tapped, and the page
behind it does not scroll (the page's root carries `clm-dialog-open` while one
is open); **Close**,
**Cancel** or Escape closes it, and a tap outside it closes it only before
anything is typed or chosen, never while a change is being saved. What goes
wrong while a dialog is open, such as a missing choice or a save that failed,
is shown inside the dialog, above its **Close** button. Escape, like a tap
outside, does nothing while a change is being saved (since plugin 0.1.222).
Since plugin 0.1.246 every dialog of both modes, the sections' own included,
is run by one controller in the web app's core (`mountAccessibleModal`). The
dialog is named by its heading for a screen reader, Tab and Shift+Tab stay
inside it, and the page around it is inert while it is open (hidden from a
screen reader with `aria-hidden` where the browser has no `inert`). The inert
parts are worked out again each time a dialog opens or closes, and an open
dialog is never among them, so two dialogs open at once (one of a section on
the page itself and one of the shell in the panel, in either order) both stay
usable; Escape and Tab belong to the one opened last. When a dialog closes,
the focus goes back to the button or link that opened it, if it is still on
the page and can take the focus. It never goes to a text field or heading
that merely still had the focus when the dialog opened (a tapped button takes
no focus on an iPhone), and it is not taken from where the app has already put
it: after a save or a removal the focus goes where that screen puts it, such
as the day just saved in **Pioneer hours**. A dialog the shell takes down
itself (the Inbox opening, the connection ending) moves no focus. The
administrator shell reads the controller through `newerCoreFunction()` and
falls back to a simpler one of its own (name, Escape, tap outside, focus
back; no Tab trap and no inert page) with a core cached from before 0.1.246,
as the sections do with an older shell.
When WordPress refuses a schedule or territory change because someone else
changed it first, the dialog stays open with the reason and only **Close**,
and the list behind it is loaded again (if that fails, the dialog says to
refresh). A schedule or territory change that saves is also confirmed in a
short note just above the bottom bar, which goes by itself after a few seconds
or with a tap, because the page's own message is at the top of the page, often
far above the changed row; VoiceOver reads the page's message, once. Opening
another section closes an open dialog. Scope
loss hides the affected sections. When WordPress refuses the connection itself
(the device was revoked under Mobile App, or the person's access changed), the
sections, the saved copy and the downloaded maps go at once, not on the next
start, and the app says the device is no longer accepted and offers **Reset**
before a new code (since plugin 0.1.222). This happens whichever request finds
out first (the **Notifications** card in **Settings** included), and also when
another tab or window of the app found out first.

Without a connection, **Maps** shows the downloaded maps as before or,
with none downloaded, keeps the cards it already loaded and says the device
could not reach WordPress; with nothing loaded either, it says the cards need a
connection. A **Directory**, **Emergency**, **Field service** or other section
that was showing keeps what it showed when the refresh button is tapped, with
the same note; one that never loaded shows its own error, and the page no
longer also says it was updated. "Failed to fetch" (Safari: "Load failed") is
never shown: the app says the device is offline or could not reach WordPress
(since plugin 0.1.222).

Administrator web use requires a personally
controlled device with a screen lock and current system and browser updates.
Browser keys are not hardware-backed like Android Keystore, so restrict
administrator web pairing to known overseers and review connected web devices
regularly under Mobile App.

## Requirements

- The WordPress site's canonical home address and REST API must use HTTPS.
- An iPhone or iPad must run iOS/iPadOS 16.4 or newer. The same-origin
  enrollment check depends on
  [Fetch Metadata support added in Safari 16.4](https://webkit.org/blog/13966/webkit-features-in-safari-16-4/).
  An older iPhone or iPad cannot connect at all. Since plugin 0.1.236 the app
  says "This browser is too old to connect", asks for an update in
  Settings > General > Software Update, and suggests another device if no
  update is offered (iPhone 6s, iPhone 7, first iPhone SE, iPad Air 2 and iPad
  mini 4 stop at 15.8). Before that it said the code was
  invalid or expired, although the code was fine and stayed unused.
- WordPress must use a non-plain pretty-permalink structure. The plugin's
  versioned rewrite rules must be current. Visiting `/clm/app/` should open the
  standalone app rather than a theme page or a 404 response.
- The app's canonical resources are `/clm/app/manifest`,
  `/clm/app/service-worker`, `/clm/app/app`, and `/clm/app/core`. These
  extensionless URLs intentionally have no trailing slash. The original
  `/clm/app/manifest.webmanifest`, `/clm/app/service-worker.js`,
  `/clm/app/app.js`, and `/clm/app/core-v1.js` routes remain exact compatibility
  aliases when the host passes file-looking requests to WordPress.
- A WordPress.com site may remain in public Coming Soon mode: the plugin bypasses
  that landing page only for the exact app shell and resource routes above, the
  two invitation forms, and the published Privacy Policy page. A truly Private Atomic site blocks both those routes and the signed REST API, so
  it is not a supported host for the participant app.
- The participant must use a current browser that supports installing the app
  in standalone mode and a personally controlled device with a passcode or
  screen lock.
- Private browsing is unsuitable because the browser may discard the enrolled
  keys and connection.

## Pair and install on iPhone or iPad

Pairing is easiest together, but it does not have to be. A pairing code is a
single-use secret that expires 24 hours after it is made, unless it is revoked
first.

1. In WordPress, open **Congregation Assistant → Privacy & Access → Mobile App**.
2. Choose **Create one-time code**, then the person under **Who is it for?**
   and **iPhone or iPad** under **Which device?**. Since plugin 0.1.230
   WordPress decides the kind from the person, and the dialog says which: a
   publisher gets the participant web app (an assignment overview and the
   read-only schedule); a Coordinator, Secretary or Service Overseer linked to
   their publisher, or such an account linked to no publisher, and a Group
   Overseer who coordinates public talks get the
   administrator web app (role-based schedule, territory, directory,
   field-service, and emergency access; a linked administrator additionally
   receives My Assignments). Only the Coordinator can make another
   administrator's code. Since plugin 0.1.333 only the Coordinator or the
   Secretary can make an elder's or a family contact's. Whom you cannot
   connect is listed with the reason. Do not create the code yet.
4. Copy the displayed participant web-app address to the participant's iPhone
   or iPad and open it in Safari. The address may be sent directly to the
   intended participant; it is not the secret pairing code.
5. In Safari, tap **Share → Add to Home Screen**. If **Open as Web App** is
   shown, leave it on, then tap **Add**. Since plugin 0.1.222 the Home Screen
   icon is the same blue meeting board as the Android app's (a full square
   that iOS rounds itself, so no black corners); a tile added before then
   keeps the older calendar-with-a-tick icon until it is removed and added
   again. Removing the tile also erases its connection, so the re-added tile
   needs a new one-time code, and the old device should be revoked under
   **Mobile App**.
6. Open **Cong. Assistant** from the Home Screen, then choose
   **Create one-time code** in WordPress.
7. Type the 12-character code WordPress shows (`XXXX-XXXX-XXXX`) and wait
   for the connected confirmation. Capitals and the dashes don't matter, and
   O is read as 0 and I or L as 1. If the code was copied, press and hold in
   the box and tap **Paste** on the iPhone's own menu. The box finds the code
   in the whole message **Copy address and code** makes and shows only the
   code. **Connect** reads the box the same way (since plugin 0.1.231), and
   invisible marks a messaging app adds around copied text are ignored. Before
   plugin 0.1.327 the page had a **Paste** button of its own. It is gone: when
   a page reads text that was copied in another app, iOS first shows a Paste
   button of its own, which the page can't skip, so ours took two taps. A code
   made before plugin 0.1.221 is 43 characters and case matters, so paste it
   rather than typing it (the code box now offers capitals, which would change
   it), or create a new 12-character code.
8. Close the WordPress code screen.

If you are not together, send the app address first, then create the code and
use **Copy address and code** to send it: the code is not shown again once the
screen is closed. No QR scan is needed for a code. Send the code only to
the person it is for, directly (for example by WhatsApp or SMS), never to a
group, and never enter it into another site. If it went to the wrong person or
may have been seen, revoke it under **Waiting one-time codes** on the Mobile App
page and create a new one.

Since plugin 0.1.230 the Coordinator or the Secretary can also make the code
on their Android phone (app 0.64.0): under More > Connect phones, choose the person
and **iPhone or iPad**. WordPress decides the kind from the person, as in
WordPress: an administrator's code for a Coordinator, Secretary or Service
Overseer linked to their publisher, or a Group Overseer who coordinates public
talks (the Secretary only for himself, the Coordinator for anyone), a
publisher's code for everyone else. The phone shows
the app address and the 12-character code with these steps, and can share or
copy them as one message; the code box finds the code in that message too, and
the installed app tries it as a publisher's code, then as an administrator's.
Such a code works the same way (once, within 24 hours), but it is listed and
revoked under **Connect links**, on the Mobile App page or the phone, not
under **Waiting one-time codes**.

A publisher's connect link also connects the installed web app. On the iPhone or
iPad the link opens the connect page, which says to copy it, open **Cong.
Assistant** from the Home Screen and paste it in the code box. If the link is
open on a computer, **Scan pairing QR code** reads the QR code shown there. The
app then shows the website and connects after **Confirm and connect**. It asks
for the camera only when scanning, and the pictures stay on the device. Three
things are refused, with the reason, and their code is not sent: a link for
another site, an administrator's link (only for an Android phone; make an
administrator's code for an iPhone or iPad), and the QR code WordPress shows
with a one-time code for an Android phone.

If an iPhone or iPad that is not yet connected says "Enter the complete
43-character pairing code", it is still showing the app from before plugin
0.1.221 (an app left open on the connection screen, or one that opened its
saved copy because the network was slow). Close it fully (swipe it away) and
open it again while online; the code stays valid, because the old page refuses
the short code on the device without sending it.

## Pair on another supported browser

Open the canonical address shown by WordPress, use the browser's
**Install app** or **Add to Home Screen** action when available, then enter the
one-time code after launching the installed icon. The same privacy rules apply.
Chrome and Edge on a computer also show an **Install app** button on the page.
An Android phone is sent to the Android app on Google Play instead, because a
code made for an Android phone works only there.
Browser installation controls and wording differ by vendor. The app does not
offer pairing from an ordinary browser tab.

## What WordPress stores

The server retains the same bounded connected-device security metadata used by
the mobile API:

- the participant binding and fixed `client_type: web`;
- exact scopes `session:self assignments:self`;
- a P-256 public key and fingerprint;
- one-way hashes of access, refresh, pairing, and request-nonce credentials;
- device label, platform, app version (refreshed while the app is used), expiry, revocation, and last-seen time;
  and
- privacy-minimized audit events.

The server does not store the raw private key or raw credentials. Since
plugin 0.1.224 it keeps the publisher's personal inbox items (see
[Personal Inbox](#personal-inbox-since-plugin-01224)) with their text
encrypted, for 30 days. When notifications are turned on for the device, it
also stores that device's encrypted Web Push subscription. That happens after
a tap on **Turn on notifications** on the card or **Enable notifications** in
Settings, or, without a tap, when this installed web app makes a new
connection on a device that already allows notifications for it (see
[Web Push notifications](#web-push-notifications-opt-in)). With it come the
three notification choices (notices,
assignment reminders, inbox updates), the date of the last reminder, whether a
message or inbox notice is still waiting to be sent, and a count of refused
notices. Since plugin 0.1.224 it also keeps a keyed hash of the device's inbox
check token (never the token itself), which only Android's background check
uses (see
[Web Push notifications](#web-push-notifications-opt-in)).

## What the browser stores

Before consuming the one-time pairing grant, the app checks that its browser
can create, write to IndexedDB, read back, and use:

- a non-extractable P-256 WebCrypto signing key; and
- a non-extractable AES-GCM WebCrypto key.

The AES-GCM key encrypts the short-lived session credentials stored in
IndexedDB (`clm-participant-web-v1`). Encryption is bound to the site's origin
and device ID.

When **Keep a saved copy for offline viewing** is turned on in **Settings**
(enabled by default), the app also stores a separate AES-GCM encrypted copy
of the user's Overview, the last schedule (in administrator mode, and in
participant mode since plugin 0.1.221), the minimal profile identity, and any
S-12 territory map images they explicitly save for offline use in IndexedDB (`clm-participant-offline-v1`), bound to the device's
storage key, origin, and device ID with distinct AAD per record kind:

- Of the `GET /assignments` answer only an allow-listed part is saved
  (`offlineAssignmentsCopy`): the Overview's own items (`from`, `to`,
  `overview`), the next public talk, the person's group's meetings for field
  service and group visits, the person's own public witnessing shifts (day,
  time, place and address), and the congregation's special events (titles
  and dates, never notes). The rest of the answer, the shepherding visits
  (the visited publisher and the other visitors) and the person's notices
  among it, is never saved, so the offline Overview has no shepherding visits
  and offers nothing that needs WordPress.
- Of the participant's `GET /schedule` answer only the schedule itself is
  saved (`offlineScheduleCopy`): its dates, labels, weeks, service duties,
  public talks and special events (titles and dates, never notes). Notices from publishers, the weekly support message and the
  hospitality groups an editor may choose from are never saved. Offline, the
  **Schedule** tab shows the saved schedule under the same banner, with the
  person's own rows still marked (from the saved profile) and no hospitality
  buttons.
- Since plugin 0.1.306 a participant device also saves the notices of the notice
  board (`messagesForSavedCopy`), except those for the elders. Of their files
  only those of the pinned notice are saved (up to 2 MB each, since plugin
  0.1.347), and a notice that has ended since is not shown.
- Saved snapshots and downloaded maps expire after 30 days (with a 1-day
  clock-skew allowance); an older map is deleted the next time the list of
  maps is read. A saved copy opens read-only whenever WordPress cannot be
  reached, with a note that says when it was saved: one line in the header of
  the Overview (since plugin 0.1.322), a banner on the other pages.
- A saved Overview is sorted again for the congregation's date on the day it
  is opened (`rebaseAssignmentOverview`), so "today", "in 3 days" and
  **Coming up** (an administrator's **Your own week**) mean the day and week it
  is read in, and earlier items are left out.
  A saved schedule's date moves on the same way (`rebaseScheduleToday`), in
  both modes, so it opens on the current week by the clock.
- Returned or unallocated territory maps are pruned automatically on refresh, and
  turning off offline copies, disconnecting, resetting, or receiving a `401`
  / `403` revocation deletes the saved snapshots and the downloaded maps
  immediately. While the setting is off no map is saved or read, and **Save
  maps for offline use** is not offered. The administrator shell deletes the
  maps for a lost territory duty only on a definite answer from WordPress,
  never while `GET territory-servant` has merely failed.
- **Save maps for offline use** saves up to 20 maps per press, the cards not
  saved yet first, so pressing it again saves the next ones. Up to three maps
  download at a time. Each map is stored and listed as soon as it arrives, so
  the maps already saved are kept if the page is closed part-way. A saved map
  that has not changed is not downloaded again; only its card details and its
  30 days are renewed.
- Offline, **Maps** lists the downloaded cards. An administrator device that started without a connection
  shows only its saved sections; **Refresh**
  loads the rest (its current responsibilities, the other sections and the
  territory servant tools) once WordPress answers again.
- The reads that have a saved copy behind them (`me`, `assignments`,
  `schedule`, the territory lists, a card and its map) give up after 12
  seconds without an answer, so a weak signal shows the saved copy without
  waiting for the system's own much longer limit. Changes and token refreshes
  are never cut short this way.
- Sensitive administrative/pastoral modules (Emergency information, Field Service
  reports, including a group overseer's group reports on a publisher
  connection, a regular or auxiliary pioneer's own Pioneer hours, applications for
  auxiliary pioneer service, Directory, Attendance, Shepherding visits and
  notes, the administrator's notice board, notices that wait for approval, and
  S-13 PDFs) are **never** written to IndexedDB, local storage, Cache Storage, or
  the service worker.
- Three non-sensitive display choices are kept in the browser's local storage:
  **Text size** (`clm-app-text-scale`), **Keep a saved copy for offline
  viewing** (`clm-app-keep-offline-copy`) and whether all of the Overview's
  **Coming up** (an administrator's **Your own week**) shows
  (`clm-app-overview-later-open`, `1` or `0`; anything else, or storage that
  cannot be read, means not). They hold no names, assignments
  or other congregation data, and Disconnect does not clear them.
- Which notices were opened on this device, the month the report row is
  hidden for, the month an administrator's **Reports missing** is hidden for
  and the month for which a report was still due are kept beside the
  connection in `clm-participant-web-v1` (`overview-marks`), not encrypted and
  whether or not a saved copy is kept.
  They are for one device ID: for each opened notice its id and a short code
  made from its title, its text and its files' ids, never the words themselves,
  so that a notice that is changed can come back; and three months. A notice that
  no longer shows is dropped from them, and Disconnect, Reset and a connection
  that has ended delete them.
- Since plugin 0.1.226 local storage also keeps when the person last tapped
  **Not now** on the notifications card, or turned notifications off
  (`clm-app-notification-offer-dismissed`, a time in milliseconds; see the
  Turn on notifications card below). Disconnect, Reset and a new connection
  clear it.
- The service worker (`clm-app-shell-v1`) caches only the static data-empty
  app shell, manifest, stylesheet, icons, and scripts on the same origin so the
  Home Screen tile can start offline. At install it saves the shell page, the
  participant scripts (the app script, the core and the `admin-ops` script,
  which the participant script also uses for Pioneer hours, the auxiliary
  pioneer application and a group overseer's reports), the manifest, and the
  stylesheet and icons the shell page links to, so the first offline start
  already has them. Since plugin 0.1.266 the administrator script (`admin`)
  is not saved at install. It is saved the first time an administrator's
  device loads it while the service worker is in control (at the latest, the
  next online start after connecting), so an administrator's first offline
  start needs that to have happened. From then on it is one of the files
  that are replaced together. A device set up before 0.1.266 already has the
  administrator script saved and keeps it up to date as before, and so does a
  device that was once an administrator's; only **Reset** or removing the
  Home Screen tile's website data clears it.
  It fetches them one at a time, sends a request the hosting provider refused
  (a 429 that is not JSON) once more after a pause, and replaces the saved
  page and scripts only when every one of them was fetched, so a newer app
  script is never saved beside an older core.
  Each page load is answered from one place, decided by its first request (the
  page itself). The page goes to the network first; the saved page answers
  when the network fails, answers 429 or a 5xx status, or has not answered
  within 4 seconds. A load answered from the saved page gets its saved scripts,
  stylesheet and icons straight away (the network only for a file that was
  never saved), and once the page's own request is answered the whole saved
  set is brought up to date in the background for the next start. A load
  answered from the network waits for the network for its scripts, and gets a
  saved file only when the network fails or answers 429 or a 5xx status. A
  failed cache write never replaces a good network answer. On activation it
  deletes only its own older
  caches (names starting `clm-app-shell-`), never another plugin's.
  Authenticated `/clm-mobile/v1/` API responses, `/wp-json/`, and `/wp-admin/`
  are never placed in Cache Storage.
- Territory S-12 maps are checked against their saved size and revision before
  being shown. The key check is a real IndexedDB round trip in the running
  app, not a promise that a browser or operating system will never evict site
  data.

The app coordinates both enrollment and refresh rotation across tabs. It
claims a short-lived, owner-bound enrollment journal before consuming a
pairing code, and writes a durable refresh journal before using the one-time
refresh credential. Only the exact journal owner may replace or remove that
record. If a refresh gets no answer, times out, fails on the server, is answered
by something in front of WordPress (a `401`, a `403` or a page of its own), gets
credentials that are malformed or not new, or its answer cannot be saved, the
app stores nothing from it, keeps the connection and tries again at the next
request with the same refresh credential: WordPress accepts it once more while
the login it issued has never been used. Until then the saved copy is shown, as
when the device is offline, or **Try again** without one. Since plugin 0.1.330 it also
keeps the connection when WordPress refuses the refresh while the device's clock
is wrong: WordPress refuses every request signed more than five minutes off, so
such a refusal says nothing about the connection. The app compares the clock with
the `Date` of the answer, when it signed the request and when the answer came; if
one of them is four minutes off or more, it says that the date and time look
wrong and tries again later. An administrator's app that cannot start, for this
or another reason, shows **Try again** and **Disconnect this device** while the
device is connected, and the form for a code only once it is disconnected.

Only WordPress's own refusal (`401 clm_mobile_auth_failed`) with a clock that is
right, or a refresh journal that is damaged, ends the connection. The app then
clears only its own claim, never another window's connection, and asks for
**Reset** and a new code. A device that an older version left with the
interrupted-refresh warning still shows it until **Reset**.

Disconnect cleanup is also conditional on the exact device that requested it,
so a delayed browser window cannot erase a newer pairing created in another
window.

## Security boundary

The standalone page:

- loads no WordPress theme, `wp_head`, analytics, remote font, or third-party
  script;
- sends `no-store` and `noindex` headers;
- uses a per-response script nonce and restrictive Content Security Policy
  (images only from the site and from `blob:` URLs, which is how the S-12 map
  the app fetched itself is shown);
- limits network requests and resources to the same origin;
- rejects web pairing from a different origin;
- obscures the interface when the page is backgrounded; and
- never accepts an editable server address.

A non-extractable browser key is harder to copy accidentally, but it is not
equivalent to a hardware-backed Android Keystore key. Malicious script running
on the same origin could use the key without exporting it. Browser extensions,
profile extraction, screenshots, device compromise, operating-system backup,
and browser bugs are also outside the plugin's control. Keep the dedicated
WordPress site and browser current, minimize other themes/plugins and browser
extensions, and do not use the participant web app for administrator access.

## Web Push notifications (opt-in)

When opened from the Home Screen on iOS/iPadOS 16.4+ (or a desktop browser that
supports Web Push), a participant or administrator can open **Settings →
Notifications** and tap **Enable notifications**.

**Turn on notifications card (since plugin 0.1.226).** iOS and iPadOS let an
app ask to notify only when the person taps something, so the web app never
asks the device's question by itself. It subscribes without a tap only when a
new connection is made on a device that already allows notifications (see
below). Otherwise it keeps offering them to anyone whose notifications are not
on:

- Each time the Home Screen app opens with a connection that has loaded from
  WordPress (existing connections as well as new ones), a **Notifications**
  card sits under the header of the **Overview** (and under its notices), or at the top of the first
  section of an administrator device without one, while Web Push is available and this device
  is not subscribed. It never shows over saved data (the participant's saved
  copy; in the administrator shell the saved Overview or schedule, the
  downloaded maps, or a section kept from earlier because WordPress could not
  be reached), the recovery warning or the pairing form, and it does not take
  the focus when it appears.
- When the device has not been asked (`Notification.permission` is
  `default`) or allows notifications but this device is not subscribed, the
  card has **Turn on notifications** and **Not now**. **Turn on
  notifications** asks the device from the tap and subscribes with every kind
  on (notices, assignment reminders, inbox updates, monthly
  field service report reminders). The card
  then goes, and Settings shows notifications on. If the device says no, the
  card goes and the page says why; Settings stays the place to try again.
  **Don't Allow** on the device's question, asked from the card or from
  **Enable notifications** in Settings, starts the same 7-day rest as
  **Not now** and takes the card away. Turning them on in Settings also takes
  the card away. In the administrator shell the card stays at the top of the
  first section when that section draws itself again (a schedule change
  saved, Back from a territory card, a message sent, a hall week changed).
- When notifications are blocked (`denied`), the card says so and how to
  allow them. On an iPhone or iPad (where Safari has `navigator.standalone`):
  in the **Settings** app, **Notifications**, then **Cong. Assistant** (the
  Home Screen name iOS lists there, or the name the person gave the app on
  their Home Screen), turn on **Allow Notifications**, then come back to the
  app. Anywhere else (an installed browser app on a computer or Android): in
  the browser's settings for this site, set **Notifications** to **Allow**,
  then come back. Settings' own blocked line says the same. It has only
  **Not now**: the app cannot ask a device that has said no. When the person
  comes back with notifications allowed, the app looks again as it comes to
  the front and shows the **Turn on notifications** card, so one tap
  finishes it.
- **Not now** rests the card for 7 days, on this device only: localStorage
  `clm-app-notification-offer-dismissed` holds the time it was tapped
  (milliseconds since 1970), nothing else. **Turn off notifications** in
  Settings starts the same 7-day rest. After 7 days the card shows again on
  the next open, or when the app comes back to the front. Any other value
  there counts as tapped at the moment it is read.
  Disconnect, Reset and a new connection remove the value, so a new connection
  is offered them at once.
- A device that already allows notifications (for example after Reset and a
  new connection in the same Home Screen app) is subscribed once, with every
  kind on and without a card or a question, when the connection was made in that
  page. If the browser will not subscribe without a tap, the card is shown
  instead. An allowed device whose connection was made earlier and is not
  subscribed gets the card rather than being subscribed unasked. The app never
  asks the device's question without a tap.
- WordPress stores the four choices exactly as the app sends them; the card
  always sends all four on, as **Enable notifications** in Settings does. So a
  device whose browser subscription iOS dropped while WordPress kept one with
  some kinds off gets all four back on after one tap on the card; the person
  can turn kinds off again in Settings. A subscription saved without the
  choices starts with messages and assignments on; the inbox and report
  choices then take the assignment choice, and a report choice WordPress
  already stores is kept when the page does not send one.

**Monthly field service report reminders (since plugin 0.1.289).** Nothing is
sent until the congregation switches them on in WordPress Settings. Then, on
its chosen days, a subscribed device with this choice on gets one generic
notice while last month's report is missing for its person or for someone they
report for. Tapping it opens the Service view (in the administrator shell, the
**My field service report** dialog, unless another dialog is open). While the
congregation switch is off, Settings → Notifications keeps the tick box (the
device's choice is stored either way) and says under it that the congregation
has not turned on report reminders, so none are sent for now. The page knows
from `reportRemindersAvailable` in the subscription answer; a missing key
(an older plugin) counts as on and shows no line.

**Administrator devices (since plugin 0.1.296).** An administrator connection
in the web app has the same card in **Settings**, the same offer at the top of
its first section, the same four choices (all on to begin with), the same
wording, and the same clean-up when it is disconnected or revoked: it
uses the page's own subscription code and the same four routes, and WordPress
stores the same row for it. WordPress never chooses devices by their kind,
account or permissions:

- A **notice** on the notice board that is for everyone goes to every
  subscribed device with that choice on, whether or not the account is linked to
  a publisher, except (since plugin 0.1.298) the sender's own administrator
  devices. Since plugin 0.1.306 a notice for the elders, the ministerial
  servants, the pioneers or one group goes only to the devices linked to those
  people; an account that sees every notice but is not one of them sees it on
  the board without an alert. A notice an elder wrote goes out when it is
  approved (since plugin 0.1.322), except to the administrator devices of who
  approved it and to its author's devices, which get the answer in the Inbox.
- **Assignment reminders**, **monthly report reminders** and **inbox updates**
  are a publisher's own, so they follow the publisher the account is linked
  to. A linked administrator gets them on his administrator device exactly as
  on a publisher device: his own parts, his own (or a delegated) report, and
  every notice in his Inbox, including those sent to him for a responsibility
  (a group member's report, the territory servant reminders and "holder has
  left", an auxiliary pioneer application waiting, since plugin 0.1.297 a
  publisher's request or a territory request waiting, and since plugin 0.1.322 a
  notice waiting for approval).
- A device **with no linked publisher** (the account is not linked, or it is a
  Group Overseer's territory-only connection) has no **Your own week** on its
  Overview, no report of its own and no Inbox; the territory-only connection
  has no Overview at all. Its Notifications card says so (*"This device is not
  linked to a publisher, so it gets no assignment or report reminders, and it
  has no Inbox."*), shows only the **Notice board** choice (the other
  three keep whatever WordPress stores), and the offer card speaks of messages
  only. Linking the account to a publisher in WordPress **disconnects** that
  account's administrator devices and removes their stored subscriptions:
  after connecting again with a new code and turning notifications on, the
  device shows all four choices. A Group Overseer's territory-only connection
  is not disconnected and never shows them. The one case in which a connected
  device gains them by itself is a link that already existed but was inactive
  when the device connected (the linked publisher was inactive): once it is
  active again the connection adopts it the next time it renews itself, and
  the four choices then show as WordPress stores them, on unless turned off.
- **A tap opens the right screen** in the administrator shell: a message
  alert opens the **Notice board** (`#messages` or `clm-open-messages`), an assignment
  reminder the **Overview** (`#assignments` or `clm-open-assignments`), an
  inbox alert the **Inbox**, and a report reminder the **My field service
  report** dialog. A section already on screen is read again, unless
  something is being typed, loaded or saved in it; an open dialog is left
  alone, and a start without a connection keeps its saved sections. When the
  tap changes the section, the keyboard and VoiceOver focus goes to the
  section's title. The address's `#messages` (or `#assignments`, `#inbox`,
  `#report`) is removed once the administrator shell has acted on it, so a
  later reload of the page does not open that screen again. Since plugin
  0.1.310 a message alert opens the **Notice board** on the publisher page too,
  with the notices read again first and without loading the page again. It does
  nothing there over an open dialog, or over something typed or chosen and not
  sent. Only this alert does so on that page: an inbox alert and a report
  reminder still change the page. An assignment reminder still just opens the
  app there. A service worker from before 0.1.296 just opens the app for a
  message or an assignment.
- Nothing is recorded, and so nothing is pushed, for events that have no
  inbox notice today: away dates a publisher adds (nobody has to answer them),
  and deletion, emergency, shepherding, hall-duty and hospitality changes.

Settings → Notifications:

- Permission is requested only on explicit user gesture and requires opening
  the installed Home Screen app on iPhone/iPad.
- The card waits at most 5 seconds for the app's service worker. If none is
  ready by then (one can stay installing), it says notifications are not ready
  yet and to close the app completely and open it again from the Home Screen
  icon, instead of "Checking notification status…" for ever (since plugin
  0.1.222). **Enable notifications** says the same after the same wait, rather
  than waiting for ever.
- The browser subscription (`endpoint`, `p256dh`, `auth`) is validated against
  known browser push hosts (Apple Push Service `push.apple.com`, Google FCM
  `fcm.googleapis.com` and `jmt17.google.com`, Mozilla autopush
  `push.services.mozilla.com`, Windows WNS `notify.windows.com` — never
  arbitrary SSRF URLs), its `p256dh` key must be a real point on the P-256
  curve, and it is stored encrypted in `wp_clm_web_push_subscriptions`
  (`Crypto::encrypt`). The site's P-256 VAPID private key is likewise encrypted
  at rest in WordPress options (`Crypto::encrypt`).
- The VAPID pair is created once, under a database lock, the first time a
  device asks for it. A saved pair that cannot be read or decrypted is never
  replaced (the routes answer `503 web_push_unavailable` instead), because a new
  pair would silently stop every device that is already subscribed.
- **Enable notifications** compares an existing browser subscription's server
  key with the site's key and makes a new subscription when they differ (for
  example after the plugin's data was removed and set up again). A
  subscription WordPress refuses is removed from the browser again.
- WordPress signs VAPID headers (RFC 8292), encrypts payloads directly using
  RFC 8291 (`aes128gcm`) and sends them straight to the push service, with no
  third-party push intermediary. The test notice goes out through
  `wp_safe_remote_post`. Background notices go out at most 10 at a time through
  `WpOrg\Requests\Requests::request_multiple()`, the HTTP library inside
  WordPress, with the WordPress certificate bundle, full TLS verification, the
  WordPress User-Agent and no redirects. Before every request, on either path,
  the stored endpoint is checked against the push-vendor allowlist again and
  passed through `wp_http_validate_url()`; one that fails is never contacted.
- `request_multiple()` does not pass through the WordPress HTTP API. On a site
  with a WordPress HTTP proxy (`WP_PROXY_HOST`), with `WP_HTTP_BLOCK_EXTERNAL`
  set, with a `pre_http_request` filter, or with TLS verification turned off by
  the `https_ssl_verify` filter, background notices are therefore sent one at a
  time through `wp_safe_remote_post`, as before. A group of 10 is never sent
  twice in one run: if sending fails once it may have started, those notices
  count as failed and wait for the next try.
- **What an alert says**: since plugin 0.1.329 an inbox alert names the person's own
  new part and its date (*"New assignment"*, *"Bible Reading on Thu 4 Feb 2027."*),
  or lists up to four of them (*"3 new assignments"*), and an alert about a notice has
  the notice's title. The words come inside the notice, encrypted for that device
  alone; the service worker only shows them (`title`, `body`). An update about another
  publisher, an answer to the person, and a notice for the elders say only what
  kind they are. Whether an alert shows while the device is locked is the device's own
  setting (on an iPhone **Settings > Notifications > Show Previews**), and Settings >
  Notifications in the app says so. Without words the alert has the fixed text of its
  kind (*"New notice on the notice board. Open
  the app to read it."* when a notice is posted or approved, *"You have an upcoming
  assignment. Open the app to view details."* during daytime hourly checks when
  an assignment falls today or tomorrow, *"You have new updates in your inbox.
  Open the app to view them."* when inbox updates arrive, or *"Notifications are
  working on this device."* for tests). Every payload has one size, with words or
  without. A reminder says which day it is (*"Assignment tomorrow"*, *"Open the app to
  see it."*). A newer alert replaces an unread one of the same kind and
  alerts again, so an inbox alert says everything of the last day that is still
  unread. An alert about a notice stands beside those of other notices, and names the
  others of the last day under its own title. (An iPhone keeps every alert.)
  Disconnecting closes the alerts that still show, where the browser can.
  Tapping an `inbox` notification opens the **Inbox** view directly
  (`#inbox` or `clm-open-inbox`).

## Personal Inbox (since plugin 0.1.224)

- **Where it appears**: Participants and linked administrators
  (`assignments:self`) open **Inbox** from the bell icon in the top bar, which
  shows an unread count badge while unread items exist.
  An administrator connection with only the Group Overseer territory set has
  no publisher, so it has no Inbox and gets no inbox notices: a Group Overseer
  who connects that way sees his group's report alerts in a participant
  connection for himself (see MOBILE-API.md, Personal Notification Inbox).
- **What arrives**: Field service report submissions/updates from group members
  to the group's overseer and assistant (naming only who sent/updated it and
  the month, never hours or studies), plus personal assignment notifications
  (assigned, moved, or removed) for midweek meeting parts, support duties,
  conducting field service meetings, public talks here, and talks given away.
  Since plugin 0.1.240 also applications for auxiliary pioneer service: that
  one is waiting (to the Coordinator, the Secretary and the Service Overseer
  whose account is linked to a publisher; on an administrator device tapping
  it opens **Requests**), and the answer to the person's own application
  (tapping it opens the application). A web app from before 0.1.240 leaves
  those items out.
- **Notices for approval** (since plugin 0.1.322): the Coordinator and the
  Secretary, when their account is linked to a publisher, are told that a notice
  or a change to one waits, by whom; the author is told whether it was approved.
  Never what the notice says, or the reason. Tapping any of them opens the **Notice board**, read
  again. A web app from before 0.1.322 shows "Update" and opens the Overview.
- **Requests waiting for an answer** (since plugin 0.1.297): when a publisher
  can't do a part, or a group or a publisher asks for a territory card, the
  people chosen in WordPress (**Settings > Email & Contacts > Request
  notices**) who can answer it are told. Tapping it opens the list where it is
  answered, read again: **Requests** on an administrator connection that
  schedules that kind of part, and **Card requests** in **Maps**: at the top on
  an administrator connection, or among a territory servant's tools on a
  publisher connection. There a card that was open closes, and the
  page moves to the **Card requests** heading, which takes the focus: the
  person's own cards come before it. Until the list has been read again it says
  so instead of "No open requests", and a failed read says that too. A
  publisher connection that does not know the person as a territory servant
  (ticked since the app loaded, or that read failed) asks WordPress first and
  stays on the Inbox meanwhile; if WordPress cannot be reached the notice stays
  unread. On a publisher connection that cannot answer the request, such as an
  overseer's second device, it opens the Overview and says where to answer it.
  An unread notice leaves the Inbox once the request is answered or withdrawn,
  and the badge follows when it was answered on this device. See MOBILE-API.md,
  Request notices.
- **Family emergency info** (since plugin 0.1.336): when the elders ask families
  to look at their emergency information, category **Emergency**. Tapping it
  opens the form over the **Overview**, where the person can answer. It is
  marked read once the family has answered, whoever in the family did, and the
  badge follows when it was answered on this device.
- **An update this page does not know** shows as a plain **Update** and opens
  the Overview (since plugin 0.1.297). Before that it was left out although the
  badge counted it; a page left open since before 0.1.297 still does that until
  it is loaded again.
- **Memory-only**: Inbox items live strictly in memory during the session (never
  stored in `clm-participant-offline-v1` IndexedDB offline snapshots) and are
  cleared on disconnect. Tapping an item marks it read (`POST /inbox/{id}/read`)
  and jumps to Overview or Service, or to the list a request waits in. An Inbox
  that could not be loaded says why, with **Try again**.
- **Message notices are sent in the background**: sending a congregation
  message only marks the subscribed devices, except the sender's own
  administrator devices, as waiting and queues a WP-Cron event
  (`clm_overseer_web_push_message`); the sender never waits for the push
  services. Since plugin 0.1.298, on a host where PHP can finish the answer
  first (PHP-FPM), the same request sends the notices straight after it, for at
  most about 10 seconds; WP-Cron sends whatever is left. Each device is taken
  off the waiting list before its notice goes out, so two runs never send the
  same one. A notice the push service does not take (a timeout, `429` or `5xx`)
  is tried again after about 1 and 5 minutes, three tries in all; a timeout can
  hide a notice that did arrive, so a second alert is possible. An inbox notice
  is dropped when the person has read everything meanwhile. Notices go out at most
  10 at a time. One run spends at most about 20 seconds (3 seconds per push
  service request) and queues another run for anything left over; the hourly
  job sends what is still waiting too. In the hourly job, message and inbox
  notices share one 20-second budget. On a host without PHP-FPM where WP-Cron is
  run by the server's own scheduler, a notice can arrive a minute or more after
  the message.
  The alert for a waiting request is held back two minutes, so that several
  requests made one after the other alert once; another Inbox alert in that
  time is not held back with it.
- **Assignment reminders** go out from the hourly job between 07:00 and 20:59
  site time, at most once a day per device, to devices of people with a meeting
  part, a support duty, a service-schedule duty or a public-talk part today or
  tomorrow and, since plugin 0.1.300, of current publishers whose service group
  has a hall cleaning or gardening week that starts today or tomorrow (so on
  the Sunday before and on the Monday). A support duty set to the midweek or the weekend meeting only
  counts on that meeting's day, as on the Overview. Reminders have 20 seconds
  of their own in the hourly job, so a backlog of message or inbox notices
  cannot hold them up; what does not fit is sent by the next hourly run.
- **Automatic cleanup**: Subscriptions are deleted immediately when the
  push service responds HTTP `404`/`410` (for a background notice Google must
  say so three times in a row, because it sometimes says it wrongly; for
  **Send test notification** once is enough), when the user turns off notifications
  or disconnects, or when an administrator revokes the device. A subscription
  the push service refuses (`400`/`401`/`403`) or that the site can no longer
  read is deleted after three refusals in a row, so the device's card stops
  saying notifications are on; a timeout or a push-service outage never counts.
  **Turn off notifications** asks WordPress first; if WordPress cannot be
  reached nothing changes and it can be tapped again.

## Disconnect or revoke

A participant can choose **Disconnect this device** in the app. An authorized
administrator can also open **Congregation Assistant → Privacy & Access → Mobile App** and
disconnect the device server-side. The app finds out at its next request:
since plugin 0.1.222 it then erases its saved copy and closes its sections at
once (participant and administrator), says WordPress no longer accepts the
device, and asks for **Reset** before a new one-time code. The same happens
after a restart. Only WordPress's own refusal of the refresh counts as this;
after a refusal from something in front of WordPress the app stays connected
and tries again.

Revoke immediately when a device is lost, sold, repaired, shared, or no longer
authorized. Clearing browser data removes the local connection but should not
replace server-side revocation when the device record remains visible. A
participant or group deactivation also fails closed during live
authentication.

## Troubleshooting

### The app route shows 404

In **Settings → Permalinks**, choose any non-plain structure and save it.
Reactivate/update the plugin if its versioned rules still need to be flushed.
Confirm that the canonical WordPress home address is HTTPS.

### WordPress.com still shows its Coming Soon or Private page

Confirm the site uses **Coming Soon**, not **Private**, under WordPress.com's
site-visibility settings. Public Coming Soon is bypassed only for the exact
participant routes, the two invitation forms, and the published page chosen
under **Settings > Privacy**; ordinary pages remain hidden. If the exact canonical routes
still show the provider page, update the plugin, refresh its rewrite rules, and
verify that the host is forwarding the extensionless requests to WordPress.

### Pairing is unavailable

Confirm the administrator has a current WordPress login, the required schedule
and group authority, and a current REST nonce. Making a code needs a WordPress
login made after the upgrade that added session-bound pairing: if WordPress asks,
sign out and sign in again before creating a code. Once made, a code no longer
depends on that login.

### The code is rejected

Codes expire 24 hours after they are made and work once. A code also stops
working if it was revoked, if the person who made it changed their WordPress
password, or if they no longer have the responsibility they needed to make it.
Confirm that the administrator
created **Participant web app**, not an Android grant, and that the code is
being entered at the exact app address shown by WordPress. Create a fresh code
instead of repeatedly guessing. A 43-character code made before plugin 0.1.221
must be pasted, not typed: the code box offers capitals, and that code's case
matters.

If the Mobile App page in WordPress was open from before the update to plugin
0.1.221, creating an iPhone/iPad code there may say "The server did not return
a safe mobile pairing code". The code was made but not shown, because the old
page expects a 43-character code. Reload the page, revoke the unseen code under
**Waiting one-time codes**, and create a new one.

### The app asks to connect again

The browser may have removed its site data, failed a durable refresh, or lost
access to its key store. Disconnect the old device record in WordPress and pair
again. Do not attempt to recover or copy browser credentials manually.

### Assignment information looks old

Open the app with a network connection and choose **Refresh**. If it still
differs from WordPress, ask an administrator to review cancelled,
review-required, or recently changed source assignments. The server remains
authoritative.

## Maintenance Task Cards

When a publisher is assigned a maintenance task card or appointed as the Kingdom Hall Contact or Assistant, **Maintenance** appears under **More** (no WordPress login required for KHC/Assistant). Team members can tick checklist items (`Done` / `N/A`), view/download the original and filled-in PDFs, and — for the main assignee only — request helpers (name picker for Elders/Ministerial Servants, plain text box for other publishers) and report the card done. After that only a manager can change the ticks. The Kingdom Hall Contact and the Assistant also see the cards that are due, with the month of each overdue card and who has it. They can skip that month, give a card out, and cancel an assignment. Cards are added, imported and changed in WordPress.

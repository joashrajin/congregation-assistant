# Data safety and Play disclosure draft

This is an engineering inventory, not a substitute for the congregation's
privacy notice or the final Google Play declaration. The publishing entity must
confirm it against the deployed WordPress host and its service providers.

## Data handled by the app

| Data | Why it is used | Where it goes | On-phone retention |
| --- | --- | --- | --- |
| Participant display names and midweek, support, service, and weekend assignment schedules | Show the operational schedule and the paired person's assignments | Only between the app and the paired WordPress server | In memory while the app is open, and a saved copy (on by default; turned off under Settings > Storage on this phone) of the last schedule and own-assignment responses, with the paired person's participant ID from the last profile so their own schedule rows stay marked: encrypted with an AES-GCM Android Keystore key (usable only while the phone is unlocked when it has a screen lock or runs Android 15+; before Android 15 such a key needs a screen lock, so a phone without one gets a key without that rule; adding or removing a screen lock erases the copy and makes a key with the matching rule), in no-backup storage, bound to the paired connection; erased with the key after 30 days, on Clear saved copy, turning the setting off, disconnect, re-pairing, or loss of schedule access |
| Circuit overseer display name | Show the external speaker for a circuit-visit Service Talk without creating a participant or assignment action | Only between the app and the paired WordPress server | As for the schedule: in memory, and in the encrypted saved copy while it is kept |
| Candidate display names or service-group labels for an admin swap | Let an authorized admin select an eligible replacement | Only between the app and the paired WordPress server | Memory only while the chooser is open |
| Device name and app version | Identify and audit a phone during pairing, and keep the version shown for each phone in WordPress up to date | Paired WordPress server | The name is sent during pairing; the version during pairing and, since app 0.88.0, with every signed request (`X-CLM-App-Version`); not persistently stored by the app |
| Device ID | Identify and revoke a paired phone | Paired WordPress server | Stored with the encrypted session in Android preferences |
| The congregation's privacy notice (app 0.69.0, plugin 0.1.239): its text and button wording, written by the secretary in WordPress, and, when the person taps the button, the notice's revision number | Show the notice once to each connected person, in place of the app's pages, until they tap the button to say they have read it. It is a notice that was read, nothing more; the screen also offers **Disconnect this phone** | Only between the app and the paired WordPress server. The app sends the revision number in a signed request, as every request carries the device ID; WordPress records it against the person the device is linked to, once for all their devices, with the time | Memory only while the app is open, in the app's view model; never written to preferences, files or the offline copy, so a start from the saved copy without an answer from WordPress shows no notice. Checked in the code for app 0.69.0: `AppViewModel` (`PrivacyNoticeUiState`), `PrivacyNoticeScreen.kt`, and `OfflineSnapshotStore`, which has no notice data |
| Device signing keypair | Sign requests so the server can verify the paired phone | Public key goes to the paired WordPress server; private key never leaves the phone | Android Keystore; private key is non-exportable |
| Access/refresh credentials | Authenticate the phone | Paired WordPress server | AES-GCM ciphertext in private app preferences; encryption key protected by Android Keystore |
| Pairing server URL and one-time code | Establish the secure device session | Paired WordPress server selected by the user | Held only for the pairing request; the code is not persisted |
| Midweek, service, or weekend assignment change | Perform and audit a capability-scoped last-minute admin change | Paired WordPress server | Not persistently stored by the app |
| Schedule revision history (version labels, who made each change, when) and restores | Let an administrator undo or restore a schedule change from the app | Only between the app and the paired WordPress server; saved assignment snapshots never leave WordPress | Memory only while the history dialog or Undo notice is shown |
| Territory card number, locality, purpose, responsibility, and allocation dates | Show the active static cards the paired WordPress account is authorized to view, or every active card on a territory servant's phone | Only between the app and the paired WordPress server | Memory only; not persistently cached |
| Saved S-12 territory JPEG and highlighted road names | Let an authorized Coordinator or Service Overseer, or a territory servant (see below), preview any active card, and a Group Overseer preview cards allocated to an active group they oversee | Only between the app and the paired WordPress server; no map-tile or road service is contacted by Android | Downloaded only when one card is opened; verified and decoded in memory, then discarded on close, background, disconnect, revocation, or session change |
| Who holds each territory card and since when (a group's name, the circuit overseer's name, or an overseer's name), and the card requests (which card or "any card", the group that asked, the request's note, its status, and when it was asked and decided; for a publisher's own request, that publisher's name; a group's request never says who asked) | Let a territory servant (a publisher the Coordinator or Service Overseer ticked "Territory servant" in WordPress, on a phone paired as a plain participant or an administrator phone linked to that publisher), the Coordinator, or the Service Overseer see every card's holder and answer requests | Only between the app and the paired WordPress server, which checks the tick or role again on every request and audits every view with the device ID | Memory only while the app is open; never in the saved copy or the offline maps; dropped when WordPress no longer counts the phone as a territory servant's, on disconnect, and with the rest of the loaded data |
| Publishers a territory servant can give a card to (app 0.75.0, plugin 0.1.290): every active publisher's name, identifier and group number | Let a territory servant, the Coordinator or the Service Overseer give a card to one publisher | Only between the app and the paired WordPress server, which checks the tick or role on every request | Memory only while the app is open |
| A publisher's own territory cards and requests (app 0.75.0, plugin 0.1.290), only once the congregation gives cards to publishers: the card's number, locality and type (house-to-house, business or letter writing), their group, the dates it was given out and is due, their request's note and status, and on opening a card its saved S-12 JPEG and highlighted road names | Let a publisher see and return their own cards, ask for one, and be reminded at 90 and 120 days. If a publisher who holds a card leaves or becomes inactive, territory servants get an Inbox notice naming that publisher and the card | Only between the app and the paired WordPress server, which gives a publisher their own cards only. A request's note is sent to WordPress, where the territory servant, the Coordinator and the Service Overseer read it | Memory only while the app is open; the Android app keeps no offline copy of a publisher's card |
| Territory changes a servant makes: give a card out (to its group, to one publisher, or to the circuit overseer by a name the person types, with the date), mark a card returned (with the date), approve a request (with the free card chosen for a request for any card) or decline it | Let a territory servant, the Coordinator, or the Service Overseer record card handovers from the phone | Paired WordPress server, which checks the tick or role again before the change and audits it with the device ID | Not persistently stored by the app |
| Offline territory maps (opt-in) | Let a person open their listed cards without a connection after choosing "Save maps offline" | Nowhere; remains on the phone | Card details and S-12 JPEGs encrypted with an AES-GCM Android Keystore key usable only while the phone is unlocked, in no-backup storage; pruned when a card leaves the list; erased with the key on Remove or Settings > Delete downloaded maps, disconnect, re-pairing, or loss of territory access |
| Reminder preferences and delivery state | Let a paired person (participant, or administrator linked to a person) independently opt into weekly-overview, seven-days-before, one-day-before, and on-the-day assignment reminders, and switch the monthly report reminder (on by default since app 0.75.2) off or on, without caching their schedule | Nowhere; remains on the phone | Private preferences store only toggles, reminder time, the congregation's report reminder days and hour, the month and day of the last report reminder shown, the month and day of the last reminder day a check finished (shown, or nothing owed), a marker saying the report reminder's starting "on" was applied or the person changed its switch, a one-way session-binding digest, a session-bound server-capability marker, a session-bound flag saying a new connection's starting reminders wait for a load that reads its assignments, schedule-derived delivery/reconciliation dates, the last displayed and per-date projected weekly counts through week end (which can imply assignment timing/volume), one-way assignment-set and remaining-week projection hashes, fixed local notification IDs, and opaque cleanup ownership tokens |
| Participant's assignment overview for a due reminder | Fetch a fresh, own-only assignment count in background | Between the app and the paired WordPress server; a derived count is handed to Android's on-phone notification service | The API response remains in memory only; WorkManager input/output and app preferences contain no assignment titles, roles, names, or API response. A count-only notification can remain visible or in Android notification history according to the phone user's settings |
| Monthly field service report (shared in ministry, Bible studies, auxiliary pioneer, hours, comments) for the linked person and anyone they may report for (family members an overseer ticked them for, or one-to-one permissions) | Let a publisher send or correct last month's and this month's report, and show on the Overview when a report WordPress says is due has not been sent | Only between the app and the paired WordPress server, which encrypts the comments | Memory only while the app is open; not persistently cached |
| A regular pioneer's own hours, day by day (app 0.70.0, plugin 0.1.240): for each day the person enters, the date, the time in the ministry and any credit time in whole minutes, with credit time the kind of approved assignment it was for (one of a fixed list, such as LDC or Bethel service), and an optional note of up to 190 characters; read back as one service year at a time (this one or the last) with monthly and yearly totals and the list of assignment kinds | Let a regular pioneer keep their hours through the service year and see them on a calendar, in a table by month and as credit hours by assignment, with the total against the yearly and monthly goals, under **Pioneer hours** on the Field service page. It is their own record, not the monthly report, which is still sent in My report | Only between the app and the paired WordPress server, which encrypts the note and keeps the current and the previous service year. Only the pioneer's own connected devices read the log: no administrator, group leader or WordPress screen does | The days, their notes and the year's totals: memory only while the Pioneer hours screen is open. Since app 0.70.6 the Field service page's goal card also reads the current service year each time that page opens, is refreshed or comes back to the front, and once if WordPress first says so while the page is already open (only ever when WordPress says in `/me` that the person is a regular pioneer; the next row is for an auxiliary pioneer), and keeps from the answer only the running month's total: the month, the minutes logged including credit time, and the monthly goal. That total stays in memory while the phone is connected and is cleared with the other connected data (disconnecting, an administrator phone losing its screen lock, or WordPress saying the person is no longer a regular pioneer); no day, date or note is kept once the screen is closed. Nothing is ever written to preferences, files or the offline copy. Checked in the code for app 0.70.6: `AppViewModel` (`PioneerHoursUiState`, `pioneerHoursSummary`, `loadPioneerHoursSummary`), `PioneerState.kt` (`PioneerHoursSummary`, which has only those fields), `PioneerHoursDialog.kt`, `PioneerHoursCalendar.kt`, and `OfflineSnapshotStore`, which has no pioneer data |
| An auxiliary pioneer's own hours, day by day (app 0.71.0, plugin 0.1.269): the same log for a publisher who is not a regular pioneer, for the months they are approved to auxiliary pioneer in (an approved application, or continuous auxiliary service). For each day the person enters, the date, the time in the ministry in whole minutes and an optional note of up to 190 characters; never credit time. Also the monthly goal they choose for an approved month, 30 or 15 hours. Read back as one service year at a time with the monthly totals, which months are approved, each month's chosen goal, and any month they are no longer approved for that still holds their own hours (also the time, never the credit time, that someone who was a regular pioneer logged in those two service years) | Let an approved auxiliary pioneer keep their hours for the month, choose the 30 or 15 hour goal, and see how far they are, under the same **Pioneer hours** on the Field service page. A month they are no longer approved for is shown read-only: its hours can be read and removed, and nothing can be added or changed. It is their own record, not the monthly report, which is still sent in My report | Only between the app and the paired WordPress server, which encrypts the note and keeps the current and the previous service year. Only the person's own connected devices read the log: no administrator, group leader or WordPress screen does. No new device scope: WordPress says in `/me` with `pioneerHoursAuxiliary` that the person has such months, the app then asks for them with `auxiliary=1`, and WordPress checks the person and the month again on every request. An older app never asks and is sent nothing | The days, their notes, the goals and the totals: memory only while the Pioneer hours screen is open. The Field service page's goal card reads the current service year as it does for a regular pioneer (each time the page opens, is refreshed or comes back to the front, only when `/me` says `pioneerHoursAuxiliary`) and keeps from the answer only the running month's total: the month, the minutes logged, the goal chosen for it, that the log is an auxiliary pioneer's and whether the month is approved. For a month that is not approved it keeps 0 minutes. That total stays in memory while the phone is connected and is cleared with the other connected data, or when WordPress says the person has no log any more; no day, date or note is kept once the screen is closed. Nothing is ever written to preferences, files or the offline copy. Checked in the code for app 0.71.0: `AppViewModel` (`loadPioneerHours`, `savePioneerHoursGoal`, `withoutPioneerHoursEntryIf`), `PioneerState.kt` (`PioneerHoursSummary`, which has only those fields; `asksAuxiliaryPioneerHours`), `PioneerModels.kt`, `PioneerHoursDialog.kt`, `PioneerHoursCalendar.kt`, and `OfflineSnapshotStore`, which has no pioneer data |
| Filling in one's own report from Pioneer hours, and carrying left-over minutes forward (app 0.72.0, plugin 0.1.275): only when the person taps **Use my pioneer log** on their own monthly report, the app reads that service year of their own log and puts the month's whole hours in the Hours field; **Carry forward** asks WordPress to move the month's left-over minutes to the 1st of the next month | Save the person typing hours they already logged, and keep part hours from being lost | Only between the app and the paired WordPress server, for the device's own publisher. The log itself stays private; the hours go into a report only when the person then sends it, like typed hours | Memory only, in the open report form; never written to preferences, files or the offline copy. No new data type and no new device scope |
| Application for auxiliary pioneer service (app 0.70.0, plugin 0.1.240): the month, whether the person wishes to serve continuously, and that they ticked the declaration; read back with the person's name, the congregation's date, and the status of their applications from last month on (waiting, approved, not approved or withdrawn, with when each was sent and answered) | Let a baptized publisher apply for a month from the Field service page, withdraw while it waits, and see the answer. An approved month ticks **Auxiliary pioneer** on that month's report form and, since app 0.71.0, opens Pioneer hours for that month (see the row above) | Only between the app and the paired WordPress server, which records the application against the person and keeps it for two years after it is answered. The Coordinator, the Secretary and the Service Overseer are told an application is waiting; the applicant is told the answer | Memory only while the app is open; never saved on the phone |
| Auxiliary pioneer applications on the Coordinator's, the Secretary's or the Service Overseer's administrator phone, under More > Requests (app 0.70.0, plugin 0.1.240): each waiting application (the publisher's name and group, the month, whether they asked for continuous service, when it was sent), those answered in the last 60 days (the answer, who gave it and when), and the count of waiting ones that comes with the schedule | Let one of those three approve an application or answer "Not approved", after a question that names the person and the month | Only between the app and the paired WordPress server, which checks the account's exact role on every request and records who answered | The lists in memory only while the app is open. The count of waiting applications is part of the schedule response, so it is in the encrypted saved copy while that is kept; no name is |
| Monthly field-service report PDF (one page per group: publisher names, whether they shared in the ministry, Bible studies, hours, pioneer status, comments) | Let an administrator, or a group's overseer or assistant overseer on his publisher phone, share the month's saved reports with the secretary through Android's share sheet when they tap "Share report PDF" | Downloaded from the paired WordPress server, then handed by the person to the app they choose in the share sheet (for example WhatsApp); the app sends nothing itself | One file in the app's private cache (`shared-reports`, served only through a non-exported FileProvider with a temporary read grant to the chosen app); deleted when the next report is prepared, when the app starts, and on disconnect or loss of the connection. Not part of any backup |
| Public talk schedule PDF (for 1 to 3 months: each meeting's date, talk number and title, speaker and a visiting speaker's congregation, song, chairman, Watchtower reader and, when there is a regular one, Watchtower conductor) | Let the Coordinator or the Public Talk Coordinator share the talk schedule (for the notice board, or to send on) when they tap "Share schedule (PDF)" | Downloaded from the paired WordPress server, then handed by the person to the app they choose in the share sheet; the app sends nothing itself | The same single file in the app's private cache as the report PDF, with the same clean-up; not part of any backup |
| S-13 territory record PDF (one service year: every active card's number and the last date it was completed before the year, and for each time it was given out that year, who had it (a group's name, or the circuit overseer's or an overseer's name, marked when it was for a campaign), the date given out and the date returned) | Let a territory servant, the Coordinator, or the Service Overseer share the S-13 when they tap Share in "S-13 territory record" | Downloaded from the paired WordPress server (the same PDF WordPress's S-13 export makes, audited with the device ID), then handed by the person to the app they choose in the share sheet; the app sends nothing itself | The same single file in the app's private cache as the report PDF, with the same clean-up; not part of any backup |
| Hall cleaning and gardening plan: for each week, which of the congregation's groups or which other congregation at the Kingdom Hall (up to four, by name) cleans and does the gardening, the group names, the other congregations' names, and whether this phone may change it; no person's name | Show a publisher when their own group cleans this week or next week, and let the Coordinator or a cleaning coordinator plan the weeks, one at a time or by filling unplanned weeks with a repeating pattern of groups and congregations | Only between the app and the paired WordPress server, which checks the Coordinator's role or the cleaning-coordinator tick again on every change and audits it | Memory only while the app is open; never in the saved copy |
| Hall rota PDF (each week's dates and the name of the congregation that cleans and the one that does the gardening; our own weeks show our congregation's name, never a group's) | Let the Coordinator or a cleaning coordinator give the rota to the other congregations at the hall when they tap "Share rota (PDF)". WordPress can also give them a view-only link to the same names and dates; the app never opens or keeps that link | Downloaded from the paired WordPress server, then handed by the person to the app they choose in the share sheet; the app sends nothing itself | The same single file in the app's private cache as the report PDF, with the same clean-up; not part of any backup |
| Meetings for field service: for the publisher's own group and the whole congregation, and since app 0.86.0 (plugin 0.1.312) for another group when the publisher conducts its meeting, the next two weeks' meetings (date, time, type, group name, place, the conductor's name, a Zoom link and notes when there are any, and whether a date is cancelled); on a phone whose account arranges them (field-service:write, and the Group Overseer's or another role's right to arrange meetings for a group), every repeating (weekly or monthly) and dated meeting of its groups for six weeks, with its type (Midweek, Cart Witnessing or Afternoon Witnessing), and the names and appointment (elder or ministerial servant) of the brothers who may conduct | Show publishers when and where their group meets for field service, show a brother every meeting he conducts so he can say he can't make it, and let those who arrange the meetings add, change, cancel and restore them | Only between the app and the paired WordPress server, which checks the account's right and the group again on every request, stores Zoom links and notes encrypted, and audits every change. No device scope was added | These next two weeks' meetings come with the own-assignment response, so they are in memory and in the encrypted saved copy while it is kept; the arranging screen's data is in memory only while the app is open, never in the saved copy |
| Field service meetings PDF (for 1 to 3 months from this month on: each coming meeting's date, time, type, group, place and conductor's name, and whether a date is cancelled; no Zoom links and no notes) | Let those who arrange the meetings share the coming schedule when they tap "Export PDF" under More > Field service meetings | Downloaded from the paired WordPress server (which lists only the groups the account looks after and the whole congregation's meetings, and audits each PDF it makes), then handed by the person to the app they choose in the share sheet; the app sends nothing itself | The same single file in the app's private cache as the report PDF, with the same clean-up, and deleted again when the person cancels while it is prepared; not part of any backup |
| Public witnessing shifts (app 0.83.0, plugin 0.1.308), only on the phone of a publisher approved for public witnessing: each coming shift's place, address, day, times, notes and number of free places, whether this publisher is booked, and the names of the others booked; what the publisher sends is the shift and day they book or cancel | Let an approved publisher book and cancel a place on a shift, see their own shifts on the Overview, and be reminded of them | Only between the app and the paired WordPress server, which checks the approval on every request | The page is in memory only. The publisher's own shifts (place, address, day and times, no names) come with the own-assignment response, so they are in memory and in the encrypted saved copy while it is kept; a reminder keeps only a keyed identity and the date |
| Meeting attendance: for each midweek and weekend meeting the number of people in person and online, or that the meeting was not held and why (a reason of up to 200 characters); no names of those present. An elder's phone, and an administrator phone that looks after the congregation's records, can read and change every month and see graphs. Since app 0.82.0 (plugin 0.1.307) the phone of a hall attendant or sound operator can read and enter only this week's and last week's counts, and is never sent the reason. Since app 0.91.0 (plugin 0.1.323) also the Memorial: how many attended in person and online, and how many partook, with the earlier years; only the Coordinator and the Secretary enter the partakers, and an attendant's phone is never sent that number or the earlier years | Let those who count the people at a meeting enter the number | Only between the app and the paired WordPress server, which checks the right again on every request, records which publisher entered a count (so that they can correct their own) and audits every save | Memory only while the app is open, also a count typed and not saved yet; never in the saved copy |
| Shepherding calls: on the phone of an elder or ministerial servant who goes on one, the date, the visited publisher's name, the names of the other brothers going and whether it is postponed, never the notes; on the Coordinator's phone, and since app 0.67.0 (plugin 0.1.235) on any current active elder's phone (his administrator or publisher connection), every call from a year back to 180 days ahead (date, the visited publishers' names, who goes and their appointment, status, and notes of up to 4,000 characters), every publisher's name, group and family (to choose whom to visit) and the elders' and ministerial servants' names and appointments; an elder who is not the Coordinator is never sent a call that visits him or his Emergency family, nor offered himself or them as publishers to visit (his family since plugin 0.1.333). Since app 0.91.0 (plugin 0.1.323) the same phones can also show the date of each publisher's last visit, whether one is planned, and until when he or she is skipped, without notes, and can skip a publisher for 12 months and undo it; an elder's is sent without himself and his family | Remind a brother of the visits he goes on, and let the Coordinator and the other elders arrange the calls (adding, changing and marking them done; only the Coordinator deletes one) | Only between the app and the paired WordPress server, which checks again on every request, under its access lock, that the phone is still connected and is the Coordinator's or a current active elder's, stores the notes encrypted and audits every change (an elder's with the phone's ID). The visited publisher's own phone is never sent the call | A brother's own visits come with the own-assignment response, so they are in memory and in the encrypted saved copy while it is kept; the managing screen, notes and last visits included, is in memory only while the app is open, never in the saved copy. On a publisher connection the calls and notes are shown only while the phone has a secure screen lock (without one a card asks for it instead) |
| Maintenance task cards (app 0.101.0, plugin 0.1.346), only on the phone of a publisher who has or helps with a card, and of the Coordinator, the Secretary, the Kingdom Hall Contact and his assistant: each card's code, title, category and checklist, whose card it is, the helpers' names, the due date or month, the instructions, the ticks with who made them and when, and, once done, the date, how long it took, how many helped and the repair notes; requests for helpers (who asks, for whom, a note); the names of the Kingdom Hall Contact and his assistant; the original card as a PDF when the person opens or shares it; and, where a person may choose helpers, the publishers' names | Let a publisher see and report on a maintenance task, and let those who look after the Kingdom Hall give the cards out | Only between the app and the paired WordPress server, which checks on every request who may see or change what, stores the instructions, notes and PDFs encrypted and audits changes. A shared PDF goes only to the app the person picks | In memory only while the app is open, never in the saved copy; an opened or shared PDF is the one file kept in the app's cache (see below) |
| Emergency contacts of one family: the family contact's name and phone number, and the emergency contact's name, relationship and phone number | Let an administrator who may view a group's families reach them, read-only | Only between the app and the paired WordPress server, which audits every view; on this read-only view emails, addresses and notes are not sent to the phone (an account that manages emergency information gets them through the next row). Tapping Call hands the number to Android's dialler without placing a call | Memory only while the contacts dialog is open; cleared when it closes or the screen changes |
| Emergency information management on an administrator's phone whose WordPress account may manage emergency information (`clm_manage_emergency`; the Secretary and the Coordinator by default), for the families in their groups (app 0.68.0, plugin 0.1.237): each family's name, notes and members (publisher names, relationship, who is the primary contact and who may send the family's field-service reports); the family's full emergency record (the family contact's name, phone and email, the current address, optionally with coordinates, the emergency contact's name, relationship, phone, email and address, and free-text notes), with where it came from and when; the family's invite links (label, last day, uses; a new link itself is shown once and can be copied); deletion requests (the requester's name and contact, their reason, status and dates); and the names and groups of the publishers who can be added to a family. Since app 0.99.0 (plugin 0.1.336) **People > Families** has the families on a page of their own: names, members, relationships, who is the primary contact, who may send reports and who is no longer current. A family's notes are sent only when it is opened to change it, and that page asks for no emergency record, invite or deletion request | Let the Secretary or Coordinator do on the phone what the WordPress Emergency screen does: add, change and delete families and their members, open, enter, correct and delete a family's record, create and revoke the invite link a family uses to fill in its own record, and read and resolve deletion requests | Only between the app and the paired WordPress server, which checks the account's live permission and the family's group on every request and audits every reveal and change, as it does in WordPress. A phone whose account lacks the permission is refused and keeps only the read-only contacts above. **Copy link** puts the invite link on Android's clipboard, marked sensitive so Android hides it in the clipboard preview; from there the person pastes it into the message they send the family | Memory only while the app is open, in the app's view model; never written to preferences, files or the offline copy. Text being typed into a form is kept as the screen's saved state, as for the family's own record below. Checked in the code for app 0.68.0, and for app 0.99.0 with `FamiliesUiState`, which is cleared with it: `AppViewModel` (`EmergencyManageUiState`), `EmergencyManagementDialogs.kt`, and `OfflineSnapshotStore`, which has no emergency data |
| The publisher's own family emergency record: the family contact's name, phone and email, the current address (optionally with coordinates), the emergency contact's name, relationship, phone, email and address, and free-text notes | Let the family's primary contact, or a family member allowed to send the family's field-service reports, view and correct the record on their own phone (plugin 0.1.213). Other family members see only whether a record exists; someone in no family cannot create one from the phone | Only between the app and the paired WordPress server, which audits every read and save without the content; a save that crosses someone else's change is refused. Consent evidence from the invitation form stays in WordPress and is kept when the record is edited | Memory only while the app is open; not written to the phone's storage |
| The congregation's request to look at the emergency information (app 0.99.0, plugin 0.1.336), only on the phones of those who may correct their family's record, while it is on and the family has not answered it: the message of up to 600 characters written in WordPress, when it was asked, the family's name and whether it has a record | Ask on the Overview, and once in the Inbox, for the record to be entered, corrected or confirmed. **Still up to date** sends only the time of the record's last change, and WordPress keeps that this person confirmed it and when | Only between the app and the paired WordPress server, which checks on every request who may correct the record. Its Inbox notification has that message, never the family's name or details | The card is in memory only while the app is open, never in the saved copy, and goes when it is answered or the connection ends |
| Notice board (app 0.81.0, plugin 0.1.306; congregation messages before): each notice's title, text, category, whom it is for and the sender's display name; its files (PDF, JPEG, PNG or WebP) when the person opens one, and since app 0.96.0 those of up to 2 MB when they open the notice, to show them in it; and, on the phone of the Coordinator or Secretary (until plugin 0.1.322 also the Service Overseer), the notice they write and the files they pick for it | Let those two post notices for everyone, the elders, the ministerial servants, the pioneers or one group, and show each person the notices that are for them, in the app and as a notification | Only between the app and the paired WordPress server, which stores the files encrypted. The title and the text of a new notice are also handed to Android's on-phone notification service, except for a notice for the elders, which says only that there is one. A file the person opens is handed to the app they choose on their phone | In memory while the app is open. The saved copy (see the first row) also has the notices, except those for the elders, and of their files only those of the pinned notice (at most three, of up to 2 MB each, never of a notice for the elders), so that they show as soon as the app opens, also without a connection: each encrypted with a key of its own, which is encrypted with the saved copy's Keystore key and opens only for this connection and this file. They are deleted as soon as the app learns that the notice was unpinned, changed to other files, turned off or ended, and whenever the saved copy is erased or its notices are. Any other file that is only shown in its notice is in memory, the last six at most. A file that was opened is kept in the app's private cache until another file or report takes its place or the app starts again; a file picked for a notice is held in memory until it is posted. Since app 0.93.0 what is typed for a notice, or for a change to one, and not posted stays when the person opens another screen: it is kept as the app's saved screen state, so Android can bring it back after it closed the app in the background, and is dropped when it is posted or discarded or the connection ends. A notification stays, on screen and in Android's notification history if the phone keeps one, until the person opens or dismisses it, the notice is turned off or ends (removed at the next check), or the phone disconnects |
| Notices that wait for approval (app 0.90.0, plugin 0.1.322), only on the phone of an elder, the Service Overseer, the Coordinator or the Secretary: the title, text, category, audience and duration an elder types for a new notice or for a change to one, who wrote it and when, and since app 0.95.0 (plugin 0.1.330) the files (PDF, JPEG, PNG or WebP) they pick for a new one, which the app downloads only when the person opens one or, since app 0.96.0 and up to 2 MB, to show it in the list of what waits; and for 30 days the title, the answer, when it was given and the name of the account that gave it. Since app 0.93.0 (plugin 0.1.328), when it was not approved, also its text, its files and the reason of up to 300 characters that the Coordinator or Secretary may write | Let an elder write for the notice board, and the Coordinator or Secretary read it first and approve it or not, say why not, and let the elder correct it and send it again. An elder's phone gets only their own | Only between the app and the paired WordPress server, which checks on every request that the person is an elder, or the account's exact role, and stores the text unencrypted, like a notice's, and the files encrypted. Nobody else is shown either before it is approved. Its title and text are never handed to Android's notification service: the notification says only who wrote one, or what the answer was and that there is a reason to read | In memory while the app is open; never in the saved copy. Text being typed into the form, and a reason, not sent yet is also kept as the screen's saved state, so Android can bring it back after it closed the app in the background; so are the names, types, sizes and IDs of files that were sent with it before, never a file itself. A file picked for it is held in memory until it is sent or discarded, and one that was opened is kept as for a notice, in the row above. All of it is dropped when the connection ends |
| Notification prompt state | Show Android's notification dialog by itself only once per install, and know whether Android will still show it, so Settings offers the dialog or Android's settings | Nowhere; remains on the phone | Private preferences store only whether the app has asked, whether the one-time ask after connecting happened, whether an answer from Android is still due (with whether it was the one-time ask and whether Android had shown a rationale before it), whether the app saw the second refusal after which Android stops showing its dialog, and whether the one-time card about Android's settings is due; nothing personal. Kept on disconnect, so the dialog does not return with a new connection; erased when the app is uninstalled |
| Notice check state | Notify once for each new notice, and know which notices are new at the top of the Overview: one is new until the person opens it or marks it as read (or hides it), and again when it is changed | Nowhere; remains on the phone. The background check asks the paired WordPress server, unsigned, only whether the notice board changed | Private preferences store only the notification switch, the "Not now" answer to the notification prompt, the device ID, the last version marker, and the IDs of notices already seen or opened, since app 0.84.0 with a short code made from an opened notice's title, text and file IDs to tell when it was changed; no text and no names. Everything but the switch and the prompt answer is erased on disconnect, re-pairing, or loss of the connection |
| Away dates the person enters or removes (first and last day, which meetings, an optional note of up to 200 characters), and their current and upcoming away dates (the secretary's entries without their notes); since app 0.103.0 (plugin 0.1.351) the answer to new dates also names the person's own parts on those days | Let a publisher tell the congregation when they'll be away, so they aren't given parts then | Only between the app and the paired WordPress server, which stores them encrypted like the away dates the secretary enters. In WordPress, those who look after the person's group details (such as their group overseer and the secretary) see them with the note | Memory only while the Away dates screen is open; not persistently cached |
| "Can't do this part" notices: which of the person's parts, and an optional reason of up to 200 characters | Let a publisher tell whoever schedules a part, more than 2 days before it, that they can't do it | Only between the app and the paired WordPress server, which encrypts the reason and deletes the notice 30 days after the part. The reason goes only to those who schedule that kind of part; the person's own phone is sent back only which parts have a notice, never the reason | The reason is in memory only until it is sent. Which parts have a notice is part of the own-assignment response, so it is in the encrypted saved copy while that is kept |
| Hospitality for a visiting speaker: whether the phone's publisher offered, whether hospitality is arranged, the names of the groups whose publishers may offer when only some may, and, on a phone that manages public talks, who offered, every active group's name (to choose from) and the groups each talk names | Let a publisher offer to take a visiting speaker for coffee or a meal (only a publisher of a named group, when some are named), and the Coordinator or Public Talk Coordinator see who did and choose which groups may | Only between the app and the paired WordPress server, which checks the publisher's group before saving an offer and keeps it until 30 days after the talk | In memory, and in the encrypted saved copy of the schedule while it is kept, as for the schedule |
| The talk programme on an administrator phone that manages public talks: each visiting speaker's name, congregation, contact detail and outlines, the brothers who give talks and their outlines, the talks they give elsewhere (date, brother, talk, destination and notes), and a programme pasted for import | Let the Coordinator or the Public Talk Coordinator arrange the talks, as on the WordPress page | Only between the app and the paired WordPress server, which checks the account on every request | In memory only while the app is open, never in the saved copy. What a public talk, away talk, outline or visiting speaker dialog shows and what is typed into it, and a pasted import of up to 64 KB, is also kept as the screen's saved state, so turning the phone, or Android closing the app in the background, does not lose it |
| Notices from publishers on a phone whose account schedules those parts (the publisher's name, the part and its date, and the reason they gave); under More > Requests also those marked handled in the last 14 days (who handled each and when, never the reason) | Let the Coordinator, Secretary, Service Overseer or Public Talk Coordinator see who can't do a part, how many by kind and week, and mark the notice handled | Only between the app and the paired WordPress server | The open notices in memory, and in the encrypted saved copy of the schedule while it is kept, as for the schedule; the handled list in memory only |
| App connections on an administrator phone: each phone or web app its account may manage (its device ID, used to disconnect it; the publisher's name; the account's name and the name of the account that paired it; the kind of app, device name, last use and status) | Let an administrator see the app connections they look after, as WordPress's Mobile App page lists them, and disconnect one after two warnings | Only between the app and the paired WordPress server | Memory only while the app is open; never saved on the phone |
| QR camera frames | Read the one-time pairing payload | Nowhere; decoded locally with ZXing | Never written to storage |
| Connect link opened on the phone (the website's mobile address, a one-time code and, for an administrator's link since app 0.64.0, its administrator mark) | Connect a participant phone, or an administrator's (a WordPress account connection, with its screen-lock rule), without typing, after the person checks the website and taps Connect | Paired WordPress server selected by the link, only when the person taps Connect | Held in memory until the pairing request; never persisted |
| Connect links on the Coordinator's or Secretary's phone: the participants a link can be made for (name, group and, since plugin 0.1.230, whether a link for them is an administrator's, with their congregation role, and whether this phone may make one, with WordPress's reason when not), recent links (who each is for, an administrator's with its role, who made or revoked it, when it expires or was used), and the one link just made | Let the Coordinator or Secretary send a participant, or an administrator, a link that connects their phone, and revoke it until it is used | Only between the app and the paired WordPress server; the new link is handed by the person to the app they choose in Android's share sheet (for example WhatsApp); the app sends nothing itself | Memory only while the app is open, across screens; never saved on the phone. The new link stays until its card is closed, another link or code is made, it is revoked, or the phone is disconnected or loses its screen lock |
| iPhone/iPad web app codes on the Coordinator's or Secretary's phone (app 0.64.0, plugin 0.1.230): the one code just made (12 characters, for one person, a publisher's or an administrator's as WordPress decides), the site's web app address, and, in the recent list, which rows are codes | Let the Coordinator or Secretary send a publisher, or an administrator, with an iPhone or iPad the web app's address and a one-time code to enter there, and revoke it until it is used | Only between the app and the paired WordPress server; the address and code are handed by the person to the app they choose in Android's share sheet, or copied to Android's clipboard marked sensitive (so Android hides them from its clipboard preview and keyboard suggestions); the app sends nothing itself | Memory only while the app is open, across screens; never saved on the phone. The code stays until its card is closed, another link or code is made, it is revoked, or the phone is disconnected or loses its screen lock. A copy stays on Android's clipboard until something else is copied or Android clears it, as for any copied text |
| Publisher directory (first and last name, group) on a phone allowed to read it; new publishers (first and last name, group, and whether they are a brother or a sister, which is their gender) and corrections from a phone allowed to change it | Let an authorized phone find publishers in its groups, add a publisher, and correct a name or move a publisher to another group | Only between the app and the paired WordPress server. The app sends gender only when adding a publisher, where brother or sister must be chosen; an edit never sends it, and it is changed only in WordPress. A server may still include gender in the directory for older app versions; this app discards it | Memory only while the app is open; not persistently cached. Since app 0.101.1 what is typed or chosen in the open form for a publisher is also kept as the screen's saved state, so turning the phone does not lose it |

The app contains no advertising SDK, analytics SDK, social SDK, crash-reporting
SDK, Firebase SDK, Google Play Services SDK, or remote logging. (Instant alerts
speak to the Google Play services already on the phone, without an SDK; see
"Instant alerts" below.) It does not read contacts,
location, microphone, phone state or advertising ID. Of the phone's photos and
files it reads only those a person picks for a notice in Android's file picker.
It writes nothing to the phone's shared storage. In its own cache it keeps one
file at a time: the PDF being shared, or the notice file being opened. A PDF
that a notice shows the first page of is there only while Android opens it. The
encrypted saved copy, with the files of the pinned notice, and the offline maps
listed above are in the app's own no-backup storage.

## Crash and ANR reports

The app has no crash handler and sends no crash, ANR, or diagnostic report
anywhere. Crashes and ANRs reach the developer only through Google Play's
Android vitals. Android itself collects those reports. They come only from
installs from Google Play (testing tracks included), on certified devices,
whose owner allowed usage and diagnostics sharing with Google. That sharing is
a phone setting: the app neither reads nor changes it.

- **Play Data safety:** leave **App info and performance** (Crash logs,
  Diagnostics) unticked. The form counts data the app sends off the phone, and
  the app sends none. Revisit this answer, the privacy policy, and this file if
  the app ever gets its own crash handler, a crash SDK, or a diagnostics upload.
- **Enforced in the build:** the APK policy check
  (`scripts/verify_distributable_apk.py`) fails a distributable in two cases:
  - it packages a crash-reporting, analytics, Firebase or Google Play services
    SDK. The check looks for the SDK's manifest entries, its class names, and
    its collector hosts.
  - it calls `setDefaultUncaughtExceptionHandler`.

  To add one deliberately, update this file, the Data safety form and the
  privacy policy first, then the verifier's list.
- **Stack traces:** Play reads the R8 mapping from the AAB
  (`BUNDLE-METADATA/com.android.tools.build.obfuscation/proguard.map`) and
  deobfuscates traces itself. Nothing is uploaded separately.
- **Sideloaded administrator APKs** are therefore never in Android vitals.
  Their crash and ANR reports stay on the phone for a few days. Read and
  retrace them by hand (see
  [`DISTRIBUTION.md`](DISTRIBUTION.md#read-a-crash-from-a-sideloaded-apk)).
- **Considered and deferred (2026-11-08):** opt-in crash reports sent to the
  paired WordPress server. They would need a Crash logs entry in the Data
  safety form, and changes to the privacy policy and the plugin's suggested
  privacy text. They would also reach each congregation's administrators
  rather than the developer. A third-party SDK such as Crashlytics or Sentry
  would contradict the statement above and add a third party to the
  disclosures.

## Security controls

- TLS is mandatory; cleartext Android networking is disabled.
- Every authenticated request is signed by a P-256 Android Keystore key.
- Participant Keystore keys do not require the screen to be currently unlocked,
  allowing an opted-in reminder to authenticate after the first post-reboot
  unlock. An administrator session linked to a person may also opt in; its
  locked keys are never bypassed, so a reminder check made while the phone is
  locked waits for the next unlock without contacting the server. Administrator
  pairing requires Android 10+ and a secure screen lock; on Android 15+ both administrator
  keys require the device to be unlocked for every decrypt or signature, while on
  Android 10-14 the signing key works only within an hour of the last device
  unlock. While connected, the decrypted session is also held in the app's
  process memory (never in storage or logs); on Android 15+ an administrator
  copy is dropped on the first read after the phone locks, and the signing key
  stays the hardware gate while locked.
- Mode-specific, creation-time markers prevent an older, unverified, or
  differently configured Keystore alias from being treated as compatible.
  A legacy participant connection remains usable in the foreground but cannot
  enable reminders; an older administrator connection requires secure re-pair.
  A normal administrator lock transition is temporary and never erases or
  replays credentials.
- Backups and device-to-device data transfer are disabled and explicitly
  excluded for every Android storage domain.
- Screenshots and recent-app previews are allowed. The app does not set a
  secure window flag, so a system screenshot or the task switcher can show
  names and assignments that are on screen.
- Territory-card endpoints recheck the WordPress role, group scope, and
  current allocation for every list, detail, and JPEG request.
- Territory servant endpoints (`/clm-mobile/v1/territory-servant`, existing
  scopes) check the publisher's "Territory servant" tick, or the
  Coordinator's or Service Overseer's role, again on every request and again
  before every write. They let the phone give a card out, mark it returned,
  and approve or decline a request; every read and write is audited with the
  device ID. A servant's phone receives who holds each card and since when,
  and the card requests; only the S-13 PDF, downloaded when the person shares
  it, carries a service year's assignment history. No phone receives boundary
  coordinates, the map editor's payload, private notes, exception reasons, or
  do-not-call data.
- Recording a participant departure date revokes that participant's paired
  devices once the date is effective (today or past); a future departure date
  keeps the device connected through its inclusive last day. Retiring a group
  revokes affected administrator devices when their active group scope is
  removed. Android discards a rejected session and requires a new authorized
  pairing; it receives neither participant departure dates nor group-retirement
  records.
- Every Activity and dialog asks Android 12+ to hide overlay windows, and the
  Activity window and each dialog window independently reject obscured or
  partially obscured touches. The schedule's week-filter menu and the help
  tooltips open as small pop-up windows without that touch check; they hold
  no sensitive action, and on Android 12+ overlays stay hidden while the app
  is on screen.
- Task reparenting and cross-app task switching are disabled, and the app
  requires Android 10 or later. Overlay hiding applies on Android 12+; on
  10-11 the obscured-touch rejection compensates.
- Administrator mode requires Android 10 or newer plus a configured Android
  PIN, pattern, or password.
- Camera permission is optional; manual pairing works without it.
- Connect links: `MainActivity` accepts one outside link,
  `congregation-assistant://connect?server=…&code=…`, through a `BROWSABLE`
  filter. Opening one only fills in the pairing review: the app shows the
  website it leads to and connects (as a participant, or for an
  administrator's link, below, as a WordPress account) only after the person
  taps Connect, exactly like a scanned QR code. A link names one participant,
  works once, expires 24 hours after it was made, can be revoked in WordPress
  and in the app, and is refused unless the person who made it is still the
  Coordinator or Secretary with the same password. The link's code sits after
  "#" in the link, so it never reaches the web server; the server stores only
  its hash. The congregation's connect page opens the app with an `intent:`
  link that names this package, so another app that claims the same scheme
  cannot receive the code. `scripts/verify_distributable_apk.py` pins this
  filter and refuses any other browsable component.
- Administrator connect links (app 0.64.0, plugin 0.1.230): WordPress alone
  decides that a link is an administrator's, for a publisher linked to the
  WordPress account of the Coordinator, the Secretary, the Service Overseer
  or a Group Overseer who coordinates public talks (every other Group
  Overseer gets a publisher's link), and only the exact Coordinator may make one for another person
  (the Secretary only for himself). WordPress checks the maker again when the
  link is used: a link for another person works only while its maker is
  still the exact Coordinator, and a maker's own link only while they still
  have administrator access. Such a link carries `m=a` after "#", and
  the connect page adds `mode=admin` to the app link; any other mark is
  refused. The app then reviews a WordPress account connection and pairs it
  as a typed administrator code: it needs Android's screen lock, uses the
  administrator key, and connects only after a tap. WordPress pairs a code
  only in the mode it was made for, so a mark added to a publisher's link, or
  taken off an administrator's, makes the pairing fail without using the
  code. The phone that makes one shows it once and never saves it; a link
  whose mark says otherwise than WordPress's answer is never shown, and the
  phone asks WordPress to revoke it.
- On Android 13+ the app shows Android's `POST_NOTIFICATIONS` dialog once per
  install by itself, after the phone connects and its first load finishes
  (on a phone already connected, on the first open after updating to 0.27.0).
  After that it asks only when the person turns on a reminder or the message
  switch, taps Allow in Settings > Notifications, or accepts the Overview's
  prompt about notices; a dialog asked for that way before the
  one-time ask takes its place. It never shows over one of the app's own
  dialogs. Once the app sees the second refusal, after which Android stops
  showing its dialog, Settings > Notifications opens Android's notification
  settings instead. When the person asks and Android shows nothing (two
  refusals before 0.27.0), or closes the dialog unanswered, the app opens
  Android's notification settings for them. If the one-time ask ends that
  way, a one-time card on the Overview (above the screens on a phone without
  one) opens Android's settings. Android 10 to 12 have no dialog and are
  never asked; nothing is recorded there, so an update to Android 13 still
  gets the one-time ask.
- Assignment reminders are opt-in per kind. A phone that gets assignments
  starts with "1 day before" and "On the day" on when its first load after
  connecting that reads its assignments finds notifications allowed, or when
  the person taps Allow in the dialog shown after connecting (once a load has
  read the assignments, so "1 day before" is on only with a plugin that sends
  it); the other kinds stay off, any choice already made is kept, and
  Settings changes them. The app says so in a notice when it happens.
- The monthly field service report reminder (app 0.74.0) has its own switch
  and posts only while the congregation has switched report reminders on.
  Since app 0.75.2 the switch starts on for a phone linked to a person (as in
  the iPhone/iPad web app): it is switched on once per connection, on the
  first load that reads the phone's assignments, for new connections and for
  phones connected earlier (or, on a phone not opened since the update, by
  its daily assignment check when an assignment reminder is on; with every
  assignment reminder off, only once the app is opened), and a stored marker keeps a switch the person
  turned off from ever being switched on again. This asks for nothing: the
  notification permission is still requested once after connecting, and
  without it nothing shows. On the congregation's reminder days the app reads
  `GET /reports` (the same answer the report form uses, kept in memory only)
  and, when a due report is still missing for the person or someone they
  report for, posts a fixed text with no name, month or hours. If the phone
  could not show a reminder day's notice (the check ran after 8:59 PM, the
  phone was offline or locked, or notifications were off just then), the
  check runs again when the hours next open, once a day, and the notice shows
  on a following day between the congregation's hour and 8:59 PM: once for
  that reminder day, never at night, never after the report was sent, and not
  once the next reminder day has come. Each such check is one more
  `GET /reports`; a day found with nothing owed is finished, and no further
  check is made for it. Between reminder days a check is planned at most 7
  days ahead (one `GET /reports`), so a phone that is not opened learns a
  change to the congregation's days, hour or switch. Coming back to the app
  or changing a reminder switch sends a `GET /reports` only when the reminder
  day that counts is unfinished and the hours are open, or once per
  connection to read the days and hour.
- **Instant alerts (app 0.77.0, plugin 0.1.298; Settings > Instant alerts, on
  by default).** On a phone that has Google Play services and allows the app's
  notifications the app asks them for a push address, through an open-source library (UnifiedPush's embedded
  distributor; no Firebase or Google SDK, no Firebase project), and sends that
  address, a public key made on the phone, and which kinds of notice the
  person wants to the paired WordPress server, which stores them encrypted.
  WordPress pushes to Google (`fcm.googleapis.com`) directly. A push says only
  which kind of notice it is, encrypted for this phone. Google handles the
  push address, the time, the size and the site's address; it gets no name,
  title, date or text. The keys that open a push stay on the phone, in the
  app's private settings and out of backups: they open nothing but that one
  word, and a locked administrator phone must be able to use them. The address
  is given back to Google and forgotten when the phone disconnects, the switch
  is turned off, or a push finds that the app may show no notifications any
  more; WordPress deletes its copy then, when the device is
  revoked, or when Google keeps refusing it.
- Every notification that names anything is still produced on the phone, from
  what it reads from the paired site. Its own WorkManager checks go on without
  instant alerts, so there one can be late (minutes, or hours in battery saver
  or Doze, without a network, with background use restricted, or after a force
  stop until the app is next opened).
- Reminder text contains counts, not assignment names, titles, or roles.
  Notifications use secret lock-screen visibility, local-only delivery (no
  companion-device bridging), and bounded expiry times; Android notification
  history remains under the phone user's control. The v2 channel migration
  refuses to bypass an explicitly disabled v1 reminder channel.
  Android/OEM/user settings remain the ultimate display authority, so
  lock-screen visibility is not treated as a confidentiality boundary.
- Notice board notifications are separate from reminders and follow
  different rules. Their switch (Settings > Notice board) is on by
  default,
  so they start as soon as Android allows notifications for the app. Each new
  notice from someone else posts one notification with its title (or the
  sender's name when it has none) and its text; one for the elders says only
  that there is a new notice, also on an unlocked phone. On a locked screen
  Android is asked to show only "New notice
  on the notice board. Unlock to read it."; as with reminders, the phone's
  own settings decide what a lock screen really shows: a phone without a
  PIN, pattern or password, or one set to show all notification content, can
  show the title and text there. Since app 0.88.1 Settings says so (it used to
  say that the lock screen shows only that there is a new notice). The
  notification is
  local-only (no companion-device bridging) and has no expiry time of its
  own. While the switch is on, the app checks about every 15 minutes when the
  phone has a network: an unsigned request asks the paired server only
  whether the notice board changed, and a signed request fetches them only when
  they did. An administrator phone cannot sign while locked, so it checks
  after the next unlock. If the server has ended the phone's connection, the
  check removes the posted notices' notifications and stops.
- Inbox update notifications (Settings > Inbox updates, on by default) are
  for phones that read their own assignments. Each new inbox item posts one
  notification with its title and text, which can name the part, talk, date
  or the group member who sent a field service report. Like reminders they
  use secret lock-screen visibility, so Android is asked to show nothing of
  them on a secure lock screen (early Android 13 builds ignore that when the
  phone is set to show all notification content), and they are local-only. Territory card reminders (a publisher's own
  card at 90 and 120 days, and the notice to territory servants that a card's
  holder has left) are inbox items and arrive the same way. So are, since app
  0.76.0 with plugin 0.1.297, notices that a request is waiting, for the
  people the congregation chose who can answer it: they name the publisher and
  the part and its day, or who asked for a territory card, never a reason or a
  note. Since app 0.90.0 with plugin 0.1.322 the Coordinator and the Secretary
  are told the same way that a notice waits for their approval, by whom, and its
  author whether it was approved, never the notice's title or text, nor the
  reason when it was not. No new data
  is collected and none is sent anywhere else. The app keeps only item IDs, the
  inbox version, and a flag saying a check was skipped while the phone was
  locked, never the text. The background check runs about every 15 minutes with
  a network. It needs no visit to the Inbox: the
  connected load of a phone that reads its person's assignments reads the
  inbox too (signed the first time in each run of the app, then only when an
  unsigned check says it changed) and plans the check, so it starts when the
  phone connects. The first answer a connection records never notifies, so the
  items that already existed do not all arrive at once. In the background an
  unsigned request asks whether the inbox changed, and a signed request
  fetches it only when it did; without a saved check token it makes no
  request and waits for the app to open. An administrator phone on Android 15
  or newer cannot sign while locked: a check that meets the lock sends
  nothing, and is made up for by one extra check when the app is next opened
  or, when Android still has the app's process, at the unlock (heard by a
  receiver registered in the process, which needs no permission; it is
  exported so that the lock screen's protected broadcast, which no ordinary
  app may send, reaches it, it acts on that one action only, and it only
  asks for checks that run at most once; best effort, not confirmed on a
  device); otherwise by the next 15-minute check after the unlock.
- The release manifest requests `INTERNET`, `CAMERA`,
  `HIDE_OVERLAY_WINDOWS`, and `POST_NOTIFICATIONS`. AndroidX WorkManager also
  contributes `ACCESS_NETWORK_STATE`, `WAKE_LOCK`, and
  `RECEIVE_BOOT_COMPLETED` for constrained, reboot-resilient work, plus
  AndroidX's app-specific, signature-only dynamic-receiver permission.

## Conservative Play Console answers to verify

- **Data encrypted in transit:** Yes.
- **Users can request deletion:** The connected phone can disconnect; an
  authorized WordPress administrator can revoke a device. Participant record
  deletion and legal-rights requests follow the published site privacy policy.
- **Privacy policy inside the app (app 0.88.1):** Settings and the connect
  screen have a **Privacy policy** button that opens the page named on Google
  Play in the phone's browser. The app itself sends nothing to that page.
- **Data shared with third parties by the app:** No. The selected WordPress
  hosting provider still processes server-side data and must be disclosed by
  the publishing entity.
- **Instant alerts (app 0.77.0):** the push address is an identifier of this
  installation, so **Device or other IDs** must be declared as collected (sent
  to the paired site), for **App functionality**, optional (it has a switch)
  and not shared: Google delivers the push for the site as its service
  provider. Check these against Google's current definitions, and update the
  published privacy policy, before the first release that has them.
- **Data sold:** No.
- **Account creation in the app:** No. Pairing is issued by an existing,
  authorized WordPress administrator.
- **Camera collection:** No camera image or video is collected, stored, or
  transmitted; frames are processed ephemerally on-device to read a QR code.
- **Connect links:** a link is made by an administrator in WordPress or in
  the app and sent by them through the share sheet; the app adds no data
  type. Opening a link on a participant's phone is the same one-time pairing
  as a QR code. Since app 0.64.0 an administrator's link (WordPress decides,
  from the person) is the same one-time pairing as an administrator QR code.
- **iPhone/iPad web app codes (app 0.64.0):** no new data type and no new
  device scope. The Coordinator's or Secretary's phone makes the same web
  app code WordPress's Mobile App page makes, on the connect links route,
  only where WordPress says the site can serve the web app; WordPress
  decides from the person whether it is a publisher's or an
  administrator's. The person shares the address and code through the share
  sheet or copies them (marked sensitive). The code is shown once and kept
  in memory only. One whose answer the phone can't read, or whose web app
  address is on another site than the phone's, is never shown, and the
  phone asks WordPress to revoke it.
- **Administrator links and codes from a phone (app 0.64.0):** no new data
  type and no new device scope. The list of people says, for showing only,
  which would get an administrator's (with their congregation role) and
  whom this phone may not connect, with WordPress's reason; WordPress
  checks both again on every request and records each in its Audit Log.
- **Territory servant tools and the S-13 (app 0.32.0):** no new data type.
  Card holders' names (a group, the circuit overseer, or an overseer) and the
  circuit overseer's name a servant types are names, as for the schedule; the
  S-13 PDF is handed by the person to the share sheet, like the report PDF,
  and the app sends nothing itself.
- **Group reports on a group leader's publisher phone (app 0.63.0):** no new
  data type and no new device scope. A group's overseer or assistant
  overseer sees his group's monthly reports (the same fields as the own
  report, for each publisher of the group), shares the report PDF, and may
  fill in a report, without comments, only for a publisher who has none
  saved, for last month or this month. On his own row, and on the rows of
  people he reports for from his own app, WordPress sends only comments sent
  from an app, as on his own report, never notes the secretary recorded.
  WordPress checks his leadership again on every request and audits every
  read, PDF and save with the device ID. The phone shows them only while it
  has a screen lock, keeps them in memory only, never in the saved copy, and
  drops them when WordPress no longer counts him as a leader, when the screen
  lock is removed, and on disconnect.
- **Unsaved report drafts (app 0.73.0):** no new data type and nothing new
  sent. What a person types into their own report, or an administrator or
  group leader into the group's reports, and has not yet sent or saved, is
  held in the app's memory while it is open (`AppViewModel`:
  `SelfReportUiState.drafts`, `AppViewModel.fieldServiceDraftState`), so turning
  the phone or visiting another tab does not lose it. It is never written to
  preferences, files, the offline copy or Android's saved instance state, and
  it is dropped on disconnect, when another connection takes over, when the
  report it was typed over changed in WordPress, and, for the group's
  reports, with them (no screen lock, or no longer allowed).
- **Notice board:** a notice is text a person types, sent to the paired
  WordPress server and shown, with the sender's display name, to the phones of
  the people it is for. Since app 0.81.0 it can have files the sender picks
  with Android's own file picker, so the app needs no storage permission. Check
  it against the form's **Messages** ("Other in-app messages") and **Files and
  docs** data types, and **Photos** for a picture, at submission time, with the
  same first-party reasoning as the schedule data.
- **Notices that wait for approval (app 0.90.0, plugin 0.1.322):** no new data
  type and no new device scope. It is the same kind of text as a notice, typed
  by a person and sent to the paired WordPress server, so it belongs under
  **Messages** ("Other in-app messages") as above. What is new is who types it:
  every elder can, also on a participant phone, and the Coordinator or the
  Secretary reads it before anybody it is for. Since app 0.95.0 (plugin
  0.1.330) a new one can have files, picked with Android's own file picker as
  for a notice, so **Files and docs** and **Photos** apply as above: no new
  data type.
  Since app 0.93.0 (plugin 0.1.328) the one who reads it can type a reason when
  it is not approved, which only its author and those two are shown: the same
  kind of text, and no new data type.

- **Meetings for field service and shepherding calls (app 0.45.0):** no new
  device scope and no new data type for the field service meetings: names,
  places and times as for the schedule. The meeting types, the monthly
  meetings and the field service meetings PDF (app 0.59.0) add none either:
  the PDF holds the same names, places and times, and is handed by the
  person to the share sheet, like the report PDF. Shepherding notes are text
  an elder types about a visit, sent to the paired WordPress server and shown
  only on the Coordinator's phone and, since app 0.67.0 (plugin 0.1.235), the
  phone of any current active elder (his administrator or publisher
  connection), never with a call that visits him; they are kept in memory
  only, and on a publisher connection shown only while the phone has a secure
  screen lock. Only the Coordinator deletes a call. Check the notes against
  the form's "Other user-generated content" and "Other info" types at
  submission time, with the same first-party reasoning as the schedule data.
  Opening Shepherding to every active elder adds no data type and no
  recipient: the calls and notes still go only between the app and the
  congregation's own WordPress site, never to the developer or a third
  party, so the Play data-safety answers need no change for 0.67.0.

- **Privacy notice (app 0.69.0, plugin 0.1.239):** when the secretary has
  switched the congregation's notice on, a connected person sees it once, in
  place of the app's pages, and taps one button to say they have read it. The
  app then sends the notice's revision number to the paired WordPress site,
  which records it against the person. No new data type is collected from the
  phone and no device scope is added: the request is signed like every other
  and carries only the device ID the phone already sends. The notice text is
  kept in memory only. The Play data-safety answers need no change for
  0.69.0.

- **Pioneer hours and auxiliary pioneer applications (app 0.70.0, plugin
  0.1.240):** no new device scope. A regular pioneer's daily hours, the kind
  of approved assignment their credit hours were for, and notes
  are text, numbers and a choice from a fixed list the person enters about their own ministry, sent to the
  paired WordPress server and read back only by that person's own connected
  devices; the phone keeps them in memory only, and only while the Pioneer
  hours screen is open. Since app 0.70.6 the Field service page reads the
  same log when it opens, to show the running month's progress on the
  "Ministry Goal & Progress" card, and keeps just that month's total
  (minutes and goal, no days or notes) in memory while connected: no new
  data type, recipient or storage. Since app 0.71.0 (plugin 0.1.269) a
  publisher who is approved to auxiliary pioneer keeps the same log for
  their approved months: the days, the time in the ministry and the notes
  (never credit hours), and the 30 or 15 hour goal they choose for a month.
  The goal card shows their running month the same way, from the same one
  total. Still no new device scope, and no new data type, recipient or
  storage: WordPress names such a person in `/me` with
  `pioneerHoursAuxiliary`, and only then does the app ask for their months.
  An application to auxiliary
  pioneer is a month, a yes/no for continuous service and a ticked
  declaration, seen by the three brothers who answer it. Both are the same
  kind of first-party data as the monthly field service report (hours in the
  ministry), which the form already covers: check the note against the
  form's "Other user-generated content" type at submission time. Neither
  goes to the developer or a third party.

For a conservative Play declaration, review the current definitions for
“collected,” “ephemeral processing,” “user ID,” “personal info,” and “app
activity” at submission time. Treat the device/participant identifiers,
display names, and admin assignment action as disclosed data unless the current
Play guidance clearly excludes the specific first-party processing model.

## Release checklist

1. Publish a mobile-inclusive privacy notice on the WordPress site.
2. Confirm the hosting provider, subprocessors, retention, deletion procedure,
   and responsible-party contact.
3. Complete the Play Data safety form from the deployed facts, not this draft.
   Check it again for app 0.68.0: an administrator's phone now also handles
   the full emergency records of families (addresses, optionally with coordinates,
   emails and notes), notes about a family and deletion requests. For app 0.69.0
   nothing new is collected: the phone only tells its own WordPress site that
   the person has read the congregation's privacy notice. For app 0.70.0 a
   regular pioneer's phone also sends the hours, the kind of approved
   assignment their credit hours were for, and the notes they enter day by
   day, and a publisher's phone an application to auxiliary pioneer. For
   app 0.71.0 an approved auxiliary pioneer's phone sends the same daily
   hours and notes (no credit hours) for their approved months, and the
   monthly goal of 30 or 15 hours they choose: the same kind of data from
   one more group of people, so the answers need no change. For app 0.99.0
   nothing new is collected either: the Families page shows what the app
   already handled, and an answer to the request for emergency information says
   only that the record is still right.
4. Use a protected Play App Signing key; never add a keystore or passwords to
   this repository.
5. Test participant and admin pairings against staging over real HTTPS.
6. Test revocation, clock drift, refresh rotation, stale midweek/service/weekend
   swaps, notification denial/channel blocking, reminder expiry, a
   notice (one for everyone and one for the elders) arriving on a locked and an
   unlocked phone, opening a notice's file, large text,
   TalkBack, dark mode, camera denial, and a phone without a camera.
7. Pilot with a small group before general distribution.

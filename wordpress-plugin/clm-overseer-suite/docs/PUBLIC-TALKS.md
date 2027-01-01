# Public talk programme

The public talk overseer is the existing **Public Talk Coordinator** duty
(`clm_manage_public_talks`). The Coordinator already holds that duty. WordPress
administrators do not receive it unless they also have the duty or the
Coordinator role. Every write checks that capability again on the server.

## Catalogue

Schema 1.0.63 adds `public_talk_outlines`. Plugin upgrade inserts the 190
official outlines (number and title). Numbers that are not in that list are
not created; 59, 82, 122 and 123 are the gaps in 1–194. Each official row
keeps `seed_number`. A later upgrade inserts a seed number that is still
missing and does not change a row that already has that `seed_number`, or a
row that already uses that outline number. Renaming, renumbering and retiring
are overseer edits. Retiring sets `active` to 0. Talks keep `outline_id`, so
history still shows the title that was copied onto the talk when it was saved.

An overseer can also add a catalogue outline that is not from the official
list (`origin` `custom`).

A scheduled talk can instead use a **custom title** (`custom_outline` = 1,
no `outline_id`). That is for a one-off talk, not a new catalogue row.

## Speakers

`is_approved_public_speaker` marks an active elder or ministerial servant as
approved to give public talks. The overseer sets it in WordPress, from Public
talks → Outlines & speakers or from the publisher form; administrator phones
(app 0.43.1 and later) only link outlines. Outline links
(`public_talk_speaker_outlines`) are the overseer’s own assignment and apply
immediately.

Only current publishers (active, and the leave date, the last day in site time,
not passed) can be newly approved, given outlines, or picked by auto-fill. A
brother who has left or is inactive is listed, marked "left or inactive"
(`active: false`), only while he still holds an approval or outlines, so the
overseer can take them away; one with neither is not listed. His pending
outline suggestions leave the review list and can no longer be accepted.

Visiting speakers live in `public_talk_visiting_speakers`: name, congregation,
and contact. Contact is encrypted (`talk.visiting_contact`). Name and
congregation stay readable so they can be scheduled. Outlines link through
`public_talk_visiting_outlines`. Auto-fill does not place visiting speakers;
they are arranged by hand.

A talk's private notes stay when a visiting speaker's name, congregation or email
is changed: what the form in WordPress shows in **Notes** is what is saved,
and a phone, which does not show them, leaves them. Media and hospitality entered
for the speaker before are cleared. The web app sends the hospitality host again
with a corrected name or congregation and says who still hosts.

## Local talks and away talks

The local weekend schedule remains `public_talks`. New columns:

| Column | Meaning |
| --- | --- |
| `outline_id` | Catalogue outline, when one was chosen |
| `custom_outline` | One-off title |
| `assignment_source` | `manual`, `auto_fill`, or `import` |
| `assignment_locked` | 1 for manual and import. Auto-fill writes 0 until someone edits the talk |
| `visiting_speaker_id` | Directory row, when the talk uses one |

`public_talk_away` is a brother giving a talk at another congregation: date,
brother, outline or custom title, destination, encrypted notes. On that date
he is left out of the local speaker, chairman, Watchtower reader and
hospitality host choices, out of auto-fill, and out of weekend support duties.
An away talk is refused while he still has one of those parts in the public
talk on that date (`409 talk_assignment_conflict`). The date must be within
his time with the congregation (not after his leave date). Since plugin 0.1.208,
a brother's own upcoming away talks also appear on his Overview (`GET /assignments`,
both in `overview.items` and `awayTalkAssignments`), showing the date, talk
title, and destination congregation without ever exposing private overseer notes.
Since plugin 0.1.210, public talk overseers can also export a printable schedule
PDF of away talks for a chosen date range from WordPress
(**Public Talks → Away talks → Export PDF**, `GET /clm/v1/public-talk-away/schedule-pdf`)
and Android (`GET /clm-mobile/v1/public-talk-away/schedule-pdf`, scope `public-talks:swap`);
private notes are never printed.

## A talk that is not published yet

Since plugin 0.1.329 (schema 1.0.89) the talks of a month stay a draft until the
overseer publishes them, with **Publish** above the list or on a phone. A talk
belongs to the month of the Monday of its week. In a month that is not published
every name waits, also one chosen by hand. After that a change by hand goes out
at once, and only what auto-fill chooses waits again. What was published is never
hidden again, and nothing is published by itself.

`public_talks.draft_roles` says which names of a talk wait, always in this order:
`speaker`, `chairman`, `watchtower_reader`, `hospitality_host` (and
`opening_prayer`, `closing_prayer` of a livestream). `speaker` stands
for the talk itself, so its number, title, outline and song wait with it. When
auto-fill gives a published talk another speaker, only `speaker` waits: the
chairman and the reader stay as everybody knows them. Another conductor for one
weekend waits in the same way (`watchtower_conductors.is_draft`).

| Where | A name that waits |
| --- | --- |
| Whoever plans the talks, and phones that plan any schedule | Shown, marked **Draft** |
| The printed talk schedule | Shown, with "Draft, not published yet" on every page |
| Publishers' schedule | "Not published yet"; a talk of which nothing is published is not there |
| His own Overview, reminders and Inbox | Nothing until it is published |
| Speaker e-mails | Not sent, and not marked as sent |
| Hospitality | Offered only for a talk whose speaker is published; who offers himself never waits |
| Clashes, auto-fill and the last use of an outline | Counted as any other name |
| Whoever conducts that weekend | The regular conductor, until the other one is published |

Away talks are not part of it: a brother sees his away talk as soon as it is
saved.

## When an outline was last given

Since plugin 0.1.314 the talk dialog in WordPress shows, for each outline, when
it was last given at our hall and when it is planned next
(`GET /clm/v1/public-talk-outlines`, capability `clm_manage_public_talks`). Each
outline there has `uses`: every talk here that used it and is not cancelled, by
its link or, for an older talk, by its number. A talk counts as given from its
own day, only the last one given names its speaker, and the talk being edited is
left out. An outline used here less than `repeatWeeks` from the chosen date,
before or after it, gets a note, which never stops a save. `repeatWeeks` is 26, or
what the filter `clm_overseer_public_talk_repeat_weeks` returns, within the 4 to
104 weeks auto-fill allows.

A past talk whose weekend meeting was cancelled does not count as given, here or
in auto-fill.

## A weekend without a meeting

When a special event cancels a weekend meeting, a talk on that date does not take
place. It is kept as it is, so that it can be moved to another date:

- Whoever manages public talks sees it marked **Weekend meeting cancelled** in
  WordPress, the web app and Android. The printed schedule says "Cancelled" and
  names the event.
- The publishers' schedule says that the weekend meeting is cancelled and leaves
  the talk out. The speaker, the chairman, the Watchtower reader and the
  hospitality host see their part as cancelled and are not reminded of it.
- Nobody can offer hospitality for it. An offer already made stays until it is
  withdrawn or the speaker changes; correcting a visiting speaker's name counts
  as a change, also when the form sends the same host again.
- Who is given a part in it gets no news of that. When the event is changed or
  deleted and the meeting is held again, the people of the talk are told of
  their part.
- Who saves the event is told which talks have to be moved.
- Until the talk is moved or cancelled its people still count as having it: the
  checks for a second part on the same day, and for someone who leaves, still
  name it.

Away talks are not counted, although auto-fill does count them.

Since plugin 0.1.316 (app 0.87.0) the talk dialogs of the Android app and of the
web app for iPhone and iPad show the same, in the same words, from
`GET /clm-mobile/v1/public-talk-programme`, which carries `uses` and `repeatWeeks`.
They match a typed talk number to the catalogue by its number, retired outlines
included. `uses` is not in WordPress's own `GET /clm/v1/public-talk-programme`,
`GET /my-public-talk-outlines` or the import.

## The weekend of a circuit overseer's visit

Since plugin 0.1.325 a special event of the type Circuit Overseer visit has three
more fields, all optional: the title of his **public talk**, the title of his
**concluding talk**, and the **closing song** of the weekend
(`public_talk_title`, `concluding_talk_title` and `weekend_closing_song_number` of
`congregation_events`). Whoever manages special events types them there. Until a
title is known everybody reads **Title to be announced**. The Watchtower study
takes 30 minutes that weekend. The programme is on the WordPress Public Talks
page, the schedule of both apps, and the public talks PDF.

Like a cancelled weekend, a visit counts by the weekend meeting's own date. When
an event cancels that same weekend meeting, there is no programme.

A talk planned for that weekend with somebody else is kept as it is, and nothing
moves by itself:

- Whoever manages public talks sees it with a warning to move it to another date,
  and is told so when the visit is saved (`talkNotice`). Its chairman and reader
  move with it, so they are chosen again for the visit weekend. When it has a
  visiting speaker, the warning also says what to do if it is the circuit
  overseer's own talk, typed by hand under another name: change its speaker to
  "Circuit overseer".
- Publishers see the circuit overseer's talk instead, once, and without the
  hospitality arranged for the planned speaker. The planned speaker and his host
  see their part as cancelled and are not reminded. The chairman, the Watchtower
  conductor and the reader keep their parts and their reminders.
- Nobody can offer hospitality for it, and auto-fill leaves that weekend alone.
- The PDF leaves the planned talk out, because the page may hang in the hall.

A talk planned with the circuit overseer himself as the visiting speaker is his
talk. There is nothing to move, and its chairman and reader are chosen as for any
talk. He is recognised by his name in the event, by the name in Settings when the
event has none, and always by the words "Circuit overseer". A name that is only
alike does not count, because it could be another visiting speaker's. The lists,
the schedule and the PDF show the title and his name from the event for it. It may
have a host.

When another talk is still planned beside his, only that talk is to be moved. What
reaches people is decided for each talk (`Weekend_Meetings::talks_not_held()`):
reminders, the news of a part, hospitality, assignment notices, away dates and the
notice on saving the visit. `parts_not_held()` answers for a date.

**Choose chairman and reader** on a visit weekend, in WordPress and on a phone that
manages public talks, opens the Add talk dialog filled in for that talk: the date,
"Circuit overseer" as the visiting speaker, and the title typed in the event. Those
words stay right when the name in the event is changed. Nothing is saved until the
dialog is. When his talk is there already, WordPress opens it, also when it was made
after the page was loaded; a phone that did not know of it is refused on saving and
loads the schedule again. A second talk of his for that weekend is refused (409
`talk_date_taken`). The button is not shown while another talk still has to be
moved. A visit weekend without a chairman is an open part on the administrators'
Overview; one without a reader is not.

## A branch programme, as a livestream or a recording

Since plugin 0.1.337 (schema 1.0.94) a weekend can have a programme from the branch
office instead of a public talk and the Watchtower study: **Branch programme
(livestream or recording)**, called "Livestream" before 0.1.338 and `livestream` in
the code, the database and the API still. In WordPress it
is chosen at the top of **Add talk** or **Edit**, under **Programme**. It is a row
of `public_talks` with `kind` `livestream` (`talk` for every other row), and it has
a title, two prayers and notes:

| Column | Meaning |
| --- | --- |
| `kind` | `talk` or `livestream` |
| `opening_prayer_participant_id` | Who says the opening prayer |
| `closing_prayer_participant_id` | Who says the closing prayer |

- It is only on the weekend meeting day, and it is alone that day: a talk on the
  same date is refused, and so is a livestream beside a talk (`409 talk_date_taken`).
- Without a title it gets the name of a special event of that day (not of a circuit
  overseer's visit or the Memorial), of several the shortest one, otherwise
  "Programme from the branch office". On another date it gets the name of that date,
  unless somebody chose its title.
- The prayers are two different brothers, approved for prayer and free on the date,
  by the same rules as a chairman. A support duty on that weekend is no obstacle, as
  for a prayer in the midweek meeting. Either can be left open.
- Nobody else is asked for or missing: no speaker, chairman, Watchtower conductor or
  reader, no hospitality, song, outline or media. `Watchtower_Conductors` leaves the
  weekend out. A circuit overseer's visit shows no weekend programme on that date.
- Changing a talk into a livestream removes everything of the talk except its notes,
  and its speaker's links stop working. Changing it back removes the prayers and the
  title. Whoever loses or gets a part is told, the Watchtower conductor too.
- The prayers are parts as any other: on the publishers' schedule, on the brother's
  Overview and calendar, with reminders and "I can't do this part", in the checks for
  away dates, leaving and an away talk, and in the printed schedule.
- It waits to be published as a talk does (`draft_roles`): `speaker` stands for the
  livestream itself, and `opening_prayer` and `closing_prayer` for the names.
- Auto-fill leaves the date alone, and the CSV import has no livestreams.

Phones that know livestreams read them from `livestream` in `GET /schedule` (see
[MOBILE-API.md](MOBILE-API.md)). An older app shows both names after the title. A
page or app that does not know them and gives the row a speaker, a chairman or a
reader is refused (`409 talk_assignment_conflict`) with a sentence that says so.

## The Watchtower conductor

One regular conductor is chosen under **Settings → Watchtower conductor**. He is an
active elder, and he conducts every weekend by himself, from the day he is saved.
Without a regular conductor nothing about conductors shows anywhere.

Only for a weekend when somebody else conducts is another elder chosen, in the
talk dialog beside the chairman and the reader, or with **Choose another conductor**
on the weekend itself. The conductors are in a table of their own,
`watchtower_conductors` (schema 1.0.87), one row for each regular conductor
(`kind` `regular`, from `starts_on`) and one for each week with another brother
(`kind` `week`, `starts_on` its Monday). So a weekend without a planned talk has a
conductor too, and an app that does not know about him cannot erase him.

He is never also the weekend chairman or the Watchtower reader that day. Choosing
one man for both is refused (`409 talk_assignment_conflict`) wherever a chairman,
a reader or a conductor is chosen: the talk dialog, the phones, a swap, moving or
restoring a talk, and the CSV import. A new regular conductor who is already the
chairman or the reader on coming weekends is refused with those dates; the page
then offers to save him anyway.

He may give the local public talk on a day he conducts. The lists of speakers and
conductors, and the auto-fill preview, only say so. A new regular conductor who has
support duties on weekends he conducts now is saved, and the page names those dates.
Moving a meeting week does not give the conductor a support duty (409
`public_talk_conflict`).

A weekend that is over keeps what was true that day: one on which he was away or no
longer in the congregation does not name him afterwards.

Nothing else is ever stopped because of the conductor. When he is away, gives a
talk elsewhere, has left, is no longer an elder, was deleted, or is already the
chairman or the reader that day, the weekend says **Conductor needed** to whoever
manages public talks, with the reason. Publishers are never told that a part is
open. A cancelled weekend has no conductor. During a circuit overseer's visit he
conducts for 30 minutes.

| Where | The conductor |
| --- | --- |
| Overview and calendar of his own phone | Shown, as `talk:{date}:watchtower_conductor` |
| Reminders the day before and on the day | Yes, not for a cancelled weekend |
| "I can't do this part" | Yes; it goes to whoever manages public talks |
| News of a change | Both brothers are told; a new regular conductor without a date |
| Weekend support duties | He gets none that weekend, as the reader |
| His away dates, leaving, deletion, an away talk | Never refused because of it; the weekend then needs a conductor |
| Hospitality | He may host |
| Statistics and part history | Not counted, as the chairman and the reader of the weekend are not |

## Auto-fill

Public talks → Auto-fill, or `POST /public-talk-auto-fill/preview` then
`/apply` (WordPress and `clm-mobile/v1`, scope `public-talks:swap`).

- Starts today or later, on the congregation’s weekend meeting day, for 1–26 weeks (default 12).
- Uses approved local elders and ministerial servants who have active outlines.
- Skips a date that already has a talk, unless **Replace earlier auto-fill** is on and that talk is an unlocked `auto_fill` row that is still `planned` (an invited or confirmed talk is kept).
- Skips a week whose meeting a congregation event cancels, the weekend of a circuit overseer's visit, and a date whose talk was cancelled.
- Does not assign a brother twice on the same date, a brother with an away talk that day, or a brother whose weekend away period covers it.
- Does not use an outline number used locally or away within the repeat gap (default 26 weeks; the gap itself is allowed), before or after the date.
- Prefers the brother who has not spoken locally for the longest time, then fewer local talks in the past year, then a stable id order. The outline that has waited longest is preferred.
- What it chooses stays a draft until it is published, in a published month too.
- Preview writes nothing. Apply recomputes the plan and returns `409 plan_changed` instead of saving when it no longer matches the preview.

## CSV import

Header, in this order:

```
type,date,speaker,congregation,outline_number,custom_title,destination,notes,chairman,reader
```

| type | Required | Meaning |
| --- | --- | --- |
| `local` | `date`, `speaker` | Our weekend. `speaker`, `chairman` and `reader` are `First Last` of a publisher. |
| `visiting` | `date`, `speaker`, `congregation` | A speaker from elsewhere. A new name is added to the visiting directory on import. |
| `away` | `date`, `speaker`, `destination` | Our brother at another congregation. |

Use `outline_number` **or** `custom_title`. An unknown number, including the gaps, is rejected. Dates are `YYYY-MM-DD`. At most 500 rows and 200 KB.

Names match current publishers only (active, and the leave date not passed). A speaker must be an elder or ministerial servant, a chairman approved as chairman, and a reader approved as reader. A retired outline, a turned-off visiting speaker, or a chairman or reader who conducts the Watchtower study that day, or a brother who has an away talk and a local duty on the same date (already saved or in the file) is shown on its row. A quoted cell may hold a line break.

Preview does not write. Commit with `conflictPolicy` `reject` writes nothing if any row is not ready, or if a row is refused on save (the error names its line). `skip` writes only the ready rows and marks a row refused on save as `error`. A new visiting speaker on several rows is added once. Saved rows are `import` and locked.

## Outline suggestions

Off by default (`clm_public_talk_outline_suggestions`). The overseer turns them on from the outlines screen. An approved speaker then sees **Talk outlines** under More, on Android and in the web app, and can send a list (`POST /my-public-talk-outlines`, scope `assignments:self`). The list stays pending. Accept replaces that speaker’s outlines; reject leaves them. The speaker cannot edit anyone else or the schedule. An overseer edit never waits for approval. Turning suggestions off hides the chooser and refuses new submissions; pending rows remain until reviewed.

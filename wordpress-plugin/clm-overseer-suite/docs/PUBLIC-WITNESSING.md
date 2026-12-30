# Public witnessing

Since plugin 0.1.308 (schema 1.0.82; Android app 0.83.0). Places where people
book a shift: a location, a time, and a number of places. An approved
publisher books and cancels on their own phone; the people who manage the
Service Schedule arrange the shifts on **Public Witnessing** in WordPress.

This is not the group's cart meeting. A **Cart Witnessing** meeting under
[Meetings for field service](FIELD-SERVICE-MEETINGS.md) is a group going out
together, at a place and a time, with nobody named. Neither page changes the
other, and the **Cart group** of the Service Schedule is unchanged. When a
shift is at the same time as a cart meeting of its group (or of any group,
for a shift that is for everyone), the WordPress page says so and asks before
the shift is saved.

## Who can do what

| Who | What |
| --- | --- |
| `clm_manage_service_schedule` (the Service Overseer and the Coordinator by default) | Everything on the WordPress page: locations, shifts, cancelling a date, booking people on and off, and (since plugin 0.1.318) approving publishers. They see every name. |
| Whoever may edit the publisher's record | Ticks **Public Witnessing** among its approvals. |
| An approved publisher, on their own phone | Books and cancels their own places, and sees the names of the others booked on every shift in their list. |
| Everyone else | Nothing: the page is not offered, and the routes answer 403. |

Names are shown so that people can choose whom to go with; the apps say
**Other approved publishers will see your name** beside the button that books.
It is names only: no phone numbers, and not that somebody is away. A shift for
one group, and its names, are seen by that group only. A shift that is over
leaves the list, so only the people who manage shifts still see who was on it.

**Approved publishers**, a tab of the WordPress page, is the same approval
as **Public Witnessing** on the publisher's record: either place shows what was
set in the other. It is there because the Service Overseer cannot edit
publishers' records, and the apps tell a publisher without the approval to ask
the Service Overseer. **Approve someone** lists the publishers in the
congregation now who are not approved yet. **Remove approval** says how many
coming shifts they are booked on and asks first. Nothing else on the record
changes.

`Public_Witnessing::visible_names()` is the only place that decides which
names a publisher sees. The apps show the names they are sent.

## Shifts and dates

- A shift is **weekly** or **one-off**, has 1–20 places, and is for everyone
  approved or for one field service group.
- WordPress makes the weekly dates up as they are shown. Only a cancelled date
  and the bookings are stored.
- Each booking keeps the start and end time it has. New times for a shift move
  the coming bookings with it; past ones keep the times they had.
- Notes on a location or a shift are encrypted, and labelled "Approved
  publishers can see this".

## Booking

- A publisher books up to 28 days ahead, as many shifts as they like, but not
  two at the same time. Someone who manages shifts can book people up to 90
  days ahead.
- The publisher, the shift, its location and its bookings are locked, in that
  order, so the last place goes to one person.
- **Away dates.** Booking for oneself asks "Book during your away dates?" and
  may go on. Booking someone else who is away is refused; **Book someone** lists
  them last and says why (away, booked at that time, or leaving). Away dates added
  after a booking leave it in place; the page and the publisher's phone show
  the clash.
- **Cancelling** is possible until the shift starts and always asks first.
  Under 48 hours before the start, the question says that the Service Overseer
  and the Coordinator will be told, and they are, in their Inbox.
- Someone who loses the approval, leaves, is switched off or changes group
  loses the coming bookings they may no longer have, at once and again in the
  hourly job. They are told, and the places are free.

## Changing a shift

A change that affects people asks first. The question says how many are
booked and what will happen; it is asked again if that changed before the
answer (`questionToken`). Then:

- cancelling a date, ending a weekly shift or archiving a location ends the
  coming bookings;
- new times keep the bookings, except for someone whose other shift would then
  overlap, who is named in the question;
- another group ends the bookings of people outside it;
- the number of places cannot go below the number booked on any coming date.

Everyone whose booking changed gets an Inbox item, and an instant alert when
they have those switched on.

## On the phones

**More > Public witnessing**, on Android and in the iPhone/iPad web app, with
**All**, **Free places** and **My shifts**. The row on **More** says how many
shifts the publisher has. On the Overview each one is a row of **Coming up**
(**Your own week** for an administrator), by date with everything else; those
of this week always show, and **See all shifts** in a row opens the page. The
reminders the publisher chose for their
assignments (a day before, and so on) count these shifts too. See
[MOBILE-API.md](MOBILE-API.md#public-witnessing).

The approval changes nothing in the bar at the bottom: everyone has **More**
there, and it gets one more row.

An app from before this version shows none of it.

## What is stored, and for how long

| Table | What |
| --- | --- |
| `clm_public_witnessing_locations` | Name, address, encrypted notes, whether archived |
| `clm_public_witnessing_shifts` | Location, weekday or date, times, places, group, status, encrypted notes; also one row for each cancelled date of a weekly shift |
| `clm_public_witnessing_reservations` | Shift, date, times, publisher, and who booked them when it was not themselves |

The daily clean-up deletes a booking 12 months after its shift, with one-off
shifts and cancelled dates of that age and weekly shifts that ended before
then. Deleting a publisher deletes their bookings. The audit log keeps who was
booked on which shift and date (the publisher's internal identifier, not the
name) for its own period, one year unless changed in the settings, also after
the booking or the publisher is deleted.

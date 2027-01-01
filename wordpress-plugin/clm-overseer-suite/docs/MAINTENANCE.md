# Maintenance Task Cards

Congregation Assistant keeps the yearly maintenance plan of the Kingdom Hall as a list of task cards. A card is given to a publisher, who ticks its checklist with the helpers and reports it done.

The plugin contains no task cards of its own. A new site starts with an empty plan; the congregation adds its own cards with **Add a card** or reads in PDF files it already has with **Import PDF cards**. What is on a card stays in that congregation's own database.

## Roles and permissions

- **Coordinator and Secretary** (exact congregation-wide role covering every active group):
  - Choose one **Kingdom Hall Contact** and one optional **Assistant** from the active publishers in WordPress (**Meetings → Maintenance**). A page that was opened before somebody else changed them is refused (HTTP `409`, `stale_version`) when it sends `expectedUpdatedAt`.
  - Can do everything in Maintenance in WordPress, and in the apps what the Kingdom Hall Contact can do there.
- **Kingdom Hall Contact and Assistant**:
  - In the Android app and the iPhone/iPad web app, **without a WordPress login**: give out cards, cancel an assignment, answer requests for helpers, skip a month, report a card done, mark it as **Recorded in portal**, and open the PDFs.
  - In WordPress (when their account is linked) also: add, import, change, archive and restore cards, and change the team, the month or the instructions of an assignment. The apps can't do this.
  - The check is live: somebody who is made inactive, whose group is not active, or whose leave date has passed loses access at once.
- **Main assignee and helpers**:
  - Open their own card, tick items (`Done`, `N/A`, or clear) and open the card's PDFs. Each tick is saved on its own under a lock, so two people never overwrite each other.
  - Only the **main assignee** and the managers can report the card done. Helpers receive HTTP `403`.
  - Reporting a card done and cancelling an assignment send the `rowVersion` of the page. What became of the card is checked first: one that was cancelled (HTTP `409`, `assignment_cancelled`) or recorded (`assignment_locked`) is not changed, and one that was reported done is not reported again by somebody else and not cancelled (`assignment_completed`), unless the page shows that state. After any other change meanwhile nothing is saved either (`stale_version`).
  - After a card is reported done, the main assignee and the helpers can no longer change its ticks (HTTP `409`, `assignment_completed`). Managers still can until the card is recorded.
- **Helper requests and names**:
  - Only the **main assignee** can ask for helpers.
  - **Elders and ministerial servants** (checked live) and managers choose from a list with names only (`{ participantId, displayName }`). A manager then adds the helpers.
  - Every other publisher never receives the list (`GET /maintenance/candidates` and `requestedParticipantIds` both return HTTP `403`) and describes in words who is needed.
  - The publisher who asked gets an Inbox message when a manager approves or declines the request, and each helper who is added gets the usual one.
  - The main assignee and the helpers see the names of their own team. The names somebody asked for are shown only to that publisher and to the managers. Somebody without a task card does not see who the Kingdom Hall Contact is.

## The yearly plan

- A card has a title, an optional code (letters A to Z, digits and `. - _ /`; a typographic dash becomes `-`), a category, a frequency in months, planned months (January to December), a high-risk mark, reminders and a checklist. All of it can be changed, and a card can be archived and restored. Two cards can't have the same code, also when one is archived or belongs to another congregation (HTTP `409`, `card_exists`).
- A card can have up to 40 reminders and 25 sections, and a section up to 60 items and 10 notes. A longer list is refused with a message (HTTP `422`, `list_too_long`), never cut.
- In WordPress the page has the parts **Yearly plan**, **Assignments and requests** and **Task cards**.
- A card is on the **Due** list when this month is a planned month and nobody has the card for it. Giving it out for its next planned month does not take it off the list. A card without planned months is due so many months after it was last done, and at once when it never was.
- **Overdue:** a planned month that was not done stays on the list, marked overdue with its month, until the card is done or a manager skips the month. That is so when somebody has the card too: it is listed with the name of who has it (`assignedTo`, `assignmentId`). An assignment for a later turn is not shown there, so the overdue month can still be given to somebody. A card is listed once, with the oldest month it waits for. Doing the card for a month also settles the months before it.
- **Planned months and a frequency above 12 months:** the next planned month counts only after that interval. A card for October with a frequency of 24 months, done or skipped for October 2027, is due again in October 2029.
- **Skip this month** settles only the month shown; the card then waits for its next planned month, after the interval when its frequency is above 12 months. The yearly plan marks the month as skipped (`skippedMonths` beside `monthStates`, and a dash in the PDF); the column `skipped_months` of a card keeps the newest 60.
- A card is never overdue for months before it was added, for months while it was archived or with another congregation, or for months added to the plan later. One exception: when an older month of the same card is still waiting and stays in the plan, a later month that is added and already past waits too, until it is done or skipped.
- A card can be given out once for a month (HTTP `409`, `already_assigned`), and not while it is archived (`409`, `card_archived`).
- When an assignment is cancelled, the card is free again. The publisher and the helpers no longer see it, and it no longer shows them **Maintenance**. Their Inbox messages about it are removed, and each of them, except whoever cancelled it, gets one that it was cancelled. It is the same for somebody who is taken off the team, or whose card goes to another congregation: they are told that they are no longer on it. Somebody who gets another role on the card (main assignee or helper) gets the message for the new one in place of the old. Saving a team without a change tells nobody.
- When the person who has a card is no longer a current publisher, nobody has it: the card is due again, and giving it to somebody else cancels the old assignment.
- The date a card was done can't be in the future.
- The Kingdom Hall Contact and the Assistant get one Inbox reminder a month with the number of cards on the list, and how many of them are overdue.
- The column `plan_settled_month` of a card holds the last month that needs nothing more. The daily cleanup moves it forward before it removes an old finished assignment, so a card done long ago does not become overdue.

## Shared Kingdom Halls

- Uses the list **Other congregations at the Kingdom Hall** in Settings & Privacy (`hallCongregations`), as Hall Cleaning does.
- **For a card:** a card can be given to another congregation for good (`congregationId`). It stays in the yearly plan under that congregation's name, and is left out of the **Due** list and the reminders.
- **For one time:** when a card is given out, a manager can choose another congregation instead of a publisher. Nobody here is notified.
- A congregation can't be removed from the list while it still has active task cards or open assignments.

## Import from PDF

- The PDF is read in the browser with PDF.js, which is bundled under `assets/pdfjs/` (Mozilla PDF.js `4.10.38`, Apache-2.0, which includes OpenJPEG, BSD-2-Clause; the licence texts are `LICENSE` and `LICENSE_OPENJPEG` there). Nothing is loaded from another site.
- The title, a code made of letters and digits, a high-risk mark, reminders and checklist items are shown for the manager to correct before anything is saved. The page says which card an imported one replaces (`targetCardId`) or that it is a new one (`createNew`). A new one never overwrites a card, and a card that is replaced never gets the code of a third one: when the code is taken, the answer is HTTP `409`, `card_exists`, with the title of the card that has it.
- The card that is suggested, and the one a request without either field updates, is the card with the same code. The same title counts only when one of the two has no code; two cards with different codes stay two cards.
- When `CLM_PRIVATE_MEDIA_PATH` is set, the original PDF (up to 4 MB) is kept encrypted outside the public web folder. Without it the text and the checklist are still saved.
- A PDF that can't be kept (not a complete PDF, over 4 MB, no room left, too little memory, or another file being saved) never stops its card: the text is saved and `pdfNotice` says why.

## PDFs

- A task card as it was given out and filled in: state, people, dates, reminders, checklist with ticks, and what still needs repair.
- The yearly plan, for managers.
- Both use the plugin's own plain layout (`Maintenance_Card_Export`).

## Encryption, retention and deletion

- `maintenanceContacts`, `instructions_note`, `repair_notes` and `request_note` are encrypted with a separate context for each, bound to the record.
- Completed, recorded and cancelled assignments and their helper requests are removed **18 months** after their last change by the daily cleanup.
- Deleting a publisher removes them from the contacts, teams, ticks and requests. The cards they had and did not finish are cancelled, so they are due again.

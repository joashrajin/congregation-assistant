package za.org.congregationassistant.ui.screens

import java.time.LocalDate
import org.junit.Assert.assertEquals
import org.junit.Assert.assertFalse
import org.junit.Assert.assertNull
import org.junit.Assert.assertTrue
import org.junit.Test
import za.org.congregationassistant.data.Appointment
import za.org.congregationassistant.data.Clearable
import za.org.congregationassistant.data.ShepherdingBundle
import za.org.congregationassistant.data.ShepherdingCall
import za.org.congregationassistant.data.ShepherdingCallSave
import za.org.congregationassistant.data.ShepherdingHousehold
import za.org.congregationassistant.data.ShepherdingStatus
import za.org.congregationassistant.data.ShepherdingVisitor
import za.org.congregationassistant.data.ShepherdingVisitorCandidate
import za.org.congregationassistant.ui.SHEPHERDING_DATE_REQUIRED_MESSAGE
import za.org.congregationassistant.ui.SHEPHERDING_DATE_WINDOW_MESSAGE
import za.org.congregationassistant.ui.SHEPHERDING_ELDER_REQUIRED_MESSAGE

/** The shepherding call editor: the elder rule, and that a save carries only what changed. */
class ShepherdingEditingTest {
    private val bundle = ShepherdingBundle(
        today = "2027-01-11",
        from = "2026-10-13",
        to = "2027-07-10",
        calls = emptyList(),
        households = listOf(
            ShepherdingHousehold("h-1", "Dora Publisher", "Group 1", "Dora", "Publisher", "fam-1", "Publisher family"),
            ShepherdingHousehold("h-2", "Eve Publisher", "Group 2", "Eve", "Publisher", null, null),
            ShepherdingHousehold("h-3", "Zoë Smith", null, "Zoë", "Smith", null, null),
            ShepherdingHousehold("h-4", "Adam Smith", null, "Adam", "Smith", null, null),
            ShepherdingHousehold("h-5", "Sam Publisher", "Group 1", "Sam", "Publisher", "fam-1", "Publisher family"),
        ),
        visitors = listOf(
            ShepherdingVisitorCandidate("elder-1", "Alan Elder", Appointment.ELDER),
            ShepherdingVisitorCandidate("servant-2", "Ben Servant", Appointment.MINISTERIAL_SERVANT),
            ShepherdingVisitorCandidate("servant-4", "Dan Servant", Appointment.MINISTERIAL_SERVANT),
        ),
    )

    /** A past call of a brother who has since stepped down as an elder, so he is no longer listed. */
    private val pastCall = ShepherdingCall(
        id = "call-1",
        rowVersion = 4,
        visitDate = "2026-12-02",
        status = ShepherdingStatus.PLANNED,
        householdParticipantId = "h-1",
        householdName = "Dora Publisher",
        visitors = listOf(ShepherdingVisitor("former-elder", "Old Brother", null)),
        notes = "Brought the brochure",
    )

    @Test
    fun aNewCallNeedsItsDateOrTbdHouseholdAndTwoVisitorsWithAnElder() {
        val appointments = visitorAppointments(bundle, null)
        assertEquals(CHOOSE_VISIT_DATE_MESSAGE, NEW_SHEPHERDING_DRAFT.problem(appointments))
        val dated = NEW_SHEPHERDING_DRAFT.copy(visitDate = "2027-01-20")
        assertEquals(CHOOSE_HOUSEHOLD_MESSAGE, dated.problem(appointments))
        val household = dated.copy(householdIds = listOf("h-2"))
        assertEquals(CHOOSE_VISITOR_MESSAGE, household.problem(appointments))
        assertEquals(CHOOSE_VISITOR_MESSAGE, household.copy(visitorIds = listOf("elder-1")).problem(appointments))
        // Two ministerial servants without an elder are refused; elder + servant works; >2 refused.
        assertEquals(SHEPHERDING_ELDER_REQUIRED_MESSAGE, household.copy(visitorIds = listOf("servant-2", "servant-4")).problem(appointments))
        assertNull(household.copy(visitorIds = listOf("servant-2", "elder-1")).problem(appointments))
        assertEquals(CHOOSE_VISITOR_MESSAGE, household.copy(visitorIds = listOf("elder-1", "servant-2", "servant-4")).problem(appointments))
        assertEquals("Choose two visiting brothers.", CHOOSE_VISITOR_MESSAGE)

        // Date TBD saves with null visitDate.
        val tbd = NEW_SHEPHERDING_DRAFT.copy(
            dateTbd = true,
            householdIds = listOf("h-1", "h-5"),
            visitorIds = listOf("elder-1", "servant-2"),
        )
        assertEquals(
            ShepherdingCallSave(
                visitDate = Clearable(null),
                householdParticipantIds = listOf("h-1", "h-5"),
                status = ShepherdingStatus.PLANNED,
                visitorParticipantIds = listOf("elder-1", "servant-2"),
                notes = Clearable(""),
            ),
            tbd.save(null, appointments).getOrThrow(),
        )
    }

    @Test
    fun aPastCallCanBeMarkedDoneAfterItsElderSteppedDownButNotGivenOtherVisitors() {
        val appointments = visitorAppointments(bundle.copy(calls = listOf(pastCall)), pastCall)
        assertNull(appointments["former-elder"])
        val done = pastCall.draft().copy(status = ShepherdingStatus.COMPLETED).save(pastCall, appointments).getOrThrow()
        assertEquals(ShepherdingCallSave(id = "call-1", rowVersion = 4, status = ShepherdingStatus.COMPLETED), done)
        // Changing who goes checks the rule again: two ministerial servants alone are refused.
        val servants = pastCall.draft().copy(visitorIds = listOf("servant-2", "servant-4")).save(pastCall, appointments)
        assertEquals(SHEPHERDING_ELDER_REQUIRED_MESSAGE, servants.exceptionOrNull()?.message)
    }

    @Test
    fun anEditSendsOnlyWhatChanged() {
        val call = pastCall.copy(visitors = listOf(ShepherdingVisitor("elder-1", "Alan Elder", Appointment.ELDER)))
        val appointments = visitorAppointments(bundle, call)
        assertNull(call.draft().save(call, appointments).getOrThrow())
        // The same brothers in another order is no change.
        val reordered = call.copy(visitors = call.visitors + ShepherdingVisitor("servant-2", "Ben Servant", Appointment.MINISTERIAL_SERVANT))
        assertNull(reordered.draft().copy(visitorIds = listOf("servant-2", "elder-1")).save(reordered, appointments).getOrThrow())
        val cleared = call.draft().copy(notes = "  ").save(call, appointments).getOrThrow()
        assertEquals(ShepherdingCallSave(id = "call-1", rowVersion = 4, notes = Clearable(null)), cleared)
        val moved = call.draft().copy(visitDate = "2027-02-01", householdIds = listOf("h-1", "h-3")).save(call, appointments).getOrThrow()
        assertEquals(
            ShepherdingCallSave(
                id = "call-1",
                rowVersion = 4,
                visitDate = Clearable("2027-02-01"),
                householdParticipantIds = listOf("h-1", "h-3"),
            ),
            moved,
        )
        val madeTbd = call.draft().copy(dateTbd = true, visitDate = null).save(call, appointments).getOrThrow()
        assertEquals(ShepherdingCallSave(id = "call-1", rowVersion = 4, visitDate = Clearable(null)), madeTbd)
        assertEquals(
            "The notes can be up to 4000 characters.",
            call.draft().copy(notes = "n".repeat(4_001)).save(call, appointments).exceptionOrNull()?.message,
        )
    }

    @Test
    fun aCallWithNoDateIsOnlyPlannedOrPostponed() {
        val appointments = visitorAppointments(bundle, null)
        val tbd = NEW_SHEPHERDING_DRAFT.copy(dateTbd = true, householdIds = listOf("h-2"), visitorIds = listOf("elder-1", "servant-2"))
        assertNull(tbd.problem(appointments))
        assertNull(tbd.copy(status = ShepherdingStatus.POSTPONED).problem(appointments))
        assertEquals(SHEPHERDING_DATE_REQUIRED_MESSAGE, tbd.copy(status = ShepherdingStatus.COMPLETED).problem(appointments))
        assertEquals(
            "Choose the visit date before marking the call done or cancelled.",
            tbd.copy(status = ShepherdingStatus.CANCELLED).save(null, appointments).exceptionOrNull()?.message,
        )
        // A stored Date TBD call marked done in the editor is refused before it is sent.
        val stored = pastCall.copy(
            visitDate = null,
            visitors = listOf(ShepherdingVisitor("elder-1", "Alan Elder", Appointment.ELDER), ShepherdingVisitor("servant-2", "Ben Servant", Appointment.MINISTERIAL_SERVANT)),
        )
        val storedAppointments = visitorAppointments(bundle, stored)
        assertEquals(
            SHEPHERDING_DATE_REQUIRED_MESSAGE,
            stored.draft().copy(status = ShepherdingStatus.COMPLETED).save(stored, storedAppointments).exceptionOrNull()?.message,
        )
        // So is a dated call made Date TBD and cancelled in one go.
        val dated = stored.copy(visitDate = "2027-01-20")
        assertEquals(
            SHEPHERDING_DATE_REQUIRED_MESSAGE,
            dated.draft().copy(dateTbd = true, status = ShepherdingStatus.CANCELLED).save(dated, storedAppointments).exceptionOrNull()?.message,
        )
        // With a date it can be done.
        assertEquals(
            ShepherdingCallSave(id = "call-1", rowVersion = 4, status = ShepherdingStatus.COMPLETED),
            dated.draft().copy(status = ShepherdingStatus.COMPLETED).save(dated, storedAppointments).getOrThrow(),
        )
    }

    @Test
    fun theVisitorCountIsCheckedOnlyWhenTheBrothersChangeButTheElderAlsoWhenTheDateDoes() {
        // A historical call with one elder: moving its date keeps the brothers as they are.
        val lone = pastCall.copy(visitors = listOf(ShepherdingVisitor("elder-1", "Alan Elder", Appointment.ELDER)))
        val loneAppointments = visitorAppointments(bundle, lone)
        assertEquals(
            ShepherdingCallSave(id = "call-1", rowVersion = 4, visitDate = Clearable("2027-01-20")),
            lone.draft().copy(visitDate = "2027-01-20").save(lone, loneAppointments).getOrThrow(),
        )
        assertEquals(
            ShepherdingCallSave(id = "call-1", rowVersion = 4, visitDate = Clearable(null)),
            lone.draft().copy(dateTbd = true).save(lone, loneAppointments).getOrThrow(),
        )
        // Its brother has since stepped down as an elder: WordPress checks the elder rule when the
        // date changes, Date TBD included, so the phone says so before sending.
        val appointments = visitorAppointments(bundle, pastCall)
        assertEquals(
            SHEPHERDING_ELDER_REQUIRED_MESSAGE,
            pastCall.draft().copy(visitDate = "2027-01-20").save(pastCall, appointments).exceptionOrNull()?.message,
        )
        assertEquals(
            SHEPHERDING_ELDER_REQUIRED_MESSAGE,
            pastCall.draft().copy(dateTbd = true).save(pastCall, appointments).exceptionOrNull()?.message,
        )
    }

    @Test
    fun untickingDateTbdBringsBackTheCallsDateNeverToday() {
        val appointments = visitorAppointments(bundle, pastCall)
        val opened = pastCall.draft()
        val ticked = opened.withDateTbd(true, stored = opened, today = bundle.today)
        assertTrue(ticked.dateTbd)
        val unticked = ticked.withDateTbd(false, stored = opened, today = bundle.today)
        assertFalse(unticked.dateTbd)
        assertEquals("2026-12-02", unticked.visitDate)
        // Ticked and unticked by mistake, then only the notes edited: the date is not sent.
        assertEquals(
            ShepherdingCallSave(id = "call-1", rowVersion = 4, notes = Clearable("Bring the tract")),
            unticked.copy(notes = "Bring the tract").save(pastCall, appointments).getOrThrow(),
        )
        // Even when the draft lost its date (as a restored editor may), the call's date comes back.
        assertEquals("2026-12-02", ticked.copy(visitDate = null).withDateTbd(false, stored = opened, today = bundle.today).visitDate)
        // A call stored as Date TBD, or a new one, starts at today.
        val storedTbd = pastCall.copy(visitDate = null).draft()
        assertEquals(bundle.today, storedTbd.withDateTbd(false, stored = storedTbd, today = bundle.today).visitDate)
        assertEquals(bundle.today, NEW_SHEPHERDING_DRAFT.copy(dateTbd = true).withDateTbd(false, stored = null, today = bundle.today).visitDate)
    }

    @Test
    fun aVisitDateMustBeWithinTheYearBackAndSixMonthsAheadWordPressTakes() {
        val loaded = bundle.copy(from = "2026-01-11", to = "2027-07-10")
        val window = shepherdingDateWindow(loaded)
        assertEquals(LocalDate.parse("2026-01-11")..LocalDate.parse("2027-07-10"), window)
        // Never past the dates loaded either, so the call stays in the list.
        assertEquals(LocalDate.parse("2026-10-13")..LocalDate.parse("2027-07-10"), shepherdingDateWindow(bundle))
        val appointments = visitorAppointments(loaded, null)
        val call = NEW_SHEPHERDING_DRAFT.copy(householdIds = listOf("h-2"), visitorIds = listOf("elder-1", "servant-2"))
        assertNull(call.copy(visitDate = "2026-01-11").problem(appointments, window = window))
        assertNull(call.copy(visitDate = "2027-07-10").problem(appointments, window = window))
        assertEquals(SHEPHERDING_DATE_WINDOW_MESSAGE, call.copy(visitDate = "2026-01-10").problem(appointments, window = window))
        assertEquals(SHEPHERDING_DATE_WINDOW_MESSAGE, call.copy(visitDate = "2027-07-11").save(null, appointments, window = window).exceptionOrNull()?.message)
        // Checked only when the date changes: a call whose date is kept can still be marked done.
        val old = pastCall.copy(visitDate = "2026-01-05", visitors = listOf(ShepherdingVisitor("elder-1", "Alan Elder", Appointment.ELDER)))
        val done = old.draft().copy(status = ShepherdingStatus.COMPLETED).save(old, appointments, window = window).getOrThrow()
        assertEquals(ShepherdingCallSave(id = "call-1", rowVersion = 4, status = ShepherdingStatus.COMPLETED), done)
    }

    @Test
    fun thePublisherVisitedIsNeverOneOfThoseGoing() {
        val appointments = visitorAppointments(bundle, null)
        val call = NEW_SHEPHERDING_DRAFT.copy(visitDate = "2027-01-20", householdIds = listOf("elder-1"), visitorIds = listOf("elder-1", "servant-2"))
        assertEquals(HOUSEHOLD_AMONG_VISITORS_MESSAGE, call.problem(appointments))
        // Changing only whom it visits is checked too.
        val stored = pastCall.copy(visitors = listOf(ShepherdingVisitor("elder-1", "Alan Elder", Appointment.ELDER), ShepherdingVisitor("servant-2", "Ben Servant", Appointment.MINISTERIAL_SERVANT)))
        val household = stored.draft().copy(householdIds = listOf("h-1", "servant-2")).save(stored, visitorAppointments(bundle, stored))
        assertEquals(HOUSEHOLD_AMONG_VISITORS_MESSAGE, household.exceptionOrNull()?.message)
    }

    @Test
    fun anEditorOfACallChangedMeanwhileKeepsWhatWasTypedAndSendsNothingOld() {
        val call = pastCall.copy(visitors = listOf(ShepherdingVisitor("elder-1", "Alan Elder", Appointment.ELDER)))
        val opened = call.draft()
        // Meanwhile someone marked it postponed and moved it.
        val theirs = call.copy(rowVersion = 5, status = ShepherdingStatus.POSTPONED, visitDate = "2026-12-09")
        val typed = opened.copy(notes = "Bring the Bible study brochure")
        assertFalse(typed.sameAs(opened))
        assertTrue(opened.copy(visitorIds = opened.visitorIds.reversed(), notes = " Brought the brochure ").sameAs(opened))
        val rebased = typed.rebasedOnto(opened, theirs.draft())
        assertEquals(ShepherdingStatus.POSTPONED, rebased.status)
        assertEquals("2026-12-09", rebased.visitDate)
        assertEquals("Bring the Bible study brochure", rebased.notes)
        val appointments = visitorAppointments(bundle, theirs)
        assertEquals(
            ShepherdingCallSave(id = "call-1", rowVersion = 5, notes = Clearable("Bring the Bible study brochure")),
            rebased.save(theirs, appointments, theirs.editBase()).getOrThrow(),
        )
        // Saved against what it opened with, at that version: only the notes, at version 4.
        assertEquals(
            ShepherdingCallSave(id = "call-1", rowVersion = 4, notes = Clearable("Bring the Bible study brochure")),
            typed.save(theirs, appointments, call.editBase()).getOrThrow(),
        )
    }

    @Test
    fun theListShowsTbdFirstThenUpcomingSoonestFirstAndPastLatestFirst() {
        val today = LocalDate.parse("2027-01-11")
        fun call(id: String, date: String?, status: ShepherdingStatus = ShepherdingStatus.PLANNED) =
            pastCall.copy(id = id, visitDate = date, status = status)
        val calls = listOf(
            call("old", "2026-11-01"),
            call("later", "2027-03-01"),
            call("donePast", "2026-12-15", ShepherdingStatus.COMPLETED),
            call("doneFuture", "2027-02-01", ShepherdingStatus.COMPLETED),
            call("tbd", null),
            call("today", "2027-01-11"),
            call("recent", "2027-01-10"),
        )
        assertEquals(listOf("tbd", "today", "later"), shepherdingCallsShown(calls, today, ShepherdingFilter.UPCOMING).map { it.id })
        assertEquals(listOf("doneFuture", "donePast"), shepherdingCallsShown(calls, today, ShepherdingFilter.COMPLETED).map { it.id })
        assertEquals(listOf("recent", "donePast", "old"), shepherdingCallsShown(calls, today, ShepherdingFilter.PAST).map { it.id })
        assertEquals(
            listOf("tbd", "old", "donePast", "recent", "today", "doneFuture", "later"),
            shepherdingCallsShown(calls, today, ShepherdingFilter.ALL).map { it.id },
        )
    }

    @Test
    fun householdsGroupByFamilyAndSurnameSortedBySurname() {
        val sections = groupShepherdingHouseholds(bundle.households)
        assertEquals(
            listOf(
                "Group:Publisher family:[h-1, h-5]",
                "Single:h-2",
                "Group:Smith family:[h-4, h-3]",
            ),
            sections.map { section ->
                when (section) {
                    is ShepherdingHouseholdSection.FamilyGroup -> "Group:${section.label}:${section.members.map { it.id }}"
                    is ShepherdingHouseholdSection.Single -> "Single:${section.entry.id}"
                }
            },
        )
    }

    @Test
    fun householdsAreFoundByNameOrGroup() {
        val sections = groupShepherdingHouseholds(bundle.households)
        fun idsFor(query: String): List<String> = filterHouseholdSections(sections, query, emptySet()).flatMap { section ->
            when (section) {
                is ShepherdingHouseholdSection.FamilyGroup -> section.members.map { it.id }
                is ShepherdingHouseholdSection.Single -> listOf(section.entry.id)
            }
        }
        assertEquals(listOf("h-1", "h-5", "h-2"), idsFor("publisher"))
        assertEquals(listOf("h-2"), idsFor("eve group 2"))
        assertEquals(listOf("h-3"), idsFor("ZOË"))
        assertEquals(5, idsFor("  ").size)
    }

    @Test
    fun chosenPublishersStayVisibleEvenPastDisplayLimitWhenUnsearched() {
        val many = (1..35).map { idx ->
            ShepherdingHousehold("p-$idx", "Member $idx", null, "Member", "S${idx.toString().padStart(2, '0')}")
        }
        val sections = groupShepherdingHouseholds(many)
        val shown = visibleHouseholdSections(sections, "", setOf("p-35"), limit = 5)
        assertEquals(6, shown.size)
        assertTrue(shown.first() is ShepherdingHouseholdSection.Single && (shown.first() as ShepherdingHouseholdSection.Single).entry.id == "p-35")
    }

    @Test
    fun visitorsAreNamedWithTheirAppointment() {
        assertEquals("No one is going yet", visitorsLine(emptyList()))
        assertEquals(
            "Alan Elder (elder) and Ben Servant (ministerial servant)",
            visitorsLine(
                listOf(
                    ShepherdingVisitor("elder-1", "Alan Elder", Appointment.ELDER),
                    ShepherdingVisitor("servant-2", "Ben Servant", Appointment.MINISTERIAL_SERVANT),
                ),
            ),
        )
        assertEquals("A, B and C", namesSentence(listOf("A", "B", "C")))
    }
}

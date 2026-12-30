package za.org.congregationassistant.ui.screens

import java.util.Locale
import org.junit.Assert.assertEquals
import org.junit.Assert.assertFalse
import org.junit.Assert.assertNull
import org.junit.Assert.assertTrue
import org.junit.Before
import org.junit.Test
import za.org.congregationassistant.data.AttendanceMeeting
import za.org.congregationassistant.data.AttendanceMeetingInput

class AttendanceFormTest {
    @Before
    fun useEnglishDates() {
        Locale.setDefault(Locale.ENGLISH)
    }

    private fun meeting(
        kind: String = "midweek",
        week: String = "2030-10-07",
        date: String = "2030-10-10",
        attendance: Int? = null,
        manualSkip: Boolean = false,
        skipReason: String? = null,
        automaticSkip: Boolean = false,
    ) = AttendanceMeeting(
        kind = kind,
        weekStart = week,
        date = date,
        attendance = attendance,
        skipped = manualSkip || (automaticSkip && attendance == null),
        manualSkip = manualSkip,
        skipReason = skipReason,
        automaticSkip = automaticSkip,
        automaticReason = if (automaticSkip) "Convention" else null,
        circuitVisit = false,
    )

    @Test
    fun nothingIsSavedUntilSomethingChanges() {
        val form = listOf(meeting(attendance = 98).toEditable())
        assertFalse(form.hasChanges())
        assertEquals("No changes to save.", form.validateForSave().error)
    }

    @Test
    fun onlyChangedMeetingsAreSentWithTheirCountsAndSkips() {
        val unchanged = meeting(attendance = 98)
        val entered = meeting(kind = "weekend", date = "2030-10-13")
        val skipped = meeting(week = "2030-10-14", date = "2030-10-17")
        val form = listOf(
            unchanged.toEditable(),
            entered.toEditable().copy(attendance = "125"),
            skipped.toEditable().copy(skipped = true, skipReason = "  Zoom only "),
        )

        val result = form.validateForSave()

        assertNull(result.error)
        assertEquals(
            listOf(
                AttendanceMeetingInput("weekend", "2030-10-07", 125, false, ""),
                AttendanceMeetingInput("midweek", "2030-10-14", null, true, "Zoom only"),
            ),
            result.inputs,
        )
    }

    @Test
    fun clearingACountWithoutSkippingSendsAnEmptyRowThatClearsIt() {
        val form = listOf(meeting(attendance = 98).toEditable().copy(attendance = ""))
        assertEquals(
            listOf(AttendanceMeetingInput("midweek", "2030-10-07", null, false, "")),
            form.validateForSave().inputs,
        )
    }

    @Test
    fun badCountsAndContradictionsAreRefusedWithAClearMessage() {
        val base = meeting().toEditable()
        assertTrue(listOf(base.copy(attendance = "10000")).validateForSave().error!!.contains("Check the attendance"))
        assertTrue(listOf(base.copy(attendance = "abc")).validateForSave().error!!.contains("Check the attendance"))
        assertTrue(
            listOf(base.copy(attendance = "50", skipped = true)).validateForSave().error!!
                .contains("cannot be both held and skipped"),
        )
        assertTrue(
            listOf(base.copy(skipped = true, skipReason = "x".repeat(201))).validateForSave().error!!
                .contains("too long"),
        )
    }

    @Test
    fun anAutomaticallySkippedMeetingStartsUnskippedSoOnlyAManualSkipIsSent() {
        val automatic = meeting(automaticSkip = true).toEditable()
        assertFalse(automatic.skipped)
        assertFalse(listOf(automatic).hasChanges())
        // A headcount overrides an automatic skip.
        val overridden = listOf(automatic.copy(attendance = "40")).validateForSave()
        assertEquals(40, overridden.inputs.single().attendance)
    }

    @Test
    fun meetingsAreNamedByKind() {
        assertEquals("Midweek meeting", attendanceMeetingTitle(meeting()))
        assertEquals("Weekend meeting", attendanceMeetingTitle(meeting(kind = "weekend")))
    }

    private fun counted(
        attendance: Int? = null,
        inPerson: Int? = null,
        online: Int? = null,
        onlineExpected: Boolean = true,
    ) = meeting(attendance = attendance)
        .copy(inPersonAttendance = inPerson, onlineAttendance = online, onlineExpected = onlineExpected)
        .toEditable(split = true)

    @Test
    fun theTotalIsTheSumOfBothCounts() {
        assertEquals(80, counted(80, 71, 9).counts().attendance)
        assertEquals(71, counted(80, 71, 9).copy(online = "").counts().attendance)
        assertEquals(9, counted().copy(online = "9").counts().attendance)
        assertNull(counted(80, 71, 9).copy(inPerson = "", online = "").counts().attendance)
        assertTrue(
            listOf(counted().copy(inPerson = "9000", online = "1000")).validateForSave().error!!
                .contains("cannot be more than 9999"),
        )
    }

    @Test
    fun aBoxKeepsAtMostFourDigitsWithoutZerosInFront() {
        assertEquals(listOf("98", "0", "7", "", "9999"), listOf("098", "0", "07", "x", "99991").map(::attendanceDigits))
    }

    @Test
    fun anOldTotalStaysUntilACountReplacesIt() {
        val old = counted(attendance = 96)
        assertEquals(96, old.counts().attendance)
        assertEquals(8, old.copy(inPerson = "8").counts().attendance)
        // A digit typed and taken back leaves everything as it was.
        assertFalse(listOf(old.copy(inPerson = "8").copy(inPerson = "")).hasChanges())
        assertNull(old.withSkipped(true).counts().attendance)
    }

    @Test
    fun onlineIsMissedOnlyWherePeopleAreCountedOnlineAndInPersonAlways() {
        assertEquals("Online not entered yet", counted(68, 68).missingCount())
        assertNull(counted(68, 68).copy(online = "0").missingCount())
        assertNull(counted(68, 68, onlineExpected = false).missingCount())
        assertEquals("In person not entered yet", counted().copy(online = "9").missingCount())
        // An Online 0 on its own makes a total of 0: it is not a full count, wherever it is.
        assertEquals("In person not entered yet", counted(onlineExpected = false).copy(online = "0").missingCount())
        assertEquals("In person not entered yet", counted(onlineExpected = false).copy(online = "9").missingCount())
        assertNull(counted(68, 68, onlineExpected = false).copy(online = "0").missingCount())
        // Nothing entered yet, a total only, and a plugin with one count.
        assertNull(counted().missingCount())
        assertNull(counted(attendance = 96).missingCount())
        assertNull(meeting(attendance = 96).toEditable().missingCount())
    }

    @Test
    fun takingBackNoMeetingHeldGivesTheCountsBack() {
        val card = counted(80, 71, 9)
        val skipped = card.withSkipped(true)
        assertEquals(listOf("", ""), listOf(skipped.inPerson, skipped.online))
        assertTrue(listOf(skipped).hasChanges())
        assertEquals(card, skipped.copy(skipReason = "Typed by mistake").withSkipped(false))

        val stored = meeting(manualSkip = true, skipReason = "Hall maintenance").toEditable(split = true)
        assertFalse(listOf(stored.withSkipped(false).withSkipped(true)).hasChanges())
        assertTrue(listOf(stored.withSkipped(false)).hasChanges())
    }

    @Test
    fun whatWasTypedStaysOnACardWordPressHasNotChanged() {
        val october = meeting(week = "2030-10-28", date = "2030-10-31")
        val november = meeting(kind = "weekend", week = "2030-10-28", date = "2030-11-03")
        val typed = listOf(october.toEditable(true).copy(inPerson = "60"), november.toEditable(true).copy(inPerson = "90"))

        // October was saved; the refusal of November keeps what was typed for it.
        val saved = october.copy(attendance = 60, inPersonAttendance = 60)
        val shown = listOf(saved, november).toEditable(split = true, typed = typed)
        assertEquals(saved.toEditable(true), shown[0])
        assertEquals("90", shown[1].inPerson)

        // Nothing is kept of a card that says what WordPress has: typed back, or its tick taken back.
        val card = november.toEditable(true)
        val kept = emptyList<EditableMeeting>().withTyped(card.copy(inPerson = "9")).withTyped(card.copy(inPerson = "90"))
        assertEquals(listOf(card.copy(inPerson = "90")), kept)
        assertEquals(emptyList<EditableMeeting>(), kept.withTyped(card))
        // One that only looks the same still holds the counts from before the tick.
        val notHeld = november.copy(manualSkip = true).toEditable(true)
        val ticked = notHeld.withSkipped(false).copy(inPerson = "90").withSkipped(true)
        assertFalse(listOf(ticked).hasChanges())
        assertEquals("90", kept.withTyped(ticked).single().withSkipped(false).inPerson)

        // Read again after somebody else entered it: what WordPress has now.
        val changed = november.copy(attendance = 95, inPersonAttendance = 95)
        assertEquals("95", listOf(saved, changed).toEditable(true, shown)[1].inPerson)
    }
}

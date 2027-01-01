package za.org.congregationassistant.ui.screens

import java.io.File
import java.time.LocalDate
import org.junit.Assert.assertEquals
import org.junit.Assert.assertFalse
import org.junit.Assert.assertNotNull
import org.junit.Assert.assertNull
import org.junit.Assert.assertTrue
import org.junit.Test
import za.org.congregationassistant.data.AwayDates

class SecureDatePickerFieldTest {
    private fun day(text: String) = LocalDate.parse(text)

    private fun window(earliest: LocalDate, latest: LocalDate, selectable: (LocalDate) -> Boolean = { true }): (LocalDate) -> Boolean =
        { !it.isBefore(earliest) && !it.isAfter(latest) && selectable(it) }

    private fun source(name: String) =
        File(System.getProperty("user.dir"), "src/main/java/za/org/congregationassistant/ui/screens/$name").readText()

    @Test
    fun `an away day moved out of the window stays selected and OK keeps it, so Save can refuse it`() {
        // At most 14 days: first day 25 Dec, last day 7 Jan, then the first day moved to 21 Dec.
        val dates = AwayDates(
            today = "2026-12-20",
            periods = emptyList(),
            canAdd = true,
            maxLengthDays = 14,
            latestStart = "2028-12-20",
            noteMaxLength = 200,
        )
        val start = day("2026-12-21")
        val latest = start.plusDays((dates.maxLengthDays - 1).toLong())
        val allowed = window(start, latest)
        val opening = datePickerOpening(
            date = day("2027-01-07"),
            earliest = start,
            latest = latest,
            initial = null,
            defaultSelected = start,
            outOfWindow = OutOfWindowDate.Kept,
            allowed = allowed,
        )
        // The calendar opens on 7 January with it selected, and OK keeps it, never 21 December.
        assertEquals(DatePickerOpening(selected = day("2027-01-07"), shownMonth = day("2027-01-07")), opening)
        assertTrue(datePickerCanConfirm(opening.selected, OutOfWindowDate.Kept, allowed))
        // Save then says the days are too many instead of saving a one-day absence.
        assertNotNull(awayDateFormProblem(start, opening.selected, "both", "", dates))

        // No day chosen yet: the window's first day is selected and opened on, as before.
        val empty = datePickerOpening(null, start, latest, null, start, OutOfWindowDate.Kept, allowed)
        assertEquals(DatePickerOpening(selected = start, shownMonth = start), empty)
        assertTrue(datePickerCanConfirm(empty.selected, OutOfWindowDate.Kept, allowed))
        // A day inside the window is selected and opened on.
        assertEquals(
            DatePickerOpening(selected = day("2026-12-28"), shownMonth = day("2026-12-28")),
            datePickerOpening(day("2026-12-28"), start, latest, null, start, OutOfWindowDate.Kept, allowed),
        )
    }

    @Test
    fun `a meeting date that aged out of the window is not selected and OK waits for a tapped day`() {
        val earliest = day("2026-12-20")
        val latest = day("2027-03-31")
        val sundaysOnly: (LocalDate) -> Boolean = { it.dayOfWeek.value == 7 }
        val allowed = window(earliest, latest, sundaysOnly)
        // Aged out: nothing selected, and the calendar opens on the window's nearest month.
        val aged = datePickerOpening(day("2026-11-29"), earliest, latest, null, null, OutOfWindowDate.Unselected, allowed)
        assertEquals(DatePickerOpening(selected = null, shownMonth = earliest), aged)
        assertFalse(datePickerCanConfirm(aged.selected, OutOfWindowDate.Unselected, allowed))
        assertEquals(
            DatePickerOpening(selected = null, shownMonth = latest),
            datePickerOpening(day("2027-05-02"), earliest, latest, null, null, OutOfWindowDate.Unselected, allowed),
        )
        // In the window but not a day that can be picked: shown, not selected.
        assertEquals(
            DatePickerOpening(selected = null, shownMonth = day("2027-01-05")),
            datePickerOpening(day("2027-01-05"), earliest, latest, null, null, OutOfWindowDate.Unselected, allowed),
        )
        // A day that can be picked again is selected.
        assertEquals(
            DatePickerOpening(selected = day("2027-01-03"), shownMonth = day("2027-01-03")),
            datePickerOpening(day("2027-01-03"), earliest, latest, null, null, OutOfWindowDate.Unselected, allowed),
        )
        // None chosen: it opens on the initial month, kept inside the window, with nothing selected.
        assertEquals(
            DatePickerOpening(selected = null, shownMonth = day("2027-02-01")),
            datePickerOpening(null, earliest, latest, day("2027-02-01"), null, OutOfWindowDate.Unselected, allowed),
        )
        assertEquals(
            DatePickerOpening(selected = null, shownMonth = earliest),
            datePickerOpening(null, earliest, latest, day("2026-01-01"), null, OutOfWindowDate.Unselected, allowed),
        )
        assertTrue(datePickerCanConfirm(day("2027-01-03"), OutOfWindowDate.Unselected, allowed))
    }

    @Test
    fun `a pioneer day that can no longer be entered stays selected with OK off until another is tapped`() {
        val first = day("2026-09-01")
        val last = day("2026-12-20")
        // An auxiliary pioneer approved for December only, after November's approval was withdrawn.
        val allowed = window(first, last) { it.monthValue == 12 }
        val opening = datePickerOpening(day("2026-11-15"), first, last, null, last, OutOfWindowDate.SelectedNotConfirmable, allowed)
        assertEquals(DatePickerOpening(selected = day("2026-11-15"), shownMonth = day("2026-11-15")), opening)
        assertFalse(datePickerCanConfirm(opening.selected, OutOfWindowDate.SelectedNotConfirmable, allowed))
        assertTrue(datePickerCanConfirm(day("2026-12-03"), OutOfWindowDate.SelectedNotConfirmable, allowed))
        assertFalse(datePickerCanConfirm(null, OutOfWindowDate.SelectedNotConfirmable, allowed))
        // None chosen: the last day hours can be entered for.
        assertEquals(
            DatePickerOpening(selected = last, shownMonth = last),
            datePickerOpening(null, first, last, null, last, OutOfWindowDate.SelectedNotConfirmable, allowed),
        )
    }

    @Test
    fun `each date field keeps the rule it had before the fields were shared`() {
        val away = source("AwayDatesDialog.kt").substringAfter("private fun AwayDateForm(")
        assertEquals(2, Regex("""SecureDatePickerField\(""").findAll(away).count())
        assertEquals(2, Regex("""outOfWindow = OutOfWindowDate\.Kept,""").findAll(away).count())
        assertEquals(2, Regex("""defaultSelected = (today|earliestEnd),""").findAll(away).count())

        val pioneer = source("PioneerHoursDialog.kt").substringAfter("private fun PioneerEntryDialog(")
            .substringBefore("internal data class PioneerDayFields(")
        val pioneerField = pioneer.substringAfter("SecureDatePickerField(").substringBefore("onPick = { picked ->")
        assertTrue(pioneerField.contains("defaultSelected = range.endInclusive,"))
        assertTrue(pioneerField.contains("outOfWindow = OutOfWindowDate.SelectedNotConfirmable,"))

        val meeting = source("FieldServiceMeetingDialogs.kt").substringAfter("internal fun MeetingDateField(")
            .substringBefore("/** The hour and minute the time dialog opens on")
        assertTrue(meeting.contains("defaultSelected = null,"))
        assertFalse(meeting.contains("outOfWindow ="))

        // The field's default is the meeting rule.
        val field = source("SecureDialogWindow.kt").substringAfter("internal fun SecureDatePickerField(")
            .substringBefore(") {")
        assertTrue(field.contains("outOfWindow: OutOfWindowDate = OutOfWindowDate.Unselected,"))
        assertTrue(field.contains("onClear: (() -> Unit)? = null,"))
        assertNull(Regex("""defaultSelected: LocalDate\? = (?!null)""").find(field))
    }

    @Test
    fun `emergency invite expiry bounds start at today and allow clearing optional expiry`() {
        val today = day("2030-01-15")
        val bounds = emergencyInviteExpiryBounds(today)
        assertEquals(today, bounds.start)
        assertEquals(day("2035-01-15"), bounds.endInclusive)

        val allowed = window(bounds.start, bounds.endInclusive)
        assertFalse(allowed(today.minusDays(1)))
        assertTrue(allowed(today))
        assertTrue(allowed(bounds.endInclusive))
        assertFalse(allowed(bounds.endInclusive.plusDays(1)))

        val opening = datePickerOpening(
            date = null,
            earliest = bounds.start,
            latest = bounds.endInclusive,
            initial = bounds.start,
            defaultSelected = null,
            outOfWindow = OutOfWindowDate.Unselected,
            allowed = allowed,
        )
        assertEquals(DatePickerOpening(selected = null, shownMonth = today), opening)
    }

    @Test
    fun `territory and emergency dialogs use SecureDatePickerField without manual YYYY-MM-DD inputs`() {
        val shell = source("TerritoryDialogShell.kt")
        assertFalse(shell.contains("TerritoryIsoDateField"))
        assertFalse(shell.contains("filterIsoDateInput"))

        val servant = source("TerritoryServantDialogs.kt")
        assertEquals(3, Regex("""SecureDatePickerField\(""").findAll(servant).count())
        assertFalse(servant.contains("TerritoryIsoDateField"))
        assertFalse(servant.contains("(YYYY-MM-DD)"))

        val territories = source("TerritoriesScreen.kt")
        assertEquals(2, Regex("""SecureDatePickerField\(""").findAll(territories).count())
        assertFalse(territories.contains("TerritoryIsoDateField"))
        assertFalse(territories.contains("(YYYY-MM-DD)"))
        assertFalse(territories.contains("as YYYY-MM-DD"))

        val emergency = source("EmergencyManagementDialogs.kt")
        assertEquals(1, Regex("""SecureDatePickerField\(""").findAll(emergency).count())
        assertFalse(emergency.contains("(YYYY-MM-DD)"))
        assertTrue(emergency.contains("""placeholder = "No expiry date""""))
        assertTrue(emergency.contains("onClear = { inviteExpires = \"\" }"))
    }
}

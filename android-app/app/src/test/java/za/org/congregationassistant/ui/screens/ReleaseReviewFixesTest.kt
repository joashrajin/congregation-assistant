package za.org.congregationassistant.ui.screens

import java.io.IOException
import java.time.LocalDate
import java.time.LocalTime
import java.time.ZoneId
import java.time.ZoneOffset
import org.junit.Assert.assertEquals
import org.junit.Assert.assertFalse
import org.junit.Assert.assertNull
import org.junit.Assert.assertTrue
import org.junit.Test
import za.org.congregationassistant.data.ApiException
import za.org.congregationassistant.data.CongregationMessage
import za.org.congregationassistant.data.EmergencyAddress
import za.org.congregationassistant.data.MeetingWeek
import za.org.congregationassistant.data.PublisherEmergencyPayload
import za.org.congregationassistant.data.ScheduleTerminology
import za.org.congregationassistant.data.SelfEmergencyInfo
import za.org.congregationassistant.data.SelfEmergencyInfoOutdatedException
import za.org.congregationassistant.notifications.congregationMessageSummaryMessages
import za.org.congregationassistant.ui.AppTab
import za.org.congregationassistant.ui.SELF_EMERGENCY_NOT_PRIMARY_MESSAGE
import za.org.congregationassistant.ui.SelfEmergencyUiState
import za.org.congregationassistant.ui.selfEmergencyAfterLoad
import za.org.congregationassistant.ui.selfEmergencySaveFailure
import za.org.congregationassistant.ui.availableTabs
import za.org.congregationassistant.ui.canViewEmergency
import za.org.congregationassistant.ui.canViewOwnHouseholdEmergency

class ReleaseReviewFixesTest {
    private val readable: (Throwable) -> String = { (it as? ApiException)?.message ?: "Could not reach the server." }

    // Attendance graph taps

    @Test
    fun `a tap on a monthly graph picks the nearest month with both meetings`() {
        val chart = AttendanceChart(
            midweek = listOf(AttendanceChartPoint(0f, 80), AttendanceChartPoint(0.5f, 82), AttendanceChartPoint(1f, null)),
            weekend = listOf(AttendanceChartPoint(0f, 95), AttendanceChartPoint(0.5f, 99), AttendanceChartPoint(1f, 101)),
            xLabels = listOf(AttendanceAxisLabel(0f, "Sep"), AttendanceAxisLabel(0.5f, "Oct"), AttendanceAxisLabel(1f, "Nov")),
            description = "",
        )
        val picked = selectAttendancePoint(chart, 0.6f)
        assertEquals(AttendanceChartSelection(0.5f, "Oct", 82, 99), picked)
        assertEquals(AttendanceChartSelection(1f, "Nov", null, 101), selectAttendancePoint(chart, 0.95f))
    }

    @Test
    fun `a tap on a meeting-by-meeting graph picks the nearest recorded meeting and its month`() {
        val chart = AttendanceChart(
            midweek = listOf(AttendanceChartPoint(0.1f, 70), AttendanceChartPoint(0.6f, null)),
            weekend = listOf(AttendanceChartPoint(0.3f, 90), AttendanceChartPoint(0.8f, 92)),
            // Three months over four meetings: not one point per month.
            xLabels = listOf(AttendanceAxisLabel(0f, "Oct"), AttendanceAxisLabel(0.5f, "Nov"), AttendanceAxisLabel(0.9f, "Dec")),
            description = "",
        )
        // 0.6 has no midweek count, so the nearest recorded point is the weekend at 0.8.
        assertEquals(AttendanceChartSelection(0.8f, "Nov", null, 92), selectAttendancePoint(chart, 0.62f))
        assertEquals(AttendanceChartSelection(0.1f, "Oct", 70, null), selectAttendancePoint(chart, 0f))
        assertNull(selectAttendancePoint(chart.copy(midweek = emptyList(), weekend = emptyList(), xLabels = emptyList()), 0.5f))
    }

    // Hours steppers

    @Test
    fun `hour steps keep minutes, never go below zero, and read a blank field as zero`() {
        assertEquals("3.5", stepHoursValue("2.5", 1))
        assertEquals("1.25", stepHoursValue("2.25", -1))
        assertEquals("0", stepHoursValue("0.5", -1))
        assertEquals("1", stepHoursValue("", 1))
        assertEquals("1", stepHoursValue("not a number", 1))
        assertEquals("10", stepHoursValue("9.0", 1))
    }

    // Add to calendar

    @Test
    fun `without a known time an assignment is an all-day event on its own date`() {
        val date = LocalDate.of(2026, 11, 29)
        val spec = calendarEventSpec("Watchtower reader", date, "  Weekend meeting ")
        assertTrue(spec.allDay)
        assertEquals(date.atStartOfDay(ZoneOffset.UTC).toInstant().toEpochMilli(), spec.beginMillis)
        assertEquals(date.plusDays(1).atStartOfDay(ZoneOffset.UTC).toInstant().toEpochMilli(), spec.endMillis)
        assertEquals("Weekend meeting", spec.location)
        assertEquals("Watchtower reader", spec.title)
        assertNull(calendarEventSpec("Reader", date, "  ").location)
    }

    @Test
    fun `a known start time gives a timed event in the phone's zone`() {
        val zone = ZoneId.of("Africa/Johannesburg")
        val date = LocalDate.of(2026, 11, 26)
        val spec = calendarEventSpec("Bible reading", date, null, LocalTime.of(19, 0), durationMinutes = 105, zone = zone)
        assertFalse(spec.allDay)
        assertEquals(date.atTime(19, 0).atZone(zone).toInstant().toEpochMilli(), spec.beginMillis)
        assertEquals(105L * 60_000L, spec.endMillis - spec.beginMillis)
    }

    @Test
    fun `a support role goes in the calendar on its own meeting's day, and not in a cancelled week`() {
        val terms = ScheduleTerminology()
        val week = MeetingWeek(
            id = "week-1",
            weekDate = "2026-11-23",
            bibleReading = "",
            meetingDate = "2026-11-26",
            sundayDate = "2026-11-29",
            cancelled = false,
            rowVersion = "1",
            parts = emptyList(),
            supportAssignments = emptyList(),
        )
        assertEquals(listOf(CalendarDate(LocalDate.of(2026, 11, 29))), supportCalendarDates(week, listOf("weekend"), terms))
        assertEquals(listOf(CalendarDate(LocalDate.of(2026, 11, 26))), supportCalendarDates(week, listOf("midweek"), terms))
        assertEquals(
            listOf(
                CalendarDate(LocalDate.of(2026, 11, 26), terms.midweekMeetingLabel),
                CalendarDate(LocalDate.of(2026, 11, 29), terms.weekendMeetingLabel),
            ),
            supportCalendarDates(week, listOf("midweek", "weekend"), terms),
        )
        assertEquals(emptyList<CalendarDate>(), supportCalendarDates(week.copy(cancelled = true), listOf("weekend"), terms))
        // With only the midweek meeting cancelled the weekend is the one day left.
        assertEquals(
            listOf(CalendarDate(LocalDate.of(2026, 11, 29))),
            supportCalendarDates(week.copy(cancelledMeeting = "midweek"), listOf("midweek", "weekend"), terms),
        )
    }

    // Message summary notification

    private fun message(id: String, mine: Boolean = false) = CongregationMessage(
        id = id,
        body = "Body $id",
        authorName = "Author $id",
        createdAt = "2026-11-27 08:00:00",
        expiresAt = "2026-11-28 08:00:00",
        mine = mine,
    )

    @Test
    fun `the summary lists what was just posted and is still up, never a withdrawn or own message`() {
        val showing = listOf(message("a"), message("b"), message("c"), message("own", mine = true))
        val summarised = congregationMessageSummaryMessages(
            showing = showing,
            // Android's list, read right after notify()/cancel(), still has the cancelled one and lacks the new one.
            alreadyActive = setOf("a", "withdrawn", "c", "own"),
            posted = setOf("b"),
            cancelled = setOf("withdrawn", "c"),
        )
        assertEquals(listOf("a", "b"), summarised.map(CongregationMessage::id))
        // A withdrawn message is no longer showing, so it can't be listed even if Android still has it up.
        assertTrue(summarised.none { it.authorName == "Author withdrawn" })
        assertEquals(
            emptyList<CongregationMessage>(),
            congregationMessageSummaryMessages(showing, emptySet(), emptySet(), emptySet()),
        )
    }

    // The family's own emergency info

    @Test
    fun `the family's card says loading, update needed, retry, no family, not primary or editable`() {
        assertEquals(SelfEmergencyCardKind.LOADING, selfEmergencyCardKind(SelfEmergencyUiState()))
        assertEquals(
            SelfEmergencyCardKind.NEEDS_UPDATE,
            selfEmergencyCardKind(SelfEmergencyUiState(loading = false, needsUpdate = true)),
        )
        assertEquals(
            SelfEmergencyCardKind.LOAD_FAILED,
            selfEmergencyCardKind(SelfEmergencyUiState(loading = false, loadError = "Offline")),
        )
        assertEquals(
            SelfEmergencyCardKind.NO_FAMILY,
            selfEmergencyCardKind(SelfEmergencyUiState(info = SelfEmergencyInfo(), loading = false)),
        )
        val notPrimary = SelfEmergencyUiState(info = SelfEmergencyInfo(hasFamily = true, hasRecord = true), loading = false)
        assertEquals(SelfEmergencyCardKind.NOT_PRIMARY, selfEmergencyCardKind(notPrimary))
        assertFalse(notPrimary.canEdit)
        assertTrue(selfEmergencyNotPrimaryText(true).startsWith(SELF_EMERGENCY_NOT_PRIMARY_MESSAGE))
        assertTrue(selfEmergencyNotPrimaryText(false).contains("Your family has no record"))
        val editable = SelfEmergencyUiState(info = SelfEmergencyInfo(hasFamily = true, canEdit = true), loading = false)
        assertEquals(SelfEmergencyCardKind.EDITABLE, selfEmergencyCardKind(editable))
        assertTrue(editable.canEdit)
        // Never while a read is still running.
        assertFalse(editable.copy(loading = true).canEdit)
    }

    @Test
    fun `an older plugin is an update note, not an error, and a failed read keeps what was shown`() {
        val shown = SelfEmergencyUiState(info = SelfEmergencyInfo(hasFamily = true, canEdit = true), loading = true)
        val missingRoute = selfEmergencyAfterLoad(
            shown,
            Result.failure(ApiException(404, "rest_no_route", "No route")),
            readable,
        )
        assertTrue(missingRoute.needsUpdate)
        assertNull(missingRoute.loadError)
        assertNull(missingRoute.info)
        assertFalse(missingRoute.canEdit)
        assertTrue(selfEmergencyAfterLoad(shown, Result.failure(SelfEmergencyInfoOutdatedException()), readable).needsUpdate)

        val offline = selfEmergencyAfterLoad(shown, Result.failure(IOException("down")), readable)
        assertFalse(offline.needsUpdate)
        assertEquals("Could not reach the server.", offline.loadError)
        assertEquals(shown.info, offline.info)
        assertNull(offline.saveError)
    }

    @Test
    fun `a refused save shows the server's message and reads the record again when it moved on`() {
        listOf("stale_row", "emergency_not_primary", "emergency_no_family", "emergency_record_missing").forEach { code ->
            val (message, reload) = selfEmergencySaveFailure(ApiException(409, code, "Server says $code"), readable)
            assertEquals("Server says $code", message)
            assertTrue(reload)
        }
        val (offline, reload) = selfEmergencySaveFailure(IOException("down"), readable)
        assertEquals("Could not reach the server.", offline)
        assertFalse(reload)
    }

    @Test
    fun `a publisher's own emergency info is in More, not a tab`() {
        val publisher = listOf("schedule:read", "assignments:self")
        assertTrue(canViewOwnHouseholdEmergency(publisher))
        assertFalse(canViewEmergency(publisher))
        assertEquals(
            listOf(AppTab.ASSIGNMENTS, AppTab.SCHEDULE, AppTab.FIELD_SERVICE, AppTab.SETTINGS),
            availableTabs(publisher),
        )
        // An overseer keeps the Emergency tab as before, and opens their own family's from More too.
        val overseer = listOf("schedule:read", "assignments:self", "emergency:read")
        assertTrue(AppTab.EMERGENCY in availableTabs(overseer))
        assertTrue(canViewOwnHouseholdEmergency(overseer))
        assertFalse(canViewOwnHouseholdEmergency(listOf("emergency:read")))
    }

    @Test
    fun `the editor keeps the fields it does not show and clears blanks`() {
        val existing = PublisherEmergencyPayload(
            contactName = "Ruth",
            currentAddress = EmergencyAddress(line1 = "1 Main", line2 = "Flat 2", unit = "2", latitude = -26.0, longitude = 28.0),
            emergencyAddress = EmergencyAddress(line1 = "5 Oak", suburb = "Northcliff", province = "Gauteng", postalCode = "2195"),
        )
        val draft = SelfEmergencyDraft.from(existing).copy(contactName = " Ruth Moyo ", addressCity = "Dalton", emergencyAddressLine1 = "  ")
        val payload = draft.toPayload(existing)
        assertEquals("Ruth Moyo", payload.contactName)
        assertEquals("Flat 2", payload.currentAddress?.line2)
        assertEquals("2", payload.currentAddress?.unit)
        assertEquals(-26.0, requireNotNull(payload.currentAddress?.latitude), 0.0)
        assertEquals("Dalton", payload.currentAddress.city)
        assertNull(payload.emergencyAddress?.line1)
        assertEquals("Northcliff", payload.emergencyAddress?.suburb)
        assertEquals("2195", payload.emergencyAddress?.postalCode)
        assertEquals(draft, SelfEmergencyDraft.fromFields(draft.fields()))
        assertEquals(SelfEmergencyDraft.FIELD_COUNT, draft.fields().size)
    }
}

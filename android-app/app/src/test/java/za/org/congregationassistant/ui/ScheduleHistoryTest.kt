package za.org.congregationassistant.ui

import org.junit.Assert.assertEquals
import org.junit.Assert.assertFalse
import org.junit.Assert.assertNull
import org.junit.Assert.assertTrue
import org.junit.Test
import za.org.congregationassistant.data.ApiException
import za.org.congregationassistant.data.MeetingWeek
import za.org.congregationassistant.data.Schedule
import za.org.congregationassistant.data.ScheduleHistoryKind
import java.time.LocalDate
import java.time.ZoneId

class ScheduleHistoryTest {
    @Test
    fun `a week spanning two months offers each month's support and service history`() {
        val targets = scheduleHistoryTargets(
            schedule = schedule(week("week-a", meetingDate = "2026-09-30")),
            selectedWeekStart = LocalDate.parse("2026-10-01"),
            scopes = listOf("schedule:swap", "support-roster:swap", "service-schedule:swap"),
        )

        assertEquals(
            listOf(
                ScheduleHistoryKind.MEETING_WEEK,
                ScheduleHistoryKind.SUPPORT_MONTH,
                ScheduleHistoryKind.SUPPORT_MONTH,
                ScheduleHistoryKind.SERVICE_MONTH,
                ScheduleHistoryKind.SERVICE_MONTH,
            ),
            targets.map { it.kind },
        )
        assertEquals("week-a", targets[0].weekId)
        assertEquals(listOf(9 to 2026, 10 to 2026), targets.filter { it.kind == ScheduleHistoryKind.SUPPORT_MONTH }.map { it.month to it.year })
    }

    @Test
    fun `only histories the device may change are offered`() {
        val targets = scheduleHistoryTargets(
            schedule = schedule(week("week-a", meetingDate = "2026-10-07")),
            selectedWeekStart = LocalDate.parse("2026-10-05"),
            scopes = listOf("service-schedule:swap", "public-talks:swap"),
        )

        assertEquals(listOf(ScheduleHistoryKind.SERVICE_MONTH), targets.map { it.kind })
        assertEquals(10 to 2026, targets.single().month to targets.single().year)
    }

    @Test
    fun `a week without a midweek meeting offers no meeting history`() {
        val targets = scheduleHistoryTargets(
            schedule = schedule(week("week-a", meetingDate = "2026-10-14")),
            selectedWeekStart = LocalDate.parse("2026-10-05"),
            scopes = listOf("schedule:swap"),
        )

        assertEquals(emptyList<ScheduleHistoryTarget>(), targets)
    }

    @Test
    fun `labels match the WordPress history dialogs`() {
        assertEquals(
            "Before an assignment was changed",
            scheduleRevisionLabel(ScheduleHistoryKind.MEETING_WEEK, "before_reassign"),
        )
        assertEquals(
            "Before a service assignment was added",
            scheduleRevisionLabel(ScheduleHistoryKind.SERVICE_MONTH, "before_create"),
        )
        assertEquals(
            "Before Auto-fill was reset",
            scheduleRevisionLabel(ScheduleHistoryKind.SUPPORT_MONTH, "before_reset_auto_fill"),
        )
        assertEquals("Saved version", scheduleRevisionLabel(ScheduleHistoryKind.MEETING_WEEK, "something_new"))
    }

    @Test
    fun `revision times are converted from WordPress UTC to the phone's zone`() {
        assertEquals(
            "8 Oct 2026, 18:30",
            scheduleRevisionTime("2026-10-08 16:30:00", ZoneId.of("Africa/Johannesburg")),
        )
        assertEquals("garbled", scheduleRevisionTime("garbled", ZoneId.of("UTC")))
    }

    @Test
    fun `only WordPress's missing-route 404 means the plugin needs updating`() {
        assertTrue(ApiException(404, "rest_no_route", "No route").isMissingRoute())
        assertFalse(ApiException(404, "not_found", "Week assignment version not found.").isMissingRoute())
        assertFalse(ApiException(409, "stale_schedule_week", "Changed").isMissingRoute())
    }

    @Test
    fun `an undo into a classroom no longer used says what WordPress says to do`() {
        val words = "This version can’t be restored: it has people in Auxiliary classroom 1, which is no longer used."
        val refusal = ApiException(409, "clm_revision_classroom_closed", words)
        assertNull(scheduleUndoFailureMessage(refusal))
        assertEquals(words, refusal.userMessage)

        // A month archived since is not one that somebody changed.
        listOf("clm_schedule_month_archived", "clm_service_schedule_month_archived", "clm_support_month_archived").forEach { code ->
            assertNull(code, scheduleUndoFailureMessage(ApiException(409, code, "Archived")))
        }

        assertEquals(SCHEDULE_UNDO_STALE_MESSAGE, scheduleUndoFailureMessage(ApiException(409, "clm_stale_schedule_week", "Changed")))
        assertEquals(SCHEDULE_UNDO_UPDATE_MESSAGE, scheduleUndoFailureMessage(ApiException(404, "rest_no_route", "No route")))
        assertNull(scheduleUndoFailureMessage(ApiException(404, "clm_not_found", "Week assignment version not found.")))
    }

    private fun schedule(vararg weeks: MeetingWeek) = Schedule(
        from = "2026-09-01",
        to = "2026-12-31",
        weeks = weeks.toList(),
        serviceAssignments = emptyList(),
        publicTalks = emptyList(),
        contractVersion = 2,
    )

    private fun week(id: String, meetingDate: String) = MeetingWeek(
        id = id,
        weekDate = meetingDate,
        bibleReading = "",
        meetingDate = meetingDate,
        sundayDate = meetingDate,
        cancelled = false,
        rowVersion = "row-$id",
        parts = emptyList(),
        supportAssignments = emptyList(),
    )
}

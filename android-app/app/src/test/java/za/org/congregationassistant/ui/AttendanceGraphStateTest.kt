package za.org.congregationassistant.ui

import java.time.YearMonth
import org.junit.Assert.assertEquals
import org.junit.Assert.assertFalse
import org.junit.Assert.assertNull
import org.junit.Assert.assertTrue
import org.junit.Test
import za.org.congregationassistant.data.AttendanceKindTotals
import za.org.congregationassistant.data.AttendanceMonth
import za.org.congregationassistant.data.AttendanceServiceYear
import za.org.congregationassistant.data.AttendanceSummaryMonth
import za.org.congregationassistant.data.DeviceMode
import za.org.congregationassistant.data.DeviceProfile
import za.org.congregationassistant.data.ParticipantIdentity
import za.org.congregationassistant.data.RecentAttendance

class AttendanceGraphStateTest {
    private val withGraphs = mapOf(YearMonth.of(2026, 11) to AttendanceMonth(11, 2026, emptyList(), graphs = true))

    private fun state(
        mode: DeviceMode = DeviceMode.ADMIN,
        scopes: List<String> = listOf(ATTENDANCE_READ_SCOPE),
        months: Map<YearMonth, AttendanceMonth> = withGraphs,
    ) = AppUiState(session = AppSession("device-1", mode, scopes), attendanceMonths = months)

    @Test
    fun `phones that may read attendance, on a plugin with the graphs, offer them`() {
        assertTrue(state().canShowAttendanceGraph())
        // A participant phone never gets them from a stale/forged scope alone without WordPress profile consent.
        assertFalse(state(mode = DeviceMode.PARTICIPANT).canShowAttendanceGraph())
        // An active elder's participant phone does get them when WordPress /me sets canViewAttendance.
        val elderParticipant = state(mode = DeviceMode.PARTICIPANT, scopes = listOf(SCHEDULE_READ_SCOPE)).copy(
            profile = DeviceProfile(
                deviceId = "device-1",
                mode = DeviceMode.PARTICIPANT,
                scopes = listOf(SCHEDULE_READ_SCOPE),
                participant = ParticipantIdentity("p-elder", "Elder Example"),
                accessExpiresAt = "2030-01-01 00:00:00",
                refreshExpiresAt = "2030-01-01 00:00:00",
                canViewAttendance = true,
                canEditAttendance = true,
            ),
        )
        assertTrue(elderParticipant.canShowAttendanceGraph())
        assertFalse(state(scopes = listOf(SCHEDULE_READ_SCOPE)).canShowAttendanceGraph())
        // An older plugin's month answers carry no flag.
        assertFalse(
            state(months = mapOf(YearMonth.of(2026, 11) to AttendanceMonth(11, 2026, emptyList()))).canShowAttendanceGraph(),
        )
        // Nothing loaded yet: Attendance's week loads first and brings the flag.
        assertFalse(state(months = emptyMap()).canShowAttendanceGraph())
        // The profile's narrower scopes win over the pairing's.
        val narrowed = state().copy(
            profile = DeviceProfile(
                deviceId = "device-1",
                mode = DeviceMode.ADMIN,
                scopes = listOf(SCHEDULE_READ_SCOPE),
                participant = ParticipantIdentity("p-1", "Pat Example"),
                accessExpiresAt = "2030-01-01 00:00:00",
                refreshExpiresAt = "2030-01-01 00:00:00",
            ),
        )
        assertFalse(narrowed.canShowAttendanceGraph())
    }

    @Test
    fun `each graph asks once for what it shows, and choosing 3, 6 or 12 months never asks`() {
        val empty = AttendanceGraphUiState()
        // First look: the current service year, which WordPress picks.
        assertEquals(AttendanceGraphRequest.ServiceYear(null), empty.neededRequest(reload = false))
        val loaded = empty.withServiceYear(serviceYear(2027), reload = false)
        assertEquals(2027, loaded.selectedServiceYear)
        assertEquals(2027, loaded.currentServiceYear)
        assertEquals(2027, loaded.shownServiceYear()?.serviceYear)
        assertNull(loaded.neededRequest(reload = false))
        // Another year: one request for it, then none.
        val earlier = loaded.copy(selectedServiceYear = 2025)
        assertEquals(AttendanceGraphRequest.ServiceYear(2025), earlier.neededRequest(reload = false))
        assertNull(earlier.shownServiceYear())
        val both = earlier.withServiceYear(serviceYear(2025), reload = false)
        assertEquals(setOf(2025, 2027), both.serviceYears.keys)
        assertNull(both.copy(selectedServiceYear = 2027).neededRequest(reload = false))
        // Every meeting: one request, and the range is cut on the phone.
        val everyMeeting = both.copy(view = AttendanceGraphView.EVERY_MEETING)
        assertEquals(AttendanceGraphRequest.Recent, everyMeeting.neededRequest(reload = false))
        val recentLoaded = everyMeeting.withRecent(recent(), reload = false)
        for (months in ATTENDANCE_RECENT_MONTH_CHOICES) {
            assertNull(recentLoaded.copy(recentMonths = months).neededRequest(reload = false))
        }
        // A refresh asks again for what is shown.
        assertEquals(AttendanceGraphRequest.Recent, recentLoaded.neededRequest(reload = true))
        assertEquals(
            AttendanceGraphRequest.ServiceYear(2025),
            recentLoaded.copy(view = AttendanceGraphView.MONTHLY).neededRequest(reload = true),
        )
    }

    @Test
    fun `after a refresh only the fresh answer is kept, so the rest is read again when shown`() {
        val loaded = AttendanceGraphUiState()
            .withServiceYear(serviceYear(2027), reload = false)
            .withServiceYear(serviceYear(2026), reload = false)
            .withRecent(recent(), reload = false)
            .copy(selectedServiceYear = 2026)

        val refreshedYear = loaded.withServiceYear(serviceYear(2026), reload = true)
        assertEquals(setOf(2026), refreshedYear.serviceYears.keys)
        assertNull(refreshedYear.recent)
        // The year chosen stays chosen.
        assertEquals(2026, refreshedYear.selectedServiceYear)

        val refreshedRecent = loaded.withRecent(recent(), reload = true)
        assertTrue(refreshedRecent.serviceYears.isEmpty())
        assertEquals(AttendanceGraphRequest.ServiceYear(2026), refreshedRecent.copy(view = AttendanceGraphView.MONTHLY).neededRequest(false))
    }

    @Test
    fun `saved counts make each graph ask again when shown, keeping what was chosen`() {
        val loaded = AttendanceGraphUiState()
            .withServiceYear(serviceYear(2027), reload = false)
            .withServiceYear(serviceYear(2026), reload = false)
            .withRecent(recent(), reload = false)
            .copy(selectedServiceYear = 2026, recentMonths = 3, error = "Earlier failure")
        assertNull(loaded.neededRequest(reload = false))
        assertNull(loaded.copy(view = AttendanceGraphView.EVERY_MEETING).neededRequest(reload = false))

        val saved = loaded.afterAttendanceSaved()
        assertTrue(saved.serviceYears.isEmpty())
        assertNull(saved.recent)
        assertNull(saved.error)
        assertEquals(2026, saved.selectedServiceYear)
        assertEquals(2027, saved.currentServiceYear)
        assertEquals(3, saved.recentMonths)
        assertEquals(AttendanceGraphRequest.ServiceYear(2026), saved.neededRequest(reload = false))
        assertEquals(
            AttendanceGraphRequest.Recent,
            saved.copy(view = AttendanceGraphView.EVERY_MEETING).neededRequest(reload = false),
        )
    }

    @Test
    fun `the picker offers this service year and the five before, like WordPress`() {
        assertEquals(2022..2027, attendanceServiceYearRange(2027))
        assertEquals(2000..2003, attendanceServiceYearRange(2003))
        assertEquals(2195..2200, attendanceServiceYearRange(2200))
    }

    @Test
    fun `the graph is dropped with the phone's permission to read attendance`() {
        val loaded = state().copy(
            attendanceGraphShown = true,
            attendanceGraph = AttendanceGraphUiState().withServiceYear(serviceYear(2027), reload = false),
        )
        val cleared = loaded.withoutConnectedData()
        assertFalse(cleared.attendanceGraphShown)
        assertEquals(AttendanceGraphUiState(), cleared.attendanceGraph)
    }

    private fun serviceYear(year: Int) = AttendanceServiceYear(
        serviceYear = year,
        currentServiceYear = 2027,
        months = (0 until 12).map { index ->
            AttendanceSummaryMonth(
                month = (index + 8) % 12 + 1,
                year = if (index < 4) year - 1 else year,
                midweek = AttendanceKindTotals(0, 0, null),
                weekend = AttendanceKindTotals(0, 0, null),
            )
        },
        midweekAverage = null,
        weekendAverage = null,
    )

    private fun recent() = RecentAttendance("2026-11-15", "2025-11-16", "2026-11-15", emptyList())
}

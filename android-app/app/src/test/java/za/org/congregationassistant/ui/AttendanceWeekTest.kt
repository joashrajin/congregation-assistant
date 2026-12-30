package za.org.congregationassistant.ui

import org.junit.Assert.assertEquals
import org.junit.Assert.assertFalse
import org.junit.Assert.assertNull
import org.junit.Assert.assertTrue
import org.junit.Test
import za.org.congregationassistant.data.AttendanceEntryDays
import za.org.congregationassistant.data.AttendanceMeeting
import za.org.congregationassistant.data.AttendanceMeetingInput
import za.org.congregationassistant.data.AttendanceMonth
import za.org.congregationassistant.data.DeviceMode
import za.org.congregationassistant.data.DeviceProfile
import za.org.congregationassistant.data.MemorialAttendance
import za.org.congregationassistant.data.MemorialCounts
import za.org.congregationassistant.data.MemorialOfYear
import za.org.congregationassistant.data.ParticipantIdentity
import za.org.congregationassistant.ui.screens.EditableMeeting
import za.org.congregationassistant.ui.screens.scheduleWeekStart
import za.org.congregationassistant.ui.screens.toEditable
import java.time.LocalDate
import java.time.YearMonth

class AttendanceWeekTest {
    // Thursday 30 September and Sunday 3 October 2027 share the week of Monday 27 September.
    private val week = LocalDate.parse("2027-09-27")
    private val thursday = meeting("midweek", "2027-09-27", "2027-09-30")
    private val sunday = meeting("weekend", "2027-09-27", "2027-10-03")
    private val september = AttendanceMonth(
        month = 9,
        year = 2027,
        meetings = listOf(meeting("weekend", "2027-09-20", "2027-09-26"), thursday),
    )
    private val october = AttendanceMonth(
        month = 10,
        year = 2027,
        meetings = listOf(sunday, meeting("midweek", "2027-10-04", "2027-10-07")),
    )

    @Test
    fun `only the Memorial's own week opens it, and not before that week has begun`() {
        // Plugins 0.1.323 to 0.1.326 name it in every month of the year.
        fun offered(date: String, week: String, today: String): String? {
            val held = YearMonth.from(LocalDate.parse(date))
            val months = (1..12).associate {
                val month = YearMonth.of(held.year, it)
                month to AttendanceMonth(it, held.year, emptyList(), memorial = MemorialOfYear(held.year, date.takeIf { month == held }))
            }
            val monday = scheduleWeekStart(LocalDate.parse(today))
            return attendanceWeekMemorial(months, LocalDate.parse(week), monday)?.date
        }
        // Monday 22 March 2027: hidden in December, in the week before, and ahead of time in its own week.
        assertNull(offered("2027-03-22", week = "2027-01-04", today = "2027-01-05"))
        assertNull(offered("2027-03-22", week = "2027-03-15", today = "2027-03-21"))
        assertNull(offered("2027-03-22", week = "2027-03-22", today = "2027-03-21"))
        assertEquals("2027-03-22", offered("2027-03-22", week = "2027-03-22", today = "2027-03-22"))
        // The week after shares its month and doesn't have it; going back to its week does.
        assertNull(offered("2027-03-22", week = "2027-03-29", today = "2027-03-30"))
        assertEquals("2027-03-22", offered("2027-03-22", week = "2027-03-22", today = "2027-06-10"))
        // Thursday 2 April 2026, in a week that starts in March, and a Sunday.
        assertEquals("2026-04-02", offered("2026-04-02", week = "2026-03-30", today = "2026-03-30"))
        assertEquals("2025-04-13", offered("2025-04-13", week = "2025-04-07", today = "2025-04-08"))
        assertNull(offered("2025-04-13", week = "2025-04-14", today = "2025-04-14"))
        // Newer plugins say nothing about it in other months, older ones never.
        val week = LocalDate.parse("2027-09-20")
        assertNull(attendanceWeekMemorial(mapOf(YearMonth.of(2027, 9) to september), week, week))
    }

    @Test
    fun `a change of access closes the Memorial that was open`() {
        val attendance = MemorialAttendance("2027-03-24", 2027, MemorialCounts("2027-03-22", 131, null, 2), dateFromEvent = true)
        val open = AppUiState(memorial = MemorialUiState(2027, attendance))
        assertNull(open.withAttendanceFor(administrator = false, scopes = emptyList(), profile = null).memorial)
    }

    @Test
    fun `a week reads from the month of its Monday and, when it differs, of its Sunday`() {
        assertEquals(listOf(YearMonth.of(2027, 9), YearMonth.of(2027, 10)), attendanceMonthsForWeek(week))
        assertEquals(listOf(YearMonth.of(2027, 10)), attendanceMonthsForWeek(LocalDate.parse("2027-10-04")))
    }

    @Test
    fun `a week lists its own meetings in date order once both months are loaded`() {
        assertNull(attendanceWeekMeetings(mapOf(YearMonth.of(2027, 9) to september), week))

        val meetings = attendanceWeekMeetings(
            mapOf(YearMonth.of(2027, 10) to october, YearMonth.of(2027, 9) to september),
            week,
        )
        assertEquals(listOf(thursday, sunday), meetings)
    }

    @Test
    fun `saving a week sends each meeting to the month it is dated in`() {
        val thursdayInput = AttendanceMeetingInput("midweek", "2027-09-27", 84, false, "")
        val sundayInput = AttendanceMeetingInput("weekend", "2027-09-27", 120, false, "")

        val batches = attendanceSaveBatches(listOf(thursdayInput, sundayInput), listOf(thursday, sunday))

        assertEquals(
            mapOf(
                YearMonth.of(2027, 9) to listOf(thursdayInput),
                YearMonth.of(2027, 10) to listOf(sundayInput),
            ),
            batches,
        )
        // A change for a meeting the week doesn't have is refused, not guessed.
        assertNull(
            attendanceSaveBatches(
                listOf(AttendanceMeetingInput("midweek", "2027-10-04", 1, false, "")),
                listOf(thursday, sunday),
            ),
        )
    }

    @Test
    fun `an attendant's phone opens Attendance for the days WordPress says, the latest answer's`() {
        val days = AttendanceEntryDays(LocalDate.parse("2027-09-20"), LocalDate.parse("2027-10-02"))
        val profile = DeviceProfile(
            deviceId = "device-1",
            mode = DeviceMode.PARTICIPANT,
            scopes = listOf(SCHEDULE_READ_SCOPE),
            participant = ParticipantIdentity("p-1", "Sam Sound"),
            accessExpiresAt = "2030-01-01 00:00:00",
            refreshExpiresAt = "2030-01-01 00:00:00",
            attendanceEntry = days,
        )
        val state = AppUiState(session = AppSession("device-1", DeviceMode.PARTICIPANT, listOf(SCHEDULE_READ_SCOPE)), profile = profile)

        assertTrue(state.canOpenAttendance())
        assertTrue(hasAttendanceWriteScope(state))
        assertFalse(state.canShowAttendanceGraph())
        assertTrue(AppTab.ATTENDANCE in state.tabsFor(listOf(SCHEDULE_READ_SCOPE)))
        assertEquals(days, state.attendanceEntryDays())
        // A month read after midnight brings the next day.
        val moved = days.copy(to = LocalDate.parse("2027-10-03"))
        assertEquals(
            moved,
            state.copy(attendanceMonths = mapOf(YearMonth.of(2027, 10) to october.copy(attendanceEntry = moved))).attendanceEntryDays(),
        )

        // A month from an earlier day is read again: an attendant's lacks today's meeting, an elder's perhaps the Memorial.
        val today = LocalDate.parse("2027-10-02")
        assertFalse(october.copy(attendanceEntry = days).needsAttendanceRead(today))
        assertTrue(october.copy(attendanceEntry = days).needsAttendanceRead(today.plusDays(1)))
        assertFalse(october.copy(readOn = today).needsAttendanceRead(today))
        assertTrue(october.copy(readOn = today).needsAttendanceRead(today.plusDays(1)))
        assertTrue((null as AttendanceMonth?).needsAttendanceRead(today))

        // Without it, and for an elder or a phone with the scope, nothing is limited.
        assertNull(state.copy(profile = profile.copy(attendanceEntry = null)).attendanceEntryDays())
        assertFalse(state.copy(profile = profile.copy(attendanceEntry = null)).canOpenAttendance())
        val scopes = listOf(ATTENDANCE_READ_SCOPE, ATTENDANCE_WRITE_SCOPE)
        val administrator = state.copy(
            session = AppSession("device-1", DeviceMode.ADMIN, scopes),
            profile = profile.copy(mode = DeviceMode.ADMIN, scopes = scopes),
        )
        assertNull(administrator.attendanceEntryDays())
    }

    @Test
    fun `an elder's months and graphs do not stay for an attendant, nor an attendant's for an elder`() {
        val scopes = listOf(SCHEDULE_READ_SCOPE)
        val elder = profile(scopes).copy(canViewAttendance = true, canEditAttendance = true)
        val attendant = profile(scopes).copy(
            attendanceEntry = AttendanceEntryDays(LocalDate.parse("2027-09-20"), LocalDate.parse("2027-10-02")),
        )
        val asElder = AppUiState(
            session = AppSession("device-1", DeviceMode.PARTICIPANT, scopes),
            profile = elder,
            attendanceMonths = mapOf(YearMonth.of(2027, 10) to october.copy(graphs = true, split = true)),
            attendanceTyped = listOf(sunday.toEditable(split = true).copy(inPerson = "90")),
            attendanceGraphShown = true,
            attendanceGraph = AttendanceGraphUiState(currentServiceYear = 2028),
        )
        assertTrue(asElder.canShowAttendanceGraph())
        // The months an elder read never offer the graphs to an attendant.
        assertFalse(asElder.copy(profile = attendant).canShowAttendanceGraph())

        val nowAttendant = asElder.withAttendanceFor(administrator = false, scopes = scopes, profile = attendant)
        assertEquals(emptyMap<YearMonth, AttendanceMonth>(), nowAttendant.attendanceMonths)
        assertEquals(emptyList<EditableMeeting>(), nowAttendant.attendanceTyped)
        assertFalse(nowAttendant.attendanceGraphShown)
        assertEquals(AttendanceGraphUiState(), nowAttendant.attendanceGraph)
        // With the page open, what this person may see now is read at once.
        val today = LocalDate.parse("2027-10-02")
        assertTrue(nowAttendant.copy(profile = attendant, tab = AppTab.ATTENDANCE).attendanceStillToLoad(week, today))
        assertFalse(nowAttendant.copy(profile = attendant, tab = AppTab.SCHEDULE).attendanceStillToLoad(week, today))

        // Left open overnight, an elder's week is read again too: that of a Memorial may have begun.
        val leftOpen = asElder.copy(
            tab = AppTab.ATTENDANCE,
            attendanceMonths = mapOf(
                YearMonth.of(2027, 9) to september.copy(readOn = today),
                YearMonth.of(2027, 10) to october.copy(readOn = today),
            ),
        )
        assertFalse(leftOpen.attendanceStillToLoad(week, today))
        assertTrue(leftOpen.attendanceStillToLoad(week, today.plusDays(1)))
        assertFalse(leftOpen.copy(tab = AppTab.SCHEDULE).attendanceStillToLoad(week, today.plusDays(1)))

        val asAttendant = asElder.copy(
            profile = attendant,
            attendanceMonths = mapOf(YearMonth.of(2027, 10) to october.copy(split = true, attendanceEntry = attendant.attendanceEntry)),
            attendanceGraphShown = false,
            attendanceGraph = AttendanceGraphUiState(),
        )
        assertEquals(
            emptyMap<YearMonth, AttendanceMonth>(),
            asAttendant.withAttendanceFor(administrator = false, scopes = scopes, profile = elder).attendanceMonths,
        )

        // The same access keeps everything, also when only the attendant's days moved on.
        assertEquals(asElder, asElder.withAttendanceFor(administrator = false, scopes = scopes, profile = elder))
        val nextDay = attendant.copy(attendanceEntry = attendant.attendanceEntry!!.copy(to = LocalDate.parse("2027-10-03")))
        assertEquals(asAttendant, asAttendant.withAttendanceFor(administrator = false, scopes = scopes, profile = nextDay))
        // No access any more: everything goes, as before.
        val ended = asAttendant.withAttendanceFor(administrator = false, scopes = scopes, profile = profile(scopes))
        assertEquals(emptyMap<YearMonth, AttendanceMonth>(), ended.attendanceMonths)
        assertEquals(emptyList<EditableMeeting>(), ended.attendanceTyped)
        // Nor does anything typed stay on an administrator phone without its screen lock.
        assertEquals(emptyList<EditableMeeting>(), asElder.withoutConnectedData().attendanceTyped)
        assertFalse(ended.copy(profile = profile(scopes), tab = AppTab.ATTENDANCE).attendanceStillToLoad(week, today))
        // An administrator phone's scope counts whatever the profile says.
        val recorder = listOf(ATTENDANCE_READ_SCOPE)
        assertEquals(AttendanceAccess.FULL, attendanceAccess(administrator = true, scopes = recorder, profile = attendant))
        assertEquals(AttendanceAccess.LATEST_COUNTS, attendanceAccess(administrator = false, scopes = recorder, profile = attendant))
    }

    @Test
    fun `typed counts stay until they are saved, or WordPress has something else for the meeting`() {
        val septemberKey = YearMonth.of(2027, 9)
        val octoberKey = YearMonth.of(2027, 10)
        val typedThursday = thursday.toEditable().copy(attendance = "84")
        val typedSunday = sunday.toEditable().copy(attendance = "120")
        val typing = AppUiState(
            attendanceMonths = mapOf(septemberKey to september, octoberKey to october),
            attendanceTyped = listOf(typedThursday, typedSunday),
        )

        // Read again and nothing changed there, or another month was read: all of it stays.
        assertEquals(typing, typing.withAttendanceMonth(septemberKey, september).withAttendanceMonth(octoberKey, october))
        val november = AttendanceMonth(month = 11, year = 2027, meetings = emptyList())
        assertEquals(typing.attendanceTyped, typing.withAttendanceMonth(YearMonth.of(2027, 11), november).attendanceTyped)

        // Somebody else entered Sunday's count meanwhile: theirs shows. So it does when the meeting is gone.
        val entered = october.copy(meetings = listOf(sunday.copy(attendance = 118)))
        assertEquals(listOf(typedThursday), typing.withAttendanceMonth(octoberKey, entered).attendanceTyped)
        assertEquals(listOf(typedThursday), typing.withAttendanceMonth(octoberKey, october.copy(meetings = emptyList())).attendanceTyped)
        // The plugin keeps two counts from now on, and the card had one.
        assertEquals(listOf(typedThursday), typing.withAttendanceMonth(octoberKey, october.copy(split = true)).attendanceTyped)

        // September was saved and October refused: only Sunday's is still to be sent.
        val saved = typing
            .withAttendanceSaved(listOf(AttendanceMeetingInput("midweek", "2027-09-27", 84, false, "")))
            .withAttendanceMonth(septemberKey, september.copy(meetings = listOf(thursday.copy(attendance = 84))))
        assertEquals(listOf(typedSunday), saved.attendanceTyped)
    }

    private fun profile(scopes: List<String>) = DeviceProfile(
        deviceId = "device-1",
        mode = DeviceMode.PARTICIPANT,
        scopes = scopes,
        participant = ParticipantIdentity("p-1", "Sam Sound"),
        accessExpiresAt = "2030-01-01 00:00:00",
        refreshExpiresAt = "2030-01-01 00:00:00",
    )

    private fun meeting(kind: String, weekStart: String, date: String) =
        AttendanceMeeting(kind, weekStart, date, null, false, false, null, false, null, false)
}

package za.org.congregationassistant.ui.screens

import java.nio.file.Files
import java.nio.file.Path
import java.time.LocalDate
import java.time.YearMonth
import java.util.Locale
import org.json.JSONObject
import org.junit.After
import org.junit.Assert.assertEquals
import org.junit.Assert.assertNull
import org.junit.Assert.assertTrue
import org.junit.Before
import org.junit.Test
import za.org.congregationassistant.data.AttendanceKindTotals
import za.org.congregationassistant.data.JsonCodec
import za.org.congregationassistant.data.RecentAttendanceMeeting
import za.org.congregationassistant.data.withoutSplitCounts

/**
 * The single graph's arithmetic and wording, on the shared contract fixture's answers as a plugin before 0.1.311
 * sends them: without counts in person and online everything stays as it was. AttendanceSplitGraphTest has the rest.
 */
class AttendanceGraphTest {
    private val fixture = JSONObject(Files.readString(findRepositoryFile("contracts/fixtures/mobile-attendance-graphs-v1.json")))
    private val serviceYear = JsonCodec.attendanceServiceYear(withoutSplitCounts(fixture.getJSONObject("serviceYear")).toString(), 2027)
    private val recent = JsonCodec.recentAttendance(withoutSplitCounts(fixture.getJSONObject("recent")).toString())
    private val today = LocalDate.parse("2026-11-15")
    private lateinit var defaultLocale: Locale

    @Before
    fun useEnglishDates() {
        defaultLocale = Locale.getDefault()
        Locale.setDefault(Locale.ENGLISH)
    }

    @After
    fun restoreLocale() {
        Locale.setDefault(defaultLocale)
    }

    @Test
    fun `the last 3, 6 or 12 months start the day after the same day back, the day kept within the month`() {
        assertEquals(LocalDate.parse("2026-08-16"), attendanceWindowStart(today, 3))
        assertEquals(LocalDate.parse("2026-05-16"), attendanceWindowStart(today, 6))
        assertEquals(LocalDate.parse("2025-11-16"), attendanceWindowStart(today, 12))
        // The same rule as the server's twelve-month window and the web app's.
        assertEquals(LocalDate.parse(recent.from), attendanceWindowStart(LocalDate.parse(recent.today), 12))
        // 31 May back 3 months is 28 February, so the window opens on 1 March.
        assertEquals(LocalDate.parse("2026-03-01"), attendanceWindowStart(LocalDate.parse("2026-05-31"), 3))
        assertEquals(LocalDate.parse("2026-03-01"), attendanceWindowStart(LocalDate.parse("2026-08-31"), 6))
        assertEquals(LocalDate.parse("2027-03-01"), attendanceWindowStart(LocalDate.parse("2028-02-29"), 12))
    }

    @Test
    fun `each range keeps only its own meetings, oldest first, and never one after today`() {
        val tomorrow = RecentAttendanceMeeting("midweek", "2026-11-16", "2026-11-19", 99, skipped = false, circuitVisit = false)
        val meetings = (recent.meetings + tomorrow).reversed()

        val three = recentAttendanceWindow(meetings, today, 3)
        assertEquals(listOf("2026-09-29", "2026-10-04", "2026-11-12", "2026-11-15"), three.map { it.date })
        assertEquals(6, recentAttendanceWindow(meetings, today, 6).size)
        assertEquals(recent.meetings, recentAttendanceWindow(meetings, today, 12))
    }

    @Test
    fun `the y axis starts at zero and steps in round numbers that leave room above the highest count`() {
        assertEquals(AttendanceAxis(top = 150, step = 50), attendanceAxis(142))
        assertEquals(listOf(0, 50, 100, 150), attendanceAxis(142).ticks)
        assertEquals(AttendanceAxis(top = 100, step = 25), attendanceAxis(98))
        assertEquals(AttendanceAxis(top = 150, step = 50), attendanceAxis(103))
        assertEquals(AttendanceAxis(top = 10, step = 5), attendanceAxis(10))
        assertEquals(AttendanceAxis(top = 1_500, step = 500), attendanceAxis(1_234))
        assertEquals(AttendanceAxis(top = 10_000, step = 2_500), attendanceAxis(9_999))
        // Nothing but zeros still draws a small axis.
        assertEquals(AttendanceAxis(top = 4, step = 1), attendanceAxis(0))
        // Fewer steps when large text leaves room for fewer labels.
        assertEquals(AttendanceAxis(top = 150, step = 50), attendanceAxis(142, maxIntervals = 3))
        assertEquals(listOf(0, 100, 200), attendanceAxis(142, maxIntervals = 2).ticks)
        assertEquals(listOf(0, 200), attendanceAxis(142, maxIntervals = 1).ticks)
        for (max in listOf(0, 1, 7, 99, 101, 135, 999, 4_321, 9_999)) {
            for (intervals in 1..4) {
                val axis = attendanceAxis(max, intervals)
                assertTrue("$max/$intervals", axis.top >= max && axis.ticks.size - 1 <= intervals)
            }
        }
    }

    @Test
    fun `x labels are thinned until none overlap, keeping the first`() {
        val centers = List(12) { 10f + 20f * it }
        val wide = -1_000f
        val far = 1_000f
        assertEquals(1, attendanceLabelStep(centers, List(12) { 12f }, gap = 8f, minX = wide, maxX = far))
        assertEquals(2, attendanceLabelStep(centers, List(12) { 30f }, gap = 8f, minX = wide, maxX = far))
        assertEquals(3, attendanceLabelStep(centers, List(12) { 50f }, gap = 8f, minX = wide, maxX = far))
        assertEquals(6, attendanceLabelStep(centers, List(12) { 100f }, gap = 8f, minX = wide, maxX = far))
        // Kept inside the graph, the first label is pushed right and crowds the seventh, so only the first stays.
        assertEquals(12, attendanceLabelStep(centers, List(12) { 100f }, gap = 8f, minX = 0f, maxX = 240f))
        assertEquals(0f, attendanceLabelLeft(center = 10f, width = 100f, minX = 0f, maxX = 240f))
        assertEquals(140f, attendanceLabelLeft(center = 230f, width = 100f, minX = 0f, maxX = 240f))
        assertEquals(1, attendanceLabelStep(listOf(5f), listOf(500f), gap = 8f, minX = 0f, maxX = 10f))
    }

    @Test
    fun `a meeting without a count breaks its line, and a lone count is a point of its own`() {
        val points = listOf(1, null, 3, 4, null, null, 7).mapIndexed { index, value ->
            AttendanceChartPoint(index / 6f, value)
        }
        assertEquals(listOf(listOf(0), listOf(2, 3), listOf(6)), attendanceSeriesRuns(points))
        assertEquals(emptyList<List<Int>>(), attendanceSeriesRuns(listOf(AttendanceChartPoint(0f, null))))
        assertEquals(1f / 6, attendanceMinimumSpacing(points), 0.0001f)
        assertEquals(1f, attendanceMinimumSpacing(listOf(AttendanceChartPoint(0.5f, 3))))
    }

    @Test
    fun `crowded points keep one marker per stretch of line, so a short run still shows its shape`() {
        // A year of weekly meetings: a long run, then two weeks counted between gaps.
        val weekly = (0 until 52).map { week ->
            AttendanceChartPoint(week / 51f, if (week < 40 || week in 45..46) 100 else null)
        }
        // About 6 apart on a 300-wide plot: too close for a marker on every point.
        assertEquals(listOf(39, 46), attendanceMarkerIndices(weekly, plotWidth = 300f, minSpacing = 14f))
        // Twelve monthly slots have room, so every counted month gets one.
        val monthly = listOf(103, null, 99, 98).mapIndexed { index, value -> AttendanceChartPoint((index + 0.5f) / 12, value) }
        assertEquals(listOf(0, 2, 3), attendanceMarkerIndices(monthly, plotWidth = 300f, minSpacing = 14f))
        assertEquals(emptyList<Int>(), attendanceMarkerIndices(listOf(AttendanceChartPoint(0f, null)), 300f, 14f))
    }

    @Test
    fun `monthly averages draw twelve slots, September to August, and say what they show`() {
        val chart = requireNotNull(monthlyAverageChart(serviceYear, Locale.ENGLISH))

        assertEquals(
            listOf("Sep", "Oct", "Nov", "Dec", "Jan", "Feb", "Mar", "Apr", "May", "Jun", "Jul", "Aug"),
            chart.xLabels.map { it.text },
        )
        assertEquals(listOf(103, null, 99) + List(9) { null }, chart.midweek.map { it.value })
        assertEquals(listOf(130, 135, 125) + List(9) { null }, chart.weekend.map { it.value })
        assertEquals(1f / 24, chart.midweek.first().x, 0.0001f)
        assertEquals(135, chart.maxValue)
        assertEquals(
            "Line graph of average attendance each month, September 2026 to August 2027. " +
                "Midweek: lowest 99, highest 103. Weekend: lowest 125, highest 135. The numbers are listed below.",
            chart.description,
        )
        // A service year with nothing recorded gets a sentence instead of an empty graph.
        val nothing = serviceYear.copy(
            months = serviceYear.months.map {
                it.copy(midweek = AttendanceKindTotals(0, 0, null), weekend = AttendanceKindTotals(0, 0, null))
            },
        )
        assertNull(monthlyAverageChart(nothing, Locale.ENGLISH))
        val oneMonth = nothing.copy(
            months = nothing.months.mapIndexed { index, month ->
                if (index == 0) month.copy(midweek = AttendanceKindTotals(1, 98, 98)) else month
            },
        )
        assertTrue(
            requireNotNull(monthlyAverageChart(oneMonth, Locale.ENGLISH)).description
                .contains("Midweek: 98. Weekend: no meetings counted."),
        )
    }

    @Test
    fun `every meeting is placed by its date, with a label on each month's first day`() {
        val meetings = recentAttendanceWindow(recent.meetings, today, 3)
        val chart = requireNotNull(everyMeetingChart(meetings, today, 3, Locale.ENGLISH))

        assertEquals(listOf("Sep", "Oct", "Nov"), chart.xLabels.map { it.text })
        // 16 August to 15 November is 91 days; 1 September is the 16th of them.
        assertEquals(16f / 91, chart.xLabels.first().x, 0.0001f)
        assertEquals(listOf(110, 101), chart.midweek.map { it.value })
        assertEquals(listOf(142, null), chart.weekend.map { it.value })
        assertEquals(1f, chart.weekend.last().x, 0.0001f)
        assertEquals(
            "Line graph of attendance at each meeting, 16 August 2026 to 15 November 2026. " +
                "Midweek: 2 meetings counted, lowest 101, highest 110. Weekend: 1 meeting counted, 142. " +
                "The meetings are listed below.",
            chart.description,
        )
        // Twelve months: a label for each month, December to November.
        val year = requireNotNull(everyMeetingChart(recent.meetings, today, 12, Locale.ENGLISH))
        assertEquals(12, year.xLabels.size)
        assertEquals("Dec", year.xLabels.first().text)
        assertEquals("Nov", year.xLabels.last().text)
        // A window that opens on the 1st (31 October back 3 months: 1 August) labels that day too.
        val endOfOctober = LocalDate.parse("2026-10-31")
        val fromFirst = everyMeetingChart(recentAttendanceWindow(recent.meetings, endOfOctober, 3), endOfOctober, 3, Locale.ENGLISH)
        assertEquals(listOf("Aug", "Sep", "Oct"), requireNotNull(fromFirst).xLabels.map { it.text })
        assertEquals(0f, fromFirst.xLabels.first().x)
        // Meetings but no counts: a sentence instead of the graph.
        assertNull(everyMeetingChart(meetings.map { it.copy(attendance = null) }, today, 3, Locale.ENGLISH))
    }

    @Test
    fun `each meeting is listed with its date, kind and count, newest first`() {
        val byMonth = recentAttendanceByMonth(recentAttendanceWindow(recent.meetings, today, 6))
        assertEquals(
            listOf(YearMonth.of(2026, 11), YearMonth.of(2026, 10), YearMonth.of(2026, 9), YearMonth.of(2026, 7)),
            byMonth.map { it.month },
        )
        assertEquals(
            listOf(
                "Sunday, 15 November 2026 · Weekend · Not recorded",
                "Thursday, 12 November 2026 · Midweek · 101",
            ),
            byMonth.first().meetings.map(::recentAttendanceRow),
        )
        assertEquals(
            "Tuesday, 29 September 2026 · Midweek · 110 (circuit visit week)",
            recentAttendanceRow(byMonth[2].meetings.single()),
        )
        assertEquals(
            listOf("Sunday, 5 July 2026 · Weekend · Not held", "Thursday, 2 July 2026 · Midweek · Not held"),
            byMonth.last().meetings.map(::recentAttendanceRow),
        )
        assertEquals("Last 6 months", attendanceRecentRangeLabel(6))
    }

    @Test
    fun `the S-88 is listed a month at a time in WordPress's words`() {
        val september = serviceYear.months.first()
        assertEquals("Midweek: average 103 · 4 meetings · 412 in all", attendanceSummaryLine("Midweek", september.midweek))
        assertEquals("Midweek: —", attendanceSummaryLine("Midweek", serviceYear.months[1].midweek))
        assertEquals(
            "Weekend: average 98 · 1 meeting · 98 in all",
            attendanceSummaryLine("Weekend", AttendanceKindTotals(1, 98, 98)),
        )
        assertEquals(
            "September 2026. Midweek: average 103, 4 meetings, 412 in all. Weekend: average 130, 4 meetings, 520 in all.",
            attendanceSummaryDescription(september),
        )
        assertEquals(
            "October 2026. Midweek: no meetings counted. Weekend: average 135, 4 meetings, 540 in all.",
            attendanceSummaryDescription(serviceYear.months[1]),
        )
        assertEquals("Average attendance each month: midweek 101, weekend 130", attendanceAverageLine(serviceYear))
        val none = serviceYear.copy(midweekAverage = null, weekendAverage = null)
        assertEquals("Average attendance each month: midweek —, weekend —", attendanceAverageLine(none))
        assertEquals(
            "Average attendance each month: midweek none counted, weekend none counted.",
            attendanceAverageDescription(none),
        )
        assertEquals("September 2026 – August 2027", attendanceServiceYearMonths(2027, Locale.ENGLISH))
        assertEquals("2027 (September 2026 – August 2027)", attendanceServiceYearLabel(2027, Locale.ENGLISH))
    }

    private fun findRepositoryFile(relativePath: String): Path {
        val start = Path.of(System.getProperty("user.dir")).toAbsolutePath()
        return generateSequence(start) { it.parent }
            .map { it.resolve(relativePath) }
            .firstOrNull { Files.isRegularFile(it) }
            ?: error("Could not find shared contract fixture: $relativePath")
    }
}

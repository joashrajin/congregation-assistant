package za.org.congregationassistant.ui.screens

import java.nio.file.Files
import java.nio.file.Path
import java.time.LocalDate
import java.util.Locale
import org.json.JSONObject
import org.junit.After
import org.junit.Assert.assertEquals
import org.junit.Assert.assertFalse
import org.junit.Assert.assertTrue
import org.junit.Before
import org.junit.Test
import za.org.congregationassistant.data.JsonCodec
import za.org.congregationassistant.data.withoutSplitCounts

/** The graphs of a period with counts in person and online, on the shared contract fixture's answers. */
class AttendanceSplitGraphTest {
    private val fixture = JSONObject(Files.readString(findRepositoryFile("contracts/fixtures/mobile-attendance-graphs-v1.json")))
    private val serviceYear = JsonCodec.attendanceServiceYear(fixture.getJSONObject("serviceYear").toString(), 2027)
    private val recent = JsonCodec.recentAttendance(fixture.getJSONObject("recent").toString())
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

    private fun everyMeeting(months: Int) = everyMeetingSplitCharts(recentAttendanceWindow(recent.meetings, today, months), today, months)

    /** Text as a person reads it: the space that keeps a number beside its name counts as a space. */
    private fun String.plain() = replace('\u00a0', ' ')

    @Test
    fun `a service year gets a graph for Midweek and one for Weekend, on one scale`() {
        val (midweek, weekend) = monthlySplitCharts(serviceYear)
        assertEquals("midweek" to "weekend", midweek.kind to weekend.kind)
        assertEquals(135 to 135, midweek.maxValue to weekend.maxValue)
        assertEquals(requireNotNull(monthlyAverageChart(serviceYear)).xLabels, midweek.xLabels)

        // The total is WordPress's S-88 average; September was before the counts were split.
        assertEquals(listOf(103, null, 99) + List(9) { null }, midweek.points.map { it.total })
        assertEquals(listOf(null, null, 95) + List(9) { null }, midweek.points.map { it.inPerson })
        assertEquals(listOf(null, null, 5) + List(9) { null }, midweek.points.map { it.online })
        assertEquals(listOf(130, 135, 125) + List(9) { null }, weekend.points.map { it.total })
        assertEquals(listOf(null, 128, 112) + List(9) { null }, weekend.points.map { it.inPerson })
        assertEquals(listOf(null, 15, 14) + List(9) { null }, weekend.points.map { it.online })
        assertEquals(
            "Line graph of average weekend attendance each month, September 2026 to August 2027. " +
                "Total: lowest 125, highest 135. In person: lowest 112, highest 128. Online: lowest 14, highest 15. " +
                "The numbers are listed below.",
            weekend.description,
        )
    }

    @Test
    fun `every meeting leaves a gap for a count that was not entered, and draws an entered 0`() {
        val (midweek, weekend) = everyMeeting(12)
        assertEquals(142 to 142, midweek.maxValue to weekend.maxValue)
        // 20 November 2025 and 29 September 2026 have only a total, 2 July was not held, 12 November had nobody online.
        assertEquals(listOf(98, null, 110, 101), midweek.points.map { it.total })
        assertEquals(listOf(null, null, null, 101), midweek.points.map { it.inPerson })
        assertEquals(listOf(null, null, null, 0), midweek.points.map { it.online })
        // 23 November 2025 has one of the two counts, and its total.
        assertEquals(listOf(121, null, 142, null), weekend.points.map { it.total })
        assertEquals(listOf(121, null, 130, null), weekend.points.map { it.inPerson })
        assertEquals(listOf(null, null, 12, null), weekend.points.map { it.online })
        assertEquals(
            "Line graph of attendance at every midweek meeting, 16 November 2025 to 15 November 2026. " +
                "Total: 3 meetings counted, lowest 98, highest 110. In person: 1 meeting counted, 101. " +
                "Online: 1 meeting counted, 0. The meetings are listed below.",
            midweek.description,
        )
    }

    @Test
    fun `a touch names all three counts, and says when one was not entered or the meeting not held`() {
        val (midweek, weekend) = everyMeeting(6)
        fun read(chart: AttendanceSplitChart, fraction: Float) = chart.nearest(fraction)?.let { "${it.heading}: ${it.counts}".plain() }
        assertEquals("Thursday, 12 November 2026: In person 101 · Online 0 · Total 101", read(midweek, 1f))
        assertEquals("Thursday, 2 July 2026: Not held", read(midweek, 0f))
        assertEquals(
            "Tuesday, 29 September 2026 (circuit visit week): In person not entered · Online not entered · Total 110",
            read(midweek, 0.75f),
        )
        assertEquals("Sunday, 4 October 2026: In person 130 · Online 12 · Total 142", read(weekend, 0.8f))
        assertEquals("Sunday, 15 November 2026: Not recorded", read(weekend, 1f))

        val monthly = monthlySplitCharts(serviceYear)
        assertEquals(
            "October 2026: In person: average 128 · 2 meetings\nOnline: average 15 · 1 meeting\nTotal: average 135 · 4 meetings",
            read(monthly[1], 0.12f),
        )
        assertEquals(
            "September 2026: In person: not entered\nOnline: not entered\nTotal: average 130 · 4 meetings",
            read(monthly[1], 0f),
        )
        assertEquals("October 2026: No meetings counted", read(monthly[0], 0.12f))
    }

    @Test
    fun `a period without any such count, and an older plugin's answer, keep the single graph`() {
        val olderYear = JsonCodec.attendanceServiceYear(withoutSplitCounts(fixture.getJSONObject("serviceYear")).toString(), 2027)
        assertTrue(monthlySplitCharts(olderYear).isEmpty())
        assertTrue(attendanceSplitAverages(olderYear).isEmpty())
        val olderRecent = JsonCodec.recentAttendance(withoutSplitCounts(fixture.getJSONObject("recent")).toString())
        assertTrue(everyMeetingSplitCharts(olderRecent.meetings, today, 12).isEmpty())
        // The period on screen decides: here only a meeting eleven months ago was counted in person.
        val early = recent.meetings.map { if (it.date > "2026-01-01") it.copy(inPersonAttendance = null, onlineAttendance = null) else it }
        assertTrue(everyMeetingSplitCharts(recentAttendanceWindow(early, today, 6), today, 6).isEmpty())
        assertEquals(2, everyMeetingSplitCharts(recentAttendanceWindow(early, today, 12), today, 12).size)
        // The single graph and the S-88's own lines are the same with the counts as without them.
        assertEquals(monthlyAverageChart(olderYear), monthlyAverageChart(serviceYear))
        assertEquals(olderYear.months.map(::attendanceSummaryDescription), serviceYear.months.map(::attendanceSummaryDescription))
        assertEquals(attendanceAverageLine(olderYear), attendanceAverageLine(serviceYear))
    }

    @Test
    fun `a kind without any counted meeting is told apart from one with counts`() {
        val onlyWeekend = recent.meetings.map {
            if (it.kind == "midweek") it.copy(attendance = null, inPersonAttendance = null, onlineAttendance = null) else it
        }
        val (midweek, weekend) = everyMeetingSplitCharts(onlyWeekend, today, 12)
        assertFalse(midweek.hasCounts)
        assertTrue(weekend.hasCounts)
    }

    @Test
    fun `the averages in person and online are listed for the months that have any`() {
        assertEquals(
            listOf(
                "October 2026" to listOf("Weekend: in person 128 · online 15"),
                "November 2026" to listOf("Midweek: in person 95 · online 5", "Weekend: in person 112 · online 14"),
            ),
            attendanceSplitAverages(serviceYear).map { (month, lines) -> month to lines.map { it.plain() } },
        )
    }

    @Test
    fun `the list names every count in a period that has any`() {
        val rows = recent.meetings.map { recentAttendanceRow(it, split = true).plain() }
        assertEquals("Thursday, 20 November 2025 · Midweek · Total 98", rows[0])
        assertEquals("Sunday, 23 November 2025 · Weekend · In person 121 · Online not entered · Total 121", rows[1])
        assertEquals("Thursday, 2 July 2026 · Midweek · Not held", rows[2])
        assertEquals("Tuesday, 29 September 2026 · Midweek · Total 110 (circuit visit week)", rows[4])
        assertEquals("Sunday, 4 October 2026 · Weekend · In person 130 · Online 12 · Total 142", rows[5])
        assertEquals("Thursday, 12 November 2026 · Midweek · In person 101 · Online 0 · Total 101", rows[6])
        assertEquals("Sunday, 15 November 2026 · Weekend · Not recorded", rows[7])
    }

    private fun findRepositoryFile(relativePath: String): Path {
        val start = Path.of(System.getProperty("user.dir")).toAbsolutePath()
        return generateSequence(start) { it.parent }
            .map { it.resolve(relativePath) }
            .firstOrNull { Files.isRegularFile(it) }
            ?: error("Could not find shared contract fixture: $relativePath")
    }
}

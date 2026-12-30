package za.org.congregationassistant.data

import java.nio.file.Files
import java.nio.file.Path
import org.json.JSONArray
import org.json.JSONObject
import org.junit.Assert.assertEquals
import org.junit.Assert.assertFalse
import org.junit.Assert.assertNull
import org.junit.Assert.assertThrows
import org.junit.Assert.assertTrue
import org.junit.Test

/**
 * The same answers as a plugin before 0.1.311 sends them: only totals, no counts in person or online.
 */
internal fun withoutSplitCounts(answer: JSONObject): JSONObject = JSONObject(answer.toString()).also(::removeSplitCounts)

private fun removeSplitCounts(value: Any?) {
    when (value) {
        is JSONObject -> {
            listOf("inPerson", "online", "inPersonAttendance", "onlineAttendance").forEach(value::remove)
            value.keys().forEach { removeSplitCounts(value.get(it)) }
        }
        is JSONArray -> for (index in 0 until value.length()) removeSplitCounts(value.get(index))
    }
}

/**
 * The attendance graph answers against contracts/fixtures/mobile-attendance-graphs-v1.json,
 * the fixture the plugin's PHP tests check the server's real answers against.
 */
class AttendanceGraphCodecTest {
    private val fixture = JSONObject(Files.readString(findRepositoryFile("contracts/fixtures/mobile-attendance-graphs-v1.json")))
    private val serviceYear = fixture.getJSONObject("serviceYear")
    private val recent = fixture.getJSONObject("recent")

    @Test
    fun `a month answer from a plugin with the graphs says so, and an older one's never does`() {
        assertTrue(JsonCodec.attendanceMonth(fixture.getJSONObject("monthFlag").toString()).graphs)

        val older = JSONObject(fixture.getJSONObject("monthFlag").toString()).also { it.remove("graphs") }
        assertFalse(JsonCodec.attendanceMonth(older.toString()).graphs)
        // Only a JSON true counts.
        for (value in listOf<Any>("true", 1, false, JSONObject.NULL)) {
            val odd = JSONObject(older.toString()).put("graphs", value)
            assertFalse(value.toString(), JsonCodec.attendanceMonth(odd.toString()).graphs)
        }
    }

    @Test
    fun `the service year's S-88 is read month by month, September to August`() {
        val parsed = JsonCodec.attendanceServiceYear(serviceYear.toString(), expected = 2027)

        assertEquals(2027, parsed.serviceYear)
        assertEquals(2027, parsed.currentServiceYear)
        assertEquals(
            listOf(9 to 2026, 10 to 2026, 11 to 2026, 12 to 2026) + (1..8).map { it to 2027 },
            parsed.months.map { it.month to it.year },
        )
        assertEquals(AttendanceKindTotals(4, 412, 103), parsed.months[0].midweek)
        assertEquals(AttendanceKindTotals(4, 520, 130), parsed.months[0].weekend)
        assertEquals(AttendanceKindTotals(0, 0, null), parsed.months[1].midweek)
        assertEquals(
            AttendanceKindTotals(
                2, 250, 125,
                inPerson = AttendanceKindTotals(2, 223, 112),
                online = AttendanceKindTotals(2, 27, 14),
            ),
            parsed.months[2].weekend,
        )
        assertEquals(101, parsed.midweekAverage)
        assertEquals(130, parsed.weekendAverage)
        // Asking for the current year (no year sent) takes whichever year the answer is for.
        assertEquals(parsed, JsonCodec.attendanceServiceYear(serviceYear.toString(), expected = null))
    }

    @Test
    fun `the last twelve months are read with only the keys the graph needs`() {
        val parsed = JsonCodec.recentAttendance(recent.toString())

        assertEquals("2026-11-15", parsed.today)
        assertEquals("2025-11-16", parsed.from)
        assertEquals("2026-11-15", parsed.to)
        assertEquals(8, parsed.meetings.size)
        assertEquals(
            RecentAttendanceMeeting("midweek", "2025-11-17", "2025-11-20", 98, skipped = false, circuitVisit = false),
            parsed.meetings.first(),
        )
        assertTrue(parsed.meetings[2].skipped)
        assertNull(parsed.meetings[2].attendance)
        assertTrue(parsed.meetings[4].circuitVisit)
        // Recorded nothing yet, but held: not skipped.
        assertNull(parsed.meetings.last().attendance)
        assertFalse(parsed.meetings.last().skipped)
    }

    @Test
    fun `counts in person and online are read where they were entered, and an entered 0 is not a missing count`() {
        val year = JsonCodec.attendanceServiceYear(serviceYear.toString(), 2027)
        // September had only totals. October's weekends: two counted in person, one online, of four.
        assertNull(year.months[0].midweek.inPerson)
        assertNull(year.months[0].weekend.online)
        assertEquals(AttendanceKindTotals(2, 255, 128), year.months[1].weekend.inPerson)
        assertEquals(AttendanceKindTotals(1, 15, 15), year.months[1].weekend.online)
        assertNull(year.months[1].midweek.inPerson)

        val meetings = JsonCodec.recentAttendance(recent.toString()).meetings.associateBy { it.date }
        fun counts(date: String) = meetings.getValue(date).let { Triple(it.inPersonAttendance, it.onlineAttendance, it.attendance) }
        assertEquals(Triple(null, null, 98), counts("2025-11-20"))
        assertEquals(Triple(121, null, 121), counts("2025-11-23"))
        assertEquals(Triple(130, 12, 142), counts("2026-10-04"))
        assertEquals(Triple(101, 0, 101), counts("2026-11-12"))
        assertEquals(Triple(null, null, null), counts("2026-11-15"))
    }

    @Test
    fun `an answer from a plugin without those counts reads the same, with no split`() {
        val year = JsonCodec.attendanceServiceYear(serviceYear.toString(), 2027)
        val older = JsonCodec.attendanceServiceYear(withoutSplitCounts(serviceYear).toString(), 2027)
        fun totalsOnly(totals: AttendanceKindTotals) = totals.copy(inPerson = null, online = null)
        assertEquals(
            year.copy(months = year.months.map { it.copy(midweek = totalsOnly(it.midweek), weekend = totalsOnly(it.weekend)) }),
            older,
        )

        val meetings = JsonCodec.recentAttendance(recent.toString())
        assertEquals(
            meetings.copy(meetings = meetings.meetings.map { it.copy(inPersonAttendance = null, onlineAttendance = null) }),
            JsonCodec.recentAttendance(withoutSplitCounts(recent).toString()),
        )
    }

    @Test
    fun `a count that cannot belong to its total is refused`() {
        val years = listOf(
            year { kind(it, 1, "weekend").getJSONObject("inPerson").put("average", JSONObject.NULL) },
            year { kind(it, 1, "weekend").getJSONObject("inPerson").put("meetings", 5) },
            year { kind(it, 1, "weekend").getJSONObject("online").put("total", 541) },
            year { kind(it, 1, "weekend").put("online", JSONObject.NULL) },
            year { kind(it, 0, "weekend").getJSONObject("online").put("average", 0) },
        )
        years.forEach { raw ->
            assertThrows(raw, IllegalArgumentException::class.java) { JsonCodec.attendanceServiceYear(raw, 2027) }
        }
        val meetings = listOf(
            recent { meeting(it, 6).put("onlineAttendance", "0") },
            recent { meeting(it, 6).put("inPersonAttendance", 102) },
            recent { meeting(it, 7).put("onlineAttendance", 0) },
        )
        meetings.forEach { raw ->
            assertThrows(raw, IllegalArgumentException::class.java) { JsonCodec.recentAttendance(raw) }
        }
    }

    @Test
    fun `keys the phone does not know are ignored`() {
        val year = JSONObject(serviceYear.toString()).put("pdf", "later")
        year.getJSONArray("months").getJSONObject(0).put("note", "x").getJSONObject("midweek").put("median", 100)
        assertEquals(2027, JsonCodec.attendanceServiceYear(year.toString(), 2027).serviceYear)

        val meetings = JSONObject(recent.toString()).put("window", 12)
        meetings.getJSONArray("meetings").getJSONObject(0).put("skipReason", "Zoom").put("automaticReason", null)
        assertEquals(8, JsonCodec.recentAttendance(meetings.toString()).meetings.size)
    }

    @Test
    fun `a malformed service year is refused`() {
        val refused = listOf(
            // Not the year asked for.
            year { },
            year { it.put("serviceYear", 1999) },
            year { it.remove("currentServiceYear") },
            year { it.put("currentServiceYear", 2201) },
            year { it.getJSONArray("months").remove(11) },
            year { it.getJSONArray("months").put(JSONObject(it.getJSONArray("months").getJSONObject(0).toString())) },
            year { swapFirstTwoMonths(it.getJSONArray("months")) },
            year { month(it, 0).put("year", 2027) },
            year { kind(it, 0, "midweek").put("average", 10_000) },
            year { kind(it, 0, "midweek").put("average", null) },
            year { kind(it, 1, "midweek").put("average", 0) },
            year { kind(it, 0, "midweek").put("total", -1) },
            year { kind(it, 0, "midweek").put("total", 4 * 9_999 + 1) },
            year { kind(it, 1, "midweek").put("total", 5) },
            year { kind(it, 0, "midweek").put("meetings", 32) },
            year { kind(it, 0, "midweek").put("meetings", "4") },
            year { kind(it, 0, "midweek").put("average", 103.5) },
            year { month(it, 0).remove("weekend") },
            year { it.getJSONObject("averageAttendanceMonth").put("weekend", -1) },
            year { it.remove("averageAttendanceMonth") },
            year { it.remove("months") },
        )
        refused.forEachIndexed { index, raw ->
            val expected = if (index == 0) 2026 else 2027
            assertThrows(raw, IllegalArgumentException::class.java) { JsonCodec.attendanceServiceYear(raw, expected) }
        }
        assertThrows(IllegalArgumentException::class.java) {
            JsonCodec.attendanceServiceYear(serviceYear.toString() + "{}", 2027)
        }
    }

    @Test
    fun `a malformed list of meetings is refused`() {
        val refused = listOf(
            recent { it.put("today", "15/11/2026") },
            recent { it.remove("from") },
            recent { it.put("from", "2026-11-16") },
            recent { it.put("from", "2025-10-10") },
            recent { meeting(it, 0).put("date", "2025-11-15") },
            recent { meeting(it, 7).put("date", "2026-11-16") },
            recent { meeting(it, 0).put("kind", "sunday") },
            recent { meeting(it, 0).put("attendance", 10_000) },
            recent { meeting(it, 0).put("attendance", -1) },
            recent { meeting(it, 0).put("attendance", "98") },
            recent { meeting(it, 0).put("skipped", "false") },
            recent { meeting(it, 0).remove("circuitVisit") },
            recent { it.getJSONArray("meetings").put(JSONObject(meeting(it, 0).toString())) },
            recent { it.remove("meetings") },
            recent { json ->
                val meetings = JSONArray()
                repeat(131) { index ->
                    val day = java.time.LocalDate.parse("2025-11-16").plusDays(index.toLong() * 2)
                    meetings.put(
                        JSONObject(meeting(json, 0).toString())
                            .put("weekStart", day.toString())
                            .put("date", day.toString()),
                    )
                }
                json.put("meetings", meetings)
            },
        )
        for (raw in refused) {
            assertThrows(raw, IllegalArgumentException::class.java) { JsonCodec.recentAttendance(raw) }
        }
    }

    private fun year(change: (JSONObject) -> Unit): String =
        JSONObject(serviceYear.toString()).also(change).toString()

    private fun recent(change: (JSONObject) -> Unit): String =
        JSONObject(recent.toString()).also(change).toString()

    private fun month(year: JSONObject, index: Int): JSONObject = year.getJSONArray("months").getJSONObject(index)

    private fun kind(year: JSONObject, index: Int, kind: String): JSONObject = month(year, index).getJSONObject(kind)

    private fun meeting(recent: JSONObject, index: Int): JSONObject = recent.getJSONArray("meetings").getJSONObject(index)

    private fun swapFirstTwoMonths(months: JSONArray) {
        val first = months.getJSONObject(0)
        months.put(0, months.getJSONObject(1))
        months.put(1, first)
    }

    private fun findRepositoryFile(relativePath: String): Path {
        val start = Path.of(System.getProperty("user.dir")).toAbsolutePath()
        return generateSequence(start) { it.parent }
            .map { it.resolve(relativePath) }
            .firstOrNull { Files.isRegularFile(it) }
            ?: error("Could not find shared contract fixture: $relativePath")
    }
}

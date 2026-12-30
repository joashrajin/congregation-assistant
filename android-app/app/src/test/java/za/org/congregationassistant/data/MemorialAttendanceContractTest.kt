package za.org.congregationassistant.data

import java.nio.file.Files
import java.time.LocalDate
import java.util.Locale
import kotlinx.coroutines.runBlocking
import org.json.JSONArray
import org.json.JSONObject
import org.junit.Assert.assertEquals
import org.junit.Assert.assertFalse
import org.junit.Assert.assertNull
import org.junit.Assert.assertThrows
import org.junit.Assert.assertTrue
import org.junit.Test
import za.org.congregationassistant.data.MeetingsContractHarness.Companion.findRepositoryFile
import za.org.congregationassistant.ui.screens.memorialIsClearing
import za.org.congregationassistant.ui.screens.memorialLatestDate
import za.org.congregationassistant.ui.screens.memorialProblem
import za.org.congregationassistant.ui.screens.memorialSavedText
import za.org.congregationassistant.ui.screens.memorialYearText

/**
 * Attendance and partakers at the Memorial against contracts/fixtures/mobile-memorial-attendance-v1.json,
 * the fixture the plugin's PHP tests check the server's real answers against.
 */
class MemorialAttendanceContractTest {
    private val harness = MeetingsContractHarness("contracts/fixtures/mobile-memorial-attendance-v1.json")
    private val fixture = harness.fixture
    private val month = JSONObject(
        MeetingsContractHarness("contracts/fixtures/mobile-attendance-entry-v1.json").fixture.getJSONObject("elderMonth").toString(),
    )

    private fun answer(name: String) = JsonCodec.memorialAttendance(fixture.getJSONObject(name).toString())

    @Test
    fun `a month names the Memorial beside its meetings, whose kinds an older app knows`() {
        month.put("memorial", fixture.getJSONObject("month"))
        val parsed = JsonCodec.attendanceMonth(month.toString())
        assertEquals(MemorialOfYear(2027, "2027-03-22"), parsed.memorial)
        // Apps from before this refuse a whole month for a kind they do not know, so there is no new one.
        val meetings = month.getJSONArray("meetings")
        val kinds = List(meetings.length()) { meetings.getJSONObject(it).getString("kind") }.toSet()
        assertEquals(setOf("midweek", "weekend"), kinds)

        assertEquals(MemorialOfYear(2027, null), withMemorial(fixture.getJSONObject("otherMonth")))
        month.remove("memorial")
        assertNull(JsonCodec.attendanceMonth(month.toString()).memorial)
        // Whatever stands there, the month itself still opens.
        for (odd in listOf<Any>(true, "2027", JSONArray(), JSONObject(), JSONObject().put("year", "2027"))) {
            assertNull(odd.toString(), withMemorial(odd))
        }
    }

    private fun withMemorial(value: Any): MemorialOfYear? =
        JsonCodec.attendanceMonth(JSONObject(month.toString()).put("memorial", value).toString()).memorial

    @Test
    fun `an elder gets the earlier years and an attendant the locks`() {
        val elder = answer("elder")
        assertEquals(MemorialCounts("2027-03-22", 131, null, null), elder.counts)
        assertTrue(elder.dateFromEvent)
        assertEquals(listOf(149, 140), elder.previous.map { it.attendance })
        assertEquals(listOf(2, 0), elder.previous.map { it.partakers })
        assertFalse(elder.inPersonLocked || elder.onlineLocked)

        val attendant = answer("attendant")
        assertEquals(listOf(true, false), listOf(attendant.inPersonLocked, attendant.onlineLocked))
        assertEquals(emptyList<MemorialCounts>(), attendant.previous)

        val without = answer("withoutDate")
        assertNull(without.counts.date)
        assertNull(without.counts.attendance)
        assertFalse(without.dateFromEvent)
    }

    @Test
    fun `only the Coordinator and the Secretary enter the partakers, and an attendant is not told of them`() {
        fun rights(memorial: MemorialAttendance) = memorial.canWritePartakers to memorial.partakersShown
        assertEquals(true to true, rights(answer("withoutDate")))
        assertEquals(false to true, rights(answer("elder")))
        assertEquals(false to false, rights(answer("attendant")))
        // Without the flag it is no.
        val unmarked = JSONObject(fixture.getJSONObject("withoutDate").toString()).apply { remove("canWritePartakers") }
        assertEquals(false to true, rights(JsonCodec.memorialAttendance(unmarked.toString())))
    }

    @Test
    fun `a save sends exactly the contract's bodies`() = runBlocking {
        val requests = mutableListOf<MobileHttpRequest>()
        val client = harness.client(requests) { MobileHttpResponse(200, fixture.getJSONObject("elder").toString()) }
        client.memorialAttendance(2027)
        client.saveMemorialAttendance(2027, MemorialCounts("2027-03-22", 131, 17, null), answer("attendant").counts)
        client.saveMemorialAttendance(2027, MemorialCounts("2027-03-22", 131, 17, 2), answer("elder").counts)
        client.saveMemorialAttendance(2024, MemorialCounts("2024-03-24", 125, 30, 1), answer("withoutDate").counts)

        assertEquals("GET", requests[0].method)
        assertTrue(requests[0].url.endsWith("/clm-mobile/v1/attendance/memorial?year=2027"))
        for ((request, name) in listOf(requests[1] to "attendantSave", requests[2] to "partakersSave", requests[3] to "coordinatorSave")) {
            assertEquals("PUT", request.method)
            assertTrue(request.url.endsWith("/clm-mobile/v1/attendance/memorial"))
            assertEquals(
                MeetingsContractHarness.canonical(fixture.getJSONObject(name)),
                MeetingsContractHarness.canonical(JSONObject(request.body.toString(Charsets.UTF_8))),
            )
        }
    }

    @Test
    fun `a refusal is said in WordPress's words`() {
        val errors = fixture.getJSONObject("errors")
        for (code in errors.keys()) {
            val refusal = ApiException(errors.getInt(code), "clm_$code", "WordPress says why.")
            assertEquals(code, "WordPress says why.", refusal.userMessage)
        }
    }

    @Test
    fun `an answer that is not a count is refused`() {
        val odd = JSONObject(fixture.getJSONObject("elder").toString()).put("partakers", "two")
        assertThrows(IllegalArgumentException::class.java) { JsonCodec.memorialAttendance(odd.toString()) }
    }

    @Test
    fun `the numbers are checked before they are sent`() {
        val none = MemorialCounts(null, null, null, null)
        fun problem(entered: MemorialCounts, shown: MemorialCounts = none) = memorialProblem(entered, shown)
        val entered = MemorialCounts("2027-03-22", 131, 17, 2)
        assertNull(problem(entered))
        assertNull(problem(entered.copy(partakers = 148)))
        assertEquals("There cannot be more partakers than people who attended.", problem(entered.copy(partakers = 149)))
        assertEquals("There cannot be more partakers than people who attended.", problem(none.copy(date = "2027-03-22", partakers = 1)))
        assertEquals("Choose the date of the Memorial.", problem(entered.copy(date = null)))
        assertEquals("In person and online together cannot be more than 9999.", problem(entered.copy(onlineAttendance = 9999)))
        // A date alone would not be kept; counts that were there can be cleared.
        assertEquals("Enter at least one count.", problem(none.copy(date = "2027-03-22")))
        assertEquals("Enter at least one count.", problem(none))
        assertNull(problem(none.copy(date = "2027-03-22"), shown = entered))
        assertNull(problem(none, shown = none.copy(date = "2027-03-22", onlineAttendance = 0)))
    }

    @Test
    fun `what was typed is kept for the numbers it was typed over, and from a tap outside`() {
        fun source(path: String) = Files.readString(findRepositoryFile("android-app/app/src/main/java/za/org/congregationassistant/$path"))
        // Saved state is found by its place in the app, whatever numbers were read meanwhile.
        val calls = source("CongregationAssistantApp.kt").split(Regex("""\bMemorialAttendanceDialog\("""))
        assertEquals(2, calls.size)
        assertTrue(calls.first().trimEnd().endsWith("key(attendance.year, attendance.counts) {"))
        assertTrue(source("ui/screens/MemorialAttendanceDialog.kt").contains("dismissOnClickOutside = entered == shown,"))
    }

    @Test
    fun `the date is chosen up to today, and earlier years read as one line`() {
        assertEquals(LocalDate.parse("2027-03-24"), memorialLatestDate(answer("elder")))
        assertEquals(LocalDate.parse("2024-12-31"), memorialLatestDate(answer("withoutDate")))
        val locale = Locale.getDefault()
        Locale.setDefault(Locale.UK)
        try {
            val texts = fixture.getJSONArray("previousTexts")
            assertEquals(List(texts.length(), texts::getString), answer("elder").previous.map(::memorialYearText))
        } finally {
            Locale.setDefault(locale)
        }
    }

    @Test
    fun `clearing a year is not called saving it`() {
        val none = MemorialCounts("2027-03-22", null, null, null)
        val saved = fixture.getString("savedText")
        assertEquals(saved, memorialSavedText(none.copy(inPersonAttendance = 0), none.copy(inPersonAttendance = 0)))
        assertEquals(fixture.getString("clearedText"), memorialSavedText(none, none))
        // Somebody else's number is kept, so the year is not cleared.
        assertEquals(saved, memorialSavedText(none, none.copy(partakers = 2)))
    }

    @Test
    fun `clearing is only detected when a previously saved record becomes empty`() {
        val none = MemorialCounts("2027-03-22", null, null, null)
        val saved = MemorialCounts("2027-03-22", 131, null, null)
        val withPartakers = MemorialCounts("2027-03-22", null, null, 2)
        assertFalse(memorialIsClearing(none, none))
        assertFalse(memorialIsClearing(saved, none))
        assertFalse(memorialIsClearing(saved, saved))
        assertTrue(memorialIsClearing(none, saved))
        assertTrue(memorialIsClearing(none, withPartakers))
        // Non-Coordinator elders preserve shown.partakers, so clearing is false when partakers exist.
        assertFalse(memorialIsClearing(withPartakers, MemorialCounts("2027-03-22", 131, null, 2)))
    }
}

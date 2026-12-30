package za.org.congregationassistant.data

import java.time.LocalDate
import kotlinx.coroutines.runBlocking
import org.json.JSONObject
import org.junit.Assert.assertEquals
import org.junit.Assert.assertFalse
import org.junit.Assert.assertNull
import org.junit.Assert.assertTrue
import org.junit.Test
import za.org.congregationassistant.ui.screens.toEditable
import za.org.congregationassistant.ui.screens.validateForSave

/**
 * The count in person and the count online against contracts/fixtures/mobile-attendance-entry-v1.json,
 * the fixture the plugin's PHP tests check the server's real answers against.
 */
class AttendanceEntryContractTest {
    private val harness = MeetingsContractHarness("contracts/fixtures/mobile-attendance-entry-v1.json")
    private val fixture = harness.fixture
    private val days = AttendanceEntryDays(LocalDate.parse("2026-11-02"), LocalDate.parse("2026-11-15"))
    private val attendantMonth = JsonCodec.attendanceMonth(fixture.getJSONObject("attendantMonth").toString())
    private val elderMonth = JsonCodec.attendanceMonth(fixture.getJSONObject("elderMonth").toString())

    @Test
    fun `an attendant's month brings both counts, their locks and the days they may enter`() {
        assertTrue(attendantMonth.split)
        assertFalse(attendantMonth.graphs)
        assertEquals(days, attendantMonth.attendanceEntry)
        val midweek = attendantMonth.meetings.first()
        assertEquals(listOf(80, 71, 9), listOf(midweek.attendance, midweek.inPersonAttendance, midweek.onlineAttendance))
        assertEquals(listOf(true, false), listOf(midweek.inPersonLocked, midweek.onlineLocked))
        assertTrue(midweek.onlineExpected)

        assertTrue(elderMonth.split)
        assertNull(elderMonth.attendanceEntry)
        assertFalse(elderMonth.meetings.any { it.inPersonLocked || it.onlineLocked })
    }

    @Test
    fun `the profile says which days an attendant may enter, and nothing else opens them`() {
        fun profile(vararg extras: Pair<String, Any>) = JsonCodec.profile(
            JSONObject(
                """{"deviceId":"dev-1","mode":"participant","scopes":["session:self","assignments:self"],
                    "participant":{"participantId":"p-1","displayName":"Sam Sound"},
                    "accessExpiresAt":"2030-01-01 00:00:00","refreshExpiresAt":"2030-02-01 00:00:00"}""",
            ).apply { extras.forEach { (key, value) -> put(key, value) } }.toString(),
        )
        val entry = fixture.getJSONObject("attendantProfile").getJSONObject("attendanceEntry")
        assertEquals(days, profile("attendanceEntry" to entry).attendanceEntry)
        assertNull(profile().attendanceEntry)
        // An elder's own access is wider: the days say nothing more.
        assertNull(profile("attendanceEntry" to entry, "canViewAttendance" to true).attendanceEntry)
        for (odd in listOf<Any>(true, JSONObject(), JSONObject("""{"from":"2026-11-15","to":"2026-11-02"}"""), JSONObject("""{"from":"x","to":"y"}"""))) {
            assertNull(odd.toString(), profile("attendanceEntry" to odd).attendanceEntry)
        }
    }

    @Test
    fun `a save sends exactly the contract's bodies`() = runBlocking {
        val attendant = attendantMonth.meetings.map { it.toEditable(split = true) }
        assertSaved(
            "attendantSave",
            listOf(attendant[2].copy(online = "7"), attendant[3].copy(inPerson = "88", online = "12")).validateForSave().inputs,
        )
        val elder = elderMonth.meetings.map { it.toEditable(split = true) }
        assertSaved(
            "elderSave",
            listOf(
                elder.single { it.meeting.date == "2026-11-08" }.copy(inPerson = "84", online = "14"),
                elder.single { it.meeting.date == "2026-11-26" }.copy(skipped = true, skipReason = "Power failure"),
            ).validateForSave().inputs,
        )
    }

    @Test
    fun `an older plugin gets only the keys it knows`() = runBlocking {
        val sent = bodyOf(listOf(AttendanceMeetingInput("midweek", "2026-11-09", 75, false, "")))
        assertEquals(
            setOf("kind", "weekStart", "attendance", "skipped", "skipReason"),
            sent.getJSONArray("meetings").getJSONObject(0).keys().asSequence().toSet(),
        )
    }

    @Test
    fun `a refusal says in WordPress's words which meeting or count it is`() {
        for ((status, code) in listOf(
            409 to "clm_attendance_changed",
            403 to "clm_attendance_locked",
            403 to "clm_attendance_outside_days",
            400 to "clm_attendance_split_required",
            400 to "clm_attendance_total_too_high",
        )) {
            assertEquals("WordPress says why.", ApiException(status, code, "WordPress says why.").userMessage)
        }
    }

    private suspend fun assertSaved(name: String, inputs: List<AttendanceMeetingInput>) {
        val expected = fixture.getJSONObject(name)
        // No reason is an empty text from the phone and null in the contract: WordPress takes both as none.
        val sent = bodyOf(inputs)
        for (index in 0 until sent.getJSONArray("meetings").length()) {
            val meeting = sent.getJSONArray("meetings").getJSONObject(index)
            if (meeting.opt("skipReason") == "") meeting.put("skipReason", JSONObject.NULL)
        }
        assertEquals(MeetingsContractHarness.canonical(expected), MeetingsContractHarness.canonical(sent))
    }

    private suspend fun bodyOf(inputs: List<AttendanceMeetingInput>): JSONObject {
        val requests = mutableListOf<MobileHttpRequest>()
        val client = harness.client(requests) { MobileHttpResponse(200, fixture.getJSONObject("elderMonth").toString()) }
        client.saveAttendance(11, 2026, inputs)
        return JSONObject(requests.single().body.toString(Charsets.UTF_8))
    }
}

package za.org.congregationassistant.data

import org.junit.Assert.assertEquals
import org.junit.Assert.assertFalse
import org.junit.Assert.assertNull
import org.junit.Assert.assertThrows
import org.junit.Assert.assertTrue
import org.junit.Test

class AttendanceCodecTest {
    private fun meeting(
        kind: String = "midweek",
        week: String = "2030-10-07",
        date: String = "2030-10-10",
        attendance: String = "98",
        skipped: Boolean = false,
        manualSkip: Boolean = false,
        skipReason: String = "null",
        automaticSkip: Boolean = false,
        automaticReason: String = "null",
        circuitVisit: Boolean = false,
    ) = """{"kind": "$kind", "weekStart": "$week", "date": "$date", "attendance": $attendance,
        "skipped": $skipped, "manualSkip": $manualSkip, "skipReason": $skipReason,
        "automaticSkip": $automaticSkip, "automaticReason": $automaticReason, "circuitVisit": $circuitVisit}"""

    private fun month(vararg meetings: String, month: Int = 10, year: Int = 2030) =
        """{"month": $month, "year": $year, "meetings": [${meetings.joinToString(",")}]}"""

    @Test
    fun parsesRecordedSkippedAndAutomaticallySkippedMeetings() {
        val parsed = JsonCodec.attendanceMonth(
            month(
                meeting(attendance = "98", circuitVisit = true),
                meeting(kind = "weekend", date = "2030-10-13", attendance = "null", skipped = true, manualSkip = true, skipReason = "\"Zoom only\""),
                meeting(week = "2030-10-14", date = "2030-10-17", attendance = "null", skipped = true, automaticSkip = true, automaticReason = "\"Convention\""),
            ),
        )

        assertEquals(10, parsed.month)
        assertEquals(2030, parsed.year)
        assertEquals(98, parsed.meetings[0].attendance)
        assertTrue(parsed.meetings[0].circuitVisit)
        assertNull(parsed.meetings[1].attendance)
        assertTrue(parsed.meetings[1].manualSkip)
        assertEquals("Zoom only", parsed.meetings[1].skipReason)
        assertTrue(parsed.meetings[2].automaticSkip)
        assertFalse(parsed.meetings[2].manualSkip)
        assertEquals("Convention", parsed.meetings[2].automaticReason)
    }

    @Test
    fun acceptsAnEmptyMonthAndTheLargestCount() {
        assertEquals(emptyList<AttendanceMeeting>(), JsonCodec.attendanceMonth(month()).meetings)
        assertEquals(9_999, JsonCodec.attendanceMonth(month(meeting(attendance = "9999"))).meetings.single().attendance)
    }

    @Test
    fun rejectsMalformedAnswers() {
        listOf(
            month(meeting(), month = 13),
            month(meeting(), year = 1999),
            month(meeting(kind = "sunday")),
            month(meeting(date = "10/10/2030")),
            month(meeting(attendance = "10000")),
            month(meeting(attendance = "-1")),
            month(meeting(attendance = "\"98\"")),
            month(meeting(), meeting()),
            month(meeting(skipReason = "\"${"x".repeat(201)}\"")),
            """{"month": 10, "year": 2030}""",
            """{"month": 10, "year": 2030, "meetings": [{"kind": "midweek"}]}""",
        ).forEach { raw ->
            assertThrows(raw, IllegalArgumentException::class.java) { JsonCodec.attendanceMonth(raw) }
        }
    }

    @Test
    fun theAttendanceScopesAreKnownToThePhone() {
        assertTrue("attendance:read" in JsonCodec.KNOWN_SERVER_SCOPES)
        assertTrue("attendance:write" in JsonCodec.KNOWN_SERVER_SCOPES)
    }

    @Test
    fun parsesOptionalAttendanceFlagsOnDeviceProfile() {
        val base = """{
            "deviceId": "dev-1",
            "mode": "participant",
            "scopes": ["schedule:read", "assignments:self"],
            "participant": {"participantId": "p-1", "displayName": "Elder Example"},
            "accessExpiresAt": "2030-01-01 00:00:00",
            "refreshExpiresAt": "2030-02-01 00:00:00",
            "wpRole": null,
            "wpRoleLabel": null,
            "isAdministrator": false
        """
        val omitted = JsonCodec.profile("$base}")
        assertFalse(omitted.canViewAttendance)
        assertFalse(omitted.canEditAttendance)

        val elder = JsonCodec.profile("""$base, "canViewAttendance": true, "canEditAttendance": true}""")
        assertTrue(elder.canViewAttendance)
        assertTrue(elder.canEditAttendance)

        assertThrows(IllegalArgumentException::class.java) {
            JsonCodec.profile("""$base, "canViewAttendance": "yes"}""")
        }
        assertThrows(IllegalArgumentException::class.java) {
            JsonCodec.profile("""$base, "canEditAttendance": 1}""")
        }
    }
}

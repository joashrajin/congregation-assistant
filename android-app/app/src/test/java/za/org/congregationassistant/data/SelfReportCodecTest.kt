package za.org.congregationassistant.data

import java.nio.file.Files
import java.nio.file.Path
import java.time.LocalDate
import org.json.JSONObject
import org.junit.Assert.assertEquals
import org.junit.Assert.assertFalse
import org.junit.Assert.assertNull
import org.junit.Assert.assertThrows
import org.junit.Assert.assertTrue
import org.junit.Test

/**
 * GET /reports against contracts/fixtures/mobile-self-reports-v1.json, the
 * answer the plugin's PHP tests check the server gives for the same state.
 */
class SelfReportCodecTest {
    private val fixture = JSONObject(Files.readString(findRepositoryFile("contracts/fixtures/mobile-self-reports-v1.json")))

    @Test
    fun `report form parses the phone's publisher and people they report for`() {
        val overview = JsonCodec.selfReportOverview(
            """
            {"periods": [{"month": 2, "year": 2030}, {"month": 3, "year": 2030}], "people": [
              ${person("parent", true, "regular", report = """{"sharedInMinistry": true, "bibleStudies": 2, "auxiliaryPioneer": false, "hours": 42.5, "remarks": " Thanks ", "sentBy": "you", "locked": false}""")},
              ${person("child", false, "none", report = """{"sharedInMinistry": true, "bibleStudies": 0, "auxiliaryPioneer": false, "hours": null, "remarks": null, "sentBy": "congregation", "locked": true}""")}
            ]}
            """.trimIndent(),
        )

        assertEquals(listOf("parent", "child"), overview.people.map(SelfReportPerson::participantId))
        val parent = overview.people[0]
        assertTrue(parent.isSelf)
        assertEquals("regular", parent.pioneerStatus)
        assertEquals("42.5", parent.months[0].report?.hours)
        assertEquals("Thanks", parent.months[0].report?.remarks)
        assertNull(parent.months[1].report)
        val child = overview.people[1].months[0].report
        assertTrue(child!!.locked)
        assertEquals("congregation", child.sentBy)
        assertFalse(overview.people[1].isSelf)
        // A plugin before 0.1.185 says nothing about due months: every month it lists was asked for.
        assertTrue(parent.months.all(SelfReportMonth::due))
        assertEquals(LocalDate.parse("2030-04-01"), parent.months[1].dueFrom)
    }

    @Test
    fun `the reminder settings are read from the answer and never break the report form`() {
        fun answer(schedule: Any?) = JsonCodec.selfReportOverview(
            JSONObject(fixture.getJSONObject("overview").toString()).put("reminderSchedule", schedule).toString(),
        )

        assertEquals(
            ReportReminderSchedule(enabled = false, days = listOf(1, 8, 15), hour = 19),
            answer(fixture.getJSONObject("reminderSchedule")).reminderSchedule,
        )
        // An older plugin sends none.
        assertNull(JsonCodec.selfReportOverview(fixture.getJSONObject("overview").toString()).reminderSchedule)
        val malformed = answer(JSONObject().put("enabled", "yes").put("hour", 3))
        assertNull(malformed.reminderSchedule)
        assertEquals(4, malformed.people.size)
    }

    @Test
    fun `the shared fixture says which months WordPress asks for`() {
        val overview = JsonCodec.selfReportOverview(fixture.getJSONObject("overview").toString())

        assertEquals(listOf("p-ruth", "p-sipho", "p-anele", "p-thabo"), overview.people.map(SelfReportPerson::participantId))
        val (ruth, sipho, anele, thabo) = overview.people
        // Ruth sent October; November is still running, so it is not due until 1 December.
        assertEquals("you", ruth.months[0].report?.sentBy)
        assertEquals("50.5", ruth.months[0].report?.hours)
        assertEquals("Pioneer school week", ruth.months[0].report?.remarks)
        assertEquals(listOf(true, false), ruth.months.map(SelfReportMonth::due))
        assertEquals(listOf("2026-11-01", "2026-12-01"), ruth.months.map { it.dueFrom.toString() })
        assertNull(ruth.months[1].report)
        assertTrue(sipho.months[0].report!!.locked)
        // Anele's October was never sent and is due.
        assertEquals(SelfReportMonth(10, 2026, null, due = true, dueFrom = LocalDate.parse("2026-11-01")), anele.months[0])
        // Thabo joined in November: no October report is expected.
        assertEquals(SelfReportMonth(10, 2026, null, due = false, dueFrom = null), thabo.months[0])
        assertEquals(SelfReportMonth(11, 2026, null, due = false, dueFrom = LocalDate.parse("2026-12-01")), thabo.months[1])
    }

    @Test
    fun `an older plugin's form keeps asking for every month it lists`() {
        val older = JSONObject(fixture.getJSONObject("overview").toString())
        val people = older.getJSONArray("people")
        for (index in 0 until people.length()) {
            val months = people.getJSONObject(index).getJSONArray("reports")
            for (month in 0 until months.length()) {
                months.getJSONObject(month).remove("due")
                months.getJSONObject(month).remove("dueFrom")
            }
        }

        val overview = JsonCodec.selfReportOverview(older.toString())

        val months = overview.people.flatMap(SelfReportPerson::months)
        assertTrue(months.all(SelfReportMonth::due))
        assertEquals(setOf(LocalDate.parse("2026-11-01"), LocalDate.parse("2026-12-01")), months.mapNotNull(SelfReportMonth::dueFrom).toSet())
        assertEquals(8, months.count { it.dueFrom != null })
    }

    @Test
    fun `malformed due months are rejected`() {
        listOf(
            """{"month": 3, "year": 2030, "due": "yes", "dueFrom": "2030-04-01", "report": null}""",
            """{"month": 3, "year": 2030, "due": null, "dueFrom": "2030-04-01", "report": null}""",
            """{"month": 3, "year": 2030, "due": false, "dueFrom": "2030-4-1", "report": null}""",
            """{"month": 3, "year": 2030, "due": false, "dueFrom": 20300401, "report": null}""",
            // WordPress never asks for a month without saying from when.
            """{"month": 3, "year": 2030, "due": true, "dueFrom": null, "report": null}""",
        ).forEach { month ->
            val raw = """{"people": [{"participantId": "parent", "displayName": "Ruth Moyo", "isSelf": true, "pioneerStatus": "none",
                "isContinuousAuxiliary": false, "reports": [$month]}]}"""
            assertThrows(month, IllegalArgumentException::class.java) { JsonCodec.selfReportOverview(raw) }
        }
    }

    @Test
    fun `malformed report forms are rejected`() {
        listOf(
            // The phone's own publisher must come first.
            """{"people": [${person("child", false, "none")}, ${person("parent", true, "none")}]}""",
            """{"people": [${person("parent", true, "none")}, ${person("parent", false, "none")}]}""",
            """{"people": [${person("parent", true, "auxiliary")}]}""",
            """{"people": [${person("parent", true, "none", report = """{"sharedInMinistry": true, "bibleStudies": 0, "auxiliaryPioneer": false, "hours": "12", "remarks": null, "sentBy": "you", "locked": false}""")}]}""",
            """{"people": [${person("parent", true, "none", report = """{"sharedInMinistry": true, "bibleStudies": 0, "auxiliaryPioneer": false, "hours": null, "remarks": null, "sentBy": "secretary", "locked": false}""")}]}""",
            """{"people": [${person("parent", true, "none", report = """{"sharedInMinistry": true, "bibleStudies": 1000, "auxiliaryPioneer": false, "hours": null, "remarks": null, "sentBy": "you", "locked": false}""")}]}""",
            """{"people": []}""",
        ).forEach { raw ->
            assertThrows(raw, IllegalArgumentException::class.java) { JsonCodec.selfReportOverview(raw) }
        }
    }

    private fun findRepositoryFile(relativePath: String): Path {
        val start = Path.of(System.getProperty("user.dir")).toAbsolutePath()
        return generateSequence(start) { it.parent }
            .map { it.resolve(relativePath) }
            .firstOrNull { Files.isRegularFile(it) }
            ?: error("Could not find shared contract fixture: $relativePath")
    }

    private fun person(id: String, isSelf: Boolean, pioneer: String, report: String = "null"): String =
        """{"participantId": "$id", "displayName": "Name $id", "isSelf": $isSelf, "pioneerStatus": "$pioneer",
            "isContinuousAuxiliary": false, "reports": [{"month": 2, "year": 2030, "report": $report}, {"month": 3, "year": 2030, "report": null}]}"""
}

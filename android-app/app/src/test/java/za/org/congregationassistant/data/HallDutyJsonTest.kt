package za.org.congregationassistant.data

import org.junit.Assert.assertEquals
import org.junit.Assert.assertFalse
import org.junit.Assert.assertNull
import org.junit.Assert.assertThrows
import org.junit.Assert.assertTrue
import java.nio.file.Files
import java.nio.file.Path
import org.json.JSONObject
import org.junit.Test

class HallDutyJsonTest {
    private val fixture: JSONObject by lazy {
        val start = Path.of(System.getProperty("user.dir")).toAbsolutePath()
        val file = generateSequence(start) { it.parent }
            .map { it.resolve("contracts/fixtures/mobile-hall-duties-v2.json") }
            .firstOrNull(Files::isRegularFile)
            ?: error("Could not find the hall duties contract fixture")
        JSONObject(Files.readString(file))
    }

    private fun fixturePlan(): JSONObject = JSONObject(fixture.getJSONObject("plan").toString())

    @Test
    fun `the contract plan reads every congregation and who holds each duty`() {
        val parsed = JsonCodec.hallDutyPlan(fixture.getJSONObject("plan").toString())
        assertTrue(parsed.canEdit)
        assertEquals(1, parsed.ownGroupId)
        assertEquals("2026-10-12", parsed.thisWeek)
        assertEquals(
            listOf(HallCongregation(1, "Lakeside Demo Congregation"), HallCongregation(2, "Hillview Demo Congregation")),
            parsed.congregations,
        )
        assertEquals(HallDutyAssignee(groupId = 1, shared = false, label = "Group 1"), parsed.weeks[0].cleaning)
        assertEquals(
            HallDutyAssignee(groupId = null, shared = true, label = "Lakeside Demo Congregation", congregationId = 1),
            parsed.weeks[0].gardening,
        )
        assertEquals(2, parsed.weeks[1].cleaning?.congregationId)
        assertEquals(HallDutyAssignee(groupId = 3, shared = false, label = "Old group"), parsed.weeks[2].cleaning)
        assertNull(parsed.weeks[3].cleaning)
        assertNull(parsed.filled)
        // The old label stays for apps before 0.42.0; this app reads the list instead.
        assertEquals("Another congregation (update the app)", parsed.sharedCongregation)
        assertEquals(fixture.getJSONObject("limits").getInt("maxWeeks"), JsonCodec.MAX_HALL_DUTY_WEEKS)
        assertEquals(fixture.getJSONObject("limits").getInt("maxCongregations"), JsonCodec.MAX_HALL_CONGREGATIONS)
        assertEquals(fixture.getJSONObject("limits").getInt("maxPattern"), JsonCodec.MAX_HALL_DUTY_PATTERN)
        assertEquals(fixture.getJSONObject("limits").getInt("nameMaxChars"), JsonCodec.MAX_HALL_DUTY_LABEL_CHARS)
    }

    @Test
    fun `an older plugin without a congregation list still reads as one shared congregation`() {
        val parsed = JsonCodec.hallDutyPlan(plan())
        assertNull(parsed.congregations)
        assertNull(parsed.weeks[1].cleaning?.congregationId)
    }

    @Test
    fun `a malformed congregation list or congregation week is refused`() {
        val bad = listOf(
            fixturePlan().put("congregations", "Lakeside"),
            fixturePlan().put("congregations", org.json.JSONArray(List(5) { JSONObject().put("id", it + 1).put("name", "C$it") })),
            fixturePlan().put("congregations", org.json.JSONArray().put(JSONObject().put("id", 0).put("name", "A"))),
            fixturePlan().put("congregations", org.json.JSONArray().put(JSONObject().put("id", 256).put("name", "A"))),
            fixturePlan().put(
                "congregations",
                org.json.JSONArray().put(JSONObject().put("id", 1).put("name", "A")).put(JSONObject().put("id", 1).put("name", "B")),
            ),
            fixturePlan().put(
                "congregations",
                org.json.JSONArray().put(JSONObject().put("id", 1).put("name", "Lakeside")).put(JSONObject().put("id", 2).put("name", "lakeside")),
            ),
            fixturePlan().put("congregations", org.json.JSONArray().put(JSONObject().put("id", 1).put("name", " "))),
            fixturePlan().put("filled", -1),
            fixturePlan().also {
                it.getJSONArray("weeks").getJSONObject(0).getJSONObject("cleaning").put("congregationId", 1)
            },
            fixturePlan().also {
                it.getJSONArray("weeks").getJSONObject(0).getJSONObject("gardening").put("congregationId", 999)
            },
        )
        bad.forEach { raw -> assertThrows(IllegalArgumentException::class.java) { JsonCodec.hallDutyPlan(raw.toString()) } }
    }

    @Test
    fun `a congregation is sent as an object with its id`() {
        assertEquals(mapOf("congregationId" to 2), JsonCodec.hallDutyChoiceValue(HallDutyChoice.Congregation(2)))
        assertThrows(IllegalArgumentException::class.java) { JsonCodec.hallDutyChoiceValue(HallDutyChoice.Congregation(0)) }
    }

    private fun plan(
        weeks: String = """
            {"weekStart": "2026-10-12",
             "cleaning": {"groupId": 1, "shared": false, "label": "Group 1"},
             "gardening": {"groupId": 2, "shared": false, "label": "Group 2"}},
            {"weekStart": "2026-10-19",
             "cleaning": {"groupId": null, "shared": true, "label": "Riverton South"},
             "gardening": null}
        """,
        extra: String = "",
    ): String = """
        {
          "canEdit": true,
          "ownGroupId": 1,
          "thisWeek": "2026-10-12",
          "from": "2026-10-12",
          "sharedCongregation": "Riverton South",
          "groups": [{"id": 1, "label": "Group 1"}, {"id": 2, "label": "Group 2"}],
          "weeks": [$weeks]$extra
        }
    """.trimIndent()

    @Test
    fun `the plan reads groups, the shared congregation and unplanned duties`() {
        val parsed = JsonCodec.hallDutyPlan(plan())
        assertTrue(parsed.canEdit)
        assertEquals(1, parsed.ownGroupId)
        assertEquals("Riverton South", parsed.sharedCongregation)
        assertEquals(listOf(HallDutyGroup(1, "Group 1"), HallDutyGroup(2, "Group 2")), parsed.groups)
        assertEquals(HallDutyAssignee(groupId = 1, shared = false, label = "Group 1"), parsed.weeks[0].cleaning)
        assertEquals(HallDutyAssignee(groupId = null, shared = true, label = "Riverton South"), parsed.weeks[1].cleaning)
        assertNull(parsed.weeks[1].gardening)
        assertEquals(parsed.weeks[0].gardening, parsed.weeks[0].assignee(HallDuty.GARDENING))
    }

    @Test
    fun `a phone without a publisher has no group and newer fields are ignored`() {
        val parsed = JsonCodec.hallDutyPlan(
            plan(extra = """, "note": "from a newer plugin"""").replace("\"ownGroupId\": 1", "\"ownGroupId\": null"),
        )
        assertNull(parsed.ownGroupId)
        assertFalse(parsed.weeks.isEmpty())
    }

    @Test
    fun `a malformed plan is refused`() {
        val bad = listOf(
            plan().replace("\"canEdit\": true", "\"canEdit\": \"yes\""),
            plan().replace("\"thisWeek\": \"2026-10-12\"", "\"thisWeek\": \"2026-10-14\""),
            plan().replace("\"sharedCongregation\": \"Riverton South\"", "\"sharedCongregation\": \" \""),
            plan(weeks = """{"weekStart": "2026-10-12", "cleaning": {"groupId": 1, "shared": true, "label": "x"}, "gardening": null}"""),
            plan(weeks = """{"weekStart": "2026-10-12", "cleaning": {"groupId": 0, "shared": false, "label": "x"}, "gardening": null}"""),
            plan(weeks = """{"weekStart": "2026-10-12", "cleaning": null}"""),
            plan(weeks = """{"weekStart": "2026-10-12", "cleaning": null, "gardening": null}, {"weekStart": "2026-10-12", "cleaning": null, "gardening": null}"""),
            plan(weeks = """{"weekStart": "2026-10-12", "cleaning": {"groupId": 1, "shared": false, "label": "${"x".repeat(121)}"}, "gardening": null}"""),
            plan() + " trailing",
        )
        bad.forEach { raw -> assertThrows(IllegalArgumentException::class.java) { JsonCodec.hallDutyPlan(raw) } }
    }

    @Test
    fun `each choice has its request value and a save carries 1 to 60 different Mondays`() {
        assertNull(JsonCodec.hallDutyChoiceValue(HallDutyChoice.NotPlanned))
        assertEquals("shared", JsonCodec.hallDutyChoiceValue(HallDutyChoice.Shared))
        assertEquals(3, JsonCodec.hallDutyChoiceValue(HallDutyChoice.Group(3)))
        assertThrows(IllegalArgumentException::class.java) { JsonCodec.hallDutyChoiceValue(HallDutyChoice.Group(0)) }

        val week = HallDutyWeekChange("2026-10-12", HallDutyChoice.Group(1), HallDutyChoice.Shared)
        assertEquals(listOf(week), JsonCodec.checkedHallDutyChanges(listOf(week)))
        assertThrows(IllegalArgumentException::class.java) { JsonCodec.checkedHallDutyChanges(emptyList()) }
        assertThrows(IllegalArgumentException::class.java) { JsonCodec.checkedHallDutyChanges(listOf(week, week)) }
        assertThrows(IllegalArgumentException::class.java) {
            JsonCodec.checkedHallDutyChanges(listOf(week.copy(weekStart = "2026-10-14")))
        }
    }
}

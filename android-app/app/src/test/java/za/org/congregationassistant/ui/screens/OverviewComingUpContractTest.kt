package za.org.congregationassistant.ui.screens

import java.nio.file.Files
import java.nio.file.Path
import java.util.Locale
import org.json.JSONArray
import org.json.JSONObject
import org.junit.After
import org.junit.Assert.assertEquals
import org.junit.Assert.assertNull
import org.junit.Assert.assertTrue
import org.junit.Before
import org.junit.Test
import za.org.congregationassistant.data.JsonCodec
import za.org.congregationassistant.data.PublicTalk
import za.org.congregationassistant.data.toOverview

/**
 * The next part, the header without one, and the rows of Coming up in the cases the web app tests
 * against too, from the same answers of WordPress and through this app's own parsers.
 */
class OverviewComingUpContractTest {
    private val fixture =
        JSONObject(Files.readString(repositoryFile("contracts/fixtures/mobile-overview-coming-up-v1.json")))

    // This app does not know a livestream from the branch office yet (plugin 0.1.337).
    private val cases = fixture.getJSONArray("cases").objects().filterNot { it.optBoolean("livestream") }
    private val originalLocale = Locale.getDefault()

    @Before
    fun useEnglish() = Locale.setDefault(Locale.ENGLISH)

    @After
    fun restoreLocale() = Locale.setDefault(originalLocale)

    private fun JSONArray.objects(): List<JSONObject> = List(length(), ::getJSONObject)

    private fun JSONObject.text(key: String): String? = if (isNull(key)) null else getString(key)

    /** GET /assignments as the case has it: its items in the overview, and its own top-level keys. */
    private fun answer(case: JSONObject): JSONObject {
        val answer = JSONObject(fixture.getJSONObject("answer").toString())
        val items = case.getJSONArray("items").let { names -> List(names.length(), names::getString) }
        answer.getJSONObject("overview").put("items", JSONArray(items.map(fixture.getJSONObject("items")::getJSONObject)))
        case.getJSONObject("replace").let { replace -> replace.keys().forEach { answer.put(it, replace.get(it)) } }
        return answer
    }

    /** This app reads the next talk from the schedule, which says more about it. */
    private fun nextTalk(answer: JSONObject): PublicTalk? {
        val talk = answer.optJSONObject("nextPublicTalk") ?: return null
        val schedule = JSONObject()
            .put("from", "2027-01-11")
            .put("to", "2027-02-21")
            .put("weeks", JSONArray())
            .put("serviceAssignments", JSONArray())
            .put("publicTalks", JSONArray(listOf(JSONObject(talk.toString()).put("status", "planned").put("rowVersion", 1))))
        return requireNotNull(JsonCodec.schedule(schedule.toString()).publicTalks.single())
    }

    private class Shown(
        val nextPart: String?,
        val rows: List<ComingUpItem>,
        val first: List<ComingUpItem>,
        val header: OverviewHeaderText?,
        val headerWithPart: OverviewHeaderText?,
        val texts: Map<String, ComingUpRowText>,
    )

    private fun shown(case: JSONObject): Shown {
        val answer = answer(case)
        val assignments = JsonCodec.ownAssignments(answer.toString())
        val overview = assignments.toOverview()
        val today = overview.referenceDate
        val plan = JsonCodec.hallDutyPlan(
            JSONObject(fixture.getJSONObject("hallDuties").toString()).put("ownGroupId", case.getInt("ownGroupId")).toString(),
        )
        val administrator = case.getString("page") == "administrator"
        val canOffer = case.getBoolean("canOffer")
        val headerPart = overview.nextActive.takeUnless { administrator }
        val talk = nextTalk(answer)
        val rows = comingUpItems(
            today = today,
            overview = overview,
            headerPart = headerPart,
            nextPublicTalk = if (administrator) ownWeekTalk(talk, overview, canOffer) else talk,
            fieldServiceMeetings = overviewFieldServiceMeetings(assignments, today),
            witnessingShifts = overviewWitnessingShifts(assignments, today),
            groupVisits = overviewGroupVisits(assignments, today),
            specialEvents = overviewSpecialEvents(assignments, today),
            shepherdingVisits = overviewShepherdingVisits(assignments, today),
            hallDutyWeeks = ownHallDutyWeeks(plan, today),
        )
        return Shown(
            nextPart = overview.nextActive?.stableId,
            rows = rows,
            first = comingUpFirstRows(rows, today, overview.nextActive),
            header = overviewHeaderWithoutPart(rows, today).takeIf { !administrator && headerPart == null },
            headerWithPart = headerPart?.let(::overviewHeaderWithPart),
            texts = rows.associate { it.key to comingUpRowText(it, today, canOffer) },
        )
    }

    private fun ComingUpItem.sharedKind(): Pair<String, String> = when (this) {
        is ComingUpItem.Part -> "part" to occurrence.stableId
        is ComingUpItem.Talk -> "talk" to talk.id
        is ComingUpItem.HallDutyWeek -> "hallDuty" to week.weekStart
        is ComingUpItem.ServiceMeeting -> "fieldServiceMeeting" to meeting.key
        is ComingUpItem.WitnessingShift -> "witnessingShift" to "${shift.shiftId}|${shift.date}"
        is ComingUpItem.Event -> "specialEvent" to event.id
        is ComingUpItem.GroupVisit -> "groupVisit" to visit.id
        is ComingUpItem.ShepherdingVisit -> "shepherdingVisit" to visit.id
        // Only this app has it, and none of the shared cases gives it one.
        is ComingUpItem.MidweekMeeting -> "midweekMeeting" to meeting.week.id
    }

    @Test
    fun `the next part and the rows are those of the shared cases, and so are the ones that show at first`() {
        assertTrue(cases.size >= 23)
        cases.forEach { case ->
            val name = case.getString("name")
            val expected = case.getJSONObject("expected")
            val shown = shown(case)
            assertEquals(name, expected.text("nextPart"), shown.nextPart)
            assertEquals(
                name,
                expected.getJSONArray("rows").objects().map { row ->
                    listOf(row.getString("kind"), row.getString("id"), row.text("date"), row.getBoolean("first").toString())
                },
                shown.rows.map { item ->
                    val (kind, id) = item.sharedKind()
                    listOf(kind, id, item.date?.toString(), (item in shown.first).toString())
                },
            )
            assertEquals(name, expected.getBoolean("seeAll"), shown.first.size < shown.rows.size)
        }
    }

    @Test
    fun `the words are those of the shared cases`() {
        var compared = 0
        var ownCompared = 0
        var flagsCompared = 0
        cases.forEach { case ->
            val shown = shown(case)
            case.getJSONObject("expected").getJSONArray("rows").objects().zip(shown.rows).forEach { (row, item) ->
                val text = shown.texts.getValue(item.key)
                if (row.has("title")) assertEquals(case.getString("name"), row.getString("title"), text.title)
                if (row.has("line")) {
                    // "{09:30}" is that time as the app writes it; this one writes it as WordPress sends it.
                    assertEquals(case.getString("name"), row.getString("line").replace(Regex("""\{(\d\d:\d\d)\}"""), "$1"), text.line)
                    compared += 1
                }
                if (row.has("own")) {
                    assertEquals("${case.getString("name")}: ${row.getString("id")}", row.getBoolean("own"), text.own)
                    ownCompared += 1
                }
                if (row.has("flags")) {
                    val flags = row.getJSONArray("flags").let { sent -> List(sent.length(), sent::getString) }
                    assertEquals("${case.getString("name")}: ${row.getString("id")}", flags, text.flags.map(ComingUpFlag::label))
                    flagsCompared += 1
                }
            }
        }
        assertTrue(compared >= 25)
        assertTrue(ownCompared >= 9)
        assertTrue(flagsCompared >= 3)
    }

    @Test
    fun `the header calls the next part what the shared cases call it`() {
        var compared = 0
        cases.forEach { case ->
            val header = case.getJSONObject("expected").optJSONObject("header")?.takeIf { it.has("part") }
            val shown = shown(case).headerWithPart
            assertEquals(case.getString("name"), header != null, shown != null)
            if (header == null || shown == null) return@forEach
            assertEquals(header.getString("eyebrow"), shown.eyebrow)
            if (header.has("title")) {
                assertEquals(
                    case.getString("name"),
                    header.getString("title") to header.getString("details"),
                    shown.title to shown.line,
                )
                compared += 1
            }
        }
        assertTrue(compared >= 5)
    }

    @Test
    fun `the header without a next part says what the shared cases say`() {
        var without = 0
        cases.forEach { case ->
            val name = case.getString("name")
            val header = case.getJSONObject("expected").optJSONObject("header")
            val shown = shown(case).header
            if (header == null || header.has("part")) {
                assertNull(name, shown)
            } else {
                without += 1
                assertEquals(
                    name,
                    OverviewHeaderText(header.getString("eyebrow"), header.getString("title"), header.getString("line")),
                    shown,
                )
            }
        }
        assertTrue(without >= 5)
    }

    private fun repositoryFile(relativePath: String): Path {
        val start = Path.of(System.getProperty("user.dir")).toAbsolutePath()
        return generateSequence(start) { it.parent }.map { it.resolve(relativePath) }.first(Files::exists)
    }
}

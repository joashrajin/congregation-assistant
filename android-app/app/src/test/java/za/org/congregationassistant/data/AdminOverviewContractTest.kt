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

/** GET /overview/admin, against the fixture the plugin's own tests read. */
class AdminOverviewContractTest {
    private val fixture = JSONObject(Files.readString(repositoryFile("contracts/fixtures/mobile-admin-overview-v1.json")))

    private fun decode(name: String, change: JSONObject.() -> Unit = {}): AdminOverview =
        JsonCodec.adminOverview(JSONObject(fixture.getJSONObject(name).toString()).apply(change).toString())

    @Test
    fun `every answer of the fixture is read`() {
        assertEquals(
            AdminOverview(
                reports = AdminOverviewReports(month = 12, year = 2029, received = 61, expected = 79),
                attendance = AdminOverviewAttendance(
                    toEnter = 1,
                    latestDate = LocalDate.of(2030, 1, 6),
                    latestWeekStart = LocalDate.of(2029, 12, 31),
                ),
                noticesShowing = 3,
                noticesWaiting = 1,
            ),
            decode("administrator"),
        )
        assertEquals(18, decode("administrator").reports?.missing)

        val nothingToDo = decode("nothingToDo")
        assertEquals(0, nothingToDo.reports?.missing)
        assertEquals(AdminOverviewAttendance(toEnter = 0, latestDate = null, latestWeekStart = null), nothingToDo.attendance)
        assertEquals(0, nothingToDo.noticesShowing)
        assertEquals(0, nothingToDo.noticesWaiting)
    }

    @Test
    fun `how many notices wait is known only to who approves them`() {
        // Another administrator, and an older plugin, get only the notices showing.
        val overseer = decode("groupOverseer")
        assertEquals(fixture.getJSONObject("groupOverseer").getJSONObject("notices").getInt("showing"), overseer.noticesShowing)
        assertNull(overseer.noticesWaiting)

        // One of the two that cannot be trusted does not take the other away.
        fun notices(change: JSONObject.() -> Unit) = decode("administrator") { getJSONObject("notices").change() }
        listOf(notices { put("waiting", -1) }, notices { put("waiting", "1") }, notices { put("waiting", JSONObject.NULL) }).forEach {
            assertNull(it.noticesWaiting)
            assertEquals(3, it.noticesShowing)
        }
        val waiting = notices { remove("showing") }
        assertNull(waiting.noticesShowing)
        assertEquals(1, waiting.noticesWaiting)
        assertNull(decode("administrator") { remove("notices") }.noticesWaiting)
    }

    @Test
    fun `a block that is left out is unknown, never zero`() {
        val groupOverseer = decode("groupOverseer")
        assertEquals(3, groupOverseer.reports?.missing)
        assertNull(groupOverseer.attendance)

        val neither = decode("neitherReportsNorAttendance")
        assertNull(neither.reports)
        assertNull(neither.attendance)
        assertEquals(2, neither.noticesShowing)

        assertEquals(AdminOverview(), decode("nothingReadable"))
    }

    @Test
    fun `a block that cannot be trusted is unknown, and the others still count`() {
        fun reports(change: JSONObject.() -> Unit) = decode("administrator") { getJSONObject("reports").change() }
        fun attendance(change: JSONObject.() -> Unit) = decode("administrator") { getJSONObject("attendance").change() }

        listOf(
            reports { put("received", 80) },
            reports { put("received", -1) },
            reports { put("expected", "79") },
            reports { put("month", 13) },
            reports { remove("year") },
            decode("administrator") { put("reports", 18) },
            decode("administrator") { put("reports", JSONObject.NULL) },
        ).forEach { answer ->
            assertNull(answer.reports)
            assertEquals(1, answer.attendance?.toEnter)
            assertEquals(3, answer.noticesShowing)
        }
        listOf(
            attendance { put("toEnter", -1) },
            attendance { put("toEnter", 0) },
            attendance { put("latestDate", JSONObject.NULL) },
            attendance { put("latestDate", "Sunday") },
            // The page opens on a Monday, and on the week of the meeting it names.
            attendance { put("latestWeekStart", "2030-01-01") },
            attendance { put("latestWeekStart", "2029-12-24") },
        ).forEach { answer ->
            assertNull(answer.attendance)
            assertEquals(18, answer.reports?.missing)
        }
        assertNull(decode("administrator") { put("notices", JSONObject().put("showing", 1.5)) }.noticesShowing)
        assertThrows(IllegalArgumentException::class.java) { decode("administrator") { put("contractVersion", 2) } }
    }

    @Test
    fun `the app asks the fixture's route`() {
        val route = fixture.getJSONObject("route")
        val client = Files.readString(
            repositoryFile("android-app/app/src/main/java/za/org/congregationassistant/data/MobileApiClient.kt"),
        )
        assertTrue(
            client.contains("authenticatedJson(method = \"${route.getString("method")}\", route = \"${route.getString("path")}\", decode = JsonCodec::adminOverview)"),
        )
        // The numbers are read again on every start: nothing of them is kept on the phone.
        val snapshots = Files.readString(
            repositoryFile("android-app/app/src/main/java/za/org/congregationassistant/data/OfflineSnapshotStore.kt"),
        )
        assertFalse(snapshots.contains("adminOverview", ignoreCase = true))
    }

    @Test
    fun `a schedule part says whether another overseer handles it`() {
        val cards = JSONObject(Files.readString(repositoryFile("contracts/fixtures/mobile-overview-meeting-cards-v1.json")))
        val answer = cards.getJSONObject("schedules").getJSONObject("coordinator")
        val sent = answer.getJSONArray("weeks").let { weeks -> List(weeks.length(), weeks::getJSONObject) }.flatMap { week ->
            week.getJSONArray("parts").let { parts -> List(parts.length(), parts::getJSONObject) }
        }
        val read = JsonCodec.schedule(answer.toString()).weeks.flatMap(MeetingWeek::parts)
        assertEquals(sent.associate { it.getString("id") to it.getBoolean("delegated") }, read.associate { it.id to it.delegated })
        assertTrue(read.any(MeetingPart::delegated))

        // An older plugin does not say.
        sent.forEach { it.remove("delegated") }
        assertFalse(JsonCodec.schedule(answer.toString()).weeks.flatMap(MeetingWeek::parts).any(MeetingPart::delegated))
    }

    private fun repositoryFile(relativePath: String): Path {
        val start = Path.of(System.getProperty("user.dir")).toAbsolutePath()
        return generateSequence(start) { it.parent }.map { it.resolve(relativePath) }.first(Files::exists)
    }
}

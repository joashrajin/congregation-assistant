package za.org.congregationassistant.notifications

import java.nio.file.Files
import java.nio.file.Path
import org.json.JSONArray
import org.json.JSONObject
import org.junit.Assert.assertEquals
import org.junit.Assert.assertFalse
import org.junit.Assert.assertNotEquals
import org.junit.Assert.assertTrue
import org.junit.Test
import za.org.congregationassistant.data.CongregationMessage
import za.org.congregationassistant.data.JsonCodec

/** Which notices stand in "To do": the ones not opened on this phone as they are now. */
class OpenedNoticesTest {
    private val fixture =
        JSONObject(Files.readString(repositoryFile("contracts/fixtures/mobile-overview-notices-v1.json")))

    private fun JSONArray.objects(): List<JSONObject> = List(length(), ::getJSONObject)
    private fun JSONArray.strings(): List<String> = List(length(), ::getString)

    /** What the notices of a step are in WordPress's answer, read by this app. */
    private fun showing(step: JSONObject): List<CongregationMessage> {
        val notices = step.getJSONArray("showing").objects().map { entry ->
            val notice = JSONObject(fixture.getJSONObject("notices").getJSONObject(entry.getString("notice")).toString())
            val change = entry.getJSONObject("change")
            change.keys().forEach { notice.put(it, change.get(it)) }
            notice
        }
        val answer = JSONObject().put("messages", JSONArray(notices)).put("canSend", false).put("version", "a".repeat(32))
        return JsonCodec.congregationMessages(answer.toString()).messages
    }

    private fun notice(name: String): CongregationMessage =
        showing(JSONObject().put("showing", JSONArray(listOf(JSONObject().put("notice", name).put("change", JSONObject()))))).single()

    @Test
    fun `what is to do is that of the shared cases, also after the app was closed`() {
        val cases = fixture.getJSONArray("cases").objects()
        assertTrue(cases.size >= 12)
        cases.forEach { case ->
            // As an older app left it: the ids alone.
            var saved = case.getJSONArray("savedIds").strings().toSet()
            case.getJSONArray("steps").objects().forEachIndexed { index, step ->
                val name = "${case.getString("name")}, step ${index + 1}"
                val showing = showing(step)
                var opened = openedNoticesNow(readOpenedNotices(saved), showing)
                val openedNow = openedNoticeIds(opened, showing)
                assertEquals(name, step.getJSONArray("toDo").strings(), showing.map { it.id }.filterNot(openedNow::contains))
                assertEquals(name, step.getJSONArray("remembered").strings().toSet(), opened.keys)
                step.getJSONArray("open").strings().forEach { id ->
                    opened = opened + (id to noticeFingerprint(showing.single { it.id == id }))
                }
                saved = savedOpenedNotices(opened)
            }
        }
    }

    @Test
    fun `an id from an older app counts as opened on the saved copy, before WordPress has answered`() {
        val opened = readOpenedNotices(setOf("notice-1"))
        assertEquals(mapOf("notice-1" to ""), opened)
        assertEquals(setOf("notice-1"), openedNoticeIds(opened, listOf(notice("memorial"), notice("letter"))))
        assertEquals("nothing is learned from a copy", setOf("notice-1"), savedOpenedNotices(opened))
    }

    @Test
    fun `a notice that is only a document, opened in an app from before 0_95_0, is not new again after the update`() {
        val read = notice("memorial").copy(title = "Letter", body = "See the attached file.")
        assertEquals(noticeFingerprint(read), noticeFingerprint(read.copy(body = "")))
    }

    @Test
    fun `none of the words are kept, and the same words in another place are not the same notice`() {
        val memorial = notice("memorial")
        val saved = savedOpenedNotices(mapOf(memorial.id to noticeFingerprint(memorial))).single()
        assertTrue(saved, saved.matches(Regex("notice-1 [0-9a-f]{16}")))
        assertFalse(saved.contains("Memorial"))
        assertNotEquals(
            noticeFingerprint(memorial.copy(title = "Memorial", body = "At 18:00")),
            noticeFingerprint(memorial.copy(title = "", body = "Memorial At 18:00")),
        )
    }

    @Test
    fun `only WordPress's answer changes what is remembered, and opening one takes its notification away`() {
        val source = Files.readString(
            repositoryFile("android-app/app/src/main/java/za/org/congregationassistant/notifications/CongregationMessageNotifications.kt"),
        )
        fun body(start: String): String {
            assertTrue(start, source.contains(start))
            return source.substringAfter(start).substringBefore("\n    }\n")
        }
        assertTrue(body("fun record(").contains("openedNoticesNow(opened(deviceId), showing)"))
        assertEquals(1, Regex("openedNoticesNow\\(").findAll(source).count())
        val open = body("    fun open(context: Context")
        val inOrder = listOf(".open(deviceId, message)", "publisher.cancel(message.id)", "publisher.publishSummary(").map(open::indexOf)
        assertTrue(inOrder.toString(), inOrder.all { it >= 0 } && inOrder == inOrder.sorted())
        assertTrue(open.contains("cancelled = setOf(message.id)"))
        assertTrue("without sound: nothing is posted again", open.contains("posted = emptySet()"))
    }

    private fun repositoryFile(relativePath: String): Path {
        val start = Path.of(System.getProperty("user.dir")).toAbsolutePath()
        return generateSequence(start) { it.parent }.map { it.resolve(relativePath) }.first(Files::exists)
    }
}

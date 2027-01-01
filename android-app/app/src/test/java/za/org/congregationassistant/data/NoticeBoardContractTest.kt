package za.org.congregationassistant.data

import java.nio.file.Files
import java.util.Base64
import kotlinx.coroutines.runBlocking
import org.json.JSONArray
import org.json.JSONObject
import org.junit.Assert.assertArrayEquals
import org.junit.Assert.assertEquals
import org.junit.Assert.assertFalse
import org.junit.Assert.assertNull
import org.junit.Assert.assertThrows
import org.junit.Assert.assertTrue
import org.junit.Test
import za.org.congregationassistant.ui.noticeRefusal
import za.org.congregationassistant.ui.showsOutdatedNotices

/** The notice board as contracts/fixtures/mobile-notice-board-v1.json has it, shared with the plugin and the web apps. */
class NoticeBoardContractTest {
    private val harness = MeetingsContractHarness("contracts/fixtures/mobile-notice-board-v1.json")
    private val fixture = harness.fixture
    private val sender = fixture.getJSONObject("sender")

    private fun strings(array: JSONArray) = List(array.length()) { array.getString(it) }

    @Test
    fun `the app reads the board as the plugin sends it`() {
        val board = JsonCodec.congregationMessages(sender.toString())
        val (letter, cleaning) = board.messages
        assertTrue(board.canSend && board.noticeBoard && board.attachmentsEnabled)
        assertTrue(board.canApprove && board.hasProposals)
        assertFalse(board.canPropose)
        assertEquals(listOf(NoticeGroupOption(4, "Group 3")), board.groups)
        assertEquals(NoticeAttachment("file-1", "Letter.pdf", "application/pdf", 24576L), letter.attachments.single())
        assertTrue(letter.forElders && letter.isPinned)
        assertTrue(cleaning.isStanding)
        assertEquals("Group 3", cleaning.audienceLabel)

        // A picture says how large it is drawn, and then its place is kept free; a size that makes no sense is none.
        val picture = fixture.getJSONObject("picture").getJSONObject("attachment")
        fun sized(width: Any?, height: Any?): Pair<Int, Int> {
            val board = harness.copy(sender)
            board.getJSONArray("messages").getJSONObject(0).getJSONArray("attachments")
                .put(0, harness.copy(picture).put("width", width).put("height", height))
            return JsonCodec.congregationMessages(board.toString()).messages[0].attachments.single().let { it.width to it.height }
        }
        assertEquals(1240 to 1560, sized(picture.get("width"), picture.get("height")))
        assertEquals(0 to 0, sized(null, null))
        assertEquals(0 to 0, sized(-5, 1_000_000_000))

        // A publisher's phone, and any plugin from before the notice board.
        val old = JsonCodec.congregationMessages(fixture.getJSONObject("olderApps").toString())
        assertFalse(old.noticeBoard)
        assertEquals(2, old.messages.size)
        // It has no notices for approval, so nothing asks for them.
        assertFalse(old.canPropose || old.canApprove || old.hasProposals)

        // A kind of file a later plugin may add is left out; the notice still shows.
        val later = harness.copy(sender)
        later.getJSONArray("messages").getJSONObject(0).getJSONArray("attachments").getJSONObject(0).put("mimeType", "text/csv")
        assertTrue(JsonCodec.congregationMessages(later.toString()).messages[0].attachments.isEmpty())
    }

    @Test
    fun `a reader's answer names no groups, and their board does not take that for an old plugin`() {
        // As WordPress sends it to a phone that cannot post.
        val answer = harness.copy(sender).put("canSend", false)
        val sent = strings(fixture.getJSONArray("publisherKeys")).toSet()
        (answer.keys().asSequence().toSet() - sent).forEach(answer::remove)
        val board = JsonCodec.congregationMessages(answer.toString())
        assertEquals(sent, answer.keys().asSequence().toSet())
        assertEquals(listOf("notice-1", "notice-2"), board.messages.map { it.id })
        assertFalse(board.canSend || board.noticeBoard)
        assertFalse(board.canPropose || board.canApprove || board.hasProposals)

        // So only the page of those who post may ask for a newer plugin.
        fun page(name: String) = Files.readString(
            MeetingsContractHarness.findRepositoryFile("android-app/app/src/main/java/za/org/congregationassistant/ui/screens/$name.kt"),
        )
        assertFalse(page("NoticeBoardScreen").contains("MESSAGES_UPDATE_MESSAGE"))
        assertTrue(page("MessagesScreen").substringAfter("fun SendMessageScreen(").contains("MESSAGES_UPDATE_MESSAGE"))
    }

    @Test
    fun `an elder's answer says that they may send notices for approval, and is otherwise a reader's`() {
        val keys = strings(fixture.getJSONArray("elderKeys")).toSet()
        assertEquals(setOf("canPropose", "textOptional"), keys - strings(fixture.getJSONArray("publisherKeys")).toSet())
        val answer = harness.copy(sender).put("canSend", false).put("canPropose", true)
        (answer.keys().asSequence().toSet() - keys).forEach(answer::remove)
        val board = JsonCodec.congregationMessages(answer.toString())
        assertTrue(board.canPropose && board.hasProposals && board.textOptional)
        // Posting at once, pinning and turning off stay with who approves.
        assertFalse(board.canSend || board.canApprove || board.noticeBoard)

        // Only a plain yes counts, and anything else never costs the person the notices.
        listOf("true", 1, JSONObject.NULL).forEach { unclear ->
            val read = JsonCodec.congregationMessages(harness.copy(answer).put("canPropose", unclear).put("canApprove", unclear).toString())
            assertFalse(read.hasProposals)
            assertEquals(2, read.messages.size)
        }
    }

    @Test
    fun `the app's limits are the plugin's`() {
        val limits = fixture.getJSONObject("limits")
        assertEquals(limits.getInt("messages"), MAX_CONGREGATION_MESSAGES)
        assertEquals(limits.getInt("titleChars"), MAX_CONGREGATION_MESSAGE_TITLE_CHARS)
        assertEquals(limits.getInt("bodyChars"), MAX_CONGREGATION_MESSAGE_CHARS)
        assertEquals(limits.getLong("fileBytes"), MAX_NOTICE_FILE_BYTES)
        assertEquals(limits.getLong("filesTotalBytes"), MAX_NOTICE_FILES_TOTAL_BYTES)
        assertEquals(strings(limits.getJSONArray("fileTypes")).toSet(), NOTICE_FILE_TYPES)
    }

    @Test
    fun `every request is one the plugin takes`() = runBlocking {
        val requests = mutableListOf<MobileHttpRequest>()
        val client = harness.client(requests) { MobileHttpResponse(if (it.method == "POST") 201 else 200, sender.toString()) }
        val post = fixture.getJSONObject("postRequest")
        val draft = NoticeDraft(
            title = " Letter from the\nbranch ",
            body = "Please read the letter.\r\nIt is about the convention.",
            category = "letters",
            isPinned = true,
            expiryDays = 14,
            audienceType = "elders",
            audienceGroupId = 4,
        )
        val files = listOf(
            NoticeFile("Brief “één”.pdf", "application/pdf", ByteArray(1000) { it.toByte() }),
            NoticeFile("b.png", "image/png", byteArrayOf(1, 2)),
        )

        assertEquals(listOf("notice-1", "notice-2"), client.messages().messages.map { it.id })
        client.sendNotice(draft, emptyList())
        client.sendNotice(draft, files)
        val revision = sender.getJSONArray("messages").getJSONObject(0).getString("revision")
        client.addNoticeFile("notice-1", files[1], revision)
        client.updateNotice("notice-1", draft.copy(expiryDays = null, isPinned = null, revision = revision))
        client.removeNoticeFile("notice-1", "file-1")

        val board = "?board=1"
        assertEquals(harness.url("list") + board, requests[0].url)
        assertEquals(harness.url("post") + board, requests[1].url)
        assertEquals(MeetingsContractHarness.canonical(post), String(requests[1].body, Charsets.UTF_8))

        val withFiles = JSONObject(String(requests[2].body, Charsets.UTF_8))
        assertTrue(strings(harness.route("post").getJSONArray("bodyKeys")).containsAll(withFiles.keys().asSequence().toList()))
        val sent = withFiles.getJSONArray("attachments")
        assertEquals(2, sent.length())
        files.forEachIndexed { index, file ->
            assertEquals(file.fileName, sent.getJSONObject(index).getString("fileName"))
            assertEquals(file.mimeType, sent.getJSONObject(index).getString("mimeType"))
            assertArrayEquals(file.bytes, Base64.getDecoder().decode(sent.getJSONObject(index).getString("contentBase64")))
        }
        assertEquals(post.getString("body"), withFiles.getString("body"))

        harness.assertWrite(
            requests[3],
            "addFile",
            JSONObject().put("fileName", "b.png").put("mimeType", "image/png").put("contentBase64", "AQI=").put("revision", revision),
            id = "notice-1",
        )
        // Without expiryDays the notice keeps its end date, and without isPinned its pin.
        val change = harness.copy(post).apply {
            remove("expiryDays")
            remove("isPinned")
            put("revision", revision)
        }
        harness.assertWrite(requests[4], "change", change, id = "notice-1")
        assertEquals("DELETE", requests[5].method)
        assertEquals(harness.url("list") + "/notice-1/attachments/file-1", requests[5].url)
    }

    @Test
    fun `a change names the notice it was made on only when the plugin does`() = runBlocking {
        val board = JsonCodec.congregationMessages(sender.toString())
        assertEquals(List(2) { sender.getJSONArray("messages").getJSONObject(it).getString("revision") }, board.messages.map { it.revision })
        // A plugin before 0.1.318 gives none, and refuses a key it does not know.
        val older = harness.copy(sender)
        repeat(2) { older.getJSONArray("messages").getJSONObject(it).remove("revision") }
        older.getJSONArray("messages").getJSONObject(1).put("revision", JSONObject.NULL)
        assertEquals(listOf(null, null), JsonCodec.congregationMessages(older.toString()).messages.map { it.revision })
        val requests = mutableListOf<MobileHttpRequest>()
        val client = harness.client(requests) { MobileHttpResponse(if (it.method == "POST") 201 else 200, older.toString()) }
        client.updateNotice("notice-1", NoticeDraft(title = "Letter", body = "Read it."))
        client.addNoticeFile("notice-1", NoticeFile("b.png", "image/png", byteArrayOf(1, 2)), null)
        requests.forEach { assertFalse(JSONObject(String(it.body, Charsets.UTF_8)).has("revision")) }

        // The refusal is WordPress's own sentence, and the app reads the board again.
        val stale = fixture.getJSONObject("staleChange")
        val refused = ApiException(stale.getInt("status"), stale.getString("code"), "Someone changed this notice.")
        assertTrue(refused.showsOutdatedNotices())
        assertEquals("Someone changed this notice.", noticeRefusal(refused))
        assertEquals("It has gone.", noticeRefusal(ApiException(404, "clm_not_found", "It has gone.")))
        assertNull(noticeRefusal(ApiException(409, "clm_too_many_messages", "The board is full.")))
        assertFalse(ApiException(409, "clm_too_many_messages", "The board is full.").showsOutdatedNotices())
        // A list from before WordPress was updated has no revisions: it is read again too.
        val unnamed = ApiException(400, "clm_revision_required", "Reload this page.")
        assertTrue(unnamed.showsOutdatedNotices())
        assertTrue(noticeRefusal(unnamed).orEmpty().startsWith("Nothing was saved, because this list was out of date."))
    }

    /** The board with the notice of the fixture that is only a title and a file, as [change] leaves it. */
    private fun boardWithDocumentOnly(change: JSONObject.() -> Unit = {}): JSONObject = harness.copy(sender).apply {
        getJSONArray("messages").put(harness.copy(fixture.getJSONObject("documentOnly").getJSONObject("message")).apply(change))
    }

    @Test
    fun `a notice that is only a title and a file has no text, also in the saved copy`() {
        val answer = boardWithDocumentOnly().toString()
        val board = JsonCodec.congregationMessages(answer)
        assertTrue(board.textOptional)
        val notice = board.messages.last()
        assertEquals("Announcements for January" to "", notice.title to notice.body)
        assertEquals("PDF document", notice.textOrFiles)
        assertEquals("Please read the letter.\nIt is about the convention.", board.messages.first().body)

        val saved = JsonCodec.congregationMessages(JsonCodec.messagesForSavedCopy(answer))
        assertEquals(notice, saved.messages.last())
        assertTrue(saved.textOptional)

        // Only a plain yes says that nobody wrote the text.
        listOf("true", 1, false, JSONObject.NULL).forEach { unclear ->
            val read = JsonCodec.congregationMessages(boardWithDocumentOnly { put("noText", unclear) }.toString())
            assertEquals("See the attached file.", read.messages.last().body)
        }
        listOf<JSONObject.() -> Unit>({ put("body", "") }, { remove("body") }).forEach { emptied ->
            assertThrows(IllegalArgumentException::class.java) {
                JsonCodec.congregationMessages(boardWithDocumentOnly { remove("noText"); emptied() }.toString())
            }
        }
        // An older plugin has no such key: there every notice needs a text.
        assertFalse(JsonCodec.congregationMessages(harness.copy(sender).apply { remove("textOptional") }.toString()).textOptional)
        assertFalse(JsonCodec.congregationMessages(harness.copy(sender).put("textOptional", "true").toString()).textOptional)
    }

    @Test
    fun `a notice without a text is sent with its file, and never without one`() = runBlocking {
        val documentOnly = fixture.getJSONObject("documentOnly")
        val requests = mutableListOf<MobileHttpRequest>()
        val client = harness.client(requests) {
            MobileHttpResponse(if (it.method == "POST") 201 else 200, boardWithDocumentOnly().toString())
        }
        val draft = NoticeDraft(title = "Announcements for January", body = " \n", category = "letters", expiryDays = 31)
        val file = NoticeFile("Announcements.pdf", "application/pdf", "%PDF-1.7\n%%EOF".toByteArray())
        assertThrows(IllegalArgumentException::class.java) { runBlocking { client.sendNotice(draft, emptyList()) } }
        assertTrue(requests.isEmpty())

        client.sendNotice(draft, listOf(file))
        val post = documentOnly.getJSONObject("postRequest")
        assertEquals(MeetingsContractHarness.canonical(post), MeetingsContractHarness.canonical(JSONObject(String(requests[0].body, Charsets.UTF_8))))

        // The file is on the notice that is changed, so none goes with it.
        client.updateNotice("notice-3", draft.copy(expiryDays = null, isPinned = null, revision = "3".repeat(32)))
        val change = harness.copy(post).apply {
            listOf("attachments", "expiryDays", "isPinned").forEach(::remove)
            put("revision", "3".repeat(32))
        }
        harness.assertWrite(requests[1], "change", change, id = "notice-3")

        // WordPress says what is missing. A file that the board on this phone still shows is gone, so it is read again.
        listOf("noTextAndNoFile", "lastFile").map(documentOnly::getJSONObject).forEach { refusal ->
            val refused = ApiException(refusal.getInt("status"), refusal.getString("code"), "From WordPress.")
            assertEquals("From WordPress.", refused.userMessage)
            assertNull(noticeRefusal(refused))
            assertTrue(refused.showsOutdatedNotices())
        }
    }

    @Test
    fun `pinning and turning off go to their own routes`() = runBlocking {
        val requests = mutableListOf<MobileHttpRequest>()
        val client = harness.client(requests) { MobileHttpResponse(200, sender.toString()) }
        client.setNoticePinned("notice-2", true)
        client.turnOffNotice("notice-2")
        harness.assertWrite(requests[0], "pin", JSONObject().put("pinned", true), id = "notice-2")
        assertEquals(harness.url("turnOff", "notice-2") + "?board=1", requests[1].url)
        assertThrows(IllegalArgumentException::class.java) { runBlocking { client.turnOffNotice("../x") } }
        assertEquals(2, requests.size)
    }

    @Test
    fun `the background check is unsigned and spends nothing`() = runBlocking {
        val requests = mutableListOf<MobileHttpRequest>()
        val client = harness.client(requests) { MobileHttpResponse(200, """{"version":"${"a".repeat(32)}"}""") }
        assertEquals("a".repeat(32), client.messagesVersion("https://example.org/wp-json/clm-mobile/v1"))
        assertEquals("GET", requests.single().method)
        assertEquals(harness.url("version"), requests.single().url)
        assertTrue(requests.single().headers.isEmpty())
    }

    @Test
    fun `a file is accepted only whole and of its own type`() = runBlocking {
        val file = NoticeAttachment("file-1", "Accounts / June.PDF", "application/pdf", 4L)
        val requests = mutableListOf<MobileHttpRequest>()
        var answer = MobileBinaryHttpResponse(200, "%PDF".toByteArray(), "application/pdf")
        val client = harness.client(requests, binary = { answer }) { error("Not a JSON request") }

        val opened = client.noticeFile("notice-1", file)
        assertEquals("Accounts   June.pdf", opened.fileName)
        assertArrayEquals("%PDF".toByteArray(), opened.bytes)
        assertEquals("GET", requests.single().method)
        assertEquals(harness.url("list") + "/notice-1/attachments/file-1", requests.single().url)
        assertEquals("application/pdf", requests.single().accept)
        assertEquals(MAX_NOTICE_FILE_BYTES.toInt(), requests.single().maxResponseBytes)

        listOf(
            MobileBinaryHttpResponse(200, "%PD".toByteArray(), "application/pdf"),
            MobileBinaryHttpResponse(200, "%PDF".toByteArray(), "text/html"),
        ).forEach {
            answer = it
            assertThrows(ApiException::class.java) { runBlocking { client.noticeFile("notice-1", file) } }
            assertTrue("The refused bytes are wiped.", it.body.all { byte -> byte == 0.toByte() })
        }
    }

    @Test
    fun `a file's name can never leave the shared folder`() {
        fun name(from: String, type: String = "application/pdf") = noticeFileShareName(NoticeAttachment("f", from, type, 1L))
        assertEquals("Letter.pdf", name("Letter.pdf"))
        assertEquals("photo.jpg", name("photo.jpeg", "image/jpeg"))
        assertEquals("etc passwd.pdf", name("../../etc/passwd.x"))
        assertEquals("file.pdf", name("...."))
        listOf("Letter.pdf", "../../etc/passwd.x", "😀".repeat(100) + ".pdf", ".hidden.pdf", "a\u0000b.pdf", "no extension").forEach {
            assertTrue(it, isNoticeFileName(name(it)))
        }
        listOf("../x.pdf", ".x.pdf", "a/b.pdf", "a\\b.pdf", "x.exe", "x", "a".repeat(200) + ".pdf").forEach {
            assertFalse(it, isNoticeFileName(it))
        }
    }
}

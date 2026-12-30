package za.org.congregationassistant.data

import java.io.File
import java.io.IOException
import kotlinx.coroutines.runBlocking
import org.json.JSONArray
import org.json.JSONObject
import org.junit.Assert.assertArrayEquals
import org.junit.Assert.assertEquals
import org.junit.Assert.assertFalse
import org.junit.Assert.assertNotEquals
import org.junit.Assert.assertNull
import org.junit.Assert.assertSame
import org.junit.Assert.assertThrows
import org.junit.Assert.assertTrue
import org.junit.Test
import za.org.congregationassistant.ui.isMissingRoute
import za.org.congregationassistant.ui.mayHaveBeenSaved
import za.org.congregationassistant.ui.noticeRefusal
import za.org.congregationassistant.ui.showsOutdatedNotices

/** Notices that wait for approval, as contracts/fixtures/mobile-notice-proposals-v1.json has them, shared with the plugin and the web apps. */
class NoticeProposalsContractTest {
    private val harness = MeetingsContractHarness("contracts/fixtures/mobile-notice-proposals-v1.json")
    private val fixture = harness.fixture

    private fun read(json: JSONObject): NoticeProposals = JsonCodec.noticeProposals(json.toString())

    /** The approver's answer with [change] made to one of what waits: 0 is a new notice, 1 a change. */
    private fun approver(index: Int = 0, change: JSONObject.() -> Unit): NoticeProposals =
        read(harness.copy(fixture.getJSONObject("approver")).apply { getJSONArray("waiting").getJSONObject(index).change() })

    private val cleaning = NoticeDraft(
        title = " Hall\ncleaning ",
        body = "We clean the hall on Saturday at 9:00.\r\nBring gloves. ",
        category = "schedules",
        audienceType = "group",
        audienceGroupId = 4,
        expiryDays = 14,
    )
    private val letter = NoticeDraft(
        title = "Letter from the branch",
        body = "Please read the letter by Sunday.",
        category = "letters",
        audienceType = "elders",
        // Left over from another choice in the form.
        audienceGroupId = 4,
        expiryDays = null,
        revision = "1".repeat(32),
    )

    @Test
    fun `an elder's answer is read whole`() {
        val answer = read(fixture.getJSONObject("elder"))
        assertTrue(answer.canPropose)
        assertFalse(answer.canApprove)
        assertEquals(
            listOf(
                NoticeProposal(
                    id = "8d2f6a1e-3b64-4c0e-9a55-0f1c2b3a4d5e",
                    noticeId = null,
                    title = "Hall cleaning",
                    body = "We clean the hall on Saturday at 9:00.\nBring gloves.",
                    category = "schedules",
                    audienceType = "group",
                    audienceGroupId = 4,
                    audienceLabel = "Group 3",
                    isStanding = false,
                    expiryDays = 14,
                    authorName = "Eli Elder",
                    mine = true,
                    createdAt = "2030-01-10 09:00:00",
                    outdated = false,
                    current = null,
                ),
            ),
            answer.waiting,
        )
        assertFalse(answer.waiting.single().isChange || answer.waiting.single().keepsEndDate)
        val (lifts, change, approved) = answer.answered
        assertEquals(
            AnsweredNoticeProposal(
                id = "0a1b2c3d-4e5f-4607-8899-aabbccddeeff",
                isChange = false,
                title = "Convention lifts",
                authorName = "Eli Elder",
                mine = true,
                approved = false,
                createdAt = "2030-01-05 09:00:00",
                resolvedAt = "2030-01-06 17:30:00",
                resolvedByName = "Sam Secretary",
                reason = "Please say which days it is for, and who to call about the lifts.",
                sent = lifts.sent,
                resent = false,
            ),
            lifts,
        )
        val sent = requireNotNull(lifts.sent)
        assertEquals(listOf(lifts.id, null, "Who needs a lift to the convention?", "all", 30), listOf(sent.id, sent.noticeId, sent.body, sent.audienceType, sent.expiryDays))
        // It came too late: the notice said something else by then.
        assertTrue(change.sent?.outdated == true && change.sent?.noticeId == "notice-1")
        assertTrue(change.reason.orEmpty().startsWith("The notice was changed after this was written"))
        assertEquals("Please read the letter.\nIt is about the convention.", change.sent?.current?.body)
        // An approved one is on the board, so its text is not here.
        assertTrue(approved.approved)
        assertNull(approved.sent)
        assertNull(approved.reason)
        assertNull(approved.resent)
        assertEquals(listOf(lifts.id, change.id), answer.answersToRevise())
        assertNull("Only who approves writes a reason.", answer.reasonMaxChars)
        assertEquals(300, read(fixture.getJSONObject("approver")).reasonMaxChars)
        assertEquals(30, answer.answeredDays)
        assertEquals(listOf(NoticeGroupOption(4, "Group 3")), answer.groups)
        assertEquals(mapOf("notice-1" to "1".repeat(32)), answer.revisions)
    }

    @Test
    fun `who approves reads a change beside what the notice says now`() {
        val answer = read(fixture.getJSONObject("approver"))
        assertTrue(answer.canApprove)
        assertFalse(answer.canPropose)
        assertTrue(answer.groups.isEmpty() && answer.revisions.isEmpty())
        val (new, change) = answer.waiting
        assertFalse(new.mine || new.isChange)
        assertTrue(change.isChange && change.keepsEndDate)
        assertEquals("notice-1", change.noticeId)
        assertEquals("Please read the letter by Sunday.", change.body)
        assertEquals(
            NoticeAsItIs(
                title = "Letter from the branch",
                body = "Please read the letter.\nIt is about the convention.",
                category = "letters",
                audienceType = "elders",
                audienceGroupId = null,
                audienceLabel = "Elders",
                expiresAt = "2030-01-24 09:00:00",
                isStanding = false,
            ),
            change.current,
        )
        assertTrue(answer.answered.none { it.mine })

        // WordPress names no end date for a notice that shows until it is turned off.
        val standing = approver(1) { getJSONObject("current").put("isStanding", true).put("expiresAt", JSONObject.NULL) }.waiting[1]
        assertTrue(standing.current?.isStanding == true)
        assertNull(standing.current?.expiresAt)

        // The notice is off the board.
        val gone = approver(1) { put("outdated", true).put("current", JSONObject.NULL) }.waiting[1]
        assertTrue(gone.isChange && gone.outdated)
        assertNull(gone.current)
    }

    @Test
    fun `what a newer plugin adds is ignored and one that cannot be read is left out alone`() {
        fun ids(answer: NoticeProposals) = answer.waiting.map { it.id.take(8) }
        val added = approver { put("files", JSONArray(listOf("file-1"))).put("priority", 2) }
        assertEquals(read(fixture.getJSONObject("approver")), added)
        val beside = harness.copy(fixture.getJSONObject("elder")).put("reminders", JSONObject().put("on", true))
        assertEquals(read(fixture.getJSONObject("elder")), read(beside))

        // Nobody is asked to approve what this app cannot show as it is.
        val unreadable: List<JSONObject.() -> Unit> = listOf(
            { put("kind", "removal") },
            { put("body", "") },
            { put("body", "x".repeat(MAX_CONGREGATION_MESSAGE_CHARS + 1)) },
            { put("title", JSONObject.NULL) },
            { put("authorName", " ") },
            { put("createdAt", "today") },
            { put("expiryDays", JSONObject.NULL) },
            { put("expiryDays", "14") },
            { put("isStanding", "no") },
            { put("id", "../x") },
        )
        unreadable.forEach { assertEquals(listOf("5b0c9d8e"), ids(approver(0, it))) }
        listOf<JSONObject.() -> Unit>(
            { put("noticeId", JSONObject.NULL) },
            // It must not look as if the notice were off the board.
            { put("current", "?") },
            { getJSONObject("current").put("body", "") },
        ).forEach { assertEquals(listOf("8d2f6a1e"), ids(approver(1, it))) }

        // For whom it is stays private when this app does not know; WordPress's own words say it.
        val audience = approver { put("audienceType", "regular_pioneers").put("audienceLabel", "Regular pioneers").put("category", "events") }.waiting[0]
        assertEquals("elders" to "Regular pioneers", audience.audienceType to audience.audienceLabel)
        assertEquals("general", audience.category)

        val answered = harness.copy(fixture.getJSONObject("approver"))
        val first = answered.getJSONArray("answered").getJSONObject(0)
        answered.getJSONArray("answered")
            .put(harness.copy(first).put("id", "a-2").put("status", "postponed"))
            .put(harness.copy(first).put("id", "a-3").put("status", "approved").put("kind", "change").put("resolvedByName", JSONObject.NULL))
        val list = read(answered).answered.filter { it.id == first.getString("id") || it.id.startsWith("a-") }
        assertEquals(listOf(false, true), list.map { it.approved })
        assertTrue(list[1].isChange)
        assertNull(list[1].resolvedByName)

        // The one whose text was sent again, by the one that waits. An older plugin says neither.
        val again = harness.copy(fixture.getJSONObject("elder")).apply {
            getJSONArray("waiting").getJSONObject(0).put("revises", first.getString("id"))
            getJSONArray("answered").getJSONObject(0).put("resent", true)
            getJSONArray("answered").getJSONObject(1).remove("resent")
        }
        read(again).let { answer ->
            assertEquals(first.getString("id"), answer.waiting.single().revises)
            assertEquals(listOf(true, null, null), answer.answered.map { it.resent })
            assertEquals(emptyList<String>(), answer.answersToRevise())
        }

        // An older plugin gives neither the text nor the reason; one whose text this app can't read still shows.
        val older = harness.copy(first).apply { listOf("body", "decisionNote").forEach(::remove) }
        listOf(older, harness.copy(first).put("body", "")).forEach { row ->
            val answer = read(harness.copy(fixture.getJSONObject("approver")).put("answered", JSONArray(listOf(row)))).answered.single()
            assertEquals("Convention lifts", answer.title)
            assertNull(answer.sent)
        }
        assertNull(read(harness.copy(fixture.getJSONObject("approver")).apply { remove("decisionNoteMaxChars") }).reasonMaxChars)

        // A list that is not there is not an empty one.
        assertThrows(IllegalArgumentException::class.java) { read(harness.copy(fixture.getJSONObject("elder")).apply { remove("waiting") }) }
        assertThrows(IllegalArgumentException::class.java) { read(harness.copy(fixture.getJSONObject("elder")).put("contractVersion", 2)) }
    }

    @Test
    fun `the app's limits are the plugin's`() {
        val limits = fixture.getJSONObject("limits")
        assertEquals(limits.getInt("waiting"), MAX_NOTICE_PROPOSALS_WAITING)
        assertEquals(limits.getInt("answered"), MAX_NOTICE_PROPOSALS_ANSWERED)
        assertEquals(limits.getInt("answeredDays"), DEFAULT_NOTICE_PROPOSAL_ANSWERED_DAYS)
        // A revision names the notice's files after its own 32 characters.
        val named = harness.copy(fixture.getJSONObject("elder"))
        val revision = "1".repeat(32) + "-0a1b2c3d".repeat(20)
        named.getJSONArray("notices").getJSONObject(0).put("revision", revision)
        assertEquals(revision, read(named).revisions["notice-1"])
    }

    @Test
    fun `every request is one the plugin takes`() = runBlocking {
        val requests = mutableListOf<MobileHttpRequest>()
        val client = harness.client(requests) { request ->
            val sends = request.url.endsWith("/proposals") && request.method == "POST"
            MobileHttpResponse(if (sends) 201 else 200, fixture.getJSONObject("elder").toString())
        }
        val new = fixture.getJSONObject("sendNew")
        val change = fixture.getJSONObject("sendChange")

        assertEquals(1, client.noticeProposals().waiting.size)
        assertEquals("GET", requests[0].method)
        assertEquals(harness.url("list"), requests[0].url)
        assertEquals(0, requests[0].body.size)

        // Every route answers with the whole list after it.
        assertEquals(1, client.proposeNotice(new.getString("id"), cleaning).waiting.size)
        harness.assertWrite(requests[1], "send", new)
        client.proposeNotice(change.getString("id"), letter, noticeId = "notice-1")
        harness.assertWrite(requests[2], "send", change)

        // Neither the pin nor, for a new notice, a revision is ever sent; how long it stays up always is.
        client.proposeNotice(new.getString("id"), cleaning.copy(isPinned = true, isStanding = true, revision = "1".repeat(32)))
        harness.assertWrite(requests[3], "send", harness.copy(new).put("isStanding", true).put("expiryDays", JSONObject.NULL))

        val id = new.getString("id")
        client.withdrawNoticeProposal(id)
        client.decideNoticeProposal(id, approve = true)
        client.decideNoticeProposal(id, approve = false)
        listOf("withdraw", "approve", "decline").forEachIndexed { index, route ->
            val request = requests[4 + index]
            assertEquals(harness.route(route).getString("method"), request.method)
            assertEquals(harness.url(route, id), request.url)
            // Without a reason the answer has no body, which every plugin takes.
            assertEquals(route, 0, request.body.size)
        }
        client.decideNoticeProposal(id, approve = false, reason = "Please add the time – “9:00”.")
        harness.assertWrite(requests[7], "decline", JSONObject().put("note", "Please add the time – “9:00”."), id)

        // Which text is sent again is named only when there is one: an older plugin refuses the key.
        client.proposeNotice(new.getString("id"), cleaning.copy(revises = "sent-before"))
        harness.assertWrite(requests[8], "send", harness.copy(new).put("revises", "sent-before"))

        // No route asks for a scope that installed apps do not know.
        fixture.getJSONObject("routes").let { routes ->
            routes.keys().forEach { name ->
                val scopes = routes.getJSONObject(name).getJSONArray("scopes")
                repeat(scopes.length()) { assertTrue(name, scopes.getString(it) in JsonCodec.KNOWN_SERVER_SCOPES) }
            }
        }
    }

    @Test
    fun `a change to a notice that has a file can take its text away`() = runBlocking {
        val documentOnly = fixture.getJSONObject("documentOnly")
        val row = documentOnly.getJSONObject("waiting")
        val answer = harness.copy(fixture.getJSONObject("approver")).put("waiting", JSONArray(listOf(row)))
        val change = read(answer).waiting.single()
        assertEquals("Announcements for February" to "", change.title to change.body)
        assertEquals("Announcements for January" to "", change.current?.title to change.current?.body)
        // Declined, its author gets it back as it was sent.
        val declined = harness.copy(row).put("status", "declined").put("resolvedAt", "2030-01-11 09:00:00")
        assertEquals("", read(harness.copy(answer).put("answered", JSONArray(listOf(declined)))).answered.single().sent?.body)

        val requests = mutableListOf<MobileHttpRequest>()
        val client = harness.client(requests) { MobileHttpResponse(201, answer.toString()) }
        val send = documentOnly.getJSONObject("send")
        val draft = NoticeDraft(title = change.title, body = "", category = "letters", expiryDays = null, revision = send.getString("revision"))
        client.proposeNotice(send.getString("id"), draft, noticeId = "notice-3")
        harness.assertWrite(requests.single(), "send", send)
        // A new one without a file needs a text.
        assertThrows(IllegalArgumentException::class.java) {
            runBlocking { client.proposeNotice(send.getString("id"), draft.copy(expiryDays = 14, revision = null)) }
        }
        assertEquals(1, requests.size)
    }

    /** The approver's answer with the notice of the fixture that has a file and no text, as [change] leaves it. */
    private fun approverWithFile(change: JSONObject.() -> Unit = {}): JSONObject = harness.copy(fixture.getJSONObject("approver"))
        .put("waiting", JSONArray(listOf(harness.copy(fixture.getJSONObject("withFile").getJSONObject("waiting")).apply(change))))

    @Test
    fun `a new notice is read with its files, also when it was not approved`() {
        val notice = read(approverWithFile()).waiting.single()
        val file = NoticeAttachment("file-7", "Invitation.pdf", "application/pdf", 14L)
        assertEquals(listOf(file), notice.attachments)
        assertEquals("Memorial invitation" to "", notice.title to notice.body)
        val row = harness.copy(fixture.getJSONObject("withFile").getJSONObject("waiting"))
            .put("status", "declined").put("resolvedAt", "2030-01-11 09:00:00")
        assertEquals(listOf(file), read(approverWithFile().put("answered", JSONArray(listOf(row)))).answered.single().sent?.attachments)

        // An older plugin says nothing of files.
        assertEquals(emptyList<NoticeAttachment>(), read(approverWithFile { remove("attachments") }).waiting.single().attachments)
        // One of a kind that this version can't open is not shown, so it isn't among those that are approved either.
        val other = JSONObject().put("id", "file-8").put("fileName", "a.docx").put("mimeType", "application/msword").put("byteSize", 5)
        assertEquals(listOf(file), read(approverWithFile { getJSONArray("attachments").put(other) }).waiting.single().attachments)
        // One that can't be read leaves out its notice: nobody approves what they were not shown.
        listOf<JSONObject.() -> Unit>({ put("id", "../x") }, { put("byteSize", 0) }, { put("fileName", " ") }).forEach { spoil ->
            assertTrue(read(approverWithFile { getJSONArray("attachments").getJSONObject(0).spoil() }).waiting.isEmpty())
        }
    }

    @Test
    fun `who sends for approval is told which files a new notice can bring`() {
        val elder = fixture.getJSONObject("elder")
        val limits = requireNotNull(read(elder).fileLimits)
        assertEquals(
            NoticeFileLimits(true, "", elder.getLong("attachmentMaxBytes"), elder.getLong("attachmentMaxTotalBytes"), fixture.getJSONObject("limits").getInt("files")),
            limits,
        )
        assertTrue(limits.textOptional)
        val setUp = read(harness.copy(elder).put("attachmentsEnabled", false).put("attachmentsSetupMessage", " Ask an administrator. "))
        assertEquals(false to "Ask an administrator.", setUp.fileLimits?.let { it.attachmentsEnabled to it.attachmentsSetupMessage })
        // An older plugin takes none, and who approves sends none.
        assertNull(read(harness.copy(elder).apply { remove("maxAttachments") }).fileLimits)
        assertNull(read(fixture.getJSONObject("approver")).fileLimits)
    }

    @Test
    fun `a new notice goes with its files, and an earlier one's are only named`() = runBlocking {
        val requests = mutableListOf<MobileHttpRequest>()
        val client = harness.client(requests) { MobileHttpResponse(201, fixture.getJSONObject("elder").toString()) }
        val withFile = fixture.getJSONObject("withFile")
        fun assertSent(expected: JSONObject) =
            assertEquals(MeetingsContractHarness.canonical(expected), MeetingsContractHarness.canonical(JSONObject(String(requests.last().body, Charsets.UTF_8))))

        val send = withFile.getJSONObject("send")
        val pdf = NoticeFile("Invitation.pdf", "application/pdf", "%PDF-1.7\n%%EOF".toByteArray())
        val draft = NoticeDraft(title = "Memorial invitation", body = " \n", expiryDays = 31, files = listOf(pdf))
        client.proposeNotice(send.getString("id"), draft)
        assertSent(send)

        val again = withFile.getJSONObject("sendAgain")
        val kept = draft.copy(body = "Please invite your neighbours.", files = emptyList(), keptFiles = listOf("file-7"))
        client.proposeNotice(again.getString("id"), kept)
        assertSent(again)
        // Both in one list, and no text is needed beside a file from before either.
        client.proposeNotice(again.getString("id"), kept.copy(body = "", files = listOf(pdf)))
        val both = JSONArray(listOf(again.getJSONArray("attachments").getJSONObject(0), send.getJSONArray("attachments").getJSONObject(0)))
        assertSent(harness.copy(again).put("body", "").put("attachments", both))

        // A change leaves the files of its notice as they are, so it never brings one.
        listOf(letter.copy(files = listOf(pdf)), letter.copy(keptFiles = listOf("file-7"))).forEach { change ->
            assertThrows(IllegalArgumentException::class.java) { runBlocking { client.proposeNotice(again.getString("id"), change, noticeId = "notice-1") } }
        }
        assertThrows(IllegalArgumentException::class.java) { runBlocking { client.proposeNotice(again.getString("id"), kept.copy(keptFiles = listOf("../x"))) } }
        assertEquals(3, requests.size)
    }

    @Test
    fun `an approval names the files that were shown, and only when there are any`() = runBlocking {
        val requests = mutableListOf<MobileHttpRequest>()
        val client = harness.client(requests) { MobileHttpResponse(200, approverWithFile().toString()) }
        val notice = client.noticeProposals().waiting.single()
        val shown = notice.attachments.map { it.id }
        client.decideNoticeProposal(notice.id, approve = true, shownFiles = shown)
        harness.assertWrite(requests[1], "approve", fixture.getJSONObject("withFile").getJSONObject("approve"), notice.id)
        // "Not approved" takes nothing but the reason.
        client.decideNoticeProposal(notice.id, approve = false, shownFiles = shown)
        client.decideNoticeProposal(notice.id, approve = true)
        assertEquals(listOf(0, 0), requests.takeLast(2).map { it.body.size })
    }

    @Test
    fun `a file of one that waits is read from its own route`() = runBlocking {
        val file = NoticeAttachment("file-7", "Invitation.pdf", "application/pdf", 4L)
        val requests = mutableListOf<MobileHttpRequest>()
        val client = harness.client(requests, binary = { MobileBinaryHttpResponse(200, "%PDF".toByteArray(), "application/pdf") }) { error("Not a JSON request") }
        val id = fixture.getJSONObject("withFile").getJSONObject("waiting").getString("id")
        assertArrayEquals("%PDF".toByteArray(), client.noticeFile(id, file, forApproval = true).bytes)
        val path = harness.route("file").getString("path").replace("{id}", id).replace("{mediaId}", file.id)
        assertEquals(harness.route("file").getString("method") to "https://example.org/wp-json$path", requests.single().let { it.method to it.url })
        assertThrows(IllegalArgumentException::class.java) {
            runBlocking { client.noticeFile(id, file.copy(id = "../x"), forApproval = true) }
        }
        assertEquals(1, requests.size)
    }

    @Test
    fun `other files make another notice, as other words do`() {
        fun pdf(text: String, name: String = "a.pdf") = NoticeFile(name, "application/pdf", text.toByteArray())
        val draft = cleaning.copy(files = listOf(pdf("one")), keptFiles = listOf("file-7"))
        val first = NoticeProposalAttempt().sending(draft)
        // The same file picked once more is the same file.
        assertEquals(first, first.sending(draft.copy(files = listOf(pdf("one")))))
        val exists = first.failed(ApiException(409, "clm_proposal_exists", "Refused."))
        assertEquals(first.id, exists.sending(draft).id)
        listOf(
            draft.copy(files = emptyList()),
            draft.copy(keptFiles = emptyList()),
            draft.copy(files = listOf(pdf("two"))),
            draft.copy(files = listOf(pdf("one", "b.pdf"))),
            draft.copy(files = listOf(pdf("one"), pdf("two"))),
        ).forEach { other ->
            assertNotEquals(first.sentWords, first.sending(other).sentWords)
            assertNotEquals(first.id, exists.sending(other).id)
        }
    }

    @Test
    fun `a request the plugin would refuse is not sent`() {
        val requests = mutableListOf<MobileHttpRequest>()
        val client = harness.client(requests) { error("Not sent") }
        val id = fixture.getJSONObject("sendNew").getString("id")
        listOf<suspend () -> Unit>(
            { client.proposeNotice("short", cleaning) },
            { client.proposeNotice(id, cleaning.copy(title = " ")) },
            // A change has to say on which text it was made, and a new notice how long it stays up.
            { client.proposeNotice(id, letter.copy(revision = null), noticeId = "notice-1") },
            { client.proposeNotice(id, letter) },
            { client.proposeNotice(id, letter, noticeId = "../x") },
            { client.proposeNotice(id, cleaning.copy(revises = "../x")) },
            { client.withdrawNoticeProposal("../x") },
            { client.decideNoticeProposal("a/b", approve = true) },
            { client.decideNoticeProposal(id, approve = true, reason = "Fine") },
        ).forEach { send -> assertThrows(IllegalArgumentException::class.java) { runBlocking { send() } } }
        assertTrue(requests.isEmpty())
    }

    @Test
    fun `a try whose answer was lost is sent again under the same id`() = runBlocking {
        val requests = mutableListOf<MobileHttpRequest>()
        var answers = false
        val client = harness.client(requests) {
            if (!answers) throw IOException("lost")
            MobileHttpResponse(201, fixture.getJSONObject("elder").toString())
        }
        var attempt = NoticeProposalAttempt()
        suspend fun send(draft: NoticeDraft): Throwable? {
            attempt = attempt.sending(draft)
            val failure = runCatching { client.proposeNotice(attempt.id, draft) }.exceptionOrNull()
            failure?.let { attempt = attempt.failed(it) }
            return failure
        }
        assertTrue(send(cleaning)?.mayHaveBeenSaved() == true)
        answers = true
        assertNull(send(cleaning))
        assertEquals(2, requests.size)
        assertEquals(String(requests[0].body, Charsets.UTF_8), String(requests[1].body, Charsets.UTF_8))
        assertEquals(attempt.id, JSONObject(String(requests[1].body, Charsets.UTF_8)).getString("id"))
        assertNotEquals(attempt.id, NoticeProposalAttempt().id)
    }

    @Test
    fun `a notice gets another id only when the first is of no more use`() {
        fun refusal(name: String) = fixture.getJSONObject("errors").getJSONObject(name)
            .let { ApiException(it.getInt("status"), "clm_" + it.getString("code"), "Refused.") }
        val other = cleaning.copy(body = "We clean on Sunday.")
        val first = NoticeProposalAttempt().sending(cleaning)

        // Nobody knows whether the first try arrived: corrected words keep the id, so WordPress can tell.
        assertEquals(first.id, first.failed(IOException("lost")).sending(other).id)
        // A later try that never got as far as the notice says nothing about the first.
        listOf(ApiException(429, "clm_rate_limited", "Wait."), refusal("tooMany"), refusal("notAnElder"), refusal("nothingChanged"))
            .forEach { assertEquals(first.id, first.failed(it).sending(other).id) }

        // Another device sent the text again first: that says nothing about this id either.
        assertEquals(first.id, first.failed(refusal("sentAgainAlready")).sending(other).id)

        // It did arrive, with the first words. The same words again are the same try; others are another notice.
        val exists = first.sending(other).failed(refusal("sameIdOtherWords"))
        assertEquals(first.id, exists.sending(other.copy(title = "Hall cleaning ")).id)
        val third = exists.sending(other.copy(title = "Cleaning"))
        assertNotEquals(first.id, third.id)
        assertEquals(third.id, third.sending(other).id)

        // Taken back from another phone: that id is closed for good.
        assertNotEquals(first.id, first.failed(refusal("answeredAlready")).sending(cleaning).id)
    }

    @Test
    fun `a refusal is said in WordPress's words, and the list is read again when it is out of date`() {
        val errors = fixture.getJSONObject("errors")
        val readAgain = mutableSetOf<String>()
        errors.keys().forEach { name ->
            val error = errors.getJSONObject(name).let { ApiException(it.getInt("status"), "clm_" + it.getString("code"), "WordPress says $name.") }
            if (error.showsOutdatedProposals()) readAgain += name
            assertFalse(name, error.isMissingRoute() || error.mayHaveBeenSaved())
            // 403 has the app's own sentence, as everywhere, and the app never sends a file with a change.
            if (name !in setOf("notAnElder", "fileWithAChange")) assertEquals("WordPress says $name.", noticeRefusal(error) ?: error.userMessage)
        }
        assertEquals(
            setOf(
                "notAnElder", "sameIdOtherWords", "earlierChangeWaits", "tooMany", "noticeChanged", "noticeGone", "answeredAlready", "cannotBeMade",
                "sentAgainAlready", "noTextAndNoFile", "fileGone", "fileNotShown",
            ),
            readAgain,
        )
        // When the notice itself changed or has gone, the board is read again too.
        listOf("noticeChanged", "noticeGone").forEach { name ->
            assertTrue(errors.getJSONObject(name).let { ApiException(it.getInt("status"), "clm_" + it.getString("code"), "") }.showsOutdatedNotices())
        }
        // A change without a text: the file that this phone still shows is gone.
        assertTrue(ApiException(400, "clm_message_required", "Write the notice first.").showsOutdatedProposals())
        // An older plugin has no such list: there is nothing to read again.
        assertFalse(ApiException(404, "rest_no_route", "No route was found.").showsOutdatedProposals())
        assertFalse(IOException("offline").showsOutdatedProposals())
    }

    @Test
    fun `what waits goes with the connection and the publisher that read it`() = runBlocking {
        val answer = read(fixture.getJSONObject("elder"))
        val held = HeldNoticeProposals("device-1", "p-1", answer)
        assertSame(answer, held.readFor("device-1", "p-1"))
        assertNull(held.readFor(null, "p-1"))
        assertNull(held.readFor("device-2", "p-1"))
        assertNull(held.readFor("device-1", "p-2"))
        assertNull(held.readFor("device-1", null))

        // An answer that comes after the phone was disconnected is not handed over at all.
        val requests = mutableListOf<MobileHttpRequest>()
        lateinit var client: MobileApiClient
        client = harness.client(requests) {
            client.clearLocalConnection()
            MobileHttpResponse(200, fixture.getJSONObject("elder").toString())
        }
        val failure = runCatching { client.noticeProposals() }.exceptionOrNull()
        assertEquals("local_session_changed", (failure as? ApiException)?.code)
        assertEquals(1, requests.size)
    }

    @Test
    fun `nothing that waits is kept on the phone or told in a notification`() {
        // Even if WordPress ever sent it with the notices: only what the board is made of is saved.
        val board = MeetingsContractHarness("contracts/fixtures/mobile-notice-board-v1.json").fixture.getJSONObject("sender")
        val with = harness.copy(board)
            .put("waiting", fixture.getJSONObject("approver").getJSONArray("waiting"))
            .put("proposals", fixture.getJSONObject("approver"))
        val saved = JsonCodec.messagesForSavedCopy(with.toString())
        listOf("Hall cleaning", "Bring gloves", "by Sunday", "Eli Elder", "waiting", "proposals").forEach { assertFalse(it, saved.contains(it)) }
        assertEquals(
            MeetingsContractHarness.canonical(JSONObject(JsonCodec.messagesForSavedCopy(board.toString()))),
            MeetingsContractHarness.canonical(JSONObject(saved)),
        )
        // What the saved copy does keep still opens the same board.
        val shown = JsonCodec.congregationMessages(board.toString())
        val opened = JsonCodec.congregationMessages(saved)
        assertEquals(shown.copy(messages = shown.messages.filterNot { it.forElders }, version = "0".repeat(32)), opened)

        // Neither a store nor a notification knows of them, and the client hands over no answer that could be saved.
        val sources = MeetingsContractHarness
            .findRepositoryFile("android-app/app/src/main/java/za/org/congregationassistant/data/JsonCodec.kt").parent.parent.toFile()
        val users = sources.walk().filter { it.extension == "kt" && it.readText().contains("NoticeProposal") }.map(File::getName).toSet()
        assertTrue(users.containsAll(setOf("NoticeProposalModels.kt", "JsonCodec.kt", "MobileApiClient.kt")))
        assertEquals(emptySet<String>(), users intersect setOf("OfflineSnapshotStore.kt", "SecureSessionStore.kt", "OfflineTerritoryMaps.kt", "SharedReportFiles.kt"))
        val told = File(sources, "notifications").walk().filter { it.extension == "kt" && it.readText().contains("NoticeProposal") }.toList()
        assertEquals(emptyList<File>(), told)
        val client = File(sources, "data/MobileApiClient.kt").readText()
        assertFalse(client.contains("DecodedResponse<NoticeProposals>"))
    }
}

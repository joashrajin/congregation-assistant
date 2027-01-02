package za.org.congregationassistant.ui

import java.io.IOException
import java.nio.file.Files
import org.junit.Assert.assertEquals
import org.junit.Assert.assertFalse
import org.junit.Assert.assertNotNull
import org.junit.Assert.assertNull
import org.junit.Assert.assertTrue
import org.junit.Test
import za.org.congregationassistant.data.AdminOverview
import za.org.congregationassistant.data.ApiException
import za.org.congregationassistant.data.CongregationMessages
import za.org.congregationassistant.data.DeviceMode
import za.org.congregationassistant.data.DeviceProfile
import za.org.congregationassistant.data.HeldNoticeProposals
import za.org.congregationassistant.data.JsonCodec
import za.org.congregationassistant.data.MeetingsContractHarness
import za.org.congregationassistant.data.MobileRequestNotSentException
import za.org.congregationassistant.data.NoticeFile
import za.org.congregationassistant.data.NoticeProposalAttempt
import za.org.congregationassistant.data.NoticeProposals
import za.org.congregationassistant.data.ParticipantIdentity

/** What the app holds of the notices that wait for approval, and who sees any of it. */
class NoticeProposalsStateTest {
    private val fixture = MeetingsContractHarness("contracts/fixtures/mobile-notice-proposals-v1.json").fixture
    private val elder: NoticeProposals = JsonCodec.noticeProposals(fixture.getJSONObject("elder").toString())
    private val approver: NoticeProposals = JsonCodec.noticeProposals(fixture.getJSONObject("approver").toString())
    private val own = elder.waiting.single()

    private fun NoticeProposals.held(participantId: String? = "p-1") = HeldNoticeProposals("device-1", participantId, this)

    private fun board(canPropose: Boolean = false, canApprove: Boolean = false, version: String = "v1") =
        CongregationMessages(emptyList(), canSend = canApprove, version = version, canPropose = canPropose, canApprove = canApprove)

    private fun phone(mode: DeviceMode, board: CongregationMessages?, proposals: NoticeProposalsUiState = NoticeProposalsUiState()) = AppUiState(
        session = AppSession("device-1", mode, listOf(SCHEDULE_READ_SCOPE)),
        profile = DeviceProfile(
            deviceId = "device-1",
            mode = mode,
            scopes = listOf(SCHEDULE_READ_SCOPE),
            participant = ParticipantIdentity("p-1", "Eli Elder"),
            accessExpiresAt = "2030-01-31 00:00:00",
            refreshExpiresAt = "2030-01-31 00:00:00",
        ),
        messages = board,
        noticeProposals = proposals,
    )

    private fun refused(status: Int, code: String) = ApiException(status = status, code = code, message = "No.")

    // ---- Who sees it -----------------------------------------------------------------

    @Test
    fun `only who writes notices for approval or approves them has any of it`() {
        val held = NoticeProposalsUiState(held = elder.held())
        assertNull(phone(DeviceMode.PARTICIPANT, board(), held).noticeApprovals())
        assertNull(phone(DeviceMode.PARTICIPANT, null, held).noticeApprovals())
        val approvals = requireNotNull(phone(DeviceMode.PARTICIPANT, board(canPropose = true), held).noticeApprovals())
        assertFalse(approvals.canApprove)
        assertEquals(elder, approvals.list)
        assertTrue(requireNotNull(phone(DeviceMode.ADMIN, board(canApprove = true)).noticeApprovals()).canApprove)
        // The saved copy says nothing about it, and an older plugin has no list.
        val elderPhone = phone(DeviceMode.PARTICIPANT, board(canPropose = true), held)
        assertNull(elderPhone.copy(messagesFromSavedCopy = true).noticeApprovals())
        // Nor is it known whose list it would be before the app's first load has ended.
        assertNull(elderPhone.copy(startupLoad = true, profile = null).noticeApprovals())
        listOf(refused(404, "rest_no_route"), refused(403, "clm_forbidden")).forEach { error ->
            val after = held.copy(boardVersion = "v1", takingBack = listOf(NoticeTakenBack(own, null))).afterFailedRead(error)
            assertEquals(NoticeProposalsUiState(unavailable = true), after)
            assertNull(elderPhone.copy(noticeProposals = after).noticeApprovals())
            // The next list that is answered brings it back.
            assertNotNull(elderPhone.copy(noticeProposals = after.withList(elder.held())).noticeApprovals()?.list)
        }
    }

    @Test
    fun `it belongs to one connection and one publisher, and goes when the screens are emptied`() {
        val held = NoticeProposalsUiState(held = elder.held(), boardVersion = "v1", takenBack = listOf(NoticeTakenBack(own, null)))
        val state = phone(DeviceMode.PARTICIPANT, board(canPropose = true), held)
        assertEquals(1, state.noticeApprovals()?.takenBack?.size)
        val others = listOf(
            state.copy(profile = state.profile?.copy(participant = ParticipantIdentity("p-2", "Someone Else"))),
            state.copy(session = AppSession("device-2", DeviceMode.PARTICIPANT, listOf(SCHEDULE_READ_SCOPE))),
        )
        others.forEach { other ->
            val approvals = requireNotNull(other.noticeApprovals())
            assertNull(approvals.list)
            assertNull(approvals.revisions)
            assertEquals(emptyList<NoticeTakenBack>(), approvals.takenBack)
        }
        // Nor does a text that was being taken back go to the next publisher's form.
        val next = held.copy(takingBack = listOf(NoticeTakenBack(own, null)), sentIds = setOf("a"))
            .withList(elder.copy(waiting = emptyList()).held(participantId = "p-2"))
        assertEquals(NoticeProposalsUiState(held = next.held), next)
        assertEquals(NoticeProposalsUiState(), state.withoutConnectedData().noticeProposals)
    }

    @Test
    fun `the files picked for a form are in memory only and go with the connection`() {
        val files = mapOf("form-1" to listOf(NoticeFile("a.pdf", "application/pdf", byteArrayOf(1))))
        val state = phone(DeviceMode.PARTICIPANT, board(canPropose = true), NoticeProposalsUiState(held = elder.held()))
            .copy(proposalFiles = files, readingProposalFiles = true)
        assertEquals(files to true, state.noticeApprovals()?.let { it.files to it.readingFiles })
        assertEquals(emptyMap<String, List<NoticeFile>>() to false, state.withoutConnectedData().let { it.proposalFiles to it.readingProposalFiles })
    }

    @Test
    fun `a notice can be changed only once the board was read after its revision`() {
        val first = NoticeProposalsUiState().withList(elder.held())
        val state = phone(DeviceMode.PARTICIPANT, board(canPropose = true), first)
        assertNull(state.noticeApprovals()?.revisions)
        val checked = state.copy(noticeProposals = first.copy(boardVersion = "v1"))
        assertEquals(elder.revisions, checked.noticeApprovals()?.revisions)
        // The board on screen is another one again.
        assertNull(checked.copy(messages = board(canPropose = true, version = "v2")).noticeApprovals()?.revisions)
        // The same list again keeps them; one with another revision is checked first.
        assertEquals("v1", checked.noticeProposals.withList(elder.held()).boardVersion)
        assertNull(checked.noticeProposals.withList(elder.copy(revisions = mapOf("notice-1" to "2".repeat(32))).held()).boardVersion)
    }

    // ---- Reading and sending ---------------------------------------------------------

    @Test
    fun `a list that could not be read keeps the one before it and says so`() {
        val held = NoticeProposalsUiState(held = elder.held(), reading = true)
        listOf(IOException("offline"), refused(500, "server_error"), refused(429, "clm_rate_limited")).forEach { error ->
            val after = held.afterFailedRead(error)
            assertEquals(elder, after.held?.proposals)
            assertTrue(after.readFailed)
            assertFalse(after.reading || after.unavailable)
            assertFalse(after.withList(elder.held()).readFailed)
        }
    }

    @Test
    fun `a try that failed goes on under the id that is right for it`() {
        val sent = NoticeProposalAttempt(id = "a".repeat(36), sentWords = "words")
        val sending = NoticeProposalsUiState(reading = true).whileSaving()
        assertTrue(sending.saving)
        assertFalse(sending.reading)
        // Without an answer it is the same id again: the notice is there only once.
        val lost = sending.afterFailedSending(sent, IOException("offline"))
        assertEquals(FailedNoticeTry(sent, sent), lost.failedTry)
        assertFalse(lost.saving)
        assertTrue(requireNotNull(sending.afterFailedSending(sent, refused(409, "clm_proposal_exists")).failedTry).next.taken)
        assertFalse(sent.id == sending.afterFailedSending(sent, refused(409, "clm_proposal_not_open")).failedTry?.next?.id)
        // A file from an earlier one is no longer there: the form is told, and it is the same notice still.
        val gone = sending.afterFailedSending(sent, refused(409, "clm_attachment_gone"))
        assertEquals(FailedNoticeTry(sent, sent, keptFilesGone = true), gone.failedTry)
        val arrived = lost.whileSaving().afterSending(sent, elder.held())
        assertEquals(setOf(sent.id), arrived.sentIds)
        assertNull(arrived.failedTry)
        assertEquals(elder, arrived.held?.proposals)
        assertFalse(arrived.saving)
    }

    @Test
    fun `what is taken back keeps its text until the form has it`() {
        val held = NoticeProposalsUiState(held = elder.held())
        val without = elder.copy(waiting = emptyList())
        val taking = held.whileTakingBack(own)
        assertEquals(listOf(NoticeTakenBack(own, null)), taking.takingBack)
        val done = taking.copy(saving = false).withList(without.held())
        assertEquals(listOf(NoticeTakenBack(own, null)), done.takenBack)
        assertEquals(emptyList<NoticeTakenBack>(), done.takingBack)

        // No answer: it is kept, and the next list says what became of it.
        val lost = taking.afterFailedTakingBack(own.id, IOException("offline"))
        assertFalse(lost.saving)
        assertEquals(1, lost.withList(without.held()).takenBack.size)
        // It waits still, so it was not; pressing the button again is a new try.
        val waits = lost.withList(elder.held())
        assertEquals(0, waits.takenBack.size + waits.takingBack.size)
        // Answered before that: nothing to put back.
        val answer = elder.answered.first().copy(id = own.id)
        assertEquals(0, lost.withList(without.copy(answered = listOf(answer)).held()).takenBack.size)
        // Refused as already answered: the list that is read then decides. Any other refusal changed nothing.
        assertEquals(1, taking.afterFailedTakingBack(own.id, refused(409, "clm_proposal_not_open")).takingBack.size)
        assertEquals(0, taking.afterFailedTakingBack(own.id, refused(429, "clm_rate_limited")).takingBack.size)

        // A change goes with the revision its list had for the notice.
        val change = approver.waiting[1].copy(mine = true)
        val changed = NoticeProposalsUiState(held = elder.copy(waiting = listOf(change)).held()).whileTakingBack(change)
        assertEquals("1".repeat(32), changed.takingBack.single().revision)
    }

    @Test
    fun `the list is read again after an answer that leaves it unknown`() {
        listOf(
            IOException("offline"),
            refused(500, "server_error"),
            refused(409, "clm_stale_row"),
            refused(409, "clm_proposal_outdated"),
            refused(409, "clm_proposal_resent"),
            refused(409, "clm_attachment_gone"),
            refused(409, "clm_attachments_not_shown"),
            refused(409, "clm_proposal_not_open"),
            refused(403, "clm_forbidden"),
        ).forEach { assertTrue(it.toString(), it.leavesProposalsUnknown()) }
        listOf(
            refused(400, "clm_nothing_changed"),
            refused(429, "clm_rate_limited"),
            MobileRequestNotSentException(IOException("offline")),
        ).forEach { assertFalse(it.toString(), it.leavesProposalsUnknown()) }
    }

    // ---- The number on the Overview and in More --------------------------------------

    @Test
    fun `the list is the number for who approves, and for nobody else`() {
        val overview = AdminOverviewUiState(numbers = AdminOverview(noticesShowing = 4, noticesWaiting = 5), read = AdminOverviewRead.ANSWERED)
        val state = phone(DeviceMode.ADMIN, board(canApprove = true)).copy(adminOverview = overview)
        assertEquals(5, state.noticesToApprove())
        // An answer was given here: not known until the list after it is there.
        val answered = state.copy(adminOverview = overview.changedHere(AdminNumber.NOTICES_TO_APPROVE))
        assertNull(answered.noticesToApprove())
        val listed = answered.withNoticeProposals(approver.held(), sent = answered.adminOverview.changes)
        assertEquals(2, listed.noticesToApprove())
        // One that was asked for before the answer doesn't know of it.
        assertNull(answered.withNoticeProposals(approver.held(), sent = 0).noticesToApprove())
        // Nor do the Overview's numbers from before it, although they come last; newer ones do.
        fun read(waiting: Int, sent: Int) =
            listed.copy(adminOverview = listed.adminOverview.afterRead(Result.success(AdminOverview(noticesShowing = 4, noticesWaiting = waiting)), sent))
        assertEquals(2, read(waiting = 5, sent = 0).noticesToApprove())
        assertEquals(1, read(waiting = 1, sent = 1).noticesToApprove())

        // An elder's own list says nothing about what an administrator has to do.
        val elderPhone = phone(DeviceMode.ADMIN, board(canPropose = true)).copy(
            adminOverview = AdminOverviewUiState(numbers = AdminOverview(noticesShowing = 4), read = AdminOverviewRead.ANSWERED),
        )
        val own = elderPhone.withNoticeProposals(elder.held(), sent = 0)
        assertNull(own.noticesToApprove())
        assertFalse(own.approvesNotices())
        assertTrue(state.approvesNotices())
        assertTrue(phone(DeviceMode.ADMIN, board(canApprove = true)).approvesNotices())
        assertFalse(phone(DeviceMode.PARTICIPANT, board(canPropose = true)).approvesNotices())
    }

    @Test
    fun `a list that says other rights than the board has the board read again`() {
        val state = phone(DeviceMode.ADMIN, board(canPropose = true))
        assertFalse(state.noticeRightsChanged(elder))
        assertTrue(state.noticeRightsChanged(approver))
        assertTrue(state.noticeRightsChanged(elder.copy(canPropose = false)))
    }

    @Test
    fun `an account that approves notices since the board was read is known by its number`() {
        fun account(board: CongregationMessages?, waiting: Int? = 2) =
            phone(DeviceMode.ADMIN, board).copy(adminOverview = AdminOverviewUiState(numbers = AdminOverview(noticesShowing = 4, noticesWaiting = waiting)))
        assertTrue(account(board()).approvesNoticesUnknownToBoard())
        assertTrue(account(board(canPropose = true), waiting = 0).approvesNoticesUnknownToBoard())
        assertFalse(account(board(canApprove = true)).approvesNoticesUnknownToBoard())
        assertFalse(account(board(), waiting = null).approvesNoticesUnknownToBoard())
        // Not read yet, or the saved copy: the load on its way brings it.
        assertFalse(account(null).approvesNoticesUnknownToBoard())
        assertFalse(account(board()).copy(messagesFromSavedCopy = true).approvesNoticesUnknownToBoard())
    }

    @Test
    fun `an answer names the notice as it is called on the board`() {
        assertEquals("Approved: Hall cleaning.", noticeDecisionDone(approver.waiting[0], approve = true))
        val renamed = approver.waiting[1].copy(title = "New title")
        assertEquals("Not approved: Letter from the branch.", noticeDecisionDone(renamed, approve = false))
        assertEquals("New title", renamed.name(forApprover = false))
        // A notice from before titles has none.
        assertEquals("New title", renamed.copy(current = renamed.current?.copy(title = "")).name(forApprover = true))
    }

    // ---- The view model --------------------------------------------------------------

    @Test
    fun `what waits is read as the board opens and with it, only when WordPress offers it, and never saved`() {
        val source = Files.readString(
            MeetingsContractHarness.findRepositoryFile("android-app/app/src/main/java/za/org/congregationassistant/ui/AppViewModel.kt"),
        )
        fun body(start: String): String {
            assertTrue(start, source.contains("    $start"))
            return source.substringAfter("    $start").substringBefore("\n    }\n")
        }
        assertTrue(body("fun selectTab(").contains("if (tab == AppTab.MESSAGES && opensAfresh) readNoticeProposalsAsBoardOpens()"))
        // An account that could approve nothing when the notices were read has them read first, and their end reads what waits.
        val opens = body("private fun readNoticeProposalsAsBoardOpens(")
        assertTrue(opens.contains("!busy && state.approvesNoticesUnknownToBoard()"))
        assertTrue(opens.contains("readMessages(deviceId) { freshNotices(deviceId) }"))
        assertTrue(opens.contains("refreshNoticeProposals()"))
        // From the Inbox the board opens again, also over itself, and goes back to with what a load left out.
        val fromInbox = body("fun markInboxNotificationRead(")
        val selects = fromInbox.indexOf("selectTab(destinationTab)")
        assertTrue(fromInbox.indexOf("inboxOpen = false") > selects && selects > 0)
        assertTrue(body("fun closeInbox(").substringAfter("inboxOpen = false").contains("refreshNoticeProposalsOnBoard()"))
        assertTrue(body("private fun readMessages(").contains("if (result.isSuccess) refreshNoticeProposalsOnBoard()"))
        assertTrue(body("private suspend fun loadConnectedData(").contains("if (!scheduleOnly) refreshNoticeProposalsOnBoard()"))
        assertTrue(body("private fun readOutdatedNumbers(").contains("overview.outdated(AdminNumber.NOTICES_TO_APPROVE)"))
        val read = body("fun refreshNoticeProposals(")
        val asks = read.indexOf("api.noticeProposals()")
        listOf(
            "if (state.messages?.hasProposals != true || state.messagesFromSavedCopy || state.publisherNotKnownYet()) return",
            "if (state.noticeProposals.saving) return",
            "blockInsecureAdminAccess(session.mode)",
        ).forEach { assertTrue(it, read.indexOf(it) in 0 until asks) }
        val shown = read.indexOf("withNoticeProposals(")
        listOf("answerArrivedTooLate(session)", "generation != noticeProposalsGeneration").forEach {
            assertTrue(it, read.indexOf(it) in asks until shown)
        }
        // It is asked for nowhere else, and nothing of it goes to a store, a cache or a notification.
        assertEquals(2, source.split("api.noticeProposals()").size)
        val change = body("private fun changeNoticeProposals(")
        assertTrue(change.contains("if (answerArrivedTooLate(session)) return@launch"))
        assertTrue(change.contains("captureChange(*numbers, block = change)"))
        listOf(read, change, body("private suspend fun readBoardForProposals(")).forEach { code ->
            listOf("offlineSnapshot", "Store(", "Coordinator", "Preferences").forEach { assertFalse(it, code.contains(it)) }
        }
        // An approval puts the number and the notices out of date, and "Not approved" the number alone.
        val decide = body("fun decideNotice(")
        assertTrue(decide.contains("arrayOf(AdminNumber.NOTICES_TO_APPROVE) + if (approve) arrayOf(AdminNumber.NOTICE_BOARD) else emptyArray()"))
        // Its files are those of the notice as it is in the list on screen.
        assertTrue(decide.contains("shownFiles = item.attachments.map { it.id }"))
        assertTrue(body("fun openNoticeFile(").contains("if (forApproval && failure.showsOutdatedProposals()) refreshNoticeProposals()"))
    }
}

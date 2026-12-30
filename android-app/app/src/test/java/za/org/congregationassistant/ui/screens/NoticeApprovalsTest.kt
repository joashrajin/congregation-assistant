package za.org.congregationassistant.ui.screens

import androidx.compose.runtime.saveable.SaverScope
import java.io.IOException
import java.nio.file.Files
import java.time.ZoneId
import java.util.Locale
import org.junit.After
import org.junit.Assert.assertEquals
import org.junit.Assert.assertFalse
import org.junit.Assert.assertNotEquals
import org.junit.Assert.assertNull
import org.junit.Assert.assertTrue
import org.junit.Before
import org.junit.Test
import za.org.congregationassistant.data.ApiException
import za.org.congregationassistant.data.CongregationMessage
import za.org.congregationassistant.data.JsonCodec
import za.org.congregationassistant.data.MeetingsContractHarness
import za.org.congregationassistant.data.NoticeAttachment
import za.org.congregationassistant.data.NoticeFile
import za.org.congregationassistant.data.NoticeProposal
import za.org.congregationassistant.data.NoticeProposalAttempt
import za.org.congregationassistant.data.NoticeProposals
import za.org.congregationassistant.data.picked
import za.org.congregationassistant.ui.FailedNoticeTry
import za.org.congregationassistant.ui.NoticeApprovals
import za.org.congregationassistant.ui.NoticeTakenBack

/** The forms an elder writes notices in, and what the Notice board says of those that wait for approval. */
class NoticeApprovalsTest {
    private val originalLocale = Locale.getDefault()
    private val zone = ZoneId.of("Africa/Johannesburg")
    private val fixture = MeetingsContractHarness("contracts/fixtures/mobile-notice-proposals-v1.json").fixture
    private val elder: NoticeProposals = JsonCodec.noticeProposals(fixture.getJSONObject("elder").toString())
    private val approver: NoticeProposals = JsonCodec.noticeProposals(fixture.getJSONObject("approver").toString())
    private val new: NoticeProposal = elder.waiting.single()
    private val change: NoticeProposal = approver.waiting[1].copy(mine = true)
    private val first = "1".repeat(32)
    private val second = "2".repeat(32)

    /** The notice on the board that [change] is about. */
    private val notice = CongregationMessage(
        id = "notice-1",
        body = "Please read the letter.\nIt is about the convention.",
        authorName = "Sam Secretary",
        createdAt = "2030-01-01 09:00:00",
        expiresAt = "2030-01-24 09:00:00",
        mine = false,
        title = "Letter from the branch",
        category = "letters",
        isPinned = true,
        audienceType = "elders",
        audienceLabel = "Elders",
    )
    private val nothing = NoticeApprovals(canApprove = false, list = elder.copy(waiting = emptyList(), answered = emptyList()), revisions = elder.revisions)

    @Before
    fun useEnglish() = Locale.setDefault(Locale.ENGLISH)

    @After
    fun restoreLocale() = Locale.setDefault(originalLocale)

    private fun written(form: ProposalForm, text: String = "Another text.") = form.copy(words = form.words.copy(title = "Title", text = text), written = true)

    private fun ProposalForm.sent(): ProposalForm = copy(attempt = attempt.sending(draft()))

    // ---- The forms -------------------------------------------------------------------

    @Test
    fun `a change starts with the notice as it is and keeps its end date`() {
        val form = ProposalForm.of(notice, first)
        assertTrue(form.isChange && form.keepsEnd)
        assertFalse(form.holdsWords)
        val draft = form.words.draft()
        assertEquals(first, draft.revision)
        assertNull(draft.expiryDays)
        assertEquals(notice.body, draft.body)
        // A pin is not an elder's to change.
        assertNull(draft.isPinned)
        // One without an end date needs days as soon as it gets one.
        val standing = ProposalForm.of(notice.copy(isStanding = true), first)
        assertFalse(standing.keepsEnd)
        assertEquals(DEFAULT_NOTICE_DAYS, standing.words.copy(isStanding = false).draft().expiryDays)
        assertEquals(DEFAULT_NOTICE_DAYS, ProposalForm().words.draft().expiryDays)
    }

    @Test
    fun `opening a form keeps the ones that are not finished`() {
        val letter = written(ProposalForm())
        val changing = letter.let { listOf(it).opening(ProposalForm.of(notice, first)) }
        assertEquals(listOf(letter, ProposalForm.of(notice, first).copy(attempt = changing.last().attempt, id = changing.last().id)), changing)
        // Nothing was written in the change: another one takes its place.
        val other = ProposalForm.of(notice.copy(id = "notice-2"), second)
        assertEquals(listOf(letter, other), changing.opening(other))
        // One that was started goes on where it was.
        val started = written(changing.last())
        assertEquals(listOf(letter, other.let(::written), started), listOf(letter, started, written(other)).opening(ProposalForm.of(notice, first)))
        // A text that was taken back never gives way to an older one.
        val back = ProposalForm.of(NoticeTakenBack(change, first))
        assertEquals(listOf(started, back), listOf(started).opening(back))
    }

    @Test
    fun `a form goes once WordPress has its notice, and not before`() {
        val form = written(ProposalForm()).sent()
        val forms = listOf(form)
        assertEquals(forms, forms.beside(nothing, emptyList()))
        assertEquals(emptyList<ProposalForm>(), forms.beside(nothing.copy(sentIds = setOf(form.attempt.id)), emptyList()))
        // Its answer was lost, and the list has it word for word: it was sent.
        fun waits(text: String) = nothing.copy(
            list = elder.copy(
                waiting = listOf(
                    new.copy(id = form.attempt.id, title = "Title", body = text, category = "general", audienceType = "all", audienceGroupId = null, expiryDays = 30),
                ),
            ),
        )
        assertEquals(emptyList<ProposalForm>(), forms.beside(waits("Another text."), emptyList()))
        assertEquals(forms, forms.beside(waits("Other words."), emptyList()))
        // Written on while the answer was lost: that is another notice, and stays.
        val more = form.copy(words = form.words.copy(text = "Another text, and more."))
        val kept = listOf(more).beside(nothing.copy(sentIds = setOf(form.attempt.id)), emptyList()).single()
        assertEquals(more.words, kept.words)
        assertNotEquals(form.attempt.id, kept.attempt.id)
        // The saved form of an app that Android closed knows as much.
        assertEquals(emptyList<ProposalForm>(), restored(forms).beside(waits("Another text."), emptyList()))
    }

    @Test
    fun `a try that failed keeps the text and the id until WordPress has another notice under it`() {
        val form = written(ProposalForm()).sent()
        fun after(error: Throwable) = listOf(form).beside(
            nothing.copy(failedTry = FailedNoticeTry(form.attempt, form.attempt.failed(error))),
            emptyList(),
        ).single()
        fun refused(code: String) = ApiException(status = 409, code = code, message = "No.")
        assertEquals(form, after(IOException("offline")))
        assertEquals(form, after(refused("clm_too_many_proposals")))
        val taken = after(refused("clm_proposal_exists"))
        assertEquals(form.words, taken.words)
        assertEquals(form.attempt.id, taken.attempt.id)
        // The same words again are the same notice; other words are another.
        assertEquals(form.attempt.id, taken.sent().attempt.id)
        assertNotEquals(form.attempt.id, written(taken, "Other words.").sent().attempt.id)
        assertNotEquals(form.attempt.id, after(refused("clm_proposal_not_open")).attempt.id)
        // A failure of another form's try is not this one's.
        val other = written(ProposalForm())
        assertEquals(other, listOf(other).beside(nothing.copy(failedTry = FailedNoticeTry(form.attempt, taken.attempt)), emptyList()).single())
    }

    @Test
    fun `what is on its way is kept on another screen until its answer, and a form with nothing in it is not`() {
        val sent = written(ProposalForm()).sent()
        val away = listOf(ProposalForm(), sent).unfinished()
        assertEquals(listOf(sent), away)
        // It did not arrive: back on the board the text is there, under the id that makes a second try safe.
        val failed = nothing.copy(failedTry = FailedNoticeTry(sent.attempt, sent.attempt.failed(IOException("offline"))))
        assertEquals(listOf(sent), away.beside(failed, emptyList()))
        // It did.
        assertEquals(emptyList<ProposalForm>(), away.beside(nothing.copy(sentIds = setOf(sent.attempt.id)), emptyList()))
        val app = Files.readString(MeetingsContractHarness.findRepositoryFile("android-app/app/src/main/java/za/org/congregationassistant/CongregationAssistantApp.kt"))
        assertTrue(app.contains("val noticesWriting = rememberProposalForms()"))
        val leaves = app.substringAfter("LaunchedEffect(surface, state.messageSending) {").substringBefore("\n    }\n")
        assertTrue(leaves.contains("noticesWriting.value = noticesWriting.value.withFiles(state.proposalFiles).unfinished()"))
        assertTrue(leaves.contains("if (!state.messageSending) noticesPosting.value = noticesPosting.value.unfinished()"))
        assertTrue(app.contains("writing = noticesWriting,") && app.contains("writing = noticesPosting,"))
        // Whichever screen is open: otherwise it comes back once Android has closed the app.
        val settles = app.substringAfter("LaunchedEffect(noticeApprovals, state.messages) {").substringBefore("\n    }\n")
        assertTrue(settles.contains("noticesWriting.value.beside(noticeApprovals, state.messages?.messages.orEmpty())"))
    }

    @Test
    fun `an answer to what an earlier try said never takes away what is written now`() {
        // The answers to both tries were lost; the first one arrived, and was approved.
        val form = written(written(ProposalForm()).sent(), "Other words.").sent()
        val answered = nothing.copy(list = elder.copy(waiting = emptyList(), answered = listOf(elder.answered.first().copy(id = form.attempt.id))))
        assertEquals(form, listOf(form).beside(answered, emptyList()).single())
        // Sent once more, WordPress says that it has other words: they can go as a notice of their own,
        // also when the app was away and hears of both at once.
        val exists = ApiException(status = 409, code = "clm_proposal_exists", message = "No.")
        val refused = FailedNoticeTry(form.attempt, form.attempt.failed(exists))
        listOf(
            listOf(form).beside(answered.copy(failedTry = refused), emptyList()),
            listOf(form).beside(nothing.copy(failedTry = refused), emptyList()).beside(answered.copy(failedTry = refused), emptyList()),
        ).forEach { forms ->
            val own = forms.single()
            assertEquals(form.words, own.words)
            assertNotEquals(form.attempt.id, own.sent().attempt.id)
        }
    }

    @Test
    fun `a change follows its notice, and shows when that says something else`() {
        val form = written(ProposalForm.of(notice, first))
        val now = notice.copy(body = "Read it by Friday.")
        // Until the board was read after the revision, nothing is known.
        assertEquals(form, listOf(form).beside(nothing.copy(revisions = null), emptyList()).single())
        assertEquals(form, listOf(form).beside(nothing, listOf(notice)).single())
        val behind = listOf(form).beside(nothing.copy(revisions = mapOf("notice-1" to second)), listOf(now)).single()
        assertTrue(behind.noticeChanged && behind.isChange)
        assertEquals("Another text.", behind.words.text)
        assertEquals(second, behind.words.draft().revision)
        assertEquals(form.attempt.id, behind.attempt.id)
        // Nothing written yet: it simply starts with what the notice says now.
        val untouched = listOf(ProposalForm.of(notice, first)).beside(nothing.copy(revisions = mapOf("notice-1" to second)), listOf(now)).single()
        assertEquals(now.body, untouched.words.text)
        assertFalse(untouched.noticeChanged)
        // It has no end date any more, so there is none to keep.
        val standing = listOf(form).beside(nothing.copy(revisions = mapOf("notice-1" to second)), listOf(now.copy(isStanding = true))).single()
        assertFalse(standing.keepsEnd)
        assertEquals(DEFAULT_NOTICE_DAYS, standing.words.expiryDays)
    }

    @Test
    fun `a change to a notice that has gone is a new notice`() {
        val gone = nothing.copy(revisions = emptyMap())
        val form = listOf(written(ProposalForm.of(notice, first))).beside(gone, emptyList()).single()
        assertTrue(form.noticeGone)
        assertFalse(form.isChange || form.keepsEnd)
        assertEquals("Another text.", form.words.text)
        assertNull(form.words.draft().revision)
        // It has no end date to keep, so it needs days.
        assertEquals(DEFAULT_NOTICE_DAYS, form.words.draft().expiryDays)
        assertEquals(emptyList<ProposalForm>(), listOf(ProposalForm.of(notice, first)).beside(gone, emptyList()))
    }

    @Test
    fun `what was taken back is in the form again, under a new id`() {
        val back = ProposalForm.of(NoticeTakenBack(new, null))
        assertEquals(listOf(new.title, new.body, "schedules", "group", 4, 14), with(back.words) { listOf(title, text, category, audienceType, audienceGroupId, expiryDays) })
        assertTrue(back.takenBack && back.holdsWords)
        assertFalse(back.isChange || back.noticeGone || back.noticeChanged)
        assertNotEquals(new.id, back.attempt.id)
        assertNull(back.attempt.sentWords)

        val changing = ProposalForm.of(NoticeTakenBack(change, first))
        assertEquals("notice-1", changing.words.editingId)
        assertEquals(first, changing.words.revision)
        assertTrue(changing.keepsEnd)
        assertNull(changing.words.expiryDays)
        // It could not be approved any more, as the notice says something else by now.
        assertTrue(ProposalForm.of(NoticeTakenBack(change.copy(outdated = true), second)).noticeChanged)
        // The notice is off the board.
        listOf(NoticeTakenBack(change.copy(current = null, outdated = true), null), NoticeTakenBack(change, null)).forEach {
            val gone = ProposalForm.of(it)
            assertTrue(gone.noticeGone)
            assertFalse(gone.isChange || gone.noticeChanged || gone.keepsEnd)
            assertEquals(DEFAULT_NOTICE_DAYS, gone.words.expiryDays)
        }
    }

    /** The form for the elder's answer at [index]: 0 a new notice, 1 a change that came too late. */
    private fun revised(index: Int, revision: String? = second.takeIf { index == 1 }): ProposalForm =
        elder.answered[index].let { ProposalForm.of(it, requireNotNull(it.sent), revision) }

    @Test
    fun `what was not approved is in the form again, with the reason, as another notice`() {
        val lifts = revised(0)
        assertEquals("Who needs a lift to the convention?" to 30, lifts.words.text to lifts.words.expiryDays)
        assertEquals("Please say which days it is for, and who to call about the lifts.", lifts.reason)
        assertNotEquals(elder.answered[0].id, lifts.attempt.id)
        assertFalse(lifts.isChange || lifts.takenBack || lifts.noticeChanged)
        // WordPress still has this text, so there is nothing to lose until it is changed.
        assertFalse(lifts.holdsWords)
        assertEquals(emptyList<ProposalForm>(), listOf(lifts).unfinished())

        // It is made on what the notice says now, and compared with that.
        val late = revised(1)
        assertEquals("notice-1" to second, late.words.editingId to late.words.draft().revision)
        assertTrue(late.noticeChanged && late.keepsEnd)
        assertFalse(elder.answered[1].let { ProposalForm.of(it, requireNotNull(it.sent).copy(outdated = false), second) }.noticeChanged)
        val gone = revised(1, revision = null)
        assertTrue(gone.noticeGone)
        assertFalse(gone.isChange || gone.noticeChanged)
        assertEquals(DEFAULT_NOTICE_DAYS, gone.words.expiryDays)
    }

    @Test
    fun `the button opens what was corrected already`() {
        val corrected = written(revised(0), "Who needs a lift on Friday?")
        val other = written(ProposalForm())
        assertEquals(listOf(other, corrected), listOf(corrected, other).opening(revised(0)))
        // Not one that is about another answer, nor what stands under "Write a notice".
        assertEquals(3, listOf(corrected, other).opening(revised(1)).size)
        assertNull(listOf(corrected).opening(ProposalForm()).last().revisionOf)
        // It was sent again and taken back: those are the latest words of it.
        val back = ProposalForm.of(NoticeTakenBack(new.copy(revises = elder.answered[0].id), null))
        assertEquals(listOf(other, back), listOf(back, other).opening(revised(0)))
    }

    @Test
    fun `whose text is sent again goes with it, also after it was taken back, and never to an older plugin`() {
        val id = elder.answered[0].id
        assertEquals(id, revised(0).revises)
        val back = ProposalForm.of(NoticeTakenBack(new.copy(revises = id), null))
        assertEquals(id to null, back.revises to back.revisionOf)
        assertNull(ProposalForm.of(NoticeTakenBack(new, null)).revises)
        val older = elder.answered[0].copy(resent = null)
        assertEquals(id to null, ProposalForm.of(older, requireNotNull(older.sent), null).let { it.revisionOf to it.revises })
        // Which words it stands for is another matter, so a lost answer is still found.
        val draft = revised(0).words.draft()
        assertEquals(NoticeProposalAttempt("a").sending(draft), NoticeProposalAttempt("a").sending(draft.copy(revises = id)))
    }

    @Test
    fun `an answer to be corrected is not folded away until the person folds it`() {
        assertTrue(answersOpen(fold = null, seen = emptyList(), toRevise = listOf("a")))
        assertFalse(answersOpen(fold = null, seen = emptyList(), toRevise = emptyList()))
        assertFalse(answersOpen(fold = false, seen = listOf("a", "b"), toRevise = listOf("a")))
        // Another one was not approved since.
        assertTrue(answersOpen(fold = false, seen = listOf("a"), toRevise = listOf("b", "a")))
        assertTrue(answersOpen(fold = true, seen = emptyList(), toRevise = emptyList()))
        // Who approves has none of their own to correct.
        assertEquals(emptyList<String>(), approver.copy(answered = elder.answered).answersToRevise())
    }

    @Test
    fun `a text that was not approved is never replaced by the notice's own`() {
        val untouched = revised(1).copy(noticeChanged = false)
        val later = nothing.copy(revisions = mapOf("notice-1" to "3".repeat(32)))
        val beside = listOf(untouched).beside(later, listOf(notice.copy(body = "Read it by Friday."))).single()
        assertEquals("Please read the letter before Thursday.", beside.words.text)
        assertTrue(beside.noticeChanged)
        assertEquals("3".repeat(32), beside.words.revision)
        val gone = listOf(untouched).beside(nothing.copy(revisions = emptyMap()), emptyList()).single()
        assertTrue(gone.noticeGone)
        assertEquals(untouched.words.text, gone.words.text)
    }

    // ---- Their files -----------------------------------------------------------------

    private val invitation = NoticeAttachment("file-7", "Invitation.pdf", "application/pdf", 14L)
    private val picked = NoticeFile("Map.pdf", "application/pdf", ByteArray(9))

    @Test
    fun `what was taken back or not approved comes back with its files, and a change has none`() {
        val item = new.copy(body = "", attachments = listOf(invitation))
        val back = ProposalForm.of(NoticeTakenBack(item, null))
        assertEquals("" to listOf("file-7"), back.draft().let { it.body to it.keptFiles })
        val declined = elder.answered[0].copy(sent = item)
        val revised = ProposalForm.of(declined, item, null)
        assertEquals(listOf("file-7") to declined.id, revised.draft().let { it.keptFiles to it.revises })
        // Taken out of the form, the file is not sent, and that is something to lose.
        val without = revised.copy(kept = emptyList(), written = true)
        assertEquals(emptyList<String>(), without.draft().keptFiles)
        assertTrue(without.holdsWords)
        listOf(ProposalForm.of(notice.copy(attachments = listOf(invitation)), first), ProposalForm.of(NoticeTakenBack(change, first))).forEach {
            assertEquals(0, it.draft().run { keptFiles.size + files.size })
        }
    }

    @Test
    fun `a notice that is only a file is not lost on another screen or a turned phone`() {
        val form = ProposalForm()
        val files = mapOf(form.id to listOf(picked))
        assertEquals(emptyList<ProposalForm>(), listOf(form).unfinished())
        assertEquals(listOf(picked), listOf(form).withFiles(files).unfinished().single().draft().files)
        // Android has the names and ids of those that WordPress has; the app's memory has the ones that were picked.
        val back = ProposalForm.of(NoticeTakenBack(new.copy(attachments = listOf(invitation)), null)).copy(files = listOf(picked))
        val turned = restored(listOf(back))
        assertEquals(listOf(back.copy(files = emptyList(), lost = listOf(picked.picked))), turned)
        assertEquals(listOf(back), turned.beside(nothing.copy(files = mapOf(back.id to listOf(picked))), emptyList()))
        // They stay the form's own when its notice gets another id, and are never another form's.
        val taken = back.sent().let { nothing.copy(files = mapOf(back.id to listOf(picked)), failedTry = FailedNoticeTry(it.attempt, NoticeProposalAttempt())) to it }
        val (after, other) = listOf(taken.second, written(ProposalForm())).beside(taken.first, emptyList())
        assertNotEquals(taken.second.attempt.id, after.attempt.id)
        assertEquals(listOf(picked) to emptyList<NoticeFile>(), after.files to other.files)
    }

    @Test
    fun `files that went with a closed app are named, and a notice that arrived is not sent twice`() {
        val map = picked.picked
        val sent = written(ProposalForm(kept = listOf(invitation), files = listOf(picked))).sent()
        val back = restored(listOf(sent)).beside(nothing, emptyList()).single()
        assertEquals(sent.copy(files = emptyList(), lost = listOf(map)), back)
        assertEquals("Your phone closed the app, and the file went with it. Add it again: Map.pdf.", filesLostNote(back.lost))
        assertEquals("Your phone closed the app, and the files went with it. Add them again: Map.pdf, Map.pdf.", filesLostNote(listOf(map, map)))
        // It stays lost however often Android closes the app.
        assertEquals(listOf(back), restored(listOf(back)))

        // WordPress has it with its file, although the answer never came: the form goes.
        fun waits(size: Long) = nothing.copy(
            list = elder.copy(
                waiting = listOf(
                    new.copy(
                        id = sent.attempt.id, title = "Title", body = "Another text.", category = "general", audienceType = "all", audienceGroupId = null,
                        expiryDays = 30, attachments = listOf(invitation, NoticeAttachment("file-9", "Map.pdf", "application/pdf", size)),
                    ),
                ),
            ),
        )
        assertEquals(emptyList<ProposalForm>(), listOf(back).beside(waits(9L), emptyList()))
        assertEquals(listOf(back), listOf(back).beside(waits(8L), emptyList()))
        // Something else was written since: that is not the one that waits.
        val more = back.copy(words = back.words.copy(text = "Another text, and more."))
        assertEquals(listOf(more), listOf(more).beside(waits(9L), emptyList()))

        // Added again it is the same notice as before, and another file does not hide what is missing.
        fun with(vararg files: NoticeFile) = listOf(back).beside(nothing.copy(files = mapOf(back.id to files.toList())), emptyList()).single()
        assertEquals(sent, with(picked))
        assertEquals(sent.attempt, with(picked).sent().attempt)
        assertEquals(listOf(map), with(NoticeFile("Other.pdf", "application/pdf", ByteArray(3))).lost)
        // Sent without it, the form goes with the answer.
        val without = back.sent()
        assertEquals(emptyList<ProposalForm>(), listOf(without).beside(nothing.copy(sentIds = setOf(without.attempt.id)), emptyList()))

        // Only a file was picked: the form stays on another screen, to say so, and closes without a question.
        val only = restored(listOf(ProposalForm(files = listOf(picked))))
        assertEquals(only, only.unfinished())
        assertFalse(only.single().holdsWords)
    }

    @Test
    fun `an unfinished notice of the version before the update comes back`() {
        val form = written(ProposalForm()).sent()
        val saved = with(ProposalForm.ListSaver) { SaverScope { true }.save(listOf(form)) } as List<*>
        val before = saved.map { ArrayList((it as List<*>).take(12)) }
        assertEquals(listOf(form), ProposalForm.ListSaver.restore(before))
    }

    @Test
    fun `a form with files goes once WordPress has them too`() {
        val form = written(ProposalForm(kept = listOf(invitation), files = listOf(picked)), "").sent()
        val approvals = nothing.copy(files = mapOf(form.id to form.files))
        // WordPress gave the picked one an id, and perhaps another name.
        fun waits(vararg files: NoticeAttachment) = approvals.copy(
            list = elder.copy(
                waiting = listOf(
                    new.copy(
                        id = form.attempt.id, title = "Title", body = "", category = "general", audienceType = "all", audienceGroupId = null,
                        expiryDays = 30, attachments = files.toList(),
                    ),
                ),
            ),
        )
        val map = NoticeAttachment("file-9", "Map-1.pdf", "application/pdf", 9L)
        assertEquals(emptyList<ProposalForm>(), listOf(form).beside(waits(invitation, map), emptyList()))
        listOf(waits(map), waits(invitation), waits(invitation, map.copy(byteSize = 8L)), waits(invitation, map, map)).forEach {
            assertEquals(listOf(form), listOf(form).beside(it, emptyList()))
        }
        assertEquals(emptyList<ProposalForm>(), listOf(form).beside(approvals.copy(sentIds = setOf(form.attempt.id)), emptyList()))
        // Another file was added while the answer was lost: that is a notice of its own.
        val more = approvals.copy(sentIds = setOf(form.attempt.id), files = mapOf(form.id to listOf(picked, picked)))
        assertNotEquals(form.attempt.id, listOf(form).beside(more, emptyList()).single().attempt.id)
    }

    @Test
    fun `a file that WordPress no longer has leaves the form, and nothing else does`() {
        val form = written(ProposalForm(kept = listOf(invitation), files = listOf(picked))).sent()
        val gone = nothing.copy(files = mapOf(form.id to listOf(picked)), failedTry = FailedNoticeTry(form.attempt, form.attempt, keptFilesGone = true))
        val after = listOf(form).beside(gone, emptyList()).single()
        assertEquals(form.copy(kept = emptyList()), after)
        // Sent again without it, it is still the same notice.
        assertEquals(form.attempt.id, after.sent().attempt.id)
        // Any other failure leaves the files as they are.
        val offline = gone.copy(failedTry = FailedNoticeTry(form.attempt, form.attempt))
        assertEquals(form, listOf(form).beside(offline, emptyList()).single())
    }

    @Test
    fun `the app holds the picked files for as long as their form is there`() {
        val app = Files.readString(MeetingsContractHarness.findRepositoryFile("android-app/app/src/main/java/za/org/congregationassistant/CongregationAssistantApp.kt"))
        assertTrue(app.contains("viewModel.keepProposalFilesOf(noticesWriting.value.map { it.id }.toSet())"))
    }

    private fun restored(forms: List<ProposalForm>): List<ProposalForm> {
        val saved = with(ProposalForm.ListSaver) { SaverScope { true }.save(forms) }
        return saved?.let(ProposalForm.ListSaver::restore).orEmpty()
    }

    @Test
    fun `a turned phone brings every unfinished form back whole`() {
        val forms = listOf(
            written(ProposalForm()).sent(),
            ProposalForm.of(NoticeTakenBack(change, first)).copy(noticeChanged = true),
            ProposalForm.of(NoticeTakenBack(change.copy(revises = "sent-before"), null)),
            revised(0),
            written(revised(1)),
            // Its notice got another id since, and the form is the same.
            ProposalForm.of(NoticeTakenBack(new.copy(attachments = listOf(invitation)), null)).copy(attempt = NoticeProposalAttempt()),
        )
        assertEquals(forms, restored(forms))
        assertEquals(emptyList<ProposalForm>(), restored(emptyList()))
    }

    // ---- What waits ------------------------------------------------------------------

    @Test
    fun `the section is there only when it has something`() {
        assertEquals(emptyList<NoticeApprovalRow>(), noticeApprovalRows(null))
        assertEquals(emptyList<NoticeApprovalRow>(), noticeApprovalRows(nothing))
        assertEquals(emptyList<NoticeApprovalRow>(), noticeApprovalRows(nothing.copy(list = null, reading = true)))
        assertEquals(listOf(NoticeApprovalRow.NotLoaded), noticeApprovalRows(nothing.copy(list = null, readFailed = true)))
        val rows = noticeApprovalRows(NoticeApprovals(canApprove = true, list = approver, readFailed = true))
        assertEquals(
            listOf(NoticeApprovalRow.NotLoaded, NoticeApprovalRow.Heading) + approver.waiting.map(NoticeApprovalRow::Waiting) +
                NoticeApprovalRow.Answered(approver.answered, 30),
            rows,
        )
        assertEquals(rows.size, rows.map { it.key }.toSet().size)
        assertEquals(1, noticeApprovalRows(nothing.copy(list = elder.copy(waiting = emptyList()))).size)
    }

    @Test
    fun `a change shows what the notice says now, and which of it would be another`() {
        val now = noticeWords(requireNotNull(change.current), zone)
        assertEquals(
            listOf(
                NoticeWords("Title", "Letter from the branch"),
                NoticeWords("Text", "Please read the letter.\nIt is about the convention."),
                NoticeWords("Category", "Letters"),
                NoticeWords("Who sees it", "Elders"),
                NoticeWords("Shown", "Until Thu 24 Jan 2030"),
            ),
            now,
        )
        fun changed(item: NoticeProposal) = changedWords(noticeWords(item, zone), now).filter { it.second }.map { it.first.label }
        assertEquals(listOf("Text"), changed(change))
        assertEquals(
            listOf("Title", "Text", "Category", "Who sees it", "Shown"),
            changed(change.copy(title = "Other", category = "general", audienceType = "all", audienceLabel = "All publishers", expiryDays = 14)),
        )
        // What stays the same is read once, in the notice as it would be.
        assertEquals(listOf("Text"), replacedWords(now, noticeWords(change, zone)).map { it.label })
        assertEquals(now, replacedWords(now, now))
        // The notice alone has nothing to be compared with.
        assertTrue(changedWords(now, null).none { it.second })
        assertEquals(now, noticeWords(notice, zone))
        assertEquals("No title", noticeWords(notice.copy(title = ""), zone).first().words)
    }

    @Test
    fun `taking the text away is a change that can be seen`() {
        val now = noticeWords(requireNotNull(change.current), zone)
        val without = change.copy(body = "")
        assertEquals(NoticeWords("Text", "Only the file, no text") to true, changedWords(noticeWords(without, zone), now)[1])
        // A notice that has no text now, and stays so.
        val before = noticeWords(requireNotNull(change.current).copy(body = ""), zone)
        assertEquals(NoticeWords("Text", "Only the file, no text") to false, changedWords(noticeWords(without, zone), before)[1])

        // The form starts with nothing in it, never with those words, and finds what was sent when its answer was lost.
        val form = ProposalForm.of(notice.copy(body = ""), first)
        assertEquals("", form.words.text)
        assertEquals("", ProposalForm.of(NoticeTakenBack(without, first)).words.text)
        val sent = form.copy(words = form.words.copy(title = "Title"), written = true).sent()
        val waits = nothing.copy(list = elder.copy(waiting = listOf(without.copy(id = sent.attempt.id, title = "Title"))))
        assertEquals(emptyList<ProposalForm>(), listOf(sent).beside(waits, listOf(notice)))
    }

    @Test
    fun `how long one is to show counts from its approval`() {
        assertEquals("14 days from the day it is approved", proposalEnd(new, zone))
        assertEquals("Until it is turned off", proposalEnd(new.copy(isStanding = true, expiryDays = null), zone))
        assertEquals("Until Thu 24 Jan 2030", proposalEnd(change, zone))
        assertEquals("Keeps its end date", proposalEnd(change.copy(current = null), zone))
    }

    @Test
    fun `the question before an answer says what it does`() {
        assertEquals("Approve this notice?", decisionTitle(new, approve = true))
        assertEquals("Approve this change?", decisionTitle(change, approve = true))
        assertEquals("Answer “Not approved”?", decisionTitle(change, approve = false))
        assertEquals(
            "“Hall cleaning”, from Eli Elder. For: Group 3.\n\nIt goes on the notice board now, and the phones of those who see it " +
                "are told there is a new notice. You can’t change your answer afterwards.",
            decisionText(new, approve = true),
        )
        assertEquals(
            "“Hall cleaning”, from Eli Elder.\n\nIt does not go on the notice board, and Eli Elder can see that it was not approved. " +
                "You can’t change your answer afterwards.",
            decisionText(new, approve = false),
        )
        // Its files go on the board too, so it says that there are some.
        val withFiles = new.copy(attachments = listOf(invitation, invitation.copy(id = "file-8", fileName = "Map.png", mimeType = "image/png")))
        assertTrue(decisionText(withFiles, approve = true).startsWith("“Hall cleaning”, from Eli Elder. For: Group 3. Attached: 1 PDF document and 1 picture.\n"))
        assertFalse(decisionText(withFiles, approve = false).contains("Attached"))
        assertTrue(decisionText(change, approve = true).contains("The notice on the board is changed now. Phones are not told again."))
        assertTrue(decisionText(change, approve = false).contains("The notice stays as it is, and Eli Elder can see that the change was not approved."))
    }

    @Test
    fun `the question about a reason says who reads it, or what is read without one`() {
        assertEquals("Eli Elder reads it with your answer, and can correct the text and send it again.", reasonHelp(new))
        assertEquals(
            "Without a reason, Eli Elder reads that the notice was changed or taken down meanwhile.",
            reasonHelp(change.copy(outdated = true)),
        )
        // One's own change that waits stands in the way of a second one to that notice.
        assertEquals(setOf("notice-1"), elder.copy(waiting = listOf(new, change)).changesWaiting())
        assertEquals(emptySet<String>(), approver.changesWaiting())
    }

    @Test
    fun `what was answered says by whom and when`() {
        val item = approver.answered.first()
        assertEquals("Not approved by Sam Secretary, Sun 6 Jan, 19:30", answeredBy(item, zone, is24Hour = true))
        assertEquals("Approved, Sun 6 Jan, 7:30 PM", answeredBy(item.copy(approved = true, resolvedByName = null), zone, is24Hour = false))
        assertEquals("Notice from Eli Elder", answeredFrom(item, canApprove = true))
        assertEquals("Change", answeredFrom(item.copy(isChange = true), canApprove = false))
    }

    @Test
    fun `nothing says any more that the Service Overseer posts notices`() {
        fun source(path: String) = Files.readString(MeetingsContractHarness.findRepositoryFile("android-app/app/src/main/$path"))
        val strings = source("res/values/strings.xml").substringAfter("congregation_message_channel_description\">").substringBefore("<")
        assertEquals("New notices on the notice board", strings)
        assertTrue(MESSAGE_NOTIFICATION_INFO.startsWith("The Coordinator or Secretary posts notices on the notice board, and approves those"))
        assertFalse(MESSAGE_NOTIFICATION_INFO.contains("Service Overseer"))
    }

    @Test
    fun `kept files remember which proposal holds them across revision, take back, and state save`() {
        val withFile = new.copy(attachments = listOf(invitation))
        val takenBackForm = ProposalForm.of(NoticeTakenBack(withFile, first))
        assertEquals(withFile.id, takenBackForm.keptFrom)
        assertEquals(listOf(invitation), takenBackForm.kept)

        val declined = elder.answered.first()
        val revisedForm = ProposalForm.of(declined, withFile.copy(id = declined.id), revision = null)
        assertEquals(declined.id, revisedForm.keptFrom)

        val scope = SaverScope { true }
        val saved = with(ProposalForm.ListSaver) { checkNotNull(scope.save(listOf(takenBackForm, revisedForm))) }
        val restored = checkNotNull(ProposalForm.ListSaver.restore(saved))
        assertEquals(listOf(takenBackForm, revisedForm), restored)
    }
}

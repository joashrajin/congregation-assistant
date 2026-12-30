package za.org.congregationassistant.ui

import java.io.File
import java.time.ZoneId
import java.util.Locale
import org.junit.Assert.assertEquals
import org.junit.Assert.assertFalse
import org.junit.Assert.assertNull
import org.junit.Assert.assertTrue
import org.junit.Test
import za.org.congregationassistant.data.ApiException
import za.org.congregationassistant.data.CongregationMessage
import za.org.congregationassistant.data.CongregationMessages
import za.org.congregationassistant.data.NoticeAttachment
import za.org.congregationassistant.data.NoticeFile
import za.org.congregationassistant.data.NoticeGroupOption
import za.org.congregationassistant.data.noticeFileUploadName
import za.org.congregationassistant.ui.screens.NoticeForm
import za.org.congregationassistant.ui.screens.noticeDate
import za.org.congregationassistant.ui.screens.noticeFacts
import za.org.congregationassistant.ui.screens.noticeFilesHelp
import za.org.congregationassistant.ui.screens.noticePinnedText
import za.org.congregationassistant.ui.screens.noticePreview

class NoticeBoardFormTest {
    private val notice = CongregationMessage(
        id = "n-1",
        body = "Please read.",
        authorName = "Sam",
        createdAt = "2030-01-10 09:00:00",
        expiresAt = "2030-02-10 23:30:00",
        mine = true,
        title = "Letter",
        category = "letters",
        isPinned = true,
        audienceType = "group",
        audienceGroupId = 4,
        audienceLabel = "Group 3",
        attachments = listOf(NoticeAttachment("f-1", "a.pdf", "application/pdf", 10L)),
    )
    private val groups = listOf(NoticeGroupOption(4, "Group 3"))

    @Test
    fun `a change keeps the end date unless days are chosen`() {
        val form = NoticeForm.of(notice)
        assertNull(form.draft().expiryDays)
        assertEquals(14, form.copy(expiryDays = 14).draft().expiryDays)
        // One without an end date needs days as soon as it gets one.
        assertEquals(30, NoticeForm.of(notice.copy(isStanding = true)).copy(isStanding = false).draft().expiryDays)
        assertEquals(30, NoticeForm().draft().expiryDays)
    }

    @Test
    fun `a change says which notice it was made on and leaves a pin nobody touched alone`() {
        val opened = notice.copy(revision = "r-1")
        val form = NoticeForm.of(opened)
        assertEquals("r-1", form.draft().revision)
        assertNull(form.draft().isPinned)
        assertEquals(false, form.copy(isPinned = false).draft().isPinned)
        // Unpinned meanwhile: the box shows it, and saving does not pin it again.
        val unpinned = form.withPin(false)
        assertFalse(unpinned.isPinned)
        assertNull(unpinned.draft().isPinned)
        assertEquals("r-1", unpinned.draft().revision)
        // Once a pin was sent it is always sent: WordPress may have saved it although its answer was lost.
        assertEquals(true, form.copy(isPinned = false).sent().copy(isPinned = true).draft().isPinned)
        assertNull(form.sent().draft().isPinned)
        // The phone is turned after a failed save, and the list is as it was: the tick stays.
        val turned = form.copy(isPinned = false).sent().withPin(true)
        assertFalse(turned.isPinned)
        assertEquals(false, turned.draft().isPinned)
        // A new notice always says it, and has none to name.
        assertEquals(false, NoticeForm().withPin(true).draft().isPinned)
        assertNull(NoticeForm().draft().revision)
    }

    @Test
    fun `pinning a notice names the one it takes the pin from`() {
        val other = notice.copy(id = "notice-other", title = "Convention badges", isPinned = true)
        val board = listOf(other, notice.copy(isPinned = false))
        assertEquals("Notice pinned in place of “Convention badges”.", noticePinnedText(board, notice.id, pinned = true))
        assertEquals("Notice pinned in place of “the other one”.", noticePinnedText(listOf(other.copy(title = "")), notice.id, pinned = true))
        assertEquals("Notice pinned.", noticePinnedText(listOf(other), other.id, pinned = true))
        assertEquals("Notice pinned.", noticePinnedText(listOf(notice.copy(isPinned = false)), notice.id, pinned = true))
        assertEquals("Notice unpinned.", noticePinnedText(board, other.id, pinned = false))
    }

    @Test
    fun `the read a tapped notification asked for brings the notices into view, once`() {
        val poster = AppUiState(
            messages = CongregationMessages(listOf(notice), canSend = true, version = "v1"),
            tappedNotices = TappedNotices.READING,
        )
        assertEquals(TappedNotices.READ, poster.withTappedNoticesRead().tappedNotices)
        // A board without the form starts with its notices, but one may be open in full in front of them.
        assertEquals(TappedNotices.READ, poster.copy(messages = poster.messages?.copy(canSend = false)).withTappedNoticesRead().tappedNotices)
        // That read failed and there is nothing to bring into view: the next one that answers does it.
        val failed = poster.copy(messages = null)
        assertEquals(failed, failed.withTappedNoticesRead())
        // Not after an ordinary read, nor again once it has been done.
        listOf(TappedNotices.NONE, TappedNotices.READ).forEach { before ->
            assertEquals(before, poster.copy(tappedNotices = before).withTappedNoticesRead().tappedNotices)
        }
        assertEquals(TappedNotices.NONE, AppUiState().tappedNotices)
        // Screens that were emptied have nothing left to bring into view.
        assertEquals(TappedNotices.NONE, poster.withoutConnectedData().tappedNotices)
    }

    @Test
    fun `a notice needs a title, a text and a group that is still there`() {
        val form = NoticeForm.of(notice)
        assertTrue(form.canSave(groups))
        assertEquals("Group 3", form.audienceText(groups))
        assertFalse(form.canSave(emptyList()))
        assertFalse(form.copy(title = "  ").canSave(groups))
        assertFalse(form.copy(text = "\n").canSave(groups))
        assertFalse(form.copy(title = "a".repeat(121)).canSave(groups))
        assertFalse(form.copy(text = "a".repeat(4001)).canSave(groups))
        assertTrue(form.copy(audienceType = "elders").canSave(emptyList()))
    }

    @Test
    fun `with a document a notice needs no text`() {
        val form = NoticeForm(title = "Announcements", text = " \n")
        assertTrue(form.canSave(groups, textOptional = true))
        assertFalse(form.canSave(groups))
        assertFalse(form.copy(title = "").canSave(groups, textOptional = true))
        assertFalse(form.copy(text = "a".repeat(4001)).canSave(groups, textOptional = true))

        // Said only when it has a title, neither of the two, and a document can be added.
        val board = CongregationMessages(emptyList(), canSend = true, version = "a".repeat(32), attachmentsEnabled = true, textOptional = true)
        assertTrue(form.needsTextOrDocument(board, fileCount = 0))
        assertFalse(form.needsTextOrDocument(board, fileCount = 1))
        assertFalse(form.copy(text = "Please read.").needsTextOrDocument(board, fileCount = 0))
        assertFalse(NoticeForm().needsTextOrDocument(board, fileCount = 0))
        listOf(null, board.copy(attachmentsEnabled = false), board.copy(textOptional = false)).forEach {
            assertFalse(form.needsTextOrDocument(it, fileCount = 0))
        }

        assertEquals(
            "A PDF or a picture. With a file, the text is optional. Up to 3 files, 8 MB each, 11 MB together.",
            noticeFilesHelp(board, savedAtOnce = false),
        )
        assertEquals(
            "A PDF or a picture. Up to 3 files, 8 MB each, 11 MB together. They are added and removed at once, without Save changes.",
            noticeFilesHelp(board.copy(textOptional = false), savedAtOnce = true),
        )
    }

    @Test
    fun `a notice without a text says on its card what its files are`() {
        val pdf = notice.attachments.single()
        val document = notice.copy(body = "")
        fun line(vararg types: String) = document.copy(attachments = types.mapIndexed { index, type -> pdf.copy(id = "f-$index", mimeType = type) }).textOrFiles
        val picture = "image/jpeg"
        assertEquals(
            listOf("Picture", "PDF document", "2 pictures", "2 PDF documents and 1 picture"),
            listOf(line(picture), line(pdf.mimeType), line(picture, "image/webp"), line(pdf.mimeType, picture, pdf.mimeType)),
        )
        assertEquals("Please read.", notice.textOrFiles)
        // Its file is of a kind this version leaves out.
        assertEquals("", line())
    }

    @Test
    fun `a file that WordPress would refuse is refused before it is sent`() {
        val board = CongregationMessages(emptyList(), canSend = true, version = "a".repeat(32), attachmentsEnabled = true)
        fun file(size: Int, type: String = "application/pdf") = NoticeFile("a.pdf", type, ByteArray(size))
        val megabyte = 1024 * 1024
        assertNull(noticeFileProblem(file(8 * megabyte), listOf(3L * megabyte), board))
        assertTrue(noticeFileProblem(file(8 * megabyte), listOf(3L * megabyte + 1), board)!!.contains("11 MB together"))
        assertTrue(noticeFileProblem(file(8 * megabyte + 1), emptyList(), board)!!.contains("larger than 8 MB"))
        assertTrue(noticeFileProblem(file(1), listOf(1L, 1L, 1L), board)!!.contains("up to 3 files"))
        assertTrue(noticeFileProblem(file(1, "text/html"), emptyList(), board)!!.contains("PDF, JPEG, PNG or WebP"))
        assertTrue(noticeFileProblem(file(0), emptyList(), board)!!.contains("empty"))
        assertTrue(noticeFileProblem(null, emptyList(), board)!!.contains("could not be read"))
    }

    @Test
    fun `a file goes under a name WordPress accepts for its type`() {
        assertEquals("Letter.PDF", noticeFileUploadName("Letter.PDF", "application/pdf"))
        assertEquals("photo.jpeg", noticeFileUploadName("photo.jpeg", "image/jpeg"))
        // Offered by its title alone, or by a title with a dot in it.
        assertEquals("Letter.pdf", noticeFileUploadName("Letter", "application/pdf"))
        assertEquals("Letter v1.2.pdf", noticeFileUploadName("Letter v1.2", "application/pdf"))
        // Not a type a notice can have: that is refused by its own message.
        assertEquals("notes.txt", noticeFileUploadName("notes.txt", "text/plain"))
    }

    @Test
    fun `what WordPress says about a notice or its file reaches the person`() {
        for ((status, code) in listOf(
            409 to "clm_too_many_messages",
            409 to "clm_attachment_quota_exceeded",
            400 to "clm_attachment_too_large",
            503 to "clm_attachments_unavailable",
            503 to "clm_attachment_failed",
            409 to "clm_file_required",
        )) {
            assertEquals("From WordPress.", ApiException(status, code, "From WordPress.").userMessage)
        }
    }

    @Test
    fun `a file no app can open is said in its notice's own window too`() {
        val file = PdfShare("content://notices/1", "a.pdf", "", openAs = "application/pdf", noticeId = "n-1")
        val failed = AppUiState(pdfShare = file).withoutAppForPdf()
        assertNull(failed.pdfShare)
        assertEquals(NOTICE_FILE_NO_APP_MESSAGE, failed.error)
        assertEquals(NoticeFileError("n-1", NOTICE_FILE_NO_APP_MESSAGE), failed.noticeFileError)
        // A shared PDF is no notice's.
        val shared = AppUiState(pdfShare = PdfShare("content://reports/1", "report.pdf", "October 2026")).withoutAppForPdf()
        assertEquals(REPORT_PDF_NO_APP_MESSAGE, shared.error)
        assertNull(shared.noticeFileError)
        assertEquals(AppUiState(error = "Earlier"), AppUiState(error = "Earlier").withoutAppForPdf())
    }

    @Test
    fun `the notice above the other pages also opens without an earlier failure`() {
        val source = File(System.getProperty("user.dir"), "src/main/java/za/org/congregationassistant/CongregationAssistantApp.kt").readText()
        val open = source.substringAfter("onOpenInFull = {").substringBefore("actionLabel")
        assertTrue(open.indexOf("viewModel.clearNoticeFileError()") in 0 until open.indexOf("openInFull = true"))
        val vm = File(System.getProperty("user.dir"), "src/main/java/za/org/congregationassistant/ui/AppViewModel.kt").readText()
        assertTrue(vm.substringAfter("fun openNoticeFile(").substringBefore("\n    }\n").contains("noticeId = noticeId.takeIf { inDialog },"))
    }

    @Test
    fun `a card says what the notice is and shows the start of a long one`() {
        assertEquals(listOf("Pinned", "Letters", "Group 3", "1 file"), noticeFacts(notice))
        assertEquals(listOf("General"), noticeFacts(notice.copy(isPinned = false, category = "general", audienceType = "all", attachments = emptyList())))
        assertEquals("short", noticePreview("short"))
        assertEquals("a".repeat(279) + "…", noticePreview("a".repeat(279) + "😀 and more"))
        // The date is the phone's own, not WordPress's UTC.
        assertEquals("Mon 11 Feb 2030", noticeDate(notice.expiresAt, ZoneId.of("Africa/Johannesburg"), Locale.UK))
    }
}

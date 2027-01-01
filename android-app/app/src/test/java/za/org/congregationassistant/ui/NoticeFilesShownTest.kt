package za.org.congregationassistant.ui

import org.junit.Assert.assertArrayEquals
import org.junit.Assert.assertEquals
import org.junit.Assert.assertFalse
import org.junit.Assert.assertTrue
import org.junit.Test
import za.org.congregationassistant.data.CongregationMessage
import za.org.congregationassistant.data.CongregationMessages
import za.org.congregationassistant.data.NoticeAttachment
import za.org.congregationassistant.data.noticeFileLabels

/** What a notice shows of its files. The web app has the same rules (tests/web-notice-files.test.mjs). */
class NoticeFilesShownTest {
    private fun file(type: String) = NoticeAttachment("f-$type", "Screenshot_2026-12-28.$type", type, 617 * 1024L)

    @Test
    fun `a file is called by its kind, with a number where there are more of them`() {
        val pdf = file("application/pdf")
        val picture = file("image/jpeg")
        assertEquals(listOf("PDF document"), noticeFileLabels(listOf(pdf)))
        assertEquals(listOf("Picture 1", "PDF document", "Picture 2"), noticeFileLabels(listOf(picture, pdf, file("image/png"))))
        assertEquals(emptyList<String>(), noticeFileLabels(emptyList()))
    }

    @Test
    fun `a screenshot stays sharp over the width of a phone, and nothing is blown up`() {
        assertEquals(720 to 1_600, previewSize(1_080, 2_400))
        assertEquals(1_600 to 1_200, previewSize(4_000, 3_000))
        assertEquals(400 to 300, previewSize(400, 300))
        assertEquals(1 to 1_600, previewSize(1, 9_000))
    }

    @Test
    fun `only the pinned notice's files are kept on the phone, the small ones, and never the elders'`() {
        fun notice(id: String, pinned: Boolean, audience: String = "all", vararg sizes: Long) = CongregationMessage(
            id = id, title = id, body = "", authorName = "Sam Secretary", createdAt = "2026-12-28 08:00:00", expiresAt = "2100-01-01 08:00:00", mine = false,
            isPinned = pinned, audienceType = audience,
            attachments = sizes.mapIndexed { index, size -> NoticeAttachment("$id-$index", "Hall.jpg", "image/jpeg", size) },
        )
        fun files(vararg notices: CongregationMessage) =
            CongregationMessages(notices.toList(), canSend = false, version = "").pinnedFiles().map { (notice, file) -> "$notice ${file.id}" }

        assertEquals(listOf("b b-0", "b b-2"), files(notice("a", false, sizes = longArrayOf(1)), notice("b", true, sizes = longArrayOf(MAX_NOTICE_PREVIEW_BYTES, MAX_NOTICE_PREVIEW_BYTES + 1L, 5))))
        assertEquals(emptyList<String>(), files(notice("a", true, "elders", 1)))
        assertEquals(emptyList<String>(), files(notice("a", false, sizes = longArrayOf(1)), notice("b", true)))
        assertEquals(emptyList<String>(), files())
    }

    @Test
    fun `the last six files that were shown are kept, and only as long as the connection`() {
        fun preview(number: Int) = NoticePreview(null, ByteArray(number))
        val seven = (1..7).fold(emptyMap<String, NoticePreview>()) { kept, number -> kept.keeping("f-$number", preview(number)) }
        assertEquals((2..7).map { "f-$it" }, seven.keys.toList())
        // One that is read again is the newest.
        val again = seven.keeping("f-2", preview(20))
        assertEquals(listOf("f-3", "f-4", "f-5", "f-6", "f-7", "f-2"), again.keys.toList())
        assertArrayEquals(ByteArray(20), again.getValue("f-2").bytes)

        assertTrue(AppUiState(noticePreviews = seven).withoutConnectedData().noticePreviews.isEmpty())
        assertFalse("Nothing of the file is in a log.", seven.getValue("f-3").toString().contains("0, 0"))
    }
}

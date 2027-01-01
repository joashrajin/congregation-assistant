package za.org.congregationassistant.ui

import android.graphics.Bitmap
import android.graphics.Color
import android.graphics.ImageDecoder
import android.graphics.pdf.PdfRenderer
import android.os.ParcelFileDescriptor
import androidx.compose.ui.graphics.ImageBitmap
import androidx.compose.ui.graphics.asImageBitmap
import androidx.core.graphics.createBitmap
import java.io.File
import java.nio.ByteBuffer
import kotlin.math.roundToInt
import za.org.congregationassistant.data.CongregationMessages
import za.org.congregationassistant.data.NoticeAttachment
import za.org.congregationassistant.ui.screens.standsOpen

/** The largest file that is read only to show it, and how many of those are kept. The web app has the same limits. */
internal const val MAX_NOTICE_PREVIEW_BYTES = 2L * 1024 * 1024
private const val NOTICE_PREVIEWS_KEPT = 6

/** The longest side of a preview, in pixels: sharp over the width of a phone, and small enough to keep a few. */
private const val PREVIEW_SIDE = 1_600

/** A notice's file as it was read to show it, kept in memory ([pinnedFiles] also on the phone). [image] is null when this phone can't draw it. */
class NoticePreview(val image: ImageBitmap?, val bytes: ByteArray) {
    override fun toString(): String = "NoticePreview(bytes=<${bytes.size} bytes>)"
}

/**
 * The files that the Overview shows as soon as the app opens, each with its notice's id: those of the pinned
 * notice that stands open there. They are read before everything else that still waits, and kept on the phone
 * while the notice is pinned (OfflineSnapshotStore.keepPinnedFile). Never one for the elders alone.
 */
internal fun CongregationMessages.pinnedFiles(): List<Pair<String, NoticeAttachment>> {
    val pinned = messages.firstOrNull { it.standsOpen } ?: return emptyList()
    return pinned.attachments.filter { it.byteSize <= MAX_NOTICE_PREVIEW_BYTES }.map { pinned.id to it }
}

/** How long the saved copy waits for them when the app opens; most take a tenth of it. */
internal const val PINNED_FILES_WAIT_MILLIS = 1_000L

/** With this one, and without the oldest when there are too many. */
internal fun Map<String, NoticePreview>.keeping(fileId: String, preview: NoticePreview): Map<String, NoticePreview> =
    (this - fileId + (fileId to preview)).entries.toList().takeLast(NOTICE_PREVIEWS_KEPT).associate { it.toPair() }

/**
 * A picture as a notice shows it, or the first page of a PDF; null when this phone can't draw it, such as
 * a PDF with a password. [cacheDir] is where the PDF stands for as long as it takes to open it.
 */
internal fun drawNoticePreview(file: NoticeAttachment, bytes: ByteArray, cacheDir: File): ImageBitmap? =
    runCatching { if (file.isPdf) firstPage(bytes, cacheDir) else picture(bytes) }.getOrNull()?.asImageBitmap()

/** A large picture gets smaller, and a small one stays as it is. */
internal fun previewSize(width: Int, height: Int): Pair<Int, Int> {
    val scale = minOf(1f, PREVIEW_SIDE.toFloat() / maxOf(width, height))
    fun side(length: Int) = (length * scale).roundToInt().coerceAtLeast(1)
    return side(width) to side(height)
}

/** The right way up too: a photo says which side that is. */
private fun picture(bytes: ByteArray): Bitmap =
    ImageDecoder.decodeBitmap(ImageDecoder.createSource(ByteBuffer.wrap(bytes))) { decoder, info, _ ->
        val (width, height) = previewSize(info.size.width, info.size.height)
        decoder.setTargetSize(width, height)
        decoder.allocator = ImageDecoder.ALLOCATOR_SOFTWARE
    }

private fun firstPage(bytes: ByteArray, cacheDir: File): Bitmap {
    // Android reads a PDF only from a file. It is deleted as soon as it is open.
    val file = File.createTempFile("notice", null, cacheDir)
    val opened = try {
        file.writeBytes(bytes)
        ParcelFileDescriptor.open(file, ParcelFileDescriptor.MODE_READ_ONLY)
    } finally {
        file.delete()
    }
    return opened.use { source ->
        PdfRenderer(source).use { pdf ->
            pdf.openPage(0).use { page ->
                val scale = PREVIEW_SIDE.toFloat() / maxOf(page.width, page.height)
                val width = (page.width * scale).toInt().coerceAtLeast(1)
                val height = (page.height * scale).toInt().coerceAtLeast(1)
                createBitmap(width, height).also {
                    it.eraseColor(Color.WHITE)
                    page.render(it, null, null, PdfRenderer.Page.RENDER_MODE_FOR_DISPLAY)
                }
            }
        }
    }
}

package za.org.congregationassistant.ui

import android.content.ContentResolver
import android.net.Uri
import android.provider.OpenableColumns
import java.io.ByteArrayOutputStream
import java.io.IOException
import java.time.Instant
import java.time.ZoneOffset
import java.time.format.DateTimeFormatter
import java.util.Locale
import za.org.congregationassistant.data.ApiException
import za.org.congregationassistant.data.MESSAGE_REQUIRED
import za.org.congregationassistant.data.NOTICE_FILE_TYPES
import za.org.congregationassistant.data.NoticeFile
import za.org.congregationassistant.data.NoticeFileRules
import za.org.congregationassistant.data.noticeFileUploadName

/** Now, as WordPress writes a time: UTC "yyyy-MM-dd HH:mm:ss". */
internal fun wordPressUtcNow(now: Instant = Instant.now()): String =
    DateTimeFormatter.ofPattern("yyyy-MM-dd HH:mm:ss").withZone(ZoneOffset.UTC).format(now)

/**
 * The picked file, or null when the phone can't read it. Reading stops just past [maxBytes],
 * so a file that is too large is recognised without being held whole.
 */
internal fun readNoticeFile(resolver: ContentResolver, uri: Uri, maxBytes: Long): NoticeFile? = try {
    val name = resolver.query(uri, arrayOf(OpenableColumns.DISPLAY_NAME), null, null, null)?.use { row ->
        if (row.moveToFirst() && !row.isNull(0)) row.getString(0) else null
    }
    val bytes = resolver.openInputStream(uri)?.use { input ->
        val out = ByteArrayOutputStream()
        val buffer = ByteArray(64 * 1024)
        while (out.size() <= maxBytes) {
            val count = input.read(buffer)
            if (count < 0) break
            out.write(buffer, 0, count)
        }
        out.toByteArray()
    }
    bytes?.let {
        val mimeType = resolver.getType(uri)?.lowercase(Locale.ROOT).orEmpty()
        NoticeFile(noticeFileUploadName(name?.trim().orEmpty().ifEmpty { "File" }, mimeType), mimeType, it)
    }
} catch (_: IOException) {
    null
} catch (_: RuntimeException) {
    // The app that offered the file took it back, or answered with something Android refuses.
    null
}

/**
 * WordPress's own sentence when it would not change a notice because the notice or its file has gone, or the
 * notice says something else by now; the app's words for those answers are about the schedule. Null for the rest.
 */
internal fun noticeRefusal(error: Throwable): String? = when ((error as? ApiException)?.code) {
    "clm_not_found", "clm_stale_row" -> error.message
    REVISION_REQUIRED -> "Nothing was saved, because this list was out of date. Close the notice, open it again, and then make your change."
    else -> null
}

/**
 * Whether the board has to be read again: the notice changed, the list is from before WordPress was
 * updated and names no revisions, or WordPress asks for a text or a file because one that this
 * phone still shows is gone.
 */
internal fun Throwable.showsOutdatedNotices(): Boolean =
    showsOutdatedList() || (this as? ApiException)?.code in setOf(REVISION_REQUIRED, MESSAGE_REQUIRED, "clm_file_required")

private const val REVISION_REQUIRED = "clm_revision_required"

/** Why [file] can't join the files a notice already has ([held], their sizes), or null when it can. */
internal fun noticeFileProblem(
    file: NoticeFile?,
    held: List<Long>,
    rules: NoticeFileRules,
): String? {
    if (file == null) return "That file could not be read. Pick it again."
    val size = file.bytes.size.toLong()
    return when {
        held.size >= rules.maxAttachments -> "A notice can have up to ${rules.maxAttachments} files."
        file.mimeType !in NOTICE_FILE_TYPES -> "“${file.fileName}” can’t be added. A file can be a PDF, JPEG, PNG or WebP."
        size == 0L -> "“${file.fileName}” is empty."
        size > rules.attachmentMaxBytes -> "“${file.fileName}” is larger than ${megabytes(rules.attachmentMaxBytes)}."
        held.sum() + size > rules.attachmentMaxTotalBytes ->
            "“${file.fileName}” can’t be added: the files of a notice can be up to " +
                "${megabytes(rules.attachmentMaxTotalBytes)} together."
        else -> null
    }
}

internal fun megabytes(bytes: Long): String = "${bytes / (1024L * 1024L)} MB"

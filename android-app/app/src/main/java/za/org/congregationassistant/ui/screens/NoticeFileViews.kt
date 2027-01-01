package za.org.congregationassistant.ui.screens

import androidx.compose.foundation.Image
import androidx.compose.foundation.border
import androidx.compose.foundation.clickable
import androidx.compose.foundation.layout.Arrangement
import androidx.compose.foundation.layout.Box
import androidx.compose.foundation.layout.Column
import androidx.compose.foundation.layout.Row
import androidx.compose.foundation.layout.aspectRatio
import androidx.compose.foundation.layout.fillMaxWidth
import androidx.compose.foundation.layout.heightIn
import androidx.compose.foundation.layout.padding
import androidx.compose.foundation.layout.widthIn
import androidx.compose.material3.Icon
import androidx.compose.material3.LocalContentColor
import androidx.compose.material3.MaterialTheme
import androidx.compose.material3.Text
import androidx.compose.runtime.Composable
import androidx.compose.runtime.LaunchedEffect
import androidx.compose.runtime.getValue
import androidx.compose.runtime.key
import androidx.compose.runtime.mutableStateOf
import androidx.compose.runtime.remember
import androidx.compose.runtime.setValue
import androidx.compose.runtime.staticCompositionLocalOf
import androidx.compose.ui.Alignment
import androidx.compose.ui.Modifier
import androidx.compose.ui.draw.clip
import androidx.compose.ui.graphics.ImageBitmap
import androidx.compose.ui.semantics.Role
import androidx.compose.ui.text.font.FontWeight
import androidx.compose.ui.unit.dp
import za.org.congregationassistant.data.NoticeAttachment
import za.org.congregationassistant.data.noticeFileLabels
import za.org.congregationassistant.ui.MAX_NOTICE_PREVIEW_BYTES
import za.org.congregationassistant.ui.previewSize
import za.org.congregationassistant.ui.theme.AppIcons
import za.org.congregationassistant.ui.theme.Dimens

/** Where an open notice gets what it shows of its files: a picture, or the first page of a PDF. */
internal interface NoticePreviewSource {
    /** What is shown already, at once. */
    fun kept(file: NoticeAttachment): ImageBitmap?

    /** Reads it; null when it can't be read or drawn. [forApproval]: the notice waits for approval, or was not approved. */
    suspend fun read(noticeId: String, file: NoticeAttachment, forApproval: Boolean): ImageBitmap?
}

/** Without a source there are no previews, only what each file is. */
internal val LocalNoticePreviews = staticCompositionLocalOf<NoticePreviewSource?> { null }

/** As high as a preview gets, so that a long screenshot leaves the text of the notice in reach. */
private val PREVIEW_HEIGHT = 640.dp

/**
 * The files of an open notice: a picture itself, and of a PDF the first page, without their names. A tap
 * opens the file in the app the phone uses for it. A file that is large or can't be drawn is a row that
 * says what it is. So is one that is still being read, with the room the picture will take.
 */
@Composable
internal fun NoticeFileViews(
    noticeId: String,
    files: List<NoticeAttachment>,
    openingFile: String?,
    onOpenFile: (NoticeAttachment) -> Unit,
    forApproval: Boolean = false,
) {
    val labels = noticeFileLabels(files)
    files.forEachIndexed { index, file ->
        key(file.id) {
            NoticeFileView(
                file = file,
                label = labels[index],
                shown = rememberNoticePreview(noticeId, file, forApproval),
                opening = openingFile == file.id,
                enabled = openingFile == null,
                onOpen = { onOpenFile(file) },
            )
        }
    }
}

private class ShownPreview(val image: ImageBitmap?, val reading: Boolean)

@Composable
private fun rememberNoticePreview(noticeId: String, file: NoticeAttachment, forApproval: Boolean): ShownPreview {
    val source = LocalNoticePreviews.current ?: return ShownPreview(null, reading = false)
    // Kept here too: the source lets go of the oldest ones.
    var preview by remember(file.id) { mutableStateOf(source.kept(file)) }
    var reading by remember(file.id) { mutableStateOf(preview == null && file.byteSize <= MAX_NOTICE_PREVIEW_BYTES) }
    LaunchedEffect(noticeId, file.id) {
        if (reading) preview = source.read(noticeId, file, forApproval)
        reading = false
    }
    // The pinned notice's can come later, when the first try had no connection.
    return ShownPreview(preview ?: source.kept(file), reading)
}

/** The room a preview takes before it is there, as width by height; null when nobody can tell. A PDF is nearly always an upright A4 page. */
private fun NoticeAttachment.expectedSize(): Pair<Int, Int>? = when {
    isPdf -> previewSize(A4_WIDTH * 10, A4_HEIGHT * 10)
    width > 0 && height > 0 -> previewSize(width, height)
    else -> null
}

private const val A4_WIDTH = 210
private const val A4_HEIGHT = 297

@Composable
private fun NoticeFileView(
    file: NoticeAttachment,
    label: String,
    shown: ShownPreview,
    opening: Boolean,
    enabled: Boolean,
    onOpen: () -> Unit,
) {
    val shape = MaterialTheme.shapes.medium
    val preview = shown.image
    val room = if (shown.reading && preview == null) file.expectedSize() else null
    val lined = preview == null || file.isPdf
    Column(
        modifier = Modifier
            .fillMaxWidth()
            .clip(shape)
            .then(if (lined) Modifier.border(1.dp, LocalContentColor.current.copy(alpha = 0.6f), shape) else Modifier)
            .clickable(enabled = enabled, onClickLabel = "Open", role = Role.Button, onClick = onOpen)
            .heightIn(min = Dimens.minTouchTarget),
        verticalArrangement = Arrangement.Center,
        horizontalAlignment = Alignment.CenterHorizontally,
    ) {
        if (preview != null) {
            Image(
                bitmap = preview,
                // The row under a page says what it is.
                contentDescription = label.takeUnless { file.isPdf },
                modifier = Modifier.previewRoom(preview.width, preview.height),
            )
        }
        if (room != null) {
            Box(Modifier.previewRoom(room.first, room.second), contentAlignment = Alignment.Center) {
                // A picture has no row under it once it is there.
                if (!file.isPdf) NoticeFileRow(file, label, opening)
            }
        }
        if (lined && (room == null || file.isPdf)) NoticeFileRow(file, label, opening)
    }
}

/** A small picture is not blown up. */
private fun Modifier.previewRoom(width: Int, height: Int): Modifier =
    widthIn(max = width.dp).heightIn(max = PREVIEW_HEIGHT).aspectRatio(width.toFloat() / height)

@Composable
private fun NoticeFileRow(file: NoticeAttachment, label: String, opening: Boolean) {
    Row(
        modifier = Modifier
            .fillMaxWidth()
            .heightIn(min = Dimens.buttonHeight)
            .padding(horizontal = Dimens.spaceMd, vertical = Dimens.spaceSm),
        horizontalArrangement = Arrangement.spacedBy(Dimens.spaceMd),
        verticalAlignment = Alignment.CenterVertically,
    ) {
        Icon(if (file.isPdf) AppIcons.Description else AppIcons.Image, contentDescription = null)
        Column(modifier = Modifier.weight(1f)) {
            Text(label, style = MaterialTheme.typography.bodyLarge, fontWeight = FontWeight.Bold)
            Text(if (opening) "Opening…" else formatAttachmentSize(file.byteSize), style = MaterialTheme.typography.bodyMedium)
        }
        Icon(AppIcons.ChevronRight, contentDescription = null)
    }
}

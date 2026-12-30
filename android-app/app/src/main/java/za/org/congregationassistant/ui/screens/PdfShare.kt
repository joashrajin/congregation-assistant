package za.org.congregationassistant.ui.screens

import android.content.ActivityNotFoundException
import android.content.ClipData
import android.content.Intent
import androidx.compose.runtime.Composable
import androidx.compose.runtime.LaunchedEffect
import androidx.compose.ui.platform.LocalContext
import androidx.core.net.toUri
import androidx.lifecycle.Lifecycle
import androidx.lifecycle.compose.LocalLifecycleOwner
import androidx.lifecycle.repeatOnLifecycle
import za.org.congregationassistant.ui.PdfShare

internal const val REPORT_PDF_MIME_TYPE = "application/pdf"

/**
 * Builds the share-sheet intent for a staged PDF: ACTION_SEND with the file as a
 * content link (read access granted to the chosen app only), so WhatsApp, email, or any
 * other app that takes a PDF can send it. A notice's file opens instead ([PdfShare.openAs]).
 */
internal fun reportShareIntent(share: PdfShare): Intent {
    val uri = share.uri.toUri()
    if (share.openAs != null) {
        // A notice's file is for reading: it opens in the phone's own app for its type.
        return Intent(Intent.ACTION_VIEW)
            .setDataAndType(uri, share.openAs)
            .addFlags(Intent.FLAG_GRANT_READ_URI_PERMISSION)
    }
    val send = Intent(Intent.ACTION_SEND).apply {
        type = REPORT_PDF_MIME_TYPE
        putExtra(Intent.EXTRA_STREAM, uri)
        putExtra(Intent.EXTRA_SUBJECT, share.subject)
        putExtra(Intent.EXTRA_TITLE, share.fileName)
        // The grant must ride on the ClipData for the chooser and the app it launches.
        clipData = ClipData.newRawUri(share.fileName, uri)
        addFlags(Intent.FLAG_GRANT_READ_URI_PERMISSION)
    }
    return Intent.createChooser(send, share.chooserTitle)
}

/**
 * Opens the share sheet once for each staged PDF, then tells the view model it is done.
 *
 * It waits until the app is on screen: Android refuses to start an activity from the
 * background, so a download that finishes while the person is in another app would
 * otherwise be dropped without a word. The staged report stays pending until the sheet
 * has actually been launched.
 */
@Composable
internal fun PdfShareEffect(
    share: PdfShare?,
    onHandled: () -> Unit,
    onFailed: () -> Unit,
) {
    val context = LocalContext.current
    val lifecycleOwner = LocalLifecycleOwner.current
    LaunchedEffect(share, lifecycleOwner) {
        val pending = share ?: return@LaunchedEffect
        var launched = false
        lifecycleOwner.lifecycle.repeatOnLifecycle(Lifecycle.State.STARTED) {
            if (launched) return@repeatOnLifecycle
            launched = true
            try {
                context.startActivity(reportShareIntent(pending))
                onHandled()
            } catch (_: ActivityNotFoundException) {
                onFailed()
            } catch (_: SecurityException) {
                onFailed()
            }
        }
    }
}

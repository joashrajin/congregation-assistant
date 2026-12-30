package za.org.congregationassistant.ui.screens

import androidx.compose.foundation.layout.Arrangement
import androidx.compose.foundation.layout.Box
import androidx.compose.foundation.layout.Column
import androidx.compose.foundation.layout.WindowInsets
import androidx.compose.foundation.layout.fillMaxSize
import androidx.compose.foundation.layout.fillMaxWidth
import androidx.compose.foundation.layout.heightIn
import androidx.compose.foundation.layout.padding
import androidx.compose.foundation.layout.safeDrawing
import androidx.compose.foundation.layout.size
import androidx.compose.foundation.layout.widthIn
import androidx.compose.foundation.layout.windowInsetsPadding
import androidx.compose.foundation.rememberScrollState
import androidx.compose.foundation.verticalScroll
import androidx.compose.material3.Button
import androidx.compose.material3.CircularProgressIndicator
import androidx.compose.material3.LocalContentColor
import androidx.compose.material3.MaterialTheme
import androidx.compose.material3.Text
import androidx.compose.material3.TextButton
import androidx.compose.runtime.Composable
import androidx.compose.runtime.getValue
import androidx.compose.runtime.mutableStateOf
import androidx.compose.runtime.saveable.rememberSaveable
import androidx.compose.runtime.setValue
import androidx.compose.ui.Alignment
import androidx.compose.ui.Modifier
import androidx.compose.ui.platform.testTag
import androidx.compose.ui.res.stringResource
import androidx.compose.ui.semantics.LiveRegionMode
import androidx.compose.ui.semantics.contentDescription
import androidx.compose.ui.semantics.heading
import androidx.compose.ui.semantics.liveRegion
import androidx.compose.ui.semantics.semantics
import androidx.compose.ui.unit.dp
import za.org.congregationassistant.R
import za.org.congregationassistant.ui.PrivacyNoticeUiState
import za.org.congregationassistant.ui.theme.Dimens

internal const val PRIVACY_NOTICE_SCREEN_TAG = "privacy-notice-screen"
internal const val PRIVACY_NOTICE_BUTTON_TAG = "privacy-notice-button"

/**
 * The congregation's privacy notice, shown in place of the connected app until this phone's
 * person taps the button to say he has read it. It is a screen, not a dialog: nothing closes
 * it but the button or disconnecting, and Android's back gesture leaves the app as usual.
 * The whole page scrolls, so the buttons stay reachable at any text size.
 */
@Composable
internal fun PrivacyNoticeScreen(
    state: PrivacyNoticeUiState,
    /** A failure outside this screen's own button (a disconnect that did not go through). */
    connectionError: String?,
    /** Another request (a reload, or the disconnect itself) is running. */
    busy: Boolean,
    onAcknowledge: () -> Unit,
    onDisconnect: () -> Unit,
) {
    var confirmDisconnect by rememberSaveable { mutableStateOf(false) }
    val error = if (state.outOfDate) stringResource(R.string.privacy_notice_out_of_date) else state.error ?: connectionError

    Box(
        modifier = Modifier
            .fillMaxSize()
            .testTag(PRIVACY_NOTICE_SCREEN_TAG)
            .windowInsetsPadding(WindowInsets.safeDrawing),
        contentAlignment = Alignment.TopCenter,
    ) {
        Column(
            modifier = Modifier
                .widthIn(max = 640.dp)
                .fillMaxWidth()
                .verticalScroll(rememberScrollState())
                .padding(Dimens.spaceXl),
            verticalArrangement = Arrangement.spacedBy(Dimens.spaceLg),
        ) {
            Text(
                text = stringResource(R.string.privacy_notice_title),
                style = MaterialTheme.typography.headlineMedium,
                modifier = Modifier.semantics { heading() },
            )
            // Plain text as the secretary typed it: Text keeps its line breaks.
            Text(
                text = state.notice.text,
                style = MaterialTheme.typography.bodyLarge,
            )
            if (error != null) {
                Text(
                    text = error,
                    style = MaterialTheme.typography.bodyLarge,
                    color = MaterialTheme.colorScheme.error,
                    modifier = Modifier.semantics { liveRegion = LiveRegionMode.Polite },
                )
            }
            Button(
                onClick = onAcknowledge,
                // Not while a disconnect (or a reload) is running: nothing is confirmed for a
                // connection that is being taken down.
                enabled = !busy && !state.sending,
                modifier = Modifier
                    .fillMaxWidth()
                    .heightIn(min = Dimens.buttonHeight)
                    .testTag(PRIVACY_NOTICE_BUTTON_TAG),
            ) {
                if (state.sending) {
                    val sendingLabel = stringResource(R.string.privacy_notice_sending)
                    CircularProgressIndicator(
                        modifier = Modifier
                            .size(24.dp)
                            .semantics { contentDescription = sendingLabel },
                        color = LocalContentColor.current,
                        strokeWidth = 2.dp,
                    )
                } else {
                    Text(
                        if (state.outOfDate) stringResource(R.string.privacy_notice_try_again) else state.notice.buttonLabel,
                    )
                }
            }
            TextButton(
                onClick = { confirmDisconnect = true },
                enabled = !busy && !state.sending,
                modifier = Modifier
                    .fillMaxWidth()
                    .heightIn(min = Dimens.buttonHeight),
            ) {
                Text(stringResource(R.string.privacy_notice_disconnect))
            }
        }
    }

    if (confirmDisconnect) {
        DisconnectConfirmDialog(
            onDismiss = { confirmDisconnect = false },
            onDisconnect = {
                confirmDisconnect = false
                onDisconnect()
            },
        )
    }
}

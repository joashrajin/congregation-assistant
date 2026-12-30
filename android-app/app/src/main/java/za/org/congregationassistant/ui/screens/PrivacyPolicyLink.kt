package za.org.congregationassistant.ui.screens

import androidx.compose.foundation.layout.fillMaxWidth
import androidx.compose.foundation.layout.heightIn
import androidx.compose.foundation.rememberScrollState
import androidx.compose.foundation.text.selection.SelectionContainer
import androidx.compose.foundation.verticalScroll
import androidx.compose.material3.AlertDialog
import androidx.compose.material3.OutlinedButton
import androidx.compose.material3.Text
import androidx.compose.material3.TextButton
import androidx.compose.runtime.Composable
import androidx.compose.runtime.getValue
import androidx.compose.runtime.mutableStateOf
import androidx.compose.runtime.remember
import androidx.compose.runtime.setValue
import androidx.compose.ui.Modifier
import androidx.compose.ui.platform.LocalUriHandler
import androidx.compose.ui.platform.testTag
import za.org.congregationassistant.ui.theme.Dimens

/**
 * The app's own privacy policy, the page named on Google Play (`store-listing/listing.md`).
 * Installed apps keep this address, so the page has to stay there. It is not the
 * congregation's privacy notice, which the congregation writes for its own website.
 */
internal const val PRIVACY_POLICY_URL = "https://congregationassistant.wpcomstaging.com/app-privacy-policy/"

internal const val PRIVACY_POLICY_TAG = "privacy-policy"

/**
 * Opens the privacy policy in the phone's browser. [outlined] for a list of buttons as in
 * Settings; otherwise a quiet text button, as on the connect screen.
 */
@Composable
internal fun PrivacyPolicyButton(outlined: Boolean, modifier: Modifier = Modifier, enabled: Boolean = true) {
    val uriHandler = LocalUriHandler.current
    var couldNotOpen by remember { mutableStateOf(false) }
    val open = { couldNotOpen = runCatching { uriHandler.openUri(PRIVACY_POLICY_URL) }.isFailure }
    val tagged = modifier.heightIn(min = Dimens.buttonHeight).testTag(PRIVACY_POLICY_TAG)
    if (outlined) {
        OutlinedButton(onClick = open, enabled = enabled, modifier = tagged.fillMaxWidth()) { Text("Privacy policy") }
    } else {
        TextButton(onClick = open, enabled = enabled, modifier = tagged) { Text("Privacy policy") }
    }

    // No browser on the phone: the address can still be copied and read somewhere else.
    if (couldNotOpen) {
        AlertDialog(
            onDismissRequest = { couldNotOpen = false },
            properties = secureDialogProperties(),
            title = {
                SecureDialogWindow()
                Text("Privacy policy")
            },
            text = {
                SelectionContainer(Modifier.verticalScroll(rememberScrollState())) {
                    Text("This phone couldn't open the page. You can read it at $PRIVACY_POLICY_URL")
                }
            },
            confirmButton = { TextButton(onClick = { couldNotOpen = false }) { Text("Close") } },
        )
    }
}

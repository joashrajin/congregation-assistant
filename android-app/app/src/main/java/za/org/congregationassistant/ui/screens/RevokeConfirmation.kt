package za.org.congregationassistant.ui.screens

import androidx.compose.foundation.layout.Arrangement
import androidx.compose.foundation.layout.Column
import androidx.compose.foundation.layout.fillMaxWidth
import androidx.compose.foundation.rememberScrollState
import androidx.compose.foundation.text.KeyboardOptions
import androidx.compose.foundation.verticalScroll
import androidx.compose.material3.AlertDialog
import androidx.compose.material3.Button
import androidx.compose.material3.ButtonDefaults
import androidx.compose.material3.MaterialTheme
import androidx.compose.material3.OutlinedTextField
import androidx.compose.material3.Text
import androidx.compose.material3.TextButton
import androidx.compose.runtime.Composable
import androidx.compose.runtime.getValue
import androidx.compose.runtime.mutableIntStateOf
import androidx.compose.runtime.mutableStateOf
import androidx.compose.runtime.saveable.rememberSaveable
import androidx.compose.runtime.setValue
import androidx.compose.ui.Modifier
import androidx.compose.ui.platform.testTag
import androidx.compose.ui.text.input.ImeAction
import androidx.compose.ui.text.input.KeyboardCapitalization
import java.text.Normalizer
import java.util.Locale
import za.org.congregationassistant.ui.FORMAT_CHARACTERS
import za.org.congregationassistant.ui.theme.Dimens

internal const val REVOKE_CONTINUE_TAG = "revoke-continue"
internal const val REVOKE_NAME_FIELD_TAG = "revoke-name-field"
internal const val REVOKE_CONFIRM_TAG = "revoke-confirm"

/** What a revoke is about, for its two warnings. */
internal data class RevokeWarning(
    /** The first warning's question: "Disconnect Jordan Ellis’s phone?" */
    val title: String,
    /**
     * Which one, in both warnings: the kind of app, device and last use ("Publisher · Android
     * app · Galaxy A15. Last used Wed 9 Jan, 08:15."), so two of one person's phones, or two
     * people of one name, can be told apart.
     */
    val detail: String?,
    /** What happens: signed out, or the link stops working, at once, and what they need afterwards. */
    val consequence: String,
    /** Typed in the second step before the revoke can go ahead. */
    val name: String,
    /** The final button: "Disconnect" or "Revoke link". */
    val action: String,
    /** What the second warning says typing the name does: "disconnect it" or "revoke the link". */
    val verb: String,
)

/**
 * Two warnings before anything is revoked. The first says what happens; the second keeps
 * the revoke off until [RevokeWarning.name] is typed (case, spacing and accents aside),
 * which works with TalkBack and large text, unlike press-and-hold. Back or Cancel at
 * either step revokes nothing. Both steps survive a rotation.
 */
@Composable
internal fun RevokeConfirmation(
    warning: RevokeWarning,
    onConfirm: () -> Unit,
    onDismiss: () -> Unit,
) {
    var step by rememberSaveable(warning.title, warning.name) { mutableIntStateOf(1) }
    if (step == 1) {
        AlertDialog(
            onDismissRequest = onDismiss,
            properties = secureDialogProperties(),
            title = {
                SecureDialogWindow()
                Text(warning.title)
            },
            text = {
                Column(
                    modifier = Modifier.verticalScroll(rememberScrollState()),
                    verticalArrangement = Arrangement.spacedBy(Dimens.spaceSm),
                ) {
                    warning.detail?.let { Text(it, style = MaterialTheme.typography.titleSmall) }
                    Text(warning.consequence)
                }
            },
            confirmButton = {
                TextButton(
                    onClick = { step = 2 },
                    modifier = Modifier.testTag(REVOKE_CONTINUE_TAG),
                ) { Text("Continue") }
            },
            dismissButton = { TextButton(onClick = onDismiss) { Text("Cancel") } },
        )
        return
    }
    var typed by rememberSaveable(warning.title, warning.name) { mutableStateOf("") }
    val matches = revokeNameMatches(typed, warning.name)
    FormAlertDialog(
        onDismissRequest = onDismiss,
        // A tap just outside never ends it, and never revokes.
        dismissOnClickOutside = false,
        title = { Text("Are you sure?") },
        text = {
            ScrollingDialogBody(problem = null) {
                warning.detail?.let { Text(it, style = MaterialTheme.typography.titleSmall) }
                Text(
                    "This can’t be undone. To ${warning.verb}, type “${warning.name}” below.",
                    style = MaterialTheme.typography.bodyLarge,
                )
                OutlinedTextField(
                    value = typed,
                    onValueChange = { typed = it.take(MAX_TYPED_NAME_CHARS) },
                    label = { Text("Type the name") },
                    singleLine = true,
                    keyboardOptions = KeyboardOptions(
                        capitalization = KeyboardCapitalization.Words,
                        autoCorrectEnabled = false,
                        imeAction = ImeAction.Done,
                    ),
                    supportingText = {
                        Text(if (matches) "That’s the name." else "${warning.action} stays off until the name matches.")
                    },
                    modifier = Modifier
                        .fillMaxWidth()
                        .testTag(REVOKE_NAME_FIELD_TAG),
                )
            }
        },
        confirmButton = {
            Button(
                onClick = onConfirm,
                enabled = matches,
                colors = ButtonDefaults.buttonColors(
                    containerColor = MaterialTheme.colorScheme.error,
                    contentColor = MaterialTheme.colorScheme.onError,
                ),
                modifier = Modifier.testTag(REVOKE_CONFIRM_TAG),
            ) { Text(warning.action) }
        },
        dismissButton = { TextButton(onClick = onDismiss) { Text("Keep it") } },
    )
}

private const val MAX_TYPED_NAME_CHARS = 250

/**
 * Whether [typed] is [name]. Letter case, accents, extra or unusual spaces, characters that
 * show nothing (a soft hyphen, a zero-width space or joiner), and the kind of apostrophe or
 * dash don't count: a stored "O’Brien" or a non-breaking space can't be typed on most
 * keyboards. A name with nothing visible in it never matches.
 */
internal fun revokeNameMatches(typed: String, name: String): Boolean {
    val expected = comparableName(name)
    return expected.isNotEmpty() && comparableName(typed) == expected
}

private fun comparableName(value: String): String =
    // Apostrophes and dashes first: compatibility decomposition turns some into spaces.
    Normalizer.normalize(
        value.replace(FORMAT_CHARACTERS, "").replace(APOSTROPHES, "'").replace(DASHES, "-"),
        Normalizer.Form.NFKD,
    )
        .replace(COMBINING_MARKS, "")
        .lowercase(Locale.ROOT)
        .split(SPACES)
        .filter(String::isNotEmpty)
        .joinToString(" ")

private val COMBINING_MARKS = Regex("\\p{M}+")
private val APOSTROPHES = Regex("[\u2018\u2019\u201A\u201B\u02BC\u02B9\u0060\u00B4\u2032\uFF07]")
private val DASHES = Regex("[\u2010\u2011\u2012\u2013\u2014\u2015\u2212\uFE63\uFF0D]")
private val SPACES = Regex("[\\s\\p{Z}]+")

/**
 * [parts] as sentences ("Group 2. Not used yet."): each ends with a full stop unless it already
 * ends a sentence, as a device or group name may, so no ".." appears. Null when all are empty.
 */
internal fun sentences(parts: List<String?>): String? =
    parts.mapNotNull { part -> part?.trim()?.takeIf(String::isNotEmpty) }
        .joinToString(" ") { part -> if (part.last() in SENTENCE_ENDS) part else "$part." }
        .takeIf(String::isNotEmpty)

private const val SENTENCE_ENDS = ".!?…"

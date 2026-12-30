package za.org.congregationassistant.ui.screens

import androidx.compose.foundation.layout.ColumnScope
import androidx.compose.material3.Text
import androidx.compose.material3.TextButton
import androidx.compose.runtime.Composable
import androidx.compose.runtime.LaunchedEffect
import androidx.compose.runtime.getValue
import androidx.compose.runtime.key
import androidx.compose.runtime.mutableIntStateOf
import androidx.compose.runtime.mutableStateOf
import androidx.compose.runtime.remember
import androidx.compose.runtime.saveable.Saver
import androidx.compose.runtime.saveable.rememberSaveable
import androidx.compose.runtime.setValue
import androidx.compose.ui.Modifier
import za.org.congregationassistant.ui.EDITED_MEANWHILE_MESSAGE

/** Updated editor state after a newer [opened] version arrives while an edit dialog is open. */
internal data class RebaseTransition<Draft, Base>(val opened: Base, val draft: Draft, val editedMeanwhile: Boolean)

/** Computes the next editor state when [stored] refreshes, or null if there is no newer stored version. */
internal fun <Draft, Base> rebaseEditState(
    opened: Base,
    draft: Draft,
    stored: Base?,
    draftOf: (Base) -> Draft,
    sameAs: (Draft, Draft) -> Boolean,
    rebasedOnto: (Draft, Draft, Draft) -> Draft,
): RebaseTransition<Draft, Base>? {
    if (stored == null || stored == opened) return null
    val openedDraft = draftOf(opened)
    val storedDraft = draftOf(stored)
    val typed = !sameAs(draft, openedDraft)
    return RebaseTransition(stored, if (typed) rebasedOnto(draft, openedDraft, storedDraft) else storedDraft, typed)
}

/** Shared form dialog shell for rebasing admin editors: keys saved state under [dialogKey] and guards outside taps. */
@Composable
internal fun <Draft, Base> RebasingFormEditDialog(
    title: String,
    dialogKey: String,
    stored: Base?,
    initialBase: Base,
    baseSaver: Saver<Base, Any>,
    draftSaver: Saver<Draft, Any>,
    draftOf: (Base) -> Draft,
    sameAs: (Draft, Draft) -> Boolean,
    rebasedOnto: (Draft, Draft, Draft) -> Draft,
    saving: Boolean,
    error: String?,
    confirmLabel: String,
    onDismiss: () -> Unit,
    onSave: (Draft, Base?) -> String?,
    modifier: Modifier = Modifier,
    content: @Composable ColumnScope.(draft: Draft, opened: Base, onDraftChange: (Draft) -> Unit) -> Unit,
) {
    // Saved state is matched by composition position, so keying by dialogKey isolates drafts per record.
    key(dialogKey) {
        var opened by rememberSaveable(dialogKey, stateSaver = baseSaver) { mutableStateOf(initialBase) }
        var draft by rememberSaveable(dialogKey, stateSaver = draftSaver) { mutableStateOf(draftOf(initialBase)) }
        var problem by rememberSaveable(dialogKey) { mutableStateOf<String?>(null) }
        var failedTries by remember { mutableIntStateOf(0) }
        LaunchedEffect(stored) {
            val transition = rebaseEditState(opened, draft, stored, draftOf, sameAs, rebasedOnto) ?: return@LaunchedEffect
            draft = transition.draft
            opened = transition.opened
            // Changed by someone else meanwhile: nothing typed is lost, nothing old is sent back.
            if (transition.editedMeanwhile) {
                problem = EDITED_MEANWHILE_MESSAGE
                failedTries += 1
            }
        }
        FormAlertDialog(
            onDismissRequest = { if (!saving) onDismiss() },
            modifier = modifier,
            dismissOnClickOutside = sameAs(draft, draftOf(opened)),
            title = { Text(title) },
            text = {
                ScrollingDialogBody(
                    problem = problem ?: error,
                    problemTitle = if (problem == EDITED_MEANWHILE_MESSAGE) "Changed by someone else" else "Not saved",
                    tries = failedTries,
                ) { content(draft, opened) { draft = it } }
            },
            confirmButton = {
                TextButton(enabled = !saving, onClick = {
                    problem = onSave(draft, opened.takeIf { stored != null })
                    if (problem != null) failedTries += 1
                }) { Text(if (saving) "Saving…" else confirmLabel) }
            },
            dismissButton = { TextButton(enabled = !saving, onClick = onDismiss) { Text("Cancel") } },
        )
    }
}

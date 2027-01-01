package za.org.congregationassistant.ui.screens

import androidx.compose.material3.AlertDialog
import androidx.compose.material3.ButtonDefaults
import androidx.compose.material3.MaterialTheme
import androidx.compose.material3.Text
import androidx.compose.material3.TextButton
import androidx.compose.runtime.Composable
import androidx.compose.ui.Modifier
import androidx.compose.ui.platform.testTag
import za.org.congregationassistant.data.EmergencyFamilyDetail
import za.org.congregationassistant.data.EmergencyFamilyMember
import za.org.congregationassistant.data.EmergencyFamilyWriteRequest
import za.org.congregationassistant.data.Family
import za.org.congregationassistant.ui.FamiliesUiState
import za.org.congregationassistant.ui.FamilyDialog
import za.org.congregationassistant.ui.components.LoadErrorPanel
import za.org.congregationassistant.ui.family
import za.org.congregationassistant.ui.groupChoices
import za.org.congregationassistant.ui.memberChoices

internal const val FAMILY_LOADING_DIALOG_TAG = "family-loading-dialog"
internal const val FAMILY_DELETE_DIALOG_TAG = "family-delete-dialog"

/** The open dialog of People > Families: adding, editing or deleting a family. */
@Composable
internal fun FamiliesDialogs(
    state: FamiliesUiState,
    onDismiss: () -> Unit,
    onSave: (existingId: String?, EmergencyFamilyWriteRequest) -> Unit,
    onDelete: (FamilyDialog.ConfirmDelete) -> Unit,
    onRetryFamily: () -> Unit,
    onRetryPublishers: () -> Unit,
) {
    val list = state.list ?: return
    when (val dialog = state.dialog) {
        null -> Unit
        FamilyDialog.Add -> FamilyEditor(state, editing = null, onSave, onRetryPublishers, onDismiss)
        is FamilyDialog.Edit -> {
            val editing = state.editing
            if (editing == null) {
                FamilyLoadingDialog(state, onRetryFamily, onDismiss)
            } else {
                FamilyEditor(state, editing, onSave, onRetryPublishers, onDismiss)
            }
        }
        is FamilyDialog.ConfirmDelete -> list.family(dialog.familyId)?.let { family ->
            FamilyDeleteDialog(
                family = family,
                saving = state.saving,
                error = state.dialogError,
                onConfirm = { onDelete(dialog) },
                onDismiss = onDismiss,
            )
        }
    }
}

/** The same form as on Emergency info. */
@Composable
private fun FamilyEditor(
    state: FamiliesUiState,
    editing: Family?,
    onSave: (existingId: String?, EmergencyFamilyWriteRequest) -> Unit,
    onRetryPublishers: () -> Unit,
    onDismiss: () -> Unit,
) {
    EmergencyFamilyEditorDialog(
        existing = editing?.forEditor(),
        groups = state.list?.groupChoices(editing).orEmpty(),
        participants = state.memberChoices(),
        participantsLoading = state.publishersLoading,
        saving = state.saving,
        error = state.dialogError,
        onSave = onSave,
        onDismiss = onDismiss,
        participantsError = state.publishersError,
        onRetryParticipants = onRetryPublishers,
    )
}

/** A family without its record and invitations, which this page never reads. */
private fun Family.forEditor(): EmergencyFamilyDetail = EmergencyFamilyDetail(
    id = id,
    groupId = groupId,
    name = name,
    notes = notes,
    updatedAt = updatedAt,
    checksVersion = checksVersion,
    members = members.map { member ->
        EmergencyFamilyMember(
            id = member.id,
            participantId = member.participantId,
            firstName = member.firstName,
            lastName = member.lastName,
            relationship = member.relationship.orEmpty(),
            isPrimaryContact = member.isPrimaryContact,
            canReportForFamily = member.canReportForFamily,
        )
    },
)

/** While the family to edit is read with its notes, or when that failed: an empty form would erase them. */
@Composable
private fun FamilyLoadingDialog(state: FamiliesUiState, onRetry: () -> Unit, onDismiss: () -> Unit) {
    AlertDialog(
        onDismissRequest = onDismiss,
        modifier = Modifier.testTag(FAMILY_LOADING_DIALOG_TAG),
        properties = secureDialogProperties(),
        text = {
            SecureDialogWindow()
            ScrollingDialogBody(problem = null, title = "Edit family") {
                val problem = state.dialogError
                if (problem == null) {
                    Text("Loading the family…", style = MaterialTheme.typography.bodyLarge)
                } else {
                    LoadErrorPanel(
                        title = "Family unavailable",
                        message = problem,
                        loading = state.editingLoading,
                        onRetry = onRetry,
                    )
                }
            }
        },
        confirmButton = {},
        dismissButton = { TextButton(onClick = onDismiss) { Text("Close") } },
    )
}

@Composable
private fun FamilyDeleteDialog(
    family: Family,
    saving: Boolean,
    error: String?,
    onConfirm: () -> Unit,
    onDismiss: () -> Unit,
) {
    AlertDialog(
        onDismissRequest = { if (!saving) onDismiss() },
        modifier = Modifier.testTag(FAMILY_DELETE_DIALOG_TAG),
        properties = secureDialogProperties(),
        text = {
            SecureDialogWindow()
            ScrollingDialogBody(problem = error, problemTitle = NOT_DONE_TITLE, title = "Delete ${family.name}?") {
                Text(
                    "This also deletes the family's emergency info, its invitations and its requests to delete information. " +
                        "It can't be undone.",
                    style = MaterialTheme.typography.bodyMedium,
                )
                Text("The members themselves stay in the Directory.", style = MaterialTheme.typography.bodyMedium)
            }
        },
        confirmButton = {
            TextButton(
                onClick = onConfirm,
                enabled = !saving,
                colors = ButtonDefaults.textButtonColors(contentColor = MaterialTheme.colorScheme.error),
            ) { Text(if (saving) "Deleting…" else "Delete family") }
        },
        dismissButton = { TextButton(onClick = onDismiss, enabled = !saving) { Text("Cancel") } },
    )
}

package za.org.congregationassistant.ui.screens

import androidx.compose.foundation.layout.Arrangement
import androidx.compose.foundation.layout.Column
import androidx.compose.foundation.layout.fillMaxWidth
import androidx.compose.foundation.layout.heightIn
import androidx.compose.foundation.rememberScrollState
import androidx.compose.foundation.verticalScroll
import androidx.compose.material3.AlertDialog
import androidx.compose.material3.HorizontalDivider
import androidx.compose.material3.MaterialTheme
import androidx.compose.material3.OutlinedButton
import androidx.compose.material3.Text
import androidx.compose.material3.TextButton
import androidx.compose.runtime.Composable
import androidx.compose.runtime.getValue
import androidx.compose.runtime.mutableStateOf
import androidx.compose.runtime.remember
import androidx.compose.runtime.setValue
import androidx.compose.ui.Modifier
import androidx.compose.ui.semantics.heading
import androidx.compose.ui.semantics.semantics
import za.org.congregationassistant.data.ScheduleRevision
import za.org.congregationassistant.ui.ScheduleHistoryUiState
import za.org.congregationassistant.ui.components.InfoPanel
import za.org.congregationassistant.ui.components.InfoPanelSeverity
import za.org.congregationassistant.ui.scheduleRestoreScope
import za.org.congregationassistant.ui.scheduleRevisionLabel
import za.org.congregationassistant.ui.scheduleRevisionTime
import za.org.congregationassistant.ui.theme.Dimens

/**
 * The same saved versions as the WordPress Schedule page. Restoring saves the
 * current assignments first, so a restore can itself be undone.
 */
@Composable
fun ScheduleHistoryDialog(
    state: ScheduleHistoryUiState,
    onDismiss: () -> Unit,
    onRetry: () -> Unit,
    onRestore: (revisionId: String) -> Unit,
) {
    var confirming by remember { mutableStateOf<ScheduleRevision?>(null) }
    val busy = state.loading || state.restoringRevisionId != null
    val history = state.history
    AlertDialog(
        onDismissRequest = { if (state.restoringRevisionId == null) onDismiss() },
        properties = secureDialogProperties(),
        title = {
            SecureDialogWindow()
            Text("History: ${state.target.title}")
        },
        text = {
            Column(
                modifier = Modifier.verticalScroll(rememberScrollState()),
                verticalArrangement = Arrangement.spacedBy(Dimens.spaceSm),
            ) {
                state.error?.let { message ->
                    InfoPanel(message = message, severity = InfoPanelSeverity.Error, live = true)
                }
                when {
                    history == null && state.loading -> Text(
                        "Loading saved versions…",
                        style = MaterialTheme.typography.bodyLarge,
                    )
                    history == null -> OutlinedButton(
                        onClick = onRetry,
                        modifier = Modifier.fillMaxWidth().heightIn(min = Dimens.buttonHeight),
                    ) {
                        Text("Try again")
                    }
                    history.revisions.isEmpty() -> Text(
                        "No changes saved yet.",
                        style = MaterialTheme.typography.bodyLarge,
                    )
                    else -> {
                        if (history.readOnly) {
                            Text(
                                "This month is archived. Restore the month in WordPress before you go back to an earlier version.",
                                style = MaterialTheme.typography.bodyMedium,
                            )
                        }
                        history.revisions.forEachIndexed { index, revision ->
                            if (index > 0) HorizontalDivider()
                            RevisionRow(
                                revision = revision,
                                label = scheduleRevisionLabel(state.target.kind, revision.action),
                                canRestore = !history.readOnly && revision.restorable,
                                restoring = state.restoringRevisionId == revision.id,
                                enabled = !busy,
                                onRestore = { confirming = revision },
                            )
                        }
                    }
                }
            }
        },
        confirmButton = {},
        dismissButton = {
            TextButton(onClick = onDismiss, enabled = state.restoringRevisionId == null) {
                Text("Close")
            }
        },
    )
    confirming?.let { revision ->
        AlertDialog(
            onDismissRequest = { confirming = null },
            properties = secureDialogProperties(),
            title = {
                SecureDialogWindow()
                Text("Restore this version?")
            },
            text = {
                Text(
                    "Put ${scheduleRestoreScope(state.target.kind)} back to how they were on " +
                        "${scheduleRevisionTime(revision.createdAt)}? You can undo this.",
                )
            },
            confirmButton = {
                TextButton(
                    onClick = {
                        confirming = null
                        onRestore(revision.id)
                    },
                ) {
                    Text("Restore")
                }
            },
            dismissButton = {
                TextButton(onClick = { confirming = null }) { Text("Cancel") }
            },
        )
    }
}

@Composable
private fun RevisionRow(
    revision: ScheduleRevision,
    label: String,
    canRestore: Boolean,
    restoring: Boolean,
    enabled: Boolean,
    onRestore: () -> Unit,
) {
    Column(verticalArrangement = Arrangement.spacedBy(Dimens.spaceXs)) {
        Text(
            label,
            style = MaterialTheme.typography.titleSmall,
            modifier = Modifier.semantics { heading() },
        )
        Text(
            "${scheduleRevisionTime(revision.createdAt)} · by ${revision.actorName}",
            style = MaterialTheme.typography.bodyMedium,
        )
        Text(
            when (revision.assignmentCount) {
                1 -> "1 assignment saved"
                else -> "${revision.assignmentCount} assignments saved"
            },
            style = MaterialTheme.typography.bodyMedium,
            color = MaterialTheme.colorScheme.onSurfaceVariant,
        )
        if (canRestore) {
            OutlinedButton(
                onClick = onRestore,
                enabled = enabled,
                modifier = Modifier.fillMaxWidth().heightIn(min = Dimens.buttonHeight),
            ) {
                Text(if (restoring) "Restoring…" else "Restore this version")
            }
        } else if (!revision.restorable) {
            Text(
                "Can’t be restored: the schedule layout has changed since.",
                style = MaterialTheme.typography.bodyMedium,
                color = MaterialTheme.colorScheme.onSurfaceVariant,
            )
        }
    }
}

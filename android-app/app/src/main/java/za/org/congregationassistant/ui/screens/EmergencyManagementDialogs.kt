package za.org.congregationassistant.ui.screens

import android.widget.Toast
import androidx.compose.foundation.layout.Arrangement
import androidx.compose.foundation.layout.FlowRow
import androidx.compose.foundation.layout.fillMaxWidth
import androidx.compose.foundation.layout.heightIn
import androidx.compose.foundation.text.KeyboardOptions
import androidx.compose.material3.AlertDialog
import androidx.compose.material3.Button
import androidx.compose.material3.MaterialTheme
import androidx.compose.material3.OutlinedButton
import androidx.compose.material3.OutlinedTextField
import androidx.compose.material3.Text
import androidx.compose.material3.TextButton
import androidx.compose.runtime.Composable
import androidx.compose.runtime.LaunchedEffect
import androidx.compose.runtime.getValue
import androidx.compose.runtime.key
import androidx.compose.runtime.mutableIntStateOf
import androidx.compose.runtime.mutableStateMapOf
import androidx.compose.runtime.mutableStateOf
import androidx.compose.runtime.remember
import androidx.compose.runtime.saveable.listSaver
import androidx.compose.runtime.saveable.rememberSaveable
import androidx.compose.runtime.setValue
import androidx.compose.runtime.snapshots.SnapshotStateMap
import androidx.compose.ui.Modifier
import androidx.compose.ui.platform.LocalContext
import androidx.compose.ui.semantics.heading
import androidx.compose.ui.semantics.semantics
import androidx.compose.ui.text.input.KeyboardType
import java.time.LocalDate
import java.time.format.DateTimeParseException
import za.org.congregationassistant.data.EmergencyDeletionRequestDetail
import za.org.congregationassistant.data.EmergencyFamilyDetail
import za.org.congregationassistant.data.EmergencyFamilyWriteRequest
import za.org.congregationassistant.data.EmergencyInviteCreated
import za.org.congregationassistant.data.EmergencyMemberInput
import za.org.congregationassistant.data.EmergencyParticipantOption
import za.org.congregationassistant.data.EmergencyRevealedRecord
import za.org.congregationassistant.data.MAX_EMERGENCY_FAMILY_NAME_CHARS
import za.org.congregationassistant.data.MAX_EMERGENCY_FAMILY_NOTES_CHARS
import za.org.congregationassistant.data.MAX_EMERGENCY_INVITE_LABEL_CHARS
import za.org.congregationassistant.data.MAX_EMERGENCY_INVITE_USES
import za.org.congregationassistant.data.MAX_EMERGENCY_RELATIONSHIP_CHARS
import za.org.congregationassistant.data.PublisherEmergencyPayload
import za.org.congregationassistant.data.TerritoryGroup
import za.org.congregationassistant.ui.EmergencyManageUiState
import za.org.congregationassistant.ui.components.AppCard
import za.org.congregationassistant.ui.components.BulletRow
import za.org.congregationassistant.ui.components.InfoPanel
import za.org.congregationassistant.ui.components.InfoPanelSeverity
import za.org.congregationassistant.ui.components.LoadErrorPanel
import za.org.congregationassistant.ui.components.SelectableChoiceRow
import za.org.congregationassistant.ui.components.StatusBadge
import za.org.congregationassistant.ui.components.StatusKind
import za.org.congregationassistant.ui.components.ToggleRow
import za.org.congregationassistant.ui.theme.Dimens
import za.org.congregationassistant.ui.theme.accessibleOutlinedTextFieldColors

@Composable
internal fun EmergencyManageDialogsHost(
    manage: EmergencyManageUiState,
    groups: List<TerritoryGroup>,
    familiesById: Map<String, String>,
    onDismissFamilyDetail: () -> Unit,
    onOpenEditFamily: () -> Unit,
    onSaveFamily: (existingId: String?, EmergencyFamilyWriteRequest) -> Unit,
    onDismissFamilyEditor: () -> Unit,
    onDeleteFamily: (String) -> Unit,
    onOpenRecordEditor: (recordId: String?) -> Unit,
    onSaveRecord: (familyId: String, PublisherEmergencyPayload) -> Unit,
    onDismissRecordEditor: () -> Unit,
    onDeleteRecord: (recordId: String, familyId: String) -> Unit,
    onCreateInvite: (familyId: String, label: String, expiresAt: String?, maxUses: Int) -> Unit,
    onRevokeInvite: (inviteId: String, familyId: String) -> Unit,
    onResolveDeletionRequest: (requestId: String, deleteRecord: Boolean) -> Unit,
    onDismissDeletionRequest: () -> Unit,
) {
    if (manage.showRecordEditor && manage.activeFamilyId != null) {
        EmergencyRecordEditorDialog(
            familyId = manage.activeFamilyId,
            revealed = manage.revealedRecord,
            saving = manage.busy,
            error = manage.error,
            onSave = onSaveRecord,
            onDismiss = onDismissRecordEditor,
        )
        return
    }

    if (manage.showFamilyEditor) {
        EmergencyFamilyEditorDialog(
            existing = manage.editingExistingFamily,
            groups = groups,
            participants = manage.participants,
            participantsLoading = manage.participantsLoading,
            saving = manage.busy,
            error = manage.error,
            onSave = onSaveFamily,
            onDismiss = onDismissFamilyEditor,
        )
        return
    }

    if (manage.activeFamilyId != null) {
        EmergencyFamilyDetailDialog(
            familyId = manage.activeFamilyId,
            detail = manage.activeFamily,
            groups = groups,
            loading = manage.familyLoading,
            busy = manage.busy,
            error = manage.error,
            createdInvite = manage.createdInvite,
            onEditFamily = onOpenEditFamily,
            onDeleteFamily = onDeleteFamily,
            onOpenRecordEditor = onOpenRecordEditor,
            onDeleteRecord = onDeleteRecord,
            onCreateInvite = onCreateInvite,
            onRevokeInvite = onRevokeInvite,
            onDismiss = onDismissFamilyDetail,
        )
        return
    }

    if (manage.deletionRequestLoading || manage.activeDeletionRequest != null) {
        EmergencyDeletionRequestDialog(
            detail = manage.activeDeletionRequest,
            groups = groups,
            familiesById = familiesById,
            loading = manage.deletionRequestLoading,
            busy = manage.busy,
            error = manage.error,
            onResolve = onResolveDeletionRequest,
            onDismiss = onDismissDeletionRequest,
        )
    }
}

internal const val EMERGENCY_INVITE_EXPIRY_DATE_TAG = "emergency-invite-expiry-date"
internal const val EMERGENCY_INVITE_EXPIRY_CLEAR_TAG = "emergency-invite-expiry-clear"
internal const val EMERGENCY_INVITE_EXPIRY_ERROR = "Enter the date as YYYY-MM-DD."

private const val EMERGENCY_INVITE_EXPIRY_MAX_YEARS = 5L

/** Selectable range for an optional family invite expiry date, starting from [today]. */
internal fun emergencyInviteExpiryBounds(today: LocalDate = LocalDate.now()): ClosedRange<LocalDate> =
    today..today.plusYears(EMERGENCY_INVITE_EXPIRY_MAX_YEARS)

/** What was typed for an invite's last day: [date] is null when the field was left empty. */
internal data class EmergencyInviteExpiryInput(val date: String?, val error: String?)

/** The server takes a plain YYYY-MM-DD date, or none (it then chooses the date). */
internal fun parseEmergencyInviteExpiry(typed: String): EmergencyInviteExpiryInput {
    val text = typed.trim()
    if (text.isEmpty()) return EmergencyInviteExpiryInput(date = null, error = null)
    return try {
        EmergencyInviteExpiryInput(date = LocalDate.parse(text).toString(), error = null)
    } catch (_: DateTimeParseException) {
        EmergencyInviteExpiryInput(date = null, error = EMERGENCY_INVITE_EXPIRY_ERROR)
    }
}

/** The server allows 1 to [MAX_EMERGENCY_INVITE_USES] uses; nothing typed means 1. */
internal fun emergencyInviteMaxUses(typed: String): Int =
    (typed.trim().toIntOrNull() ?: 1).coerceIn(1, MAX_EMERGENCY_INVITE_USES)

private fun String.fitsIn(maxCodePoints: Int): Boolean = codePointCount(0, length) <= maxCodePoints

@Composable
private fun EmergencyFamilyDetailDialog(
    familyId: String,
    detail: EmergencyFamilyDetail?,
    groups: List<TerritoryGroup>,
    loading: Boolean,
    busy: Boolean,
    error: String?,
    createdInvite: EmergencyInviteCreated?,
    onEditFamily: () -> Unit,
    onDeleteFamily: (String) -> Unit,
    onOpenRecordEditor: (recordId: String?) -> Unit,
    onDeleteRecord: (recordId: String, familyId: String) -> Unit,
    onCreateInvite: (familyId: String, label: String, expiresAt: String?, maxUses: Int) -> Unit,
    onRevokeInvite: (inviteId: String, familyId: String) -> Unit,
    onDismiss: () -> Unit,
) {
    // What is typed, and a Delete waiting for its second tap, is only found again for the same
    // family: FieldServiceMeetingDialogs.kt says why.
    key(familyId) {
        val context = LocalContext.current
        val tfColors = accessibleOutlinedTextFieldColors()
        var confirmAction by rememberSaveable(familyId) { mutableStateOf<String?>(null) }
        var inviteLabel by rememberSaveable(familyId) { mutableStateOf("") }
        var inviteExpires by rememberSaveable(familyId) { mutableStateOf("") }
        var inviteMaxUses by rememberSaveable(familyId) { mutableStateOf("1") }
        var copiedMessage by remember { mutableStateOf(false) }

        FormAlertDialog(
            onDismissRequest = { if (!busy) onDismiss() },
            // A new invite's link is shown once only, so a stray tap outside must not close it.
            dismissOnClickOutside = createdInvite == null,
            title = { Text(detail?.name ?: "Family") },
            text = {
                ScrollingDialogBody(problem = error, problemTitle = "Emergency error") {
                    if (loading && detail == null) {
                        Text("Loading family details\u2026", style = MaterialTheme.typography.bodyLarge)
                        return@ScrollingDialogBody
                    }
                    if (detail == null) {
                        Text("Family details unavailable.", style = MaterialTheme.typography.bodyMedium)
                        return@ScrollingDialogBody
                    }
                    val groupName = groups.firstOrNull { it.id == detail.groupId }?.label ?: "Group ${detail.groupId}"
                    StatusBadge(kind = StatusKind.Neutral, label = groupName)
                    detail.notes?.takeIf { it.isNotBlank() }?.let { notes ->
                        Text(notes, style = MaterialTheme.typography.bodyMedium)
                    }

                    Text("Members", style = MaterialTheme.typography.titleSmall, modifier = Modifier.semantics { heading() })
                    if (detail.members.isEmpty()) {
                        Text("No members linked.", style = MaterialTheme.typography.bodyMedium)
                    } else {
                        detail.members.forEach { member ->
                            val flags = buildList {
                                if (member.isPrimaryContact) add("Primary contact")
                                if (member.canReportForFamily) add(CAN_SEND_REPORTS_LABEL)
                            }.joinToString(", ")
                            val line = buildString {
                                append("${member.firstName} ${member.lastName}".trim())
                                if (member.relationship.isNotBlank()) append(" \u2014 ${member.relationship}")
                                if (flags.isNotEmpty()) append(" [$flags]")
                            }
                            BulletRow(line)
                        }
                    }

                    FlowRow(
                        modifier = Modifier.fillMaxWidth(),
                        horizontalArrangement = Arrangement.spacedBy(Dimens.spaceSm),
                        verticalArrangement = Arrangement.spacedBy(Dimens.spaceXs),
                    ) {
                        OutlinedButton(
                            onClick = onEditFamily,
                            enabled = !busy,
                            modifier = Modifier.heightIn(min = Dimens.buttonHeight),
                        ) { Text("Edit family") }
                        OutlinedButton(
                            onClick = {
                                if (confirmAction == "delete-family") {
                                    confirmAction = null
                                    onDeleteFamily(detail.id)
                                } else {
                                    confirmAction = "delete-family"
                                }
                            },
                            enabled = !busy,
                            modifier = Modifier.heightIn(min = Dimens.buttonHeight),
                        ) { Text(if (confirmAction == "delete-family") "Confirm delete" else "Delete family") }
                    }

                    Text("Encrypted record", style = MaterialTheme.typography.titleSmall, modifier = Modifier.semantics { heading() })
                    val rec = detail.record
                    if (rec != null) {
                        Text(
                            "On file (${rec.source}, updated ${rec.updatedAt ?: ""})",
                            style = MaterialTheme.typography.bodyMedium,
                            color = MaterialTheme.colorScheme.onSurfaceVariant,
                        )
                        Button(
                            onClick = { onOpenRecordEditor(rec.id) },
                            enabled = !busy,
                            modifier = Modifier.fillMaxWidth().heightIn(min = Dimens.buttonHeight),
                        ) { Text("View / Edit record") }
                        OutlinedButton(
                            onClick = {
                                val key = "delete-record-${rec.id}"
                                if (confirmAction == key) {
                                    confirmAction = null
                                    onDeleteRecord(rec.id, detail.id)
                                } else {
                                    confirmAction = key
                                }
                            },
                            enabled = !busy,
                            modifier = Modifier.fillMaxWidth().heightIn(min = Dimens.buttonHeight),
                        ) { Text(if (confirmAction == "delete-record-${rec.id}") "Confirm delete record" else "Delete record") }
                    } else {
                        Text(
                            "No emergency record on file yet.",
                            style = MaterialTheme.typography.bodyMedium,
                            color = MaterialTheme.colorScheme.onSurfaceVariant,
                        )
                        Button(
                            onClick = { onOpenRecordEditor(null) },
                            enabled = !busy,
                            modifier = Modifier.fillMaxWidth().heightIn(min = Dimens.buttonHeight),
                        ) { Text("Add record") }
                    }

                    Text("Family invites", style = MaterialTheme.typography.titleSmall, modifier = Modifier.semantics { heading() })
                    OutlinedTextField(
                        value = inviteLabel,
                        onValueChange = { if (it.fitsIn(MAX_EMERGENCY_INVITE_LABEL_CHARS)) inviteLabel = it },
                        label = { Text("Invite label (optional)") },
                        singleLine = true,
                        enabled = !busy,
                        colors = tfColors,
                        modifier = Modifier.fillMaxWidth(),
                    )
                    val inviteExpiryBounds = emergencyInviteExpiryBounds()
                    val inviteExpiryDate = inviteExpires.takeIf { it.isNotBlank() }?.let {
                        runCatching { LocalDate.parse(it) }.getOrNull()
                    }
                    SecureDatePickerField(
                        label = "Expires on (optional)",
                        date = inviteExpiryDate,
                        earliest = inviteExpiryBounds.start,
                        latest = inviteExpiryBounds.endInclusive,
                        enabled = !busy,
                        initial = inviteExpiryBounds.start,
                        placeholder = "No expiry date",
                        labelIsHeading = false,
                        buttonTestTag = EMERGENCY_INVITE_EXPIRY_DATE_TAG,
                        onClear = { inviteExpires = "" },
                        clearButtonTestTag = EMERGENCY_INVITE_EXPIRY_CLEAR_TAG,
                        onPick = { picked -> inviteExpires = picked.toString() },
                    )
                    OutlinedTextField(
                        value = inviteMaxUses,
                        onValueChange = { inviteMaxUses = it.filter(Char::isDigit).take(2) },
                        label = { Text("Max uses (1 to $MAX_EMERGENCY_INVITE_USES)") },
                        keyboardOptions = KeyboardOptions(keyboardType = KeyboardType.Number),
                        singleLine = true,
                        enabled = !busy,
                        colors = tfColors,
                        modifier = Modifier.fillMaxWidth(),
                    )
                    Button(
                        onClick = {
                            val uses = emergencyInviteMaxUses(inviteMaxUses)
                            inviteMaxUses = uses.toString()
                            copiedMessage = false
                            onCreateInvite(
                                detail.id,
                                inviteLabel.trim(),
                                inviteExpiryDate?.toString(),
                                uses,
                            )
                        },
                        enabled = !busy,
                        modifier = Modifier.fillMaxWidth().heightIn(min = Dimens.buttonHeight),
                    ) { Text("Create invite") }

                    createdInvite?.let { created ->
                        AppCard {
                            Text("Invite link ready", style = MaterialTheme.typography.titleSmall)
                            Text(created.link, style = MaterialTheme.typography.bodySmall)
                            OutlinedButton(
                                onClick = {
                                    if (copySensitiveTextToClipboard(context, "Emergency invite link", created.link)) {
                                        copiedMessage = true
                                    } else {
                                        Toast.makeText(context, "Could not copy the invite link.", Toast.LENGTH_SHORT).show()
                                    }
                                },
                                modifier = Modifier.fillMaxWidth().heightIn(min = Dimens.buttonHeight),
                            ) { Text(if (copiedMessage) "Copied link" else "Copy link") }
                        }
                    }

                    detail.invites.forEach { inv ->
                        AppCard {
                            Text(inv.label ?: "Family invite", style = MaterialTheme.typography.bodyLarge)
                            Text(
                                "${inv.useCount}/${inv.maxUses} uses" +
                                    (inv.expiresAt?.let { " \u00b7 expires $it" } ?: "") +
                                    (if (inv.disabled) " \u00b7 Revoked" else ""),
                                style = MaterialTheme.typography.bodySmall,
                                color = MaterialTheme.colorScheme.onSurfaceVariant,
                            )
                            if (!inv.disabled) {
                                OutlinedButton(
                                    onClick = {
                                        val key = "revoke-${inv.id}"
                                        if (confirmAction == key) {
                                            confirmAction = null
                                            onRevokeInvite(inv.id, detail.id)
                                        } else {
                                            confirmAction = key
                                        }
                                    },
                                    enabled = !busy,
                                    modifier = Modifier.fillMaxWidth().heightIn(min = Dimens.buttonHeight),
                                ) { Text(if (confirmAction == "revoke-${inv.id}") "Confirm revoke invite" else "Revoke invite") }
                            }
                        }
                    }
                }
            },
            confirmButton = {
                TextButton(onClick = onDismiss, enabled = !busy) { Text("Close") }
            },
        )
    }
}

/** What WordPress keeps for a member whose relationship was not filled in. */
internal const val DEFAULT_FAMILY_RELATIONSHIP = "member"

internal const val CAN_SEND_REPORTS_LABEL = "Can send reports"

private data class EmergencyMemberDraftState(
    val selected: Boolean = false,
    val relationship: String = DEFAULT_FAMILY_RELATIONSHIP,
    val isPrimaryContact: Boolean = false,
    val canReportForFamily: Boolean = false,
)

/** Keeps the ticked members across a screen rotation and Android ending the app. */
private val EmergencyMemberStatesSaver =
    listSaver<SnapshotStateMap<String, EmergencyMemberDraftState>, String>(
        save = { states ->
            states.entries.flatMap { (participantId, st) ->
                listOf(
                    participantId,
                    st.relationship,
                    (if (st.selected) "1" else "0") +
                        (if (st.isPrimaryContact) "1" else "0") +
                        (if (st.canReportForFamily) "1" else "0"),
                )
            }
        },
        restore = { saved ->
            mutableStateMapOf<String, EmergencyMemberDraftState>().apply {
                saved.chunked(3).forEach { entry ->
                    if (entry.size == 3 && entry[2].length == 3) {
                        put(
                            entry[0],
                            EmergencyMemberDraftState(
                                selected = entry[2][0] == '1',
                                relationship = entry[1],
                                isPrimaryContact = entry[2][1] == '1',
                                canReportForFamily = entry[2][2] == '1',
                            ),
                        )
                    }
                }
            }
        },
    )

@Composable
internal fun EmergencyFamilyEditorDialog(
    existing: EmergencyFamilyDetail?,
    groups: List<TerritoryGroup>,
    participants: List<EmergencyParticipantOption>,
    participantsLoading: Boolean,
    saving: Boolean,
    error: String?,
    onSave: (existingId: String?, EmergencyFamilyWriteRequest) -> Unit,
    onDismiss: () -> Unit,
    /** Why [participants] could not be read, with [onRetryParticipants] to try again. */
    participantsError: String? = null,
    onRetryParticipants: () -> Unit = {},
) {
    // What is typed is only found again for the same family: FieldServiceMeetingDialogs.kt says why.
    // Also only for the family as it was then: over a newer one it would undo somebody else's
    // change, which a plugin before 0.1.342 does not notice.
    key(existing?.id, existing?.updatedAt) {
        val tfColors = accessibleOutlinedTextFieldColors()
        var name by rememberSaveable(existing?.id) { mutableStateOf(existing?.name.orEmpty()) }
        var notes by rememberSaveable(existing?.id) { mutableStateOf(existing?.notes.orEmpty()) }
        var groupId by rememberSaveable(existing?.id) {
            mutableIntStateOf(existing?.groupId ?: groups.firstOrNull()?.id ?: 0)
        }
        var search by rememberSaveable(existing?.id) { mutableStateOf("") }
        var localError by remember { mutableStateOf<String?>(null) }

        val memberStates = rememberSaveable(existing?.id, saver = EmergencyMemberStatesSaver) {
            mutableStateMapOf<String, EmergencyMemberDraftState>().apply {
                existing?.members.orEmpty().forEach { m ->
                    put(
                        m.participantId,
                        EmergencyMemberDraftState(
                            selected = true,
                            relationship = m.relationship.ifBlank { DEFAULT_FAMILY_RELATIONSHIP },
                            isPrimaryContact = m.isPrimaryContact,
                            canReportForFamily = m.canReportForFamily,
                        ),
                    )
                }
            }
        }

        LaunchedEffect(groups) {
            if (groupId <= 0 && groups.isNotEmpty()) {
                groupId = groups.first().id
            }
        }

        FormAlertDialog(
            onDismissRequest = { if (!saving) onDismiss() },
            dismissOnClickOutside = false,
            title = { Text(if (existing == null) "Add family" else "Edit family") },
            text = {
                ScrollingDialogBody(problem = localError ?: error, problemTitle = "Could not save family") {
                    OutlinedTextField(
                        value = name,
                        onValueChange = { if (it.fitsIn(MAX_EMERGENCY_FAMILY_NAME_CHARS)) name = it },
                        label = { Text("Family name *") },
                        singleLine = true,
                        enabled = !saving,
                        colors = tfColors,
                        modifier = Modifier.fillMaxWidth(),
                    )
                    if (groups.size > 1) {
                        Text("Field service group", style = MaterialTheme.typography.titleSmall)
                        groups.forEach { g ->
                            SelectableChoiceRow(
                                title = g.label,
                                explanation = null,
                                selected = groupId == g.id,
                                enabled = !saving,
                                onSelect = { groupId = g.id },
                            )
                        }
                    }
                    OutlinedTextField(
                        value = notes,
                        onValueChange = { if (it.fitsIn(MAX_EMERGENCY_FAMILY_NOTES_CHARS)) notes = it },
                        label = { Text("Notes (optional)") },
                        minLines = 2,
                        enabled = !saving,
                        colors = tfColors,
                        modifier = Modifier.fillMaxWidth(),
                    )
                    Text("Family members", style = MaterialTheme.typography.titleSmall, modifier = Modifier.semantics { heading() })
                    OutlinedTextField(
                        value = search,
                        onValueChange = { search = it },
                        label = { Text("Filter publishers") },
                        singleLine = true,
                        enabled = !saving,
                        colors = tfColors,
                        modifier = Modifier.fillMaxWidth(),
                    )
                    if (participantsError != null) {
                        LoadErrorPanel(
                            title = "Publishers unavailable",
                            message = participantsError,
                            loading = participantsLoading,
                            onRetry = onRetryParticipants,
                        )
                    }
                    if (participants.isEmpty() && (participantsLoading || participantsError != null)) {
                        if (participantsLoading) Text("Loading publishers\u2026", style = MaterialTheme.typography.bodyMedium)
                    } else {
                        val needle = search.trim()
                        val filtered = participants.filter { p ->
                            (groupId <= 0 || p.groupId == groupId || memberStates[p.id]?.selected == true) &&
                                (needle.isEmpty() ||
                                    p.firstName.contains(needle, ignoreCase = true) ||
                                    p.lastName.contains(needle, ignoreCase = true))
                        }
                        if (filtered.isEmpty()) {
                            Text("No publishers in this group.", style = MaterialTheme.typography.bodyMedium)
                        }
                        filtered.forEach { p ->
                            val st = memberStates[p.id] ?: EmergencyMemberDraftState()
                            val display = "${p.lastName}, ${p.firstName}".trim(',', ' ') +
                                if (!p.active) " (${FAMILY_MEMBER_NOT_CURRENT_LABEL.lowercase()})" else ""
                            AppCard {
                                ToggleRow(
                                    title = display,
                                    explanation = null,
                                    checked = st.selected,
                                    enabled = !saving,
                                    onCheckedChange = { checked ->
                                        memberStates[p.id] = st.copy(
                                            selected = checked,
                                            isPrimaryContact = if (checked) st.isPrimaryContact else false,
                                        )
                                    },
                                )
                                if (st.selected) {
                                    OutlinedTextField(
                                        value = st.relationship,
                                        onValueChange = {
                                            if (it.fitsIn(MAX_EMERGENCY_RELATIONSHIP_CHARS)) {
                                                memberStates[p.id] = st.copy(relationship = it)
                                            }
                                        },
                                        label = { Text("Relationship") },
                                        singleLine = true,
                                        enabled = !saving,
                                        colors = tfColors,
                                        modifier = Modifier.fillMaxWidth(),
                                    )
                                    ToggleRow(
                                        title = "Primary contact",
                                        explanation = null,
                                        checked = st.isPrimaryContact,
                                        enabled = !saving,
                                        onCheckedChange = { checked ->
                                            if (checked) {
                                                memberStates.keys.toList().forEach { otherId ->
                                                    if (otherId != p.id) {
                                                        memberStates[otherId]?.let { other ->
                                                            if (other.isPrimaryContact) {
                                                                memberStates[otherId] = other.copy(isPrimaryContact = false)
                                                            }
                                                        }
                                                    }
                                                }
                                            }
                                            memberStates[p.id] = st.copy(isPrimaryContact = checked)
                                        },
                                    )
                                    ToggleRow(
                                        title = CAN_SEND_REPORTS_LABEL,
                                        explanation = null,
                                        checked = st.canReportForFamily,
                                        enabled = !saving,
                                        onCheckedChange = { memberStates[p.id] = st.copy(canReportForFamily = it) },
                                    )
                                }
                            }
                        }
                    }
                }
            },
            confirmButton = {
                Button(
                    enabled = !saving,
                    onClick = {
                        val trimmedName = name.trim()
                        if (trimmedName.isEmpty()) {
                            localError = "Enter a family name."
                            return@Button
                        }
                        if (groupId <= 0) {
                            localError = "Choose a group."
                            return@Button
                        }
                        val trimmedNotes = notes.trim()
                        val longRelationship = memberStates.values.any {
                            it.selected && !it.relationship.trim().fitsIn(MAX_EMERGENCY_RELATIONSHIP_CHARS)
                        }
                        when {
                            !trimmedName.fitsIn(MAX_EMERGENCY_FAMILY_NAME_CHARS) -> {
                                localError = "The family name can be up to $MAX_EMERGENCY_FAMILY_NAME_CHARS characters."
                                return@Button
                            }
                            !trimmedNotes.fitsIn(MAX_EMERGENCY_FAMILY_NOTES_CHARS) -> {
                                localError = "Notes can be up to $MAX_EMERGENCY_FAMILY_NOTES_CHARS characters."
                                return@Button
                            }
                            longRelationship -> {
                                localError = "A relationship can be up to $MAX_EMERGENCY_RELATIONSHIP_CHARS characters."
                                return@Button
                            }
                        }
                        localError = null
                        val members = memberStates.entries
                            .filter { it.value.selected }
                            .map { (pid, st) ->
                                EmergencyMemberInput(
                                    participantId = pid,
                                    relationship = st.relationship.trim().ifEmpty { DEFAULT_FAMILY_RELATIONSHIP },
                                    isPrimaryContact = st.isPrimaryContact,
                                    canReportForFamily = st.canReportForFamily,
                                )
                            }
                        onSave(
                            existing?.id,
                            EmergencyFamilyWriteRequest(
                                groupId = groupId,
                                name = trimmedName,
                                notes = trimmedNotes,
                                members = members,
                                expectedUpdatedAt = existing?.takeIf { it.checksVersion }?.updatedAt,
                            ),
                        )
                    },
                ) { Text(if (saving) "Saving\u2026" else "Save") }
            },
            dismissButton = {
                TextButton(onClick = onDismiss, enabled = !saving) { Text("Cancel") }
            },
        )
    }
}

@Composable
private fun EmergencyRecordEditorDialog(
    familyId: String,
    revealed: EmergencyRevealedRecord?,
    saving: Boolean,
    error: String?,
    onSave: (familyId: String, PublisherEmergencyPayload) -> Unit,
    onDismiss: () -> Unit,
) {
    // What is typed is only found again for the same family's record, as it was then:
    // FieldServiceMeetingDialogs.kt says why, and a plugin before 0.1.342 takes no version with this save.
    key(familyId, revealed?.id, revealed?.updatedAt) {
        val existingPayload = revealed?.payload
        var draft by rememberSaveable(familyId, revealed?.id, revealed?.updatedAt, stateSaver = SelfEmergencyDraft.Saver) {
            mutableStateOf(SelfEmergencyDraft.from(existingPayload))
        }
        val immutableConsent = revealed != null && (revealed.source == "public_form" || revealed.consentHash != null)
        var localError by remember { mutableStateOf<String?>(null) }
        val tfColors = accessibleOutlinedTextFieldColors()

        @Composable
        fun Field(label: String, value: String, singleLine: Boolean = true, onValueChange: (String) -> Unit) {
            OutlinedTextField(
                value = value,
                onValueChange = onValueChange,
                label = { Text(label) },
                singleLine = singleLine,
                minLines = if (singleLine) 1 else 2,
                enabled = !saving && !immutableConsent,
                colors = tfColors,
                modifier = Modifier.fillMaxWidth(),
            )
        }

        FormAlertDialog(
            onDismissRequest = { if (!saving) onDismiss() },
            dismissOnClickOutside = false,
            title = { Text(if (revealed == null) "Add emergency record" else "Emergency record") },
            text = {
                ScrollingDialogBody(problem = localError ?: error, problemTitle = "Record error") {
                    if (immutableConsent) {
                        InfoPanel(
                            title = "Consent record",
                            message = "The family gave its consent with this record, so it can't be changed by hand. Delete it first, or send the family an invite.",
                            severity = InfoPanelSeverity.Info,
                        )
                    }
                    Text("Contact info", style = MaterialTheme.typography.titleSmall)
                    Field("Contact name *", draft.contactName) { draft = draft.copy(contactName = it) }
                    Field("Contact phone *", draft.contactPhone) { draft = draft.copy(contactPhone = it) }
                    Field("Contact email", draft.contactEmail) { draft = draft.copy(contactEmail = it) }

                    Text("Current address", style = MaterialTheme.typography.titleSmall)
                    Field("Street address line 1 *", draft.addressLine1) { draft = draft.copy(addressLine1 = it) }
                    Field("Suburb", draft.addressSuburb) { draft = draft.copy(addressSuburb = it) }
                    Field("City *", draft.addressCity) { draft = draft.copy(addressCity = it) }
                    Field("Province", draft.addressProvince) { draft = draft.copy(addressProvince = it) }
                    Field("Postal code", draft.addressPostalCode) { draft = draft.copy(addressPostalCode = it) }
                    Field("Country *", draft.addressCountry) { draft = draft.copy(addressCountry = it) }

                    Text("Emergency contact", style = MaterialTheme.typography.titleSmall)
                    Field("Emergency contact name *", draft.emergencyContactName) { draft = draft.copy(emergencyContactName = it) }
                    Field("Relationship", draft.emergencyContactRelationship) { draft = draft.copy(emergencyContactRelationship = it) }
                    Field("Emergency contact phone *", draft.emergencyContactPhone) { draft = draft.copy(emergencyContactPhone = it) }
                    Field("Emergency contact email", draft.emergencyContactEmail) { draft = draft.copy(emergencyContactEmail = it) }

                    Text("Emergency contact address", style = MaterialTheme.typography.titleSmall)
                    Field("Emergency street address *", draft.emergencyAddressLine1) { draft = draft.copy(emergencyAddressLine1 = it) }
                    Field("Emergency city *", draft.emergencyAddressCity) { draft = draft.copy(emergencyAddressCity = it) }
                    Field("Emergency country *", draft.emergencyAddressCountry) { draft = draft.copy(emergencyAddressCountry = it) }

                    Text("Additional notes", style = MaterialTheme.typography.titleSmall)
                    Field("Additional notes", draft.additionalNotes, singleLine = false) { draft = draft.copy(additionalNotes = it) }
                }
            },
            confirmButton = {
                if (!immutableConsent) {
                    Button(
                        enabled = !saving,
                        onClick = {
                            val payload = draft.toPayload(existingPayload)
                            val curAddr = payload.currentAddress
                            val emgAddr = payload.emergencyAddress
                            val missing = payload.contactName.isNullOrBlank() ||
                                payload.contactPhone.isNullOrBlank() ||
                                curAddr == null ||
                                curAddr.line1.isNullOrBlank() ||
                                curAddr.city.isNullOrBlank() ||
                                curAddr.country.isNullOrBlank() ||
                                payload.emergencyContactName.isNullOrBlank() ||
                                payload.emergencyContactPhone.isNullOrBlank() ||
                                emgAddr == null ||
                                emgAddr.line1.isNullOrBlank() ||
                                emgAddr.city.isNullOrBlank() ||
                                emgAddr.country.isNullOrBlank()
                            if (missing) {
                                localError = "Fill in every required (*) contact and address field."
                                return@Button
                            }
                            localError = null
                            onSave(familyId, payload)
                        },
                    ) { Text(if (saving) "Saving\u2026" else "Save record") }
                } else {
                    TextButton(onClick = onDismiss) { Text("Close") }
                }
            },
            dismissButton = {
                if (!immutableConsent) {
                    TextButton(onClick = onDismiss, enabled = !saving) { Text("Cancel") }
                }
            },
        )
    }
}

@Composable
private fun EmergencyDeletionRequestDialog(
    detail: EmergencyDeletionRequestDetail?,
    groups: List<TerritoryGroup>,
    familiesById: Map<String, String>,
    loading: Boolean,
    busy: Boolean,
    error: String?,
    onResolve: (requestId: String, deleteRecord: Boolean) -> Unit,
    onDismiss: () -> Unit,
) {
    // A second tap that is waited for stays with its request, also after Android closed the app.
    var confirmMode by key(detail?.id) { rememberSaveable { mutableStateOf<String?>(null) } }

    AlertDialog(
        onDismissRequest = { if (!busy) onDismiss() },
        properties = secureDialogProperties(),
        title = {
            SecureDialogWindow()
            // A request that is not linked to a family (or whose family is gone) has no name.
            val title = detail?.let { request ->
                request.familyId?.let { familiesById[it] } ?: "Family"
            } ?: "Deletion request"
            Text(title)
        },
        text = {
            ScrollingDialogBody(problem = error, problemTitle = "Deletion request error") {
                if (loading && detail == null) {
                    Text("Decrypting deletion request\u2026", style = MaterialTheme.typography.bodyLarge)
                    return@ScrollingDialogBody
                }
                if (detail == null) {
                    Text("Request unavailable.", style = MaterialTheme.typography.bodyMedium)
                    return@ScrollingDialogBody
                }
                val groupLabel = groups.firstOrNull { it.id == detail.groupId }?.label ?: "Group ${detail.groupId}"
                StatusBadge(kind = if (detail.status == "resolved") StatusKind.Neutral else StatusKind.NeedsReview, label = detail.status)
                Text("Group: $groupLabel", style = MaterialTheme.typography.bodyMedium)
                detail.requestedAt?.let {
                    Text("Requested: $it", style = MaterialTheme.typography.bodySmall, color = MaterialTheme.colorScheme.onSurfaceVariant)
                }
                detail.payload.forEach { (k, v) ->
                    BulletRow("$k: $v")
                }
                if (detail.status != "resolved") {
                    Button(
                        onClick = {
                            if (confirmMode == "delete") {
                                confirmMode = null
                                onResolve(detail.id, true)
                            } else {
                                confirmMode = "delete"
                            }
                        },
                        enabled = !busy,
                        modifier = Modifier.fillMaxWidth().heightIn(min = Dimens.buttonHeight),
                    ) { Text(if (confirmMode == "delete") "Confirm delete record & resolve" else "Delete record & resolve") }
                    OutlinedButton(
                        onClick = {
                            if (confirmMode == "keep") {
                                confirmMode = null
                                onResolve(detail.id, false)
                            } else {
                                confirmMode = "keep"
                            }
                        },
                        enabled = !busy,
                        modifier = Modifier.fillMaxWidth().heightIn(min = Dimens.buttonHeight),
                    ) { Text(if (confirmMode == "keep") "Confirm keep record & resolve" else "Keep record & resolve") }
                }
            }
        },
        confirmButton = {
            TextButton(onClick = onDismiss, enabled = !busy) { Text("Close") }
        },
    )
}

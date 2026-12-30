package za.org.congregationassistant.ui.screens

import androidx.compose.foundation.layout.Arrangement
import androidx.compose.foundation.layout.Column
import androidx.compose.foundation.layout.fillMaxWidth
import androidx.compose.foundation.layout.heightIn
import androidx.compose.foundation.selection.selectableGroup
import androidx.compose.material3.AlertDialog
import androidx.compose.material3.ButtonDefaults
import androidx.compose.material3.MaterialTheme
import androidx.compose.material3.OutlinedButton
import androidx.compose.material3.OutlinedTextField
import androidx.compose.material3.Text
import androidx.compose.material3.TextButton
import androidx.compose.runtime.Composable
import androidx.compose.runtime.getValue
import androidx.compose.runtime.mutableStateOf
import androidx.compose.runtime.remember
import androidx.compose.runtime.saveable.listSaver
import androidx.compose.runtime.saveable.rememberSaveable
import androidx.compose.runtime.setValue
import androidx.compose.ui.Modifier
import androidx.compose.ui.platform.testTag
import java.time.LocalDate
import za.org.congregationassistant.data.FieldServiceMeetingGroup
import za.org.congregationassistant.data.GroupVisit
import za.org.congregationassistant.data.GroupVisitGenerateRequest
import za.org.congregationassistant.data.GroupVisitGenerateResult
import za.org.congregationassistant.data.GroupVisitInterval
import za.org.congregationassistant.data.GroupVisitSave
import za.org.congregationassistant.data.GroupVisitsBundle
import za.org.congregationassistant.data.MAX_GROUP_VISIT_GENERATE
import za.org.congregationassistant.data.ShepherdingStatus
import za.org.congregationassistant.ui.GROUP_VISITS_MAX_GENERATE_MESSAGE
import za.org.congregationassistant.ui.GroupVisitDialog
import za.org.congregationassistant.ui.GroupVisitsUiState
import za.org.congregationassistant.ui.previewKey
import za.org.congregationassistant.ui.components.CheckboxRow
import za.org.congregationassistant.ui.components.ChoiceSwitcher
import za.org.congregationassistant.ui.components.SectionHeading
import za.org.congregationassistant.ui.components.SelectableChoiceRow
import za.org.congregationassistant.ui.theme.Dimens
import za.org.congregationassistant.ui.visit

internal const val GROUP_VISIT_EDIT_DIALOG_TAG = "group-visit-edit-dialog"
internal const val GROUP_VISIT_GENERATE_DIALOG_TAG = "group-visit-generate-dialog"
internal const val GROUP_VISIT_EXPORT_DIALOG_TAG = "group-visit-export-dialog"
internal const val GROUP_VISIT_DELETE_DIALOG_TAG = "group-visit-delete-dialog"
internal const val GROUP_VISITS_PREVIEW_FIRST_MESSAGE = "Preview the dates for these choices before saving."

@Composable
internal fun GroupVisitsDialogs(
    state: GroupVisitsUiState,
    onDismiss: () -> Unit,
    onSave: (GroupVisitDialog, GroupVisitSave) -> Unit,
    onDelete: (GroupVisitDialog.ConfirmDelete) -> Unit,
    onPreviewGenerate: (GroupVisitGenerateRequest) -> Unit,
    onConfirmGenerate: (GroupVisitGenerateRequest) -> Unit,
    onExportPdf: (LocalDate, LocalDate) -> Unit,
) {
    val bundle = state.bundle ?: return
    when (val dialog = state.dialog) {
        null -> Unit
        GroupVisitDialog.Add -> GroupVisitEditDialog(
            visit = null,
            bundle = bundle,
            saving = state.saving,
            error = state.dialogError,
            onDismiss = onDismiss,
            onSave = { save -> onSave(dialog, save) },
        )
        is GroupVisitDialog.Edit -> bundle.visit(dialog.visitId)?.let { visit ->
            GroupVisitEditDialog(
                visit = visit,
                bundle = bundle,
                saving = state.saving,
                error = state.dialogError,
                onDismiss = onDismiss,
                onSave = { save -> onSave(dialog, save) },
            )
        }
        GroupVisitDialog.Generate -> GroupVisitGenerateDialog(
            bundle = bundle,
            saving = state.saving,
            previewBusy = state.previewBusy,
            preview = state.preview,
            error = state.dialogError,
            onDismiss = onDismiss,
            onPreview = onPreviewGenerate,
            onConfirm = onConfirmGenerate,
        )
        GroupVisitDialog.ExportPdf -> GroupVisitExportPdfDialog(
            bundle = bundle,
            busy = state.pdfBusy,
            error = state.dialogError,
            onDismiss = onDismiss,
            onExport = onExportPdf,
        )
        is GroupVisitDialog.ConfirmDelete -> bundle.visit(dialog.visitId)?.let { visit ->
            AlertDialog(
                onDismissRequest = { if (!state.saving) onDismiss() },
                modifier = Modifier.testTag(GROUP_VISIT_DELETE_DIALOG_TAG),
                properties = secureDialogProperties(),
                title = {
                    SecureDialogWindow()
                    Text("Delete this group visit?")
                },
                text = {
                    ScrollingDialogBody(problem = state.dialogError, problemTitle = "Not deleted") {
                        Text(formatGroupVisitDateRange(visit.startDate, visit.endDate), style = MaterialTheme.typography.bodyMedium)
                        Text(visit.groupName, style = MaterialTheme.typography.titleSmall)
                        Text(
                            "It is removed for everyone, with its notes. This can't be undone.",
                            style = MaterialTheme.typography.bodyMedium,
                        )
                    }
                },
                confirmButton = {
                    TextButton(
                        onClick = { onDelete(dialog) },
                        enabled = !state.saving,
                        colors = ButtonDefaults.textButtonColors(contentColor = MaterialTheme.colorScheme.error),
                    ) { Text(if (state.saving) "Deleting…" else "Delete") }
                },
                dismissButton = { TextButton(onClick = onDismiss, enabled = !state.saving) { Text("Keep it") } },
            )
        }
    }
}

private fun GroupVisitDraft.savedValues(): List<Any> = listOf(
    groupId ?: 0,
    startDate.orEmpty(),
    endDate.orEmpty(),
    status.wire,
    notes,
)

private const val GROUP_VISIT_DRAFT_SAVED_VALUES = 5

private fun groupVisitDraftFrom(values: List<Any?>): GroupVisitDraft = GroupVisitDraft(
    groupId = (values[0] as Int).takeIf { it > 0 },
    startDate = (values[1] as String).ifEmpty { null },
    endDate = (values[2] as String).ifEmpty { null },
    status = ShepherdingStatus.fromWire(values[3] as String) ?: ShepherdingStatus.PLANNED,
    notes = values[4] as String,
)

private val GroupVisitDraftSaver = listSaver<GroupVisitDraft, Any>(
    save = { it.savedValues() },
    restore = { groupVisitDraftFrom(it) },
)

private val GroupVisitEditBaseSaver = listSaver<GroupVisitEditBase, Any>(
    save = { it.draft.savedValues() + it.rowVersion },
    restore = {
        GroupVisitEditBase(
            draft = groupVisitDraftFrom(it.take(GROUP_VISIT_DRAFT_SAVED_VALUES)),
            rowVersion = it[GROUP_VISIT_DRAFT_SAVED_VALUES] as Int,
        )
    },
)

@Composable
private fun GroupVisitEditDialog(
    visit: GroupVisit?,
    bundle: GroupVisitsBundle,
    saving: Boolean,
    error: String?,
    onDismiss: () -> Unit,
    onSave: (GroupVisitSave) -> Unit,
) {
    val stored = visit?.editBase()
    val window = remember(bundle.today, bundle.from, bundle.to) { groupVisitsDateWindow(bundle) }
    RebasingFormEditDialog(
        title = if (visit == null) "Add group visit" else "Service Overseer group visit",
        dialogKey = visit?.id ?: "new-group-visit",
        stored = stored,
        initialBase = stored ?: GroupVisitEditBase(newGroupVisitDraft(bundle), rowVersion = 0),
        baseSaver = GroupVisitEditBaseSaver,
        draftSaver = GroupVisitDraftSaver,
        draftOf = GroupVisitEditBase::draft,
        sameAs = GroupVisitDraft::sameAs,
        rebasedOnto = GroupVisitDraft::rebasedOnto,
        saving = saving,
        error = error,
        confirmLabel = if (visit == null) "Add" else "Save",
        onDismiss = onDismiss,
        onSave = { draft, opened -> draft.save(visit, opened, window).fold({ save -> null.also { if (save == null) onDismiss() else onSave(save) } }, Throwable::message) },
        modifier = Modifier.testTag(GROUP_VISIT_EDIT_DIALOG_TAG),
    ) { draft, _, onDraftChange ->
        SectionHeading("Field service group")
        Column(modifier = Modifier.selectableGroup()) {
            // A visit of a group that is no longer active keeps its group to choose.
            val inactiveGroup = visit?.takeIf { v -> bundle.groups.none { it.id == v.groupId } }
                ?.let { FieldServiceMeetingGroup(id = it.groupId, name = "${it.groupName} (inactive)") }
            (listOfNotNull(inactiveGroup) + bundle.groups).forEach { group ->
                SelectableChoiceRow(
                    title = group.name,
                    explanation = null,
                    selected = draft.groupId == group.id,
                    enabled = !saving,
                    onSelect = { onDraftChange(draft.copy(groupId = group.id)) },
                )
            }
        }
        MeetingDateField(
            label = "Start date",
            date = draft.startDate?.let(::parseScheduleDateOrNull),
            earliest = window.start,
            latest = window.endInclusive,
            enabled = !saving,
            initial = parseScheduleDateOrNull(bundle.today),
        ) { picked ->
            val currentEnd = draft.endDate?.let(::parseScheduleDateOrNull)
            val previousStart = draft.startDate?.let(::parseScheduleDateOrNull)
            val wasAutoEnd = previousStart != null && currentEnd == suggestedGroupVisitEnd(previousStart)
            val nextEnd = if (currentEnd == null || currentEnd.isBefore(picked) || wasAutoEnd) {
                suggestedGroupVisitEnd(picked)
            } else {
                currentEnd
            }
            onDraftChange(draft.copy(startDate = picked.toString(), endDate = nextEnd.toString()))
        }
        MeetingDateField(
            label = "End date",
            date = draft.endDate?.let(::parseScheduleDateOrNull),
            earliest = draft.startDate?.let(::parseScheduleDateOrNull) ?: window.start,
            latest = window.endInclusive,
            enabled = !saving,
            initial = draft.startDate?.let(::parseScheduleDateOrNull) ?: parseScheduleDateOrNull(bundle.today),
        ) { picked ->
            onDraftChange(draft.copy(endDate = picked.toString()))
        }
        SectionHeading("Status")
        ChoiceSwitcher(
            options = ShepherdingStatus.entries.map(ShepherdingStatus::label),
            selectedIndex = draft.status.ordinal,
            onSelect = { onDraftChange(draft.copy(status = ShepherdingStatus.entries[it])) },
            enabledOptions = ShepherdingStatus.entries.map { !saving },
        )
        OutlinedTextField(
            value = draft.notes,
            onValueChange = { onDraftChange(draft.copy(notes = it)) },
            label = { Text("Notes (optional)") },
            supportingText = { Text("Private to the Coordinator and Service Overseer; never shown on Overview or PDF.") },
            minLines = 3,
            enabled = !saving,
            modifier = Modifier.fillMaxWidth(),
        )
    }
}

@Composable
private fun GroupVisitGenerateDialog(
    bundle: GroupVisitsBundle,
    saving: Boolean,
    previewBusy: Boolean,
    preview: GroupVisitGenerateResult?,
    error: String?,
    onDismiss: () -> Unit,
    onPreview: (GroupVisitGenerateRequest) -> Unit,
    onConfirm: (GroupVisitGenerateRequest) -> Unit,
) {
    val today = parseScheduleDateOrNull(bundle.today) ?: LocalDate.now()
    val window = remember(bundle.today, bundle.from, bundle.to) { groupVisitsDateWindow(bundle) }
    var startDate by rememberSaveable { mutableStateOf(nextSaturdayOnOrAfter(today).toString()) }
    var interval by rememberSaveable { mutableStateOf(GroupVisitInterval.MONTHLY) }
    var reverseOrder by rememberSaveable { mutableStateOf(false) }
    var countText by rememberSaveable { mutableStateOf(bundle.groups.size.coerceIn(1, MAX_GROUP_VISIT_GENERATE).toString()) }
    var skipEvents by rememberSaveable { mutableStateOf(true) }
    var problem by rememberSaveable { mutableStateOf<String?>(null) }
    // The choices the shown preview was made for; it is shown, and saved, only while they still hold.
    var previewedFor by remember { mutableStateOf<GroupVisitGenerateRequest?>(null) }

    fun requestOrProblem(): Pair<GroupVisitGenerateRequest?, String?> {
        val parsedDate = parseScheduleDateOrNull(startDate) ?: return null to CHOOSE_GROUP_VISIT_START_MESSAGE
        val count = countText.trim().toIntOrNull()
        if (count == null || count !in 1..MAX_GROUP_VISIT_GENERATE) return null to GROUP_VISITS_MAX_GENERATE_MESSAGE
        val ids = (if (reverseOrder) bundle.groups.reversed() else bundle.groups).map { it.id }
        if (ids.isEmpty()) return null to "There are no active groups."
        return GroupVisitGenerateRequest(
            startDate = parsedDate.toString(),
            interval = interval,
            count = count,
            groupIds = ids,
            skipCongregationEvents = skipEvents,
            save = false,
        ) to null
    }

    val current = requestOrProblem().first
    val shownPreview = preview?.takeIf { current != null && previewedFor == current.previewKey() }

    val busy = saving || previewBusy
    FormAlertDialog(
        onDismissRequest = { if (!busy) onDismiss() },
        modifier = Modifier.testTag(GROUP_VISIT_GENERATE_DIALOG_TAG),
        title = { Text("Generate future schedule") },
        text = {
            ScrollingDialogBody(problem = problem ?: error, problemTitle = "Could not generate") {
                Text(
                    "Creates future Service Overseer visits rotating across active groups. You can adjust any date afterwards.",
                    style = MaterialTheme.typography.bodyMedium,
                    color = MaterialTheme.colorScheme.onSurfaceVariant,
                )
                MeetingDateField(
                    label = "First visit date",
                    date = parseScheduleDateOrNull(startDate),
                    earliest = window.start,
                    latest = window.endInclusive,
                    enabled = !busy,
                    initial = today,
                ) { startDate = it.toString() }
                SectionHeading("Cadence")
                ChoiceSwitcher(
                    options = GroupVisitInterval.entries.map(GroupVisitInterval::label),
                    selectedIndex = interval.ordinal,
                    onSelect = { interval = GroupVisitInterval.entries[it] },
                    enabledOptions = GroupVisitInterval.entries.map { !busy },
                )
                SectionHeading("Group order")
                ChoiceSwitcher(
                    options = listOf("Group order", "Reverse order"),
                    selectedIndex = if (reverseOrder) 1 else 0,
                    onSelect = { reverseOrder = it == 1 },
                    enabledOptions = listOf(!busy, !busy),
                )
                OutlinedTextField(
                    value = countText,
                    onValueChange = { countText = it.filter(Char::isDigit).take(2) },
                    label = { Text("Number of visits (1–$MAX_GROUP_VISIT_GENERATE)") },
                    singleLine = true,
                    enabled = !busy,
                    modifier = Modifier.fillMaxWidth(),
                )
                CheckboxRow(
                    title = "Skip assembly, convention, and circuit visit weekends",
                    checked = skipEvents,
                    enabled = !busy,
                    onCheckedChange = { skipEvents = it },
                )
                OutlinedButton(
                    onClick = {
                        val (request, invalid) = requestOrProblem()
                        problem = invalid
                        if (request != null) {
                            previewedFor = request.previewKey()
                            onPreview(request)
                        }
                    },
                    enabled = !busy,
                    modifier = Modifier.fillMaxWidth().heightIn(min = Dimens.buttonHeight),
                ) { Text(if (previewBusy) "Previewing…" else "Preview dates") }
                shownPreview?.let { result ->
                    Column(verticalArrangement = Arrangement.spacedBy(Dimens.spaceXs)) {
                        SectionHeading("Proposed visits (${result.visits.size})")
                        result.visits.forEach { item ->
                            Text(
                                "${item.groupName} · ${formatGroupVisitDateRange(item.startDate, item.endDate)}",
                                style = MaterialTheme.typography.bodyMedium,
                            )
                        }
                        if (result.alreadyPlanned.isNotEmpty()) {
                            Text(
                                "Left out, already planned: " + result.alreadyPlanned.joinToString(", ") {
                                    "${it.groupName} (${formatGroupVisitDateRange(it.startDate, it.endDate)})"
                                },
                                style = MaterialTheme.typography.bodySmall,
                                color = MaterialTheme.colorScheme.onSurfaceVariant,
                            )
                        }
                        if (result.skippedEvents.isNotEmpty()) {
                            Text(
                                "Skipped: " + result.skippedEvents.joinToString(", ") {
                                    "${it.label.ifBlank { it.type }} (${friendlyDate(it.date)})"
                                },
                                style = MaterialTheme.typography.bodySmall,
                                color = MaterialTheme.colorScheme.onSurfaceVariant,
                            )
                        }
                    }
                }
            }
        },
        confirmButton = {
            TextButton(
                enabled = !busy,
                onClick = {
                    val (request, invalid) = requestOrProblem()
                    when {
                        request == null -> problem = invalid
                        shownPreview == null -> problem = GROUP_VISITS_PREVIEW_FIRST_MESSAGE
                        else -> {
                            problem = null
                            onConfirm(request.copy(save = true))
                        }
                    }
                },
            ) { Text(if (saving) "Saving…" else "Save schedule") }
        },
        dismissButton = { TextButton(onClick = onDismiss, enabled = !busy) { Text("Cancel") } },
    )
}

@Composable
private fun GroupVisitExportPdfDialog(
    bundle: GroupVisitsBundle,
    busy: Boolean,
    error: String?,
    onDismiss: () -> Unit,
    onExport: (LocalDate, LocalDate) -> Unit,
) {
    val today = parseScheduleDateOrNull(bundle.today) ?: LocalDate.now()
    val upcoming = remember(bundle, today) {
        bundle.visits.filter {
            (it.status == ShepherdingStatus.PLANNED || it.status == ShepherdingStatus.POSTPONED) &&
                (parseScheduleDateOrNull(it.endDate)?.isBefore(today) == false)
        }
    }
    val initialFrom = upcoming.firstOrNull()?.startDate?.let(::parseScheduleDateOrNull) ?: today
    val initialTo = upcoming.lastOrNull()?.endDate?.let(::parseScheduleDateOrNull) ?: today.plusDays(180)
    var from by rememberSaveable { mutableStateOf(initialFrom.toString()) }
    var to by rememberSaveable { mutableStateOf(maxOf(initialFrom, initialTo).toString()) }
    var problem by rememberSaveable { mutableStateOf<String?>(null) }

    val window = remember(bundle.today, bundle.from, bundle.to) { groupVisitsDateWindow(bundle) }
    FormAlertDialog(
        onDismissRequest = { if (!busy) onDismiss() },
        modifier = Modifier.testTag(GROUP_VISIT_EXPORT_DIALOG_TAG),
        title = { Text("Export notice-board PDF") },
        text = {
            ScrollingDialogBody(problem = problem ?: error, problemTitle = "Could not export") {
                Text(
                    "Prepares a printable Group Visits notice-board sheet (planned and postponed visits only, never private notes).",
                    style = MaterialTheme.typography.bodyMedium,
                    color = MaterialTheme.colorScheme.onSurfaceVariant,
                )
                MeetingDateField(
                    label = "From date",
                    date = parseScheduleDateOrNull(from),
                    earliest = window.start,
                    latest = window.endInclusive,
                    enabled = !busy,
                    initial = initialFrom,
                ) { from = it.toString() }
                MeetingDateField(
                    label = "To date",
                    date = parseScheduleDateOrNull(to),
                    earliest = parseScheduleDateOrNull(from) ?: window.start,
                    latest = window.endInclusive,
                    enabled = !busy,
                    initial = initialTo,
                ) { to = it.toString() }
            }
        },
        confirmButton = {
            TextButton(
                enabled = !busy,
                onClick = {
                    val f = parseScheduleDateOrNull(from)
                    val t = parseScheduleDateOrNull(to)
                    when {
                        f == null || t == null -> problem = "Choose both start and end dates."
                        t.isBefore(f) -> problem = "The last date must not be before the first."
                        else -> {
                            problem = null
                            onExport(f, t)
                        }
                    }
                },
            ) { Text(if (busy) "Preparing…" else "Share PDF") }
        },
        dismissButton = { TextButton(onClick = onDismiss, enabled = !busy) { Text("Cancel") } },
    )
}

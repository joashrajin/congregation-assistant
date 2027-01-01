package za.org.congregationassistant.ui.screens

import androidx.activity.compose.BackHandler
import androidx.compose.foundation.layout.Arrangement
import androidx.compose.foundation.layout.Column
import androidx.compose.foundation.layout.FlowRow
import androidx.compose.foundation.layout.PaddingValues
import androidx.compose.foundation.layout.Row
import androidx.compose.foundation.layout.fillMaxSize
import androidx.compose.foundation.layout.fillMaxWidth
import androidx.compose.foundation.layout.padding
import androidx.compose.foundation.lazy.LazyColumn
import androidx.compose.foundation.lazy.LazyListScope
import androidx.compose.foundation.lazy.items
import androidx.compose.foundation.lazy.rememberLazyListState
import androidx.compose.foundation.selection.selectableGroup
import androidx.compose.foundation.text.KeyboardOptions
import androidx.compose.material3.Button
import androidx.compose.material3.ButtonDefaults
import androidx.compose.material3.FilterChip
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
import androidx.compose.runtime.mutableStateOf
import androidx.compose.runtime.remember
import androidx.compose.runtime.saveable.rememberSaveable
import androidx.compose.runtime.setValue
import androidx.compose.ui.Modifier
import androidx.compose.ui.semantics.contentDescription
import androidx.compose.ui.semantics.semantics
import androidx.compose.ui.text.font.FontWeight
import androidx.compose.ui.text.input.KeyboardType
import androidx.compose.ui.unit.dp
import java.time.LocalDate
import za.org.congregationassistant.data.MaintenanceAssignment
import za.org.congregationassistant.data.MaintenanceCongregation
import za.org.congregationassistant.data.MaintenanceDueCard
import za.org.congregationassistant.data.MaintenanceHelperRequest
import za.org.congregationassistant.data.MaintenanceOverview
import za.org.congregationassistant.data.MaintenancePerson
import za.org.congregationassistant.ui.MaintenanceUiState
import za.org.congregationassistant.ui.assignment
import za.org.congregationassistant.ui.canBeCancelled
import za.org.congregationassistant.ui.cancelQuestion
import za.org.congregationassistant.ui.cardName
import za.org.congregationassistant.ui.cardRevision
import za.org.congregationassistant.ui.completionShown
import za.org.congregationassistant.ui.completionText
import za.org.congregationassistant.ui.components.AppCard
import za.org.congregationassistant.ui.components.AppPullToRefreshBox
import za.org.congregationassistant.ui.components.CheckboxRow
import za.org.congregationassistant.ui.components.InfoPanel
import za.org.congregationassistant.ui.components.InfoPanelSeverity
import za.org.congregationassistant.ui.components.SelectableChoiceRow
import za.org.congregationassistant.ui.components.StatusBadge
import za.org.congregationassistant.ui.components.StatusKind
import za.org.congregationassistant.ui.maintenanceDueText
import za.org.congregationassistant.ui.maintenanceMonthLabel
import za.org.congregationassistant.ui.peopleToOffer
import za.org.congregationassistant.ui.plannedMonth
import za.org.congregationassistant.ui.theme.Dimens
import za.org.congregationassistant.ui.ticksOpen
import za.org.congregationassistant.ui.waitingRequests
import za.org.congregationassistant.ui.whoHasIt

private fun maintenanceStatusLabel(status: String): String = when (status) {
    "recorded" -> "Recorded in portal"
    "completed" -> "Completed"
    "in_progress" -> "In progress"
    "cancelled" -> "Cancelled"
    else -> "Assigned"
}

/** The dialogs of this page; one is open at a time. */
private enum class MaintenanceForm { COMPLETE, ASK_HELPERS, ANSWER_REQUEST, ASSIGN, SKIP, CANCEL }

/** Says which card a button is for, as the same button stands on every card. */
private fun Modifier.buttonFor(label: String, card: String): Modifier = semantics { contentDescription = "$label: $card" }

private fun MaintenanceAssignment.completionTitle(): String =
    if (status == "completed") "Change the completion" else "Complete this task card"

@Composable
internal fun MaintenanceScreen(
    state: MaintenanceUiState?,
    pdfBusy: Boolean,
    onRefresh: () -> Unit,
    onShowManage: (Boolean) -> Unit,
    onSelectAssignment: (String?) -> Unit,
    onToggleChecklist: (assignmentId: String, itemId: String, status: String) -> Unit,
    onOpenHelperCandidates: (assignmentId: String?) -> Unit,
    onSubmitHelperRequest: (assignmentId: String, requestedIds: List<String>, note: String) -> Unit,
    onSubmitCompletion: (assignmentId: String, completedDate: String, durationMinutes: Int?, volunteerCount: Int?, repairNotes: String, rowVersion: Int) -> Unit,
    onRecordAssignment: (assignmentId: String) -> Unit,
    onCancelAssignment: (assignmentId: String, rowVersion: Int) -> Unit,
    onCreateAssignment: (cardId: String, mainAssigneeId: String, dueDate: String?, scheduledMonth: String?, note: String, congregationId: Int?) -> Unit,
    onSkipMonth: (cardId: String, month: String, rowVersion: Int?) -> Unit,
    onHandleHelperRequest: (requestId: String, decision: String, addHelperIds: List<String>) -> Unit,
    onOpenAssignmentPdf: (assignmentId: String, share: Boolean) -> Unit,
    onOpenCardPdf: (cardId: String) -> Unit,
    onOpenYearlySchedulePdf: () -> Unit,
) {
    val ui = state ?: MaintenanceUiState(loading = true)
    val overview = ui.overview
    val selected = overview?.assignment(ui.selectedAssignmentId)
    BackHandler(enabled = selected != null) { onSelectAssignment(null) }

    // Kept when the phone is turned, like what is typed in the dialogs: which dialog is open, and
    // the id of what it is about.
    var form by rememberSaveable { mutableStateOf<MaintenanceForm?>(null) }
    var formId by rememberSaveable { mutableStateOf("") }
    var formMonth by rememberSaveable { mutableStateOf("") }
    var formSent by rememberSaveable { mutableStateOf(false) }
    val open: (MaintenanceForm, String, String) -> Unit = { kind, id, month ->
        form = kind
        formId = id
        formMonth = month
        formSent = false
    }
    val close = { form = null }
    val approve: (MaintenanceHelperRequest) -> Unit = { request ->
        onOpenHelperCandidates(null)
        open(MaintenanceForm.ANSWER_REQUEST, request.id, "")
    }
    // A dialog stays open, with what was typed, until WordPress has saved what it sent.
    var savesSeen by rememberSaveable { mutableIntStateOf(ui.formSaves) }
    LaunchedEffect(ui.formSaves) {
        if (ui.formSaves > savesSeen) form = null
        savesSeen = ui.formSaves
    }
    val formError = ui.saveError.takeIf { formSent }

    if (overview != null) {
        val task = overview.assignment(formId)
        val dueCard = overview.dueCards.firstOrNull { it.cardId == formId }
        val request = overview.openRequests.firstOrNull { it.id == formId }
        // Keyed by its entry, so what was typed for one is never shown for another (SavedStateKeyTest).
        key(form, formId) {
            when (form) {
                MaintenanceForm.COMPLETE -> task?.let {
                    MaintenanceCompleteDialog(
                        assignment = task,
                        isManager = overview.isManager,
                        saving = ui.saving,
                        error = formError,
                        onDismiss = close,
                        onSubmit = { date, minutes, volunteers, notes, rowVersion ->
                            formSent = true
                            onSubmitCompletion(task.id, date, minutes, volunteers, notes, rowVersion)
                        },
                    )
                }
                MaintenanceForm.ASK_HELPERS -> task?.let {
                    MaintenanceHelperRequestDialog(
                        assignment = task,
                        canPickNames = overview.canPickHelperNames,
                        candidates = ui.candidates,
                        candidatesLoading = ui.candidatesLoading,
                        candidatesError = ui.candidatesError,
                        saving = ui.saving,
                        error = formError,
                        onDismiss = close,
                        onSubmit = { ids, note ->
                            formSent = true
                            onSubmitHelperRequest(task.id, ids, note)
                        },
                    )
                }
                MaintenanceForm.ANSWER_REQUEST -> request?.let {
                    MaintenanceApproveDialog(
                        request = request,
                        task = overview.assignment(request.assignmentId),
                        candidates = ui.candidates,
                        candidatesLoading = ui.candidatesLoading,
                        candidatesError = ui.candidatesError,
                        saving = ui.saving,
                        error = formError,
                        onDismiss = close,
                        onSubmit = { ids ->
                            formSent = true
                            onHandleHelperRequest(request.id, "approve", ids)
                        },
                    )
                }
                MaintenanceForm.ASSIGN -> dueCard?.let {
                    MaintenanceAssignDialog(
                        card = dueCard,
                        congregations = overview.congregations,
                        candidates = ui.candidates,
                        candidatesLoading = ui.candidatesLoading,
                        candidatesError = ui.candidatesError,
                        saving = ui.saving,
                        error = formError,
                        onDismiss = close,
                        onSubmit = { mainId, dueDate, note, congregationId ->
                            formSent = true
                            onCreateAssignment(dueCard.cardId, mainId, dueDate, dueCard.plannedMonth(), note, congregationId)
                        },
                    )
                }
                // Only for the month that was asked about: after a reload the card can wait for another one.
                MaintenanceForm.SKIP -> dueCard?.takeIf { it.plannedMonth() == formMonth }?.let {
                    MaintenanceSkipDialog(
                        card = dueCard,
                        saving = ui.saving,
                        error = formError,
                        onDismiss = close,
                        onConfirm = {
                            formSent = true
                            onSkipMonth(dueCard.cardId, formMonth, overview.cardRevision(dueCard))
                        },
                    )
                }
                // Its question closes at once: after a refusal the page shows what is true now.
                MaintenanceForm.CANCEL -> task?.let {
                    MaintenanceCancelDialog(
                        assignment = task,
                        onDismiss = close,
                        onConfirm = { rowVersion ->
                            close()
                            onCancelAssignment(task.id, rowVersion)
                        },
                    )
                }
                null -> Unit
            }
        }
        // What the dialog was about is gone: it must not come back with a later reload.
        val formGone = when (form) {
            MaintenanceForm.COMPLETE, MaintenanceForm.ASK_HELPERS, MaintenanceForm.CANCEL -> task == null
            MaintenanceForm.ANSWER_REQUEST -> request == null
            MaintenanceForm.ASSIGN -> dueCard == null
            MaintenanceForm.SKIP -> dueCard?.plannedMonth() != formMonth
            null -> false
        }
        LaunchedEffect(formGone) { if (formGone) form = null }
        // The names are read when a dialog opens; once more if Android had closed the app meanwhile.
        val namesMissing = ui.candidates.isEmpty() && !ui.candidatesLoading && ui.candidatesError == null && when (form) {
            MaintenanceForm.ASK_HELPERS -> overview.canPickHelperNames
            MaintenanceForm.ANSWER_REQUEST, MaintenanceForm.ASSIGN -> true
            else -> false
        }
        LaunchedEffect(form) {
            if (namesMissing) onOpenHelperCandidates(formId.takeIf { form == MaintenanceForm.ASK_HELPERS })
        }
    }

    // A card opens at its top, and Back returns to the same place in the list.
    val listState = rememberLazyListState()

    AppPullToRefreshBox(
        isRefreshing = ui.loading,
        onRefresh = { if (!ui.loading) onRefresh() },
        modifier = Modifier.fillMaxSize(),
    ) {
        key(selected?.id) {
            LazyColumn(
                state = if (selected == null) listState else rememberLazyListState(),
                modifier = Modifier.fillMaxSize(),
                contentPadding = PaddingValues(Dimens.screenPadding),
                verticalArrangement = Arrangement.spacedBy(Dimens.itemSpacing),
            ) {
                if (!ui.error.isNullOrBlank()) {
                    item(key = "maint-error") {
                        InfoPanel(
                            title = "Maintenance",
                            message = ui.error,
                            severity = InfoPanelSeverity.Warning,
                            live = true,
                        )
                    }
                }
                if (overview == null) {
                    item(key = "maint-loading") {
                        AppCard {
                            Text(
                                text = if (ui.loading) "Loading maintenance task cards…" else "Pull down to load maintenance task cards.",
                                style = MaterialTheme.typography.bodyLarge,
                            )
                        }
                    }
                    return@LazyColumn
                }

                if (selected != null) {
                    item(key = "maint-detail-back") {
                        OutlinedButton(onClick = { onSelectAssignment(null) }) {
                            Text("Back to list")
                        }
                    }
                    item(key = "maint-detail-header") {
                        AppCard {
                            Column(verticalArrangement = Arrangement.spacedBy(6.dp)) {
                                Text(
                                    text = selected.cardName(),
                                    style = MaterialTheme.typography.titleLarge,
                                    fontWeight = FontWeight.Bold,
                                )
                                if (selected.isHighRisk) {
                                    InfoPanel(
                                        message = "High risk: read all reminders before you start.",
                                        severity = InfoPanelSeverity.Warning,
                                    )
                                }
                                Text(
                                    text = "Status: ${maintenanceStatusLabel(selected.status)} · ${selected.progressTicked}/${selected.progressTotal} items",
                                    style = MaterialTheme.typography.bodyMedium,
                                )
                                val isOtherCong = selected.congregationId != null && selected.congregationId > 0
                                val helpersText = if (isOtherCong) "" else selected.helpers.joinToString(", ") { it.displayName }
                                Text(
                                    text = buildString {
                                        if (isOtherCong) {
                                            append("Assigned to: ${selected.congregationName ?: "Other congregation"} (other congregation)")
                                        } else {
                                            append("Main assignee: ${selected.mainAssigneeName}")
                                            if (helpersText.isNotBlank()) append(" · Team: $helpersText")
                                        }
                                        if (!selected.dueDate.isNullOrBlank()) append(" · Due: ${shortDate(selected.dueDate)}")
                                    },
                                    style = MaterialTheme.typography.bodySmall,
                                )
                                if (selected.instructionsNote.isNotBlank()) {
                                    Text(text = "Note: ${selected.instructionsNote}", style = MaterialTheme.typography.bodyMedium)
                                }
                                FlowRow(
                                    modifier = Modifier.fillMaxWidth(),
                                    horizontalArrangement = Arrangement.spacedBy(8.dp),
                                ) {
                                    Button(
                                        enabled = !pdfBusy,
                                        onClick = { onOpenAssignmentPdf(selected.id, false) },
                                    ) {
                                        Text("Open task card PDF")
                                    }
                                    OutlinedButton(
                                        enabled = !pdfBusy,
                                        onClick = { onOpenAssignmentPdf(selected.id, true) },
                                    ) {
                                        Text("Share PDF")
                                    }
                                    if (selected.hasSourcePdf) {
                                        OutlinedButton(
                                            enabled = !pdfBusy,
                                            onClick = { onOpenCardPdf(selected.cardId) },
                                        ) {
                                            Text("Original PDF")
                                        }
                                    }
                                }
                            }
                        }
                    }
                    // Answered here as well: the message about a request opens the card it is for.
                    items(overview.openRequests.filter { it.assignmentId == selected.id }, key = { "detail-req-${it.id}" }) { req ->
                        MaintenanceRequestCard(
                            request = req,
                            cardName = selected.cardName(),
                            saving = ui.saving,
                            onApprove = { approve(req) },
                            onDecline = { onHandleHelperRequest(req.id, "decline", emptyList()) },
                        )
                    }
                    if (selected.reminders.isNotEmpty()) {
                        item(key = "maint-detail-reminders") {
                            AppCard {
                                Column(verticalArrangement = Arrangement.spacedBy(4.dp)) {
                                    Text("Reminders", style = MaterialTheme.typography.titleMedium, fontWeight = FontWeight.SemiBold)
                                    selected.reminders.forEach { line ->
                                        Text("• $line", style = MaterialTheme.typography.bodyMedium)
                                    }
                                }
                            }
                        }
                    }
                    item(key = "maint-detail-checklist") {
                        val ticksOpen = selected.ticksOpen(overview.isManager)
                        AppCard {
                            Column(verticalArrangement = Arrangement.spacedBy(8.dp)) {
                                Text("Checklist", style = MaterialTheme.typography.titleMedium, fontWeight = FontWeight.SemiBold)
                                if (selected.checklist.isEmpty()) {
                                    Text(
                                        "This card has no checklist.",
                                        style = MaterialTheme.typography.bodyMedium,
                                    )
                                }
                                if (!ticksOpen && selected.status == "completed" && selected.checklist.isNotEmpty()) {
                                    Text(
                                        "This card is completed. Its ticks can no longer be changed here.",
                                        style = MaterialTheme.typography.bodyMedium,
                                    )
                                }
                                selected.checklist.forEach { sec ->
                                    Text(sec.heading, style = MaterialTheme.typography.labelLarge, fontWeight = FontWeight.Bold)
                                    sec.items.forEach { item ->
                                        val cur = selected.checklistState[item.id]?.status.orEmpty()
                                        Column(
                                            modifier = Modifier.fillMaxWidth().padding(vertical = 4.dp),
                                            verticalArrangement = Arrangement.spacedBy(4.dp),
                                        ) {
                                            Text(item.text, style = MaterialTheme.typography.bodyMedium)
                                            if (ticksOpen) {
                                                Row(horizontalArrangement = Arrangement.spacedBy(8.dp)) {
                                                    FilterChip(
                                                        selected = cur == "done",
                                                        onClick = { onToggleChecklist(selected.id, item.id, if (cur == "done") "" else "done") },
                                                        label = { Text(if (cur == "done") "✓ Done" else "Done") },
                                                        modifier = Modifier.semantics { contentDescription = "Done: ${item.text}" },
                                                    )
                                                    FilterChip(
                                                        selected = cur == "na",
                                                        onClick = { onToggleChecklist(selected.id, item.id, if (cur == "na") "" else "na") },
                                                        label = { Text(if (cur == "na") "✓ N/A" else "N/A") },
                                                        modifier = Modifier.semantics { contentDescription = "N/A: ${item.text}" },
                                                    )
                                                }
                                            } else {
                                                Text(
                                                    text = when (cur) {
                                                        "done" -> "Done"
                                                        "na" -> "N/A"
                                                        else -> "Open"
                                                    },
                                                    style = MaterialTheme.typography.bodySmall,
                                                )
                                            }
                                        }
                                    }
                                    sec.notes.forEach { note ->
                                        Text(note, style = MaterialTheme.typography.bodySmall)
                                    }
                                }
                            }
                        }
                    }
                    if (selected.repairNotes.isNotBlank()) {
                        item(key = "maint-detail-notes") {
                            AppCard {
                                Column(verticalArrangement = Arrangement.spacedBy(4.dp)) {
                                    Text("Notes and repairs still needed", style = MaterialTheme.typography.titleMedium, fontWeight = FontWeight.SemiBold)
                                    Text(selected.repairNotes, style = MaterialTheme.typography.bodyMedium)
                                }
                            }
                        }
                    }
                    item(key = "maint-detail-actions") {
                        Column(verticalArrangement = Arrangement.spacedBy(8.dp)) {
                            if (!overview.isManager) {
                                selected.waitingRequests().forEach { Text(it, style = MaterialTheme.typography.bodyMedium) }
                            }
                            if (selected.canRequestHelp) {
                                OutlinedButton(
                                    modifier = Modifier.fillMaxWidth(),
                                    enabled = !ui.saving,
                                    onClick = {
                                        if (overview.canPickHelperNames) onOpenHelperCandidates(selected.id)
                                        open(MaintenanceForm.ASK_HELPERS, selected.id, "")
                                    },
                                ) {
                                    Text("Ask for helpers")
                                }
                            }
                            if (selected.canComplete) {
                                Button(
                                    modifier = Modifier.fillMaxWidth(),
                                    enabled = !ui.saving,
                                    onClick = { open(MaintenanceForm.COMPLETE, selected.id, "") },
                                ) {
                                    Text(selected.completionTitle())
                                }
                            }
                            if (selected.canRecord) {
                                Button(
                                    modifier = Modifier.fillMaxWidth(),
                                    enabled = !ui.saving,
                                    onClick = { onRecordAssignment(selected.id) },
                                ) {
                                    Text("Mark recorded in portal")
                                }
                            }
                            if (selected.canBeCancelled(overview.isManager)) {
                                OutlinedButton(
                                    modifier = Modifier.fillMaxWidth(),
                                    enabled = !ui.saving,
                                    onClick = { open(MaintenanceForm.CANCEL, selected.id, "") },
                                ) {
                                    Text("Cancel assignment")
                                }
                            }
                        }
                    }
                    return@LazyColumn
                }

                if (overview.isManager) {
                    item(key = "maint-tabs") {
                        FlowRow(horizontalArrangement = Arrangement.spacedBy(8.dp)) {
                            FilterChip(
                                selected = !ui.manageShown,
                                onClick = { onShowManage(false) },
                                label = { Text("My tasks (${overview.myAssignments.size})") },
                            )
                            FilterChip(
                                selected = ui.manageShown,
                                onClick = { onShowManage(true) },
                                label = { Text("Manage (${overview.dueCards.size} due)") },
                            )
                        }
                    }
                }

                if (ui.manageShown && overview.isManager) {
                    if (overview.cards.isEmpty()) {
                        item(key = "maint-plan-empty") {
                            InfoPanel(
                                title = "The yearly plan is empty",
                                message = "Your congregation has no task cards yet. Add them in WordPress, on the Maintenance page: “Add a card”, or “Import PDF cards” for cards you have as PDF files.",
                                severity = InfoPanelSeverity.Info,
                            )
                        }
                    } else {
                        item(key = "maint-yearly-pdf") {
                            OutlinedButton(
                                modifier = Modifier.fillMaxWidth(),
                                enabled = !pdfBusy,
                                onClick = onOpenYearlySchedulePdf,
                            ) {
                                Text("Open yearly plan PDF")
                            }
                        }
                    }
                    if (overview.openRequests.isNotEmpty()) {
                        item(key = "maint-reqs-head") {
                            Text("Open helper requests (${overview.openRequests.size})", style = MaterialTheme.typography.titleMedium, fontWeight = FontWeight.SemiBold)
                        }
                        items(overview.openRequests, key = { "req-${it.id}" }) { req ->
                            MaintenanceRequestCard(
                                request = req,
                                cardName = overview.assignment(req.assignmentId)?.cardName(),
                                saving = ui.saving,
                                onApprove = { approve(req) },
                                onDecline = { onHandleHelperRequest(req.id, "decline", emptyList()) },
                            )
                        }
                    }
                    if (overview.cards.isNotEmpty() || overview.dueCards.isNotEmpty()) {
                        dueCards(
                            overview = overview,
                            saving = ui.saving,
                            onAssign = { card ->
                                onOpenHelperCandidates(null)
                                open(MaintenanceForm.ASSIGN, card.cardId, "")
                            },
                            onOpen = onSelectAssignment,
                            onSkip = { card -> open(MaintenanceForm.SKIP, card.cardId, card.plannedMonth()) },
                        )
                    }
                    if (overview.cards.isNotEmpty() || overview.managedAssignments.isNotEmpty()) {
                        item(key = "maint-all-head") {
                            Text("All assignments (${overview.managedAssignments.size})", style = MaterialTheme.typography.titleMedium, fontWeight = FontWeight.SemiBold)
                        }
                    }
                    items(overview.managedAssignments, key = { "m-${it.id}" }) { asg ->
                        MaintenanceAssignmentCard(asg) { onSelectAssignment(asg.id) }
                    }
                } else {
                    if (overview.myAssignments.isEmpty()) {
                        item(key = "maint-mine-empty") {
                            AppCard { Text("You have no task cards right now.") }
                        }
                    } else {
                        items(overview.myAssignments, key = { "mine-${it.id}" }) { asg ->
                            MaintenanceAssignmentCard(asg) { onSelectAssignment(asg.id) }
                        }
                    }
                }
            }
        }
    }
}

/** The cards to give out now: overdue ones first, each with the month it was planned for. */
private fun LazyListScope.dueCards(
    overview: MaintenanceOverview,
    saving: Boolean,
    onAssign: (MaintenanceDueCard) -> Unit,
    onOpen: (assignmentId: String) -> Unit,
    onSkip: (MaintenanceDueCard) -> Unit,
) {
    item(key = "maint-due-head") {
        Text("Due (${overview.dueCards.size})", style = MaterialTheme.typography.titleMedium, fontWeight = FontWeight.SemiBold)
    }
    if (overview.dueCards.isEmpty()) {
        item(key = "maint-due-empty") {
            AppCard { Text("Every planned card is assigned or done.") }
        }
        return
    }
    items(overview.dueCards, key = { "due-${it.cardId}" }) { card ->
        AppCard {
            Column(verticalArrangement = Arrangement.spacedBy(6.dp)) {
                Text(card.cardName(), style = MaterialTheme.typography.bodyLarge, fontWeight = FontWeight.SemiBold)
                StatusBadge(kind = if (card.overdue) StatusKind.NeedsReview else StatusKind.Neutral, label = maintenanceDueText(card))
                Text(
                    "${card.categoryLabel}${if (card.isHighRisk) " · High risk" else ""}",
                    style = MaterialTheme.typography.bodySmall,
                )
                card.whoHasIt()?.let {
                    Text(it, style = MaterialTheme.typography.bodySmall)
                }
                FlowRow(horizontalArrangement = Arrangement.spacedBy(8.dp)) {
                    // A card somebody still has is not given out a second time.
                    if (card.assignmentId == null) {
                        OutlinedButton(
                            modifier = Modifier.buttonFor("Assign", card.cardName()),
                            enabled = !saving,
                            onClick = { onAssign(card) },
                        ) {
                            Text("Assign")
                        }
                    } else if (overview.assignment(card.assignmentId) != null) {
                        OutlinedButton(
                            modifier = Modifier.buttonFor("Open", card.cardName()),
                            onClick = { onOpen(card.assignmentId) },
                        ) {
                            Text("Open")
                        }
                    }
                    if (card.dueMonth != null) {
                        OutlinedButton(
                            modifier = Modifier.buttonFor("Skip this month", "${card.cardName()}, ${maintenanceMonthLabel(card.plannedMonth())}"),
                            enabled = !saving,
                            onClick = { onSkip(card) },
                        ) {
                            Text("Skip this month")
                        }
                    }
                }
            }
        }
    }
}

@Composable
private fun MaintenanceSkipDialog(
    card: MaintenanceDueCard,
    saving: Boolean,
    error: String?,
    onDismiss: () -> Unit,
    onConfirm: () -> Unit,
) {
    val month = maintenanceMonthLabel(card.plannedMonth())
    FormAlertDialog(
        onDismissRequest = onDismiss,
        title = { Text("Skip $month?") },
        text = {
            ScrollingDialogBody(problem = error) {
                Text("“${card.cardName()}” is then not done for $month. It comes back in its next planned month.")
            }
        },
        confirmButton = {
            Button(enabled = !saving, onClick = onConfirm) { Text("Skip this month") }
        },
        dismissButton = { TextButton(onClick = onDismiss) { Text("Cancel") } },
    )
}

/**
 * The version a dialog about [assignment] was opened on, which it sends. A tick moves it on; a
 * completion saved by somebody else does so only once WordPress has refused ([refused]) for it,
 * so theirs is never replaced unseen.
 */
@Composable
private fun shownRowVersion(assignment: MaintenanceAssignment, refused: Boolean = false): Int {
    var rowVersion by rememberSaveable { mutableIntStateOf(assignment.rowVersion) }
    var completion by rememberSaveable { mutableStateOf(assignment.completionShown()) }
    LaunchedEffect(assignment.rowVersion, refused) {
        if (refused || assignment.completionShown() == completion) {
            rowVersion = assignment.rowVersion
            completion = assignment.completionShown()
        }
    }
    return rowVersion
}

@Composable
private fun MaintenanceCancelDialog(
    assignment: MaintenanceAssignment,
    onDismiss: () -> Unit,
    onConfirm: (rowVersion: Int) -> Unit,
) {
    val rowVersion = shownRowVersion(assignment)
    FormAlertDialog(
        onDismissRequest = onDismiss,
        title = { Text("Cancel this task card?") },
        text = { ScrollingDialogBody(problem = null) { Text(assignment.cancelQuestion()) } },
        confirmButton = {
            TextButton(
                onClick = { onConfirm(rowVersion) },
                colors = ButtonDefaults.textButtonColors(contentColor = MaterialTheme.colorScheme.error),
            ) { Text("Cancel assignment") }
        },
        dismissButton = { TextButton(onClick = onDismiss) { Text("Keep it") } },
    )
}

@Composable
private fun MaintenanceAssignmentCard(
    assignment: MaintenanceAssignment,
    onOpen: () -> Unit,
) {
    AppCard {
        Column(verticalArrangement = Arrangement.spacedBy(4.dp)) {
            Text(
                text = assignment.cardName(),
                style = MaterialTheme.typography.titleMedium,
                fontWeight = FontWeight.SemiBold,
            )
            Text(
                text = "${if (assignment.isHighRisk) "High risk · " else ""}${maintenanceStatusLabel(assignment.status)} · ${assignment.progressTicked}/${assignment.progressTotal} items",
                style = MaterialTheme.typography.bodyMedium,
            )
            val isOtherCong = assignment.congregationId != null && assignment.congregationId > 0
            val whoText = if (isOtherCong) {
                "Assigned to: ${assignment.congregationName ?: "Other congregation"} (other congregation)"
            } else {
                "Main assignee: ${assignment.mainAssigneeName}"
            }
            Text(
                text = "$whoText${if (!assignment.dueDate.isNullOrBlank()) " · Due: ${shortDate(assignment.dueDate)}" else ""}",
                style = MaterialTheme.typography.bodySmall,
            )
            OutlinedButton(modifier = Modifier.buttonFor("Open task card", assignment.cardName()), onClick = onOpen) {
                Text("Open task card")
            }
        }
    }
}

@Composable
private fun MaintenanceRequestCard(
    request: MaintenanceHelperRequest,
    cardName: String?,
    saving: Boolean,
    onApprove: () -> Unit,
    onDecline: () -> Unit,
) {
    AppCard {
        Column(verticalArrangement = Arrangement.spacedBy(6.dp)) {
            val what = listOfNotNull(request.requestedByName, cardName).joinToString(" · ")
            Text(what, style = MaterialTheme.typography.titleSmall, fontWeight = FontWeight.SemiBold)
            if (request.requestedPeople.isNotEmpty()) {
                Text("Asked for: ${request.requestedPeople.joinToString(", ") { it.displayName }}", style = MaterialTheme.typography.bodyMedium)
            }
            if (request.note.isNotBlank()) {
                Text(request.note, style = MaterialTheme.typography.bodyMedium)
            }
            FlowRow(horizontalArrangement = Arrangement.spacedBy(8.dp)) {
                Button(modifier = Modifier.buttonFor("Approve & add", what), enabled = !saving, onClick = onApprove) { Text("Approve & add") }
                OutlinedButton(modifier = Modifier.buttonFor("Decline", what), enabled = !saving, onClick = onDecline) { Text("Decline") }
            }
        }
    }
}

/** Typed, but no whole number, such as "1.5" or "90 min". */
private fun isNoWholeNumber(typed: String): Boolean = typed.isNotBlank() && typed.trim().toIntOrNull() == null

private fun wholeNumberHint(typed: String): (@Composable () -> Unit)? =
    if (isNoWholeNumber(typed)) {
        { Text("Enter a whole number, or leave it empty.") }
    } else {
        null
    }

@Composable
private fun MaintenanceCompleteDialog(
    assignment: MaintenanceAssignment,
    isManager: Boolean,
    saving: Boolean,
    error: String?,
    onDismiss: () -> Unit,
    onSubmit: (date: String, minutes: Int?, volunteers: Int?, notes: String, rowVersion: Int) -> Unit,
) {
    val today = remember(assignment.id) { LocalDate.now() }
    var dateText by rememberSaveable { mutableStateOf(assignment.completedDate ?: today.toString()) }
    val date = parseScheduleDateOrNull(dateText) ?: today
    var minutes by rememberSaveable { mutableStateOf(assignment.durationMinutes?.toString().orEmpty()) }
    var volunteers by rememberSaveable { mutableStateOf((assignment.volunteerCount ?: (1 + assignment.helpers.size)).toString()) }
    var notes by rememberSaveable { mutableStateOf(assignment.repairNotes) }
    // What is no whole number is said, and not saved as "not filled in".
    var refusedNumbers by rememberSaveable { mutableIntStateOf(0) }
    val notANumber = listOf(minutes, volunteers).any(::isNoWholeNumber)
    val rowVersion = shownRowVersion(assignment, refused = error != null)
    val openedOn by rememberSaveable { mutableStateOf(assignment.completionShown()) }
    // Somebody else was first: what saving here would replace. With the refusal it stays in view.
    val savedMeanwhile = if (assignment.status == "completed" && assignment.completionShown() != openedOn) {
        "Saved meanwhile: ${assignment.completionText()}"
    } else {
        null
    }

    FormAlertDialog(
        onDismissRequest = onDismiss,
        dismissOnClickOutside = false,
        title = { Text(assignment.completionTitle()) },
        text = {
            ScrollingDialogBody(
                problem = if (refusedNumbers > 0 && notANumber) {
                    "Enter the time and the number of volunteers as whole numbers, or leave them empty."
                } else {
                    error?.let { listOfNotNull(it, savedMeanwhile).joinToString("\n") }
                },
                tries = refusedNumbers,
            ) {
                Text(
                    "The card’s PDF then shows these details and the ticks." +
                        if (isManager || assignment.status == "completed") "" else " After this, the ticks can no longer be changed.",
                    style = MaterialTheme.typography.bodySmall,
                )
                if (error == null && savedMeanwhile != null) {
                    Text(savedMeanwhile, style = MaterialTheme.typography.bodyMedium, fontWeight = FontWeight.SemiBold)
                }
                SecureDatePickerField(
                    label = "Date completed",
                    date = date,
                    earliest = today.minusYears(1),
                    latest = today,
                    enabled = !saving,
                    labelIsHeading = false,
                    onPick = { dateText = it.toString() },
                )
                OutlinedTextField(value = minutes, onValueChange = { minutes = it }, label = { Text("Time needed in minutes (optional)") }, isError = isNoWholeNumber(minutes), supportingText = wholeNumberHint(minutes), singleLine = true, keyboardOptions = KeyboardOptions(keyboardType = KeyboardType.Number))
                OutlinedTextField(value = volunteers, onValueChange = { volunteers = it }, label = { Text("Number of volunteers") }, isError = isNoWholeNumber(volunteers), supportingText = wholeNumberHint(volunteers), singleLine = true, keyboardOptions = KeyboardOptions(keyboardType = KeyboardType.Number))
                OutlinedTextField(value = notes, onValueChange = { notes = it }, label = { Text("Notes and repairs still needed (optional)") }, minLines = 3)
            }
        },
        confirmButton = {
            Button(
                enabled = !saving && assignment.canComplete,
                onClick = {
                    if (notANumber) {
                        refusedNumbers += 1
                    } else {
                        onSubmit(
                            date.toString(),
                            minutes.trim().toIntOrNull(),
                            volunteers.trim().toIntOrNull(),
                            notes.trim(),
                            rowVersion,
                        )
                    }
                },
            ) {
                Text("Save & complete card")
            }
        },
        dismissButton = { TextButton(onClick = onDismiss) { Text("Cancel") } },
    )
}

@Composable
private fun MaintenanceHelperRequestDialog(
    assignment: MaintenanceAssignment,
    canPickNames: Boolean,
    candidates: List<MaintenancePerson>,
    candidatesLoading: Boolean,
    candidatesError: String?,
    saving: Boolean,
    error: String?,
    onDismiss: () -> Unit,
    onSubmit: (requestedIds: List<String>, note: String) -> Unit,
) {
    var note by rememberSaveable { mutableStateOf("") }
    var selectedIds by rememberSaveable(stateSaver = StringSetSaver) { mutableStateOf(emptySet()) }

    FormAlertDialog(
        onDismissRequest = onDismiss,
        dismissOnClickOutside = false,
        title = { Text("Ask for helpers") },
        text = {
            ScrollingDialogBody(problem = error) {
                Text("The Kingdom Hall Contact, the Assistant, the Coordinator or the Secretary answers the request.", style = MaterialTheme.typography.bodySmall)
                if (canPickNames) {
                    Text("Who do you need?", style = MaterialTheme.typography.labelLarge, fontWeight = FontWeight.SemiBold)
                    if (candidatesLoading) {
                        Text("Loading names…", style = MaterialTheme.typography.bodySmall)
                    } else if (!candidatesError.isNullOrBlank()) {
                        Text(candidatesError, style = MaterialTheme.typography.bodySmall)
                    } else {
                        val team = assignment.helpers.map { it.participantId } + assignment.mainAssigneeId
                        HelperPicker(
                            people = candidates.filter { it.participantId !in team },
                            chosen = selectedIds,
                            enabled = !saving,
                            onChange = { selectedIds = it },
                        )
                    }
                }
                OutlinedTextField(
                    value = note,
                    onValueChange = { note = it },
                    label = { Text(if (canPickNames) "Note (optional)" else "Who do you need?") },
                    minLines = 3,
                )
            }
        },
        confirmButton = {
            Button(
                enabled = !saving && ((canPickNames && selectedIds.isNotEmpty()) || note.isNotBlank()),
                onClick = { onSubmit(if (canPickNames) selectedIds.toList() else emptyList(), note.trim()) },
            ) {
                Text("Send helper request")
            }
        },
        dismissButton = { TextButton(onClick = onDismiss) { Text("Cancel") } },
    )
}

/** Names to tick; the whole row is the target and says the name. */
@Composable
private fun HelperPicker(
    people: List<MaintenancePerson>,
    chosen: Set<String>,
    enabled: Boolean,
    onChange: (Set<String>) -> Unit,
) {
    if (people.isEmpty()) Text("There is nobody to choose.", style = MaterialTheme.typography.bodySmall)
    people.forEach { person ->
        CheckboxRow(
            title = person.displayName,
            checked = person.participantId in chosen,
            enabled = enabled,
            onCheckedChange = { ticked -> onChange(if (ticked) chosen + person.participantId else chosen - person.participantId) },
            contentPadding = PaddingValues(vertical = Dimens.spaceSm),
        )
    }
}

/**
 * Who joins the team. The people asked for are ticked; a request with only a note names nobody,
 * so the manager picks somebody here, as WordPress would otherwise approve it and add no one.
 */
@Composable
private fun MaintenanceApproveDialog(
    request: MaintenanceHelperRequest,
    task: MaintenanceAssignment?,
    candidates: List<MaintenancePerson>,
    candidatesLoading: Boolean,
    candidatesError: String?,
    saving: Boolean,
    error: String?,
    onDismiss: () -> Unit,
    onSubmit: (helperIds: List<String>) -> Unit,
) {
    var chosen by rememberSaveable(stateSaver = StringSetSaver) {
        mutableStateOf(request.requestedPeople.map { it.participantId }.toSet())
    }
    // Without the list, the people asked for can still be added.
    val people = request.peopleToOffer(
        candidates = if (candidatesError.isNullOrBlank()) candidates else request.requestedPeople,
        mainAssigneeId = task?.mainAssigneeId,
    )
    val adding = people.map { it.participantId }.filter { it in chosen }

    FormAlertDialog(
        onDismissRequest = onDismiss,
        dismissOnClickOutside = false,
        title = { Text("Helpers to add") },
        text = {
            ScrollingDialogBody(problem = error) {
                Text(
                    listOfNotNull(request.requestedByName, task?.cardName()).joinToString(" · "),
                    style = MaterialTheme.typography.bodyMedium,
                    fontWeight = FontWeight.SemiBold,
                )
                if (request.note.isNotBlank()) Text(request.note, style = MaterialTheme.typography.bodyMedium)
                if (candidatesLoading) {
                    Text("Loading names…", style = MaterialTheme.typography.bodySmall)
                } else {
                    if (!candidatesError.isNullOrBlank()) Text(candidatesError, style = MaterialTheme.typography.bodySmall)
                    HelperPicker(people = people, chosen = chosen, enabled = !saving, onChange = { chosen = it })
                }
            }
        },
        confirmButton = {
            Button(
                enabled = !saving && !candidatesLoading && adding.isNotEmpty(),
                onClick = { onSubmit(adding) },
            ) {
                Text("Approve & add")
            }
        },
        dismissButton = { TextButton(onClick = onDismiss) { Text("Cancel") } },
    )
}

@Composable
private fun MaintenanceAssignDialog(
    card: MaintenanceDueCard,
    congregations: List<MaintenanceCongregation>,
    candidates: List<MaintenancePerson>,
    candidatesLoading: Boolean,
    candidatesError: String?,
    saving: Boolean,
    error: String?,
    onDismiss: () -> Unit,
    onSubmit: (mainId: String, dueDate: String?, note: String, congregationId: Int?) -> Unit,
) {
    var selectedCongregationId by rememberSaveable { mutableStateOf<Int?>(null) }
    var mainId by rememberSaveable { mutableStateOf("") }
    val today = remember { LocalDate.now() }
    var dueDate by rememberSaveable { mutableStateOf<String?>(null) }
    var note by rememberSaveable { mutableStateOf("") }

    FormAlertDialog(
        onDismissRequest = onDismiss,
        dismissOnClickOutside = false,
        title = { Text("Assign: ${card.cardName()}") },
        text = {
            ScrollingDialogBody(problem = error) {
                Text(maintenanceDueText(card), style = MaterialTheme.typography.bodyMedium)
                // Given out by somebody else meanwhile.
                card.whoHasIt()?.let { Text(it, style = MaterialTheme.typography.bodyMedium) }
                if (congregations.isNotEmpty()) {
                    Text("Assign to", style = MaterialTheme.typography.labelLarge, fontWeight = FontWeight.SemiBold)
                    Column(Modifier.selectableGroup()) {
                        SelectableChoiceRow(
                            title = "Our congregation",
                            explanation = null,
                            selected = selectedCongregationId == null,
                            enabled = !saving,
                            onSelect = { selectedCongregationId = null },
                        )
                        congregations.forEach { cong ->
                            SelectableChoiceRow(
                                title = cong.name,
                                explanation = "Other congregation",
                                selected = selectedCongregationId == cong.id,
                                enabled = !saving,
                                onSelect = { selectedCongregationId = cong.id },
                            )
                        }
                    }
                }
                if (selectedCongregationId == null) {
                    Text("Main assignee", style = MaterialTheme.typography.labelLarge, fontWeight = FontWeight.SemiBold)
                    if (candidatesLoading) {
                        Text("Loading names…", style = MaterialTheme.typography.bodySmall)
                    } else if (!candidatesError.isNullOrBlank()) {
                        Text(candidatesError, style = MaterialTheme.typography.bodySmall)
                    } else {
                        Column(Modifier.selectableGroup()) {
                            candidates.forEach { person ->
                                SelectableChoiceRow(
                                    title = person.displayName,
                                    explanation = null,
                                    selected = mainId == person.participantId,
                                    enabled = !saving,
                                    onSelect = { mainId = person.participantId },
                                )
                            }
                        }
                    }
                }
                SecureDatePickerField(
                    label = "Due date (optional)",
                    date = dueDate?.let(::parseScheduleDateOrNull),
                    earliest = today,
                    latest = today.plusYears(1),
                    enabled = !saving,
                    initial = today,
                    labelIsHeading = false,
                    onClear = { dueDate = null },
                    onPick = { dueDate = it.toString() },
                )
                OutlinedTextField(value = note, onValueChange = { note = it }, label = { Text("Note (optional)") }, minLines = 2)
            }
        },
        confirmButton = {
            Button(
                enabled = !saving && card.assignmentId == null && (selectedCongregationId != null || mainId.isNotBlank()),
                onClick = {
                    val congId = selectedCongregationId
                    onSubmit(if (congId != null) "" else mainId, dueDate, note.trim(), congId)
                },
            ) {
                Text("Assign")
            }
        },
        dismissButton = { TextButton(onClick = onDismiss) { Text("Cancel") } },
    )
}

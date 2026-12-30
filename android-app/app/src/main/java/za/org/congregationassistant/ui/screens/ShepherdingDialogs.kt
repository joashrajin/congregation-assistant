package za.org.congregationassistant.ui.screens

import androidx.compose.foundation.layout.Column
import androidx.compose.foundation.layout.PaddingValues
import androidx.compose.foundation.layout.fillMaxWidth
import androidx.compose.foundation.layout.padding
import androidx.compose.material3.AlertDialog
import androidx.compose.material3.ButtonDefaults
import androidx.compose.material3.MaterialTheme
import androidx.compose.material3.OutlinedTextField
import androidx.compose.material3.Text
import androidx.compose.material3.TextButton
import androidx.compose.runtime.Composable
import androidx.compose.runtime.getValue
import androidx.compose.runtime.key
import androidx.compose.runtime.mutableStateOf
import androidx.compose.runtime.remember
import androidx.compose.runtime.saveable.listSaver
import androidx.compose.runtime.saveable.rememberSaveable
import androidx.compose.runtime.setValue
import androidx.compose.ui.Modifier
import androidx.compose.ui.platform.testTag
import za.org.congregationassistant.data.Appointment
import za.org.congregationassistant.data.MAX_SHEPHERDING_VISITORS
import za.org.congregationassistant.data.ShepherdingBundle
import za.org.congregationassistant.data.ShepherdingCall
import za.org.congregationassistant.data.ShepherdingCallSave
import za.org.congregationassistant.data.ShepherdingStatus
import za.org.congregationassistant.ui.ShepherdingDialog
import za.org.congregationassistant.ui.ShepherdingUiState
import za.org.congregationassistant.ui.call
import za.org.congregationassistant.ui.components.CheckboxRow
import za.org.congregationassistant.ui.components.ChoiceSwitcher
import za.org.congregationassistant.ui.components.SectionHeading
import za.org.congregationassistant.ui.theme.Dimens

internal const val SHEPHERDING_EDIT_DIALOG_TAG = "shepherding-edit-dialog"
internal const val SHEPHERDING_DELETE_DIALOG_TAG = "shepherding-delete-dialog"

/** Visitors listed before a search box is offered above them. */
private const val VISITOR_SEARCH_FROM = 8

/**
 * The open Shepherding dialog, hosted by the app rather than the screen, so a refresh that
 * no longer has its call closes it ([ShepherdingUiState.dialog]).
 */
@Composable
internal fun ShepherdingDialogs(
    state: ShepherdingUiState,
    onDismiss: () -> Unit,
    onSave: (ShepherdingDialog, ShepherdingCallSave) -> Unit,
    onDelete: (ShepherdingDialog.ConfirmDelete) -> Unit,
    onSkip: (ShepherdingDialog.ConfirmSkip) -> Unit = {},
) {
    val bundle = state.bundle ?: return
    when (val dialog = state.dialog) {
        null -> Unit
        ShepherdingDialog.Add, is ShepherdingDialog.AddFor -> ShepherdingCallDialog(
            call = null,
            publisherId = (dialog as? ShepherdingDialog.AddFor)?.publisherId,
            bundle = bundle,
            saving = state.saving,
            error = state.dialogError,
            onDismiss = onDismiss,
            onSave = { save -> onSave(dialog, save) },
        )
        is ShepherdingDialog.Edit -> bundle.call(dialog.callId)?.let { call ->
            ShepherdingCallDialog(
                call = call,
                bundle = bundle,
                saving = state.saving,
                error = state.dialogError,
                onDismiss = onDismiss,
                onSave = { save -> onSave(dialog, save) },
            )
        }
        is ShepherdingDialog.ConfirmDelete -> bundle.call(dialog.callId)?.let { call ->
            AlertDialog(
                onDismissRequest = { if (!state.saving) onDismiss() },
                modifier = Modifier.testTag(SHEPHERDING_DELETE_DIALOG_TAG),
                properties = secureDialogProperties(),
                title = {
                    SecureDialogWindow()
                    Text("Delete this shepherding call?")
                },
                text = {
                    ScrollingDialogBody(problem = state.dialogError, problemTitle = "Not deleted") {
                        Text(shepherdingDateLabel(call.visitDate), style = MaterialTheme.typography.bodyMedium)
                        Text("Visit to ${call.householdName}", style = MaterialTheme.typography.titleSmall)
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
        is ShepherdingDialog.ConfirmSkip -> AlertDialog(
            onDismissRequest = { if (!state.saving) onDismiss() },
            properties = secureDialogProperties(),
            title = {
                SecureDialogWindow()
                Text(skipQuestionTitle(dialog))
            },
            text = {
                ScrollingDialogBody(problem = state.dialogError, problemTitle = "Not skipped") {
                    Text(skipQuestionText(dialog), style = MaterialTheme.typography.bodyMedium)
                }
            },
            confirmButton = {
                TextButton(onClick = { onSkip(dialog) }, enabled = !state.saving) {
                    Text(if (state.saving) "Saving…" else skipLabel(dialog.months))
                }
            },
            dismissButton = { TextButton(onClick = onDismiss, enabled = !state.saving) { Text("Cancel") } },
        )
    }
}

private fun ShepherdingDraft.savedValues(): List<Any> = listOf(
    dateTbd,
    visitDate.orEmpty(),
    ArrayList(householdIds),
    status.wire,
    ArrayList(visitorIds),
    notes,
)

/** How many values [savedValues] keeps. */
private const val SHEPHERDING_DRAFT_SAVED_VALUES = 6

private fun shepherdingDraftFrom(values: List<Any?>): ShepherdingDraft = ShepherdingDraft(
    dateTbd = values[0] as Boolean,
    visitDate = (values[1] as String).ifEmpty { null },
    householdIds = (values[2] as List<*>).filterIsInstance<String>(),
    status = ShepherdingStatus.fromWire(values[3] as String) ?: ShepherdingStatus.PLANNED,
    visitorIds = (values[4] as List<*>).filterIsInstance<String>(),
    notes = values[5] as String,
)

/** Keeps what was typed when the phone turns or Android recreates the screen. */
private val ShepherdingDraftSaver = listSaver<ShepherdingDraft, Any>(
    save = { it.savedValues() },
    restore = { shepherdingDraftFrom(it) },
)

/** Keeps what the editor started from when the phone turns or Android recreates the screen. */
private val ShepherdingEditBaseSaver = listSaver<ShepherdingEditBase, Any>(
    save = { it.draft.savedValues() + it.rowVersion },
    restore = {
        ShepherdingEditBase(
            draft = shepherdingDraftFrom(it.take(SHEPHERDING_DRAFT_SAVED_VALUES)),
            rowVersion = it[SHEPHERDING_DRAFT_SAVED_VALUES] as Int,
        )
    },
)

/**
 * Add a shepherding call ([call] null) or change one: the date, whom it visits, who goes
 * (two elders or ministerial servants, at least one an elder), its status and notes.
 *
 * An editor of a stored call keeps what it opened with. When a refresh brings a newer version
 * (someone else changed the call meanwhile), what the person typed stays, the rest is brought
 * up to date, and the person is told before saving.
 */
@Composable
private fun ShepherdingCallDialog(
    call: ShepherdingCall?,
    bundle: ShepherdingBundle,
    saving: Boolean,
    error: String?,
    onDismiss: () -> Unit,
    onSave: (ShepherdingCallSave) -> Unit,
    /** Whom a new call is for, when it is started from the last visits. */
    publisherId: String? = null,
) {
    val stored = call?.editBase()
    val appointments = remember(bundle, call) { visitorAppointments(bundle, call) }
    val window = remember(bundle.today, bundle.from, bundle.to) { shepherdingDateWindow(bundle) }
    RebasingFormEditDialog(
        title = if (call == null) "Add a shepherding call" else "Shepherding call",
        dialogKey = call?.id ?: "new${publisherId.orEmpty()}",
        stored = stored,
        initialBase = stored ?: ShepherdingEditBase(newShepherdingDraft(publisherId), rowVersion = 0),
        baseSaver = ShepherdingEditBaseSaver,
        draftSaver = ShepherdingDraftSaver,
        draftOf = ShepherdingEditBase::draft,
        sameAs = ShepherdingDraft::sameAs,
        rebasedOnto = ShepherdingDraft::rebasedOnto,
        saving = saving,
        error = error,
        confirmLabel = if (call == null) "Add" else "Save",
        onDismiss = onDismiss,
        onSave = { draft, opened -> draft.save(call, appointments, opened, window).fold({ save -> null.also { if (save == null) onDismiss() else onSave(save) } }, Throwable::message) },
        modifier = Modifier.testTag(SHEPHERDING_EDIT_DIALOG_TAG),
    ) { draft, opened, onDraftChange ->
        CheckboxRow(
            title = "Date TBD (set a date later)",
            checked = draft.dateTbd,
            enabled = !saving,
            onCheckedChange = { tbd ->
                onDraftChange(draft.withDateTbd(tbd, stored = opened.draft.takeIf { call != null }, today = bundle.today))
            },
            contentPadding = PaddingValues(vertical = Dimens.spaceXs),
        )
        if (!draft.dateTbd) {
            MeetingDateField(
                label = "Date of the visit",
                date = draft.visitDate?.let(::parseScheduleDateOrNull),
                // As far back and ahead as WordPress takes a visit date, so no call is saved out of reach.
                earliest = window.start,
                latest = window.endInclusive,
                enabled = !saving,
                initial = parseScheduleDateOrNull(bundle.today),
            ) { onDraftChange(draft.copy(visitDate = it.toString())) }
        }
        HouseholdChoices(
            bundle = bundle,
            call = call,
            chosen = draft.householdIds,
            enabled = !saving,
        ) { onDraftChange(draft.copy(householdIds = it)) }
        VisitorChoices(
            bundle = bundle,
            call = call,
            chosen = draft.visitorIds,
            appointments = appointments,
            enabled = !saving,
        ) { onDraftChange(draft.copy(visitorIds = it)) }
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
            supportingText = { Text("Only those who arrange shepherding calls see them.") },
            minLines = 3,
            enabled = !saving,
            modifier = Modifier.fillMaxWidth(),
        )
    }
}

/**
 * Whom the call visits: surname-sorted publishers and family groups with multi-select
 * checkboxes, preserving any stored member no longer listed under the call's stored name.
 */
@Composable
private fun HouseholdChoices(
    bundle: ShepherdingBundle,
    call: ShepherdingCall?,
    chosen: List<String>,
    enabled: Boolean,
    onChange: (List<String>) -> Unit,
) {
    var query by rememberSaveable { mutableStateOf("") }
    val chosenSet = remember(chosen) { chosen.toSet() }
    val allSections = remember(bundle.households, call) { groupShepherdingHouseholds(bundle.households, call) }
    val matching = remember(allSections, query, chosenSet) {
        filterHouseholdSections(allSections, query, chosenSet)
    }
    val shown = remember(allSections, query, chosenSet) {
        visibleHouseholdSections(allSections, query, chosenSet)
    }

    SectionHeading("Publishers / families visited")
    Text(
        "Sorted by surname. Select one or more publishers, or tick a family group.",
        style = MaterialTheme.typography.bodyMedium,
        color = MaterialTheme.colorScheme.onSurfaceVariant,
    )
    OutlinedTextField(
        value = query,
        onValueChange = { query = it.take(80) },
        label = { Text("Search by name or family") },
        singleLine = true,
        enabled = enabled,
        modifier = Modifier.fillMaxWidth(),
    )
    Column(modifier = Modifier.fillMaxWidth()) {
        shown.forEach { section ->
            when (section) {
                is ShepherdingHouseholdSection.Single -> {
                    val entry = section.entry
                    key(entry.id) {
                        val suffix = entry.groupName?.let { " · $it" }.orEmpty()
                        val note = if (entry.storedOnly) " · Not eligible now" else ""
                        CheckboxRow(
                            title = "${entry.displayName}$suffix$note",
                            checked = entry.id in chosenSet,
                            enabled = enabled,
                            onCheckedChange = { tick ->
                                onChange(if (tick) (chosen + entry.id).distinct() else chosen - entry.id)
                            },
                            contentPadding = PaddingValues(vertical = Dimens.spaceXs),
                        )
                    }
                }
                is ShepherdingHouseholdSection.FamilyGroup -> {
                    key(section.key) {
                        val memberIds = section.members.map { it.id }
                        val tickedCount = memberIds.count { it in chosenSet }
                        val allTicked = tickedCount == memberIds.size
                        val countLabel = if (tickedCount in 1 until memberIds.size) {
                            "$tickedCount/${memberIds.size}"
                        } else {
                            "${memberIds.size}"
                        }
                        CheckboxRow(
                            title = "${section.label} ($countLabel)",
                            checked = allTicked,
                            enabled = enabled,
                            onCheckedChange = { tick ->
                                onChange(
                                    if (tick) {
                                        (chosen + memberIds).distinct()
                                    } else {
                                        chosen.filterNot { it in memberIds }
                                    },
                                )
                            },
                            contentPadding = PaddingValues(vertical = Dimens.spaceXs),
                        )
                        section.members.forEach { member ->
                            key("${section.key}:${member.id}") {
                                val suffix = member.groupName?.let { " · $it" }.orEmpty()
                                CheckboxRow(
                                    title = "${member.displayName}$suffix",
                                    checked = member.id in chosenSet,
                                    enabled = enabled,
                                    onCheckedChange = { tick ->
                                        onChange(if (tick) (chosen + member.id).distinct() else chosen - member.id)
                                    },
                                    modifier = Modifier.padding(start = Dimens.spaceLg),
                                    contentPadding = PaddingValues(vertical = Dimens.spaceXs),
                                )
                            }
                        }
                    }
                }
            }
        }
        when {
            matching.isEmpty() -> Text("No one matches.", style = MaterialTheme.typography.bodyLarge)
            query.isBlank() && matching.size > shown.size ->
                Text("Type a name or family to see others.", style = MaterialTheme.typography.bodyMedium)
        }
    }
}

/** "Alan Elder · Elder", or with "Not eligible now" for someone the call has who can't be chosen now. */
private fun visitorTitle(name: String, appointment: Appointment?, eligible: Boolean): String =
    listOfNotNull(name, appointment?.label, "Not eligible now".takeUnless { eligible }).joinToString(" · ")

/** Who goes: a box for each elder and ministerial servant, two ticked, searchable when there are many. */
@Composable
private fun VisitorChoices(
    bundle: ShepherdingBundle,
    call: ShepherdingCall?,
    chosen: List<String>,
    appointments: Map<String, Appointment?>,
    enabled: Boolean,
    onChange: (List<String>) -> Unit,
) {
    var query by rememberSaveable { mutableStateOf("") }
    SectionHeading("Who goes")
    Text(
        "Choose $MAX_SHEPHERDING_VISITORS elders or ministerial servants. At least one must be an elder.",
        style = MaterialTheme.typography.bodyMedium,
        color = MaterialTheme.colorScheme.onSurfaceVariant,
    )
    // Someone the call has who is no longer listed stays, ticked, under the name the call has.
    val stored = call?.visitors.orEmpty().filter { visitor -> bundle.visitors.none { it.id == visitor.participantId } }
    val rows = stored.map { it.participantId to visitorTitle(it.name, it.appointment, eligible = false) } +
        bundle.visitors.map { it.id to visitorTitle(it.displayName, it.appointment, eligible = true) }
    if (rows.size > VISITOR_SEARCH_FROM) {
        OutlinedTextField(
            value = query,
            onValueChange = { query = it.take(80) },
            label = { Text("Search by name") },
            singleLine = true,
            enabled = enabled,
            modifier = Modifier.fillMaxWidth(),
        )
    }
    val words = searchWords(query)
    val shown = rows.filter { (id, title) -> id in chosen || words.all { title.lowercase().contains(it) } }
    Column(modifier = Modifier.fillMaxWidth()) {
        shown.forEach { (id, title) ->
            key(id) {
                val ticked = id in chosen
                CheckboxRow(
                    title = title,
                    checked = ticked,
                    // Six is the most; one more can be ticked once another is cleared.
                    enabled = enabled && (ticked || chosen.size < MAX_SHEPHERDING_VISITORS),
                    onCheckedChange = { tick -> onChange(if (tick) chosen + id else chosen - id) },
                    contentPadding = PaddingValues(vertical = Dimens.spaceXs),
                )
            }
        }
        if (shown.isEmpty()) Text("No one matches.", style = MaterialTheme.typography.bodyLarge)
    }
    if (chosen.isNotEmpty() && chosen.none { appointments[it] == Appointment.ELDER }) {
        Text(
            "None of those ticked is an elder.",
            style = MaterialTheme.typography.bodyMedium,
            color = MaterialTheme.colorScheme.error,
        )
    }
}

package za.org.congregationassistant.ui.screens

import androidx.compose.foundation.layout.Column
import androidx.compose.foundation.layout.fillMaxWidth
import androidx.compose.foundation.selection.selectableGroup
import androidx.compose.foundation.text.KeyboardOptions
import androidx.compose.material3.AlertDialog
import androidx.compose.material3.ButtonDefaults
import androidx.compose.material3.MaterialTheme
import androidx.compose.material3.OutlinedTextField
import androidx.compose.material3.Text
import androidx.compose.material3.TextButton
import androidx.compose.runtime.Composable
import androidx.compose.runtime.derivedStateOf
import androidx.compose.runtime.getValue
import androidx.compose.runtime.key
import androidx.compose.runtime.mutableIntStateOf
import androidx.compose.runtime.mutableStateOf
import androidx.compose.runtime.remember
import androidx.compose.runtime.saveable.rememberSaveable
import androidx.compose.runtime.setValue
import androidx.compose.ui.Modifier
import androidx.compose.ui.platform.testTag
import androidx.compose.ui.text.input.KeyboardType
import java.time.LocalDate
import za.org.congregationassistant.data.MAX_SPECIAL_EVENT_CIRCUIT_OVERSEER_CHARS
import za.org.congregationassistant.data.MAX_SPECIAL_EVENT_CLOSING_SONG
import za.org.congregationassistant.data.MAX_SPECIAL_EVENT_LABEL_CHARS
import za.org.congregationassistant.data.MAX_SPECIAL_EVENT_NOTES_CHARS
import za.org.congregationassistant.data.MAX_SPECIAL_EVENT_SERVICE_TALK_CHARS
import za.org.congregationassistant.data.PublicSpecialEvent
import za.org.congregationassistant.data.SpecialEvent
import za.org.congregationassistant.data.SpecialEventSave
import za.org.congregationassistant.data.SpecialEventType
import za.org.congregationassistant.data.SpecialEventWeekend
import za.org.congregationassistant.data.SpecialEventsBundle
import za.org.congregationassistant.ui.SpecialEventDialog
import za.org.congregationassistant.ui.SpecialEventsUiState
import za.org.congregationassistant.ui.components.SectionHeading
import za.org.congregationassistant.ui.components.SelectableChoiceRow
import za.org.congregationassistant.ui.components.ToggleRow
import za.org.congregationassistant.ui.event

internal const val SPECIAL_EVENT_EDIT_DIALOG_TAG = "special-event-edit-dialog"
internal const val SPECIAL_EVENT_DELETE_DIALOG_TAG = "special-event-delete-dialog"

/** Titles go to every connected publisher's Overview and Schedule. */
internal const val SPECIAL_EVENT_TITLE_HINT = "Shown to all publishers on Overview and Schedule."

/** Notes stay with those who manage the meeting programme; publishers never see them. */
internal const val SPECIAL_EVENT_NOTES_HINT = "Never shown to publishers."

/** A new circuit visit without a name takes the one saved in WordPress, as WordPress does. */
internal const val SPECIAL_EVENT_CIRCUIT_OVERSEER_ADD_HINT = "Leave blank to use the name saved in WordPress."

internal const val SPECIAL_EVENT_CANCELS_HEADING = "Which meetings does this event cancel?"

internal const val SPECIAL_EVENT_CANCELS_HINT =
    "A cancelled meeting is left out of schedules, support duties, reminders and attendance. The other one goes on as usual."

/** "Cancels both meetings", or null for an event that cancels none or, from an older plugin, does not say. */
internal fun specialEventCancelsText(event: SpecialEvent): String? = cancelsText(event.cancelsMidweek, event.cancelsWeekend)

internal fun specialEventCancelsText(event: PublicSpecialEvent): String? = cancelsText(event.cancelsMidweek, event.cancelsWeekend)

private fun cancelsText(midweek: Boolean?, weekend: Boolean?): String? = when {
    midweek == true && weekend == true -> "Cancels both meetings"
    midweek == true -> "Cancels the midweek meeting"
    weekend == true -> "Cancels the weekend meeting"
    else -> null
}

@Composable
internal fun SpecialEventsDialogs(
    state: SpecialEventsUiState,
    onDismiss: () -> Unit,
    onSave: (SpecialEventDialog, SpecialEventSave) -> Unit,
    onDelete: (SpecialEventDialog.ConfirmDelete) -> Unit,
) {
    val bundle = state.bundle ?: return
    when (val dialog = state.dialog) {
        null -> Unit
        SpecialEventDialog.Add -> SpecialEventEditDialog(
            event = null,
            bundle = bundle,
            saving = state.saving,
            error = state.dialogError,
            onDismiss = onDismiss,
            onSave = { save -> onSave(dialog, save) },
        )
        is SpecialEventDialog.Edit -> bundle.event(dialog.eventId)?.let { event ->
            SpecialEventEditDialog(
                event = event,
                bundle = bundle,
                saving = state.saving,
                error = state.dialogError,
                onDismiss = onDismiss,
                onSave = { save -> onSave(dialog, save) },
            )
        }
        is SpecialEventDialog.ConfirmDelete -> bundle.event(dialog.eventId)?.let { event ->
            AlertDialog(
                onDismissRequest = { if (!state.saving) onDismiss() },
                modifier = Modifier.testTag(SPECIAL_EVENT_DELETE_DIALOG_TAG),
                properties = secureDialogProperties(),
                title = {
                    SecureDialogWindow()
                    Text("Delete this special event?")
                },
                text = {
                    Text(
                        "Delete ${event.label} (${formatGroupVisitDateRange(event.startDate, event.endDate)})?",
                    )
                },
                confirmButton = {
                    TextButton(
                        enabled = !state.saving,
                        colors = ButtonDefaults.textButtonColors(contentColor = MaterialTheme.colorScheme.error),
                        onClick = { onDelete(dialog) },
                    ) {
                        Text("Delete event")
                    }
                },
                dismissButton = {
                    TextButton(enabled = !state.saving, onClick = onDismiss) {
                        Text("Cancel")
                    }
                },
            )
        }
    }
}

internal const val SPECIAL_EVENT_WEEKEND_HINT = "Until a title is entered, everybody sees “Title to be announced”."

/** What is wrong with the weekend programme of a circuit visit, with the song as it was typed; null when nothing is. */
internal fun specialEventWeekendProblem(weekend: SpecialEventWeekend, typedSong: String): String? {
    fun tooLong(title: String?) = title != null && title.codePointCount(0, title.length) > MAX_SPECIAL_EVENT_SERVICE_TALK_CHARS
    return when {
        tooLong(weekend.publicTalkTitle) -> "Public talk title must be $MAX_SPECIAL_EVENT_SERVICE_TALK_CHARS characters or less."
        tooLong(weekend.concludingTalkTitle) -> "Concluding talk title must be $MAX_SPECIAL_EVENT_SERVICE_TALK_CHARS characters or less."
        typedSong.isNotBlank() && weekend.closingSongNumber !in 1..MAX_SPECIAL_EVENT_CLOSING_SONG ->
            "Weekend closing song number must be between 1 and $MAX_SPECIAL_EVENT_CLOSING_SONG."
        else -> null
    }
}

@Composable
private fun SpecialEventEditDialog(
    event: SpecialEvent?,
    bundle: SpecialEventsBundle,
    saving: Boolean,
    error: String?,
    onDismiss: () -> Unit,
    onSave: (SpecialEventSave) -> Unit,
) {
    val dialogKey = event?.id ?: "new-special-event"
    // The version it was opened with, held while it is open so a reload resets nothing. Not saved:
    // after a restart it is read afresh.
    val openedVersion = remember(dialogKey) { event?.updatedAt }
    // What is typed is only found again for the same event: FieldServiceMeetingDialogs.kt says why.
    // WordPress takes no version with this save, so also only for the event as it was then: over a
    // newer one it would undo somebody else's change without a word.
    key(dialogKey, openedVersion) {
        val initialType = event?.type ?: SpecialEventType.ASSEMBLY
        val initialLabel = event?.label ?: SpecialEventType.ASSEMBLY.defaultLabel
        val initialStartDate = event?.startDate ?: bundle.today
        val initialEndDate = event?.endDate ?: bundle.today
        val initialNotes = event?.notes.orEmpty()
        val initialCircuitOverseer = event?.circuitOverseerName.orEmpty()
        val initialServiceTalk = event?.serviceTalkTitle.orEmpty()
        val initialClosingSong = event?.closingSongNumber?.toString().orEmpty()
        val initialPublicTalk = event?.publicTalkTitle.orEmpty()
        val initialConcludingTalk = event?.concludingTalkTitle.orEmpty()
        val initialWeekendSong = event?.weekendClosingSongNumber?.toString().orEmpty()
        // Null from an older plugin, which goes by the event's type and refuses a choice.
        val cancellingTypes = bundle.cancellingTypes
        val initialCancelsMidweek =
            if (event != null) event.cancelsMidweek == true else SpecialEventType.ASSEMBLY in cancellingTypes.orEmpty()
        val initialCancelsWeekend =
            if (event != null) event.cancelsWeekend == true else SpecialEventType.ASSEMBLY in cancellingTypes.orEmpty()

        var type by rememberSaveable(dialogKey) { mutableStateOf(initialType) }
        var label by rememberSaveable(dialogKey) { mutableStateOf(initialLabel) }
        var labelEdited by rememberSaveable(dialogKey) { mutableStateOf(event != null) }
        var startDate by rememberSaveable(dialogKey) { mutableStateOf(initialStartDate) }
        var endDate by rememberSaveable(dialogKey) { mutableStateOf(initialEndDate) }
        var endEdited by rememberSaveable(dialogKey) { mutableStateOf(event != null) }
        var notes by rememberSaveable(dialogKey) { mutableStateOf(initialNotes) }
        var circuitOverseer by rememberSaveable(dialogKey) { mutableStateOf(initialCircuitOverseer) }
        var serviceTalk by rememberSaveable(dialogKey) { mutableStateOf(initialServiceTalk) }
        var closingSong by rememberSaveable(dialogKey) { mutableStateOf(initialClosingSong) }
        var publicTalk by rememberSaveable(dialogKey) { mutableStateOf(initialPublicTalk) }
        var concludingTalk by rememberSaveable(dialogKey) { mutableStateOf(initialConcludingTalk) }
        var weekendSong by rememberSaveable(dialogKey) { mutableStateOf(initialWeekendSong) }
        var cancelsMidweek by rememberSaveable(dialogKey) { mutableStateOf(initialCancelsMidweek) }
        var cancelsWeekend by rememberSaveable(dialogKey) { mutableStateOf(initialCancelsWeekend) }
        // Read here, the fields themselves would rebuild the dialog's window on every key;
        // this changes only when the first change is made or undone.
        val unchanged by remember(dialogKey, openedVersion) {
            derivedStateOf {
                type == initialType &&
                    label == initialLabel &&
                    startDate == initialStartDate &&
                    endDate == initialEndDate &&
                    notes == initialNotes &&
                    circuitOverseer == initialCircuitOverseer &&
                    serviceTalk == initialServiceTalk &&
                    closingSong == initialClosingSong &&
                    publicTalk == initialPublicTalk &&
                    concludingTalk == initialConcludingTalk &&
                    weekendSong == initialWeekendSong &&
                    cancelsMidweek == initialCancelsMidweek &&
                    cancelsWeekend == initialCancelsWeekend
            }
        }
        var problem by rememberSaveable(dialogKey) { mutableStateOf<String?>(null) }
        var failedTries by remember { mutableIntStateOf(0) }

        val todayDate = parseScheduleDateOrNull(bundle.today) ?: LocalDate.now()
        val earliestDate = remember(todayDate) { todayDate.minusYears(2) }
        val latestDate = remember(todayDate) { todayDate.plusYears(3) }

        FormAlertDialog(
            onDismissRequest = { if (!saving) onDismiss() },
            modifier = Modifier.testTag(SPECIAL_EVENT_EDIT_DIALOG_TAG),
            // Once something is changed, a tap just outside the dialog doesn't throw it away.
            dismissOnClickOutside = unchanged,
            title = { Text(if (event == null) "Add special event" else "Edit special event") },
            text = {
                ScrollingDialogBody(
                    problem = problem ?: error,
                    problemTitle = "Not saved",
                    tries = failedTries,
                ) {
                    SectionHeading("Event type")
                    Column(modifier = Modifier.selectableGroup()) {
                        SpecialEventType.entries.forEach { option ->
                            SelectableChoiceRow(
                                title = option.defaultLabel,
                                explanation = null,
                                selected = type == option,
                                enabled = !saving,
                                onSelect = {
                                    if (type != option) {
                                        // Another type starts from what that type usually cancels.
                                        cancelsMidweek = option in cancellingTypes.orEmpty()
                                        cancelsWeekend = cancelsMidweek
                                    }
                                    type = option
                                    if (event == null && !labelEdited) {
                                        label = option.defaultLabel
                                    }
                                },
                            )
                        }
                    }
                    OutlinedTextField(
                        value = label,
                        onValueChange = {
                            label = it
                            labelEdited = it.isNotBlank()
                        },
                        label = { Text("Title") },
                        supportingText = { Text(SPECIAL_EVENT_TITLE_HINT) },
                        singleLine = true,
                        enabled = !saving,
                        modifier = Modifier.fillMaxWidth(),
                    )
                    MeetingDateField(
                        label = "Start date",
                        date = parseScheduleDateOrNull(startDate),
                        earliest = earliestDate,
                        latest = latestDate,
                        enabled = !saving,
                        initial = parseScheduleDateOrNull(startDate) ?: todayDate,
                    ) { picked ->
                        val prevStart = startDate
                        startDate = picked.toString()
                        if (!endEdited || endDate == prevStart || endDate < startDate) {
                            endDate = startDate
                        }
                    }
                    MeetingDateField(
                        label = "End date",
                        date = parseScheduleDateOrNull(endDate),
                        earliest = parseScheduleDateOrNull(startDate) ?: earliestDate,
                        latest = latestDate,
                        enabled = !saving,
                        initial = parseScheduleDateOrNull(endDate) ?: parseScheduleDateOrNull(startDate) ?: todayDate,
                    ) { picked ->
                        endDate = picked.toString()
                        endEdited = true
                    }
                    if (cancellingTypes != null && type != SpecialEventType.CIRCUIT_VISIT) {
                        SectionHeading(SPECIAL_EVENT_CANCELS_HEADING)
                        ToggleRow(
                            title = "Midweek meeting",
                            explanation = null,
                            checked = cancelsMidweek,
                            enabled = !saving,
                            onCheckedChange = { cancelsMidweek = it },
                        )
                        ToggleRow(
                            title = "Weekend meeting",
                            explanation = null,
                            checked = cancelsWeekend,
                            enabled = !saving,
                            onCheckedChange = { cancelsWeekend = it },
                        )
                        Text(
                            SPECIAL_EVENT_CANCELS_HINT,
                            style = MaterialTheme.typography.bodySmall,
                            color = MaterialTheme.colorScheme.onSurfaceVariant,
                        )
                    }
                    OutlinedTextField(
                        value = notes,
                        onValueChange = { notes = it },
                        label = { Text("Notes (optional)") },
                        supportingText = { Text(SPECIAL_EVENT_NOTES_HINT) },
                        minLines = 3,
                        enabled = !saving,
                        modifier = Modifier.fillMaxWidth(),
                    )
                    if (type == SpecialEventType.CIRCUIT_VISIT) {
                        SectionHeading("Circuit-visit meeting program")
                        OutlinedTextField(
                            value = circuitOverseer,
                            onValueChange = { circuitOverseer = it },
                            label = { Text("Circuit overseer") },
                            supportingText = if (event == null) {
                                { Text(SPECIAL_EVENT_CIRCUIT_OVERSEER_ADD_HINT) }
                            } else {
                                null
                            },
                            singleLine = true,
                            enabled = !saving,
                            modifier = Modifier.fillMaxWidth(),
                        )
                        OutlinedTextField(
                            value = serviceTalk,
                            onValueChange = { serviceTalk = it },
                            label = { Text("Service talk title (optional)") },
                            singleLine = true,
                            enabled = !saving,
                            modifier = Modifier.fillMaxWidth(),
                        )
                        OutlinedTextField(
                            value = closingSong,
                            onValueChange = { closingSong = it },
                            label = { Text("Closing song number (optional)") },
                            singleLine = true,
                            enabled = !saving,
                            keyboardOptions = KeyboardOptions(keyboardType = KeyboardType.Number),
                            modifier = Modifier.fillMaxWidth(),
                        )
                        // An older plugin has no weekend programme and refuses its three keys.
                        if (bundle.weekendProgramme) {
                            SectionHeading("Weekend meeting of the visit")
                            OutlinedTextField(
                                value = publicTalk,
                                onValueChange = { publicTalk = it },
                                label = { Text("Public talk title (optional)") },
                                supportingText = { Text(SPECIAL_EVENT_WEEKEND_HINT) },
                                singleLine = true,
                                enabled = !saving,
                                modifier = Modifier.fillMaxWidth(),
                            )
                            OutlinedTextField(
                                value = concludingTalk,
                                onValueChange = { concludingTalk = it },
                                label = { Text("Concluding talk title (optional)") },
                                singleLine = true,
                                enabled = !saving,
                                modifier = Modifier.fillMaxWidth(),
                            )
                            OutlinedTextField(
                                value = weekendSong,
                                onValueChange = { weekendSong = it },
                                label = { Text("Weekend closing song number (optional)") },
                                singleLine = true,
                                enabled = !saving,
                                keyboardOptions = KeyboardOptions(keyboardType = KeyboardType.Number),
                                modifier = Modifier.fillMaxWidth(),
                            )
                        }
                    }
                }
            },
            confirmButton = {
                TextButton(
                    enabled = !saving,
                    onClick = {
                        val trimmedLabel = label.trim()
                        val parsedStart = parseScheduleDateOrNull(startDate)
                        val parsedEnd = parseScheduleDateOrNull(endDate)
                        val trimmedNotes = notes.trim()
                        val trimmedCo = circuitOverseer.trim()
                        val trimmedTalk = serviceTalk.trim()
                        val songText = closingSong.trim()
                        val songNumber = songText.takeIf { it.isNotEmpty() }?.toIntOrNull()
                        val weekend = SpecialEventWeekend(
                            publicTalkTitle = publicTalk.trim().ifEmpty { null },
                            concludingTalkTitle = concludingTalk.trim().ifEmpty { null },
                            closingSongNumber = weekendSong.trim().toIntOrNull(),
                        ).takeIf { bundle.weekendProgramme && type == SpecialEventType.CIRCUIT_VISIT }
                        val validationError = when {
                            trimmedLabel.isEmpty() -> "Enter a title for this special event."
                            trimmedLabel.codePointCount(0, trimmedLabel.length) > MAX_SPECIAL_EVENT_LABEL_CHARS ->
                                "Title must be $MAX_SPECIAL_EVENT_LABEL_CHARS characters or less."
                            parsedStart == null || parsedEnd == null -> "Choose both a start date and an end date."
                            parsedEnd.isBefore(parsedStart) -> "End date must be on or after the start date."
                            trimmedNotes.codePointCount(0, trimmedNotes.length) > MAX_SPECIAL_EVENT_NOTES_CHARS ->
                                "Notes must be $MAX_SPECIAL_EVENT_NOTES_CHARS characters or less."
                            type == SpecialEventType.CIRCUIT_VISIT &&
                                trimmedCo.codePointCount(0, trimmedCo.length) > MAX_SPECIAL_EVENT_CIRCUIT_OVERSEER_CHARS ->
                                "Circuit Overseer name must be $MAX_SPECIAL_EVENT_CIRCUIT_OVERSEER_CHARS characters or less."
                            type == SpecialEventType.CIRCUIT_VISIT &&
                                trimmedTalk.codePointCount(0, trimmedTalk.length) > MAX_SPECIAL_EVENT_SERVICE_TALK_CHARS ->
                                "Service talk title must be $MAX_SPECIAL_EVENT_SERVICE_TALK_CHARS characters or less."
                            type == SpecialEventType.CIRCUIT_VISIT && songText.isNotEmpty() &&
                                (songNumber == null || songNumber !in 1..MAX_SPECIAL_EVENT_CLOSING_SONG) ->
                                "Closing song number must be between 1 and $MAX_SPECIAL_EVENT_CLOSING_SONG."
                            weekend != null -> specialEventWeekendProblem(weekend, weekendSong)
                            else -> null
                        }
                        if (validationError != null) {
                            problem = validationError
                            failedTries += 1
                        } else {
                            problem = null
                            onSave(
                                SpecialEventSave(
                                    id = event?.id,
                                    type = type,
                                    label = trimmedLabel,
                                    startDate = startDate,
                                    endDate = endDate,
                                    notes = trimmedNotes.takeIf { it.isNotEmpty() },
                                    circuitOverseerName = if (type == SpecialEventType.CIRCUIT_VISIT) trimmedCo else null,
                                    serviceTalkTitle = if (type == SpecialEventType.CIRCUIT_VISIT) trimmedTalk.takeIf { it.isNotEmpty() } else null,
                                    closingSongNumber = if (type == SpecialEventType.CIRCUIT_VISIT) songNumber else null,
                                    cancelsMidweek = cancelsMidweek.takeIf { cancellingTypes != null },
                                    cancelsWeekend = cancelsWeekend.takeIf { cancellingTypes != null },
                                    weekend = weekend,
                                ),
                            )
                        }
                    },
                ) {
                    Text(if (saving) "Saving…" else if (event == null) "Add event" else "Update event")
                }
            },
            dismissButton = {
                TextButton(enabled = !saving, onClick = onDismiss) {
                    Text("Cancel")
                }
            },
        )
    }
}

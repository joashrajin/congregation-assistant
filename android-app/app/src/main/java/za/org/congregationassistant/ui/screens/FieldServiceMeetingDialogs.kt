package za.org.congregationassistant.ui.screens

import androidx.compose.foundation.layout.Arrangement
import androidx.compose.foundation.layout.Box
import androidx.compose.foundation.layout.Column
import androidx.compose.foundation.layout.FlowRow
import androidx.compose.foundation.layout.Row
import androidx.compose.foundation.layout.fillMaxWidth
import androidx.compose.foundation.layout.heightIn
import androidx.compose.foundation.layout.padding
import androidx.compose.foundation.lazy.rememberLazyListState
import androidx.compose.foundation.selection.selectableGroup
import androidx.compose.foundation.text.KeyboardOptions
import androidx.compose.material3.AlertDialog
import androidx.compose.material3.ButtonDefaults
import androidx.compose.material3.ExperimentalMaterial3Api
import androidx.compose.material3.HorizontalDivider
import androidx.compose.material3.MaterialTheme
import androidx.compose.material3.OutlinedButton
import androidx.compose.material3.OutlinedTextField
import androidx.compose.material3.Text
import androidx.compose.material3.TextButton
import androidx.compose.material3.TimeInput
import androidx.compose.material3.rememberTimePickerState
import androidx.compose.runtime.Composable
import androidx.compose.runtime.getValue
import androidx.compose.runtime.key
import androidx.compose.runtime.mutableIntStateOf
import androidx.compose.runtime.mutableStateOf
import androidx.compose.runtime.remember
import androidx.compose.runtime.saveable.listSaver
import androidx.compose.runtime.saveable.rememberSaveable
import androidx.compose.runtime.setValue
import androidx.compose.ui.Modifier
import androidx.compose.ui.Alignment
import androidx.compose.ui.platform.LocalLocale
import androidx.compose.ui.platform.testTag
import androidx.compose.ui.semantics.contentDescription
import androidx.compose.ui.semantics.heading
import androidx.compose.ui.semantics.semantics
import androidx.compose.ui.text.input.KeyboardType
import java.time.LocalDate
import java.time.YearMonth
import java.time.format.DateTimeFormatter
import java.util.Locale
import za.org.congregationassistant.data.FieldServiceArrangementSave
import za.org.congregationassistant.data.FieldServiceDateSave
import za.org.congregationassistant.data.FieldServiceMeeting
import za.org.congregationassistant.data.FieldServiceMeetingGroup
import za.org.congregationassistant.data.FieldServiceMeetingType
import za.org.congregationassistant.data.FieldServiceMeetingsBundle
import za.org.congregationassistant.data.FieldServiceRepeat
import za.org.congregationassistant.data.FieldServiceRotationConductor
import za.org.congregationassistant.data.MAX_ROTATION_CONDUCTORS
import za.org.congregationassistant.data.WHOLE_CONGREGATION_GROUP_ID
import za.org.congregationassistant.ui.FieldServiceDateAction
import za.org.congregationassistant.ui.FieldServiceMeetingDialog
import za.org.congregationassistant.ui.FieldServiceRestore
import za.org.congregationassistant.ui.FieldServiceMeetingsUiState
import za.org.congregationassistant.ui.arrangement
import za.org.congregationassistant.ui.components.ChoiceSwitcher
import za.org.congregationassistant.ui.components.SectionHeading
import za.org.congregationassistant.ui.components.SelectableChoiceRow
import za.org.congregationassistant.ui.fieldServiceDateActions
import za.org.congregationassistant.ui.fieldServiceRestore
import za.org.congregationassistant.ui.meeting
import za.org.congregationassistant.ui.theme.Dimens

internal const val FIELD_SERVICE_MEETING_EDIT_DIALOG_TAG = "field-service-meeting-edit-dialog"
internal const val FIELD_SERVICE_MEETING_CONFIRM_DIALOG_TAG = "field-service-meeting-confirm-dialog"
internal const val ROTATION_ROW_TAG_PREFIX = "field-service-rotation-row-"
internal const val MEETING_TIME_FIELD_TAG = "field-service-meeting-time-field"
internal const val MEETING_TIME_DIALOG_TAG = "field-service-meeting-time-dialog"
internal const val FIELD_SERVICE_MEETINGS_EXPORT_DIALOG_TAG = "field-service-meetings-export-dialog"
internal const val FIELD_SERVICE_MEETINGS_EXPORT_SHARE_TAG = "field-service-meetings-export-share"
internal const val FIELD_SERVICE_MEETINGS_EXPORT_CANCEL_TAG = "field-service-meetings-export-cancel"

/** The two ways a repeating meeting can have its conductor. */
internal val CONDUCTOR_MODES = listOf("One brother", "Take turns")

internal const val ROTATION_NEXT_MEETING_LINE = "Not chosen: the first turn is the next meeting."

/** Conductors listed before a search box is offered above them. */
private const val CONDUCTOR_SEARCH_FROM = 8

/** What a meeting editor edits, which decides its fields. */
internal enum class MeetingEditKind {
    /** A repeating meeting: weekly or monthly, and its day of the week. */
    REPEATING,

    /** One date of a meeting: the date stays. */
    DATE,

    /** A new one-off meeting: its date. */
    ONE_OFF,
}

/**
 * The open Field service meetings dialog, hosted by the app rather than the screen, so a
 * refresh that no longer has its meeting closes it ([FieldServiceMeetingsUiState.dialog]).
 * A save names the dialog it came from; the view model drops one from a dialog no longer open.
 */
@Composable
internal fun FieldServiceMeetingDialogs(
    state: FieldServiceMeetingsUiState,
    onDismiss: () -> Unit,
    onSaveArrangement: (FieldServiceMeetingDialog, FieldServiceArrangementSave) -> Unit,
    onRetireArrangement: (FieldServiceMeetingDialog.RetireArrangement) -> Unit,
    onSaveDate: (FieldServiceMeetingDialog, FieldServiceDateSave) -> Unit,
    /** [turnMovesOn] is the choice made before a turn is skipped; true for every other action. */
    onConfirmDate: (FieldServiceMeetingDialog.ConfirmDate, turnMovesOn: Boolean) -> Unit,
    /** What is opened from Whose turn, in its place. */
    onOpen: (FieldServiceMeetingDialog) -> Unit,
    /** Load the meetings again, from Whose turn: the page's own way to do it is behind the dialog. */
    onRefresh: () -> Unit,
    /** Share the PDF of [months] months (1 to 3) from [month] of [year]. */
    onExportPdf: (month: Int, year: Int, months: Int) -> Unit = { _, _, _ -> },
    /** The congregation's date, for the months the PDF can start in and the groups' first turn; the bundle's own when null. */
    today: LocalDate? = null,
) {
    val bundle = state.bundle ?: return
    val congregationToday = today ?: parseScheduleDateOrNull(bundle.today) ?: LocalDate.now()
    // Kept here while a dialog opened from Whose turn is in its place, so the list is found again where it was.
    val whoseTurn = state.dialog as? FieldServiceMeetingDialog.WhoseTurn ?: state.returnTo
    val whoseTurnList = key(whoseTurn?.arrangementId) { rememberLazyListState() }
    when (val dialog = state.dialog) {
        null -> Unit
        FieldServiceMeetingDialog.ExportPdf -> FieldServiceMeetingExportPdfDialog(
            today = congregationToday,
            busy = state.pdfBusy,
            error = state.dialogError,
            onShare = onExportPdf,
            onDismiss = onDismiss,
        )
        FieldServiceMeetingDialog.AddArrangement -> FieldServiceMeetingEditDialog(
            title = ADD_REPEATING_MEETING_LABEL,
            kind = MeetingEditKind.REPEATING,
            typeEditable = true,
            dialogKey = "new-repeating",
            stored = null,
            newDraft = remember(bundle.groups, bundle.canManageAllGroups) { newFieldServiceMeetingDraft(bundle.meetingGroupChoices()) },
            bundle = bundle,
            storedGroup = null,
            storedConductorName = null,
            groupTurnsFrom = { startTime -> bundle.groupTurnsFrom(null, startTime, congregationToday) },
            saving = state.saving,
            error = state.dialogError,
            confirmLabel = "Add",
            onDismiss = onDismiss,
            onSave = { draft, _ ->
                draft.arrangementSave(null, groupTurnsFrom = bundle.groupTurnsFrom(null, draft.startTime, congregationToday)).fold(
                    onSuccess = { save -> save?.let { onSaveArrangement(dialog, it) }; null },
                    onFailure = { it.message },
                )
            },
        )
        is FieldServiceMeetingDialog.EditArrangement -> bundle.arrangement(dialog.arrangementId)?.let { arrangement ->
            FieldServiceMeetingEditDialog(
                // By how the stored meeting repeats, so it stays while the form is open.
                title = editRepeatingMeetingTitle(arrangement.repeat),
                kind = MeetingEditKind.REPEATING,
                typeEditable = true,
                dialogKey = "repeating:${arrangement.id}",
                stored = arrangement.editBase(),
                bundle = bundle,
                // While its groups take turns it has no one group.
                storedGroup = FieldServiceMeetingGroup(arrangement.groupId, arrangement.groupName).takeUnless { arrangement.groupsTakeTurns },
                storedConductorName = arrangement.conductorName,
                storedRotation = arrangement.conductorRotation,
                storedGroupTurns = arrangement.groupTurns?.groups.orEmpty(),
                groupTurnsFrom = { startTime -> bundle.groupTurnsFrom(arrangement.id, startTime, congregationToday) },
                saving = state.saving,
                error = state.dialogError,
                confirmLabel = "Save",
                onDismiss = onDismiss,
                onSave = { draft, opened ->
                    draft.arrangementSave(
                        arrangement,
                        opened ?: arrangement.editBase(),
                        bothDetails = state.detailsUnreadable,
                        groupTurnsFrom = bundle.groupTurnsFrom(arrangement.id, draft.startTime, congregationToday),
                    ).fold(
                        onSuccess = { save -> if (save == null) onDismiss() else onSaveArrangement(dialog, save); null },
                        onFailure = { it.message },
                    )
                },
            )
        }
        is FieldServiceMeetingDialog.RetireArrangement -> bundle.arrangement(dialog.arrangementId)?.let { arrangement ->
            MeetingConfirmDialog(
                title = retireRepeatingMeetingQuestion(arrangement.repeat),
                lines = listOf(
                    "${arrangement.whenLabel()} · ${arrangement.groupName}",
                    arrangement.locationLabel,
                    RETIRE_REPEATING_MEETING_EXPLANATION,
                ),
                confirmLabel = "Retire",
                destructive = true,
                saving = state.saving,
                error = state.dialogError,
                onConfirm = { onRetireArrangement(dialog) },
                onDismiss = onDismiss,
            )
        }
        FieldServiceMeetingDialog.AddOneOff -> FieldServiceMeetingEditDialog(
            title = "Add a one-off meeting",
            kind = MeetingEditKind.ONE_OFF,
            typeEditable = true,
            dialogKey = "new-one-off",
            stored = null,
            newDraft = remember(bundle.groups, bundle.canManageAllGroups) { newFieldServiceMeetingDraft(bundle.meetingGroupChoices()) },
            bundle = bundle,
            storedGroup = null,
            storedConductorName = null,
            saving = state.saving,
            error = state.dialogError,
            confirmLabel = "Add",
            onDismiss = onDismiss,
            onSave = { draft, _ ->
                draft.oneOffSave().fold(
                    onSuccess = { save -> onSaveDate(dialog, save); null },
                    onFailure = { it.message },
                )
            },
        )
        is FieldServiceMeetingDialog.ChangeDate -> bundle.meeting(dialog.meetingKey)?.let { meeting ->
            val heading = changeDateHeading(meeting)
            FieldServiceMeetingEditDialog(
                title = heading.title,
                kind = MeetingEditKind.DATE,
                // Only a one-off has a type of its own; a date keeps its repeating meeting's.
                typeEditable = meeting.oneOff,
                dialogKey = "date:${meeting.key}",
                stored = meeting.editBase(),
                bundle = bundle,
                storedGroup = FieldServiceMeetingGroup(meeting.groupId, meeting.groupName),
                storedConductorName = meeting.conductorName,
                groupTurnDate = meeting.takeIf { it.groupTurn != null },
                saving = state.saving,
                error = state.dialogError,
                confirmLabel = heading.confirmLabel,
                subtitle = heading.subtitle,
                onDismiss = onDismiss,
                onSave = { draft, opened ->
                    draft.dateChangeSave(meeting, opened ?: meeting.editBase(), bothDetails = state.detailsUnreadable).fold(
                        onSuccess = { save -> if (save == null) onDismiss() else onSaveDate(dialog, save); null },
                        onFailure = { it.message },
                    )
                },
            )
        }
        is FieldServiceMeetingDialog.ChangeOverseer -> ChangeOverseerDialog(
            dialog = dialog,
            bundle = bundle,
            saving = state.saving,
            error = state.dialogError,
            onDismiss = onDismiss,
            onSave = { save -> onSaveDate(dialog, save) },
        )
        is FieldServiceMeetingDialog.ConfirmDate -> bundle.meeting(dialog.meetingKey)
            ?.takeIf { dialog.action in fieldServiceDateActions(it) }
            ?.let { meeting ->
                if (dialog.action == FieldServiceDateAction.SKIP) {
                    SkipTurnDialog(
                        meeting = meeting,
                        question = bundle.skipTurnQuestion(meeting),
                        saving = state.saving,
                        error = state.dialogError,
                        onConfirm = { turnMovesOn -> onConfirmDate(dialog, turnMovesOn) },
                        onDismiss = onDismiss,
                    )
                } else {
                    val question = dateQuestion(meeting, dialog.action)
                    MeetingConfirmDialog(
                        title = question.title,
                        lines = questionAbout(meeting, question.title) + question.explanation,
                        confirmLabel = question.confirmLabel,
                        // "Keep it" beside "Hold it anyway" would sound as if the meeting is held.
                        dismissLabel = if (dialog.action in HOLDING_DATE_ACTIONS) "Cancel" else KEEP_IT_LABEL,
                        destructive = dialog.action in DESTRUCTIVE_DATE_ACTIONS,
                        saving = state.saving,
                        error = state.dialogError,
                        onConfirm = { onConfirmDate(dialog, true) },
                        onDismiss = onDismiss,
                    )
                }
            }
        is FieldServiceMeetingDialog.WhoseTurn -> bundle.arrangement(dialog.arrangementId)?.let { arrangement ->
            WhoseTurnDialog(
                arrangement = arrangement,
                state = state,
                canChange = bundle.canManageMeetingsOf(arrangement),
                listState = whoseTurnList,
                onOpen = onOpen,
                onRefresh = onRefresh,
                onDismiss = onDismiss,
            )
        }
    }
}

/** How the editor of one date names itself: changing a cancelled date restores it. */
internal data class ChangeDateHeading(val title: String, val subtitle: String, val confirmLabel: String)

internal fun changeDateHeading(meeting: FieldServiceMeeting): ChangeDateHeading {
    val date = friendlyDate(meeting.date)
    val repeat = meeting.repeat.ofMeeting
    return when {
        meeting.cancelled -> ChangeDateHeading(
            title = "Change and restore",
            subtitle = if (meeting.oneOff) "$date. It takes place again with what is chosen here." else oneDateRestoreLine(date, repeat),
            confirmLabel = "Restore",
        )
        meeting.oneOff -> ChangeDateHeading("One-off meeting", date, "Save")
        meeting.groupTurn != null -> ChangeDateHeading("Change this date", "$date. $GROUP_TURN_CHANGE_EXPLANATION", "Save")
        // Cart Witnessing has no conductor, so nobody of it is away.
        meeting.conductorAway && !meeting.cart ->
            ChangeDateHeading("Change this date", oneDateAwayLine(date, repeat, meeting.conductorName), "Save")
        else -> ChangeDateHeading("Change this date", oneDateLine(date, repeat), "Save")
    }
}

/** The actions whose confirm button is red: they take a date away. */
private val DESTRUCTIVE_DATE_ACTIONS = setOf(FieldServiceDateAction.CANCEL, FieldServiceDateAction.DELETE, FieldServiceDateAction.SKIP)

/** The actions that hold a skipped date after all. */
private val HOLDING_DATE_ACTIONS = setOf(FieldServiceDateAction.HOLD, FieldServiceDateAction.UNDO_SKIP)

/** Which meeting a question is about: its date and time, or only its time when the [title] names the date, and its place. */
internal fun questionAbout(meeting: FieldServiceMeeting, title: String): List<String> =
    if (friendlyDate(meeting.date) in title) {
        listOf("${meeting.startTime} · ${meeting.locationLabel}")
    } else {
        listOf(meeting.dateAndTime(), meeting.locationLabel)
    }

/** What the question before cancelling, restoring or deleting a date says. */
internal data class DateQuestion(val title: String, val explanation: String, val confirmLabel: String)

/**
 * The question before [action]; a restore says whether the date keeps its own changes. Skipping
 * a turn asks more than this: its two choices are in [skipTurnQuestion].
 */
internal fun dateQuestion(meeting: FieldServiceMeeting, action: FieldServiceDateAction): DateQuestion = when (action) {
    FieldServiceDateAction.CANCEL -> DateQuestion(
        "Cancel this meeting?",
        if (meeting.groupId == WHOLE_CONGREGATION_GROUP_ID) {
            "Everyone in the congregation sees it as cancelled. You can restore it later."
        } else {
            "Publishers in ${meeting.groupName} see it as cancelled. You can restore it later."
        },
        "Cancel meeting",
    )
    FieldServiceDateAction.RESTORE -> when {
        meeting.oneOff -> DateQuestion(
            "Restore this meeting?",
            // Cart Witnessing has no conductor to check.
            if (meeting.cart) "It takes place again as it was arranged." else "It takes place again as it was arranged. Its conductor is checked again.",
            "Restore",
        )
        !meeting.cancelled -> DateQuestion(
            backToMeetingQuestion(meeting.repeat.ofMeeting),
            backToMeetingExplanation(meeting.repeat.ofMeeting, meeting.cart),
            backToMeetingLabel(meeting.repeat.ofMeeting),
        )
        fieldServiceRestore(meeting) == FieldServiceRestore.KEEP_CHANGES ->
            DateQuestion("Restore this date?", restoreKeepsChangesExplanation(meeting.cart), "Restore")
        else -> DateQuestion("Restore this date?", restoreAsNowExplanation(meeting.repeat.ofMeeting, meeting.cart), "Restore")
    }
    FieldServiceDateAction.DELETE -> DateQuestion(
        "Remove this one-off meeting?",
        "It is removed for everyone. This can't be undone.",
        "Remove",
    )
    FieldServiceDateAction.SKIP -> DateQuestion(
        skipTurnTitle(friendlyDate(meeting.date)),
        skipTurnSeenLine(meeting.groupName),
        skipTurnLabel(meeting.repeat.ofMeeting),
    )
    FieldServiceDateAction.HOLD -> DateQuestion(
        holdAnywayQuestion(friendlyDate(meeting.date)),
        turnComesBackExplanation(meeting.groupName, meeting.repeat.ofMeeting),
        HOLD_ANYWAY_LABEL,
    )
    FieldServiceDateAction.UNDO_SKIP -> DateQuestion(
        undoSkipQuestion(friendlyDate(meeting.date)),
        if (meeting.groupTurn?.movesOn == false) {
            turnStaysExplanation(meeting.groupName)
        } else {
            turnComesBackExplanation(meeting.groupName, meeting.repeat.ofMeeting)
        },
        UNDO_SKIP_LABEL,
    )
    FieldServiceDateAction.CHANGE -> DateQuestion("Change this date?", "", "Change")
}

/** The title above why a question's action was refused. */
internal const val NOT_DONE_TITLE = "Not done"

private const val KEEP_IT_LABEL = "Keep it"

/** The question before something is retired, cancelled, restored or removed. */
@Composable
private fun MeetingConfirmDialog(
    title: String,
    lines: List<String>,
    confirmLabel: String,
    destructive: Boolean,
    saving: Boolean,
    error: String?,
    onConfirm: () -> Unit,
    onDismiss: () -> Unit,
    dismissLabel: String = KEEP_IT_LABEL,
) {
    AlertDialog(
        onDismissRequest = { if (!saving) onDismiss() },
        modifier = Modifier.testTag(FIELD_SERVICE_MEETING_CONFIRM_DIALOG_TAG),
        properties = secureDialogProperties(),
        text = {
            SecureDialogWindow()
            ScrollingDialogBody(problem = error, problemTitle = NOT_DONE_TITLE, title = title) {
                lines.filter(String::isNotBlank).forEach { line ->
                    Text(line, style = MaterialTheme.typography.bodyMedium)
                }
            }
        },
        confirmButton = { QuestionConfirmButton(confirmLabel, destructive, saving, onConfirm) },
        dismissButton = { TextButton(onClick = onDismiss, enabled = !saving) { Text(dismissLabel) } },
    )
}

/** The button that does what a question asks: red when it takes something away. */
@Composable
internal fun QuestionConfirmButton(label: String, destructive: Boolean, saving: Boolean, onClick: () -> Unit) {
    TextButton(
        onClick = onClick,
        enabled = !saving,
        colors = if (destructive) {
            ButtonDefaults.textButtonColors(contentColor = MaterialTheme.colorScheme.error)
        } else {
            ButtonDefaults.textButtonColors()
        },
    ) { Text(if (saving) "Saving…" else label) }
}

private fun FieldServiceMeetingDraft.savedValues(): List<Any> = listOf(
    // -1: none chosen; 0 is the whole congregation.
    groupId ?: -1,
    weekday ?: 0,
    date.orEmpty(),
    startTime,
    locationLabel,
    conductorParticipantId.orEmpty(),
    zoomUrl,
    locationNotes,
    takesTurns,
    // Participant ids hold no line breaks.
    conductorRotation.joinToString("\n"),
    rotationStartDate.orEmpty(),
    type.wire,
    repeat.wire,
    // 0: no week chosen.
    monthWeek ?: 0,
    groupsTakeTurns,
    groupTurns.joinToString(","),
    groupTurnsStartDate.orEmpty(),
)

/** How many values [savedValues] keeps. */
private const val DRAFT_SAVED_VALUES = 17

private fun meetingDraftFrom(values: List<Any?>): FieldServiceMeetingDraft = FieldServiceMeetingDraft(
    groupId = (values[0] as Int).takeIf { id -> id >= 0 },
    weekday = (values[1] as Int).takeIf { day -> day > 0 },
    date = (values[2] as String).ifEmpty { null },
    startTime = values[3] as String,
    locationLabel = values[4] as String,
    conductorParticipantId = (values[5] as String).ifEmpty { null },
    zoomUrl = values[6] as String,
    locationNotes = values[7] as String,
    takesTurns = values[8] as Boolean,
    conductorRotation = (values[9] as String).split("\n").filter(String::isNotEmpty),
    rotationStartDate = (values[10] as String).ifEmpty { null },
    type = FieldServiceMeetingType.fromWire(values[11] as String) ?: FieldServiceMeetingType.MIDWEEK,
    repeat = FieldServiceRepeat.fromWire(values[12] as String) ?: FieldServiceRepeat.WEEKLY,
    monthWeek = (values[13] as Int).takeIf { week -> week > 0 },
    groupsTakeTurns = values[14] as Boolean,
    groupTurns = (values[15] as String).split(",").mapNotNull(String::toIntOrNull),
    groupTurnsStartDate = (values[16] as String).ifEmpty { null },
)

/** Keeps what was typed when the phone turns or Android recreates the screen. */
internal val FieldServiceMeetingDraftSaver = listSaver<FieldServiceMeetingDraft, Any>(
    save = { it.savedValues() },
    restore = { meetingDraftFrom(it) },
)

/** Keeps what an editor started from when the phone turns or Android recreates the screen. */
internal val MeetingEditBaseSaver = listSaver<MeetingEditBase, Any>(
    save = { it.draft.savedValues() + listOf(it.overrideId.orEmpty(), it.rowVersion ?: 0, it.cancelled) },
    restore = {
        MeetingEditBase(
            draft = meetingDraftFrom(it.take(DRAFT_SAVED_VALUES)),
            overrideId = (it[DRAFT_SAVED_VALUES] as String).ifEmpty { null },
            rowVersion = (it[DRAFT_SAVED_VALUES + 1] as Int).takeIf { version -> version > 0 },
            cancelled = it[DRAFT_SAVED_VALUES + 2] as Boolean,
        )
    },
)

/**
 * Add or change a repeating meeting, one date of a meeting, or a one-off: the type, the group,
 * how it repeats and its day (repeating) or date (one-off), the time, the place, the conductor
 * (none for Cart Witnessing) and the details. [onSave]
 * gets the draft and what the editor started from, and answers the problem to show, or null
 * once the save is on its way.
 *
 * An editor of a stored meeting ([stored] not null) keeps what it opened with. When a refresh
 * brings a newer version (someone else changed it meanwhile), what the person typed stays,
 * the rest is brought up to date, and the person is told before saving; a save is always
 * worked out against the version the draft is based on.
 */
@Composable
private fun FieldServiceMeetingEditDialog(
    title: String,
    kind: MeetingEditKind,
    /** The type can be chosen: a repeating meeting or a one-off, not one date of a repeating meeting. */
    typeEditable: Boolean,
    /** Names what the dialog edits; what was typed is kept under it, and never restored into another. */
    dialogKey: String,
    /** The meeting as stored now; null for a new one, which starts from [newDraft]. */
    stored: MeetingEditBase?,
    bundle: FieldServiceMeetingsBundle,
    /** The group the meeting has now, listed even when it can't be chosen any more. */
    storedGroup: FieldServiceMeetingGroup?,
    storedConductorName: String?,
    saving: Boolean,
    error: String?,
    confirmLabel: String,
    onDismiss: () -> Unit,
    onSave: (FieldServiceMeetingDraft, MeetingEditBase?) -> String?,
    newDraft: FieldServiceMeetingDraft? = null,
    subtitle: String? = null,
    /** A repeating meeting's rotation as saved, so a brother who can't be chosen now keeps his name. */
    storedRotation: List<FieldServiceRotationConductor> = emptyList(),
    /** The groups that take turns as saved, for the same reason. */
    storedGroupTurns: List<FieldServiceMeetingGroup> = emptyList(),
    /** For a repeating meeting, the first day its groups can start to take turns with the start time in the form. */
    groupTurnsFrom: ((startTime: String) -> LocalDate)? = null,
    /** The date as it is now, when the groups of its meeting take turns. */
    groupTurnDate: FieldServiceMeeting? = null,
) {
    // What is typed belongs to what the dialog edits. Saved state is found again by where it
    // sits in the app, not by the inputs it was remembered with, so without the key of
    // [RebasingFormEditDialog] a draft kept when Android closed the app in the background was
    // handed to the next meeting opened here, and its type, repeat and conductors were then
    // saved onto that other meeting.
    RebasingFormEditDialog(
        title = title,
        dialogKey = dialogKey,
        stored = stored,
        initialBase = stored ?: MeetingEditBase(requireNotNull(newDraft), overrideId = null, rowVersion = null, cancelled = false),
        baseSaver = MeetingEditBaseSaver,
        draftSaver = FieldServiceMeetingDraftSaver,
        draftOf = MeetingEditBase::draft,
        sameAs = FieldServiceMeetingDraft::sameAs,
        rebasedOnto = { draft, opened, now -> draft.rebasedOnto(opened, now, groupTurnsFrom?.invoke(now.startTime)) },
        saving = saving,
        error = error,
        confirmLabel = confirmLabel,
        onDismiss = onDismiss,
        onSave = onSave,
        modifier = Modifier.testTag(FIELD_SERVICE_MEETING_EDIT_DIALOG_TAG),
    ) { draft, opened, onDraftChange ->
        subtitle?.let { Text(it, style = MaterialTheme.typography.bodyMedium) }
        val cart = draft.cart
        if (typeEditable) {
            SectionHeading(MEETING_TYPE_HEADING)
            ChoiceSwitcher(
                options = MEETING_TYPE_NAMES,
                selectedIndex = draft.type.ordinal,
                // Only the type: what the draft holds of a conductor stays, hidden for
                // Cart Witnessing and never sent for it.
                onSelect = { index -> onDraftChange(draft.copy(type = FieldServiceMeetingType.entries[index])) },
                enabledOptions = List(MEETING_TYPE_NAMES.size) { !saving },
            )
        }
        // Who goes: one group, or the groups take turns.
        if (kind == MeetingEditKind.REPEATING && cart && bundle.offersGroupTurns) {
            SectionHeading(WHO_GOES_HEADING)
            ChoiceSwitcher(
                options = WHO_GOES_CHOICES,
                selectedIndex = if (draft.groupTurnsOn) 1 else 0,
                onSelect = { index -> onDraftChange(draft.withGroupsTakingTurns(index == 1, bundle.meetingGroupChoices(draft.type))) },
                enabledOptions = List(WHO_GOES_CHOICES.size) { !saving },
            )
        }
        if (draft.groupTurnsOn) {
            GroupTurnsEditor(
                turns = draft.groupTurns,
                groups = bundle.meetingGroupChoices(draft.type),
                stored = storedGroupTurns,
                repeat = draft.repeat,
                enabled = !saving,
            ) { onDraftChange(draft.copy(groupTurns = it)) }
        } else {
            MeetingGroupChoice(
                heading = if (groupTurnDate != null) GROUP_FOR_DATE_HEADING else MEETING_GROUP_HEADING,
                groups = groupTurnDate?.let(bundle::groupTurnDateChoices) ?: bundle.meetingGroupChoices(draft.type),
                // Cart Witnessing is never for the whole congregation: it is not listed even when
                // stored, so no group shows as chosen until the person picks one.
                stored = storedGroup?.takeUnless { cart && it.id == WHOLE_CONGREGATION_GROUP_ID },
                chosen = draft.groupId,
                enabled = !saving,
            ) { onDraftChange(draft.copy(groupId = it)) }
        }
        when (kind) {
            MeetingEditKind.REPEATING -> {
                SectionHeading(MEETING_REPEATS_HEADING)
                ChoiceSwitcher(
                    options = MEETING_REPEAT_NAMES,
                    selectedIndex = draft.repeat.ordinal,
                    onSelect = { index -> onDraftChange(draft.withRepeat(FieldServiceRepeat.entries[index], opened.draft)) },
                    enabledOptions = List(MEETING_REPEAT_NAMES.size) { !saving },
                )
                if (draft.repeat == FieldServiceRepeat.MONTHLY) {
                    SectionHeading(MEETING_MONTH_WEEK_HEADING)
                    ChoiceSwitcher(
                        options = MONTH_WEEK_NAMES,
                        selectedIndex = (draft.monthWeek ?: 0) - 1,
                        onSelect = { index -> onDraftChange(draft.withMonthWeek(index + 1, opened.draft)) },
                        enabledOptions = List(MONTH_WEEK_NAMES.size) { !saving },
                    )
                }
                SectionHeading(MEETING_DAY_HEADING)
                ChoiceSwitcher(
                    options = (1..7).map { weekdayName(it) },
                    selectedIndex = (draft.weekday ?: 0) - 1,
                    onSelect = { index -> onDraftChange(draft.withWeekday(index + 1, opened.draft)) },
                    enabledOptions = List(7) { !saving },
                )
                if (draft.groupTurnsOn && groupTurnsFrom != null) {
                    val from = groupTurnsFrom(draft.startTime)
                    // The date a save sends, so it is shown as soon as the day is chosen.
                    draft.firstGroupTurn(opened.draft.takeIf { stored != null }, from)?.let { firstTurn ->
                        MeetingDateField(
                            label = GROUP_TURNS_START_LABEL,
                            date = firstTurn,
                            earliest = from,
                            latest = from.plusYears(1),
                            enabled = !saving,
                            selectable = draft::occursOn,
                        ) { onDraftChange(draft.copy(groupTurnsStartDate = it.toString())) }
                        Text(groupTurnsStartHelp(draft.repeat), style = MaterialTheme.typography.bodyMedium)
                    }
                }
            }
            MeetingEditKind.ONE_OFF -> MeetingDateField(
                label = "Date",
                date = draft.date?.let(::parseScheduleDateOrNull),
                earliest = parseScheduleDateOrNull(bundle.today) ?: LocalDate.now(),
                latest = parseScheduleDateOrNull(bundle.to) ?: LocalDate.now().plusWeeks(6),
                enabled = !saving,
            ) { onDraftChange(draft.copy(date = it.toString())) }
            MeetingEditKind.DATE -> Unit
        }
        MeetingTimeField(time = draft.startTime, enabled = !saving) { onDraftChange(draft.copy(startTime = it)) }
        OutlinedTextField(
            value = draft.locationLabel,
            onValueChange = { onDraftChange(draft.copy(locationLabel = it)) },
            label = { Text("Where") },
            supportingText = { Text("Required, such as Kingdom Hall") },
            singleLine = true,
            enabled = !saving,
            modifier = Modifier.fillMaxWidth(),
        )
        val storedConductor = opened.draft.conductorParticipantId.takeIf { stored != null }
        if (cart) {
            // No conductor section at all: only the group is chosen, or the groups that take turns.
            if (!draft.groupTurnsOn) Text(CART_WITNESSING_LINE, style = MaterialTheme.typography.bodyMedium)
        } else {
            SectionHeading("Conductor")
            if (kind == MeetingEditKind.REPEATING) {
                ChoiceSwitcher(
                    options = CONDUCTOR_MODES,
                    selectedIndex = if (draft.takesTurns) 1 else 0,
                    onSelect = { index ->
                        val turns = index == 1
                        val one = draft.conductorParticipantId
                        onDraftChange(
                            if (turns && draft.conductorRotation.isEmpty() && one != null) {
                                // The one brother chosen so far takes the first turn.
                                draft.copy(takesTurns = true, conductorRotation = listOf(one))
                            } else {
                                draft.copy(takesTurns = turns)
                            },
                        )
                    },
                    enabledOptions = List(2) { !saving },
                )
            }
            if (kind == MeetingEditKind.REPEATING && draft.takesTurns) {
                val choices = remember(bundle, draft.groupId) {
                    conductorChoices(bundle.candidates, draft.groupId, bundle.groups, storedId = null, storedName = null)
                }
                key(dialogKey) {
                    RotationEditor(
                        rows = rotationRows(draft.conductorRotation, choices, storedRotation),
                        available = choices.filterNot { it.id in draft.conductorRotation },
                        explanation = rotationExplanation(draft.repeat),
                        enabled = !saving,
                    ) { onDraftChange(draft.copy(conductorRotation = it)) }
                }
                RotationStartField(
                    repeat = draft.repeat,
                    weekday = draft.weekday,
                    monthWeek = draft.patternWeek,
                    start = draft.rotationStartDate,
                    today = parseScheduleDateOrNull(bundle.today) ?: LocalDate.now(),
                    enabled = !saving,
                ) { onDraftChange(draft.copy(rotationStartDate = it)) }
            } else {
                ConductorChoices(
                    choices = remember(bundle, draft.groupId, storedConductor, storedConductorName) {
                        conductorChoices(bundle.candidates, draft.groupId, bundle.groups, storedConductor, storedConductorName)
                    },
                    chosen = draft.conductorParticipantId,
                    enabled = !saving,
                ) { onDraftChange(draft.copy(conductorParticipantId = it)) }
            }
        }
        OutlinedTextField(
            value = draft.zoomUrl,
            onValueChange = { onDraftChange(draft.copy(zoomUrl = it)) },
            label = { Text("Zoom link (optional)") },
            singleLine = true,
            enabled = !saving,
            keyboardOptions = KeyboardOptions(keyboardType = KeyboardType.Uri),
            modifier = Modifier.fillMaxWidth(),
        )
        OutlinedTextField(
            value = draft.locationNotes,
            onValueChange = { onDraftChange(draft.copy(locationNotes = it)) },
            label = { Text("Notes (optional)") },
            supportingText = { Text("Such as which entrance to use") },
            minLines = 2,
            enabled = !saving,
            modifier = Modifier.fillMaxWidth(),
        )
    }
}

/**
 * The group, when there is a choice: each group this account arranges meetings for, and the
 * meeting's own group while it is chosen even if it can't be chosen now. With one group, it
 * is named.
 */
@Composable
private fun MeetingGroupChoice(
    heading: String,
    groups: List<FieldServiceMeetingGroup>,
    stored: FieldServiceMeetingGroup?,
    chosen: Int?,
    enabled: Boolean,
    onChoose: (Int) -> Unit,
) {
    val choices = if (stored != null && groups.none { it.id == stored.id }) groups + stored else groups
    if (choices.size == 1 && chosen == choices.single().id) {
        Text("$heading: ${choices.single().name}", style = MaterialTheme.typography.bodyLarge)
        return
    }
    SectionHeading(heading)
    Column(modifier = Modifier.selectableGroup()) {
        choices.forEach { group ->
            key(group.id) {
                SelectableChoiceRow(
                    title = group.name,
                    explanation = "You can't arrange this group's meetings now".takeIf { groups.none { it.id == group.id } },
                    selected = chosen == group.id,
                    enabled = enabled,
                    onSelect = { onChoose(group.id) },
                )
            }
        }
    }
}

/** Who conducts: nobody, or one of the elders and ministerial servants, searchable when there are many. */
@Composable
internal fun ConductorChoices(
    choices: List<ConductorChoice>,
    chosen: String?,
    enabled: Boolean,
    /** "No conductor" can be chosen too. */
    offerNone: Boolean = true,
    onChoose: (String?) -> Unit,
) {
    var query by rememberSaveable { mutableStateOf("") }
    if (choices.size > CONDUCTOR_SEARCH_FROM) {
        OutlinedTextField(
            value = query,
            onValueChange = { query = it.take(80) },
            label = { Text("Search by name") },
            singleLine = true,
            enabled = enabled,
            modifier = Modifier.fillMaxWidth(),
        )
    }
    val shown = filterConductorChoices(choices, query, keep = chosen)
    val available = shown.filter { it.enabled }
    val unavailable = shown.filterNot { it.enabled }
    Column(modifier = Modifier.fillMaxWidth().selectableGroup()) {
        if (offerNone) {
            SelectableChoiceRow(
                title = "No conductor",
                explanation = "Choose one later",
                selected = chosen == null,
                enabled = enabled,
                onSelect = { onChoose(null) },
            )
        }
        available.forEach { choice ->
            key(choice.id) {
                SelectableChoiceRow(
                    title = choice.name,
                    explanation = choice.explanation,
                    selected = chosen == choice.id,
                    enabled = enabled,
                    onSelect = { onChoose(choice.id) },
                )
            }
        }
        if (unavailable.isNotEmpty()) {
            if (available.isNotEmpty() || offerNone) {
                HorizontalDivider(modifier = Modifier.padding(vertical = Dimens.spaceXs))
            }
            Text(
                OVERSEER_AWAY_HEADING,
                style = MaterialTheme.typography.labelMedium,
                color = MaterialTheme.colorScheme.onSurfaceVariant,
                modifier = Modifier.padding(top = Dimens.spaceXs).semantics { heading() },
            )
            unavailable.forEach { choice ->
                key(choice.id) {
                    SelectableChoiceRow(
                        title = choice.name,
                        explanation = choice.explanation,
                        selected = false,
                        enabled = false,
                        onSelect = {},
                    )
                }
            }
        }
        if (shown.isEmpty() && query.isNotBlank()) {
            Text("No one matches.", style = MaterialTheme.typography.bodyLarge)
        }
    }
}

/**
 * The brothers who take turns, in order: each can be moved up or down or removed with its own
 * buttons (named for TalkBack), and others added from the elders and ministerial servants.
 */
@Composable
private fun RotationEditor(
    rows: List<RotationRow>,
    available: List<ConductorChoice>,
    /** How the turns are counted, for a weekly or a monthly meeting. */
    explanation: String,
    enabled: Boolean,
    onChange: (List<String>) -> Unit,
) {
    val ids = rows.map(RotationRow::id)
    Text(explanation, style = MaterialTheme.typography.bodyMedium)
    if (rows.isEmpty()) {
        Text("No brothers chosen yet.", style = MaterialTheme.typography.bodyLarge)
    }
    rows.forEachIndexed { index, row ->
        key(row.id) {
            TurnOrderRow(
                index = index,
                lastIndex = rows.lastIndex,
                name = row.name,
                explanation = row.explanation,
                tagPrefix = ROTATION_ROW_TAG_PREFIX,
                enabled = enabled,
                onMove = { by -> onChange(movedInRotation(ids, index, by)) },
                onRemove = { onChange(ids.filterNot { it == row.id }) },
            )
        }
    }
    if (rows.size >= MAX_ROTATION_CONDUCTORS) {
        Text(ROTATION_TOO_MANY_MESSAGE, style = MaterialTheme.typography.bodyMedium)
        return
    }
    SectionHeading("Add a brother")
    var query by rememberSaveable { mutableStateOf("") }
    if (available.size > CONDUCTOR_SEARCH_FROM) {
        OutlinedTextField(
            value = query,
            onValueChange = { query = it.take(80) },
            label = { Text("Search by name") },
            singleLine = true,
            enabled = enabled,
            modifier = Modifier.fillMaxWidth(),
        )
    }
    val shown = filterConductorChoices(available, query, keep = null)
    shown.forEach { choice ->
        key("add:${choice.id}") {
            TurnAddRow(name = choice.name, explanation = choice.explanation, enabled = enabled) { onChange(addedToRotation(ids, choice.id)) }
        }
    }
    if (shown.isEmpty()) {
        Text(if (query.isNotBlank()) "No one matches." else "Everyone who can conduct is in the list.", style = MaterialTheme.typography.bodyLarge)
    }
}

/** One of those who take turns, a brother or a group: its place in the order, and its buttons to move or remove it, named for TalkBack. */
@Composable
internal fun TurnOrderRow(
    index: Int,
    lastIndex: Int,
    name: String,
    /** With the [index], the row's test tag. */
    tagPrefix: String,
    enabled: Boolean,
    /** One place up (-1) or down (1). */
    onMove: (by: Int) -> Unit,
    onRemove: () -> Unit,
    explanation: String? = null,
) {
    Column(
        modifier = Modifier.fillMaxWidth().testTag("$tagPrefix$index"),
        verticalArrangement = Arrangement.spacedBy(Dimens.spaceXs),
    ) {
        Text("${index + 1}. $name", style = MaterialTheme.typography.bodyLarge)
        TurnRowExplanation(explanation)
        FlowRow(horizontalArrangement = Arrangement.spacedBy(Dimens.spaceSm)) {
            TextButton(
                onClick = { onMove(-1) },
                enabled = enabled && index > 0,
                modifier = Modifier.heightIn(min = Dimens.minTouchTarget).semantics { contentDescription = "Move $name up" },
            ) { Text("Up") }
            TextButton(
                onClick = { onMove(1) },
                enabled = enabled && index < lastIndex,
                modifier = Modifier.heightIn(min = Dimens.minTouchTarget).semantics { contentDescription = "Move $name down" },
            ) { Text("Down") }
            TextButton(
                onClick = onRemove,
                enabled = enabled,
                modifier = Modifier.heightIn(min = Dimens.minTouchTarget).semantics { contentDescription = "Remove $name" },
            ) { Text("Remove") }
        }
    }
}

/** A brother or a group that can be added to those who take turns. */
@Composable
internal fun TurnAddRow(name: String, enabled: Boolean, explanation: String? = null, onAdd: () -> Unit) {
    Row(modifier = Modifier.fillMaxWidth(), verticalAlignment = Alignment.CenterVertically) {
        Column(modifier = Modifier.weight(1f)) {
            Text(name, style = MaterialTheme.typography.bodyLarge)
            TurnRowExplanation(explanation)
        }
        TextButton(
            onClick = onAdd,
            enabled = enabled,
            modifier = Modifier.heightIn(min = Dimens.minTouchTarget).semantics { contentDescription = "Add $name" },
        ) { Text("Add") }
    }
}

@Composable
private fun TurnRowExplanation(explanation: String?) {
    explanation?.takeIf(String::isNotBlank)?.let {
        Text(it, style = MaterialTheme.typography.bodyMedium, color = MaterialTheme.colorScheme.onSurfaceVariant)
    }
}

/** When the first brother conducts: a date the meeting is held on, or the next meeting. */
@Composable
private fun RotationStartField(
    repeat: FieldServiceRepeat,
    weekday: Int?,
    /** The week of the month of a monthly meeting; null for a weekly one. */
    monthWeek: Int?,
    start: String?,
    today: LocalDate,
    enabled: Boolean,
    onChoose: (String?) -> Unit,
) {
    if (weekday == null) {
        Text("First turn on: choose the day first.", style = MaterialTheme.typography.bodyMedium)
        return
    }
    MeetingDateField(
        label = "First turn on (optional)",
        date = start?.let(::parseScheduleDateOrNull),
        earliest = today,
        latest = today.plusYears(1),
        enabled = enabled,
        selectable = { isMeetingOccurrence(repeat, weekday, monthWeek, it) },
    ) { onChoose(it.toString()) }
    if (start == null) {
        Text(ROTATION_NEXT_MEETING_LINE, style = MaterialTheme.typography.bodyMedium)
    } else {
        TextButton(
            onClick = { onChoose(null) },
            enabled = enabled,
            modifier = Modifier.heightIn(min = Dimens.minTouchTarget),
        ) { Text("Use the next meeting instead") }
    }
}

/** A date field that opens a calendar limited to [earliest]..[latest]. */
@Composable
internal fun MeetingDateField(
    label: String,
    date: LocalDate?,
    earliest: LocalDate,
    latest: LocalDate,
    enabled: Boolean,
    /** The month the calendar opens on while no date is chosen (the congregation's today, say). */
    initial: LocalDate? = null,
    /** Which days in the window may be picked: all, or only the days the meeting is held. */
    selectable: (LocalDate) -> Boolean = { true },
    onPick: (LocalDate) -> Unit,
) {
    // Only a chosen date that can be picked again is selected; otherwise OK picks nothing
    // until a day is tapped, so a call that has aged out of the window keeps its date.
    SecureDatePickerField(
        label = label,
        date = date,
        earliest = earliest,
        latest = latest,
        enabled = enabled,
        initial = initial,
        placeholder = "Choose a date",
        labelIsHeading = true,
        defaultSelected = null,
        selectable = selectable,
        onPick = onPick,
    )
}

/** The hour and minute the time dialog opens on: the time chosen so far, else 09:00. */
internal fun meetingTimeDialogStart(time: String): Pair<Int, Int> {
    val parts = normalizedMeetingTime(time)?.split(":")?.mapNotNull(String::toIntOrNull)
    return if (parts != null && parts.size == 2) parts[0] to parts[1] else DEFAULT_MEETING_HOUR to 0
}

/** A time of day as WordPress stores it: "08:30". */
internal fun meetingTimeText(hour: Int, minute: Int): String = "%02d:%02d".format(Locale.ROOT, hour, minute)

/** The hour the time dialog opens on while no time is chosen. */
private const val DEFAULT_MEETING_HOUR = 9

internal const val CHOOSE_MEETING_TIME_LABEL = "Choose a time"

/**
 * The start time: a button that shows it and opens two number boxes, hours and minutes on the
 * 24-hour clock. Nothing but digits is typed, so a number keyboard without a ":" key (some
 * phones have none) can enter any time.
 *
 * The boxes ask for the keyboard as soon as they show, so this is a dialog people type into
 * ([FormAlertDialog]): it sits above the keyboard and its boxes scroll, on top of the meeting
 * form. A plain dialog leaves the keyboard to Android, which slides the dialog or, from
 * Android 17, covers it, and OK could end up under the keyboard with nothing to scroll.
 */
@OptIn(ExperimentalMaterial3Api::class)
@Composable
internal fun MeetingTimeField(time: String, enabled: Boolean, onPick: (String) -> Unit) {
    var picking by rememberSaveable { mutableStateOf(false) }
    Column(verticalArrangement = Arrangement.spacedBy(Dimens.spaceXs)) {
        Text(MEETING_START_TIME_HEADING, style = MaterialTheme.typography.titleSmall, modifier = Modifier.semantics { heading() })
        OutlinedButton(
            onClick = { picking = true },
            enabled = enabled,
            modifier = Modifier.fillMaxWidth().heightIn(min = Dimens.minTouchTarget).testTag(MEETING_TIME_FIELD_TAG),
        ) {
            Text(normalizedMeetingTime(time) ?: CHOOSE_MEETING_TIME_LABEL)
        }
    }
    if (picking) {
        val (hour, minute) = meetingTimeDialogStart(time)
        // Kept when the phone turns, with what was typed so far.
        val pickerState = rememberTimePickerState(initialHour = hour, initialMinute = minute, is24Hour = true)
        FormAlertDialog(
            onDismissRequest = { picking = false },
            modifier = Modifier.testTag(MEETING_TIME_DIALOG_TAG),
            title = { Text(MEETING_START_TIME_HEADING) },
            text = {
                ScrollingDialogBody(problem = null) {
                    Box(modifier = Modifier.fillMaxWidth(), contentAlignment = Alignment.Center) {
                        TimeInput(state = pickerState)
                    }
                }
            },
            confirmButton = {
                TextButton(
                    onClick = {
                        onPick(meetingTimeText(pickerState.hour, pickerState.minute))
                        picking = false
                    },
                ) { Text("OK") }
            },
            dismissButton = { TextButton(onClick = { picking = false }) { Text("Cancel") } },
        )
    }
}

/**
 * Share the coming field service meetings as a PDF: the month it starts in (this month or one
 * of the next five, never an earlier one) and how many months (one to three). WordPress makes
 * the PDF and the phone's share sheet sends it on. Cancel works while it is being prepared
 * too, and then nothing is shared.
 */
@Composable
private fun FieldServiceMeetingExportPdfDialog(
    today: LocalDate,
    busy: Boolean,
    error: String?,
    onShare: (month: Int, year: Int, months: Int) -> Unit,
    onDismiss: () -> Unit,
) {
    val starts = remember(today) { fieldServiceMeetingsExportStartMonths(today) }
    var from by rememberSaveable { mutableStateOf(starts.first().toString()) }
    var months by rememberSaveable { mutableIntStateOf(1) }
    val start = runCatching { YearMonth.parse(from) }.getOrNull()?.takeIf { it in starts } ?: starts.first()
    val monthName = DateTimeFormatter.ofPattern("MMMM uuuu", LocalLocale.current.platformLocale)
    AlertDialog(
        onDismissRequest = onDismiss,
        modifier = Modifier.testTag(FIELD_SERVICE_MEETINGS_EXPORT_DIALOG_TAG),
        // A stray tap outside never stops a PDF being prepared; Cancel and Back do.
        properties = secureDialogProperties(dismissOnClickOutside = !busy),
        title = {
            SecureDialogWindow()
            Text(EXPORT_MEETINGS_PDF_TITLE)
        },
        text = {
            ScrollingDialogBody(problem = error, problemTitle = "Not shared") {
                SectionHeading(EXPORT_MEETINGS_STARTING_HEADING)
                Column(modifier = Modifier.selectableGroup()) {
                    starts.forEach { option ->
                        SelectableChoiceRow(
                            title = option.format(monthName),
                            explanation = null,
                            selected = option == start,
                            enabled = !busy,
                            onSelect = { from = option.toString() },
                        )
                    }
                }
                SectionHeading(EXPORT_MEETINGS_MONTHS_HEADING)
                Column(modifier = Modifier.selectableGroup()) {
                    EXPORT_MEETINGS_MONTH_CHOICES.forEachIndexed { index, label ->
                        SelectableChoiceRow(
                            title = label,
                            explanation = null,
                            selected = months == index + 1,
                            enabled = !busy,
                            onSelect = { months = index + 1 },
                        )
                    }
                }
                Text(EXPORT_MEETINGS_EXPLANATION, style = MaterialTheme.typography.bodyMedium)
            }
        },
        confirmButton = {
            TextButton(
                enabled = !busy,
                onClick = { onShare(start.monthValue, start.year, months) },
                modifier = Modifier.testTag(FIELD_SERVICE_MEETINGS_EXPORT_SHARE_TAG),
            ) { Text(if (busy) "Preparing…" else EXPORT_MEETINGS_SHARE_LABEL) }
        },
        dismissButton = {
            TextButton(onClick = onDismiss, modifier = Modifier.testTag(FIELD_SERVICE_MEETINGS_EXPORT_CANCEL_TAG)) { Text("Cancel") }
        },
    )
}

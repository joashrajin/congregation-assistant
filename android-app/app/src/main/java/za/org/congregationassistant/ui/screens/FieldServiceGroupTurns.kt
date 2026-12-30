package za.org.congregationassistant.ui.screens

import androidx.compose.foundation.layout.Arrangement
import androidx.compose.foundation.layout.Box
import androidx.compose.foundation.layout.BoxWithConstraints
import androidx.compose.foundation.layout.Column
import androidx.compose.foundation.layout.FlowRow
import androidx.compose.foundation.layout.Row
import androidx.compose.foundation.layout.fillMaxHeight
import androidx.compose.foundation.layout.fillMaxWidth
import androidx.compose.foundation.layout.heightIn
import androidx.compose.foundation.layout.padding
import androidx.compose.foundation.lazy.LazyColumn
import androidx.compose.foundation.lazy.LazyListState
import androidx.compose.foundation.lazy.items
import androidx.compose.foundation.rememberScrollState
import androidx.compose.foundation.selection.selectableGroup
import androidx.compose.foundation.verticalScroll
import androidx.compose.material3.AlertDialog
import androidx.compose.material3.LinearProgressIndicator
import androidx.compose.material3.MaterialTheme
import androidx.compose.material3.Surface
import androidx.compose.material3.Text
import androidx.compose.material3.TextButton
import androidx.compose.runtime.Composable
import androidx.compose.runtime.getValue
import androidx.compose.runtime.key
import androidx.compose.runtime.mutableStateOf
import androidx.compose.runtime.saveable.rememberSaveable
import androidx.compose.runtime.setValue
import androidx.compose.ui.Modifier
import androidx.compose.ui.platform.testTag
import androidx.compose.ui.semantics.contentDescription
import androidx.compose.ui.semantics.heading
import androidx.compose.ui.semantics.semantics
import androidx.compose.ui.unit.Dp
import androidx.compose.ui.unit.dp
import za.org.congregationassistant.data.FieldServiceArrangement
import za.org.congregationassistant.data.FieldServiceGroupTurns
import za.org.congregationassistant.data.FieldServiceMeeting
import za.org.congregationassistant.data.FieldServiceMeetingGroup
import za.org.congregationassistant.data.FieldServiceRepeat
import za.org.congregationassistant.data.MAX_GROUP_TURNS
import za.org.congregationassistant.data.MIN_GROUP_TURNS
import za.org.congregationassistant.ui.FieldServiceMeetingDialog
import za.org.congregationassistant.ui.FieldServiceMeetingsUiState
import za.org.congregationassistant.ui.GroupTurnBadge
import za.org.congregationassistant.ui.components.AppCard
import za.org.congregationassistant.ui.components.InfoPanel
import za.org.congregationassistant.ui.components.InfoPanelSeverity
import za.org.congregationassistant.ui.components.LoadErrorPanel
import za.org.congregationassistant.ui.components.SectionHeading
import za.org.congregationassistant.ui.components.SelectableChoiceRow
import za.org.congregationassistant.ui.components.StatusBadge
import za.org.congregationassistant.ui.components.StatusKind
import za.org.congregationassistant.ui.groupTurnBadge
import za.org.congregationassistant.ui.theme.Dimens

internal const val WHOSE_TURN_DIALOG_TAG = "field-service-whose-turn-dialog"
internal const val WHOSE_TURN_LIST_TAG = "field-service-whose-turn-list"
internal const val WHOSE_TURN_RESULT_TAG = "field-service-whose-turn-result"
internal const val WHOSE_TURN_CLOSE_TAG = "field-service-whose-turn-close"
internal const val GROUP_TURN_ROW_TAG_PREFIX = "field-service-group-turn-row-"

/** The tag of one date's card in Whose turn. */
internal fun whoseTurnDateTag(meeting: FieldServiceMeeting): String = "whose-turn-date:${meeting.key}"

// ---- On the page ------------------------------------------------------------------------

/** Which groups take turns, and who goes next, on the card of their repeating meeting. */
@Composable
internal fun GroupTurnsLines(turns: FieldServiceGroupTurns) {
    if (turns.groups.isEmpty()) {
        Text(NO_GROUP_TURNS_MESSAGE, style = MaterialTheme.typography.bodyLarge)
        return
    }
    Text(groupTurnsLine(turns.groups), style = MaterialTheme.typography.bodyLarge)
    nextGroupTurnLine(turns)?.let { Text(it, style = MaterialTheme.typography.bodyLarge) }
}

/** "Whose turn" on a repeating meeting: for everyone who sees the meeting, as it only shows the turns. */
@Composable
internal fun WhoseTurnButton(meetingName: String, enabled: Boolean, onClick: () -> Unit) {
    TextButton(
        onClick = onClick,
        enabled = enabled,
        modifier = Modifier
            .heightIn(min = Dimens.minTouchTarget)
            .semantics { contentDescription = "$WHOSE_TURN_LABEL: $meetingName" },
    ) { Text(WHOSE_TURN_LABEL) }
}

/** What else is said of a date of groups that take turns: the week's events, and whose turn it was when another group goes. */
@Composable
internal fun GroupTurnNotes(meeting: FieldServiceMeeting) {
    groupTurnNotes(meeting).forEach { note ->
        Text(note, style = MaterialTheme.typography.bodyMedium, color = MaterialTheme.colorScheme.onSurfaceVariant)
    }
}

/** The badge of a date of groups that take turns, when it has one. */
@Composable
internal fun GroupTurnDateBadge(meeting: FieldServiceMeeting) {
    when (groupTurnBadge(meeting)) {
        GroupTurnBadge.SKIPPED -> StatusBadge(kind = StatusKind.Cancelled, label = GROUP_TURN_SKIPPED_BADGE)
        GroupTurnBadge.CHANGED -> StatusBadge(kind = StatusKind.NeedsReview, label = CHANGED_FOR_DATE_BADGE)
        null -> Unit
    }
}

// ---- Whose turn -------------------------------------------------------------------------

/**
 * "Whose turn": who goes on each coming date of [arrangement], whose groups take turns, with what
 * can be done to the date ([canChange]; anyone else only reads them). The turns are WordPress's.
 *
 * An action opens its own dialog in this one's place, and this one shows again once that is done
 * or closed ([FieldServiceMeetingsUiState.returnTo]). The host keeps [listState] meanwhile, so the
 * list is still where it was scrolled to.
 */
@Composable
internal fun WhoseTurnDialog(
    arrangement: FieldServiceArrangement,
    state: FieldServiceMeetingsUiState,
    canChange: Boolean,
    listState: LazyListState,
    onOpen: (FieldServiceMeetingDialog) -> Unit,
    onRefresh: () -> Unit,
    onDismiss: () -> Unit,
) {
    // Nothing is typed here, but this window is as high as the screen, so the card can be a part
    // of it and keeps its size when what was done is said below the list or goes away.
    FormDialog(onDismissRequest = onDismiss, usePlatformDefaultWidth = false) {
        WhoseTurnCard(
            arrangement = arrangement,
            state = state,
            canChange = canChange,
            listState = listState,
            onOpen = onOpen,
            onRefresh = onRefresh,
            onDismiss = onDismiss,
        )
    }
}

/** What [WhoseTurnDialog] shows. */
@Composable
internal fun WhoseTurnCard(
    arrangement: FieldServiceArrangement,
    state: FieldServiceMeetingsUiState,
    canChange: Boolean,
    listState: LazyListState,
    onOpen: (FieldServiceMeetingDialog) -> Unit,
    onRefresh: () -> Unit,
    onDismiss: () -> Unit,
) {
    val dates = arrangement.groupTurns?.dates.orEmpty()
    Surface(
        modifier = Modifier.fillMaxWidth(0.94f).fillMaxHeight(0.92f).testTag(WHOSE_TURN_DIALOG_TAG),
        shape = MaterialTheme.shapes.extraLarge,
        tonalElevation = 6.dp,
    ) {
        BoxWithConstraints {
            // In landscape at large text the result below the list must leave the list room.
            val resultMaxHeight = minOf(200.dp, maxHeight / 3)
            Column(
                modifier = Modifier.padding(Dimens.cardPaddingLarge),
                verticalArrangement = Arrangement.spacedBy(Dimens.spaceMd),
            ) {
                LazyColumn(
                    state = listState,
                    modifier = Modifier.fillMaxWidth().weight(1f).testTag(WHOSE_TURN_LIST_TAG),
                    verticalArrangement = Arrangement.spacedBy(Dimens.spaceMd),
                ) {
                    item(key = "title") {
                        Text(
                            WHOSE_TURN_LABEL,
                            style = MaterialTheme.typography.titleLarge,
                            modifier = Modifier.semantics { heading() },
                        )
                    }
                    item(key = "meeting") {
                        Column(verticalArrangement = Arrangement.spacedBy(Dimens.spaceXs)) {
                            Text("${arrangement.whenLabel()} · ${arrangement.locationLabel}", style = MaterialTheme.typography.bodyLarge)
                            if (canChange) {
                                Text(whoseTurnHelp(arrangement.repeat), style = MaterialTheme.typography.bodyMedium)
                            } else {
                                MeetingReadOnlyLine(groupsTakeTurns = true)
                            }
                        }
                    }
                    if (dates.isEmpty()) {
                        item(key = "none") { Text(NO_GROUP_TURNS_MESSAGE, style = MaterialTheme.typography.bodyLarge) }
                    }
                    items(dates, key = { "turn:${it.key}" }) { meeting ->
                        WhoseTurnDate(
                            meeting = meeting,
                            canChange = canChange,
                            // After an action these are the turns from before it until the reload is in.
                            enabled = !state.saving && !state.loading,
                            onOpen = onOpen,
                        )
                    }
                }
                WhoseTurnResult(state = state, maxHeight = resultMaxHeight, onRefresh = onRefresh)
                Row(modifier = Modifier.fillMaxWidth(), horizontalArrangement = Arrangement.End) {
                    TextButton(
                        onClick = onDismiss,
                        modifier = Modifier.heightIn(min = Dimens.minTouchTarget).testTag(WHOSE_TURN_CLOSE_TAG),
                    ) { Text("Close") }
                }
            }
        }
    }
}

/** One date in Whose turn: who goes, or why nobody does, and its buttons. */
@Composable
private fun WhoseTurnDate(
    meeting: FieldServiceMeeting,
    canChange: Boolean,
    enabled: Boolean,
    onOpen: (FieldServiceMeetingDialog) -> Unit,
) {
    AppCard(
        modifier = Modifier.testTag(whoseTurnDateTag(meeting)),
        verticalArrangement = Arrangement.spacedBy(Dimens.spaceXs),
    ) {
        Text(meeting.dateAndTime(), style = MaterialTheme.typography.titleMedium, modifier = Modifier.semantics { heading() })
        Text(groupTurnText(meeting), style = MaterialTheme.typography.bodyLarge)
        GroupTurnNotes(meeting)
        GroupTurnDateBadge(meeting)
        if (canChange) {
            FlowRow(
                modifier = Modifier.fillMaxWidth(),
                horizontalArrangement = Arrangement.spacedBy(Dimens.spaceSm),
            ) {
                DateActionButtons(meeting = meeting, enabled = enabled, onOpen = onOpen)
            }
        }
    }
}

/**
 * What was just done from Whose turn, what went wrong with it, and that the turns could not be
 * loaded again: below the list, in view whatever it is scrolled to, as the page's own words are
 * behind this dialog. It scrolls by itself when it is long.
 */
@Composable
private fun WhoseTurnResult(state: FieldServiceMeetingsUiState, maxHeight: Dp, onRefresh: () -> Unit) {
    // The room for it is always there, so the list does not move when the reload starts and ends.
    Box(modifier = Modifier.fillMaxWidth().heightIn(min = Dimens.spaceXs)) {
        if (state.loading) {
            LinearProgressIndicator(
                modifier = Modifier.fillMaxWidth().semantics { contentDescription = LOADING_FIELD_SERVICE_MEETINGS_TEXT },
            )
        }
    }
    if (state.turnNotice == null && state.dialogError == null && state.loadError == null) return
    Column(
        modifier = Modifier
            .fillMaxWidth()
            .heightIn(max = maxHeight)
            .verticalScroll(rememberScrollState())
            .testTag(WHOSE_TURN_RESULT_TAG),
        verticalArrangement = Arrangement.spacedBy(Dimens.spaceSm),
    ) {
        state.dialogError?.let { InfoPanel(title = NOT_DONE_TITLE, message = it, severity = InfoPanelSeverity.Error, live = true) }
        state.turnNotice?.let { InfoPanel(message = it, severity = InfoPanelSeverity.Success, live = true) }
        state.loadError?.let {
            LoadErrorPanel(title = FIELD_SERVICE_MEETINGS_LOAD_ERROR_TITLE, message = it, loading = state.loading, onRetry = onRefresh)
        }
    }
}

// ---- Skipping a turn --------------------------------------------------------------------

/**
 * The question before a date is skipped: whether its group goes on the next date instead (chosen
 * when it opens) or misses its turn. [onConfirm] gets true for the first.
 */
@Composable
internal fun SkipTurnDialog(
    meeting: FieldServiceMeeting,
    question: SkipTurnQuestion,
    saving: Boolean,
    error: String?,
    onConfirm: (turnMovesOn: Boolean) -> Unit,
    onDismiss: () -> Unit,
) {
    // The choice belongs to the date: kept when Android closed the app in the background, it is
    // never found again in the question about another date.
    key("skip-turn:${meeting.key}") {
        var movesOn by rememberSaveable { mutableStateOf(true) }
        AlertDialog(
            onDismissRequest = { if (!saving) onDismiss() },
            modifier = Modifier.testTag(FIELD_SERVICE_MEETING_CONFIRM_DIALOG_TAG),
            properties = secureDialogProperties(),
            text = {
                SecureDialogWindow()
                ScrollingDialogBody(problem = error, problemTitle = NOT_DONE_TITLE, title = question.title) {
                    questionAbout(meeting, question.title).forEach { line ->
                        Text(line, style = MaterialTheme.typography.bodyMedium)
                    }
                    SectionHeading(question.heading)
                    Column(modifier = Modifier.selectableGroup()) {
                        SelectableChoiceRow(
                            title = question.movesOn,
                            explanation = question.hint,
                            selected = movesOn,
                            enabled = !saving,
                            onSelect = { movesOn = true },
                        )
                        SelectableChoiceRow(
                            title = question.misses,
                            explanation = null,
                            selected = !movesOn,
                            enabled = !saving,
                            onSelect = { movesOn = false },
                        )
                    }
                    Text(question.seen, style = MaterialTheme.typography.bodyMedium)
                }
            },
            confirmButton = {
                QuestionConfirmButton(label = question.confirmLabel, destructive = true, saving = saving) { onConfirm(movesOn) }
            },
            dismissButton = { TextButton(onClick = onDismiss, enabled = !saving) { Text("Cancel") } },
        )
    }
}

// ---- In the form ------------------------------------------------------------------------

/**
 * What is said about the list of [turns] groups before it is saved, with [left] groups that could
 * still be added: that it is too short, or that it is full.
 */
internal fun groupTurnsListNote(turns: Int, left: Int): String? =
    GROUP_TURNS_LIST_PROBLEM.takeIf { turns < MIN_GROUP_TURNS || (turns >= MAX_GROUP_TURNS && left > 0) }

/**
 * The groups that take turns, in order: each can be moved up or down or removed with its own
 * buttons, and the others of [groups] added, as in the editor of the brothers who take turns.
 */
@Composable
internal fun GroupTurnsEditor(
    turns: List<Int>,
    /** Every group that can take a turn now. */
    groups: List<FieldServiceMeetingGroup>,
    /** The groups as saved, so one that can't be chosen any more keeps its name. */
    stored: List<FieldServiceMeetingGroup>,
    repeat: FieldServiceRepeat,
    enabled: Boolean,
    onChange: (List<Int>) -> Unit,
) {
    Text(groupTurnsExplanation(repeat), style = MaterialTheme.typography.bodyMedium)
    SectionHeading(GROUP_TURNS_ORDER_HEADING)
    val rows = groupTurnRows(turns, groups, stored)
    rows.forEachIndexed { index, group ->
        key(group.id) {
            TurnOrderRow(
                index = index,
                lastIndex = rows.lastIndex,
                name = group.name,
                tagPrefix = GROUP_TURN_ROW_TAG_PREFIX,
                enabled = enabled,
                onMove = { by -> onChange(movedInRotation(turns, index, by)) },
                onRemove = { onChange(turns.filterNot { it == group.id }) },
            )
        }
    }
    val left = groups.filterNot { it.id in turns }
    groupTurnsListNote(turns.size, left.size)?.let { Text(it, style = MaterialTheme.typography.bodyMedium) }
    if (left.isEmpty() || turns.size >= MAX_GROUP_TURNS) return
    SectionHeading(GROUP_TURNS_ADD_LABEL)
    left.forEach { group ->
        key("add:${group.id}") {
            TurnAddRow(name = group.name, enabled = enabled) { onChange(addedToGroupTurns(turns, group.id)) }
        }
    }
}

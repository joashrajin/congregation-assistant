package za.org.congregationassistant.ui.screens

import androidx.compose.foundation.layout.Arrangement
import androidx.compose.foundation.layout.Column
import androidx.compose.foundation.layout.PaddingValues
import androidx.compose.foundation.layout.Row
import androidx.compose.foundation.layout.fillMaxSize
import androidx.compose.foundation.layout.fillMaxWidth
import androidx.compose.foundation.layout.heightIn
import androidx.compose.foundation.lazy.LazyColumn
import androidx.compose.foundation.lazy.items
import androidx.compose.foundation.text.KeyboardOptions
import androidx.compose.material3.Button
import androidx.compose.material3.MaterialTheme
import androidx.compose.material3.OutlinedTextField
import androidx.compose.material3.Text
import androidx.compose.material3.TextButton
import androidx.compose.runtime.Composable
import androidx.compose.runtime.LaunchedEffect
import androidx.compose.runtime.getValue
import androidx.compose.runtime.key
import androidx.compose.runtime.mutableStateOf
import androidx.compose.runtime.remember
import androidx.compose.runtime.rememberUpdatedState
import androidx.compose.runtime.saveable.rememberSaveable
import androidx.compose.runtime.setValue
import androidx.compose.ui.Modifier
import androidx.compose.ui.platform.LocalDensity
import androidx.compose.ui.platform.testTag
import androidx.compose.ui.semantics.heading
import androidx.compose.ui.semantics.semantics
import androidx.compose.ui.text.input.KeyboardType
import java.time.LocalDate
import za.org.congregationassistant.data.AttendanceCounts
import za.org.congregationassistant.data.AttendanceEntryDays
import za.org.congregationassistant.data.AttendanceMeeting
import za.org.congregationassistant.data.AttendanceMeetingInput
import za.org.congregationassistant.data.MAX_ATTENDANCE_COUNT
import za.org.congregationassistant.data.MAX_ATTENDANCE_SKIP_REASON_CODE_POINTS
import za.org.congregationassistant.data.MemorialOfYear
import za.org.congregationassistant.ui.AttendanceGraphUiState
import za.org.congregationassistant.ui.AttendanceGraphView
import za.org.congregationassistant.ui.components.AppCard
import za.org.congregationassistant.ui.components.AppPullToRefreshBox
import za.org.congregationassistant.ui.components.InfoPanel
import za.org.congregationassistant.ui.components.InfoPanelSeverity
import za.org.congregationassistant.ui.components.LoadErrorPanel
import za.org.congregationassistant.ui.components.StatusBadge
import za.org.congregationassistant.ui.components.StatusKind
import za.org.congregationassistant.ui.components.ToggleRow
import za.org.congregationassistant.ui.theme.Dimens
import za.org.congregationassistant.ui.theme.accessibleOutlinedTextFieldColors

internal const val ATTENDANCE_PULL_TO_REFRESH_TAG = "attendance-pull-to-refresh"
internal const val ATTENDANCE_SAVE_TAG = "attendance-save"
internal const val ATTENDANCE_DISCARD_TAG = "attendance-discard"
internal const val ATTENDANCE_WEEK_TAG = "attendance-week"

/**
 * Midweek and weekend headcounts one week at a time, like the Schedule page:
 * ‹ › or a swipe moves between weeks, and Save sends that week's changes.
 * What is typed stays until it is saved or discarded, also on another screen.
 * Where the plugin has them, Record | Graph at the top switches to the
 * attendance graphs (see [attendanceGraphItems]). A hall attendant or sound
 * operator ([entryDays]) only fills in the counts of this week and last week.
 */
@Composable
fun AttendanceScreen(
    weekStart: LocalDate,
    currentWeekStart: LocalDate,
    /** The week's meetings, or null while its month is loading. */
    meetings: List<AttendanceMeeting>?,
    loading: Boolean,
    saving: Boolean,
    canWrite: Boolean,
    onRefresh: () -> Unit,
    onSelectWeek: (LocalDate) -> Unit,
    onSave: (List<AttendanceMeetingInput>) -> Unit,
    /** This phone and plugin have the attendance graphs, so Record | Graph shows. */
    graphAvailable: Boolean = false,
    showGraph: Boolean = false,
    onShowGraph: (Boolean) -> Unit = {},
    graph: AttendanceGraphUiState = AttendanceGraphUiState(),
    onSelectGraphView: (AttendanceGraphView) -> Unit = {},
    onSelectServiceYear: (Int) -> Unit = {},
    onSelectRecentMonths: (Int) -> Unit = {},
    /** The plugin keeps the count in person and the count online apart. */
    split: Boolean = false,
    /** The days a hall attendant or sound operator may enter; null for everyone with more access. */
    entryDays: AttendanceEntryDays? = null,
    /** The cards changed and not saved yet, which AppViewModel keeps; null keeps them here (a test on its own). */
    typed: List<EditableMeeting>? = null,
    /** Keeps a card as it was just changed. */
    onType: (EditableMeeting) -> Unit = {},
    /** Forgets what was typed for this week. */
    onDiscard: () -> Unit = {},
    /** The Memorial to open from this week, or null for none; its numbers are read when it is opened. */
    memorial: MemorialOfYear? = null,
    memorialLoading: Boolean = false,
    onOpenMemorial: (Int) -> Unit = {},
) {
    var typedHere by remember(weekStart) { mutableStateOf(emptyList<EditableMeeting>()) }
    val editable = remember(meetings, split, typed ?: typedHere) {
        meetings.orEmpty().toEditable(split, typed ?: typedHere)
    }
    var saveError by remember(weekStart, meetings) { mutableStateOf<String?>(null) }
    val busy = loading || saving
    val unsaved = editable.hasChanges()
    var confirmingDiscard by key(weekStart) { rememberSaveable { mutableStateOf(false) } }
    // Over once nothing is left to discard: it must not come back with the next count typed.
    LaunchedEffect(unsaved) { if (!unsaved) confirmingDiscard = false }
    if (confirmingDiscard && !busy && unsaved) {
        DiscardUnsavedDialog(
            title = "Discard unsaved counts?",
            message = "What you changed for ${scheduleWeekRangeLabel(weekStart)} is not saved yet.",
            onKeepEditing = { confirmingDiscard = false },
            onDiscard = {
                confirmingDiscard = false
                saveError = null
                if (typed == null) typedHere = emptyList() else onDiscard()
            },
        )
    }
    // Unsaved changes stay put: swiping away from them would silently drop them.
    val canLeaveWeek = !busy && !unsaved
    val previousWeek = rememberUpdatedState<() -> Unit> {
        if (canLeaveWeek) onSelectWeek(weekStart.minusWeeks(1))
    }
    val nextWeek = rememberUpdatedState<() -> Unit> {
        if (canLeaveWeek) onSelectWeek(weekStart.plusWeeks(1))
    }
    val graphShown = graphAvailable && showGraph

    AppPullToRefreshBox(
        isRefreshing = if (graphShown) graph.loading else loading,
        onRefresh = {
            if (graphShown) {
                if (!graph.loading) onRefresh()
            } else if (!busy) {
                onRefresh()
            }
        },
        modifier = Modifier
            .fillMaxSize()
            .testTag(ATTENDANCE_PULL_TO_REFRESH_TAG),
    ) {
        // Graph is offered only while the week has no unsaved counts, so switching never drops any.
        if (graphShown) {
            LazyColumn(
                // No week swipe here: a sideways drag over the graph changes nothing.
                modifier = Modifier
                    .fillMaxSize()
                    .testTag(ATTENDANCE_GRAPH_TAG),
                contentPadding = PaddingValues(
                    horizontal = Dimens.screenPadding,
                    vertical = Dimens.screenPaddingVertical,
                ),
                verticalArrangement = Arrangement.spacedBy(Dimens.listSpacing),
            ) {
                item(key = "attendance-mode") {
                    AttendanceModeSwitch(showGraph = true, graphEnabled = true, onShowGraph = onShowGraph)
                }
                attendanceGraphItems(
                    graph = graph,
                    onSelectView = onSelectGraphView,
                    onSelectServiceYear = onSelectServiceYear,
                    onSelectRecentMonths = onSelectRecentMonths,
                    onRetry = onRefresh,
                )
            }
        } else {
            LazyColumn(
                modifier = Modifier
                    .fillMaxSize()
                    .weekSwipe(previousWeek, nextWeek)
                    .testTag(ATTENDANCE_WEEK_TAG),
                contentPadding = PaddingValues(
                    horizontal = Dimens.screenPadding,
                    vertical = Dimens.screenPaddingVertical,
                ),
                verticalArrangement = Arrangement.spacedBy(Dimens.listSpacing),
            ) {
                if (graphAvailable) {
                    item {
                        AttendanceModeSwitch(showGraph = false, graphEnabled = canLeaveWeek, onShowGraph = onShowGraph)
                    }
                }
                item {
                    ScheduleWeekFilterCard(
                        selectedWeekStart = weekStart,
                        currentWeekStart = currentWeekStart,
                        showAllWeeks = false,
                        // Attendance has no edge (any week WordPress accepts), except for an attendant.
                        bounds = when {
                            !canLeaveWeek -> ScheduleWeekBounds(weekStart, weekStart)
                            entryDays != null ->
                                ScheduleWeekBounds(scheduleWeekStart(entryDays.from), scheduleWeekStart(entryDays.to))
                            else -> ATTENDANCE_WEEK_BOUNDS
                        },
                        onSelectedWeekChange = onSelectWeek,
                        onShowCurrentWeek = { if (canLeaveWeek) onSelectWeek(currentWeekStart) },
                        onShowAllWeeks = null,
                    )
                }
                if (entryDays != null) {
                    item {
                        Text(
                            "You can fill an empty box and correct a count you entered yourself. " +
                                "Leave a box empty if you do not know its count.",
                            style = MaterialTheme.typography.bodyMedium,
                            color = MaterialTheme.colorScheme.onSurfaceVariant,
                        )
                    }
                }
                if (!busy && unsaved) {
                    item {
                        Text(
                            if (graphAvailable) {
                                "Save or discard this week's changes before moving to another week or opening the graph."
                            } else {
                                "Save or discard this week's changes before moving to another week."
                            },
                            style = MaterialTheme.typography.bodyMedium,
                            color = MaterialTheme.colorScheme.onSurfaceVariant,
                        )
                    }
                }
                when {
                    meetings == null -> item {
                        if (loading) {
                            InfoPanel(
                                message = "Loading attendance…",
                                severity = InfoPanelSeverity.Info,
                            )
                        } else {
                            LoadErrorPanel(
                                title = "Attendance unavailable",
                                message = "Couldn’t load attendance for this week. Check your connection and try again.",
                                loading = false,
                                onRetry = onRefresh,
                            )
                        }
                    }
                    editable.isEmpty() -> item {
                        InfoPanel(
                            title = if (entryDays == null) "No meetings this week" else "No meeting to enter yet",
                            message = if (entryDays == null) {
                                "There are no meetings to record for ${scheduleWeekRangeLabel(weekStart)}."
                            } else {
                                "A meeting appears here on the day it is held."
                            },
                            severity = InfoPanelSeverity.Info,
                        )
                    }
                    else -> {
                        items(editable, key = { "${it.meeting.kind}:${it.meeting.weekStart}" }) { item ->
                            AttendanceMeetingCard(
                                item = item,
                                enabled = canWrite && !busy,
                                attendant = entryDays != null,
                                onChange = { card ->
                                    if (typed == null) typedHere = typedHere.withTyped(card) else onType(card)
                                },
                            )
                        }
                        if (canWrite) {
                            saveError?.let { message ->
                                item {
                                    InfoPanel(
                                        title = "Could not save",
                                        message = message,
                                        severity = InfoPanelSeverity.Error,
                                        live = true,
                                    )
                                }
                            }
                            item {
                                Button(
                                    onClick = {
                                        val validation = editable.validateForSave()
                                        if (validation.error != null) {
                                            saveError = validation.error
                                        } else {
                                            saveError = null
                                            onSave(validation.inputs)
                                        }
                                    },
                                    enabled = !busy && unsaved,
                                    modifier = Modifier
                                        .fillMaxWidth()
                                        .heightIn(min = Dimens.buttonHeight)
                                        .testTag(ATTENDANCE_SAVE_TAG),
                                ) {
                                    Text(if (saving) "Saving…" else "Save attendance")
                                }
                            }
                            // Leaving the page keeps what was typed, so this is the way to be rid of it.
                            if (!busy && unsaved) {
                                item {
                                    TextButton(
                                        onClick = { confirmingDiscard = true },
                                        modifier = Modifier
                                            .fillMaxWidth()
                                            .heightIn(min = Dimens.minTouchTarget)
                                            .testTag(ATTENDANCE_DISCARD_TAG),
                                    ) {
                                        Text("Discard changes")
                                    }
                                }
                            }
                        } else {
                            item {
                                InfoPanel(
                                    title = "Read-only",
                                    message = "This phone may view attendance but not change it.",
                                    severity = InfoPanelSeverity.Info,
                                )
                            }
                        }
                    }
                }
                // Below the week's own Save: the Memorial is saved in its dialog.
                if (meetings != null && memorial != null) {
                    item(key = "memorial") {
                        MemorialCard(memorial, enabled = !busy, opening = memorialLoading, onOpen = { onOpenMemorial(memorial.year) })
                    }
                }
            }
        }
    }
}

/** Any week WordPress accepts attendance for. */
private val ATTENDANCE_WEEK_BOUNDS = ScheduleWeekBounds(
    first = scheduleWeekStart(LocalDate.of(2000, 1, 10)),
    last = scheduleWeekStart(LocalDate.of(2200, 12, 20)),
)

@Composable
private fun AttendanceMeetingCard(
    item: EditableMeeting,
    enabled: Boolean,
    /** Only the counts still empty, or entered by this person, are open; WordPress locks the rest. */
    attendant: Boolean,
    onChange: (EditableMeeting) -> Unit,
) {
    val meeting = item.meeting
    AppCard {
        Text(
            attendanceMeetingTitle(meeting),
            style = MaterialTheme.typography.titleMedium,
            modifier = Modifier.semantics { heading() },
        )
        Text(
            friendlyDate(meeting.date),
            style = MaterialTheme.typography.bodyMedium,
            color = MaterialTheme.colorScheme.onSurfaceVariant,
        )
        if (meeting.circuitVisit) {
            StatusBadge(kind = StatusKind.Today, label = "Circuit overseer visit this week.")
        }
        if (meeting.automaticSkip && meeting.attendance == null) {
            StatusBadge(
                kind = StatusKind.Neutral,
                label = "Not held" + (meeting.automaticReason?.let { ": $it" } ?: ""),
            )
        }
        if (attendant && (meeting.skipped || meeting.isTotalOnly())) {
            Text(
                if (meeting.skipped) "No meeting held." else "Total: ${meeting.attendance}",
                style = MaterialTheme.typography.titleSmall,
            )
            AttendanceNote("Only an elder, the Secretary or the Coordinator can change this.")
            return@AppCard
        }
        if (item.split) {
            CountPair { countModifier ->
                CountField(
                    label = "In person",
                    value = item.inPerson,
                    enabled = enabled && !item.skipped && !meeting.inPersonLocked,
                    onValueChange = { onChange(item.copy(inPerson = it)) },
                    modifier = countModifier,
                )
                CountField(
                    label = "Online",
                    value = item.online,
                    enabled = enabled && !item.skipped && !meeting.onlineLocked,
                    onValueChange = { onChange(item.copy(online = it)) },
                    modifier = countModifier,
                )
            }
            meeting.lockText()?.let { AttendanceNote(it) }
            item.counts().attendance?.let { total ->
                Text("Total: $total", style = MaterialTheme.typography.titleSmall)
                if (enabled && item.inPerson.isBlank() && item.online.isBlank()) {
                    AttendanceNote("It was entered as one number. Counts entered here replace it.")
                }
            }
            item.missingCount()?.let { AttendanceNote(it) }
        } else {
            CountField(
                label = "People present",
                value = item.attendance,
                enabled = enabled && !item.skipped,
                onValueChange = { onChange(item.copy(attendance = it)) },
                modifier = Modifier.fillMaxWidth(),
            )
        }
        if (attendant) return@AppCard
        ToggleRow(
            title = "No meeting held",
            explanation = null,
            checked = item.skipped,
            enabled = enabled,
            onCheckedChange = { onChange(item.withSkipped(it)) },
        )
        if (item.skipped) {
            OutlinedTextField(
                value = item.skipReason,
                onValueChange = {
                    onChange(item.copy(skipReason = it.take(MAX_ATTENDANCE_SKIP_REASON_CODE_POINTS)))
                },
                enabled = enabled,
                label = { Text("Reason (optional)") },
                modifier = Modifier.fillMaxWidth(),
            )
        }
    }
}

/** Two counts beside each other; under each other with large text, where "In person" broke into two lines. */
@Composable
internal fun CountPair(content: @Composable (Modifier) -> Unit) {
    if (LocalDensity.current.fontScale >= 1.5f) {
        Column(verticalArrangement = Arrangement.spacedBy(Dimens.spaceXs)) { content(Modifier.fillMaxWidth()) }
    } else {
        Row(horizontalArrangement = Arrangement.spacedBy(Dimens.listSpacing)) { content(Modifier.weight(1f)) }
    }
}

@Composable
internal fun CountField(
    label: String,
    value: String,
    enabled: Boolean,
    onValueChange: (String) -> Unit,
    modifier: Modifier = Modifier,
) {
    OutlinedTextField(
        value = value,
        onValueChange = { onValueChange(attendanceDigits(it)) },
        enabled = enabled,
        label = { Text(label) },
        keyboardOptions = KeyboardOptions(keyboardType = KeyboardType.Number),
        singleLine = true,
        // A count somebody else entered is closed, but still there to be read.
        colors = accessibleOutlinedTextFieldColors(),
        modifier = modifier,
    )
}

/** What a count's box keeps of the text typed: digits only, and no zeros in front, so 098 is 98. */
internal fun attendanceDigits(text: String): String =
    text.filter(Char::isDigit).replace(Regex("^0+(?=\\d)"), "").take(MAX_ATTENDANCE_DIGITS)

@Composable
internal fun AttendanceNote(text: String) {
    Text(
        text,
        style = MaterialTheme.typography.bodyMedium,
        color = MaterialTheme.colorScheme.onSurfaceVariant,
    )
}

internal fun attendanceMeetingTitle(meeting: AttendanceMeeting): String =
    if (meeting.kind == "weekend") "Weekend meeting" else "Midweek meeting"

private const val MAX_ATTENDANCE_DIGITS = 4

data class EditableMeeting(
    val meeting: AttendanceMeeting,
    /** The one count of a plugin before 0.1.307; with [split] the two below. */
    val attendance: String,
    val skipped: Boolean,
    val skipReason: String,
    val split: Boolean = false,
    val inPerson: String = "",
    val online: String = "",
    /** The card before "No meeting held" was ticked, for when the tick is taken back. */
    val beforeSkip: EditableMeeting? = null,
)

/** What was typed so far, with [card] as it is now; a card that says what WordPress has is nothing typed. */
internal fun List<EditableMeeting>.withTyped(card: EditableMeeting): List<EditableMeeting> {
    val others = filterNot { it.meeting.kind == card.meeting.kind && it.meeting.weekStart == card.meeting.weekStart }
    return if (card == card.meeting.toEditable(card.split)) others else others + card
}

/** Whether WordPress has a total but neither count, as every one saved before plugin 0.1.307. */
internal fun AttendanceMeeting.isTotalOnly(): Boolean =
    attendance != null && inPersonAttendance == null && onlineAttendance == null

internal fun AttendanceMeeting.toEditable(split: Boolean = false): EditableMeeting = EditableMeeting(
    meeting = this,
    attendance = attendance?.toString().orEmpty(),
    skipped = manualSkip,
    skipReason = skipReason.orEmpty(),
    split = split,
    inPerson = inPersonAttendance?.toString().orEmpty(),
    online = onlineAttendance?.toString().orEmpty(),
)

/**
 * The week's cards. A meeting WordPress still has as it was keeps what was [typed] on its card:
 * a week can fall in two months, and a refusal of one must not drop the count typed for it.
 */
internal fun List<AttendanceMeeting>.toEditable(split: Boolean, typed: List<EditableMeeting>): List<EditableMeeting> =
    map { meeting ->
        typed.firstOrNull { it.meeting == meeting && it.split == split } ?: meeting.toEditable(split)
    }

internal fun EditableMeeting.withSkipped(skipped: Boolean): EditableMeeting =
    if (skipped) {
        copy(skipped = true, attendance = "", inPerson = "", online = "", beforeSkip = this)
    } else {
        beforeSkip ?: copy(skipped = false)
    }

/**
 * What the card says, as WordPress stores it. With both boxes empty an old total stays: a digit
 * typed and taken back must not delete it.
 */
internal fun EditableMeeting.counts(): AttendanceCounts {
    val inPersonCount = inPerson.toIntOrNull().takeIf { split }
    val onlineCount = online.toIntOrNull().takeIf { split }
    return AttendanceCounts(
        attendance = when {
            !split -> attendance.toIntOrNull()
            inPersonCount != null || onlineCount != null -> (inPersonCount ?: 0) + (onlineCount ?: 0)
            !skipped && meeting.isTotalOnly() -> meeting.attendance
            else -> null
        },
        inPersonAttendance = inPersonCount,
        onlineAttendance = onlineCount,
        skipped = skipped,
        skipReason = skipReason.trim().takeIf { skipped && it.isNotEmpty() },
    )
}

/** Why an attendant cannot change a count, or null when both are open to them. */
internal fun AttendanceMeeting.lockText(): String? = when {
    inPersonLocked && onlineLocked -> "Both counts were entered by someone else, so you cannot change them."
    inPersonLocked -> "In person was entered by someone else, so you cannot change it."
    onlineLocked -> "Online was entered by someone else, so you cannot change it."
    else -> null
}

/**
 * The one count still missing on a card. Online is missed only where people have been counted
 * online recently; in person always, so an Online 0 on its own is not taken for a full count.
 */
internal fun EditableMeeting.missingCount(): String? {
    val counts = counts()
    return when {
        counts.inPersonAttendance == null && counts.onlineAttendance != null -> "In person not entered yet"
        counts.inPersonAttendance != null && counts.onlineAttendance == null && meeting.onlineExpected ->
            "Online not entered yet"
        else -> null
    }
}

internal data class AttendanceSaveValidation(
    val inputs: List<AttendanceMeetingInput>,
    val error: String?,
)

private fun EditableMeeting.isChanged(): Boolean = copy(beforeSkip = null) != meeting.toEditable(split)

internal fun List<EditableMeeting>.hasChanges(): Boolean = any { it.isChanged() }

/** Only meetings the user changed are sent; a changed meeting with no count and no skip clears its entry. */
internal fun List<EditableMeeting>.validateForSave(): AttendanceSaveValidation {
    val inputs = mutableListOf<AttendanceMeetingInput>()
    for (item in this) {
        if (!item.isChanged()) continue
        val label = "${attendanceMeetingTitle(item.meeting).lowercase()} on ${friendlyDate(item.meeting.date)}"
        val typed = if (item.split) listOf(item.inPerson, item.online) else listOf(item.attendance)
        if (typed.any { it.isNotBlank() && it.toIntOrNull()?.takeIf { count -> count in 0..MAX_ATTENDANCE_COUNT } == null }) {
            return AttendanceSaveValidation(emptyList(), "Check the attendance for the $label.")
        }
        val counts = item.counts()
        if ((counts.attendance ?: 0) > MAX_ATTENDANCE_COUNT) {
            return AttendanceSaveValidation(
                emptyList(),
                "In person and online together cannot be more than $MAX_ATTENDANCE_COUNT for the $label.",
            )
        }
        if (item.skipped && counts.attendance != null) {
            return AttendanceSaveValidation(
                emptyList(),
                "The $label cannot be both held and skipped. Clear the count or the skip.",
            )
        }
        val reason = counts.skipReason.orEmpty()
        if (reason.codePointCount(0, reason.length) > MAX_ATTENDANCE_SKIP_REASON_CODE_POINTS) {
            return AttendanceSaveValidation(emptyList(), "The reason for the $label is too long.")
        }
        inputs.add(
            AttendanceMeetingInput(
                kind = item.meeting.kind,
                weekStart = item.meeting.weekStart,
                attendance = counts.attendance,
                skipped = item.skipped,
                skipReason = reason,
                inPersonAttendance = counts.inPersonAttendance,
                onlineAttendance = counts.onlineAttendance,
                expected = item.meeting.toEditable(split = true).counts().takeIf { item.split },
            ),
        )
    }
    if (inputs.isEmpty()) {
        return AttendanceSaveValidation(emptyList(), "No changes to save.")
    }
    if (inputs.size > MAX_ATTENDANCE_BATCH) {
        return AttendanceSaveValidation(emptyList(), "Too many meetings changed at once. Save in smaller batches.")
    }
    return AttendanceSaveValidation(inputs, null)
}

private const val MAX_ATTENDANCE_BATCH = 20

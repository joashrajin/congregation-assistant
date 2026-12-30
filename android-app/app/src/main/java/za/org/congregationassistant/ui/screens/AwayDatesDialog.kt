package za.org.congregationassistant.ui.screens

import androidx.compose.foundation.layout.Arrangement
import androidx.compose.foundation.layout.BoxWithConstraints
import androidx.compose.foundation.layout.Column
import androidx.compose.foundation.layout.Row
import androidx.compose.foundation.layout.fillMaxHeight
import androidx.compose.foundation.layout.fillMaxWidth
import androidx.compose.foundation.layout.heightIn
import androidx.compose.foundation.layout.padding
import androidx.compose.foundation.lazy.LazyColumn
import androidx.compose.foundation.lazy.items
import androidx.compose.foundation.relocation.BringIntoViewRequester
import androidx.compose.foundation.relocation.bringIntoViewRequester
import androidx.compose.foundation.rememberScrollState
import androidx.compose.foundation.selection.selectableGroup
import androidx.compose.foundation.verticalScroll
import androidx.compose.material3.AlertDialog
import androidx.compose.material3.Button
import androidx.compose.material3.CircularProgressIndicator
import androidx.compose.material3.MaterialTheme
import androidx.compose.material3.OutlinedButton
import androidx.compose.material3.OutlinedTextField
import androidx.compose.material3.Surface
import androidx.compose.material3.Text
import androidx.compose.material3.TextButton
import androidx.compose.runtime.Composable
import androidx.compose.runtime.LaunchedEffect
import androidx.compose.runtime.Stable
import androidx.compose.runtime.getValue
import androidx.compose.runtime.mutableIntStateOf
import androidx.compose.runtime.mutableStateOf
import androidx.compose.runtime.remember
import androidx.compose.runtime.saveable.Saver
import androidx.compose.runtime.saveable.listSaver
import androidx.compose.runtime.saveable.rememberSaveable
import androidx.compose.runtime.setValue
import androidx.compose.ui.Alignment
import androidx.compose.ui.Modifier
import androidx.compose.ui.platform.testTag
import androidx.compose.ui.semantics.contentDescription
import androidx.compose.ui.semantics.heading
import androidx.compose.ui.semantics.semantics
import androidx.compose.ui.unit.Dp
import androidx.compose.ui.unit.dp
import java.time.LocalDate
import java.time.format.DateTimeFormatter
import java.time.temporal.ChronoUnit
import java.util.Locale
import za.org.congregationassistant.data.AwayDates
import za.org.congregationassistant.data.AwayPeriod
import za.org.congregationassistant.data.AwayPeriodRequest
import za.org.congregationassistant.data.ScheduleTerminology
import za.org.congregationassistant.ui.AwayDatesUiState
import za.org.congregationassistant.ui.components.AppCard
import za.org.congregationassistant.ui.components.ButtonProgressIndicator
import za.org.congregationassistant.ui.components.InfoPanel
import za.org.congregationassistant.ui.components.InfoPanelSeverity
import za.org.congregationassistant.ui.components.SectionHeading
import za.org.congregationassistant.ui.components.SelectableChoiceRow
import za.org.congregationassistant.ui.theme.Dimens

internal const val AWAY_DATES_DIALOG_TAG = "away-dates-dialog"
internal const val AWAY_FIRST_DAY_TAG = "away-first-day"
internal const val AWAY_LAST_DAY_TAG = "away-last-day"
internal const val AWAY_NOTE_TAG = "away-note"
internal const val AWAY_SAVE_TAG = "away-save"
internal const val AWAY_FORM_PROBLEM_TAG = "away-form-problem"
internal const val AWAY_DATES_CLOSE_TAG = "away-dates-close"
internal const val AWAY_REMOVE_CONFIRM_TAG = "away-remove-confirm"
internal const val AWAY_SAVE_RESULT_TAG = "away-save-result"
/** Tags one listed period by its dates and meetings, as the screen shows them. */
internal fun awayPeriodTag(period: AwayPeriod) = "away-period:${period.start}|${period.end}|${period.days}"

/** The add form, kept outside the list so it survives the list reloading, and saved across a rotation. */
@Stable
internal class AwayDateFormState(
    start: LocalDate? = null,
    end: LocalDate? = null,
    days: String = "both",
    note: String = "",
) {
    var start by mutableStateOf(start)
    var end by mutableStateOf(end)
    var days by mutableStateOf(days)
    var note by mutableStateOf(note)

    fun clear() {
        start = null
        end = null
        days = "both"
        note = ""
    }

    companion object {
        val Saver: Saver<AwayDateFormState, *> = listSaver<AwayDateFormState, String?>(
            save = { listOf(it.start?.toString(), it.end?.toString(), it.days, it.note) },
            restore = { saved ->
                AwayDateFormState(
                    start = saved[0]?.let { runCatching { LocalDate.parse(it) }.getOrNull() },
                    end = saved[1]?.let { runCatching { LocalDate.parse(it) }.getOrNull() },
                    days = saved[2] ?: "both",
                    note = saved[3].orEmpty(),
                )
            },
        )
    }
}

/**
 * Why the form can't be sent yet, or null when it can. The same rules
 * WordPress applies (Away_Self_Service::add), so the phone refuses no more and
 * no less; whether the dates cover a part is only known to WordPress.
 */
internal fun awayDateFormProblem(
    start: LocalDate?,
    end: LocalDate?,
    days: String,
    note: String,
    dates: AwayDates,
): String? {
    val today = runCatching { LocalDate.parse(dates.today) }.getOrNull()
    val latestStart = runCatching { LocalDate.parse(dates.latestStart) }.getOrNull()
    return when {
        !dates.canAdd -> "You have too many away dates saved. Ask the secretary to remove old ones."
        start == null -> "Choose the first day you’ll be away."
        end == null -> "Choose the last day you’ll be away."
        today != null && start.isBefore(today) -> "Away dates can’t start in the past."
        latestStart != null && start.isAfter(latestStart) -> "Away dates in the app can start at most two years ahead."
        end.isBefore(start) -> "The last day can’t be before the first day."
        ChronoUnit.DAYS.between(start, end) >= dates.maxLengthDays ->
            "Away dates in the app can cover at most a year. For a longer time away, talk to the secretary."
        days !in setOf("both", "midweek", "weekend") -> "Choose which meetings you’ll miss."
        note.trim().let { it.codePointCount(0, it.length) } > dates.noteMaxLength ->
            "The note can be at most ${dates.noteMaxLength} characters."
        else -> null
    }
}

/** "Mon 1 Dec 2026", or "Mon 1 Dec – Sun 14 Dec 2026" for more than one day. */
internal fun awayRangeLabel(start: String, end: String): String {
    val first = runCatching { LocalDate.parse(start) }.getOrNull() ?: return "$start – $end"
    val last = runCatching { LocalDate.parse(end) }.getOrNull() ?: return "$start – $end"
    val full = DateTimeFormatter.ofPattern("EEE d MMM yyyy", Locale.getDefault())
    if (first == last) return first.format(full)
    val opening = if (first.year == last.year) DateTimeFormatter.ofPattern("EEE d MMM", Locale.getDefault()) else full
    return "${first.format(opening)} – ${last.format(full)}"
}

/** Which meetings an away period covers, in the congregation's own words. */
internal fun awayDaysLabel(days: String, terminology: ScheduleTerminology): String = when (days) {
    "midweek", "weekend" -> meetingOnlyLabel(days, terminology)
    else -> "Both meetings"
}

/**
 * Away dates: the publisher's own and the secretary's, current and upcoming,
 * and a form to add more. Only dates the publisher added in the app can be
 * removed here.
 */
@Composable
internal fun AwayDatesDialog(
    state: AwayDatesUiState,
    terminology: ScheduleTerminology,
    onAdd: (AwayPeriodRequest) -> Unit,
    onRemove: (String) -> Unit,
    onRetry: () -> Unit,
    onDismiss: () -> Unit,
    form: AwayDateFormState = rememberSaveable(saver = AwayDateFormState.Saver) { AwayDateFormState() },
) {
    // The period being removed, by its key, so the question survives a rotation and goes
    // away if a reload drops the period.
    var removingKey by rememberSaveable { mutableStateOf<String?>(null) }
    val removing = removingKey?.let { key -> state.dates?.periods?.firstOrNull { it.key == key } }
    // Cleared once per save, and not again when a rotation brings back what was typed after it.
    var clearedFor by rememberSaveable { mutableIntStateOf(state.addedCount) }
    LaunchedEffect(state.addedCount) {
        // The count starts again at 0 when Android has closed the app meanwhile: what it brings back was not saved.
        if (state.addedCount > clearedFor) form.clear()
        clearedFor = state.addedCount
    }
    FormDialog(
        onDismissRequest = { if (!state.saving) onDismiss() },
        usePlatformDefaultWidth = false,
        // The result and Close stay below the list, so squeezed by the keyboard the list got no room.
        keepsSizeWithKeyboard = true,
    ) {
        Surface(
            modifier = Modifier.fillMaxWidth(0.94f).fillMaxHeight(0.92f).testTag(AWAY_DATES_DIALOG_TAG),
            shape = MaterialTheme.shapes.extraLarge,
            tonalElevation = 6.dp,
        ) {
            BoxWithConstraints {
                // In landscape at large text the result below the list must leave the list room.
                val resultMaxHeight = minOf(200.dp, maxHeight / 3)
                Column(
                    modifier = Modifier.padding(20.dp),
                    verticalArrangement = Arrangement.spacedBy(14.dp),
                ) {
                    LazyColumn(
                        modifier = Modifier.fillMaxWidth().weight(1f),
                        verticalArrangement = Arrangement.spacedBy(14.dp),
                    ) {
                        item {
                            Text(
                                "Away dates",
                                style = MaterialTheme.typography.titleLarge,
                                modifier = Modifier.semantics { heading() },
                            )
                        }
                        item {
                            Text(
                                "Add the days you’ll be away, so you aren’t given parts then. You can’t add days you " +
                                    "already have a part on. If you can’t do a part on those days, tap “Can’t do this " +
                                    "part?” on it in the Overview. Once they’ve given it to someone else, you can add " +
                                    "those days.",
                                style = MaterialTheme.typography.bodyLarge,
                            )
                        }
                        state.error?.let { message ->
                            item {
                                InfoPanel(
                                    title = "Couldn’t load your away dates",
                                    message = message,
                                    severity = InfoPanelSeverity.Error,
                                )
                            }
                        }
                        val dates = state.dates
                        when {
                            dates == null && state.loading -> item {
                                Column(
                                    modifier = Modifier.fillMaxWidth().padding(vertical = 24.dp),
                                    horizontalAlignment = Alignment.CenterHorizontally,
                                    verticalArrangement = Arrangement.spacedBy(12.dp),
                                ) {
                                    CircularProgressIndicator(
                                        modifier = Modifier.semantics { contentDescription = "Loading your away dates" },
                                    )
                                    Text("Loading your away dates…", style = MaterialTheme.typography.bodyLarge)
                                }
                            }
                            dates == null -> item {
                                OutlinedButton(
                                    onClick = onRetry,
                                    modifier = Modifier.fillMaxWidth().heightIn(min = Dimens.buttonHeight),
                                ) { Text("Try again") }
                            }
                            else -> {
                                item { SectionHeading("Your away dates") }
                                if (dates.periods.isEmpty()) {
                                    item {
                                        Text("No away dates saved.", style = MaterialTheme.typography.bodyLarge)
                                    }
                                }
                                // The secretary may have entered the same days twice, so list by position.
                                items(dates.periods.size, key = { index -> "away:$index" }) { index ->
                                    val period = dates.periods[index]
                                    AwayPeriodCard(
                                        period = period,
                                        terminology = terminology,
                                        enabled = !state.saving && !state.loading,
                                        onRemove = { removingKey = period.key },
                                    )
                                }
                                item { SectionHeading("Add away dates") }
                                item {
                                    AwayDateForm(
                                        form = form,
                                        dates = dates,
                                        terminology = terminology,
                                        saving = state.saving,
                                        busy = state.loading,
                                        onSave = onAdd,
                                    )
                                }
                            }
                        }
                    }
                    // What saving or removing did, kept in view below the list whatever is scrolled to,
                    // and announced; the app's own banner is behind this screen.
                    AwaySaveResult(error = state.saveError, saved = state.saved, maxHeight = resultMaxHeight)
                    Row(modifier = Modifier.fillMaxWidth(), horizontalArrangement = Arrangement.End) {
                        TextButton(
                            onClick = onDismiss,
                            enabled = !state.saving,
                            modifier = Modifier.testTag(AWAY_DATES_CLOSE_TAG),
                        ) { Text("Close") }
                    }
                }
            }
        }
    }
    removing?.let { period ->
        AlertDialog(
            onDismissRequest = { removingKey = null },
            properties = secureDialogProperties(),
            title = {
                SecureDialogWindow()
                Text("Remove these away dates?")
            },
            text = {
                Text(
                    "${awayRangeLabel(period.start, period.end)} (${awayDaysLabel(period.days, terminology)}). " +
                        "You could then be given parts on these days.",
                )
            },
            confirmButton = {
                TextButton(
                    onClick = {
                        removingKey = null
                        period.key?.let(onRemove)
                    },
                    modifier = Modifier.testTag(AWAY_REMOVE_CONFIRM_TAG),
                ) { Text("Remove") }
            },
            dismissButton = { TextButton(onClick = { removingKey = null }) { Text("Cancel") } },
        )
    }
}

/**
 * The outcome of the last add or remove, pinned below the list; it scrolls itself when long.
 * When the whole dialog scrolls (a phone on its side with the keyboard up) it can be out of
 * sight, so it brings itself into view when it appears.
 */
@Composable
private fun AwaySaveResult(error: String?, saved: String?, maxHeight: Dp) {
    val message = error ?: saved ?: return
    val inView = remember { BringIntoViewRequester() }
    LaunchedEffect(message) { inView.bringIntoView() }
    Column(
        modifier = Modifier
            .fillMaxWidth()
            .heightIn(max = maxHeight)
            .bringIntoViewRequester(inView)
            .verticalScroll(rememberScrollState()),
    ) {
        InfoPanel(
            title = if (error != null) "Not saved" else null,
            message = message,
            severity = if (error != null) InfoPanelSeverity.Error else InfoPanelSeverity.Success,
            live = true,
            modifier = Modifier.testTag(AWAY_SAVE_RESULT_TAG),
        )
    }
}

@Composable
private fun AwayPeriodCard(
    period: AwayPeriod,
    terminology: ScheduleTerminology,
    enabled: Boolean,
    onRemove: () -> Unit,
) {
    AppCard(
        modifier = Modifier.testTag(awayPeriodTag(period)),
        verticalArrangement = Arrangement.spacedBy(Dimens.spaceXs),
    ) {
        Text(awayRangeLabel(period.start, period.end), style = MaterialTheme.typography.titleMedium)
        Text(awayDaysLabel(period.days, terminology), style = MaterialTheme.typography.bodyLarge)
        period.note.trim().takeIf(String::isNotEmpty)?.let {
            Text(it, style = MaterialTheme.typography.bodyMedium)
        }
        if (period.addedInApp && period.key != null) {
            OutlinedButton(
                onClick = onRemove,
                enabled = enabled,
                modifier = Modifier.heightIn(min = Dimens.minTouchTarget),
            ) { Text("Remove") }
        } else {
            Text(
                "Added by the congregation. Ask the secretary to change it.",
                style = MaterialTheme.typography.bodyMedium,
                color = MaterialTheme.colorScheme.onSurfaceVariant,
            )
        }
    }
}

@Composable
private fun AwayDateForm(
    form: AwayDateFormState,
    dates: AwayDates,
    terminology: ScheduleTerminology,
    saving: Boolean,
    /** The list is reloading; Save waits for it. */
    busy: Boolean,
    onSave: (AwayPeriodRequest) -> Unit,
) {
    val today = runCatching { LocalDate.parse(dates.today) }.getOrNull() ?: LocalDate.now()
    val latestStart = runCatching { LocalDate.parse(dates.latestStart) }.getOrNull() ?: today.plusYears(2)
    var problem by rememberSaveable { mutableStateOf<String?>(null) }
    AppCard(verticalArrangement = Arrangement.spacedBy(Dimens.spaceSm)) {
        SecureDatePickerField(
            label = "First day away",
            date = form.start,
            earliest = today,
            latest = latestStart,
            enabled = !saving,
            placeholder = "Choose a day",
            labelIsHeading = false,
            buttonTestTag = AWAY_FIRST_DAY_TAG,
            defaultSelected = today,
            // A chosen day now outside the window stays selected and OK keeps it, so Save says
            // what is wrong with it instead of OK changing it to a day never seen.
            outOfWindow = OutOfWindowDate.Kept,
            onPick = { picked ->
                form.start = picked
                val end = form.end
                if (end == null || end.isBefore(picked)) form.end = picked
                problem = null
            },
        )
        val earliestEnd = form.start ?: today
        SecureDatePickerField(
            label = "Last day away",
            date = form.end,
            earliest = earliestEnd,
            latest = (form.start ?: latestStart).plusDays((dates.maxLengthDays - 1).toLong()),
            enabled = !saving,
            placeholder = "Choose a day",
            labelIsHeading = false,
            buttonTestTag = AWAY_LAST_DAY_TAG,
            defaultSelected = earliestEnd,
            outOfWindow = OutOfWindowDate.Kept,
            onPick = { picked ->
                form.end = picked
                problem = null
            },
        )
        Text(
            "Which meetings will you miss?",
            style = MaterialTheme.typography.titleSmall,
            modifier = Modifier.padding(top = Dimens.spaceSm),
        )
        Column(modifier = Modifier.selectableGroup()) {
            listOf(
                "both" to "Field-service leads too.",
                "midweek" to null,
                "weekend" to null,
            ).forEach { (days, explanation) ->
                SelectableChoiceRow(
                    title = awayDaysLabel(days, terminology),
                    explanation = explanation,
                    selected = form.days == days,
                    enabled = !saving,
                    onSelect = {
                        form.days = days
                        problem = null
                    },
                )
            }
        }
        OutlinedTextField(
            value = form.note,
            onValueChange = { value ->
                if (value.codePointCount(0, value.length) <= dates.noteMaxLength) {
                    form.note = value
                    problem = null
                }
            },
            label = { Text("Note (optional)") },
            supportingText = {
                Text(
                    "${form.note.codePointCount(0, form.note.length)} / ${dates.noteMaxLength}. Those who look after " +
                        "your group’s details (such as your group overseer and the secretary) can see it.",
                )
            },
            singleLine = true,
            enabled = !saving,
            modifier = Modifier.fillMaxWidth().testTag(AWAY_NOTE_TAG),
        )
        problem?.let { message ->
            Text(
                message,
                color = MaterialTheme.colorScheme.error,
                style = MaterialTheme.typography.bodyMedium,
                modifier = Modifier.testTag(AWAY_FORM_PROBLEM_TAG),
            )
        }
        Button(
            onClick = {
                val found = awayDateFormProblem(form.start, form.end, form.days, form.note, dates)
                problem = found
                if (found == null) {
                    onSave(
                        AwayPeriodRequest(
                            start = requireNotNull(form.start).toString(),
                            end = requireNotNull(form.end).toString(),
                            days = form.days,
                            note = form.note.trim(),
                        ),
                    )
                }
            },
            enabled = !saving && !busy,
            modifier = Modifier.fillMaxWidth().heightIn(min = Dimens.buttonHeight).testTag(AWAY_SAVE_TAG),
        ) {
            if (saving) ButtonProgressIndicator() else Text("Save away dates")
        }
    }
}

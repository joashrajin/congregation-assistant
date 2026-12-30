package za.org.congregationassistant.ui.screens

import androidx.compose.foundation.layout.Column
import androidx.compose.foundation.selection.selectableGroup
import androidx.compose.material3.AlertDialog
import androidx.compose.material3.MaterialTheme
import androidx.compose.material3.Text
import androidx.compose.material3.TextButton
import androidx.compose.runtime.Composable
import androidx.compose.runtime.getValue
import androidx.compose.runtime.mutableIntStateOf
import androidx.compose.runtime.mutableStateOf
import androidx.compose.runtime.remember
import androidx.compose.runtime.saveable.rememberSaveable
import androidx.compose.runtime.setValue
import androidx.compose.ui.Modifier
import androidx.compose.ui.platform.LocalLocale
import androidx.compose.ui.platform.testTag
import java.time.LocalDate
import java.time.YearMonth
import java.time.format.DateTimeFormatter
import java.time.temporal.ChronoUnit
import za.org.congregationassistant.data.AwayTalk
import za.org.congregationassistant.ui.PublicTalkExportUiState
import za.org.congregationassistant.ui.components.SectionHeading
import za.org.congregationassistant.ui.components.SelectableChoiceRow
import za.org.congregationassistant.ui.publicTalkSchedulePeriodLabel

internal const val PUBLIC_TALK_EXPORT_DIALOG_TAG = "public-talk-export-dialog"
internal const val PUBLIC_TALK_EXPORT_SHARE_TAG = "public-talk-export-share"
internal const val PUBLIC_TALK_EXPORT_CANCEL_TAG = "public-talk-export-cancel"
internal const val AWAY_TALK_EXPORT_DIALOG_TAG = "away-talk-export-dialog"
internal const val AWAY_TALK_EXPORT_SHARE_TAG = "away-talk-export-share"
internal const val AWAY_TALK_EXPORT_CANCEL_TAG = "away-talk-export-cancel"
internal const val AWAY_TALK_EXPORT_MAX_DAYS = 730L

/** How many months one schedule may cover, as WordPress allows. */
internal val PUBLIC_TALK_EXPORT_MONTH_COUNTS = listOf(1, 2, 3)

/** The months a schedule may start from: last month, this month and the next four. */
internal fun publicTalkExportStartMonths(today: LocalDate): List<YearMonth> {
    val current = YearMonth.from(today)
    return (-1L..4L).map(current::plusMonths)
}

/**
 * Share the public talk schedule as a PDF: the month it starts from and how many
 * months (one to three). WordPress makes the PDF, the same one its Public Talks
 * export makes, and the phone's share sheet sends it on. Cancel works while it is
 * being prepared too, and then nothing is shared.
 */
@Composable
internal fun PublicTalkExportDialog(
    state: PublicTalkExportUiState,
    today: LocalDate,
    onShare: (month: Int, year: Int, months: Int) -> Unit,
    onDismiss: () -> Unit,
) {
    val starts = remember(today) { publicTalkExportStartMonths(today) }
    var from by rememberSaveable { mutableStateOf(YearMonth.from(today).toString()) }
    var months by rememberSaveable { mutableIntStateOf(1) }
    val start = runCatching { YearMonth.parse(from) }.getOrNull()?.takeIf { it in starts } ?: YearMonth.from(today)
    val locale = LocalLocale.current.platformLocale
    val monthName = DateTimeFormatter.ofPattern("MMMM uuuu", locale)
    AlertDialog(
        onDismissRequest = onDismiss,
        modifier = Modifier.testTag(PUBLIC_TALK_EXPORT_DIALOG_TAG),
        // A stray tap outside never stops a PDF being prepared; Cancel and Back do.
        properties = secureDialogProperties(dismissOnClickOutside = !state.busy),
        title = {
            SecureDialogWindow()
            Text("Share talk schedule")
        },
        text = {
            ScrollingDialogBody(problem = state.error, problemTitle = "Not shared") {
                SectionHeading("Starting")
                Column(modifier = Modifier.selectableGroup()) {
                    starts.forEach { option ->
                        SelectableChoiceRow(
                            title = option.format(monthName),
                            explanation = null,
                            selected = option == start,
                            enabled = !state.busy,
                            onSelect = { from = option.toString() },
                        )
                    }
                }
                SectionHeading("Months")
                Column(modifier = Modifier.selectableGroup()) {
                    PUBLIC_TALK_EXPORT_MONTH_COUNTS.forEach { count ->
                        SelectableChoiceRow(
                            title = if (count == 1) "1 month" else "$count months",
                            explanation = null,
                            selected = months == count,
                            enabled = !state.busy,
                            onSelect = { months = count },
                        )
                    }
                }
                Text(
                    "A PDF of the talks in ${publicTalkSchedulePeriodLabel(start.monthValue, start.year, months, locale)}, " +
                        "with each speaker, song, chairman and reader.",
                    style = MaterialTheme.typography.bodyMedium,
                )
            }
        },
        confirmButton = {
            TextButton(
                enabled = !state.busy,
                onClick = { onShare(start.monthValue, start.year, months) },
                modifier = Modifier.testTag(PUBLIC_TALK_EXPORT_SHARE_TAG),
            ) { Text(if (state.busy) "Preparing…" else "Share PDF") }
        },
        dismissButton = {
            TextButton(onClick = onDismiss, modifier = Modifier.testTag(PUBLIC_TALK_EXPORT_CANCEL_TAG)) { Text("Cancel") }
        },
    )
}

/** Default date range for exporting away public talks: upcoming span or 180 days from [today]. */
internal fun defaultAwayTalkExportRange(talks: List<AwayTalk>, today: LocalDate): Pair<LocalDate, LocalDate> {
    val upcomingDates = talks.mapNotNull { parseScheduleDateOrNull(it.date) }
        .filterNot { it.isBefore(today) }
        .sorted()
    val from = upcomingDates.firstOrNull() ?: today
    val latest = upcomingDates.lastOrNull()
    val to = when {
        latest != null && !latest.isBefore(from) && ChronoUnit.DAYS.between(from, latest) <= AWAY_TALK_EXPORT_MAX_DAYS -> latest
        else -> from.plusDays(180)
    }
    return from to to
}

/**
 * Share the away public talks schedule as a printable PDF for a chosen date range.
 * Private overseer notes are never printed. Cancel stops an in-flight download.
 */
@Composable
internal fun AwayTalkExportDialog(
    state: PublicTalkExportUiState,
    talks: List<AwayTalk>,
    today: LocalDate,
    onShare: (from: LocalDate, to: LocalDate) -> Unit,
    onDismiss: () -> Unit,
) {
    val (initialFrom, initialTo) = remember(talks, today) { defaultAwayTalkExportRange(talks, today) }
    var from by rememberSaveable { mutableStateOf(initialFrom.toString()) }
    var to by rememberSaveable { mutableStateOf(initialTo.toString()) }
    var problem by rememberSaveable { mutableStateOf<String?>(null) }
    val earliest = remember(today) { today.minusYears(1) }
    val latest = remember(today) { today.plusYears(2) }

    FormAlertDialog(
        onDismissRequest = onDismiss,
        modifier = Modifier.testTag(AWAY_TALK_EXPORT_DIALOG_TAG),
        dismissOnClickOutside = !state.busy,
        title = { Text("Export away talks PDF") },
        text = {
            ScrollingDialogBody(problem = problem ?: state.error, problemTitle = "Could not export") {
                Text(
                    "Prepares a printable Away Public Talks schedule (date, speaker, talk, and destination congregation — never private notes).",
                    style = MaterialTheme.typography.bodyMedium,
                    color = MaterialTheme.colorScheme.onSurfaceVariant,
                )
                MeetingDateField(
                    label = "From date",
                    date = parseScheduleDateOrNull(from),
                    earliest = earliest,
                    latest = latest,
                    enabled = !state.busy,
                    initial = initialFrom,
                ) { picked ->
                    problem = null
                    from = picked.toString()
                    val currentTo = parseScheduleDateOrNull(to)
                    if (currentTo != null && currentTo.isBefore(picked)) {
                        to = picked.toString()
                    }
                }
                MeetingDateField(
                    label = "To date",
                    date = parseScheduleDateOrNull(to),
                    earliest = parseScheduleDateOrNull(from) ?: earliest,
                    latest = latest,
                    enabled = !state.busy,
                    initial = initialTo,
                ) { picked ->
                    problem = null
                    to = picked.toString()
                }
            }
        },
        confirmButton = {
            TextButton(
                enabled = !state.busy,
                onClick = {
                    val f = parseScheduleDateOrNull(from)
                    val t = parseScheduleDateOrNull(to)
                    when {
                        f == null || t == null -> problem = "Choose both start and end dates."
                        t.isBefore(f) -> problem = "The end date must not be before the start date."
                        ChronoUnit.DAYS.between(f, t) > AWAY_TALK_EXPORT_MAX_DAYS ->
                            problem = "Choose a date range of at most two years."
                        else -> {
                            problem = null
                            onShare(f, t)
                        }
                    }
                },
                modifier = Modifier.testTag(AWAY_TALK_EXPORT_SHARE_TAG),
            ) { Text(if (state.busy) "Preparing…" else "Share PDF") }
        },
        dismissButton = {
            TextButton(onClick = onDismiss, modifier = Modifier.testTag(AWAY_TALK_EXPORT_CANCEL_TAG)) { Text("Cancel") }
        },
    )
}

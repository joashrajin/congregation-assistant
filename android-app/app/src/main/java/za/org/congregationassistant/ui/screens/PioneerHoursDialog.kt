package za.org.congregationassistant.ui.screens

import androidx.compose.foundation.clickable
import androidx.compose.foundation.layout.Arrangement
import androidx.compose.foundation.layout.Column
import androidx.compose.foundation.layout.FlowRow
import androidx.compose.foundation.layout.Row
import androidx.compose.foundation.layout.Spacer
import androidx.compose.foundation.layout.fillMaxHeight
import androidx.compose.foundation.layout.fillMaxWidth
import androidx.compose.foundation.layout.heightIn
import androidx.compose.foundation.layout.padding
import androidx.compose.foundation.layout.size
import androidx.compose.foundation.lazy.LazyColumn
import androidx.compose.foundation.rememberScrollState
import androidx.compose.foundation.selection.selectable
import androidx.compose.foundation.selection.selectableGroup
import androidx.compose.foundation.text.KeyboardOptions
import androidx.compose.foundation.verticalScroll
import androidx.compose.material3.AlertDialog
import androidx.compose.material3.Button
import androidx.compose.material3.CircularProgressIndicator
import androidx.compose.material3.HorizontalDivider
import androidx.compose.material3.Icon
import androidx.compose.material3.LinearProgressIndicator
import androidx.compose.material3.MaterialTheme
import androidx.compose.material3.OutlinedButton
import androidx.compose.material3.OutlinedTextField
import androidx.compose.material3.RadioButton
import androidx.compose.material3.Surface
import androidx.compose.material3.Text
import androidx.compose.material3.TextButton
import androidx.compose.runtime.Composable
import androidx.compose.runtime.LaunchedEffect
import androidx.compose.runtime.getValue
import androidx.compose.runtime.key
import androidx.compose.runtime.mutableIntStateOf
import androidx.compose.runtime.mutableStateOf
import androidx.compose.runtime.saveable.rememberSaveable
import androidx.compose.runtime.setValue
import androidx.compose.ui.Alignment
import androidx.compose.ui.Modifier
import androidx.compose.ui.platform.testTag
import androidx.compose.ui.semantics.LiveRegionMode
import androidx.compose.ui.semantics.Role
import androidx.compose.ui.semantics.clearAndSetSemantics
import androidx.compose.ui.semantics.contentDescription
import androidx.compose.ui.semantics.heading
import androidx.compose.ui.semantics.liveRegion
import androidx.compose.ui.semantics.semantics
import androidx.compose.ui.semantics.stateDescription
import androidx.compose.ui.text.font.FontWeight
import androidx.compose.ui.text.input.KeyboardType
import androidx.compose.ui.text.style.TextAlign
import androidx.compose.ui.unit.dp
import java.time.LocalDate
import java.time.Month
import java.time.YearMonth
import java.time.format.TextStyle
import java.util.Locale
import za.org.congregationassistant.data.MAX_PIONEER_DAY_MINUTES
import za.org.congregationassistant.data.MAX_PIONEER_HOURS_NOTE_CODE_POINTS
import za.org.congregationassistant.data.PioneerHoursEntry
import za.org.congregationassistant.data.PioneerHoursInput
import za.org.congregationassistant.data.PioneerHoursMonth
import za.org.congregationassistant.data.PioneerHoursYear
import za.org.congregationassistant.data.canEnterIn
import za.org.congregationassistant.data.creditKindLabel
import za.org.congregationassistant.data.isAuxiliary
import za.org.congregationassistant.data.isTotalsOnly
import za.org.congregationassistant.data.monthGoalHoursFor
import za.org.congregationassistant.data.shownMonths
import za.org.congregationassistant.ui.PIONEER_CREDIT_LIMIT_PATTERN
import za.org.congregationassistant.ui.PIONEER_CREDIT_THIS_MONTH_PATTERN
import za.org.congregationassistant.ui.PIONEER_HOURS_NOT_ELIGIBLE_MESSAGE
import za.org.congregationassistant.ui.PIONEER_HOURS_UPDATE_MESSAGE
import za.org.congregationassistant.ui.PioneerHoursUiState
import za.org.congregationassistant.ui.PioneerMonthCredit
import za.org.congregationassistant.ui.canChange
import za.org.congregationassistant.ui.components.AppCard
import za.org.congregationassistant.ui.components.ButtonProgressIndicator
import za.org.congregationassistant.ui.components.ChoiceSwitcher
import za.org.congregationassistant.ui.components.InfoPanel
import za.org.congregationassistant.ui.components.InfoPanelSeverity
import za.org.congregationassistant.ui.components.SectionHeading
import za.org.congregationassistant.ui.monthCredit
import za.org.congregationassistant.ui.pioneerDayLabel
import za.org.congregationassistant.ui.theme.AppIcons
import za.org.congregationassistant.ui.theme.Dimens

internal const val PIONEER_HOURS_OPEN_TAG = "pioneer-hours-open"
internal const val PIONEER_HOURS_DIALOG_TAG = "pioneer-hours-dialog"
internal const val PIONEER_HOURS_CLOSE_TAG = "pioneer-hours-close"
internal const val PIONEER_HOURS_ADD_TAG = "pioneer-hours-add"
internal const val PIONEER_HOURS_TOTAL_TAG = "pioneer-hours-total"
internal const val PIONEER_HOURS_SAVE_TAG = "pioneer-hours-save"
internal const val PIONEER_HOURS_REMOVE_TAG = "pioneer-hours-remove"
internal const val PIONEER_HOURS_REMOVE_CONFIRM_TAG = "pioneer-hours-remove-confirm"
internal const val PIONEER_HOURS_RESULT_TAG = "pioneer-hours-result"
internal const val PIONEER_HOURS_MONTH_CREDIT_TAG = "pioneer-hours-month-credit"
internal const val PIONEER_HOURS_READ_ONLY_TAG = "pioneer-hours-read-only"
internal const val PIONEER_HOURS_GOAL_TAG = "pioneer-hours-goal"
internal fun pioneerMonthTag(year: Int, month: Int) = "pioneer-month:$year-$month"
internal fun pioneerEntryTag(date: LocalDate) = "pioneer-day:$date"

/** "12 h 30 min", "12 h" for whole hours, "30 min" under an hour, "0 h" for none. */
internal fun pioneerDuration(minutes: Int): String {
    val hours = minutes / 60
    val rest = minutes % 60
    return when {
        rest == 0 -> "$hours h"
        hours == 0 -> "$rest min"
        else -> "$hours h $rest min"
    }
}

/**
 * The line under the day form's credit time: "Credit this month: 5 h of 55 hours.", or
 * WordPress's refusal when saving would pass the limit.
 */
internal fun pioneerMonthCreditHint(credit: PioneerMonthCredit): String =
    (if (credit.allowed) PIONEER_CREDIT_THIS_MONTH_PATTERN else PIONEER_CREDIT_LIMIT_PATTERN)
        .replace("{used}", pioneerDuration(credit.minutesAfter))
        .replace("{limit}", credit.limitHours.toString())

/** "September 2026 to August 2027": the service year that ends in [serviceYear]. */
internal fun pioneerServiceYearLabel(serviceYear: Int): String =
    "${pioneerMonthName(9)} ${serviceYear - 1} to ${pioneerMonthName(8)} $serviceYear"

internal fun pioneerMonthName(month: Int): String = Month.of(month).getDisplayName(TextStyle.FULL, Locale.getDefault())

/**
 * How far a pioneer is toward a goal in hours. A regular pioneer's hours and credit hours count
 * together; an auxiliary pioneer's months hold time in the ministry only.
 */
internal data class PioneerProgress(val doneMinutes: Int, val goalMinutes: Int) {
    val remainingMinutes: Int get() = (goalMinutes - doneMinutes).coerceAtLeast(0)
    val reached: Boolean get() = doneMinutes >= goalMinutes
    val fraction: Float get() = if (goalMinutes <= 0) 1f else (doneMinutes.toFloat() / goalMinutes).coerceIn(0f, 1f)
}

internal fun pioneerYearProgress(year: PioneerHoursYear): PioneerProgress? {
    val goalHours = year.yearGoalHours ?: return null
    val credit = if (year.allowCredit) year.totalCreditMinutes else 0
    return PioneerProgress(doneMinutes = year.totalMinutes + credit, goalMinutes = goalHours * 60)
}

/** The month the congregation is in, when the shown service year holds it. */
internal fun pioneerCurrentMonth(year: PioneerHoursYear): PioneerHoursMonth? =
    year.months.firstOrNull { it.year == year.today.year && it.month == year.today.monthValue }

internal fun pioneerMonthProgress(year: PioneerHoursYear, month: PioneerHoursMonth): PioneerProgress {
    val credit = if (year.allowCredit) month.creditMinutes else 0
    return PioneerProgress(month.minutes + credit, year.monthGoalHoursFor(month) * 60)
}

internal fun pioneerMonthProgress(year: PioneerHoursYear): PioneerProgress? =
    pioneerCurrentMonth(year)?.takeIf { !year.isTotalsOnly && (!year.isAuxiliary || it.approved) }?.let { pioneerMonthProgress(year, it) }

/**
 * What a log without a goal says at the top: the service year's hours and credit hours, the two
 * together when there is credit, and this month's.
 */
internal fun pioneerTotalsLines(year: PioneerHoursYear): List<String> = listOfNotNull(
    pioneerTotalsLabel(year.totalMinutes, year.totalCreditMinutes),
    "Together: ${pioneerDuration(year.totalMinutes + year.totalCreditMinutes)}".takeIf { year.totalCreditMinutes > 0 },
    pioneerCurrentMonth(year)?.let { "This month: ${pioneerMonthTotalsLabel(it)}" },
)

/** "21 h 30 min of 600 hours". */
internal fun pioneerProgressLabel(progress: PioneerProgress): String =
    "${pioneerDuration(progress.doneMinutes)} of ${progress.goalMinutes / 60} hours"

/** "578 h 30 min to go", or that the goal is reached. */
internal fun pioneerRemainingLabel(progress: PioneerProgress): String =
    if (progress.reached) "Goal reached" else "${pioneerDuration(progress.remainingMinutes)} to go"

/**
 * The days hours can be entered for in the shown service year: from its 1 September to its
 * 31 August, and never after the congregation's today. Null when none has come yet.
 */
internal fun pioneerEntryRange(year: PioneerHoursYear): ClosedRange<LocalDate>? {
    val first = LocalDate.of(year.serviceYear - 1, 9, 1)
    val last = minOf(LocalDate.of(year.serviceYear, 8, 31), year.today)
    return if (last.isBefore(first)) null else first..last
}

/** The days of one month hours can be entered for; null for an unstarted or unapproved month. */
internal fun pioneerMonthEntryRange(year: PioneerHoursYear, month: PioneerHoursMonth): ClosedRange<LocalDate>? {
    if (year.isAuxiliary && !month.approved) return null
    val range = pioneerEntryRange(year) ?: return null
    val period = YearMonth.of(month.year, month.month)
    val first = maxOf(period.atDay(1), range.start)
    val last = minOf(period.atEndOfMonth(), range.endInclusive)
    return if (last.isBefore(first)) null else first..last
}

/** The latest day in the shown service year that can be entered; null when none is open. */
internal fun pioneerLatestEnterableDate(year: PioneerHoursYear): LocalDate? {
    val range = pioneerEntryRange(year) ?: return null
    if (!year.isAuxiliary) return range.endInclusive
    return year.months
        .filter { it.approved }
        .mapNotNull { pioneerMonthEntryRange(year, it)?.endInclusive }
        .maxOrNull()
}

internal fun PioneerHoursYear.entryOn(date: LocalDate): PioneerHoursEntry? =
    months.firstOrNull { it.year == date.year && it.month == date.monthValue }?.entries?.firstOrNull { it.date == date }

/** "2 h 30 min", "Credit 1 h", or both: one day as its row says it. */
internal fun pioneerEntrySummary(entry: PioneerHoursEntry): String = listOfNotNull(
    pioneerDuration(entry.minutes).takeIf { entry.minutes > 0 },
    "Credit ${pioneerDuration(entry.creditMinutes)}".takeIf { entry.creditMinutes > 0 },
).joinToString(" · ")

internal sealed interface PioneerHoursDraft {
    data class Valid(val input: PioneerHoursInput) : PioneerHoursDraft
    data class Invalid(val message: String) : PioneerHoursDraft
}

/**
 * Check the day form and build the exact request. The messages for a day that has not come,
 * no time at all, a month an auxiliary pioneer is not approved for and a note that is too long
 * are the ones WordPress would send. Without [allowCredit] (an auxiliary pioneer) credit time is
 * never read or sent, and the sentence for an empty day does not speak of it.
 */
internal fun pioneerHoursDraft(
    date: LocalDate?,
    hours: String,
    minutes: String,
    creditHours: String,
    creditMinutes: String,
    note: String,
    range: ClosedRange<LocalDate>,
    /** The assignment chosen for the credit time; it is left out of a day without credit time. */
    creditKind: String? = null,
    allowCredit: Boolean = true,
    allowedMonth: ((LocalDate) -> Boolean)? = null,
): PioneerHoursDraft {
    if (date == null) return PioneerHoursDraft.Invalid("Choose the day.")
    if (date.isAfter(range.endInclusive)) {
        return PioneerHoursDraft.Invalid("You cannot enter hours for a day that has not come yet.")
    }
    if (date.isBefore(range.start)) {
        return PioneerHoursDraft.Invalid("Choose a day in the service year shown.")
    }
    if (allowedMonth != null && !allowedMonth(date)) {
        return PioneerHoursDraft.Invalid("You can only enter hours for months you are approved to auxiliary pioneer.")
    }
    val time = pioneerMinutes(hours, minutes)
        ?: return PioneerHoursDraft.Invalid("Enter the time as hours from 0 to 24 and minutes from 0 to 59, at most 24 hours.")
    val credit = if (allowCredit) {
        pioneerMinutes(creditHours, creditMinutes)
            ?: return PioneerHoursDraft.Invalid("Enter the credit as hours from 0 to 24 and minutes from 0 to 59, at most 24 hours.")
    } else {
        0
    }
    if (time + credit == 0) {
        return PioneerHoursDraft.Invalid(if (allowCredit) PIONEER_EMPTY_DAY_MESSAGE else PIONEER_EMPTY_DAY_NO_CREDIT_MESSAGE)
    }
    if (credit > 0 && creditKind == null) return PioneerHoursDraft.Invalid(PIONEER_CHOOSE_ASSIGNMENT_MESSAGE)
    // One line, as WordPress keeps it.
    val trimmedNote = note.replace(Regex("\\s+"), " ").trim()
    if (trimmedNote.codePointCount(0, trimmedNote.length) > MAX_PIONEER_HOURS_NOTE_CODE_POINTS) {
        return PioneerHoursDraft.Invalid("The note can be at most $MAX_PIONEER_HOURS_NOTE_CODE_POINTS characters.")
    }
    return PioneerHoursDraft.Valid(
        PioneerHoursInput(
            date = date,
            minutes = time,
            creditMinutes = credit,
            note = trimmedNote,
            // Cleared with the credit time: WordPress refuses a kind on a day without credit.
            creditKind = creditKind.takeIf { credit > 0 },
        ),
    )
}

/** Hours and minutes as whole minutes, at most a day; an empty field counts as 0. Null when not valid. */
internal fun pioneerMinutes(hours: String, minutes: String): Int? {
    val wholeHours = hours.trim().ifEmpty { "0" }.toIntOrNull()?.takeIf { it in 0..24 } ?: return null
    val rest = minutes.trim().ifEmpty { "0" }.toIntOrNull()?.takeIf { it in 0..59 } ?: return null
    return (wholeHours * 60 + rest).takeIf { it <= MAX_PIONEER_DAY_MINUTES }
}

/** The way into Pioneer hours on the Field service page, under My report. */
@Composable
internal fun PioneerHoursEntryCard(onOpen: () -> Unit, hasGoal: Boolean = true) {
    AppCard {
        Text("Pioneer hours", style = MaterialTheme.typography.titleMedium, modifier = Modifier.semantics { heading() })
        Text(
            if (hasGoal) {
                "Keep your hours day by day and see how far you are toward your goal. Only you can see them."
            } else {
                "Keep your hours day by day and see your totals. Only you can see them."
            },
            style = MaterialTheme.typography.bodyMedium,
        )
        OutlinedButton(
            onClick = onOpen,
            modifier = Modifier
                .fillMaxWidth()
                .heightIn(min = Dimens.buttonHeight)
                .testTag(PIONEER_HOURS_OPEN_TAG),
        ) { Text("Open pioneer hours") }
    }
}

/**
 * Pioneer hours: a regular pioneer's own hours for a service year, with the progress toward
 * the goals and three views to choose from. Calendar (shown first) is one month as a grid of
 * days; Table is one row per month with the total, and the days of a month once it is tapped;
 * Credit is the credit hours by approved assignment. Only this publisher sees them; they are
 * not the monthly report, which is still sent in My report.
 *
 * An auxiliary pioneer has the same screen for the months he is approved for: no yearly goal
 * and no credit hours (so no Credit view), and a goal of 30 or 15 hours he chooses per month.
 * A month he is no longer approved for that still holds his hours is shown read-only: the hours
 * can be read and removed, and nothing can be added or changed.
 *
 * A special pioneer or field missionary has the regular pioneer's screen without any goal: the
 * hours and the credit hours are only added up, for each month and the service year.
 */
@Composable
internal fun PioneerHoursDialog(
    state: PioneerHoursUiState,
    onSelectYear: (Int) -> Unit,
    onSave: (PioneerHoursInput) -> Unit,
    onDelete: (LocalDate) -> Unit,
    onRetry: () -> Unit,
    onDismiss: () -> Unit,
    /** Save the monthly hour goal (15 or 30 hours) for an approved auxiliary pioneer month. */
    onSelectMonthGoal: ((year: Int, month: Int, goalHours: Int) -> Unit)? = null,
    /** Forget what the last save or removal said, as the day form opens afresh. */
    onClearResult: () -> Unit = {},
) {
    // Calendar, Table or Credit, as PioneerHoursView orders them; kept across a rotation.
    var viewIndex by rememberSaveable { mutableIntStateOf(PioneerHoursView.CALENDAR.ordinal) }
    // The month the calendar was paged to, as "2026-12", and the service year it was paged
    // in; null shows the month it opens on. The paging holds only while that service year is
    // the one shown (pioneerCalendarMonth), so nothing here is cleared when a year is asked for.
    var calendarMonth by rememberSaveable { mutableStateOf<String?>(null) }
    var calendarYear by rememberSaveable { mutableStateOf<Int?>(null) }
    // The month whose days show in the table, as "2026-12"; kept across a rotation.
    var openMonth by rememberSaveable { mutableStateOf<String?>(null) }
    // The day form: "new" for a new day (a month's own "new:2026-11", a tapped day's own
    // "day:2026-12-08"), or the day being changed.
    var entryForm by rememberSaveable { mutableStateOf<String?>(null) }
    var removingDay by rememberSaveable { mutableStateOf<String?>(null) }
    // Closed once per save, and not again when a rotation brings the form back after it.
    var closedFor by rememberSaveable { mutableIntStateOf(state.savedCount) }
    LaunchedEffect(state.savedCount) {
        // The count starts again at 0 when Android has closed the app meanwhile: the form it brings back was not saved.
        if (state.savedCount > closedFor) entryForm = null
        closedFor = state.savedCount
    }
    val year = state.year
    val busy = state.loading || state.saving
    FormDialog(
        onDismissRequest = { if (!state.saving) onDismiss() },
        usePlatformDefaultWidth = false,
        keepsSizeWithKeyboard = true,
    ) {
        Surface(
            modifier = Modifier.fillMaxWidth(0.94f).fillMaxHeight(0.92f).testTag(PIONEER_HOURS_DIALOG_TAG),
            shape = MaterialTheme.shapes.extraLarge,
            tonalElevation = 6.dp,
        ) {
            Column(
                modifier = Modifier.padding(20.dp),
                verticalArrangement = Arrangement.spacedBy(14.dp),
            ) {
                LazyColumn(
                    modifier = Modifier.fillMaxWidth().weight(1f),
                    verticalArrangement = Arrangement.spacedBy(14.dp),
                ) {
                    item(key = "title") {
                        Text(
                            "Pioneer hours",
                            style = MaterialTheme.typography.titleLarge,
                            modifier = Modifier.semantics { heading() },
                        )
                    }
                    item(key = "about") {
                        Text(
                            "Enter your hours for each day. Only you can see them. " +
                                "Your monthly report is still sent in My report.",
                            style = MaterialTheme.typography.bodyLarge,
                        )
                    }
                    state.error?.let { message ->
                        item(key = "error") {
                            InfoPanel(
                                title = "Couldn’t load your pioneer hours",
                                message = message,
                                severity = InfoPanelSeverity.Error,
                                live = true,
                            )
                        }
                    }
                    when {
                        state.needsUpdate -> item(key = "update") {
                            InfoPanel(message = PIONEER_HOURS_UPDATE_MESSAGE, severity = InfoPanelSeverity.Info)
                        }
                        state.notEligible -> item(key = "not-eligible") {
                            InfoPanel(message = PIONEER_HOURS_NOT_ELIGIBLE_MESSAGE, severity = InfoPanelSeverity.Info)
                        }
                        year == null && state.loading -> item(key = "loading") {
                            Column(
                                modifier = Modifier.fillMaxWidth().padding(vertical = 24.dp),
                                horizontalAlignment = Alignment.CenterHorizontally,
                                verticalArrangement = Arrangement.spacedBy(12.dp),
                            ) {
                                CircularProgressIndicator(
                                    modifier = Modifier.semantics { contentDescription = "Loading your pioneer hours" },
                                )
                                Text("Loading your pioneer hours…", style = MaterialTheme.typography.bodyLarge)
                            }
                        }
                        year == null -> item(key = "retry") {
                            OutlinedButton(
                                onClick = onRetry,
                                modifier = Modifier.fillMaxWidth().heightIn(min = Dimens.buttonHeight),
                            ) { Text("Try again") }
                        }
                        else -> {
                            val visibleViews = if (year.allowCredit) {
                                PioneerHoursView.entries
                            } else {
                                PioneerHoursView.entries.filter { it != PioneerHoursView.CREDIT }
                            }
                            val selectedViewIndex = viewIndex.coerceIn(0, visibleViews.lastIndex)
                            val currentView = visibleViews[selectedViewIndex]
                            val shownMonth = if (currentView == PioneerHoursView.TABLE) {
                                openMonth?.let { key -> year.shownMonths.firstOrNull { pioneerMonthKey(it) == key } }
                                    ?: pioneerCalendarMonth(year, calendarYear, calendarMonth)
                            } else {
                                pioneerCalendarMonth(year, calendarYear, calendarMonth)
                            }
                            if (year.serviceYears.size > 1) {
                                item(key = "years") {
                                    ChoiceSwitcher(
                                        options = year.serviceYears.mapIndexed { index, _ ->
                                            if (index == 0) "This service year" else "Last service year"
                                        },
                                        selectedIndex = year.serviceYears.indexOf(year.serviceYear).coerceAtLeast(0),
                                        // The calendar's month is left alone here: the year shown
                                        // stays for the year already shown and for a load that fails.
                                        onSelect = { index -> year.serviceYears.getOrNull(index)?.let(onSelectYear) },
                                        enabledOptions = year.serviceYears.map { !busy },
                                    )
                                }
                            }
                            item(key = "progress") {
                                PioneerProgressCard(
                                    year = year,
                                    shownMonth = shownMonth,
                                    loading = state.loading,
                                    enabled = !busy,
                                    onSelectMonthGoal = onSelectMonthGoal,
                                )
                            }
                            val latestDate = pioneerLatestEnterableDate(year)
                            if (latestDate != null) {
                                item(key = "add") {
                                    Button(
                                        onClick = {
                                            onClearResult()
                                            entryForm = "new"
                                        },
                                        enabled = !busy,
                                        modifier = Modifier
                                            .fillMaxWidth()
                                            .heightIn(min = Dimens.buttonHeight)
                                            .testTag(PIONEER_HOURS_ADD_TAG),
                                    ) { Text("Add hours") }
                                }
                            }
                            item(key = "views") {
                                ChoiceSwitcher(
                                    options = visibleViews.map(PioneerHoursView::label),
                                    selectedIndex = selectedViewIndex,
                                    onSelect = { index -> viewIndex = index },
                                )
                            }
                            // A day with hours opens to be changed; any other day opens a new one on that day.
                            val openDay = { date: LocalDate ->
                                onClearResult()
                                entryForm = if (year.entryOn(date) != null) date.toString() else "day:$date"
                            }
                            when (currentView) {
                                PioneerHoursView.CALENDAR -> item(key = "calendar") {
                                    PioneerHoursCalendar(
                                        year = year,
                                        month = pioneerCalendarMonth(year, calendarYear, calendarMonth),
                                        enabled = !busy,
                                        onShowMonth = { month ->
                                            calendarMonth = pioneerMonthKey(month)
                                            calendarYear = year.serviceYear
                                        },
                                        onDay = openDay,
                                    )
                                }
                                PioneerHoursView.TABLE -> {
                                    item(key = "months-heading") { SectionHeading("Month by month") }
                                    item(key = "months-hint") {
                                        Text(
                                            "Tap a month to see its days.",
                                            style = MaterialTheme.typography.bodyMedium,
                                            color = MaterialTheme.colorScheme.onSurfaceVariant,
                                        )
                                    }
                                    item(key = "table") {
                                        PioneerMonthTable(
                                            year = year,
                                            openMonth = openMonth,
                                            enabled = !busy,
                                            onToggle = { key -> openMonth = key.takeIf { it != openMonth } },
                                            onAdd = { key ->
                                                onClearResult()
                                                entryForm = "new:$key"
                                            },
                                            onEdit = { date ->
                                                onClearResult()
                                                entryForm = date.toString()
                                            },
                                            onRemove = { date -> removingDay = date.toString() },
                                        )
                                    }
                                }
                                PioneerHoursView.CREDIT -> item(key = "credit") {
                                    PioneerCreditHours(year = year, enabled = !busy, onDay = openDay)
                                }
                            }
                        }
                    }
                }
                state.saved?.takeIf { entryForm == null }?.let { saved ->
                    InfoPanel(
                        message = saved,
                        severity = InfoPanelSeverity.Success,
                        live = true,
                        modifier = Modifier.testTag(PIONEER_HOURS_RESULT_TAG),
                    )
                }
                state.saveError?.takeIf { entryForm == null }?.let { problem ->
                    InfoPanel(
                        title = "Not saved",
                        message = problem,
                        severity = InfoPanelSeverity.Error,
                        live = true,
                        modifier = Modifier.testTag(PIONEER_HOURS_RESULT_TAG),
                    )
                }
                Row(modifier = Modifier.fillMaxWidth(), horizontalArrangement = Arrangement.End) {
                    TextButton(
                        onClick = onDismiss,
                        enabled = !state.saving,
                        modifier = Modifier.testTag(PIONEER_HOURS_CLOSE_TAG),
                    ) { Text("Close") }
                }
            }
        }
    }
    val form = entryForm
    val range = year?.let(::pioneerEntryRange)
    val latestDate = year?.let(::pioneerLatestEnterableDate)
    if (form != null && year != null && range != null) {
        val existing = runCatching { LocalDate.parse(form) }.getOrNull()?.let(year::entryOn)
        val monthRange = form.removePrefix("new:").takeIf { form.startsWith("new:") }
            ?.let { key -> year.months.firstOrNull { pioneerMonthKey(it) == key } }
            ?.let { pioneerMonthEntryRange(year, it) }
        // A day tapped in the calendar that has no hours yet.
        val tappedDay = form.removePrefix("day:").takeIf { form.startsWith("day:") }
            ?.let { runCatching { LocalDate.parse(it) }.getOrNull() }
            ?.takeIf { pioneerDayCanBeEntered(year, it) }
        val defaultDate = existing?.date ?: tappedDay ?: monthRange?.endInclusive ?: latestDate
        if (existing != null && pioneerDayIsReadOnly(year, existing.date)) {
            // A month he is no longer approved for: the day is read, and can only be removed.
            PioneerReadOnlyDayDialog(
                entry = existing,
                canRemove = !state.saving,
                onRemove = {
                    entryForm = null
                    removingDay = existing.date.toString()
                },
                onDismiss = { entryForm = null },
            )
        } else if (defaultDate != null && (form.startsWith("new") || tappedDay != null || existing != null)) {
            // What is typed for one day is only found again for that day: FieldServiceMeetingDialogs.kt says why.
            key(form) {
                PioneerEntryDialog(
                    year = year,
                    existing = existing,
                    // A new day starts on the day tapped, on today, or on the last day so far of the
                    // month it was added from.
                    initialDate = defaultDate,
                    range = range,
                    defaultCreditKind = pioneerDefaultCreditKind(year, state.lastCreditKind),
                    saving = state.saving,
                    // Back in the app, the year is being read again: Save waits for it.
                    loading = state.loading,
                    error = state.saveError,
                    onSave = onSave,
                    onRemove = existing?.let { entry ->
                        {
                            entryForm = null
                            removingDay = entry.date.toString()
                        }
                    },
                    onDismiss = { if (!state.saving) entryForm = null },
                )
            }
        } else {
            // The day went with a reload: nothing to change.
            LaunchedEffect(form) { entryForm = null }
        }
    }
    val removing = removingDay?.let { runCatching { LocalDate.parse(it) }.getOrNull() }?.let { year?.entryOn(it) }
    removing?.let { entry ->
        PioneerRemoveDialog(
            entry = entry,
            // Back in the app, the year is being read again: Remove waits for it, as Save does.
            canRemove = state.canChange,
            onConfirm = {
                removingDay = null
                onDelete(entry.date)
            },
            onDismiss = { removingDay = null },
        )
    }
}

/**
 * A day in a month an auxiliary pioneer is no longer approved for: its time and note, why it
 * cannot be changed, and the way to remove it (which asks first, as everywhere).
 */
@Composable
private fun PioneerReadOnlyDayDialog(
    entry: PioneerHoursEntry,
    canRemove: Boolean,
    onRemove: () -> Unit,
    onDismiss: () -> Unit,
) {
    val day = pioneerDayLabel(entry.date)
    AlertDialog(
        onDismissRequest = onDismiss,
        properties = secureDialogProperties(),
        title = {
            SecureDialogWindow()
            Text(friendlyDate(entry.date.toString()))
        },
        text = {
            Column(
                modifier = Modifier.verticalScroll(rememberScrollState()),
                verticalArrangement = Arrangement.spacedBy(Dimens.spaceSm),
            ) {
                Text(pioneerDuration(entry.minutes), style = MaterialTheme.typography.titleMedium)
                entry.note.takeIf(String::isNotEmpty)?.let { Text(it, style = MaterialTheme.typography.bodyLarge) }
                Text(
                    PIONEER_READ_ONLY_MONTH_MESSAGE,
                    style = MaterialTheme.typography.bodyMedium,
                    color = MaterialTheme.colorScheme.onSurfaceVariant,
                    modifier = Modifier.testTag(PIONEER_HOURS_READ_ONLY_TAG),
                )
            }
        },
        confirmButton = {
            TextButton(
                onClick = onRemove,
                enabled = canRemove,
                modifier = Modifier
                    .testTag(PIONEER_HOURS_REMOVE_TAG)
                    .semantics { contentDescription = "Remove hours for $day" },
            ) { Text("Remove") }
        },
        dismissButton = { TextButton(onClick = onDismiss) { Text("Close") } },
    )
}

/**
 * The question before a day's hours are removed. Remove is disabled, with the busy look, while
 * the removal could not start ([canRemove]): the question stays open and the tap is not lost.
 */
@Composable
private fun PioneerRemoveDialog(
    entry: PioneerHoursEntry,
    canRemove: Boolean,
    onConfirm: () -> Unit,
    onDismiss: () -> Unit,
) {
    AlertDialog(
        onDismissRequest = onDismiss,
        properties = secureDialogProperties(),
        title = {
            SecureDialogWindow()
            Text("Remove these hours?")
        },
        text = { Text("${pioneerDayLabel(entry.date)}: ${pioneerEntrySummary(entry)}.") },
        confirmButton = {
            TextButton(
                onClick = onConfirm,
                enabled = canRemove,
                modifier = Modifier.testTag(PIONEER_HOURS_REMOVE_CONFIRM_TAG),
            ) {
                if (canRemove) Text("Remove") else ButtonProgressIndicator()
            }
        },
        dismissButton = { TextButton(onClick = onDismiss) { Text("Cancel") } },
    )
}

@Composable
private fun PioneerProgressCard(
    year: PioneerHoursYear,
    shownMonth: PioneerHoursMonth?,
    loading: Boolean,
    enabled: Boolean = true,
    onSelectMonthGoal: ((year: Int, month: Int, goalHours: Int) -> Unit)? = null,
) {
    val yearProgress = pioneerYearProgress(year)
    AppCard(modifier = Modifier.testTag(PIONEER_HOURS_TOTAL_TAG)) {
        if (yearProgress != null) {
            Text(
                pioneerServiceYearLabel(year.serviceYear),
                style = MaterialTheme.typography.titleMedium,
                modifier = Modifier.semantics { heading() },
            )
            Text(
                pioneerProgressLabel(yearProgress),
                style = MaterialTheme.typography.headlineSmall,
                fontWeight = FontWeight.SemiBold,
            )
            LinearProgressIndicator(
                progress = { yearProgress.fraction },
                modifier = Modifier.fillMaxWidth().clearAndSetSemantics {},
            )
            Text(pioneerRemainingLabel(yearProgress), style = MaterialTheme.typography.bodyLarge)
            pioneerMonthProgress(year)?.let { month ->
                Text("This month: ${pioneerProgressLabel(month)}", style = MaterialTheme.typography.bodyLarge)
            }
            Text(
                "Hours and credit hours count together.",
                style = MaterialTheme.typography.bodyMedium,
                color = MaterialTheme.colorScheme.onSurfaceVariant,
            )
        } else if (year.isTotalsOnly) {
            Text(
                pioneerServiceYearLabel(year.serviceYear),
                style = MaterialTheme.typography.titleMedium,
                modifier = Modifier.semantics { heading() },
            )
            pioneerTotalsLines(year).forEachIndexed { index, line ->
                Text(
                    line,
                    style = if (index == 0) MaterialTheme.typography.headlineSmall else MaterialTheme.typography.bodyLarge,
                    fontWeight = if (index == 0) FontWeight.SemiBold else null,
                )
            }
        } else {
            val heading = shownMonth?.let { "${pioneerMonthName(it.month)} ${it.year}" }
                ?: pioneerServiceYearLabel(year.serviceYear)
            Text(
                heading,
                style = MaterialTheme.typography.titleMedium,
                modifier = Modifier.semantics { heading() },
            )
            if (shownMonth != null && year.canEnterIn(shownMonth)) {
                val monthProgress = pioneerMonthProgress(year, shownMonth)
                Text(
                    pioneerProgressLabel(monthProgress),
                    style = MaterialTheme.typography.headlineSmall,
                    fontWeight = FontWeight.SemiBold,
                )
                LinearProgressIndicator(
                    progress = { monthProgress.fraction },
                    modifier = Modifier.fillMaxWidth().clearAndSetSemantics {},
                )
                Text(pioneerRemainingLabel(monthProgress), style = MaterialTheme.typography.bodyLarge)
                if (onSelectMonthGoal != null) {
                    PioneerMonthGoalChoice(year, shownMonth, enabled, onSelectMonthGoal)
                }
            } else if (shownMonth != null) {
                // No longer approved: what the month holds, no goal to work toward or to choose.
                Text(
                    pioneerDuration(shownMonth.minutes),
                    style = MaterialTheme.typography.headlineSmall,
                    fontWeight = FontWeight.SemiBold,
                )
                Text(
                    PIONEER_READ_ONLY_MONTH_MESSAGE,
                    style = MaterialTheme.typography.bodyLarge,
                    modifier = Modifier.testTag(PIONEER_HOURS_READ_ONLY_TAG),
                )
            }
        }
        if (loading) {
            Text("Loading…", style = MaterialTheme.typography.bodyMedium, color = MaterialTheme.colorScheme.onSurfaceVariant)
        }
    }
}

/**
 * The 30 or 15 hours an auxiliary pioneer chooses for an approved month, with when 15 applies.
 * Nothing when WordPress offers no choice. The buttons wait while anything is being sent or read.
 */
@Composable
private fun PioneerMonthGoalChoice(
    year: PioneerHoursYear,
    month: PioneerHoursMonth,
    enabled: Boolean,
    onSelectMonthGoal: (year: Int, month: Int, goalHours: Int) -> Unit,
) {
    if (!year.isAuxiliary || !month.approved || year.monthGoalOptions.size < 2) return
    val selectedGoal = year.monthGoalHoursFor(month)
    Text("Monthly goal", style = MaterialTheme.typography.titleSmall)
    ChoiceSwitcher(
        options = year.monthGoalOptions.map { "$it hours" },
        selectedIndex = year.monthGoalOptions.indexOf(selectedGoal).coerceAtLeast(0),
        onSelect = { index ->
            year.monthGoalOptions.getOrNull(index)?.let { goal ->
                if (goal != selectedGoal) onSelectMonthGoal(month.year, month.month, goal)
            }
        },
        enabledOptions = year.monthGoalOptions.map { enabled },
        modifier = Modifier.testTag(PIONEER_HOURS_GOAL_TAG),
    )
    Text(
        "Choose 15 hours for Memorial, circuit overseer visit, special campaign, or convention campaign months.",
        style = MaterialTheme.typography.bodyMedium,
        color = MaterialTheme.colorScheme.onSurfaceVariant,
    )
}

/**
 * Month | Hours | Credit (Goal for an auxiliary pioneer), September to August, then the total
 * for a regular pioneer. An auxiliary pioneer's table lists his approved and read-only months.
 */
@Composable
private fun PioneerMonthTable(
    year: PioneerHoursYear,
    openMonth: String?,
    enabled: Boolean,
    onToggle: (String) -> Unit,
    onAdd: (String) -> Unit,
    onEdit: (LocalDate) -> Unit,
    onRemove: (LocalDate) -> Unit,
) {
    val months = pioneerShownMonths(year)
    Column(modifier = Modifier.fillMaxWidth()) {
        PioneerTableRow(
            month = "Month",
            hours = "Hours",
            credit = if (year.allowCredit) "Credit" else "Goal",
            style = MaterialTheme.typography.labelLarge,
            modifier = Modifier.clearAndSetSemantics {},
        )
        HorizontalDivider()
        months.forEach { month ->
            val key = pioneerMonthKey(month)
            val open = key == openMonth
            val label = "${pioneerMonthName(month.month)} ${month.year}"
            val goalHours = year.monthGoalHoursFor(month)
            val canEnter = year.canEnterIn(month)
            PioneerTableRow(
                month = label,
                hours = pioneerDuration(month.minutes),
                credit = when {
                    year.allowCredit -> pioneerDuration(month.creditMinutes)
                    canEnter -> "$goalHours h"
                    // No longer approved: there is no goal to show.
                    else -> "–"
                },
                style = MaterialTheme.typography.bodyLarge,
                fontWeight = if (open) FontWeight.SemiBold else null,
                expanded = open,
                modifier = Modifier
                    .testTag(pioneerMonthTag(month.year, month.month))
                    .clickable(role = Role.Button, onClickLabel = if (open) "Hide days" else "Show days") { onToggle(key) }
                    .semantics(mergeDescendants = true) {
                        contentDescription = when {
                            year.allowCredit ->
                                "$label: ${pioneerDuration(month.minutes)}, credit ${pioneerDuration(month.creditMinutes)}"
                            canEnter -> "$label: ${pioneerDuration(month.minutes)} of $goalHours hours"
                            else -> "$label: ${pioneerDuration(month.minutes)}, no longer approved"
                        }
                        stateDescription = if (open) "Days shown" else "Days hidden"
                    },
            )
            if (open) {
                PioneerMonthDays(
                    year = year,
                    month = month,
                    enabled = enabled,
                    onAdd = { onAdd(key) },
                    onEdit = onEdit,
                    onRemove = onRemove,
                )
            }
            HorizontalDivider()
        }
        if (year.allowCredit) {
            PioneerTableRow(
                month = "Total",
                hours = pioneerDuration(year.totalMinutes),
                credit = pioneerDuration(year.totalCreditMinutes),
                style = MaterialTheme.typography.bodyLarge,
                fontWeight = FontWeight.SemiBold,
                modifier = Modifier.semantics(mergeDescendants = true) {
                    contentDescription =
                        "Total: ${pioneerDuration(year.totalMinutes)}, credit ${pioneerDuration(year.totalCreditMinutes)}"
                },
            )
        }
    }
}

@Composable
private fun PioneerTableRow(
    month: String,
    hours: String,
    credit: String,
    style: androidx.compose.ui.text.TextStyle,
    modifier: Modifier = Modifier,
    fontWeight: FontWeight? = null,
    /** Null for a row that does not open (the heading and the total). */
    expanded: Boolean? = null,
) {
    Row(
        modifier = modifier
            .fillMaxWidth()
            .heightIn(min = Dimens.minTouchTarget)
            .padding(vertical = Dimens.spaceSm),
        verticalAlignment = Alignment.CenterVertically,
        horizontalArrangement = Arrangement.spacedBy(Dimens.spaceSm),
    ) {
        Text(month, style = style, fontWeight = fontWeight, modifier = Modifier.weight(1.3f))
        Text(hours, style = style, fontWeight = fontWeight, textAlign = TextAlign.End, modifier = Modifier.weight(1f))
        Text(credit, style = style, fontWeight = fontWeight, textAlign = TextAlign.End, modifier = Modifier.weight(1f))
        if (expanded != null) {
            Icon(
                imageVector = if (expanded) AppIcons.ExpandLess else AppIcons.ExpandMore,
                contentDescription = null,
                modifier = Modifier.size(Dimens.badgeIconSize),
            )
        } else {
            // Keeps the columns of the heading and the total in line with the months.
            Spacer(Modifier.size(Dimens.badgeIconSize))
        }
    }
}

@Composable
private fun PioneerMonthDays(
    year: PioneerHoursYear,
    month: PioneerHoursMonth,
    enabled: Boolean,
    onAdd: () -> Unit,
    onEdit: (LocalDate) -> Unit,
    onRemove: (LocalDate) -> Unit,
) {
    Column(
        modifier = Modifier.fillMaxWidth().padding(bottom = Dimens.spaceMd),
        verticalArrangement = Arrangement.spacedBy(Dimens.spaceSm),
    ) {
        // The month's days can be added to and changed; false for a month no longer approved.
        val canEnter = year.canEnterIn(month)
        if (!canEnter) {
            Text(PIONEER_READ_ONLY_MONTH_MESSAGE, style = MaterialTheme.typography.bodyMedium)
        }
        val canAdd = pioneerMonthEntryRange(year, month) != null
        if (month.entries.isEmpty()) {
            Text(
                when {
                    canAdd -> "No hours entered for this month."
                    canEnter -> "This month has not started yet."
                    else -> "No hours are left in this month."
                },
                style = MaterialTheme.typography.bodyMedium,
                color = MaterialTheme.colorScheme.onSurfaceVariant,
            )
        }
        month.entries.forEach { entry ->
            val day = pioneerDayLabel(entry.date)
            AppCard(
                modifier = Modifier.testTag(pioneerEntryTag(entry.date)),
                verticalArrangement = Arrangement.spacedBy(Dimens.spaceXs),
            ) {
                Text(friendlyDate(entry.date.toString()), style = MaterialTheme.typography.titleSmall)
                Text(pioneerEntrySummary(entry), style = MaterialTheme.typography.bodyLarge)
                if (year.allowCredit && entry.creditMinutes > 0) {
                    Text(year.creditKindLabel(entry.creditKind), style = MaterialTheme.typography.bodyMedium)
                }
                entry.note.takeIf(String::isNotEmpty)?.let { Text(it, style = MaterialTheme.typography.bodyMedium) }
                FlowRow(
                    modifier = Modifier.fillMaxWidth(),
                    horizontalArrangement = Arrangement.spacedBy(Dimens.spaceSm),
                    verticalArrangement = Arrangement.spacedBy(Dimens.spaceXs),
                ) {
                    if (canEnter) {
                        OutlinedButton(
                            onClick = { onEdit(entry.date) },
                            enabled = enabled,
                            modifier = Modifier
                                .heightIn(min = Dimens.minTouchTarget)
                                .semantics { contentDescription = "Change hours for $day" },
                        ) { Text("Change") }
                    }
                    TextButton(
                        onClick = { onRemove(entry.date) },
                        enabled = enabled,
                        modifier = Modifier
                            .heightIn(min = Dimens.minTouchTarget)
                            .semantics { contentDescription = "Remove hours for $day" },
                    ) { Text("Remove") }
                }
            }
        }
        if (canAdd) {
            OutlinedButton(
                onClick = onAdd,
                enabled = enabled,
                modifier = Modifier.fillMaxWidth().heightIn(min = Dimens.minTouchTarget),
            ) { Text("Add hours in ${pioneerMonthName(month.month)}") }
        }
    }
}

/**
 * One day's hours: the day (today at first, never a day to come), the time, any credit with
 * the approved assignment it was for, and a note. A day that already has hours can be removed
 * from here too.
 */
@Composable
private fun PioneerEntryDialog(
    year: PioneerHoursYear,
    /** The day being changed; null for a new day. */
    existing: PioneerHoursEntry?,
    initialDate: LocalDate,
    range: ClosedRange<LocalDate>,
    /** The assignment the choice starts on once credit time is typed; null leaves it to the pioneer. */
    defaultCreditKind: String?,
    saving: Boolean,
    loading: Boolean,
    error: String?,
    onSave: (PioneerHoursInput) -> Unit,
    /** Ask whether to remove the day being changed; null for a new day. */
    onRemove: (() -> Unit)?,
    onDismiss: () -> Unit,
) {
    var dateText by rememberSaveable { mutableStateOf(initialDate.toString()) }
    val date = runCatching { LocalDate.parse(dateText) }.getOrNull()
    // A new day starts empty, unless the day it opens on already has hours: then it shows them.
    val start = pioneerDayFields(existing ?: year.entryOn(initialDate))
    var hours by rememberSaveable { mutableStateOf(start.hours) }
    var minutes by rememberSaveable { mutableStateOf(start.minutes) }
    var creditHours by rememberSaveable { mutableStateOf(start.creditHours) }
    var creditMinutes by rememberSaveable { mutableStateOf(start.creditMinutes) }
    var note by rememberSaveable { mutableStateOf(start.note) }
    // The assignment saved with the day or tapped here; null until then, when the default shows.
    var pickedKind by rememberSaveable { mutableStateOf(start.creditKind) }
    var problem by rememberSaveable { mutableStateOf<String?>(null) }
    var tries by rememberSaveable { mutableIntStateOf(0) }
    val saved = date?.let(year::entryOn)
    // Credit time needs its assignment: the choice shows with it, and Save waits for it.
    val hasCredit = year.allowCredit && (pioneerMinutes(creditHours, creditMinutes) ?: 0) > 0
    val creditKind = pioneerChosenCreditKind(year, picked = pickedKind, default = defaultCreditKind)
    val needsKind = hasCredit && creditKind == null
    // The month's credit time as it would be after saving, against WordPress's limit; null when it sent none.
    val monthCredit = if (year.allowCredit) year.monthCredit(date, pioneerMinutes(creditHours, creditMinutes)) else null
    FormAlertDialog(
        onDismissRequest = onDismiss,
        dismissOnClickOutside = false,
        title = { Text(if (existing != null) "Change hours" else "Add hours") },
        text = {
            ScrollingDialogBody(problem = problem ?: error, tries = tries) {
                if (existing != null) {
                    Text(friendlyDate(existing.date.toString()), style = MaterialTheme.typography.titleSmall)
                } else {
                    SecureDatePickerField(
                        label = "Day",
                        date = date,
                        earliest = range.start,
                        latest = range.endInclusive,
                        enabled = !saving,
                        placeholder = "Choose a day",
                        labelIsHeading = false,
                        defaultSelected = range.endInclusive,
                        selectable = { pioneerDayCanBeEntered(year, it) },
                        // A day that can no longer be entered stays selected, with OK off until another is tapped.
                        outOfWindow = OutOfWindowDate.SelectedNotConfirmable,
                        onPick = { picked ->
                            // A day that already has hours shows them, so saving changes it knowingly;
                            // any other day starts empty, never with the hours and note of the day before it.
                            val fields = pioneerDayFieldsAfterPick(
                                typed = PioneerDayFields(hours, minutes, creditHours, creditMinutes, note, pickedKind),
                                previous = date?.let(year::entryOn),
                                picked = year.entryOn(picked),
                            )
                            dateText = picked.toString()
                            problem = null
                            hours = fields.hours
                            minutes = fields.minutes
                            creditHours = fields.creditHours
                            creditMinutes = fields.creditMinutes
                            note = fields.note
                            pickedKind = fields.creditKind
                        },
                    )
                    if (saved != null) {
                        Text(
                            "This day already has hours. Saving replaces them.",
                            style = MaterialTheme.typography.bodyMedium,
                            color = MaterialTheme.colorScheme.onSurfaceVariant,
                        )
                    }
                }
                Text("Time in the ministry", style = MaterialTheme.typography.titleSmall)
                PioneerTimeFields(
                    hours = hours,
                    minutes = minutes,
                    hoursLabel = "Hours",
                    minutesLabel = "Minutes",
                    enabled = !saving,
                    onHours = {
                        hours = it
                        problem = null
                    },
                    onMinutes = {
                        minutes = it
                        problem = null
                    },
                )
                if (year.allowCredit) {
                    Text("Credit (optional)", style = MaterialTheme.typography.titleSmall)
                    PioneerTimeFields(
                        hours = creditHours,
                        minutes = creditMinutes,
                        hoursLabel = "Credit hours",
                        minutesLabel = "Credit minutes",
                        enabled = !saving,
                        onHours = {
                            creditHours = it
                            problem = null
                        },
                        onMinutes = {
                            creditMinutes = it
                            problem = null
                        },
                    )
                    if (monthCredit != null) {
                        Text(
                            pioneerMonthCreditHint(monthCredit),
                            style = MaterialTheme.typography.bodyMedium,
                            color = if (monthCredit.allowed) MaterialTheme.colorScheme.onSurfaceVariant else MaterialTheme.colorScheme.error,
                            modifier = Modifier
                                .testTag(PIONEER_HOURS_MONTH_CREDIT_TAG)
                                // The refusal appears while typing: TalkBack says it, as Save stops answering.
                                .semantics { if (!monthCredit.allowed) liveRegion = LiveRegionMode.Polite },
                        )
                    }
                    if (hasCredit) {
                        Text(PIONEER_ASSIGNMENT_LABEL, style = MaterialTheme.typography.titleSmall)
                        Column(modifier = Modifier.fillMaxWidth().selectableGroup()) {
                            year.creditKinds.forEach { kind ->
                                PioneerCreditKindRow(
                                    label = kind.label,
                                    selected = kind.kind == creditKind,
                                    enabled = !saving,
                                    onSelect = {
                                        pickedKind = kind.kind
                                        problem = null
                                    },
                                )
                            }
                        }
                        if (needsKind) {
                            Text(
                                PIONEER_CHOOSE_ASSIGNMENT_MESSAGE,
                                style = MaterialTheme.typography.bodyMedium,
                                color = MaterialTheme.colorScheme.onSurfaceVariant,
                            )
                        }
                    }
                }
                OutlinedTextField(
                    value = note,
                    onValueChange = { value ->
                        if (value.codePointCount(0, value.length) <= MAX_PIONEER_HOURS_NOTE_CODE_POINTS) {
                            note = value
                            problem = null
                        }
                    },
                    label = { Text("Note (optional)") },
                    supportingText = {
                        Text("${note.codePointCount(0, note.length)} / $MAX_PIONEER_HOURS_NOTE_CODE_POINTS. Only you can see it.")
                    },
                    singleLine = true,
                    enabled = !saving,
                    modifier = Modifier.fillMaxWidth(),
                )
                if (existing != null && onRemove != null) {
                    val day = pioneerDayLabel(existing.date)
                    OutlinedButton(
                        onClick = onRemove,
                        enabled = !saving,
                        modifier = Modifier
                            .fillMaxWidth()
                            .heightIn(min = Dimens.minTouchTarget)
                            .testTag(PIONEER_HOURS_REMOVE_TAG)
                            .semantics { contentDescription = "Remove hours for $day" },
                    ) { Text("Remove") }
                }
            }
        },
        confirmButton = {
            Button(
                onClick = {
                    val draft = pioneerHoursDraft(
                        date,
                        hours,
                        minutes,
                        creditHours,
                        creditMinutes,
                        note,
                        range,
                        creditKind,
                        allowCredit = year.allowCredit,
                        allowedMonth = if (year.isAuxiliary) { d -> pioneerDayCanBeEntered(year, d) } else null,
                    )
                    when (draft) {
                        is PioneerHoursDraft.Invalid -> {
                            problem = draft.message
                            tries++
                        }
                        is PioneerHoursDraft.Valid -> {
                            problem = null
                            tries++
                            onSave(draft.input)
                        }
                    }
                },
                enabled = !saving && !loading && !needsKind && monthCredit?.allowed != false,
                modifier = Modifier.testTag(PIONEER_HOURS_SAVE_TAG),
            ) {
                if (saving) ButtonProgressIndicator() else Text("Save")
            }
        },
        dismissButton = { TextButton(onClick = onDismiss, enabled = !saving) { Text("Cancel") } },
    )
}

/** What the day form's fields hold. */
internal data class PioneerDayFields(
    val hours: String = "",
    val minutes: String = "",
    val creditHours: String = "",
    val creditMinutes: String = "",
    val note: String = "",
    /** The assignment saved with the day's credit time or tapped in the form; null for none yet. */
    val creditKind: String? = null,
)

/** The fields for a day's saved hours; all empty for a day that has none. */
internal fun pioneerDayFields(entry: PioneerHoursEntry?): PioneerDayFields = PioneerDayFields(
    hours = pioneerHoursField(entry?.minutes),
    minutes = pioneerMinutesField(entry?.minutes),
    creditHours = pioneerHoursField(entry?.creditMinutes),
    creditMinutes = pioneerMinutesField(entry?.creditMinutes),
    note = entry?.note.orEmpty(),
    creditKind = entry?.creditKind?.takeIf { entry.creditMinutes > 0 },
)

/**
 * The fields once another day is picked in the Add hours form. A day that already has hours
 * shows them. A day with none starts empty when the fields still show what the day before it
 * had saved ([previous]); what the pioneer typed for the new day stays.
 */
internal fun pioneerDayFieldsAfterPick(
    typed: PioneerDayFields,
    previous: PioneerHoursEntry?,
    picked: PioneerHoursEntry?,
): PioneerDayFields = when {
    picked != null -> pioneerDayFields(picked)
    typed == pioneerDayFields(previous) -> PioneerDayFields()
    else -> typed
}

/** The whole hours of [minutes] for a field; empty for none, so the label shows instead of a 0. */
internal fun pioneerHoursField(minutes: Int?): String = minutes?.let { it / 60 }?.takeIf { it > 0 }?.toString().orEmpty()

internal fun pioneerMinutesField(minutes: Int?): String = minutes?.let { it % 60 }?.takeIf { it > 0 }?.toString().orEmpty()

/** One assignment in the day form's choice: the whole row is the target, the radio is for the eye. */
@Composable
private fun PioneerCreditKindRow(
    label: String,
    selected: Boolean,
    enabled: Boolean,
    onSelect: () -> Unit,
) {
    Row(
        modifier = Modifier
            .fillMaxWidth()
            .heightIn(min = Dimens.minTouchTarget)
            .selectable(selected = selected, enabled = enabled, role = Role.RadioButton, onClick = onSelect)
            .padding(vertical = Dimens.spaceXs),
        verticalAlignment = Alignment.CenterVertically,
        horizontalArrangement = Arrangement.spacedBy(Dimens.spaceMd),
    ) {
        RadioButton(selected = selected, onClick = null, enabled = enabled)
        Text(label, style = MaterialTheme.typography.bodyLarge, modifier = Modifier.weight(1f))
    }
}

@Composable
private fun PioneerTimeFields(
    hours: String,
    minutes: String,
    hoursLabel: String,
    minutesLabel: String,
    enabled: Boolean,
    onHours: (String) -> Unit,
    onMinutes: (String) -> Unit,
) {
    // One under the other: side by side, the labels were cut off at large text.
    OutlinedTextField(
        value = hours,
        onValueChange = { value -> onHours(value.filter(Char::isDigit).take(2)) },
        label = { Text(hoursLabel) },
        singleLine = true,
        enabled = enabled,
        keyboardOptions = KeyboardOptions(keyboardType = KeyboardType.Number),
        modifier = Modifier.fillMaxWidth(),
    )
    OutlinedTextField(
        value = minutes,
        onValueChange = { value -> onMinutes(value.filter(Char::isDigit).take(2)) },
        label = { Text(minutesLabel) },
        singleLine = true,
        enabled = enabled,
        keyboardOptions = KeyboardOptions(keyboardType = KeyboardType.Number),
        modifier = Modifier.fillMaxWidth(),
    )
}

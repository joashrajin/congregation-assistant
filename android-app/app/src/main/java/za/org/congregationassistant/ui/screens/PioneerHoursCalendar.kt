package za.org.congregationassistant.ui.screens

import androidx.compose.foundation.background
import androidx.compose.foundation.border
import androidx.compose.foundation.clickable
import androidx.compose.foundation.layout.Arrangement
import androidx.compose.foundation.layout.Box
import androidx.compose.foundation.layout.Column
import androidx.compose.foundation.layout.Row
import androidx.compose.foundation.layout.RowScope
import androidx.compose.foundation.layout.Spacer
import androidx.compose.foundation.layout.fillMaxWidth
import androidx.compose.foundation.layout.heightIn
import androidx.compose.foundation.layout.padding
import androidx.compose.foundation.layout.size
import androidx.compose.material3.HorizontalDivider
import androidx.compose.material3.MaterialTheme
import androidx.compose.material3.Text
import androidx.compose.runtime.Composable
import androidx.compose.runtime.remember
import androidx.compose.ui.Alignment
import androidx.compose.ui.Modifier
import androidx.compose.ui.draw.alpha
import androidx.compose.ui.draw.clip
import androidx.compose.ui.draw.rotate
import androidx.compose.ui.platform.testTag
import androidx.compose.ui.semantics.Role
import androidx.compose.ui.semantics.clearAndSetSemantics
import androidx.compose.ui.semantics.contentDescription
import androidx.compose.ui.semantics.semantics
import androidx.compose.ui.semantics.stateDescription
import androidx.compose.ui.text.font.FontWeight
import androidx.compose.ui.text.style.TextAlign
import androidx.compose.ui.unit.dp
import java.time.DayOfWeek
import java.time.LocalDate
import java.time.YearMonth
import java.time.format.DateTimeFormatter
import java.time.format.TextStyle
import java.util.Locale
import za.org.congregationassistant.data.PIONEER_OTHER_CREDIT_KIND
import za.org.congregationassistant.data.PioneerHoursEntry
import za.org.congregationassistant.data.PioneerHoursMonth
import za.org.congregationassistant.data.PioneerHoursYear
import za.org.congregationassistant.data.creditKindLabel
import za.org.congregationassistant.data.creditKindOf
import za.org.congregationassistant.data.canEnterIn
import za.org.congregationassistant.data.isAuxiliary
import za.org.congregationassistant.data.knownCreditKind
import za.org.congregationassistant.data.shownMonths
import za.org.congregationassistant.ui.components.AppCard
import za.org.congregationassistant.ui.components.MonthSelector
import za.org.congregationassistant.ui.components.SectionHeading
import za.org.congregationassistant.ui.theme.Dimens

// The words of the calendar, the table and the credit view. The web app shows the same ones:
// contracts/fixtures/mobile-pioneer-hours-v1.json "wording", which PioneerHoursContractTest reads.

/** The three ways to look at the service year, in the order of the switch. Calendar is the first shown. */
internal enum class PioneerHoursView(val label: String) {
    CALENDAR("Calendar"),
    TABLE("Table"),
    CREDIT("Credit"),
}

internal const val PIONEER_ASSIGNMENT_LABEL = "Assignment"

/** The hint under the choice, and WordPress's own refusal when credit hours come without one. */
internal const val PIONEER_CHOOSE_ASSIGNMENT_MESSAGE = "Choose the assignment for the credit hours."

internal const val PIONEER_CREDIT_HOURS_HEADING = "Credit hours"

internal const val PIONEER_CREDIT_EMPTY_MESSAGE = "No credit hours yet. Add them with a day’s hours."

internal const val PIONEER_MONTH_TOTALS_PATTERN = "Hours {hours} · Credit {credit}"

/**
 * What a month an auxiliary pioneer is no longer approved for says, in place of the ways to
 * add or change hours (the fixture's auxiliaryWording.readOnlyMonth).
 */
internal const val PIONEER_READ_ONLY_MONTH_MESSAGE =
    "You are no longer approved to auxiliary pioneer in this month. You can still read these hours and delete them."

/** WordPress's own sentences for a day saved with no time: with credit hours, and without them. */
internal const val PIONEER_EMPTY_DAY_MESSAGE = "Enter the hours or the credit hours for this day."
internal const val PIONEER_EMPTY_DAY_NO_CREDIT_MESSAGE = "Enter the hours for this day."

/** What a day of the calendar says to TalkBack; {day} is like "Tuesday 8 December". */
internal const val PIONEER_DAY_LABEL_PATTERN = "{day}, {hours}"
internal const val PIONEER_DAY_LABEL_CREDIT_PATTERN = "{day}, {hours}, credit {credit}"
internal const val PIONEER_DAY_LABEL_CREDIT_ONLY_PATTERN = "{day}, credit {credit}"
internal const val PIONEER_DAY_LABEL_EMPTY_PATTERN = "{day}, no hours"

internal const val PIONEER_CALENDAR_TAG = "pioneer-calendar"
internal const val PIONEER_CREDIT_TAG = "pioneer-credit"
internal fun pioneerCalendarDayTag(date: LocalDate) = "pioneer-calendar-day:$date"
internal fun pioneerCreditEntryTag(date: LocalDate) = "pioneer-credit-day:$date"

// ---- Calendar maths --------------------------------------------------------------------

/** The first day of each week of the grid: Monday, as the schedule's weeks start. */
internal val PIONEER_CALENDAR_FIRST_DAY = DayOfWeek.MONDAY

/** The grid's column headings, Monday to Sunday. */
internal fun pioneerCalendarWeekdays(): List<DayOfWeek> =
    List(7) { PIONEER_CALENDAR_FIRST_DAY.plus(it.toLong()) }

/** "Mon" to "Sun": the short names over the grid's columns. */
internal fun pioneerCalendarWeekdayNames(): List<String> =
    pioneerCalendarWeekdays().map { it.getDisplayName(TextStyle.SHORT, Locale.getDefault()) }

/**
 * One month as the rows of its grid: each row a week from Monday to Sunday, with null where
 * the day belongs to the month before or after. Four to six rows, seven cells each.
 */
internal fun pioneerCalendarWeeks(month: YearMonth): List<List<LocalDate?>> {
    val first = month.atDay(1)
    val before = (first.dayOfWeek.value - PIONEER_CALENDAR_FIRST_DAY.value + 7) % 7
    val cells = List<LocalDate?>(before) { null } + List(month.lengthOfMonth()) { month.atDay(it + 1) }
    val after = (7 - cells.size % 7) % 7
    return (cells + List<LocalDate?>(after) { null }).chunked(7)
}

/** "2026-12": the month a row of the table or a page of the calendar stands for. */
internal fun pioneerMonthKey(month: PioneerHoursMonth): String = "${month.year}-${month.month}"

/**
 * The months the calendar pages through and the table lists: all twelve for a regular pioneer;
 * for an auxiliary pioneer the approved months and the read-only ones (no longer approved, with
 * his own hours still in them).
 */
internal fun pioneerShownMonths(year: PioneerHoursYear): List<PioneerHoursMonth> = year.shownMonths

/**
 * The month the calendar opens on: the one the congregation is in, or the last shown month that
 * has started (August of last service year for a regular pioneer). An auxiliary pioneer whose
 * months are all still to come opens on the first of them.
 */
internal fun pioneerCalendarStartMonth(year: PioneerHoursYear): PioneerHoursMonth {
    val months = pioneerShownMonths(year).ifEmpty { year.months }
    return months.lastOrNull { !YearMonth.of(it.year, it.month).atDay(1).isAfter(year.today) }
        ?: months.first()
}

/** The month the calendar shows: the one paged to ([key]) while the shown service year holds it, else where it opens. */
internal fun pioneerCalendarMonth(year: PioneerHoursYear, key: String?): PioneerHoursMonth {
    val months = pioneerShownMonths(year).ifEmpty { year.months }
    return months.firstOrNull { pioneerMonthKey(it) == key } ?: pioneerCalendarStartMonth(year)
}

/**
 * The month the calendar shows when [key] was paged to while service year [pagedIn] was shown:
 * that month for as long as the same service year is shown, and where the calendar opens once
 * another one is. So the paging is forgotten only when the shown service year really changes,
 * not when the year already shown is chosen again or the other year could not be loaded.
 */
internal fun pioneerCalendarMonth(year: PioneerHoursYear, pagedIn: Int?, key: String?): PioneerHoursMonth =
    pioneerCalendarMonth(year, key.takeIf { pagedIn == year.serviceYear })

/** The month before ([step] -1) or after (1) [month] among the shown months; null at either end. */
internal fun pioneerCalendarNeighbour(year: PioneerHoursYear, month: PioneerHoursMonth, step: Int): PioneerHoursMonth? {
    val months = pioneerShownMonths(year)
    return months.getOrNull(months.indexOfFirst { pioneerMonthKey(it) == pioneerMonthKey(month) }.takeIf { it >= 0 }?.plus(step) ?: -1)
}

/**
 * Whether hours can be added or changed on a day: in the shown service year, not after the
 * congregation's today and, for an auxiliary pioneer, in a month he is approved for.
 */
internal fun pioneerDayCanBeEntered(year: PioneerHoursYear, date: LocalDate): Boolean {
    if (pioneerEntryRange(year)?.contains(date) != true) return false
    if (!year.isAuxiliary) return true
    return year.months.firstOrNull { it.year == date.year && it.month == date.monthValue }?.approved == true
}

/**
 * Whether [date] is in a read-only month of an auxiliary pioneer: one he is no longer approved
 * for, whose hours he can still read and remove.
 */
internal fun pioneerDayIsReadOnly(year: PioneerHoursYear, date: LocalDate): Boolean =
    year.isAuxiliary &&
        year.months.firstOrNull { it.year == date.year && it.month == date.monthValue }?.let { !it.approved } == true

/**
 * Whether a day of the grid can be tapped: one that can be entered, or a day of a read-only
 * month that holds hours (it opens to be read or removed).
 */
internal fun pioneerDayCanBeOpened(year: PioneerHoursYear, date: LocalDate): Boolean =
    pioneerDayCanBeEntered(year, date) || (pioneerDayIsReadOnly(year, date) && year.entryOn(date) != null)

/** What the calendar says above the grid: how to use it, or why this month only shows what it holds. */
internal fun pioneerCalendarHint(year: PioneerHoursYear, month: PioneerHoursMonth): String =
    if (year.canEnterIn(month)) "Tap a day to add or change its hours." else PIONEER_READ_ONLY_MONTH_MESSAGE

/** The short time of a calendar cell: "2 h 30", "2 h" for whole hours, "30 min" under an hour. */
internal fun pioneerShortDuration(minutes: Int): String {
    val hours = minutes / 60
    val rest = minutes % 60
    return when {
        rest == 0 -> "$hours h"
        hours == 0 -> "$rest min"
        else -> "$hours h $rest"
    }
}

/**
 * What a day's cell shows under its number: the time in the ministry, as the web app's does.
 * Null for a day without any; a day with credit hours carries its mark, with or without it.
 */
internal fun pioneerCalendarCellTime(entry: PioneerHoursEntry?): String? =
    entry?.minutes?.takeIf { it > 0 }?.let(::pioneerShortDuration)

/** "Tuesday 8 December". */
internal fun pioneerCalendarDayName(date: LocalDate): String =
    date.format(DateTimeFormatter.ofPattern("EEEE d MMMM", Locale.getDefault()))

/** A day of the calendar in words: "Tuesday 8 December, 2 h 30 min, credit 1 h", or "..., no hours". */
internal fun pioneerCalendarDayLabel(date: LocalDate, entry: PioneerHoursEntry?): String {
    val pattern = when {
        entry == null || entry.minutes + entry.creditMinutes == 0 -> PIONEER_DAY_LABEL_EMPTY_PATTERN
        entry.creditMinutes == 0 -> PIONEER_DAY_LABEL_PATTERN
        entry.minutes == 0 -> PIONEER_DAY_LABEL_CREDIT_ONLY_PATTERN
        else -> PIONEER_DAY_LABEL_CREDIT_PATTERN
    }
    return pattern
        .replace("{day}", pioneerCalendarDayName(date))
        .replace("{hours}", pioneerDuration(entry?.minutes ?: 0))
        .replace("{credit}", pioneerDuration(entry?.creditMinutes ?: 0))
}

/** "Hours 23 h 30 min · Credit 8 h", or "Hours 23 h 30 min" when credit is disabled. */
internal fun pioneerMonthTotalsLabel(month: PioneerHoursMonth, allowCredit: Boolean = true): String =
    if (!allowCredit) {
        "Hours ${pioneerDuration(month.minutes)}"
    } else {
        pioneerTotalsLabel(month.minutes, month.creditMinutes)
    }

/** "Hours 23 h 30 min · Credit 8 h". */
internal fun pioneerTotalsLabel(minutes: Int, creditMinutes: Int): String = PIONEER_MONTH_TOTALS_PATTERN
    .replace("{hours}", pioneerDuration(minutes))
    .replace("{credit}", pioneerDuration(creditMinutes))

// ---- Credit hours ----------------------------------------------------------------------

/** One assignment's credit time in the shown service year. */
internal data class PioneerCreditTotal(val kind: String, val label: String, val minutes: Int)

/** The days with credit time in the shown service year, newest first. */
internal fun pioneerCreditEntries(year: PioneerHoursYear): List<PioneerHoursEntry> =
    year.months.flatMap(PioneerHoursMonth::entries).filter { it.creditMinutes > 0 }.sortedByDescending(PioneerHoursEntry::date)

/**
 * The credit time by assignment, in WordPress's order, only the assignments that have time.
 * WordPress sends no such totals: the days shown are added up. A kind this app is not told
 * about, or a day with none, counts under "Other approved assignment".
 */
internal fun pioneerCreditTotals(year: PioneerHoursYear): List<PioneerCreditTotal> {
    val minutes = pioneerCreditEntries(year)
        .groupBy { year.creditKindOf(it) ?: PIONEER_OTHER_CREDIT_KIND }
        .mapValues { (_, days) -> days.sumOf(PioneerHoursEntry::creditMinutes) }
    val order = year.creditKinds.map { it.kind } + PIONEER_OTHER_CREDIT_KIND
    return order.distinct().mapNotNull { kind ->
        minutes[kind]?.let { PioneerCreditTotal(kind, year.creditKindLabel(kind), it) }
    }
}

/**
 * The assignment the day form starts on once credit time is typed: the one saved last from
 * this screen ([lastSaved]), else the one of the latest day with credit time in the shown
 * service year. Null when there is neither: the pioneer then chooses.
 */
internal fun pioneerDefaultCreditKind(year: PioneerHoursYear, lastSaved: String?): String? {
    fun offered(kind: String?): String? = year.knownCreditKind(kind)?.takeIf { known -> year.creditKinds.any { it.kind == known } }
    return offered(lastSaved)
        ?: pioneerCreditEntries(year).firstNotNullOfOrNull { offered(it.creditKind) }
}

/**
 * The assignment the day form holds: the one tapped or saved with the day ([picked]; a kind
 * the list does not offer reads as "other"), else [default]. Null when nothing is chosen yet.
 */
internal fun pioneerChosenCreditKind(year: PioneerHoursYear, picked: String?, default: String?): String? =
    (year.knownCreditKind(picked) ?: default)?.takeIf { chosen -> year.creditKinds.any { it.kind == chosen } }

// ---- The calendar ----------------------------------------------------------------------

/**
 * One month of the service year as a grid of days, Monday first. A day shows its number, its
 * time once it has hours and a mark when it has credit hours; today has a frame. A day to come
 * is dimmed and cannot be tapped. Under the grid are the month's totals.
 */
@Composable
internal fun PioneerHoursCalendar(
    year: PioneerHoursYear,
    month: PioneerHoursMonth,
    /** False while the year loads or a day is being saved: the days wait. */
    enabled: Boolean,
    onShowMonth: (PioneerHoursMonth) -> Unit,
    onDay: (LocalDate) -> Unit,
) {
    val previous = pioneerCalendarNeighbour(year, month, -1)
    val next = pioneerCalendarNeighbour(year, month, 1)
    val weeks = remember(month.year, month.month) { pioneerCalendarWeeks(YearMonth.of(month.year, month.month)) }
    val entries = remember(month) { month.entries.associateBy(PioneerHoursEntry::date) }
    Column(
        modifier = Modifier.fillMaxWidth().testTag(PIONEER_CALENDAR_TAG),
        verticalArrangement = Arrangement.spacedBy(Dimens.spaceSm),
    ) {
        MonthSelector(
            label = "${pioneerMonthName(month.month)} ${month.year}",
            previousDescription = "Previous month",
            nextDescription = "Next month",
            enabled = true,
            onPrevious = { previous?.let(onShowMonth) },
            onNext = { next?.let(onShowMonth) },
            canGoPrevious = previous != null,
            canGoNext = next != null,
        )
        Text(
            pioneerCalendarHint(year, month),
            style = MaterialTheme.typography.bodyMedium,
            color = MaterialTheme.colorScheme.onSurfaceVariant,
        )
        // The names of the days are read with each day, so the headings are for the eye only.
        Row(modifier = Modifier.fillMaxWidth().clearAndSetSemantics {}) {
            pioneerCalendarWeekdayNames().forEach { name ->
                Text(
                    name,
                    style = MaterialTheme.typography.labelMedium,
                    color = MaterialTheme.colorScheme.onSurfaceVariant,
                    textAlign = TextAlign.Center,
                    maxLines = 1,
                    modifier = Modifier.weight(1f),
                )
            }
        }
        weeks.forEach { week ->
            Row(modifier = Modifier.fillMaxWidth()) {
                week.forEach { date ->
                    if (date == null) {
                        Spacer(Modifier.weight(1f))
                    } else {
                        PioneerCalendarDay(
                            date = date,
                            entry = entries[date],
                            today = date == year.today,
                            canBeEntered = pioneerDayCanBeEntered(year, date),
                            canBeOpened = pioneerDayCanBeOpened(year, date),
                            allowCredit = year.allowCredit,
                            enabled = enabled,
                            onDay = onDay,
                        )
                    }
                }
            }
        }
        Text(
            pioneerMonthTotalsLabel(month, allowCredit = year.allowCredit),
            style = MaterialTheme.typography.bodyLarge,
            fontWeight = FontWeight.SemiBold,
        )
        if (year.allowCredit) {
            // Each day says its credit hours itself, so this key to the mark is for the eye only.
            Row(
                modifier = Modifier.clearAndSetSemantics {},
                verticalAlignment = Alignment.CenterVertically,
                horizontalArrangement = Arrangement.spacedBy(Dimens.spaceSm),
            ) {
                PioneerCreditMark()
                Text(
                    "Day with credit hours",
                    style = MaterialTheme.typography.bodyMedium,
                    color = MaterialTheme.colorScheme.onSurfaceVariant,
                )
            }
        }
    }
}

/** The small diamond of a day with credit hours: a shape of its own, not a colour of the time. */
@Composable
private fun PioneerCreditMark() {
    Box(
        Modifier
            .padding(CREDIT_MARK_SIZE / 4)
            .size(CREDIT_MARK_SIZE)
            .rotate(45f)
            .background(MaterialTheme.colorScheme.tertiary),
    )
}

@Composable
private fun RowScope.PioneerCalendarDay(
    date: LocalDate,
    entry: PioneerHoursEntry?,
    today: Boolean,
    /** Hours can be added or changed on this day. */
    canBeEntered: Boolean,
    /** The day can be tapped: [canBeEntered], or a day with hours in a read-only month. */
    canBeOpened: Boolean,
    allowCredit: Boolean,
    enabled: Boolean,
    onDay: (LocalDate) -> Unit,
) {
    val label = pioneerCalendarDayLabel(date, entry)
    val frame = if (today) {
        Modifier.border(TODAY_FRAME_WIDTH, MaterialTheme.colorScheme.primary, MaterialTheme.shapes.small)
    } else {
        Modifier
    }
    Column(
        modifier = Modifier
            .weight(1f)
            .heightIn(min = CALENDAR_DAY_MIN_HEIGHT)
            .padding(1.dp)
            .clip(MaterialTheme.shapes.small)
            .then(frame)
            .testTag(pioneerCalendarDayTag(date))
            .clickable(
                enabled = canBeOpened && enabled,
                role = Role.Button,
                onClickLabel = when {
                    !canBeEntered -> "Show hours"
                    entry != null -> "Change hours"
                    else -> "Add hours"
                },
            ) { onDay(date) }
            .semantics(mergeDescendants = true) {
                contentDescription = label
                if (today) stateDescription = "Today"
            }
            // A day that cannot be opened is dimmed; TalkBack says it is not available.
            .alpha(if (canBeOpened) 1f else DIMMED_DAY_ALPHA)
            .padding(vertical = Dimens.spaceXs),
        horizontalAlignment = Alignment.CenterHorizontally,
        verticalArrangement = Arrangement.spacedBy(2.dp),
    ) {
        Text(
            date.dayOfMonth.toString(),
            style = MaterialTheme.typography.bodyMedium,
            fontWeight = if (today) FontWeight.Bold else null,
            modifier = Modifier.clearAndSetSemantics {},
        )
        pioneerCalendarCellTime(entry)?.let { time ->
            Text(
                time,
                style = MaterialTheme.typography.labelSmall,
                textAlign = TextAlign.Center,
                maxLines = 2,
                modifier = Modifier.clearAndSetSemantics {},
            )
        }
        if (allowCredit && entry != null && entry.creditMinutes > 0) PioneerCreditMark()
    }
}

private val CALENDAR_DAY_MIN_HEIGHT = 56.dp
private val CREDIT_MARK_SIZE = 8.dp
private val TODAY_FRAME_WIDTH = 2.dp
private const val DIMMED_DAY_ALPHA = 0.38f

// ---- The credit view -------------------------------------------------------------------

/**
 * Credit hours of the shown service year: the total, the time by approved assignment, and the
 * days with credit time, newest first. Tapping a day opens it in the day form.
 */
@Composable
internal fun PioneerCreditHours(
    year: PioneerHoursYear,
    enabled: Boolean,
    onDay: (LocalDate) -> Unit,
) {
    val days = remember(year.months) { pioneerCreditEntries(year) }
    val totals = remember(year.months, year.creditKinds) { pioneerCreditTotals(year) }
    Column(
        modifier = Modifier.fillMaxWidth().testTag(PIONEER_CREDIT_TAG),
        verticalArrangement = Arrangement.spacedBy(Dimens.spaceSm),
    ) {
        SectionHeading(PIONEER_CREDIT_HOURS_HEADING)
        if (days.isEmpty()) {
            Text(PIONEER_CREDIT_EMPTY_MESSAGE, style = MaterialTheme.typography.bodyLarge)
            return@Column
        }
        Text(
            pioneerServiceYearLabel(year.serviceYear),
            style = MaterialTheme.typography.bodyMedium,
            color = MaterialTheme.colorScheme.onSurfaceVariant,
        )
        // By assignment, then the total, as the table's months end with theirs.
        totals.forEach { total ->
            PioneerCreditRow(label = total.label, time = pioneerDuration(total.minutes))
            HorizontalDivider()
        }
        PioneerCreditRow(
            label = "Total",
            time = pioneerDuration(year.totalCreditMinutes),
            fontWeight = FontWeight.SemiBold,
        )
        Text(
            "Tap a day to change its hours.",
            style = MaterialTheme.typography.bodyMedium,
            color = MaterialTheme.colorScheme.onSurfaceVariant,
        )
        days.forEach { entry ->
            val kind = year.creditKindLabel(entry.creditKind)
            val time = pioneerDuration(entry.creditMinutes)
            AppCard(
                modifier = Modifier
                    .testTag(pioneerCreditEntryTag(entry.date))
                    .clip(MaterialTheme.shapes.large)
                    .clickable(enabled = enabled, role = Role.Button, onClickLabel = "Change hours") { onDay(entry.date) }
                    .semantics(mergeDescendants = true) {},
                verticalArrangement = Arrangement.spacedBy(Dimens.spaceXs),
            ) {
                Text(friendlyDate(entry.date.toString()), style = MaterialTheme.typography.titleSmall)
                Text(kind, style = MaterialTheme.typography.bodyLarge)
                Text(time, style = MaterialTheme.typography.bodyLarge, fontWeight = FontWeight.SemiBold)
                entry.note.takeIf(String::isNotEmpty)?.let { Text(it, style = MaterialTheme.typography.bodyMedium) }
            }
        }
    }
}

@Composable
private fun PioneerCreditRow(label: String, time: String, fontWeight: FontWeight? = null) {
    Row(
        modifier = Modifier
            .fillMaxWidth()
            .heightIn(min = Dimens.minTouchTarget)
            .padding(vertical = Dimens.spaceSm)
            .semantics(mergeDescendants = true) { contentDescription = "$label: $time" },
        verticalAlignment = Alignment.CenterVertically,
        horizontalArrangement = Arrangement.spacedBy(Dimens.spaceMd),
    ) {
        Text(label, style = MaterialTheme.typography.bodyLarge, fontWeight = fontWeight, modifier = Modifier.weight(1f))
        Text(time, style = MaterialTheme.typography.bodyLarge, fontWeight = fontWeight, textAlign = TextAlign.End)
    }
}

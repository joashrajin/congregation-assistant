package za.org.congregationassistant.ui.screens

import androidx.compose.foundation.layout.Arrangement
import androidx.compose.foundation.layout.Column
import androidx.compose.foundation.layout.FlowRow
import androidx.compose.foundation.layout.Spacer
import androidx.compose.foundation.layout.fillMaxWidth
import androidx.compose.foundation.layout.height
import androidx.compose.foundation.layout.heightIn
import androidx.compose.foundation.layout.size
import androidx.compose.foundation.lazy.LazyListScope
import androidx.compose.foundation.text.KeyboardOptions
import androidx.compose.material3.Button
import androidx.compose.material3.FilledTonalButton
import androidx.compose.material3.LinearProgressIndicator
import androidx.compose.material3.MaterialTheme
import androidx.compose.material3.OutlinedButton
import androidx.compose.material3.OutlinedTextField
import androidx.compose.material3.Text
import androidx.compose.runtime.Composable
import androidx.compose.runtime.getValue
import androidx.compose.runtime.mutableStateOf
import androidx.compose.runtime.remember
import androidx.compose.runtime.rememberCoroutineScope
import androidx.compose.runtime.rememberUpdatedState
import androidx.compose.runtime.setValue
import androidx.compose.ui.Alignment
import androidx.compose.ui.Modifier
import androidx.compose.ui.platform.testTag
import androidx.compose.ui.res.painterResource
import androidx.compose.ui.semantics.LiveRegionMode
import androidx.compose.ui.semantics.contentDescription
import androidx.compose.ui.semantics.heading
import androidx.compose.ui.semantics.liveRegion
import androidx.compose.ui.semantics.semantics
import androidx.compose.ui.text.font.FontWeight
import androidx.compose.ui.text.input.KeyboardType
import androidx.compose.ui.unit.dp
import java.math.BigDecimal
import java.math.RoundingMode
import java.time.LocalDate
import java.time.Month
import java.time.YearMonth
import java.time.format.DateTimeFormatter
import java.time.format.TextStyle
import java.util.Locale
import kotlinx.coroutines.launch
import za.org.congregationassistant.R
import za.org.congregationassistant.data.CreditHoursInput
import za.org.congregationassistant.data.PioneerHoursCarryForward
import za.org.congregationassistant.data.PioneerHoursMonth
import za.org.congregationassistant.data.PioneerHoursYear
import za.org.congregationassistant.data.SelfReport
import za.org.congregationassistant.data.SelfReportInput
import za.org.congregationassistant.data.SelfReportMonth
import za.org.congregationassistant.data.SelfReportOverview
import za.org.congregationassistant.data.SelfReportPerson
import za.org.congregationassistant.data.isAuxiliary
import za.org.congregationassistant.ui.SelfReportDraftState
import za.org.congregationassistant.ui.SelfReportUiState
import za.org.congregationassistant.ui.components.AppCard
import za.org.congregationassistant.ui.PioneerHoursSummaryUiState
import za.org.congregationassistant.ui.components.InfoPanel
import za.org.congregationassistant.ui.components.InfoPanelSeverity
import za.org.congregationassistant.ui.components.SectionHeading
import za.org.congregationassistant.ui.components.StatusBadge
import za.org.congregationassistant.ui.components.StatusKind
import za.org.congregationassistant.ui.components.ToggleRow
import za.org.congregationassistant.ui.monthlyReportPromptText
import za.org.congregationassistant.ui.theme.Dimens

internal const val SELF_REPORT_OPEN_TAG = "self-report-open"
internal const val SELF_REPORT_HIDE_TAG = "self-report-hide"
internal const val SELF_REPORT_SEND_TAG = "self-report-send"
internal const val SELF_REPORT_PIONEER_PREFILL_TAG = "self-report-pioneer-prefill"
internal const val SELF_REPORT_CARRY_FORWARD_TAG = "self-report-carry-forward"
internal const val CREDIT_HOURS_TAG = "credit-hours"

/** Service year (1 September to 31 August) a calendar month belongs to. */
internal fun pioneerServiceYearForMonth(year: Int, month: Int): Int =
    if (month >= 9) year + 1 else year

/**
 * Prefill summary computed from a pioneer's own monthly log totals. Credit time is never part of
 * [wholeHours] or [leftoverMinutes]: the report has a box of its own for it, or leaves it out.
 */
data class PioneerLogPrefill(
    val wholeHours: Int,
    val loggedMinutes: Int,
    val creditMinutes: Int,
    val leftoverMinutes: Int,
)

/**
 * Only the phone's own publisher may fill in from his private log (GET /me offers it to
 * pioneers, field missionaries and approved auxiliary pioneers only).
 */
internal fun canPrefillFromPioneerLog(person: SelfReportPerson, pioneerHoursAvailable: Boolean): Boolean =
    person.isSelf && pioneerHoursAvailable

/** Whole hours and leftover minutes from a pioneer month's logged minutes, with its credit minutes beside them. */
internal fun pioneerLogPrefillFromMonth(month: PioneerHoursMonth?, includeCredit: Boolean = true): PioneerLogPrefill {
    val logged = month?.minutes ?: 0
    val credit = if (includeCredit) month?.creditMinutes ?: 0 else 0
    return PioneerLogPrefill(
        wholeHours = logged / 60,
        loggedMinutes = logged,
        creditMinutes = credit,
        leftoverMinutes = logged % 60,
    )
}

/** One month of [year]'s log as the report form takes it; an auxiliary pioneer's has no credit time. */
internal fun pioneerLogPrefill(year: PioneerHoursYear, ofYear: Int, ofMonth: Int): PioneerLogPrefill =
    pioneerLogPrefillFromMonth(
        year.months.firstOrNull { it.year == ofYear && it.month == ofMonth },
        includeCredit = !year.isAuxiliary,
    )

/**
 * Carry-forward is offered only when the month is due (1st of next month is not in the future) and
 * has leftover minutes. Without a box for credit hours WordPress counts credit time among what is
 * left over, so a month with credit time carries nothing.
 */
internal fun canCarryForwardPioneerMinutes(
    entry: SelfReportMonth,
    prefill: PioneerLogPrefill?,
    reportsCredit: Boolean = false,
): Boolean =
    prefill != null && entry.due && prefill.leftoverMinutes > 0 && (reportsCredit || prefill.creditMinutes == 0)

/** Credit time as the report's credit box takes it: hours with two decimals at most ("7.5"). */
internal fun pioneerCreditHoursText(minutes: Int): String =
    BigDecimal(minutes).divide(BigDecimal(60), 2, RoundingMode.HALF_UP).stripTrailingZeros().toPlainString()

/** What the note says after "Use my pioneer log"; [before] is the draft it changed. */
internal fun pioneerLogPrefillSummary(
    prefill: PioneerLogPrefill,
    monthLabel: String,
    reportsCredit: Boolean = false,
    before: SelfReportDraftState? = null,
): String {
    if (prefill.loggedMinutes + prefill.creditMinutes == 0) {
        return "No pioneer hours are logged for $monthLabel."
    }
    fun counted(number: String, unit: String) = "$number $unit${if (number == "1") "" else "s"}"
    val filled = listOfNotNull(
        counted(prefill.wholeHours.toString(), "hour").takeIf { prefill.loggedMinutes > 0 },
        counted(pioneerCreditHoursText(prefill.creditMinutes), "credit hour").takeIf { reportsCredit && prefill.creditMinutes > 0 },
    ).joinToString(" and ")
    return listOfNotNull(
        "Filled in $filled from your pioneer log.".takeIf { filled.isNotEmpty() },
        "${prefill.leftoverMinutes} min left over.".takeIf { prefill.leftoverMinutes > 0 },
        "Your credit time (${pioneerDuration(prefill.creditMinutes)}) is not included."
            .takeIf { !reportsCredit && prefill.creditMinutes > 0 },
        "No ministry hours are logged, so that box was emptied."
            .takeIf { reportsCredit && prefill.loggedMinutes == 0 && !before?.hours.isNullOrBlank() },
        "No credit hours are logged, so that box was emptied."
            .takeIf { reportsCredit && prefill.creditMinutes == 0 && !before?.creditHours.isNullOrBlank() },
    ).joinToString(" ")
}

internal fun selfReportDraftKey(participantId: String, year: Int, month: Int): String =
    "$participantId|$year|$month"

/**
 * The draft after "Use my pioneer log" answered with [prefill]: only its hours, and its credit
 * hours when the report has a box for them, change, so the studies, remarks and ticks typed while
 * the log was loading stay. With the credit box both boxes become what the log holds, so a kind of
 * time that is not logged empties its box; without it only logged ministry time changes the hours.
 * Nothing logged at all (or no log) is not a report of 0 hours: then what was typed stays too.
 */
internal fun SelfReportDraftState.withPioneerLogPrefill(
    prefill: PioneerLogPrefill?,
    reportsCredit: Boolean = false,
): SelfReportDraftState {
    if (prefill == null || prefill.loggedMinutes + prefill.creditMinutes == 0) return this
    val loggedHours = prefill.wholeHours.toString().takeIf { prefill.loggedMinutes > 0 }
    if (!reportsCredit) return copy(hours = loggedHours ?: hours)
    return copy(
        hours = loggedHours.orEmpty(),
        creditHours = if (prefill.creditMinutes > 0) pioneerCreditHoursText(prefill.creditMinutes) else "",
    )
}

/** What a decimal hours box keeps of what was typed: a decimal comma counts as a point. */
internal fun decimalHoursTyped(typed: String): String =
    typed.replace(',', '.').filter { it.isDigit() || it == '.' }.take(6)

internal fun initialSelfReportDraft(person: SelfReportPerson, entry: SelfReportMonth): SelfReportDraftState {
    val report = entry.report
    return SelfReportDraftState(
        sharedInMinistry = report?.sharedInMinistry ?: false,
        bibleStudies = report?.bibleStudies?.toString().orEmpty(),
        auxiliaryPioneer = selfReportAuxiliaryDefault(person, entry),
        hours = report?.hours?.let(::selfReportHoursLabel).orEmpty(),
        creditHours = report?.creditHours?.let(::selfReportHoursLabel).orEmpty(),
        remarks = report?.remarks.orEmpty(),
        error = null,
        loaded = report,
    )
}

private const val MAX_REPORT_HOURS = 744
private const val MAX_REPORT_REMARKS = 1_000

internal fun selfReportMonthLabel(month: Int, year: Int): String =
    "${Month.of(month).getDisplayName(TextStyle.FULL, Locale.getDefault())} $year"

/** Whole and quarter hours without a trailing ".0". */
internal fun selfReportHoursLabel(hours: String): String =
    hours.toBigDecimalOrNull()?.stripTrailingZeros()?.toPlainString() ?: hours

internal fun selfReportSummary(report: SelfReport): String = buildList {
    add(if (report.sharedInMinistry) "Shared in the ministry" else "Did not share in the ministry")
    if (report.bibleStudies > 0) {
        add("${report.bibleStudies} Bible ${if (report.bibleStudies == 1) "study" else "studies"}")
    }
    if (report.auxiliaryPioneer) add("Auxiliary pioneer")
    report.hours?.let { add("${selfReportHoursLabel(it)} hours") }
    // Beside the hours, never part of them.
    report.creditHours?.let { add("${selfReportHoursLabel(it)} credit hours") }
}.joinToString(" · ")

/** "Send report for March 2030" or "Correct report for March 2030", for screen readers. */
internal fun selfReportActionDescription(sent: Boolean, monthLabel: String, early: Boolean = false): String = when {
    sent -> "Correct report for $monthLabel"
    early -> "Send report for $monthLabel early"
    else -> "Send report for $monthLabel"
}

/** "1 December 2026". */
internal fun selfReportDayLabel(date: LocalDate): String =
    "${date.dayOfMonth} ${date.month.getDisplayName(TextStyle.FULL, Locale.getDefault())} ${date.year}"

/**
 * A month WordPress does not ask for yet (still running) or at all (before the
 * publisher joined) says so instead of "Not sent yet."
 */
internal fun selfReportStatusLabel(entry: SelfReportMonth, person: SelfReportPerson): String {
    val dueFrom = entry.dueFrom
    return when {
        entry.report != null || entry.due -> selfReportSentLabel(entry.report, person)
        dueFrom != null -> "Due from ${selfReportDayLabel(dueFrom)}. You can send it early."
        else -> "No report is needed for this month: it was before joining the congregation."
    }
}

/**
 * Whether My report offers Send report, Send early or Correct report for a month: not for one the
 * secretary recorded ([SelfReport.locked]), nor for one from before the publisher joined (no
 * report, and no [SelfReportMonth.dueFrom]).
 */
internal fun selfReportMonthCanSend(entry: SelfReportMonth): Boolean =
    entry.report?.locked != true && (entry.report != null || entry.dueFrom != null)

/**
 * The month whose form opens by itself from More > My report: the first that is due and not sent.
 * Null when there is none; then the page shows what was sent, and a running month waits for Send early.
 */
internal fun selfReportMonthToSend(person: SelfReportPerson): SelfReportMonth? =
    person.months.filter { it.due && it.report == null }.minByOrNull { it.year * 12 + it.month }

/** Who sent it. The Correct report button below shows when it can still change. */
internal fun selfReportSentLabel(report: SelfReport?, person: SelfReportPerson): String = when {
    report == null -> "Not sent yet."
    report.sentBy == "congregation" -> "Recorded by the secretary. Ask the secretary if it needs to change."
    report.sentBy == "you" -> "Sent by you."
    report.sentBy == "publisher" -> "Sent by ${person.displayName}."
    else -> "Sent by someone who reports for this publisher."
}

/** Regular and special pioneers and field missionaries all report hours and never an auxiliary month. */
internal fun isOngoingPioneer(person: SelfReportPerson): Boolean = person.pioneerStatus != "none"

/**
 * Whether a month's form starts with "Auxiliary pioneer" ticked: as the report sent says, or for
 * one not sent yet, when the publisher is a continuous auxiliary pioneer or his application for
 * that month was approved. Never for a pioneer, who reports no auxiliary month.
 */
internal fun selfReportAuxiliaryDefault(person: SelfReportPerson, entry: SelfReportMonth): Boolean =
    entry.report?.auxiliaryPioneer
        ?: (!isOngoingPioneer(person) && (person.isContinuousAuxiliary || entry.auxiliaryApproved))

/** Bible studies, hours, or auxiliary pioneering all mean the publisher shared in the ministry. */
internal fun selfReportImpliesMinistry(studies: Int, auxiliary: Boolean, hours: BigDecimal?): Boolean =
    studies > 0 || auxiliary || (hours != null && hours > BigDecimal.ZERO)

internal sealed interface SelfReportDraft {
    data class Valid(val input: SelfReportInput) : SelfReportDraft
    data class Invalid(val message: String) : SelfReportDraft
}

/**
 * Check one month's form and build the exact request.
 */
internal fun selfReportDraft(
    person: SelfReportPerson,
    entry: SelfReportMonth,
    sharedInMinistry: Boolean,
    bibleStudies: String,
    auxiliaryPioneer: Boolean,
    hours: String,
    remarks: String,
    creditHours: String = "",
): SelfReportDraft {
    val studies = bibleStudies.trim().ifEmpty { "0" }.toIntOrNull()?.takeIf { it in 0..999 }
        ?: return SelfReportDraft.Invalid("Enter Bible studies as a whole number from 0 to 999.")
    val pioneer = isOngoingPioneer(person)
    val auxiliary = !pioneer && auxiliaryPioneer
    val hoursValue = if (pioneer || auxiliary) hours.trim().takeIf(String::isNotEmpty) else null
    val parsedHours = hoursValue?.let { raw ->
        raw.toBigDecimalOrNull()
            ?.takeIf { it >= BigDecimal.ZERO && it <= BigDecimal(MAX_REPORT_HOURS) && it.stripTrailingZeros().scale() <= 2 }
            ?: return SelfReportDraft.Invalid("Enter hours as a number from 0 to $MAX_REPORT_HOURS, for example 12 or 12.5.")
    }
    // Sent only for a person with the box; an emptied one is sent as none.
    val credit = if (person.reportsCredit) {
        val parsed = creditHours.trim().ifEmpty { "0" }.toBigDecimalOrNull()
            ?.takeIf { it >= BigDecimal.ZERO && it <= BigDecimal(MAX_REPORT_HOURS) && it.stripTrailingZeros().scale() <= 2 }
            ?: return SelfReportDraft.Invalid("Enter credit hours as a number from 0 to $MAX_REPORT_HOURS, for example 12 or 12.5.")
        CreditHoursInput(parsed.takeIf { it > BigDecimal.ZERO }?.stripTrailingZeros()?.toPlainString())
    } else {
        null
    }
    val trimmedRemarks = remarks.trim()
    if (trimmedRemarks.length > MAX_REPORT_REMARKS) {
        return SelfReportDraft.Invalid("Keep comments under $MAX_REPORT_REMARKS characters.")
    }
    val worked = selfReportImpliesMinistry(studies, auxiliary, parsedHours)
    return SelfReportDraft.Valid(
        SelfReportInput(
            participantId = person.participantId,
            month = entry.month,
            year = entry.year,
            sharedInMinistry = sharedInMinistry || worked,
            bibleStudies = studies,
            auxiliaryPioneer = auxiliary,
            hours = parsedHours?.stripTrailingZeros()?.toPlainString(),
            remarks = trimmedRemarks,
            credit = credit,
        ),
    )
}

/** What the "Ministry Goal & Progress" card says. */
internal data class MinistryGoalProgress(
    val isPioneer: Boolean,
    val targetHours: Int,
    /** From 0 to 1; null while there is no figure to show (the log is loading, or could not be read). */
    val fraction: Float?,
    /** "32 h 30 min of 50 hours", or "November report: 62 of 50 hours" for a sent report. */
    val completedLabel: String?,
    /** "17 h 30 min to go" or "Goal reached". */
    val remainingLabel: String?,
    /** That the logged hours are loading or could not be loaded. */
    val notice: String? = null,
)

internal const val GOAL_LOG_LOADING_MESSAGE = "Loading your logged hours…"
internal const val GOAL_LOG_FAILED_MESSAGE = "Your logged hours could not be loaded. Pull down to try again."
internal const val GOAL_LOG_STALE_MESSAGE = "Your logged hours could not be updated. Pull down to try again."

/**
 * The month whose sent report the goal card shows: the newest month that has a report, else the
 * first month WordPress lists (last month, the one normally sent next).
 */
internal fun selfReportGoalMonth(person: SelfReportPerson): SelfReportMonth? =
    person.months.filter { it.report != null }.maxByOrNull { it.year * 12 + it.month }
        ?: person.months.firstOrNull()

/** "November report: 62 of 50 hours" with what is left; "0 of 50 hours" when nothing was sent. */
private fun reportGoalProgress(
    isPioneer: Boolean,
    targetHours: Int,
    entry: SelfReportMonth?,
    notice: String? = null,
): MinistryGoalProgress {
    // Towards a regular pioneer's goal credit hours count too, as on the Pioneer hours screen; the card says so.
    val credit = entry?.report?.creditHours?.toBigDecimalOrNull()?.takeIf { isPioneer && it > BigDecimal.ZERO }
    val hours = (entry?.report?.hours?.toBigDecimalOrNull() ?: BigDecimal.ZERO).add(credit ?: BigDecimal.ZERO)
    val remaining = BigDecimal(targetHours).subtract(hours).coerceAtLeast(BigDecimal.ZERO)
    val figure = "${formatHoursValue(hours)} of $targetHours hours"
    return MinistryGoalProgress(
        isPioneer = isPioneer,
        targetHours = targetHours,
        fraction = (hours.toDouble() / targetHours).coerceIn(0.0, 1.0).toFloat(),
        completedLabel = if (entry?.report != null) "${pioneerMonthName(entry.month)} report: $figure" else figure,
        remainingLabel = when {
            remaining <= BigDecimal.ZERO -> "Goal reached"
            remaining.compareTo(BigDecimal.ONE) == 0 -> "1 hour to go"
            else -> "${formatHoursValue(remaining)} hours to go"
        },
        notice = listOfNotNull(
            credit?.let { "With ${formatHoursValue(it)} credit ${if (it.compareTo(BigDecimal.ONE) == 0) "hour" else "hours"}." },
            notice,
        ).joinToString(" ").ifEmpty { null },
    )
}

/**
 * Progress for the Field service page's goal card, or null for a publisher without a goal (a
 * special pioneer or a field missionary has none either).
 *
 * Only this phone's own regular pioneer, or its own publisher in a month he is approved to
 * auxiliary pioneer in, has the private daily log ([log] is null on any other phone). When the
 * log has time this month, the card shows the running month from it, worded as the Pioneer
 * hours screen words it; a report already sent for that same month is shown instead when it
 * holds more, so the figure never drops when time is logged (the larger, never the sum). An
 * auxiliary pioneer's goal is the 30 or 15 hours he chose for the month, and only his time in
 * the ministry counts. While a regular pioneer's log has not been read the card says so and
 * shows no figure; when it could not be read the card says that, with a sent report beside it
 * when there is one.
 *
 * Everyone else (someone the phone reports for, an auxiliary pioneer whose
 * running month is not approved or whose log is not read yet, and the own pioneer with nothing
 * logged this month) gets a sent report: [selfReportGoalMonth], which also decides whether the
 * month counts as an auxiliary pioneer month. A sent report for the very month an auxiliary
 * pioneer chose a goal for is measured against that goal, any other auxiliary month against 30.
 */
internal fun ministryGoalProgress(
    person: SelfReportPerson,
    log: PioneerHoursSummaryUiState? = null,
): MinistryGoalProgress? {
    val isPioneer = isOngoingPioneer(person)
    if (isPioneer && person.pioneerStatus != "regular") return null
    val ownLog = log?.takeIf {
        when {
            !person.isSelf -> false
            // A regular pioneer's log, also while it is still unread; never an auxiliary one left from before.
            person.pioneerStatus == "regular" -> it.month?.let { month -> month.auxiliary || month.totalsOnly } != true
            // An auxiliary pioneer's log only once it is read and says this month is approved.
            person.pioneerStatus == "none" -> it.month?.let { month -> month.auxiliary && month.approved } == true
            else -> false
        }
    }
    val logged = ownLog?.month
    if (ownLog != null && logged != null && logged.doneMinutes > 0) {
        val stale = GOAL_LOG_STALE_MESSAGE.takeIf { ownLog.failed }
        val targetHours = logged.goalMinutes / 60
        val sameMonth = person.months.firstOrNull { it.year == logged.year && it.month == logged.month }
        val sent = sameMonth?.report
        val reportHours = listOfNotNull(sent?.hours, sent?.creditHours.takeIf { isPioneer })
            .mapNotNull(String::toBigDecimalOrNull)
            .fold(BigDecimal.ZERO, BigDecimal::add)
        if (reportHours.multiply(BigDecimal(60)) > BigDecimal(logged.doneMinutes)) {
            return reportGoalProgress(isPioneer = isPioneer, targetHours = targetHours, entry = sameMonth, notice = stale)
        }
        val progress = PioneerProgress(doneMinutes = logged.doneMinutes, goalMinutes = logged.goalMinutes)
        return MinistryGoalProgress(
            isPioneer = isPioneer,
            targetHours = targetHours,
            fraction = progress.fraction,
            completedLabel = pioneerProgressLabel(progress),
            remainingLabel = pioneerRemainingLabel(progress),
            notice = stale,
        )
    }

    val entry = selfReportGoalMonth(person)
    // An approved application for the month counts as an auxiliary month before its report is sent.
    val auxiliary = !isPioneer && entry != null && (
        entry.report?.auxiliaryPioneer ?: (person.isContinuousAuxiliary || entry.auxiliaryApproved)
        )
    if (!isPioneer && !auxiliary) return null
    val targetHours = when {
        isPioneer -> 50
        // The goal chosen for this very month; another auxiliary month keeps the usual 30.
        logged != null && logged.auxiliary && entry?.year == logged.year && entry.month == logged.month ->
            logged.goalMinutes / 60
        else -> 30
    }
    if (ownLog != null && logged == null) {
        // The log's total is not known: never shown as 0.
        return if (ownLog.failed && entry?.report != null) {
            reportGoalProgress(isPioneer, targetHours, entry, notice = GOAL_LOG_FAILED_MESSAGE)
        } else {
            MinistryGoalProgress(
                isPioneer = isPioneer,
                targetHours = targetHours,
                fraction = null,
                completedLabel = null,
                remainingLabel = null,
                notice = if (ownLog.failed) GOAL_LOG_FAILED_MESSAGE else GOAL_LOG_LOADING_MESSAGE,
            )
        }
    }
    if (entry == null) return null
    // An earlier read said nothing was logged and the newest one failed: that 0 may be old.
    val stale = GOAL_LOG_STALE_MESSAGE.takeIf { ownLog?.failed == true }
    return reportGoalProgress(isPioneer, targetHours, entry, notice = stale)
}

/** Progress and Pioneer Goal Dashboard tile. */
@Composable
private fun SelfReportProgressDashboard(progress: MinistryGoalProgress) {
    AppCard(
        containerColor = MaterialTheme.colorScheme.primaryContainer,
        contentColor = MaterialTheme.colorScheme.onPrimaryContainer,
    ) {
        FlowRow(
            modifier = Modifier.fillMaxWidth(),
            horizontalArrangement = Arrangement.spacedBy(Dimens.spaceSm),
            verticalArrangement = Arrangement.spacedBy(Dimens.spaceXs),
            itemVerticalAlignment = Alignment.CenterVertically,
        ) {
            Column {
                Text(
                    "Ministry Goal & Progress",
                    style = MaterialTheme.typography.labelLarge,
                    modifier = Modifier.semantics { heading() },
                )
                Text(
                    if (progress.isPioneer) {
                        "Regular Pioneer Goal (${progress.targetHours} hours)"
                    } else {
                        "Auxiliary Pioneer Goal (${progress.targetHours} hours)"
                    },
                    style = MaterialTheme.typography.bodyMedium,
                    color = MaterialTheme.colorScheme.onPrimaryContainer.copy(alpha = 0.85f),
                )
            }
            StatusBadge(
                kind = StatusKind.Today,
                label = if (progress.isPioneer) "Pioneer" else "Auxiliary",
            )
        }

        val fraction = progress.fraction
        if (fraction != null) {
            // The bar's own value for TalkBack stays between 0% and 100% whatever was reported.
            val shown = if (fraction.isNaN()) 0f else fraction.coerceIn(0f, 1f)
            Spacer(modifier = Modifier.height(Dimens.spaceXs))
            LinearProgressIndicator(
                progress = { shown },
                modifier = Modifier
                    .fillMaxWidth()
                    .height(8.dp),
                color = MaterialTheme.colorScheme.primary,
                trackColor = MaterialTheme.colorScheme.onPrimaryContainer.copy(alpha = 0.2f),
            )
        }
        if (progress.completedLabel != null || progress.remainingLabel != null) {
            FlowRow(
                modifier = Modifier.fillMaxWidth(),
                horizontalArrangement = Arrangement.spacedBy(Dimens.spaceSm),
                verticalArrangement = Arrangement.spacedBy(Dimens.spaceXs),
                itemVerticalAlignment = Alignment.CenterVertically,
            ) {
                progress.completedLabel?.let { Text(it, style = MaterialTheme.typography.labelSmall) }
                progress.remainingLabel?.let {
                    Text(it, style = MaterialTheme.typography.labelSmall, fontWeight = FontWeight.Bold)
                }
            }
        }
        progress.notice?.let { Text(it, style = MaterialTheme.typography.bodyMedium) }
    }
}

/** The words of the Overview's report row. */
internal data class MonthlyReportRowText(
    val title: String,
    val line: String,
    /** The whole of it as a sentence (monthlyReportPromptText), for a screen reader. */
    val sentence: String,
)

/**
 * The reports still to be sent as a row: "December report", "Not sent yet". The line names the
 * person when it is somebody else's report, and counts when there are several. Null when nothing
 * is due (see [monthlyReportPromptText]).
 */
internal fun monthlyReportRowText(overview: SelfReportOverview?): MonthlyReportRowText? {
    val sentence = monthlyReportPromptText(overview) ?: return null
    val asked = overview?.people.orEmpty().flatMap { person ->
        person.months.filter { it.report == null && it.due }.map { person to YearMonth.of(it.year, it.month) }
    }
    val month = DateTimeFormatter.ofPattern("MMMM", Locale.getDefault())
    val months = asked.map { (_, month) -> month }.distinct().sorted().joinToString(" and ") { it.format(month) }
    return MonthlyReportRowText(
        title = "$months ${if (asked.size == 1) "report" else "reports"}",
        line = when {
            asked.all { (person, _) -> person.isSelf } -> "Not sent yet"
            asked.size == 1 -> "${asked.single().first.displayName}, not sent yet"
            else -> "${asked.size} not sent yet"
        },
        sentence = sentence,
    )
}

/** The Overview's row that opens the monthly report. */
@Composable
internal fun MonthlyReportRow(report: MonthlyReportRowText, onOpen: () -> Unit, onHide: (() -> Unit)? = null) {
    OverviewRow(
        title = report.title,
        line = report.line,
        label = "${report.title}, ${report.sentence}",
        tile = { OverviewIconTile(painterResource(R.drawable.ic_nav_field_service), amber = true) },
        modifier = Modifier.testTag(SELF_REPORT_OPEN_TAG),
        action = OverviewRowAction.Open("Open the monthly field service report", onOpen),
        below = onHide?.let { hide ->
            {
                OverviewRowButton(
                    label = HIDE_UNTIL_NEXT_MONTH,
                    onClick = hide,
                    modifier = Modifier.testTag(SELF_REPORT_HIDE_TAG),
                )
            }
        },
    )
}

internal const val SELF_REPORT_SECTION_TAG = "self-report-section"

internal fun selfReportPersonItem(participantId: String): String = "person-$participantId"

/**
 * This phone's own monthly report, then the people it may report for (family
 * members and anyone a Secretary allowed), as rows of the Field service page.
 */
internal fun LazyListScope.selfReportItems(
    state: SelfReportUiState,
    editing: String?,
    onEdit: (String?) -> Unit,
    onRetry: () -> Unit,
    onSubmit: (SelfReportInput) -> Unit,
    /** This month's total from the phone's own pioneer log; null on a phone without the log. */
    pioneerHoursSummary: PioneerHoursSummaryUiState? = null,
    onPrefillPioneerHours: (suspend (year: Int, month: Int) -> Result<PioneerLogPrefill?>)? = null,
    onCarryForwardPioneerHours: (suspend (year: Int, month: Int) -> Result<PioneerHoursCarryForward>)? = null,
    onOpenEdit: ((String, SelfReportDraftState) -> Unit)? = null,
    onDraftChange: ((String, SelfReportDraftState) -> Unit)? = null,
    onCancelEdit: (() -> Unit)? = null,
    /**
     * Changes the draft as it is at that moment, for an answer that arrives later ("Use my pioneer
     * log"): what was typed while it was on its way stays. Does nothing once the draft is gone.
     */
    onDraftTransform: ((String, (SelfReportDraftState) -> SelfReportDraftState) -> Unit)? = null,
    /**
     * Rows that belong under the phone's own report, before anyone it reports for: Pioneer
     * hours and the auxiliary pioneer application. Shown under the loading or Try again row too.
     */
    afterOwnReport: LazyListScope.() -> Unit = {},
) {
    state.message?.let { message ->
        item(key = "self-report-message") {
            InfoPanel(message = message, severity = InfoPanelSeverity.Success, live = true)
        }
    }
    state.error?.takeIf { editing == null }?.let { error ->
        item(key = "self-report-error") {
            InfoPanel(title = "The report could not be loaded or sent", message = error, severity = InfoPanelSeverity.Error, live = true)
        }
    }
    val overview = state.overview
    if (overview == null) {
        item(key = "self-report-loading") {
            if (state.loading) {
                Text(
                    "Loading your report…",
                    style = MaterialTheme.typography.bodyLarge,
                    modifier = Modifier.testTag(SELF_REPORT_SECTION_TAG),
                )
            } else {
                OutlinedButton(
                    onClick = onRetry,
                    modifier = Modifier.fillMaxWidth().heightIn(min = Dimens.buttonHeight),
                ) { Text("Try again") }
            }
        }
        afterOwnReport()
        return
    }
    for (person in overview.people) {
        item(key = selfReportPersonItem(person.participantId)) {
            SectionHeading(
                if (person.isSelf) "My report" else "Report for ${person.displayName}",
                modifier = if (person.isSelf) Modifier.testTag(SELF_REPORT_SECTION_TAG) else Modifier,
            )
        }
        val goalProgress = ministryGoalProgress(person, pioneerHoursSummary)
        if (goalProgress != null) {
            item(key = "progress-dashboard-${person.participantId}") {
                SelfReportProgressDashboard(progress = goalProgress)
            }
        }
        for (entry in person.months) {
            val key = selfReportDraftKey(person.participantId, entry.year, entry.month)
            item(key = key) {
                SelfReportMonthCard(
                    person = person,
                    entry = entry,
                    editing = editing == key,
                    saving = state.saving,
                    serverError = state.error,
                    hoistedDraft = state.drafts[key],
                    onEdit = {
                        if (onOpenEdit != null) {
                            onOpenEdit(key, initialSelfReportDraft(person, entry))
                        } else {
                            onEdit(key)
                        }
                    },
                    onCancel = {
                        if (onCancelEdit != null) {
                            onCancelEdit()
                        } else {
                            onEdit(null)
                        }
                    },
                    onDraftChange = onDraftChange?.let { update -> { draft -> update(key, draft) } },
                    onDraftTransform = onDraftTransform?.let { transform -> { change -> transform(key, change) } },
                    onSubmit = onSubmit,
                    onPrefillPioneerHours = onPrefillPioneerHours,
                    onCarryForwardPioneerHours = onCarryForwardPioneerHours,
                )
            }
        }
        if (person.isSelf) afterOwnReport()
    }
    item(key = "self-report-older-months") {
        Text(
            "Each month’s report is due from the 1st of the next month. Ask the secretary to change an older month.",
            style = MaterialTheme.typography.bodyMedium,
            color = MaterialTheme.colorScheme.onSurfaceVariant,
        )
    }
}

@Composable
private fun SelfReportMonthCard(
    person: SelfReportPerson,
    entry: SelfReportMonth,
    editing: Boolean,
    saving: Boolean,
    serverError: String?,
    hoistedDraft: SelfReportDraftState?,
    onEdit: () -> Unit,
    onCancel: () -> Unit,
    onDraftChange: ((SelfReportDraftState) -> Unit)?,
    onDraftTransform: (((SelfReportDraftState) -> SelfReportDraftState) -> Unit)?,
    onSubmit: (SelfReportInput) -> Unit,
    onPrefillPioneerHours: (suspend (year: Int, month: Int) -> Result<PioneerLogPrefill?>)? = null,
    onCarryForwardPioneerHours: (suspend (year: Int, month: Int) -> Result<PioneerHoursCarryForward>)? = null,
) {
    val report = entry.report
    val label = selfReportMonthLabel(entry.month, entry.year)
    AppCard {
        Column(verticalArrangement = Arrangement.spacedBy(Dimens.spaceSm)) {
            Text(label, style = MaterialTheme.typography.titleMedium)
            if (!editing || report?.locked == true) {
                report?.let { Text(selfReportSummary(it), style = MaterialTheme.typography.bodyLarge) }
                Text(
                    selfReportStatusLabel(entry, person),
                    style = MaterialTheme.typography.bodyMedium,
                    color = MaterialTheme.colorScheme.onSurfaceVariant,
                )
                if (selfReportMonthCanSend(entry)) {
                    val early = report == null && !entry.due
                    val action = selfReportActionDescription(sent = report != null, monthLabel = label, early = early)
                    val buttonModifier = Modifier
                        .fillMaxWidth()
                        .heightIn(min = Dimens.buttonHeight)
                        .semantics { contentDescription = action }
                    when {
                        report != null -> FilledTonalButton(onClick = onEdit, enabled = !saving, modifier = buttonModifier) {
                            Text("Correct report")
                        }
                        early -> OutlinedButton(onClick = onEdit, enabled = !saving, modifier = buttonModifier) {
                            Text("Send early")
                        }
                        else -> Button(onClick = onEdit, enabled = !saving, modifier = buttonModifier) {
                            Text("Send report")
                        }
                    }
                }
                return@Column
            }
            SelfReportEditor(
                person = person,
                entry = entry,
                saving = saving,
                serverError = serverError,
                hoistedDraft = hoistedDraft,
                onDraftChange = onDraftChange,
                onDraftTransform = onDraftTransform,
                onCancel = onCancel,
                onSubmit = onSubmit,
                onPrefillPioneerHours = onPrefillPioneerHours,
                onCarryForwardPioneerHours = onCarryForwardPioneerHours,
            )
        }
    }
}

/** The box for credit hours, beside the hours and never part of them. */
@Composable
internal fun CreditHoursField(value: String, enabled: Boolean, onValueChange: (String) -> Unit) {
    OutlinedTextField(
        value = value,
        onValueChange = { onValueChange(decimalHoursTyped(it)) },
        enabled = enabled,
        label = { Text("Credit hours (optional)") },
        supportingText = { Text("Not part of the hours above.") },
        singleLine = true,
        keyboardOptions = KeyboardOptions(keyboardType = KeyboardType.Decimal),
        modifier = Modifier.fillMaxWidth().testTag(CREDIT_HOURS_TAG),
    )
}

@Composable
private fun SelfReportEditor(
    person: SelfReportPerson,
    entry: SelfReportMonth,
    saving: Boolean,
    serverError: String?,
    hoistedDraft: SelfReportDraftState?,
    onDraftChange: ((SelfReportDraftState) -> Unit)?,
    onDraftTransform: (((SelfReportDraftState) -> SelfReportDraftState) -> Unit)?,
    onCancel: () -> Unit,
    onSubmit: (SelfReportInput) -> Unit,
    onPrefillPioneerHours: (suspend (year: Int, month: Int) -> Result<PioneerLogPrefill?>)? = null,
    onCarryForwardPioneerHours: (suspend (year: Int, month: Int) -> Result<PioneerHoursCarryForward>)? = null,
) {
    val pioneer = isOngoingPioneer(person)
    val monthLabel = selfReportMonthLabel(entry.month, entry.year)
    val scope = rememberCoroutineScope()
    var localDraft by remember(entry) { mutableStateOf(initialSelfReportDraft(person, entry)) }
    val current = if (onDraftChange != null) {
        hoistedDraft ?: initialSelfReportDraft(person, entry)
    } else {
        localDraft
    }
    val updateDraft: (SelfReportDraftState) -> Unit = { updated ->
        if (onDraftChange != null) {
            onDraftChange(updated)
        } else {
            localDraft = updated
        }
    }
    // For an answer that arrives after a wait: it changes the draft as it is by then, never the
    // one this composition saw when the wait began, so nothing typed meanwhile is undone.
    val latestDraft by rememberUpdatedState(current)
    val changeLatestDraft: ((SelfReportDraftState) -> SelfReportDraftState) -> Unit = { change ->
        when {
            onDraftTransform != null -> onDraftTransform(change)
            onDraftChange != null -> onDraftChange(change(latestDraft))
            else -> localDraft = change(localDraft)
        }
    }
    val shared = current.sharedInMinistry
    val studies = current.bibleStudies
    val auxiliary = current.auxiliaryPioneer
    val hours = current.hours
    val remarks = current.remarks
    val error = current.error
    var prefillLoading by remember(entry) { mutableStateOf(false) }
    var prefill by remember(entry) { mutableStateOf<PioneerLogPrefill?>(null) }
    var prefillMessage by remember(entry) { mutableStateOf<String?>(null) }
    var prefillError by remember(entry) { mutableStateOf<String?>(null) }
    var carryForwardBusy by remember(entry) { mutableStateOf(false) }
    var carriedForward by remember(entry) { mutableStateOf(false) }
    val impliesMinistry = selfReportImpliesMinistry(
        studies = studies.toIntOrNull() ?: 0,
        auxiliary = !pioneer && auxiliary,
        hours = if (pioneer || auxiliary) hours.trim().toBigDecimalOrNull() else null,
    )

    ToggleRow(
        title = "Shared in the ministry",
        explanation = if (impliesMinistry) {
            "Counted because studies, hours, or pioneering are entered"
        } else {
            "Any form of the ministry this month"
        },
        checked = shared || impliesMinistry,
        enabled = !saving && !impliesMinistry,
        onCheckedChange = { updateDraft(current.copy(sharedInMinistry = it)) },
    )
    OutlinedTextField(
        value = studies,
        onValueChange = { value -> updateDraft(current.copy(bibleStudies = value.filter(Char::isDigit).take(3))) },
        enabled = !saving,
        label = { Text("Bible studies conducted") },
        singleLine = true,
        keyboardOptions = KeyboardOptions(keyboardType = KeyboardType.Number),
        modifier = Modifier.fillMaxWidth(),
    )
    if (!pioneer) {
        ToggleRow(
            title = "Auxiliary pioneer",
            explanation = "Served as an auxiliary pioneer this month",
            checked = auxiliary,
            enabled = !saving,
            onCheckedChange = { updateDraft(current.copy(auxiliaryPioneer = it)) },
        )
    }

    if (pioneer || auxiliary) {
        Column(verticalArrangement = Arrangement.spacedBy(Dimens.spaceXs)) {
            OutlinedTextField(
                value = hours,
                onValueChange = { value -> updateDraft(current.copy(hours = decimalHoursTyped(value))) },
                enabled = !saving,
                label = { Text("Hours") },
                singleLine = true,
                keyboardOptions = KeyboardOptions(keyboardType = KeyboardType.Decimal),
                modifier = Modifier.fillMaxWidth(),
            )

            // Quick Preset Pills & Stepper Controls
            HoursPresetStepperRow(
                hours = hours,
                enabled = !saving,
                onHoursChange = { updateDraft(current.copy(hours = it)) },
            )

            if (canPrefillFromPioneerLog(person, onPrefillPioneerHours != null)) {
                val loader = onPrefillPioneerHours
                FlowRow(
                    modifier = Modifier.fillMaxWidth(),
                    horizontalArrangement = Arrangement.spacedBy(Dimens.spaceXs),
                    verticalArrangement = Arrangement.spacedBy(Dimens.spaceXs),
                ) {
                    OutlinedButton(
                        onClick = {
                            if (loader == null || prefillLoading || carryForwardBusy) return@OutlinedButton
                            prefillLoading = true
                            prefillError = null
                            carriedForward = false
                            scope.launch {
                                val result = loader(entry.year, entry.month)
                                prefillLoading = false
                                result.onSuccess { loaded ->
                                    prefill = loaded
                                    // Only the hours and credit hours, and into the draft as it is now: what was
                                    // typed while the log was loading stays.
                                    var before = latestDraft
                                    changeLatestDraft {
                                        before = it
                                        it.withPioneerLogPrefill(loaded, person.reportsCredit)
                                    }
                                    prefillMessage = pioneerLogPrefillSummary(
                                        loaded ?: pioneerLogPrefillFromMonth(null),
                                        monthLabel,
                                        person.reportsCredit,
                                        before,
                                    )
                                }.onFailure { failure ->
                                    prefillError = failure.message ?: "Your pioneer hours could not be loaded."
                                }
                            }
                        },
                        enabled = !saving && !prefillLoading && !carryForwardBusy,
                        modifier = Modifier
                            .heightIn(min = Dimens.minTouchTarget)
                            .testTag(SELF_REPORT_PIONEER_PREFILL_TAG),
                    ) {
                        Text(if (prefillLoading) "Loading pioneer log…" else "Use my pioneer log")
                    }

                    if (canCarryForwardPioneerMinutes(entry, prefill, person.reportsCredit) && !carriedForward && onCarryForwardPioneerHours != null) {
                        val carryForward = onCarryForwardPioneerHours
                        val leftover = prefill?.leftoverMinutes ?: 0
                        OutlinedButton(
                            onClick = {
                                if (carryForwardBusy || prefillLoading) return@OutlinedButton
                                carryForwardBusy = true
                                prefillError = null
                                scope.launch {
                                    val result = carryForward(entry.year, entry.month)
                                    carryForwardBusy = false
                                    result.onSuccess { carried ->
                                        carriedForward = true
                                        prefillMessage = "Carried ${carried.carriedMinutes} min forward to ${selfReportDayLabel(carried.targetDate)}."
                                    }.onFailure { failure ->
                                        prefillError = failure.message ?: "Leftover minutes could not be carried forward."
                                    }
                                }
                            },
                            enabled = !saving && !carryForwardBusy && !prefillLoading,
                            modifier = Modifier
                                .heightIn(min = Dimens.minTouchTarget)
                                .semantics { contentDescription = "Carry forward $leftover minutes to next month" }
                                .testTag(SELF_REPORT_CARRY_FORWARD_TAG),
                        ) {
                            Text(if (carryForwardBusy) "Carrying forward…" else "Carry forward")
                        }
                    }
                }
                prefillMessage?.let { message ->
                    Text(
                        message,
                        style = MaterialTheme.typography.bodySmall,
                        color = MaterialTheme.colorScheme.onSurfaceVariant,
                        modifier = Modifier.semantics { liveRegion = LiveRegionMode.Polite },
                    )
                }
                prefillError?.let { message ->
                    Text(
                        message,
                        style = MaterialTheme.typography.bodySmall,
                        color = MaterialTheme.colorScheme.error,
                        modifier = Modifier.semantics { liveRegion = LiveRegionMode.Polite },
                    )
                }
            }
        }
    }

    if (person.reportsCredit) {
        CreditHoursField(
            value = current.creditHours,
            enabled = !saving,
            onValueChange = { updateDraft(current.copy(creditHours = it)) },
        )
    }

    OutlinedTextField(
        value = remarks,
        onValueChange = { value -> updateDraft(current.copy(remarks = value.take(MAX_REPORT_REMARKS))) },
        enabled = !saving,
        label = { Text("Comments for the secretary (optional)") },
        minLines = 2,
        modifier = Modifier.fillMaxWidth(),
    )
    error?.let { InfoPanel(title = "Check the report", message = it, severity = InfoPanelSeverity.Error, live = true) }
    serverError?.let {
        InfoPanel(title = "The report could not be sent", message = it, severity = InfoPanelSeverity.Error, live = true)
    }
    Button(
        onClick = {
            when (val draft = selfReportDraft(person, entry, shared, studies, auxiliary, hours, remarks, current.creditHours)) {
                is SelfReportDraft.Invalid -> updateDraft(current.copy(error = draft.message))
                is SelfReportDraft.Valid -> {
                    updateDraft(current.copy(error = null))
                    onSubmit(draft.input)
                }
            }
        },
        enabled = !saving,
        modifier = Modifier
            .fillMaxWidth()
            .heightIn(min = Dimens.buttonHeight)
            .testTag(SELF_REPORT_SEND_TAG),
    ) { Text(if (saving) "Sending…" else "Send report") }
    OutlinedButton(
        onClick = onCancel,
        enabled = !saving,
        modifier = Modifier.fillMaxWidth().heightIn(min = Dimens.buttonHeight),
    ) { Text("Cancel") }
}

package za.org.congregationassistant.ui

import android.annotation.SuppressLint
import android.content.Context
import java.time.LocalDate
import java.time.YearMonth
import za.org.congregationassistant.data.SelfReportOverview
import za.org.congregationassistant.data.SelfReportPerson
import za.org.congregationassistant.ui.screens.selfReportMonthLabel

/** Remembers the months the Overview's own report card and its "Reports missing" row were hidden for. */
// commit(), like the other stores, so a failed save can be reported.
@SuppressLint("ApplySharedPref", "UseKtx")
internal class MonthlyReportPromptStore(context: Context) {
    private val preferences = context.applicationContext.getSharedPreferences(
        PREFERENCES,
        Context.MODE_PRIVATE,
    )

    fun hiddenFor(): YearMonth? =
        preferences.getString(HIDDEN_FOR, null)?.let { runCatching { YearMonth.parse(it) }.getOrNull() }

    fun hideFor(month: YearMonth): Boolean =
        preferences.edit().putString(HIDDEN_FOR, month.toString()).commit()

    /** The month of the reports that are missing, not the one it was hidden in. */
    fun missingReportsHiddenFor(): YearMonth? =
        preferences.getString(MISSING_HIDDEN_FOR, null)?.let { runCatching { YearMonth.parse(it) }.getOrNull() }

    fun hideMissingReportsFor(month: YearMonth): Boolean =
        preferences.edit().putString(MISSING_HIDDEN_FOR, month.toString()).commit()

    fun clear(): Boolean = preferences.edit().clear().commit()

    private companion object {
        const val PREFERENCES = "monthly_report_prompt"
        const val HIDDEN_FOR = "hidden_for_month"
        const val MISSING_HIDDEN_FOR = "missing_reports_hidden_for_month"
    }
}

/** A hidden card comes back when a new month starts, which is when the next report is due. */
internal fun monthlyReportPromptVisible(hiddenFor: YearMonth?, today: LocalDate): Boolean =
    hiddenFor != YearMonth.from(today)

/**
 * What the Overview's report card asks for: the months WordPress says are due
 * that have no report yet, for this phone's publisher and the people it reports
 * for. Null when nothing is due, so a month that is still running is never asked
 * for (it can still be sent early from the Field service page).
 */
internal fun monthlyReportPromptText(overview: SelfReportOverview?): String? {
    val asked = overview?.people.orEmpty().flatMap { person ->
        person.months.filter { it.report == null && it.due }.map { person to it }
    }
    if (asked.isEmpty()) return null
    val months = asked.map { (_, entry) -> YearMonth.of(entry.year, entry.month) }
        .distinct()
        .sorted()
        .joinToString(" and ") { selfReportMonthLabel(it.monthValue, it.year) }
    val people = asked.map { (person, _) -> person }.distinctBy(SelfReportPerson::participantId)
    val only = people.singleOrNull()
    return when {
        only?.isSelf == true && asked.size == 1 -> "Your report for $months has not been sent yet."
        only?.isSelf == true -> "Your reports for $months have not been sent yet."
        asked.size == 1 -> "${asked[0].first.displayName}’s report for $months has not been sent yet."
        else -> "${asked.size} reports for $months have not been sent yet."
    }
}

package za.org.congregationassistant.ui

import java.time.LocalDate
import java.time.Month
import java.time.format.TextStyle
import java.util.Locale
import za.org.congregationassistant.data.ApiException
import za.org.congregationassistant.data.AuxiliaryPioneerApplications
import za.org.congregationassistant.data.AuxiliaryPioneerDecision
import za.org.congregationassistant.data.AuxiliaryPioneerForm
import za.org.congregationassistant.data.AuxiliaryPioneerRequest
import za.org.congregationassistant.data.DeviceProfile
import za.org.congregationassistant.data.PioneerHoursChange
import za.org.congregationassistant.data.PioneerHoursYear
import za.org.congregationassistant.data.Schedule
import za.org.congregationassistant.data.isAuxiliary
import za.org.congregationassistant.data.isTotalsOnly
import za.org.congregationassistant.data.shownMonths

internal const val PIONEER_HOURS_UPDATE_MESSAGE =
    "Ask an administrator to update the WordPress plugin to keep pioneer hours in this app."

internal const val PIONEER_HOURS_NOT_ELIGIBLE_MESSAGE = "Pioneer hours are for regular and special pioneers, field missionaries and approved auxiliary pioneers."

internal const val AUXILIARY_PIONEER_UPDATE_MESSAGE =
    "Ask an administrator to update the WordPress plugin to answer auxiliary pioneer applications in this app."

internal const val AUXILIARY_PIONEER_SENT_NOTICE = "Application sent. It is waiting for approval."

internal const val AUXILIARY_PIONEER_WITHDRAWN_NOTICE = "Application withdrawn."

/**
 * What an approver reads once a continuous application is approved for a month still to come.
 * The same sentence as the web app and WordPress (the fixture's wording.continuousPending).
 */
internal const val AUXILIARY_CONTINUOUS_PENDING_NOTICE =
    "“Continuous auxiliary pioneer” will be ticked on {name}’s record when {month} starts."

/** WordPress's own sentence for an approver's own application (the fixture's wording.ownApplication). */
internal const val AUXILIARY_OWN_APPLICATION_MESSAGE = "Another approver must answer your own application."

internal fun auxiliaryContinuousPendingNotice(application: AuxiliaryPioneerRequest): String =
    AUXILIARY_CONTINUOUS_PENDING_NOTICE
        .replace("{name}", application.displayName)
        .replace("{month}", auxiliaryMonthLabel(application.month, application.year))

/** WordPress's refusal codes, compared with the clm_ prefix removed. */
private const val PIONEER_HOURS_FORBIDDEN_CODE = "pioneer_hours_forbidden"

private const val PIONEER_HOURS_CREDIT_LIMIT_CODE = "pioneer_hours_credit_limit"

/** Refusals from plugin 0.1.269 that mean the screen shows what WordPress no longer holds. */
private const val PIONEER_HOURS_MONTH_NOT_APPROVED_CODE = "pioneer_hours_month_not_approved"
private const val PIONEER_HOURS_CREDIT_NOT_ALLOWED_CODE = "pioneer_hours_credit_not_allowed"
private const val PIONEER_HOURS_GOAL_NOT_CHANGEABLE_CODE = "pioneer_hours_goal_not_changeable"

/**
 * The line under the day form's credit time (the fixture's wording.creditThisMonth): {used} is
 * the month's credit time as it would be after saving, {limit} WordPress's monthCreditLimitHours.
 */
internal const val PIONEER_CREDIT_THIS_MONTH_PATTERN = "Credit this month: {used} of {limit} hours."

/**
 * What the day form says in place of that line when saving would pass the limit: WordPress's
 * own refusal (the fixture's wording.creditLimit), with its monthCreditLimitHours as {limit}.
 */
internal const val PIONEER_CREDIT_LIMIT_PATTERN = "Credit hours cannot be more than {limit} hours in a month."

/** One calendar month's credit time as it would be once the day form is saved, against WordPress's limit. */
internal data class PioneerMonthCredit(
    /** The credit time of the month's other days and the credit time typed, in minutes. */
    val minutesAfter: Int,
    val limitHours: Int,
    /** Whether WordPress would take it: false shows the refusal and Save waits, nothing is sent. */
    val allowed: Boolean,
)

/**
 * WordPress's rule for a month's credit time (Pioneer_Hours::assert_month_credit): the other
 * days of the calendar month and the day's new credit time together are at most [limitHours].
 * Credit time that is not more than the day already holds is always taken, also in a month
 * that is already over the limit, so it can be lowered or the day's hours and note changed.
 */
internal fun pioneerMonthCredit(
    otherDaysCreditMinutes: Int,
    /** The credit time the day holds now; 0 for a day without an entry. */
    storedCreditMinutes: Int,
    creditMinutes: Int,
    limitHours: Int,
): PioneerMonthCredit {
    val after = otherDaysCreditMinutes + creditMinutes
    return PioneerMonthCredit(
        minutesAfter = after,
        limitHours = limitHours,
        allowed = after <= limitHours * 60 || creditMinutes <= storedCreditMinutes,
    )
}

/**
 * The day form's check for [date] with [creditMinutes] typed, from the days this screen holds.
 * Null when there is nothing to check: WordPress sent no limit (an older plugin), no day is
 * chosen, the credit time typed is not a time, or the day's month is not in the year shown.
 */
internal fun PioneerHoursYear.monthCredit(date: LocalDate?, creditMinutes: Int?): PioneerMonthCredit? {
    val limitHours = monthCreditLimitHours ?: return null
    if (date == null || creditMinutes == null) return null
    val month = months.firstOrNull { it.year == date.year && it.month == date.monthValue } ?: return null
    return pioneerMonthCredit(
        // The day's own stored credit time is replaced by the save, not added to.
        otherDaysCreditMinutes = month.entries.filter { it.date != date }.sumOf { it.creditMinutes },
        storedCreditMinutes = month.entries.firstOrNull { it.date == date }?.creditMinutes ?: 0,
        creditMinutes = creditMinutes,
        limitHours = limitHours,
    )
}

/**
 * Whether WordPress refused a day because its month's credit time would pass the limit although
 * this screen's check let it through: the month on screen is out of date (another device added
 * credit time), so it is read again.
 */
internal fun Throwable?.pioneerMonthCreditIsStale(): Boolean =
    this is ApiException && status == 409 && code.removePrefix("clm_") == PIONEER_HOURS_CREDIT_LIMIT_CODE

/**
 * Whether WordPress refused a save, a removal or a goal because the log on screen is out of
 * date, so it is read again while WordPress's sentence stays: another device filled the month's
 * credit time (409), the month is no longer one the auxiliary pioneer is approved for (403), or
 * the publisher's standing changed, so credit hours or the choice of goal no longer apply (400).
 */
internal fun Throwable?.pioneerHoursAreStale(): Boolean {
    if (pioneerMonthCreditIsStale()) return true
    if (this !is ApiException) return false
    return when (code.removePrefix("clm_")) {
        PIONEER_HOURS_MONTH_NOT_APPROVED_CODE -> status == 403
        PIONEER_HOURS_CREDIT_NOT_ALLOWED_CODE, PIONEER_HOURS_GOAL_NOT_CHANGEABLE_CODE -> status == 400
        else -> false
    }
}

/**
 * The Pioneer hours screen: a pioneer's or field missionary's own day-by-day hours, an auxiliary
 * pioneer's for the months he is approved for. Null while it is closed.
 */
data class PioneerHoursUiState(
    /** The service year shown; null until it first loads. */
    val year: PioneerHoursYear? = null,
    /** The service year asked for; null asks for the current one. */
    val requestedYear: Int? = null,
    val loading: Boolean = false,
    val saving: Boolean = false,
    /** Why the hours couldn't be loaded. */
    val error: String? = null,
    /** WordPress is older than plugin 0.1.240: said calmly, not as an error. */
    val needsUpdate: Boolean = false,
    /** WordPress says this phone's publisher has no pioneer hours (any more). */
    val notEligible: Boolean = false,
    /** Why the last save or removal was refused; shown in its dialog. */
    val saveError: String? = null,
    /** What the last save or removal did; the app's own banner is behind this screen. */
    val saved: String? = null,
    /** Days saved or removed and goals chosen from this screen so far; an open dialog closes when this changes. */
    val savedCount: Int = 0,
    /** The assignment of the credit hours saved last from this screen; the day form starts on it. */
    val lastCreditKind: String? = null,
)

/** The application for auxiliary pioneer service on the Field service page. */
data class AuxiliaryPioneerUiState(
    /** Null until the form first loads. */
    val form: AuxiliaryPioneerForm? = null,
    val loading: Boolean = false,
    val saving: Boolean = false,
    /** WordPress is older than plugin 0.1.240, or this phone has no publisher: the section hides. */
    val unavailable: Boolean = false,
    /** Why the last send or withdrawal was refused. */
    val saveError: String? = null,
    val message: String? = null,
    /** Applications sent from this phone so far; the open form closes when this changes. */
    val sentCount: Int = 0,
)

/** More > Requests: the applications the Coordinator, Secretary or Service Overseer answers. */
data class AuxiliaryApplicationsUiState(
    /** Null until the lists first load. */
    val applications: AuxiliaryPioneerApplications? = null,
    val loading: Boolean = false,
    val saving: Boolean = false,
    /** WordPress is older than plugin 0.1.240. */
    val needsUpdate: Boolean = false,
    val error: String? = null,
    val message: String? = null,
)

/**
 * Whether a save or a removal can start now: not while another one is being sent, and not while
 * the year is being read again (as on every return to the app). The buttons that confirm a change
 * are disabled on this same answer, so a tap is never dropped without a word.
 */
internal val PioneerHoursUiState.canChange: Boolean get() = !saving && !loading && year != null

/**
 * Whether an application can be answered now: not while another answer is being sent, and not
 * while the lists are being read again. The Approve / Not approved question's confirm button is
 * disabled on this same answer, so a tap is never dropped without a word.
 */
internal val AuxiliaryApplicationsUiState.canDecide: Boolean get() = !saving && !loading

/**
 * Whether the Field service page offers Pioneer hours: WordPress says with GET /me that this
 * phone's publisher is a current regular pioneer (pioneerHours, plugin 0.1.240) or has months
 * he is or was approved to auxiliary pioneer in (pioneerHoursAuxiliary, plugin 0.1.269), or is a
 * special pioneer or field missionary (pioneerHoursTotals). No scope was added for any. It works the same on an administrator phone linked to such a
 * publisher. WordPress checks again on every request.
 */
internal fun AppUiState.canUsePioneerHours(): Boolean =
    (profile?.pioneerHours == true || profile?.pioneerHoursAuxiliary == true || profile?.pioneerHoursTotals == true) &&
        ASSIGNMENTS_SELF_SCOPE in effectiveScopes()

/**
 * Whether GET /pioneer-hours is asked with auxiliary=1: only when GET /me said
 * pioneerHoursAuxiliary, and never for a regular pioneer, whose request stays as it always was.
 * Without the parameter WordPress would answer an auxiliary pioneer "no log", as it answers
 * the apps from before plugin 0.1.269.
 */
internal fun AppUiState.asksAuxiliaryPioneerHours(): Boolean = profile?.asksAuxiliaryPioneerHours() == true

/** The same for one answer of GET /me. */
internal fun DeviceProfile.asksAuxiliaryPioneerHours(): Boolean = pioneerHoursAuxiliary && !pioneerHours

/**
 * Whether GET /pioneer-hours is asked with totals=1: only when GET /me said pioneerHoursTotals.
 * Without it WordPress answers a special pioneer or field missionary "no log", as it always did.
 */
internal fun AppUiState.asksPioneerHoursTotals(): Boolean = profile?.asksPioneerHoursTotals() == true

/** The same for one answer of GET /me. */
internal fun DeviceProfile.asksPioneerHoursTotals(): Boolean = pioneerHoursTotals && !pioneerHours && !pioneerHoursAuxiliary

/**
 * Whether GET /me is read again before a "no log" answer is believed: the request went without
 * auxiliary=1 or totals=1 ([askedByMode] false: GET /me had said regular pioneer, or the read followed a refusal such as "Credit
 * hours are for regular pioneers only"), and WordPress answers that such a publisher has no
 * log. He may be an approved auxiliary pioneer, a special pioneer or a field missionary by now,
 * which only a fresh GET /me says; the log is then asked for with that parameter. A request that
 * carried either needs no second look: WordPress ignores them for a regular pioneer.
 */
internal fun pioneerHoursNeedFreshProfile(askedByMode: Boolean, result: Result<PioneerHoursYear?>): Boolean =
    !askedByMode &&
        ((result.isSuccess && result.getOrNull() == null) || result.exceptionOrNull()?.refusesPioneerHours() == true)

/**
 * Whether an auxiliary pioneer's screen has no month left to show after a change: the last day
 * of his last read-only month was removed. The log is then read again, and WordPress says
 * whether there still is one.
 */
internal fun PioneerHoursUiState.hasNoMonthLeft(): Boolean =
    year?.let { it.isAuxiliary && it.shownMonths.isEmpty() } == true

/**
 * Whether the goal an auxiliary pioneer tapped is sent: the log is his, WordPress offers that
 * goal, the month is one he is approved for, and it is not the goal the month already has.
 */
internal fun PioneerHoursYear.canChooseMonthGoal(year: Int, month: Int, goalHours: Int): Boolean {
    if (!isAuxiliary || goalHours !in monthGoalOptions) return false
    val target = months.firstOrNull { it.year == year && it.month == month } ?: return false
    return target.approved && (target.goalHours ?: monthGoalHours) != goalHours
}

/**
 * Whether this administrator phone answers auxiliary pioneer applications in Requests: WordPress
 * says so with GET /me and with the schedule, for an account that is exactly the Coordinator, the
 * Secretary or the Service Overseer. It checks the account again on every request.
 */
internal fun AppUiState.canDecideAuxiliaryPioneer(): Boolean =
    isAdministratorPhone() &&
        SCHEDULE_READ_SCOPE in effectiveScopes() &&
        (schedule?.canDecideAuxiliaryPioneer == true || profile?.canDecideAuxiliaryPioneer == true)

/** Whether WordPress sends this administrator phone publishers' "can't do this part" notices. */
internal fun AppUiState.receivesPublisherNotices(): Boolean =
    isAdministratorPhone() && schedule?.publisherNotices != null

/** The scopes to change a kind of part; WordPress sends an administrator phone with one the notices about it. */
private val NOTICE_KIND_SCOPES =
    setOf("schedule:swap", "support-roster:swap", "service-schedule:swap", PUBLIC_TALKS_SWAP_SCOPE)

/** Publishers' notices are not here, and the account changes a kind of part, so WordPress should send them. */
private fun withoutNotices(administrator: Boolean, scopes: Collection<String>, schedule: Schedule?): Boolean =
    administrator && schedule?.publisherNotices == null && scopes.any(NOTICE_KIND_SCOPES::contains)

/**
 * WordPress should have sent publishers' notices with the schedule and did not, so it could not
 * read them: that is not the same as no notices. Said only by a plugin whose GET /overview/admin
 * has answered, because one older than the notices never sends them.
 */
internal fun publisherNoticesUnreadable(
    administrator: Boolean,
    scopes: Collection<String>,
    schedule: Schedule?,
    overview: AdminOverviewUiState,
): Boolean = schedule != null && withoutNotices(administrator, scopes, schedule) && overview.numbers != null

internal fun AppUiState.publisherNoticesUnreadable(): Boolean =
    publisherNoticesUnreadable(isAdministratorPhone(), effectiveScopes(), schedule, adminOverview)

/**
 * That, or it may turn out so, or they are still to come: how many notices are open is not known.
 * Only a plugin known to have no GET /overview/admin has another reason to send none.
 */
internal fun AppUiState.publisherNoticesUnknown(): Boolean =
    withoutNotices(isAdministratorPhone(), effectiveScopes(), schedule) && adminOverview.read != AdminOverviewRead.OLDER_PLUGIN

/** Whether Requests has a place for publishers' notices, also while WordPress could not read them. */
internal fun AppUiState.showsPublisherNotices(): Boolean = receivesPublisherNotices() || publisherNoticesUnreadable()

/**
 * How many requests wait, as More shows under Requests: the open notices and the applications
 * waiting for an answer. Null until WordPress has said either, and while the notices are not
 * known: the applications alone would say too little. Null as well once either was changed here,
 * until it has been read again. As the web app's openRequests.
 */
internal fun AppUiState.openRequestsCount(): Int? {
    if (publisherNoticesUnknown() || requestsOutdated()) return null
    val notices = schedule?.publisherNotices?.size
    val applications = if (canDecideAuxiliaryPioneer()) {
        // A newer schedule's count wins; the list keeps it in step when it loads or changes.
        schedule?.auxiliaryPioneerOpenCount ?: auxiliaryApplications?.applications?.open?.size
    } else {
        null
    }
    if (notices == null && applications == null) return null
    return (notices ?: 0) + (applications ?: 0)
}

/**
 * Whether what waits in Requests may have changed here since it was read. A phone that is sent no
 * notices, or answers no applications, has none that could.
 */
internal fun AppUiState.requestsOutdated(): Boolean =
    (canDecideAuxiliaryPioneer() && adminOverview.outdated(AdminNumber.APPLICATIONS)) ||
        (receivesPublisherNotices() && adminOverview.outdated(AdminNumber.PUBLISHER_NOTICES))

/**
 * This state with Requests' applications as [applications], and the count the schedule carries
 * (More shows it) set to what the list now holds, so the two never disagree.
 */
internal fun AppUiState.withAuxiliaryApplications(applications: AuxiliaryApplicationsUiState): AppUiState {
    val open = applications.applications?.open?.size
    return copy(
        auxiliaryApplications = applications,
        schedule = if (open != null && schedule?.canDecideAuxiliaryPioneer == true) {
            schedule.copy(auxiliaryPioneerOpenCount = open)
        } else {
            schedule
        },
    )
}

/**
 * This service year with one changed month and the new totals; another year's change leaves
 * those as they are. The congregation's date is taken from every answer, so a screen left
 * open over midnight offers the new day after its next save.
 */
internal fun PioneerHoursYear.withChange(change: PioneerHoursChange): PioneerHoursYear {
    if (change.serviceYear != serviceYear) return if (change.today == today) this else copy(today = change.today)
    return copy(
        today = change.today,
        months = months.map { if (it.year == change.month.year && it.month == change.month.month) change.month else it },
        totalMinutes = change.totalMinutes,
        totalCreditMinutes = change.totalCreditMinutes,
    )
}

/** Whether WordPress refused because the publisher is neither a regular nor an auxiliary pioneer (any more). */
internal fun Throwable.refusesPioneerHours(): Boolean =
    this is ApiException && status == 403 && code.removePrefix("clm_") == PIONEER_HOURS_FORBIDDEN_CODE

/** The Pioneer hours screen once a read of a service year has its answer. */
internal fun pioneerHoursAfterLoad(
    shown: PioneerHoursUiState,
    result: Result<PioneerHoursYear?>,
    describe: (Throwable) -> String,
): PioneerHoursUiState {
    val failure = result.exceptionOrNull()
    return when {
        failure == null -> {
            val year = result.getOrNull()
            shown.copy(
                year = year,
                requestedYear = year?.serviceYear,
                loading = false,
                error = null,
                needsUpdate = false,
                notEligible = year == null,
            )
        }
        failure.isMissingRoute() -> shown.copy(year = null, loading = false, error = null, needsUpdate = true)
        failure.refusesPioneerHours() -> shown.copy(year = null, loading = false, error = null, notEligible = true)
        // What was shown stays, and the year it belongs to with it.
        else -> shown.copy(loading = false, requestedYear = shown.year?.serviceYear ?: shown.requestedYear, error = describe(failure))
    }
}

/** The Pioneer hours screen once a day was saved or removed or a month's goal chosen, or WordPress refused. */
internal fun pioneerHoursAfterChange(
    shown: PioneerHoursUiState,
    result: Result<PioneerHoursChange>,
    done: String,
    /** The assignment of the credit hours this save carried; null for a removal or a day without credit. */
    creditKind: String? = null,
    describe: (Throwable) -> String,
): PioneerHoursUiState {
    val failure = result.exceptionOrNull()
    val change = result.getOrNull()
    return when {
        change != null -> shown.copy(
            year = shown.year?.withChange(change),
            saving = false,
            saveError = null,
            saved = done,
            savedCount = shown.savedCount + 1,
            lastCreditKind = creditKind ?: shown.lastCreditKind,
        )
        failure?.refusesPioneerHours() == true -> shown.copy(year = null, saving = false, notEligible = true)
        failure?.isMissingRoute() == true -> shown.copy(saving = false, saveError = PIONEER_HOURS_UPDATE_MESSAGE)
        else -> shown.copy(saving = false, saveError = failure?.let(describe))
    }
}

/**
 * What the Field service goal card needs from a regular or an auxiliary pioneer's private log,
 * and all the app keeps of it once the Pioneer hours screen is closed: one month's total and
 * its goal. No days and no notes.
 */
data class PioneerHoursSummary(
    /** The month the congregation was in when WordPress answered. */
    val year: Int,
    val month: Int,
    /**
     * A regular pioneer's time in the ministry and credit time logged for that month, together;
     * an auxiliary pioneer's time in the ministry only, as is that of a log without a goal
     * ([totalsOnly]). 0 for a month that is not [approved].
     */
    val doneMinutes: Int,
    /** A regular pioneer's monthly goal; the 30 or 15 hours an auxiliary pioneer chose for the month. 0 without a goal. */
    val goalMinutes: Int,
    /** The log is an auxiliary pioneer's: the card then never calls the publisher a pioneer. */
    val auxiliary: Boolean = false,
    /**
     * Always true for a regular pioneer. False when an auxiliary pioneer is not approved for
     * this month (also when it is read-only): the card then takes nothing from the log.
     */
    val approved: Boolean = true,
    /** A special pioneer's or field missionary's log: no goal, so no goal card. */
    val totalsOnly: Boolean = false,
    /** Credit time of a [totalsOnly] log, which [doneMinutes] leaves out; 0 for any other. */
    val creditMinutes: Int = 0,
)

/**
 * The goal card's copy of the log. [AppUiState.pioneerHoursSummary] is null until the first read
 * has its answer (the card then says it is loading), so an unknown total is never shown as 0.
 */
data class PioneerHoursSummaryUiState(
    /** Null when no read has succeeded yet. */
    val month: PioneerHoursSummary? = null,
    /** The newest read failed: [month], when there is one, is from an earlier read. */
    val failed: Boolean = false,
)

/**
 * This month's total from a read of the current service year; 0 when the year lists no such
 * month. An auxiliary pioneer's total is his time in the ministry against the goal he chose for
 * the month, and only for a month he is approved for: any other month gives 0 and not approved.
 */
internal fun PioneerHoursYear.goalCardSummary(): PioneerHoursSummary {
    val current = months.firstOrNull { it.year == today.year && it.month == today.monthValue }
    if (isAuxiliary) {
        val approved = current?.takeIf { it.approved }
        return PioneerHoursSummary(
            year = today.year,
            month = today.monthValue,
            doneMinutes = approved?.minutes ?: 0,
            goalMinutes = (approved?.goalHours ?: monthGoalHours) * 60,
            auxiliary = true,
            approved = approved != null,
        )
    }
    if (isTotalsOnly) {
        return PioneerHoursSummary(
            year = today.year,
            month = today.monthValue,
            doneMinutes = current?.minutes ?: 0,
            goalMinutes = 0,
            totalsOnly = true,
            creditMinutes = current?.creditMinutes ?: 0,
        )
    }
    return PioneerHoursSummary(
        year = today.year,
        month = today.monthValue,
        doneMinutes = (current?.minutes ?: 0) + (if (allowCredit) current?.creditMinutes ?: 0 else 0),
        goalMinutes = monthGoalHours * 60,
    )
}

private fun PioneerHoursYear.isCurrentServiceYear(): Boolean = serviceYear == serviceYears.firstOrNull()

/**
 * The goal card's month once GET /pioneer-hours answers. Only the current service year holds the
 * running month, so the previous year's answer changes nothing. A failed read keeps the total an
 * earlier read brought and marks it; [currentYearAsked] is false for a read of a year the Pioneer
 * hours screen named, whose failure says nothing about the card.
 */
internal fun pioneerHoursSummaryAfterLoad(
    shown: PioneerHoursSummaryUiState?,
    result: Result<PioneerHoursYear?>,
    currentYearAsked: Boolean = true,
): PioneerHoursSummaryUiState? {
    val failure = result.exceptionOrNull()
    return when {
        failure == null -> {
            // No log: the publisher is neither a regular nor an auxiliary pioneer (any more).
            val loaded = result.getOrNull() ?: return null
            if (loaded.isCurrentServiceYear()) PioneerHoursSummaryUiState(loaded.goalCardSummary()) else shown
        }
        failure.refusesPioneerHours() -> null
        !currentYearAsked -> shown
        else -> (shown ?: PioneerHoursSummaryUiState()).copy(failed = true)
    }
}

/**
 * The goal card's month after a day was saved or removed or a month's goal chosen in the Pioneer
 * hours screen, or WordPress refused. A change in the previous service year cannot touch the
 * running month.
 */
internal fun pioneerHoursSummaryAfterChange(
    shown: PioneerHoursSummaryUiState?,
    result: Result<PioneerHoursChange>,
    afterDialog: PioneerHoursUiState,
): PioneerHoursSummaryUiState? {
    if (afterDialog.notEligible) return null
    if (result.isFailure) return shown
    val dialogYear = afterDialog.year
    return if (dialogYear != null && dialogYear.isCurrentServiceYear()) {
        PioneerHoursSummaryUiState(dialogYear.goalCardSummary())
    } else {
        shown
    }
}

/**
 * Which answers may set the goal card's month. Every read of the log gets a number; the card
 * takes an answer only when nothing newer has reached it, whatever the Pioneer hours screen did
 * meanwhile (opened, closed, asked again). So a read is not thrown away because the screen
 * opened or closed, and a slow early answer never replaces a later one or a saved day.
 */
internal class PioneerSummaryAnswers {
    private var issued = 0
    private var newestSuccess = 0
    private var newestFailure = 0
    private var onTheirWay = 0

    /** Whether a read is on its way: the card's loading line is true, and no second read is needed. */
    val awaiting: Boolean get() = onTheirWay > 0

    /** The number of a read that is about to be sent. */
    fun next(): Int {
        onTheirWay += 1
        return ++issued
    }

    /** A read ended, with an answer or without one (a failure, another connection's answer). */
    fun answered() {
        if (onTheirWay > 0) onTheirWay -= 1
    }

    /** A day was saved or removed, or a goal chosen: the card is now newer than every read sent so far. */
    fun changed() {
        newestSuccess = issued
    }

    /**
     * Whether the answer to read [request] may be shown. A failure gives way to any newer
     * answer and to an older read that then succeeds; a success gives way only to a newer success.
     */
    fun accepts(request: Int, success: Boolean): Boolean {
        if (request <= newestSuccess) return false
        if (success) {
            newestSuccess = request
            return true
        }
        if (request <= newestFailure) return false
        newestFailure = request
        return true
    }
}

/** Whether the goal card's month is on screen: on Field service, and as a row's number on More. */
internal fun AppUiState.showsPioneerHoursSummary(): Boolean = moreOpen || tab == AppTab.FIELD_SERVICE

/**
 * Whether the goal card's month is read as a load of the phone's data ends with Field service
 * or More open. A full load always reads it (and drops it when GET /me no longer offers the log). A
 * reload of the schedule alone reads GET /me too, which can newly say the publisher has pioneer
 * hours: the card would then say it is loading with nothing on its way, so that one read is
 * sent, and only then (nothing read yet, [readOnItsWay] false).
 */
internal fun AppUiState.pioneerSummaryReadAfterLoad(scheduleOnly: Boolean, readOnItsWay: Boolean): Boolean =
    showsPioneerHoursSummary() &&
        (!scheduleOnly || (canUsePioneerHours() && pioneerHoursSummary == null && !readOnItsWay))

/**
 * The application section once GET /auxiliary-pioneer has its answer. An older plugin (no such
 * route) or a phone WordPress refuses hides the section; another failure keeps what was shown
 * and says nothing, as the section is an extra on a page that has its own errors.
 */
internal fun auxiliaryPioneerAfterLoad(
    shown: AuxiliaryPioneerUiState,
    result: Result<AuxiliaryPioneerForm>,
): AuxiliaryPioneerUiState {
    val failure = result.exceptionOrNull()
    val refused = failure?.isMissingRoute() == true || (failure as? ApiException)?.status == 403
    return shown.copy(
        form = result.getOrNull() ?: shown.form.takeUnless { refused },
        loading = false,
        unavailable = refused,
    )
}

/** The application section once an application was sent or withdrawn, or WordPress refused. */
internal fun auxiliaryPioneerAfterChange(
    shown: AuxiliaryPioneerUiState,
    result: Result<AuxiliaryPioneerForm>,
    done: String,
    describe: (Throwable) -> String,
): AuxiliaryPioneerUiState {
    val form = result.getOrNull()
    val failure = result.exceptionOrNull()
    return when {
        form != null -> shown.copy(
            form = form,
            saving = false,
            saveError = null,
            message = done,
            sentCount = shown.sentCount + 1,
        )
        failure?.isMissingRoute() == true -> shown.copy(saving = false, saveError = AUXILIARY_PIONEER_UPDATE_MESSAGE)
        else -> shown.copy(saving = false, saveError = failure?.let(describe))
    }
}

/** Whether a refused send or withdrawal means the form on screen is out of date: it is read again. */
internal fun Throwable?.auxiliaryPioneerFormIsStale(): Boolean =
    this is ApiException && (status == 409 || status == 404) && !isMissingRoute()

/**
 * Requests' applications once GET /auxiliary-pioneer/applications has its answer.
 * [keepError] is for the read that follows a refused answer: what WordPress said about the
 * answer stays on screen above the lists as they now are.
 */
internal fun auxiliaryApplicationsAfterLoad(
    shown: AuxiliaryApplicationsUiState,
    result: Result<AuxiliaryPioneerApplications>,
    keepError: Boolean = false,
    describe: (Throwable) -> String,
): AuxiliaryApplicationsUiState {
    val failure = result.exceptionOrNull()
    val olderPlugin = failure?.isMissingRoute() == true
    // Refused: what WordPress no longer lets this account answer is not shown any longer.
    val refused = (failure as? ApiException)?.status == 403
    return shown.copy(
        applications = result.getOrNull() ?: shown.applications.takeUnless { olderPlugin || refused },
        loading = false,
        needsUpdate = olderPlugin,
        error = shown.error?.takeIf { keepError && !olderPlugin } ?: failure?.takeUnless { olderPlugin }?.let(describe),
    )
}

/** "January 2027". */
internal fun auxiliaryMonthLabel(month: Int, year: Int): String =
    "${Month.of(month).getDisplayName(TextStyle.FULL, Locale.getDefault())} $year"

/** What the screen says once an application was approved or answered "Not approved". */
internal fun auxiliaryDecisionNotice(
    application: AuxiliaryPioneerRequest,
    approved: Boolean,
    continuousSet: Boolean?,
    /** The approved month has not started: the record is ticked when it does. */
    continuousPending: Boolean = false,
): String {
    val who = "${application.displayName}, ${auxiliaryMonthLabel(application.month, application.year)}"
    return when {
        !approved -> "Not approved: $who."
        continuousPending -> "Approved: $who. ${auxiliaryContinuousPendingNotice(application)}"
        continuousSet == true -> "Approved: $who. Continuous auxiliary pioneer is now ticked on the record."
        continuousSet == false ->
            "Approved: $who. Continuous auxiliary pioneer could not be ticked on the record. Set it in WordPress."
        else -> "Approved: $who."
    }
}

/** Requests' applications once one was answered, or WordPress refused. */
internal fun auxiliaryApplicationsAfterDecision(
    shown: AuxiliaryApplicationsUiState,
    asked: AuxiliaryPioneerRequest,
    approved: Boolean,
    result: Result<AuxiliaryPioneerDecision>,
    describe: (Throwable) -> String,
): AuxiliaryApplicationsUiState {
    val decision = result.getOrNull()
    val failure = result.exceptionOrNull()
    return when {
        decision != null -> shown.copy(
            applications = decision.applications,
            saving = false,
            error = null,
            message = auxiliaryDecisionNotice(
                decision.application ?: asked,
                approved,
                decision.continuousSet,
                decision.continuousPending,
            ),
        )
        failure?.isMissingRoute() == true -> shown.copy(saving = false, error = AUXILIARY_PIONEER_UPDATE_MESSAGE)
        else -> shown.copy(saving = false, message = null, error = failure?.let(describe))
    }
}

/** Whether a refused answer means the list on screen is out of date: it is read again. */
internal fun Throwable?.auxiliaryApplicationsAreStale(): Boolean =
    this is ApiException && (status == 409 || status == 404 || status == 403) && !isMissingRoute()

/** "13 December 2026". */
internal fun pioneerDayLabel(date: LocalDate): String =
    "${date.dayOfMonth} ${date.month.getDisplayName(TextStyle.FULL, Locale.getDefault())} ${date.year}"

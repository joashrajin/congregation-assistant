package za.org.congregationassistant.ui

import java.time.LocalDate
import java.time.format.DateTimeFormatter
import java.util.Locale
import za.org.congregationassistant.data.AdminOverviewReports
import za.org.congregationassistant.data.Schedule
import za.org.congregationassistant.ui.screens.nextPublicTalk
import za.org.congregationassistant.ui.screens.overviewWitnessingShifts
import za.org.congregationassistant.ui.screens.parseScheduleDateOrNull
import za.org.congregationassistant.ui.screens.scheduleWeekStart

/*
 * What More lists on this phone, and what its rows say. Nothing here is a screen: MoreScreen
 * draws it, and the web app's More has the same words.
 */

/** One thing More can list: a screen ([tab]), or something that opens over More or in Settings. */
internal enum class MoreEntry(val title: String, val tab: AppTab? = null) {
    REQUESTS("Requests", AppTab.REQUESTS),
    PUBLIC_TALKS("Public talks", AppTab.PUBLIC_TALKS),
    ATTENDANCE("Attendance", AppTab.ATTENDANCE),
    SPECIAL_EVENTS("Special events", AppTab.SPECIAL_EVENTS),
    REPORTS("Reports", AppTab.FIELD_SERVICE),
    FIELD_SERVICE_MEETINGS("Field service meetings", AppTab.FIELD_SERVICE_MEETINGS),
    PUBLIC_WITNESSING("Public witnessing", AppTab.PUBLIC_WITNESSING),
    NOTICE_BOARD("Notice board", AppTab.MESSAGES),
    HALL_CLEANING("Hall cleaning", AppTab.HALL_DUTIES),
    MAINTENANCE("Maintenance", AppTab.MAINTENANCE),
    SHEPHERDING("Shepherding", AppTab.SHEPHERDING),
    CONNECT("Connect phones", AppTab.CONNECT),
    SETTINGS("Settings", AppTab.SETTINGS),
    MY_REPORT("My report"),
    AWAY_DATES("Away dates"),
    PIONEER_HOURS("Pioneer hours"),
    AUXILIARY_PIONEER("Auxiliary pioneer"),
    EMERGENCY_INFO("Emergency info"),
    TALK_OUTLINES("Talk outlines"),
    REMINDERS("Reminders"),
    TEXT_SIZE("Text size"),
}

internal class MoreLayoutGroup(val title: String, val entries: List<MoreEntry>)

/**
 * More's headings and rows, in the same order on every phone and in the web app
 * (contracts/fixtures/more-order-v1.json). A phone lists only what its person may use.
 */
internal val MORE_LAYOUT: List<MoreLayoutGroup> = listOf(
    MoreLayoutGroup(
        "Meetings",
        listOf(MoreEntry.REQUESTS, MoreEntry.PUBLIC_TALKS, MoreEntry.ATTENDANCE, MoreEntry.SPECIAL_EVENTS),
    ),
    MoreLayoutGroup("Field service", listOf(MoreEntry.REPORTS, MoreEntry.FIELD_SERVICE_MEETINGS, MoreEntry.PUBLIC_WITNESSING)),
    MoreLayoutGroup("Congregation", listOf(MoreEntry.NOTICE_BOARD, MoreEntry.HALL_CLEANING, MoreEntry.MAINTENANCE, MoreEntry.SHEPHERDING)),
    MoreLayoutGroup(
        "For you",
        listOf(
            MoreEntry.MY_REPORT,
            MoreEntry.AWAY_DATES,
            MoreEntry.TALK_OUTLINES,
            MoreEntry.PIONEER_HOURS,
            MoreEntry.AUXILIARY_PIONEER,
            MoreEntry.EMERGENCY_INFO,
        ),
    ),
    MoreLayoutGroup(
        "This app",
        listOf(MoreEntry.REMINDERS, MoreEntry.TEXT_SIZE, MoreEntry.CONNECT, MoreEntry.SETTINGS),
    ),
)

/** For a publisher these two are on the Service page, which is in the bar. */
private val ADMINISTRATOR_ROWS = setOf(MoreEntry.MY_REPORT, MoreEntry.AUXILIARY_PIONEER)

/** An administrator finds these two in Settings. */
private val PUBLISHER_ROWS = setOf(MoreEntry.REMINDERS, MoreEntry.TEXT_SIZE)

/** What a row says at its end; [waiting] is something to do, drawn in amber. */
internal data class MoreStatus(val text: String, val waiting: Boolean = false)

/** A row of More; without a [status] nothing is known about it, or there is nothing to say. */
internal data class MoreRow(val entry: MoreEntry, val title: String, val status: MoreStatus?)

internal data class MoreGroup(val title: String, val rows: List<MoreRow>)

/**
 * What More says, as numbers, days and labels: nothing in here is, or holds, a person's name.
 * Null is "not known", and the row then says nothing instead of 0 or "None".
 */
internal data class MoreFacts(
    val administrator: Boolean,
    /** The entries without a screen of their own that this phone has. */
    val extras: Set<MoreEntry>,
    val nextPublicTalk: LocalDate?,
    val attendanceToEnter: Boolean,
    val nextSpecialEvent: LocalDate?,
    val reports: AdminOverviewReports?,
    /** The public witnessing shifts this publisher is booked on, from today. */
    val shiftsBooked: Int?,
    val noticesUp: Int?,
    /** Elders' notices that wait for this account to approve them; null for everybody else too. */
    val noticesToApprove: Int?,
    /** Whose turn it is this week, as WordPress names the group or congregation. */
    val hallCleaning: String?,
    /** An account that schedules group visits and no shepherding calls finds only those behind the row. */
    val groupVisitsOnly: Boolean,
    val pioneerMonth: PioneerHoursSummary?,
    val remindersOn: Boolean,
    val textSize: String,
)

/** More's groups for a phone with these [tabs] behind it; a group with no row is left out. */
internal fun moreGroups(
    tabs: List<AppTab>,
    /** Only how many wait, never whose they are; null while that is not known. */
    openRequests: Int?,
    facts: MoreFacts,
): List<MoreGroup> =
    MORE_LAYOUT.map { group ->
        MoreGroup(
            title = group.title,
            rows = group.entries
                .filterNot { it in (if (facts.administrator) PUBLISHER_ROWS else ADMINISTRATOR_ROWS) }
                .filter { entry -> if (entry.tab != null) entry.tab in tabs else entry in facts.extras }
                .map { entry ->
                    MoreRow(
                        entry = entry,
                        title = if (entry == MoreEntry.SHEPHERDING) shepherdingTitle(facts.groupVisitsOnly) else entry.title,
                        status = moreStatus(entry, openRequests, facts),
                    )
                },
        )
    }.filter { it.rows.isNotEmpty() }

/** What stands behind More > Shepherding, for its row and its page. */
internal fun shepherdingTitle(groupVisitsOnly: Boolean): String =
    if (groupVisitsOnly) "Group visits" else MoreEntry.SHEPHERDING.title

private fun moreStatus(entry: MoreEntry, openRequests: Int?, facts: MoreFacts): MoreStatus? = when (entry) {
    MoreEntry.REQUESTS -> openRequests?.let {
        if (it > 0) MoreStatus("$it waiting", waiting = true) else MoreStatus("None waiting")
    }
    MoreEntry.PUBLIC_TALKS -> facts.nextPublicTalk?.let { MoreStatus(moreDate(it)) }
    MoreEntry.ATTENDANCE -> MoreStatus("To enter", waiting = true).takeIf { facts.attendanceToEnter }
    MoreEntry.SPECIAL_EVENTS -> facts.nextSpecialEvent?.let { MoreStatus(moreDate(it)) }
    MoreEntry.REPORTS -> facts.reports?.let { MoreStatus("${it.received} of ${it.expected} in") }
    MoreEntry.PUBLIC_WITNESSING -> facts.shiftsBooked?.takeIf { it > 0 }?.let {
        MoreStatus(if (it == 1) "1 shift booked" else "$it shifts booked")
    }
    MoreEntry.NOTICE_BOARD -> facts.noticesToApprove?.takeIf { it > 0 }?.let { MoreStatus("$it waiting", waiting = true) }
        ?: facts.noticesUp?.let { MoreStatus(if (it > 0) "$it up now" else "None up now") }
    MoreEntry.HALL_CLEANING -> facts.hallCleaning?.trim()?.takeIf(String::isNotEmpty)?.let { MoreStatus(it) }
    MoreEntry.PIONEER_HOURS -> facts.pioneerMonth?.let { month ->
        val hours = month.doneMinutes / 60
        val credit = month.creditMinutes / 60
        MoreStatus(
            when {
                !month.totalsOnly -> "$hours of ${month.goalMinutes / 60}"
                credit > 0 -> "$hours h, credit $credit h"
                else -> "$hours h"
            },
        )
    }
    MoreEntry.EMERGENCY_INFO -> MoreStatus("Your family")
    MoreEntry.REMINDERS -> MoreStatus(if (facts.remindersOn) "On" else "Off")
    MoreEntry.TEXT_SIZE -> MoreStatus(facts.textSize)
    MoreEntry.FIELD_SERVICE_MEETINGS,
    MoreEntry.MAINTENANCE,
    MoreEntry.SHEPHERDING,
    MoreEntry.CONNECT,
    MoreEntry.SETTINGS,
    MoreEntry.MY_REPORT,
    MoreEntry.AWAY_DATES,
    MoreEntry.TALK_OUTLINES,
    MoreEntry.AUXILIARY_PIONEER,
    -> null
}

/** "30 January". */
private fun moreDate(date: LocalDate): String =
    date.format(DateTimeFormatter.ofPattern("d MMMM", Locale.getDefault()))

/**
 * What the phone already holds for More, on the congregation's [today]: nothing is asked for here.
 * What was changed here since it was read is not known until it is read again.
 */
internal fun AppUiState.moreFacts(today: LocalDate): MoreFacts = MoreFacts(
    administrator = isAdministratorPhone(),
    extras = buildSet {
        // This and Auxiliary pioneer open on the Field service page, so not without it.
        if (canSendOwnReports(effectiveScopes()) && AppTab.FIELD_SERVICE in tabsFor(effectiveScopes())) add(MoreEntry.MY_REPORT)
        if (canUseAwayDates()) add(MoreEntry.AWAY_DATES)
        if (canUsePioneerHours()) add(MoreEntry.PIONEER_HOURS)
        if (canOpenAuxiliaryPioneer()) add(MoreEntry.AUXILIARY_PIONEER)
        if (canViewOwnHouseholdEmergency(effectiveScopes())) add(MoreEntry.EMERGENCY_INFO)
        if (canChooseOwnTalkOutlines()) add(MoreEntry.TALK_OUTLINES)
        if (reminders.available) add(MoreEntry.REMINDERS)
        add(MoreEntry.TEXT_SIZE)
    },
    nextPublicTalk = nextPublicTalk(scheduleForMore(), today, notToldOf = ownAssignments?.noNextPublicTalk == true)?.let { parseScheduleDateOrNull(it.date) },
    attendanceToEnter = (attendanceToEnter()?.toEnter ?: 0) > 0,
    // One that has started counts from today, as on the Overview.
    nextSpecialEvent = scheduleForMore()?.specialEvents.orEmpty()
        .filter { event -> parseScheduleDateOrNull(event.endDate)?.isBefore(today) == false }
        .mapNotNull { event -> parseScheduleDateOrNull(event.startDate)?.let { maxOf(it, today) } }
        .minOrNull(),
    reports = reportsProgress(today),
    // The same shifts as on the Overview.
    shiftsBooked = ownAssignments?.let { overviewWitnessingShifts(it, today).size },
    // The saved copy leaves out the notices for the elders. While it is not known how many wait for
    // an answer, this would read as if none did.
    noticesUp = messages?.messages?.size.takeUnless {
        messagesFromSavedCopy || adminOverview.outdated(AdminNumber.NOTICE_BOARD) || adminOverview.outdated(AdminNumber.NOTICES_TO_APPROVE)
    },
    noticesToApprove = noticesToApprove(),
    hallCleaning = hallDuties?.takeUnless { adminOverview.outdated(AdminNumber.HALL_CLEANING) }?.let { plan ->
        // The plan may have been read in an earlier week.
        val thisWeek = maxOf(plan.thisWeek, scheduleWeekStart(today).toString())
        plan.weeks.firstOrNull { it.weekStart == thisWeek }?.cleaning?.label
    },
    groupVisitsOnly = groupVisitsOnly(),
    pioneerMonth = pioneerHoursSummary?.takeUnless { it.failed }?.month?.takeIf {
        it.approved && it.year == today.year && it.month == today.monthValue
    },
    remindersOn = remindersOn(),
    textSize = textScale.label,
)

private fun AppUiState.scheduleForMore(): Schedule? = schedule?.takeUnless { adminOverview.outdated(AdminNumber.SCHEDULE) }

/** Whether the page behind More > Shepherding has the Service Overseer's group visits and nothing else. */
internal fun AppUiState.groupVisitsOnly(): Boolean =
    canManageGroupVisits() && shepherdingAccess() == ShepherdingAccess.NONE

/**
 * Whether More has the linked publisher's application for auxiliary pioneer service, as in the web
 * app: not for a regular or special pioneer or a field missionary, nor once WordPress has none.
 */
internal fun AppUiState.canOpenAuxiliaryPioneer(): Boolean =
    canSendOwnReports(effectiveScopes()) &&
        profile?.participant?.id != null &&
        !profile.pioneerHours &&
        !profile.asksPioneerHoursTotals() &&
        auxiliaryPioneer?.unavailable != true

/** Whether any reminder reaches this person: one is switched on, and Android lets it show. */
private fun AppUiState.remindersOn(): Boolean = with(reminders) {
    !reconnectRequired && permission == ReminderPermissionUiState.GRANTED &&
        (sevenDaysBeforeEnabled || oneDayBeforeEnabled || dailyEnabled || weeklyEnabled || monthlyReportEnabled)
}

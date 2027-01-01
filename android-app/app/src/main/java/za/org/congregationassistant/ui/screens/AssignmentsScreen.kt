package za.org.congregationassistant.ui.screens

import androidx.compose.foundation.layout.Arrangement
import androidx.compose.foundation.layout.Column
import androidx.compose.foundation.layout.PaddingValues
import androidx.compose.foundation.layout.fillMaxSize
import androidx.compose.foundation.layout.fillMaxWidth
import androidx.compose.foundation.layout.heightIn
import androidx.compose.foundation.layout.padding
import androidx.compose.foundation.lazy.LazyColumn
import androidx.compose.foundation.lazy.LazyListScope
import androidx.compose.material3.MaterialTheme
import androidx.compose.material3.OutlinedButton
import androidx.compose.material3.Text
import androidx.compose.material3.TextButton
import androidx.compose.runtime.Composable
import androidx.compose.runtime.LaunchedEffect
import androidx.compose.runtime.getValue
import androidx.compose.runtime.key
import androidx.compose.runtime.mutableLongStateOf
import androidx.compose.runtime.mutableStateOf
import androidx.compose.runtime.remember
import androidx.compose.runtime.saveable.rememberSaveable
import androidx.compose.runtime.setValue
import androidx.compose.ui.Modifier
import androidx.compose.ui.platform.testTag
import androidx.compose.ui.tooling.preview.Preview
import androidx.lifecycle.compose.LifecycleStartEffect
import java.time.LocalDate
import za.org.congregationassistant.data.AssignmentOccurrence
import za.org.congregationassistant.data.AssignmentOverview
import za.org.congregationassistant.data.CongregationMessage
import za.org.congregationassistant.data.EmergencyInfoRequest
import za.org.congregationassistant.data.HallDutyPlan
import za.org.congregationassistant.data.MeetingWeek
import za.org.congregationassistant.data.NoticeAttachment
import za.org.congregationassistant.data.OwnAssignment
import za.org.congregationassistant.data.OwnAssignments
import za.org.congregationassistant.data.OwnFieldServiceMeeting
import za.org.congregationassistant.data.OwnSupportAssignment
import za.org.congregationassistant.data.PublicTalk
import za.org.congregationassistant.data.Schedule
import za.org.congregationassistant.data.toOverview
import za.org.congregationassistant.ui.components.AppPullToRefreshBox
import za.org.congregationassistant.ui.components.InfoPanel
import za.org.congregationassistant.ui.components.InfoPanelSeverity
import za.org.congregationassistant.ui.components.StartupGate
import za.org.congregationassistant.ui.components.StartupPhase
import za.org.congregationassistant.ui.theme.CongregationAssistantTheme
import za.org.congregationassistant.ui.theme.Dimens

internal const val ASSIGNMENTS_PULL_TO_REFRESH_TAG = "assignments-pull-to-refresh"

/** The Overview: a publisher's own, or with [administrator] what an administrator has to see to first. */
@Composable
internal fun AssignmentsScreen(
    assignments: OwnAssignments?,
    loading: Boolean,
    /**
     * Where the app's first load is (see StartupGate). While the Overview has nothing at all to
     * show then, the start-up animation stands in for its loading line.
     */
    startupPhase: StartupPhase = StartupPhase.NONE,
    /** Tells the app the Overview showed its own content during the start-up load (see StartupGate). */
    onStartupScreenShown: () -> Unit = {},
    onRefresh: () -> Unit = {},
    onOpenReport: (() -> Unit)? = null,
    /** The monthly report still to be sent; its row shows only when this and [onOpenReport] are both set. */
    report: MonthlyReportRowText? = null,
    /** Hides the monthly report row until next month. */
    onHideReport: (() -> Unit)? = null,
    /** Every notice on the board, in WordPress's order: pinned first. */
    messages: List<CongregationMessage> = emptyList(),
    /** The notices opened on this phone, by id: only the pinned one still stands at the top. */
    openedNoticeIds: Set<String> = emptySet(),
    /** A notice was opened here, by its id, or stands open here (the pinned one). */
    onOpenNotice: (String) -> Unit = {},
    /** Opens the Notice board; null when this phone has none. */
    onSeeAllNotices: (() -> Unit)? = null,
    /** Downloads and opens a notice's file; [openingNoticeFile] is the id of the one on its way. */
    onOpenNoticeFile: (String, NoticeAttachment) -> Unit = { _, _ -> },
    openingNoticeFile: String? = null,
    /** Asks Android for notifications; set only while message notifications need that permission. */
    onAllowMessageNotifications: (() -> Unit)? = null,
    onDismissMessageNotificationPrompt: () -> Unit = {},
    /** Opens Android's notification settings; set only while the one-time card about them is due. */
    onOpenNotificationSettings: (() -> Unit)? = null,
    onDismissNotificationsOff: () -> Unit = {},
    /** The congregation's next public talk, shown to everyone whether or not they have a part. */
    nextPublicTalk: PublicTalk? = null,
    /**
     * Opens the schedule on the week of a date, scrolled to what a row shows when it names
     * it (an Overview id, or a whole meeting: see ScheduleFocus.kt); null when this phone has
     * no schedule.
     */
    onOpenSchedule: ((LocalDate, String?) -> Unit)? = null,
    /** Opens the Public witnessing page from a booked shift; null when this phone has none. */
    onOpenPublicWitnessing: (() -> Unit)? = null,
    /** Offer (true) or withdraw (false) hospitality for a visiting speaker. */
    onPublicTalkHospitality: ((PublicTalk, Boolean) -> Unit)? = null,
    publicTalkSaving: Boolean = false,
    /** The hall cleaning plan; the Overview says when the publisher's group has a duty this week or next week. */
    hallDuties: HallDutyPlan? = null,
    /**
     * The schedule this phone already holds; with nothing assigned, the Overview has the
     * next midweek meeting from it. Required, like [siteToday], so a call site can't lose it
     * unnoticed: without it that meeting quietly disappears.
     */
    schedule: Schedule?,
    /**
     * The congregation's date now, the one [nextPublicTalk] was chosen with. The whole Overview
     * goes by it, so "in 2 days" is right after midnight and on a saved copy; null uses the
     * assignments' own date.
     */
    siteToday: LocalDate?,
    /** Tell whoever schedules a part (by its Overview id) that this publisher can't do it, with a reason. */
    onSendNotice: ((String, String) -> Unit)? = null,
    onWithdrawNotice: ((String) -> Unit)? = null,
    noticeSaving: Boolean = false,
    noticeError: String? = null,
    /** Notices sent so far; the open notice dialog closes when this changes. */
    noticeSentCount: Int = 0,
    /** Clears [noticeError] when a notice dialog opens or closes. */
    onClearNoticeError: () -> Unit = {},
    /**
     * The phone's loaded data was wiped while the app ran (a security block). An open notice
     * dialog then goes; one restored after Android ended the app waits for the assignments.
     */
    connectedDataWiped: Boolean = false,
    /** What waits for an administrator, and the next meetings; null on a publisher's phone. */
    administrator: AdministratorOverview? = null,
    /** The congregation asks for this family's emergency info; null once the family has answered. */
    emergencyRequest: EmergencyInfoRequest? = null,
    /** Opens the family's emergency info over the Overview. */
    onOpenEmergencyInfo: () -> Unit = {},
) {
    val overview = remember(assignments, siteToday) { assignments?.toOverview(siteToday) }
    val today = siteToday ?: overview?.referenceDate
    val selfService = assignments?.selfService?.takeIf { onSendNotice != null }
    val noticeToday = siteToday
        ?: selfService?.today?.let { runCatching { LocalDate.parse(it) }.getOrNull() }
        ?: overview?.referenceDate
    var noticeTarget by rememberSaveable { mutableStateOf<String?>(null) }
    var withdrawNoticeTarget by rememberSaveable { mutableStateOf<String?>(null) }
    val notices = OverviewNotices(
        selfService = selfService,
        today = noticeToday,
        busy = noticeSaving,
        onCantDo = { target ->
            onClearNoticeError()
            noticeTarget = target
        },
        onWithdraw = { notice -> withdrawNoticeTarget = notice.target },
    )
    val comingUpActions = ComingUpActions(
        notices = notices,
        onOpenSchedule = onOpenSchedule,
        onHospitality = onPublicTalkHospitality,
        hospitalitySaving = publicTalkSaving,
        onOpenPublicWitnessing = onOpenPublicWitnessing,
    )
    // An administrator's header says what needs them, so their next part is the first of their own week.
    val headerPart = if (administrator == null) overview?.nextActive else null
    val canOfferHospitality = onPublicTalkHospitality != null
    val comingUp = remember(
        assignments,
        overview,
        today,
        administrator != null,
        nextPublicTalk,
        canOfferHospitality,
        schedule,
        hallDuties,
    ) {
        today?.let {
            comingUpItems(
                today = it,
                overview = overview,
                headerPart = headerPart,
                nextPublicTalk = if (administrator == null) {
                    nextPublicTalk
                } else {
                    ownWeekTalk(nextPublicTalk, overview, canOffer = canOfferHospitality)
                },
                // An administrator has the meetings themselves above.
                midweekMeeting = if (administrator == null && overview != null && nothingAssigned(overview)) {
                    nextMidweekMeeting(schedule, it)
                } else {
                    null
                },
                fieldServiceMeetings = overviewFieldServiceMeetings(assignments, it),
                witnessingShifts = overviewWitnessingShifts(assignments, it),
                groupVisits = overviewGroupVisits(assignments, it),
                specialEvents = overviewSpecialEvents(assignments, it),
                shepherdingVisits = overviewShepherdingVisits(assignments, it),
                hallDutyWeeks = ownHallDutyWeeks(hallDuties, it),
            )
        }.orEmpty()
    }
    var comingUpExpanded by rememberSaveable { mutableStateOf(false) }
    val openReport = onOpenReport.takeIf { report != null }
    var noticesVisit by rememberSaveable(stateSaver = TopNoticesVisit.Saver) { mutableStateOf(TopNoticesVisit()) }
    // Nothing of a notice stays open on a phone whose screens were emptied (it has no screen lock).
    val noticesGone = connectedDataWiped && messages.isEmpty()
    LaunchedEffect(noticesGone) {
        if (noticesGone) noticesVisit = TopNoticesVisit()
    }
    // The app can come back after days as it was left: the pinned notice stands open again then.
    var leftAt by rememberSaveable { mutableLongStateOf(0L) }
    LifecycleStartEffect(Unit) {
        if (isNewVisit(leftAt, System.currentTimeMillis())) noticesVisit = TopNoticesVisit()
        leftAt = 0L
        onStopOrDispose { leftAt = System.currentTimeMillis() }
    }
    val shownNotices = topNotices(messages, openedNoticeIds, noticesVisit.openedHere, reading = noticesVisit.expanded.lastOrNull())
    val readByStandingOpen = shownNotices.filter { it.standsOpen && it.isNew(openedNoticeIds) }.map(CongregationMessage::id)
    LaunchedEffect(readByStandingOpen) {
        if (readByStandingOpen.isNotEmpty()) {
            noticesVisit = noticesVisit.shown(readByStandingOpen)
            readByStandingOpen.forEach(onOpenNotice)
        }
    }
    val topNotices = TopNoticesState(
        notices = shownNotices,
        opened = openedNoticeIds,
        visit = noticesVisit,
        openingFile = openingNoticeFile,
        onToggle = { id ->
            shownNotices.firstOrNull { it.id == id }?.let { message ->
                val opens = !noticesVisit.isOpen(message)
                noticesVisit = noticesVisit.toggled(message, wasNew = message.isNew(openedNoticeIds))
                if (opens) onOpenNotice(id)
            }
        },
        onOpenFile = onOpenNoticeFile,
        onSeeAll = onSeeAllNotices.takeIf { messages.size > shownNotices.size },
    )
    val comingUpFirst = remember(comingUp, today, overview) {
        today?.let { comingUpFirstRows(comingUp, it, nextPart = overview?.nextActive) }.orEmpty()
    }
    val comingUpHasMore = comingUpFirst.size < comingUp.size
    val comingUpAll = comingUpExpanded || !comingUpHasMore

    fun LazyListScope.toDoSection() {
        val rows = buildList {
            if (report != null && openReport != null) {
                add(OverviewRowItem("monthly-report") { MonthlyReportRow(report, onOpen = openReport, onHide = onHideReport) })
            }
        }
        val unreadable = overview != null && overview.invalidItemCount > 0
        val prompt = onAllowMessageNotifications.takeIf { messages.isNotEmpty() }
        if (rows.isNotEmpty() || unreadable || prompt != null || onOpenNotificationSettings != null) {
            item(key = "to-do-heading") { InPage { OverviewSectionHeading("To do") } }
        }
        if (rows.isNotEmpty()) item(key = "to-do") { InPage { OverviewRows(rows) } }
        prompt?.let { allow ->
            item(key = "message-notification-prompt") {
                InPage { MessageNotificationPrompt(onAllow = allow, onDismiss = onDismissMessageNotificationPrompt) }
            }
        }
        onOpenNotificationSettings?.let { openSettings ->
            item(key = "notifications-off") {
                InPage {
                    NotificationsOffCard(
                        remindersToo = true,
                        onOpenSettings = openSettings,
                        onDismiss = onDismissNotificationsOff,
                    )
                }
            }
        }
        if (unreadable) {
            item(key = "unreadable-assignments") {
                InPage {
                    InfoPanel(
                        title = "Some assignment details could not be displayed.",
                        message = "Refresh the app. If this continues, ask an administrator to update WordPress.",
                        severity = InfoPanelSeverity.Error,
                    )
                }
            }
        }
    }

    /** [note] stands under the heading: why there are no rows, or that some are still missing. */
    fun LazyListScope.comingUpSection(
        title: String,
        note: String? = null,
        errorMessage: String? = null,
        onRetry: (() -> Unit)? = null,
    ) {
        if (comingUp.isEmpty() && note == null && errorMessage == null) return
        item(key = "coming-up-heading") {
            InPage {
                OverviewSectionHeading(title) {
                    if (comingUpHasMore) {
                        TextButton(
                            onClick = { comingUpExpanded = !comingUpExpanded },
                            modifier = Modifier.besideHeading().heightIn(min = Dimens.minTouchTarget).testTag(COMING_UP_ALL_TAG),
                        ) { Text(if (comingUpExpanded) "Show less" else "See all") }
                    }
                }
            }
        }
        errorMessage?.let { message ->
            item(key = "coming-up-error") {
                InPage {
                    OverviewLoadErrorCard(
                        message = message,
                        onRetry = onRetry ?: onRefresh,
                        retrying = loading,
                        modifier = Modifier.testTag(OVERVIEW_OWN_WEEK_RETRY_CARD_TAG),
                        buttonModifier = Modifier.testTag(OVERVIEW_OWN_WEEK_RETRY_TAG),
                    )
                }
            }
        }
        note?.let {
            item(key = "coming-up-note") { InPage { Text(it, style = MaterialTheme.typography.bodyLarge) } }
        }
        if (today != null && comingUp.isNotEmpty()) {
            item(key = "coming-up") {
                InPage {
                    OverviewRows(
                        (if (comingUpAll) comingUp else comingUpFirst).map { item ->
                            OverviewRowItem(item.key) { ComingUpRow(item, today, comingUpActions) }
                        },
                    )
                }
            }
        }
    }

    StartupGate(
        phase = startupPhase,
        nothingToShow = overviewHasNothingToShow(
            assignmentsShown = overview != null,
            otherCardsShown = overviewShowsNotices(messages, openedNoticeIds, asksForNotifications = onAllowMessageNotifications != null) ||
                onOpenNotificationSettings != null ||
                openReport != null ||
                administrator?.hasContent == true ||
                emergencyRequest != null ||
                comingUp.isNotEmpty(),
        ),
        message = if (administrator == null) assignmentsLoadMessage(loading = true) else scheduleLoadMessage(loading = true),
        onScreenShown = onStartupScreenShown,
    ) {
        AppPullToRefreshBox(
            isRefreshing = loading,
            onRefresh = { if (!loading) onRefresh() },
            modifier = Modifier
                .fillMaxSize()
                .testTag(ASSIGNMENTS_PULL_TO_REFRESH_TAG),
        ) {
            LazyColumn(
                modifier = Modifier.fillMaxSize(),
                contentPadding = PaddingValues(bottom = Dimens.screenPaddingVertical),
                verticalArrangement = Arrangement.spacedBy(Dimens.spaceMd),
            ) {
                if (administrator != null) {
                    administratorOverviewItems(
                        administrator,
                        today,
                        loading,
                        onOpenSchedule,
                        topNotices,
                        onRetry = onRefresh,
                        belowNotices = { emergencyRequestItem(emergencyRequest, onOpenEmergencyInfo) },
                    )
                    if (administrator.linked) {
                        comingUpSection(
                            title = OWN_WEEK_HEADING,
                            note = when {
                                overview == null && loading -> assignmentsLoadMessage(loading = true)
                                overview != null && comingUp.isEmpty() -> EMPTY_OVERVIEW_DETAIL
                                else -> null
                            },
                            errorMessage = if (overview == null && !loading) OWN_WEEK_LOAD_ERROR_MESSAGE else null,
                            onRetry = onRefresh,
                        )
                    }
                    toDoSection()
                    return@LazyColumn
                }

                item(key = "next-part") {
                    NextPartHeader(
                        part = headerPart,
                        overview = overview,
                        comingUp = comingUp,
                        today = today,
                        loading = loading,
                        onRetry = onRefresh,
                        actions = comingUpActions,
                    )
                }
                topNoticeItems(topNotices)
                emergencyRequestItem(emergencyRequest, onOpenEmergencyInfo)
                toDoSection()
                comingUpSection("Coming up")
                if (overview != null && today != null && comingUpAll) {
                    onOpenSchedule?.let { open ->
                        item(key = "open-full-schedule") {
                            InPage {
                                OutlinedButton(
                                    onClick = { open(today, null) },
                                    modifier = Modifier
                                        .fillMaxWidth()
                                        .heightIn(min = Dimens.buttonHeight)
                                        .testTag(OPEN_FULL_SCHEDULE_TAG),
                                ) { Text(OPEN_FULL_SCHEDULE_LABEL) }
                            }
                        }
                    }
                }
            }
        }
    }

    val target = noticeTarget
    val occurrence = target?.let { id ->
        overview?.all?.firstOrNull { it.stableId == id } ?: ownMeetingNoticePart(comingUp, id)
    }
    val until = target?.let(notices::untilFor)
    if (target != null && occurrence != null && until != null && selfService != null && noticeToday != null) {
        // The reason typed for one part is only found again for that part: FieldServiceMeetingDialogs.kt says why.
        key(target) {
            AssignmentNoticeDialog(
                occurrence = occurrence,
                until = until,
                today = noticeToday,
                minDays = selfService.noticeMinDays,
                reasonMaxLength = selfService.reasonMaxLength,
                saving = noticeSaving,
                error = noticeError,
                sentCount = noticeSentCount,
                onSend = { reason -> onSendNotice?.invoke(target, reason) },
                onDismiss = {
                    noticeTarget = null
                    onClearNoticeError()
                },
            )
        }
    }
    val partGone = target != null && (overview != null || connectedDataWiped) &&
        (occurrence == null || until == null || notices.noticeFor(target) != null)
    LaunchedEffect(partGone, noticeSaving) {
        if (partGone && !noticeSaving) noticeTarget = null
    }

    val pendingWithdrawTarget = withdrawNoticeTarget
    val pendingWithdrawNotice = pendingWithdrawTarget?.let(notices::noticeFor)
    val pendingWithdrawOccurrence = pendingWithdrawTarget?.let { id ->
        overview?.all?.firstOrNull { it.stableId == id } ?: ownMeetingNoticePart(comingUp, id)
    }
    if (
        pendingWithdrawTarget != null &&
        pendingWithdrawNotice != null &&
        pendingWithdrawOccurrence != null &&
        noticeCanBeTakenBack(pendingWithdrawNotice, noticeToday)
    ) {
        WithdrawNoticeConfirmationDialog(
            occurrence = pendingWithdrawOccurrence,
            saving = noticeSaving,
            onConfirm = {
                withdrawNoticeTarget = null
                onWithdrawNotice?.invoke(pendingWithdrawNotice.id)
            },
            onDismiss = { if (!noticeSaving) withdrawNoticeTarget = null },
        )
    }
    val withdrawGone = pendingWithdrawTarget != null && (overview != null || connectedDataWiped) &&
        (pendingWithdrawOccurrence == null || pendingWithdrawNotice == null || !noticeCanBeTakenBack(pendingWithdrawNotice, noticeToday))
    LaunchedEffect(withdrawGone, noticeSaving) {
        if (withdrawGone && !noticeSaving) withdrawNoticeTarget = null
    }
}

/** The page's side margins: only the navy header goes from edge to edge. */
@Composable
internal fun InPage(content: @Composable () -> Unit) {
    Column(modifier = Modifier.fillMaxWidth().clearOfSides().padding(horizontal = Dimens.screenPadding)) { content() }
}

/** The publisher's next part, in the navy header; or what stands there without one, or that it is still loading. */
@Composable
private fun NextPartHeader(
    part: AssignmentOccurrence?,
    overview: AssignmentOverview?,
    comingUp: List<ComingUpItem>,
    today: LocalDate?,
    loading: Boolean,
    onRetry: () -> Unit,
    actions: ComingUpActions,
) {
    if (overview == null || today == null) {
        OverviewHeader(
            eyebrow = NEXT_PART_HEADING,
            title = null,
            lines = listOf(assignmentsLoadMessage(loading)),
            actions = if (!loading) {
                {
                    OverviewHeaderButton(
                        label = "Try again",
                        onClick = onRetry,
                        enabled = !loading,
                        modifier = Modifier.testTag(OVERVIEW_ASSIGNMENTS_RETRY_TAG),
                    )
                }
            } else {
                null
            },
        )
        return
    }
    if (part == null) {
        val words = overviewHeaderWithoutPart(comingUp, today)
        OverviewHeader(eyebrow = words.eyebrow, title = words.title, lines = listOf(words.line).filter(String::isNotEmpty))
        return
    }
    val open = actions.openPart(part)
    val calendar = calendarOnOverview(part, opensSchedule = actions.onOpenSchedule != null)
    val concern = actions.notices.concern(part)
    val words = overviewHeaderWithPart(part)
    OverviewHeader(
        eyebrow = words.eyebrow,
        title = words.title,
        lines = listOf(
            overviewDateLine(today, part.date),
            words.line,
            overviewPartFlags(part).joinToString(", ", transform = ComingUpFlag::label),
        ).filter(String::isNotEmpty),
        onOpen = open,
        openLabel = SEE_SCHEDULE_LABEL,
        openDescription = SHOW_ASSIGNMENT_IN_SCHEDULE_LABEL,
        actions = if (calendar || concern) {
            {
                if (calendar) OverviewHeaderButton(label = ADD_TO_CALENDAR_LABEL, onClick = rememberAddToCalendar(part))
                OccurrenceNoticeSection(part, actions.notices) { label, modifier, onClick ->
                    OverviewHeaderButton(label = label, onClick = onClick, modifier = modifier, enabled = !actions.notices.busy)
                }
            }
        } else {
            null
        },
    )
}

internal const val NEXT_PART_HEADING = "Your next part"
internal const val OWN_WEEK_HEADING = "Your own week"

internal const val EMPTY_OVERVIEW_DETAIL =
    "Nothing is assigned to you so far. Later weeks may not be scheduled yet."

internal const val COMING_UP_ALL_TAG = "overview-coming-up-all"
internal const val NEXT_MIDWEEK_MEETING_TAG = "next-midweek-meeting"
internal const val OPEN_FULL_SCHEDULE_TAG = "overview-open-full-schedule"
internal const val OPEN_FULL_SCHEDULE_LABEL = "See the full schedule"
internal const val OVERVIEW_ASSIGNMENTS_RETRY_TAG = "overview-assignments-retry"
internal const val OVERVIEW_OWN_WEEK_RETRY_CARD_TAG = "overview-own-week-retry-card"
internal const val OVERVIEW_OWN_WEEK_RETRY_TAG = "overview-own-week-retry"
internal const val OWN_WEEK_LOAD_ERROR_MESSAGE =
    "Your own week could not be loaded. Check your connection and try again."

internal const val SHOW_ASSIGNMENT_IN_SCHEDULE_LABEL = "Show this assignment in the schedule"

internal fun midweekMeetingFocus(week: MeetingWeek): String = "week:${week.id}"

internal fun publicTalkFocus(talk: PublicTalk): String = "talk:${talk.id}"

internal fun nothingAssigned(overview: AssignmentOverview): Boolean = overview.all.isEmpty()

internal fun overviewHasNothingToShow(assignmentsShown: Boolean, otherCardsShown: Boolean): Boolean =
    !assignmentsShown && !otherCardsShown

/** Whether the Overview shows something of [messages]: one at its top, or the card that asks for notifications about them. */
internal fun overviewShowsNotices(
    messages: List<CongregationMessage>,
    openedNoticeIds: Set<String>,
    asksForNotifications: Boolean,
): Boolean = topNotices(messages, openedNoticeIds).isNotEmpty() || (asksForNotifications && messages.isNotEmpty())

internal fun assignmentsLoadMessage(loading: Boolean): String =
    if (loading) {
        "Loading your assignments…"
    } else {
        "Your assignments aren’t available yet. Refresh to try again."
    }

internal fun supportAssignmentPrimaryDate(
    assignment: OwnSupportAssignment,
    from: String,
    to: String,
): String = when {
    assignment.meetingScope == "weekend" -> assignment.weekendDate
    assignment.meetingScope == "both" &&
        assignment.meetingDate !in from..to &&
        assignment.weekendDate in from..to -> assignment.weekendDate
    else -> assignment.meetingDate
}

// =========================================================================
// PREVIEWS (small and big phones, light and dark, 1.5x font scale)
// =========================================================================

@Preview(name = "Overview - Small Phone (360dp)", widthDp = 360, heightDp = 740)
@Composable
internal fun AssignmentsScreenSmallPhonePreview() {
    CongregationAssistantTheme(darkTheme = false) { AssignmentsScreenPreviewContent() }
}

@Preview(name = "Overview - Big Phone (412dp)", widthDp = 412, heightDp = 915)
@Composable
internal fun AssignmentsScreenBigPhonePreview() {
    CongregationAssistantTheme(darkTheme = false) { AssignmentsScreenPreviewContent() }
}

@Preview(name = "Overview - Dark Theme (412dp)", widthDp = 412, heightDp = 915)
@Composable
internal fun AssignmentsScreenDarkPreview() {
    CongregationAssistantTheme(darkTheme = true) { AssignmentsScreenPreviewContent() }
}

@Preview(name = "Overview - Large Font Scale (1.5x)", widthDp = 360, fontScale = 1.5f)
@Composable
internal fun AssignmentsScreenLargeFontPreview() {
    CongregationAssistantTheme(darkTheme = false) { AssignmentsScreenPreviewContent() }
}

@Preview(name = "Overview - Nothing Assigned", widthDp = 360, heightDp = 740)
@Composable
internal fun AssignmentsScreenEmptyPreview() {
    CongregationAssistantTheme(darkTheme = false) {
        AssignmentsScreen(
            assignments = previewAssignments(emptyList()),
            loading = false,
            siteToday = PREVIEW_TODAY,
            schedule = null,
            onOpenSchedule = { _, _ -> },
        )
    }
}

private val PREVIEW_TODAY = LocalDate.of(2027, 1, 12)

@Composable
private fun AssignmentsScreenPreviewContent() {
    AssignmentsScreen(
        assignments = previewAssignments(
            listOf(
                OwnFieldServiceMeeting(
                    key = "saturday",
                    date = "2027-01-16",
                    cancelled = false,
                    groupName = "Group 3",
                    startTime = "09:30",
                    locationLabel = "Kingdom Hall",
                    conductorName = "Mark Rivers",
                    zoomUrl = null,
                    locationNotes = null,
                ),
            ),
        ),
        loading = false,
        siteToday = PREVIEW_TODAY,
        report = MonthlyReportRowText("December report", "Not sent yet", "Your report for December 2026 has not been sent yet."),
        onOpenReport = {},
        onHideReport = {},
        nextPublicTalk = PublicTalk(
            id = "talk-1",
            date = "2027-01-17",
            talkNumber = 42,
            title = "A Hopeful Future",
            speakerName = "Peter Lang",
            isLocal = false,
            speakerParticipantId = null,
            chairmanParticipantId = null,
            chairmanName = null,
            watchtowerReaderParticipantId = null,
            watchtowerReaderName = null,
            songNumber = null,
            speakerCongregation = "Westbrook",
            status = "planned",
            rowVersion = 1,
        ),
        schedule = null,
        onOpenSchedule = { _, _ -> },
    )
}

private fun previewAssignments(meetings: List<OwnFieldServiceMeeting>) = OwnAssignments(
    from = "2027-01-11",
    to = "2027-04-11",
    assignments = if (meetings.isEmpty()) {
        emptyList()
    } else {
        listOf(
            OwnAssignment(
                weekId = "preview-week",
                meetingDate = "2027-01-14",
                cancelled = false,
                partId = "preview-part",
                section = "treasures",
                partNumber = 3,
                title = "Bible Reading",
                role = "student",
                assignmentId = "preview-1",
                roleLabel = "Student",
            ),
        )
    },
    supportAssignments = emptyList(),
    serviceAssignments = emptyList(),
    publicTalkAssignments = emptyList(),
    fieldServiceMeetings = meetings,
)

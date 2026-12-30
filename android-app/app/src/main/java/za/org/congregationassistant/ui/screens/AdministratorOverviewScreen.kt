package za.org.congregationassistant.ui.screens

import androidx.compose.foundation.clickable
import androidx.compose.foundation.layout.Arrangement
import androidx.compose.foundation.layout.Box
import androidx.compose.foundation.layout.Column
import androidx.compose.foundation.layout.PaddingValues
import androidx.compose.foundation.layout.Row
import androidx.compose.foundation.layout.fillMaxWidth
import androidx.compose.foundation.layout.heightIn
import androidx.compose.foundation.layout.padding
import androidx.compose.foundation.lazy.LazyListScope
import androidx.compose.foundation.shape.CircleShape
import androidx.compose.material3.FilledTonalButton
import androidx.compose.material3.MaterialTheme
import androidx.compose.material3.Text
import androidx.compose.material3.TextButton
import androidx.compose.runtime.Composable
import androidx.compose.ui.Alignment
import androidx.compose.ui.Modifier
import androidx.compose.ui.platform.testTag
import androidx.compose.ui.semantics.Role
import androidx.compose.ui.semantics.contentDescription
import androidx.compose.ui.semantics.heading
import androidx.compose.ui.semantics.semantics
import androidx.compose.ui.text.font.FontWeight
import androidx.compose.ui.unit.dp
import java.time.LocalDate
import java.time.Month
import java.time.YearMonth
import java.time.format.DateTimeFormatter
import java.time.format.TextStyle
import java.util.Locale
import za.org.congregationassistant.data.AdminOverviewAttendance
import za.org.congregationassistant.data.AdminOverviewReports
import za.org.congregationassistant.data.AssignmentSlot
import za.org.congregationassistant.data.DraftKind
import za.org.congregationassistant.data.MeetingPart
import za.org.congregationassistant.data.MeetingWeek
import za.org.congregationassistant.data.PublicTalk
import za.org.congregationassistant.data.ScheduleDraft
import za.org.congregationassistant.data.SupportAssignment
import za.org.congregationassistant.data.WeekendMeeting
import za.org.congregationassistant.ui.AdminNeedKind
import za.org.congregationassistant.ui.AdminNeeds
import za.org.congregationassistant.ui.AdminNeedsKnown
import za.org.congregationassistant.ui.AppUiState
import za.org.congregationassistant.ui.FILLS_BOTH_MEETINGS
import za.org.congregationassistant.ui.MeetingCard
import za.org.congregationassistant.ui.MeetingCardNote
import za.org.congregationassistant.ui.MeetingCards
import za.org.congregationassistant.ui.MeetingCardsWeek
import za.org.congregationassistant.ui.OpenPart
import za.org.congregationassistant.ui.OpenPartState
import za.org.congregationassistant.ui.OpenPartTarget
import za.org.congregationassistant.ui.adminNeeds
import za.org.congregationassistant.ui.attendanceToEnter
import za.org.congregationassistant.ui.canChooseFor
import za.org.congregationassistant.ui.canViewOwnAssignments
import za.org.congregationassistant.ui.canViewSchedule
import za.org.congregationassistant.ui.components.AppCard
import za.org.congregationassistant.ui.components.StatusBadge
import za.org.congregationassistant.ui.components.StatusKind
import za.org.congregationassistant.ui.draftNeedLine
import za.org.congregationassistant.ui.draftNeedTitle
import za.org.congregationassistant.ui.effectiveScopes
import za.org.congregationassistant.ui.isAdministratorPhone
import za.org.congregationassistant.ui.meetingCards
import za.org.congregationassistant.ui.reportsProgress
import za.org.congregationassistant.ui.theme.Dimens
import za.org.congregationassistant.ui.urgentDrafts

/*
 * What an administrator's Overview has above their own week: what waits for them, and what is
 * open in the next meetings. The numbers and the open parts are worked out in AdminOverview.kt;
 * [AssignmentsScreen] is the page they stand on.
 */

/** How many open parts one meeting shows; the others are on the schedule. */
internal const val MEETING_CARD_OPEN_PARTS = 3

internal fun adminNeedTag(kind: AdminNeedKind): String = "admin-need:${kind.name}"
internal fun adminNeedDraftTag(kind: DraftKind, month: YearMonth): String = "admin-need:draft:${kind.wire}:$month"
internal fun meetingCardTag(meeting: String): String = "meeting-card:$meeting"
internal fun openPartTag(meeting: String, id: String): String = "open-part:$meeting:$id"
internal fun chooseOpenPartTag(meeting: String, id: String): String = "choose-open-part:$meeting:$id"

internal const val OVERVIEW_HERO_RETRY_TAG = "overview-hero-retry"
internal const val OVERVIEW_SCHEDULE_RETRY_CARD_TAG = "overview-schedule-retry-card"
internal const val OVERVIEW_SCHEDULE_RETRY_TAG = "overview-schedule-retry"
internal const val SCHEDULE_LOAD_ERROR_MESSAGE =
    "This week’s meetings could not be loaded. Check your connection and try again."

/** What an administrator's Overview shows (see [administratorOverview]). */
internal class AdministratorOverview(
    val needs: AdminNeeds,
    /** The due month's reports; null while that is not known, or not this account's. */
    val reports: AdminOverviewReports?,
    val attendance: AdminOverviewAttendance?,
    /** The next meetings; null while there is no schedule, or it does not reach that week. */
    val meetings: MeetingCards?,
    val scheduleLoaded: Boolean,
    /** Whether an open part gets its Choose or Replace button (see AppUiState.canChooseFor). */
    val canChoose: (OpenPart) -> Boolean,
    /** The account is linked to a publisher, who has a week of their own. */
    val linked: Boolean,
    val actions: AdministratorOverviewActions,
    /** The schedules this account plans that still have names to publish for a meeting that is near, soonest first. */
    val drafts: List<ScheduleDraft> = emptyList(),
    /** The congregation's date, which says how near that is. */
    val today: LocalDate? = null,
) {
    /** Something of this page's own to show while the first load still runs. */
    val hasContent: Boolean get() = scheduleLoaded || needs.needs.isNotEmpty()
}

/** Where the rows lead; null where this account can't go, so the row says its number and no more. */
internal class AdministratorOverviewActions(
    val onOpenRequests: (() -> Unit)? = null,
    val onOpenCardRequests: (() -> Unit)? = null,
    /** Opens the Notice board, where elders' notices wait above the others. */
    val onOpenNotices: (() -> Unit)? = null,
    val onOpenReports: (() -> Unit)? = null,
    /** Hides the missing reports until next month's are due; null for the Secretary, whose work they are. */
    val onHideReports: (() -> Unit)? = null,
    /** Opens Attendance on the week that starts on this Monday; null for the week it would open on. */
    val onOpenAttendance: ((LocalDate?) -> Unit)? = null,
    /** Opens Public talks, to add the talk the weekend still needs. */
    val onOpenPublicTalks: (() -> Unit)? = null,
    /** Opens the Schedule at the week of this day, where a month that waits is published. */
    val onOpenDraft: ((LocalDate) -> Unit)? = null,
    val onReplaceSlot: (MeetingPart, AssignmentSlot) -> Unit = { _, _ -> },
    /** With what the choice does at the week's other meeting, if it does anything there ([openPartChooserNote]). */
    val onChooseSupport: (MeetingWeek, SupportAssignment, String?) -> Unit = { _, _, _ -> },
    val onChooseTalkRole: (PublicTalk, String) -> Unit = { _, _ -> },
    val onChooseConductor: (WeekendMeeting) -> Unit = {},
    val onChooseVisitPeople: (WeekendMeeting) -> Unit = {},
) {
    fun choose(part: OpenPart) = when (val target = part.target) {
        is OpenPartTarget.Part -> onReplaceSlot(target.part, target.slot)
        is OpenPartTarget.Support -> onChooseSupport(target.week, target.assignment, openPartChooserNote(part))
        is OpenPartTarget.Talk -> onChooseTalkRole(target.talk, target.role)
        is OpenPartTarget.Conductor -> onChooseConductor(target.weekend)
        is OpenPartTarget.VisitTalk -> onChooseVisitPeople(target.weekend)
    }
}

/** The administrator's Overview from the app's state on the congregation's [today]; null on a publisher's phone. */
internal fun AppUiState.administratorOverview(
    today: LocalDate,
    actions: AdministratorOverviewActions,
    /** The month whose missing reports were hidden here ([adminNeeds]). */
    reportsHiddenFor: YearMonth? = null,
): AdministratorOverview? {
    val scopes = effectiveScopes()
    if (!isAdministratorPhone() || !canViewSchedule(scopes)) return null
    return AdministratorOverview(
        needs = adminNeeds(this, today, reportsHiddenFor),
        reports = reportsProgress(today),
        attendance = attendanceToEnter(),
        meetings = schedule?.let { meetingCards(it, today) },
        scheduleLoaded = schedule != null,
        canChoose = ::canChooseFor,
        linked = canViewOwnAssignments(scopes),
        actions = actions,
        drafts = schedule?.urgentDrafts(today).orEmpty(),
        today = today,
    )
}

internal fun LazyListScope.administratorOverviewItems(
    administrator: AdministratorOverview,
    today: LocalDate?,
    loading: Boolean,
    onOpenSchedule: ((LocalDate, String?) -> Unit)?,
    topNotices: TopNoticesState,
    onRetry: () -> Unit = {},
    /** What the congregation asks of this person, not of an administrator. */
    belowNotices: LazyListScope.() -> Unit = {},
) {
    item(key = "needs-you") {
        OverviewHeader(
            eyebrow = "Needs you",
            title = adminNeedsTitle(administrator.needs),
            lines = listOfNotNull(
                adminNeedsNote(administrator.needs),
                today?.let { nextMeetingLine(administrator.meetings, it) },
            ),
            actions = if (administrator.needs.known == AdminNeedsKnown.SOME) {
                {
                    OverviewHeaderButton(
                        label = if (loading) "Trying again…" else "Try again",
                        onClick = onRetry,
                        enabled = !loading,
                        modifier = Modifier.testTag(OVERVIEW_HERO_RETRY_TAG),
                    )
                }
            } else {
                null
            },
        )
    }
    topNoticeItems(topNotices)
    belowNotices()
    val rows = adminNeedRows(administrator)
    if (rows.isNotEmpty()) {
        item(key = "needs-you-rows") {
            InPage {
                OverviewRows(
                    rows.map { row ->
                        OverviewRowItem(row.rowKey) {
                            OverviewRow(
                                title = row.title,
                                line = row.line,
                                label = row.label,
                                tile = { OverviewCountTile(row.count) },
                                modifier = Modifier.testTag(row.testTag),
                                action = adminNeedOpener(row, administrator),
                                below = administrator.actions.onHideReports?.takeIf { row.kind == AdminNeedKind.REPORTS_MISSING }?.let { hide ->
                                    {
                                        OverviewRowButton(
                                            label = HIDE_UNTIL_NEXT_MONTH,
                                            onClick = hide,
                                            modifier = Modifier.semantics { contentDescription = "$HIDE_UNTIL_NEXT_MONTH, ${row.title}" },
                                        )
                                    }
                                },
                            )
                        }
                    },
                )
            }
        }
    }
    val meetings = administrator.meetings
    if (meetings == null || today == null) {
        if (!loading && !administrator.scheduleLoaded) {
            item(key = "meetings-heading") {
                InPage { OverviewSectionHeading("This week’s meetings") }
            }
            item(key = "meetings-missing") {
                InPage {
                    OverviewLoadErrorCard(
                        message = SCHEDULE_LOAD_ERROR_MESSAGE,
                        onRetry = onRetry,
                        retrying = loading,
                        modifier = Modifier.testTag(OVERVIEW_SCHEDULE_RETRY_CARD_TAG),
                        buttonModifier = Modifier.testTag(OVERVIEW_SCHEDULE_RETRY_TAG),
                    )
                }
            }
            return
        }
        // No numbers from a schedule that isn't here, or a saved one that ends before this week.
        item(key = "meetings-missing") {
            InPage { Text(scheduleLoadMessage(loading), style = MaterialTheme.typography.bodyLarge) }
        }
        return
    }
    item(key = "meetings-heading") {
        InPage {
            OverviewSectionHeading(
                if (meetings.week == MeetingCardsWeek.THIS) "This week’s meetings" else "Next week’s meetings",
            ) {
                if (meetings.openParts > 0) {
                    Text(
                        if (meetings.openParts == 1) "1 open part" else "${meetings.openParts} open parts",
                        style = MaterialTheme.typography.labelLarge,
                        fontWeight = FontWeight.Bold,
                        color = MaterialTheme.colorScheme.tertiary,
                    )
                }
            }
        }
    }
    meetings.cards.forEach { card ->
        item(key = "meeting-${card.meeting}") {
            InPage {
                MeetingCardView(
                    card = card,
                    today = today,
                    canAddTalk = meetings.canAddTalk && card.note == MeetingCardNote.NO_TALK,
                    administrator = administrator,
                    loading = loading,
                    onOpenSchedule = onOpenSchedule,
                )
            }
        }
    }
}

/** "3 things to sort out"; what is not known yet is never "nothing". */
internal fun adminNeedsTitle(needs: AdminNeeds): String = when (needs.needs.size) {
    0 -> adminNeedsUnknown(needs.known) ?: "Nothing waiting"
    1 -> "1 thing to sort out"
    else -> "${needs.needs.size} things to sort out"
}

/** Under a number that may still grow: that it may. */
internal fun adminNeedsNote(needs: AdminNeeds): String? =
    if (needs.needs.isEmpty()) null else adminNeedsUnknown(needs.known)

private fun adminNeedsUnknown(known: AdminNeedsKnown): String? = when (known) {
    AdminNeedsKnown.ALL -> null
    AdminNeedsKnown.CHECKING -> "Checking what needs you…"
    AdminNeedsKnown.SOME -> "Some numbers could not be loaded."
}

/** "Thursday’s meeting is in 2 days", for the next one that is held; null when there is none in those weeks. */
internal fun nextMeetingLine(meetings: MeetingCards?, today: LocalDate): String? {
    val next = meetings?.cards?.firstOrNull { it.note != MeetingCardNote.CANCELLED } ?: return null
    return daysUntilLabel(today, next.date)?.let { "${weekdayName(next.date)}’s meeting is $it" }
}

/** One row of what waits: its number is [count], in the tile. */
internal data class AdminNeedRow(
    val kind: AdminNeedKind,
    val count: Int,
    val title: String,
    val line: String,
    val draft: ScheduleDraft? = null,
) {
    /** Stable key within [OverviewRows], distinct per urgent schedule and month. */
    val rowKey: String
        get() = draft?.let { "${kind.name}:${it.kind.wire}:${it.month}" } ?: kind.name

    /** Test tag for this row, distinct per urgent schedule and month. */
    val testTag: String
        get() = draft?.let { adminNeedDraftTag(it.kind, it.month) } ?: adminNeedTag(kind)

    /** The number is not said twice where the line has it already. */
    val label: String
        get() = listOfNotNull(
            title,
            count.toString().takeUnless { kind == AdminNeedKind.NOTICES_TO_APPROVE || draft != null },
            line,
        ).filter(String::isNotEmpty).joinToString(", ")
}

/** The rows under the header. Open parts have none: they stand on the meeting cards. */
internal fun adminNeedRows(administrator: AdministratorOverview): List<AdminNeedRow> =
    administrator.needs.needs.flatMap { (kind, count) ->
        when (kind) {
            AdminNeedKind.REQUESTS -> listOf(AdminNeedRow(kind, count, "Requests", "From publishers"))
            AdminNeedKind.CARD_REQUESTS -> listOf(AdminNeedRow(kind, count, "Map card requests", "Waiting for an answer"))
            AdminNeedKind.NOTICES_TO_APPROVE -> listOf(AdminNeedRow(kind, count, "Notices to approve", "$count waiting"))
            AdminNeedKind.DRAFTS_TO_PUBLISH -> if (administrator.drafts.isNotEmpty()) {
                administrator.drafts.map { draft ->
                    AdminNeedRow(
                        kind = kind,
                        count = draft.waiting,
                        title = draftNeedTitle(draft),
                        line = draftNeedLine(draft, administrator.today),
                        draft = draft,
                    )
                }
            } else {
                listOf(AdminNeedRow(kind, count, "Names not published yet", ""))
            }
            AdminNeedKind.REPORTS_MISSING -> listOf(AdminNeedRow(kind, count, "Reports missing", reportsLine(administrator.reports)))
            AdminNeedKind.ATTENDANCE_TO_ENTER -> listOf(
                AdminNeedRow(kind, count, "Attendance to enter", attendanceLine(count, administrator.attendance?.latestDate)),
            )
            AdminNeedKind.OPEN_PARTS -> emptyList()
        }
    }

private fun reportsLine(reports: AdminOverviewReports?): String = reports?.let {
    "${Month.of(it.month).getDisplayName(TextStyle.FULL_STANDALONE, Locale.getDefault())}: ${it.received} of ${it.expected} are in"
}.orEmpty()

private fun attendanceLine(count: Int, latest: LocalDate?): String = when {
    latest == null -> ""
    count == 1 -> noticeDialogDate(latest)
    else -> "$count meetings, latest ${noticeDialogDate(latest)}"
}

internal fun adminNeedOpener(row: AdminNeedRow, administrator: AdministratorOverview): OverviewRowAction? {
    val actions = administrator.actions
    return when (row.kind) {
        AdminNeedKind.REQUESTS -> actions.onOpenRequests?.let { OverviewRowAction.Open("Open requests", it) }
        AdminNeedKind.CARD_REQUESTS -> actions.onOpenCardRequests?.let { OverviewRowAction.Open("Open maps", it) }
        AdminNeedKind.NOTICES_TO_APPROVE -> actions.onOpenNotices?.let { OverviewRowAction.Open("Open notice board", it) }
        AdminNeedKind.DRAFTS_TO_PUBLISH -> actions.onOpenDraft?.let { open ->
            val first = (row.draft ?: administrator.drafts.firstOrNull())?.firstDate
            first?.let { OverviewRowAction.Open("Open schedule") { open(it) } }
        }
        AdminNeedKind.REPORTS_MISSING -> actions.onOpenReports?.let { OverviewRowAction.Open("Open reports", it) }
        AdminNeedKind.ATTENDANCE_TO_ENTER -> actions.onOpenAttendance?.let { open ->
            OverviewRowAction.Open("Open attendance") { open(administrator.attendance?.latestWeekStart) }
        }
        AdminNeedKind.OPEN_PARTS -> null
    }
}

private fun weekdayName(date: LocalDate): String =
    date.dayOfWeek.getDisplayName(TextStyle.FULL_STANDALONE, Locale.getDefault())

/**
 * "Thursday meeting", by the day it is held: in the circuit overseer's week, or when a meeting
 * was moved, that is not the day the congregation usually meets.
 */
internal fun meetingCardTitle(card: MeetingCard): String = "${weekdayName(card.date)} meeting"

/** "14 January, in 2 days", or with a visiting speaker "17 January, Peter Lang visiting". */
internal fun meetingCardLine(card: MeetingCard, today: LocalDate): String = listOfNotNull(
    card.date.format(DateTimeFormatter.ofPattern("d MMMM", Locale.getDefault())),
    card.visitingSpeaker?.let { "$it visiting" } ?: daysUntilLabel(today, card.date),
).joinToString(", ")

/** "Leo Fischer can’t do it", never why; or that nobody has the part. */
internal fun openPartLine(part: OpenPart): String = when (part.state) {
    OpenPartState.EMPTY -> "Nobody yet"
    OpenPartState.CANT_DO -> part.person?.trim()?.takeIf(String::isNotEmpty)?.let { "$it can’t do it" } ?: "Can’t do it"
}

/** "Also changes the Sunday meeting": what choosing somebody does at the week's other meeting. Null when it does nothing there. */
internal fun openPartAlsoChanges(part: OpenPart): String? =
    part.alsoChanges?.let { "Also changes the ${weekdayName(it)} meeting" }

/** What the dialog that chooses somebody for a duty says about the week's other meeting; null for nothing. */
internal fun openPartChooserNote(part: OpenPart): String? =
    if (part.bothMeetings) FILLS_BOTH_MEETINGS else openPartAlsoChanges(part)

/** What a screen reader says for the button, starting with the word on it. */
internal fun openPartButtonLabel(part: OpenPart, meetingTitle: String): String = listOfNotNull(
    "Replace ${part.person}".takeIf { part.state == OpenPartState.CANT_DO && !part.person.isNullOrBlank() }
        ?: "${openPartButton(part)} ${part.label}",
    part.label.takeIf { part.state == OpenPartState.CANT_DO && !part.person.isNullOrBlank() },
    meetingTitle,
    openPartAlsoChanges(part),
).joinToString(", ")

private fun openPartButton(part: OpenPart): String = if (part.state == OpenPartState.CANT_DO) "Replace" else "Choose"

/** The schedule's own id for what is open, where it has one: nothing marks a midweek part nobody has. */
internal fun openPartFocus(part: OpenPart, meeting: String): String? = when (val target = part.target) {
    is OpenPartTarget.Part -> target.slot.assignment?.let { "meeting:${it.id}" }
    is OpenPartTarget.Support -> target.assignment.id.takeIf(String::isNotEmpty)?.let { "support:$it:$meeting" }
    is OpenPartTarget.Talk -> "talk:${target.talk.id}:${target.role}"
    is OpenPartTarget.Conductor -> watchtowerConductorAnchor(target.weekend.date)
    is OpenPartTarget.VisitTalk -> visitChairmanAnchor(target.weekend.date)
}

@Composable
private fun MeetingCardView(
    card: MeetingCard,
    today: LocalDate,
    canAddTalk: Boolean,
    administrator: AdministratorOverview,
    loading: Boolean,
    onOpenSchedule: ((LocalDate, String?) -> Unit)?,
) {
    val title = meetingCardTitle(card)
    AppCard(
        modifier = Modifier.testTag(meetingCardTag(card.meeting)),
        contentPadding = PaddingValues(vertical = Dimens.cardPadding),
        verticalArrangement = Arrangement.spacedBy(0.dp),
    ) {
        Column(
            modifier = Modifier.padding(
                start = Dimens.cardPadding,
                end = Dimens.cardPadding,
                // Apart from the first part under it, which would read as one more line about the meeting.
                bottom = if (canAddTalk || card.openParts.isNotEmpty()) Dimens.spaceSm else 0.dp,
            ),
            verticalArrangement = Arrangement.spacedBy(Dimens.spaceXs),
        ) {
            Text(
                title,
                style = MaterialTheme.typography.titleMedium,
                fontWeight = FontWeight.Bold,
                modifier = Modifier.semantics { heading() },
            )
            Text(
                meetingCardLine(card, today),
                style = MaterialTheme.typography.bodyMedium,
                color = MaterialTheme.colorScheme.onSurfaceVariant,
            )
            when (card.note) {
                MeetingCardNote.CANCELLED -> StatusBadge(kind = StatusKind.Cancelled, label = "Cancelled")
                MeetingCardNote.NO_PROGRAMME -> Text("The programme has not been added yet.", style = MaterialTheme.typography.bodyLarge)
                MeetingCardNote.NO_TALK -> if (!canAddTalk) Text(NO_TALK_YET, style = MaterialTheme.typography.bodyLarge)
                MeetingCardNote.TALK_NOT_PUBLISHED -> Text(TALK_NOT_PUBLISHED_YET, style = MaterialTheme.typography.bodyLarge)
                null -> Unit
            }
        }
        if (canAddTalk) {
            OpenPartRow(
                label = NO_TALK_YET,
                lines = emptyList(),
                onOpen = administrator.actions.onOpenPublicTalks,
                openLabel = "Open public talks",
            )
        }
        val shown = card.openParts.take(MEETING_CARD_OPEN_PARTS)
        shown.forEachIndexed { index, part ->
            if (index > 0 || canAddTalk) OverviewRowDivider()
            val canChoose = administrator.canChoose(part)
            OpenPartRow(
                label = part.label,
                lines = listOfNotNull(
                    openPartLine(part),
                    "Both meetings".takeIf { part.bothMeetings },
                    // Only beside the button that does it.
                    openPartAlsoChanges(part).takeIf { canChoose },
                ),
                onOpen = onOpenSchedule?.let { open -> { open(card.date, openPartFocus(part, card.meeting)) } },
                openLabel = if (openPartFocus(part, card.meeting) == null) OPEN_WEEK_SCHEDULE_LABEL else SHOW_ASSIGNMENT_IN_SCHEDULE_LABEL,
                modifier = Modifier.testTag(openPartTag(card.meeting, part.id)),
            ) {
                if (canChoose) {
                    FilledTonalButton(
                        onClick = { administrator.actions.choose(part) },
                        // The choosers don't open while the schedule reloads.
                        enabled = !loading,
                        shape = CircleShape,
                        modifier = Modifier
                            .heightIn(min = Dimens.minTouchTarget)
                            .testTag(chooseOpenPartTag(card.meeting, part.id))
                            .semantics { contentDescription = openPartButtonLabel(part, title) },
                    ) { Text(openPartButton(part), fontWeight = FontWeight.Bold) }
                }
            }
        }
        val more = card.openParts.size - shown.size
        if (more > 0) {
            if (onOpenSchedule != null) {
                TextButton(
                    onClick = { onOpenSchedule(card.date, null) },
                    modifier = Modifier
                        .padding(horizontal = Dimens.spaceXs)
                        .heightIn(min = Dimens.minTouchTarget)
                        .semantics { contentDescription = "and $more more, $title" },
                ) { Text("and $more more") }
            } else {
                Text(
                    "and $more more",
                    modifier = Modifier.padding(horizontal = Dimens.cardPadding, vertical = Dimens.spaceXs),
                    style = MaterialTheme.typography.bodyMedium,
                )
            }
        }
    }
}

private const val NO_TALK_YET = "No public talk entered yet"
private const val TALK_NOT_PUBLISHED_YET = "The public talk is not published yet."

/** What is open and why, pressed to see it on the schedule; [button] stands beside it, or under it at large text. */
@Composable
private fun OpenPartRow(
    label: String,
    lines: List<String>,
    onOpen: (() -> Unit)?,
    openLabel: String,
    modifier: Modifier = Modifier,
    button: @Composable () -> Unit = {},
) {
    val clickable = onOpen?.let {
        Modifier.clickable(onClickLabel = openLabel, role = Role.Button, onClick = it)
    } ?: Modifier
    val words: @Composable (Modifier) -> Unit = { place ->
        Column(
            modifier = place
                .then(modifier)
                .then(clickable)
                .semantics(mergeDescendants = true) {}
                .heightIn(min = Dimens.minTouchTarget)
                .padding(start = Dimens.cardPadding, end = Dimens.spaceSm, top = Dimens.spaceXs, bottom = Dimens.spaceXs),
            verticalArrangement = Arrangement.Center,
        ) {
            Text(label, style = MaterialTheme.typography.titleSmall, fontWeight = FontWeight.Bold)
            lines.forEachIndexed { index, line ->
                Text(
                    line,
                    style = MaterialTheme.typography.bodyMedium,
                    color = if (index == 0) MaterialTheme.colorScheme.tertiary else MaterialTheme.colorScheme.onSurfaceVariant,
                )
            }
        }
    }
    if (overviewRowsStacked()) {
        Column(modifier = Modifier.fillMaxWidth().padding(vertical = Dimens.spaceXs)) {
            words(Modifier.fillMaxWidth())
            Box(modifier = Modifier.padding(horizontal = Dimens.cardPadding)) { button() }
        }
    } else {
        Row(
            modifier = Modifier.fillMaxWidth().padding(end = Dimens.cardPadding, top = Dimens.spaceXs, bottom = Dimens.spaceXs),
            verticalAlignment = Alignment.CenterVertically,
        ) {
            words(Modifier.weight(1f))
            button()
        }
    }
}

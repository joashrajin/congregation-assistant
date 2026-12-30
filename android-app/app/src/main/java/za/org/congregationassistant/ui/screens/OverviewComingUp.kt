package za.org.congregationassistant.ui.screens

import androidx.compose.foundation.layout.Arrangement
import androidx.compose.foundation.layout.FlowRow
import androidx.compose.foundation.layout.fillMaxWidth
import androidx.compose.material3.MaterialTheme
import androidx.compose.material3.Text
import androidx.compose.runtime.Composable
import androidx.compose.runtime.getValue
import androidx.compose.runtime.mutableStateOf
import androidx.compose.runtime.saveable.rememberSaveable
import androidx.compose.runtime.setValue
import androidx.compose.ui.Modifier
import androidx.compose.ui.platform.LocalContext
import androidx.compose.ui.platform.testTag
import androidx.compose.ui.res.painterResource
import java.time.LocalDate
import za.org.congregationassistant.R
import za.org.congregationassistant.data.AssignmentOccurrence
import za.org.congregationassistant.data.AssignmentStatus
import za.org.congregationassistant.data.PublicTalk
import za.org.congregationassistant.ui.theme.Dimens

internal const val SEE_SCHEDULE_LABEL = "See schedule"
internal const val OPEN_WEEK_SCHEDULE_LABEL = "Open this week’s schedule"
internal const val SEE_ALL_SHIFTS_LABEL = "See all shifts"

/** What the rows of "Coming up" can open and do. */
internal class ComingUpActions(
    val notices: OverviewNotices,
    /** Opens the schedule on the week of a date, at one thing on it; null when this phone has no schedule. */
    val onOpenSchedule: ((LocalDate, String?) -> Unit)?,
    /** Offer (true) or withdraw (false) hospitality for a visiting speaker. */
    val onHospitality: ((PublicTalk, Boolean) -> Unit)?,
    val hospitalitySaving: Boolean,
    /** Opens the Public witnessing page; null when this phone has none. */
    val onOpenPublicWitnessing: (() -> Unit)?,
) {
    /** Opens the schedule at [part]; null for a talk in another congregation, which is not on it. */
    fun openPart(part: AssignmentOccurrence): (() -> Unit)? =
        onOpenSchedule?.takeUnless { part.isAwayTalk }?.let { open -> { open(part.date, part.stableId) } }
}

/**
 * One row of "Coming up". Pressing it opens the schedule at what it shows; what is not on the
 * schedule, or has something to answer, opens where it is.
 */
@Composable
internal fun ComingUpRow(item: ComingUpItem, today: LocalDate, actions: ComingUpActions) {
    val words = comingUpRowText(item, today, canOffer = actions.onHospitality != null)
    var expanded by rememberSaveable { mutableStateOf(false) }
    val details = comingUpDetails(item, actions)
    val open = if (details == null) comingUpOpener(item, actions) else null
    val ownParts = when (item) {
        is ComingUpItem.Part -> listOf(item.occurrence)
        is ComingUpItem.Talk -> item.ownParts
        else -> emptyList()
    }.filter { partHasMore(it, actions) }
    // A field service meeting they conduct, once there is something to say about not making it.
    val conducted = (item as? ComingUpItem.ServiceMeeting)?.meeting?.asNoticePart()?.takeIf(actions.notices::concern)
    OverviewRow(
        title = words.title,
        line = words.line,
        label = words.label,
        flags = words.flags,
        tile = {
            when (val tile = words.tile) {
                is ComingUpTile.Day -> OverviewDayTile(tile.date, own = words.own)
                ComingUpTile.Cleaning -> OverviewIconTile(painterResource(R.drawable.ic_nav_hall_duties))
                ComingUpTile.Gardening -> OverviewIconTile(painterResource(R.drawable.ic_overview_gardening))
                ComingUpTile.Visit -> OverviewIconTile(painterResource(R.drawable.ic_nav_shepherding))
            }
        },
        modifier = item.testTag?.let { Modifier.testTag(it) } ?: Modifier,
        action = if (details != null) OverviewRowAction.Expand(expanded) { expanded = !expanded } else open,
        below = if (ownParts.isEmpty() && conducted == null && !(expanded && details != null)) {
            null
        } else {
            {
                if (expanded) details?.invoke()
                ownParts.forEach { part ->
                    // Two parts in one talk: each says which it is.
                    if (ownParts.size > 1) Text(part.roleLabel, style = MaterialTheme.typography.titleSmall)
                    OwnPartMore(part, actions)
                }
                conducted?.let { OccurrenceNoticeSection(it, actions.notices) }
            }
        },
    )
}

private val ComingUpItem.testTag: String?
    get() = when (this) {
        is ComingUpItem.Part -> null
        is ComingUpItem.Talk -> NEXT_PUBLIC_TALK_TAG
        is ComingUpItem.MidweekMeeting -> NEXT_MIDWEEK_MEETING_TAG
        is ComingUpItem.ServiceMeeting -> OVERVIEW_FIELD_SERVICE_MEETING_TAG
        is ComingUpItem.WitnessingShift -> OVERVIEW_WITNESSING_SHIFT_TAG
        is ComingUpItem.GroupVisit -> OVERVIEW_GROUP_VISIT_TAG
        is ComingUpItem.Event -> OVERVIEW_SPECIAL_EVENT_TAG
        is ComingUpItem.ShepherdingVisit -> OVERVIEW_SHEPHERDING_VISIT_TAG
        is ComingUpItem.HallDutyWeek -> OWN_HALL_DUTY_TAG
    }

/** Where a row leads on the schedule; null when it is not on it, or this phone has none. */
private fun comingUpOpener(item: ComingUpItem, actions: ComingUpActions): OverviewRowAction.Open? = when (item) {
    is ComingUpItem.Part -> actions.openPart(item.occurrence)?.let {
        OverviewRowAction.Open(SHOW_ASSIGNMENT_IN_SCHEDULE_LABEL, it)
    }
    is ComingUpItem.Talk -> openTalk(item, actions)?.let {
        OverviewRowAction.Open(
            if (item.ownParts.isEmpty()) OPEN_WEEK_SCHEDULE_LABEL else SHOW_ASSIGNMENT_IN_SCHEDULE_LABEL,
            it,
        )
    }
    is ComingUpItem.MidweekMeeting -> actions.onOpenSchedule?.let { open ->
        OverviewRowAction.Open(OPEN_WEEK_SCHEDULE_LABEL) {
            open(item.meeting.date, midweekMeetingFocus(item.meeting.week))
        }
    }
    else -> null
}

/** Opens the schedule at the talk, or at the person's own part in it. */
private fun openTalk(item: ComingUpItem.Talk, actions: ComingUpActions): (() -> Unit)? =
    actions.onOpenSchedule?.let { open ->
        { open(item.date, item.ownParts.firstOrNull()?.stableId ?: publicTalkFocus(item.talk)) }
    }

/**
 * What a row shows when it is opened: only what the row itself does not say. Null for a row that
 * opens the schedule, or has no more to say.
 */
private fun comingUpDetails(item: ComingUpItem, actions: ComingUpActions): (@Composable () -> Unit)? = when (item) {
    is ComingUpItem.Talk -> if (item.talk.hasHospitality()) {
        {
            Text(publicTalkTitle(item.talk), style = MaterialTheme.typography.titleSmall)
            Text(publicTalkSpeaker(item.talk), style = MaterialTheme.typography.bodyMedium)
            PublicTalkHospitalitySection(
                talk = item.talk,
                saving = actions.hospitalitySaving,
                onSet = actions.onHospitality?.let { set -> { offer: Boolean -> set(item.talk, offer) } },
            )
            openTalk(item, actions)?.let { OverviewRowButton(label = SEE_SCHEDULE_LABEL, onClick = it) }
        }
    } else {
        null
    }
    is ComingUpItem.ServiceMeeting -> {
        { OwnFieldServiceMeetingDetails(item.meeting) }
    }
    is ComingUpItem.WitnessingShift -> {
        val address = item.shift.locationAddress?.trim()?.takeIf(String::isNotEmpty)
        val openPage = actions.onOpenPublicWitnessing
        if (address == null && openPage == null) {
            null
        } else {
            {
                address?.let { Text(it, style = MaterialTheme.typography.bodyMedium) }
                openPage?.let { OverviewRowButton(label = SEE_ALL_SHIFTS_LABEL, onClick = it) }
            }
        }
    }
    is ComingUpItem.GroupVisit -> if (item.visit.reminders.isNotEmpty()) {
        {
            // With the year, which the row leaves out.
            OpenedRowDates(formatGroupVisitDateRange(item.visit.startDate, item.visit.endDate))
            item.visit.reminders.forEach {
                Text(groupVisitReminderLine(it), style = MaterialTheme.typography.bodyMedium)
            }
        }
    } else {
        null
    }
    is ComingUpItem.HallDutyWeek -> {
        { OpenedRowDates(hallWeekRange(item.week.weekStart)) }
    }
    else -> null
}

/** The days of what lasts several, under its opened row. */
@Composable
private fun OpenedRowDates(dates: String) {
    Text(dates, style = MaterialTheme.typography.bodyMedium, color = MaterialTheme.colorScheme.onSurfaceVariant)
}

private fun partHasMore(part: AssignmentOccurrence, actions: ComingUpActions): Boolean =
    part.status == AssignmentStatus.NEEDS_REVIEW ||
        calendarOnOverview(part, opensSchedule = actions.onOpenSchedule != null) ||
        actions.notices.concern(part)

/** What always stands under one of the person's own parts: what to do about it, and nothing to open first. */
@Composable
private fun OwnPartMore(part: AssignmentOccurrence, actions: ComingUpActions) {
    if (part.status == AssignmentStatus.NEEDS_REVIEW) {
        Text("An administrator needs to review this assignment.", style = MaterialTheme.typography.bodyMedium)
    }
    FlowRow(
        modifier = Modifier.fillMaxWidth(),
        horizontalArrangement = Arrangement.spacedBy(Dimens.spaceSm),
        verticalArrangement = Arrangement.spacedBy(Dimens.spaceXs),
    ) {
        if (calendarOnOverview(part, opensSchedule = actions.onOpenSchedule != null)) {
            val addToCalendar = rememberAddToCalendar(part)
            OverviewRowButton(label = ADD_TO_CALENDAR_LABEL, onClick = addToCalendar)
        }
        OccurrenceNoticeSection(part, actions.notices)
    }
}

internal const val ADD_TO_CALENDAR_LABEL = "Add to calendar"

/** Opens the phone's calendar with [part] in it, called what the Overview calls it. */
@Composable
internal fun rememberAddToCalendar(part: AssignmentOccurrence): () -> Unit {
    val context = LocalContext.current
    return {
        val worded = overviewOwnPart(part)
        addToCalendar(
            context = context,
            title = worded.title,
            date = worded.date,
            locationOrContext = worded.contextLabel ?: worded.roleLabel,
        )
    }
}

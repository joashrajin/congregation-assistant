package za.org.congregationassistant.ui.screens

import androidx.compose.foundation.layout.Arrangement
import androidx.compose.foundation.layout.FlowRow
import androidx.compose.foundation.layout.fillMaxWidth
import androidx.compose.foundation.layout.heightIn
import androidx.compose.material3.Button
import androidx.compose.material3.LocalContentColor
import androidx.compose.material3.LocalTextStyle
import androidx.compose.material3.MaterialTheme
import androidx.compose.material3.Text
import androidx.compose.runtime.Composable
import androidx.compose.ui.Alignment
import androidx.compose.ui.Modifier
import androidx.compose.ui.graphics.Color
import androidx.compose.ui.platform.testTag
import androidx.compose.ui.semantics.contentDescription
import androidx.compose.ui.semantics.semantics
import androidx.compose.ui.text.TextStyle
import java.time.LocalDate
import java.time.YearMonth
import za.org.congregationassistant.data.DraftKind
import za.org.congregationassistant.data.DraftTalkRole
import za.org.congregationassistant.data.PublicTalk
import za.org.congregationassistant.data.Schedule
import za.org.congregationassistant.data.ScheduleDraft
import za.org.congregationassistant.data.draftMonth
import za.org.congregationassistant.data.draftMonthOf
import za.org.congregationassistant.data.hidesNames
import za.org.congregationassistant.data.holder
import za.org.congregationassistant.ui.DRAFT_LABEL
import za.org.congregationassistant.ui.NOT_PUBLISHED_TEXT
import za.org.congregationassistant.ui.WEEKEND_MEETING
import za.org.congregationassistant.ui.components.AppCard
import za.org.congregationassistant.ui.components.InfoPanel
import za.org.congregationassistant.ui.components.InfoPanelSeverity
import za.org.congregationassistant.ui.components.StatusBadge
import za.org.congregationassistant.ui.components.StatusKind
import za.org.congregationassistant.ui.draftBarText
import za.org.congregationassistant.ui.draftBarTitle
import za.org.congregationassistant.ui.draftMonthLabel
import za.org.congregationassistant.ui.theme.Dimens

/*
 * What a month that is not published shows. Whoever plans a schedule gets the names with a Draft
 * badge, and above the month's rows what waits and Publish. Everybody else gets no name that waits:
 * an empty place says "Not published yet", and a schedule with nothing in the month says it once.
 */

internal fun scheduleDraftBarTag(kind: DraftKind, month: YearMonth) = "schedule-draft:${kind.wire}:$month"
internal fun notPublishedTag(kind: DraftKind, month: YearMonth) = "not-published:${kind.wire}:$month"

/** Said once on a midweek meeting whose programme shows and whose names all wait. */
internal const val MEETING_NAMES_NOT_PUBLISHED_TEXT = "Names not published yet"

/** Said on a support team of which only some are published: WordPress sends no row for the others. */
internal const val TEAM_REST_NOT_PUBLISHED_TEXT = "The rest is not published yet"

/** A plan that this phone may read but not change is published on WordPress. */
internal const val PUBLISH_IN_WORDPRESS_TEXT = "Publish it in WordPress."

/** Heading above the unified draft bars hoisted to the top of the Schedule. */
internal const val DRAFTS_TO_PUBLISH_HEADING = "Drafts to publish"

/**
 * These sections with what their months that are not published say. [selectedWeekStart] is null while
 * every loaded week shows; a week's month is that of its Monday.
 */
internal fun ScheduleWeekSections.withDrafts(schedule: Schedule, selectedWeekStart: LocalDate?): ScheduleWeekSections {
    val weekMonth = selectedWeekStart?.let(::draftMonthOf)
    val shown = DraftKind.entries.associateWith(::monthsOf)
    fun inView(kind: DraftKind, month: YearMonth) = weekMonth == null || month == weekMonth || month in shown.getValue(kind)
    schedule.drafts?.let { drafts ->
        return copy(
            drafts = drafts.filter { draft ->
                val told = draft.waiting > 0 || (!draft.published && draft.month in shown.getValue(draft.kind))
                told && inView(draft.kind, draft.month)
            },
        )
    }
    // A congregation that does not plan a schedule here has no month of it published either, and is not
    // told every week that something is still to come.
    val inUse = DraftKind.entries.filter(schedule::plansHere)
    val nothingYet = inUse.associateWith { kind ->
        schedule.unpublishedMonths[kind].orEmpty()
            .filter { month -> inView(kind, month) && hasNothingIn(kind, month) && (weekMonth == null || meetsThisWeek(kind, schedule, selectedWeekStart)) }
            .toSet()
    }.filterValues(Set<YearMonth>::isNotEmpty)
    if (nothingYet.isEmpty()) return this
    val service = nothingYet[DraftKind.SERVICE].orEmpty()
    return copy(
        notPublished = nothingYet,
        // Rows without a name, for which the month says it once.
        serviceAssignments = serviceAssignments.filterNot { it.draftMonth in service },
    )
}

/** Whether anything of [kind] is planned in the loaded dates. */
private fun Schedule.plansHere(kind: DraftKind): Boolean = when (kind) {
    DraftKind.MIDWEEK -> weeks.any { it.parts.isNotEmpty() }
    DraftKind.SUPPORT -> weeks.any { it.supportAssignments.isNotEmpty() }
    DraftKind.SERVICE -> serviceAssignments.isNotEmpty()
    DraftKind.PUBLIC_TALKS -> publicTalks.isNotEmpty()
}

/** In a week without meetings no support team is still to come. */
private fun meetsThisWeek(kind: DraftKind, schedule: Schedule, weekStart: LocalDate): Boolean {
    if (kind != DraftKind.SUPPORT) return true
    val monday = scheduleWeekStart(weekStart)
    return schedule.weeks.none { week ->
        week.cancelled && parseScheduleDateOrNull(week.meetingDate)?.let(::scheduleWeekStart) == monday
    }
}

/** The months these sections have rows of. */
private fun ScheduleWeekSections.monthsOf(kind: DraftKind): Set<YearMonth> = when (kind) {
    DraftKind.MIDWEEK -> meetingWeeks.mapNotNull { it.draftMonth }
    // Not a team that is here only to say that its month is locked: nobody can choose names there.
    DraftKind.SUPPORT -> supportTeams
        .filterNot { it.slots.isEmpty() && isArchivedMonth(it.policy?.actionReasonCode) }
        .mapNotNull { it.week.draftMonth }
    DraftKind.SERVICE -> serviceAssignments.mapNotNull { it.draftMonth }
    DraftKind.PUBLIC_TALKS -> publicTalks.mapNotNull { it.draftMonth } +
        (weekendsAlone.map { it.date } + cancelledWeekends.map { it.weekendDate }).mapNotNull(::monthOfDay)
}.toSet()

/** Whether [month] has no row of [kind] here, or for the service schedule only rows without a name. */
private fun ScheduleWeekSections.hasNothingIn(kind: DraftKind, month: YearMonth): Boolean =
    if (kind == DraftKind.SERVICE) {
        serviceAssignments.none { it.draftMonth == month && it.holder.isNotBlank() }
    } else {
        month !in monthsOf(kind)
    }

private fun monthOfDay(date: String): YearMonth? = parseScheduleDateOrNull(date)?.let(::draftMonthOf)

/**
 * [rows], each with its month, with what a month says above the first of them. A month without a row
 * stands in its place, and at the end after the last one.
 */
internal fun withMonthLeads(
    leads: List<Pair<YearMonth, ScheduleEntry>>,
    rows: List<Pair<YearMonth?, ScheduleEntry>>,
): List<ScheduleEntry> = buildList {
    val left = leads.sortedBy { (month, _) -> month }.toMutableList()
    rows.forEach { (month, row) ->
        while (month != null && left.isNotEmpty() && left.first().first <= month) add(left.removeAt(0).second)
        add(row)
    }
    left.forEach { (_, lead) -> add(lead) }
}

/** What the months of [kind] say in these sections (used by More > Public talks). */
internal fun ScheduleWeekSections.monthLeads(kind: DraftKind): List<Pair<YearMonth, ScheduleEntry>> =
    drafts.filter { it.kind == kind }.map { it.month to ScheduleEntry.Draft(it) } +
        notPublishedLeads(kind)

/** Section-level unpublished month notices for non-planner accounts. */
internal fun ScheduleWeekSections.notPublishedLeads(kind: DraftKind): List<Pair<YearMonth, ScheduleEntry>> =
    notPublished[kind].orEmpty().map { it to ScheduleEntry.NotPublished(kind, it) }

/**
 * Active draft bars for the viewed week(s), hoisted to the top of the Schedule: waiting drafts
 * before empty unpublished months, urgent drafts first, then soonest firstDate, month, and kind.
 */
internal fun ScheduleWeekSections.hoistedDrafts(): List<ScheduleDraft> = drafts.sortedWith(
    compareBy<ScheduleDraft>(
        { it.waiting == 0 },
        { !(it.urgent && it.waiting > 0) },
        { it.firstDate ?: LocalDate.MAX },
        ScheduleDraft::month,
        ScheduleDraft::kind,
    ),
)

/** More > Public talks: [talks] with what their months say; [today] leaves out months that are over. */
internal fun publicTalkEntries(schedule: Schedule, talks: List<PublicTalk>, today: LocalDate): List<ScheduleEntry> {
    val sections = ScheduleWeekSections(
        meetingWeeks = emptyList(),
        supportTeams = emptyList(),
        publicTalks = talks,
        serviceAssignments = emptyList(),
        // The weekend of a visit has a card, so its month is not one without anything.
        weekends = schedule.weekends.filter { it.circuitVisit != null },
    ).withDrafts(schedule, selectedWeekStart = null)
    return withMonthLeads(
        leads = sections.monthLeads(DraftKind.PUBLIC_TALKS).filter { (month, _) -> month >= draftMonthOf(today) },
        rows = talks.map { it.draftMonth to ScheduleEntry.Talk(it) },
    )
}

/** The names of a talk's place, or what an empty one says. */
internal fun PublicTalk.placeText(role: DraftTalkRole, name: String?): String =
    name?.takeIf(String::isNotBlank) ?: if (role in notPublished) NOT_PUBLISHED_TEXT else assignedDisplayName(null)

/** Whether nothing of the talk itself is published: its speaker, number and title are not sent. */
internal val PublicTalk.talkNotPublished: Boolean
    get() = DraftTalkRole.SPEAKER in notPublished && title.isBlank() && talkNumber == null && speakerName.isBlank()

/** Whether a weekend that has no talk here is to say that it is not published, and not that there is none. */
internal fun Schedule.hidesTalkOn(date: String): Boolean =
    publicTalks.isNotEmpty() && hidesNames(DraftKind.PUBLIC_TALKS, monthOfDay(date)) &&
        weekends.none { it.date == date && it.circuitVisit != null } &&
        weeks.none { it.weekendDate == date && it.cancels(WEEKEND_MEETING) }

/** The badge beside a name that waits to be published. */
@Composable
internal fun DraftBadge(modifier: Modifier = Modifier) {
    StatusBadge(kind = StatusKind.Neutral, label = DRAFT_LABEL, modifier = modifier)
}

/** [text], with the Draft badge beside it while the name in it waits; below it on a narrow screen or in big text. */
@Composable
internal fun DraftableText(
    text: String,
    draft: Boolean,
    style: TextStyle = LocalTextStyle.current,
    color: Color = LocalContentColor.current,
) {
    if (!draft) {
        Text(text, style = style, color = color)
        return
    }
    FlowRow(
        horizontalArrangement = Arrangement.spacedBy(Dimens.spaceSm),
        verticalArrangement = Arrangement.spacedBy(Dimens.spaceXs),
        itemVerticalAlignment = Alignment.CenterVertically,
    ) {
        Text(text, style = style, color = color)
        DraftBadge()
    }
}

/**
 * What waits in a month of one schedule, for whoever plans it, and the button that publishes it.
 * [onPublish] is null for an account whose connection may not change that schedule.
 */
@Composable
internal fun ScheduleDraftBar(
    draft: ScheduleDraft,
    today: LocalDate?,
    enabled: Boolean,
    onPublish: (() -> Unit)?,
) {
    val text = draftBarText(draft, today) ?: return
    val button = text.button
    InfoPanel(
        title = draftBarTitle(draft),
        message = if (button != null && onPublish == null) "${text.message} $PUBLISH_IN_WORDPRESS_TEXT" else text.message,
        severity = if (text.urgent) InfoPanelSeverity.Warning else InfoPanelSeverity.Info,
        modifier = Modifier.testTag(scheduleDraftBarTag(draft.kind, draft.month)),
        extraContent = if (button == null || onPublish == null) {
            null
        } else {
            {
                Button(
                    onClick = onPublish,
                    enabled = enabled,
                    modifier = Modifier
                        .fillMaxWidth()
                        .heightIn(min = Dimens.buttonHeight)
                        .semantics { text.buttonLabel?.let { contentDescription = it } },
                ) { Text(button) }
            }
        },
    )
}

/** A month of a schedule with nothing published, said once in the place of its rows. */
@Composable
internal fun NotPublishedCard(kind: DraftKind, month: YearMonth) {
    AppCard(
        modifier = Modifier
            .testTag(notPublishedTag(kind, month))
            .semantics(mergeDescendants = true) {},
        verticalArrangement = Arrangement.spacedBy(Dimens.spaceXs),
    ) {
        Text(NOT_PUBLISHED_TEXT, style = MaterialTheme.typography.titleMedium)
        Text(notPublishedMonthText(kind, month), style = MaterialTheme.typography.bodyMedium)
    }
}

internal fun notPublishedMonthText(kind: DraftKind, month: YearMonth): String {
    val what = if (kind == DraftKind.PUBLIC_TALKS) "The public talks" else "The names"
    return "$what for ${draftMonthLabel(month)} will show here once they are published."
}

package za.org.congregationassistant.ui.screens

import androidx.compose.foundation.gestures.detectHorizontalDragGestures
import androidx.compose.foundation.layout.Box
import androidx.compose.foundation.layout.Column
import androidx.compose.foundation.layout.Row
import androidx.compose.foundation.layout.fillMaxWidth
import androidx.compose.foundation.layout.heightIn
import androidx.compose.foundation.layout.padding
import androidx.compose.foundation.layout.size
import androidx.compose.material3.DropdownMenu
import androidx.compose.material3.DropdownMenuItem
import androidx.compose.material3.Icon
import androidx.compose.material3.IconButton
import androidx.compose.material3.Surface
import androidx.compose.runtime.State
import androidx.compose.runtime.getValue
import androidx.compose.runtime.mutableStateOf
import androidx.compose.runtime.remember
import androidx.compose.runtime.setValue
import androidx.compose.ui.Alignment
import androidx.compose.ui.input.pointer.pointerInput
import androidx.compose.ui.unit.dp
import androidx.compose.ui.text.style.TextAlign
import za.org.congregationassistant.data.WeekendMeeting
import za.org.congregationassistant.ui.WEEKEND_MEETING
import za.org.congregationassistant.ui.theme.AppIcons
import androidx.compose.material3.MaterialTheme
import androidx.compose.material3.Text
import androidx.compose.material3.TextButton
import androidx.compose.runtime.Composable
import androidx.compose.ui.Modifier
import androidx.compose.ui.semantics.LiveRegionMode
import androidx.compose.ui.semantics.contentDescription
import androidx.compose.ui.semantics.liveRegion
import androidx.compose.ui.semantics.semantics
import java.time.DayOfWeek
import java.time.Duration
import java.time.Instant
import java.time.LocalDate
import java.time.YearMonth
import java.time.ZoneId
import java.time.format.DateTimeFormatter
import java.time.format.DateTimeParseException
import java.util.Locale
import za.org.congregationassistant.data.DraftKind
import za.org.congregationassistant.data.MeetingWeek
import za.org.congregationassistant.data.PublicSpecialEvent
import za.org.congregationassistant.data.PublicTalk
import za.org.congregationassistant.data.Schedule
import za.org.congregationassistant.data.ScheduleDraft
import za.org.congregationassistant.data.ServiceAssignment
import za.org.congregationassistant.ui.theme.Dimens

internal data class ScheduleWeekBounds(
    val first: LocalDate,
    val last: LocalDate,
)

internal data class ScheduleWeekSections(
    val meetingWeeks: List<MeetingWeek>,
    /** The weeks' support teams: one card each, for both of the week's meetings. */
    val supportTeams: List<SupportTeam>,
    val publicTalks: List<PublicTalk>,
    val serviceAssignments: List<ServiceAssignment>,
    val specialEvents: List<PublicSpecialEvent> = emptyList(),
    /** The circuit overseer's visits, and who conducts the Watchtower study. */
    val weekends: List<WeekendMeeting> = emptyList(),
    /** What the months of these rows say to whoever plans them ([withDrafts]). */
    val drafts: List<ScheduleDraft> = emptyList(),
    /** The months of each schedule that say once that nothing of them is published, instead of their rows. */
    val notPublished: Map<DraftKind, Set<YearMonth>> = emptyMap(),
) {
    /** The weekends without a talk that is held on their date, which have a card of their own. */
    val weekendsAlone: List<WeekendMeeting>
        get() = weekends.filter { (it.circuitVisit != null || it.shownConductor() != null) && it.heldTalk(publicTalks) == null }

    /** The weeks without a weekend meeting, but for one whose talk shows, which says it itself. */
    val cancelledWeekends: List<MeetingWeek>
        get() = meetingWeeks.filter { week ->
            week.cancels(WEEKEND_MEETING) && publicTalks.none { it.date == week.weekendDate && it.status != "cancelled" }
        }

    /**
     * No meetings, talks or service this week. A special event's banner does not count: a week
     * with only a banner still says it has no schedule items, so it never looks as if the event
     * replaced meetings that were simply not loaded.
     */
    val isEmpty: Boolean
        get() = meetingWeeks.isEmpty() &&
            supportTeams.isEmpty() &&
            publicTalks.isEmpty() &&
            weekendsAlone.isEmpty() &&
            serviceAssignments.isEmpty() &&
            notPublished.isEmpty()
}

internal fun parseScheduleDateOrNull(value: String): LocalDate? = try {
    LocalDate.parse(value)
} catch (_: DateTimeParseException) {
    null
}

private val WEEK_SWIPE_DISTANCE = 72.dp

/**
 * A left swipe shows the next week and a right swipe the previous one. The
 * ‹ › buttons do the same for TalkBack and switch access. Vertical scrolling
 * is unaffected: only a mostly horizontal drag past the touch slop counts.
 */
internal fun Modifier.weekSwipe(
    onPrevious: State<() -> Unit>,
    onNext: State<() -> Unit>,
): Modifier = pointerInput(Unit) {
    val distance = WEEK_SWIPE_DISTANCE.toPx()
    var dragged = 0f
    detectHorizontalDragGestures(
        onDragStart = { dragged = 0f },
        onDragEnd = {
            when {
                dragged <= -distance -> onNext.value()
                dragged >= distance -> onPrevious.value()
            }
        },
        onDragCancel = { dragged = 0f },
    ) { change, amount ->
        change.consume()
        dragged += amount
    }
}

internal fun scheduleWeekStart(date: LocalDate): LocalDate =
    date.minusDays((date.dayOfWeek.value - DayOfWeek.MONDAY.value).toLong())

internal fun scheduleSiteDate(
    siteTimezone: String?,
    now: Instant,
    fallbackZone: ZoneId,
): LocalDate = now.atZone(scheduleSiteZone(siteTimezone, fallbackZone)).toLocalDate()

internal fun scheduleDayRolloverDelayMillis(
    siteTimezone: String?,
    now: Instant,
    fallbackZone: ZoneId,
): Long {
    val zone = scheduleSiteZone(siteTimezone, fallbackZone)
    val nextDay = now.atZone(zone).toLocalDate().plusDays(1).atStartOfDay(zone).toInstant()
    return Duration.between(now, nextDay).toMillis().coerceAtLeast(1_000L)
}

internal suspend fun awaitScheduleSiteDayRollover(
    siteTimezone: String?,
    fallbackZone: ZoneId,
    now: () -> Instant,
    wait: suspend (Long) -> Unit,
): LocalDate {
    val beforeBoundary = now()
    wait(
        scheduleDayRolloverDelayMillis(
            siteTimezone = siteTimezone,
            now = beforeBoundary,
            fallbackZone = fallbackZone,
        ),
    )
    return scheduleSiteDate(
        siteTimezone = siteTimezone,
        now = now(),
        fallbackZone = fallbackZone,
    )
}

internal suspend fun performScheduleSiteDayRollover(
    siteTimezone: String?,
    fallbackZone: ZoneId,
    now: () -> Instant,
    wait: suspend (Long) -> Unit,
    onDateChanged: (LocalDate) -> Unit,
    refresh: () -> Unit,
) {
    onDateChanged(
        awaitScheduleSiteDayRollover(
            siteTimezone = siteTimezone,
            fallbackZone = fallbackZone,
            now = now,
            wait = wait,
        ),
    )
    refresh()
}

internal fun reconcileScheduleSiteDateOnResume(
    currentSiteToday: String?,
    siteTimezone: String?,
    now: Instant,
    fallbackZone: ZoneId,
    onDateChanged: (LocalDate) -> Unit,
    refresh: () -> Unit,
    alreadyRefreshedFor: LocalDate? = null,
): Boolean {
    val currentDate = currentSiteToday?.let(::parseScheduleDateOrNull)
    val clockDate = scheduleSiteDate(siteTimezone, now, fallbackZone)
    if (currentDate != null && clockDate <= currentDate) return false
    onDateChanged(clockDate)
    // A server "today" that lags this phone's clock (a wrong phone clock, an
    // older plugin without one) must not reload again after every reload.
    if (clockDate == alreadyRefreshedFor) return false
    refresh()
    return true
}

private fun scheduleSiteZone(siteTimezone: String?, fallbackZone: ZoneId): ZoneId =
    siteTimezone
        ?.let { runCatching { ZoneId.of(it) }.getOrNull() }
        ?: fallbackZone

internal fun scheduleWeekBounds(schedule: Schedule?): ScheduleWeekBounds? {
    if (schedule == null) return null
    val rangeFirst =
        parseScheduleDateOrNull(schedule.from)?.let(::scheduleWeekStart) ?: return null
    val rangeLast =
        parseScheduleDateOrNull(schedule.to)?.let(::scheduleWeekStart) ?: return null
    if (rangeFirst > rangeLast) return null
    val occurrenceWeeks = buildList {
        schedule.weeks.forEach { week ->
            parseScheduleDateOrNull(week.meetingDate)?.let { add(scheduleWeekStart(it)) }
            parseScheduleDateOrNull(week.weekendDate)?.let { add(scheduleWeekStart(it)) }
        }
        schedule.publicTalks.forEach { talk ->
            parseScheduleDateOrNull(talk.date)?.let { add(scheduleWeekStart(it)) }
        }
        schedule.weekends.forEach { weekend ->
            parseScheduleDateOrNull(weekend.date)?.let { add(scheduleWeekStart(it)) }
        }
        schedule.serviceAssignments.forEach { assignment ->
            parseScheduleDateOrNull(assignment.date)?.let { add(scheduleWeekStart(it)) }
        }
        // Special events are left out: WordPress sends every event that overlaps the loaded
        // dates, however long, and the weeks past those dates have no meetings loaded.
    }
    var occurrenceFirst: LocalDate? = null
    var occurrenceLast: LocalDate? = null
    occurrenceWeeks.forEach { date ->
        if (occurrenceFirst == null || date < requireNotNull(occurrenceFirst)) {
            occurrenceFirst = date
        }
        if (occurrenceLast == null || date > requireNotNull(occurrenceLast)) {
            occurrenceLast = date
        }
    }
    return ScheduleWeekBounds(
        first = if (occurrenceFirst != null && occurrenceFirst < rangeFirst) {
            occurrenceFirst
        } else {
            rangeFirst
        },
        last = if (occurrenceLast != null && occurrenceLast > rangeLast) {
            occurrenceLast
        } else {
            rangeLast
        },
    )
}

internal fun currentScheduleWeekStart(
    schedule: Schedule?,
    deviceToday: LocalDate,
    siteToday: String? = schedule?.siteToday,
): LocalDate = scheduleWeekStart(
    siteToday
        ?.let(::parseScheduleDateOrNull)
        ?: deviceToday,
)

internal fun normalizedScheduleWeekSelection(
    storedWeek: String,
    followCurrentWeek: Boolean,
    currentWeek: LocalDate,
    bounds: ScheduleWeekBounds?,
): LocalDate {
    val requested = if (followCurrentWeek) {
        currentWeek
    } else {
        parseScheduleDateOrNull(storedWeek) ?: currentWeek
    }
    if (bounds == null) return scheduleWeekStart(requested)
    return when {
        requested < bounds.first -> bounds.first
        requested > bounds.last -> bounds.last
        else -> scheduleWeekStart(requested)
    }
}

internal fun scheduleWeekRangeLabel(weekStart: LocalDate): String {
    val start = scheduleWeekStart(weekStart)
    val end = start.plusDays(6)
    val dayAndMonth = DateTimeFormatter.ofPattern("d MMMM", Locale.ENGLISH)
    val dayOnly = DateTimeFormatter.ofPattern("d", Locale.ENGLISH)
    return when {
        start.year != end.year ->
            "${start.format(dayAndMonth)} ${start.year} – " +
                "${end.format(dayAndMonth)} ${end.year}"
        start.month != end.month ->
            "${start.format(dayAndMonth)} – ${end.format(dayAndMonth)} ${end.year}"
        else ->
            "${start.format(dayOnly)}–${end.format(dayAndMonth)} ${end.year}"
    }
}

internal fun scheduleSectionsForWeek(
    schedule: Schedule,
    selectedWeekStart: LocalDate?,
    /** Whether this phone may change support roles now (edit mode on): editors see the empty ones too. */
    canChangeSupport: Boolean = false,
): ScheduleWeekSections {
    // The same people serve at both of a week's meetings, so each week has one support team. It
    // shows when someone holds a role, when an editor has roles to fill, or when the week's
    // support message can be copied.
    val supportTeams = schedule.weeks.mapNotNull { supportTeamFor(it, schedule.supportRoles, canChangeSupport) }
    if (selectedWeekStart == null) {
        return ScheduleWeekSections(
            meetingWeeks = schedule.weeks,
            supportTeams = supportTeams,
            publicTalks = schedule.publicTalks,
            serviceAssignments = schedule.serviceAssignments,
            specialEvents = schedule.specialEvents,
            weekends = schedule.weekends,
        ).withDrafts(schedule, selectedWeekStart = null)
    }

    val start = scheduleWeekStart(selectedWeekStart)
    val end = start.plusDays(6)
    fun occursThisWeek(value: String): Boolean {
        val date = parseScheduleDateOrNull(value) ?: return false
        return date >= start && date <= end
    }
    fun overlapsThisWeek(event: PublicSpecialEvent): Boolean {
        val eventStart = parseScheduleDateOrNull(event.startDate) ?: return false
        val eventEnd = parseScheduleDateOrNull(event.endDate) ?: return false
        return !eventEnd.isBefore(start) && !eventStart.isAfter(end)
    }

    return ScheduleWeekSections(
        meetingWeeks = schedule.weeks.filter { occursThisWeek(it.meetingDate) },
        // Either meeting brings the team, which serves at both.
        supportTeams = supportTeams.filter { occursThisWeek(it.week.meetingDate) || occursThisWeek(it.week.weekendDate) },
        publicTalks = schedule.publicTalks.filter { occursThisWeek(it.date) },
        serviceAssignments = schedule.serviceAssignments.filter { occursThisWeek(it.date) },
        specialEvents = schedule.specialEvents.filter(::overlapsThisWeek),
        weekends = schedule.weekends.filter { occursThisWeek(it.date) },
    ).withDrafts(schedule, selectedWeekStart = start)
}

@Composable
internal fun ScheduleWeekFilterCard(
    selectedWeekStart: LocalDate,
    currentWeekStart: LocalDate,
    showAllWeeks: Boolean,
    bounds: ScheduleWeekBounds?,
    onSelectedWeekChange: (LocalDate) -> Unit,
    onShowCurrentWeek: () -> Unit,
    /** Null on a page that has no all-dates view. */
    onShowAllWeeks: (() -> Unit)?,
) {
    val selectedStart = scheduleWeekStart(selectedWeekStart)
    val currentStart = scheduleWeekStart(currentWeekStart)
    val rangeLabel = scheduleWeekRangeLabel(selectedStart)
    val currentRangeLabel = scheduleWeekRangeLabel(currentStart)
    var menuOpen by remember { mutableStateOf(false) }
    // One slim row: ‹ 5–11 October 2026 › and a menu, instead of a card with four buttons.
    Surface(
        modifier = Modifier.fillMaxWidth(),
        shape = MaterialTheme.shapes.large,
        color = MaterialTheme.colorScheme.secondaryContainer,
        contentColor = MaterialTheme.colorScheme.onSecondaryContainer,
    ) {
        Row(
            modifier = Modifier.fillMaxWidth().padding(horizontal = Dimens.spaceXs),
            verticalAlignment = Alignment.CenterVertically,
        ) {
            if (showAllWeeks) {
                Text(
                    "All loaded dates",
                    style = MaterialTheme.typography.titleMedium,
                    modifier = Modifier
                        .weight(1f)
                        .padding(horizontal = Dimens.spaceMd, vertical = Dimens.spaceMd)
                        .semantics { liveRegion = LiveRegionMode.Polite },
                )
                TextButton(
                    onClick = onShowCurrentWeek,
                    modifier = Modifier
                        .heightIn(min = Dimens.minTouchTarget)
                        .semantics { contentDescription = "Show this week: $currentRangeLabel" },
                ) {
                    Text("This week")
                }
            } else {
                IconButton(
                    onClick = { onSelectedWeekChange(selectedStart.minusWeeks(1)) },
                    enabled = bounds?.let { selectedStart > it.first } == true,
                    modifier = Modifier
                        .size(Dimens.buttonHeight)
                        .semantics {
                            contentDescription =
                                "Previous week, ${scheduleWeekRangeLabel(selectedStart.minusWeeks(1))}"
                        },
                ) {
                    Icon(imageVector = AppIcons.ChevronLeft, contentDescription = null)
                }
                Column(
                    modifier = Modifier
                        .weight(1f)
                        .padding(vertical = Dimens.spaceSm)
                        .semantics(mergeDescendants = true) { liveRegion = LiveRegionMode.Polite },
                    horizontalAlignment = Alignment.CenterHorizontally,
                ) {
                    Text(
                        rangeLabel,
                        style = MaterialTheme.typography.titleMedium,
                        textAlign = TextAlign.Center,
                    )
                    Text(
                        if (selectedStart == currentStart) "This week" else "Not this week",
                        style = MaterialTheme.typography.bodyMedium,
                        textAlign = TextAlign.Center,
                    )
                }
                IconButton(
                    onClick = { onSelectedWeekChange(selectedStart.plusWeeks(1)) },
                    enabled = bounds?.let { selectedStart < it.last } == true,
                    modifier = Modifier
                        .size(Dimens.buttonHeight)
                        .semantics {
                            contentDescription =
                                "Next week, ${scheduleWeekRangeLabel(selectedStart.plusWeeks(1))}"
                        },
                ) {
                    Icon(imageVector = AppIcons.ChevronRight, contentDescription = null)
                }
                if (selectedStart != currentStart || onShowAllWeeks != null) Box {
                    IconButton(
                        onClick = { menuOpen = true },
                        modifier = Modifier
                            .size(Dimens.buttonHeight)
                            .semantics { contentDescription = "More week options" },
                    ) {
                        Icon(imageVector = AppIcons.MoreHoriz, contentDescription = null)
                    }
                    DropdownMenu(expanded = menuOpen, onDismissRequest = { menuOpen = false }) {
                        if (selectedStart != currentStart) {
                            DropdownMenuItem(
                                text = { Text("Back to this week: $currentRangeLabel") },
                                onClick = {
                                    menuOpen = false
                                    onShowCurrentWeek()
                                },
                            )
                        }
                        onShowAllWeeks?.let { showAll ->
                            DropdownMenuItem(
                                text = { Text("Show all dates") },
                                onClick = {
                                    menuOpen = false
                                    showAll()
                                },
                            )
                        }
                    }
                }
            }
        }
    }
}

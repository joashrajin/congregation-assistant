package za.org.congregationassistant.ui.screens

import androidx.compose.animation.core.animateFloatAsState
import androidx.compose.animation.core.tween
import androidx.compose.foundation.BorderStroke
import androidx.compose.foundation.focusable
import androidx.compose.foundation.lazy.LazyListState
import androidx.compose.material3.MaterialTheme
import androidx.compose.runtime.Composable
import androidx.compose.runtime.LaunchedEffect
import androidx.compose.runtime.Stable
import androidx.compose.runtime.getValue
import androidx.compose.runtime.mutableStateOf
import androidx.compose.runtime.setValue
import androidx.compose.runtime.staticCompositionLocalOf
import androidx.compose.runtime.withFrameNanos
import androidx.compose.ui.Modifier
import androidx.compose.ui.focus.FocusRequester
import androidx.compose.ui.focus.focusRequester
import androidx.compose.ui.layout.LayoutCoordinates
import androidx.compose.ui.layout.onGloballyPositioned
import androidx.compose.ui.platform.testTag
import androidx.compose.ui.unit.dp
import java.time.YearMonth
import kotlin.math.roundToInt
import za.org.congregationassistant.data.DraftKind
import za.org.congregationassistant.data.MeetingWeek
import za.org.congregationassistant.data.PublicTalk
import za.org.congregationassistant.data.ScheduleDraft
import za.org.congregationassistant.data.ScheduleTerminology
import za.org.congregationassistant.data.ServiceAssignment
import za.org.congregationassistant.data.WeekendMeeting
import za.org.congregationassistant.data.draftMonth
import za.org.congregationassistant.data.draftMonthOf
import za.org.congregationassistant.ui.NOT_PUBLISHED_TEXT

/*
 * Opening the schedule at one thing on it. An Overview card names its target by the
 * Overview's own id for the assignment, which WordPress builds from the schedule row it
 * came from, so it names that row (the schedule's notices use the same ids):
 * - meeting:{assignmentId}, a midweek meeting part;
 * - support:{assignmentId}:midweek or :weekend, a support duty at one of the meetings. The
 *   week's support card shows each role once for both meetings, so both name the same row;
 * - talk:{talkId}:{role}, a public talk's speaker, chairman or Watchtower reader, or its
 *   hospitality host, who has no row and opens at the whole talk, as the opening_prayer and
 *   closing_prayer of a livestream from the branch office do (plugin 0.1.337);
 * - talk:{date}:watchtower_conductor, who conducts the Watchtower study that weekend, on the
 *   talk's card or the weekend's own;
 * - service:{id}, a service schedule duty.
 * The Overview's next meetings add a whole meeting: week:{weekId} for a midweek meeting
 * and talk:{talkId} for a public talk. Ids never contain ':' (WordPress allows only
 * letters, digits, '_' and '-').
 */

/** Shown on whatever the schedule opened at, while it is highlighted. */
internal const val SCHEDULE_HIGHLIGHT_TAG = "schedule-highlight"

/** How long the highlight stays before it fades. */
internal const val SCHEDULE_HIGHLIGHT_MILLIS = 3_000L
private const val SCHEDULE_HIGHLIGHT_FADE_MILLIS = 700

/** Frames to wait for the target's item to lay out before giving up (about a second). */
private const val SCHEDULE_FOCUS_LAYOUT_FRAMES = 60

private const val HOSPITALITY_HOST_ROLE = "hospitality_host"

/** The roles without a row of their own on a talk's card; a livestream's prayers stand in its title. */
private val WHOLE_TALK_ROLES = listOf(HOSPITALITY_HOST_ROLE, "opening_prayer", "closing_prayer")
private val PUBLIC_TALK_ROLES = setOf("speaker", "chairman", "watchtower_reader") + WHOLE_TALK_ROLES

/** The ids a whole public talk's card answers to: the talk's own and those of the roles without a row. */
internal fun publicTalkCardAnchors(talkId: String): List<String> =
    listOf("talk:$talkId") + WHOLE_TALK_ROLES.map { role -> "talk:$talkId:$role" }

/**
 * The cards above the schedule's own entries, in the order they show. In the list only the
 * notices card has a key, as before: the others are known by their place, so a list at its
 * top stays at its top when a reload adds the notices card above the week. A key on the week
 * controls would hold the list on them, with the new notices card out of sight above.
 */
internal enum class ScheduleLead {
    NOTICES,
    WEEK_FILTER,
    EDIT_MODE,
    UPDATE_NEEDED,
    UNAVAILABLE,
    EMPTY,
}

/** The notices card's key in the schedule's list; the other top cards have none. */
internal const val PUBLISHER_NOTICES_ITEM_KEY = "publisher-notices"

internal fun scheduleLeads(
    loaded: Boolean,
    hasNotices: Boolean,
    adminScope: Boolean,
    adminChangesSupported: Boolean,
    empty: Boolean,
): List<ScheduleLead> = buildList {
    if (loaded && hasNotices) add(ScheduleLead.NOTICES)
    if (loaded) add(ScheduleLead.WEEK_FILTER)
    if (loaded && adminScope) add(if (adminChangesSupported) ScheduleLead.EDIT_MODE else ScheduleLead.UPDATE_NEEDED)
    if (!loaded) {
        add(ScheduleLead.UNAVAILABLE)
    } else if (empty) {
        add(ScheduleLead.EMPTY)
    }
}

/** One item of the schedule's list below its top cards; [key] is its key in the list. */
internal sealed interface ScheduleEntry {
    val key: String

    data class Heading(override val key: String, val title: String) : ScheduleEntry

    data class SpecialEventBanner(val event: za.org.congregationassistant.data.PublicSpecialEvent) : ScheduleEntry {
        override val key: String get() = "special-event:${event.id}"
    }

    data class Midweek(val week: MeetingWeek) : ScheduleEntry {
        override val key: String get() = "week:${week.id}"
    }

    /** A week's support team, each role once for both meetings, with the week's support message. */
    data class Support(val team: SupportTeam) : ScheduleEntry {
        override val key: String get() = "support-team:${team.week.id}"
    }

    /** [weekend] is what its meeting has besides the talk, when the talk is held. */
    data class Talk(val talk: PublicTalk, val weekend: WeekendMeeting? = null) : ScheduleEntry {
        override val key: String get() = "talk:${talk.id}"
    }

    /** A weekend without a talk that is held: the circuit overseer's programme, or only who conducts. */
    data class Weekend(val weekend: WeekendMeeting, val talkPlanned: Boolean) : ScheduleEntry {
        override val key: String get() = weekendProgrammeKey(weekend)
    }

    /** A weekend meeting that an event cancels, in the place of its talk. */
    data class CancelledWeekend(val week: MeetingWeek) : ScheduleEntry {
        override val key: String get() = "weekend:${week.id}"
    }

    data class Service(val assignment: ServiceAssignment) : ScheduleEntry {
        override val key: String get() = "service:${assignment.id}"
    }

    /** What waits to be published in a month of one schedule, at the top of the Schedule, for whoever plans it. */
    data class Draft(val draft: ScheduleDraft) : ScheduleEntry {
        override val key: String get() = "draft:${draft.kind.wire}:${draft.month}"
    }

    /** A month of one schedule of which nothing is published yet, for everybody else. */
    data class NotPublished(val kind: DraftKind, val month: YearMonth) : ScheduleEntry {
        override val key: String get() = "not-published:${kind.wire}:$month"
    }
}

private fun weekendProgrammeKey(weekend: WeekendMeeting): String = "weekend-programme:${weekend.date}"

/** The schedule's sections in the order they show, each under its heading. */
internal fun scheduleEntries(
    sections: ScheduleWeekSections,
    terminology: ScheduleTerminology,
): List<ScheduleEntry> = buildList {
    val hoisted = sections.hoistedDrafts()
    if (hoisted.isNotEmpty()) {
        add(
            ScheduleEntry.Heading(
                key = "heading:drafts",
                title = if (hoisted.any { it.waiting > 0 }) DRAFTS_TO_PUBLISH_HEADING else NOT_PUBLISHED_TEXT,
            ),
        )
        hoisted.forEach { add(ScheduleEntry.Draft(it)) }
    }
    sections.specialEvents.forEach { add(ScheduleEntry.SpecialEventBanner(it)) }
    fun addSection(heading: ScheduleEntry.Heading, kind: DraftKind, rows: List<Pair<YearMonth?, ScheduleEntry>>) {
        val section = withMonthLeads(sections.notPublishedLeads(kind), rows)
        if (section.isEmpty()) return
        add(heading)
        addAll(section)
    }
    addSection(
        ScheduleEntry.Heading("heading:midweek", terminology.midweekMeetingLabel),
        DraftKind.MIDWEEK,
        sections.meetingWeeks.map { it.draftMonth to ScheduleEntry.Midweek(it) },
    )
    addSection(
        ScheduleEntry.Heading("heading:support-team", SUPPORT_TEAM_HEADING),
        DraftKind.SUPPORT,
        sections.supportTeams.map { it.week.draftMonth to ScheduleEntry.Support(it) },
    )
    val weekends = sections.cancelledWeekends.map { it.weekendDate to ScheduleEntry.CancelledWeekend(it) } +
        // Before a talk of the same day that has to be moved.
        sections.weekendsAlone.map { weekend ->
            weekend.date to ScheduleEntry.Weekend(
                weekend = weekend,
                talkPlanned = sections.publicTalks.any { it.date == weekend.date && it.status != "cancelled" },
            )
        } +
        sections.publicTalks.map { talk ->
            talk.date to ScheduleEntry.Talk(talk, sections.weekends.firstOrNull { it.heldTalk(sections.publicTalks) == talk })
        }
    addSection(
        ScheduleEntry.Heading("heading:public-talks", "${terminology.weekendMeetingLabel} — ${terminology.publicTalkLabel}"),
        DraftKind.PUBLIC_TALKS,
        weekends.sortedBy { (date, _) -> date }.map { (date, entry) -> parseScheduleDateOrNull(date)?.let(::draftMonthOf) to entry },
    )
    addSection(
        ScheduleEntry.Heading("heading:service", "Service schedule"),
        DraftKind.SERVICE,
        sections.serviceAssignments.map { it.draftMonth to ScheduleEntry.Service(it) },
    )
}

/**
 * The key of the list entry that shows [target], or null when this view of the schedule has
 * no such row: another week is showing, the part has gone, or the target is malformed.
 */
internal fun scheduleFocusEntryKey(target: String, sections: ScheduleWeekSections): String? {
    val parts = target.split(':')
    if (parts.size !in 2..3) return null
    val id = parts[1].takeIf(String::isNotBlank) ?: return null
    val qualifier = parts.getOrNull(2)
    val week: MeetingWeek? = when (parts[0]) {
        "meeting" -> sections.meetingWeeks.firstOrNull { week ->
            week.parts.any { part -> visibleMeetingSlots(part).any { it.assignment?.id == id } }
        }?.takeIf { qualifier == null }
        "week" -> sections.meetingWeeks.firstOrNull { it.id == id }?.takeIf { qualifier == null }
        // Either meeting's duty is the role's one row on its week's support card, when the role
        // serves at that meeting.
        "support" -> return sections.supportTeams.firstOrNull { team ->
            team.week.supportAssignments.any {
                it.id == id && qualifier != null && qualifier in supportRoleMeetings(it.meetingScope)
            }
        }?.let { ScheduleEntry.Support(it).key }
        "talk" -> return if (qualifier == WATCHTOWER_CONDUCTOR_ROLE) {
            sections.weekends.firstOrNull { it.date == id && it.shownConductor() != null }?.let { weekend ->
                weekend.heldTalk(sections.publicTalks)?.let { "talk:${it.id}" } ?: weekendProgrammeKey(weekend)
            }
        } else {
            sections.publicTalks.firstOrNull { it.id == id }
                ?.takeIf { qualifier == null || qualifier in PUBLIC_TALK_ROLES }
                ?.let { "talk:${it.id}" }
                // The circuit overseer's talk, or its empty chairman, while none is planned for it.
                ?: sections.weekendsAlone.firstOrNull { weekend ->
                    val visit = weekend.circuitVisit
                    visit != null && (target == "talk:${visitTalkId(visit)}" || target == visitChairmanAnchor(weekend.date))
                }?.let(::weekendProgrammeKey)
        }
        "service" -> return sections.serviceAssignments.firstOrNull { it.id == id }
            ?.takeIf { qualifier == null }
            ?.let { "service:${it.id}" }
        else -> null
    }
    return week?.let { "week:${it.id}" }
}

/**
 * Where the list stands once it has scrolled to a target, as the offset into the target's
 * item: at the item's top while the whole target fits below it (a card's date stays in
 * view), or else with the target a quarter of the way down, so what comes just before it
 * (a part's title and section) shows too. All in pixels; [topPadding] is the list's own.
 */
internal fun scheduleFocusScrollOffset(
    targetTopInItem: Int,
    targetHeight: Int,
    viewportHeight: Int,
    topPadding: Int,
): Int {
    if (topPadding + targetTopInItem + targetHeight <= viewportHeight - topPadding) return 0
    // A target too tall for that starts just below the list's own padding.
    val above = minOf(viewportHeight / 4, viewportHeight - targetHeight).coerceAtLeast(topPadding)
    return (topPadding + targetTopInItem - above).coerceAtLeast(0)
}

/**
 * What the schedule is scrolling to and what it shows highlighted. The rows and cards that
 * can be opened at read it through [LocalScheduleFocus].
 */
@Stable
internal class ScheduleFocusState {
    /** The target being scrolled to; its row or card reports where it is laid out. */
    var scrollingTo: String? by mutableStateOf(null)
        private set

    /** The target shown highlighted, for [SCHEDULE_HIGHLIGHT_MILLIS] once it is in view. */
    var highlighted: String? by mutableStateOf(null)
        private set

    /** Input focus for the highlighted target, which TalkBack and a keyboard follow. */
    val requester = FocusRequester()

    private var targetCoordinates: LayoutCoordinates? = null

    // Whether the highlighted target has had its input focus. It takes it once: a row that
    // leaves the screen and comes back mustn't take it again, which would scroll back to it.
    private var focusTaken = false

    /** The list's own bounds, which the target's position is measured against. */
    var listCoordinates: LayoutCoordinates? = null

    /** True while [scrollTo] moves the list, so its own scrolling isn't taken for the person's. */
    var placing = false
        private set

    fun placed(anchor: String, coordinates: LayoutCoordinates) {
        if (anchor == scrollingTo) targetCoordinates = coordinates
    }

    /** The one of a row's [anchors] being scrolled to, if any. */
    fun scrollingAmong(anchors: Collection<String>): String? = scrollingTo?.takeIf { it in anchors }

    /** The one of a row's [anchors] shown highlighted, if any. */
    fun highlightedAmong(anchors: Collection<String>): String? = highlighted?.takeIf { it in anchors }

    /** True once per highlight, for [anchor] to take input focus while it is highlighted. */
    fun takeFocus(anchor: String): Boolean {
        if (anchor != highlighted || focusTaken) return false
        focusTaken = true
        return true
    }

    /** Ends [target]'s highlight, or any highlight when [target] is null (another week shows). */
    fun endHighlight(target: String? = null) {
        if (target == null || highlighted == target) highlighted = null
    }

    /**
     * Scrolls [listState] to [target], whose item is at [index] with the key [entryKey], and
     * highlights it; false when it gives up because the item never lays out (the list changed
     * under it). A finger on the list refuses the scroll: [LazyListState.scrollToItem] then
     * throws a CancellationException while this coroutine is still active.
     */
    suspend fun scrollTo(listState: LazyListState, target: String, index: Int, entryKey: String): Boolean {
        scrollingTo = target
        targetCoordinates = null
        placing = true
        try {
            // A target already on screen (placed again after a reload) is measured where it is,
            // so the list moves only if it must, without a frame at the card's top first.
            if (listState.layoutInfo.visibleItemsInfo.none { it.key == entryKey }) listState.scrollToItem(index)
            repeat(SCHEDULE_FOCUS_LAYOUT_FRAMES) {
                withFrameNanos { }
                val offset = scrollOffsetFor(listState, entryKey)
                if (offset != null) {
                    // An absolute position, so it doesn't matter where the list stood before.
                    if (listState.firstVisibleItemIndex != index || listState.firstVisibleItemScrollOffset != offset) {
                        listState.scrollToItem(index, offset)
                    }
                    // Placing a shown target again (a reload, or the phone turned) keeps its highlight.
                    if (highlighted != target) {
                        focusTaken = false
                        highlighted = target
                    }
                    return true
                }
            }
            return false
        } finally {
            placing = false
            scrollingTo = null
            targetCoordinates = null
        }
    }

    /** The offset into the item that shows the target well, once the last layout has placed both. */
    private fun scrollOffsetFor(listState: LazyListState, entryKey: String): Int? {
        val target = targetCoordinates?.takeIf { it.isAttached } ?: return null
        val list = listCoordinates?.takeIf { it.isAttached } ?: return null
        val layout = listState.layoutInfo
        val item = layout.visibleItemsInfo.firstOrNull { it.key == entryKey } ?: return null
        // Item offsets count from the end of the list's top padding, which viewportStartOffset undoes.
        val itemTop = item.offset - layout.viewportStartOffset
        val bounds = list.localBoundingBoxOf(target, clipBounds = false)
        return scheduleFocusScrollOffset(
            targetTopInItem = bounds.top.roundToInt() - itemTop,
            targetHeight = bounds.height.roundToInt(),
            viewportHeight = list.size.height,
            topPadding = -layout.viewportStartOffset,
        )
    }
}

internal val LocalScheduleFocus = staticCompositionLocalOf<ScheduleFocusState?> { null }

/*
 * A row or card answers to [anchors]: one id, or a support role's for each meeting it serves
 * at, as the week's support card shows the role on one row, or a public talk's and its
 * hospitality host's (see [publicTalkCardAnchors]). Whichever of them a request names,
 * the row is placed, highlighted and focused; a request for the row's other id while it is
 * highlighted keeps the highlight and the focus on it.
 */

/** Marks a row or card that answers to [anchors], so the schedule can scroll to it and highlight it. */
internal fun Modifier.scheduleAnchor(focus: ScheduleFocusState?, anchors: Collection<String>): Modifier {
    if (focus == null || anchors.isEmpty()) return this
    // Placed as the id being scrolled to, whichever of the row's ids that is.
    val scrolling = focus.scrollingAmong(anchors)
    return then(
        if (scrolling != null) Modifier.onGloballyPositioned { focus.placed(scrolling, it) } else Modifier,
    ).then(
        if (focus.highlightedAmong(anchors) != null) Modifier.testTag(SCHEDULE_HIGHLIGHT_TAG) else Modifier,
    )
}

/** Marks [anchor]'s row or card, so the schedule can scroll to it and highlight it. */
internal fun Modifier.scheduleAnchor(focus: ScheduleFocusState?, anchor: String?): Modifier =
    scheduleAnchor(focus, listOfNotNull(anchor))

/**
 * Where input focus goes while one of [anchors] is highlighted: the row itself, or a card's
 * heading (focus on a whole card would have TalkBack read all of it).
 */
internal fun Modifier.scheduleFocusTarget(focus: ScheduleFocusState?, anchors: Collection<String>): Modifier =
    if (focus != null && focus.highlightedAmong(anchors) != null) {
        focusRequester(focus.requester).focusable()
    } else {
        this
    }

/**
 * 1 while one of [anchors] is highlighted and 0 otherwise. The highlight shows at once and
 * fades when it ends; with animations off it simply goes. When it starts, the target takes
 * input focus, which TalkBack follows, so a TalkBack user starts on it.
 */
@Composable
internal fun scheduleHighlightFraction(focus: ScheduleFocusState?, anchors: Collection<String>): Float {
    val shown = focus?.highlightedAmong(anchors)
    val fraction by animateFloatAsState(
        targetValue = if (shown != null) 1f else 0f,
        animationSpec = tween(durationMillis = if (shown != null) 0 else SCHEDULE_HIGHLIGHT_FADE_MILLIS),
        label = "schedule-highlight",
    )
    // Keyed on the highlighted id, not on whether there is one: a row highlighted again for its
    // other id takes focus for that highlight too. The row was composed with scheduleFocusTarget
    // before this runs, so the requester is attached. Only once per highlight: focus brings the
    // row into view.
    LaunchedEffect(shown) {
        if (shown != null && focus.takeFocus(shown)) {
            try {
                focus.requester.requestFocus()
            } catch (_: Throwable) {
                // Focus target may no longer be attached if the row scrolled away.
            }
        }
    }
    return fraction
}

/** 1 while [anchor] is highlighted and 0 otherwise; see the overload for several ids. */
@Composable
internal fun scheduleHighlightFraction(focus: ScheduleFocusState?, anchor: String?): Float =
    scheduleHighlightFraction(focus, listOfNotNull(anchor))

/** A highlighted row's or card's outline, fading with [fraction]; null when there is none. */
@Composable
internal fun scheduleHighlightBorder(fraction: Float): BorderStroke? =
    if (fraction > 0f) BorderStroke(3.dp, MaterialTheme.colorScheme.tertiary.copy(alpha = fraction)) else null

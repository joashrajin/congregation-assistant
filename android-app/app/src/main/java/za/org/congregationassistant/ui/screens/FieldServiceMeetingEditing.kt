package za.org.congregationassistant.ui.screens

import java.time.LocalDate
import java.util.Locale
import za.org.congregationassistant.data.Clearable
import za.org.congregationassistant.data.FieldServiceArrangement
import za.org.congregationassistant.data.FieldServiceArrangementSave
import za.org.congregationassistant.data.FieldServiceConductorCandidate
import za.org.congregationassistant.data.FieldServiceDateSave
import za.org.congregationassistant.data.FieldServiceMeeting
import za.org.congregationassistant.data.FieldServiceMeetingGroup
import za.org.congregationassistant.data.FieldServiceMeetingStatus
import za.org.congregationassistant.data.FieldServiceMeetingType
import za.org.congregationassistant.data.FieldServiceMeetingsBundle
import za.org.congregationassistant.data.FieldServiceRepeat
import za.org.congregationassistant.data.FieldServiceRotationConductor
import za.org.congregationassistant.data.FieldServiceTurnSkip
import za.org.congregationassistant.data.MONTH_WEEK_FIRST
import za.org.congregationassistant.data.MONTH_WEEK_LAST
import za.org.congregationassistant.data.MAX_GROUP_TURNS
import za.org.congregationassistant.data.MAX_ROTATION_CONDUCTORS
import za.org.congregationassistant.data.MIN_GROUP_TURNS
import za.org.congregationassistant.data.MIN_ROTATION_CONDUCTORS
import za.org.congregationassistant.data.WHOLE_CONGREGATION_GROUP
import za.org.congregationassistant.data.WHOLE_CONGREGATION_GROUP_ID
import za.org.congregationassistant.data.MAX_FIELD_SERVICE_LOCATION_CHARS
import za.org.congregationassistant.data.MAX_FIELD_SERVICE_NOTES_CHARS
import za.org.congregationassistant.data.MAX_FIELD_SERVICE_ZOOM_CHARS

/**
 * What a meeting editor holds before it becomes a save: a repeating meeting (with its
 * [weekday], and its [monthWeek] when it is monthly), one date of one, or a new one-off (with
 * its [date]).
 */
internal data class FieldServiceMeetingDraft(
    /**
     * The group; null while none is chosen. Unused while the groups of a repeating meeting take
     * turns ([groupTurnsOn]). On a date of such a meeting 0 is whoever's turn it is.
     */
    val groupId: Int?,
    /** ISO weekday (1 Monday … 7 Sunday) of a repeating meeting; null for a date. */
    val weekday: Int?,
    /** A new one-off's date; null otherwise (a date's own date never changes). */
    val date: String?,
    /** As typed; [normalizedMeetingTime] reads it. */
    val startTime: String,
    val locationLabel: String,
    /** Null: no conductor. Unused while [takesTurns]. */
    val conductorParticipantId: String?,
    val zoomUrl: String,
    val locationNotes: String,
    /** A repeating meeting whose brothers take turns ([conductorRotation]) instead of one brother. */
    val takesTurns: Boolean = false,
    /** The brothers who take turns, in order: participant ids. */
    val conductorRotation: List<String> = emptyList(),
    /** The first turn's date; null: the next meeting. */
    val rotationStartDate: String? = null,
    /**
     * Cart Witnessing has no conductor: the conductor, the rotation and the first turn above stay
     * in the draft while it is chosen (so choosing another type again shows them as they were),
     * but no save sends them.
     */
    val type: FieldServiceMeetingType = FieldServiceMeetingType.MIDWEEK,
    /** How a repeating meeting repeats; weekly for a date. */
    val repeat: FieldServiceRepeat = FieldServiceRepeat.WEEKLY,
    /**
     * The week of the month last chosen (1 first to 4 fourth, 5 last). It stays while Weekly is
     * chosen, so Monthly brings it back; [patternWeek] is what the meeting has.
     */
    val monthWeek: Int? = null,
    /**
     * "Groups take turns" is chosen for a repeating Cart Witnessing meeting, instead of one group.
     * It, the list and the first turn below stay in the draft while another type is chosen;
     * [groupTurnsOn] is what the meeting has.
     */
    val groupsTakeTurns: Boolean = false,
    /** The groups that take turns, in order. */
    val groupTurns: List<Int> = emptyList(),
    /** Their first turn; null: not chosen, which is the meeting's next date ([firstGroupTurn]). */
    val groupTurnsStartDate: String? = null,
)

/**
 * The week of the month the meeting has: [FieldServiceMeetingDraft.monthWeek] while it is
 * monthly, none while it is weekly. Every comparison and every save reads this, never
 * monthWeek itself, so a week kept while Weekly is chosen changes nothing.
 */
internal val FieldServiceMeetingDraft.patternWeek: Int?
    get() = monthWeek.takeIf { repeat == FieldServiceRepeat.MONTHLY }

internal val FieldServiceMeetingDraft.cart: Boolean
    get() = type == FieldServiceMeetingType.CART_WITNESSING

/** Whether the meeting's groups take turns: only Cart Witnessing has that. */
internal val FieldServiceMeetingDraft.groupTurnsOn: Boolean
    get() = cart && groupsTakeTurns

/** The group a save names: none (0) while the groups take turns. */
private val FieldServiceMeetingDraft.meetingGroup: Int?
    get() = if (groupTurnsOn) WHOLE_CONGREGATION_GROUP_ID else groupId

/** Whether the draft repeats as [other] does: the same day, weekly or monthly, in the same week. */
internal fun FieldServiceMeetingDraft.samePatternAs(other: FieldServiceMeetingDraft): Boolean =
    weekday == other.weekday && repeat == other.repeat && patternWeek == other.patternWeek

/** Whether a meeting that repeats as the draft says is held on [date]. */
internal fun FieldServiceMeetingDraft.occursOn(date: LocalDate): Boolean =
    weekday != null && isMeetingOccurrence(repeat, weekday, patternWeek, date)

/**
 * The draft once Repeats, Week of the month or Day was changed, from what the editor [opened]
 * with. What the form then shows as the first turn is what a save sends ([conductorKeys]; the
 * groups' first turn follows the same rules, [groupTurnKeys]):
 *
 * - A pattern that is back to the opened one gets the opened first turn back, unless a first
 *   turn that fits was chosen meanwhile. So looking at Monthly and going back to Weekly, or at
 *   another day and back, leaves the draft as it was opened, and its save sends nothing about
 *   the brothers' turns.
 * - On another pattern only a first turn the person chose, and that is a date of it, stays. The
 *   meeting's own first turn is cleared even when it happens to be a date of the new pattern
 *   too (every monthly date is a weekly one): WordPress moves the first turn to the new
 *   pattern's next meeting, so the form says "the next meeting" and never a date that is not
 *   saved.
 * - A tap that leaves the pattern as it was [before] (the option already chosen) changes
 *   nothing, so a first turn the person chose for the pattern stays.
 */
private fun FieldServiceMeetingDraft.withFirstTurnFor(
    opened: FieldServiceMeetingDraft,
    before: FieldServiceMeetingDraft,
): FieldServiceMeetingDraft {
    if (samePatternAs(before)) return this
    val firstTurn = { shown: String?, atFirst: String? ->
        val fits = shown?.let(::parseScheduleDateOrNull)?.let(::occursOn) == true
        when {
            samePatternAs(opened) -> if (fits) shown else atFirst
            fits && shown != atFirst -> shown
            else -> null
        }
    }
    return copy(
        rotationStartDate = firstTurn(rotationStartDate, opened.rotationStartDate),
        groupTurnsStartDate = firstTurn(groupTurnsStartDate, opened.groupTurnsStartDate),
    )
}

/**
 * Weekly or Monthly chosen. Monthly starts on the week the opened meeting has, else the first;
 * the week stays in the draft while Weekly is chosen, so Monthly brings the same week back.
 */
internal fun FieldServiceMeetingDraft.withRepeat(repeat: FieldServiceRepeat, opened: FieldServiceMeetingDraft): FieldServiceMeetingDraft {
    val week = if (repeat == FieldServiceRepeat.MONTHLY && monthWeek == null) opened.patternWeek ?: MONTH_WEEK_FIRST else monthWeek
    return copy(repeat = repeat, monthWeek = week).withFirstTurnFor(opened, this)
}

/** A week of the month chosen for a monthly meeting. */
internal fun FieldServiceMeetingDraft.withMonthWeek(week: Int, opened: FieldServiceMeetingDraft): FieldServiceMeetingDraft =
    copy(monthWeek = week).withFirstTurnFor(opened, this)

/** A day of the week chosen for a repeating meeting. */
internal fun FieldServiceMeetingDraft.withWeekday(day: Int, opened: FieldServiceMeetingDraft): FieldServiceMeetingDraft =
    copy(weekday = day).withFirstTurnFor(opened, this)

/**
 * "One group" or "Groups take turns" chosen for a repeating Cart Witnessing meeting. The list
 * starts with every group of [groups], in that order; one made before stays while One group is chosen.
 */
internal fun FieldServiceMeetingDraft.withGroupsTakingTurns(turns: Boolean, groups: List<FieldServiceMeetingGroup>): FieldServiceMeetingDraft =
    copy(
        groupsTakeTurns = turns,
        groupTurns = if (turns && groupTurns.isEmpty()) groups.map(FieldServiceMeetingGroup::id) else groupTurns,
    )

/**
 * The groups' first turn as the form shows it, and as a save of the list sends it: the one chosen,
 * else the meeting's first date on or after [from] ([groupTurnsFrom]). When the [opened] meeting
 * had turns whose first turn is later than its next date, it was chosen to be so: a changed day,
 * repeat or week starts them no earlier than that, as WordPress does. Null while the day is not
 * chosen.
 */
internal fun FieldServiceMeetingDraft.firstGroupTurn(opened: FieldServiceMeetingDraft?, from: LocalDate): LocalDate? {
    groupTurnsStartDate?.let(::parseScheduleDateOrNull)?.let { return it }
    val ahead = opened?.takeIf { it.groupTurnsOn }?.let { stored ->
        val due = stored.weekday?.let { nextMeetingOccurrence(stored.repeat, it, stored.patternWeek, from) }
        stored.groupTurnsStartDate?.let(::parseScheduleDateOrNull)?.takeIf { due != null && it.isAfter(due) }
    }
    return nextMeetingOccurrence(repeat, weekday ?: return null, patternWeek, ahead ?: from)
}

/**
 * The first day the groups can start to take turns: today, or tomorrow once today's meeting has
 * begun. WordPress says that of today's date of the repeating meeting [arrangementId] (null for a
 * new one); where there is none, the [startTime] in the form is compared with WordPress's time of
 * day. Today is the later of [appToday] and the bundle's own: either can be days old, and a day
 * that is over is no first turn.
 */
internal fun FieldServiceMeetingsBundle.groupTurnsFrom(arrangementId: String?, startTime: String, appToday: LocalDate): LocalDate {
    val bundleToday = parseScheduleDateOrNull(today)
    val day = if (bundleToday != null && bundleToday.isAfter(appToday)) bundleToday else appToday
    val todaysDate = meetings.firstOrNull { arrangementId != null && it.arrangementId == arrangementId && it.date == day.toString() }
    // The time of day belongs to the bundle's own day: on a later one it says nothing.
    val time = now.takeIf { day == bundleToday }
    val typed = normalizedMeetingTime(startTime)
    val begun = todaysDate?.started ?: (time != null && typed != null && typed <= time)
    return if (begun) day.plusDays(1) else day
}

internal fun FieldServiceArrangement.draft(): FieldServiceMeetingDraft = FieldServiceMeetingDraft(
    // While its groups take turns no one group is chosen: ending the turns asks for one.
    groupId = groupId.takeUnless { groupsTakeTurns },
    weekday = weekday,
    date = null,
    startTime = startTime,
    locationLabel = locationLabel,
    conductorParticipantId = conductorParticipantId.takeUnless { takesTurns },
    zoomUrl = zoomUrl.orEmpty(),
    locationNotes = locationNotes.orEmpty(),
    takesTurns = takesTurns,
    conductorRotation = conductorRotation.map(FieldServiceRotationConductor::participantId),
    rotationStartDate = rotationStartDate.takeIf { takesTurns },
    type = type,
    repeat = repeat,
    monthWeek = monthWeek.takeIf { repeat == FieldServiceRepeat.MONTHLY },
    groupsTakeTurns = groupsTakeTurns,
    groupTurns = groupTurns?.groups.orEmpty().map(FieldServiceMeetingGroup::id),
    groupTurnsStartDate = groupTurns?.startDate,
)

internal fun FieldServiceMeeting.draft(): FieldServiceMeetingDraft = FieldServiceMeetingDraft(
    // Whoever's turn it is, unless a group was chosen for this date: choosing the turn's own group
    // on purpose is then a change.
    groupId = if (groupTurn?.chosen == false) WHOLE_CONGREGATION_GROUP_ID else groupId,
    weekday = null,
    date = null,
    startTime = startTime,
    locationLabel = locationLabel,
    conductorParticipantId = conductorParticipantId,
    zoomUrl = zoomUrl.orEmpty(),
    locationNotes = locationNotes.orEmpty(),
    // Its repeating meeting's type, or a one-off's own.
    type = type,
)

/**
 * What an open editor started from: the stored meeting's [draft] and the version it was, so a
 * save carries only what the person changed from it, at that version. When a refresh brings a
 * newer version the editor moves on to it ([rebasedOnto]) and says so.
 */
internal data class MeetingEditBase(
    val draft: FieldServiceMeetingDraft,
    /** A date's stored change; null for a repeating meeting, or a repeating meeting's date with none. */
    val overrideId: String?,
    /** The repeating meeting's version, or the stored change's; null while a date has none. */
    val rowVersion: Int?,
    /** A cancelled date: changing it restores it. */
    val cancelled: Boolean,
)

internal fun FieldServiceArrangement.editBase(): MeetingEditBase =
    MeetingEditBase(draft = draft(), overrideId = null, rowVersion = rowVersion, cancelled = false)

internal fun FieldServiceMeeting.editBase(): MeetingEditBase =
    MeetingEditBase(draft = draft(), overrideId = overrideId, rowVersion = rowVersion, cancelled = cancelled)

/**
 * The groups a new or changed meeting of [type] may be for: "Whole congregation" first when
 * this account manages every group, then the groups WordPress lists. Cart Witnessing is for one
 * group, so the whole congregation is not offered for it.
 */
internal fun FieldServiceMeetingsBundle.meetingGroupChoices(
    type: FieldServiceMeetingType = FieldServiceMeetingType.MIDWEEK,
): List<FieldServiceMeetingGroup> {
    val real = groups.filterNot { it.id == WHOLE_CONGREGATION_GROUP_ID }
    return when {
        type == FieldServiceMeetingType.CART_WITNESSING -> real
        canManageAllGroups -> listOf(WHOLE_CONGREGATION_GROUP) + real
        else -> groups
    }
}

/**
 * Whether this account may choose "Groups take turns": one that manages every group, with a
 * plugin that knows it.
 */
internal val FieldServiceMeetingsBundle.offersGroupTurns: Boolean
    get() = canManageAllGroups && groupTurnsSupported

/**
 * The groups one date of a meeting whose groups take turns may be for: whoever's turn it is
 * first (group 0), then each group WordPress lists.
 */
internal fun FieldServiceMeetingsBundle.groupTurnDateChoices(meeting: FieldServiceMeeting): List<FieldServiceMeetingGroup> =
    listOf(FieldServiceMeetingGroup(WHOLE_CONGREGATION_GROUP_ID, whoeversTurnLabel(meeting.groupTurn?.turnGroupName ?: meeting.groupName))) +
        meetingGroupChoices(FieldServiceMeetingType.CART_WITNESSING)

/**
 * Whether this account may change a meeting: one for the whole congregation, or one whose
 * groups take turns, only with canManageAllGroups; others listed are its own groups'. The rest
 * are shown read-only.
 */
internal fun FieldServiceMeetingsBundle.canManageMeetingsOf(arrangement: FieldServiceArrangement): Boolean =
    canManageAllGroups || (arrangement.groupId != WHOLE_CONGREGATION_GROUP_ID && !arrangement.groupsTakeTurns)

/** The same for one date. A date of groups that take turns names the group that goes, and is still not that group's to change. */
internal fun FieldServiceMeetingsBundle.canManageMeetingsOf(meeting: FieldServiceMeeting): Boolean =
    canManageAllGroups || (meeting.groupId != WHOLE_CONGREGATION_GROUP_ID && meeting.groupTurn == null)

/** A new repeating meeting or one-off (Midweek, weekly): the group is chosen already when there is only one. */
internal fun newFieldServiceMeetingDraft(groups: List<FieldServiceMeetingGroup>): FieldServiceMeetingDraft =
    FieldServiceMeetingDraft(
        groupId = groups.singleOrNull()?.id,
        weekday = null,
        date = null,
        startTime = "",
        locationLabel = "",
        conductorParticipantId = null,
        zoomUrl = "",
        locationNotes = "",
    )

private val MEETING_TIME_INPUT = Regex("""(\d{1,2})\s*[:.hH]?\s*(\d{2})""")

/**
 * A time of day as WordPress stores it ("08:30"), from what was typed: "8:30", "08:30",
 * "8.30", "8h30", "830" or "0830". Null when it isn't a time of day.
 */
internal fun normalizedMeetingTime(text: String): String? {
    val match = MEETING_TIME_INPUT.matchEntire(text.trim()) ?: return null
    val hour = match.groupValues[1].toInt()
    val minute = match.groupValues[2].toInt()
    if (hour !in 0..23 || minute !in 0..59) return null
    return "%02d:%02d".format(Locale.ROOT, hour, minute)
}

internal const val CHOOSE_GROUP_MESSAGE = "Choose the group."
internal const val CHOOSE_WEEKDAY_MESSAGE = "Choose the day of the week."
internal const val CHOOSE_DATE_MESSAGE = "Choose the date."
internal const val MEETING_TIME_MESSAGE = "Choose the start time."
internal const val MEETING_PLACE_MESSAGE = "Enter where the meeting is."
internal const val ROTATION_TOO_FEW_MESSAGE = "Choose at least $MIN_ROTATION_CONDUCTORS brothers to take turns."
internal const val ROTATION_TOO_MANY_MESSAGE = "Up to $MAX_ROTATION_CONDUCTORS brothers can take turns."

private fun String.characters(): Int = codePointCount(0, length)

/**
 * The first problem with the draft, or null. [repeating]: a repeating meeting; [oneOff]: a new
 * one-off; [groupTurnDate]: a date of a meeting whose groups take turns. The list of the groups
 * and their first turn are checked only when a save sends them ([arrangementSave]).
 */
internal fun FieldServiceMeetingDraft.problem(
    repeating: Boolean = false,
    oneOff: Boolean = false,
    groupTurnDate: Boolean = false,
): String? {
    val place = locationLabel.trim()
    return when {
        meetingGroup == null -> CHOOSE_GROUP_MESSAGE
        // Cart Witnessing is for one group: WordPress refuses the whole congregation. Group 0 is
        // the groups that take turns, or on one of their dates whoever's turn it is.
        cart && meetingGroup == WHOLE_CONGREGATION_GROUP_ID && !groupTurnsOn && !groupTurnDate -> CART_WITNESSING_GROUP_MESSAGE
        repeating && repeat == FieldServiceRepeat.MONTHLY && monthWeek !in MONTH_WEEK_FIRST..MONTH_WEEK_LAST -> CHOOSE_MONTH_WEEK_MESSAGE
        repeating && weekday !in 1..7 -> CHOOSE_WEEKDAY_MESSAGE
        oneOff && date == null -> CHOOSE_DATE_MESSAGE
        normalizedMeetingTime(startTime) == null -> MEETING_TIME_MESSAGE
        place.isEmpty() -> MEETING_PLACE_MESSAGE
        place.characters() > MAX_FIELD_SERVICE_LOCATION_CHARS ->
            "The place can be up to $MAX_FIELD_SERVICE_LOCATION_CHARS characters."
        zoomUrl.trim().characters() > MAX_FIELD_SERVICE_ZOOM_CHARS ->
            "The Zoom link can be up to $MAX_FIELD_SERVICE_ZOOM_CHARS characters."
        locationNotes.trim().characters() > MAX_FIELD_SERVICE_NOTES_CHARS ->
            "The notes can be up to $MAX_FIELD_SERVICE_NOTES_CHARS characters."
        // Cart Witnessing has no conductor: what the draft keeps of one is not sent, so not checked.
        repeating && takesTurns && !cart -> rotationProblem()
        else -> null
    }
}

private fun FieldServiceMeetingDraft.rotationProblem(): String? {
    val start = rotationStartDate?.let(::parseScheduleDateOrNull)
    return when {
        conductorRotation.distinct().size < MIN_ROTATION_CONDUCTORS -> ROTATION_TOO_FEW_MESSAGE
        conductorRotation.size > MAX_ROTATION_CONDUCTORS -> ROTATION_TOO_MANY_MESSAGE
        start != null && weekday != null && !occursOn(start) -> firstTurnProblem(repeat, weekday, patternWeek)
        else -> null
    }
}

/** What is wrong with the list of [groups] a save would send, or with its first turn [start]. */
private fun FieldServiceMeetingDraft.groupTurnsProblem(groups: List<Int>, start: String?): String? {
    val first = start?.let(::parseScheduleDateOrNull)
    return when {
        groups.size !in MIN_GROUP_TURNS..MAX_GROUP_TURNS || groups.distinct().size != groups.size -> GROUP_TURNS_LIST_PROBLEM
        first != null && weekday != null && !occursOn(first) -> firstTurnProblem(repeat, weekday, patternWeek)
        else -> null
    }
}

/** A key that can be cleared, when the draft's [now] differs from [stored]: blank clears it. */
private fun changedText(now: String, stored: String?): Clearable? {
    val text = now.trim()
    return if (text == stored.orEmpty().trim()) null else Clearable(text.ifEmpty { null })
}

private fun changedConductor(now: String?, stored: String?): Clearable? = if (now == stored) null else Clearable(now)

/** What changed from [stored], as the keys of a save; null for a key that did not change. */
private data class MeetingChanges(
    val groupId: Int?,
    val startTime: String?,
    val locationLabel: String?,
    val conductorParticipantId: Clearable?,
    val zoomUrl: Clearable?,
    val locationNotes: Clearable?,
) {
    val none: Boolean
        get() = groupId == null && startTime == null && locationLabel == null &&
            conductorParticipantId == null && zoomUrl == null && locationNotes == null
}

private fun FieldServiceMeetingDraft.changesFrom(stored: FieldServiceMeetingDraft, bothDetails: Boolean = false): MeetingChanges {
    val time = requireNotNull(normalizedMeetingTime(startTime))
    val place = locationLabel.trim()
    val detail = { now: String, before: String -> if (bothDetails) Clearable(now.trim().ifEmpty { null }) else changedText(now, before) }
    return MeetingChanges(
        groupId = meetingGroup.takeIf { it != stored.meetingGroup },
        startTime = time.takeIf { it != stored.timeAsStored() },
        locationLabel = place.takeIf { it != stored.locationLabel.trim() },
        conductorParticipantId = changedConductor(conductorParticipantId, stored.conductorParticipantId),
        zoomUrl = detail(zoomUrl, stored.zoomUrl),
        locationNotes = detail(locationNotes, stored.locationNotes),
    )
}

/** The time as typed, read as a time of day when it is one. */
private fun FieldServiceMeetingDraft.timeAsStored(): String = normalizedMeetingTime(startTime) ?: startTime.trim()

/**
 * Whether the draft says the same as [other], as a save would read both: the time as a time
 * of day, the texts without the spaces round them.
 */
internal fun FieldServiceMeetingDraft.sameAs(other: FieldServiceMeetingDraft): Boolean =
    takesTurns == other.takesTurns &&
        conductorRotation == other.conductorRotation &&
        rotationStartDate == other.rotationStartDate &&
        type == other.type &&
        repeat == other.repeat &&
        patternWeek == other.patternWeek &&
        groupsTakeTurns == other.groupsTakeTurns &&
        groupTurns == other.groupTurns &&
        groupTurnsStartDate == other.groupTurnsStartDate &&
        meetingGroup == other.meetingGroup &&
        weekday == other.weekday &&
        date == other.date &&
        timeAsStored() == other.timeAsStored() &&
        locationLabel.trim() == other.locationLabel.trim() &&
        conductorParticipantId == other.conductorParticipantId &&
        zoomUrl.trim() == other.zoomUrl.trim() &&
        locationNotes.trim() == other.locationNotes.trim()

/** [typed] when the person changed it from [opened], else what is stored [now]. */
private fun <T> keptOrNow(typed: T, opened: T, now: T, same: (T, T) -> Boolean = { a, b -> a == b }): T =
    if (same(typed, opened)) now else typed

/**
 * The draft once the meeting it edits was changed by someone else meanwhile, from [opened] to
 * [now]: what the person changed stays as typed, everything else takes the newer value. So a
 * save never sends back an old value the person did not touch. [groupTurnsFrom] is the day from
 * which nobody's turn is taken yet; without it a first turn counts as one that moved on by itself.
 */
internal fun FieldServiceMeetingDraft.rebasedOnto(
    opened: FieldServiceMeetingDraft,
    now: FieldServiceMeetingDraft,
    groupTurnsFrom: LocalDate? = null,
): FieldServiceMeetingDraft {
    val text = { a: String, b: String -> a.trim() == b.trim() }
    // The groups and their first turn belong together: the list is counted from that date. As
    // the days pass WordPress moves both on without anybody changing the meeting, so a list the
    // person made never takes such a newer date, nor a date chosen for it the newer list. A date
    // or day someone else chose is theirs. When the groups are others by now, WordPress can't tell
    // from an older list who went last: the newer list is taken.
    val otherGroups = opened.groupTurns.isNotEmpty() && opened.groupTurns.toSet() != now.groupTurns.toSet()
    val groupsTyped = !otherGroups && groupTurns != opened.groupTurns
    val turnsMovedOn = groupTurnsFrom == null || now.movedOnBy(groupTurnsFrom, opened)
    // On a changed pattern the first turn is the person's (or none), also when it is the date the meeting had.
    val firstTurnTyped = !samePatternAs(opened) || groupTurnsStartDate != opened.groupTurnsStartDate
    return FieldServiceMeetingDraft(
        groupId = keptOrNow(groupId, opened.groupId, now.groupId),
        weekday = keptOrNow(weekday, opened.weekday, now.weekday),
        date = keptOrNow(date, opened.date, now.date),
        startTime = if (timeAsStored() == opened.timeAsStored()) now.startTime else startTime,
        locationLabel = keptOrNow(locationLabel, opened.locationLabel, now.locationLabel, text),
        conductorParticipantId = keptOrNow(conductorParticipantId, opened.conductorParticipantId, now.conductorParticipantId),
        zoomUrl = keptOrNow(zoomUrl, opened.zoomUrl, now.zoomUrl, text),
        locationNotes = keptOrNow(locationNotes, opened.locationNotes, now.locationNotes, text),
        takesTurns = keptOrNow(takesTurns, opened.takesTurns, now.takesTurns),
        conductorRotation = keptOrNow(conductorRotation, opened.conductorRotation, now.conductorRotation),
        rotationStartDate = keptOrNow(rotationStartDate, opened.rotationStartDate, now.rotationStartDate),
        type = keptOrNow(type, opened.type, now.type),
        repeat = keptOrNow(repeat, opened.repeat, now.repeat),
        // The week the meeting has, not one only remembered while Weekly is chosen.
        monthWeek = if (patternWeek == opened.patternWeek) now.monthWeek else monthWeek,
        groupsTakeTurns = keptOrNow(groupsTakeTurns, opened.groupsTakeTurns, now.groupsTakeTurns),
        groupTurns = if (groupsTyped || (!otherGroups && firstTurnTyped && groupTurnsStartDate != null)) groupTurns else now.groupTurns,
        groupTurnsStartDate = if (firstTurnTyped || (groupsTyped && turnsMovedOn)) groupTurnsStartDate else now.groupTurnsStartDate,
    )
}

/** Whether the first turn is another one than when the editor [opened] only because that one is over [from] now on. */
private fun FieldServiceMeetingDraft.movedOnBy(from: LocalDate, opened: FieldServiceMeetingDraft): Boolean {
    val before = opened.groupTurnsStartDate?.let(::parseScheduleDateOrNull) ?: return false
    return samePatternAs(opened) && before.isBefore(from) &&
        groupTurnsStartDate == weekday?.let { nextMeetingOccurrence(repeat, it, patternWeek, from) }?.toString()
}

/** What a repeating meeting's save says about who conducts: one brother, or brothers who take turns. */
private data class ConductorKeys(val conductorParticipantId: Clearable?, val conductorRotation: List<String>?, val rotationStartDate: String?)

/**
 * Who conducts, from what the editor [opened] with: a rotation that changed is sent whole (with
 * the first turn shown, which WordPress otherwise sets to the next meeting); going back to one
 * brother sends him, or none, which clears the rotation. When the pattern (the day, weekly or
 * monthly, or the week of the month) changed, a first turn left unchosen is not a change:
 * WordPress moves it to the new pattern's next meeting itself and keeps the brother due next.
 * A first turn shown on a changed pattern is always sent, with the list, even when it is the
 * date the meeting had: unsent, WordPress would move it, and the form would have shown a date
 * that was not saved.
 * Cart Witnessing has no conductor: nothing is sent, whatever the draft holds, and a meeting
 * that becomes Cart Witnessing loses its conductor and its rotation on WordPress.
 */
private fun FieldServiceMeetingDraft.conductorKeys(opened: FieldServiceMeetingDraft): ConductorKeys {
    if (cart) return ConductorKeys(null, null, null)
    if (!takesTurns) {
        val conductor = if (opened.takesTurns) Clearable(conductorParticipantId) else changedConductor(conductorParticipantId, opened.conductorParticipantId)
        return ConductorKeys(conductor, null, null)
    }
    val patternChanged = !samePatternAs(opened)
    val startChanged = if (patternChanged) rotationStartDate != null else rotationStartDate != opened.rotationStartDate
    val listChanged = !opened.takesTurns || conductorRotation != opened.conductorRotation
    if (!listChanged && !startChanged) return ConductorKeys(null, null, null)
    // The first turn as shown: the date chosen, the one kept on the same pattern, or none (the next meeting).
    return ConductorKeys(null, conductorRotation, rotationStartDate)
}

/** What a repeating meeting's save says about the groups that take turns; an empty list ends the turns. */
private data class GroupTurnKeys(val groupTurns: List<Int>?, val startDate: String?)

/**
 * The groups that take turns, from what the editor [opened] with (null for a new meeting). An
 * unchanged list is not sent, so WordPress keeps what it has, also a list of one group after
 * two were combined. One that is sent always goes with its first turn as shown: the stored list
 * may have moved on since the form was opened. When only the pattern (the day, weekly or
 * monthly, or the week of the month) changed, nothing is sent: WordPress moves the first turn
 * itself and the group due next stays next. A first turn chosen on a changed pattern is always
 * sent, even when it is the date the meeting had, as in [conductorKeys]. Ending the turns sends
 * an empty list; choosing another type ends them by itself.
 */
private fun FieldServiceMeetingDraft.groupTurnKeys(opened: FieldServiceMeetingDraft?, from: LocalDate?): GroupTurnKeys {
    val hadTurns = opened?.groupTurnsOn == true
    if (!groupTurnsOn) return GroupTurnKeys(emptyList<Int>().takeIf { hadTurns && cart }, null)
    if (opened != null && hadTurns) {
        val startChanged = if (samePatternAs(opened)) groupTurnsStartDate != opened.groupTurnsStartDate else groupTurnsStartDate != null
        if (groupTurns == opened.groupTurns && !startChanged) return GroupTurnKeys(null, null)
    }
    return GroupTurnKeys(groupTurns, groupTurnsStartDate ?: from?.let { firstGroupTurn(opened, it) }?.toString())
}

/**
 * The save for a new repeating meeting ([original] null), or for what changed from what the
 * editor [opened] with: only those keys, at that version. Success with null: nothing changed.
 * [bothDetails] sends the Zoom link and the notes even when unchanged, so WordPress replaces
 * a stored pair it can no longer read. [groupTurnsFrom] is the day from which a first turn that
 * was not chosen is worked out, so the date the form shows is the one that is saved.
 *
 * A new meeting names its type only when it is not Midweek and its repeat only when it is
 * monthly, so a Midweek weekly meeting is the body older apps send and a plugin before 0.1.219
 * (which refuses keys it does not know) still saves it. A plugin that knows groups that take
 * turns knows both.
 */
internal fun FieldServiceMeetingDraft.arrangementSave(
    original: FieldServiceArrangement?,
    opened: MeetingEditBase? = original?.editBase(),
    bothDetails: Boolean = false,
    groupTurnsFrom: LocalDate? = null,
): Result<FieldServiceArrangementSave?> {
    problem(repeating = true)?.let { return Result.failure(IllegalArgumentException(it)) }
    val groups = groupTurnKeys(opened?.draft.takeIf { original != null }, groupTurnsFrom)
    groups.groupTurns?.takeIf { groupTurnsOn }
        ?.let { groupTurnsProblem(it, groups.startDate) }
        ?.let { return Result.failure(IllegalArgumentException(it)) }
    if (original == null || opened == null) {
        val turns = takesTurns && !cart
        return Result.success(
            FieldServiceArrangementSave(
                groupId = meetingGroup,
                weekday = weekday,
                startTime = normalizedMeetingTime(startTime),
                locationLabel = locationLabel.trim(),
                // A new meeting sends only the details it has.
                conductorParticipantId = conductorParticipantId?.takeUnless { takesTurns || cart }?.let(::Clearable),
                zoomUrl = zoomUrl.trim().takeIf(String::isNotEmpty)?.let(::Clearable),
                locationNotes = locationNotes.trim().takeIf(String::isNotEmpty)?.let(::Clearable),
                conductorRotation = conductorRotation.takeIf { turns },
                rotationStartDate = rotationStartDate.takeIf { turns },
                type = type.takeIf { it != FieldServiceMeetingType.MIDWEEK },
                repeat = repeat.takeIf { it == FieldServiceRepeat.MONTHLY || groupTurnsOn },
                monthWeek = patternWeek?.let { Clearable(it.toString()) },
                groupTurns = groups.groupTurns,
                groupTurnsStartDate = groups.startDate,
            ),
        )
    }
    val changes = changesFrom(opened.draft, bothDetails)
    val conductor = conductorKeys(opened.draft)
    val weekdayChanged = weekday.takeIf { it != opened.draft.weekday }
    val typeChanged = type.takeIf { it != opened.draft.type }
    val repeatChanged = repeat.takeIf { it != opened.draft.repeat }
    // Back to weekly clears the week; a monthly meeting names the week it has now.
    val weekChanged = if (patternWeek == opened.draft.patternWeek) null else Clearable(patternWeek?.toString())
    val conductorChanged = conductor.conductorParticipantId != null || conductor.conductorRotation != null
    val patternOrTypeChanged = weekdayChanged != null || typeChanged != null || repeatChanged != null || weekChanged != null
    // Without its turns the meeting needs its group, also when that is the whole congregation (0, as while they took turns).
    val turnsEnded = opened.draft.groupTurnsOn && !groupTurnsOn
    if (changes.copy(conductorParticipantId = null).none && !patternOrTypeChanged && !conductorChanged && groups.groupTurns == null) {
        return Result.success(null)
    }
    return Result.success(
        FieldServiceArrangementSave(
            id = original.id,
            rowVersion = opened.rowVersion ?: original.rowVersion,
            groupId = if (turnsEnded) groupId else changes.groupId,
            weekday = weekdayChanged,
            startTime = changes.startTime,
            locationLabel = changes.locationLabel,
            conductorParticipantId = conductor.conductorParticipantId,
            zoomUrl = changes.zoomUrl,
            locationNotes = changes.locationNotes,
            conductorRotation = conductor.conductorRotation,
            rotationStartDate = conductor.rotationStartDate,
            type = typeChanged,
            repeat = repeatChanged,
            monthWeek = weekChanged,
            groupTurns = groups.groupTurns,
            groupTurnsStartDate = groups.startDate,
        ),
    )
}

/**
 * The save that changes one date of [meeting], from what the editor [opened] with: by its
 * stored change and that version once it has one, otherwise by its repeating meeting and date.
 * Only what the person changed is sent, so WordPress fills the rest from the repeating meeting
 * as it is now. A cancelled date is restored with the changes (its conductor is checked again).
 * Only a one-off has a type of its own to change; a Cart Witnessing date never names a
 * conductor. On a date of a meeting whose groups take turns group 0 is whoever's turn it is.
 * Success with null: nothing changed.
 */
internal fun FieldServiceMeetingDraft.dateChangeSave(
    meeting: FieldServiceMeeting,
    opened: MeetingEditBase = meeting.editBase(),
    bothDetails: Boolean = false,
): Result<FieldServiceDateSave?> {
    problem(groupTurnDate = meeting.groupTurn != null)?.let { return Result.failure(IllegalArgumentException(it)) }
    val changes = changesFrom(opened.draft, bothDetails).let { if (cart) it.copy(conductorParticipantId = null) else it }
    val typeChanged = type.takeIf { meeting.oneOff && it != opened.draft.type }
    if (changes.none && typeChanged == null && !opened.cancelled) return Result.success(null)
    val address = if (opened.overrideId != null) {
        FieldServiceDateSave(overrideId = opened.overrideId, rowVersion = opened.rowVersion)
    } else {
        FieldServiceDateSave(arrangementId = meeting.arrangementId, date = meeting.date)
    }
    return Result.success(
        address.copy(
            status = FieldServiceMeetingStatus.SCHEDULED.takeIf { opened.cancelled },
            groupId = changes.groupId,
            startTime = changes.startTime,
            locationLabel = changes.locationLabel,
            conductorParticipantId = changes.conductorParticipantId,
            zoomUrl = changes.zoomUrl,
            locationNotes = changes.locationNotes,
            type = typeChanged,
        ),
    )
}

/** A new one-off meeting on the draft's date; its type is named only when it is not Midweek. */
internal fun FieldServiceMeetingDraft.oneOffSave(): Result<FieldServiceDateSave> {
    problem(oneOff = true)?.let { return Result.failure(IllegalArgumentException(it)) }
    return Result.success(
        FieldServiceDateSave(
            date = date,
            groupId = groupId,
            startTime = normalizedMeetingTime(startTime),
            locationLabel = locationLabel.trim(),
            conductorParticipantId = conductorParticipantId?.takeUnless { cart }?.let(::Clearable),
            zoomUrl = zoomUrl.trim().takeIf(String::isNotEmpty)?.let(::Clearable),
            locationNotes = locationNotes.trim().takeIf(String::isNotEmpty)?.let(::Clearable),
            type = type.takeIf { it != FieldServiceMeetingType.MIDWEEK },
        ),
    )
}

/** How a save names [meeting]: its stored change (with the version shown), or its repeating meeting's date. */
internal fun FieldServiceMeeting.dateAddress(): FieldServiceDateSave =
    if (overrideId != null) {
        FieldServiceDateSave(overrideId = overrideId, rowVersion = rowVersion)
    } else {
        FieldServiceDateSave(arrangementId = arrangementId, date = date)
    }

/** Cancel [meeting]'s date. The conductor isn't checked again for a cancellation. */
internal fun cancelDateSave(meeting: FieldServiceMeeting): FieldServiceDateSave =
    meeting.dateAddress().copy(status = FieldServiceMeetingStatus.CANCELLED)

/**
 * Restore a cancelled date whose stored change holds more than the cancellation (a one-off,
 * or a repeating meeting's date whose details were changed): it goes ahead again with those changes, and
 * its conductor is checked again. Where groups take turns it undoes a skip.
 */
internal fun restoreDateSave(meeting: FieldServiceMeeting): FieldServiceDateSave =
    FieldServiceDateSave(
        overrideId = meeting.overrideId,
        rowVersion = meeting.rowVersion,
        status = FieldServiceMeetingStatus.SCHEDULED,
        turnGroupId = meeting.groupTurn?.turnGroupId,
    )

/**
 * Skip [meeting]'s date, one of a meeting whose groups take turns: its group goes on the next
 * date instead ([movesOn]), or misses its turn.
 */
internal fun skipTurnSave(meeting: FieldServiceMeeting, movesOn: Boolean): FieldServiceDateSave =
    cancelDateSave(meeting).copy(turnMovesOn = movesOn, turnGroupId = meeting.groupTurn?.turnGroupId)

/** Hold a date that is skipped by itself: a date stored as going ahead is always held. */
internal fun holdTurnSave(meeting: FieldServiceMeeting): FieldServiceDateSave =
    meeting.dateAddress().copy(status = FieldServiceMeetingStatus.SCHEDULED, turnGroupId = meeting.groupTurn?.turnGroupId)

/** What the question before a date's turn is skipped says: its two choices, and what is said with them. */
internal data class SkipTurnQuestion(
    val title: String,
    /** Above the two choices. */
    val heading: String,
    /** The first choice, chosen when the question opens. */
    val movesOn: String,
    /** Under the first choice, when the group would still not go next time: why, and what to do about it. */
    val hint: String?,
    val misses: String,
    /** Who sees the date as cancelled. */
    val seen: String,
    val confirmLabel: String,
)

internal fun FieldServiceMeetingsBundle.skipTurnQuestion(meeting: FieldServiceMeeting): SkipTurnQuestion {
    val repeat = meeting.repeat.ofMeeting
    val turn = meeting.groupTurn
    val group = turn?.turnGroupName ?: meeting.groupName
    // The date that takes the turn when it moves on: the next one that uses a turn, held or not.
    val next = arrangements.firstOrNull { it.id == meeting.arrangementId }?.groupTurns?.dates
        ?.firstOrNull { it.date > meeting.date && it.groupTurn?.movesOn == false }
    return SkipTurnQuestion(
        title = skipTurnTitle(friendlyDate(meeting.date)),
        heading = SKIP_TURN_HEADING,
        movesOn = skipTurnMovesOnChoice(group, repeat),
        hint = when {
            next == null -> null
            next.groupTurn?.skipped != FieldServiceTurnSkip.NONE -> skipTurnNextMissesNote(friendlyDate(next.date), group)
            // Chosen for this very group, it does go then.
            next.groupTurn.chosen && next.groupId != turn?.turnGroupId ->
                skipTurnChosenNextNote(next.groupName, friendlyDate(next.date), group)
            else -> null
        },
        misses = skipTurnMissesChoice(group),
        seen = skipTurnSeenLine(meeting.groupName),
        confirmLabel = skipTurnLabel(repeat),
    )
}

/** One choice in the conductor list. */
internal data class ConductorChoice(
    val id: String,
    val name: String,
    val explanation: String?,
    val enabled: Boolean = true,
)

/**
 * Who can be chosen to conduct, the meeting's group first: each candidate, with his
 * appointment and his group when it is one of [groups]. When [awayOnDate] is set, brothers
 * away on that date are placed after available brothers as disabled choices with "Away on this date".
 * The stored conductor stays listed while he is chosen, even when he can't be chosen now, so saving
 * the rest never drops him.
 */
internal fun conductorChoices(
    candidates: List<FieldServiceConductorCandidate>,
    groupId: Int?,
    groups: List<FieldServiceMeetingGroup>,
    storedId: String?,
    storedName: String?,
    awayOnDate: String? = null,
): List<ConductorChoice> {
    val groupNames = groups.associate { it.id to it.name }
    val (away, available) = if (awayOnDate != null) {
        candidates.partition { awayOnDate in it.awayDates }
    } else {
        emptyList<FieldServiceConductorCandidate>() to candidates
    }
    val orderedAvailable = available.filter { it.groupId == groupId } + available.filterNot { it.groupId == groupId }
    val orderedAway = away.filter { it.groupId == groupId } + away.filterNot { it.groupId == groupId }
    val availableChoices = orderedAvailable.map { candidate ->
        ConductorChoice(
            id = candidate.id,
            name = candidate.displayName,
            explanation = listOfNotNull(candidate.appointment.label, candidate.groupId?.let(groupNames::get)).joinToString(" · "),
        )
    }
    val awayChoices = orderedAway.map { candidate ->
        ConductorChoice(
            id = candidate.id,
            name = candidate.displayName,
            explanation = listOfNotNull(candidate.appointment.label, candidate.groupId?.let(groupNames::get), "Away on this date").joinToString(" · "),
            enabled = false,
        )
    }
    val choices = availableChoices + awayChoices
    if (storedId == null || choices.any { it.id == storedId }) return choices
    return listOf(ConductorChoice(storedId, storedName ?: "The brother chosen before", "Not eligible now")) + choices
}

/** Choices whose name or explanation holds every word typed; [keep] stays listed whatever was typed. */
internal fun filterConductorChoices(choices: List<ConductorChoice>, query: String, keep: String?): List<ConductorChoice> {
    val words = searchWords(query)
    if (words.isEmpty()) return choices
    return choices.filter { choice ->
        choice.id == keep || "${choice.name} ${choice.explanation.orEmpty()}".lowercase(Locale.ROOT).let { text -> words.all(text::contains) }
    }
}

internal fun searchWords(query: String): List<String> =
    query.trim().lowercase(Locale.ROOT).split(Regex("\\s+")).filter(String::isNotEmpty)

/** A Zoom link that may open in the browser: an https address with a host. Anything else shows as text. */
internal fun openableLink(value: String?): String? {
    val text = value?.trim()?.takeIf(String::isNotEmpty) ?: return null
    val uri = runCatching { java.net.URI(text) }.getOrNull() ?: return null
    return text.takeIf { uri.scheme.equals("https", ignoreCase = true) && !uri.host.isNullOrBlank() }
}

/** One brother in the rotation editor, at his place in the order. */
internal data class RotationRow(val id: String, val name: String, val explanation: String?)

/**
 * The brothers of [rotation] in order, named from [choices] (who can be chosen now) or else from
 * [stored] (the rotation as saved), so one who can't be chosen now is still shown and kept.
 */
internal fun rotationRows(
    rotation: List<String>,
    choices: List<ConductorChoice>,
    stored: List<FieldServiceRotationConductor>,
): List<RotationRow> {
    val byId = choices.associateBy(ConductorChoice::id)
    val storedNames = stored.associate { it.participantId to it.name }
    return rotation.map { id ->
        byId[id]?.let { RotationRow(id, it.name, it.explanation) }
            ?: RotationRow(id, storedNames[id] ?: "The brother chosen before", "Not eligible now")
    }
}

/** [rotation] with the brother (or the group) at [index] moved one place by [by] (-1 up, 1 down); unchanged at either end. */
internal fun <T> movedInRotation(rotation: List<T>, index: Int, by: Int): List<T> {
    val target = index + by
    if (index !in rotation.indices || target !in rotation.indices) return rotation
    return rotation.toMutableList().apply { add(target, removeAt(index)) }
}

/** [rotation] with [id] added at the end, unless he is in it already or it is full. */
internal fun addedToRotation(rotation: List<String>, id: String): List<String> =
    if (id in rotation || rotation.size >= MAX_ROTATION_CONDUCTORS) rotation else rotation + id

/**
 * The groups of [turns] in order, named from [groups] (who can be chosen now) or else from
 * [stored] (the list as saved), so one that is no longer active is still shown and can be removed.
 */
internal fun groupTurnRows(
    turns: List<Int>,
    groups: List<FieldServiceMeetingGroup>,
    stored: List<FieldServiceMeetingGroup>,
): List<FieldServiceMeetingGroup> {
    val names = (stored + groups).associate { it.id to it.name }
    return turns.map { id -> FieldServiceMeetingGroup(id, names[id] ?: "A group no longer listed") }
}

/** [turns] with group [id] added at the end, unless it is in the list already or the list is full. */
internal fun addedToGroupTurns(turns: List<Int>, id: Int): List<Int> =
    if (id in turns || turns.size >= MAX_GROUP_TURNS) turns else turns + id

/** "Taking turns: Alan Elder, Ben Servant". */
internal fun rotationLine(rotation: List<FieldServiceRotationConductor>): String =
    "Taking turns: " + rotation.joinToString(", ") { it.name?.trim()?.takeIf(String::isNotEmpty) ?: "a brother no longer listed" }

/** Who conducts a dated meeting: whose turn it is, and when he is away, that the date needs someone else. */
internal fun meetingConductorLine(meeting: FieldServiceMeeting): String {
    val name = meeting.conductorName?.trim()?.takeIf(String::isNotEmpty)
    return when {
        meeting.conductorAway && !meeting.conductorFromRotation && name != null -> "Conducted by $name, who is away"
        meeting.conductorAway -> if (name != null) "$name’s turn, but he is away" else "The brother whose turn it is is away"
        meeting.conductorFromRotation && name != null -> "Conducted by $name (his turn)"
        else -> conductorLine(name)
    }
}

/** The badge on a date whose conductor is away. */
internal const val CONDUCTOR_AWAY_BADGE = "Away — change overseer"

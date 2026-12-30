package za.org.congregationassistant.ui.screens

import java.time.DayOfWeek
import java.time.LocalDate
import java.time.YearMonth
import java.time.format.DateTimeFormatter
import java.time.temporal.ChronoUnit
import java.util.Locale
import za.org.congregationassistant.data.AssignmentCategory
import za.org.congregationassistant.data.AssignmentOccurrence
import za.org.congregationassistant.data.AssignmentOverview
import za.org.congregationassistant.data.AssignmentStatus
import za.org.congregationassistant.data.FieldServiceMeetingType
import za.org.congregationassistant.data.HallDuty
import za.org.congregationassistant.data.MeetingWeek
import za.org.congregationassistant.data.OwnFieldServiceMeeting
import za.org.congregationassistant.data.OwnGroupVisit
import za.org.congregationassistant.data.OwnShepherdingVisit
import za.org.congregationassistant.data.OwnWitnessingShift
import za.org.congregationassistant.data.PublicSpecialEvent
import za.org.congregationassistant.data.PublicTalk
import za.org.congregationassistant.data.PublicTalkHospitality
import za.org.congregationassistant.data.Schedule
import za.org.congregationassistant.data.ShepherdingStatus
import za.org.congregationassistant.ui.MIDWEEK_MEETING
import za.org.congregationassistant.ui.components.StatusKind

/*
 * The Overview's one list of everything coming up, worked out from what the phone already holds.
 * Nothing here is a screen. The web app has the same (participant-web-core-v1.mjs), with the same
 * words, except for the next midweek meeting, which only this app shows.
 */

/** How many rows show before "See all"; the person's own ones can make it more ([comingUpFirstRows]). */
internal const val COMING_UP_FIRST = 5

/** The person's own part, in the line under a row's title. */
internal const val OWN_PART_LABEL = "Your part"

/** The same for a field service meeting this phone's publisher conducts. */
internal const val YOU_CONDUCT_LABEL = "You conduct"

/** How far off a day is: "today", "tomorrow" or "in 2 days". Null for a day that has gone. */
internal fun daysUntilLabel(today: LocalDate, date: LocalDate): String? =
    when (val days = ChronoUnit.DAYS.between(today, date)) {
        in Long.MIN_VALUE..-1L -> null
        0L -> "today"
        1L -> "tomorrow"
        else -> "in $days days"
    }

/** "Thursday 14 January, in 2 days". */
internal fun overviewDateLine(today: LocalDate, date: LocalDate): String =
    listOfNotNull(noticeDialogDate(date), daysUntilLabel(today, date)).joinToString(", ")

private fun dayAndMonth(date: LocalDate): String =
    date.format(DateTimeFormatter.ofPattern("d MMMM", Locale.getDefault()))

/**
 * "9–10 January" or "30 January – 1 February", for something that lasts several days; null for one
 * day. Like every date in a row it has no year: what the row opens has it.
 */
internal fun overviewDateRange(startDate: String, endDate: String): String? {
    val start = parseScheduleDateOrNull(startDate) ?: return null
    val end = parseScheduleDateOrNull(endDate)?.takeUnless { it == start } ?: return null
    return if (YearMonth.from(start) == YearMonth.from(end)) {
        "${start.dayOfMonth}–${dayAndMonth(end)}"
    } else {
        "${dayAndMonth(start)} – ${dayAndMonth(end)}"
    }
}

/**
 * [text] as it is drawn: a day stays on one line with its month ("9–10 January"), and the dot
 * before a talk's title with the words it follows. Only for drawing: what is read out, compared or
 * shared keeps its ordinary spaces.
 */
internal fun unbroken(text: String): String = text
    .replace(" · ", "\u00A0· ")
    .replace(NUMBER_BEFORE_WORD, "\u00A0")
    // A line may also end after the dash of a range; a word joiner has no width and holds it together.
    .replace(DASH_IN_RANGE, "–\u2060")

private val NUMBER_BEFORE_WORD = Regex("(?<=\\d) (?=\\p{L})")
private val DASH_IN_RANGE = Regex("(?<=\\d)–(?=\\d)")

/** One thing coming up. */
internal sealed interface ComingUpItem {
    /** The same from one drawing to the next, and never the same for two of them. */
    val key: String

    /** The day it counts from; null for a shepherding visit nobody has set a date for. */
    val date: LocalDate?

    /** One of the person's own parts. */
    data class Part(val occurrence: AssignmentOccurrence) : ComingUpItem {
        override val key get() = "part:${occurrence.stableId}"
        override val date get() = occurrence.date
    }

    /** The congregation's next public talk, with the person's own parts in it. */
    data class Talk(
        val talk: PublicTalk,
        override val date: LocalDate,
        val ownParts: List<AssignmentOccurrence>,
    ) : ComingUpItem {
        override val key get() = "talk:${talk.id}"
    }

    data class MidweekMeeting(val meeting: NextMidweekMeeting) : ComingUpItem {
        override val key get() = "midweek:${meeting.week.id}"
        override val date get() = meeting.date
    }

    data class ServiceMeeting(val meeting: OwnFieldServiceMeeting, override val date: LocalDate) : ComingUpItem {
        override val key get() = "fsm:${meeting.key}"

        /** The person conducts it, and it goes on: there is something for them to do. */
        val conducts get() = meeting.youConduct && !meeting.cancelled
    }

    /** A public witnessing shift this publisher is booked on. */
    data class WitnessingShift(val shift: OwnWitnessingShift, override val date: LocalDate) : ComingUpItem {
        // A weekly shift has the same id every week.
        override val key get() = "witnessing:${shift.shiftId}|${shift.date}"
    }

    data class GroupVisit(val visit: OwnGroupVisit, override val date: LocalDate) : ComingUpItem {
        override val key get() = "group-visit:${visit.id}"
    }

    data class Event(val event: PublicSpecialEvent, override val date: LocalDate) : ComingUpItem {
        override val key get() = "special-event:${event.id}"
    }

    data class ShepherdingVisit(val visit: OwnShepherdingVisit, override val date: LocalDate?) : ComingUpItem {
        override val key get() = "shepherding:${visit.id}"
    }

    data class HallDutyWeek(val week: OwnHallDutyWeek, override val date: LocalDate) : ComingUpItem {
        override val key get() = "hall-duty:${week.weekStart}"
    }
}

/**
 * On one day: this week's hall cleaning, which a reminder may have brought them here for, what the
 * whole congregation goes to, then the field service meetings, the person's public witnessing
 * shifts, the meetings and the person's own parts.
 */
private val ComingUpItem.orderInDay: Int
    get() = when (this) {
        is ComingUpItem.HallDutyWeek -> 0
        is ComingUpItem.Event -> 1
        is ComingUpItem.ServiceMeeting -> 2
        is ComingUpItem.WitnessingShift -> 3
        is ComingUpItem.MidweekMeeting -> 4
        is ComingUpItem.Part -> 5
        is ComingUpItem.Talk -> 6
        is ComingUpItem.GroupVisit -> 7
        is ComingUpItem.ShepherdingVisit -> 8
    }

/**
 * Whether a part of the person's own is in it, or it is a field service meeting they conduct or a
 * public witnessing shift they are booked on: its day has the dark tile.
 */
internal val ComingUpItem.hasOwnPart: Boolean
    get() = when (this) {
        is ComingUpItem.Part -> true
        is ComingUpItem.Talk -> ownParts.isNotEmpty()
        is ComingUpItem.ServiceMeeting -> conducts
        is ComingUpItem.WitnessingShift -> true
        else -> false
    }

/**
 * Everything coming up for this person from [today], by date and each thing once:
 *
 * - [headerPart] is in the header, so it is not here;
 * - the person's own part in the congregation's next public talk is that talk's row. When it is
 *   the [headerPart], the talk stays only for its hospitality;
 * - what lasts several days, a week of hall cleaning too, counts from its first day still to come,
 *   and a shepherding visit without a date comes last.
 */
internal fun comingUpItems(
    today: LocalDate,
    overview: AssignmentOverview?,
    headerPart: AssignmentOccurrence? = overview?.nextActive,
    nextPublicTalk: PublicTalk? = null,
    midweekMeeting: NextMidweekMeeting? = null,
    fieldServiceMeetings: List<OwnFieldServiceMeeting> = emptyList(),
    /** Like every list here by date and, on one day, by the clock. */
    witnessingShifts: List<OwnWitnessingShift> = emptyList(),
    groupVisits: List<OwnGroupVisit> = emptyList(),
    specialEvents: List<PublicSpecialEvent> = emptyList(),
    shepherdingVisits: List<OwnShepherdingVisit> = emptyList(),
    hallDutyWeeks: List<OwnHallDutyWeek> = emptyList(),
): List<ComingUpItem> {
    val parts = overview?.all.orEmpty().filter { it.stableId != headerPart?.stableId }
    val talkDate = nextPublicTalk?.let { parseScheduleDateOrNull(it.date) }?.takeUnless { it.isBefore(today) }
    fun inTalk(part: AssignmentOccurrence): Boolean =
        nextPublicTalk != null && part.date == talkDate && part.stableId.startsWith("talk:${nextPublicTalk.id}:")
    val items = buildList {
        parts.filterNot(::inTalk).forEach { add(ComingUpItem.Part(it)) }
        if (nextPublicTalk != null && talkDate != null) {
            val ownParts = parts.filter(::inTalk)
            val inHeader = headerPart != null && inTalk(headerPart)
            if (ownParts.isNotEmpty() || !inHeader || nextPublicTalk.hasHospitality()) {
                add(ComingUpItem.Talk(nextPublicTalk, talkDate, ownParts))
            }
        }
        midweekMeeting?.let { add(ComingUpItem.MidweekMeeting(it)) }
        fieldServiceMeetings.forEach { meeting ->
            parseScheduleDateOrNull(meeting.date)?.let { add(ComingUpItem.ServiceMeeting(meeting, it)) }
        }
        witnessingShifts.forEach { shift ->
            parseScheduleDateOrNull(shift.date)?.let { add(ComingUpItem.WitnessingShift(shift, it)) }
        }
        groupVisits.forEach { visit ->
            parseScheduleDateOrNull(visit.startDate)?.let { add(ComingUpItem.GroupVisit(visit, maxOf(it, today))) }
        }
        specialEvents.forEach { event ->
            parseScheduleDateOrNull(event.startDate)?.let { add(ComingUpItem.Event(event, maxOf(it, today))) }
        }
        shepherdingVisits.forEach { visit ->
            add(ComingUpItem.ShepherdingVisit(visit, visit.visitDate?.let(::parseScheduleDateOrNull)))
        }
        hallDutyWeeks.forEach { week ->
            parseScheduleDateOrNull(week.weekStart)?.let { add(ComingUpItem.HallDutyWeek(week, maxOf(it, today))) }
        }
    }
    return items.distinctBy(ComingUpItem::key)
        .sortedWith(compareBy({ it.date ?: LocalDate.MAX }, ComingUpItem::orderInDay))
}

/**
 * Whether it is something the person has to do or be at: a part, a field service meeting they
 * conduct, a public witnessing shift they are booked on, hospitality that is theirs, their group's
 * week of hall cleaning, or a shepherding visit with a date.
 */
private val ComingUpItem.isOwn: Boolean
    get() = hasOwnPart || when (this) {
        is ComingUpItem.HallDutyWeek -> true
        is ComingUpItem.Talk -> talk.hasHospitality() && talk.hospitality?.mine == true
        is ComingUpItem.ShepherdingVisit -> date != null
        else -> false
    }

/**
 * What shows of [items] before "See all" is pressed, in their order: the first five, and never
 * without the person's own ([isOwn]): all of it up to the end of this week, and [nextPart], their
 * next part, where no header has it (on an administrator's Overview). "See all" is there only when
 * this leaves something out.
 */
internal fun comingUpFirstRows(
    items: List<ComingUpItem>,
    today: LocalDate,
    nextPart: AssignmentOccurrence?,
): List<ComingUpItem> {
    val weekEnd = today.with(DayOfWeek.SUNDAY)
    return items.filterIndexed { index, item ->
        val date = item.date
        when {
            index < COMING_UP_FIRST -> true
            !item.isOwn -> false
            date != null && !date.isAfter(weekEnd) -> true
            else -> nextPart != null && when (item) {
                is ComingUpItem.Part -> item.occurrence.stableId == nextPart.stableId
                is ComingUpItem.Talk -> item.ownParts.any { it.stableId == nextPart.stableId }
                else -> false
            }
        }
    }
}

/** The words of the publisher's header; its date, and what is different about a part, stand beside [line]. */
internal data class OverviewHeaderText(val eyebrow: String, val title: String, val line: String)

/** What the header calls the next part, and what that leaves out ("" for nothing). */
internal fun overviewHeaderWithPart(part: AssignmentOccurrence): OverviewHeaderText {
    val worded = overviewOwnPart(part)
    return OverviewHeaderText(NEXT_PART_HEADING, worded.title, commaList(overviewPartDetails(worded)))
}

/**
 * What the header says without a next part, from everything coming up ([items]). A week of hall
 * cleaning stands there instead, because a reminder may have brought them here for it. That
 * nothing is assigned is said only when nothing is: a part that was cancelled is still in the list,
 * and so are a field service meeting they conduct and a public witnessing shift they booked.
 */
internal fun overviewHeaderWithoutPart(items: List<ComingUpItem>, today: LocalDate): OverviewHeaderText {
    items.firstOrNull { it is ComingUpItem.HallDutyWeek }?.let { duty ->
        val words = comingUpRowText(duty, today)
        return OverviewHeaderText("Coming up for you", words.title, words.line)
    }
    return OverviewHeaderText(
        eyebrow = NEXT_PART_HEADING,
        title = "Nothing coming up",
        line = if (items.any(ComingUpItem::hasOwnPart)) "" else EMPTY_OVERVIEW_DETAIL,
    )
}

/** Whether hospitality for the speaker is something to show: an offer to make, or an answer. */
internal fun PublicTalk.hasHospitality(): Boolean {
    val answer: PublicTalkHospitality = hospitality?.takeUnless { isLocal || status == "cancelled" || weekendCancelled || displacedByVisit } ?: return false
    return answer.mine || answer.arranged || answer.canOffer || answer.hostShown || answer.groups.isNotEmpty()
}

/**
 * The talk in "Your own week" on an administrator's Overview, whose meeting cards already say who
 * speaks: only one with something of their own in it, a part or hospitality they give or can offer.
 */
internal fun ownWeekTalk(talk: PublicTalk?, overview: AssignmentOverview?, canOffer: Boolean): PublicTalk? = talk?.takeIf {
    val answer = talk.hospitality?.takeIf { talk.hasHospitality() }
    answer?.mine == true || (answer?.canOffer == true && !answer.arranged && canOffer) ||
        overview?.all.orEmpty().any { part -> part.stableId.startsWith("talk:${talk.id}:") }
}

/** What stands at the start of a row: a day, or an icon for what has no one day. */
internal sealed interface ComingUpTile {
    data class Day(val date: LocalDate) : ComingUpTile

    /** Hall cleaning, with or without gardening. */
    data object Cleaning : ComingUpTile
    data object Gardening : ComingUpTile
    data object Visit : ComingUpTile
}

/** What is different about a row, such as "Cancelled": an icon and words, never a colour alone. */
internal data class ComingUpFlag(val kind: StatusKind, val label: String)

/** The words of one Coming up row. */
internal data class ComingUpRowText(
    val title: String,
    /** The line under the title without [month]. */
    private val details: String,
    /** "2 February": the day in the line when it is in another month, since the tile has no month. */
    private val month: String?,
    val flags: List<ComingUpFlag>,
    /** One of the person's own parts, a field service meeting they conduct, or a shift they are booked on. */
    val own: Boolean,
    val tile: ComingUpTile,
) {
    /** The line under the title; blank when there is nothing to add. */
    val line: String get() = commaList(listOf(details, month))

    /** The whole row for a screen reader: it starts with the words on it, and says the date once, in full. */
    val label: String
        get() = commaList(
            listOf(title, details) + flags.map(ComingUpFlag::label) + (tile as? ComingUpTile.Day)?.date?.let(::noticeDialogDate),
        )
}

private fun commaList(words: List<String?>): String = words.filterNot(String?::isNullOrBlank).joinToString(", ")

/**
 * A part as the Overview words it. The person's own part in a talk somebody else gives is called by
 * what they do in it, not by that talk: "Chairman", and "Public talk: Why Pray?" where the role
 * stands otherwise, or nothing there while the talk has no title. The speaker's own talk, here or in
 * another congregation, keeps its title, and so do the Watchtower study somebody conducts and
 * every other part.
 */
internal fun overviewOwnPart(part: AssignmentOccurrence): AssignmentOccurrence {
    val role = part.roleLabel.trim()
    val byRole = part.category == AssignmentCategory.PUBLIC_TALK && !part.isAwayTalk &&
        !part.stableId.endsWith(":speaker") && !part.stableId.endsWith(":$WATCHTOWER_CONDUCTOR_ROLE") && role.isNotEmpty()
    if (!byRole) return part
    val talkTitle = part.title.trim()
    return part.copy(
        title = role,
        // A role that is the title too is not said again ([overviewPartDetails]).
        roleLabel = if (talkTitle.isEmpty() || talkTitle == TALK_WITHOUT_TITLE) role else "Public talk: $talkTitle",
    )
}

/** What WordPress sends as the title of a part in a talk that has none yet. */
private const val TALK_WITHOUT_TITLE = "Public talk"

/**
 * What a part's title leaves out: the role, the group of a service assignment, the classroom, the
 * student's study point, or the talk of a part called by its role ([overviewOwnPart]).
 */
internal fun overviewPartDetails(part: AssignmentOccurrence): List<String> = listOfNotNull(
    // A support duty's title is its role.
    part.roleLabel.trim().takeIf {
        it.isNotEmpty() && part.category != AssignmentCategory.SUPPORT && !it.equals(part.title.trim(), ignoreCase = true)
    },
    // WordPress adds an auxiliary classroom after the meeting: "Thursday meeting · Auxiliary classroom 1".
    part.contextLabel?.substringAfter(" · ", missingDelimiterValue = "")?.trim()?.takeIf(String::isNotEmpty),
    part.studyPoint?.let { "Study point: $it" },
)

/** What is different about a part: "Cancelled", "Needs review", "Moved from 7 January". */
internal fun overviewPartFlags(part: AssignmentOccurrence): List<ComingUpFlag> = listOfNotNull(
    when (part.status) {
        AssignmentStatus.CANCELLED -> CANCELLED_FLAG
        AssignmentStatus.NEEDS_REVIEW -> ComingUpFlag(StatusKind.NeedsReview, "Needs review")
        AssignmentStatus.ACTIVE -> null
    },
    part.previousDate?.let(::movedFlag),
    CIRCUIT_VISIT_FLAG.takeIf { part.circuitVisit },
)

private val CANCELLED_FLAG = ComingUpFlag(StatusKind.Cancelled, "Cancelled")
private val POSTPONED_FLAG = ComingUpFlag(StatusKind.NeedsReview, "Postponed")
private val AWAY_FLAG = ComingUpFlag(StatusKind.NeedsReview, "During your away dates")
private val CIRCUIT_VISIT_FLAG = ComingUpFlag(StatusKind.Today, "Circuit overseer visit")

private fun movedFlag(from: LocalDate) = ComingUpFlag(StatusKind.NeedsReview, "Moved from ${dayAndMonth(from)}")

/**
 * The words of [item]'s row on [today]. A day in another month says so, since the tile has no
 * month. [canOffer] is whether this phone can send an offer of hospitality.
 */
internal fun comingUpRowText(item: ComingUpItem, today: LocalDate, canOffer: Boolean = true): ComingUpRowText {
    var tile: ComingUpTile? = null
    var range = false
    var flags = emptyList<ComingUpFlag>()
    val title: String
    val line: List<String?>
    when (item) {
        is ComingUpItem.Part -> {
            val part = overviewOwnPart(item.occurrence)
            title = part.title
            line = listOf(OWN_PART_LABEL) + overviewPartDetails(part)
            flags = overviewPartFlags(part)
        }
        is ComingUpItem.Talk -> {
            val speaker = item.talk.speakerName.trim()
            title = if (speaker.isEmpty()) "Public talk" else "Public talk: $speaker"
            line = listOf(talkLine(item, canOffer))
            flags = item.ownParts.flatMap(::overviewPartFlags).distinct()
        }
        is ComingUpItem.MidweekMeeting -> {
            val week = item.meeting.week
            title = item.meeting.label
            line = listOf(
                week.bibleReading.trim().takeIf(String::isNotEmpty)?.let { "Bible reading: $it" },
                "The programme has not been added yet.".takeIf { week.parts.isEmpty() },
            )
            flags = listOfNotNull(
                parseScheduleDateOrNull(week.nominalMeetingDate)?.takeIf { week.rescheduled && it != item.date }?.let(::movedFlag),
                CIRCUIT_VISIT_FLAG.takeIf { week.circuitVisit },
            )
        }
        is ComingUpItem.ServiceMeeting -> {
            title = "Field service meeting"
            val type = item.meeting.type?.takeUnless { it == FieldServiceMeetingType.MIDWEEK }
            line = listOf(YOU_CONDUCT_LABEL.takeIf { item.conducts }, item.meeting.startTime, type?.label, item.meeting.groupName)
            if (item.meeting.cancelled) flags = listOf(CANCELLED_FLAG)
        }
        is ComingUpItem.WitnessingShift -> {
            title = "Public witnessing"
            line = listOf("${item.shift.startTime}–${item.shift.endTime}", item.shift.locationName)
            if (item.shift.away) flags = listOf(AWAY_FLAG)
        }
        is ComingUpItem.GroupVisit -> {
            title = "Service Overseer visit"
            val days = overviewDateRange(item.visit.startDate, item.visit.endDate)
            range = days != null
            line = listOf(item.visit.groupName, days)
            if (item.visit.status == ShepherdingStatus.POSTPONED) flags = listOf(POSTPONED_FLAG)
        }
        is ComingUpItem.Event -> {
            title = item.event.label
            val days = overviewDateRange(item.event.startDate, item.event.endDate)
            range = days != null
            val about = commaList(listOf(item.event.type.defaultLabel.takeUnless { it.equals(title.trim(), ignoreCase = true) }, days))
            line = listOf(listOfNotNull(about.ifEmpty { null }, specialEventCancelsText(item.event)).joinToString(" · "))
        }
        is ComingUpItem.ShepherdingVisit -> {
            title = "Visit to ${item.visit.householdName}"
            line = listOf("No date yet".takeIf { item.date == null }, visitCompanionsLine(item.visit.otherVisitors))
            if (item.visit.status == ShepherdingStatus.POSTPONED) flags = listOf(POSTPONED_FLAG)
            if (item.date == null) tile = ComingUpTile.Visit
        }
        is ComingUpItem.HallDutyWeek -> {
            val gardening = HallDuty.GARDENING in item.week.duties
            title = when {
                item.week.duties.size > 1 -> "Hall cleaning and gardening"
                gardening -> "Gardening"
                else -> "Hall cleaning"
            }
            line = listOf("Your group, ${if (item.week.nextWeek) "next week" else "this week"}")
            tile = if (gardening && item.week.duties.size == 1) ComingUpTile.Gardening else ComingUpTile.Cleaning
        }
    }
    val date = item.date
    val month = date?.takeIf { tile == null && !range && YearMonth.from(it) != YearMonth.from(today) }?.let(::dayAndMonth)
    return ComingUpRowText(
        title = title,
        details = commaList(line),
        month = month,
        flags = flags,
        own = item.hasOwnPart,
        tile = tile ?: ComingUpTile.Day(requireNotNull(date)),
    )
}

/**
 * The line of the public talk's row. With a part of the person's own in it the talk's title comes
 * last, since the row's title names only the speaker: "Your part, Speaker · Why Pray?".
 */
private fun talkLine(item: ComingUpItem.Talk, canOffer: Boolean): String {
    val talkTitle = item.talk.title.trim()
    val hospitality = item.talk.hospitality?.takeIf { item.talk.hasHospitality() }
    val answer = when {
        // A host's own part says it already.
        hospitality?.mine == true ->
            "You are providing hospitality".takeUnless { item.ownParts.any(AssignmentOccurrence::hostsSpeaker) }
        hospitality?.canOffer == true && canOffer && !hospitality.arranged -> "Offer hospitality"
        else -> null
    }
    if (item.ownParts.isEmpty()) return answer ?: talkTitle.ifEmpty { "Title to be announced" }
    val own = (listOf(OWN_PART_LABEL) + item.ownParts.map(AssignmentOccurrence::roleLabel).distinct() + listOfNotNull(answer))
        .joinToString(", ")
    return if (talkTitle.isEmpty()) own else "$own · $talkTitle"
}

/** The person looks after the visiting speaker: a part of the talk without a row on the schedule. */
internal val AssignmentOccurrence.hostsSpeaker: Boolean
    get() = stableId.startsWith("talk:") && stableId.endsWith(":hospitality_host")

/** A talk the person gives in another congregation: it is not on this one's schedule. */
internal val AssignmentOccurrence.isAwayTalk: Boolean get() = stableId.startsWith("away-talk:")

/**
 * The parts whose "Add to calendar" has to be on the Overview. Every other part has it on its own
 * row of the schedule, where the Overview opens the schedule ([opensSchedule]). A part that is
 * cancelled or waits for review goes in nobody's calendar.
 */
internal fun calendarOnOverview(part: AssignmentOccurrence, opensSchedule: Boolean): Boolean =
    part.countsAsAssignment && (
        !opensSchedule || part.isAwayTalk || part.hostsSpeaker ||
            // A cart duty is its whole group's, so the schedule marks it as nobody's own.
            part.category == AssignmentCategory.SERVICE
        )

/** The congregation's next midweek meeting, by the schedule the phone already holds. */
internal data class NextMidweekMeeting(val week: MeetingWeek, val date: LocalDate, val label: String)

internal fun nextMidweekMeeting(schedule: Schedule?, today: LocalDate): NextMidweekMeeting? {
    schedule ?: return null
    return schedule.weeks
        .filterNot { it.cancels(MIDWEEK_MEETING) }
        .mapNotNull { week ->
            parseScheduleDateOrNull(week.meetingDate)
                ?.let { NextMidweekMeeting(week, it, schedule.terminology.midweekMeetingLabel) }
        }
        .filterNot { it.date.isBefore(today) }
        .minByOrNull { it.date }
}

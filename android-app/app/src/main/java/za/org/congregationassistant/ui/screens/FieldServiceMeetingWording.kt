package za.org.congregationassistant.ui.screens

import java.time.DayOfWeek
import java.time.LocalDate
import java.time.YearMonth
import java.time.format.TextStyle
import java.util.Locale
import za.org.congregationassistant.data.FieldServiceArrangement
import za.org.congregationassistant.data.FieldServiceGroupTurns
import za.org.congregationassistant.data.FieldServiceMeeting
import za.org.congregationassistant.data.FieldServiceMeetingGroup
import za.org.congregationassistant.data.FieldServiceMeetingRepeat
import za.org.congregationassistant.data.FieldServiceMeetingType
import za.org.congregationassistant.data.FieldServiceRepeat
import za.org.congregationassistant.data.FieldServiceTurnEvent
import za.org.congregationassistant.data.FieldServiceTurnSkip
import za.org.congregationassistant.data.MAX_GROUP_TURNS
import za.org.congregationassistant.data.MIN_GROUP_TURNS
import za.org.congregationassistant.data.MONTH_WEEK_FIRST
import za.org.congregationassistant.data.MONTH_WEEK_LAST

/*
 * Field service meetings: when a repeating meeting is held, and the text the app and the
 * WordPress page both show for types, monthly meetings and the schedule PDF (plugin 0.1.219),
 * and for Cart Witnessing whose groups take turns (plugin 0.1.334).
 * Each text here is one value of "wording" in
 * contracts/fixtures/mobile-field-service-meetings-v1.json; the unit tests compare them, and
 * the WordPress page's tests compare its own with the same values, so the two cannot drift.
 */

// ---- When a repeating meeting is held ---------------------------------------------------

/**
 * The one date in [month] a monthly meeting is held: the [monthWeek]-th [weekday] (1 first to
 * 4 fourth), or the last one (5). Every month has exactly one, so brothers who take turns move
 * one brother a month. Null when the day or the week is not one WordPress knows.
 */
internal fun monthlyMeetingDate(weekday: Int, monthWeek: Int, month: YearMonth): LocalDate? {
    if (weekday !in 1..7 || monthWeek !in MONTH_WEEK_FIRST..MONTH_WEEK_LAST) return null
    if (monthWeek == MONTH_WEEK_LAST) {
        val last = month.atEndOfMonth()
        return last.minusDays(((last.dayOfWeek.value - weekday + 7) % 7).toLong())
    }
    val first = month.atDay(1)
    return first.plusDays(((weekday - first.dayOfWeek.value + 7) % 7 + 7 * (monthWeek - 1)).toLong())
}

/** Whether a meeting that repeats this way is held on [date]. */
internal fun isMeetingOccurrence(repeat: FieldServiceRepeat, weekday: Int, monthWeek: Int?, date: LocalDate): Boolean =
    when (repeat) {
        FieldServiceRepeat.WEEKLY -> date.dayOfWeek.value == weekday
        FieldServiceRepeat.MONTHLY -> monthWeek != null && monthlyMeetingDate(weekday, monthWeek, YearMonth.from(date)) == date
    }

/**
 * The first date on or after [from] a meeting that repeats this way is held, or null when the
 * day or the week is not chosen. Months are stepped as whole months, never by adding a month
 * to a date (the 30th of January has no twin in February).
 */
internal fun nextMeetingOccurrence(repeat: FieldServiceRepeat, weekday: Int, monthWeek: Int?, from: LocalDate): LocalDate? {
    if (weekday !in 1..7) return null
    return when (repeat) {
        FieldServiceRepeat.WEEKLY -> from.plusDays(((weekday - from.dayOfWeek.value + 7) % 7).toLong())
        FieldServiceRepeat.MONTHLY -> {
            monthWeek ?: return null
            val month = YearMonth.from(from)
            val inMonth = monthlyMeetingDate(weekday, monthWeek, month) ?: return null
            if (!inMonth.isBefore(from)) inMonth else monthlyMeetingDate(weekday, monthWeek, month.plusMonths(1))
        }
    }
}

// ---- Words --------------------------------------------------------------------------------

/** "Monday" … "Sunday" for an ISO weekday, in the phone's language. */
internal fun weekdayName(weekday: Int, locale: Locale = Locale.getDefault()): String =
    runCatching { DayOfWeek.of(weekday).getDisplayName(TextStyle.FULL, locale) }.getOrDefault("Day $weekday")

/** The weeks of the month a monthly meeting can be on, in order: position 1 to 5. */
internal val MONTH_WEEK_NAMES = listOf("First", "Second", "Third", "Fourth", "Last")

/** "First" … "Fourth", "Last" for a week of the month (1 to 5). */
internal fun monthWeekName(position: Int): String = MONTH_WEEK_NAMES.getOrElse(position - 1) { "Week $position" }

internal const val MEETING_TYPE_HEADING = "Type"
internal const val MEETING_GROUP_HEADING = "Group"
internal const val MEETING_REPEATS_HEADING = "Repeats"
internal const val MEETING_MONTH_WEEK_HEADING = "Week of the month"
internal const val MEETING_DAY_HEADING = "Day"
internal const val MEETING_START_TIME_HEADING = "Start time"

/** The types, in the order of their headings. */
internal val MEETING_TYPE_NAMES = FieldServiceMeetingType.entries.map(FieldServiceMeetingType::label)

/** The two ways a meeting repeats, in the order of [FieldServiceRepeat]. */
internal val MEETING_REPEAT_NAMES = listOf("Weekly", "Monthly")

/** "weekly" or "monthly": how a sentence about one repeating meeting names it. */
internal val FieldServiceRepeat.word: String
    get() = when (this) {
        FieldServiceRepeat.WEEKLY -> "weekly"
        FieldServiceRepeat.MONTHLY -> "monthly"
    }

/** How a date's meeting repeats; a date whose meeting is not said to be monthly is a weekly one's. */
internal val FieldServiceMeetingRepeat.ofMeeting: FieldServiceRepeat
    get() = if (this == FieldServiceMeetingRepeat.MONTHLY) FieldServiceRepeat.MONTHLY else FieldServiceRepeat.WEEKLY

private val FieldServiceRepeat.capitalWord: String get() = MEETING_REPEAT_NAMES[ordinal]

/** "weeks" or "months": the other dates of the meeting. */
private val FieldServiceRepeat.periods: String
    get() = when (this) {
        FieldServiceRepeat.WEEKLY -> "weeks"
        FieldServiceRepeat.MONTHLY -> "months"
    }

/** "week" or "month". */
private val FieldServiceRepeat.period: String
    get() = when (this) {
        FieldServiceRepeat.WEEKLY -> "week"
        FieldServiceRepeat.MONTHLY -> "month"
    }

/** "Every Saturday", or "First Saturday of the month". */
internal fun repeatLabel(repeat: FieldServiceRepeat, weekday: Int, monthWeek: Int?, locale: Locale = Locale.getDefault()): String =
    if (repeat == FieldServiceRepeat.MONTHLY && monthWeek != null) {
        "${monthWeekName(monthWeek)} ${weekdayName(weekday, locale)} of the month"
    } else {
        "Every ${weekdayName(weekday, locale)}"
    }

internal fun FieldServiceArrangement.repeatLabel(locale: Locale = Locale.getDefault()): String =
    repeatLabel(repeat, weekday, monthWeek, locale)

/** "Every Saturday at 08:30", or "First Saturday of the month at 14:00". */
internal fun FieldServiceArrangement.whenLabel(locale: Locale = Locale.getDefault()): String =
    "${repeatLabel(locale)} at $startTime"

/** When one date is: "Saturday, 16 January 2027 at 09:00". */
internal fun FieldServiceMeeting.dateAndTime(): String = "${friendlyDate(date)} at $startTime"

/** One date as its buttons name it for TalkBack: "Saturday, 16 January 2027 at 09:00, Group 2". */
internal fun FieldServiceMeeting.dateTimeAndGroup(): String = "${dateAndTime()}, $groupName"

internal const val REPEATING_MEETINGS_HEADING = "Repeating meetings"
internal const val NO_REPEATING_MEETINGS_OF_TYPE = "None yet."
internal const val ADD_REPEATING_MEETING_LABEL = "Add a repeating meeting"

/** "Edit weekly meeting", by how the stored meeting repeats. */
internal fun editRepeatingMeetingTitle(repeat: FieldServiceRepeat): String = "Edit ${repeat.word} meeting"

internal fun repeatingMeetingAddedNotice(repeat: FieldServiceRepeat): String = "${repeat.capitalWord} meeting added."

internal fun repeatingMeetingSavedNotice(repeat: FieldServiceRepeat): String = "${repeat.capitalWord} meeting saved."

internal fun repeatingMeetingRetiredNotice(repeat: FieldServiceRepeat): String = "${repeat.capitalWord} meeting retired."

internal fun retireRepeatingMeetingQuestion(repeat: FieldServiceRepeat): String = "Retire this ${repeat.word} meeting?"

/** What retiring a repeating meeting does, as WordPress does it. */
internal const val RETIRE_REPEATING_MEETING_EXPLANATION =
    "It no longer takes place, and its changed or cancelled dates are removed too. One-off meetings stay."

/** How brothers who take turns are counted, weekly or monthly. */
internal fun rotationExplanation(repeat: FieldServiceRepeat): String =
    "One brother each ${repeat.period}, in this order, following the calendar. " +
        "A cancelled ${repeat.period} still uses up that brother’s turn. " +
        "A brother who is away is not replaced: use Change overseer for that date. " +
        "If you change when the meeting repeats, the first turn moves to the next meeting and the brother due next stays next."

/** "First turn on Sat 16 Jan, then one each week in this order". */
internal fun rotationFirstTurnLine(repeat: FieldServiceRepeat, date: String): String =
    "First turn on $date, then one each ${repeat.period} in this order"

/** The first turn must be on a day the meeting is held. */
internal fun firstTurnProblem(repeat: FieldServiceRepeat, weekday: Int, monthWeek: Int?, locale: Locale = Locale.getDefault()): String =
    if (repeat == FieldServiceRepeat.MONTHLY && monthWeek != null) {
        "The first turn must be on the ${monthWeekName(monthWeek).lowercase(Locale.ROOT)} ${weekdayName(weekday, locale)} of a month."
    } else {
        "The first turn must be on a ${weekdayName(weekday, locale)}."
    }

internal const val CHOOSE_MONTH_WEEK_MESSAGE = "Choose the week of the month."
internal const val CART_WITNESSING_LINE = "Cart Witnessing has no conductor. Only the group is chosen."
internal const val CART_WITNESSING_GROUP_MESSAGE = "Cart Witnessing is for one group. Choose a group, not the whole congregation."

/** What a date goes back to, or takes place with: a Cart Witnessing meeting has no conductor. */
private fun meetingDetailsWords(cart: Boolean): String = if (cart) "time and place" else "time, place and conductor"

/** Said in the editor of one date of a repeating meeting. */
internal fun oneDateLine(date: String, repeat: FieldServiceRepeat): String = "$date only. Other ${repeat.periods} stay as they are."

/** The same, said when the brother whose turn it is is away: the date needs another conductor. */
internal fun oneDateAwayLine(date: String, repeat: FieldServiceRepeat, conductorName: String?): String =
    "$date only. ${conductorName?.trim()?.takeIf(String::isNotEmpty) ?: "The brother whose turn it is"} " +
        "is away: choose another conductor. Other ${repeat.periods} stay as they are."

/** The same, for a cancelled date that is restored as it is changed. */
internal fun oneDateRestoreLine(date: String, repeat: FieldServiceRepeat): String =
    "$date only. It takes place again with what is chosen here; other ${repeat.periods} stay as they are."

/** "Back to weekly": the button that removes what was changed for one date. */
internal fun backToMeetingLabel(repeat: FieldServiceRepeat): String = "Back to ${repeat.word}"

internal fun backToMeetingQuestion(repeat: FieldServiceRepeat): String = "Back to the ${repeat.word} meeting?"

internal fun backToMeetingExplanation(repeat: FieldServiceRepeat, cart: Boolean): String =
    "This date goes back to the ${repeat.word} meeting’s ${meetingDetailsWords(cart)}. What was changed for it is removed."

internal fun backToMeetingNotice(repeat: FieldServiceRepeat): String = "Back to the ${repeat.word} meeting."

/** A cancelled date that held nothing else comes back as its meeting is now. */
internal fun restoreAsNowExplanation(repeat: FieldServiceRepeat, cart: Boolean): String =
    "It takes place again as the ${repeat.word} meeting does now, with its ${meetingDetailsWords(cart)}."

/** A cancelled date that held its own changes comes back with them. */
internal fun restoreKeepsChangesExplanation(cart: Boolean): String =
    if (cart) {
        "It takes place again with the changes made for this date (its time, place or details)."
    } else {
        "It takes place again with the changes made for this date (its time, place, conductor or details). " +
            "Its conductor is checked again."
    }

/** WordPress's own sentence for the limit, said when it sends none. */
internal const val TOO_MANY_MEETINGS_MESSAGE =
    "The congregation already has the most field service meetings this can keep. Retire one first."

internal const val EXPORT_MEETINGS_PDF_LABEL = "Export PDF"
internal const val EXPORT_MEETINGS_PDF_TITLE = "Export field service meetings (PDF)"
internal const val EXPORT_MEETINGS_STARTING_HEADING = "Starting"
internal const val EXPORT_MEETINGS_MONTHS_HEADING = "Months"
internal val EXPORT_MEETINGS_MONTH_CHOICES = listOf("1 month", "2 months", "3 months")
internal const val EXPORT_MEETINGS_EXPLANATION =
    "A PDF of the field service meetings in those months, under Midweek, Cart Witnessing and Afternoon Witnessing, " +
        "with each date, time, group, place and conductor. Dates before today are left out. " +
        "Zoom links and notes are left out. It lists the groups you look after and the whole congregation’s meetings."
internal const val EXPORT_MEETINGS_SHARE_LABEL = "Share PDF"

/** How many months ahead of this one the PDF can start: this month and the next five. */
private const val EXPORT_START_MONTHS = 6

/**
 * The months the PDF can start in: the congregation's month of [today] and the next five.
 * Never an earlier one: the PDF only looks forward, and WordPress refuses a period that is past.
 */
internal fun fieldServiceMeetingsExportStartMonths(today: LocalDate): List<YearMonth> {
    val first = YearMonth.from(today)
    return List(EXPORT_START_MONTHS) { first.plusMonths(it.toLong()) }
}

// ---- Groups take turns at Cart Witnessing (plugin 0.1.334) ------------------------------

internal const val WHO_GOES_HEADING = "Who goes"

/** A repeating Cart Witnessing meeting is for one group, or its groups take turns. */
internal val WHO_GOES_CHOICES = listOf("One group", "Groups take turns")

internal fun groupTurnsExplanation(repeat: FieldServiceRepeat): String =
    "One group each ${repeat.period}, in this order. " +
        "A ${repeat.period} that an event such as an assembly cancels is skipped by itself. " +
        "You can skip any other ${repeat.period}, or hold a skipped one, under Whose turn."

internal const val GROUP_TURNS_ORDER_HEADING = "Order of the groups"
internal const val GROUP_TURNS_ADD_LABEL = "Group to add"
internal const val GROUP_TURNS_START_LABEL = "First turn"

internal fun groupTurnsStartHelp(repeat: FieldServiceRepeat): String =
    "The first group in the list goes on this date, or on the next one if that ${repeat.period} is skipped. There is no meeting before it."

/** Said in the form, before anything is sent. */
internal const val GROUP_TURNS_LIST_PROBLEM = "Choose $MIN_GROUP_TURNS to $MAX_GROUP_TURNS groups to take turns."

/** WordPress's own sentence for a date before today, or before the first turn (400 invalid_weekday). */
internal const val GROUP_TURN_DATE_OVER_MESSAGE =
    "That date is over. If its group should still get a turn, move the group to the top of the list on the repeating meeting."

/** "Groups take turns: Group 2, Group 3, Group 4, Group 1". */
internal fun groupTurnsLine(groups: List<FieldServiceMeetingGroup>): String =
    "Groups take turns: ${groups.joinToString(", ", transform = FieldServiceMeetingGroup::name)}"

internal fun groupTurnsNextLine(goes: String, date: String): String = "Next: $goes on $date"

/** Who goes next: the first date that is held and has not begun. Null when no date is. */
internal fun nextGroupTurnLine(turns: FieldServiceGroupTurns): String? =
    turns.dates.firstOrNull { it.groupTurn?.skipped == FieldServiceTurnSkip.NONE && !it.started }
        ?.let { groupTurnsNextLine(it.groupName, friendlyDate(it.date)) }

/** The button on the repeating meeting, and the title of the list it opens. */
internal const val WHOSE_TURN_LABEL = "Whose turn"

internal fun whoseTurnHelp(repeat: FieldServiceRepeat): String =
    "Skipping or holding a ${repeat.period} moves the turns after it. Changing one date does not."

internal const val NO_GROUP_TURNS_MESSAGE = "No turns yet. Choose the groups on the repeating meeting."

internal fun skippedMovesOnLine(group: String): String = "Skipped. $group goes next time."

internal fun skippedMissesLine(group: String): String = "Skipped. $group misses this turn."

internal fun skippedEventLine(events: List<FieldServiceTurnEvent>, group: String): String =
    "Skipped: ${events.labels()}. $group goes next time."

internal const val GROUP_TURN_SKIPPED_BADGE = "Skipped"

internal fun groupTurnEventsLine(events: List<FieldServiceTurnEvent>): String = "This week: ${events.labels()}"

private fun List<FieldServiceTurnEvent>.labels(): String = joinToString(", ", transform = FieldServiceTurnEvent::label)

internal fun chosenGroupNote(group: String, chosen: String): String = "It was $group’s turn. $chosen was chosen for this date."

/** Who goes on a date whose groups take turns: the group, or what a skipped date does to the turn. */
internal fun groupTurnText(meeting: FieldServiceMeeting): String {
    val turn = meeting.groupTurn ?: return meeting.groupName
    return when {
        turn.skipped == FieldServiceTurnSkip.NONE -> meeting.groupName
        turn.skipped == FieldServiceTurnSkip.SPECIAL_WEEK && turn.events.isNotEmpty() -> skippedEventLine(turn.events, turn.turnGroupName)
        turn.movesOn -> skippedMovesOnLine(turn.turnGroupName)
        else -> skippedMissesLine(turn.turnGroupName)
    }
}

/** What else is said under [groupTurnText]: the week's events, unless it named them, and whose turn it was when another group was chosen. */
internal fun groupTurnNotes(meeting: FieldServiceMeeting): List<String> {
    val turn = meeting.groupTurn ?: return emptyList()
    return listOfNotNull(
        groupTurnEventsLine(turn.events).takeIf { turn.events.isNotEmpty() && turn.skipped != FieldServiceTurnSkip.SPECIAL_WEEK },
        chosenGroupNote(turn.turnGroupName, meeting.groupName).takeIf { turn.chosen },
    )
}

/** "Skip this week": the button, and what the question's own button says. */
internal fun skipTurnLabel(repeat: FieldServiceRepeat): String = "Skip this ${repeat.period}"

internal fun skipTurnTitle(date: String): String = "Skip $date?"

internal const val SKIP_TURN_HEADING = "What happens to the turn?"

/** The two choices of the skip question: the turn moves on (chosen first), or the group misses it. */
internal fun skipTurnMovesOnChoice(group: String, repeat: FieldServiceRepeat): String =
    "$group goes next time instead. Every later turn comes one ${repeat.period} later."

internal fun skipTurnMissesChoice(group: String): String = "$group misses this turn. The later turns stay as they are."

internal fun skipTurnChosenNextNote(chosen: String, date: String, group: String): String =
    "$chosen was chosen for $date, so $group would still not go then. Change that date too if you want $group to go."

/** The same, when it is that date's own skip that takes the turn. */
internal fun skipTurnNextMissesNote(date: String, group: String): String =
    "$date is skipped as well, so $group would miss its turn then. Undo that skip first if you want $group to go."

internal fun skipTurnSeenLine(goes: String): String = "Publishers in $goes see it as cancelled."

internal fun turnSkippedNotice(date: String): String = "$date is skipped."

internal const val HOLD_ANYWAY_LABEL = "Hold it anyway"

internal fun holdAnywayQuestion(date: String): String = "Hold the meeting on $date anyway?"

/** Holding a date whose turn had moved on, skipped by itself or by hand. */
internal fun turnComesBackExplanation(goes: String, repeat: FieldServiceRepeat): String =
    "$goes goes on this date. Every later turn comes one ${repeat.period} earlier."

/** Holding a date whose group had missed its turn. */
internal fun turnStaysExplanation(goes: String): String = "$goes goes on this date. The later turns stay as they are."

/** Said once a skipped date is held. */
internal fun turnHeldNotice(goes: String, date: String): String = "$goes goes on $date."

internal const val UNDO_SKIP_LABEL = "Undo skip"

internal fun undoSkipQuestion(date: String): String = "Hold the meeting on $date after all?"

internal const val GROUP_FOR_DATE_HEADING = "Group for this date"

internal fun whoeversTurnLabel(group: String): String = "Whoever’s turn it is ($group)"

/** Said in the editor of one date of these meetings, instead of [oneDateLine]. */
internal const val GROUP_TURN_CHANGE_EXPLANATION = "Only this date changes. The other turns stay as they are."

/** Said on these meetings and their dates to an account that does not manage every group. */
internal const val GROUP_TURNS_READ_ONLY_MESSAGE =
    "Groups take turns. Only the Coordinator, Service Overseer or Secretary can change it."

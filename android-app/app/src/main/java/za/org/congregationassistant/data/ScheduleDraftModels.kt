package za.org.congregationassistant.data

import java.time.LocalDate
import java.time.YearMonth

/** The schedules that stay a draft until they are published, each one month at a time (since plugin 0.1.329). */
enum class DraftKind(val wire: String) {
    MIDWEEK("midweek"),
    SUPPORT("support"),
    SERVICE("service"),
    PUBLIC_TALKS("publicTalks");

    companion object {
        fun fromWire(value: String): DraftKind? = entries.firstOrNull { it.wire == value }
    }
}

/** What of a public talk can wait to be published. [SPEAKER] is the talk itself: its number, title and song too. */
enum class DraftTalkRole(val wire: String) {
    SPEAKER("speaker"),
    CHAIRMAN("chairman"),
    WATCHTOWER_READER("watchtowerReader"),
    HOST("host");

    companion object {
        fun fromWire(value: String): DraftTalkRole? = entries.firstOrNull { it.wire == value }
    }
}

/** One month of one schedule, for whoever plans that schedule: whether it is published, and how many names wait. */
data class ScheduleDraft(
    val kind: DraftKind,
    val month: YearMonth,
    val published: Boolean,
    /** The names nobody else can see yet; auto-fill's wait in a published month too. */
    val waiting: Int,
    /** How many people have a coming part among those names. */
    val people: Int,
    /** The first coming date with a name that waits; null when none is to come. */
    val firstDate: LocalDate?,
    /** The days until [firstDate], as WordPress counted them. */
    val daysLeft: Int?,
    /** WordPress warns from 14 days before [firstDate]. */
    val urgent: Boolean,
)

/** A month's draft with its names, as the Publish dialog shows it before anything is sent. */
data class ScheduleDraftDetail(
    val draft: ScheduleDraft,
    /** An archived month cannot be published. */
    val archived: Boolean,
    /** What was shown; WordPress refuses to publish a draft that changed since. */
    val stateToken: String,
    /** How many of the draft's people have no phone or web app connected, so they get no notice. */
    val withoutApp: Int,
    /** The names that wait, soonest first. */
    val picks: List<ScheduleDraftPick>,
    /** What to tell the people without the app; empty from an older plugin. After Publish still what was shown before it. */
    val offlineFollowUp: List<OfflineFollowUpPick> = emptyList(),
)

/** One name that waits, in the words of the notice the person gets. */
data class ScheduleDraftPick(
    val date: LocalDate,
    /** False when that meeting is cancelled, so nobody is told. */
    val held: Boolean,
    val name: String,
    val label: String,
    /** The part's title, or the talk's number and title; empty when there is nothing to add. */
    val context: String,
    val problem: DraftProblem?,
    /** Has no phone or web app connected, so only the planner can tell them of this part. */
    val noApp: Boolean = false,
)

/** What to tell somebody who gets no notice, because no phone or web app is connected. */
data class OfflineFollowUpPick(
    val date: LocalDate,
    val participantId: String?,
    val name: String,
    val label: String,
    val context: String,
)

/** Why a name that waits needs a look. It does not stop publishing. */
enum class DraftProblem(val wire: String) {
    AWAY("away"),
    LEFT("left");

    companion object {
        fun fromWire(value: String): DraftProblem? = entries.firstOrNull { it.wire == value }
    }
}

/** What WordPress answers to Publish: the month afterwards, and how many people get a notice. */
data class PublishedScheduleDraft(
    val detail: ScheduleDraftDetail,
    val told: Int,
)

/** A week belongs to the month of its Monday, and so does everything in it but [LATE_SERVICE_KIND]. */
internal fun draftMonthOf(date: LocalDate): YearMonth = YearMonth.from(date.minusDays(date.dayOfWeek.value - 1L))

/** The month whose Publish shows this week's names; null when WordPress sent no date that can be read. */
internal val MeetingWeek.draftMonth: YearMonth?
    get() = yearMonthOrNull(scheduleMonth) ?: dateOrNull(nominalMeetingDate)?.let(::draftMonthOf)

internal val PublicTalk.draftMonth: YearMonth?
    get() = dateOrNull(date)?.let(::draftMonthOf)

internal val ServiceAssignment.draftMonth: YearMonth?
    get() = yearMonthOrNull(ownerMonth)
        ?: dateOrNull(date)?.let { if (kind == LATE_SERVICE_KIND) YearMonth.from(it) else draftMonthOf(it) }

/** Who has it: a group for the carts, a person for every other kind. Empty while nobody has, or as long as this phone is not told. */
internal val ServiceAssignment.holder: String
    get() = if (kind == "cart_group") groupLabel else participantName.orEmpty()

/** The one service kind that belongs to the month of its own date. */
private const val LATE_SERVICE_KIND = "first_week_afternoon_lead"

private fun dateOrNull(value: String): LocalDate? = runCatching { LocalDate.parse(value) }.getOrNull()

private fun yearMonthOrNull(value: String?): YearMonth? = value?.let { runCatching { YearMonth.parse(it) }.getOrNull() }

/**
 * Whether an empty place of [kind] in [month] says that it is not published: only for those who
 * are sent no name that waits. Whoever plans a schedule sees who has a place, so for them an empty
 * one is not assigned.
 */
internal fun Schedule.hidesNames(kind: DraftKind, month: YearMonth?): Boolean =
    drafts == null && month != null && month in unpublishedMonths[kind].orEmpty()

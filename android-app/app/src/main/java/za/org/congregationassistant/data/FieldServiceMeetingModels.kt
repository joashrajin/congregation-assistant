package za.org.congregationassistant.data

/*
 * Meetings for field service and shepherding calls (plugin 0.1.204), as
 * contracts/fixtures/mobile-field-service-meetings-v1.json and mobile-shepherding-v1.json
 * describe them. No device scope was added for either: older apps would lose their
 * pairing on refresh. WordPress checks the account's capability on every request.
 */

/** An appointed brother: who may conduct a meeting for field service or go on a shepherding call. */
enum class Appointment(val wire: String, val label: String) {
    ELDER("elder", "Elder"),
    MINISTERIAL_SERVANT("ministerial_servant", "Ministerial servant"),
    ;

    companion object {
        fun fromWire(value: String?): Appointment? = entries.firstOrNull { it.wire == value }
    }
}

/**
 * A key of a save that can be cleared: [value] null (or blank) clears what is stored.
 * A save that leaves the key null keeps what is stored.
 */
data class Clearable(val value: String?)

enum class FieldServiceMeetingStatus(val wire: String) {
    SCHEDULED("scheduled"),
    CANCELLED("cancelled"),
    ;

    companion object {
        fun fromWire(value: String?): FieldServiceMeetingStatus? = entries.firstOrNull { it.wire == value }
    }
}

/**
 * What kind of meeting it is (plugin 0.1.219), in the order the headings are shown. Cart
 * Witnessing has no conductor and is never for the whole congregation: it is for one group, or
 * the groups of a repeating one take turns ([FieldServiceGroupTurns]).
 */
enum class FieldServiceMeetingType(val wire: String, val label: String) {
    MIDWEEK("midweek", "Midweek"),
    CART_WITNESSING("cart_witnessing", "Cart Witnessing"),
    AFTERNOON_WITNESSING("afternoon_witnessing", "Afternoon Witnessing"),
    ;

    companion object {
        fun fromWire(value: String?): FieldServiceMeetingType? = entries.firstOrNull { it.wire == value }
    }
}

/** How a repeating meeting repeats (plugin 0.1.219): every week, or once a month. */
enum class FieldServiceRepeat(val wire: String) {
    WEEKLY("weekly"),
    MONTHLY("monthly"),
    ;

    companion object {
        fun fromWire(value: String?): FieldServiceRepeat? = entries.firstOrNull { it.wire == value }
    }
}

/** What a dated meeting belongs to: nothing (a one-off), a weekly meeting or a monthly one. */
enum class FieldServiceMeetingRepeat(val wire: String) {
    ONCE("once"),
    WEEKLY("weekly"),
    MONTHLY("monthly"),
    ;

    companion object {
        fun fromWire(value: String?): FieldServiceMeetingRepeat? = entries.firstOrNull { it.wire == value }
    }
}

/** The weeks of the month a monthly meeting can be on: 1 first to 4 fourth, 5 last. */
const val MONTH_WEEK_FIRST = 1
const val MONTH_WEEK_LAST = 5

/** GET /field-service-meetings: what this phone's account may manage, from [from] to [to]. */
data class FieldServiceMeetingsBundle(
    /** The congregation's date. */
    val today: String,
    val from: String,
    val to: String,
    val canManageAllGroups: Boolean,
    /** The active groups this account may manage. */
    val groups: List<FieldServiceMeetingGroup>,
    val arrangements: List<FieldServiceArrangement>,
    /** Every meeting in the range, cancelled ones too, in date then time order. */
    val meetings: List<FieldServiceMeeting>,
    /** Elders and ministerial servants who may conduct, from any group. */
    val candidates: List<FieldServiceConductorCandidate>,
    /** WordPress knows Cart Witnessing meetings whose groups take turns; false before plugin 0.1.334. */
    val groupTurnsSupported: Boolean = false,
    /** The congregation's time of day ("HH:MM") on [today], when WordPress made this; null before plugin 0.1.334. */
    val now: String? = null,
)

data class FieldServiceMeetingGroup(val id: Int, val name: String)

/** The group id of a meeting for the whole congregation (plugin 0.1.207). */
const val WHOLE_CONGREGATION_GROUP_ID = 0
const val WHOLE_CONGREGATION_NAME = "Whole congregation"

/** How many brothers a conductor rotation has: at least 2, at most 12. */
const val MIN_ROTATION_CONDUCTORS = 2
const val MAX_ROTATION_CONDUCTORS = 12

/** How many groups can take turns at Cart Witnessing: at least 2, at most 12. */
const val MIN_GROUP_TURNS = 2
const val MAX_GROUP_TURNS = 12

/** The "Whole congregation" choice, offered first to an account that may manage every group. */
val WHOLE_CONGREGATION_GROUP = FieldServiceMeetingGroup(WHOLE_CONGREGATION_GROUP_ID, WHOLE_CONGREGATION_NAME)

/** One brother of a repeating meeting's rotation; [name] null when WordPress can no longer read him. */
data class FieldServiceRotationConductor(val participantId: String, val name: String?)

/**
 * The groups that take turns at a repeating Cart Witnessing meeting (plugin 0.1.334). WordPress
 * counts the turns and says who goes on each date: the app never works out a turn itself.
 */
data class FieldServiceGroupTurns(
    /** The first turn, never before the congregation's today: turns that are over are left behind. */
    val startDate: String,
    /** The active groups in order, from the one due on [startDate]. */
    val groups: List<FieldServiceMeetingGroup>,
    /** The next 13 dates (6 of a monthly meeting) from today, skipped ones too, whatever dates were asked for. */
    val dates: List<FieldServiceMeeting>,
)

/** Whether a date of a meeting whose groups take turns is skipped, and how. */
enum class FieldServiceTurnSkip(val wire: String) {
    NONE("none"),

    /** Cancelled by hand. */
    CANCELLED("cancelled"),

    /** By itself, because an event cancels that part of the week. Nothing is stored for the date. */
    SPECIAL_WEEK("special_week"),
    ;

    companion object {
        fun fromWire(value: String?): FieldServiceTurnSkip? = entries.firstOrNull { it.wire == value }
    }
}

/** A congregation event in the week of a date. */
data class FieldServiceTurnEvent(val type: String, val label: String)

/** One date of a meeting whose groups take turns. Who goes is the meeting's own group. */
data class FieldServiceGroupTurn(
    /** Whose turn it is, also when another group was [chosen] or the date is [skipped]. */
    val turnGroupId: Int,
    val turnGroupName: String,
    /** A group was chosen for this date only: the meeting's group is that one. */
    val chosen: Boolean,
    val skipped: FieldServiceTurnSkip,
    /** A skipped date's group goes on the next date; false when it misses its turn, and on a date that is held. */
    val movesOn: Boolean,
    /** An event cancels the meeting in this week, also when it is held anyway. */
    val specialWeek: Boolean,
    /** Every event of the week, whether it cancels the meeting or not. */
    val events: List<FieldServiceTurnEvent>,
)

/**
 * A repeating meeting: one each week on [weekday], or one each month on the [monthWeek]-th
 * [weekday] of the month.
 */
data class FieldServiceArrangement(
    val id: String,
    val rowVersion: Int,
    val groupId: Int,
    val groupName: String,
    /** ISO weekday: 1 is Monday, 7 is Sunday. */
    val weekday: Int,
    /** Site-local "HH:MM". */
    val startTime: String,
    val locationLabel: String,
    val conductorParticipantId: String?,
    val conductorName: String?,
    val zoomUrl: String?,
    val locationNotes: String?,
    /**
     * The brothers who take turns, in order, one each meeting (plugin 0.1.207); empty when one
     * brother ([conductorParticipantId]) or nobody conducts.
     */
    val conductorRotation: List<FieldServiceRotationConductor> = emptyList(),
    /** The date the first brother of [conductorRotation] conducts; null without a rotation. */
    val rotationStartDate: String? = null,
    /** Midweek before plugin 0.1.219. */
    val type: FieldServiceMeetingType = FieldServiceMeetingType.MIDWEEK,
    val repeat: FieldServiceRepeat = FieldServiceRepeat.WEEKLY,
    /** The week of the month of a monthly meeting (1 first to 4 fourth, 5 last); null for a weekly one. */
    val monthWeek: Int? = null,
    /**
     * The groups that take turns (plugin 0.1.334): [groupId] is then 0 and [groupName] says so.
     * Null on a meeting for one group or the whole congregation.
     */
    val groupTurns: FieldServiceGroupTurns? = null,
) {
    /** Its brothers take turns to conduct; its groups do when [groupsTakeTurns]. */
    val takesTurns: Boolean get() = conductorRotation.isNotEmpty()
    val groupsTakeTurns: Boolean get() = groupTurns != null
    val cart: Boolean get() = type == FieldServiceMeetingType.CART_WITNESSING
}

/**
 * One dated meeting: a repeating meeting's date ([arrangementId] set, [overrideId] null), a
 * repeating meeting's date with a stored change (both set), or a one-off (only [overrideId]).
 * [key] names it in lists; it is never sent.
 */
data class FieldServiceMeeting(
    val key: String,
    val arrangementId: String?,
    val overrideId: String?,
    /** The stored change's version; null while the date has none. */
    val rowVersion: Int?,
    val date: String,
    val status: FieldServiceMeetingStatus,
    val changed: Boolean,
    /**
     * Its stored change holds more than the status (time, place, group, conductor or
     * details). Restoring a cancelled date keeps those when true, and removes the stored
     * change (the repeating meeting comes back as it is now) when false.
     */
    val detailsChanged: Boolean,
    val groupId: Int,
    val groupName: String,
    val startTime: String,
    val locationLabel: String,
    val conductorParticipantId: String?,
    val conductorName: String?,
    val zoomUrl: String?,
    val locationNotes: String?,
    /** The conductor shown is the brother whose turn it is in the repeating meeting's rotation. */
    val conductorFromRotation: Boolean = false,
    /** The conductor is away on this date (before plugin 0.1.312 only one taking his turn): it needs another, chosen by hand. */
    val conductorAway: Boolean = false,
    /** Its repeating meeting's type, or a one-off's own; Midweek before plugin 0.1.219. */
    val type: FieldServiceMeetingType = FieldServiceMeetingType.MIDWEEK,
    /** Once for a one-off, else how its meeting repeats; weekly before plugin 0.1.219. */
    val repeat: FieldServiceMeetingRepeat =
        if (arrangementId == null) FieldServiceMeetingRepeat.ONCE else FieldServiceMeetingRepeat.WEEKLY,
    /** It has begun, by WordPress's clock, as the list was loaded; an older plugin than 0.1.312 does not say it. */
    val started: Boolean = false,
    /** Whose turn it is, on a date of a meeting whose groups take turns (plugin 0.1.334); null on every other. */
    val groupTurn: FieldServiceGroupTurn? = null,
) {
    val oneOff: Boolean get() = arrangementId == null
    val cancelled: Boolean get() = status == FieldServiceMeetingStatus.CANCELLED
    val cart: Boolean get() = type == FieldServiceMeetingType.CART_WITNESSING
    val monthly: Boolean get() = repeat == FieldServiceMeetingRepeat.MONTHLY
}

data class FieldServiceConductorCandidate(
    val id: String,
    val displayName: String,
    val groupId: Int?,
    val appointment: Appointment,
    val awayDates: Set<String> = emptySet(),
)

/**
 * PUT /field-service-meetings/arrangements. A new repeating meeting has no [id]; a change
 * names [id] and [rowVersion] and sends only the keys that changed (null keeps).
 */
data class FieldServiceArrangementSave(
    val id: String? = null,
    val rowVersion: Int? = null,
    val groupId: Int? = null,
    val weekday: Int? = null,
    val startTime: String? = null,
    val locationLabel: String? = null,
    val conductorParticipantId: Clearable? = null,
    val zoomUrl: Clearable? = null,
    val locationNotes: Clearable? = null,
    /**
     * The brothers who take turns, in order (null keeps; empty clears). Sending a rotation
     * clears [conductorParticipantId] on WordPress, and sending that clears the rotation.
     */
    val conductorRotation: List<String>? = null,
    /** The first turn's date, only with [conductorRotation]; absent, WordPress takes the next meeting. */
    val rotationStartDate: String? = null,
    /**
     * Sent for a new meeting only when it is not Midweek, and for a change only when it changed,
     * so a Midweek weekly meeting is saved by a plugin before 0.1.219 too (it refuses keys it
     * does not know).
     */
    val type: FieldServiceMeetingType? = null,
    /** Sent for a new meeting only when it is monthly, and for a change only when it changed. */
    val repeat: FieldServiceRepeat? = null,
    /** The week of the month ("1" to "5"); a null value clears it when a meeting goes back to weekly. */
    val monthWeek: Clearable? = null,
    /**
     * The groups that take turns, in order (null keeps; empty ends the turns, and then the save
     * names the one group). With a list [groupId] is 0 or unsaid.
     */
    val groupTurns: List<Int>? = null,
    /**
     * The first turn, only with [groupTurns]. A meeting that has turns already always says it: its
     * list may have moved on since the form was opened. Absent on another, WordPress takes the next date.
     */
    val groupTurnsStartDate: String? = null,
)

/**
 * PUT /field-service-meetings/dates: a stored change by [overrideId] and [rowVersion], a
 * repeating meeting's date by [arrangementId] and [date] (no stored change yet), or a new
 * one-off by [date] alone. Only the keys that change are sent (null keeps).
 */
data class FieldServiceDateSave(
    val overrideId: String? = null,
    val rowVersion: Int? = null,
    val arrangementId: String? = null,
    val date: String? = null,
    val status: FieldServiceMeetingStatus? = null,
    val groupId: Int? = null,
    val startTime: String? = null,
    val locationLabel: String? = null,
    val conductorParticipantId: Clearable? = null,
    val zoomUrl: Clearable? = null,
    val locationNotes: Clearable? = null,
    /** A one-off's type: sent for a new one only when it is not Midweek, else only when it changed. */
    val type: FieldServiceMeetingType? = null,
    /**
     * Only with a cancelled [status], on a date of a meeting whose groups take turns: true gives
     * the turn to the next date, false makes the group miss it.
     */
    val turnMovesOn: Boolean? = null,
    /**
     * Whose turn the date was as the person was shown it (never a chosen group), with every skip,
     * hold and undo where groups take turns: WordPress refuses the save once it is another group's.
     */
    val turnGroupId: Int? = null,
)

/** GET /assignments: a meeting for field service of the publisher's own group, or one he conducts. */
data class OwnFieldServiceMeeting(
    val key: String,
    val date: String,
    val cancelled: Boolean,
    val groupName: String,
    val startTime: String,
    val locationLabel: String,
    val conductorName: String?,
    val zoomUrl: String?,
    val locationNotes: String?,
    /** Null when WordPress does not say (before plugin 0.1.219) or names a type this app does not know. */
    val type: FieldServiceMeetingType? = null,
    /** The publisher himself conducts it, cancelled or not; false when WordPress does not say (before plugin 0.1.310). */
    val youConduct: Boolean = false,
    /** What a "Can't make it?" notice names: only on a meeting this brother conducts (plugin 0.1.312 and later). */
    val noticeTarget: String? = null,
)

enum class ShepherdingStatus(val wire: String, val label: String) {
    PLANNED("planned", "Planned"),
    COMPLETED("completed", "Completed"),
    POSTPONED("postponed", "Postponed"),
    CANCELLED("cancelled", "Cancelled"),
    ;

    companion object {
        fun fromWire(value: String?): ShepherdingStatus? = entries.firstOrNull { it.wire == value }
    }
}

/** GET /shepherding-calls, for a phone whose account holds clm_manage_shepherding. */
data class ShepherdingBundle(
    val today: String,
    val from: String,
    val to: String,
    val calls: List<ShepherdingCall>,
    /** Who can be visited: any publisher who has not left. */
    val households: List<ShepherdingHousehold>,
    /** Who can visit: active elders and ministerial servants. */
    val visitors: List<ShepherdingVisitorCandidate>,
    /** Coordinator only: active elders who are not Coordinator may view/add/edit but not delete. */
    val canDelete: Boolean = true,
)

/** One publisher visited on a shepherding call. */
data class ShepherdingCallHousehold(val participantId: String, val name: String)

/** A shepherding call. Its notes are private to those who manage the calls. */
data class ShepherdingCall(
    val id: String,
    val rowVersion: Int,
    val visitDate: String?,
    val status: ShepherdingStatus,
    val householdParticipantId: String,
    val householdName: String,
    val visitors: List<ShepherdingVisitor>,
    val notes: String?,
    val households: List<ShepherdingCallHousehold> =
        if (householdParticipantId.isNotEmpty()) {
            listOf(ShepherdingCallHousehold(householdParticipantId, householdName))
        } else {
            emptyList()
        },
) {
    override fun toString(): String =
        "ShepherdingCall(id=$id, rowVersion=$rowVersion, visitDate=$visitDate, status=$status, " +
            "households=${households.size}, visitors=${visitors.size}, notes=${if (notes == null) "none" else "<redacted>"})"
}

data class ShepherdingVisitor(
    val participantId: String,
    val name: String,
    /** Null when WordPress names an appointment this app doesn't know. */
    val appointment: Appointment?,
)

data class ShepherdingHousehold(
    val id: String,
    val displayName: String,
    val groupName: String?,
    val firstName: String = "",
    val lastName: String = "",
    val familyId: String? = null,
    val familyName: String? = null,
)

data class ShepherdingVisitorCandidate(val id: String, val displayName: String, val appointment: Appointment)

/** GET /shepherding-calls/overview (plugin 0.1.323): when each publisher was last visited. */
data class ShepherdingOverview(
    val today: String,
    /** Due when the last visit was more than this many months ago. */
    val dueAfterMonths: Int,
    /** For an elder who is not the Coordinator: he and anyone in his emergency family are not in [publishers]. */
    val ownFamilyLeftOut: Boolean,
    /** In WordPress's order: those due, those skipped, then the rest. */
    val publishers: List<ShepherdingLastVisit>,
    /** The last day of a skip made today; null from a plugin that knows no skips. */
    val skipUntil: String? = null,
)

data class ShepherdingLastVisit(
    val id: String,
    val displayName: String,
    val groupName: String?,
    /** Null when no visit is recorded, which never means that there was none. */
    val lastVisitDate: String?,
    /** Also true when no visit is recorded; false while skipped. */
    val due: Boolean,
    val visitPlanned: Boolean,
    /** Null for a planned call that is still Date TBD. */
    val plannedVisitDate: String?,
    /** The last day this publisher, who would be due, is skipped; null when not skipped. */
    val skippedUntil: String? = null,
)

/** PUT /shepherding-calls/skips/{id}: skip a publisher who is due, or undo that, by the day shown. */
data class ShepherdingSkip(val publisherId: String, val skip: Boolean, val skippedUntil: String)

/**
 * PUT /shepherding-calls. A new call has no [id]; a change names [id] and [rowVersion]
 * and sends only the keys that changed (null keeps). [visitDate] wraps null for Date TBD.
 */
data class ShepherdingCallSave(
    val id: String? = null,
    val rowVersion: Int? = null,
    val visitDate: Clearable? = null,
    val householdParticipantId: String? = null,
    val householdParticipantIds: List<String>? = null,
    val status: ShepherdingStatus? = null,
    val visitorParticipantIds: List<String>? = null,
    val notes: Clearable? = null,
) {
    override fun toString(): String =
        "ShepherdingCallSave(id=$id, rowVersion=$rowVersion, visitDate=$visitDate, status=$status, " +
            "households=${householdParticipantIds?.size}, visitors=${visitorParticipantIds?.size}, notes=${if (notes == null) "kept" else "<redacted>"})"
}

/** GET /assignments: a shepherding call this brother goes on. Never its notes. */
data class OwnShepherdingVisit(
    val id: String,
    val visitDate: String?,
    val status: ShepherdingStatus,
    val householdName: String,
    /** The other brothers going; empty when he goes alone. */
    val otherVisitors: List<String>,
)

/** Cadence choices for generating future Service Overseer group visits. */
enum class GroupVisitInterval(val wire: String, val label: String) {
    MONTHLY("monthly", "Monthly"),
    EVERY_2_WEEKS("every_2_weeks", "Every 2 weeks"),
    EVERY_3_WEEKS("every_3_weeks", "Every 3 weeks"),
    EVERY_4_WEEKS("every_4_weeks", "Every 4 weeks"),
    ;

    companion object {
        fun fromWire(value: String?): GroupVisitInterval? = entries.firstOrNull { it.wire == value }
    }
}

/** Pre-visit reminder audiences carried on GET /assignments groupVisits. */
enum class GroupVisitReminder(val wire: String) {
    GROUP_OVERSEER("group_overseer"),
    SECRETARY("secretary"),
    ;

    companion object {
        fun fromWire(value: String?): GroupVisitReminder? = entries.firstOrNull { it.wire == value }
    }
}

/** GET /group-visits, for a Coordinator or Service Overseer phone. */
data class GroupVisitsBundle(
    val today: String,
    val from: String,
    val to: String,
    val groups: List<FieldServiceMeetingGroup>,
    val visits: List<GroupVisit>,
)

/** One scheduled Service Overseer group visit. Notes are private to Coordinators and Service Overseers. */
data class GroupVisit(
    val id: String,
    val rowVersion: Int,
    val groupId: Int,
    val groupName: String,
    val startDate: String,
    val endDate: String,
    val status: ShepherdingStatus,
    val notes: String?,
) {
    override fun toString(): String =
        "GroupVisit(id=$id, rowVersion=$rowVersion, groupId=$groupId, startDate=$startDate, endDate=$endDate, " +
            "status=$status, notes=${if (notes == null) "none" else "<redacted>"})"
}

/** PUT /group-visits: create ([id] null) or update (with [id] and [rowVersion], only changed fields sent). */
data class GroupVisitSave(
    val id: String? = null,
    val rowVersion: Int? = null,
    val groupId: Int? = null,
    val startDate: String? = null,
    val endDate: String? = null,
    val status: ShepherdingStatus? = null,
    val notes: Clearable? = null,
) {
    override fun toString(): String =
        "GroupVisitSave(id=$id, rowVersion=$rowVersion, groupId=$groupId, startDate=$startDate, endDate=$endDate, " +
            "status=$status, notes=${if (notes == null) "kept" else "<redacted>"})"
}

/** POST /group-visits/generate: preview ([save] false) or persist ([save] true) a future visit rotation. */
data class GroupVisitGenerateRequest(
    val startDate: String,
    val interval: GroupVisitInterval = GroupVisitInterval.MONTHLY,
    val count: Int,
    val groupIds: List<Int>,
    val skipCongregationEvents: Boolean = true,
    val save: Boolean = false,
)

data class GeneratedGroupVisit(
    val groupId: Int,
    val groupName: String,
    val startDate: String,
    val endDate: String,
    val status: ShepherdingStatus,
)

data class SkippedCongregationEvent(
    val date: String,
    val label: String,
    val type: String,
)

data class GroupVisitGenerateResult(
    val saved: Boolean,
    val visits: List<GeneratedGroupVisit>,
    val skippedEvents: List<SkippedCongregationEvent>,
    /** Rotation slots left out because that group already has a planned or postponed visit then; empty before plugin 0.1.206's fix. */
    val alreadyPlanned: List<GeneratedGroupVisit> = emptyList(),
)

/** GET /assignments: an upcoming Service Overseer group visit on Overview. Never includes notes. */
data class OwnGroupVisit(
    val id: String,
    val groupId: Int,
    val groupName: String,
    val startDate: String,
    val endDate: String,
    val status: ShepherdingStatus,
    val forOwnGroup: Boolean,
    val reminders: List<GroupVisitReminder>,
)

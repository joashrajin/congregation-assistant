package za.org.congregationassistant.data

import java.time.LocalDate
import java.time.YearMonth
import java.util.Locale

enum class DeviceMode {
    PARTICIPANT,
    ADMIN;

    val wireValue: String
        get() = when (this) {
            PARTICIPANT -> "participant"
            ADMIN -> "admin"
        }

    companion object {
        fun fromWire(value: String): DeviceMode = when (value) {
            "participant" -> PARTICIPANT
            "admin" -> ADMIN
            else -> error("Unsupported device mode")
        }
    }
}

enum class AppRole {
    PARTICIPANT,
    ADMINISTRATOR,
    COORDINATOR,
    SERVICE_OVERSEER,
    SECRETARY,
    GROUP_OVERSEER,
    UNKNOWN;

    companion object {
        fun fromWire(
            mode: DeviceMode,
            wpRole: String?,
            isAdministrator: Boolean,
        ): AppRole {
            if (mode == DeviceMode.PARTICIPANT) return PARTICIPANT
            return when (wpRole) {
                "clm_coordinator" -> COORDINATOR
                "clm_service_overseer" -> SERVICE_OVERSEER
                "clm_secretary" -> SECRETARY
                "clm_group_overseer" -> GROUP_OVERSEER
                null -> if (isAdministrator) ADMINISTRATOR else UNKNOWN
                else -> UNKNOWN
            }
        }
    }
}

fun appRoleLabel(role: AppRole): String = when (role) {
    AppRole.PARTICIPANT -> "Participant"
    AppRole.ADMINISTRATOR -> "Administrator"
    AppRole.COORDINATOR -> "Coordinator"
    AppRole.SERVICE_OVERSEER -> "Service Overseer"
    AppRole.SECRETARY -> "Secretary"
    AppRole.GROUP_OVERSEER -> "Group Overseer"
    AppRole.UNKNOWN -> "WordPress account"
}

data class MobileSession(
    val server: String,
    val deviceId: String,
    val mode: DeviceMode,
    val scopes: List<String>,
    val accessToken: String,
    val accessExpiresAt: String,
    val refreshToken: String,
    val refreshExpiresAt: String,
) {
    override fun toString(): String =
        "MobileSession(server=$server, deviceId=$deviceId, mode=$mode, scopes=$scopes, " +
            "accessToken=<redacted>, accessExpiresAt=$accessExpiresAt, " +
            "refreshToken=<redacted>, refreshExpiresAt=$refreshExpiresAt)"
}

data class PairingDetails(
    val server: String,
    val pairingCode: String,
    val mode: DeviceMode,
    val contractVersion: Int = 2,
) {
    override fun toString(): String =
        "PairingDetails(server=$server, pairingCode=<redacted>, " +
            "mode=$mode, contractVersion=$contractVersion)"
}

/**
 * What a connect link or code connects as. Since plugin 0.1.230 WordPress decides it from the
 * person, never the phone: an administrator's is for a publisher linked to the WordPress
 * account of the Coordinator, the Secretary, the Service Overseer or a Group Overseer who
 * coordinates public talks (role label Group Overseer), and connects with that account's
 * administrator access; everyone else's, every other Group Overseer's included, is a
 * publisher's. The app only shows it.
 */
enum class ConnectKind(val wire: String?) {
    PUBLISHER("publisher"),
    ADMINISTRATOR("administrator"),

    /** A kind from a newer plugin: listed (and revoked) like the others, but not named. */
    OTHER(null);

    companion object {
        /**
         * Plugins before 0.1.230 make only publisher links and don't say so: a missing kind is
         * [PUBLISHER]. One this app doesn't know is [OTHER], so the rest of the list still shows.
         */
        fun fromWire(value: Any?): ConnectKind = when (value) {
            null -> PUBLISHER
            is String -> entries.firstOrNull { it.wire == value } ?: OTHER
            else -> OTHER
        }
    }
}

/** Someone a connect link can be made for. */
data class ConnectLinkPerson(
    val id: String,
    val displayName: String,
    val groupLabel: String,
    /** What a link or code made for them connects as, as WordPress says (plugin 0.1.230). */
    val kind: ConnectKind = ConnectKind.PUBLISHER,
    /** An administrator's congregation role, as WordPress names it ("Secretary"); null for anyone else. */
    val roleLabel: String? = null,
    /**
     * Whether this phone may make one for them. WordPress says no for another administrator on
     * a phone that isn't the Coordinator's, and refuses such a request whatever the phone shows.
     */
    val available: Boolean = true,
    /** Why not, in WordPress's words, when not [available]; null when it gave none. */
    val reason: String? = null,
)

enum class ConnectLinkStatus(val wire: String) {
    WAITING("waiting"),
    USED("used"),
    EXPIRED("expired"),
    REVOKED("revoked");

    companion object {
        fun fromWire(value: String): ConnectLinkStatus =
            entries.firstOrNull { it.wire == value } ?: throw IllegalArgumentException("Invalid connect link status")
    }
}

/** Which app a connect link or code is for. */
enum class ConnectClientType(val wire: String?) {
    /** A connect link: opened on an Android phone, or a publisher's pasted in the web app. */
    ANDROID("android"),

    /** A one-time code for the iPhone/iPad web app (plugin 0.1.230 and later). */
    WEB("web"),

    /** A kind from a newer plugin: listed and revoked like the others, but not named. */
    OTHER(null);

    companion object {
        /**
         * Plugins before 0.1.230 make only Android links and don't say so: a missing type is
         * [ANDROID]. One this app doesn't know is [OTHER], so the rest of the list still shows.
         */
        fun fromWire(value: Any?): ConnectClientType = when (value) {
            null -> ANDROID
            is String -> entries.firstOrNull { it.wire == value } ?: OTHER
            else -> OTHER
        }
    }
}

/** A connect link as WordPress lists it: who it is for and what became of it, never the link itself. */
data class ConnectLink(
    val id: String,
    val participantId: String,
    val participantName: String,
    val groupLabel: String,
    val createdByName: String?,
    /** "yyyy-MM-dd HH:mm:ss" UTC, like the other times WordPress sends. */
    val createdAt: String,
    val expiresAt: String,
    val usedAt: String?,
    val revokedAt: String?,
    val revokedByName: String?,
    val status: ConnectLinkStatus,
    /** A link for the Android app or, from plugin 0.1.230, a code for the iPhone/iPad web app. */
    val clientType: ConnectClientType = ConnectClientType.ANDROID,
    /** A publisher's or, from plugin 0.1.230, an administrator's. */
    val kind: ConnectKind = ConnectKind.PUBLISHER,
    /** An administrator's congregation role ("Secretary"); null for anyone else. */
    val roleLabel: String? = null,
)

data class ConnectLinkOverview(
    val people: List<ConnectLinkPerson>,
    val links: List<ConnectLink>,
    /**
     * Whether the site can serve the iPhone/iPad web app, so this phone may make codes for it
     * (plugin 0.1.230 and later). False from an older plugin, which is never sent a code request.
     */
    val webCodes: Boolean = false,
    /**
     * Whether WordPress decides from the person whether a new link or code is a publisher's or
     * an administrator's (plugin 0.1.230 and later, whose list says webCodes, true or false). The
     * phone then names the device in every request (clientType). An older plugin refuses that
     * key and makes publisher links only, so it is sent the participant alone.
     */
    val decidesKind: Boolean = false,
)

/** A link WordPress has just made. The address is shown and shared once, then forgotten. */
data class CreatedConnectLink(
    val id: String,
    val url: String,
    val expiresAt: String,
    val participantName: String,
    /** What WordPress made it as: an administrator link carries `m=a` and pairs in administrator mode. */
    val kind: ConnectKind = ConnectKind.PUBLISHER,
    /** An administrator's congregation role ("Secretary"); null for a publisher's link. */
    val roleLabel: String? = null,
) {
    override fun toString(): String =
        "CreatedConnectLink(id=$id, url=<redacted>, expiresAt=$expiresAt, participantName=<redacted>, " +
            "kind=$kind, roleLabel=$roleLabel)"
}

/**
 * A one-time code for the iPhone/iPad web app WordPress has just made (plugin 0.1.230). Like a
 * new link, it is shown and shared once, then forgotten. The person enters it in the web app
 * they install from [appUrl]: a link can't carry it there, as iOS keeps a Home Screen web app's
 * storage apart from Safari's.
 */
data class CreatedWebCode(
    val id: String,
    /** The 12-character code, without dashes. */
    val code: String,
    /** The site's web app address, on the site this phone is connected to. */
    val appUrl: String,
    val expiresAt: String,
    val participantName: String,
    /**
     * What WordPress made it as. The web app tries a publisher's connection, then an
     * administrator's, with the same code, so a code carries no marker of its own.
     */
    val kind: ConnectKind = ConnectKind.PUBLISHER,
    /** An administrator's congregation role ("Secretary"); null for a publisher's code. */
    val roleLabel: String? = null,
) {
    /** "XXXX-XXXX-XXXX", as WordPress and the web app show it. */
    val groupedCode: String
        get() = code.chunked(WEB_CODE_GROUP).joinToString("-")

    override fun toString(): String =
        "CreatedWebCode(id=$id, code=<redacted>, appUrl=$appUrl, expiresAt=$expiresAt, participantName=<redacted>, " +
            "kind=$kind, roleLabel=$roleLabel)"

    private companion object {
        const val WEB_CODE_GROUP = 4
    }
}

data class ParticipantIdentity(
    val id: String?,
    val displayName: String?,
)

data class DeviceProfile(
    val deviceId: String,
    val mode: DeviceMode,
    val scopes: List<String>,
    val participant: ParticipantIdentity,
    val accessExpiresAt: String,
    val refreshExpiresAt: String,
    val wpRole: String? = null,
    val wpRoleLabel: String? = null,
    val isAdministrator: Boolean = false,
    val canViewAttendance: Boolean = false,
    val canEditAttendance: Boolean = false,
    /**
     * From plugin 0.1.307: a hall attendant or sound operator without fuller access may enter
     * the counts of these days' meetings. WordPress checks it again on every request.
     */
    val attendanceEntry: AttendanceEntryDays? = null,
    val canManageShepherding: Boolean = false,
    /**
     * From plugin 0.1.226: the groups this publisher leads as overseer or assistant, on a
     * publisher phone only. Null when he leads none, on an administrator phone, from an older
     * plugin, or when WordPress's answer could not be read. WordPress checks it again on every request.
     */
    val groupLeader: GroupLeaderAccess? = null,
    /**
     * From plugin 0.1.239: the congregation's privacy notice, only while it is switched on and
     * this phone's person has not yet said he read the current revision. Null in every other
     * case, from an older plugin, or when WordPress's answer could not be read.
     */
    val privacyNotice: PrivacyNotice? = null,
    /**
     * From plugin 0.1.336: the congregation asks its families to look at their emergency
     * information, and this family has not answered yet. Only for the family's primary contact
     * and whoever sends its reports. Null in every other case and from an older plugin.
     */
    val emergencyInfoRequest: EmergencyInfoRequest? = null,
    /**
     * From plugin 0.1.240: this phone's publisher is a current regular pioneer, so the Field
     * service page offers Pioneer hours. False in every other case and from an older plugin.
     * An auxiliary pioneer is told with [pioneerHoursAuxiliary] instead.
     */
    val pioneerHours: Boolean = false,
    /** From plugin 0.1.290: this publisher may see, ask for and return cards of their own. */
    val personalTerritories: Boolean = false,
    /** From plugin 0.1.308: this publisher is approved for public witnessing, so may book shifts. */
    val publicWitnessing: Boolean = false,
    /** From plugin 0.1.346: this device's publisher is on a maintenance task card or manages maintenance. */
    val maintenance: Boolean = false,
    /**
     * From plugin 0.1.269: this phone's publisher is not a regular pioneer but has months he is
     * (or was) approved to auxiliary pioneer in, so the Field service page offers Pioneer hours
     * for those months. WordPress never sends it together with [pioneerHours]. False in every
     * other case and from an older plugin.
     */
    val pioneerHoursAuxiliary: Boolean = false,
    /**
     * This phone's publisher is a special pioneer or a field missionary, so the Field service
     * page offers Pioneer hours with totals and no goal. Never together with the two above.
     * False in every other case and from an older plugin.
     */
    val pioneerHoursTotals: Boolean = false,
    /**
     * From plugin 0.1.240: an administrator phone whose account is exactly the Coordinator, the
     * Secretary or the Service Overseer, which answers auxiliary pioneer applications in
     * Requests. WordPress checks the account again on every request.
     */
    val canDecideAuxiliaryPioneer: Boolean = false,
    val appRole: AppRole = AppRole.fromWire(mode, wpRole, isAdministrator),
)

/**
 * The privacy notice the secretary wrote in WordPress, as GET /me carries it. [text] is plain
 * text with line breaks; [buttonLabel] is the one button's wording. It is a notice that was
 * read: tapping the button records only that, for the person and all his devices.
 */
data class PrivacyNotice(
    val revision: Int,
    val text: String,
    val buttonLabel: String,
)

/** What WordPress answered when this phone said its person read the privacy notice. */
enum class PrivacyNoticeAnswer {
    /** Recorded (or already recorded) for this revision. */
    ACKNOWLEDGED,

    /** The notice was changed or switched off meanwhile: GET /me says what to show now. */
    CHANGED,
}

/** One group a publisher leads, as GET /me names it. [role] is "overseer" or "assistant". */
data class LedGroup(
    val id: Int,
    val label: String,
    val role: String,
)

/**
 * What a group's overseer or assistant overseer may do with its field-service reports on his
 * publisher phone: read the month and share its PDF ([canReadReports]), and fill in a report
 * only for a publisher who has none saved ([canEnterMissingReports]).
 */
data class GroupLeaderAccess(
    val groups: List<LedGroup>,
    val canReadReports: Boolean,
    val canEnterMissingReports: Boolean,
)

data class Schedule(
    val from: String,
    val to: String,
    val weeks: List<MeetingWeek>,
    val serviceAssignments: List<ServiceAssignment>,
    val publicTalks: List<PublicTalk>,
    val contractVersion: Int = 1,
    val terminology: ScheduleTerminology = ScheduleTerminology(),
    val supportRoles: Map<String, ConfiguredSupportRole> = emptyMap(),
    val serviceKinds: Map<String, ConfiguredScheduleKind> = emptyMap(),
    /**
     * What the weekends have besides their public talk, soonest first: the circuit overseer's
     * programme and who conducts the Watchtower study. Empty from a plugin before 0.1.325.
     */
    val weekends: List<WeekendMeeting> = emptyList(),
    val canManagePublicTalks: Boolean = false,
    /** Whether this phone may share the talk schedule PDF; false from a plugin older than 0.1.182. */
    val canExportPublicTalks: Boolean = false,
    /** Whether the public talk programme (outlines, speakers, auto-fill) is there; false before plugin 0.1.201. */
    val canManagePublicTalkProgramme: Boolean = false,
    /**
     * The groups a talk's hospitality can be limited to, for a phone that manages public
     * talks (its edit screens); null from a plugin older than 0.1.192, or for other phones.
     */
    val hospitalityGroupChoices: List<HospitalityGroup>? = null,
    val siteToday: String? = null,
    val siteTimezone: String? = null,
    val congregationName: String? = null,
    /**
     * Open "can't do this part" notices for the kinds of part this phone's account
     * schedules. Null from a plugin older than 0.1.177, or for an account that
     * schedules none of them.
     */
    val publisherNotices: List<PublisherNotice>? = null,
    /**
     * Whether this phone may manage meetings for field service (More > Field service meetings):
     * it has field-service:write and its account manages at least one active group. False
     * before plugin 0.1.204.
     */
    val canManageFieldServiceMeetings: Boolean = false,
    /** Whether this phone's account manages shepherding calls; false before plugin 0.1.204. */
    val canManageShepherding: Boolean = false,
    /** Whether this phone's account schedules Service Overseer group visits; false before plugin 0.1.206. */
    val canManageGroupVisits: Boolean = false,
    /** Public non-sensitive congregation special events in the schedule range; empty before plugin 0.1.234. */
    val specialEvents: List<PublicSpecialEvent> = emptyList(),
    /** Whether this phone's Coordinator account manages special events; false before plugin 0.1.234. */
    val canManageSpecialEvents: Boolean = false,
    /**
     * Whether this phone's account (exactly the Coordinator, the Secretary or the Service
     * Overseer) answers auxiliary pioneer applications in Requests; false before plugin 0.1.240.
     */
    val canDecideAuxiliaryPioneer: Boolean = false,
    /** How many applications wait for an answer, for such a phone; null when WordPress did not say. */
    val auxiliaryPioneerOpenCount: Int? = null,
    /**
     * The months of each schedule that are not published yet, for everyone: an empty place in one
     * says so. Empty before plugin 0.1.329, which published every name at once.
     */
    val unpublishedMonths: Map<DraftKind, Set<YearMonth>> = emptyMap(),
    /**
     * One summary for each month and each schedule this account plans, also when nothing waits.
     * Null for everyone else, who is sent no name that waits, and before plugin 0.1.329.
     */
    val drafts: List<ScheduleDraft>? = null,
)

/**
 * The numbers behind "Needs you" and More on an administrator phone (GET /overview/admin): never
 * a name or an ID. A block is null when WordPress left it out, because this account may not have
 * it or because it could not be read just then, so null is unknown and never zero.
 */
data class AdminOverview(
    val reports: AdminOverviewReports? = null,
    val attendance: AdminOverviewAttendance? = null,
    /** How many notices this person's Notice board shows now. */
    val noticesShowing: Int? = null,
    /** How many elders' notices wait for approval; only for the Coordinator and Secretary, from plugin 0.1.322. */
    val noticesWaiting: Int? = null,
)

/** The field service reports of the month now due, for the active publishers of the account's groups. */
data class AdminOverviewReports(
    val month: Int,
    val year: Int,
    val received: Int,
    val expected: Int,
) {
    val missing: Int get() = expected - received
}

/** The meetings since the 1st of last month whose attendance can still be entered. */
data class AdminOverviewAttendance(
    val toEnter: Int,
    /** The latest of them; null when there is none. */
    val latestDate: LocalDate?,
    /** The Monday of its week, which the Attendance page opens on; null when there is none. */
    val latestWeekStart: LocalDate?,
)

/** A publisher said in the app that they can't do one of their parts. */
data class PublisherNotice(
    val id: String,
    /** midweek, support, service or public_talk. */
    val kind: String,
    /** The part, as the publisher's Overview names it: meeting:{id}, support:{id}:{meeting}, service:{id} or talk:{id}:{role}. */
    val target: String,
    val date: String,
    val participantName: String,
    val part: String,
    val role: String,
    /** Optional; empty when none was given. */
    val reason: String,
    /** When it was sent, ISO 8601 UTC ("2030-01-07T09:00:00Z"); null if WordPress didn't say. */
    val sentAt: String? = null,
)

/**
 * More > Requests on an administrator phone: the open notices for the kinds of part its
 * account schedules (the same list the schedule carries) and those marked handled lately.
 */
data class PublisherRequests(
    /** The kinds of part this phone's account schedules now: midweek, support, service, public_talk. */
    val kinds: List<String>,
    /** How many days a handled notice stays in [handled]. */
    val handledDays: Int,
    val open: List<PublisherNotice>,
    /** Most recently handled first. */
    val handled: List<HandledNotice>,
)

/** A notice someone who schedules the part marked handled. Its reason is no longer sent. */
data class HandledNotice(
    val id: String,
    val kind: String,
    val target: String,
    val date: String,
    val participantName: String,
    /** Empty when the part was removed since; the app names its kind instead. */
    val part: String,
    val role: String,
    /** ISO 8601 UTC. */
    val handledAt: String,
    /** Who marked it handled, when WordPress still knows the account. */
    val handledByName: String?,
)

/** How WordPress's Mobile App page describes a connection. */
enum class AppConnectionStatus(val wire: String) {
    CONNECTED("connected"),

    /** WordPress shows "Needs attention": unexpired, but its person or account changed. */
    NEEDS_ATTENTION("inactive"),
    EXPIRED("expired"),
    DISCONNECTED("revoked");

    companion object {
        fun fromWire(value: String): AppConnectionStatus =
            entries.firstOrNull { it.wire == value } ?: throw IllegalArgumentException("Invalid connection status")
    }
}

/**
 * One phone or web app connected to the congregation's site, as WordPress's Mobile App
 * page lists it for this phone's account (More > Connect). Never its keys or scopes.
 */
data class AppConnection(
    val id: String,
    /** Paired as an administrator phone or web app (a WordPress account), else a publisher's. */
    val administrator: Boolean,
    /** The iPhone/iPad (or any browser's) web app, else the Android app. */
    val web: Boolean,
    /** The name the phone reported, such as "Pixel 8"; may be empty. */
    val deviceName: String,
    /** The publisher it connects as, or an administrator's linked publisher. */
    val participantName: String?,
    /** The WordPress account behind an administrator connection. */
    val ownerName: String?,
    /** Who paired an administrator connection for its owner, when that was someone else. */
    val pairedByName: String?,
    /** "yyyy-MM-dd HH:mm:ss" UTC; null when it was never used. */
    val lastSeenAt: String?,
    val status: AppConnectionStatus,
    /** This very phone: it is disconnected from Settings, never from the list. */
    val thisDevice: Boolean,
)

data class AppConnections(val devices: List<AppConnection>)

data class ScheduleTerminology(
    val midweekMeetingDay: String = "",
    val midweekMeetingDayLabel: String = "",
    val midweekMeetingLabel: String = "Midweek meeting",
    val weekendMeetingDay: String = "",
    val weekendMeetingDayLabel: String = "",
    val weekendMeetingLabel: String = "Weekend meeting",
    val publicTalkLabel: String = "Public talk",
)

data class ConfiguredSupportRole(
    val label: String,
    val enabled: Boolean,
    val meetingScope: String,
)

data class ConfiguredScheduleKind(
    val label: String,
    val enabled: Boolean,
)

data class MeetingWeek(
    val id: String,
    val weekDate: String,
    val bibleReading: String,
    val meetingDate: String,
    val sundayDate: String,
    val cancelled: Boolean,
    val rowVersion: String,
    val parts: List<MeetingPart>,
    val supportAssignments: List<SupportAssignment>,
    val nominalMeetingDate: String = meetingDate,
    val circuitVisit: Boolean = false,
    val rescheduled: Boolean = false,
    val readOnly: Boolean = false,
    val canEdit: Boolean = !cancelled,
    val canClear: Boolean = true,
    val actionReasonCode: String? = null,
    val actionReason: String? = null,
    val weekendDate: String = sundayDate,
    val scheduleMonth: String? = null,
    val archived: Boolean = false,
    /** WordPress "Weekly assignment message" text; null unless this device may copy it. */
    val supportCopy: SupportCopy? = null,
    /** Server-formatted S-89 student assignment slips; empty unless this device may distribute them. */
    val studentSlips: List<StudentSlip> = emptyList(),
    /** The support roster's own rules for this week, as the server sent them; null before plugin 0.1.191. */
    val supportPolicy: SupportPolicy? = null,
    /** "midweek" or "weekend" when only that meeting is cancelled (since schema 1.0.85); [cancelled] is both. */
    val cancelledMeeting: String? = null,
) {
    /** Whether [meeting], "midweek" or "weekend", is cancelled this week. */
    fun cancels(meeting: String): Boolean = cancelled || cancelledMeeting == meeting

    /**
     * What this phone may do to the week's support team: the server's [supportPolicy], or, from an
     * older plugin, the meeting week's rules, as the app always followed. Worked out on each read,
     * so a copy with other meeting rules never keeps a stale answer.
     */
    val effectiveSupportPolicy: SupportPolicy
        get() = supportPolicy ?: SupportPolicy.followingMeetingWeek(canEdit, canClear, cancelled, archived)
}

/**
 * What this phone may do to a week's support team. The support roster archives its months and
 * gives its rights apart from the meeting programme, so a week's support can be open while its
 * schedule month is archived, or the other way round.
 */
data class SupportPolicy(
    /** Fill an empty role, or give a role to someone else. */
    val canEdit: Boolean,
    /** Take a role from its holder: still possible in a cancelled week, as in WordPress. */
    val canClear: Boolean,
    val actionReasonCode: String? = null,
    val actionReason: String? = null,
) {
    companion object {
        /** An older plugin's week: support was changed, or cleared, only while the meeting week could be. */
        fun followingMeetingWeek(
            canEdit: Boolean,
            canClear: Boolean,
            cancelled: Boolean,
            archived: Boolean,
        ): SupportPolicy {
            val editable = canEdit && !cancelled && !archived
            return SupportPolicy(canEdit = editable, canClear = editable && canClear)
        }
    }
}

/** The server-built weekly support message, one block per WordPress digest section. */
data class SupportCopy(
    val sections: List<SupportCopySection>,
    val message: String,
    val complete: Boolean,
)

/** One server-formatted S-89 student assignment slip for copy or single-page PDF share. */
data class StudentSlip(
    val weekId: String,
    val partId: String,
    val partNumber: Int,
    val title: String,
    val classroom: String,
    val classroomLabel: String,
    val studentName: String,
    val assistantName: String? = null,
    val month: Int,
    val year: Int,
    val message: String,
    /** What the slip said when the schedule was read, for WordPress to compare; null from an older plugin. */
    val fingerprint: String? = null,
)

data class SupportCopySection(
    val key: String,
    val label: String,
    val message: String,
    val assigned: Int,
    val total: Int,
)

data class MeetingPart(
    val id: String,
    val section: String,
    val partNumber: Int,
    val title: String,
    val duration: Int?,
    val partType: String,
    val songNumber: Int?,
    val startTimeOverride: String?,
    val assignments: List<PartAssignment>,
    val assignmentSlots: List<AssignmentSlot> = assignments.map { assignment ->
        AssignmentSlot(
            role = assignment.role,
            assignment = assignment,
            canChange = true,
            canClear = true,
            classroom = assignment.classroom,
        )
    },
    val externalSpeakerName: String? = null,
    val circuitVisitRole: String? = null,
    /**
     * Another overseer handles the part, so nobody is chosen for it here. Go by this, not by the
     * slots' reason part_delegated, which an account that may only look is not sent.
     */
    val delegated: Boolean = false,
)

data class PartAssignment(
    val id: String,
    val role: String,
    val participantId: String,
    val displayName: String,
    val classroom: String = "main",
    /** The name waits to be published; only whoever plans a schedule is sent such a name. */
    val draft: Boolean = false,
)

data class AssignmentSlot(
    val role: String,
    val assignment: PartAssignment?,
    val canChange: Boolean,
    val canClear: Boolean,
    val actionReasonCode: String? = null,
    val actionReason: String? = null,
    val classroom: String = "main",
)

fun classroomLabel(classroom: String): String = when (classroom) {
    "aux_1" -> "Auxiliary classroom 1"
    "aux_2" -> "Auxiliary classroom 2"
    else -> "Main hall"
}

/**
 * What one person's assignment is called. An auxiliary classroom's counselor is stored on the
 * chairman part, whose title is not what he does (as WordPress titles his own assignment).
 */
internal fun assignmentTitle(role: String, partTitle: String): String =
    if (role == "counselor") "Auxiliary Classroom Counselor" else partTitle

data class SupportAssignment(
    val id: String,
    val role: String,
    val participantId: String,
    val displayName: String,
    val roleLabel: String = role,
    val meetingScope: String = "both",
    /**
     * Whether the role can still take a new name: one disabled or removed in WordPress's settings
     * can only be cleared, as on its Support Roster page. True from a plugin before 0.1.191.
     */
    val roleEnabled: Boolean = true,
    /** The name waits to be published ([PartAssignment.draft]). */
    val draft: Boolean = false,
)

data class ServiceAssignment(
    val id: String,
    val kind: String,
    val slotKey: String,
    val date: String,
    val groupId: Int,
    val groupLabel: String,
    val participantId: String?,
    val participantName: String?,
    val version: Int,
    val canEdit: Boolean,
    val needsReview: Boolean,
    val kindLabel: String = kind,
    val kindEnabled: Boolean = true,
    val ownerMonth: String? = null,
    val ownerArchived: Boolean = false,
    val readOnly: Boolean = false,
    val canClear: Boolean = true,
    val actionReasonCode: String? = null,
    val actionReason: String? = null,
    val expectedToken: String? = null,
    /** The name, or the group, waits to be published ([PartAssignment.draft]). */
    val draft: Boolean = false,
)

data class PublicTalk(
    val id: String,
    val date: String,
    val talkNumber: Int?,
    val title: String,
    val speakerName: String,
    val isLocal: Boolean,
    val speakerParticipantId: String?,
    val chairmanParticipantId: String?,
    val chairmanName: String?,
    val watchtowerReaderParticipantId: String?,
    val watchtowerReaderName: String?,
    val songNumber: Int?,
    val status: String,
    val rowVersion: Int,
    val actionStateValid: Boolean = true,
    /** Null from a server older than plugin 0.1.152, which has no hospitality offers. */
    val hospitality: PublicTalkHospitality? = null,
    /** Sent only to phones that manage public talks, for the edit screen. */
    val speakerCongregation: String? = null,
    val hasMedia: Boolean? = null,
    val speakerStays: Boolean? = null,
    /**
     * The groups named for hospitality, as stored, for the edit screen; the screen offers
     * only those still among [Schedule.hospitalityGroupChoices]. Null from a plugin older
     * than 0.1.192, or for a phone that doesn't manage public talks.
     */
    val hospitalityGroupIds: List<Int>? = null,
    /** Assigned hospitality host participant ID, sent only to phones that manage public talks. */
    val hospitalityHostId: String? = null,
    /**
     * An event cancels that weekend's meeting, so the talk does not take place. Only a phone that
     * manages public talks still has it in its schedule, so that it can be moved.
     */
    val weekendCancelled: Boolean = false,
    /**
     * The circuit overseer's visit takes this talk's place, so it has to be moved. Only a phone
     * that manages public talks still has it: the others are sent the circuit overseer's talk.
     */
    val displacedByVisit: Boolean = false,
    /** What of the talk waits to be published ([PartAssignment.draft]); its names are here. */
    val draftRoles: Set<DraftTalkRole> = emptySet(),
    /** The empty places of the talk that this phone is to call not published, not unassigned ([hidesNames]). */
    val notPublished: Set<DraftTalkRole> = emptySet(),
)

/** A weekend meeting, for what it has besides its public talk; one that is cancelled is not in the list. */
data class WeekendMeeting(
    val date: String,
    /** Null in a week without a circuit overseer's visit. */
    val circuitVisit: CircuitVisitWeekend?,
    /** Null while the congregation has no Watchtower conductor, or none is named to this phone. */
    val conductor: WatchtowerConductor?,
)

/** The weekend programme of a circuit overseer's visit, as it was typed under Special events. */
data class CircuitVisitWeekend(
    val eventId: String,
    val overseerName: String?,
    val publicTalkTitle: String?,
    val concludingTalkTitle: String?,
    val closingSongNumber: Int?,
    val watchtowerMinutes: Int = 30,
)

/** Who conducts the Watchtower study on one weekend. */
data class WatchtowerConductor(
    val participantId: String?,
    val name: String?,
    /** The regular conductor of Settings, and not a brother chosen for this weekend. */
    val regular: Boolean = true,
    /** "Conductor needed", and why: only for a phone that manages public talks, and so is [version]. */
    val needed: Boolean = false,
    val reason: String? = null,
    val version: String? = null,
    /** The brother chosen for this weekend waits to be published ([PartAssignment.draft]). */
    val draft: Boolean = false,
)

/** Who may conduct on one weekend, with who does now. */
data class ConductorChoices(
    val conductor: WatchtowerConductor?,
    val candidates: List<Candidate>,
)

/** A group, as a talk's hospitality names it. */
data class HospitalityGroup(val id: Int, val label: String)

/**
 * Taking a visiting speaker for coffee or a meal. One host per talk: the
 * first offer wins, and the host can withdraw, which reopens it.
 */
data class PublicTalkHospitality(
    /** An upcoming visiting talk this phone's publisher may offer for. */
    val canOffer: Boolean,
    /** Someone has offered. */
    val arranged: Boolean,
    /** This phone's publisher is the host. */
    val mine: Boolean,
    /** Who offered, for phones that manage public talks only. */
    val hostName: String? = null,
    /**
     * WordPress shows this phone who offers (it manages public talks): a talk without an
     * offer yet says so. Only such phones receive the hostName key, even when it is null.
     */
    val hostShown: Boolean = false,
    /**
     * The groups whose publishers may offer, in display order (since plugin 0.1.192);
     * empty when anyone may. A publisher of another group is told who instead of the offer.
     */
    val groups: List<HospitalityGroup> = emptyList(),
)

/** A public-talk detail change from an administrator phone. */
data class PublicTalkDetailsRequest(
    val talkId: String,
    val talkNumber: Int?,
    val title: String,
    val songNumber: Int?,
    /** Null leaves the speaker alone; set to enter a visiting speaker by hand. */
    val visitingSpeaker: VisitingSpeaker?,
    val hasMedia: Boolean,
    val speakerStays: Boolean,
    val expectedVersion: Int,
    /** Which groups may offer hospitality (none: anyone); null leaves them as they are. */
    val hospitalityGroupIds: List<Int>? = null,
    /** Coordinator-selected hospitality host ID, or null to clear when [updateHospitalityHost] is true. */
    val hospitalityHostId: String? = null,
    /** True when the coordinator changed or cleared the hospitality host; false omits the field for older plugins. */
    val updateHospitalityHost: Boolean = false,
)

data class VisitingSpeaker(val name: String, val congregation: String)

/** Delete a talk at the version this phone showed; WordPress keeps a talk changed since then. */
data class PublicTalkDeleteRequest(
    val talkId: String,
    val expectedVersion: Int,
)

/**
 * A new public talk from an administrator phone. A local speaker is chosen
 * afterwards in the schedule; a visiting speaker is entered here.
 */
data class PublicTalkCreateRequest(
    /** The talk's date, "yyyy-MM-dd". */
    val date: String,
    val talkNumber: Int?,
    val title: String,
    val songNumber: Int?,
    /** The local speaker; null when [visitingSpeaker] is given. */
    val speakerParticipantId: String?,
    /** Null for a local speaker. */
    val visitingSpeaker: VisitingSpeaker?,
    val hasMedia: Boolean,
    val speakerStays: Boolean,
    /** The Sunday chairman and Watchtower reader, if already known. */
    val chairmanParticipantId: String? = null,
    val watchtowerReaderParticipantId: String? = null,
    /** A visiting speaker's talk: which groups may offer hospitality (none: anyone); null isn't sent. */
    val hospitalityGroupIds: List<Int>? = null,
    /** A visiting speaker's talk: coordinator-selected hospitality host ID; null isn't sent. */
    val hospitalityHostId: String? = null,
)

/** An away public talk this brother gives at another congregation, shown on his Overview. */
data class OwnAwayTalkAssignment(
    val id: String,
    val date: String,
    val talkNumber: Int?,
    val title: String,
    val destination: String,
)

data class OwnAssignments(
    val from: String,
    val to: String,
    val assignments: List<OwnAssignment>,
    val supportAssignments: List<OwnSupportAssignment>,
    val serviceAssignments: List<ServiceAssignment>,
    val publicTalkAssignments: List<OwnPublicTalkAssignment>,
    val contractVersion: Int = 1,
    val terminology: ScheduleTerminology = ScheduleTerminology(),
    val overview: RemoteAssignmentOverview? = null,
    /** Null from a plugin older than 0.1.177: the app then offers neither away dates nor notices. */
    val selfService: SelfService? = null,
    /** The publisher's own group's meetings for field service; empty before plugin 0.1.204. */
    val fieldServiceMeetings: List<OwnFieldServiceMeeting> = emptyList(),
    /** The shepherding calls this brother goes on; empty before plugin 0.1.204. */
    val shepherdingVisits: List<OwnShepherdingVisit> = emptyList(),
    /** Upcoming Service Overseer group visits for this publisher's Overview; empty before plugin 0.1.206. */
    val groupVisits: List<OwnGroupVisit> = emptyList(),
    /** Upcoming away public talks this brother gives at other congregations; empty before plugin 0.1.208. */
    val awayTalkAssignments: List<OwnAwayTalkAssignment> = emptyList(),
    /** Upcoming congregation special events for Overview; empty before plugin 0.1.234. */
    val specialEvents: List<PublicSpecialEvent> = emptyList(),
    /** The public witnessing shifts this publisher is booked on; empty before plugin 0.1.308. */
    val witnessingShifts: List<OwnWitnessingShift> = emptyList(),
    /** WordPress has no next public talk to tell of: none is planned, or the next one is not published yet. */
    val noNextPublicTalk: Boolean = false,
)

/** What the publisher can do from the app about their away dates and their parts. */
data class SelfService(
    /** The congregation's date when the assignments were loaded; null when the answer didn't say. */
    val today: String?,
    val awayDates: Boolean,
    /** A notice needs the part at least this many days after the congregation's today; the app's texts say so. */
    val noticeMinDays: Int,
    val reasonMaxLength: Int,
    /** Overview item id to the last day a notice can be sent for it. */
    val noticeTargets: Map<String, String>,
    val notices: List<OwnNotice>,
    /** Suggestion chooser. Both false, or absent, hides it. */
    val publicTalkOutlinesEnabled: Boolean = false,
    val publicTalkOutlinesApproved: Boolean = false,
)

/** A notice this publisher sent and has not withdrawn. */
data class OwnNotice(
    val id: String,
    /** The Overview item id of the part. */
    val target: String,
    val date: String,
    /** True once someone who schedules the part marked it handled. */
    val seen: Boolean,
    /**
     * The last day it can be taken back in the app, as WordPress counts it; null when the
     * plugin doesn't say (before 0.1.181), and the app counts DEFAULT_WITHDRAW_MIN_DAYS before [date].
     */
    val withdrawUntil: String? = null,
)

/** The publisher's current and upcoming away dates. */
data class AwayDates(
    val today: String,
    val periods: List<AwayPeriod>,
    val canAdd: Boolean,
    val maxLengthDays: Int,
    val latestStart: String,
    val noteMaxLength: Int,
    /** Non-blocking clashes returned when saving an overlapping away period (plugin 0.1.351 and later). */
    val clashes: List<AwayClash> = emptyList(),
)

/** A published assignment that overlaps a newly saved away period. */
data class AwayClash(
    val date: String,
    val label: String,
    val noticeTarget: String? = null,
    val canNotify: Boolean = false,
    val alreadyNotified: Boolean = false,
    val isHospitalityHost: Boolean = false,
)

/** The clashing parts once "Can’t do this part?" was sent: [notices] are the publisher's own now. */
internal fun List<AwayClash>.afterNoticeSent(notices: List<OwnNotice>): List<AwayClash> {
    val sent = notices.map { it.target }.toSet()
    return map { if (it.noticeTarget != null && it.noticeTarget in sent) it.copy(canNotify = false, alreadyNotified = true) else it }
}

/** The clashing parts once WordPress refused a notice for [target] with [code]. */
internal fun List<AwayClash>.afterNoticeRefused(target: String, code: String): List<AwayClash> = mapNotNull { clash ->
    when {
        clash.noticeTarget != target -> clash
        code == "clm_notice_exists" -> clash.copy(canNotify = false, alreadyNotified = true)
        code == "clm_notice_too_late" -> clash.copy(canNotify = false)
        // Somebody else has the part now, or its meeting was cancelled.
        code == "clm_notice_part_not_found" || code == "clm_notice_part_cancelled" -> null
        else -> clash
    }
}

data class AwayPeriod(
    /** Identifies one of the publisher's own periods when removing it; null for the secretary's. */
    val key: String?,
    val start: String,
    val end: String,
    /** both, midweek or weekend. */
    val days: String,
    /** The publisher's own note; empty for the secretary's entries. */
    val note: String,
    /** Added in the app by the publisher, who can remove it; otherwise the secretary's. */
    val addedInApp: Boolean,
)

data class AwayPeriodRequest(
    val start: String,
    val end: String,
    val days: String,
    val note: String,
)

data class RemoteAssignmentOverview(
    val contractVersion: Int,
    val generatedAt: String,
    val timezone: String,
    val today: String,
    val weekStart: String,
    val weekEnd: String,
    val revision: String,
    val items: List<RemoteAssignmentOverviewItem>,
)

data class RemoteAssignmentOverviewItem(
    val id: String,
    val occurrenceDate: String,
    val type: String,
    val title: String,
    val role: String,
    val roleLabel: String,
    val status: String,
    val contextLabel: String?,
    val previousDate: String?,
    val rescheduled: Boolean,
    val circuitVisit: Boolean,
    val bucket: String,
    val revision: String,
    /** What the student works on, as the workbook prints it ("th study 10"); null without one. */
    val studyPoint: String? = null,
)

data class OwnAssignment(
    val weekId: String,
    val meetingDate: String,
    val cancelled: Boolean,
    val partId: String,
    val section: String,
    val partNumber: Int,
    val title: String,
    val role: String,
    val assignmentId: String,
    val roleLabel: String = role,
    val nominalMeetingDate: String = meetingDate,
    val circuitVisit: Boolean = false,
    val rescheduled: Boolean = false,
    val classroom: String = "main",
    val classroomLabel: String? = null,
)

data class OwnSupportAssignment(
    val assignmentId: String,
    val weekId: String,
    val meetingDate: String,
    val sundayDate: String,
    val cancelled: Boolean,
    val role: String,
    val roleLabel: String = role,
    val nominalMeetingDate: String = meetingDate,
    val circuitVisit: Boolean = false,
    val rescheduled: Boolean = false,
    val meetingScope: String = "midweek",
    val weekendDate: String = sundayDate,
)

data class OwnPublicTalkAssignment(
    val talkId: String,
    val date: String,
    val talkNumber: Int?,
    val title: String,
    val status: String,
    val role: String,
    val roleLabel: String = role,
)

data class TerritoryPortfolio(
    val contractVersion: Int,
    val congregationName: String?,
    val accessMode: TerritoryAccessMode,
    val groups: List<TerritoryGroup> = emptyList(),
    val cards: List<TerritoryCardSummary>,
)

data class TerritoryGroup(
    val id: Int,
    val label: String,
)

data class TerritoryRequestList(
    val groups: List<TerritoryGroup> = emptyList(),
    val requests: List<TerritoryRequest>,
    val cards: List<RequestableTerritoryCard> = emptyList(),
)

/** Who currently holds a checked-out card, shown so a requester knows why it is unavailable. */
data class TerritoryCardHolder(
    /** `overseer`, `group`, `publisher`, or `circuit_overseer`. */
    val type: String,
    val name: String?,
    /** ISO date the card was assigned, or null when the stored date is unusable. */
    val since: String?,
    val isYou: Boolean,
)

/** What a territory card is for, as WordPress sends it. */
object TerritoryType {
    const val HOUSE_TO_HOUSE = "house_to_house"
    const val BUSINESS = "business"
    const val LETTER_WRITING = "letter_writing"

    /** In the order WordPress lists them. */
    val KNOWN = listOf(HOUSE_TO_HOUSE, BUSINESS, LETTER_WRITING)

    private val WIRE_PATTERN = Regex("^[a-z][a-z0-9_]{0,31}$")

    /**
     * A plugin from before the types sends none, and that is house-to-house. A type this app does
     * not know yet is kept, so it never stops the list from opening.
     */
    fun fromWire(value: Any?): String =
        (value as? String)?.takeIf(WIRE_PATTERN::matches) ?: HOUSE_TO_HOUSE
}

/** One card a group may request; [holder] is set while it is checked out. */
data class RequestableTerritoryCard(
    val territoryId: String,
    val number: Int,
    val locality: String?,
    val groupId: Int,
    val holder: TerritoryCardHolder?,
    val requestPending: Boolean,
    val territoryType: String = TerritoryType.HOUSE_TO_HOUSE,
)

enum class TerritoryAccessMode {
    ALL,
    ALLOCATED;

    companion object {
        fun fromWire(value: String): TerritoryAccessMode = when (value) {
            "all" -> ALL
            "allocated" -> ALLOCATED
            else -> error("Unsupported territory access mode")
        }
    }
}

data class TerritoryCardSummary(
    val territoryId: String,
    val number: Int,
    val locality: String,
    val allocationType: String,
    val allocationPurpose: String,
    val responsibleLabel: String,
    val assignedDate: String?,
    val estimatedCompletionDate: String?,
    val hasPreview: Boolean,
    val territoryType: String = TerritoryType.HOUSE_TO_HOUSE,
)

data class TerritoryCardDetail(
    val territoryId: String,
    val number: Int,
    val locality: String,
    val allocationType: String,
    val allocationPurpose: String,
    val responsibleLabel: String,
    val assignedDate: String?,
    val estimatedCompletionDate: String?,
    val mapCard: TerritoryMapCardReference?,
    val highlightedRoads: List<String>,
    val territoryType: String = TerritoryType.HOUSE_TO_HOUSE,
)

data class TerritoryMapCardReference(
    val revision: String,
    val byteSize: Int,
    val width: Int,
    val height: Int,
    val capturedAt: String,
)

/**
 * Who has one card now, as a territory servant sees it (GET /territory-servant). One per card
 * of [TerritoryServantState.portfolio], in the same order.
 */
data class TerritoryServantCardState(
    val territoryId: String,
    /** The service group the card belongs to, or null when no active service group has it. */
    val groupId: Int?,
    /** The card can be given out now. */
    val issuable: Boolean,
    /** Who has the card, or null while it is in. */
    val holder: TerritoryCardHolder?,
)

data class TerritoryPublisherOption(
    val id: String,
    val name: String,
    val groupId: Int?,
)

/** One open personal territory card checked out directly to the authenticated publisher. */
data class PersonalTerritoryCard(
    val assignmentId: String,
    val territoryId: String,
    val number: Int,
    val locality: String?,
    val groupId: Int,
    val groupLabel: String,
    val allocationPurpose: String,
    val dateAssigned: String,
    val dueDate: String,
    val daysOut: Int,
    val isDueSoon: Boolean,
    val isOverdue: Boolean,
    val hasPreview: Boolean,
    val territoryType: String = TerritoryType.HOUSE_TO_HOUSE,
)

/** Open personal territory cards and requests from GET /my-territories. */
data class PersonalTerritoriesState(
    val today: String,
    val groupId: Int,
    val cards: List<PersonalTerritoryCard>,
    val requests: List<TerritoryRequest>,
)

/**
 * A territory servant's tools, from GET /territory-servant: every card and who has it, the
 * requests, and the service years an S-13 territory record can be made for. WordPress sends
 * this only to a phone whose publisher is ticked as territory servant (or the Coordinator's
 * and Service Overseer's phones), and checks the tick again on every request.
 */
data class TerritoryServantState(
    /** The congregation's today, "yyyy-MM-dd": the latest date a card can be given out or returned. */
    val today: String,
    val currentServiceYear: Int,
    /** The service years an S-13 can be made for, newest first. */
    val recordServiceYears: List<Int>,
    /**
     * The site's time zone as WordPress's wp_timezone_string() gives it: an IANA name such as
     * "Africa/Johannesburg" or "UTC", or a fixed offset such as "+02:00". Request times come in
     * UTC, and this shows them on the congregation's own dates, across daylight-saving changes.
     * Checked for its shape only: a zone this phone doesn't know shows the UTC day instead.
     */
    val timeZone: String,
    /** Every card, as GET /territory-cards lists it with access to all. */
    val portfolio: TerritoryPortfolio,
    val cardStates: List<TerritoryServantCardState>,
    /** Open requests, and those decided in the last 30 days. */
    val requests: List<TerritoryRequest>,
    /** Active publishers eligible for direct personal territory checkout. */
    val publishers: List<TerritoryPublisherOption> = emptyList(),
) {
    fun cardState(territoryId: String): TerritoryServantCardState? =
        cardStates.firstOrNull { it.territoryId == territoryId }
}

/** Give a card out to its group, an active publisher, or the circuit overseer (POST /territory-servant/cards/{id}/issue). */
data class TerritoryIssueInput(
    val territoryId: String,
    /** `group`, `publisher`, or `circuit_overseer`. */
    val assigneeType: String,
    /** Only for the circuit overseer. */
    val circuitOverseerName: String?,
    /** "yyyy-MM-dd"; null leaves it to WordPress (the congregation's today). */
    val dateAssigned: String?,
    /** Only for a publisher checkout. */
    val participantId: String? = null,
)

/** Mark a card returned (POST /territory-servant/cards/{id}/return). */
data class TerritoryReturnInput(
    val territoryId: String,
    /** "yyyy-MM-dd", always sent: the dialog starts on the congregation's today. */
    val dateCompleted: String,
)

/** Approve a request as territory servant (POST /territory-servant/requests/{id}/approve). */
data class TerritoryServantApprovalInput(
    val requestId: String,
    val assigneeType: String,
    val circuitOverseerName: String?,
    val dateAssigned: String?,
    /** The card chosen for a request that names none; null for a request that names its card. */
    val territoryId: String?,
    /** Only when approving to a publisher. */
    val participantId: String? = null,
)

data class FieldServiceReport(
    val id: String?,
    val participantId: String,
    val groupId: Int,
    val displayName: String,
    val month: Int,
    val year: Int,
    val ministry: Boolean,
    val bibleStudies: Int,
    val hours: String?,
    val pioneerAux: Boolean,
    val remarks: String?,
    /** "none", "regular", …; null when WordPress did not say (an older plugin). */
    val pioneerStatus: String? = null,
    /** False when the publisher is inactive (non-departed) and listed at the end in case they report. */
    val participantActive: Boolean = true,
    /**
     * From plugin 0.1.226: whether this phone may fill in this row. A group leader's phone may
     * only fill in a report that is not saved yet; an administrator phone may change every row.
     * True when an older plugin did not say.
     */
    val canEdit: Boolean = true,
    /**
     * From plugin 0.1.240: an application to auxiliary pioneer in this month was approved. A
     * row with no saved report then starts with "Auxiliary pioneer" ticked; nothing is saved by it.
     */
    val auxiliaryApproved: Boolean = false,
    /** Credit hours, never part of [hours]; null for none. */
    val creditHours: String? = null,
    /**
     * Whether the row has a box for credit hours: WordPress keeps them (an older plugin does
     * not), and the publisher reports them or the saved report holds some.
     */
    val reportsCredit: Boolean = false,
    /**
     * From plugin 0.1.333, only when true: WordPress can remind this publisher of the report
     * (the month that is due, none saved yet, an active publisher other than this phone's own,
     * with a connected app and outside the 24-hour reminder cooldown).
     */
    val canRemind: Boolean = false,
    /**
     * From plugin 0.1.344: server-authoritative reminder status on eligible unreported due-period
     * rows ("ready", "reminded", or "no_app"); null on all other rows and from older plugins.
     */
    val remindStatus: String? = null,
)

data class FieldServiceMonth(
    val month: Int,
    val year: Int,
    val reports: List<FieldServiceReport>,
    /** Labels for the groups this phone manages; older plugins send none. */
    val groups: List<TerritoryGroup> = emptyList(),
    /** The publisher this phone belongs to, when it is linked to one. */
    val ownParticipantId: String? = null,
    /** That publisher's group, which the page opens on. */
    val ownGroupId: Int? = null,
    /**
     * From plugin 0.1.204, as GET /schedule says it: this phone may arrange meetings for field
     * service. A territory-only Group Overseer phone has no schedule, so it learns it here.
     */
    val canManageFieldServiceMeetings: Boolean = false,
    /**
     * From plugin 0.1.226: the month was read for a group's overseer or assistant on his
     * publisher phone, so [groups] are the groups he leads and saved reports are read-only.
     */
    val groupLeaderAccess: Boolean = false,
    /**
     * From schema 1.0.87: WordPress's finished sentence about the branch report (S-1) of the
     * whole congregation, such as the late reports it also counts. [reports] do not contain
     * those, so the card's own numbers stay the month's.
     */
    val branchReportNote: String? = null,
)

/** A PDF downloaded to share: the file name to share it under, and its bytes. */
interface SharedPdfFile {
    val fileName: String
    val bytes: ByteArray
}

/** One month of group report sheets as PDF bytes, with the file name to share it under. */
class FieldServiceReportPdf(
    override val fileName: String,
    override val bytes: ByteArray,
) : SharedPdfFile {
    // Publisher names and remarks: never print the bytes.
    override fun toString(): String = "FieldServiceReportPdf(fileName=$fileName, bytes=<${bytes.size} bytes>)"
}

/** One to three months of the public talk schedule as PDF bytes, with the file name to share it under. */
class PublicTalkSchedulePdf(
    override val fileName: String,
    override val bytes: ByteArray,
) : SharedPdfFile {
    // Speakers' names: never print the bytes.
    override fun toString(): String = "PublicTalkSchedulePdf(fileName=$fileName, bytes=<${bytes.size} bytes>)"
}

/** Scheduled away public talks as PDF bytes, with the file name to share it under. */
class AwayTalkSchedulePdf(
    override val fileName: String,
    override val bytes: ByteArray,
) : SharedPdfFile {
    // Speakers' names: never print the bytes.
    override fun toString(): String = "AwayTalkSchedulePdf(fileName=$fileName, bytes=<${bytes.size} bytes>)"
}

/** One standalone single-page S-89 student assignment slip PDF. */
class StudentSlipPdf(
    override val fileName: String,
    override val bytes: ByteArray,
) : SharedPdfFile {
    // Student names: never print the bytes.
    override fun toString(): String = "StudentSlipPdf(fileName=$fileName, bytes=<${bytes.size} bytes>)"
}

/** Fallback filename for a single S-89 PDF when the server omits Content-Disposition. */
internal fun studentSlipFileName(year: Int, month: Int, partNumber: Int, classroom: String): String {
    val partSlug = if (partNumber > 0) "part_$partNumber" else "part"
    val roomSuffix = if (classroom == "main") "" else "_$classroom"
    return "S-89_${"%04d".format(year)}_${"%02d".format(month)}_$partSlug$roomSuffix.pdf"
}

/** The away talks PDF's file name when the server gave none, as the plugin names it. */
internal fun awayTalkScheduleFileName(from: String, to: String): String {
    val first = from.take(7)
    val last = to.take(7)
    val base = "clm-away-talks-$first"
    return "${if (first == last) base else "$base-to-$last"}.pdf"
}

/** An away talks PDF name the plugin sends: first month, and last month when different. */
internal val AWAY_TALK_SCHEDULE_FILE_NAME = Regex("^clm-away-talks-\\d{4}-\\d{2}(-to-\\d{4}-\\d{2})?\\.pdf$")

/** The hall cleaning rota (congregation names only) as PDF bytes, with the file name to share it under. */
class HallRotaPdf(
    override val fileName: String,
    override val bytes: ByteArray,
) : SharedPdfFile {
    override fun toString(): String = "HallRotaPdf(fileName=$fileName, bytes=<${bytes.size} bytes>)"
}

/** The Service Overseer group visits notice-board schedule as PDF bytes, with the file name to share it under. */
class GroupVisitsSchedulePdf(
    override val fileName: String,
    override val bytes: ByteArray,
) : SharedPdfFile {
    override fun toString(): String = "GroupVisitsSchedulePdf(fileName=$fileName, bytes=<${bytes.size} bytes>)"
}

/** One to three months of the field service meetings as PDF bytes, with the file name to share it under. */
class FieldServiceMeetingsSchedulePdf(
    override val fileName: String,
    override val bytes: ByteArray,
) : SharedPdfFile {
    // Conductors' names: never print the bytes.
    override fun toString(): String = "FieldServiceMeetingsSchedulePdf(fileName=$fileName, bytes=<${bytes.size} bytes>)"
}

/** The field service meetings PDF's file name when the server gave none, as the plugin names it. */
internal fun fieldServiceMeetingsScheduleFileName(year: Int, month: Int, months: Int): String {
    val name = "clm-field-service-meetings-%04d-%02d".format(Locale.ROOT, year, month)
    if (months <= 1) return "$name.pdf"
    val last = YearMonth.of(year, month).plusMonths((months - 1).toLong())
    return "$name-to-%04d-%02d.pdf".format(Locale.ROOT, last.year, last.monthValue)
}

/**
 * A field service meetings PDF name the plugin sends: the first month chosen, and the last one
 * when there are several. The report's own names ("clm-field-service-2027-01-…") never match it.
 */
internal val FIELD_SERVICE_MEETINGS_SCHEDULE_FILE_NAME =
    Regex("^clm-field-service-meetings-\\d{4}-\\d{2}(-to-\\d{4}-\\d{2})?\\.pdf$")

/** The group visits PDF's file name when the server gave none, as the plugin names it. */
internal fun groupVisitsFileName(from: String, to: String): String {
    val first = from.take(7)
    val last = to.take(7)
    val base = "clm-group-visits-$first"
    return "${if (first == last) base else "$base-to-$last"}.pdf"
}

/** A group visits PDF name the plugin sends: first month, and last month when different. */
internal val GROUP_VISITS_FILE_NAME = Regex("^clm-group-visits-\\d{4}-\\d{2}(-to-\\d{4}-\\d{2})?\\.pdf$")

/** The hall rota's file name when the server gave none, as the plugin names it. */
internal fun hallRotaFileName(from: String, weeks: Int): String =
    "clm-hall-rota-$from-$weeks-${if (weeks == 1) "week" else "weeks"}.pdf"

/** A hall rota name the plugin sends: the first Monday and the number of weeks. */
internal val HALL_ROTA_FILE_NAME = Regex("^clm-hall-rota-[0-9]{4}-[0-9]{2}-[0-9]{2}-[0-9]{1,2}-weeks?\\.pdf$")

/** One service year's S-13 territory record as PDF bytes, with the file name to share it under. */
class TerritoryRecordPdf(
    override val fileName: String,
    override val bytes: ByteArray,
) : SharedPdfFile {
    // Publishers' and overseers' names: never print the bytes.
    override fun toString(): String = "TerritoryRecordPdf(fileName=$fileName, bytes=<${bytes.size} bytes>)"
}

/** The S-13's file name when the server gave none, as the plugin names it. */
internal fun territoryRecordFileName(serviceYear: Int): String =
    "clm-s13-service-year-%04d.pdf".format(Locale.ROOT, serviceYear)

/** The talk schedule's file name when the server gave none, as the plugin names it. */
internal fun publicTalkScheduleFileName(year: Int, month: Int, months: Int): String {
    val name = "clm-public-talks-%04d-%02d".format(Locale.ROOT, year, month)
    if (months <= 1) return "$name.pdf"
    val last = YearMonth.of(year, month).plusMonths((months - 1).toLong())
    return "$name-to-%04d-%02d.pdf".format(Locale.ROOT, last.year, last.monthValue)
}

/**
 * The shared file name when the server gave none: one month, and one group or all of them.
 * Built only from validated numbers, so it names the group by its id.
 */
internal fun fieldServiceReportFileName(year: Int, month: Int, groupId: Int?): String =
    "clm-field-service-%04d-%02d-%s.pdf".format(Locale.ROOT, year, month, if (groupId == null) "all-groups" else "group-$groupId")

/** A report name the plugin sends: a month, then "all-groups" or the group's label as lowercase words joined by hyphens. */
private val REPORT_FILE_NAME =
    Regex("^clm-field-service-\\d{4}-\\d{2}-(all-groups|[a-z0-9]+(-[a-z0-9]+)*)\\.pdf$")

/** A talk schedule name the plugin sends: the first month, and the last one when there are several. */
private val TALK_SCHEDULE_FILE_NAME = Regex("^clm-public-talks-\\d{4}-\\d{2}(-to-\\d{4}-\\d{2})?\\.pdf$")

/** An S-13 territory record name the plugin sends: one service year. */
internal val TERRITORY_RECORD_FILE_NAME = Regex("^clm-s13-service-year-[0-9]{4}\\.pdf$")

/**
 * One S-89 slip: the month, the day (an older plugin leaves it out), the part's number and, for an
 * auxiliary classroom, which one.
 */
internal val STUDENT_SLIP_FILE_NAME = Regex("^S-89_\\d{4}_\\d{2}(_\\d{2})?_part(_\\d{1,3})?(_aux_[12])?\\.pdf$")

/** A task card of Maintenance, filled in or as it was imported, and the yearly plan. */
private val MAINTENANCE_FILE_NAME = Regex("^clm-(task-card(-[a-z0-9]+)*|maintenance-schedule(-\\d{4})?)\\.pdf$")

private val REPORT_DISPOSITION_FILE_NAME = Regex("filename=\"([^\"]{1,100})\"")

/** Whether [name] is safe to stage and share: it can never reach outside the report folder. */
internal fun isReportFileName(name: String): Boolean =
    name.length <= 100 && (
        REPORT_FILE_NAME.matches(name) ||
            TALK_SCHEDULE_FILE_NAME.matches(name) ||
            AWAY_TALK_SCHEDULE_FILE_NAME.matches(name) ||
            TERRITORY_RECORD_FILE_NAME.matches(name) ||
            HALL_ROTA_FILE_NAME.matches(name) ||
            STUDENT_SLIP_FILE_NAME.matches(name) ||
            GROUP_VISITS_FILE_NAME.matches(name) ||
            FIELD_SERVICE_MEETINGS_SCHEDULE_FILE_NAME.matches(name) ||
            MAINTENANCE_FILE_NAME.matches(name)
        )

/**
 * The name the plugin gave the file in its Content-Disposition header, so the file says the same
 * group as the page ("Group 3", not the group's id). Anything that is not a report name is ignored
 * and [fallback] is used, so a server can never choose a path.
 */
internal fun reportFileNameFromDisposition(header: String?, fallback: String): String {
    val name = header?.let { REPORT_DISPOSITION_FILE_NAME.find(it)?.groupValues?.get(1) }
    return if (name != null && isReportFileName(name)) name else fallback
}

private const val PDF_END_BYTES = 1024

/**
 * A PDF starts with "%PDF-" and has "%%EOF" in its last [endBytes] bytes. A file that a congregation added itself
 * can have any number of bytes after it, and WordPress keeps such a file.
 */
internal fun isPdfDocument(bytes: ByteArray, endBytes: Int = PDF_END_BYTES): Boolean {
    if (bytes.size < 16) return false
    val head = "%PDF-".toByteArray(Charsets.US_ASCII)
    for (i in head.indices) if (bytes[i] != head[i]) return false
    val tail = String(bytes, maxOf(0, bytes.size - endBytes), minOf(endBytes, bytes.size), Charsets.ISO_8859_1)
    return tail.contains("%%EOF")
}

data class FieldServiceSaveResult(
    val saved: Int,
    val cleared: Int,
)

/** What WordPress did for each publisher named in POST /field-service/remind. */
data class FieldServiceRemindResult(
    val sent: Int,
    val skipped: Int,
    val rateLimited: Int,
    /**
     * Publisher ID to "sent", "rate_limited", "no_app", "already_reported", "inactive" or "self".
     * One this app does not know means that nothing was sent.
     */
    val statuses: Map<String, String> = emptyMap(),
)

/** One midweek or weekend meeting in the attendance month, as the server reports it. */
data class AttendanceMeeting(
    val kind: String,
    val weekStart: String,
    val date: String,
    val attendance: Int?,
    val skipped: Boolean,
    val manualSkip: Boolean,
    val skipReason: String?,
    val automaticSkip: Boolean,
    val automaticReason: String?,
    val circuitVisit: Boolean,
    /** Both null for a total saved without them, as before plugin 0.1.307. */
    val inPersonAttendance: Int? = null,
    val onlineAttendance: Int? = null,
    /** Whether people were counted online recently, so an empty Online box is worth a word. */
    val onlineExpected: Boolean = false,
    /** Only on a hall attendant's or sound operator's phone: somebody else saved this count. */
    val inPersonLocked: Boolean = false,
    val onlineLocked: Boolean = false,
)

data class AttendanceMonth(
    val month: Int,
    val year: Int,
    val meetings: List<AttendanceMeeting>,
    /** The plugin has the attendance graphs (0.1.181 and later); false from an older one. */
    val graphs: Boolean = false,
    /** The plugin keeps In person and Online apart (0.1.307 and later). */
    val split: Boolean = false,
    /** The days a hall attendant or sound operator may enter now; null for everyone else. */
    val attendanceEntry: AttendanceEntryDays? = null,
    /** The Memorial held in this month; null before its week, in other months, or when this person may not enter it now. */
    val memorial: MemorialOfYear? = null,
    /** The day this phone read it; null as the server sent it. */
    val readOn: LocalDate? = null,
)

/** The year whose Memorial a month opens, and its [date]; null from plugins before 0.1.327 when it falls in another month. */
data class MemorialOfYear(val year: Int, val date: String?)

/** What was counted at one Memorial, and when it was; the total is the sum of the two counts. */
data class MemorialCounts(
    val date: String?,
    val inPersonAttendance: Int?,
    val onlineAttendance: Int?,
    val partakers: Int?,
) {
    val attendance: Int?
        get() = listOfNotNull(inPersonAttendance, onlineAttendance).takeIf { it.isNotEmpty() }?.sum()
}

/** GET and PUT /attendance/memorial: one year's Memorial. Held in memory only, like the rest of attendance. */
data class MemorialAttendance(
    val today: String,
    val year: Int,
    val counts: MemorialCounts,
    /** The congregation events have the date, so it is not chosen here. */
    val dateFromEvent: Boolean,
    /** Only on a hall attendant's or sound operator's phone: somebody else saved this number. */
    val inPersonLocked: Boolean = false,
    val onlineLocked: Boolean = false,
    /** Only the Coordinator and the Secretary enter the number of partakers. */
    val canWritePartakers: Boolean = false,
    /** Elders read it; a hall attendant or sound operator is not told that there is one. */
    val partakersShown: Boolean = false,
    /** Earlier years, the latest first; none for a hall attendant or sound operator. */
    val previous: List<MemorialCounts> = emptyList(),
)

/** Last week's Monday to today, in the congregation's time zone. */
data class AttendanceEntryDays(val from: LocalDate, val to: LocalDate)

/** What WordPress stores for one meeting: its counts, or that it was not held. */
data class AttendanceCounts(
    /** The sum of the two counts below, or a total saved without them. */
    val attendance: Int?,
    val inPersonAttendance: Int?,
    val onlineAttendance: Int?,
    val skipped: Boolean,
    val skipReason: String?,
)

/** One kind of meeting in one month of the S-88: how many were counted, their total, and its rounded average. */
data class AttendanceKindTotals(
    val meetings: Int,
    val total: Int,
    /** Null when no meeting of this kind was counted that month. */
    val average: Int?,
    /** The same for only the meetings counted in person, or online: null when there were none, or from an older plugin. */
    val inPerson: AttendanceKindTotals? = null,
    val online: AttendanceKindTotals? = null,
)

/** One month's line of the Congregation Meeting Attendance Record (S-88). */
data class AttendanceSummaryMonth(
    val month: Int,
    val year: Int,
    val midweek: AttendanceKindTotals,
    val weekend: AttendanceKindTotals,
)

/**
 * One service year's S-88 as WordPress's Attendance page shows it: twelve
 * months, September to August, and each kind's average of its monthly averages.
 * Held in memory only, like the rest of attendance.
 */
data class AttendanceServiceYear(
    val serviceYear: Int,
    /** The congregation's service year now (its WordPress time zone), which the picker ends at. */
    val currentServiceYear: Int,
    val months: List<AttendanceSummaryMonth>,
    /** "Average attendance each month": null when no month had a counted meeting of the kind. */
    val midweekAverage: Int?,
    val weekendAverage: Int?,
)

/** One meeting's headcount for the Every meeting graph. */
data class RecentAttendanceMeeting(
    val kind: String,
    val weekStart: String,
    val date: String,
    /** Null when the meeting was not held or its count was not recorded. */
    val attendance: Int?,
    val skipped: Boolean,
    val circuitVisit: Boolean,
    /** Null when that count was not entered, or from a plugin that does not send it; an entered 0 is 0. */
    val inPersonAttendance: Int? = null,
    val onlineAttendance: Int? = null,
)

/**
 * Every meeting of the last twelve months, [from] to [to], up to the
 * congregation's [today]. The phone shows 3, 6 or 12 months of it without
 * asking again.
 */
data class RecentAttendance(
    val today: String,
    val from: String,
    val to: String,
    val meetings: List<RecentAttendanceMeeting>,
)

/** One meeting to record, skip, or clear; an empty row with no skip clears the saved entry. */
data class AttendanceMeetingInput(
    val kind: String,
    val weekStart: String,
    val attendance: Int?,
    val skipped: Boolean,
    val skipReason: String,
    val inPersonAttendance: Int? = null,
    val onlineAttendance: Int? = null,
    /**
     * What the phone showed before the change, so WordPress never overwrites what somebody else
     * saved meanwhile. Null for a plugin before 0.1.307, which takes neither this nor the two counts.
     */
    val expected: AttendanceCounts? = null,
)

/** One open month's report as the publisher's own app shows it. */
data class SelfReport(
    val sharedInMinistry: Boolean,
    val bibleStudies: Int,
    val auxiliaryPioneer: Boolean,
    /** Decimal hours as sent by the server, or null when none were reported. */
    val hours: String?,
    /** Only present for reports sent from the app; secretary remarks never reach a phone. */
    val remarks: String?,
    /** `you`, `publisher`, `someone-else`, or `congregation`. */
    val sentBy: String,
    /** True when the congregation recorded the month in WordPress. */
    val locked: Boolean,
    /** Credit hours, never part of [hours]; null for none and from an older plugin. */
    val creditHours: String? = null,
)

data class SelfReportMonth(
    val month: Int,
    val year: Int,
    val report: SelfReport?,
    /**
     * WordPress asks for this month's report now: the month has ended in the
     * congregation's time zone and the publisher was in the congregation then.
     */
    val due: Boolean,
    /**
     * The day WordPress starts asking for the report (the 1st of the next month),
     * or null when no report is expected because the publisher joined after it.
     */
    val dueFrom: LocalDate?,
    /**
     * From plugin 0.1.240: an application to auxiliary pioneer in this month was approved, so
     * a report not sent yet starts with "Auxiliary pioneer" ticked. No report is made by it.
     */
    val auxiliaryApproved: Boolean = false,
)

/** The phone's publisher, or someone it may report for ("Report for someone else"). */
data class SelfReportPerson(
    val participantId: String,
    val displayName: String,
    val isSelf: Boolean,
    /** `none`, `regular`, `special`, or `field_missionary`. */
    val pioneerStatus: String,
    val isContinuousAuxiliary: Boolean,
    val months: List<SelfReportMonth>,
    /** Whether the report has a box for credit hours. Only WordPress says so; an older plugin never does. */
    val reportsCredit: Boolean = false,
)

data class ReportReminderSchedule(
    val enabled: Boolean,
    val days: List<Int>,
    val hour: Int,
)

data class SelfReportOverview(
    val people: List<SelfReportPerson>,
    val reminderSchedule: ReportReminderSchedule? = null,
)

data class SelfReportInput(
    val participantId: String,
    val month: Int,
    val year: Int,
    val sharedInMinistry: Boolean,
    val bibleStudies: Int,
    val auxiliaryPioneer: Boolean,
    val hours: String?,
    val remarks: String,
    /** What the credit box held; null when there was no box: then WordPress keeps what it has. */
    val credit: CreditHoursInput? = null,
)

/** Credit hours as they are sent: [hours] null empties what WordPress holds. */
data class CreditHoursInput(val hours: String?)

data class FieldServiceReportInput(
    val participantId: String,
    val groupId: Int,
    val ministry: Boolean,
    val bibleStudies: Int,
    val hours: String?,
    val pioneerAux: Boolean,
    val remarks: String,
    val clear: Boolean,
    /** What the credit box held; null when there was no box: then WordPress keeps what it has. */
    val credit: CreditHoursInput? = null,
)

data class TerritoryRequest(
    val id: String,
    val territoryId: String?,
    val territoryNumber: Int?,
    val territoryLocality: String?,
    val groupId: Int,
    val status: String,
    val note: String?,
    val createdAt: String,
    val updatedAt: String,
    val resolvedAt: String?,
    /** The publisher who asked for a card of their own; null on a group's request. */
    val participantId: String? = null,
    val requesterName: String? = null,
    val territoryType: String? = null,
)

data class TerritoryRequestInput(
    val territoryId: String?,
    val groupId: Int,
    val note: String,
)

data class TerritoryCompletionInput(
    val territoryId: String,
    val dateCompleted: String?,
)

data class CompletedTerritoryAssignment(
    val id: String,
    val territoryId: String,
    val dateCompleted: String,
)

data class TerritoryApprovalInput(
    val requestId: String,
    val assigneeType: String,
    val circuitOverseerName: String?,
    val dateAssigned: String?,
)

data class ApprovedTerritoryAssignment(
    val id: String,
    val territoryId: String,
)

data class DirectoryEntry(
    val id: String,
    val groupId: Int,
    val displayName: String,
    val firstName: String = "",
    val lastName: String = "",
)

data class Directory(
    val groups: List<TerritoryGroup>,
    val entries: List<DirectoryEntry>,
)

data class EmergencyFamily(
    val id: String,
    val groupId: Int,
    val name: String,
    val memberCount: Int,
    val hasRecord: Boolean,
    val hasActiveInvite: Boolean,
)

/**
 * GET /families (plugin 0.1.336+): the families for the Families page, the groups in the
 * congregation's own order. Never whether a family has emergency information.
 */
data class FamilyList(
    val groups: List<TerritoryGroup>,
    val families: List<Family>,
)

/** One family of the Families page. */
data class Family(
    val id: String,
    val groupId: Int,
    val groupLabel: String,
    val name: String,
    val members: List<FamilyMember>,
    /** Only when one family is read; the list leaves it out. */
    val notes: String? = null,
    val updatedAt: String? = null,
    /** As [EmergencyFamilyDetail.checksVersion]. */
    val checksVersion: Boolean = false,
)

data class FamilyMember(
    val id: String,
    val participantId: String,
    val firstName: String,
    val lastName: String,
    val relationship: String?,
    val isPrimaryContact: Boolean,
    val canReportForFamily: Boolean,
    /** False once the publisher is inactive or has left. */
    val current: Boolean,
)

/** A publisher's names and group; brother or sister is only ever changed in WordPress. */
data class ParticipantInput(
    val firstName: String,
    val lastName: String,
    val groupId: Int,
)

/** A publisher to add, with whether they are a brother ("M") or a sister ("F"), which is required. */
data class NewParticipantInput(
    val firstName: String,
    val lastName: String,
    val groupId: Int,
    val gender: String,
)

data class SavedParticipant(
    val id: String,
    val groupId: Int,
    val displayName: String,
)

/** One person to call: a name or a number may be missing, never both. */
data class EmergencyContact(
    val name: String?,
    val phone: String?,
    /** Only the emergency contact has one, and it is optional. */
    val relationship: String? = null,
)

/** A family's emergency contacts, read-only. Emails, addresses and notes stay in WordPress. */
data class EmergencyContacts(
    val familyId: String,
    val familyName: String,
    val household: EmergencyContact?,
    val emergency: EmergencyContact?,
)

data class EmergencyOverview(
    val groups: List<TerritoryGroup>,
    val families: List<EmergencyFamily>,
    val canManageEmergency: Boolean = false,
)

data class EmergencyAddress(
    val line1: String? = null,
    val line2: String? = null,
    val unit: String? = null,
    val suburb: String? = null,
    val city: String? = null,
    val province: String? = null,
    val postalCode: String? = null,
    val country: String? = null,
    val latitude: Double? = null,
    val longitude: Double? = null,
)

data class PublisherEmergencyPayload(
    val contactName: String? = null,
    val contactPhone: String? = null,
    val contactEmail: String? = null,
    val currentAddress: EmergencyAddress? = null,
    val emergencyContactName: String? = null,
    val emergencyContactRelationship: String? = null,
    val emergencyContactPhone: String? = null,
    val emergencyContactEmail: String? = null,
    val emergencyAddress: EmergencyAddress? = null,
    val additionalNotes: String? = null,
)

/** GET /me's emergencyInfoRequest (plugin 0.1.336+), which the Overview shows as a card. */
data class EmergencyInfoRequest(
    val revision: Int,
    /** What the congregation wrote; it may have more than one line. */
    val message: String,
    val requestedAt: String,
    val familyId: String,
    val familyName: String,
    val hasRecord: Boolean,
)

/**
 * GET /self-emergency-info (plugin 0.1.213+). Only [canEdit] (the household's primary
 * contact, or a member who reports for the family) carries the record and may change it;
 * others learn only whether one exists. [hasFamily] false: no household to save into.
 */
data class SelfEmergencyInfo(
    val familyId: String? = null,
    val familyName: String? = null,
    val hasFamily: Boolean = false,
    val canEdit: Boolean = false,
    val hasRecord: Boolean = false,
    val payload: PublisherEmergencyPayload? = null,
    /** The record's version, sent back as expectedUpdatedAt; null when there is none yet. */
    val updatedAt: String? = null,
)

/** A plugin before 0.1.213 answered GET /self-emergency-info without hasFamily and canEdit. */
class SelfEmergencyInfoOutdatedException :
    IllegalArgumentException("Your congregation's WordPress needs an update for this.")

/** The server's limits for emergency household management (contracts/fixtures/mobile-emergency-management-v1.json). */
const val MAX_EMERGENCY_FAMILY_NAME_CHARS = 140
const val MAX_EMERGENCY_FAMILY_NOTES_CHARS = 1000
const val MAX_EMERGENCY_RELATIONSHIP_CHARS = 80
const val MAX_EMERGENCY_INVITE_LABEL_CHARS = 120
const val MAX_EMERGENCY_INVITE_USES = 10

data class EmergencyParticipantOption(
    val id: String,
    val groupId: Int,
    val firstName: String,
    val lastName: String,
    val active: Boolean = true,
)

data class EmergencyFamilyMember(
    val id: String,
    val participantId: String,
    val firstName: String,
    val lastName: String,
    val relationship: String,
    val isPrimaryContact: Boolean,
    val canReportForFamily: Boolean,
)

data class EmergencyMemberInput(
    val participantId: String,
    val relationship: String,
    val isPrimaryContact: Boolean,
    val canReportForFamily: Boolean,
)

data class EmergencyFamilyWriteRequest(
    val groupId: Int,
    val name: String,
    val notes: String,
    val members: List<EmergencyMemberInput>,
    /** The family's updatedAt as the editor read it; null is not sent (a new family, or an older plugin). */
    val expectedUpdatedAt: String? = null,
)

/** The version of an emergency record that an editor opened: its [updatedAt], null when there was no record. */
data class EmergencyRecordVersion(val updatedAt: String?)

data class EmergencyRecordSummary(
    val id: String,
    val source: String,
    val consentVersion: String? = null,
    val consentHash: String? = null,
    val consentedAt: String? = null,
    val submittedAt: String? = null,
    val createdAt: String? = null,
    val updatedAt: String? = null,
)

data class EmergencyInviteSummary(
    val id: String,
    val label: String? = null,
    val expiresAt: String? = null,
    val disabled: Boolean = false,
    val maxUses: Int = 1,
    val useCount: Int = 0,
    val lastUsedAt: String? = null,
    val createdAt: String? = null,
)

data class EmergencyFamilyDetail(
    val id: String,
    val groupId: Int,
    val name: String,
    val notes: String? = null,
    val createdAt: String? = null,
    val updatedAt: String? = null,
    val members: List<EmergencyFamilyMember> = emptyList(),
    val record: EmergencyRecordSummary? = null,
    val invites: List<EmergencyInviteSummary> = emptyList(),
    /**
     * Whether WordPress compares the version a change was made to, and refuses one that would
     * replace something newer (409 stale_row, plugin 0.1.342+). An older plugin refuses the key.
     */
    val checksVersion: Boolean = false,
)

data class EmergencyRevealedRecord(
    val id: String,
    val familyId: String,
    val groupId: Int,
    val source: String,
    val payload: PublisherEmergencyPayload,
    val consentVersion: String? = null,
    val consentHash: String? = null,
    val updatedAt: String? = null,
)

data class EmergencyInviteCreated(
    val id: String,
    val token: String,
    val link: String,
    val expiresAt: String? = null,
    val maxUses: Int = 1,
)

/** [familyId] is null when the request is not linked to a household. */
data class EmergencyDeletionRequestSummary(
    val id: String,
    val familyId: String?,
    val groupId: Int,
    val status: String,
    val requestedAt: String? = null,
    val createdAt: String? = null,
    val resolvedAt: String? = null,
)

data class EmergencyDeletionRequestDetail(
    val id: String,
    val familyId: String?,
    val groupId: Int,
    val status: String,
    val payload: Map<String, String>,
    val requestedAt: String? = null,
    val createdAt: String? = null,
    val resolvedAt: String? = null,
)

data class Candidate(
    val id: String,
    val displayName: String,
    val workedPreviousWeek: Boolean,
    val groupId: Int?,
    val sameWeekConflict: Boolean = false,
    val sameWeekConflictToken: String? = null,
    /** On that Sunday's support roster; he may still take a public-talk duty. */
    val onSupportRoster: Boolean = false,
    /** For a midweek part; null for any other duty, and from a plugin older than 0.1.316. */
    val history: CandidateHistory? = null,
    /** For a weekend or a support duty; null for any other duty, and from a plugin older than 0.1.351. */
    val recentDuty: RecentDuty? = null,
    /**
     * What he does that day that keeps him from this duty: nobody is both the Watchtower conductor
     * and the chairman or the reader. WordPress refuses it too.
     */
    val blockedReason: String? = null,
    /** What else he does that day and may: he conducts the Watchtower study and gives the local talk. */
    val dutyNote: String? = null,
    /** The regular Watchtower conductor, among those who may conduct. */
    val regularConductor: Boolean = false,
)

/** What a candidate did in the six months before the meeting a midweek part is in. */
data class CandidateHistory(
    /** When this kind of part was last theirs in this role; null when not in that time. */
    val lastOnPart: String?,
    /** Null while nobody has the other half of a part for two. */
    val partner: CandidatePartner?,
)

/** How often a candidate had a part together with the person on the other half now, either way round. */
data class CandidatePartner(
    /** Empty when WordPress may not name that person to this account. */
    val name: String,
    val count: Int,
    val lastDate: String?,
)

/** A brother's duties of one kind in the six months before a meeting, and whether he has one the week after. */
data class RecentDuty(
    /** Weekend duties; otherwise support duties. */
    val weekend: Boolean,
    /** Null when he had none in that time. */
    val lastDate: String?,
    /** The last one in the role somebody is chosen for. */
    val lastInRole: String?,
    val nextWeek: Boolean,
)

/** Who may give, chair and read at a new public talk on one date. */
data class PublicTalkPeople(
    val speakers: List<Candidate>,
    val chairmen: List<Candidate>,
    val readers: List<Candidate>,
    val hospitalityHosts: List<Candidate> = emptyList(),
)

data class SwapRequest(
    val meetingPartId: String,
    val role: String,
    val participantId: String?,
    val expectedAssignmentId: String?,
    val expectedParticipantId: String?,
    val allowSameWeekConflict: Boolean = false,
    val sameWeekConflictToken: String? = null,
    val classroom: String = "main",
)

data class ServiceSwapRequest(
    val kind: String,
    val date: String,
    val groupId: Int,
    val participantId: String?,
    val expectedVersion: Int,
    val clear: Boolean,
    val expectedToken: String? = null,
)

data class PublicTalkSwapRequest(
    val talkId: String,
    val role: String,
    val participantId: String?,
    val expectedVersion: Int,
)

data class SupportSwapRequest(
    val weekId: String,
    val role: String,
    val participantId: String?,
    val expectedParticipantId: String?,
    val clear: Boolean,
)

/** Which WordPress revision history a schedule change belongs to. */
enum class ScheduleHistoryKind {
    MEETING_WEEK,
    SERVICE_MONTH,
    SUPPORT_MONTH,
}

data class ScheduleRevision(
    val id: String,
    val action: String,
    val actorName: String,
    /** WordPress UTC time, "yyyy-MM-dd HH:mm:ss". */
    val createdAt: String,
    val assignmentCount: Int,
    val restorable: Boolean,
)

data class ScheduleRevisionHistory(
    /** The current state; a restore is refused if the schedule changed since. */
    val stateToken: String,
    val revisions: List<ScheduleRevision>,
    val readOnly: Boolean = false,
)

/**
 * The saved version that reverses one change. It restores only while the
 * schedule is still exactly as that change left it.
 */
data class ScheduleUndoReceipt(
    val kind: ScheduleHistoryKind,
    val weekId: String?,
    val revisionId: String,
    val stateToken: String,
)

/** One encrypted attachment belonging to a Notice Board notice. */
data class NoticeAttachment(
    val id: String,
    val fileName: String,
    val mimeType: String,
    val byteSize: Long,
    val createdAt: String = "",
    /** How wide and high a picture is when it is drawn, the right way up; 0 when WordPress doesn't say. */
    val width: Int = 0,
    val height: Int = 0,
) {
    val isPdf: Boolean get() = mimeType == "application/pdf"
}

/**
 * What each file of a notice is, for who reads it: never what it is called. "Picture", or with more of
 * them "Picture 1" and "Picture 2".
 */
internal fun noticeFileLabels(files: List<NoticeAttachment>): List<String> = files.mapIndexed { index, file ->
    val name = if (file.isPdf) "PDF document" else "Picture"
    if (files.count { it.isPdf == file.isPdf } == 1) name else "$name ${files.take(index + 1).count { it.isPdf == file.isPdf }}"
}

/** "PDF document", "2 pictures", or "1 PDF document and 1 picture"; empty without files. */
internal fun noticeFilesText(files: List<NoticeAttachment>): String {
    if (files.size <= 1) return noticeFileLabels(files).firstOrNull().orEmpty()
    val pdfs = files.count { it.isPdf }
    return listOf(pdfs to "PDF document", files.size - pdfs to "picture")
        .filter { (count) -> count > 0 }
        .joinToString(" and ") { (count, name) -> "$count $name${if (count == 1) "" else "s"}" }
}

/** One active field service group offered in the Notice Board audience picker. */
data class NoticeGroupOption(
    val id: Int,
    val label: String,
)

/** A file picked for a notice, held in memory until the notice is posted. */
class NoticeFile(
    val fileName: String,
    val mimeType: String,
    val bytes: ByteArray,
) {
    /** Stands for [bytes]; made as the file is read, away from the screen's thread. */
    val sha256: String = CanonicalJson.sha256Hex(bytes)

    override fun toString(): String = "NoticeFile(mimeType=$mimeType, bytes=<${bytes.size} bytes>)"
}

/** A notice's file, downloaded to open it in another app. */
class NoticeFileDownload(
    override val fileName: String,
    override val bytes: ByteArray,
) : SharedPdfFile {
    override fun toString(): String = "NoticeFileDownload(bytes=<${bytes.size} bytes>)"
}

private val NOTICE_FILE_EXTENSIONS = mapOf(
    "application/pdf" to "pdf",
    "image/jpeg" to "jpg",
    "image/png" to "png",
    "image/webp" to "webp",
)

/**
 * The name a picked file is sent under. WordPress refuses one whose extension is not of its type,
 * and an app may offer a file by its title alone.
 */
internal fun noticeFileUploadName(name: String, mimeType: String): String {
    val expected = NOTICE_FILE_EXTENSIONS[mimeType] ?: return name
    val given = name.substringAfterLast('.', "").lowercase(Locale.ROOT)
    return if (given == expected || (given == "jpeg" && expected == "jpg")) name else "$name.$expected"
}

/** What a notice's file may be: Private_Media::announcement_configuration()'s acceptedTypes. */
internal val NOTICE_FILE_TYPES: Set<String> = NOTICE_FILE_EXTENSIONS.keys

/**
 * The name a notice's file gets in the app's cache: one path segment, never hidden, with
 * the extension of its type, and short enough for the phone's file system.
 */
internal fun noticeFileShareName(file: NoticeAttachment): String {
    val stem = file.fileName.substringBeforeLast('.', file.fileName)
        .map { if (it == '/' || it == '\\' || Character.isISOControl(it)) ' ' else it }
        .joinToString("")
        .trim(' ', '.')
    var short = stem
    while (short.toByteArray(Charsets.UTF_8).size > 180) short = short.dropLast(1)
    if (short.lastOrNull()?.isHighSurrogate() == true) short = short.dropLast(1)
    return "${short.ifBlank { "file" }}.${NOTICE_FILE_EXTENSIONS.getValue(file.mimeType)}"
}

/** Whether [name] is one [noticeFileShareName] can give, so it can never reach outside the folder. */
internal fun isNoticeFileName(name: String): Boolean =
    !name.startsWith('.') &&
        name.none { it == '/' || it == '\\' || Character.isISOControl(it) } &&
        name.toByteArray(Charsets.UTF_8).size <= 200 &&
        name.substringAfterLast('.', "") in NOTICE_FILE_EXTENSIONS.values

/** Which files this phone may send with a notice, as WordPress says it. */
interface NoticeFileRules {
    /** False while the site can't take files; [attachmentsSetupMessage] is what to say then. */
    val attachmentsEnabled: Boolean
    val attachmentsSetupMessage: String
    val attachmentMaxBytes: Long
    /** The files of one notice together. */
    val attachmentMaxTotalBytes: Long
    val maxAttachments: Int
    /** Whether a notice with a file needs no text. */
    val textOptional: Boolean
}

/** Structured draft for creating or editing a Notice Board notice. */
data class NoticeDraft(
    val title: String,
    val body: String,
    val category: String = "general",
    /** Null leaves the pin of the notice being changed as it is. */
    val isPinned: Boolean? = false,
    val isStanding: Boolean = false,
    /** How many days it shows from today; null leaves a notice's end date as it is. */
    val expiryDays: Int? = 30,
    val audienceType: String = "all",
    val audienceGroupId: Int? = null,
    /** [CongregationMessage.revision] of the notice being changed, as the form opened it. */
    val revision: String? = null,
    /** The one of their own that was not approved and whose text this is, for a notice sent for approval. */
    val revises: String? = null,
    /** The files of a new notice sent for approval: the ids of those that WordPress has from an earlier one, and the ones picked for it. */
    val keptFiles: List<String> = emptyList(),
    val files: List<NoticeFile> = emptyList(),
) {
    /** The title as it is sent: on one line. */
    internal val sentTitle: String get() = title.replace("\r\n", " ").replace('\r', ' ').replace('\n', ' ').trim()

    /** The text as it is sent. */
    internal val sentBody: String get() = body.replace("\r\n", "\n").replace('\r', '\n').trim()
}

/** One Notice Board notice, as WordPress shows it to eligible connected phones. */
data class CongregationMessage(
    val id: String,
    /** Up to 4,000 characters; may contain line breaks. Empty for a notice that is only a title and a file. */
    val body: String,
    val authorName: String,
    /** When it was sent, UTC "yyyy-MM-dd HH:mm:ss". */
    val createdAt: String,
    /** When it stops showing on its own, UTC "yyyy-MM-dd HH:mm:ss" (or 9999-12-31 23:59:59 when standing). */
    val expiresAt: String,
    /** Sent from this phone's own WordPress account. */
    val mine: Boolean,
    val title: String = "",
    val category: String = "general",
    val isPinned: Boolean = false,
    val isStanding: Boolean = false,
    val audienceType: String = "all",
    val audienceGroupId: Int? = null,
    val audienceLabel: String = "",
    val updatedAt: String? = null,
    val attachments: List<NoticeAttachment> = emptyList(),
    /**
     * Stands for what it says and who it is for. A change sends it back, and WordPress refuses the
     * change when the notice says something else by now. Null for a reader, and before plugin 0.1.318.
     */
    val revision: String? = null,
) {
    /** Not saved on the phone, and its text is never in a notification. */
    val forElders: Boolean get() = audienceType == "elders"

    /** Its text, or for a notice without one what its files are; see [noticeFilesText]. */
    val textOrFiles: String get() = body.ifEmpty { noticeFilesText(attachments) }
}

/** The two weekly hall duties. */
enum class HallDuty(val wire: String, val label: String) {
    CLEANING("cleaning", "Hall cleaning"),
    GARDENING("gardening", "Gardening"),
}

/** Who does a hall duty: one of our groups, or another congregation at the hall. */
data class HallDutyAssignee(
    /** Null when another congregation does it. */
    val groupId: Int?,
    val shared: Boolean,
    val label: String,
    /** Which other congregation, when [shared]; null from plugins before 0.1.200. */
    val congregationId: Int? = null,
)

/** Another congregation that uses the Kingdom Hall. */
data class HallCongregation(val id: Int, val name: String)

data class HallDutyWeek(
    /** The week's Monday, "yyyy-MM-dd". */
    val weekStart: String,
    /** Null when not planned yet. */
    val cleaning: HallDutyAssignee?,
    val gardening: HallDutyAssignee?,
) {
    fun assignee(duty: HallDuty): HallDutyAssignee? = when (duty) {
        HallDuty.CLEANING -> cleaning
        HallDuty.GARDENING -> gardening
    }
}

data class HallDutyGroup(val id: Int, val label: String)

/** The hall cleaning and gardening plan, from GET /hall-duties. */
data class HallDutyPlan(
    /** This phone may change the plan: the Coordinator's phone or a cleaning coordinator's. */
    val canEdit: Boolean,
    /** This phone's publisher's group, or null. */
    val ownGroupId: Int?,
    /** This week's Monday. */
    val thisWeek: String,
    val from: String,
    /** The name older apps give their single "other congregation" choice. */
    val sharedCongregation: String,
    /** Active groups an editor can choose. */
    val groups: List<HallDutyGroup>,
    val weeks: List<HallDutyWeek>,
    /**
     * The other congregations at the hall (up to four), or null from a plugin before
     * 0.1.200, which knows one, chosen as [HallDutyChoice.Shared].
     */
    val congregations: List<HallCongregation>? = null,
    /** How many duties the rotation helper just filled; only on its answer. */
    val filled: Int? = null,
)

/** One duty's choice in the editor. */
sealed interface HallDutyChoice {
    data object NotPlanned : HallDutyChoice
    /** The single other congregation of a plugin before 0.1.200. */
    data object Shared : HallDutyChoice
    data class Group(val id: Int) : HallDutyChoice
    data class Congregation(val id: Int) : HallDutyChoice
}

/** The rotation helper's request: fill unplanned duties of a run of weeks with a repeating pattern. */
data class HallDutyFill(
    /** The run's first Monday, "yyyy-MM-dd". */
    val from: String,
    val weeks: Int,
    val duties: List<HallDuty>,
    /** Groups and congregations, in order; week n of the run gets entry n (round and round). */
    val pattern: List<HallDutyChoice>,
)

/** A week of the plan as an editor saves it. */
data class HallDutyWeekChange(
    val weekStart: String,
    val cleaning: HallDutyChoice,
    val gardening: HallDutyChoice,
)

data class TalkOutline(
    val id: String,
    val number: Int,
    val title: String,
    val active: Boolean,
    /** The talks at our own hall that used it, newest first; null when not sent (a plugin older than 0.1.316). */
    val uses: List<OutlineUse>? = null,
)

data class OutlineUse(
    val talkId: String,
    val date: String,
    /** Given up to the server's own date, planned after it. */
    val given: Boolean,
    /** Only for the last one given. */
    val speakerName: String?,
)

data class ProgrammeSpeaker(
    val id: String,
    val name: String,
    val approved: Boolean,
    /** A current publisher. False for one listed only because an approval or outlines remain to take away. */
    val active: Boolean = true,
    val elder: Boolean,
    val ministerialServant: Boolean,
    val outlineIds: List<String>,
)

data class VisitingProgrammeSpeaker(
    val id: String,
    val name: String,
    val congregation: String,
    val contact: String,
    val active: Boolean,
    val outlineIds: List<String>,
)

data class AwayTalk(
    val id: String,
    val date: String,
    val participantId: String,
    val speakerName: String,
    val outlineId: String?,
    val talkNumber: Int?,
    val title: String,
    val customOutline: Boolean,
    val destination: String,
    val notes: String,
    val rowVersion: Int,
)

data class OutlineSuggestion(
    val id: String,
    val participantId: String,
    val name: String,
    val outlineIds: List<String>,
    val currentOutlineIds: List<String>,
)

data class PublicTalkProgramme(
    val suggestionsEnabled: Boolean,
    val outlines: List<TalkOutline>,
    val speakers: List<ProgrammeSpeaker>,
    val visitingSpeakers: List<VisitingProgrammeSpeaker>,
    val awayTalks: List<AwayTalk>,
    val suggestions: List<OutlineSuggestion>,
    /** An outline used here again within this many weeks gets a note. */
    val repeatWeeks: Int = DEFAULT_OUTLINE_REPEAT_WEEKS,
)

/** Public_Talk_Autofill::DEFAULT_REPEAT_WEEKS. */
const val DEFAULT_OUTLINE_REPEAT_WEEKS = 26

data class AutoFillProposal(
    val date: String,
    val participantId: String,
    val participantName: String,
    val outlineId: String,
    val outlineNumber: Int,
    val title: String,
    val replacesTalkId: String?,
    val rowVersion: Int?,
    /** What to think of before applying it; not sent back. */
    val note: String? = null,
)

data class AutoFillPreview(
    val proposals: List<AutoFillProposal>,
    val kept: Int,
    val unfilled: List<String>,
)

data class TalkImportResult(
    val mode: String,
    val saved: Int,
    val ready: Int,
    val blocked: Int,
    val messages: List<String>,
)

data class OwnPublicTalkOutlines(
    val outlines: List<TalkOutline>,
    val selected: List<String>,
    val pending: List<String>?,
)

data class CongregationMessages(
    /** Pinned first, then newest first. */
    val messages: List<CongregationMessage>,
    /** Whether this phone may send, edit, pin, and turn off notices. */
    val canSend: Boolean,
    /** The same for every phone; changes whenever any notice does. See GET /messages/version. */
    val version: String,
    /** On a phone that may post: false when the plugin is from before the notice board and can't take a notice. */
    val noticeBoard: Boolean = false,
    override val attachmentsEnabled: Boolean = false,
    override val attachmentsSetupMessage: String = "",
    override val attachmentMaxBytes: Long = DEFAULT_NOTICE_FILE_BYTES,
    override val attachmentMaxTotalBytes: Long = DEFAULT_NOTICE_FILES_TOTAL_BYTES,
    override val maxAttachments: Int = 3,
    val groups: List<NoticeGroupOption> = emptyList(),
    /** Whether this phone sends notices for approval: an elder's, or the Service Overseer's. Never with [canSend]. */
    val canPropose: Boolean = false,
    /** Whether this phone approves them: the Coordinator's or Secretary's. False from a plugin before 0.1.322. */
    val canApprove: Boolean = false,
    /** False from a plugin before 0.1.330, and for a reader. */
    override val textOptional: Boolean = false,
) : NoticeFileRules {
    /** Whether to ask WordPress what waits for approval. It refuses everyone else, and an older plugin has no such list. */
    val hasProposals: Boolean get() = canPropose || canApprove

    /** Without the notices whose end date passed since this was read; [nowUtc] as WordPress writes a time. */
    fun stillShowing(nowUtc: String): CongregationMessages =
        copy(messages = messages.filter { it.expiresAt > nowUtc })
}

private const val DEFAULT_NOTICE_FILE_BYTES = 8L * 1024L * 1024L
private const val DEFAULT_NOTICE_FILES_TOTAL_BYTES = 11L * 1024L * 1024L

data class InboxNotification(
    val id: String,
    val kind: String,
    val category: String,
    val title: String,
    val body: String,
    val targetTab: String,
    val occurrenceDate: String? = null,
    val previousDate: String? = null,
    val month: Int? = null,
    val year: Int? = null,
    /** The task card's assignment that a message of Maintenance is about, where it is about one. */
    val assignmentId: String? = null,
    val createdAt: String,
    val readAt: String? = null,
)

data class InboxFeed(
    val items: List<InboxNotification>,
    val unreadCount: Int,
    val version: String,
    val versionToken: String? = null,
)

enum class SpecialEventType(val wireValue: String, val defaultLabel: String) {
    ASSEMBLY("assembly", "Assembly"),
    CONVENTION("convention", "Convention"),
    CIRCUIT_VISIT("circuit-visit", "Circuit Overseer visit"),
    MEMORIAL("memorial", "Memorial"),
    BRANCH_VISIT("branch-visit", "Special branch visit streaming"),
    OTHER("other", "Special event");

    companion object {
        fun fromWire(value: String?): SpecialEventType? =
            entries.firstOrNull { it.wireValue == value }
    }
}

/** Public congregation special event for Overview and Schedule (never carries notes). */
data class PublicSpecialEvent(
    val id: String,
    val type: SpecialEventType,
    val label: String,
    val startDate: String,
    val endDate: String,
    /** The meetings it cancels; null from a plugin that goes by the event's type (before schema 1.0.85). */
    val cancelsMidweek: Boolean? = null,
    val cancelsWeekend: Boolean? = null,
)

/** Full congregation special event managed by the Coordinator on More > Special events. */
data class SpecialEvent(
    val id: String,
    val type: SpecialEventType,
    val label: String,
    val startDate: String,
    val endDate: String,
    val notes: String? = null,
    val circuitOverseerName: String? = null,
    val serviceTalkTitle: String? = null,
    val closingSongNumber: Int? = null,
    val createdAt: String? = null,
    val updatedAt: String? = null,
    /** The meetings it cancels; null from a plugin that goes by the event's type (before schema 1.0.85). */
    val cancelsMidweek: Boolean? = null,
    val cancelsWeekend: Boolean? = null,
    /** Only in the answer to a save: which public talks are planned for a weekend it cancels. */
    val talkNotice: String? = null,
    /** A circuit visit's weekend meeting; the titles and the song are null until they are known. */
    val publicTalkTitle: String? = null,
    val concludingTalkTitle: String? = null,
    val weekendClosingSongNumber: Int? = null,
)

data class SpecialEventsBundle(
    val today: String,
    val events: List<SpecialEvent>,
    /**
     * The types whose new events cancel both meetings unless the person says otherwise. Null from
     * a plugin before schema 1.0.85, which refuses an event's own choice.
     */
    val cancellingTypes: Set<SpecialEventType>? = null,
    /** A circuit visit takes the weekend's titles and song; a plugin before 0.1.325 refuses them. */
    val weekendProgramme: Boolean = false,
)

/** What is typed about the weekend meeting of a circuit visit; null for what is not known yet. */
data class SpecialEventWeekend(
    val publicTalkTitle: String?,
    val concludingTalkTitle: String?,
    val closingSongNumber: Int?,
)

data class SpecialEventSave(
    val id: String? = null,
    val type: SpecialEventType,
    val label: String,
    val startDate: String,
    val endDate: String,
    val notes: String? = null,
    val circuitOverseerName: String? = null,
    val serviceTalkTitle: String? = null,
    val closingSongNumber: Int? = null,
    /** Which meetings it cancels; left out of the request when null (an older plugin, or a circuit visit). */
    val cancelsMidweek: Boolean? = null,
    val cancelsWeekend: Boolean? = null,
    /** Left out of the request when null: another type of event, or a plugin before 0.1.325. */
    val weekend: SpecialEventWeekend? = null,
)

/** What WordPress answers about this phone's push address ([MobileApiClient.pushSubscriptionStatus]). */
data class PushSubscriptionStatus(
    val vapidPublicKey: String,
    val subscribed: Boolean,
    /** The plugin takes a choice for report reminders (since 0.1.289). */
    val knowsReports: Boolean,
)

data class PushSubscriptionInput(
    val endpoint: String,
    val publicKey: String,
    val auth: String,
    val messages: Boolean,
    val assignments: Boolean,
    val inbox: Boolean,
    val reports: Boolean?,
)

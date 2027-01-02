package za.org.congregationassistant.data

import org.json.JSONArray
import org.json.JSONException
import org.json.JSONObject
import org.json.JSONTokener
import java.time.DayOfWeek
import java.time.LocalDate
import java.time.LocalDateTime
import java.time.OffsetDateTime
import java.time.YearMonth
import java.time.ZoneId
import java.time.format.DateTimeFormatter
import java.time.format.DateTimeParseException
import java.time.format.ResolverStyle
import java.time.temporal.ChronoUnit
import java.util.Locale

private val STATE_TOKEN_PATTERN = Regex("[a-f0-9]{64}")
private val INBOX_CODE_PATTERN = Regex("[a-z_]{1,32}")
private val INBOX_ASSIGNMENT_PATTERN = Regex("[A-Za-z0-9_-]{1,64}")
private val YEAR_MONTH_PATTERN = Regex("\\d{4}-(?:0[1-9]|1[0-2])")
/** A schedule covers about four months, of four schedules: far below these, which only keep a broken answer small. */
private const val MAX_DRAFT_MONTHS = 60
private const val MAX_SCHEDULE_DRAFTS = 240
private const val MAX_DRAFT_TALK_ROLES = 16
/** The names of one month of one schedule: five weeks of a midweek meeting have about 150. */
private const val MAX_DRAFT_PICKS = 2_000
private const val MAX_DRAFT_TEXT_CODE_POINTS = 1_000
private val PUBLIC_TALK_STATUSES = setOf("planned", "cancelled")
/** The schedule contract that carries a talk's status and row version (Mobile::SCHEDULE_CONTRACT_VERSION). */
private const val PUBLIC_TALK_CONTRACT_VERSION = 2
private val DEVICE_ID_PATTERN = Regex("[A-Za-z0-9_-]{1,64}")
private val CREDENTIAL_PATTERN = Regex("[A-Za-z0-9_-]{43}")
private val CREDENTIAL_SCOPE_PATTERN =
    Regex("[a-z][a-z0-9-]{0,31}(?::[a-z][a-z0-9-]{0,31}){1,2}")
private val CREDENTIAL_TIME_PATTERN = Regex("\\d{4}-\\d{2}-\\d{2} \\d{2}:\\d{2}:\\d{2}")
private val SCHEDULE_TIME_PATTERN = Regex("(?:[01][0-9]|2[0-3]):[0-5][0-9]")
private val TERRITORY_ID_PATTERN = Regex("[A-Za-z0-9][A-Za-z0-9_-]{0,63}")
private const val MAX_CONGREGATION_NAME_CODE_POINTS = 160
private const val MAX_EXTERNAL_SPEAKER_NAME_CODE_POINTS = 190
private const val MAX_CIRCUIT_VISIT_ROLE_CODE_POINTS = 64
private const val MAX_TERRITORY_CARDS = 500
private const val MAX_TERRITORY_GROUPS = 100
/** WordPress never sends more (the servant list included): "limits" in mobile-territory-servant-v1.json. */
private const val MAX_TERRITORY_REQUESTS = 500
private const val MAX_REQUESTABLE_TERRITORY_CARDS = 2_000
private val TERRITORY_HOLDER_TYPES = setOf("overseer", "group", "circuit_overseer", "publisher")
private const val MAX_DIRECTORY_ENTRIES = 2_000
private const val MAX_EMERGENCY_FAMILIES = 1_000
private const val MAX_EMERGENCY_INFO_REQUEST_MESSAGE_CODE_POINTS = 600
private const val MAX_EMERGENCY_CONTACT_NAME_CODE_POINTS = 200
private const val MAX_EMERGENCY_CONTACT_PHONE_CODE_POINTS = 60
private const val MAX_EMERGENCY_CONTACT_RELATIONSHIP_CODE_POINTS = 120
private const val MAX_FIELD_SERVICE_ROWS = 5_000
private const val MAX_BRANCH_REPORT_NOTE_LENGTH = 1_000
private const val MAX_FIELD_SERVICE_HOURS_CHARS = 16
private const val MAX_FIELD_SERVICE_REMARKS_CHARS = 1_000
private const val MAX_ATTENDANCE_MEETINGS = 40
internal const val MAX_ATTENDANCE_COUNT = 9_999
internal const val MAX_ATTENDANCE_SKIP_REASON_CODE_POINTS = 200
private const val MAX_ATTENDANCE_AUTOMATIC_REASON_CODE_POINTS = 5_000
/** Meetings of one kind counted in a month of the S-88: five at most, so 31 trusts no count. */
private const val MAX_ATTENDANCE_MONTH_MEETINGS = 31
/** Memorial_Attendance::get() sends the ten latest earlier years. */
private const val MAX_EARLIER_MEMORIALS = 10

/** Meeting_Attendance::recent() lists twelve months of meetings: about 106, two a week. */
private const val MAX_RECENT_ATTENDANCE_MEETINGS = 130
/** Twelve months back from the congregation's today is at most 366 days. */
private const val MAX_RECENT_ATTENDANCE_DAYS = 400L
private const val MAX_SELF_REPORT_PEOPLE = 51
// The "limits" of mobile-field-service-meetings-v1.json and mobile-shepherding-v1.json.
internal const val MAX_FIELD_SERVICE_ARRANGEMENTS = 60
internal const val MAX_FIELD_SERVICE_MEETINGS = 1_000
internal const val MAX_FIELD_SERVICE_LOCATION_CHARS = 120
internal const val MAX_FIELD_SERVICE_ZOOM_CHARS = 500
internal const val MAX_FIELD_SERVICE_NOTES_CHARS = 1_000
internal const val FIELD_SERVICE_MEETINGS_MAX_RANGE_DAYS = 120L
internal const val FIELD_SERVICE_MEETINGS_OVERVIEW_DAYS = 14L
internal const val MAX_OWN_FIELD_SERVICE_MEETINGS = 8
internal const val MAX_SHEPHERDING_CALLS = 800
internal const val MIN_SHEPHERDING_VISITORS = 2
internal const val MAX_SHEPHERDING_VISITORS = 2
internal const val MAX_SHEPHERDING_STORED_VISITORS = 6
internal const val MAX_SHEPHERDING_HOUSEHOLDS = 20
internal const val MAX_SHEPHERDING_HOUSEHOLD_SUMMARY_CHARS = 1_000
internal const val MAX_SHEPHERDING_NOTES_CHARS = 4_000
internal const val SHEPHERDING_MAX_RANGE_DAYS = 550L
internal const val SHEPHERDING_PAST_DAYS = 365L
internal const val SHEPHERDING_FUTURE_DAYS = 180L
internal const val MAX_OWN_SHEPHERDING_VISITS = 20
// The "limits" of mobile-group-visits-v1.json.
internal const val GROUP_VISITS_MAX_RANGE_DAYS = 1100L
internal const val GROUP_VISITS_PAST_DAYS = 365L
internal const val GROUP_VISITS_FUTURE_DAYS = 550L
internal const val GROUP_VISITS_MAX_SPAN_DAYS = 7L
internal const val MAX_GROUP_VISITS = 400
internal const val MAX_GROUP_VISIT_GENERATE = 24
internal const val MAX_GROUP_VISIT_NOTES_CHARS = 4_000
internal const val GROUP_VISITS_OVERVIEW_DAYS = 180L
internal const val MAX_OWN_GROUP_VISITS = 12
// The "limits" of mobile-special-events-v1.json.
internal const val MAX_SPECIAL_EVENTS = 200
internal const val SPECIAL_EVENTS_PAST_DAYS = 365L
internal const val SPECIAL_EVENTS_OVERVIEW_DAYS = 180L
internal const val MAX_OWN_SPECIAL_EVENTS = 24
internal const val MAX_SCHEDULE_SPECIAL_EVENTS = 60
internal const val MAX_SPECIAL_EVENT_LABEL_CHARS = 190
/** Events::NOTES_MAX: the most WordPress stores, sites imported from the older app included. */
internal const val MAX_SPECIAL_EVENT_NOTES_CHARS = 2_000
internal const val MAX_SPECIAL_EVENT_CIRCUIT_OVERSEER_CHARS = 190
internal const val MAX_SPECIAL_EVENT_SERVICE_TALK_CHARS = 500
internal const val MAX_SPECIAL_EVENT_CLOSING_SONG = 999
/** More weekends than any range of dates the app asks for. */
private const val MAX_SCHEDULE_WEEKENDS = 400
private const val MAX_CONDUCTOR_REASON_CHARS = 500
/** Groups a meetings bundle may list, and the people its pickers may list. */
private const val MAX_FIELD_SERVICE_MEETING_GROUPS = 200
private const val MAX_MEETING_PEOPLE = 2_000
/** WordPress sends the next 13 dates of a meeting whose groups take turns (6 of a monthly one). */
private const val MAX_GROUP_TURN_DATES = 60
/** Events in the week of one date. */
private const val MAX_GROUP_TURN_EVENTS = 20
private const val MAX_EVENT_TYPE_CHARS = 64
/** "<arrangement id>|<date>", or a stored meeting's id. */
private const val MAX_MEETING_KEY_CHARS = 200
/** A participant's or a meeting's record id: a UUID, or the fixtures' readable ids. */
private val RECORD_ID_PATTERN = Regex("[A-Za-z0-9][A-Za-z0-9_-]{0,63}")
/** The keys that name a dated meeting; a save needs at least one other. */
private val MEETING_ADDRESS_KEYS = setOf("overrideId", "rowVersion", "arrangementId", "date")
// Announcements::MAX_ACTIVE, MAX_BODY_CHARS, and the author_name column.
internal const val MAX_CONGREGATION_MESSAGES = 50
/** Participants::MAX_AWAY_NOTE_LENGTH: the note on an away period. */
internal const val MAX_AWAY_NOTE_CODE_POINTS = 200
/** Participants::MAX_AWAY_PERIODS. */
private const val MAX_AWAY_PERIODS = 100
/** Assignment_Notices::MAX_REASON_LENGTH: the optional reason a publisher gives. */
internal const val MAX_NOTICE_REASON_CHARS = 200
/** A noticed part's name: a meeting-part title (meeting_parts.title), or a shorter label. */
private const val MAX_NOTICE_PART_CHARS = 500
/** Assignment_Notices::LIST_LIMIT. */
private const val MAX_NOTICES = 500
/** Assignment_Notices::HANDLED_LIST_LIMIT: the Requests screen's handled list. */
private const val MAX_HANDLED_NOTICES = 50
/** A generous bound on Assignment_Notices::HANDLED_HISTORY_DAYS (14). */
private const val MAX_HANDLED_NOTICE_DAYS = 60
/** Bounds a hostile answer's kinds; the 5 kinds this app knows, and any a newer plugin adds, fit. */
private const val MAX_REQUEST_KINDS = 32
/** Mobile::REQUESTS_CONTRACT_VERSION. */
private const val PUBLISHER_REQUESTS_CONTRACT_VERSION = 1
/** Mobile::CONNECTIONS_CONTRACT_VERSION. */
private const val APP_CONNECTIONS_CONTRACT_VERSION = 1
/** WordPress's device list reads at most 500 devices. */
private const val MAX_APP_CONNECTIONS = 500
/** mobile_devices.device_name holds up to 120 characters. */
private const val MAX_DEVICE_NAME_CODE_POINTS = 120
/** When a notice was sent or handled: Assignment_Notices::iso_utc. */
private val NOTICE_TIME_PATTERN = Regex("\\d{4}-\\d{2}-\\d{2}T\\d{2}:\\d{2}:\\d{2}Z")
/** Assignment_Notices::MIN_DAYS_NOTICE, for an answer that doesn't say. */
internal const val DEFAULT_NOTICE_MIN_DAYS = 3
/**
 * Assignment_Notices::MIN_DAYS_WITHDRAW, for an answer that doesn't say: a notice can be
 * taken back in the app until the part is this many days after the congregation's today.
 */
internal const val DEFAULT_WITHDRAW_MIN_DAYS = 7
private val NOTICE_ID_PATTERN = Regex("[A-Za-z0-9_-]{1,64}")
/** An Overview item a notice can name (Assignment_Notices::TARGET_PATTERN). */
internal val NOTICE_TARGET_PATTERN =
    Regex("(?:meeting|service):[A-Za-z0-9_-]{1,64}|support:[A-Za-z0-9_-]{1,64}:(?:midweek|weekend)|talk:[A-Za-z0-9_-]{1,64}:(?:speaker|chairman|watchtower_reader|watchtower_conductor|opening_prayer|closing_prayer)|fsm:[A-Za-z0-9_-]{1,64}:[0-9]{4}-[0-9]{2}-[0-9]{2}")
/** The key of one of the publisher's own away periods (Participants::away_period_key). */
internal val AWAY_PERIOD_KEY_PATTERN = Regex("[0-9a-f]{64}")
private val AWAY_DAYS = setOf("both", "midweek", "weekend")
private val NOTICE_KINDS = setOf("midweek", "support", "service", "public_talk", "field_service")
private val NOTICE_STATUSES = setOf("sent", "seen")
internal const val MAX_CONGREGATION_MESSAGE_TITLE_CHARS = 120
internal const val MAX_CONGREGATION_MESSAGE_CHARS = 4000
/** Private_Media::MAX_ANNOUNCEMENT_BYTES. */
internal const val MAX_NOTICE_FILE_BYTES = 8L * 1024L * 1024L
/** A picture that says it is wider or higher gets no room set aside. */
private const val MAX_NOTICE_PICTURE_SIDE = 100_000
/** The files posted with one notice, together. */
internal const val MAX_NOTICE_FILES_TOTAL_BYTES = 11L * 1024L * 1024L
private const val MAX_CONGREGATION_MESSAGE_AUTHOR_CHARS = 190
private const val MAX_CONGREGATION_MESSAGE_ATTACHMENTS = 3
private val ALLOWED_NOTICE_CATEGORIES = setOf("general", "letters", "accounts", "schedules", "field_service")
private val ALLOWED_NOTICE_AUDIENCES = setOf("all", "elders", "ministerial_servants", "pioneers", "group")
private val MESSAGES_VERSION_PATTERN = Regex("[0-9a-f]{32}")
/** What GET /messages has that the phone may keep; see [JsonCodec.messagesForSavedCopy]. */
private val SAVED_NOTICE_BOARD_KEYS = setOf(
    "messages", "canSend", "canPropose", "canApprove", "version", "groups", "attachmentsEnabled", "attachmentsSetupMessage",
    "attachmentMaxBytes", "attachmentMaxTotalBytes", "maxAttachments", "textOptional",
)

// contracts/fixtures/mobile-notice-proposals-v1.json.
/** Notice_Proposals::CONTRACT_VERSION. */
private const val NOTICE_PROPOSALS_CONTRACT_VERSION = 1
/** Notice_Proposals::MAX_OPEN. */
internal const val MAX_NOTICE_PROPOSALS_WAITING = 50
/** Notice_Proposals::ANSWERED_LIST_LIMIT. */
internal const val MAX_NOTICE_PROPOSALS_ANSWERED = 20
/** Notice_Proposals::ANSWERED_DAYS, for an answer that doesn't say. */
internal const val DEFAULT_NOTICE_PROPOSAL_ANSWERED_DAYS = 30
/** A revision names the notice's files too: Notice_Proposals::revision() takes up to 212 characters. */
private const val MAX_NOTICE_REVISION_LENGTH = 212
/**
 * Most scopes one device can hold. WordPress grants a Coordinator 18–19 today; the
 * old limit of 16 made Android discard every administrator pairing the server had
 * already accepted. Keep this above the server's list (a test compares them).
 */
internal const val MAX_MOBILE_SCOPES = 48
private val SELF_REPORT_PIONEER_STATUSES = setOf("none", "regular", "special", "field_missionary")
/** Field_Service::CREDIT_PIONEER_STATUSES: whose reports have a box for credit hours. */
private val CREDIT_PIONEER_STATUSES = setOf("regular", "special", "field_missionary")

// contracts/fixtures/mobile-pioneer-hours-v1.json "limits" (Pioneer_Hours::MAX_MINUTES, ::NOTE_MAX_LENGTH).
/** Pioneer_Hours::CONTRACT_VERSION. */
private const val PIONEER_HOURS_CONTRACT_VERSION = 1
/** The most minutes, and the most credit minutes, one day of pioneer hours can hold: a whole day. */
internal const val MAX_PIONEER_DAY_MINUTES = 1440
/** The note on a day of pioneer hours; WordPress counts characters as this does. */
internal const val MAX_PIONEER_HOURS_NOTE_CODE_POINTS = 190
/** Bounds a hostile answer's goals; WordPress sends 600 a year and 50 a month. */
private const val MAX_PIONEER_GOAL_HOURS = 10_000
private const val PIONEER_HOURS_MONTHS = 12
/**
 * Pioneer_Hours::CREDIT_KINDS, in WordPress's display order: the approved assignments credit
 * hours can be for. The labels are in PioneerModels.kt (PIONEER_CREDIT_KIND_LABELS).
 */
internal val PIONEER_CREDIT_KINDS = listOf("ldc", "bethel", "assembly", "school", "hlc", "other")
/** What a kind looks like; WordPress keeps it in a 16-character ascii column. */
internal val PIONEER_CREDIT_KIND_PATTERN = Regex("[a-z_]{1,16}")
/** Generous bounds on the list of kinds and on one label, for a newer plugin's list. */
private const val MAX_PIONEER_CREDIT_KINDS = 32
private const val MAX_PIONEER_CREDIT_KIND_LABEL_CODE_POINTS = 80

// contracts/fixtures/mobile-auxiliary-pioneer-v1.json.
/** Auxiliary_Pioneer::CONTRACT_VERSION. */
private const val AUXILIARY_PIONEER_CONTRACT_VERSION = 1
/** Auxiliary_Pioneer::STATUSES. An application with any other status is left out. */
private val AUXILIARY_PIONEER_STATUSES = setOf("open", "approved", "declined", "withdrawn")
/** Auxiliary_Pioneer::REASONS: why a publisher cannot apply. Any other reason reads as a plain "cannot apply". */
internal val AUXILIARY_PIONEER_REASONS = setOf("not_active", "not_baptized", "already_pioneer", "already_continuous")
private val AUXILIARY_PIONEER_REASON_PATTERN = Regex("[a-z_]{1,32}")
/** Generous: WordPress offers at most two months (this one in its first week, and the next). */
private const val MAX_AUXILIARY_PIONEER_OPEN_MONTHS = 12
/** Generous bounds on Auxiliary_Pioneer's OWN_LIST_LIMIT (50), OPEN_LIST_LIMIT (500) and RECENT_LIST_LIMIT (50). */
private const val MAX_AUXILIARY_PIONEER_OWN_APPLICATIONS = 100
internal const val MAX_AUXILIARY_PIONEER_OPEN_APPLICATIONS = 500
private const val MAX_AUXILIARY_PIONEER_RECENT_APPLICATIONS = 100
/** A generous bound on Auxiliary_Pioneer::RECENT_DAYS (60). */
private const val MAX_AUXILIARY_PIONEER_RECENT_DAYS = 366
/** How a publisher leads a group in GET /me's groupLeader: its overseer or its assistant. */
private val GROUP_LEADER_ROLES = setOf("overseer", "assistant")
private val SELF_REPORT_SENDERS = setOf("you", "publisher", "someone-else", "congregation")
private const val MAX_TERRITORY_ROADS = 500
private const val MAX_TERRITORY_LABEL_CODE_POINTS = 160

// contracts/fixtures/mobile-privacy-notice-v1.json "limits".
internal const val PRIVACY_NOTICE_MIN_REVISION = 1
internal const val PRIVACY_NOTICE_MAX_REVISION = 999_999
internal const val PRIVACY_NOTICE_MAX_TEXT_CODE_POINTS = 6000
internal const val PRIVACY_NOTICE_MAX_LABEL_CODE_POINTS = 40
// territory_assignments.overseer_name and emergency_families.name are varchar(190), so the
// phone must accept a name that fills the whole column.
private const val MAX_STORED_NAME_CODE_POINTS = 190
private const val MAX_PARTICIPANT_DISPLAY_NAME_CHARS = 201
private const val MAX_TERRITORY_LOCALITY_CODE_POINTS = 190
private const val MAX_TERRITORY_ROAD_CODE_POINTS = 300
// Territory_Map_Cards::MAX_IMAGE_BYTES is a decimal two-million-byte protocol
// limit. Keep this value exact instead of rounding it up to two mebibytes.
internal const val MAX_TERRITORY_MAP_CARD_BYTES = 2_000_000
// One month of group report sheets as a PDF: a page or two per group, well under this.
internal const val MAX_FIELD_SERVICE_REPORT_PDF_BYTES = 8_000_000
private val CREDENTIAL_TIME_FORMAT = DateTimeFormatter
    .ofPattern("uuuu-MM-dd HH:mm:ss", Locale.ROOT)
    .withResolverStyle(ResolverStyle.STRICT)
private val WORDPRESS_TIMESTAMP_FORMAT = DateTimeFormatter
    .ofPattern("uuuu-MM-dd HH:mm:ss", Locale.ROOT)
    .withResolverStyle(ResolverStyle.STRICT)

object JsonCodec {
    internal val KNOWN_SERVER_SCOPES = setOf(
        "schedule:read",
        "assignments:self",
        "session:self",
        "territories:cards:read",
        "territories:request",
        "territories:complete",
        "territories:manage",
        "field-service:read",
        "field-service:write",
        "attendance:read",
        "attendance:write",
        "participants:read",
        "emergency:read",
        "schedule:candidates",
        "schedule:swap",
        "service-schedule:candidates",
        "service-schedule:swap",
        "public-talks:candidates",
        "public-talks:swap",
        "support-roster:candidates",
        "support-roster:swap",
        "participants:write",
    )
    internal val KNOWN_WP_ROLES = setOf(
        "clm_coordinator",
        "clm_service_overseer",
        "clm_secretary",
        "clm_group_overseer",
    )
    internal const val MAX_ROLE_LABEL_CHARS = 64

    fun confirmedSuccess(raw: String) {
        val json = strictObject(raw)
        require(json.length() == 1 && json.opt("success") == true) {
            "The server did not confirm success"
        }
    }

    fun credentials(
        server: String,
        raw: String,
        expectedDeviceId: String? = null,
        expectedMode: DeviceMode? = null,
        expectedScopes: List<String>? = null,
    ): MobileSession {
        val json = shallowObject(raw)
        val normalizedServer = PairingPayloadParser.validateServer(server)
        require(normalizedServer == server) { "The credential server is not normalized" }
        val deviceId = json.getString("deviceId")
        require(DEVICE_ID_PATTERN.matches(deviceId)) { "Invalid credential device binding" }
        require(expectedDeviceId == null || deviceId == expectedDeviceId) {
            "The refreshed credentials belong to a different device"
        }
        val scopes = validatedScopes(json)
        val mode = DeviceMode.fromWire(json.getString("mode"))
        validateModeScopes(mode, scopes)
        require(expectedMode == null || mode == expectedMode) {
            "The refreshed credentials changed the device mode"
        }
        if (expectedScopes != null) {
            val expected = expectedScopes.toSet()
            val actual = scopes.toSet()
            // The server may additively widen admin scopes on refresh when the
            // WordPress account gains capability (no re-pair ceremony). The
            // device key is unchanged and every scope stays server-derived.
            // Shrinks and mode changes never apply silently.
            if (actual == expected) {
                // Unchanged: the common case.
            } else {
                require(mode == DeviceMode.ADMIN) {
                    "The refreshed credentials changed the device scopes"
                }
                require(actual.containsAll(expected)) {
                    "The refreshed credentials removed device scopes"
                }
                require(actual.all { it in KNOWN_SERVER_SCOPES }) {
                    "The refreshed credentials granted unknown scopes"
                }
            }
        }
        val accessToken = json.getString("accessToken")
        val refreshToken = json.getString("refreshToken")
        require(CREDENTIAL_PATTERN.matches(accessToken)) { "Invalid access credential format" }
        require(CREDENTIAL_PATTERN.matches(refreshToken)) { "Invalid refresh credential format" }
        require(accessToken != refreshToken) { "Access and refresh credentials must be distinct" }
        val accessExpiresAt = json.getString("accessExpiresAt")
        val refreshExpiresAt = json.getString("refreshExpiresAt")
        val accessExpiry = credentialTime(accessExpiresAt, "access")
        val refreshExpiry = credentialTime(refreshExpiresAt, "refresh")
        require(refreshExpiry.isAfter(accessExpiry)) {
            "The refresh credential must outlive the access credential"
        }
        return MobileSession(
            server = normalizedServer,
            deviceId = deviceId,
            mode = mode,
            scopes = scopes,
            accessToken = accessToken,
            accessExpiresAt = accessExpiresAt,
            refreshToken = refreshToken,
            refreshExpiresAt = refreshExpiresAt,
        )
    }

    fun profile(
        raw: String,
        expectedDeviceId: String? = null,
        expectedMode: DeviceMode? = null,
        allowedScopes: List<String>? = null,
    ): DeviceProfile {
        val json = shallowObject(raw)
        val participant = json.getJSONObject("participant")
        val deviceId = json.getString("deviceId")
        require(DEVICE_ID_PATTERN.matches(deviceId)) {
            "Invalid profile device binding"
        }
        require(expectedDeviceId == null || deviceId == expectedDeviceId) {
            "The profile belongs to a different device"
        }
        val mode = DeviceMode.fromWire(json.getString("mode"))
        require(expectedMode == null || mode == expectedMode) {
            "The profile changed the device mode"
        }
        val scopes = validatedScopes(json)
        validateModeScopes(mode, scopes)
        require(allowedScopes == null || allowedScopes.toSet().containsAll(scopes)) {
            "The profile expanded the device scopes"
        }
        val wpRole = json.opt("wpRole")?.let { value ->
            when (value) {
                JSONObject.NULL -> null
                // The role is display-only, so a slug from a newer plugin is
                // dropped rather than failing the whole profile.
                is String -> value.takeIf { it in KNOWN_WP_ROLES }
                else -> throw IllegalArgumentException("Invalid WordPress role")
            }
        }
        val wpRoleLabel = json.opt("wpRoleLabel")?.let { value ->
            when (value) {
                JSONObject.NULL -> null
                is String -> value.trim().takeIf(String::isNotEmpty)?.also {
                    require(it.length <= MAX_ROLE_LABEL_CHARS) { "WordPress role label is too long" }
                    require(it.none(Character::isISOControl)) { "WordPress role label contains invalid characters" }
                }
                else -> throw IllegalArgumentException("Invalid WordPress role label")
            }
        }
        val isAdministrator = when (val value = json.opt("isAdministrator")) {
            null -> false
            JSONObject.NULL -> false
            is Boolean -> value
            else -> throw IllegalArgumentException("Invalid administrator flag")
        }
        val canViewAttendance = optionalBooleanFlag(json, "canViewAttendance", "attendance read flag")
        val canEditAttendance = optionalBooleanFlag(json, "canEditAttendance", "attendance edit flag")
        val canManageShepherding = optionalBooleanFlag(json, "canManageShepherding", "shepherding access flag")
        // Only a publisher phone leads a group here: an administrator phone keeps its own scopes.
        val groupLeader = if (mode == DeviceMode.PARTICIPANT) groupLeaderAccess(json.opt("groupLeader")) else null
        return DeviceProfile(
            deviceId = deviceId,
            mode = mode,
            scopes = scopes,
            participant = ParticipantIdentity(
                id = participant.nullableString("participantId"),
                displayName = participant.nullableString("displayName"),
            ),
            accessExpiresAt = json.getString("accessExpiresAt"),
            refreshExpiresAt = json.getString("refreshExpiresAt"),
            wpRole = wpRole,
            wpRoleLabel = wpRoleLabel,
            isAdministrator = isAdministrator,
            canViewAttendance = canViewAttendance,
            canEditAttendance = canEditAttendance,
            attendanceEntry = if (canViewAttendance) null else attendanceEntryDays(json.opt("attendanceEntry")),
            canManageShepherding = canManageShepherding,
            groupLeader = groupLeader,
            privacyNotice = privacyNotice(json.opt("privacyNotice")),
            emergencyInfoRequest = emergencyInfoRequest(json.opt("emergencyInfoRequest")),
            // Extras from plugin 0.1.240, present only when true: anything else reads as "no".
            pioneerHours = json.opt("pioneerHours") == true,
            // From plugin 0.1.269, the same way. A regular pioneer's answer wins if both came.
            pioneerHoursAuxiliary = json.opt("pioneerHoursAuxiliary") == true && json.opt("pioneerHours") != true,
            // A special pioneer or field missionary, the same way.
            pioneerHoursTotals = json.opt("pioneerHoursTotals") == true && json.opt("pioneerHours") != true &&
                json.opt("pioneerHoursAuxiliary") != true,
            // From plugin 0.1.290, once the congregation gives cards to publishers.
            personalTerritories = json.opt("personalTerritories") == true,
            // From plugin 0.1.308, once this publisher is approved for public witnessing.
            publicWitnessing = json.opt("publicWitnessing") == true,
            // From plugin 0.1.346, when assigned a maintenance card or managing maintenance.
            maintenance = json.opt("maintenance") == true,
            canDecideAuxiliaryPioneer = mode == DeviceMode.ADMIN && json.opt("canDecideAuxiliaryPioneer") == true,
        )
    }

    /** GET /me's emergencyInfoRequest, or null when there is none to show; a malformed one never fails the profile. */
    internal fun emergencyInfoRequest(value: Any?): EmergencyInfoRequest? {
        val json = value as? JSONObject ?: return null
        val revision = (json.opt("revision") as? Int)?.takeIf { it in 1..999_999 } ?: return null
        val message = (json.opt("message") as? String)?.trim()
            ?.takeIf { it.isNotEmpty() && it.codePointCount(0, it.length) <= MAX_EMERGENCY_INFO_REQUEST_MESSAGE_CODE_POINTS }
            ?: return null
        val requestedAt = (json.opt("requestedAt") as? String)?.trim().orEmpty()
        val familyId = (json.opt("familyId") as? String)?.trim().orEmpty()
        val familyName = (json.opt("familyName") as? String)?.trim().orEmpty()
        if (familyId.isEmpty()) return null
        return EmergencyInfoRequest(
            revision = revision,
            message = message,
            requestedAt = requestedAt,
            familyId = familyId,
            familyName = familyName,
            hasRecord = json.opt("hasRecord") == true,
        )
    }

    /**
     * GET /me's privacyNotice (plugin 0.1.239), or null when there is none to show. Anything
     * missing or malformed counts as "no notice" instead of failing the whole profile, so the
     * app is never blocked by an answer it cannot read. Line breaks are kept; other control
     * characters are dropped.
     */
    internal fun privacyNotice(value: Any?): PrivacyNotice? {
        val json = value as? JSONObject ?: return null
        val revision = (json.opt("revision") as? Int)
            ?.takeIf { it in PRIVACY_NOTICE_MIN_REVISION..PRIVACY_NOTICE_MAX_REVISION }
            ?: return null
        val text = (json.opt("text") as? String)
            ?.replace("\r\n", "\n")
            ?.replace('\r', '\n')
            ?.filter { it == '\n' || it == '\t' || !Character.isISOControl(it) }
            ?.takeIf { it.isNotBlank() && it.codePointCount(0, it.length) <= PRIVACY_NOTICE_MAX_TEXT_CODE_POINTS }
            ?: return null
        val buttonLabel = (json.opt("buttonLabel") as? String)?.trim()
            ?.takeIf { it.isNotEmpty() && it.codePointCount(0, it.length) <= PRIVACY_NOTICE_MAX_LABEL_CODE_POINTS }
            ?.takeIf { it.none(Character::isISOControl) }
            ?: return null
        return PrivacyNotice(revision = revision, text = text, buttonLabel = buttonLabel)
    }

    /**
     * POST /privacy-notice/acknowledgement's answer: WordPress must confirm the revision this
     * phone sent, or the notice stays on screen.
     */
    fun privacyNoticeAcknowledged(raw: String, revision: Int) {
        val json = shallowObject(raw)
        require(json.opt("acknowledged") == true && json.opt("revision") == revision) {
            "The congregation site did not confirm it. Please try again."
        }
    }

    /**
     * GET /me's groupLeader (plugin 0.1.226), or null when he leads no group. It only adds a
     * section to the Field service page, so anything missing or malformed counts as "leads no
     * group" instead of failing the whole profile; WordPress checks leadership on every request.
     */
    internal fun groupLeaderAccess(value: Any?): GroupLeaderAccess? {
        val json = value as? JSONObject ?: return null
        val groupsJson = json.opt("groups") as? JSONArray ?: return null
        if (groupsJson.length() !in 1..MAX_TERRITORY_GROUPS) return null
        val groups = (0 until groupsJson.length()).map { index ->
            val group = groupsJson.opt(index) as? JSONObject ?: return null
            val id = (group.opt("id") as? Int)?.takeIf { it > 0 } ?: return null
            val label = (group.opt("label") as? String)?.trim()
                ?.takeIf { it.isNotEmpty() && it.codePointCount(0, it.length) <= MAX_TERRITORY_LABEL_CODE_POINTS }
                ?.takeIf { it.none(Character::isISOControl) }
                ?: return null
            val role = (group.opt("role") as? String)?.takeIf { it in GROUP_LEADER_ROLES } ?: return null
            LedGroup(id = id, label = label, role = role)
        }
        if (groups.map(LedGroup::id).distinct().size != groups.size) return null
        val canReadReports = json.opt("canReadReports") as? Boolean ?: return null
        val canEnterMissingReports = when (val flag = json.opt("canEnterMissingReports")) {
            null, JSONObject.NULL -> false
            is Boolean -> flag
            else -> return null
        }
        if (!canReadReports) return null
        return GroupLeaderAccess(
            groups = groups,
            canReadReports = true,
            canEnterMissingReports = canEnterMissingReports,
        )
    }

    private fun optionalBooleanFlag(json: JSONObject, key: String, description: String): Boolean =
        when (val value = json.opt(key)) {
            null, JSONObject.NULL -> false
            is Boolean -> value
            else -> throw IllegalArgumentException("Invalid $description")
        }

    private fun validatedScopes(json: JSONObject): List<String> {
        val scopes = json.getJSONArray("scopes").toStringList()
        require(scopes.size in 1..MAX_MOBILE_SCOPES && scopes.distinct().size == scopes.size) {
            "Invalid mobile scope set"
        }
        require(scopes.all(CREDENTIAL_SCOPE_PATTERN::matches)) {
            "Invalid mobile scope format"
        }
        return scopes
    }

    private fun validateModeScopes(mode: DeviceMode, scopes: List<String>) {
        require(mode == DeviceMode.ADMIN || scopes.none { it.startsWith("territories:") }) {
            "Participant credentials cannot grant territory access"
        }
    }

    fun schedule(raw: String): Schedule {
        val json = shallowObject(raw)
        val contractVersion = json.mobileContractVersion()
        val terminology = terminology(json.optJSONObject("terminology"))
        val supportRoles = supportRoles(json.optJSONObject("supportRoles"))
        val serviceKinds = serviceKinds(json.optJSONObject("serviceKinds"))
        val weeks = json.getJSONArray("weeks").mapObjects { week ->
            val explicitCancelled = week.opt("cancelled") as? Boolean
            val explicitReadOnly = week.opt("readOnly") as? Boolean
            val explicitArchived = week.opt("archived") as? Boolean
            val explicitCanEdit = week.opt("canEdit") as? Boolean
            val explicitCanClear = week.opt("canClear") as? Boolean
            val hasRequiredActionState = contractVersion < 2 || (
                explicitCancelled != null &&
                    explicitReadOnly != null &&
                    explicitArchived != null &&
                    explicitCanEdit != null &&
                    explicitCanClear != null
                )
            val cancelled = if (contractVersion >= 2) {
                explicitCancelled ?: false
            } else {
                week.optBoolean("cancelled", false)
            }
            val readOnly = if (contractVersion >= 2) {
                explicitReadOnly ?: true
            } else {
                week.optBoolean("readOnly", false)
            }
            val archived = if (contractVersion >= 2) {
                explicitArchived ?: false
            } else {
                week.optBoolean("archived", false)
            }
            val canEdit = if (contractVersion >= 2) {
                hasRequiredActionState && explicitCanEdit == true
            } else {
                week.optBoolean("canEdit", !cancelled && !readOnly)
            } && !readOnly && !cancelled && !archived
            val canClear = if (contractVersion >= 2) {
                hasRequiredActionState && explicitCanClear == true
            } else {
                week.optBoolean("canClear", !readOnly)
            } && !readOnly && !archived
            MeetingWeek(
                id = week.getString("id"),
                weekDate = week.getString("weekDate"),
                bibleReading = week.optString("bibleReading"),
                meetingDate = week.getString("meetingDate"),
                sundayDate = week.getString("sundayDate"),
                cancelled = cancelled,
                rowVersion = week.getString("rowVersion"),
                parts = week.getJSONArray("parts").mapObjects { part ->
                    val circuitVisitRole = part.optionalBoundedText(
                        "circuitVisitRole",
                        MAX_CIRCUIT_VISIT_ROLE_CODE_POINTS,
                    )
                    val isExternalServiceTalk = circuitVisitRole == "serviceTalk"
                    val assignmentPayload = part.getJSONArray("assignments")
                    // The circuit overseer's Service Talk is deliberately external to the
                    // participant roster. Even a contradictory response must remain read-only.
                    val assignments = if (isExternalServiceTalk) {
                        emptyList()
                    } else {
                        assignmentPayload.mapObjects(::partAssignment)
                    }
                    val explicitSlots = part.optJSONArray("assignmentSlots")
                    MeetingPart(
                        id = part.getString("id"),
                        section = part.getString("section"),
                        partNumber = part.getInt("partNumber"),
                        title = part.getString("title"),
                        duration = part.nullableInt("duration"),
                        partType = part.getString("partType"),
                        songNumber = part.nullableInt("songNumber"),
                        startTimeOverride = part.optionalScheduleTime("startTimeOverride"),
                        assignments = assignments,
                        externalSpeakerName = part.optionalBoundedText(
                            "externalSpeakerName",
                            MAX_EXTERNAL_SPEAKER_NAME_CODE_POINTS,
                        ),
                        circuitVisitRole = circuitVisitRole,
                        delegated = part.optBoolean("delegated", false),
                        assignmentSlots = when {
                            isExternalServiceTalk -> emptyList()
                            explicitSlots != null -> explicitSlots.mapObjects { slot ->
                                val assignment = slot.optJSONObject("assignment")?.let(::partAssignment)
                                val explicitCanChange = slot.opt("canChange") as? Boolean
                                val explicitSlotCanClear = slot.opt("canClear") as? Boolean
                                val hasRequiredSlotPolicy = contractVersion < 2 ||
                                    (explicitCanChange != null && explicitSlotCanClear != null)
                                AssignmentSlot(
                                    role = slot.getString("role"),
                                    assignment = assignment,
                                    canChange = if (contractVersion >= 2) {
                                        hasRequiredSlotPolicy && explicitCanChange == true
                                    } else {
                                        slot.optBoolean("canChange", canEdit)
                                    } && canEdit,
                                    canClear = if (contractVersion >= 2) {
                                        hasRequiredSlotPolicy && explicitSlotCanClear == true
                                    } else {
                                        slot.optBoolean("canClear", canClear && assignment != null)
                                    } && canClear && assignment != null,
                                    actionReasonCode = slot.nonBlankString("actionReasonCode"),
                                    actionReason = slot.nonBlankString("actionReason"),
                                    classroom = slot.nonBlankString("classroom") ?: assignment?.classroom ?: "main",
                                )
                            }
                            contractVersion >= 2 -> assignments.map { assignment ->
                                AssignmentSlot(
                                    role = assignment.role,
                                    assignment = assignment,
                                    canChange = false,
                                    canClear = false,
                                    actionReasonCode = "mobile_contract_slots_missing",
                                    actionReason =
                                        "Refresh the schedule before making changes. " +
                                            "If this continues, update the WordPress plugin.",
                                    classroom = assignment.classroom,
                                )
                            }
                            else -> assignments.map { assignment ->
                                AssignmentSlot(
                                    role = assignment.role,
                                    assignment = assignment,
                                    canChange = canEdit,
                                    canClear = canClear,
                                    actionReasonCode = week.nonBlankString("actionReasonCode"),
                                    actionReason = week.nonBlankString("actionReason"),
                                    classroom = assignment.classroom,
                                )
                            }
                        },
                    )
                },
                supportAssignments = week.optionalArray("supportAssignments").mapObjects { assignment ->
                    val role = assignment.getString("role")
                    SupportAssignment(
                        id = assignment.getString("id"),
                        role = role,
                        participantId = assignment.getString("participantId"),
                        displayName = assignment.getString("displayName"),
                        roleLabel = assignment.nonBlankString("roleLabel")
                            ?: supportRoles[role]?.label
                            ?: readableWireValue(role),
                        meetingScope = assignment.nonBlankString("meetingScope")
                            ?: supportRoles[role]?.meetingScope
                            ?: "both",
                        // An older plugin doesn't say, and kept every role open; a value that
                        // isn't a real JSON boolean takes no new name.
                        roleEnabled = !assignment.has("roleEnabled") || assignment.opt("roleEnabled") == true,
                        draft = assignment.opt("draft") == true,
                    )
                },
                supportCopy = supportCopy(week),
                studentSlips = studentSlips(week),
                supportPolicy = week.optJSONObject("supportPolicy")?.let(::supportPolicy),
                cancelledMeeting = when {
                    cancelled -> null
                    week.opt("midweekCancelled") == true -> "midweek"
                    week.opt("weekendCancelled") == true -> "weekend"
                    else -> null
                },
                nominalMeetingDate = week.nonBlankString("nominalMeetingDate")
                    ?: week.getString("meetingDate"),
                circuitVisit = week.optBoolean("circuitVisit", false),
                rescheduled = week.optBoolean("rescheduled", false),
                readOnly = readOnly,
                canEdit = canEdit,
                canClear = canClear,
                actionReasonCode = week.nonBlankString("actionReasonCode"),
                actionReason = week.nonBlankString("actionReason"),
                weekendDate = week.nonBlankString("weekendDate")
                    ?: week.getString("sundayDate"),
                scheduleMonth = week.nonBlankString("scheduleMonth"),
                archived = archived,
            )
        }
        val canManagePublicTalks = json.actionFlag("canManagePublicTalks", contractVersion, false)
        // An older plugin doesn't mark such a talk, but says that the whole week is cancelled.
        val cancelledWeekends = weeks.filter { it.cancels("weekend") }.map { it.weekendDate }.toSet()
        // Extras: absent before plugin 0.1.329, which published every name at once.
        val unpublishedMonths = unpublishedMonths(json)
        val drafts = json.optJSONArray("drafts")?.let(::scheduleDraftSummaries)
        return Schedule(
            from = json.getString("from"),
            to = json.getString("to"),
            weeks = weeks,
            serviceAssignments = json.optionalArray("serviceAssignments").mapObjects { assignment ->
                serviceAssignment(
                    assignment = assignment,
                    configuredKinds = serviceKinds,
                    requireExpectedToken = contractVersion >= 2,
                    requireActionPolicy = contractVersion >= 2,
                )
            },
            publicTalks = json.optionalArray("publicTalks")
                .mapObjects { talk -> publicTalk(talk, contractVersion) }
                .map { if (it.date in cancelledWeekends) it.copy(weekendCancelled = true) else it }
                .filter { canManagePublicTalks || !it.weekendCancelled }
                .map { talk ->
                    if (drafts != null) talk else withoutDraftNames(talk, unpublishedMonths[DraftKind.PUBLIC_TALKS].orEmpty())
                },
            // Extra: absent before plugin 0.1.325, and a malformed weekend is left out.
            weekends = scheduleWeekends(json).filterNot { it.date in cancelledWeekends },
            contractVersion = contractVersion,
            terminology = terminology,
            supportRoles = supportRoles,
            serviceKinds = serviceKinds,
            canManagePublicTalks = canManagePublicTalks,
            canExportPublicTalks = json.actionFlag(
                "canExportPublicTalks",
                contractVersion,
                false,
            ),
            // Extra: absent from plugins before 0.1.201, which have no programme routes.
            canManagePublicTalkProgramme = json.optBoolean("canManagePublicTalkProgramme", false),
            // Extra: a malformed list offers no group choices rather than losing the schedule.
            hospitalityGroupChoices = json.optJSONArray("hospitalityGroupChoices")?.let { choices ->
                runCatching { hospitalityGroups(choices) }.getOrNull()
            },
            siteToday = json.nonBlankString("today"),
            siteTimezone = json.optionalTimezone("timezone"),
            congregationName = json.optionalBoundedText(
                key = "congregationName",
                maxCodePoints = MAX_CONGREGATION_NAME_CODE_POINTS,
            )?.let { name ->
                boundedTerritoryText(
                    value = name,
                    label = "congregation name",
                    maxCodePoints = MAX_CONGREGATION_NAME_CODE_POINTS,
                )
            },
            // Extra: malformed notices are left out rather than losing the schedule.
            publisherNotices = json.optJSONArray("publisherNotices")?.let {
                runCatching { publisherNoticeList(it) }.getOrNull()
            },
            // Extra: absent before plugin 0.1.204, which has neither screen.
            canManageFieldServiceMeetings = json.opt("canManageFieldServiceMeetings") == true,
            canManageShepherding = json.opt("canManageShepherding") == true,
            canManageGroupVisits = json.opt("canManageGroupVisits") == true,
            specialEvents = scheduleSpecialEvents(json),
            canManageSpecialEvents = json.opt("canManageSpecialEvents") == true,
            // Extras: absent before plugin 0.1.240, and for an account that answers no applications.
            canDecideAuxiliaryPioneer = json.opt("canDecideAuxiliaryPioneer") == true,
            auxiliaryPioneerOpenCount = (json.opt("auxiliaryPioneerOpenCount") as? Int)
                ?.takeIf { json.opt("canDecideAuxiliaryPioneer") == true && it in 0..MAX_AUXILIARY_PIONEER_OPEN_APPLICATIONS },
            unpublishedMonths = unpublishedMonths,
            drafts = drafts,
        )
    }

    /**
     * A talk as those who plan no schedule are sent it: the names that wait are not in it. Those
     * places, and the empty ones of a month that is not published, are not published yet.
     */
    private fun withoutDraftNames(talk: PublicTalk, unpublished: Set<YearMonth>): PublicTalk {
        val empty = if (talk.draftMonth in unpublished) {
            buildSet {
                if (talk.speakerName.isBlank()) add(DraftTalkRole.SPEAKER)
                if (talk.chairmanName.isNullOrBlank()) add(DraftTalkRole.CHAIRMAN)
                if (talk.watchtowerReaderName.isNullOrBlank()) add(DraftTalkRole.WATCHTOWER_READER)
            }
        } else {
            emptySet()
        }
        return talk.copy(draftRoles = emptySet(), notPublished = talk.draftRoles + empty)
    }

    /** The months that are not published, of the schedules this app knows. */
    private fun unpublishedMonths(json: JSONObject): Map<DraftKind, Set<YearMonth>> {
        val months = json.optJSONObject("unpublishedMonths") ?: return emptyMap()
        return DraftKind.entries.mapNotNull { kind ->
            val listed = months.optJSONArray(kind.wire) ?: return@mapNotNull null
            val known = List(minOf(listed.length(), MAX_DRAFT_MONTHS)) { index -> yearMonthOrNull(listed.opt(index)) }
            known.filterNotNull().toSet().takeIf(Set<YearMonth>::isNotEmpty)?.let { kind to it }
        }.toMap()
    }

    /** A summary this app cannot read (another schedule, another shape) is left out rather than losing the others. */
    private fun scheduleDraftSummaries(drafts: JSONArray): List<ScheduleDraft> =
        List(minOf(drafts.length(), MAX_SCHEDULE_DRAFTS)) { index ->
            drafts.optJSONObject(index)?.let { runCatching { scheduleDraft(it) }.getOrNull() }
        }.filterNotNull().distinctBy { it.kind to it.month }

    private fun scheduleDraft(json: JSONObject): ScheduleDraft {
        val waiting = json.strictInt("waiting")?.takeIf { it >= 0 }
        return ScheduleDraft(
            kind = DraftKind.fromWire(json.requiredString("kind", "draft schedule"))
                ?: throw IllegalArgumentException("Unknown draft schedule"),
            month = yearMonthOrNull(json.opt("month")) ?: throw IllegalArgumentException("Invalid draft month"),
            published = json.opt("published") as? Boolean ?: throw IllegalArgumentException("Missing draft state"),
            waiting = waiting ?: throw IllegalArgumentException("Invalid number of waiting names"),
            people = json.strictInt("people")?.takeIf { it >= 0 } ?: waiting,
            firstDate = (json.opt("firstDate") as? String)?.let(::dateOrNull),
            daysLeft = json.strictInt("daysLeft")?.takeIf { it >= 0 },
            urgent = json.opt("urgent") == true,
        )
    }

    /** GET /schedule-drafts for one month of one schedule. */
    fun scheduleDraftDetail(raw: String): ScheduleDraftDetail = draftDetail(strictObject(raw))

    private fun draftDetail(json: JSONObject): ScheduleDraftDetail {
        val picks = json.getJSONArray("picks")
        require(picks.length() <= MAX_DRAFT_PICKS) { "The draft contains too many names" }
        return ScheduleDraftDetail(
            draft = scheduleDraft(json),
            archived = json.opt("archived") == true,
            stateToken = json.stateToken("stateToken") ?: throw IllegalArgumentException("Missing draft state"),
            withoutApp = json.strictInt("withoutApp")?.takeIf { it >= 0 } ?: 0,
            picks = picks.mapObjects { pick ->
                ScheduleDraftPick(
                    date = validatedDate(pick.requiredString("date", "draft date"), "draft"),
                    held = pick.opt("held") != false,
                    name = pick.optionalBoundedText("name", MAX_DRAFT_TEXT_CODE_POINTS).orEmpty(),
                    label = pick.optionalBoundedText("label", MAX_DRAFT_TEXT_CODE_POINTS).orEmpty(),
                    context = pick.optionalBoundedText("context", MAX_DRAFT_TEXT_CODE_POINTS).orEmpty(),
                    problem = (pick.opt("problem") as? String)?.let(DraftProblem::fromWire),
                    noApp = pick.opt("noApp") == true,
                )
            },
            offlineFollowUp = json.optJSONArray("offlineFollowUp")?.let(::offlineFollowUp).orEmpty(),
        )
    }

    private fun offlineFollowUp(items: JSONArray): List<OfflineFollowUpPick> {
        // A conductor who is replaced has a line beside the one who takes his place.
        require(items.length() <= 2 * MAX_DRAFT_PICKS) { "The draft contains too many people without the app" }
        return items.mapObjects { item ->
            OfflineFollowUpPick(
                date = validatedDate(item.requiredString("date", "draft date"), "draft"),
                participantId = item.optionalBoundedText("participantId", 64)?.ifEmpty { null },
                name = item.optionalBoundedText("name", MAX_DRAFT_TEXT_CODE_POINTS).orEmpty(),
                label = item.optionalBoundedText("label", MAX_DRAFT_TEXT_CODE_POINTS).orEmpty(),
                context = item.optionalBoundedText("context", MAX_DRAFT_TEXT_CODE_POINTS).orEmpty(),
            )
        }
    }

    /** POST /schedule-drafts/publish. */
    fun publishedScheduleDraft(raw: String): PublishedScheduleDraft {
        val json = strictObject(raw)
        return PublishedScheduleDraft(
            detail = draftDetail(json),
            told = json.strictInt("told")?.takeIf { it >= 0 } ?: throw IllegalArgumentException("Invalid number of people told"),
        )
    }

    private fun yearMonthOrNull(value: Any?): YearMonth? =
        (value as? String)?.takeIf(YEAR_MONTH_PATTERN::matches)?.let { runCatching { YearMonth.parse(it) }.getOrNull() }

    private fun scheduleWeekends(json: JSONObject): List<WeekendMeeting> {
        val weekends = json.optJSONArray("weekends") ?: return emptyList()
        return List(minOf(weekends.length(), MAX_SCHEDULE_WEEKENDS)) { index ->
            weekends.optJSONObject(index)?.let { runCatching { weekendMeeting(it) }.getOrNull() }
        }.filterNotNull().distinctBy(WeekendMeeting::date).sortedBy(WeekendMeeting::date)
    }

    private fun weekendMeeting(json: JSONObject) = WeekendMeeting(
        date = validatedDate(json.requiredString("date", "weekend date"), "weekend").toString(),
        circuitVisit = json.optJSONObject("circuitVisit")?.let { visit ->
            CircuitVisitWeekend(
                eventId = visit.recordId("eventId", "circuit overseer visit"),
                overseerName = visit.optionalBoundedText("overseerName", MAX_SPECIAL_EVENT_CIRCUIT_OVERSEER_CHARS),
                publicTalkTitle = visit.optionalBoundedText("publicTalkTitle", MAX_SPECIAL_EVENT_SERVICE_TALK_CHARS),
                concludingTalkTitle = visit.optionalBoundedText("concludingTalkTitle", MAX_SPECIAL_EVENT_SERVICE_TALK_CHARS),
                closingSongNumber = visit.nullableInt("closingSongNumber"),
                watchtowerMinutes = visit.strictInt("watchtowerMinutes")?.takeIf { it > 0 } ?: 30,
            )
        },
        conductor = json.optJSONObject("conductor")?.let(::watchtowerConductor),
    )

    private fun watchtowerConductor(json: JSONObject) = WatchtowerConductor(
        participantId = json.nullableString("participantId")?.ifBlank { null },
        name = json.optionalBoundedText("name", MAX_PARTICIPANT_DISPLAY_NAME_CHARS),
        regular = json.opt("regular") != false,
        needed = json.opt("needed") == true,
        reason = json.optionalBoundedText("reason", MAX_CONDUCTOR_REASON_CHARS),
        version = json.nonBlankString("version"),
        draft = json.opt("draft") == true,
    )

    /** GET /public-talks/conductor-candidates. */
    fun conductorChoices(raw: String): ConductorChoices {
        val json = shallowObject(raw)
        return ConductorChoices(
            conductor = json.optJSONObject("conductor")?.let(::watchtowerConductor),
            candidates = json.getJSONArray("candidates").mapObjects { candidate(it, requireGroupId = false) },
        )
    }

    fun ownAssignments(raw: String): OwnAssignments {
        val json = shallowObject(raw)
        val contractVersion = json.mobileContractVersion()
        val terminology = terminology(json.optJSONObject("terminology"))
        val from = validatedDate(json.getString("from"), "assignment range start")
        val to = validatedDate(json.getString("to"), "assignment range end")
        require(from <= to) { "The assignment date range is invalid" }
        return OwnAssignments(
            from = from.toString(),
            to = to.toString(),
            noNextPublicTalk = json.has("nextPublicTalk") && json.isNull("nextPublicTalk"),
            assignments = json.getJSONArray("assignments").mapObjects { assignment ->
                OwnAssignment(
                    weekId = assignment.getString("weekId"),
                    meetingDate = assignment.getString("meetingDate"),
                    cancelled = assignment.getBoolean("cancelled"),
                    partId = assignment.getString("partId"),
                    section = assignment.getString("section"),
                    partNumber = assignment.getInt("partNumber"),
                    title = assignment.getString("title"),
                    role = assignment.getString("role"),
                    assignmentId = assignment.getString("assignmentId"),
                    roleLabel = assignment.nonBlankString("roleLabel")
                        ?: readableWireValue(assignment.getString("role")),
                    nominalMeetingDate = assignment.nonBlankString("nominalMeetingDate")
                        ?: assignment.getString("meetingDate"),
                    circuitVisit = assignment.optBoolean("circuitVisit", false),
                    rescheduled = assignment.optBoolean("rescheduled", false),
                    classroom = assignment.nonBlankString("classroom") ?: "main",
                    classroomLabel = assignment.nonBlankString("classroomLabel"),
                )
            },
            supportAssignments = json.optionalArray("supportAssignments").mapObjects { assignment ->
                OwnSupportAssignment(
                    assignmentId = assignment.getString("assignmentId"),
                    weekId = assignment.getString("weekId"),
                    meetingDate = assignment.getString("meetingDate"),
                    sundayDate = assignment.getString("sundayDate"),
                    cancelled = assignment.getBoolean("cancelled"),
                    role = assignment.getString("role"),
                    roleLabel = assignment.nonBlankString("roleLabel")
                        ?: readableWireValue(assignment.getString("role")),
                    nominalMeetingDate = assignment.nonBlankString("nominalMeetingDate")
                        ?: assignment.getString("meetingDate"),
                    circuitVisit = assignment.optBoolean("circuitVisit", false),
                    rescheduled = assignment.optBoolean("rescheduled", false),
                    meetingScope = assignment.nonBlankString("meetingScope") ?: "midweek",
                    weekendDate = assignment.nonBlankString("weekendDate")
                        ?: assignment.getString("sundayDate"),
                )
            },
            serviceAssignments = json.optionalArray("serviceAssignments").mapObjects { assignment ->
                serviceAssignment(
                    assignment = assignment,
                    requireActionPolicy = contractVersion >= 2,
                )
            },
            publicTalkAssignments = json.optionalArray("publicTalkAssignments").mapObjects { assignment ->
                OwnPublicTalkAssignment(
                    talkId = assignment.getString("talkId"),
                    date = assignment.getString("date"),
                    talkNumber = assignment.nullableInt("talkNumber"),
                    title = assignment.getString("title"),
                    status = assignment.getString("status"),
                    role = assignment.getString("role"),
                    roleLabel = assignment.nonBlankString("roleLabel")
                        ?: readableWireValue(assignment.getString("role")),
                )
            },
            contractVersion = contractVersion,
            terminology = terminology,
            overview = json.optJSONObject("overview")?.let {
                assignmentOverview(it, from, to)
            },
            // Extra: a malformed block hides away dates and notices rather than the assignments.
            selfService = json.optJSONObject("selfService")?.let { runCatching { selfService(it) }.getOrNull() },
            // Extra too, absent before plugin 0.1.204: an item WordPress can't describe is left out alone.
            fieldServiceMeetings = ownFieldServiceMeetings(json),
            shepherdingVisits = ownShepherdingVisits(json),
            groupVisits = ownGroupVisits(json),
            awayTalkAssignments = ownAwayTalkAssignments(json),
            specialEvents = ownSpecialEvents(json),
            witnessingShifts = ownWitnessingShifts(json),
        )
    }

    private fun ownAwayTalkAssignments(json: JSONObject): List<OwnAwayTalkAssignment> {
        val array = json.optJSONArray("awayTalkAssignments") ?: return emptyList()
        if (array.length() > 200) return emptyList()
        return List(array.length()) { index ->
            val row = array.optJSONObject(index) ?: return@List null
            val id = row.nullableString("id")?.takeIf(PROGRAMME_ID::matches) ?: return@List null
            val date = row.nullableString("date")?.let(::dateOrNull)?.toString() ?: return@List null
            OwnAwayTalkAssignment(
                id = id,
                date = date,
                talkNumber = row.strictInt("talkNumber")?.takeIf { it in 1..999 },
                title = row.optString("title").trim().take(200),
                destination = row.optString("destination").trim().take(120),
            )
        }.filterNotNull()
    }

    /**
     * Away dates and notices. Only the reason's limit is needed to offer them;
     * the rest is read leniently, and a part, notice or status this app doesn't
     * know is left out on its own, so a newer plugin can't hide both features.
     */
    private fun selfService(json: JSONObject): SelfService {
        val reasonMaxLength = json.strictInt("reasonMaxLength")
        require(reasonMaxLength != null && reasonMaxLength in 1..MAX_NOTICE_REASON_CHARS) { "Invalid reason length" }
        val targetsJson = json.optJSONObject("noticeTargets") ?: JSONObject()
        // Each target is an Overview item.
        require(targetsJson.length() <= MAX_OVERVIEW_ITEMS) { "Too many notice targets" }
        val targets = buildMap {
            targetsJson.keys().forEach { target ->
                if (!NOTICE_TARGET_PATTERN.matches(target)) return@forEach
                val until = targetsJson.optJSONObject(target)?.nullableString("until")?.let(::dateOrNull)
                    ?: return@forEach
                put(target, until.toString())
            }
        }
        return SelfService(
            today = json.nullableString("today")?.let(::dateOrNull)?.toString(),
            awayDates = json.opt("awayDates") == true,
            noticeMinDays = json.strictInt("noticeMinDays")?.takeIf { it in 1..60 } ?: DEFAULT_NOTICE_MIN_DAYS,
            reasonMaxLength = reasonMaxLength,
            noticeTargets = targets,
            notices = ownNoticeList(json.optionalArray("notices")),
            publicTalkOutlinesEnabled = json.optJSONObject("publicTalkOutlines")?.opt("enabled") == true,
            publicTalkOutlinesApproved = json.optJSONObject("publicTalkOutlines")?.opt("approved") == true,
        )
    }

    /** This publisher's notices after sending or withdrawing one. */
    fun ownNotices(raw: String): List<OwnNotice> = ownNoticeList(shallowObject(raw).getJSONArray("notices"))

    private fun ownNoticeList(array: JSONArray): List<OwnNotice> {
        require(array.length() <= MAX_NOTICES) { "Too many notices" }
        return List(array.length()) { index -> array.optJSONObject(index)?.let(::ownNoticeOrNull) }.filterNotNull()
    }

    private fun ownNoticeOrNull(notice: JSONObject): OwnNotice? {
        val status = notice.nullableString("status")?.takeIf { it in NOTICE_STATUSES } ?: return null
        return OwnNotice(
            id = notice.nullableString("id")?.takeIf(NOTICE_ID_PATTERN::matches) ?: return null,
            target = notice.nullableString("target")?.takeIf(NOTICE_TARGET_PATTERN::matches) ?: return null,
            date = notice.nullableString("date")?.let(::dateOrNull)?.toString() ?: return null,
            seen = status == "seen",
            // Optional (plugin 0.1.181 and later): a missing or bad date leaves the app's own count.
            withdrawUntil = (notice.opt("withdrawUntil") as? String)?.let(::dateOrNull)?.toString(),
        )
    }

    private fun dateOrNull(value: String): LocalDate? = runCatching { LocalDate.parse(value) }.getOrNull()

    /** The publisher's away dates (GET, and after adding or removing one). */
    fun awayDates(raw: String): AwayDates {
        val json = shallowObject(raw)
        val periodsJson = json.getJSONArray("periods")
        require(periodsJson.length() <= MAX_AWAY_PERIODS) { "Too many away periods" }
        val maxLengthDays = json.strictInt("maxLengthDays")
        require(maxLengthDays != null && maxLengthDays in 1..3_660) { "Invalid away length" }
        val noteMaxLength = json.strictInt("noteMaxLength")
        require(noteMaxLength != null && noteMaxLength in 0..MAX_AWAY_NOTE_CODE_POINTS) { "Invalid away note length" }
        val canAdd = json.opt("canAdd")
        require(canAdd is Boolean) { "Invalid away dates" }
        return AwayDates(
            today = validatedDate(json.requiredString("today", "away dates date"), "away dates").toString(),
            periods = periodsJson.mapObjects { period ->
                val start = validatedDate(period.requiredString("start", "away start"), "away start")
                val end = validatedDate(period.requiredString("end", "away end"), "away end")
                require(start <= end) { "Invalid away period" }
                val days = period.requiredString("days", "away meetings")
                require(days in AWAY_DAYS) { "Invalid away meetings" }
                val addedInApp = period.opt("addedInApp")
                require(addedInApp is Boolean) { "Invalid away period" }
                AwayPeriod(
                    // Only the publisher's own periods can be removed, so only they carry a key.
                    key = if (addedInApp) {
                        period.requiredString("key", "away period key").also {
                            require(AWAY_PERIOD_KEY_PATTERN.matches(it)) { "Invalid away period key" }
                        }
                    } else {
                        null
                    },
                    start = start.toString(),
                    end = end.toString(),
                    days = days,
                    note = period.optionalBoundedText("note", MAX_AWAY_NOTE_CODE_POINTS).orEmpty(),
                    addedInApp = addedInApp,
                )
            },
            canAdd = canAdd,
            maxLengthDays = maxLengthDays,
            latestStart = validatedDate(json.requiredString("latestStart", "latest away start"), "latest away start").toString(),
            noteMaxLength = noteMaxLength,
            clashes = awayClashList(json.optionalArray("clashes")),
        )
    }

    /**
     * The dates are saved when this answer comes: a part that cannot be read is left out, or shown
     * without its button, and never makes the save look failed.
     */
    private fun awayClashList(array: JSONArray): List<AwayClash> =
        List(minOf(array.length(), 1_000)) { index -> array.optJSONObject(index)?.let(::awayClashOrNull) }.filterNotNull()

    private fun awayClashOrNull(clash: JSONObject): AwayClash? {
        val date = (clash.opt("date") as? String)?.let(::dateOrNull)?.toString() ?: return null
        // A part is named by its title, which WordPress keeps up to 500 characters long.
        val label = (clash.opt("label") as? String)?.trim()?.take(500)?.takeIf(String::isNotEmpty) ?: return null
        val target = (clash.opt("noticeTarget") as? String)?.takeIf(NOTICE_TARGET_PATTERN::matches)
        val isHospitalityHost = clash.opt("isHospitalityHost") == true
        val alreadyNotified = clash.opt("alreadyNotified") == true
        val canNotify = clash.opt("canNotify") == true && !isHospitalityHost && !alreadyNotified && target != null
        return AwayClash(
            date = date,
            label = label,
            noticeTarget = target,
            canNotify = canNotify,
            alreadyNotified = alreadyNotified,
            isHospitalityHost = isHospitalityHost,
        )
    }

    /** The open notices after this administrator phone marked one handled. */
    fun publisherNoticesResponse(raw: String): List<PublisherNotice> =
        publisherNoticeList(shallowObject(raw).getJSONArray("publisherNotices"))

    private fun publisherNoticeList(array: JSONArray): List<PublisherNotice> {
        require(array.length() <= MAX_NOTICES) { "Too many notices" }
        // A notice of a kind or for a part this app doesn't know is left out on its own.
        return List(array.length()) { index ->
            array.optJSONObject(index)?.let { notice -> runCatching { publisherNotice(notice) }.getOrNull() }
        }.filterNotNull()
    }

    private fun publisherNotice(notice: JSONObject): PublisherNotice {
        val kind = notice.requiredString("kind", "notice kind")
        require(kind in NOTICE_KINDS) { "Invalid notice kind" }
        return PublisherNotice(
            id = notice.requiredString("id", "notice ID").also {
                require(NOTICE_ID_PATTERN.matches(it)) { "Invalid notice ID" }
            },
            kind = kind,
            target = notice.requiredString("target", "notice target").also {
                require(NOTICE_TARGET_PATTERN.matches(it)) { "Invalid notice target" }
            },
            date = validatedDate(notice.requiredString("date", "notice date"), "notice").toString(),
            participantName = notice.optionalBoundedText("participantName", MAX_PARTICIPANT_DISPLAY_NAME_CHARS)
                ?: "Unnamed publisher",
            part = notice.optionalBoundedText("part", MAX_NOTICE_PART_CHARS).orEmpty(),
            role = notice.optionalBoundedText("role", MAX_NOTICE_PART_CHARS).orEmpty(),
            reason = notice.optionalBoundedText("reason", MAX_NOTICE_REASON_CHARS).orEmpty(),
            sentAt = notice.optionalString("sentAt", "notice time")?.let { validatedNoticeTime(it, "notice") },
        )
    }

    /**
     * More > Requests, from GET /assignment-notices (plugin 0.1.188 and later): the open
     * notices and those handled lately, for the kinds of part this phone's account schedules.
     */
    fun publisherRequests(raw: String): PublisherRequests {
        val json = strictObject(raw)
        require(json.strictInt("contractVersion") == PUBLISHER_REQUESTS_CONTRACT_VERSION) {
            "Unsupported requests contract"
        }
        val kindsJson = json.optJSONArray("kinds") ?: throw IllegalArgumentException("Missing request kinds")
        // Generous: kinds a newer plugin adds are left out below, not refused.
        require(kindsJson.length() <= MAX_REQUEST_KINDS) { "Too many request kinds" }
        // A kind this app doesn't know (a newer plugin) is left out, as its notices are.
        val kinds = List(kindsJson.length()) { index -> kindsJson.opt(index) as? String }
            .filterNotNull()
            .filter(NOTICE_KINDS::contains)
            .distinct()
        val handledDays = json.strictInt("handledDays")
        require(handledDays != null && handledDays in 1..MAX_HANDLED_NOTICE_DAYS) { "Invalid handled days" }
        val handledJson = json.optJSONArray("handledNotices") ?: throw IllegalArgumentException("Missing handled notices")
        require(handledJson.length() <= MAX_HANDLED_NOTICES) { "Too many handled notices" }
        val open = publisherNoticeList(
            json.optJSONArray("publisherNotices") ?: throw IllegalArgumentException("Missing open notices"),
        )
        val handled = List(handledJson.length()) { index ->
            handledJson.optJSONObject(index)?.let { notice -> runCatching { handledNotice(notice) }.getOrNull() }
        }.filterNotNull()
        require(open.map(PublisherNotice::id).distinct().size == open.size) { "Duplicate notice" }
        require(handled.map(HandledNotice::id).distinct().size == handled.size) { "Duplicate handled notice" }
        return PublisherRequests(kinds = kinds, handledDays = handledDays, open = open, handled = handled)
    }

    private fun handledNotice(notice: JSONObject): HandledNotice {
        val kind = notice.requiredString("kind", "notice kind")
        require(kind in NOTICE_KINDS) { "Invalid notice kind" }
        return HandledNotice(
            id = notice.requiredString("id", "notice ID").also {
                require(NOTICE_ID_PATTERN.matches(it)) { "Invalid notice ID" }
            },
            kind = kind,
            target = notice.requiredString("target", "notice target").also {
                require(NOTICE_TARGET_PATTERN.matches(it)) { "Invalid notice target" }
            },
            date = validatedDate(notice.requiredString("date", "notice date"), "notice").toString(),
            participantName = notice.optionalBoundedText("participantName", MAX_PARTICIPANT_DISPLAY_NAME_CHARS)
                ?: "Unnamed publisher",
            part = notice.optionalBoundedText("part", MAX_NOTICE_PART_CHARS).orEmpty(),
            role = notice.optionalBoundedText("role", MAX_NOTICE_PART_CHARS).orEmpty(),
            handledAt = validatedNoticeTime(notice.requiredString("handledAt", "handled time"), "handled"),
            handledByName = notice.optionalBoundedText("handledByName", MAX_ACCOUNT_DISPLAY_NAME_CHARS)
                ?.also { name -> require(name.none { Character.isISOControl(it.code) }) { "Invalid account name" } },
        )
    }

    /** "2030-01-07T09:00:00Z": when a notice was sent or handled, as WordPress sends it. */
    private fun validatedNoticeTime(value: String, label: String): String {
        require(NOTICE_TIME_PATTERN.matches(value)) { "Invalid $label time" }
        try {
            OffsetDateTime.parse(value)
        } catch (_: DateTimeParseException) {
            throw IllegalArgumentException("Invalid $label time")
        }
        return value
    }

    /**
     * More > Connect, from GET /devices or after revoking one (plugin 0.1.188 and later):
     * every connection this phone's account may manage on WordPress's Mobile App page.
     */
    fun appConnections(raw: String): AppConnections {
        val json = strictObject(raw)
        require(json.strictInt("contractVersion") == APP_CONNECTIONS_CONTRACT_VERSION) {
            "Unsupported app connections contract"
        }
        val devicesJson = json.optJSONArray("devices") ?: throw IllegalArgumentException("Missing app connections")
        require(devicesJson.length() <= MAX_APP_CONNECTIONS) { "Too many app connections" }
        // A connection this app can't read (a status from a newer plugin, say) is left out on its own.
        val devices = List(devicesJson.length()) { index ->
            devicesJson.optJSONObject(index)?.let { device -> runCatching { appConnection(device) }.getOrNull() }
        }.filterNotNull()
        require(devices.map(AppConnection::id).distinct().size == devices.size) { "Duplicate app connection" }
        require(devices.count(AppConnection::thisDevice) <= 1) { "More than one connection is this phone" }
        return AppConnections(devices = devices)
    }

    private fun appConnection(device: JSONObject): AppConnection {
        val mode = device.requiredString("mode", "connection mode")
        require(mode == "admin" || mode == "participant") { "Invalid connection mode" }
        val thisDevice = device.opt("thisDevice")
        require(thisDevice is Boolean) { "Invalid connection" }
        // A publisher's name is two names of up to 100 characters; an account's is its
        // WordPress display name (wp_users.display_name holds 250).
        val name = { key: String, maxChars: Int ->
            device.optionalBoundedText(key, maxChars)?.also { value ->
                require(value.none { Character.isISOControl(it.code) }) { "Invalid connection name" }
            }
        }
        return AppConnection(
            id = connectLinkId(device, "id", "connection"),
            administrator = mode == "admin",
            web = device.requiredString("platform", "connection app") == "web",
            deviceName = device.requiredString("deviceName", "device name").trim().also { value ->
                require(value.codePointCount(0, value.length) <= MAX_DEVICE_NAME_CODE_POINTS) { "Device name is too long" }
                require(value.none { Character.isISOControl(it.code) }) { "Invalid device name" }
            },
            participantName = name("participantName", MAX_PARTICIPANT_DISPLAY_NAME_CHARS),
            ownerName = name("ownerName", MAX_ACCOUNT_DISPLAY_NAME_CHARS),
            pairedByName = name("pairedByName", MAX_ACCOUNT_DISPLAY_NAME_CHARS),
            lastSeenAt = device.optionalString("lastSeenAt", "last used time")
                ?.let { validatedWordPressTimestamp(it, "last used") },
            status = AppConnectionStatus.fromWire(device.requiredString("connectionStatus", "connection status")),
            thisDevice = thisDevice,
        )
    }

    fun territoryPortfolio(raw: String): TerritoryPortfolio = territoryPortfolio(strictObject(raw))

    private fun territoryPortfolio(json: JSONObject): TerritoryPortfolio {
        require(json.strictInt("contractVersion") == 1) {
            "Unsupported territory portfolio contract"
        }
        val accessMode = TerritoryAccessMode.fromWire(
            json.requiredString("accessMode", "territory access mode"),
        )
        val cardsJson = json.getJSONArray("cards")
        require(cardsJson.length() <= MAX_TERRITORY_CARDS) {
            "The territory portfolio contains too many cards"
        }
        val cards = cardsJson.mapObjects(::territoryCardSummary)
        require(cards.map(TerritoryCardSummary::territoryId).distinct().size == cards.size) {
            "Duplicate territory card ID"
        }
        return TerritoryPortfolio(
            contractVersion = 1,
            congregationName = json.optionalBoundedText(
                key = "congregationName",
                maxCodePoints = MAX_CONGREGATION_NAME_CODE_POINTS,
            )?.let { name ->
                boundedTerritoryText(
                    value = name,
                    label = "congregation name",
                    maxCodePoints = MAX_CONGREGATION_NAME_CODE_POINTS,
                )
            },
            accessMode = accessMode,
            groups = json.optJSONArray("groups")?.let { groupsJson ->
                require(groupsJson.length() <= MAX_TERRITORY_GROUPS) {
                    "The territory portfolio contains too many groups"
                }
                groupsJson.mapObjects(::territoryGroup)
            }.orEmpty(),
            cards = cards,
        )
    }

    /**
     * GET /overview/admin. A block that is missing or can't be read is null (unknown), and the
     * others still count: a number this app can't trust is never shown as zero.
     */
    fun adminOverview(raw: String): AdminOverview {
        val json = strictObject(raw)
        require(json.strictInt("contractVersion") == 1) { "Unsupported overview contract" }
        fun <T> block(key: String, read: (JSONObject) -> T): T? =
            json.optJSONObject(key)?.let { value -> runCatching { read(value) }.getOrNull() }
        return AdminOverview(
            reports = block("reports", ::adminOverviewReports),
            attendance = block("attendance", ::adminOverviewAttendance),
            noticesShowing = block("notices") { it.overviewNumber("showing") },
            // Beside it, so that one of the two never hides the other.
            noticesWaiting = block("notices") { it.overviewNumber("waiting") },
        )
    }

    private fun JSONObject.overviewNumber(key: String): Int =
        strictInt(key)?.takeIf { it >= 0 } ?: throw IllegalArgumentException("Invalid overview number")

    private fun adminOverviewReports(block: JSONObject): AdminOverviewReports {
        val reports = AdminOverviewReports(
            month = block.overviewNumber("month"),
            year = block.overviewNumber("year"),
            received = block.overviewNumber("received"),
            expected = block.overviewNumber("expected"),
        )
        require(reports.month in 1..12 && reports.year in 2000..2200) { "Invalid overview month" }
        require(reports.received <= reports.expected) { "Invalid overview reports" }
        return reports
    }

    private fun adminOverviewAttendance(block: JSONObject): AdminOverviewAttendance {
        val attendance = AdminOverviewAttendance(
            toEnter = block.overviewNumber("toEnter"),
            latestDate = block.nullableString("latestDate")?.let(LocalDate::parse),
            latestWeekStart = block.nullableString("latestWeekStart")?.let(LocalDate::parse),
        )
        val (toEnter, latest, monday) = attendance
        if (toEnter == 0) {
            require(latest == null && monday == null) { "Invalid overview attendance" }
        } else {
            // The row names the day and opens its week, so a number without both is not shown.
            require(latest != null && monday != null && monday.dayOfWeek == DayOfWeek.MONDAY) { "Invalid overview attendance" }
            require(latest in monday..monday.plusDays(6)) { "Invalid overview attendance" }
        }
        return attendance
    }

    /**
     * GET /territory-servant: null when this phone is not a territory servant's (WordPress
     * says `isTerritoryServant: false`). Otherwise every part must be there and agree with
     * the card list, or nothing is accepted: a phone never shows a card with the wrong holder.
     */
    fun territoryServant(raw: String): TerritoryServantState? {
        val json = strictObject(raw)
        require(json.strictInt("contractVersion") == 1) { "Unsupported territory servant contract" }
        val isServant = json.opt("isTerritoryServant")
        require(isServant is Boolean) { "Invalid territory servant flag" }
        if (!isServant) return null
        val today = validatedDate(json.requiredString("today", "territory servant today"), "territory servant").toString()
        val currentServiceYear = json.strictInt("currentServiceYear")
            ?.takeIf { it in TERRITORY_SERVICE_YEARS }
            ?: throw IllegalArgumentException("Invalid territory servant service year")
        val yearsJson = json.optJSONArray("recordServiceYears")
            ?: throw IllegalArgumentException("Missing S-13 service years")
        require(yearsJson.length() in 1..MAX_TERRITORY_RECORD_SERVICE_YEARS) { "Invalid S-13 service years" }
        val recordServiceYears = List(yearsJson.length()) { index ->
            val value = yearsJson.opt(index)
            require(value is Number) { "Invalid S-13 service year" }
            value.toString().toBigDecimalOrNull()
                ?.let { runCatching { it.intValueExact() }.getOrNull() }
                ?.takeIf { it in TERRITORY_SERVICE_YEARS }
                ?: throw IllegalArgumentException("Invalid S-13 service year")
        }
        require(recordServiceYears.distinct().size == recordServiceYears.size) { "Duplicate S-13 service year" }
        // wp_timezone_string(): an IANA name, or a fixed offset from -14:00 to +14:00. Only its
        // shape is checked here; a zone this phone's java.time doesn't know shows UTC days.
        val timeZone = json.requiredString("timeZone", "territory servant time zone")
        require(
            timeZone.length in 1..MAX_SITE_TIME_ZONE_CHARS &&
                (SITE_FIXED_OFFSET_PATTERN.matches(timeZone) || SITE_ZONE_NAME_PATTERN.matches(timeZone)),
        ) { "Invalid territory servant time zone" }
        val portfolio = territoryPortfolio(
            json.optJSONObject("portfolio") ?: throw IllegalArgumentException("Missing territory servant cards"),
        )
        // A servant sees every card, never a group's share of them.
        require(portfolio.accessMode == TerritoryAccessMode.ALL) { "Invalid territory servant access" }
        val statesJson = json.optJSONArray("cardStates")
            ?: throw IllegalArgumentException("Missing territory card states")
        require(statesJson.length() == portfolio.cards.size) { "Territory card states do not match the cards" }
        val cardStates = List(statesJson.length()) { index ->
            val state = statesJson.opt(index) as? JSONObject
                ?: throw IllegalArgumentException("Invalid territory card state")
            territoryServantCardState(state, portfolio.cards[index].territoryId)
        }
        val requestsJson = json.optJSONArray("requests")
            ?: throw IllegalArgumentException("Missing territory requests")
        require(requestsJson.length() <= MAX_TERRITORY_REQUESTS) { "The territory request list is too large" }
        val requests = requestsJson.mapObjects(::territoryRequest)
        require(requests.map(TerritoryRequest::id).distinct().size == requests.size) {
            "Duplicate territory request ID"
        }
        val publishers = json.optJSONArray("publishers")?.let { list ->
            List(list.length()) { index ->
                val item = list.opt(index) as? JSONObject
                    ?: throw IllegalArgumentException("Invalid territory publisher option")
                TerritoryPublisherOption(
                    id = validateTerritoryId(item.requiredString("id", "publisher ID"), "publisher ID"),
                    name = boundedTerritoryTextAllowBlank(
                        value = item.requiredString("name", "publisher name"),
                        label = "publisher name",
                        maxCodePoints = MAX_STORED_NAME_CODE_POINTS,
                    ),
                    groupId = if (item.has("groupId") && !item.isNull("groupId")) {
                        item.requiredPositiveInt("groupId", "publisher group")
                    } else {
                        null
                    },
                )
            }
        }.orEmpty()
        return TerritoryServantState(
            today = today,
            currentServiceYear = currentServiceYear,
            recordServiceYears = recordServiceYears,
            timeZone = timeZone,
            portfolio = portfolio,
            cardStates = cardStates,
            requests = requests,
            publishers = publishers,
        )
    }

    /** Parse GET /my-territories for an active publisher. */
    fun personalTerritories(raw: String): PersonalTerritoriesState {
        val json = strictObject(raw)
        require(json.strictInt("contractVersion") == 1) { "Unsupported personal territories contract" }
        val today = validatedDate(json.requiredString("today", "personal territories today"), "personal territories").toString()
        val groupId = json.requiredPositiveInt("groupId", "personal territories group")
        val cardsJson = json.optJSONArray("cards")
            ?: throw IllegalArgumentException("Missing personal territory cards")
        require(cardsJson.length() <= MAX_TERRITORY_CARDS) { "Personal territory card list is too large" }
        val cards = List(cardsJson.length()) { index ->
            val item = cardsJson.opt(index) as? JSONObject
                ?: throw IllegalArgumentException("Invalid personal territory card")
            val number = item.requiredPositiveInt("number", "territory number")
            require(number <= 9_999) { "Invalid territory number" }
            PersonalTerritoryCard(
                assignmentId = validateTerritoryId(item.requiredString("assignmentId", "assignment ID"), "assignment ID"),
                territoryId = validateTerritoryId(item.requiredString("territoryId", "territory ID"), "territory ID"),
                number = number,
                locality = item.optionalString("locality", "territory locality")?.let {
                    boundedTerritoryTextAllowBlank(
                        value = it,
                        label = "territory locality",
                        maxCodePoints = MAX_TERRITORY_LOCALITY_CODE_POINTS,
                    ).takeIf(String::isNotEmpty)
                },
                groupId = item.requiredPositiveInt("groupId", "territory group"),
                groupLabel = boundedTerritoryTextAllowBlank(
                    value = item.requiredString("groupLabel", "territory group label"),
                    label = "territory group label",
                    maxCodePoints = MAX_STORED_NAME_CODE_POINTS,
                ),
                allocationPurpose = item.requiredString("allocationPurpose", "allocation purpose"),
                dateAssigned = validatedDate(item.requiredString("dateAssigned", "date assigned"), "personal territory").toString(),
                dueDate = validatedDate(item.requiredString("dueDate", "due date"), "personal territory").toString(),
                daysOut = item.strictInt("daysOut") ?: throw IllegalArgumentException("Invalid daysOut"),
                isDueSoon = item.optBoolean("isDueSoon", false),
                isOverdue = item.optBoolean("isOverdue", false),
                hasPreview = item.optBoolean("hasPreview", false),
                territoryType = TerritoryType.fromWire(item.opt("territoryType")),
            )
        }
        val requests = if (json.has("requests") && !json.isNull("requests")) {
            territoryRequests(json)
        } else {
            emptyList()
        }
        return PersonalTerritoriesState(
            today = today,
            groupId = groupId,
            cards = cards,
            requests = requests,
        )
    }

    private fun territoryServantCardState(json: JSONObject, expectedTerritoryId: String): TerritoryServantCardState {
        val territoryId = validateTerritoryId(json.requiredString("territoryId", "territory ID"), "territory ID")
        require(territoryId == expectedTerritoryId) { "Territory card states do not match the cards" }
        require(json.has("groupId")) { "Missing territory card group" }
        val groupId = if (json.isNull("groupId")) null else json.requiredPositiveInt("groupId", "territory card group")
        val issuable = json.opt("issuable")
        require(issuable is Boolean) { "Invalid territory card state" }
        require(json.has("holder")) { "Missing territory card holder" }
        val holder = when (val value = json.opt("holder")) {
            null -> null
            JSONObject.NULL -> null
            is JSONObject -> territoryCardHolder(value)
            else -> throw IllegalArgumentException("Invalid territory card holder")
        }
        // A card someone has can't be given out again until it is returned.
        require(!(issuable && holder != null)) { "Invalid territory card state" }
        return TerritoryServantCardState(
            territoryId = territoryId,
            groupId = groupId,
            issuable = issuable,
            holder = holder,
        )
    }

    fun territoryRequestList(raw: String): TerritoryRequestList {
        val json = strictObject(raw)
        val groups = json.optJSONArray("groups")?.let { groupsJson ->
            require(groupsJson.length() <= MAX_TERRITORY_GROUPS) {
                "The territory request list contains too many groups"
            }
            groupsJson.mapObjects(::territoryGroup)
        }.orEmpty()
        // Older servers omit `cards`; the request dialog then offers only "any card".
        val cards = json.optJSONArray("cards")?.let { cardsJson ->
            require(cardsJson.length() <= MAX_REQUESTABLE_TERRITORY_CARDS) {
                "The requestable territory card list is too large"
            }
            cardsJson.mapObjects(::requestableTerritoryCard)
        }.orEmpty()
        require(cards.map(RequestableTerritoryCard::territoryId).distinct().size == cards.size) {
            "Duplicate requestable territory card"
        }
        return TerritoryRequestList(
            groups = groups,
            // The object is already parsed (and strictly checked) above.
            requests = territoryRequests(json),
            cards = cards,
        )
    }

    private fun requestableTerritoryCard(json: JSONObject): RequestableTerritoryCard {
        val number = json.requiredPositiveInt("territoryNumber", "territory number")
        require(number <= 9_999) { "Invalid territory number" }
        val holder = when (val value = json.opt("holder")) {
            null -> null
            JSONObject.NULL -> null
            is JSONObject -> territoryCardHolder(value)
            else -> throw IllegalArgumentException("Invalid territory card holder")
        }
        val requestPending = json.opt("requestPending")
        require(requestPending is Boolean) { "Invalid territory request state" }
        return RequestableTerritoryCard(
            territoryId = validateTerritoryId(
                json.requiredString("territoryId", "territory ID"),
                "territory ID",
            ),
            number = number,
            locality = json.optionalString("territoryLocality", "territory locality")?.let {
                boundedTerritoryTextAllowBlank(
                    value = it,
                    label = "territory locality",
                    maxCodePoints = MAX_TERRITORY_LOCALITY_CODE_POINTS,
                ).takeIf(String::isNotEmpty)
            },
            groupId = json.requiredPositiveInt("groupId", "territory card group ID"),
            holder = holder,
            requestPending = requestPending,
            territoryType = TerritoryType.fromWire(json.opt("territoryType")),
        )
    }

    private fun territoryCardHolder(json: JSONObject): TerritoryCardHolder {
        val type = json.requiredString("type", "territory card holder type")
        require(type in TERRITORY_HOLDER_TYPES) { "Invalid territory card holder type" }
        val isYou = json.opt("isYou")
        require(isYou is Boolean) { "Invalid territory card holder flag" }
        return TerritoryCardHolder(
            type = type,
            name = json.optionalString("name", "territory card holder name")?.let {
                boundedTerritoryTextAllowBlank(
                    value = it,
                    label = "territory card holder name",
                    maxCodePoints = MAX_STORED_NAME_CODE_POINTS,
                ).takeIf(String::isNotEmpty)
            },
            since = json.optionalString("since", "territory card holder date")?.let {
                validatedDate(it, "territory card holder").toString()
            },
            isYou = isYou,
        )
    }

    private fun territoryGroup(json: JSONObject): TerritoryGroup {
        val id = json.strictInt("id")?.takeIf { it > 0 }
            ?: throw IllegalArgumentException("Invalid territory group ID")
        val label = json.requiredBoundedText(
            key = "label",
            label = "territory group label",
            maxCodePoints = MAX_TERRITORY_LABEL_CODE_POINTS,
        )
        return TerritoryGroup(id = id, label = label)
    }

    fun territoryCard(raw: String): TerritoryCardDetail {
        val json = strictObject(raw)
        val summary = territoryCardSummary(json)
        require(json.has("mapCard")) { "Missing territory map-card reference" }
        val mapCard = when (val value = json.opt("mapCard")) {
            null -> throw IllegalArgumentException("Invalid territory map-card reference")
            JSONObject.NULL -> null
            is JSONObject -> territoryMapCardReference(value)
            else -> throw IllegalArgumentException("Invalid territory map-card reference")
        }
        val roadsJson = json.getJSONArray("highlightedRoads")
        require(roadsJson.length() <= MAX_TERRITORY_ROADS) {
            "The territory card contains too many highlighted roads"
        }
        val highlightedRoads = List(roadsJson.length()) { index ->
            val value = roadsJson.opt(index)
            require(value is String) { "A highlighted road must be text" }
            boundedTerritoryText(
                value = value,
                label = "highlighted road",
                maxCodePoints = MAX_TERRITORY_ROAD_CODE_POINTS,
            )
        }
        require(highlightedRoads.distinct().size == highlightedRoads.size) {
            "Duplicate highlighted road"
        }
        return TerritoryCardDetail(
            territoryId = summary.territoryId,
            number = summary.number,
            locality = summary.locality,
            allocationType = summary.allocationType,
            allocationPurpose = summary.allocationPurpose,
            responsibleLabel = summary.responsibleLabel,
            assignedDate = summary.assignedDate,
            estimatedCompletionDate = summary.estimatedCompletionDate,
            mapCard = mapCard,
            highlightedRoads = highlightedRoads,
            territoryType = summary.territoryType,
        )
    }

    fun fieldServiceMonth(raw: String): FieldServiceMonth {
        val json = strictObject(raw)
        val month = json.opt("month")
            .let { require(it is Number && it.toInt() in 1..12) { "Invalid field-service month" }; it.toInt() }
        val year = json.opt("year")
            .let { require(it is Number && it.toInt() in 2000..2200) { "Invalid field-service year" }; it.toInt() }
        val reportsJson = json.optJSONArray("reports") ?: throw IllegalArgumentException("Missing field-service reports")
        require(reportsJson.length() <= MAX_FIELD_SERVICE_ROWS) {
            "The field-service month contains too many reports"
        }
        val ownParticipantId = json.nonBlankString("ownParticipantId")?.also {
            require(TERRITORY_ID_PATTERN.matches(it)) { "Invalid field-service publisher ID" }
        }
        val ownGroupId = if (json.isNull("ownGroupId")) {
            null
        } else {
            json.strictInt("ownGroupId")?.takeIf { it > 0 }
                ?: throw IllegalArgumentException("Invalid field-service group ID")
        }
        return FieldServiceMonth(
            month = month,
            year = year,
            reports = reportsJson.mapObjects { report -> fieldServiceReport(report, month, year) },
            groups = directoryGroups(json),
            ownParticipantId = ownParticipantId,
            ownGroupId = ownGroupId,
            // Extra, from plugin 0.1.204: a territory-only Group Overseer phone has no schedule to say it.
            canManageFieldServiceMeetings = json.opt("canManageFieldServiceMeetings") == true,
            // From plugin 0.1.226, on a group leader's publisher phone only.
            groupLeaderAccess = json.opt("groupLeaderAccess") == true,
            // Extra, from schema 1.0.87; anything but a sentence is none, and the month still loads.
            branchReportNote = ((json.opt("branchReport") as? JSONObject)?.opt("note") as? String)
                ?.trim()
                ?.takeIf { it.isNotEmpty() && it.length <= MAX_BRANCH_REPORT_NOTE_LENGTH },
        )
    }

    fun attendanceMonth(raw: String): AttendanceMonth {
        val json = strictObject(raw)
        val month = json.strictInt("month")?.takeIf { it in 1..12 }
            ?: throw IllegalArgumentException("Invalid attendance month")
        val year = json.strictInt("year")?.takeIf { it in 2000..2200 }
            ?: throw IllegalArgumentException("Invalid attendance year")
        val meetingsJson = json.optJSONArray("meetings")
            ?: throw IllegalArgumentException("Missing attendance meetings")
        require(meetingsJson.length() <= MAX_ATTENDANCE_MEETINGS) {
            "The attendance month contains too many meetings"
        }
        val meetings = meetingsJson.mapObjects(::attendanceMeeting)
        require(meetings.map { it.kind to it.weekStart }.distinct().size == meetings.size) {
            "A meeting appears more than once"
        }
        return AttendanceMonth(
            month = month,
            year = year,
            meetings = meetings,
            // Only a plugin with the graph routes says so; any other value is an older plugin.
            graphs = json.opt("graphs") == true,
            split = json.opt("split") == true,
            attendanceEntry = attendanceEntryDays(json.opt("attendanceEntry")),
            memorial = memorialOfYear(json.opt("memorial")),
        )
    }

    /** {year, date} since schema 1.0.85; anything else is no Memorial to open. */
    private fun memorialOfYear(value: Any?): MemorialOfYear? {
        val json = value as? JSONObject ?: return null
        val year = json.strictInt("year")?.takeIf { it in 2000..2200 } ?: return null
        return MemorialOfYear(year, (json.opt("date") as? String)?.takeIf { runCatching { LocalDate.parse(it) }.isSuccess })
    }

    /** GET or PUT /attendance/memorial. */
    fun memorialAttendance(raw: String): MemorialAttendance {
        val json = strictObject(raw)
        val previous = json.optJSONArray("previous") ?: throw IllegalArgumentException("Missing earlier Memorials")
        require(previous.length() <= MAX_EARLIER_MEMORIALS) { "Too many earlier Memorials" }
        val counts = memorialCounts(json)
        val fromEvent = json.opt("dateFromEvent") == true
        require(!fromEvent || counts.date != null) { "Missing Memorial date" }
        return MemorialAttendance(
            today = validatedDate(json.requiredString("today", "today"), "Memorial").toString(),
            year = json.strictInt("year")?.takeIf { it in 2000..2200 }
                ?: throw IllegalArgumentException("Invalid Memorial year"),
            counts = counts,
            dateFromEvent = fromEvent,
            inPersonLocked = json.opt("inPersonLocked") == true,
            onlineLocked = json.opt("onlineLocked") == true,
            canWritePartakers = json.opt("canWritePartakers") == true,
            partakersShown = json.has("partakers"),
            previous = previous.mapObjects(::memorialCounts),
        )
    }

    private fun memorialCounts(json: JSONObject): MemorialCounts = MemorialCounts(
        date = json.nonBlankString("date")?.let { validatedDate(it, "Memorial").toString() },
        inPersonAttendance = optionalAttendanceCount(json, "inPersonAttendance"),
        onlineAttendance = optionalAttendanceCount(json, "onlineAttendance"),
        partakers = optionalAttendanceCount(json, "partakers"),
    )

    /** PUT /attendance/memorial: every number as it is now, and as the phone showed it. */
    fun memorialAttendanceBody(year: Int, counts: MemorialCounts, expected: MemorialCounts): Map<String, Any?> {
        fun wire(of: MemorialCounts) = linkedMapOf<String, Any?>(
            "date" to of.date,
            "inPersonAttendance" to of.inPersonAttendance,
            "onlineAttendance" to of.onlineAttendance,
            "partakers" to of.partakers,
        )
        return linkedMapOf<String, Any?>("year" to year) + wire(counts) + ("expected" to wire(expected))
    }

    /** {from, to} of plugin 0.1.307; anything else counts as "no counts to enter". */
    private fun attendanceEntryDays(value: Any?): AttendanceEntryDays? {
        val json = value as? JSONObject ?: return null
        fun day(key: String) = (json.opt(key) as? String)?.let { runCatching { LocalDate.parse(it) }.getOrNull() }
        val from = day("from") ?: return null
        val to = day("to") ?: return null
        return AttendanceEntryDays(from, to).takeIf { !to.isBefore(from) }
    }

    /**
     * GET /attendance/service-year: one service year's S-88. When [expected] is
     * given the answer must be for that year; null asks for the current one.
     * The averages are WordPress's own rounding and are never recomputed here.
     */
    fun attendanceServiceYear(raw: String, expected: Int?): AttendanceServiceYear {
        val json = strictObject(raw)
        val serviceYear = json.strictInt("serviceYear")?.takeIf { it in 2000..2200 }
            ?: throw IllegalArgumentException("Invalid service year")
        require(expected == null || serviceYear == expected) { "The attendance answer is for another service year" }
        val currentServiceYear = json.strictInt("currentServiceYear")?.takeIf { it in 2000..2200 }
            ?: throw IllegalArgumentException("Invalid current service year")
        val monthsJson = json.optJSONArray("months")
            ?: throw IllegalArgumentException("Missing attendance months")
        require(monthsJson.length() == 12) { "A service year has twelve months" }
        val months = List(12) { index ->
            val monthJson = monthsJson.optJSONObject(index)
                ?: throw IllegalArgumentException("Invalid attendance month")
            // September to December of the year before, then January to August.
            val month = (index + 8) % 12 + 1
            val year = if (index < 4) serviceYear - 1 else serviceYear
            require(monthJson.strictInt("month") == month && monthJson.strictInt("year") == year) {
                "The service year's months are out of order"
            }
            AttendanceSummaryMonth(
                month = month,
                year = year,
                midweek = attendanceKindTotals(monthJson, "midweek"),
                weekend = attendanceKindTotals(monthJson, "weekend"),
            )
        }
        val averages = json.optJSONObject("averageAttendanceMonth")
            ?: throw IllegalArgumentException("Missing average attendance")
        return AttendanceServiceYear(
            serviceYear = serviceYear,
            currentServiceYear = currentServiceYear,
            months = months,
            midweekAverage = optionalAttendanceCount(averages, "midweek"),
            weekendAverage = optionalAttendanceCount(averages, "weekend"),
        )
    }

    private fun attendanceKindTotals(month: JSONObject, kind: String): AttendanceKindTotals {
        val json = month.optJSONObject(kind) ?: throw IllegalArgumentException("Missing $kind attendance")
        val meetings = json.strictInt("meetings")?.takeIf { it in 0..MAX_ATTENDANCE_MONTH_MEETINGS }
            ?: throw IllegalArgumentException("Invalid $kind meeting count")
        val total = json.strictInt("total")?.takeIf { it in 0..meetings * MAX_ATTENDANCE_COUNT }
            ?: throw IllegalArgumentException("Invalid $kind attendance total")
        val average = optionalAttendanceCount(json, "average")
        // A month without a counted meeting has no average, and one with any has.
        require((average == null) == (meetings == 0)) { "Invalid $kind average attendance" }
        val totals = AttendanceKindTotals(meetings = meetings, total = total, average = average)
        return totals.copy(
            inPerson = attendanceSplitTotals(json, "inPerson", totals),
            online = attendanceSplitTotals(json, "online", totals),
        )
    }

    /** The meetings of a month counted in person or online: null for none, and from a plugin before 0.1.311. */
    private fun attendanceSplitTotals(json: JSONObject, part: String, all: AttendanceKindTotals): AttendanceKindTotals? {
        if (!json.has(part)) return null
        val totals = attendanceKindTotals(json, part)
        require(totals.meetings <= all.meetings && totals.total <= all.total) { "Invalid $part attendance" }
        return totals.takeIf { it.meetings > 0 }
    }

    /**
     * GET /attendance/recent: every meeting of the last twelve months, which the
     * phone cuts to 3, 6 or 12 months itself.
     */
    fun recentAttendance(raw: String): RecentAttendance {
        val json = strictObject(raw)
        val today = json.requiredString("today", "attendance today")
        val from = json.requiredString("from", "attendance start")
        val to = json.requiredString("to", "attendance end")
        validatedDate(today, "attendance today")
        val fromDate = validatedDate(from, "attendance start")
        val toDate = validatedDate(to, "attendance end")
        require(
            !fromDate.isAfter(toDate) &&
                ChronoUnit.DAYS.between(fromDate, toDate) <= MAX_RECENT_ATTENDANCE_DAYS,
        ) { "Invalid attendance period" }
        val meetingsJson = json.optJSONArray("meetings")
            ?: throw IllegalArgumentException("Missing attendance meetings")
        require(meetingsJson.length() <= MAX_RECENT_ATTENDANCE_MEETINGS) {
            "The attendance answer contains too many meetings"
        }
        val meetings = meetingsJson.mapObjects { meeting -> recentAttendanceMeeting(meeting, fromDate, toDate) }
        require(meetings.map { it.kind to it.weekStart }.distinct().size == meetings.size) {
            "A meeting appears more than once"
        }
        return RecentAttendance(today = today, from = from, to = to, meetings = meetings)
    }

    private fun recentAttendanceMeeting(json: JSONObject, from: LocalDate, to: LocalDate): RecentAttendanceMeeting {
        val kind = json.requiredString("kind", "attendance meeting kind")
        require(kind == "midweek" || kind == "weekend") { "Invalid attendance meeting kind" }
        val weekStart = json.requiredString("weekStart", "attendance week")
        val date = json.requiredString("date", "attendance date")
        validatedDate(weekStart, "attendance week")
        val day = validatedDate(date, "attendance")
        require(!day.isBefore(from) && !day.isAfter(to)) { "A meeting falls outside the attendance period" }
        val skipped = json.opt("skipped")
        val circuitVisit = json.opt("circuitVisit")
        require(skipped is Boolean && circuitVisit is Boolean) { "Invalid attendance flags" }
        val attendance = optionalAttendanceCount(json, "attendance")
        val inPerson = optionalAttendanceCount(json, "inPersonAttendance")
        val online = optionalAttendanceCount(json, "onlineAttendance")
        require(listOfNotNull(inPerson, online).all { attendance != null && it <= attendance }) {
            "A count is above its meeting's total"
        }
        return RecentAttendanceMeeting(
            kind = kind,
            weekStart = weekStart,
            date = date,
            attendance = attendance,
            skipped = skipped,
            circuitVisit = circuitVisit,
            inPersonAttendance = inPerson,
            onlineAttendance = online,
        )
    }

    /** A headcount or average: null when absent or null, else a whole number 0..9999. */
    private fun optionalAttendanceCount(json: JSONObject, key: String): Int? = when {
        !json.has(key) || json.isNull(key) -> null
        else -> json.strictInt(key)?.takeIf { it in 0..MAX_ATTENDANCE_COUNT }
            ?: throw IllegalArgumentException("Invalid attendance count")
    }

    private fun attendanceMeeting(json: JSONObject): AttendanceMeeting {
        val kind = json.requiredString("kind", "attendance meeting kind")
        require(kind == "midweek" || kind == "weekend") { "Invalid attendance meeting kind" }
        val weekStart = json.requiredString("weekStart", "attendance week")
        val date = json.requiredString("date", "attendance date")
        validatedDate(weekStart, "attendance week")
        validatedDate(date, "attendance")
        val skipped = json.opt("skipped")
        val manualSkip = json.opt("manualSkip")
        val automaticSkip = json.opt("automaticSkip")
        val circuitVisit = json.opt("circuitVisit")
        require(
            skipped is Boolean && manualSkip is Boolean &&
                automaticSkip is Boolean && circuitVisit is Boolean,
        ) { "Invalid attendance flags" }
        return AttendanceMeeting(
            kind = kind,
            weekStart = weekStart,
            date = date,
            attendance = optionalAttendanceCount(json, "attendance"),
            skipped = skipped,
            manualSkip = manualSkip,
            skipReason = json.optionalBoundedText("skipReason", MAX_ATTENDANCE_SKIP_REASON_CODE_POINTS),
            automaticSkip = automaticSkip,
            automaticReason = json.optionalBoundedText(
                "automaticReason",
                MAX_ATTENDANCE_AUTOMATIC_REASON_CODE_POINTS,
            ),
            circuitVisit = circuitVisit,
            inPersonAttendance = optionalAttendanceCount(json, "inPersonAttendance"),
            onlineAttendance = optionalAttendanceCount(json, "onlineAttendance"),
            onlineExpected = json.opt("onlineExpected") == true,
            inPersonLocked = json.opt("inPersonLocked") == true,
            onlineLocked = json.opt("onlineLocked") == true,
        )
    }

    fun congregationMessages(raw: String): CongregationMessages {
        val json = strictObject(raw)
        val messagesJson = json.optJSONArray("messages")
            ?: throw IllegalArgumentException("Missing congregation messages")
        require(messagesJson.length() <= MAX_CONGREGATION_MESSAGES) {
            "Too many congregation messages"
        }
        val messages = messagesJson.mapObjects(::congregationMessage)
        require(messages.map(CongregationMessage::id).distinct().size == messages.size) {
            "Duplicate congregation message"
        }
        val canSend = json.opt("canSend")
        require(canSend is Boolean) { "Invalid message permission" }
        val files = noticeFileLimits(json)
        return CongregationMessages(
            messages = messages,
            canSend = canSend,
            version = messagesVersionValue(json),
            noticeBoard = json.optJSONArray("groups") != null,
            attachmentsEnabled = files.attachmentsEnabled,
            attachmentsSetupMessage = files.attachmentsSetupMessage,
            attachmentMaxBytes = files.attachmentMaxBytes,
            attachmentMaxTotalBytes = files.attachmentMaxTotalBytes,
            maxAttachments = files.maxAttachments,
            groups = noticeGroups(json),
            canPropose = json.opt("canPropose") == true,
            canApprove = json.opt("canApprove") == true,
            textOptional = json.opt("textOptional") == true,
        )
    }

    private fun noticeFileLimits(json: JSONObject) = NoticeFileLimits(
        attachmentsEnabled = json.optBoolean("attachmentsEnabled", false),
        attachmentsSetupMessage = json.optString("attachmentsSetupMessage", "").trim().take(400),
        attachmentMaxBytes = json.optLong("attachmentMaxBytes", MAX_NOTICE_FILE_BYTES).coerceIn(1L, MAX_NOTICE_FILE_BYTES),
        attachmentMaxTotalBytes = json.optLong("attachmentMaxTotalBytes", MAX_NOTICE_FILES_TOTAL_BYTES)
            .coerceIn(1L, MAX_NOTICE_FILES_TOTAL_BYTES),
        maxAttachments = json.optInt("maxAttachments", MAX_CONGREGATION_MESSAGE_ATTACHMENTS).coerceIn(1, 10),
    )

    /** The field service groups a notice can be for; none when the answer names none. */
    private fun noticeGroups(json: JSONObject): List<NoticeGroupOption> =
        json.boundedItems("groups", 200) { group ->
            NoticeGroupOption(
                id = group.optInt("id", 0).also { require(it > 0) { "Invalid group ID" } },
                label = group.optString("label", "").trim().take(120).also { label ->
                    require(label.isNotEmpty() && label.none { Character.isISOControl(it.code) }) { "Invalid group label" }
                },
            )
        }

    /**
     * What waits for approval on the notice board, and what was answered lately: the answer of all
     * routes under /messages/proposals but the one for a file. One this app cannot read, from a newer
     * plugin, is left out, so nobody approves what they were not shown, and the others still show.
     *
     * It has no counterpart that goes into the saved copy, unlike [congregationMessages]: this is
     * never kept on the phone.
     */
    fun noticeProposals(raw: String): NoticeProposals {
        val json = strictObject(raw)
        require(json.strictInt("contractVersion") == NOTICE_PROPOSALS_CONTRACT_VERSION) { "Unsupported notice proposals contract" }
        require(json.optJSONArray("waiting") != null) { "Missing notices waiting for approval" }
        return NoticeProposals(
            canPropose = json.opt("canPropose") == true,
            canApprove = json.opt("canApprove") == true,
            waiting = json.boundedItems("waiting", MAX_NOTICE_PROPOSALS_WAITING, ::noticeProposal).distinctBy(NoticeProposal::id),
            answered = json.boundedItems("answered", MAX_NOTICE_PROPOSALS_ANSWERED, ::answeredNoticeProposal)
                .distinctBy(AnsweredNoticeProposal::id),
            answeredDays = json.strictInt("answeredDays")?.takeIf { it > 0 } ?: DEFAULT_NOTICE_PROPOSAL_ANSWERED_DAYS,
            groups = noticeGroups(json),
            revisions = json.boundedItems("notices", MAX_CONGREGATION_MESSAGES) { notice ->
                noticeRecordId(notice, "id") to notice.requiredString("revision", "notice revision").also {
                    require(it.length in 1..MAX_NOTICE_REVISION_LENGTH) { "Invalid notice revision" }
                }
            }.toMap(),
            reasonMaxChars = json.strictInt("decisionNoteMaxChars")?.takeIf { it > 0 },
            fileLimits = if (json.isNull("maxAttachments")) null else noticeFileLimits(json),
        )
    }

    private fun noticeProposal(json: JSONObject): NoticeProposal {
        val isStanding = json.opt("isStanding")
        require(isStanding is Boolean) { "Invalid notice duration" }
        val expiryDays = if (json.isNull("expiryDays")) null else json.requiredPositiveInt("expiryDays", "notice duration")
        val noticeId = if (noticeProposalIsChange(json)) noticeRecordId(json, "noticeId") else null
        // How long a new one stays up is part of what is approved.
        require(noticeId != null || isStanding || expiryDays != null) { "Missing notice duration" }
        return NoticeProposal(
            id = noticeRecordId(json, "id"),
            noticeId = noticeId,
            title = json.requiredBoundedText("title", "notice title", MAX_CONGREGATION_MESSAGE_TITLE_CHARS),
            body = noticeText(json),
            category = noticeCategory(json),
            audienceType = noticeAudience(json),
            audienceGroupId = noticeAudienceGroup(json),
            audienceLabel = noticeAudienceLabel(json),
            isStanding = isStanding,
            expiryDays = expiryDays.takeUnless { isStanding },
            authorName = json.requiredBoundedText("authorName", "notice author", MAX_CONGREGATION_MESSAGE_AUTHOR_CHARS),
            mine = json.opt("mine") == true,
            createdAt = validatedWordPressTimestamp(json.requiredString("createdAt", "notice time"), "notice"),
            outdated = json.opt("outdated") == true,
            current = if (json.isNull("current")) null else noticeAsItIs(json.getJSONObject("current")),
            revises = if (json.isNull("revises")) null else noticeRecordId(json, "revises"),
            attachments = noticeAttachments(json),
        )
    }

    private fun noticeAsItIs(json: JSONObject) = NoticeAsItIs(
        title = noticeTitle(json),
        body = noticeText(json),
        category = noticeCategory(json),
        audienceType = noticeAudience(json),
        audienceGroupId = noticeAudienceGroup(json),
        audienceLabel = noticeAudienceLabel(json),
        // WordPress gives none for a notice that shows until it is turned off.
        expiresAt = json.optionalString("expiresAt", "notice expiry")?.let { validatedWordPressTimestamp(it, "notice expiry") },
        isStanding = json.opt("isStanding") == true,
    )

    private fun answeredNoticeProposal(json: JSONObject): AnsweredNoticeProposal {
        val status = json.requiredString("status", "notice answer")
        require(status == "approved" || status == "declined") { "Invalid notice answer" }
        return AnsweredNoticeProposal(
            id = noticeRecordId(json, "id"),
            isChange = noticeProposalIsChange(json),
            title = json.requiredBoundedText("title", "notice title", MAX_CONGREGATION_MESSAGE_TITLE_CHARS),
            authorName = json.requiredBoundedText("authorName", "notice author", MAX_CONGREGATION_MESSAGE_AUTHOR_CHARS),
            mine = json.opt("mine") == true,
            approved = status == "approved",
            createdAt = validatedWordPressTimestamp(json.requiredString("createdAt", "notice time"), "notice"),
            resolvedAt = validatedWordPressTimestamp(json.requiredString("resolvedAt", "answer time"), "answer"),
            resolvedByName = json.optionalBoundedText("resolvedByName", MAX_ACCOUNT_DISPLAY_NAME_CHARS),
            reason = json.optionalBoundedText("decisionNote", MAX_CONGREGATION_MESSAGE_CHARS).takeIf { status == "declined" },
            sent = if (status == "declined" && !json.isNull("body")) runCatching { noticeProposal(json) }.getOrNull() else null,
            resent = (json.opt("resent") as? Boolean).takeIf { status == "declined" },
        )
    }

    private fun noticeProposalIsChange(json: JSONObject): Boolean {
        val kind = json.requiredString("kind", "notice kind")
        require(kind == "new" || kind == "change") { "Invalid notice kind" }
        return kind == "change"
    }

    private fun noticeRecordId(json: JSONObject, key: String): String =
        json.requiredString(key, "notice ID").also { require(DEVICE_ID_PATTERN.matches(it)) { "Invalid notice ID" } }

    /**
     * The part of a messages answer the phone may keep for offline use: no notice for the
     * elders, nor one for an audience this version does not know, and nothing beside the notices
     * that this version does not know either: it could be text that is not for keeping. Its version
     * is one WordPress never gives, so the next check reads the whole list again.
     */
    fun messagesForSavedCopy(raw: String): String {
        val json = strictObject(raw)
        (json.keys().asSequence().toSet() - SAVED_NOTICE_BOARD_KEYS).forEach(json::remove)
        val messages = json.optJSONArray("messages") ?: JSONArray()
        val kept = JSONArray()
        for (index in 0 until messages.length()) {
            val message = messages.optJSONObject(index) ?: continue
            if (noticeAudience(message) != "elders") kept.put(message)
        }
        return json.put("messages", kept).put("version", "0".repeat(32)).toString()
    }

    fun messagesVersion(raw: String): String = messagesVersionValue(strictObject(raw))

    fun inboxFeed(raw: String): InboxFeed {
        val json = strictObject(raw)
        val itemsJson = json.optJSONArray("items")
            ?: throw IllegalArgumentException("Missing inbox notifications")
        require(itemsJson.length() <= 200) { "Too many inbox notifications" }
        // One item this app cannot read (a newer server's value, an over-long text)
        // is left out rather than taking the whole inbox down with it.
        val items = List(itemsJson.length()) { index ->
            itemsJson.optJSONObject(index)?.let { item ->
                try {
                    inboxNotification(item)
                } catch (_: IllegalArgumentException) {
                    null
                } catch (_: JSONException) {
                    null
                }
            }
        }.filterNotNull()
        require(items.map(InboxNotification::id).distinct().size == items.size) {
            "Duplicate inbox notification"
        }
        val unreadRaw = json.opt("unreadCount")
        require(unreadRaw is Int && unreadRaw >= 0) { "Invalid inbox unread count" }
        val version = inboxVersionValue(json)
        val token = json.optionalString("versionToken", "inbox version token")?.also {
            require(STATE_TOKEN_PATTERN.matches(it)) { "Invalid inbox version token" }
        }
        return InboxFeed(
            items = items,
            unreadCount = unreadRaw,
            version = version,
            versionToken = token,
        )
    }

    /**
     * The unsigned check's answer. Besides a version, WordPress answers `""` when it
     * does not accept the check token (the phone was disconnected or revoked, its
     * login expired, the site's token key changed, or its database failed): that
     * comes back as `""`. A feed's own version is never empty.
     */
    fun pushSubscriptionStatus(raw: String): PushSubscriptionStatus {
        val json = strictObject(raw)
        val vapid = json.requiredString("vapidPublicKey", "push key")
        require(PUSH_KEY_PATTERN.matches(vapid)) { "Invalid push key" }
        return PushSubscriptionStatus(
            vapidPublicKey = vapid,
            subscribed = json.opt("subscribed") as? Boolean
                ?: throw IllegalArgumentException("Missing push subscription state"),
            knowsReports = json.has("notifyReports"),
        )
    }

    fun pushSubscriptionBody(input: PushSubscriptionInput): Map<String, Any?> = buildMap {
        put("endpoint", input.endpoint)
        put("keys", linkedMapOf("p256dh" to input.publicKey, "auth" to input.auth))
        put("notifyMessages", input.messages)
        put("notifyAssignments", input.assignments)
        put("notifyInbox", input.inbox)
        input.reports?.let { put("notifyReports", it) }
    }

    /** An uncompressed P-256 point: 65 bytes, always starting with 0x04, in unpadded base64url. */
    private val PUSH_KEY_PATTERN = Regex("B[A-Za-z0-9_-]{86}")

    fun inboxVersion(raw: String): String {
        val json = strictObject(raw)
        if (json.opt("version") == "") return ""
        return inboxVersionValue(json)
    }

    private fun inboxVersionValue(json: JSONObject): String {
        val version = json.requiredString("version", "inbox version")
        require(version.matches(Regex("[0-9a-f]{16,128}"))) { "Invalid inbox version" }
        return version
    }

    private fun inboxNotification(json: JSONObject): InboxNotification {
        val id = json.requiredString("id", "notification ID")
        require(id.matches(Regex("[A-Za-z0-9:_-]{1,128}"))) { "Invalid notification ID" }
        // Newer plugins add kinds and categories; the Inbox labels ones it does not
        // know generically, so only their shape is checked here.
        val kind = json.requiredString("kind", "notification kind")
        require(INBOX_CODE_PATTERN.matches(kind)) { "Invalid notification kind" }
        val category = json.requiredString("category", "notification category")
        require(INBOX_CODE_PATTERN.matches(category)) { "Invalid notification category" }
        // Anything but the Field service tab, including none, opens Assignments.
        val targetTab = if (json.opt("targetTab") == "field_service") "field_service" else "assignments"
        val occurrenceDate = json.optionalString("occurrenceDate", "occurrence date")?.also {
            try {
                LocalDate.parse(it)
            } catch (_: DateTimeParseException) {
                throw IllegalArgumentException("Invalid notification date")
            }
        }
        val previousDate = json.optionalString("previousDate", "previous date")?.also {
            try {
                LocalDate.parse(it)
            } catch (_: DateTimeParseException) {
                throw IllegalArgumentException("Invalid notification previous date")
            }
        }
        val month = json.nullableInt("month")?.also {
            require(it in 1..12) { "Invalid notification month" }
        }
        val year = json.nullableInt("year")?.also {
            require(it in 2000..2100) { "Invalid notification year" }
        }
        return InboxNotification(
            id = id,
            kind = kind,
            category = category,
            title = json.requiredBoundedText("title", "notification title", 120),
            body = json.requiredBoundedText("body", "notification text", 500),
            targetTab = targetTab,
            occurrenceDate = occurrenceDate,
            previousDate = previousDate,
            month = month,
            year = year,
            // Without one this app can use, the message opens the list.
            assignmentId = (json.opt("assignmentId") as? String)?.takeIf(INBOX_ASSIGNMENT_PATTERN::matches),
            createdAt = validatedInboxTimestamp(json.requiredString("createdAt", "notification time"), "notification"),
            readAt = json.optionalString("readAt", "read time")?.let {
                validatedInboxTimestamp(it, "read")
            },
        )
    }

    private fun validatedInboxTimestamp(value: String, label: String): String {
        if (CREDENTIAL_TIME_PATTERN.matches(value)) {
            return validatedWordPressTimestamp(value, label)
        }
        try {
            OffsetDateTime.parse(value)
        } catch (_: DateTimeParseException) {
            throw IllegalArgumentException("Invalid $label time")
        }
        return value
    }

    /** People a connect link can be made for, and the links of about the last day (GET /connect-links). */
    fun connectLinkOverview(raw: String): ConnectLinkOverview {
        val json = strictObject(raw)
        val peopleJson = json.optJSONArray("people") ?: throw IllegalArgumentException("Missing connect link people")
        val linksJson = json.optJSONArray("links") ?: throw IllegalArgumentException("Missing connect links")
        require(peopleJson.length() <= MAX_CONNECT_LINK_PEOPLE) { "Too many people for connect links" }
        require(linksJson.length() <= MAX_CONNECT_LINKS) { "Too many connect links" }
        val people = peopleJson.mapObjects { person ->
            val kind = connectKind(person)
            // Plugin 0.1.230 says whether this phone may make one for each person. Missing (an
            // older plugin) is yes; anything but a plain true is no. WordPress refuses such a
            // request whatever the phone shows, so this only keeps the person from being chosen.
            val available = !person.has("available") || person.opt("available") == true
            ConnectLinkPerson(
                id = connectLinkId(person, "id", "participant"),
                displayName = person.requiredBoundedText("displayName", "participant name", MAX_PARTICIPANT_DISPLAY_NAME_CHARS),
                groupLabel = person.requiredString("groupLabel", "group name").trim().also {
                    require(it.codePointCount(0, it.length) <= MAX_CONNECT_LINK_GROUP_LABEL_CHARS) { "Group name is too long" }
                },
                kind = kind,
                roleLabel = connectRoleLabel(person, kind),
                available = available,
                reason = if (available) null else connectShownText(person, "reason", MAX_CONNECT_REASON_CHARS),
            )
        }
        require(people.map(ConnectLinkPerson::id).distinct().size == people.size) { "Duplicate connect link person" }
        val links = linksJson.mapObjects { link ->
            val kind = connectKind(link)
            ConnectLink(
                id = connectLinkId(link, "id", "connect link"),
                participantId = connectLinkId(link, "participantId", "participant"),
                participantName = link.requiredBoundedText("participantName", "participant name", MAX_PARTICIPANT_DISPLAY_NAME_CHARS),
                groupLabel = link.requiredString("groupLabel", "group name").trim().also {
                    require(it.codePointCount(0, it.length) <= MAX_CONNECT_LINK_GROUP_LABEL_CHARS) { "Group name is too long" }
                },
                createdByName = link.optionalBoundedText("createdByName", MAX_ACCOUNT_DISPLAY_NAME_CHARS),
                createdAt = validatedWordPressTimestamp(link.requiredString("createdAt", "link time"), "link"),
                expiresAt = validatedWordPressTimestamp(link.requiredString("expiresAt", "link expiry"), "link expiry"),
                usedAt = link.optionalString("usedAt", "link use time")?.let { validatedWordPressTimestamp(it, "link use") },
                revokedAt = link.optionalString("revokedAt", "link revoke time")?.let { validatedWordPressTimestamp(it, "link revoke") },
                revokedByName = link.optionalBoundedText("revokedByName", MAX_ACCOUNT_DISPLAY_NAME_CHARS),
                status = ConnectLinkStatus.fromWire(link.requiredString("status", "link status")),
                // Plugin 0.1.230 says which app each is for; a missing type is an Android link.
                clientType = ConnectClientType.fromWire(link.opt("clientType").takeUnless { it == JSONObject.NULL }),
                // And whose it is; a missing kind is a publisher's, as older plugins make no other.
                kind = kind,
                roleLabel = connectRoleLabel(link, kind),
            )
        }
        require(links.map(ConnectLink::id).distinct().size == links.size) { "Duplicate connect link" }
        // Plugin 0.1.230 says whether the site can serve the iPhone/iPad web app; older ones don't.
        // Only a plain true offers codes. Anything else reads as no, and never fails the list,
        // which is also the answer to a revoke.
        val webCodes = json.opt("webCodes") == true
        // Saying it at all, true or false, is what tells a plugin that decides the kind from the
        // person and takes clientType apart from an older one, which would refuse that key.
        val decidesKind = json.opt("webCodes") is Boolean
        return ConnectLinkOverview(people = people, links = links, webCodes = webCodes, decidesKind = decidesKind)
    }

    /**
     * What a person or a listed link connects as (plugin 0.1.230): a missing or null kind is a
     * publisher's, as older plugins make no other, and one from a newer plugin is [ConnectKind.OTHER].
     * Never fails the list.
     */
    private fun connectKind(json: JSONObject): ConnectKind =
        ConnectKind.fromWire(json.opt("kind").takeUnless { it == JSONObject.NULL })

    /** An administrator's role, as WordPress names it ("Secretary"); null for anyone else, or when unreadable. */
    private fun connectRoleLabel(json: JSONObject, kind: ConnectKind): String? =
        if (kind == ConnectKind.ADMINISTRATOR) connectShownText(json, "roleLabel", MAX_ROLE_LABEL_CHARS) else null

    /**
     * A short text WordPress adds to the connect links list for showing only. Unreadable text
     * (not a string, too long, control characters) is left out rather than failing the list,
     * which is also the answer to a revoke.
     */
    private fun connectShownText(json: JSONObject, key: String, maxCodePoints: Int): String? {
        val value = (json.opt(key) as? String)?.trim()?.takeIf(String::isNotEmpty) ?: return null
        return value.takeIf {
            it.codePointCount(0, it.length) <= maxCodePoints && it.none { char -> Character.isISOControl(char.code) }
        }
    }

    /**
     * The link POST /connect-links made for {participantId} alone, the only request a plugin
     * before 0.1.230 takes: a publisher's link, read exactly. Its address is checked by the caller
     * against this phone's site.
     */
    fun createdConnectLink(raw: String): CreatedConnectLink {
        val json = strictObject(raw)
        require(json.keys().asSequence().toSet() == CREATED_LINK_KEYS) { "Invalid connect link" }
        return createdLink(json, ConnectKind.PUBLISHER, roleLabel = null)
    }

    /**
     * The link POST /connect-links made for {participantId, clientType: "android"} (plugin 0.1.230),
     * read exactly: a link's keys, clientType android, and the kind WordPress chose for the
     * person, with the role for an administrator's. Its address is checked by the caller against
     * this phone's site, and against that kind.
     */
    fun createdAndroidLink(raw: String): CreatedConnectLink {
        val json = strictObject(raw)
        val (kind, roleLabel) = createdKind(json, CREATED_LINK_KEYS + "clientType", "Invalid connect link")
        require(json.requiredString("clientType", "link type") == "android") { "Invalid connect link" }
        return createdLink(json, kind, roleLabel)
    }

    private fun createdLink(json: JSONObject, kind: ConnectKind, roleLabel: String?): CreatedConnectLink =
        CreatedConnectLink(
            id = connectLinkId(json, "id", "connect link"),
            url = json.requiredString("url", "connect link").also {
                require(it.length <= MAX_CONNECT_LINK_URL_CHARS) { "The connect link is too long" }
            },
            expiresAt = validatedWordPressTimestamp(json.requiredString("expiresAt", "link expiry"), "link expiry"),
            participantName = json.requiredBoundedText("participantName", "participant name", MAX_PARTICIPANT_DISPLAY_NAME_CHARS),
            kind = kind,
            roleLabel = roleLabel,
        )

    /**
     * The iPhone/iPad web app code POST /connect-links made for {participantId, clientType: "web"}
     * (plugin 0.1.230), read exactly, with the kind WordPress chose for the person and an
     * administrator's role. Its address is checked by the caller against this phone's site.
     */
    fun createdWebCode(raw: String): CreatedWebCode {
        val json = strictObject(raw)
        val (kind, roleLabel) = createdKind(json, CREATED_WEB_CODE_KEYS, "Invalid one-time code")
        require(json.requiredString("clientType", "code type") == "web") { "Invalid one-time code" }
        return CreatedWebCode(
            id = connectLinkId(json, "id", "one-time code"),
            code = json.requiredString("code", "one-time code").also {
                require(WEB_CODE_PATTERN.matches(it)) { "Invalid one-time code" }
            },
            appUrl = json.requiredString("appUrl", "web app address").also {
                require(it.length <= MAX_CONNECT_LINK_URL_CHARS) { "The web app address is too long" }
            },
            expiresAt = validatedWordPressTimestamp(json.requiredString("expiresAt", "code expiry"), "code expiry"),
            participantName = json.requiredBoundedText("participantName", "participant name", MAX_PARTICIPANT_DISPLAY_NAME_CHARS),
            kind = kind,
            roleLabel = roleLabel,
        )
    }

    /**
     * The kind WordPress chose for a new link or code (plugin 0.1.230): "publisher", or
     * "administrator" with its roleLabel. The answer holds exactly [keys], kind and, for an
     * administrator's only, roleLabel; anything else is [invalid].
     */
    private fun createdKind(json: JSONObject, keys: Set<String>, invalid: String): Pair<ConnectKind, String?> {
        val kind = when (json.opt("kind")) {
            ConnectKind.PUBLISHER.wire -> ConnectKind.PUBLISHER
            ConnectKind.ADMINISTRATOR.wire -> ConnectKind.ADMINISTRATOR
            else -> throw IllegalArgumentException(invalid)
        }
        val administrator = kind == ConnectKind.ADMINISTRATOR
        val expected = keys + "kind" + if (administrator) setOf("roleLabel") else emptySet()
        require(json.keys().asSequence().toSet() == expected) { invalid }
        val roleLabel = if (administrator) json.requiredBoundedText("roleLabel", "role", MAX_ROLE_LABEL_CHARS) else null
        return kind to roleLabel
    }

    /**
     * The ID in POST /connect-links' answer when the rest of it can't be read: WordPress made
     * the link or code all the same, so the phone revokes it rather than leave it live with
     * nobody holding it. Null unless the answer is one JSON object with a plain ID.
     */
    fun createdConnectIdOrNull(raw: String): String? = try {
        (strictObject(raw).opt("id") as? String)?.takeIf { DEVICE_ID_PATTERN.matches(it) }
    } catch (_: IllegalArgumentException) {
        null
    } catch (_: JSONException) {
        null
    }

    private fun connectLinkId(json: JSONObject, key: String, label: String): String {
        val id = json.requiredString(key, "$label ID")
        require(DEVICE_ID_PATTERN.matches(id)) { "Invalid $label ID" }
        return id
    }

    /** The hall cleaning and gardening plan, from GET or PUT /hall-duties. */
    fun hallDutyPlan(raw: String): HallDutyPlan {
        val json = strictObject(raw)
        val canEdit = json.opt("canEdit")
        require(canEdit is Boolean) { "Invalid hall cleaning permission" }
        val ownGroupId = if (json.isNull("ownGroupId")) null else json.requiredPositiveInt("ownGroupId", "hall cleaning group")
        val groupsJson = json.optJSONArray("groups") ?: throw IllegalArgumentException("Missing hall cleaning groups")
        val weeksJson = json.optJSONArray("weeks") ?: throw IllegalArgumentException("Missing hall cleaning weeks")
        require(groupsJson.length() <= MAX_HALL_DUTY_GROUPS) { "Too many hall cleaning groups" }
        require(weeksJson.length() <= MAX_HALL_DUTY_WEEKS) { "Too many hall cleaning weeks" }
        val groups = groupsJson.mapObjects { group ->
            HallDutyGroup(
                id = group.requiredPositiveInt("id", "hall cleaning group"),
                label = group.requiredBoundedText("label", "group name", MAX_HALL_DUTY_LABEL_CHARS),
            )
        }
        require(groups.map(HallDutyGroup::id).distinct().size == groups.size) { "Duplicate hall cleaning group" }
        val weeks = weeksJson.mapObjects { week ->
            HallDutyWeek(
                weekStart = hallDutyMonday(week.requiredString("weekStart", "hall cleaning week")),
                cleaning = hallDutyAssignee(week, HallDuty.CLEANING.wire),
                gardening = hallDutyAssignee(week, HallDuty.GARDENING.wire),
            )
        }
        require(weeks.map(HallDutyWeek::weekStart).distinct().size == weeks.size) { "Duplicate hall cleaning week" }
        // Plugins before 0.1.200 know one other congregation and send no list.
        val congregations = if (json.has("congregations")) {
            val list = json.optJSONArray("congregations") ?: throw IllegalArgumentException("Invalid hall congregations")
            require(list.length() <= MAX_HALL_CONGREGATIONS) { "Too many hall congregations" }
            list.mapObjects { congregation ->
                HallCongregation(
                    id = hallCongregationId(congregation, "id"),
                    name = congregation.requiredBoundedText("name", "congregation name", MAX_HALL_DUTY_LABEL_CHARS),
                )
            }.also { parsed ->
                require(parsed.map(HallCongregation::id).distinct().size == parsed.size) { "Duplicate hall congregation" }
                require(parsed.map { it.name.lowercase(Locale.ROOT) }.distinct().size == parsed.size) {
                    "Duplicate hall congregation"
                }
            }
        } else {
            null
        }
        val filled = if (json.has("filled")) {
            json.strictInt("filled")?.takeIf { it >= 0 } ?: throw IllegalArgumentException("Invalid hall cleaning fill")
        } else {
            null
        }
        return HallDutyPlan(
            canEdit = canEdit,
            ownGroupId = ownGroupId,
            thisWeek = hallDutyMonday(json.requiredString("thisWeek", "hall cleaning week")),
            from = hallDutyMonday(json.requiredString("from", "hall cleaning week")),
            sharedCongregation = json.requiredBoundedText(
                "sharedCongregation",
                "shared congregation",
                MAX_HALL_DUTY_LABEL_CHARS,
            ),
            groups = groups,
            weeks = weeks,
            congregations = congregations,
            filled = filled,
        )
    }

    private fun hallCongregationId(json: JSONObject, key: String): Int {
        val id = json.strictInt(key)
        require(id != null && id in 1..MAX_HALL_CONGREGATION_ID) { "Invalid hall congregation" }
        return id
    }

    private fun hallDutyAssignee(week: JSONObject, key: String): HallDutyAssignee? {
        require(week.has(key)) { "Missing hall duty" }
        if (week.isNull(key)) return null
        val json = week.optJSONObject(key) ?: throw IllegalArgumentException("Invalid hall duty")
        val shared = json.opt("shared")
        require(shared is Boolean) { "Invalid hall duty" }
        val groupId = if (shared) {
            require(json.has("groupId") && json.isNull("groupId")) { "Invalid hall duty" }
            null
        } else {
            json.requiredPositiveInt("groupId", "hall duty group")
        }
        // Which other congregation; plugins before 0.1.200 send no congregationId.
        val congregationId = if (json.has("congregationId") && !json.isNull("congregationId")) {
            require(shared) { "Invalid hall duty" }
            hallCongregationId(json, "congregationId")
        } else {
            null
        }
        return HallDutyAssignee(
            groupId = groupId,
            shared = shared,
            label = json.requiredBoundedText("label", "hall duty", MAX_HALL_DUTY_LABEL_CHARS),
            congregationId = congregationId,
        )
    }

    internal fun hallDutyMonday(value: String): String {
        val date = try {
            java.time.LocalDate.parse(value)
        } catch (_: DateTimeParseException) {
            throw IllegalArgumentException("Invalid hall cleaning week")
        }
        require(date.toString() == value && date.dayOfWeek == java.time.DayOfWeek.MONDAY) {
            "Invalid hall cleaning week"
        }
        return value
    }

    /** Weeks a PUT /hall-duties may carry: 1 to 60 different Mondays. */
    fun checkedHallDutyChanges(weeks: List<HallDutyWeekChange>): List<HallDutyWeekChange> {
        require(weeks.isNotEmpty() && weeks.size <= MAX_HALL_DUTY_WEEKS) { "Choose up to $MAX_HALL_DUTY_WEEKS weeks" }
        require(weeks.map(HallDutyWeekChange::weekStart).distinct().size == weeks.size) { "Duplicate hall cleaning week" }
        weeks.forEach { hallDutyMonday(it.weekStart) }
        return weeks
    }

    /**
     * A duty's request value: a group id, {"congregationId": n} for another congregation,
     * "shared" (only for a plugin before 0.1.200), or null for not planned.
     */
    fun hallDutyChoiceValue(choice: HallDutyChoice): Any? = when (choice) {
        HallDutyChoice.NotPlanned -> null
        HallDutyChoice.Shared -> "shared"
        is HallDutyChoice.Group -> choice.id.also { require(it > 0) { "Invalid hall duty group" } }
        is HallDutyChoice.Congregation -> linkedMapOf(
            "congregationId" to choice.id.also { require(it in 1..MAX_HALL_CONGREGATION_ID) { "Invalid hall congregation" } },
        )
    }

    /** A rotation helper request: a Monday, 1 to 60 weeks, one or both duties, 1 to 10 groups or congregations. */
    fun checkedHallDutyFill(fill: HallDutyFill): HallDutyFill {
        hallDutyMonday(fill.from)
        require(fill.weeks in 1..MAX_HALL_DUTY_WEEKS) { "Choose 1 to $MAX_HALL_DUTY_WEEKS weeks" }
        require(fill.duties.isNotEmpty() && fill.duties.distinct().size == fill.duties.size) { "Choose cleaning, gardening or both" }
        require(fill.pattern.size in 1..MAX_HALL_DUTY_PATTERN) { "Choose 1 to $MAX_HALL_DUTY_PATTERN groups or congregations" }
        require(fill.pattern.all { it is HallDutyChoice.Group || it is HallDutyChoice.Congregation }) {
            "Each pattern entry must be a group or a congregation"
        }
        fill.pattern.forEach { hallDutyChoiceValue(it) }
        return fill
    }

    // ---- Maintenance task cards (plugin 0.1.346) --------------------------------------
    // contracts/fixtures/mobile-maintenance-v1.json.

    private val MAINTENANCE_MONTH_PATTERN = Regex("^\\d{4}-(0[1-9]|1[0-2])$")

    /** "2026-10", as a planned month is sent. */
    internal fun checkedMaintenanceMonth(month: String): String {
        require(MAINTENANCE_MONTH_PATTERN.matches(month)) { "Invalid month" }
        return month
    }

    fun maintenanceCandidates(raw: String): List<MaintenancePerson> {
        val json = strictObject(raw)
        return parseMaintenancePeople(json.optJSONArray("candidates"))
    }

    fun maintenanceAssignment(raw: String): MaintenanceAssignment = parseMaintenanceAssignment(strictObject(raw))

    fun maintenanceOverview(raw: String): MaintenanceOverview {
        val json = strictObject(raw)
        val contactsJson = json.optJSONObject("contacts") ?: JSONObject()
        val contacts = MaintenanceContacts(
            khcId = contactsJson.optString("khcId").takeIf { it.isNotBlank() && it != "null" },
            khcName = contactsJson.optString("khcName").takeIf { it.isNotBlank() && it != "null" },
            khcActive = contactsJson.optBoolean("khcActive", false),
            assistantId = contactsJson.optString("assistantId").takeIf { it.isNotBlank() && it != "null" },
            assistantName = contactsJson.optString("assistantName").takeIf { it.isNotBlank() && it != "null" },
            assistantActive = contactsJson.optBoolean("assistantActive", false),
        )
        val categoriesArr = json.optJSONArray("categories") ?: JSONArray()
        val categories = (0 until categoriesArr.length()).mapNotNull { idx ->
            val obj = categoriesArr.optJSONObject(idx) ?: return@mapNotNull null
            val key = obj.optString("key")
            if (key.isBlank()) null else MaintenanceCategory(key = key, label = obj.optString("label", key))
        }
        val congregationsArr = json.optJSONArray("congregations") ?: JSONArray()
        val congregations = (0 until congregationsArr.length()).mapNotNull { idx ->
            val obj = congregationsArr.optJSONObject(idx) ?: return@mapNotNull null
            val id = obj.optInt("id", 0)
            val name = obj.optString("name").trim()
            if (id <= 0 || name.isBlank()) null else MaintenanceCongregation(id = id, name = name)
        }
        val myArr = json.optJSONArray("myAssignments") ?: JSONArray()
        val managedArr = json.optJSONArray("managedAssignments") ?: JSONArray()
        val dueArr = json.optJSONArray("dueCards") ?: JSONArray()
        val reqArr = json.optJSONArray("openRequests") ?: JSONArray()
        val cardsArr = json.optJSONArray("cards") ?: JSONArray()
        return MaintenanceOverview(
            currentMonth = json.optString("currentMonth"),
            isManager = json.optBoolean("isManager", false),
            canPickHelperNames = json.optBoolean("canPickHelperNames", false),
            contacts = contacts,
            categories = categories,
            congregations = congregations,
            // An older plugin also sends the cancelled ones here.
            myAssignments = (0 until myArr.length()).mapNotNull { myArr.optJSONObject(it)?.let(::parseMaintenanceAssignment) }
                .filter { it.status != "cancelled" },
            dueCards = (0 until dueArr.length()).mapNotNull { idx ->
                val obj = dueArr.optJSONObject(idx) ?: return@mapNotNull null
                val cardId = obj.optString("cardId")
                if (cardId.isBlank()) return@mapNotNull null
                MaintenanceDueCard(
                    cardId = cardId,
                    code = obj.optString("code"),
                    title = obj.optString("title", "Task card"),
                    category = obj.optString("category", "general"),
                    categoryLabel = obj.optString("categoryLabel", "General"),
                    frequencyMonths = obj.optInt("frequencyMonths", 12),
                    isHighRisk = obj.optBoolean("isHighRisk", false),
                    scheduledMonth = obj.optString("scheduledMonth"),
                    lastCompleted = obj.optString("lastCompleted").takeIf { it.isNotBlank() && it != "null" },
                    dueMonth = obj.optString("dueMonth").takeIf(MAINTENANCE_MONTH_PATTERN::matches),
                    overdue = obj.opt("overdue") == true,
                    assignedTo = obj.optString("assignedTo").takeIf { it.isNotBlank() && it != "null" },
                    assignmentId = obj.optString("assignmentId").takeIf { it.isNotBlank() && it != "null" },
                    rowVersion = obj.optInt("rowVersion").takeIf { it > 0 },
                )
            },
            managedAssignments = (0 until managedArr.length()).mapNotNull { managedArr.optJSONObject(it)?.let(::parseMaintenanceAssignment) },
            openRequests = (0 until reqArr.length()).mapNotNull { reqArr.optJSONObject(it)?.let(::parseMaintenanceHelperRequest) },
            cards = (0 until cardsArr.length()).mapNotNull { idx ->
                val obj = cardsArr.optJSONObject(idx) ?: return@mapNotNull null
                val id = obj.optString("id")
                if (id.isBlank()) return@mapNotNull null
                MaintenanceCardSummary(
                    id = id,
                    code = obj.optString("code"),
                    title = obj.optString("title", "Task card"),
                    category = obj.optString("category", "general"),
                    categoryLabel = obj.optString("categoryLabel", "General"),
                    frequencyMonths = obj.optInt("frequencyMonths", 12),
                    isHighRisk = obj.optBoolean("isHighRisk", false),
                    hasSourcePdf = obj.optBoolean("hasSourcePdf", false),
                    active = obj.optBoolean("active", true),
                    congregationId = if (obj.isNull("congregationId")) null else obj.optInt("congregationId").takeIf { it > 0 },
                    congregationName = obj.optString("congregationName").takeIf { it.isNotBlank() && it != "null" },
                    rowVersion = obj.optInt("rowVersion").takeIf { it > 0 },
                )
            },
        )
    }

    private fun parseMaintenancePeople(array: JSONArray?): List<MaintenancePerson> {
        if (array == null) return emptyList()
        return (0 until array.length()).mapNotNull { idx ->
            val obj = array.optJSONObject(idx) ?: return@mapNotNull null
            val id = obj.optString("participantId")
            if (id.isBlank()) null else MaintenancePerson(id, obj.optString("displayName", "Publisher"))
        }
    }

    private fun parseMaintenanceHelperRequest(obj: JSONObject): MaintenanceHelperRequest = MaintenanceHelperRequest(
        id = obj.optString("id"),
        assignmentId = obj.optString("assignmentId"),
        requestedById = obj.optString("requestedById"),
        requestedByName = obj.optString("requestedByName", "Publisher"),
        requestedPeople = parseMaintenancePeople(obj.optJSONArray("requestedPeople")),
        note = obj.optString("note"),
        status = obj.optString("status", "open"),
        handledAt = obj.optString("handledAt").takeIf { it.isNotBlank() && it != "null" },
        createdAt = obj.optString("createdAt"),
    )

    private fun parseMaintenanceAssignment(obj: JSONObject): MaintenanceAssignment {
        val checklistArr = obj.optJSONArray("checklist") ?: JSONArray()
        val checklist = (0 until checklistArr.length()).mapNotNull { idx ->
            val sec = checklistArr.optJSONObject(idx) ?: return@mapNotNull null
            val itemsArr = sec.optJSONArray("items") ?: JSONArray()
            val items = (0 until itemsArr.length()).mapNotNull { itemIdx ->
                val item = itemsArr.optJSONObject(itemIdx) ?: return@mapNotNull null
                val itemId = item.optString("id")
                if (itemId.isBlank()) null else MaintenanceChecklistItem(itemId, item.optString("text"))
            }
            val notesArr = sec.optJSONArray("notes") ?: JSONArray()
            val notes = (0 until notesArr.length()).mapNotNull { nIdx ->
                notesArr.optString(nIdx).takeIf { it.isNotBlank() }
            }
            MaintenanceChecklistSection(
                heading = sec.optString("heading", "GENERAL"),
                items = items,
                notes = notes,
            )
        }
        val stateObj = obj.optJSONObject("checklistState") ?: JSONObject()
        val stateMap = linkedMapOf<String, MaintenanceChecklistEntry>()
        val keys = stateObj.keys()
        while (keys.hasNext()) {
            val key = keys.next()
            val entry = stateObj.optJSONObject(key)
            if (entry != null) {
                stateMap[key] = MaintenanceChecklistEntry(
                    status = entry.optString("status"),
                    updatedAt = entry.optString("updatedAt").takeIf { it.isNotBlank() && it != "null" },
                    participantId = entry.optString("participantId").takeIf { it.isNotBlank() && it != "null" },
                )
            }
        }
        val remindersArr = obj.optJSONArray("reminders") ?: JSONArray()
        val reminders = (0 until remindersArr.length()).mapNotNull { idx ->
            remindersArr.optString(idx).takeIf { it.isNotBlank() }
        }
        val reqsArr = obj.optJSONArray("helperRequests") ?: JSONArray()
        return MaintenanceAssignment(
            id = obj.optString("id"),
            cardId = obj.optString("cardId"),
            cardCode = obj.optString("cardCode"),
            cardTitle = obj.optString("cardTitle", "Task card"),
            category = obj.optString("category", "general"),
            frequencyMonths = obj.optInt("frequencyMonths", 12),
            isHighRisk = obj.optBoolean("isHighRisk", false),
            reminders = reminders,
            checklist = checklist,
            checklistState = stateMap,
            progressTicked = obj.optInt("progressTicked", 0),
            progressTotal = obj.optInt("progressTotal", 0),
            hasSourcePdf = obj.optBoolean("hasSourcePdf", false),
            mainAssigneeId = obj.optString("mainAssigneeId"),
            mainAssigneeName = obj.optString("mainAssigneeName", "Publisher"),
            congregationId = if (obj.isNull("congregationId")) null else obj.optInt("congregationId").takeIf { it > 0 },
            congregationName = obj.optString("congregationName").takeIf { it.isNotBlank() && it != "null" },
            helpers = parseMaintenancePeople(obj.optJSONArray("helpers")),
            dueDate = obj.optString("dueDate").takeIf { it.isNotBlank() && it != "null" },
            scheduledMonth = obj.optString("scheduledMonth").takeIf { it.isNotBlank() && it != "null" },
            instructionsNote = obj.optString("instructionsNote"),
            status = obj.optString("status", "assigned"),
            completedDate = obj.optString("completedDate").takeIf { it.isNotBlank() && it != "null" },
            durationMinutes = if (obj.isNull("durationMinutes")) null else obj.optInt("durationMinutes"),
            volunteerCount = if (obj.isNull("volunteerCount")) null else obj.optInt("volunteerCount"),
            repairNotes = obj.optString("repairNotes"),
            completedAt = obj.optString("completedAt").takeIf { it.isNotBlank() && it != "null" },
            recordedAt = obj.optString("recordedAt").takeIf { it.isNotBlank() && it != "null" },
            canTickChecklist = obj.optBoolean("canTickChecklist", false),
            canComplete = obj.optBoolean("canComplete", false),
            canRequestHelp = obj.optBoolean("canRequestHelp", false),
            canRecord = obj.optBoolean("canRecord", false),
            helperRequests = (0 until reqsArr.length()).mapNotNull { reqsArr.optJSONObject(it)?.let(::parseMaintenanceHelperRequest) },
            rowVersion = obj.optInt("rowVersion", 1),
            createdAt = obj.optString("createdAt"),
            updatedAt = obj.optString("updatedAt"),
        )
    }

    // ---- Public witnessing shifts (plugin 0.1.308) ------------------------------------
    // contracts/fixtures/mobile-public-witnessing-v1.json. As below, a shift WordPress can't
    // describe is left out on its own.

    /** GET /public-witnessing. */
    fun publicWitnessing(raw: String): PublicWitnessingBundle {
        val json = strictObject(raw)
        require(json.opt("shifts") is JSONArray) { "Missing public witnessing shifts" }
        return PublicWitnessingBundle(
            today = validatedDate(json.requiredString("today", "today"), "public witnessing").toString(),
            lateNoticeHours = json.requiredPositiveInt("lateNoticeHours", "short notice"),
            shifts = json.boundedItems("shifts", MAX_WITNESSING_SHIFTS, ::witnessingShift)
                .distinctBy(PublicWitnessingShift::key),
        )
    }

    /** The answer to booking or cancelling a shift: the shift now, or null when this publisher no longer sees it. */
    fun witnessingShiftAnswer(raw: String): PublicWitnessingShift? {
        val json = strictObject(raw)
        require(json.has("shift")) { "Missing public witnessing shift" }
        if (json.isNull("shift")) return null
        return witnessingShift(json.getJSONObject("shift"))
    }

    private fun witnessingShift(shift: JSONObject): PublicWitnessingShift {
        val freePlaces = shift.strictInt("freePlaces")
        require(freePlaces != null && freePlaces >= 0) { "Invalid free places" }
        // Left out is not "nobody": only null says that the names are not for this publisher.
        require(shift.has("names")) { "Missing names" }
        val names = if (shift.isNull("names")) null else shift.getJSONArray("names")
        require(names == null || names.length() <= MAX_WITNESSING_PEOPLE) { "Too many names" }
        return PublicWitnessingShift(
            shiftId = shift.recordId("shiftId", "shift"),
            date = validatedDate(shift.requiredString("date", "shift date"), "shift").toString(),
            startTime = shift.meetingTime("startTime"),
            endTime = shift.meetingTime("endTime"),
            locationName = shift.requiredBoundedText("locationName", "location", MAX_WITNESSING_NAME_CHARS),
            locationAddress = shift.optionalBoundedText("locationAddress", MAX_WITNESSING_ADDRESS_CHARS),
            locationNotes = shift.optionalBoundedText("locationNotes", MAX_WITNESSING_NOTES_CHARS),
            shiftNotes = shift.optionalBoundedText("shiftNotes", MAX_WITNESSING_NOTES_CHARS),
            groupName = shift.optionalBoundedText("groupName", MAX_HALL_DUTY_LABEL_CHARS),
            freePlaces = freePlaces,
            booked = shift.opt("booked") == true,
            names = names?.let { list ->
                List(list.length()) { index ->
                    (list.opt(index) as? String)?.trim()?.takeIf(::isPersonName)
                        ?: throw IllegalArgumentException("Invalid name")
                }
            },
            overlapsOwn = shift.opt("overlapsOwn") == true,
            away = shift.opt("away") == true,
            canBook = shift.opt("canBook") == true,
            canCancel = shift.opt("canCancel") == true,
            lateToCancel = shift.opt("lateToCancel") == true,
        )
    }

    /** This publisher's own shifts, in GET /assignments; absent before plugin 0.1.308. */
    private fun ownWitnessingShifts(json: JSONObject): List<OwnWitnessingShift> =
        json.boundedItems("witnessingShifts", MAX_OWN_WITNESSING_SHIFTS) { shift ->
            OwnWitnessingShift(
                shiftId = shift.recordId("shiftId", "shift"),
                date = validatedDate(shift.requiredString("date", "shift date"), "shift").toString(),
                startTime = shift.meetingTime("startTime"),
                endTime = shift.meetingTime("endTime"),
                locationName = shift.requiredBoundedText("locationName", "location", MAX_WITNESSING_NAME_CHARS),
                locationAddress = shift.optionalBoundedText("locationAddress", MAX_WITNESSING_ADDRESS_CHARS),
                away = shift.opt("away") == true,
            )
        }.distinctBy { WitnessingShiftKey(it.shiftId, it.date) }

    // ---- Meetings for field service and shepherding calls (plugin 0.1.204) ------------
    // contracts/fixtures/mobile-field-service-meetings-v1.json and mobile-shepherding-v1.json.
    // Each list item is read on its own: one WordPress can't describe is left out, and the
    // rest still show. A list longer than its limit shows its first items.

    /** GET /field-service-meetings. */
    fun fieldServiceMeetingsBundle(raw: String): FieldServiceMeetingsBundle {
        val json = strictObject(raw)
        val today = validatedDate(json.requiredString("today", "today"), "field service meetings").toString()
        val from = validatedDate(json.requiredString("from", "range start"), "field service meetings")
        val to = validatedDate(json.requiredString("to", "range end"), "field service meetings")
        require(!to.isBefore(from)) { "The field service meetings range is invalid" }
        val groups = json.boundedItems("groups", MAX_FIELD_SERVICE_MEETING_GROUPS) { group ->
            FieldServiceMeetingGroup(
                id = group.fieldServiceGroupId("id"),
                name = group.requiredBoundedText("name", "group name", MAX_HALL_DUTY_LABEL_CHARS),
            )
        }.distinctBy(FieldServiceMeetingGroup::id)
        val unreadArrangements = json.unreadItemIds("arrangements", MAX_FIELD_SERVICE_ARRANGEMENTS, ::fieldServiceArrangement)
        return FieldServiceMeetingsBundle(
            today = today,
            from = from.toString(),
            to = to.toString(),
            canManageAllGroups = json.opt("canManageAllGroups") == true,
            groups = groups,
            arrangements = json.boundedItems("arrangements", MAX_FIELD_SERVICE_ARRANGEMENTS, ::fieldServiceArrangement)
                .distinctBy(FieldServiceArrangement::id),
            // A meeting never outlives a repeating meeting this app could not read: its dates
            // would offer "Change this date" with no card to say what repeats.
            meetings = json.boundedItems("meetings", MAX_FIELD_SERVICE_MEETINGS, ::fieldServiceMeeting)
                .filterNot { it.arrangementId != null && it.arrangementId in unreadArrangements }
                .distinctBy(FieldServiceMeeting::key),
            candidates = json.boundedItems("candidates", MAX_MEETING_PEOPLE) { candidate ->
                FieldServiceConductorCandidate(
                    id = candidate.recordId("id", "conductor"),
                    displayName = candidate.personName("displayName"),
                    groupId = candidate.strictInt("groupId")?.takeIf { it in 1..MAX_GROUP_ID },
                    appointment = candidate.appointment("appointment"),
                    awayDates = when (val rawDates = candidate.opt("awayDates")) {
                        is JSONArray -> (0 until minOf(rawDates.length(), MAX_FIELD_SERVICE_MEETINGS)).mapNotNull { index ->
                            (rawDates.opt(index) as? String)?.let {
                                runCatching { validatedDate(it, "away date").toString() }.getOrNull()
                            }
                        }.toSet()
                        else -> emptySet()
                    },
                )
            }.distinctBy(FieldServiceConductorCandidate::id),
            // Absent before plugin 0.1.334: false.
            groupTurnsSupported = json.opt("groupTurnsSupported") == true,
            now = (json.opt("now") as? String)?.takeIf(SCHEDULE_TIME_PATTERN::matches),
        )
    }

    /** Absent before plugin 0.1.219: Midweek. A type this app does not know leaves the item out. */
    private fun JSONObject.fieldServiceMeetingType(): FieldServiceMeetingType {
        val wire = optionalString("type", "meeting type") ?: return FieldServiceMeetingType.MIDWEEK
        return FieldServiceMeetingType.fromWire(wire) ?: throw IllegalArgumentException("Invalid meeting type")
    }

    /** Absent before plugin 0.1.219: weekly. A repeat this app does not know leaves the item out. */
    private fun JSONObject.fieldServiceRepeat(): FieldServiceRepeat {
        val wire = optionalString("repeat", "repeat") ?: return FieldServiceRepeat.WEEKLY
        return FieldServiceRepeat.fromWire(wire) ?: throw IllegalArgumentException("Invalid repeat")
    }

    /** A monthly meeting's week of the month, 1 (first) to 5 (last); a weekly meeting has none. */
    private fun JSONObject.monthWeekFor(repeat: FieldServiceRepeat): Int? {
        if (repeat != FieldServiceRepeat.MONTHLY) return null
        return strictInt("monthWeek")?.takeIf { it in MONTH_WEEK_FIRST..MONTH_WEEK_LAST }
            ?: throw IllegalArgumentException("Invalid week of the month")
    }

    /**
     * The object at [key], or null when WordPress says there is none: absent before plugin 0.1.334,
     * null on a meeting without group turns. Anything else leaves the item out, so a meeting whose
     * groups take turns is never shown as an ordinary one.
     */
    private fun JSONObject.groupTurnsObject(key: String): JSONObject? =
        if (!has(key) || isNull(key)) null else optJSONObject(key) ?: throw IllegalArgumentException("Invalid group turns")

    private fun JSONObject.fieldServiceGroupTurns(arrangementId: String): FieldServiceGroupTurns? {
        val turns = groupTurnsObject("groupTurns") ?: return null
        val groups = turns.optJSONArray("groups") ?: throw IllegalArgumentException("Missing groups that take turns")
        require(groups.length() <= MAX_GROUP_TURNS) { "Too many groups take turns" }
        return FieldServiceGroupTurns(
            startDate = validatedDate(turns.requiredString("startDate", "first turn"), "first turn").toString(),
            // Every one of them, or the meeting is left out: a list with one missing would be saved without it.
            groups = List(groups.length()) { index ->
                val group = groups.optJSONObject(index) ?: throw IllegalArgumentException("Invalid group that takes turns")
                FieldServiceMeetingGroup(
                    id = group.fieldServiceGroupId("id"),
                    name = group.requiredBoundedText("name", "group name", MAX_HALL_DUTY_LABEL_CHARS),
                )
            }.distinctBy(FieldServiceMeetingGroup::id),
            dates = turns.boundedItems("dates", MAX_GROUP_TURN_DATES, ::fieldServiceMeeting)
                .filter { it.arrangementId == arrangementId && it.groupTurn != null }
                .distinctBy(FieldServiceMeeting::key),
        )
    }

    private fun JSONObject.fieldServiceGroupTurn(): FieldServiceGroupTurn? {
        val turn = groupTurnsObject("groupTurn") ?: return null
        return FieldServiceGroupTurn(
            turnGroupId = turn.fieldServiceGroupId("turnGroupId"),
            turnGroupName = turn.requiredBoundedText("turnGroupName", "group name", MAX_HALL_DUTY_LABEL_CHARS),
            chosen = turn.opt("chosen") == true,
            // One this app does not know leaves the date out: it could not say whether the group goes.
            skipped = FieldServiceTurnSkip.fromWire(turn.opt("skipped") as? String) ?: throw IllegalArgumentException("Invalid skipped date"),
            movesOn = turn.opt("movesOn") == true,
            specialWeek = turn.opt("specialWeek") == true,
            events = turn.boundedItems("events", MAX_GROUP_TURN_EVENTS) { event ->
                FieldServiceTurnEvent(
                    type = event.requiredBoundedText("type", "event type", MAX_EVENT_TYPE_CHARS),
                    label = event.requiredBoundedText("label", "event", MAX_SPECIAL_EVENT_LABEL_CHARS),
                )
            },
        )
    }

    private fun fieldServiceArrangement(json: JSONObject): FieldServiceArrangement {
        val repeat = json.fieldServiceRepeat()
        val id = json.recordId("id", "repeating meeting")
        return FieldServiceArrangement(
            id = id,
            rowVersion = json.rowVersion(),
            groupId = json.meetingGroupId("groupId"),
            groupName = json.requiredBoundedText("groupName", "group name", MAX_HALL_DUTY_LABEL_CHARS),
            weekday = json.strictInt("weekday")?.takeIf { it in 1..7 } ?: throw IllegalArgumentException("Invalid weekday"),
            startTime = json.meetingTime("startTime"),
            locationLabel = json.requiredBoundedText("locationLabel", "location", MAX_FIELD_SERVICE_LOCATION_CHARS),
            conductorParticipantId = json.optionalRecordId("conductorParticipantId", "conductor"),
            conductorName = json.optionalPersonName("conductorName"),
            zoomUrl = json.optionalBoundedText("zoomUrl", MAX_FIELD_SERVICE_ZOOM_CHARS),
            locationNotes = json.optionalBoundedText("locationNotes", MAX_FIELD_SERVICE_NOTES_CHARS),
            // Absent before plugin 0.1.207: one conductor, no rotation.
            conductorRotation = json.boundedItems("conductorRotation", MAX_ROTATION_CONDUCTORS) { turn ->
                FieldServiceRotationConductor(
                    participantId = turn.recordId("participantId", "conductor"),
                    name = turn.optionalPersonName("name"),
                )
            }.distinctBy(FieldServiceRotationConductor::participantId),
            rotationStartDate = json.optionalString("rotationStartDate", "first turn")
                ?.takeIf(String::isNotEmpty)
                ?.let { validatedDate(it, "first turn").toString() },
            type = json.fieldServiceMeetingType(),
            repeat = repeat,
            monthWeek = json.monthWeekFor(repeat),
            groupTurns = json.fieldServiceGroupTurns(id),
        )
    }

    private fun fieldServiceMeeting(json: JSONObject): FieldServiceMeeting {
        val arrangementId = json.optionalRecordId("arrangementId", "repeating meeting")
        val overrideId = json.optionalRecordId("overrideId", "meeting change")
        require(arrangementId != null || overrideId != null) { "A meeting needs its repeating meeting or its own record" }
        val rowVersion = if (overrideId == null) null else json.rowVersion()
        // Absent before plugin 0.1.219: a one-off, or a date of a weekly meeting.
        val repeat = when (val wire = json.optionalString("repeat", "repeat")) {
            null -> if (arrangementId == null) FieldServiceMeetingRepeat.ONCE else FieldServiceMeetingRepeat.WEEKLY
            else -> FieldServiceMeetingRepeat.fromWire(wire) ?: throw IllegalArgumentException("Invalid repeat")
        }
        // Only a one-off is held once; a date of a repeating meeting is weekly or monthly.
        require((repeat == FieldServiceMeetingRepeat.ONCE) == (arrangementId == null)) { "Invalid repeat" }
        return FieldServiceMeeting(
            key = json.meetingKey("key"),
            arrangementId = arrangementId,
            overrideId = overrideId,
            rowVersion = rowVersion,
            date = validatedDate(json.requiredString("date", "meeting date"), "meeting").toString(),
            status = FieldServiceMeetingStatus.fromWire(json.optString("status"))
                ?: throw IllegalArgumentException("Invalid meeting status"),
            changed = json.opt("changed") as? Boolean ?: (overrideId != null),
            // Unsaid, a stored change is taken to hold changes: restoring it then keeps them.
            detailsChanged = json.opt("detailsChanged") as? Boolean ?: (overrideId != null),
            groupId = json.meetingGroupId("groupId"),
            groupName = json.requiredBoundedText("groupName", "group name", MAX_HALL_DUTY_LABEL_CHARS),
            startTime = json.meetingTime("startTime"),
            locationLabel = json.requiredBoundedText("locationLabel", "location", MAX_FIELD_SERVICE_LOCATION_CHARS),
            conductorParticipantId = json.optionalRecordId("conductorParticipantId", "conductor"),
            conductorName = json.optionalPersonName("conductorName"),
            zoomUrl = json.optionalBoundedText("zoomUrl", MAX_FIELD_SERVICE_ZOOM_CHARS),
            locationNotes = json.optionalBoundedText("locationNotes", MAX_FIELD_SERVICE_NOTES_CHARS),
            // Absent before plugin 0.1.207: false.
            conductorFromRotation = json.opt("conductorFromRotation") == true,
            conductorAway = json.opt("conductorAway") == true,
            type = json.fieldServiceMeetingType(),
            repeat = repeat,
            // Absent before plugin 0.1.312: false.
            started = json.opt("started") == true,
            groupTurn = json.fieldServiceGroupTurn(),
        )
    }

    /** The publisher's meetings in GET /assignments: his group's, the whole congregation's and those he conducts. */
    private fun ownFieldServiceMeetings(json: JSONObject): List<OwnFieldServiceMeeting> =
        json.boundedItems("fieldServiceMeetings", MAX_OWN_FIELD_SERVICE_MEETINGS) { meeting ->
            OwnFieldServiceMeeting(
                key = meeting.meetingKey("key"),
                date = validatedDate(meeting.requiredString("date", "meeting date"), "meeting").toString(),
                cancelled = when (FieldServiceMeetingStatus.fromWire(meeting.optString("status"))) {
                    FieldServiceMeetingStatus.SCHEDULED -> false
                    FieldServiceMeetingStatus.CANCELLED -> true
                    null -> throw IllegalArgumentException("Invalid meeting status")
                },
                groupName = meeting.requiredBoundedText("groupName", "group name", MAX_HALL_DUTY_LABEL_CHARS),
                startTime = meeting.meetingTime("startTime"),
                locationLabel = meeting.requiredBoundedText("locationLabel", "location", MAX_FIELD_SERVICE_LOCATION_CHARS),
                conductorName = meeting.optionalPersonName("conductorName"),
                zoomUrl = meeting.optionalBoundedText("zoomUrl", MAX_FIELD_SERVICE_ZOOM_CHARS),
                locationNotes = meeting.optionalBoundedText("locationNotes", MAX_FIELD_SERVICE_NOTES_CHARS),
                // Absent before plugin 0.1.219, or a type this app does not know: the meeting
                // is still shown, without its type.
                type = FieldServiceMeetingType.fromWire(meeting.opt("type") as? String),
                // Absent before plugin 0.1.310: false.
                youConduct = meeting.opt("youConduct") == true,
                // Absent before plugin 0.1.312; one this app cannot read is no way to send a notice.
                noticeTarget = (meeting.opt("noticeTarget") as? String)?.takeIf(NOTICE_TARGET_PATTERN::matches),
            )
        }.distinctBy(OwnFieldServiceMeeting::key)

    /**
     * The body of PUT /field-service-meetings/arrangements: only the keys [save] sets, a
     * cleared one as null. A new repeating meeting needs its group (or the groups that take
     * turns), day, time and place, and its week of the month when it is monthly.
     */
    fun fieldServiceArrangementBody(save: FieldServiceArrangementSave): Map<String, Any?> {
        val body = linkedMapOf<String, Any?>()
        val groupsTakeTurns = !save.groupTurns.isNullOrEmpty()
        val monthWeek = save.monthWeek?.let { week ->
            week.value?.let { value ->
                value.toIntOrNull()?.takeIf { it in MONTH_WEEK_FIRST..MONTH_WEEK_LAST && it.toString() == value }
                    ?: throw IllegalArgumentException("Choose the week of the month")
            }
        }
        if (save.id == null) {
            require(save.rowVersion == null) { "A new repeating meeting has no version" }
            require((save.groupId != null || groupsTakeTurns) && save.weekday != null && save.startTime != null && save.locationLabel != null) {
                "A new repeating meeting needs its group, day, time and place"
            }
            require((save.repeat == FieldServiceRepeat.MONTHLY) == (monthWeek != null)) {
                "A monthly meeting, and only a monthly one, needs its week of the month"
            }
            require(save.monthWeek == null || monthWeek != null) { "A new meeting has no week of the month to clear" }
        } else {
            body["id"] = checkedRecordId(save.id, "repeating meeting")
            body["rowVersion"] = checkedRowVersion(save.rowVersion)
            // A meeting that goes back to weekly clears its week; one that becomes monthly names it.
            when (save.repeat) {
                FieldServiceRepeat.WEEKLY -> require(monthWeek == null) { "A weekly meeting has no week of the month" }
                FieldServiceRepeat.MONTHLY -> require(monthWeek != null) { "Choose the week of the month" }
                null -> require(save.monthWeek == null || monthWeek != null) { "Only a meeting that goes back to weekly clears its week" }
            }
        }
        if (save.type == FieldServiceMeetingType.CART_WITNESSING) {
            // Cart Witnessing is for one group, or its groups take turns, and has no conductor: WordPress refuses the rest.
            require(save.groupId != WHOLE_CONGREGATION_GROUP_ID || groupsTakeTurns) { "Cart Witnessing is for one group" }
            require(save.conductorParticipantId == null && save.conductorRotation == null && save.rotationStartDate == null) {
                "Cart Witnessing has no conductor"
            }
        }
        save.groupId?.let { body["groupId"] = checkedMeetingGroupId(it) }
        save.weekday?.let { day ->
            require(day in 1..7) { "Choose a day of the week" }
            body["weekday"] = day
        }
        save.startTime?.let { body["startTime"] = checkedMeetingTime(it) }
        save.locationLabel?.let { body["locationLabel"] = checkedLocation(it) }
        putMeetingDetails(body, save.conductorParticipantId, save.zoomUrl, save.locationNotes)
        putConductorRotation(body, save)
        save.type?.let { body["type"] = it.wire }
        save.repeat?.let { body["repeat"] = it.wire }
        save.monthWeek?.let { body["monthWeek"] = monthWeek }
        putGroupTurns(body, save)
        return body
    }

    /**
     * 2 to 12 different groups that take turns, with the first turn's date when it is chosen, or an
     * empty list that ends the turns and names the one group the meeting is for from then on.
     */
    private fun putGroupTurns(body: MutableMap<String, Any?>, save: FieldServiceArrangementSave) {
        val groups = save.groupTurns
        if (groups.isNullOrEmpty()) {
            require(save.groupTurnsStartDate == null) { "The first turn goes with the groups that take turns" }
            if (groups != null) {
                require(save.id != null) { "A new meeting has no turns to end" }
                require(save.groupId != null) { "A meeting whose groups no longer take turns needs its group" }
                body["groupTurns"] = groups
            }
            return
        }
        require(groups.size in MIN_GROUP_TURNS..MAX_GROUP_TURNS && groups.distinct().size == groups.size && groups.all { it in 1..MAX_GROUP_ID }) {
            "Choose $MIN_GROUP_TURNS to $MAX_GROUP_TURNS different groups to take turns"
        }
        // A list and one group contradict each other, and only Cart Witnessing has groups that take turns.
        require(save.groupId == null || save.groupId == WHOLE_CONGREGATION_GROUP_ID) { "Choose one group or groups that take turns, not both" }
        require(save.type == FieldServiceMeetingType.CART_WITNESSING || (save.type == null && save.id != null)) { "Only Cart Witnessing has groups that take turns" }
        body["groupTurns"] = groups
        save.groupTurnsStartDate?.let { body["groupTurnsStartDate"] = checkedMeetingDate(it) }
    }

    /**
     * A rotation of 2 to 12 different brothers, or an empty list that clears it; never with one
     * conductor as well. Its first turn's date goes only with it.
     */
    private fun putConductorRotation(body: MutableMap<String, Any?>, save: FieldServiceArrangementSave) {
        val rotation = save.conductorRotation
        if (rotation == null) {
            require(save.rotationStartDate == null) { "The first turn goes with the brothers who take turns" }
            return
        }
        val ids = rotation.map { checkedRecordId(it, "conductor") }
        if (ids.isNotEmpty()) {
            require(ids.size in MIN_ROTATION_CONDUCTORS..MAX_ROTATION_CONDUCTORS && ids.distinct().size == ids.size) {
                "Choose $MIN_ROTATION_CONDUCTORS to $MAX_ROTATION_CONDUCTORS different brothers to take turns"
            }
            // Sending one conductor (even none) clears the rotation on WordPress: never both.
            require(save.conductorParticipantId == null) { "Choose one brother or brothers who take turns, not both" }
        } else {
            require(save.rotationStartDate == null) { "The first turn goes with the brothers who take turns" }
        }
        body["conductorRotation"] = ids
        save.rotationStartDate?.let { body["rotationStartDate"] = checkedMeetingDate(it) }
    }

    /**
     * The body of PUT /field-service-meetings/dates: a stored change by its id and version, a
     * repeating meeting's date by the meeting and the date, or a new one-off by its date,
     * group, time and place. Only the keys [save] sets are sent, a cleared one as null. Only a
     * one-off has a type of its own: a date of a repeating meeting keeps its meeting's. Only a
     * cancelled date of a repeating meeting says what happens to its group's turn, and only one
     * that is skipped or held says whose turn it was.
     */
    fun fieldServiceDateBody(save: FieldServiceDateSave): Map<String, Any?> {
        val body = linkedMapOf<String, Any?>()
        when {
            save.overrideId != null -> {
                require(save.arrangementId == null && save.date == null) { "A stored change is named by its own id" }
                body["overrideId"] = checkedRecordId(save.overrideId, "meeting change")
                body["rowVersion"] = checkedRowVersion(save.rowVersion)
            }
            save.arrangementId != null -> {
                require(save.rowVersion == null) { "A repeating meeting's date has no version until it is changed" }
                require(save.type == null) { "One date keeps its meeting's type" }
                body["arrangementId"] = checkedRecordId(save.arrangementId, "repeating meeting")
                body["date"] = checkedMeetingDate(save.date)
            }
            else -> {
                require(save.rowVersion == null) { "A new meeting has no version" }
                require(save.groupId != null && save.startTime != null && save.locationLabel != null) {
                    "A new meeting needs its group, time and place"
                }
                body["date"] = checkedMeetingDate(save.date)
            }
        }
        save.status?.let { body["status"] = it.wire }
        save.groupId?.let { body["groupId"] = checkedMeetingGroupId(it) }
        save.startTime?.let { body["startTime"] = checkedMeetingTime(it) }
        save.locationLabel?.let { body["locationLabel"] = checkedLocation(it) }
        putMeetingDetails(body, save.conductorParticipantId, save.zoomUrl, save.locationNotes)
        save.type?.let { type ->
            if (type == FieldServiceMeetingType.CART_WITNESSING) {
                require(save.groupId != WHOLE_CONGREGATION_GROUP_ID) { "Cart Witnessing is for one group" }
                require(save.conductorParticipantId?.value.isNullOrBlank()) { "Cart Witnessing has no conductor" }
            }
            body["type"] = type.wire
        }
        save.turnMovesOn?.let { movesOn ->
            require(save.status == FieldServiceMeetingStatus.CANCELLED && (save.overrideId != null || save.arrangementId != null)) {
                "Only a skipped date moves a turn on"
            }
            body["turnMovesOn"] = movesOn
        }
        save.turnGroupId?.let { group ->
            require(save.status != null && (save.overrideId != null || save.arrangementId != null)) {
                "Only a date that is skipped or held says whose turn it was"
            }
            body["turnGroupId"] = checkedTurnGroupId(group)
        }
        require(body.keys.any { it !in MEETING_ADDRESS_KEYS }) { "Nothing to save" }
        return body
    }

    /** The body that removes what is stored for a date; [turnGroupId] when that undoes a skip where groups take turns. */
    fun fieldServiceDateRemovalBody(rowVersion: Int, turnGroupId: Int?): Map<String, Any?> =
        rowVersionBody(rowVersion) + listOfNotNull(turnGroupId?.let { "turnGroupId" to checkedTurnGroupId(it) })

    private fun putMeetingDetails(
        body: MutableMap<String, Any?>,
        conductor: Clearable?,
        zoomUrl: Clearable?,
        locationNotes: Clearable?,
    ) {
        conductor?.let { body["conductorParticipantId"] = it.value?.takeIf(String::isNotBlank)?.let { id -> checkedRecordId(id, "conductor") } }
        zoomUrl?.let { body["zoomUrl"] = checkedOptionalText(it.value, MAX_FIELD_SERVICE_ZOOM_CHARS, "The Zoom link") }
        locationNotes?.let { body["locationNotes"] = checkedOptionalText(it.value, MAX_FIELD_SERVICE_NOTES_CHARS, "The notes") }
    }

    /** GET /shepherding-calls. */
    fun shepherdingBundle(raw: String): ShepherdingBundle {
        val json = strictObject(raw)
        val today = validatedDate(json.requiredString("today", "today"), "shepherding").toString()
        val from = validatedDate(json.requiredString("from", "range start"), "shepherding")
        val to = validatedDate(json.requiredString("to", "range end"), "shepherding")
        require(!to.isBefore(from)) { "The shepherding range is invalid" }
        return ShepherdingBundle(
            today = today,
            from = from.toString(),
            to = to.toString(),
            calls = json.boundedItems("calls", MAX_SHEPHERDING_CALLS, ::shepherdingCall).distinctBy(ShepherdingCall::id),
            households = json.boundedItems("households", MAX_MEETING_PEOPLE) { household ->
                ShepherdingHousehold(
                    id = household.recordId("id", "publisher"),
                    displayName = household.personName("displayName"),
                    groupName = household.optionalBoundedText("groupName", MAX_HALL_DUTY_LABEL_CHARS),
                    firstName = household.optionalBoundedText("firstName", MAX_HALL_DUTY_LABEL_CHARS).orEmpty(),
                    lastName = household.optionalBoundedText("lastName", MAX_HALL_DUTY_LABEL_CHARS).orEmpty(),
                    familyId = if (household.has("familyId") && !household.isNull("familyId")) {
                        household.recordId("familyId", "family")
                    } else {
                        null
                    },
                    // emergency_families.name is varchar(190): one long family name never hides its members.
                    familyName = household.optionalBoundedText("familyName", MAX_STORED_NAME_CODE_POINTS),
                )
            }.distinctBy(ShepherdingHousehold::id),
            visitors = json.boundedItems("visitors", MAX_MEETING_PEOPLE) { visitor ->
                ShepherdingVisitorCandidate(
                    id = visitor.recordId("id", "visitor"),
                    displayName = visitor.personName("displayName"),
                    appointment = visitor.appointment("appointment"),
                )
            }.distinctBy(ShepherdingVisitorCandidate::id),
            canDelete = json.opt("canDelete") != false,
        )
    }

    /** GET /shepherding-calls/overview (mobile-shepherding-overview-v1.json). */
    fun shepherdingOverview(raw: String): ShepherdingOverview {
        val json = strictObject(raw)
        require(json.opt("publishers") is JSONArray) { "The last visits are missing" }
        fun JSONObject.dateOrNull(key: String): String? =
            if (isNull(key)) null else validatedDate(requiredString(key, "visit date"), "visit").toString()
        // Not sent by a plugin that knows no skips.
        fun JSONObject.optionalDate(key: String): String? = if (has(key)) dateOrNull(key) else null
        return ShepherdingOverview(
            today = validatedDate(json.requiredString("today", "today"), "shepherding").toString(),
            dueAfterMonths = json.optInt("dueAfterMonths").takeIf { it > 0 } ?: 12,
            ownFamilyLeftOut = json.opt("ownFamilyLeftOut") == true,
            publishers = json.boundedItems("publishers", MAX_MEETING_PEOPLE) { person ->
                ShepherdingLastVisit(
                    id = person.recordId("id", "publisher"),
                    displayName = person.personName("displayName"),
                    groupName = person.optionalBoundedText("groupName", MAX_HALL_DUTY_LABEL_CHARS),
                    lastVisitDate = person.dateOrNull("lastVisitDate"),
                    due = person.opt("due") as? Boolean ?: throw IllegalArgumentException("Invalid due flag"),
                    visitPlanned = person.opt("visitPlanned") == true,
                    plannedVisitDate = person.dateOrNull("plannedVisitDate"),
                    skippedUntil = person.optionalDate("skippedUntil"),
                )
            }.distinctBy(ShepherdingLastVisit::id),
            skipUntil = json.optionalDate("skipUntil"),
        )
    }

    /** The body of a skip, or of its undoing (mobile-shepherding-overview-v1.json). */
    fun shepherdingSkipBody(skip: ShepherdingSkip): Map<String, Any?> = linkedMapOf(
        "skip" to skip.skip,
        "skippedUntil" to checkedMeetingDate(skip.skippedUntil),
    )

    private fun shepherdingCall(json: JSONObject): ShepherdingCall {
        val householdId = json.recordId("householdParticipantId", "publisher")
        val householdName = json.requiredBoundedText("householdName", "household name", MAX_SHEPHERDING_HOUSEHOLD_SUMMARY_CHARS)
        val parsedHouseholds = if (json.has("households") && !json.isNull("households")) {
            json.boundedItems("households", MAX_SHEPHERDING_HOUSEHOLDS) { household ->
                ShepherdingCallHousehold(
                    participantId = household.recordId("participantId", "publisher"),
                    name = household.personName("name"),
                )
            }.distinctBy(ShepherdingCallHousehold::participantId)
        } else {
            emptyList()
        }
        val visitDate = if (json.isNull("visitDate")) {
            null
        } else {
            validatedDate(json.requiredString("visitDate", "visit date"), "visit").toString()
        }
        return ShepherdingCall(
            id = json.recordId("id", "shepherding call"),
            rowVersion = json.rowVersion(),
            visitDate = visitDate,
            status = ShepherdingStatus.fromWire(json.optString("status")) ?: throw IllegalArgumentException("Invalid call status"),
            householdParticipantId = householdId,
            householdName = householdName,
            households = parsedHouseholds.ifEmpty { listOf(ShepherdingCallHousehold(householdId, householdName)) },
            // A visitor WordPress can't describe is left out; historical 1-6 visitors remain readable.
            visitors = json.boundedItems("visitors", MAX_SHEPHERDING_STORED_VISITORS) { visitor ->
                ShepherdingVisitor(
                    participantId = visitor.recordId("participantId", "visitor"),
                    name = visitor.personName("name"),
                    appointment = Appointment.fromWire(visitor.optString("appointment")),
                )
            }.distinctBy(ShepherdingVisitor::participantId),
            notes = json.optionalBoundedText("notes", MAX_SHEPHERDING_NOTES_CHARS),
        )
    }

    /** The calls this brother goes on, in GET /assignments; absent before plugin 0.1.204. */
    private fun ownShepherdingVisits(json: JSONObject): List<OwnShepherdingVisit> =
        json.boundedItems("shepherdingVisits", MAX_OWN_SHEPHERDING_VISITS) { visit ->
            val status = ShepherdingStatus.fromWire(visit.optString("status"))
            require(status == ShepherdingStatus.PLANNED || status == ShepherdingStatus.POSTPONED) { "Invalid visit status" }
            // "Just you" must be true: a visit without a readable list of the others is left
            // out, as the iPhone/iPad web app leaves it out, never shown as one he goes on alone.
            val others = visit.opt("otherVisitors") as? JSONArray ?: throw IllegalArgumentException("Missing other visitors")
            require(others.length() <= MAX_SHEPHERDING_STORED_VISITORS - 1) { "Too many other visitors" }
            val visitDate = if (visit.isNull("visitDate")) {
                null
            } else {
                validatedDate(visit.requiredString("visitDate", "visit date"), "visit").toString()
            }
            OwnShepherdingVisit(
                id = visit.recordId("id", "shepherding call"),
                visitDate = visitDate,
                status = status,
                householdName = visit.requiredBoundedText("householdName", "household name", MAX_SHEPHERDING_HOUSEHOLD_SUMMARY_CHARS),
                otherVisitors = List(others.length()) { index ->
                    (others.opt(index) as? String)?.trim()?.takeIf(::isPersonName)
                        ?: throw IllegalArgumentException("Invalid other visitor")
                },
            )
        }.distinctBy(OwnShepherdingVisit::id)

    /** Upcoming Service Overseer group visits, in GET /assignments; absent before plugin 0.1.206. */
    private fun ownGroupVisits(json: JSONObject): List<OwnGroupVisit> =
        json.boundedItems("groupVisits", MAX_OWN_GROUP_VISITS) { visit ->
            val status = ShepherdingStatus.fromWire(visit.optString("status"))
            require(status == ShepherdingStatus.PLANNED || status == ShepherdingStatus.POSTPONED) { "Invalid group visit status" }
            val start = validatedDate(visit.requiredString("startDate", "start date"), "group visit")
            val end = validatedDate(visit.requiredString("endDate", "end date"), "group visit")
            require(!end.isBefore(start)) { "Invalid group visit range" }
            val remindersJson = visit.opt("reminders") as? JSONArray
            val reminders = if (remindersJson == null) {
                emptyList()
            } else {
                List(minOf(remindersJson.length(), 4)) { idx ->
                    GroupVisitReminder.fromWire(remindersJson.opt(idx) as? String)
                }.filterNotNull().distinct()
            }
            OwnGroupVisit(
                id = visit.recordId("id", "group visit"),
                groupId = visit.fieldServiceGroupId("groupId"),
                groupName = visit.requiredBoundedText("groupName", "group name", MAX_HALL_DUTY_LABEL_CHARS),
                startDate = start.toString(),
                endDate = end.toString(),
                status = status,
                forOwnGroup = visit.opt("forOwnGroup") == true,
                reminders = reminders,
            )
        }.distinctBy(OwnGroupVisit::id)

    /** Public non-sensitive special events in GET /schedule; absent before plugin 0.1.234. */
    private fun scheduleSpecialEvents(json: JSONObject): List<PublicSpecialEvent> =
        json.boundedItems("specialEvents", MAX_SCHEDULE_SPECIAL_EVENTS, ::publicSpecialEvent)
            .distinctBy(PublicSpecialEvent::id)

    /** Upcoming congregation special events in GET /assignments; absent before plugin 0.1.234. */
    private fun ownSpecialEvents(json: JSONObject): List<PublicSpecialEvent> =
        json.boundedItems("specialEvents", MAX_OWN_SPECIAL_EVENTS, ::publicSpecialEvent)
            .distinctBy(PublicSpecialEvent::id)

    private fun publicSpecialEvent(event: JSONObject): PublicSpecialEvent {
        val start = validatedDate(event.requiredString("startDate", "start date"), "special event")
        val end = validatedDate(event.requiredString("endDate", "end date"), "special event")
        require(!end.isBefore(start)) { "Invalid special event range" }
        return PublicSpecialEvent(
            id = event.recordId("id", "special event"),
            type = SpecialEventType.fromWire(event.optString("type")) ?: SpecialEventType.OTHER,
            label = event.requiredBoundedText("label", "title", MAX_SPECIAL_EVENT_LABEL_CHARS),
            startDate = start.toString(),
            endDate = end.toString(),
            cancelsMidweek = event.opt("cancelsMidweek") as? Boolean,
            cancelsWeekend = event.opt("cancelsWeekend") as? Boolean,
        )
    }

    /**
     * GET /special-events (Coordinator only). Each event is read on its own: one this app
     * cannot read (a type from a newer plugin, say) is left out rather than hiding the rest.
     */
    fun specialEventsBundle(raw: String): SpecialEventsBundle {
        val json = strictObject(raw)
        val today = validatedDate(json.requiredString("today", "today"), "special events").toString()
        val array = json.optJSONArray("events") ?: throw IllegalArgumentException("Missing special events list")
        require(array.length() <= MAX_SPECIAL_EVENTS) { "Too many special events" }
        val events = List(array.length()) { index ->
            array.optJSONObject(index)?.let { obj -> runCatching { specialEventObject(obj) }.getOrNull() }
        }.filterNotNull().distinctBy(SpecialEvent::id)
        val cancelling = json.optJSONArray("cancellingTypes")?.let { types ->
            List(types.length()) { SpecialEventType.fromWire(types.opt(it) as? String) }.filterNotNull().toSet()
        }
        return SpecialEventsBundle(
            today = today,
            events = events,
            cancellingTypes = cancelling,
            weekendProgramme = json.opt("weekendProgramme") == true,
        )
    }

    /** Response from POST /special-events or PUT /special-events/{id}. */
    fun specialEvent(raw: String): SpecialEvent = specialEventObject(strictObject(raw))

    private fun specialEventObject(json: JSONObject): SpecialEvent {
        val type = SpecialEventType.fromWire(json.requiredString("type", "type"))
            ?: throw IllegalArgumentException("Invalid special event type")
        val start = validatedDate(json.requiredString("startDate", "start date"), "special event")
        val end = validatedDate(json.requiredString("endDate", "end date"), "special event")
        require(!end.isBefore(start)) { "Invalid special event dates" }
        val song = json.nullableInt("closingSongNumber")
        val weekendSong = json.nullableInt("weekendClosingSongNumber")
        require(listOfNotNull(song, weekendSong).all { it in 1..MAX_SPECIAL_EVENT_CLOSING_SONG }) { "Invalid closing song number" }
        return SpecialEvent(
            id = json.recordId("id", "special event"),
            type = type,
            label = json.requiredBoundedText("label", "title", MAX_SPECIAL_EVENT_LABEL_CHARS),
            startDate = start.toString(),
            endDate = end.toString(),
            notes = json.optionalBoundedText("notes", MAX_SPECIAL_EVENT_NOTES_CHARS),
            circuitOverseerName = json.optionalBoundedText("circuitOverseerName", MAX_SPECIAL_EVENT_CIRCUIT_OVERSEER_CHARS),
            serviceTalkTitle = json.optionalBoundedText("serviceTalkTitle", MAX_SPECIAL_EVENT_SERVICE_TALK_CHARS),
            closingSongNumber = song,
            createdAt = json.nonBlankString("createdAt"),
            updatedAt = json.nonBlankString("updatedAt"),
            cancelsMidweek = json.opt("cancelsMidweek") as? Boolean,
            cancelsWeekend = json.opt("cancelsWeekend") as? Boolean,
            // Extra: the event is saved, whatever this says.
            talkNotice = (json.opt("talkNotice") as? String)?.trim()?.take(MAX_SPECIAL_EVENT_NOTES_CHARS)?.ifEmpty { null },
            publicTalkTitle = json.optionalBoundedText("publicTalkTitle", MAX_SPECIAL_EVENT_SERVICE_TALK_CHARS),
            concludingTalkTitle = json.optionalBoundedText("concludingTalkTitle", MAX_SPECIAL_EVENT_SERVICE_TALK_CHARS),
            weekendClosingSongNumber = weekendSong,
        )
    }

    /** POST /special-events or PUT /special-events/{id} request body. */
    fun specialEventBody(save: SpecialEventSave): Map<String, Any?> {
        val label = checkedOptionalText(save.label, MAX_SPECIAL_EVENT_LABEL_CHARS, "Title")
            ?: throw IllegalArgumentException("Enter a title for this special event")
        val start = checkedMeetingDate(save.startDate)
        val end = checkedMeetingDate(save.endDate)
        require(!LocalDate.parse(end).isBefore(LocalDate.parse(start))) {
            "End date must be on or after the start date"
        }
        val notes = checkedOptionalText(save.notes, MAX_SPECIAL_EVENT_NOTES_CHARS, "Notes")
        val isCircuit = save.type == SpecialEventType.CIRCUIT_VISIT
        // Optional, as in WordPress: an older circuit visit can have no name, and a new one
        // without a name takes the one saved in WordPress (the key is then left out below).
        val co = if (isCircuit) {
            checkedOptionalText(save.circuitOverseerName, MAX_SPECIAL_EVENT_CIRCUIT_OVERSEER_CHARS, "Circuit overseer")
        } else {
            null
        }
        val talk = if (isCircuit) {
            checkedOptionalText(save.serviceTalkTitle, MAX_SPECIAL_EVENT_SERVICE_TALK_CHARS, "Service talk title")
        } else {
            null
        }
        val song = if (isCircuit) {
            save.closingSongNumber?.also {
                require(it in 1..MAX_SPECIAL_EVENT_CLOSING_SONG) {
                    "Closing song number must be between 1 and $MAX_SPECIAL_EVENT_CLOSING_SONG"
                }
            }
        } else {
            null
        }
        // Null is left out: a plugin before 0.1.325 refuses the three weekend keys.
        val weekend = save.weekend?.takeIf { isCircuit }
        val publicTalk = checkedOptionalText(weekend?.publicTalkTitle, MAX_SPECIAL_EVENT_SERVICE_TALK_CHARS, "Public talk title")
        val concludingTalk = checkedOptionalText(weekend?.concludingTalkTitle, MAX_SPECIAL_EVENT_SERVICE_TALK_CHARS, "Concluding talk title")
        weekend?.closingSongNumber?.let {
            require(it in 1..MAX_SPECIAL_EVENT_CLOSING_SONG) {
                "Weekend closing song number must be between 1 and $MAX_SPECIAL_EVENT_CLOSING_SONG"
            }
        }
        return linkedMapOf(
            "type" to save.type.wireValue,
            "label" to label,
            "startDate" to start,
            "endDate" to end,
            "notes" to notes,
            "circuitOverseerName" to co,
            "serviceTalkTitle" to talk,
            "closingSongNumber" to song,
        ).apply {
            if (isCircuit && co == null && save.id == null) remove("circuitOverseerName")
            if (weekend != null) {
                put("publicTalkTitle", publicTalk)
                put("concludingTalkTitle", concludingTalk)
                put("weekendClosingSongNumber", weekend.closingSongNumber)
            }
            // A circuit visit moves the midweek meeting and never cancels one.
            if (!isCircuit && save.cancelsMidweek != null && save.cancelsWeekend != null) {
                put("cancelsMidweek", save.cancelsMidweek)
                put("cancelsWeekend", save.cancelsWeekend)
            }
        }
    }

    /** GET /group-visits. */
    fun groupVisitsBundle(raw: String): GroupVisitsBundle {
        val json = strictObject(raw)
        val today = validatedDate(json.requiredString("today", "today"), "group visits").toString()
        val from = validatedDate(json.requiredString("from", "range start"), "group visits")
        val to = validatedDate(json.requiredString("to", "range end"), "group visits")
        require(!to.isBefore(from)) { "The group visits range is invalid" }
        return GroupVisitsBundle(
            today = today,
            from = from.toString(),
            to = to.toString(),
            groups = json.boundedItems("groups", MAX_FIELD_SERVICE_MEETING_GROUPS) { group ->
                FieldServiceMeetingGroup(
                    id = group.fieldServiceGroupId("id"),
                    name = group.requiredBoundedText("name", "group name", MAX_HALL_DUTY_LABEL_CHARS),
                )
            }.distinctBy(FieldServiceMeetingGroup::id),
            visits = json.boundedItems("visits", MAX_GROUP_VISITS, ::groupVisit).distinctBy(GroupVisit::id),
        )
    }

    private fun groupVisit(json: JSONObject): GroupVisit {
        val start = validatedDate(json.requiredString("startDate", "start date"), "group visit")
        val end = validatedDate(json.requiredString("endDate", "end date"), "group visit")
        require(!end.isBefore(start)) { "Invalid group visit dates" }
        return GroupVisit(
            id = json.recordId("id", "group visit"),
            rowVersion = json.rowVersion(),
            groupId = json.fieldServiceGroupId("groupId"),
            groupName = json.requiredBoundedText("groupName", "group name", MAX_HALL_DUTY_LABEL_CHARS),
            startDate = start.toString(),
            endDate = end.toString(),
            status = ShepherdingStatus.fromWire(json.optString("status")) ?: throw IllegalArgumentException("Invalid visit status"),
            notes = json.optionalBoundedText("notes", MAX_GROUP_VISIT_NOTES_CHARS),
        )
    }

    /** PUT /group-visits body. */
    fun groupVisitBody(save: GroupVisitSave): Map<String, Any?> {
        val body = linkedMapOf<String, Any?>()
        if (save.id == null) {
            require(save.rowVersion == null) { "A new group visit has no version" }
            require(save.groupId != null && save.startDate != null && save.endDate != null && save.status != null) {
                "A new group visit needs its group, dates and status"
            }
        } else {
            body["id"] = checkedRecordId(save.id, "group visit")
            body["rowVersion"] = checkedRowVersion(save.rowVersion)
        }
        save.groupId?.let {
            require(it > 0) { "Choose a group" }
            body["groupId"] = it
        }
        save.startDate?.let { body["startDate"] = checkedMeetingDate(it) }
        save.endDate?.let { body["endDate"] = checkedMeetingDate(it) }
        save.status?.let { body["status"] = it.wire }
        save.notes?.let { notes ->
            body["notes"] = checkedOptionalText(notes.value, MAX_GROUP_VISIT_NOTES_CHARS, "The notes")
                ?: if (save.id == null) "" else null
        }
        require(save.id == null || body.size > 2) { "Nothing to save" }
        return body
    }

    /** POST /group-visits/generate request body. */
    fun groupVisitGenerateBody(request: GroupVisitGenerateRequest): Map<String, Any?> {
        require(request.count in 1..MAX_GROUP_VISIT_GENERATE) { "Choose between 1 and $MAX_GROUP_VISIT_GENERATE visits" }
        require(request.groupIds.isNotEmpty() && request.groupIds.all { it > 0 }) { "Choose at least one group" }
        return linkedMapOf(
            "startDate" to checkedMeetingDate(request.startDate),
            "interval" to request.interval.wire,
            "count" to request.count,
            "groupIds" to request.groupIds.distinct(),
            "skipCongregationEvents" to request.skipCongregationEvents,
            "save" to request.save,
        )
    }

    /** POST /group-visits/generate response. */
    fun groupVisitGenerateResult(raw: String): GroupVisitGenerateResult {
        val json = strictObject(raw)
        val saved = json.opt("saved") == true
        val generated: (JSONObject) -> GeneratedGroupVisit = { visit ->
            val start = validatedDate(visit.requiredString("startDate", "start date"), "generated visit")
            val end = validatedDate(visit.requiredString("endDate", "end date"), "generated visit")
            require(!end.isBefore(start)) { "Invalid generated dates" }
            GeneratedGroupVisit(
                groupId = visit.fieldServiceGroupId("groupId"),
                groupName = visit.requiredBoundedText("groupName", "group name", MAX_HALL_DUTY_LABEL_CHARS),
                startDate = start.toString(),
                endDate = end.toString(),
                status = ShepherdingStatus.fromWire(visit.optString("status")) ?: ShepherdingStatus.PLANNED,
            )
        }
        val visits = json.boundedItems("visits", MAX_GROUP_VISIT_GENERATE, generated)
        // The slots WordPress left out because the group already has a visit then.
        val alreadyPlanned = json.boundedItems("alreadyPlanned", MAX_GROUP_VISIT_GENERATE, generated)
        val skipped = json.boundedItems("skippedEvents", MAX_GROUP_VISIT_GENERATE * 4) { event ->
            SkippedCongregationEvent(
                date = validatedDate(event.requiredString("date", "event date"), "event").toString(),
                label = event.optionalBoundedText("label", MAX_HALL_DUTY_LABEL_CHARS).orEmpty(),
                type = event.optionalBoundedText("type", 32).orEmpty(),
            )
        }
        return GroupVisitGenerateResult(saved = saved, visits = visits, skippedEvents = skipped, alreadyPlanned = alreadyPlanned)
    }

    /**
     * The body of PUT /shepherding-calls: only the keys [save] sets, cleared notes or TBD date as null.
     * A new call needs its date (or Clearable(null) for Date TBD), households, status and two visitors.
     */
    fun shepherdingCallBody(save: ShepherdingCallSave): Map<String, Any?> {
        val body = linkedMapOf<String, Any?>()
        if (save.id == null) {
            require(save.rowVersion == null) { "A new call has no version" }
            val hasHouseholds = save.householdParticipantIds != null || save.householdParticipantId != null
            require(
                save.visitDate != null && hasHouseholds && save.status != null &&
                    save.visitorParticipantIds != null,
            ) { "A new call needs its date, publisher, status and visitors" }
        } else {
            body["id"] = checkedRecordId(save.id, "shepherding call")
            body["rowVersion"] = checkedRowVersion(save.rowVersion)
        }
        save.visitDate?.let { body["visitDate"] = it.value?.let(::checkedMeetingDate) }
        save.householdParticipantIds?.let { ids ->
            require(ids.size in 1..MAX_SHEPHERDING_HOUSEHOLDS) { "Choose 1 to $MAX_SHEPHERDING_HOUSEHOLDS publishers" }
            require(ids.distinct().size == ids.size) { "Each publisher can be chosen once" }
            body["householdParticipantIds"] = ids.map { checkedRecordId(it, "publisher") }
        }
        if (save.householdParticipantIds == null) {
            save.householdParticipantId?.let { body["householdParticipantId"] = checkedRecordId(it, "publisher") }
        }
        save.status?.let { body["status"] = it.wire }
        save.visitorParticipantIds?.let { ids ->
            require(ids.size in MIN_SHEPHERDING_VISITORS..MAX_SHEPHERDING_VISITORS) { "Choose $MAX_SHEPHERDING_VISITORS visitors" }
            require(ids.distinct().size == ids.size) { "Each visitor can be chosen once" }
            body["visitorParticipantIds"] = ids.map { checkedRecordId(it, "visitor") }
        }
        save.notes?.let { notes ->
            // A new call sends its notes even when there are none, as WordPress's own form does.
            body["notes"] = checkedOptionalText(notes.value, MAX_SHEPHERDING_NOTES_CHARS, "The notes")
                ?: if (save.id == null) "" else null
        }
        require(save.id == null || body.size > 2) { "Nothing to save" }
        return body
    }

    /** POST …/delete: the version this phone showed. */
    fun rowVersionBody(rowVersion: Int): Map<String, Any?> = linkedMapOf("rowVersion" to checkedRowVersion(rowVersion))

    internal fun checkedRecordId(value: String, label: String): String {
        require(RECORD_ID_PATTERN.matches(value)) { "Invalid $label" }
        return value
    }

    private fun checkedRowVersion(value: Int?): Int {
        require(value != null && value >= 1) { "A change needs the version shown" }
        return value
    }

    /** A meeting's group: a group, or 0 for the whole congregation. */
    private fun checkedMeetingGroupId(value: Int): Int {
        require(value == WHOLE_CONGREGATION_GROUP_ID || value in 1..MAX_GROUP_ID) { "Choose a group" }
        return value
    }

    /** The group whose turn a date was: never the whole congregation. */
    private fun checkedTurnGroupId(value: Int): Int {
        require(value in 1..MAX_GROUP_ID) { "A turn is a group's" }
        return value
    }

    private fun checkedMeetingTime(value: String): String {
        require(SCHEDULE_TIME_PATTERN.matches(value)) { "Enter the time as HH:MM" }
        return value
    }

    private fun checkedMeetingDate(value: String?): String {
        val date = value?.let { runCatching { LocalDate.parse(it) }.getOrNull() }
        require(date != null && date.toString() == value) { "Choose a date" }
        return value
    }

    private fun checkedLocation(value: String): String {
        val text = value.trim()
        require(text.isNotEmpty()) { "Enter where the meeting is" }
        require(text.codePointCount(0, text.length) <= MAX_FIELD_SERVICE_LOCATION_CHARS) {
            "The place can be up to $MAX_FIELD_SERVICE_LOCATION_CHARS characters"
        }
        return text
    }

    /** Text for a key that can be cleared: null when blank. */
    private fun checkedOptionalText(value: String?, maxChars: Int, label: String): String? {
        val text = value?.trim()?.takeIf(String::isNotEmpty) ?: return null
        require(text.codePointCount(0, text.length) <= maxChars) { "$label can be up to $maxChars characters" }
        return text
    }

    private fun JSONObject.fieldServiceGroupId(key: String): Int =
        strictInt(key)?.takeIf { it in 1..MAX_GROUP_ID } ?: throw IllegalArgumentException("Invalid group")

    /** A field service meeting's group: a group, or 0 for the whole congregation (plugin 0.1.207). */
    private fun JSONObject.meetingGroupId(key: String): Int =
        strictInt(key)?.takeIf { it == WHOLE_CONGREGATION_GROUP_ID || it in 1..MAX_GROUP_ID }
            ?: throw IllegalArgumentException("Invalid group")

    private fun JSONObject.rowVersion(): Int =
        strictInt("rowVersion")?.takeIf { it >= 1 } ?: throw IllegalArgumentException("Invalid version")

    private fun JSONObject.meetingTime(key: String): String {
        val value = requiredString(key, "time")
        require(SCHEDULE_TIME_PATTERN.matches(value)) { "Invalid time" }
        return value
    }

    private fun JSONObject.meetingKey(key: String): String {
        val value = requiredString(key, "meeting key")
        require(value.length in 1..MAX_MEETING_KEY_CHARS && value.none { Character.isISOControl(it.code) }) { "Invalid meeting key" }
        return value
    }

    private fun JSONObject.recordId(key: String, label: String): String {
        val value = requiredString(key, label)
        require(RECORD_ID_PATTERN.matches(value)) { "Invalid $label" }
        return value
    }

    private fun JSONObject.optionalRecordId(key: String, label: String): String? =
        optionalString(key, label)?.takeIf(String::isNotEmpty)?.also {
            require(RECORD_ID_PATTERN.matches(it)) { "Invalid $label" }
        }

    private fun JSONObject.personName(key: String): String =
        requiredBoundedText(key, "name", MAX_PARTICIPANT_DISPLAY_NAME_CHARS)

    private fun JSONObject.optionalPersonName(key: String): String? =
        optionalBoundedText(key, MAX_PARTICIPANT_DISPLAY_NAME_CHARS)?.also {
            require(it.none { character -> Character.isISOControl(character.code) }) { "Invalid name" }
        }

    private fun isPersonName(value: String): Boolean =
        value.isNotEmpty() && value.codePointCount(0, value.length) <= MAX_PARTICIPANT_DISPLAY_NAME_CHARS &&
            value.none { Character.isISOControl(it.code) }

    private fun JSONObject.appointment(key: String): Appointment =
        Appointment.fromWire(optString(key)) ?: throw IllegalArgumentException("Invalid appointment")

    /**
     * The ids of the first [max] objects of the array at [key] that [parse] refuses, each read
     * as a plain string: what depends on one of them is left out with it.
     */
    private fun <T> JSONObject.unreadItemIds(key: String, max: Int, parse: (JSONObject) -> T): Set<String> {
        val array = optJSONArray(key) ?: return emptySet()
        return (0 until minOf(array.length(), max)).mapNotNull { index ->
            array.optJSONObject(index)
                ?.takeIf { item -> runCatching { parse(item) }.isFailure }
                ?.let { item -> (item.opt("id") as? String)?.takeIf(String::isNotEmpty) }
        }.toSet()
    }

    /** The first [max] objects of the array at [key] that [parse] accepts; none when it is absent. */
    private fun <T> JSONObject.boundedItems(key: String, max: Int, parse: (JSONObject) -> T): List<T> {
        val array = optJSONArray(key) ?: return emptyList()
        return (0 until minOf(array.length(), max)).mapNotNull { index ->
            array.optJSONObject(index)?.let { item -> runCatching { parse(item) }.getOrNull() }
        }
    }

    private fun messagesVersionValue(json: JSONObject): String {
        val version = json.requiredString("version", "messages version")
        require(MESSAGES_VERSION_PATTERN.matches(version)) { "Invalid messages version" }
        return version
    }

    /** An audience this version does not know is treated as the most private one. */
    private fun noticeAudience(json: JSONObject): String =
        json.optString("audienceType", "all").trim().lowercase().takeIf { it in ALLOWED_NOTICE_AUDIENCES } ?: "elders"

    private fun noticeCategory(json: JSONObject): String =
        json.optString("category", "general").trim().lowercase().takeIf { it in ALLOWED_NOTICE_CATEGORIES } ?: "general"

    private fun noticeAudienceGroup(json: JSONObject): Int? =
        (json.opt("audienceGroupId") as? Number)?.toInt()?.takeIf { it > 0 }

    private fun noticeAudienceLabel(json: JSONObject): String = json.optString("audienceLabel", "").trim().take(120)

    /** Empty for a notice that is only a title and a file: with noText, nobody wrote what body says. It is there for older apps. */
    private fun noticeText(json: JSONObject): String {
        if (json.opt("noText") == true) return ""
        val body = json.requiredString("body", "message").trim()
        require(body.isNotEmpty()) { "Missing message" }
        require(body.codePointCount(0, body.length) <= MAX_CONGREGATION_MESSAGE_CHARS) {
            "The message is too long"
        }
        // Line breaks are the only control characters a message may carry.
        require(body.none { it != '\n' && Character.isISOControl(it.code) }) {
            "The message contains invalid characters"
        }
        return body
    }

    /** Empty for a notice from before notices had titles. */
    private fun noticeTitle(json: JSONObject): String = json.optString("title", "").trim().also { candidate ->
        require(candidate.codePointCount(0, candidate.length) <= MAX_CONGREGATION_MESSAGE_TITLE_CHARS) {
            "The notice title is too long"
        }
        require(candidate.none { Character.isISOControl(it.code) }) {
            "The notice title contains invalid characters"
        }
    }

    /** The files of a notice, or of one that waits. One of a kind this version cannot open is left out; the notice itself still shows. */
    private fun noticeAttachments(json: JSONObject): List<NoticeAttachment> {
        val files = json.optJSONArray("attachments") ?: return emptyList()
        require(files.length() <= MAX_CONGREGATION_MESSAGE_ATTACHMENTS) {
            "Too many notice attachments"
        }
        return files.mapObjects { it }
            .filter { it.optString("mimeType").trim().lowercase() in NOTICE_FILE_TYPES }
            .map { att ->
                val attId = att.requiredString("id", "attachment ID")
                require(DEVICE_ID_PATTERN.matches(attId)) { "Invalid attachment ID" }
                val size = att.optLong("byteSize", -1L)
                require(size in 1L..MAX_NOTICE_FILE_BYTES) { "Invalid attachment size" }
                NoticeAttachment(
                    id = attId,
                    fileName = att.requiredBoundedText("fileName", "attachment name", 200),
                    mimeType = att.requiredString("mimeType", "attachment type").trim().lowercase(),
                    byteSize = size,
                    createdAt = att.optString("createdAt", "").trim(),
                    width = att.optInt("width").takeIf { it in 1..MAX_NOTICE_PICTURE_SIDE } ?: 0,
                    height = att.optInt("height").takeIf { it in 1..MAX_NOTICE_PICTURE_SIDE } ?: 0,
                )
            }
    }

    private fun congregationMessage(json: JSONObject): CongregationMessage {
        val id = json.requiredString("id", "message ID")
        require(DEVICE_ID_PATTERN.matches(id)) { "Invalid message ID" }
        val body = noticeText(json)
        val mine = json.opt("mine")
        require(mine is Boolean) { "Invalid message owner" }
        val title = noticeTitle(json)
        val category = noticeCategory(json)
        val isPinned = json.optBoolean("isPinned", false)
        val isStanding = json.optBoolean("isStanding", false)
        val audienceType = noticeAudience(json)
        val audienceGroupId = noticeAudienceGroup(json)
        val audienceLabel = noticeAudienceLabel(json)
        val updatedAt = json.optString("updatedAt", "").trim().takeIf { it.isNotEmpty() }?.let {
            runCatching { validatedWordPressTimestamp(it, "message update") }.getOrNull()
        }
        return CongregationMessage(
            id = id,
            body = body,
            authorName = json.requiredBoundedText(
                "authorName",
                "message sender",
                MAX_CONGREGATION_MESSAGE_AUTHOR_CHARS,
            ),
            createdAt = validatedWordPressTimestamp(
                json.requiredString("createdAt", "message time"),
                "message",
            ),
            expiresAt = validatedWordPressTimestamp(
                json.requiredString("expiresAt", "message expiry"),
                "message expiry",
            ),
            mine = mine,
            title = title,
            category = category,
            isPinned = isPinned,
            isStanding = isStanding,
            audienceType = audienceType,
            audienceGroupId = audienceGroupId,
            audienceLabel = audienceLabel,
            updatedAt = updatedAt,
            attachments = noticeAttachments(json),
            revision = (json.opt("revision") as? String)?.takeIf { it.length in 1..64 },
        )
    }

    fun selfReportOverview(raw: String): SelfReportOverview {
        val json = strictObject(raw)
        val peopleJson = json.optJSONArray("people") ?: throw IllegalArgumentException("Missing report people")
        require(peopleJson.length() in 1..MAX_SELF_REPORT_PEOPLE) { "Invalid report people" }
        val people = peopleJson.mapObjects(::selfReportPerson)
        require(people.map(SelfReportPerson::participantId).distinct().size == people.size) {
            "Duplicate report person"
        }
        require(people.count(SelfReportPerson::isSelf) == 1 && people.first().isSelf) {
            "The report form must start with this phone's publisher"
        }
        return SelfReportOverview(
            people = people,
            // An extra: a malformed one is left out, so the report form still loads.
            reminderSchedule = json.optJSONObject("reminderSchedule")?.let {
                runCatching { reportReminderSchedule(it) }.getOrNull()
            },
        )
    }

    private fun reportReminderSchedule(json: JSONObject): ReportReminderSchedule {
        val enabled = json.opt("enabled")
        require(enabled is Boolean) { "Invalid report reminder enabled flag" }
        val daysJson = json.optJSONArray("days") ?: throw IllegalArgumentException("Missing report reminder days")
        require(daysJson.length() in 1..10) { "Invalid report reminder days" }
        val days = buildList {
            for (index in 0 until daysJson.length()) {
                val rawDay = daysJson.opt(index)
                require(rawDay is Int && rawDay in 1..28) { "Invalid report reminder day" }
                add(rawDay)
            }
        }.distinct().sorted()
        require(days.isNotEmpty()) { "Invalid report reminder days" }
        val hour = json.opt("hour")
        require(hour is Int && hour in 7..20) { "Invalid report reminder hour" }
        return ReportReminderSchedule(
            enabled = enabled,
            days = days,
            hour = hour,
        )
    }

    private fun selfReportPerson(json: JSONObject): SelfReportPerson {
        val participantId = json.requiredString("participantId", "report publisher")
        require(TERRITORY_ID_PATTERN.matches(participantId)) { "Invalid report publisher ID" }
        val isSelf = json.opt("isSelf")
        require(isSelf is Boolean) { "Invalid report publisher flag" }
        val continuous = json.opt("isContinuousAuxiliary")
        require(continuous is Boolean) { "Invalid continuous auxiliary flag" }
        val pioneerStatus = json.requiredString("pioneerStatus", "pioneer status")
        require(pioneerStatus in SELF_REPORT_PIONEER_STATUSES) { "Invalid pioneer status" }
        val monthsJson = json.optJSONArray("reports") ?: throw IllegalArgumentException("Missing report months")
        require(monthsJson.length() in 1..2) { "Invalid report months" }
        return SelfReportPerson(
            participantId = participantId,
            displayName = json.requiredBoundedText(
                key = "displayName",
                label = "report publisher name",
                maxCodePoints = MAX_PARTICIPANT_DISPLAY_NAME_CHARS,
            ),
            isSelf = isSelf,
            pioneerStatus = pioneerStatus,
            isContinuousAuxiliary = continuous,
            months = monthsJson.mapObjects(::selfReportMonth),
            // Present only when true.
            reportsCredit = json.opt("reportsCredit") == true,
        )
    }

    /** A report's credit hours: null for none, and from a plugin that does not know them. */
    private fun JSONObject.reportCreditHours(): String? = when (val value = opt("creditHours")) {
        null, JSONObject.NULL -> null
        is Number -> {
            val text = value.toString()
            require(text.length <= MAX_FIELD_SERVICE_HOURS_CHARS) { "Invalid report credit hours" }
            text.takeIf { value.toDouble() > 0 }
        }
        else -> throw IllegalArgumentException("Invalid report credit hours")
    }

    private fun selfReportMonth(json: JSONObject): SelfReportMonth {
        val month = json.strictInt("month")?.takeIf { it in 1..12 }
            ?: throw IllegalArgumentException("Invalid report month")
        val year = json.strictInt("year")?.takeIf { it in 2000..2200 }
            ?: throw IllegalArgumentException("Invalid report year")
        val report = when (val value = json.opt("report")) {
            null -> null
            JSONObject.NULL -> null
            is JSONObject -> selfReport(value)
            else -> throw IllegalArgumentException("Invalid report")
        }
        // WordPress decides when a month is asked for. Plugins before 0.1.185
        // sent neither key and asked for every month they listed.
        val due = when (val value = json.opt("due")) {
            null -> true
            is Boolean -> value
            else -> throw IllegalArgumentException("Invalid report due flag")
        }
        val dueFrom = when {
            !json.has("dueFrom") -> YearMonth.of(year, month).plusMonths(1).atDay(1)
            json.isNull("dueFrom") -> null
            else -> validatedDate(
                json.opt("dueFrom") as? String ?: throw IllegalArgumentException("Invalid report due date"),
                "report due",
            )
        }
        require(!due || dueFrom != null) { "A due report month needs its due date" }
        return SelfReportMonth(
            month = month,
            year = year,
            report = report,
            due = due,
            dueFrom = dueFrom,
            // Extra from plugin 0.1.240, present only when true.
            auxiliaryApproved = json.opt("auxiliaryApproved") == true,
        )
    }

    private fun selfReport(json: JSONObject): SelfReport {
        val shared = json.opt("sharedInMinistry")
        val auxiliary = json.opt("auxiliaryPioneer")
        val locked = json.opt("locked")
        require(shared is Boolean && auxiliary is Boolean && locked is Boolean) { "Invalid report flags" }
        val sentBy = json.requiredString("sentBy", "report sender")
        require(sentBy in SELF_REPORT_SENDERS) { "Invalid report sender" }
        val hours = when (val value = json.opt("hours")) {
            null -> null
            JSONObject.NULL -> null
            is Number -> value.toString().also {
                require(it.length <= MAX_FIELD_SERVICE_HOURS_CHARS) { "Invalid report hours" }
            }
            else -> throw IllegalArgumentException("Invalid report hours")
        }
        val remarks = when (val value = json.opt("remarks")) {
            null -> null
            JSONObject.NULL -> null
            is String -> value.trim().takeIf(String::isNotEmpty)?.also {
                require(it.length <= MAX_FIELD_SERVICE_REMARKS_CHARS) { "Report remarks are too long" }
            }
            else -> throw IllegalArgumentException("Invalid report remarks")
        }
        return SelfReport(
            sharedInMinistry = shared,
            bibleStudies = json.strictInt("bibleStudies")?.takeIf { it in 0..999 }
                ?: throw IllegalArgumentException("Invalid Bible study count"),
            auxiliaryPioneer = auxiliary,
            hours = hours,
            remarks = remarks,
            sentBy = sentBy,
            locked = locked,
            creditHours = json.reportCreditHours(),
        )
    }

    /**
     * GET /pioneer-hours (plugin 0.1.240; an auxiliary pioneer's months from 0.1.269): one
     * service year of the phone's own publisher's hours, or null when WordPress says he has no
     * log (it then sends nothing else). A log in a "mode" this app does not know (a newer
     * plugin) is null too: Pioneer hours is then not offered, and nothing fails.
     */
    fun pioneerHours(raw: String): PioneerHoursYear? {
        val json = strictObject(raw)
        require(json.strictInt("contractVersion") == PIONEER_HOURS_CONTRACT_VERSION) { "Unsupported pioneer hours contract" }
        val eligible = json.opt("eligible")
        require(eligible is Boolean) { "Invalid pioneer hours answer" }
        if (!eligible) return null
        // A regular pioneer's answer carries no mode at all.
        val mode = when (val rawMode = json.opt("mode")) {
            null, JSONObject.NULL, PIONEER_HOURS_MODE_REGULAR -> PIONEER_HOURS_MODE_REGULAR
            PIONEER_HOURS_MODE_AUXILIARY -> PIONEER_HOURS_MODE_AUXILIARY
            PIONEER_HOURS_MODE_TOTALS -> PIONEER_HOURS_MODE_TOTALS
            else -> return null
        }
        val serviceYear = json.pioneerServiceYear()
        val yearsJson = json.optJSONArray("serviceYears") ?: throw IllegalArgumentException("Missing service years")
        require(yearsJson.length() in 1..2) { "Invalid service years" }
        val serviceYears = List(yearsJson.length()) { index ->
            (yearsJson.opt(index) as? Int)?.takeIf { it in 2001..2200 } ?: throw IllegalArgumentException("Invalid service year")
        }
        require(serviceYears.distinct().size == serviceYears.size && serviceYear in serviceYears) { "Invalid service years" }
        val monthsJson = json.optJSONArray("months") ?: throw IllegalArgumentException("Missing pioneer months")
        require(monthsJson.length() == PIONEER_HOURS_MONTHS) { "Invalid pioneer months" }
        val months = monthsJson.mapObjects(::pioneerHoursMonth)
        // September of the year before to August: the table's rows are in this order.
        val september = YearMonth.of(serviceYear - 1, 9)
        months.forEachIndexed { index, month ->
            require(YearMonth.of(month.year, month.month) == september.plusMonths(index.toLong())) { "Invalid pioneer months" }
        }
        val yearGoalHours = when (val rawGoal = json.opt("yearGoalHours")) {
            null, JSONObject.NULL -> if (mode != PIONEER_HOURS_MODE_REGULAR) null else throw IllegalArgumentException("Invalid year goal")
            is Int -> rawGoal.takeIf { it in 1..MAX_PIONEER_GOAL_HOURS } ?: throw IllegalArgumentException("Invalid year goal")
            else -> throw IllegalArgumentException("Invalid year goal")
        }
        // Left out by a regular pioneer's answer (credit counts) and never trusted to switch
        // credit on for an auxiliary pioneer, whose months hold time in the ministry only.
        val allowCredit = when (val rawAllow = json.opt("allowCredit")) {
            null, JSONObject.NULL -> mode != PIONEER_HOURS_MODE_AUXILIARY
            is Boolean -> rawAllow && mode != PIONEER_HOURS_MODE_AUXILIARY
            else -> throw IllegalArgumentException("Invalid pioneer credit flag")
        }
        val monthGoalOptions = json.optJSONArray("monthGoalOptions")?.let { array ->
            (0 until array.length()).mapNotNull { index ->
                (array.opt(index) as? Int)?.takeIf { it in 1..MAX_PIONEER_GOAL_HOURS }
            }.distinct()
        }.orEmpty()
        return PioneerHoursYear(
            serviceYear = serviceYear,
            serviceYears = serviceYears,
            yearGoalHours = yearGoalHours.takeIf { mode != PIONEER_HOURS_MODE_TOTALS },
            monthGoalHours = if (mode == PIONEER_HOURS_MODE_TOTALS) {
                0
            } else {
                json.strictInt("monthGoalHours")?.takeIf { it in 1..MAX_PIONEER_GOAL_HOURS }
                    ?: throw IllegalArgumentException("Invalid month goal")
            },
            today = validatedDate(json.requiredString("today", "pioneer hours date"), "pioneer hours"),
            months = months,
            totalMinutes = json.pioneerTotalMinutes("totalMinutes"),
            totalCreditMinutes = json.pioneerTotalMinutes("totalCreditMinutes"),
            creditKinds = pioneerCreditKinds(json.opt("creditKinds")),
            // Read tolerantly: without a usable limit the app checks nothing, and WordPress decides.
            monthCreditLimitHours = json.strictInt("monthCreditLimitHours")?.takeIf { it in 1..MAX_PIONEER_GOAL_HOURS },
            mode = mode,
            allowCredit = allowCredit,
            monthGoalOptions = monthGoalOptions,
        )
    }

    /**
     * The assignments WordPress offers for credit hours, in its order and words. Anything that
     * is not a kind with a label is left out, and an answer without a usable list (a plugin
     * that does not send one) gets the app's own copy: the screen never fails over this list.
     */
    private fun pioneerCreditKinds(value: Any?): List<PioneerCreditKind> {
        val list = value as? JSONArray ?: return DEFAULT_PIONEER_CREDIT_KINDS
        val kinds = (0 until minOf(list.length(), MAX_PIONEER_CREDIT_KINDS)).mapNotNull { index ->
            val item = list.opt(index) as? JSONObject ?: return@mapNotNull null
            val kind = (item.opt("kind") as? String)?.takeIf(PIONEER_CREDIT_KIND_PATTERN::matches) ?: return@mapNotNull null
            val label = (item.opt("label") as? String)?.filterNot(Character::isISOControl)?.trim()
                ?.takeIf { it.isNotEmpty() && it.codePointCount(0, it.length) <= MAX_PIONEER_CREDIT_KIND_LABEL_CODE_POINTS }
                ?: return@mapNotNull null
            PioneerCreditKind(kind, label)
        }.distinctBy(PioneerCreditKind::kind)
        return kinds.ifEmpty { DEFAULT_PIONEER_CREDIT_KINDS }
    }

    /**
     * PUT or DELETE /pioneer-hours/{date}, and PUT /pioneer-hours/goal/{YYYY-MM}: the changed
     * month and its service year's totals.
     */
    fun pioneerHoursChange(raw: String): PioneerHoursChange {
        val json = strictObject(raw)
        require(json.strictInt("contractVersion") == PIONEER_HOURS_CONTRACT_VERSION) { "Unsupported pioneer hours contract" }
        val serviceYear = json.pioneerServiceYear()
        val month = pioneerHoursMonth(json.optJSONObject("month") ?: throw IllegalArgumentException("Missing pioneer month"))
        val period = YearMonth.of(month.year, month.month)
        require(!period.isBefore(YearMonth.of(serviceYear - 1, 9)) && !period.isAfter(YearMonth.of(serviceYear, 8))) {
            "The pioneer month is outside its service year"
        }
        return PioneerHoursChange(
            serviceYear = serviceYear,
            today = validatedDate(json.requiredString("today", "pioneer hours date"), "pioneer hours"),
            month = month,
            totalMinutes = json.pioneerTotalMinutes("totalMinutes"),
            totalCreditMinutes = json.pioneerTotalMinutes("totalCreditMinutes"),
        )
    }

    /** POST /pioneer-hours/carry-forward: the carried minutes, target 1st of month, and changed month. */
    fun pioneerHoursCarryForward(raw: String): PioneerHoursCarryForward {
        val json = strictObject(raw)
        val change = pioneerHoursChange(raw)
        val carriedMinutes = json.strictInt("carriedMinutes")?.takeIf { it in 1..59 }
            ?: throw IllegalArgumentException("Invalid carried minutes")
        val targetDate = validatedDate(json.requiredString("targetDate", "carry-forward target date"), "pioneer hours")
        require(targetDate.dayOfMonth == 1 && targetDate.year == change.month.year && targetDate.monthValue == change.month.month) {
            "Carry-forward target date does not match the changed month"
        }
        return PioneerHoursCarryForward(
            carriedMinutes = carriedMinutes,
            targetDate = targetDate,
            change = change,
        )
    }

    private fun JSONObject.pioneerServiceYear(): Int =
        strictInt("serviceYear")?.takeIf { it in 2001..2200 } ?: throw IllegalArgumentException("Invalid service year")

    /** A year's or a month's total: at most every minute of every day in it, twice over. */
    private fun JSONObject.pioneerTotalMinutes(key: String): Int =
        strictInt(key)?.takeIf { it in 0..366 * MAX_PIONEER_DAY_MINUTES }
            ?: throw IllegalArgumentException("Invalid pioneer hours total")

    private fun pioneerHoursMonth(json: JSONObject): PioneerHoursMonth {
        val year = json.strictInt("year")?.takeIf { it in 2000..2200 } ?: throw IllegalArgumentException("Invalid pioneer year")
        val month = json.strictInt("month")?.takeIf { it in 1..12 } ?: throw IllegalArgumentException("Invalid pioneer month")
        val entriesJson = json.optJSONArray("entries") ?: throw IllegalArgumentException("Missing pioneer entries")
        require(entriesJson.length() <= YearMonth.of(year, month).lengthOfMonth()) { "Too many pioneer entries" }
        val entries = entriesJson.mapObjects { entry ->
            val date = validatedDate(entry.requiredString("date", "pioneer day"), "pioneer day")
            require(date.year == year && date.monthValue == month) { "A pioneer day is outside its month" }
            val note = entry.opt("note").let { value ->
                when (value) {
                    null, JSONObject.NULL -> ""
                    is String -> value.filterNot(Character::isISOControl).trim()
                    else -> throw IllegalArgumentException("Invalid pioneer note")
                }
            }
            require(note.codePointCount(0, note.length) <= MAX_PIONEER_HOURS_NOTE_CODE_POINTS) { "The pioneer note is too long" }
            val creditMinutes = entry.pioneerDayMinutes("creditMinutes")
            PioneerHoursEntry(
                date = date,
                minutes = entry.pioneerDayMinutes("minutes"),
                creditMinutes = creditMinutes,
                note = note,
                creditKind = pioneerCreditKind(entry.opt("creditKind"), creditMinutes),
            )
        }
        require(entries.map(PioneerHoursEntry::date).distinct().size == entries.size) { "Duplicate pioneer day" }
        val approved = when (val rawApproved = json.opt("approved")) {
            null, JSONObject.NULL -> true
            is Boolean -> rawApproved
            else -> throw IllegalArgumentException("Invalid pioneer month approval flag")
        }
        val goalHours = when (val rawGoal = json.opt("goalHours")) {
            null, JSONObject.NULL -> null
            is Int -> rawGoal.takeIf { it in 1..MAX_PIONEER_GOAL_HOURS } ?: throw IllegalArgumentException("Invalid pioneer month goal")
            else -> throw IllegalArgumentException("Invalid pioneer month goal")
        }
        return PioneerHoursMonth(
            year = year,
            month = month,
            minutes = json.pioneerTotalMinutes("minutes"),
            creditMinutes = json.pioneerTotalMinutes("creditMinutes"),
            entries = entries.sortedBy(PioneerHoursEntry::date),
            approved = approved,
            goalHours = goalHours,
            // Only ever true, and only on a month that is not approved; anything else reads as "no".
            readOnly = !approved && json.opt("readOnly") == true,
        )
    }

    /**
     * The assignment a day's credit time was for. Read tolerantly, so the day always shows: none
     * without credit time, none when WordPress sent none (the form then asks for it), and
     * "other" for a value that is not a kind at all.
     */
    private fun pioneerCreditKind(value: Any?, creditMinutes: Int): String? = when {
        creditMinutes <= 0 -> null
        value == null || value == JSONObject.NULL -> null
        value is String && PIONEER_CREDIT_KIND_PATTERN.matches(value) -> value
        else -> PIONEER_OTHER_CREDIT_KIND
    }

    private fun JSONObject.pioneerDayMinutes(key: String): Int =
        strictInt(key)?.takeIf { it in 0..MAX_PIONEER_DAY_MINUTES } ?: throw IllegalArgumentException("Invalid pioneer minutes")

    /**
     * GET /auxiliary-pioneer, and what sending or withdrawing an application answers (plugin
     * 0.1.240): whether the phone's publisher may apply, for which months, and his applications.
     * An application with a status this app doesn't know (a newer plugin) is left out.
     */
    fun auxiliaryPioneerForm(raw: String): AuxiliaryPioneerForm {
        val json = strictObject(raw)
        require(json.strictInt("contractVersion") == AUXILIARY_PIONEER_CONTRACT_VERSION) { "Unsupported auxiliary pioneer contract" }
        val eligible = json.opt("eligible")
        require(eligible is Boolean) { "Invalid auxiliary pioneer answer" }
        val reason = if (eligible) null else (json.opt("reason") as? String)?.takeIf(AUXILIARY_PIONEER_REASON_PATTERN::matches)
        val monthsJson = json.optJSONArray("openMonths") ?: throw IllegalArgumentException("Missing open months")
        require(monthsJson.length() <= MAX_AUXILIARY_PIONEER_OPEN_MONTHS) { "Too many open months" }
        val openMonths = monthsJson.mapObjects { month ->
            AuxiliaryPioneerMonth(year = month.auxiliaryYear(), month = month.auxiliaryMonth())
        }
        require(openMonths.distinct().size == openMonths.size) { "Duplicate open month" }
        val applicationsJson = json.optJSONArray("applications") ?: throw IllegalArgumentException("Missing applications")
        require(applicationsJson.length() <= MAX_AUXILIARY_PIONEER_OWN_APPLICATIONS) { "Too many applications" }
        val applications = List(applicationsJson.length()) { index ->
            applicationsJson.optJSONObject(index)?.let { runCatching { auxiliaryPioneerApplication(it) }.getOrNull() }
        }.filterNotNull()
        require(applications.map(AuxiliaryPioneerApplication::id).distinct().size == applications.size) { "Duplicate application" }
        return AuxiliaryPioneerForm(
            eligible = eligible,
            reason = reason,
            // Nobody who may not apply is offered a month, whatever the answer lists.
            openMonths = if (eligible) openMonths else emptyList(),
            applicantName = json.optionalBoundedText("applicantName", MAX_PARTICIPANT_DISPLAY_NAME_CHARS)
                ?.filterNot(Character::isISOControl)
                .orEmpty(),
            today = validatedDate(json.requiredString("today", "application date"), "application"),
            applications = applications,
        )
    }

    private fun JSONObject.auxiliaryYear(): Int =
        strictInt("year")?.takeIf { it in 2000..2200 } ?: throw IllegalArgumentException("Invalid application year")

    private fun JSONObject.auxiliaryMonth(): Int =
        strictInt("month")?.takeIf { it in 1..12 } ?: throw IllegalArgumentException("Invalid application month")

    private fun JSONObject.auxiliaryId(): String =
        requiredString("id", "application ID").also { require(NOTICE_ID_PATTERN.matches(it)) { "Invalid application ID" } }

    private fun JSONObject.auxiliaryContinuous(): Boolean =
        opt("continuous") as? Boolean ?: throw IllegalArgumentException("Invalid continuous flag")

    private fun JSONObject.auxiliaryResolvedAt(): String? =
        optionalString("resolvedAt", "answer time")?.let { validatedNoticeTime(it, "answer") }

    private fun auxiliaryPioneerApplication(json: JSONObject): AuxiliaryPioneerApplication {
        val status = json.requiredString("status", "application status")
        require(status in AUXILIARY_PIONEER_STATUSES) { "Invalid application status" }
        return AuxiliaryPioneerApplication(
            id = json.auxiliaryId(),
            year = json.auxiliaryYear(),
            month = json.auxiliaryMonth(),
            continuous = json.auxiliaryContinuous(),
            status = status,
            createdAt = validatedNoticeTime(json.requiredString("createdAt", "application time"), "application"),
            resolvedAt = json.auxiliaryResolvedAt(),
        )
    }

    /**
     * GET /auxiliary-pioneer/applications (plugin 0.1.240), for the Coordinator's, the
     * Secretary's or the Service Overseer's administrator phone: the applications waiting for
     * an answer and those answered lately.
     */
    fun auxiliaryPioneerApplications(raw: String): AuxiliaryPioneerApplications =
        auxiliaryPioneerApplications(strictObject(raw))

    private fun auxiliaryPioneerApplications(json: JSONObject): AuxiliaryPioneerApplications {
        require(json.strictInt("contractVersion") == AUXILIARY_PIONEER_CONTRACT_VERSION) { "Unsupported auxiliary pioneer contract" }
        val recentDays = json.strictInt("recentDays")
        require(recentDays != null && recentDays in 1..MAX_AUXILIARY_PIONEER_RECENT_DAYS) { "Invalid recent days" }
        val openJson = json.optJSONArray("open") ?: throw IllegalArgumentException("Missing open applications")
        val recentJson = json.optJSONArray("recent") ?: throw IllegalArgumentException("Missing answered applications")
        require(openJson.length() <= MAX_AUXILIARY_PIONEER_OPEN_APPLICATIONS) { "Too many open applications" }
        require(recentJson.length() <= MAX_AUXILIARY_PIONEER_RECENT_APPLICATIONS) { "Too many answered applications" }
        val open = openJson.mapObjects { auxiliaryPioneerRequest(it, answered = false) }
        // One answered in a way this app doesn't know (a newer plugin) is left out.
        val recent = List(recentJson.length()) { index ->
            recentJson.optJSONObject(index)?.let { runCatching { auxiliaryPioneerRequest(it, answered = true) }.getOrNull() }
        }.filterNotNull()
        require((open + recent).map(AuxiliaryPioneerRequest::id).distinct().size == open.size + recent.size) {
            "Duplicate application"
        }
        return AuxiliaryPioneerApplications(recentDays = recentDays, open = open, recent = recent)
    }

    /** POST /auxiliary-pioneer/applications/{id}/approve or /decline: the lists after the answer. */
    fun auxiliaryPioneerDecision(raw: String): AuxiliaryPioneerDecision {
        val json = strictObject(raw)
        return AuxiliaryPioneerDecision(
            applications = auxiliaryPioneerApplications(json),
            application = json.optJSONObject("application")?.let {
                runCatching { auxiliaryPioneerRequest(it, answered = true) }.getOrNull()
            },
            continuousSet = json.opt("continuousSet") as? Boolean,
            // One or the other: an answer that says both is read as what is on the record now.
            continuousPending = json.opt("continuousPending") == true && json.opt("continuousSet") !is Boolean,
        )
    }

    private fun auxiliaryPioneerRequest(json: JSONObject, answered: Boolean): AuxiliaryPioneerRequest {
        val participantId = json.requiredString("participantId", "applicant")
        require(TERRITORY_ID_PATTERN.matches(participantId)) { "Invalid applicant ID" }
        val status = if (answered) {
            json.requiredString("status", "application status").also {
                require(it == "approved" || it == "declined") { "Invalid application answer" }
            }
        } else {
            null
        }
        return AuxiliaryPioneerRequest(
            id = json.auxiliaryId(),
            participantId = participantId,
            displayName = json.optionalBoundedText("displayName", MAX_PARTICIPANT_DISPLAY_NAME_CHARS)
                ?.filterNot(Character::isISOControl)
                ?.takeIf(String::isNotBlank)
                ?: "Unnamed publisher",
            groupName = json.optionalBoundedText("groupName", MAX_TERRITORY_LABEL_CODE_POINTS)
                ?.filterNot(Character::isISOControl)
                .orEmpty(),
            year = json.auxiliaryYear(),
            month = json.auxiliaryMonth(),
            continuous = json.auxiliaryContinuous(),
            createdAt = validatedNoticeTime(json.requiredString("createdAt", "application time"), "application"),
            status = status,
            resolvedAt = if (answered) {
                validatedNoticeTime(json.requiredString("resolvedAt", "answer time"), "answer")
            } else {
                null
            },
            resolvedByName = if (answered) {
                json.optionalBoundedText("resolvedByName", MAX_ACCOUNT_DISPLAY_NAME_CHARS)
                    ?.filterNot(Character::isISOControl)
                    ?.takeIf(String::isNotBlank)
            } else {
                null
            },
            // Only on one still waiting, and only true counts.
            own = !answered && json.opt("own") == true,
        )
    }

    fun fieldServiceSaveResult(raw: String): FieldServiceSaveResult {
        val json = strictObject(raw)
        val saved = json.strictInt("saved")
            ?: throw IllegalArgumentException("Invalid field-service saved count")
        val cleared = json.strictInt("cleared")
            ?: throw IllegalArgumentException("Invalid field-service cleared count")
        require(saved in 0..MAX_FIELD_SERVICE_ROWS && cleared in 0..MAX_FIELD_SERVICE_ROWS) {
            "Invalid field-service batch result"
        }
        return FieldServiceSaveResult(saved = saved, cleared = cleared)
    }

    fun fieldServiceRemindResult(raw: String): FieldServiceRemindResult {
        val json = strictObject(raw)
        val sent = json.strictInt("sent")
            ?: throw IllegalArgumentException("Invalid field-service reminder sent count")
        val skipped = json.strictInt("skipped")
            ?: throw IllegalArgumentException("Invalid field-service reminder skipped count")
        val rateLimited = json.strictInt("rateLimited")
            ?: throw IllegalArgumentException("Invalid field-service reminder rateLimited count")
        require(
            sent in 0..MAX_FIELD_SERVICE_ROWS &&
                skipped in 0..MAX_FIELD_SERVICE_ROWS &&
                rateLimited in 0..MAX_FIELD_SERVICE_ROWS,
        ) {
            "Invalid field-service reminder result"
        }
        val statuses = mutableMapOf<String, String>()
        json.optJSONArray("results")?.let { results ->
            for (index in 0 until minOf(results.length(), MAX_FIELD_SERVICE_ROWS)) {
                val result = results.optJSONObject(index) ?: continue
                val participantId = result.opt("participantId") as? String ?: continue
                statuses[participantId] = result.opt("status") as? String ?: continue
            }
        }
        return FieldServiceRemindResult(sent = sent, skipped = skipped, rateLimited = rateLimited, statuses = statuses)
    }

    fun territoryRequests(raw: String): List<TerritoryRequest> = territoryRequests(strictObject(raw))

    private fun territoryRequests(json: JSONObject): List<TerritoryRequest> {
        val requestsJson = json.optJSONArray("requests")
            ?: throw IllegalArgumentException("Missing territory requests")
        require(requestsJson.length() <= MAX_TERRITORY_REQUESTS) {
            "The territory request list is too large"
        }
        val requests = requestsJson.mapObjects(::territoryRequest)
        require(requests.map(TerritoryRequest::id).distinct().size == requests.size) {
            "Duplicate territory request ID"
        }
        return requests
    }

    fun createdTerritoryRequest(raw: String): TerritoryRequest {
        val json = strictObject(raw)
        return territoryRequest(
            json.optJSONObject("request")
                ?: throw IllegalArgumentException("Missing created territory request"),
        )
    }

    fun completedTerritoryAssignment(raw: String): CompletedTerritoryAssignment {
        val json = strictObject(raw)
        val assignment = json.optJSONObject("assignment")
            ?: throw IllegalArgumentException("Missing completed territory assignment")
        return CompletedTerritoryAssignment(
            id = assignment.getString("id"),
            territoryId = validateTerritoryId(
                assignment.requiredString("territoryId", "territory ID"),
                "territory ID",
            ),
            dateCompleted = assignment.requiredString("dateCompleted", "completion date").let {
                validatedDate(it, "territory completion").toString()
            },
        )
    }

    /** The request a territory servant declined: `{request}`, now declined. */
    fun declinedTerritoryRequest(raw: String): TerritoryRequest {
        val json = strictObject(raw)
        val request = territoryRequest(
            json.optJSONObject("request") ?: throw IllegalArgumentException("Missing declined territory request"),
        )
        require(request.status == "declined") { "The territory request was not declined" }
        return request
    }

    fun approvedTerritoryAssignment(raw: String): ApprovedTerritoryAssignment {
        val json = strictObject(raw)
        val assignment = json.optJSONObject("assignment")
            ?: throw IllegalArgumentException("Missing approved territory assignment")
        return ApprovedTerritoryAssignment(
            id = assignment.getString("id"),
            territoryId = validateTerritoryId(
                assignment.requiredString("territoryId", "territory ID"),
                "territory ID",
            ),
        )
    }

    fun directory(raw: String): Directory {
        val json = strictObject(raw)
        val entriesJson = json.optJSONArray("participants")
            ?: throw IllegalArgumentException("Missing participant directory")
        require(entriesJson.length() <= MAX_DIRECTORY_ENTRIES) {
            "The participant directory is too large"
        }
        val entries = entriesJson.mapObjects(::directoryEntry)
        require(entries.map(DirectoryEntry::id).distinct().size == entries.size) {
            "Duplicate directory entry ID"
        }
        return Directory(
            groups = directoryGroups(json),
            entries = entries,
        )
    }

    fun emergencyOverview(raw: String): EmergencyOverview {
        val json = strictObject(raw)
        val familiesJson = json.optJSONArray("families")
            ?: throw IllegalArgumentException("Missing emergency families")
        require(familiesJson.length() <= MAX_EMERGENCY_FAMILIES) {
            "The emergency family list is too large"
        }
        val families = familiesJson.mapObjects(::emergencyFamily)
        require(families.map(EmergencyFamily::id).distinct().size == families.size) {
            "Duplicate emergency family ID"
        }
        return EmergencyOverview(
            groups = directoryGroups(json),
            families = families,
            canManageEmergency = json.opt("canManageEmergency") as? Boolean ?: false,
        )
    }

    fun families(raw: String): FamilyList {
        val json = strictObject(raw)
        val familiesJson = json.optJSONArray("families")
            ?: throw IllegalArgumentException("Missing families")
        require(familiesJson.length() <= MAX_EMERGENCY_FAMILIES) { "The family list is too large" }
        val families = familiesJson.mapObjects(::familyEntry)
        require(families.map(Family::id).distinct().size == families.size) { "Duplicate family ID" }
        return FamilyList(groups = directoryGroups(json), families = families)
    }

    fun family(raw: String): Family = familyEntry(strictObject(raw))

    private fun familyEntry(json: JSONObject): Family {
        val groupId = json.strictInt("groupId")?.takeIf { it > 0 }
            ?: throw IllegalArgumentException("Invalid family group ID")
        val membersJson = json.optJSONArray("members")
            ?: throw IllegalArgumentException("Missing family members")
        require(membersJson.length() <= MAX_DIRECTORY_ENTRIES) { "The family has too many members" }
        return Family(
            id = validateEmergencyFamilyId(json.requiredString("id", "family ID")),
            groupId = groupId,
            groupLabel = json.optionalBoundedText("groupLabel", MAX_TERRITORY_LABEL_CODE_POINTS) ?: "Group $groupId",
            name = json.requiredBoundedText("name", "family name", MAX_STORED_NAME_CODE_POINTS),
            members = membersJson.mapObjects(::familyMember),
            notes = json.optionalBoundedText("notes", MAX_EMERGENCY_FAMILY_NOTES_CHARS),
            updatedAt = json.nonBlankString("updatedAt"),
            checksVersion = json.opt("checksVersion") as? Boolean ?: false,
        )
    }

    private fun familyMember(json: JSONObject) = FamilyMember(
        id = validateEmergencyFamilyId(json.requiredString("id", "member ID")),
        participantId = validateEmergencyFamilyId(json.requiredString("participantId", "participant ID")),
        firstName = json.nonBlankString("firstName").orEmpty(),
        lastName = json.nonBlankString("lastName").orEmpty(),
        relationship = json.nonBlankString("relationship"),
        isPrimaryContact = json.opt("isPrimaryContact") as? Boolean
            ?: throw IllegalArgumentException("Invalid primary contact state"),
        canReportForFamily = json.opt("canReportForFamily") as? Boolean
            ?: throw IllegalArgumentException("Invalid family report state"),
        current = json.opt("current") as? Boolean
            ?: throw IllegalArgumentException("Invalid member state"),
    )

    private fun directoryGroups(json: JSONObject): List<TerritoryGroup> {
        val groupsJson = json.optJSONArray("groups") ?: return emptyList()
        require(groupsJson.length() <= MAX_TERRITORY_GROUPS) {
            "The group list is too large"
        }
        return groupsJson.mapObjects(::territoryGroup)
    }

    private fun directoryEntry(json: JSONObject): DirectoryEntry {
        val id = json.requiredString("id", "directory entry ID")
        require(id.length in 1..64 && TERRITORY_ID_PATTERN.matches(id)) {
            "Invalid directory entry ID"
        }
        val groupId = json.strictInt("groupId")?.takeIf { it > 0 }
            ?: throw IllegalArgumentException("Invalid directory entry group ID")
        val firstName = json.nonBlankString("firstName").orEmpty()
        val lastName = json.nonBlankString("lastName").orEmpty()
        val displayName = listOf(firstName, lastName)
            .joinToString(" ").trim().ifEmpty { "Unnamed publisher" }
        // A server may still send gender for older apps' edits; this app neither keeps nor sends it.
        return DirectoryEntry(
            id = id,
            groupId = groupId,
            displayName = displayName,
            firstName = firstName,
            lastName = lastName,
        )
    }

    fun savedParticipant(raw: String): SavedParticipant {
        val json = strictObject(raw)
        val participant = json.optJSONObject("participant")
            ?: throw IllegalArgumentException("Missing saved participant")
        val id = participant.requiredString("id", "participant ID")
        require(id.length in 1..64 && TERRITORY_ID_PATTERN.matches(id)) {
            "Invalid participant ID"
        }
        val groupId = participant.strictInt("groupId")?.takeIf { it > 0 }
            ?: throw IllegalArgumentException("Invalid participant group ID")
        // First and last names are each up to 100 characters on the server.
        val displayName = participant.nonBlankString("displayName")?.takeIf {
            it.length <= MAX_PARTICIPANT_DISPLAY_NAME_CHARS
        } ?: throw IllegalArgumentException("Invalid participant display name")
        return SavedParticipant(id = id, groupId = groupId, displayName = displayName)
    }

    /**
     * The phone's own household record. The record and its version are kept only when
     * the phone may change it (canEdit): anyone else learns just whether one exists.
     */
    fun selfEmergencyInfo(raw: String): SelfEmergencyInfo {
        val json = strictObject(raw)
        val hasFamily = json.opt("hasFamily") as? Boolean
        val canEdit = json.opt("canEdit") as? Boolean
        if (hasFamily == null || canEdit == null) throw SelfEmergencyInfoOutdatedException()
        require(hasFamily || !canEdit) { "Invalid self emergency info" }
        val familyId = json.optionalBoundedText("familyId", 64)
        val familyName = json.optionalBoundedText("familyName", MAX_STORED_NAME_CODE_POINTS)
        val hasRecord = json.opt("hasRecord") as? Boolean ?: false
        val payload = json.optJSONObject("payload")
            ?.takeIf { canEdit }
            ?.let(::parsePublisherEmergencyPayload)
        val updatedAt = json.optionalBoundedText("updatedAt", 64)?.takeIf { canEdit }
        return SelfEmergencyInfo(
            familyId = familyId.takeIf { hasFamily },
            familyName = familyName.takeIf { hasFamily },
            hasFamily = hasFamily,
            canEdit = canEdit,
            hasRecord = hasFamily && hasRecord,
            payload = payload,
            updatedAt = updatedAt,
        )
    }

    /** POST /self-emergency-info/confirm: the record's new version, which the next save sends back. */
    fun selfEmergencyConfirmed(raw: String): String {
        val json = strictObject(raw)
        require(json.opt("confirmed") == true) { "WordPress did not confirm the emergency info" }
        return json.optionalBoundedText("updatedAt", 64)
            ?: throw IllegalArgumentException("Missing emergency info version")
    }

    private fun parsePublisherEmergencyPayload(json: JSONObject): PublisherEmergencyPayload {
        fun text(key: String, max: Int = 2000, allowNewlines: Boolean = false): String? =
            json.optionalBoundedText(key, max)?.also { value ->
                require(
                    value.none { ch ->
                        Character.isISOControl(ch.code) && !(allowNewlines && (ch == '\n' || ch == '\r'))
                    },
                ) { "Invalid emergency $key" }
            }
        val currentAddrObj = json.optJSONObject("currentAddress")
        val emergencyAddrObj = json.optJSONObject("emergencyAddress")
        return PublisherEmergencyPayload(
            contactName = text("contactName", 120),
            contactPhone = text("contactPhone", 60),
            contactEmail = text("contactEmail", 254),
            currentAddress = currentAddrObj?.let(::parseEmergencyAddress),
            emergencyContactName = text("emergencyContactName", 120),
            emergencyContactRelationship = text("emergencyContactRelationship", 80),
            emergencyContactPhone = text("emergencyContactPhone", 60),
            emergencyContactEmail = text("emergencyContactEmail", 254),
            emergencyAddress = emergencyAddrObj?.let(::parseEmergencyAddress),
            additionalNotes = text("additionalNotes", 2000, allowNewlines = true),
        )
    }

    private fun parseEmergencyAddress(json: JSONObject): EmergencyAddress {
        fun text(key: String, max: Int = 160): String? = json.optionalBoundedText(key, max)
        val lat = json.opt("latitude") as? Number
        val lng = json.opt("longitude") as? Number
        return EmergencyAddress(
            line1 = text("line1", 160),
            line2 = text("line2", 160),
            unit = text("unit", 80),
            suburb = text("suburb", 80),
            city = text("city", 80),
            province = text("province", 80),
            postalCode = text("postalCode", 20),
            country = text("country", 80),
            latitude = lat?.toDouble(),
            longitude = lng?.toDouble(),
        )
    }

    private fun encodeEmergencyPayloadObject(payload: PublisherEmergencyPayload): JSONObject {
        fun text(value: String?): Any = value ?: JSONObject.NULL
        fun encodeAddress(addr: EmergencyAddress?): JSONObject {
            val address = addr ?: EmergencyAddress()
            return JSONObject().apply {
                put("line1", text(address.line1))
                put("line2", text(address.line2))
                put("unit", text(address.unit))
                put("suburb", text(address.suburb))
                put("city", text(address.city))
                put("province", text(address.province))
                put("postalCode", text(address.postalCode))
                put("country", text(address.country))
                put("latitude", address.latitude ?: JSONObject.NULL)
                put("longitude", address.longitude ?: JSONObject.NULL)
            }
        }
        return JSONObject().apply {
            put("contactName", text(payload.contactName))
            put("contactPhone", text(payload.contactPhone))
            put("contactEmail", text(payload.contactEmail))
            put("currentAddress", encodeAddress(payload.currentAddress))
            put("emergencyContactName", text(payload.emergencyContactName))
            put("emergencyContactRelationship", text(payload.emergencyContactRelationship))
            put("emergencyContactPhone", text(payload.emergencyContactPhone))
            put("emergencyContactEmail", text(payload.emergencyContactEmail))
            put("emergencyAddress", encodeAddress(payload.emergencyAddress))
            put("additionalNotes", text(payload.additionalNotes))
        }
    }

    /**
     * PUT /self-emergency-info: the record's fields plus [expectedUpdatedAt], the version
     * the GET returned (null when there was no record), so a newer change is never
     * overwritten unseen (409 stale_row). Both addresses are always sent as objects.
     */
    fun encodeSelfEmergencySave(payload: PublisherEmergencyPayload, expectedUpdatedAt: String?): String {
        return encodeEmergencyPayloadObject(payload).apply {
            put("expectedUpdatedAt", expectedUpdatedAt ?: JSONObject.NULL)
        }.toString()
    }

    fun emergencyParticipants(raw: String): List<EmergencyParticipantOption> {
        val json = strictObject(raw)
        val arr = json.optJSONArray("participants")
            ?: throw IllegalArgumentException("Missing emergency participants")
        require(arr.length() <= MAX_DIRECTORY_ENTRIES) { "Too many emergency participants" }
        return arr.mapObjects { obj ->
            val id = validateEmergencyFamilyId(obj.requiredString("id", "participant ID"))
            val groupId = obj.strictInt("groupId")?.takeIf { it > 0 }
                ?: throw IllegalArgumentException("Invalid participant group ID")
            EmergencyParticipantOption(
                id = id,
                groupId = groupId,
                firstName = obj.nonBlankString("firstName").orEmpty(),
                lastName = obj.nonBlankString("lastName").orEmpty(),
                active = obj.opt("active") as? Boolean ?: true,
            )
        }
    }

    fun emergencyFamilyDetail(raw: String): EmergencyFamilyDetail {
        val json = strictObject(raw)
        val id = validateEmergencyFamilyId(json.requiredString("id", "emergency family ID"))
        val groupId = json.strictInt("groupId")?.takeIf { it > 0 }
            ?: throw IllegalArgumentException("Invalid emergency family group ID")
        val name = json.requiredBoundedText("name", "emergency family name", MAX_STORED_NAME_CODE_POINTS)
        val membersArr = json.optJSONArray("members") ?: JSONArray()
        val members = membersArr.mapObjects { m ->
            EmergencyFamilyMember(
                id = validateEmergencyFamilyId(m.requiredString("id", "member ID")),
                participantId = validateEmergencyFamilyId(m.requiredString("participantId", "participant ID")),
                firstName = m.nonBlankString("firstName").orEmpty(),
                lastName = m.nonBlankString("lastName").orEmpty(),
                relationship = m.nonBlankString("relationship") ?: "member",
                isPrimaryContact = m.opt("isPrimaryContact") as? Boolean ?: false,
                canReportForFamily = m.opt("canReportForFamily") as? Boolean ?: false,
            )
        }
        val recordObj = json.optJSONObject("record")
        val record = recordObj?.let { r ->
            EmergencyRecordSummary(
                id = validateEmergencyFamilyId(r.requiredString("id", "record ID")),
                source = r.nonBlankString("source") ?: "record",
                consentVersion = r.nonBlankString("consentVersion"),
                consentHash = r.nonBlankString("consentHash"),
                consentedAt = r.nonBlankString("consentedAt"),
                submittedAt = r.nonBlankString("submittedAt"),
                createdAt = r.nonBlankString("createdAt"),
                updatedAt = r.nonBlankString("updatedAt"),
            )
        }
        val invitesArr = json.optJSONArray("invites") ?: JSONArray()
        val invites = invitesArr.mapObjects { inv ->
            EmergencyInviteSummary(
                id = validateEmergencyFamilyId(inv.requiredString("id", "invite ID")),
                label = inv.nonBlankString("label"),
                expiresAt = inv.nonBlankString("expiresAt"),
                disabled = inv.opt("disabled") as? Boolean ?: false,
                maxUses = inv.strictInt("maxUses") ?: 1,
                useCount = inv.strictInt("useCount") ?: 0,
                lastUsedAt = inv.nonBlankString("lastUsedAt"),
                createdAt = inv.nonBlankString("createdAt"),
            )
        }
        return EmergencyFamilyDetail(
            id = id,
            groupId = groupId,
            name = name,
            notes = json.optionalBoundedText("notes", MAX_EMERGENCY_FAMILY_NOTES_CHARS),
            createdAt = json.nonBlankString("createdAt"),
            updatedAt = json.nonBlankString("updatedAt"),
            members = members,
            record = record,
            invites = invites,
            checksVersion = json.opt("checksVersion") as? Boolean ?: false,
        )
    }

    fun emergencyRevealedRecord(raw: String): EmergencyRevealedRecord {
        val json = strictObject(raw)
        val payloadObj = json.optJSONObject("payload")
            ?: throw IllegalArgumentException("Missing emergency record payload")
        return EmergencyRevealedRecord(
            id = validateEmergencyFamilyId(json.requiredString("id", "record ID")),
            familyId = validateEmergencyFamilyId(json.requiredString("familyId", "family ID")),
            groupId = json.strictInt("groupId")?.takeIf { it > 0 }
                ?: throw IllegalArgumentException("Invalid record group ID"),
            source = json.nonBlankString("source") ?: "admin_manual",
            payload = parsePublisherEmergencyPayload(payloadObj),
            consentVersion = json.nonBlankString("consentVersion"),
            consentHash = json.nonBlankString("consentHash"),
            updatedAt = json.nonBlankString("updatedAt"),
        )
    }

    fun emergencyInviteCreated(raw: String): EmergencyInviteCreated {
        val json = strictObject(raw)
        return EmergencyInviteCreated(
            id = validateEmergencyFamilyId(json.requiredString("id", "invite ID")),
            token = json.requiredString("token", "invite token"),
            link = json.requiredString("link", "invite link"),
            expiresAt = json.nonBlankString("expiresAt"),
            maxUses = json.strictInt("maxUses") ?: 1,
        )
    }

    fun emergencyDeletionRequests(raw: String): List<EmergencyDeletionRequestSummary> {
        val json = strictObject(raw)
        val arr = json.optJSONArray("requests")
            ?: throw IllegalArgumentException("Missing deletion requests")
        require(arr.length() <= MAX_EMERGENCY_FAMILIES) { "Too many deletion requests" }
        return arr.mapObjects { obj ->
            EmergencyDeletionRequestSummary(
                id = validateEmergencyFamilyId(obj.requiredString("id", "request ID")),
                familyId = obj.optionalEmergencyFamilyId(),
                groupId = obj.strictInt("groupId")?.takeIf { it > 0 }
                    ?: throw IllegalArgumentException("Invalid deletion request group ID"),
                status = obj.nonBlankString("status") ?: "pending",
                requestedAt = obj.nonBlankString("requestedAt"),
                createdAt = obj.nonBlankString("createdAt"),
                resolvedAt = obj.nonBlankString("resolvedAt"),
            )
        }
    }

    fun emergencyDeletionRequestDetail(raw: String): EmergencyDeletionRequestDetail {
        val json = strictObject(raw)
        val payloadObj = json.optJSONObject("payload") ?: JSONObject()
        val payloadMap = linkedMapOf<String, String>()
        val keys = payloadObj.keys()
        while (keys.hasNext()) {
            val k = keys.next()
            val v = payloadObj.opt(k)
            if (v != null && v != JSONObject.NULL) {
                val text = v.toString().trim()
                if (text.isNotEmpty()) payloadMap[k] = text
            }
        }
        return EmergencyDeletionRequestDetail(
            id = validateEmergencyFamilyId(json.requiredString("id", "request ID")),
            familyId = json.optionalEmergencyFamilyId(),
            groupId = json.strictInt("groupId")?.takeIf { it > 0 }
                ?: throw IllegalArgumentException("Invalid deletion request group ID"),
            status = json.nonBlankString("status") ?: "pending",
            payload = payloadMap,
            requestedAt = json.nonBlankString("requestedAt"),
            createdAt = json.nonBlankString("createdAt"),
            resolvedAt = json.nonBlankString("resolvedAt"),
        )
    }

    fun encodeEmergencyFamilyWrite(input: EmergencyFamilyWriteRequest): String {
        val membersArr = JSONArray()
        for (m in input.members) {
            membersArr.put(
                JSONObject().apply {
                    put("participantId", m.participantId)
                    put("relationship", m.relationship)
                    put("isPrimaryContact", m.isPrimaryContact)
                    put("canReportForFamily", m.canReportForFamily)
                },
            )
        }
        return JSONObject().apply {
            put("groupId", input.groupId)
            put("name", input.name)
            put("notes", input.notes)
            put("members", membersArr)
            input.expectedUpdatedAt?.let { put("expectedUpdatedAt", it) }
        }.toString()
    }

    /** [version] is what the editor opened, so that a newer record is never replaced; null for a plugin that does not check it. */
    fun encodeEmergencyRecordWrite(payload: PublisherEmergencyPayload, version: EmergencyRecordVersion? = null): String =
        JSONObject().apply {
            put("payload", encodeEmergencyPayloadObject(payload))
            if (version != null) put("expectedUpdatedAt", version.updatedAt ?: JSONObject.NULL)
        }.toString()

    /** [expiresAt] is a YYYY-MM-DD date; left out, the server chooses the date. */
    fun encodeEmergencyInviteCreate(label: String, expiresAt: String?, maxUses: Int): String =
        JSONObject().apply {
            put("label", label)
            if (!expiresAt.isNullOrBlank()) put("expiresAt", expiresAt)
            put("maxUses", maxUses.coerceIn(1, MAX_EMERGENCY_INVITE_USES))
        }.toString()

    fun encodeEmergencyDeletionResolve(deleteRecord: Boolean): String =
        JSONObject().apply {
            put("deleteRecord", deleteRecord)
        }.toString()

    /** A deletion request's family: null when the request has none, a valid ID otherwise. */
    private fun JSONObject.optionalEmergencyFamilyId(): String? =
        if (!has("familyId") || isNull("familyId")) {
            null
        } else {
            validateEmergencyFamilyId(requiredString("familyId", "family ID"))
        }

    internal fun validateEmergencyFamilyId(value: String): String {
        require(value.length in 1..64 && TERRITORY_ID_PATTERN.matches(value)) { "Invalid emergency family ID" }
        return value
    }

    fun emergencyContacts(raw: String, expectedFamilyId: String): EmergencyContacts {
        val json = strictObject(raw)
        val familyId = json.requiredString("familyId", "emergency family ID")
        require(familyId == expectedFamilyId) { "The emergency contacts belong to another family" }
        return EmergencyContacts(
            familyId = familyId,
            familyName = json.requiredBoundedText(
                key = "familyName",
                label = "emergency family name",
                maxCodePoints = MAX_STORED_NAME_CODE_POINTS,
            ),
            household = emergencyContact(json, "household", withRelationship = false),
            emergency = emergencyContact(json, "emergency", withRelationship = true),
        )
    }

    private fun emergencyContact(json: JSONObject, key: String, withRelationship: Boolean): EmergencyContact? {
        if (json.isNull(key)) return null
        val contact = json.optJSONObject(key) ?: throw IllegalArgumentException("Invalid emergency contact")
        fun text(field: String, max: Int): String? = contact.optionalBoundedText(field, max)?.also { value ->
            require(value.none { Character.isISOControl(it.code) }) { "Invalid emergency contact $field" }
        }
        val name = text("name", MAX_EMERGENCY_CONTACT_NAME_CODE_POINTS)
        val phone = text("phone", MAX_EMERGENCY_CONTACT_PHONE_CODE_POINTS)
        require(name != null || phone != null) { "Empty emergency contact" }
        return EmergencyContact(
            name = name,
            phone = phone,
            relationship = if (withRelationship) text("relationship", MAX_EMERGENCY_CONTACT_RELATIONSHIP_CODE_POINTS) else null,
        )
    }

    private fun emergencyFamily(json: JSONObject): EmergencyFamily {
        val id = json.requiredString("id", "emergency family ID")
        require(id.length in 1..64 && TERRITORY_ID_PATTERN.matches(id)) {
            "Invalid emergency family ID"
        }
        val groupId = json.strictInt("groupId")?.takeIf { it > 0 }
            ?: throw IllegalArgumentException("Invalid emergency family group ID")
        val name = json.requiredBoundedText(
            key = "name",
            label = "emergency family name",
            maxCodePoints = MAX_STORED_NAME_CODE_POINTS,
        )
        val memberCount = json.strictInt("memberCount")?.takeIf { it in 0..10_000 }
            ?: throw IllegalArgumentException("Invalid emergency family member count")
        return EmergencyFamily(
            id = id,
            groupId = groupId,
            name = name,
            memberCount = memberCount,
            hasRecord = json.opt("hasRecord") as? Boolean
                ?: throw IllegalArgumentException("Invalid emergency record state"),
            hasActiveInvite = json.opt("hasActiveInvite") as? Boolean
                ?: throw IllegalArgumentException("Invalid emergency invite state"),
        )
    }

    private fun fieldServiceReport(
        report: JSONObject,
        month: Int,
        year: Int,
    ): FieldServiceReport {
        val participantId = report.requiredString("participantId", "report participant")
        require(participantId.length in 1..64 && TERRITORY_ID_PATTERN.matches(participantId)) {
            "Invalid report participant ID"
        }
        val groupId = report.strictInt("groupId")?.takeIf { it > 0 }
            ?: throw IllegalArgumentException("Invalid report group ID")
        val participant = report.optJSONObject("participant")
            ?: throw IllegalArgumentException("Missing report participant name")
        val displayName = listOf(
            participant.nonBlankString("firstName").orEmpty(),
            participant.nonBlankString("lastName").orEmpty(),
        ).joinToString(" ").trim().ifEmpty { "Unnamed publisher" }
        val reportMonth = report.strictInt("month")?.takeIf { it in 1..12 }
            ?: throw IllegalArgumentException("Invalid report month")
        val reportYear = report.strictInt("year")?.takeIf { it in 2000..2200 }
            ?: throw IllegalArgumentException("Invalid report year")
        require(reportMonth == month && reportYear == year) {
            "A field-service report is outside the requested month"
        }
        val bibleStudies = report.strictInt("bibleStudies")?.takeIf { it in 0..999 }
            ?: throw IllegalArgumentException("Invalid Bible study count")
        val hours = when (val value = report.opt("hours")) {
            null -> null
            JSONObject.NULL -> null
            is Number -> value.toString().also {
                require(it.length <= MAX_FIELD_SERVICE_HOURS_CHARS) { "Invalid report hours" }
            }
            else -> throw IllegalArgumentException("Invalid report hours")
        }
        val remarks = when (val value = report.opt("remarks")) {
            null -> null
            JSONObject.NULL -> null
            is String -> value.trim().takeIf(String::isNotEmpty)?.also {
                require(it.length <= MAX_FIELD_SERVICE_REMARKS_CHARS) { "Report remarks are too long" }
            }
            else -> throw IllegalArgumentException("Invalid report remarks")
        }
        val participantActive = when (val value = report.opt("participantActive")) {
            null, JSONObject.NULL -> true
            is Boolean -> value
            else -> throw IllegalArgumentException("Invalid participant active flag")
        }
        return FieldServiceReport(
            id = report.opt("id")?.let { value ->
                when (value) {
                    JSONObject.NULL -> null
                    is String -> value.takeIf(String::isNotEmpty)
                    else -> throw IllegalArgumentException("Invalid report ID")
                }
            },
            participantId = participantId,
            groupId = groupId,
            displayName = displayName,
            month = reportMonth,
            year = reportYear,
            ministry = report.opt("ministry") as? Boolean
                ?: throw IllegalArgumentException("Invalid ministry value"),
            bibleStudies = bibleStudies,
            hours = hours,
            pioneerAux = report.opt("pioneerAux") as? Boolean
                ?: throw IllegalArgumentException("Invalid auxiliary pioneer value"),
            remarks = remarks,
            // Only decides whether Hours is offered; an unknown value just keeps it.
            pioneerStatus = (report.opt("pioneerStatus") as? String)?.takeIf { it in SELF_REPORT_PIONEER_STATUSES },
            creditHours = report.reportCreditHours(),
            // An older plugin sends no creditHours key: then there is no box, and nothing is sent.
            reportsCredit = report.has("creditHours") &&
                ((report.opt("pioneerStatus") as? String) in CREDIT_PIONEER_STATUSES || report.reportCreditHours() != null),
            participantActive = participantActive,
            // Every row has it from plugin 0.1.226; an older plugin's rows may all be changed.
            canEdit = when (val value = report.opt("canEdit")) {
                null, JSONObject.NULL -> true
                is Boolean -> value
                else -> throw IllegalArgumentException("Invalid report edit flag")
            },
            // Extra from plugin 0.1.240, present only when true.
            auxiliaryApproved = report.opt("auxiliaryApproved") == true,
            // Extra from plugin 0.1.333, present only when true.
            canRemind = report.opt("canRemind") == true,
            // Extra from plugin 0.1.344, present on eligible unreported due-period rows.
            remindStatus = (report.opt("remindStatus") as? String)?.takeIf {
                it == "ready" || it == "reminded" || it == "no_app"
            },
        )
    }

    private fun territoryRequest(json: JSONObject): TerritoryRequest {
        val status = json.requiredString("status", "request status")
        require(status in TERRITORY_REQUEST_STATUSES) { "Invalid territory request status" }
        val territoryId = json.opt("territoryId")?.let { value ->
            when (value) {
                JSONObject.NULL -> null
                is String -> value.takeIf(String::isNotEmpty)?.let {
                    validateTerritoryId(it, "territory ID")
                }
                else -> throw IllegalArgumentException("Invalid request territory ID")
            }
        }
        return TerritoryRequest(
            id = validateTerritoryId(
                json.requiredString("id", "request ID"),
                "request ID",
            ),
            territoryId = territoryId,
            territoryNumber = json.strictInt("territoryNumber"),
            territoryLocality = json.opt("territoryLocality")?.let { value ->
                when (value) {
                    JSONObject.NULL -> null
                    is String -> value.trim().takeIf(String::isNotEmpty)
                    else -> throw IllegalArgumentException("Invalid request territory locality")
                }
            },
            territoryType = if (territoryId == null) {
                null
            } else {
                TerritoryType.fromWire(json.opt("territoryType"))
            },
            groupId = json.strictInt("groupId")?.takeIf { it > 0 }
                ?: throw IllegalArgumentException("Invalid request group ID"),
            status = status,
            note = json.opt("note")?.let { value ->
                when (value) {
                    JSONObject.NULL -> null
                    is String -> value.trim().takeIf(String::isNotEmpty)
                    else -> throw IllegalArgumentException("Invalid request note")
                }
            },
            createdAt = validatedWordPressTimestamp(
                json.requiredString("createdAt", "request creation time"),
                "request creation",
            ),
            updatedAt = validatedWordPressTimestamp(
                json.requiredString("updatedAt", "request update time"),
                "request update",
            ),
            resolvedAt = json.opt("resolvedAt")?.let { value ->
                when (value) {
                    JSONObject.NULL -> null
                    is String -> validatedWordPressTimestamp(value, "request resolution")
                    else -> throw IllegalArgumentException("Invalid request resolution time")
                }
            },
            // Only on a publisher's own request (from plugin 0.1.290).
            participantId = (json.opt("participantId") as? String)?.takeIf(String::isNotEmpty),
            requesterName = (json.opt("requesterName") as? String)?.trim()?.takeIf(String::isNotEmpty),
        )
    }

    fun scheduleRevisionHistory(raw: String): ScheduleRevisionHistory {
        val json = strictObject(raw)
        val revisions = json.getJSONArray("revisions")
        require(revisions.length() <= MAX_SCHEDULE_REVISIONS) {
            "The schedule history contains too many versions"
        }
        return ScheduleRevisionHistory(
            stateToken = json.stateToken("stateToken")
                ?: throw IllegalArgumentException("Missing schedule history state"),
            revisions = revisions.mapObjects { revision ->
                ScheduleRevision(
                    id = validateRevisionId(revision.getString("id")),
                    action = revision.getString("action").also {
                        require(REVISION_ACTION_PATTERN.matches(it)) { "Invalid schedule version action" }
                    },
                    actorName = revision.getString("actorName").trim().also {
                        require(it.length in 1..MAX_REVISION_ACTOR_LENGTH) { "Invalid schedule version author" }
                    },
                    createdAt = validatedWordPressTimestamp(
                        revision.getString("createdAt"),
                        "schedule version",
                    ),
                    assignmentCount = revision.strictInt("assignmentCount")
                        ?.takeIf { it >= 0 }
                        ?: throw IllegalArgumentException("Invalid schedule version size"),
                    restorable = revision.opt("restorable") as? Boolean
                        ?: throw IllegalArgumentException("Invalid schedule version state"),
                )
            },
            readOnly = json.optBoolean("readOnly", false) || json.optBoolean("archived", false),
        )
    }

    /** The midweek swap's checkpoint, or null for a no-op or an older plugin. */
    fun meetingSwapUndo(raw: String): ScheduleUndoReceipt? = undoOrNull {
        val undo = strictObject(raw).optJSONObject("undo") ?: return@undoOrNull null
        undoReceipt(
            json = undo,
            kind = ScheduleHistoryKind.MEETING_WEEK,
            weekId = validateRevisionId(undo.getString("weekId")),
        )
    }

    fun serviceSwapUndo(raw: String): ScheduleUndoReceipt? = undoOrNull {
        undoReceipt(strictObject(raw), ScheduleHistoryKind.SERVICE_MONTH, weekId = null)
    }

    fun supportSwapUndo(raw: String): ScheduleUndoReceipt? = undoOrNull {
        val result = strictObject(raw).optJSONObject("assignment") ?: return@undoOrNull null
        undoReceipt(result, ScheduleHistoryKind.SUPPORT_MONTH, weekId = null)
    }

    /** A restore saves the replaced assignments first, so it can be undone too. */
    fun restoredRevisionUndo(
        raw: String,
        kind: ScheduleHistoryKind,
        weekId: String?,
    ): ScheduleUndoReceipt? = undoOrNull {
        val json = strictObject(raw)
        val checkpoint = json.nonBlankString("checkpointRevisionId") ?: return@undoOrNull null
        ScheduleUndoReceipt(
            kind = kind,
            weekId = weekId,
            revisionId = validateRevisionId(checkpoint),
            stateToken = json.stateToken("stateToken")
                ?: throw IllegalArgumentException("Missing restored schedule state"),
        )
    }

    internal fun validateRevisionId(value: String): String {
        require(REVISION_ID_PATTERN.matches(value)) { "Invalid schedule version ID" }
        return value
    }

    private fun undoReceipt(
        json: JSONObject,
        kind: ScheduleHistoryKind,
        weekId: String?,
    ): ScheduleUndoReceipt? {
        val revisionId = json.nonBlankString("revisionId") ?: return null
        return ScheduleUndoReceipt(
            kind = kind,
            weekId = weekId,
            revisionId = validateRevisionId(revisionId),
            stateToken = json.stateToken("stateToken")
                ?: throw IllegalArgumentException("Missing schedule state"),
        )
    }

    // The change itself already succeeded; an unreadable receipt only hides Undo.
    private inline fun undoOrNull(block: () -> ScheduleUndoReceipt?): ScheduleUndoReceipt? =
        try {
            block()
        } catch (_: JSONException) {
            null
        } catch (_: IllegalArgumentException) {
            null
        }

    internal fun validateTerritoryId(value: String, label: String): String {
        require(TERRITORY_ID_PATTERN.matches(value)) { "Invalid $label" }
        return value
    }

    private fun territoryCardSummary(json: JSONObject): TerritoryCardSummary {
        val allocationType = json.requiredBoundedText(
            key = "allocationType",
            label = "territory allocation type",
            maxCodePoints = 32,
        )
        require(allocationType in TERRITORY_ALLOCATION_TYPES) {
            "Invalid territory allocation type"
        }
        val allocationPurpose = json.requiredBoundedText(
            key = "allocationPurpose",
            label = "territory allocation purpose",
            maxCodePoints = 32,
        )
        require(allocationPurpose in TERRITORY_ALLOCATION_PURPOSES) {
            "Invalid territory allocation purpose"
        }
        val number = json.requiredPositiveInt("number", "territory number")
        require(number <= 9_999) { "Invalid territory number" }
        val hasPreview = json.opt("hasPreview")
        require(hasPreview is Boolean) { "Invalid territory preview availability" }
        return TerritoryCardSummary(
            territoryId = validateTerritoryId(
                json.requiredString("territoryId", "territory ID"),
                "territory ID",
            ),
            number = number,
            locality = boundedTerritoryTextAllowBlank(
                value = json.requiredString("locality", "territory locality"),
                label = "territory locality",
                maxCodePoints = MAX_TERRITORY_LOCALITY_CODE_POINTS,
            ),
            allocationType = allocationType,
            allocationPurpose = allocationPurpose,
            responsibleLabel = json.requiredBoundedText(
                key = "responsibleLabel",
                label = "territory responsible label",
                maxCodePoints = MAX_TERRITORY_LABEL_CODE_POINTS,
            ),
            assignedDate = json.optionalString("assignedDate", "territory assigned date")
                ?.let { validatedDate(it, "territory assigned").toString() },
            estimatedCompletionDate = json.optionalString(
                "estimatedCompletionDate",
                "territory estimated completion date",
            )?.let { validatedDate(it, "territory estimated completion").toString() },
            hasPreview = hasPreview,
            territoryType = TerritoryType.fromWire(json.opt("territoryType")),
        )
    }

    private fun territoryMapCardReference(json: JSONObject): TerritoryMapCardReference {
        val byteSize = json.strictInt("byteSize")
            ?: throw IllegalArgumentException("Invalid territory map-card byte size")
        require(byteSize in 1..MAX_TERRITORY_MAP_CARD_BYTES) {
            "Invalid territory map-card byte size"
        }
        require(json.strictInt("width") == TERRITORY_MAP_CARD_WIDTH) {
            "Invalid territory map-card width"
        }
        require(json.strictInt("height") == TERRITORY_MAP_CARD_HEIGHT) {
            "Invalid territory map-card height"
        }
        return TerritoryMapCardReference(
            revision = json.stateToken("revision")
                ?: throw IllegalArgumentException("Missing territory map-card revision"),
            byteSize = byteSize,
            width = TERRITORY_MAP_CARD_WIDTH,
            height = TERRITORY_MAP_CARD_HEIGHT,
            capturedAt = validatedWordPressTimestamp(
                json.requiredString("capturedAt", "territory map-card capture time"),
                "territory map-card capture",
            ),
        )
    }

    private fun assignmentOverview(
        overview: JSONObject,
        responseFrom: LocalDate,
        responseTo: LocalDate,
    ): RemoteAssignmentOverview {
        require(overview.strictInt("contractVersion") == 1) {
            "Unsupported assignment overview contract"
        }
        val generatedAt = overview.getString("generatedAt")
        val generated = try {
            OffsetDateTime.parse(generatedAt)
        } catch (_: DateTimeParseException) {
            throw IllegalArgumentException("Invalid assignment overview generation time")
        }
        val timezone = overview.getString("timezone")
        val zone = try {
            ZoneId.of(timezone)
        } catch (_: Exception) {
            throw IllegalArgumentException("Invalid assignment overview timezone")
        }
        val overviewFrom = validatedDate(overview.getString("from"), "overview range start")
        val overviewTo = validatedDate(overview.getString("to"), "overview range end")
        require(overviewFrom == responseFrom && overviewTo == responseTo) {
            "The assignment overview range does not match the response"
        }
        val today = validatedDate(overview.getString("today"), "overview date")
        val weekStart = validatedDate(overview.getString("weekStart"), "overview week start")
        val weekEnd = validatedDate(overview.getString("weekEnd"), "overview week end")
        require(
            weekStart.dayOfWeek == DayOfWeek.MONDAY &&
                weekEnd.dayOfWeek == DayOfWeek.SUNDAY &&
                weekEnd == weekStart.plusDays(6) &&
                today in weekStart..weekEnd,
        ) { "Invalid assignment overview week boundary" }
        require(generated.atZoneSameInstant(zone).toLocalDate() == today) {
            "The assignment overview date does not match its timezone"
        }
        val itemsJson = overview.getJSONArray("items")
        require(itemsJson.length() <= MAX_OVERVIEW_ITEMS) {
            "The assignment overview contains too many items"
        }
        val items = itemsJson.mapObjects { item ->
            val occurrenceDate = validatedDate(
                item.getString("occurrenceDate"),
                "assignment occurrence",
            )
            require(occurrenceDate in responseFrom..responseTo) {
                "An assignment occurrence is outside the response range"
            }
            val expectedBucket = when {
                occurrenceDate == today -> "today"
                occurrenceDate > today && occurrenceDate <= weekEnd -> "thisWeek"
                occurrenceDate > weekEnd -> "upcoming"
                else -> "past"
            }
            val bucket = item.getString("bucket")
            require(bucket == expectedBucket) { "Invalid assignment overview bucket" }
            val type = item.getString("type")
            require(type in OVERVIEW_TYPES) { "Invalid assignment overview type" }
            val status = item.getString("status")
            require(status in OVERVIEW_STATUSES) { "Invalid assignment overview status" }
            val id = item.getString("id")
            require(id.length in 1..256 && OVERVIEW_ID_PATTERN.matches(id)) {
                "Invalid assignment overview ID"
            }
            val role = item.getString("role")
            require(role.length in 1..64 && OVERVIEW_ROLE_PATTERN.matches(role)) {
                "Invalid assignment overview role"
            }
            RemoteAssignmentOverviewItem(
                id = id,
                occurrenceDate = occurrenceDate.toString(),
                type = type,
                title = item.boundedDisplayString("title"),
                role = role,
                roleLabel = item.boundedDisplayString("roleLabel"),
                status = status,
                contextLabel = item.nullableBoundedDisplayString("contextLabel"),
                previousDate = item.nullableString("previousDate")?.let {
                    validatedDate(it, "previous assignment date").toString()
                },
                rescheduled = item.opt("rescheduled") as? Boolean
                    ?: throw IllegalArgumentException("Invalid assignment rescheduled state"),
                circuitVisit = item.opt("circuitVisit") as? Boolean
                    ?: throw IllegalArgumentException("Invalid assignment circuit-visit state"),
                bucket = bucket,
                revision = item.stateToken("revision")
                    ?: throw IllegalArgumentException("Missing assignment overview revision"),
                // Extra (older servers leave it out): one that can't be read is left out, not the Overview.
                studyPoint = (item.opt("studyPoint") as? String)?.trim()?.takeIf { it.length in 1..MAX_STUDY_POINT_LENGTH },
            )
        }
        require(items.map(RemoteAssignmentOverviewItem::id).distinct().size == items.size) {
            "Duplicate assignment overview ID"
        }
        return RemoteAssignmentOverview(
            contractVersion = 1,
            generatedAt = generatedAt,
            timezone = zone.id,
            today = today.toString(),
            weekStart = weekStart.toString(),
            weekEnd = weekEnd.toString(),
            revision = overview.stateToken("revision")
                ?: throw IllegalArgumentException("Missing assignment overview revision"),
            items = items,
        )
    }

    fun candidates(
        raw: String,
        requireGroupId: Boolean = false,
    ): List<Candidate> = shallowObject(raw)
        .getJSONArray("candidates")
        .mapObjects { candidate(it, requireGroupId) }

    /** Who may give, chair and read at a new talk on one date. */
    fun publicTalkPeople(raw: String): PublicTalkPeople {
        val json = shallowObject(raw)
        fun list(key: String) = json.getJSONArray(key).mapObjects { candidate(it, requireGroupId = false) }
        val hospitalityHosts = json.optJSONArray("hospitalityHosts")
            ?.mapObjects { candidate(it, requireGroupId = false) }
            .orEmpty()
        return PublicTalkPeople(
            speakers = list("candidates"),
            chairmen = list("chairmen"),
            readers = list("readers"),
            hospitalityHosts = hospitalityHosts,
        )
    }

    private fun candidate(candidate: JSONObject, requireGroupId: Boolean): Candidate {
        val sameWeekConflict = candidate.opt("sameWeekConflict") as? Boolean ?: false
        val sameWeekConflictToken = if (sameWeekConflict) {
            candidate.stateToken("sameWeekConflictToken")
        } else {
            null
        }
        require(!sameWeekConflict || sameWeekConflictToken != null) {
            "A same-week conflict candidate requires a valid review token"
        }
        val groupId = candidate.strictInt("groupId")
        require(!requireGroupId || (groupId != null && groupId > 0)) {
            "A service candidate requires a valid group ID"
        }
        return Candidate(
            id = candidate.getString("id"),
            displayName = candidate.getString("displayName"),
            workedPreviousWeek = candidate.optBoolean("workedPreviousWeek", false),
            groupId = groupId,
            sameWeekConflict = sameWeekConflict,
            sameWeekConflictToken = sameWeekConflictToken,
            onSupportRoster = candidate.opt("onSupportRoster") == true,
            history = candidateHistory(candidate),
            recentDuty = recentDuty(candidate),
            blockedReason = when {
                candidate.opt("conductsWatchtower") == true -> "Conducts the Watchtower study that day"
                candidate.opt("duty") == "chairman" -> "Weekend chairman that day"
                candidate.opt("duty") == "watchtower_reader" -> "Watchtower reader that day"
                else -> null
            },
            dutyNote = when {
                candidate.opt("alsoConductsWatchtower") == true -> "Conducts the Watchtower study that day"
                candidate.opt("givesPublicTalk") == true -> "Gives the public talk that day"
                else -> null
            },
            regularConductor = candidate.opt("regular") == true,
        )
    }

    /** Only tells the overseer something, so what can't be read is left out and the names still load. */
    private fun candidateHistory(candidate: JSONObject): CandidateHistory? {
        if (!candidate.has("lastAssignedForPartType")) return null
        return CandidateHistory(
            lastOnPart = candidate.historyDate("lastAssignedForPartType"),
            partner = candidate.strictInt("counterpartPairCount")?.takeIf { it >= 0 }?.let { count ->
                CandidatePartner(
                    name = (candidate.opt("counterpartName") as? String).orEmpty().trim(),
                    count = count,
                    lastDate = candidate.historyDate("lastPairedWithCounterpartDate"),
                )
            },
        )
    }

    /** The key for the week after says which duties these are; any other list, and an older plugin, has neither. */
    private fun recentDuty(candidate: JSONObject): RecentDuty? {
        val weekend = candidate.opt("weekendDutyNextWeek") as? Boolean
        val nextWeek = weekend ?: candidate.opt("supportDutyNextWeek") as? Boolean ?: return null
        return RecentDuty(
            weekend = weekend != null,
            lastDate = candidate.historyDate("lastAssignedDate"),
            lastInRole = candidate.historyDate("lastAssignedForRole"),
            nextWeek = nextWeek,
        )
    }

    private fun JSONObject.historyDate(key: String): String? =
        (opt(key) as? String)?.takeIf { runCatching { LocalDate.parse(it) }.isSuccess }

    private fun serviceAssignment(
        assignment: JSONObject,
        configuredKinds: Map<String, ConfiguredScheduleKind> = emptyMap(),
        requireExpectedToken: Boolean = false,
        requireActionPolicy: Boolean = false,
    ): ServiceAssignment {
        val kind = assignment.getString("kind")
        val explicitReadOnly = assignment.opt("readOnly") as? Boolean
        val explicitCanEdit = assignment.opt("canEdit") as? Boolean
        val explicitCanClear = assignment.opt("canClear") as? Boolean
        val explicitKindEnabled = assignment.opt("kindEnabled") as? Boolean
        val explicitOwnerArchived = assignment.opt("ownerArchived") as? Boolean
        val explicitGroupId = assignment.strictInt("groupId")?.takeIf { it > 0 }
        val explicitVersion = assignment.strictInt("version")?.takeIf { it >= 0 }
        val missingRequiredActionPolicy =
            requireActionPolicy && (
                explicitReadOnly == null ||
                    explicitCanEdit == null ||
                    explicitCanClear == null ||
                    explicitKindEnabled == null ||
                    explicitOwnerArchived == null ||
                    explicitGroupId == null ||
                    explicitVersion == null
                )
        val readOnly = if (requireActionPolicy) {
            explicitReadOnly ?: true
        } else {
            assignment.optBoolean("readOnly", false)
        }
        val kindEnabled = if (requireActionPolicy) {
            explicitKindEnabled ?: false
        } else {
            assignment.optBoolean(
                "kindEnabled",
                configuredKinds[kind]?.enabled ?: true,
            )
        }
        val ownerArchived = if (requireActionPolicy) {
            explicitOwnerArchived ?: true
        } else {
            assignment.optBoolean("ownerArchived", false)
        }
        val effectivelyReadOnly = readOnly || ownerArchived
        val projectedCanEdit = when {
            missingRequiredActionPolicy -> false
            requireActionPolicy -> explicitCanEdit == true && !effectivelyReadOnly && kindEnabled
            else -> assignment.optBoolean("canEdit", !readOnly) &&
                !effectivelyReadOnly &&
                kindEnabled
        }
        val projectedCanClear = when {
            missingRequiredActionPolicy -> false
            requireActionPolicy -> explicitCanClear == true && !effectivelyReadOnly
            else -> assignment.optBoolean("canClear", !readOnly) && !effectivelyReadOnly
        }
        val expectedToken = assignment.stateToken("expectedToken")
        val missingRequiredToken =
            requireExpectedToken && expectedToken == null && (projectedCanEdit || projectedCanClear)
        return ServiceAssignment(
            id = assignment.getString("id"),
            kind = kind,
            slotKey = assignment.getString("slotKey"),
            date = assignment.getString("date"),
            groupId = if (requireActionPolicy) explicitGroupId ?: 0 else assignment.getInt("groupId"),
            groupLabel = assignment.getString("groupLabel"),
            participantId = assignment.nullableString("participantId"),
            participantName = assignment.nullableString("participantName"),
            version = if (requireActionPolicy) explicitVersion ?: 0 else assignment.getInt("version"),
            canEdit = projectedCanEdit && !missingRequiredToken,
            needsReview = assignment.optBoolean("needsReview", false),
            kindLabel = assignment.nonBlankString("kindLabel")
                ?: configuredKinds[kind]?.label
                ?: readableWireValue(kind),
            kindEnabled = kindEnabled,
            ownerMonth = assignment.nonBlankString("ownerMonth"),
            ownerArchived = ownerArchived,
            readOnly = readOnly,
            canClear = projectedCanClear && !missingRequiredToken,
            actionReasonCode = when {
                missingRequiredActionPolicy -> "mobile_contract_action_policy_missing"
                missingRequiredToken -> "mobile_contract_state_missing"
                else -> assignment.nonBlankString("actionReasonCode")
            },
            actionReason = when {
                missingRequiredActionPolicy ->
                    "Refresh the schedule before making this change. " +
                        "If this continues, update the WordPress plugin."
                missingRequiredToken ->
                    "Refresh the schedule before making this change. " +
                        "If this continues, update the WordPress plugin."
                else -> assignment.nonBlankString("actionReason")
            },
            expectedToken = expectedToken,
            draft = assignment.opt("draft") == true,
        )
    }

    private fun publicTalk(talk: JSONObject, contractVersion: Int): PublicTalk {
        val explicitIsLocal = talk.opt("isLocal") as? Boolean
        val explicitStatus = talk.opt("status") as? String
        val explicitRowVersion = talk.strictInt("rowVersion")?.takeIf { it >= 0 }
        val actionStateValid = contractVersion < 2 || (
            explicitIsLocal != null &&
                explicitStatus in PUBLIC_TALK_STATUSES &&
                explicitRowVersion != null
            )
        return PublicTalk(
            id = talk.getString("id"),
            date = talk.getString("date"),
            talkNumber = talk.nullableInt("talkNumber"),
            title = talk.getString("title"),
            speakerName = talk.getString("speakerName"),
            isLocal = if (contractVersion >= 2) {
                explicitIsLocal ?: false
            } else {
                talk.getBoolean("isLocal")
            },
            speakerParticipantId = talk.nullableString("speakerParticipantId"),
            chairmanParticipantId = talk.nullableString("chairmanParticipantId"),
            chairmanName = talk.nullableString("chairmanName"),
            watchtowerReaderParticipantId = talk.nullableString("watchtowerReaderParticipantId"),
            watchtowerReaderName = talk.nullableString("watchtowerReaderName"),
            songNumber = talk.nullableInt("songNumber"),
            status = if (contractVersion >= 2) explicitStatus ?: "unknown" else talk.getString("status"),
            rowVersion = if (contractVersion >= 2) explicitRowVersion ?: 0 else talk.getInt("rowVersion"),
            actionStateValid = actionStateValid,
            // Extra: a malformed value shows no hospitality rather than losing the schedule.
            hospitality = talk.optJSONObject("hospitality")?.let { runCatching { publicTalkHospitality(it) }.getOrNull() },
            speakerCongregation = talk.nullableString("speakerCongregation"),
            hasMedia = talk.opt("hasMedia") as? Boolean,
            speakerStays = talk.opt("speakerStays") as? Boolean,
            // Extra: a malformed list offers no group choices rather than losing the schedule.
            hospitalityGroupIds = talk.optJSONArray("hospitalityGroupIds")?.let { ids ->
                runCatching { hospitalityGroupIds(ids) }.getOrNull()
            },
            hospitalityHostId = talk.nullableString("hospitalityHostId"),
            weekendCancelled = talk.opt("weekendCancelled") == true,
            displacedByVisit = talk.opt("displacedByVisit") == true,
            // Extra: a role this app does not know is left out rather than losing the talk.
            draftRoles = talk.optJSONArray("draftRoles")?.let { roles ->
                List(minOf(roles.length(), MAX_DRAFT_TALK_ROLES)) { index ->
                    (roles.opt(index) as? String)?.let(DraftTalkRole::fromWire)
                }.filterNotNull().toSet()
            }.orEmpty(),
        )
    }

    /** A talk's stored hospitality groups (Public_Talks::stored_hospitality_group_ids). */
    private fun hospitalityGroupIds(ids: JSONArray): List<Int> {
        require(ids.length() <= MAX_HOSPITALITY_GROUPS) { "Too many hospitality groups" }
        return List(ids.length()) { index ->
            (ids.opt(index) as? Int)?.takeIf { it in 1..MAX_GROUP_ID } ?: throw IllegalArgumentException("Invalid hospitality group")
        }
    }

    /** Groups as {id, label}: a hospitality state's groups, or the schedule's choices. */
    private fun hospitalityGroups(groups: JSONArray): List<HospitalityGroup> {
        require(groups.length() <= MAX_HOSPITALITY_GROUP_CHOICES) { "Too many hospitality groups" }
        return List(groups.length()) { index ->
            val group = groups.optJSONObject(index) ?: throw IllegalArgumentException("Invalid hospitality group")
            val id = (group.opt("id") as? Int)?.takeIf { it in 1..MAX_GROUP_ID }
                ?: throw IllegalArgumentException("Invalid hospitality group")
            val label = group.requiredString("label", "hospitality group").trim()
            require(label.isNotEmpty() && label.codePointCount(0, label.length) <= MAX_HOSPITALITY_GROUP_LABEL_CHARS) {
                "Invalid hospitality group"
            }
            require(label.none { Character.isISOControl(it.code) }) { "Invalid hospitality group" }
            HospitalityGroup(id = id, label = label)
        }
    }

    /** The talk as the server saved it after an administrator phone changed its details. */
    fun publicTalkDetails(raw: String): PublicTalk =
        publicTalk(shallowObject(raw).getJSONObject("talk"), PUBLIC_TALK_CONTRACT_VERSION)

    /** A talk's hospitality after this phone offered or withdrew. */
    fun publicTalkHospitalityResponse(raw: String): PublicTalkHospitality =
        publicTalkHospitality(shallowObject(raw).getJSONObject("hospitality"))

    private fun publicTalkHospitality(json: JSONObject): PublicTalkHospitality {
        val canOffer = json.opt("canOffer") as? Boolean
        val arranged = json.opt("arranged") as? Boolean
        val mine = json.opt("mine") as? Boolean
        require(canOffer != null && arranged != null && mine != null) { "Invalid public talk hospitality" }
        require(!mine || arranged) { "Invalid public talk hospitality" }
        return PublicTalkHospitality(
            canOffer = canOffer,
            arranged = arranged,
            mine = mine,
            hostName = json.nullableString("hostName")?.trim()?.takeIf(String::isNotEmpty),
            // Only phones that manage public talks get the key, null until someone offers.
            hostShown = json.has("hostName"),
            // Only some groups may offer (since plugin 0.1.192); absent when anyone may.
            groups = when (val groups = json.opt("groups")) {
                null -> emptyList()
                JSONObject.NULL -> emptyList()
                is JSONArray -> hospitalityGroups(groups)
                else -> throw IllegalArgumentException("Invalid public talk hospitality")
            },
        )
    }

    private fun partAssignment(assignment: JSONObject): PartAssignment = PartAssignment(
        id = assignment.getString("id"),
        role = assignment.getString("role"),
        participantId = assignment.getString("participantId"),
        displayName = assignment.getString("displayName"),
        classroom = assignment.nonBlankString("classroom") ?: "main",
        draft = assignment.opt("draft") == true,
    )

    private fun terminology(json: JSONObject?): ScheduleTerminology = ScheduleTerminology(
        midweekMeetingDay = json?.nonBlankString("midweekMeetingDay").orEmpty(),
        midweekMeetingDayLabel = json?.nonBlankString("midweekMeetingDayLabel").orEmpty(),
        midweekMeetingLabel = json?.nonBlankString("midweekMeetingLabel") ?: "Midweek meeting",
        weekendMeetingDay = json?.nonBlankString("weekendMeetingDay").orEmpty(),
        weekendMeetingDayLabel = json?.nonBlankString("weekendMeetingDayLabel").orEmpty(),
        weekendMeetingLabel = json?.nonBlankString("weekendMeetingLabel") ?: "Weekend meeting",
        publicTalkLabel = json?.nonBlankString("publicTalkLabel") ?: "Public talk",
    )

    private fun supportRoles(json: JSONObject?): Map<String, ConfiguredSupportRole> =
        json?.objectMap { _, definition ->
            ConfiguredSupportRole(
                label = definition.nonBlankString("label") ?: "Support assignment",
                enabled = definition.optBoolean("enabled", true),
                meetingScope = definition.nonBlankString("meetingScope") ?: "both",
            )
        }.orEmpty()

    private fun serviceKinds(json: JSONObject?): Map<String, ConfiguredScheduleKind> =
        json?.objectMap { key, definition ->
            ConfiguredScheduleKind(
                label = definition.nonBlankString("label") ?: readableWireValue(key),
                enabled = definition.optBoolean("enabled", true),
            )
        }.orEmpty()

    fun error(raw: String): Pair<String, String?> = try {
        val json = shallowObject(raw)
        json.optString("code", "unknown_error") to json.nullableString("message")
    } catch (_: Exception) {
        "unknown_error" to null
    }

    private fun credentialTime(value: String, label: String): LocalDateTime {
        require(CREDENTIAL_TIME_PATTERN.matches(value)) { "Invalid $label credential expiry format" }
        return try {
            LocalDateTime.parse(value, CREDENTIAL_TIME_FORMAT)
        } catch (_: DateTimeParseException) {
            throw IllegalArgumentException("Invalid $label credential expiry")
        }
    }

    private fun validatedDate(value: String, label: String): LocalDate = try {
        LocalDate.parse(value)
    } catch (_: DateTimeParseException) {
        throw IllegalArgumentException("Invalid $label date")
    }

    private fun validatedWordPressTimestamp(value: String, label: String): String {
        require(CREDENTIAL_TIME_PATTERN.matches(value)) { "Invalid $label time" }
        try {
            LocalDateTime.parse(value, WORDPRESS_TIMESTAMP_FORMAT)
        } catch (_: DateTimeParseException) {
            throw IllegalArgumentException("Invalid $label time")
        }
        return value
    }

    /** The first JSON value of [raw], which must be an object. Text after it is ignored. */
    private fun shallowObject(raw: String): JSONObject = parseShallowJson(raw) { JSONObject(it) }

    private fun strictObject(raw: String): JSONObject = parseShallowJson(raw) {
        val tokener = JSONTokener(it)
        val json = tokener.nextValue() as? JSONObject
            ?: throw IllegalArgumentException("The server response was not a JSON object")
        require(tokener.nextClean() == '\u0000') {
            "The server response contained trailing data"
        }
        json
    }

    private fun boundedTerritoryText(
        value: String,
        label: String,
        maxCodePoints: Int,
    ): String {
        val normalized = value.trim()
        require(normalized.isNotEmpty()) { "Missing $label" }
        require(normalized.codePointCount(0, normalized.length) <= maxCodePoints) {
            "$label is too long"
        }
        require(normalized.none { Character.isISOControl(it.code) }) {
            "$label contains invalid characters"
        }
        return normalized
    }

    private fun boundedTerritoryTextAllowBlank(
        value: String,
        label: String,
        maxCodePoints: Int,
    ): String {
        val normalized = value.trim()
        require(normalized.codePointCount(0, normalized.length) <= maxCodePoints) {
            "$label is too long"
        }
        require(normalized.none { Character.isISOControl(it.code) }) {
            "$label contains invalid characters"
        }
        return normalized
    }

    private fun JSONObject.boundedDisplayString(key: String): String {
        val value = nonBlankString(key)
            ?: throw IllegalArgumentException("Missing assignment overview $key")
        require(value.length <= MAX_OVERVIEW_DISPLAY_LENGTH) {
            "Assignment overview $key is too long"
        }
        return value
    }

    private fun JSONObject.nullableBoundedDisplayString(key: String): String? =
        nullableString(key)?.trim()?.takeIf(String::isNotEmpty)?.also {
            require(it.length <= MAX_OVERVIEW_DISPLAY_LENGTH) {
                "Assignment overview $key is too long"
            }
        }

    private const val MAX_SCHEDULE_REVISIONS = 30
    /** The server lists at most 2,000 participants and 200 links (Mobile::CONNECT_LINK_LIST_LIMIT). */
    private const val MAX_CONNECT_LINK_PEOPLE = 2_000
    private const val MAX_CONNECT_LINKS = 200
    /** Public_Talks::MAX_HOSPITALITY_GROUPS, and the groups table's limits (Groups::labels_and_choices). */
    private const val MAX_HOSPITALITY_GROUPS = 40
    private const val MAX_HOSPITALITY_GROUP_CHOICES = 200
    private const val MAX_HOSPITALITY_GROUP_LABEL_CHARS = 120
    private const val MAX_GROUP_ID = 65_535
    private const val MAX_CONNECT_LINK_URL_CHARS = 1_024
    private const val MAX_CONNECT_LINK_GROUP_LABEL_CHARS = 120
    /** Mobile::WEB_CODE_ALPHABET (Crockford's: no I, L, O or U) and WEB_CODE_LENGTH. */
    private val WEB_CODE_PATTERN = Regex("[0-9A-HJKMNP-TV-Z]{12}")
    /** A new link's keys, before plugin 0.1.230's clientType, kind and roleLabel. */
    private val CREATED_LINK_KEYS = setOf("id", "url", "expiresAt", "participantName")
    /** A new web code's keys, before its kind and roleLabel. */
    private val CREATED_WEB_CODE_KEYS = setOf("id", "clientType", "code", "appUrl", "expiresAt", "participantName")
    /** Why WordPress lists a person as unavailable for this phone: one plain sentence. */
    private const val MAX_CONNECT_REASON_CHARS = 300
    /** Who made or revoked a link: a WordPress display_name, varchar(250). */
    private const val MAX_ACCOUNT_DISPLAY_NAME_CHARS = 250
    // Hall_Duties::MAX_WEEKS, the groups query's limit, and the 120-character
    // group label and shared-congregation name in WordPress.
    internal const val MAX_HALL_DUTY_WEEKS = 60
    private const val MAX_HALL_DUTY_GROUPS = 200
    internal const val MAX_HALL_DUTY_LABEL_CHARS = 120
    // Congregation_Profile::MAX_HALL_CONGREGATIONS, MAX_HALL_CONGREGATION_ID and Hall_Duties::MAX_PATTERN.
    internal const val MAX_HALL_CONGREGATIONS = 4
    internal const val MAX_HALL_CONGREGATION_ID = 255
    internal const val MAX_HALL_DUTY_PATTERN = 10
    private const val MAX_REVISION_ACTOR_LENGTH = 250
    private val REVISION_ID_PATTERN = Regex("[A-Za-z0-9_-]{1,64}")
    private val REVISION_ACTION_PATTERN = Regex("[a-z_]{1,64}")
    private const val MAX_OVERVIEW_ITEMS = 1_000
    private const val MAX_OVERVIEW_DISPLAY_LENGTH = 500
    /** The column's limit (Schedule::study_point_value). */
    private const val MAX_STUDY_POINT_LENGTH = 120
    private val OVERVIEW_ID_PATTERN = Regex("[A-Za-z0-9:_-]+")
    // Support-role IDs are operator-defined and mixed case by contract:
    // Support_Roles::stored_id() allows /\A[a-z][A-Za-z0-9]{0,39}\z/ and the shipped
    // defaults are camelCase (hallAttendant, rovingMicLeft, soundControl1). Meeting,
    // service, and public-talk roles add snake_case. Accept the full server contract.
    private val OVERVIEW_ROLE_PATTERN = Regex("[A-Za-z][A-Za-z0-9_-]*")
    private val OVERVIEW_TYPES = setOf("meeting_part", "support", "service", "public_talk")
    private val OVERVIEW_STATUSES = setOf("active", "cancelled", "needs_review")
    private val TERRITORY_ALLOCATION_TYPES = setOf(
        "unassigned",
        "service_group",
        "midweek_group",
        "circuit_overseer",
    )
    private val TERRITORY_ALLOCATION_PURPOSES = setOf(
        "field_service",
        "convention_campaign",
        "memorial_campaign",
    )
    private val TERRITORY_REQUEST_STATUSES = setOf("open", "approved", "declined")
    private val TERRITORY_SERVICE_YEARS = 2000..2200
    /** Mobile::territory_servant sends this year and the five before it. */
    private const val MAX_TERRITORY_RECORD_SERVICE_YEARS = 20
    private const val MAX_SITE_TIME_ZONE_CHARS = 64
    private val SITE_FIXED_OFFSET_PATTERN = Regex("[+-](0\\d|1[0-4]):[0-5]\\d")
    private val SITE_ZONE_NAME_PATTERN = Regex("[A-Za-z][A-Za-z0-9_+-]*(/[A-Za-z0-9_+-]+)*")
    private const val TERRITORY_MAP_CARD_WIDTH = 1_600
    private const val TERRITORY_MAP_CARD_HEIGHT = 800
    private val PROGRAMME_ID = Regex("[A-Za-z0-9_-]{1,64}")

    fun publicTalkProgramme(raw: String): PublicTalkProgramme {
        val json = shallowObject(raw)
        return PublicTalkProgramme(
            suggestionsEnabled = json.opt("suggestionsEnabled") == true,
            outlines = talkOutlines(json.optJSONArray("outlines") ?: JSONArray()),
            speakers = programmeSpeakers(json.optJSONArray("speakers") ?: JSONArray()),
            visitingSpeakers = visitingProgrammeSpeakers(json.optJSONArray("visitingSpeakers") ?: JSONArray()),
            awayTalks = awayTalks(json.optJSONArray("awayTalks") ?: JSONArray()),
            suggestions = outlineSuggestions(json.optJSONArray("suggestions") ?: JSONArray()),
            repeatWeeks = json.strictInt("repeatWeeks")?.takeIf { it > 0 } ?: DEFAULT_OUTLINE_REPEAT_WEEKS,
        )
    }

    fun ownPublicTalkOutlines(raw: String): OwnPublicTalkOutlines {
        val json = shallowObject(raw)
        val pending = json.optJSONArray("pending")
        return OwnPublicTalkOutlines(
            outlines = talkOutlines(json.optJSONArray("outlines") ?: JSONArray()),
            selected = idList(json.optJSONArray("selected") ?: JSONArray()),
            pending = if (pending == null) null else idList(pending),
        )
    }

    fun autoFillPreview(raw: String): AutoFillPreview {
        val root = shallowObject(raw)
        val preview = root.optJSONObject("preview") ?: root
        val proposals = preview.optJSONArray("proposals") ?: JSONArray()
        require(proposals.length() <= 26) { "Too many proposals" }
        val unfilled = preview.optJSONArray("unfilled") ?: JSONArray()
        require(unfilled.length() <= 26) { "Too many unfilled dates" }
        return AutoFillPreview(
            proposals = List(proposals.length()) { index ->
                val row = proposals.getJSONObject(index)
                AutoFillProposal(
                    date = row.getString("date"),
                    participantId = row.getString("participantId").also { require(PROGRAMME_ID.matches(it)) },
                    participantName = row.getString("participantName"),
                    outlineId = row.getString("outlineId").also { require(PROGRAMME_ID.matches(it)) },
                    outlineNumber = row.getInt("outlineNumber"),
                    title = row.getString("title"),
                    replacesTalkId = row.nullableString("replacesTalkId"),
                    rowVersion = row.strictInt("rowVersion"),
                    note = (row.opt("note") as? String)?.trim()?.ifEmpty { null },
                )
            },
            kept = (preview.optJSONArray("kept") ?: JSONArray()).length(),
            unfilled = List(unfilled.length()) { index -> unfilled.getJSONObject(index).getString("date") },
        )
    }

    private fun talkOutlines(array: JSONArray): List<TalkOutline> {
        require(array.length() <= 2_000) { "Too many outlines" }
        return List(array.length()) { index ->
            val row = array.getJSONObject(index)
            TalkOutline(
                id = row.getString("id").also { require(PROGRAMME_ID.matches(it)) },
                number = row.getInt("number").also { require(it in 1..999) },
                title = row.getString("title").also { require(it.length <= 200) },
                active = row.opt("active") == true,
                uses = row.optJSONArray("uses")?.let(::outlineUses),
            )
        }
    }

    /** Only tells the overseer something, so a use that can't be read is left out and the outline stays. */
    private fun outlineUses(array: JSONArray): List<OutlineUse> = (0 until array.length()).mapNotNull { index ->
        val row = array.optJSONObject(index) ?: return@mapNotNull null
        OutlineUse(
            talkId = row.optString("talkId"),
            date = row.historyDate("date") ?: return@mapNotNull null,
            given = row.opt("given") == true,
            speakerName = (row.opt("speakerName") as? String)?.trim()?.ifEmpty { null },
        )
    }

    private fun programmeSpeakers(array: JSONArray): List<ProgrammeSpeaker> {
        require(array.length() <= 2_000) { "Too many speakers" }
        return List(array.length()) { index ->
            val row = array.getJSONObject(index)
            ProgrammeSpeaker(
                id = row.getString("id").also { require(PROGRAMME_ID.matches(it)) },
                name = row.getString("name"),
                approved = row.opt("approved") == true,
                active = row.opt("active") != false,
                elder = row.opt("elder") == true,
                ministerialServant = row.opt("ministerialServant") == true,
                outlineIds = idList(row.optJSONArray("outlineIds") ?: JSONArray()),
            )
        }
    }

    private fun visitingProgrammeSpeakers(array: JSONArray): List<VisitingProgrammeSpeaker> {
        require(array.length() <= 2_000) { "Too many visiting speakers" }
        return List(array.length()) { index ->
            val row = array.getJSONObject(index)
            VisitingProgrammeSpeaker(
                id = row.getString("id").also { require(PROGRAMME_ID.matches(it)) },
                name = row.getString("name"),
                congregation = row.getString("congregation"),
                contact = row.optString("contact"),
                active = row.opt("active") == true,
                outlineIds = idList(row.optJSONArray("outlineIds") ?: JSONArray()),
            )
        }
    }

    private fun awayTalks(array: JSONArray): List<AwayTalk> {
        require(array.length() <= 2_000) { "Too many away talks" }
        return List(array.length()) { index ->
            val row = array.getJSONObject(index)
            AwayTalk(
                id = row.getString("id").also { require(PROGRAMME_ID.matches(it)) },
                date = row.getString("date"),
                participantId = row.getString("participantId").also { require(PROGRAMME_ID.matches(it)) },
                speakerName = row.optString("speakerName"),
                outlineId = row.nullableString("outlineId")?.also { require(PROGRAMME_ID.matches(it)) },
                talkNumber = row.strictInt("talkNumber"),
                title = row.optString("title"),
                customOutline = row.opt("customOutline") == true,
                destination = row.getString("destination"),
                notes = row.optString("notes"),
                rowVersion = row.getInt("rowVersion"),
            )
        }
    }

    private fun outlineSuggestions(array: JSONArray): List<OutlineSuggestion> {
        require(array.length() <= 500) { "Too many suggestions" }
        return List(array.length()) { index ->
            val row = array.getJSONObject(index)
            OutlineSuggestion(
                id = row.getString("id").also { require(PROGRAMME_ID.matches(it)) },
                participantId = row.getString("participantId").also { require(PROGRAMME_ID.matches(it)) },
                name = row.getString("name"),
                outlineIds = idList(row.optJSONArray("outlineIds") ?: JSONArray()),
                currentOutlineIds = idList(row.optJSONArray("currentOutlineIds") ?: JSONArray()),
            )
        }
    }

    private fun idList(array: JSONArray): List<String> {
        require(array.length() <= 80) { "Too many outline ids" }
        return List(array.length()) { index ->
            array.getString(index).also { require(PROGRAMME_ID.matches(it)) }
        }
    }

    fun talkImportResult(raw: String): TalkImportResult {
        val json = shallowObject(raw)
        val rows = json.optJSONArray("rows") ?: JSONArray()
        require(rows.length() <= 500) { "Too many import rows" }
        return TalkImportResult(
            mode = json.optString("mode"),
            saved = json.optInt("saved"),
            ready = json.optInt("ready"),
            blocked = json.optInt("blocked"),
            messages = List(rows.length()) { index ->
                val row = rows.optJSONObject(index) ?: return@List ""
                val errors = row.optJSONArray("errors")
                val detail = if (errors == null) "" else List(errors.length()) { errors.optString(it) }.filter { it.isNotBlank() }.joinToString(" ")
                if (detail.isBlank()) "" else "Line ${row.optInt("line")}: $detail"
            }.filter { it.isNotBlank() },
        )
    }
}

internal fun JSONArray.toStringList(): List<String> = List(length()) { index -> getString(index) }

private const val MAX_SUPPORT_COPY_CHARS = 20_000

private val STUDENT_SLIP_FINGERPRINT = Regex("[0-9a-f]{1,64}")

/**
 * Optional, additive: older plugins send nothing, and a malformed block only
 * hides the copy buttons instead of failing the whole schedule.
 */
private fun studentSlips(week: JSONObject): List<StudentSlip> {
    val raw = week.optJSONArray("studentSlips") ?: return emptyList()
    val out = ArrayList<StudentSlip>(raw.length())
    for (index in 0 until raw.length()) {
        val item = raw.optJSONObject(index) ?: continue
        val weekId = item.nonBlankString("weekId") ?: continue
        val partId = item.nonBlankString("partId") ?: continue
        val classroom = item.nonBlankString("classroom") ?: continue
        if (classroom !in setOf("main", "aux_1", "aux_2")) continue
        val month = item.optInt("month", 0)
        val year = item.optInt("year", 0)
        val message = item.nonBlankString("message") ?: continue
        if (month !in 1..12 || year !in 2000..2200) continue
        out += StudentSlip(
            weekId = weekId,
            partId = partId,
            partNumber = item.optInt("partNumber", 0).coerceAtLeast(0),
            title = item.optString("title", ""),
            classroom = classroom,
            classroomLabel = item.optString("classroomLabel", ""),
            studentName = item.nonBlankString("studentName") ?: "________",
            assistantName = item.nonBlankString("assistantName"),
            month = month,
            year = year,
            message = message,
            fingerprint = (item.opt("fingerprint") as? String)?.takeIf(STUDENT_SLIP_FINGERPRINT::matches),
        )
    }
    return out
}

private fun supportCopy(week: JSONObject): SupportCopy? {
    val raw = week.optJSONObject("supportCopy") ?: return null
    return runCatching {
        val sections = raw.optionalArray("sections").mapObjects { section ->
            SupportCopySection(
                key = section.requiredString("key", "support copy key"),
                label = section.requiredString("label", "support copy label").trim(),
                message = section.requiredString("message", "support copy message"),
                assigned = section.optInt("assigned", 0),
                total = section.optInt("total", 0),
            )
        }.filter { section ->
            section.total > 0 && section.label.isNotEmpty() && section.message.isNotBlank() &&
                section.message.length <= MAX_SUPPORT_COPY_CHARS
        }
        val message = raw.requiredString("message", "support copy message")
        require(message.length <= MAX_SUPPORT_COPY_CHARS) { "support copy message is too long" }
        SupportCopy(sections = sections, message = message, complete = raw.optBoolean("complete", false))
    }.getOrNull()?.takeIf { it.sections.isNotEmpty() }
}

/**
 * A week's support policy (plugin 0.1.191 and later). Both rights must be stated: a policy
 * without them allows no change, as a week without its meeting policy does.
 */
private fun supportPolicy(raw: JSONObject): SupportPolicy {
    val canEdit = raw.opt("canEdit") as? Boolean
    val canClear = raw.opt("canClear") as? Boolean
    val stated = canEdit != null && canClear != null
    return SupportPolicy(
        canEdit = stated && canEdit == true,
        canClear = stated && canClear == true,
        actionReasonCode = raw.nonBlankString("actionReasonCode"),
        actionReason = raw.nonBlankString("actionReason"),
    )
}

private fun <T> JSONArray.mapObjects(transform: (JSONObject) -> T): List<T> =
    List(length()) { index -> transform(getJSONObject(index)) }

private fun JSONObject.nullableString(key: String): String? =
    if (!has(key) || isNull(key)) null else getString(key)

private fun JSONObject.nullableInt(key: String): Int? =
    if (!has(key) || isNull(key)) null else getInt(key)

private fun JSONObject.strictInt(key: String): Int? {
    val value = opt(key)
    when (value) {
        is Int -> return value
        is Long -> return if (value in Int.MIN_VALUE..Int.MAX_VALUE) value.toInt() else null
        !is Number -> return null
    }
    val decimal = value.toString().toBigDecimalOrNull() ?: return null
    return try {
        decimal.intValueExact()
    } catch (_: ArithmeticException) {
        null
    }
}

private fun JSONObject.optionalArray(key: String): JSONArray = optJSONArray(key) ?: JSONArray()

private fun JSONObject.nonBlankString(key: String): String? =
    nullableString(key)?.trim()?.takeIf(String::isNotEmpty)

private fun JSONObject.requiredString(key: String, label: String): String {
    val value = opt(key)
    require(value is String) { "Missing or invalid $label" }
    return value
}

private fun JSONObject.optionalString(key: String, label: String): String? {
    if (!has(key) || isNull(key)) return null
    val value = opt(key)
    require(value is String) { "Invalid $label" }
    return value
}

private fun JSONObject.requiredPositiveInt(key: String, label: String): Int {
    val value = strictInt(key)
    require(value != null && value > 0) { "Invalid $label" }
    return value
}

private fun JSONObject.requiredBoundedText(
    key: String,
    label: String,
    maxCodePoints: Int,
): String {
    val raw = requiredString(key, label)
    val value = raw.trim()
    require(value.isNotEmpty()) { "Missing $label" }
    require(value.codePointCount(0, value.length) <= maxCodePoints) { "$label is too long" }
    require(value.none { Character.isISOControl(it.code) }) { "$label contains invalid characters" }
    return value
}

private fun JSONObject.optionalBoundedText(key: String, maxCodePoints: Int): String? {
    if (!has(key) || isNull(key)) return null
    val raw = opt(key)
    require(raw is String) { "$key must be a string" }
    val value = raw.trim().takeIf(String::isNotEmpty) ?: return null
    require(value.codePointCount(0, value.length) <= maxCodePoints) {
        "$key is too long"
    }
    return value
}

private fun JSONObject.optionalScheduleTime(key: String): String? {
    if (!has(key) || isNull(key)) return null
    val raw = opt(key)
    require(raw is String) { "$key must be a time string" }
    val value = raw.trim().takeIf(String::isNotEmpty) ?: return null
    require(SCHEDULE_TIME_PATTERN.matches(value)) {
        "$key must be a valid 24-hour time"
    }
    return value
}

private fun JSONObject.optionalTimezone(key: String): String? {
    if (!has(key) || isNull(key)) return null
    val raw = opt(key)
    require(raw is String) { "$key must be a string" }
    val value = raw.trim().takeIf(String::isNotEmpty) ?: return null
    require(value.length <= 128 && runCatching { ZoneId.of(value) }.isSuccess) {
        "$key must be a valid timezone"
    }
    return value
}

private fun JSONObject.actionFlag(
    key: String,
    contractVersion: Int,
    legacyDefault: Boolean,
): Boolean = if (contractVersion >= 2) {
    opt(key) as? Boolean ?: false
} else {
    optBoolean(key, legacyDefault)
}

private fun JSONObject.mobileContractVersion(): Int {
    if (!has("contractVersion")) return 1
    val rawVersion = opt("contractVersion")
    require(rawVersion is Number) {
        "contractVersion must be an integer"
    }
    val decimalVersion = rawVersion.toString().toBigDecimalOrNull()
        ?: throw IllegalArgumentException("contractVersion must be an integer")
    val version = try {
        decimalVersion.intValueExact()
    } catch (_: ArithmeticException) {
        throw IllegalArgumentException("contractVersion must be an integer")
    }
    require(version == 1 || version == 2) {
        "Unsupported contractVersion: $version"
    }
    return version
}

private fun JSONObject.stateToken(key: String): String? {
    val value = nonBlankString(key) ?: return null
    require(value.matches(STATE_TOKEN_PATTERN)) { "Invalid $key" }
    return value
}

private fun <T> JSONObject.objectMap(transform: (String, JSONObject) -> T): Map<String, T> {
    val output = linkedMapOf<String, T>()
    val iterator = keys()
    while (iterator.hasNext()) {
        val key = iterator.next()
        val value = optJSONObject(key) ?: continue
        output[key] = transform(key, value)
    }
    return output
}

private fun readableWireValue(value: String): String = value
    .replace('_', ' ')
    .replace('-', ' ')
    .trim()
    .split(Regex("\\s+"))
    .filter(String::isNotBlank)
    .joinToString(" ") { word -> word.replaceFirstChar(Char::titlecase) }

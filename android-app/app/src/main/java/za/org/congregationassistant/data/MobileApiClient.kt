package za.org.congregationassistant.data

import kotlinx.coroutines.CoroutineDispatcher
import za.org.congregationassistant.BuildConfig
import kotlinx.coroutines.Dispatchers
import kotlinx.coroutines.CancellationException
import kotlinx.coroutines.CoroutineStart
import kotlinx.coroutines.NonCancellable
import kotlinx.coroutines.awaitCancellation
import kotlinx.coroutines.cancelAndJoin
import kotlinx.coroutines.coroutineScope
import kotlinx.coroutines.currentCoroutineContext
import kotlinx.coroutines.delay
import kotlinx.coroutines.ensureActive
import kotlinx.coroutines.launch
import kotlinx.coroutines.sync.Mutex
import kotlinx.coroutines.sync.withLock
import kotlinx.coroutines.withContext
import java.io.ByteArrayOutputStream
import java.io.IOException
import java.io.InputStream
import java.net.ConnectException
import java.net.HttpURLConnection
import java.net.NoRouteToHostException
import java.net.SocketTimeoutException
import java.net.UnknownHostException
import java.net.URLEncoder
import java.net.URL
import javax.net.ssl.SSLException
import java.security.SecureRandom
import java.time.Instant
import java.time.LocalDate
import java.time.LocalDateTime
import java.time.YearMonth
import java.time.ZoneId
import java.time.ZoneOffset
import java.time.format.DateTimeFormatter
import java.time.format.DateTimeParseException
import java.util.Base64
import java.util.Locale
import java.util.concurrent.atomic.AtomicReference
import kotlin.math.abs

private const val MAX_BINARY_ERROR_BODY_BYTES = 64 * 1024
private val PUBLIC_TALK_ID_PATTERN = Regex("[A-Za-z0-9_-]{1,64}")
private val MEETING_PART_ID_PATTERN = Regex("[A-Za-z0-9_-]{1,64}")
private val CONNECT_LINK_ID_PATTERN = Regex("[A-Za-z0-9_-]{1,64}")
private val AUXILIARY_PIONEER_ID_PATTERN = Regex("[A-Za-z0-9_-]{1,64}")

/** POST /connect-links' clientType for an iPhone/iPad web app code (plugin 0.1.230). */
private const val WEB_CLIENT_TYPE = "web"

/** POST /connect-links' clientType for an Android link (plugin 0.1.230); older plugins refuse the key. */
private const val ANDROID_CLIENT_TYPE = "android"

/**
 * WordPress made a link or code that this phone won't show: its answer couldn't be read, or it
 * leads to another website. It was revoked where it could be, so the list is worth reading
 * again to show what became of it. [message] says why, in words for the person.
 */
internal class ConnectLinkNotShownException(message: String) : IllegalArgumentException(message)

/** A renewal whose outcome is unknown; the login is kept and the next renewal retries. */
internal const val REFRESH_UNCONFIRMED_CODE = "local_refresh_unconfirmed"

/** A renewal was refused while this phone's clock disagreed with the site's; the login is kept. */
internal const val CLOCK_SKEW_CODE = "local_clock_skew"

/** The code of the plugin's own refusal of a phone's credentials (Mobile::authenticate()). */
private const val MOBILE_AUTH_FAILED_CODE = "clm_mobile_auth_failed"

/**
 * How far this phone's clock may be from the site's before a refused renewal is put down to
 * the clock. The site refuses a request stamped more than 300 seconds off its own time
 * (Mobile::REQUEST_SKEW). The margin below that covers the travel time of the request and
 * its answer, and the whole seconds of the Date header.
 */
internal const val CLOCK_SKEW_REFUSAL_MILLIS = 240_000L

internal const val BINARY_ACCEPT_JPEG = "image/jpeg"
internal const val BINARY_ACCEPT_PDF = "application/pdf"

/** How long a binary read waits for the next byte; the territory preview is a stored image. */
internal const val BINARY_READ_TIMEOUT_MILLIS = 20_000

/** A request larger than this carries a notice's files. */
private const val LARGE_REQUEST_BYTES = 256 * 1024
private const val LARGE_REQUEST_READ_TIMEOUT_MILLIS = 90_000
private val NOTICE_BOARD_ID = Regex("[A-Za-z0-9_-]{1,64}")

private const val NOTICE_PROPOSALS_ROUTE = "/clm-mobile/v1/messages/proposals"
/** One made on the phone: Notice_Proposals::create() wants at least 16 characters. */
private val NOTICE_PROPOSAL_ID = Regex("[A-Za-z0-9_-]{16,64}")

/**
 * A report PDF is rendered by WordPress before its first byte is sent, and a large
 * congregation's can take well over 20 seconds on shared hosting.
 */
internal const val REPORT_PDF_READ_TIMEOUT_MILLIS = 90_000

/** GET /field-service's opt-in to inactive publishers who have not reported (plugin 0.1.223). */
private val FIELD_SERVICE_INCLUDE_INACTIVE = mapOf("includeInactive" to "1")

/** How long a plugin's "this needs a month" answer to GET /field-service is trusted (an hour). */
internal const val FIELD_SERVICE_MONTH_REQUIRED_MILLIS = 60L * 60L * 1000L

internal data class MobileHttpRequest(
    val url: String,
    val method: String,
    val body: ByteArray,
    val headers: Map<String, String>,
    /** What a binary request asks for; JSON requests ignore it. */
    val accept: String = BINARY_ACCEPT_JPEG,
    /** Longest binary body that is read; a longer one is refused while it streams. */
    val maxResponseBytes: Int = MAX_TERRITORY_MAP_CARD_BYTES,
    /** Goes before the binary and JSON requests that still wait for their turn (see [RequestPermits]). */
    val first: Boolean = false,
) {
    /** How long a binary read waits for the next byte before it gives up. */
    val readTimeoutMillis: Int
        get() = if (accept == BINARY_ACCEPT_PDF) REPORT_PDF_READ_TIMEOUT_MILLIS else BINARY_READ_TIMEOUT_MILLIS

    override fun toString(): String =
        "MobileHttpRequest(url=$url, method=$method, body=<${body.size} bytes>, " +
            "headers=${headers.keys.associateWith { "<redacted>" }})"
}

internal data class MobileHttpResponse(
    val status: Int,
    val body: String,
    /** The answer's Date header in epoch milliseconds, when the server sent one. */
    val serverTimeMillis: Long? = null,
) {
    override fun toString(): String =
        "MobileHttpResponse(status=$status, body=<${body.length} characters>)"

    fun requireSuccess() {
        if (status !in 200..299) throw toException()
    }

    fun requireStatus(expectedStatus: Int) {
        if (status == expectedStatus) return
        if (status !in 200..299) throw toException()
        throw ApiException(
            status = status,
            code = "local_unexpected_success_status",
            message = "The server returned HTTP $status instead of HTTP $expectedStatus.",
        )
    }

    fun failureForExpectedStatus(expectedStatus: Int): ApiException =
        try {
            requireStatus(expectedStatus)
            error("HTTP status $status unexpectedly matched $expectedStatus")
        } catch (error: ApiException) {
            error
        }

    fun toException(): ApiException {
        val (code, serverMessage) = JsonCodec.error(body)
        return ApiException(status, code, serverMessage ?: NO_SERVER_MESSAGE)
    }
}

internal typealias MobileTransport = suspend (MobileHttpRequest) -> MobileHttpResponse

/**
 * The connection to WordPress never opened, so the request was not sent. A
 * one-use refresh credential is then provably still current and is kept.
 */
internal class MobileRequestNotSentException(cause: IOException) : IOException(cause.message, cause)

/** Failures that happen before any request byte is written. */
internal fun IOException.meansConnectionNeverOpened(): Boolean =
    this is UnknownHostException ||
        this is ConnectException ||
        this is NoRouteToHostException ||
        // SSLHandshakeException, SSLPeerUnverifiedException and SSLProtocolException
        // raised by connect() all happen before the request is written.
        this is SSLException ||
        // Thrown by connect(), which only connects and shakes hands.
        this is SocketTimeoutException

/**
 * WordPress.com's own "too many requests" page, sent before WordPress runs.
 * The plugin's 429 is JSON with a code; this one is an HTML page.
 */
internal fun MobileHttpResponse.isEdgeRefusal(): Boolean =
    status == 429 && !body.trimStart().startsWith("{")

/** The same refusal for a map-card download: the plugin answers JSON, the provider does not. */
internal fun MobileBinaryHttpResponse.isEdgeRefusal(): Boolean =
    status == 429 && contentType?.contains("json", ignoreCase = true) != true

internal data class MobileBinaryHttpResponse(
    val status: Int,
    val body: ByteArray,
    val contentType: String?,
    val contentDisposition: String? = null,
) {
    override fun toString(): String =
        "MobileBinaryHttpResponse(status=$status, body=<${body.size} bytes>, " +
            "contentType=$contentType)"

    fun requireStatus(expectedStatus: Int) {
        if (status == expectedStatus) return
        if (status !in 200..299) throw toException()
        throw ApiException(
            status = status,
            code = "local_unexpected_success_status",
            message = "The server returned HTTP $status instead of HTTP $expectedStatus.",
        )
    }

    fun toException(): ApiException {
        val mediaType = contentType
            ?.substringBefore(';')
            ?.trim()
            ?.lowercase(Locale.ROOT)
        val (code, serverMessage) = if (
            mediaType == "application/json" && body.size <= MAX_BINARY_ERROR_BODY_BYTES
        ) {
            JsonCodec.error(body.toString(Charsets.UTF_8))
        } else {
            "local_binary_request_failed" to null
        }
        return ApiException(status, code, serverMessage ?: NO_SERVER_MESSAGE)
    }
}

internal typealias MobileBinaryTransport =
    suspend (MobileHttpRequest) -> MobileBinaryHttpResponse

/**
 * Read one sensitive response (a JPEG card or a report PDF) up to [maxBytes].
 *
 * The staging buffer is sized from the declared length when the server gives one (the
 * plugin always does), so a small answer such as a JSON error does not allocate the
 * whole limit. Without a declared length it starts small and doubles up to the limit;
 * every buffer it leaves behind is wiped, as is the last one.
 */
internal fun readTerritoryMapCardBounded(
    input: InputStream,
    declaredLength: Long = -1L,
    maxBytes: Int = MAX_TERRITORY_MAP_CARD_BYTES,
): ByteArray {
    val isMapCard = maxBytes == MAX_TERRITORY_MAP_CARD_BYTES
    val tooLarge = if (isMapCard) {
        "The territory map-card response was too large."
    } else {
        "The server response was too large."
    }
    fun tooLargeFailure(): ApiException = if (isMapCard) {
        territoryMapCardFailure(tooLarge)
    } else {
        ApiException(status = 502, code = "local_response_too_large", message = tooLarge)
    }
    if (declaredLength > maxBytes) {
        throw tooLargeFailure()
    }
    var staging = ByteArray(
        if (declaredLength in 1L..maxBytes.toLong()) declaredLength.toInt() else minOf(maxBytes, 65_536),
    )
    val scratch = ByteArray(8_192)
    var total = 0
    try {
        while (true) {
            val count = input.read(scratch)
            if (count < 0) break
            if (count == 0) continue
            if (count > maxBytes - total) {
                throw tooLargeFailure()
            }
            if (total + count > staging.size) {
                val grown = staging.copyOf(minOf(maxBytes, maxOf(total + count, staging.size * 2)))
                staging.fill(0)
                staging = grown
            }
            scratch.copyInto(staging, destinationOffset = total, endIndex = count)
            total += count
        }
        return staging.copyOf(total)
    } finally {
        scratch.fill(0)
        staging.fill(0)
    }
}

private fun territoryMapCardFailure(message: String): ApiException = ApiException(
    status = 502,
    code = "local_invalid_territory_map_card",
    message = message,
)

/**
 * The first [limit] bytes of an error answer. Reading stops there: an error body only
 * matters when it is a short JSON error, and the caller then disconnects.
 */
internal fun readErrorBodyPrefix(input: InputStream, limit: Int): ByteArray {
    val buffer = ByteArray(limit)
    var total = 0
    while (total < limit) {
        val count = input.read(buffer, total, limit - total)
        if (count < 0) break
        total += count
    }
    return if (total == limit) buffer else buffer.copyOf(total).also { buffer.fill(0) }
}

/** WordPress's refusal when the acknowledged privacy notice is no longer the current one. */
internal const val PRIVACY_NOTICE_CHANGED_CODE = "privacy_notice_changed"

/** The message of a refusal for which the server gave no reason. */
internal const val NO_SERVER_MESSAGE = "Request failed"

class ApiException(
    val status: Int,
    val code: String,
    override val message: String,
    cause: Throwable? = null,
) : Exception(message, cause) {
    val userMessage: String
        get() = when {
            code == "local_refresh_interrupted" ->
                "A secure connection refresh was interrupted, so this phone’s uncertain credentials were erased. " +
                    "Ask an administrator to revoke the old device in WordPress and issue a new pairing code."
            code == "local_pairing_interrupted" ->
                "A pairing attempt was interrupted after it may have reached WordPress, so its provisional key was erased. " +
                    "Ask an administrator to check or revoke this phone in WordPress before creating a new pairing code."
            code == "local_mobile_recovery_required" ->
                "A secure connection change was interrupted, so this phone’s uncertain credentials were erased. " +
                    "Ask an administrator to revoke the old device in WordPress before creating a new pairing code."
            code == "local_disconnect_interrupted" ->
                "This phone erased its local connection, but WordPress may still list the device. " +
                    "Ask an administrator to revoke this device in WordPress."
            code == "local_startup_erasure_failed" ->
                "Android could not confirm that interrupted credentials were erased. Clear this app’s storage or " +
                    "uninstall it, then ask an administrator to revoke the old device in WordPress and issue a new pairing code."
            code == REFRESH_UNCONFIRMED_CODE ->
                "The secure connection could not be renewed just now. Check the internet connection and try again."
            code == CLOCK_SKEW_CODE ->
                "This phone’s date and time look wrong, so the congregation site refused the request. " +
                    "Set the date and time to automatic in Android settings, then try again."
            code == "local_refresh_uncertain" ->
                "The secure connection could not be refreshed safely, so its local credentials were erased. " +
                    "Ask an administrator to revoke the old device in WordPress before issuing a new pairing code."
            code == "local_pairing_in_progress" ->
                "This phone is already connecting. Wait for it to finish."
            code == "local_pairing_storage_failed" ->
                "Pairing could not be saved safely. Clear this app’s storage or uninstall it, then ask an " +
                    "administrator for a new pairing code. If this phone appears in WordPress, revoke it first."
            code == "local_pairing_response_invalid" ->
                "The server accepted this pairing, but Android could not verify the returned secure connection. " +
                    "Ask an administrator to check or revoke this phone in WordPress before creating a new pairing code."
            code == "local_pairing_outcome_uncertain" ->
                "WordPress may have accepted this pairing, but Android did not receive a trustworthy result. " +
                    "Ask an administrator to check or revoke this phone in WordPress before creating a new pairing code."
            code == "local_session_changed" ->
                "The phone’s connection changed while this request was running. Please try again."
            code == "local_disconnect_remote_unconfirmed" ->
                "This phone was disconnected locally, but the server could not confirm revocation. " +
                    "Ask an administrator to revoke this device in WordPress."
            code == "local_disconnect_erasure_failed" ->
                "The server disconnected this phone, but Android could not confirm that its saved credentials were erased. " +
                    "Clear the app’s storage or uninstall it before the phone changes hands."
            code == "local_disconnect_incomplete" ->
                "Android could not confirm that this phone’s saved credentials were erased, and the server could not " +
                    "confirm revocation. Clear the app’s storage or uninstall it, then ask an administrator to revoke " +
                    "this device in WordPress."
            code == "clm_invalid_pairing" -> "That pairing code is invalid or has expired. Ask an administrator for a new code."
            code == "clm_pairing_target_inactive" -> "This pairing is no longer available. Ask an administrator for a new code."
            code == "clm_stale_assignment" || code == "clm_expected_state_required" ||
                code == "clm_version_conflict" ->
                "The schedule changed. Reload it before trying again."
            code == "clm_list_limit_exceeded" || code == "list_limit_exceeded" ->
                "There are too many territory cards to show safely. Ask an administrator to review the WordPress territory list."
            code == "local_invalid_territory_map_card" ->
                "This territory card could not be verified securely. Refresh it and try again."
            code == "clm_same_week_conflict_changed" || code == "same_week_conflict_changed" ->
                "That person’s assignments for this week changed. Reload and review the exception again."
            code == "clm_participant_away" || code == "participant_away" ->
                "That person became unavailable. Choose someone else."
            code == "clm_participant_inactive" ->
                "That person is no longer active. Choose someone else."
            code == "clm_participant_membership_date" ->
                "That person was not part of the congregation on this date. Choose someone else."
            code == "clm_group_unavailable" ->
                "That group is not available on this date. Choose another group."
            code == "clm_elder_required" ->
                "This assignment requires an elder. Choose another person."
            code == "clm_appointed_brother_required" ->
                "This assignment requires an elder or ministerial servant. Choose another person."
            code == "clm_schedule_month_archived" || code == "schedule_month_archived" ->
                "This meeting schedule month is archived. Restore it in WordPress before making changes."
            code == "clm_service_schedule_month_archived" || code == "service_schedule_month_archived" ->
                "This service schedule month is archived. Restore it in WordPress before making changes."
            code == "clm_support_month_archived" || code == "support_month_archived" ->
                "This support roster month is archived. Restore it in WordPress before making changes."
            code == "clm_schedule_week_cancelled" || code == "schedule_week_cancelled" ->
                "This meeting was cancelled. You can clear an existing assignment, but you cannot add or replace one."
            code == "clm_kind_disabled" || code == "kind_disabled" ->
                "This type of service assignment is disabled in congregation settings."
            code == "clm_talk_cancelled" ->
                "This public talk was cancelled. Reload the schedule before trying again."
            code == "clm_visiting_speaker" ->
                "Visiting speaker details can only be changed in WordPress."
            // The report rules are specific to what the publisher just typed, and WordPress
            // words each one for them, so show its message instead of a generic one.
            code in SELF_REPORT_MESSAGE_CODES -> message
            // A talk or a hospitality offer is refused for a reason the person can act on;
            // WordPress says which (checked before the generic 403 below).
            code in PUBLIC_TALK_MESSAGE_CODES -> message
            // Away dates and notices: WordPress says which date or part is the problem.
            code in SELF_SERVICE_MESSAGE_CODES -> message
            // Pioneer hours and auxiliary pioneer applications: WordPress says what to change,
            // or that someone else answered first (checked before the generic 403 and 409 below).
            code in PIONEER_MESSAGE_CODES -> message
            // Public witnessing: WordPress says why the shift cannot be booked or cancelled.
            code in WITNESSING_MESSAGE_CODES -> message
            // Attendance: which meeting somebody else changed, or whose count it is.
            code in ATTENDANCE_MESSAGE_CODES -> message
            // The notice board: WordPress says which part or file is the problem (checked before
            // the generic 409 and 5xx below).
            code in NOTICE_BOARD_MESSAGE_CODES -> message
            // A saved schedule version from when there were more classrooms: WordPress says
            // which setting to change first.
            code == REVISION_CLASSROOM_CLOSED_CODE -> message
            // Publishing a month: it changed, was published, or is archived meanwhile.
            code in SCHEDULE_DRAFT_MESSAGE_CODES -> message
            code == "clm_mobile_scope_forbidden" || status == 403 ->
                "This phone is not allowed to perform that action."
            code == "clm_rate_limited" || code == "rate_limited" || status == 429 ->
                "Too many requests in a short time. Wait a few minutes, then try again."
            code == "clm_mobile_client_update_required" || status == 426 ->
                "This pairing code requires the latest Android app. Update the app, then try again."
            code == "local_session_missing" ->
                "This phone needs to be paired again."
            status == 401 ->
                "The secure connection for this phone expired or was revoked. Check that date and time are automatic, then ask an administrator for a new pairing code."
            status == 409 -> "The schedule changed. Reload it before trying again."
            status >= 500 -> "The congregation server could not complete the request. Please try again."
            else -> "The request could not be completed. Please try again."
        }
}

/** The draft changed since it was shown: the new list is shown before anything is published. */
internal const val DRAFT_CHANGED_CODE = "clm_draft_changed"

/** Somebody else published the month meanwhile. */
internal const val NOTHING_TO_PUBLISH_CODE = "clm_nothing_to_publish"

/** Refusals to publish a month whose WordPress message says why. */
private val SCHEDULE_DRAFT_MESSAGE_CODES = setOf(
    DRAFT_CHANGED_CODE,
    NOTHING_TO_PUBLISH_CODE,
    "clm_month_archived",
)

internal const val REVISION_CLASSROOM_CLOSED_CODE = "clm_revision_classroom_closed"

/** This publisher is no longer approved for public witnessing: the page ends. */
internal const val WITNESSING_NOT_APPROVED_CODE = "clm_public_witnessing_not_approved"

/** The publisher's away dates include the shift's day: a question, not a refusal. */
internal const val WITNESSING_AWAY_CODE = "clm_public_witnessing_away"

/** Report errors whose WordPress message is already plain language for the publisher. */
private val SELF_REPORT_MESSAGE_CODES = setOf(
    "clm_report_month_closed",
    "clm_report_recorded_by_congregation",
    "clm_report_outside_membership",
    "clm_report_needs_ministry",
    "clm_hours_not_reported",
    "clm_credit_not_reported",
    "clm_report_has_credit",
    "clm_report_not_allowed",
)

/** Away-date and notice refusals whose WordPress message says what to do. */
private val SELF_SERVICE_MESSAGE_CODES = setOf(
    "clm_away_start_past",
    "clm_away_end_before_start",
    "clm_away_period_too_long",
    "clm_away_start_too_far",
    "clm_away_period_exists",
    "clm_away_period_limit",
    "clm_away_period_clashes",
    "clm_away_period_not_yours",
    "clm_away_dates_unreadable",
    "clm_notice_too_late",
    "clm_notice_reason_too_long",
    "clm_notice_exists",
    "clm_notice_part_not_found",
    "clm_notice_part_cancelled",
    "clm_notice_handled",
    "clm_notice_withdrawn",
)

/** Attendance refusals whose WordPress message is plain language for the person. */
private val ATTENDANCE_MESSAGE_CODES = setOf(
    "clm_attendance_changed",
    "clm_attendance_locked",
    "clm_attendance_outside_days",
    "clm_attendance_split_required",
    "clm_attendance_total_too_high",
    "clm_memorial_date_required",
    "clm_memorial_date_outside_year",
    "clm_memorial_not_held_yet",
    "clm_memorial_partakers_too_many",
    "clm_memorial_partakers_forbidden",
    "clm_memorial_attendance_too_low",
)

/** Notice board refusals, of a notice or of its file, whose message is plain language for the person. */
private val NOTICE_BOARD_MESSAGE_CODES = setOf(
    "clm_too_many_messages",
    "clm_message_required",
    "clm_message_too_long",
    "clm_title_required",
    "clm_title_too_long",
    "clm_expiry_invalid",
    "clm_audience_group_required",
    "clm_too_many_attachments",
    "clm_attachment_invalid",
    "clm_attachment_type_invalid",
    "clm_attachment_too_large",
    "clm_attachment_quota_exceeded",
    "clm_attachment_busy",
    "clm_attachment_failed",
    "clm_attachments_unavailable",
    "clm_file_required",
    "local_invalid_notice_file",
    // A notice sent for approval, or the answer to one.
    ATTACHMENT_GONE,
    ATTACHMENTS_NOT_SHOWN,
    "clm_nothing_changed",
    "clm_proposal_exists",
    "clm_proposal_waiting",
    "clm_too_many_proposals",
    "clm_proposal_not_open",
    PROPOSAL_RESENT,
    "clm_proposal_outdated",
)

/** Pioneer-hours and auxiliary-pioneer refusals whose WordPress message is plain language for the person. */
private val PIONEER_MESSAGE_CODES = setOf(
    "clm_pioneer_hours_forbidden",
    "clm_pioneer_hours_future_date",
    "clm_pioneer_hours_date_out_of_range",
    "clm_pioneer_hours_year_out_of_range",
    "clm_pioneer_hours_empty",
    "clm_pioneer_hours_note_too_long",
    "clm_pioneer_hours_credit_kind_required",
    "clm_pioneer_hours_credit_limit",
    "clm_pioneer_hours_month_not_approved",
    "clm_pioneer_hours_credit_not_allowed",
    "clm_pioneer_hours_goal_not_changeable",
    "clm_pioneer_hours_invalid_goal",
    "clm_pioneer_hours_no_leftover",
    "clm_pioneer_hours_day_limit",
    "clm_auxiliary_pioneer_forbidden",
    "clm_auxiliary_pioneer_own_application",
    "clm_auxiliary_pioneer_not_eligible",
    "clm_auxiliary_pioneer_month_closed",
    "clm_auxiliary_pioneer_month_passed",
    "clm_auxiliary_pioneer_exists",
    "clm_auxiliary_pioneer_too_many",
    "clm_auxiliary_pioneer_declaration_required",
    "clm_auxiliary_pioneer_not_open",
    "clm_auxiliary_pioneer_changed",
)

/** Public witnessing refusals whose WordPress message is plain language for the publisher. */
internal val WITNESSING_MESSAGE_CODES = setOf(
    WITNESSING_NOT_APPROVED_CODE,
    WITNESSING_AWAY_CODE,
    "clm_public_witnessing_full",
    "clm_public_witnessing_overlap",
    "clm_public_witnessing_group_only",
    "clm_public_witnessing_unavailable",
    "clm_public_witnessing_too_early",
    "clm_public_witnessing_started",
    "clm_public_witnessing_left",
)

/** Public-talk refusals whose WordPress message says what to change. */
private val PUBLIC_TALK_MESSAGE_CODES = setOf(
    "clm_local_speaker_required",
    "clm_talk_date_taken",
    "clm_talk_date_past",
    "clm_talk_speaker_ineligible",
    "clm_talk_assignment_conflict",
    "clm_talk_assignee_ineligible",
    "clm_speaker_name_required",
    // "Only publishers in Group 2 can offer hospitality for this speaker." (403)
    "clm_hospitality_group_only",
    // "The weekend meeting on that date is cancelled, so nobody needs to host the speaker." (409)
    "clm_hospitality_unavailable",
    // "A group chosen for hospitality is no longer active. Refresh and choose again." (400)
    "clm_invalid_hospitality_groups",
)

internal data class DecodedResponse<T>(
    val value: T,
    val raw: String,
)

internal class MobileApiClient(
    private val sessionStore: MobileSessionStore,
    private val keyManager: MobileSigningKey,
    private val transport: MobileTransport? = null,
    private val binaryTransport: MobileBinaryTransport? = null,
    /** Waits before resending a request the hosting provider refused; tests skip the wait. */
    private val edgeRefusalPause: suspend (attempt: Int) -> Unit = { delay(edgeRefusalDelayMillis()) },
    /** This phone's clock; tests set it apart from the server's. */
    private val nowMillis: () -> Long = System::currentTimeMillis,
    /** Worker dispatcher used for JSON nesting checks and JsonCodec decoding; injectable for tests. */
    private val decodeDispatcher: CoroutineDispatcher = Dispatchers.Default,
) {
    private val random = SecureRandom()
    private val pairMutex = Mutex()
    /** A connection whose plugin (before 0.1.186) needed a month for GET /field-service, and when it said so. */
    private class FieldServiceMonthRequired(val server: String, val deviceId: String, val atMillis: Long)

    @Volatile
    private var fieldServiceMonthRequired: FieldServiceMonthRequired? = null
    private val localCredentialStateLock = Any()
    @Volatile
    private var cachedSession: MobileSession? = null
    @Volatile
    private var credentialDeviceLocked: Boolean = false
    @Volatile
    private var liveRecoveryFailure: ApiException? = null
    private var pairingKeyInFlight: Boolean = false
    private val deferredCleanupOwnerEpochs = linkedSetOf<Long?>()
    private data class OwnedConnectionCleanup(
        val ownershipMatched: Boolean,
        val failure: Throwable? = null,
    )

    private data class PairingLifecycleSettlement(
        val matchedCleanup: Boolean,
        val failure: Throwable? = null,
    )

    private data class ExpectedConnectionOwner(
        val epoch: Long?,
    )

    @Volatile
    internal var startupRecoveryError: ApiException?
        private set
    private val startupCleanupFailure: ApiException?

    init {
        val interruptedPairing = sessionStore.hasPairingInProgress()
        // An interrupted renewal (a journal left by a process that died) keeps
        // its credentials: the next renewal retries with the same token.
        val interruptedReason = if (interruptedPairing) MobileRecoveryReason.PAIRING else null
        val recoveryReason =
            interruptedReason ?: sessionStore.recoveryRequiredReason()
        if (recoveryReason != null) {
            // A prior process may have died after the server consumed the
            // pairing grant or one-use refresh token but before Android saved
            // its replacement. Persist the reason before erasing the journals:
            // background workers may construct this client before the UI does,
            // and that must not consume the only recovery warning.
            var cleanupFailure = interruptedReason?.let { reason ->
                runCatching {
                    check(sessionStore.markRecoveryRequired(reason)) {
                        "The interrupted credential warning could not be stored."
                    }
                }.exceptionOrNull()
            }
            if (cleanupFailure == null) {
                cleanupFailure = clearLocalConnectionFailure()
            }
            startupCleanupFailure = cleanupFailure?.let {
                ApiException(
                    status = 500,
                    code = "local_startup_erasure_failed",
                    message = "Interrupted mobile credentials could not be erased completely.",
                    cause = it,
                )
            }
            startupRecoveryError =
                startupCleanupFailure ?: recoveryRequiredFailure(recoveryReason)
        } else {
            startupCleanupFailure = null
            startupRecoveryError = null
        }
    }

    suspend fun pair(details: PairingDetails, deviceName: String, appVersion: String): MobileSession {
        startupCleanupFailure?.let { throw it }
        liveRecoveryFailure?.let { throw it }
        if (!pairMutex.tryLock()) {
            throw pairingInProgressFailure()
        }
        try {
            if (sessionStore.hasPairingInProgress()) {
                throw recoverInterruptedPairing()
            }
        } catch (error: Throwable) {
            pairMutex.unlock()
            throw error
        }
        synchronized(localCredentialStateLock) {
            pairingKeyInFlight = true
        }
        var pairingFailure: Throwable? = null
        try {
            val firstAttempt = tryPair(details, deviceName, appVersion)
            val session = try {
                try {
                    firstAttempt.getOrThrow()
                } catch (error: ApiException) {
                    if (error.code != "clm_device_already_paired") throw error
                    // The grant transaction is rolled back on this conflict, so it is
                    // safe to create a fresh device key and retry the same grant once.
                    synchronized(localCredentialStateLock) {
                        keyManager.reset()
                    }
                    tryPair(details, deviceName, appVersion).getOrThrow()
                }
            } catch (error: IllegalArgumentException) {
                // A malformed or mode-mismatched success response must never
                // leave a provisional key available for a later pairing mode.
                val failure = ApiException(
                    status = 502,
                    code = "local_pairing_response_invalid",
                    message = "The accepted pairing response was invalid.",
                    cause = error,
                )
                persistRecoveryRequired(
                    reason = MobileRecoveryReason.PAIRING,
                    failure = failure,
                )
                runCatching {
                    synchronized(localCredentialStateLock) {
                        keyManager.reset()
                    }
                }.exceptionOrNull()
                    ?.let(failure::addSuppressed)
                throw failure
            }
            try {
                synchronized(localCredentialStateLock) {
                    sessionStore.save(session)
                    cachedSession = session
                }
            } catch (error: Exception) {
                throw pairingStorageFailure(session, error)
            }
            startupRecoveryError = null
            liveRecoveryFailure = null
            return session
        } catch (error: Throwable) {
            pairingFailure = error
            throw error
        } finally {
            val settlement = finishPairingLifecycle()
            pairMutex.unlock()
            settlement.failure?.let { cleanupFailure ->
                pairingFailure?.addSuppressed(cleanupFailure)
                    ?: throw ApiException(
                        status = 500,
                        code = "local_pairing_storage_failed",
                        message = "Deferred credential cleanup could not be completed.",
                        cause = cleanupFailure,
                    )
            }
            if (pairingFailure == null && settlement.matchedCleanup) {
                throw ApiException(
                    status = 500,
                    code = "local_pairing_storage_failed",
                    message = "The new pairing was invalidated before it became active.",
                )
            }
        }
    }

    suspend fun profile(): DeviceProfile = withContext(Dispatchers.IO) {
        val expected = sessionStore.load()
            ?: throw ApiException(401, "local_session_missing", "Not paired")
        val body = authenticatedOnWorker(
            method = "GET",
            route = "/clm-mobile/v1/me",
            query = emptyMap(),
            body = ByteArray(0),
            expectedOwner = null,
            expectedStatus = null,
        )
        // A refresh inside authenticatedOnWorker() may have additively widened
        // stored admin scopes, so re-read the store for the profile scope check.
        val current = sessionStore.load() ?: expected
        decodeJson {
            JsonCodec.profile(
                raw = body,
                expectedDeviceId = current.deviceId,
                expectedMode = current.mode,
                allowedScopes = current.scopes,
            )
        }
    }

    /**
     * classrooms=1 asks for the auxiliary classrooms' slots, which this app shows with their room
     * and saves with it. WordPress leaves them out for older apps; an older plugin ignores it.
     * slips=1 asks for the S-89 slips, which this app leaves out of its saved copy.
     * meetings=1 says that this app knows a week in which only one meeting is cancelled.
     * drafts=1 says that it marks the names that wait to be published itself, so WordPress adds no words to them.
     */
    private fun scheduleQuery(from: String, to: String): Map<String, String> =
        mapOf("from" to from, "to" to to, "classrooms" to "1", "slips" to "1", "meetings" to "1", "drafts" to "1")

    /** The schedule decoded off the main thread together with the raw body kept as the saved copy. */
    suspend fun scheduleWithRaw(from: String, to: String): DecodedResponse<Schedule> = authenticatedJson(
        method = "GET",
        route = "/clm-mobile/v1/schedule",
        query = scheduleQuery(from, to),
    ) { raw ->
        DecodedResponse(JsonCodec.schedule(raw), raw)
    }

    suspend fun schedule(from: String, to: String): Schedule = scheduleWithRaw(from, to).value

    /** The schedule as WordPress sent it, which the phone keeps as its saved copy. */
    suspend fun scheduleRaw(from: String, to: String): String = authenticated(
        method = "GET",
        route = "/clm-mobile/v1/schedule",
        query = scheduleQuery(from, to),
    )

    /** The phone's own assignments decoded off the main thread together with the raw body kept as the Overview's saved copy. */
    suspend fun ownAssignmentsWithRaw(from: String, to: String): DecodedResponse<OwnAssignments> = authenticatedJson(
        method = "GET",
        route = "/clm-mobile/v1/assignments",
        // undated=1 asks for his Date TBD shepherding visits too (plugin 0.1.232 and later);
        // WordPress leaves them out for older apps, which can't read a visit without a date.
        query = mapOf("from" to from, "to" to to, "undated" to "1"),
    ) { raw ->
        DecodedResponse(JsonCodec.ownAssignments(raw), raw)
    }

    suspend fun ownAssignments(from: String, to: String): OwnAssignments = ownAssignmentsWithRaw(from, to).value

    /** The phone's own assignments as WordPress sent them, kept as the Overview's saved copy. */
    suspend fun ownAssignmentsRaw(from: String, to: String): String = authenticated(
        method = "GET",
        route = "/clm-mobile/v1/assignments",
        // undated=1 asks for his Date TBD shepherding visits too (plugin 0.1.232 and later);
        // WordPress leaves them out for older apps, which can't read a visit without a date.
        query = mapOf("from" to from, "to" to to, "undated" to "1"),
    )

    suspend fun territoryPortfolio(): TerritoryPortfolio = authenticatedJson(
            method = "GET",
            route = "/clm-mobile/v1/territory-cards",
            decode = JsonCodec::territoryPortfolio,
    )

    suspend fun territoryCard(territoryId: String): TerritoryCardDetail {
        val id = JsonCodec.validateTerritoryId(territoryId, "territory ID")
        return authenticatedJson(
                method = "GET",
                route = "/clm-mobile/v1/territory-cards/$id",
                decode = JsonCodec::territoryCard,
        )
    }

    suspend fun territoryMapCard(
        territoryId: String,
        reference: TerritoryMapCardReference,
    ): ByteArray {
        val id = JsonCodec.validateTerritoryId(territoryId, "territory ID")
        return territoryMapCardFrom("/clm-mobile/v1/territory-cards/$id/preview", reference)
    }

    /** One card's S-12 picture on a territory servant's phone, checked like [territoryMapCard]. */
    suspend fun territoryServantMapCard(
        territoryId: String,
        reference: TerritoryMapCardReference,
    ): ByteArray {
        val id = JsonCodec.validateTerritoryId(territoryId, "territory ID")
        return territoryMapCardFrom("/clm-mobile/v1/territory-servant/cards/$id/preview", reference)
    }

    /** One personal card's S-12 picture for an active publisher, checked like [territoryMapCard]. */
    suspend fun personalTerritoryMapCard(
        territoryId: String,
        reference: TerritoryMapCardReference,
    ): ByteArray {
        val id = JsonCodec.validateTerritoryId(territoryId, "territory ID")
        return territoryMapCardFrom("/clm-mobile/v1/my-territories/$id/preview", reference)
    }

    private suspend fun territoryMapCardFrom(
        route: String,
        reference: TerritoryMapCardReference,
    ): ByteArray {
        require(reference.byteSize in 1..MAX_TERRITORY_MAP_CARD_BYTES) {
            "Invalid territory map-card byte size"
        }
        require(reference.width == 1_600 && reference.height == 800) {
            "Invalid territory map-card dimensions"
        }
        require(reference.revision.matches(Regex("[a-f0-9]{64}"))) {
            "Invalid territory map-card revision"
        }
        val response = authenticatedBinary(
            method = "GET",
            route = route,
            expectedStatus = 200,
        )
        val verifiedOwner = AtomicReference<ByteArray?>(null)
        return try {
            // Hashing, marker parsing, and copying a 2 MiB response should not
            // block Compose or TalkBack on the main dispatcher. NonCancellable
            // keeps ownership of the copy until this frame can explicitly wipe
            // it if the caller was cancelled while the CPU work was running.
            withContext(NonCancellable + Dispatchers.Default) {
                val mediaType = response.contentType
                    ?.substringBefore(';')
                    ?.trim()
                    ?.lowercase(Locale.ROOT)
                validateTerritoryMapCard(
                    body = response.body,
                    mediaType = mediaType,
                    reference = reference,
                )
                verifiedOwner.set(response.body.copyOf())
            }
            currentCoroutineContext().ensureActive()
            requireNotNull(verifiedOwner.getAndSet(null))
        } finally {
            verifiedOwner.getAndSet(null)?.fill(0)
            response.body.fill(0)
        }
    }

    /**
     * One month of group reports. This app shows inactive publishers with an Inactive label,
     * so it asks for them (includeInactive=1, plugin 0.1.223); older apps are not sent the
     * ones who have not reported. An older plugin ignores a key it does not know.
     */
    suspend fun fieldService(month: Int, year: Int): FieldServiceMonth {
        require(month in 1..12) { "Invalid field-service month" }
        require(year in 2000..2200) { "Invalid field-service year" }
        return authenticatedJson(
                method = "GET",
                route = "/clm-mobile/v1/field-service",
                query = mapOf("month" to month.toString(), "year" to year.toString()) + FIELD_SERVICE_INCLUDE_INACTIVE,
                decode = JsonCodec::fieldServiceMonth,
        )
    }

    /**
     * The month the Field service page opens on: the latest month whose reports are
     * due, as WordPress works it out in the site's time zone (last month; the answer's
     * month and year say which). Same route and scope as [fieldService], with no month.
     * A plugin before 0.1.186 needs a month and answers 400 invalid_request, so this
     * phone's month is asked for instead, as before. That answer is remembered for this
     * connection for an hour, so loads meanwhile don't send a request it will refuse, and
     * an upgraded plugin is noticed within the hour.
     */
    suspend fun latestDueFieldService(): FieldServiceMonth {
        val session = currentSession()
        val refused = fieldServiceMonthRequired
        if (
            session != null && refused != null &&
            refused.server == session.server && refused.deviceId == session.deviceId &&
            nowMillis() - refused.atMillis in 0 until FIELD_SERVICE_MONTH_REQUIRED_MILLIS
        ) {
            return phoneMonthFieldService()
        }
        return try {
            authenticatedJson(
                method = "GET",
                route = "/clm-mobile/v1/field-service",
                query = FIELD_SERVICE_INCLUDE_INACTIVE,
                decode = JsonCodec::fieldServiceMonth,
            )
        } catch (error: ApiException) {
            if (error.status != 400 || error.code != "clm_invalid_request") throw error
            fieldServiceMonthRequired = session?.let { FieldServiceMonthRequired(it.server, it.deviceId, nowMillis()) }
            phoneMonthFieldService()
        }
    }

    /** This phone's month of group reports: what a plugin before 0.1.186 opens on. */
    private suspend fun phoneMonthFieldService(): FieldServiceMonth {
        val today = Instant.ofEpochMilli(nowMillis()).atZone(ZoneId.systemDefault()).toLocalDate()
        return fieldService(today.monthValue, today.year)
    }

    /**
     * The month's saved reports as a printable PDF, one page per group: one group, or
     * every group this phone manages when [groupId] is null. Same scope as
     * [fieldService]; the plugin applies the same group rules.
     */
    suspend fun fieldServiceReportPdf(
        month: Int,
        year: Int,
        groupId: Int? = null,
    ): FieldServiceReportPdf {
        require(month in 1..12) { "Invalid field-service month" }
        require(year in 2000..2200) { "Invalid field-service year" }
        require(groupId == null || groupId in 1..65_535) { "Invalid field-service group" }
        val query = linkedMapOf<String, Any?>("month" to month.toString(), "year" to year.toString())
        if (groupId != null) query["groupId"] = groupId.toString()
        val response = authenticatedPdf(
            route = "/clm-mobile/v1/field-service/report",
            query = query,
            invalidMessage = "The server did not send a valid PDF report.",
        )
        // The report owns the response bytes from here; the caller wipes them once staged.
        return FieldServiceReportPdf(
            fileName = reportFileNameFromDisposition(
                response.contentDisposition,
                fieldServiceReportFileName(year, month, groupId),
            ),
            bytes = response.body,
        )
    }

    /**
     * The public talk schedule from [month] of [year] for [months] months (1 to 3) as a PDF,
     * built by WordPress's own export. Needs a plugin with `canExportPublicTalks`.
     */
    suspend fun publicTalkSchedulePdf(month: Int, year: Int, months: Int): PublicTalkSchedulePdf {
        require(month in 1..12) { "Invalid talk schedule month" }
        require(year in 2000..2200) { "Invalid talk schedule year" }
        require(months in 1..3) { "Invalid talk schedule length" }
        val response = authenticatedPdf(
            route = "/clm-mobile/v1/public-talks/schedule-pdf",
            query = linkedMapOf("month" to month.toString(), "year" to year.toString(), "months" to months.toString()),
            invalidMessage = "The server did not send a valid PDF.",
        )
        // The schedule owns the response bytes from here; the caller wipes them once staged.
        return PublicTalkSchedulePdf(
            fileName = reportFileNameFromDisposition(
                response.contentDisposition,
                publicTalkScheduleFileName(year, month, months),
            ),
            bytes = response.body,
        )
    }

    /** Download one standalone single-page S-89 student assignment slip PDF. */
    suspend fun scheduleSlipPdf(
        month: Int,
        year: Int,
        weekId: String,
        partId: String,
        classroom: String,
        partNumber: Int = 0,
        /** [StudentSlip.fingerprint]; an older plugin gives none and is sent none. */
        fingerprint: String? = null,
    ): StudentSlipPdf {
        require(month in 1..12) { "Invalid slip month" }
        require(year in 2000..2200) { "Invalid slip year" }
        require(weekId.isNotBlank()) { "Invalid slip weekId" }
        require(partId.isNotBlank()) { "Invalid slip partId" }
        require(classroom in setOf("main", "aux_1", "aux_2")) { "Invalid slip classroom" }
        val response = authenticatedPdf(
            route = "/clm-mobile/v1/schedule/slip-pdf",
            query = linkedMapOf(
                "month" to month.toString(),
                "year" to year.toString(),
                "weekId" to weekId,
                "partId" to partId,
                "classroom" to classroom,
            ).apply { fingerprint?.let { put("fingerprint", it) } },
            invalidMessage = "The server did not send a valid S-89 PDF.",
        )
        return StudentSlipPdf(
            fileName = reportFileNameFromDisposition(
                response.contentDisposition,
                studentSlipFileName(year, month, partNumber, classroom),
            ),
            bytes = response.body,
        )
    }

    /** Download the away public talks schedule PDF for [from]..[to] (at most 730 days). */
    suspend fun awayTalkSchedulePdf(from: LocalDate, to: LocalDate): AwayTalkSchedulePdf {
        require(!to.isBefore(from) && java.time.temporal.ChronoUnit.DAYS.between(from, to) <= 730L) {
            "Invalid away talks PDF range"
        }
        val response = authenticatedPdf(
            route = "/clm-mobile/v1/public-talk-away/schedule-pdf",
            query = linkedMapOf("from" to from.toString(), "to" to to.toString()),
            invalidMessage = "The server did not send a valid PDF.",
        )
        return AwayTalkSchedulePdf(
            fileName = reportFileNameFromDisposition(
                response.contentDisposition,
                awayTalkScheduleFileName(from.toString(), to.toString()),
            ),
            bytes = response.body,
        )
    }

    suspend fun saveFieldService(
        month: Int,
        year: Int,
        reports: List<FieldServiceReportInput>,
    ): FieldServiceSaveResult {
        require(month in 1..12) { "Invalid field-service month" }
        require(year in 2000..2200) { "Invalid field-service year" }
        require(reports.size <= 250) { "Too many field-service reports" }
        return authenticatedJson(
                method = "PUT",
                route = "/clm-mobile/v1/field-service",
                body = CanonicalJson.encode(
                    mapOf(
                        "month" to month,
                        "year" to year,
                        "reports" to reports.map { report ->
                            linkedMapOf<String, Any?>(
                                "participantId" to report.participantId,
                                "groupId" to report.groupId,
                                "ministry" to report.ministry,
                                "bibleStudies" to report.bibleStudies,
                                "hours" to report.hours,
                                "pioneerAux" to report.pioneerAux,
                                "remarks" to report.remarks,
                                "clear" to report.clear,
                            ).also { row ->
                                // Only from a card with the box: without the key WordPress keeps what it has.
                                report.credit?.let { row["creditHours"] = it.hours }
                            }
                        },
                    ),
                ).toByteArray(Charsets.UTF_8),
                decode = JsonCodec::fieldServiceSaveResult,
        )
    }

    suspend fun remindFieldService(
        month: Int,
        year: Int,
        participantIds: List<String>,
    ): FieldServiceRemindResult {
        require(month in 1..12) { "Invalid field-service month" }
        require(year in 2000..2200) { "Invalid field-service year" }
        require(participantIds.size in 1..250) { "Invalid field-service reminder targets" }
        return authenticatedJson(
            method = "POST",
            route = "/clm-mobile/v1/field-service/remind",
            body = CanonicalJson.encode(
                mapOf(
                    "month" to month,
                    "year" to year,
                    "participantIds" to participantIds,
                ),
            ).toByteArray(Charsets.UTF_8),
            decode = JsonCodec::fieldServiceRemindResult,
        )
    }

    suspend fun attendance(month: Int, year: Int): AttendanceMonth {
        require(month in 1..12) { "Invalid attendance month" }
        require(year in 2000..2200) { "Invalid attendance year" }
        return authenticatedJson(
                method = "GET",
                route = "/clm-mobile/v1/attendance",
                query = mapOf("month" to month.toString(), "year" to year.toString()),
                decode = JsonCodec::attendanceMonth,
        )
    }

    suspend fun saveAttendance(
        month: Int,
        year: Int,
        meetings: List<AttendanceMeetingInput>,
    ): AttendanceMonth {
        require(month in 1..12) { "Invalid attendance month" }
        require(year in 2000..2200) { "Invalid attendance year" }
        require(meetings.size in 1..20) { "Save between one and twenty meetings at a time" }
        return authenticatedJson(
                method = "PUT",
                route = "/clm-mobile/v1/attendance",
                body = CanonicalJson.encode(
                    mapOf(
                        "month" to month,
                        "year" to year,
                        "meetings" to meetings.map { meeting ->
                            val sent = linkedMapOf<String, Any?>(
                                "kind" to meeting.kind,
                                "weekStart" to meeting.weekStart,
                                "attendance" to meeting.attendance,
                                "skipped" to meeting.skipped,
                                "skipReason" to meeting.skipReason,
                            )
                            meeting.expected?.let { expected ->
                                sent += linkedMapOf(
                                    "inPersonAttendance" to meeting.inPersonAttendance,
                                    "onlineAttendance" to meeting.onlineAttendance,
                                    "expected" to linkedMapOf(
                                        "attendance" to expected.attendance,
                                        "inPersonAttendance" to expected.inPersonAttendance,
                                        "onlineAttendance" to expected.onlineAttendance,
                                        "skipped" to expected.skipped,
                                        "skipReason" to expected.skipReason,
                                    ),
                                )
                            }
                            sent
                        },
                    ),
                ).toByteArray(Charsets.UTF_8),
                decode = JsonCodec::attendanceMonth,
        )
    }

    /** Attendance and partakers at one year's Memorial, for whoever may open Attendance. */
    suspend fun memorialAttendance(year: Int): MemorialAttendance {
        require(year in 2000..2200) { "Invalid Memorial year" }
        return authenticatedJson(
                method = "GET",
                route = "/clm-mobile/v1/attendance/memorial",
                query = mapOf("year" to year.toString()),
                decode = JsonCodec::memorialAttendance,
        )
    }

    suspend fun saveMemorialAttendance(year: Int, counts: MemorialCounts, expected: MemorialCounts): MemorialAttendance {
        require(year in 2000..2200) { "Invalid Memorial year" }
        return authenticatedJson(
                method = "PUT",
                route = "/clm-mobile/v1/attendance/memorial",
                body = CanonicalJson.encode(JsonCodec.memorialAttendanceBody(year, counts, expected)).toByteArray(Charsets.UTF_8),
                decode = JsonCodec::memorialAttendance,
        )
    }

    /**
     * One service year's S-88 for the Monthly averages graph; null asks for the
     * congregation's current service year. One request, like WordPress's page.
     */
    suspend fun attendanceServiceYear(serviceYear: Int?): AttendanceServiceYear {
        require(serviceYear == null || serviceYear in 2000..2200) { "Invalid service year" }
        return authenticatedJson(
                method = "GET",
                route = "/clm-mobile/v1/attendance/service-year",
                query = serviceYear?.let { mapOf("serviceYear" to it.toString()) }.orEmpty(),
            ) { raw ->
            JsonCodec.attendanceServiceYear(raw,
            serviceYear,)
        }
    }

    /** Every meeting of the last twelve months for the Every meeting graph; 3 and 6 months are cut from it. */
    suspend fun recentAttendance(): RecentAttendance = authenticatedJson(method = "GET", route = "/clm-mobile/v1/attendance/recent", decode = JsonCodec::recentAttendance)

    /** What the phone shows, and the answer it came from, for the saved copy. */
    private fun noticeBoard(raw: String): DecodedResponse<CongregationMessages> =
        DecodedResponse(JsonCodec.congregationMessages(raw), raw)

    /** Tells WordPress this app shows the whole notice board; without it, it sends older apps' short list. */
    private val noticeBoardQuery = mapOf("board" to "1")

    suspend fun messagesWithRaw(): DecodedResponse<CongregationMessages> = authenticatedJson(
        method = "GET",
        route = "/clm-mobile/v1/messages",
        query = noticeBoardQuery,
        decode = ::noticeBoard,
    )

    suspend fun messages(): CongregationMessages = messagesWithRaw().value

    /** Posts a notice with its files in one request: when a file is refused, nothing is posted. */
    suspend fun sendNotice(draft: NoticeDraft, files: List<NoticeFile>): DecodedResponse<CongregationMessages> =
        authenticatedJson(
            method = "POST",
            route = "/clm-mobile/v1/messages",
            query = noticeBoardQuery,
            body = noticeBody(noticeFields(draft, textOptional = files.isNotEmpty()), files),
            expectedStatus = 201,
            decode = ::noticeBoard,
        )

    suspend fun updateNotice(noticeId: String, draft: NoticeDraft): DecodedResponse<CongregationMessages> =
        authenticatedJson(
            method = "PATCH",
            route = noticeRoute(noticeId),
            // Whether the notice has a file by now is for WordPress to say.
            body = CanonicalJson.encode(noticeFields(draft, textOptional = true)).toByteArray(Charsets.UTF_8),
            decode = ::noticeBoard,
        )

    suspend fun setNoticePinned(noticeId: String, pinned: Boolean): DecodedResponse<CongregationMessages> =
        authenticatedJson(
            method = "POST",
            route = "${noticeRoute(noticeId)}/pin",
            body = CanonicalJson.encode(linkedMapOf<String, Any?>("pinned" to pinned)).toByteArray(Charsets.UTF_8),
            decode = ::noticeBoard,
        )

    suspend fun turnOffNotice(noticeId: String): DecodedResponse<CongregationMessages> = authenticatedJson(
        method = "POST",
        route = "${noticeRoute(noticeId)}/turn-off",
        query = noticeBoardQuery,
        decode = ::noticeBoard,
    )

    /** [revision] is that of the notice the person added it to, so it never goes on one that is for others by now. */
    suspend fun addNoticeFile(noticeId: String, file: NoticeFile, revision: String?): DecodedResponse<CongregationMessages> =
        authenticatedJson(
            method = "POST",
            route = "${noticeRoute(noticeId)}/attachments",
            body = ByteArrayOutputStream(noticeFileRoom(file)).also { it.writeNoticeFile(file, revision) }.toByteArray(),
            expectedStatus = 201,
            decode = ::noticeBoard,
        )

    suspend fun removeNoticeFile(noticeId: String, fileId: String): DecodedResponse<CongregationMessages> =
        authenticatedJson(
            method = "DELETE",
            route = noticeFileRoute(noticeId, fileId),
            decode = ::noticeBoard,
        )

    /**
     * A notice's file, whole and of the type the notice says. The caller owns the returned bytes.
     * [forApproval]: the notice waits for approval, or was not approved. [first]: it goes before the
     * requests that still wait for their turn.
     */
    suspend fun noticeFile(
        noticeId: String,
        file: NoticeAttachment,
        forApproval: Boolean = false,
        first: Boolean = false,
    ): NoticeFileDownload {
        val response = authenticatedBinary(
            method = "GET",
            route = if (forApproval) noticeProposalRoute(noticeId, "attachments/${noticeFileId(file.id)}") else noticeFileRoute(noticeId, file.id),
            expectedStatus = 200,
            accept = file.mimeType,
            maxBytes = MAX_NOTICE_FILE_BYTES.toInt(),
            first = first,
        )
        val mediaType = response.contentType?.substringBefore(';')?.trim()?.lowercase(Locale.ROOT)
        if (mediaType != file.mimeType || response.body.size.toLong() != file.byteSize) {
            response.body.fill(0)
            throw ApiException(status = 502, code = "local_invalid_notice_file", message = "The file didn’t arrive whole. Try again.")
        }
        return NoticeFileDownload(noticeFileShareName(file), response.body)
    }

    /**
     * What waits for approval on the notice board: this person's own notices, or everybody's for
     * who approves. Asked only once GET /messages said [CongregationMessages.hasProposals]; anyone
     * else gets 403, and an older plugin answers 404 rest_no_route. Only what is read comes back,
     * not the answer it came from: none of it is ever kept on the phone.
     */
    suspend fun noticeProposals(): NoticeProposals =
        authenticatedJson(method = "GET", route = NOTICE_PROPOSALS_ROUTE, decode = JsonCodec::noticeProposals)

    /**
     * Sends a new notice, or with [noticeId] a change to that one, for approval. [id] is made on
     * the phone, and is the same when a try whose answer was lost is repeated: see
     * [NoticeProposalAttempt]. A change names the revision its form was opened on, from
     * [NoticeProposals.revisions], and without expiryDays keeps the end date. The pin is not
     * an elder's to set, so it is never sent. [NoticeDraft.revises] and the files go only when there
     * are any, because an older plugin refuses a key it does not know.
     */
    suspend fun proposeNotice(id: String, draft: NoticeDraft, noticeId: String? = null): NoticeProposals {
        require(id.matches(NOTICE_PROPOSAL_ID)) { "Invalid notice ID" }
        val hasFiles = draft.keptFiles.isNotEmpty() || draft.files.isNotEmpty()
        require(noticeId == null || !hasFiles) { "A change can’t bring a file." }
        val fields = noticeFields(
            draft.copy(isPinned = null, revision = draft.revision.takeIf { noticeId != null }),
            textOptional = noticeId != null || hasFiles,
        )
        fields["id"] = id
        // Always said, also when there is none: WordPress must not have to guess how long it stays up.
        fields["expiryDays"] = fields["expiryDays"]
        draft.revises?.let {
            require(it.matches(NOTICE_BOARD_ID)) { "Invalid notice ID" }
            fields["revises"] = it
        }
        if (noticeId != null) {
            require(noticeId.matches(NOTICE_BOARD_ID)) { "Invalid notice ID" }
            require(draft.revision != null) { "Missing notice revision" }
            fields["noticeId"] = noticeId
        } else {
            require(draft.isStanding || draft.expiryDays != null) { "Choose how many days the notice stays up." }
        }
        return authenticatedJson(
            method = "POST",
            route = NOTICE_PROPOSALS_ROUTE,
            body = noticeBody(fields, draft.files, draft.keptFiles),
            expectedStatus = 201,
            decode = JsonCodec::noticeProposals,
        )
    }

    /** Takes back one's own notice while it waits. Its text is still on this phone, to be put back in the form. */
    suspend fun withdrawNoticeProposal(id: String): NoticeProposals =
        authenticatedJson(method = "POST", route = noticeProposalRoute(id, "withdraw"), decode = JsonCodec::noticeProposals)

    /**
     * The Coordinator's or Secretary's answer. An approved notice, or change, is on the board from
     * then on: the answer here is only what still waits, so GET /messages is read again after it.
     * [reason] says why it was not approved, for its author; WordPress takes one only when
     * [NoticeProposals.reasonMaxChars] is there. An approval names the files that were shown with the
     * notice, [shownFiles], by their ids: WordPress refuses it when there is another one.
     */
    suspend fun decideNoticeProposal(
        id: String,
        approve: Boolean,
        reason: String? = null,
        shownFiles: List<String> = emptyList(),
    ): NoticeProposals {
        require(!approve || reason == null) { "An approval has no reason." }
        val body = when {
            reason != null -> mapOf("note" to reason)
            approve && shownFiles.isNotEmpty() -> mapOf("attachmentIds" to shownFiles)
            else -> null
        }
        return authenticatedJson(
            method = "POST",
            route = noticeProposalRoute(id, if (approve) "approve" else "decline"),
            body = body?.let { CanonicalJson.encode(it).toByteArray(Charsets.UTF_8) } ?: ByteArray(0),
            decode = JsonCodec::noticeProposals,
        )
    }

    private fun noticeProposalRoute(id: String, action: String): String {
        require(id.matches(NOTICE_BOARD_ID)) { "Invalid notice ID" }
        return "$NOTICE_PROPOSALS_ROUTE/$id/$action"
    }

    private fun noticeRoute(noticeId: String): String {
        require(noticeId.matches(NOTICE_BOARD_ID)) { "Invalid notice ID" }
        return "/clm-mobile/v1/messages/$noticeId"
    }

    private fun noticeFileRoute(noticeId: String, fileId: String): String =
        "${noticeRoute(noticeId)}/attachments/${noticeFileId(fileId)}"

    private fun noticeFileId(id: String): String = id.also { require(it.matches(NOTICE_BOARD_ID)) { "Invalid file ID" } }

    private fun noticeFields(draft: NoticeDraft, textOptional: Boolean): LinkedHashMap<String, Any?> {
        val title = draft.sentTitle
        require(title.isNotEmpty()) { "Write a title first." }
        require(title.codePointCount(0, title.length) <= MAX_CONGREGATION_MESSAGE_TITLE_CHARS) {
            "A title can be up to $MAX_CONGREGATION_MESSAGE_TITLE_CHARS characters."
        }
        val text = draft.sentBody
        require(textOptional || text.isNotEmpty()) { "Write the notice first." }
        require(text.codePointCount(0, text.length) <= MAX_CONGREGATION_MESSAGE_CHARS) {
            "A notice can be up to $MAX_CONGREGATION_MESSAGE_CHARS characters."
        }
        return linkedMapOf<String, Any?>(
            "title" to title,
            "body" to text,
            "category" to draft.category,
            "isStanding" to draft.isStanding,
            "audienceType" to draft.audienceType,
            "audienceGroupId" to draft.audienceGroupId.takeIf { draft.audienceType == "group" },
        ).also { fields ->
            draft.isPinned?.let { fields["isPinned"] = it }
            if (!draft.isStanding) draft.expiryDays?.let { fields["expiryDays"] = it.coerceIn(7, 365) }
            draft.revision?.let { fields["revision"] = it }
        }
    }

    /**
     * The request with its files written straight into it: as JSON strings, 11 MB of files
     * would be held in memory several times over. [kept] are the ids of files that WordPress has.
     */
    private fun noticeBody(fields: Map<String, Any?>, files: List<NoticeFile>, kept: List<String> = emptyList()): ByteArray {
        val json = CanonicalJson.encode(fields).toByteArray(Charsets.UTF_8)
        if (files.isEmpty() && kept.isEmpty()) return json
        val out = ByteArrayOutputStream(json.size + 32 + kept.size * 80 + files.sumOf(::noticeFileRoom))
        out.write(json, 0, json.size - 1)
        out.writeText(",\"attachments\":[")
        out.writeText(kept.joinToString(",") { CanonicalJson.encode(mapOf("id" to noticeFileId(it))) })
        files.forEachIndexed { index, file ->
            if (index > 0 || kept.isNotEmpty()) out.writeText(",")
            out.writeNoticeFile(file)
        }
        out.writeText("]}")
        return out.toByteArray()
    }

    private fun noticeFileRoom(file: NoticeFile): Int = file.bytes.size / 3 * 4 + file.fileName.length * 6 + 128

    private fun ByteArrayOutputStream.writeText(text: String) {
        val bytes = text.toByteArray(Charsets.UTF_8)
        write(bytes, 0, bytes.size)
    }

    private fun ByteArrayOutputStream.writeNoticeFile(file: NoticeFile, revision: String? = null) {
        writeText("{\"contentBase64\":\"")
        val encoded = Base64.getEncoder().encode(file.bytes)
        write(encoded, 0, encoded.size)
        writeText("\",\"fileName\":${CanonicalJson.encode(file.fileName)},\"mimeType\":${CanonicalJson.encode(file.mimeType)}")
        revision?.let { writeText(",\"revision\":${CanonicalJson.encode(it)}") }
        writeText("}")
    }

    /** People a connect link can be made for, and the recent links (Coordinator's or Secretary's phone). */
    suspend fun connectLinks(): ConnectLinkOverview = authenticatedJson(method = "GET", route = "/clm-mobile/v1/connect-links", decode = JsonCodec::connectLinkOverview)

    /**
     * Make one person's 24-hour, single-use connect link. The link must lead back to the site
     * this phone is connected to.
     *
     * [namesDevice] is for a plugin whose list says webCodes, true or false (0.1.230 and later):
     * it is told the device, {participantId, clientType: "android"}, and decides from the person
     * whether the link is a publisher's or an administrator's (which carries `m=a` and pairs in
     * administrator mode); the link must say what WordPress says it is. An older plugin refuses
     * that key, so it is sent the participant alone, and makes publisher links only.
     */
    suspend fun createConnectLink(participantId: String, namesDevice: Boolean): CreatedConnectLink {
        require(participantId.matches(CONNECT_LINK_ID_PATTERN)) { "Invalid participant ID" }
        val server = currentSession()?.server
        val created = if (namesDevice) {
            readCreated(
                authenticated(
                    method = "POST",
                    route = "/clm-mobile/v1/connect-links",
                    body = CanonicalJson.encode(
                        linkedMapOf<String, Any?>("participantId" to participantId, "clientType" to ANDROID_CLIENT_TYPE),
                    ).toByteArray(Charsets.UTF_8),
                    expectedStatus = 201,
                ),
                noun = "link",
                read = JsonCodec::createdAndroidLink,
            )
        } else {
            readCreated(
                authenticated(
                    method = "POST",
                    route = "/clm-mobile/v1/connect-links",
                    body = CanonicalJson.encode(linkedMapOf<String, Any?>("participantId" to participantId))
                        .toByteArray(Charsets.UTF_8),
                    expectedStatus = 201,
                ),
                noun = "link",
                read = JsonCodec::createdConnectLink,
            )
        }
        val details = try {
            PairingPayloadParser.fromConnectLink(created.url)
        } catch (_: IllegalArgumentException) {
            null
        }
        if (server == null || details == null || details.server != server) {
            revokeUnheldConnectLink(created.id)
            throw ConnectLinkNotShownException("The server returned a connect link for another website.")
        }
        // An administrator's link pairs in administrator mode and a publisher's never does: a link
        // that says otherwise than WordPress's answer is not shown under the wrong name.
        val expectedMode = if (created.kind == ConnectKind.ADMINISTRATOR) DeviceMode.ADMIN else DeviceMode.PARTICIPANT
        if (details.mode != expectedMode) {
            throw ConnectLinkNotShownException(unreadableAnswerMessage("link", revoked = revokeUnheldConnectLink(created.id)))
        }
        return created
    }

    /**
     * Make one person's 24-hour, single-use code for the iPhone/iPad web app (plugin 0.1.230), on
     * the same route as a link. Only sent when the overview said the site can serve the web app:
     * an older plugin refuses the extra key. WordPress decides from the person whether the code is
     * a publisher's or an administrator's; the web app tries both with it. The web app's address
     * must be on the site this phone is connected to.
     */
    suspend fun createWebCode(participantId: String): CreatedWebCode {
        require(participantId.matches(CONNECT_LINK_ID_PATTERN)) { "Invalid participant ID" }
        val server = currentSession()?.server
        val created = readCreated(
            authenticated(
                method = "POST",
                route = "/clm-mobile/v1/connect-links",
                body = CanonicalJson.encode(
                    linkedMapOf<String, Any?>("participantId" to participantId, "clientType" to WEB_CLIENT_TYPE),
                ).toByteArray(Charsets.UTF_8),
                expectedStatus = 201,
            ),
            noun = "code",
            read = JsonCodec::createdWebCode,
        )
        val site = server?.let(PairingPayloadParser::siteOf)
        if (site == null || PairingPayloadParser.siteOfWebApp(created.appUrl) != site) {
            revokeUnheldConnectLink(created.id)
            throw ConnectLinkNotShownException("The server returned a web app address for another website.")
        }
        return created
    }

    /**
     * WordPress's answer to a new link or code ([noun]), read by [read]. An answer this phone
     * can't read still made one, so it is revoked when the answer names it plainly, rather than
     * left live with nobody holding it, and the person is told in plain words.
     */
    private suspend fun <T : Any> readCreated(raw: String, noun: String, read: (String) -> T): T {
        val (made, fallbackId) = decodeJson {
            val parsed = try {
                read(raw)
            } catch (_: IllegalArgumentException) {
                null
            } catch (_: org.json.JSONException) {
                null
            }
            if (parsed != null) {
                parsed to null
            } else {
                null to JsonCodec.createdConnectIdOrNull(raw)
            }
        }
        if (made != null) return made
        val revoked = fallbackId?.let { revokeUnheldConnectLink(it) } == true
        throw ConnectLinkNotShownException(unreadableAnswerMessage(noun, revoked))
    }

    /** Why a new link or code ([noun]) isn't shown when WordPress's answer can't be used, and whether it was [revoked]. */
    private fun unreadableAnswerMessage(noun: String, revoked: Boolean): String =
        if (revoked) {
            "WordPress’s answer couldn’t be read, so the new $noun was revoked. Try again."
        } else {
            "WordPress’s answer couldn’t be read. If the new $noun is listed as waiting, revoke it, then try again."
        }

    /**
     * A link or code exists on the server already; don't leave it live with nobody holding it.
     * True once WordPress revoked it.
     */
    private suspend fun revokeUnheldConnectLink(id: String): Boolean = try {
        revokeConnectLink(id)
        true
    } catch (cancelled: kotlinx.coroutines.CancellationException) {
        throw cancelled
    } catch (_: Exception) {
        // It still expires by itself, and the list shows it for revoking.
        false
    }

    suspend fun revokeConnectLink(linkId: String): ConnectLinkOverview {
        require(linkId.matches(CONNECT_LINK_ID_PATTERN)) { "Invalid connect link ID" }
        return authenticatedJson(
                method = "POST",
                route = "/clm-mobile/v1/connect-links/$linkId/revoke",
                decode = JsonCodec::connectLinkOverview,
        )
    }

    /**
     * The background check: an unsigned read of a value that changes when the
     * showing messages change. It never touches the phone's credentials, so it
     * cannot spend or interrupt a one-use refresh token.
     */
    suspend fun messagesVersion(server: String): String {
        val response = request(
            MobileHttpRequest(
                url = "$server/messages/version",
                method = "GET",
                body = ByteArray(0),
                headers = emptyMap(),
            ),
        )
        return decodeJson {
            response.requireSuccess()
            JsonCodec.messagesVersion(response.body)
        }
    }

    suspend fun inbox(): InboxFeed = authenticatedJson(method = "GET", route = "/clm-mobile/v1/inbox", decode = JsonCodec::inboxFeed)

    suspend fun markInboxRead(notificationId: String): InboxFeed {
        require(notificationId.matches(Regex("[A-Za-z0-9:_-]{1,128}"))) { "Invalid notification ID" }
        return authenticatedJson(
                method = "POST",
                route = "/clm-mobile/v1/inbox/$notificationId/read",
                body = "{}".toByteArray(Charsets.UTF_8),
                decode = JsonCodec::inboxFeed,
        )
    }

    suspend fun markAllInboxRead(): InboxFeed = authenticatedJson(
            method = "POST",
            route = "/clm-mobile/v1/inbox/read-all",
            body = "{}".toByteArray(Charsets.UTF_8),
            decode = JsonCodec::inboxFeed,
    )

    /**
     * Background inbox check: unsigned POST with only the per-device opaque token,
     * so checking for new updates never spends a one-use refresh token.
     */
    suspend fun inboxVersion(server: String, token: String): String {
        require(token.matches(Regex("[0-9a-f]{64}"))) { "Invalid inbox version token" }
        val response = request(
            MobileHttpRequest(
                url = "$server/inbox/version",
                method = "POST",
                body = CanonicalJson.encode(linkedMapOf<String, Any?>("token" to token))
                    .toByteArray(Charsets.UTF_8),
                headers = mapOf("Content-Type" to "application/json"),
            ),
        )
        return decodeJson {
            response.requireSuccess()
            JsonCodec.inboxVersion(response.body)
        }
    }

    /** The site's push key, and whether it still has this phone's push address. */
    suspend fun pushSubscriptionStatus(): PushSubscriptionStatus = authenticatedJson(
        method = "GET",
        route = "/clm-mobile/v1/web-push/subscription",
        decode = JsonCodec::pushSubscriptionStatus,
    )

    suspend fun savePushSubscription(input: PushSubscriptionInput): PushSubscriptionStatus = authenticatedJson(
        method = "PUT",
        route = "/clm-mobile/v1/web-push/subscription",
        body = CanonicalJson.encode(JsonCodec.pushSubscriptionBody(input)).toByteArray(Charsets.UTF_8),
        decode = JsonCodec::pushSubscriptionStatus,
    )

    suspend fun deletePushSubscription() {
        authenticated(method = "DELETE", route = "/clm-mobile/v1/web-push/subscription")
    }

    suspend fun selfReports(): SelfReportOverview = authenticatedJson(method = "GET", route = "/clm-mobile/v1/reports", decode = JsonCodec::selfReportOverview)

    suspend fun submitSelfReport(input: SelfReportInput): SelfReportOverview {
        require(input.month in 1..12) { "Invalid report month" }
        require(input.year in 2000..2200) { "Invalid report year" }
        require(input.bibleStudies in 0..999) { "Bible studies must be between 0 and 999." }
        return authenticatedJson(
                method = "PUT",
                route = "/clm-mobile/v1/reports",
                body = CanonicalJson.encode(
                    linkedMapOf<String, Any?>(
                        "participantId" to input.participantId,
                        "month" to input.month,
                        "year" to input.year,
                        "sharedInMinistry" to input.sharedInMinistry,
                        "bibleStudies" to input.bibleStudies,
                        "auxiliaryPioneer" to input.auxiliaryPioneer,
                        "hours" to input.hours,
                        "remarks" to input.remarks,
                    ).also { body ->
                        // Only from a form with the box: without the key WordPress keeps the credit hours it has.
                        input.credit?.let { body["creditHours"] = it.hours }
                    },
                ).toByteArray(Charsets.UTF_8),
                decode = JsonCodec::selfReportOverview,
        )
    }

    /**
     * The phone's own publisher's hours for one service year (plugin 0.1.240; older ones
     * answer 404), or null when WordPress says he has no log. [serviceYear] null asks for the
     * current one.
     *
     * [auxiliary] asks with auxiliary=1 for an auxiliary pioneer's months (plugin 0.1.269): set
     * only when GET /me said pioneerHoursAuxiliary. Without it WordPress answers as it always
     * did, so a regular pioneer's request is unchanged. [totals] asks with totals=1 for a special
     * pioneer's or field missionary's log without a goal, only when GET /me said pioneerHoursTotals.
     */
    suspend fun pioneerHours(
        serviceYear: Int? = null,
        auxiliary: Boolean = false,
        totals: Boolean = false,
    ): PioneerHoursYear? {
        require(serviceYear == null || serviceYear in 2001..2200) { "Invalid service year" }
        val query = linkedMapOf<String, String>()
        serviceYear?.let { query["serviceYear"] = it.toString() }
        if (auxiliary) query["auxiliary"] = "1"
        if (totals && !auxiliary) query["totals"] = "1"
        return authenticatedJson(
            method = "GET",
            route = "/clm-mobile/v1/pioneer-hours",
            query = query,
            decode = JsonCodec::pioneerHours,
        )
    }

    /** Save one day of pioneer hours. A day has one entry, so this replaces what it held. */
    suspend fun savePioneerHours(input: PioneerHoursInput): PioneerHoursChange {
        require(input.minutes in 0..MAX_PIONEER_DAY_MINUTES && input.creditMinutes in 0..MAX_PIONEER_DAY_MINUTES) {
            "Invalid pioneer hours"
        }
        require(input.minutes + input.creditMinutes > 0) { "Enter the hours or the credit hours for this day." }
        require(input.note.codePointCount(0, input.note.length) <= MAX_PIONEER_HOURS_NOTE_CODE_POINTS) {
            "The note can be at most $MAX_PIONEER_HOURS_NOTE_CODE_POINTS characters."
        }
        // Credit time names its approved assignment; a day without credit time names none.
        require(input.creditMinutes == 0 || input.creditKind != null) { "Choose the assignment for the credit hours." }
        require(input.creditMinutes > 0 || input.creditKind == null) { "Invalid pioneer credit assignment" }
        require(input.creditKind == null || PIONEER_CREDIT_KIND_PATTERN.matches(input.creditKind)) {
            "Invalid pioneer credit assignment"
        }
        val date = input.date.toString()
        return authenticatedJson(
                method = "PUT",
                route = "/clm-mobile/v1/pioneer-hours/$date",
                body = CanonicalJson.encode(
                    linkedMapOf<String, Any?>(
                        "minutes" to input.minutes,
                        "creditMinutes" to input.creditMinutes,
                        "creditKind" to input.creditKind,
                        "note" to input.note,
                    ),
                ).toByteArray(Charsets.UTF_8),
                decode = JsonCodec::pioneerHoursChange,
        )
    }

    /** Remove one day of pioneer hours. A day that holds none answers the same way. */
    suspend fun deletePioneerHours(day: LocalDate): PioneerHoursChange {
        val date = day.toString()
        return authenticatedJson(method = "DELETE", route = "/clm-mobile/v1/pioneer-hours/$date", decode = JsonCodec::pioneerHoursChange)
    }

    /**
     * Carry leftover partial minutes from [year]/[month] to the 1st of the next month.
     * [separateCredit] says the report has a box for credit hours, so only time in the ministry
     * is counted; it is sent only then, as an older plugin refuses the key.
     */
    suspend fun carryForwardPioneerHours(year: Int, month: Int, separateCredit: Boolean = false): PioneerHoursCarryForward {
        require(year in 2000..2200 && month in 1..12) { "Invalid carry-forward month" }
        val body = linkedMapOf<String, Any?>("year" to year, "month" to month)
        if (separateCredit) body["separateCredit"] = true
        return JsonCodec.pioneerHoursCarryForward(
            authenticated(
                method = "POST",
                route = "/clm-mobile/v1/pioneer-hours/carry-forward",
                body = CanonicalJson.encode(body).toByteArray(Charsets.UTF_8),
            ),
        )
    }

    /**
     * Save the monthly goal an auxiliary pioneer chose for an approved month (plugin 0.1.269):
     * one of the hours WordPress offers in monthGoalOptions, 30 or 15.
     */
    suspend fun savePioneerHoursGoal(year: Int, month: Int, goalHours: Int): PioneerHoursChange {
        require(year in 2000..2200 && month in 1..12) { "Invalid pioneer month" }
        require(goalHours in 1..744) { "Invalid pioneer month goal" }
        val period = "%04d-%02d".format(Locale.US, year, month)
        return authenticatedJson(
            method = "PUT",
            route = "/clm-mobile/v1/pioneer-hours/goal/$period",
            body = CanonicalJson.encode(
                linkedMapOf<String, Any?>(
                    "goalHours" to goalHours,
                ),
            ).toByteArray(Charsets.UTF_8),
            decode = JsonCodec::pioneerHoursChange,
        )
    }

    /**
     * Whether this phone's publisher may apply for auxiliary pioneer service, for which
     * months, and the applications he sent (plugin 0.1.240; older ones answer 404).
     */
    suspend fun auxiliaryPioneerForm(): AuxiliaryPioneerForm = authenticatedJson(method = "GET", route = "/clm-mobile/v1/auxiliary-pioneer", decode = JsonCodec::auxiliaryPioneerForm)

    /**
     * Send an application for one month. The publisher ticked the declaration on the form;
     * WordPress refuses an application without it.
     */
    suspend fun applyAuxiliaryPioneer(year: Int, month: Int, continuous: Boolean): AuxiliaryPioneerForm {
        require(year in 2000..2200 && month in 1..12) { "Invalid application month" }
        return authenticatedJson(
                method = "POST",
                route = "/clm-mobile/v1/auxiliary-pioneer",
                body = CanonicalJson.encode(
                    linkedMapOf<String, Any?>(
                        "year" to year,
                        "month" to month,
                        "continuous" to continuous,
                        "declared" to true,
                    ),
                ).toByteArray(Charsets.UTF_8),
                decode = JsonCodec::auxiliaryPioneerForm,
        )
    }

    /** Take back an application that is still waiting for an answer. */
    suspend fun withdrawAuxiliaryPioneer(applicationId: String): AuxiliaryPioneerForm {
        require(applicationId.matches(AUXILIARY_PIONEER_ID_PATTERN)) { "Invalid application ID" }
        return authenticatedJson(method = "POST", route = "/clm-mobile/v1/auxiliary-pioneer/$applicationId/withdraw", decode = JsonCodec::auxiliaryPioneerForm)
    }

    /**
     * More > Requests on the Coordinator's, the Secretary's or the Service Overseer's
     * administrator phone: the applications waiting for an answer and those answered lately.
     */
    suspend fun auxiliaryPioneerApplications(): AuxiliaryPioneerApplications = authenticatedJson(method = "GET", route = "/clm-mobile/v1/auxiliary-pioneer/applications", decode = JsonCodec::auxiliaryPioneerApplications)

    /** Approve an application, or answer that it is not approved. */
    suspend fun decideAuxiliaryPioneer(applicationId: String, approve: Boolean): AuxiliaryPioneerDecision {
        require(applicationId.matches(AUXILIARY_PIONEER_ID_PATTERN)) { "Invalid application ID" }
        val answer = if (approve) "approve" else "decline"
        return authenticatedJson(
                method = "POST",
                route = "/clm-mobile/v1/auxiliary-pioneer/applications/$applicationId/$answer",
                decode = JsonCodec::auxiliaryPioneerDecision,
        )
    }

    suspend fun territoryRequests(): TerritoryRequestList = authenticatedJson(
            method = "GET",
            route = "/clm-mobile/v1/territory-requests",
            decode = JsonCodec::territoryRequestList,
    )

    suspend fun requestTerritory(request: TerritoryRequestInput): TerritoryRequest {
        request.territoryId?.let { JsonCodec.validateTerritoryId(it, "territory ID") }
        require(request.groupId > 0) { "Invalid request group ID" }
        require(request.note.length <= 500) { "Request note is too long" }
        return authenticatedJson(
                method = "POST",
                route = "/clm-mobile/v1/territory-requests",
                body = CanonicalJson.encode(
                    mapOf(
                        "territoryId" to request.territoryId,
                        "groupId" to request.groupId,
                        "note" to request.note,
                    ),
                ).toByteArray(Charsets.UTF_8),
                decode = JsonCodec::createdTerritoryRequest,
        )
    }

    suspend fun completeTerritory(request: TerritoryCompletionInput): CompletedTerritoryAssignment {
        val id = JsonCodec.validateTerritoryId(request.territoryId, "territory ID")
        return authenticatedJson(
                method = "POST",
                route = "/clm-mobile/v1/territory-cards/$id/complete",
                body = CanonicalJson.encode(
                    mapOf("dateCompleted" to request.dateCompleted),
                ).toByteArray(Charsets.UTF_8),
                decode = JsonCodec::completedTerritoryAssignment,
        )
    }

    suspend fun approveTerritoryRequest(request: TerritoryApprovalInput): ApprovedTerritoryAssignment {
        val id = JsonCodec.validateTerritoryId(request.requestId, "request ID")
        require(request.assigneeType in setOf("group", "circuit_overseer")) {
            "Invalid assignee type"
        }
        if (request.assigneeType == "circuit_overseer") {
            require(!request.circuitOverseerName.isNullOrBlank() && request.circuitOverseerName.length <= 190) {
                "A circuit overseer name is required"
            }
        }
        return authenticatedJson(
                method = "POST",
                route = "/clm-mobile/v1/territory-requests/$id/approve",
                body = CanonicalJson.encode(
                    linkedMapOf<String, Any?>(
                        "assigneeType" to request.assigneeType,
                        "dateAssigned" to request.dateAssigned,
                    ).apply {
                        // The server rejects a group approval that carries the
                        // field at all, even as null.
                        if (request.assigneeType == "circuit_overseer") {
                            put("circuitOverseerName", request.circuitOverseerName)
                        }
                    },
                ).toByteArray(Charsets.UTF_8),
                decode = JsonCodec::approvedTerritoryAssignment,
        )
    }

    suspend fun declineTerritoryRequest(requestId: String) {
        val id = JsonCodec.validateTerritoryId(requestId, "request ID")
        authenticated(
            method = "POST",
            route = "/clm-mobile/v1/territory-requests/$id/decline",
        )
    }

    /**
     * A territory servant's tools: every card and who has it, the requests and the S-13 years.
     * Null on a phone that is not a territory servant's. Uses the scopes every phone has;
     * WordPress checks the territory servant tick again on every request.
     */
    suspend fun territoryServant(): TerritoryServantState? = authenticatedJson(
            method = "GET",
            route = "/clm-mobile/v1/territory-servant",
            decode = JsonCodec::territoryServant,
    )

    /** One card as a territory servant sees it: the same details as [territoryCard]. */
    suspend fun territoryServantCard(territoryId: String): TerritoryCardDetail {
        val id = JsonCodec.validateTerritoryId(territoryId, "territory ID")
        return authenticatedJson(
                method = "GET",
                route = "/clm-mobile/v1/territory-servant/cards/$id",
                decode = JsonCodec::territoryCard,
        )
    }

    /** Give a card out to its group, an active publisher, or the circuit overseer. */
    suspend fun giveOutTerritoryCard(input: TerritoryIssueInput): ApprovedTerritoryAssignment {
        val id = JsonCodec.validateTerritoryId(input.territoryId, "territory ID")
        val circuitOverseerName = checkedTerritoryAssignee(input.assigneeType, input.circuitOverseerName)
        val participantId = if (input.assigneeType == "publisher") {
            JsonCodec.validateTerritoryId(input.participantId.orEmpty(), "publisher ID")
        } else {
            null
        }
        val dateAssigned = input.dateAssigned?.let(::checkedTerritoryDate)
        // Keys WordPress leaves to itself are left out, never sent as null.
        return authenticatedJson(
                method = "POST",
                route = "/clm-mobile/v1/territory-servant/cards/$id/issue",
                body = CanonicalJson.encode(
                    listOfNotNull(
                        "assigneeType" to input.assigneeType,
                        circuitOverseerName?.let { "circuitOverseerName" to it },
                        participantId?.let { "participantId" to it },
                        dateAssigned?.let { "dateAssigned" to it },
                    ).toMap(),
                ).toByteArray(Charsets.UTF_8),
                decode = JsonCodec::approvedTerritoryAssignment,
        )
    }

    /** Mark a card returned, whoever has it. The date is always sent, never left to WordPress. */
    suspend fun returnTerritoryCard(input: TerritoryReturnInput): CompletedTerritoryAssignment {
        val id = JsonCodec.validateTerritoryId(input.territoryId, "territory ID")
        val dateCompleted = checkedTerritoryDate(input.dateCompleted)
        return authenticatedJson(
                method = "POST",
                route = "/clm-mobile/v1/territory-servant/cards/$id/return",
                body = CanonicalJson.encode(mapOf("dateCompleted" to dateCompleted)).toByteArray(Charsets.UTF_8),
                decode = JsonCodec::completedTerritoryAssignment,
        )
    }

    /**
     * Approve a request as territory servant. A request that names no card needs
     * [TerritoryServantApprovalInput.territoryId]; one that names its card must not send it.
     */
    suspend fun approveTerritoryRequestAsServant(input: TerritoryServantApprovalInput): ApprovedTerritoryAssignment {
        val id = JsonCodec.validateTerritoryId(input.requestId, "request ID")
        val circuitOverseerName = checkedTerritoryAssignee(input.assigneeType, input.circuitOverseerName)
        val participantId = if (input.assigneeType == "publisher") {
            JsonCodec.validateTerritoryId(input.participantId.orEmpty(), "publisher ID")
        } else {
            null
        }
        val dateAssigned = input.dateAssigned?.let(::checkedTerritoryDate)
        val territoryId = input.territoryId?.let { JsonCodec.validateTerritoryId(it, "territory ID") }
        return authenticatedJson(
                method = "POST",
                route = "/clm-mobile/v1/territory-servant/requests/$id/approve",
                body = CanonicalJson.encode(
                    listOfNotNull(
                        "assigneeType" to input.assigneeType,
                        circuitOverseerName?.let { "circuitOverseerName" to it },
                        participantId?.let { "participantId" to it },
                        dateAssigned?.let { "dateAssigned" to it },
                        territoryId?.let { "territoryId" to it },
                    ).toMap(),
                ).toByteArray(Charsets.UTF_8),
                decode = JsonCodec::approvedTerritoryAssignment,
        )
    }

    /** Open personal territory cards and requests for an active publisher. */
    suspend fun personalTerritories(): PersonalTerritoriesState = authenticatedJson(
        method = "GET",
        route = "/clm-mobile/v1/my-territories",
        decode = JsonCodec::personalTerritories,
    )

    /** The public witnessing shifts this publisher may book, and their own. */
    suspend fun publicWitnessing(): PublicWitnessingBundle = authenticatedJson(
        method = "GET",
        route = "/clm-mobile/v1/public-witnessing",
        decode = JsonCodec::publicWitnessing,
    )

    /** Book a place on a shift. [awayConfirmed]: the publisher said yes to booking during their away dates. */
    suspend fun bookWitnessingShift(key: WitnessingShiftKey, awayConfirmed: Boolean): PublicWitnessingShift? =
        changeWitnessingShift(
            key = key,
            action = "book",
            body = if (awayConfirmed) mapOf("date" to key.date, "awayConfirmed" to true) else mapOf("date" to key.date),
        )

    /** Cancel this publisher's own booking. */
    suspend fun cancelWitnessingShift(key: WitnessingShiftKey): PublicWitnessingShift? =
        changeWitnessingShift(key = key, action = "cancel", body = mapOf("date" to key.date))

    private suspend fun changeWitnessingShift(
        key: WitnessingShiftKey,
        action: String,
        body: Map<String, Any>,
    ): PublicWitnessingShift? {
        val shiftId = JsonCodec.checkedRecordId(key.shiftId, "shift")
        return authenticatedJson(
            method = "POST",
            route = "/clm-mobile/v1/public-witnessing/shifts/$shiftId/$action",
            body = CanonicalJson.encode(body).toByteArray(Charsets.UTF_8),
            decode = JsonCodec::witnessingShiftAnswer,
        )
    }

    // ---- Maintenance task cards (plugin 0.1.346) --------------------------------------

    suspend fun maintenanceOverview(): MaintenanceOverview = authenticatedJson(
        method = "GET",
        route = "/clm-mobile/v1/maintenance",
        decode = JsonCodec::maintenanceOverview,
    )

    suspend fun maintenanceCandidates(assignmentId: String? = null): List<MaintenancePerson> = authenticatedJson(
        method = "GET",
        route = "/clm-mobile/v1/maintenance/candidates",
        query = if (assignmentId.isNullOrBlank()) emptyMap() else linkedMapOf("assignmentId" to JsonCodec.checkedRecordId(assignmentId, "assignment")),
        decode = JsonCodec::maintenanceCandidates,
    )

    suspend fun createMaintenanceAssignment(
        cardId: String,
        mainAssigneeId: String,
        helperIds: List<String>,
        dueDate: String?,
        scheduledMonth: String?,
        instructionsNote: String,
        congregationId: Int? = null,
    ): MaintenanceAssignment {
        val payload = linkedMapOf<String, Any?>(
            "cardId" to JsonCodec.checkedRecordId(cardId, "card"),
            "congregationId" to congregationId,
            "mainAssigneeId" to if (congregationId != null && congregationId > 0) "" else JsonCodec.checkedRecordId(mainAssigneeId, "main assignee"),
            "helperIds" to if (congregationId != null && congregationId > 0) emptyList() else helperIds.map { JsonCodec.checkedRecordId(it, "helper") },
            "dueDate" to dueDate,
            "scheduledMonth" to scheduledMonth,
            "instructionsNote" to instructionsNote,
        )
        return authenticatedJson(
            method = "POST",
            route = "/clm-mobile/v1/maintenance/assignments",
            body = CanonicalJson.encode(payload).toByteArray(Charsets.UTF_8),
            decode = JsonCodec::maintenanceAssignment,
        )
    }

    suspend fun updateMaintenanceChecklist(assignmentId: String, itemId: String, status: String): MaintenanceAssignment {
        val id = JsonCodec.checkedRecordId(assignmentId, "assignment")
        val body = linkedMapOf<String, Any?>(
            "itemId" to itemId,
            "status" to status,
        )
        return authenticatedJson(
            method = "POST",
            route = "/clm-mobile/v1/maintenance/assignments/$id/checklist",
            body = CanonicalJson.encode(body).toByteArray(Charsets.UTF_8),
            decode = JsonCodec::maintenanceAssignment,
        )
    }

    /** [rowVersion] is the version that was shown: WordPress refuses (409) when there is a newer one. */
    suspend fun completeMaintenanceAssignment(
        assignmentId: String,
        completedDate: String,
        durationMinutes: Int?,
        volunteerCount: Int?,
        repairNotes: String,
        rowVersion: Int,
    ): MaintenanceAssignment {
        val id = JsonCodec.checkedRecordId(assignmentId, "assignment")
        val body = linkedMapOf<String, Any?>(
            "completedDate" to completedDate,
            "durationMinutes" to durationMinutes,
            "volunteerCount" to volunteerCount,
            "repairNotes" to repairNotes,
            "rowVersion" to rowVersion,
        )
        return authenticatedJson(
            method = "POST",
            route = "/clm-mobile/v1/maintenance/assignments/$id/complete",
            body = CanonicalJson.encode(body).toByteArray(Charsets.UTF_8),
            decode = JsonCodec::maintenanceAssignment,
        )
    }

    suspend fun recordMaintenanceAssignment(assignmentId: String): MaintenanceAssignment {
        val id = JsonCodec.checkedRecordId(assignmentId, "assignment")
        return authenticatedJson(
            method = "POST",
            route = "/clm-mobile/v1/maintenance/assignments/$id/record",
            body = CanonicalJson.encode(emptyMap<String, Any?>()).toByteArray(Charsets.UTF_8),
            decode = JsonCodec::maintenanceAssignment,
        )
    }

    /** A manager takes a card back from its team. [rowVersion] is as for a completion. */
    suspend fun cancelMaintenanceAssignment(assignmentId: String, rowVersion: Int): MaintenanceAssignment {
        val id = JsonCodec.checkedRecordId(assignmentId, "assignment")
        return authenticatedJson(
            method = "POST",
            route = "/clm-mobile/v1/maintenance/assignments/$id/cancel",
            body = CanonicalJson.encode(mapOf("rowVersion" to rowVersion)).toByteArray(Charsets.UTF_8),
            decode = JsonCodec::maintenanceAssignment,
        )
    }

    /**
     * A manager skips one planned month of a card, so it leaves the Due list. [rowVersion] is
     * the card's revision as shown; the lists are read again after it.
     */
    suspend fun skipMaintenanceMonth(cardId: String, month: String, rowVersion: Int?) {
        val id = JsonCodec.checkedRecordId(cardId, "card")
        val body = linkedMapOf<String, Any?>("month" to JsonCodec.checkedMaintenanceMonth(month))
        if (rowVersion != null) body["rowVersion"] = rowVersion
        authenticatedJson(
            method = "POST",
            route = "/clm-mobile/v1/maintenance/cards/$id/skip-month",
            body = CanonicalJson.encode(body).toByteArray(Charsets.UTF_8),
            decode = { },
        )
    }

    suspend fun createMaintenanceHelperRequest(
        assignmentId: String,
        requestedParticipantIds: List<String>,
        note: String,
    ): MaintenanceAssignment {
        val id = JsonCodec.checkedRecordId(assignmentId, "assignment")
        val body = linkedMapOf<String, Any?>(
            "requestedParticipantIds" to requestedParticipantIds.map { JsonCodec.checkedRecordId(it, "helper") },
            "note" to note,
        )
        return authenticatedJson(
            method = "POST",
            route = "/clm-mobile/v1/maintenance/assignments/$id/helper-requests",
            body = CanonicalJson.encode(body).toByteArray(Charsets.UTF_8),
            decode = JsonCodec::maintenanceAssignment,
        )
    }

    suspend fun handleMaintenanceHelperRequest(
        requestId: String,
        decision: String,
        addHelperIds: List<String>,
    ): MaintenanceAssignment {
        val id = JsonCodec.checkedRecordId(requestId, "helper request")
        val body = linkedMapOf<String, Any?>(
            "decision" to decision,
            "addHelperIds" to addHelperIds.map { JsonCodec.checkedRecordId(it, "helper") },
        )
        return authenticatedJson(
            method = "POST",
            route = "/clm-mobile/v1/maintenance/helper-requests/$id/handle",
            body = CanonicalJson.encode(body).toByteArray(Charsets.UTF_8),
            decode = JsonCodec::maintenanceAssignment,
        )
    }

    suspend fun maintenanceAssignmentPdf(assignmentId: String): MaintenancePdf {
        val id = JsonCodec.checkedRecordId(assignmentId, "assignment")
        val response = authenticatedPdf(
            route = "/clm-mobile/v1/maintenance/assignments/$id/pdf",
            query = emptyMap(),
            invalidMessage = "The server did not send a valid PDF.",
        )
        return MaintenancePdf(
            bytes = response.body,
            fileName = reportFileNameFromDisposition(response.contentDisposition, "clm-task-card.pdf"),
        )
    }

    suspend fun maintenanceCardPdf(cardId: String): MaintenancePdf {
        val id = JsonCodec.checkedRecordId(cardId, "card")
        val response = authenticatedPdf(
            route = "/clm-mobile/v1/maintenance/cards/$id/pdf",
            query = emptyMap(),
            invalidMessage = "The server did not send a valid PDF.",
            asStored = true,
        )
        return MaintenancePdf(
            bytes = response.body,
            fileName = reportFileNameFromDisposition(response.contentDisposition, "clm-task-card-original.pdf"),
        )
    }

    suspend fun maintenanceYearlySchedulePdf(year: Int? = null): MaintenancePdf {
        val response = authenticatedPdf(
            route = "/clm-mobile/v1/maintenance/yearly-schedule/pdf",
            query = if (year == null) emptyMap() else linkedMapOf("year" to year.toString()),
            invalidMessage = "The server did not send a valid PDF.",
        )
        return MaintenancePdf(
            bytes = response.body,
            fileName = reportFileNameFromDisposition(response.contentDisposition, "clm-maintenance-schedule.pdf"),
        )
    }

    /** Minimized S-12 detail for one open personal territory card. */
    suspend fun personalTerritoryCard(territoryId: String): TerritoryCardDetail {
        val id = JsonCodec.validateTerritoryId(territoryId, "territory ID")
        return authenticatedJson(
            method = "GET",
            route = "/clm-mobile/v1/my-territories/$id",
            decode = JsonCodec::territoryCard,
        )
    }

    /** Self-return an open personal territory card. */
    suspend fun returnPersonalTerritoryCard(territoryId: String, dateCompleted: String): CompletedTerritoryAssignment {
        val id = JsonCodec.validateTerritoryId(territoryId, "territory ID")
        val date = checkedTerritoryDate(dateCompleted)
        return authenticatedJson(
            method = "POST",
            route = "/clm-mobile/v1/my-territories/$id/return",
            body = CanonicalJson.encode(mapOf("dateCompleted" to date)).toByteArray(Charsets.UTF_8),
            decode = JsonCodec::completedTerritoryAssignment,
        )
    }

    /** Request a personal territory card as an active publisher. */
    suspend fun requestPersonalTerritory(note: String?): TerritoryRequest {
        val trimmed = note?.trim().orEmpty()
        require(trimmed.codePointCount(0, trimmed.length) <= 240 && trimmed.none { Character.isISOControl(it.code) }) {
            "Enter a shorter note without control characters."
        }
        return authenticatedJson(
            method = "POST",
            route = "/clm-mobile/v1/my-territories/requests",
            body = CanonicalJson.encode(
                listOfNotNull(trimmed.takeIf(String::isNotEmpty)?.let { "note" to it }).toMap(),
            ).toByteArray(Charsets.UTF_8),
            decode = JsonCodec::createdTerritoryRequest,
        )
    }

    /** Decline a request as territory servant. Like [declineTerritoryRequest], it sends no body. */
    suspend fun declineTerritoryRequestAsServant(requestId: String): TerritoryRequest {
        val id = JsonCodec.validateTerritoryId(requestId, "request ID")
        return authenticatedJson(
                method = "POST",
                route = "/clm-mobile/v1/territory-servant/requests/$id/decline",
                decode = JsonCodec::declinedTerritoryRequest,
        )
    }

    /**
     * One service year's S-13 territory record as a PDF, the one WordPress's own territory
     * record export makes. For a territory servant's phone.
     */
    suspend fun territoryRecordPdf(serviceYear: Int): TerritoryRecordPdf {
        require(serviceYear in 2000..2200) { "Invalid service year" }
        val response = authenticatedPdf(
            route = "/clm-mobile/v1/territory-servant/record",
            query = linkedMapOf("serviceYear" to serviceYear.toString()),
            invalidMessage = "The server did not send a valid PDF.",
        )
        // The record owns the response bytes from here; the caller wipes them once staged.
        return TerritoryRecordPdf(
            fileName = reportFileNameFromDisposition(
                response.contentDisposition,
                territoryRecordFileName(serviceYear),
            ),
            bytes = response.body,
        )
    }

    /** The circuit overseer's name to send, or null for a group or publisher; anything else is refused before sending. */
    private fun checkedTerritoryAssignee(assigneeType: String, circuitOverseerName: String?): String? {
        require(assigneeType in setOf("group", "publisher", "circuit_overseer")) { "Invalid assignee type" }
        if (assigneeType != "circuit_overseer") return null
        val name = circuitOverseerName?.trim().orEmpty()
        // territory_assignments.overseer_name is varchar(190).
        require(name.isNotEmpty() && name.codePointCount(0, name.length) <= 190 && name.none { Character.isISOControl(it.code) }) {
            "A circuit overseer name is required"
        }
        return name
    }

    private fun checkedTerritoryDate(value: String): String {
        val date = runCatching { LocalDate.parse(value) }.getOrNull()
        require(date != null && date.toString() == value) { "Enter the date as YYYY-MM-DD." }
        return value
    }

    suspend fun directory(): Directory = authenticatedJson(
            method = "GET",
            route = "/clm-mobile/v1/participants",
            decode = JsonCodec::directory,
    )

    suspend fun emergencyFamilies(): EmergencyOverview = authenticatedJson(
            method = "GET",
            route = "/clm-mobile/v1/emergency-families",
            decode = JsonCodec::emergencyOverview,
    )

    /** One family's contacts, read-only; WordPress audits every read. */
    suspend fun emergencyContacts(familyId: String): EmergencyContacts {
        JsonCodec.validateEmergencyFamilyId(familyId)
        return authenticatedJson(
                method = "GET",
                route = "/clm-mobile/v1/emergency-families/$familyId/contacts",
            ) { raw ->
            JsonCodec.emergencyContacts(raw,
            expectedFamilyId = familyId,)
        }
    }

    suspend fun emergencyParticipants(): List<EmergencyParticipantOption> =
        authenticatedJson(
                method = "GET",
                route = "/clm-mobile/v1/emergency-participants",
                decode = JsonCodec::emergencyParticipants,
        )

    suspend fun emergencyFamilyDetail(familyId: String): EmergencyFamilyDetail {
        JsonCodec.validateEmergencyFamilyId(familyId)
        return authenticatedJson(
                method = "GET",
                route = "/clm-mobile/v1/emergency-families/$familyId",
                decode = JsonCodec::emergencyFamilyDetail,
        )
    }

    suspend fun createEmergencyFamily(input: EmergencyFamilyWriteRequest): EmergencyFamilyDetail =
        authenticatedJson(
                method = "POST",
                route = "/clm-mobile/v1/emergency-families",
                body = JsonCodec.encodeEmergencyFamilyWrite(input).toByteArray(Charsets.UTF_8),
                decode = JsonCodec::emergencyFamilyDetail,
        )

    suspend fun updateEmergencyFamily(familyId: String, input: EmergencyFamilyWriteRequest): EmergencyFamilyDetail {
        JsonCodec.validateEmergencyFamilyId(familyId)
        return authenticatedJson(
                method = "PATCH",
                route = "/clm-mobile/v1/emergency-families/$familyId",
                body = JsonCodec.encodeEmergencyFamilyWrite(input).toByteArray(Charsets.UTF_8),
                decode = JsonCodec::emergencyFamilyDetail,
        )
    }

    suspend fun deleteEmergencyFamily(familyId: String) {
        JsonCodec.validateEmergencyFamilyId(familyId)
        authenticated(
            method = "POST",
            route = "/clm-mobile/v1/emergency-families/$familyId/delete",
            body = "{}".toByteArray(Charsets.UTF_8),
        )
    }

    // ---- Families (plugin 0.1.336+): never a family's emergency information or invitations ----

    suspend fun families(): FamilyList = authenticatedJson(
            method = "GET",
            route = "/clm-mobile/v1/families",
            decode = JsonCodec::families,
    )

    suspend fun family(familyId: String): Family {
        JsonCodec.validateEmergencyFamilyId(familyId)
        return authenticatedJson(
                method = "GET",
                route = "/clm-mobile/v1/families/$familyId",
                decode = JsonCodec::family,
        )
    }

    suspend fun createFamily(input: EmergencyFamilyWriteRequest): Family =
        authenticatedJson(
                method = "POST",
                route = "/clm-mobile/v1/families",
                body = JsonCodec.encodeEmergencyFamilyWrite(input).toByteArray(Charsets.UTF_8),
                decode = JsonCodec::family,
        )

    suspend fun updateFamily(familyId: String, input: EmergencyFamilyWriteRequest): Family {
        JsonCodec.validateEmergencyFamilyId(familyId)
        return authenticatedJson(
                method = "PATCH",
                route = "/clm-mobile/v1/families/$familyId",
                body = JsonCodec.encodeEmergencyFamilyWrite(input).toByteArray(Charsets.UTF_8),
                decode = JsonCodec::family,
        )
    }

    suspend fun deleteFamily(familyId: String) {
        JsonCodec.validateEmergencyFamilyId(familyId)
        authenticated(
            method = "POST",
            route = "/clm-mobile/v1/families/$familyId/delete",
            body = "{}".toByteArray(Charsets.UTF_8),
        )
    }

    suspend fun revealEmergencyRecord(recordId: String): EmergencyRevealedRecord {
        JsonCodec.validateEmergencyFamilyId(recordId)
        return authenticatedJson(
                method = "GET",
                route = "/clm-mobile/v1/emergency-records/$recordId",
                decode = JsonCodec::emergencyRevealedRecord,
        )
    }

    suspend fun upsertEmergencyRecord(familyId: String, payload: PublisherEmergencyPayload, version: EmergencyRecordVersion?) {
        JsonCodec.validateEmergencyFamilyId(familyId)
        authenticated(
            method = "PUT",
            route = "/clm-mobile/v1/emergency-families/$familyId/record",
            body = JsonCodec.encodeEmergencyRecordWrite(payload, version).toByteArray(Charsets.UTF_8),
        )
    }

    suspend fun deleteEmergencyRecord(recordId: String) {
        JsonCodec.validateEmergencyFamilyId(recordId)
        authenticated(
            method = "POST",
            route = "/clm-mobile/v1/emergency-records/$recordId/delete",
            body = "{}".toByteArray(Charsets.UTF_8),
        )
    }

    suspend fun createEmergencyInvite(
        familyId: String,
        label: String,
        expiresAt: String?,
        maxUses: Int,
    ): EmergencyInviteCreated {
        JsonCodec.validateEmergencyFamilyId(familyId)
        return authenticatedJson(
                method = "POST",
                route = "/clm-mobile/v1/emergency-families/$familyId/invites",
                body = JsonCodec.encodeEmergencyInviteCreate(label, expiresAt, maxUses).toByteArray(Charsets.UTF_8),
                decode = JsonCodec::emergencyInviteCreated,
        )
    }

    suspend fun revokeEmergencyInvite(inviteId: String) {
        JsonCodec.validateEmergencyFamilyId(inviteId)
        authenticated(
            method = "POST",
            route = "/clm-mobile/v1/emergency-invites/$inviteId/revoke",
            body = "{}".toByteArray(Charsets.UTF_8),
        )
    }

    suspend fun emergencyDeletionRequests(): List<EmergencyDeletionRequestSummary> =
        authenticatedJson(
                method = "GET",
                route = "/clm-mobile/v1/emergency-deletion-requests",
                decode = JsonCodec::emergencyDeletionRequests,
        )

    suspend fun revealEmergencyDeletionRequest(requestId: String): EmergencyDeletionRequestDetail {
        JsonCodec.validateEmergencyFamilyId(requestId)
        return authenticatedJson(
                method = "GET",
                route = "/clm-mobile/v1/emergency-deletion-requests/$requestId",
                decode = JsonCodec::emergencyDeletionRequestDetail,
        )
    }

    suspend fun resolveEmergencyDeletionRequest(requestId: String, deleteRecord: Boolean) {
        JsonCodec.validateEmergencyFamilyId(requestId)
        authenticated(
            method = "POST",
            route = "/clm-mobile/v1/emergency-deletion-requests/$requestId/resolve",
            body = JsonCodec.encodeEmergencyDeletionResolve(deleteRecord).toByteArray(Charsets.UTF_8),
        )
    }

    suspend fun selfEmergencyInfo(): SelfEmergencyInfo = authenticatedJson(
            method = "GET",
            route = "/clm-mobile/v1/self-emergency-info",
            decode = JsonCodec::selfEmergencyInfo,
    )

    /** Saves the household record; WordPress answers with the record as saved, in the GET's shape. */
    suspend fun submitSelfEmergencyInfo(payload: PublisherEmergencyPayload, expectedUpdatedAt: String?): SelfEmergencyInfo =
        authenticatedJson(
                method = "PUT",
                route = "/clm-mobile/v1/self-emergency-info",
                body = JsonCodec.encodeSelfEmergencySave(payload, expectedUpdatedAt).toByteArray(Charsets.UTF_8),
                decode = JsonCodec::selfEmergencyInfo,
        )

    /** Says that the family's record is still right; answers its new version, which the next save must send. */
    suspend fun confirmSelfEmergencyInfo(expectedUpdatedAt: String): String =
        authenticatedJson(
                method = "POST",
                route = "/clm-mobile/v1/self-emergency-info/confirm",
                body = CanonicalJson.encode(mapOf("expectedUpdatedAt" to expectedUpdatedAt)).toByteArray(Charsets.UTF_8),
                decode = JsonCodec::selfEmergencyConfirmed,
        )

    /**
     * Add a publisher. Whether they are a brother or a sister is chosen here,
     * and is then changed only in WordPress.
     */
    suspend fun createParticipant(input: NewParticipantInput): SavedParticipant {
        validateParticipantInput(ParticipantInput(input.firstName, input.lastName, input.groupId))
        require(input.gender in setOf("M", "F")) { "Choose brother or sister" }
        return authenticatedJson(
                method = "POST",
                route = "/clm-mobile/v1/participants",
                body = CanonicalJson.encode(
                    mapOf(
                        "firstName" to input.firstName,
                        "lastName" to input.lastName,
                        "groupId" to input.groupId,
                        "gender" to input.gender,
                    ),
                ).toByteArray(Charsets.UTF_8),
                decode = JsonCodec::savedParticipant,
        )
    }

    /**
     * Change a publisher's names and group. An edit never sends gender:
     * whether someone is a brother or a sister is changed only in WordPress.
     */
    suspend fun updateParticipant(id: String, input: ParticipantInput): SavedParticipant {
        val participantId = JsonCodec.validateTerritoryId(id, "participant ID")
        validateParticipantInput(input)
        return authenticatedJson(
                method = "PATCH",
                route = "/clm-mobile/v1/participants/$participantId",
                body = CanonicalJson.encode(
                    mapOf(
                        "firstName" to input.firstName,
                        "lastName" to input.lastName,
                        "groupId" to input.groupId,
                    ),
                ).toByteArray(Charsets.UTF_8),
                decode = JsonCodec::savedParticipant,
        )
    }

    private fun validateParticipantInput(input: ParticipantInput) {
        require(input.firstName.trim().length in 1..100) { "Enter a first name" }
        require(input.lastName.trim().length in 1..100) { "Enter a last name" }
        require(input.groupId > 0) { "Choose a group" }
    }

    suspend fun candidates(partId: String, role: String, classroom: String = "main"): List<Candidate> {
        // The ID came from the site and becomes part of the address, so it must be a plain ID.
        require(partId.matches(MEETING_PART_ID_PATTERN)) { "Invalid meeting part ID" }
        val query = linkedMapOf(
            "role" to role,
            "includeSameWeekConflicts" to "1",
        )
        if (classroom != "main") {
            query["classroom"] = classroom
        }
        return authenticatedJson(
                method = "GET",
                route = "/clm-mobile/v1/parts/$partId/candidates",
                query = query,
                decode = JsonCodec::candidates,
        )
    }

    /** Returns the checkpoint that undoes this change, when the plugin provides one. */
    suspend fun swap(request: SwapRequest): ScheduleUndoReceipt? {
        val fields = linkedMapOf<String, Any?>(
            "meetingPartId" to request.meetingPartId,
            "role" to request.role,
            "participantId" to request.participantId,
            "expectedAssignmentId" to request.expectedAssignmentId,
            "expectedParticipantId" to request.expectedParticipantId,
        )
        if (request.classroom != "main") {
            fields["classroom"] = request.classroom
        }
        if (request.allowSameWeekConflict) {
            fields["allowSameWeekConflict"] = true
            fields["sameWeekConflictToken"] = request.sameWeekConflictToken
        }
        return authenticatedJson(
                method = "PUT",
                route = "/clm-mobile/v1/assignment-slots",
                body = CanonicalJson.encode(fields).toByteArray(Charsets.UTF_8),
                decode = JsonCodec::meetingSwapUndo,
        )
    }

    suspend fun serviceCandidates(kind: String, date: String): List<Candidate> = authenticatedJson(
        method = "GET",
        route = "/clm-mobile/v1/service-schedule/candidates",
        query = mapOf("kind" to kind, "date" to date),
    ) { raw ->
        JsonCodec.candidates(raw = raw, requireGroupId = true)
    }

    suspend fun swapService(request: ServiceSwapRequest): ScheduleUndoReceipt? {
        val fields = linkedMapOf<String, Any?>(
            "kind" to request.kind,
            "date" to request.date,
            "groupId" to request.groupId,
            "participantId" to request.participantId,
            "expectedVersion" to request.expectedVersion,
            "clear" to request.clear,
        )
        request.expectedToken?.let { fields["expectedToken"] = it }
        return authenticatedJson(
                method = "PUT",
                route = "/clm-mobile/v1/service-schedule/assignment-slots",
                body = CanonicalJson.encode(fields).toByteArray(Charsets.UTF_8),
                decode = JsonCodec::serviceSwapUndo,
        )
    }

    suspend fun publicTalkCandidates(talkId: String, role: String): List<Candidate> {
        require(talkId.matches(PUBLIC_TALK_ID_PATTERN)) { "Invalid public talk ID" }
        return authenticatedJson(
                method = "GET",
                route = "/clm-mobile/v1/public-talks/$talkId/candidates",
                query = mapOf("role" to role),
                decode = JsonCodec::candidates,
        )
    }

    /** Who may give, chair and read at a new talk on [date]: eligible and free that day. */
    suspend fun publicTalkPeople(date: String): PublicTalkPeople {
        require(runCatching { java.time.LocalDate.parse(date) }.isSuccess) { "Invalid public talk date" }
        return authenticatedJson(
                method = "GET",
                route = "/clm-mobile/v1/public-talks/speakers",
                query = mapOf("date" to date),
                decode = JsonCodec::publicTalkPeople,
        )
    }

    suspend fun swapPublicTalk(request: PublicTalkSwapRequest) {
        require(request.talkId.matches(PUBLIC_TALK_ID_PATTERN)) { "Invalid public talk ID" }
        authenticated(
            method = "PUT",
            route = "/clm-mobile/v1/public-talks/${request.talkId}/assignment-slot",
            body = CanonicalJson.encode(
                mapOf(
                    "role" to request.role,
                    "participantId" to request.participantId,
                    "expectedVersion" to request.expectedVersion,
                ),
            ).toByteArray(Charsets.UTF_8),
        )
    }

    /** Who may conduct the Watchtower study on the weekend of [date], and who does now (plugin 0.1.325 and later). */
    suspend fun conductorChoices(date: String): ConductorChoices {
        require(runCatching { java.time.LocalDate.parse(date) }.isSuccess) { "Invalid weekend date" }
        return authenticatedJson(
                method = "GET",
                route = "/clm-mobile/v1/public-talks/conductor-candidates",
                query = mapOf("date" to date),
                decode = JsonCodec::conductorChoices,
        )
    }

    /** Another brother conducts on that one weekend; choosing the regular conductor puts him back. */
    suspend fun chooseConductor(date: String, participantId: String?, expectedVersion: String) {
        require(runCatching { java.time.LocalDate.parse(date) }.isSuccess) { "Invalid weekend date" }
        authenticated(
            method = "PUT",
            route = "/clm-mobile/v1/public-talks/conductor",
            body = CanonicalJson.encode(
                mapOf("date" to date, "participantId" to participantId, "expectedVersion" to expectedVersion),
            ).toByteArray(Charsets.UTF_8),
        )
    }

    /**
     * The numbers of an administrator's Overview and More screens. WordPress adds each one only
     * when the account may have it, and an older plugin answers 404 rest_no_route.
     */
    suspend fun adminOverview(): AdminOverview =
        authenticatedJson(method = "GET", route = "/clm-mobile/v1/overview/admin", decode = JsonCodec::adminOverview)

    /** The hall cleaning and gardening plan, this phone's group, and whether it may edit. */
    suspend fun hallDuties(): HallDutyPlan = authenticatedJson(method = "GET", route = "/clm-mobile/v1/hall-duties", decode = JsonCodec::hallDutyPlan)

    /**
     * Meetings for field service from [from] to [to] (plugin 0.1.204 and later), for a phone
     * whose schedule or group reports (GET /field-service, for a territory-only Group Overseer
     * phone without a schedule) say canManageFieldServiceMeetings. WordPress checks the account
     * and its groups on every request; the scope is field-service:read.
     */
    suspend fun fieldServiceMeetings(from: LocalDate, to: LocalDate): FieldServiceMeetingsBundle {
        require(!to.isBefore(from) && java.time.temporal.ChronoUnit.DAYS.between(from, to) < FIELD_SERVICE_MEETINGS_MAX_RANGE_DAYS) {
            "Invalid field service meetings range"
        }
        return authenticatedJson(
                method = "GET",
                route = "/clm-mobile/v1/field-service-meetings",
                // This app reads whole-congregation meetings (group 0), monthly meetings
                // (plugin 0.1.219) and Cart Witnessing whose groups take turns (plugin 0.1.334);
                // older apps are sent none of them. An older plugin ignores a key it does not know.
                query = linkedMapOf(
                    "from" to from.toString(),
                    "to" to to.toString(),
                    "wholeCongregation" to "1",
                    "monthly" to "1",
                    "groupTurns" to "1",
                ),
                decode = JsonCodec::fieldServiceMeetingsBundle,
        )
    }

    /**
     * The field service meetings from [month] of [year] for [months] months (1 to 3) as a PDF
     * (plugin 0.1.219): what this account's managing screen lists, never a date before the
     * congregation's today. Signed with field-service:read; WordPress checks the account.
     */
    suspend fun fieldServiceMeetingsSchedulePdf(month: Int, year: Int, months: Int): FieldServiceMeetingsSchedulePdf {
        require(month in 1..12) { "Invalid field service meetings month" }
        require(year in 2000..2200) { "Invalid field service meetings year" }
        require(months in 1..3) { "Invalid field service meetings length" }
        val response = authenticatedPdf(
            route = "/clm-mobile/v1/field-service-meetings/schedule-pdf",
            query = linkedMapOf("month" to month.toString(), "year" to year.toString(), "months" to months.toString()),
            invalidMessage = "The server did not send a valid PDF.",
        )
        // The schedule owns the response bytes from here; the caller wipes them once staged.
        return FieldServiceMeetingsSchedulePdf(
            fileName = reportFileNameFromDisposition(
                response.contentDisposition,
                fieldServiceMeetingsScheduleFileName(year, month, months),
            ),
            bytes = response.body,
        )
    }

    /** Add a repeating meeting, or change one: only the keys that changed, at the version shown. */
    suspend fun saveFieldServiceArrangement(save: FieldServiceArrangementSave) {
        val body = JsonCodec.fieldServiceArrangementBody(save)
        authenticated(
            method = "PUT",
            route = "/clm-mobile/v1/field-service-meetings/arrangements",
            body = CanonicalJson.encode(body).toByteArray(Charsets.UTF_8),
        )
    }

    /** Retire a repeating meeting, at the version shown. */
    suspend fun retireFieldServiceArrangement(id: String, rowVersion: Int) {
        val arrangementId = JsonCodec.checkedRecordId(id, "repeating meeting")
        authenticatedJson(
                method = "POST",
                route = "/clm-mobile/v1/field-service-meetings/arrangements/$arrangementId/delete",
                body = CanonicalJson.encode(JsonCodec.rowVersionBody(rowVersion)).toByteArray(Charsets.UTF_8),
                decode = JsonCodec::confirmedSuccess,
        )
    }

    /** Change or cancel one date, or add a one-off meeting. */
    suspend fun saveFieldServiceDate(save: FieldServiceDateSave) {
        val body = JsonCodec.fieldServiceDateBody(save)
        authenticated(
            method = "PUT",
            route = "/clm-mobile/v1/field-service-meetings/dates",
            body = CanonicalJson.encode(body).toByteArray(Charsets.UTF_8),
        )
    }

    /**
     * Remove a date's stored change: the repeating meeting is back that date, or a one-off is gone.
     * [turnGroupId] is whose turn it was, when that undoes a skip where groups take turns.
     */
    suspend fun removeFieldServiceDate(overrideId: String, rowVersion: Int, turnGroupId: Int? = null) {
        val id = JsonCodec.checkedRecordId(overrideId, "meeting change")
        authenticatedJson(
                method = "POST",
                route = "/clm-mobile/v1/field-service-meetings/dates/$id/delete",
                body = CanonicalJson.encode(JsonCodec.fieldServiceDateRemovalBody(rowVersion, turnGroupId)).toByteArray(Charsets.UTF_8),
                decode = JsonCodec::confirmedSuccess,
        )
    }

    /**
     * Shepherding calls from [from] to [to] (plugin 0.1.204 and later), and every Date TBD call,
     * for a phone whose schedule says canManageShepherding. Signed with schedule:read; WordPress allows only an
     * administrator phone whose account holds clm_manage_shepherding, checked every time.
     */
    suspend fun shepherdingCalls(from: LocalDate, to: LocalDate): ShepherdingBundle {
        require(!to.isBefore(from) && java.time.temporal.ChronoUnit.DAYS.between(from, to) <= SHEPHERDING_MAX_RANGE_DAYS) {
            "Invalid shepherding range"
        }
        return authenticatedJson(
                method = "GET",
                route = "/clm-mobile/v1/shepherding-calls",
                // undated=1 asks for the Date TBD calls too (plugin 0.1.232 and later); WordPress
                // leaves them out for older apps, which can't read a call without a date.
                query = mapOf("from" to from.toString(), "to" to to.toString(), "undated" to "1"),
                decode = JsonCodec::shepherdingBundle,
        )
    }

    /**
     * When each publisher was last visited (plugin 0.1.323 and later; an older one has no such
     * route), for the same phones as [shepherdingCalls]. Never notes; never kept on the phone.
     */
    suspend fun shepherdingOverview(): ShepherdingOverview = authenticatedJson(
        method = "GET",
        route = "/clm-mobile/v1/shepherding-calls/overview",
        decode = JsonCodec::shepherdingOverview,
    )

    /** Skip a publisher who is due for a visit, or undo that; WordPress answers with the last visits after it. */
    suspend fun saveShepherdingSkip(skip: ShepherdingSkip): ShepherdingOverview {
        val publisherId = JsonCodec.checkedRecordId(skip.publisherId, "publisher")
        return authenticatedJson(
            method = "PUT",
            route = "/clm-mobile/v1/shepherding-calls/skips/$publisherId",
            body = CanonicalJson.encode(JsonCodec.shepherdingSkipBody(skip)).toByteArray(Charsets.UTF_8),
            decode = JsonCodec::shepherdingOverview,
        )
    }

    /** Add a shepherding call, or change one: only the keys that changed, at the version shown. */
    suspend fun saveShepherdingCall(save: ShepherdingCallSave) {
        val body = JsonCodec.shepherdingCallBody(save)
        authenticated(
            method = "PUT",
            route = "/clm-mobile/v1/shepherding-calls",
            body = CanonicalJson.encode(body).toByteArray(Charsets.UTF_8),
        )
    }

    /** Delete a shepherding call, at the version shown. */
    suspend fun deleteShepherdingCall(id: String, rowVersion: Int) {
        val callId = JsonCodec.checkedRecordId(id, "shepherding call")
        authenticatedJson(
                method = "POST",
                route = "/clm-mobile/v1/shepherding-calls/$callId/delete",
                body = CanonicalJson.encode(JsonCodec.rowVersionBody(rowVersion)).toByteArray(Charsets.UTF_8),
                decode = JsonCodec::confirmedSuccess,
        )
    }

    /**
     * Service Overseer group visits from [from] to [to] (plugin 0.1.206 and later), for a phone
     * whose schedule says canManageGroupVisits. Signed with schedule:read; WordPress allows only
     * an administrator phone whose account is an exact Coordinator or Service Overseer.
     */
    suspend fun groupVisits(from: LocalDate, to: LocalDate): GroupVisitsBundle {
        require(!to.isBefore(from) && java.time.temporal.ChronoUnit.DAYS.between(from, to) <= GROUP_VISITS_MAX_RANGE_DAYS) {
            "Invalid group visits range"
        }
        return authenticatedJson(
                method = "GET",
                route = "/clm-mobile/v1/group-visits",
                query = mapOf("from" to from.toString(), "to" to to.toString()),
                decode = JsonCodec::groupVisitsBundle,
        )
    }

    /** Add a Service Overseer group visit, or change one: only the keys that changed, at the version shown. */
    suspend fun saveGroupVisit(save: GroupVisitSave) {
        val body = JsonCodec.groupVisitBody(save)
        authenticated(
            method = "PUT",
            route = "/clm-mobile/v1/group-visits",
            body = CanonicalJson.encode(body).toByteArray(Charsets.UTF_8),
        )
    }

    /** Preview or save a future rotation of Service Overseer group visits. */
    suspend fun generateGroupVisits(request: GroupVisitGenerateRequest): GroupVisitGenerateResult {
        val body = JsonCodec.groupVisitGenerateBody(request)
        return authenticatedJson(
                method = "POST",
                route = "/clm-mobile/v1/group-visits/generate",
                body = CanonicalJson.encode(body).toByteArray(Charsets.UTF_8),
                decode = JsonCodec::groupVisitGenerateResult,
        )
    }

    /** Delete a Service Overseer group visit, at the version shown. */
    suspend fun deleteGroupVisit(id: String, rowVersion: Int) {
        val visitId = JsonCodec.checkedRecordId(id, "group visit")
        authenticatedJson(
                method = "POST",
                route = "/clm-mobile/v1/group-visits/$visitId/delete",
                body = CanonicalJson.encode(JsonCodec.rowVersionBody(rowVersion)).toByteArray(Charsets.UTF_8),
                decode = JsonCodec::confirmedSuccess,
        )
    }

    /** Congregation special events (Coordinator only, since plugin 0.1.234). */
    suspend fun specialEvents(): SpecialEventsBundle =
        authenticatedJson(
                method = "GET",
                route = "/clm-mobile/v1/special-events",
                decode = JsonCodec::specialEventsBundle,
        )

    /** Create a congregation special event (Coordinator only). */
    suspend fun createSpecialEvent(save: SpecialEventSave): SpecialEvent =
        authenticatedJson(
                method = "POST",
                route = "/clm-mobile/v1/special-events",
                body = CanonicalJson.encode(JsonCodec.specialEventBody(save)).toByteArray(Charsets.UTF_8),
                decode = JsonCodec::specialEvent,
        )

    /** Update a congregation special event (Coordinator only). */
    suspend fun updateSpecialEvent(id: String, save: SpecialEventSave): SpecialEvent {
        val eventId = JsonCodec.checkedRecordId(id, "special event")
        return authenticatedJson(
                method = "PUT",
                route = "/clm-mobile/v1/special-events/$eventId",
                body = CanonicalJson.encode(JsonCodec.specialEventBody(save)).toByteArray(Charsets.UTF_8),
                decode = JsonCodec::specialEvent,
        )
    }

    /** Delete a congregation special event (Coordinator only). */
    suspend fun deleteSpecialEvent(id: String) {
        val eventId = JsonCodec.checkedRecordId(id, "special event")
        authenticatedJson(
                method = "POST",
                route = "/clm-mobile/v1/special-events/$eventId/delete",
                body = "{}".toByteArray(Charsets.UTF_8),
                decode = JsonCodec::confirmedSuccess,
        )
    }

    /** Printable notice-board PDF of Service Overseer group visits from [from] to [to]. */
    suspend fun groupVisitsSchedulePdf(from: LocalDate, to: LocalDate): GroupVisitsSchedulePdf {
        require(!to.isBefore(from) && java.time.temporal.ChronoUnit.DAYS.between(from, to) <= GROUP_VISITS_MAX_RANGE_DAYS) {
            "Invalid group visits PDF range"
        }
        val response = authenticatedPdf(
            route = "/clm-mobile/v1/group-visits/schedule-pdf",
            query = linkedMapOf("from" to from.toString(), "to" to to.toString()),
            invalidMessage = "The server did not send a valid PDF.",
        )
        return GroupVisitsSchedulePdf(
            fileName = reportFileNameFromDisposition(
                response.contentDisposition,
                groupVisitsFileName(from.toString(), to.toString()),
            ),
            bytes = response.body,
        )
    }

    /** Save weeks of the hall cleaning plan; answers the plan from this week. */
    suspend fun saveHallDuties(weeks: List<HallDutyWeekChange>): HallDutyPlan {
        val changes = JsonCodec.checkedHallDutyChanges(weeks)
        return authenticatedJson(
                method = "PUT",
                route = "/clm-mobile/v1/hall-duties",
                body = CanonicalJson.encode(
                    linkedMapOf<String, Any?>(
                        "weeks" to changes.map { week ->
                            linkedMapOf<String, Any?>(
                                "weekStart" to week.weekStart,
                                "cleaning" to JsonCodec.hallDutyChoiceValue(week.cleaning),
                                "gardening" to JsonCodec.hallDutyChoiceValue(week.gardening),
                            )
                        },
                    ),
                ).toByteArray(Charsets.UTF_8),
                decode = JsonCodec::hallDutyPlan,
        )
    }

    /**
     * The rotation helper (plugin 0.1.200 and later): fill the unplanned duties of a run of
     * weeks with a repeating pattern. Answers the plan from [HallDutyFill.from] with `filled`.
     */
    suspend fun fillHallDuties(fill: HallDutyFill): HallDutyPlan {
        val checked = JsonCodec.checkedHallDutyFill(fill)
        return authenticatedJson(
                method = "POST",
                route = "/clm-mobile/v1/hall-duties/fill",
                body = CanonicalJson.encode(
                    linkedMapOf<String, Any?>(
                        "from" to checked.from,
                        "weeks" to checked.weeks,
                        "duties" to checked.duties.map(HallDuty::wire),
                        "pattern" to checked.pattern.map(JsonCodec::hallDutyChoiceValue),
                    ),
                ).toByteArray(Charsets.UTF_8),
                decode = JsonCodec::hallDutyPlan,
        )
    }

    /**
     * The hall rota from [from] for [weeks] weeks as a PDF naming congregations only, for the
     * Coordinator and cleaning coordinators to share (plugin 0.1.200 and later).
     */
    suspend fun hallRotaPdf(from: String, weeks: Int): HallRotaPdf {
        require(weeks in 1..JsonCodec.MAX_HALL_DUTY_WEEKS) { "Invalid hall rota length" }
        JsonCodec.hallDutyMonday(from)
        val response = authenticatedPdf(
            route = "/clm-mobile/v1/hall-duties/rota-pdf",
            query = linkedMapOf("from" to from, "weeks" to weeks.toString()),
            invalidMessage = "The server did not send a valid PDF.",
        )
        return HallRotaPdf(
            fileName = reportFileNameFromDisposition(response.contentDisposition, hallRotaFileName(from, weeks)),
            bytes = response.body,
        )
    }

    /** The publisher's current and upcoming away dates (plugin 0.1.177 and later). */
    suspend fun awayDates(): AwayDates = authenticatedJson(method = "GET", route = "/clm-mobile/v1/away-dates", decode = JsonCodec::awayDates)

    /** Add an away period; refused when it covers a part the publisher already has. */
    suspend fun addAwayDate(request: AwayPeriodRequest): AwayDates = authenticatedJson(
            method = "POST",
            route = "/clm-mobile/v1/away-dates",
            body = CanonicalJson.encode(
                linkedMapOf<String, Any?>(
                    "start" to request.start,
                    "end" to request.end,
                    "days" to request.days,
                    "note" to request.note,
                ),
            ).toByteArray(Charsets.UTF_8),
            decode = JsonCodec::awayDates,
    )

    /** Remove an away period the publisher added in the app. */
    suspend fun removeAwayDate(key: String): AwayDates {
        require(key.matches(AWAY_PERIOD_KEY_PATTERN)) { "Invalid away period" }
        return authenticatedJson(
                method = "POST",
                route = "/clm-mobile/v1/away-dates/remove",
                body = CanonicalJson.encode(linkedMapOf<String, Any?>("key" to key)).toByteArray(Charsets.UTF_8),
                decode = JsonCodec::awayDates,
        )
    }

    /**
     * Say that this phone's person has read the privacy notice GET /me showed. WordPress
     * records it once for the person, so his other devices stop showing it too. A 409
     * privacy_notice_changed (another revision is current, or the notice was switched off) is
     * not an error to show: the caller reads GET /me again.
     */
    suspend fun acknowledgePrivacyNotice(revision: Int): PrivacyNoticeAnswer {
        require(revision in PRIVACY_NOTICE_MIN_REVISION..PRIVACY_NOTICE_MAX_REVISION) { "Invalid privacy notice" }
        try {
            authenticatedJson(
                method = "POST",
                route = "/clm-mobile/v1/privacy-notice/acknowledgement",
                body = CanonicalJson.encode(linkedMapOf<String, Any?>("revision" to revision))
                    .toByteArray(Charsets.UTF_8),
            ) { answer ->
                JsonCodec.privacyNoticeAcknowledged(answer, revision)
            }
        } catch (error: ApiException) {
            // WordPress sends its codes with or without the clm_ prefix.
            if (error.status == 409 && error.code.removePrefix("clm_") == PRIVACY_NOTICE_CHANGED_CODE) {
                return PrivacyNoticeAnswer.CHANGED
            }
            throw error
        }
        return PrivacyNoticeAnswer.ACKNOWLEDGED
    }

    /** Tell whoever schedules a part that this publisher can't do it. */
    suspend fun sendAssignmentNotice(target: String, reason: String): List<OwnNotice> {
        require(target.matches(NOTICE_TARGET_PATTERN)) { "Invalid part" }
        return authenticatedJson(
                method = "POST",
                route = "/clm-mobile/v1/assignment-notices",
                body = CanonicalJson.encode(
                    linkedMapOf<String, Any?>("target" to target, "reason" to reason),
                ).toByteArray(Charsets.UTF_8),
                decode = JsonCodec::ownNotices,
        )
    }

    /** Withdraw (take back) one of this publisher's open notices, at least a week before the part. */
    suspend fun withdrawAssignmentNotice(noticeId: String): List<OwnNotice> {
        require(noticeId.matches(Regex("[A-Za-z0-9_-]{1,64}"))) { "Invalid notice ID" }
        return authenticatedJson(
                method = "POST",
                route = "/clm-mobile/v1/assignment-notices/$noticeId/withdraw",
                decode = JsonCodec::ownNotices,
        )
    }

    /** Mark a publisher's notice handled, from a phone whose account schedules that part. */
    suspend fun markAssignmentNoticeHandled(noticeId: String): List<PublisherNotice> {
        require(noticeId.matches(Regex("[A-Za-z0-9_-]{1,64}"))) { "Invalid notice ID" }
        return authenticatedJson(
                method = "POST",
                route = "/clm-mobile/v1/assignment-notices/$noticeId/handled",
                decode = JsonCodec::publisherNoticesResponse,
        )
    }

    /**
     * More > Requests: the open notices and those handled lately, for the kinds of part
     * this phone's account schedules (plugin 0.1.188 and later; older ones answer 404).
     */
    suspend fun publisherRequests(): PublisherRequests = authenticatedJson(method = "GET", route = "/clm-mobile/v1/assignment-notices", decode = JsonCodec::publisherRequests)

    /**
     * More > Connect: every app connection this phone's account may manage on WordPress's
     * Mobile App page (plugin 0.1.188 and later; older ones answer 404).
     */
    suspend fun appConnections(): AppConnections = authenticatedJson(method = "GET", route = "/clm-mobile/v1/devices", decode = JsonCodec::appConnections)

    /**
     * Disconnect one app connection as WordPress's Disconnect does. WordPress refuses this
     * phone itself (Settings > Disconnect does that). Answers the connections after it.
     */
    suspend fun revokeAppConnection(deviceId: String): AppConnections {
        require(deviceId.matches(Regex("[A-Za-z0-9_-]{1,64}"))) { "Invalid connection ID" }
        return authenticatedJson(
                method = "POST",
                route = "/clm-mobile/v1/devices/$deviceId/revoke",
                decode = JsonCodec::appConnections,
        )
    }

    /** Offer (true) or withdraw this phone's own offer (false) to host a visiting speaker. */
    suspend fun setPublicTalkHospitality(talkId: String, offer: Boolean): PublicTalkHospitality {
        require(talkId.matches(PUBLIC_TALK_ID_PATTERN)) { "Invalid public talk ID" }
        return authenticatedJson(
                method = "POST",
                route = "/clm-mobile/v1/public-talks/$talkId/hospitality",
                body = CanonicalJson.encode(linkedMapOf<String, Any?>("offer" to offer)).toByteArray(Charsets.UTF_8),
                decode = JsonCodec::publicTalkHospitalityResponse,
        )
    }

    /**
     * Change a talk's number, title and song (any may be unknown), enter a
     * visiting speaker by hand, and set Brings media and Stays for hospitality.
     */
    suspend fun updatePublicTalkDetails(request: PublicTalkDetailsRequest): PublicTalk {
        val talkId = request.talkId
        require(talkId.matches(PUBLIC_TALK_ID_PATTERN)) { "Invalid public talk ID" }
        return authenticatedJson(
                method = "PUT",
                route = "/clm-mobile/v1/public-talks/$talkId/details",
                body = CanonicalJson.encode(
                    linkedMapOf<String, Any?>(
                        "talkNumber" to request.talkNumber,
                        "title" to request.title,
                        "songNumber" to request.songNumber,
                        "speaker" to request.visitingSpeaker?.let { speaker ->
                            linkedMapOf<String, Any?>("name" to speaker.name, "congregation" to speaker.congregation)
                        },
                        "hasMedia" to request.hasMedia,
                        "speakerStays" to request.speakerStays,
                        "expectedVersion" to request.expectedVersion,
                    ).apply {
                        // Since plugin 0.1.192; without it the talk's groups stay as they are.
                        request.hospitalityGroupIds?.let { put("hospitalityGroupIds", it) }
                        if (request.updateHospitalityHost) {
                            put("hospitalityHostId", request.hospitalityHostId)
                        }
                    },
                ).toByteArray(Charsets.UTF_8),
                decode = JsonCodec::publicTalkDetails,
        )
    }

    /**
     * Delete a talk, as WordPress's Delete does, at the version this phone
     * showed. An older plugin answers 404 (rest_no_route).
     */
    suspend fun deletePublicTalk(request: PublicTalkDeleteRequest) {
        val talkId = request.talkId
        require(talkId.matches(PUBLIC_TALK_ID_PATTERN)) { "Invalid public talk ID" }
        authenticatedJson(
                method = "POST",
                route = "/clm-mobile/v1/public-talks/$talkId/delete",
                body = CanonicalJson.encode(
                    linkedMapOf<String, Any?>("expectedVersion" to request.expectedVersion),
                ).toByteArray(Charsets.UTF_8),
                decode = JsonCodec::confirmedSuccess,
        )
    }

    suspend fun saveTalkOutline(id: String?, number: Int, title: String, active: Boolean): String {
        require(id == null || id.matches(PUBLIC_TALK_ID_PATTERN)) { "Invalid outline" }
        val body = linkedMapOf<String, Any?>("number" to number, "title" to title)
        if (id != null) body["active"] = active
        return authenticated(
            method = if (id == null) "POST" else "PUT",
            route = if (id == null) "/clm-mobile/v1/public-talk-outlines" else "/clm-mobile/v1/public-talk-outlines/$id",
            body = CanonicalJson.encode(body).toByteArray(Charsets.UTF_8),
            expectedStatus = if (id == null) 201 else 200,
        )
    }

    suspend fun publicTalkProgramme(): PublicTalkProgramme = authenticatedJson(method = "GET", route = "/clm-mobile/v1/public-talk-programme", decode = JsonCodec::publicTalkProgramme)

    /** Sends only the outlines: approving a public speaker is done in WordPress. */
    suspend fun savePublicTalkSpeaker(participantId: String, outlineIds: List<String>): String {
        require(participantId.matches(PUBLIC_TALK_ID_PATTERN)) { "Invalid speaker" }
        return authenticated(
            method = "PUT",
            route = "/clm-mobile/v1/public-talk-speakers/$participantId",
            body = CanonicalJson.encode(
                linkedMapOf<String, Any?>("outlineIds" to outlineIds),
            ).toByteArray(Charsets.UTF_8),
        )
    }

    suspend fun saveVisitingSpeaker(
        id: String?,
        name: String,
        congregation: String,
        contact: String,
        active: Boolean,
        outlineIds: List<String>,
    ): String {
        require(id == null || id.matches(PUBLIC_TALK_ID_PATTERN)) { "Invalid speaker" }
        val body = linkedMapOf<String, Any?>(
            "name" to name,
            "congregation" to congregation,
            "contact" to contact,
            "outlineIds" to outlineIds,
        )
        if (id != null) body["active"] = active
        return authenticated(
            method = if (id == null) "POST" else "PUT",
            route = if (id == null) {
                "/clm-mobile/v1/public-talk-visiting-speakers"
            } else {
                "/clm-mobile/v1/public-talk-visiting-speakers/$id"
            },
            body = CanonicalJson.encode(body).toByteArray(Charsets.UTF_8),
            expectedStatus = if (id == null) 201 else 200,
        )
    }

    suspend fun saveAwayTalk(
        id: String?,
        date: String,
        participantId: String,
        outlineId: String?,
        customTitle: String,
        destination: String,
        notes: String,
        expectedVersion: Int?,
    ): String {
        require(id == null || id.matches(PUBLIC_TALK_ID_PATTERN)) { "Invalid away talk" }
        val fields = linkedMapOf<String, Any?>(
            "date" to date,
            "participantId" to participantId,
            "outlineId" to outlineId,
            "customOutline" to (outlineId == null && customTitle.isNotBlank()),
            "customTitle" to customTitle,
            "destination" to destination,
            "notes" to notes,
        )
        if (expectedVersion != null) fields["expectedVersion"] = expectedVersion
        return authenticated(
            method = if (id == null) "POST" else "PUT",
            route = if (id == null) "/clm-mobile/v1/public-talk-away" else "/clm-mobile/v1/public-talk-away/$id",
            body = CanonicalJson.encode(fields).toByteArray(Charsets.UTF_8),
            expectedStatus = if (id == null) 201 else 200,
        )
    }

    suspend fun deleteAwayTalk(id: String) {
        require(id.matches(PUBLIC_TALK_ID_PATTERN)) { "Invalid away talk" }
        authenticated(method = "POST", route = "/clm-mobile/v1/public-talk-away/$id/delete")
    }

    suspend fun previewPublicTalkAutoFill(
        from: String,
        weeks: Int,
        repeatWeeks: Int,
        replaceUnlocked: Boolean,
    ): AutoFillPreview = authenticatedJson(
            method = "POST",
            route = "/clm-mobile/v1/public-talk-auto-fill/preview",
            body = CanonicalJson.encode(
                linkedMapOf<String, Any?>(
                    "from" to from,
                    "weeks" to weeks,
                    "repeatWeeks" to repeatWeeks,
                    "replaceUnlocked" to replaceUnlocked,
                ),
            ).toByteArray(Charsets.UTF_8),
            decode = JsonCodec::autoFillPreview,
    )

    suspend fun applyPublicTalkAutoFill(
        from: String,
        weeks: Int,
        repeatWeeks: Int,
        replaceUnlocked: Boolean,
        proposals: List<AutoFillProposal>,
    ): String = authenticated(
        method = "POST",
        route = "/clm-mobile/v1/public-talk-auto-fill/apply",
        body = CanonicalJson.encode(
            linkedMapOf(
                "from" to from,
                "weeks" to weeks,
                "repeatWeeks" to repeatWeeks,
                "replaceUnlocked" to replaceUnlocked,
                "proposals" to proposals.map { proposal ->
                    linkedMapOf(
                        "date" to proposal.date,
                        "participantId" to proposal.participantId,
                        "outlineId" to proposal.outlineId,
                        "replacesTalkId" to proposal.replacesTalkId,
                        "rowVersion" to proposal.rowVersion,
                    )
                },
            ),
        ).toByteArray(Charsets.UTF_8),
    )

    suspend fun setOutlineSuggestionsEnabled(enabled: Boolean): String = authenticated(
        method = "PUT",
        route = "/clm-mobile/v1/public-talk-outline-suggestions/setting",
        body = CanonicalJson.encode(linkedMapOf<String, Any?>("enabled" to enabled)).toByteArray(Charsets.UTF_8),
    )

    suspend fun reviewOutlineSuggestion(id: String, decision: String): String {
        require(id.matches(PUBLIC_TALK_ID_PATTERN)) { "Invalid suggestion" }
        return authenticated(
            method = "POST",
            route = "/clm-mobile/v1/public-talk-outline-suggestions/$id/review",
            body = CanonicalJson.encode(linkedMapOf<String, Any?>("decision" to decision)).toByteArray(Charsets.UTF_8),
        )
    }

    suspend fun importPublicTalks(csv: String, mode: String, conflictPolicy: String): TalkImportResult =
        authenticatedJson(
                method = "POST",
                route = "/clm-mobile/v1/public-talk-import",
                body = CanonicalJson.encode(
                    linkedMapOf<String, Any?>("csv" to csv, "mode" to mode, "conflictPolicy" to conflictPolicy),
                ).toByteArray(Charsets.UTF_8),
                decode = JsonCodec::talkImportResult,
        )

    suspend fun ownPublicTalkOutlines(): OwnPublicTalkOutlines = authenticatedJson(method = "GET", route = "/clm-mobile/v1/my-public-talk-outlines", decode = JsonCodec::ownPublicTalkOutlines)

    suspend fun submitOwnPublicTalkOutlines(outlineIds: List<String>): OwnPublicTalkOutlines = authenticatedJson(
            method = "POST",
            route = "/clm-mobile/v1/my-public-talk-outlines",
            body = CanonicalJson.encode(linkedMapOf<String, Any?>("outlineIds" to outlineIds)).toByteArray(Charsets.UTF_8),
            decode = JsonCodec::ownPublicTalkOutlines,
    )

    /** Add a public talk; WordPress answers the talk as the schedule shows it. */
    suspend fun createPublicTalk(request: PublicTalkCreateRequest): PublicTalk {
        require(runCatching { java.time.LocalDate.parse(request.date) }.isSuccess) { "Invalid public talk date" }
        return authenticatedJson(
                method = "POST",
                route = "/clm-mobile/v1/public-talks",
                body = CanonicalJson.encode(
                    linkedMapOf<String, Any?>(
                        "date" to request.date,
                        "talkNumber" to request.talkNumber,
                        "title" to request.title,
                        "songNumber" to request.songNumber,
                        "speakerParticipantId" to request.speakerParticipantId,
                        "speaker" to request.visitingSpeaker?.let { speaker ->
                            linkedMapOf<String, Any?>("name" to speaker.name, "congregation" to speaker.congregation)
                        },
                        "hasMedia" to request.hasMedia,
                        "speakerStays" to request.speakerStays,
                        "chairmanParticipantId" to request.chairmanParticipantId,
                        "watchtowerReaderParticipantId" to request.watchtowerReaderParticipantId,
                    ).apply {
                        // Since plugin 0.1.192, for a visiting speaker's talk.
                        request.hospitalityGroupIds?.let { put("hospitalityGroupIds", it) }
                        request.hospitalityHostId?.let { put("hospitalityHostId", it) }
                    },
                ).toByteArray(Charsets.UTF_8),
                expectedStatus = 201,
                decode = JsonCodec::publicTalkDetails,
        )
    }

    suspend fun supportCandidates(weekId: String, role: String): List<Candidate> = authenticatedJson(
            method = "GET",
            route = "/clm-mobile/v1/support-roster/candidates",
            query = mapOf("weekId" to weekId, "role" to role),
            decode = JsonCodec::candidates,
    )

    suspend fun swapSupport(request: SupportSwapRequest): ScheduleUndoReceipt? =
        authenticatedJson(
                method = "PUT",
                route = "/clm-mobile/v1/support-roster/assignment-slots",
                body = CanonicalJson.encode(
                    linkedMapOf<String, Any?>(
                        "meetingWeekId" to request.weekId,
                        "role" to request.role,
                        "participantId" to request.participantId,
                        "expectedParticipantId" to request.expectedParticipantId,
                    ),
                ).toByteArray(Charsets.UTF_8),
                decode = JsonCodec::supportSwapUndo,
        )

    suspend fun weekRevisions(weekId: String): ScheduleRevisionHistory {
        JsonCodec.validateRevisionId(weekId)
        return authenticatedJson(
                method = "GET",
                route = "/clm-mobile/v1/weeks/$weekId/revisions",
                decode = JsonCodec::scheduleRevisionHistory,
        )
    }

    suspend fun restoreWeekRevision(
        weekId: String,
        revisionId: String,
        expectedToken: String,
    ): ScheduleUndoReceipt? {
        JsonCodec.validateRevisionId(weekId)
        JsonCodec.validateRevisionId(revisionId)
        return authenticatedJson(
                method = "POST",
                route = "/clm-mobile/v1/weeks/$weekId/revisions/$revisionId/restore",
                body = CanonicalJson.encode(
                    mapOf("expectedToken" to expectedToken),
                ).toByteArray(Charsets.UTF_8),
            ) { raw ->
            JsonCodec.restoredRevisionUndo(raw,
            kind = ScheduleHistoryKind.MEETING_WEEK,
            weekId = weekId,)
        }
    }

    suspend fun serviceRevisions(month: Int, year: Int): ScheduleRevisionHistory =
        authenticatedJson(
                method = "GET",
                route = "/clm-mobile/v1/service-schedule/revisions",
                query = mapOf("month" to month.toString(), "year" to year.toString()),
                decode = JsonCodec::scheduleRevisionHistory,
        )

    suspend fun restoreServiceRevision(
        revisionId: String,
        expectedToken: String,
    ): ScheduleUndoReceipt? {
        JsonCodec.validateRevisionId(revisionId)
        return authenticatedJson(
                method = "POST",
                route = "/clm-mobile/v1/service-schedule/revisions/$revisionId/restore",
                body = CanonicalJson.encode(
                    mapOf("expectedToken" to expectedToken),
                ).toByteArray(Charsets.UTF_8),
            ) { raw ->
            JsonCodec.restoredRevisionUndo(raw,
            kind = ScheduleHistoryKind.SERVICE_MONTH,
            weekId = null,)
        }
    }

    suspend fun supportRevisions(month: Int, year: Int): ScheduleRevisionHistory =
        authenticatedJson(
                method = "GET",
                route = "/clm-mobile/v1/support-roster/revisions",
                query = mapOf("month" to month.toString(), "year" to year.toString()),
                decode = JsonCodec::scheduleRevisionHistory,
        )

    suspend fun restoreSupportRevision(
        revisionId: String,
        expectedToken: String,
    ): ScheduleUndoReceipt? {
        JsonCodec.validateRevisionId(revisionId)
        return authenticatedJson(
                method = "POST",
                route = "/clm-mobile/v1/support-roster/revisions/$revisionId/restore",
                body = CanonicalJson.encode(
                    mapOf("expectedToken" to expectedToken),
                ).toByteArray(Charsets.UTF_8),
            ) { raw ->
            JsonCodec.restoredRevisionUndo(raw,
            kind = ScheduleHistoryKind.SUPPORT_MONTH,
            weekId = null,)
        }
    }

    /** One month of one schedule with the names that wait, for whoever plans that schedule. */
    suspend fun scheduleDraft(kind: DraftKind, month: YearMonth): ScheduleDraftDetail = authenticatedJson(
        method = "GET",
        route = "/clm-mobile/v1/schedule-drafts",
        query = mapOf("kind" to kind.wire, "month" to month.toString()),
        decode = JsonCodec::scheduleDraftDetail,
    )

    /** Publishes the month as it was shown: [expectedToken] is the detail's own, and WordPress refuses any other. */
    suspend fun publishScheduleDraft(
        kind: DraftKind,
        month: YearMonth,
        expectedToken: String,
    ): PublishedScheduleDraft = authenticatedJson(
        method = "POST",
        route = "/clm-mobile/v1/schedule-drafts/publish",
        body = CanonicalJson.encode(
            linkedMapOf<String, Any?>(
                "kind" to kind.wire,
                "month" to month.toString(),
                "expectedToken" to expectedToken,
            ),
        ).toByteArray(Charsets.UTF_8),
        decode = JsonCodec::publishedScheduleDraft,
    )

    suspend fun disconnect() {
        val startingOwnerEpoch = synchronized(localCredentialStateLock) {
            if (pairingKeyInFlight) throw pairingInProgressFailure()
            sessionStore.currentOwnerEpoch()
        }
        if (startingOwnerEpoch != null) {
            val journaled = try {
                sessionStore.markRecoveryRequiredIfOwnerEpoch(
                    ownerEpoch = startingOwnerEpoch,
                    reason = MobileRecoveryReason.DISCONNECT,
                )
            } catch (error: Throwable) {
                throw ApiException(
                    status = 500,
                    code = "local_disconnect_journal_failed",
                    message = "The disconnect request could not be journaled before dispatch.",
                    cause = error,
                )
            }
            if (!journaled) throw sessionOwnershipChanged()
            startupRecoveryError =
                recoveryRequiredFailure(MobileRecoveryReason.DISCONNECT)
        }
        var remoteFailure: Throwable? = null
        var cancellation: CancellationException? = null
        try {
            authenticatedJson(
                    method = "POST",
                    route = "/clm-mobile/v1/disconnect",
                    expectedOwner = ExpectedConnectionOwner(startingOwnerEpoch),
                    expectedStatus = 200,
                    decode = JsonCodec::confirmedSuccess,
            )
        } catch (error: CancellationException) {
            cancellation = error
        } catch (error: Throwable) {
            remoteFailure = error
        }

        val cleanup = clearLocalConnectionIfOwnerEpochFailure(startingOwnerEpoch)
        if (!cleanup.ownershipMatched) {
            val changed = sessionOwnershipChanged(remoteFailure)
            cancellation?.let { error ->
                error.addSuppressed(changed)
                throw error
            }
            throw changed
        }
        val localFailure = cleanup.failure
        localFailure?.let { failure ->
            promoteRecoveryCleanupFailure(
                failure,
                "The disconnect credentials could not be erased.",
            )
        }
        cancellation?.let { error ->
            localFailure?.let(error::addSuppressed)
            throw error
        }
        if (remoteFailure == null && localFailure == null && startingOwnerEpoch != null) {
            try {
                check(sessionStore.clearRecoveryRequired(MobileRecoveryReason.DISCONNECT)) {
                    "The completed disconnect warning did not match."
                }
                startupRecoveryError = null
            } catch (error: Throwable) {
                throw ApiException(
                    status = 500,
                    code = "local_disconnect_completion_failed",
                    message = "The disconnect completed, but its recovery journal could not be cleared.",
                    cause = error,
                )
            }
        }
        when {
            remoteFailure != null && localFailure != null -> {
                localFailure.addSuppressed(remoteFailure)
                throw ApiException(
                    status = 500,
                    code = "local_disconnect_incomplete",
                    message = "Neither remote revocation nor local credential erasure could be confirmed.",
                    cause = localFailure,
                )
            }
            localFailure != null -> {
                throw ApiException(
                    status = 500,
                    code = "local_disconnect_erasure_failed",
                    message = "Local credential erasure could not be confirmed.",
                    cause = localFailure,
                )
            }
            remoteFailure != null -> {
                throw ApiException(
                    status = (remoteFailure as? ApiException)?.status ?: 503,
                    code = "local_disconnect_remote_unconfirmed",
                    message = "Remote device revocation could not be confirmed.",
                    cause = remoteFailure,
                )
            }
        }
    }

    fun currentSession(): MobileSession? {
        if (startupCleanupFailure != null || liveRecoveryFailure != null) return null
        return try {
            sessionStore.load().also {
                cachedSession = it
                credentialDeviceLocked = false
            }
        } catch (_: CredentialDeviceLockedException) {
            // A process that already loaded the session can retain its
            // non-authoritative UI metadata while locked. Cryptographic use is
            // still blocked by Keystore until Android is unlocked.
            credentialDeviceLocked = true
            cachedSession
        }
    }

    fun isCredentialDeviceLocked(): Boolean = credentialDeviceLocked

    fun backgroundCredentialAccessState(): BackgroundCredentialAccessState {
        val mode = currentSession()?.mode ?: return BackgroundCredentialAccessState.REPAIR_REQUIRED
        return primeCredentialAccessState(mode)
    }

    fun primeCredentialAccessState(mode: DeviceMode): BackgroundCredentialAccessState {
        if (
            sessionStore.backgroundCredentialAccessState(mode) !=
            BackgroundCredentialAccessState.COMPATIBLE
        ) {
            return BackgroundCredentialAccessState.REPAIR_REQUIRED
        }
        return keyManager.backgroundCredentialAccessState(mode)
    }

    /**
     * The last answer, without a Keystore call or a wait. Anything but COMPATIBLE can also mean that
     * no good answer is known yet: call [backgroundCredentialAccessState] before acting on it.
     */
    fun cachedBackgroundCredentialAccessState(
        mode: DeviceMode? = cachedSession?.mode,
    ): BackgroundCredentialAccessState {
        if (startupCleanupFailure != null || liveRecoveryFailure != null) {
            return BackgroundCredentialAccessState.REPAIR_REQUIRED
        }
        val activeMode = mode ?: return BackgroundCredentialAccessState.REPAIR_REQUIRED
        if (cachedSession?.mode != activeMode) {
            return BackgroundCredentialAccessState.REPAIR_REQUIRED
        }
        val storeState = sessionStore.cachedBackgroundCredentialAccessState(activeMode)
            ?: return BackgroundCredentialAccessState.REPAIR_REQUIRED
        if (storeState != BackgroundCredentialAccessState.COMPATIBLE) {
            return BackgroundCredentialAccessState.REPAIR_REQUIRED
        }
        return keyManager.cachedBackgroundCredentialAccessState(activeMode)
            ?: BackgroundCredentialAccessState.REPAIR_REQUIRED
    }

    fun clearLocalConnection() {
        clearLocalConnectionFailure()?.let { throw it }
    }

    private fun clearLocalConnectionFailure(): Throwable? =
        synchronized(localCredentialStateLock) {
            clearLocalConnectionFailureLocked()
        }

    private fun clearLocalConnectionFailureLocked(): Throwable? {
        if (pairingKeyInFlight) return pairingInProgressFailure()
        cachedSession = null
        credentialDeviceLocked = false
        var failure: Throwable? = null
        val pairingJournalPresent = try {
            sessionStore.hasPairingInProgress()
        } catch (error: Throwable) {
            failure = error
            true
        }
        try {
            sessionStore.clear(deleteKey = true)
        } catch (error: Throwable) {
            if (failure == null) {
                failure = error
            } else {
                failure.addSuppressed(error)
            }
        }
        try {
            keyManager.reset()
        } catch (error: Throwable) {
            if (failure == null) {
                failure = error
            } else {
                failure.addSuppressed(error)
            }
        }
        if (failure == null && pairingJournalPresent) {
            try {
                check(sessionStore.cancelPairing()) {
                    "The interrupted pairing journal could not be cleared."
                }
            } catch (error: Throwable) {
                failure = error
            }
        }
        return failure
    }

    private fun clearLocalConnectionIfOwnedFailure(
        ownership: MobileSessionOwnership,
    ): OwnedConnectionCleanup = clearLocalConnectionIfOwnerEpochFailure(ownership.epoch)

    private fun clearLocalConnectionIfOwnerEpochFailure(
        ownerEpoch: Long?,
    ): OwnedConnectionCleanup =
        synchronized(localCredentialStateLock) {
            if (pairingKeyInFlight) {
                if (sessionStore.currentOwnerEpoch() == ownerEpoch) {
                    // Deleting the signing key now could strand a successful
                    // pairing response. Quarantine this owner immediately and
                    // settle its cleanup when the pairing exchange exits.
                    deferredCleanupOwnerEpochs += ownerEpoch
                }
                return@synchronized OwnedConnectionCleanup(
                    ownershipMatched = false,
                )
            }
            if (ownerEpoch == null) {
                if (sessionStore.currentOwnerEpoch() != null) {
                    return@synchronized OwnedConnectionCleanup(
                        ownershipMatched = false,
                    )
                }
                return@synchronized OwnedConnectionCleanup(
                    ownershipMatched = true,
                    failure = clearLocalConnectionFailureLocked(),
                )
            }
            val storeCleanup = sessionStore.clearIfOwnerEpoch(ownerEpoch, deleteKey = true)
            if (!storeCleanup.ownershipMatched) {
                return@synchronized OwnedConnectionCleanup(
                    ownershipMatched = false,
                )
            }
            cachedSession = null
            credentialDeviceLocked = false
            var failure = storeCleanup.failure
            try {
                keyManager.reset()
            } catch (error: Throwable) {
                if (failure == null) {
                    failure = error
                } else {
                    failure.addSuppressed(error)
                }
            }
            OwnedConnectionCleanup(
                ownershipMatched = true,
                failure = failure,
            )
        }

    private fun finishPairingLifecycle(): PairingLifecycleSettlement =
        synchronized(localCredentialStateLock) {
            pairingKeyInFlight = false
            val deferredOwners = deferredCleanupOwnerEpochs.toList()
            deferredCleanupOwnerEpochs.clear()
            var matchedCleanup = false
            var failure: Throwable? = null
            deferredOwners.forEach { ownerEpoch ->
                val cleanup = clearLocalConnectionIfOwnerEpochFailure(ownerEpoch)
                matchedCleanup = matchedCleanup || cleanup.ownershipMatched
                cleanup.failure?.let { cleanupFailure ->
                    if (failure == null) {
                        failure = cleanupFailure
                    } else {
                        failure.addSuppressed(cleanupFailure)
                    }
                }
            }
            PairingLifecycleSettlement(
                matchedCleanup = matchedCleanup,
                failure = failure,
            )
        }

    private fun cleanupIsDeferred(ownerEpoch: Long): Boolean =
        synchronized(localCredentialStateLock) {
            ownerEpoch in deferredCleanupOwnerEpochs
        }

    private suspend fun pairingStorageFailure(
        session: MobileSession,
        storageFailure: Exception,
    ): ApiException {
        // The server has already consumed the one-time grant at this point. The
        // validated in-memory credential and its matching signing key are the
        // only safe way to make one best-effort revocation attempt.
        val recoveryFailure = persistRecoveryRequired(
            reason = MobileRecoveryReason.PAIRING,
            failure = storageFailure,
        )
        if (recoveryFailure != null) {
            return ApiException(
                status = 500,
                code = "local_pairing_storage_failed",
                message = "The paired credentials could not be stored durably.",
                cause = storageFailure,
            )
        }
        var localFailure: Throwable? = try {
            // Remove persisted tokens before network cleanup. The signing key
            // remains just long enough to revoke the in-memory session; a process
            // death during that request therefore cannot recover a usable pair.
            synchronized(localCredentialStateLock) {
                cachedSession = null
                credentialDeviceLocked = false
                sessionStore.clear(deleteKey = true)
            }
            null
        } catch (error: Throwable) {
            error
        }
        var revocationCancellation: CancellationException? = null
        val revocationFailure = try {
            signed(
                session = session,
                token = session.accessToken,
                method = "POST",
                route = "/clm-mobile/v1/disconnect",
                query = emptyMap(),
                body = ByteArray(0),
            ).also { response ->
                decodeJson {
                    response.requireStatus(200)
                    JsonCodec.confirmedSuccess(response.body)
                }
            }
            null
        } catch (error: CancellationException) {
            revocationCancellation = error
            error
        } catch (error: Throwable) {
            error
        }
        try {
            synchronized(localCredentialStateLock) {
                keyManager.reset()
            }
        } catch (error: Throwable) {
            if (localFailure == null) {
                localFailure = error
            } else {
                localFailure.addSuppressed(error)
            }
        }
        if (revocationFailure == null && localFailure == null) {
            try {
                check(sessionStore.cancelPairing()) {
                    "The completed pairing cleanup journal could not be cleared."
                }
                check(sessionStore.clearRecoveryRequired(MobileRecoveryReason.PAIRING)) {
                    "The completed pairing recovery warning did not match."
                }
                startupRecoveryError = null
            } catch (error: Throwable) {
                localFailure = error
            }
        }
        localFailure?.let { failure ->
            promoteRecoveryCleanupFailure(
                failure,
                "The failed pairing credentials could not be erased completely.",
            )
        }
        revocationCancellation?.let { cancellation ->
            cancellation.addSuppressed(storageFailure)
            localFailure?.let(cancellation::addSuppressed)
            throw cancellation
        }
        revocationFailure?.let(storageFailure::addSuppressed)
        localFailure?.let(storageFailure::addSuppressed)
        return ApiException(
            status = 500,
            code = "local_pairing_storage_failed",
            message = "The paired credentials could not be stored durably.",
            cause = storageFailure,
        )
    }

    private suspend fun tryPair(
        details: PairingDetails,
        deviceName: String,
        appVersion: String,
    ): Result<MobileSession> = runCatching {
        val body = CanonicalJson.encode(
            mapOf(
                "pairingCode" to details.pairingCode,
                "pairingVersion" to details.contractVersion,
                "mode" to details.mode.wireValue,
                "publicKey" to keyManager.publicKeyBase64(details.mode),
                "deviceName" to deviceName.trim().take(120),
                "platform" to "android",
                "appVersion" to appVersion.take(40),
            ),
        ).toByteArray(Charsets.UTF_8)
        try {
            check(sessionStore.markPairingStarted()) {
                "The pairing request could not be journaled securely."
            }
        } catch (error: Throwable) {
            val failure = ApiException(
                status = 500,
                code = "local_pairing_storage_failed",
                message = "The pairing request could not be journaled before dispatch.",
                cause = error,
            )
            resetUncertainPairingKey(failure)
            throw failure
        }
        val response = try {
            request(
                MobileHttpRequest(
                    url = "${details.server}/pair",
                    method = "POST",
                    body = body,
                    headers = emptyMap(),
                ),
            )
        } catch (error: CancellationException) {
            persistRecoveryRequired(
                reason = MobileRecoveryReason.PAIRING,
                failure = error,
            )
            resetUncertainPairingKey(error)
            throw error
        } catch (error: IOException) {
            throw invalidateUncertainPairing(error)
        } catch (error: Exception) {
            // A transport implementation can fail with a runtime exception
            // after dispatch. Without an HTTP response, grant consumption is
            // just as ambiguous as a lost IO response.
            throw invalidateUncertainPairing(error)
        }
        if (response.status != 201) {
            val failure = response.failureForExpectedStatus(201)
            if (isDefinitivePairingRejection(failure.status, failure.code)) {
                try {
                    check(sessionStore.cancelPairing()) {
                        "The rejected pairing journal could not be cleared."
                    }
                } catch (error: Throwable) {
                    val journalFailure = ApiException(
                        status = 500,
                        code = "local_pairing_storage_failed",
                        message = "The rejected pairing could not be settled locally.",
                        cause = error,
                    )
                    journalFailure.addSuppressed(failure)
                    resetUncertainPairingKey(journalFailure)
                    throw journalFailure
                }
                throw failure
            }
            throw invalidateUncertainPairing(failure)
        }
        try {
            // WordPress has used up the one-time code by now, so this decode
            // must not be a cancellation point: a caller that goes away here
            // would otherwise lose a connection the server already holds.
            withContext(NonCancellable + decodeDispatcher) {
                JsonCodec.credentials(
                    server = details.server,
                    raw = response.body,
                    expectedMode = details.mode,
                )
            }
        } catch (error: Exception) {
            throw IllegalArgumentException(
                error.message ?: "The pairing response was invalid.",
                error,
            )
        }
    }

    private fun invalidateUncertainPairing(cause: Throwable): ApiException {
        val failure = ApiException(
            status = (cause as? ApiException)?.status ?: 502,
            code = "local_pairing_outcome_uncertain",
            message = "The pairing request was dispatched, but its server outcome is uncertain.",
            cause = cause,
        )
        persistRecoveryRequired(
            reason = MobileRecoveryReason.PAIRING,
            failure = failure,
        )
        resetUncertainPairingKey(failure)
        return failure
    }

    /**
     * These exact backend responses are emitted before grant consumption or
     * after the pairing transaction has definitely rolled back. Status alone
     * is insufficient because a proxy can synthesize an unrelated 4xx.
     */
    private fun isDefinitivePairingRejection(status: Int, code: String): Boolean =
        status to code in DEFINITIVE_PAIRING_REJECTIONS

    private fun resetUncertainPairingKey(failure: Throwable) {
        runCatching {
            synchronized(localCredentialStateLock) {
                keyManager.reset()
            }
        }.exceptionOrNull()?.let { resetFailure ->
            failure.addSuppressed(resetFailure)
            promoteRecoveryCleanupFailure(
                resetFailure,
                "The uncertain pairing key could not be erased.",
            )
        }
    }

    private fun recoverInterruptedPairing(): ApiException {
        var cleanupFailure = persistRecoveryRequired(MobileRecoveryReason.PAIRING)
        if (cleanupFailure == null) {
            cleanupFailure = clearLocalConnectionFailure()
        }
        val failure = cleanupFailure?.let {
            ApiException(
                status = 500,
                code = "local_startup_erasure_failed",
                message = "Interrupted pairing credentials could not be erased completely.",
                cause = it,
            )
        } ?: ApiException(
            status = 401,
            code = "local_pairing_interrupted",
            message = "A prior pairing request was interrupted.",
        )
        startupRecoveryError = failure
        if (cleanupFailure != null) {
            liveRecoveryFailure = failure
        }
        return failure
    }

    private fun persistRecoveryRequired(
        reason: MobileRecoveryReason,
        failure: Throwable? = null,
    ): Throwable? {
        val persistenceFailure = runCatching {
            check(sessionStore.markRecoveryRequired(reason)) {
                "The mobile recovery warning could not be stored."
            }
        }.exceptionOrNull()
        persistenceFailure?.let { error ->
            failure?.addSuppressed(error)
            val barrier = ApiException(
                status = 500,
                code = "local_startup_erasure_failed",
                message = "The uncertain credential warning could not be stored before cleanup.",
                cause = error,
            )
            liveRecoveryFailure = barrier
            startupRecoveryError = barrier
        }
        if (persistenceFailure == null) {
            startupRecoveryError = recoveryRequiredFailure(reason)
        }
        return persistenceFailure
    }

    private fun recoveryRequiredFailure(reason: MobileRecoveryReason): ApiException =
        when (reason) {
            MobileRecoveryReason.PAIRING -> ApiException(
                status = 401,
                code = "local_pairing_interrupted",
                message = "A prior pairing request was interrupted.",
            )
            MobileRecoveryReason.REFRESH -> ApiException(
                status = 401,
                code = "local_refresh_interrupted",
                message = "A prior credential refresh was interrupted.",
            )
            MobileRecoveryReason.DISCONNECT -> ApiException(
                status = 401,
                code = "local_disconnect_interrupted",
                message = "A prior disconnect request was interrupted.",
            )
            MobileRecoveryReason.UNKNOWN -> ApiException(
                status = 401,
                code = "local_mobile_recovery_required",
                message = "A prior credential change was interrupted.",
            )
        }

    /**
     * Every signed request reads the credentials and signs with the
     * hardware-backed key (StrongBox where the phone has one). The signature
     * is a slow Keystore call each time. The credential read decrypts with the
     * Keystore only when the session store has no current copy in memory (a
     * cold start, after a lock on an Android 15+ administrator phone, after a
     * save by another store). On the main thread the ten requests of an app
     * start froze the loading spinner for seconds, so they run on an I/O
     * thread instead.
     */
    private suspend fun authenticated(
        method: String,
        route: String,
        query: Map<String, Any?> = emptyMap(),
        body: ByteArray = ByteArray(0),
        expectedOwner: ExpectedConnectionOwner? = null,
        expectedStatus: Int? = null,
    ): String = withContext(Dispatchers.IO) {
        authenticatedOnWorker(method, route, query, body, expectedOwner, expectedStatus)
    }

    /**
     * Runs JSON nesting checks and [JsonCodec] decoding on [decodeDispatcher] so
     * response parsing never blocks the caller's main thread.
     */
    private suspend fun <T> decodeJson(decode: () -> T): T = withContext(decodeDispatcher) {
        decode()
    }

    /**
     * Performs an authenticated HTTP request on [Dispatchers.IO] and decodes the
     * JSON response on [decodeDispatcher] without bouncing back to the caller's
     * dispatcher in between.
     */
    private suspend fun <T> authenticatedJson(
        method: String,
        route: String,
        query: Map<String, Any?> = emptyMap(),
        body: ByteArray = ByteArray(0),
        expectedOwner: ExpectedConnectionOwner? = null,
        expectedStatus: Int? = null,
        decode: (String) -> T,
    ): T = withContext(Dispatchers.IO) {
        val raw = authenticatedOnWorker(method, route, query, body, expectedOwner, expectedStatus)
        withContext(decodeDispatcher) {
            decode(raw)
        }
    }

    private fun loadAuthenticatedOwnership(): MobileSessionOwnership {
        synchronized(localCredentialStateLock) {
            startupCleanupFailure?.let { throw it }
            liveRecoveryFailure?.let { throw it }
            if (pairingKeyInFlight) throw pairingInProgressFailure()
        }
        val original = sessionStore.loadWithOwnership()
            ?: throw ApiException(401, "local_session_missing", "Not paired")
        synchronized(localCredentialStateLock) {
            startupCleanupFailure?.let { throw it }
            liveRecoveryFailure?.let { throw it }
            if (pairingKeyInFlight) throw pairingInProgressFailure()
            if (original.epoch in deferredCleanupOwnerEpochs) {
                throw sessionOwnershipChanged()
            }
        }
        return original
    }

    private suspend fun authenticatedOnWorker(
        method: String,
        route: String,
        query: Map<String, Any?>,
        body: ByteArray,
        expectedOwner: ExpectedConnectionOwner?,
        expectedStatus: Int?,
    ): String {
        val original = loadAuthenticatedOwnership()
        if (expectedOwner != null && original.epoch != expectedOwner.epoch) {
            throw sessionOwnershipChanged()
        }
        var active = if (accessNeedsRefresh(original.session)) {
            refresh(original)
        } else {
            original
        }
        var response = signed(
            active.session,
            active.session.accessToken,
            method,
            route,
            query,
            body,
        )
        if (response.status == 401 && JsonCodec.error(response.body).first == MOBILE_AUTH_FAILED_CODE) {
            active = refresh(active)
            response = signed(
                active.session,
                active.session.accessToken,
                method,
                route,
                query,
                body,
            )
        }
        if (expectedStatus == null) {
            response.requireSuccess()
        } else {
            response.requireStatus(expectedStatus)
        }
        val stillOwned = synchronized(localCredentialStateLock) {
            active.epoch !in deferredCleanupOwnerEpochs &&
                sessionStore.isCurrentOwner(active)
        }
        if (!stillOwned) {
            throw sessionOwnershipChanged()
        }
        return response.body
    }

    /** [authenticated] for a binary response, which is wiped if the caller has gone. */
    /**
     * A PDF from [route]: refused (and its bytes wiped) unless the server says it is a PDF
     * and it starts like one. [asStored] takes a congregation's own file, with any number of bytes after
     * its end. The caller owns the returned bytes.
     */
    private suspend fun authenticatedPdf(
        route: String,
        query: Map<String, Any?>,
        invalidMessage: String,
        asStored: Boolean = false,
    ): MobileBinaryHttpResponse {
        val response = authenticatedBinary(
            method = "GET",
            route = route,
            query = query,
            expectedStatus = 200,
            accept = BINARY_ACCEPT_PDF,
            maxBytes = MAX_FIELD_SERVICE_REPORT_PDF_BYTES,
        )
        val mediaType = response.contentType
            ?.substringBefore(';')
            ?.trim()
            ?.lowercase(Locale.ROOT)
        val isPdf = if (asStored) isPdfDocument(response.body, endBytes = response.body.size) else isPdfDocument(response.body)
        if (mediaType != BINARY_ACCEPT_PDF || !isPdf) {
            response.body.fill(0)
            throw ApiException(status = 502, code = "local_invalid_report_pdf", message = invalidMessage)
        }
        return response
    }

    private suspend fun authenticatedBinary(
        method: String,
        route: String,
        query: Map<String, Any?> = emptyMap(),
        body: ByteArray = ByteArray(0),
        expectedStatus: Int,
        accept: String = BINARY_ACCEPT_JPEG,
        maxBytes: Int = MAX_TERRITORY_MAP_CARD_BYTES,
        first: Boolean = false,
    ): MobileBinaryHttpResponse {
        val delivered = AtomicReference<MobileBinaryHttpResponse?>(null)
        try {
            return withContext(Dispatchers.IO) {
                authenticatedBinaryOnWorker(method, route, query, body, expectedStatus, accept, maxBytes, first).also(delivered::set)
            }
        } catch (error: CancellationException) {
            // The response arrived but the caller was cancelled before receiving it.
            delivered.get()?.body?.fill(0)
            throw error
        }
    }

    private suspend fun authenticatedBinaryOnWorker(
        method: String,
        route: String,
        query: Map<String, Any?>,
        body: ByteArray,
        expectedStatus: Int,
        accept: String,
        maxBytes: Int,
        first: Boolean,
    ): MobileBinaryHttpResponse {
        val original = loadAuthenticatedOwnership()
        var active = if (accessNeedsRefresh(original.session)) {
            refresh(original)
        } else {
            original
        }
        var response = signedBinary(
            active.session,
            active.session.accessToken,
            method,
            route,
            query,
            body,
            accept,
            maxBytes,
            first,
        )
        if (response.status == 401 && response.toException().code == MOBILE_AUTH_FAILED_CODE) {
            response.body.fill(0)
            active = refresh(active)
            response = signedBinary(
                active.session,
                active.session.accessToken,
                method,
                route,
                query,
                body,
                accept,
                maxBytes,
                first,
            )
        }
        try {
            if (response.body.size > maxBytes) {
                throw if (maxBytes == MAX_TERRITORY_MAP_CARD_BYTES) {
                    invalidTerritoryMapCard("The territory map-card response was too large.")
                } else {
                    ApiException(502, "local_response_too_large", "The server response was too large.")
                }
            }
            response.requireStatus(expectedStatus)
            val stillOwned = synchronized(localCredentialStateLock) {
                active.epoch !in deferredCleanupOwnerEpochs &&
                    sessionStore.isCurrentOwner(active)
            }
            if (!stillOwned) {
                throw sessionOwnershipChanged()
            }
            return response
        } catch (error: Throwable) {
            response.body.fill(0)
            throw error
        }
    }

    private fun accessNeedsRefresh(session: MobileSession): Boolean {
        val expiresAt = try {
            LocalDateTime.parse(session.accessExpiresAt, CREDENTIAL_TIME_FORMAT)
                .toEpochSecond(ZoneOffset.UTC)
        } catch (_: DateTimeParseException) {
            return true
        }
        return expiresAt <= nowMillis() / 1_000L + ACCESS_REFRESH_LEEWAY_SECONDS
    }

    private suspend fun refresh(
        failed: MobileSessionOwnership,
    ): MobileSessionOwnership = refreshMutex.withLock {
        val current = synchronized(localCredentialStateLock) {
            if (pairingKeyInFlight) throw pairingInProgressFailure()
            sessionStore.loadWithOwnership()
                ?: throw ApiException(401, "local_session_missing", "Not paired")
        }
        if (cleanupIsDeferred(current.epoch)) {
            throw sessionOwnershipChanged()
        }
        if (current.epoch != failed.epoch) {
            throw sessionOwnershipChanged()
        }
        if (current.session.accessToken != failed.session.accessToken) {
            return@withLock current
        }
        // From the journal write to the saved credential, the refresh is not
        // interrupted by the caller being cancelled (a closed screen, or
        // WorkManager stopping a reminder check when the network drops). A
        // cancellation there would throw away an answer that already rotated
        // the one-use credential, or erase credentials that were never sent.
        // The caller sees its cancellation at its next suspension point.
        withContext(NonCancellable) {
            // This synchronous durable write must complete before a request carrying
            // the rotating credential can leave the process.
            if (!sessionStore.markRefreshStarted(current)) {
                throw sessionOwnershipChanged()
            }
            val sentAt = nowMillis()
            val response = try {
                signed(
                    session = current.session,
                    token = current.session.refreshToken,
                    method = "POST",
                    route = "/clm-mobile/v1/token/refresh",
                    query = emptyMap(),
                    body = ByteArray(0),
                )
            } catch (error: CredentialDeviceLockedException) {
                // Signing failed before MobileTransport was invoked, so the
                // one-use refresh credential is provably still current.
                try {
                    if (!sessionStore.cancelRefresh(current)) {
                        throw sessionOwnershipChanged(error)
                    }
                } catch (journalError: Exception) {
                    if (journalError is ApiException && journalError.code == "local_session_changed") {
                        throw journalError
                    }
                    // A journal left behind only makes the next renewal a retry
                    // with this same, provably unspent, token.
                    error.addSuppressed(journalError)
                }
                throw error
            } catch (error: MobileRequestNotSentException) {
                // The connection never opened (no network, DNS, connect or TLS
                // failure), so the request never reached WordPress and the
                // one-use refresh credential is provably still current.
                try {
                    if (!sessionStore.cancelRefresh(current)) {
                        throw sessionOwnershipChanged(error)
                    }
                } catch (journalError: Exception) {
                    if (journalError is ApiException && journalError.code == "local_session_changed") {
                        throw journalError
                    }
                    error.addSuppressed(journalError)
                }
                throw error
            } catch (error: CancellationException) {
                // The renewal may have reached WordPress. Keep the token and the
                // journal: the next renewal retries with it (see refreshUnconfirmed).
                throw error
            } catch (error: IOException) {
                // WordPress may have renewed the login although its answer never
                // arrived. The next renewal retries with this same token, which
                // WordPress accepts while the login it issued is still unused.
                throw refreshUnconfirmed(error, current)
            } catch (error: Exception) {
                throw refreshUnconfirmed(error, current)
            }
            val responseErrorCode = if (response.status !in 200..299) {
                JsonCodec.error(response.body).first
            } else {
                ""
            }
            if (response.status == 401 && responseErrorCode == MOBILE_AUTH_FAILED_CODE) {
                // Only the plugin's own refusal ends the connection. Any other 401
                // or 403 (a firewall, a security plugin, a site set to private, a
                // sign-in page) says nothing about this phone and is handled below
                // like every other unexpected answer: the login stays for a retry.
                val failure = response.toException()
                if (clockDisagreesWithSite(response, sentAt)) {
                    // The plugin checks the request's timestamp before it looks at
                    // the token, so a wrong clock is refused with this same answer
                    // and the token is still current. Erasing here would unpair a
                    // phone whose only fault is its date and time.
                    throw refusedForClock(failure, current)
                }
                val cleanup = clearLocalConnectionIfOwnedFailure(current)
                if (!cleanup.ownershipMatched) {
                    throw sessionOwnershipChanged(failure)
                }
                cleanup.failure?.let(failure::addSuppressed)
                throw failure
            }
            val refreshProvablyNotRotated =
                (response.status == 429 && responseErrorCode == "clm_rate_limited") ||
                    (
                        response.status == 503 &&
                            responseErrorCode == "clm_mobile_refresh_not_rotated"
                        )
            if (refreshProvablyNotRotated) {
                // The limiter runs before refresh, while the exact 503 is emitted
                // only after the plugin re-reads the authoritative device row and
                // proves the one-use token is still current.
                val failure = response.toException()
                try {
                    if (!sessionStore.cancelRefresh(current)) {
                        throw sessionOwnershipChanged(failure)
                    }
                } catch (error: Exception) {
                    if (error is ApiException && error.code == "local_session_changed") {
                        throw error
                    }
                    throw refreshUnconfirmed(error, current)
                }
                throw failure
            }
            if (response.status != 200) {
                // A proxy or server can replace a committed refresh response with a
                // redirect, timeout, client error, server error, or a different 2xx
                // status, and can answer 401 or 403 itself before the plugin runs.
                // Unless the response is a known outcome above, whether the
                // one-use credential was spent is unknown: keep it and the journal
                // for the next renewal (see refreshUnconfirmed).
                throw refreshUnconfirmed(
                    response.failureForExpectedStatus(200),
                    current,
                )
            }
            val refreshed = try {
                decodeJson {
                    JsonCodec.credentials(
                        server = current.session.server,
                        raw = response.body,
                        expectedDeviceId = current.session.deviceId,
                        expectedMode = current.session.mode,
                        expectedScopes = current.session.scopes,
                    )
                }.also { rotated ->
                    val retiredTokens = setOf(
                        current.session.accessToken,
                        current.session.refreshToken,
                    )
                    require(
                        rotated.accessToken !in retiredTokens &&
                            rotated.refreshToken !in retiredTokens,
                    ) { "The refresh response reused a retired credential" }
                }
            } catch (error: Exception) {
                throw refreshUnconfirmed(error, current)
            }
            val replaced = try {
                synchronized(localCredentialStateLock) {
                    sessionStore.replaceIfOwned(current, refreshed).also { saved ->
                        if (saved) cachedSession = refreshed
                    }
                }
            } catch (error: Exception) {
                throw refreshUnconfirmed(error, current)
            }
            if (!replaced) {
                throw sessionOwnershipChanged()
            }
            current.copy(session = refreshed)
        }
    }

    /**
     * The renewal may or may not have reached WordPress, or its answer could
     * not be kept. The previous login and the renewal journal both stay: the
     * next renewal sends the same refresh token again, and WordPress either
     * renews normally (the first attempt never arrived) or renews once more
     * because the login it issued was never used (Mobile::authenticate()).
     * Only the plugin's own refusal of a renewal (401 clm_mobile_auth_failed)
     * erases the connection, and not while this phone's clock is wrong
     * (see refusedForClock).
     */
    private fun refreshUnconfirmed(
        cause: Throwable,
        ownership: MobileSessionOwnership,
    ): ApiException {
        val stillOwned = synchronized(localCredentialStateLock) {
            sessionStore.isCurrentOwner(ownership)
        }
        if (!stillOwned) return sessionOwnershipChanged(cause)
        return ApiException(
            status = 503,
            code = REFRESH_UNCONFIRMED_CODE,
            message = "The secure connection could not be renewed just now.",
            cause = cause,
        )
    }

    /**
     * Whether this phone's clock is far enough from the answer's Date for the site to refuse its requests, now or
     * when the request was signed ([sentAt]): a phone that starts with a wrong clock corrects it as it goes online.
     */
    private fun clockDisagreesWithSite(response: MobileHttpResponse, sentAt: Long): Boolean {
        val serverTime = response.serverTimeMillis ?: return false
        return listOf(sentAt, nowMillis()).any { abs(it - serverTime) >= CLOCK_SKEW_REFUSAL_MILLIS }
    }

    /**
     * The plugin refused a renewal while this phone's clock was wrong. The login and the
     * renewal journal stay, as in [refreshUnconfirmed]: the token was not spent, and the
     * next renewal sends it again. A phone that was also revoked loses nothing by this,
     * because the plugin refuses it again, and then erases it, once the clock is right.
     * The 503 makes the background checks try again later instead of resetting.
     */
    private fun refusedForClock(
        cause: Throwable,
        ownership: MobileSessionOwnership,
    ): ApiException {
        val stillOwned = synchronized(localCredentialStateLock) {
            sessionStore.isCurrentOwner(ownership)
        }
        if (!stillOwned) return sessionOwnershipChanged(cause)
        return ApiException(
            status = 503,
            code = CLOCK_SKEW_CODE,
            message = "This phone’s date and time do not match the congregation site’s.",
            cause = cause,
        )
    }

    private fun promoteRecoveryCleanupFailure(
        cause: Throwable,
        message: String,
    ) {
        val barrier = ApiException(
            status = 500,
            code = "local_startup_erasure_failed",
            message = message,
            cause = cause,
        )
        liveRecoveryFailure = barrier
        startupRecoveryError = barrier
    }

    private fun sessionOwnershipChanged(
        cause: Throwable? = null,
    ): ApiException = ApiException(
        status = 409,
        code = "local_session_changed",
        message = "The local mobile session changed while a request was in progress.",
        cause = cause,
    )

    private fun pairingInProgressFailure(): ApiException = ApiException(
        status = 409,
        code = "local_pairing_in_progress",
        message = "A pairing exchange is already in progress.",
    )

    private suspend fun signed(
        session: MobileSession,
        token: String,
        method: String,
        route: String,
        query: Map<String, Any?>,
        body: ByteArray,
    ): MobileHttpResponse = signedRequest(
        session = session,
        token = token,
        method = method,
        route = route,
        query = query,
        body = body,
        dispatch = ::request,
    )

    private suspend fun signedBinary(
        session: MobileSession,
        token: String,
        method: String,
        route: String,
        query: Map<String, Any?>,
        body: ByteArray,
        accept: String = BINARY_ACCEPT_JPEG,
        maxBytes: Int = MAX_TERRITORY_MAP_CARD_BYTES,
        first: Boolean = false,
    ): MobileBinaryHttpResponse = signedRequest(
        session = session,
        token = token,
        method = method,
        route = route,
        query = query,
        body = body,
        accept = accept,
        maxResponseBytes = maxBytes,
        first = first,
        dispatch = ::requestBinary,
    )

    private suspend fun <T> signedRequest(
        session: MobileSession,
        token: String,
        method: String,
        route: String,
        query: Map<String, Any?>,
        body: ByteArray,
        accept: String = BINARY_ACCEPT_JPEG,
        maxResponseBytes: Int = MAX_TERRITORY_MAP_CARD_BYTES,
        first: Boolean = false,
        dispatch: suspend (MobileHttpRequest) -> T,
    ): T {
        val timestamp = (nowMillis() / 1000L).toString()
        val nonceBytes = ByteArray(18).also(random::nextBytes)
        val nonce = CanonicalJson.base64Url(nonceBytes)
        val canonical = CanonicalJson.request(method, route, query, body, timestamp, nonce, token)
        val signature = CanonicalJson.base64Url(
            try {
                keyManager.sign(canonical, session.mode)
            } catch (error: CredentialDeviceLockedException) {
                // Keystore says the phone is locked even though the session
                // was readable (Keyguard and Keystore change state at slightly
                // different moments). Drop the store's decrypted copy so the
                // next read asks Keystore again and reports the lock.
                sessionStore.forgetDecryptedSession()
                throw error
            },
        )
        val queryString = query.entries
            .sortedBy { it.key }
            .joinToString("&") { (key, value) -> "${encodeQuery(key)}=${encodeQuery(value.toString())}" }
        val url = buildString {
            append(session.server)
            append(route.removePrefix("/clm-mobile/v1"))
            if (queryString.isNotEmpty()) append('?').append(queryString)
        }
        return dispatch(
            MobileHttpRequest(
                url = url,
                method = method,
                body = body,
                headers = mapOf(
                    "Authorization" to "Bearer $token",
                    "X-CLM-Device-ID" to session.deviceId,
                    "X-CLM-Timestamp" to timestamp,
                    "X-CLM-Nonce" to nonce,
                    "X-CLM-Signature" to signature,
                    "X-CLM-App-Version" to BuildConfig.VERSION_NAME,
                ),
                accept = accept,
                maxResponseBytes = maxResponseBytes,
                first = first,
            ),
        )
    }

    private suspend fun request(request: MobileHttpRequest): MobileHttpResponse =
        resendingEdgeRefusals(isEdgeRefusal = MobileHttpResponse::isEdgeRefusal) {
            transport?.invoke(request) ?: execute(
                url = request.url,
                method = request.method,
                body = request.body,
                headers = request.headers,
            )
        }

    private suspend fun requestBinary(request: MobileHttpRequest): MobileBinaryHttpResponse =
        resendingEdgeRefusals(
            isEdgeRefusal = MobileBinaryHttpResponse::isEdgeRefusal,
            discard = { it.body.fill(0) },
            first = request.first,
        ) {
            binaryTransport?.invoke(request) ?: executeBinary(
                url = request.url,
                method = request.method,
                body = request.body,
                headers = request.headers,
                accept = request.accept,
                maxBytes = request.maxResponseBytes,
                readTimeoutMillis = request.readTimeoutMillis,
            )
        }

    /**
     * Send at most [MAX_PARALLEL_REQUESTS] requests at once, and resend one the
     * hosting provider refused.
     *
     * WordPress.com answers HTTP 429 itself when one network address has about
     * ten requests in progress, and phones at the Kingdom Hall share one
     * address. That refusal comes before WordPress runs, so the request was
     * never seen: its nonce and any one-use refresh token are still unused, and
     * sending the same signed request again is safe. The plugin's own 429
     * (JSON, "clm_rate_limited") is final and is returned as before.
     */
    private suspend fun <T> resendingEdgeRefusals(
        isEdgeRefusal: (T) -> Boolean,
        discard: (T) -> Unit = {},
        first: Boolean = false,
        send: suspend () -> T,
    ): T {
        var attempt = 0
        while (true) {
            val response = requestPermits.withPermit(first) { send() }
            if (!isEdgeRefusal(response) || attempt >= EDGE_REFUSAL_RESENDS) return response
            discard(response)
            attempt += 1
            edgeRefusalPause(attempt)
        }
    }

    private suspend fun execute(
        url: String,
        method: String,
        body: ByteArray,
        headers: Map<String, String>,
    ): MobileHttpResponse = coroutineScope {
        val connection = URL(url).openConnection() as HttpURLConnection
        // As in executeBinary: blocking HttpURLConnection reads do not react to
        // cancellation, so this sibling disconnects the socket when the request
        // is cancelled and the worker thread (and its request permit) is freed.
        val disconnectOnCancellation = launch(start = CoroutineStart.UNDISPATCHED) {
            try {
                awaitCancellation()
            } finally {
                connection.disconnect()
            }
        }
        try {
            withContext(Dispatchers.IO) {
                connection.requestMethod = method
                connection.instanceFollowRedirects = false
                connection.connectTimeout = 15_000
                // The last of a notice's files may still be on its way when the wait for the answer starts.
                connection.readTimeout = if (body.size > LARGE_REQUEST_BYTES) LARGE_REQUEST_READ_TIMEOUT_MILLIS else 20_000
                connection.useCaches = false
                connection.setRequestProperty("Accept", "application/json")
                connection.setRequestProperty("Cache-Control", "no-store")
                connection.setRequestProperty("User-Agent", "CongregationAssistant-Android")
                headers.forEach(connection::setRequestProperty)
                if (body.isNotEmpty()) {
                    connection.doOutput = true
                    connection.setFixedLengthStreamingMode(body.size)
                    connection.setRequestProperty("Content-Type", "application/json; charset=utf-8")
                }
                // Open the connection before sending anything, so a failure to
                // reach the server is told apart from a request that was sent.
                try {
                    connection.connect()
                } catch (error: IOException) {
                    throw if (error.meansConnectionNeverOpened()) MobileRequestNotSentException(error) else error
                }
                if (body.isNotEmpty()) {
                    connection.outputStream.use { it.write(body) }
                }
                val status = connection.responseCode
                if (connection.contentLengthLong > MAX_RESPONSE_BYTES) {
                    throw IOException("The server response was too large")
                }
                val stream = if (status in 200..299) connection.inputStream else connection.errorStream
                val responseBody = stream?.use(::readBounded)?.toString(Charsets.UTF_8).orEmpty()
                MobileHttpResponse(status, responseBody, connection.date.takeIf { it > 0L })
            }
        } finally {
            disconnectOnCancellation.cancelAndJoin()
            connection.disconnect()
        }
    }

    private suspend fun executeBinary(
        url: String,
        method: String,
        body: ByteArray,
        headers: Map<String, String>,
        accept: String,
        maxBytes: Int,
        readTimeoutMillis: Int,
    ): MobileBinaryHttpResponse {
        val completedResponse = AtomicReference<MobileBinaryHttpResponse?>(null)
        val response = try {
            coroutineScope {
                val connection = URL(url).openConnection() as HttpURLConnection
                // HttpURLConnection reads are blocking and do not reliably
                // react to coroutine cancellation. This sibling is cancelled
                // with the request and disconnects the socket immediately so
                // the reader reaches its zeroizing finally block promptly.
                val disconnectOnCancellation = launch(start = CoroutineStart.UNDISPATCHED) {
                    try {
                        awaitCancellation()
                    } finally {
                        connection.disconnect()
                    }
                }
                try {
                    withContext(Dispatchers.IO) {
                        var responseBody: ByteArray? = null
                        var stream: InputStream? = null
                        try {
                            connection.requestMethod = method
                            connection.instanceFollowRedirects = false
                            connection.connectTimeout = 15_000
                            connection.readTimeout = readTimeoutMillis
                            connection.useCaches = false
                            connection.setRequestProperty("Accept", accept)
                            connection.setRequestProperty("Cache-Control", "no-store")
                            connection.setRequestProperty("User-Agent", "CongregationAssistant-Android")
                            headers.forEach(connection::setRequestProperty)
                            if (body.isNotEmpty()) {
                                connection.doOutput = true
                                connection.setFixedLengthStreamingMode(body.size)
                                connection.setRequestProperty("Content-Type", "application/json; charset=utf-8")
                                connection.outputStream.use { it.write(body) }
                            }
                            val status = connection.responseCode
                            stream = if (status in 200..299) {
                                connection.inputStream
                            } else {
                                connection.errorStream
                            }
                            responseBody = stream?.let { input ->
                                if (status in 200..299) {
                                    readTerritoryMapCardBounded(
                                        input = input,
                                        declaredLength = connection.contentLengthLong,
                                        maxBytes = maxBytes,
                                    )
                                } else {
                                    readErrorBodyPrefix(input, MAX_BINARY_ERROR_BODY_BYTES + 1)
                                }
                            } ?: ByteArray(0)
                            stream?.close()
                            stream = null
                            MobileBinaryHttpResponse(
                                status = status,
                                body = requireNotNull(responseBody),
                                contentType = connection.contentType,
                                contentDisposition = connection.getHeaderField("Content-Disposition"),
                            ).also { completed ->
                                completedResponse.set(completed)
                                responseBody = null
                            }
                        } finally {
                            try {
                                stream?.close()
                            } finally {
                                responseBody?.fill(0)
                            }
                        }
                    }
                } finally {
                    disconnectOnCancellation.cancelAndJoin()
                    connection.disconnect()
                }
            }
        } catch (error: Throwable) {
            completedResponse.getAndSet(null)?.body?.fill(0)
            throw error
        }
        completedResponse.compareAndSet(response, null)
        return response
    }

    private fun readBounded(input: java.io.InputStream): ByteArray {
        val output = ByteArrayOutputStream()
        val buffer = ByteArray(8_192)
        var total = 0
        while (true) {
            val count = input.read(buffer)
            if (count < 0) break
            total += count
            if (total > MAX_RESPONSE_BYTES) throw IOException("The server response was too large")
            output.write(buffer, 0, count)
        }
        return output.toByteArray()
    }

    private fun validateTerritoryMapCard(
        body: ByteArray,
        mediaType: String?,
        reference: TerritoryMapCardReference,
    ) {
        if (mediaType != "image/jpeg") {
            throw invalidTerritoryMapCard("The territory map-card response was not a JPEG image.")
        }
        if (body.isEmpty() || body.size > MAX_TERRITORY_MAP_CARD_BYTES) {
            throw invalidTerritoryMapCard("The territory map-card response size was invalid.")
        }
        if (body.size != reference.byteSize) {
            throw invalidTerritoryMapCard("The territory map-card size did not match its signed reference.")
        }
        if (
            body.size < 4 ||
            body[0] != 0xff.toByte() ||
            body[1] != 0xd8.toByte() ||
            body[body.lastIndex - 1] != 0xff.toByte() ||
            body[body.lastIndex] != 0xd9.toByte()
        ) {
            throw invalidTerritoryMapCard("The territory map-card JPEG signature was invalid.")
        }
        val (width, height) = territoryJpegDimensions(body)
        if (width != reference.width || height != reference.height) {
            throw invalidTerritoryMapCard(
                "The territory map-card image dimensions did not match its signed reference.",
            )
        }
        val revision = CanonicalJson.sha256Hex(body)
        if (revision != reference.revision) {
            throw invalidTerritoryMapCard("The territory map-card digest did not match its signed reference.")
        }
    }

    /**
     * Reads only bounded JPEG marker metadata. No bitmap allocation or image
     * decoding is allowed before the signed map-card dimensions are verified.
     */
    private fun territoryJpegDimensions(body: ByteArray): Pair<Int, Int> {
        var index = 2
        var segmentCount = 0
        var dimensions: Pair<Int, Int>? = null
        while (index < body.size - 1) {
            segmentCount += 1
            if (segmentCount > MAX_TERRITORY_JPEG_SEGMENTS) {
                throw invalidTerritoryMapCard("The territory map-card contained too many JPEG segments.")
            }
            if ((body[index].toInt() and 0xff) != JPEG_MARKER_PREFIX) {
                throw invalidTerritoryMapCard("The territory map-card JPEG markers were invalid.")
            }
            while (index < body.size && (body[index].toInt() and 0xff) == JPEG_MARKER_PREFIX) {
                index += 1
            }
            if (index >= body.size) {
                throw invalidTerritoryMapCard("The territory map-card JPEG marker was truncated.")
            }
            val marker = body[index].toInt() and 0xff
            index += 1
            if (marker == JPEG_END_OF_IMAGE) {
                throw invalidTerritoryMapCard("The territory map-card JPEG had no image scan.")
            }
            if (marker == JPEG_START_OF_SCAN) {
                return dimensions
                    ?: throw invalidTerritoryMapCard(
                        "The territory map-card JPEG had no image dimensions.",
                    )
            }
            if (marker == JPEG_TEMPORARY || marker in JPEG_RESTART_MARKERS) {
                continue
            }
            if (marker == JPEG_START_OF_IMAGE || marker == 0x00 || index + 1 >= body.size) {
                throw invalidTerritoryMapCard("The territory map-card JPEG segment was invalid.")
            }
            val segmentLength =
                ((body[index].toInt() and 0xff) shl 8) or
                    (body[index + 1].toInt() and 0xff)
            if (segmentLength < 2 || segmentLength > body.size - index) {
                throw invalidTerritoryMapCard("The territory map-card JPEG segment length was invalid.")
            }
            val dataStart = index + 2
            val segmentEnd = index + segmentLength
            if (marker in JPEG_START_OF_FRAME_MARKERS) {
                if (segmentLength < 8 || dataStart + 5 >= segmentEnd) {
                    throw invalidTerritoryMapCard("The territory map-card JPEG dimensions were truncated.")
                }
                val precision = body[dataStart].toInt() and 0xff
                val componentCount = body[dataStart + 5].toInt() and 0xff
                if (
                    precision != 8 ||
                    componentCount !in 1..4 ||
                    segmentLength != 8 + (3 * componentCount)
                ) {
                    throw invalidTerritoryMapCard("The territory map-card JPEG frame was invalid.")
                }
                val height =
                    ((body[dataStart + 1].toInt() and 0xff) shl 8) or
                        (body[dataStart + 2].toInt() and 0xff)
                val width =
                    ((body[dataStart + 3].toInt() and 0xff) shl 8) or
                        (body[dataStart + 4].toInt() and 0xff)
                if (width <= 0 || height <= 0) {
                    throw invalidTerritoryMapCard("The territory map-card JPEG dimensions were invalid.")
                }
                if (dimensions != null) {
                    throw invalidTerritoryMapCard(
                        "The territory map-card JPEG contained multiple image frames.",
                    )
                }
                dimensions = width to height
            }
            index = segmentEnd
        }
        throw invalidTerritoryMapCard("The territory map-card JPEG had no image scan.")
    }

    private fun invalidTerritoryMapCard(message: String): ApiException =
        territoryMapCardFailure(message)

    private fun encodeQuery(value: String): String =
        URLEncoder.encode(value, Charsets.UTF_8.name()).replace("+", "%20")

    companion object {
        private const val JPEG_MARKER_PREFIX = 0xff
        private const val JPEG_START_OF_IMAGE = 0xd8
        private const val JPEG_END_OF_IMAGE = 0xd9
        private const val JPEG_START_OF_SCAN = 0xda
        private const val JPEG_TEMPORARY = 0x01
        private val JPEG_RESTART_MARKERS = 0xd0..0xd7
        private val JPEG_START_OF_FRAME_MARKERS = setOf(
            0xc0,
            0xc1,
            0xc2,
            0xc3,
            0xc5,
            0xc6,
            0xc7,
            0xc9,
            0xca,
            0xcb,
            0xcd,
            0xce,
            0xcf,
        )
        private const val MAX_TERRITORY_JPEG_SEGMENTS = 4_096
        private val DEFINITIVE_PAIRING_REJECTIONS = setOf(
            400 to "clm_invalid_request",
            401 to "clm_invalid_pairing",
            403 to "clm_https_required",
            409 to "clm_device_already_paired",
            409 to "clm_pairing_target_inactive",
            413 to "clm_too_large",
            415 to "clm_unsupported_media_type",
            426 to "clm_mobile_client_update_required",
            429 to "clm_rate_limited",
        )
        private const val MAX_RESPONSE_BYTES = 2 * 1024 * 1024
        /** Requests one phone keeps in flight; the hosting provider refuses ~10 per address. */
        internal const val MAX_PARALLEL_REQUESTS = 4
        /** How many times a request the hosting provider refused is sent again. */
        internal const val EDGE_REFUSAL_RESENDS = 3
        // Process-wide, like refreshMutex: every client in the app shares the limit.
        private val requestPermits = RequestPermits(MAX_PARALLEL_REQUESTS)

        /** A random 0.5–2.5 s pause, so phones that collided do not collide again. */
        private fun edgeRefusalDelayMillis(): Long = kotlin.random.Random.nextLong(500L, 2_501L)
        private const val ACCESS_REFRESH_LEEWAY_SECONDS = 5 * 60L
        // A refresh token is single-use. Keep this process-wide even though
        // production callers use MobileApiProvider, so a future secondary
        // client cannot race credential rotation accidentally.
        private val refreshMutex = Mutex()
        private val CREDENTIAL_TIME_FORMAT: DateTimeFormatter =
            DateTimeFormatter.ofPattern("yyyy-MM-dd HH:mm:ss", Locale.ROOT)
    }
}

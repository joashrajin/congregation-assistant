package za.org.congregationassistant.notifications.push

import java.time.LocalDateTime
import java.time.OffsetDateTime
import java.time.ZoneOffset
import org.json.JSONException
import org.json.JSONObject
import za.org.congregationassistant.data.PushSubscriptionStatus
import za.org.congregationassistant.notifications.ParticipantNotificationSettings

/** The kinds of notice WordPress pushes. The kind is all a push says. */
internal enum class PushKind(val wireValue: String) {
    MESSAGE("message"),
    INBOX("inbox"),
    ASSIGNMENT("assignment"),
    REPORT("report_reminder"),
    ;

    internal companion object {
        /** The kind in an opened push, or null for one this version does not know. */
        fun fromPayload(payload: String?): PushKind? = try {
            payload?.let { JSONObject(it).opt("type") }?.let { type -> entries.firstOrNull { it.wireValue == type } }
        } catch (_: JSONException) {
            null
        }
    }
}

/** Which notices this phone wants pushed, from the switches the person already has in Settings. */
internal data class PushChoices(
    val messages: Boolean,
    val inbox: Boolean,
    val assignments: Boolean,
    val reports: Boolean,
) {
    val any: Boolean get() = messages || inbox || assignments || reports
}

/**
 * The choices, from what Android lets this phone show: [reminders] are the person's reminder
 * switches, which stay on without Android's permission (the monthly report reminder switches
 * itself on without asking), so they only count when [remindersCanShow]. With nothing to
 * show, the phone has no address at Google.
 */
internal fun pushChoices(
    messages: Boolean,
    inbox: Boolean,
    reminders: ParticipantNotificationSettings?,
    remindersCanShow: Boolean,
): PushChoices = PushChoices(
    messages = messages,
    inbox = inbox,
    // WordPress pushes for an assignment today or tomorrow: the reminders of those days.
    assignments = remindersCanShow && reminders != null && (reminders.oneDayBeforeEnabled || reminders.dailyEnabled),
    reports = remindersCanShow && reminders?.monthlyReportEnabled == true,
)

/** Identifies an address together with the choices sent with it, so a change of either is sent once. */
internal fun pushFingerprint(endpoint: String, choices: PushChoices): String =
    listOf(choices.messages, choices.inbox, choices.assignments, choices.reports)
        .joinToString(separator = "", postfix = " $endpoint") { if (it) "1" else "0" }

/** How long an accepted registration is trusted before WordPress is asked again whether it still has it. */
internal const val PUSH_CHECK_INTERVAL_MILLIS = 6L * 60 * 60 * 1000

/**
 * Whether WordPress has to be asked at all: nothing is registered yet, something changed,
 * or the last answer is old. WordPress drops an address the push service refuses, and
 * only this question finds that out. A clock set back counts as old.
 */
internal fun pushCheckDue(registration: PushRegistration?, choices: PushChoices, now: Long): Boolean {
    val endpoint = registration?.endpoint ?: return true
    return registration.accepted != pushFingerprint(endpoint, choices) ||
        now - registration.checkedAt !in 0 until PUSH_CHECK_INTERVAL_MILLIS
}

/**
 * Whether Google has to give this phone a new address: there is none, the site signs with
 * another key, or WordPress had the address and dropped it because it stopped working.
 */
internal fun pushNeedsNewChannel(registration: PushRegistration?, status: PushSubscriptionStatus): Boolean =
    registration == null ||
        registration.vapid != status.vapidPublicKey ||
        (!status.subscribed && registration.accepted != null)

/** Only Google's own push address is ever handed to WordPress. */
internal fun isGooglePushEndpoint(endpoint: String?): Boolean =
    endpoint != null && GOOGLE_PUSH_ENDPOINT.matches(endpoint)

private val GOOGLE_PUSH_ENDPOINT = Regex("https://fcm\\.googleapis\\.com/fcm/send/[A-Za-z0-9:_-]{20,1900}")

/**
 * Whether a push shows its general card at once ("New notice on the notice board") instead of
 * waiting for the check that reads what is new. The check cannot read anything on a locked
 * administrator phone or without a network, and Android may hold it back while the phone
 * sleeps, or at any time before Android 12, where an app cannot ask for it to run at once.
 */
internal fun pushShowsCardFirst(
    credentialsLocked: Boolean,
    online: Boolean,
    sleeping: Boolean,
    canRunAtOnce: Boolean,
): Boolean = credentialsLocked || !online || sleeping || !canRunAtOnce

/**
 * Whether the site's own answer says there is nothing this phone has not read: the version
 * it gives ([remote]) is the one the phone last read ([stored]). No answer, and the empty
 * one WordPress gives when it cannot tell, are not that.
 */
internal fun pushHasNothingNew(remote: String?, stored: String?): Boolean =
    !remote.isNullOrEmpty() && remote == stored

/** What asked for a background check, and whether the person was already alerted to the same push. */
internal data class CheckSource(
    val forPush: Boolean = false,
    /** The general card was posted for this very push, before the check. */
    val cardShown: Boolean = false,
) {
    /**
     * Whether what the check finds is posted without a sound: a general card has already
     * told the person. A push knows whether its own did, as an older card that still shows
     * says nothing about newer news; a planned check goes by the card that shows
     * ([cardSince]). Not when the [newest] news is from after the card: a push for that is
     * still to come, and will find it read.
     */
    fun quiet(cardSince: Long?, newest: Long?): Boolean {
        val told = if (forPush) cardShown else cardSince != null
        return told && (cardSince == null || newest == null || newest <= cardSince + CLOCK_TOLERANCE_MILLIS)
    }
}

/** The site's clock says when news is from, the phone's when a card was posted. */
private const val CLOCK_TOLERANCE_MILLIS = 30_000L

/** The time of the newest of some news, given as WordPress writes it, or null when none can be read. */
internal fun newestNewsAt(createdAt: List<String>): Long? = createdAt.mapNotNull { text ->
    runCatching { OffsetDateTime.parse(text).toInstant().toEpochMilli() }.getOrNull()
        ?: runCatching { LocalDateTime.parse(text.replace(' ', 'T')).toInstant(ZoneOffset.UTC).toEpochMilli() }.getOrNull()
}.maxOrNull()

/** What a finished check does with the general card. */
internal enum class GeneralCardStep { CANCEL, POST, LEAVE }

/**
 * A card goes once what is new was read. A push whose check could not read it posts the card,
 * again when an older push's still shows, so that each push alerts the person once.
 */
internal fun generalCardStep(outcome: CheckOutcome, source: CheckSource): GeneralCardStep = when {
    outcome == CheckOutcome.SETTLED -> GeneralCardStep.CANCEL
    source.forPush && !source.cardShown -> GeneralCardStep.POST
    else -> GeneralCardStep.LEAVE
}

/** What a background check came to, for a push that waits for its answer. */
internal enum class CheckOutcome {
    /** What is new was read, or there is nothing to tell: a general card is no longer needed. */
    SETTLED,

    /** Nothing could be read now; the person still has to hear that something is new. */
    COULD_NOT_READ,
}

package za.org.congregationassistant.notifications

import android.annotation.SuppressLint
import android.app.Activity
import android.app.NotificationManager
import android.content.ActivityNotFoundException
import android.content.Context
import android.content.Intent
import android.net.Uri
import android.os.Build
import android.provider.Settings
import android.widget.Toast

/**
 * Whether Android lets this app show notifications, and what the person can
 * do about it. Assignment reminders and congregation messages both need it.
 */
enum class NotificationAccess {
    /** Android shows this app's notifications. */
    ALLOWED,

    /**
     * Not allowed yet, and asking may show Android's "Allow notifications?"
     * dialog. When Android shows nothing, the app opens Android's settings.
     */
    ASK,

    /** Refused twice, so Android no longer shows its dialog: only Android's settings can allow them now. */
    REFUSED,

    /** Turned off in Android's settings. Android 12 and older have no dialog to ask with. */
    TURNED_OFF,
}

/**
 * What [NotificationAccess] the phone is in.
 *
 * Android 13 and later show their dialog the first time an app asks and again
 * after one "Don't allow"; after a second one they stop showing it and answer
 * "no" straight away. Android says only that the first refusal happened
 * ([showRationale]). A phone that was never asked, one whose dialog was closed
 * with Back (which changes nothing in Android), and one refused twice all look
 * the same, so only a second refusal the app saw itself
 * ([androidStoppedAsking], see [NotificationRequestOutcome.REFUSED_FOR_GOOD])
 * counts as refused. Asking in the other cases shows the dialog, or shows
 * nothing, and then the app opens Android's settings.
 */
internal fun notificationAccess(
    sdkInt: Int,
    permissionGranted: Boolean,
    notificationsEnabled: Boolean,
    showRationale: Boolean,
    androidStoppedAsking: Boolean,
): NotificationAccess = when {
    sdkInt < Build.VERSION_CODES.TIRAMISU ->
        if (notificationsEnabled) NotificationAccess.ALLOWED else NotificationAccess.TURNED_OFF
    permissionGranted ->
        if (notificationsEnabled) NotificationAccess.ALLOWED else NotificationAccess.TURNED_OFF
    showRationale || !androidStoppedAsking -> NotificationAccess.ASK
    else -> NotificationAccess.REFUSED
}

/** What Android's answer to a request says, from its rationale just before and just after. */
internal enum class NotificationRequestOutcome {
    ALLOWED,

    /** A "Don't allow" that Android can still ask after, or a dialog closed unanswered after one. */
    REFUSED_ONCE,

    /** A second "Don't allow": Android won't show its dialog again. */
    REFUSED_FOR_GOOD,

    /**
     * No rationale before or after: Android didn't show its dialog (two refusals
     * before this version), or the person closed it without answering.
     */
    NOTHING_SHOWN,
}

internal fun notificationRequestOutcome(
    granted: Boolean,
    rationaleBefore: Boolean,
    rationaleAfter: Boolean,
): NotificationRequestOutcome = when {
    granted -> NotificationRequestOutcome.ALLOWED
    rationaleAfter -> NotificationRequestOutcome.REFUSED_ONCE
    rationaleBefore -> NotificationRequestOutcome.REFUSED_FOR_GOOD
    else -> NotificationRequestOutcome.NOTHING_SHOWN
}

/** What happens about the one-time ask after a phone connects. */
internal enum class ConnectionNotificationAsk {
    /** Not yet: the first load after connecting is still running, or another prompt is showing. */
    WAIT,

    /** Show Android's dialog now. */
    ASK,

    /** Nothing to ask on Android 13 or later: allowed already, or Android will not ask. It is recorded. */
    SKIP,

    /**
     * Android 12 and older have no dialog. Nothing is recorded, so the phone is
     * still asked once after an update to Android 13, which doesn't allow
     * notifications by itself for an app that hasn't shown one yet.
     */
    NO_DIALOG,

    /** It already happened on this install, or Android's dialog was shown some other way first. */
    DONE,
}

/**
 * Android's notification dialog shows once per install by itself, on Android
 * 13 and later, once the phone is connected and its first load has finished:
 * then the person sees what the notifications are for, and the dialog never
 * meets the connect screen, the camera prompt for QR codes, or another prompt.
 * A dialog the person asked for first (in Settings, with a switch) takes its
 * place ([askedBefore]), so the app never asks again by itself after that.
 */
internal fun connectionNotificationAsk(
    sdkInt: Int,
    askedOnConnection: Boolean,
    askedBefore: Boolean,
    access: NotificationAccess,
    firstLoadFinished: Boolean,
    otherPromptOpen: Boolean,
): ConnectionNotificationAsk = when {
    askedOnConnection || askedBefore -> ConnectionNotificationAsk.DONE
    sdkInt < Build.VERSION_CODES.TIRAMISU -> ConnectionNotificationAsk.NO_DIALOG
    !firstLoadFinished || otherPromptOpen -> ConnectionNotificationAsk.WAIT
    access == NotificationAccess.ASK -> ConnectionNotificationAsk.ASK
    else -> ConnectionNotificationAsk.SKIP
}

/** The request an answer from Android belongs to. */
internal data class OpenNotificationRequest(
    /** The one-time ask after connecting, rather than Settings, a switch or the Overview. */
    val connectionAsk: Boolean,
    /** Android showed a rationale just before: one refusal had happened already. */
    val rationaleBefore: Boolean,
)

/** The reminders a phone starts with. */
internal data class ReminderDefaults(
    val oneDayBefore: Boolean,
    val onTheDay: Boolean,
)

/**
 * "1 day before" and "On the day" are turned on for a phone that gets
 * assignments when its first load after connecting that reads them finds
 * notifications allowed, or when the person allows them in the dialog shown
 * after connecting; null when nothing should change. Choices already made are
 * never touched, and "1 day before" waits for a plugin that is known to send
 * it, since a lead choice that is on counts as proof that the plugin supports
 * it. A load that read the assignments says which, so the app waits for one.
 */
internal fun connectionReminderDefaults(
    available: Boolean,
    reconnectRequired: Boolean,
    anyReminderOn: Boolean,
    exactLeadTimesSupported: Boolean?,
): ReminderDefaults? = when {
    !available || reconnectRequired || anyReminderOn -> null
    else -> ReminderDefaults(oneDayBefore = exactLeadTimesSupported == true, onTheDay = true)
}

/**
 * Whether this app has asked for notifications, whether the one-time ask
 * after connecting has happened, and whether Android has stopped showing its
 * dialog. It belongs to the install, not the connection: disconnecting keeps
 * it, so the dialog shows once per install. Nothing in it is personal.
 */
@SuppressLint("ApplySharedPref", "UseKtx")
internal class NotificationPromptStore(context: Context) {
    private val preferences = context.applicationContext.getSharedPreferences(
        PREFERENCES_NAME,
        Context.MODE_PRIVATE,
    )

    /** This app has shown, or tried to show, Android's dialog at least once. */
    fun asked(): Boolean = preferences.getBoolean(ASKED, false)

    fun askedOnConnection(): Boolean = preferences.getBoolean(ASKED_ON_CONNECTION, false)

    /** Nothing needed asking after connecting on Android 13 or later; it is never asked by itself after this. */
    fun skipConnectionAsk(): Boolean = preferences.edit().putBoolean(ASKED_ON_CONNECTION, true).commit()

    /**
     * Recorded before every request, with Android's rationale just before it,
     * so its answer can be read even if Android ends the app meanwhile. The
     * one-time ask after connecting ([connectionAsk]) can never show twice.
     */
    fun beginRequest(rationaleBefore: Boolean, connectionAsk: Boolean): Boolean {
        val editor = preferences.edit()
            .putBoolean(ASKED, true)
            .putBoolean(REQUEST_OPEN, true)
            .putBoolean(REQUEST_IS_CONNECTION_ASK, connectionAsk)
            .putBoolean(REQUEST_RATIONALE_BEFORE, rationaleBefore)
        if (connectionAsk) editor.putBoolean(ASKED_ON_CONNECTION, true)
        return editor.commit()
    }

    /** Once: the request Android's answer belongs to, or null when none was recorded. */
    fun finishRequest(): OpenNotificationRequest? {
        if (!preferences.getBoolean(REQUEST_OPEN, false)) return null
        val request = OpenNotificationRequest(
            connectionAsk = preferences.getBoolean(REQUEST_IS_CONNECTION_ASK, false),
            rationaleBefore = preferences.getBoolean(REQUEST_RATIONALE_BEFORE, false),
        )
        preferences.edit()
            .remove(REQUEST_OPEN)
            .remove(REQUEST_IS_CONNECTION_ASK)
            .remove(REQUEST_RATIONALE_BEFORE)
            .commit()
        return request
    }

    /** The app saw a second "Don't allow", so Android won't show its dialog again. */
    fun androidStoppedAsking(): Boolean = preferences.getBoolean(ANDROID_STOPPED_ASKING, false)

    fun recordAndroidStoppedAsking(): Boolean =
        preferences.edit().putBoolean(ANDROID_STOPPED_ASKING, true).commit()

    /** Notifications were allowed since, so what Android does next is not known any more. */
    fun forgetAndroidStoppedAsking(): Boolean = preferences.edit().remove(ANDROID_STOPPED_ASKING).commit()

    /** The one-time card saying that Android's settings can turn notifications on. */
    fun settingsCardDue(): Boolean = preferences.getBoolean(SETTINGS_CARD_DUE, false)

    fun showSettingsCard(): Boolean = preferences.edit().putBoolean(SETTINGS_CARD_DUE, true).commit()

    /** Answered, or no longer needed: the card never shows again. */
    fun endSettingsCard(): Boolean = preferences.edit().remove(SETTINGS_CARD_DUE).commit()

    internal companion object {
        const val PREFERENCES_NAME = "notification_prompt_v1"
        private const val ASKED = "asked"
        private const val ASKED_ON_CONNECTION = "asked_on_connection"
        private const val REQUEST_OPEN = "request_open"
        private const val REQUEST_IS_CONNECTION_ASK = "request_is_connection_ask"
        private const val REQUEST_RATIONALE_BEFORE = "request_rationale_before"
        private const val ANDROID_STOPPED_ASKING = "android_stopped_asking"
        private const val SETTINGS_CARD_DUE = "settings_card_due"
    }
}

/**
 * Android's "show a rationale?" answer for notifications: true after one
 * "Don't allow", while its dialog can still show. Only an activity can ask.
 */
internal fun showsNotificationRationale(activity: Activity?): Boolean =
    activity != null &&
        Build.VERSION.SDK_INT >= Build.VERSION_CODES.TIRAMISU &&
        activity.shouldShowRequestPermissionRationale(ParticipantNotificationContract.PERMISSION)

/**
 * The reminder channel Android reads: the current one once it exists, else
 * the one from before the migration.
 */
internal fun reminderChannelId(manager: NotificationManager): String =
    if (manager.getNotificationChannel(ParticipantNotificationPublisher.CHANNEL_ID) != null) {
        ParticipantNotificationPublisher.CHANNEL_ID
    } else {
        ParticipantNotificationPublisher.LEGACY_CHANNEL_ID
    }

/**
 * Opens Android's notification settings for this app, or for one of its
 * channels, falling back to the app's own page in Android's settings.
 */
internal fun openNotificationSettings(context: Context, channelId: String? = null) {
    val packageName = context.packageName
    val choices = buildList {
        if (channelId != null) {
            add(
                Intent(Settings.ACTION_CHANNEL_NOTIFICATION_SETTINGS)
                    .putExtra(Settings.EXTRA_APP_PACKAGE, packageName)
                    .putExtra(Settings.EXTRA_CHANNEL_ID, channelId),
            )
        }
        add(
            Intent(Settings.ACTION_APP_NOTIFICATION_SETTINGS)
                .putExtra(Settings.EXTRA_APP_PACKAGE, packageName),
        )
        add(Intent(Settings.ACTION_APPLICATION_DETAILS_SETTINGS, Uri.fromParts("package", packageName, null)))
    }
    for (intent in choices) {
        try {
            context.startActivity(intent)
            return
        } catch (_: ActivityNotFoundException) {
            // This phone's Settings app has no such screen; try the next one.
        }
    }
    Toast.makeText(
        context,
        "Open Android's Settings, then Notifications, to change this for Congregation Assistant.",
        Toast.LENGTH_LONG,
    ).show()
}

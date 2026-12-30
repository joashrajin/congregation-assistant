package za.org.congregationassistant.notifications

import android.annotation.SuppressLint
import android.app.Notification
import android.app.NotificationChannel
import android.content.Context
import androidx.core.app.NotificationCompat
import androidx.work.CoroutineWorker
import androidx.work.WorkerParameters
import kotlinx.coroutines.CancellationException
import kotlinx.coroutines.sync.Mutex
import kotlinx.coroutines.sync.withLock
import za.org.congregationassistant.notifications.push.CheckOutcome
import za.org.congregationassistant.notifications.push.CheckSource
import za.org.congregationassistant.notifications.push.PushKind
import za.org.congregationassistant.notifications.push.PushNoticeCard
import za.org.congregationassistant.notifications.push.PushSync
import za.org.congregationassistant.notifications.push.newestNewsAt
import za.org.congregationassistant.R
import za.org.congregationassistant.data.BackgroundCredentialAccessState
import za.org.congregationassistant.data.CongregationMessage
import za.org.congregationassistant.data.CongregationMessages
import za.org.congregationassistant.data.MobileApiClient
import za.org.congregationassistant.data.MobileApiProvider

/**
 * What one look at the showing messages changes: new messages to notify about
 * (never this phone's own), notifications to remove for messages that were
 * turned off or expired, and the messages to remember as already seen.
 */
internal data class CongregationMessageDelivery(
    val notify: List<CongregationMessage>,
    val cancel: Set<String>,
    val seen: Set<String>,
)

internal fun congregationMessageDelivery(
    showing: List<CongregationMessage>,
    seen: Set<String>,
    notify: Boolean,
): CongregationMessageDelivery {
    val showingIds = showing.mapTo(linkedSetOf(), CongregationMessage::id)
    return CongregationMessageDelivery(
        notify = if (notify) showing.filter { !it.mine && it.id !in seen } else emptyList(),
        cancel = seen - showingIds,
        seen = showingIds,
    )
}

/**
 * The messages the group summary lists: those showing now whose notification is up,
 * that is already active or just [posted], less those just [cancelled]. A withdrawn
 * or expired message is no longer showing, so its author and text never stay in it;
 * this phone's own messages are never notified, so never summarised.
 */
internal fun congregationMessageSummaryMessages(
    showing: List<CongregationMessage>,
    alreadyActive: Set<String>,
    posted: Set<String>,
    cancelled: Set<String>,
): List<CongregationMessage> {
    val up = (alreadyActive + posted) - cancelled
    return showing.filter { !it.mine && it.id in up }
}

/**
 * Remembers, per pairing, which messages this phone has already shown or
 * notified about, which were opened, the last messages version, and the
 * Settings switch. Message IDs are random and the text is never stored; of an
 * opened message a short code for it is ([noticeFingerprint]).
 */
@SuppressLint("ApplySharedPref", "UseKtx")
internal class CongregationMessageStore(context: Context) {
    private val preferences = context.applicationContext.getSharedPreferences(
        PREFERENCES_NAME,
        Context.MODE_PRIVATE,
    )

    fun notificationsEnabled(): Boolean = preferences.getBoolean(ENABLED, true)

    /** "Not now" on the Overview's notification prompt; stays until the switch is turned on again in Settings. */
    fun notificationPromptDismissed(): Boolean = preferences.getBoolean(PROMPT_DISMISSED, false)

    fun dismissNotificationPrompt(): Boolean =
        preferences.edit().putBoolean(PROMPT_DISMISSED, true).commit()

    fun setNotificationsEnabled(enabled: Boolean): Boolean =
        preferences.edit()
            .putBoolean(ENABLED, enabled)
            .apply { if (enabled) remove(PROMPT_DISMISSED) }
            .commit()

    fun lastVersion(deviceId: String): String? =
        preferences.getString(VERSION, null)?.takeIf { boundTo(deviceId) }

    /** Message IDs already shown or notified for this pairing. */
    fun seen(deviceId: String): Set<String> =
        if (boundTo(deviceId)) preferences.getStringSet(SEEN, emptySet()).orEmpty().toSet() else emptySet()

    /** The messages opened on this phone, or hidden from the top of its screens, by id: see [openedNoticeIds]. */
    fun opened(deviceId: String): Map<String, String> =
        if (boundTo(deviceId)) readOpenedNotices(preferences.getStringSet(HIDDEN, emptySet()).orEmpty()) else emptyMap()

    fun open(deviceId: String, message: CongregationMessage): Boolean =
        boundTo(deviceId) &&
            preferences.edit()
                .putStringSet(HIDDEN, savedOpenedNotices(opened(deviceId) + (message.id to noticeFingerprint(message))))
                .commit()

    /** Remember what WordPress says is [showing]; opened messages that stopped showing are forgotten. */
    fun record(deviceId: String, version: String, seen: Set<String>, showing: List<CongregationMessage>): Boolean {
        val opened = openedNoticesNow(opened(deviceId), showing)
        return preferences.edit()
            .putString(DEVICE_ID, deviceId)
            .putString(VERSION, version)
            .putStringSet(SEEN, seen.toSet())
            .putStringSet(HIDDEN, savedOpenedNotices(opened))
            .commit()
    }

    /** Forget the pairing's messages; the Settings switch stays as chosen. */
    fun clear(): Boolean =
        preferences.edit().remove(DEVICE_ID).remove(VERSION).remove(SEEN).remove(HIDDEN).commit()

    private fun boundTo(deviceId: String): Boolean =
        preferences.getString(DEVICE_ID, null) == deviceId

    internal companion object {
        /** Serializes the foreground and the background check over one read-update-write. */
        val lock = Any()
        private const val PREFERENCES_NAME = "congregation_messages_v1"
        private const val ENABLED = "notifications_enabled"
        private const val PROMPT_DISMISSED = "notification_prompt_dismissed"
        private const val DEVICE_ID = "device_id"
        private const val VERSION = "version"
        private const val SEEN = "seen_message_ids"
        private const val HIDDEN = "hidden_message_ids"
    }
}

/** What a notice's notification says; one for the elders only that there is one, also on an unlocked phone. */
internal fun noticeNotification(message: CongregationMessage, text: (Int, Array<String>) -> String): Pair<String, String> =
    when {
        message.forElders -> Pair(
            text(R.string.congregation_message_summary_title, emptyArray()),
            text(R.string.congregation_message_elders_notification_text, emptyArray()),
        )
        message.title.isNotBlank() -> message.title to message.textOrFiles
        else -> text(R.string.congregation_message_notification_title, arrayOf(message.authorName)) to message.textOrFiles
    }

private fun Context.noticeNotification(message: CongregationMessage): Pair<String, String> =
    noticeNotification(message) { id, values -> getString(id, *values) }

/**
 * Posts one notification per message. A locked phone is asked to show only that one arrived;
 * without a secure lock, or set to show all content, Android shows its title and text there too.
 */
internal class CongregationMessagePublisher(context: Context, quiet: Boolean = false) {
    private val delegate = GroupedNotificationPublisher(
        context = context,
        config = CONFIG,
        itemId = CongregationMessage::id,
        itemTitle = { ctx, message -> ctx.noticeNotification(message).first },
        itemBody = { message -> context.noticeNotification(message).second },
        summaryLine = { message -> context.noticeNotification(message).toList().filter(String::isNotEmpty).joinToString(": ") },
        summaryItems = ::congregationMessageSummaryMessages,
        quiet = quiet,
    )

    fun canPost(): Boolean = delegate.canPost()

    fun permissionState(): NotificationPermissionState = delegate.permissionState()

    fun publish(message: CongregationMessage): Boolean = delegate.publish(message)

    fun cancel(messageId: String) = delegate.cancel(messageId)

    fun cancelAll() = delegate.cancelAll()

    fun publishSummary(
        showingMessages: List<CongregationMessage>,
        posted: Set<String>,
        cancelled: Set<String>,
    ): Boolean = delegate.publishSummary(showingMessages, posted, cancelled)

    internal fun channel(): NotificationChannel = delegate.channel()

    internal fun build(message: CongregationMessage): Notification = delegate.build(message)

    internal fun buildSummaryNotification(messages: List<CongregationMessage>): Notification =
        delegate.buildSummaryNotification(messages)

    internal companion object {
        const val CHANNEL_ID = "congregation_messages_v1"
        const val GROUP_KEY_MESSAGES = "za.org.congregationassistant.MESSAGES_GROUP"
        const val NOTIFICATION_ID = 0x43414d10
        const val SUMMARY_NOTIFICATION_ID = 0x43414d1f

        internal val CONFIG = GroupedNotificationConfig(
            channelId = CHANNEL_ID,
            channelNameRes = R.string.congregation_message_channel_name,
            channelDescriptionRes = R.string.congregation_message_channel_description,
            channelLockscreenVisibility = Notification.VISIBILITY_PRIVATE,
            groupKey = GROUP_KEY_MESSAGES,
            notificationId = NOTIFICATION_ID,
            summaryNotificationId = SUMMARY_NOTIFICATION_ID,
            smallIconRes = R.drawable.ic_notification_message,
            publicNotificationTextRes = R.string.congregation_message_public_notification_text,
            summaryTitleRes = R.string.congregation_message_summary_title,
            summaryTextPluralsRes = R.plurals.congregation_message_summary_text,
            notificationVisibility = NotificationCompat.VISIBILITY_PRIVATE,
            deepLinkUri = ParticipantNotificationDeepLink.MESSAGES_URI,
        )
    }
}

/**
 * Applies what the phone just learned about the showing messages. The
 * foreground passes notify = false: the person is looking at them already.
 */
internal object CongregationMessageInbox {
    fun apply(
        context: Context,
        deviceId: String,
        messages: CongregationMessages,
        notify: Boolean,
        source: CheckSource = CheckSource(),
    ) {
        val store = CongregationMessageStore(context)
        val card = PushNoticeCard(context, PushKind.MESSAGE)
        val newest = newestNewsAt(messages.messages.map(CongregationMessage::createdAt))
        val publisher = CongregationMessagePublisher(context, quiet = source.quiet(card.shownSince(), newest))
        synchronized(CongregationMessageStore.lock) {
            val delivery = congregationMessageDelivery(
                showing = messages.messages,
                seen = store.seen(deviceId),
                notify = notify && store.notificationsEnabled() && publisher.canPost(),
            )
            delivery.cancel.forEach(publisher::cancel)
            val posted = delivery.notify.filter(publisher::publish).mapTo(mutableSetOf(), CongregationMessage::id)
            val failed = delivery.notify.mapTo(mutableSetOf(), CongregationMessage::id) - posted
            publisher.publishSummary(
                showingMessages = messages.messages,
                posted = posted,
                cancelled = delivery.cancel,
            )
            // A message that could not be posted is tried again on the next check.
            store.record(
                deviceId = deviceId,
                version = if (failed.isEmpty()) messages.version else "",
                seen = delivery.seen - failed,
                showing = messages.messages,
            )
            if (failed.isEmpty()) card.cancel()
        }
    }

    /** The ids of [messages] that were opened on this phone as they are now. */
    fun opened(context: Context, deviceId: String, messages: CongregationMessages): Set<String> =
        synchronized(CongregationMessageStore.lock) {
            openedNoticeIds(CongregationMessageStore(context).opened(deviceId), messages.messages)
        }

    /** [message], one of [showing], was opened in the app, so its notification has nothing left to say. */
    fun open(context: Context, deviceId: String, message: CongregationMessage, showing: List<CongregationMessage>) {
        synchronized(CongregationMessageStore.lock) {
            CongregationMessageStore(context).open(deviceId, message)
            val publisher = CongregationMessagePublisher(context)
            publisher.cancel(message.id)
            publisher.publishSummary(showingMessages = showing, posted = emptySet(), cancelled = setOf(message.id))
        }
    }

    fun clear(context: Context) {
        synchronized(CongregationMessageStore.lock) {
            CongregationMessagePublisher(context).cancelAll()
            CongregationMessageStore(context).clear()
        }
    }
}

internal object CongregationMessageWorkScheduler {
    const val UNIQUE_WORK_NAME = "congregation-message-check"

    /** Check about every 15 minutes while the phone has a network. */
    fun schedule(context: Context) {
        PeriodicNotificationWork.schedule<CongregationMessageWorker>(context, UNIQUE_WORK_NAME)
    }

    /** A push said there is a new message; [cardShown] when its general card was posted. */
    fun checkNow(context: Context, cardShown: Boolean) {
        PeriodicNotificationWork.checkNow<CongregationMessageWorker>(context, PUSH_WORK_NAME, cardShown)
    }

    fun cancel(context: Context) {
        PeriodicNotificationWork.cancel(context, UNIQUE_WORK_NAME)
        PeriodicNotificationWork.cancel(context, PUSH_WORK_NAME)
    }

    const val PUSH_WORK_NAME = "congregation-message-push-check"
}

internal object CongregationMessageWorkerLock {
    val mutex = Mutex()
}

/**
 * The background check. It first asks WordPress, unsigned, whether the showing
 * messages changed, and signs in for the messages only when they did. A phone
 * therefore renews its one-use credentials only when there is news, not every
 * 15 minutes. An administrator phone's credentials are unreadable while it is
 * locked, so it checks again after the next unlock.
 */
internal class CongregationMessageWorker(
    applicationContext: Context,
    parameters: WorkerParameters,
) : CoroutineWorker(applicationContext, parameters) {
    private val source = PeriodicNotificationWork.source(inputData)

    override suspend fun doWork(): Result =
        CongregationMessageWorkerLock.mutex.withLock {
            PeriodicNotificationWork.settleCard(
                context = applicationContext,
                kind = PushKind.MESSAGE,
                outcome = check(),
                source = source,
            )
            Result.success()
        }

    private suspend fun check(): CheckOutcome {
        val store = CongregationMessageStore(applicationContext)
        if (!store.notificationsEnabled()) return CheckOutcome.SETTLED
        if (!CongregationMessagePublisher(applicationContext).canPost()) return CheckOutcome.SETTLED
        val api = MobileApiProvider.get(applicationContext)
        val session = api.currentSession()
        if (session == null) {
            return forgetMessagesIfConnectionIsGone(api)
        }
        if (api.isCredentialDeviceLocked()) {
            return CheckOutcome.COULD_NOT_READ
        }
        PushSync.requestIfOwed(applicationContext)
        if (api.backgroundCredentialAccessState() != BackgroundCredentialAccessState.COMPATIBLE) {
            return CheckOutcome.COULD_NOT_READ
        }
        try {
            val version = api.messagesVersion(session.server)
            if (version == store.lastVersion(session.deviceId)) return CheckOutcome.SETTLED
            val messages = api.messages()
            if (api.currentSession()?.deviceId != session.deviceId) return CheckOutcome.SETTLED
            CongregationMessageInbox.apply(applicationContext, session.deviceId, messages, notify = true, source = source)
        } catch (error: CancellationException) {
            throw error
        } catch (_: Exception) {
            // Offline, an older plugin, or a credential problem the app will
            // show when it opens. The next check tries again, unless the site
            // has just ended this phone's connection.
            return forgetMessagesIfConnectionIsGone(api)
        }
        return CheckOutcome.SETTLED
    }

    /**
     * Posted messages show who wrote them and what they said, so they must not
     * outlive the connection they came through. The app clears the rest of
     * what the connection saved when it next opens.
     */
    private fun forgetMessagesIfConnectionIsGone(api: MobileApiClient): CheckOutcome {
        val session = api.currentSession()
        if (!messageConnectionIsGone(hasSession = session != null, credentialsLocked = api.isCredentialDeviceLocked())) {
            return CheckOutcome.COULD_NOT_READ
        }
        CongregationMessageInbox.clear(applicationContext)
        CongregationMessageWorkScheduler.cancel(applicationContext)
        return CheckOutcome.SETTLED
    }
}

/**
 * No connection at all, as opposed to an administrator phone whose connection
 * is only unreadable until Android is unlocked.
 */
internal fun messageConnectionIsGone(hasSession: Boolean, credentialsLocked: Boolean): Boolean =
    !hasSession && !credentialsLocked

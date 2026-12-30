package za.org.congregationassistant.notifications

import android.annotation.SuppressLint
import android.app.Notification
import android.app.NotificationChannel
import android.content.Context
import android.content.SharedPreferences
import androidx.core.app.NotificationCompat
import androidx.work.Constraints
import androidx.work.CoroutineWorker
import androidx.work.ExistingWorkPolicy
import androidx.work.NetworkType
import androidx.work.OneTimeWorkRequestBuilder
import androidx.work.WorkManager
import androidx.work.WorkerParameters
import java.time.LocalDate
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
import za.org.congregationassistant.data.InboxFeed
import za.org.congregationassistant.data.InboxNotification
import za.org.congregationassistant.data.MobileApiClient
import za.org.congregationassistant.data.MobileApiProvider
import za.org.congregationassistant.ui.SCHEDULE_DRAFT_INBOX_KIND

/**
 * Pure diff over the inbox feed: which newly arrived unread items should alert now,
 * which read or pruned items should be cancelled, which IDs to keep as seen, and which
 * notifications that are still showing say something else than their item does now.
 */
internal data class InboxDelivery(
    val notify: List<InboxNotification>,
    val cancelIds: Set<String>,
    val seenIds: Set<String>,
    val rewrite: List<InboxNotification> = emptyList(),
)

internal fun inboxDelivery(
    items: List<InboxNotification>,
    seenIds: Set<String>,
    notify: Boolean,
    /** What each notification that is showing says, by item id. */
    shownTexts: Map<String, String> = emptyMap(),
): InboxDelivery {
    val currentUnreadIds = items.asSequence()
        .filter { it.readAt == null }
        .mapTo(linkedSetOf(), InboxNotification::id)
    val allCurrentIds = items.mapTo(linkedSetOf(), InboxNotification::id)
    val toNotify = if (notify) {
        items.filter { it.readAt == null && it.id !in seenIds }
    } else {
        emptyList()
    }
    val toCancel = (seenIds - currentUnreadIds)
    val updatedSeen = (seenIds intersect allCurrentIds) + currentUnreadIds
    // Told already, but WordPress has changed what it says: the public talk it is about moved.
    val toRewrite = items.filter { it.readAt == null && it.id in seenIds && (shownTexts[it.id] ?: it.body) != it.body }
    return InboxDelivery(
        notify = toNotify,
        cancelIds = toCancel,
        seenIds = updatedSeen,
        rewrite = toRewrite,
    )
}

/**
 * The "already seen" baseline: the first inbox answer a connection applies only records
 * what is there, whoever asks. A phone that has just connected (or just got the app
 * version that reads the inbox) is not sent a notification for every item that already
 * existed; only items that arrive after that first answer notify.
 */
internal fun inboxMayNotify(
    requested: Boolean,
    hasBaseline: Boolean,
    enabled: Boolean,
    canPost: Boolean,
): Boolean = requested && hasBaseline && enabled && canPost

/**
 * Whether the 15-minute check should be planned for this connection: its switch is on
 * and the phone reads its person's own assignments. It is planned when the connected
 * load ends, whatever the inbox request answered, so it never waits for the Inbox to
 * be opened; the check itself signs nothing until a load has saved its token.
 */
internal fun inboxCheckWanted(
    enabled: Boolean,
    scopes: Collection<String>,
): Boolean = enabled && ParticipantNotificationContract.ASSIGNMENT_SCOPE in scopes

/**
 * Whether a check that was skipped because the phone was locked (an administrator
 * phone cannot sign then) is made up for with one check now: the app was opened, or
 * the phone was unlocked while the app's process was still alive.
 */
internal fun inboxCatchUpAfterUnlockDue(
    enabled: Boolean,
    skippedWhileLocked: Boolean,
): Boolean = enabled && skippedWhileLocked

/**
 * Where an item's own notification leads: the Inbox, or for a schedule that is not published yet
 * the Schedule at the week it is about.
 */
internal fun inboxItemDeepLink(item: InboxNotification): String {
    val date = item.occurrenceDate?.takeIf { item.kind == SCHEDULE_DRAFT_INBOX_KIND } ?: return ParticipantNotificationDeepLink.INBOX_URI
    return ParticipantNotificationDeepLink.scheduleItemUri(ScheduleItemLink(item.id, LocalDate.parse(date)))
}

internal fun inboxSummaryItems(
    items: List<InboxNotification>,
    alreadyActive: Set<String>,
    posted: Set<String>,
    cancelled: Set<String>,
): List<InboxNotification> {
    val active = (alreadyActive + posted) - cancelled
    return items.filter { it.id in active && it.readAt == null }
}

/**
 * Metadata-only store for inbox polling & deduplication.
 * Notification titles, bodies, and participant names are NEVER persisted here.
 */
@SuppressLint("UseKtx")
internal class InboxNotificationStore(private val preferences: SharedPreferences) {
    constructor(context: Context) : this(
        context.applicationContext.getSharedPreferences(
            PREFERENCES_NAME,
            Context.MODE_PRIVATE,
        ),
    )

    fun notificationsEnabled(): Boolean = preferences.getBoolean(ENABLED, true)

    fun setNotificationsEnabled(enabled: Boolean): Boolean =
        preferences.edit().putBoolean(ENABLED, enabled).commit()

    fun lastVersion(deviceId: String): String? =
        preferences.getString(VERSION, null)?.takeIf { boundTo(deviceId) }

    fun versionToken(deviceId: String): String? =
        preferences.getString(VERSION_TOKEN, null)?.takeIf { boundTo(deviceId) }

    fun seen(deviceId: String): Set<String> =
        if (boundTo(deviceId)) preferences.getStringSet(SEEN, emptySet()).orEmpty().toSet() else emptySet()

    /** A background check found the phone locked and did nothing; the next unlock makes up for it. */
    fun skippedWhileLocked(): Boolean = preferences.getBoolean(SKIPPED_WHILE_LOCKED, false)

    fun setSkippedWhileLocked(skipped: Boolean): Boolean {
        if (skippedWhileLocked() == skipped) return true
        val editor = preferences.edit()
        if (skipped) editor.putBoolean(SKIPPED_WHILE_LOCKED, true) else editor.remove(SKIPPED_WHILE_LOCKED)
        return editor.commit()
    }

    /** The background check's last signed call for a `""` version answer, until a feed is recorded. */
    fun emptyAnswerTry(deviceId: String): InboxEmptyAnswerTry? {
        if (!boundTo(deviceId)) return null
        val token = preferences.getString(EMPTY_ANSWER_TOKEN, null) ?: return null
        return InboxEmptyAnswerTry(token, preferences.getLong(EMPTY_ANSWER_AT, 0L))
    }

    fun recordEmptyAnswerTry(attempt: InboxEmptyAnswerTry): Boolean = preferences.edit()
        .putString(EMPTY_ANSWER_TOKEN, attempt.token)
        .putLong(EMPTY_ANSWER_AT, attempt.at)
        .commit()

    fun record(
        deviceId: String,
        version: String,
        versionToken: String?,
        seenIds: Set<String>,
    ): Boolean = preferences.edit()
        .putString(DEVICE_ID, deviceId)
        .putString(VERSION, version)
        .apply {
            if (versionToken != null) putString(VERSION_TOKEN, versionToken) else remove(VERSION_TOKEN)
        }
        .putStringSet(SEEN, seenIds.toSet())
        .remove(EMPTY_ANSWER_TOKEN)
        .remove(EMPTY_ANSWER_AT)
        .commit()

    /** Forget connection-bound inbox state; keep the user's on/off toggle choice. */
    fun clear(): Boolean = preferences.edit()
        .remove(DEVICE_ID)
        .remove(VERSION)
        .remove(VERSION_TOKEN)
        .remove(SEEN)
        .remove(EMPTY_ANSWER_TOKEN)
        .remove(EMPTY_ANSWER_AT)
        .remove(SKIPPED_WHILE_LOCKED)
        .commit()

    private fun boundTo(deviceId: String): Boolean =
        preferences.getString(DEVICE_ID, null) == deviceId

    internal companion object {
        val lock = Any()
        private const val PREFERENCES_NAME = "inbox_notifications_v1"
        private const val ENABLED = "notifications_enabled"
        private const val DEVICE_ID = "device_id"
        private const val VERSION = "version"
        private const val VERSION_TOKEN = "version_token"
        private const val SEEN = "seen_inbox_ids"
        private const val EMPTY_ANSWER_TOKEN = "empty_answer_token"
        private const val EMPTY_ANSWER_AT = "empty_answer_at"
        private const val SKIPPED_WHILE_LOCKED = "skipped_while_locked"
    }
}

/** What applying an inbox answer needs of Android's notifications. */
internal interface InboxNotificationPosting {
    fun canPost(): Boolean

    fun publish(item: InboxNotification): Boolean

    /** What each item's notification that is showing says, by item id. */
    fun shownTexts(): Map<String, String>

    /** Writes [item] again in its notification, if that still shows, without alerting anybody. */
    fun rewrite(item: InboxNotification): Boolean

    fun cancel(itemId: String)

    fun publishSummary(
        items: List<InboxNotification>,
        posted: Set<String>,
        cancelled: Set<String>,
    ): Boolean
}

/**
 * Posts personal inbox updates. They name other publishers and give assignment
 * details, so, like the assignment reminder cards, they are secret: Android is asked
 * to show nothing of them on a secure lock screen, whatever the phone's "sensitive
 * content" choice. Early Android 13 builds don't, when that choice is to show all.
 */
internal class InboxNotificationPublisher(
    context: Context,
    quiet: Boolean = false,
) : InboxNotificationPosting {
    private val delegate = GroupedNotificationPublisher(
        context = context,
        config = CONFIG,
        itemId = InboxNotification::id,
        itemTitle = { _, item -> item.title },
        itemBody = InboxNotification::body,
        summaryLine = { item -> "${item.title}: ${item.body}" },
        summaryItems = ::inboxSummaryItems,
        quiet = quiet,
        itemDeepLink = ::inboxItemDeepLink,
    )

    override fun canPost(): Boolean = delegate.canPost()

    fun permissionState(): NotificationPermissionState = delegate.permissionState()

    override fun publish(item: InboxNotification): Boolean = delegate.publish(item)

    override fun shownTexts(): Map<String, String> = delegate.shownTexts()

    override fun rewrite(item: InboxNotification): Boolean = delegate.rewrite(item)

    override fun cancel(itemId: String) = delegate.cancel(itemId)

    fun cancelAll() = delegate.cancelAll()

    override fun publishSummary(
        items: List<InboxNotification>,
        posted: Set<String>,
        cancelled: Set<String>,
    ): Boolean = delegate.publishSummary(items, posted, cancelled)

    internal fun channel(): NotificationChannel = delegate.channel()

    internal fun build(item: InboxNotification): Notification = delegate.build(item)

    internal fun buildSummaryNotification(items: List<InboxNotification>): Notification =
        delegate.buildSummaryNotification(items)

    internal companion object {
        const val CHANNEL_ID = "inbox_updates_v1"
        const val GROUP_KEY_INBOX = "za.org.congregationassistant.INBOX_GROUP"
        const val NOTIFICATION_ID = 0x43414910
        const val SUMMARY_NOTIFICATION_ID = 0x4341491f
        const val CHANNEL_LOCKSCREEN_VISIBILITY = Notification.VISIBILITY_SECRET
        const val NOTIFICATION_VISIBILITY = NotificationCompat.VISIBILITY_SECRET

        internal val CONFIG = GroupedNotificationConfig(
            channelId = CHANNEL_ID,
            channelNameRes = R.string.inbox_notification_channel_name,
            channelDescriptionRes = R.string.inbox_notification_channel_description,
            channelLockscreenVisibility = CHANNEL_LOCKSCREEN_VISIBILITY,
            groupKey = GROUP_KEY_INBOX,
            notificationId = NOTIFICATION_ID,
            summaryNotificationId = SUMMARY_NOTIFICATION_ID,
            smallIconRes = R.drawable.ic_notification_assignment,
            publicNotificationTextRes = R.string.inbox_public_notification_text,
            summaryTitleRes = R.string.inbox_summary_title,
            summaryTextPluralsRes = R.plurals.inbox_summary_text,
            notificationVisibility = NOTIFICATION_VISIBILITY,
            deepLinkUri = ParticipantNotificationDeepLink.INBOX_URI,
        )
    }
}

/**
 * Orders the inbox answers this phone applies, the app's and the background check's
 * alike. A read takes a stamp just before its request is sent. Marking read takes
 * one once WordPress has answered: that answer is at least as new as any read that
 * started before it, which may still have the item unread. An answer whose stamp is
 * older than the newest one applied is dropped, so a slow load cannot bring back as
 * unread an item marked read meanwhile, and the app cannot undo what the background
 * check has just notified (nor the check what the app has just marked read).
 * The feed last applied is kept, so the app can show it in place of one dropped.
 */
internal class InboxFeedOrder {
    private var issued = 0L
    private var shown = 0L
    private var newest: Pair<String, InboxFeed>? = null

    @Synchronized
    fun ticket(): Long = ++issued

    /**
     * True when the answer to [ticket] may be applied: no later-stamped answer was.
     * [feed], for [deviceId], then becomes the newest applied feed.
     */
    @Synchronized
    fun accept(ticket: Long, deviceId: String? = null, feed: InboxFeed? = null): Boolean {
        if (ticket < shown) return false
        shown = ticket
        newest = if (deviceId != null && feed != null) deviceId to feed else null
        return true
    }

    /** The feed of the newest answer applied for [deviceId], if it is still known. */
    @Synchronized
    fun newestFeed(deviceId: String): InboxFeed? = newest?.takeIf { it.first == deviceId }?.second

    /** Forgets the newest applied feed, when the phone is disconnected. */
    @Synchronized
    fun forgetFeed() {
        newest = null
    }

    /** True while no later-stamped answer than [ticket]'s was accepted. */
    @Synchronized
    fun isNewest(ticket: Long): Boolean = ticket == shown

    companion object {
        /** One order for the whole process: the app and the background check share it. */
        val shared = InboxFeedOrder()
    }
}

/** Coordinates foreground inbox loads and background notifications. */
internal object InboxNotificationCoordinator {
    /**
     * Applies [feed], stamped [stamp] by [InboxFeedOrder.shared], unless a later-stamped
     * answer was applied first. Returns whether it was applied.
     */
    fun apply(
        context: Context,
        deviceId: String,
        feed: InboxFeed,
        notify: Boolean,
        stamp: Long,
        source: CheckSource = CheckSource(),
    ): Boolean {
        val card = PushNoticeCard(context, PushKind.INBOX)
        return apply(
            store = InboxNotificationStore(context),
            publisher = InboxNotificationPublisher(
                context = context,
                quiet = source.quiet(card.shownSince(), newestNewsAt(feed.items.map(InboxNotification::createdAt))),
            ),
            order = InboxFeedOrder.shared,
            deviceId = deviceId,
            feed = feed,
            notify = notify,
            stamp = stamp,
        ).also { card.cancel() }
    }

    fun apply(
        store: InboxNotificationStore,
        publisher: InboxNotificationPosting,
        order: InboxFeedOrder,
        deviceId: String,
        feed: InboxFeed,
        notify: Boolean,
        stamp: Long,
    ): Boolean {
        synchronized(InboxNotificationStore.lock) {
            if (!order.accept(stamp, deviceId, feed)) return false
            val delivery = inboxDelivery(
                items = feed.items,
                seenIds = store.seen(deviceId),
                notify = inboxMayNotify(
                    requested = notify,
                    hasBaseline = store.lastVersion(deviceId) != null,
                    enabled = store.notificationsEnabled(),
                    canPost = publisher.canPost(),
                ),
                shownTexts = publisher.shownTexts(),
            )
            delivery.cancelIds.forEach(publisher::cancel)
            // Whoever asks, the app too: its answer saves the version the next check compares with.
            delivery.rewrite.forEach(publisher::rewrite)
            val posted = delivery.notify.filter(publisher::publish).mapTo(mutableSetOf(), InboxNotification::id)
            val failed = delivery.notify.mapTo(mutableSetOf(), InboxNotification::id) - posted
            publisher.publishSummary(
                items = feed.items,
                posted = posted,
                cancelled = delivery.cancelIds,
            )
            store.record(
                deviceId = deviceId,
                version = feed.version,
                versionToken = feed.versionToken,
                seenIds = delivery.seenIds - failed,
            )
        }
        return true
    }

    fun clear(context: Context) {
        synchronized(InboxNotificationStore.lock) {
            InboxNotificationPublisher(context).cancelAll()
            InboxNotificationStore(context).clear()
            InboxFeedOrder.shared.forgetFeed()
        }
    }
}

internal object InboxNotificationWorkScheduler {
    const val UNIQUE_WORK_NAME = "inbox-updates-check"

    fun schedule(context: Context) {
        PeriodicNotificationWork.schedule<InboxNotificationWorker>(context, UNIQUE_WORK_NAME)
    }

    /**
     * One check now, beside the 15-minute one: the same worker, so it signs only when the
     * unsigned answer says the inbox changed. Asked for twice, it runs once.
     */
    fun enqueueCatchUp(context: Context) {
        WorkManager.getInstance(context.applicationContext).enqueueUniqueWork(
            CATCH_UP_WORK_NAME,
            ExistingWorkPolicy.KEEP,
            OneTimeWorkRequestBuilder<InboxNotificationWorker>()
                .setConstraints(Constraints.Builder().setRequiredNetworkType(NetworkType.CONNECTED).build())
                .build(),
        )
    }

    /**
     * The phone is in use again: makes up for a check that was skipped while it was
     * locked, once. A check that meets the lock again leaves its mark again.
     */
    fun catchUpAfterUnlock(context: Context) {
        catchUpAfterUnlock(InboxNotificationStore(context)) { enqueueCatchUp(context) }
    }

    /** Takes the mark off before asking for the check, so two callers ask for one check. */
    fun catchUpAfterUnlock(store: InboxNotificationStore, enqueue: () -> Unit) {
        val due = synchronized(InboxNotificationStore.lock) {
            inboxCatchUpAfterUnlockDue(
                enabled = store.notificationsEnabled(),
                skippedWhileLocked = store.skippedWhileLocked(),
            ) && store.setSkippedWhileLocked(false)
        }
        if (due) enqueue()
    }

    /** A push said the inbox has something new; [cardShown] when its general card was posted. */
    fun checkNow(context: Context, cardShown: Boolean) {
        PeriodicNotificationWork.checkNow<InboxNotificationWorker>(context, PUSH_WORK_NAME, cardShown)
    }

    fun cancel(context: Context) {
        PeriodicNotificationWork.cancel(context, PUSH_WORK_NAME)
        val workManager = WorkManager.getInstance(context.applicationContext)
        workManager.cancelUniqueWork(UNIQUE_WORK_NAME)
        workManager.cancelUniqueWork(CATCH_UP_WORK_NAME)
    }

    const val CATCH_UP_WORK_NAME = "inbox-updates-catch-up"
    const val PUSH_WORK_NAME = "inbox-updates-push-check"
}

/**
 * The background check signs a request only after the unsigned "has it changed?"
 * check says so, and that check needs the token and version a foreground load
 * saved. Without them (an older plugin with no inbox, a load that failed, a server
 * that sent no token) the worker waits for the app to open: a signed call every
 * 15 minutes would rotate the refresh token in the background, and a rotation cut
 * short there can end the phone's connection.
 */
internal fun inboxWorkerMayFetch(cachedToken: String?, cachedVersion: String?): Boolean =
    cachedToken != null && cachedVersion != null

/** What the background check does with the unsigned version answer. */
internal enum class InboxWorkerStep { NOTHING_NEW, FETCH }

/** The check token a `""` version answer was signed for, and when (ms since the epoch). */
internal data class InboxEmptyAnswerTry(val token: String, val at: Long)

/** How long a `""` answer for the same token is not signed for again. */
internal const val INBOX_EMPTY_ANSWER_RETRY_MILLIS = 12L * 60 * 60 * 1000

/**
 * `""` is not proof that the phone is gone: WordPress also answers it after a token
 * key change and when its database fails. It takes the signed path like a new
 * version. That answer stores the new token after a key change, and a revoked or
 * disconnected phone's 401 ends the session (and the worker then removes the inbox
 * notifications and stops). While a fault lasts, the signed answer stores nothing,
 * so `""` for the same token is signed for again only after
 * [INBOX_EMPTY_ANSWER_RETRY_MILLIS] ([lastEmptyTry], kept until a feed is recorded):
 * a signed call every 15 minutes would rotate the refresh token in the background.
 */
internal fun inboxWorkerStep(
    remoteVersion: String,
    cachedVersion: String?,
    cachedToken: String,
    lastEmptyTry: InboxEmptyAnswerTry?,
    now: Long,
): InboxWorkerStep =
    when (remoteVersion) {
        "" -> if (
            lastEmptyTry?.token == cachedToken &&
            now - lastEmptyTry.at in 0 until INBOX_EMPTY_ANSWER_RETRY_MILLIS
        ) {
            InboxWorkerStep.NOTHING_NEW
        } else {
            InboxWorkerStep.FETCH
        }
        cachedVersion -> InboxWorkerStep.NOTHING_NEW
        else -> InboxWorkerStep.FETCH
    }

internal object InboxNotificationWorkerLock {
    val mutex = Mutex()
}

internal class InboxNotificationWorker(
    applicationContext: Context,
    parameters: WorkerParameters,
) : CoroutineWorker(applicationContext, parameters) {
    private val source = PeriodicNotificationWork.source(inputData)

    override suspend fun doWork(): Result =
        InboxNotificationWorkerLock.mutex.withLock {
            PeriodicNotificationWork.settleCard(
                context = applicationContext,
                kind = PushKind.INBOX,
                outcome = check(),
                source = source,
            )
            Result.success()
        }

    private suspend fun check(): CheckOutcome {
        val store = InboxNotificationStore(applicationContext)
        if (!store.notificationsEnabled()) return CheckOutcome.SETTLED
        if (!InboxNotificationPublisher(applicationContext).canPost()) return CheckOutcome.SETTLED
        val api = MobileApiProvider.get(applicationContext)
        val session = api.currentSession()
        if (session == null) {
            // A process started while the phone is locked reads no session at all.
            if (api.isCredentialDeviceLocked()) waitForUnlock(store)
            return forgetIfConnectionIsGone(api)
        }
        if ("assignments:self" !in session.scopes) return CheckOutcome.SETTLED
        if (api.isCredentialDeviceLocked()) {
            waitForUnlock(store)
            return CheckOutcome.COULD_NOT_READ
        }
        // Unlocked: this check is the one that makes up for any skipped behind the lock screen.
        synchronized(InboxNotificationStore.lock) { store.setSkippedWhileLocked(false) }
        PushSync.requestIfOwed(applicationContext)
        if (api.backgroundCredentialAccessState() != BackgroundCredentialAccessState.COMPATIBLE) {
            return CheckOutcome.COULD_NOT_READ
        }
        val cachedToken = store.versionToken(session.deviceId)
        val cachedVersion = store.lastVersion(session.deviceId)
        if (!inboxWorkerMayFetch(cachedToken, cachedVersion)) return CheckOutcome.COULD_NOT_READ
        val token = checkNotNull(cachedToken)
        try {
            val remoteVersion = api.inboxVersion(session.server, token)
            val now = System.currentTimeMillis()
            val lastEmptyTry = store.emptyAnswerTry(session.deviceId)
            when (inboxWorkerStep(remoteVersion, cachedVersion, token, lastEmptyTry, now)) {
                InboxWorkerStep.NOTHING_NEW -> return CheckOutcome.SETTLED
                InboxWorkerStep.FETCH -> Unit
            }
            if (remoteVersion.isEmpty()) {
                synchronized(InboxNotificationStore.lock) {
                    store.recordEmptyAnswerTry(InboxEmptyAnswerTry(token, now))
                }
            }
            val stamp = InboxFeedOrder.shared.ticket()
            val feed = api.inbox()
            if (api.currentSession()?.deviceId != session.deviceId) return CheckOutcome.SETTLED
            InboxNotificationCoordinator.apply(
                context = applicationContext,
                deviceId = session.deviceId,
                feed = feed,
                notify = true,
                stamp = stamp,
                source = source,
            )
        } catch (error: CancellationException) {
            throw error
        } catch (_: Exception) {
            return forgetIfConnectionIsGone(api)
        }
        return CheckOutcome.SETTLED
    }

    /**
     * An administrator phone cannot sign while it is locked. The skipped check is made up
     * for when the app is next opened, or at the unlock itself while this process lives;
     * otherwise the next 15-minute check after the unlock does it.
     */
    private fun waitForUnlock(store: InboxNotificationStore) {
        synchronized(InboxNotificationStore.lock) { store.setSkippedWhileLocked(true) }
        UnlockCatchUp.arm(applicationContext)
    }

    private fun forgetIfConnectionIsGone(api: MobileApiClient): CheckOutcome {
        val session = api.currentSession()
        if (!messageConnectionIsGone(hasSession = session != null, credentialsLocked = api.isCredentialDeviceLocked())) {
            return CheckOutcome.COULD_NOT_READ
        }
        InboxNotificationCoordinator.clear(applicationContext)
        InboxNotificationWorkScheduler.cancel(applicationContext)
        return CheckOutcome.SETTLED
    }
}

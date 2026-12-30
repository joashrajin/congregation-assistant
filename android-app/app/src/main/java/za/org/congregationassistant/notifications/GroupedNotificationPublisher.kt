package za.org.congregationassistant.notifications

import android.app.Notification
import android.app.NotificationChannel
import android.app.NotificationManager
import android.app.PendingIntent
import android.content.Context
import android.content.Intent
import android.os.Build
import androidx.annotation.DrawableRes
import androidx.annotation.PluralsRes
import androidx.annotation.StringRes
import androidx.core.app.NotificationCompat
import androidx.core.content.ContextCompat
import androidx.core.net.toUri
import androidx.work.Constraints
import androidx.work.Data
import androidx.work.ExistingPeriodicWorkPolicy
import androidx.work.ExistingWorkPolicy
import androidx.work.ListenableWorker
import androidx.work.NetworkType
import androidx.work.OneTimeWorkRequestBuilder
import androidx.work.OutOfQuotaPolicy
import androidx.work.PeriodicWorkRequestBuilder
import androidx.work.WorkManager
import androidx.work.workDataOf
import java.util.concurrent.TimeUnit
import za.org.congregationassistant.MainActivity
import za.org.congregationassistant.R
import za.org.congregationassistant.notifications.push.CheckOutcome
import za.org.congregationassistant.notifications.push.CheckSource
import za.org.congregationassistant.notifications.push.GeneralCardStep
import za.org.congregationassistant.notifications.push.PushKind
import za.org.congregationassistant.notifications.push.PushNoticeCard
import za.org.congregationassistant.notifications.push.generalCardStep
import za.org.congregationassistant.notifications.push.pushShowsCardFirst

/** What to do with a notification group's summary after a pass. */
internal enum class GroupSummaryAction { POST, LEAVE, CANCEL }

/**
 * The group's notifications that are up although the summary would not list them ([listed]): the
 * app went by a list without them, such as the copy saved on the phone, which leaves some out.
 */
internal fun notificationsNotListed(
    alreadyActive: Set<String>,
    posted: Set<String>,
    cancelled: Set<String>,
    listed: Set<String>,
): Set<String> = (alreadyActive + posted) - cancelled - listed

/**
 * Android cancels every notification of a group when the app cancels the group's
 * summary, so the summary is cancelled only once none of the group's items are
 * left, and stays as it is over any it would not list ([notListed]). Two or more
 * are summarised; one left under a summary that is already up keeps it (now
 * listing that one) instead of losing the item with it; one alone gets no summary.
 */
internal fun groupSummaryAction(
    summarised: Int,
    notListed: Int,
    summaryActive: Boolean,
    canPost: Boolean,
): GroupSummaryAction =
    when {
        summarised == 0 && notListed > 0 -> GroupSummaryAction.LEAVE
        summarised == 0 -> GroupSummaryAction.CANCEL
        !canPost -> GroupSummaryAction.LEAVE
        summarised > 1 || summaryActive -> GroupSummaryAction.POST
        else -> GroupSummaryAction.LEAVE
    }

internal data class GroupedNotificationConfig(
    val channelId: String,
    @StringRes val channelNameRes: Int,
    @StringRes val channelDescriptionRes: Int,
    val channelLockscreenVisibility: Int,
    val groupKey: String,
    val notificationId: Int,
    val summaryNotificationId: Int,
    @DrawableRes val smallIconRes: Int,
    @StringRes val publicNotificationTextRes: Int,
    @StringRes val summaryTitleRes: Int,
    @PluralsRes val summaryTextPluralsRes: Int,
    val notificationVisibility: Int,
    val deepLinkUri: String,
)

internal class GroupedNotificationPublisher<T>(
    context: Context,
    private val config: GroupedNotificationConfig,
    private val itemId: (T) -> String,
    private val itemTitle: (Context, T) -> String,
    private val itemBody: (T) -> String,
    private val summaryLine: (T) -> String,
    private val summaryItems: (
        items: List<T>,
        alreadyActive: Set<String>,
        posted: Set<String>,
        cancelled: Set<String>,
    ) -> List<T>,
    /** Posts without a sound: a push has already alerted the person to the same news. */
    private val quiet: Boolean = false,
    /** Where an item's own notification leads; the group's summary leads to the config's. */
    private val itemDeepLink: (T) -> String = { config.deepLinkUri },
) {
    private val applicationContext = context.applicationContext
    private val notificationManager =
        applicationContext.getSystemService(NotificationManager::class.java)

    fun canPost(): Boolean = permissionState() == NotificationPermissionState.GRANTED

    fun permissionState(): NotificationPermissionState {
        if (!ParticipantNotificationPublisher.hasRuntimePermission(applicationContext)) {
            return NotificationPermissionState.RUNTIME_PERMISSION_REQUIRED
        }
        return try {
            val channelOff = notificationManager.getNotificationChannel(config.channelId)?.importance ==
                NotificationManager.IMPORTANCE_NONE
            if (notificationManager.areNotificationsEnabled() && !channelOff) {
                NotificationPermissionState.GRANTED
            } else {
                NotificationPermissionState.BLOCKED_IN_SYSTEM_SETTINGS
            }
        } catch (_: RuntimeException) {
            NotificationPermissionState.BLOCKED_IN_SYSTEM_SETTINGS
        }
    }

    fun publish(item: T): Boolean =
        try {
            notificationManager.createNotificationChannel(channel())
            notificationManager.notify(itemId(item), config.notificationId, build(item))
            true
        } catch (_: RuntimeException) {
            false
        }

    /** What the notification of each item that is still showing says, by item id. */
    fun shownTexts(): Map<String, String> =
        showing().mapNotNull { (id, notification) ->
            notification.extras.getCharSequence(NotificationCompat.EXTRA_TEXT)?.let { id to it.toString() }
        }.toMap()

    /**
     * Writes [item] again in its own notification: the same one, at the same time, without
     * sound, vibration or pop-up. One that was dismissed meanwhile is not brought back.
     */
    fun rewrite(item: T): Boolean {
        val shown = showing()[itemId(item)] ?: return false
        return try {
            notificationManager.notify(itemId(item), config.notificationId, build(item, replaces = shown))
            true
        } catch (_: RuntimeException) {
            false
        }
    }

    private fun showing(): Map<String, Notification> =
        try {
            notificationManager.activeNotifications
                .filter { it.id == config.notificationId && it.tag != null }
                .associate { it.tag to it.notification }
        } catch (_: RuntimeException) {
            emptyMap()
        }

    fun cancel(itemId: String) {
        try {
            notificationManager.cancel(itemId, config.notificationId)
        } catch (_: RuntimeException) {
            // Safe to ignore if already dismissed or restricted by the device.
        }
    }

    fun cancelAll() {
        try {
            notificationManager.cancel(config.summaryNotificationId)
            notificationManager.activeNotifications
                .filter { it.id == config.notificationId && it.tag != null }
                .forEach { cancel(it.tag) }
        } catch (_: RuntimeException) {
            // Safe to ignore.
        }
    }

    /**
     * Posts the group summary for the items notified now, or removes it once none
     * remain ([groupSummaryAction]: cancelling it would take the last item's
     * notification with it). Android updates its active list asynchronously, so the
     * list is built from what this pass just [posted] and [cancelled] on top of what
     * was already showing, never from a list read straight after notify() or cancel().
     */
    fun publishSummary(
        items: List<T>,
        posted: Set<String>,
        cancelled: Set<String>,
    ): Boolean =
        try {
            val active = try {
                notificationManager.activeNotifications.toList()
            } catch (_: RuntimeException) {
                emptyList()
            }
            val alreadyActive = active.asSequence()
                .filter { it.id == config.notificationId && it.tag != null }
                .mapTo(mutableSetOf()) { it.tag }
            val summarised = summaryItems(items, alreadyActive, posted, cancelled)
            val notListed = notificationsNotListed(alreadyActive, posted, cancelled, summarised.mapTo(mutableSetOf(), itemId))
            val summaryActive = active.any { it.id == config.summaryNotificationId && it.tag == null }
            when (groupSummaryAction(summarised.size, notListed.size, summaryActive, canPost())) {
                GroupSummaryAction.POST -> {
                    notificationManager.createNotificationChannel(channel())
                    notificationManager.notify(config.summaryNotificationId, buildSummaryNotification(summarised))
                }
                GroupSummaryAction.CANCEL -> notificationManager.cancel(config.summaryNotificationId)
                GroupSummaryAction.LEAVE -> Unit
            }
            true
        } catch (_: RuntimeException) {
            false
        }

    internal fun channel(): NotificationChannel =
        NotificationChannel(
            config.channelId,
            applicationContext.getString(config.channelNameRes),
            NotificationManager.IMPORTANCE_DEFAULT,
        ).apply {
            description = applicationContext.getString(config.channelDescriptionRes)
            lockscreenVisibility = config.channelLockscreenVisibility
        }

    /** [replaces]: the notification of this item that is showing, when only its text changes. */
    internal fun build(item: T, replaces: Notification? = null): Notification {
        val title = itemTitle(applicationContext, item)
        val body = itemBody(item)
        return NotificationCompat.Builder(applicationContext, config.channelId)
            .setSmallIcon(config.smallIconRes)
            .setColor(ContextCompat.getColor(applicationContext, R.color.brand_primary))
            .setContentTitle(title)
            .setContentText(body)
            .setStyle(NotificationCompat.BigTextStyle().bigText(body))
            .setAutoCancel(true)
            .setLocalOnly(true)
            .setGroup(config.groupKey)
            .setSilent(quiet)
            .setVisibility(config.notificationVisibility)
            .setPublicVersion(
                NotificationCompat.Builder(applicationContext, config.channelId)
                    .setSmallIcon(config.smallIconRes)
                    .setContentTitle(applicationContext.getString(R.string.app_name))
                    .setContentText(applicationContext.getString(config.publicNotificationTextRes))
                    .setLocalOnly(true)
                    .setVisibility(NotificationCompat.VISIBILITY_PUBLIC)
                    .build(),
            )
            .setContentIntent(deepLinkPendingIntent(config.notificationId, itemDeepLink(item)))
            .apply {
                if (replaces != null) {
                    setWhen(replaces.`when`)
                    setOnlyAlertOnce(true)
                    setSilent(true)
                }
            }
            .build()
    }

    internal fun buildSummaryNotification(items: List<T>): Notification {
        val title = applicationContext.getString(config.summaryTitleRes)
        val text = applicationContext.resources.getQuantityString(
            config.summaryTextPluralsRes,
            items.size,
            items.size,
        )
        val style = NotificationCompat.InboxStyle()
            .setBigContentTitle(title)
            .setSummaryText(text)
        items.forEach { item ->
            style.addLine(summaryLine(item))
        }
        return NotificationCompat.Builder(applicationContext, config.channelId)
            .setSmallIcon(config.smallIconRes)
            .setColor(ContextCompat.getColor(applicationContext, R.color.brand_primary))
            .setContentTitle(title)
            .setContentText(text)
            .setStyle(style)
            .setAutoCancel(true)
            .setLocalOnly(true)
            .setGroup(config.groupKey)
            .setGroupSummary(true)
            .setSilent(quiet)
            .setOnlyAlertOnce(true)
            .setVisibility(config.notificationVisibility)
            .setPublicVersion(
                NotificationCompat.Builder(applicationContext, config.channelId)
                    .setSmallIcon(config.smallIconRes)
                    .setContentTitle(title)
                    .setContentText(applicationContext.getString(config.publicNotificationTextRes))
                    .setLocalOnly(true)
                    .setVisibility(NotificationCompat.VISIBILITY_PUBLIC)
                    .build(),
            )
            .setContentIntent(deepLinkPendingIntent(config.summaryNotificationId))
            .build()
    }

    internal fun deepLinkPendingIntent(requestCode: Int, uri: String = config.deepLinkUri): PendingIntent =
        PendingIntent.getActivity(
            applicationContext,
            requestCode,
            Intent(applicationContext, MainActivity::class.java).apply {
                action = Intent.ACTION_VIEW
                data = uri.toUri()
                flags = Intent.FLAG_ACTIVITY_CLEAR_TOP or Intent.FLAG_ACTIVITY_SINGLE_TOP
            },
            PendingIntent.FLAG_UPDATE_CURRENT or PendingIntent.FLAG_IMMUTABLE,
        )
}

internal object PeriodicNotificationWork {
    internal const val INTERVAL_MINUTES = 15L

    /** Check about every 15 minutes while the phone has a network. */
    inline fun <reified W : ListenableWorker> schedule(context: Context, uniqueWorkName: String) {
        WorkManager.getInstance(context.applicationContext).enqueueUniquePeriodicWork(
            uniqueWorkName,
            ExistingPeriodicWorkPolicy.KEEP,
            PeriodicWorkRequestBuilder<W>(INTERVAL_MINUTES, TimeUnit.MINUTES)
                .setConstraints(Constraints.Builder().setRequiredNetworkType(NetworkType.CONNECTED).build())
                .build(),
        )
    }

    /**
     * One check now, for a push: it says whether it read what is new ([CheckOutcome]). A
     * check that is already running may have asked just before the news, so this one
     * follows it. From Android 12 on Android runs it at once, even in battery saver;
     * before that an app cannot ask for it without a foreground service, which this app
     * does not have, so the push shows its general card first ([pushShowsCardFirst]).
     * [cardShown]: that card was posted for this push.
     */
    inline fun <reified W : ListenableWorker> checkNow(context: Context, uniqueWorkName: String, cardShown: Boolean) {
        val request = OneTimeWorkRequestBuilder<W>()
            .setInputData(workDataOf(FOR_PUSH_KEY to true, CARD_SHOWN_KEY to cardShown))
            .setConstraints(Constraints.Builder().setRequiredNetworkType(NetworkType.CONNECTED).build())
        if (Build.VERSION.SDK_INT >= Build.VERSION_CODES.S) {
            request.setExpedited(OutOfQuotaPolicy.RUN_AS_NON_EXPEDITED_WORK_REQUEST)
        }
        WorkManager.getInstance(context.applicationContext)
            .enqueueUniqueWork(uniqueWorkName, ExistingWorkPolicy.APPEND_OR_REPLACE, request.build())
    }

    /** Input key of a check a push asked for. */
    internal const val FOR_PUSH_KEY = "for-push"

    /** Input key of a check whose push already posted its general card. */
    internal const val CARD_SHOWN_KEY = "card-shown"

    /** What asked for the check with this input; a planned one has none. */
    fun source(input: Data): CheckSource = CheckSource(
        forPush = input.getBoolean(FOR_PUSH_KEY, false),
        cardShown = input.getBoolean(CARD_SHOWN_KEY, false),
    )

    /** Settles a push's general card after a check ([generalCardStep]). */
    fun settleCard(context: Context, kind: PushKind, outcome: CheckOutcome, source: CheckSource) {
        val card = PushNoticeCard(context, kind)
        when (generalCardStep(outcome, source)) {
            GeneralCardStep.CANCEL -> card.cancel()
            GeneralCardStep.POST -> card.post()
            GeneralCardStep.LEAVE -> Unit
        }
    }

    fun cancel(context: Context, uniqueWorkName: String) {
        WorkManager.getInstance(context.applicationContext).cancelUniqueWork(uniqueWorkName)
    }
}

package za.org.congregationassistant.notifications.push

import android.app.Notification
import android.app.NotificationManager
import android.app.PendingIntent
import android.content.Context
import android.content.Intent
import androidx.core.app.NotificationCompat
import androidx.core.content.ContextCompat
import androidx.core.net.toUri
import za.org.congregationassistant.MainActivity
import za.org.congregationassistant.R
import za.org.congregationassistant.notifications.CongregationMessagePublisher
import za.org.congregationassistant.notifications.InboxNotificationPublisher
import za.org.congregationassistant.notifications.ParticipantNotificationDeepLink

/**
 * The general card of a push: that something is new, not what. It uses the channel of the
 * notifications it stands in for, so a channel the person turned off stays off, and gives
 * way to them as soon as the phone has read what is new.
 */
internal class PushNoticeCard(context: Context, private val kind: PushKind) {
    private val applicationContext = context.applicationContext
    private val notificationManager = applicationContext.getSystemService(NotificationManager::class.java)
    private val messages = kind == PushKind.MESSAGE

    fun post(): Boolean = try {
        notificationManager.createNotificationChannel(
            if (messages) {
                CongregationMessagePublisher(applicationContext).channel()
            } else {
                InboxNotificationPublisher(applicationContext).channel()
            },
        )
        notificationManager.notify(TAG, notificationId, build())
        true
    } catch (_: RuntimeException) {
        false
    }

    /** When the card that shows was posted, or null when none does. */
    fun shownSince(): Long? = try {
        notificationManager.activeNotifications.firstOrNull { it.tag == TAG && it.id == notificationId }?.postTime
    } catch (_: RuntimeException) {
        null
    }

    fun cancel() {
        try {
            notificationManager.cancel(TAG, notificationId)
        } catch (_: RuntimeException) {
            // Already dismissed, or restricted by the device.
        }
    }

    private val notificationId = if (messages) MESSAGE_NOTIFICATION_ID else INBOX_NOTIFICATION_ID

    internal fun build(): Notification =
        NotificationCompat.Builder(
            applicationContext,
            if (messages) CongregationMessagePublisher.CHANNEL_ID else InboxNotificationPublisher.CHANNEL_ID,
        )
            .setSmallIcon(if (messages) R.drawable.ic_notification_message else R.drawable.ic_notification_assignment)
            .setColor(ContextCompat.getColor(applicationContext, R.color.brand_primary))
            .setContentTitle(applicationContext.getString(R.string.app_name))
            .setContentText(
                applicationContext.getString(
                    if (messages) R.string.push_message_notification_text else R.string.push_inbox_notification_text,
                ),
            )
            .setAutoCancel(true)
            .setLocalOnly(true)
            .setVisibility(
                if (messages) NotificationCompat.VISIBILITY_PUBLIC else InboxNotificationPublisher.NOTIFICATION_VISIBILITY,
            )
            .setContentIntent(
                PendingIntent.getActivity(
                    applicationContext,
                    notificationId,
                    Intent(applicationContext, MainActivity::class.java).apply {
                        action = Intent.ACTION_VIEW
                        data = if (messages) {
                            ParticipantNotificationDeepLink.MESSAGES_URI
                        } else {
                            ParticipantNotificationDeepLink.INBOX_URI
                        }.toUri()
                        flags = Intent.FLAG_ACTIVITY_CLEAR_TOP or Intent.FLAG_ACTIVITY_SINGLE_TOP
                    },
                    PendingIntent.FLAG_UPDATE_CURRENT or PendingIntent.FLAG_IMMUTABLE,
                ),
            )
            .build()

    internal companion object {
        const val TAG = "push-notice"
        const val MESSAGE_NOTIFICATION_ID = 0x43415001
        const val INBOX_NOTIFICATION_ID = 0x43415002
    }
}

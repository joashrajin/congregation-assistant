package za.org.congregationassistant.notifications

import android.content.BroadcastReceiver
import android.content.Context
import android.content.Intent
import kotlinx.coroutines.CoroutineScope
import kotlinx.coroutines.Dispatchers
import kotlinx.coroutines.SupervisorJob
import kotlinx.coroutines.launch
import kotlinx.coroutines.withTimeout
import java.util.UUID

/**
 * Durably hands a timezone/clock change to WorkManager. The coordinator Worker
 * performs the rebase itself so process death after this broadcast completes
 * cannot strand provisional children before their ownership commit.
 */
internal class ParticipantNotificationClockChangeReceiver : BroadcastReceiver() {
    override fun onReceive(context: Context, intent: Intent) {
        if (!isParticipantNotificationClockChange(intent.action)) return

        val applicationContext = context.applicationContext
        val pendingResult = goAsync()
        receiverScope.launch {
            try {
                withTimeout(RECEIVER_COMPLETION_TIMEOUT_MILLIS) {
                    ParticipantNotificationWorkScheduler(applicationContext)
                        .persistClockChangeCoordinator(UUID.randomUUID().toString())
                }
            } catch (_: Exception) {
                // The old generation remains authoritative if the durable
                // WorkManager handoff fails.
            } finally {
                pendingResult.finish()
            }
        }
    }

    internal companion object {
        const val RECEIVER_COMPLETION_TIMEOUT_MILLIS = 8_000L

        private val receiverScope =
            CoroutineScope(SupervisorJob() + Dispatchers.IO)
    }
}

internal fun isParticipantNotificationClockChange(action: String?): Boolean =
    action == Intent.ACTION_TIMEZONE_CHANGED ||
        action == Intent.ACTION_TIME_CHANGED

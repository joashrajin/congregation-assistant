package za.org.congregationassistant.notifications

import android.app.NotificationManager
import android.content.Context
import androidx.work.Worker
import androidx.work.WorkerParameters

/**
 * Retries local notification removal without reading credentials, sessions,
 * assignments, or reminder settings.
 */
internal class ParticipantNotificationCleanupWorker(
    applicationContext: Context,
    parameters: WorkerParameters,
) : Worker(applicationContext, parameters) {
    override fun doWork(): Result {
        return try {
            synchronized(ParticipantNotificationStateLock.monitor) {
                val store = ParticipantNotificationCleanupStore(applicationContext)
                val fallbackDebts =
                    ParticipantNotificationCleanupScheduler.decodeCleanupDebts(
                        inputData.getNullableStringArray(
                            ParticipantNotificationCleanupScheduler
                                .FALLBACK_DEBTS_KEY,
                        ),
                    )
                val candidates = (store.cleanupDebts() + fallbackDebts)
                    .filter(store::shouldCancel)
                    .distinctBy(ParticipantNotificationCleanupDebt::notificationId)
                    .toSet()
                if (candidates.isEmpty()) return Result.success()
                val manager =
                    applicationContext.getSystemService(NotificationManager::class.java)
                val failedIds =
                    ParticipantNotificationPublisher
                        .failedNotificationIdsAfterBoundedAttempts(
                            notificationIds =
                                candidates.mapTo(mutableSetOf()) {
                                    it.notificationId
                                },
                            cancel = manager::cancel,
                        )
                val completedDebts =
                    candidates.filterTo(mutableSetOf()) {
                        it.notificationId !in failedIds
                    }
                if (!store.completeCleanup(completedDebts)) return Result.retry()
                val failedDebts = candidates
                    .filterTo(mutableSetOf()) { it.notificationId in failedIds }
                    .mapTo(mutableSetOf()) { it.copy(cancelIfStateMissing = false) }
                if (failedDebts.isNotEmpty() && !store.markCleanup(failedDebts)) {
                    return Result.retry()
                }
                if (failedIds.isEmpty()) Result.success() else Result.retry()
            }
        } catch (_: RuntimeException) {
            Result.retry()
        }
    }
}

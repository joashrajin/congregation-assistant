package za.org.congregationassistant.notifications

import android.content.Context
import androidx.work.BackoffPolicy
import androidx.work.ExistingWorkPolicy
import androidx.work.OneTimeWorkRequestBuilder
import androidx.work.WorkManager
import androidx.work.workDataOf
import java.util.concurrent.TimeUnit

internal data class ParticipantNotificationCleanupWorkSpec(
    val uniqueName: String,
    val policy: ExistingWorkPolicy,
    val tag: String,
    val fallbackDebt: ParticipantNotificationCleanupDebt,
)

internal class ParticipantNotificationCleanupScheduler(context: Context) {
    private val workManager =
        WorkManager.getInstance(context.applicationContext)

    fun enqueue(
        fallbackDebts: Set<ParticipantNotificationCleanupDebt>,
    ) {
        cleanupWorkSpecs(fallbackDebts).forEach { spec ->
            workManager.enqueueUniqueWork(
                spec.uniqueName,
                spec.policy,
                OneTimeWorkRequestBuilder<ParticipantNotificationCleanupWorker>()
                    .setInputData(
                        workDataOf(
                            FALLBACK_DEBTS_KEY to arrayOf(
                                encodeCleanupDebt(spec.fallbackDebt),
                            ),
                        ),
                    )
                    .setBackoffCriteria(
                        BackoffPolicy.EXPONENTIAL,
                        ParticipantNotificationWorkScheduler.MIN_BACKOFF_MINUTES,
                        TimeUnit.MINUTES,
                    )
                    .addTag(spec.tag)
                    .build(),
            )
        }
    }

    internal companion object {
        private const val UNIQUE_WORK_NAME_PREFIX =
            "participant-assignment-notification-cleanup-v1"
        const val WORK_TAG =
            "participant-assignment-notification-cleanup"
        const val FALLBACK_DEBTS_KEY =
            "participant-assignment-notification-cleanup-fallback-debts"

        fun cleanupWorkSpecs(
            fallbackDebts: Set<ParticipantNotificationCleanupDebt>,
        ): List<ParticipantNotificationCleanupWorkSpec> {
            require(
                fallbackDebts.map { it.notificationId }.toSet().size ==
                    fallbackDebts.size,
            )
            return fallbackDebts.sortedBy { it.notificationId }.map { debt ->
                ParticipantNotificationCleanupWorkSpec(
                    uniqueName = cleanupWorkName(debt.notificationId),
                    // Cleanup is local and unauthenticated. A newer lifecycle
                    // token can safely replace only the same fixed ID without
                    // dropping the other slot's commit-failure fallback.
                    policy = ExistingWorkPolicy.REPLACE,
                    tag = WORK_TAG,
                    fallbackDebt = debt,
                )
            }
        }

        fun cleanupWorkName(notificationId: Int): String {
            require(isParticipantNotificationId(notificationId))
            return "$UNIQUE_WORK_NAME_PREFIX-$notificationId"
        }

        fun encodeCleanupDebt(debt: ParticipantNotificationCleanupDebt): String =
            "${debt.notificationId}|${debt.token}|" +
                (if (debt.cancelIfStateMissing) "1" else "0") +
                "|${debt.cancelIfActiveToken.orEmpty()}"

        fun decodeCleanupDebts(
            encoded: Array<out String?>?,
        ): Set<ParticipantNotificationCleanupDebt> {
            if (encoded == null) return emptySet()
            val decoded = encoded.mapNotNull { value ->
                if (value == null) return@mapNotNull null
                val parts = value.split('|')
                if (parts.size != 4) return@mapNotNull null
                val notificationId = parts[0].toIntOrNull()
                    ?: return@mapNotNull null
                val token = parts[1]
                val cancelIfMissing = when (parts[2]) {
                    "0" -> false
                    "1" -> true
                    else -> return@mapNotNull null
                }
                val cancelIfActiveToken = parts[3].ifEmpty { null }
                if (
                    !isParticipantNotificationId(notificationId) ||
                    !isValidNotificationStateToken(token) ||
                    cancelIfActiveToken != null &&
                    !isValidNotificationStateToken(cancelIfActiveToken)
                ) {
                    return@mapNotNull null
                }
                ParticipantNotificationCleanupDebt(
                    notificationId = notificationId,
                    token = token,
                    cancelIfStateMissing = cancelIfMissing,
                    cancelIfActiveToken = cancelIfActiveToken,
                )
            }
            if (decoded.size != encoded.size) {
                return ALL_PARTICIPANT_NOTIFICATION_IDS.mapTo(mutableSetOf()) {
                    ParticipantNotificationCleanupDebt(
                        notificationId = it,
                        token = MALFORMED_RECOVERY_TOKEN,
                        cancelIfStateMissing = true,
                    )
                }
            }
            return decoded.toSet()
        }
    }
}

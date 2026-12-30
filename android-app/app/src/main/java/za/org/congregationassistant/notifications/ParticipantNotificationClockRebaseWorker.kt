package za.org.congregationassistant.notifications

import android.content.Context
import androidx.work.CoroutineWorker
import androidx.work.WorkerParameters
import kotlinx.coroutines.CancellationException

/**
 * Owns the durable clock-rebase transaction.
 *
 * WorkManager restores this coordinator after process death. Candidate child
 * work is persisted first in an odd, collision-proof generation; only then is
 * that generation committed as authoritative. Interrupted retries replace the
 * same provisional children rather than appending parallel reminder chains.
 */
internal class ParticipantNotificationClockRebaseWorker(
    applicationContext: Context,
    parameters: WorkerParameters,
) : CoroutineWorker(applicationContext, parameters) {
    private val preferences =
        ParticipantNotificationPreferences(applicationContext)
    private val scheduler =
        ParticipantNotificationWorkScheduler(applicationContext)

    override suspend fun doWork(): Result {
        val eventId = inputData.getString(
            ParticipantNotificationWorkScheduler.CLOCK_REBASE_EVENT_ID_KEY,
        )
        if (
            eventId.isNullOrBlank() ||
            eventId.length >
            ParticipantNotificationWorkScheduler.MAX_CLOCK_REBASE_EVENT_ID_LENGTH
        ) {
            return Result.success()
        }

        val reschedule = synchronized(ParticipantNotificationStateLock.monitor) {
            if (preferences.completedClockRebaseEventId() == eventId) {
                null
            } else {
                val settings = preferences.settings()
                val preparedGeneration =
                    preferences.nextWorkGenerationForClockChange()
                if (!settings.assignmentRemindersEnabled || preparedGeneration == null) {
                    ClockRebaseDecision.NoWork
                } else {
                    ClockRebaseDecision.Reschedule(
                        settings = settings,
                        expectedGeneration = preferences.workGeneration(),
                        preparedGeneration = preparedGeneration,
                    )
                }
            }
        }
        if (reschedule == null) {
            return if (
                synchronized(ParticipantNotificationStateLock.monitor) {
                    preferences.confirmCompletedClockRebase(eventId)
                }
            ) {
                Result.success()
            } else {
                Result.retry()
            }
        }
        if (reschedule === ClockRebaseDecision.NoWork) {
            // The monthly report reminder can be on by itself.
            MonthlyReportReminderWorkScheduler.rescheduleIfEnabled(applicationContext)
            return Result.success()
        }
        val work = reschedule as ClockRebaseDecision.Reschedule

        try {
            scheduler.persistClockChangeWork(
                settings = work.settings,
                generation = work.preparedGeneration,
            )
        } catch (error: CancellationException) {
            throw error
        } catch (_: Exception) {
            return Result.retry()
        }

        return when (
            synchronized(ParticipantNotificationStateLock.monitor) {
                when {
                    preferences.completedClockRebaseEventId() == eventId -> {
                        if (preferences.confirmCompletedClockRebase(eventId)) {
                            ClockRebaseCommitOutcome.COMMITTED
                        } else {
                            ClockRebaseCommitOutcome.RETRY
                        }
                    }
                    preferences.workGeneration() != work.expectedGeneration ||
                        preferences.settings() != work.settings -> {
                        ClockRebaseCommitOutcome.SUPERSEDED
                    }
                    preferences.commitPreparedClockChangeGeneration(
                        expectedGeneration = work.expectedGeneration,
                        expectedSettings = work.settings,
                        preparedGeneration = work.preparedGeneration,
                        eventId = eventId,
                    ) -> ClockRebaseCommitOutcome.COMMITTED
                    else -> ClockRebaseCommitOutcome.RETRY
                }
            }
        ) {
            ClockRebaseCommitOutcome.COMMITTED,
            ClockRebaseCommitOutcome.SUPERSEDED -> {
                // The new generation made the planned monthly check a no-op.
                MonthlyReportReminderWorkScheduler.rescheduleIfEnabled(applicationContext)
                Result.success()
            }
            ClockRebaseCommitOutcome.RETRY -> Result.retry()
        }
    }
}

private sealed interface ClockRebaseDecision {
    data object NoWork : ClockRebaseDecision

    data class Reschedule(
        val settings: ParticipantNotificationSettings,
        val expectedGeneration: Long,
        val preparedGeneration: Long,
    ) : ClockRebaseDecision
}

private enum class ClockRebaseCommitOutcome {
    COMMITTED,
    SUPERSEDED,
    RETRY,
}

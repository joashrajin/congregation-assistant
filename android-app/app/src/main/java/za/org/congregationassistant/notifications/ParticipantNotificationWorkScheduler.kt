package za.org.congregationassistant.notifications

import android.content.Context
import androidx.work.BackoffPolicy
import androidx.work.Constraints
import androidx.work.ExistingWorkPolicy
import androidx.work.NetworkType
import androidx.work.OneTimeWorkRequest
import androidx.work.OneTimeWorkRequestBuilder
import androidx.work.Operation
import androidx.work.WorkManager
import androidx.work.await
import androidx.work.workDataOf
import java.time.Duration
import java.time.ZonedDateTime
import java.util.concurrent.TimeUnit

internal enum class ParticipantNotificationWorkOrigin(
    val storedValue: String,
) {
    CHAIN("chain"),
    IMMEDIATE("immediate"),
    BOUNDARY("boundary"),
    UNLOCK_RETRY("unlock-retry"),
    ;

    internal companion object {
        fun fromStoredValue(value: String?): ParticipantNotificationWorkOrigin =
            entries.firstOrNull { it.storedValue == value } ?: CHAIN
    }
}

internal data class ParticipantNotificationWorkSpec(
    val uniqueName: String,
    val policy: ExistingWorkPolicy,
    val requestOrigin: ParticipantNotificationWorkOrigin,
    val generation: Long,
)

internal data class ParticipantNotificationSuccessorRequest(
    val spec: ParticipantNotificationWorkSpec,
    val delay: Duration,
)

internal fun participantNotificationSuccessorRequests(
    now: ZonedDateTime,
    settings: ParticipantNotificationSettings,
    origin: ParticipantNotificationWorkOrigin,
    generation: Long,
    nextSiteBoundary: ZonedDateTime?,
): List<ParticipantNotificationSuccessorRequest> = buildList {
    add(
        ParticipantNotificationSuccessorRequest(
            spec = ParticipantNotificationWorkScheduler.successorWorkSpec(
                origin,
                generation,
            ),
            delay = delayUntilNextReminder(now, settings.reminderTime),
        ),
    )
    nextSiteBoundary?.let { boundary ->
        val untilBoundary = delayUntilVerifiedSiteBoundary(now, boundary)
        add(
            ParticipantNotificationSuccessorRequest(
                spec = ParticipantNotificationWorkScheduler.boundarySuccessorWorkSpec(
                    origin,
                    generation,
                ),
                // One day boundary follows the last by about a day. A site that
                // names a new one minutes away each time must not turn the
                // boundary check into a signed request every few minutes.
                delay = if (origin == ParticipantNotificationWorkOrigin.BOUNDARY) {
                    untilBoundary.coerceAtLeast(
                        Duration.ofMinutes(ParticipantNotificationWorkScheduler.MIN_BOUNDARY_REPEAT_MINUTES),
                    )
                } else {
                    untilBoundary
                },
            ),
        )
    }
}

internal fun durableSuccessorEnqueueOrder(
    requests: List<ParticipantNotificationSuccessorRequest>,
): List<ParticipantNotificationSuccessorRequest> = requests.sortedBy { request ->
    request.spec.policy != ExistingWorkPolicy.KEEP
}

internal suspend fun persistDurableSuccessorRequests(
    requests: List<ParticipantNotificationSuccessorRequest>,
    enqueueAndAwait: suspend (ParticipantNotificationSuccessorRequest) -> Unit,
) {
    // Await each idempotent KEEP request before touching the append-only
    // successor. If an auxiliary enqueue fails, a Worker retry therefore
    // cannot add another successor to the recurring origin chain.
    durableSuccessorEnqueueOrder(requests).forEach { request ->
        enqueueAndAwait(request)
    }
}

internal data class ParticipantNotificationClockRebaseWorkSpecs(
    val chain: ParticipantNotificationWorkSpec,
    val immediate: ParticipantNotificationWorkSpec,
)

internal data class ParticipantNotificationClockCoordinatorSpec(
    val uniqueName: String,
    val policy: ExistingWorkPolicy,
    val eventId: String,
    val tag: String,
)

internal class ParticipantNotificationWorkScheduler(
    context: Context,
) {
    private val applicationContext = context.applicationContext
    private val workManager = WorkManager.getInstance(applicationContext)

    fun enqueueImmediate(generation: Long) {
        val spec = immediateWorkSpec(generation)
        // Deliberately use a different unique name from the reminder chain. The
        // chain almost always holds a pending successor roughly 24h out, so an
        // on-demand check under its name with KEEP would be discarded.
        // Never cancel a running authenticated Worker: cancellation can make
        // one-use refresh-token rotation ambiguous and invalidate the pairing.
        enqueue(
            spec = spec,
            delay = Duration.ZERO,
        )
    }

    /**
     * Hands the broadcast off to WorkManager before BroadcastReceiver.finish().
     * The coordinator owns the multi-step child-enqueue + generation-commit
     * transaction and is rerun automatically if this process dies mid-rebase.
     */
    suspend fun persistClockChangeCoordinator(eventId: String) {
        val spec = clockRebaseCoordinatorSpec(eventId)
        workManager.enqueueUniqueWork(
            spec.uniqueName,
            spec.policy,
            OneTimeWorkRequestBuilder<ParticipantNotificationClockRebaseWorker>()
                .setInputData(
                    workDataOf(CLOCK_REBASE_EVENT_ID_KEY to spec.eventId),
                )
                .setBackoffCriteria(
                    BackoffPolicy.EXPONENTIAL,
                    MIN_BACKOFF_MINUTES,
                    TimeUnit.MINUTES,
                )
                .addTag(spec.tag)
                .build(),
        ).await()
    }

    /**
     * Persists both replacement requests before the receiver is allowed to
     * commit their generation. The delayed immediate request cannot execute
     * against the old generation during the receiver's bounded async window.
     */
    suspend fun persistClockChangeWork(
        settings: ParticipantNotificationSettings,
        generation: Long,
    ) {
        val specs = clockRebaseWorkSpecs(generation)
        enqueue(
            spec = specs.chain,
            delay = delayUntilNextReminder(
                now = ZonedDateTime.now(),
                reminderTime = settings.reminderTime,
            ),
        ).await()
        enqueue(
            spec = specs.immediate,
            delay = Duration.ofMillis(CLOCK_REBASE_IMMEDIATE_DELAY_MILLIS),
        ).await()
    }

    private fun enqueue(
        spec: ParticipantNotificationWorkSpec,
        delay: Duration,
    ): Operation =
        workManager.enqueueUniqueWork(
            spec.uniqueName,
            spec.policy,
            request(delay, spec.requestOrigin, spec.generation),
        )

    fun enqueueSuccessor(
        settings: ParticipantNotificationSettings,
        origin: ParticipantNotificationWorkOrigin,
        generation: Long,
        nextSiteBoundary: ZonedDateTime?,
    ): List<Operation> {
        return successorRequests(
            settings = settings,
            origin = origin,
            generation = generation,
            nextSiteBoundary = nextSiteBoundary,
        ).map { request ->
            // A verified site-midnight wake has its own unique chain. An
            // immediate check therefore cannot lose the earlier boundary to
            // KEEP on an already-pending phone-time chain, and no running
            // authenticated Worker needs to be cancelled or replaced.
            enqueue(request.spec, request.delay)
        }
    }

    fun successorRequests(
        settings: ParticipantNotificationSettings,
        origin: ParticipantNotificationWorkOrigin,
        generation: Long,
        nextSiteBoundary: ZonedDateTime?,
    ): List<ParticipantNotificationSuccessorRequest> =
        participantNotificationSuccessorRequests(
            now = ZonedDateTime.now(),
            settings = settings,
            origin = origin,
            generation = generation,
            nextSiteBoundary = nextSiteBoundary,
        )

    fun enqueueSuccessorRequest(
        request: ParticipantNotificationSuccessorRequest,
    ): Operation = enqueue(request.spec, request.delay)

    fun enqueueUnlockRetry(
        origin: ParticipantNotificationWorkOrigin,
        generation: Long,
        delay: Duration,
    ): Operation = enqueue(unlockRetryWorkSpec(origin, generation), delay)

    fun cancel() {
        // Generation-scoped names prevent stale authenticated work from
        // blocking a fresh activation. The common tag is therefore the only
        // complete cancellation boundary and also covers legacy v1 names.
        workManager.cancelAllWorkByTag(WORK_TAG)
    }

    private fun request(
        delay: Duration,
        origin: ParticipantNotificationWorkOrigin,
        generation: Long,
    ): OneTimeWorkRequest =
        OneTimeWorkRequestBuilder<ParticipantAssignmentNotificationWorker>()
            .setInputData(
                workDataOf(
                    WORK_ORIGIN_KEY to origin.storedValue,
                    WORK_GENERATION_KEY to generation,
                ),
            )
            .setConstraints(
                Constraints.Builder()
                    .setRequiredNetworkType(NetworkType.CONNECTED)
                    .build(),
            )
            .setInitialDelay(delay.toMillis(), TimeUnit.MILLISECONDS)
            .setBackoffCriteria(
                BackoffPolicy.EXPONENTIAL,
                MIN_BACKOFF_MINUTES,
                TimeUnit.MINUTES,
            )
            .addTag(WORK_TAG)
            .build()

    internal companion object {
        private const val UNIQUE_WORK_NAME_PREFIX =
            "participant-assignment-reminder-chain-v2-generation"
        private const val IMMEDIATE_WORK_NAME_PREFIX =
            "participant-assignment-reminder-immediate-v2-generation"
        private const val BOUNDARY_WORK_NAME_PREFIX =
            "participant-assignment-reminder-boundary-v1-generation"
        private const val UNLOCK_RETRY_WORK_NAME_PREFIX =
            "participant-assignment-reminder-unlock-retry-v1-generation"
        const val CLOCK_REBASE_COORDINATOR_WORK_NAME =
            "participant-assignment-reminder-clock-rebase-v1"
        const val WORK_TAG = "participant-assignment-reminder"
        const val WORK_ORIGIN_KEY = "participant-assignment-reminder-origin"
        const val WORK_GENERATION_KEY = "participant-assignment-reminder-generation"
        const val CLOCK_REBASE_EVENT_ID_KEY =
            "participant-assignment-reminder-clock-rebase-event-id"
        const val MIN_BACKOFF_MINUTES = 15L
        const val CLOCK_REBASE_IMMEDIATE_DELAY_MILLIS = 30_000L
        const val SITE_BOUNDARY_GRACE_MINUTES = 2L
        const val MIN_BOUNDARY_REPEAT_MINUTES = 15L

        fun chainWorkName(generation: Long): String =
            "$UNIQUE_WORK_NAME_PREFIX-$generation"

        fun immediateWorkName(generation: Long): String =
            "$IMMEDIATE_WORK_NAME_PREFIX-$generation"

        fun boundaryWorkName(generation: Long): String =
            "$BOUNDARY_WORK_NAME_PREFIX-$generation"

        fun unlockRetryWorkName(generation: Long): String =
            "$UNLOCK_RETRY_WORK_NAME_PREFIX-$generation"

        fun clockRebaseCoordinatorSpec(
            eventId: String,
        ): ParticipantNotificationClockCoordinatorSpec {
            require(eventId.isNotBlank() && eventId.length <= MAX_CLOCK_REBASE_EVENT_ID_LENGTH)
            return ParticipantNotificationClockCoordinatorSpec(
                uniqueName = CLOCK_REBASE_COORDINATOR_WORK_NAME,
                policy = ExistingWorkPolicy.REPLACE,
                eventId = eventId,
                tag = WORK_TAG,
            )
        }

        fun immediateWorkSpec(generation: Long): ParticipantNotificationWorkSpec =
            ParticipantNotificationWorkSpec(
                uniqueName = immediateWorkName(generation),
                policy = ExistingWorkPolicy.KEEP,
                requestOrigin = ParticipantNotificationWorkOrigin.IMMEDIATE,
                generation = generation,
            )

        /**
         * A provisional clock generation cannot own work until the receiver's
         * final guarded preference commit. REPLACE is therefore safe here and
         * makes retries after process death idempotent while also recalculating
         * the delayed chain against the latest wall clock.
         */
        fun clockRebaseWorkSpecs(
            generation: Long,
        ): ParticipantNotificationClockRebaseWorkSpecs =
            ParticipantNotificationClockRebaseWorkSpecs(
                chain = ParticipantNotificationWorkSpec(
                    uniqueName = chainWorkName(generation),
                    policy = ExistingWorkPolicy.REPLACE,
                    requestOrigin = ParticipantNotificationWorkOrigin.CHAIN,
                    generation = generation,
                ),
                immediate = ParticipantNotificationWorkSpec(
                    uniqueName = immediateWorkName(generation),
                    policy = ExistingWorkPolicy.REPLACE,
                    requestOrigin = ParticipantNotificationWorkOrigin.IMMEDIATE,
                    generation = generation,
                ),
            )

        fun successorWorkSpec(
            origin: ParticipantNotificationWorkOrigin,
            generation: Long,
        ): ParticipantNotificationWorkSpec =
            ParticipantNotificationWorkSpec(
                uniqueName = chainWorkName(generation),
                policy = when (origin) {
                    ParticipantNotificationWorkOrigin.CHAIN ->
                        ExistingWorkPolicy.APPEND_OR_REPLACE
                    ParticipantNotificationWorkOrigin.IMMEDIATE,
                    ParticipantNotificationWorkOrigin.BOUNDARY,
                    ParticipantNotificationWorkOrigin.UNLOCK_RETRY ->
                        // An auxiliary check must create the recurring phone-time
                        // chain when it is the first run, but never amplify or
                        // replace an unfinished authenticated chain.
                        ExistingWorkPolicy.KEEP
                },
                requestOrigin = ParticipantNotificationWorkOrigin.CHAIN,
                generation = generation,
            )

        fun boundarySuccessorWorkSpec(
            origin: ParticipantNotificationWorkOrigin,
            generation: Long,
        ): ParticipantNotificationWorkSpec =
            ParticipantNotificationWorkSpec(
                uniqueName = boundaryWorkName(generation),
                policy = if (origin == ParticipantNotificationWorkOrigin.BOUNDARY) {
                    ExistingWorkPolicy.APPEND_OR_REPLACE
                } else {
                    ExistingWorkPolicy.KEEP
                },
                requestOrigin = ParticipantNotificationWorkOrigin.BOUNDARY,
                generation = generation,
            )

        /**
         * A still-locked retry appends its successor behind itself, like the
         * phone-time chain. Any other locked check keeps a pending retry, so
         * concurrent checks cannot multiply the retry chain.
         */
        fun unlockRetryWorkSpec(
            origin: ParticipantNotificationWorkOrigin,
            generation: Long,
        ): ParticipantNotificationWorkSpec =
            ParticipantNotificationWorkSpec(
                uniqueName = unlockRetryWorkName(generation),
                policy = if (origin == ParticipantNotificationWorkOrigin.UNLOCK_RETRY) {
                    ExistingWorkPolicy.APPEND_OR_REPLACE
                } else {
                    ExistingWorkPolicy.KEEP
                },
                requestOrigin = ParticipantNotificationWorkOrigin.UNLOCK_RETRY,
                generation = generation,
            )

        fun ownsCurrentGeneration(
            workerGeneration: Long,
            currentGeneration: Long,
        ): Boolean = workerGeneration == currentGeneration

        const val MAX_CLOCK_REBASE_EVENT_ID_LENGTH = 64
    }
}

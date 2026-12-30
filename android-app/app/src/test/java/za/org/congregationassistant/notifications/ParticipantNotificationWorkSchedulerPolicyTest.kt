package za.org.congregationassistant.notifications

import android.content.Intent
import androidx.work.ExistingWorkPolicy
import kotlinx.coroutines.runBlocking
import org.junit.Assert.assertEquals
import org.junit.Assert.assertFalse
import org.junit.Assert.assertNull
import org.junit.Assert.assertTrue
import org.junit.Test

class ParticipantNotificationWorkSchedulerPolicyTest {
    @Test
    fun `only wall clock changes trigger reminder rebasing`() {
        assertTrue(
            isParticipantNotificationClockChange(Intent.ACTION_TIMEZONE_CHANGED),
        )
        assertTrue(
            isParticipantNotificationClockChange(Intent.ACTION_TIME_CHANGED),
        )
        // ACTION_DATE_CHANGED fires at every ordinary midnight. Rebasing there
        // would create needless daily stale work without correcting a clock
        // change that TIME_SET does not already report.
        assertFalse(
            isParticipantNotificationClockChange(Intent.ACTION_DATE_CHANGED),
        )
        assertFalse(isParticipantNotificationClockChange(null))
        assertFalse(isParticipantNotificationClockChange("example.untrusted.CLOCK_CHANGE"))
    }

    @Test
    fun `clock rebase creates fresh chain and immediate work without cancelling old work`() {
        val clockGeneration = requireNotNull(
            nextClockRebaseWorkGeneration(NEW_GENERATION),
        )
        val concurrentSettingsGeneration = requireNotNull(
            nextSettingsWorkGeneration(NEW_GENERATION),
        )
        val secondSettingsGeneration = requireNotNull(
            nextSettingsWorkGeneration(concurrentSettingsGeneration),
        )
        val oldChain = ParticipantNotificationWorkScheduler.successorWorkSpec(
            ParticipantNotificationWorkOrigin.CHAIN,
            NEW_GENERATION,
        )
        val rebase =
            ParticipantNotificationWorkScheduler.clockRebaseWorkSpecs(clockGeneration)
        val newChain = rebase.chain
        val immediate = rebase.immediate
        val concurrentSettingsChain =
            ParticipantNotificationWorkScheduler.successorWorkSpec(
                ParticipantNotificationWorkOrigin.CHAIN,
                concurrentSettingsGeneration,
            )

        assertFalse(oldChain.uniqueName == newChain.uniqueName)
        assertFalse(newChain.uniqueName == immediate.uniqueName)
        assertFalse(newChain.uniqueName == concurrentSettingsChain.uniqueName)
        assertEquals(1L, clockGeneration % 2L)
        assertEquals(0L, concurrentSettingsGeneration % 2L)
        assertEquals(0L, secondSettingsGeneration % 2L)
        assertTrue(secondSettingsGeneration > concurrentSettingsGeneration)
        assertFalse(
            ParticipantNotificationWorkScheduler.ownsCurrentGeneration(
                workerGeneration = clockGeneration,
                currentGeneration = secondSettingsGeneration,
            ),
        )
        assertTrue(
            ParticipantNotificationWorkScheduler.ownsCurrentGeneration(
                workerGeneration = secondSettingsGeneration,
                currentGeneration = secondSettingsGeneration,
            ),
        )
        assertEquals(ExistingWorkPolicy.REPLACE, newChain.policy)
        assertEquals(ExistingWorkPolicy.REPLACE, immediate.policy)
        assertTrue(
            ParticipantNotificationWorkScheduler.CLOCK_REBASE_IMMEDIATE_DELAY_MILLIS >
                ParticipantNotificationClockChangeReceiver
                    .RECEIVER_COMPLETION_TIMEOUT_MILLIS,
        )
    }

    @Test
    fun `interrupted clock rebase retries cannot multiply the candidate chain`() {
        val clockGeneration = requireNotNull(
            nextClockRebaseWorkGeneration(NEW_GENERATION),
        )
        val queue = FakeUniqueWorkQueue()

        repeat(10) {
            val retry =
                ParticipantNotificationWorkScheduler.clockRebaseWorkSpecs(
                    clockGeneration,
                )
            queue.enqueue(retry.chain)
            queue.enqueue(retry.immediate)
        }

        assertEquals(
            1,
            queue.unfinishedCount(
                ParticipantNotificationWorkScheduler.chainWorkName(clockGeneration),
            ),
        )
        assertEquals(
            1,
            queue.unfinishedCount(
                ParticipantNotificationWorkScheduler.immediateWorkName(clockGeneration),
            ),
        )
    }

    @Test
    fun `clock broadcasts coalesce into one tagged durable coordinator`() {
        val first = ParticipantNotificationWorkScheduler.clockRebaseCoordinatorSpec(
            "clock-event-a",
        )
        val replacement = ParticipantNotificationWorkScheduler.clockRebaseCoordinatorSpec(
            "clock-event-b",
        )

        assertEquals(first.uniqueName, replacement.uniqueName)
        assertEquals(
            ParticipantNotificationWorkScheduler.CLOCK_REBASE_COORDINATOR_WORK_NAME,
            first.uniqueName,
        )
        assertEquals(ExistingWorkPolicy.REPLACE, first.policy)
        assertEquals(ExistingWorkPolicy.REPLACE, replacement.policy)
        assertEquals(ParticipantNotificationWorkScheduler.WORK_TAG, first.tag)
        assertEquals(ParticipantNotificationWorkScheduler.WORK_TAG, replacement.tag)
        assertFalse(first.eventId == replacement.eventId)
    }

    @Test
    fun `generation exhaustion fails closed instead of reusing an old work name`() {
        assertEquals(
            Long.MAX_VALUE,
            nextClockRebaseWorkGeneration(Long.MAX_VALUE - 1L),
        )
        assertNull(nextSettingsWorkGeneration(Long.MAX_VALUE - 1L))
        assertNull(nextClockRebaseWorkGeneration(Long.MAX_VALUE))
        assertNull(nextSettingsWorkGeneration(Long.MAX_VALUE))
    }

    @Test
    fun `immediate request has its own name and origin and coalesces`() {
        val spec = ParticipantNotificationWorkScheduler.immediateWorkSpec(NEW_GENERATION)

        assertEquals(
            ParticipantNotificationWorkScheduler.immediateWorkName(NEW_GENERATION),
            spec.uniqueName,
        )
        assertEquals(ExistingWorkPolicy.KEEP, spec.policy)
        assertEquals(ParticipantNotificationWorkOrigin.IMMEDIATE, spec.requestOrigin)
        assertEquals(NEW_GENERATION, spec.generation)
    }

    @Test
    fun `recurring work appends exactly its own chain successor`() {
        val spec = ParticipantNotificationWorkScheduler.successorWorkSpec(
            ParticipantNotificationWorkOrigin.CHAIN,
            NEW_GENERATION,
        )

        assertEquals(
            ParticipantNotificationWorkScheduler.chainWorkName(NEW_GENERATION),
            spec.uniqueName,
        )
        assertEquals(
            ExistingWorkPolicy.APPEND_OR_REPLACE,
            spec.policy,
        )
        assertEquals(ParticipantNotificationWorkOrigin.CHAIN, spec.requestOrigin)
        assertEquals(NEW_GENERATION, spec.generation)
    }

    @Test
    fun `immediate completion only ensures that one recurring chain exists`() {
        val spec = ParticipantNotificationWorkScheduler.successorWorkSpec(
            ParticipantNotificationWorkOrigin.IMMEDIATE,
            NEW_GENERATION,
        )

        assertEquals(
            ParticipantNotificationWorkScheduler.chainWorkName(NEW_GENERATION),
            spec.uniqueName,
        )
        assertEquals(
            ExistingWorkPolicy.KEEP,
            spec.policy,
        )
        assertEquals(ParticipantNotificationWorkOrigin.CHAIN, spec.requestOrigin)
        assertEquals(NEW_GENERATION, spec.generation)
    }

    @Test
    fun `verified boundary uses an independent chain that activation cannot swallow`() {
        val now = java.time.ZonedDateTime.parse(
            "2026-10-31T07:00:00-07:00[America/Los_Angeles]",
        )
        val boundary = java.time.ZonedDateTime.parse(
            "2026-11-01T00:00:00+09:00[Asia/Tokyo]",
        )
        val activationRequests = participantNotificationSuccessorRequests(
            now = now,
            settings = ParticipantNotificationSettings(dailyEnabled = true),
            origin = ParticipantNotificationWorkOrigin.IMMEDIATE,
            generation = NEW_GENERATION,
            nextSiteBoundary = null,
        )
        val learnedRequests = participantNotificationSuccessorRequests(
            now = now,
            settings = ParticipantNotificationSettings(dailyEnabled = true),
            origin = ParticipantNotificationWorkOrigin.IMMEDIATE,
            generation = NEW_GENERATION,
            nextSiteBoundary = boundary,
        )
        assertEquals(1, activationRequests.size)
        assertEquals(2, learnedRequests.size)
        val durableOrder = durableSuccessorEnqueueOrder(
            participantNotificationSuccessorRequests(
                now = now,
                settings = ParticipantNotificationSettings(dailyEnabled = true),
                origin = ParticipantNotificationWorkOrigin.CHAIN,
                generation = NEW_GENERATION,
                nextSiteBoundary = boundary,
            ),
        )
        assertEquals(ExistingWorkPolicy.KEEP, durableOrder.first().spec.policy)
        assertEquals(
            ExistingWorkPolicy.APPEND_OR_REPLACE,
            durableOrder.last().spec.policy,
        )
        val queue = FakeUniqueWorkQueue()
        val activation = activationRequests.single().spec
        val learnedBoundary = learnedRequests.single {
            it.spec.requestOrigin == ParticipantNotificationWorkOrigin.BOUNDARY
        }.spec

        queue.enqueue(activation)
        queue.enqueue(learnedBoundary)
        repeat(10) { queue.enqueue(learnedBoundary) }

        assertFalse(activation.uniqueName == learnedBoundary.uniqueName)
        assertEquals(ExistingWorkPolicy.KEEP, learnedBoundary.policy)
        assertEquals(
            ParticipantNotificationWorkOrigin.BOUNDARY,
            learnedBoundary.requestOrigin,
        )
        assertEquals(1, queue.unfinishedCount(activation.uniqueName))
        assertEquals(1, queue.unfinishedCount(learnedBoundary.uniqueName))

        val boundarySuccessor =
            ParticipantNotificationWorkScheduler.boundarySuccessorWorkSpec(
                ParticipantNotificationWorkOrigin.BOUNDARY,
                NEW_GENERATION,
            )
        assertEquals(learnedBoundary.uniqueName, boundarySuccessor.uniqueName)
        assertEquals(ExistingWorkPolicy.APPEND_OR_REPLACE, boundarySuccessor.policy)
        queue.enqueue(boundarySuccessor)
        assertEquals(2, queue.unfinishedCount(learnedBoundary.uniqueName))
    }

    @Test
    fun `a boundary check cannot be made to repeat every few minutes`() {
        val now = java.time.ZonedDateTime.parse("2026-10-31T23:59:00+09:00[Asia/Tokyo]")
        val oneMinuteAway = java.time.ZonedDateTime.parse("2026-11-01T00:00:00+09:00[Asia/Tokyo]")
        fun boundaryDelay(
            origin: ParticipantNotificationWorkOrigin,
            boundary: java.time.ZonedDateTime,
        ) = participantNotificationSuccessorRequests(
            now = now,
            settings = ParticipantNotificationSettings(dailyEnabled = true),
            origin = origin,
            generation = NEW_GENERATION,
            nextSiteBoundary = boundary,
        ).single { it.spec.requestOrigin == ParticipantNotificationWorkOrigin.BOUNDARY }.delay
        val floor = java.time.Duration.ofMinutes(ParticipantNotificationWorkScheduler.MIN_BOUNDARY_REPEAT_MINUTES)
        val soon = java.time.Duration.ofMinutes(1 + ParticipantNotificationWorkScheduler.SITE_BOUNDARY_GRACE_MINUTES)

        // Only a boundary check appends another one behind itself, so only it is slowed.
        assertEquals(floor, boundaryDelay(ParticipantNotificationWorkOrigin.BOUNDARY, oneMinuteAway))
        assertEquals(floor, boundaryDelay(ParticipantNotificationWorkOrigin.BOUNDARY, oneMinuteAway.minusDays(3)))
        // The first check of an evening may still be followed by the midnight one minutes later.
        for (origin in ParticipantNotificationWorkOrigin.entries - ParticipantNotificationWorkOrigin.BOUNDARY) {
            assertEquals(soon, boundaryDelay(origin, oneMinuteAway))
        }
        // An ordinary next midnight, a day on, is left exactly as it was.
        assertEquals(
            java.time.Duration.ofDays(1).plus(soon),
            boundaryDelay(ParticipantNotificationWorkOrigin.BOUNDARY, oneMinuteAway.plusDays(1)),
        )
    }

    @Test
    fun `auxiliary enqueue failure cannot reach append only successor`() = runBlocking {
        val requests = participantNotificationSuccessorRequests(
            now = java.time.ZonedDateTime.parse(
                "2026-10-31T07:00:00-07:00[America/Los_Angeles]",
            ),
            settings = ParticipantNotificationSettings(dailyEnabled = true),
            origin = ParticipantNotificationWorkOrigin.CHAIN,
            generation = NEW_GENERATION,
            nextSiteBoundary = java.time.ZonedDateTime.parse(
                "2026-11-01T00:00:00+09:00[Asia/Tokyo]",
            ),
        )
        val attemptedPolicies = mutableListOf<ExistingWorkPolicy>()

        val failure = runCatching {
            persistDurableSuccessorRequests(requests) { request ->
                attemptedPolicies += request.spec.policy
                if (request.spec.policy == ExistingWorkPolicy.KEEP) {
                    error("injected auxiliary enqueue failure")
                }
            }
        }.exceptionOrNull()

        assertEquals(
            "injected auxiliary enqueue failure",
            failure?.message,
        )
        assertEquals(listOf(ExistingWorkPolicy.KEEP), attemptedPolicies)
        assertFalse(attemptedPolicies.contains(ExistingWorkPolicy.APPEND_OR_REPLACE))
    }

    @Test
    fun `repeated immediate checks do not amplify the recurring chain`() {
        val queue = FakeUniqueWorkQueue()
        queue.enqueue(
            ParticipantNotificationWorkScheduler.successorWorkSpec(
                ParticipantNotificationWorkOrigin.IMMEDIATE,
                NEW_GENERATION,
            ),
        )

        repeat(10) {
            val immediate =
                ParticipantNotificationWorkScheduler.immediateWorkSpec(NEW_GENERATION)
            queue.enqueue(immediate)
            queue.complete(immediate.uniqueName)
            queue.enqueue(
                ParticipantNotificationWorkScheduler.successorWorkSpec(
                    ParticipantNotificationWorkOrigin.IMMEDIATE,
                    NEW_GENERATION,
                ),
            )
        }

        assertEquals(
            1,
            queue.unfinishedCount(
                ParticipantNotificationWorkScheduler.chainWorkName(NEW_GENERATION),
            ),
        )
    }

    @Test
    fun `activation generation is independent of stale delayed chain`() {
        val queue = FakeUniqueWorkQueue()
        val oldChainName =
            ParticipantNotificationWorkScheduler.chainWorkName(OLD_GENERATION)
        val newChainName =
            ParticipantNotificationWorkScheduler.chainWorkName(NEW_GENERATION)
        queue.enqueue(
            ParticipantNotificationWorkScheduler.successorWorkSpec(
                ParticipantNotificationWorkOrigin.IMMEDIATE,
                OLD_GENERATION,
            ),
        )

        // The new generation starts its own delayed chain immediately instead
        // of becoming a BLOCKED prerequisite child whose initial delay would
        // begin only after the stale chain wakes.
        queue.enqueue(
            ParticipantNotificationWorkScheduler.successorWorkSpec(
                ParticipantNotificationWorkOrigin.CHAIN,
                NEW_GENERATION,
            ),
        )
        queue.enqueue(
            ParticipantNotificationWorkScheduler.immediateWorkSpec(NEW_GENERATION),
        )
        queue.complete(
            ParticipantNotificationWorkScheduler.immediateWorkName(NEW_GENERATION),
        )
        // The immediate run's KEEP successor coalesces with the activation
        // successor in the new generation only.
        queue.enqueue(
            ParticipantNotificationWorkScheduler.successorWorkSpec(
                ParticipantNotificationWorkOrigin.IMMEDIATE,
                NEW_GENERATION,
            ),
        )
        assertFalse(
            ParticipantNotificationWorkScheduler.ownsCurrentGeneration(
                workerGeneration = OLD_GENERATION,
                currentGeneration = NEW_GENERATION,
            ),
        )
        assertTrue(
            ParticipantNotificationWorkScheduler.ownsCurrentGeneration(
                workerGeneration = NEW_GENERATION,
                currentGeneration = NEW_GENERATION,
            ),
        )
        assertEquals(1, queue.unfinishedCount(oldChainName))
        assertEquals(1, queue.unfinishedCount(newChainName))
        queue.completeOne(oldChainName)

        assertEquals(1, queue.unfinishedCount(newChainName))
    }

    @Test
    fun `stale immediate work cannot swallow a fresh activation`() {
        val old = ParticipantNotificationWorkScheduler.immediateWorkSpec(OLD_GENERATION)
        val current = ParticipantNotificationWorkScheduler.immediateWorkSpec(NEW_GENERATION)

        assertFalse(old.uniqueName == current.uniqueName)
        assertEquals(ExistingWorkPolicy.KEEP, old.policy)
        assertEquals(ExistingWorkPolicy.KEEP, current.policy)
    }

    @Test
    fun `settings generation gives a partial opt out its own immediate request`() {
        val finishing = ParticipantNotificationWorkScheduler.immediateWorkSpec(OLD_GENERATION)
        val replacement = ParticipantNotificationWorkScheduler.immediateWorkSpec(NEW_GENERATION)
        val queue = FakeUniqueWorkQueue()

        queue.enqueue(finishing)
        queue.enqueue(replacement)

        assertFalse(finishing.uniqueName == replacement.uniqueName)
        assertEquals(1, queue.unfinishedCount(finishing.uniqueName))
        assertEquals(1, queue.unfinishedCount(replacement.uniqueName))
    }

    @Test
    fun `all generations retain one cancellation tag`() {
        assertEquals(
            "participant-assignment-reminder",
            ParticipantNotificationWorkScheduler.WORK_TAG,
        )
    }

    @Test
    fun `local cleanup survives reminder cancellation and coalesces safely`() {
        val fallbackDebt = ParticipantNotificationCleanupDebt(
            notificationId = ParticipantNotificationPublisher.DAILY_NOTIFICATION_ID,
            token = "failed-store-commit",
            cancelIfStateMissing = true,
        )
        val weeklyFallback = ParticipantNotificationCleanupDebt(
            notificationId = ParticipantNotificationPublisher.WEEKLY_NOTIFICATION_ID,
            token = "second-failed-store-commit",
            cancelIfStateMissing = true,
        )
        val cleanups =
            ParticipantNotificationCleanupScheduler.cleanupWorkSpecs(
                setOf(fallbackDebt, weeklyFallback),
            )
        val cleanup = cleanups.first {
            it.fallbackDebt.notificationId ==
                ParticipantNotificationPublisher.DAILY_NOTIFICATION_ID
        }

        assertEquals(
            ParticipantNotificationCleanupScheduler.cleanupWorkName(
                ParticipantNotificationPublisher.DAILY_NOTIFICATION_ID,
            ),
            cleanup.uniqueName,
        )
        assertEquals(ExistingWorkPolicy.REPLACE, cleanup.policy)
        assertEquals(
            ParticipantNotificationCleanupScheduler.WORK_TAG,
            cleanup.tag,
        )
        assertFalse(
            cleanup.tag == ParticipantNotificationWorkScheduler.WORK_TAG,
        )
        assertEquals(fallbackDebt, cleanup.fallbackDebt)
        assertEquals(2, cleanups.size)
        assertFalse(cleanups[0].uniqueName == cleanups[1].uniqueName)
        assertTrue(cleanups.all { it.policy == ExistingWorkPolicy.REPLACE })
        assertEquals(
            setOf(fallbackDebt),
            ParticipantNotificationCleanupScheduler.decodeCleanupDebts(
                arrayOf(
                    ParticipantNotificationCleanupScheduler.encodeCleanupDebt(
                        cleanup.fallbackDebt,
                    ),
                ),
            ),
        )
        assertEquals(
            ALL_PARTICIPANT_NOTIFICATION_IDS,
            ParticipantNotificationCleanupScheduler.decodeCleanupDebts(
                arrayOf("malformed"),
            ).mapTo(mutableSetOf()) { it.notificationId },
        )
    }

    @Test
    fun `blocked generation retains one bounded permission probe chain`() {
        val queue = FakeUniqueWorkQueue()
        val coordinatorProbe = ParticipantNotificationWorkScheduler.successorWorkSpec(
            ParticipantNotificationWorkOrigin.IMMEDIATE,
            NEW_GENERATION,
        )
        val blockedWorkerSuccessor = ParticipantNotificationWorkScheduler.successorWorkSpec(
            ParticipantNotificationWorkOrigin.CHAIN,
            NEW_GENERATION,
        )

        repeat(4) {
            queue.enqueue(coordinatorProbe)
        }
        assertEquals(1, queue.unfinishedCount(coordinatorProbe.uniqueName))

        queue.enqueue(blockedWorkerSuccessor)
        assertEquals(2, queue.unfinishedCount(coordinatorProbe.uniqueName))
        queue.completeOne(coordinatorProbe.uniqueName)
        assertEquals(1, queue.unfinishedCount(coordinatorProbe.uniqueName))
    }

    @Test
    fun `locked checks share one generation scoped unlock retry chain`() {
        val fromChain = ParticipantNotificationWorkScheduler.unlockRetryWorkSpec(
            ParticipantNotificationWorkOrigin.CHAIN,
            NEW_GENERATION,
        )
        val fromRetry = ParticipantNotificationWorkScheduler.unlockRetryWorkSpec(
            ParticipantNotificationWorkOrigin.UNLOCK_RETRY,
            NEW_GENERATION,
        )

        assertEquals(
            ParticipantNotificationWorkScheduler.unlockRetryWorkName(NEW_GENERATION),
            fromChain.uniqueName,
        )
        assertEquals(fromChain.uniqueName, fromRetry.uniqueName)
        assertFalse(
            fromChain.uniqueName ==
                ParticipantNotificationWorkScheduler.unlockRetryWorkName(OLD_GENERATION),
        )
        // Another locked check must not stack a second retry behind a pending
        // one; only the retry itself appends its own successor.
        assertEquals(ExistingWorkPolicy.KEEP, fromChain.policy)
        assertEquals(ExistingWorkPolicy.APPEND_OR_REPLACE, fromRetry.policy)
        assertEquals(ParticipantNotificationWorkOrigin.UNLOCK_RETRY, fromChain.requestOrigin)
        assertEquals(ParticipantNotificationWorkOrigin.UNLOCK_RETRY, fromRetry.requestOrigin)
        assertEquals(NEW_GENERATION, fromRetry.generation)

        val queue = FakeUniqueWorkQueue()
        queue.enqueue(fromChain)
        queue.enqueue(
            ParticipantNotificationWorkScheduler.unlockRetryWorkSpec(
                ParticipantNotificationWorkOrigin.BOUNDARY,
                NEW_GENERATION,
            ),
        )
        assertEquals(1, queue.unfinishedCount(fromChain.uniqueName))
    }

    @Test
    fun `an unlocked retry only ensures that one recurring chain exists`() {
        val chain = ParticipantNotificationWorkScheduler.successorWorkSpec(
            ParticipantNotificationWorkOrigin.UNLOCK_RETRY,
            NEW_GENERATION,
        )
        val boundary = ParticipantNotificationWorkScheduler.boundarySuccessorWorkSpec(
            ParticipantNotificationWorkOrigin.UNLOCK_RETRY,
            NEW_GENERATION,
        )

        assertEquals(ExistingWorkPolicy.KEEP, chain.policy)
        assertEquals(ParticipantNotificationWorkOrigin.CHAIN, chain.requestOrigin)
        assertEquals(ExistingWorkPolicy.KEEP, boundary.policy)
        assertEquals(
            ParticipantNotificationWorkOrigin.UNLOCK_RETRY,
            ParticipantNotificationWorkOrigin.fromStoredValue("unlock-retry"),
        )
    }

    @Test
    fun `workers queued before origin metadata existed remain recurring workers`() {
        assertEquals(
            ParticipantNotificationWorkOrigin.CHAIN,
            ParticipantNotificationWorkOrigin.fromStoredValue(null),
        )
        assertEquals(
            ParticipantNotificationWorkOrigin.CHAIN,
            ParticipantNotificationWorkOrigin.fromStoredValue("unexpected"),
        )
        assertEquals(
            ParticipantNotificationWorkOrigin.BOUNDARY,
            ParticipantNotificationWorkOrigin.fromStoredValue("boundary"),
        )
    }

    private class FakeUniqueWorkQueue {
        private val unfinishedByName = mutableMapOf<String, Int>()

        fun enqueue(spec: ParticipantNotificationWorkSpec) {
            when (spec.policy) {
                ExistingWorkPolicy.KEEP ->
                    unfinishedByName.putIfAbsent(spec.uniqueName, 1)
                ExistingWorkPolicy.APPEND,
                ExistingWorkPolicy.APPEND_OR_REPLACE ->
                    unfinishedByName[spec.uniqueName] =
                        unfinishedByName.getOrDefault(spec.uniqueName, 0) + 1
                ExistingWorkPolicy.REPLACE ->
                    unfinishedByName[spec.uniqueName] = 1
            }
        }

        fun complete(uniqueName: String) {
            unfinishedByName.remove(uniqueName)
        }

        fun completeOne(uniqueName: String) {
            val remaining = unfinishedByName.getOrDefault(uniqueName, 0) - 1
            if (remaining > 0) {
                unfinishedByName[uniqueName] = remaining
            } else {
                unfinishedByName.remove(uniqueName)
            }
        }

        fun unfinishedCount(uniqueName: String): Int =
            unfinishedByName.getOrDefault(uniqueName, 0)
    }

    private companion object {
        const val OLD_GENERATION = 7L
        const val NEW_GENERATION = 8L
    }
}

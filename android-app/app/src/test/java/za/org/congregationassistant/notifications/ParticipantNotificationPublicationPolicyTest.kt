package za.org.congregationassistant.notifications

import android.app.NotificationManager
import org.junit.Assert.assertEquals
import org.junit.Assert.assertFalse
import org.junit.Assert.assertNull
import org.junit.Assert.assertTrue
import org.junit.Test

class ParticipantNotificationPublicationPolicyTest {
    @Test
    fun `channel migration preserves fresh enabled and disabled states`() {
        assertTrue(
            ParticipantNotificationPublisher.channelAllowsPosting(
                activeImportance = null,
                legacyImportance = null,
            ),
        )
        assertTrue(
            ParticipantNotificationPublisher.channelAllowsPosting(
                activeImportance = null,
                legacyImportance = NotificationManager.IMPORTANCE_LOW,
            ),
        )
        assertFalse(
            ParticipantNotificationPublisher.channelAllowsPosting(
                activeImportance = null,
                legacyImportance = NotificationManager.IMPORTANCE_NONE,
            ),
        )
        assertFalse(
            ParticipantNotificationPublisher.channelAllowsPosting(
                activeImportance = NotificationManager.IMPORTANCE_NONE,
                legacyImportance = NotificationManager.IMPORTANCE_DEFAULT,
            ),
        )
    }

    @Test
    fun `daily and weekly standalone alerts stay independently live`() {
        assertNull(
            ParticipantNotificationPublisher.redundantNotificationId(
                deliverDaily = true,
                deliverWeekly = false,
            ),
        )
        assertNull(
            ParticipantNotificationPublisher.redundantNotificationId(
                deliverDaily = false,
                deliverWeekly = true,
            ),
        )
    }

    @Test
    fun `daily and weekly delivery uses independent expiry slots with one alert`() {
        val dailyTimeout = 11L * 60L * 60L * 1_000L
        val weeklyTimeout = 4L * 24L * 60L * 60L * 1_000L

        val publications = ParticipantNotificationPublisher.publicationSpecs(
            plan = ReminderDeliveryPlan(
                dailyCount = 1,
                weeklyCount = 3,
                dailyTimeoutMillis = dailyTimeout,
                weeklyTimeoutMillis = weeklyTimeout,
                deliverDaily = true,
                deliverWeekly = true,
            ),
            audibleKind = ParticipantReminderKind.ON_DAY,
        )

        assertEquals(2, publications.size)
        assertEquals(
            NotificationPublicationSpec(
                kind = ParticipantReminderKind.WEEKLY_OVERVIEW,
                notificationId = ParticipantNotificationPublisher.WEEKLY_NOTIFICATION_ID,
                timeoutMillis = weeklyTimeout,
                silent = true,
            ),
            publications[0],
        )
        assertEquals(
            NotificationPublicationSpec(
                kind = ParticipantReminderKind.ON_DAY,
                notificationId = ParticipantNotificationPublisher.DAILY_NOTIFICATION_ID,
                timeoutMillis = dailyTimeout,
                silent = false,
            ),
            publications[1],
        )
        assertNull(
            ParticipantNotificationPublisher.redundantNotificationId(
                deliverDaily = true,
                deliverWeekly = true,
            ),
        )
    }

    @Test
    fun `standalone weekly replacement removes an earlier combined alert`() {
        assertEquals(
            ParticipantNotificationPublisher.DAILY_NOTIFICATION_ID,
            ParticipantNotificationPublisher.redundantNotificationId(
                deliverDaily = false,
                deliverWeekly = true,
                previousDeliveryWasCombined = true,
            ),
        )
    }

    @Test
    fun `standalone daily replacement removes the earlier weekly slot`() {
        assertEquals(
            ParticipantNotificationPublisher.WEEKLY_NOTIFICATION_ID,
            ParticipantNotificationPublisher.redundantNotificationId(
                deliverDaily = true,
                deliverWeekly = false,
                previousDeliveryWasCombined = true,
            ),
        )
    }

    @Test
    fun `silent dual replacement cannot alert from either slot`() {
        val publications = ParticipantNotificationPublisher.publicationSpecs(
            plan = ReminderDeliveryPlan(
                dailyCount = 1,
                weeklyCount = 2,
                deliverDaily = true,
                deliverWeekly = true,
            ),
            audibleKind = null,
        )

        assertTrue(publications.all(NotificationPublicationSpec::silent))
    }

    @Test
    fun `weekly only change alerts weekly while silently retaining daily`() {
        val publications = ParticipantNotificationPublisher.publicationSpecs(
            plan = ReminderDeliveryPlan(
                dailyCount = 1,
                weeklyCount = 3,
                deliverDaily = true,
                deliverWeekly = true,
            ),
            audibleKind = ParticipantReminderKind.WEEKLY_OVERVIEW,
        )

        assertTrue(publications[0].silent)
        assertEquals(ParticipantReminderKind.ON_DAY, publications[0].kind)
        assertFalse(publications[1].silent)
        assertEquals(ParticipantReminderKind.WEEKLY_OVERVIEW, publications[1].kind)
    }

    @Test
    fun `dual replacement after an earlier dual delivery keeps both fresh slots`() {
        val publications = ParticipantNotificationPublisher.publicationSpecs(
            plan = ReminderDeliveryPlan(
                dailyCount = 1,
                weeklyCount = 2,
                deliverDaily = true,
                deliverWeekly = true,
            ),
            audibleKind = ParticipantReminderKind.ON_DAY,
        )
        val events = mutableListOf<String>()

        val published = ParticipantNotificationPublisher.publishReplacementSafely(
            redundantId = ParticipantNotificationPublisher.redundantNotificationId(
                deliverDaily = true,
                deliverWeekly = true,
                previousDeliveryWasCombined = true,
            ),
            postReplacement = {
                publications.forEach { publication ->
                    events += "post-${publication.notificationId}"
                }
            },
            cancelRedundant = { id ->
                events += "cancel-$id"
                true
            },
        )

        assertTrue(published.replacementPosted)
        assertNull(published.pendingCleanupId)
        assertEquals(
            listOf(
                "post-${ParticipantNotificationPublisher.WEEKLY_NOTIFICATION_ID}",
                "post-${ParticipantNotificationPublisher.DAILY_NOTIFICATION_ID}",
            ),
            events,
        )
    }

    @Test
    fun `disabling one half preserves an existing combined alert`() {
        assertEquals(
            setOf(
                ParticipantNotificationPublisher.SEVEN_DAYS_BEFORE_NOTIFICATION_ID,
                ParticipantNotificationPublisher.ONE_DAY_BEFORE_NOTIFICATION_ID,
            ),
            ParticipantNotificationPublisher.disabledReminderNotificationIds(
                settings = ParticipantNotificationSettings(weeklyEnabled = true),
                previousDeliveryWasCombined = true,
            ),
        )
        assertEquals(
            setOf(
                ParticipantNotificationPublisher.SEVEN_DAYS_BEFORE_NOTIFICATION_ID,
                ParticipantNotificationPublisher.ONE_DAY_BEFORE_NOTIFICATION_ID,
            ),
            ParticipantNotificationPublisher.disabledReminderNotificationIds(
                settings = ParticipantNotificationSettings(dailyEnabled = true),
                previousDeliveryWasCombined = true,
            ),
        )
    }

    @Test
    fun `standalone reminders cancel independently when disabled`() {
        assertEquals(
            setOf(
                ParticipantNotificationPublisher.SEVEN_DAYS_BEFORE_NOTIFICATION_ID,
                ParticipantNotificationPublisher.ONE_DAY_BEFORE_NOTIFICATION_ID,
                ParticipantNotificationPublisher.DAILY_NOTIFICATION_ID,
            ),
            ParticipantNotificationPublisher.disabledReminderNotificationIds(
                settings = ParticipantNotificationSettings(weeklyEnabled = true),
                previousDeliveryWasCombined = false,
            ),
        )
        assertEquals(
            setOf(
                ParticipantNotificationPublisher.SEVEN_DAYS_BEFORE_NOTIFICATION_ID,
                ParticipantNotificationPublisher.ONE_DAY_BEFORE_NOTIFICATION_ID,
                ParticipantNotificationPublisher.WEEKLY_NOTIFICATION_ID,
            ),
            ParticipantNotificationPublisher.disabledReminderNotificationIds(
                settings = ParticipantNotificationSettings(dailyEnabled = true),
                previousDeliveryWasCombined = false,
            ),
        )
    }

    @Test
    fun `combined state waits for a safe surviving replacement before cancellation`() {
        assertEquals(
            setOf(
                ParticipantNotificationPublisher.SEVEN_DAYS_BEFORE_NOTIFICATION_ID,
                ParticipantNotificationPublisher.ONE_DAY_BEFORE_NOTIFICATION_ID,
            ),
            ParticipantNotificationPublisher.emptyReminderNotificationIds(
                settings = ParticipantNotificationSettings(
                    dailyEnabled = true,
                    weeklyEnabled = true,
                ),
                plan = ReminderDeliveryPlan(
                    dailyCount = 0,
                    weeklyCount = 2,
                ),
                previousDeliveryWasCombined = true,
            ),
        )
        assertEquals(
            ALL_PARTICIPANT_NOTIFICATION_IDS,
            ParticipantNotificationPublisher.emptyReminderNotificationIds(
                settings = ParticipantNotificationSettings(
                    dailyEnabled = true,
                    weeklyEnabled = true,
                ),
                plan = ReminderDeliveryPlan(),
                previousDeliveryWasCombined = true,
            ),
        )
        assertEquals(
            ALL_PARTICIPANT_NOTIFICATION_IDS,
            ParticipantNotificationPublisher.emptyReminderNotificationIds(
                settings = ParticipantNotificationSettings(dailyEnabled = true),
                plan = ReminderDeliveryPlan(weeklyCount = 3),
                previousDeliveryWasCombined = true,
            ),
        )
    }

    @Test
    fun `unknown exact content preserves enabled lead notification slots`() {
        val settings = ParticipantNotificationSettings(
            sevenDaysBeforeEnabled = true,
            oneDayBeforeEnabled = true,
        )

        assertEquals(
            setOf(
                ParticipantNotificationPublisher.DAILY_NOTIFICATION_ID,
                ParticipantNotificationPublisher.WEEKLY_NOTIFICATION_ID,
            ),
            ParticipantNotificationPublisher.emptyReminderNotificationIds(
                settings = settings,
                plan = ReminderDeliveryPlan(
                    exactLeadContentKnown = false,
                    reconcileSevenDaysBefore = false,
                    reconcileOneDayBefore = false,
                ),
                previousDeliveryWasCombined = false,
            ),
        )
        assertEquals(
            ALL_PARTICIPANT_NOTIFICATION_IDS,
            ParticipantNotificationPublisher.emptyReminderNotificationIds(
                settings = settings,
                plan = ReminderDeliveryPlan(
                    exactLeadContentKnown = true,
                    reconcileSevenDaysBefore = true,
                    reconcileOneDayBefore = true,
                ),
                previousDeliveryWasCombined = false,
            ),
        )
    }

    @Test
    fun `four due reminders publish independent ids with exactly one audible slot`() {
        val publications = ParticipantNotificationPublisher.publicationSpecs(
            plan = ReminderDeliveryPlan(
                sevenDaysBeforeCount = 1,
                oneDayBeforeCount = 2,
                dailyCount = 3,
                weeklyCount = 4,
                sevenDaysBeforeTimeoutMillis = 101L,
                oneDayBeforeTimeoutMillis = 102L,
                dailyTimeoutMillis = 103L,
                weeklyTimeoutMillis = 104L,
                deliverSevenDaysBefore = true,
                deliverOneDayBefore = true,
                deliverDaily = true,
                deliverWeekly = true,
            ),
            audibleKind = ParticipantReminderKind.ONE_DAY_BEFORE,
        )

        assertEquals(4, publications.size)
        assertEquals(1, publications.count { !it.silent })
        assertEquals(
            NotificationPublicationSpec(
                kind = ParticipantReminderKind.ONE_DAY_BEFORE,
                notificationId =
                    ParticipantNotificationPublisher.ONE_DAY_BEFORE_NOTIFICATION_ID,
                timeoutMillis = 102L,
                silent = false,
            ),
            publications.single { !it.silent },
        )
        assertEquals(
            mapOf(
                ParticipantReminderKind.SEVEN_DAYS_BEFORE to 101L,
                ParticipantReminderKind.ONE_DAY_BEFORE to 102L,
                ParticipantReminderKind.ON_DAY to 103L,
                ParticipantReminderKind.WEEKLY_OVERVIEW to 104L,
            ),
            publications.associate { it.kind to it.timeoutMillis },
        )
        assertEquals(
            setOf(
                ParticipantNotificationPublisher.SEVEN_DAYS_BEFORE_NOTIFICATION_ID,
                ParticipantNotificationPublisher.ONE_DAY_BEFORE_NOTIFICATION_ID,
                ParticipantNotificationPublisher.DAILY_NOTIFICATION_ID,
                ParticipantNotificationPublisher.WEEKLY_NOTIFICATION_ID,
            ),
            publications.mapTo(mutableSetOf()) { it.notificationId },
        )
    }

    @Test
    fun `lead only content cancels every unrelated slot including a legacy pair`() {
        assertEquals(
            setOf(
                ParticipantNotificationPublisher.ONE_DAY_BEFORE_NOTIFICATION_ID,
                ParticipantNotificationPublisher.DAILY_NOTIFICATION_ID,
                ParticipantNotificationPublisher.WEEKLY_NOTIFICATION_ID,
            ),
            ParticipantNotificationPublisher.emptyReminderNotificationIds(
                settings = ParticipantNotificationSettings(
                    sevenDaysBeforeEnabled = true,
                    oneDayBeforeEnabled = true,
                    dailyEnabled = true,
                    weeklyEnabled = true,
                ),
                plan = ReminderDeliveryPlan(
                    sevenDaysBeforeCount = 1,
                    oneDayBeforeCount = 0,
                    reconcileSevenDaysBefore = true,
                    reconcileOneDayBefore = true,
                ),
                previousDeliveryWasCombined = true,
            ),
        )
    }

    @Test
    fun `cleanup allow list contains all participant notification ids including summary`() {
        val expected = setOf(
            ParticipantNotificationPublisher.SUMMARY_NOTIFICATION_ID,
            ParticipantNotificationPublisher.SEVEN_DAYS_BEFORE_NOTIFICATION_ID,
            ParticipantNotificationPublisher.ONE_DAY_BEFORE_NOTIFICATION_ID,
            ParticipantNotificationPublisher.DAILY_NOTIFICATION_ID,
            ParticipantNotificationPublisher.WEEKLY_NOTIFICATION_ID,
        )

        assertEquals(expected, ALL_PARTICIPANT_NOTIFICATION_IDS)
        expected.forEach { assertTrue(isParticipantNotificationId(it)) }
        assertFalse(
            isParticipantNotificationId(
                ParticipantNotificationPublisher.SUMMARY_NOTIFICATION_ID - 1,
            ),
        )
        assertFalse(
            isParticipantNotificationId(
                ParticipantNotificationPublisher.ONE_DAY_BEFORE_NOTIFICATION_ID + 1,
            ),
        )
    }

    @Test
    fun `standalone daily replacement posts before cancelling weekly alert`() {
        val events = mutableListOf<String>()

        val published = ParticipantNotificationPublisher.publishReplacementSafely(
            redundantId = ParticipantNotificationPublisher.WEEKLY_NOTIFICATION_ID,
            postReplacement = { events += "post-daily" },
            cancelRedundant = {
                events += "cancel-$it"
                true
            },
        )

        assertTrue(published.replacementPosted)
        assertNull(published.pendingCleanupId)
        assertEquals(
            listOf(
                "post-daily",
                "cancel-${ParticipantNotificationPublisher.WEEKLY_NOTIFICATION_ID}",
            ),
            events,
        )
    }

    @Test
    fun `failed replacement preserves the live weekly alert`() {
        val cancelled = mutableListOf<Int>()

        val published = ParticipantNotificationPublisher.publishReplacementSafely(
            redundantId = ParticipantNotificationPublisher.WEEKLY_NOTIFICATION_ID,
            postReplacement = { throw SecurityException("permission changed") },
            cancelRedundant = { id ->
                cancelled += id
                true
            },
        )

        assertFalse(published.replacementPosted)
        assertNull(published.pendingCleanupId)
        assertTrue(cancelled.isEmpty())
    }

    @Test
    fun `failed redundant cleanup remains durable without losing the replacement`() {
        val redundantId = ParticipantNotificationPublisher.WEEKLY_NOTIFICATION_ID
        var replacementPosts = 0

        val published = ParticipantNotificationPublisher.publishReplacementSafely(
            redundantId = redundantId,
            postReplacement = { replacementPosts += 1 },
            cancelRedundant = { throw SecurityException("system service changed") },
        )

        assertTrue(published.replacementPosted)
        assertEquals(redundantId, published.pendingCleanupId)
        assertEquals(1, replacementPosts)
    }

    @Test
    fun `notification cancellation is bounded and continues across slots`() {
        val attempts = mutableMapOf<Int, Int>()
        val dailyId = ParticipantNotificationPublisher.DAILY_NOTIFICATION_ID
        val weeklyId = ParticipantNotificationPublisher.WEEKLY_NOTIFICATION_ID

        val allCancelled = ParticipantNotificationPublisher.cancelNotificationIdsSafely(
            notificationIds = linkedSetOf(dailyId, weeklyId),
            cancel = { id ->
                attempts[id] = attempts.getOrDefault(id, 0) + 1
                if (id == dailyId || attempts.getValue(id) == 1) {
                    throw SecurityException("transient or permanent failure")
                }
            },
        )

        assertFalse(allCancelled)
        assertEquals(2, attempts.getValue(dailyId))
        assertEquals(2, attempts.getValue(weeklyId))
    }

    @Test
    fun `cleanup worker fallback is scheduled only when synchronous cancel or preference commit fails`() {
        assertFalse(
            ParticipantNotificationPublisher.shouldScheduleCleanupFallback(
                intentStored = true,
                completionStored = true,
                failureStored = true,
                failedDebtsCount = 0,
            ),
        )
        assertTrue(
            ParticipantNotificationPublisher.shouldScheduleCleanupFallback(
                intentStored = false,
                completionStored = true,
                failureStored = true,
                failedDebtsCount = 0,
            ),
        )
        assertTrue(
            ParticipantNotificationPublisher.shouldScheduleCleanupFallback(
                intentStored = true,
                completionStored = false,
                failureStored = true,
                failedDebtsCount = 0,
            ),
        )
        assertTrue(
            ParticipantNotificationPublisher.shouldScheduleCleanupFallback(
                intentStored = true,
                completionStored = true,
                failureStored = false,
                failedDebtsCount = 0,
            ),
        )
        assertTrue(
            ParticipantNotificationPublisher.shouldScheduleCleanupFallback(
                intentStored = true,
                completionStored = true,
                failureStored = true,
                failedDebtsCount = 1,
            ),
        )
    }
}

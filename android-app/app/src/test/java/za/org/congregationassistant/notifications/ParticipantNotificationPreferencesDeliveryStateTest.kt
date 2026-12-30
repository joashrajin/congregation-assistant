package za.org.congregationassistant.notifications

import org.junit.Assert.assertEquals
import org.junit.Assert.assertFalse
import org.junit.Assert.assertNull
import org.junit.Assert.assertTrue
import org.junit.Test
import za.org.congregationassistant.data.SecureSessionStoreCacheTest.InMemorySharedPreferences
import java.time.LocalDate

class ParticipantNotificationPreferencesDeliveryStateTest {
    private val anchorDate = LocalDate.parse("2026-08-03")
    private val nextDay = LocalDate.parse("2026-08-04")
    private val allEnabledSettings = ParticipantNotificationSettings(
        sevenDaysBeforeEnabled = true,
        oneDayBeforeEnabled = true,
        dailyEnabled = true,
        weeklyEnabled = true,
        monthlyReportEnabled = true,
    )

    @Test
    fun blockDeliveryForGenerationClearsDeliveryStateWhilePreservingPendingCleanupAndControlKeys() {
        val raw = InMemorySharedPreferences()
        val preferences = seededPreferences(raw)
        val generationBefore = preferences.workGeneration()

        assertTrue(preferences.blockDeliveryForGeneration(generationBefore))

        assertTrue(preferences.workGeneration() > generationBefore)
        assertTrue(preferences.deliveryBlocked())
        assertEquals(allEnabledSettings, preferences.settings())
        assertEquals(SessionBindingResult.MATCHED, preferences.bindSession("device-a"))
        assertTrue(preferences.reminderDefaultsDue())
        assertEquals("2026-08:08", preferences.reportReminderHandledDayKey())
        assertEquals(
            ParticipantNotificationPublisher.DAILY_NOTIFICATION_ID,
            preferences.pendingNotificationCleanupId(),
        )
        assertDeliveryStateCleared(preferences, raw)
    }

    @Test
    fun clearDeliveryStateClearsDeliveryStateAndPendingCleanupWhilePreservingControlKeys() {
        val raw = InMemorySharedPreferences()
        val preferences = seededPreferences(raw)
        val generationBefore = preferences.workGeneration()

        assertTrue(preferences.clearDeliveryState())

        assertEquals(generationBefore, preferences.workGeneration())
        assertEquals(allEnabledSettings, preferences.settings())
        assertEquals(SessionBindingResult.MATCHED, preferences.bindSession("device-a"))
        assertTrue(preferences.reminderDefaultsDue())
        assertEquals("2026-08:08", preferences.reportReminderHandledDayKey())
        assertNull(preferences.pendingNotificationCleanupId())
        assertFalse(raw.contains("pending_notification_cleanup_id"))
        assertDeliveryStateCleared(preferences, raw)
    }

    @Test
    fun clearEmptyContentAnchorsPreservesLeadEvaluationCursors() {
        val raw = InMemorySharedPreferences()
        val preferences = seededPreferences(raw)

        assertTrue(
            preferences.clearEmptyContentAnchors(
                ReminderDeliveryPlan(
                    sevenDaysBeforeCount = 0,
                    oneDayBeforeCount = 0,
                    dailyCount = 0,
                    weeklyCount = 0,
                    reconcileSevenDaysBefore = true,
                    reconcileOneDayBefore = true,
                ),
            ),
        )

        val anchors = preferences.deliveryAnchors()
        assertNull(anchors.sevenDaysBeforeDate)
        assertNull(anchors.sevenDaysBeforeDigest)
        assertEquals(anchorDate, anchors.sevenDaysBeforeEvaluationStart)
        assertEquals(anchorDate, anchors.sevenDaysBeforeEvaluatedThrough)
        assertEquals(anchorDate, anchors.sevenDaysBeforeEvaluationReferenceDate)
        assertNull(anchors.oneDayBeforeDate)
        assertNull(anchors.oneDayBeforeDigest)
        assertEquals(anchorDate, anchors.oneDayBeforeEvaluationStart)
        assertEquals(anchorDate, anchors.oneDayBeforeEvaluatedThrough)
        assertEquals(anchorDate, anchors.oneDayBeforeEvaluationReferenceDate)
        assertNull(anchors.dailyDate)
        assertNull(anchors.dailyDigest)
        assertNull(anchors.weeklyWeekStart)
        assertNull(anchors.weeklyReferenceDate)
        assertNull(anchors.weeklyDigest)
        assertNull(anchors.weeklyVisibleDigest)
        assertNull(anchors.weeklyCount)
        assertNull(anchors.weeklyProjections)
        assertTrue(preferences.lastDeliveryWasCombined())
        assertEquals(
            ParticipantNotificationPublisher.DAILY_NOTIFICATION_ID,
            preferences.pendingNotificationCleanupId(),
        )
    }

    @Test
    fun updateSettingsClearsOnlyDisabledCategoryState() {
        val raw = InMemorySharedPreferences()
        val preferences = seededPreferences(raw)

        assertTrue(
            preferences.updateSettings(
                allEnabledSettings.copy(sevenDaysBeforeEnabled = false),
            ),
        )
        var anchors = preferences.deliveryAnchors()
        assertNull(anchors.sevenDaysBeforeDate)
        assertNull(anchors.sevenDaysBeforeDigest)
        assertNull(anchors.sevenDaysBeforeEvaluationStart)
        assertNull(anchors.sevenDaysBeforeEvaluatedThrough)
        assertNull(anchors.sevenDaysBeforeEvaluationReferenceDate)
        assertEquals(anchorDate, anchors.oneDayBeforeDate)
        assertEquals(anchorDate, anchors.dailyDate)
        assertEquals(anchorDate, anchors.weeklyWeekStart)
        assertTrue(preferences.lastDeliveryWasCombined())

        assertTrue(
            preferences.updateSettings(
                allEnabledSettings.copy(
                    sevenDaysBeforeEnabled = false,
                    oneDayBeforeEnabled = false,
                    dailyEnabled = false,
                    weeklyEnabled = false,
                ),
            ),
        )
        anchors = preferences.deliveryAnchors()
        assertNull(anchors.oneDayBeforeDate)
        assertNull(anchors.oneDayBeforeDigest)
        assertNull(anchors.oneDayBeforeEvaluationStart)
        assertNull(anchors.oneDayBeforeEvaluatedThrough)
        assertNull(anchors.oneDayBeforeEvaluationReferenceDate)
        assertNull(anchors.dailyDate)
        assertNull(anchors.dailyDigest)
        assertNull(anchors.weeklyWeekStart)
        assertNull(anchors.weeklyReferenceDate)
        assertNull(anchors.weeklyDigest)
        assertNull(anchors.weeklyVisibleDigest)
        assertNull(anchors.weeklyCount)
        assertNull(anchors.weeklyProjections)
        assertFalse(preferences.lastDeliveryWasCombined())
        assertFalse(preferences.standaloneReplacementRequired())
        assertFalse(raw.contains("notification_representation_version"))
        assertEquals("2026-07:08", preferences.lastReportReminderKey())
    }

    @Test
    fun clearVisibleRepresentationStateRemovesOnlyRepresentationKeysAndPendingCleanup() {
        val raw = InMemorySharedPreferences()
        val preferences = seededPreferences(raw)

        assertTrue(preferences.clearVisibleRepresentationState())

        assertFalse(preferences.lastDeliveryWasCombined())
        assertFalse(preferences.standaloneReplacementRequired())
        assertFalse(raw.contains("notification_representation_version"))
        assertNull(preferences.pendingNotificationCleanupId())
        assertEquals(anchorDate, preferences.deliveryAnchors().sevenDaysBeforeDate)
        assertEquals(anchorDate, preferences.deliveryAnchors().oneDayBeforeDate)
        assertEquals(anchorDate, preferences.deliveryAnchors().dailyDate)
        assertEquals(anchorDate, preferences.deliveryAnchors().weeklyWeekStart)
        assertEquals("2026-07:08", preferences.lastReportReminderKey())
    }

    private fun seededPreferences(
        raw: InMemorySharedPreferences,
    ): ParticipantNotificationPreferences {
        val preferences = ParticipantNotificationPreferences(raw)
        assertEquals(SessionBindingResult.BOUND, preferences.bindSession("device-a"))
        assertTrue(preferences.setReminderDefaultsDue(true))
        assertTrue(preferences.updateSettings(allEnabledSettings))
        assertTrue(
            preferences.recordPlanState(
                date = anchorDate,
                weekStart = anchorDate,
                plan = ReminderDeliveryPlan(
                    sevenDaysBeforeCount = 1,
                    oneDayBeforeCount = 2,
                    dailyCount = 3,
                    weeklyCount = 4,
                    sevenDaysBeforeDigest = "a".repeat(64),
                    oneDayBeforeDigest = "b".repeat(64),
                    dailyDigest = "c".repeat(64),
                    weeklyDigest = "d".repeat(64),
                    weeklyVisibleDigest = "e".repeat(64),
                    weeklyProjections = mapOf(
                        nextDay to WeeklyReminderProjection("f".repeat(64), 2),
                    ),
                    sevenDaysBeforeEvaluationStart = anchorDate,
                    sevenDaysBeforeEvaluatedThrough = anchorDate,
                    sevenDaysBeforeEvaluationReferenceDate = anchorDate,
                    oneDayBeforeEvaluationStart = anchorDate,
                    oneDayBeforeEvaluatedThrough = anchorDate,
                    oneDayBeforeEvaluationReferenceDate = anchorDate,
                    deliverSevenDaysBefore = true,
                    deliverOneDayBefore = true,
                    deliverDaily = true,
                    deliverWeekly = true,
                ),
            ),
        )
        assertTrue(preferences.recordReportReminderShown("2026-07:08", "2026-08:08"))
        assertTrue(
            raw.edit()
                .putBoolean("standalone_replacement_required", true)
                .putInt(
                    "pending_notification_cleanup_id",
                    ParticipantNotificationPublisher.DAILY_NOTIFICATION_ID,
                )
                .commit(),
        )
        return preferences
    }

    private fun assertDeliveryStateCleared(
        preferences: ParticipantNotificationPreferences,
        raw: InMemorySharedPreferences,
    ) {
        val anchors = preferences.deliveryAnchors()
        assertNull(anchors.sevenDaysBeforeDate)
        assertNull(anchors.sevenDaysBeforeDigest)
        assertNull(anchors.sevenDaysBeforeEvaluationStart)
        assertNull(anchors.sevenDaysBeforeEvaluatedThrough)
        assertNull(anchors.sevenDaysBeforeEvaluationReferenceDate)
        assertNull(anchors.oneDayBeforeDate)
        assertNull(anchors.oneDayBeforeDigest)
        assertNull(anchors.oneDayBeforeEvaluationStart)
        assertNull(anchors.oneDayBeforeEvaluatedThrough)
        assertNull(anchors.oneDayBeforeEvaluationReferenceDate)
        assertNull(anchors.dailyDate)
        assertNull(anchors.dailyDigest)
        assertNull(anchors.weeklyWeekStart)
        assertNull(anchors.weeklyReferenceDate)
        assertNull(anchors.weeklyDigest)
        assertNull(anchors.weeklyVisibleDigest)
        assertNull(anchors.weeklyCount)
        assertNull(anchors.weeklyProjections)
        assertFalse(preferences.lastDeliveryWasCombined())
        assertFalse(preferences.standaloneReplacementRequired())
        assertFalse(raw.contains("notification_representation_version"))
        assertNull(preferences.lastReportReminderKey())
    }
}

package za.org.congregationassistant.notifications

import android.content.Context
import android.content.SharedPreferences
import androidx.test.core.app.ApplicationProvider
import androidx.test.ext.junit.runners.AndroidJUnit4
import org.junit.After
import org.junit.Assert.assertEquals
import org.junit.Assert.assertFalse
import org.junit.Assert.assertNull
import org.junit.Assert.assertTrue
import org.junit.Before
import org.junit.Test
import org.junit.runner.RunWith
import java.time.LocalDate

@RunWith(AndroidJUnit4::class)
class ParticipantNotificationPreferencesTest {
    private lateinit var context: Context
    private lateinit var preferences: ParticipantNotificationPreferences

    @Before
    fun setUp() {
        context = ApplicationProvider.getApplicationContext()
        rawPreferences().edit().clear().commit()
        ParticipantNotificationCleanupStore(context).clear()
        preferences = ParticipantNotificationPreferences(context)
    }

    @After
    fun tearDown() {
        rawPreferences().edit().clear().commit()
        ParticipantNotificationCleanupStore(context).clear()
    }

    @Test
    fun damagedBindingCannotTransferOptInToAnotherParticipant() {
        assertEquals(SessionBindingResult.BOUND, preferences.bindSession("device-a"))
        assertTrue(
            preferences.updateSettings(
                ParticipantNotificationSettings(dailyEnabled = true),
            ),
        )
        assertTrue(preferences.recordExactLeadTimesSupport(true))
        assertEquals(true, preferences.exactLeadTimesSupport())
        rawPreferences().edit()
            .putString("session_binding_digest", "not-a-valid-digest")
            .commit()

        assertEquals(
            SessionBindingResult.DIFFERENT_SESSION_CLEARED,
            preferences.bindSession("device-b"),
        )
        assertFalse(preferences.settings().enabled)
        assertNull(preferences.exactLeadTimesSupport())
        assertEquals(SessionBindingResult.BOUND, preferences.bindSession("device-b"))
    }

    @Test
    fun reminderDefaultsDueStaysWithItsConnection() {
        assertEquals(SessionBindingResult.BOUND, preferences.bindSession("device-a"))
        assertFalse(preferences.reminderDefaultsDue())
        assertTrue(preferences.setReminderDefaultsDue(true))
        assertTrue(preferences.reminderDefaultsDue())
        // A permission change resets delivery, not what the new connection is waiting for.
        assertTrue(preferences.clearDeliveryState())
        assertTrue(preferences.reminderDefaultsDue())

        // Another connection never inherits it.
        assertEquals(
            SessionBindingResult.DIFFERENT_SESSION_CLEARED,
            preferences.bindSession("device-b"),
        )
        assertFalse(preferences.reminderDefaultsDue())
        assertEquals(SessionBindingResult.BOUND, preferences.bindSession("device-b"))
        assertTrue(preferences.setReminderDefaultsDue(true))
        assertTrue(preferences.setReminderDefaultsDue(false))
        assertFalse(preferences.reminderDefaultsDue())
    }

    @Test
    fun eachSettingsChangeAdvancesWorkOwnershipGeneration() {
        assertEquals(SessionBindingResult.BOUND, preferences.bindSession("device-a"))

        val firstSettings = ParticipantNotificationSettings(dailyEnabled = true)
        assertTrue(
            preferences.updateSettings(firstSettings),
        )
        val firstGeneration = preferences.workGeneration()
        assertTrue(firstGeneration > 0L)

        assertTrue(preferences.updateSettings(firstSettings))
        assertEquals(firstGeneration, preferences.workGeneration())

        assertTrue(preferences.updateSettings(ParticipantNotificationSettings()))
        val disabledGeneration = preferences.workGeneration()
        assertTrue(disabledGeneration > firstGeneration)

        assertTrue(
            preferences.updateSettings(
                ParticipantNotificationSettings(weeklyEnabled = true),
            ),
        )
        val enabledGeneration = preferences.workGeneration()
        assertTrue(enabledGeneration > disabledGeneration)

        val settingsBeforeClockChange = preferences.settings()
        assertEquals(0L, enabledGeneration % 2L)
        val clockChangeGeneration = requireNotNull(
            preferences.nextWorkGenerationForClockChange(),
        )
        assertEquals(enabledGeneration, preferences.workGeneration())
        assertEquals(1L, clockChangeGeneration % 2L)

        // Simulate process death after WorkManager accepted the provisional
        // odd namespace but before the receiver committed it. Reloaded state
        // still owns the old generation, so the provisional work is a no-op.
        val reloadedBeforeCommit = ParticipantNotificationPreferences(context)
        assertEquals(enabledGeneration, reloadedBeforeCommit.workGeneration())
        assertTrue(
            ParticipantNotificationWorkScheduler.ownsCurrentGeneration(
                workerGeneration = enabledGeneration,
                currentGeneration = reloadedBeforeCommit.workGeneration(),
            ),
        )
        assertFalse(
            ParticipantNotificationWorkScheduler.ownsCurrentGeneration(
                workerGeneration = clockChangeGeneration,
                currentGeneration = reloadedBeforeCommit.workGeneration(),
            ),
        )
        assertTrue(
            preferences.commitPreparedClockChangeGeneration(
                expectedGeneration = enabledGeneration,
                expectedSettings = settingsBeforeClockChange,
                preparedGeneration = clockChangeGeneration,
                eventId = "clock-rebase-event-a",
            ),
        )
        assertTrue(clockChangeGeneration > enabledGeneration)
        assertEquals(clockChangeGeneration, preferences.workGeneration())
        assertEquals(settingsBeforeClockChange, preferences.settings())
        assertEquals(
            "clock-rebase-event-a",
            preferences.completedClockRebaseEventId(),
        )
        assertTrue(preferences.confirmCompletedClockRebase("clock-rebase-event-a"))

        val stalePreparedGeneration = requireNotNull(
            preferences.nextWorkGenerationForClockChange(),
        )
        assertTrue(
            preferences.updateSettings(
                settingsBeforeClockChange.copy(reminderHour = 8),
            ),
        )
        val firstConcurrentSettingsGeneration = preferences.workGeneration()
        assertTrue(
            preferences.updateSettings(
                settingsBeforeClockChange.copy(reminderHour = 9),
            ),
        )
        val secondConcurrentSettingsGeneration = preferences.workGeneration()
        assertEquals(1L, stalePreparedGeneration % 2L)
        assertEquals(0L, firstConcurrentSettingsGeneration % 2L)
        assertEquals(0L, secondConcurrentSettingsGeneration % 2L)
        assertFalse(stalePreparedGeneration == firstConcurrentSettingsGeneration)
        assertFalse(stalePreparedGeneration == secondConcurrentSettingsGeneration)
        assertTrue(
            secondConcurrentSettingsGeneration > firstConcurrentSettingsGeneration,
        )
        assertFalse(
            preferences.commitPreparedClockChangeGeneration(
                expectedGeneration = clockChangeGeneration,
                expectedSettings = settingsBeforeClockChange,
                preparedGeneration = stalePreparedGeneration,
                eventId = "clock-rebase-event-b",
            ),
        )
    }

    @Test
    fun workOwnershipGenerationSurvivesParticipantReplacement() {
        assertEquals(SessionBindingResult.BOUND, preferences.bindSession("device-a"))
        assertTrue(
            preferences.updateSettings(
                ParticipantNotificationSettings(dailyEnabled = true),
            ),
        )
        val firstParticipantGeneration = preferences.workGeneration()

        assertTrue(preferences.clearAll())
        assertEquals(firstParticipantGeneration, preferences.workGeneration())
        assertEquals(SessionBindingResult.BOUND, preferences.bindSession("device-b"))
        assertTrue(
            preferences.updateSettings(
                ParticipantNotificationSettings(weeklyEnabled = true),
            ),
        )

        assertTrue(preferences.workGeneration() > firstParticipantGeneration)
    }

    @Test
    fun legacyTwoOptionPreferencesPreserveChoicesAndDefaultLeadTimesOff() {
        val deliveryDate = LocalDate.parse("2026-08-03")
        val weekStart = LocalDate.parse("2026-08-03")
        val dailyDigest = "a".repeat(64)
        val weeklyDigest = "b".repeat(64)

        // These are the literal keys written by the two-option app. Keeping
        // them literal makes this a compatibility test rather than one that
        // can accidentally migrate in lockstep with renamed production keys.
        assertTrue(
            rawPreferences().edit()
                .putBoolean("daily_enabled", true)
                .putBoolean("weekly_enabled", true)
                .putInt("reminder_hour", 8)
                .putInt("reminder_minute", 30)
                .putString("daily_delivery_date", deliveryDate.toString())
                .putString("daily_delivery_digest", dailyDigest)
                .putString("weekly_delivery_week_start", weekStart.toString())
                .putString("weekly_delivery_digest", weeklyDigest)
                .putString("weekly_delivery_projections", "malformed")
                .commit(),
        )

        val legacySettings = preferences.settings()
        assertFalse(legacySettings.sevenDaysBeforeEnabled)
        assertFalse(legacySettings.oneDayBeforeEnabled)
        assertTrue(legacySettings.dailyEnabled)
        assertTrue(legacySettings.weeklyEnabled)
        assertEquals(8, legacySettings.reminderHour)
        assertEquals(30, legacySettings.reminderMinute)

        val legacyAnchors = preferences.deliveryAnchors()
        assertNull(legacyAnchors.sevenDaysBeforeDate)
        assertNull(legacyAnchors.sevenDaysBeforeDigest)
        assertNull(legacyAnchors.oneDayBeforeDate)
        assertNull(legacyAnchors.oneDayBeforeDigest)
        assertEquals(deliveryDate, legacyAnchors.dailyDate)
        assertEquals(dailyDigest, legacyAnchors.dailyDigest)
        assertEquals(weekStart, legacyAnchors.weeklyWeekStart)
        assertNull(legacyAnchors.weeklyReferenceDate)
        assertEquals(weeklyDigest, legacyAnchors.weeklyDigest)
        assertNull(legacyAnchors.weeklyVisibleDigest)
        assertNull(legacyAnchors.weeklyProjections)

        val validDigest = "a".repeat(64)
        val malformedProjectionRecords = listOf(
            "2026-08-04,3,${"g".repeat(64)}",
            "2026-08-04,-1,$validDigest",
            "2026-08-04,not-a-number,$validDigest",
            "not-a-date,3,$validDigest",
            "2026-08-05,3,$validDigest;2026-08-04,2,$validDigest",
            "2026-08-04,3,$validDigest;2026-08-04,2,$validDigest",
            (1..7).joinToString(separator = ";") { day ->
                "2026-08-${day.toString().padStart(2, '0')},1,$validDigest"
            },
            "x".repeat(641),
        )
        malformedProjectionRecords.forEach { encoded ->
            assertTrue(
                rawPreferences().edit()
                    .putString("weekly_delivery_projections", encoded)
                    .commit(),
            )
            assertNull(
                ParticipantNotificationPreferences(context)
                    .deliveryAnchors()
                    .weeklyProjections,
            )
        }

        assertTrue(
            preferences.updateSettings(
                legacySettings.copy(oneDayBeforeEnabled = true),
            ),
        )

        var reloaded = ParticipantNotificationPreferences(context)
        assertEquals(
            legacySettings.copy(oneDayBeforeEnabled = true),
            reloaded.settings(),
        )
        assertEquals(legacyAnchors, reloaded.deliveryAnchors())

        assertTrue(
            reloaded.updateSettings(
                legacySettings.copy(sevenDaysBeforeEnabled = true),
            ),
        )
        reloaded = ParticipantNotificationPreferences(context)
        assertEquals(
            legacySettings.copy(sevenDaysBeforeEnabled = true),
            reloaded.settings(),
        )
    }

    @Test
    fun permissionResetClearsOnlyDeliveryState() {
        assertEquals(SessionBindingResult.BOUND, preferences.bindSession("device-a"))
        assertTrue(
            preferences.updateSettings(
                ParticipantNotificationSettings(
                    sevenDaysBeforeEnabled = true,
                    oneDayBeforeEnabled = true,
                    dailyEnabled = true,
                    weeklyEnabled = true,
                ),
            ),
        )
        assertTrue(
            preferences.recordPlanState(
                date = LocalDate.parse("2026-08-03"),
                weekStart = LocalDate.parse("2026-08-03"),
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
                        LocalDate.parse("2026-08-04") to
                            WeeklyReminderProjection("6".repeat(64), 3),
                    ),
                    sevenDaysBeforeEvaluationStart = LocalDate.parse("2026-08-03"),
                    sevenDaysBeforeEvaluatedThrough = LocalDate.parse("2026-08-03"),
                    sevenDaysBeforeEvaluationReferenceDate = LocalDate.parse("2026-08-03"),
                    oneDayBeforeEvaluationStart = LocalDate.parse("2026-08-03"),
                    oneDayBeforeEvaluatedThrough = LocalDate.parse("2026-08-03"),
                    oneDayBeforeEvaluationReferenceDate = LocalDate.parse("2026-08-03"),
                    deliverSevenDaysBefore = true,
                    deliverOneDayBefore = true,
                    deliverDaily = true,
                    deliverWeekly = true,
                ),
            ),
        )
        assertTrue(preferences.lastDeliveryWasCombined())
        assertEquals(
            "e".repeat(64),
            preferences.deliveryAnchors().weeklyVisibleDigest,
        )
        assertEquals(
            LocalDate.parse("2026-08-03"),
            preferences.deliveryAnchors().weeklyReferenceDate,
        )
        assertEquals(
            mapOf(
                LocalDate.parse("2026-08-04") to
                    WeeklyReminderProjection("6".repeat(64), 3),
            ),
            preferences.deliveryAnchors().weeklyProjections,
        )
        assertTrue(
            preferences.recordPlanState(
                date = LocalDate.parse("2026-08-03"),
                weekStart = LocalDate.parse("2026-08-03"),
                plan = ReminderDeliveryPlan(
                    weeklyCount = 4,
                    weeklyDigest = "f".repeat(64),
                    weeklyVisibleDigest = "e".repeat(64),
                    weeklyProjections = mapOf(
                        LocalDate.parse("2026-08-04") to
                            WeeklyReminderProjection("6".repeat(64), 3),
                    ),
                    reconcileWeeklyState = true,
                ),
            ),
        )
        assertEquals(
            "f".repeat(64),
            preferences.deliveryAnchors().weeklyDigest,
        )

        // A failed durable empty-state transition must be observable so the
        // Worker can retry instead of cancelling the visible reminder and
        // leaving these old anchors to suppress an identical restoration.
        val failingPreferences = ParticipantNotificationPreferences(
            CommitFailingSharedPreferences(rawPreferences()),
        )
        assertFalse(
            failingPreferences.clearEmptyContentAnchors(
                plan = ReminderDeliveryPlan(
                    sevenDaysBeforeCount = 1,
                    oneDayBeforeCount = 2,
                    dailyCount = 0,
                    weeklyCount = 4,
                    reconcileSevenDaysBefore = true,
                    reconcileOneDayBefore = true,
                ),
            ),
        )
        assertEquals(
            LocalDate.parse("2026-08-03"),
            preferences.deliveryAnchors().dailyDate,
        )

        val cleanupStore = ParticipantNotificationCleanupStore(context)
        val sevenDaysBeforeCleanup = ParticipantNotificationCleanupDebt(
            notificationId =
                ParticipantNotificationPublisher.SEVEN_DAYS_BEFORE_NOTIFICATION_ID,
            token = "seven-days-before-cleanup",
        )
        val oneDayBeforeCleanup = ParticipantNotificationCleanupDebt(
            notificationId = ParticipantNotificationPublisher.ONE_DAY_BEFORE_NOTIFICATION_ID,
            token = "one-day-before-cleanup",
        )
        val dailyCleanup = ParticipantNotificationCleanupDebt(
            notificationId = ParticipantNotificationPublisher.DAILY_NOTIFICATION_ID,
            token = "daily-cleanup",
        )
        val weeklyCleanup = ParticipantNotificationCleanupDebt(
            notificationId = ParticipantNotificationPublisher.WEEKLY_NOTIFICATION_ID,
            token = "weekly-cleanup",
        )
        val cleanupByKind = mapOf(
            ParticipantReminderKind.SEVEN_DAYS_BEFORE to sevenDaysBeforeCleanup,
            ParticipantReminderKind.ONE_DAY_BEFORE to oneDayBeforeCleanup,
            ParticipantReminderKind.ON_DAY to dailyCleanup,
            ParticipantReminderKind.WEEKLY_OVERVIEW to weeklyCleanup,
        )
        assertTrue(
            cleanupStore.markCleanup(cleanupByKind.values.toSet()),
        )
        assertEquals(
            cleanupByKind.values.toSet(),
            ParticipantNotificationCleanupStore(context).cleanupDebts(),
        )
        assertTrue(
            cleanupStore.completeCleanup(
                setOf(sevenDaysBeforeCleanup, dailyCleanup),
            ),
        )
        assertEquals(
            setOf(oneDayBeforeCleanup, weeklyCleanup),
            ParticipantNotificationCleanupStore(context).cleanupDebts(),
        )
        assertTrue(cleanupStore.clear())

        val rawCleanupPreferences = context.getSharedPreferences(
            "participant_notification_cleanup_failure_test",
            Context.MODE_PRIVATE,
        )
        rawCleanupPreferences.edit().clear().commit()
        assertTrue(
            rawCleanupPreferences.edit()
                .putString("daily_notification_state", "malformed")
                .commit(),
        )
        val malformedCleanupStore =
            ParticipantNotificationCleanupStore(rawCleanupPreferences)
        assertEquals(
            ALL_PARTICIPANT_NOTIFICATION_IDS,
            malformedCleanupStore.cleanupDebts().mapTo(mutableSetOf()) {
                it.notificationId
            },
        )
        rawCleanupPreferences.edit().clear().commit()
        val durableCleanupStore =
            ParticipantNotificationCleanupStore(rawCleanupPreferences)
        assertTrue(
            durableCleanupStore.markActive(
                notificationIds = ALL_PARTICIPANT_NOTIFICATION_IDS,
                token = "old-active",
            ),
        )
        val failingCleanupStore = ParticipantNotificationCleanupStore(
            CommitFailingSharedPreferences(rawCleanupPreferences),
        )
        val failedCommitDebts = failingCleanupStore.cleanupAttemptDebts(
            notificationIds = ALL_PARTICIPANT_NOTIFICATION_IDS,
            cleanupToken = "failed-cleanup",
        )
        assertEquals(
            ALL_PARTICIPANT_NOTIFICATION_IDS,
            failedCommitDebts.mapTo(mutableSetOf()) { it.notificationId },
        )
        assertTrue(failedCommitDebts.all { it.cancelIfActiveToken == "old-active" })
        assertFalse(failingCleanupStore.markCleanup(failedCommitDebts))
        assertTrue(failedCommitDebts.all(failingCleanupStore::shouldCancel))
        assertTrue(
            durableCleanupStore.markActive(
                notificationIds = ALL_PARTICIPANT_NOTIFICATION_IDS,
                token = "new-active",
            ),
        )
        assertTrue(failedCommitDebts.none(failingCleanupStore::shouldCancel))
        rawCleanupPreferences.edit().clear().commit()

        assertTrue(
            preferences.clearEmptyContentAnchors(
                plan = ReminderDeliveryPlan(
                    sevenDaysBeforeCount = 0,
                    oneDayBeforeCount = 2,
                    dailyCount = 0,
                    weeklyCount = 4,
                    reconcileSevenDaysBefore = true,
                    reconcileOneDayBefore = true,
                ),
            ),
        )
        assertNull(preferences.deliveryAnchors().sevenDaysBeforeDate)
        assertNull(preferences.deliveryAnchors().sevenDaysBeforeDigest)
        assertEquals(
            LocalDate.parse("2026-08-03"),
            preferences.deliveryAnchors().oneDayBeforeDate,
        )
        assertNull(preferences.deliveryAnchors().dailyDate)
        assertEquals(
            LocalDate.parse("2026-08-03"),
            preferences.deliveryAnchors().weeklyWeekStart,
        )

        assertTrue(
            rawPreferences().edit()
                .putInt(
                    "pending_notification_cleanup_id",
                    ParticipantNotificationPublisher.DAILY_NOTIFICATION_ID,
                )
                .commit(),
        )
        assertEquals(
            ParticipantNotificationPublisher.DAILY_NOTIFICATION_ID,
            preferences.pendingNotificationCleanupId(),
        )

        assertTrue(preferences.clearDeliveryState())

        assertTrue(preferences.settings().enabled)
        assertTrue(preferences.workGeneration() > 0L)
        assertEquals(SessionBindingResult.MATCHED, preferences.bindSession("device-a"))
        assertNull(preferences.deliveryAnchors().sevenDaysBeforeDate)
        assertNull(preferences.deliveryAnchors().sevenDaysBeforeDigest)
        assertNull(preferences.deliveryAnchors().oneDayBeforeDate)
        assertNull(preferences.deliveryAnchors().oneDayBeforeDigest)
        assertNull(preferences.deliveryAnchors().dailyDate)
        assertNull(preferences.deliveryAnchors().dailyDigest)
        assertNull(preferences.deliveryAnchors().weeklyWeekStart)
        assertNull(preferences.deliveryAnchors().weeklyReferenceDate)
        assertNull(preferences.deliveryAnchors().weeklyDigest)
        assertNull(preferences.deliveryAnchors().weeklyVisibleDigest)
        assertNull(preferences.deliveryAnchors().weeklyProjections)
        assertFalse(preferences.lastDeliveryWasCombined())
        assertNull(preferences.pendingNotificationCleanupId())
    }

    @Test
    fun missingOverviewPreservesLeadAnchorsAndEvaluationCursor() {
        val date = LocalDate.parse("2026-08-03")
        assertEquals(SessionBindingResult.BOUND, preferences.bindSession("device-a"))
        assertTrue(
            preferences.updateSettings(
                ParticipantNotificationSettings(sevenDaysBeforeEnabled = true),
            ),
        )
        assertTrue(
            preferences.recordPlanState(
                date = date,
                weekStart = date,
                plan = ReminderDeliveryPlan(
                    sevenDaysBeforeCount = 1,
                    sevenDaysBeforeDigest = "a".repeat(64),
                    sevenDaysBeforeEvaluationStart = date,
                    sevenDaysBeforeEvaluatedThrough = date,
                    sevenDaysBeforeEvaluationReferenceDate = date,
                    deliverSevenDaysBefore = true,
                    exactLeadContentKnown = true,
                    reconcileSevenDaysBefore = true,
                ),
            ),
        )
        val beforeUnknownResponse = preferences.deliveryAnchors()

        assertTrue(
            preferences.clearEmptyContentAnchors(
                plan = ReminderDeliveryPlan(
                    dailyCount = 1,
                    weeklyCount = 1,
                    exactLeadContentKnown = false,
                ),
            ),
        )

        assertEquals(beforeUnknownResponse, preferences.deliveryAnchors())
    }

    @Test
    fun blockedDeliveryInvalidatesEachGenerationOnlyOnce() {
        assertEquals(SessionBindingResult.BOUND, preferences.bindSession("device-a"))
        assertTrue(
            preferences.updateSettings(
                ParticipantNotificationSettings(dailyEnabled = true),
            ),
        )
        val activeGeneration = preferences.workGeneration()
        assertTrue(
            preferences.recordPlanState(
                date = LocalDate.parse("2026-08-03"),
                weekStart = LocalDate.parse("2026-08-03"),
                plan = ReminderDeliveryPlan(
                    dailyCount = 1,
                    dailyDigest = "a".repeat(64),
                    deliverDaily = true,
                ),
                pendingCleanupId =
                    ParticipantNotificationPublisher.WEEKLY_NOTIFICATION_ID,
            ),
        )
        assertTrue(preferences.recordReportReminderShown("2026-07:08", "2026-08:08"))
        assertEquals(
            ParticipantNotificationPublisher.WEEKLY_NOTIFICATION_ID,
            preferences.pendingNotificationCleanupId(),
        )

        assertTrue(preferences.blockDeliveryForGeneration(activeGeneration))
        val blockedGeneration = preferences.workGeneration()
        assertTrue(blockedGeneration > activeGeneration)
        assertNull(preferences.deliveryAnchors().dailyDate)
        assertNull(preferences.deliveryAnchors().dailyDigest)
        assertNull(preferences.lastReportReminderKey())
        assertEquals("2026-08:08", preferences.reportReminderHandledDayKey())
        assertEquals(
            ParticipantNotificationPublisher.WEEKLY_NOTIFICATION_ID,
            preferences.pendingNotificationCleanupId(),
        )
        assertTrue(preferences.blockDeliveryForGeneration(blockedGeneration))
        assertEquals(blockedGeneration, preferences.workGeneration())

        val rebasedBlockedGeneration = requireNotNull(
            preferences.nextWorkGenerationForClockChange(),
        )
        assertTrue(
            preferences.commitPreparedClockChangeGeneration(
                expectedGeneration = blockedGeneration,
                expectedSettings = preferences.settings(),
                preparedGeneration = rebasedBlockedGeneration,
                eventId = "blocked-clock-rebase",
            ),
        )
        assertTrue(rebasedBlockedGeneration > blockedGeneration)
        assertTrue(preferences.blockDeliveryForGeneration(rebasedBlockedGeneration))
        assertEquals(rebasedBlockedGeneration, preferences.workGeneration())

        assertTrue(preferences.markDeliveryAvailable())
        assertTrue(preferences.blockDeliveryForGeneration(rebasedBlockedGeneration))
        assertTrue(preferences.workGeneration() > rebasedBlockedGeneration)
    }

    @Test
    fun disablingHalfOfCombinedReminderRequiresStandaloneReplacement() {
        assertEquals(SessionBindingResult.BOUND, preferences.bindSession("device-a"))
        assertTrue(
            preferences.updateSettings(
                ParticipantNotificationSettings(
                    dailyEnabled = true,
                    weeklyEnabled = true,
                ),
            ),
        )
        assertTrue(
            preferences.recordPlanState(
                date = LocalDate.parse("2026-08-03"),
                weekStart = LocalDate.parse("2026-08-03"),
                plan = ReminderDeliveryPlan(
                    dailyCount = 1,
                    weeklyCount = 2,
                    dailyDigest = "a".repeat(64),
                    weeklyDigest = "b".repeat(64),
                    weeklyVisibleDigest = "c".repeat(64),
                    weeklyProjections = mapOf(
                        LocalDate.parse("2026-08-04") to
                            WeeklyReminderProjection("d".repeat(64), 1),
                    ),
                    deliverDaily = true,
                    deliverWeekly = true,
                ),
            ),
        )

        val combinedGeneration = preferences.workGeneration()
        assertTrue(
            preferences.updateSettings(
                ParticipantNotificationSettings(weeklyEnabled = true),
            ),
        )
        assertTrue(preferences.workGeneration() > combinedGeneration)
        assertTrue(preferences.lastDeliveryWasCombined())
        assertTrue(preferences.standaloneReplacementRequired())

        assertTrue(
            preferences.recordPlanState(
                date = LocalDate.parse("2026-08-03"),
                weekStart = LocalDate.parse("2026-08-03"),
                plan = ReminderDeliveryPlan(
                    weeklyCount = 2,
                    weeklyDigest = "b".repeat(64),
                    weeklyVisibleDigest = "c".repeat(64),
                    weeklyProjections = mapOf(
                        LocalDate.parse("2026-08-04") to
                            WeeklyReminderProjection("d".repeat(64), 1),
                    ),
                    deliverWeekly = true,
                ),
                pendingCleanupId =
                    ParticipantNotificationPublisher.DAILY_NOTIFICATION_ID,
            ),
        )
        val reloadedWithCleanupDebt = ParticipantNotificationPreferences(context)
        assertEquals(
            ParticipantNotificationPublisher.DAILY_NOTIFICATION_ID,
            reloadedWithCleanupDebt.pendingNotificationCleanupId(),
        )
        assertTrue(reloadedWithCleanupDebt.lastDeliveryWasCombined())
        assertTrue(reloadedWithCleanupDebt.standaloneReplacementRequired())
        assertTrue(
            reloadedWithCleanupDebt.completePendingNotificationCleanup(
                ParticipantNotificationPublisher.DAILY_NOTIFICATION_ID,
            ),
        )
        assertNull(preferences.pendingNotificationCleanupId())
        assertFalse(preferences.lastDeliveryWasCombined())
        assertFalse(preferences.standaloneReplacementRequired())
    }

    @Test
    fun legacyCombinedDeliveryRequiresRepresentationMigration() {
        assertEquals(SessionBindingResult.BOUND, preferences.bindSession("device-a"))
        assertTrue(
            preferences.updateSettings(
                ParticipantNotificationSettings(
                    dailyEnabled = true,
                    weeklyEnabled = true,
                ),
            ),
        )
        assertTrue(
            rawPreferences().edit()
                .putBoolean("last_delivery_was_combined", true)
                .remove("notification_representation_version")
                .commit(),
        )

        assertTrue(preferences.requiresLegacyCombinedRepresentationMigration())
    }

    @Test
    fun recordedIndependentDeliveryPersistsRepresentationMigration() {
        assertEquals(SessionBindingResult.BOUND, preferences.bindSession("device-a"))
        assertTrue(
            preferences.updateSettings(
                ParticipantNotificationSettings(
                    dailyEnabled = true,
                    weeklyEnabled = true,
                ),
            ),
        )
        assertTrue(
            rawPreferences().edit()
                .putBoolean("last_delivery_was_combined", true)
                .remove("notification_representation_version")
                .commit(),
        )
        assertTrue(
            preferences.recordPlanState(
                date = LocalDate.parse("2026-08-03"),
                weekStart = LocalDate.parse("2026-08-03"),
                plan = ReminderDeliveryPlan(
                    dailyCount = 1,
                    weeklyCount = 2,
                    dailyDigest = "a".repeat(64),
                    weeklyDigest = "b".repeat(64),
                    weeklyVisibleDigest = "c".repeat(64),
                    weeklyProjections = mapOf(
                        LocalDate.parse("2026-08-04") to
                            WeeklyReminderProjection("d".repeat(64), 1),
                    ),
                    deliverDaily = true,
                    deliverWeekly = true,
                ),
            ),
        )

        val reloaded = ParticipantNotificationPreferences(context)
        assertTrue(reloaded.lastDeliveryWasCombined())
        assertFalse(reloaded.requiresLegacyCombinedRepresentationMigration())
    }

    private fun rawPreferences() = context.getSharedPreferences(
        "participant_notification_preferences_v1",
        Context.MODE_PRIVATE,
    )

    private class CommitFailingSharedPreferences(
        private val delegate: SharedPreferences,
    ) : SharedPreferences by delegate {
        override fun edit(): SharedPreferences.Editor =
            CommitFailingEditor(delegate.edit())
    }

    private class CommitFailingEditor(
        private val delegate: SharedPreferences.Editor,
    ) : SharedPreferences.Editor by delegate {
        override fun putString(
            key: String,
            value: String?,
        ): SharedPreferences.Editor {
            delegate.putString(key, value)
            return this
        }

        override fun remove(key: String): SharedPreferences.Editor {
            delegate.remove(key)
            return this
        }

        override fun commit(): Boolean = false

        override fun apply() = Unit
    }
}

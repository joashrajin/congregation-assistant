package za.org.congregationassistant.notifications

import org.junit.Assert.assertEquals
import org.junit.Assert.assertFalse
import org.junit.Assert.assertNotEquals
import org.junit.Assert.assertNull
import org.junit.Assert.assertTrue
import org.junit.Test
import java.time.Duration
import java.time.LocalDate
import java.time.LocalTime
import java.time.ZoneId
import java.time.ZonedDateTime

class ParticipantNotificationPolicyTest {
    @Test
    fun `reminders are opt in and default to seven in the morning`() {
        val settings = ParticipantNotificationSettings()

        assertFalse(settings.enabled)
        assertFalse(settings.sevenDaysBeforeEnabled)
        assertFalse(settings.oneDayBeforeEnabled)
        assertFalse(settings.dailyEnabled)
        assertFalse(settings.weeklyEnabled)
        assertEquals(LocalTime.of(7, 0), settings.reminderTime)
    }

    @Test
    fun `a partial change preserves both halves of an existing combined reminder`() {
        val partial = ReminderDeliveryPlan(
            dailyCount = 1,
            weeklyCount = 3,
            dailyDigest = "daily",
            weeklyDigest = "weekly",
            deliverDaily = true,
        )

        val replacement = completeCombinedReplacement(
            plan = partial,
            settings = enabledSettings(),
            previousDeliveryWasCombined = true,
        )

        assertTrue(replacement.deliverDaily)
        assertTrue(replacement.deliverWeekly)
    }

    @Test
    fun `combined reminder silently rebuilds the surviving half after a swap`() {
        val outsideWindowPlan = ReminderDeliveryPlan(
            dailyCount = 0,
            weeklyCount = 2,
            dailyDigest = "no-daily-assignments",
            weeklyDigest = "updated-week",
        )
        val settings = enabledSettings()

        assertTrue(
            combinedContentReplacementRequired(
                plan = outsideWindowPlan,
                settings = settings,
                previousDeliveryWasCombined = true,
            ),
        )
        val replacement = completeCombinedReplacement(
            plan = outsideWindowPlan,
            settings = settings,
            previousDeliveryWasCombined = true,
        )

        assertFalse(replacement.deliverDaily)
        assertTrue(replacement.deliverWeekly)
    }

    @Test
    fun `unchanged combined content is not rebuilt outside the alert window`() {
        val outsideWindowPlan = ReminderDeliveryPlan(
            dailyCount = 1,
            weeklyCount = 2,
            dailyDigest = "daily",
            weeklyDigest = "weekly",
        )
        val settings = enabledSettings()

        assertFalse(
            combinedContentReplacementRequired(
                plan = outsideWindowPlan,
                settings = settings,
                previousDeliveryWasCombined = true,
            ),
        )
        assertEquals(
            outsideWindowPlan,
            completeCombinedReplacement(
                plan = outsideWindowPlan,
                settings = settings,
                previousDeliveryWasCombined = true,
            ),
        )
    }

    @Test
    fun `legacy combined state forces one complete independent representation`() {
        val unchanged = ReminderDeliveryPlan(
            dailyCount = 1,
            weeklyCount = 3,
            dailyDigest = "daily",
            weeklyDigest = "weekly",
        )

        val migration = forceLegacyCombinedRepresentationMigration(
            plan = unchanged,
            settings = enabledSettings(),
            migrationRequired = true,
        )

        assertTrue(migration.deliverDaily)
        assertTrue(migration.deliverWeekly)
        assertEquals(
            unchanged,
            forceLegacyCombinedRepresentationMigration(
                plan = unchanged,
                settings = enabledSettings(),
                migrationRequired = false,
            ),
        )
    }

    @Test
    fun `legacy combined migration rebuilds only enabled content`() {
        val unchanged = ReminderDeliveryPlan(
            dailyCount = 1,
            weeklyCount = 3,
        )

        val weekly = forceLegacyCombinedRepresentationMigration(
            plan = unchanged,
            settings = ParticipantNotificationSettings(weeklyEnabled = true),
            migrationRequired = true,
        )

        assertFalse(weekly.deliverDaily)
        assertTrue(weekly.deliverWeekly)
    }

    @Test
    fun `weekly only change keeps weekly as the one audible kind`() {
        val weeklyChange = ReminderDeliveryPlan(
            dailyCount = 1,
            weeklyCount = 3,
            deliverWeekly = true,
        )

        assertEquals(
            ParticipantReminderKind.WEEKLY_OVERVIEW,
            reminderAudibleKind(
                basePlan = weeklyChange,
                suppressAlert = false,
                suppressLegacyPairAlert = false,
            ),
        )
        assertNull(
            reminderAudibleKind(
                basePlan = weeklyChange,
                suppressAlert = true,
                suppressLegacyPairAlert = false,
            ),
        )
    }

    @Test
    fun `only one reminder kind is audible in exact safety priority order`() {
        val allDue = ReminderDeliveryPlan(
            deliverSevenDaysBefore = true,
            deliverOneDayBefore = true,
            deliverDaily = true,
            deliverWeekly = true,
            sevenDaysBeforeHasCurrentTrigger = true,
            oneDayBeforeHasCurrentTrigger = true,
        )

        assertEquals(
            ParticipantReminderKind.ON_DAY,
            reminderAudibleKind(
                allDue,
                suppressAlert = false,
                suppressLegacyPairAlert = false,
            ),
        )
        assertEquals(
            ParticipantReminderKind.ONE_DAY_BEFORE,
            reminderAudibleKind(
                allDue.copy(deliverDaily = false),
                suppressAlert = false,
                suppressLegacyPairAlert = false,
            ),
        )
        assertEquals(
            ParticipantReminderKind.SEVEN_DAYS_BEFORE,
            reminderAudibleKind(
                allDue.copy(
                    deliverDaily = false,
                    deliverOneDayBefore = false,
                ),
                suppressAlert = false,
                suppressLegacyPairAlert = false,
            ),
        )
        assertEquals(
            ParticipantReminderKind.WEEKLY_OVERVIEW,
            reminderAudibleKind(
                allDue.copy(
                    deliverDaily = false,
                    deliverOneDayBefore = false,
                    deliverSevenDaysBefore = false,
                ),
                suppressAlert = false,
                suppressLegacyPairAlert = false,
            ),
        )
        assertNull(
            reminderAudibleKind(
                allDue,
                suppressAlert = true,
                suppressLegacyPairAlert = false,
            ),
        )
    }

    @Test
    fun `legacy pair rebuild does not silence an independently due lead reminder`() {
        val allDue = ReminderDeliveryPlan(
            deliverSevenDaysBefore = true,
            deliverOneDayBefore = true,
            deliverDaily = true,
            deliverWeekly = true,
            sevenDaysBeforeHasCurrentTrigger = true,
            oneDayBeforeHasCurrentTrigger = true,
        )

        assertEquals(
            ParticipantReminderKind.ONE_DAY_BEFORE,
            reminderAudibleKind(
                basePlan = allDue,
                suppressAlert = false,
                suppressLegacyPairAlert = true,
            ),
        )
        assertNull(
            reminderAudibleKind(
                basePlan = allDue.copy(
                    deliverSevenDaysBefore = false,
                    deliverOneDayBefore = false,
                ),
                suppressAlert = false,
                suppressLegacyPairAlert = true,
            ),
        )
    }

    @Test
    fun `standalone and disabled reminder plans are not promoted`() {
        val weekly = ReminderDeliveryPlan(
            weeklyCount = 2,
            weeklyDigest = "weekly",
            deliverWeekly = true,
        )

        assertEquals(
            weekly,
            completeCombinedReplacement(
                plan = weekly,
                settings = enabledSettings(),
                previousDeliveryWasCombined = false,
            ),
        )
        assertEquals(
            weekly,
            completeCombinedReplacement(
                plan = weekly,
                settings = ParticipantNotificationSettings(weeklyEnabled = true),
                previousDeliveryWasCombined = true,
            ),
        )
    }

    @Test
    fun `combined reminder becomes a silent standalone representation after opt out`() {
        val outsideWindowPlan = ReminderDeliveryPlan(
            dailyCount = 1,
            weeklyCount = 3,
            dailyDigest = "daily",
            weeklyDigest = "weekly",
        )

        val weekly = forceStandaloneReplacement(
            plan = outsideWindowPlan,
            settings = ParticipantNotificationSettings(weeklyEnabled = true),
            replacementRequired = true,
        )
        assertFalse(weekly.deliverDaily)
        assertTrue(weekly.deliverWeekly)

        val daily = forceStandaloneReplacement(
            plan = outsideWindowPlan,
            settings = ParticipantNotificationSettings(dailyEnabled = true),
            replacementRequired = true,
        )
        assertTrue(daily.deliverDaily)
        assertFalse(daily.deliverWeekly)
    }

    @Test
    fun `satisfied weekly anchor cannot suppress required combined to weekly rebuild`() {
        val now = at("2026-08-03T15:00:00+02:00[Africa/Johannesburg]")
        val occurrences = listOf(
            occurrence("meeting:a", now.toLocalDate()),
            occurrence("service:b", now.toLocalDate().plusDays(2)),
        )
        val original = freshReminderDeliveryPlan(
            now = now.withHour(8),
            settings = enabledSettings(),
            occurrences = occurrences,
            anchors = ReminderDeliveryAnchors(),
        )
        val weeklyOnly = ParticipantNotificationSettings(weeklyEnabled = true)
        val normallySuppressed = freshReminderDeliveryPlan(
            now = now,
            settings = weeklyOnly,
            occurrences = occurrences,
            anchors = ReminderDeliveryAnchors(
                weeklyWeekStart = now.toLocalDate(),
                weeklyReferenceDate = now.toLocalDate(),
                weeklyDigest = original.weeklyDigest,
                weeklyVisibleDigest = original.weeklyVisibleDigest,
                weeklyCount = original.weeklyCount,
                weeklyProjections = original.weeklyProjections,
            ),
        )
        assertFalse(normallySuppressed.shouldNotify)

        val replacement = forceStandaloneReplacement(
            plan = normallySuppressed,
            settings = weeklyOnly,
            replacementRequired = true,
        )

        assertFalse(replacement.deliverDaily)
        assertTrue(replacement.deliverWeekly)
    }

    @Test
    fun `standalone representation is removed when enabled half has no content`() {
        val plan = ReminderDeliveryPlan(
            sevenDaysBeforeCount = 1,
            dailyCount = 0,
            weeklyCount = 3,
            dailyDigest = "daily",
            weeklyDigest = "weekly",
        )
        val settings = ParticipantNotificationSettings(
            sevenDaysBeforeEnabled = true,
            dailyEnabled = true,
        )

        val replacement = forceStandaloneReplacement(
            plan = plan,
            settings = settings,
            replacementRequired = true,
        )

        assertFalse(replacement.shouldNotify)
        assertFalse(hasEnabledLegacyPairContent(replacement, settings))
    }

    @Test
    fun `daily and weekly reminders share one delivery plan`() {
        val now = at("2026-08-03T07:30:00+02:00[Africa/Johannesburg]")
        val today = now.toLocalDate()
        val occurrences = listOf(
            occurrence("meeting:a", today),
            occurrence("service:b", today.plusDays(2)),
        )

        val plan = freshReminderDeliveryPlan(
            now = now,
            settings = enabledSettings(),
            occurrences = occurrences,
            anchors = ReminderDeliveryAnchors(),
        )

        assertTrue(plan.shouldNotify)
        assertTrue(plan.deliverDaily)
        assertTrue(plan.deliverWeekly)
        assertEquals(1, plan.dailyCount)
        assertEquals(2, plan.weeklyCount)
    }

    @Test
    fun `same delivery anchors suppress duplicate alerts`() {
        val now = at("2026-08-03T08:00:00+02:00[Africa/Johannesburg]")
        val today = now.toLocalDate()
        val occurrences = listOf(
            occurrence("meeting:a", today),
            occurrence("service:b", today.plusDays(2)),
        )
        val first = freshReminderDeliveryPlan(
            now,
            enabledSettings(),
            occurrences,
            ReminderDeliveryAnchors(),
        )

        val duplicate = freshReminderDeliveryPlan(
            now = now.plusMinutes(20),
            settings = enabledSettings(),
            occurrences = occurrences,
            anchors = ReminderDeliveryAnchors(
                dailyDate = today,
                dailyDigest = first.dailyDigest,
                weeklyWeekStart = today,
                weeklyReferenceDate = today,
                weeklyDigest = first.weeklyDigest,
                weeklyVisibleDigest = first.weeklyVisibleDigest,
                weeklyCount = first.weeklyCount,
                weeklyProjections = first.weeklyProjections,
            ),
        )

        assertFalse(duplicate.shouldNotify)
    }

    @Test
    fun `restored daily occurrence alerts after its empty anchor was cleared`() {
        val now = at("2026-08-03T08:00:00+02:00[Africa/Johannesburg]")
        val today = now.toLocalDate()
        val occurrence = occurrence("meeting:a", today)
        val first = freshReminderDeliveryPlan(
            now = now,
            settings = ParticipantNotificationSettings(dailyEnabled = true),
            occurrences = listOf(occurrence),
            anchors = ReminderDeliveryAnchors(),
        )
        val oldAnchors = ReminderDeliveryAnchors(
            dailyDate = today,
            dailyDigest = first.dailyDigest,
        )

        val suppressedBeforeCancellation = freshReminderDeliveryPlan(
            now = now.plusMinutes(10),
            settings = ParticipantNotificationSettings(dailyEnabled = true),
            occurrences = listOf(occurrence),
            anchors = oldAnchors,
        )
        val restoredAfterEmptyState = freshReminderDeliveryPlan(
            now = now.plusMinutes(20),
            settings = ParticipantNotificationSettings(dailyEnabled = true),
            occurrences = listOf(occurrence),
            anchors = oldAnchors.copy(
                dailyDate = null,
                dailyDigest = null,
            ),
        )

        assertFalse(suppressedBeforeCancellation.deliverDaily)
        assertTrue(restoredAfterEmptyState.deliverDaily)
    }

    @Test
    fun `a changed assignment set updates both due reminder digests`() {
        val now = at("2026-08-03T07:15:00+02:00[Africa/Johannesburg]")
        val today = now.toLocalDate()
        val original = listOf(occurrence("meeting:a", today))
        val first = freshReminderDeliveryPlan(
            now,
            enabledSettings(),
            original,
            ReminderDeliveryAnchors(),
        )
        val changed = original + occurrence("support:b", today)

        val update = freshReminderDeliveryPlan(
            now = now.plusMinutes(30),
            settings = enabledSettings(),
            occurrences = changed,
            anchors = ReminderDeliveryAnchors(
                dailyDate = today,
                dailyDigest = first.dailyDigest,
                weeklyWeekStart = today,
                weeklyDigest = first.weeklyDigest,
            ),
        )

        assertTrue(update.deliverDaily)
        assertTrue(update.deliverWeekly)
        assertEquals(2, update.dailyCount)
    }

    @Test
    fun `foreground refresh outside the reminder window never creates a delivery`() {
        val now = at("2026-08-03T15:00:00+02:00[Africa/Johannesburg]")

        val plan = freshReminderDeliveryPlan(
            now = now,
            settings = enabledSettings(),
            occurrences = listOf(occurrence("meeting:a", now.toLocalDate())),
            anchors = ReminderDeliveryAnchors(),
        )

        assertFalse(plan.shouldNotify)
        assertEquals(1, plan.dailyCount)
        assertEquals(1, plan.weeklyCount)
    }

    @Test
    fun `changed visible daily and weekly counts refresh silently after window`() {
        val now = at("2026-08-03T15:00:00+02:00[Africa/Johannesburg]")
        val today = now.toLocalDate()
        val original = listOf(occurrence("meeting:a", today))
        val changed = original + occurrence("support:b", today)

        val plan = freshReminderDeliveryPlan(
            now = now,
            settings = enabledSettings(),
            occurrences = changed,
            anchors = ReminderDeliveryAnchors(
                dailyDate = today,
                dailyDigest = occurrenceDigest(original),
                weeklyWeekStart = today,
                weeklyDigest = occurrenceDigest(original),
            ),
            referenceDate = today,
            startOfWeek = today,
            endOfWeek = today.plusDays(6),
        )

        assertTrue(plan.deliverDaily)
        assertTrue(plan.deliverWeekly)
        assertFalse(plan.audibleWindowOpen)
        assertNull(
            reminderAudibleKind(
                basePlan = plan,
                suppressAlert = false,
                suppressLegacyPairAlert = false,
            ),
        )
    }

    @Test
    fun `late exact lead reminders publish silently until signed site midnight`() {
        val siteToday = LocalDate.parse("2026-08-03")
        val now = at("2026-08-03T15:00:00+02:00[Africa/Johannesburg]")

        val plan = freshReminderDeliveryPlan(
            now = now,
            settings = allReminderSettings(),
            occurrences = listOf(
                occurrence("assignment:today", siteToday),
                occurrence("assignment:tomorrow", siteToday.plusDays(1)),
                occurrence("assignment:seven", siteToday.plusDays(7)),
            ),
            anchors = ReminderDeliveryAnchors(),
            referenceDate = siteToday,
            startOfWeek = siteToday,
            endOfWeek = siteToday.plusDays(6),
            boundaryZone = ZoneId.of("Africa/Johannesburg"),
        )

        assertTrue(plan.deliverSevenDaysBefore)
        assertTrue(plan.deliverOneDayBefore)
        assertFalse(plan.deliverDaily)
        assertFalse(plan.deliverWeekly)
        assertFalse(plan.audibleWindowOpen)
        assertNull(
            reminderAudibleKind(
                plan,
                suppressAlert = false,
                suppressLegacyPairAlert = false,
            ),
        )
        assertEquals(Duration.ofHours(9).toMillis(), plan.sevenDaysBeforeTimeoutMillis)
        assertEquals(Duration.ofHours(9).toMillis(), plan.oneDayBeforeTimeoutMillis)
    }

    @Test
    fun `early refresh waits for reminder time without claiming lead anchors`() {
        val siteToday = LocalDate.parse("2026-08-03")

        val plan = freshReminderDeliveryPlan(
            now = at("2026-08-03T06:30:00+02:00[Africa/Johannesburg]"),
            settings = ParticipantNotificationSettings(
                sevenDaysBeforeEnabled = true,
                oneDayBeforeEnabled = true,
            ),
            occurrences = listOf(
                occurrence("assignment:tomorrow", siteToday.plusDays(1)),
                occurrence("assignment:seven", siteToday.plusDays(7)),
            ),
            anchors = ReminderDeliveryAnchors(),
            referenceDate = siteToday,
            boundaryZone = ZoneId.of("Africa/Johannesburg"),
        )

        assertEquals(0, plan.sevenDaysBeforeCount)
        assertEquals(0, plan.oneDayBeforeCount)
        assertFalse(plan.deliverSevenDaysBefore)
        assertFalse(plan.deliverOneDayBefore)
        assertFalse(plan.shouldNotify)
        assertFalse(plan.audibleWindowOpen)
    }

    @Test
    fun `westbound traveller cannot burn a signed day at congregation midnight`() {
        val siteToday = LocalDate.parse("2026-08-03")
        val settings = ParticipantNotificationSettings(sevenDaysBeforeEnabled = true)
        val occurrences = listOf(
            occurrence("assignment:seven", siteToday.plusDays(7)),
        )
        val beforePhoneReminder = freshReminderDeliveryPlan(
            // Johannesburg is 00:05 on 3 August; New York is still 18:05 on 2 August.
            now = at("2026-08-02T18:05:00-04:00[America/New_York]"),
            settings = settings,
            occurrences = occurrences,
            anchors = ReminderDeliveryAnchors(),
            referenceDate = siteToday,
            boundaryZone = ZoneId.of("Africa/Johannesburg"),
        )

        assertFalse(beforePhoneReminder.deliverSevenDaysBefore)
        assertNull(beforePhoneReminder.sevenDaysBeforeEvaluationStart)
        assertEquals(
            siteToday.minusDays(1),
            beforePhoneReminder.sevenDaysBeforeEvaluatedThrough,
        )

        val atPhoneReminder = freshReminderDeliveryPlan(
            // The same signed site day is now 13:05 in Johannesburg and 07:05 in New York.
            now = at("2026-08-03T07:05:00-04:00[America/New_York]"),
            settings = settings,
            occurrences = occurrences,
            anchors = ReminderDeliveryAnchors(
                sevenDaysBeforeEvaluatedThrough = siteToday.minusDays(1),
            ),
            referenceDate = siteToday,
            boundaryZone = ZoneId.of("Africa/Johannesburg"),
        )

        assertTrue(atPhoneReminder.deliverSevenDaysBefore)
        assertTrue(atPhoneReminder.audibleWindowOpen)
        assertFalse(atPhoneReminder.sevenDaysBeforeIsCatchUp)
    }

    @Test
    fun `eastbound traveller keeps one stable target across device midnight`() {
        val siteToday = LocalDate.parse("2026-08-03")
        val johannesburg = ZoneId.of("Africa/Johannesburg")

        val atDeviceMidnight = freshReminderDeliveryPlan(
            // Johannesburg's signed 3 August begins after Auckland's labelled
            // 3 August 07:00. Use the next Auckland 07:00 that still lies in
            // the same signed site day; device midnight must not open the gate.
            now = at("2026-08-04T00:05:00+12:00[Pacific/Auckland]"),
            settings = ParticipantNotificationSettings(oneDayBeforeEnabled = true),
            occurrences = listOf(
                occurrence("assignment:tomorrow", siteToday.plusDays(1)),
            ),
            anchors = ReminderDeliveryAnchors(),
            referenceDate = siteToday,
            boundaryZone = johannesburg,
        )
        assertFalse(atDeviceMidnight.deliverOneDayBefore)
        assertFalse(atDeviceMidnight.audibleWindowOpen)

        val stillEligibleLater = freshReminderDeliveryPlan(
            now = at("2026-08-04T07:05:00+12:00[Pacific/Auckland]"),
            settings = ParticipantNotificationSettings(oneDayBeforeEnabled = true),
            occurrences = listOf(
                occurrence("assignment:tomorrow", siteToday.plusDays(1)),
            ),
            anchors = ReminderDeliveryAnchors(
                oneDayBeforeEvaluatedThrough = siteToday.minusDays(1),
            ),
            referenceDate = siteToday,
            boundaryZone = johannesburg,
        )
        assertTrue(stillEligibleLater.deliverOneDayBefore)
        assertTrue(stillEligibleLater.audibleWindowOpen)
        assertEquals(
            at("2026-08-04T07:00:00+12:00[Pacific/Auckland]"),
            reminderStartForSignedDate(
                referenceDate = siteToday,
                reminderTime = LocalTime.of(7, 0),
                deviceZone = ZoneId.of("Pacific/Auckland"),
                boundaryZone = johannesburg,
            ),
        )
    }

    @Test
    fun `extreme eastbound boundary is silent until valid phone alert time`() {
        val siteToday = LocalDate.parse("2026-08-03")
        val siteZone = ZoneId.of("Pacific/Honolulu")
        val deviceZone = ZoneId.of("Pacific/Kiritimati")
        val settings = ParticipantNotificationSettings(
            sevenDaysBeforeEnabled = true,
            oneDayBeforeEnabled = true,
        )
        val occurrences = listOf(
            occurrence("assignment:tomorrow", siteToday.plusDays(1)),
            occurrence("assignment:seven", siteToday.plusDays(7)),
        )
        val atBoundary = freshReminderDeliveryPlan(
            now = at("2026-08-04T00:02:00+14:00[Pacific/Kiritimati]"),
            settings = settings,
            occurrences = occurrences,
            anchors = ReminderDeliveryAnchors(),
            referenceDate = siteToday,
            startOfWeek = siteToday,
            endOfWeek = siteToday.plusDays(6),
            boundaryZone = siteZone,
        )

        assertEquals(
            at("2026-08-04T07:00:00+14:00[Pacific/Kiritimati]"),
            reminderStartForSignedDate(
                referenceDate = siteToday,
                reminderTime = LocalTime.of(7, 0),
                deviceZone = deviceZone,
                boundaryZone = siteZone,
            ),
        )
        assertFalse(atBoundary.deliverSevenDaysBefore)
        assertFalse(atBoundary.deliverOneDayBefore)
        assertFalse(atBoundary.deliverDaily)
        assertFalse(atBoundary.deliverWeekly)
        assertFalse(atBoundary.shouldNotify)
        assertFalse(atBoundary.audibleWindowOpen)
        assertNull(
            reminderAudibleKind(
                basePlan = atBoundary,
                suppressAlert = false,
                suppressLegacyPairAlert = false,
            ),
        )

        val atPhoneReminder = freshReminderDeliveryPlan(
            now = at("2026-08-04T07:02:00+14:00[Pacific/Kiritimati]"),
            settings = settings,
            occurrences = occurrences,
            anchors = ReminderDeliveryAnchors(
                sevenDaysBeforeEvaluatedThrough = siteToday.minusDays(1),
                oneDayBeforeEvaluatedThrough = siteToday.minusDays(1),
            ),
            referenceDate = siteToday,
            startOfWeek = siteToday,
            endOfWeek = siteToday.plusDays(6),
            boundaryZone = siteZone,
        )

        assertTrue(atPhoneReminder.deliverSevenDaysBefore)
        assertTrue(atPhoneReminder.deliverOneDayBefore)
        assertTrue(atPhoneReminder.audibleWindowOpen)
        assertEquals(
            ParticipantReminderKind.ONE_DAY_BEFORE,
            reminderAudibleKind(
                basePlan = atPhoneReminder,
                suppressAlert = false,
                suppressLegacyPairAlert = false,
            ),
        )
    }

    @Test
    fun `signed DST day with no labelled phone target falls back to site start`() {
        val siteToday = LocalDate.parse("2026-11-01")
        val siteStartOnPhone =
            at("2026-10-31T08:00:00-07:00[America/Los_Angeles]")
        val plan = freshReminderDeliveryPlan(
            // Tokyo's 1 November ends at Los Angeles 07:00 on 1 November
            // after fall-back. The labelled LA 07:00 target is the exclusive
            // site end, so every exact kind must use the valid site start.
            now = siteStartOnPhone.plusMinutes(2),
            settings = allReminderSettings(),
            occurrences = listOf(
                occurrence("assignment:today", siteToday),
                occurrence("assignment:tomorrow", siteToday.plusDays(1)),
                occurrence("assignment:seven", siteToday.plusDays(7)),
            ),
            anchors = ReminderDeliveryAnchors(),
            referenceDate = siteToday,
            startOfWeek = siteToday,
            endOfWeek = siteToday.plusDays(6),
            boundaryZone = ZoneId.of("Asia/Tokyo"),
        )

        assertEquals(
            siteStartOnPhone,
            reminderStartForSignedDate(
                referenceDate = siteToday,
                reminderTime = LocalTime.of(7, 0),
                deviceZone = ZoneId.of("America/Los_Angeles"),
                boundaryZone = ZoneId.of("Asia/Tokyo"),
            ),
        )
        assertTrue(plan.deliverSevenDaysBefore)
        assertTrue(plan.deliverOneDayBefore)
        assertTrue(plan.deliverDaily)
        assertTrue(plan.deliverWeekly)
        assertTrue(plan.audibleWindowOpen)
    }

    @Test
    fun `ambiguous phone reminder selects the valid offset inside signed day`() {
        assertEquals(
            at("2026-11-01T01:30:00-05:00[America/New_York]"),
            reminderStartForSignedDate(
                referenceDate = LocalDate.parse("2026-11-01"),
                reminderTime = LocalTime.of(1, 30),
                deviceZone = ZoneId.of("America/New_York"),
                boundaryZone = ZoneId.of("America/Belize"),
            ),
        )
    }

    @Test
    fun `westbound signed day uses reminder on previous phone date`() {
        val siteToday = LocalDate.parse("2026-08-03")
        val deviceZone = ZoneId.of("America/Los_Angeles")
        val siteZone = ZoneId.of("Pacific/Kiritimati")
        val settings = allReminderSettings()
        val occurrences = listOf(
            occurrence("assignment:today", siteToday),
            occurrence("assignment:tomorrow", siteToday.plusDays(1)),
            occurrence("assignment:seven", siteToday.plusDays(7)),
        )
        val beforeTarget = freshReminderDeliveryPlan(
            now = at("2026-08-02T03:02:00-07:00[America/Los_Angeles]"),
            settings = settings,
            occurrences = occurrences,
            anchors = ReminderDeliveryAnchors(),
            referenceDate = siteToday,
            startOfWeek = siteToday,
            endOfWeek = siteToday.plusDays(6),
            boundaryZone = siteZone,
        )

        assertEquals(
            at("2026-08-02T07:00:00-07:00[America/Los_Angeles]"),
            reminderStartForSignedDate(
                referenceDate = siteToday,
                reminderTime = LocalTime.of(7, 0),
                deviceZone = deviceZone,
                boundaryZone = siteZone,
            ),
        )
        assertFalse(beforeTarget.shouldNotify)
        assertFalse(beforeTarget.audibleWindowOpen)

        val atTarget = freshReminderDeliveryPlan(
            now = at("2026-08-02T07:02:00-07:00[America/Los_Angeles]"),
            settings = settings,
            occurrences = occurrences,
            anchors = ReminderDeliveryAnchors(
                sevenDaysBeforeEvaluatedThrough = siteToday.minusDays(1),
                oneDayBeforeEvaluatedThrough = siteToday.minusDays(1),
            ),
            referenceDate = siteToday,
            startOfWeek = siteToday,
            endOfWeek = siteToday.plusDays(6),
            boundaryZone = siteZone,
        )
        assertTrue(atTarget.deliverSevenDaysBefore)
        assertTrue(atTarget.deliverOneDayBefore)
        assertTrue(atTarget.deliverDaily)
        assertTrue(atTarget.deliverWeekly)
        assertTrue(atTarget.audibleWindowOpen)
    }

    @Test
    fun `missed congregation date is caught up silently after device DST change`() {
        val siteToday = LocalDate.parse("2026-11-02")
        val previouslyProcessed = LocalDate.parse("2026-10-31")
        val plan = freshReminderDeliveryPlan(
            // Consecutive 07:00 Los Angeles checks map from Tokyo 31 October
            // to 2 November across fall-back, skipping 1 November entirely.
            now = at("2026-11-01T07:05:00-08:00[America/Los_Angeles]"),
            settings = ParticipantNotificationSettings(
                sevenDaysBeforeEnabled = true,
                oneDayBeforeEnabled = true,
            ),
            occurrences = listOf(
                occurrence("assignment:today", siteToday),
                occurrence("assignment:seven", siteToday.plusDays(6)),
                occurrence("assignment:current-seven", siteToday.plusDays(7)),
            ),
            anchors = ReminderDeliveryAnchors(
                sevenDaysBeforeEvaluationStart = previouslyProcessed,
                sevenDaysBeforeEvaluatedThrough = previouslyProcessed,
                sevenDaysBeforeEvaluationReferenceDate = previouslyProcessed,
                oneDayBeforeEvaluationStart = previouslyProcessed,
                oneDayBeforeEvaluatedThrough = previouslyProcessed,
                oneDayBeforeEvaluationReferenceDate = previouslyProcessed,
            ),
            referenceDate = siteToday,
            boundaryZone = ZoneId.of("Asia/Tokyo"),
        )

        assertTrue(plan.deliverSevenDaysBefore)
        assertTrue(plan.deliverOneDayBefore)
        assertEquals(2, plan.sevenDaysBeforeCount)
        assertEquals(1, plan.oneDayBeforeCount)
        assertTrue(plan.sevenDaysBeforeIsCatchUp)
        assertTrue(plan.oneDayBeforeIsCatchUp)
        assertEquals(
            ParticipantReminderKind.SEVEN_DAYS_BEFORE,
            reminderAudibleKind(
                basePlan = plan,
                suppressAlert = false,
                suppressLegacyPairAlert = false,
            ),
        )
        assertEquals(LocalDate.parse("2026-11-01"), plan.sevenDaysBeforeEvaluationStart)
        assertEquals(siteToday, plan.sevenDaysBeforeEvaluatedThrough)
    }

    @Test
    fun `catch up content remains represented when the current day gate opens`() {
        val siteToday = LocalDate.parse("2026-08-03")
        val settings = ParticipantNotificationSettings(sevenDaysBeforeEnabled = true)
        val occurrences = listOf(
            occurrence("assignment:missed", siteToday.plusDays(6)),
            occurrence("assignment:current", siteToday.plusDays(7)),
        )
        val beforeGate = freshReminderDeliveryPlan(
            now = at("2026-08-03T06:00:00-04:00[America/New_York]"),
            settings = settings,
            occurrences = occurrences,
            anchors = ReminderDeliveryAnchors(
                sevenDaysBeforeEvaluationStart = siteToday.minusDays(2),
                sevenDaysBeforeEvaluatedThrough = siteToday.minusDays(2),
                sevenDaysBeforeEvaluationReferenceDate = siteToday.minusDays(2),
            ),
            referenceDate = siteToday,
            boundaryZone = ZoneId.of("Africa/Johannesburg"),
        )
        assertEquals(1, beforeGate.sevenDaysBeforeCount)
        assertEquals(siteToday.minusDays(1), beforeGate.sevenDaysBeforeEvaluatedThrough)

        val afterGate = freshReminderDeliveryPlan(
            now = at("2026-08-03T07:05:00-04:00[America/New_York]"),
            settings = settings,
            occurrences = occurrences,
            anchors = ReminderDeliveryAnchors(
                sevenDaysBeforeDate = beforeGate.sevenDaysBeforeEvaluatedThrough,
                sevenDaysBeforeDigest = beforeGate.sevenDaysBeforeDigest,
                sevenDaysBeforeEvaluationStart = beforeGate.sevenDaysBeforeEvaluationStart,
                sevenDaysBeforeEvaluatedThrough = beforeGate.sevenDaysBeforeEvaluatedThrough,
                sevenDaysBeforeEvaluationReferenceDate =
                    beforeGate.sevenDaysBeforeEvaluationReferenceDate,
            ),
            referenceDate = siteToday,
            boundaryZone = ZoneId.of("Africa/Johannesburg"),
        )

        assertEquals(2, afterGate.sevenDaysBeforeCount)
        assertEquals(siteToday.minusDays(1), afterGate.sevenDaysBeforeEvaluationStart)
        assertEquals(siteToday, afterGate.sevenDaysBeforeEvaluatedThrough)
        assertTrue(afterGate.sevenDaysBeforeIsCatchUp)
        assertTrue(afterGate.sevenDaysBeforeHasCurrentTrigger)
        assertTrue(afterGate.deliverSevenDaysBefore)
        assertEquals(
            ParticipantReminderKind.SEVEN_DAYS_BEFORE,
            reminderAudibleKind(
                basePlan = afterGate,
                suppressAlert = false,
                suppressLegacyPairAlert = false,
            ),
        )
    }

    @Test
    fun `unchanged catch up content is not reposted when current gate opens`() {
        val siteToday = LocalDate.parse("2026-08-03")
        val settings = ParticipantNotificationSettings(sevenDaysBeforeEnabled = true)
        val occurrence = occurrence("assignment:missed", siteToday.plusDays(6))
        val beforeGate = freshReminderDeliveryPlan(
            now = at("2026-08-03T06:00:00-04:00[America/New_York]"),
            settings = settings,
            occurrences = listOf(occurrence),
            anchors = ReminderDeliveryAnchors(
                sevenDaysBeforeEvaluationStart = siteToday.minusDays(2),
                sevenDaysBeforeEvaluatedThrough = siteToday.minusDays(2),
                sevenDaysBeforeEvaluationReferenceDate = siteToday.minusDays(2),
            ),
            referenceDate = siteToday,
            boundaryZone = ZoneId.of("Africa/Johannesburg"),
        )
        assertTrue(beforeGate.deliverSevenDaysBefore)

        val afterGate = freshReminderDeliveryPlan(
            now = at("2026-08-03T07:05:00-04:00[America/New_York]"),
            settings = settings,
            occurrences = listOf(occurrence),
            anchors = ReminderDeliveryAnchors(
                sevenDaysBeforeDate = beforeGate.sevenDaysBeforeEvaluatedThrough,
                sevenDaysBeforeDigest = beforeGate.sevenDaysBeforeDigest,
                sevenDaysBeforeEvaluationStart = beforeGate.sevenDaysBeforeEvaluationStart,
                sevenDaysBeforeEvaluatedThrough = beforeGate.sevenDaysBeforeEvaluatedThrough,
                sevenDaysBeforeEvaluationReferenceDate =
                    beforeGate.sevenDaysBeforeEvaluationReferenceDate,
            ),
            referenceDate = siteToday,
            boundaryZone = ZoneId.of("Africa/Johannesburg"),
        )

        assertFalse(afterGate.deliverSevenDaysBefore)
        assertEquals(siteToday, afterGate.sevenDaysBeforeEvaluatedThrough)
        assertEquals(beforeGate.sevenDaysBeforeDigest, afterGate.sevenDaysBeforeDigest)
    }

    @Test
    fun `empty missed date does not silence a current exact reminder`() {
        val siteToday = LocalDate.parse("2026-08-03")
        val plan = freshReminderDeliveryPlan(
            now = at("2026-08-03T07:05:00+02:00[Africa/Johannesburg]"),
            settings = ParticipantNotificationSettings(sevenDaysBeforeEnabled = true),
            occurrences = listOf(
                occurrence("assignment:current", siteToday.plusDays(7)),
            ),
            anchors = ReminderDeliveryAnchors(
                sevenDaysBeforeEvaluationStart = siteToday.minusDays(2),
                sevenDaysBeforeEvaluatedThrough = siteToday.minusDays(2),
                sevenDaysBeforeEvaluationReferenceDate = siteToday.minusDays(2),
            ),
            referenceDate = siteToday,
            boundaryZone = ZoneId.of("Africa/Johannesburg"),
        )

        assertEquals(1, plan.sevenDaysBeforeCount)
        assertFalse(plan.sevenDaysBeforeIsCatchUp)
        assertEquals(
            ParticipantReminderKind.SEVEN_DAYS_BEFORE,
            reminderAudibleKind(
                basePlan = plan,
                suppressAlert = false,
                suppressLegacyPairAlert = false,
            ),
        )
    }

    @Test
    fun `blank stable ids never enter counts or delivery digests`() {
        val today = LocalDate.parse("2026-08-03")
        val valid = occurrence("assignment:valid", today.plusDays(7))
        val withInvalidIds = freshReminderDeliveryPlan(
            now = at("2026-08-03T07:05:00+02:00[Africa/Johannesburg]"),
            settings = ParticipantNotificationSettings(sevenDaysBeforeEnabled = true),
            occurrences = listOf(
                occurrence("", today.plusDays(7)),
                occurrence("   ", today.plusDays(7)),
                valid,
            ),
            anchors = ReminderDeliveryAnchors(),
            referenceDate = today,
            boundaryZone = ZoneId.of("Africa/Johannesburg"),
        )

        assertEquals(1, withInvalidIds.sevenDaysBeforeCount)
        assertEquals(
            occurrenceDigest(listOf(valid)),
            withInvalidIds.sevenDaysBeforeDigest,
        )
    }

    @Test
    fun `response that crosses signed site midnight cannot publish stale reminders`() {
        val staleSiteDate = LocalDate.parse("2026-08-03")

        val result = buildSignedReminderDeliveryPlan(
            // This is 00:00 on 4 August in Johannesburg, after the signed
            // 3 August response stopped being current.
            now = at("2026-08-04T08:00:00+10:00[Australia/Sydney]"),
            settings = allReminderSettings(),
            occurrences = listOf(
                occurrence("assignment:today", staleSiteDate),
                occurrence("assignment:tomorrow", staleSiteDate.plusDays(1)),
                occurrence("assignment:seven", staleSiteDate.plusDays(7)),
            ),
            anchors = ReminderDeliveryAnchors(),
            referenceDate = staleSiteDate,
            startOfWeek = staleSiteDate,
            endOfWeek = staleSiteDate.plusDays(6),
            boundaryZone = ZoneId.of("Africa/Johannesburg"),
            exactLeadTimesAvailable = true,
        )

        assertEquals(SignedReminderDeliveryPlan.Stale, result)
    }

    @Test
    fun `duplicate occurrence keys count only once`() {
        val now = at("2026-08-03T08:00:00+02:00[Africa/Johannesburg]")
        val duplicate = occurrence("meeting:a", now.toLocalDate())

        val plan = freshReminderDeliveryPlan(
            now = now,
            settings = enabledSettings(),
            occurrences = listOf(duplicate, duplicate),
            anchors = ReminderDeliveryAnchors(),
        )

        assertEquals(1, plan.dailyCount)
        assertEquals(1, plan.weeklyCount)
    }

    @Test
    fun `digest is deterministic order independent and assignment sensitive`() {
        val date = LocalDate.parse("2026-08-03")
        val first = occurrenceDigest(
            listOf(occurrence("meeting:a", date), occurrence("service:b", date.plusDays(1))),
        )
        val reordered = occurrenceDigest(
            listOf(occurrence("service:b", date.plusDays(1)), occurrence("meeting:a", date)),
        )
        val changed = occurrenceDigest(
            listOf(occurrence("meeting:c", date), occurrence("service:b", date.plusDays(1))),
        )

        assertEquals(first, reordered)
        assertNotEquals(first, changed)
        assertTrue(Regex("[0-9a-f]{64}").matches(first))
    }

    @Test
    fun `digest changes when an assignment moves to another date`() {
        val date = LocalDate.parse("2026-08-03")

        val before = occurrenceDigest(
            listOf(ReminderOccurrenceKey("meeting:a", date)),
        )
        val after = occurrenceDigest(
            listOf(ReminderOccurrenceKey("meeting:a", date.plusDays(1))),
        )

        assertNotEquals(before, after)
    }

    @Test
    fun `session binding digest is stable and never contains the device id`() {
        val deviceId = "123e4567-e89b-12d3-a456-426614174000"

        val first = sessionDigest(deviceId)
        val repeated = sessionDigest(deviceId)
        val other = sessionDigest("223e4567-e89b-12d3-a456-426614174000")

        assertEquals(first, repeated)
        assertNotEquals(first, other)
        assertFalse(first.contains(deviceId))
        assertTrue(Regex("[0-9a-f]{64}").matches(first))
    }

    @Test
    fun `server reference date controls today and week buckets`() {
        val nowOnTravellingDevice =
            at("2026-08-04T07:30:00+10:00[Australia/Sydney]")
        val congregationToday = LocalDate.parse("2026-08-03")
        val congregationZone = ZoneId.of("Africa/Johannesburg")

        val plan = freshReminderDeliveryPlan(
            now = nowOnTravellingDevice,
            settings = enabledSettings(),
            occurrences = listOf(
                occurrence("meeting:site-today", congregationToday),
                occurrence("service:site-week", congregationToday.plusDays(2)),
            ),
            anchors = ReminderDeliveryAnchors(),
            referenceDate = congregationToday,
            startOfWeek = congregationToday,
            endOfWeek = LocalDate.parse("2026-08-09"),
            boundaryZone = congregationZone,
        )

        assertTrue(plan.deliverDaily)
        assertTrue(plan.deliverWeekly)
        assertEquals(1, plan.dailyCount)
        assertEquals(2, plan.weeklyCount)
        assertEquals(Duration.ofMinutes(30).toMillis(), plan.dailyTimeoutMillis)
        assertEquals(
            Duration.ofDays(6).plusMinutes(30).toMillis(),
            plan.weeklyTimeoutMillis,
        )
    }

    @Test
    fun `signed reference date selects exact seven day one day today and week buckets`() {
        val signedMonday = LocalDate.parse("2026-08-03")
        val signedSunday = signedMonday.plusDays(6)
        val nowOnTravellingDevice =
            at("2026-08-04T07:30:00+10:00[Australia/Sydney]")
        val today = occurrence("assignment:today", signedMonday)
        val tomorrow = occurrence("assignment:tomorrow", signedMonday.plusDays(1))
        val laterThisWeek = occurrence("assignment:later", signedMonday.plusDays(4))
        val inSevenDays = occurrence("assignment:seven", signedMonday.plusDays(7))
        val outsideExactBuckets = occurrence("assignment:eight", signedMonday.plusDays(8))

        val plan = freshReminderDeliveryPlan(
            now = nowOnTravellingDevice,
            settings = allReminderSettings(),
            occurrences = listOf(
                outsideExactBuckets,
                inSevenDays,
                laterThisWeek,
                tomorrow,
                today,
            ),
            anchors = ReminderDeliveryAnchors(),
            referenceDate = signedMonday,
            startOfWeek = signedMonday,
            endOfWeek = signedSunday,
            boundaryZone = ZoneId.of("Africa/Johannesburg"),
        )

        assertEquals(1, plan.sevenDaysBeforeCount)
        assertEquals(1, plan.oneDayBeforeCount)
        assertEquals(1, plan.dailyCount)
        assertEquals(3, plan.weeklyCount)
        assertEquals(occurrenceDigest(listOf(inSevenDays)), plan.sevenDaysBeforeDigest)
        assertEquals(occurrenceDigest(listOf(tomorrow)), plan.oneDayBeforeDigest)
        assertEquals(occurrenceDigest(listOf(today)), plan.dailyDigest)
        assertEquals(
            occurrenceDigest(listOf(today, tomorrow, laterThisWeek)),
            plan.weeklyDigest,
        )
        assertTrue(plan.deliverSevenDaysBefore)
        assertTrue(plan.deliverOneDayBefore)
        assertTrue(plan.deliverDaily)
        assertTrue(plan.deliverWeekly)
    }

    @Test
    fun `missing exact lead metadata suppresses lead alerts but preserves today and week`() {
        val signedMonday = LocalDate.parse("2026-08-03")
        val today = occurrence("assignment:today", signedMonday)
        val tomorrow = occurrence("assignment:tomorrow", signedMonday.plusDays(1))
        val laterThisWeek = occurrence("assignment:later", signedMonday.plusDays(3))
        val inSevenDays = occurrence("assignment:seven", signedMonday.plusDays(7))

        val plan = freshReminderDeliveryPlan(
            now = at("2026-08-03T07:30:00+02:00[Africa/Johannesburg]"),
            settings = allReminderSettings(),
            occurrences = listOf(today, tomorrow, laterThisWeek, inSevenDays),
            anchors = ReminderDeliveryAnchors(),
            referenceDate = signedMonday,
            startOfWeek = signedMonday,
            endOfWeek = signedMonday.plusDays(6),
            exactLeadTimesAvailable = false,
        )

        assertEquals(0, plan.sevenDaysBeforeCount)
        assertEquals(0, plan.oneDayBeforeCount)
        assertNull(plan.sevenDaysBeforeDigest)
        assertNull(plan.oneDayBeforeDigest)
        assertFalse(plan.exactLeadContentKnown)
        assertFalse(plan.reconcileSevenDaysBefore)
        assertFalse(plan.reconcileOneDayBefore)
        assertFalse(plan.deliverSevenDaysBefore)
        assertFalse(plan.deliverOneDayBefore)
        assertEquals(1, plan.dailyCount)
        assertEquals(3, plan.weeklyCount)
        assertEquals(occurrenceDigest(listOf(today)), plan.dailyDigest)
        assertEquals(
            occurrenceDigest(listOf(today, tomorrow, laterThisWeek)),
            plan.weeklyDigest,
        )
        assertTrue(plan.deliverDaily)
        assertTrue(plan.deliverWeekly)
    }

    @Test
    fun `four reminder anchors suppress only their own delivery kind`() {
        val monday = LocalDate.parse("2026-08-03")
        val occurrences = listOf(
            occurrence("assignment:today", monday),
            occurrence("assignment:tomorrow", monday.plusDays(1)),
            occurrence("assignment:seven", monday.plusDays(7)),
        )
        val now = at("2026-08-03T07:30:00+02:00[Africa/Johannesburg]")
        val first = freshReminderDeliveryPlan(
            now = now,
            settings = allReminderSettings(),
            occurrences = occurrences,
            anchors = ReminderDeliveryAnchors(),
            referenceDate = monday,
            startOfWeek = monday,
            endOfWeek = monday.plusDays(6),
        )

        fun planWithOnly(anchors: ReminderDeliveryAnchors) = freshReminderDeliveryPlan(
            now = now.plusMinutes(5),
            settings = allReminderSettings(),
            occurrences = occurrences,
            anchors = anchors,
            referenceDate = monday,
            startOfWeek = monday,
            endOfWeek = monday.plusDays(6),
        )

        val onlySevenDayAnchorSatisfied = planWithOnly(
            ReminderDeliveryAnchors(
                sevenDaysBeforeDate = monday,
                sevenDaysBeforeDigest = first.sevenDaysBeforeDigest,
            ),
        )
        assertFalse(onlySevenDayAnchorSatisfied.deliverSevenDaysBefore)
        assertTrue(onlySevenDayAnchorSatisfied.deliverOneDayBefore)
        assertTrue(onlySevenDayAnchorSatisfied.deliverDaily)
        assertTrue(onlySevenDayAnchorSatisfied.deliverWeekly)

        val onlyOneDayAnchorSatisfied = planWithOnly(
            ReminderDeliveryAnchors(
                oneDayBeforeDate = monday,
                oneDayBeforeDigest = first.oneDayBeforeDigest,
            ),
        )
        assertTrue(onlyOneDayAnchorSatisfied.deliverSevenDaysBefore)
        assertFalse(onlyOneDayAnchorSatisfied.deliverOneDayBefore)
        assertTrue(onlyOneDayAnchorSatisfied.deliverDaily)
        assertTrue(onlyOneDayAnchorSatisfied.deliverWeekly)

        val onlyDailyAnchorSatisfied = planWithOnly(
            ReminderDeliveryAnchors(
                dailyDate = monday,
                dailyDigest = first.dailyDigest,
            ),
        )
        assertTrue(onlyDailyAnchorSatisfied.deliverSevenDaysBefore)
        assertTrue(onlyDailyAnchorSatisfied.deliverOneDayBefore)
        assertFalse(onlyDailyAnchorSatisfied.deliverDaily)
        assertTrue(onlyDailyAnchorSatisfied.deliverWeekly)

        val onlyWeeklyAnchorSatisfied = planWithOnly(
            ReminderDeliveryAnchors(
                weeklyWeekStart = monday,
                weeklyReferenceDate = monday,
                weeklyDigest = first.weeklyDigest,
                weeklyVisibleDigest = first.weeklyVisibleDigest,
                weeklyCount = first.weeklyCount,
                weeklyProjections = first.weeklyProjections,
            ),
        )
        assertTrue(onlyWeeklyAnchorSatisfied.deliverSevenDaysBefore)
        assertTrue(onlyWeeklyAnchorSatisfied.deliverOneDayBefore)
        assertTrue(onlyWeeklyAnchorSatisfied.deliverDaily)
        assertFalse(onlyWeeklyAnchorSatisfied.deliverWeekly)
    }

    @Test
    fun `lead reminders expire at the next signed site midnight`() {
        val signedToday = LocalDate.parse("2026-08-03")
        val plan = freshReminderDeliveryPlan(
            now = at("2026-08-04T07:30:00+10:00[Australia/Sydney]"),
            settings = ParticipantNotificationSettings(
                sevenDaysBeforeEnabled = true,
                oneDayBeforeEnabled = true,
            ),
            occurrences = listOf(
                occurrence("assignment:tomorrow", signedToday.plusDays(1)),
                occurrence("assignment:seven", signedToday.plusDays(7)),
            ),
            anchors = ReminderDeliveryAnchors(),
            referenceDate = signedToday,
            boundaryZone = ZoneId.of("Africa/Johannesburg"),
        )

        val untilNextSiteMidnight = Duration.ofMinutes(30).toMillis()
        assertTrue(plan.deliverSevenDaysBefore)
        assertTrue(plan.deliverOneDayBefore)
        assertEquals(untilNextSiteMidnight, plan.sevenDaysBeforeTimeoutMillis)
        assertEquals(untilNextSiteMidnight, plan.oneDayBeforeTimeoutMillis)
    }

    @Test
    fun `Monday reminders expire at the next local day and week boundaries`() {
        val monday = LocalDate.parse("2026-08-03")
        val zone = ZoneId.of("Africa/Johannesburg")
        val plan = freshReminderDeliveryPlan(
            now = at("2026-08-03T07:30:00+02:00[Africa/Johannesburg]"),
            settings = enabledSettings(),
            occurrences = listOf(occurrence("meeting:monday", monday)),
            anchors = ReminderDeliveryAnchors(),
            referenceDate = monday,
            startOfWeek = monday,
            endOfWeek = monday.plusDays(6),
            boundaryZone = zone,
        )

        assertEquals(
            Duration.ofHours(16).plusMinutes(30).toMillis(),
            plan.dailyTimeoutMillis,
        )
        assertEquals(
            Duration.ofDays(6).plusHours(16).plusMinutes(30).toMillis(),
            plan.weeklyTimeoutMillis,
        )
    }

    @Test
    fun `Sunday reminders expire together at the next week boundary`() {
        val monday = LocalDate.parse("2026-08-03")
        val sunday = monday.plusDays(6)
        val zone = ZoneId.of("Africa/Johannesburg")
        val plan = freshReminderDeliveryPlan(
            now = at("2026-08-09T07:30:00+02:00[Africa/Johannesburg]"),
            settings = enabledSettings(),
            occurrences = listOf(occurrence("meeting:sunday", sunday)),
            anchors = ReminderDeliveryAnchors(),
            referenceDate = sunday,
            startOfWeek = monday,
            endOfWeek = sunday,
            boundaryZone = zone,
        )
        val untilMonday = Duration.ofHours(16).plusMinutes(30).toMillis()

        assertEquals(untilMonday, plan.dailyTimeoutMillis)
        assertEquals(untilMonday, plan.weeklyTimeoutMillis)
    }

    @Test
    fun `late reminders expire at midnight rather than receiving a fixed lifetime`() {
        val thursday = LocalDate.parse("2026-08-06")
        val zone = ZoneId.of("Africa/Johannesburg")
        val plan = freshReminderDeliveryPlan(
            now = at("2026-08-06T12:59:00+02:00[Africa/Johannesburg]"),
            settings = ParticipantNotificationSettings(dailyEnabled = true),
            occurrences = listOf(occurrence("meeting:late", thursday)),
            anchors = ReminderDeliveryAnchors(),
            referenceDate = thursday,
            boundaryZone = zone,
        )

        assertTrue(plan.deliverDaily)
        assertEquals(
            Duration.ofHours(11).plusMinutes(1).toMillis(),
            plan.dailyTimeoutMillis,
        )
    }

    @Test
    fun `week boundary timeout follows elapsed time across DST zones`() {
        val newYork = ZoneId.of("America/New_York")
        val berlin = ZoneId.of("Europe/Berlin")

        assertEquals(
            Duration.ofDays(6).plusHours(15).plusMinutes(30).toMillis(),
            timeoutUntilDateBoundaryMillis(
                now = at("2026-03-02T07:30:00-05:00[America/New_York]"),
                boundaryDate = LocalDate.parse("2026-03-09"),
                boundaryZone = newYork,
            ),
        )
        assertEquals(
            Duration.ofDays(6).plusHours(17).plusMinutes(30).toMillis(),
            timeoutUntilDateBoundaryMillis(
                now = at("2026-10-19T07:30:00+02:00[Europe/Berlin]"),
                boundaryDate = LocalDate.parse("2026-10-26"),
                boundaryZone = berlin,
            ),
        )
    }

    @Test
    fun `expired boundaries retain a nonzero platform timeout`() {
        assertEquals(
            MIN_NOTIFICATION_TIMEOUT_MILLIS,
            timeoutUntilDateBoundaryMillis(
                now = at("2026-08-04T00:00:00+02:00[Africa/Johannesburg]"),
                boundaryDate = LocalDate.parse("2026-08-04"),
                boundaryZone = ZoneId.of("Africa/Johannesburg"),
            ),
        )
    }

    @Test
    fun `signed site timezone is preferred with a safe legacy fallback`() {
        val fallback = ZoneId.of("Australia/Sydney")

        assertEquals(
            ZoneId.of("Africa/Johannesburg"),
            notificationBoundaryZone("Africa/Johannesburg", fallback),
        )
        assertEquals(fallback, notificationBoundaryZone(null, fallback))
        assertEquals(fallback, notificationBoundaryZone("not/a-zone", fallback))
    }

    @Test
    fun `complete server week keeps digest stable as days pass`() {
        val monday = LocalDate.parse("2026-08-03")
        val sunday = monday.plusDays(6)
        val friday = occurrence("service:friday", monday.plusDays(4))
        val completeWeek = listOf(
            occurrence("meeting:monday", monday),
            friday,
        )
        val first = freshReminderDeliveryPlan(
            now = at("2026-08-03T07:30:00+02:00[Africa/Johannesburg]"),
            settings = ParticipantNotificationSettings(weeklyEnabled = true),
            occurrences = completeWeek,
            anchors = ReminderDeliveryAnchors(),
            referenceDate = monday,
            startOfWeek = monday,
            endOfWeek = sunday,
        )

        val fridayProjection = WeeklyReminderProjection(
            digest = occurrenceDigest(listOf(friday)),
            count = 1,
        )
        val emptyProjection = WeeklyReminderProjection(
            digest = occurrenceDigest(emptyList()),
            count = 0,
        )
        assertEquals(
            mapOf(
                monday.plusDays(1) to fridayProjection,
                monday.plusDays(2) to fridayProjection,
                monday.plusDays(3) to fridayProjection,
                monday.plusDays(4) to fridayProjection,
                monday.plusDays(5) to emptyProjection,
                sunday to emptyProjection,
            ),
            first.weeklyProjections,
        )

        val later = freshReminderDeliveryPlan(
            now = at("2026-08-05T07:30:00+02:00[Africa/Johannesburg]"),
            settings = ParticipantNotificationSettings(weeklyEnabled = true),
            occurrences = completeWeek,
            anchors = ReminderDeliveryAnchors(
                weeklyWeekStart = monday,
                weeklyReferenceDate = monday,
                weeklyDigest = first.weeklyDigest,
                weeklyVisibleDigest = first.weeklyVisibleDigest,
                weeklyCount = first.weeklyCount,
                weeklyProjections = first.weeklyProjections,
            ),
            referenceDate = monday.plusDays(2),
            startOfWeek = monday,
            endOfWeek = sunday,
        )

        assertTrue(later.deliverWeekly)
        assertTrue(later.weeklyRepresentationOnlyRefresh)
        assertNull(
            reminderAudibleKind(
                basePlan = later,
                suppressAlert = false,
                suppressLegacyPairAlert = false,
            ),
        )
        assertEquals(1, later.weeklyCount)
        assertEquals(first.weeklyDigest, later.weeklyDigest)
        assertFalse(first.weeklyVisibleDigest == later.weeklyVisibleDigest)
        assertEquals(
            Duration.ofDays(4).plusHours(16).plusMinutes(30).toMillis(),
            later.weeklyTimeoutMillis,
        )
    }

    @Test
    fun `changing only a past assignment does not replay weekly reminder`() {
        val monday = LocalDate.parse("2026-08-03")
        val wednesday = monday.plusDays(2)
        val sunday = monday.plusDays(6)
        val today = occurrence("meeting:wednesday", wednesday)
        val future = occurrence("service:friday", monday.plusDays(4))
        val first = freshReminderDeliveryPlan(
            now = at("2026-08-05T07:30:00+02:00[Africa/Johannesburg]"),
            settings = ParticipantNotificationSettings(weeklyEnabled = true),
            occurrences = listOf(
                occurrence("meeting:monday", monday),
                today,
                future,
            ),
            anchors = ReminderDeliveryAnchors(),
            referenceDate = wednesday,
            startOfWeek = monday,
            endOfWeek = sunday,
        )

        val afterPastCancellation = freshReminderDeliveryPlan(
            now = at("2026-08-05T08:00:00+02:00[Africa/Johannesburg]"),
            settings = ParticipantNotificationSettings(weeklyEnabled = true),
            occurrences = listOf(today, future),
            anchors = ReminderDeliveryAnchors(
                weeklyWeekStart = monday,
                weeklyReferenceDate = wednesday,
                weeklyDigest = first.weeklyDigest,
                weeklyVisibleDigest = first.weeklyVisibleDigest,
                weeklyCount = first.weeklyCount,
                weeklyProjections = first.weeklyProjections,
            ),
            referenceDate = wednesday,
            startOfWeek = monday,
            endOfWeek = sunday,
        )

        assertFalse(afterPastCancellation.deliverWeekly)
        assertFalse(afterPastCancellation.shouldNotify)
        assertTrue(afterPastCancellation.reconcileWeeklyState)
        assertFalse(first.weeklyDigest == afterPastCancellation.weeklyDigest)
        assertEquals(
            first.weeklyVisibleDigest,
            afterPastCancellation.weeklyVisibleDigest,
        )
        assertNull(
            reminderAudibleKind(
                basePlan = afterPastCancellation,
                suppressAlert = false,
                suppressLegacyPairAlert = false,
            ),
        )

        val afterPersistedCancellationAndDateAging = freshReminderDeliveryPlan(
            now = at("2026-08-06T07:30:00+02:00[Africa/Johannesburg]"),
            settings = ParticipantNotificationSettings(weeklyEnabled = true),
            occurrences = listOf(today, future),
            anchors = ReminderDeliveryAnchors(
                weeklyWeekStart = monday,
                weeklyReferenceDate = wednesday,
                weeklyDigest = afterPastCancellation.weeklyDigest,
                weeklyVisibleDigest = afterPastCancellation.weeklyVisibleDigest,
                weeklyCount = afterPastCancellation.weeklyCount,
                weeklyProjections = afterPastCancellation.weeklyProjections,
            ),
            referenceDate = wednesday.plusDays(1),
            startOfWeek = monday,
            endOfWeek = sunday,
        )

        assertTrue(afterPersistedCancellationAndDateAging.deliverWeekly)
        assertTrue(
            afterPersistedCancellationAndDateAging.weeklyRepresentationOnlyRefresh,
        )
        assertNull(
            reminderAudibleKind(
                basePlan = afterPersistedCancellationAndDateAging,
                suppressAlert = false,
                suppressLegacyPairAlert = false,
            ),
        )
    }

    @Test
    fun `past cancellations after skipped site days stay silent`() {
        val monday = LocalDate.parse("2026-08-03")
        val sunday = monday.plusDays(6)
        val friday = occurrence("service:friday", monday.plusDays(4))
        val first = freshReminderDeliveryPlan(
            now = at("2026-08-03T07:30:00+02:00[Africa/Johannesburg]"),
            settings = ParticipantNotificationSettings(weeklyEnabled = true),
            occurrences = listOf(
                occurrence("meeting:monday", monday),
                occurrence("service:tuesday", monday.plusDays(1)),
                friday,
            ),
            anchors = ReminderDeliveryAnchors(),
            referenceDate = monday,
            startOfWeek = monday,
            endOfWeek = sunday,
        )

        val delayedRefresh = freshReminderDeliveryPlan(
            now = at("2026-08-05T07:30:00+02:00[Africa/Johannesburg]"),
            settings = ParticipantNotificationSettings(weeklyEnabled = true),
            occurrences = listOf(friday),
            anchors = ReminderDeliveryAnchors(
                weeklyWeekStart = monday,
                weeklyReferenceDate = monday,
                weeklyDigest = first.weeklyDigest,
                weeklyVisibleDigest = first.weeklyVisibleDigest,
                weeklyCount = first.weeklyCount,
                weeklyProjections = first.weeklyProjections,
            ),
            referenceDate = monday.plusDays(2),
            startOfWeek = monday,
            endOfWeek = sunday,
        )

        assertTrue(delayedRefresh.deliverWeekly)
        assertTrue(delayedRefresh.weeklyRepresentationOnlyRefresh)
        assertNull(
            reminderAudibleKind(
                basePlan = delayedRefresh,
                suppressAlert = false,
                suppressLegacyPairAlert = false,
            ),
        )
    }

    @Test
    fun `future swap first observed after skipped site days still alerts`() {
        val monday = LocalDate.parse("2026-08-03")
        val sunday = monday.plusDays(6)
        val first = freshReminderDeliveryPlan(
            now = at("2026-08-03T07:30:00+02:00[Africa/Johannesburg]"),
            settings = ParticipantNotificationSettings(weeklyEnabled = true),
            occurrences = listOf(
                occurrence("service:original", monday.plusDays(4)),
            ),
            anchors = ReminderDeliveryAnchors(),
            referenceDate = monday,
            startOfWeek = monday,
            endOfWeek = sunday,
        )

        val changed = freshReminderDeliveryPlan(
            now = at("2026-08-05T07:30:00+02:00[Africa/Johannesburg]"),
            settings = ParticipantNotificationSettings(weeklyEnabled = true),
            occurrences = listOf(
                occurrence("service:replacement", monday.plusDays(4)),
            ),
            anchors = ReminderDeliveryAnchors(
                weeklyWeekStart = monday,
                weeklyReferenceDate = monday,
                weeklyDigest = first.weeklyDigest,
                weeklyVisibleDigest = first.weeklyVisibleDigest,
                weeklyCount = first.weeklyCount,
                weeklyProjections = first.weeklyProjections,
            ),
            referenceDate = monday.plusDays(2),
            startOfWeek = monday,
            endOfWeek = sunday,
        )

        assertTrue(changed.deliverWeekly)
        assertFalse(changed.weeklyRepresentationOnlyRefresh)
        assertEquals(
            ParticipantReminderKind.WEEKLY_OVERVIEW,
            reminderAudibleKind(
                basePlan = changed,
                suppressAlert = false,
                suppressLegacyPairAlert = false,
            ),
        )
    }

    @Test
    fun `same count future assignment change still alerts weekly reminder`() {
        val monday = LocalDate.parse("2026-08-03")
        val wednesday = monday.plusDays(2)
        val sunday = monday.plusDays(6)
        val first = freshReminderDeliveryPlan(
            now = at("2026-08-05T07:30:00+02:00[Africa/Johannesburg]"),
            settings = ParticipantNotificationSettings(weeklyEnabled = true),
            occurrences = listOf(
                occurrence("service:original", monday.plusDays(4)),
            ),
            anchors = ReminderDeliveryAnchors(),
            referenceDate = wednesday,
            startOfWeek = monday,
            endOfWeek = sunday,
        )

        val changed = freshReminderDeliveryPlan(
            now = at("2026-08-05T08:00:00+02:00[Africa/Johannesburg]"),
            settings = ParticipantNotificationSettings(weeklyEnabled = true),
            occurrences = listOf(
                occurrence("service:replacement", monday.plusDays(4)),
            ),
            anchors = ReminderDeliveryAnchors(
                weeklyWeekStart = monday,
                weeklyReferenceDate = wednesday,
                weeklyDigest = first.weeklyDigest,
                weeklyVisibleDigest = first.weeklyVisibleDigest,
                weeklyCount = first.weeklyCount,
                weeklyProjections = first.weeklyProjections,
            ),
            referenceDate = wednesday,
            startOfWeek = monday,
            endOfWeek = sunday,
        )

        assertTrue(changed.deliverWeekly)
        assertFalse(changed.weeklyRepresentationOnlyRefresh)
        assertEquals(
            ParticipantReminderKind.WEEKLY_OVERVIEW,
            reminderAudibleKind(
                basePlan = changed,
                suppressAlert = false,
                suppressLegacyPairAlert = false,
            ),
        )
    }

    @Test
    fun `legacy weekly anchor seeds visible digest without another alert`() {
        val monday = LocalDate.parse("2026-08-03")
        val occurrences = listOf(
            occurrence("service:friday", monday.plusDays(4)),
        )
        val fullDigest = occurrenceDigest(occurrences)
        val plan = freshReminderDeliveryPlan(
            now = at("2026-08-03T08:00:00+02:00[Africa/Johannesburg]"),
            settings = ParticipantNotificationSettings(weeklyEnabled = true),
            occurrences = occurrences,
            anchors = ReminderDeliveryAnchors(
                weeklyWeekStart = monday,
                weeklyDigest = fullDigest,
                weeklyCount = 1,
            ),
            referenceDate = monday,
            startOfWeek = monday,
            endOfWeek = monday.plusDays(6),
        )

        assertTrue(plan.deliverWeekly)
        assertTrue(plan.weeklyRepresentationOnlyRefresh)
        assertEquals(fullDigest, plan.weeklyVisibleDigest)
        assertNull(
            reminderAudibleKind(
                basePlan = plan,
                suppressAlert = false,
                suppressLegacyPairAlert = false,
            ),
        )
    }

    @Test
    fun `weekly reminder counts only assignments still visible in overview`() {
        val monday = LocalDate.parse("2026-08-03")
        val wednesday = monday.plusDays(2)
        val sunday = monday.plusDays(6)
        val completeWeek = listOf(
            occurrence("meeting:monday", monday),
            occurrence("service:friday", monday.plusDays(4)),
        )

        val plan = freshReminderDeliveryPlan(
            now = at("2026-08-05T07:30:00+02:00[Africa/Johannesburg]"),
            settings = ParticipantNotificationSettings(weeklyEnabled = true),
            occurrences = completeWeek,
            anchors = ReminderDeliveryAnchors(),
            referenceDate = wednesday,
            startOfWeek = monday,
            endOfWeek = sunday,
        )

        assertTrue(plan.deliverWeekly)
        assertEquals(1, plan.weeklyCount)
        assertEquals(occurrenceDigest(completeWeek), plan.weeklyDigest)
        assertEquals(
            occurrenceDigest(listOf(completeWeek.last())),
            plan.weeklyVisibleDigest,
        )
    }

    @Test
    fun `weekly reminder is cleared when only past assignments remain`() {
        val monday = LocalDate.parse("2026-08-03")
        val wednesday = monday.plusDays(2)
        val sunday = monday.plusDays(6)

        val plan = freshReminderDeliveryPlan(
            now = at("2026-08-05T07:30:00+02:00[Africa/Johannesburg]"),
            settings = ParticipantNotificationSettings(weeklyEnabled = true),
            occurrences = listOf(occurrence("meeting:monday", monday)),
            anchors = ReminderDeliveryAnchors(),
            referenceDate = wednesday,
            startOfWeek = monday,
            endOfWeek = sunday,
        )

        assertFalse(plan.deliverWeekly)
        assertFalse(plan.shouldNotify)
        assertEquals(0, plan.weeklyCount)
        assertEquals(
            occurrenceDigest(listOf(occurrence("meeting:monday", monday))),
            plan.weeklyDigest,
        )
    }

    @Test
    fun `next reminder uses local wall time across daylight saving change`() {
        val zone = ZoneId.of("America/New_York")
        val beforeSpringForward = ZonedDateTime.of(
            2026,
            3,
            7,
            8,
            0,
            0,
            0,
            zone,
        )

        val delay = delayUntilNextReminder(beforeSpringForward, LocalTime.of(7, 0))

        assertEquals(Duration.ofHours(22), delay)
    }

    @Test
    fun `verified boundary chain wakes before a DST lengthened device day`() {
        val now = at("2026-10-31T07:00:00-07:00[America/Los_Angeles]")
        val nextTokyoMidnight = at("2026-11-01T00:00:00+09:00[Asia/Tokyo]")

        assertEquals(
            Duration.ofHours(1).plusMinutes(
                ParticipantNotificationWorkScheduler.SITE_BOUNDARY_GRACE_MINUTES,
            ),
            delayUntilVerifiedSiteBoundary(
                now = now,
                nextSiteBoundary = nextTokyoMidnight,
            ),
        )
        assertEquals(
            Duration.ofHours(25),
            delayUntilNextReminder(now, LocalTime.of(7, 0)),
        )
    }

    @Test
    fun `locked administrator checks retry only while the alert window is open`() {
        val reminderTime = LocalTime.of(7, 0)
        val retry = Duration.ofMinutes(UNLOCK_RETRY_INTERVAL_MINUTES)

        // The 07:00 check found the phone locked: retry until it is unlocked.
        assertEquals(
            retry,
            delayUntilUnlockRetry(at("2026-10-08T07:00:00+02:00[Africa/Johannesburg]"), reminderTime),
        )
        // WorkManager may start a moment early after a clock adjustment.
        assertEquals(
            retry,
            delayUntilUnlockRetry(at("2026-10-08T06:59:59+02:00[Africa/Johannesburg]"), reminderTime),
        )
        assertEquals(
            retry,
            delayUntilUnlockRetry(at("2026-10-08T12:44:00+02:00[Africa/Johannesburg]"), reminderTime),
        )
        // The window closes at 13:00; the next daily check covers the rest.
        assertNull(
            delayUntilUnlockRetry(at("2026-10-08T12:45:00+02:00[Africa/Johannesburg]"), reminderTime),
        )
        // A locked site-midnight check must not poll through the night.
        assertNull(
            delayUntilUnlockRetry(at("2026-10-08T00:02:00+02:00[Africa/Johannesburg]"), reminderTime),
        )
    }

    @Test
    fun `locked administrator retries follow a late evening window past midnight`() {
        val reminderTime = LocalTime.of(22, 30)

        assertEquals(
            Duration.ofMinutes(UNLOCK_RETRY_INTERVAL_MINUTES),
            delayUntilUnlockRetry(at("2026-10-09T01:00:00+02:00[Africa/Johannesburg]"), reminderTime),
        )
        assertNull(
            delayUntilUnlockRetry(at("2026-10-09T04:20:00+02:00[Africa/Johannesburg]"), reminderTime),
        )
        assertNull(
            delayUntilUnlockRetry(at("2026-10-09T21:00:00+02:00[Africa/Johannesburg]"), reminderTime),
        )
    }

    @Test
    fun `deep links accept only exact internal destinations`() {
        assertEquals(
            ParticipantNotificationDestination.TODAY,
            ParticipantNotificationDeepLink.parse(ParticipantNotificationDeepLink.TODAY_URI),
        )
        assertEquals(
            ParticipantNotificationDestination.WEEK,
            ParticipantNotificationDeepLink.parse(ParticipantNotificationDeepLink.WEEK_URI),
        )
        listOf(
            null,
            "",
            "https://my-assignments/today",
            "congregation-assistant://other/today",
            "congregation-assistant://user@my-assignments/today",
            "congregation-assistant://my-assignments/today?assignment=secret",
            "congregation-assistant://my-assignments/week#fragment",
            "congregation-assistant://my-assignments/today/extra",
        ).forEach { candidate ->
            assertNull(ParticipantNotificationDeepLink.parse(candidate))
        }
    }

    private fun enabledSettings(): ParticipantNotificationSettings =
        ParticipantNotificationSettings(dailyEnabled = true, weeklyEnabled = true)

    private fun allReminderSettings(): ParticipantNotificationSettings =
        ParticipantNotificationSettings(
            sevenDaysBeforeEnabled = true,
            oneDayBeforeEnabled = true,
            dailyEnabled = true,
            weeklyEnabled = true,
        )

    private fun occurrence(id: String, date: LocalDate): ReminderOccurrenceKey =
        ReminderOccurrenceKey(id, date)

    private fun freshReminderDeliveryPlan(
        now: ZonedDateTime,
        settings: ParticipantNotificationSettings,
        occurrences: List<ReminderOccurrenceKey>,
        anchors: ReminderDeliveryAnchors,
        referenceDate: LocalDate = now.toLocalDate(),
        startOfWeek: LocalDate = referenceDate.with(
            java.time.temporal.TemporalAdjusters.previousOrSame(java.time.DayOfWeek.MONDAY),
        ),
        endOfWeek: LocalDate = referenceDate.with(
            java.time.temporal.TemporalAdjusters.nextOrSame(java.time.DayOfWeek.SUNDAY),
        ),
        boundaryZone: ZoneId = now.zone,
        exactLeadTimesAvailable: Boolean = true,
    ): ReminderDeliveryPlan = buildReminderDeliveryPlan(
        now = now,
        settings = settings,
        occurrences = occurrences,
        anchors = anchors,
        exactLeadTimesAvailable = exactLeadTimesAvailable,
        referenceDate = referenceDate,
        startOfWeek = startOfWeek,
        endOfWeek = endOfWeek,
        boundaryZone = boundaryZone,
    )

    private fun at(value: String): ZonedDateTime = ZonedDateTime.parse(value)
}

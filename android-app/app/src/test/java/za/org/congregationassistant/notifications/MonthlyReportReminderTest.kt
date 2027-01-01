package za.org.congregationassistant.notifications

import java.nio.file.Files
import java.time.Duration
import java.time.LocalDate
import java.time.ZoneId
import java.time.ZonedDateTime
import org.junit.Assert.assertEquals
import org.junit.Assert.assertFalse
import org.junit.Assert.assertNull
import org.junit.Assert.assertTrue
import org.junit.Test
import za.org.congregationassistant.data.JsonCodec
import za.org.congregationassistant.data.MeetingsContractHarness
import za.org.congregationassistant.data.ReportReminderSchedule
import za.org.congregationassistant.data.SelfReport
import za.org.congregationassistant.data.SelfReportMonth
import za.org.congregationassistant.data.SelfReportOverview
import za.org.congregationassistant.data.SelfReportPerson
import za.org.congregationassistant.data.SecureSessionStoreCacheTest

class MonthlyReportReminderTest {

    private val zone: ZoneId = ZoneId.of("UTC")

    private fun dueOverview(
        selfSubmitted: Boolean = false,
        delegateSubmitted: Boolean = true,
        includeDelegate: Boolean = false,
    ): SelfReportOverview {
        val sampleReport = SelfReport(
            sharedInMinistry = true,
            bibleStudies = 0,
            auxiliaryPioneer = false,
            hours = null,
            remarks = null,
            sentBy = "you",
            locked = false,
        )
        val people = buildList {
            add(
                SelfReportPerson(
                    participantId = "p-self",
                    displayName = "Publisher",
                    isSelf = true,
                    pioneerStatus = "none",
                    isContinuousAuxiliary = false,
                    months = listOf(
                        SelfReportMonth(
                            month = 3,
                            year = 2026,
                            report = if (selfSubmitted) sampleReport else null,
                            due = true,
                            dueFrom = LocalDate.of(2026, 4, 1),
                        ),
                    ),
                ),
            )
            if (includeDelegate) {
                add(
                    SelfReportPerson(
                        participantId = "p-family",
                        displayName = "Family Member",
                        isSelf = false,
                        pioneerStatus = "none",
                        isContinuousAuxiliary = false,
                        months = listOf(
                            SelfReportMonth(
                                month = 3,
                                year = 2026,
                                report = if (delegateSubmitted) sampleReport else null,
                                due = true,
                                dueFrom = LocalDate.of(2026, 4, 1),
                            ),
                        ),
                    ),
                )
            }
        }
        return SelfReportOverview(
            people = people,
            reminderSchedule = ReportReminderSchedule(enabled = true, days = listOf(1, 8, 15), hour = 19),
        )
    }

    @Test
    fun evaluateNotifiesOnMilestoneDayAtConfiguredHourAndDeduplicates() {
        val config = MonthlyReportReminderConfig(days = listOf(1, 8, 15), hour = 19)
        val now = ZonedDateTime.of(2026, 4, 8, 19, 0, 0, 0, zone)

        val decision = evaluateMonthlyReportReminder(
            now = now,
            enabled = true,
            config = config,
            overview = dueOverview(selfSubmitted = false),
            lastDeliveredKey = null,
        )
        assertTrue(decision.shouldNotify)
        assertFalse(decision.shouldCancelExisting)
        assertEquals("2026-03:08", decision.milestoneKey)

        val duplicate = evaluateMonthlyReportReminder(
            now = now,
            enabled = true,
            config = config,
            overview = dueOverview(selfSubmitted = false),
            lastDeliveredKey = "2026-03:08",
        )
        assertFalse(duplicate.shouldNotify)
        assertFalse(duplicate.shouldCancelExisting)
        assertEquals("2026-03:08", duplicate.milestoneKey)
    }

    @Test
    fun evaluateSuppressesAndCancelsWhenDisabledOrAllDueReportsSubmitted() {
        val config = MonthlyReportReminderConfig(days = listOf(1, 8, 15), hour = 19)
        val now = ZonedDateTime.of(2026, 4, 8, 19, 0, 0, 0, zone)

        val disabled = evaluateMonthlyReportReminder(
            now = now,
            enabled = false,
            config = config,
            overview = dueOverview(selfSubmitted = false),
            lastDeliveredKey = null,
        )
        assertFalse(disabled.shouldNotify)
        assertTrue(disabled.shouldCancelExisting)

        val submitted = evaluateMonthlyReportReminder(
            now = now,
            enabled = true,
            config = config,
            overview = dueOverview(selfSubmitted = true),
            lastDeliveredKey = null,
        )
        assertFalse(submitted.shouldNotify)
        assertTrue(submitted.shouldCancelExisting)
    }

    @Test
    fun evaluateNotifiesForUnsubmittedDelegateReportWhenOwnReportIsSubmitted() {
        val config = MonthlyReportReminderConfig(days = listOf(1, 8, 15), hour = 19)
        val now = ZonedDateTime.of(2026, 4, 15, 19, 30, 0, 0, zone)

        val decision = evaluateMonthlyReportReminder(
            now = now,
            enabled = true,
            config = config,
            overview = dueOverview(
                selfSubmitted = true,
                delegateSubmitted = false,
                includeDelegate = true,
            ),
            lastDeliveredKey = "2026-03:08",
        )
        assertTrue(decision.shouldNotify)
        assertEquals("2026-03:15", decision.milestoneKey)
    }

    @Test
    fun evaluateRespectsMilestoneDayAndDaytimeDeliveryWindow() {
        val config = MonthlyReportReminderConfig(days = listOf(1, 8, 15), hour = 19)
        val overview = dueOverview(selfSubmitted = false)

        // Before configured hour
        assertFalse(
            evaluateMonthlyReportReminder(
                now = ZonedDateTime.of(2026, 4, 8, 18, 59, 0, 0, zone),
                enabled = true,
                config = config,
                overview = overview,
                lastDeliveredKey = null,
            ).shouldNotify,
        )

        // Past daytime window (21:00)
        assertFalse(
            evaluateMonthlyReportReminder(
                now = ZonedDateTime.of(2026, 4, 8, 21, 0, 0, 0, zone),
                enabled = true,
                config = config,
                overview = overview,
                lastDeliveredKey = null,
            ).shouldNotify,
        )

        // Before the month's first reminder day: nothing is owed yet.
        val early = evaluateMonthlyReportReminder(
            now = ZonedDateTime.of(2026, 4, 7, 19, 0, 0, 0, zone),
            enabled = true,
            config = MonthlyReportReminderConfig(days = listOf(8, 15), hour = 19),
            overview = overview,
            lastDeliveredKey = null,
        )
        assertFalse(early.shouldNotify)
        assertFalse(early.catchUpPending)
        assertNull(early.reminderDayKey)

        // The day after a reminder day that was shown: nothing more.
        val shown = evaluateMonthlyReportReminder(
            now = ZonedDateTime.of(2026, 4, 9, 19, 0, 0, 0, zone),
            enabled = true,
            config = config,
            overview = overview,
            lastDeliveredKey = "2026-03:08",
            handledDayKey = "2026-04:08",
        )
        assertFalse(shown.shouldNotify)
        assertFalse(shown.catchUpPending)
    }

    private val catchUpConfig = MonthlyReportReminderConfig(days = listOf(1, 8, 15), hour = 19)

    private fun evaluateAt(
        day: Int,
        hour: Int,
        minute: Int = 0,
        overview: SelfReportOverview = dueOverview(),
        lastDeliveredKey: String? = null,
        handledDayKey: String? = null,
    ) = evaluateMonthlyReportReminder(
        now = ZonedDateTime.of(2026, 4, day, hour, minute, 0, 0, zone),
        enabled = true,
        config = catchUpConfig,
        overview = overview,
        lastDeliveredKey = lastDeliveredKey,
        handledDayKey = handledDayKey,
    )

    @Test
    fun aMissedReminderDayIsCaughtUpOnAFollowingDayInsideTheHours() {
        // The 8th's check only ran after 20:59 (late, offline, locked, notifications off).
        val late = evaluateAt(day = 8, hour = 21, minute = 30, lastDeliveredKey = "2026-03:01", handledDayKey = "2026-04:01")
        assertFalse(late.shouldNotify)
        assertFalse(late.shouldCancelExisting)
        assertFalse(late.settled)
        assertTrue(late.catchUpPending)

        // Never at night or before the congregation's hour: it stays owed.
        for ((hour, minute) in listOf(0 to 5, 6 to 0, 18 to 59, 21 to 0, 23 to 59)) {
            val waiting = evaluateAt(day = 9, hour = hour, minute = minute, lastDeliveredKey = "2026-03:01", handledDayKey = "2026-04:01")
            assertFalse("$hour:$minute", waiting.shouldNotify)
            assertTrue("$hour:$minute", waiting.catchUpPending)
        }

        // The next day, from the congregation's hour to 20:59: shown, as the 8th's reminder.
        for ((day, hour, minute) in listOf(Triple(9, 19, 0), Triple(9, 20, 59), Triple(12, 19, 30), Triple(14, 20, 0))) {
            val caughtUp = evaluateAt(day = day, hour = hour, minute = minute, lastDeliveredKey = "2026-03:01", handledDayKey = "2026-04:01")
            assertTrue("$day $hour:$minute", caughtUp.shouldNotify)
            assertFalse(caughtUp.catchUpPending)
            assertEquals("2026-03:08", caughtUp.milestoneKey)
            assertEquals("2026-04:08", caughtUp.reminderDayKey)
        }
    }

    @Test
    fun aReminderDayIsNeverShownTwice() {
        // Shown on the day: the days after it show nothing, at any hour.
        for (day in 8..14) {
            for (hour in listOf(7, 19, 20, 22)) {
                val again = evaluateAt(day = day, hour = hour, lastDeliveredKey = "2026-03:08", handledDayKey = "2026-04:08")
                assertFalse("$day $hour", again.shouldNotify)
                assertFalse("$day $hour", again.catchUpPending)
                assertTrue("$day $hour", again.settled)
            }
        }
        // Caught up on the 10th: the 11th shows nothing either.
        assertFalse(evaluateAt(day = 11, hour = 19, lastDeliveredKey = "2026-03:08", handledDayKey = "2026-04:08").shouldNotify)
        // The finished day alone is enough (Android's notifications were turned off and on
        // again, which forgets the shown key), and so is the shown key alone (a reminder
        // shown by the version before this one, which stored no finished day).
        assertFalse(evaluateAt(day = 9, hour = 19, lastDeliveredKey = null, handledDayKey = "2026-04:08").shouldNotify)
        val upgraded = evaluateAt(day = 8, hour = 20, lastDeliveredKey = "2026-03:08", handledDayKey = null)
        assertFalse(upgraded.shouldNotify)
        assertTrue(upgraded.settled)
        assertEquals("2026-04:08", upgraded.reminderDayKey)
    }

    @Test
    fun noCatchUpOnceTheReportWasSentOrTheCongregationSwitchedRemindersOff() {
        val sent = evaluateAt(day = 9, hour = 19, overview = dueOverview(selfSubmitted = true))
        assertFalse(sent.shouldNotify)
        assertFalse(sent.catchUpPending)
        assertTrue(sent.shouldCancelExisting)
        // The day is finished: the phone does not ask again every evening.
        assertTrue(sent.settled)
        assertEquals("2026-04:08", sent.reminderDayKey)

        val due = dueOverview()
        for (schedule in listOf(null, due.reminderSchedule?.copy(enabled = false))) {
            val off = evaluateAt(day = 9, hour = 19, overview = due.copy(reminderSchedule = schedule))
            assertFalse(off.shouldNotify)
            assertFalse(off.catchUpPending)
            assertTrue(off.shouldCancelExisting)
            assertTrue(off.settled)
        }
    }

    @Test
    fun aMissedDayIsDroppedOnceTheNextReminderDayHasCome() {
        // The 8th was never shown. On the 15th only the 15th counts, and once it is shown
        // nothing is left to catch up.
        val next = evaluateAt(day = 15, hour = 19, lastDeliveredKey = "2026-03:01", handledDayKey = "2026-04:01")
        assertTrue(next.shouldNotify)
        assertEquals("2026-03:15", next.milestoneKey)
        assertEquals("2026-04:15", next.reminderDayKey)
        for (day in 15..30) {
            val after = evaluateAt(day = day, hour = 19, lastDeliveredKey = "2026-03:15", handledDayKey = "2026-04:15")
            assertFalse("$day", after.shouldNotify)
            assertFalse("$day", after.catchUpPending)
        }
        // A new month starts clean: before its first reminder day nothing is owed for the old one.
        val config = MonthlyReportReminderConfig(days = listOf(8, 15), hour = 19)
        val newMonth = evaluateMonthlyReportReminder(
            now = ZonedDateTime.of(2026, 5, 3, 19, 0, 0, 0, zone),
            enabled = true,
            config = config,
            overview = dueOverview(),
            lastDeliveredKey = "2026-03:08",
            handledDayKey = "2026-04:08",
        )
        assertFalse(newMonth.shouldNotify)
        assertFalse(newMonth.catchUpPending)
    }

    @Test
    fun theReminderDayThatCountsIsTheLatestOneThatHasCome() {
        fun at(day: Int) = currentReportReminderDay(ZonedDateTime.of(2026, 4, day, 12, 0, 0, 0, zone), catchUpConfig)
        assertEquals(1, at(1))
        assertEquals(1, at(7))
        assertEquals(8, at(8))
        assertEquals(8, at(14))
        assertEquals(15, at(15))
        assertEquals(15, at(30))
        assertNull(currentReportReminderDay(ZonedDateTime.of(2026, 4, 7, 12, 0, 0, 0, zone), MonthlyReportReminderConfig(listOf(8), 19)))
        assertEquals("2026-04:08", formatReportReminderDayKey(ZonedDateTime.of(2026, 4, 11, 12, 0, 0, 0, zone), 8))

        val now = ZonedDateTime.of(2026, 4, 11, 12, 0, 0, 0, zone)
        assertTrue(reportReminderDayOpen(now, catchUpConfig, handledDayKey = null))
        assertTrue(reportReminderDayOpen(now, catchUpConfig, handledDayKey = "2026-04:01"))
        assertTrue(reportReminderDayOpen(now, catchUpConfig, handledDayKey = "2026-03:08"))
        assertFalse(reportReminderDayOpen(now, catchUpConfig, handledDayKey = "2026-04:08"))
    }

    @Test
    fun anUnfinishedReminderDayIsTriedAgainWhenTheHoursNextOpenOnceADay() {
        fun delay(day: Int, hour: Int, minute: Int = 0, pending: Boolean = true) = delayUntilNextReportReminderCheck(
            ZonedDateTime.of(2026, 4, day, hour, minute, 0, 0, zone),
            catchUpConfig,
            catchUpPending = pending,
        )
        // Ran late on the 8th: tomorrow at the congregation's hour, not the 15th.
        assertEquals(Duration.ofHours(21).plusMinutes(30), delay(8, 21, 30))
        assertEquals(Duration.ofDays(6).plusHours(21).plusMinutes(30), delay(8, 21, 30, pending = false))
        // Ran in the small hours of the 9th (the network came back): this evening.
        assertEquals(Duration.ofHours(16), delay(9, 3))
        // Failed inside the hours: tomorrow, never at once.
        assertEquals(Duration.ofHours(23).plusMinutes(30), delay(9, 19, 30))
        assertEquals(Duration.ofDays(1), delay(9, 19))
        // The next reminder day comes first when it is sooner.
        assertEquals(Duration.ofHours(22), delay(14, 21))
        // The last evening of the month still plans the next month's first day.
        assertEquals(Duration.ofHours(23), delay(30, 20))
    }

    @Test
    fun reportsTheAppJustReadSayWhetherAReminderIsStillOwed() {
        val now = ZonedDateTime.of(2026, 4, 9, 12, 0, 0, 0, zone)
        val due = dueOverview()
        assertTrue(reportReminderOwed(now, catchUpConfig, due, handledDayKey = "2026-04:01"))
        assertFalse(reportReminderOwed(now, catchUpConfig, due, handledDayKey = "2026-04:08"))
        assertFalse(reportReminderOwed(now, catchUpConfig, dueOverview(selfSubmitted = true), handledDayKey = null))
        assertFalse(reportReminderOwed(now, catchUpConfig, due.copy(reminderSchedule = null), handledDayKey = null))
        assertFalse(
            reportReminderOwed(now, catchUpConfig, due.copy(reminderSchedule = due.reminderSchedule?.copy(enabled = false)), null),
        )
    }

    @Test
    fun aCheckRecordsAReminderOnlyOnceItIsShownAndOtherwiseLeavesTheDayOwed() {
        val owed = evaluateAt(day = 9, hour = 19)
        assertTrue(owed.shouldNotify)

        // Shown and stored together: the day is finished.
        val stored = preferences()
        assertFalse(
            finishReportReminderCheck(
                decision = owed,
                show = { true },
                recordShown = stored::recordReportReminderShown,
                recordHandled = stored::recordReportReminderHandledDay,
            ),
        )
        assertEquals("2026-03:08", stored.lastReportReminderKey())
        assertEquals("2026-04:08", stored.reportReminderHandledDayKey())
        // So the next check has nothing more to do for it.
        val again = evaluateAt(
            day = 9,
            hour = 20,
            lastDeliveredKey = stored.lastReportReminderKey(),
            handledDayKey = stored.reportReminderHandledDayKey(),
        )
        assertFalse(again.shouldNotify)
        assertFalse(finishReportReminderCheck(again, { error("not shown twice") }, { _, _ -> error("not stored twice") }, { }))

        // Android did not take the notification: nothing is stored and the day stays owed.
        val unshown = preferences()
        var storedCalls = 0
        assertTrue(
            finishReportReminderCheck(
                decision = owed,
                show = { false },
                recordShown = { key, day -> storedCalls++; unshown.recordReportReminderShown(key, day) },
                recordHandled = unshown::recordReportReminderHandledDay,
            ),
        )
        assertEquals(0, storedCalls)
        assertNull(unshown.reportReminderHandledDayKey())
        // Shown but not stored: owed too, so it is never counted as shown by mistake.
        assertTrue(finishReportReminderCheck(owed, { true }, { _, _ -> false }, { }))

        // Nothing owed (the report was sent): the day is finished without showing anything.
        val sent = evaluateAt(day = 9, hour = 19, overview = dueOverview(selfSubmitted = true))
        val quiet = preferences()
        assertFalse(
            finishReportReminderCheck(
                decision = sent,
                show = { error("nothing to show") },
                recordShown = { _, _ -> error("nothing to store") },
                recordHandled = quiet::recordReportReminderHandledDay,
            ),
        )
        assertEquals("2026-04:08", quiet.reportReminderHandledDayKey())
        assertNull(quiet.lastReportReminderKey())

        // Owed but outside the hours: nothing is shown or stored, and the catch-up is planned.
        val late = evaluateAt(day = 8, hour = 21, minute = 30)
        val waiting = preferences()
        assertTrue(
            finishReportReminderCheck(
                decision = late,
                show = { error("not at night") },
                recordShown = { _, _ -> error("not at night") },
                recordHandled = waiting::recordReportReminderHandledDay,
            ),
        )
        assertNull(waiting.reportReminderHandledDayKey())

        // Before the month's first reminder day there is nothing to do or to plan.
        val early = evaluateMonthlyReportReminder(
            now = ZonedDateTime.of(2026, 4, 3, 19, 0, 0, 0, zone),
            enabled = true,
            config = MonthlyReportReminderConfig(days = listOf(8, 15), hour = 19),
            overview = dueOverview(),
            lastDeliveredKey = null,
        )
        assertFalse(finishReportReminderCheck(early, { error("no day yet") }, { _, _ -> error("no day yet") }, { error("no day yet") }))
    }

    @Test
    fun turningNotificationsOffInAndroidMovesTheGenerationAndTheReportReminderIsPlannedInTheNewOne() {
        // The normal state: "On the day" and the report reminder are on.
        val stored = preferences()
        assertTrue(stored.updateSettings(ParticipantNotificationSettings(dailyEnabled = true, monthlyReportEnabled = true)))
        val planned = stored.workGeneration()
        val now = ZonedDateTime.of(2026, 4, 9, 12, 0, 0, 0, zone)
        assertEquals(planned, storedReportReminderPlan(stored, now)?.generation)

        // The daily assignment check finds notifications off: the generation moves, so the
        // report reminder's check planned in the old one would do nothing when it runs.
        assertTrue(blockDeliveryMovingGeneration(stored, workerGeneration = planned))
        val moved = stored.workGeneration()
        assertTrue(moved > planned)
        assertFalse(ParticipantNotificationWorkScheduler.ownsCurrentGeneration(planned, moved))
        assertTrue(stored.deliveryBlocked())
        // What the check plans in its place: the same reminder in the new generation, with
        // the 8th, which was not shown, still owed.
        val plan = checkNotNull(storedReportReminderPlan(stored, now))
        assertEquals(moved, plan.generation)
        assertEquals(catchUpConfig, plan.config)
        assertTrue(plan.catchUpPending)
        assertFalse(plan.checkNow)

        // The daily probe that follows runs in the new generation and moves nothing more.
        assertFalse(blockDeliveryMovingGeneration(stored, workerGeneration = moved))
        assertEquals(moved, stored.workGeneration())
        // A worker of the old generation changes nothing either.
        assertFalse(blockDeliveryMovingGeneration(stored, workerGeneration = planned))
        assertEquals(moved, stored.workGeneration())

        // Allowed again: the block is lifted without another move, and inside the hours
        // the owed day is checked at once.
        assertTrue(stored.markDeliveryAvailable())
        assertFalse(stored.deliveryBlocked())
        assertEquals(moved, stored.workGeneration())
        assertTrue(checkNotNull(storedReportReminderPlan(stored, now.withHour(19))).checkNow)

        // With the reminder off there is nothing to plan.
        assertTrue(stored.updateSettings(stored.settings().copy(monthlyReportEnabled = false)))
        assertNull(storedReportReminderPlan(stored, now))
    }

    @Test
    fun aBackgroundCheckSwitchesTheReportReminderOnWithoutEndingItsOwnChain() {
        // Connected before 0.75.2 with "On the day", updated, never opened since.
        val stored = preferences()
        assertTrue(stored.updateSettings(ParticipantNotificationSettings(dailyEnabled = true)))
        val generation = stored.workGeneration()
        assertNull(storedReportReminderPlan(stored, ZonedDateTime.of(2026, 4, 9, 12, 0, 0, 0, zone)))

        assertTrue(stored.applyMonthlyReportDefault(moveGeneration = false))
        assertTrue(stored.settings().monthlyReportEnabled)
        assertTrue(stored.settings().dailyEnabled)
        assertTrue(stored.monthlyReportDefaultDone())
        // The daily check still owns its generation, so it plans its own successor, and
        // the report reminder is planned in that same generation.
        assertEquals(generation, stored.workGeneration())
        val plan = checkNotNull(storedReportReminderPlan(stored, ZonedDateTime.of(2026, 4, 9, 12, 0, 0, 0, zone)))
        assertEquals(generation, plan.generation)

        // Once only, from the worker as from the app, and never over the person's choice.
        assertFalse(stored.applyMonthlyReportDefault(moveGeneration = false))
        assertTrue(stored.updateSettings(stored.settings().copy(monthlyReportEnabled = false)))
        assertFalse(stored.applyMonthlyReportDefault(moveGeneration = false))
        assertFalse(stored.applyMonthlyReportDefault())
        assertFalse(stored.settings().monthlyReportEnabled)
    }

    @Test
    fun theCongregationsDaysAndHourAreStoredFromAnyAnswerOfTheReports() {
        val stored = preferences()
        assertFalse(stored.reportReminderScheduleKnown())
        assertEquals(catchUpConfig, stored.reportReminderConfig())

        // The secretary switched reminders on with other days: any answer stores them.
        val changed = dueOverview().copy(reminderSchedule = ReportReminderSchedule(enabled = true, days = listOf(25, 20), hour = 9))
        assertEquals(MonthlyReportReminderConfig(days = listOf(20, 25), hour = 9), storeReportReminderSchedule(stored, changed))
        assertTrue(stored.reportReminderScheduleKnown())
        assertEquals(MonthlyReportReminderConfig(days = listOf(20, 25), hour = 9), stored.reportReminderConfig())

        // An answer without a schedule keeps what is stored.
        assertEquals(
            MonthlyReportReminderConfig(days = listOf(20, 25), hour = 9),
            storeReportReminderSchedule(stored, dueOverview().copy(reminderSchedule = null)),
        )

        // An older plugin never sends one: the default then counts as read, so the phone
        // does not ask again each time the app comes back.
        val older = preferences()
        assertEquals(catchUpConfig, storeReportReminderSchedule(older, dueOverview().copy(reminderSchedule = null)))
        assertTrue(older.reportReminderScheduleKnown())

        // Disconnecting forgets it with the rest.
        assertTrue(stored.clearAll())
        assertFalse(stored.reportReminderScheduleKnown())
    }

    @Test
    fun comingBackToTheAppAsksTheServerOnlyWhenAReminderMayBeOwed() {
        fun due(day: Int, hour: Int, handled: String?, known: Boolean = true) = reportReminderImmediateCheckDue(
            now = ZonedDateTime.of(2026, 4, day, hour, 0, 0, 0, zone),
            config = catchUpConfig,
            handledDayKey = handled,
            scheduleKnown = known,
        )
        // The day was finished (shown, or nothing owed, or the congregation has reminders off).
        assertFalse(due(9, 19, handled = "2026-04:08"))
        assertFalse(due(9, 10, handled = "2026-04:08"))
        // Not finished, but the hours are closed: the planned check comes when they open.
        assertFalse(due(9, 10, handled = "2026-04:01"))
        assertFalse(due(9, 21, handled = null))
        // Not finished and the hours are open.
        assertTrue(due(9, 19, handled = "2026-04:01"))
        assertTrue(due(8, 20, handled = null))
        // The congregation's days and hour were never read: once, whatever the hour.
        assertTrue(due(9, 10, handled = "2026-04:08", known = false))
    }

    @Test
    fun aPhoneThatIsNotOpenedLearnsAChangedScheduleWithinAWeek() {
        // 16 April: the phone holds days 1, 8, 15 and would wait for 1 May.
        val afterLast = ZonedDateTime.of(2026, 4, 16, 10, 0, 0, 0, zone)
        assertEquals(
            Duration.ofDays(REPORT_REMINDER_MAX_WAIT_DAYS).plusHours(9),
            delayUntilNextReportReminderCheck(afterLast, catchUpConfig),
        )
        // That check (23 April, 19:00) reads days 20 and 25: the 20th is owed and shown then.
        val changed = dueOverview().copy(reminderSchedule = ReportReminderSchedule(enabled = true, days = listOf(20, 25), hour = 19))
        val atCheck = ZonedDateTime.of(2026, 4, 23, 19, 0, 0, 0, zone)
        val decision = evaluateMonthlyReportReminder(
            now = atCheck,
            enabled = true,
            config = MonthlyReportReminderConfig.fromServerSchedule(checkNotNull(changed.reminderSchedule)),
            overview = changed,
            lastDeliveredKey = null,
            handledDayKey = "2026-04:15",
        )
        assertTrue(decision.shouldNotify)
        assertEquals("2026-04:20", decision.reminderDayKey)
        // A reminder day or a catch-up that is sooner is not put off.
        assertEquals(Duration.ofHours(2), delayUntilNextReportReminderCheck(ZonedDateTime.of(2026, 4, 8, 17, 0, 0, 0, zone), catchUpConfig))
        assertEquals(
            Duration.ofHours(9),
            delayUntilNextReportReminderCheck(afterLast, catchUpConfig, catchUpPending = true),
        )
    }

    @Test
    fun delayUntilNextReportReminderCheckAdvancesAcrossMilestonesAndMonths() {
        val config = MonthlyReportReminderConfig(days = listOf(1, 8, 15), hour = 19)

        val beforeFirst = ZonedDateTime.of(2026, 4, 1, 17, 0, 0, 0, zone)
        assertEquals(Duration.ofHours(2), delayUntilNextReportReminderCheck(beforeFirst, config))

        val afterFirst = ZonedDateTime.of(2026, 4, 1, 19, 0, 0, 0, zone)
        assertEquals(Duration.ofDays(7), delayUntilNextReportReminderCheck(afterFirst, config))

        val afterLast = ZonedDateTime.of(2026, 4, 15, 19, 0, 0, 0, zone)
        // 1 May is 16 days off: a check comes after a week, and the one after it plans 1 May.
        assertEquals(Duration.ofDays(7), delayUntilNextReportReminderCheck(afterLast, config))
        assertEquals(
            Duration.ofDays(2),
            delayUntilNextReportReminderCheck(ZonedDateTime.of(2026, 4, 29, 19, 0, 0, 0, zone), config),
        )
    }

    @Test
    fun fromServerScheduleSanitizesDaysAndHour() {
        val sanitized = MonthlyReportReminderConfig.fromServerSchedule(
            ReportReminderSchedule(enabled = true, days = listOf(31, 15, 0, 1, 15), hour = 23),
        )
        assertEquals(listOf(1, 15), sanitized.days)
        assertEquals(20, sanitized.hour)
    }

    @Test
    fun fieldServiceDeepLinkParsesToFieldServiceDestination() {
        assertEquals(
            ParticipantNotificationDestination.FIELD_SERVICE,
            ParticipantNotificationDeepLink.parse(ParticipantNotificationDeepLink.FIELD_SERVICE_URI),
        )
    }

    @Test
    fun jsonCodecParsesOptionalReminderScheduleInSelfReportOverview() {
        val personJson = """
            {
              "participantId": "p-self",
              "displayName": "Publisher",
              "isSelf": true,
              "pioneerStatus": "none",
              "isContinuousAuxiliary": false,
              "reports": [
                {
                  "month": 3,
                  "year": 2026,
                  "due": true,
                  "dueFrom": "2026-04-01",
                  "report": null
                }
              ]
            }
        """.trimIndent()
        val withSchedule = JsonCodec.selfReportOverview(
            """
            {
              "people": [$personJson],
              "reminderSchedule": {
                "enabled": true,
                "days": [1, 8, 15],
                "hour": 19
              }
            }
            """.trimIndent(),
        )
        assertEquals(ReportReminderSchedule(enabled = true, days = listOf(1, 8, 15), hour = 19), withSchedule.reminderSchedule)

        val withoutSchedule = JsonCodec.selfReportOverview("""{"people": [$personJson]}""")
        assertNull(withoutSchedule.reminderSchedule)
    }

    @Test
    fun congregationSwitchOffOrOlderPluginNeverNotifies() {
        val config = MonthlyReportReminderConfig(days = listOf(1, 8, 15), hour = 19)
        val now = ZonedDateTime.of(2026, 4, 8, 19, 0, 0, 0, zone)
        val due = dueOverview()
        for (schedule in listOf(null, due.reminderSchedule?.copy(enabled = false))) {
            val decision = evaluateMonthlyReportReminder(
                now = now,
                enabled = true,
                config = config,
                overview = due.copy(reminderSchedule = schedule),
                lastDeliveredKey = null,
            )
            assertFalse(decision.shouldNotify)
            assertTrue(decision.shouldCancelExisting)
        }
    }

    @Test
    fun lockedPhoneTriesAgainOnlyWhileTodaysWindowIsOpen() {
        val config = MonthlyReportReminderConfig(days = listOf(1, 8, 15), hour = 19)
        fun at(day: Int, hour: Int, minute: Int = 0, handled: String? = "2026-04:01") = delayUntilReportReminderUnlockRetry(
            ZonedDateTime.of(2026, 4, day, hour, minute, 0, 0, zone),
            config,
            handled,
        )

        // As often as the assignment reminders try, so an unlock is noticed soon.
        val retry = Duration.ofMinutes(UNLOCK_RETRY_INTERVAL_MINUTES)
        assertEquals(Duration.ofMinutes(15), retry)
        assertEquals(retry, at(8, 19))
        assertEquals(retry, at(8, 20))
        assertEquals(retry, at(8, 20, 30))
        assertNull(at(8, 20, 45))
        assertNull(at(8, 18))
        // A later day while the 8th is still owed: the same tries, in the same hours.
        assertEquals(retry, at(9, 19))
        assertEquals(retry, at(13, 20, 30))
        assertNull(at(9, 18))
        assertNull(at(9, 20, 45))
        // Nothing owed any more: no tries.
        assertNull(at(8, 19, handled = "2026-04:08"))
        assertNull(at(9, 19, handled = "2026-04:08"))
    }

    @Test
    fun openingTheAppChecksAtOnceWhileTodaysReminderHasNotBeenShown() {
        val config = MonthlyReportReminderConfig(days = listOf(1, 8, 15), hour = 20)
        fun due(day: Int, hour: Int, minute: Int = 0, lastKey: String? = null) = reportReminderCatchUpDue(
            now = ZonedDateTime.of(2026, 4, day, hour, minute, 0, 0, zone),
            config = config,
            handledDayKey = lastKey,
        )

        // Locked at 20:00 and 20:15, opened at 20:10 or 20:40: the check runs now.
        assertTrue(due(8, 20, 10))
        assertTrue(due(8, 20, 40))
        // An earlier day's reminder does not count as today's.
        assertTrue(due(8, 20, 10, lastKey = "2026-04:01"))
        // A later day while the 8th was never finished: opening the app in the hours catches up.
        assertTrue(due(9, 20, 10, lastKey = "2026-04:01"))
        assertTrue(due(14, 20, 59))
        // Finished already, outside the hours, or before the first reminder day: nothing extra.
        assertFalse(due(8, 20, 10, lastKey = "2026-04:08"))
        assertFalse(due(9, 20, 10, lastKey = "2026-04:08"))
        assertFalse(due(8, 19, 59))
        assertFalse(due(8, 21))
        assertFalse(due(9, 21))
        assertFalse(
            reportReminderCatchUpDue(
                now = ZonedDateTime.of(2026, 4, 7, 20, 10, 0, 0, zone),
                config = MonthlyReportReminderConfig(days = listOf(8, 15), hour = 20),
                handledDayKey = null,
            ),
        )
    }

    private fun preferences() = ParticipantNotificationPreferences(SecureSessionStoreCacheTest.InMemorySharedPreferences())

    @Test
    fun aConnectedPhoneGetsTheReportReminderSwitchedOnExactlyOnce() {
        assertTrue(monthlyReportDefaultSwitchesOn(defaultDone = false, currentlyOn = false))
        assertFalse(monthlyReportDefaultSwitchesOn(defaultDone = false, currentlyOn = true))
        assertFalse(monthlyReportDefaultSwitchesOn(defaultDone = true, currentlyOn = false))

        // A phone connected before 0.75.2: the switch was written as off with its other
        // choices, which reads the same as "switched off", so a marker decides.
        val stored = preferences()
        assertTrue(stored.updateSettings(ParticipantNotificationSettings(dailyEnabled = true)))
        assertFalse(stored.settings().monthlyReportEnabled)
        assertFalse(stored.monthlyReportDefaultDone())
        val generation = stored.workGeneration()

        assertTrue(stored.applyMonthlyReportDefault())
        assertTrue(stored.settings().monthlyReportEnabled)
        assertTrue(stored.settings().dailyEnabled)
        assertTrue(stored.monthlyReportDefaultDone())
        // A changed setting takes a new generation, so the reminder's work is planned afresh.
        assertTrue(stored.workGeneration() > generation)

        // The person switches it off: no later run switches it back on.
        assertTrue(stored.updateSettings(stored.settings().copy(monthlyReportEnabled = false)))
        repeat(3) { assertFalse(stored.applyMonthlyReportDefault()) }
        assertFalse(stored.settings().monthlyReportEnabled)
    }

    @Test
    fun aSwitchThePersonChangedBeforeTheDefaultRanIsLeftAlone() {
        // Switched on by hand, then off again, before the default ever ran.
        val stored = preferences()
        assertTrue(stored.updateSettings(ParticipantNotificationSettings(monthlyReportEnabled = true)))
        assertTrue(stored.monthlyReportDefaultDone())
        assertTrue(stored.updateSettings(ParticipantNotificationSettings(monthlyReportEnabled = false)))
        assertFalse(stored.applyMonthlyReportDefault())
        assertFalse(stored.settings().monthlyReportEnabled)

        // A new connection is switched on once; a second run changes nothing.
        val fresh = preferences()
        assertTrue(fresh.applyMonthlyReportDefault())
        val generation = fresh.workGeneration()
        assertFalse(fresh.applyMonthlyReportDefault())
        assertEquals(generation, fresh.workGeneration())

        // Changing another switch is not a choice about this one.
        val other = preferences()
        assertTrue(other.updateSettings(ParticipantNotificationSettings(weeklyEnabled = true)))
        assertFalse(other.monthlyReportDefaultDone())
        assertTrue(other.applyMonthlyReportDefault())

        // Disconnecting forgets it with the rest, so the next connection starts on again.
        assertTrue(fresh.clearAll())
        assertFalse(fresh.monthlyReportDefaultDone())
        assertTrue(fresh.applyMonthlyReportDefault())
    }

    @Test
    fun changingAnotherSwitchFromAnOldScreenKeepsTheReportReminderABackgroundCheckSwitchedOn() {
        // Connected before 0.75.2 with "On the day". The screen reads its switches, then
        // the daily check switches the report reminder on behind it.
        val stored = preferences()
        assertTrue(stored.updateSettings(ParticipantNotificationSettings(dailyEnabled = true)))
        val screen = stored.settings()
        assertFalse(screen.monthlyReportEnabled)
        assertTrue(stored.applyMonthlyReportDefault(moveGeneration = false))

        // The person switches "On the day" off, then moves the time: only what they
        // changed is stored, over what is stored now.
        assertTrue(stored.updateSettings(stored.settings().withReminderChoices(dailyEnabled = false)))
        assertFalse(stored.settings().dailyEnabled)
        assertTrue(stored.settings().monthlyReportEnabled)
        assertTrue(
            stored.updateSettings(stored.settings().withReminderChoices(reminderHour = 18, reminderMinute = 45)),
        )
        assertEquals(18, stored.settings().reminderHour)
        assertEquals(45, stored.settings().reminderMinute)
        assertTrue(stored.settings().monthlyReportEnabled)
        assertTrue(stored.monthlyReportDefaultDone())
        assertTrue(
            checkNotNull(storedReportReminderPlan(stored, ZonedDateTime.of(2026, 4, 9, 12, 0, 0, 0, zone)))
                .generation == stored.workGeneration(),
        )

        // What went wrong before: every switch stored from the screen's old copy switched
        // the report reminder off for good, though the person never touched it.
        val before = preferences()
        assertTrue(before.updateSettings(ParticipantNotificationSettings(dailyEnabled = true)))
        val oldScreen = before.settings()
        assertTrue(before.applyMonthlyReportDefault(moveGeneration = false))
        assertTrue(before.updateSettings(oldScreen.withReminderChoices(dailyEnabled = false)))
        assertFalse(before.settings().monthlyReportEnabled)
        assertFalse(before.applyMonthlyReportDefault(moveGeneration = false))
        assertFalse(before.settings().monthlyReportEnabled)
    }

    @Test
    fun theReportReminderThePersonSwitchesOffIsStoredOffAndStaysOff() {
        // Switched on by the background check, then switched off by the person.
        val stored = preferences()
        assertTrue(stored.updateSettings(ParticipantNotificationSettings(dailyEnabled = true)))
        assertTrue(stored.applyMonthlyReportDefault(moveGeneration = false))
        assertTrue(stored.updateSettings(stored.settings().withReminderChoices(monthlyReportEnabled = false)))
        assertFalse(stored.settings().monthlyReportEnabled)
        assertTrue(stored.settings().dailyEnabled)
        assertNull(storedReportReminderPlan(stored, ZonedDateTime.of(2026, 4, 9, 12, 0, 0, 0, zone)))

        // The next background check, the next load and a change to another switch leave it off.
        assertFalse(stored.applyMonthlyReportDefault(moveGeneration = false))
        assertFalse(stored.applyMonthlyReportDefault())
        assertTrue(stored.updateSettings(stored.settings().withReminderChoices(weeklyEnabled = true)))
        assertFalse(stored.applyMonthlyReportDefault(moveGeneration = false))
        assertFalse(stored.settings().monthlyReportEnabled)

        // Switched off before any default ran, on a new connection: it never starts on.
        val fresh = preferences()
        assertTrue(fresh.updateSettings(fresh.settings().withReminderChoices(monthlyReportEnabled = true)))
        assertTrue(fresh.updateSettings(fresh.settings().withReminderChoices(monthlyReportEnabled = false)))
        assertFalse(fresh.applyMonthlyReportDefault(moveGeneration = false))
        assertFalse(fresh.settings().monthlyReportEnabled)

        // Back on by the person's own hand is stored on.
        assertTrue(stored.updateSettings(stored.settings().withReminderChoices(monthlyReportEnabled = true)))
        assertTrue(stored.settings().monthlyReportEnabled)
    }

    @Test
    fun theFinishedReminderDayOutlastsAndroidsNotificationsBeingTurnedOffAndOn() {
        val stored = preferences()
        assertTrue(stored.updateSettings(ParticipantNotificationSettings(monthlyReportEnabled = true)))
        assertNull(stored.reportReminderHandledDayKey())
        assertTrue(stored.recordReportReminderShown("2026-03:08", "2026-04:08"))
        assertEquals("2026-03:08", stored.lastReportReminderKey())
        assertEquals("2026-04:08", stored.reportReminderHandledDayKey())

        // Blocked in Android, then allowed again: the day is still finished.
        assertTrue(stored.blockDeliveryForGeneration())
        assertNull(stored.lastReportReminderKey())
        assertEquals("2026-04:08", stored.reportReminderHandledDayKey())

        // A day with nothing owed is finished without a reminder.
        assertTrue(stored.recordReportReminderHandledDay("2026-04:15"))
        assertEquals("2026-04:15", stored.reportReminderHandledDayKey())

        // The person switching the reminder off starts it clean.
        assertTrue(stored.updateSettings(stored.settings().copy(monthlyReportEnabled = false)))
        assertNull(stored.reportReminderHandledDayKey())
        assertNull(stored.lastReportReminderKey())
    }

    /**
     * The view model cannot run in these tests (it needs Android itself), so its wiring
     * is the one thing checked by reading its text.
     */
    @Test
    fun theDefaultRunsInTheLoadAndTheSwitchIsReadAgain() {
        val viewModel = Files.readString(
            MeetingsContractHarness.findRepositoryFile(
                "android-app/app/src/main/java/za/org/congregationassistant/ui/AppViewModel.kt",
            ),
        )
        val read = viewModel.substringAfter("private suspend fun onAssignmentsRead(").substringBefore("\n    }\n")
        assertTrue(read.contains("val reportReminderSwitchedOn = notificationCoordinator.applyMonthlyReportDefault(resolvedAccessState)"))
        assertTrue(read.contains("storedOn = notificationCoordinator::monthlyReportReminderStoredOn"))
        // A change is stored over what is stored now, never over the screen's copy.
        val save = viewModel.substringAfter("private suspend fun saveReminderSettings(").substringBefore("\n    }\n")
        assertTrue(save.contains("notificationCoordinator.currentSettings(resolvedAccessState).withReminderChoices("))
        // Before the other starting reminders, which return early when none is due.
        assertTrue(
            read.indexOf("applyMonthlyReportDefault(resolvedAccessState)") <
                read.indexOf("if (!defaultsDue) return"),
        )
        // Both full loads hand the reports they read to the reminder, after the switch-on.
        assertEquals(2, Regex("""\n\s+syncReportReminderAfterLoad\(selfReportsResult,\s*credentialAccessState\)\n""").findAll(viewModel).count())
        val sync = viewModel.substringAfter("private suspend fun syncReportReminderAfterLoad(").substringBefore("\n    }\n")
        assertTrue(sync.contains("notificationCoordinator.syncReportReminderOverview(overview, credentialAccessState)"))
    }
}

package za.org.congregationassistant.notifications

import kotlinx.coroutines.CancellationException
import kotlinx.coroutines.CompletableDeferred
import kotlinx.coroutines.Dispatchers
import kotlinx.coroutines.async
import kotlinx.coroutines.delay
import kotlinx.coroutines.runBlocking
import kotlinx.coroutines.sync.withLock
import org.junit.Assert.assertEquals
import org.junit.Assert.assertFalse
import org.junit.Assert.assertTrue
import org.junit.Assert.fail
import org.junit.Test
import za.org.congregationassistant.data.ApiException
import za.org.congregationassistant.data.CredentialDeviceLockedException
import za.org.congregationassistant.data.DeviceMode
import za.org.congregationassistant.data.HallDutyAssignee
import za.org.congregationassistant.data.HallDutyGroup
import za.org.congregationassistant.data.HallDutyPlan
import za.org.congregationassistant.data.HallDutyWeek
import za.org.congregationassistant.data.MobileSession
import za.org.congregationassistant.data.OwnAssignments
import za.org.congregationassistant.data.REFRESH_UNCONFIRMED_CODE
import za.org.congregationassistant.data.RemoteAssignmentOverview
import java.io.IOException
import java.net.SocketTimeoutException
import java.nio.file.Files
import java.nio.file.Path
import java.time.LocalDate
import java.time.ZoneId
import java.time.ZonedDateTime
import java.util.concurrent.atomic.AtomicInteger

class ParticipantNotificationWorkerPolicyTest {
    @Test
    fun `fetch range covers exact lead dates across timezone extremes`() {
        assertEquals(
            "2026-07-24" to "2026-08-13",
            participantReminderFetchRange(LocalDate.parse("2026-08-03")),
        )
        assertEquals(10L, PARTICIPANT_REMINDER_FETCH_GUARD_DAYS)
    }

    @Test
    fun `exact lead reminders require the signed server overview`() {
        val legacy = assignments(overview = null)
        val signed = assignments(
            overview = RemoteAssignmentOverview(
                contractVersion = 1,
                generatedAt = "2026-08-03T05:00:00Z",
                timezone = "Africa/Johannesburg",
                today = "2026-08-03",
                weekStart = "2026-08-03",
                weekEnd = "2026-08-09",
                revision = "revision-1",
                items = emptyList(),
            ),
        )

        assertFalse(exactLeadTimesAvailable(legacy))
        assertTrue(exactLeadTimesAvailable(signed))
    }

    @Test
    fun `reminders follow the linked person rather than the pairing mode`() {
        val participant = session(DeviceMode.PARTICIPANT, listOf("schedule:read", "assignments:self"))
        val linkedAdministrator = session(DeviceMode.ADMIN, listOf("schedule:write", "assignments:self"))
        val unlinkedAdministrator = session(DeviceMode.ADMIN, listOf("schedule:write"))

        assertTrue(ParticipantNotificationContract.canReceiveReminders(participant))
        assertTrue(ParticipantNotificationContract.canReceiveReminders(linkedAdministrator))
        assertFalse(ParticipantNotificationContract.canReceiveReminders(unlinkedAdministrator))
        assertFalse(ParticipantNotificationContract.canReceiveReminders(null))
    }

    @Test
    fun `only plugin revocation or lost reminder scope clears reminder state on 401 or 403`() {
        val participant = session(DeviceMode.PARTICIPANT, listOf("schedule:read", "assignments:self"))
        val unlinkedAdministrator = session(DeviceMode.ADMIN, listOf("schedule:write"))
        val proxyForbidden = za.org.congregationassistant.data.ApiException(403, "http_403", "Forbidden")
        val pluginAuthFailed = za.org.congregationassistant.data.ApiException(401, "clm_mobile_auth_failed", "Auth failed")
        val pluginScopeForbidden = za.org.congregationassistant.data.ApiException(403, "clm_mobile_scope_forbidden", "Scope forbidden")

        assertFalse(
            shouldClearRemindersOnAuthFailure(
                session = participant,
                credentialsLocked = false,
                error = proxyForbidden,
            ),
        )
        assertFalse(
            shouldClearRemindersOnAuthFailure(
                session = null,
                credentialsLocked = true,
                error = pluginAuthFailed,
            ),
        )
        assertTrue(
            shouldClearRemindersOnAuthFailure(
                session = null,
                credentialsLocked = false,
                error = proxyForbidden,
            ),
        )
        assertTrue(
            shouldClearRemindersOnAuthFailure(
                session = unlinkedAdministrator,
                credentialsLocked = false,
                error = proxyForbidden,
            ),
        )
        assertTrue(
            shouldClearRemindersOnAuthFailure(
                session = participant,
                credentialsLocked = false,
                error = pluginAuthFailed,
            ),
        )
        assertTrue(
            shouldClearRemindersOnAuthFailure(
                session = participant,
                credentialsLocked = false,
                error = pluginScopeForbidden,
            ),
        )
    }

    @Test
    fun `hallDutyReminderOccurrences maps own group cleaning and gardening weeks and skips shared or other groups`() {
        val plan = hallDutyPlan(
            ownGroupId = 2,
            weeks = listOf(
                HallDutyWeek(
                    weekStart = "2026-08-03",
                    cleaning = HallDutyAssignee(groupId = 2, shared = false, label = "Group 2"),
                    gardening = HallDutyAssignee(groupId = 2, shared = false, label = "Group 2"),
                ),
                HallDutyWeek(
                    weekStart = "2026-08-10",
                    cleaning = HallDutyAssignee(groupId = 1, shared = false, label = "Group 1"),
                    gardening = HallDutyAssignee(
                        groupId = null,
                        shared = true,
                        label = "Neighbouring Congregation",
                        congregationId = 5,
                    ),
                ),
                HallDutyWeek(
                    weekStart = "2026-08-17",
                    cleaning = null,
                    gardening = HallDutyAssignee(groupId = 2, shared = false, label = "Group 2"),
                ),
                HallDutyWeek(
                    weekStart = "not-a-date",
                    cleaning = HallDutyAssignee(groupId = 2, shared = false, label = "Group 2"),
                    gardening = null,
                ),
            ),
        )

        assertEquals(
            listOf(
                ReminderOccurrenceKey("hall_duty:2026-08-03:cleaning", LocalDate.parse("2026-08-03")),
                ReminderOccurrenceKey("hall_duty:2026-08-03:gardening", LocalDate.parse("2026-08-03")),
                ReminderOccurrenceKey("hall_duty:2026-08-17:gardening", LocalDate.parse("2026-08-17")),
            ),
            hallDutyReminderOccurrences(plan),
        )
        assertEquals(emptyList<ReminderOccurrenceKey>(), hallDutyReminderOccurrences(null))
        assertEquals(
            emptyList<ReminderOccurrenceKey>(),
            hallDutyReminderOccurrences(plan.copy(ownGroupId = null)),
        )
    }

    @Test
    fun `hall duty occurrences drive 7-day, 1-day, daily, and weekly reminder schedules`() {
        val zone = ZoneId.of("Africa/Johannesburg")
        val plan = hallDutyPlan(
            ownGroupId = 2,
            weeks = listOf(
                HallDutyWeek(
                    weekStart = "2026-08-10",
                    cleaning = HallDutyAssignee(groupId = 2, shared = false, label = "Group 2"),
                    gardening = HallDutyAssignee(groupId = 2, shared = false, label = "Group 2"),
                ),
            ),
        )
        val occurrences = hallDutyReminderOccurrences(plan)
        val allEnabled = ParticipantNotificationSettings(
            sevenDaysBeforeEnabled = true,
            oneDayBeforeEnabled = true,
            dailyEnabled = true,
            weeklyEnabled = true,
            reminderHour = 7,
            reminderMinute = 0,
        )

        // 7 days before Monday 2026-08-10 -> Monday 2026-08-03 at 07:30.
        val sevenDaysBefore = buildReminderDeliveryPlan(
            now = ZonedDateTime.of(2026, 8, 3, 7, 30, 0, 0, zone),
            settings = allEnabled,
            occurrences = occurrences,
            anchors = ReminderDeliveryAnchors(),
            exactLeadTimesAvailable = true,
            referenceDate = LocalDate.parse("2026-08-03"),
            boundaryZone = zone,
        )
        assertTrue(sevenDaysBefore.deliverSevenDaysBefore)
        assertEquals(2, sevenDaysBefore.sevenDaysBeforeCount)
        assertFalse(sevenDaysBefore.deliverOneDayBefore)
        assertFalse(sevenDaysBefore.deliverDaily)
        assertFalse(sevenDaysBefore.deliverWeekly)

        // 1 day before Monday 2026-08-10 -> Sunday 2026-08-09 at 07:30.
        val oneDayBefore = buildReminderDeliveryPlan(
            now = ZonedDateTime.of(2026, 8, 9, 7, 30, 0, 0, zone),
            settings = allEnabled,
            occurrences = occurrences,
            anchors = ReminderDeliveryAnchors(),
            exactLeadTimesAvailable = true,
            referenceDate = LocalDate.parse("2026-08-09"),
            boundaryZone = zone,
        )
        assertFalse(oneDayBefore.deliverSevenDaysBefore)
        assertTrue(oneDayBefore.deliverOneDayBefore)
        assertEquals(2, oneDayBefore.oneDayBeforeCount)
        assertFalse(oneDayBefore.deliverDaily)
        assertFalse(oneDayBefore.deliverWeekly)

        // Start of duty week -> Monday 2026-08-10 at 07:30 (daily and weekly).
        val dutyWeekStart = buildReminderDeliveryPlan(
            now = ZonedDateTime.of(2026, 8, 10, 7, 30, 0, 0, zone),
            settings = allEnabled,
            occurrences = occurrences,
            anchors = ReminderDeliveryAnchors(),
            exactLeadTimesAvailable = true,
            referenceDate = LocalDate.parse("2026-08-10"),
            boundaryZone = zone,
        )
        assertFalse(dutyWeekStart.deliverSevenDaysBefore)
        assertFalse(dutyWeekStart.deliverOneDayBefore)
        assertTrue(dutyWeekStart.deliverDaily)
        assertEquals(2, dutyWeekStart.dailyCount)
        assertTrue(dutyWeekStart.deliverWeekly)
        assertEquals(2, dutyWeekStart.weeklyCount)
    }

    @Test
    fun `hall duties that could not be loaded for now are handled as the assignments are`() {
        listOf(
            IOException("offline"),
            SocketTimeoutException("timeout"),
            ApiException(429, "clm_rate_limited", "Too many requests"),
            ApiException(502, "unknown_error", "Bad gateway"),
            ApiException(503, "unknown_error", "Maintenance"),
            ApiException(503, REFRESH_UNCONFIRMED_CODE, "Not renewed"),
            CredentialDeviceLockedException(),
        ).forEach { error ->
            assertHallDutyStep(HallDutyFailureStep.LIKE_ASSIGNMENTS, error)
        }
    }

    @Test
    fun `a revoked phone or a changed connection is handled as for the assignments`() {
        listOf(
            ApiException(401, "clm_mobile_auth_failed", "Auth failed"),
            ApiException(401, "local_session_missing", "Not paired"),
            ApiException(401, "local_refresh_interrupted", "Interrupted"),
            ApiException(409, "local_session_changed", "Changed"),
        ).forEach { error ->
            assertHallDutyStep(HallDutyFailureStep.LIKE_ASSIGNMENTS, error)
        }
    }

    @Test
    fun `an older plugin or the plugin's own refusal means there are no hall duties`() {
        listOf(
            ApiException(404, "rest_no_route", "No route"),
            ApiException(403, "clm_mobile_scope_forbidden", "Scope forbidden"),
            ApiException(403, "clm_forbidden", "Forbidden"),
        ).forEach { error ->
            assertHallDutyStep(HallDutyFailureStep.WITHOUT_HALL_DUTIES, error)
        }
    }

    @Test
    fun `any other hall duty answer is asked for again before the check goes on without it`() {
        listOf(
            // A firewall's page, not the plugin's answer.
            ApiException(403, "unknown_error", "Forbidden"),
            ApiException(401, "unknown_error", "Unauthorized"),
            ApiException(404, "unknown_error", "Not found"),
            // Only the hall duties fail on the site: the assignment reminders must go on.
            ApiException(500, "clm_internal_error", "Failed"),
            ApiException(400, "clm_invalid_request", "Invalid"),
            IllegalArgumentException("Missing hall cleaning weeks"),
        ).forEach { error ->
            assertEquals("$error", HallDutyFailureStep.TRY_AGAIN, hallDutyFailureStep(error, canTryAgain = true))
            assertEquals(
                "$error",
                HallDutyFailureStep.WITHOUT_HALL_DUTIES,
                hallDutyFailureStep(error, canTryAgain = false),
            )
        }
    }

    @Test
    fun `the check loads the hall duties itself, and a failure is not read as no duties`() {
        val source = Files.readString(
            findRepositoryFile(
                "android-app/app/src/main/java/za/org/congregationassistant/notifications/" +
                    "ParticipantAssignmentNotificationWorker.kt",
            ),
        )
        // Fetch runs in parallel outside ParticipantNotificationWorkerLock.mutex and always
        // loads hall duties even when the app handed over the assignments it had just loaded.
        val doWorkBody = source.substringAfter("override suspend fun doWork(): Result {")
            .substringBefore("private suspend fun prepareFetch():")
        val fetchBlock = doWorkBody.substringAfter("val fetchPayload = fetchReminderDataInParallel(")
            .substringBefore("return ParticipantNotificationWorkerLock.mutex.withLock {")
        assertTrue(fetchBlock.contains("handedOffAssignments = fetchState.handedOffAssignments"))
        assertTrue(fetchBlock.contains("fetchState.api.hallDuties()"))
        assertFalse(fetchBlock.contains("ParticipantNotificationWorkerLock.mutex.withLock"))

        val commitBlock = source.substringAfter("private suspend fun commitFetchedData(")
            .substringBefore("var replanReportReminder")
        val assignmentsCheckIndex = commitBlock.indexOf("fetchPayload.assignments")
        val hallDutiesCheckIndex = commitBlock.indexOf("fetchPayload.hallDuties")
        assertTrue(assignmentsCheckIndex >= 0 && hallDutiesCheckIndex > assignmentsCheckIndex)
        assertTrue(commitBlock.contains("when (hallDutyFailureStep(error, canTryAgain = runAttemptCount < MAX_RETRY_ATTEMPTS)) {"))
        assertTrue(commitBlock.contains("HallDutyFailureStep.LIKE_ASSIGNMENTS -> return handleFailure(error)"))
        assertTrue(commitBlock.contains("HallDutyFailureStep.TRY_AGAIN -> return Result.retry()"))

        // What a newer check shows counts as shown, also when that check must still run again to
        // take an obsolete notification away.
        val stored = source.substringAfter("!preferences.recordPlanState(")
        val marked = stored.indexOf("ParticipantNotificationWorkerLock.markCommitted(fetchState.fetchSequence)")
        assertTrue(marked in 0 until stored.indexOf("if (publication.pendingCleanupId != null) return Result.retry()"))
    }

    @Test
    fun `parallel fetch overlaps assignments and hall duties instead of running sequentially`() = runBlocking {
        val expectedAssignments = assignments(overview = null)
        val expectedHallDuties = hallDutyPlan(ownGroupId = 2, weeks = emptyList())
        val inFlight = AtomicInteger(0)
        val maxInFlight = AtomicInteger(0)

        val payload = fetchReminderDataInParallel(
            handedOffAssignments = null,
            fetchAssignments = {
                val active = inFlight.incrementAndGet()
                maxInFlight.accumulateAndGet(active, Math::max)
                try {
                    delay(200L)
                    expectedAssignments
                } finally {
                    inFlight.decrementAndGet()
                }
            },
            fetchHallDuties = {
                val active = inFlight.incrementAndGet()
                maxInFlight.accumulateAndGet(active, Math::max)
                try {
                    delay(200L)
                    expectedHallDuties
                } finally {
                    inFlight.decrementAndGet()
                }
            },
        )

        assertEquals(ReminderFetchOutcome.Success(expectedAssignments), payload.assignments)
        assertEquals(ReminderFetchOutcome.Success(expectedHallDuties), payload.hallDuties)
        assertEquals("Both requests should overlap in flight", 2, maxInFlight.get())
    }

    @Test
    fun `hall duty errors do not cancel in-flight assignments fetch`() = runBlocking {
        val expectedAssignments = assignments(overview = null)
        listOf(
            ApiException(404, "rest_no_route", "No route"),
            ApiException(403, "clm_forbidden", "Forbidden"),
        ).forEach { hallDutyError ->
            val payload = fetchReminderDataInParallel(
                handedOffAssignments = null,
                fetchAssignments = {
                    delay(50L)
                    expectedAssignments
                },
                fetchHallDuties = {
                    throw hallDutyError
                },
            )

            assertEquals(ReminderFetchOutcome.Success(expectedAssignments), payload.assignments)
            val failure = payload.hallDuties as ReminderFetchOutcome.Failure
            assertEquals(hallDutyError, failure.error)
            assertEquals(
                HallDutyFailureStep.WITHOUT_HALL_DUTIES,
                hallDutyFailureStep(failure.error, canTryAgain = true),
            )
        }
    }

    @Test
    fun `parallel fetch rethrows CancellationException instead of wrapping it`() = runBlocking {
        try {
            fetchReminderDataInParallel(
                handedOffAssignments = null,
                fetchAssignments = {
                    delay(100L)
                    assignments(overview = null)
                },
                fetchHallDuties = {
                    throw CancellationException("worker cancelled")
                },
            )
            fail("Expected CancellationException to propagate")
        } catch (_: CancellationException) {
            // Expected.
        }
    }

    @Test
    fun `foreground handoff skips assignments fetch while still loading hall duties`() = runBlocking {
        val handedOff = assignments(overview = null)
        val expectedHallDuties = hallDutyPlan(ownGroupId = 2, weeks = emptyList())
        val assignmentsFetchCount = AtomicInteger(0)
        val hallDutiesFetchCount = AtomicInteger(0)

        val payload = fetchReminderDataInParallel(
            handedOffAssignments = handedOff,
            fetchAssignments = {
                assignmentsFetchCount.incrementAndGet()
                error("Should not fetch assignments when foreground handoff is present")
            },
            fetchHallDuties = {
                hallDutiesFetchCount.incrementAndGet()
                expectedHallDuties
            },
        )

        assertEquals(0, assignmentsFetchCount.get())
        assertEquals(1, hallDutiesFetchCount.get())
        assertEquals(ReminderFetchOutcome.Success(handedOff), payload.assignments)
        assertEquals(ReminderFetchOutcome.Success(expectedHallDuties), payload.hallDuties)
    }

    @Test
    fun `stale out-of-order fetch skips publication after newer fetch commits`() = runBlocking {
        ParticipantNotificationWorkerLock.resetForTest()
        try {
            val olderFetchStarted = CompletableDeferred<Unit>()
            val allowOlderFetchToFinish = CompletableDeferred<Unit>()
            val committedValues = mutableListOf<String>()

            val olderWorker = async(Dispatchers.Default) {
                val seq = ParticipantNotificationWorkerLock.mutex.withLock {
                    ParticipantNotificationWorkerLock.claimFetchSequence()
                }
                olderFetchStarted.complete(Unit)
                // Held outside mutex while newer worker prepares, fetches, and commits.
                allowOlderFetchToFinish.await()
                ParticipantNotificationWorkerLock.mutex.withLock {
                    if (!ParticipantNotificationWorkerLock.isStale(seq)) {
                        committedValues.add("older")
                        ParticipantNotificationWorkerLock.markCommitted(seq)
                        true
                    } else {
                        false
                    }
                }
            }

            olderFetchStarted.await()

            val newerCommitted = ParticipantNotificationWorkerLock.mutex.withLock {
                val seq = ParticipantNotificationWorkerLock.claimFetchSequence()
                assertFalse(ParticipantNotificationWorkerLock.isStale(seq))
                committedValues.add("newer")
                ParticipantNotificationWorkerLock.markCommitted(seq)
                true
            }
            allowOlderFetchToFinish.complete(Unit)

            val olderCommitted = olderWorker.await()

            assertTrue(newerCommitted)
            assertFalse("Older slow fetch must be treated as stale", olderCommitted)
            assertEquals(listOf("newer"), committedValues)

            val subsequentSeq = ParticipantNotificationWorkerLock.mutex.withLock {
                ParticipantNotificationWorkerLock.claimFetchSequence()
            }
            assertFalse(ParticipantNotificationWorkerLock.isStale(subsequentSeq))
        } finally {
            ParticipantNotificationWorkerLock.resetForTest()
        }
    }

    /** Whether or not the check may still run again. */
    private fun assertHallDutyStep(expected: HallDutyFailureStep, error: Exception) {
        listOf(true, false).forEach { canTryAgain ->
            assertEquals("$error, canTryAgain=$canTryAgain", expected, hallDutyFailureStep(error, canTryAgain))
        }
    }

    private fun findRepositoryFile(relativePath: String): Path {
        var directory = Path.of("").toAbsolutePath()
        while (true) {
            val candidate = directory.resolve(relativePath)
            if (Files.exists(candidate)) return candidate
            directory = directory.parent ?: error("Could not locate $relativePath")
        }
    }

    private fun hallDutyPlan(
        ownGroupId: Int?,
        weeks: List<HallDutyWeek>,
    ) = HallDutyPlan(
        canEdit = false,
        ownGroupId = ownGroupId,
        thisWeek = "2026-08-03",
        from = "2026-08-03",
        sharedCongregation = "Neighbouring Congregation",
        groups = listOf(
            HallDutyGroup(id = 1, label = "Group 1"),
            HallDutyGroup(id = 2, label = "Group 2"),
        ),
        weeks = weeks,
    )

    private fun session(mode: DeviceMode, scopes: List<String>) = MobileSession(
        server = "https://example.org/wp-json/clm-mobile/v1",
        deviceId = "device-1",
        mode = mode,
        scopes = scopes,
        accessToken = "access-token",
        accessExpiresAt = "2030-01-01 00:15:00",
        refreshToken = "refresh-token",
        refreshExpiresAt = "2030-01-31 00:00:00",
    )

    private fun assignments(overview: RemoteAssignmentOverview?) = OwnAssignments(
        from = "2026-07-24",
        to = "2026-08-13",
        assignments = emptyList(),
        supportAssignments = emptyList(),
        serviceAssignments = emptyList(),
        publicTalkAssignments = emptyList(),
        overview = overview,
    )
}

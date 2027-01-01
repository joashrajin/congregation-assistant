package za.org.congregationassistant.notifications

import android.app.Application
import android.app.NotificationManager
import android.content.Context
import android.os.Build
import androidx.lifecycle.ViewModelProvider
import androidx.lifecycle.ViewModelStore
import androidx.test.core.app.ApplicationProvider
import androidx.test.ext.junit.runners.AndroidJUnit4
import androidx.test.platform.app.InstrumentationRegistry
import androidx.work.ListenableWorker
import androidx.work.WorkManager
import androidx.work.testing.TestListenableWorkerBuilder
import androidx.work.workDataOf
import kotlinx.coroutines.CompletableDeferred
import kotlinx.coroutines.async
import kotlinx.coroutines.runBlocking
import kotlinx.coroutines.withTimeoutOrNull
import org.json.JSONArray
import org.json.JSONObject
import org.junit.After
import org.junit.Assert.assertEquals
import org.junit.Assert.assertFalse
import org.junit.Assert.assertTrue
import org.junit.Before
import org.junit.Test
import org.junit.runner.RunWith
import za.org.congregationassistant.data.BackgroundCredentialAccessState
import za.org.congregationassistant.data.CredentialDeviceLockedException
import za.org.congregationassistant.data.DeviceMode
import za.org.congregationassistant.data.MobileApiClient
import za.org.congregationassistant.data.MobileApiProvider
import za.org.congregationassistant.data.MobileHttpRequest
import za.org.congregationassistant.data.MobileHttpResponse
import za.org.congregationassistant.data.MobileRecoveryReason
import za.org.congregationassistant.data.MobileSession
import za.org.congregationassistant.data.MobileSessionOwnership
import za.org.congregationassistant.data.MobileSessionStore
import za.org.congregationassistant.data.MobileSigningKey
import za.org.congregationassistant.data.OwnedSessionClearResult
import za.org.congregationassistant.awaitConnectionRead
import za.org.congregationassistant.ui.AppViewModel
import java.time.DayOfWeek
import java.time.LocalDate
import java.time.ZoneId
import java.time.ZonedDateTime
import java.time.temporal.TemporalAdjusters
import java.util.concurrent.TimeUnit
import java.util.concurrent.atomic.AtomicInteger

@RunWith(AndroidJUnit4::class)
class ParticipantNotificationOwnerTest {
    private lateinit var context: Context
    private lateinit var workManager: WorkManager

    @Before
    fun setUp() {
        context = ApplicationProvider.getApplicationContext()
        workManager = WorkManager.getInstance(context)
        workManager.cancelAllWork().result.get(10, TimeUnit.SECONDS)
        rawPreferences().edit().clear().commit()
        ParticipantNotificationCleanupStore(context).clear()
        ParticipantNotificationPublisher(context).cancelAll()
        MobileApiProvider.clearInstrumentationInstance()
        // A load in an earlier test hands its assignments to the next reminder
        // check, also with reminders off; this test's worker must fetch its own.
        ParticipantReminderHandoff.clear()
        grantNotificationPermission()
    }

    @After
    fun tearDown() {
        workManager.cancelAllWork().result.get(10, TimeUnit.SECONDS)
        ParticipantNotificationPublisher(context).cancelAll()
        ParticipantNotificationCleanupStore(context).clear()
        rawPreferences().edit().clear().commit()
        MobileApiProvider.clearInstrumentationInstance()
        ParticipantReminderHandoff.clear()
    }

    @Test
    fun staleSignedOverviewRetriesBeforeMutatingDeliveryState() = runBlocking {
        val session = participantSession()
        val staleSiteDate = LocalDate.now(SITE_ZONE).minusDays(1)
        installClient(session) {
            MobileHttpResponse(200, signedOverviewResponse(staleSiteDate, SITE_ZONE))
        }
        val preferences = seededLeadPreferences(session.deviceId)
        val anchorsBefore = preferences.deliveryAnchors()
        val generation = preferences.workGeneration()

        val worker = worker(generation)
        val result = worker.doWork()

        assertEquals(ListenableWorker.Result.retry().javaClass, result.javaClass)
        assertEquals(anchorsBefore, preferences.deliveryAnchors())
        assertTrue(
            workManager.getWorkInfosForUniqueWork(
                ParticipantNotificationWorkScheduler.chainWorkName(generation),
            ).get(10, TimeUnit.SECONDS).all { it.state.isFinished },
        )
    }

    @Test
    fun missingOverviewPreservesExactLeadStateAndVisibleSlot() = runBlocking {
        val session = participantSession()
        installClient(session) {
            MobileHttpResponse(200, legacyEmptyAssignmentsResponse())
        }
        val preferences = seededLeadPreferences(session.deviceId)
        val anchorsBefore = preferences.deliveryAnchors()
        val publisher = ParticipantNotificationPublisher(context)
        assertTrue(
            publisher.publish(
                plan = ReminderDeliveryPlan(
                    sevenDaysBeforeCount = 1,
                    deliverSevenDaysBefore = true,
                ),
                previousDeliveryWasCombined = false,
                audibleKind = null,
            ).replacementPosted,
        )

        val result = worker(preferences.workGeneration()).doWork()

        assertEquals(ListenableWorker.Result.success().javaClass, result.javaClass)
        assertEquals(anchorsBefore, preferences.deliveryAnchors())
        val visibleIds = context.getSystemService(NotificationManager::class.java)
            .activeNotifications
            .mapTo(mutableSetOf()) { it.id }
        assertTrue(
            ParticipantNotificationPublisher.SEVEN_DAYS_BEFORE_NOTIFICATION_ID in visibleIds,
        )
    }

    @Test
    fun outOfScopeCoordinatorClearsReminderOwnership() {
        val session = participantSession().copy(
            mode = DeviceMode.ADMIN,
            scopes = listOf("schedule:read"),
        )
        installClient(session) { MobileHttpResponse(500, "{}") }
        val preferences = seededLeadPreferences(session.deviceId)

        val settings = ParticipantNotificationCoordinator(context).currentSettings()

        assertFalse(settings.enabled)
        assertFalse(preferences.settings().enabled)
        assertEquals(ReminderDeliveryAnchors(), preferences.deliveryAnchors())
    }

    @Test
    fun persistedLeadChoiceCanTurnOffAndBackOnBeforeInitialFetch() {
        val session = participantSession()
        val releaseRequests = CompletableDeferred<Unit>()
        installClient(session) {
            releaseRequests.await()
            MobileHttpResponse(500, "{}")
        }
        seededLeadPreferences(session.deviceId)
        val application = context.applicationContext as Application
        val firstStore = ViewModelStore()
        lateinit var firstViewModel: AppViewModel
        InstrumentationRegistry.getInstrumentation().runOnMainSync {
            val factory = ViewModelProvider.AndroidViewModelFactory.getInstance(application)
            firstViewModel = ViewModelProvider(firstStore, factory)[AppViewModel::class.java]
        }
        firstViewModel.awaitConnectionRead()

        assertEquals(true, firstViewModel.state.reminders.exactLeadTimesSupported)
        InstrumentationRegistry.getInstrumentation().runOnMainSync {
            firstViewModel.setSevenDaysBeforeReminderEnabled(false)
        }
        assertFalse(firstViewModel.state.reminders.sevenDaysBeforeEnabled)
        assertEquals(true, firstViewModel.state.reminders.exactLeadTimesSupported)

        waitUntil("the switch to be stored") { !firstViewModel.state.reminders.updating }

        // Simulate process/ViewModel recreation while the first assignments
        // fetch is still unavailable. Turning off the last lead option must
        // not erase the session-bound proof that it can be turned on again.
        InstrumentationRegistry.getInstrumentation().runOnMainSync {
            firstStore.clear()
        }
        val secondStore = ViewModelStore()
        lateinit var secondViewModel: AppViewModel
        InstrumentationRegistry.getInstrumentation().runOnMainSync {
            val factory = ViewModelProvider.AndroidViewModelFactory.getInstance(application)
            secondViewModel = ViewModelProvider(secondStore, factory)[AppViewModel::class.java]
        }
        secondViewModel.awaitConnectionRead()
        assertEquals(true, secondViewModel.state.reminders.exactLeadTimesSupported)

        InstrumentationRegistry.getInstrumentation().runOnMainSync {
            secondViewModel.setSevenDaysBeforeReminderEnabled(true)
        }
        assertTrue(secondViewModel.state.reminders.sevenDaysBeforeEnabled)
        assertEquals(true, secondViewModel.state.reminders.exactLeadTimesSupported)

        InstrumentationRegistry.getInstrumentation().runOnMainSync { secondStore.clear() }
        releaseRequests.complete(Unit)
    }

    @Test
    fun verifiedBoundaryEnqueuesIndependentDurableWork() {
        val generation = 9_998L
        val scheduler = ParticipantNotificationWorkScheduler(context)

        val operations = scheduler.enqueueSuccessor(
            settings = ParticipantNotificationSettings(dailyEnabled = true),
            origin = ParticipantNotificationWorkOrigin.IMMEDIATE,
            generation = generation,
            nextSiteBoundary = ZonedDateTime.now().plusHours(1),
        )
        operations.forEach { operation ->
            operation.result.get(10, TimeUnit.SECONDS)
        }

        val phoneWork = workManager.getWorkInfosForUniqueWork(
            ParticipantNotificationWorkScheduler.chainWorkName(generation),
        ).get(10, TimeUnit.SECONDS)
        val boundaryWork = workManager.getWorkInfosForUniqueWork(
            ParticipantNotificationWorkScheduler.boundaryWorkName(generation),
        ).get(10, TimeUnit.SECONDS)
        assertEquals(2, operations.size)
        assertTrue(phoneWork.any { !it.state.isFinished })
        assertTrue(boundaryWork.any { !it.state.isFinished })
    }

    @Test
    fun currentSignedWorkerPersistsPhoneAndBoundarySuccessors() = runBlocking {
        val session = participantSession()
        val siteToday = LocalDate.now(SITE_ZONE)
        installClient(session) {
            MobileHttpResponse(200, signedOverviewResponse(siteToday, SITE_ZONE))
        }
        val preferences = seededLeadPreferences(session.deviceId)
        val generation = preferences.workGeneration()

        val result = worker(generation).doWork()

        assertEquals(ListenableWorker.Result.success().javaClass, result.javaClass)
        val phoneWork = workManager.getWorkInfosForUniqueWork(
            ParticipantNotificationWorkScheduler.chainWorkName(generation),
        ).get(10, TimeUnit.SECONDS)
        val boundaryWork = workManager.getWorkInfosForUniqueWork(
            ParticipantNotificationWorkScheduler.boundaryWorkName(generation),
        ).get(10, TimeUnit.SECONDS)
        assertTrue(phoneWork.any { !it.state.isFinished })
        assertTrue(boundaryWork.any { !it.state.isFinished })
    }

    @Test
    fun concurrentWorkers_anOlderAnswerThatArrivesLastIsDropped() = runBlocking {
        val zone = ZoneId.systemDefault()
        val session = participantSession()
        val requestCount = AtomicInteger()
        val firstRequestStarted = CompletableDeferred<Unit>()
        val releaseFirstRequest = CompletableDeferred<Unit>()
        installClient(session) { request ->
            val today = LocalDate.now(zone)
            if (request.isForAssignments() && requestCount.incrementAndGet() == 1) {
                firstRequestStarted.complete(Unit)
                releaseFirstRequest.await()
                // Read before the part was taken off the schedule, and slow to arrive.
                MobileHttpResponse(
                    200,
                    signedOverviewResponse(today, zone, JSONArray().put(todayOverviewItem(today))),
                )
            } else {
                MobileHttpResponse(200, signedOverviewResponse(today, zone))
            }
        }
        val preferences = ParticipantNotificationPreferences(context)
        assertEquals(SessionBindingResult.BOUND, preferences.bindSession(session.deviceId))
        val now = ZonedDateTime.now(zone)
        val reminderAt = now.minusMinutes(1)
            .takeIf { it.toLocalDate() == now.toLocalDate() }
            ?: now.toLocalDate().atStartOfDay(zone)
        assertTrue(
            preferences.updateSettings(
                ParticipantNotificationSettings(
                    dailyEnabled = true,
                    reminderHour = reminderAt.hour,
                    reminderMinute = reminderAt.minute,
                ),
            ),
        )
        val generation = preferences.workGeneration()
        val notifications = context.getSystemService(NotificationManager::class.java)

        val first = async { worker(generation, ParticipantNotificationWorkOrigin.BOUNDARY).doWork() }
        firstRequestStarted.await()
        // The newer check does not wait for the slow one, and says that nothing is on today.
        val second = withTimeoutOrNull(10_000) { worker(generation).doWork() }
        assertEquals(ListenableWorker.Result.success().javaClass, second?.javaClass)
        assertFalse(first.isCompleted)
        assertTrue(notifications.activeNotifications.isEmpty())
        // As WorkManager has it while the slow check, the one of the congregation's midnight, runs:
        // the newer check could not add the next midnight behind it.
        workManager.cancelUniqueWork(ParticipantNotificationWorkScheduler.boundaryWorkName(generation))
            .result.get(10, TimeUnit.SECONDS)

        releaseFirstRequest.complete(Unit)
        assertEquals(ListenableWorker.Result.success().javaClass, first.await().javaClass)

        assertEquals(2, requestCount.get())
        assertTrue(notifications.activeNotifications.isEmpty())
        assertTrue(
            workManager.getWorkInfosForUniqueWork(
                ParticipantNotificationWorkScheduler.boundaryWorkName(generation),
            ).get(10, TimeUnit.SECONDS).any { !it.state.isFinished },
        )
    }

    @Test
    fun successfulLegacyResponsePersistsUnsupportedCapabilityAcrossRecreation() {
        val session = participantSession()
        installClient(session) { MobileHttpResponse(200, legacyEmptyAssignmentsResponse()) }
        val preferences = seededLeadPreferences(session.deviceId)
        assertTrue(preferences.recordExactLeadTimesSupport(true))
        val application = context.applicationContext as Application
        val firstStore = ViewModelStore()
        lateinit var firstViewModel: AppViewModel
        InstrumentationRegistry.getInstrumentation().runOnMainSync {
            val factory = ViewModelProvider.AndroidViewModelFactory.getInstance(application)
            firstViewModel = ViewModelProvider(firstStore, factory)[AppViewModel::class.java]
        }
        firstViewModel.awaitConnectionRead()
        waitUntil("legacy response to disable exact lead choices") {
            !firstViewModel.state.loading &&
                firstViewModel.state.reminders.exactLeadTimesSupported == false
        }
        assertEquals(false, preferences.exactLeadTimesSupport())
        assertTrue(firstViewModel.state.reminders.sevenDaysBeforeEnabled)

        InstrumentationRegistry.getInstrumentation().runOnMainSync {
            firstViewModel.setSevenDaysBeforeReminderEnabled(false)
        }
        assertFalse(firstViewModel.state.reminders.sevenDaysBeforeEnabled)
        // Closing the app at once must not lose the switch: it is stored all the same.
        InstrumentationRegistry.getInstrumentation().runOnMainSync { firstStore.clear() }
        waitUntil("the switch to be stored") { !preferences.settings().sevenDaysBeforeEnabled }

        val releaseRequests = CompletableDeferred<Unit>()
        installClient(session) {
            releaseRequests.await()
            MobileHttpResponse(500, "{}")
        }
        val secondStore = ViewModelStore()
        lateinit var secondViewModel: AppViewModel
        InstrumentationRegistry.getInstrumentation().runOnMainSync {
            val factory = ViewModelProvider.AndroidViewModelFactory.getInstance(application)
            secondViewModel = ViewModelProvider(secondStore, factory)[AppViewModel::class.java]
        }
        secondViewModel.awaitConnectionRead()
        assertEquals(false, secondViewModel.state.reminders.exactLeadTimesSupported)
        assertFalse(secondViewModel.state.reminders.sevenDaysBeforeEnabled)

        InstrumentationRegistry.getInstrumentation().runOnMainSync { secondStore.clear() }
        releaseRequests.complete(Unit)
    }

    @Test
    fun successfulSignedResponsePersistsSupportedCapabilityAcrossRecreation() {
        val session = participantSession()
        val siteToday = LocalDate.now(SITE_ZONE)
        installClient(session) {
            MobileHttpResponse(200, signedOverviewResponse(siteToday, SITE_ZONE))
        }
        val preferences = ParticipantNotificationPreferences(context)
        assertEquals(SessionBindingResult.BOUND, preferences.bindSession(session.deviceId))
        val application = context.applicationContext as Application
        val firstStore = ViewModelStore()
        lateinit var firstViewModel: AppViewModel
        InstrumentationRegistry.getInstrumentation().runOnMainSync {
            val factory = ViewModelProvider.AndroidViewModelFactory.getInstance(application)
            firstViewModel = ViewModelProvider(firstStore, factory)[AppViewModel::class.java]
        }
        firstViewModel.awaitConnectionRead()
        waitUntil("signed response to enable exact lead choices") {
            !firstViewModel.state.loading &&
                firstViewModel.state.reminders.exactLeadTimesSupported == true
        }
        assertEquals(true, preferences.exactLeadTimesSupport())
        assertFalse(firstViewModel.state.reminders.sevenDaysBeforeEnabled)
        InstrumentationRegistry.getInstrumentation().runOnMainSync { firstStore.clear() }

        val releaseRequests = CompletableDeferred<Unit>()
        installClient(session) {
            releaseRequests.await()
            MobileHttpResponse(500, "{}")
        }
        val secondStore = ViewModelStore()
        lateinit var secondViewModel: AppViewModel
        InstrumentationRegistry.getInstrumentation().runOnMainSync {
            val factory = ViewModelProvider.AndroidViewModelFactory.getInstance(application)
            secondViewModel = ViewModelProvider(secondStore, factory)[AppViewModel::class.java]
        }
        secondViewModel.awaitConnectionRead()
        assertEquals(true, secondViewModel.state.reminders.exactLeadTimesSupported)
        assertFalse(secondViewModel.state.reminders.sevenDaysBeforeEnabled)

        InstrumentationRegistry.getInstrumentation().runOnMainSync { secondStore.clear() }
        releaseRequests.complete(Unit)
    }

    @Test
    fun lockedAdministratorRemindersWaitForUnlockThenDeliver() = runBlocking {
        val zone = ZoneId.systemDefault()
        val session = participantSession().copy(
            mode = DeviceMode.ADMIN,
            scopes = listOf("schedule:read", "assignments:self"),
        )
        val requests = AtomicInteger()
        val store = installClient(session) { request ->
            if (request.isForAssignments()) requests.incrementAndGet()
            val today = LocalDate.now(zone)
            MobileHttpResponse(
                200,
                signedOverviewResponse(today, zone, JSONArray().put(todayOverviewItem(today))),
            )
        }
        val preferences = ParticipantNotificationPreferences(context)
        assertEquals(SessionBindingResult.BOUND, preferences.bindSession(session.deviceId))
        // Open the alert window now; stay on today's date just after midnight.
        val now = ZonedDateTime.now(zone)
        val reminderAt = now.minusMinutes(1)
            .takeIf { it.toLocalDate() == now.toLocalDate() }
            ?: now.toLocalDate().atStartOfDay(zone)
        assertTrue(
            preferences.updateSettings(
                ParticipantNotificationSettings(
                    dailyEnabled = true,
                    reminderHour = reminderAt.hour,
                    reminderMinute = reminderAt.minute,
                ),
            ),
        )
        val generation = preferences.workGeneration()
        val notifications = context.getSystemService(NotificationManager::class.java)

        store.locked = true
        val locked = worker(generation).doWork()

        assertEquals(ListenableWorker.Result.success().javaClass, locked.javaClass)
        assertEquals(0, requests.get())
        assertTrue(preferences.settings().dailyEnabled)
        assertEquals(generation, preferences.workGeneration())
        assertTrue(notifications.activeNotifications.isEmpty())
        assertTrue(
            workManager.getWorkInfosForUniqueWork(
                ParticipantNotificationWorkScheduler.unlockRetryWorkName(generation),
            ).get(10, TimeUnit.SECONDS).any { !it.state.isFinished },
        )
        assertTrue(
            workManager.getWorkInfosForUniqueWork(
                ParticipantNotificationWorkScheduler.chainWorkName(generation),
            ).get(10, TimeUnit.SECONDS).any { !it.state.isFinished },
        )

        store.locked = false
        val unlocked = worker(
            generation,
            ParticipantNotificationWorkOrigin.UNLOCK_RETRY,
        ).doWork()

        assertEquals(ListenableWorker.Result.success().javaClass, unlocked.javaClass)
        assertEquals(1, requests.get())
        assertTrue(
            ParticipantNotificationPublisher.DAILY_NOTIFICATION_ID in
                notifications.activeNotifications.map { it.id },
        )
        assertTrue(ParticipantNotificationCoordinator(context).currentSettings().dailyEnabled)
    }

    private fun worker(
        generation: Long,
        origin: ParticipantNotificationWorkOrigin = ParticipantNotificationWorkOrigin.CHAIN,
    ): ParticipantAssignmentNotificationWorker =
        TestListenableWorkerBuilder<ParticipantAssignmentNotificationWorker>(context)
            .setInputData(
                workDataOf(
                    ParticipantNotificationWorkScheduler.WORK_ORIGIN_KEY to
                        origin.storedValue,
                    ParticipantNotificationWorkScheduler.WORK_GENERATION_KEY to generation,
                ),
            )
            .build()

    private fun seededLeadPreferences(deviceId: String): ParticipantNotificationPreferences {
        val preferences = ParticipantNotificationPreferences(context)
        val today = LocalDate.now()
        assertEquals(SessionBindingResult.BOUND, preferences.bindSession(deviceId))
        assertTrue(
            preferences.updateSettings(
                ParticipantNotificationSettings(sevenDaysBeforeEnabled = true),
            ),
        )
        assertTrue(
            preferences.recordPlanState(
                date = today,
                weekStart = today.with(
                    TemporalAdjusters.previousOrSame(DayOfWeek.MONDAY),
                ),
                plan = ReminderDeliveryPlan(
                    sevenDaysBeforeCount = 1,
                    sevenDaysBeforeDigest = "a".repeat(64),
                    sevenDaysBeforeEvaluationStart = today,
                    sevenDaysBeforeEvaluatedThrough = today,
                    sevenDaysBeforeEvaluationReferenceDate = today,
                    deliverSevenDaysBefore = true,
                    exactLeadContentKnown = true,
                    reconcileSevenDaysBefore = true,
                ),
            ),
        )
        return preferences
    }

    private fun installClient(
        session: MobileSession,
        response: suspend (MobileHttpRequest) -> MobileHttpResponse,
    ): FakeSessionStore {
        val store = FakeSessionStore(session)
        MobileApiProvider.installInstrumentationInstance(
            MobileApiClient(
                sessionStore = store,
                keyManager = FakeSigningKey,
                // The worker also asks for the hall duties: a real answer without any, so that
                // each test's own answer is about the assignments alone.
                transport = { request ->
                    if (request.isForHallDuties()) {
                        MobileHttpResponse(200, noHallDutiesResponse())
                    } else {
                        response(request)
                    }
                },
            ),
        )
        return store
    }

    /**
     * Whether this is the assignment reminders' own read. In the evening hours of a reminder day
     * that is still owed, the worker also starts the report reminder, which reads the reports.
     */
    private fun MobileHttpRequest.isForAssignments(): Boolean = "/assignments" in url

    private fun MobileHttpRequest.isForHallDuties(): Boolean = "/hall-duties" in url

    private fun noHallDutiesResponse(): String {
        val monday = LocalDate.now(SITE_ZONE)
            .with(TemporalAdjusters.previousOrSame(DayOfWeek.MONDAY))
            .toString()
        return JSONObject()
            .put("canEdit", false)
            .put("ownGroupId", JSONObject.NULL)
            .put("thisWeek", monday)
            .put("from", monday)
            .put("sharedCongregation", "Other congregation")
            .put("groups", JSONArray())
            .put("weeks", JSONArray())
            .toString()
    }

    private fun participantSession(): MobileSession = MobileSession(
        server = "https://example.org/wp-json/clm-mobile/v1",
        deviceId = "participant-device-1",
        mode = DeviceMode.PARTICIPANT,
        scopes = listOf("assignments:self"),
        accessToken = "access-token",
        accessExpiresAt = "2030-01-01 00:15:00",
        refreshToken = "refresh-token",
        refreshExpiresAt = "2030-01-31 00:00:00",
    )

    private fun signedOverviewResponse(
        today: LocalDate,
        zone: ZoneId,
        items: JSONArray = JSONArray(),
    ): String {
        val weekStart = today.with(TemporalAdjusters.previousOrSame(DayOfWeek.MONDAY))
        val weekEnd = weekStart.plusDays(6)
        return JSONObject()
            .put("contractVersion", 2)
            .put("from", today.minusDays(10).toString())
            .put("to", today.plusDays(10).toString())
            .put("assignments", JSONArray())
            .put("supportAssignments", JSONArray())
            .put("serviceAssignments", JSONArray())
            .put("publicTalkAssignments", JSONArray())
            .put(
                "overview",
                JSONObject()
                    .put("contractVersion", 1)
                    .put(
                        "generatedAt",
                        today.atTime(12, 0).atZone(zone).toOffsetDateTime().toString(),
                    )
                    .put("timezone", zone.id)
                    .put("from", today.minusDays(10).toString())
                    .put("to", today.plusDays(10).toString())
                    .put("today", today.toString())
                    .put("weekStart", weekStart.toString())
                    .put("weekEnd", weekEnd.toString())
                    .put("revision", "b".repeat(64))
                    .put(
                        "counts",
                        JSONObject()
                            .put("today", 0)
                            .put("restOfWeek", 0)
                            .put("thisWeek", 0)
                            .put("upcoming", 0)
                            .put("past", 0)
                            .put("cancelled", 0)
                            .put("total", 0),
                    )
                    .put("items", items),
            )
            .toString()
    }

    private fun todayOverviewItem(today: LocalDate): JSONObject = JSONObject()
        .put("id", "meeting_part:admin-today")
        .put("occurrenceDate", today.toString())
        .put("type", "meeting_part")
        .put("title", "Bible reading")
        .put("role", "student")
        .put("roleLabel", "Student")
        .put("status", "active")
        .put("rescheduled", false)
        .put("circuitVisit", false)
        .put("bucket", "today")
        .put("revision", "e".repeat(64))

    private fun legacyEmptyAssignmentsResponse(): String = JSONObject()
        .put("from", LocalDate.now().minusDays(10).toString())
        .put("to", LocalDate.now().plusDays(10).toString())
        .put("assignments", JSONArray())
        .put("supportAssignments", JSONArray())
        .put("serviceAssignments", JSONArray())
        .put("publicTalkAssignments", JSONArray())
        .toString()

    private fun waitUntil(
        description: String,
        condition: () -> Boolean,
    ) {
        val deadline = System.nanoTime() + TimeUnit.SECONDS.toNanos(10)
        while (!condition()) {
            if (System.nanoTime() >= deadline) {
                throw AssertionError("Timed out waiting for $description")
            }
            InstrumentationRegistry.getInstrumentation().waitForIdleSync()
            Thread.sleep(20)
        }
    }

    private fun rawPreferences() = context.getSharedPreferences(
        "participant_notification_preferences_v1",
        Context.MODE_PRIVATE,
    )

    private fun grantNotificationPermission() {
        if (Build.VERSION.SDK_INT < Build.VERSION_CODES.TIRAMISU) return
        // Returns once it is granted; "pm grant" in a shell is still running when the worker looks.
        InstrumentationRegistry.getInstrumentation().uiAutomation
            .grantRuntimePermission(context.packageName, ParticipantNotificationContract.PERMISSION)
    }

    private class FakeSessionStore(
        private var session: MobileSession?,
    ) : MobileSessionStore {
        private var ownerEpoch = 1L
        private var recoveryReason: MobileRecoveryReason? = null

        // Mirrors an administrator's unlock-bound session key while Android is locked.
        @Volatile
        var locked = false

        override fun save(session: MobileSession) {
            ownerEpoch += 1
            this.session = session
        }

        override fun load(): MobileSession? {
            if (locked) throw CredentialDeviceLockedException()
            return session
        }

        override fun loadWithOwnership(): MobileSessionOwnership? {
            if (locked) throw CredentialDeviceLockedException()
            return session?.let { MobileSessionOwnership(it, ownerEpoch) }
        }

        override fun replaceIfOwned(
            ownership: MobileSessionOwnership,
            session: MobileSession,
        ): Boolean {
            if (ownership.epoch != ownerEpoch || ownership.session != this.session) return false
            this.session = session
            return true
        }

        override fun backgroundCredentialAccessState(
            mode: DeviceMode,
        ): BackgroundCredentialAccessState = BackgroundCredentialAccessState.COMPATIBLE

        override fun clear(deleteKey: Boolean) {
            ownerEpoch += 1
            session = null
        }

        override fun clearIfOwned(
            ownership: MobileSessionOwnership,
            deleteKey: Boolean,
        ): OwnedSessionClearResult {
            if (ownership.epoch != ownerEpoch || ownership.session != session) {
                return OwnedSessionClearResult(ownershipMatched = false)
            }
            clear(deleteKey)
            return OwnedSessionClearResult(ownershipMatched = true)
        }

        override fun recoveryRequiredReason(): MobileRecoveryReason? = recoveryReason

        override fun markRecoveryRequired(reason: MobileRecoveryReason): Boolean {
            recoveryReason = reason
            return true
        }

        override fun clearRecoveryRequired(reason: MobileRecoveryReason): Boolean {
            if (recoveryReason != reason) return false
            recoveryReason = null
            return true
        }

        override fun markRefreshStarted(ownership: MobileSessionOwnership): Boolean =
            ownership.epoch == ownerEpoch && ownership.session == session

        override fun cancelRefresh(ownership: MobileSessionOwnership): Boolean =
            ownership.epoch == ownerEpoch && session != null
    }

    private object FakeSigningKey : MobileSigningKey {
        override fun publicKeyBase64(mode: DeviceMode): String = "unused"

        override fun sign(bytes: ByteArray, mode: DeviceMode): ByteArray =
            ByteArray(64) { bytes.size.toByte() }

        override fun backgroundCredentialAccessState(
            mode: DeviceMode,
        ): BackgroundCredentialAccessState = BackgroundCredentialAccessState.COMPATIBLE

        override fun reset() = Unit
    }

    private companion object {
        val SITE_ZONE: ZoneId = ZoneId.of("Africa/Johannesburg")
    }
}

package za.org.congregationassistant.ui

import java.io.File
import java.util.concurrent.atomic.AtomicInteger
import kotlinx.coroutines.CompletableDeferred
import kotlinx.coroutines.async
import kotlinx.coroutines.coroutineScope
import kotlinx.coroutines.runBlocking
import kotlinx.coroutines.sync.Semaphore
import kotlinx.coroutines.sync.withPermit
import org.junit.Assert.assertEquals
import org.junit.Assert.assertFalse
import org.junit.Assert.assertNotNull
import org.junit.Assert.assertNull
import org.junit.Assert.assertTrue
import org.junit.Test
import za.org.congregationassistant.data.MobileApiClient

class ProgressiveStartupWaveTest {
    @Test
    fun adminStartupWavePlanCapsWave1AtMaxParallelRequests() {
        val fullPlan = ConnectedLoadPlan(
            schedule = true,
            ownAssignments = true,
            territoryCards = true,
            fieldService = true,
            territoryRequests = true,
            directory = true,
            emergency = true,
        )
        val fullStartup = adminStartupWavePlan(
            loadPlan = fullPlan,
            scheduleOnly = false,
            withFieldService = false,
            wantSelfReports = true,
        )
        assertEquals(MobileApiClient.MAX_PARALLEL_REQUESTS, fullStartup.wave1RequestCount)
        assertTrue(fullStartup.wave1Profile)
        assertTrue(fullStartup.wave1Schedule)
        assertTrue(fullStartup.wave1OwnAssignments)
        assertTrue(fullStartup.wave1Messages)
        assertFalse(fullStartup.wave1FieldService)
        assertTrue(fullStartup.hasWave2)
        assertEquals(
            setOf(
                AppTab.TERRITORIES,
                AppTab.FIELD_SERVICE,
                AppTab.DIRECTORY,
                AppTab.EMERGENCY,
                AppTab.HALL_DUTIES,
            ),
            fullStartup.wave2Tabs,
        )

        val scheduleWithFieldService = adminStartupWavePlan(
            loadPlan = fullPlan,
            scheduleOnly = true,
            withFieldService = true,
            wantSelfReports = true,
        )
        assertEquals(MobileApiClient.MAX_PARALLEL_REQUESTS, scheduleWithFieldService.wave1RequestCount)
        assertTrue(scheduleWithFieldService.wave1FieldService)
        assertFalse(scheduleWithFieldService.wave1Messages)
        assertFalse(scheduleWithFieldService.hasWave2)
        assertTrue(scheduleWithFieldService.wave2Tabs.isEmpty())
    }

    @Test
    fun participantStartupWavePlanCapsWave1AtMaxParallelRequests() {
        val fullParticipant = participantStartupWavePlan(
            includeOwnAssignments = true,
            scheduleOnly = false,
            wantSelfReports = true,
        )
        assertEquals(MobileApiClient.MAX_PARALLEL_REQUESTS, fullParticipant.wave1RequestCount)
        assertTrue(fullParticipant.hasWave2)
        assertEquals(setOf(AppTab.TERRITORIES, AppTab.HALL_DUTIES), fullParticipant.wave2Tabs)
        assertTrue(fullParticipant.wave2Inbox)
        assertTrue(fullParticipant.wave2PersonalTerritories)
        assertTrue(fullParticipant.wave2SelfReports)

        val withoutAssignments = participantStartupWavePlan(
            includeOwnAssignments = false,
            scheduleOnly = false,
            wantSelfReports = true,
        )
        assertEquals(3, withoutAssignments.wave1RequestCount)
        assertFalse(withoutAssignments.wave2Inbox)
        assertFalse(withoutAssignments.wave2PersonalTerritories)
        assertFalse(withoutAssignments.wave2SelfReports)
        assertTrue(withoutAssignments.wave2HallDuties)
        assertTrue(withoutAssignments.wave2TerritoryServant)

        val scheduleOnlyParticipant = participantStartupWavePlan(
            includeOwnAssignments = true,
            scheduleOnly = true,
            wantSelfReports = true,
        )
        assertEquals(MobileApiClient.MAX_PARALLEL_REQUESTS, scheduleOnlyParticipant.wave1RequestCount)
        assertFalse(scheduleOnlyParticipant.hasWave2)
        assertTrue(scheduleOnlyParticipant.wave2Tabs.isEmpty())
    }

    @Test
    fun twoWaveStartupCommitsOverviewWithinFourRequestsWhileSecondarySuspended() = runBlocking {
        val semaphore = Semaphore(MobileApiClient.MAX_PARALLEL_REQUESTS)
        val requestCount = AtomicInteger(0)
        val secondaryGate = CompletableDeferred<Unit>()
        val jobs = ViewModelJobRegistry()

        var loading = true
        var startupLoad = true
        var primaryData: List<String>? = null
        var secondaryData: List<String>? = null
        var activeUserDraft = "Unsaved edit"
        var requestsAtFirstCommit = -1

        val wave2Job = executeTwoWaveStartup(
            wave2Scope = this,
            registerWave2Job = { jobs.replace(ViewModelJobSlot.SECONDARY_LOAD, it) },
            fetchWave1 = {
                coroutineScope {
                    listOf("profile", "schedule", "ownAssignments", "messages").map { endpoint ->
                        async {
                            semaphore.withPermit {
                                requestCount.incrementAndGet()
                                endpoint
                            }
                        }
                    }.map { it.await() }
                }
            },
            commitWave1 = { wave1 ->
                requestsAtFirstCommit = requestCount.get()
                primaryData = wave1
                loading = false
                startupLoad = false
                true
            },
            runWave2 = {
                secondaryGate.await()
                val loaded = coroutineScope {
                    listOf("territories", "fieldService", "directory", "emergency", "hallDuties").map { endpoint ->
                        async {
                            semaphore.withPermit {
                                requestCount.incrementAndGet()
                                endpoint
                            }
                        }
                    }.map { it.await() }
                }
                secondaryData = loaded
            },
        )

        assertNotNull(wave2Job)
        // Wave 1 must have committed within MAX_PARALLEL_REQUESTS while Wave 2 is still suspended.
        assertEquals(MobileApiClient.MAX_PARALLEL_REQUESTS, requestsAtFirstCommit)
        assertFalse(loading)
        assertFalse(startupLoad)
        assertEquals(listOf("profile", "schedule", "ownAssignments", "messages"), primaryData)
        assertNull(secondaryData)
        assertEquals("Unsaved edit", activeUserDraft)

        secondaryGate.complete(Unit)
        wave2Job?.join()

        assertEquals(9, requestCount.get())
        assertEquals(
            listOf("territories", "fieldService", "directory", "emergency", "hallDuties"),
            secondaryData,
        )
        assertFalse(loading)
        assertFalse(startupLoad)
        assertEquals("Unsaved edit", activeUserDraft)
    }

    @Test
    fun twoWaveStartupCancelsWave2WhenSessionChangesBetweenWaves() = runBlocking {
        val secondaryStarted = CompletableDeferred<Unit>()
        val secondaryGate = CompletableDeferred<Unit>()
        val jobs = ViewModelJobRegistry()
        var activeDeviceId = "device-1"
        var committedDeviceId: String? = null

        val wave2Job = executeTwoWaveStartup(
            wave2Scope = this,
            registerWave2Job = { jobs.replace(ViewModelJobSlot.SECONDARY_LOAD, it) },
            fetchWave1 = { "device-1" },
            commitWave1 = { true },
            runWave2 = { deviceId ->
                secondaryStarted.complete(Unit)
                secondaryGate.await()
                if (activeDeviceId == deviceId) {
                    committedDeviceId = deviceId
                }
            },
        )

        assertNotNull(wave2Job)
        secondaryStarted.await()

        // Session switches to another device before Wave 2 settles.
        activeDeviceId = "device-2"
        jobs.cancel(ViewModelJobSlot.SECONDARY_LOAD)
        secondaryGate.complete(Unit)
        wave2Job?.join()

        assertTrue(wave2Job?.isCancelled == true)
        assertNull(committedDeviceId)
    }

    @Test
    fun twoWaveStartupSkipsWave2WhenCommitReturnsFalse() = runBlocking {
        val jobs = ViewModelJobRegistry()
        var wave2Ran = false

        val wave2Job = executeTwoWaveStartup(
            wave2Scope = this,
            registerWave2Job = { jobs.replace(ViewModelJobSlot.SECONDARY_LOAD, it) },
            fetchWave1 = { Unit },
            commitWave1 = { false },
            runWave2 = { wave2Ran = true },
        )

        assertNull(wave2Job)
        assertFalse(wave2Ran)
    }

    @Test
    fun mergeSecondaryTabErrorsScopesFailuresAndClearsOnRecovery() {
        val afterFirstWave = mergeSecondaryTabErrors(
            existing = emptyMap(),
            outcomes = mapOf(
                AppTab.DIRECTORY to "Directory failed to load.",
                AppTab.HALL_DUTIES to null,
            ),
        )
        assertEquals(mapOf(AppTab.DIRECTORY to "Directory failed to load."), afterFirstWave)

        val afterSecondFailure = mergeSecondaryTabErrors(
            existing = afterFirstWave,
            outcomes = mapOf(AppTab.EMERGENCY to "Emergency info failed to load."),
        )
        assertEquals(
            mapOf(
                AppTab.DIRECTORY to "Directory failed to load.",
                AppTab.EMERGENCY to "Emergency info failed to load.",
            ),
            afterSecondFailure,
        )

        val afterRecovery = mergeSecondaryTabErrors(
            existing = afterSecondFailure,
            outcomes = mapOf(AppTab.DIRECTORY to null),
        )
        assertEquals(mapOf(AppTab.EMERGENCY to "Emergency info failed to load."), afterRecovery)
    }

    @Test
    fun appViewModelSeparatesWave1FromWave2AndLazySelectTab() {
        val source = appViewModelSource()

        val adminWave1 = source
            .substringAfter("private suspend fun loadConnectedDataNow(")
            .substringBefore("private suspend fun loadAdminSecondaryData(")
        assertTrue(adminWave1.contains("adminStartupWavePlan("))
        assertTrue(adminWave1.contains("loading = false,"))
        assertTrue(adminWave1.contains("startupLoad = false,"))
        assertTrue(adminWave1.contains("loadAdminSecondaryData("))
        assertFalse("Wave 1 admin load must not block on api.territories()", adminWave1.contains("api.territories()"))
        assertFalse("Wave 1 admin load must not block on api.directory()", adminWave1.contains("api.directory()"))
        assertFalse("Wave 1 admin load must not block on api.emergency()", adminWave1.contains("api.emergency()"))
        assertFalse("Wave 1 admin load must not block on api.hallDuties()", adminWave1.contains("api.hallDuties()"))

        val adminWave2 = source
            .substringAfter("private suspend fun loadAdminSecondaryData(")
            .substringBefore("private suspend fun loadParticipantData(")
        assertTrue(adminWave1.contains("ViewModelJobSlot.SECONDARY_LOAD"))
        assertTrue(adminWave2.contains("api.directory()"))

        val participantWave1 = source
            .substringAfter("private suspend fun loadParticipantData(")
            .substringBefore("private fun loadParticipantSecondaryData(")
        assertTrue(participantWave1.contains("participantStartupWavePlan("))
        assertTrue(participantWave1.contains("loading = false,"))
        assertTrue(participantWave1.contains("startupLoad = false,"))
        assertTrue(participantWave1.contains("loadParticipantSecondaryData("))
        assertFalse("Wave 1 participant load must not block on api.hallDuties()", participantWave1.contains("api.hallDuties()"))
        assertFalse("Wave 1 participant load must not block on api.territoryServant()", participantWave1.contains("api.territoryServant()"))
        assertFalse("Wave 1 participant load must not block on api.selfReports()", participantWave1.contains("api.selfReports()"))

        val participantWave2 = source
            .substringAfter("private fun loadParticipantSecondaryData(")
            .substringBefore("private fun loadedTerritoryServant(")
        assertTrue(participantWave2.contains("ViewModelJobSlot.SECONDARY_LOAD"))

        val selectTabBody = source
            .substringAfter("fun selectTab(tab: AppTab)")
            .substringBefore("fun selectScheduleTab(")
        assertTrue(selectTabBody.contains("AppTab.TERRITORIES"))
        assertTrue(selectTabBody.contains("AppTab.DIRECTORY"))
        assertTrue(selectTabBody.contains("AppTab.EMERGENCY"))
        assertTrue(selectTabBody.contains("AppTab.HALL_DUTIES"))
        assertTrue(selectTabBody.contains("AppTab.FIELD_SERVICE"))
    }

    private fun appViewModelSource(): String {
        val candidates = listOf(
            File("src/main/java/za/org/congregationassistant/ui/AppViewModel.kt"),
            File("app/src/main/java/za/org/congregationassistant/ui/AppViewModel.kt"),
            File("android-app/app/src/main/java/za/org/congregationassistant/ui/AppViewModel.kt"),
        )
        return candidates.first(File::isFile).readText()
    }
}

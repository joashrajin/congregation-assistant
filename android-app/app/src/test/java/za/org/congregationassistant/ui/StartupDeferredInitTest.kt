package za.org.congregationassistant.ui

import android.app.Application
import android.content.Context
import android.content.SharedPreferences
import java.io.File
import java.nio.file.Files
import java.nio.file.Path
import java.security.KeyStoreException
import org.junit.Assert.assertEquals
import org.junit.Assert.assertFalse
import org.junit.Assert.assertTrue
import org.junit.Assert.fail
import org.junit.Test
import za.org.congregationassistant.data.KeystoreOfflineMapCipher
import za.org.congregationassistant.notifications.ParticipantNotificationCoordinator
import za.org.congregationassistant.notifications.ParticipantNotificationPublisher

class StartupDeferredInitTest {
    private class RecordingApplication : Application() {
        val openedPreferences = mutableListOf<String>()
        var noBackupFilesDirCalls = 0

        override fun getApplicationContext(): Context = this

        override fun getSharedPreferences(name: String, mode: Int): SharedPreferences {
            openedPreferences += name
            throw AssertionError("Unexpected synchronous SharedPreferences access during construction: $name")
        }

        override fun getNoBackupFilesDir(): File {
            noBackupFilesDirCalls += 1
            throw AssertionError("Unexpected synchronous noBackupFilesDir access during construction")
        }
    }

    @Test
    fun `KeystoreOfflineMapCipher does not load AndroidKeyStore in constructor and loads on first operation`() {
        // On the host JVM there is no AndroidKeyStore provider; eager loading in the
        // constructor would throw KeyStoreException immediately.
        val cipher = KeystoreOfflineMapCipher(alias = "test-lazy-alias")

        assertLoadsAndroidKeyStore("encrypt") { cipher.encrypt(byteArrayOf(1, 2, 3)) }
        assertLoadsAndroidKeyStore("decrypt") { cipher.decrypt(ByteArray(32) { it.toByte() }) }
        assertLoadsAndroidKeyStore("destroyKey") { cipher.destroyKey() }
    }

    @Test
    fun `ParticipantNotificationCoordinator and Publisher perform zero SharedPreferences or WorkManager calls on construction`() {
        val app = RecordingApplication()

        ParticipantNotificationCoordinator(app)
        val publisher = ParticipantNotificationPublisher(app)

        assertTrue("Expected zero SharedPreferences opens on construction", app.openedPreferences.isEmpty())
        assertEquals(0, app.noBackupFilesDirCalls)

        // Calling reconcilePendingCleanup() must explicitly read the cleanup store.
        try {
            publisher.reconcilePendingCleanup()
            fail("Expected reconcilePendingCleanup() to access participant_notification_cleanup SharedPreferences")
        } catch (_: AssertionError) {
            // Expected from RecordingApplication.getSharedPreferences
        }
        assertEquals(listOf("participant_notification_cleanup_v1"), app.openedPreferences)
    }

    @Test
    fun `AppViewModel construction performs zero Keystore loads, SharedPreferences opens, or noBackupFilesDir lookups`() {
        val app = RecordingApplication()

        // AppViewModel property initializers execute before init { viewModelScope.launch ... }.
        // If any property eagerly opens SharedPreferences, Keystore, or noBackupFilesDir,
        // RecordingApplication throws AssertionError or KeyStoreException.
        try {
            AppViewModel(app)
        } catch (error: AssertionError) {
            throw error
        } catch (error: KeyStoreException) {
            throw AssertionError("AppViewModel constructor must not load AndroidKeyStore", error)
        } catch (_: Throwable) {
            // viewModelScope.launch uses Dispatchers.Main which is unavailable on host JVM.
        }

        assertTrue(
            "AppViewModel construction must not open SharedPreferences, but opened: ${app.openedPreferences}",
            app.openedPreferences.isEmpty(),
        )
        assertEquals(
            "AppViewModel construction must not resolve noBackupFilesDir",
            0,
            app.noBackupFilesDirCalls,
        )
    }

    @Test
    fun `AppViewModel defers startup stores and moves cleanup reconciliation and report prompt read to readConnectionAtOpen`() {
        val viewModelSource = Files.readString(
            findRepositoryFile("android-app/app/src/main/java/za/org/congregationassistant/ui/AppViewModel.kt"),
        )
        val classHeader = viewModelSource
            .substringAfter("class AppViewModel(application: Application)")
            .substringBefore("private fun readConnectionAtOpen()")

        listOf(
            "private val api: MobileApiClient by lazy",
            "private val notificationCoordinator: ParticipantNotificationCoordinator by lazy",
            "private val offlineMaps: OfflineTerritoryMapStore by lazy",
            "private val offlineSnapshot: OfflineSnapshotStore by lazy",
            "private val offlineCopyPreference: OfflineCopyPreferenceStore by lazy",
            "private val textScalePreference: TextScalePreferenceStore by lazy",
            "private val notificationPrompts: NotificationPromptStore by lazy",
            "private val monthlyReportPrompt: MonthlyReportPromptStore by lazy",
            "var monthlyReportPromptHiddenFor: YearMonth? by androidx.compose.runtime.mutableStateOf(null)",
        ).forEach { expected ->
            assertTrue("Expected AppViewModel to contain `$expected`", classHeader.contains(expected))
        }
        assertFalse(
            "monthlyReportPromptHiddenFor must not read SharedPreferences at construction",
            classHeader.contains("mutableStateOf(monthlyReportPrompt.hiddenFor())"),
        )

        val readAtOpen = viewModelSource
            .substringAfter("private fun readConnectionAtOpen(): ConnectionAtOpen {")
            .substringBefore("private fun openConnection(opening: ConnectionAtOpen) {")
        assertTrue(
            "readConnectionAtOpen must reconcile pending notification cleanup on Dispatchers.IO",
            readAtOpen.contains("notificationCoordinator.reconcilePendingCleanup()"),
        )
        assertTrue(
            "readConnectionAtOpen must read monthlyReportPrompt.hiddenFor() on Dispatchers.IO",
            readAtOpen.contains("monthlyReportPromptHiddenFor = monthlyReportPrompt.hiddenFor()"),
        )

        val openConnection = viewModelSource
            .substringAfter("private fun openConnection(opening: ConnectionAtOpen) {")
            .substringBefore("fun pair(")
        val assignIndex = openConnection.indexOf("monthlyReportPromptHiddenFor = opening.monthlyReportPromptHiddenFor")
        val refreshIndex = openConnection.indexOf("startRefresh(")
        assertTrue("openConnection must assign monthlyReportPromptHiddenFor", assignIndex >= 0)
        assertTrue("openConnection must call startRefresh", refreshIndex >= 0)
        assertTrue(
            "openConnection must apply monthlyReportPromptHiddenFor before startRefresh checks reportPromptWanted",
            assignIndex < refreshIndex,
        )
    }

    @Test
    fun `AppViewModel preloads startup notification and push state in readConnectionAtOpen without main-thread refreshes`() {
        val viewModelSource = Files.readString(
            findRepositoryFile("android-app/app/src/main/java/za/org/congregationassistant/ui/AppViewModel.kt"),
        )

        val connectionAtOpen = viewModelSource
            .substringAfter("private class ConnectionAtOpen(")
            .substringBefore("private fun readConnectionAtOpen(): ConnectionAtOpen {")
        listOf(
            "val messageNotifications: MessageNotificationUiState",
            "val inboxNotifications: InboxNotificationUiState",
            "val instantAlerts: InstantAlertUiState",
            "val notificationAccess: NotificationAccessUiState",
        ).forEach { expected ->
            assertTrue("ConnectionAtOpen must carry `$expected`", connectionAtOpen.contains(expected))
        }

        val readAtOpen = viewModelSource
            .substringAfter("private fun readConnectionAtOpen(): ConnectionAtOpen {")
            .substringBefore("private fun openConnection(opening: ConnectionAtOpen) {")
        listOf(
            "messageNotifications = readMessageNotificationState()",
            "inboxNotifications = readInboxNotificationState()",
            "instantAlerts = readInstantAlertState()",
            "notificationAccess = readNotificationAccessState(",
        ).forEach { expected ->
            assertTrue("readConnectionAtOpen must preload `$expected` on Dispatchers.IO", readAtOpen.contains(expected))
        }

        val openConnection = viewModelSource
            .substringAfter("private fun openConnection(opening: ConnectionAtOpen) {")
            .substringBefore("fun pair(")
        listOf(
            "messageNotifications = opening.messageNotifications",
            "inboxNotifications = opening.inboxNotifications",
            "instantAlerts = opening.instantAlerts",
            "notificationAccess = notificationAccess",
        ).forEach { expected ->
            assertTrue("openConnection must apply preloaded `$expected`", openConnection.contains(expected))
        }
        listOf(
            "refreshMessageNotificationState()",
            "refreshInboxNotificationState()",
            "refreshInstantAlertState()",
            "refreshNotificationAccess()",
        ).forEach { forbidden ->
            assertFalse(
                "openConnection must not call main-thread `$forbidden` during cold start",
                openConnection.contains(forbidden),
            )
        }
    }

    @Test
    fun `AppViewModel offloads disconnect cleanup IO to serialized NonCancellable Dispatchers IO and awaits it in pair`() {
        val viewModelSource = Files.readString(
            findRepositoryFile("android-app/app/src/main/java/za/org/congregationassistant/ui/AppViewModel.kt"),
        )

        val clearConnection = viewModelSource
            .substringAfter("private fun clearConnectionLocalData() {")
            .substringBefore("\n    }\n")
        val launchMarker = "val cleanup = viewModelScope.launch(NonCancellable + Dispatchers.IO) {"
        assertTrue(
            "clearConnectionLocalData must launch serialized cleanup on NonCancellable + Dispatchers.IO",
            clearConnection.contains(launchMarker),
        )

        val mainThreadPart = clearConnection.substringBefore(launchMarker)
        val ioPart = clearConnection.substringAfter(launchMarker)

        listOf(
            "jobs.cancelAll(includeAdminCredentialRefresh = true)",
            "offlineMaps.markErased()",
            "offlineSnapshot.markErased()",
            "monthlyReportPromptHiddenFor = null",
            "missingReportsHiddenFor = null",
        ).forEach { expected ->
            assertTrue(
                "clearConnectionLocalData must keep atomic in-memory reset `$expected` on Main",
                mainThreadPart.contains(expected),
            )
        }

        listOf(
            "notificationCoordinator.clearForDisconnect()",
            "offlineMaps.clear()",
            "offlineSnapshot.clear()",
            "SharedReportFiles.purge(",
            "CongregationMessageWorkScheduler.cancel(",
            "CongregationMessageInbox.clear(",
            "InboxNotificationWorkScheduler.cancel(",
            "InboxNotificationCoordinator.clear(",
            "PushSync.clear(",
            "monthlyReportPrompt.clear()",
        ).forEach { blockingCall ->
            assertFalse(
                "clearConnectionLocalData must not run `$blockingCall` on the main thread",
                mainThreadPart.contains(blockingCall),
            )
            assertTrue(
                "clearConnectionLocalData must run `$blockingCall` inside NonCancellable + Dispatchers.IO",
                ioPart.contains(blockingCall),
            )
        }
        assertTrue(
            "clearConnectionLocalData must serialize consecutive cleanups with previousCleanup?.join()",
            ioPart.contains("previousCleanup?.join()"),
        )
        assertTrue(
            "clearConnectionLocalData must preserve offlineMapsRemoval coordination",
            ioPart.contains("connectionCleanup = cleanup") && ioPart.contains("offlineMapsRemoval = cleanup"),
        )

        val pairMethod = viewModelSource
            .substringAfter("fun pair(")
            .substringBefore("fun refresh()")
        val joinIndex = pairMethod.indexOf("connectionCleanup?.join()")
        val defaultsIndex = pairMethod.indexOf("notificationCoordinator.setReminderDefaultsDue(true)")
        val loadIndex = pairMethod.indexOf("loadConnectedData()")
        assertTrue("pair() must await connectionCleanup?.join()", joinIndex >= 0)
        assertTrue(
            "pair() must await connectionCleanup before the new connection is stored",
            joinIndex < pairMethod.indexOf("api.pair("),
        )
        assertTrue(
            "pair() must also await a cleanup that started while it was connecting",
            pairMethod.substringAfter("api.pair(").contains("connectionCleanup?.join()"),
        )
        assertTrue("pair() must await connectionCleanup before setting reminder defaults", joinIndex < defaultsIndex)
        assertTrue("pair() must await connectionCleanup before loadConnectedData()", joinIndex < loadIndex)

        val keepSaved = viewModelSource
            .substringAfter("private fun keepSavedCopy(")
            .substringBefore("private suspend fun forgetSavedCopiesNotPermitted(")
        val eraseCountIndex = keepSaved.indexOf("val eraseCount = offlineSnapshot.eraseCount()")
        val launchIoIndex = keepSaved.indexOf("viewModelScope.launch(Dispatchers.IO)")
        assertTrue("keepSavedCopy must capture offlineSnapshot.eraseCount() before launching IO", eraseCountIndex in 0 until launchIoIndex)
        assertTrue("keepSavedCopy must pass ifEraseCount to offlineSnapshot.save()", keepSaved.contains("ifEraseCount = eraseCount"))
    }

    @Test
    fun `notification coordinator, publisher, and background workers defer init and reconcile cleanup explicitly`() {
        val coordinatorSource = Files.readString(
            findRepositoryFile("android-app/app/src/main/java/za/org/congregationassistant/notifications/ParticipantNotificationCoordinator.kt"),
        )
        listOf(
            "private val preferences by lazy",
            "private val scheduler by lazy",
            "private val publisher by lazy",
            "fun reconcilePendingCleanup()",
        ).forEach { expected ->
            assertTrue("Expected ParticipantNotificationCoordinator to contain `$expected`", coordinatorSource.contains(expected))
        }

        val publisherSource = Files.readString(
            findRepositoryFile("android-app/app/src/main/java/za/org/congregationassistant/notifications/ParticipantNotificationPublisher.kt"),
        )
        assertFalse(
            "ParticipantNotificationPublisher must not synchronously read cleanupDebts in init",
            publisherSource.contains("init {\n        val cleanupDebts = cleanupStore.cleanupDebts()"),
        )
        assertTrue(
            "ParticipantNotificationPublisher must expose reconcilePendingCleanup()",
            publisherSource.contains("fun reconcilePendingCleanup()"),
        )

        val assignmentWorkerSource = Files.readString(
            findRepositoryFile("android-app/app/src/main/java/za/org/congregationassistant/notifications/ParticipantAssignmentNotificationWorker.kt"),
        )
        assertTrue(
            "ParticipantAssignmentNotificationWorker must call publisher.reconcilePendingCleanup()",
            assignmentWorkerSource.contains("publisher.reconcilePendingCleanup()"),
        )

        val reportWorkerSource = Files.readString(
            findRepositoryFile("android-app/app/src/main/java/za/org/congregationassistant/notifications/MonthlyReportReminders.kt"),
        )
        assertTrue(
            "MonthlyReportReminderWorker must call publisher.reconcilePendingCleanup()",
            reportWorkerSource.contains("publisher.reconcilePendingCleanup()"),
        )
    }

    @Test
    fun `AppViewModel insecureAdminAccessMessage uses lock-free cached credential state and refreshes on IO`() {
        val viewModelSource = Files.readString(
            findRepositoryFile("android-app/app/src/main/java/za/org/congregationassistant/ui/AppViewModel.kt"),
        )

        val insecureMessage = viewModelSource
            .substringAfter("private fun insecureAdminAccessMessage(mode: DeviceMode?): String? {")
            .substringBefore("private fun blockInsecureAdminAccess(")
        assertTrue(
            "insecureAdminAccessMessage must read lock-free cachedBackgroundCredentialAccessState",
            insecureMessage.contains("api.cachedBackgroundCredentialAccessState(mode)"),
        )
        assertFalse(
            "insecureAdminAccessMessage must not call synchronous live api.backgroundCredentialAccessState() on the main thread",
            insecureMessage.contains("api.backgroundCredentialAccessState()"),
        )
        assertTrue(
            "insecureAdminAccessMessage must keep synchronous deviceSecurityPolicy.isDeviceSecure() check",
            insecureMessage.contains("deviceSecurityPolicy.isDeviceSecure()"),
        )

        val readAtOpen = viewModelSource
            .substringAfter("private fun readConnectionAtOpen(): ConnectionAtOpen {")
            .substringBefore("private fun openConnection(opening: ConnectionAtOpen) {")
        assertTrue(
            "readConnectionAtOpen must prime credential access state on Dispatchers.IO",
            readAtOpen.contains("api.backgroundCredentialAccessState()"),
        )

        val onResume = viewModelSource
            .substringAfter("fun onResume() {")
            .substringBefore("fun selectTab(")
        assertTrue(
            "onResume must trigger background Dispatchers.IO refresh of admin credential access state",
            onResume.contains("refreshAdminCredentialAccessOnResume(session)"),
        )

        val refreshOnResume = viewModelSource
            .substringAfter("private fun refreshAdminCredentialAccessOnResume(session: MobileSession) {")
            .substringBefore("private fun insecureAdminAccessMessage(")
        assertTrue(
            "refreshAdminCredentialAccessOnResume must run live check on Dispatchers.IO",
            refreshOnResume.contains("withContext(Dispatchers.IO)") &&
                refreshOnResume.contains("api.backgroundCredentialAccessState()"),
        )
        assertTrue(
            "refreshAdminCredentialAccessOnResume must call blockInsecureAdminAccess on REPAIR_REQUIRED",
            refreshOnResume.contains("blockInsecureAdminAccess(session.mode)"),
        )

        val answerTooLate = viewModelSource
            .substringAfter("private suspend fun answerArrivedTooLate(session: MobileSession): Boolean {")
            .substringBefore("fun refreshConnections()")
        assertTrue(
            "answerArrivedTooLate must look at the keys on Dispatchers.IO and ask again before it blocks",
            answerTooLate.contains("withContext(Dispatchers.IO) { insecureAdminAccessMessage(session.mode) } != null") &&
                answerTooLate.contains("adminAccess.blocksOnceAsked(session.mode)"),
        )
    }

    @Test
    fun `AppViewModel empties an administrator's screens only through the guard that asks the key store again`() {
        val viewModel = Files.readString(
            findRepositoryFile("android-app/app/src/main/java/za/org/congregationassistant/ui/AppViewModel.kt"),
        )
        fun body(start: String): String {
            assertTrue(start, viewModel.contains(start))
            return viewModel.substringAfter(start).substringBefore("\n    }\n")
        }
        val wiring = viewModel.substringAfter("private val adminAccess = AdminAccessGuard(").substringBefore("\n    )\n")
        assertTrue(wiring.contains("message = ::insecureAdminAccessMessage,"))
        assertTrue(wiring.contains("ask = { api.backgroundCredentialAccessState() },"))
        assertTrue(wiring.contains("clear = ::clearInsecureAdminScreens,"))
        assertTrue(wiring.contains("if (!hasConnectedData()) startRefresh(automatic = false)"))
        // Its own declaration and the guard: nothing else empties the screens.
        assertEquals(2, Regex("clearInsecureAdminScreens\\b").findAll(viewModel).count())
        assertTrue(viewModel.contains("startAgain: () -> Unit = {}): Boolean =\n        adminAccess.blocks(mode, startAgain)"))

        // What the app opens on, or a notification asked for, is not lost to the question.
        assertTrue(body("private fun startRefresh(").contains("{ startRefresh(automatic, keepNotice, startup) }"))
        assertTrue(body("fun onResume() {").contains("keepNoticeOnResume = keepNotice\n                onResume()"))
        assertTrue(body("fun selectTab(tab: AppTab) {").contains("{ selectTab(tab) }"))
        assertTrue(body("fun openInbox() {").contains("blockInsecureAdminAccess(session.mode, ::openInbox)"))
        assertTrue(body("private fun readAskedMessages() {").contains("messagesAskedAt = askedAt\n                readAskedMessages()"))

        // A coroutine has marked something busy already, so it waits for the answer instead.
        assertFalse(Regex("blockInsecureAdminAccess\\([^\\n]*return@").containsMatchIn(viewModel))
        listOf(
            "private suspend fun loadConnectedDataNow(",
            "suspend fun loadPioneerHoursForReport(",
            "suspend fun carryForwardPioneerHoursForReport(",
        ).forEach { suspending ->
            assertTrue(suspending, body(suspending).contains("adminAccess.blocksOnceAsked("))
            assertFalse(suspending, body(suspending).contains("blockInsecureAdminAccess("))
        }
        assertTrue(body("private fun restoreSavedCopy(").contains("adminAccess.reasonOnceAsked(session.mode) != null"))
        assertTrue(body("fun saveTerritoryMapsOffline() {").substringAfter("jobs.replace(ViewModelJobSlot.OFFLINE_MAPS_SAVE, viewModelScope.launch {").let {
            it.contains("adminAccess.blocksOnceAsked(session.mode)") && !it.contains("blockInsecureAdminAccess(")
        })

        // While the key store is asked again no page, dialog or share sheet of the connection shows.
        val opened = Files.readString(
            findRepositoryFile("android-app/app/src/main/java/za/org/congregationassistant/CongregationAssistantApp.kt"),
        ).substringAfter("private fun OpenedApp(viewModel: AppViewModel) {")
        val hidden = opened.indexOf("if (viewModel.connectedDataHidden) {\n        ConnectionCheckLoading()\n        return\n    }")
        assertTrue(hidden > 0)
        assertTrue(hidden < opened.indexOf("ConnectedApp(viewModel)"))
        assertTrue(hidden < opened.indexOf("PdfShareEffect("))
        assertTrue(hidden < opened.indexOf("SwapCandidateDialog("))
    }

    private fun assertLoadsAndroidKeyStore(operation: String, block: () -> Unit) {
        try {
            block()
            fail("Expected $operation to attempt loading AndroidKeyStore on JVM")
        } catch (_: KeyStoreException) {
            // Expected on host JVM where AndroidKeyStore is not registered.
        }
    }

    private fun findRepositoryFile(relativePath: String): Path {
        var current: Path? = Path.of("").toAbsolutePath().normalize()
        while (current != null) {
            val candidate = current.resolve(relativePath)
            if (Files.isRegularFile(candidate)) return candidate
            current = current.parent
        }
        error("Repository file not found: $relativePath")
    }
}

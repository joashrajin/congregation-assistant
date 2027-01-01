package za.org.congregationassistant.notifications

import android.app.Application
import android.content.Context
import android.content.SharedPreferences
import java.nio.file.Files
import java.nio.file.Path
import java.security.KeyStoreException
import java.util.concurrent.atomic.AtomicBoolean
import java.util.concurrent.atomic.AtomicInteger
import java.util.concurrent.atomic.AtomicReference
import kotlinx.coroutines.Dispatchers
import kotlinx.coroutines.runBlocking
import kotlinx.coroutines.withContext
import org.junit.Assert.assertEquals
import org.junit.Assert.assertFalse
import org.junit.Assert.assertNotEquals
import org.junit.Assert.assertTrue
import org.junit.Test
import za.org.congregationassistant.data.BackgroundCredentialAccessState
import za.org.congregationassistant.data.BackgroundCredentialKeyKind
import za.org.congregationassistant.data.BackgroundCredentialKeyPolicy
import za.org.congregationassistant.data.DeviceKeyManager
import za.org.congregationassistant.data.DeviceMode
import za.org.congregationassistant.data.MobileApiClient
import za.org.congregationassistant.data.MobileSession
import za.org.congregationassistant.data.SecureSessionStore
import za.org.congregationassistant.data.SecureSessionStoreCacheTest.InMemorySharedPreferences
import za.org.congregationassistant.data.SelfReportOverview
import za.org.congregationassistant.data.SessionEnvelopeCipher
import za.org.congregationassistant.data.SessionStorageKeyMissingException
import za.org.congregationassistant.data.SigningKeyBackend

class ParticipantNotificationCoordinatorTest {
    private class StubApplication : Application() {
        override fun getApplicationContext(): Context = this
    }

    private enum class AliasAnswer {
        PRESENT,
        MISSING,
        THROWS,
    }

    private class CountingSigningKeyBackend : SigningKeyBackend {
        val aliasPresent = AtomicBoolean(false)
        val answer = AtomicReference(AliasAnswer.PRESENT)
        val aliasExistsCount = AtomicInteger(0)

        override fun aliasExists(): Boolean {
            aliasExistsCount.incrementAndGet()
            return when (answer.get()) {
                AliasAnswer.THROWS -> throw KeyStoreException("Transient keystore error")
                AliasAnswer.MISSING -> false
                else -> aliasPresent.get()
            }
        }

        override fun publicKeyEncoded(): ByteArray? =
            if (aliasPresent.get()) byteArrayOf(1, 2, 3, 4) else null

        override fun sign(bytes: ByteArray): ByteArray = ByteArray(64) { 1 }

        override fun generateKeyPair(mode: DeviceMode, strongBox: Boolean) {
            aliasPresent.set(true)
        }

        override fun deleteKey() {
            aliasPresent.set(false)
        }
    }

    private class CountingEnvelopeCipher(
        private val preferences: SharedPreferences,
        private val sdkInt: Int,
    ) : SessionEnvelopeCipher {
        val aliasPresent = AtomicBoolean(false)
        val answer = AtomicReference(AliasAnswer.PRESENT)
        val aliasExistsCount = AtomicInteger(0)
        private val stored = AtomicReference<MobileSession?>(null)

        override fun encrypt(session: MobileSession, newPairing: Boolean): String {
            if (newPairing || !aliasPresent.get()) {
                aliasPresent.set(true)
                check(
                    BackgroundCredentialKeyPolicy.recordNewCompatibleKey(
                        preferences,
                        BackgroundCredentialKeyKind.SESSION_ENCRYPTION,
                        session.mode,
                        sdkInt = sdkInt,
                    ),
                )
            }
            stored.set(session)
            return "enc:${session.deviceId}"
        }

        override fun decrypt(encoded: String): MobileSession {
            if (!aliasPresent.get()) throw SessionStorageKeyMissingException()
            return stored.get() ?: error("Missing session")
        }

        override fun aliasExists(): Boolean {
            aliasExistsCount.incrementAndGet()
            return when (answer.get()) {
                AliasAnswer.THROWS -> throw KeyStoreException("Transient keystore error")
                AliasAnswer.MISSING -> false
                else -> aliasPresent.get()
            }
        }

        override fun deleteKey() {
            aliasPresent.set(false)
            stored.set(null)
        }
    }

    private data class TestHarness(
        val coordinator: ParticipantNotificationCoordinator,
        val api: MobileApiClient,
        val preferences: ParticipantNotificationPreferences,
        val envelopeCipher: CountingEnvelopeCipher,
        val signingBackend: CountingSigningKeyBackend,
        val credentialAccessChecks: AtomicInteger,
        val cancelAllCount: AtomicInteger,
        val immediateAssignmentCount: AtomicInteger,
        val successorAssignmentCount: AtomicInteger,
        val reportCatchUpCount: AtomicInteger,
        val reportScheduleCount: AtomicInteger,
        val reportCancelCount: AtomicInteger,
    ) {
        fun resetKeystoreCounters() {
            credentialAccessChecks.set(0)
            envelopeCipher.aliasExistsCount.set(0)
            signingBackend.aliasExistsCount.set(0)
        }

        fun totalKeystoreAliasChecks(): Int =
            envelopeCipher.aliasExistsCount.get() + signingBackend.aliasExistsCount.get()
    }

    private fun createHarness(
        permissionState: NotificationPermissionState = NotificationPermissionState.GRANTED,
    ): TestHarness {
        val sessionPrefs = InMemorySharedPreferences()
        val notificationPrefsRaw = InMemorySharedPreferences()
        val notificationPrefs = ParticipantNotificationPreferences(notificationPrefsRaw)
        val envelopeCipher = CountingEnvelopeCipher(sessionPrefs, sdkInt = 35)
        val store = SecureSessionStore(
            preferences = sessionPrefs,
            sdkInt = 35,
            isDeviceLocked = { false },
            envelopeCipher = envelopeCipher,
        )
        val signingBackend = CountingSigningKeyBackend()
        val keyManager = DeviceKeyManager(
            preferences = sessionPrefs,
            sdkInt = 35,
            backend = signingBackend,
        )
        keyManager.publicKeyBase64(DeviceMode.PARTICIPANT)
        store.save(participantSession())
        val api = MobileApiClient(sessionStore = store, keyManager = keyManager)

        val credentialAccessChecks = AtomicInteger(0)
        val cancelAllCount = AtomicInteger(0)
        val immediateAssignmentCount = AtomicInteger(0)
        val successorAssignmentCount = AtomicInteger(0)
        val reportCatchUpCount = AtomicInteger(0)
        val reportScheduleCount = AtomicInteger(0)
        val reportCancelCount = AtomicInteger(0)

        val coordinator = ParticipantNotificationCoordinator(
            context = StubApplication(),
            preferencesProvider = { notificationPrefs },
            schedulerProvider = { error("WorkManager scheduler should not be instantiated in JVM unit test") },
            publisherProvider = { error("NotificationPublisher should not be instantiated in JVM unit test") },
            credentialAccessStateProvider = {
                credentialAccessChecks.incrementAndGet()
                api.backgroundCredentialAccessState()
            },
            currentSessionProvider = { api.currentSession() },
            permissionStateProvider = { permissionState },
            cancelAllNotifications = { cancelAllCount.incrementAndGet() },
            cancelDisabledNotifications = { _, _ -> },
            cancelMonthlyReportNotification = { },
            enqueueImmediateAssignmentWork = { immediateAssignmentCount.incrementAndGet() },
            enqueueSuccessorAssignmentWork = { _, _, _ -> successorAssignmentCount.incrementAndGet() },
            enqueueReportCatchUp = { reportCatchUpCount.incrementAndGet() },
            scheduleMonthlyReportWork = { _, _, _, _ -> reportScheduleCount.incrementAndGet() },
            enqueueImmediateMonthlyReportWork = { },
            cancelMonthlyReportWork = { reportCancelCount.incrementAndGet() },
        )

        return TestHarness(
            coordinator = coordinator,
            api = api,
            preferences = notificationPrefs,
            envelopeCipher = envelopeCipher,
            signingBackend = signingBackend,
            credentialAccessChecks = credentialAccessChecks,
            cancelAllCount = cancelAllCount,
            immediateAssignmentCount = immediateAssignmentCount,
            successorAssignmentCount = successorAssignmentCount,
            reportCatchUpCount = reportCatchUpCount,
            reportScheduleCount = reportScheduleCount,
            reportCancelCount = reportCancelCount,
        )
    }

    private fun participantSession() = MobileSession(
        server = "https://example.invalid/wp-json/clm-mobile/v1",
        deviceId = "device-test-1",
        mode = DeviceMode.PARTICIPANT,
        scopes = listOf("schedule:read", ParticipantNotificationContract.ASSIGNMENT_SCOPE),
        accessToken = "AAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAA",
        accessExpiresAt = "2026-12-31 23:59:59",
        refreshToken = "BBBBBBBBBBBBBBBBBBBBBBBBBBBBBBBBBBBBBBBBBBB",
        refreshExpiresAt = "9999-12-31 23:59:59",
    )

    @Test
    fun `updateSettings performs at most one backgroundCredentialAccessState check and two Keystore alias checks`() {
        val harness = createHarness()
        harness.resetKeystoreCounters()

        val result = harness.coordinator.updateSettings(
            ParticipantNotificationSettings(
                oneDayBeforeEnabled = true,
                dailyEnabled = true,
                monthlyReportEnabled = true,
            ),
        )

        assertEquals(NotificationSettingsUpdateResult.SCHEDULED, result)
        assertEquals(1, harness.credentialAccessChecks.get())
        assertEquals(1, harness.envelopeCipher.aliasExistsCount.get())
        assertEquals(1, harness.signingBackend.aliasExistsCount.get())
        assertEquals(2, harness.totalKeystoreAliasChecks())
        assertTrue(harness.preferences.settings().dailyEnabled)
        assertTrue(harness.preferences.settings().monthlyReportEnabled)
    }

    @Test
    fun `refreshNow performs at most one backgroundCredentialAccessState check and two Keystore alias checks`() {
        val harness = createHarness()
        harness.coordinator.updateSettings(ParticipantNotificationSettings(dailyEnabled = true))
        harness.resetKeystoreCounters()

        harness.coordinator.refreshNow()

        assertEquals(1, harness.credentialAccessChecks.get())
        assertEquals(2, harness.totalKeystoreAliasChecks())
        assertTrue(harness.immediateAssignmentCount.get() >= 1)
        assertEquals(1, harness.reportCatchUpCount.get())
    }

    @Test
    fun `syncReportReminderOverview performs at most one backgroundCredentialAccessState check and two Keystore alias checks`() {
        val harness = createHarness()
        harness.coordinator.updateSettings(ParticipantNotificationSettings(monthlyReportEnabled = true))
        harness.resetKeystoreCounters()

        harness.coordinator.syncReportReminderOverview(SelfReportOverview(people = emptyList()))

        assertEquals(1, harness.credentialAccessChecks.get())
        assertEquals(2, harness.totalKeystoreAliasChecks())
        assertTrue(harness.reportScheduleCount.get() >= 1)
    }

    @Test
    fun `primed toggle and load passes reuse one Keystore check across all coordinator operations reducing 6 to 16 checks down to 2`() {
        val harness = createHarness()
        harness.resetKeystoreCounters()

        // Simulate a full reminder toggle pass primed once on Dispatchers.IO.
        val toggleAccessState = harness.api.backgroundCredentialAccessState()
        val updated = harness.coordinator.currentSettings(toggleAccessState).withReminderChoices(
            oneDayBeforeEnabled = true,
            dailyEnabled = true,
            monthlyReportEnabled = true,
        )
        val updateResult = harness.coordinator.updateSettings(updated, toggleAccessState)
        assertFalse(harness.coordinator.requiresSecureRepair(toggleAccessState))
        val readBack = harness.coordinator.currentSettings(toggleAccessState)
        harness.coordinator.exactLeadTimesSupport(toggleAccessState)
        harness.coordinator.recordExactLeadTimesSupport(true, toggleAccessState)

        assertEquals(NotificationSettingsUpdateResult.SCHEDULED, updateResult)
        assertTrue(readBack.dailyEnabled)
        assertEquals(0, harness.credentialAccessChecks.get())
        assertEquals(2, harness.totalKeystoreAliasChecks())

        // Simulate a full post-load completion pass primed once on Dispatchers.IO.
        harness.resetKeystoreCounters()
        val loadAccessState = harness.api.backgroundCredentialAccessState()
        assertFalse(harness.coordinator.requiresSecureRepair(loadAccessState))
        harness.coordinator.currentSettings(loadAccessState)
        harness.coordinator.exactLeadTimesSupport(loadAccessState)
        harness.coordinator.applyMonthlyReportDefault(loadAccessState)
        harness.coordinator.refreshNow(credentialAccessState = loadAccessState)
        harness.coordinator.syncReportReminderOverview(
            SelfReportOverview(people = emptyList()),
            credentialAccessState = loadAccessState,
        )

        assertEquals(0, harness.credentialAccessChecks.get())
        assertEquals(2, harness.totalKeystoreAliasChecks())
    }

    @Test
    fun `REPAIR_REQUIRED clears stored preferences and cancels notifications across updateSettings, currentSettings, and permission change`() {
        val harness = createHarness()
        assertEquals(
            NotificationSettingsUpdateResult.SCHEDULED,
            harness.coordinator.updateSettings(ParticipantNotificationSettings(dailyEnabled = true)),
        )
        assertTrue(harness.preferences.settings().dailyEnabled)

        harness.resetKeystoreCounters()
        harness.cancelAllCount.set(0)
        harness.signingBackend.answer.set(AliasAnswer.MISSING)

        val updateResult = harness.coordinator.updateSettings(ParticipantNotificationSettings(dailyEnabled = true))

        assertEquals(NotificationSettingsUpdateResult.REPAIR_REQUIRED, updateResult)
        assertEquals(1, harness.credentialAccessChecks.get())
        assertFalse(harness.preferences.settings().enabled)
        assertTrue(harness.cancelAllCount.get() >= 1)

        // Seed again with healthy keys, then verify currentSettings and onNotificationPermissionChanged clear on REPAIR_REQUIRED.
        harness.signingBackend.answer.set(AliasAnswer.PRESENT)
        assertEquals(
            NotificationSettingsUpdateResult.SCHEDULED,
            harness.coordinator.updateSettings(ParticipantNotificationSettings(weeklyEnabled = true)),
        )
        assertTrue(harness.preferences.settings().weeklyEnabled)

        harness.resetKeystoreCounters()
        harness.cancelAllCount.set(0)
        val clearedSettings = harness.coordinator.currentSettings(BackgroundCredentialAccessState.REPAIR_REQUIRED)
        assertFalse(clearedSettings.enabled)
        assertFalse(harness.preferences.settings().enabled)
        assertEquals(0, harness.credentialAccessChecks.get())
        assertTrue(harness.cancelAllCount.get() >= 1)

        // Seed again and verify refreshNow / syncReportReminderOverview abort without scheduling on REPAIR_REQUIRED.
        assertEquals(
            NotificationSettingsUpdateResult.SCHEDULED,
            harness.coordinator.updateSettings(ParticipantNotificationSettings(dailyEnabled = true, monthlyReportEnabled = true)),
        )
        harness.resetKeystoreCounters()
        harness.immediateAssignmentCount.set(0)
        harness.reportCatchUpCount.set(0)
        harness.reportScheduleCount.set(0)

        harness.coordinator.refreshNow(credentialAccessState = BackgroundCredentialAccessState.REPAIR_REQUIRED)
        harness.coordinator.syncReportReminderOverview(
            SelfReportOverview(people = emptyList()),
            credentialAccessState = BackgroundCredentialAccessState.REPAIR_REQUIRED,
        )

        assertEquals(0, harness.credentialAccessChecks.get())
        assertEquals(0, harness.immediateAssignmentCount.get())
        assertEquals(0, harness.reportCatchUpCount.get())
        assertEquals(0, harness.reportScheduleCount.get())
    }

    @Test
    fun `transient Keystore error is not cached across separate coordinator passes`() {
        val harness = createHarness()
        harness.resetKeystoreCounters()

        harness.signingBackend.answer.set(AliasAnswer.THROWS)
        assertEquals(
            NotificationSettingsUpdateResult.REPAIR_REQUIRED,
            harness.coordinator.updateSettings(ParticipantNotificationSettings(dailyEnabled = true)),
        )
        assertEquals(1, harness.credentialAccessChecks.get())

        // Keystore recovers on the next pass: the failed state must not have been cached.
        harness.signingBackend.answer.set(AliasAnswer.PRESENT)
        assertEquals(
            NotificationSettingsUpdateResult.SCHEDULED,
            harness.coordinator.updateSettings(ParticipantNotificationSettings(dailyEnabled = true)),
        )
        assertEquals(2, harness.credentialAccessChecks.get())
        assertTrue(harness.preferences.settings().dailyEnabled)
    }

    @Test
    fun `reminder coordinator IO runs off caller thread under Dispatchers IO`() = runBlocking {
        val harness = createHarness()
        harness.resetKeystoreCounters()
        val callerThread = Thread.currentThread().name

        val ioThread = withContext(Dispatchers.IO) {
            val accessState = harness.api.backgroundCredentialAccessState()
            val result = harness.coordinator.updateSettings(
                ParticipantNotificationSettings(dailyEnabled = true),
                credentialAccessState = accessState,
            )
            assertEquals(NotificationSettingsUpdateResult.SCHEDULED, result)
            Thread.currentThread().name
        }

        assertNotEquals(callerThread, ioThread)
        assertEquals(2, harness.totalKeystoreAliasChecks())
    }

    @Test
    fun `AppViewModel dispatches reminder reads, writes, permission reconciliations, and post-load syncs onto Dispatchers IO`() {
        val source = Files.readString(
            findRepositoryFile("android-app/app/src/main/java/za/org/congregationassistant/ui/AppViewModel.kt"),
        )
        fun body(signature: String): String {
            assertTrue("Expected AppViewModel to contain `$signature`", source.contains(signature))
            return source.substringAfter(signature).substringBefore("\n    }\n")
        }

        val refreshState = body("private fun refreshReminderState() {")
        assertTrue(refreshState.contains("jobs.replace(ViewModelJobSlot.REMINDER_STATE_REFRESH"))

        val refreshNow = body("private suspend fun refreshReminderStateNow(")
        assertTrue(refreshNow.contains("withContext(Dispatchers.IO)"))
        assertTrue(refreshNow.contains("api.backgroundCredentialAccessState()"))
        assertTrue(refreshNow.contains("state.session?.deviceId != session.deviceId"))

        val permissionChanged = body("fun onNotificationPermissionChanged() {")
        assertTrue(permissionChanged.contains("jobs.replace(ViewModelJobSlot.REMINDER_STATE_REFRESH"))
        assertTrue(permissionChanged.contains("withContext(Dispatchers.IO)"))
        assertTrue(permissionChanged.contains("notificationCoordinator.onNotificationPermissionChanged(accessState)"))

        val updateSettings = body("private fun updateReminderSettings(")
        assertTrue(updateSettings.contains("jobs.replace(ViewModelJobSlot.REMINDER_SETTINGS_UPDATE"))

        val saveSettings = body("private suspend fun saveReminderSettings(")
        assertTrue(saveSettings.contains("reminders = requested.copy(updating = true)"))
        assertTrue(saveSettings.contains("withContext(Dispatchers.IO)"))
        assertTrue(saveSettings.contains("notificationCoordinator.updateSettings(settings, resolvedAccessState)"))
        assertTrue(saveSettings.contains("state.session?.deviceId != session.deviceId"))

        val defaults = body("private suspend fun turnOnReminderDefaults(")
        assertTrue(defaults.contains("val saved = saveReminderSettings("))
        assertTrue(defaults.indexOf("val saved = saveReminderSettings(") < defaults.indexOf("reminderDefaultsNotice("))

        val syncReport = body("private suspend fun syncReportReminderAfterLoad(")
        assertTrue(syncReport.contains("withContext(Dispatchers.IO)"))
        assertTrue(syncReport.contains("notificationCoordinator.syncReportReminderOverview(overview, credentialAccessState)"))

        val rereadOwn = body("private suspend fun rereadOwnAssignments(session: MobileSession) {")
        assertTrue(rereadOwn.contains("withContext(Dispatchers.IO)"))
        assertTrue(rereadOwn.contains("notificationCoordinator.refreshNow(loadedOwnAssignments(read, from, to))"))

        val loadSelfReports = body("private fun loadSelfReports() {")
        assertTrue(loadSelfReports.contains("withContext(Dispatchers.IO)"))
        assertTrue(loadSelfReports.contains("notificationCoordinator.syncReportReminderOverview(overview)"))

        val submitSelfReport = body("fun submitSelfReport(input: SelfReportInput) {")
        assertTrue(submitSelfReport.contains("withContext(Dispatchers.IO)"))
        assertTrue(submitSelfReport.contains("notificationCoordinator.syncReportReminderOverview(overview)"))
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

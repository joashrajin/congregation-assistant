package za.org.congregationassistant.data

import android.app.KeyguardManager
import android.content.Context
import android.os.Build
import android.os.ParcelFileDescriptor
import android.os.SystemClock
import android.util.Base64
import androidx.test.ext.junit.runners.AndroidJUnit4
import androidx.test.platform.app.InstrumentationRegistry
import java.security.KeyFactory
import java.security.Signature
import java.security.spec.X509EncodedKeySpec
import org.junit.After
import org.junit.Assert.assertEquals
import org.junit.Assert.assertFalse
import org.junit.Assert.assertNotNull
import org.junit.Assert.assertNull
import org.junit.Assert.assertTrue
import org.junit.Assert.fail
import org.junit.Assume.assumeFalse
import org.junit.Assume.assumeTrue
import org.junit.Before
import org.junit.Test
import org.junit.runner.RunWith

/**
 * Exercises the real Android Keystore boundary on an API 35+ emulator.
 *
 * These tests install a test-only screen-lock PIN, so they deliberately skip
 * physical devices and emulators that already have a secure credential.
 */
@RunWith(AndroidJUnit4::class)
class CredentialKeyInstrumentationTest {
    private val instrumentation = InstrumentationRegistry.getInstrumentation()
    private val context: Context = instrumentation.targetContext
    private val keyguardManager: KeyguardManager =
        requireNotNull(context.getSystemService(KeyguardManager::class.java))
    private val preferences by lazy {
        context.getSharedPreferences(SecureSessionStore.PREFERENCES, Context.MODE_PRIVATE)
    }

    private lateinit var keyManager: DeviceKeyManager
    private lateinit var sessionStore: SecureSessionStore
    private var testPinInstalled = false
    private var priorLockscreenDisabled: Boolean? = null
    private var setupStarted = false

    @Before
    fun setUpSecureEmulator() {
        assumeTrue(
            "Real Keystore lock tests require Android 15 or newer.",
            Build.VERSION.SDK_INT >= Build.VERSION_CODES.VANILLA_ICE_CREAM,
        )
        assumeTrue(
            "The test-only PIN must never be installed on a physical device.",
            isEmulator(),
        )
        assumeFalse(
            "An emulator with an existing secure credential is left untouched.",
            keyguardManager.isDeviceSecure,
        )

        setupStarted = true
        priorLockscreenDisabled = shell("locksettings get-disabled")
            .trim()
            .toBooleanStrictOrNull()
        keyManager = DeviceKeyManager(context)
        sessionStore = SecureSessionStore(context)
        clearCredentialMaterial()

        shell("locksettings set-pin $TEST_PIN")
        testPinInstalled = true
        shell("locksettings set-disabled false")
        waitForState("secure screen lock") { keyguardManager.isDeviceSecure }
        wakeAndUnlock()
    }

    @After
    fun restoreEmulator() {
        if (!setupStarted) return
        var cleanupFailure: Throwable? = null

        fun cleanup(block: () -> Unit) {
            try {
                block()
            } catch (error: Throwable) {
                val priorFailure = cleanupFailure
                if (priorFailure == null) {
                    cleanupFailure = error
                } else {
                    priorFailure.addSuppressed(error)
                }
            }
        }

        // Keystore aliases and encrypted preferences can be deleted while the
        // device is locked. Do that before touching the emulator credential so
        // a failed UI unlock can never leave app credentials behind.
        cleanup(::clearCredentialMaterial)
        if (testPinInstalled) {
            cleanup {
                shell("locksettings clear --old $TEST_PIN")
                waitForState("screen credential removal") {
                    !keyguardManager.isDeviceSecure
                }
                testPinInstalled = false
            }
        }
        priorLockscreenDisabled?.let { disabled ->
            cleanup { shell("locksettings set-disabled $disabled") }
        }
        // Clearing the test credential makes the keyguard dismissible without
        // UI input. Verify that the next test starts awake and unlocked even if
        // its predecessor failed at the real secure lock boundary.
        cleanup(::wakeAndDismissInsecureKeyguard)
        cleanupFailure?.let { throw AssertionError("The emulator could not be restored.", it) }
    }

    @Test
    fun administratorSigningAndSessionEncryptionLockAndRecoverTogether() {
        val publicKey = keyManager.publicKeyBase64(DeviceMode.ADMIN)
        val session = session(DeviceMode.ADMIN)
        sessionStore.save(session)

        assertEquals(
            BackgroundCredentialAccessState.COMPATIBLE,
            keyManager.backgroundCredentialAccessState(DeviceMode.ADMIN),
        )
        assertEquals(
            BackgroundCredentialAccessState.COMPATIBLE,
            sessionStore.backgroundCredentialAccessState(DeviceMode.ADMIN),
        )
        assertValidSignature(
            publicKey,
            SIGNED_BYTES,
            keyManager.sign(SIGNED_BYTES, DeviceMode.ADMIN),
        )
        // A store that just saved answers from memory, so the Keystore
        // round trip is proven through a fresh store.
        assertEquals(session, SecureSessionStore(context).load())
        // This same-store read is warm: the locked read below must drop the
        // in-memory copy and reach the locked Keystore.
        assertEquals(session, sessionStore.load())

        lockDevice()

        assertDeviceLockedFailure {
            keyManager.sign(SIGNED_BYTES, DeviceMode.ADMIN)
        }
        assertDeviceLockedFailure {
            sessionStore.load()
        }
        assertDeviceLockedFailure {
            SecureSessionStore(context).load()
        }
        val coldClient = MobileApiClient(
            sessionStore = SecureSessionStore(context),
            keyManager = DeviceKeyManager(context),
            transport = { error("A locked cold start must not use the network.") },
        )
        assertNull(coldClient.currentSession())
        assertTrue(coldClient.isCredentialDeviceLocked())
        // A temporary lock must not be mistaken for corruption.
        assertEquals(
            BackgroundCredentialKeyPolicy.ADMIN_COMPATIBLE_MARKER,
            preferences.getString(
                BackgroundCredentialKeyKind.REQUEST_SIGNING.markerPreference,
                null,
            ),
        )
        assertEquals(
            BackgroundCredentialKeyPolicy.ADMIN_COMPATIBLE_MARKER,
            preferences.getString(
                BackgroundCredentialKeyKind.SESSION_ENCRYPTION.markerPreference,
                null,
            ),
        )

        wakeAndUnlock()

        assertEquals(session, coldClient.currentSession())
        assertFalse(coldClient.isCredentialDeviceLocked())
        assertValidSignature(
            publicKey,
            SIGNED_BYTES,
            keyManager.sign(SIGNED_BYTES, DeviceMode.ADMIN),
        )
        assertEquals(session, sessionStore.load())
    }

    @Test
    fun participantSigningAndSessionEncryptionRemainUsableWhileLocked() {
        val publicKey = keyManager.publicKeyBase64(DeviceMode.PARTICIPANT)
        val session = session(DeviceMode.PARTICIPANT)
        assertTrue(sessionStore.markPairingStarted())
        assertTrue(sessionStore.markRecoveryRequired(MobileRecoveryReason.PAIRING))
        assertTrue(SecureSessionStore(context).hasPairingInProgress())
        assertEquals(
            MobileRecoveryReason.PAIRING,
            SecureSessionStore(context).recoveryRequiredReason(),
        )
        sessionStore.save(session)
        assertFalse(SecureSessionStore(context).hasPairingInProgress())
        assertNull(SecureSessionStore(context).recoveryRequiredReason())

        lockDevice()

        assertValidSignature(
            publicKey,
            SIGNED_BYTES,
            keyManager.sign(SIGNED_BYTES, DeviceMode.PARTICIPANT),
        )
        // A reminder worker in a new process has nothing in memory: read
        // through a fresh store so the locked Keystore decrypt is what passes.
        assertEquals(session, SecureSessionStore(context).load())
        assertEquals(session, sessionStore.load())
        assertEquals(
            BackgroundCredentialAccessState.COMPATIBLE,
            keyManager.backgroundCredentialAccessState(DeviceMode.PARTICIPANT),
        )
        assertEquals(
            BackgroundCredentialAccessState.COMPATIBLE,
            sessionStore.backgroundCredentialAccessState(DeviceMode.PARTICIPANT),
        )
    }

    @Test
    fun markerlessParticipantKeysStayForegroundUsableButReminderIneligible() {
        val publicKey = keyManager.publicKeyBase64(DeviceMode.PARTICIPANT)
        val original = session(DeviceMode.PARTICIPANT)
        sessionStore.save(original)
        val ownership = requireNotNull(sessionStore.loadWithOwnership())
        assertTrue(
            preferences.edit()
                .remove(BackgroundCredentialKeyKind.REQUEST_SIGNING.markerPreference)
                .remove(BackgroundCredentialKeyKind.SESSION_ENCRYPTION.markerPreference)
                .commit(),
        )

        val rotated = original.copy(
            accessToken = "rotated-access",
            refreshToken = "rotated-refresh",
        )
        assertTrue(sessionStore.markRecoveryRequired(MobileRecoveryReason.REFRESH))
        assertValidSignature(
            publicKey,
            SIGNED_BYTES,
            keyManager.sign(SIGNED_BYTES, DeviceMode.PARTICIPANT),
        )
        // This is the refresh migration path: an existing encrypted envelope
        // must not force replacement of a usable markerless participant key.
        assertTrue(sessionStore.replaceIfOwned(ownership, rotated))
        assertEquals(rotated, SecureSessionStore(context).load())
        assertEquals(
            MobileRecoveryReason.REFRESH,
            SecureSessionStore(context).recoveryRequiredReason(),
        )
        assertFalse(sessionStore.clearRecoveryRequired(MobileRecoveryReason.DISCONNECT))
        assertTrue(sessionStore.clearRecoveryRequired(MobileRecoveryReason.REFRESH))
        assertNull(SecureSessionStore(context).recoveryRequiredReason())

        val api = MobileApiClient(
            sessionStore = sessionStore,
            keyManager = keyManager,
            transport = { error("Credential policy inspection must not use the network.") },
        )
        assertEquals(
            BackgroundCredentialAccessState.REPAIR_REQUIRED,
            api.backgroundCredentialAccessState(),
        )
        assertFalse(
            preferences.contains(
                BackgroundCredentialKeyKind.REQUEST_SIGNING.markerPreference,
            ),
        )
        assertFalse(
            preferences.contains(
                BackgroundCredentialKeyKind.SESSION_ENCRYPTION.markerPreference,
            ),
        )

        lockDevice()

        assertValidSignature(
            publicKey,
            SIGNED_BYTES,
            keyManager.sign(SIGNED_BYTES, DeviceMode.PARTICIPANT),
        )
        assertEquals(rotated, SecureSessionStore(context).load())
        assertEquals(
            BackgroundCredentialAccessState.REPAIR_REQUIRED,
            api.backgroundCredentialAccessState(),
        )
    }

    @Test
    fun clearingSessionPreservesSigningPolicyUntilSigningKeyReset() {
        val publicKey = keyManager.publicKeyBase64(DeviceMode.PARTICIPANT)
        sessionStore.save(session(DeviceMode.PARTICIPANT))
        assertTrue(sessionStore.markRecoveryRequired(MobileRecoveryReason.DISCONNECT))
        assertNotNull(
            preferences.getString(
                BackgroundCredentialKeyKind.REQUEST_SIGNING.markerPreference,
                null,
            ),
        )
        assertNotNull(
            preferences.getString(
                BackgroundCredentialKeyKind.SESSION_ENCRYPTION.markerPreference,
                null,
            ),
        )

        sessionStore.clear(deleteKey = true)

        assertNull(sessionStore.load())
        assertEquals(
            MobileRecoveryReason.DISCONNECT,
            SecureSessionStore(context).recoveryRequiredReason(),
        )
        assertFalse(sessionStore.clearRecoveryRequired(MobileRecoveryReason.PAIRING))
        assertTrue(sessionStore.clearRecoveryRequired(MobileRecoveryReason.DISCONNECT))
        assertNull(SecureSessionStore(context).recoveryRequiredReason())
        assertFalse(
            preferences.contains(
                BackgroundCredentialKeyKind.SESSION_ENCRYPTION.markerPreference,
            ),
        )
        assertEquals(
            BackgroundCredentialKeyPolicy.PARTICIPANT_COMPATIBLE_MARKER,
            preferences.getString(
                BackgroundCredentialKeyKind.REQUEST_SIGNING.markerPreference,
                null,
            ),
        )
        assertValidSignature(
            publicKey,
            SIGNED_BYTES,
            keyManager.sign(SIGNED_BYTES, DeviceMode.PARTICIPANT),
        )

        keyManager.reset()

        assertFalse(
            preferences.contains(
                BackgroundCredentialKeyKind.REQUEST_SIGNING.markerPreference,
            ),
        )
        assertEquals(
            BackgroundCredentialAccessState.REPAIR_REQUIRED,
            keyManager.backgroundCredentialAccessState(DeviceMode.PARTICIPANT),
        )
        try {
            keyManager.sign(SIGNED_BYTES, DeviceMode.PARTICIPANT)
            fail("A reset signing key was still usable.")
        } catch (_: IllegalStateException) {
            // Expected: both the alias and its proof marker were removed.
        }
    }

    @Test
    fun malformedSessionEnvelopesAreErasedInsteadOfPersisting() {
        listOf<() -> Boolean>(
            {
                preferences.edit()
                    .putString("encrypted_session_v1", "")
                    .commit()
            },
            {
                preferences.edit()
                    .putInt("encrypted_session_v1", 7)
                    .commit()
            },
        ).forEach { corruptEnvelope ->
            sessionStore.save(session(DeviceMode.PARTICIPANT))
            assertTrue(corruptEnvelope())

            assertNull(sessionStore.load())
            assertFalse(preferences.contains("encrypted_session_v1"))
            assertFalse(
                preferences.contains(
                    BackgroundCredentialKeyKind.SESSION_ENCRYPTION.markerPreference,
                ),
            )
        }
    }

    @Test
    fun staleSessionOwnershipCannotClearOrOverwriteAReplacementPairing() {
        val original = session(DeviceMode.PARTICIPANT)
        sessionStore.save(original)
        val staleOwnership = requireNotNull(sessionStore.loadWithOwnership())

        sessionStore.clear(deleteKey = true)
        val replacement = original.copy(
            deviceId = "replacement-device",
            accessToken = "replacement-access",
            refreshToken = "replacement-refresh",
        )
        sessionStore.save(replacement)

        assertFalse(
            sessionStore.replaceIfOwned(
                staleOwnership,
                original.copy(
                    accessToken = "late-access",
                    refreshToken = "late-refresh",
                ),
            ),
        )
        assertFalse(
            sessionStore.clearIfOwned(
                ownership = staleOwnership,
                deleteKey = true,
            ).ownershipMatched,
        )
        assertEquals(replacement, SecureSessionStore(context).load())
        assertEquals(replacement, sessionStore.load())
    }

    private fun lockDevice() {
        shell("input keyevent KEYCODE_SLEEP")
        waitForState("device lock") { keyguardManager.isDeviceLocked }
        // Give Keystore's device-state authorization a short propagation window
        // after Keyguard reports the transition.
        SystemClock.sleep(500)
    }

    private fun wakeAndUnlock() {
        shell("input keyevent KEYCODE_WAKEUP")
        if (!keyguardManager.isDeviceLocked) return

        repeat(UNLOCK_ATTEMPTS) {
            // KEYCODE_MENU is only a legacy emulator shortcut and no longer
            // consistently opens Android 15's credential bouncer. This shell
            // command asks Keyguard to present its real PIN UI without
            // bypassing authentication.
            shell("wm dismiss-keyguard")
            SystemClock.sleep(KEYGUARD_BOUNCER_SETTLE_MILLIS)
            // A retry may inherit a partially delivered PIN. Clear only the
            // focused secure field before entering the known test credential.
            repeat(TEST_PIN.length) {
                shell("input keyevent KEYCODE_DEL")
            }
            shell("input text $TEST_PIN")
            shell("input keyevent KEYCODE_ENTER")
            if (waitForStateOrTimeout { !keyguardManager.isDeviceLocked }) {
                SystemClock.sleep(KEYGUARD_STATE_SETTLE_MILLIS)
                return
            }
        }
        fail("Timed out waiting for device unlock after $UNLOCK_ATTEMPTS PIN attempts.")
    }

    private fun wakeAndDismissInsecureKeyguard() {
        shell("input keyevent KEYCODE_WAKEUP")
        if (!keyguardManager.isDeviceLocked) return
        shell("wm dismiss-keyguard")
        waitForState("insecure keyguard dismissal") { !keyguardManager.isDeviceLocked }
        SystemClock.sleep(KEYGUARD_STATE_SETTLE_MILLIS)
    }

    private fun clearCredentialMaterial() {
        var failure: Throwable? = null
        try {
            sessionStore.clear(deleteKey = true)
        } catch (error: Throwable) {
            failure = error
        }
        try {
            keyManager.reset()
        } catch (error: Throwable) {
            if (failure == null) {
                failure = error
            } else {
                failure.addSuppressed(error)
            }
        }
        try {
            sessionStore.cancelPairing()
        } catch (error: Throwable) {
            if (failure == null) {
                failure = error
            } else {
                failure.addSuppressed(error)
            }
        }
        try {
            sessionStore.recoveryRequiredReason()?.let { reason ->
                check(sessionStore.clearRecoveryRequired(reason))
            }
        } catch (error: Throwable) {
            if (failure == null) {
                failure = error
            } else {
                failure.addSuppressed(error)
            }
        }
        failure?.let { throw it }
    }

    private fun assertDeviceLockedFailure(block: () -> Any?) {
        try {
            val result = block()
            fail("An administrator credential remained usable while locked (returned $result).")
        } catch (_: CredentialDeviceLockedException) {
            // Expected: the caller can distinguish a temporary lock from damage.
        }
    }

    private fun assertValidSignature(
        publicKeyBase64: String,
        bytes: ByteArray,
        signatureBytes: ByteArray,
    ) {
        val publicKey = KeyFactory.getInstance("EC").generatePublic(
            X509EncodedKeySpec(Base64.decode(publicKeyBase64, Base64.DEFAULT)),
        )
        val valid = Signature.getInstance("SHA256withECDSA").run {
            initVerify(publicKey)
            update(bytes)
            verify(signatureBytes)
        }
        assertTrue("The Android Keystore signature did not verify.", valid)
    }

    private fun waitForState(label: String, condition: () -> Boolean) {
        if (waitForStateOrTimeout(condition)) return
        fail("Timed out waiting for $label.")
    }

    private fun waitForStateOrTimeout(condition: () -> Boolean): Boolean {
        repeat(STATE_POLL_ATTEMPTS) {
            if (condition()) return true
            SystemClock.sleep(STATE_POLL_INTERVAL_MILLIS)
        }
        return false
    }

    private fun shell(command: String): String {
        val descriptor = instrumentation.uiAutomation.executeShellCommand(command)
        return ParcelFileDescriptor.AutoCloseInputStream(descriptor)
            .bufferedReader()
            .use { it.readText() }
    }

    private fun isEmulator(): Boolean =
        Build.HARDWARE.contains("ranchu", ignoreCase = true) ||
            Build.HARDWARE.contains("goldfish", ignoreCase = true) ||
            Build.FINGERPRINT.startsWith("generic") ||
            Build.MODEL.contains("sdk_gphone", ignoreCase = true)

    private fun session(mode: DeviceMode): MobileSession = MobileSession(
        server = "https://example.org/wp-json/clm-mobile/v1",
        deviceId = "instrumented-device",
        mode = mode,
        scopes = if (mode == DeviceMode.ADMIN) {
            listOf("schedule:read", "schedule:swap")
        } else {
            listOf("schedule:read", "assignments:self")
        },
        accessToken = "instrumented-access",
        accessExpiresAt = "2099-01-01 00:15:00",
        refreshToken = "instrumented-refresh",
        refreshExpiresAt = "2099-01-31 00:00:00",
    )

    private companion object {
        const val TEST_PIN = "24681357"
        const val UNLOCK_ATTEMPTS = 3
        const val KEYGUARD_BOUNCER_SETTLE_MILLIS = 500L
        const val KEYGUARD_STATE_SETTLE_MILLIS = 250L
        const val STATE_POLL_ATTEMPTS = 100
        const val STATE_POLL_INTERVAL_MILLIS = 100L
        val SIGNED_BYTES = "credential-policy-instrumentation".toByteArray()
    }
}

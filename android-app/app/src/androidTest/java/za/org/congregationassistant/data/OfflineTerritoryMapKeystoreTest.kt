package za.org.congregationassistant.data

import android.app.KeyguardManager
import android.os.Build
import android.os.ParcelFileDescriptor
import android.os.SystemClock
import androidx.test.ext.junit.runners.AndroidJUnit4
import androidx.test.platform.app.InstrumentationRegistry
import org.junit.After
import org.junit.Assert.assertEquals
import org.junit.Assert.assertFalse
import org.junit.Assert.assertTrue
import org.junit.Assert.fail
import org.junit.Assume.assumeTrue
import org.junit.Before
import org.junit.Test
import org.junit.runner.RunWith
import java.io.File
import java.security.KeyStore

@RunWith(AndroidJUnit4::class)
class OfflineTerritoryMapKeystoreTest {
    private val directory = File(
        InstrumentationRegistry.getInstrumentation().targetContext.cacheDir,
        "offline-map-keystore-test",
    )

    private val instrumentation = InstrumentationRegistry.getInstrumentation()
    private val keyguardManager =
        instrumentation.targetContext.getSystemService(KeyguardManager::class.java)
    private var testPinInstalled = false

    /**
     * Before Android 15 a key that works only while the phone is unlocked
     * needs a screen lock, as every administrator phone (the only ones with
     * offline maps) has. An emulator without one gets a test PIN for this
     * test only; setting it while awake leaves the screen unlocked.
     */
    @Before
    fun requireScreenLockBeforeAndroid15() {
        if (Build.VERSION.SDK_INT >= Build.VERSION_CODES.VANILLA_ICE_CREAM || keyguardManager.isDeviceSecure) return
        assumeTrue("The test-only PIN must never be installed on a physical device.", isEmulator())
        shell("input keyevent KEYCODE_WAKEUP")
        shell("locksettings set-pin $TEST_PIN")
        testPinInstalled = true
        waitFor("a secure screen lock") { keyguardManager.isDeviceSecure }
    }

    @After
    fun tearDown() {
        try {
            OfflineTerritoryMapStore(directory, KeystoreOfflineMapCipher(KEY_ALIAS)).clear()
        } finally {
            if (testPinInstalled) {
                shell("locksettings clear --old $TEST_PIN")
                waitFor("the test PIN's removal") { !keyguardManager.isDeviceSecure }
                testPinInstalled = false
                // The next test must start awake and unlocked.
                shell("input keyevent KEYCODE_WAKEUP")
                shell("wm dismiss-keyguard")
            }
        }
    }

    private fun shell(command: String): String {
        val descriptor = instrumentation.uiAutomation.executeShellCommand(command)
        return ParcelFileDescriptor.AutoCloseInputStream(descriptor).bufferedReader().use { it.readText() }
    }

    private fun waitFor(label: String, condition: () -> Boolean) {
        repeat(100) {
            if (condition()) return
            SystemClock.sleep(100)
        }
        fail("Timed out waiting for $label.")
    }

    private fun isEmulator(): Boolean =
        Build.HARDWARE.contains("ranchu", ignoreCase = true) ||
            Build.HARDWARE.contains("goldfish", ignoreCase = true) ||
            Build.FINGERPRINT.startsWith("generic") ||
            Build.MODEL.contains("sdk_gphone", ignoreCase = true)

    @Test
    fun savedMapsAreKeystoreEncryptedAndRemovingThemDeletesTheKey() {
        val store = OfflineTerritoryMapStore(directory, KeystoreOfflineMapCipher(KEY_ALIAS))
        val image = ByteArray(1_024) { (it * 31).toByte() }
        val detail = TerritoryCardDetail(
            territoryId = "territory-12",
            number = 12,
            locality = "Riverside North",
            allocationType = "service_group",
            allocationPurpose = "field_service",
            responsibleLabel = "North Group",
            assignedDate = "2030-01-07",
            estimatedCompletionDate = null,
            mapCard = TerritoryMapCardReference(
                revision = "a".repeat(64),
                byteSize = image.size,
                width = 1_600,
                height = 800,
                capturedAt = "2030-01-07 10:30:00",
            ),
            highlightedRoads = listOf("Example Avenue"),
        )

        store.save("device-1", detail, image, "2030-01-08 09:00:00")

        val (card, loaded) = requireNotNull(store.load("device-1", "territory-12"))
        assertEquals(detail, card.detail)
        assertTrue(loaded.contentEquals(image))
        directory.listFiles().orEmpty().forEach { file ->
            assertFalse(String(file.readBytes(), Charsets.ISO_8859_1).contains("Riverside"))
        }
        assertTrue(keystore().containsAlias(KEY_ALIAS))

        store.clear()

        assertFalse(directory.exists())
        assertFalse(keystore().containsAlias(KEY_ALIAS))
    }

    private fun keystore(): KeyStore = KeyStore.getInstance("AndroidKeyStore").apply { load(null) }

    private companion object {
        // Never the app's own alias: removing it would make real saved maps unreadable.
        const val KEY_ALIAS = "offline-territory-maps-test"
        const val TEST_PIN = "24681357"
    }
}

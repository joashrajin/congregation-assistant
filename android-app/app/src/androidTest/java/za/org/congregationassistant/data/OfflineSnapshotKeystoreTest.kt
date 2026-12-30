package za.org.congregationassistant.data

import android.app.KeyguardManager
import android.os.Build
import androidx.test.ext.junit.runners.AndroidJUnit4
import androidx.test.platform.app.InstrumentationRegistry
import org.junit.After
import org.junit.Assert.assertEquals
import org.junit.Assert.assertFalse
import org.junit.Assert.assertTrue
import org.junit.Test
import org.junit.runner.RunWith
import java.io.File
import java.security.KeyStore

/**
 * The saved copy on a real Keystore, run as the phone is: no test PIN. A
 * participant's phone may have no screen lock, and before Android 15 a key
 * that requires an unlocked phone can't be used without one, so the saved
 * copy must still be kept and read back there.
 */
@RunWith(AndroidJUnit4::class)
class OfflineSnapshotKeystoreTest {
    private val context = InstrumentationRegistry.getInstrumentation().targetContext
    private val directory = File(context.cacheDir, "offline-snapshot-keystore-test")

    private fun store() = OfflineSnapshotStore(
        directory,
        KeystoreOfflineMapCipher(KEY_ALIAS) { snapshotKeyRequiresUnlockedDevice(context) },
    )

    @After
    fun tearDown() {
        store().clear()
    }

    @Test
    fun theSavedCopyIsKeptAndReadBackWithOrWithoutAScreenLock() {
        val secure = context.getSystemService(KeyguardManager::class.java).isDeviceSecure
        assertEquals(
            Build.VERSION.SDK_INT >= Build.VERSION_CODES.VANILLA_ICE_CREAM || secure,
            snapshotKeyRequiresUnlockedDevice(context),
        )
        val raw = """{"weeks":[{"parts":[{"assignee":"Seth Holloway"}]}]}"""

        store().save("device-1", OfflineSnapshotStore.Kind.SCHEDULE, raw)

        assertEquals(raw, store().load("device-1", OfflineSnapshotStore.Kind.SCHEDULE)?.raw)
        directory.listFiles().orEmpty().forEach { file ->
            assertFalse(String(file.readBytes(), Charsets.ISO_8859_1).contains("Seth"))
        }
        // Each rule has its own key; this phone's rule picks which one exists.
        val expectedAlias = if (snapshotKeyRequiresUnlockedDevice(context)) KEY_ALIAS else "$KEY_ALIAS-without-lock"
        assertTrue(keystore().containsAlias(expectedAlias))

        store().clear()

        assertFalse(directory.exists())
        assertFalse(keystore().containsAlias(expectedAlias))
    }

    @Test
    fun aScreenLockAddedOrRemovedErasesTheCopyAndMakesAKeyWithTheRightRule() {
        // Starts from this phone's own rule, then flips it as adding or removing a lock would.
        val phoneRule = snapshotKeyRequiresUnlockedDevice(context)
        var rule = phoneRule
        val store = OfflineSnapshotStore(directory, KeystoreOfflineMapCipher(KEY_ALIAS) { rule })
        val raw = """{"weeks":[]}"""
        val file = File(directory, OfflineSnapshotStore.Kind.SCHEDULE.fileName)
        fun alias(requiresUnlock: Boolean) = if (requiresUnlock) KEY_ALIAS else "$KEY_ALIAS-without-lock"

        store.save("device-1", OfflineSnapshotStore.Kind.SCHEDULE, raw)
        assertTrue(keystore().containsAlias(alias(phoneRule)))

        // The rule changes: the old key no longer fits, so the copy is erased, never stuck.
        rule = !phoneRule
        assertEquals(null, store.load("device-1", OfflineSnapshotStore.Kind.SCHEDULE))
        assertFalse(file.exists())
        // A key without the lock rule works on every phone (one that needs an unlocked
        // phone can't be used without a screen lock before Android 15).
        if (!rule) {
            store.save("device-1", OfflineSnapshotStore.Kind.SCHEDULE, raw)
            assertEquals(raw, store.load("device-1", OfflineSnapshotStore.Kind.SCHEDULE)?.raw)
            assertTrue(keystore().containsAlias(alias(false)))
            assertFalse(keystore().containsAlias(alias(true)))
        }

        // And back to the phone's own rule: erased again, then kept with a matching key.
        rule = phoneRule
        assertEquals(null, store.load("device-1", OfflineSnapshotStore.Kind.SCHEDULE))
        store.save("device-1", OfflineSnapshotStore.Kind.SCHEDULE, raw)
        assertEquals(raw, store.load("device-1", OfflineSnapshotStore.Kind.SCHEDULE)?.raw)
        assertTrue(keystore().containsAlias(alias(phoneRule)))
        assertFalse(keystore().containsAlias(alias(!phoneRule)))

        // Clearing deletes whichever key is there.
        store.clear()
        assertFalse(keystore().containsAlias(alias(true)))
        assertFalse(keystore().containsAlias(alias(false)))
    }

    private fun keystore(): KeyStore = KeyStore.getInstance("AndroidKeyStore").apply { load(null) }

    private companion object {
        // Never the app's own alias: removing it would erase a real saved copy.
        const val KEY_ALIAS = "offline-snapshot-test"
    }
}

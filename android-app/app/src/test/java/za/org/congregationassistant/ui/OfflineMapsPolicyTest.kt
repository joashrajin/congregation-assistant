package za.org.congregationassistant.ui

import kotlinx.coroutines.Dispatchers
import kotlinx.coroutines.asCoroutineDispatcher
import kotlinx.coroutines.async
import kotlinx.coroutines.launch
import kotlinx.coroutines.runBlocking
import kotlinx.coroutines.withTimeoutOrNull
import org.junit.Assert.assertEquals
import org.junit.Assert.assertFalse
import org.junit.Assert.assertNotNull
import org.junit.Assert.assertNull
import org.junit.Assert.assertTrue
import org.junit.Rule
import org.junit.Test
import org.junit.rules.TemporaryFolder
import za.org.congregationassistant.data.OfflineMapCipher
import za.org.congregationassistant.data.OfflineTerritoryMapStore
import za.org.congregationassistant.data.TerritoryCardDetail
import za.org.congregationassistant.data.TerritoryCardSummary
import za.org.congregationassistant.data.TerritoryMapCardReference
import java.io.File
import java.nio.file.Files
import java.nio.file.Path
import java.util.concurrent.CountDownLatch
import java.util.concurrent.Executors
import java.util.concurrent.TimeUnit
import javax.crypto.Cipher
import javax.crypto.KeyGenerator
import javax.crypto.SecretKey
import javax.crypto.spec.GCMParameterSpec
import kotlin.concurrent.thread

class OfflineMapsPolicyTest {
    @get:Rule
    val folder = TemporaryFolder()

    @Test
    fun `a save takes unsaved cards first, skips cards without a map, and stops at the limit`() {
        val cards = (1..6).map { card(it, hasPreview = it != 3) }
        val saved = mapOf("t-1" to "2026-10-09 08:00:00", "t-2" to "2026-10-09 08:00:00")

        val batch = offlineSaveBatch(cards, savedAt = saved, limit = 3)

        assertEquals(listOf("t-4", "t-5", "t-6"), batch.map { it.territoryId })
        assertEquals(
            listOf("t-4", "t-5", "t-6", "t-1", "t-2"),
            offlineSaveBatch(cards, savedAt = saved, limit = 20).map { it.territoryId },
        )
    }

    @Test
    fun `repeated updates refresh every saved card, oldest first`() {
        val cards = (1..5).map { card(it, hasPreview = true) }
        val saved = mapOf(
            "t-1" to "2026-10-09 09:00:00",
            "t-2" to "2026-10-09 09:00:00",
            "t-3" to "2026-10-08 18:00:00",
            "t-4" to "2026-10-08 18:00:00",
            "t-5" to "2026-10-07 07:00:00",
        )

        assertEquals(
            listOf("t-5", "t-3"),
            offlineSaveBatch(cards, savedAt = saved, limit = 2).map { it.territoryId },
        )
    }

    @Test
    fun `the summary says how many are left only when some are`() {
        assertEquals(
            "Saved 20 of 45 maps. Tap Save again in about 15 minutes for the rest.",
            offlineSaveSummary(saved = 20, missing = 25),
        )
        assertNull(offlineSaveSummary(saved = 12, missing = 0))
    }

    @Test
    fun `AppViewModel runs syncOfflineMaps IO on Dispatchers IO and offloads disconnect clear`() {
        val source = Files.readString(
            findRepositoryFile("android-app/app/src/main/java/za/org/congregationassistant/ui/AppViewModel.kt"),
        )

        val syncMethod = source
            .substringAfter("private suspend fun syncOfflineMaps(")
            .substringBefore("/** Everything this phone keeps for its connection goes when the connection does. */")
        assertTrue(
            "syncOfflineMaps must delegate store work to syncOfflineTerritoryMaps",
            syncMethod.contains("syncOfflineTerritoryMaps("),
        )
        assertFalse(
            "syncOfflineMaps must not call offlineMaps.isEmpty() on the Main thread",
            syncMethod.contains("offlineMaps.isEmpty()"),
        )
        assertFalse(
            "syncOfflineMaps must not call offlineMaps.clear() directly on the Main thread",
            syncMethod.contains("offlineMaps.clear()"),
        )

        val syncHelper = source
            .substringAfter("internal suspend fun syncOfflineTerritoryMaps(")
            .substringBefore("private fun wordPressUtcNow()")
        assertTrue(
            "syncOfflineTerritoryMaps must switch to ioDispatcher (defaulting to Dispatchers.IO)",
            syncHelper.contains("ioDispatcher: CoroutineDispatcher = Dispatchers.IO") &&
                syncHelper.contains("withContext(ioDispatcher)"),
        )
        val beforeWithContext = syncHelper.substringBefore("withContext(ioDispatcher)")
        assertFalse(
            "syncOfflineTerritoryMaps must not touch store before withContext(ioDispatcher)",
            beforeWithContext.contains("store.isEmpty()"),
        )

        val clearConnection = source
            .substringAfter("private fun clearConnectionLocalData() {")
            .substringBefore("\n    }\n")
        assertTrue(
            "clearConnectionLocalData must call lock-free offlineMaps.markErased()",
            clearConnection.contains("offlineMaps.markErased()"),
        )
        // A plain launch never starts once the view model's scope is cancelled (the app closed during
        // Disconnect), and the maps and their key would stay on the phone.
        val cleanupLaunch = "val cleanup = viewModelScope.launch(NonCancellable + Dispatchers.IO) {"
        assertTrue(
            "clearConnectionLocalData must delete the maps on NonCancellable + Dispatchers.IO even when the scope is cancelled",
            clearConnection.contains(cleanupLaunch) &&
                clearConnection.contains("runCatching { offlineMaps.clear() }") &&
                clearConnection.contains("offlineMapsRemoval = cleanup"),
        )
        assertTrue(
            "the maps must be marked as erased before their removal starts",
            clearConnection.indexOf("offlineMaps.markErased()") in 0 until clearConnection.indexOf(cleanupLaunch),
        )
        val beforeCleanupLaunch = clearConnection.substringBefore(cleanupLaunch)
        assertFalse(
            "clearConnectionLocalData must not call blocking offlineMaps.clear() synchronously on Main",
            beforeCleanupLaunch.contains("offlineMaps.clear()"),
        )
    }

    @Test
    fun `syncOfflineTerritoryMaps does not stall main thread while a background save holds the lock`() = runBlocking {
        val enteredEncrypt = CountDownLatch(1)
        val releaseEncrypt = CountDownLatch(1)
        val cipher = InMemoryTestCipher {
            enteredEncrypt.countDown()
            releaseEncrypt.await(30, TimeUnit.SECONDS)
        }
        val store = OfflineTerritoryMapStore(File(folder.root, "offline-stall"), cipher)

        val saveThread = thread {
            store.save(DEVICE, detail("t-1", 1, "a"), jpeg(10), SAVED_AT)
        }
        assertTrue("timed out waiting for background save to enter encrypt", enteredEncrypt.await(5, TimeUnit.SECONDS))

        val mainExecutor = Executors.newSingleThreadExecutor { runnable ->
            Thread(runnable, "test-main-thread")
        }
        val mainDispatcher = mainExecutor.asCoroutineDispatcher()
        try {
            val syncStarted = CountDownLatch(1)
            val syncDeferred = async(mainDispatcher) {
                syncStarted.countDown()
                syncOfflineTerritoryMaps(
                    store = store,
                    deviceId = DEVICE,
                    territoriesPermitted = true,
                    territoryIds = setOf("t-1"),
                    saving = true,
                    ioDispatcher = Dispatchers.IO,
                )
            }
            assertTrue(syncStarted.await(5, TimeUnit.SECONDS))

            // A follow-up task on the single-threaded Main dispatcher runs while save() still holds
            // the lock: isEmpty() waits for it on Dispatchers.IO, not here.
            val probeJob = launch(mainDispatcher) {}
            assertNotNull(
                "Main thread stalled while save() held the lock",
                withTimeoutOrNull(5_000) { probeJob.join() },
            )
            assertFalse("the sync can only end after the save", syncDeferred.isCompleted)

            // Once save() finishes, syncOfflineTerritoryMaps() sees the saved card and returns it.
            releaseEncrypt.countDown()
            val syncedCards = syncDeferred.await()
            assertNotNull(syncedCards)
            assertEquals(listOf("t-1"), syncedCards!!.map { it.detail.territoryId })
        } finally {
            releaseEncrypt.countDown()
            saveThread.join(5_000)
            mainDispatcher.close()
            mainExecutor.shutdownNow()
        }
    }

    @Test
    fun `syncOfflineTerritoryMaps returns null when empty and prunes unlisted cards when non-empty`() = runBlocking {
        val store = OfflineTerritoryMapStore(File(folder.root, "offline-sync"), InMemoryTestCipher())

        assertNull(
            syncOfflineTerritoryMaps(
                store = store,
                deviceId = DEVICE,
                territoriesPermitted = true,
                territoryIds = setOf("t-1"),
                saving = false,
            ),
        )

        store.save(DEVICE, detail("t-1", 1, "a"), jpeg(10), SAVED_AT)
        store.save(DEVICE, detail("t-2", 2, "b"), jpeg(10), SAVED_AT)

        val pruned = syncOfflineTerritoryMaps(
            store = store,
            deviceId = DEVICE,
            territoriesPermitted = true,
            territoryIds = setOf("t-2"),
            saving = false,
        )
        assertEquals(listOf("t-2"), pruned?.map { it.detail.territoryId })

        val cleared = syncOfflineTerritoryMaps(
            store = store,
            deviceId = DEVICE,
            territoriesPermitted = false,
            territoryIds = null,
            saving = false,
        )
        assertEquals(emptyList<String>(), cleared?.map { it.detail.territoryId })
        assertTrue(store.isEmpty())
    }

    private fun card(number: Int, hasPreview: Boolean) = TerritoryCardSummary(
        territoryId = "t-$number",
        number = number,
        locality = "Riverside",
        allocationType = "service_group",
        allocationPurpose = "field_service",
        responsibleLabel = "North Group",
        assignedDate = null,
        estimatedCompletionDate = null,
        hasPreview = hasPreview,
    )

    private fun detail(id: String, number: Int, revisionChar: String) = TerritoryCardDetail(
        territoryId = id,
        number = number,
        locality = "Riverside",
        allocationType = "service_group",
        allocationPurpose = "field_service",
        responsibleLabel = "North Group",
        assignedDate = "2026-10-01",
        estimatedCompletionDate = null,
        mapCard = TerritoryMapCardReference(
            revision = revisionChar.repeat(64),
            byteSize = 10,
            width = 1_600,
            height = 800,
            capturedAt = "2026-09-30 10:00:00",
        ),
        highlightedRoads = listOf("Example Avenue"),
    )

    private fun jpeg(size: Int) = ByteArray(size) { (0xD8 + it).toByte() }

    private fun findRepositoryFile(relativePath: String): Path {
        var current: Path? = Path.of("").toAbsolutePath().normalize()
        while (current != null) {
            val candidate = current.resolve(relativePath)
            if (Files.isRegularFile(candidate)) return candidate
            current = current.parent
        }
        error("Repository file not found: $relativePath")
    }

    private class InMemoryTestCipher(
        private val onFirstEncrypt: (() -> Unit)? = null,
    ) : OfflineMapCipher {
        private val key: SecretKey = KeyGenerator.getInstance("AES").apply { init(256) }.generateKey()
        private var invoked = false

        override fun encrypt(plain: ByteArray): ByteArray {
            if (!invoked) {
                invoked = true
                onFirstEncrypt?.invoke()
            }
            val cipher = Cipher.getInstance("AES/GCM/NoPadding")
            cipher.init(Cipher.ENCRYPT_MODE, key)
            return cipher.iv + cipher.doFinal(plain)
        }

        override fun decrypt(sealed: ByteArray): ByteArray {
            val cipher = Cipher.getInstance("AES/GCM/NoPadding")
            cipher.init(Cipher.DECRYPT_MODE, key, GCMParameterSpec(128, sealed, 0, 12))
            return cipher.doFinal(sealed, 12, sealed.size - 12)
        }

        override fun destroyKey() = Unit
    }

    private companion object {
        const val DEVICE = "device-1"
        const val SAVED_AT = "2026-10-09 08:00:00"
    }
}

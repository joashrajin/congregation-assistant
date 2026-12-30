package za.org.congregationassistant.data

import kotlinx.coroutines.Dispatchers
import kotlinx.coroutines.delay
import kotlinx.coroutines.runBlocking
import kotlinx.coroutines.withContext
import org.json.JSONObject
import org.junit.Assert.assertEquals
import org.junit.Assert.assertFalse
import org.junit.Assert.assertNotNull
import org.junit.Assert.assertNull
import org.junit.Assert.assertTrue
import org.junit.Rule
import org.junit.Test
import org.junit.rules.TemporaryFolder
import java.io.File
import java.security.ProviderException
import java.util.concurrent.CountDownLatch
import java.util.concurrent.TimeUnit
import java.util.concurrent.atomic.AtomicInteger
import kotlin.concurrent.thread
import javax.crypto.Cipher
import javax.crypto.KeyGenerator
import javax.crypto.SecretKey
import javax.crypto.spec.GCMParameterSpec

class OfflineTerritoryMapStoreTest {
    @get:Rule
    val folder = TemporaryFolder()

    private val cipher = TestCipher()
    private val directory: File get() = File(folder.root, "offline")
    private val store: OfflineTerritoryMapStore get() = OfflineTerritoryMapStore(directory, cipher)

    @Test
    fun `a saved card comes back with its map, and nothing is stored in the clear`() {
        val image = jpeg(10)
        store.save(DEVICE, detail("t-1", 1, "a"), image, SAVED_AT)

        val (card, loaded) = requireNotNull(store.load(DEVICE, "t-1"))
        assertEquals(detail("t-1", 1, "a"), card.detail)
        assertEquals(SAVED_AT, card.savedAt)
        assertTrue(loaded.contentEquals(image))
        assertEquals("a".repeat(64), store.savedRevision(DEVICE, "t-1"))
        directory.listFiles().orEmpty().forEach { file ->
            val raw = file.readBytes()
            assertFalse("${file.name} holds the JPEG in the clear", raw.containsSequence(image))
            assertFalse(String(raw).contains("Riverside"))
            assertFalse("A file name reveals the territory", file.name.contains("t-1"))
        }
    }

    @Test
    fun `a saved card keeps its type, and one saved before the types is house-to-house`() {
        store.save(DEVICE, detail("t-1", 1, "a").copy(territoryType = "business"), jpeg(10), SAVED_AT)
        assertEquals("business", store.cards(DEVICE).single().detail.territoryType)

        val index = File(directory, OfflineTerritoryMapStore.INDEX_FILE)
        val older = JSONObject(String(cipher.decrypt(index.readBytes())))
        older.getJSONArray("cards").getJSONObject(0).remove("territoryType")
        index.writeBytes(cipher.encrypt(older.toString().toByteArray()))
        assertEquals("house_to_house", store.cards(DEVICE).single().detail.territoryType)
    }

    @Test
    fun `another phone connection never sees, and erases, the saved maps`() {
        store.save(DEVICE, detail("t-1", 1, "a"), jpeg(10), SAVED_AT)

        assertEquals(emptyList<OfflineTerritoryCard>(), store.cards("other-device"))
        assertTrue(store.isEmpty())
        assertNull(store.load(DEVICE, "t-1"))
        assertTrue(cipher.destroyed)
    }

    @Test
    fun `cards that leave the list are pruned with their files`() {
        store.save(DEVICE, detail("t-1", 1, "a"), jpeg(10), SAVED_AT)
        store.save(DEVICE, detail("t-2", 2, "b"), jpeg(10), SAVED_AT)
        val filesBefore = directory.listFiles().orEmpty().size

        store.retainOnly(DEVICE, setOf("t-2"))

        assertEquals(listOf("t-2"), store.cards(DEVICE).map { it.detail.territoryId })
        assertNull(store.load(DEVICE, "t-1"))
        assertEquals(filesBefore - 1, directory.listFiles().orEmpty().size)
        store.retainOnly(DEVICE, emptySet())
        assertTrue(store.isEmpty())
    }

    @Test
    fun `details refresh in place only while the map is unchanged`() {
        store.save(DEVICE, detail("t-1", 1, "a"), jpeg(10), SAVED_AT)
        val renamed = detail("t-1", 1, "a").copy(responsibleLabel = "South Group")

        assertTrue(store.updateDetail(DEVICE, renamed, "2026-10-09 09:00:00"))
        assertEquals("South Group", store.cards(DEVICE).single().detail.responsibleLabel)
        assertFalse(store.updateDetail(DEVICE, detail("t-1", 1, "b"), SAVED_AT))
        assertFalse(store.updateDetail(DEVICE, detail("t-9", 9, "a"), SAVED_AT))
    }

    @Test
    fun `a damaged store is erased instead of half-trusted`() {
        store.save(DEVICE, detail("t-1", 1, "a"), jpeg(10), SAVED_AT)
        File(directory, OfflineTerritoryMapStore.INDEX_FILE).writeBytes(ByteArray(40) { 7 })

        assertEquals(emptyList<OfflineTerritoryCard>(), store.cards(DEVICE))
        assertTrue(store.isEmpty())
    }

    @Test
    fun `a locked phone keeps its saved maps`() {
        store.save(DEVICE, detail("t-1", 1, "a"), jpeg(10), SAVED_AT)
        cipher.locked = true

        assertEquals(emptyList<OfflineTerritoryCard>(), store.cards(DEVICE))
        assertFalse(store.isEmpty())
        val lockedSave = runCatching { store.save(DEVICE, detail("t-2", 2, "b"), jpeg(10), SAVED_AT) }
        assertTrue(lockedSave.exceptionOrNull() is CredentialDeviceLockedException)
        cipher.locked = false
        assertNotNull(store.load(DEVICE, "t-1"))
        assertEquals(listOf("t-1"), store.cards(DEVICE).map { it.detail.territoryId })
    }

    @Test
    fun `a passing Keystore error keeps the saved maps and is reported as storage`() {
        store.save(DEVICE, detail("t-1", 1, "a"), jpeg(10), SAVED_AT)
        cipher.failure = ProviderException("Keystore is busy")

        assertEquals(emptyList<OfflineTerritoryCard>(), store.cards(DEVICE))
        val failedSave = runCatching { store.save(DEVICE, detail("t-2", 2, "b"), jpeg(10), SAVED_AT) }
        assertTrue(failedSave.exceptionOrNull() is OfflineMapStorageException)
        assertFalse(cipher.destroyed)

        cipher.failure = null
        assertEquals(listOf("t-1"), store.cards(DEVICE).map { it.detail.territoryId })
    }

    @Test
    fun `a save after the connection changed erases the old copies first and still saves`() {
        store.save("old-device", detail("t-1", 1, "a"), jpeg(10), SAVED_AT)

        store.save(DEVICE, detail("t-2", 2, "b"), jpeg(10), SAVED_AT)

        assertEquals(listOf("t-2"), store.cards(DEVICE).map { it.detail.territoryId })
        assertNotNull(store.load(DEVICE, "t-2"))
        assertNull(store.load(DEVICE, "t-1"))
    }

    @Test
    fun `only a matching map can be saved`() {
        val wrongSize = runCatching {
            store.save(DEVICE, detail("t-1", 1, "a"), jpeg(9), SAVED_AT)
        }
        assertTrue(wrongSize.isFailure)
        assertTrue(store.isEmpty())
    }

    @Test
    fun `a missing or damaged map image is not skipped when refreshing details`() {
        store.save(DEVICE, detail("t-1", 1, "a"), jpeg(10), SAVED_AT)
        val mapFile = directory.listFiles().orEmpty().single { it.name != OfflineTerritoryMapStore.INDEX_FILE }
        mapFile.writeBytes(ByteArray(30) { 9 })

        assertNull(store.load(DEVICE, "t-1"))
        assertFalse(mapFile.exists())
        assertFalse(store.updateDetail(DEVICE, detail("t-1", 1, "a"), "2026-10-09 09:00:00"))
    }

    @Test
    fun `a batch runs at most four cards at once and every card is saved`() = runBlocking {
        val shared = store
        val inFlight = AtomicInteger(0)
        val maxInFlight = AtomicInteger(0)
        val done = AtomicInteger(0)

        runBoundedOfflineBatch(
            items = (1..20).map { detail("t-$it", it, "a") },
            concurrency = MobileApiClient.MAX_PARALLEL_REQUESTS,
            onItemComplete = { done.incrementAndGet() },
        ) { card ->
            maxInFlight.accumulateAndGet(inFlight.incrementAndGet(), ::maxOf)
            try {
                delay(5)
                withContext(Dispatchers.IO) { shared.save(DEVICE, card, jpeg(10), SAVED_AT) }
            } finally {
                inFlight.decrementAndGet()
            }
        }

        assertEquals(4, MobileApiClient.MAX_PARALLEL_REQUESTS)
        assertTrue("expected more than one card at once", maxInFlight.get() > 1)
        assertTrue("expected at most four cards at once", maxInFlight.get() <= 4)
        assertEquals(20, done.get())
        assertEquals((1..20).toList(), store.cards(DEVICE).map { it.detail.number })
    }

    @Test
    fun `a batch stopped part-way keeps every finished card listed and loadable after a restart`() = runBlocking {
        val shared = store
        val saved = java.util.Collections.synchronizedSet(mutableSetOf<String>())
        var fatal: Exception? = null

        // Card 9 fails for good (as a rate limit or a lost network would). Nothing
        // runs afterwards, exactly as when the app is stopped there.
        runBoundedOfflineBatch(
            items = (1..20).map { detail("t-$it", it, "a") },
            concurrency = MobileApiClient.MAX_PARALLEL_REQUESTS,
            onFatalError = { fatal = it },
        ) { card ->
            delay(5)
            if (card.number == 9) throw ApiException(429, "rate_limited", "Too many requests")
            withContext(Dispatchers.IO) { shared.save(DEVICE, card, jpeg(10), SAVED_AT) }
            saved += card.territoryId
        }

        assertTrue(fatal is ApiException)
        assertTrue("some cards finished before the stop", saved.isNotEmpty())
        assertTrue("the batch stopped early", saved.size < 19)
        // A new store reads only what is on disk, as the app does when it starts again.
        val restarted = OfflineTerritoryMapStore(directory, cipher)
        assertEquals(saved.toSet(), restarted.cards(DEVICE).map { it.detail.territoryId }.toSet())
        saved.forEach { id -> assertNotNull("$id loads after a restart", restarted.load(DEVICE, id)) }
        // And nothing else is left in storage: one file per card, plus the list.
        assertEquals(saved.size + 1, directory.listFiles()!!.size)
    }

    @Test
    fun `cards refused with 403 or 404 are skipped and the rest are saved`() = runBlocking {
        val shared = store
        val done = AtomicInteger(0)
        var fatal: Exception? = null

        runBoundedOfflineBatch(
            items = (1..8).map { detail("t-$it", it, "a") },
            concurrency = MobileApiClient.MAX_PARALLEL_REQUESTS,
            isSkippableError = { it is ApiException && (it.status == 403 || it.status == 404) },
            onItemComplete = { done.incrementAndGet() },
            onFatalError = { fatal = it },
        ) { card ->
            if (card.number == 2) throw ApiException(403, "forbidden", "Not yours")
            if (card.number == 5) throw ApiException(404, "not_found", "Gone")
            withContext(Dispatchers.IO) { shared.save(DEVICE, card, jpeg(10), SAVED_AT) }
        }

        assertNull(fatal)
        assertEquals(8, done.get())
        assertEquals(listOf(1, 3, 4, 6, 7, 8), store.cards(DEVICE).map { it.detail.number })
    }

    @Test
    fun `a card pruned while a batch is saving is not put back`() = runBlocking {
        val shared = store
        val cards = (1..12).map { detail("t-$it", it, "a") }
        // t-1 was saved by an earlier batch. While this one saves the rest, a
        // refresh finds that territory has been returned.
        shared.save(DEVICE, cards.first(), jpeg(10), SAVED_AT)

        runBoundedOfflineBatch(items = cards.drop(1), concurrency = MobileApiClient.MAX_PARALLEL_REQUESTS) { card ->
            delay(5)
            withContext(Dispatchers.IO) {
                if (card.number == 8) {
                    shared.retainOnly(DEVICE, cards.map { it.territoryId }.toSet() - "t-1")
                }
                shared.save(DEVICE, card, jpeg(10), SAVED_AT)
            }
        }

        val listed = store.cards(DEVICE).map { it.detail.territoryId }
        assertFalse("the returned territory stays out of the list", "t-1" in listed)
        assertEquals(11, listed.size)
        assertNull(store.load(DEVICE, "t-1"))
        assertEquals("no map file is left for it", 11 + 1, directory.listFiles()!!.size)
    }

    @Test
    fun `a saved card opened while a batch replaces its map always loads a whole copy`() = runBlocking {
        val shared = store
        (1..8).forEach { shared.save(DEVICE, detail("t-$it", it, "a"), jpeg(10), SAVED_AT) }
        val changed = (1..8).map { detail("t-$it", it, "b").copy(mapCard = detail("t-$it", it, "b").mapCard!!.copy(byteSize = 12)) }

        runBoundedOfflineBatch(items = changed, concurrency = MobileApiClient.MAX_PARALLEL_REQUESTS) { card ->
            withContext(Dispatchers.IO) {
                shared.save(DEVICE, card, jpeg(12), SAVED_AT)
                // Any card, at any point: the list and the map always agree.
                (1..8).forEach { number ->
                    val loaded = shared.load(DEVICE, "t-$number")
                    assertNotNull("t-$number loads during the batch", loaded)
                    assertEquals(loaded!!.first.detail.mapCard!!.byteSize, loaded.second.size)
                }
            }
        }

        assertTrue(store.cards(DEVICE).all { it.detail.mapCard?.byteSize == 12 })
    }

    @Test
    fun `maps erased during a batch are not written back by a card still downloading`() {
        val shared = store
        val atStart = shared.eraseCount()
        assertTrue(shared.save(DEVICE, detail("t-1", 1, "a"), jpeg(10), SAVED_AT, atStart))

        shared.clear()

        assertFalse(shared.save(DEVICE, detail("t-2", 2, "a"), jpeg(10), SAVED_AT, atStart))
        assertFalse(shared.updateDetail(DEVICE, detail("t-1", 1, "a"), SAVED_AT, atStart))
        assertTrue(shared.isEmpty())
        assertFalse(directory.exists())
        // A save that is not part of that batch still works.
        assertTrue(shared.save(DEVICE, detail("t-3", 3, "a"), jpeg(10), SAVED_AT))
    }

    @Test
    fun `the store erasing another connection's copies does not stop the batch that found them`() {
        store.save("old-device", detail("t-9", 9, "a"), jpeg(10), SAVED_AT)
        val shared = store
        val atStart = shared.eraseCount()

        assertTrue(shared.save(DEVICE, detail("t-1", 1, "a"), jpeg(10), SAVED_AT, atStart))
        assertTrue(shared.save(DEVICE, detail("t-2", 2, "a"), jpeg(10), SAVED_AT, atStart))

        assertEquals(listOf("t-1", "t-2"), store.cards(DEVICE).map { it.detail.territoryId })
    }

    @Test
    fun `pruning removes map files that no listed card owns`() {
        store.save(DEVICE, detail("t-1", 1, "a"), jpeg(10), SAVED_AT)
        val stray = File(directory, "map-${"0".repeat(64)}.bin").apply { writeBytes(ByteArray(8)) }
        val halfWritten = File(directory, "map-${"1".repeat(64)}.bin.tmp").apply { writeBytes(ByteArray(8)) }

        // Nothing leaves the list, but the files nothing could show still go.
        store.retainOnly(DEVICE, setOf("t-1"))

        assertFalse(stray.exists())
        assertFalse(halfWritten.exists())
        assertNotNull(store.load(DEVICE, "t-1"))
        assertEquals(2, directory.listFiles()!!.size)
    }

    @Test
    fun `pruning removes map files left with no list at all`() {
        directory.mkdirs()
        val stray = File(directory, "map-${"0".repeat(64)}.bin").apply { writeBytes(ByteArray(8)) }

        store.retainOnly(DEVICE, setOf("t-1"))

        assertFalse(stray.exists())
    }

    @Test
    fun `pruning on a locked phone leaves every file alone`() {
        store.save(DEVICE, detail("t-1", 1, "a"), jpeg(10), SAVED_AT)
        val stray = File(directory, "map-${"0".repeat(64)}.bin").apply { writeBytes(ByteArray(8)) }
        cipher.locked = true

        store.retainOnly(DEVICE, emptySet())

        cipher.locked = false
        assertTrue(stray.exists())
        assertNotNull(store.load(DEVICE, "t-1"))
    }

    @Test
    fun `a card that leaves the list while its map is downloading is not saved`() {
        val shared = store
        // The batch notes the list it works from, then fetches t-2 and t-3.
        val atStart = shared.retainCount()
        assertTrue(shared.save(DEVICE, detail("t-1", 1, "a"), jpeg(10), SAVED_AT, ifRetainCount = atStart))

        // A refresh finds t-2 returned while both are still on their way.
        shared.retainOnly(DEVICE, setOf("t-1", "t-3"))

        assertFalse(shared.save(DEVICE, detail("t-2", 2, "a"), jpeg(10), SAVED_AT, ifRetainCount = atStart))
        assertFalse(shared.updateDetail(DEVICE, detail("t-2", 2, "a"), SAVED_AT, ifRetainCount = atStart))
        assertTrue(shared.save(DEVICE, detail("t-3", 3, "a"), jpeg(10), SAVED_AT, ifRetainCount = atStart))
        assertTrue(shared.updateDetail(DEVICE, detail("t-1", 1, "a"), SAVED_AT, ifRetainCount = atStart))

        assertEquals(listOf("t-1", "t-3"), store.cards(DEVICE).map { it.detail.territoryId })
        assertNull(store.load(DEVICE, "t-2"))
        assertEquals("no map file is left for it", 2 + 1, directory.listFiles()!!.size)
        // A batch started from a newer list is not held to the older one.
        assertTrue(
            shared.save(DEVICE, detail("t-2", 2, "a"), jpeg(10), SAVED_AT, ifRetainCount = shared.retainCount()),
        )
    }

    @Test
    fun `a card that leaves the list before the batch has saved anything is not saved`() {
        val shared = store
        // Nothing is saved yet, so there is no list file; the batch has t-1 and t-2 on their way.
        val atStart = shared.retainCount()
        assertTrue(shared.isEmpty())

        // A refresh finds t-2 returned before the first card of the batch lands.
        shared.retainOnly(DEVICE, setOf("t-1"))
        shared.eraseIfUnlisted()

        assertFalse(shared.save(DEVICE, detail("t-2", 2, "a"), jpeg(10), SAVED_AT, ifRetainCount = atStart))
        assertTrue(shared.isEmpty())
        assertTrue("nothing is left on disk", directory.listFiles().isNullOrEmpty())
        assertTrue(shared.save(DEVICE, detail("t-1", 1, "a"), jpeg(10), SAVED_AT, ifRetainCount = atStart))
        assertEquals(listOf("t-1"), store.cards(DEVICE).map { it.detail.territoryId })
        assertNull(store.load(DEVICE, "t-2"))
    }

    @Test
    fun `a card that leaves the list of a locked phone is still not saved by the running batch`() {
        val shared = store
        shared.save(DEVICE, detail("t-1", 1, "a"), jpeg(10), SAVED_AT)
        val atStart = shared.retainCount()
        cipher.locked = true
        shared.retainOnly(DEVICE, setOf("t-1"))
        cipher.locked = false

        assertFalse(shared.save(DEVICE, detail("t-2", 2, "a"), jpeg(10), SAVED_AT, ifRetainCount = atStart))
        assertEquals(listOf("t-1"), store.cards(DEVICE).map { it.detail.territoryId })
    }

    @Test
    fun `a first save stopped between its map and the list leaves nothing once swept`() {
        val shared = store
        // The map is written, then the list write fails: as when the app is stopped there.
        cipher.failAfterEncrypts = 1
        assertTrue(runCatching { shared.save(DEVICE, detail("t-1", 1, "a"), jpeg(10), SAVED_AT) }.isFailure)
        cipher.failAfterEncrypts = null
        assertTrue(shared.isEmpty())
        assertEquals(1, directory.listFiles()!!.size)
        assertTrue(shared.sizeBytes() > 0)

        shared.eraseIfUnlisted()

        assertFalse(directory.exists())
        assertEquals(0L, shared.sizeBytes())
        // Nothing was erased from under a batch: the sweep is the store's own repair.
        assertEquals(0L, shared.eraseCount())
        assertTrue(shared.save(DEVICE, detail("t-1", 1, "a"), jpeg(10), SAVED_AT, shared.eraseCount()))
    }

    @Test
    fun `the sweep leaves a list alone, readable or not`() {
        val shared = store
        shared.save(DEVICE, detail("t-1", 1, "a"), jpeg(10), SAVED_AT)
        cipher.locked = true

        shared.eraseIfUnlisted()

        cipher.locked = false
        assertFalse(cipher.destroyed)
        assertNotNull(store.load(DEVICE, "t-1"))
        // And with nothing stored at all there is nothing to do.
        shared.clear()
        cipher.destroyed = false
        shared.eraseIfUnlisted()
        assertFalse(cipher.destroyed)
    }

    @Test
    fun `markErased returns without waiting for lock and stops queued saves from writing back`() {
        val shared = store
        val atStart = shared.eraseCount()
        val enteredEncrypt = CountDownLatch(1)
        val releaseEncrypt = CountDownLatch(1)
        cipher.onEncrypt = {
            enteredEncrypt.countDown()
            assertTrue("timed out waiting to release encrypt", releaseEncrypt.await(30, TimeUnit.SECONDS))
        }

        val inFlightSave = thread {
            shared.save(DEVICE, detail("t-1", 1, "a"), jpeg(10), SAVED_AT, ifEraseCount = atStart)
        }
        assertTrue("timed out waiting for save to hold lock", enteredEncrypt.await(5, TimeUnit.SECONDS))

        // save() holds the lock inside encrypt() until releaseEncrypt opens, so markErased() ending
        // before that proves it does not wait for the lock. In its own thread, so that waiting
        // after all fails the test instead of hanging it.
        val marking = thread { shared.markErased() }
        marking.join(5_000)
        assertFalse("markErased() waits for the lock", marking.isAlive)
        assertTrue("the save still holds the lock", inFlightSave.isAlive)
        assertEquals(atStart + 1, shared.eraseCount())

        // A queued save and detail update started with the pre-erase count must both be rejected
        // once lock is released.
        var queuedSaveResult: Boolean? = null
        var queuedUpdateResult: Boolean? = null
        val queuedWorker = thread {
            queuedSaveResult = shared.save(DEVICE, detail("t-2", 2, "b"), jpeg(10), SAVED_AT, ifEraseCount = atStart)
            queuedUpdateResult = shared.updateDetail(DEVICE, detail("t-1", 1, "a"), SAVED_AT, ifEraseCount = atStart)
        }

        cipher.onEncrypt = null
        releaseEncrypt.countDown()
        inFlightSave.join(5_000)
        queuedWorker.join(5_000)
        assertFalse(inFlightSave.isAlive)
        assertFalse(queuedWorker.isAlive)
        assertEquals(false, queuedSaveResult)
        assertEquals(false, queuedUpdateResult)
        assertEquals(listOf("t-1"), shared.cards(DEVICE).map { it.detail.territoryId })

        shared.clear()
        assertTrue(shared.isEmpty())
        assertFalse(shared.save(DEVICE, detail("t-3", 3, "c"), jpeg(10), SAVED_AT, ifEraseCount = atStart))
        assertTrue(shared.isEmpty())
    }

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

    private fun ByteArray.containsSequence(needle: ByteArray): Boolean =
        (0..size - needle.size).any { start -> needle.indices.all { this[start + it] == needle[it] } }

    /** AES-GCM with an in-memory key; "locked" mimics Keystore refusing while the phone is locked. */
    private class TestCipher : OfflineMapCipher {
        private val key: SecretKey = KeyGenerator.getInstance("AES").apply { init(256) }.generateKey()
        var locked = false
        var failure: Exception? = null
        var destroyed = false

        /** When set, this many more encryptions work and the ones after fail like a passing storage error. */
        var failAfterEncrypts: Int? = null
        var onEncrypt: (() -> Unit)? = null

        override fun encrypt(plain: ByteArray): ByteArray {
            onEncrypt?.invoke()
            if (locked) throw lockedFailure()
            failure?.let { throw it }
            failAfterEncrypts?.let { left ->
                if (left <= 0) throw ProviderException("Keystore is busy")
                failAfterEncrypts = left - 1
            }
            val cipher = Cipher.getInstance("AES/GCM/NoPadding")
            cipher.init(Cipher.ENCRYPT_MODE, key)
            return cipher.iv + cipher.doFinal(plain)
        }

        override fun decrypt(sealed: ByteArray): ByteArray {
            if (locked) throw lockedFailure()
            failure?.let { throw it }
            val cipher = Cipher.getInstance("AES/GCM/NoPadding")
            cipher.init(Cipher.DECRYPT_MODE, key, GCMParameterSpec(128, sealed, 0, 12))
            return cipher.doFinal(sealed, 12, sealed.size - 12)
        }

        override fun destroyKey() {
            destroyed = true
        }

        private fun lockedFailure() = CredentialDeviceLockedException()
    }

    private companion object {
        const val DEVICE = "device-1"
        const val SAVED_AT = "2026-10-09 08:00:00"
    }
}

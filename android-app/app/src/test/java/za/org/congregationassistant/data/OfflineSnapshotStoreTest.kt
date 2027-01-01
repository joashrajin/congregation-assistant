package za.org.congregationassistant.data

import org.junit.Assert.assertArrayEquals
import org.junit.Assert.assertEquals
import org.junit.Assert.assertFalse
import org.junit.Assert.assertNull
import org.junit.Assert.assertTrue
import org.junit.Rule
import org.junit.Test
import org.junit.rules.TemporaryFolder
import java.io.File
import java.time.Duration
import java.time.Instant
import java.util.concurrent.CountDownLatch
import java.util.concurrent.TimeUnit
import javax.crypto.AEADBadTagException
import javax.crypto.Cipher
import javax.crypto.KeyGenerator
import javax.crypto.SecretKey
import javax.crypto.spec.GCMParameterSpec
import kotlin.concurrent.thread

class OfflineSnapshotStoreTest {
    @get:Rule
    val folder = TemporaryFolder()

    private val cipher = TestCipher()
    private var now = Instant.parse("2026-10-16T08:00:00Z")
    private val directory: File get() = File(folder.root, "snapshot")
    private val store: OfflineSnapshotStore get() = OfflineSnapshotStore(directory, cipher) { now }

    @Test
    fun `a saved answer comes back with when it was saved, and nothing is stored in the clear`() {
        store.save(DEVICE, OfflineSnapshotStore.Kind.SCHEDULE, SCHEDULE_JSON)

        assertEquals(
            OfflineSnapshot(SCHEDULE_JSON, "2026-10-16 08:00:00"),
            store.load(DEVICE, OfflineSnapshotStore.Kind.SCHEDULE),
        )
        // The Overview's copy is kept apart from the schedule's.
        assertNull(store.load(DEVICE, OfflineSnapshotStore.Kind.ASSIGNMENTS))
        directory.listFiles().orEmpty().forEach { file ->
            assertFalse("${file.name} holds a name in the clear", String(file.readBytes()).contains("Seth Holloway"))
        }
        assertTrue(store.sizeBytes() > 0)
    }

    @Test
    fun `the students' slips are left out of the saved schedule, and the rest is kept`() {
        val answer = """{"weeks":[{"id":"w1","studentSlips":[{"text":"Slip for Sam"}]},{"id":"w2"}],"classroomCount":2}"""
        val kept = store.apply { assertTrue(save(DEVICE, OfflineSnapshotStore.Kind.SCHEDULE, answer)) }
        val raw = requireNotNull(kept.load(DEVICE, OfflineSnapshotStore.Kind.SCHEDULE)).raw

        assertFalse(raw.contains("Slip"))
        val schedule = org.json.JSONObject(raw)
        assertEquals(2, schedule.getInt("classroomCount"))
        assertEquals("w2", schedule.getJSONArray("weeks").getJSONObject(1).getString("id"))
        assertFalse("the same answer again is unchanged", kept.save(DEVICE, OfflineSnapshotStore.Kind.SCHEDULE, answer))
    }

    @Test
    fun `another phone connection never sees the copy, and it is erased`() {
        store.save(DEVICE, OfflineSnapshotStore.Kind.SCHEDULE, SCHEDULE_JSON)

        assertNull(store.load("other-device", OfflineSnapshotStore.Kind.SCHEDULE))
        assertNull(store.load(DEVICE, OfflineSnapshotStore.Kind.SCHEDULE))
    }

    @Test
    fun `a copy older than thirty days, or saved in the future, is erased`() {
        store.save(DEVICE, OfflineSnapshotStore.Kind.SCHEDULE, SCHEDULE_JSON)
        now = now.plus(OfflineSnapshotStore.MAX_AGE).plusSeconds(1)
        assertNull(store.load(DEVICE, OfflineSnapshotStore.Kind.SCHEDULE))
        assertEquals(0L, store.sizeBytes())

        store.save(DEVICE, OfflineSnapshotStore.Kind.SCHEDULE, SCHEDULE_JSON)
        now = now.minus(Duration.ofDays(3))
        assertNull(store.load(DEVICE, OfflineSnapshotStore.Kind.SCHEDULE))
    }

    @Test
    fun `a locked phone keeps its copy, and a damaged one is erased`() {
        store.save(DEVICE, OfflineSnapshotStore.Kind.ASSIGNMENTS, SCHEDULE_JSON)
        cipher.locked = true
        assertNull(store.load(DEVICE, OfflineSnapshotStore.Kind.ASSIGNMENTS))
        cipher.locked = false
        assertEquals(SCHEDULE_JSON, store.load(DEVICE, OfflineSnapshotStore.Kind.ASSIGNMENTS)?.raw)

        cipher.failure = AEADBadTagException()
        assertNull(store.load(DEVICE, OfflineSnapshotStore.Kind.ASSIGNMENTS))
        assertFalse(cipher.destroyed)
        cipher.failure = null
        assertNull(store.load(DEVICE, OfflineSnapshotStore.Kind.ASSIGNMENTS))

        val kept = store
        kept.save(DEVICE, OfflineSnapshotStore.Kind.SCHEDULE, SCHEDULE_JSON)
        kept.save(DEVICE, OfflineSnapshotStore.Kind.ASSIGNMENTS, SCHEDULE_JSON)
        cipher.failure = java.security.UnrecoverableKeyException("Key lost")
        assertNull(kept.load(DEVICE, OfflineSnapshotStore.Kind.SCHEDULE))
        assertTrue(cipher.destroyed)
        // The lost key sealed every copy: all of them go, and the same answer
        // is written again under the new key instead of being skipped.
        assertEquals(0L, kept.sizeBytes())
        cipher.failure = null
        assertTrue(kept.save(DEVICE, OfflineSnapshotStore.Kind.ASSIGNMENTS, SCHEDULE_JSON))
    }

    @Test
    fun `a file of the pinned notice comes back as it was, and nothing of it is stored in the clear`() {
        assertTrue(store.keepPinnedFile(DEVICE, "f-1", PICTURE))

        assertArrayEquals(PICTURE, store.pinnedFile(DEVICE, "f-1"))
        assertNull(store.pinnedFile(DEVICE, "f-2"))
        val file = directory.listFiles().orEmpty().single()
        assertFalse(String(file.readBytes()).contains("Seth Holloway"))
        assertFalse("its id is not in its name", file.name.contains("f-1"))
        assertEquals("it counts in Settings", file.length(), store.sizeBytes())
        assertFalse("the content of a file never changes", store.keepPinnedFile(DEVICE, "f-1", PICTURE))
        assertEquals("only its key is sealed with the slow one", 1, cipher.encryptions)
    }

    @Test
    fun `another connection, or another file's name, never opens it`() {
        store.keepPinnedFile(DEVICE, "f-1", PICTURE)
        assertNull(store.pinnedFile("other-device", "f-1"))
        assertNull("and it is erased", store.pinnedFile(DEVICE, "f-1"))

        store.keepPinnedFile(DEVICE, "f-1", PICTURE)
        val first = directory.listFiles().orEmpty().single()
        store.keepPinnedFile(DEVICE, "f-2", PICTURE)
        val second = directory.listFiles().orEmpty().single { it != first }
        first.copyTo(second, overwrite = true)
        assertNull(store.pinnedFile(DEVICE, "f-2"))
        assertArrayEquals(PICTURE, store.pinnedFile(DEVICE, "f-1"))
    }

    @Test
    fun `only the files of the newest pinned notice stay, and the saved answers with them`() {
        store.save(DEVICE, OfflineSnapshotStore.Kind.MESSAGES, SCHEDULE_JSON)
        listOf("f-1", "f-2", "f-3").forEach { store.keepPinnedFile(DEVICE, it, PICTURE) }

        store.keepOnlyPinnedFiles(setOf("f-2", "f-9"))

        assertEquals(listOf(null, PICTURE.size, null), listOf("f-1", "f-2", "f-3").map { store.pinnedFile(DEVICE, it)?.size })
        store.keepOnlyPinnedFiles(emptySet())
        assertNull(store.pinnedFile(DEVICE, "f-2"))
        assertEquals(SCHEDULE_JSON, store.load(DEVICE, OfflineSnapshotStore.Kind.MESSAGES)?.raw)
    }

    @Test
    fun `it goes with the saved notices, also when those are too old, and with the whole copy`() {
        fun keepBoth() {
            store.save(DEVICE, OfflineSnapshotStore.Kind.MESSAGES, SCHEDULE_JSON)
            store.keepPinnedFile(DEVICE, "f-1", PICTURE)
        }
        keepBoth()
        store.remove(OfflineSnapshotStore.Kind.SCHEDULE)
        assertArrayEquals(PICTURE, store.pinnedFile(DEVICE, "f-1"))
        store.remove(OfflineSnapshotStore.Kind.MESSAGES)
        assertNull(store.pinnedFile(DEVICE, "f-1"))

        keepBoth()
        now = now.plus(OfflineSnapshotStore.MAX_AGE).plusSeconds(1)
        assertNull(store.load(DEVICE, OfflineSnapshotStore.Kind.MESSAGES))
        assertNull(store.pinnedFile(DEVICE, "f-1"))

        keepBoth()
        store.clear()
        assertFalse(directory.exists())
        assertNull(store.pinnedFile(DEVICE, "f-1"))
    }

    @Test
    fun `one that was read before the connection ended is not kept after it`() {
        val shared = store
        val atStart = shared.eraseCount()
        shared.markErased()
        assertFalse(shared.keepPinnedFile(DEVICE, "f-1", PICTURE, ifEraseCount = atStart))
        assertFalse(directory.exists())
        assertTrue(shared.keepPinnedFile(DEVICE, "f-1", PICTURE, ifEraseCount = shared.eraseCount()))
    }

    @Test
    fun `a locked phone keeps it, and a damaged or cut off one is erased`() {
        store.keepPinnedFile(DEVICE, "f-1", PICTURE)
        val file = directory.listFiles().orEmpty().single()
        val whole = file.readBytes()
        cipher.locked = true
        assertNull(store.pinnedFile(DEVICE, "f-1"))
        cipher.locked = false
        assertArrayEquals(PICTURE, store.pinnedFile(DEVICE, "f-1"))

        val changed = whole.copyOf().also { it[it.lastIndex - 20] = (it[it.lastIndex - 20] + 1).toByte() }
        for (damaged in listOf(changed, whole.copyOf(whole.size - 1), whole.copyOf(40), whole.copyOf(3), ByteArray(0), ByteArray(64) { -1 })) {
            file.writeBytes(damaged)
            assertNull(store.pinnedFile(DEVICE, "f-1"))
            assertFalse("${damaged.size} bytes", file.exists())
        }
        assertFalse(cipher.destroyed)
    }

    @Test
    fun `clearing erases every copy and the key`() {
        store.save(DEVICE, OfflineSnapshotStore.Kind.SCHEDULE, SCHEDULE_JSON)
        store.save(DEVICE, OfflineSnapshotStore.Kind.ASSIGNMENTS, SCHEDULE_JSON)

        store.clear()

        assertFalse(directory.exists())
        assertTrue(cipher.destroyed)
        assertEquals(0L, store.sizeBytes())
        assertNull(store.load(DEVICE, OfflineSnapshotStore.Kind.SCHEDULE))
    }

    @Test
    fun `markErased stops a stale save without encrypting or writing files, while a fresh save still works`() {
        val shared = store
        val atStart = shared.eraseCount()

        shared.markErased()

        assertFalse(shared.save(DEVICE, OfflineSnapshotStore.Kind.SCHEDULE, SCHEDULE_JSON, ifEraseCount = atStart))
        assertEquals(0, cipher.encryptions)
        assertFalse(directory.exists())
        assertNull(shared.load(DEVICE, OfflineSnapshotStore.Kind.SCHEDULE))

        // A save started after the erase (or without an erase guard) still writes normally.
        assertTrue(
            shared.save(DEVICE, OfflineSnapshotStore.Kind.SCHEDULE, SCHEDULE_JSON, ifEraseCount = shared.eraseCount()),
        )
        assertEquals(SCHEDULE_JSON, shared.load(DEVICE, OfflineSnapshotStore.Kind.SCHEDULE)?.raw)
    }

    @Test
    fun `clear increments eraseCount so a stale save is skipped`() {
        val shared = store
        val atStart = shared.eraseCount()
        assertTrue(shared.save(DEVICE, OfflineSnapshotStore.Kind.SCHEDULE, SCHEDULE_JSON, ifEraseCount = atStart))

        shared.clear()

        assertFalse(shared.save(DEVICE, OfflineSnapshotStore.Kind.ASSIGNMENTS, SCHEDULE_JSON, ifEraseCount = atStart))
        assertFalse(directory.exists())
        assertEquals(0L, shared.sizeBytes())
    }

    @Test
    fun `markErased does not block while save is encrypting and aborts before writing stale files`() {
        val enteredEncrypt = CountDownLatch(1)
        val releaseEncrypt = CountDownLatch(1)
        val blockingCipher = TestCipher(
            onEncrypt = {
                enteredEncrypt.countDown()
                releaseEncrypt.await(10, TimeUnit.SECONDS)
            },
        )
        val shared = OfflineSnapshotStore(directory, blockingCipher) { now }
        val atStart = shared.eraseCount()
        var savedResult = true

        val saveThread = thread {
            savedResult = shared.save(
                DEVICE,
                OfflineSnapshotStore.Kind.SCHEDULE,
                SCHEDULE_JSON,
                ifEraseCount = atStart,
            )
        }
        try {
            assertTrue("timed out waiting for save() to enter encrypt", enteredEncrypt.await(5, TimeUnit.SECONDS))

            // markErased() is lock-free: it returns immediately even while save() holds lock inside encrypt().
            shared.markErased()
            assertTrue(shared.eraseCount() > atStart)

            releaseEncrypt.countDown()
            saveThread.join(5_000)
            assertFalse("saveThread did not finish in time", saveThread.isAlive)
            assertFalse("in-flight save must abort after markErased()", savedResult)
            assertFalse("aborted save must not create files on disk", directory.exists())
            assertNull(shared.load(DEVICE, OfflineSnapshotStore.Kind.SCHEDULE))
        } finally {
            releaseEncrypt.countDown()
            saveThread.join(5_000)
        }
    }

    @Test
    fun `concurrent save and clear leave the store empty`() {
        val enteredEncrypt = CountDownLatch(1)
        val releaseEncrypt = CountDownLatch(1)
        val blockingCipher = TestCipher(
            onEncrypt = {
                enteredEncrypt.countDown()
                releaseEncrypt.await(10, TimeUnit.SECONDS)
            },
        )
        val shared = OfflineSnapshotStore(directory, blockingCipher) { now }
        val atStart = shared.eraseCount()

        val saveThread = thread {
            shared.save(DEVICE, OfflineSnapshotStore.Kind.SCHEDULE, SCHEDULE_JSON, ifEraseCount = atStart)
        }
        var clearThread: Thread? = null
        try {
            assertTrue("timed out waiting for save() to enter encrypt", enteredEncrypt.await(5, TimeUnit.SECONDS))
            // Mirror clearConnectionLocalData(): markErased() on caller thread, clear() on IO thread.
            shared.markErased()
            clearThread = thread { shared.clear() }

            releaseEncrypt.countDown()
            saveThread.join(5_000)
            clearThread.join(5_000)
            assertFalse(saveThread.isAlive)
            assertFalse(clearThread.isAlive)
            assertFalse(directory.exists())
            assertTrue(blockingCipher.destroyed)
            assertEquals(0L, shared.sizeBytes())
            assertNull(shared.load(DEVICE, OfflineSnapshotStore.Kind.SCHEDULE))
        } finally {
            releaseEncrypt.countDown()
            saveThread.join(5_000)
            clearThread?.join(5_000)
        }
    }

    @Test
    fun `removing one kind keeps the other`() {
        store.save(DEVICE, OfflineSnapshotStore.Kind.SCHEDULE, SCHEDULE_JSON)
        store.save(DEVICE, OfflineSnapshotStore.Kind.ASSIGNMENTS, SCHEDULE_JSON)

        store.remove(OfflineSnapshotStore.Kind.SCHEDULE)

        assertNull(store.load(DEVICE, OfflineSnapshotStore.Kind.SCHEDULE))
        assertEquals(SCHEDULE_JSON, store.load(DEVICE, OfflineSnapshotStore.Kind.ASSIGNMENTS)?.raw)
    }

    @Test
    fun `the phone's participant id is kept apart, for its connection only, and goes with the rest`() {
        store.save(DEVICE, OfflineSnapshotStore.Kind.SCHEDULE, SCHEDULE_JSON)
        store.save(DEVICE, OfflineSnapshotStore.Kind.PARTICIPANT, "participant-7")

        assertEquals("participant-7", store.load(DEVICE, OfflineSnapshotStore.Kind.PARTICIPANT)?.raw)
        assertEquals(SCHEDULE_JSON, store.load(DEVICE, OfflineSnapshotStore.Kind.SCHEDULE)?.raw)
        directory.listFiles().orEmpty().forEach { file ->
            assertFalse("${file.name} holds the id in the clear", String(file.readBytes()).contains("participant-7"))
        }
        // Another connection never sees it.
        assertNull(store.load("other-device", OfflineSnapshotStore.Kind.PARTICIPANT))

        store.save(DEVICE, OfflineSnapshotStore.Kind.PARTICIPANT, "participant-7")
        store.clear()
        assertNull(store.load(DEVICE, OfflineSnapshotStore.Kind.PARTICIPANT))
    }

    @Test
    fun `a copy without its answer counts as damage and is erased`() {
        val file = File(directory, OfflineSnapshotStore.Kind.SCHEDULE.fileName)
        directory.mkdirs()
        val other = OfflineSnapshotStore(directory, cipher) { now }
        other.save(DEVICE, OfflineSnapshotStore.Kind.SCHEDULE, SCHEDULE_JSON)
        // Re-seal the same payload without "raw", as a half-written or older copy might be.
        val json = org.json.JSONObject(String(cipher.decrypt(file.readBytes()))).apply { remove("raw") }
        file.writeBytes(cipher.encrypt(json.toString().toByteArray()))

        assertNull(store.load(DEVICE, OfflineSnapshotStore.Kind.SCHEDULE))
        assertFalse(file.exists())
    }

    @Test
    fun `an unchanged answer is not rewritten until an hour has passed`() {
        val store = store
        store.save(DEVICE, OfflineSnapshotStore.Kind.SCHEDULE, SCHEDULE_JSON)
        val writes = cipher.encryptions
        now = now.plusSeconds(600)
        store.save(DEVICE, OfflineSnapshotStore.Kind.SCHEDULE, SCHEDULE_JSON)
        assertEquals(writes, cipher.encryptions)
        assertEquals("2026-10-16 08:00:00", store.load(DEVICE, OfflineSnapshotStore.Kind.SCHEDULE)?.savedAt)

        // A changed answer, or the same one an hour later, is saved with its new time.
        store.save(DEVICE, OfflineSnapshotStore.Kind.SCHEDULE, SCHEDULE_JSON.replace("Seth", "Sam"))
        assertEquals(writes + 1, cipher.encryptions)
        now = now.plus(OfflineSnapshotStore.REWRITE_UNCHANGED_AFTER)
        store.save(DEVICE, OfflineSnapshotStore.Kind.SCHEDULE, SCHEDULE_JSON.replace("Seth", "Sam"))
        assertEquals(writes + 2, cipher.encryptions)
        assertEquals("2026-10-16 09:10:00", store.load(DEVICE, OfflineSnapshotStore.Kind.SCHEDULE)?.savedAt)

        // After clearing, the same answer is written again.
        store.clear()
        store.save(DEVICE, OfflineSnapshotStore.Kind.SCHEDULE, SCHEDULE_JSON.replace("Seth", "Sam"))
        assertEquals(writes + 3, cipher.encryptions)
    }

    @Test
    fun `an older app's schedule is erased only when it is not what this app asks for`() {
        val file = File(directory, OfflineSnapshotStore.Kind.SCHEDULE.fileName)
        // What an app from before auxiliary classrooms left: the same file without the mark.
        fun saveAsOlderApp(raw: String) {
            store.save(DEVICE, OfflineSnapshotStore.Kind.SCHEDULE, raw)
            val json = org.json.JSONObject(String(cipher.decrypt(file.readBytes()))).apply { remove("classrooms") }
            file.writeBytes(cipher.encrypt(json.toString().toByteArray()))
        }

        // With one classroom, or a plugin that knows none, both apps get the same answer.
        listOf(SCHEDULE_JSON, """{"classroomCount":1,"weeks":[]}""").forEach { raw ->
            saveAsOlderApp(raw)
            assertEquals(raw, store.load(DEVICE, OfflineSnapshotStore.Kind.SCHEDULE)?.raw)
        }

        listOf(
            """{"classroomCount":2,"weeks":[]}""",
            // One classroom now, with a name left in the other.
            """{"classroomCount":1,"weeks":[{"parts":[{"assignmentSlots":[{"classroom":"aux_1"}]}]}]}""",
        ).forEach { raw ->
            saveAsOlderApp(raw)
            assertNull(store.load(DEVICE, OfflineSnapshotStore.Kind.SCHEDULE))
            assertFalse(file.exists())
            // The same answer saved by this app is kept.
            store.save(DEVICE, OfflineSnapshotStore.Kind.SCHEDULE, raw)
            assertEquals(raw, store.load(DEVICE, OfflineSnapshotStore.Kind.SCHEDULE)?.raw)
        }
    }

    /** AES-GCM with an in-memory key; "locked" mimics Keystore refusing while the phone is locked. */
    private class TestCipher(
        private val onEncrypt: (() -> Unit)? = null,
    ) : OfflineMapCipher {
        private val key: SecretKey = KeyGenerator.getInstance("AES").apply { init(256) }.generateKey()
        var locked = false
        var failure: Exception? = null
        var destroyed = false
        var encryptions = 0

        override fun encrypt(plain: ByteArray): ByteArray {
            if (locked) throw CredentialDeviceLockedException()
            onEncrypt?.invoke()
            encryptions += 1
            val cipher = Cipher.getInstance("AES/GCM/NoPadding")
            cipher.init(Cipher.ENCRYPT_MODE, key)
            return cipher.iv + cipher.doFinal(plain)
        }

        override fun decrypt(sealed: ByteArray): ByteArray {
            if (locked) throw CredentialDeviceLockedException()
            failure?.let { throw it }
            val cipher = Cipher.getInstance("AES/GCM/NoPadding")
            cipher.init(Cipher.DECRYPT_MODE, key, GCMParameterSpec(128, sealed, 0, 12))
            return cipher.doFinal(sealed, 12, sealed.size - 12)
        }

        override fun destroyKey() {
            destroyed = true
        }
    }

    private companion object {
        const val DEVICE = "device-1"
        val PICTURE = ("Seth Holloway ".repeat(30_000)).toByteArray()
        const val SCHEDULE_JSON = """{"weeks":[{"parts":[{"assignee":"Seth Holloway"}]}]}"""
    }
}

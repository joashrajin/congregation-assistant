package za.org.congregationassistant.data

import android.content.SharedPreferences
import java.util.concurrent.Callable
import java.util.concurrent.ConcurrentHashMap
import java.util.concurrent.CountDownLatch
import java.util.concurrent.Executors
import java.util.concurrent.TimeUnit
import java.util.concurrent.atomic.AtomicBoolean
import java.util.concurrent.atomic.AtomicInteger
import org.junit.Assert.assertEquals
import org.junit.Assert.assertFalse
import org.junit.Assert.assertNotNull
import org.junit.Assert.assertNull
import org.junit.Assert.assertTrue
import org.junit.Assert.fail
import org.junit.Test

class SecureSessionStoreCacheTest {
    @Test
    fun `warm load and loadWithOwnership skip decryption after initial cold load`() {
        val prefs = InMemorySharedPreferences()
        val seedCipher = CountingSessionEnvelopeCipher()
        val seeder = SecureSessionStore(
            preferences = prefs,
            sdkInt = 35,
            isDeviceLocked = { false },
            envelopeCipher = seedCipher,
        )
        val expected = session(DeviceMode.ADMIN)
        seeder.save(expected)

        val readCipher = CountingSessionEnvelopeCipher(seedCipher.snapshot())
        val store = SecureSessionStore(
            preferences = prefs,
            sdkInt = 35,
            isDeviceLocked = { false },
            envelopeCipher = readCipher,
        )

        // First read is cold and must decrypt exactly once.
        assertEquals(expected, store.load())
        assertEquals(1, readCipher.decryptCount.get())

        // Subsequent warm reads must hit the @Volatile cache with zero decryptions.
        repeat(10) {
            assertEquals(expected, store.load())
        }
        repeat(10) {
            val ownership = store.loadWithOwnership()
            assertNotNull(ownership)
            assertEquals(expected, ownership?.session)
            assertEquals(1L, ownership?.epoch)
        }
        assertEquals(1, readCipher.decryptCount.get())
    }

    @Test
    fun `save populates cache only after commit succeeds and serves warm reads without decrypting`() {
        val prefs = InMemorySharedPreferences(failCommit = true)
        val cipher = CountingSessionEnvelopeCipher()
        val store = SecureSessionStore(
            preferences = prefs,
            sdkInt = 35,
            isDeviceLocked = { false },
            envelopeCipher = cipher,
        )
        val expected = session(DeviceMode.ADMIN)

        try {
            store.save(expected)
            fail("Expected save() to throw when commit() fails")
        } catch (_: IllegalStateException) {
            // Expected.
        }
        assertNull(store.load())
        assertEquals(0, cipher.decryptCount.get())

        prefs.failCommit = false
        store.save(expected)
        assertEquals(expected, store.load())
        assertEquals(expected, store.loadWithOwnership()?.session)
        assertEquals(0, cipher.decryptCount.get())
    }

    @Test
    fun `clear, clearIfOwnerEpoch, and replaceIfOwned update or invalidate cache atomically`() {
        val prefs = InMemorySharedPreferences()
        val cipher = CountingSessionEnvelopeCipher()
        val store = SecureSessionStore(
            preferences = prefs,
            sdkInt = 35,
            isDeviceLocked = { false },
            envelopeCipher = cipher,
        )
        val initial = session(DeviceMode.ADMIN, accessToken = "access-v1", refreshToken = "refresh-v1")
        val rotated = session(DeviceMode.ADMIN, accessToken = "access-v2", refreshToken = "refresh-v2")
        val staleReplacement = session(DeviceMode.ADMIN, accessToken = "access-v3", refreshToken = "refresh-v3")

        store.save(initial)
        val ownership = requireNotNull(store.loadWithOwnership())
        assertEquals(0, cipher.decryptCount.get())

        assertTrue(store.replaceIfOwned(ownership, rotated))
        val afterRotate = requireNotNull(store.loadWithOwnership())
        assertEquals(rotated, afterRotate.session)
        assertEquals(ownership.epoch, afterRotate.epoch)
        assertEquals(0, cipher.decryptCount.get())

        // Stale ownership (old session value) must be rejected by exactOwnershipMatches().
        assertFalse(store.replaceIfOwned(ownership, staleReplacement))
        assertEquals(rotated, store.load())

        // Wrong epoch must not clear.
        assertFalse(store.clearIfOwnerEpoch(ownership.epoch + 99L).ownershipMatched)
        assertEquals(rotated, store.load())

        // Matching epoch clears cache and invalidates immediately.
        val cleared = store.clearIfOwnerEpoch(ownership.epoch, deleteKey = true)
        assertTrue(cleared.ownershipMatched)
        assertNull(cleared.failure)
        assertNull(store.load())
        assertNull(store.loadWithOwnership())
        assertEquals(1, cipher.deleteKeyCount.get())

        // Re-save and verify clear() invalidates cache even when SharedPreferences commit fails.
        store.save(initial)
        assertEquals(initial, store.load())
        prefs.failCommit = true
        try {
            store.clear(deleteKey = false)
            fail("Expected clear() to report commit failure")
        } catch (_: IllegalStateException) {
            // Expected.
        }
        assertNull(store.load())
        assertNull(store.loadWithOwnership())
    }

    @Test
    fun `android 15 locked keyguard evicts warm admin cache and throws until unlocked`() {
        val prefs = InMemorySharedPreferences()
        val locked = AtomicBoolean(false)
        val cipher = CountingSessionEnvelopeCipher(
            onDecrypt = {
                if (locked.get()) {
                    throw CredentialDeviceLockedException()
                }
            },
        )
        val store = SecureSessionStore(
            preferences = prefs,
            sdkInt = 35,
            isDeviceLocked = { locked.get() },
            envelopeCipher = cipher,
        )
        val admin = session(DeviceMode.ADMIN)

        store.save(admin)
        assertEquals(admin, store.load())
        assertEquals(0, cipher.decryptCount.get())

        // Lock device on Android 15+: warm admin cache must be bypassed & evicted,
        // falling through to Keystore which raises CredentialDeviceLockedException.
        locked.set(true)
        try {
            store.load()
            fail("Expected CredentialDeviceLockedException while locked")
        } catch (_: CredentialDeviceLockedException) {
            // Expected.
        }
        assertEquals(1, cipher.decryptCount.get())

        try {
            store.loadWithOwnership()
            fail("Expected CredentialDeviceLockedException while locked")
        } catch (_: CredentialDeviceLockedException) {
            // Expected.
        }
        assertEquals(2, cipher.decryptCount.get())

        // Unlock device: next read decrypts once to repopulate cache, then stays warm.
        locked.set(false)
        assertEquals(admin, store.load())
        assertEquals(3, cipher.decryptCount.get())
        assertEquals(admin, store.load())
        assertEquals(admin, store.loadWithOwnership()?.session)
        assertEquals(3, cipher.decryptCount.get())
    }

    @Test
    fun `forgetDecryptedSession drops only the in-memory copy and the next read decrypts again`() {
        val prefs = InMemorySharedPreferences()
        val cipher = CountingSessionEnvelopeCipher()
        val store = SecureSessionStore(
            preferences = prefs,
            sdkInt = 35,
            isDeviceLocked = { false },
            envelopeCipher = cipher,
        )
        val admin = session(DeviceMode.ADMIN)
        store.save(admin)
        val ownership = requireNotNull(store.loadWithOwnership())
        assertEquals(0, cipher.decryptCount.get())

        store.forgetDecryptedSession()

        assertTrue(prefs.contains("encrypted_session_v1"))
        assertEquals(0, cipher.deleteKeyCount.get())
        assertEquals(ownership, store.loadWithOwnership())
        assertEquals(1, cipher.decryptCount.get())
        assertEquals(admin, store.load())
        assertEquals(1, cipher.decryptCount.get())
    }

    @Test
    fun `android 15 keyguard locked before keystore returns the session without caching it`() {
        val prefs = InMemorySharedPreferences()
        val locked = AtomicBoolean(false)
        // Keystore has not locked yet, so decrypt still works.
        val cipher = CountingSessionEnvelopeCipher()
        val store = SecureSessionStore(
            preferences = prefs,
            sdkInt = 35,
            isDeviceLocked = { locked.get() },
            envelopeCipher = cipher,
        )
        val admin = session(DeviceMode.ADMIN)
        store.save(admin)

        locked.set(true)
        assertEquals(admin, store.load())
        assertEquals(admin, store.load())
        // Every locked read went to the Keystore: nothing was kept in memory.
        assertEquals(2, cipher.decryptCount.get())
    }

    @Test
    fun `android 15 locked keyguard keeps participant cached session readable`() {
        val prefs = InMemorySharedPreferences()
        val locked = AtomicBoolean(false)
        val cipher = CountingSessionEnvelopeCipher()
        val store = SecureSessionStore(
            preferences = prefs,
            sdkInt = 35,
            isDeviceLocked = { locked.get() },
            envelopeCipher = cipher,
        )
        val participant = session(DeviceMode.PARTICIPANT)

        store.save(participant)
        assertEquals(participant, store.load())

        locked.set(true)
        assertEquals(participant, store.load())
        assertEquals(participant, store.loadWithOwnership()?.session)
        assertEquals(0, cipher.decryptCount.get())
    }

    @Test
    fun `external envelope corruption bypasses warm cache and erases damaged storage`() {
        val prefs = InMemorySharedPreferences()
        val cipher = CountingSessionEnvelopeCipher()
        val store = SecureSessionStore(
            preferences = prefs,
            sdkInt = 35,
            isDeviceLocked = { false },
            envelopeCipher = cipher,
        )
        store.save(session(DeviceMode.PARTICIPANT))

        prefs.edit().putInt("encrypted_session_v1", 7).commit()

        assertNull(store.load())
        assertFalse(prefs.contains("encrypted_session_v1"))
        assertEquals(1, cipher.deleteKeyCount.get())
    }

    @Test
    fun `cold concurrent loadWithOwnership burst performs at most one decryption`() {
        val prefs = InMemorySharedPreferences()
        val seedCipher = CountingSessionEnvelopeCipher()
        SecureSessionStore(
            preferences = prefs,
            sdkInt = 35,
            isDeviceLocked = { false },
            envelopeCipher = seedCipher,
        ).save(session(DeviceMode.ADMIN))

        val readCipher = CountingSessionEnvelopeCipher(
            initialStore = seedCipher.snapshot(),
            onDecrypt = { Thread.sleep(25) },
        )
        val store = SecureSessionStore(
            preferences = prefs,
            sdkInt = 35,
            isDeviceLocked = { false },
            envelopeCipher = readCipher,
        )

        val workers = 13
        val ready = CountDownLatch(workers)
        val start = CountDownLatch(1)
        val executor = Executors.newFixedThreadPool(workers)
        try {
            val futures = List(workers) {
                executor.submit(
                    Callable {
                        ready.countDown()
                        assertTrue(start.await(5, TimeUnit.SECONDS))
                        store.loadWithOwnership()
                    },
                )
            }
            assertTrue(ready.await(5, TimeUnit.SECONDS))
            start.countDown()
            val results = futures.map { it.get(5, TimeUnit.SECONDS) }
            assertEquals(workers, results.size)
            results.forEach { ownership ->
                assertEquals(session(DeviceMode.ADMIN), ownership?.session)
                assertEquals(1L, ownership?.epoch)
            }
            assertEquals(1, readCipher.decryptCount.get())
        } finally {
            executor.shutdownNow()
        }
    }

    @Test
    fun `a storage key dropped while the session is cached stops a renewal before it is journaled`() {
        val prefs = InMemorySharedPreferences()
        val keyPresent = AtomicBoolean(true)
        val cipher = CountingSessionEnvelopeCipher(
            onDecrypt = {
                // What the Keystore cipher does when the alias is gone.
                if (!keyPresent.get()) throw SessionStorageKeyMissingException()
            },
        )
        val store = SecureSessionStore(
            preferences = prefs,
            sdkInt = 35,
            isDeviceLocked = { false },
            envelopeCipher = cipher,
        )
        store.save(session(DeviceMode.PARTICIPANT))
        val ownership = requireNotNull(store.loadWithOwnership())
        assertEquals(0, cipher.decryptCount.get())

        // Android drops the key; the decrypted session is still in memory.
        keyPresent.set(false)
        cipher.aliasPresent = false
        assertEquals(ownership, store.loadWithOwnership())

        // The renewal is refused before its journal is written, so no request
        // carrying the one-use token leaves, and the connection is erased the
        // way a cold read of an envelope without its key erases it.
        assertFalse(store.markRefreshStarted(ownership))
        // Once to find out without erasing, once as the cold read that erases.
        assertEquals(2, cipher.decryptCount.get())
        assertFalse(store.hasRefreshInProgress())
        assertFalse(prefs.contains("encrypted_session_v1"))
        assertNull(store.load())
        assertNull(store.currentOwnerEpoch())
        assertEquals(1, cipher.deleteKeyCount.get())
    }

    @Test
    fun `a renewal still starts from the cached session while the storage key exists or cannot be checked`() {
        val prefs = InMemorySharedPreferences()
        val cipher = CountingSessionEnvelopeCipher()
        val store = SecureSessionStore(
            preferences = prefs,
            sdkInt = 35,
            isDeviceLocked = { false },
            envelopeCipher = cipher,
        )
        val initial = session(DeviceMode.PARTICIPANT)
        store.save(initial)
        val ownership = requireNotNull(store.loadWithOwnership())

        assertTrue(store.markRefreshStarted(ownership))
        assertEquals(0, cipher.decryptCount.get())
        assertTrue(store.cancelRefresh(ownership))

        // A Keystore that cannot answer proves nothing: the cached session stands.
        cipher.aliasCheckFailure = java.security.ProviderException("Keystore is busy")
        assertTrue(store.markRefreshStarted(ownership))
        assertEquals(0, cipher.decryptCount.get())
        assertTrue(store.cancelRefresh(ownership))
        cipher.aliasCheckFailure = null

        // A wrong "missing" answer costs one decryption and nothing else: the
        // envelope itself decides, and here it still opens.
        cipher.aliasPresent = false
        assertTrue(store.markRefreshStarted(ownership))
        assertEquals(1, cipher.decryptCount.get())
        assertEquals(0, cipher.deleteKeyCount.get())
        assertEquals(initial, store.load())
    }

    @Test
    fun `a passing Keystore failure at a renewal keeps the connection and sends nothing`() {
        val prefs = InMemorySharedPreferences()
        val keystoreFailing = AtomicBoolean(false)
        val cipher = CountingSessionEnvelopeCipher(
            onDecrypt = {
                // What Android's Keystore does for a failure that is not "no such key".
                if (keystoreFailing.get()) throw java.security.UnrecoverableKeyException("Keystore failed")
            },
        )
        val store = SecureSessionStore(
            preferences = prefs,
            sdkInt = 35,
            isDeviceLocked = { false },
            envelopeCipher = cipher,
        )
        val initial = session(DeviceMode.PARTICIPANT)
        store.save(initial)
        val ownership = requireNotNull(store.loadWithOwnership())
        val envelope = prefs.getString("encrypted_session_v1", null)

        // On Android 12+ a failing Keystore answers "no such alias" too.
        keystoreFailing.set(true)
        cipher.aliasPresent = false

        // No journal, so no request carrying the one-use token leaves; and
        // nothing is erased, because the failure may pass.
        assertFalse(store.markRefreshStarted(ownership))
        assertFalse(store.hasRefreshInProgress())
        assertEquals(envelope, prefs.getString("encrypted_session_v1", null))
        assertEquals(0, cipher.deleteKeyCount.get())
        assertEquals(ownership.epoch, store.currentOwnerEpoch())
        assertEquals(initial, store.load())

        // The Keystore recovers: the next attempt renews as usual.
        keystoreFailing.set(false)
        cipher.aliasPresent = true
        assertTrue(store.markRefreshStarted(ownership))
        assertTrue(store.hasRefreshInProgress())
    }

    @Test
    fun `a missing-key answer is not believed once the Keystore reports the alias again`() {
        val prefs = InMemorySharedPreferences()
        val keyLooksGone = AtomicBoolean(false)
        lateinit var cipher: CountingSessionEnvelopeCipher
        cipher = CountingSessionEnvelopeCipher(
            onDecrypt = {
                if (keyLooksGone.compareAndSet(true, false)) {
                    // The key looked gone for this one read; the alias is back right after.
                    cipher.aliasPresent = true
                    throw SessionStorageKeyMissingException()
                }
            },
        )
        val store = SecureSessionStore(
            preferences = prefs,
            sdkInt = 35,
            isDeviceLocked = { false },
            envelopeCipher = cipher,
        )
        val initial = session(DeviceMode.PARTICIPANT)
        store.save(initial)
        val ownership = requireNotNull(store.loadWithOwnership())
        cipher.aliasPresent = false
        keyLooksGone.set(true)

        assertFalse(store.markRefreshStarted(ownership))
        assertFalse(store.hasRefreshInProgress())
        assertEquals(0, cipher.deleteKeyCount.get())
        assertEquals(initial, store.load())
    }

    private fun session(
        mode: DeviceMode,
        accessToken: String = "AAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAA",
        refreshToken: String = "BBBBBBBBBBBBBBBBBBBBBBBBBBBBBBBBBBBBBBBBBBB",
    ): MobileSession = MobileSession(
        server = "https://example.org/wp-json/clm-mobile/v1",
        deviceId = "cache-test-device",
        mode = mode,
        scopes = listOf("schedule:read", "schedule:swap"),
        accessToken = accessToken,
        accessExpiresAt = "2099-01-01 00:15:00",
        refreshToken = refreshToken,
        refreshExpiresAt = "2099-01-31 00:00:00",
    )

    internal class CountingSessionEnvelopeCipher(
        initialStore: Map<String, MobileSession> = emptyMap(),
        private val onDecrypt: () -> Unit = {},
    ) : SessionEnvelopeCipher {
        private val encodedToSession = ConcurrentHashMap(initialStore)
        private val counter = AtomicInteger()
        val encryptCount = AtomicInteger()
        val decryptCount = AtomicInteger()
        val deleteKeyCount = AtomicInteger()
        @Volatile
        var aliasPresent = true
        @Volatile
        var aliasCheckFailure: Exception? = null

        fun snapshot(): Map<String, MobileSession> = HashMap(encodedToSession)

        override fun encrypt(session: MobileSession, newPairing: Boolean): String {
            encryptCount.incrementAndGet()
            val token = "envelope-${counter.incrementAndGet()}"
            encodedToSession[token] = session
            aliasPresent = true
            return token
        }

        override fun decrypt(encoded: String): MobileSession {
            decryptCount.incrementAndGet()
            onDecrypt()
            return encodedToSession[encoded]
                ?: error("The credential envelope is invalid")
        }

        override fun aliasExists(): Boolean {
            aliasCheckFailure?.let { throw it }
            return aliasPresent
        }

        override fun deleteKey() {
            deleteKeyCount.incrementAndGet()
            aliasPresent = false
        }
    }

    internal class InMemorySharedPreferences(
        @Volatile var failCommit: Boolean = false,
    ) : SharedPreferences {
        private val values = ConcurrentHashMap<String, Any>()

        override fun getAll(): MutableMap<String, *> = HashMap(values)

        override fun getString(key: String, defValue: String?): String? {
            val value = values[key] ?: return defValue
            return value as String
        }

        @Suppress("UNCHECKED_CAST")
        override fun getStringSet(key: String, defValues: MutableSet<String>?): MutableSet<String>? {
            val value = values[key] ?: return defValues
            return value as MutableSet<String>
        }

        override fun getInt(key: String, defValue: Int): Int {
            val value = values[key] ?: return defValue
            return value as Int
        }

        override fun getLong(key: String, defValue: Long): Long {
            val value = values[key] ?: return defValue
            return value as Long
        }

        override fun getFloat(key: String, defValue: Float): Float {
            val value = values[key] ?: return defValue
            return value as Float
        }

        override fun getBoolean(key: String, defValue: Boolean): Boolean {
            val value = values[key] ?: return defValue
            return value as Boolean
        }

        override fun contains(key: String): Boolean = values.containsKey(key)

        override fun edit(): SharedPreferences.Editor = Editor()

        override fun registerOnSharedPreferenceChangeListener(
            listener: SharedPreferences.OnSharedPreferenceChangeListener?,
        ) = Unit

        override fun unregisterOnSharedPreferenceChangeListener(
            listener: SharedPreferences.OnSharedPreferenceChangeListener?,
        ) = Unit

        private inner class Editor : SharedPreferences.Editor {
            private val pending = LinkedHashMap<String, Any?>()
            private var clearAll = false

            override fun putString(key: String, value: String?): SharedPreferences.Editor = apply {
                pending[key] = value
            }

            override fun putStringSet(key: String, values: MutableSet<String>?): SharedPreferences.Editor = apply {
                pending[key] = values?.let(::HashSet)
            }

            override fun putInt(key: String, value: Int): SharedPreferences.Editor = apply {
                pending[key] = value
            }

            override fun putLong(key: String, value: Long): SharedPreferences.Editor = apply {
                pending[key] = value
            }

            override fun putFloat(key: String, value: Float): SharedPreferences.Editor = apply {
                pending[key] = value
            }

            override fun putBoolean(key: String, value: Boolean): SharedPreferences.Editor = apply {
                pending[key] = value
            }

            override fun remove(key: String): SharedPreferences.Editor = apply {
                pending[key] = null
            }

            override fun clear(): SharedPreferences.Editor = apply {
                clearAll = true
                pending.clear()
            }

            override fun commit(): Boolean {
                if (failCommit) return false
                synchronized(values) {
                    if (clearAll) values.clear()
                    pending.forEach { (key, value) ->
                        if (value == null) {
                            values.remove(key)
                        } else {
                            values[key] = value
                        }
                    }
                }
                return true
            }

            override fun apply() {
                commit()
            }
        }
    }
}

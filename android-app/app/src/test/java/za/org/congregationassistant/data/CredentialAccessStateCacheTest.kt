package za.org.congregationassistant.data

import android.content.SharedPreferences
import java.util.concurrent.ConcurrentHashMap
import java.util.concurrent.CountDownLatch
import java.util.concurrent.Executors
import java.util.concurrent.TimeUnit
import java.util.concurrent.atomic.AtomicBoolean
import java.util.concurrent.atomic.AtomicInteger
import java.util.concurrent.atomic.AtomicReference
import kotlinx.coroutines.CoroutineScope
import kotlinx.coroutines.Dispatchers
import kotlinx.coroutines.runBlocking
import kotlinx.coroutines.withContext
import org.junit.Assert.assertEquals
import org.junit.Assert.assertFalse
import org.junit.Assert.assertNull
import org.junit.Assert.assertThrows
import org.junit.Assert.assertTrue
import org.junit.Assert.fail
import org.junit.Test
import za.org.congregationassistant.ui.ADMIN_CREDENTIAL_REPAIR_MESSAGE
import za.org.congregationassistant.ui.AdminAccessGuard

class CredentialAccessStateCacheTest {
    @Test
    fun `cached credential access state fails closed before priming and performs zero aliasExists IPC after priming`() {
        val prefs = InMemorySharedPreferences()
        val envelopeCipher = FakeEnvelopeCipher(prefs, sdkInt = 35)
        val store = SecureSessionStore(
            preferences = prefs,
            sdkInt = 35,
            isDeviceLocked = { false },
            envelopeCipher = envelopeCipher,
        )
        val signingBackend = FakeSigningKeyBackend()
        val keyManager = DeviceKeyManager(
            preferences = prefs,
            sdkInt = 35,
            backend = signingBackend,
        )
        val api = MobileApiClient(sessionStore = store, keyManager = keyManager)

        // Before startup priming: fail closed with zero KeyStore aliasExists IPC.
        assertNull(store.cachedBackgroundCredentialAccessState(DeviceMode.ADMIN))
        assertNull(keyManager.cachedBackgroundCredentialAccessState(DeviceMode.ADMIN))
        assertEquals(
            BackgroundCredentialAccessState.REPAIR_REQUIRED,
            api.cachedBackgroundCredentialAccessState(DeviceMode.ADMIN),
        )
        assertEquals(0, envelopeCipher.aliasExistsCount.get())
        assertEquals(0, signingBackend.aliasExistsCount.get())

        // Simulate pairing: generate signing key and save session.
        keyManager.publicKeyBase64(DeviceMode.ADMIN)
        store.save(adminSession())
        // Re-construct fresh instances to simulate cold app start before readConnectionAtOpen().
        val coldStore = SecureSessionStore(
            preferences = prefs,
            sdkInt = 35,
            isDeviceLocked = { false },
            envelopeCipher = envelopeCipher,
        )
        val coldKeyManager = DeviceKeyManager(
            preferences = prefs,
            sdkInt = 35,
            backend = signingBackend,
        )
        val coldApi = MobileApiClient(sessionStore = coldStore, keyManager = coldKeyManager)

        // Still fails closed before priming on cold start.
        assertNull(coldStore.cachedBackgroundCredentialAccessState(DeviceMode.ADMIN))
        assertNull(coldKeyManager.cachedBackgroundCredentialAccessState(DeviceMode.ADMIN))
        assertEquals(
            BackgroundCredentialAccessState.REPAIR_REQUIRED,
            coldApi.cachedBackgroundCredentialAccessState(DeviceMode.ADMIN),
        )

        // Prime on background I/O (as readConnectionAtOpen() does).
        envelopeCipher.aliasExistsCount.set(0)
        signingBackend.aliasExistsCount.set(0)
        assertEquals(
            BackgroundCredentialAccessState.COMPATIBLE,
            coldApi.backgroundCredentialAccessState(),
        )
        assertEquals(1, envelopeCipher.aliasExistsCount.get())
        assertEquals(1, signingBackend.aliasExistsCount.get())

        // Repeated UI guard checks must read lock-free memory with zero aliasExists() IPC.
        repeat(103) {
            assertEquals(
                BackgroundCredentialAccessState.COMPATIBLE,
                coldApi.cachedBackgroundCredentialAccessState(DeviceMode.ADMIN),
            )
        }
        assertEquals(1, envelopeCipher.aliasExistsCount.get())
        assertEquals(1, signingBackend.aliasExistsCount.get())
    }

    @Test
    fun `the remembered answer does not wait while a signature holds the key lock`() {
        val signing = CountDownLatch(1)
        val releaseSign = CountDownLatch(1)
        val signHeldTheKeyLock = AtomicBoolean(false)
        lateinit var keyLock: Any
        val phone = adminPhone(
            onSign = {
                signHeldTheKeyLock.set(Thread.holdsLock(keyLock))
                signing.countDown()
                // A read that waits for the lock is stopped here, and the test then fails instead of hanging.
                check(releaseSign.await(HANG_LIMIT_SECONDS, TimeUnit.SECONDS)) { "sign() was never released" }
            },
        )
        keyLock = phone.keyManager

        val executor = Executors.newSingleThreadExecutor()
        try {
            val signature = executor.submit { phone.keyManager.sign("canonical-request".toByteArray(), DeviceMode.ADMIN) }
            assertTrue("sign() did not start", signing.await(HANG_LIMIT_SECONDS, TimeUnit.SECONDS))
            phone.envelopeCipher.aliasExistsCount.set(0)
            phone.signingBackend.aliasExistsCount.set(0)

            // sign() goes on only after these reads, so they can't have waited for it.
            val keyState = phone.keyManager.cachedBackgroundCredentialAccessState(DeviceMode.ADMIN)
            val apiState = phone.api.cachedBackgroundCredentialAccessState(DeviceMode.ADMIN)
            releaseSign.countDown()
            signature.get(HANG_LIMIT_SECONDS, TimeUnit.SECONDS)

            assertTrue("sign() must hold the lock for this test to mean anything", signHeldTheKeyLock.get())
            assertEquals(BackgroundCredentialAccessState.COMPATIBLE, keyState)
            assertEquals(BackgroundCredentialAccessState.COMPATIBLE, apiState)
            assertEquals(0, phone.envelopeCipher.aliasExistsCount.get())
            assertEquals(0, phone.signingBackend.aliasExistsCount.get())
        } finally {
            releaseSign.countDown()
            executor.shutdownNow()
        }
    }

    @Test
    fun `key lifecycle mutations and onResume background re-probe update or invalidate cached state`() = runBlocking {
        val prefs = InMemorySharedPreferences()
        val envelopeCipher = FakeEnvelopeCipher(prefs, sdkInt = 35)
        val store = SecureSessionStore(
            preferences = prefs,
            sdkInt = 35,
            isDeviceLocked = { false },
            envelopeCipher = envelopeCipher,
        )
        val signingBackend = FakeSigningKeyBackend()
        val keyManager = DeviceKeyManager(
            preferences = prefs,
            sdkInt = 35,
            backend = signingBackend,
        )
        val api = MobileApiClient(sessionStore = store, keyManager = keyManager)

        // 1. Key generation populates keyManager cache immediately.
        keyManager.publicKeyBase64(DeviceMode.ADMIN)
        assertEquals(
            BackgroundCredentialAccessState.COMPATIBLE,
            keyManager.cachedBackgroundCredentialAccessState(DeviceMode.ADMIN),
        )
        // Other mode must not reuse ADMIN cached state.
        assertNull(keyManager.cachedBackgroundCredentialAccessState(DeviceMode.PARTICIPANT))

        // 2. SecureSessionStore.save() populates store cache immediately.
        store.save(adminSession())
        assertEquals(
            BackgroundCredentialAccessState.COMPATIBLE,
            store.cachedBackgroundCredentialAccessState(DeviceMode.ADMIN),
        )
        // Populate MobileApiClient.cachedSession via currentSession().
        api.currentSession()
        assertEquals(
            BackgroundCredentialAccessState.COMPATIBLE,
            api.cachedBackgroundCredentialAccessState(DeviceMode.ADMIN),
        )

        // 3. DeviceKeyManager.reset() invalidates cache immediately.
        keyManager.reset()
        assertNull(keyManager.cachedBackgroundCredentialAccessState(DeviceMode.ADMIN))
        assertEquals(
            BackgroundCredentialAccessState.REPAIR_REQUIRED,
            api.cachedBackgroundCredentialAccessState(DeviceMode.ADMIN),
        )

        // Re-generate and verify SecureSessionStore.clear() invalidates cache.
        keyManager.publicKeyBase64(DeviceMode.ADMIN)
        assertEquals(
            BackgroundCredentialAccessState.COMPATIBLE,
            api.cachedBackgroundCredentialAccessState(DeviceMode.ADMIN),
        )
        store.clear(deleteKey = true)
        assertNull(store.cachedBackgroundCredentialAccessState(DeviceMode.ADMIN))
        assertEquals(
            BackgroundCredentialAccessState.REPAIR_REQUIRED,
            api.cachedBackgroundCredentialAccessState(DeviceMode.ADMIN),
        )

        // 4. Re-save and verify MobileApiClient.clearLocalConnection() invalidates everything.
        store.save(adminSession())
        api.currentSession()
        assertEquals(
            BackgroundCredentialAccessState.COMPATIBLE,
            api.cachedBackgroundCredentialAccessState(DeviceMode.ADMIN),
        )
        api.clearLocalConnection()
        assertNull(store.cachedBackgroundCredentialAccessState(DeviceMode.ADMIN))
        assertNull(keyManager.cachedBackgroundCredentialAccessState(DeviceMode.ADMIN))
        assertEquals(
            BackgroundCredentialAccessState.REPAIR_REQUIRED,
            api.cachedBackgroundCredentialAccessState(DeviceMode.ADMIN),
        )

        // 5. A signature that finds no key is refused; the next live check decides about the phone.
        keyManager.publicKeyBase64(DeviceMode.ADMIN)
        store.save(adminSession())
        api.currentSession()
        assertEquals(
            BackgroundCredentialAccessState.COMPATIBLE,
            api.cachedBackgroundCredentialAccessState(DeviceMode.ADMIN),
        )
        signingBackend.aliasPresent.set(false)
        try {
            keyManager.sign("payload".toByteArray(), DeviceMode.ADMIN)
            fail("Expected sign() to reject missing alias")
        } catch (_: IllegalStateException) {
            // Expected.
        }
        // Not an answer about the phone: a failing key store says "no such key" too.
        assertEquals(
            BackgroundCredentialAccessState.COMPATIBLE,
            api.cachedBackgroundCredentialAccessState(DeviceMode.ADMIN),
        )
        assertEquals(BackgroundCredentialAccessState.REPAIR_REQUIRED, api.backgroundCredentialAccessState())
        assertNull(keyManager.cachedBackgroundCredentialAccessState(DeviceMode.ADMIN))
        assertEquals(
            BackgroundCredentialAccessState.REPAIR_REQUIRED,
            api.cachedBackgroundCredentialAccessState(DeviceMode.ADMIN),
        )

        // 6. Simulate onResume() background re-probe on Dispatchers.IO when storage alias disappears externally.
        signingBackend.aliasPresent.set(true)
        keyManager.publicKeyBase64(DeviceMode.ADMIN)
        store.save(adminSession())
        api.currentSession()
        assertEquals(
            BackgroundCredentialAccessState.COMPATIBLE,
            api.cachedBackgroundCredentialAccessState(DeviceMode.ADMIN),
        )

        // Alias disappears externally (e.g. Android settings credential reset).
        envelopeCipher.aliasPresent.set(false)
        // Cached read is still COMPATIBLE until background re-probe runs.
        assertEquals(
            BackgroundCredentialAccessState.COMPATIBLE,
            api.cachedBackgroundCredentialAccessState(DeviceMode.ADMIN),
        )
        val liveState = withContext(Dispatchers.IO) { api.backgroundCredentialAccessState() }
        assertEquals(BackgroundCredentialAccessState.REPAIR_REQUIRED, liveState)
        assertNull(store.cachedBackgroundCredentialAccessState(DeviceMode.ADMIN))
        assertEquals(
            BackgroundCredentialAccessState.REPAIR_REQUIRED,
            api.cachedBackgroundCredentialAccessState(DeviceMode.ADMIN),
        )
    }

    @Test
    fun `an answer from a failing key store is not remembered`() {
        // Android's key store fails in two ways: it throws, or it says there is no such key.
        listOf(AliasAnswer.THROWS, AliasAnswer.MISSING).forEach { failure ->
            val phone = adminPhone()

            phone.signingBackend.answer.set(failure)
            assertEquals(BackgroundCredentialAccessState.REPAIR_REQUIRED, phone.api.backgroundCredentialAccessState())
            assertNull(phone.keyManager.cachedBackgroundCredentialAccessState(DeviceMode.ADMIN))
            phone.signingBackend.answer.set(AliasAnswer.TRUE_ANSWER)
            assertEquals(BackgroundCredentialAccessState.COMPATIBLE, phone.api.backgroundCredentialAccessState())
            assertEquals(
                BackgroundCredentialAccessState.COMPATIBLE,
                phone.keyManager.cachedBackgroundCredentialAccessState(DeviceMode.ADMIN),
            )

            phone.envelopeCipher.answer.set(failure)
            assertEquals(BackgroundCredentialAccessState.REPAIR_REQUIRED, phone.api.backgroundCredentialAccessState())
            assertNull(phone.store.cachedBackgroundCredentialAccessState(DeviceMode.ADMIN))
        }
    }

    @Test
    fun `a key made with another policy is remembered as needing a new pairing`() {
        listOf(BackgroundCredentialKeyKind.REQUEST_SIGNING, BackgroundCredentialKeyKind.SESSION_ENCRYPTION).forEach { kind ->
            val phone = adminPhone()
            phone.prefs.edit().putString(kind.markerPreference, "older-policy").commit()

            assertEquals(BackgroundCredentialAccessState.REPAIR_REQUIRED, phone.api.backgroundCredentialAccessState())
            assertEquals(
                BackgroundCredentialAccessState.REPAIR_REQUIRED,
                when (kind) {
                    BackgroundCredentialKeyKind.REQUEST_SIGNING ->
                        phone.keyManager.cachedBackgroundCredentialAccessState(DeviceMode.ADMIN)
                    BackgroundCredentialKeyKind.SESSION_ENCRYPTION ->
                        phone.store.cachedBackgroundCredentialAccessState(DeviceMode.ADMIN)
                },
            )
        }
    }

    @Test
    fun `after a failed signature the next Save is sent, and nothing is hidden`() {
        listOf(AliasAnswer.THROWS, AliasAnswer.MISSING).forEach { failure ->
            val sent = mutableListOf<String>()
            val phone = adminPhone(
                transport = { request ->
                    sent += request.url.substringAfter("/clm-mobile/v1")
                    MobileHttpResponse(200, "{}")
                },
            )
            val screens = mutableListOf<String>()
            runBlocking {
                val guard = phone.guard(this, screens)
                suspend fun save() = phone.api.saveTalkOutline("outline-1", 7, "A new title", active = true)

                // The first Save passes the check, then its signature falls into the failure.
                assertFalse(guard.blocks(DeviceMode.ADMIN))
                phone.signingBackend.answer.set(failure)
                assertTrue(runCatching { save() }.exceptionOrNull() is IllegalStateException)
                assertEquals(emptyList<String>(), sent)

                // Hiding the screens would close the dialog and drop what was typed in it.
                phone.signingBackend.answer.set(AliasAnswer.TRUE_ANSWER)
                assertFalse(guard.blocks(DeviceMode.ADMIN) { screens += "started again" })
                assertFalse(guard.hidesScreens)
                save()
                assertEquals(1, sent.size)
            }
            assertEquals(emptyList<String>(), screens)
        }
    }

    @Test
    fun `a signature refused because of the key itself still leads to the block`() {
        // A key with another policy is known at once: the next tap blocks.
        val wrongPolicy = adminPhone()
        wrongPolicy.prefs.edit().putString(BackgroundCredentialKeyKind.REQUEST_SIGNING.markerPreference, "older-policy").commit()
        // A key that has gone looks like a short failure, so the check on the next return to the app says so.
        val noKey = adminPhone().apply { signingBackend.deleteKey() }

        listOf(wrongPolicy, noKey).forEach { phone ->
            assertThrows(IllegalStateException::class.java) {
                phone.keyManager.sign("payload".toByteArray(), DeviceMode.ADMIN)
            }
            assertEquals(0, phone.signingBackend.signCount.get())
            if (phone === noKey) phone.api.backgroundCredentialAccessState()
            val screens = mutableListOf<String>()
            runBlocking { assertTrue(phone.guard(this, screens).blocks(DeviceMode.ADMIN) { screens += "loaded" }) }
            assertEquals(listOf(ADMIN_CREDENTIAL_REPAIR_MESSAGE), screens)
        }
    }

    @Test
    fun `a moment's key store failure as the app is opened again does not lock an administrator out`() {
        listOf(AliasAnswer.THROWS, AliasAnswer.MISSING).forEach { failure ->
            val phone = adminPhone()
            val screens = mutableListOf<String>()
            runBlocking {
                val guard = phone.guard(this, screens)

                // The check on the return to the app falls into the failure...
                phone.signingBackend.answer.set(failure)
                assertEquals(
                    BackgroundCredentialAccessState.REPAIR_REQUIRED,
                    withContext(Dispatchers.IO) { phone.api.backgroundCredentialAccessState() },
                )
                // ... which has passed by the time the app acts on it.
                phone.signingBackend.answer.set(AliasAnswer.TRUE_ANSWER)
                assertTrue(guard.blocks(DeviceMode.ADMIN) { screens += "loaded" })
            }
            assertEquals(listOf("loaded"), screens)

            // A failure that lasts empties the screens, and the first tap after it recovers.
            screens.clear()
            runBlocking {
                val guard = phone.guard(this, screens)
                phone.envelopeCipher.answer.set(failure)
                withContext(Dispatchers.IO) { phone.api.backgroundCredentialAccessState() }
                assertTrue(guard.blocksOnceAsked(DeviceMode.ADMIN))
                assertEquals(listOf(ADMIN_CREDENTIAL_REPAIR_MESSAGE), screens)
                phone.envelopeCipher.answer.set(AliasAnswer.TRUE_ANSWER)
                assertFalse(guard.blocksOnceAsked(DeviceMode.ADMIN))
            }
        }
    }

    @Test
    fun `a key that really can't be used still blocks an administrator, each time`() {
        val wrongPolicy = adminPhone().apply {
            prefs.edit().putString(BackgroundCredentialKeyKind.REQUEST_SIGNING.markerPreference, "older-policy").commit()
        }
        val noKey = adminPhone().apply { signingBackend.deleteKey() }
        listOf(wrongPolicy, noKey).forEach { phone ->
            val screens = mutableListOf<String>()
            phone.api.backgroundCredentialAccessState()
            repeat(2) {
                runBlocking { assertTrue(phone.guard(this, screens).blocks(DeviceMode.ADMIN) { screens += "loaded" }) }
            }
            assertEquals(List(2) { ADMIN_CREDENTIAL_REPAIR_MESSAGE }, screens)
        }
    }

    /** The app's guard over this phone's keys, as AppViewModel sets it up; [screens] is told what it does. */
    private fun AdminPhone.guard(scope: CoroutineScope, screens: MutableList<String>) = AdminAccessGuard(
        scope = scope,
        message = { mode ->
            ADMIN_CREDENTIAL_REPAIR_MESSAGE.takeIf {
                mode == DeviceMode.ADMIN &&
                    api.cachedBackgroundCredentialAccessState(mode) != BackgroundCredentialAccessState.COMPATIBLE
            }
        },
        ask = api::backgroundCredentialAccessState,
        connection = { "dev-admin-1" },
        clear = { screens += it },
        onGoodAfterAll = {},
    )

    /** A paired Android 15 administrator phone whose keys were found good. */
    private class AdminPhone(
        val prefs: SharedPreferences,
        val envelopeCipher: FakeEnvelopeCipher,
        val signingBackend: FakeSigningKeyBackend,
        val store: SecureSessionStore,
        val keyManager: DeviceKeyManager,
        val api: MobileApiClient,
    )

    private fun adminPhone(
        transport: MobileTransport? = null,
        onSign: (() -> Unit)? = null,
    ): AdminPhone {
        val prefs = InMemorySharedPreferences()
        val envelopeCipher = FakeEnvelopeCipher(prefs, sdkInt = 35)
        val signingBackend = FakeSigningKeyBackend(onSign)
        val store = SecureSessionStore(
            preferences = prefs,
            sdkInt = 35,
            isDeviceLocked = { false },
            envelopeCipher = envelopeCipher,
        )
        val keyManager = DeviceKeyManager(preferences = prefs, sdkInt = 35, backend = signingBackend)
        val api = MobileApiClient(
            sessionStore = store,
            keyManager = keyManager,
            transport = transport,
            // Before the session's access token ends, so no request renews it first.
            nowMillis = { 0L },
        )
        keyManager.publicKeyBase64(DeviceMode.ADMIN)
        store.save(adminSession())
        assertEquals(BackgroundCredentialAccessState.COMPATIBLE, api.backgroundCredentialAccessState())
        return AdminPhone(prefs, envelopeCipher, signingBackend, store, keyManager, api)
    }

    /** What the key store says when it is asked for a key: the truth, or one of its failures. */
    private enum class AliasAnswer { TRUE_ANSWER, MISSING, THROWS }

    private fun adminSession(): MobileSession = MobileSession(
        server = "https://example.org/wp-json/clm-mobile/v1",
        deviceId = "dev-admin-1",
        mode = DeviceMode.ADMIN,
        scopes = listOf("schedule:read", "schedule:swap"),
        accessToken = "AAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAA",
        accessExpiresAt = "2026-12-31 23:59:59",
        refreshToken = "BBBBBBBBBBBBBBBBBBBBBBBBBBBBBBBBBBBBBBBBBBB",
        refreshExpiresAt = "9999-12-31 23:59:59",
    )

    private class FakeSigningKeyBackend(
        private val onSign: (() -> Unit)? = null,
    ) : SigningKeyBackend {
        val aliasPresent = AtomicBoolean(false)
        val answer = AtomicReference(AliasAnswer.TRUE_ANSWER)
        val aliasExistsCount = AtomicInteger(0)
        val signCount = AtomicInteger(0)

        override fun aliasExists(): Boolean {
            aliasExistsCount.incrementAndGet()
            return when (answer.get()) {
                AliasAnswer.THROWS -> throw java.security.KeyStoreException("The key store did not answer")
                AliasAnswer.MISSING -> false
                else -> aliasPresent.get()
            }
        }

        override fun publicKeyEncoded(): ByteArray? =
            if (aliasPresent.get()) byteArrayOf(1, 2, 3, 4) else null

        override fun sign(bytes: ByteArray): ByteArray {
            signCount.incrementAndGet()
            onSign?.invoke()
            check(aliasPresent.get()) { "The device signing key is unavailable" }
            return ByteArray(64) { 7 }
        }

        override fun generateKeyPair(mode: DeviceMode, strongBox: Boolean) {
            aliasPresent.set(true)
        }

        override fun deleteKey() {
            aliasPresent.set(false)
        }
    }

    private class FakeEnvelopeCipher(
        private val preferences: SharedPreferences,
        private val sdkInt: Int,
    ) : SessionEnvelopeCipher {
        val aliasPresent = AtomicBoolean(false)
        val answer = AtomicReference(AliasAnswer.TRUE_ANSWER)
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
            return "enc:${session.deviceId}:${session.mode.name}"
        }

        override fun decrypt(encoded: String): MobileSession {
            if (!aliasPresent.get()) throw SessionStorageKeyMissingException()
            return stored.get() ?: error("Missing session")
        }

        override fun aliasExists(): Boolean {
            aliasExistsCount.incrementAndGet()
            return when (answer.get()) {
                AliasAnswer.THROWS -> throw java.security.KeyStoreException("The key store did not answer")
                AliasAnswer.MISSING -> false
                else -> aliasPresent.get()
            }
        }

        override fun deleteKey() {
            aliasPresent.set(false)
            stored.set(null)
        }
    }

    private class InMemorySharedPreferences : SharedPreferences {
        private val values = ConcurrentHashMap<String, Any>()

        override fun getAll(): MutableMap<String, *> = HashMap(values)

        override fun getString(key: String?, defValue: String?): String? =
            values[key] as? String ?: defValue

        @Suppress("UNCHECKED_CAST")
        override fun getStringSet(key: String?, defValues: MutableSet<String>?): MutableSet<String>? =
            (values[key] as? Set<String>)?.toMutableSet() ?: defValues

        override fun getInt(key: String?, defValue: Int): Int =
            values[key] as? Int ?: defValue

        override fun getLong(key: String?, defValue: Long): Long =
            values[key] as? Long ?: defValue

        override fun getFloat(key: String?, defValue: Float): Float =
            values[key] as? Float ?: defValue

        override fun getBoolean(key: String?, defValue: Boolean): Boolean =
            values[key] as? Boolean ?: defValue

        override fun contains(key: String?): Boolean = values.containsKey(key)

        override fun edit(): SharedPreferences.Editor = EditorImpl()

        override fun registerOnSharedPreferenceChangeListener(
            listener: SharedPreferences.OnSharedPreferenceChangeListener?,
        ) = Unit

        override fun unregisterOnSharedPreferenceChangeListener(
            listener: SharedPreferences.OnSharedPreferenceChangeListener?,
        ) = Unit

        private inner class EditorImpl : SharedPreferences.Editor {
            private val updates = LinkedHashMap<String, Any?>()
            private var clearAll = false

            override fun putString(key: String?, value: String?): SharedPreferences.Editor = apply {
                if (key != null) updates[key] = value
            }

            override fun putStringSet(key: String?, values: MutableSet<String>?): SharedPreferences.Editor = apply {
                if (key != null) updates[key] = values?.toSet()
            }

            override fun putInt(key: String?, value: Int): SharedPreferences.Editor = apply {
                if (key != null) updates[key] = value
            }

            override fun putLong(key: String?, value: Long): SharedPreferences.Editor = apply {
                if (key != null) updates[key] = value
            }

            override fun putFloat(key: String?, value: Float): SharedPreferences.Editor = apply {
                if (key != null) updates[key] = value
            }

            override fun putBoolean(key: String?, value: Boolean): SharedPreferences.Editor = apply {
                if (key != null) updates[key] = value
            }

            override fun remove(key: String?): SharedPreferences.Editor = apply {
                if (key != null) updates[key] = null
            }

            override fun clear(): SharedPreferences.Editor = apply {
                clearAll = true
            }

            override fun commit(): Boolean {
                if (clearAll) values.clear()
                updates.forEach { (k, v) ->
                    if (v == null) values.remove(k) else values[k] = v
                }
                return true
            }

            override fun apply() {
                commit()
            }
        }
    }

    private companion object {
        /** Only ends a test that hangs; no test passes or fails by how long something takes. */
        const val HANG_LIMIT_SECONDS = 30L
    }
}

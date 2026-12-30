package za.org.congregationassistant.data

import java.io.IOException
import java.util.concurrent.CountDownLatch
import java.util.concurrent.TimeUnit
import java.util.concurrent.atomic.AtomicInteger
import kotlin.coroutines.CoroutineContext
import kotlinx.coroutines.CompletableDeferred
import kotlinx.coroutines.CancellationException
import kotlinx.coroutines.CoroutineDispatcher
import kotlinx.coroutines.CoroutineStart
import kotlinx.coroutines.Dispatchers
import kotlinx.coroutines.Job
import kotlinx.coroutines.Runnable
import kotlinx.coroutines.async
import kotlinx.coroutines.awaitAll
import kotlinx.coroutines.coroutineScope
import kotlinx.coroutines.launch
import kotlinx.coroutines.runBlocking
import kotlinx.coroutines.withContext
import org.junit.Assert.assertEquals
import org.junit.Assert.assertNotEquals
import org.junit.Assert.assertNull
import org.junit.Assert.assertSame
import org.junit.Assert.assertTrue
import org.junit.Test

class MobileApiClientLifecycleTest {
    @Test
    fun `cold locked session remains distinct from an unpaired phone`() {
        val original = session()
        val store = FakeSessionStore(
            session = original,
            loadFailure = CredentialDeviceLockedException(),
        )
        val client = client(store, RecordingSigningKey()) {
            error("A locked session must not use the network")
        }

        assertNull(client.currentSession())
        assertTrue(client.isCredentialDeviceLocked())

        store.loadFailure = null
        assertSame(original, client.currentSession())
        assertTrue(!client.isCredentialDeviceLocked())
    }

    @Test
    fun `admin refresh burst decrypts at most once cold and zero times warm without serializing workers`() = runBlocking {
        val prefs = SecureSessionStoreCacheTest.InMemorySharedPreferences()
        val seedCipher = SecureSessionStoreCacheTest.CountingSessionEnvelopeCipher()
        val adminSession = session()
        SecureSessionStore(
            preferences = prefs,
            sdkInt = 35,
            isDeviceLocked = { false },
            envelopeCipher = seedCipher,
        ).save(adminSession)

        // A slow decrypt keeps the cold burst overlapping, so the single
        // decrypt below is proven under contention.
        val simulatedKeystoreDelayMs = 20L
        val readCipher = SecureSessionStoreCacheTest.CountingSessionEnvelopeCipher(
            initialStore = seedCipher.snapshot(),
            onDecrypt = { Thread.sleep(simulatedKeystoreDelayMs) },
        )
        val cachedStore = SecureSessionStore(
            preferences = prefs,
            sdkInt = 35,
            isDeviceLocked = { false },
            envelopeCipher = readCipher,
        )
        val requestCount = AtomicInteger()
        val cachedClient = client(cachedStore, RecordingSigningKey()) {
            requestCount.incrementAndGet()
            MobileHttpResponse(200, """{"weeks":[]}""")
        }

        // Cold admin refresh: 10 currentSession() calls + 13 concurrent authenticatedOnWorker() requests.
        repeat(10) {
            assertEquals(adminSession, cachedClient.currentSession())
        }
        coroutineScope {
            List(13) {
                async {
                    cachedClient.scheduleRaw("2026-07-01", "2026-07-31")
                }
            }.awaitAll()
        }
        val coldDecrypts = readCipher.decryptCount.get()
        assertEquals(1, coldDecrypts)
        assertEquals(13, requestCount.get())

        // Subsequent warm admin refresh: 10 currentSession() calls + 13 concurrent requests => 0 decrypts.
        repeat(10) {
            assertEquals(adminSession, cachedClient.currentSession())
        }
        coroutineScope {
            List(13) {
                async {
                    cachedClient.scheduleRaw("2026-07-01", "2026-07-31")
                }
            }.awaitAll()
        }
        val warmDecrypts = readCipher.decryptCount.get() - coldDecrypts
        assertEquals(0, warmDecrypts)
        assertEquals(26, requestCount.get())
    }

    @Test
    fun `a signing key that reports the phone locked drops the cached session so the next read reports the lock`() = runBlocking {
        val prefs = SecureSessionStoreCacheTest.InMemorySharedPreferences()
        val keystoreLocked = java.util.concurrent.atomic.AtomicBoolean(false)
        val cipher = SecureSessionStoreCacheTest.CountingSessionEnvelopeCipher(
            onDecrypt = {
                if (keystoreLocked.get()) throw CredentialDeviceLockedException()
            },
        )
        // Keyguard still reports unlocked: only the Keystore has locked.
        val store = SecureSessionStore(
            preferences = prefs,
            sdkInt = 35,
            isDeviceLocked = { false },
            envelopeCipher = cipher,
        )
        val adminSession = session()
        store.save(adminSession)
        val signingKey = object : MobileSigningKey by RecordingSigningKey() {
            override fun sign(bytes: ByteArray, mode: DeviceMode): ByteArray {
                if (keystoreLocked.get()) throw CredentialDeviceLockedException()
                return ByteArray(64)
            }
        }
        val requestCount = AtomicInteger()
        val client = client(store, signingKey) {
            requestCount.incrementAndGet()
            MobileHttpResponse(200, """{"weeks":[]}""")
        }
        assertEquals(adminSession, client.currentSession())
        assertEquals(0, cipher.decryptCount.get())

        keystoreLocked.set(true)
        try {
            client.scheduleRaw("2026-07-01", "2026-07-31")
            throw AssertionError("Expected CredentialDeviceLockedException")
        } catch (_: CredentialDeviceLockedException) {
            // Expected: the request was never sent.
        }
        assertEquals(0, requestCount.get())

        // The cached copy is gone, so this read reaches the locked Keystore.
        assertEquals(adminSession, client.currentSession())
        assertTrue(client.isCredentialDeviceLocked())
        assertEquals(1, cipher.decryptCount.get())

        keystoreLocked.set(false)
        assertEquals(adminSession, client.currentSession())
        assertTrue(!client.isCredentialDeviceLocked())
        client.scheduleRaw("2026-07-01", "2026-07-31")
        assertEquals(1, requestCount.get())
    }

    @Test
    fun `concurrent authenticatedOnWorker calls enter loadWithOwnership in parallel without holding localCredentialStateLock`() = runBlocking {
        val workers = 13
        val allEntered = CountDownLatch(workers)
        val inner = FakeSessionStore(session())
        val barrierStore = object : MobileSessionStore by inner {
            override fun loadWithOwnership(): MobileSessionOwnership? {
                allEntered.countDown()
                // If localCredentialStateLock were held across loadWithOwnership(),
                // the second worker could never enter and this barrier would time out.
                assertTrue(
                    "Workers serialized instead of entering loadWithOwnership() in parallel",
                    allEntered.await(5, TimeUnit.SECONDS),
                )
                return inner.loadWithOwnership()
            }
        }
        val client = client(barrierStore, RecordingSigningKey()) {
            MobileHttpResponse(200, """{"weeks":[]}""")
        }

        val responses = coroutineScope {
            List(workers) {
                async {
                    client.scheduleRaw("2026-07-01", "2026-07-31")
                }
            }.awaitAll()
        }

        assertEquals(workers, responses.size)
    }

    @Test
    fun `profile loads session on Dispatchers IO instead of caller thread`() = runBlocking {
        val callerThread = Thread.currentThread()
        val loadThreads = mutableListOf<Thread>()
        val inner = FakeSessionStore(session())
        val recordingStore = object : MobileSessionStore by inner {
            override fun load(): MobileSession? {
                synchronized(loadThreads) {
                    loadThreads += Thread.currentThread()
                }
                return inner.load()
            }
        }
        val client = client(recordingStore, RecordingSigningKey()) {
            MobileHttpResponse(
                200,
                """
                {
                  "deviceId":"device-1",
                  "mode":"admin",
                  "scopes":["schedule:read","schedule:swap"],
                  "participant":{"participantId":"participant-1","displayName":"Alex Example"},
                  "accessExpiresAt":"2099-01-01 00:15:00",
                  "refreshExpiresAt":"2099-01-31 00:00:00"
                }
                """.trimIndent(),
            )
        }

        val profile = client.profile()

        assertEquals("device-1", profile.deviceId)
        assertTrue("Expected profile() to call sessionStore.load() at least twice", loadThreads.size >= 2)
        loadThreads.forEach { thread ->
            assertNotEquals(
                "profile() must not run sessionStore.load() on the caller thread",
                callerThread,
                thread,
            )
        }
    }

    @Test
    fun `background access requires both credential key policies to be compatible`() {
        val incompatibleStore = client(
            FakeSessionStore(
                session = session(),
                backgroundAccessState = BackgroundCredentialAccessState.REPAIR_REQUIRED,
            ),
            RecordingSigningKey(),
        ) { error("Credential policy inspection must not use the network") }
        val incompatibleSigningKey = client(
            FakeSessionStore(session()),
            RecordingSigningKey(
                backgroundAccessState = BackgroundCredentialAccessState.REPAIR_REQUIRED,
            ),
        ) { error("Credential policy inspection must not use the network") }
        val compatible = client(
            FakeSessionStore(session()),
            RecordingSigningKey(),
        ) { error("Credential policy inspection must not use the network") }

        assertEquals(
            BackgroundCredentialAccessState.REPAIR_REQUIRED,
            incompatibleStore.backgroundCredentialAccessState(),
        )
        assertEquals(
            BackgroundCredentialAccessState.REPAIR_REQUIRED,
            incompatibleSigningKey.backgroundCredentialAccessState(),
        )
        assertEquals(
            BackgroundCredentialAccessState.COMPATIBLE,
            compatible.backgroundCredentialAccessState(),
        )
    }

    @Test
    fun `a second concurrent pairing is rejected without resetting the shared signing key`() = runBlocking {
        val store = FakeSessionStore(null)
        val signingKey = RecordingSigningKey()
        val requestStarted = CompletableDeferred<Unit>()
        val releaseResponse = CompletableDeferred<Unit>()
        val requestCount = AtomicInteger()
        val client = client(store, signingKey) { request ->
            requestCount.incrementAndGet()
            assertTrue(request.url.endsWith("/pair"))
            requestStarted.complete(Unit)
            releaseResponse.await()
            MobileHttpResponse(201, credentials())
        }

        val firstPairing = async {
            client.pair(pairingDetails(), "Administrator phone", "0.2.0")
        }
        requestStarted.await()
        val duplicateFailure = apiFailure {
            client.pair(pairingDetails(), "Administrator phone", "0.2.0")
        }
        releaseResponse.complete(Unit)
        val paired = firstPairing.await()

        assertEquals("local_pairing_in_progress", duplicateFailure.code)
        assertTrue(duplicateFailure.userMessage.contains("already connecting"))
        assertEquals(1, requestCount.get())
        assertEquals(0, signingKey.resetCount)
        assertSame(paired, store.session)
    }

    @Test
    fun `pairing binds mode and version before accepting the credential response`() = runBlocking {
        val store = FakeSessionStore(null)
        val signingKey = RecordingSigningKey()
        var requestBody = ""
        val client = client(store, signingKey) { request ->
            requestBody = request.body.toString(Charsets.UTF_8)
            MobileHttpResponse(201, credentials())
        }

        val failure = apiFailure {
            client.pair(
                pairingDetails(DeviceMode.PARTICIPANT),
                "Participant phone",
                "0.3.2",
            )
        }

        assertEquals("local_pairing_response_invalid", failure.code)
        assertTrue(failure.cause?.message.orEmpty().contains("changed the device mode"))
        assertTrue(failure.userMessage.contains("check or revoke this phone"))
        assertTrue(failure.userMessage.contains("before creating a new pairing code"))
        val body = org.json.JSONObject(requestBody)
        assertEquals(
            setOf(
                "pairingCode",
                "pairingVersion",
                "mode",
                "publicKey",
                "deviceName",
                "platform",
                "appVersion",
            ),
            body.keys().asSequence().toSet(),
        )
        assertEquals("a".repeat(43), body.getString("pairingCode"))
        assertEquals(2, body.getInt("pairingVersion"))
        assertEquals("participant", body.getString("mode"))
        assertEquals("public-key", body.getString("publicKey"))
        assertEquals("Participant phone", body.getString("deviceName"))
        assertEquals("android", body.getString("platform"))
        assertEquals("0.3.2", body.getString("appVersion"))
        assertNull(store.session)
        assertEquals(1, signingKey.resetCount)
    }

    @Test
    fun `malformed successful pairing response resets its key and warns about the server device`() = runBlocking {
        val store = FakeSessionStore(null)
        val signingKey = RecordingSigningKey()
        var requests = 0
        val client = client(store, signingKey) {
            requests += 1
            MobileHttpResponse(201, """{"deviceId":""}""")
        }

        val failure = apiFailure {
            client.pair(
                pairingDetails(DeviceMode.ADMIN),
                "Administrator phone",
                "0.3.0",
            )
        }

        assertEquals("local_pairing_response_invalid", failure.code)
        assertTrue(failure.cause is IllegalArgumentException)
        assertTrue(failure.userMessage.contains("server accepted this pairing", ignoreCase = true))
        assertTrue(failure.userMessage.contains("check or revoke this phone"))
        assertTrue(failure.userMessage.contains("before creating a new pairing code"))
        assertNull(store.session)
        assertEquals(1, signingKey.resetCount)
        assertEquals(1, requests)
        assertTrue(store.pairingInProgress)
    }

    @Test
    fun `lost pairing response resets its provisional key and warns about an uncertain server device`() = runBlocking {
        val store = FakeSessionStore(null)
        val signingKey = RecordingSigningKey()
        val expected = IOException("pairing response was lost after dispatch")
        var requests = 0
        val client = client(store, signingKey) {
            requests += 1
            assertTrue(store.pairingInProgress)
            throw expected
        }

        val failure = apiFailure {
            client.pair(pairingDetails(), "Administrator phone", "0.3.0")
        }

        assertEquals("local_pairing_outcome_uncertain", failure.code)
        assertSame(expected, failure.cause)
        assertTrue(failure.userMessage.contains("WordPress may have accepted this pairing"))
        assertTrue(failure.userMessage.contains("check or revoke this phone"))
        assertTrue(failure.userMessage.contains("before creating a new pairing code"))
        assertNull(store.session)
        assertEquals(1, signingKey.resetCount)
        assertEquals(1, requests)
        assertTrue(store.pairingInProgress)
    }

    @Test
    fun `worker-thread pairing recovery warning is visible to the UI thread`() = runBlocking {
        val store = FakeSessionStore(null)
        val client = client(store, RecordingSigningKey()) {
            throw IOException("worker lost the pairing response")
        }

        withContext(Dispatchers.Default) {
            apiFailure {
                client.pair(pairingDetails(), "Administrator phone", "0.3.1")
            }
        }

        assertEquals("local_pairing_interrupted", client.startupRecoveryError?.code)
        assertEquals(MobileRecoveryReason.PAIRING, store.recoveryRequired)
    }

    @Test
    fun `redirect and server-error pairing responses are uncertain and never retried`() = runBlocking {
        listOf(302, 503).forEach { status ->
            val store = FakeSessionStore(null)
            val signingKey = RecordingSigningKey()
            var requests = 0
            val client = client(store, signingKey) {
                requests += 1
                MobileHttpResponse(
                    status,
                    """{"code":"clm_proxy_error","message":"No authoritative pairing result."}""",
                )
            }

            val failure = apiFailure {
                client.pair(pairingDetails(), "Administrator phone", "0.3.0")
            }

            assertEquals("local_pairing_outcome_uncertain", failure.code)
            assertEquals(status, failure.status)
            assertEquals("clm_proxy_error", (failure.cause as? ApiException)?.code)
            assertTrue(failure.userMessage.contains("check or revoke this phone"))
            assertNull(store.session)
            assertEquals(1, signingKey.resetCount)
            assertEquals(1, requests)
            assertTrue(store.pairingInProgress)
        }
    }

    @Test
    fun `pairing requires the exact created status before storing credentials`() = runBlocking {
        listOf(200, 202, 299).forEach { status ->
            val store = FakeSessionStore(null)
            val signingKey = RecordingSigningKey()
            val client = client(store, signingKey) {
                MobileHttpResponse(status, credentials())
            }

            val failure = apiFailure {
                client.pair(pairingDetails(), "Administrator phone", "0.3.1")
            }

            assertEquals("HTTP $status", "local_pairing_outcome_uncertain", failure.code)
            assertEquals("HTTP $status", status, failure.status)
            assertEquals(
                "HTTP $status",
                "local_unexpected_success_status",
                (failure.cause as? ApiException)?.code,
            )
            assertNull("HTTP $status", store.session)
            assertEquals("HTTP $status", MobileRecoveryReason.PAIRING, store.recoveryRequired)
            assertTrue("HTTP $status", store.pairingInProgress)
            assertEquals("HTTP $status", 1, signingKey.resetCount)
        }
    }

    @Test
    fun `unknown or malformed pairing client errors remain outcome-uncertain`() = runBlocking {
        listOf(
            MobileHttpResponse(
                418,
                """{"code":"proxy_denied","message":"A proxy replaced the response."}""",
            ),
            MobileHttpResponse(403, "<html>Forbidden</html>"),
        ).forEach { response ->
            val store = FakeSessionStore(null)
            val signingKey = RecordingSigningKey()
            val client = client(store, signingKey) { response }

            val failure = apiFailure {
                client.pair(pairingDetails(), "Administrator phone", "0.3.1")
            }

            assertEquals("local_pairing_outcome_uncertain", failure.code)
            assertEquals(response.status, failure.status)
            assertNull(store.session)
            assertEquals(MobileRecoveryReason.PAIRING, store.recoveryRequired)
            assertTrue(store.pairingInProgress)
            assertEquals(1, signingKey.resetCount)
        }
    }

    @Test
    fun `runtime failure after pairing dispatch is outcome-uncertain`() = runBlocking {
        val store = FakeSessionStore(null)
        val signingKey = RecordingSigningKey()
        val expected = IllegalStateException("transport callback failed after dispatch")
        val client = client(store, signingKey) { throw expected }

        val failure = apiFailure {
            client.pair(pairingDetails(), "Administrator phone", "0.3.1")
        }

        assertEquals("local_pairing_outcome_uncertain", failure.code)
        assertSame(expected, failure.cause)
        assertEquals(MobileRecoveryReason.PAIRING, store.recoveryRequired)
        assertTrue(store.pairingInProgress)
        assertEquals(1, signingKey.resetCount)
    }

    @Test
    fun `definitive pairing client errors keep their server guidance without retrying`() = runBlocking {
        val store = FakeSessionStore(null)
        val signingKey = RecordingSigningKey()
        var requests = 0
        val client = client(store, signingKey) {
            requests += 1
            MobileHttpResponse(
                401,
                """{"code":"clm_invalid_pairing","message":"The pairing code expired."}""",
            )
        }

        val failure = apiFailure {
            client.pair(pairingDetails(), "Administrator phone", "0.3.0")
        }

        assertEquals(401, failure.status)
        assertEquals("clm_invalid_pairing", failure.code)
        assertTrue(failure.userMessage.contains("invalid or has expired"))
        assertNull(store.session)
        assertEquals(0, signingKey.resetCount)
        assertEquals(1, requests)
        assertTrue(!store.pairingInProgress)
        assertEquals(listOf("begin", "cancel"), store.pairingJournalEvents)
    }

    @Test
    fun `only a definitive already-paired conflict gets one same-call key retry`() = runBlocking {
        val store = FakeSessionStore(null)
        val signingKey = RecordingSigningKey()
        var requests = 0
        val client = client(store, signingKey) {
            requests += 1
            if (requests == 1) {
                MobileHttpResponse(
                    409,
                    """{"code":"clm_device_already_paired","message":"The key is already paired."}""",
                )
            } else {
                MobileHttpResponse(201, credentials())
            }
        }

        val paired = client.pair(
            pairingDetails(),
            "Administrator phone",
            "0.3.0",
        )

        assertSame(paired, store.session)
        assertEquals(1, signingKey.resetCount)
        assertEquals(2, requests)
        assertTrue(!store.pairingInProgress)
        assertEquals(
            listOf("begin", "cancel", "begin", "save"),
            store.pairingJournalEvents,
        )
    }

    @Test
    fun `an accepted pairing answer is kept when the caller is cancelled while it is decoded`() = runBlocking {
        val store = FakeSessionStore(null)
        val signingKey = RecordingSigningKey()
        var pairing: Job? = null
        var decodeDispatches = 0
        // Cancels the caller at the moment the accepted answer is handed to
        // the decode dispatcher: WordPress has already used up the code.
        val cancellingDecodeDispatcher = object : CoroutineDispatcher() {
            override fun dispatch(context: CoroutineContext, block: Runnable) {
                decodeDispatches += 1
                pairing?.cancel()
                block.run()
            }
        }
        val client = MobileApiClient(
            sessionStore = store,
            keyManager = signingKey,
            transport = { MobileHttpResponse(201, credentials()) },
            decodeDispatcher = cancellingDecodeDispatcher,
        )
        var paired: MobileSession? = null
        var failure: Throwable? = null

        val job = launch(start = CoroutineStart.LAZY) {
            try {
                paired = client.pair(pairingDetails(), "Administrator phone", "0.75.1")
            } catch (error: Throwable) {
                failure = error
                throw error
            }
        }
        pairing = job
        job.join()

        assertEquals(1, decodeDispatches)
        assertTrue(job.isCancelled)
        assertNull(failure)
        assertSame(paired, store.session)
        assertEquals("device-1", store.session?.deviceId)
        assertSame(paired, client.currentSession())
        assertNull(store.recoveryRequired)
        assertNull(client.startupRecoveryError)
        assertEquals(0, signingKey.resetCount)
        assertTrue(!store.pairingInProgress)
        assertEquals(listOf("begin", "save"), store.pairingJournalEvents)
    }

    @Test
    fun `pairing is never dispatched unless its durable journal was written`() = runBlocking {
        val store = FakeSessionStore(
            session = null,
            failPairingMark = true,
        )
        val signingKey = RecordingSigningKey()
        var requests = 0
        val client = client(store, signingKey) {
            requests += 1
            error("An unjournaled pairing must not reach the network")
        }

        val failure = apiFailure {
            client.pair(pairingDetails(), "Administrator phone", "0.3.0")
        }

        assertEquals("local_pairing_storage_failed", failure.code)
        assertTrue(failure.cause?.message.orEmpty().contains("journal write failed"))
        assertEquals(0, requests)
        assertEquals(1, signingKey.resetCount)
        assertTrue(!store.pairingInProgress)
    }

    @Test
    fun `pairing cancellation is rethrown while durable recovery guidance is preserved`() = runBlocking {
        val store = FakeSessionStore(null)
        val signingKey = RecordingSigningKey()
        val expected = CancellationException("pairing caller stopped waiting")
        var requests = 0
        val client = client(store, signingKey) {
            requests += 1
            assertTrue(store.pairingInProgress)
            throw expected
        }

        val observed = try {
            client.pair(pairingDetails(), "Administrator phone", "0.3.0")
            throw AssertionError("Expected CancellationException")
        } catch (error: CancellationException) {
            error
        }

        assertSame(expected, observed)
        assertTrue(store.pairingInProgress)
        assertEquals(1, signingKey.resetCount)
        assertEquals(1, requests)

        val recovery = apiFailure {
            client.pair(pairingDetails(), "Administrator phone", "0.3.0")
        }
        assertEquals("local_pairing_interrupted", recovery.code)
        assertTrue(recovery.userMessage.contains("may have reached WordPress"))
        assertTrue(recovery.userMessage.contains("check or revoke this phone"))
        assertTrue(!store.pairingInProgress)
        assertEquals(2, signingKey.resetCount)
        assertEquals(1, requests)
    }

    @Test
    fun `background pairing recovery remains visible to a second cold-start client`() {
        val store = FakeSessionStore(
            session = null,
            pairingInProgress = true,
        )
        val backgroundKey = RecordingSigningKey()
        val backgroundClient = client(store, backgroundKey) {
            error("Interrupted pairing credentials must never reach the network")
        }

        assertNull(backgroundClient.currentSession())
        assertEquals("local_pairing_interrupted", backgroundClient.startupRecoveryError?.code)
        assertTrue(
            backgroundClient.startupRecoveryError?.userMessage?.contains(
                "check or revoke this phone",
            ) == true,
        )
        assertTrue(!store.pairingInProgress)
        assertEquals(MobileRecoveryReason.PAIRING, store.recoveryRequired)
        assertEquals(1, backgroundKey.resetCount)

        val uiKey = RecordingSigningKey()
        val uiClient = client(store, uiKey) {
            error("A recovery tombstone must never use the network")
        }

        assertNull(uiClient.currentSession())
        assertEquals("local_pairing_interrupted", uiClient.startupRecoveryError?.code)
        assertTrue(
            uiClient.startupRecoveryError?.userMessage?.contains(
                "check or revoke this phone",
            ) == true,
        )
        assertEquals(MobileRecoveryReason.PAIRING, store.recoveryRequired)
        assertEquals(listOf(true, true), store.clearDeleteKey)
        assertEquals(1, uiKey.resetCount)
    }

    @Test
    fun `failed pairing tombstone write preserves the original journal across cold starts`() {
        val store = FakeSessionStore(
            session = null,
            failRecoveryMark = true,
            pairingInProgress = true,
        )
        val firstKey = RecordingSigningKey()
        val firstClient = client(store, firstKey) {
            error("Failed recovery persistence must never use the network")
        }

        assertEquals("local_startup_erasure_failed", firstClient.startupRecoveryError?.code)
        assertNull(firstClient.currentSession())
        assertTrue(store.pairingInProgress)
        assertNull(store.recoveryRequired)
        assertTrue(store.clearDeleteKey.isEmpty())
        assertEquals(0, firstKey.resetCount)

        val secondKey = RecordingSigningKey()
        val secondClient = client(store, secondKey) {
            error("The second cold client must see the original pairing journal")
        }

        assertEquals("local_startup_erasure_failed", secondClient.startupRecoveryError?.code)
        assertTrue(store.pairingInProgress)
        assertNull(store.recoveryRequired)
        assertTrue(store.clearDeleteKey.isEmpty())
        assertEquals(0, secondKey.resetCount)
    }

    @Test
    fun `failed pairing cleanup blocks reuse and remains visible on the next cold start`() = runBlocking {
        val store = FakeSessionStore(
            session = null,
            failClear = true,
        )
        val firstKey = RecordingSigningKey(failReset = true)
        var requests = 0
        val client = client(store, firstKey) {
            requests += 1
            throw IOException("pairing response was lost")
        }

        val firstFailure = apiFailure {
            client.pair(pairingDetails(), "Administrator phone", "0.3.1")
        }

        assertEquals("local_pairing_outcome_uncertain", firstFailure.code)
        assertEquals("local_startup_erasure_failed", client.startupRecoveryError?.code)
        assertNull(client.currentSession())
        assertEquals(MobileRecoveryReason.PAIRING, store.recoveryRequired)
        assertTrue(store.pairingInProgress)

        val blocked = apiFailure {
            client.pair(pairingDetails(), "Administrator phone", "0.3.1")
        }
        assertEquals("local_startup_erasure_failed", blocked.code)
        assertEquals(1, requests)

        val coldKey = RecordingSigningKey(failReset = true)
        val coldStart = client(store, coldKey) {
            error("Failed cold-start cleanup must not use the network")
        }
        assertEquals("local_startup_erasure_failed", coldStart.startupRecoveryError?.code)
        assertNull(coldStart.currentSession())
        assertEquals(MobileRecoveryReason.PAIRING, store.recoveryRequired)
        assertTrue(store.pairingInProgress)
        assertEquals(1, coldKey.resetCount)
    }

    @Test
    fun `pairing storage failure revokes best effort and erases all local material`() = runBlocking {
        val store = FakeSessionStore(null, failSave = true)
        val signingKey = RecordingSigningKey()
        val requests = mutableListOf<MobileHttpRequest>()
        val client = client(store, signingKey) { request ->
            requests += request
            when {
                request.url.endsWith("/pair") -> MobileHttpResponse(201, credentials())
                request.url.endsWith("/disconnect") ->
                    MobileHttpResponse(200, """{"success":true}""")
                else -> error("Unexpected route")
            }
        }

        val failure = apiFailure {
            client.pair(pairingDetails(), "Administrator phone", "0.2.0")
        }

        assertEquals("local_pairing_storage_failed", failure.code)
        assertTrue(failure.userMessage.contains("new pairing code"))
        assertTrue(failure.userMessage.contains("revoke it first"))
        assertEquals(2, requests.size)
        assertTrue(requests[1].url.endsWith("/disconnect"))
        assertEquals("Bearer $ACCESS_TOKEN", requests[1].headers["Authorization"])
        assertNull(store.session)
        assertEquals(listOf(true), store.clearDeleteKey)
        assertEquals(1, signingKey.resetCount)
        assertTrue(!store.pairingInProgress)
        assertNull(store.recoveryRequired)

        val coldStart = client(store, RecordingSigningKey()) {
            error("Confirmed compensating cleanup must not use the network")
        }
        assertNull(coldStart.startupRecoveryError)
    }

    @Test
    fun `invalid compensating disconnect acknowledgement retains pairing recovery`() = runBlocking {
        val store = FakeSessionStore(null, failSave = true)
        val client = client(store, RecordingSigningKey()) { request ->
            when {
                request.url.endsWith("/pair") -> MobileHttpResponse(201, credentials())
                request.url.endsWith("/disconnect") -> MobileHttpResponse(200, "{}")
                else -> error("Unexpected route")
            }
        }

        val failure = apiFailure {
            client.pair(pairingDetails(), "Administrator phone", "0.3.1")
        }

        assertEquals("local_pairing_storage_failed", failure.code)
        assertEquals(MobileRecoveryReason.PAIRING, store.recoveryRequired)
        assertTrue(store.pairingInProgress)
        assertEquals("local_pairing_interrupted", client.startupRecoveryError?.code)

        val coldStart = client(store, RecordingSigningKey()) {
            error("Unconfirmed pairing cleanup must not use the network on cold start")
        }
        assertEquals("local_pairing_interrupted", coldStart.startupRecoveryError?.code)
        assertEquals(MobileRecoveryReason.PAIRING, store.recoveryRequired)
    }

    @Test
    fun `compensating disconnect requires exact ok status before clearing pairing recovery`() = runBlocking {
        listOf(201, 202, 299).forEach { status ->
            val store = FakeSessionStore(null, failSave = true)
            val client = client(store, RecordingSigningKey()) { request ->
                when {
                    request.url.endsWith("/pair") ->
                        MobileHttpResponse(201, credentials())
                    request.url.endsWith("/disconnect") ->
                        MobileHttpResponse(status, """{"success":true}""")
                    else -> error("Unexpected route")
                }
            }

            val failure = apiFailure {
                client.pair(pairingDetails(), "Administrator phone", "0.3.1")
            }

            assertEquals("HTTP $status", "local_pairing_storage_failed", failure.code)
            assertEquals("HTTP $status", MobileRecoveryReason.PAIRING, store.recoveryRequired)
            assertTrue("HTTP $status", store.pairingInProgress)
            assertEquals("local_pairing_interrupted", client.startupRecoveryError?.code)
        }
    }

    @Test
    fun `an interrupted renewal journal keeps the login for a retry`() {
        val original = session()
        val store = FakeSessionStore(original, refreshInProgress = true)
        val signingKey = RecordingSigningKey()

        val client = client(store, signingKey) {
            error("Starting up must not use the network")
        }

        // The next renewal retries with the same token; WordPress accepts it
        // while the login it may have issued was never used.
        assertSame(original, client.currentSession())
        assertNull(client.startupRecoveryError)
        assertSame(original, store.session)
        assertTrue(store.refreshInProgress)
        assertNull(store.recoveryRequired)
        assertTrue(store.clearDeleteKey.isEmpty())
        assertEquals(0, signingKey.resetCount)
    }

    @Test
    fun `successful re-pair clears the durable startup recovery warning`() = runBlocking {
        val store = FakeSessionStore(session(), recoveryRequired = MobileRecoveryReason.REFRESH)
        val client = client(store, RecordingSigningKey()) { request ->
            assertTrue(request.url.endsWith("/pair"))
            MobileHttpResponse(201, credentials())
        }
        assertEquals("local_refresh_interrupted", client.startupRecoveryError?.code)

        client.pair(pairingDetails(), "Participant phone", "0.3.0")

        assertNull(client.startupRecoveryError)
        assertNull(store.recoveryRequired)
        assertTrue(client.currentSession() != null)
    }

    @Test
    fun `failed startup erasure blocks pairing and gives destructive recovery guidance`() = runBlocking {
        val original = session()
        val store = FakeSessionStore(
            session = original,
            failClear = true,
            recoveryRequired = MobileRecoveryReason.REFRESH,
        )
        val signingKey = RecordingSigningKey(failReset = true)
        var requests = 0
        val client = client(store, signingKey) {
            requests += 1
            error("Pairing must not reach the network")
        }

        val failure = apiFailure {
            client.pair(pairingDetails(), "Administrator phone", "0.2.1")
        }

        assertEquals("local_startup_erasure_failed", failure.code)
        assertTrue(failure.userMessage.contains("Clear this app’s storage"))
        assertTrue(failure.userMessage.contains("revoke the old device"))
        assertNull(client.currentSession())
        assertSame(original, store.session)
        assertEquals(0, requests)
        assertEquals(listOf(true), store.clearDeleteKey)
        assertEquals(1, signingKey.resetCount)
    }

    @Test
    fun `successful disconnect revokes remotely and erases both local key types`() = runBlocking {
        val store = FakeSessionStore(session())
        val signingKey = RecordingSigningKey()
        val client = client(store, signingKey) {
            MobileHttpResponse(200, """{"success":true}""")
        }

        client.disconnect()

        assertNull(store.session)
        assertNull(store.recoveryRequired)
        assertEquals(listOf(true), store.clearDeleteKey)
        assertEquals(1, signingKey.resetCount)
    }

    @Test
    fun `invalid successful disconnect body retains a durable revocation warning`() = runBlocking {
        val store = FakeSessionStore(session())
        val signingKey = RecordingSigningKey()
        val client = client(store, signingKey) { MobileHttpResponse(200, "{}") }

        val failure = apiFailure { client.disconnect() }

        assertEquals("local_disconnect_remote_unconfirmed", failure.code)
        assertNull(store.session)
        assertEquals(MobileRecoveryReason.DISCONNECT, store.recoveryRequired)
        assertEquals(listOf(true), store.clearDeleteKey)
        assertEquals(1, signingKey.resetCount)

        val coldStart = client(store, RecordingSigningKey()) {
            error("An unconfirmed revocation must not use the network on cold start")
        }
        assertEquals("local_disconnect_interrupted", coldStart.startupRecoveryError?.code)
        assertEquals(MobileRecoveryReason.DISCONNECT, store.recoveryRequired)
    }

    @Test
    fun `disconnect requires exact ok status before clearing its durable warning`() = runBlocking {
        listOf(201, 202, 299).forEach { status ->
            val store = FakeSessionStore(session())
            val signingKey = RecordingSigningKey()
            val client = client(store, signingKey) {
                MobileHttpResponse(status, """{"success":true}""")
            }

            val failure = apiFailure { client.disconnect() }

            assertEquals("HTTP $status", "local_disconnect_remote_unconfirmed", failure.code)
            assertEquals(
                "HTTP $status",
                "local_unexpected_success_status",
                (failure.cause as? ApiException)?.code,
            )
            assertNull("HTTP $status", store.session)
            assertEquals("HTTP $status", MobileRecoveryReason.DISCONNECT, store.recoveryRequired)
            assertEquals("HTTP $status", listOf(true), store.clearDeleteKey)
            assertEquals("HTTP $status", 1, signingKey.resetCount)
        }
    }

    @Test
    fun `disconnect cancellation keeps a durable warning for the next cold start`() = runBlocking {
        val store = FakeSessionStore(session())
        val signingKey = RecordingSigningKey()
        val expected = CancellationException("disconnect caller stopped waiting")
        val client = client(store, signingKey) { throw expected }

        val observed = try {
            client.disconnect()
            throw AssertionError("Expected CancellationException")
        } catch (error: CancellationException) {
            error
        }

        // Requests run on an I/O thread; crossing back, coroutines may rebuild the
        // exception's stack trace, so the caller sees the same cancellation, not the same object.
        assertEquals(expected.javaClass, observed.javaClass)
        assertEquals(expected.message, observed.message)
        assertNull(store.session)
        assertEquals(MobileRecoveryReason.DISCONNECT, store.recoveryRequired)
        assertEquals(listOf(true), store.clearDeleteKey)
        assertEquals(1, signingKey.resetCount)

        val coldStart = client(store, RecordingSigningKey()) {
            error("A disconnect tombstone must not use the network")
        }
        assertEquals("local_disconnect_interrupted", coldStart.startupRecoveryError?.code)
        assertTrue(
            coldStart.startupRecoveryError?.userMessage?.contains(
                "revoke this device in WordPress",
            ) == true,
        )
        assertEquals(MobileRecoveryReason.DISCONNECT, store.recoveryRequired)
    }

    @Test
    fun `failed disconnect journal write preserves the session and prevents dispatch`() = runBlocking {
        val original = session()
        val store = FakeSessionStore(
            session = original,
            failRecoveryMark = true,
        )
        var requests = 0
        val client = client(store, RecordingSigningKey()) {
            requests += 1
            error("An unjournaled disconnect must not reach the network")
        }

        val failure = apiFailure { client.disconnect() }

        assertEquals("local_disconnect_journal_failed", failure.code)
        assertSame(original, store.session)
        assertTrue(store.clearDeleteKey.isEmpty())
        assertEquals(0, requests)

        val coldStart = client(store, RecordingSigningKey()) {
            error("A preserved session must not use the network during construction")
        }
        assertSame(original, coldStart.currentSession())
        assertNull(coldStart.startupRecoveryError)
    }

    @Test
    fun `offline disconnect still erases local credentials and explains remote uncertainty`() = runBlocking {
        val store = FakeSessionStore(session())
        val signingKey = RecordingSigningKey()
        val client = client(store, signingKey) { throw IOException("server response was lost") }

        val failure = apiFailure { client.disconnect() }

        assertEquals("local_disconnect_remote_unconfirmed", failure.code)
        assertTrue(failure.userMessage.contains("disconnected locally"))
        assertTrue(failure.userMessage.contains("revoke this device in WordPress"))
        assertTrue(failure.cause is IOException)
        assertNull(store.session)
        assertEquals(listOf(true), store.clearDeleteKey)
        assertEquals(1, signingKey.resetCount)
    }

    @Test
    fun `disconnect cancellation is rethrown after local erasure failures are attached`() = runBlocking {
        val original = session()
        val store = FakeSessionStore(original, failClear = true)
        val signingKey = RecordingSigningKey(failReset = true)
        val expected = CancellationException("caller stopped waiting")
        val client = client(store, signingKey) { throw expected }

        val observed = try {
            client.disconnect()
            throw AssertionError("Expected CancellationException")
        } catch (error: CancellationException) {
            error
        }

        // Requests run on an I/O thread; crossing back, coroutines may rebuild the
        // exception's stack trace, so the caller sees the same cancellation, not the same object.
        assertEquals(expected.javaClass, observed.javaClass)
        assertEquals(expected.message, observed.message)
        assertNull(client.currentSession())
        assertEquals("local_startup_erasure_failed", client.startupRecoveryError?.code)
        assertEquals(MobileRecoveryReason.DISCONNECT, store.recoveryRequired)
        assertEquals(listOf(true), store.clearDeleteKey)
        assertEquals(1, signingKey.resetCount)
        assertEquals(1, observed.suppressed.size)
        assertEquals("encrypted session clear failed", observed.suppressed.single().message)
        assertEquals(
            "signing key reset failed",
            observed.suppressed.single().suppressed.single().message,
        )
    }

    @Test
    fun `remote success reports a local erasure failure while still resetting the signing key`() = runBlocking {
        val original = session()
        val store = FakeSessionStore(original, failClear = true)
        val signingKey = RecordingSigningKey()
        val client = client(store, signingKey) {
            MobileHttpResponse(200, """{"success":true}""")
        }

        val failure = apiFailure { client.disconnect() }

        assertEquals("local_disconnect_erasure_failed", failure.code)
        assertTrue(failure.userMessage.contains("server disconnected this phone", ignoreCase = true))
        assertTrue(failure.userMessage.contains("Clear the app’s storage"))
        assertSame(original, store.session)
        assertNull(client.currentSession())
        assertEquals("local_startup_erasure_failed", client.startupRecoveryError?.code)
        assertEquals(MobileRecoveryReason.DISCONNECT, store.recoveryRequired)
        assertEquals(listOf(true), store.clearDeleteKey)
        assertEquals(1, signingKey.resetCount)
    }

    @Test
    fun `local session erasure remains effective when signing key reset fails`() = runBlocking {
        val store = FakeSessionStore(session())
        val signingKey = RecordingSigningKey(failReset = true)
        val client = client(store, signingKey) {
            MobileHttpResponse(200, """{"success":true}""")
        }

        val failure = apiFailure { client.disconnect() }

        assertEquals("local_disconnect_erasure_failed", failure.code)
        assertNull(store.session)
        assertNull(client.currentSession())
        assertEquals("local_startup_erasure_failed", client.startupRecoveryError?.code)
        assertEquals(MobileRecoveryReason.DISCONNECT, store.recoveryRequired)
        assertEquals(listOf(true), store.clearDeleteKey)
        assertEquals(1, signingKey.resetCount)
    }

    @Test
    fun `combined disconnect failures retain both remote and local causes`() = runBlocking {
        val original = session()
        val store = FakeSessionStore(original, failClear = true)
        val signingKey = RecordingSigningKey(failReset = true)
        val client = client(store, signingKey) { throw IOException("server response was lost") }

        val failure = apiFailure { client.disconnect() }

        assertEquals("local_disconnect_incomplete", failure.code)
        assertTrue(failure.userMessage.contains("could not confirm", ignoreCase = true))
        assertTrue(failure.userMessage.contains("revoke this device in WordPress"))
        assertSame(original, store.session)
        assertNull(client.currentSession())
        assertEquals("local_startup_erasure_failed", client.startupRecoveryError?.code)
        assertEquals(MobileRecoveryReason.DISCONNECT, store.recoveryRequired)
        assertEquals(listOf(true), store.clearDeleteKey)
        assertEquals(1, signingKey.resetCount)
        assertEquals(2, failure.cause?.suppressed?.size)
        assertTrue(failure.cause?.suppressed?.any { it is IOException } == true)
        assertTrue(failure.cause?.suppressed?.any { it.message == "signing key reset failed" } == true)
    }

    private fun client(
        store: MobileSessionStore,
        signingKey: MobileSigningKey,
        transport: MobileTransport,
    ): MobileApiClient = MobileApiClient(
        sessionStore = store,
        keyManager = signingKey,
        transport = transport,
    )

    private suspend fun apiFailure(block: suspend () -> Unit): ApiException = try {
        block()
        throw AssertionError("Expected ApiException")
    } catch (error: ApiException) {
        error
    }

    private fun pairingDetails(
        mode: DeviceMode = DeviceMode.ADMIN,
    ) = PairingDetails(
        server = SERVER,
        pairingCode = "a".repeat(43),
        mode = mode,
    )

    private fun session() = MobileSession(
        server = SERVER,
        deviceId = "device-1",
        mode = DeviceMode.ADMIN,
        scopes = listOf("schedule:read", "schedule:swap"),
        accessToken = ACCESS_TOKEN,
        accessExpiresAt = "2099-01-01 00:15:00",
        refreshToken = REFRESH_TOKEN,
        refreshExpiresAt = "2099-01-31 00:00:00",
    )

    private fun credentials(): String = """
        {
          "deviceId":"device-1",
          "mode":"admin",
          "scopes":["schedule:read","schedule:swap"],
          "accessToken":"$ACCESS_TOKEN",
          "accessExpiresAt":"2099-01-01 00:15:00",
          "refreshToken":"$REFRESH_TOKEN",
          "refreshExpiresAt":"2099-01-31 00:00:00"
        }
    """.trimIndent()

    private class FakeSessionStore(
        var session: MobileSession?,
        private val failClear: Boolean = false,
        private val failSave: Boolean = false,
        private val failPairingMark: Boolean = false,
        private val failRecoveryMark: Boolean = false,
        var pairingInProgress: Boolean = false,
        var refreshInProgress: Boolean = false,
        var recoveryRequired: MobileRecoveryReason? = null,
        var loadFailure: Exception? = null,
        private val backgroundAccessState: BackgroundCredentialAccessState =
            BackgroundCredentialAccessState.COMPATIBLE,
    ) : MobileSessionStore {
        private var ownerEpoch: Long = if (session == null) 0L else 1L
        private var invalidated: Boolean = false
        val clearDeleteKey = mutableListOf<Boolean>()
        val pairingJournalEvents = mutableListOf<String>()

        override fun save(session: MobileSession) {
            ownerEpoch += 1L
            this.session = session
            invalidated = false
            if (failSave) error("durable save failed")
            pairingInProgress = false
            pairingJournalEvents += "save"
            refreshInProgress = false
            recoveryRequired = null
        }

        override fun load(): MobileSession? {
            loadFailure?.let { throw it }
            return if (invalidated) null else session
        }

        override fun loadWithOwnership(): MobileSessionOwnership? =
            load()?.let { MobileSessionOwnership(it, ownerEpoch) }

        override fun replaceIfOwned(
            ownership: MobileSessionOwnership,
            session: MobileSession,
        ): Boolean {
            if (!exactOwnershipMatches(ownership)) return false
            this.session = session
            if (failSave) error("durable save failed")
            refreshInProgress = false
            return true
        }

        override fun backgroundCredentialAccessState(
            mode: DeviceMode,
        ): BackgroundCredentialAccessState =
            backgroundAccessState

        override fun clear(deleteKey: Boolean) {
            clearDeleteKey += deleteKey
            ownerEpoch += 1L
            invalidated = true
            refreshInProgress = false
            if (failClear) error("encrypted session clear failed")
            session = null
        }

        override fun clearIfOwned(
            ownership: MobileSessionOwnership,
            deleteKey: Boolean,
        ): OwnedSessionClearResult {
            if (!ownerEpochMatches(ownership)) {
                return OwnedSessionClearResult(ownershipMatched = false)
            }
            return OwnedSessionClearResult(
                ownershipMatched = true,
                failure = runCatching { clear(deleteKey) }.exceptionOrNull(),
            )
        }

        override fun hasRefreshInProgress(): Boolean = refreshInProgress

        override fun hasPairingInProgress(): Boolean = pairingInProgress

        override fun recoveryRequiredReason(): MobileRecoveryReason? =
            recoveryRequired

        override fun markRecoveryRequired(reason: MobileRecoveryReason): Boolean {
            if (failRecoveryMark) error("recovery tombstone write failed")
            recoveryRequired = reason
            return true
        }

        override fun markRecoveryRequiredIfOwned(
            ownership: MobileSessionOwnership,
            reason: MobileRecoveryReason,
        ): Boolean {
            if (!ownerEpochMatches(ownership)) return false
            if (failRecoveryMark) error("recovery tombstone write failed")
            recoveryRequired = reason
            return true
        }

        override fun clearRecoveryRequired(reason: MobileRecoveryReason): Boolean {
            if (recoveryRequired != reason) return false
            recoveryRequired = null
            return true
        }

        override fun markPairingStarted(): Boolean {
            if (failPairingMark) error("pairing journal write failed")
            pairingInProgress = true
            pairingJournalEvents += "begin"
            return true
        }

        override fun cancelPairing(): Boolean {
            pairingInProgress = false
            pairingJournalEvents += "cancel"
            return true
        }

        override fun markRefreshStarted(
            ownership: MobileSessionOwnership,
        ): Boolean {
            if (!exactOwnershipMatches(ownership)) return false
            refreshInProgress = true
            return true
        }

        override fun cancelRefresh(
            ownership: MobileSessionOwnership,
        ): Boolean {
            if (!ownerEpochMatches(ownership)) return false
            refreshInProgress = false
            return true
        }

        private fun ownerEpochMatches(ownership: MobileSessionOwnership): Boolean =
            !invalidated && session != null && ownerEpoch == ownership.epoch

        private fun exactOwnershipMatches(ownership: MobileSessionOwnership): Boolean =
            ownerEpochMatches(ownership) && session == ownership.session
    }

    private class RecordingSigningKey(
        private val failReset: Boolean = false,
        private val backgroundAccessState: BackgroundCredentialAccessState =
            BackgroundCredentialAccessState.COMPATIBLE,
    ) : MobileSigningKey {
        var resetCount: Int = 0
            private set

        override fun publicKeyBase64(mode: DeviceMode): String = "public-key"

        override fun sign(
            bytes: ByteArray,
            mode: DeviceMode,
        ): ByteArray = ByteArray(64) { bytes.size.toByte() }

        override fun backgroundCredentialAccessState(
            mode: DeviceMode,
        ): BackgroundCredentialAccessState =
            backgroundAccessState

        override fun reset() {
            resetCount += 1
            if (failReset) error("signing key reset failed")
        }
    }

    @Test
    fun `signed requests send X-CLM-App-Version without altering the signed text`() = runBlocking {
        val capturedRequests = mutableListOf<MobileHttpRequest>()
        val signedPayloads = mutableListOf<String>()
        val signingKey = object : MobileSigningKey {
            override fun publicKeyBase64(mode: DeviceMode): String = "public-key"
            override fun sign(bytes: ByteArray, mode: DeviceMode): ByteArray {
                signedPayloads += bytes.decodeToString()
                return ByteArray(64) { bytes.size.toByte() }
            }
            override fun backgroundCredentialAccessState(mode: DeviceMode): BackgroundCredentialAccessState =
                BackgroundCredentialAccessState.COMPATIBLE
            override fun reset() {}
        }
        val apiClient = client(FakeSessionStore(session()), signingKey) { request ->
            capturedRequests += request
            MobileHttpResponse(200, """{"weeks":[]}""")
        }

        apiClient.scheduleRaw("2026-07-01", "2026-07-31")

        assertEquals(1, capturedRequests.size)
        val request = capturedRequests.single()
        assertEquals(
            za.org.congregationassistant.BuildConfig.VERSION_NAME,
            request.headers["X-CLM-App-Version"],
        )
        val timestamp = requireNotNull(request.headers["X-CLM-Timestamp"])
        val nonce = requireNotNull(request.headers["X-CLM-Nonce"])
        val expectedCanonical = CanonicalJson.request(
            method = "GET",
            route = "/clm-mobile/v1/schedule",
            query = mapOf("classrooms" to "1", "drafts" to "1", "from" to "2026-07-01", "meetings" to "1", "slips" to "1", "to" to "2026-07-31"),
            body = byteArrayOf(),
            timestamp = timestamp,
            nonce = nonce,
            token = ACCESS_TOKEN,
        )
        val expectedCanonicalText = expectedCanonical.decodeToString()
        assertEquals(listOf(expectedCanonicalText), signedPayloads)
        assertEquals(
            CanonicalJson.base64Url(ByteArray(64) { expectedCanonical.size.toByte() }),
            request.headers["X-CLM-Signature"],
        )
        assertTrue(!expectedCanonicalText.contains("X-CLM-App-Version"))
        assertTrue(!expectedCanonicalText.contains(za.org.congregationassistant.BuildConfig.VERSION_NAME))
    }

    private companion object {
        const val SERVER = "https://example.org/wp-json/clm-mobile/v1"
        const val ACCESS_TOKEN = "EEEEEEEEEEEEEEEEEEEEEEEEEEEEEEEEEEEEEEEEEEE"
        const val REFRESH_TOKEN = "FFFFFFFFFFFFFFFFFFFFFFFFFFFFFFFFFFFFFFFFFFF"
    }
}

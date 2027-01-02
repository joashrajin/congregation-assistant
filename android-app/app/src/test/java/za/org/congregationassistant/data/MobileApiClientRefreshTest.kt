package za.org.congregationassistant.data

import kotlinx.coroutines.async
import kotlinx.coroutines.awaitAll
import kotlinx.coroutines.CancellationException
import kotlinx.coroutines.CompletableDeferred
import kotlinx.coroutines.Dispatchers
import kotlinx.coroutines.coroutineScope
import kotlinx.coroutines.delay
import kotlinx.coroutines.launch
import kotlinx.coroutines.runBlocking
import kotlinx.coroutines.withTimeoutOrNull
import org.junit.Assert.assertEquals
import org.junit.Assert.assertNull
import org.junit.Assert.assertSame
import org.junit.Assert.assertTrue
import org.junit.Test
import java.io.IOException
import java.util.concurrent.atomic.AtomicInteger

class MobileApiClientRefreshTest {
    @Test
    fun `concurrent expired requests rotate the refresh token only once`() = runBlocking {
        val store = FakeSessionStore(oldSession())
        val refreshes = AtomicInteger()
        val client = client(store) { request ->
            when (request.bearerToken()) {
                OLD_ACCESS -> MobileHttpResponse(401, errorJson("clm_mobile_auth_failed"))
                OLD_REFRESH -> {
                    assertTrue(store.refreshInProgress)
                    refreshes.incrementAndGet()
                    delay(50)
                    MobileHttpResponse(200, refreshedCredentials())
                }
                NEW_ACCESS -> MobileHttpResponse(200, profile())
                else -> kotlin.error("Unexpected bearer token")
            }
        }

        val profiles = coroutineScope {
            List(3) { async { client.profile() } }.awaitAll()
        }

        assertEquals(3, profiles.size)
        assertEquals(1, refreshes.get())
        assertEquals(NEW_REFRESH, store.session?.refreshToken)
        assertTrue(store.clearDeleteKey.isEmpty())
        assertEquals(listOf("begin", "save"), store.refreshJournalEvents)
        assertTrue(!store.refreshInProgress)
    }

    @Test
    fun `locally expired access token refreshes once before concurrent data requests`() = runBlocking {
        val store = FakeSessionStore(
            oldSession().copy(accessExpiresAt = "2000-01-01 00:00:00"),
        )
        val refreshes = AtomicInteger()
        val expiredAccessRequests = AtomicInteger()
        val client = client(store) { request ->
            when (request.bearerToken()) {
                OLD_ACCESS -> {
                    expiredAccessRequests.incrementAndGet()
                    MobileHttpResponse(401, errorJson("clm_mobile_auth_failed"))
                }
                OLD_REFRESH -> {
                    refreshes.incrementAndGet()
                    delay(50)
                    MobileHttpResponse(200, refreshedCredentials())
                }
                NEW_ACCESS -> MobileHttpResponse(200, profile())
                else -> kotlin.error("Unexpected bearer token")
            }
        }

        val profiles = coroutineScope {
            List(3) { async { client.profile() } }.awaitAll()
        }

        assertEquals(3, profiles.size)
        assertEquals(1, refreshes.get())
        assertEquals(0, expiredAccessRequests.get())
        assertEquals(NEW_REFRESH, store.session?.refreshToken)
        assertEquals(listOf("begin", "save"), store.refreshJournalEvents)
    }

    @Test
    fun `a lost renewal answer keeps the login and retries with the same token`() = runBlocking {
        val original = oldSession()
        val store = FakeSessionStore(original)
        val signingKey = RecordingSigningKey()
        val answerLost = java.util.concurrent.atomic.AtomicBoolean(true)
        val refreshTokensSent = mutableListOf<String>()
        val client = client(store, signingKey) { request ->
            when (request.bearerToken()) {
                OLD_ACCESS -> MobileHttpResponse(401, errorJson("clm_mobile_auth_failed"))
                OLD_REFRESH -> {
                    synchronized(refreshTokensSent) { refreshTokensSent += OLD_REFRESH }
                    if (answerLost.get()) throw IOException("response was lost")
                    // WordPress recovers: the login it issued last time was never used.
                    MobileHttpResponse(200, refreshedCredentials())
                }
                NEW_ACCESS -> MobileHttpResponse(200, profile())
                else -> kotlin.error("Unexpected bearer token")
            }
        }

        val failure = apiFailure { client.profile() }

        assertKeptForRetry(failure, store, original, signingKey)
        assertTrue(failure.userMessage.contains("try again"))

        answerLost.set(false)
        client.profile()

        assertEquals(listOf(OLD_REFRESH, OLD_REFRESH), refreshTokensSent)
        assertEquals(NEW_REFRESH, store.session?.refreshToken)
        assertTrue(!store.refreshInProgress)
        assertNull(store.recoveryRequired)
    }

    @Test
    fun `a login that never expires renews and keeps working`() = runBlocking {
        // Since plugin 0.1.183 every pairing and renewal answers with this refresh expiry.
        val neverExpires = "9999-12-31 23:59:59"
        val store = FakeSessionStore(oldSession())
        val client = client(store) { request ->
            when (request.bearerToken()) {
                OLD_ACCESS -> MobileHttpResponse(401, errorJson("clm_mobile_auth_failed"))
                OLD_REFRESH -> MobileHttpResponse(200, refreshedCredentials().replace("2030-01-31 00:15:00", neverExpires))
                NEW_ACCESS -> MobileHttpResponse(200, profile().replace("2030-01-31 00:15:00", neverExpires))
                else -> kotlin.error("Unexpected bearer token")
            }
        }

        client.profile()

        assertEquals(NEW_REFRESH, store.session?.refreshToken)
        assertEquals(neverExpires, store.session?.refreshExpiresAt)
        assertEquals(listOf("begin", "save"), store.refreshJournalEvents)
        assertTrue(store.clearDeleteKey.isEmpty())
        assertNull(store.recoveryRequired)
    }

    @Test
    fun `server failure after refresh authentication keeps the login for a retry`() = runBlocking {
        val original = oldSession()
        val store = FakeSessionStore(original)
        val signingKey = RecordingSigningKey()
        val client = client(store, signingKey) { request ->
            when (request.bearerToken()) {
                OLD_ACCESS -> MobileHttpResponse(401, errorJson("clm_mobile_auth_failed"))
                OLD_REFRESH -> MobileHttpResponse(500, errorJson("clm_internal_error"))
                else -> kotlin.error("Unexpected bearer token")
            }
        }

        assertKeptForRetry(apiFailure { client.profile() }, store, original, signingKey)
    }

    @Test
    fun `unexpected refresh statuses keep the login for a retry`() = runBlocking {
        listOf(201, 202, 299, 301, 400, 404, 408, 425, 429).forEach { status ->
            val original = oldSession()
            val store = FakeSessionStore(original)
            val signingKey = RecordingSigningKey()
            val client = client(store, signingKey) { request ->
                when (request.bearerToken()) {
                    OLD_ACCESS -> MobileHttpResponse(401, errorJson("clm_mobile_auth_failed"))
                    OLD_REFRESH -> MobileHttpResponse(
                        status,
                        if (status in 200..299) {
                            refreshedCredentials()
                        } else {
                            errorJson("proxy_generated_response")
                        },
                    )
                    else -> kotlin.error("Unexpected bearer token")
                }
            }

            assertKeptForRetry(apiFailure { client.profile() }, store, original, signingKey)
        }
    }

    @Test
    fun `a refresh that never reached the server keeps the credentials`() = runBlocking {
        val original = oldSession()
        val store = FakeSessionStore(original)
        val signingKey = RecordingSigningKey()
        val client = client(store, signingKey) { request ->
            when (request.bearerToken()) {
                OLD_ACCESS -> MobileHttpResponse(401, errorJson("clm_mobile_auth_failed"))
                OLD_REFRESH -> throw MobileRequestNotSentException(
                    java.net.UnknownHostException("No network while switching from Wi-Fi to mobile data"),
                )
                else -> kotlin.error("Unexpected bearer token")
            }
        }

        val failure = try {
            client.profile()
            throw AssertionError("Expected the unreachable server to stop the refresh")
        } catch (error: MobileRequestNotSentException) {
            error
        }

        assertTrue(IOException::class.java.isInstance(failure))
        assertSame(original, store.session)
        assertTrue(store.clearDeleteKey.isEmpty())
        assertEquals(listOf("begin", "cancel"), store.refreshJournalEvents)
        assertTrue(!store.refreshInProgress)
        assertNull(store.recoveryRequired)
        assertEquals(0, signingKey.resetCount)
        assertNull(client.startupRecoveryError)
    }

    @Test
    fun `a cancelled caller still finishes its refresh and keeps the rotated credential`() = runBlocking {
        val store = FakeSessionStore(oldSession())
        val refreshSent = CompletableDeferred<Unit>()
        val releaseResponse = CompletableDeferred<Unit>()
        val client = client(store) { request ->
            when (request.bearerToken()) {
                OLD_ACCESS -> MobileHttpResponse(401, errorJson("clm_mobile_auth_failed"))
                OLD_REFRESH -> {
                    refreshSent.complete(Unit)
                    // The server has rotated the credential; the answer is on its way.
                    releaseResponse.await()
                    MobileHttpResponse(200, refreshedCredentials())
                }
                NEW_ACCESS -> MobileHttpResponse(200, profile())
                else -> kotlin.error("Unexpected bearer token")
            }
        }

        // A screen closes, or WorkManager stops a reminder check, mid-refresh.
        val caller = launch(Dispatchers.Default) { client.profile() }
        refreshSent.await()
        caller.cancel()
        releaseResponse.complete(Unit)
        caller.join()

        assertTrue(caller.isCancelled)
        assertEquals(NEW_REFRESH, store.session?.refreshToken)
        assertEquals(NEW_ACCESS, store.session?.accessToken)
        assertTrue(store.clearDeleteKey.isEmpty())
        assertEquals(listOf("begin", "save"), store.refreshJournalEvents)
        assertNull(store.recoveryRequired)
    }

    @Test
    fun `refresh cancellation keeps the login and the journal for a retry`() = runBlocking {
        val original = oldSession()
        val store = FakeSessionStore(original)
        val signingKey = RecordingSigningKey()
        val expected = CancellationException("response delivery was cancelled")
        val client = client(store, signingKey) { request ->
            when (request.bearerToken()) {
                OLD_ACCESS -> MobileHttpResponse(401, errorJson("clm_mobile_auth_failed"))
                OLD_REFRESH -> throw expected
                else -> kotlin.error("Unexpected bearer token")
            }
        }

        val observed = try {
            client.profile()
            throw AssertionError("Expected CancellationException")
        } catch (error: CancellationException) {
            error
        }

        // Crossing a coroutine boundary may hand back a copy of the exception.
        assertEquals(expected.message, observed.message)
        assertSame(original, store.session)
        assertTrue(store.refreshInProgress)
        assertTrue(store.clearDeleteKey.isEmpty())
        assertEquals(0, signingKey.resetCount)
        assertNull(store.recoveryRequired)
    }

    @Test
    fun `an interrupted renewal survives a cold start and retries with the same token`() = runBlocking {
        val original = oldSession()
        val store = FakeSessionStore(original)
        val firstKey = RecordingSigningKey()
        val first = client(store, firstKey) { request ->
            when (request.bearerToken()) {
                OLD_ACCESS -> MobileHttpResponse(401, errorJson("clm_mobile_auth_failed"))
                OLD_REFRESH -> throw IOException("the process died before the answer arrived")
                else -> kotlin.error("Unexpected bearer token")
            }
        }
        assertKeptForRetry(apiFailure { first.profile() }, store, original, firstKey)

        val secondKey = RecordingSigningKey()
        val coldStart = client(store, secondKey) { request ->
            when (request.bearerToken()) {
                OLD_ACCESS -> MobileHttpResponse(401, errorJson("clm_mobile_auth_failed"))
                OLD_REFRESH -> MobileHttpResponse(200, refreshedCredentials())
                NEW_ACCESS -> MobileHttpResponse(200, profile())
                else -> kotlin.error("Unexpected bearer token")
            }
        }

        assertNull(coldStart.startupRecoveryError)
        assertSame(original, coldStart.currentSession())
        coldStart.profile()
        assertEquals(NEW_REFRESH, store.session?.refreshToken)
        assertTrue(!store.refreshInProgress)
        assertTrue(store.clearDeleteKey.isEmpty())
        assertEquals(0, secondKey.resetCount)
    }

    @Test
    fun `the plugin's refusal of a renewal clears credentials and resets signing key`() = runBlocking {
        // With no Date header, with the clocks agreeing, and just inside the margin.
        listOf(null, PHONE_NOW, PHONE_NOW + CLOCK_SKEW_REFUSAL_MILLIS - 1, PHONE_NOW - CLOCK_SKEW_REFUSAL_MILLIS + 1)
            .forEach { serverTime ->
                val store = FakeSessionStore(oldSession())
                val signingKey = RecordingSigningKey()
                val client = client(store, signingKey, nowMillis = { PHONE_NOW }) { request ->
                    when (request.bearerToken()) {
                        OLD_ACCESS -> MobileHttpResponse(401, errorJson("clm_mobile_auth_failed"), serverTime)
                        OLD_REFRESH -> MobileHttpResponse(401, errorJson("clm_mobile_auth_failed"), serverTime)
                        else -> kotlin.error("Unexpected bearer token")
                    }
                }

                val failure = apiFailure { client.profile() }

                assertEquals(401, failure.status)
                assertEquals("clm_mobile_auth_failed", failure.code)
                assertNull(store.session)
                assertEquals(listOf(true), store.clearDeleteKey)
                assertEquals(1, signingKey.resetCount)
            }
    }

    @Test
    fun `a 401 or 403 that is not the plugin's refusal keeps the login for a retry`() = runBlocking {
        listOf(
            401 to "<html><title>Sign in</title></html>",
            403 to "<html><title>Forbidden</title></html>",
            401 to "",
            403 to "",
            401 to errorJson("rest_not_logged_in"),
            403 to errorJson("rest_forbidden"),
            403 to errorJson("clm_https_required"),
            403 to errorJson("clm_forbidden"),
            // The plugin never sends its refusal as a 403.
            403 to errorJson("clm_mobile_auth_failed"),
            401 to "[".repeat(100_000),
        ).forEach { (status, body) ->
            val original = oldSession()
            val store = FakeSessionStore(original)
            val signingKey = RecordingSigningKey()
            val client = client(store, signingKey) { request ->
                when (request.bearerToken()) {
                    OLD_ACCESS -> MobileHttpResponse(401, errorJson("clm_mobile_auth_failed"))
                    OLD_REFRESH -> MobileHttpResponse(status, body)
                    else -> kotlin.error("Unexpected bearer token")
                }
            }

            assertKeptForRetry(apiFailure { client.profile() }, store, original, signingKey)
        }
    }

    @Test
    fun `a non-plugin 401 on a normal request does not spend or journal a refresh`() = runBlocking {
        listOf(
            "<html><title>Sign in</title></html>",
            "",
            errorJson("rest_not_logged_in"),
        ).forEach { body ->
            val original = oldSession()
            val store = FakeSessionStore(original)
            val signingKey = RecordingSigningKey()
            val tokensUsed = mutableListOf<String>()
            val client = client(store, signingKey) { request ->
                synchronized(tokensUsed) { tokensUsed += request.bearerToken() }
                MobileHttpResponse(401, body)
            }

            val failure = apiFailure { client.profile() }

            assertEquals(401, failure.status)
            assertEquals(listOf(OLD_ACCESS), tokensUsed)
            assertSame(original, store.session)
            assertTrue(!store.refreshInProgress)
            assertTrue(store.clearDeleteKey.isEmpty())
            assertEquals(0, signingKey.resetCount)
        }
    }

    @Test
    fun `a renewal refused while the phone's clock is wrong keeps the login`() = runBlocking {
        listOf(
            PHONE_NOW + CLOCK_SKEW_REFUSAL_MILLIS,
            PHONE_NOW - CLOCK_SKEW_REFUSAL_MILLIS,
            PHONE_NOW + 3_600_000L,
            PHONE_NOW - 86_400_000L,
        ).forEach { serverTime ->
            val original = oldSession()
            val store = FakeSessionStore(original)
            val signingKey = RecordingSigningKey()
            val timestamps = mutableListOf<String?>()
            val client = client(store, signingKey, nowMillis = { PHONE_NOW }) { request ->
                synchronized(timestamps) { timestamps += request.headers["X-CLM-Timestamp"] }
                // The plugin refuses the timestamp before it looks at either token.
                MobileHttpResponse(401, errorJson("clm_mobile_auth_failed"), serverTime)
            }

            val failure = apiFailure { client.profile() }

            assertEquals(CLOCK_SKEW_CODE, failure.code)
            // A 5xx, so the background checks try again later instead of resetting.
            assertEquals(503, failure.status)
            assertTrue(failure.userMessage.contains("date and time"))
            assertSame(original, store.session)
            assertTrue(store.refreshInProgress)
            assertTrue(store.clearDeleteKey.isEmpty())
            assertEquals(0, signingKey.resetCount)
            assertNull(store.recoveryRequired)
            assertEquals(List(2) { (PHONE_NOW / 1_000L).toString() }, timestamps)
        }
    }

    @Test
    fun `the same refresh token renews the login once the clock is corrected`() = runBlocking {
        val store = FakeSessionStore(oldSession())
        val signingKey = RecordingSigningKey()
        val serverNow = PHONE_NOW + 3_600_000L
        var phoneNow = PHONE_NOW
        val refreshTokensSent = mutableListOf<String>()
        val client = client(store, signingKey, nowMillis = { phoneNow }) { request ->
            val timestampAccepted =
                kotlin.math.abs(serverNow / 1_000L - request.headers.getValue("X-CLM-Timestamp").toLong()) <= 300L
            val token = request.bearerToken()
            if (token == OLD_REFRESH) synchronized(refreshTokensSent) { refreshTokensSent += token }
            when {
                !timestampAccepted -> MobileHttpResponse(401, errorJson("clm_mobile_auth_failed"), serverNow)
                token == OLD_ACCESS -> MobileHttpResponse(401, errorJson("clm_mobile_auth_failed"), serverNow)
                token == OLD_REFRESH -> MobileHttpResponse(200, refreshedCredentials(), serverNow)
                token == NEW_ACCESS -> MobileHttpResponse(200, profile(), serverNow)
                else -> kotlin.error("Unexpected bearer token")
            }
        }

        assertEquals(CLOCK_SKEW_CODE, apiFailure { client.profile() }.code)

        phoneNow = serverNow
        client.profile()

        assertEquals(listOf(OLD_REFRESH, OLD_REFRESH), refreshTokensSent)
        assertEquals(NEW_REFRESH, store.session?.refreshToken)
        assertTrue(!store.refreshInProgress)
        assertEquals(0, signingKey.resetCount)
        assertNull(store.recoveryRequired)
    }

    @Test
    fun `a clock that is corrected while the renewal is on its way keeps the login`() = runBlocking {
        val original = oldSession()
        val store = FakeSessionStore(original)
        val signingKey = RecordingSigningKey()
        val serverNow = PHONE_NOW + 3_600_000L
        var phoneNow = PHONE_NOW
        val client = client(store, signingKey, nowMillis = { phoneNow }) { request ->
            if (request.bearerToken() == OLD_REFRESH) phoneNow = serverNow
            MobileHttpResponse(401, errorJson("clm_mobile_auth_failed"), serverNow)
        }

        assertEquals(CLOCK_SKEW_CODE, apiFailure { client.profile() }.code)
        assertSame(original, store.session)
        assertTrue(store.clearDeleteKey.isEmpty())
        assertEquals(0, signingKey.resetCount)
    }

    @Test
    fun `a revoked phone is still erased once its clock is corrected`() = runBlocking {
        val store = FakeSessionStore(oldSession())
        val signingKey = RecordingSigningKey()
        val serverNow = PHONE_NOW + 3_600_000L
        var phoneNow = PHONE_NOW
        val client = client(store, signingKey, nowMillis = { phoneNow }) {
            MobileHttpResponse(401, errorJson("clm_mobile_auth_failed"), serverNow)
        }

        assertEquals(CLOCK_SKEW_CODE, apiFailure { client.profile() }.code)
        assertEquals(0, signingKey.resetCount)

        phoneNow = serverNow
        val failure = apiFailure { client.profile() }

        assertEquals(401, failure.status)
        assertNull(store.session)
        assertEquals(listOf(true), store.clearDeleteKey)
        assertEquals(1, signingKey.resetCount)
    }

    @Test
    fun `malformed refresh response keeps the login for a retry`() = runBlocking {
        val original = oldSession()
        val store = FakeSessionStore(original)
        val signingKey = RecordingSigningKey()
        val client = client(store, signingKey) { request ->
            when (request.bearerToken()) {
                OLD_ACCESS -> MobileHttpResponse(401, errorJson("clm_mobile_auth_failed"))
                OLD_REFRESH -> MobileHttpResponse(200, "not-json")
                else -> kotlin.error("Unexpected bearer token")
            }
        }

        assertKeptForRetry(apiFailure { client.profile() }, store, original, signingKey)
    }

    @Test
    fun `refresh response for another device is never stored`() = runBlocking {
        val original = oldSession()
        val store = FakeSessionStore(original)
        val signingKey = RecordingSigningKey()
        val client = client(store, signingKey) { request ->
            when (request.bearerToken()) {
                OLD_ACCESS -> MobileHttpResponse(401, errorJson("clm_mobile_auth_failed"))
                OLD_REFRESH -> MobileHttpResponse(
                    200,
                    refreshedCredentials(deviceId = "different-device"),
                )
                else -> kotlin.error("Unexpected bearer token")
            }
        }

        assertKeptForRetry(apiFailure { client.profile() }, store, original, signingKey)
        assertEquals("device-1", store.session?.deviceId)
    }

    @Test
    fun `refresh request is not sent unless its durable journal write succeeds`() = runBlocking {
        val original = oldSession()
        val store = FakeSessionStore(original, failMarkRefresh = true)
        val refreshRequests = AtomicInteger()
        val client = client(store) { request ->
            when (request.bearerToken()) {
                OLD_ACCESS -> MobileHttpResponse(401, errorJson("clm_mobile_auth_failed"))
                OLD_REFRESH -> {
                    refreshRequests.incrementAndGet()
                    MobileHttpResponse(200, refreshedCredentials())
                }
                else -> kotlin.error("Unexpected bearer token")
            }
        }

        val failure = try {
            client.profile()
            throw AssertionError("Expected journal failure")
        } catch (error: IllegalStateException) {
            error
        }

        assertEquals("durable refresh journal failed", failure.message)
        assertEquals(0, refreshRequests.get())
        assertSame(original, store.session)
        assertTrue(!store.refreshInProgress)
        assertTrue(store.clearDeleteKey.isEmpty())
    }

    @Test
    fun `signing key reset is attempted when encrypted session clearing fails`() = runBlocking {
        val store = FakeSessionStore(oldSession(), failClear = true)
        val signingKey = RecordingSigningKey()
        val client = client(store, signingKey) { request ->
            when (request.bearerToken()) {
                OLD_ACCESS -> MobileHttpResponse(401, errorJson("clm_mobile_auth_failed"))
                // WordPress refused the renewal, so the connection must go.
                OLD_REFRESH -> MobileHttpResponse(401, errorJson("clm_mobile_auth_failed"))
                else -> kotlin.error("Unexpected bearer token")
            }
        }

        val failure = apiFailure { client.profile() }

        assertEquals(401, failure.status)
        assertEquals(listOf(true), store.clearDeleteKey)
        assertEquals(1, signingKey.resetCount)
    }

    @Test
    fun `failed durable save keeps the previous login for a recovery retry`() = runBlocking {
        val original = oldSession()
        val store = FakeSessionStore(original, failSaveForAccessToken = NEW_ACCESS)
        val signingKey = RecordingSigningKey()
        val client = client(store, signingKey) { request ->
            when (request.bearerToken()) {
                OLD_ACCESS -> MobileHttpResponse(401, errorJson("clm_mobile_auth_failed"))
                OLD_REFRESH -> MobileHttpResponse(200, refreshedCredentials())
                else -> kotlin.error("Unexpected bearer token")
            }
        }

        // WordPress renewed, but the phone could not keep the new login (an
        // administrator phone that locked, say). Its previous token still
        // recovers because the new login was never used.
        assertKeptForRetry(apiFailure { client.profile() }, store, original, signingKey)
    }

    @Test
    fun `the slow Keystore signing never runs on the calling thread`() = runBlocking {
        // runBlocking stands in for the main thread: a Keystore call on it froze the app's spinner.
        val caller = Thread.currentThread()
        val signedOn = mutableListOf<Thread>()
        val signingKey = object : MobileSigningKey {
            override fun publicKeyBase64(mode: DeviceMode): String = "unused"

            override fun sign(bytes: ByteArray, mode: DeviceMode): ByteArray {
                synchronized(signedOn) { signedOn += Thread.currentThread() }
                return ByteArray(64) { bytes.size.toByte() }
            }

            override fun reset() = Unit
        }
        val client = client(FakeSessionStore(currentSession()), signingKey = signingKey) { MobileHttpResponse(200, profile()) }

        client.profile()

        assertEquals(1, signedOn.size)
        assertTrue(signedOn.none { it == caller })
    }

    @Test
    fun `a request the hosting provider refused is sent again unchanged after a pause`() = runBlocking {
        val store = FakeSessionStore(currentSession())
        val sent = mutableListOf<MobileHttpRequest>()
        val pauses = mutableListOf<Int>()
        val client = client(store, pauses = pauses) { request ->
            sent += request
            if (sent.size <= 2) edgeRefusal() else MobileHttpResponse(200, profile())
        }

        client.profile()

        assertEquals(3, sent.size)
        assertEquals(listOf(1, 2), pauses)
        // The refused copies never reached WordPress, so the same nonce and signature stay valid.
        assertEquals(1, sent.map { it.headers }.distinct().size)
    }

    @Test
    fun `after three resends the hosting provider's refusal is reported`() = runBlocking {
        val store = FakeSessionStore(currentSession())
        val sent = AtomicInteger()
        val pauses = mutableListOf<Int>()
        val client = client(store, pauses = pauses) { sent.incrementAndGet(); edgeRefusal() }

        val failure = apiFailure { client.profile() }

        assertEquals(429, failure.status)
        assertEquals(4, sent.get())
        assertEquals(listOf(1, 2, 3), pauses)
    }

    @Test
    fun `the plugin's own rate limit is final and not resent`() = runBlocking {
        val store = FakeSessionStore(currentSession())
        val sent = AtomicInteger()
        val pauses = mutableListOf<Int>()
        val client = client(store, pauses = pauses) {
            sent.incrementAndGet()
            MobileHttpResponse(429, errorJson("clm_rate_limited"))
        }

        val failure = apiFailure { client.profile() }

        assertEquals(429, failure.status)
        assertEquals(1, sent.get())
        assertTrue(pauses.isEmpty())
    }

    @Test
    fun `a phone keeps at most four requests in flight`() = runBlocking {
        val store = FakeSessionStore(currentSession())
        val inFlight = AtomicInteger()
        val most = AtomicInteger()
        val client = client(store) {
            most.accumulateAndGet(inFlight.incrementAndGet(), ::maxOf)
            delay(40)
            inFlight.decrementAndGet()
            MobileHttpResponse(200, profile())
        }

        coroutineScope { List(10) { async(Dispatchers.Default) { client.profile() } }.awaitAll() }

        assertEquals(MobileApiClient.MAX_PARALLEL_REQUESTS, most.get())
    }

    @Test
    fun `rate limited refresh remains retryable without discarding credentials`() = runBlocking {
        val original = oldSession()
        val store = FakeSessionStore(original)
        val client = client(store) { request ->
            when (request.bearerToken()) {
                OLD_ACCESS -> MobileHttpResponse(401, errorJson("clm_mobile_auth_failed"))
                OLD_REFRESH -> MobileHttpResponse(429, errorJson("clm_rate_limited"))
                else -> kotlin.error("Unexpected bearer token")
            }
        }

        val failure = apiFailure { client.profile() }

        assertEquals(429, failure.status)
        assertTrue(failure.userMessage.startsWith("Too many requests in a short time"))
        assertSame(original, store.session)
        assertTrue(store.clearDeleteKey.isEmpty())
        assertEquals(listOf("begin", "cancel"), store.refreshJournalEvents)
        assertTrue(!store.refreshInProgress)
    }

    @Test
    fun `server-proven non-rotating refresh failure keeps the credential retryable`() = runBlocking {
        val original = oldSession()
        val store = FakeSessionStore(original)
        val client = client(store) { request ->
            when (request.bearerToken()) {
                OLD_ACCESS -> MobileHttpResponse(401, errorJson("clm_mobile_auth_failed"))
                OLD_REFRESH -> MobileHttpResponse(
                    503,
                    errorJson("clm_mobile_refresh_not_rotated"),
                )
                else -> kotlin.error("Unexpected bearer token")
            }
        }

        val failure = apiFailure { client.profile() }

        assertEquals(503, failure.status)
        assertSame(original, store.session)
        assertTrue(store.clearDeleteKey.isEmpty())
        assertEquals(listOf("begin", "cancel"), store.refreshJournalEvents)
        assertTrue(!store.refreshInProgress)
    }

    @Test
    fun `device locking before refresh transport preserves credentials and clears journal`() = runBlocking {
        val original = oldSession()
        val store = FakeSessionStore(original)
        val signingKey = LockOnSecondSignKey()
        val transportCalls = AtomicInteger()
        val client = client(store, signingKey) { request ->
            transportCalls.incrementAndGet()
            assertEquals(OLD_ACCESS, request.bearerToken())
            MobileHttpResponse(401, errorJson("clm_mobile_auth_failed"))
        }
        // AppViewModel loads this metadata while the administrator app starts.
        assertSame(original, client.currentSession())

        val failure = try {
            client.profile()
            throw AssertionError("Expected the locked signing key to stop refresh")
        } catch (error: CredentialDeviceLockedException) {
            error
        }

        assertTrue(failure.message.orEmpty().contains("Unlock"))
        assertEquals(1, transportCalls.get())
        assertSame(original, store.session)
        assertTrue(store.clearDeleteKey.isEmpty())
        assertEquals(listOf("begin", "cancel"), store.refreshJournalEvents)
        assertTrue(!store.refreshInProgress)
        assertEquals(0, signingKey.resetCount)

        // If encrypted storage is also temporarily locked, UI state can retain
        // the already-loaded connection without treating it as corruption.
        store.loadFailure = CredentialDeviceLockedException()
        assertSame(original, client.currentSession())
    }

    @Test
    fun `late refresh response cannot resurrect a disconnected session`() = runBlocking {
        val store = FakeSessionStore(oldSession())
        val signingKey = RecordingSigningKey()
        val refreshStarted = CompletableDeferred<Unit>()
        val releaseRefresh = CompletableDeferred<Unit>()
        val client = client(store, signingKey) { request ->
            when {
                request.url.endsWith("/me") -> {
                    MobileHttpResponse(401, errorJson("clm_mobile_auth_failed"))
                }
                request.url.endsWith("/token/refresh") -> {
                    refreshStarted.complete(Unit)
                    releaseRefresh.await()
                    MobileHttpResponse(200, refreshedCredentials())
                }
                request.url.endsWith("/disconnect") ->
                    MobileHttpResponse(200, """{"success":true}""")
                else -> kotlin.error("Unexpected request: ${request.url}")
            }
        }
        val staleRequest = async { runCatching { client.profile() } }
        refreshStarted.await()

        client.disconnect()
        assertNull(store.session)
        releaseRefresh.complete(Unit)

        val failure = staleRequest.await().exceptionOrNull() as? ApiException
            ?: throw AssertionError("Expected the stale refresh to be rejected")
        assertEquals("local_session_changed", failure.code)
        assertNull(store.session)
        assertEquals(listOf(true), store.clearDeleteKey)
        assertEquals(1, signingKey.resetCount)
    }

    @Test
    fun `late refresh response cannot overwrite a newly paired session`() = runBlocking {
        val store = FakeSessionStore(oldSession())
        val signingKey = RecordingSigningKey()
        val refreshStarted = CompletableDeferred<Unit>()
        val releaseRefresh = CompletableDeferred<Unit>()
        val replacement = oldSession().copy(
            deviceId = "device-2",
            accessToken = REPLACEMENT_ACCESS,
            refreshToken = REPLACEMENT_REFRESH,
        )
        val client = client(store, signingKey) { request ->
            when {
                request.url.endsWith("/me") -> {
                    MobileHttpResponse(401, errorJson("clm_mobile_auth_failed"))
                }
                request.url.endsWith("/token/refresh") -> {
                    refreshStarted.complete(Unit)
                    releaseRefresh.await()
                    MobileHttpResponse(200, refreshedCredentials())
                }
                request.url.endsWith("/pair") -> {
                    MobileHttpResponse(201, credentials(replacement))
                }
                else -> kotlin.error("Unexpected request: ${request.url}")
            }
        }
        val staleRequest = async { runCatching { client.profile() } }
        refreshStarted.await()

        client.clearLocalConnection()
        val paired = client.pair(
            PairingDetails(
                server = replacement.server,
                pairingCode = "p".repeat(43),
                mode = replacement.mode,
            ),
            deviceName = "Replacement phone",
            appVersion = "0.3.0",
        )
        assertEquals(replacement, paired)
        releaseRefresh.complete(Unit)

        val failure = staleRequest.await().exceptionOrNull() as? ApiException
            ?: throw AssertionError("Expected the stale refresh to be rejected")
        assertEquals("local_session_changed", failure.code)
        assertEquals(replacement, store.session)
        assertEquals(replacement, client.currentSession())
        assertEquals(listOf(true), store.clearDeleteKey)
        assertEquals(1, signingKey.resetCount)
    }

    @Test
    fun `late ordinary response cannot cross into a newly paired session`() = runBlocking {
        val store = FakeSessionStore(oldSession())
        val signingKey = RecordingSigningKey()
        val requestStarted = CompletableDeferred<Unit>()
        val releaseResponse = CompletableDeferred<Unit>()
        val replacement = oldSession().copy(
            deviceId = "device-2",
            accessToken = REPLACEMENT_ACCESS,
            refreshToken = REPLACEMENT_REFRESH,
        )
        val client = client(store, signingKey) { request ->
            when {
                request.url.endsWith("/me") -> {
                    requestStarted.complete(Unit)
                    releaseResponse.await()
                    MobileHttpResponse(200, profile())
                }
                request.url.endsWith("/pair") -> {
                    MobileHttpResponse(201, credentials(replacement))
                }
                else -> kotlin.error("Unexpected request: ${request.url}")
            }
        }
        val staleRequest = async { runCatching { client.profile() } }
        requestStarted.await()

        client.clearLocalConnection()
        client.pair(
            PairingDetails(
                server = replacement.server,
                pairingCode = "p".repeat(43),
                mode = replacement.mode,
            ),
            deviceName = "Replacement phone",
            appVersion = "0.3.0",
        )
        releaseResponse.complete(Unit)

        val failure = staleRequest.await().exceptionOrNull() as? ApiException
            ?: throw AssertionError("Expected the stale response to be rejected")
        assertEquals("local_session_changed", failure.code)
        assertEquals(replacement, store.session)
        assertEquals(replacement, client.currentSession())
        assertEquals(1, signingKey.resetCount)
    }

    @Test
    fun `late disconnect cannot erase a newly paired session or key`() = runBlocking {
        val store = FakeSessionStore(oldSession())
        val signingKey = RecordingSigningKey()
        val disconnectStarted = CompletableDeferred<Unit>()
        val releaseDisconnect = CompletableDeferred<Unit>()
        val replacement = oldSession().copy(
            deviceId = "device-2",
            accessToken = REPLACEMENT_ACCESS,
            refreshToken = REPLACEMENT_REFRESH,
        )
        val client = client(store, signingKey) { request ->
            when {
                request.url.endsWith("/disconnect") -> {
                    disconnectStarted.complete(Unit)
                    releaseDisconnect.await()
                    MobileHttpResponse(200, """{"success":true}""")
                }
                request.url.endsWith("/pair") -> {
                    MobileHttpResponse(201, credentials(replacement))
                }
                else -> kotlin.error("Unexpected request: ${request.url}")
            }
        }
        val staleDisconnect = async { runCatching { client.disconnect() } }
        disconnectStarted.await()

        client.clearLocalConnection()
        client.pair(
            PairingDetails(
                server = replacement.server,
                pairingCode = "p".repeat(43),
                mode = replacement.mode,
            ),
            deviceName = "Replacement phone",
            appVersion = "0.3.0",
        )
        releaseDisconnect.complete(Unit)

        val failure = staleDisconnect.await().exceptionOrNull() as? ApiException
            ?: throw AssertionError("Expected the stale disconnect to be rejected")
        assertEquals("local_session_changed", failure.code)
        assertEquals(replacement, store.session)
        assertEquals(replacement, client.currentSession())
        assertEquals(listOf(true), store.clearDeleteKey)
        assertEquals(1, signingKey.resetCount)
    }

    @Test
    fun `disconnect cannot switch from its captured owner to a replacement session`() = runBlocking {
        val store = FakeSessionStore(oldSession())
        val signingKey = RecordingSigningKey()
        val replacement = oldSession().copy(
            deviceId = "device-2",
            accessToken = REPLACEMENT_ACCESS,
            refreshToken = REPLACEMENT_REFRESH,
        )
        val networkRequests = mutableListOf<MobileHttpRequest>()
        val client = client(store, signingKey) { request ->
            networkRequests += request
            MobileHttpResponse(200, "{}")
        }
        store.afterNextOwnerEpochRead = {
            store.clear(deleteKey = true)
            signingKey.reset()
            store.save(replacement)
        }

        val failure = apiFailure { client.disconnect() }

        assertEquals("local_session_changed", failure.code)
        assertTrue(networkRequests.isEmpty())
        assertEquals(replacement, store.session)
        assertEquals(replacement, client.currentSession())
        assertEquals(listOf(true), store.clearDeleteKey)
        assertEquals(1, signingKey.resetCount)
    }

    @Test
    fun `disconnect snapshots its owner before pairing can start`() = runBlocking {
        val store = FakeSessionStore(oldSession())
        val signingKey = RecordingSigningKey()
        val ownerReadStarted = CompletableDeferred<Unit>()
        val releaseOwnerRead = CompletableDeferred<Unit>()
        val pairCallStarted = CompletableDeferred<Unit>()
        val pairNetworkStarted = CompletableDeferred<Unit>()
        val releasePairResponse = CompletableDeferred<Unit>()
        val replacement = oldSession().copy(
            deviceId = "device-2",
            accessToken = REPLACEMENT_ACCESS,
            refreshToken = REPLACEMENT_REFRESH,
        )
        store.beforeNextOwnerEpochRead = {
            ownerReadStarted.complete(Unit)
            runBlocking { releaseOwnerRead.await() }
        }
        val client = client(store, signingKey) { request ->
            when {
                request.url.endsWith("/pair") -> {
                    pairNetworkStarted.complete(Unit)
                    releasePairResponse.await()
                    MobileHttpResponse(201, credentials(replacement))
                }
                request.url.endsWith("/disconnect") -> {
                    assertEquals(OLD_ACCESS, request.bearerToken())
                    MobileHttpResponse(200, """{"success":true}""")
                }
                else -> kotlin.error("Unexpected request: ${request.url}")
            }
        }
        val disconnect = async(Dispatchers.Default) {
            runCatching { client.disconnect() }
        }
        ownerReadStarted.await()
        val pairing = async(Dispatchers.Default) {
            pairCallStarted.complete(Unit)
            runCatching {
                client.pair(
                    PairingDetails(
                        server = replacement.server,
                        pairingCode = "p".repeat(43),
                        mode = replacement.mode,
                    ),
                    deviceName = "Replacement phone",
                    appVersion = "0.3.0",
                )
            }
        }
        pairCallStarted.await()

        val prematurePairing = withTimeoutOrNull(200) {
            pairNetworkStarted.await()
        }
        releaseOwnerRead.complete(Unit)
        assertNull(prematurePairing)

        pairNetworkStarted.await()
        val disconnectResult = disconnect.await()
        disconnectResult.exceptionOrNull()?.let { error ->
            assertEquals("local_session_changed", (error as? ApiException)?.code)
        }
        releasePairResponse.complete(Unit)
        assertEquals(replacement, pairing.await().getOrThrow())

        assertEquals(replacement, store.session)
        assertEquals(replacement, client.currentSession())
        assertTrue(store.clearDeleteKey.size <= 1)
        assertTrue(signingKey.resetCount <= 1)
    }

    @Test
    fun `cleanup cannot delete a provisional key while pairing is in flight`() = runBlocking {
        val store = FakeSessionStore(null)
        val signingKey = RecordingSigningKey()
        val pairStarted = CompletableDeferred<Unit>()
        val releasePair = CompletableDeferred<Unit>()
        val networkCalls = AtomicInteger()
        val pairedSession = oldSession()
        val client = client(store, signingKey) { request ->
            assertTrue(request.url.endsWith("/pair"))
            networkCalls.incrementAndGet()
            pairStarted.complete(Unit)
            releasePair.await()
            MobileHttpResponse(201, credentials(pairedSession))
        }
        val pairing = async {
            client.pair(
                PairingDetails(
                    server = pairedSession.server,
                    pairingCode = "p".repeat(43),
                    mode = pairedSession.mode,
                ),
                deviceName = "Participant phone",
                appVersion = "0.3.0",
            )
        }
        pairStarted.await()

        val clearFailure = try {
            client.clearLocalConnection()
            throw AssertionError("Expected in-flight pairing to reject cleanup")
        } catch (error: ApiException) {
            error
        }
        val disconnectFailure = apiFailure { client.disconnect() }
        val authenticatedFailure = apiFailure { client.profile() }
        assertEquals("local_pairing_in_progress", clearFailure.code)
        assertEquals("local_pairing_in_progress", disconnectFailure.code)
        assertEquals("local_session_missing", authenticatedFailure.code)
        assertNull(store.session)
        assertTrue(store.clearDeleteKey.isEmpty())
        assertEquals(0, signingKey.resetCount)

        releasePair.complete(Unit)

        assertEquals(pairedSession, pairing.await())
        assertEquals(pairedSession, store.session)
        assertEquals(1, networkCalls.get())
        assertEquals(0, signingKey.resetCount)
    }

    @Test
    fun `a failed pairing during an unconfirmed renewal keeps the existing connection`() = runBlocking {
        val store = FakeSessionStore(oldSession())
        val signingKey = RecordingSigningKey()
        val refreshStarted = CompletableDeferred<Unit>()
        val releaseRefresh = CompletableDeferred<Unit>()
        val pairStarted = CompletableDeferred<Unit>()
        val releasePair = CompletableDeferred<Unit>()
        val authenticatedCalls = AtomicInteger()
        val client = client(store, signingKey) { request ->
            when {
                request.url.endsWith("/pair") -> {
                    pairStarted.complete(Unit)
                    releasePair.await()
                    MobileHttpResponse(401, errorJson("clm_invalid_pairing"))
                }
                request.url.endsWith("/me") -> {
                    authenticatedCalls.incrementAndGet()
                    MobileHttpResponse(401, errorJson("clm_mobile_auth_failed"))
                }
                request.url.endsWith("/token/refresh") -> {
                    authenticatedCalls.incrementAndGet()
                    refreshStarted.complete(Unit)
                    releaseRefresh.await()
                    throw IOException("refresh response was lost")
                }
                else -> kotlin.error("Unexpected request: ${request.url}")
            }
        }
        val refresh = async { runCatching { client.profile() } }
        refreshStarted.await()
        val pairing = async {
            runCatching {
                client.pair(
                    PairingDetails(
                        server = oldSession().server,
                        pairingCode = "p".repeat(43),
                        mode = DeviceMode.PARTICIPANT,
                    ),
                    deviceName = "Participant phone",
                    appVersion = "0.3.0",
                )
            }
        }
        pairStarted.await()
        releaseRefresh.complete(Unit)

        val refreshFailure = refresh.await().exceptionOrNull() as? ApiException
            ?: throw AssertionError("Expected the ambiguous refresh to fail")
        assertEquals(REFRESH_UNCONFIRMED_CODE, refreshFailure.code)
        assertTrue(store.refreshInProgress)

        val duringPairing = apiFailure { client.profile() }
        assertEquals("local_pairing_in_progress", duringPairing.code)
        assertEquals(2, authenticatedCalls.get())

        releasePair.complete(Unit)

        val pairFailure = pairing.await().exceptionOrNull() as? ApiException
            ?: throw AssertionError("Expected pairing to fail")
        assertEquals("clm_invalid_pairing", pairFailure.code)
        // The failed pairing leaves the existing connection, still due a retry.
        assertEquals(OLD_REFRESH, store.session?.refreshToken)
        assertTrue(store.refreshInProgress)
        assertTrue(store.clearDeleteKey.isEmpty())
    }

    @Test
    fun `binary 401 auth failure refreshes once, retries, and zeroes the discarded error bytes`() = runBlocking {
        val store = FakeSessionStore(oldSession())
        val refreshes = AtomicInteger()
        val discardedAuthError = errorJson("clm_mobile_auth_failed").toByteArray()
        val pdfBytes = "%PDF-1.7\n1 0 obj\n<<>>\nendobj\ntrailer\n%%EOF\n".toByteArray(Charsets.US_ASCII)
        val client = MobileApiClient(
            sessionStore = store,
            keyManager = FakeSigningKey,
            transport = { request ->
                when (request.bearerToken()) {
                    OLD_REFRESH -> {
                        refreshes.incrementAndGet()
                        MobileHttpResponse(200, refreshedCredentials())
                    }
                    else -> kotlin.error("Unexpected JSON bearer token")
                }
            },
            binaryTransport = { request ->
                when (request.bearerToken()) {
                    OLD_ACCESS -> MobileBinaryHttpResponse(401, discardedAuthError, "application/json")
                    NEW_ACCESS -> MobileBinaryHttpResponse(200, pdfBytes.copyOf(), "application/pdf")
                    else -> kotlin.error("Unexpected binary bearer token")
                }
            },
        )

        val report = client.fieldServiceReportPdf(month = 9, year = 2026, groupId = null)
        try {
            assertEquals(1, refreshes.get())
            assertTrue(discardedAuthError.all { it == 0.toByte() })
            assertTrue(report.bytes.contentEquals(pdfBytes))
            assertEquals(NEW_REFRESH, store.session?.refreshToken)
        } finally {
            report.bytes.fill(0)
        }
    }

    @Test
    fun `binary response rejects a session ownership change and zeroes the discarded bytes`() = runBlocking {
        val store = FakeSessionStore(oldSession())
        val responseBody = "%PDF-1.7\n1 0 obj\n<<>>\nendobj\ntrailer\n%%EOF\n".toByteArray(Charsets.US_ASCII)
        val client = MobileApiClient(
            sessionStore = store,
            keyManager = FakeSigningKey,
            transport = { kotlin.error("JSON transport must not run during binary ownership test") },
            binaryTransport = {
                store.save(
                    oldSession().copy(
                        deviceId = "device-2",
                        accessToken = REPLACEMENT_ACCESS,
                        refreshToken = REPLACEMENT_REFRESH,
                    ),
                )
                MobileBinaryHttpResponse(200, responseBody, "application/pdf")
            },
        )

        val failure = apiFailure { client.fieldServiceReportPdf(month = 9, year = 2026, groupId = null) }

        assertEquals(409, failure.status)
        assertEquals("local_session_changed", failure.code)
        assertTrue(responseBody.all { it == 0.toByte() })
    }

    /** The renewal's outcome is unknown: nothing is erased and the next renewal retries. */
    private fun assertKeptForRetry(
        failure: ApiException,
        store: FakeSessionStore,
        original: MobileSession,
        signingKey: RecordingSigningKey,
    ) {
        assertEquals(REFRESH_UNCONFIRMED_CODE, failure.code)
        assertSame(original, store.session)
        assertTrue(store.refreshInProgress)
        assertTrue(store.clearDeleteKey.isEmpty())
        assertEquals(0, signingKey.resetCount)
        assertNull(store.recoveryRequired)
    }

    private fun client(
        store: MobileSessionStore,
        signingKey: MobileSigningKey = FakeSigningKey,
        pauses: MutableList<Int> = mutableListOf(),
        nowMillis: () -> Long = System::currentTimeMillis,
        transport: MobileTransport,
    ): MobileApiClient = MobileApiClient(
        sessionStore = store,
        keyManager = signingKey,
        transport = transport,
        edgeRefusalPause = { attempt -> synchronized(pauses) { pauses += attempt } },
        nowMillis = nowMillis,
    )

    /** WordPress.com's own refusal page, sent before WordPress runs. */
    private fun edgeRefusal() = MobileHttpResponse(429, "<!DOCTYPE html><title>429 Too Many Requests</title>")

    private suspend fun apiFailure(block: suspend () -> Unit): ApiException = try {
        block()
        throw AssertionError("Expected ApiException")
    } catch (error: ApiException) {
        error
    }

    /** A session whose access token is still good, so no renewal runs first. */
    private fun currentSession() = oldSession().copy(accessToken = NEW_ACCESS, accessExpiresAt = "2999-01-01 00:00:00")

    private fun oldSession() = MobileSession(
        server = "https://example.org/wp-json/clm-mobile/v1",
        deviceId = "device-1",
        mode = DeviceMode.PARTICIPANT,
        scopes = listOf("schedule:read", "assignments:self"),
        accessToken = OLD_ACCESS,
        accessExpiresAt = "2030-01-01 00:15:00",
        refreshToken = OLD_REFRESH,
        refreshExpiresAt = "2030-01-31 00:00:00",
    )

    private fun refreshedCredentials(deviceId: String = "device-1"): String = """
        {
          "deviceId":"$deviceId",
          "mode":"participant",
          "scopes":["schedule:read","assignments:self"],
          "accessToken":"$NEW_ACCESS",
          "accessExpiresAt":"2030-01-01 00:30:00",
          "refreshToken":"$NEW_REFRESH",
          "refreshExpiresAt":"2030-01-31 00:15:00"
        }
    """.trimIndent()

    private fun credentials(session: MobileSession): String = """
        {
          "deviceId":"${session.deviceId}",
          "mode":"${session.mode.wireValue}",
          "scopes":["schedule:read","assignments:self"],
          "accessToken":"${session.accessToken}",
          "accessExpiresAt":"${session.accessExpiresAt}",
          "refreshToken":"${session.refreshToken}",
          "refreshExpiresAt":"${session.refreshExpiresAt}"
        }
    """.trimIndent()

    private fun profile(): String = """
        {
          "deviceId":"device-1",
          "mode":"participant",
          "scopes":["schedule:read","assignments:self"],
          "participant":{"participantId":"participant-1","displayName":"Alex Example"},
          "accessExpiresAt":"2030-01-01 00:30:00",
          "refreshExpiresAt":"2030-01-31 00:15:00"
        }
    """.trimIndent()

    private fun errorJson(code: String): String = """{"code":"$code","message":"Request failed"}"""

    private fun MobileHttpRequest.bearerToken(): String =
        requireNotNull(headers["Authorization"]).removePrefix("Bearer ")

    private class FakeSessionStore(
        var session: MobileSession?,
        private val failSaveForAccessToken: String? = null,
        private val failClear: Boolean = false,
        private val failMarkRefresh: Boolean = false,
        private val failRecoveryMark: Boolean = false,
    ) : MobileSessionStore {
        private var ownerEpoch: Long = if (session == null) 0L else 1L
        private var invalidated: Boolean = false
        val clearDeleteKey = mutableListOf<Boolean>()
        val refreshJournalEvents = mutableListOf<String>()
        var loadFailure: Exception? = null
        @Volatile
        var beforeNextOwnerEpochRead: (() -> Unit)? = null
        var afterNextOwnerEpochRead: (() -> Unit)? = null
        var refreshInProgress: Boolean = false
            private set
        var recoveryRequired: MobileRecoveryReason? = null
            private set

        @Synchronized
        override fun save(session: MobileSession) {
            if (session.accessToken == failSaveForAccessToken) kotlin.error("durable save failed")
            ownerEpoch += 1L
            this.session = session
            invalidated = false
            refreshInProgress = false
            refreshJournalEvents += "save"
            recoveryRequired = null
        }

        @Synchronized
        override fun load(): MobileSession? {
            loadFailure?.let { throw it }
            return if (invalidated) null else session
        }

        @Synchronized
        override fun loadWithOwnership(): MobileSessionOwnership? =
            load()?.let { MobileSessionOwnership(it, ownerEpoch) }

        override fun currentOwnerEpoch(): Long? {
            val beforeHook = synchronized(this) {
                beforeNextOwnerEpochRead.also {
                    beforeNextOwnerEpochRead = null
                }
            }
            beforeHook?.invoke()
            return synchronized(this) {
                val epoch = ownerEpoch.takeIf { !invalidated && session != null }
                val afterHook = afterNextOwnerEpochRead
                afterNextOwnerEpochRead = null
                afterHook?.invoke()
                epoch
            }
        }

        @Synchronized
        override fun replaceIfOwned(
            ownership: MobileSessionOwnership,
            session: MobileSession,
        ): Boolean {
            if (!exactOwnershipMatches(ownership)) return false
            if (session.accessToken == failSaveForAccessToken) kotlin.error("durable save failed")
            this.session = session
            refreshInProgress = false
            refreshJournalEvents += "save"
            return true
        }

        @Synchronized
        override fun clear(deleteKey: Boolean) {
            clearDeleteKey += deleteKey
            ownerEpoch += 1L
            invalidated = true
            refreshInProgress = false
            if (failClear) kotlin.error("encrypted session clear failed")
            session = null
        }

        @Synchronized
        override fun clearIfOwned(
            ownership: MobileSessionOwnership,
            deleteKey: Boolean,
        ): OwnedSessionClearResult {
            if (!ownerEpochMatches(ownership)) {
                return OwnedSessionClearResult(ownershipMatched = false)
            }
            val failure = runCatching { clear(deleteKey) }.exceptionOrNull()
            return OwnedSessionClearResult(
                ownershipMatched = true,
                failure = failure,
            )
        }

        @Synchronized
        override fun hasRefreshInProgress(): Boolean = refreshInProgress

        @Synchronized
        override fun recoveryRequiredReason(): MobileRecoveryReason? =
            recoveryRequired

        @Synchronized
        override fun markRecoveryRequired(reason: MobileRecoveryReason): Boolean {
            if (failRecoveryMark) error("recovery tombstone write failed")
            recoveryRequired = reason
            return true
        }

        @Synchronized
        override fun markRecoveryRequiredIfOwned(
            ownership: MobileSessionOwnership,
            reason: MobileRecoveryReason,
        ): Boolean {
            if (!ownerEpochMatches(ownership)) return false
            if (failRecoveryMark) error("recovery tombstone write failed")
            recoveryRequired = reason
            return true
        }

        @Synchronized
        override fun clearRecoveryRequired(reason: MobileRecoveryReason): Boolean {
            if (recoveryRequired != reason) return false
            recoveryRequired = null
            return true
        }

        @Synchronized
        override fun markRefreshStarted(
            ownership: MobileSessionOwnership,
        ): Boolean {
            if (!exactOwnershipMatches(ownership)) return false
            if (failMarkRefresh) error("durable refresh journal failed")
            refreshInProgress = true
            refreshJournalEvents += "begin"
            return true
        }

        @Synchronized
        override fun cancelRefresh(
            ownership: MobileSessionOwnership,
        ): Boolean {
            if (!ownerEpochMatches(ownership)) return false
            refreshInProgress = false
            refreshJournalEvents += "cancel"
            return true
        }

        private fun ownerEpochMatches(ownership: MobileSessionOwnership): Boolean =
            !invalidated && session != null && ownerEpoch == ownership.epoch

        private fun exactOwnershipMatches(ownership: MobileSessionOwnership): Boolean =
            ownerEpochMatches(ownership) && session == ownership.session
    }

    private object FakeSigningKey : MobileSigningKey {
        override fun publicKeyBase64(mode: DeviceMode): String = "unused"

        override fun sign(bytes: ByteArray, mode: DeviceMode): ByteArray =
            ByteArray(64) { bytes.size.toByte() }

        override fun reset() = Unit
    }

    private class RecordingSigningKey : MobileSigningKey {
        var resetCount: Int = 0
            private set

        override fun publicKeyBase64(mode: DeviceMode): String = "unused"

        override fun sign(bytes: ByteArray, mode: DeviceMode): ByteArray =
            ByteArray(64) { bytes.size.toByte() }

        override fun reset() {
            resetCount += 1
        }
    }

    private class LockOnSecondSignKey : MobileSigningKey {
        private var signCount = 0
        var resetCount: Int = 0
            private set

        override fun publicKeyBase64(mode: DeviceMode): String = "unused"

        override fun sign(bytes: ByteArray, mode: DeviceMode): ByteArray {
            signCount += 1
            if (signCount == 2) throw CredentialDeviceLockedException()
            return ByteArray(64) { bytes.size.toByte() }
        }

        override fun reset() {
            resetCount += 1
        }
    }

    private companion object {
        /** 15 January 2027, before every expiry the sessions here carry. */
        const val PHONE_NOW = 1_800_000_000_000L
        const val OLD_ACCESS = "AAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAA"
        const val OLD_REFRESH = "BBBBBBBBBBBBBBBBBBBBBBBBBBBBBBBBBBBBBBBBBBB"
        const val NEW_ACCESS = "CCCCCCCCCCCCCCCCCCCCCCCCCCCCCCCCCCCCCCCCCCC"
        const val NEW_REFRESH = "DDDDDDDDDDDDDDDDDDDDDDDDDDDDDDDDDDDDDDDDDDD"
        const val REPLACEMENT_ACCESS = "GGGGGGGGGGGGGGGGGGGGGGGGGGGGGGGGGGGGGGGGGGG"
        const val REPLACEMENT_REFRESH = "HHHHHHHHHHHHHHHHHHHHHHHHHHHHHHHHHHHHHHHHHHH"
    }
}

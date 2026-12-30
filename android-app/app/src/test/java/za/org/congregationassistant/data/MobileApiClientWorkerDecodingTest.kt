package za.org.congregationassistant.data

import java.nio.file.Files
import java.nio.file.Path
import java.util.concurrent.Executors
import java.util.concurrent.atomic.AtomicBoolean
import java.util.concurrent.atomic.AtomicInteger
import kotlin.coroutines.CoroutineContext
import kotlinx.coroutines.CancellationException
import kotlinx.coroutines.CompletableDeferred
import kotlinx.coroutines.CoroutineDispatcher
import kotlinx.coroutines.Dispatchers
import kotlinx.coroutines.Runnable
import kotlinx.coroutines.asCoroutineDispatcher
import kotlinx.coroutines.async
import kotlinx.coroutines.launch
import kotlinx.coroutines.runBlocking
import org.json.JSONObject
import org.junit.Assert.assertEquals
import org.junit.Assert.assertFalse
import org.junit.Assert.assertNotEquals
import org.junit.Assert.assertTrue
import org.junit.Assert.fail
import org.junit.Test

class MobileApiClientWorkerDecodingTest {
    @Test
    fun `authenticated, paired raw-decoded, and unsigned endpoints all decode on injected worker dispatcher`() {
        val mainExecutor = Executors.newSingleThreadExecutor { runnable ->
            Thread(runnable, "test-caller-main")
        }
        val workerExecutor = Executors.newSingleThreadExecutor { runnable ->
            Thread(runnable, "test-decode-worker")
        }
        val mainDispatcher = mainExecutor.asCoroutineDispatcher()
        val trackingDecodeDispatcher = TrackingDispatcher(
            delegate = workerExecutor.asCoroutineDispatcher(),
            forbiddenThreadName = "test-caller-main",
            expectedThreadName = "test-decode-worker",
        )
        try {
            val scheduleBody = """{"from":"2026-07-01","to":"2026-07-31","weeks":[]}"""
            val assignmentsBody = """{"from":"2026-07-01","to":"2026-07-31","assignments":[]}"""
            val profileBody = """
                {
                  "deviceId": "dev-1",
                  "mode": "admin",
                  "scopes": ["schedule:read", "assignments:read", "reports:read", "messages:read", "inbox:read", "territory:read"],
                  "participant": {"participantId": "p1", "displayName": "Test Admin"},
                  "accessExpiresAt": "2030-01-01 00:15:00",
                  "refreshExpiresAt": "2030-01-31 00:00:00"
                }
            """.trimIndent()
            val territoryPortfolioBody = """{"contractVersion":1,"accessMode":"all","cards":[]}"""
            val fieldServiceBody = """{"month":7,"year":2026,"reports":[],"groups":[]}"""
            val messagesBody = """{"messages":[],"canSend":true,"version":"0123456789abcdef0123456789abcdef"}"""
            val messagesVersionBody = """{"version":"0123456789abcdef0123456789abcdef"}"""
            val inboxBody = """{"items":[],"unreadCount":0,"version":"0123456789abcdef0123456789abcdef"}"""
            val inboxVersionBody = """{"version":"0123456789abcdef0123456789abcdef"}"""
            val privacyAckBody = """{"acknowledged":true,"revision":2}"""
            val okBody = """{"success":true}"""

            val client = MobileApiClient(
                sessionStore = FakeSessionStore(testSession()),
                keyManager = FakeSigningKey,
                transport = { req ->
                    val path = req.url.substringBefore('?')
                    val body = when {
                        path.endsWith("/me") -> profileBody
                        path.endsWith("/schedule") -> scheduleBody
                        path.endsWith("/assignments") -> assignmentsBody
                        path.endsWith("/territory-cards") -> territoryPortfolioBody
                        path.endsWith("/field-service") -> fieldServiceBody
                        path.endsWith("/messages/version") -> messagesVersionBody
                        path.endsWith("/messages") -> messagesBody
                        path.endsWith("/inbox/version") -> inboxVersionBody
                        path.endsWith("/inbox") -> inboxBody
                        path.endsWith("/privacy-notice/acknowledgement") -> privacyAckBody
                        path.endsWith("/disconnect") -> okBody
                        else -> error("Unexpected request URL: ${req.url}")
                    }
                    MobileHttpResponse(200, body)
                },
                edgeRefusalPause = {},
                decodeDispatcher = trackingDecodeDispatcher,
            )

            runBlocking(mainDispatcher) {
                assertTrue(Thread.currentThread().name.startsWith("test-caller-main"))

                fun assertDecodedOnWorker(label: String, beforeCount: Int) {
                    assertEquals(
                        "$label should have executed JSON decoding on decodeDispatcher",
                        beforeCount + 1,
                        trackingDecodeDispatcher.dispatchCount.get(),
                    )
                    assertFalse(
                        "$label must never execute decode on calling main thread",
                        trackingDecodeDispatcher.ranOnForbiddenThread.get(),
                    )
                    assertTrue(
                        "$label must execute decode on expected worker thread",
                        trackingDecodeDispatcher.allRanOnExpectedThread.get(),
                    )
                    assertTrue(
                        "$label should resume on calling main thread (was ${Thread.currentThread().name})",
                        Thread.currentThread().name.startsWith("test-caller-main"),
                    )
                }

                var count = trackingDecodeDispatcher.dispatchCount.get()
                client.profile()
                assertDecodedOnWorker("profile()", count)

                count = trackingDecodeDispatcher.dispatchCount.get()
                val scheduleWithRaw = client.scheduleWithRaw("2026-07-01", "2026-07-31")
                assertEquals(scheduleBody, scheduleWithRaw.raw)
                assertTrue(scheduleWithRaw.value.weeks.isEmpty())
                assertDecodedOnWorker("scheduleWithRaw()", count)

                count = trackingDecodeDispatcher.dispatchCount.get()
                client.schedule("2026-07-01", "2026-07-31")
                assertDecodedOnWorker("schedule()", count)

                count = trackingDecodeDispatcher.dispatchCount.get()
                val ownAssignmentsWithRaw = client.ownAssignmentsWithRaw("2026-07-01", "2026-07-31")
                assertEquals(assignmentsBody, ownAssignmentsWithRaw.raw)
                assertTrue(ownAssignmentsWithRaw.value.assignments.isEmpty())
                assertDecodedOnWorker("ownAssignmentsWithRaw()", count)

                count = trackingDecodeDispatcher.dispatchCount.get()
                client.ownAssignments("2026-07-01", "2026-07-31")
                assertDecodedOnWorker("ownAssignments()", count)

                count = trackingDecodeDispatcher.dispatchCount.get()
                client.territoryPortfolio()
                assertDecodedOnWorker("territoryPortfolio()", count)

                count = trackingDecodeDispatcher.dispatchCount.get()
                client.fieldService(7, 2026)
                assertDecodedOnWorker("fieldService()", count)

                count = trackingDecodeDispatcher.dispatchCount.get()
                client.latestDueFieldService()
                assertDecodedOnWorker("latestDueFieldService()", count)

                count = trackingDecodeDispatcher.dispatchCount.get()
                client.messages()
                assertDecodedOnWorker("messages()", count)

                count = trackingDecodeDispatcher.dispatchCount.get()
                assertEquals(
                    "0123456789abcdef0123456789abcdef",
                    client.messagesVersion("https://example.org/wp-json/clm-mobile/v1"),
                )
                assertDecodedOnWorker("messagesVersion()", count)

                count = trackingDecodeDispatcher.dispatchCount.get()
                client.inbox()
                assertDecodedOnWorker("inbox()", count)

                count = trackingDecodeDispatcher.dispatchCount.get()
                assertEquals(
                    "0123456789abcdef0123456789abcdef",
                    client.inboxVersion(
                        "https://example.org/wp-json/clm-mobile/v1",
                        "a".repeat(64),
                    ),
                )
                assertDecodedOnWorker("inboxVersion()", count)

                count = trackingDecodeDispatcher.dispatchCount.get()
                assertEquals(PrivacyNoticeAnswer.ACKNOWLEDGED, client.acknowledgePrivacyNotice(2))
                assertDecodedOnWorker("acknowledgePrivacyNotice()", count)

                count = trackingDecodeDispatcher.dispatchCount.get()
                client.disconnect()
                assertDecodedOnWorker("disconnect()", count)
            }
        } finally {
            mainExecutor.shutdownNow()
            workerExecutor.shutdownNow()
        }
    }

    @Test
    fun `worker decoding preserves ApiException, IllegalArgumentException, and JSON_TOO_DEEP_MESSAGE`() {
        val workerExecutor = Executors.newSingleThreadExecutor { runnable ->
            Thread(runnable, "test-error-worker")
        }
        val trackingDecodeDispatcher = TrackingDispatcher(
            delegate = workerExecutor.asCoroutineDispatcher(),
            forbiddenThreadName = Thread.currentThread().name,
            expectedThreadName = "test-error-worker",
        )
        try {
            val deeplyNested = "[".repeat(MAX_JSON_NESTING + 5) + "]".repeat(MAX_JSON_NESTING + 5)

            // 1. Authenticated deeply-nested JSON throws IllegalArgumentException(JSON_TOO_DEEP_MESSAGE)
            val deepAuthClient = MobileApiClient(
                sessionStore = FakeSessionStore(testSession()),
                keyManager = FakeSigningKey,
                transport = { MobileHttpResponse(200, deeplyNested) },
                edgeRefusalPause = {},
                decodeDispatcher = trackingDecodeDispatcher,
            )
            runBlocking {
                try {
                    deepAuthClient.schedule("2026-07-01", "2026-07-31")
                    fail("Expected IllegalArgumentException for deeply nested authenticated JSON")
                } catch (error: IllegalArgumentException) {
                    assertEquals(JSON_TOO_DEEP_MESSAGE, error.message)
                }

                // 2. Unsigned deeply-nested JSON throws IllegalArgumentException(JSON_TOO_DEEP_MESSAGE)
                try {
                    deepAuthClient.messagesVersion("https://example.org/wp-json/clm-mobile/v1")
                    fail("Expected IllegalArgumentException for deeply nested unsigned JSON")
                } catch (error: IllegalArgumentException) {
                    assertEquals(JSON_TOO_DEEP_MESSAGE, error.message)
                }
            }

            // 3. HTTP error preserves ApiException status, code, and message on authenticated and unsigned calls
            val errorClient = MobileApiClient(
                sessionStore = FakeSessionStore(testSession()),
                keyManager = FakeSigningKey,
                transport = {
                    MobileHttpResponse(429, """{"code":"clm_rate_limited","message":"Slow down"}""")
                },
                edgeRefusalPause = {},
                decodeDispatcher = trackingDecodeDispatcher,
            )
            runBlocking {
                try {
                    errorClient.schedule("2026-07-01", "2026-07-31")
                    fail("Expected ApiException for HTTP 429")
                } catch (error: ApiException) {
                    assertEquals(429, error.status)
                    assertEquals("clm_rate_limited", error.code)
                    assertEquals("Slow down", error.message)
                }

                try {
                    errorClient.messagesVersion("https://example.org/wp-json/clm-mobile/v1")
                    fail("Expected ApiException for unsigned HTTP 429")
                } catch (error: ApiException) {
                    assertEquals(429, error.status)
                    assertEquals("clm_rate_limited", error.code)
                    assertEquals("Slow down", error.message)
                }
            }
        } finally {
            workerExecutor.shutdownNow()
        }
    }

    @Test
    fun `cancellation during HTTP transfer cancels cooperatively without running decode`() {
        val workerExecutor = Executors.newSingleThreadExecutor { runnable ->
            Thread(runnable, "test-cancel-worker")
        }
        val trackingDecodeDispatcher = TrackingDispatcher(
            delegate = workerExecutor.asCoroutineDispatcher(),
            forbiddenThreadName = Thread.currentThread().name,
            expectedThreadName = "test-cancel-worker",
        )
        try {
            val requestStarted = CompletableDeferred<Unit>()
            val releaseResponse = CompletableDeferred<Unit>()
            val client = MobileApiClient(
                sessionStore = FakeSessionStore(testSession()),
                keyManager = FakeSigningKey,
                transport = {
                    requestStarted.complete(Unit)
                    releaseResponse.await()
                    MobileHttpResponse(200, """{"weeks":[]}""")
                },
                edgeRefusalPause = {},
                decodeDispatcher = trackingDecodeDispatcher,
            )

            runBlocking {
                val job = async {
                    client.schedule("2026-07-01", "2026-07-31")
                }
                requestStarted.await()
                job.cancel()
                releaseResponse.complete(Unit)
                try {
                    job.await()
                    fail("Expected CancellationException")
                } catch (_: CancellationException) {
                    // Expected
                }
                assertEquals(
                    "Cancelled request must not dispatch JSON decoding",
                    0,
                    trackingDecodeDispatcher.dispatchCount.get(),
                )
            }
        } finally {
            workerExecutor.shutdownNow()
        }
    }

    /** The answers added for a publisher's own territory cards and for report reminders. */
    @Test
    fun `personal territory answers and report reminder settings decode on the worker dispatcher`() {
        val territories = JSONObject(
            Files.readString(findRepositoryFile("contracts/fixtures/mobile-personal-territories-v1.json")),
        )
        val reports = JSONObject(
            Files.readString(findRepositoryFile("contracts/fixtures/mobile-self-reports-v1.json")),
        )
        val reportsBody = JSONObject(reports.getJSONObject("overview").toString())
            .put("reminderSchedule", reports.getJSONObject("reminderSchedule"))
            .toString()
        val mainExecutor = Executors.newSingleThreadExecutor { runnable -> Thread(runnable, "test-caller-main") }
        val workerExecutor = Executors.newSingleThreadExecutor { runnable -> Thread(runnable, "test-decode-worker") }
        val decodeDispatcher = TrackingDispatcher(
            delegate = workerExecutor.asCoroutineDispatcher(),
            forbiddenThreadName = "test-caller-main",
            expectedThreadName = "test-decode-worker",
        )
        try {
            var listRevoked = false
            val client = MobileApiClient(
                sessionStore = FakeSessionStore(testSession()),
                keyManager = FakeSigningKey,
                transport = { req ->
                    val path = req.url.substringBefore('?')
                    when {
                        path.endsWith("/my-territories") && listRevoked ->
                            MobileHttpResponse(403, """{"code":"clm_forbidden","message":"No."}""")
                        path.endsWith("/my-territories") ->
                            MobileHttpResponse(200, territories.getJSONObject("list").toString())
                        path.endsWith("/my-territories/terr-1") ->
                            MobileHttpResponse(200, territories.getJSONObject("card").toString())
                        path.endsWith("/my-territories/terr-1/return") ->
                            MobileHttpResponse(200, territories.getJSONObject("returned").toString())
                        path.endsWith("/my-territories/requests") ->
                            MobileHttpResponse(200, territories.getJSONObject("requested").toString())
                        path.endsWith("/reports") -> MobileHttpResponse(200, reportsBody)
                        else -> error("Unexpected request URL: ${req.url}")
                    }
                },
                edgeRefusalPause = {},
                decodeDispatcher = decodeDispatcher,
            )
            runBlocking(mainExecutor.asCoroutineDispatcher()) {
                suspend fun <T> onWorker(label: String, call: suspend () -> T): T {
                    val before = decodeDispatcher.dispatchCount.get()
                    val value = call()
                    assertEquals("$label decodes once on the worker", before + 1, decodeDispatcher.dispatchCount.get())
                    assertFalse("$label decoded on the caller's thread", decodeDispatcher.ranOnForbiddenThread.get())
                    assertTrue("$label decoded off the worker", decodeDispatcher.allRanOnExpectedThread.get())
                    assertTrue("$label resumes on the caller", Thread.currentThread().name.startsWith("test-caller-main"))
                    return value
                }

                // Also the reload after a refused return or request: it is this same call.
                assertEquals("terr-1", onWorker("personalTerritories()") { client.personalTerritories() }.cards.single().territoryId)
                assertEquals("terr-1", onWorker("personalTerritoryCard()") { client.personalTerritoryCard("terr-1") }.territoryId)
                assertEquals(
                    "2030-04-10",
                    onWorker("returnPersonalTerritoryCard()") { client.returnPersonalTerritoryCard("terr-1", "2030-04-10") }.dateCompleted,
                )
                assertEquals("open", onWorker("requestPersonalTerritory()") { client.requestPersonalTerritory(null) }.status)
                val schedule = onWorker("selfReports()") { client.selfReports() }.reminderSchedule
                assertEquals(listOf(1, 8, 15), schedule?.days)
                assertEquals(19, schedule?.hour)

                // A refusal is still the server's own error, and nothing is decoded for it.
                listRevoked = true
                val before = decodeDispatcher.dispatchCount.get()
                try {
                    client.personalTerritories()
                    fail("A refused list must throw")
                } catch (error: ApiException) {
                    assertEquals(403, error.status)
                }
                assertEquals(before, decodeDispatcher.dispatchCount.get())
            }
        } finally {
            mainExecutor.shutdownNow()
            workerExecutor.shutdownNow()
        }
    }

    private fun findRepositoryFile(relativePath: String): Path {
        val start = Path.of(System.getProperty("user.dir")).toAbsolutePath()
        return generateSequence(start) { it.parent }
            .map { it.resolve(relativePath) }
            .firstOrNull(Files::isRegularFile)
            ?: error("Could not find repository file: $relativePath")
    }

    private class TrackingDispatcher(
        private val delegate: CoroutineDispatcher,
        private val forbiddenThreadName: String,
        private val expectedThreadName: String,
    ) : CoroutineDispatcher() {
        val dispatchCount = AtomicInteger(0)
        val ranOnForbiddenThread = AtomicBoolean(false)
        val allRanOnExpectedThread = AtomicBoolean(true)

        override fun dispatch(context: CoroutineContext, block: Runnable) {
            dispatchCount.incrementAndGet()
            delegate.dispatch(
                context,
                Runnable {
                    val name = Thread.currentThread().name
                    if (name.startsWith(forbiddenThreadName)) {
                        ranOnForbiddenThread.set(true)
                    }
                    if (!name.startsWith(expectedThreadName)) {
                        allRanOnExpectedThread.set(false)
                    }
                    block.run()
                },
            )
        }
    }

    private fun testSession(): MobileSession = MobileSession(
        server = "https://example.org/wp-json/clm-mobile/v1",
        deviceId = "dev-1",
        mode = DeviceMode.ADMIN,
        scopes = listOf(
            "schedule:read",
            "assignments:read",
            "reports:read",
            "messages:read",
            "inbox:read",
            "territory:read",
        ),
        accessToken = "access-token",
        accessExpiresAt = "2030-01-01 00:15:00",
        refreshToken = "refresh-token",
        refreshExpiresAt = "2030-01-31 00:00:00",
    )

    private class FakeSessionStore(private var session: MobileSession?) : MobileSessionStore {
        private var ownerEpoch: Long = if (session == null) 0L else 1L
        private var recoveryReason: MobileRecoveryReason? = null

        override fun save(session: MobileSession) {
            ownerEpoch += 1L
            this.session = session
            recoveryReason = null
        }

        override fun load(): MobileSession? = session

        override fun loadWithOwnership(): MobileSessionOwnership? =
            session?.let { MobileSessionOwnership(it, ownerEpoch) }

        override fun replaceIfOwned(
            ownership: MobileSessionOwnership,
            session: MobileSession,
        ): Boolean {
            if (ownership.epoch != ownerEpoch || ownership.session != this.session) return false
            this.session = session
            return true
        }

        override fun clear(deleteKey: Boolean) {
            ownerEpoch += 1L
            session = null
        }

        override fun clearIfOwned(
            ownership: MobileSessionOwnership,
            deleteKey: Boolean,
        ): OwnedSessionClearResult {
            if (ownership.epoch != ownerEpoch || session == null) {
                return OwnedSessionClearResult(ownershipMatched = false)
            }
            clear(deleteKey)
            return OwnedSessionClearResult(ownershipMatched = true)
        }

        override fun recoveryRequiredReason(): MobileRecoveryReason? = recoveryReason

        override fun markRecoveryRequired(reason: MobileRecoveryReason): Boolean {
            recoveryReason = reason
            return true
        }

        override fun clearRecoveryRequired(reason: MobileRecoveryReason): Boolean {
            if (recoveryReason != reason) return false
            recoveryReason = null
            return true
        }

        override fun markRefreshStarted(ownership: MobileSessionOwnership): Boolean =
            ownership.epoch == ownerEpoch && ownership.session == session

        override fun cancelRefresh(ownership: MobileSessionOwnership): Boolean =
            ownership.epoch == ownerEpoch && session != null
    }

    private object FakeSigningKey : MobileSigningKey {
        override fun publicKeyBase64(mode: DeviceMode): String = "unused"
        override fun sign(bytes: ByteArray, mode: DeviceMode): ByteArray = ByteArray(64)
        override fun reset() = Unit
    }
}

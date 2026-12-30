package za.org.congregationassistant.data

import java.nio.file.Files
import java.nio.file.Path
import org.json.JSONArray
import org.json.JSONObject
import org.junit.Assert.assertEquals
import org.junit.Assert.assertTrue

/**
 * What the field service meetings and shepherding contract tests share: the fixture, a
 * client whose requests are recorded, and checks of a request against a fixture route.
 */
internal class MeetingsContractHarness(fixturePath: String) {
    val fixture = JSONObject(Files.readString(findRepositoryFile(fixturePath)))
    private val routes by lazy { fixture.getJSONObject("routes") }

    fun route(name: String): JSONObject = routes.getJSONObject(name)

    /** The full URL of a fixture route, with its one placeholder filled in. */
    fun url(name: String, id: String? = null): String {
        val path = route(name).getString("path").replace(Regex("\\{[A-Za-z]+\\}"), id ?: "")
        return "https://example.org/wp-json$path"
    }

    fun client(
        requests: MutableList<MobileHttpRequest>,
        binary: (suspend (MobileHttpRequest) -> MobileBinaryHttpResponse)? = null,
        response: suspend (MobileHttpRequest) -> MobileHttpResponse,
    ): MobileApiClient = recordingClient(requests, binary, response)

    /** [request] went to [routeName] with exactly [expected] as its body. */
    fun assertWrite(request: MobileHttpRequest, routeName: String, expected: JSONObject, id: String? = null) {
        assertEquals(route(routeName).getString("method"), request.method)
        assertEquals(url(routeName, id), request.url)
        assertEquals(canonical(expected), String(request.body, Charsets.UTF_8))
        val listed = route(routeName).getJSONArray("bodyKeys").let { keys -> List(keys.length()) { keys.getString(it) }.toSet() }
        val sent = JSONObject(String(request.body, Charsets.UTF_8)).keys().asSequence().toSet()
        assertTrue("$routeName sends $sent, outside $listed", listed.containsAll(sent))
    }

    /** A copy of [json] (a fixture object) to change in a test. */
    fun copy(json: JSONObject): JSONObject = JSONObject(json.toString())

    companion object {
        /** A client that keeps each request in [requests] and answers it with [response], or a file with [binary]. */
        fun recordingClient(
            requests: MutableList<MobileHttpRequest>,
            binary: (suspend (MobileHttpRequest) -> MobileBinaryHttpResponse)? = null,
            response: suspend (MobileHttpRequest) -> MobileHttpResponse,
        ): MobileApiClient = MobileApiClient(
            sessionStore = RecordingSessionStore(adminSession()),
            keyManager = UnusedSigningKey,
            transport = { request ->
                requests += request
                response(request)
            },
            binaryTransport = binary?.let { answer ->
                { request ->
                    requests += request
                    answer(request)
                }
            },
        )

        fun canonical(json: JSONObject): String = CanonicalJson.encode(plain(json))

        private fun plain(value: Any?): Any? = when (value) {
            JSONObject.NULL, null -> null
            is JSONObject -> value.keys().asSequence().toList().associateWith { plain(value.get(it)) }
            is JSONArray -> List(value.length()) { plain(value.get(it)) }
            else -> value
        }

        fun findRepositoryFile(relativePath: String): Path {
            val start = Path.of(System.getProperty("user.dir")).toAbsolutePath()
            return generateSequence(start) { it.parent }
                .map { it.resolve(relativePath) }
                .firstOrNull(Files::isRegularFile)
                ?: error("Could not find repository file: $relativePath")
        }

        /** An administrator phone with the scopes a Coordinator has: none was added for these routes. */
        fun adminSession() = MobileSession(
            server = "https://example.org/wp-json/clm-mobile/v1",
            deviceId = "device-1",
            mode = DeviceMode.ADMIN,
            scopes = listOf("schedule:read", "assignments:self", "field-service:read", "field-service:write"),
            accessToken = "access-token",
            accessExpiresAt = "2030-01-01 00:15:00",
            refreshToken = "refresh-token",
            refreshExpiresAt = "2030-01-31 00:00:00",
        )
    }

    private class RecordingSessionStore(private var session: MobileSession?) : MobileSessionStore {
        private var ownerEpoch: Long = if (session == null) 0L else 1L
        private var recoveryReason: MobileRecoveryReason? = null

        override fun save(session: MobileSession) {
            ownerEpoch += 1L
            this.session = session
            recoveryReason = null
        }

        override fun load(): MobileSession? = session

        override fun loadWithOwnership(): MobileSessionOwnership? = session?.let { MobileSessionOwnership(it, ownerEpoch) }

        override fun replaceIfOwned(ownership: MobileSessionOwnership, session: MobileSession): Boolean {
            if (ownership.epoch != ownerEpoch || ownership.session != this.session) return false
            this.session = session
            return true
        }

        override fun clear(deleteKey: Boolean) {
            ownerEpoch += 1L
            session = null
        }

        override fun clearIfOwned(ownership: MobileSessionOwnership, deleteKey: Boolean): OwnedSessionClearResult {
            if (ownership.epoch != ownerEpoch || session == null) return OwnedSessionClearResult(ownershipMatched = false)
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

        override fun cancelRefresh(ownership: MobileSessionOwnership): Boolean = ownership.epoch == ownerEpoch && session != null
    }

    private object UnusedSigningKey : MobileSigningKey {
        override fun publicKeyBase64(mode: DeviceMode): String = "unused"

        override fun sign(bytes: ByteArray, mode: DeviceMode): ByteArray = ByteArray(64) { bytes.size.toByte() }

        override fun reset() = Unit
    }
}

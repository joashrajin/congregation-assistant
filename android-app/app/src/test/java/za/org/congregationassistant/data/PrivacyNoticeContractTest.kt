package za.org.congregationassistant.data

import java.io.File
import java.io.IOException
import java.net.URI
import java.nio.file.Files
import java.nio.file.Path
import kotlinx.coroutines.runBlocking
import org.json.JSONArray
import org.json.JSONObject
import org.junit.Assert.assertEquals
import org.junit.Assert.assertFalse
import org.junit.Assert.assertNotNull
import org.junit.Assert.assertNull
import org.junit.Assert.assertSame
import org.junit.Assert.assertThrows
import org.junit.Assert.assertTrue
import org.junit.Test
import za.org.congregationassistant.ui.AppSession
import za.org.congregationassistant.ui.AppUiState
import za.org.congregationassistant.ui.PrivacyNoticeUiState
import za.org.congregationassistant.ui.appDialogOpen
import za.org.congregationassistant.ui.privacyNoticeAfterAcknowledged
import za.org.congregationassistant.ui.privacyNoticeAfterFailure
import za.org.congregationassistant.ui.privacyNoticeAfterProfile
import za.org.congregationassistant.ui.privacyNoticeAfterReload
import za.org.congregationassistant.ui.privacyNoticeIsOutOfDate
import za.org.congregationassistant.ui.privacyNoticeSending

/**
 * The congregation's privacy notice on a connected phone, against
 * contracts/fixtures/mobile-privacy-notice-v1.json, the fixture the plugin and the iPhone/iPad
 * web app are tested with too: what GET /me says, what the phone sends when its person has
 * read the notice, and what its screen does with each answer. No scope is added for it.
 */
class PrivacyNoticeContractTest {
    private val fixture = JSONObject(Files.readString(findRepositoryFile("contracts/fixtures/mobile-privacy-notice-v1.json")))
    private val routes = fixture.getJSONObject("routes")
    private val limits = fixture.getJSONObject("limits")
    private val pending = fixture.getJSONObject("mePending").getJSONObject("privacyNotice")
    private val revision = fixture.getJSONObject("acknowledgeRequest").getInt("revision")

    // ---- GET /me ---------------------------------------------------------------------

    @Test
    fun `a profile with a waiting notice carries its revision, text and button label`() {
        val profile = JsonCodec.profile(me("mePending"), expectedMode = DeviceMode.PARTICIPANT)

        val notice = requireNotNull(profile.privacyNotice)
        assertEquals(pending.getInt("revision"), notice.revision)
        assertEquals(pending.getString("text"), notice.text)
        // The line breaks the secretary typed are kept.
        assertTrue(notice.text.contains("\n\n"))
        assertEquals(fixture.getString("defaultButtonLabel"), notice.buttonLabel)
        assertEquals(listOf("schedule:read", "assignments:self"), profile.scopes)
    }

    @Test
    fun `a profile after the notice was read, or from an older plugin, has none`() {
        val profile = JsonCodec.profile(me("meAcknowledged"), expectedMode = DeviceMode.PARTICIPANT)

        assertFalse(fixture.getJSONObject("meAcknowledged").has("privacyNotice"))
        assertNull(profile.privacyNotice)
        assertEquals(fixture.getJSONObject("meAcknowledged").getJSONObject("participant").getString("participantId"), profile.participant.id)
    }

    @Test
    fun `an administrator phone is shown the notice too`() {
        val raw = JSONObject(me("mePending"))
            .put("mode", "admin")
            .put("scopes", JSONArray(listOf("schedule:read", "schedule:write")))
            .toString()

        assertEquals(revision, JsonCodec.profile(raw, expectedMode = DeviceMode.ADMIN).privacyNotice?.revision)
    }

    @Test
    fun `a missing or malformed notice counts as no notice, and the profile still loads`() {
        val maxText = limits.getInt("textMaxLength")
        val maxLabel = limits.getInt("buttonLabelMaxLength")
        val mutations: List<(JSONObject) -> Unit> = listOf(
            { it.remove("privacyNotice") },
            { it.put("privacyNotice", JSONObject.NULL) },
            { it.put("privacyNotice", true) },
            { it.put("privacyNotice", "Please read this") },
            { it.put("privacyNotice", 3) },
            { it.put("privacyNotice", JSONArray()) },
            { it.put("privacyNotice", JSONObject()) },
            { notice(it).remove("revision") },
            { notice(it).put("revision", JSONObject.NULL) },
            { notice(it).put("revision", limits.getInt("revisionMin") - 1) },
            { notice(it).put("revision", -3) },
            { notice(it).put("revision", limits.getInt("revisionMax") + 1) },
            { notice(it).put("revision", 4_000_000_000L) },
            { notice(it).put("revision", "3") },
            { notice(it).put("revision", 3.5) },
            { notice(it).put("revision", true) },
            { notice(it).remove("text") },
            { notice(it).put("text", JSONObject.NULL) },
            { notice(it).put("text", "") },
            { notice(it).put("text", " \n\t ") },
            { notice(it).put("text", "x".repeat(maxText + 1)) },
            { notice(it).put("text", 12) },
            { notice(it).put("text", JSONArray().put("Please read this")) },
            { notice(it).remove("buttonLabel") },
            { notice(it).put("buttonLabel", JSONObject.NULL) },
            { notice(it).put("buttonLabel", "") },
            { notice(it).put("buttonLabel", "   ") },
            { notice(it).put("buttonLabel", "x".repeat(maxLabel + 1)) },
            { notice(it).put("buttonLabel", "I have\nread") },
            { notice(it).put("buttonLabel", false) },
        )
        mutations.forEachIndexed { index, mutate ->
            val raw = JSONObject(me("mePending")).also(mutate).toString()
            val profile = JsonCodec.profile(raw, expectedMode = DeviceMode.PARTICIPANT)
            assertNull("mutation $index", profile.privacyNotice)
            assertEquals("mutation $index", listOf("schedule:read", "assignments:self"), profile.scopes)
            assertNotNull("mutation $index", profile.participant.id)
        }
    }

    @Test
    fun `a notice at the fixture's limits is shown`() {
        val longest = JSONObject(me("mePending")).also {
            notice(it)
                .put("revision", limits.getInt("revisionMax"))
                .put("text", "é".repeat(limits.getInt("textMaxLength")))
                .put("buttonLabel", "x".repeat(limits.getInt("buttonLabelMaxLength")))
        }.toString()
        val first = JSONObject(me("mePending")).also {
            notice(it).put("revision", limits.getInt("revisionMin")).put("text", "x").put("buttonLabel", "OK")
        }.toString()

        val notice = requireNotNull(JsonCodec.profile(longest).privacyNotice)
        assertEquals(limits.getInt("revisionMax"), notice.revision)
        assertEquals(limits.getInt("textMaxLength"), notice.text.length)
        assertEquals(limits.getInt("buttonLabelMaxLength"), notice.buttonLabel.length)
        assertEquals(PrivacyNotice(limits.getInt("revisionMin"), "x", "OK"), JsonCodec.profile(first).privacyNotice)
    }

    @Test
    fun `line breaks are kept in one form and other control characters are dropped`() {
        val raw = JSONObject(me("mePending")).also {
            notice(it).put("text", "One\r\nTwo\rThree\u0000\u0007\n\tFour").put("buttonLabel", "  I have read it  ")
        }.toString()

        val notice = requireNotNull(JsonCodec.profile(raw).privacyNotice)
        assertEquals("One\nTwo\nThree\n\tFour", notice.text)
        assertEquals("I have read it", notice.buttonLabel)
    }

    @Test
    fun `no scope is added for it, so older apps keep their pairing`() {
        assertTrue(JsonCodec.KNOWN_SERVER_SCOPES.none { "privacy" in it || "notice" in it })
        listOf("mePending", "meAcknowledged").forEach { name ->
            val scopes = fixture.getJSONObject(name).getJSONArray("scopes")
            assertEquals(name, listOf("schedule:read", "assignments:self"), (0 until scopes.length()).map(scopes::getString))
        }
    }

    // ---- POST /privacy-notice/acknowledgement -----------------------------------------

    @Test
    fun `having read it is a signed POST of the fixture's body on the fixture's route`() = runBlocking {
        val requests = mutableListOf<MobileHttpRequest>()
        val client = client(requests) { MobileHttpResponse(200, fixture.getJSONObject("acknowledged").toString()) }

        val answer = client.acknowledgePrivacyNotice(revision)

        assertEquals(PrivacyNoticeAnswer.ACKNOWLEDGED, answer)
        val request = requests.single()
        val route = routes.getJSONObject("acknowledge")
        assertEquals(route.getString("method"), request.method)
        assertEquals(route.getString("path"), URI(request.url).path.removePrefix("/wp-json"))
        assertNull(URI(request.url).rawQuery)
        // Exactly the fixture's body: the revision, and nothing about the phone or the person.
        assertEquals(
            CanonicalJson.encode(linkedMapOf<String, Any?>("revision" to revision)),
            String(request.body, Charsets.UTF_8),
        )
        val sent = JSONObject(String(request.body, Charsets.UTF_8))
        assertEquals(setOf("revision"), sent.keys().asSequence().toSet())
        assertEquals(fixture.getJSONObject("acknowledgeRequest").getInt("revision"), sent.getInt("revision"))
        assertEquals("dev-jordan", request.headers["X-CLM-Device-ID"])
        assertTrue(request.headers.containsKey("X-CLM-Signature"))
    }

    @Test
    fun `a 409 privacy_notice_changed means changed, not an error`() = runBlocking {
        val refusal = fixture.getJSONObject("changedRefusal")
        // WordPress sends the code with its clm_ prefix; it is read with or without it.
        assertEquals("clm_privacy_notice_changed", refusal.getJSONObject("body").getString("code"))
        listOf("", "clm_").forEach { prefix ->
            val body = JSONObject(refusal.getJSONObject("body").toString())
                .put("code", prefix + refusal.getJSONObject("body").getString("code").removePrefix("clm_"))
            val client = client(mutableListOf()) { MobileHttpResponse(refusal.getInt("status"), body.toString()) }

            assertEquals(prefix, PrivacyNoticeAnswer.CHANGED, client.acknowledgePrivacyNotice(revision))
        }
    }

    @Test
    fun `any other refusal keeps its status, code and message`() = runBlocking {
        val noPerson = fixture.getJSONObject("noPersonRefusal")
        val refusals = listOf(
            noPerson.getInt("status") to noPerson.getJSONObject("body"),
            // The same code under another status, or another code under 409, is not "changed".
            400 to fixture.getJSONObject("changedRefusal").getJSONObject("body"),
            409 to JSONObject().put("code", "clm_something_else").put("message", "Refused"),
            500 to JSONObject().put("code", "clm_internal_error").put("message", "Something went wrong"),
        )
        refusals.forEach { (status, body) ->
            val client = client(mutableListOf()) { MobileHttpResponse(status, body.toString()) }
            val failure = assertThrows(ApiException::class.java) {
                runBlocking { client.acknowledgePrivacyNotice(revision) }
            }
            assertEquals(status, failure.status)
            assertEquals(body.getString("code"), failure.code)
            assertEquals(body.getString("message"), failure.message)
        }
    }

    @Test
    fun `an answer that does not confirm the revision sent is not taken as read`() {
        val wrong = listOf(
            """{"acknowledged":false,"revision":$revision}""",
            """{"acknowledged":"true","revision":$revision}""",
            """{"acknowledged":true,"revision":${revision + 1}}""",
            """{"acknowledged":true}""",
            """{"success":true}""",
            "{}",
        )
        wrong.forEach { body ->
            val client = client(mutableListOf()) { MobileHttpResponse(200, body) }
            assertThrows(body, IllegalArgumentException::class.java) {
                runBlocking { client.acknowledgePrivacyNotice(revision) }
            }
        }
    }

    @Test
    fun `a revision outside the fixture's range is never sent`() {
        val requests = mutableListOf<MobileHttpRequest>()
        val client = client(requests) { MobileHttpResponse(200, fixture.getJSONObject("acknowledged").toString()) }

        listOf(limits.getInt("revisionMin") - 1, -1, limits.getInt("revisionMax") + 1).forEach { bad ->
            assertThrows(IllegalArgumentException::class.java) { runBlocking { client.acknowledgePrivacyNotice(bad) } }
        }
        assertTrue(requests.isEmpty())
    }

    // ---- What the screen does with each answer ------------------------------------------

    @Test
    fun `a fresh profile decides whether the notice shows, and a failed GET me changes nothing`() {
        val withNotice = profile("mePending")
        val without = profile("meAcknowledged")
        val notice = requireNotNull(withNotice.privacyNotice)
        val shown = PrivacyNoticeUiState(notice)

        // Nothing shown yet: the answer brings it, or brings nothing.
        assertEquals(shown, privacyNoticeAfterProfile(shown = null, loaded = withNotice, acknowledgedRevision = null))
        assertNull(privacyNoticeAfterProfile(shown = null, loaded = without, acknowledgedRevision = null))
        // Offline, or a start from the saved copy: no answer, so no notice.
        assertNull(privacyNoticeAfterProfile(shown = null, loaded = null, acknowledgedRevision = null))
        // A waiting notice keeps waiting through a failed reload, with its error or its send.
        val failed = shown.copy(error = "Could not reach the congregation server.")
        assertSame(failed, privacyNoticeAfterProfile(shown = failed, loaded = null, acknowledgedRevision = null))
        val sending = shown.copy(sending = true)
        assertEquals(sending, privacyNoticeAfterProfile(shown = sending, loaded = withNotice, acknowledgedRevision = null))
        // Read on another of his devices, or switched off: it leaves this phone on the next load.
        assertNull(privacyNoticeAfterProfile(shown = failed, loaded = without, acknowledgedRevision = null))
        // The secretary changed it: the new revision replaces the old, without the old one's state.
        val newer = withNotice.copy(privacyNotice = notice.copy(revision = notice.revision + 1, text = "New words"))
        assertEquals(
            PrivacyNoticeUiState(requireNotNull(newer.privacyNotice)),
            privacyNoticeAfterProfile(shown = failed.copy(sending = true), loaded = newer, acknowledgedRevision = null),
        )
    }

    @Test
    fun `after the button is tapped the notice is gone at once and no later answer brings it back`() {
        val withNotice = profile("mePending")
        val notice = requireNotNull(withNotice.privacyNotice)
        val shown = PrivacyNoticeUiState(notice, error = "Could not reach the congregation server.")

        val sending = requireNotNull(privacyNoticeSending(shown))
        assertTrue(sending.sending)
        assertNull(sending.error)
        // One send at a time, and nothing to send without a notice.
        assertNull(privacyNoticeSending(sending))
        assertNull(privacyNoticeSending(null))

        assertNull(privacyNoticeAfterAcknowledged(sending, notice.revision))
        // A GET /me that fails afterwards, or one asked before WordPress recorded it and
        // answered after, does not show it again.
        assertNull(privacyNoticeAfterProfile(shown = null, loaded = null, acknowledgedRevision = notice.revision))
        assertNull(privacyNoticeAfterProfile(shown = null, loaded = withNotice, acknowledgedRevision = notice.revision))
        // A later revision is a new notice, and is shown.
        val newer = withNotice.copy(privacyNotice = notice.copy(revision = notice.revision + 1))
        assertEquals(
            notice.revision + 1,
            privacyNoticeAfterProfile(shown = null, loaded = newer, acknowledgedRevision = notice.revision)?.notice?.revision,
        )
        // One that arrived while the old one was being sent stays on screen: nobody has read it.
        val newerShown = PrivacyNoticeUiState(requireNotNull(newer.privacyNotice))
        assertSame(newerShown, privacyNoticeAfterAcknowledged(newerShown, notice.revision))
    }

    @Test
    fun `a failed send keeps the notice with the reason, and the button sends again`() {
        val notice = requireNotNull(profile("mePending").privacyNotice)
        val sending = PrivacyNoticeUiState(notice, sending = true)

        val failed = requireNotNull(privacyNoticeAfterFailure(sending, notice.revision, "Could not reach the congregation server."))
        assertFalse(failed.sending)
        assertEquals("Could not reach the congregation server.", failed.error)
        assertEquals(notice, failed.notice)
        assertTrue(requireNotNull(privacyNoticeSending(failed)).sending)
        // The failure of an older send does not mark a newer notice.
        val newer = PrivacyNoticeUiState(notice.copy(revision = notice.revision + 1))
        assertSame(newer, privacyNoticeAfterFailure(newer, notice.revision, "Refused"))
        assertNull(privacyNoticeAfterFailure(null, notice.revision, "Refused"))
    }

    @Test
    fun `only the fixture's two refusals mean the notice on screen is out of date`() {
        fun refusal(name: String, prefix: String = ""): ApiException {
            val json = fixture.getJSONObject(name)
            val body = json.getJSONObject("body")
            val code = prefix + body.getString("code").removePrefix("clm_")
            return ApiException(json.getInt("status"), code, body.getString("message"))
        }

        listOf("", "clm_").forEach { prefix ->
            assertTrue(privacyNoticeIsOutOfDate(refusal("changedRefusal", prefix)))
            assertTrue(privacyNoticeIsOutOfDate(refusal("noPersonRefusal", prefix)))
        }
        assertFalse(privacyNoticeIsOutOfDate(ApiException(500, "clm_internal_error", "Something went wrong")))
        assertFalse(privacyNoticeIsOutOfDate(ApiException(429, "clm_rate_limited", "Too many requests")))
        assertFalse(privacyNoticeIsOutOfDate(ApiException(403, "clm_privacy_notice_changed", "Refused")))
        assertFalse(privacyNoticeIsOutOfDate(IOException("offline")))
    }

    @Test
    fun `after a changed refusal GET me decides, and without it the old text can't be answered`() {
        val withNotice = profile("mePending")
        val notice = requireNotNull(withNotice.privacyNotice)
        val sending = PrivacyNoticeUiState(notice, sending = true)

        // Switched off, or read meanwhile on another device: nothing to show.
        assertNull(privacyNoticeAfterReload(sending, notice.revision, profile("meAcknowledged"), acknowledgedRevision = null))
        // Changed: the new one shows, ready to be read.
        val newer = withNotice.copy(privacyNotice = notice.copy(revision = notice.revision + 1, text = "New words"))
        assertEquals(
            PrivacyNoticeUiState(requireNotNull(newer.privacyNotice)),
            privacyNoticeAfterReload(sending, notice.revision, newer, acknowledgedRevision = null),
        )
        // GET /me could not be read: the old notice stays, marked out of date, not sending.
        val stale = requireNotNull(privacyNoticeAfterReload(sending, notice.revision, reloaded = null, acknowledgedRevision = null))
        assertTrue(stale.outOfDate)
        assertFalse(stale.sending)
        assertEquals(notice, stale.notice)
        // Its button reads GET /me again; when that answers, the mark is gone.
        val retry = requireNotNull(privacyNoticeSending(stale))
        assertTrue(retry.sending && retry.outOfDate)
        assertEquals(
            PrivacyNoticeUiState(notice),
            privacyNoticeAfterReload(retry, notice.revision, withNotice, acknowledgedRevision = null),
        )
        assertFalse(requireNotNull(privacyNoticeAfterProfile(stale, withNotice, acknowledgedRevision = null)).outOfDate)
        // A newer notice that a full load brought meanwhile is left alone.
        val newerShown = PrivacyNoticeUiState(requireNotNull(newer.privacyNotice))
        assertSame(newerShown, privacyNoticeAfterReload(newerShown, notice.revision, reloaded = null, acknowledgedRevision = null))
    }

    @Test
    fun `nothing else is asked while the notice waits`() {
        val notice = requireNotNull(profile("mePending").privacyNotice)
        val session = AppSession(
            deviceId = "dev-jordan",
            mode = DeviceMode.PARTICIPANT,
            scopes = listOf("schedule:read", "assignments:self"),
        )

        assertFalse(AppUiState(session = session).appDialogOpen())
        // The one-time notification question waits while any app dialog is open, and for this.
        assertTrue(AppUiState(session = session, privacyNotice = PrivacyNoticeUiState(notice)).appDialogOpen())
    }

    @Test
    fun `the app shows the notice before the connected app, and both loads and the first answers apply a fresh one`() {
        val app = source("CongregationAssistantApp.kt")
        val opened = app.substringAfter("private fun OpenedApp(").substringBefore("\n}\n")
        val gate = opened.indexOf("PrivacyNoticeScreen(")
        assertTrue(gate > opened.indexOf("PairingScreen("))
        assertTrue(gate < opened.indexOf("ConnectedApp(viewModel)"))
        assertTrue(opened.substring(gate, opened.indexOf("ConnectedApp(viewModel)")).contains("return"))
        // What the connected pages saved (a form being typed, the open week) is kept behind the
        // notice, by a holder that is made before the notice takes their place.
        val holder = opened.indexOf("rememberSaveableStateHolder()")
        assertTrue(holder in (opened.indexOf("PairingScreen(") + 1) until gate)
        assertTrue(opened.contains("connectedAppState.SaveableStateProvider(CONNECTED_APP_STATE_KEY) {\n        ConnectedApp(viewModel)"))

        val viewModel = source("ui/AppViewModel.kt")
        val load = viewModel.substringAfter("private suspend fun loadConnectedDataNow(")
        assertEquals(3, Regex("privacyNotice = privacyNoticeAfterProfile\\(").findAll(load).count())
        val early = viewModel.substringAfter("private suspend fun showFirstAnswers(").substringBefore("\n    }\n")
        assertTrue(early.contains("privacyNotice = privacyNoticeAfterProfile("))
        // Nothing is confirmed while a disconnect (which holds `loading`) is running: the
        // button is off, and a tap that still got through is dropped.
        val acknowledge = viewModel.substringAfter("fun acknowledgePrivacyNotice() {").substringBefore("viewModelScope.launch")
        assertTrue(acknowledge.indexOf("if (state.loading) return") in 0 until acknowledge.indexOf("api.currentSession()"))
        assertEquals(
            2,
            Regex("enabled = !busy && !state\\.sending,").findAll(source("ui/screens/PrivacyNoticeScreen.kt")).count(),
        )
        // The notice is not kept with the saved copy: only a fresh GET /me can show it.
        assertFalse(source("data/OfflineSnapshotStore.kt").contains("privacy", ignoreCase = true))
        // It is a notice that was read, and is never worded as anything more.
        val screen = source("ui/screens/PrivacyNoticeScreen.kt") + source("ui/PrivacyNoticeGate.kt")
        assertFalse(Regex("\\b(agree|consent)", RegexOption.IGNORE_CASE).containsMatchIn(screen))
        assertFalse(screen.contains("Dialog(onDismissRequest"))
        assertFalse(screen.contains("FLAG_SECURE"))
    }

    // ---- Helpers ----------------------------------------------------------------------

    /** A /me example from the fixture, with the expiry times every real answer carries. */
    private fun me(name: String): String =
        JSONObject(fixture.getJSONObject(name).toString())
            .put("accessExpiresAt", "2030-01-01 00:15:00")
            .put("refreshExpiresAt", "2030-01-31 00:00:00")
            .toString()

    private fun profile(name: String): DeviceProfile = JsonCodec.profile(me(name), expectedMode = DeviceMode.PARTICIPANT)

    private fun notice(json: JSONObject): JSONObject = json.getJSONObject("privacyNotice")

    private fun source(path: String): String =
        File(System.getProperty("user.dir"), "src/main/java/za/org/congregationassistant/$path").readText()

    private fun client(
        requests: MutableList<MobileHttpRequest>,
        response: suspend (MobileHttpRequest) -> MobileHttpResponse,
    ): MobileApiClient = MobileApiClient(
        sessionStore = FakeSessionStore(session()),
        keyManager = FakeSigningKey,
        transport = { request ->
            requests += request
            response(request)
        },
    )

    /** A publisher phone, paired with the two participant scopes only. */
    private fun session() = MobileSession(
        server = "https://example.org/wp-json/clm-mobile/v1",
        deviceId = "dev-jordan",
        mode = DeviceMode.PARTICIPANT,
        scopes = listOf("schedule:read", "assignments:self"),
        accessToken = "access-token",
        accessExpiresAt = "2030-01-01 00:15:00",
        refreshToken = "refresh-token",
        refreshExpiresAt = "2030-01-31 00:00:00",
    )

    private fun findRepositoryFile(relativePath: String): Path {
        val start = Path.of(System.getProperty("user.dir")).toAbsolutePath()
        return generateSequence(start) { it.parent }
            .map { it.resolve(relativePath) }
            .firstOrNull(Files::isRegularFile)
            ?: error("Could not find repository file: $relativePath")
    }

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

        override fun markRefreshStarted(
            ownership: MobileSessionOwnership,
        ): Boolean = ownership.epoch == ownerEpoch && ownership.session == session

        override fun cancelRefresh(
            ownership: MobileSessionOwnership,
        ): Boolean = ownership.epoch == ownerEpoch && session != null
    }

    private object FakeSigningKey : MobileSigningKey {
        override fun publicKeyBase64(mode: DeviceMode): String = "unused"

        override fun sign(bytes: ByteArray, mode: DeviceMode): ByteArray =
            ByteArray(64) { bytes.size.toByte() }

        override fun reset() = Unit
    }
}

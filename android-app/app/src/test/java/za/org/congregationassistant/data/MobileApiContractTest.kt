package za.org.congregationassistant.data

import java.time.Instant
import kotlinx.coroutines.runBlocking
import org.json.JSONObject
import org.junit.Assert.assertEquals
import org.junit.Assert.assertFalse
import org.junit.Assert.assertThrows
import org.junit.Assert.assertTrue
import org.junit.Test

class MobileApiContractTest {
    @Test
    fun `meeting candidates opt in to reviewed same-week conflicts`() = runBlocking {
        val requests = mutableListOf<MobileHttpRequest>()
        val signingKey = CapturingSigningKey()
        val client = client(requests, signingKey) {
            MobileHttpResponse(200, """{"candidates":[]}""")
        }

        client.candidates("part-1", "speaker")

        assertTrue(
            requests.single().url.endsWith(
                "/parts/part-1/candidates?includeSameWeekConflicts=1&role=speaker",
            ),
        )
        assertEquals(
            """{"includeSameWeekConflicts":"1","role":"speaker"}""",
            signingKey.signed.single().toString(Charsets.UTF_8).split('\n')[3],
        )
    }

    @Test
    fun `an ID from the site that could change the address is never sent`() = runBlocking {
        val requests = mutableListOf<MobileHttpRequest>()
        val client = client(requests) { MobileHttpResponse(200, """{"candidates":[]}""") }
        val unsafeIds = listOf("", "../devices", "part/1", "part 1", "part?x=1", "part#1", "part%2F1", "p".repeat(65))

        for (id in unsafeIds) {
            val calls = listOf<suspend () -> Unit>(
                { client.candidates(id, "speaker") },
                { client.publicTalkCandidates(id, "speaker") },
                { client.swapPublicTalk(PublicTalkSwapRequest(id, "speaker", "participant-2", 1)) },
                { client.deletePublicTalk(PublicTalkDeleteRequest(id, 1)) },
            )
            for (call in calls) {
                var refused = false
                try {
                    call()
                } catch (_: IllegalArgumentException) {
                    refused = true
                }
                assertTrue("\"$id\" must be refused", refused)
            }
        }
        assertTrue(requests.isEmpty())

        // The IDs the plugin really issues still go through, on the exact address.
        client.candidates("p".repeat(64), "speaker")
        client.publicTalkCandidates("talk_7-A", "speaker")
        client.swapPublicTalk(PublicTalkSwapRequest("talk_7-A", "speaker", null, 1))
        assertEquals(3, requests.size)
        assertTrue(requests[1].url.endsWith("/public-talks/talk_7-A/candidates?role=speaker"))
        assertTrue(requests[2].url.endsWith("/public-talks/talk_7-A/assignment-slot"))
    }

    @Test
    fun `a service year's graph is one signed GET with only the year asked for`() = runBlocking {
        val requests = mutableListOf<MobileHttpRequest>()
        val signingKey = CapturingSigningKey()
        val client = client(requests, signingKey) { request ->
            val year = if (request.url.contains("serviceYear=2026")) 2026 else 2027
            MobileHttpResponse(200, serviceYearAnswer(year))
        }

        assertEquals(2026, client.attendanceServiceYear(2026).serviceYear)
        // No year: WordPress answers with the congregation's current one.
        assertEquals(2027, client.attendanceServiceYear(null).serviceYear)

        assertEquals(listOf("GET", "GET"), requests.map { it.method })
        assertTrue(requests[0].url.endsWith("/clm-mobile/v1/attendance/service-year?serviceYear=2026"))
        assertTrue(requests[1].url.endsWith("/clm-mobile/v1/attendance/service-year"))
        assertTrue(requests.all { it.body.isEmpty() })
        val signedQueries = signingKey.signed.map { it.toString(Charsets.UTF_8).split('\n')[3] }
        assertEquals(listOf("""{"serviceYear":"2026"}""", "{}"), signedQueries)
    }

    @Test
    fun `the Field service page's opening month is one signed GET with no month that asks for inactive publishers`() = runBlocking {
        val requests = mutableListOf<MobileHttpRequest>()
        val signingKey = CapturingSigningKey()
        // 17 November: November is still running, so WordPress names October.
        val client = client(requests, signingKey) { MobileHttpResponse(200, fieldServiceAnswer(10, 2026)) }

        val month = client.latestDueFieldService()

        val request = requests.single()
        assertEquals("GET", request.method)
        assertEquals("https://example.org/wp-json/clm-mobile/v1/field-service?includeInactive=1", request.url)
        assertTrue(request.body.isEmpty())
        val canonical = signingKey.signed.single().toString(Charsets.UTF_8).split('\n')
        assertEquals("/clm-mobile/v1/field-service", canonical[2])
        // This app labels inactive publishers, so it asks for them (plugin 0.1.223); the flag is signed.
        assertEquals("""{"includeInactive":"1"}""", canonical[3])
        // The page shows the month the answer names.
        assertEquals(10 to 2026, month.month to month.year)
        assertEquals(listOf("p-1"), month.reports.map { it.participantId })
    }

    @Test
    fun `a month of group reports is one signed GET that asks for inactive publishers`() = runBlocking {
        val requests = mutableListOf<MobileHttpRequest>()
        val signingKey = CapturingSigningKey()
        val client = client(requests, signingKey) { MobileHttpResponse(200, fieldServiceAnswer(9, 2026)) }

        client.fieldService(9, 2026)

        // Apps before 0.61.0 show no Inactive label, so WordPress sends unreported inactive
        // publishers only to an app that asks (plugin 0.1.223).
        assertEquals(
            "https://example.org/wp-json/clm-mobile/v1/field-service?includeInactive=1&month=9&year=2026",
            requests.single().url,
        )
        assertEquals(
            """{"includeInactive":"1","month":"9","year":"2026"}""",
            signingKey.signed.single().toString(Charsets.UTF_8).split('\n')[3],
        )
    }

    @Test
    fun `a plugin that needs a month is asked for this phone's month, as before`() = runBlocking {
        val requests = mutableListOf<MobileHttpRequest>()
        // Plugin 0.1.185 and older refuse a GET with no month the way Input::integer() does.
        val noMonth = """{"code":"clm_invalid_request","message":"month must be between 1 and 12.","data":{"status":400}}"""
        // Noon UTC on 17 November 2026 is 17 or 18 November in every time zone.
        val client = client(requests, nowMillis = { Instant.parse("2026-11-17T12:00:00Z").toEpochMilli() }) { request ->
            if (request.url.contains("month=")) MobileHttpResponse(200, fieldServiceAnswer(11, 2026)) else MobileHttpResponse(400, noMonth)
        }

        val month = client.latestDueFieldService()

        assertEquals(
            listOf(
                "https://example.org/wp-json/clm-mobile/v1/field-service?includeInactive=1",
                "https://example.org/wp-json/clm-mobile/v1/field-service?includeInactive=1&month=11&year=2026",
            ),
            requests.map { it.url },
        )
        assertEquals(11 to 2026, month.month to month.year)
    }

    @Test
    fun `an older plugin's refusal is remembered for an hour, so loads meanwhile ask for the phone's month at once`() = runBlocking {
        val requests = mutableListOf<MobileHttpRequest>()
        val noMonth = """{"code":"clm_invalid_request","message":"month must be between 1 and 12.","data":{"status":400}}"""
        var now = Instant.parse("2026-11-17T12:00:00Z").toEpochMilli()
        val client = client(requests, nowMillis = { now }) { request ->
            if (request.url.contains("month=")) MobileHttpResponse(200, fieldServiceAnswer(11, 2026)) else MobileHttpResponse(400, noMonth)
        }
        val noMonthUrl = "https://example.org/wp-json/clm-mobile/v1/field-service?includeInactive=1"
        val phoneMonthUrl = "https://example.org/wp-json/clm-mobile/v1/field-service?includeInactive=1&month=11&year=2026"

        client.latestDueFieldService()
        now += 59 * 60_000L
        client.latestDueFieldService()
        assertEquals(listOf(noMonthUrl, phoneMonthUrl, phoneMonthUrl), requests.map { it.url })

        // An hour on, the plugin may have been upgraded: it is asked again.
        now += 2 * 60_000L
        client.latestDueFieldService()
        assertEquals(listOf(noMonthUrl, phoneMonthUrl, phoneMonthUrl, noMonthUrl, phoneMonthUrl), requests.map { it.url })
    }

    @Test
    fun `a plugin that names the month is asked again on every load`() = runBlocking {
        val requests = mutableListOf<MobileHttpRequest>()
        val client = client(requests) { MobileHttpResponse(200, fieldServiceAnswer(10, 2026)) }

        client.latestDueFieldService()
        client.latestDueFieldService()

        assertEquals(List(2) { "https://example.org/wp-json/clm-mobile/v1/field-service?includeInactive=1" }, requests.map { it.url })
    }

    @Test
    fun `only a plugin's missing-month refusal is asked again, and only once`() = runBlocking {
        val refusals = listOf(
            400 to "clm_invalid_group",
            403 to "clm_forbidden",
            404 to "rest_no_route",
            413 to "clm_too_many_field_service_rows",
            500 to "clm_internal_error",
        )
        for ((status, code) in refusals) {
            val requests = mutableListOf<MobileHttpRequest>()
            val client = client(requests) { MobileHttpResponse(status, """{"code":"$code","message":"Refused."}""") }

            val failure = assertThrows(ApiException::class.java) { runBlocking { client.latestDueFieldService() } }

            assertEquals(status to code, failure.status to failure.code)
            assertEquals("$code is not asked again", 1, requests.size)
        }

        // The phone's own month refused as well: that answer is final.
        val requests = mutableListOf<MobileHttpRequest>()
        val client = client(requests) {
            MobileHttpResponse(400, """{"code":"clm_invalid_request","message":"year must be between 2000 and 2200."}""")
        }
        val failure = assertThrows(ApiException::class.java) { runBlocking { client.latestDueFieldService() } }
        assertEquals("clm_invalid_request", failure.code)
        assertEquals(2, requests.size)
    }

    @Test
    fun `a service year WordPress would refuse is never asked for`() = runBlocking {
        val requests = mutableListOf<MobileHttpRequest>()
        val client = client(requests) { MobileHttpResponse(200, serviceYearAnswer(2027)) }

        for (year in listOf(1999, 2201)) {
            var refused = false
            try {
                client.attendanceServiceYear(year)
            } catch (_: IllegalArgumentException) {
                refused = true
            }
            assertTrue("$year must be refused", refused)
        }
        assertTrue(requests.isEmpty())
    }

    @Test
    fun `the last twelve months of meetings are one signed GET with no query`() = runBlocking {
        val requests = mutableListOf<MobileHttpRequest>()
        val signingKey = CapturingSigningKey()
        val client = client(requests, signingKey) {
            MobileHttpResponse(200, """{"today":"2026-11-15","from":"2025-11-16","to":"2026-11-15","meetings":[]}""")
        }

        assertEquals("2026-11-15", client.recentAttendance().today)

        val request = requests.single()
        assertEquals("GET", request.method)
        assertTrue(request.url.endsWith("/clm-mobile/v1/attendance/recent"))
        assertTrue(request.body.isEmpty())
        assertEquals("{}", signingKey.signed.single().toString(Charsets.UTF_8).split('\n')[3])
    }

    private fun serviceYearAnswer(year: Int): String {
        val months = (0 until 12).joinToString(",") { index ->
            val month = (index + 8) % 12 + 1
            val monthYear = if (index < 4) year - 1 else year
            """{"month":$month,"year":$monthYear,"midweek":{"meetings":0,"total":0,"average":null},""" +
                """"weekend":{"meetings":0,"total":0,"average":null}}"""
        }
        return """{"serviceYear":$year,"months":[$months],""" +
            """"averageAttendanceMonth":{"midweek":null,"weekend":null},"currentServiceYear":2027}"""
    }

    @Test
    fun `deleting a talk sends only the version it showed, on the talk's own address`() = runBlocking {
        val requests = mutableListOf<MobileHttpRequest>()
        val client = client(requests) { MobileHttpResponse(200, """{"success":true}""") }

        client.deletePublicTalk(PublicTalkDeleteRequest(talkId = "talk_7-A", expectedVersion = 3))

        val request = requests.single()
        assertEquals("POST", request.method)
        assertTrue(request.url.endsWith("/clm-mobile/v1/public-talks/talk_7-A/delete"))
        assertEquals("""{"expectedVersion":3}""", request.body.toString(Charsets.UTF_8))
    }

    @Test
    fun `saving a speaker's outlines never sends the approval, which is set in WordPress`() = runBlocking {
        val requests = mutableListOf<MobileHttpRequest>()
        val client = client(requests) { MobileHttpResponse(200, """{"id":"speaker-1"}""") }

        client.savePublicTalkSpeaker("speaker-1", listOf("outline-2", "outline-9"))

        val request = requests.single()
        assertEquals("PUT", request.method)
        assertTrue(request.url.endsWith("/clm-mobile/v1/public-talk-speakers/speaker-1"))
        assertEquals("""{"outlineIds":["outline-2","outline-9"]}""", request.body.toString(Charsets.UTF_8))
    }

    @Test
    fun `a delete WordPress did not confirm is not taken as done`() = runBlocking {
        for (answer in listOf("{}", """{"success":false}""", """{"success":true,"talk":null}""")) {
            val client = client(mutableListOf()) { MobileHttpResponse(200, answer) }
            var refused = false
            try {
                client.deletePublicTalk(PublicTalkDeleteRequest(talkId = "talk-1", expectedVersion = 1))
            } catch (_: IllegalArgumentException) {
                refused = true
            }
            assertTrue("$answer must not count as deleted", refused)
        }
    }

    @Test
    fun `reviewed conflict mutation carries its exact token`() = runBlocking {
        val requests = mutableListOf<MobileHttpRequest>()
        val client = client(requests) { MobileHttpResponse(200, "{}") }
        val conflictToken = "b".repeat(64)

        client.swap(
            SwapRequest(
                meetingPartId = "part-1",
                role = "speaker",
                participantId = "participant-2",
                expectedAssignmentId = null,
                expectedParticipantId = null,
                allowSameWeekConflict = true,
                sameWeekConflictToken = conflictToken,
            ),
        )

        val body = JSONObject(requests.single().body.toString(Charsets.UTF_8))
        assertTrue(body.getBoolean("allowSameWeekConflict"))
        assertEquals(conflictToken, body.getString("sameWeekConflictToken"))
        assertTrue(body.isNull("expectedAssignmentId"))
        assertTrue(body.isNull("expectedParticipantId"))
    }

    @Test
    fun `ordinary mutation omits additive override fields for older servers`() = runBlocking {
        val requests = mutableListOf<MobileHttpRequest>()
        val client = client(requests) { MobileHttpResponse(200, "{}") }

        client.swap(
            SwapRequest(
                meetingPartId = "part-1",
                role = "speaker",
                participantId = "participant-2",
                expectedAssignmentId = "assignment-1",
                expectedParticipantId = "participant-1",
            ),
        )

        val body = JSONObject(requests.single().body.toString(Charsets.UTF_8))
        assertFalse(body.has("allowSameWeekConflict"))
        assertFalse(body.has("sameWeekConflictToken"))
    }

    @Test
    fun `service mutation sends state token when supplied and omits it for legacy payloads`() = runBlocking {
        val requests = mutableListOf<MobileHttpRequest>()
        val client = client(requests) { MobileHttpResponse(200, "{}") }
        val token = "a".repeat(64)

        client.swapService(
            ServiceSwapRequest(
                kind = "weekday_group_lead",
                date = "2030-01-03",
                groupId = 4,
                participantId = "participant-2",
                expectedVersion = 3,
                clear = false,
                expectedToken = token,
            ),
        )
        client.swapService(
            ServiceSwapRequest(
                kind = "weekday_group_lead",
                date = "2030-01-03",
                groupId = 4,
                participantId = null,
                expectedVersion = 4,
                clear = true,
            ),
        )

        assertEquals(
            token,
            JSONObject(requests[0].body.toString(Charsets.UTF_8)).getString("expectedToken"),
        )
        assertFalse(
            JSONObject(requests[1].body.toString(Charsets.UTF_8)).has("expectedToken"),
        )
    }

    @Test
    fun `domain action failures have specific recovery guidance`() {
        listOf("clm_participant_away", "participant_away").forEach { code ->
            assertEquals(
                "That person became unavailable. Choose someone else.",
                ApiException(409, code, "away").userMessage,
            )
        }
        mapOf(
            "clm_participant_inactive" to
                "That person is no longer active. Choose someone else.",
            "clm_participant_membership_date" to
                "That person was not part of the congregation on this date. Choose someone else.",
            "clm_group_unavailable" to
                "That group is not available on this date. Choose another group.",
            "clm_elder_required" to
                "This assignment requires an elder. Choose another person.",
            "clm_appointed_brother_required" to
                "This assignment requires an elder or ministerial servant. Choose another person.",
        ).forEach { (code, message) ->
            assertEquals(message, ApiException(409, code, "conflict").userMessage)
        }
        // A plugin before 0.1.351 refuses away dates over a part, and says which part.
        "You already have parts on these dates: Sun 13 Jan (Chairman). Choose other dates.".let { message ->
            assertEquals(message, ApiException(409, "clm_away_period_clashes", message).userMessage)
        }
        listOf("clm_schedule_month_archived", "clm_service_schedule_month_archived", "clm_support_month_archived").forEach { code ->
            assertTrue(code, ApiException(409, code, "archived").userMessage.contains("Restore it in WordPress"))
        }
        assertTrue(
            ApiException(409, "clm_schedule_week_cancelled", "cancelled")
                .userMessage.contains("cancelled"),
        )
        assertTrue(
            ApiException(409, "clm_kind_disabled", "disabled")
                .userMessage.contains("disabled"),
        )
        assertTrue(
            ApiException(401, "clm_mobile_auth_failed", "failed")
                .userMessage.contains("pairing code"),
        )
    }

    private val hallFixture: JSONObject by lazy {
        val start = java.nio.file.Path.of(System.getProperty("user.dir")).toAbsolutePath()
        val file = generateSequence(start) { it.parent }
            .map { it.resolve("contracts/fixtures/mobile-hall-duties-v2.json") }
            .first(java.nio.file.Files::isRegularFile)
        JSONObject(java.nio.file.Files.readString(file))
    }

    @Test
    fun `a hall save sends a group id, a congregation object or null, as the fixture`() = runBlocking {
        val requests = mutableListOf<MobileHttpRequest>()
        val client = client(requests) { MobileHttpResponse(200, hallFixture.getJSONObject("plan").toString()) }

        client.saveHallDuties(
            listOf(
                HallDutyWeekChange("2026-11-02", HallDutyChoice.Group(2), HallDutyChoice.Congregation(2)),
                HallDutyWeekChange("2026-10-26", HallDutyChoice.Group(3), HallDutyChoice.NotPlanned),
            ),
        )

        val request = requests.single()
        assertEquals("PUT", request.method)
        assertTrue(request.url.endsWith("/clm-mobile/v1/hall-duties"))
        val expected = hallFixture.getJSONObject("save")
        assertEquals(CanonicalJson.encode(jsonValue(expected)), request.body.toString(Charsets.UTF_8))
        assertFalse(request.body.toString(Charsets.UTF_8).contains("shared"))
    }

    @Test
    fun `the rotation helper posts exactly the fixture's fill request and reads filled`() = runBlocking {
        val requests = mutableListOf<MobileHttpRequest>()
        val answer = JSONObject(hallFixture.getJSONObject("plan").toString()).put("filled", hallFixture.getJSONObject("fill").getInt("filled"))
        val client = client(requests) { MobileHttpResponse(200, answer.toString()) }

        val plan = client.fillHallDuties(
            HallDutyFill(
                from = "2026-10-26",
                weeks = 4,
                duties = listOf(HallDuty.CLEANING, HallDuty.GARDENING),
                pattern = listOf(HallDutyChoice.Group(2), HallDutyChoice.Congregation(1)),
            ),
        )

        val request = requests.single()
        assertEquals("POST", request.method)
        val route = hallFixture.getJSONObject("routes").getJSONObject("fill")
        assertTrue(request.url.endsWith(route.getString("path")))
        val expected = hallFixture.getJSONObject("fill").getJSONObject("request")
        assertEquals(CanonicalJson.encode(jsonValue(expected)), request.body.toString(Charsets.UTF_8))
        val keys = JSONObject(request.body.toString(Charsets.UTF_8)).keys().asSequence().toSet()
        assertEquals((0 until route.getJSONArray("bodyKeys").length()).map { route.getJSONArray("bodyKeys").getString(it) }.toSet(), keys)
        assertEquals(7, plan.filled)
        assertEquals(2, plan.congregations?.size)
    }

    @Test
    fun `the rotation helper refuses a request the plugin would refuse`() {
        val good = HallDutyFill("2026-10-26", 4, listOf(HallDuty.CLEANING), listOf(HallDutyChoice.Group(2)))
        assertEquals(good, JsonCodec.checkedHallDutyFill(good))
        listOf(
            good.copy(from = "2026-10-27"),
            good.copy(weeks = 0),
            good.copy(weeks = 61),
            good.copy(duties = emptyList()),
            good.copy(duties = listOf(HallDuty.CLEANING, HallDuty.CLEANING)),
            good.copy(pattern = emptyList()),
            good.copy(pattern = List(11) { HallDutyChoice.Group(1) }),
            good.copy(pattern = listOf(HallDutyChoice.Shared)),
            good.copy(pattern = listOf(HallDutyChoice.NotPlanned)),
            good.copy(pattern = listOf(HallDutyChoice.Congregation(0))),
        ).forEach { bad -> assertThrows(IllegalArgumentException::class.java) { JsonCodec.checkedHallDutyFill(bad) } }
    }

    /** A fixture value as the plain maps and lists CanonicalJson encodes. */
    private fun jsonValue(value: Any?): Any? = when (value) {
        JSONObject.NULL, null -> null
        is JSONObject -> value.keys().asSequence().associateWith { jsonValue(value.get(it)) }
        is org.json.JSONArray -> (0 until value.length()).map { jsonValue(value.get(it)) }
        else -> value
    }

    private fun client(
        requests: MutableList<MobileHttpRequest>,
        signingKey: MobileSigningKey = FakeSigningKey,
        nowMillis: () -> Long = System::currentTimeMillis,
        response: suspend (MobileHttpRequest) -> MobileHttpResponse,
    ): MobileApiClient = MobileApiClient(
        sessionStore = FakeSessionStore(session()),
        keyManager = signingKey,
        transport = { request ->
            requests += request
            response(request)
        },
        nowMillis = nowMillis,
    )

    private fun fieldServiceAnswer(month: Int, year: Int): String = JSONObject()
        .put("month", month)
        .put("year", year)
        .put(
            "reports",
            org.json.JSONArray().put(
                JSONObject()
                    .put("id", JSONObject.NULL)
                    .put("participantId", "p-1")
                    .put("groupId", 3)
                    .put("participant", JSONObject().put("firstName", "Zelda").put("lastName", "Vernon"))
                    .put("month", month)
                    .put("year", year)
                    .put("ministry", false)
                    .put("bibleStudies", 0)
                    .put("hours", JSONObject.NULL)
                    .put("pioneerAux", false)
                    .put("remarks", JSONObject.NULL)
                    .put("pioneerStatus", "none"),
            ),
        )
        .put("groups", org.json.JSONArray().put(JSONObject().put("id", 3).put("label", "Group 3")))
        .put("ownParticipantId", JSONObject.NULL)
        .put("ownGroupId", JSONObject.NULL)
        .toString()

    private fun session() = MobileSession(
        server = "https://example.org/wp-json/clm-mobile/v1",
        deviceId = "device-1",
        mode = DeviceMode.ADMIN,
        scopes = listOf("schedule:read", "schedule:swap"),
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

        override fun recoveryRequiredReason(): MobileRecoveryReason? =
            recoveryReason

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

    private class CapturingSigningKey : MobileSigningKey {
        val signed = mutableListOf<ByteArray>()

        override fun publicKeyBase64(mode: DeviceMode): String = "unused"

        override fun sign(bytes: ByteArray, mode: DeviceMode): ByteArray {
            signed += bytes.copyOf()
            return ByteArray(64) { bytes.size.toByte() }
        }

        override fun reset() = Unit
    }
}

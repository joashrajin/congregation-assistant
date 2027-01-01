package za.org.congregationassistant.data

import java.net.URI
import java.net.URLDecoder
import java.nio.file.Files
import java.nio.file.Path
import kotlinx.coroutines.runBlocking
import org.json.JSONArray
import org.json.JSONObject
import org.junit.Assert.assertEquals
import org.junit.Assert.assertFalse
import org.junit.Assert.assertNull
import org.junit.Assert.assertThrows
import org.junit.Assert.assertTrue
import org.junit.Test
import za.org.congregationassistant.ui.AppSession
import za.org.congregationassistant.ui.AppUiState
import za.org.congregationassistant.ui.GroupLeaderFailure
import za.org.congregationassistant.ui.afterFieldServiceRefresh
import za.org.congregationassistant.ui.afterGroupLeaderRefusal
import za.org.congregationassistant.ui.canViewGroupReports
import za.org.congregationassistant.ui.groupLeaderFailure
import za.org.congregationassistant.ui.groupLeaderSaveFailureMessage
import za.org.congregationassistant.ui.groupLeaderSaveInputs
import za.org.congregationassistant.ui.holdsGroupReports
import za.org.congregationassistant.ui.participantLoadGroupReports
import za.org.congregationassistant.ui.screens.fieldServiceRowShowsRemarks
import za.org.congregationassistant.ui.screens.toEditable
import za.org.congregationassistant.ui.screens.validateReportsForSave
import za.org.congregationassistant.ui.withFullLoadFieldService
import za.org.congregationassistant.ui.withoutGroupLeaderReports

/**
 * A group's overseer or assistant reads its field-service reports on his publisher phone,
 * against contracts/fixtures/mobile-group-leader-v1.json, the fixture the plugin and the
 * iPhone/iPad web app are tested with too: what GET /me and GET /field-service say, and the
 * routes and bodies the phone sends. No scope is added for it.
 */
class GroupLeaderContractTest {
    private val fixture = JSONObject(Files.readString(findRepositoryFile("contracts/fixtures/mobile-group-leader-v1.json")))
    private val routes = fixture.getJSONObject("routes")
    private val pdf = "%PDF-1.7\n1 0 obj\n<<>>\nendobj\ntrailer\n%%EOF\n".toByteArray(Charsets.US_ASCII)

    // ---- GET /me ---------------------------------------------------------------------

    @Test
    fun `a group leader's profile names the groups he leads and what he may do`() {
        val profile = JsonCodec.profile(me("meLeader"), expectedMode = DeviceMode.PARTICIPANT)

        assertEquals("dev-philip", profile.deviceId)
        assertEquals(DeviceMode.PARTICIPANT, profile.mode)
        assertEquals(listOf("schedule:read", "assignments:self"), profile.scopes)
        assertEquals("p-philip", profile.participant.id)
        val leader = requireNotNull(profile.groupLeader)
        assertEquals(listOf(LedGroup(3, "Group 2", "overseer")), leader.groups)
        assertTrue(leader.canReadReports)
        assertTrue(leader.canEnterMissingReports)
    }

    @Test
    fun `a publisher who leads no group has no groupLeader`() {
        val profile = JsonCodec.profile(me("meNotLeader"), expectedMode = DeviceMode.PARTICIPANT)

        assertNull(profile.groupLeader)
        assertEquals(listOf("schedule:read", "assignments:self"), profile.scopes)
    }

    @Test
    fun `an assistant overseer is read the same way`() {
        val raw = JSONObject(me("meLeader")).also {
            it.getJSONObject("groupLeader").getJSONArray("groups").getJSONObject(0).put("role", "assistant")
        }.toString()

        assertEquals("assistant", JsonCodec.profile(raw).groupLeader?.groups?.single()?.role)
    }

    @Test
    fun `a missing or malformed groupLeader counts as leading no group, and the profile still loads`() {
        val mutations: List<(JSONObject) -> Unit> = listOf(
            { it.put("groupLeader", JSONObject.NULL) },
            { it.put("groupLeader", true) },
            { it.put("groupLeader", "Group 2") },
            { it.put("groupLeader", JSONArray()) },
            { it.put("groupLeader", JSONObject()) },
            { leader(it).remove("groups") },
            { leader(it).put("groups", JSONArray()) },
            { leader(it).put("groups", JSONArray().put(3)) },
            { leader(it).put("groups", "Group 2") },
            { group(it).put("id", 0) },
            { group(it).put("id", "3") },
            { group(it).put("id", 3.5) },
            { group(it).remove("id") },
            { group(it).put("label", "") },
            { group(it).put("label", "  ") },
            { group(it).put("label", "Group\n2") },
            { group(it).put("label", "G".repeat(161)) },
            { group(it).remove("label") },
            { group(it).put("role", "elder") },
            { group(it).put("role", "Overseer") },
            { group(it).remove("role") },
            { leader(it).getJSONArray("groups").put(JSONObject(group(it).toString())) },
            { leader(it).remove("canReadReports") },
            { leader(it).put("canReadReports", "true") },
            { leader(it).put("canReadReports", 1) },
            { leader(it).put("canReadReports", false) },
            { leader(it).put("canEnterMissingReports", "yes") },
        )
        mutations.forEachIndexed { index, mutate ->
            val raw = JSONObject(me("meLeader")).also(mutate).toString()
            val profile = JsonCodec.profile(raw, expectedMode = DeviceMode.PARTICIPANT)
            assertNull("mutation $index", profile.groupLeader)
            assertEquals("mutation $index", listOf("schedule:read", "assignments:self"), profile.scopes)
        }
    }

    @Test
    fun `a leader without canEnterMissingReports may read but not fill in`() {
        listOf<(JSONObject) -> Unit>(
            { leader(it).remove("canEnterMissingReports") },
            { leader(it).put("canEnterMissingReports", JSONObject.NULL) },
            { leader(it).put("canEnterMissingReports", false) },
        ).forEach { mutate ->
            val leader = requireNotNull(JsonCodec.profile(JSONObject(me("meLeader")).also(mutate).toString()).groupLeader)
            assertTrue(leader.canReadReports)
            assertFalse(leader.canEnterMissingReports)
        }
    }

    @Test
    fun `an administrator phone never leads a group here, whatever the answer says`() {
        val raw = JSONObject(me("meLeader"))
            .put("mode", "admin")
            .put("scopes", JSONArray().put("schedule:read").put("field-service:read").put("field-service:write"))
            .toString()

        val profile = JsonCodec.profile(raw, expectedMode = DeviceMode.ADMIN)

        assertNull(profile.groupLeader)
    }

    @Test
    fun `no scope is added for it, so older apps keep their pairing`() {
        assertTrue(JsonCodec.KNOWN_SERVER_SCOPES.none { "leader" in it || "group" in it })
        val phoneScopes = fixture.getJSONObject("meLeader").getJSONArray("scopes").toStringList()
        assertEquals(listOf("schedule:read", "assignments:self"), phoneScopes)
        // Each route lets the publisher phone in through a scope it already holds.
        val accepted = fixture.getJSONObject("acceptedScopes")
        listOf("list", "report", "save", "remind").forEach { route ->
            val scopes = accepted.getJSONArray(route).toStringList()
            assertTrue(route, "assignments:self" in scopes)
            assertTrue(route, scopes.all { it in JsonCodec.KNOWN_SERVER_SCOPES })
        }
    }

    // ---- GET /field-service -----------------------------------------------------------

    @Test
    fun `the leader's month says so, and which rows he may fill in`() {
        val month = JsonCodec.fieldServiceMonth(fixture.getJSONObject("leaderList").toString())

        assertEquals(11, month.month)
        assertEquals(2026, month.year)
        assertTrue(month.groupLeaderAccess)
        assertFalse(month.canManageFieldServiceMeetings)
        assertEquals(listOf(TerritoryGroup(3, "Group 2")), month.groups)
        assertEquals("p-philip", month.ownParticipantId)
        assertEquals(3, month.ownGroupId)
        assertEquals(listOf("p-thandi", "p-sipho"), month.reports.map { it.participantId })
        assertEquals(listOf("r-thandi", null), month.reports.map { it.id })
        assertEquals(listOf(false, true), month.reports.map { it.canEdit })
        assertEquals(listOf(false, true), month.reports.map { it.canRemind })
        assertEquals(listOf(null, "ready"), month.reports.map { it.remindStatus })
        assertEquals(listOf("Thandi Dlamini", "Sipho Zulu"), month.reports.map { it.displayName })
    }

    @Test
    fun `an older plugin's month has no leader flag, and every row may be changed`() {
        val raw = JSONObject(fixture.getJSONObject("leaderList").toString()).also { json ->
            json.remove("groupLeaderAccess")
            val reports = json.getJSONArray("reports")
            for (index in 0 until reports.length()) reports.getJSONObject(index).remove("canEdit")
        }.toString()

        val month = JsonCodec.fieldServiceMonth(raw)

        assertFalse(month.groupLeaderAccess)
        assertTrue(month.reports.all { it.canEdit })
    }

    @Test
    fun `a row's edit flag that is not true or false is refused`() {
        listOf<Any>("false", 0, JSONObject()).forEach { value ->
            val raw = JSONObject(fixture.getJSONObject("leaderList").toString()).also {
                it.getJSONArray("reports").getJSONObject(0).put("canEdit", value)
            }.toString()
            assertThrows(value.toString(), IllegalArgumentException::class.java) { JsonCodec.fieldServiceMonth(raw) }
        }
        // A null one is read as an older plugin's.
        val raw = JSONObject(fixture.getJSONObject("leaderList").toString()).also {
            it.getJSONArray("reports").getJSONObject(0).put("canEdit", JSONObject.NULL)
        }.toString()
        assertTrue(JsonCodec.fieldServiceMonth(raw).reports[0].canEdit)
    }

    // ---- routes and bodies -------------------------------------------------------------

    @Test
    fun `the month is a signed GET on the fixture's route, with inactive publishers as admin phones ask`() = runBlocking {
        val requests = mutableListOf<MobileHttpRequest>()
        val client = client(requests) { MobileHttpResponse(200, fixture.getJSONObject("leaderList").toString()) }

        assertTrue(client.fieldService(11, 2026).groupLeaderAccess)
        assertTrue(client.latestDueFieldService().groupLeaderAccess)

        assertEquals(2, requests.size)
        val listed = route("list").getJSONArray("query").toStringList().toSet()
        requests.forEach { request ->
            assertEquals(route("list").getString("method"), request.method)
            assertEquals(route("list").getString("path"), URI(request.url).path.removePrefix("/wp-json"))
            assertTrue(request.body.isEmpty())
            assertEquals("Bearer access-token", request.headers["Authorization"])
            assertTrue(request.headers.containsKey("X-CLM-Signature"))
            val query = query(request.url)
            assertTrue("sends ${query.keys}, outside $listed", listed.containsAll(query.keys))
            assertEquals("1", query["includeInactive"])
        }
        assertEquals(mapOf("month" to "11", "year" to "2026", "includeInactive" to "1"), query(requests[0].url))
        // WordPress's latest due month: no month named.
        assertEquals(mapOf("includeInactive" to "1"), query(requests[1].url))
    }

    @Test
    fun `the PDF is a signed GET on the fixture's report route`() = runBlocking {
        val requests = mutableListOf<MobileHttpRequest>()
        val client = MobileApiClient(
            sessionStore = FakeSessionStore(session()),
            keyManager = FakeSigningKey,
            transport = { error("JSON transport must not receive a PDF") },
            binaryTransport = { request ->
                requests += request
                MobileBinaryHttpResponse(200, pdf.copyOf(), "application/pdf")
            },
        )

        client.fieldServiceReportPdf(11, 2026, null)
        client.fieldServiceReportPdf(11, 2026, 3)

        val listed = route("report").getJSONArray("query").toStringList().toSet()
        requests.forEach { request ->
            assertEquals(route("report").getString("method"), request.method)
            assertEquals(route("report").getString("path"), URI(request.url).path.removePrefix("/wp-json"))
            assertTrue(listed.containsAll(query(request.url).keys))
        }
        assertEquals(mapOf("month" to "11", "year" to "2026", "groupId" to "3"), query(requests[1].url))
    }

    @Test
    fun `a leader's fill-in sends the fixture's body, as an administrator's save does`() = runBlocking {
        val requests = mutableListOf<MobileHttpRequest>()
        val client = client(requests) { MobileHttpResponse(200, """{"saved":1,"cleared":0}""") }
        val body = fixture.getJSONObject("leaderSave").getJSONObject("body")
        val item = body.getJSONArray("reports").getJSONObject(0)

        val result = client.saveFieldService(
            body.getInt("month"),
            body.getInt("year"),
            listOf(
                FieldServiceReportInput(
                    participantId = item.getString("participantId"),
                    groupId = 3,
                    ministry = item.getBoolean("ministry"),
                    bibleStudies = item.getInt("bibleStudies"),
                    hours = null,
                    pioneerAux = item.getBoolean("pioneerAux"),
                    remarks = item.getString("remarks"),
                    clear = false,
                ),
            ),
        )

        assertEquals(FieldServiceSaveResult(saved = 1, cleared = 0), result)
        val request = requests.single()
        assertEquals(route("save").getString("method"), request.method)
        assertEquals(route("save").getString("path"), URI(request.url).path.removePrefix("/wp-json"))
        val sent = JSONObject(String(request.body, Charsets.UTF_8))
        assertEquals(body.getInt("month"), sent.getInt("month"))
        assertEquals(body.getInt("year"), sent.getInt("year"))
        val sentItem = sent.getJSONArray("reports").getJSONObject(0)
        // Every key the fixture names, with its value; beside them only what an administrator's
        // save sends too: the row's group, and clear, which is never true from a leader's phone.
        item.keys().forEach { key -> assertEquals(key, item.opt(key), sentItem.opt(key)) }
        assertEquals(item.keys().asSequence().toSet() + setOf("groupId", "clear"), sentItem.keys().asSequence().toSet())
        assertEquals(3, sentItem.getInt("groupId"))
        assertFalse(sentItem.getBoolean("clear"))
    }

    @Test
    fun `a reminder is a signed POST of the fixture's body`() = runBlocking {
        val requests = mutableListOf<MobileHttpRequest>()
        val remind = fixture.getJSONObject("leaderRemind")
        val client = client(requests) { MobileHttpResponse(200, remind.getJSONObject("answer").toString()) }
        val body = remind.getJSONObject("body")

        val result = client.remindFieldService(
            body.getInt("month"),
            body.getInt("year"),
            body.getJSONArray("participantIds").toStringList(),
        )

        assertEquals(1, result.sent)
        assertEquals(mapOf("p-sipho" to "sent"), result.statuses)
        val request = requests.single()
        assertEquals(route("remind").getString("method"), request.method)
        assertEquals(route("remind").getString("path"), URI(request.url).path.removePrefix("/wp-json"))
        val sent = JSONObject(String(request.body, Charsets.UTF_8))
        assertEquals(body.keys().asSequence().toSet(), sent.keys().asSequence().toSet())
        body.keys().forEach { key -> assertEquals(key, body.get(key).toString(), sent.get(key).toString()) }
    }

    @Test
    fun `a leader's fill-in carries no remarks, so the rows he fills in have no comments box and send them empty`() {
        val notes = fixture.getJSONObject("leaderSave").getJSONArray("notes").toStringList().joinToString(" ")
        assertTrue(notes.contains("A leader's fill-in carries no remarks"))
        assertTrue(notes.contains("send remarks as an empty string"))
        val item = fixture.getJSONObject("leaderSave").getJSONObject("body").getJSONArray("reports").getJSONObject(0)
        assertEquals("", item.getString("remarks"))
        assertTrue(fixture.getJSONObject("errors").getJSONObject("fillInRules").getJSONArray("codes").toStringList().contains("remarks_not_allowed"))

        val month = JsonCodec.fieldServiceMonth(fixture.getJSONObject("leaderList").toString())
        val (thandi, sipho) = month.reports
        // The row he may fill in has no comments box; a saved report shows what WordPress sent.
        assertFalse(fieldServiceRowShowsRemarks(month, sipho))
        assertTrue(fieldServiceRowShowsRemarks(month, thandi))
        // So is an unsent row of a month he may no longer fill in: nothing was sent to show.
        assertFalse(fieldServiceRowShowsRemarks(month, sipho.copy(canEdit = false)))
        // An administrator's page is unchanged.
        val admin = month.copy(groupLeaderAccess = false)
        assertTrue(admin.reports.all { fieldServiceRowShowsRemarks(admin, it) })

        // Whatever a row holds, the leader's save sends remarks as "", as the fixture's body does.
        val typed = sipho.toEditable().copy(bibleStudies = "1", remarks = "Was ill")
        val inputs = listOf(thandi.toEditable(), typed).validateReportsForSave(groupLeaderAccess = true).inputs
        assertEquals(item.getString("remarks"), inputs.single().remarks)
        assertEquals("", groupLeaderSaveInputs(month, listOf(inputs.single().copy(remarks = "Was ill"))).single().remarks)
        // Remarks alone are nothing to send.
        assertEquals(
            "No changes to save.",
            listOf(sipho.toEditable().copy(remarks = "Was ill")).validateReportsForSave(groupLeaderAccess = true).error,
        )
        // An administrator's save still sends them.
        assertEquals("Was ill", listOf(typed).validateReportsForSave(groupLeaderAccess = false).inputs.single().remarks)
    }

    @Test
    fun `WordPress's refusal of remarks on a fill-in is shown in its words`() = runBlocking {
        val rules = fixture.getJSONObject("errors").getJSONObject("fillInRules")
        val message = "Comments can't be added to a report you fill in. Tell the secretary directly."
        val client = client(mutableListOf()) {
            MobileHttpResponse(
                rules.getInt("status"),
                JSONObject().put("code", "clm_remarks_not_allowed").put("message", message).toString(),
            )
        }
        val failure = assertThrows(ApiException::class.java) {
            runBlocking { client.saveFieldService(11, 2026, emptyList()) }
        }
        assertEquals(400, failure.status)
        // Not a refusal that reloads the month or drops the section: the typed rows stay.
        assertEquals(GroupLeaderFailure.OTHER, groupLeaderFailure(failure))
        assertEquals(message, groupLeaderSaveFailureMessage(failure))
        rules.getJSONArray("codes").toStringList().forEach { code ->
            assertEquals(code, "Refused.", groupLeaderSaveFailureMessage(ApiException(rules.getInt("status"), "clm_$code", "Refused.")))
        }
    }

    @Test
    fun `WordPress's refusals keep their status and code`() = runBlocking {
        val errors = fixture.getJSONObject("errors")
        listOf("notLeader", "outsideGroups", "alreadySent", "monthClosed").forEach { name ->
            val error = errors.getJSONObject(name)
            val client = client(mutableListOf()) {
                MobileHttpResponse(
                    error.getInt("status"),
                    JSONObject().put("code", error.getString("code")).put("message", "Refused").toString(),
                )
            }
            val failure = assertThrows(ApiException::class.java) { runBlocking { client.fieldService(11, 2026) } }
            assertEquals(name, error.getInt("status"), failure.status)
            assertEquals(name, error.getString("code"), failure.code.removePrefix("clm_"))
        }
    }

    @Test
    fun `a closed month's refusal keeps the typed rows and shows WordPress's message`() = runBlocking {
        val closed = fixture.getJSONObject("errors").getJSONObject("monthClosed")
        assertEquals(409, closed.getInt("status"))
        assertEquals("report_month_closed", closed.getString("code"))
        val message = "Reports can be sent only for last month or this month."
        val client = client(mutableListOf()) {
            MobileHttpResponse(
                closed.getInt("status"),
                JSONObject().put("code", "clm_" + closed.getString("code")).put("message", message).toString(),
            )
        }
        val failure = assertThrows(ApiException::class.java) {
            runBlocking { client.saveFieldService(8, 2026, emptyList()) }
        }
        // Not a refusal that reloads the month or drops the section: shown as WordPress says it.
        assertEquals(GroupLeaderFailure.OTHER, groupLeaderFailure(failure))
        assertEquals(message, groupLeaderSaveFailureMessage(failure))
    }

    @Test
    fun `only 403 group_leader_required drops the group section, a 500 keeps it and the typed rows`() = runBlocking {
        val notes = fixture.getJSONArray("errorNotes").toStringList().joinToString(" ")
        assertTrue(notes.contains("500 clm_internal_error"))
        assertTrue(notes.contains("Only 403 group_leader_required means he no longer leads a group."))
        val month = JsonCodec.fieldServiceMonth(fixture.getJSONObject("leaderList").toString())
        val leader = AppUiState(
            session = AppSession("dev-philip", DeviceMode.PARTICIPANT, listOf("schedule:read", "assignments:self")),
            profile = JsonCodec.profile(me("meLeader"), expectedMode = DeviceMode.PARTICIPANT),
            deviceSecure = true,
            loading = false,
            fieldService = month,
            fieldServiceUnsaved = true,
        )
        fun answer(status: Int, code: String): ApiException {
            val client = client(mutableListOf()) {
                MobileHttpResponse(status, JSONObject().put("code", code).put("message", "Refused").toString())
            }
            return assertThrows(ApiException::class.java) { runBlocking { client.fieldService(11, 2026) } }
        }

        // WordPress could not read the leadership: an ordinary failure, to try again.
        val internal = answer(500, "clm_internal_error")
        assertEquals(500, internal.status)
        assertEquals(GroupLeaderFailure.OTHER, groupLeaderFailure(internal))
        assertNull(leader.afterGroupLeaderRefusal(groupLeaderFailure(internal), ownLoad = false, fullLoadRunning = false))
        assertNull(groupLeaderSaveFailureMessage(internal))
        assertEquals("The congregation server could not complete the request. Please try again.", internal.userMessage)
        val refreshed = requireNotNull(
            leader.copy(fieldServiceLoading = true)
                .afterFieldServiceRefresh("dev-philip", "dev-philip", Result.failure(internal), null, { it.message.orEmpty() }),
        )
        assertEquals(month, refreshed.fieldService)
        assertTrue(refreshed.fieldServiceUnsaved)
        assertTrue(refreshed.canViewGroupReports())
        assertFalse(refreshed.fieldServiceLoading)

        // He no longer leads a group: the section, the month and what he typed go.
        val notLeader = answer(403, "clm_group_leader_required")
        assertEquals(GroupLeaderFailure.NOT_LEADER, groupLeaderFailure(notLeader))
        val dropped = requireNotNull(leader.afterGroupLeaderRefusal(GroupLeaderFailure.NOT_LEADER, ownLoad = false, fullLoadRunning = false)).state
        assertNull(dropped.fieldService)
        assertFalse(dropped.fieldServiceUnsaved)
        assertNull(dropped.profile?.groupLeader)
        assertFalse(dropped.canViewGroupReports())
        // Another 403 is not that.
        assertEquals(GroupLeaderFailure.OTHER, groupLeaderFailure(answer(403, "clm_mobile_scope_forbidden")))
    }

    @Test
    fun `a failed GET me keeps the group section and the typed rows, a GET me naming no group drops them`() = runBlocking {
        val notes = fixture.getJSONArray("errorNotes").toStringList().joinToString(" ")
        assertTrue(notes.contains("the field-service routes and GET /me answer 500 clm_internal_error"))
        assertTrue(notes.contains("never a /me without groupLeader"))
        val month = JsonCodec.fieldServiceMonth(fixture.getJSONObject("leaderList").toString())
        val shown = AppUiState(
            session = AppSession("dev-philip", DeviceMode.PARTICIPANT, listOf("schedule:read", "assignments:self")),
            profile = JsonCodec.profile(me("meLeader"), expectedMode = DeviceMode.PARTICIPANT),
            deviceSecure = true,
            loading = true,
            fieldService = month,
            fieldServiceYear = 2026,
            fieldServiceMonthValue = 11,
            fieldServiceUnsaved = true,
        )
        // As the participant load ends (AppViewModel.loadParticipantData): the profile it keeps and
        // whether group reports still show come from participantLoadGroupReports, the function the
        // load calls; the month follows that.
        fun afterLoad(answer: DeviceProfile?): AppUiState {
            val (next, allowed) = participantLoadGroupReports(
                answer = answer,
                shown = shown.profile,
                refusedSinceAnswer = false,
                sessionScopes = shown.session?.scopes.orEmpty(),
                deviceSecure = true,
            )
            val dropped = if (!allowed && shown.holdsGroupReports()) shown.withoutGroupLeaderReports(dropLeadership = false) else shown
            return dropped.copy(profile = next, loading = false).withFullLoadFieldService(allowed = allowed, answer = null, picked = null)
        }

        // WordPress could not read the leadership, or /me failed for any other reason.
        listOf(500 to "clm_internal_error", 502 to "clm_bad_gateway").forEach { (status, code) ->
            val client = client(mutableListOf()) {
                MobileHttpResponse(status, JSONObject().put("code", code).put("message", "Refused").toString())
            }
            val failure = assertThrows(ApiException::class.java) { runBlocking { client.profile() } }
            assertEquals(GroupLeaderFailure.OTHER, groupLeaderFailure(failure))
            val kept = afterLoad(null)
            assertEquals(code, shown.profile, kept.profile)
            assertEquals(code, month, kept.fieldService)
            assertTrue(code, kept.fieldServiceUnsaved)
            assertTrue(code, kept.canViewGroupReports())
        }
        // An answered /me that names no group: the section, the month and what he typed go.
        val gone = afterLoad(JsonCodec.profile(me("meNotLeader"), expectedMode = DeviceMode.PARTICIPANT))
        assertNull(gone.profile?.groupLeader)
        assertNull(gone.fieldService)
        assertFalse(gone.fieldServiceUnsaved)
        assertFalse(gone.canViewGroupReports())
        // One that still names his group keeps them.
        val confirmed = afterLoad(JsonCodec.profile(me("meLeader"), expectedMode = DeviceMode.PARTICIPANT))
        assertEquals(month, confirmed.fieldService)
        assertTrue(confirmed.fieldServiceUnsaved)

        // A refusal since /me answered wins over the group it still names.
        val refusedSince = participantLoadGroupReports(
            answer = JsonCodec.profile(me("meLeader"), expectedMode = DeviceMode.PARTICIPANT),
            shown = shown.profile,
            refusedSinceAnswer = true,
            sessionScopes = shown.session?.scopes.orEmpty(),
            deviceSecure = true,
        )
        assertNull(refusedSince.profile?.groupLeader)
        assertFalse(refusedSince.allowed)
        // Without a screen lock the section does not show, whatever /me said.
        assertFalse(
            participantLoadGroupReports(null, shown.profile, false, shown.session?.scopes.orEmpty(), deviceSecure = false).allowed,
        )

        // The load uses that function with /me's answer and the profile shown, and the month
        // follows it.
        val load = Files.readString(findRepositoryFile("android-app/app/src/main/java/za/org/congregationassistant/ui/AppViewModel.kt"))
            .substringAfter("private suspend fun loadParticipantData(")
            .substringBefore("private fun loadedTerritoryServant(")
            .replace(Regex("\\s+"), " ")
        assertTrue(load.contains("participantLoadGroupReports( answer = profileResult.getOrNull(), shown = state.profile,"))
        assertTrue(load.contains("if (!groupReportsAllowed && state.holdsGroupReports()) dropGroupReports(dropLeadership = false)"))
        assertTrue(load.contains(".withFullLoadFieldService(allowed = groupReportsAllowed, answer = null, picked = null)"))
    }

    // ---- harness -------------------------------------------------------------------

    /** A /me example from the fixture, with the expiry times every real answer carries. */
    private fun me(name: String): String =
        JSONObject(fixture.getJSONObject(name).toString())
            .put("accessExpiresAt", "2030-01-01 00:15:00")
            .put("refreshExpiresAt", "2030-01-31 00:00:00")
            .toString()

    private fun leader(json: JSONObject): JSONObject = json.getJSONObject("groupLeader")

    private fun group(json: JSONObject): JSONObject = leader(json).getJSONArray("groups").getJSONObject(0)

    private fun route(name: String): JSONObject = routes.getJSONObject(name)

    private fun query(url: String): Map<String, String> =
        URI(url).rawQuery.orEmpty().split('&').filter(String::isNotEmpty).associate { pair ->
            val (key, value) = pair.split('=', limit = 2).let { it[0] to it.getOrElse(1) { "" } }
            URLDecoder.decode(key, Charsets.UTF_8) to URLDecoder.decode(value, Charsets.UTF_8)
        }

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
        deviceId = "dev-philip",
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

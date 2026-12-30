package za.org.congregationassistant.data

import java.nio.file.Files
import java.nio.file.Path
import kotlinx.coroutines.runBlocking
import org.json.JSONArray
import org.json.JSONObject
import org.junit.Assert.assertArrayEquals
import org.junit.Assert.assertEquals
import org.junit.Assert.assertFalse
import org.junit.Assert.assertNull
import org.junit.Assert.assertThrows
import org.junit.Assert.assertTrue
import org.junit.Test

/**
 * The territory servant's phone tools against contracts/fixtures/mobile-territory-servant-v1.json,
 * the fixture the plugin and the iPhone/iPad web app are tested with too: the answer the phone
 * reads, and every route and request body it sends.
 */
class TerritoryServantContractTest {
    private val fixture = JSONObject(Files.readString(findRepositoryFile("contracts/fixtures/mobile-territory-servant-v1.json")))
    private val routes = fixture.getJSONObject("routes")
    private val pdf = "%PDF-1.7\n1 0 obj\n<<>>\nendobj\ntrailer\n%%EOF\n".toByteArray(Charsets.US_ASCII)

    // ---- GET /territory-servant -------------------------------------------------

    @Test
    fun `a territory servant's answer is read in full`() {
        val servant = requireNotNull(JsonCodec.territoryServant(fixture.getJSONObject("servant").toString()))

        assertEquals("2030-01-01", servant.today)
        assertEquals(2030, servant.currentServiceYear)
        assertEquals(listOf(2030, 2029, 2028, 2027, 2026, 2025), servant.recordServiceYears)
        assertEquals("Africa/Johannesburg", servant.timeZone)
        assertEquals(TerritoryAccessMode.ALL, servant.portfolio.accessMode)
        assertEquals(listOf(TerritoryGroup(1, "Group 1"), TerritoryGroup(2, "Group 2")), servant.portfolio.groups)
        assertEquals(listOf("terr-1", "terr-2", "terr-3", "terr-4"), servant.portfolio.cards.map { it.territoryId })
        assertEquals(
            listOf("house_to_house", "house_to_house", "business", "house_to_house"),
            servant.portfolio.cards.map { it.territoryType },
        )
        assertEquals(servant.portfolio.cards.map { it.territoryId }, servant.cardStates.map { it.territoryId })
        assertEquals(
            listOf(
                TerritoryServantCardState("terr-1", 1, false, TerritoryCardHolder("group", "Group 1", "2029-11-02", false)),
                TerritoryServantCardState(
                    "terr-2",
                    2,
                    false,
                    TerritoryCardHolder("circuit_overseer", "Brother Visiting", "2029-12-15", false),
                ),
                TerritoryServantCardState("terr-3", 2, true, null),
                TerritoryServantCardState("terr-4", null, false, null),
            ),
            servant.cardStates,
        )
        assertEquals(listOf("req-1", "req-2", "req-3"), servant.requests.map { it.id })
        assertNull(servant.requests[0].territoryId)
        assertNull(servant.requests[0].territoryType)
        // A note keeps its line break.
        assertEquals("Need a card for Saturday\nNorth side please", servant.requests[0].note)
        assertEquals("terr-3", servant.requests[1].territoryId)
        assertEquals(TerritoryType.BUSINESS, servant.requests[1].territoryType)
        assertEquals(TerritoryType.HOUSE_TO_HOUSE, servant.requests[2].territoryType)
        assertEquals("declined", servant.requests[2].status)
        assertEquals(servant.cardStates[2], servant.cardState("terr-3"))

        // Older server responses omitting territoryType fall back to house_to_house for named cards.
        val legacyServantJson = JSONObject(fixture.getJSONObject("servant").toString())
        legacyServantJson.getJSONArray("requests").getJSONObject(1).remove("territoryType")
        val legacyServant = requireNotNull(JsonCodec.territoryServant(legacyServantJson.toString()))
        assertEquals(TerritoryType.HOUSE_TO_HOUSE, legacyServant.requests[1].territoryType)
    }

    @Test
    fun `any other phone is told it is not a territory servant's`() {
        assertNull(JsonCodec.territoryServant(fixture.getJSONObject("notServant").toString()))
    }

    @Test
    fun `no scope is added for it, so older apps keep their pairing`() {
        assertTrue(JsonCodec.KNOWN_SERVER_SCOPES.none { "servant" in it })
        // A participant login still can't hold a territory scope.
        val participant = JSONObject()
            .put("deviceId", "device-1")
            .put("mode", "participant")
            .put("scopes", JSONArray().put("schedule:read").put("assignments:self").put("territories:manage"))
            .put("accessToken", "a".repeat(43))
            .put("accessExpiresAt", "2030-01-01 00:15:00")
            .put("refreshToken", "b".repeat(43))
            .put("refreshExpiresAt", "2030-01-31 00:00:00")
        assertThrows(IllegalArgumentException::class.java) {
            JsonCodec.credentials("https://example.org/wp-json/clm-mobile/v1", participant.toString(), expectedMode = DeviceMode.PARTICIPANT)
        }
    }

    @Test
    fun `an answer that is wrong anywhere is refused, never partly shown`() {
        val mutations: List<(JSONObject) -> Unit> = listOf(
            { it.put("contractVersion", 2) },
            { it.remove("contractVersion") },
            { it.put("isTerritoryServant", "true") },
            { it.remove("isTerritoryServant") },
            { it.remove("today") },
            { it.put("today", "2030-02-30") },
            { it.put("currentServiceYear", 1999) },
            { it.put("currentServiceYear", "2030") },
            { it.put("recordServiceYears", JSONArray()) },
            { it.put("recordServiceYears", JSONArray().put(2030).put(2030)) },
            { it.put("recordServiceYears", JSONArray().put("2030")) },
            { it.put("recordServiceYears", JSONArray().put(2030.5)) },
            { it.remove("timeZone") },
            { it.put("timeZone", "") },
            { it.put("timeZone", "+02:00 ") },
            { it.put("timeZone", JSONObject.NULL) },
            { it.put("timeZone", 120) },
            { it.put("timeZone", true) },
            { it.put("timeZone", JSONArray().put("UTC")) },
            { it.remove("portfolio") },
            { it.getJSONObject("portfolio").put("accessMode", "allocated") },
            { it.getJSONObject("portfolio").getJSONArray("cards").getJSONObject(0).put("territoryId", "../x") },
            { it.remove("cardStates") },
            { it.getJSONArray("cardStates").remove(3) },
            { states(it).put(JSONObject(states(it).getJSONObject(3).toString())) },
            {
                // Same cards, another order.
                val first = states(it).getJSONObject(0)
                states(it).put(0, states(it).getJSONObject(1))
                states(it).put(1, first)
            },
            { states(it).getJSONObject(2).put("groupId", 0) },
            { states(it).getJSONObject(2).put("groupId", "2") },
            { states(it).getJSONObject(2).remove("groupId") },
            { states(it).getJSONObject(2).put("issuable", 1) },
            { states(it).getJSONObject(2).remove("issuable") },
            { states(it).getJSONObject(2).remove("holder") },
            { states(it).getJSONObject(2).put("holder", "Group 2") },
            { states(it).getJSONObject(0).getJSONObject("holder").put("type", "visitor") },
            { states(it).getJSONObject(0).getJSONObject("holder").put("since", "2029-11-31") },
            { states(it).getJSONObject(0).getJSONObject("holder").remove("isYou") },
            // A card someone has can't also be free to give out.
            { states(it).getJSONObject(0).put("issuable", true) },
            { states(it).put(2, "terr-3") },
            { it.remove("requests") },
            { it.getJSONArray("requests").getJSONObject(1).put("id", "req-1") },
            { it.getJSONArray("requests").getJSONObject(0).put("status", "pending") },
            { it.getJSONArray("requests").getJSONObject(0).put("groupId", 0) },
        )
        mutations.forEachIndexed { index, mutate ->
            val raw = JSONObject(fixture.getJSONObject("servant").toString()).also(mutate).toString()
            assertThrows("mutation $index", RuntimeException::class.java) { JsonCodec.territoryServant(raw) }
        }
        assertThrows(IllegalArgumentException::class.java) {
            JsonCodec.territoryServant(fixture.getJSONObject("servant").toString() + " {}")
        }
    }

    @Test
    fun `the site time zone is an IANA name or a fixed offset, as wp_timezone_string gives it`() {
        listOf(
            "Africa/Johannesburg",
            "UTC",
            "Europe/London",
            "America/Argentina/Buenos_Aires",
            "America/Port-au-Prince",
            "Etc/GMT+5",
            "Etc/GMT-14",
            "+02:00",
            "-05:30",
            "+05:45",
            "+00:00",
            "+14:00",
            "-14:00",
            // Well formed but unknown to this phone: accepted, and its days show in UTC.
            "Mars/Olympus_Mons",
            "A".repeat(64),
        ).forEach { zone ->
            assertEquals(zone, JsonCodec.territoryServant(withTimeZone(zone))?.timeZone)
        }
    }

    @Test
    fun `a site time zone of any other shape is refused`() {
        listOf(
            "",
            " ",
            "A".repeat(65),
            " Africa/Johannesburg",
            "Africa/Johannesburg ",
            "Africa/Johannesburg\n",
            "Africa//Johannesburg",
            "/Africa/Johannesburg",
            "Africa/Johannesburg/",
            "../etc/passwd",
            "Africa/../Johannesburg",
            "1Africa/Johannesburg",
            "_UTC",
            "Europe/Lon don",
            "Africa\\Johannesburg",
            "Africa/Jóhannesburg",
            "+02",
            "+2:00",
            "02:00",
            "+0200",
            "+02:60",
            "+15:00",
            "-15:00",
            "+02:00:00",
            "UTC+02:00",
            "+٠٢:٠٠",
        ).forEach { zone ->
            assertThrows(zone, IllegalArgumentException::class.java) { JsonCodec.territoryServant(withTimeZone(zone)) }
        }
    }

    @Test
    fun `the servant list takes the fixture's limits exactly, and refuses one more`() {
        val limits = fixture.getJSONObject("limits")
        val maxRequests = limits.getInt("maxRequests")
        val maxCards = limits.getInt("maxCards")
        assertEquals(500, maxRequests)
        assertEquals(500, maxCards)

        fun withRequests(count: Int): String {
            val servant = JSONObject(fixture.getJSONObject("servant").toString())
            val template = servant.getJSONArray("requests").getJSONObject(0)
            val requests = JSONArray()
            repeat(count) { index -> requests.put(JSONObject(template.toString()).put("id", "req-${index + 1}")) }
            return servant.put("requests", requests).toString()
        }
        assertEquals(maxRequests, JsonCodec.territoryServant(withRequests(maxRequests))?.requests?.size)
        assertThrows(IllegalArgumentException::class.java) { JsonCodec.territoryServant(withRequests(maxRequests + 1)) }

        fun withCards(count: Int): String {
            val servant = JSONObject(fixture.getJSONObject("servant").toString())
            val portfolio = servant.getJSONObject("portfolio")
            val cardTemplate = portfolio.getJSONArray("cards").getJSONObject(2)
            val stateTemplate = servant.getJSONArray("cardStates").getJSONObject(2)
            val cards = JSONArray()
            val states = JSONArray()
            repeat(count) { index ->
                val id = "terr-${index + 1}"
                cards.put(JSONObject(cardTemplate.toString()).put("territoryId", id).put("number", index + 1))
                states.put(JSONObject(stateTemplate.toString()).put("territoryId", id))
            }
            portfolio.put("cards", cards)
            return servant.put("cardStates", states).toString()
        }
        assertEquals(maxCards, JsonCodec.territoryServant(withCards(maxCards))?.cardStates?.size)
        assertThrows(IllegalArgumentException::class.java) { JsonCodec.territoryServant(withCards(maxCards + 1)) }
    }

    // ---- routes and request bodies ------------------------------------------------

    @Test
    fun `the servant's own list and card are signed GETs on the fixture's routes`() = runBlocking {
        val requests = mutableListOf<MobileHttpRequest>()
        val client = client(requests) { request ->
            when {
                request.url.endsWith("/territory-servant") -> MobileHttpResponse(200, fixture.getJSONObject("servant").toString())
                request.url.endsWith("/territory-servant/cards/terr-1") -> MobileHttpResponse(200, fixture.getJSONObject("card").toString())
                else -> error("Unexpected request: $request")
            }
        }

        assertEquals(4, client.territoryServant()?.cardStates?.size)
        val card = client.territoryServantCard("terr-1")

        assertEquals("terr-1", card.territoryId)
        assertEquals(listOf("Old Main Road", "Knoll Falls Road"), card.highlightedRoads)
        assertEquals(1_600, card.mapCard?.width)
        assertEquals(listOf(url("state"), url("card", "terr-1")), requests.map { it.url })
        requests.forEach { request ->
            assertEquals("GET", request.method)
            assertTrue(request.body.isEmpty())
            assertEquals("Bearer access-token", request.headers["Authorization"])
            assertTrue(request.headers.containsKey("X-CLM-Signature"))
        }
        assertEquals("GET", route("state").getString("method"))
        assertEquals("GET", route("card").getString("method"))
        assertThrows(IllegalArgumentException::class.java) { runBlocking { client.territoryServantCard("../terr-1") } }
        assertEquals(2, requests.size)
    }

    @Test
    fun `the servant's picture comes from the servant's preview route`() = runBlocking {
        val requests = mutableListOf<MobileHttpRequest>()
        val jpeg = jpeg()
        val client = MobileApiClient(
            sessionStore = FakeSessionStore(session()),
            keyManager = FakeSigningKey,
            transport = { error("JSON transport must not receive a preview") },
            binaryTransport = { request ->
                requests += request
                MobileBinaryHttpResponse(200, jpeg.copyOf(), "image/jpeg")
            },
        )
        val reference = TerritoryMapCardReference(CanonicalJson.sha256Hex(jpeg), jpeg.size, 1_600, 800, "2029-09-01 10:00:00")

        val image = client.territoryServantMapCard("terr-1", reference)

        assertArrayEquals(jpeg, image)
        assertEquals("GET", route("preview").getString("method"))
        assertEquals(url("preview", "terr-1"), requests.single().url)
    }

    @Test
    fun `giving out sends exactly the fixture's bodies, the name only for the circuit overseer`() = runBlocking {
        val requests = mutableListOf<MobileHttpRequest>()
        val client = client(requests) { MobileHttpResponse(200, fixture.getJSONObject("issueResponse").toString()) }

        val toGroup = client.giveOutTerritoryCard(
            TerritoryIssueInput("terr-3", "group", circuitOverseerName = "Ignored for a group", dateAssigned = "2030-01-01"),
        )
        client.giveOutTerritoryCard(TerritoryIssueInput("terr-3", "circuit_overseer", " Brother Visiting ", "2030-01-01"))

        assertEquals(ApprovedTerritoryAssignment("asg-9", "terr-3"), toGroup)
        assertWrite(requests[0], "issue", "terr-3", fixture.getJSONObject("issueGroupRequest"))
        assertWrite(requests[1], "issue", "terr-3", fixture.getJSONObject("issueCircuitOverseerRequest"))
        assertBodyKeysListed(requests, "issue")
    }

    @Test
    fun `giving out refuses what WordPress would refuse before sending`() = runBlocking {
        val requests = mutableListOf<MobileHttpRequest>()
        val client = client(requests) { MobileHttpResponse(200, fixture.getJSONObject("issueResponse").toString()) }
        listOf(
            TerritoryIssueInput("terr-3", "overseer", null, "2030-01-01"),
            TerritoryIssueInput("terr-3", "circuit_overseer", " ", "2030-01-01"),
            TerritoryIssueInput("terr-3", "circuit_overseer", "B".repeat(191), "2030-01-01"),
            TerritoryIssueInput("terr-3", "group", null, "2030-1-1"),
            TerritoryIssueInput("terr-3", "group", null, "2030-02-30"),
            TerritoryIssueInput("../terr-3", "group", null, "2030-01-01"),
        ).forEach { input ->
            assertThrows(IllegalArgumentException::class.java) { runBlocking { client.giveOutTerritoryCard(input) } }
        }
        assertEquals(0, requests.size)
        // A name that fills the whole column is sent.
        client.giveOutTerritoryCard(TerritoryIssueInput("terr-3", "circuit_overseer", "B".repeat(190), null))
        assertEquals(setOf("assigneeType", "circuitOverseerName"), JSONObject(String(requests.single().body)).keys().asSequence().toSet())
    }

    @Test
    fun `marking returned sends exactly the fixture's body`() = runBlocking {
        val requests = mutableListOf<MobileHttpRequest>()
        val client = client(requests) { MobileHttpResponse(200, fixture.getJSONObject("returnResponse").toString()) }

        val returned = client.returnTerritoryCard(TerritoryReturnInput("terr-1", "2030-01-01"))

        assertEquals(CompletedTerritoryAssignment("asg-1", "terr-1", "2030-01-01"), returned)
        assertWrite(requests.single(), "return", "terr-1", fixture.getJSONObject("returnRequest"))
        assertBodyKeysListed(requests, "return")
        // The date always goes with it (never an empty body), and only a real date.
        assertEquals(setOf("dateCompleted"), JSONObject(String(requests.single().body)).keys().asSequence().toSet())
        listOf("", "2030-1-1", "2030-02-30").forEach { date ->
            assertThrows(IllegalArgumentException::class.java) {
                runBlocking { client.returnTerritoryCard(TerritoryReturnInput("terr-1", date)) }
            }
        }
        assertEquals(1, requests.size)
    }

    @Test
    fun `approving names the card only for a request that names none`() = runBlocking {
        val requests = mutableListOf<MobileHttpRequest>()
        val client = client(requests) { MobileHttpResponse(200, fixture.getJSONObject("approveResponse").toString()) }

        val approved = client.approveTerritoryRequestAsServant(
            TerritoryServantApprovalInput("req-1", "group", null, "2030-01-01", territoryId = "terr-3"),
        )
        client.approveTerritoryRequestAsServant(
            TerritoryServantApprovalInput("req-2", "group", null, "2030-01-01", territoryId = null),
        )

        assertEquals(ApprovedTerritoryAssignment("asg-10", "terr-3"), approved)
        assertWrite(requests[0], "approve", "req-1", fixture.getJSONObject("approveOpenEndedRequest"))
        assertWrite(requests[1], "approve", "req-2", fixture.getJSONObject("approveSpecificCardRequest"))
        assertBodyKeysListed(requests, "approve")
    }

    @Test
    fun `declining sends no body, like the other decline`() = runBlocking {
        val requests = mutableListOf<MobileHttpRequest>()
        val client = client(requests) { MobileHttpResponse(200, fixture.getJSONObject("declineResponse").toString()) }

        val declined = client.declineTerritoryRequestAsServant("req-2")

        assertEquals("declined", declined.status)
        assertEquals("req-2", declined.id)
        val request = requests.single()
        assertEquals(route("decline").getString("method"), request.method)
        assertEquals(url("decline", "req-2"), request.url)
        assertTrue(request.body.isEmpty())
        assertEquals(0, route("decline").getJSONArray("bodyKeys").length())
        // An answer that says the request is still open is not taken as a decline.
        val stillOpen = client(mutableListOf()) {
            MobileHttpResponse(
                200,
                JSONObject(fixture.getJSONObject("declineResponse").toString())
                    .apply { getJSONObject("request").put("status", "open") }
                    .toString(),
            )
        }
        assertThrows(IllegalArgumentException::class.java) { runBlocking { stillOpen.declineTerritoryRequestAsServant("req-2") } }
        Unit
    }

    @Test
    fun `the S-13 is a signed PDF download named the way WordPress names it`() = runBlocking {
        val requests = mutableListOf<MobileHttpRequest>()
        val signingKey = CapturingSigningKey()
        val client = pdfClient(requests, signingKey) {
            MobileBinaryHttpResponse(
                200,
                pdf.copyOf(),
                "application/pdf",
                contentDisposition = "attachment; filename=\"${fixture.getString("recordFileName")}\"",
            )
        }
        val year = fixture.getJSONObject("recordQuery").getInt("serviceYear")

        val record = client.territoryRecordPdf(year)

        val request = requests.single()
        assertEquals(route("record").getString("method"), request.method)
        assertEquals(url("record") + "?serviceYear=2030", request.url)
        assertEquals(listOf("serviceYear"), route("record").getJSONArray("queryKeys").toStringList())
        assertTrue(request.body.isEmpty())
        assertEquals("application/pdf", request.accept)
        assertEquals(MAX_FIELD_SERVICE_REPORT_PDF_BYTES, request.maxResponseBytes)
        val canonical = signingKey.signed.single().toString(Charsets.UTF_8).split('\n')
        assertEquals("/clm-mobile/v1/territory-servant/record", canonical[2])
        assertEquals("""{"serviceYear":"2030"}""", canonical[3])
        assertEquals("clm-s13-service-year-2030.pdf", record.fileName)
        assertArrayEquals(pdf, record.bytes)
        assertFalse(record.toString().contains("%PDF"))
    }

    @Test
    fun `an S-13 without a usable name gets the plugin's own name, and a bad PDF is refused`() = runBlocking {
        val noName = pdfClient(mutableListOf()) { MobileBinaryHttpResponse(200, pdf.copyOf(), "application/pdf") }
        assertEquals("clm-s13-service-year-2029.pdf", noName.territoryRecordPdf(2029).fileName)
        val otherName = pdfClient(mutableListOf()) {
            MobileBinaryHttpResponse(200, pdf.copyOf(), "application/pdf", contentDisposition = "attachment; filename=\"../s13.pdf\"")
        }
        assertEquals("clm-s13-service-year-2028.pdf", otherName.territoryRecordPdf(2028).fileName)

        val page = MobileBinaryHttpResponse(200, "<html>not a pdf</html>".toByteArray(), "text/html")
        val failure = assertThrows(ApiException::class.java) {
            runBlocking { pdfClient(mutableListOf()) { page }.territoryRecordPdf(2030) }
        }
        assertEquals("local_invalid_report_pdf", failure.code)
        assertTrue(page.body.all { it == 0.toByte() })

        var sent = 0
        val counting = pdfClient(mutableListOf()) {
            sent += 1
            MobileBinaryHttpResponse(200, pdf.copyOf(), "application/pdf")
        }
        listOf(1999, 2201).forEach { year ->
            assertThrows(IllegalArgumentException::class.java) { runBlocking { counting.territoryRecordPdf(year) } }
        }
        assertEquals(0, sent)
    }

    @Test
    fun `the S-13 file name rule is the fixture's, and only such names are staged`() {
        val pattern = route("record").getString("fileNamePattern")
        assertEquals(pattern, TERRITORY_RECORD_FILE_NAME.pattern)
        assertEquals(fixture.getString("recordFileName"), territoryRecordFileName(2030))
        assertTrue(isReportFileName("clm-s13-service-year-2030.pdf"))
        listOf(
            "clm-s13-service-year-30.pdf",
            "clm-s13-service-year-2030.pdf.exe",
            "../clm-s13-service-year-2030.pdf",
            "clm-s13-service-year-2030-to-2031.pdf",
            "CLM-s13-service-year-2030.pdf",
            "clm-s13-service-year-２０３０.pdf",
        ).forEach { name -> assertFalse(name, isReportFileName(name)) }
        assertEquals(
            "clm-s13-service-year-2030.pdf",
            reportFileNameFromDisposition("attachment; filename=\"clm-s13-service-year-2030.pdf\"", "fallback.pdf"),
        )

        val cache = Files.createTempDirectory("clm-cache").toFile()
        try {
            val staged = SharedReportFiles.stage(cache, TerritoryRecordPdf("clm-s13-service-year-2030.pdf", pdf.copyOf()))
            assertEquals(listOf(staged.name), SharedReportFiles.directory(cache).list()!!.toList())
            assertThrows(IllegalArgumentException::class.java) {
                SharedReportFiles.stage(cache, TerritoryRecordPdf("clm-s13-service-year-2030/../x.pdf", pdf.copyOf()))
            }
        } finally {
            cache.deleteRecursively()
        }
    }

    // ---- harness -------------------------------------------------------------------

    private fun states(json: JSONObject): JSONArray = json.getJSONArray("cardStates")

    private fun withTimeZone(zone: String): String =
        JSONObject(fixture.getJSONObject("servant").toString()).put("timeZone", zone).toString()

    private fun route(name: String): JSONObject = routes.getJSONObject(name)

    /** The full URL of a fixture route, with its one placeholder filled in. */
    private fun url(name: String, id: String? = null): String {
        val path = route(name).getString("path").replace(Regex("\\{[A-Za-z]+\\}"), id ?: "")
        return "https://example.org/wp-json$path"
    }

    private fun assertWrite(request: MobileHttpRequest, routeName: String, id: String, expectedBody: JSONObject) {
        assertEquals(route(routeName).getString("method"), request.method)
        assertEquals(url(routeName, id), request.url)
        assertEquals(canonical(expectedBody), String(request.body, Charsets.UTF_8))
    }

    /** Every key a body carries is one the fixture lists for that route. */
    private fun assertBodyKeysListed(requests: List<MobileHttpRequest>, routeName: String) {
        val listed = route(routeName).getJSONArray("bodyKeys").toStringList().toSet()
        requests.forEach { request ->
            val sent = JSONObject(String(request.body, Charsets.UTF_8)).keys().asSequence().toSet()
            assertTrue("$routeName sends $sent, outside $listed", listed.containsAll(sent))
        }
    }

    private fun canonical(json: JSONObject): String =
        CanonicalJson.encode(json.keys().asSequence().toSet().associateWith { key -> json.get(key).takeUnless { it == JSONObject.NULL } })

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

    private fun pdfClient(
        requests: MutableList<MobileHttpRequest>,
        signingKey: MobileSigningKey = FakeSigningKey,
        response: suspend (MobileHttpRequest) -> MobileBinaryHttpResponse,
    ): MobileApiClient = MobileApiClient(
        sessionStore = FakeSessionStore(session()),
        keyManager = signingKey,
        transport = { error("JSON transport must not receive an S-13") },
        binaryTransport = { request ->
            requests += request
            response(request)
        },
    )

    /** A participant phone: the servant routes need no territory scope. */
    private fun session() = MobileSession(
        server = "https://example.org/wp-json/clm-mobile/v1",
        deviceId = "device-1",
        mode = DeviceMode.PARTICIPANT,
        scopes = listOf("schedule:read", "assignments:self"),
        accessToken = "access-token",
        accessExpiresAt = "2030-01-01 00:15:00",
        refreshToken = "refresh-token",
        refreshExpiresAt = "2030-01-31 00:00:00",
    )

    private fun jpeg(): ByteArray = byteArrayOf(
        0xff.toByte(), 0xd8.toByte(), 0xff.toByte(), 0xc0.toByte(),
        0x00, 0x0b, 0x08,
        0x03, 0x20.toByte(),
        0x06, 0x40,
        0x01, 0x01, 0x11, 0x00,
        0xff.toByte(), 0xda.toByte(), 0x00, 0x08, 0x01, 0x01, 0x00, 0x00,
        0x3f, 0x00, 0x00, 0xff.toByte(), 0xd9.toByte(),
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

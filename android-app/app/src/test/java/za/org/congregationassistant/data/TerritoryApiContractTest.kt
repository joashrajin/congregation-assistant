package za.org.congregationassistant.data

import java.io.ByteArrayInputStream
import kotlinx.coroutines.runBlocking
import org.json.JSONArray
import org.json.JSONObject
import org.junit.Assert.assertArrayEquals
import org.junit.Assert.assertEquals
import org.junit.Assert.assertNull
import org.junit.Assert.assertThrows
import org.junit.Assert.assertTrue
import org.junit.Test

class TerritoryApiContractTest {
    @Test
    fun `preview byte limit is pinned to the backend decimal contract`() {
        assertEquals(2_000_000, MAX_TERRITORY_MAP_CARD_BYTES)

        val exactLimit = JSONObject(detailJson()).apply {
            getJSONObject("mapCard").put("byteSize", 2_000_000)
        }
        assertEquals(
            2_000_000,
            JsonCodec.territoryCard(exactLimit.toString()).mapCard?.byteSize,
        )

        val overLimit = JSONObject(detailJson()).apply {
            getJSONObject("mapCard").put("byteSize", 2_000_001)
        }
        assertThrows(IllegalArgumentException::class.java) {
            JsonCodec.territoryCard(overLimit.toString())
        }
    }

    @Test
    fun `portfolio parser accepts all and allocated read-only projections`() {
        TerritoryAccessMode.entries.forEach { expectedMode ->
            val wireMode = expectedMode.name.lowercase()
            val portfolio = JsonCodec.territoryPortfolio(portfolioJson(wireMode))

            assertEquals(1, portfolio.contractVersion)
            assertEquals("Riverside Congregation", portfolio.congregationName)
            assertEquals(expectedMode, portfolio.accessMode)
            assertEquals(1, portfolio.cards.size)
            assertEquals(
                TerritoryCardSummary(
                    territoryId = "territory-7",
                    number = 7,
                    locality = "Riverside",
                    allocationType = "service_group",
                    allocationPurpose = "convention_campaign",
                    responsibleLabel = "Group 4",
                    assignedDate = "2030-01-02",
                    estimatedCompletionDate = "2030-01-19",
                    hasPreview = true,
                ),
                portfolio.cards.single(),
            )
        }
    }

    @Test
    fun `portfolio parser accepts every canonical allocation mode and purpose`() {
        val modes = listOf("unassigned", "service_group", "midweek_group", "circuit_overseer")
        val purposes = listOf("field_service", "convention_campaign", "memorial_campaign")

        modes.forEach { mode ->
            purposes.forEach { purpose ->
                val json = JSONObject(portfolioJson()).apply {
                    getJSONArray("cards").getJSONObject(0).apply {
                        put("allocationType", mode)
                        put("allocationPurpose", purpose)
                    }
                }
                val card = JsonCodec.territoryPortfolio(json.toString()).cards.single()
                assertEquals(mode, card.allocationType)
                assertEquals(purpose, card.allocationPurpose)
            }
        }
    }

    @Test
    fun `a card's type is read, and one the app does not know never closes the list`() {
        fun typeOf(value: Any?): String {
            val json = JSONObject(portfolioJson()).apply {
                getJSONArray("cards").getJSONObject(0).put("territoryType", value)
            }
            return JsonCodec.territoryPortfolio(json.toString()).cards.single().territoryType
        }

        // An older plugin sends none.
        assertEquals("house_to_house", JsonCodec.territoryPortfolio(portfolioJson()).cards.single().territoryType)
        assertEquals("house_to_house", JsonCodec.territoryCard(detailJson()).territoryType)
        assertEquals("business", typeOf("business"))
        assertEquals("phone_calls", typeOf("phone_calls"))
        listOf(JSONObject.NULL, "", 4, "Phone calls", "x".repeat(33)).forEach { malformed ->
            assertEquals("house_to_house", typeOf(malformed))
        }
        assertEquals(
            "letter_writing",
            JsonCodec.territoryCard(JSONObject(detailJson()).put("territoryType", "letter_writing").toString()).territoryType,
        )
    }

    @Test
    fun `portfolio parser rejects malformed modes IDs bounds dates and duplicate cards`() {
        val invalidMutations: List<(JSONObject) -> Unit> = listOf(
            { it.put("contractVersion", 2) },
            { it.put("accessMode", "manager") },
            { it.put("congregationName", "Unsafe\nCongregation") },
            { it.put("cards", "not-an-array") },
            { it.getJSONArray("cards").getJSONObject(0).put("territoryId", "../other") },
            { it.getJSONArray("cards").getJSONObject(0).put("number", 10_000) },
            { it.getJSONArray("cards").getJSONObject(0).put("locality", "L".repeat(191)) },
            { it.getJSONArray("cards").getJSONObject(0).put("locality", "Unsafe\nlocality") },
            { it.getJSONArray("cards").getJSONObject(0).put("allocationType", "group") },
            { it.getJSONArray("cards").getJSONObject(0).put("allocationPurpose", "other") },
            { it.getJSONArray("cards").getJSONObject(0).put("responsibleLabel", "R".repeat(161)) },
            { it.getJSONArray("cards").getJSONObject(0).put("assignedDate", "2030-02-30") },
            { it.getJSONArray("cards").getJSONObject(0).put("estimatedCompletionDate", 4) },
            { it.getJSONArray("cards").getJSONObject(0).put("hasPreview", 1) },
            {
                val card = it.getJSONArray("cards").getJSONObject(0)
                it.put("cards", JSONArray().put(card).put(JSONObject(card.toString())))
            },
        )

        invalidMutations.forEach { mutate ->
            assertThrows(RuntimeException::class.java) {
                JsonCodec.territoryPortfolio(JSONObject(portfolioJson()).also(mutate).toString())
            }
        }

        val tooManyCards = JSONObject(portfolioJson()).apply {
            val cards = JSONArray()
            repeat(501) { index ->
                cards.put(JSONObject(cardJson()).put("territoryId", "territory-$index"))
            }
            put("cards", cards)
        }
        assertThrows(IllegalArgumentException::class.java) {
            JsonCodec.territoryPortfolio(tooManyCards.toString())
        }
        assertThrows(IllegalArgumentException::class.java) {
            JsonCodec.territoryPortfolio("${portfolioJson()} trailing")
        }
        listOf(
            portfolioJson().replace(
                "\"contractVersion\":1,",
                "\"contractVersion\":1,\"contractVersion\":1,",
            ) to JsonCodec::territoryPortfolio,
            detailJson().replace(
                "\"territoryId\":\"territory-7\",",
                "\"territoryId\":\"territory-7\",\"territoryId\":\"territory-8\",",
            ) to JsonCodec::territoryCard,
        ).forEach { (raw, parser) ->
            assertThrows(RuntimeException::class.java) {
                // Not error(): that is a RuntimeException itself, and the test would always pass.
                throw AssertionError("Expected RuntimeException, got ${parser(raw)}")
            }
        }
    }

    @Test
    fun `portfolio parser preserves the backend-valid blank locality fallback`() {
        val json = JSONObject(portfolioJson()).apply {
            getJSONArray("cards").getJSONObject(0).put("locality", "   ")
        }

        assertEquals("", JsonCodec.territoryPortfolio(json.toString()).cards.single().locality)
    }

    @Test
    fun `detail parser accepts a verified preview reference and accessible road names`() {
        val detail = JsonCodec.territoryCard(detailJson())

        assertEquals("territory-7", detail.territoryId)
        assertEquals("convention_campaign", detail.allocationPurpose)
        assertEquals(1_600, detail.mapCard?.width)
        assertEquals(800, detail.mapCard?.height)
        assertEquals("2030-01-02 10:30:00", detail.mapCard?.capturedAt)
        assertEquals(listOf("Market Street", "Station Road", "42"), detail.highlightedRoads)
    }

    @Test
    fun `detail parser accepts an explicit missing preview`() {
        val json = JSONObject(detailJson()).put("mapCard", JSONObject.NULL)

        assertNull(JsonCodec.territoryCard(json.toString()).mapCard)
    }

    @Test
    fun `detail parser rejects unsafe preview metadata and road lists`() {
        val invalidMutations: List<(JSONObject) -> Unit> = listOf(
            { it.remove("mapCard") },
            { it.put("mapCard", "preview-url") },
            { it.getJSONObject("mapCard").put("revision", "A".repeat(64)) },
            { it.getJSONObject("mapCard").put("byteSize", 0) },
            { it.getJSONObject("mapCard").put("byteSize", MAX_TERRITORY_MAP_CARD_BYTES + 1) },
            { it.getJSONObject("mapCard").put("width", 1_599) },
            { it.getJSONObject("mapCard").put("height", 801) },
            { it.getJSONObject("mapCard").put("capturedAt", "2030-02-30 10:30:00") },
            { it.put("highlightedRoads", JSONArray().put("Market Street").put("Market Street")) },
            { it.put("highlightedRoads", JSONArray().put("Road\nname")) },
            { it.put("highlightedRoads", JSONArray().put("R".repeat(301))) },
            {
                val roads = JSONArray()
                repeat(501) { index -> roads.put("Road $index") }
                it.put("highlightedRoads", roads)
            },
        )

        invalidMutations.forEach { mutate ->
            assertThrows(RuntimeException::class.java) {
                JsonCodec.territoryCard(JSONObject(detailJson()).also(mutate).toString())
            }
        }
    }

    @Test
    fun `territory metadata uses only exact signed GET routes and never downloads a preview`() = runBlocking {
        val jsonRequests = mutableListOf<MobileHttpRequest>()
        var binaryRequests = 0
        val client = client(
            requests = jsonRequests,
            response = { request ->
                when {
                    request.url.endsWith("/territory-cards") ->
                        MobileHttpResponse(200, portfolioJson())
                    request.url.endsWith("/territory-cards/territory-7") ->
                        MobileHttpResponse(200, detailJson())
                    else -> error("Unexpected request: $request")
                }
            },
            binaryResponse = {
                binaryRequests += 1
                error("Metadata reads must not fetch an image")
            },
        )

        client.territoryPortfolio()
        client.territoryCard("territory-7")

        assertEquals(0, binaryRequests)
        assertEquals(2, jsonRequests.size)
        assertEquals(
            listOf(
                "https://example.org/wp-json/clm-mobile/v1/territory-cards",
                "https://example.org/wp-json/clm-mobile/v1/territory-cards/territory-7",
            ),
            jsonRequests.map(MobileHttpRequest::url),
        )
        jsonRequests.forEach { request ->
            assertEquals("GET", request.method)
            assertTrue(request.body.isEmpty())
            assertEquals("Bearer access-token", request.headers["Authorization"])
            assertTrue(request.headers.containsKey("X-CLM-Signature"))
        }
        assertThrows(IllegalArgumentException::class.java) {
            runBlocking { client.territoryCard("../other") }
        }
        assertEquals(2, jsonRequests.size)
    }

    @Test
    fun `binary preview is on demand signed and wipes the transport buffer`() = runBlocking {
        val requests = mutableListOf<MobileHttpRequest>()
        val signingKey = CapturingSigningKey()
        val jpeg = jpeg(width = 1_600, height = 800)
        val transportBody = jpeg.copyOf()
        val reference = referenceFor(jpeg)
        val client = client(
            requests = mutableListOf(),
            signingKey = signingKey,
            response = { error("JSON transport must not receive a preview") },
            binaryResponse = { request ->
                requests += request
                MobileBinaryHttpResponse(200, transportBody, "IMAGE/JPEG; charset=binary")
            },
        )

        val downloaded = client.territoryMapCard("territory-7", reference)

        assertArrayEquals(jpeg, downloaded)
        assertTrue(transportBody.all { it == 0.toByte() })
        assertEquals("GET", requests.single().method)
        assertTrue(requests.single().body.isEmpty())
        assertEquals(
            "https://example.org/wp-json/clm-mobile/v1/territory-cards/territory-7/preview",
            requests.single().url,
        )
        val canonical = signingKey.signed.single().toString(Charsets.UTF_8).split('\n')
        assertEquals("GET", canonical[1])
        assertEquals("/clm-mobile/v1/territory-cards/territory-7/preview", canonical[2])
        assertEquals(CanonicalJson.sha256Hex(ByteArray(0)), canonical[4])
        downloaded.fill(0)
    }

    @Test
    fun `binary preview rejects MIME size signature dimensions digest and status and wipes each body`() = runBlocking {
        val valid = jpeg(width = 1_600, height = 800)
        val wrongDimensions = jpeg(width = 1_599, height = 800)
        val validReference = referenceFor(valid)
        val cases = listOf(
            MobileBinaryHttpResponse(200, valid.copyOf(), null) to validReference,
            MobileBinaryHttpResponse(200, valid.copyOf(), "image/png") to validReference,
            MobileBinaryHttpResponse(200, byteArrayOf(1, 2, 3, 4, 5, 6), "image/jpeg") to
                validReference.copy(byteSize = 6, revision = CanonicalJson.sha256Hex(byteArrayOf(1, 2, 3, 4, 5, 6))),
            MobileBinaryHttpResponse(200, wrongDimensions.copyOf(), "image/jpeg") to
                validReference.copy(
                    byteSize = wrongDimensions.size,
                    revision = CanonicalJson.sha256Hex(wrongDimensions),
                ),
            MobileBinaryHttpResponse(200, valid.copyOf(), "image/jpeg") to
                validReference.copy(byteSize = valid.size + 1),
            MobileBinaryHttpResponse(200, valid.copyOf(), "image/jpeg") to
                validReference.copy(revision = "f".repeat(64)),
            MobileBinaryHttpResponse(206, valid.copyOf(), "image/jpeg") to validReference,
            MobileBinaryHttpResponse(
                200,
                ByteArray(MAX_TERRITORY_MAP_CARD_BYTES + 1),
                "image/jpeg",
            ) to validReference.copy(byteSize = MAX_TERRITORY_MAP_CARD_BYTES),
        )

        cases.forEach { (response, reference) ->
            val client = client(
                requests = mutableListOf(),
                response = { error("JSON transport must not receive a preview") },
                binaryResponse = { response },
            )
            val failure = apiFailure { client.territoryMapCard("territory-7", reference) }
            assertTrue(
                failure.code == "local_invalid_territory_map_card" ||
                    failure.code == "local_unexpected_success_status",
            )
            assertTrue(response.body.all { it == 0.toByte() })
        }
    }

    @Test
    fun `binary preview rejects unsafe local references before making a request`() = runBlocking {
        var requestCount = 0
        val valid = jpeg(width = 1_600, height = 800)
        val reference = referenceFor(valid)
        val client = client(
            requests = mutableListOf(),
            response = { error("JSON transport must not receive a preview") },
            binaryResponse = {
                requestCount += 1
                error("Invalid local input must fail before transport")
            },
        )
        val invalidReferences = listOf(
            reference.copy(byteSize = 0),
            reference.copy(byteSize = MAX_TERRITORY_MAP_CARD_BYTES + 1),
            reference.copy(width = 1_599),
            reference.copy(height = 801),
            reference.copy(revision = "A".repeat(64)),
        )

        invalidReferences.forEach { invalidReference ->
            var rejected = false
            try {
                client.territoryMapCard("territory-7", invalidReference)
            } catch (_: IllegalArgumentException) {
                rejected = true
            }
            assertTrue(rejected)
        }
        var invalidIdRejected = false
        try {
            client.territoryMapCard("../other", reference)
        } catch (_: IllegalArgumentException) {
            invalidIdRejected = true
        }
        assertTrue(invalidIdRejected)
        assertEquals(0, requestCount)
    }

    @Test
    fun `bounded preview reader accepts the exact maximum response size`() {
        val source = ByteArray(MAX_TERRITORY_MAP_CARD_BYTES) { index -> index.toByte() }

        val result = readTerritoryMapCardBounded(
            input = ByteArrayInputStream(source),
            declaredLength = MAX_TERRITORY_MAP_CARD_BYTES.toLong(),
        )

        assertArrayEquals(source, result)
        result.fill(0)
    }

    @Test
    fun `bounded preview reader rejects an undeclared stream at maximum plus one`() {
        val input = ByteArrayInputStream(ByteArray(MAX_TERRITORY_MAP_CARD_BYTES + 1))

        val failure = assertThrows(ApiException::class.java) {
            readTerritoryMapCardBounded(input = input, declaredLength = -1L)
        }

        assertEquals("local_invalid_territory_map_card", failure.code)
    }

    @Test
    fun `bounded preview reader rejects an oversized declared length before reading`() {
        val input = ByteArrayInputStream(byteArrayOf(1, 2, 3))

        val failure = assertThrows(ApiException::class.java) {
            readTerritoryMapCardBounded(
                input = input,
                declaredLength = MAX_TERRITORY_MAP_CARD_BYTES.toLong() + 1L,
            )
        }

        assertEquals("local_invalid_territory_map_card", failure.code)
        assertEquals(3, input.available())
    }

    @Test
    fun `territory scope is account-only and the client contract contains no mutation scope`() {
        val raw = credentialsJson(mode = "admin", scopes = listOf("territories:cards:read"))
        val session = JsonCodec.credentials(
            server = "https://example.org/wp-json/clm-mobile/v1",
            raw = raw,
            expectedMode = DeviceMode.ADMIN,
        )

        assertEquals(listOf("territories:cards:read"), session.scopes)
        assertThrows(IllegalArgumentException::class.java) {
            JsonCodec.credentials(
                server = "https://example.org/wp-json/clm-mobile/v1",
                raw = credentialsJson(
                    mode = "participant",
                    scopes = listOf("territories:cards:read"),
                ),
                expectedMode = DeviceMode.PARTICIPANT,
            )
        }
    }

    private fun client(
        requests: MutableList<MobileHttpRequest>,
        signingKey: MobileSigningKey = FakeSigningKey,
        response: suspend (MobileHttpRequest) -> MobileHttpResponse,
        binaryResponse: (suspend (MobileHttpRequest) -> MobileBinaryHttpResponse)? = null,
    ): MobileApiClient = MobileApiClient(
        sessionStore = FakeSessionStore(session()),
        keyManager = signingKey,
        transport = { request ->
            requests += request
            response(request)
        },
        binaryTransport = binaryResponse,
    )

    private suspend fun apiFailure(action: suspend () -> Unit): ApiException = try {
        action()
        throw AssertionError("Expected ApiException")
    } catch (error: ApiException) {
        error
    }

    private fun portfolioJson(accessMode: String = "all"): String =
        """
        {
          "contractVersion":1,
          "congregationName":"Riverside Congregation",
          "accessMode":"$accessMode",
          "cards":[${cardJson()}]
        }
        """.trimIndent()

    private fun cardJson(): String =
        """
        {
          "territoryId":"territory-7",
          "number":7,
          "locality":"Riverside",
          "allocationType":"service_group",
          "allocationPurpose":"convention_campaign",
          "responsibleLabel":"Group 4",
          "assignedDate":"2030-01-02",
          "estimatedCompletionDate":"2030-01-19",
          "hasPreview":true
        }
        """.trimIndent()

    private fun detailJson(): String {
        val summary = cardJson().trim().removePrefix("{").removeSuffix("}")
        return """
        {
          $summary,
          "mapCard":{
            "revision":"${"b".repeat(64)}",
            "byteSize":12000,
            "width":1600,
            "height":800,
            "capturedAt":"2030-01-02 10:30:00"
          },
          "highlightedRoads":["Market Street","Station Road","42"]
        }
        """.trimIndent()
    }

    private fun credentialsJson(mode: String, scopes: List<String>): String =
        JSONObject()
            .put("deviceId", "device-1")
            .put("mode", mode)
            .put("scopes", JSONArray(scopes))
            .put("accessToken", "a".repeat(43))
            .put("accessExpiresAt", "2030-01-01 00:15:00")
            .put("refreshToken", "b".repeat(43))
            .put("refreshExpiresAt", "2030-01-31 00:00:00")
            .toString()

    private fun referenceFor(jpeg: ByteArray) = TerritoryMapCardReference(
        revision = CanonicalJson.sha256Hex(jpeg),
        byteSize = jpeg.size,
        width = 1_600,
        height = 800,
        capturedAt = "2030-01-02 10:30:00",
    )

    private fun jpeg(width: Int, height: Int): ByteArray = byteArrayOf(
        0xff.toByte(), 0xd8.toByte(), 0xff.toByte(), 0xc0.toByte(),
        0x00, 0x0b, 0x08,
        ((height ushr 8) and 0xff).toByte(), (height and 0xff).toByte(),
        ((width ushr 8) and 0xff).toByte(), (width and 0xff).toByte(),
        0x01, 0x01, 0x11, 0x00,
        0xff.toByte(), 0xda.toByte(), 0x00, 0x08, 0x01, 0x01, 0x00, 0x00,
        0x3f, 0x00, 0x00, 0xff.toByte(), 0xd9.toByte(),
    )

    private fun session() = MobileSession(
        server = "https://example.org/wp-json/clm-mobile/v1",
        deviceId = "device-1",
        mode = DeviceMode.ADMIN,
        scopes = listOf("territories:cards:read"),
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

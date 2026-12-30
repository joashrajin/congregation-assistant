package za.org.congregationassistant.data

import java.io.ByteArrayInputStream
import java.io.IOException
import java.net.SocketException
import java.security.MessageDigest
import java.time.LocalDate
import javax.net.ssl.SSLException
import javax.net.ssl.SSLHandshakeException
import javax.net.ssl.SSLPeerUnverifiedException
import javax.net.ssl.SSLProtocolException
import org.json.JSONArray
import org.json.JSONObject
import org.junit.Assert.assertArrayEquals
import org.junit.Assert.assertEquals
import org.junit.Assert.assertFalse
import org.junit.Assert.assertNull
import org.junit.Assert.assertSame
import org.junit.Assert.assertThrows
import org.junit.Assert.assertTrue
import org.junit.Test

class NetworkingHardeningTest {

    // ---- connection failures that never sent the request ---------------------

    @Test
    fun `every TLS failure during connect counts as a request that was never sent`() {
        listOf(
            SSLHandshakeException("handshake"),
            SSLPeerUnverifiedException("peer"),
            SSLProtocolException("protocol"),
            SSLException("closed"),
        ).forEach { error ->
            assertTrue(error::class.java.simpleName, error.meansConnectionNeverOpened())
        }
        assertFalse(SocketException("reset").meansConnectionNeverOpened())
        assertFalse(IOException("unexpected end of stream").meansConnectionNeverOpened())
    }

    // ---- bounded readers ------------------------------------------------------

    @Test
    fun `an oversized report answer is a too-large response, not an invalid map card`() {
        val failure = assertThrows(ApiException::class.java) {
            readTerritoryMapCardBounded(
                ByteArrayInputStream(ByteArray(MAX_FIELD_SERVICE_REPORT_PDF_BYTES + 1)),
                -1L,
                MAX_FIELD_SERVICE_REPORT_PDF_BYTES,
            )
        }
        assertEquals("local_response_too_large", failure.code)
        assertEquals(502, failure.status)

        val declared = assertThrows(ApiException::class.java) {
            readTerritoryMapCardBounded(
                ByteArrayInputStream(byteArrayOf(1)),
                MAX_FIELD_SERVICE_REPORT_PDF_BYTES + 1L,
                MAX_FIELD_SERVICE_REPORT_PDF_BYTES,
            )
        }
        assertEquals("local_response_too_large", declared.code)
    }

    @Test
    fun `an oversized map card keeps its own error code`() {
        val failure = assertThrows(ApiException::class.java) {
            readTerritoryMapCardBounded(
                ByteArrayInputStream(ByteArray(MAX_TERRITORY_MAP_CARD_BYTES + 1)),
                -1L,
            )
        }
        assertEquals("local_invalid_territory_map_card", failure.code)
    }

    @Test
    fun `an error body is read only up to its limit`() {
        val short = """{"code":"clm_forbidden","message":"No"}""".toByteArray()
        assertArrayEquals(short, readErrorBodyPrefix(ByteArrayInputStream(short), 64))

        val long = ByteArray(10_000) { it.toByte() }
        val input = ByteArrayInputStream(long)
        val prefix = readErrorBodyPrefix(input, 100)
        assertArrayEquals(long.copyOf(100), prefix)
        assertEquals("The rest of the body is left unread.", long.size - 100, input.available())

        assertEquals(0, readErrorBodyPrefix(ByteArrayInputStream(ByteArray(0)), 100).size)
    }

    @Test
    fun `a long JSON error body is not parsed as the plugin's error`() {
        val padded = """{"code":"clm_mobile_auth_failed","message":"${"x".repeat(70_000)}"}"""
        val prefix = readErrorBodyPrefix(ByteArrayInputStream(padded.toByteArray()), 64 * 1024 + 1)
        val failure = MobileBinaryHttpResponse(401, prefix, "application/json").toException()
        assertEquals("local_binary_request_failed", failure.code)
    }

    // ---- hex digests ----------------------------------------------------------

    @Test
    fun `the hex digest matches the per-byte format it replaced`() {
        listOf(ByteArray(0), byteArrayOf(0, 15, 16, -1, -128, 127), ByteArray(256) { it.toByte() }).forEach { bytes ->
            assertEquals(
                bytes.joinToString("") { "%02x".format(it.toInt() and 0xff) },
                CanonicalJson.lowercaseHex(bytes),
            )
        }
        val body = "map card".toByteArray()
        assertEquals(
            MessageDigest.getInstance("SHA-256").digest(body).joinToString("") { "%02x".format(it.toInt() and 0xff) },
            CanonicalJson.sha256Hex(body),
        )
    }

    // ---- public talk programme decoding ---------------------------------------

    private fun programme(awayTalk: JSONObject? = null, suggestion: JSONObject? = null): String = JSONObject()
        .put("awayTalks", JSONArray().apply { awayTalk?.let(::put) })
        .put("suggestions", JSONArray().apply { suggestion?.let(::put) })
        .toString()

    private fun awayTalk(participantId: String, outlineId: Any? = JSONObject.NULL) = JSONObject()
        .put("id", "away-1")
        .put("date", "2026-12-06")
        .put("participantId", participantId)
        .put("outlineId", outlineId)
        .put("destination", "Riverside")
        .put("rowVersion", 1)

    @Test
    fun `away talks with path-like participant or outline IDs are refused`() {
        assertEquals(
            "p-thabo",
            JsonCodec.publicTalkProgramme(programme(awayTalk("p-thabo", "outline-12"))).awayTalks.single().participantId,
        )
        assertNull(JsonCodec.publicTalkProgramme(programme(awayTalk("p-thabo"))).awayTalks.single().outlineId)
        assertThrows(IllegalArgumentException::class.java) {
            JsonCodec.publicTalkProgramme(programme(awayTalk("../me")))
        }
        assertThrows(IllegalArgumentException::class.java) {
            JsonCodec.publicTalkProgramme(programme(awayTalk("p-thabo", "a/b")))
        }
    }

    @Test
    fun `suggestions with a path-like participant ID are refused`() {
        val suggestion = JSONObject()
            .put("id", "suggestion-1")
            .put("participantId", "p/1")
            .put("name", "Thabo")
        assertThrows(IllegalArgumentException::class.java) {
            JsonCodec.publicTalkProgramme(programme(suggestion = suggestion))
        }
    }

    @Test
    fun `auto-fill preview bounds its unfilled dates`() {
        fun preview(unfilled: Int) = JSONObject().put(
            "preview",
            JSONObject().put(
                "unfilled",
                JSONArray().apply { repeat(unfilled) { put(JSONObject().put("date", "2026-12-06")) } },
            ),
        ).toString()

        assertEquals(26, JsonCodec.autoFillPreview(preview(26)).unfilled.size)
        assertThrows(IllegalArgumentException::class.java) { JsonCodec.autoFillPreview(preview(27)) }
    }

    // ---- assignment overview --------------------------------------------------

    private fun occurrence(id: String, date: LocalDate, status: AssignmentStatus) = AssignmentOccurrence(
        stableId = id,
        date = date,
        category = AssignmentCategory.MIDWEEK,
        categoryLabel = "Midweek",
        title = id,
        roleLabel = "Reader",
        status = status,
    )

    @Test
    fun `overview counts and next assignment skip cancelled items across the three lists`() {
        val day = LocalDate.of(2026, 12, 7)
        val cancelledToday = occurrence("a", day, AssignmentStatus.CANCELLED)
        val week = occurrence("b", day.plusDays(2), AssignmentStatus.ACTIVE)
        val later = occurrence("c", day.plusDays(9), AssignmentStatus.ACTIVE)
        val overview = AssignmentOverview(day, listOf(cancelledToday), listOf(week), listOf(later))

        assertEquals(0, overview.todayCount)
        assertEquals(1, overview.thisWeekCount)
        assertEquals(2, overview.upcomingCount)
        assertSame(week, overview.nextActive)
        assertNull(AssignmentOverview(day, listOf(cancelledToday), emptyList(), emptyList()).nextActive)
    }
}

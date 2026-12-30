package za.org.congregationassistant.data

import java.nio.file.Files
import kotlinx.coroutines.runBlocking
import org.json.JSONObject
import org.junit.Assert.assertEquals
import org.junit.Assert.assertFalse
import org.junit.Assert.assertNull
import org.junit.Assert.assertThrows
import org.junit.Assert.assertTrue
import org.junit.Test

/** contracts/fixtures/mobile-emergency-info-request-v1.json: the request in GET /me, and confirming the record. */
class EmergencyInfoRequestTest {
    private val harness = MeetingsContractHarness("contracts/fixtures/mobile-emergency-info-request-v1.json")
    private val asked = harness.fixture.getJSONObject("me").getJSONObject("emergencyInfoRequest")

    @Test
    fun `GET me brings the request, with the family and whether it has a record`() {
        val me = JSONObject(Files.readString(MeetingsContractHarness.findRepositoryFile("contracts/fixtures/mobile-group-leader-v1.json")))
            .getJSONObject("meNotLeader")
            .put("accessExpiresAt", "2030-01-01 00:15:00")
            .put("refreshExpiresAt", "2030-01-31 00:00:00")
        assertNull(JsonCodec.profile(me.toString(), expectedMode = DeviceMode.PARTICIPANT).emergencyInfoRequest)

        val request = JsonCodec.profile(me.put("emergencyInfoRequest", asked).toString(), expectedMode = DeviceMode.PARTICIPANT)
            .emergencyInfoRequest
        assertEquals(
            EmergencyInfoRequest(
                revision = 2,
                message = "Please review or enter your family emergency contact details.",
                requestedAt = "2030-01-07 08:00:00",
                familyId = "6f1c2a6e-3b0d-4c55-9a51-0d2f6f7a1001",
                familyName = "Example family",
                hasRecord = true,
            ),
            request,
        )
    }

    @Test
    fun `an answer the app cannot read counts as no request`() {
        assertNull(JsonCodec.emergencyInfoRequest(null))
        assertNull(JsonCodec.emergencyInfoRequest(JSONObject.NULL))
        assertNull(JsonCodec.emergencyInfoRequest(harness.copy(asked).put("revision", 0)))
        assertNull(JsonCodec.emergencyInfoRequest(harness.copy(asked).put("familyId", "")))
        assertNull(JsonCodec.emergencyInfoRequest(harness.copy(asked).put("message", " ")))
        val withoutRecord = harness.copy(asked).apply { remove("hasRecord") }
        assertFalse(requireNotNull(JsonCodec.emergencyInfoRequest(withoutRecord)).hasRecord)
    }

    @Test
    fun `the longest message WordPress keeps is read, counted as people count letters`() {
        // An emoji is one of the 600 for WordPress, and two of Kotlin's.
        val longest = "Line one.\n" + "\uD83D\uDE00".repeat(590)
        assertEquals(longest, JsonCodec.emergencyInfoRequest(harness.copy(asked).put("message", longest))?.message)
        assertNull(JsonCodec.emergencyInfoRequest(harness.copy(asked).put("message", longest + "x")))
    }

    @Test
    fun `Still up to date sends the version shown and gives back the new one`() = runBlocking {
        val requests = mutableListOf<MobileHttpRequest>()
        val client = harness.client(requests) { MobileHttpResponse(200, harness.fixture.getJSONObject("confirmResponse").toString()) }

        assertEquals("2030-01-07 09:12:44", client.confirmSelfEmergencyInfo("2029-06-30 10:00:00"))
        harness.assertWrite(requests.single(), "confirm", harness.fixture.getJSONObject("confirmRequest"))
    }

    @Test
    fun `an answer that confirms nothing, or without the new version, is refused`() {
        val answer = harness.fixture.getJSONObject("confirmResponse")
        listOf(
            harness.copy(answer).put("confirmed", false),
            harness.copy(answer).apply { remove("updatedAt") },
        ).forEach { wrong ->
            assertThrows(IllegalArgumentException::class.java) { JsonCodec.selfEmergencyConfirmed(wrong.toString()) }
        }
        assertTrue(JsonCodec.selfEmergencyConfirmed(answer.toString()).isNotEmpty())
    }
}

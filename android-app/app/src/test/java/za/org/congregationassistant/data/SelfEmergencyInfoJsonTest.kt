package za.org.congregationassistant.data

import org.json.JSONObject
import org.junit.Assert.assertEquals
import org.junit.Assert.assertFalse
import org.junit.Assert.assertNotNull
import org.junit.Assert.assertNull
import org.junit.Assert.assertThrows
import org.junit.Assert.assertTrue
import org.junit.Test
import java.nio.file.Files

class SelfEmergencyInfoJsonTest {
    private val fixture = JSONObject(
        Files.readString(
            MeetingsContractHarness.findRepositoryFile("contracts/fixtures/mobile-self-emergency-info-v1.json"),
        ),
    )

    private fun example(name: String): SelfEmergencyInfo =
        JsonCodec.selfEmergencyInfo(fixture.getJSONObject(name).toString())

    @Test
    fun `the primary contact gets the record and its version`() {
        val info = example("response")
        assertEquals("family-1", info.familyId)
        assertEquals("Moyo family", info.familyName)
        assertTrue(info.hasFamily)
        assertTrue(info.canEdit)
        assertTrue(info.hasRecord)
        assertEquals("2026-03-30 10:00:00", info.updatedAt)
        val payload = requireNotNull(info.payload)
        assertEquals("Ruth Moyo", payload.contactName)
        assertEquals("+27 82 000 0000", payload.contactPhone)
        assertEquals("Thabo Moyo", payload.emergencyContactName)
        assertEquals("Brother", payload.emergencyContactRelationship)
        assertEquals("4B", payload.currentAddress?.unit)
        assertNull(payload.emergencyAddress?.line2)
        assertEquals(-26.1367, requireNotNull(payload.emergencyAddress?.latitude), 0.0)
    }

    @Test
    fun `someone else in the household learns only that a record exists`() {
        val info = example("responseNotPrimary")
        assertTrue(info.hasFamily)
        assertFalse(info.canEdit)
        assertTrue(info.hasRecord)
        assertNull(info.payload)
        assertNull(info.updatedAt)
    }

    @Test
    fun `someone in no household cannot edit`() {
        val info = example("responseNoFamily")
        assertFalse(info.hasFamily)
        assertFalse(info.canEdit)
        assertFalse(info.hasRecord)
        assertNull(info.familyId)
        assertNull(info.payload)
    }

    @Test
    fun `a record sent to someone who may not edit is dropped`() {
        val raw = fixture.getJSONObject("response").put("canEdit", false).toString()
        val info = JsonCodec.selfEmergencyInfo(raw)
        assertNull(info.payload)
        assertNull(info.updatedAt)
        assertTrue(info.hasRecord)
    }

    @Test
    fun `an answer without hasFamily and canEdit comes from an older plugin`() {
        val raw = fixture.getJSONObject("response").apply {
            remove("hasFamily")
            remove("canEdit")
        }.toString()
        assertThrows(SelfEmergencyInfoOutdatedException::class.java) { JsonCodec.selfEmergencyInfo(raw) }
    }

    @Test
    fun `a save sends exactly the contract's flat body with the expected version`() {
        val info = example("response")
        val encoded = JSONObject(JsonCodec.encodeSelfEmergencySave(requireNotNull(info.payload), info.updatedAt))
        val expected = fixture.getJSONObject("saveRequest")
        assertEquals(plain(expected), plain(encoded))
        assertFalse(encoded.has("payload"))
    }

    @Test
    fun `a first save sends a null version and both addresses as objects`() {
        val encoded = JSONObject(
            JsonCodec.encodeSelfEmergencySave(PublisherEmergencyPayload(contactName = "Ruth"), expectedUpdatedAt = null),
        )
        assertTrue(encoded.isNull("expectedUpdatedAt"))
        assertTrue(encoded.has("expectedUpdatedAt"))
        assertNotNull(encoded.optJSONObject("currentAddress"))
        assertNotNull(encoded.optJSONObject("emergencyAddress"))
        assertEquals(
            setOf("line1", "line2", "unit", "suburb", "city", "province", "postalCode", "country", "latitude", "longitude"),
            keysOf(encoded.getJSONObject("currentAddress")),
        )
    }

    private fun keysOf(json: JSONObject): Set<String> = json.keys().asSequence().toSet()

    /** JSON as plain maps, numbers as doubles, so two objects compare by content. */
    private fun plain(value: Any?): Any? = when (value) {
        is JSONObject -> keysOf(value).associateWith { plain(value.opt(it)) }
        JSONObject.NULL, null -> null
        is Number -> value.toDouble()
        else -> value
    }
}

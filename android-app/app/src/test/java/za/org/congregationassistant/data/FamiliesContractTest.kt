package za.org.congregationassistant.data

import java.nio.file.Files
import kotlinx.coroutines.runBlocking
import org.json.JSONArray
import org.json.JSONObject
import org.junit.Assert.assertEquals
import org.junit.Assert.assertNull
import org.junit.Assert.assertThrows
import org.junit.Assert.assertTrue
import org.junit.Test

/** contracts/fixtures/mobile-families-v1.json: the Families tab (since plugin 0.1.336). */
class FamiliesContractTest {
    private val harness = MeetingsContractHarness("contracts/fixtures/mobile-families-v1.json")
    private val list = harness.fixture.getJSONObject("families")
    private val detail = harness.fixture.getJSONObject("familyDetail")
    private val exampleId = "6f1c2a6e-3b0d-4c55-9a51-0d2f6f7a1001"

    private val write = EmergencyFamilyWriteRequest(
        groupId = 1,
        name = "Example family",
        notes = "Blue gate, second house from the corner.",
        members = listOf(
            EmergencyMemberInput("a3d9e7c0-51f2-4b7e-8c11-5e0b9d4c2001", "Father", isPrimaryContact = true, canReportForFamily = true),
            EmergencyMemberInput("a3d9e7c0-51f2-4b7e-8c11-5e0b9d4c2002", "Daughter", isPrimaryContact = false, canReportForFamily = false),
        ),
    )

    @Test
    fun `the list keeps WordPress's order and says who belongs to each family`() {
        val read = JsonCodec.families(list.toString())
        assertEquals(listOf(TerritoryGroup(2, "Group 2"), TerritoryGroup(1, "Group 1")), read.groups)
        assertEquals(listOf("Sample family", "Example family"), read.families.map(Family::name))
        assertEquals(listOf("Group 2", "Group 1"), read.families.map(Family::groupLabel))

        val (sample, example) = read.families
        val sam = sample.members.single()
        assertNull(sam.relationship)
        // Inactive or left: marked, so that the family gets corrected.
        assertEquals(false, sam.current)
        assertEquals(
            listOf(
                FamilyMember(
                    "c7b1f4d2-8e63-4a90-b2d7-1f3a5c7e3001", "a3d9e7c0-51f2-4b7e-8c11-5e0b9d4c2001", "Alex", "Example", "Father",
                    isPrimaryContact = true, canReportForFamily = true, current = true,
                ),
                FamilyMember(
                    "c7b1f4d2-8e63-4a90-b2d7-1f3a5c7e3002", "a3d9e7c0-51f2-4b7e-8c11-5e0b9d4c2002", "Jordan", "Example", "Daughter",
                    isPrimaryContact = false, canReportForFamily = false, current = true,
                ),
            ),
            example.members,
        )
        // Only the family itself brings its notes.
        assertNull(example.notes)
        assertEquals("Blue gate, second house from the corner.", JsonCodec.family(detail.toString()).notes)
        assertNull(JsonCodec.family(harness.copy(detail).put("notes", JSONObject.NULL).toString()).notes)
    }

    @Test
    fun `an answer that is not a list of families is an error, never an empty page`() {
        listOf(
            harness.copy(list).apply { remove("families") },
            harness.copy(list).put("families", JSONObject()),
            harness.copy(list).put("families", JSONArray().put(harness.copy(detail).apply { remove("members") })),
        ).forEach { wrong ->
            assertThrows(wrong.toString(), IllegalArgumentException::class.java) { JsonCodec.families(wrong.toString()) }
        }
        val none = JsonCodec.families(harness.copy(list).put("families", JSONArray()).toString())
        assertTrue(none.families.isEmpty())
        assertEquals(2, none.groups.size)
    }

    @Test
    fun `reading goes to the families routes only`() = runBlocking {
        val requests = mutableListOf<MobileHttpRequest>()
        val client = harness.client(requests) { request ->
            MobileHttpResponse(200, (if (request.url.endsWith("/families")) list else detail).toString())
        }
        client.families()
        client.family(exampleId)
        assertEquals(listOf(harness.url("families"), harness.url("familyDetail", exampleId)), requests.map { it.url })
        assertEquals(listOf("GET", "GET"), requests.map { it.method })
    }

    @Test
    fun `add, change and delete send what the contract says`() = runBlocking {
        val requests = mutableListOf<MobileHttpRequest>()
        val client = harness.client(requests) { request ->
            MobileHttpResponse(200, (if (request.url.endsWith("/delete")) harness.fixture.getJSONObject("familyDelete") else detail).toString())
        }
        assertEquals("Example family", client.createFamily(write).name)
        // The version that was read goes back with the change, to a plugin that says it compares them.
        val opened = JsonCodec.family(detail.toString())
        assertTrue(opened.checksVersion)
        assertEquals(false, JsonCodec.family(harness.copy(detail).apply { remove("checksVersion") }.toString()).checksVersion)
        assertEquals("Example family", client.updateFamily(exampleId, write.copy(expectedUpdatedAt = opened.updatedAt)).name)
        client.deleteFamily(exampleId)

        val (created, updated, deleted) = requests
        val body = harness.fixture.getJSONObject("familyWriteRequest")
        assertWrite(created, "familyCreate", body, id = null)
        assertWrite(updated, "familyUpdate", harness.copy(body).put("expectedUpdatedAt", detail.getString("updatedAt")), exampleId)
        assertWrite(deleted, "familyDelete", JSONObject(), exampleId)
    }

    /** By content: this form's body is not written in the harness's order of keys. */
    private fun assertWrite(request: MobileHttpRequest, routeName: String, expected: JSONObject, id: String?) {
        assertEquals(harness.route(routeName).getString("method"), request.method)
        assertEquals(harness.url(routeName, id), request.url)
        val sent = JSONObject(String(request.body, Charsets.UTF_8))
        assertEquals(MeetingsContractHarness.canonical(expected), MeetingsContractHarness.canonical(sent))
    }

    @Test
    fun `an id that is not one never becomes part of an address`() {
        val requests = mutableListOf<MobileHttpRequest>()
        val client = harness.client(requests) { MobileHttpResponse(200, "{}") }
        assertThrows(IllegalArgumentException::class.java) { runBlocking { client.family("../emergency-records/1") } }
        assertThrows(IllegalArgumentException::class.java) { runBlocking { client.deleteFamily("a/b") } }
        assertTrue(requests.isEmpty())
    }

    @Test
    fun `the page and its dialogs never read a record or an invitation`() {
        val viewModel = Files.readString(
            MeetingsContractHarness.findRepositoryFile("android-app/app/src/main/java/za/org/congregationassistant/ui/AppViewModel.kt"),
        )
        val section = viewModel.substringAfter("// ---- People > Families").substringBefore("// ---- More > Public witnessing")
        val calls = Regex("""\bapi\.(\w+)\(""").findAll(section).map { it.groupValues[1] }.toSet() - "currentSession"
        assertEquals(
            setOf("families", "family", "createFamily", "updateFamily", "deleteFamily", "emergencyParticipants", "emergencyFamilies"),
            calls,
        )
    }
}

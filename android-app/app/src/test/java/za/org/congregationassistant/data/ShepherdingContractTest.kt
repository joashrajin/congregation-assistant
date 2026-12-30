package za.org.congregationassistant.data

import java.time.LocalDate
import kotlinx.coroutines.runBlocking
import org.json.JSONArray
import org.json.JSONObject
import org.junit.Assert.assertEquals
import org.junit.Assert.assertFalse
import org.junit.Assert.assertNull
import org.junit.Assert.assertThrows
import org.junit.Assert.assertTrue
import org.junit.Test
import za.org.congregationassistant.ui.shepherdingRange
import za.org.congregationassistant.ui.screens.NEW_SHEPHERDING_DRAFT
import za.org.congregationassistant.ui.screens.markDoneSave
import za.org.congregationassistant.ui.screens.save
import za.org.congregationassistant.ui.screens.visitorAppointments

/**
 * Shepherding calls against contracts/fixtures/mobile-shepherding-v1.json: what the phone
 * reads, and every route and body it sends.
 */
class ShepherdingContractTest {
    private val harness = MeetingsContractHarness("contracts/fixtures/mobile-shepherding-v1.json")
    private val fixture = harness.fixture
    private val bundleJson = fixture.getJSONObject("bundle")

    @Test
    fun `the bundle is read in full`() {
        val bundle = JsonCodec.shepherdingBundle(bundleJson.toString())

        assertEquals("2027-01-11", bundle.today)
        assertEquals("2026-01-11", bundle.from)
        assertEquals("2027-07-10", bundle.to)
        assertTrue(bundle.canDelete)
        assertFalse(JsonCodec.shepherdingBundle(JSONObject(bundleJson.toString()).put("canDelete", false).toString()).canDelete)
        assertEquals(listOf("shep-call-1", "shep-call-2", "shep-call-3"), bundle.calls.map { it.id })
        val planned = bundle.calls.first()
        assertEquals(2, planned.rowVersion)
        assertEquals("2027-01-14", planned.visitDate)
        assertEquals(ShepherdingStatus.PLANNED, planned.status)
        assertEquals("participant-household-9", planned.householdParticipantId)
        assertEquals("Dora Publisher", planned.householdName)
        assertEquals(listOf(ShepherdingCallHousehold("participant-household-9", "Dora Publisher")), planned.households)
        assertEquals(
            listOf(
                ShepherdingVisitor("participant-elder-1", "Alan Elder", Appointment.ELDER),
                ShepherdingVisitor("participant-servant-2", "Ben Servant", Appointment.MINISTERIAL_SERVANT),
            ),
            planned.visitors,
        )
        assertEquals("Bring the new brochure", planned.notes)
        val tbd = bundle.calls.last()
        assertNull(tbd.visitDate)
        assertEquals("Dora Publisher and Sam Publisher", tbd.householdName)
        assertEquals(
            listOf(
                ShepherdingCallHousehold("participant-household-9", "Dora Publisher"),
                ShepherdingCallHousehold("participant-household-7", "Sam Publisher"),
            ),
            tbd.households,
        )
        assertEquals(ShepherdingStatus.COMPLETED, bundle.calls[1].status)
        assertNull(bundle.calls[1].notes)
        assertEquals(
            listOf(
                ShepherdingHousehold("participant-household-9", "Dora Publisher", "Group 1", "Dora", "Publisher", "family-publisher", "Publisher family"),
                ShepherdingHousehold("participant-household-8", "Eve Publisher", "Group 2", "Eve", "Publisher", null, null),
                ShepherdingHousehold("participant-household-7", "Sam Publisher", "Group 1", "Sam", "Publisher", "family-publisher", "Publisher family"),
            ),
            bundle.households,
        )
        assertEquals(
            listOf(
                ShepherdingVisitorCandidate("participant-elder-1", "Alan Elder", Appointment.ELDER),
                ShepherdingVisitorCandidate("participant-servant-2", "Ben Servant", Appointment.MINISTERIAL_SERVANT),
                ShepherdingVisitorCandidate("participant-elder-3", "Carl Elder", Appointment.ELDER),
            ),
            bundle.visitors,
        )
    }

    @Test
    fun `the notes never reach a log`() {
        val call = JsonCodec.shepherdingBundle(bundleJson.toString()).calls.first()
        assertFalse(call.toString().contains("brochure"))
        assertFalse(markDoneSave(call).copy(notes = Clearable("secret")).toString().contains("secret"))
    }

    @Test
    fun `a call or person WordPress can't describe is left out on its own`() {
        val json = harness.copy(bundleJson)
        val calls = json.getJSONArray("calls")
        calls.getJSONObject(1).put("status", "done")
        calls.put(JSONObject(calls.getJSONObject(0).toString()).put("id", "shep-3").put("rowVersion", 0))
        calls.put(JSONObject(calls.getJSONObject(0).toString()).put("id", "shep-4").put("notes", "x".repeat(MAX_SHEPHERDING_NOTES_CHARS + 1)))
        // A visitor it can't read is left out; the call still shows.
        calls.getJSONObject(0).getJSONArray("visitors").put(JSONObject().put("participantId", "../x").put("name", "Nobody"))
        json.getJSONArray("households").put(JSONObject().put("id", "h-1"))
        json.getJSONArray("visitors").getJSONObject(1).put("appointment", "pioneer")

        val bundle = JsonCodec.shepherdingBundle(json.toString())

        assertEquals(listOf("shep-call-1", "shep-call-3"), bundle.calls.map { it.id })
        assertEquals(2, bundle.calls.first().visitors.size)
        assertEquals(3, bundle.households.size)
        assertEquals(listOf("participant-elder-1", "participant-elder-3"), bundle.visitors.map { it.id })
    }

    @Test
    fun `more calls than the limit shows the first ones`() {
        val json = harness.copy(bundleJson)
        val template = json.getJSONArray("calls").getJSONObject(0)
        val calls = JSONArray()
        repeat(MAX_SHEPHERDING_CALLS + 1) { calls.put(JSONObject(template.toString()).put("id", "call-$it")) }
        json.put("calls", calls)
        assertEquals(MAX_SHEPHERDING_CALLS, JsonCodec.shepherdingBundle(json.toString()).calls.size)
    }

    @Test
    fun `the calls are a signed GET of a year back to 180 days ahead`() = runBlocking {
        val requests = mutableListOf<MobileHttpRequest>()
        val client = harness.client(requests) { MobileHttpResponse(200, bundleJson.toString()) }
        // The range the screen asks for on the fixture's today is the fixture's own.
        val (from, to) = shepherdingRange(LocalDate.parse(bundleJson.getString("today")))
        assertEquals(bundleJson.getString("from"), from.toString())
        assertEquals(bundleJson.getString("to"), to.toString())

        client.shepherdingCalls(from, to)

        val request = requests.single()
        assertEquals("GET", request.method)
        assertTrue(request.url.startsWith(harness.url("bundle") + "?"))
        assertTrue(request.url.contains("from=2026-01-11"))
        assertTrue(request.url.contains("to=2027-07-10"))
        // Asks for the Date TBD calls, which WordPress keeps from apps that can't read them.
        assertTrue(request.url.contains("undated=1"))
        // Longer than WordPress allows: never sent.
        assertThrows(IllegalArgumentException::class.java) {
            runBlocking { client.shepherdingCalls(LocalDate.parse("2026-01-01"), LocalDate.parse("2027-07-10")) }
        }
        assertEquals(1, requests.size)
    }

    @Test
    fun `a publisher whose Emergency family name fills its column is still offered`() {
        val json = harness.copy(bundleJson)
        val family = "F".repeat(190)
        json.getJSONArray("households").getJSONObject(0).put("familyName", family)

        val households = JsonCodec.shepherdingBundle(json.toString()).households

        assertEquals(3, households.size)
        assertEquals(family, households.first().familyName)
        // Past what the varchar(190) column holds: that one publisher is left out on his own.
        json.getJSONArray("households").getJSONObject(0).put("familyName", family + "x")
        assertEquals(2, JsonCodec.shepherdingBundle(json.toString()).households.size)
    }

    @Test
    fun `the phone's limits are the fixture's`() {
        val limits = fixture.getJSONObject("limits")
        assertEquals(limits.getLong("maxRangeDays"), SHEPHERDING_MAX_RANGE_DAYS)
        assertEquals(limits.getLong("defaultPastDays"), SHEPHERDING_PAST_DAYS)
        assertEquals(limits.getLong("defaultFutureDays"), SHEPHERDING_FUTURE_DAYS)
        assertEquals(limits.getInt("maxCalls"), MAX_SHEPHERDING_CALLS)
        assertEquals(limits.getInt("maxVisitors"), MAX_SHEPHERDING_VISITORS)
        assertEquals(limits.getInt("maxStoredVisitors"), MAX_SHEPHERDING_STORED_VISITORS)
        assertEquals(limits.getInt("maxHouseholds"), MAX_SHEPHERDING_HOUSEHOLDS)
        assertEquals(limits.getInt("notesMaxChars"), MAX_SHEPHERDING_NOTES_CHARS)
        assertEquals(limits.getInt("overviewMaxVisits"), MAX_OWN_SHEPHERDING_VISITS)
    }

    @Test
    fun `adding a call sends the fixture's body`() = runBlocking {
        val requests = mutableListOf<MobileHttpRequest>()
        val client = harness.client(requests) { MobileHttpResponse(200, "{}") }
        val bundle = JsonCodec.shepherdingBundle(bundleJson.toString())
        val draft = NEW_SHEPHERDING_DRAFT.copy(
            visitDate = "2027-01-20",
            householdIds = listOf("participant-household-8"),
            visitorIds = listOf("participant-elder-3", "participant-servant-2"),
        )

        client.saveShepherdingCall(requireNotNull(draft.save(null, visitorAppointments(bundle, null)).getOrThrow()))

        harness.assertWrite(requests.single(), "save", fixture.getJSONObject("saveCreate").getJSONObject("request"))
    }

    @Test
    fun `marking a call done sends its status alone, with the version shown`() = runBlocking {
        val requests = mutableListOf<MobileHttpRequest>()
        val client = harness.client(requests) { MobileHttpResponse(200, "{}") }
        val call = JsonCodec.shepherdingBundle(bundleJson.toString()).calls.first()

        client.saveShepherdingCall(markDoneSave(call))

        harness.assertWrite(requests.single(), "save", fixture.getJSONObject("saveUpdate").getJSONObject("request"))
    }

    @Test
    fun `deleting a call posts its version`() = runBlocking {
        val requests = mutableListOf<MobileHttpRequest>()
        val remove = fixture.getJSONObject("remove")
        val client = harness.client(requests) { MobileHttpResponse(200, remove.getJSONObject("response").toString()) }

        client.deleteShepherdingCall("shep-call-1", 2)

        harness.assertWrite(requests.single(), "remove", remove.getJSONObject("request"), id = "shep-call-1")
        assertEquals("https://example.org/wp-json" + remove.getString("path"), requests.single().url)
    }

    @Test
    fun `a save is refused on the phone when it breaks a rule WordPress would refuse`() {
        assertThrows(IllegalArgumentException::class.java) {
            JsonCodec.shepherdingCallBody(ShepherdingCallSave(id = "c", rowVersion = 1, visitorParticipantIds = listOf("p-1")))
        }
        assertThrows(IllegalArgumentException::class.java) {
            JsonCodec.shepherdingCallBody(ShepherdingCallSave(id = "c", rowVersion = 1, visitorParticipantIds = List(3) { "p-$it" }))
        }
        assertThrows(IllegalArgumentException::class.java) {
            JsonCodec.shepherdingCallBody(ShepherdingCallSave(id = "c", rowVersion = 1))
        }
        assertThrows(IllegalArgumentException::class.java) {
            JsonCodec.shepherdingCallBody(ShepherdingCallSave(id = "c", status = ShepherdingStatus.COMPLETED))
        }
        // Clearing the notes or marking Date TBD sends null.
        assertEquals(
            mapOf("id" to "c", "rowVersion" to 1, "visitDate" to null, "notes" to null),
            JsonCodec.shepherdingCallBody(ShepherdingCallSave(id = "c", rowVersion = 1, visitDate = Clearable(null), notes = Clearable(null))),
        )
    }

    @Test
    fun `the schedule says whether this phone manages the calls`() {
        val base = JSONObject()
            .put("from", "2027-01-11")
            .put("to", "2027-01-24")
            .put("weeks", JSONArray())
            .put("serviceAssignments", JSONArray())
            .put("publicTalks", JSONArray())
        assertFalse(JsonCodec.schedule(base.toString()).canManageShepherding)
        assertTrue(
            JsonCodec.schedule(
                JSONObject(base.toString()).put("canManageShepherding", fixture.getJSONObject("scheduleFlags").getBoolean("canManageShepherding")).toString(),
            ).canManageShepherding,
        )
    }

    @Test
    fun `a brother's own visits come with his assignments, without notes`() {
        val visits = fixture.getJSONObject("assignments").getJSONArray("shepherdingVisits")
        val assignments = JsonCodec.ownAssignments(assignmentsBase().put("shepherdingVisits", visits).toString())

        assertEquals(
            listOf(
                OwnShepherdingVisit("shep-call-3", null, ShepherdingStatus.PLANNED, "Dora Publisher and Sam Publisher", listOf("Ben Servant")),
                OwnShepherdingVisit("shep-call-1", "2027-01-14", ShepherdingStatus.PLANNED, "Dora Publisher", listOf("Ben Servant")),
            ),
            assignments.shepherdingVisits,
        )
        assertEquals(emptyList<OwnShepherdingVisit>(), JsonCodec.ownAssignments(assignmentsBase().toString()).shepherdingVisits)
    }

    @Test
    fun `GET assignments always asks for the Date TBD visits with undated=1`() = runBlocking {
        val requests = mutableListOf<MobileHttpRequest>()
        val visits = fixture.getJSONObject("assignments").getJSONArray("shepherdingVisits")
        val body = assignmentsBase().put("shepherdingVisits", visits).toString()
        val client = harness.client(requests) { MobileHttpResponse(200, body) }

        // Both ways the app loads the Overview: the parsed copy and the raw one it keeps offline.
        val parsed = client.ownAssignments("2027-01-11", "2027-04-11")
        client.ownAssignmentsRaw("2027-01-11", "2027-04-11")

        assertEquals(listOf("shep-call-3", "shep-call-1"), parsed.shepherdingVisits.map { it.id })
        assertEquals(2, requests.size)
        requests.forEach { request ->
            assertEquals("GET", request.method)
            // WordPress treats only the exact text 1 as asking; without it older apps never see a null visitDate.
            assertEquals("https://example.org/wp-json/clm-mobile/v1/assignments?from=2027-01-11&to=2027-04-11&undated=1", request.url)
        }
    }

    @Test
    fun `a malformed visit is left out on its own`() {
        val visits = JSONArray(fixture.getJSONObject("assignments").getJSONArray("shepherdingVisits").toString())
        fun copy(id: String) = JSONObject(visits.getJSONObject(1).toString()).put("id", id)
        visits.put(copy("shep-2").put("status", "completed"))
        visits.put(copy("shep-3").put("visitDate", "soon"))
        // An empty list says he goes alone.
        visits.put(copy("shep-4").put("otherVisitors", JSONArray()))
        // No readable list of the others: never shown as one he goes on alone, as on the iPhone/iPad.
        visits.put(copy("shep-5").apply { remove("otherVisitors") })
        visits.put(copy("shep-6").put("otherVisitors", "Ben Servant"))
        visits.put(copy("shep-7").put("otherVisitors", JSONObject.NULL))
        visits.put(copy("shep-8").put("otherVisitors", JSONArray().put("Ben Servant").put("")))
        visits.put(copy("shep-9").put("otherVisitors", JSONArray().put("Ben Servant").put(7)))
        visits.put(copy("shep-10").put("otherVisitors", JSONArray(List(MAX_SHEPHERDING_STORED_VISITORS) { "Brother $it" })))
        visits.put(42)

        val assignments = JsonCodec.ownAssignments(assignmentsBase().put("shepherdingVisits", visits).toString())

        assertEquals(listOf("shep-call-3", "shep-call-1", "shep-4"), assignments.shepherdingVisits.map { it.id })
        assertEquals(emptyList<String>(), assignments.shepherdingVisits.last().otherVisitors)
        // Five others, the most a historical call of six can have, are all read.
        val five = JSONArray().put(copy("shep-11").put("otherVisitors", JSONArray(List(MAX_SHEPHERDING_STORED_VISITORS - 1) { "Brother $it" })))
        assertEquals(5, JsonCodec.ownAssignments(assignmentsBase().put("shepherdingVisits", five).toString()).shepherdingVisits.single().otherVisitors.size)
    }

    @Test
    fun `the routes use the existing schedule scope`() {
        listOf("bundle", "save", "remove").forEach { name ->
            assertEquals("schedule:read", harness.route(name).getString("scope"))
        }
        assertTrue(JsonCodec.KNOWN_SERVER_SCOPES.none { "shepherd" in it })
        val elderProfile = JsonCodec.profile(
            JSONObject()
                .put("deviceId", "device-elder")
                .put("mode", "participant")
                .put("scopes", JSONArray().put("session:self").put("assignments:self"))
                .put("participant", JSONObject().put("participantId", "participant-1").put("displayName", "Carl Elder"))
                .put("accessExpiresAt", "2027-01-10 09:00:00")
                .put("refreshExpiresAt", "2027-02-10 09:00:00")
                .put("canManageShepherding", true)
                .toString(),
        )
        assertTrue(elderProfile.canManageShepherding)
    }

    private fun assignmentsBase(): JSONObject = JSONObject()
        .put("from", "2027-01-11")
        .put("to", "2027-04-11")
        .put("assignments", JSONArray())
}

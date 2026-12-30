package za.org.congregationassistant.data

import kotlinx.coroutines.runBlocking
import org.json.JSONArray
import org.json.JSONObject
import org.junit.Assert.assertEquals
import org.junit.Assert.assertFalse
import org.junit.Assert.assertNull
import org.junit.Assert.assertThrows
import org.junit.Assert.assertTrue
import org.junit.Test
import za.org.congregationassistant.data.GroupTurnsFixture.request
import za.org.congregationassistant.data.GroupTurnsFixture.turnsDate
import za.org.congregationassistant.data.GroupTurnsFixture.turnsMeeting

/**
 * Cart Witnessing whose groups take turns (plugin 0.1.334), against the "groupTurns" of
 * contracts/fixtures/mobile-field-service-meetings-v1.json: what the phone reads, and that a
 * body WordPress would refuse is never sent.
 */
class FieldServiceGroupTurnsContractTest {
    private val harness = GroupTurnsFixture.harness
    private val section = GroupTurnsFixture.section
    private val bundleJson = harness.fixture.getJSONObject("bundle")

    @Test
    fun `the meeting and its turns are read in full`() {
        val bundle = GroupTurnsFixture.bundle()

        assertTrue(bundle.groupTurnsSupported)
        assertEquals(section.getString("now"), bundle.now)
        val arrangement = bundle.turnsMeeting
        assertTrue(arrangement.groupsTakeTurns)
        // That is the groups: no brothers take turns at Cart Witnessing.
        assertFalse(arrangement.takesTurns)
        assertTrue(arrangement.cart)
        assertEquals(WHOLE_CONGREGATION_GROUP_ID, arrangement.groupId)
        assertEquals(section.getString("groupName"), arrangement.groupName)
        val turns = requireNotNull(arrangement.groupTurns)
        assertEquals("2027-01-16", turns.startDate)
        assertEquals(listOf(2, 3, 4, 1).map { FieldServiceMeetingGroup(it, "Group $it") }, turns.groups)
        assertEquals(section.getJSONObject("dateCounts").getInt("weekly"), turns.dates.size)
        // The six weeks have the first of the same dates.
        val listed = section.getJSONArray("meetingsInBundle").let { keys -> List(keys.length()) { keys.getString(it) } }
        assertEquals(listed, turns.dates.take(listed.size).map { it.key })
        assertEquals(turns.dates.take(listed.size), bundle.meetings.filter { it.arrangementId == arrangement.id })
    }

    @Test
    fun `every date says who goes and whose turn it is as the fixture does`() {
        val dates = section.getJSONObject("arrangement").getJSONObject("groupTurns").getJSONArray("dates")
        val read = requireNotNull(GroupTurnsFixture.bundle().turnsMeeting.groupTurns).dates
        assertEquals(dates.length(), read.size)
        read.forEachIndexed { index, meeting ->
            val json = dates.getJSONObject(index)
            val turnJson = json.getJSONObject("groupTurn")
            val turn = requireNotNull(meeting.groupTurn)
            assertEquals(json.getString("date"), meeting.date)
            assertEquals(json.getInt("groupId"), meeting.groupId)
            assertEquals(json.getString("groupName"), meeting.groupName)
            assertEquals(json.getString("status") == "cancelled", meeting.cancelled)
            assertEquals(turnJson.getInt("turnGroupId"), turn.turnGroupId)
            assertEquals(turnJson.getString("turnGroupName"), turn.turnGroupName)
            assertEquals(turnJson.getBoolean("chosen"), turn.chosen)
            assertEquals(turnJson.getString("skipped"), turn.skipped.wire)
            assertEquals(turnJson.getBoolean("movesOn"), turn.movesOn)
            assertEquals(turnJson.getBoolean("specialWeek"), turn.specialWeek)
            val events = turnJson.getJSONArray("events")
            assertEquals(
                List(events.length()) { FieldServiceTurnEvent(events.getJSONObject(it).getString("type"), events.getJSONObject(it).getString("label")) },
                turn.events,
            )
        }
        // Each kind is among them, so each was read.
        assertEquals(FieldServiceTurnSkip.entries.toSet(), read.mapNotNull { it.groupTurn?.skipped }.toSet())
        assertTrue(read.any { it.groupTurn?.chosen == true })
    }

    @Test
    fun `a Group Overseer reads the same meeting with every name`() {
        val overseer = GroupTurnsFixture.groupOverseerBundle()

        assertFalse(overseer.canManageAllGroups)
        assertEquals(listOf(FieldServiceMeetingGroup(1, "Group 1")), overseer.groups)
        // WordPress fills in the name of every group, also of those that are not the overseer's.
        assertEquals(GroupTurnsFixture.bundle().arrangements, overseer.arrangements)
        assertEquals(GroupTurnsFixture.bundle().meetings, overseer.meetings)
    }

    @Test
    fun `an answer from an older plugin, or one with the keys null, has no turns`() {
        val today = JsonCodec.fieldServiceMeetingsBundle(bundleJson.toString())
        assertTrue(today.arrangements.none { it.groupsTakeTurns })
        assertTrue(today.meetings.all { it.groupTurn == null })

        val older = harness.copy(bundleJson).apply { remove("groupTurnsSupported") }
        val newer = harness.copy(bundleJson)
        listOf("arrangements" to "groupTurns", "meetings" to "groupTurn").forEach { (list, key) ->
            for (index in 0 until older.getJSONArray(list).length()) {
                older.getJSONArray(list).getJSONObject(index).remove(key)
                newer.getJSONArray(list).getJSONObject(index).put(key, JSONObject.NULL)
            }
        }
        val read = JsonCodec.fieldServiceMeetingsBundle(older.toString())
        assertFalse(read.groupTurnsSupported)
        assertNull(read.now)
        assertEquals(today.arrangements, read.arrangements)
        assertEquals(today.meetings, read.meetings)
        assertEquals(today, JsonCodec.fieldServiceMeetingsBundle(newer.toString()))
    }

    @Test
    fun `a time of day this app cannot read is none, and the meetings are still read`() {
        listOf("9:00", "24:00", "14:00:00", "", 14, JSONObject.NULL).forEach { now ->
            val bundle = JsonCodec.fieldServiceMeetingsBundle(GroupTurnsFixture.bundleJson().put("now", now).toString())
            assertNull("$now", bundle.now)
            assertTrue("$now", bundle.turnsMeeting.groupsTakeTurns)
        }
    }

    @Test
    fun `once today's meeting has begun the turns are those from the next date`() {
        val begun = section.getJSONObject("arrangementOnceBegun")
        val turns = requireNotNull(
            GroupTurnsFixture.bundle { meeting ->
                meeting.getJSONObject("groupTurns").put("startDate", begun.getString("startDate"))
                    .put("groups", JSONArray(begun.getJSONArray("groups").let { ids -> List(ids.length()) { JSONObject().put("id", ids.getInt(it)).put("name", "Group ${ids.getInt(it)}") } }))
            }.turnsMeeting.groupTurns,
        )
        assertEquals("2027-01-23", turns.startDate)
        assertEquals(listOf(3, 4, 1, 2), turns.groups.map { it.id })
        // Today's date is still the first one listed.
        assertEquals(begun.getString("firstDate"), turns.dates.first().date)
    }

    @Test
    fun `turns this app cannot read leave the meeting out with its dates, never shown as an ordinary one`() {
        val broken = listOf<(JSONObject) -> Unit>(
            { it.put("groupTurns", JSONArray()) },
            { it.getJSONObject("groupTurns").put("startDate", JSONObject.NULL) },
            { it.getJSONObject("groupTurns").remove("groups") },
            // A list with a group missing would be saved without it.
            { it.getJSONObject("groupTurns").getJSONArray("groups").getJSONObject(1).put("name", "") },
        )
        broken.forEachIndexed { case, change ->
            val json = GroupTurnsFixture.bundleJson()
            change(json.getJSONArray("arrangements").getJSONObject(1))
            val bundle = JsonCodec.fieldServiceMeetingsBundle(json.toString())
            assertEquals("case $case", listOf("fsm-arr-sat-1"), bundle.arrangements.map { it.id })
            assertTrue("case $case", bundle.meetings.none { it.arrangementId == "fsm-arr-turns-1" })
        }
        // One date with a reason for skipping it that this app does not know goes on its own.
        val unknown = GroupTurnsFixture.bundle { meeting ->
            meeting.getJSONObject("groupTurns").getJSONArray("dates").getJSONObject(2).getJSONObject("groupTurn").put("skipped", "holiday")
        }
        assertFalse("2027-01-30" in requireNotNull(unknown.turnsMeeting.groupTurns).dates.map { it.date })
        assertEquals(12, requireNotNull(unknown.turnsMeeting.groupTurns).dates.size)
        assertTrue(unknown.meetings.none { it.key == "fsm-arr-turns-1|2027-01-30" })
    }

    @Test
    fun `a list with no active group left has no dates and is still read`() {
        val bundle = GroupTurnsFixture.bundle { meeting ->
            meeting.getJSONObject("groupTurns").put("groups", JSONArray()).put("dates", JSONArray())
        }
        assertEquals(emptyList<FieldServiceMeetingGroup>(), bundle.turnsMeeting.groupTurns?.groups)
        assertEquals(emptyList<FieldServiceMeeting>(), bundle.turnsMeeting.groupTurns?.dates)
        assertTrue(bundle.turnsMeeting.groupsTakeTurns)
    }

    @Test
    fun `a body WordPress would refuse is never sent`() {
        val cart = FieldServiceArrangementSave(
            type = FieldServiceMeetingType.CART_WITNESSING,
            weekday = 6,
            startTime = "09:00",
            locationLabel = "Main Road shops",
        )
        val edit = FieldServiceArrangementSave(id = "fsm-arr-turns-1", rowVersion = 4)
        val list = listOf(2, 3, 4, 1)
        listOf(
            // The fixture's refusals, each with the body it lists.
            cart.copy(groupTurns = groups("tooFew")),
            cart.copy(groupTurns = groups("twice")),
            cart.copy(type = FieldServiceMeetingType.MIDWEEK, groupTurns = groups("otherType")),
            edit.copy(groupTurns = groups("turnOffWithoutGroup")),
            edit.copy(groupTurns = groups("withRealGroup"), groupTurnsStartDate = "2027-01-16", groupId = 2),
            // A list without its type, too many groups, and group 0 in the list.
            cart.copy(type = null, groupTurns = list),
            cart.copy(groupTurns = (1..MAX_GROUP_TURNS + 1).toList()),
            cart.copy(groupTurns = listOf(0, 2)),
            // A first turn alone, with turns that end, or on no date.
            edit.copy(groupTurnsStartDate = "2027-01-16"),
            edit.copy(groupTurns = emptyList(), groupId = 2, groupTurnsStartDate = "2027-01-16"),
            edit.copy(groupTurns = list, groupTurnsStartDate = "2027-02-30"),
            // A new meeting has no turns to end, and Cart Witnessing without turns needs a group.
            cart.copy(groupTurns = emptyList(), groupId = 2),
            cart.copy(groupId = 0),
            cart,
        ).forEach { save ->
            assertThrows(save.toString(), IllegalArgumentException::class.java) { JsonCodec.fieldServiceArrangementBody(save) }
        }
        val moves = FieldServiceDateSave(arrangementId = "fsm-arr-turns-1", date = "2027-01-30", turnMovesOn = true)
        listOf(
            // Only a skipped date moves a turn on, and a one-off has no turns.
            moves,
            moves.copy(status = FieldServiceMeetingStatus.SCHEDULED),
            FieldServiceDateSave(date = "2027-01-30", groupId = 1, startTime = "09:00", locationLabel = "Hall", status = FieldServiceMeetingStatus.CANCELLED, turnMovesOn = true),
            // Whose turn it was goes with a skip or a hold only, and is a group's.
            moves.copy(turnMovesOn = null, startTime = "10:00", turnGroupId = 4),
            moves.copy(status = FieldServiceMeetingStatus.CANCELLED, turnGroupId = 0),
            FieldServiceDateSave(date = "2027-01-30", groupId = 1, startTime = "09:00", locationLabel = "Hall", status = FieldServiceMeetingStatus.SCHEDULED, turnGroupId = 1),
        ).forEach { save ->
            assertThrows(save.toString(), IllegalArgumentException::class.java) { JsonCodec.fieldServiceDateBody(save) }
        }
        assertThrows(IllegalArgumentException::class.java) { JsonCodec.fieldServiceDateRemovalBody(rowVersion = 2, turnGroupId = 0) }
    }

    @Test
    fun `undoing a skip removes the stored date and names whose turn it was`() = runBlocking {
        val requests = mutableListOf<MobileHttpRequest>()
        val client = harness.client(requests) { MobileHttpResponse(200, "{\"success\":true}") }

        client.removeFieldServiceDate("fsm-turns-date-2", rowVersion = 2, turnGroupId = 2)

        harness.assertWrite(requests.single(), "removeDate", request("undoSkip"), id = "fsm-turns-date-2")
        val path = section.getJSONObject("requests").getJSONObject("undoSkip").getString("path")
        assertEquals("https://example.org/wp-json$path", requests.single().url)
    }

    @Test
    fun `a turn that is another group's by now is refused as a changed row, saved or removed`() = runBlocking {
        val seen = section.getJSONObject("requests").getJSONObject("turnSeenHasChanged")
        val requests = mutableListOf<MobileHttpRequest>()
        val answer = JSONObject().put("code", seen.getString("code")).put("message", "Someone else changed this. Refresh and try again.")
        val client = harness.client(requests) { MobileHttpResponse(seen.getInt("status"), answer.toString()) }
        val skip = FieldServiceDateSave(
            arrangementId = "fsm-arr-turns-1",
            date = "2027-01-30",
            status = FieldServiceMeetingStatus.CANCELLED,
            turnMovesOn = false,
            turnGroupId = 1,
        )

        listOf(
            runCatching { client.saveFieldServiceDate(skip) },
            runCatching { client.removeFieldServiceDate("fsm-turns-date-2", rowVersion = 2, turnGroupId = 1) },
        ).forEach { refused ->
            val error = refused.exceptionOrNull() as ApiException
            assertEquals(seen.getInt("status"), error.status)
            assertEquals(seen.getString("code"), error.code.removePrefix("clm_"))
        }
        harness.assertWrite(requests.first(), "saveDate", seen.getJSONObject("request"))
    }

    @Test
    fun `a date that is whoever's turn again is no longer stored, and the save and the list are read`() = runBlocking {
        val whoevers = section.getJSONObject("requests").getJSONObject("whoeversTurn")
        val date = GroupTurnsFixture.bundleJson().getJSONArray("arrangements").getJSONObject(1).getJSONObject("groupTurns").getJSONArray("dates").getJSONObject(1)
        fun JSONObject.noLongerStored() = apply {
            put("overrideId", JSONObject.NULL).put("rowVersion", JSONObject.NULL)
            put("changed", whoevers.getBoolean("responseChanged")).put("detailsChanged", whoevers.getBoolean("responseDetailsChanged"))
            put("groupId", 3).put("groupName", "Group 3").getJSONObject("groupTurn").put("chosen", false)
        }
        val requests = mutableListOf<MobileHttpRequest>()
        val client = harness.client(requests) { MobileHttpResponse(200, harness.copy(date).noLongerStored().toString()) }

        client.saveFieldServiceDate(FieldServiceDateSave(overrideId = "fsm-turns-date-1", rowVersion = 1, groupId = 0))

        harness.assertWrite(requests.single(), "saveDate", whoevers.getJSONObject("request"))
        val read = GroupTurnsFixture.bundle { it.getJSONObject("groupTurns").getJSONArray("dates").getJSONObject(1).noLongerStored() }.turnsDate("2027-01-23")
        assertNull(read.overrideId)
        assertNull(read.rowVersion)
        assertFalse(read.changed || read.detailsChanged)
    }

    @Test
    fun `a list without a first turn may be sent for a new meeting`() = runBlocking {
        val requests = mutableListOf<MobileHttpRequest>()
        val client = harness.client(requests) { MobileHttpResponse(200, "{}") }

        client.saveFieldServiceArrangement(
            FieldServiceArrangementSave(
                type = FieldServiceMeetingType.CART_WITNESSING,
                weekday = 6,
                startTime = "09:00",
                locationLabel = "Main Road shops",
                groupTurns = listOf(2, 3, 4, 1),
            ),
        )

        harness.assertWrite(requests.single(), "saveArrangement", request("createWithoutStart"))
    }

    @Test
    fun `a chosen group's date names the group that goes, never the one whose turn it was`() {
        val chosen = GroupTurnsFixture.bundle().turnsDate("2027-01-23")
        assertEquals(4, chosen.groupId)
        assertEquals(3, chosen.groupTurn?.turnGroupId)
        assertNull(GroupTurnsFixture.bundle().meetings.single { it.key == "fsm-one-1" }.groupTurn)
    }

    private fun groups(name: String): List<Int> =
        request(name).getJSONArray("groupTurns").let { ids -> List(ids.length()) { ids.getInt(it) } }
}

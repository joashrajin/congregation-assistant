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
import za.org.congregationassistant.ui.FIELD_SERVICE_ROTATION_INVALID_MESSAGE
import za.org.congregationassistant.ui.FieldServiceRestore
import za.org.congregationassistant.ui.fieldServiceMeetingProblem
import za.org.congregationassistant.ui.fieldServiceRestore
import za.org.congregationassistant.ui.screens.arrangementSave
import za.org.congregationassistant.ui.screens.cancelDateSave
import za.org.congregationassistant.ui.screens.dateChangeSave
import za.org.congregationassistant.ui.screens.draft
import za.org.congregationassistant.ui.screens.meetingGroupChoices
import za.org.congregationassistant.ui.screens.oneOffSave
import za.org.congregationassistant.ui.screens.newFieldServiceMeetingDraft
import za.org.congregationassistant.ui.screens.restoreDateSave
import za.org.congregationassistant.ui.screens.withMonthWeek
import za.org.congregationassistant.ui.screens.withRepeat

/**
 * Meetings for field service against contracts/fixtures/mobile-field-service-meetings-v1.json,
 * the fixture the plugin, the WordPress console and the iPhone/iPad web app are tested with
 * too: what the phone reads, and every route and body it sends.
 */
class FieldServiceMeetingsContractTest {
    private val harness = MeetingsContractHarness("contracts/fixtures/mobile-field-service-meetings-v1.json")
    private val fixture = harness.fixture
    private val bundleJson = fixture.getJSONObject("bundle")

    // ---- GET /field-service-meetings ------------------------------------------------

    @Test
    fun `the bundle is read in full`() {
        val bundle = JsonCodec.fieldServiceMeetingsBundle(bundleJson.toString())

        assertEquals("2027-01-11", bundle.today)
        assertEquals("2027-01-11", bundle.from)
        assertEquals("2027-01-24", bundle.to)
        assertFalse(bundle.canManageAllGroups)
        assertEquals(listOf(FieldServiceMeetingGroup(1, "Group 1")), bundle.groups)
        assertEquals(
            listOf(
                FieldServiceArrangement(
                    id = "fsm-arr-sat-1",
                    rowVersion = 3,
                    groupId = 1,
                    groupName = "Group 1",
                    weekday = 6,
                    startTime = "08:30",
                    locationLabel = "Kingdom Hall",
                    conductorParticipantId = "participant-elder-1",
                    conductorName = "Alan Elder",
                    zoomUrl = null,
                    locationNotes = "Use the back entrance",
                ),
            ),
            bundle.arrangements,
        )
        assertEquals(listOf("fsm-arr-sat-1|2027-01-16", "fsm-one-1", "fsm-arr-sat-1|2027-01-23"), bundle.meetings.map { it.key })
        val (weekly, oneOff, cancelled) = bundle.meetings
        // Since plugin 0.1.219 each says its type, and how it repeats.
        assertEquals(FieldServiceMeetingType.MIDWEEK, bundle.arrangements.single().type)
        assertEquals(FieldServiceRepeat.WEEKLY, bundle.arrangements.single().repeat)
        assertNull(bundle.arrangements.single().monthWeek)
        assertEquals(listOf(FieldServiceMeetingType.MIDWEEK), bundle.meetings.map { it.type }.distinct())
        assertEquals(
            listOf(FieldServiceMeetingRepeat.WEEKLY, FieldServiceMeetingRepeat.ONCE, FieldServiceMeetingRepeat.WEEKLY),
            bundle.meetings.map { it.repeat },
        )
        assertEquals("fsm-arr-sat-1", weekly.arrangementId)
        assertNull(weekly.overrideId)
        assertNull(weekly.rowVersion)
        assertFalse(weekly.changed)
        assertFalse(weekly.detailsChanged)
        assertFalse(weekly.oneOff)
        assertTrue(oneOff.oneOff)
        assertEquals("fsm-one-1", oneOff.overrideId)
        assertEquals(1, oneOff.rowVersion)
        assertTrue(oneOff.detailsChanged)
        assertEquals("https://zoom.example/j/123", oneOff.zoomUrl)
        assertNull(oneOff.locationNotes)
        // A cancelled date is listed, so it can be restored.
        assertTrue(cancelled.cancelled)
        assertTrue(cancelled.changed)
        // Only cancelled: nothing else about the date was changed.
        assertFalse(cancelled.detailsChanged)
        assertEquals("fsm-ovr-1", cancelled.overrideId)
        assertEquals(2, cancelled.rowVersion)
        assertEquals(
            listOf(
                FieldServiceConductorCandidate("participant-elder-1", "Alan Elder", 1, Appointment.ELDER),
                FieldServiceConductorCandidate("participant-servant-2", "Ben Servant", 1, Appointment.MINISTERIAL_SERVANT),
                FieldServiceConductorCandidate("participant-elder-3", "Carl Elder", 2, Appointment.ELDER),
            ),
            bundle.candidates,
        )
    }

    @Test
    fun `an item WordPress can't describe is left out on its own`() {
        val json = harness.copy(bundleJson)
        json.getJSONArray("arrangements").put(JSONObject(json.getJSONArray("arrangements").getJSONObject(0).toString()).put("id", "fsm-2").put("weekday", 8))
        json.getJSONArray("arrangements").put(JSONObject(json.getJSONArray("arrangements").getJSONObject(0).toString()).put("id", "fsm-3").put("startTime", "8:30"))
        json.getJSONArray("arrangements").put("not an object")
        val template = json.getJSONArray("arrangements").getJSONObject(0).toString()
        // A type or a repeat this app does not know, and a monthly meeting without a week it can read.
        json.getJSONArray("arrangements").put(JSONObject(template).put("id", "fsm-evening").put("type", "evening_witnessing"))
        json.getJSONArray("arrangements").put(JSONObject(template).put("id", "fsm-yearly").put("repeat", "yearly"))
        json.getJSONArray("arrangements").put(JSONObject(template).put("id", "fsm-month-6").put("repeat", "monthly").put("monthWeek", 6))
        json.getJSONArray("arrangements").put(JSONObject(template).put("id", "fsm-month-none").put("repeat", "monthly"))
        val meetings = json.getJSONArray("meetings")
        val dated = meetings.getJSONObject(2).toString()
        // The dates of a repeating meeting this app could not read go with it: they would offer
        // "Change this date" and "Back to monthly" with no card to say what repeats.
        meetings.put(JSONObject(dated).put("key", "fsm-month-6|2027-02-06").put("arrangementId", "fsm-month-6").put("repeat", "monthly"))
        meetings.put(JSONObject(dated).put("key", "fsm-evening|2027-01-23").put("arrangementId", "fsm-evening"))
        meetings.put(JSONObject(dated).put("key", "fsm-2|2027-01-17").put("arrangementId", "fsm-2"))
        // A dated meeting of its own that this app cannot describe is left out on its own.
        meetings.put(JSONObject(dated).put("key", "type").put("type", "evening_witnessing"))
        meetings.put(JSONObject(dated).put("key", "repeat").put("repeat", "yearly"))
        meetings.put(JSONObject(dated).put("key", "once").put("repeat", "once"))
        meetings.getJSONObject(0).put("status", "postponed")
        meetings.getJSONObject(1).put("rowVersion", JSONObject.NULL)
        meetings.put(JSONObject(meetings.getJSONObject(2).toString()).put("key", "x").put("arrangementId", JSONObject.NULL).put("overrideId", JSONObject.NULL))
        meetings.put(JSONObject(meetings.getJSONObject(2).toString()).put("key", "y").put("date", "2027-02-30"))
        meetings.put(JSONObject(meetings.getJSONObject(2).toString()).put("key", "z").put("locationLabel", "x".repeat(121)))
        // The same key twice would break the list; the second is left out.
        meetings.put(JSONObject(meetings.getJSONObject(2).toString()))
        json.getJSONArray("candidates").getJSONObject(1).put("appointment", "publisher")
        json.getJSONArray("candidates").getJSONObject(2).put("id", "../etc")
        json.getJSONArray("groups").put(JSONObject().put("id", 0).put("name", "Zero"))

        val bundle = JsonCodec.fieldServiceMeetingsBundle(json.toString())

        assertEquals(listOf("fsm-arr-sat-1"), bundle.arrangements.map { it.id })
        assertEquals(listOf("fsm-arr-sat-1|2027-01-23"), bundle.meetings.map { it.key })
        assertEquals(listOf("participant-elder-1"), bundle.candidates.map { it.id })
        assertEquals(listOf(1), bundle.groups.map { it.id })
    }

    @Test
    fun `a monthly date stays when its meeting is simply not in the list`() {
        // Another group's monthly meeting with one date moved into this account's group: the
        // meeting itself is not listed, and nothing about it failed to read.
        val json = harness.copy(bundleJson)
        val foreign = JSONObject(fixture.getJSONObject("monthly").getJSONObject("meeting").toString())
            .put("key", "fsm-foreign-month|2027-02-06")
            .put("arrangementId", "fsm-foreign-month")
            .put("overrideId", "fsm-ovr-9")
            .put("rowVersion", 1)
            .put("changed", true)
            .put("groupId", 1)
            .put("groupName", "Group 1")
        json.getJSONArray("meetings").put(foreign)
        // A weekly one likewise, as before.
        json.getJSONArray("meetings").put(JSONObject(foreign.toString()).put("key", "fsm-foreign-week|2027-01-20").put("arrangementId", "fsm-foreign-week").put("repeat", "weekly"))

        val bundle = JsonCodec.fieldServiceMeetingsBundle(json.toString())

        assertEquals(listOf("fsm-arr-sat-1"), bundle.arrangements.map { it.id })
        val kept = bundle.meetings.takeLast(2)
        assertEquals(listOf("fsm-foreign-month|2027-02-06", "fsm-foreign-week|2027-01-20"), kept.map { it.key })
        assertEquals(listOf(FieldServiceMeetingRepeat.MONTHLY, FieldServiceMeetingRepeat.WEEKLY), kept.map { it.repeat })
        assertTrue(kept.first().monthly)
        assertEquals(FieldServiceMeetingType.AFTERNOON_WITNESSING, kept.first().type)
    }

    @Test
    fun `types and monthly meetings are read, and a bundle from before them reads as Midweek and weekly`() {
        val types = fixture.getJSONObject("types")
        val monthly = fixture.getJSONObject("monthly")
        val limits = fixture.getJSONObject("limits")
        // The wire names and the labels are the fixture's, in its order.
        assertEquals(strings(limits.getJSONArray("types")), FieldServiceMeetingType.entries.map { it.wire })
        assertEquals(strings(limits.getJSONArray("repeats")), FieldServiceRepeat.entries.map { it.wire })
        assertEquals(strings(limits.getJSONArray("meetingRepeats")), FieldServiceMeetingRepeat.entries.map { it.wire })
        FieldServiceMeetingType.entries.forEach { type -> assertEquals(types.getJSONObject("labels").getString(type.wire), type.label) }
        assertEquals(FieldServiceMeetingType.MIDWEEK, FieldServiceMeetingType.fromWire(types.getString("default")))
        assertEquals(strings(monthly.getJSONObject("monthWeekLabels").names()!!).map(String::toInt).sorted(), (MONTH_WEEK_FIRST..MONTH_WEEK_LAST).toList())

        val json = harness.copy(bundleJson).put("canManageAllGroups", true)
        json.getJSONArray("arrangements")
            .put(JSONObject(types.getJSONObject("saveCartCreate").getJSONObject("response").toString()).put("id", "fsm-arr-cart-1"))
            .put(JSONObject(monthly.getJSONObject("saveArrangementCreate").getJSONObject("response").toString()).put("id", "fsm-arr-month-1"))
        json.getJSONArray("meetings").put(JSONObject(monthly.getJSONObject("meeting").toString()))

        val bundle = JsonCodec.fieldServiceMeetingsBundle(json.toString())

        val (midweek, cart, afternoon) = bundle.arrangements
        assertEquals(FieldServiceMeetingType.MIDWEEK, midweek.type)
        assertEquals(FieldServiceMeetingType.CART_WITNESSING, cart.type)
        assertTrue(cart.cart)
        assertEquals(FieldServiceRepeat.WEEKLY, cart.repeat)
        assertNull(cart.monthWeek)
        assertNull(cart.conductorParticipantId)
        assertFalse(cart.takesTurns)
        assertEquals(FieldServiceMeetingType.AFTERNOON_WITNESSING, afternoon.type)
        assertEquals(FieldServiceRepeat.MONTHLY, afternoon.repeat)
        assertEquals(1, afternoon.monthWeek)
        assertEquals("2027-02-06", afternoon.rotationStartDate)
        val date = bundle.meetings.last()
        assertEquals("fsm-arr-month-1|2027-02-06", date.key)
        assertEquals(FieldServiceMeetingRepeat.MONTHLY, date.repeat)
        assertEquals(FieldServiceMeetingType.AFTERNOON_WITNESSING, date.type)
        assertTrue(date.conductorFromRotation)

        // Before plugin 0.1.219 none of the keys is sent: everything is Midweek, weekly or a one-off.
        val older = harness.copy(bundleJson)
        for (index in 0 until older.getJSONArray("arrangements").length()) {
            older.getJSONArray("arrangements").getJSONObject(index).apply { remove("type"); remove("repeat"); remove("monthWeek") }
        }
        for (index in 0 until older.getJSONArray("meetings").length()) {
            older.getJSONArray("meetings").getJSONObject(index).apply { remove("type"); remove("repeat") }
        }
        assertEquals(JsonCodec.fieldServiceMeetingsBundle(bundleJson.toString()), JsonCodec.fieldServiceMeetingsBundle(older.toString()))
    }

    private fun strings(array: JSONArray): List<String> = List(array.length()) { array.getString(it) }

    @Test
    fun `a list longer than its limit shows its first items instead of nothing`() {
        val json = harness.copy(bundleJson)
        val template = json.getJSONArray("meetings").getJSONObject(1)
        val meetings = JSONArray()
        repeat(MAX_FIELD_SERVICE_MEETINGS + 5) { index ->
            meetings.put(JSONObject(template.toString()).put("key", "one-$index").put("overrideId", "one-$index"))
        }
        json.put("meetings", meetings)

        val bundle = JsonCodec.fieldServiceMeetingsBundle(json.toString())

        assertEquals(MAX_FIELD_SERVICE_MEETINGS, bundle.meetings.size)
        assertEquals("one-0", bundle.meetings.first().key)
    }

    @Test
    fun `a bundle without its dates is refused`() {
        listOf("today", "from", "to").forEach { key ->
            assertThrows(IllegalArgumentException::class.java) {
                JsonCodec.fieldServiceMeetingsBundle(harness.copy(bundleJson).apply { remove(key) }.toString())
            }
        }
        assertThrows(IllegalArgumentException::class.java) {
            JsonCodec.fieldServiceMeetingsBundle(harness.copy(bundleJson).put("to", "2027-01-01").toString())
        }
    }

    @Test
    fun `the bundle is a signed GET of six weeks from the congregation's today`() = runBlocking {
        val requests = mutableListOf<MobileHttpRequest>()
        val client = harness.client(requests) { MobileHttpResponse(200, bundleJson.toString()) }

        val bundle = client.fieldServiceMeetings(LocalDate.parse("2027-01-11"), LocalDate.parse("2027-02-21"))

        assertEquals(3, bundle.meetings.size)
        val request = requests.single()
        assertEquals(harness.route("bundle").getString("method"), request.method)
        assertTrue(request.url, request.url.startsWith(harness.url("bundle") + "?"))
        assertTrue(request.url.contains("from=2027-01-11"))
        assertTrue(request.url.contains("to=2027-02-21"))
        // Whole-congregation meetings (group 0) are sent only to apps that ask for them.
        val query = fixture.getJSONObject("wholeCongregation").getJSONObject("bundleQuery")
        assertTrue("wholeCongregation" in harness.route("bundle").getJSONArray("queryKeys").let { keys -> List(keys.length()) { keys.getString(it) } })
        assertTrue(request.url, request.url.contains("wholeCongregation=" + query.getString("wholeCongregation")))
        // Monthly meetings likewise (plugin 0.1.219): this app always asks for them. The keys sent
        // are exactly the route's; the client writes them in alphabetical order, as it signs them.
        val sent = request.url.substringAfter("?").split("&").associate { it.substringBefore("=") to it.substringAfter("=") }
        assertEquals(strings(harness.route("bundle").getJSONArray("queryKeys")).sorted(), sent.keys.toList())
        // So are Cart Witnessing meetings whose groups take turns (plugin 0.1.334).
        val groupTurnsQuery = fixture.getJSONObject("groupTurns").getJSONObject("bundleQuery")
        assertEquals(groupTurnsQuery.keys().asSequence().associateWith(groupTurnsQuery::getString), sent)
        val monthlyQuery = fixture.getJSONObject("monthly").getJSONObject("bundleQuery")
        assertEquals(monthlyQuery.keys().asSequence().associateWith(monthlyQuery::getString), sent - "groupTurns")
        assertEquals("1", sent["monthly"])
        assertEquals("1", sent["groupTurns"])
        // What an app before 0.59.0 sends has no such keys, which is how WordPress tells them apart.
        val olderQuery = fixture.getJSONObject("olderApps").getJSONObject("bundleQuery")
        assertFalse(olderQuery.has("monthly") || olderQuery.has("groupTurns"))
        assertTrue(request.body.isEmpty())
        // Longer than WordPress allows: never sent.
        assertThrows(IllegalArgumentException::class.java) {
            runBlocking { client.fieldServiceMeetings(LocalDate.parse("2027-01-11"), LocalDate.parse("2027-06-01")) }
        }
        assertEquals(1, requests.size)
    }

    // ---- writes ------------------------------------------------------------------------

    @Test
    fun `adding a weekly meeting sends the fixture's body`() = runBlocking {
        val requests = mutableListOf<MobileHttpRequest>()
        val client = harness.client(requests) { MobileHttpResponse(200, fixture.getJSONObject("saveArrangementCreate").getJSONObject("response").toString()) }
        val bundle = JsonCodec.fieldServiceMeetingsBundle(bundleJson.toString())
        val draft = newFieldServiceMeetingDraft(bundle.groups).copy(
            weekday = 3,
            startTime = "9:15",
            locationLabel = " Kingdom Hall ",
            conductorParticipantId = "participant-servant-2",
        )

        client.saveFieldServiceArrangement(requireNotNull(draft.arrangementSave(null).getOrThrow()))

        harness.assertWrite(requests.single(), "saveArrangement", fixture.getJSONObject("saveArrangementCreate").getJSONObject("request"))
        // A Midweek weekly meeting names neither its type nor its repeat: the body an app before
        // 0.59.0 sends, which a plugin before 0.1.219 (it refuses keys it does not know) still saves.
        val body = JSONObject(String(requests.single().body, Charsets.UTF_8))
        NEW_KEYS.forEach { key -> assertFalse(key, body.has(key)) }
        // The same meeting without a conductor is, key for key, what the fixture says an older app sends.
        val plain = newFieldServiceMeetingDraft(bundle.groups).copy(weekday = 3, startTime = "09:30", locationLabel = "Kingdom Hall")
        assertEquals(
            MeetingsContractHarness.canonical(fixture.getJSONObject("olderApps").getJSONObject("create").getJSONObject("request")),
            CanonicalJson.encode(JsonCodec.fieldServiceArrangementBody(requireNotNull(plain.arrangementSave(null).getOrThrow()))),
        )
    }

    @Test
    fun `a Cart Witnessing meeting sends its type and never a conductor`() = runBlocking {
        val example = fixture.getJSONObject("types").getJSONObject("saveCartCreate")
        val requests = mutableListOf<MobileHttpRequest>()
        val client = harness.client(requests) { MobileHttpResponse(200, example.getJSONObject("response").toString()) }
        val bundle = JsonCodec.fieldServiceMeetingsBundle(bundleJson.toString())
        val draft = newFieldServiceMeetingDraft(bundle.meetingGroupChoices(FieldServiceMeetingType.CART_WITNESSING)).copy(
            type = FieldServiceMeetingType.CART_WITNESSING,
            weekday = 6,
            startTime = "09:00",
            locationLabel = "Main Road shops",
            // Chosen while another type was showing: never sent for Cart Witnessing.
            conductorParticipantId = "participant-elder-1",
        )

        client.saveFieldServiceArrangement(requireNotNull(draft.arrangementSave(null).getOrThrow()))

        harness.assertWrite(requests.single(), "saveArrangement", example.getJSONObject("request"))
        // What WordPress would refuse is never sent: a conductor (409) or the whole congregation (403).
        val types = fixture.getJSONObject("types")
        assertEquals(409, types.getJSONObject("cartWithConductor").getInt("status"))
        assertEquals(403, types.getJSONObject("cartWholeCongregation").getInt("status"))
        val cart = FieldServiceArrangementSave(groupId = 1, weekday = 6, startTime = "09:00", locationLabel = "Main Road shops", type = FieldServiceMeetingType.CART_WITNESSING)
        listOf(
            cart.copy(conductorParticipantId = Clearable("participant-elder-1")),
            cart.copy(conductorRotation = listOf("participant-elder-1", "participant-servant-2")),
            cart.copy(groupId = WHOLE_CONGREGATION_GROUP_ID),
        ).forEach { save ->
            assertThrows(save.toString(), IllegalArgumentException::class.java) { JsonCodec.fieldServiceArrangementBody(save) }
        }
        assertEquals(1, requests.size)
        // Changing a stored meeting to Cart Witnessing is its type alone, as the fixture's refused example is.
        val stored = bundle.arrangements.single().copy(rowVersion = 1)
        assertEquals(
            MeetingsContractHarness.canonical(types.getJSONObject("cartWithWholeCongregationDate").getJSONObject("request")),
            CanonicalJson.encode(JsonCodec.fieldServiceArrangementBody(requireNotNull(stored.draft().copy(type = FieldServiceMeetingType.CART_WITNESSING).arrangementSave(stored).getOrThrow()))),
        )
    }

    @Test
    fun `a monthly Afternoon Witnessing meeting with brothers taking turns sends the fixture's body`() = runBlocking {
        val example = fixture.getJSONObject("monthly").getJSONObject("saveArrangementCreate")
        val requests = mutableListOf<MobileHttpRequest>()
        val client = harness.client(requests) { MobileHttpResponse(200, example.getJSONObject("response").toString()) }
        val bundle = JsonCodec.fieldServiceMeetingsBundle(harness.copy(bundleJson).put("canManageAllGroups", true).toString())
        val new = newFieldServiceMeetingDraft(bundle.meetingGroupChoices())
        val draft = new.copy(
            type = FieldServiceMeetingType.AFTERNOON_WITNESSING,
            groupId = WHOLE_CONGREGATION_GROUP_ID,
            weekday = 6,
            startTime = "14:00",
            locationLabel = "Kingdom Hall",
            takesTurns = true,
            conductorRotation = listOf("participant-elder-1", "participant-servant-2", "participant-elder-3"),
        ).withRepeat(FieldServiceRepeat.MONTHLY, new)
        // Monthly starts on the first week, the fixture's.
        assertEquals(example.getJSONObject("request").getInt("monthWeek"), draft.monthWeek)

        client.saveFieldServiceArrangement(requireNotNull(draft.arrangementSave(null).getOrThrow()))

        harness.assertWrite(requests.single(), "saveArrangement", example.getJSONObject("request"))
        // The week is sent as a number, and a monthly body without one (or a weekly one with one) is never sent.
        assertEquals(1, JSONObject(String(requests.single().body, Charsets.UTF_8)).get("monthWeek"))
        val base = FieldServiceArrangementSave(groupId = 1, weekday = 6, startTime = "14:00", locationLabel = "Kingdom Hall")
        listOf(
            base.copy(repeat = FieldServiceRepeat.MONTHLY),
            base.copy(repeat = FieldServiceRepeat.MONTHLY, monthWeek = Clearable("6")),
            base.copy(repeat = FieldServiceRepeat.MONTHLY, monthWeek = Clearable("0")),
            base.copy(repeat = FieldServiceRepeat.MONTHLY, monthWeek = Clearable("first")),
            base.copy(repeat = FieldServiceRepeat.MONTHLY, monthWeek = Clearable(null)),
            base.copy(monthWeek = Clearable("1")),
            FieldServiceArrangementSave(id = "fsm-arr-sat-1", rowVersion = 1, repeat = FieldServiceRepeat.MONTHLY),
            FieldServiceArrangementSave(id = "fsm-arr-sat-1", rowVersion = 1, repeat = FieldServiceRepeat.WEEKLY, monthWeek = Clearable("2")),
            FieldServiceArrangementSave(id = "fsm-arr-sat-1", rowVersion = 1, monthWeek = Clearable(null)),
        ).forEach { save ->
            assertThrows(save.toString(), IllegalArgumentException::class.java) { JsonCodec.fieldServiceArrangementBody(save) }
        }
        // A stored weekly meeting made monthly: the fixture's change, the repeat and its week.
        val stored = bundle.arrangements.single().copy(rowVersion = 1)
        val opened = stored.draft()
        assertEquals(
            MeetingsContractHarness.canonical(fixture.getJSONObject("monthly").getJSONObject("patternChangeKeepsFittingDates").getJSONObject("request")),
            CanonicalJson.encode(JsonCodec.fieldServiceArrangementBody(requireNotNull(opened.withRepeat(FieldServiceRepeat.MONTHLY, opened).arrangementSave(stored).getOrThrow()))),
        )
        // Back to weekly clears the week with null; another week names it alone.
        val monthlyStored = stored.copy(repeat = FieldServiceRepeat.MONTHLY, monthWeek = 1)
        val monthlyOpened = monthlyStored.draft()
        assertEquals(
            mapOf("id" to "fsm-arr-sat-1", "rowVersion" to 1, "repeat" to "weekly", "monthWeek" to null),
            JsonCodec.fieldServiceArrangementBody(requireNotNull(monthlyOpened.withRepeat(FieldServiceRepeat.WEEKLY, monthlyOpened).arrangementSave(monthlyStored).getOrThrow())),
        )
        assertEquals(
            mapOf("id" to "fsm-arr-sat-1", "rowVersion" to 1, "monthWeek" to 5),
            JsonCodec.fieldServiceArrangementBody(requireNotNull(monthlyOpened.withMonthWeek(5, monthlyOpened).arrangementSave(monthlyStored).getOrThrow())),
        )
    }

    @Test
    fun `a Cart Witnessing one-off sends its type, and a date of a repeating meeting never one`() = runBlocking {
        val example = fixture.getJSONObject("types").getJSONObject("addOneOffCart")
        val requests = mutableListOf<MobileHttpRequest>()
        val client = harness.client(requests) { MobileHttpResponse(200, "{}") }
        val draft = newFieldServiceMeetingDraft(listOf(FieldServiceMeetingGroup(1, "Group 1"))).copy(
            type = FieldServiceMeetingType.CART_WITNESSING,
            date = "2027-01-21",
            startTime = "10:00",
            locationLabel = "Main Road shops",
            conductorParticipantId = "participant-servant-2",
        )

        client.saveFieldServiceDate(draft.oneOffSave().getOrThrow())

        harness.assertWrite(requests.single(), "saveDate", example.getJSONObject("request"))
        assertEquals(FieldServiceMeetingType.CART_WITNESSING, FieldServiceMeetingType.fromWire(example.getString("responseType")))
        assertEquals(FieldServiceMeetingRepeat.ONCE, FieldServiceMeetingRepeat.fromWire(example.getString("responseRepeat")))
        // WordPress answers 400 for a type on one date of a repeating meeting: the app never sends one.
        val refused = fixture.getJSONObject("types").getJSONObject("dateOfRepeatingMeeting")
        assertEquals(400, refused.getInt("status"))
        assertThrows(IllegalArgumentException::class.java) {
            JsonCodec.fieldServiceDateBody(
                FieldServiceDateSave(arrangementId = "fsm-arr-sat-1", date = "2027-01-16", type = FieldServiceMeetingType.CART_WITNESSING),
            )
        }
        val weekly = JsonCodec.fieldServiceMeetingsBundle(bundleJson.toString()).meetings.first()
        val change = requireNotNull(weekly.draft().copy(type = FieldServiceMeetingType.CART_WITNESSING, startTime = "09:00").dateChangeSave(weekly).getOrThrow())
        assertFalse(JsonCodec.fieldServiceDateBody(change).containsKey("type"))
        // Nor a conductor or the whole congregation with a cart one-off.
        val cart = FieldServiceDateSave(date = "2027-01-21", groupId = 1, startTime = "10:00", locationLabel = "Main Road shops", type = FieldServiceMeetingType.CART_WITNESSING)
        assertThrows(IllegalArgumentException::class.java) { JsonCodec.fieldServiceDateBody(cart.copy(conductorParticipantId = Clearable("participant-elder-1"))) }
        assertThrows(IllegalArgumentException::class.java) { JsonCodec.fieldServiceDateBody(cart.copy(groupId = WHOLE_CONGREGATION_GROUP_ID)) }
        assertEquals(1, requests.size)
    }

    @Test
    fun `changing a weekly meeting sends only what changed, with the version shown`() = runBlocking {
        val requests = mutableListOf<MobileHttpRequest>()
        val client = harness.client(requests) { MobileHttpResponse(200, "{}") }
        val arrangement = JsonCodec.fieldServiceMeetingsBundle(bundleJson.toString()).arrangements.single()

        client.saveFieldServiceArrangement(requireNotNull(arrangement.draft().copy(startTime = "09:00").arrangementSave(arrangement).getOrThrow()))

        harness.assertWrite(requests.single(), "saveArrangement", fixture.getJSONObject("saveArrangementUpdate").getJSONObject("request"))
        // Nothing changed: nothing to send.
        assertNull(arrangement.draft().arrangementSave(arrangement).getOrThrow())
    }

    @Test
    fun `cancelling a weekly date names the weekly meeting and the date, never a made-up id`() = runBlocking {
        val requests = mutableListOf<MobileHttpRequest>()
        val client = harness.client(requests) { MobileHttpResponse(200, "{}") }
        val weekly = JsonCodec.fieldServiceMeetingsBundle(bundleJson.toString()).meetings.first()

        client.saveFieldServiceDate(cancelDateSave(weekly))

        harness.assertWrite(requests.single(), "saveDate", fixture.getJSONObject("cancelDate").getJSONObject("request"))
    }

    @Test
    fun `restoring a cancelled weekly date removes its stored change at the version shown`() = runBlocking {
        val requests = mutableListOf<MobileHttpRequest>()
        val restore = fixture.getJSONObject("restoreDate")
        val client = harness.client(requests) { MobileHttpResponse(200, restore.getJSONObject("response").toString()) }
        val cancelled = JsonCodec.fieldServiceMeetingsBundle(bundleJson.toString()).meetings.last()
        // detailsChanged false: removing the change brings the weekly meeting back as it is now.
        assertEquals(FieldServiceRestore.REMOVE_CHANGE, fieldServiceRestore(cancelled))

        client.removeFieldServiceDate(requireNotNull(cancelled.overrideId), requireNotNull(cancelled.rowVersion))

        harness.assertWrite(requests.single(), "removeDate", restore.getJSONObject("request"), id = "fsm-ovr-1")
        assertEquals("https://example.org/wp-json" + restore.getString("path"), requests.single().url)
    }

    @Test
    fun `restoring a cancelled date that was also changed keeps the change`() = runBlocking {
        val requests = mutableListOf<MobileHttpRequest>()
        val restore = fixture.getJSONObject("restoreChangedDate")
        val client = harness.client(requests) { MobileHttpResponse(200, "{}") }
        val request = restore.getJSONObject("request")
        val cancelled = JsonCodec.fieldServiceMeetingsBundle(bundleJson.toString()).meetings.last().copy(
            overrideId = request.getString("overrideId"),
            rowVersion = request.getInt("rowVersion"),
            detailsChanged = true,
        )
        assertEquals(FieldServiceRestore.KEEP_CHANGES, fieldServiceRestore(cancelled))

        client.saveFieldServiceDate(restoreDateSave(cancelled))

        harness.assertWrite(requests.single(), "saveDate", request)
        assertEquals(restore.getString("responseStatus"), FieldServiceMeetingStatus.SCHEDULED.wire)
    }

    @Test
    fun `the group reports say it too, for a phone without the schedule`() {
        val month = JSONObject()
            .put("month", 10)
            .put("year", 2026)
            .put("reports", JSONArray())
        assertFalse(JsonCodec.fieldServiceMonth(month.toString()).canManageFieldServiceMeetings)
        val flag = fixture.getJSONObject("fieldServiceFlag").getBoolean("canManageFieldServiceMeetings")
        assertTrue(JsonCodec.fieldServiceMonth(JSONObject(month.toString()).put("canManageFieldServiceMeetings", flag).toString()).canManageFieldServiceMeetings)
        assertFalse(JsonCodec.fieldServiceMonth(JSONObject(month.toString()).put("canManageFieldServiceMeetings", "true").toString()).canManageFieldServiceMeetings)
    }

    @Test
    fun `a bundle from before detailsChanged keeps a stored change's details on a restore`() {
        val json = harness.copy(bundleJson)
        json.getJSONArray("meetings").getJSONObject(2).remove("detailsChanged")
        json.getJSONArray("meetings").getJSONObject(0).remove("detailsChanged")
        val bundle = JsonCodec.fieldServiceMeetingsBundle(json.toString())
        assertTrue(bundle.meetings.last().detailsChanged)
        assertFalse(bundle.meetings.first().detailsChanged)
    }

    @Test
    fun `adding a one-off sends the fixture's body`() = runBlocking {
        val requests = mutableListOf<MobileHttpRequest>()
        val client = harness.client(requests) { MobileHttpResponse(200, "{}") }
        val draft = newFieldServiceMeetingDraft(listOf(FieldServiceMeetingGroup(1, "Group 1"))).copy(
            date = "2027-01-21",
            startTime = "1800",
            locationLabel = "Brother Servant's home",
            conductorParticipantId = "participant-servant-2",
            zoomUrl = "https://zoom.example/j/123",
        )

        client.saveFieldServiceDate(draft.oneOffSave().getOrThrow())

        harness.assertWrite(requests.single(), "saveDate", fixture.getJSONObject("addOneOff").getJSONObject("request"))
        // A Midweek one-off does not name its type: the body an app before 0.59.0 sends.
        val body = JSONObject(String(requests.single().body, Charsets.UTF_8))
        NEW_KEYS.forEach { key -> assertFalse(key, body.has(key)) }
    }

    @Test
    fun `retiring a weekly meeting posts its version`() = runBlocking {
        val requests = mutableListOf<MobileHttpRequest>()
        val client = harness.client(requests) { MobileHttpResponse(200, """{"success":true}""") }

        client.retireFieldServiceArrangement("fsm-arr-sat-1", 3)

        harness.assertWrite(requests.single(), "retireArrangement", JSONObject().put("rowVersion", 3), id = "fsm-arr-sat-1")
        assertThrows(IllegalArgumentException::class.java) { runBlocking { client.retireFieldServiceArrangement("../x", 3) } }
        assertEquals(1, requests.size)
    }

    @Test
    fun `a change to a stored date names it by its own id and clears with null`() {
        val body = JsonCodec.fieldServiceDateBody(
            FieldServiceDateSave(overrideId = "fsm-one-1", rowVersion = 1, zoomUrl = Clearable(null), conductorParticipantId = Clearable("")),
        )
        assertEquals(
            mapOf("overrideId" to "fsm-one-1", "rowVersion" to 1, "zoomUrl" to null, "conductorParticipantId" to null),
            body,
        )
        // A stored change needs its version; a weekly date has none until it is changed.
        assertThrows(IllegalArgumentException::class.java) {
            JsonCodec.fieldServiceDateBody(FieldServiceDateSave(overrideId = "fsm-one-1", startTime = "09:00"))
        }
        assertThrows(IllegalArgumentException::class.java) {
            JsonCodec.fieldServiceDateBody(FieldServiceDateSave(arrangementId = "a", date = "2027-01-16", rowVersion = 2, startTime = "09:00"))
        }
        // Naming a date alone changes nothing.
        assertThrows(IllegalArgumentException::class.java) {
            JsonCodec.fieldServiceDateBody(FieldServiceDateSave(arrangementId = "a", date = "2027-01-16"))
        }
        assertThrows(IllegalArgumentException::class.java) {
            JsonCodec.fieldServiceArrangementBody(FieldServiceArrangementSave(id = "a", rowVersion = 1, locationLabel = "x".repeat(121)))
        }
    }

    // ---- GET /schedule and GET /assignments ---------------------------------------

    @Test
    fun `the schedule says whether this phone manages the meetings, false when it doesn't say`() {
        val base = JSONObject()
            .put("from", "2027-01-11")
            .put("to", "2027-01-24")
            .put("weeks", JSONArray())
            .put("serviceAssignments", JSONArray())
            .put("publicTalks", JSONArray())
        assertFalse(JsonCodec.schedule(base.toString()).canManageFieldServiceMeetings)
        val flags = fixture.getJSONObject("scheduleFlags")
        assertTrue(JsonCodec.schedule(JSONObject(base.toString()).put("canManageFieldServiceMeetings", flags.getBoolean("canManageFieldServiceMeetings")).toString()).canManageFieldServiceMeetings)
        assertFalse(JsonCodec.schedule(JSONObject(base.toString()).put("canManageFieldServiceMeetings", "true").toString()).canManageFieldServiceMeetings)
    }

    @Test
    fun `the publisher's own group's meetings come with the assignments`() {
        val assignments = JsonCodec.ownAssignments(assignmentsWith(fixture.getJSONObject("assignments").getJSONArray("fieldServiceMeetings")).toString())

        assertEquals(
            listOf(
                OwnFieldServiceMeeting("fsm-arr-sat-1|2027-01-16", "2027-01-16", false, "Group 1", "08:30", "Kingdom Hall", "Alan Elder", null, "Use the back entrance", FieldServiceMeetingType.MIDWEEK),
                OwnFieldServiceMeeting("fsm-arr-sat-1|2027-01-23", "2027-01-23", true, "Group 1", "08:30", "Kingdom Hall", "Alan Elder", null, "Use the back entrance", FieldServiceMeetingType.MIDWEEK),
            ),
            assignments.fieldServiceMeetings,
        )
        // A Cart Witnessing meeting says its type and has no conductor.
        val cart = JsonCodec.ownAssignments(assignmentsWith(JSONArray().put(fixture.getJSONObject("types").getJSONObject("assignmentsCart"))).toString())
            .fieldServiceMeetings.single()
        assertEquals(FieldServiceMeetingType.CART_WITNESSING, cart.type)
        assertNull(cart.conductorName)
        // A type this app does not know, or none (before plugin 0.1.219): the meeting is kept, without a type.
        val item = fixture.getJSONObject("assignments").getJSONArray("fieldServiceMeetings").getJSONObject(0)
        val untyped = JSONArray()
            .put(JSONObject(item.toString()).put("key", "unknown").put("type", "evening_witnessing"))
            .put(JSONObject(item.toString()).put("key", "absent").apply { remove("type") })
            .put(JSONObject(item.toString()).put("key", "number").put("type", 3))
        val kept = JsonCodec.ownAssignments(assignmentsWith(untyped).toString()).fieldServiceMeetings
        assertEquals(listOf("unknown", "absent", "number"), kept.map { it.key })
        assertEquals(listOf(null, null, null), kept.map { it.type })
        // Before plugin 0.1.204 the list is absent: none, and the assignments still load.
        assertEquals(emptyList<OwnFieldServiceMeeting>(), JsonCodec.ownAssignments(assignmentsBase().toString()).fieldServiceMeetings)
    }

    @Test
    fun `a meeting this phone's publisher conducts says so, and only a clear yes does`() {
        fun read(meetings: JSONArray) = JsonCodec.ownAssignments(assignmentsWith(meetings).toString()).fieldServiceMeetings
        val items = fixture.getJSONObject("assignmentsYouConduct").getJSONArray("fieldServiceMeetings")

        // The last one was changed for this date, so somebody else conducts it.
        assertEquals(listOf(true, true, true, false), read(items).map(OwnFieldServiceMeeting::youConduct))
        // What a "Can't make it?" notice names (plugin 0.1.312): not on a cancelled date.
        assertEquals(
            listOf("fsm:fsm-arr-sat-1:2027-01-16", "fsm:fsm-one-1:2027-01-19", null, null),
            read(items).map(OwnFieldServiceMeeting::noticeTarget),
        )

        // Before plugin 0.1.310 it is missing; anything but true is no.
        val first = items.getJSONObject(0).toString()
        val odd = JSONArray()
            .put(JSONObject(first).put("key", "missing").apply { remove("youConduct") })
            .put(JSONObject(first).put("key", "null").put("youConduct", JSONObject.NULL))
            .put(JSONObject(first).put("key", "text").put("youConduct", "true"))
            .put(JSONObject(first).put("key", "number").put("youConduct", 1))
        assertEquals(
            mapOf("missing" to false, "null" to false, "text" to false, "number" to false),
            read(odd).associate { it.key to it.youConduct },
        )
    }

    @Test
    fun `a malformed meeting in the assignments is left out on its own, never the assignments`() {
        val meetings = JSONArray(fixture.getJSONObject("assignments").getJSONArray("fieldServiceMeetings").toString())
        meetings.getJSONObject(0).put("startTime", "half past eight")
        meetings.put("nonsense")
        meetings.put(JSONObject().put("key", "x"))

        val assignments = JsonCodec.ownAssignments(assignmentsWith(meetings).toString())

        assertEquals(listOf("fsm-arr-sat-1|2027-01-23"), assignments.fieldServiceMeetings.map { it.key })
        // Not a list at all: none.
        val wrongType = assignmentsBase().put("fieldServiceMeetings", JSONObject())
        assertEquals(emptyList<OwnFieldServiceMeeting>(), JsonCodec.ownAssignments(wrongType.toString()).fieldServiceMeetings)
    }

    @Test
    fun `no scope was added, so older apps keep their pairing`() {
        assertTrue(JsonCodec.KNOWN_SERVER_SCOPES.none { "meeting" in it || "shepherd" in it })
        assertEquals("field-service:read", harness.route("bundle").getString("scope"))
        listOf("saveArrangement", "retireArrangement", "saveDate", "removeDate").forEach { name ->
            assertEquals("field-service:write", harness.route(name).getString("scope"))
        }
        // The schedule PDF is read with the scope that reads the meetings.
        assertEquals("field-service:read", harness.route("schedulePdf").getString("scope"))
        assertEquals("GET", harness.route("schedulePdf").getString("method"))
        // Every key the app can send is one the routes list; those plugin 0.1.219 and 0.1.334 added are among them.
        val arrangementKeys = strings(harness.route("saveArrangement").getJSONArray("bodyKeys"))
        val dateKeys = strings(harness.route("saveDate").getJSONArray("bodyKeys"))
        assertTrue(arrangementKeys.containsAll(NEW_KEYS))
        assertTrue("type" in dateKeys)
        assertFalse("repeat" in dateKeys || "monthWeek" in dateKeys)
        assertTrue(arrangementKeys.containsAll(listOf("groupTurns", "groupTurnsStartDate")))
        assertTrue(dateKeys.containsAll(listOf("turnMovesOn", "turnGroupId")))
        val everyArrangementKey = JsonCodec.fieldServiceArrangementBody(
            FieldServiceArrangementSave(
                id = "fsm-arr-sat-1",
                rowVersion = 1,
                groupId = 1,
                weekday = 6,
                startTime = "14:00",
                locationLabel = "Hall",
                zoomUrl = Clearable("https://zoom.example/j/1"),
                locationNotes = Clearable("Back door"),
                conductorRotation = listOf("participant-elder-1", "participant-servant-2"),
                rotationStartDate = "2027-02-06",
                type = FieldServiceMeetingType.AFTERNOON_WITNESSING,
                repeat = FieldServiceRepeat.MONTHLY,
                monthWeek = Clearable("1"),
            ),
        ).keys + "conductorParticipantId" + JsonCodec.fieldServiceArrangementBody(
            FieldServiceArrangementSave(id = "fsm-arr-turns-1", rowVersion = 4, groupTurns = listOf(2, 3), groupTurnsStartDate = "2027-01-16"),
        ).keys
        assertEquals(arrangementKeys.toSet(), everyArrangementKey)
        val everyDateKey = JsonCodec.fieldServiceDateBody(
            FieldServiceDateSave(
                overrideId = "fsm-one-1",
                rowVersion = 1,
                status = FieldServiceMeetingStatus.SCHEDULED,
                groupId = 1,
                startTime = "14:00",
                locationLabel = "Hall",
                conductorParticipantId = Clearable("participant-elder-1"),
                zoomUrl = Clearable("https://zoom.example/j/1"),
                locationNotes = Clearable("Back door"),
                type = FieldServiceMeetingType.AFTERNOON_WITNESSING,
            ),
        ).keys + JsonCodec.fieldServiceDateBody(
            FieldServiceDateSave(arrangementId = "fsm-arr-turns-1", date = "2027-01-30", status = FieldServiceMeetingStatus.CANCELLED, turnMovesOn = true, turnGroupId = 4),
        ).keys
        assertEquals(dateKeys.toSet(), everyDateKey)
        assertEquals(strings(harness.route("removeDate").getJSONArray("bodyKeys")).toSet(), JsonCodec.fieldServiceDateRemovalBody(rowVersion = 2, turnGroupId = 2).keys)
        assertTrue("field-service:read" in JsonCodec.KNOWN_SERVER_SCOPES)
        assertTrue("field-service:write" in JsonCodec.KNOWN_SERVER_SCOPES)
    }

    // ---- Whole congregation and conductor rotations (plugin 0.1.207) ------------------

    @Test
    fun `the limits match the fixture's`() {
        val limits = fixture.getJSONObject("limits")
        assertEquals(limits.getInt("wholeCongregationGroupId"), WHOLE_CONGREGATION_GROUP_ID)
        assertEquals(limits.getString("wholeCongregationName"), WHOLE_CONGREGATION_NAME)
        assertEquals(limits.getInt("minRotationConductors"), MIN_ROTATION_CONDUCTORS)
        assertEquals(limits.getInt("maxRotationConductors"), MAX_ROTATION_CONDUCTORS)
        assertEquals(limits.getInt("minGroupTurns"), MIN_GROUP_TURNS)
        assertEquals(limits.getInt("maxGroupTurns"), MAX_GROUP_TURNS)
        assertEquals(400, fixture.getJSONObject("errors").getInt("rotation_invalid"))
        assertEquals(FIELD_SERVICE_ROTATION_INVALID_MESSAGE, fieldServiceMeetingProblem(ApiException(400, "clm_rotation_invalid", "Bad")))
    }

    @Test
    fun `a whole-congregation weekly meeting with brothers taking turns sends the fixture's body`() = runBlocking {
        val example = fixture.getJSONObject("wholeCongregation").getJSONObject("saveArrangementCreate")
        val requests = mutableListOf<MobileHttpRequest>()
        val client = harness.client(requests) { MobileHttpResponse(200, example.getJSONObject("response").toString()) }
        val bundle = JsonCodec.fieldServiceMeetingsBundle(harness.copy(bundleJson).put("canManageAllGroups", true).toString())
        // "Whole congregation" comes first for an account that manages every group; WordPress lists real groups only.
        assertEquals(listOf(WHOLE_CONGREGATION_GROUP, FieldServiceMeetingGroup(1, "Group 1")), bundle.meetingGroupChoices())
        val draft = newFieldServiceMeetingDraft(bundle.meetingGroupChoices()).copy(
            groupId = WHOLE_CONGREGATION_GROUP_ID,
            weekday = 7,
            startTime = "9:30",
            locationLabel = "Kingdom Hall",
            // Picked while the one-brother list was showing: not sent with a rotation.
            conductorParticipantId = "participant-elder-1",
            takesTurns = true,
            conductorRotation = listOf("participant-elder-1", "participant-servant-2", "participant-elder-3"),
        )

        client.saveFieldServiceArrangement(requireNotNull(draft.arrangementSave(null).getOrThrow()))

        harness.assertWrite(requests.single(), "saveArrangement", example.getJSONObject("request"))
    }

    @Test
    fun `whole-congregation meetings and rotations are read from the bundle`() {
        val example = fixture.getJSONObject("wholeCongregation").getJSONObject("saveArrangementCreate").getJSONObject("response")
        val rotation = fixture.getJSONObject("rotation")
        val json = harness.copy(bundleJson)
            .put("arrangements", JSONArray().put(JSONObject(example.toString()).put("id", "fsm-arr-sun-0")))
            .put("meetings", JSONArray(rotation.getJSONArray("meetings").toString()))
            .put("canManageAllGroups", true)

        val bundle = JsonCodec.fieldServiceMeetingsBundle(json.toString())

        val arrangement = bundle.arrangements.single()
        assertEquals(WHOLE_CONGREGATION_GROUP_ID, arrangement.groupId)
        assertEquals(WHOLE_CONGREGATION_NAME, arrangement.groupName)
        assertNull(arrangement.conductorParticipantId)
        assertEquals(
            listOf(
                FieldServiceRotationConductor("participant-elder-1", "Alan Elder"),
                FieldServiceRotationConductor("participant-servant-2", "Ben Servant"),
                FieldServiceRotationConductor("participant-elder-3", "Carl Elder"),
            ),
            arrangement.conductorRotation,
        )
        assertEquals("2027-01-17", arrangement.rotationStartDate)
        assertTrue(arrangement.takesTurns)
        assertEquals(listOf(true, true, true), bundle.meetings.map { it.conductorFromRotation })
        assertEquals(listOf(false, true, false), bundle.meetings.map { it.conductorAway })
        assertEquals("Ben Servant", bundle.meetings[1].conductorName)
        // The groups list still holds real groups only.
        assertEquals(listOf(1), bundle.groups.map { it.id })
        // A brother whose name can't be read is kept, nameless.
        val nameless = harness.copy(json)
        nameless.getJSONArray("arrangements").getJSONObject(0).getJSONArray("conductorRotation").getJSONObject(1).put("name", JSONObject.NULL)
        assertNull(JsonCodec.fieldServiceMeetingsBundle(nameless.toString()).arrangements.single().conductorRotation[1].name)
    }

    @Test
    fun `a bundle from before rotations reads as one conductor and nobody away`() {
        val json = harness.copy(bundleJson)
        json.getJSONArray("arrangements").getJSONObject(0).apply {
            remove("conductorRotation")
            remove("rotationStartDate")
        }
        val meetings = json.getJSONArray("meetings")
        for (index in 0 until meetings.length()) {
            meetings.getJSONObject(index).remove("conductorFromRotation")
            meetings.getJSONObject(index).remove("conductorAway")
        }

        val bundle = JsonCodec.fieldServiceMeetingsBundle(json.toString())

        assertEquals(emptyList<FieldServiceRotationConductor>(), bundle.arrangements.single().conductorRotation)
        assertNull(bundle.arrangements.single().rotationStartDate)
        assertFalse(bundle.arrangements.single().takesTurns)
        assertTrue(bundle.meetings.none { it.conductorFromRotation || it.conductorAway })
        // The same as the fixture says with the keys present.
        assertEquals(JsonCodec.fieldServiceMeetingsBundle(bundleJson.toString()), bundle)
    }

    @Test
    fun `brothers taking turns replace one conductor, and the fixture's body is sent`() = runBlocking {
        val example = fixture.getJSONObject("rotation").getJSONObject("saveArrangementRotation")
        val requests = mutableListOf<MobileHttpRequest>()
        val client = harness.client(requests) { MobileHttpResponse(200, "{}") }
        val arrangement = JsonCodec.fieldServiceMeetingsBundle(bundleJson.toString()).arrangements.single()
        val draft = arrangement.draft().copy(
            takesTurns = true,
            conductorRotation = listOf("participant-elder-1", "participant-servant-2"),
            rotationStartDate = "2027-01-16",
        )

        client.saveFieldServiceArrangement(requireNotNull(draft.arrangementSave(arrangement).getOrThrow()))

        harness.assertWrite(requests.single(), "saveArrangement", example.getJSONObject("request"))
        assertTrue(example.isNull("responseConductorParticipantId"))
    }

    @Test
    fun `going back to one brother sends him, which clears the rotation`() {
        val arrangement = JsonCodec.fieldServiceMeetingsBundle(bundleJson.toString()).arrangements.single().copy(
            conductorParticipantId = null,
            conductorName = null,
            conductorRotation = listOf(
                FieldServiceRotationConductor("participant-elder-1", "Alan Elder"),
                FieldServiceRotationConductor("participant-servant-2", "Ben Servant"),
            ),
            rotationStartDate = "2027-01-16",
        )
        val opened = arrangement.draft()
        assertTrue(opened.takesTurns)

        val one = requireNotNull(opened.copy(takesTurns = false, conductorParticipantId = "participant-elder-1").arrangementSave(arrangement).getOrThrow())
        assertEquals(
            mapOf("id" to "fsm-arr-sat-1", "rowVersion" to 3, "conductorParticipantId" to "participant-elder-1"),
            JsonCodec.fieldServiceArrangementBody(one),
        )
        // Nobody: still sent, as null, so the rotation goes.
        val none = requireNotNull(opened.copy(takesTurns = false).arrangementSave(arrangement).getOrThrow())
        assertEquals(mapOf("id" to "fsm-arr-sat-1", "rowVersion" to 3, "conductorParticipantId" to null), JsonCodec.fieldServiceArrangementBody(none))
        // Unchanged: nothing to send.
        assertNull(opened.arrangementSave(arrangement).getOrThrow())
    }

    @Test
    fun `a rotation body WordPress would refuse is never sent`() {
        val base = FieldServiceArrangementSave(id = "fsm-arr-sat-1", rowVersion = 3)
        listOf(
            base.copy(conductorRotation = listOf("participant-elder-1")),
            base.copy(conductorRotation = listOf("participant-elder-1", "participant-elder-1")),
            base.copy(conductorRotation = List(MAX_ROTATION_CONDUCTORS + 1) { "participant-$it" }),
            base.copy(conductorRotation = listOf("participant-elder-1", "participant-servant-2"), conductorParticipantId = Clearable("participant-elder-1")),
            base.copy(conductorRotation = listOf("participant-elder-1", "participant-servant-2"), conductorParticipantId = Clearable(null)),
            base.copy(rotationStartDate = "2027-01-16"),
            base.copy(conductorRotation = emptyList(), rotationStartDate = "2027-01-16"),
            base.copy(conductorRotation = listOf("participant-elder-1", "participant-servant-2"), rotationStartDate = "2027-02-30"),
            base.copy(conductorRotation = listOf("participant-elder-1", "../etc")),
        ).forEach { save ->
            assertThrows(save.toString(), IllegalArgumentException::class.java) { JsonCodec.fieldServiceArrangementBody(save) }
        }
        // An empty list clears the rotation.
        assertEquals(
            mapOf("id" to "fsm-arr-sat-1", "rowVersion" to 3, "conductorRotation" to emptyList<String>()),
            JsonCodec.fieldServiceArrangementBody(base.copy(conductorRotation = emptyList())),
        )
        // The whole congregation is a group a save may name; no other group below 1 is.
        assertEquals(0, JsonCodec.fieldServiceArrangementBody(base.copy(groupId = 0))["groupId"])
        assertThrows(IllegalArgumentException::class.java) { JsonCodec.fieldServiceArrangementBody(base.copy(groupId = -1)) }
        assertEquals(
            0,
            JsonCodec.fieldServiceDateBody(FieldServiceDateSave(date = "2027-01-21", groupId = 0, startTime = "18:00", locationLabel = "Hall"))["groupId"],
        )
    }

    @Test
    fun `a rotation date whose brother is away shows no conductor on the publisher's Overview`() {
        val away = fixture.getJSONObject("rotation").getJSONObject("assignmentsAwayDate")

        val assignments = JsonCodec.ownAssignments(assignmentsWith(JSONArray().put(away)).toString())

        assertNull(assignments.fieldServiceMeetings.single().conductorName)
        // A whole-congregation meeting comes with the publisher's own group's.
        val whole = JSONObject(away.toString()).put("key", "w|2027-01-24").put("groupName", WHOLE_CONGREGATION_NAME)
        assertEquals(
            listOf("Group 1", WHOLE_CONGREGATION_NAME),
            JsonCodec.ownAssignments(assignmentsWith(JSONArray().put(away).put(whole)).toString()).fieldServiceMeetings.map { it.groupName },
        )
    }

    /** The request keys plugin 0.1.219 added to a repeating meeting's save. */
    private val NEW_KEYS = listOf("type", "repeat", "monthWeek")

    private fun assignmentsBase(): JSONObject = JSONObject()
        .put("from", "2027-01-11")
        .put("to", "2027-04-11")
        .put("assignments", JSONArray())

    private fun assignmentsWith(meetings: JSONArray): JSONObject = assignmentsBase().put("fieldServiceMeetings", meetings)
}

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
import za.org.congregationassistant.ui.AppTab
import za.org.congregationassistant.ui.NavSlot
import za.org.congregationassistant.ui.SPECIAL_EVENT_CONFLICT_CODES
import za.org.congregationassistant.ui.SpecialEventFilter
import za.org.congregationassistant.ui.availableTabs
import za.org.congregationassistant.ui.filterSpecialEvents
import za.org.congregationassistant.ui.specialEventProblem
import za.org.congregationassistant.ui.specialEventWriteRefusal
import za.org.congregationassistant.ui.navSlotFor
import za.org.congregationassistant.ui.screens.overviewSpecialEvents
import za.org.congregationassistant.ui.screens.specialEventCancelsText
import za.org.congregationassistant.ui.screens.specialEventWeekendProblem
import za.org.congregationassistant.ui.screens.scheduleEntries
import za.org.congregationassistant.ui.screens.scheduleSectionsForWeek
import za.org.congregationassistant.ui.screens.scheduleWeekBounds
import za.org.congregationassistant.ui.screens.ScheduleEntry

/**
 * Special events & weeks against contracts/fixtures/mobile-special-events-v1.json:
 * Overview, Schedule, Coordinator More gating, and CRUD payloads.
 */
class SpecialEventsContractTest {
    private val harness = MeetingsContractHarness("contracts/fixtures/mobile-special-events-v1.json")
    private val fixture = harness.fixture

    @Test
    fun `types and limits match the contract fixture`() {
        val types = fixture.getJSONObject("types")
        val order = types.getJSONArray("order")
        val labels = types.getJSONObject("labels")
        assertEquals(SpecialEventType.entries.size, order.length())
        for (i in 0 until order.length()) {
            val wire = order.getString(i)
            val parsed = SpecialEventType.fromWire(wire)
            assertEquals(wire, parsed?.wireValue)
            assertEquals(labels.getString(wire), parsed?.defaultLabel)
        }

        val limits = fixture.getJSONObject("limits")
        assertEquals(limits.getInt("maxEvents"), MAX_SPECIAL_EVENTS)
        assertEquals(limits.getLong("pastDays"), SPECIAL_EVENTS_PAST_DAYS)
        assertEquals(limits.getLong("overviewDays"), SPECIAL_EVENTS_OVERVIEW_DAYS)
        assertEquals(limits.getInt("overviewMaxEvents"), MAX_OWN_SPECIAL_EVENTS)
        assertEquals(limits.getInt("scheduleMaxEvents"), MAX_SCHEDULE_SPECIAL_EVENTS)
        assertEquals(limits.getInt("labelMaxChars"), MAX_SPECIAL_EVENT_LABEL_CHARS)
        assertEquals(limits.getInt("notesMaxChars"), MAX_SPECIAL_EVENT_NOTES_CHARS)
        assertEquals(limits.getInt("circuitOverseerMaxChars"), MAX_SPECIAL_EVENT_CIRCUIT_OVERSEER_CHARS)
        assertEquals(limits.getInt("serviceTalkMaxChars"), MAX_SPECIAL_EVENT_SERVICE_TALK_CHARS)
        assertEquals(limits.getInt("closingSongMax"), MAX_SPECIAL_EVENT_CLOSING_SONG)
    }

    @Test
    fun `bundle and filters work across upcoming, past, and all`() {
        val bundle = JsonCodec.specialEventsBundle(fixture.getJSONObject("bundle").toString())
        assertEquals("2027-01-11", bundle.today)
        assertEquals(4, bundle.events.size)

        val upcoming = filterSpecialEvents(bundle.events, bundle.today, SpecialEventFilter.UPCOMING)
        assertEquals(
            listOf("event-circuit-1", "event-branch-2", "event-memorial-3"),
            upcoming.map { it.id },
        )

        val past = filterSpecialEvents(bundle.events, bundle.today, SpecialEventFilter.PAST)
        assertEquals(listOf("event-assembly-4"), past.map { it.id })

        val all = filterSpecialEvents(bundle.events, bundle.today, SpecialEventFilter.ALL)
        assertEquals(4, all.size)
    }

    @Test
    fun `overview and schedule parse specialEvents cleanly and keep schedule flag`() {
        val assignmentsJson = JSONObject()
            .put("from", "2027-01-11")
            .put("to", "2027-04-11")
            .put("assignments", JSONArray())
            .put("specialEvents", fixture.getJSONObject("assignments").getJSONArray("specialEvents"))

        val own = JsonCodec.ownAssignments(assignmentsJson.toString())
        assertEquals(3, own.specialEvents.size)
        val shownOverview = overviewSpecialEvents(own, LocalDate.parse("2027-01-11"))
        assertEquals(
            listOf("event-circuit-1", "event-branch-2", "event-memorial-3"),
            shownOverview.map { it.id },
        )

        val baseSchedule = JSONObject()
            .put("contractVersion", 1)
            .put("from", "2027-01-11")
            .put("to", "2027-01-31")
            .put("today", "2027-01-11")
            .put("weeks", JSONArray())
            .put("serviceAssignments", JSONArray())
            .put("publicTalks", JSONArray())
            .put("specialEvents", fixture.getJSONObject("schedule").getJSONArray("specialEvents"))
            .put("canManageSpecialEvents", false)

        val readOnlySchedule = JsonCodec.schedule(baseSchedule.toString())
        assertFalse(readOnlySchedule.canManageSpecialEvents)
        assertEquals(1, readOnlySchedule.specialEvents.size)

        val coordinatorSchedule = JsonCodec.schedule(
            JSONObject(baseSchedule.toString()).put("canManageSpecialEvents", true).toString(),
        )
        assertTrue(coordinatorSchedule.canManageSpecialEvents)

        val weekSections = scheduleSectionsForWeek(coordinatorSchedule, LocalDate.parse("2027-01-11"))
        // The banner shows, and the week still says it has no schedule items.
        assertTrue(weekSections.isEmpty)
        assertEquals(1, weekSections.specialEvents.size)
        val entries = scheduleEntries(weekSections, coordinatorSchedule.terminology)
        assertTrue(entries.first() is ScheduleEntry.SpecialEventBanner)

        val otherWeek = scheduleSectionsForWeek(coordinatorSchedule, LocalDate.parse("2027-01-25"))
        assertTrue(otherWeek.isEmpty)
        assertTrue(scheduleWeekBounds(coordinatorSchedule) != null)
    }

    @Test
    fun `only coordinator with canManageSpecialEvents gets More Special events tab`() {
        val scopes = listOf("schedule:read", "assignments:self")
        val withoutFlag = availableTabs(scopes = scopes, administrator = true, canManageSpecialEvents = false)
        assertFalse(AppTab.SPECIAL_EVENTS in withoutFlag)

        val withFlag = availableTabs(scopes = scopes, administrator = true, canManageSpecialEvents = true)
        assertTrue(AppTab.SPECIAL_EVENTS in withFlag)
        assertEquals(NavSlot.MORE, navSlotFor(AppTab.SPECIAL_EVENTS))
    }

    @Test
    fun `request body validates editable title and dates against contract`() {
        val createJson = fixture.getJSONObject("create").getJSONObject("request")
        val body = JsonCodec.specialEventBody(
            SpecialEventSave(
                type = SpecialEventType.BRANCH_VISIT,
                label = createJson.getString("label"),
                startDate = createJson.getString("startDate"),
                endDate = createJson.getString("endDate"),
                notes = createJson.getString("notes"),
            ),
        )
        assertEquals("branch-visit", body["type"])
        assertEquals(createJson.getString("label"), body["label"])
        assertEquals("2027-02-07", body["startDate"])
        assertEquals("2027-02-07", body["endDate"])
        assertNull(body["circuitOverseerName"])

        assertThrows(IllegalArgumentException::class.java) {
            JsonCodec.specialEventBody(
                SpecialEventSave(
                    type = SpecialEventType.MEMORIAL,
                    label = "   ",
                    startDate = "2027-03-22",
                    endDate = "2027-03-22",
                ),
            )
        }
        assertThrows(IllegalArgumentException::class.java) {
            JsonCodec.specialEventBody(
                SpecialEventSave(
                    type = SpecialEventType.CIRCUIT_VISIT,
                    label = "CO Visit",
                    startDate = "2027-01-12",
                    endDate = "2027-01-17",
                    circuitOverseerName = "x".repeat(MAX_SPECIAL_EVENT_CIRCUIT_OVERSEER_CHARS + 1),
                ),
            )
        }

        // Verify create & delete routes via client harness
        val requests = mutableListOf<MobileHttpRequest>()
        val createdResponse = JSONObject(fixture.getJSONObject("bundle").getJSONArray("events").getJSONObject(1).toString())
        val client = harness.client(requests) { req ->
            if (req.url.endsWith("/delete")) {
                MobileHttpResponse(200, """{"success":true}""")
            } else {
                MobileHttpResponse(201, createdResponse.toString())
            }
        }
        runBlocking {
            client.createSpecialEvent(
                SpecialEventSave(
                    type = SpecialEventType.BRANCH_VISIT,
                    label = createJson.getString("label"),
                    startDate = createJson.getString("startDate"),
                    endDate = createJson.getString("endDate"),
                    notes = createJson.getString("notes"),
                    cancelsMidweek = false,
                    cancelsWeekend = true,
                ),
            )
            client.deleteSpecialEvent("event-branch-2")
        }
        harness.assertWrite(requests[0], "create", createJson)
        assertEquals("POST", requests[1].method)
        assertEquals(harness.url("remove", "event-branch-2"), requests[1].url)
    }

    @Test
    fun `a circuit visit has its weekend's titles and song, sent only to a plugin that takes them`() {
        val json = fixture.getJSONObject("bundle")
        val bundle = JsonCodec.specialEventsBundle(json.toString())
        assertTrue(bundle.weekendProgramme)
        val visit = bundle.events.single { it.id == "event-circuit-1" }
        assertEquals("Is There Life After Death?", visit.publicTalkTitle)
        assertEquals(54, visit.weekendClosingSongNumber)
        assertFalse(JsonCodec.specialEventsBundle(harness.copy(json).apply { remove("weekendProgramme") }.toString()).weekendProgramme)

        val keys = setOf("publicTalkTitle", "concludingTalkTitle", "weekendClosingSongNumber")
        val save = SpecialEventSave(
            type = SpecialEventType.CIRCUIT_VISIT,
            label = "Circuit overseer visit",
            startDate = "2027-01-12",
            endDate = "2027-01-17",
        )
        assertFalse(JsonCodec.specialEventBody(save).keys.any(keys::contains))
        val typed = save.copy(weekend = SpecialEventWeekend(" Why Pray? ", null, 54))
        val body = JsonCodec.specialEventBody(typed)
        assertEquals(listOf("Why Pray?", null, 54), keys.map(body::get))
        assertTrue(body.keys.containsAll(keys))
        // Another type of event has no such weekend.
        assertFalse(JsonCodec.specialEventBody(typed.copy(type = SpecialEventType.BRANCH_VISIT)).keys.any(keys::contains))
        assertThrows(IllegalArgumentException::class.java) {
            JsonCodec.specialEventBody(save.copy(weekend = SpecialEventWeekend(null, null, MAX_SPECIAL_EVENT_CLOSING_SONG + 1)))
        }

        val nothing = SpecialEventWeekend(null, null, null)
        assertNull(specialEventWeekendProblem(nothing, " "))
        assertNull(specialEventWeekendProblem(nothing.copy(closingSongNumber = 54), "54"))
        assertEquals("Weekend closing song number must be between 1 and 999.", specialEventWeekendProblem(nothing, "x"))
        val long = "x".repeat(MAX_SPECIAL_EVENT_SERVICE_TALK_CHARS + 1)
        assertEquals("Public talk title must be 500 characters or less.", specialEventWeekendProblem(nothing.copy(publicTalkTitle = long), ""))
        assertEquals("Concluding talk title must be 500 characters or less.", specialEventWeekendProblem(nothing.copy(concludingTalkTitle = long), ""))
    }

    @Test
    fun `an event says which meetings it cancels, and an older plugin is not sent a choice`() {
        val json = fixture.getJSONObject("bundle")
        val bundle = JsonCodec.specialEventsBundle(json.toString())
        assertEquals(setOf(SpecialEventType.ASSEMBLY, SpecialEventType.CONVENTION), bundle.cancellingTypes)
        val assembly = bundle.events.single { it.id == "event-assembly-4" }
        assertEquals(listOf(false, true), listOf(assembly.cancelsMidweek, assembly.cancelsWeekend))
        assertEquals("Cancels the weekend meeting", specialEventCancelsText(assembly))
        assertEquals("Cancels both meetings", specialEventCancelsText(assembly.copy(cancelsMidweek = true)))
        assertNull(specialEventCancelsText(assembly.copy(cancelsMidweek = null, cancelsWeekend = null)))

        val older = JSONObject(json.toString()).apply { remove("cancellingTypes") }
        assertNull(JsonCodec.specialEventsBundle(older.toString()).cancellingTypes)

        val save = SpecialEventSave(
            type = SpecialEventType.ASSEMBLY,
            label = "Circuit assembly",
            startDate = "2027-02-07",
            endDate = "2027-02-07",
        )
        assertFalse(JsonCodec.specialEventBody(save).keys.any { it.startsWith("cancels") })
        val chosen = save.copy(cancelsMidweek = false, cancelsWeekend = true)
        assertEquals(false, JsonCodec.specialEventBody(chosen)["cancelsMidweek"])
        assertEquals(true, JsonCodec.specialEventBody(chosen)["cancelsWeekend"])
        // A visit moves the midweek meeting and never cancels one.
        val visit = JsonCodec.specialEventBody(chosen.copy(type = SpecialEventType.CIRCUIT_VISIT))
        assertFalse(visit.keys.any { it.startsWith("cancels") })
    }

    @Test
    fun `the answer to a save can say that a public talk has to be moved`() {
        val event = fixture.getJSONObject("bundle").getJSONArray("events").getJSONObject(0)
        assertNull(JsonCodec.specialEvent(event.toString()).talkNotice)
        val notice = fixture.getJSONObject("talkNotice").getString("text")
        assertEquals(notice, JsonCodec.specialEvent(event.put("talkNotice", notice).toString()).talkNotice)
        // The event is saved, whatever is wrong with the sentence.
        assertNull(JsonCodec.specialEvent(event.put("talkNotice", 7).toString()).talkNotice)
    }

    @Test
    fun `a talk on a cancelled weekend is only in the schedule of a phone that manages talks`() {
        val raw = MeetingsContractHarness("contracts/fixtures/mobile-schedule-v2.json").fixture
        fun talks(manages: Boolean, change: JSONObject.() -> Unit): List<Boolean> {
            val json = JSONObject(raw.toString()).put("canManagePublicTalks", manages)
            json.getJSONArray("weeks").getJSONObject(0).change()
            return JsonCodec.schedule(json.toString()).publicTalks.map { it.weekendCancelled }
        }
        assertEquals(listOf(false), talks(manages = false) {})
        assertEquals(listOf(true), talks(manages = true) { put("weekendCancelled", true) })
        assertEquals(emptyList<Boolean>(), talks(manages = false) { put("weekendCancelled", true) })
        // An older plugin says only that the whole week is cancelled.
        assertEquals(listOf(true), talks(manages = true) { remove("weekendCancelled"); remove("midweekCancelled"); put("cancelled", true) })
        assertEquals(listOf(false), talks(manages = false) { put("midweekCancelled", true) })
    }

    @Test
    fun `week bounds stay on the loaded dates however long an event is`() {
        // A year-long event around a schedule loaded for December to March.
        val schedule = JsonCodec.schedule(
            JSONObject()
                .put("contractVersion", 1)
                .put("from", "2026-12-06")
                .put("to", "2027-03-24")
                .put("today", "2026-12-08")
                .put("weeks", JSONArray())
                .put("serviceAssignments", JSONArray())
                .put("publicTalks", JSONArray())
                .put(
                    "specialEvents",
                    JSONArray().put(
                        JSONObject()
                            .put("id", "event-campaign-9")
                            .put("type", "other")
                            .put("label", "Special campaign")
                            .put("startDate", "2026-10-01")
                            .put("endDate", "2027-09-30"),
                    ),
                )
                .toString(),
        )
        assertEquals(1, schedule.specialEvents.size)
        val bounds = requireNotNull(scheduleWeekBounds(schedule))
        assertEquals(LocalDate.parse("2026-11-30"), bounds.first)
        assertEquals(LocalDate.parse("2027-03-22"), bounds.last)

        // A loaded week with only the event's banner still says it has no schedule items.
        val week = scheduleSectionsForWeek(schedule, LocalDate.parse("2027-01-04"))
        assertTrue(week.isEmpty)
        assertEquals(listOf("event-campaign-9"), week.specialEvents.map { it.id })
    }

    @Test
    fun `one unreadable event leaves the rest of the Coordinator list`() {
        val bundle = harness.copy(fixture.getJSONObject("bundle"))
        val events = bundle.getJSONArray("events")
        val template = events.getJSONObject(1)
        // A type from a newer plugin, and notes longer than any WordPress stores, are left out.
        events.put(JSONObject(template.toString()).put("id", "event-future-5").put("type", "pioneer-school"))
        events.put(
            JSONObject(template.toString())
                .put("id", "event-overlong-6")
                .put("notes", "n".repeat(MAX_SPECIAL_EVENT_NOTES_CHARS + 1)),
        )
        // Notes imported from the older app (up to 2,000 characters) are read.
        events.put(
            JSONObject(template.toString())
                .put("id", "event-imported-7")
                .put("notes", "i".repeat(MAX_SPECIAL_EVENT_NOTES_CHARS)),
        )
        events.put("not an event")

        val parsed = JsonCodec.specialEventsBundle(bundle.toString())
        assertEquals(
            listOf("event-circuit-1", "event-branch-2", "event-memorial-3", "event-assembly-4", "event-imported-7"),
            parsed.events.map { it.id },
        )
        assertEquals(2_000, parsed.events.last().notes?.length)
        // Such notes can be saved again unchanged.
        val body = JsonCodec.specialEventBody(
            SpecialEventSave(
                id = "event-imported-7",
                type = SpecialEventType.OTHER,
                label = "Imported",
                startDate = "2027-02-01",
                endDate = "2027-02-01",
                notes = parsed.events.last().notes,
            ),
        )
        assertEquals(2_000, (body["notes"] as String).length)
    }

    @Test
    fun `WordPress's date conflicts are shown in its own words`() {
        val errors = fixture.getJSONObject("errors")
        val conflicts = errors.keys().asSequence().filter { errors.getInt(it) == 409 }.toList()
        assertTrue(conflicts.isNotEmpty())
        // Only the codes the server sends (the fixture's 409s), no invented ones.
        assertEquals(conflicts.toSet(), SPECIAL_EVENT_CONFLICT_CODES)
        // The codes Events.php sends, whatever the fixture lists.
        (conflicts + listOf("circuit_visit_week_span", "circuit_visit_week_conflict", "calendar_assignments_locked"))
            .forEach { code ->
                val refused = ApiException(409, code, "WordPress says why: $code.")
                assertEquals(code, "WordPress says why: $code.", specialEventProblem(refused))
                val write = specialEventWriteRefusal(refused)
                assertEquals(code, "WordPress says why: $code.", write.message)
                assertFalse(write.accessLost)
                assertFalse(write.reload)
            }
    }

    @Test
    fun `a circuit visit may be saved without the Circuit Overseer's name`() {
        val blank = SpecialEventSave(
            type = SpecialEventType.CIRCUIT_VISIT,
            label = "CO Visit",
            startDate = "2027-01-12",
            endDate = "2027-01-17",
            circuitOverseerName = "  ",
        )
        // Added: the name is left out, so WordPress uses the one in its settings.
        val added = JsonCodec.specialEventBody(blank)
        assertFalse(added.containsKey("circuitOverseerName"))
        assertEquals("circuit-visit", added["type"])
        // Changed (an older visit with no name, say): the title can still be fixed.
        val changed = JsonCodec.specialEventBody(blank.copy(id = "event-circuit-1"))
        assertTrue(changed.containsKey("circuitOverseerName"))
        assertNull(changed["circuitOverseerName"])
        // A name given is sent as it is.
        assertEquals("Samuel Ndlovu", JsonCodec.specialEventBody(blank.copy(circuitOverseerName = " Samuel Ndlovu "))["circuitOverseerName"])
    }
}

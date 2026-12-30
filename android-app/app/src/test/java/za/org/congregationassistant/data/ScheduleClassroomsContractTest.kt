package za.org.congregationassistant.data

import java.net.URI
import java.time.LocalDate
import kotlinx.coroutines.runBlocking
import org.json.JSONObject
import org.junit.Assert.assertEquals
import org.junit.Assert.assertFalse
import org.junit.Assert.assertTrue
import org.junit.Test
import za.org.congregationassistant.ui.meetingSwapTarget
import za.org.congregationassistant.ui.screens.MeetingSlotPrimaryAction
import za.org.congregationassistant.ui.screens.meetingSlotActionLabel
import za.org.congregationassistant.ui.screens.meetingSlotLabel
import za.org.congregationassistant.ui.screens.meetingSlotPrimaryAction
import za.org.congregationassistant.ui.screens.overviewPartDetails
import za.org.congregationassistant.ui.screens.swapTitle
import za.org.congregationassistant.ui.swapSavedNotice

/**
 * The midweek meeting's auxiliary classrooms against
 * contracts/fixtures/mobile-schedule-classrooms-v1.json.
 */
class ScheduleClassroomsContractTest {
    private val harness = MeetingsContractHarness("contracts/fixtures/mobile-schedule-classrooms-v1.json")
    private val scheduleJson = harness.fixture.getJSONObject("schedule")
    private val parts = JsonCodec.schedule(scheduleJson.toString()).weeks.single().parts.associateBy { it.id }

    @Test
    fun `every schedule request says that this app knows auxiliary classrooms`() = runBlocking {
        val requests = mutableListOf<MobileHttpRequest>()
        val client = harness.client(requests) { MobileHttpResponse(200, scheduleJson.toString()) }

        client.schedule("2030-01-01", "2030-01-31")
        client.scheduleWithRaw("2030-01-01", "2030-01-31")
        client.scheduleRaw("2030-01-01", "2030-01-31")

        val asked = harness.route("schedule").getJSONObject("classroomsQuery")
        val slips = harness.route("schedule").getJSONObject("slipsQuery")
        val meetings = harness.route("schedule").getJSONObject("meetingsQuery")
        val drafts = harness.route("schedule").getJSONObject("draftsQuery")
        assertEquals(3, requests.size)
        requests.forEach { request ->
            assertEquals(
                mapOf(
                    "from" to "2030-01-01",
                    "to" to "2030-01-31",
                    asked.getString("key") to asked.getString("value"),
                    slips.getString("key") to slips.getString("value"),
                    meetings.getString("key") to meetings.getString("value"),
                    drafts.getString("key") to drafts.getString("value"),
                ),
                query(request),
            )
            assertEquals(queryKeys("schedule"), query(request).keys)
        }
    }

    @Test
    fun `every slip keeps the fingerprint WordPress sends with it`() {
        val sent = scheduleJson.getJSONArray("weeks").getJSONObject(0).getJSONArray("studentSlips")
        val prints = List(sent.length()) { sent.getJSONObject(it).getString("fingerprint") }
        assertEquals(3, prints.size)
        assertEquals(prints, JsonCodec.schedule(scheduleJson.toString()).weeks.single().studentSlips.map { it.fingerprint })
    }

    @Test
    fun `two slots for the same role are told apart by their room everywhere`() {
        val reading = parts.getValue("part-bible-reading")
        val (main, auxiliary) = reading.assignmentSlots

        assertEquals("Student (Main hall)", meetingSlotLabel(reading, main))
        assertEquals("Student (Auxiliary classroom 1)", meetingSlotLabel(reading, auxiliary))
        assertEquals("Change student (main hall) assignment", actionLabel(reading, main))
        assertEquals("Assign student (auxiliary classroom 1)", actionLabel(reading, auxiliary))
        // The dialog that picks the person, and its review, name the part as the Overview does.
        val target = meetingSwapTarget(reading, auxiliary)
        assertEquals("Choose: Bible Reading (Auxiliary classroom 1)", swapTitle(target))
        assertEquals("Replace: Bible Reading", swapTitle(meetingSwapTarget(reading, main)))
        assertFalse(target.key == meetingSwapTarget(reading, main).key)
        // The message after a save, which the Undo banner repeats.
        assertEquals("The assignment in Auxiliary classroom 1 was changed.", swapSavedNotice(target, cleared = false))
        assertEquals("The assignment in Auxiliary classroom 1 was cleared.", swapSavedNotice(target, cleared = true))
        assertEquals("The assignment was changed.", swapSavedNotice(meetingSwapTarget(reading, main), cleared = false))
        // A name left in a room no longer in use is shown with it, and can only be cleared.
        val demonstration = parts.getValue("part-demonstration")
        val left = demonstration.assignmentSlots.last()
        assertEquals("Student (Auxiliary classroom 2)", meetingSlotLabel(demonstration, left))
        assertEquals(MeetingSlotPrimaryAction.CLEAR, meetingSlotPrimaryAction(left, canManage = true))
        assertEquals("Clear student (auxiliary classroom 2) assignment", actionLabel(demonstration, left))
        assertFalse(meetingSwapTarget(demonstration, left).allowChange)
        assertEquals("This is no longer part of the schedule. The name can only be cleared.", left.actionReason)
        // A part only in the main hall names no room.
        val living = parts.getValue("part-living")
        assertEquals("Speaker", meetingSlotLabel(living, living.assignmentSlots.single()))
    }

    @Test
    fun `a ministry student talk in an auxiliary classroom is assigned and cleared there`() = runBlocking {
        val requests = mutableListOf<MobileHttpRequest>()
        val client = harness.client(requests) { request ->
            MobileHttpResponse(200, if (request.method == "GET") """{"candidates":[]}""" else "{}")
        }
        val talk = parts.getValue("part-ministry-talk")
        val (main, auxiliary) = talk.assignmentSlots
        assertEquals(listOf("main", "aux_1"), talk.assignmentSlots.map(AssignmentSlot::classroom))
        assertEquals("Riley Example", auxiliary.assignment?.displayName)
        assertEquals("Change speaker (auxiliary classroom 1) assignment", actionLabel(talk, auxiliary))
        assertTrue(meetingSwapTarget(talk, auxiliary).allowClear)

        client.candidates(talk.id, auxiliary.role, auxiliary.classroom)
        assertEquals("/wp-json/clm-mobile/v1/parts/part-ministry-talk/candidates", URI(requests.last().url).path)
        assertEquals(
            mapOf("role" to "speaker", "classroom" to "aux_1", "includeSameWeekConflicts" to "1"),
            query(requests.last()),
        )
        assertEquals(queryKeys("candidates"), query(requests.last()).keys)

        listOf("participant-new", null).forEach { participantId ->
            client.swap(swap(talk, auxiliary, participantId))
            harness.assertWrite(
                requests.last(),
                "swap",
                JSONObject()
                    .put("meetingPartId", "part-ministry-talk")
                    .put("role", "speaker")
                    .put("classroom", "aux_1")
                    .put("participantId", participantId ?: JSONObject.NULL)
                    .put("expectedAssignmentId", "assignment-talk-aux-1")
                    .put("expectedParticipantId", "participant-riley"),
            )
        }

        // The main hall sends no room: a plugin from before classrooms refuses a key it doesn't know.
        client.candidates(talk.id, main.role, main.classroom)
        assertFalse(query(requests.last()).containsKey("classroom"))
        client.swap(swap(talk, main, "participant-new"))
        assertFalse(JSONObject(String(requests.last().body, Charsets.UTF_8)).has("classroom"))
    }

    @Test
    fun `the counselor's row on the chairman part is not called the chairman`() {
        val chairman = parts.getValue("part-chairman")
        val counselor = chairman.assignmentSlots.last()

        val target = meetingSwapTarget(chairman, counselor)
        assertEquals("Auxiliary Classroom Counselor (Auxiliary classroom 1)", target.title)
        assertEquals("Jordan Example", target.currentDisplayName)
        assertEquals("Chairman", meetingSwapTarget(chairman, chairman.assignmentSlots.first()).title)
    }

    @Test
    fun `a counselor's own assignment has his title and his room`() {
        val own = JsonCodec.ownAssignments(harness.fixture.getJSONObject("counselorAssignments").toString())

        val card = own.toOverview().all.single()
        assertEquals("Auxiliary Classroom Counselor", card.title)
        assertEquals("Auxiliary Classroom Counselor", card.roleLabel)
        assertEquals("Thursday meeting · Auxiliary classroom 1", card.contextLabel)
        // The Overview's row and header add only the room: the day says which meeting.
        assertEquals(listOf("Auxiliary classroom 1"), overviewPartDetails(card))
        // The same without WordPress's own overview.
        val local = own.copy(overview = null).toOverview(LocalDate.parse("2030-01-09")).all.single()
        assertEquals("Auxiliary Classroom Counselor", local.title)
        assertEquals("Treasures · Auxiliary classroom 1", local.contextLabel)
    }

    @Test
    fun `a student's own assignment has the study point, and one that can't be read is left out`() {
        val answer = harness.fixture.getJSONObject("studentAssignments")

        val card = JsonCodec.ownAssignments(answer.toString()).toOverview().all.single()
        assertEquals("th study 7", card.studyPoint)
        assertEquals(listOf("Speaker", "Auxiliary classroom 1", "Study point: th study 7"), overviewPartDetails(card))

        val item = answer.getJSONObject("overview").getJSONArray("items").getJSONObject(0)
        listOf(JSONObject.NULL, 7, "", "  ", "x".repeat(121), JSONObject()).forEach { unreadable ->
            item.put("studyPoint", unreadable)
            val read = JsonCodec.ownAssignments(answer.toString()).toOverview().all.single()
            assertEquals(null, read.studyPoint)
            assertEquals(listOf("Speaker", "Auxiliary classroom 1"), overviewPartDetails(read))
        }
    }

    @Test
    fun `an older plugin's schedule is all main hall and names no room`() {
        val older = JsonCodec.schedule(
            MeetingsContractHarness.findRepositoryFile("contracts/fixtures/mobile-schedule-v2.json").toFile().readText(),
        )
        val slots = older.weeks.flatMap { week -> week.parts.flatMap { part -> part.assignmentSlots.map { part to it } } }

        assertTrue(slots.isNotEmpty())
        slots.forEach { (part, slot) ->
            assertEquals("main", slot.classroom)
            assertFalse(meetingSlotLabel(part, slot).contains("("))
        }
    }

    private fun actionLabel(part: MeetingPart, slot: AssignmentSlot): String =
        meetingSlotActionLabel(meetingSlotLabel(part, slot), meetingSlotPrimaryAction(slot, canManage = true))

    /** What saving a row sends: its own state and room. */
    private fun swap(part: MeetingPart, slot: AssignmentSlot, participantId: String?) = SwapRequest(
        meetingPartId = part.id,
        role = slot.role,
        participantId = participantId,
        expectedAssignmentId = slot.assignment?.id,
        expectedParticipantId = slot.assignment?.participantId,
        classroom = slot.classroom,
    )

    private fun query(request: MobileHttpRequest): Map<String, String> =
        URI(request.url).query.split('&').associate { it.substringBefore('=') to it.substringAfter('=') }

    private fun queryKeys(route: String): Set<String> =
        harness.route(route).getJSONArray("queryKeys").let { keys -> List(keys.length()) { keys.getString(it) }.toSet() }
}

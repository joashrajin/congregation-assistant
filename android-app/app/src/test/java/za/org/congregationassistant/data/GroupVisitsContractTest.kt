package za.org.congregationassistant.data

import java.time.LocalDate
import org.json.JSONArray
import org.json.JSONObject
import org.junit.Assert.assertEquals
import org.junit.Assert.assertFalse
import org.junit.Assert.assertNull
import org.junit.Assert.assertTrue
import org.junit.Test
import za.org.congregationassistant.ui.groupVisitsRange
import za.org.congregationassistant.ui.screens.GroupVisitDraft
import za.org.congregationassistant.ui.screens.markGroupVisitDoneSave
import za.org.congregationassistant.ui.screens.save

/**
 * Service Overseer group visits against contracts/fixtures/mobile-group-visits-v1.json.
 */
class GroupVisitsContractTest {
    private val harness = MeetingsContractHarness("contracts/fixtures/mobile-group-visits-v1.json")
    private val fixture = harness.fixture
    private val bundleJson = fixture.getJSONObject("bundle")

    @Test
    fun `group visits bundle is read in full`() {
        val bundle = JsonCodec.groupVisitsBundle(bundleJson.toString())

        assertEquals("2026-11-24", bundle.today)
        assertEquals("2025-11-24", bundle.from)
        assertEquals("2028-05-27", bundle.to)
        assertEquals(listOf(1, 2, 3, 4), bundle.groups.map { it.id })
        assertEquals(listOf("group-visit-1", "group-visit-2"), bundle.visits.map { it.id })
        val first = bundle.visits.first()
        assertEquals(2, first.rowVersion)
        assertEquals(4, first.groupId)
        assertEquals("Group 4", first.groupName)
        assertEquals("2026-12-05", first.startDate)
        assertEquals("2026-12-06", first.endDate)
        assertEquals(ShepherdingStatus.PLANNED, first.status)
        assertEquals("Review pioneering applications", first.notes)
        assertFalse(first.toString().contains("Review pioneering"))
        assertNull(bundle.visits[1].notes)
    }

    @Test
    fun `default range matches fixture limits`() {
        val limits = fixture.getJSONObject("limits")
        assertEquals(limits.getLong("defaultPastDays"), GROUP_VISITS_PAST_DAYS)
        assertEquals(limits.getLong("defaultFutureDays"), GROUP_VISITS_FUTURE_DAYS)
        assertEquals(limits.getLong("maxRangeDays"), GROUP_VISITS_MAX_RANGE_DAYS)
        val (from, to) = groupVisitsRange(LocalDate.parse(bundleJson.getString("today")))
        assertEquals(bundleJson.getString("from"), from.toString())
        assertEquals(bundleJson.getString("to"), to.toString())
    }

    private fun JSONObject.toFlatMap(): Map<String, Any?> =
        keys().asSequence().associateWith { key -> if (isNull(key)) null else get(key) }

    @Test
    fun `create and mark done bodies match fixture`() {
        val created = GroupVisitDraft(
            groupId = 2,
            startDate = "2027-02-13",
            endDate = "2027-02-14",
            status = ShepherdingStatus.PLANNED,
            notes = "",
        ).save(original = null).getOrThrow()!!
        val expectedCreate = fixture.getJSONObject("saveCreate").getJSONObject("request")
        assertEquals(expectedCreate.toFlatMap(), JSONObject(CanonicalJson.encode(JsonCodec.groupVisitBody(created))).toFlatMap())

        val bundle = JsonCodec.groupVisitsBundle(bundleJson.toString())
        val markDone = markGroupVisitDoneSave(bundle.visits.first())
        val expectedUpdate = fixture.getJSONObject("saveUpdate").getJSONObject("request")
        assertEquals(expectedUpdate.toFlatMap(), JSONObject(CanonicalJson.encode(JsonCodec.groupVisitBody(markDone))).toFlatMap())
    }

    @Test
    fun `generate request and preview response match fixture`() {
        val gen = fixture.getJSONObject("generate")
        val req = GroupVisitGenerateRequest(
            startDate = "2026-12-05",
            interval = GroupVisitInterval.MONTHLY,
            count = 4,
            groupIds = listOf(4, 3, 2, 1),
            skipCongregationEvents = true,
            save = false,
        )
        assertEquals(
            JSONObject(gen.getJSONObject("request").toString()).toString(),
            JSONObject(CanonicalJson.encode(JsonCodec.groupVisitGenerateBody(req))).toString(),
        )
        val parsed = JsonCodec.groupVisitGenerateResult(gen.getJSONObject("response").toString())
        assertFalse(parsed.saved)
        assertEquals(1, parsed.visits.size)
        assertEquals("Group 4", parsed.visits.first().groupName)
        assertEquals(1, parsed.skippedEvents.size)
        assertEquals("Circuit Assembly", parsed.skippedEvents.first().label)
        assertEquals(listOf("Group 1"), parsed.alreadyPlanned.map(GeneratedGroupVisit::groupName))
        assertEquals("2027-03-06", parsed.alreadyPlanned.single().startDate)
        assertEquals(
            "Added 1 group visit. 1 group already had a visit on its dates.",
            za.org.congregationassistant.ui.generatedGroupVisitsNotice(parsed),
        )
        // An older answer without the list leaves nothing out.
        val older = JSONObject(gen.getJSONObject("response").toString()).apply { remove("alreadyPlanned") }
        assertEquals(emptyList<GeneratedGroupVisit>(), JsonCodec.groupVisitGenerateResult(older.toString()).alreadyPlanned)
    }

    @Test
    fun `schedule flag and assignments overview groupVisits match fixture`() {
        val baseSchedule = JSONObject()
            .put("contractVersion", 1)
            .put("from", "2026-11-24")
            .put("to", "2027-02-24")
            .put("today", "2026-11-24")
            .put("timezone", "Africa/Johannesburg")
            .put("weeks", JSONArray())
            .put("serviceAssignments", JSONArray())
            .put("publicTalks", JSONArray())
        assertFalse(JsonCodec.schedule(baseSchedule.toString()).canManageGroupVisits)
        assertTrue(
            JsonCodec.schedule(
                JSONObject(baseSchedule.toString())
                    .put("canManageGroupVisits", fixture.getJSONObject("scheduleFlags").getBoolean("canManageGroupVisits"))
                    .toString(),
            ).canManageGroupVisits,
        )

        val baseAssignments = JSONObject()
            .put("from", "2026-11-24")
            .put("to", "2027-02-24")
            .put("assignments", JSONArray())
            .put("supportAssignments", JSONArray())
            .put("serviceAssignments", JSONArray())
            .put("publicTalkAssignments", JSONArray())
        assertTrue(JsonCodec.ownAssignments(baseAssignments.toString()).groupVisits.isEmpty())

        val withGroupVisits = JSONObject(baseAssignments.toString())
            .put("groupVisits", fixture.getJSONObject("assignments").getJSONArray("groupVisits"))
        val parsed = JsonCodec.ownAssignments(withGroupVisits.toString()).groupVisits
        assertEquals(1, parsed.size)
        assertEquals("Group 4", parsed.first().groupName)
        assertTrue(parsed.first().forOwnGroup)
        assertEquals(listOf(GroupVisitReminder.GROUP_OVERSEER), parsed.first().reminders)
    }

    @Test
    fun `group visits pdf file names are accepted by SharedReportFiles allowlist`() {
        assertTrue(isReportFileName(groupVisitsFileName("2026-12-05", "2027-03-14")))
        assertTrue(isReportFileName(groupVisitsFileName("2026-12-05", "2026-12-06")))
        assertFalse(isReportFileName("../clm-group-visits-2026-12.pdf"))
    }
}

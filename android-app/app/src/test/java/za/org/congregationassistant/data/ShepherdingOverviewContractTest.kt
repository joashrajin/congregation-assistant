package za.org.congregationassistant.data

import java.util.Locale
import kotlinx.coroutines.runBlocking
import org.json.JSONObject
import org.junit.After
import org.junit.Assert.assertEquals
import org.junit.Assert.assertFalse
import org.junit.Assert.assertNull
import org.junit.Assert.assertThrows
import org.junit.Assert.assertTrue
import org.junit.Before
import org.junit.Test
import za.org.congregationassistant.ui.LAST_VISITS_UPDATE_MESSAGE
import za.org.congregationassistant.ui.SHEPHERDING_REFUSED_MESSAGE
import za.org.congregationassistant.ui.SKIP_CHANGED_FIRST_MESSAGE
import za.org.congregationassistant.ui.SKIP_CHANGED_FIRST_READING
import za.org.congregationassistant.ui.ShepherdingDialog
import za.org.congregationassistant.ui.ShepherdingUiState
import za.org.congregationassistant.ui.screens.LastVisitsFilters
import za.org.congregationassistant.ui.screens.NO_VISIT_RECORDED
import za.org.congregationassistant.ui.screens.lastVisitGroups
import za.org.congregationassistant.ui.screens.lastVisitText
import za.org.congregationassistant.ui.screens.lastVisitsCount
import za.org.congregationassistant.ui.screens.lastVisitsInGroup
import za.org.congregationassistant.ui.screens.lastVisitsIntro
import za.org.congregationassistant.ui.screens.lastVisitsShown
import za.org.congregationassistant.ui.screens.newShepherdingDraft
import za.org.congregationassistant.ui.screens.plannedVisitText
import za.org.congregationassistant.ui.screens.skipLabel
import za.org.congregationassistant.ui.screens.skipQuestion
import za.org.congregationassistant.ui.screens.skipQuestionText
import za.org.congregationassistant.ui.screens.skipQuestionTitle
import za.org.congregationassistant.ui.screens.skippedNotice
import za.org.congregationassistant.ui.screens.skippedText
import za.org.congregationassistant.ui.shepherdingDialogStillOpen
import za.org.congregationassistant.ui.skipChangedFirstAfterReading
import za.org.congregationassistant.ui.withLastVisits

/** When each publisher was last visited, against contracts/fixtures/mobile-shepherding-overview-v1.json. */
class ShepherdingOverviewContractTest {
    private val harness = MeetingsContractHarness("contracts/fixtures/mobile-shepherding-overview-v1.json")
    private val json = harness.fixture.getJSONObject("overview")
    private val overview = JsonCodec.shepherdingOverview(json.toString())
    private val callsJson = MeetingsContractHarness("contracts/fixtures/mobile-shepherding-v1.json").fixture.getJSONObject("bundle")
    private val calls = JsonCodec.shepherdingBundle(callsJson.toString())
    private val locale = Locale.getDefault()

    @Before
    fun english() = Locale.setDefault(Locale.UK)

    @After
    fun restoreLocale() = Locale.setDefault(locale)

    @Test
    fun `the overview is a signed GET with nothing else, read in WordPress's order`() = runBlocking {
        val requests = mutableListOf<MobileHttpRequest>()
        val client = harness.client(requests) { MobileHttpResponse(200, json.toString()) }

        assertEquals(overview, client.shepherdingOverview())

        assertEquals("GET", requests.single().method)
        assertEquals(harness.url("overview"), requests.single().url)
        assertEquals(12, overview.dueAfterMonths)
        assertFalse(overview.ownFamilyLeftOut)
        assertEquals(
            ShepherdingLastVisit("participant-household-9", "Dora Publisher", "Group 1", "2026-01-10", true, true, "2027-01-14"),
            overview.publishers[2],
        )
        assertThrows(IllegalArgumentException::class.java) { JsonCodec.shepherdingOverview(harness.copy(json).apply { remove("publishers") }.toString()) }
        Unit
    }

    @Test
    fun `the words and the count are the fixture's`() {
        assertEquals(harness.fixture.getString("noRecordText"), NO_VISIT_RECORDED)
        assertEquals(harness.fixture.getString("countText"), lastVisitsCount(overview.publishers))
        assertEquals(listOf(NO_VISIT_RECORDED, NO_VISIT_RECORDED, "Last visit: 10 Jan 2026", "Last visit: 11 Jan 2026"), overview.publishers.map(::lastVisitText))
        assertEquals(listOf(null, "Visit planned: Date TBD", "Visit planned: 14 Jan 2027", null), overview.publishers.map(::plannedVisitText))
        assertFalse(lastVisitsIntro(overview).contains("not listed"))
        assertTrue(lastVisitsIntro(overview.copy(ownFamilyLeftOut = true)).endsWith(" " + harness.fixture.getString("ownFamilyText")))
    }

    @Test
    fun `due or everyone, one group, and part of a name`() {
        fun names(filters: LastVisitsFilters) = lastVisitsShown(overview.publishers, filters).map { it.displayName }
        assertEquals(listOf("Alan Elder", "Sam Publisher", "Dora Publisher"), names(LastVisitsFilters()))
        assertEquals(4, names(LastVisitsFilters(everyone = true)).size)
        assertEquals(listOf("Eve Publisher"), names(LastVisitsFilters(everyone = true, group = "Group 2")))
        assertEquals(emptyList<String>(), names(LastVisitsFilters(group = "Group 2")))
        assertEquals("0 of 1 due", lastVisitsCount(lastVisitsInGroup(overview.publishers, "Group 2")))
        assertEquals(listOf("Dora Publisher"), names(LastVisitsFilters(query = " D\u00F3ra ")))
        // A group that is gone after a reload shows everyone rather than nobody.
        assertEquals(3, names(LastVisitsFilters(group = "Group 9")).size)
        val grouped = listOf("Group 10", null, "Group 2").map { overview.publishers.first().copy(groupName = it) }
        assertEquals(listOf("Group 2", "Group 10", ""), lastVisitGroups(grouped))
    }

    /** The last visits after the fixture's skip, as WordPress then sends them. */
    private fun skippedJson(): JSONObject {
        val skip = harness.fixture.getJSONObject("skip")
        val before = json.getJSONArray("publishers").let { rows -> List(rows.length()) { harness.copy(rows.getJSONObject(it)) } }
        val changed = skip.getJSONObject("publisher")
        before.single { it.getString("id") == skip.getString("publisherId") }.let { row -> changed.keys().forEach { row.put(it, changed.get(it)) } }
        val order = skip.getJSONArray("order").let { ids -> List(ids.length(), ids::getString) }
        return harness.copy(json).put("publishers", org.json.JSONArray(order.map { id -> before.single { it.getString("id") == id } }))
    }

    @Test
    fun `a publisher who is due is skipped by the day shown, and the answer is the new list`() = runBlocking {
        val skip = harness.fixture.getJSONObject("skip")
        val id = skip.getString("publisherId")
        val question = requireNotNull(skipQuestion(overview.publishers.single { it.id == id }, overview))
        assertEquals(skip.getString("buttonText"), skipLabel(question.months))
        assertEquals(skip.getString("questionTitle"), skipQuestionTitle(question))
        assertEquals(skip.getString("questionText"), skipQuestionText(question))
        assertEquals(skip.getString("savedText"), skippedNotice(question))
        assertEquals(skip.getString("changedText"), SKIP_CHANGED_FIRST_MESSAGE)
        // "The list now shows the latest" only once it was read.
        assertEquals(SKIP_CHANGED_FIRST_MESSAGE, skipChangedFirstAfterReading(SKIP_CHANGED_FIRST_READING, read = true))
        assertEquals(
            "Someone else changed this first. Refresh to see the latest.",
            skipChangedFirstAfterReading(SKIP_CHANGED_FIRST_READING, read = false),
        )
        assertEquals("Another message", skipChangedFirstAfterReading("Another message", read = false))
        assertNull(skipChangedFirstAfterReading(null, read = true))
        assertTrue(shepherdingDialogStillOpen(question, calls))

        val requests = mutableListOf<MobileHttpRequest>()
        val client = harness.client(requests) { MobileHttpResponse(200, skippedJson().toString()) }
        val after = client.saveShepherdingSkip(question.skip)
        harness.assertWrite(requests.single(), "skip", skip.getJSONObject("request"), id)
        assertEquals(skip.getString("countText"), lastVisitsCount(after.publishers))
        assertEquals(listOf("Alan Elder", "Dora Publisher"), lastVisitsShown(after.publishers, LastVisitsFilters()).map { it.displayName })
        val skipped = after.publishers[2]
        assertEquals(skip.getString("skippedText"), skippedText(skipped))
        assertEquals(NO_VISIT_RECORDED, lastVisitText(skipped))
        assertNull(skipQuestion(skipped, after))

        client.saveShepherdingSkip(ShepherdingSkip(id, skip = false, skippedUntil = requireNotNull(skipped.skippedUntil)))
        harness.assertWrite(requests.last(), "skip", skip.getJSONObject("undoRequest"), id)
    }

    @Test
    fun `nobody is skipped who is not due, nor with a plugin that knows no skips`() {
        assertNull(skipQuestion(overview.publishers.last(), overview))
        assertNull(skippedText(overview.publishers.first()))
        val older = harness.copy(json).apply {
            remove("skipUntil")
            getJSONArray("publishers").let { rows -> repeat(rows.length()) { rows.getJSONObject(it).remove("skippedUntil") } }
        }
        val read = JsonCodec.shepherdingOverview(older.toString())
        assertEquals(overview.publishers, read.publishers)
        assertNull(skipQuestion(read.publishers.first(), read))
        assertThrows(IllegalArgumentException::class.java) { JsonCodec.shepherdingOverview(harness.copy(json).put("skipUntil", "soon").toString()) }
    }

    @Test
    fun `a call is added for a publisher who is still listed`() {
        assertEquals(listOf("participant-household-8"), newShepherdingDraft("participant-household-8").householdIds)
        assertTrue(shepherdingDialogStillOpen(ShepherdingDialog.AddFor("participant-household-8"), calls))
        assertFalse(shepherdingDialogStillOpen(ShepherdingDialog.AddFor("gone"), calls))
    }

    @Test
    fun `a failure keeps what is shown, an older plugin is named and a refusal takes everything away`() {
        val shown = ShepherdingUiState(bundle = calls, lastVisits = overview, lastVisitsShown = true, lastVisitsLoading = true)

        val offline = shown.withLastVisits(null, java.io.IOException("offline"), "Could not reach the server.")
        assertEquals(overview, offline.lastVisits)
        assertEquals("Could not reach the server.", offline.lastVisitsError)
        assertFalse(offline.lastVisitsLoading)

        val older = ShepherdingUiState(bundle = calls).withLastVisits(null, ApiException(404, "rest_no_route", "No route"), "No route")
        assertEquals(LAST_VISITS_UPDATE_MESSAGE, older.lastVisitsError)
        assertEquals(calls, older.bundle)

        val refused = shown.withLastVisits(null, ApiException(403, "clm_shepherding_forbidden", "No"), "No")
        assertNull(refused.lastVisits)
        assertNull(refused.bundle)
        assertEquals(SHEPHERDING_REFUSED_MESSAGE, refused.lastVisitsError)

        assertNull(offline.withLastVisits(overview, null, null).lastVisitsError)
        assertEquals(JSONObject(json.toString()).getJSONArray("publishers").length(), overview.publishers.size)
    }
}

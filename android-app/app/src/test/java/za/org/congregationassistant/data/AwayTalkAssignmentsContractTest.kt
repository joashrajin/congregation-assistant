package za.org.congregationassistant.data

import java.nio.file.Files
import java.time.LocalDate
import org.json.JSONObject
import org.junit.Assert.assertEquals
import org.junit.Assert.assertNotNull
import org.junit.Assert.assertTrue
import org.junit.Test

/**
 * A brother's away public talks in GET /assignments, against
 * contracts/fixtures/mobile-away-talk-assignments-v1.json.
 */
class AwayTalkAssignmentsContractTest {
    private val fixture = JSONObject(
        Files.readString(MeetingsContractHarness.findRepositoryFile("contracts/fixtures/mobile-away-talk-assignments-v1.json")),
    )
    private val response = fixture.getJSONObject("response")
    private val limits = fixture.getJSONObject("limits")
    private val wireAway = response.getJSONArray("awayTalkAssignments")
    private val wireItems = response.getJSONObject("overview").getJSONArray("items")

    @Test
    fun `awayTalkAssignments are read in full`() {
        val parsed = JsonCodec.ownAssignments(response.toString())

        assertEquals(wireAway.length(), parsed.awayTalkAssignments.size)
        parsed.awayTalkAssignments.forEachIndexed { index, away ->
            val wire = wireAway.getJSONObject(index)
            assertEquals(wire.getString("id"), away.id)
            assertEquals(wire.getString("date"), away.date)
            assertEquals(if (wire.isNull("talkNumber")) null else wire.getInt("talkNumber"), away.talkNumber)
            assertEquals(wire.getString("title"), away.title)
            assertEquals(wire.getString("destination"), away.destination)
        }
        assertNotNull(parsed.overview)
        assertEquals(wireItems.length(), parsed.overview!!.items.size)
    }

    @Test
    fun `a server before the list sends none, read as empty`() {
        val older = JSONObject(response.toString())
        older.remove("awayTalkAssignments")
        older.remove("overview")
        val parsed = JsonCodec.ownAssignments(older.toString())
        assertTrue(parsed.awayTalkAssignments.isEmpty())
        assertTrue(parsed.toOverview(LocalDate.parse("2030-01-07")).all.isEmpty())
    }

    @Test
    fun `overview items show as away public talks, from the overview or the list alone`() {
        val parsed = JsonCodec.ownAssignments(response.toString())
        val fromOverview = parsed.toOverview()
        // Without the overview (as when it fails to read) the list makes the same cards.
        val fromList = parsed.copy(overview = null).toOverview(LocalDate.parse("2030-01-07"))

        for (overview in listOf(fromOverview, fromList)) {
            assertEquals(0, overview.invalidItemCount)
            assertEquals(wireItems.length(), overview.all.size)
            overview.all.forEachIndexed { index, occurrence ->
                val wire = wireItems.getJSONObject(index)
                assertTrue(occurrence.stableId.startsWith(limits.getString("itemIdPrefix")))
                assertEquals(wire.getString("id"), occurrence.stableId)
                assertEquals(wire.getString("occurrenceDate"), occurrence.date.toString())
                assertEquals(AssignmentCategory.PUBLIC_TALK, occurrence.category)
                assertEquals(limits.getString("categoryLabel"), occurrence.categoryLabel)
                assertEquals(wire.getString("title"), occurrence.title)
                assertEquals(wire.getString("roleLabel"), occurrence.roleLabel)
                assertEquals(AssignmentStatus.ACTIVE, occurrence.status)
            }
            // The fixture's talk on Sunday 12 January is this week's; the rest are later.
            assertEquals(listOf("away-talk:away-talk-1"), overview.restOfWeek.map(AssignmentOccurrence::stableId))
            assertEquals(1, overview.thisWeekCount)
            assertEquals(wireItems.length(), overview.upcomingCount)
        }
    }
}

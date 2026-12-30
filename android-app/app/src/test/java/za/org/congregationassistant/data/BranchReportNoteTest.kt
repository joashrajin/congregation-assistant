package za.org.congregationassistant.data

import org.json.JSONObject
import org.junit.Assert.assertEquals
import org.junit.Assert.assertNull
import org.junit.Test
import za.org.congregationassistant.ui.screens.fieldServiceBranchReportNote
import za.org.congregationassistant.ui.screens.fieldServiceSummary

/** The optional branchReport of GET /field-service, from contracts/fixtures/mobile-branch-report-v1.json. */
class BranchReportNoteTest {
    private val fixture = MeetingsContractHarness("contracts/fixtures/mobile-branch-report-v1.json").fixture
    private val late = fixture.getJSONObject("late")

    private fun month(branchReport: Any?): FieldServiceMonth =
        JsonCodec.fieldServiceMonth(JSONObject(late.toString()).put("branchReport", branchReport).toString())

    @Test
    fun `the sentence is shown as WordPress sends it, for all groups only`() {
        val month = JsonCodec.fieldServiceMonth(late.toString())
        val note = late.getJSONObject("branchReport").getString("note")

        assertEquals(note, fieldServiceBranchReportNote(month, selectedGroupId = 0))
        assertNull(fieldServiceBranchReportNote(month, selectedGroupId = 3))
        // A group's overseer sees his group, not the congregation.
        assertNull(fieldServiceBranchReportNote(month.copy(groupLeaderAccess = true), selectedGroupId = 0))
        // The late report is not one of the month's: the card's own numbers do not change.
        assertEquals(2, fieldServiceSummary(month.reports).publisherCount)
        for (name in listOf("sent", "sentWithLate")) {
            val sent = fixture.getJSONObject(name)
            assertEquals(sent.getString("note"), month(sent).branchReportNote)
        }
    }

    @Test
    fun `empty reports month still shows branchReportNote for all groups only`() {
        val month = JsonCodec.fieldServiceMonth(late.toString()).copy(reports = emptyList())
        val note = late.getJSONObject("branchReport").getString("note")

        assertEquals(note, fieldServiceBranchReportNote(month, selectedGroupId = 0))
        assertNull(fieldServiceBranchReportNote(month, selectedGroupId = 3))
        assertNull(fieldServiceBranchReportNote(month.copy(groupLeaderAccess = true), selectedGroupId = 0))
    }

    @Test
    fun `an older plugin, or anything but a sentence, adds nothing and the month still loads`() {
        val odd = listOf(null, JSONObject.NULL, "text", 2, JSONObject(), JSONObject().put("note", 5), JSONObject().put("note", "  "), JSONObject().put("note", "x".repeat(1001)))
        for (value in odd) {
            val month = month(value)
            assertNull(value.toString(), month.branchReportNote)
            assertEquals(2, month.reports.size)
        }
    }
}

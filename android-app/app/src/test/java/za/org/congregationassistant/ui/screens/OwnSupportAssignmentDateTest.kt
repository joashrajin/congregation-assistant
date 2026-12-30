package za.org.congregationassistant.ui.screens

import org.junit.Assert.assertEquals
import org.junit.Test
import za.org.congregationassistant.data.OwnSupportAssignment

class OwnSupportAssignmentDateTest {
    @Test
    fun `both-scope duty uses upcoming weekend after midweek leaves the range`() {
        assertEquals(
            "2030-01-12",
            supportAssignmentPrimaryDate(
                assignment("both"),
                from = "2030-01-11",
                to = "2030-02-01",
            ),
        )
    }

    @Test
    fun `both-scope duty keeps midweek date when both meetings are in range`() {
        assertEquals(
            "2030-01-10",
            supportAssignmentPrimaryDate(
                assignment("both"),
                from = "2030-01-09",
                to = "2030-02-01",
            ),
        )
    }

    @Test
    fun `weekend-only duty always uses configured weekend date`() {
        assertEquals(
            "2030-01-12",
            supportAssignmentPrimaryDate(
                assignment("weekend"),
                from = "2030-01-01",
                to = "2030-02-01",
            ),
        )
    }

    private fun assignment(scope: String) = OwnSupportAssignment(
        assignmentId = "support-1",
        weekId = "week-1",
        meetingDate = "2030-01-10",
        sundayDate = "2030-01-12",
        cancelled = false,
        role = "attendant",
        meetingScope = scope,
        weekendDate = "2030-01-12",
    )
}

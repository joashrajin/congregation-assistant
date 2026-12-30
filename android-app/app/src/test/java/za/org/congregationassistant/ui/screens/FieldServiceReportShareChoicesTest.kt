package za.org.congregationassistant.ui.screens

import org.junit.Assert.assertEquals
import org.junit.Assert.assertTrue
import org.junit.Test
import za.org.congregationassistant.data.TerritoryGroup

class FieldServiceReportShareChoicesTest {
    @Test
    fun `a phone with one group has nothing to choose`() {
        assertTrue(reportShareChoices(emptyList()).isEmpty())
        assertTrue(reportShareChoices(listOf(TerritoryGroup(3, "Group 3"))).isEmpty())
    }

    @Test
    fun `several groups offer all of them first, then each by name in the server's order`() {
        val choices = reportShareChoices(
            listOf(TerritoryGroup(3, "Group 3"), TerritoryGroup(4, "Group 4"), TerritoryGroup(9, "Group 10")),
        )

        assertEquals(listOf(null, 3, 4, 9), choices.map { it.groupId })
        assertEquals(
            listOf("All groups (one page each)", "Group 3", "Group 4", "Group 10"),
            choices.map { it.title },
        )
    }
}

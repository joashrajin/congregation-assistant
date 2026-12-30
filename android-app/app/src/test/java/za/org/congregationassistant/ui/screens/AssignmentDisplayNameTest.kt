package za.org.congregationassistant.ui.screens

import org.junit.Assert.assertEquals
import org.junit.Test

class AssignmentDisplayNameTest {
    @Test
    fun `null empty and blank names display as not assigned`() {
        listOf(null, "", "   ").forEach { value ->
            assertEquals("Not assigned", assignedDisplayName(value))
        }
    }

    @Test
    fun `assigned name is preserved`() {
        assertEquals("Alex Example", assignedDisplayName("Alex Example"))
    }
}

package za.org.congregationassistant.ui.screens

import org.junit.Assert.assertEquals
import org.junit.Test
import za.org.congregationassistant.data.ServiceAssignment

class ServiceAssignmentActionPolicyTest {
    @Test
    fun `non-editable service assignments remain clearable without exposing change`() {
        assertEquals(
            ServiceAssignmentPrimaryAction.CLEAR,
            serviceAssignmentPrimaryAction(assignment(canEdit = false), canManage = true),
        )
    }

    @Test
    fun `editable service assignments expose change`() {
        assertEquals(
            ServiceAssignmentPrimaryAction.CHANGE,
            serviceAssignmentPrimaryAction(assignment(canEdit = true), canManage = true),
        )
    }

    @Test
    fun `service assignments expose no action without swap scope`() {
        assertEquals(
            ServiceAssignmentPrimaryAction.NONE,
            serviceAssignmentPrimaryAction(assignment(canEdit = false), canManage = false),
        )
    }

    @Test
    fun `archived service assignments expose no action`() {
        assertEquals(
            ServiceAssignmentPrimaryAction.NONE,
            serviceAssignmentPrimaryAction(
                assignment(canEdit = false, canClear = false),
                canManage = true,
            ),
        )
    }

    private fun assignment(
        canEdit: Boolean,
        canClear: Boolean = true,
    ): ServiceAssignment = ServiceAssignment(
        id = "service-1",
        kind = "cart_group",
        slotKey = "cart_group:2030-01-05",
        date = "2030-01-05",
        groupId = 4,
        groupLabel = "Group 4",
        participantId = null,
        participantName = null,
        version = 1,
        canEdit = canEdit,
        needsReview = !canEdit,
        canClear = canClear,
    )
}

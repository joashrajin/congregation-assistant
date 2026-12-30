package za.org.congregationassistant.ui.screens

import org.junit.Assert.assertEquals
import org.junit.Test
import za.org.congregationassistant.data.AssignmentSlot
import za.org.congregationassistant.data.MeetingPart
import za.org.congregationassistant.data.PartAssignment

class MeetingSlotActionPolicyTest {
    @Test
    fun `empty mutable slot exposes assign`() {
        assertEquals(
            MeetingSlotPrimaryAction.ASSIGN,
            meetingSlotPrimaryAction(slot(assignment = null, canChange = true), canManage = true),
        )
    }

    @Test
    fun `cancelled slot can allow clear without replacement`() {
        assertEquals(
            MeetingSlotPrimaryAction.CLEAR,
            meetingSlotPrimaryAction(
                slot(assignment = assignment(), canChange = false, canClear = true),
                canManage = true,
            ),
        )
    }

    @Test
    fun `archived slot exposes no action`() {
        assertEquals(
            MeetingSlotPrimaryAction.NONE,
            meetingSlotPrimaryAction(
                slot(assignment = assignment(), canChange = false, canClear = false),
                canManage = true,
            ),
        )
    }

    @Test
    fun `scope remains mandatory for every slot action`() {
        assertEquals(
            MeetingSlotPrimaryAction.NONE,
            meetingSlotPrimaryAction(slot(assignment = null, canChange = true), canManage = false),
        )
    }

    @Test
    fun `administrator buttons name the exact role and action`() {
        assertEquals(
            "Assign student",
            meetingSlotActionLabel("student", MeetingSlotPrimaryAction.ASSIGN),
        )
        assertEquals(
            "Change watchtower reader assignment",
            meetingSlotActionLabel("watchtower_reader", MeetingSlotPrimaryAction.CHANGE),
        )
        assertEquals(
            "Clear assistant assignment",
            meetingSlotActionLabel("assistant", MeetingSlotPrimaryAction.CLEAR),
        )
        assertEquals(
            "Assign speaker",
            meetingSlotActionLabel("speaker", MeetingSlotPrimaryAction.ASSIGN),
        )
    }

    @Test
    fun `external circuit service talk never exposes participant assignment slots`() {
        val contradictorySlot = slot(assignment = null, canChange = true)
        val serviceTalk = MeetingPart(
            id = "part-circuit-service-talk",
            section = "living",
            partNumber = 10,
            title = "Service Talk — title TBD",
            duration = 30,
            partType = "talk",
            songNumber = null,
            startTimeOverride = null,
            assignments = emptyList(),
            assignmentSlots = listOf(contradictorySlot),
            externalSpeakerName = "Morgan Example",
            circuitVisitRole = "serviceTalk",
        )

        assertEquals(emptyList<AssignmentSlot>(), visibleMeetingSlots(serviceTalk))
    }

    @Test
    fun `circuit overseer display name falls back for missing or blank names`() {
        assertEquals("Morgan Example", circuitOverseerDisplayName("  Morgan Example  "))
        assertEquals("Name TBD", circuitOverseerDisplayName("  "))
        assertEquals("Name TBD", circuitOverseerDisplayName(null))
    }

    private fun slot(
        assignment: PartAssignment?,
        canChange: Boolean,
        canClear: Boolean = false,
    ) = AssignmentSlot(
        role = "student",
        assignment = assignment,
        canChange = canChange,
        canClear = canClear,
    )

    private fun assignment() = PartAssignment(
        id = "assignment-1",
        role = "student",
        participantId = "participant-1",
        displayName = "Alex Example",
    )
}

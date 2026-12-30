package za.org.congregationassistant.ui.screens

import org.junit.Assert.assertEquals
import org.junit.Assert.assertFalse
import org.junit.Assert.assertTrue
import org.junit.Test
import za.org.congregationassistant.data.PublicTalk
import za.org.congregationassistant.data.ServiceAssignment

class ScheduleOwnershipTest {
    @Test
    fun assignmentIsMineOnlyWhenBothIdsMatch() {
        assertTrue(scheduleAssignmentIsMine("publisher-1", "publisher-1"))
        assertFalse(scheduleAssignmentIsMine("publisher-1", "publisher-2"))
        assertFalse(scheduleAssignmentIsMine(null, "publisher-1"))
        assertFalse(scheduleAssignmentIsMine("publisher-1", null))
        assertFalse(scheduleAssignmentIsMine("", "publisher-1"))
        assertFalse(scheduleAssignmentIsMine("publisher-1", ""))
        assertTrue(scheduleAssignmentIsMine(" publisher-1 ", "publisher-1"))
    }

    @Test
    fun publicTalkRoleIdsMapToTheCorrectHolder() {
        val talk = PublicTalk(
            id = "talk-1",
            date = "2030-01-05",
            talkNumber = 7,
            title = "Sample",
            speakerName = "Speaker",
            isLocal = true,
            speakerParticipantId = "p-speaker",
            chairmanParticipantId = "p-chair",
            watchtowerReaderParticipantId = "p-reader",
            chairmanName = "Chair",
            watchtowerReaderName = "Reader",
            songNumber = null,
            status = "scheduled",
            rowVersion = 1,
        )
        assertEquals("p-speaker", publicTalkHolderParticipantId(talk, "speaker"))
        assertEquals("p-chair", publicTalkHolderParticipantId(talk, "chairman"))
        assertEquals("p-reader", publicTalkHolderParticipantId(talk, "watchtower_reader"))
        assertEquals(null, publicTalkHolderParticipantId(talk, "prayer"))
    }

    @Test
    fun ownAssignmentStateNamesTheRole() {
        assertEquals("Your Speaker assignment", scheduleOwnAssignmentStateDescription("Speaker"))
    }

    @Test
    fun anOwnServiceDutyIsSpokenAsTheDutyNotItsAssignedToRow() {
        val duty = ServiceAssignment(
            id = "service-1",
            kind = "weekday_group_lead",
            slotKey = "weekday",
            date = "2030-01-07",
            groupId = 1,
            groupLabel = "Group 1",
            participantId = "p-1",
            participantName = "Pat Example",
            version = 1,
            canEdit = false,
            needsReview = false,
            kindLabel = "Weekday field service host",
        )
        val spoken = scheduleOwnAssignmentStateDescription(serviceAssignmentOwnRole(duty))
        assertEquals("Your Weekday field service host assignment", spoken)
        assertFalse(spoken, spoken.contains("Assigned to"))
    }
}

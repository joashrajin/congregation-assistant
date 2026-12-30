package za.org.congregationassistant.ui.screens

import org.junit.Assert.assertEquals
import org.junit.Test
import za.org.congregationassistant.data.FieldServiceMonth
import za.org.congregationassistant.data.FieldServiceReport
import za.org.congregationassistant.data.TerritoryGroup

class FieldServiceSectionsTest {
    private val reports = listOf(
        report("me", 7),
        report("neighbour", 7),
        report("south-1", 9),
        report("east-1", 4),
    )

    @Test
    fun `the phone's own group opens first and the rest wait behind other groups`() {
        val sections = fieldServiceSections(month(ownGroupId = 7))

        assertEquals(listOf(7), sections.own.map { it.groupId })
        assertEquals(listOf("North"), sections.own.map { it.label })
        assertEquals(listOf("me", "neighbour"), sections.own.single().reports.map { it.participantId })
        // Other groups sort by label, with a plain fallback for one without a label.
        assertEquals(listOf("Group 4", "South"), sections.others.map { it.label })
    }

    @Test
    fun `the phone's own row stays visible in their group's publisher list`() {
        val sections = fieldServiceSections(month(ownGroupId = 7))

        assertEquals(listOf("me", "neighbour"), sections.own.single().reports.map { it.participantId })
    }

    @Test
    fun `a phone outside every listed group sees all of them at once`() {
        val unlinked = fieldServiceSections(month(ownGroupId = null))
        assertEquals(listOf("Group 4", "North", "South"), unlinked.own.map { it.label })
        assertEquals(emptyList<FieldServiceGroupSection>(), unlinked.others)

        val elsewhere = fieldServiceSections(month(ownGroupId = 12))
        assertEquals(3, elsewhere.own.size)
        assertEquals(emptyList<FieldServiceGroupSection>(), elsewhere.others)
    }

    private fun month(ownGroupId: Int?) = FieldServiceMonth(
        month = 7,
        year = 2030,
        reports = reports,
        groups = listOf(TerritoryGroup(7, "North"), TerritoryGroup(9, "South")),
        ownParticipantId = "me",
        ownGroupId = ownGroupId,
    )

    private fun report(participantId: String, groupId: Int, participantActive: Boolean = true) = FieldServiceReport(
        id = null,
        participantId = participantId,
        groupId = groupId,
        displayName = participantId,
        month = 7,
        year = 2030,
        ministry = false,
        bibleStudies = 0,
        hours = null,
        pioneerAux = false,
        remarks = null,
        participantActive = participantActive,
    )

    @Test
    fun `inactive publishers are placed at the end of their group while preserving relative order`() {
        val mixed = FieldServiceMonth(
            month = 7,
            year = 2030,
            reports = listOf(
                report("inactive-1", 7, participantActive = false),
                report("active-1", 7, participantActive = true),
                report("inactive-2", 7, participantActive = false),
                report("active-2", 7, participantActive = true),
            ),
            groups = listOf(TerritoryGroup(7, "North")),
            ownParticipantId = null,
            ownGroupId = 7,
        )

        val sections = fieldServiceSections(mixed)

        assertEquals(
            listOf("active-1", "active-2", "inactive-1", "inactive-2"),
            sections.own.single().reports.map { it.participantId },
        )
    }

    @Test
    fun `hours are offered only to pioneers or once auxiliary pioneer is ticked`() {
        assertEquals(false, fieldServiceHoursNeeded("none", auxiliary = false, hours = ""))
        assertEquals(true, fieldServiceHoursNeeded("none", auxiliary = true, hours = ""))
        assertEquals(true, fieldServiceHoursNeeded("regular", auxiliary = false, hours = ""))
        // Hours already entered stay visible, and an older plugin that sends no status keeps the box.
        assertEquals(true, fieldServiceHoursNeeded("none", auxiliary = false, hours = "4"))
        assertEquals(true, fieldServiceHoursNeeded(null, auxiliary = false, hours = ""))
    }
}

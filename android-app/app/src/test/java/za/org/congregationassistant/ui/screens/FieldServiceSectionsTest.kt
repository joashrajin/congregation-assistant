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

    @Test
    fun `admin field service filter matches publisher display name case-insensitively with group and status filters`() {
        val adminMonth = FieldServiceMonth(
            month = 11,
            year = 2026,
            reports = listOf(
                report("p1", 1).copy(id = "r1", displayName = "Grace Mokoena"),
                report("p2", 2).copy(id = null, displayName = "David Mokoena"),
                report("p3", 2).copy(id = "r3", displayName = "Elena Park"),
                report("p4", 1).copy(id = null, displayName = "Samuel Nkosi"),
            ),
            groups = listOf(TerritoryGroup(1, "Group 1"), TerritoryGroup(2, "Group 2")),
            ownParticipantId = null,
            ownGroupId = null,
        )
        val sections = fieldServiceSections(adminMonth)

        val byName = filterAdminFieldServiceSections(
            sections = sections,
            effectiveGroupId = 0,
            statusFilter = FieldServiceReportFilter.ALL,
            searchQuery = "  mokoena ",
        )
        assertEquals(listOf("Grace Mokoena", "David Mokoena"), byName.flatMap { it.reports }.map { it.displayName })

        val missingByName = filterAdminFieldServiceSections(
            sections = sections,
            effectiveGroupId = 0,
            statusFilter = FieldServiceReportFilter.MISSING,
            searchQuery = "mokoena",
        )
        assertEquals(listOf("David Mokoena"), missingByName.flatMap { it.reports }.map { it.displayName })

        val groupAndName = filterAdminFieldServiceSections(
            sections = sections,
            effectiveGroupId = 1,
            statusFilter = FieldServiceReportFilter.ALL,
            searchQuery = "mokoena",
        )
        assertEquals(listOf("Grace Mokoena"), groupAndName.flatMap { it.reports }.map { it.displayName })

        val noMatches = filterAdminFieldServiceSections(
            sections = sections,
            effectiveGroupId = 0,
            statusFilter = FieldServiceReportFilter.MISSING,
            searchQuery = "Grace",
        )
        assertEquals(emptyList<FieldServiceGroupSection>(), noMatches)
    }

    @Test
    fun `admin field service match summary formats singular and plural totals`() {
        assertEquals("Showing 2 of 64 publishers", adminFieldServiceMatchSummary(2, 64))
        assertEquals("Showing 0 of 4 publishers", adminFieldServiceMatchSummary(0, 4))
        assertEquals("Showing 1 of 1 publisher", adminFieldServiceMatchSummary(1, 1))
        assertEquals("Showing 0 of 1 publisher", adminFieldServiceMatchSummary(0, 1))
    }
}

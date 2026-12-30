package za.org.congregationassistant.ui.screens

import org.junit.Assert.assertEquals
import org.junit.Test
import za.org.congregationassistant.data.Directory
import za.org.congregationassistant.data.DirectoryEntry
import za.org.congregationassistant.data.TerritoryGroup

class DirectorySectionsTest {
    private fun person(id: String, group: Int, first: String, last: String) =
        DirectoryEntry(id = id, groupId = group, displayName = "$first $last", firstName = first, lastName = last)

    private val directory = Directory(
        groups = listOf(TerritoryGroup(1, "North"), TerritoryGroup(2, "South"), TerritoryGroup(3, "East")),
        entries = listOf(
            person("a", 1, "Monica", "Archer"),
            person("b", 1, "Edwin", "Bird"),
            person("c", 2, "Helen", "Bird"),
            person("d", 9, "Kim", "Lost"),
        ),
    )

    @Test
    fun withoutASearchEveryGroupIsListedInOrderWithItsSize() {
        val sections = directorySections(directory, "")
        assertEquals(listOf("North", "South", "East", "Group 9"), sections.map { it.group.label })
        assertEquals(listOf(2, 1, 0, 1), sections.map { it.total })
        assertEquals("4 publishers in 4 groups", directorySummary(directory, sections, searching = false))
    }

    @Test
    fun aSearchShowsOnlyMatchingNamesInsideTheirGroups() {
        val sections = directorySections(directory, " bird ")
        assertEquals(listOf("North", "South"), sections.map { it.group.label })
        assertEquals(listOf("b"), sections[0].entries.map { it.id })
        assertEquals(2, sections[0].total)
        assertEquals("2 matches", directorySummary(directory, sections, searching = true))
    }

    @Test
    fun aSearchMatchesFirstLastAndSurnameFirstOrder() {
        assertEquals(listOf("a"), directorySections(directory, "monica").flatMap { it.entries }.map { it.id })
        assertEquals(listOf("a"), directorySections(directory, "Archer Monica").flatMap { it.entries }.map { it.id })
    }

    @Test
    fun searchingForAGroupShowsTheWholeGroup() {
        val sections = directorySections(directory, "north")
        assertEquals(listOf("North"), sections.map { it.group.label })
        assertEquals(listOf("a", "b"), sections.single().entries.map { it.id })
    }

    @Test
    fun noMatchesLeavesNoGroups() {
        val sections = directorySections(directory, "zzz")
        assertEquals(emptyList<DirectorySection>(), sections)
        assertEquals("No matches", directorySummary(directory, sections, searching = true))
    }
}

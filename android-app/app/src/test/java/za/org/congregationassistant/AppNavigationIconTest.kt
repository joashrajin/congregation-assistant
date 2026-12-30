package za.org.congregationassistant

import org.junit.Assert.assertEquals
import org.junit.Test
import za.org.congregationassistant.ui.AppTab
import za.org.congregationassistant.ui.MoreEntry
import za.org.congregationassistant.ui.NavSlot

class AppNavigationIconTest {
    @Test
    fun everyNavigationDestinationUsesADistinctIcon() {
        val resources = AppTab.entries.map(::navigationIconResource)

        assertEquals(AppTab.entries.size, resources.distinct().size)
        assertEquals(R.drawable.ic_nav_schedule, navigationIconResource(AppTab.SCHEDULE))
        assertEquals(R.drawable.ic_nav_overview, navigationIconResource(AppTab.ASSIGNMENTS))
        assertEquals(R.drawable.ic_nav_territories, navigationIconResource(AppTab.TERRITORIES))
        assertEquals(R.drawable.ic_nav_field_service, navigationIconResource(AppTab.FIELD_SERVICE))
        assertEquals(R.drawable.ic_nav_directory, navigationIconResource(AppTab.DIRECTORY))
        assertEquals(R.drawable.ic_nav_families, navigationIconResource(AppTab.FAMILIES))
        assertEquals(R.drawable.ic_nav_emergency, navigationIconResource(AppTab.EMERGENCY))
        assertEquals(R.drawable.ic_nav_settings, navigationIconResource(AppTab.SETTINGS))
        assertEquals(R.drawable.ic_nav_public_talks, navigationIconResource(AppTab.PUBLIC_TALKS))
        assertEquals(R.drawable.ic_nav_requests, navigationIconResource(AppTab.REQUESTS))
    }

    @Test
    fun theBarShowsOneWordForEachSlot() {
        assertEquals(
            listOf("Overview", "Schedule", "Service", "Maps", "People", "More"),
            NavSlot.entries.map(::navigationSlotVisibleLabel),
        )
    }

    @Test
    fun aScreenHasTheSameNameInMoreAndInItsHeader() {
        val named = MoreEntry.entries.filter { it.tab != null }.associate { it.tab to it.title }
        // Reports opens Field service, as the row counts the reports that are in.
        assertEquals("Reports", named[AppTab.FIELD_SERVICE])
        assertEquals("Field service", connectedScreenTitle(AppTab.FIELD_SERVICE))
        (named - AppTab.FIELD_SERVICE).forEach { (tab, title) ->
            assertEquals(title, connectedScreenTitle(requireNotNull(tab)))
        }
        assertEquals("Connect phones", connectedScreenTitle(AppTab.CONNECT))
        assertEquals("Notice board", connectedScreenTitle(AppTab.MESSAGES))
    }
}

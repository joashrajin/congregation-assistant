package za.org.congregationassistant.ui.screens

import org.junit.Assert.assertEquals
import org.junit.Test

class RoadNamesTest {
    @Test
    fun `named roads are kept in order`() {
        assertEquals(
            listOf("Example Avenue", "Long Sample Road", "42"),
            visibleRoadNames(listOf("Example Avenue", "Long Sample Road", "42")),
        )
    }

    @Test
    fun `unnamed fallbacks are omitted`() {
        assertEquals(
            listOf("Example Avenue"),
            visibleRoadNames(
                listOf(
                    "Example Avenue",
                    "Unnamed road",
                    "Unnamed residential road (OSM way 123)",
                    "Unnamed service road",
                ),
            ),
        )
    }

    @Test
    fun `empty input stays empty`() {
        assertEquals(emptyList<String>(), visibleRoadNames(emptyList()))
    }
}

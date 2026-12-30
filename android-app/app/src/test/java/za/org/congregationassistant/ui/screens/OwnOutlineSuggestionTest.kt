package za.org.congregationassistant.ui.screens

import org.junit.Assert.assertEquals
import org.junit.Test
import za.org.congregationassistant.data.OwnPublicTalkOutlines
import za.org.congregationassistant.data.TalkOutline

class OwnOutlineSuggestionTest {
    @Test
    fun retiredOutlinesAreNotSentAgain() {
        val outlines = OwnPublicTalkOutlines(
            outlines = listOf(
                TalkOutline("1", 1, "Active one", active = true),
                TalkOutline("45", 45, "Retired", active = false),
                TalkOutline("7", 7, "Active two", active = true),
            ),
            selected = listOf("1", "45"),
            pending = null,
        )

        assertEquals(setOf("1"), ownSuggestionStartIds(outlines))
    }

    @Test
    fun nothingToStartWithBeforeTheOutlinesLoad() {
        assertEquals(emptySet<String>(), ownSuggestionStartIds(null))
    }
}

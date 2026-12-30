package za.org.congregationassistant.ui.screens

import org.junit.Assert.assertEquals
import org.junit.Assert.assertFalse
import org.junit.Assert.assertTrue
import org.junit.Test
import za.org.congregationassistant.data.MeetingPart

class SchedulePartSectionTest {
    @Test
    fun shouldShowPartSection_hidesIntroBadges_andShowsTreasuresBadgeAboveTreasuresTalk() {
        val chairman = part("part-1", "treasures", "chairman")
        val openingSong = part("part-2", "treasures", "song")
        val openingPrayer = part("part-3", "treasures", "prayer")
        val openingComments = part("part-4", "treasures", "openingComments")
        val treasuresTalk = part("part-5", "treasures", "talk")
        val gemsPart = part("part-6", "treasures", "gems")
        val ministryPart = part("part-7", "ministry", "conversation")

        val parts = listOf(chairman, openingSong, openingPrayer, openingComments, treasuresTalk, gemsPart, ministryPart)

        // Intro parts (Chairman, Opening Song, Opening Prayer, Opening Comments) should NOT show section badge
        assertFalse(shouldShowPartSection(parts, 0)) // Chairman
        assertFalse(shouldShowPartSection(parts, 1)) // Opening Song
        assertFalse(shouldShowPartSection(parts, 2)) // Opening Prayer
        assertFalse(shouldShowPartSection(parts, 3)) // Opening Comments

        // First Treasures teaching part (Treasures Talk at index 4) receives the Treasures section badge
        assertTrue(shouldShowPartSection(parts, 4)) // Treasures Talk

        // Subsequent Treasures parts do not repeat the section badge
        assertFalse(shouldShowPartSection(parts, 5)) // Gems

        // Transitioning to Ministry section shows the Ministry section badge
        assertTrue(shouldShowPartSection(parts, 6)) // Ministry
    }

    @Test
    fun meetingSectionLabel_usesFullMeetingSectionTitles() {
        assertEquals("TREASURES FROM GOD'S WORD", meetingSectionLabel("treasures"))
        assertEquals("TREASURES FROM GOD'S WORD", meetingSectionLabel(" Treasures "))
        assertEquals("APPLY YOURSELF TO THE FIELD MINISTRY", meetingSectionLabel("ministry"))
        assertEquals("LIVING AS CHRISTIANS", meetingSectionLabel("living"))
        assertEquals("Special Event", meetingSectionLabel("special_event"))
    }

    private fun part(id: String, section: String, partType: String): MeetingPart =
        MeetingPart(
            id = id,
            section = section,
            partNumber = 0,
            title = "Title",
            duration = 5,
            partType = partType,
            songNumber = null,
            startTimeOverride = null,
            assignments = emptyList(),
        )
}

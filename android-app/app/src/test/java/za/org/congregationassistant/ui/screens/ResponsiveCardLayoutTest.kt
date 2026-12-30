package za.org.congregationassistant.ui.screens

import org.junit.Assert.assertFalse
import org.junit.Assert.assertTrue
import org.junit.Test

class ResponsiveCardLayoutTest {
    @Test
    fun overviewRowsPutTheirWordsUnderTheTileAtLargeTextOnAPhone() {
        assertFalse(stackOverviewRow(windowWidthDp = 360f, fontScale = 1.0f))
        assertFalse(stackOverviewRow(windowWidthDp = 411f, fontScale = 1.3f))
        assertTrue(stackOverviewRow(windowWidthDp = 411f, fontScale = 1.5f))
        assertTrue(stackOverviewRow(windowWidthDp = 360f, fontScale = 2.0f))

        // A tablet, or a phone on its side, has room beside the tile at any size.
        assertFalse(stackOverviewRow(windowWidthDp = 800f, fontScale = 2.0f))
    }

    @Test
    fun scheduleDateStacksBelowBadgeOnNarrowScreensOrLargeText() {
        assertFalse(stackScheduleDateBelowBadge(screenWidthDp = 0f, fontScale = 1.0f))
        assertFalse(stackScheduleDateBelowBadge(screenWidthDp = 360f, fontScale = 1.0f))
        assertFalse(stackScheduleDateBelowBadge(screenWidthDp = 411f, fontScale = 1.25f))

        // Narrow screens (< 360dp) or enlarged font sizes give the date the full card width.
        assertTrue(stackScheduleDateBelowBadge(screenWidthDp = 320f, fontScale = 1.0f))
        assertTrue(stackScheduleDateBelowBadge(screenWidthDp = 359f, fontScale = 1.0f))
        assertTrue(stackScheduleDateBelowBadge(screenWidthDp = 411f, fontScale = 1.3f))
    }
}

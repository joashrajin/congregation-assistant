package za.org.congregationassistant.ui

import org.junit.Assert.assertEquals
import org.junit.Assert.assertTrue
import org.junit.Test

class NavigationLabelScaleTest {
    @Test
    fun labelsKeepTheUsersTextSizeWhenItFits() {
        assertEquals(2f, largestFittingFontScale(userScale = 2f) { true }, 0f)
        assertEquals(1.15f, largestFittingFontScale(userScale = 1.15f) { it <= 1.15f }, 0f)
    }

    @Test
    fun labelsShrinkToTheLargestWholePercentageThatFits() {
        val tried = mutableListOf<Float>()
        val scale = largestFittingFontScale(userScale = 2f) { fontScale ->
            tried += fontScale
            fontScale <= 1.375f
        }

        assertEquals(1.37f, scale, 0.0001f)
        assertTrue("Never tried above the user's text size: $tried", tried.all { it <= 2f })
        // Any larger text size the user picks gives the same width the same label size.
        assertEquals(scale, largestFittingFontScale(userScale = 1.5f) { it <= 1.375f }, 0f)
    }

    @Test
    fun labelsGoBelowNormalSizeWhenEvenThatIsTooWide() {
        assertEquals(0.9f, largestFittingFontScale(userScale = 1f) { it <= 0.905f }, 0.0001f)
        assertEquals(0.9f, largestFittingFontScale(userScale = 2f) { it <= 0.905f }, 0.0001f)
    }

    @Test
    fun labelsStopAtTheSmallestSizeWhenNothingFits() {
        assertEquals(
            MIN_NAVIGATION_LABEL_FONT_SCALE,
            largestFittingFontScale(userScale = 2f) { false },
            0f,
        )
        // Exactly the smallest size still counts as fitting.
        assertEquals(
            MIN_NAVIGATION_LABEL_FONT_SCALE,
            largestFittingFontScale(userScale = 2f) { it <= MIN_NAVIGATION_LABEL_FONT_SCALE },
            0f,
        )
    }

    @Test
    fun aSmallerChosenTextSizeIsNeverEnlarged() {
        assertEquals(0.7f, largestFittingFontScale(userScale = 0.7f) { true }, 0f)
        assertEquals(0.7f, largestFittingFontScale(userScale = 0.7f) { false }, 0f)
    }
}

package za.org.congregationassistant.ui.theme

import androidx.compose.material3.ColorScheme
import androidx.compose.ui.graphics.Color
import kotlin.math.max
import kotlin.math.min
import kotlin.math.pow
import org.junit.Assert.assertTrue
import org.junit.Test

class ThemeContrastTest {
    @Test
    fun `light theme text colors meet enhanced contrast`() {
        assertEnhancedTextContrast(LightColors)
    }

    @Test
    fun `dark theme text colors meet enhanced contrast`() {
        assertEnhancedTextContrast(DarkColors)
    }

    @Test
    fun `the attendance graph's lines, labels and gridlines show on its card in both themes`() {
        for (colors in listOf(LightColors, DarkColors)) {
            // The lines are the data, so they get text contrast; their dash and markers tell them apart.
            assertContrast("midweek graph line", colors.primary, colors.surface)
            assertContrast("weekend graph line", colors.tertiary, colors.surface)
            assertContrast("graph axis labels", colors.onSurfaceVariant, colors.surface)
            // Gridlines stay quiet but visible.
            assertContrast("graph gridlines", colors.outlineVariant, colors.surface, minimum = GRIDLINE_CONTRAST)
        }
    }

    @Test
    fun `the Overview's navy header, tiles and amber words meet enhanced contrast in both themes`() {
        for (colors in listOf(LightColors, DarkColors)) {
            assertContrast("header text", colors.onOverviewHeader, colors.overviewHeader)
            assertContrast("note on the header", colors.onOverviewHeader, colors.overviewHeaderInset)
            // The filled button on the header has the same two colours the other way round.
            assertContrast("header button", colors.overviewHeader, colors.onOverviewHeader)
            assertContrast("own day tile", colors.onPrimary, colors.primary)
            assertContrast("day tile", colors.onSecondaryContainer, colors.secondaryContainer)
            assertContrast("amber number", colors.onTertiaryContainer, colors.tertiaryContainer)
            assertContrast("open parts beside a heading", colors.tertiary, colors.background)
            assertContrast("open part on its card", colors.tertiary, colors.surface)
            assertContrast("See all beside a heading", colors.primary, colors.background)
        }
        // Navy in both themes: the dark one's primary is the pale blue of its text.
        assertTrue(LightColors.overviewHeader == LightColors.primary)
        assertTrue(DarkColors.overviewHeader == DarkColors.primaryContainer)
    }

    private fun assertEnhancedTextContrast(colors: ColorScheme) {
        assertContrast("screen text", colors.onBackground, colors.background)
        assertContrast("surface text", colors.onSurface, colors.surface)
        assertContrast("secondary text", colors.onSurfaceVariant, colors.surfaceVariant)
        assertContrast("text-field instructions", colors.onSurfaceVariant, colors.surface)
        assertContrast("primary text", colors.primary, colors.surface)
        assertContrast("primary panel text", colors.onPrimaryContainer, colors.primaryContainer)
        assertContrast("secondary panel text", colors.onSecondaryContainer, colors.secondaryContainer)
        assertContrast("error text", colors.error, colors.surface)
        assertContrast("error panel text", colors.onErrorContainer, colors.errorContainer)
        assertContrast("tertiary text", colors.tertiary, colors.surface)
        assertContrast("tertiary panel text", colors.onTertiaryContainer, colors.tertiaryContainer)
        assertContrast("card text", colors.onSurface, colors.surfaceContainerHighest)
        assertContrast("navigation bar text", colors.onSurface, colors.surfaceContainer)
    }

    private fun assertContrast(
        label: String,
        foreground: Color,
        background: Color,
        minimum: Double = ENHANCED_TEXT_CONTRAST,
    ) {
        val lighter = max(foreground.relativeLuminance(), background.relativeLuminance())
        val darker = min(foreground.relativeLuminance(), background.relativeLuminance())
        val ratio = (lighter + 0.05) / (darker + 0.05)
        assertTrue(
            "$label contrast was ${"%.2f".format(ratio)}:1; expected at least ${"%.1f".format(minimum)}:1",
            ratio >= minimum,
        )
    }

    private fun Color.relativeLuminance(): Double =
        0.2126 * red.linearized() +
            0.7152 * green.linearized() +
            0.0722 * blue.linearized()

    private fun Float.linearized(): Double {
        val channel = toDouble()
        return if (channel <= 0.04045) {
            channel / 12.92
        } else {
            ((channel + 0.055) / 1.055).pow(2.4)
        }
    }

    private companion object {
        const val ENHANCED_TEXT_CONTRAST = 7.0
        const val GRIDLINE_CONTRAST = 1.5
    }
}

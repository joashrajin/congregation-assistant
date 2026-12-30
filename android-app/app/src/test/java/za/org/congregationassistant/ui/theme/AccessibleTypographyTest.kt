package za.org.congregationassistant.ui.theme

import androidx.compose.ui.text.style.LineBreak
import androidx.compose.ui.unit.sp
import org.junit.Assert.assertEquals
import org.junit.Assert.assertNotEquals
import org.junit.Test

class AccessibleTypographyTest {
    @Test
    fun headingsTitlesAndBodyUseNaturalLineBreaks() {
        val textStyles = listOf(
            AccessibleTypography.displayLarge,
            AccessibleTypography.displayMedium,
            AccessibleTypography.displaySmall,
            AccessibleTypography.headlineLarge,
            AccessibleTypography.headlineMedium,
            AccessibleTypography.headlineSmall,
            AccessibleTypography.titleLarge,
            AccessibleTypography.titleMedium,
            AccessibleTypography.titleSmall,
            AccessibleTypography.bodyLarge,
            AccessibleTypography.bodyMedium,
            AccessibleTypography.bodySmall,
        )
        textStyles.forEach { style ->
            assertEquals(NaturalLineBreak, style.lineBreak)
            assertEquals(LineBreak.Strategy.HighQuality, style.lineBreak.strategy)
            assertEquals(LineBreak.Strictness.Normal, style.lineBreak.strictness)
            assertEquals(LineBreak.WordBreak.Default, style.lineBreak.wordBreak)
            assertNotEquals(LineBreak.Strategy.Balanced, style.lineBreak.strategy)
            assertNotEquals(LineBreak.Strictness.Strict, style.lineBreak.strictness)
        }
    }

    @Test
    fun loadBearingMetricsRemainUnchanged() {
        assertEquals(23.sp, AccessibleTypography.titleLarge.fontSize)
        assertEquals(31.sp, AccessibleTypography.titleLarge.lineHeight)
        assertEquals(18.sp, AccessibleTypography.bodyLarge.fontSize)
        assertEquals(27.sp, AccessibleTypography.bodyLarge.lineHeight)
    }
}

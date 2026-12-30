package za.org.congregationassistant.ui.theme

import androidx.compose.material3.Typography
import androidx.compose.ui.text.TextStyle
import androidx.compose.ui.text.font.FontWeight
import androidx.compose.ui.text.style.LineBreak
import androidx.compose.ui.unit.sp

/**
 * High-quality paragraph optimization with normal strictness. Unlike balanced
 * breaking, a two-line heading fills its first line before it wraps.
 */
internal val NaturalLineBreak = LineBreak(
    strategy = LineBreak.Strategy.HighQuality,
    strictness = LineBreak.Strictness.Normal,
    wordBreak = LineBreak.WordBreak.Default,
)

/**
 * Enlarged, accessibility-first type scale. Every Material role is specified
 * so no text style falls back to the (smaller) Material defaults.
 *
 * Heading, title, and body styles use [NaturalLineBreak] ([LineBreak.Strategy.HighQuality]
 * with [LineBreak.Strictness.Normal]) instead of [LineBreak.Heading] ([LineBreak.Strategy.Balanced],
 * which splits two-line left-aligned titles midway) and [LineBreak.Paragraph].
 *
 * bodyLarge and titleLarge are load-bearing: instrumented layout tests derive
 * control alignment from bodyLarge.lineHeight and assert the header does not
 * overflow at 2x font scale with titleLarge. Do not change their metrics.
 */
internal val AccessibleTypography = Typography(
    displayLarge = TextStyle(fontSize = 40.sp, lineHeight = 48.sp, fontWeight = FontWeight.Bold, lineBreak = NaturalLineBreak),
    displayMedium = TextStyle(fontSize = 36.sp, lineHeight = 44.sp, fontWeight = FontWeight.Bold, lineBreak = NaturalLineBreak),
    displaySmall = TextStyle(fontSize = 34.sp, lineHeight = 42.sp, fontWeight = FontWeight.Bold, lineBreak = NaturalLineBreak),
    headlineLarge = TextStyle(fontSize = 30.sp, lineHeight = 38.sp, fontWeight = FontWeight.Bold, lineBreak = NaturalLineBreak),
    headlineMedium = TextStyle(fontSize = 26.sp, lineHeight = 34.sp, fontWeight = FontWeight.Bold, lineBreak = NaturalLineBreak),
    headlineSmall = TextStyle(fontSize = 24.sp, lineHeight = 32.sp, fontWeight = FontWeight.Bold, lineBreak = NaturalLineBreak),
    titleLarge = TextStyle(fontSize = 23.sp, lineHeight = 31.sp, fontWeight = FontWeight.Bold, lineBreak = NaturalLineBreak),
    titleMedium = TextStyle(fontSize = 19.sp, lineHeight = 27.sp, fontWeight = FontWeight.SemiBold, lineBreak = NaturalLineBreak),
    titleSmall = TextStyle(fontSize = 16.sp, lineHeight = 22.sp, fontWeight = FontWeight.SemiBold, lineBreak = NaturalLineBreak),
    bodyLarge = TextStyle(fontSize = 18.sp, lineHeight = 27.sp, lineBreak = NaturalLineBreak),
    bodyMedium = TextStyle(fontSize = 16.sp, lineHeight = 24.sp, letterSpacing = 0.15.sp, lineBreak = NaturalLineBreak),
    bodySmall = TextStyle(fontSize = 14.sp, lineHeight = 20.sp, letterSpacing = 0.15.sp, lineBreak = NaturalLineBreak),
    labelLarge = TextStyle(
        fontSize = 17.sp,
        lineHeight = 23.sp,
        fontWeight = FontWeight.SemiBold,
        letterSpacing = 0.1.sp,
    ),
    labelMedium = TextStyle(
        fontSize = 15.sp,
        lineHeight = 21.sp,
        fontWeight = FontWeight.SemiBold,
        letterSpacing = 0.1.sp,
    ),
    labelSmall = TextStyle(
        fontSize = 13.sp,
        lineHeight = 18.sp,
        fontWeight = FontWeight.SemiBold,
        letterSpacing = 0.25.sp,
    ),
)

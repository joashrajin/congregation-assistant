package za.org.congregationassistant.ui.theme

import androidx.compose.material3.ColorScheme
import androidx.compose.material3.darkColorScheme
import androidx.compose.material3.lightColorScheme
import androidx.compose.ui.graphics.Color
import androidx.compose.ui.graphics.compositeOver
import androidx.compose.ui.graphics.luminance

/**
 * Complete brand palette. Every Material role is specified so no component
 * falls back to the Material baseline (purple-tinted) palette — previously
 * default cards, the navigation bar, dividers, and tertiary containers
 * rendered baseline colors that clashed with the blue brand family.
 *
 * All text/container pairs asserted by ThemeContrastTest clear the 7:1
 * enhanced-contrast ratio in both schemes.
 */
internal val LightColors = lightColorScheme(
    primary = Color(0xFF0E4C8A),
    onPrimary = Color.White,
    primaryContainer = Color(0xFFD3E4FA),
    onPrimaryContainer = Color(0xFF0A3060),
    inversePrimary = Color(0xFF9CCCF8),
    secondary = Color(0xFF44607A),
    onSecondary = Color.White,
    secondaryContainer = Color(0xFFD9E6F5),
    onSecondaryContainer = Color(0xFF1C3850),
    tertiary = Color(0xFF6E4A00),
    onTertiary = Color.White,
    tertiaryContainer = Color(0xFFFFDF9E),
    onTertiaryContainer = Color(0xFF4A3200),
    background = Color(0xFFF4F7FC),
    onBackground = Color(0xFF141F2B),
    surface = Color(0xFFF9FBFE),
    onSurface = Color(0xFF141F2B),
    surfaceVariant = Color(0xFFDDE6F2),
    onSurfaceVariant = Color(0xFF2E4258),
    surfaceTint = Color(0xFF0E4C8A),
    surfaceDim = Color(0xFFD7DEE8),
    surfaceBright = Color(0xFFF9FBFE),
    surfaceContainerLowest = Color.White,
    surfaceContainerLow = Color(0xFFF1F5FB),
    surfaceContainer = Color(0xFFEBF0F8),
    surfaceContainerHigh = Color(0xFFE4EBF4),
    surfaceContainerHighest = Color(0xFFDDE6F2),
    error = Color(0xFF9B1C1C),
    onError = Color.White,
    errorContainer = Color(0xFFFFDAD6),
    onErrorContainer = Color(0xFF5F0808),
    outline = Color(0xFF5C6F84),
    outlineVariant = Color(0xFFAEBDD1),
    inverseSurface = Color(0xFF24303E),
    inverseOnSurface = Color(0xFFEDF2F9),
    scrim = Color.Black,
)

/**
 * The In person and Online lines of the attendance graphs, beside the Total in the text colour. Chosen to stay
 * apart for colour-blind readers too, and drawn with a dash and a marker of their own.
 */
internal val ChartInPersonLight = Color(0xFF0A7D5C)
internal val ChartInPersonDark = Color(0xFF1FB397)
internal val ChartOnlineLight = Color(0xFF7A3FD0)
internal val ChartOnlineDark = Color(0xFF9887EF)

internal val DarkColors = darkColorScheme(
    primary = Color(0xFF9CCCF8),
    onPrimary = Color(0xFF062E4E),
    primaryContainer = Color(0xFF0D3B60),
    onPrimaryContainer = Color(0xFFD6E9FC),
    inversePrimary = Color(0xFF0E4C8A),
    secondary = Color(0xFFAFC9E0),
    onSecondary = Color(0xFF1B3247),
    secondaryContainer = Color(0xFF283D51),
    onSecondaryContainer = Color(0xFFD6E4F2),
    tertiary = Color(0xFFEFC15E),
    onTertiary = Color(0xFF3F2D00),
    tertiaryContainer = Color(0xFF4F3A00),
    onTertiaryContainer = Color(0xFFFFDF9E),
    background = Color(0xFF0B1420),
    onBackground = Color(0xFFE4EBF4),
    surface = Color(0xFF121C29),
    onSurface = Color(0xFFE4EBF4),
    surfaceVariant = Color(0xFF2E4053),
    onSurfaceVariant = Color(0xFFD5DFEC),
    surfaceTint = Color(0xFF9CCCF8),
    surfaceDim = Color(0xFF0B1420),
    surfaceBright = Color(0xFF394759),
    surfaceContainerLowest = Color(0xFF081019),
    surfaceContainerLow = Color(0xFF16202E),
    surfaceContainer = Color(0xFF1A2534),
    surfaceContainerHigh = Color(0xFF22303F),
    surfaceContainerHighest = Color(0xFF2E4053),
    error = Color(0xFFFFB4AB),
    onError = Color(0xFF690005),
    errorContainer = Color(0xFF8C1D18),
    onErrorContainer = Color(0xFFFFDAD6),
    outline = Color(0xFF8FA3B8),
    outlineVariant = Color(0xFF3E5063),
    inverseSurface = Color(0xFFE4EBF4),
    inverseOnSurface = Color(0xFF24303E),
    scrim = Color.Black,
)

/**
 * The navy header of the Overview, the same deep blue in both themes: in the dark one `primary`
 * is the pale blue that text and icons have there.
 */
internal val ColorScheme.overviewHeader: Color
    get() = if (isDark) primaryContainer else primary

/** All text and icons on [overviewHeader], never see-through or paler. */
internal val ColorScheme.onOverviewHeader: Color
    get() = if (isDark) onPrimaryContainer else onPrimary

/** A note that stands on [overviewHeader], a shade darker than it; its words are [onOverviewHeader]. */
internal val ColorScheme.overviewHeaderInset: Color
    get() = Color.Black.copy(alpha = 0.25f).compositeOver(overviewHeader)

private val ColorScheme.isDark: Boolean
    get() = background.luminance() < 0.5f

package za.org.congregationassistant.ui.theme

import androidx.compose.ui.unit.dp

/**
 * Spacing and component metrics on a 4dp grid. Screens should use these
 * instead of literal dp values so padding, spacing, and touch targets stay
 * consistent across the app.
 */
internal object Dimens {
    val spaceXs = 4.dp
    val spaceSm = 8.dp
    val spaceMd = 12.dp
    val spaceLg = 16.dp
    val spaceXl = 24.dp
    val spaceXxl = 32.dp

    /** Horizontal padding for screen-level content. */
    val screenPadding = 16.dp

    /** Vertical padding for screen-level list content. */
    val screenPaddingVertical = 16.dp

    /** Inner padding for standard cards and panels. */
    val cardPadding = 16.dp

    /** Inner padding for hero/summary cards. */
    val cardPaddingLarge = 20.dp

    /** Vertical gap between elements inside a card. */
    val itemSpacing = 8.dp

    /** Gap between cards in a list. */
    val listSpacing = 16.dp

    /** Minimum touch target for inline/text actions. */
    val minTouchTarget = 48.dp

    /** Minimum height for standard buttons. */
    val buttonHeight = 56.dp

    /** Minimum height for selectable/toggleable rows. */
    val rowHeight = 64.dp

    /** Icon size inside status badges and buttons. */
    val badgeIconSize = 18.dp

    /** Size of in-button progress indicators. */
    val progressIndicatorSize = 18.dp
}

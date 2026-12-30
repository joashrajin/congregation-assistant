package za.org.congregationassistant.ui

import androidx.compose.foundation.layout.WindowInsets
import androidx.compose.runtime.Composable
import androidx.compose.runtime.remember
import androidx.compose.ui.platform.LocalDensity
import androidx.compose.ui.platform.LocalLayoutDirection
import androidx.compose.ui.text.TextStyle
import androidx.compose.ui.text.rememberTextMeasurer
import androidx.compose.ui.unit.Constraints
import androidx.compose.ui.unit.Density
import androidx.compose.ui.unit.dp
import kotlin.math.ceil
import kotlin.math.floor

/**
 * The smallest font scale bottom-bar labels shrink to when the user's own text size
 * doesn't fit: 12sp for the app's 15sp labels, the size Material itself gives
 * bottom-bar labels. A label that is still too wide at this size is cut short with
 * "…", but keeps its icon and full spoken name.
 */
internal const val MIN_NAVIGATION_LABEL_FONT_SCALE = 0.8f

/**
 * Material3's NavigationBar places its items this far apart and shares the rest of
 * the row equally between them (NavigationBarItemHorizontalPadding in Material3 1.4).
 * The label may use its item's whole width.
 */
private val NAVIGATION_ITEM_SPACING = 8.dp

/**
 * The largest font scale up to [userScale] at which [fits] holds: [userScale] itself,
 * or else the largest whole percentage, never below [minScale] (or [userScale], if that
 * is smaller). Whole percentages give a phone of a given width the same label size
 * whichever larger text size its user picked. [fits] must stay false once it turns
 * false as the scale grows, which holds for text width.
 */
internal fun largestFittingFontScale(
    userScale: Float,
    minScale: Float = MIN_NAVIGATION_LABEL_FONT_SCALE,
    fits: (Float) -> Boolean,
): Float {
    if (fits(userScale)) return userScale
    val smallest = minOf(userScale, minScale)
    if (!fits(smallest)) return smallest
    // Whole percentages between smallest, which fits, and userScale, which doesn't.
    var largest = smallest
    var fittingPercent = floor(smallest * 100).toInt()
    var tooLargePercent = ceil(userScale * 100).toInt()
    while (tooLargePercent - fittingPercent > 1) {
        val middle = (fittingPercent + tooLargePercent) / 2
        if (fits(middle / 100f)) {
            fittingPercent = middle
            largest = middle / 100f
        } else {
            tooLargePercent = middle
        }
    }
    return largest
}

/**
 * The density to draw every bottom-bar label with, so all of them share one size:
 * the user's own text size when the widest of [labels] fits its item, otherwise
 * the largest smaller size at which it does (see [largestFittingFontScale]).
 *
 * [barWidth] is the whole bar in pixels; [windowInsets] are the insets the bar pads
 * its items by. Items get an equal share of what is left, so the narrowest is used.
 */
@Composable
internal fun rememberNavigationLabelDensity(
    labels: List<String>,
    style: TextStyle,
    barWidth: Int,
    windowInsets: WindowInsets,
): Density {
    val density = LocalDensity.current
    val layoutDirection = LocalLayoutDirection.current
    val textMeasurer = rememberTextMeasurer()
    val insetWidth = windowInsets.getLeft(density, layoutDirection) +
        windowInsets.getRight(density, layoutDirection)
    return remember(labels, style, barWidth, insetWidth, density, textMeasurer) {
        if (labels.isEmpty() || barWidth == Constraints.Infinity) return@remember density
        val spacing = with(density) { NAVIGATION_ITEM_SPACING.roundToPx() }
        val itemWidth = (barWidth - insetWidth - spacing * (labels.size - 1)) / labels.size
        // The user's own scale keeps the app's density, so labels that fit are drawn
        // exactly like the rest of the app's text.
        fun densityAt(fontScale: Float): Density =
            if (fontScale == density.fontScale) density else Density(density.density, fontScale)
        val fontScale = largestFittingFontScale(userScale = density.fontScale) { fontScale ->
            val labelDensity = densityAt(fontScale)
            labels.all { label ->
                textMeasurer.measure(
                    text = label,
                    style = style,
                    softWrap = false,
                    maxLines = 1,
                    density = labelDensity,
                ).size.width <= itemWidth
            }
        }
        densityAt(fontScale)
    }
}

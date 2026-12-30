package za.org.congregationassistant.ui.components

import androidx.compose.foundation.rememberScrollState
import androidx.compose.foundation.verticalScroll
import androidx.compose.material3.ExperimentalMaterial3Api
import androidx.compose.material3.Icon
import androidx.compose.material3.IconButton
import androidx.compose.material3.MaterialTheme
import androidx.compose.material3.RichTooltip
import androidx.compose.material3.Text
import androidx.compose.material3.TooltipAnchorPosition
import androidx.compose.material3.TooltipBox
import androidx.compose.material3.TooltipDefaults
import androidx.compose.material3.rememberTooltipState
import androidx.compose.runtime.Composable
import androidx.compose.runtime.remember
import androidx.compose.runtime.rememberCoroutineScope
import androidx.compose.ui.Modifier
import androidx.compose.ui.unit.IntOffset
import androidx.compose.ui.unit.IntRect
import androidx.compose.ui.unit.IntSize
import androidx.compose.ui.unit.LayoutDirection
import androidx.compose.ui.window.PopupPositionProvider
import kotlinx.coroutines.launch
import za.org.congregationassistant.ui.theme.AppIcons

/**
 * An ⓘ button that shows a short explanation on tap, so screens can keep
 * their wording brief. Tapping ⓘ again, tapping elsewhere, or Back closes it.
 */
@OptIn(ExperimentalMaterial3Api::class)
@Composable
internal fun InfoTip(
    text: String,
    topic: String,
    modifier: Modifier = Modifier,
) {
    val tooltipState = rememberTooltipState(isPersistent = true)
    val scope = rememberCoroutineScope()
    val materialPosition = TooltipDefaults.rememberTooltipPositionProvider(TooltipAnchorPosition.Above)
    TooltipBox(
        positionProvider = remember(materialPosition) { InfoTipPositionProvider(materialPosition) },
        tooltip = {
            RichTooltip {
                // Material cuts off what is taller than the screen, as a long text at a large size is.
                Text(
                    text,
                    style = MaterialTheme.typography.bodyMedium,
                    modifier = Modifier.verticalScroll(rememberScrollState()),
                )
            }
        },
        state = tooltipState,
        modifier = modifier,
        // Material 3 popups default to non-focusable, which lets a tap on ⓘ
        // both close the tooltip (as an outside tap) and reopen it (as a
        // click), and leaves Back to the screen. A focusable popup takes
        // those taps and Back itself.
        focusable = true,
    ) {
        IconButton(
            onClick = {
                if (tooltipState.isVisible) {
                    tooltipState.dismiss()
                } else {
                    scope.launch { tooltipState.show() }
                }
            },
        ) {
            Icon(
                imageVector = AppIcons.Info,
                contentDescription = "About $topic",
                tint = MaterialTheme.colorScheme.onSurfaceVariant,
            )
        }
    }
}

/**
 * Where the explanation sits: above (or below) ⓘ as Material places it, and
 * across the screen centred on ⓘ when it fits. An explanation too wide for
 * that is lined up with the button's own edge, so it keeps the screen margin
 * the button has. Material 3 1.5 alone slides it flush against the screen
 * edge, leaving no margin on that side to see or tap.
 *
 * Material places a tooltip caret only for its own provider type, so do not
 * give the tooltip a caretShape without revisiting this wrapper.
 */
internal class InfoTipPositionProvider(
    private val material: PopupPositionProvider,
) : PopupPositionProvider {
    override fun calculatePosition(
        anchorBounds: IntRect,
        windowSize: IntSize,
        layoutDirection: LayoutDirection,
        popupContentSize: IntSize,
    ): IntOffset {
        val y = material.calculatePosition(anchorBounds, windowSize, layoutDirection, popupContentSize).y
        val centred = anchorBounds.left + (anchorBounds.width - popupContentSize.width) / 2
        val x = when {
            centred < 0 -> anchorBounds.left
            centred + popupContentSize.width > windowSize.width -> anchorBounds.right - popupContentSize.width
            else -> centred
        }
        // Never off the screen, however wide the explanation is.
        return IntOffset(x.coerceIn(0, maxOf(0, windowSize.width - popupContentSize.width)), y)
    }
}

package za.org.congregationassistant.ui.components

import androidx.compose.ui.unit.IntOffset
import androidx.compose.ui.unit.IntRect
import androidx.compose.ui.unit.IntSize
import androidx.compose.ui.unit.LayoutDirection
import androidx.compose.ui.window.PopupPositionProvider
import org.junit.Assert.assertEquals
import org.junit.Test

/** Where an ⓘ explanation sits across the screen; Material chooses above or below. */
class InfoTipPositionProviderTest {
    /** As Material 3 1.5 places a wide tooltip: flush against the screen edge, 300px up. */
    private val material = object : PopupPositionProvider {
        override fun calculatePosition(
            anchorBounds: IntRect,
            windowSize: IntSize,
            layoutDirection: LayoutDirection,
            popupContentSize: IntSize,
        ): IntOffset = IntOffset(windowSize.width - popupContentSize.width, 300)
    }
    private val window = IntSize(1080, 2280)

    private fun position(anchor: IntRect, popupWidth: Int): IntOffset =
        InfoTipPositionProvider(material).calculatePosition(anchor, window, LayoutDirection.Ltr, IntSize(popupWidth, 400))

    @Test
    fun `a wide explanation beside the right edge ends at the button's edge, keeping the margin`() {
        // The reminders ⓘ on a 1080px phone at double text size.
        assertEquals(IntOffset(112, 300), position(IntRect(860, 1832, 992, 1964), popupWidth = 880))
    }

    @Test
    fun `a wide explanation beside the left edge starts at the button's edge`() {
        assertEquals(IntOffset(88, 300), position(IntRect(88, 1832, 220, 1964), popupWidth = 880))
    }

    @Test
    fun `an explanation that fits is centred on the button`() {
        assertEquals(IntOffset(340, 300), position(IntRect(474, 1832, 606, 1964), popupWidth = 400))
    }

    @Test
    fun `an explanation wider than the room beside the button stays on the screen`() {
        assertEquals(IntOffset(0, 300), position(IntRect(860, 1832, 992, 1964), popupWidth = 1040))
        assertEquals(IntOffset(40, 300), position(IntRect(88, 1832, 220, 1964), popupWidth = 1040))
        assertEquals(IntOffset(0, 300), position(IntRect(88, 1832, 220, 1964), popupWidth = 1200))
    }
}

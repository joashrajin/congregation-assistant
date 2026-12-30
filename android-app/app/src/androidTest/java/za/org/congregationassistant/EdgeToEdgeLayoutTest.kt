package za.org.congregationassistant

import android.graphics.Rect
import android.os.Build
import android.view.View
import androidx.activity.ComponentActivity
import androidx.activity.enableEdgeToEdge
import androidx.compose.foundation.layout.Box
import androidx.compose.foundation.layout.WindowInsets
import androidx.compose.foundation.layout.displayCutout
import androidx.compose.foundation.layout.fillMaxWidth
import androidx.compose.foundation.layout.height
import androidx.compose.foundation.layout.ime
import androidx.compose.foundation.layout.systemBars
import androidx.compose.foundation.layout.union
import androidx.compose.material3.AlertDialog
import androidx.compose.material3.MaterialTheme
import androidx.compose.material3.Text
import androidx.compose.runtime.SideEffect
import androidx.compose.runtime.getValue
import androidx.compose.runtime.mutableStateOf
import androidx.compose.runtime.setValue
import androidx.compose.ui.Modifier
import androidx.compose.ui.geometry.Rect as ComposeRect
import androidx.compose.ui.graphics.Color
import androidx.compose.ui.graphics.toArgb
import androidx.compose.ui.graphics.toPixelMap
import androidx.compose.ui.platform.LocalDensity
import androidx.compose.ui.platform.LocalLayoutDirection
import androidx.compose.ui.platform.LocalView
import androidx.compose.ui.platform.testTag
import androidx.compose.ui.test.SemanticsNodeInteraction
import androidx.compose.ui.test.captureToImage
import androidx.compose.ui.test.hasAnyAncestor
import androidx.compose.ui.test.hasClickAction
import androidx.compose.ui.test.hasContentDescription
import androidx.compose.ui.test.hasText
import androidx.compose.ui.test.junit4.v2.createAndroidComposeRule
import androidx.compose.ui.test.onNodeWithTag
import androidx.compose.ui.test.onRoot
import androidx.compose.ui.unit.dp
import androidx.compose.ui.window.DialogWindowProvider
import androidx.core.graphics.Insets
import androidx.core.view.DisplayCutoutCompat
import androidx.core.view.ViewCompat
import androidx.core.view.WindowCompat
import androidx.core.view.WindowInsetsCompat
import androidx.test.ext.junit.runners.AndroidJUnit4
import org.junit.Assert.assertEquals
import org.junit.Assert.assertFalse
import org.junit.Assert.assertTrue
import org.junit.Rule
import org.junit.Test
import org.junit.runner.RunWith
import za.org.congregationassistant.ui.AppTab
import za.org.congregationassistant.ui.screens.OverviewHeader
import za.org.congregationassistant.ui.screens.SecureDialogWindow
import za.org.congregationassistant.ui.screens.secureDialogProperties
import za.org.congregationassistant.ui.theme.CongregationAssistantTheme
import za.org.congregationassistant.ui.theme.overviewHeader

private const val SCREEN_TAG = "edge-to-edge-screen"
private const val BANNER_TAG = "edge-to-edge-banner"

/** System bar, cutout and keyboard insets in pixels, as Compose reports them. */
private data class SeenInsets(val left: Int, val top: Int, val right: Int, val keyboard: Int)

/**
 * The app draws behind the system bars (always on Android 15 and later, and
 * through enableEdgeToEdge on Android 10 to 14), so the connected frame has to
 * keep its own content clear of them. The emulators this runs on have no
 * cutout, put the navigation bar at the bottom and show no keyboard, so on
 * Android 11 and later the test gives the frame the insets of a phone held
 * sideways instead: status bar above, three-button navigation on the right, a
 * camera cutout on the left and an open keyboard below. androidx cannot hand
 * Compose a made-up cutout or keyboard before Android 11, so there the test
 * checks the frame against the emulator's own insets.
 *
 * The Overview is the one screen that runs on beside them: its navy goes from the title bar over
 * the banners into its header, from edge to edge, with the words clear of the same places and
 * Android's clock and icons white on it.
 */
@RunWith(AndroidJUnit4::class)
class EdgeToEdgeLayoutTest {
    @get:Rule
    val composeRule = createAndroidComposeRule<ComponentActivity>()

    @Test
    fun connectedFrame_keepsHeaderNavigationAndScreenClearOfSystemBarsCutoutAndKeyboard() {
        lateinit var composeView: View
        var seen: SeenInsets? = null
        var navy = Color.Unspecified
        var dialogView: View? = null
        var tab by mutableStateOf(AppTab.ATTENDANCE)
        var asking by mutableStateOf(false)
        composeRule.runOnUiThread { composeRule.activity.enableEdgeToEdge() }
        composeRule.setContent {
            composeView = LocalView.current
            val density = LocalDensity.current
            val direction = LocalLayoutDirection.current
            val bars = WindowInsets.systemBars.union(WindowInsets.displayCutout)
            val current = SeenInsets(
                left = bars.getLeft(density, direction),
                top = bars.getTop(density),
                right = bars.getRight(density, direction),
                keyboard = WindowInsets.ime.getBottom(density),
            )
            SideEffect { seen = current }
            CongregationAssistantTheme(darkTheme = false) {
                navy = MaterialTheme.colorScheme.overviewHeader
                val onOverview = tab == AppTab.ASSIGNMENTS
                ConnectedScaffold(
                    sideToSide = onOverview,
                    topBar = {
                        ConnectedAppHeader(
                            congregationName = "Riverside North Congregation",
                            tab = tab,
                            onRefresh = {},
                        )
                    },
                    bottomBar = {
                        AppNavigationBar(
                            tabs = AppTab.entries,
                            selectedTab = tab,
                            onSelect = {},
                        )
                    },
                ) {
                    if (onOverview) {
                        AboveScreen(navy = true) {
                            Text("Saved.", color = Color.White, modifier = Modifier.height(48.dp).testTag(BANNER_TAG))
                        }
                        OverviewHeader(eyebrow = "Your next part", title = "Bible Reading", lines = emptyList())
                    }
                    Box(modifier = Modifier.weight(1f).fillMaxWidth().testTag(SCREEN_TAG))
                }
                if (asking) {
                    AlertDialog(
                        onDismissRequest = {},
                        properties = secureDialogProperties(),
                        title = {
                            SecureDialogWindow()
                            dialogView = LocalView.current
                            Text("Give this part to someone else?")
                        },
                        confirmButton = {},
                    )
                }
            }
        }
        composeRule.waitForIdle()

        fun holdSideways() {
            if (Build.VERSION.SDK_INT < Build.VERSION_CODES.R) return
            val sideways = SeenInsets(left = 120, top = 70, right = 130, keyboard = 800)
            val insets = WindowInsetsCompat.Builder()
                .setInsets(WindowInsetsCompat.Type.statusBars(), Insets.of(0, sideways.top, 0, 0))
                .setInsets(
                    WindowInsetsCompat.Type.navigationBars(),
                    Insets.of(0, 0, sideways.right, 0),
                )
                .setInsets(
                    WindowInsetsCompat.Type.displayCutout(),
                    Insets.of(sideways.left, 0, 0, 0),
                )
                .setDisplayCutout(
                    DisplayCutoutCompat(
                        Rect(sideways.left, 0, 0, 0),
                        listOf(Rect(0, 400, sideways.left, 520)),
                    ),
                )
                .setInsets(WindowInsetsCompat.Type.ime(), Insets.of(0, 0, 0, sideways.keyboard))
                .setVisible(WindowInsetsCompat.Type.ime(), true)
                .build()
            composeRule.runOnUiThread { ViewCompat.dispatchApplyWindowInsets(composeView, insets) }
            composeRule.waitForIdle()
            assertEquals("Compose must see the sideways insets", sideways, seen)
        }
        holdSideways()
        val insets = requireNotNull(seen)

        val root = composeRule.onRoot().fetchSemanticsNode().boundsInRoot
        val left = root.left + insets.left
        val right = root.right - insets.right

        // The header's name and refresh button sit below the status bar and
        // between the cutout and the navigation buttons.
        val section = boundsOf(composeRule.onNode(hasText("Attendance"), useUnmergedTree = true))
        val refresh = boundsOf(
            composeRule.onNode(hasContentDescription("Refresh attendance") and hasClickAction()),
        )
        listOf("header name" to section, "refresh button" to refresh).forEach { (name, bounds) ->
            assertTrue("$name $bounds must sit below the status bar", bounds.top >= root.top + insets.top)
            assertTrue("$name $bounds must clear the cutout at $left", bounds.left >= left)
            assertTrue("$name $bounds must clear the navigation bar at $right", bounds.right <= right)
        }

        // So do the bottom bar's first and last items.
        listOf("Overview", "More").forEach { label ->
            val item = boundsOf(composeRule.onNode(hasText(label), useUnmergedTree = true))
            assertTrue("$label $item must clear the cutout at $left", item.left >= left)
            assertTrue("$label $item must clear the navigation bar at $right", item.right <= right)
        }

        // The screen ends where the keyboard begins, so a focused field can
        // scroll into view above it while the header stays in place.
        val screen = boundsOf(composeRule.onNodeWithTag(SCREEN_TAG))
        assertTrue(
            "screen $screen must end at the keyboard, ${root.bottom - insets.keyboard}",
            screen.bottom <= root.bottom - insets.keyboard + 1f,
        )
        assertTrue("screen $screen must start below the header", screen.top >= section.bottom)

        // The Overview: one navy surface from edge to edge, the words clear of the same places
        // and under the title.
        val window = composeRule.activity.window
        val icons = composeRule.runOnIdle { WindowCompat.getInsetsController(window, window.decorView) }
        val darkIcons = composeRule.runOnIdle { icons.isAppearanceLightStatusBars }
        tab = AppTab.ASSIGNMENTS
        composeRule.waitForIdle()
        // Android 12 answers the change of its icons with the emulator's own insets.
        holdSideways()
        val title = boundsOf(composeRule.onNode(hasText("Overview") and !hasClickAction() and !hasAnyAncestor(hasClickAction()), useUnmergedTree = true))
        val banner = boundsOf(composeRule.onNodeWithTag(BANNER_TAG))
        val eyebrow = boundsOf(composeRule.onNode(hasText("Your next part"), useUnmergedTree = true))
        val pixels = composeRule.onRoot().captureToImage().toPixelMap()
        listOf("title" to title, "banner" to banner, "header" to eyebrow).forEach { (name, bounds) ->
            listOf(2, pixels.width - 3).forEach { x ->
                assertEquals("The $name is not navy at $x", navy.toArgb(), pixels[x, bounds.center.y.toInt()].toArgb())
            }
            assertTrue("$name $bounds must clear the cutout at $left", bounds.left >= left)
        }
        assertEquals("The header's words must start where the title does", title.left, eyebrow.left, 1f)

        // Android's icons are white there, also after the phone is turned from one side onto the
        // other, which MainActivity's enableEdgeToEdge answers with the theme's colour ...
        fun turnAround() = composeRule.runOnIdle {
            window.decorView.dispatchConfigurationChanged(composeRule.activity.resources.configuration)
        }
        composeRule.runOnIdle { assertFalse("The icons must be white on navy", icons.isAppearanceLightStatusBars) }
        turnAround()
        composeRule.runOnIdle { assertFalse("The icons must stay white after a turn", icons.isAppearanceLightStatusBars) }
        // ... and over a dialog, whose window has icons of its own.
        asking = true
        composeRule.runOnIdle {
            var provider: Any? = dialogView
            while (provider != null && provider !is DialogWindowProvider) provider = (provider as? View)?.parent
            val dialog = (provider as DialogWindowProvider).window
            assertFalse(
                "The icons must stay white over a dialog",
                WindowCompat.getInsetsController(dialog, dialog.decorView).isAppearanceLightStatusBars,
            )
        }
        asking = false

        // Another screen has them as before.
        tab = AppTab.ATTENDANCE
        composeRule.waitForIdle()
        composeRule.runOnIdle {
            assertEquals(darkIcons, icons.isAppearanceLightStatusBars)
            // White against the theme there, a turn gives them back: what the Overview has to stand up to.
            icons.isAppearanceLightStatusBars = !darkIcons
        }
        turnAround()
        composeRule.runOnIdle { assertEquals(darkIcons, icons.isAppearanceLightStatusBars) }
    }

    private fun boundsOf(node: SemanticsNodeInteraction): ComposeRect =
        node.fetchSemanticsNode().boundsInRoot
}

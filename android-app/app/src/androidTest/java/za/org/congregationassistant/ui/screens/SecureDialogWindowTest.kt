package za.org.congregationassistant.ui.screens

import android.os.SystemClock
import android.view.InputDevice
import android.view.MotionEvent
import android.view.View
import android.view.Window
import android.view.WindowManager
import androidx.activity.ComponentActivity
import androidx.compose.material3.AlertDialog
import androidx.compose.material3.Surface
import androidx.compose.material3.Text
import androidx.compose.material3.TextButton
import androidx.compose.runtime.getValue
import androidx.compose.runtime.mutableStateOf
import androidx.compose.runtime.setValue
import androidx.compose.ui.Modifier
import androidx.compose.ui.geometry.Offset
import androidx.compose.ui.platform.LocalView
import androidx.compose.ui.platform.testTag
import androidx.compose.ui.test.junit4.v2.createAndroidComposeRule
import androidx.compose.ui.test.onNodeWithTag
import androidx.compose.ui.window.DialogWindowProvider
import androidx.test.ext.junit.runners.AndroidJUnit4
import org.junit.Assert.assertEquals
import org.junit.Assert.assertNotSame
import org.junit.Assert.assertSame
import org.junit.Assert.assertTrue
import org.junit.Rule
import org.junit.Test
import org.junit.runner.RunWith

/**
 * A dialog is its own window, so the Activity's check for touches made under
 * another app's window does not cover it. These run the dialog's own check with
 * touches marked the way Android marks them.
 */
@RunWith(AndroidJUnit4::class)
class SecureDialogWindowTest {
    @get:Rule
    val composeRule = createAndroidComposeRule<ComponentActivity>()

    @Test
    fun dialog_dropsTouchesMadeWhileAnotherAppCoversIt() {
        var presses = 0
        var dialogView: View? = null
        composeRule.setContent {
            AlertDialog(
                onDismissRequest = {},
                properties = secureDialogProperties(),
                title = {
                    SecureDialogWindow()
                    dialogView = LocalView.current
                    Text("Remove this phone?")
                },
                confirmButton = {
                    TextButton(onClick = { presses++ }, modifier = Modifier.testTag(CONFIRM_TAG)) {
                        Text("Remove")
                    }
                },
            )
        }
        val window = composeRule.runOnIdle { checkNotNull(dialogView).rootView }

        tap(window, MotionEvent.FLAG_WINDOW_IS_PARTIALLY_OBSCURED)
        composeRule.runOnIdle { assertEquals("A partly covered tap must not press the button.", 0, presses) }

        tap(window, MotionEvent.FLAG_WINDOW_IS_OBSCURED)
        composeRule.runOnIdle { assertEquals("A fully covered tap must not press the button.", 0, presses) }

        // The same tap with nothing over the dialog does press it, so the taps above landed on the button.
        tap(window, 0)
        composeRule.runOnIdle { assertEquals(1, presses) }
    }

    @Test
    fun dialog_handsTheWindowBackWhenItsCheckLeaves() {
        var checking by mutableStateOf(true)
        var dialogView: View? = null
        composeRule.setContent {
            AlertDialog(
                onDismissRequest = {},
                properties = secureDialogProperties(),
                title = {
                    if (checking) SecureDialogWindow()
                    dialogView = LocalView.current
                    Text("Remove this phone?")
                },
                confirmButton = { TextButton(onClick = {}) { Text("Remove") } },
            )
        }
        val dialogWindow = composeRule.runOnIdle { dialogWindowOf(checkNotNull(dialogView)) }
        val blocker = composeRule.runOnIdle { dialogWindow.callback }
        assertTrue(blocker is ObscuredTouchBlocker)
        val original = (blocker as ObscuredTouchBlocker).wrapped
        assertNotSame(blocker, original)

        checking = false

        composeRule.runOnIdle { assertSame(original, dialogWindow.callback) }
    }

    @Test
    fun dialog_countsAsOpenUntilItCloses() {
        // Android's notification dialog waits while any of the app's dialogs is open,
        // including ones a screen keeps to itself, such as Settings' open-source notices.
        var showing by mutableStateOf(true)
        val before = composeRule.runOnIdle { OpenAppDialogs.count }
        composeRule.setContent {
            if (showing) {
                AlertDialog(
                    onDismissRequest = {},
                    properties = secureDialogProperties(),
                    title = {
                        SecureDialogWindow()
                        Text("Open-source notices")
                    },
                    confirmButton = { TextButton(onClick = {}) { Text("Close") } },
                )
            }
        }
        composeRule.runOnIdle { assertEquals(before + 1, OpenAppDialogs.count) }

        showing = false

        composeRule.runOnIdle { assertEquals(before, OpenAppDialogs.count) }
    }

    @Test
    fun formDialog_neverSlidesForTheKeyboard() {
        // A dialog that fits the system windows leaves the keyboard to Android, which slid
        // the whole Add public talk dialog up and down as someone typed. A form dialog's
        // window never moves for the keyboard and is as tall as the screen; the dialog
        // keeps itself above the keyboard instead. Compose sets the keyboard mode again
        // whenever the dialog changes, so a change can't undo it.
        var typed by mutableStateOf(false)
        var dialogView: View? = null
        composeRule.setContent {
            FormAlertDialog(
                onDismissRequest = {},
                dismissOnClickOutside = !typed,
                title = {
                    dialogView = LocalView.current
                    Text("Add public talk")
                },
                text = { ScrollingDialogBody(problem = null) { Text("Talk number") } },
                confirmButton = { TextButton(onClick = {}) { Text("Add talk") } },
            )
        }
        val dialogWindow = composeRule.runOnIdle { dialogWindowOf(checkNotNull(dialogView)) }
        val adjust = { dialogWindow.attributes.softInputMode and WindowManager.LayoutParams.SOFT_INPUT_MASK_ADJUST }
        // As tall as the screen, so the part under the keyboard never depends on the dialog's own size.
        val height = { dialogWindow.attributes.height }
        composeRule.runOnIdle {
            assertEquals(FORM_DIALOG_KEYBOARD_MODE, adjust())
            assertEquals(WindowManager.LayoutParams.MATCH_PARENT, height())
        }

        typed = true

        composeRule.runOnIdle {
            assertEquals(FORM_DIALOG_KEYBOARD_MODE, adjust())
            assertEquals(WindowManager.LayoutParams.MATCH_PARENT, height())
        }
    }

    @Test
    fun plainFormDialog_neverSlidesForTheKeyboardAtEitherWidth() {
        // The form dialogs built on a plain Dialog (Add publisher, the territory requests,
        // Away dates) get FormAlertDialog's window: never moved for the keyboard and as tall
        // as the screen. It keeps the width Compose gave it: as wide as the dialog, or as wide
        // as the screen for Away dates. Changing the width or the dialog doesn't undo any of it.
        var wide by mutableStateOf(false)
        var typed by mutableStateOf(false)
        var dialogView: View? = null
        composeRule.setContent {
            FormDialog(onDismissRequest = {}, usePlatformDefaultWidth = !wide, dismissOnClickOutside = !typed) {
                dialogView = LocalView.current
                Surface { Text(if (typed) "Add publisher (typed)" else "Add publisher") }
            }
        }
        for (screenWide in listOf(false, true)) {
            val before = composeRule.runOnIdle { dialogView }
            composeRule.runOnIdle {
                wide = screenWide
                typed = false
            }
            // A new width makes a new window: check that one, not the one going away.
            if (screenWide) composeRule.waitUntil(5_000) { composeRule.runOnUiThread { dialogView } !== before }
            val dialogWindow = composeRule.runOnIdle { dialogWindowOf(checkNotNull(dialogView)) }
            val width = if (screenWide) WindowManager.LayoutParams.MATCH_PARENT else WindowManager.LayoutParams.WRAP_CONTENT
            val check = {
                val attributes = dialogWindow.attributes
                assertEquals(FORM_DIALOG_KEYBOARD_MODE, attributes.softInputMode and WindowManager.LayoutParams.SOFT_INPUT_MASK_ADJUST)
                assertEquals(WindowManager.LayoutParams.MATCH_PARENT, attributes.height)
                assertEquals(width, attributes.width)
            }
            composeRule.runOnIdle(check)

            composeRule.runOnIdle { typed = true }

            composeRule.runOnIdle(check)
        }
    }

    private fun dialogWindowOf(view: View): Window {
        var current: Any? = view
        while (current != null && current !is DialogWindowProvider) {
            current = (current as? View)?.parent
        }
        return checkNotNull(current as? DialogWindowProvider) { "The view is not inside a dialog." }.window
    }

    /** One finger tap in the middle of the confirm button, sent to the dialog window as Android would. */
    private fun tap(window: View, flags: Int) {
        val button = composeRule.onNodeWithTag(CONFIRM_TAG).fetchSemanticsNode()
        val middle = button.positionInWindow + Offset(button.size.width / 2f, button.size.height / 2f)
        val downAt = SystemClock.uptimeMillis()
        send(window, downAt, downAt, MotionEvent.ACTION_DOWN, middle, flags)
        composeRule.waitForIdle()
        send(window, downAt, downAt + 40, MotionEvent.ACTION_UP, middle, flags)
        composeRule.waitForIdle()
    }

    private fun send(window: View, downAt: Long, at: Long, action: Int, position: Offset, flags: Int) {
        val pointer = MotionEvent.PointerProperties().apply {
            id = 0
            toolType = MotionEvent.TOOL_TYPE_FINGER
        }
        val place = MotionEvent.PointerCoords().apply {
            x = position.x
            y = position.y
            pressure = 1f
            size = 1f
        }
        val event = MotionEvent.obtain(
            downAt, at, action, 1, arrayOf(pointer), arrayOf(place),
            0, 0, 1f, 1f, 0, 0, InputDevice.SOURCE_TOUCHSCREEN, flags,
        )
        try {
            assertEquals("The test event must carry the overlay marks.", flags, event.flags and OVERLAY_MARKS)
            composeRule.runOnUiThread { window.dispatchTouchEvent(event) }
        } finally {
            event.recycle()
        }
    }

    private companion object {
        const val CONFIRM_TAG = "secure-dialog-confirm"

        /** Never "pan": resized before Android 12, untouched from then on. */
        @Suppress("DEPRECATION")
        val FORM_DIALOG_KEYBOARD_MODE = if (android.os.Build.VERSION.SDK_INT >= android.os.Build.VERSION_CODES.S) {
            WindowManager.LayoutParams.SOFT_INPUT_ADJUST_NOTHING
        } else {
            WindowManager.LayoutParams.SOFT_INPUT_ADJUST_RESIZE
        }
        const val OVERLAY_MARKS =
            MotionEvent.FLAG_WINDOW_IS_OBSCURED or MotionEvent.FLAG_WINDOW_IS_PARTIALLY_OBSCURED
    }
}

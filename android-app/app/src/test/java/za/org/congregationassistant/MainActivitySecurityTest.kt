package za.org.congregationassistant

import android.view.MotionEvent
import org.junit.Assert.assertFalse
import org.junit.Assert.assertEquals
import org.junit.Assert.assertTrue
import org.junit.Test
import androidx.compose.ui.window.SecureFlagPolicy
import za.org.congregationassistant.ui.appDialogOpen
import za.org.congregationassistant.ui.screens.secureDialogProperties

class MainActivitySecurityTest {
    @Test
    fun `dialogs allow screenshots`() {
        assertEquals(
            SecureFlagPolicy.SecureOff,
            secureDialogProperties().securePolicy,
        )
        assertEquals(
            SecureFlagPolicy.SecureOff,
            secureDialogProperties(usePlatformDefaultWidth = false).securePolicy,
        )
    }

    @Test
    fun `no screen sets the secure window flag`() {
        for ((name, code) in appSources()) {
            assertFalse("$name must not block screenshots.", "FLAG_SECURE" in code)
        }
    }

    @Test
    fun `fully obscured touches are always rejected`() {
        assertTrue(
            isObscuredTouch(
                flags = MotionEvent.FLAG_WINDOW_IS_OBSCURED,
                supportsPartialObscuring = false,
            ),
        )
    }

    @Test
    fun `partially obscured touches are rejected on supported Android versions`() {
        assertTrue(
            isObscuredTouch(
                flags = MotionEvent.FLAG_WINDOW_IS_PARTIALLY_OBSCURED,
                supportsPartialObscuring = true,
            ),
        )
        assertFalse(
            isObscuredTouch(
                flags = MotionEvent.FLAG_WINDOW_IS_PARTIALLY_OBSCURED,
                supportsPartialObscuring = false,
            ),
        )
    }

    @Test
    fun `ordinary touches remain available`() {
        assertFalse(isObscuredTouch(flags = 0, supportsPartialObscuring = true))
    }

    @Test
    fun `connectLinkFrom requires a host boundary after connect`() {
        val valid = "congregation-assistant://connect?s=https%3A%2F%2Fexample.test&c=ABC"
        assertEquals(valid, connectLinkFrom("android.intent.action.VIEW", valid))
        assertEquals(
            "congregation-assistant://connect#c=ABC",
            connectLinkFrom("android.intent.action.VIEW", "congregation-assistant://connect#c=ABC"),
        )
        assertEquals(
            null,
            connectLinkFrom("android.intent.action.VIEW", "congregation-assistant://connect-evil.test?c=ABC"),
        )
        assertEquals(
            null,
            connectLinkFrom("android.intent.action.VIEW", "congregation-assistant://connect2?c=ABC"),
        )
    }

    @Test
    fun `notificationDestinationFrom ignores history launches`() {
        assertEquals(
            za.org.congregationassistant.notifications.ParticipantNotificationDestination.TODAY,
            notificationDestinationFrom(
                data = za.org.congregationassistant.notifications.ParticipantNotificationDeepLink.TODAY_URI,
                flags = 0,
            ),
        )
        assertEquals(
            null,
            notificationDestinationFrom(
                data = za.org.congregationassistant.notifications.ParticipantNotificationDeepLink.TODAY_URI,
                flags = android.content.Intent.FLAG_ACTIVITY_LAUNCHED_FROM_HISTORY,
            ),
        )
    }

    @Test
    fun `only an updated app that System UI starts again counts as handed back`() {
        // What Android 17 sent when the app was updated in the background and opened from Recents.
        val afterUpdate = android.content.Intent.FLAG_ACTIVITY_NEW_TASK or android.content.Intent.FLAG_ACTIVITY_CLEAR_TASK
        assertTrue(isReplayedAfterUpdate(afterUpdate, "com.android.systemui"))
        // Another app's link on a cleared task, and a start whose sender is not known, are taps.
        assertFalse(isReplayedAfterUpdate(afterUpdate, "com.android.chrome"))
        assertFalse(isReplayedAfterUpdate(afterUpdate, null))
        // So is anything on an ordinary task, such as a tap in the notification shade.
        assertFalse(isReplayedAfterUpdate(android.content.Intent.FLAG_ACTIVITY_NEW_TASK, "com.android.systemui"))
        assertFalse(isReplayedAfterUpdate(0, "com.android.systemui"))
    }

    @Test
    fun `nothing the app opens itself with asks for a cleared task`() {
        // isReplayedAfterUpdate would take such a notification for one an update handed back.
        val asking = appSources().filterValues { "CLEAR_TASK" in it }.keys
        assertEquals(setOf("MainActivity.kt"), asking)
    }

    @Test
    fun `own outline suggestion dialog counts as an open app dialog`() {
        assertFalse(za.org.congregationassistant.ui.AppUiState().appDialogOpen())
        assertTrue(
            za.org.congregationassistant.ui.AppUiState(
                ownOutlineSuggestion = za.org.congregationassistant.ui.OwnOutlineSuggestionUiState(),
            ).appDialogOpen(),
        )
    }

    @Test
    fun `every dialog in the app applies the secure dialog helper`() {
        var dialogs = 0
        for ((name, code) in appSources()) {
            val starts = DIALOG_CALL.findAll(code).map { it.range.first }.toList()
            dialogs += starts.size
            starts.forEachIndexed { index, start ->
                val end = starts.getOrElse(index + 1) { code.length }
                assertTrue(
                    "Dialog ${index + 1} in $name must call SecureDialogWindow() inside its content.",
                    HELPER_CALL.containsMatchIn(code.substring(start, end)),
                )
            }
            assertEquals(
                "$name must call SecureDialogWindow() once per dialog.",
                starts.size,
                HELPER_CALL.findAll(code).count(),
            )
        }
        // The scan found the app's dialogs, so it is reading the real sources.
        assertTrue("Only $dialogs dialogs were found.", dialogs >= 20)
    }

    @Test
    fun `only the two known popups open a window without the dialog checks`() {
        // A menu or tooltip is its own window too, and nothing filters covered touches on it.
        // These two show a week filter and help text. A new one must not hold a sensitive action.
        val popups = appSources()
            .mapValues { (_, code) -> POPUP_CALL.findAll(code).count() }
            .filterValues { it > 0 }
        assertEquals(
            mapOf("ui/components/InfoTip.kt" to 1, "ui/screens/ScheduleWeekFilter.kt" to 1),
            popups,
        )
    }

    /**
     * Every main Kotlin file, by path, with imports and comment lines left out. The helper's own
     * file is read too: its form dialogs call the helper for the screens that use them.
     */
    private fun appSources(): Map<String, String> {
        val root = java.io.File(System.getProperty("user.dir"), "src/main/java/za/org/congregationassistant")
        val sources = root.walkTopDown()
            .filter { it.isFile && it.extension == "kt" }
            .associate { file ->
                file.relativeTo(root).invariantSeparatorsPath to file.readLines()
                    .filterNot { line ->
                        val text = line.trimStart()
                        text.startsWith("import ") || text.startsWith("//") || text.startsWith("*") || text.startsWith("/*")
                    }
                    .joinToString("\n")
            }
        assertTrue("No app sources were found under $root.", sources.size > 20)
        return sources
    }

    private companion object {
        val DIALOG_CALL = Regex(
            """\b(AlertDialog|BasicAlertDialog|Dialog|DatePickerDialog|TimePickerDialog|ModalBottomSheet)\(""",
        )
        /** A call of the helper, not its definition. */
        val HELPER_CALL = Regex("""(?<!fun )\bSecureDialogWindow\(\)""")
        val POPUP_CALL = Regex(
            """\b(Popup|DropdownMenu|DropdownMenuPopup|ExposedDropdownMenu|ExposedDropdownMenuBox|TooltipBox)\(""",
        )
    }
}

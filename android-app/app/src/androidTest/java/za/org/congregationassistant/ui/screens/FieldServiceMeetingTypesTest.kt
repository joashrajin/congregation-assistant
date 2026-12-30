package za.org.congregationassistant.ui.screens

import android.view.WindowManager
import android.view.inspector.WindowInspector
import androidx.activity.ComponentActivity
import androidx.compose.runtime.getValue
import androidx.compose.runtime.mutableStateOf
import androidx.compose.runtime.remember
import androidx.compose.runtime.setValue
import androidx.compose.ui.test.SemanticsNodeInteraction
import androidx.compose.ui.test.assertCountEquals
import androidx.compose.ui.test.assertIsDisplayed
import androidx.compose.ui.test.assertIsNotSelected
import androidx.compose.ui.test.assertIsSelected
import androidx.compose.ui.test.assertTextEquals
import androidx.compose.ui.test.hasAnyAncestor
import androidx.compose.ui.test.hasSetTextAction
import androidx.compose.ui.test.hasTestTag
import androidx.compose.ui.test.hasText
import androidx.compose.ui.test.junit4.StateRestorationTester
import androidx.compose.ui.test.junit4.v2.createAndroidComposeRule
import androidx.compose.ui.test.onAllNodesWithText
import androidx.compose.ui.test.onNodeWithTag
import androidx.compose.ui.test.onNodeWithText
import androidx.compose.ui.test.performClick
import androidx.compose.ui.test.performScrollTo
import androidx.compose.ui.test.performTextInput
import androidx.compose.ui.test.performTextReplacement
import androidx.test.espresso.Espresso
import androidx.test.ext.junit.runners.AndroidJUnit4
import org.junit.Assert.assertEquals
import org.junit.Assert.assertTrue
import org.junit.Rule
import org.junit.Test
import org.junit.runner.RunWith
import za.org.congregationassistant.data.Appointment
import za.org.congregationassistant.data.Clearable
import za.org.congregationassistant.data.FieldServiceArrangement
import za.org.congregationassistant.data.FieldServiceArrangementSave
import za.org.congregationassistant.data.FieldServiceConductorCandidate
import za.org.congregationassistant.data.FieldServiceMeetingGroup
import za.org.congregationassistant.data.FieldServiceMeetingType
import za.org.congregationassistant.data.FieldServiceMeetingsBundle
import za.org.congregationassistant.data.FieldServiceRepeat
import za.org.congregationassistant.ui.FieldServiceMeetingDialog
import za.org.congregationassistant.ui.FieldServiceMeetingsUiState
import za.org.congregationassistant.ui.theme.CongregationAssistantTheme

/**
 * More > Field service meetings with meeting types, monthly meetings, the schedule PDF and the
 * start time entered without a ":" (plugin 0.1.219).
 */
@RunWith(AndroidJUnit4::class)
class FieldServiceMeetingTypesTest {
    @get:Rule
    val composeRule = createAndroidComposeRule<ComponentActivity>()

    /** No meeting yet: one group, three brothers who can conduct. */
    private val bundle = FieldServiceMeetingsBundle(
        today = "2030-01-09",
        from = "2030-01-09",
        to = "2030-02-19",
        canManageAllGroups = false,
        groups = listOf(FieldServiceMeetingGroup(1, "Group 1")),
        arrangements = emptyList(),
        meetings = emptyList(),
        candidates = listOf(
            FieldServiceConductorCandidate("elder-1", "Alan Elder", 1, Appointment.ELDER),
            FieldServiceConductorCandidate("servant-2", "Ben Servant", 1, Appointment.MINISTERIAL_SERVANT),
            FieldServiceConductorCandidate("elder-3", "Carl Elder", 2, Appointment.ELDER),
        ),
    )

    private val saves = mutableListOf<FieldServiceArrangementSave>()
    private val exports = mutableListOf<Triple<Int, Int, Int>>()
    private var state by mutableStateOf(FieldServiceMeetingsUiState())

    /** The screen, and in its place the dialog it opens (the app shows the dialog over the screen). */
    private fun show(start: FieldServiceMeetingsUiState) {
        state = start
        composeRule.setContent {
            CongregationAssistantTheme(darkTheme = false) {
                if (state.dialog == null) {
                    FieldServiceMeetingsScreen(state = state, onRefresh = {}, onOpen = { state = state.copy(dialog = it) })
                } else {
                    FieldServiceMeetingDialogs(
                        state = state,
                        onDismiss = { state = state.copy(dialog = null) },
                        onSaveArrangement = { _, save -> saves += save },
                        onRetireArrangement = {},
                        onSaveDate = { _, _ -> },
                        onConfirmDate = { _, _ -> },
                        onOpen = {},
                        onRefresh = {},
                        onExportPdf = { month, year, months -> exports += Triple(month, year, months) },
                    )
                }
            }
        }
    }

    private fun top(node: SemanticsNodeInteraction): Float = node.fetchSemanticsNode().boundsInRoot.top

    /** How each of the app's open dialog windows meets the keyboard; call on the main thread. */
    private fun dialogKeyboardModes(): List<Int> =
        WindowInspector.getGlobalWindowViews()
            .mapNotNull { it.layoutParams as? WindowManager.LayoutParams }
            .filter { it.type == WindowManager.LayoutParams.TYPE_APPLICATION }
            .map { it.softInputMode and WindowManager.LayoutParams.SOFT_INPUT_MASK_ADJUST }

    /** Enter [hour] and [minute] in the time dialog's two number boxes and confirm. */
    private fun enterTime(hour: String, minute: String) {
        composeRule.onNodeWithTag(MEETING_TIME_FIELD_TAG).performScrollTo().performClick()
        composeRule.onNodeWithTag(MEETING_TIME_DIALOG_TAG).assertIsDisplayed()
        val boxes = composeRule.onAllNodes(hasSetTextAction() and hasAnyAncestor(hasTestTag(MEETING_TIME_DIALOG_TAG)))
        boxes.assertCountEquals(2)
        // Digits only: hour first, then minute. No ":" is typed anywhere.
        boxes[0].performTextReplacement(hour)
        boxes[1].performTextReplacement(minute)
        composeRule.onNodeWithText("OK").assertIsDisplayed().performClick()
    }

    @Test
    fun monthlyMeeting_isChosenWithSwitchersAndSendsItsPattern() {
        show(FieldServiceMeetingsUiState(bundle = bundle))
        // "Repeating meetings" heads the three types, each empty so far.
        val heading = composeRule.onNodeWithText(REPEATING_MEETINGS_HEADING).assertIsDisplayed()
        val types = FieldServiceMeetingType.entries.map { type ->
            composeRule.onNodeWithTag(meetingTypeHeadingTag(type)).assertIsDisplayed().assertTextEquals(type.label)
        }
        val tops = listOf(top(heading)) + types.map(::top)
        assertEquals(tops.sorted(), tops)
        assertEquals(4, tops.distinct().size)
        composeRule.onAllNodesWithText(NO_REPEATING_MEETINGS_OF_TYPE).assertCountEquals(3)

        composeRule.onNodeWithTag(ADD_REPEATING_MEETING_TAG).performScrollTo().assertTextEquals(ADD_REPEATING_MEETING_LABEL).performClick()
        composeRule.onNodeWithTag(FIELD_SERVICE_MEETING_EDIT_DIALOG_TAG).assertIsDisplayed()
        // Weekly at first, with no week of the month to choose.
        composeRule.onNodeWithText("Weekly").performScrollTo().assertIsSelected()
        composeRule.onAllNodesWithText(MEETING_MONTH_WEEK_HEADING).assertCountEquals(0)
        composeRule.onNodeWithText("Monthly").performScrollTo().performClick()
        // The first week is chosen as soon as Monthly is.
        composeRule.onNodeWithText(MEETING_MONTH_WEEK_HEADING).performScrollTo().assertExists()
        composeRule.onNodeWithText("First").performScrollTo().assertIsSelected()
        composeRule.onNodeWithText("Last").performScrollTo().assertIsNotSelected()
        // Weekly and Monthly again: the week chosen meanwhile comes back.
        composeRule.onNodeWithText("Third").performScrollTo().performClick()
        composeRule.onNodeWithText("Weekly").performScrollTo().performClick()
        composeRule.onAllNodesWithText(MEETING_MONTH_WEEK_HEADING).assertCountEquals(0)
        composeRule.onNodeWithText("Monthly").performScrollTo().performClick()
        composeRule.onNodeWithText("Third").performScrollTo().assertIsSelected()
        composeRule.onNodeWithText("First").performScrollTo().performClick()

        composeRule.onNodeWithText("Afternoon Witnessing").performScrollTo().performClick()
        composeRule.onNodeWithText("Saturday").performScrollTo().performClick()
        enterTime("14", "00")
        composeRule.onNodeWithText("Where").performScrollTo().performTextInput("Kingdom Hall")
        composeRule.onNodeWithText("Add").performClick()
        composeRule.runOnIdle {
            assertEquals(
                listOf(
                    FieldServiceArrangementSave(
                        groupId = 1,
                        weekday = 6,
                        startTime = "14:00",
                        locationLabel = "Kingdom Hall",
                        type = FieldServiceMeetingType.AFTERNOON_WITNESSING,
                        repeat = FieldServiceRepeat.MONTHLY,
                        monthWeek = Clearable("1"),
                    ),
                ),
                saves,
            )
        }
    }

    @Test
    fun cartWitnessing_hasNoConductorAndNoWholeCongregation() {
        show(FieldServiceMeetingsUiState(bundle = bundle.copy(canManageAllGroups = true), dialog = FieldServiceMeetingDialog.AddArrangement))
        // A Midweek meeting for the whole congregation, with a conductor section.
        composeRule.onNodeWithText("Whole congregation").performScrollTo().performClick()
        composeRule.onNodeWithText("Whole congregation").assertIsSelected()
        composeRule.onNodeWithText("Conductor").performScrollTo().assertExists()
        composeRule.onNodeWithText("No conductor").performScrollTo().assertExists()

        composeRule.onNodeWithText("Cart Witnessing").performScrollTo().performClick()
        // No conductor to choose, only the line that says so.
        composeRule.onNodeWithText(CART_WITNESSING_LINE).performScrollTo().assertExists()
        composeRule.onAllNodesWithText("Conductor").assertCountEquals(0)
        composeRule.onAllNodesWithText("No conductor").assertCountEquals(0)
        composeRule.onAllNodesWithText("Take turns").assertCountEquals(0)
        // The whole congregation is not offered, and the meeting is not moved to a group on its own.
        composeRule.onAllNodesWithText("Whole congregation").assertCountEquals(0)
        composeRule.onNodeWithText("Group 1").performScrollTo().assertIsNotSelected()

        composeRule.onNodeWithText("Saturday").performScrollTo().performClick()
        enterTime("9", "00")
        composeRule.onNodeWithText("Where").performScrollTo().performTextInput("Main Road shops")
        // The refused save below moves its message into view. With the keyboard still open the
        // dialog keeps moving while the keyboard settles (seen on API 31), and the next tap can
        // land beside its target, so the keyboard is closed first.
        Espresso.closeSoftKeyboard()
        composeRule.onNodeWithText("Add").performClick()
        // Saving asks for a group.
        composeRule.onNode(hasText(CART_WITNESSING_GROUP_MESSAGE, substring = true)).assertExists()
        composeRule.runOnIdle { assertTrue(saves.isEmpty()) }

        // Another type again: the whole congregation is offered, and chosen as it was.
        composeRule.onNodeWithText("Midweek").performScrollTo().performClick()
        composeRule.onNodeWithText("Whole congregation").performScrollTo().assertIsSelected()
        composeRule.onNodeWithText("Conductor").performScrollTo().assertExists()

        composeRule.onNodeWithText("Cart Witnessing").performScrollTo().performClick()
        composeRule.onNodeWithText("Group 1").performScrollTo().performClick()
        composeRule.onNodeWithText("Add").performClick()
        composeRule.runOnIdle {
            assertEquals(
                listOf(
                    FieldServiceArrangementSave(
                        groupId = 1,
                        weekday = 6,
                        startTime = "09:00",
                        locationLabel = "Main Road shops",
                        type = FieldServiceMeetingType.CART_WITNESSING,
                    ),
                ),
                saves,
            )
        }
    }

    @Test
    fun startTime_isEnteredInTheTimeDialogWithoutAColon() {
        show(FieldServiceMeetingsUiState(bundle = bundle, dialog = FieldServiceMeetingDialog.AddArrangement))
        // A button, not a text field: nothing about the time is typed into the form itself.
        composeRule.onNodeWithTag(MEETING_TIME_FIELD_TAG).performScrollTo().assertTextEquals(CHOOSE_MEETING_TIME_LABEL)
        composeRule.onAllNodesWithText("24-hour time, such as 08:30").assertCountEquals(0)
        composeRule.onNodeWithTag(MEETING_TIME_FIELD_TAG).performClick()
        composeRule.onNodeWithTag(MEETING_TIME_DIALOG_TAG).assertIsDisplayed()
        // The boxes open the keyboard, so the time dialog is one people type into, like the form
        // under it: Android never slides or covers either; each keeps itself above the keyboard.
        composeRule.runOnIdle {
            @Suppress("DEPRECATION")
            val neverPans = if (android.os.Build.VERSION.SDK_INT >= android.os.Build.VERSION_CODES.S) {
                WindowManager.LayoutParams.SOFT_INPUT_ADJUST_NOTHING
            } else {
                WindowManager.LayoutParams.SOFT_INPUT_ADJUST_RESIZE
            }
            assertEquals(listOf(neverPans, neverPans), dialogKeyboardModes())
        }
        val boxes = composeRule.onAllNodes(hasSetTextAction() and hasAnyAncestor(hasTestTag(MEETING_TIME_DIALOG_TAG)))
        boxes.assertCountEquals(2)
        boxes[0].performTextReplacement("8")
        boxes[1].performTextReplacement("30")
        // The time can be confirmed, not only typed.
        composeRule.onNodeWithText("OK").assertIsDisplayed().performClick()
        composeRule.onAllNodes(hasTestTag(MEETING_TIME_DIALOG_TAG)).assertCountEquals(0)
        composeRule.onNodeWithTag(MEETING_TIME_FIELD_TAG).assertTextEquals("08:30")

        composeRule.onNodeWithText("Saturday").performScrollTo().performClick()
        composeRule.onNodeWithText("Where").performScrollTo().performTextInput("Kingdom Hall")
        composeRule.onNodeWithText("Add").performClick()
        composeRule.runOnIdle {
            // A Midweek weekly meeting: the time as WordPress stores it, and no type or repeat.
            assertEquals(
                listOf(FieldServiceArrangementSave(groupId = 1, weekday = 6, startTime = "08:30", locationLabel = "Kingdom Hall")),
                saves,
            )
        }
    }

    /**
     * Android closed the app while a meeting's editor had something changed in it. The app comes
     * back with no dialog open. The next meeting opened shows its own type and details, not what
     * was chosen for the first one; the first meeting's editor still has what was chosen there.
     */
    @Test
    fun editor_aDraftKeptWhenAndroidClosedTheAppStaysWithItsMeeting() {
        val saturday = FieldServiceArrangement(
            id = "arr-sat",
            rowVersion = 3,
            groupId = 1,
            groupName = "Group 1",
            weekday = 6,
            startTime = "08:30",
            locationLabel = "Kingdom Hall",
            conductorParticipantId = "elder-1",
            conductorName = "Alan Elder",
            zoomUrl = null,
            locationNotes = null,
        )
        val sunday = saturday.copy(id = "arr-sun", weekday = 7, startTime = "09:30", locationLabel = "Main Road shops")
        val meetings = bundle.copy(arrangements = listOf(saturday, sunday))
        // Each composition after a restore stands for a new app process: its view model has no
        // dialog open until the person opens one.
        var processes = 0
        val openedLater = mutableStateOf<FieldServiceMeetingDialog?>(null)
        val restoration = StateRestorationTester(composeRule)
        restoration.setContent {
            val process = remember { processes++ }
            CongregationAssistantTheme(darkTheme = false) {
                FieldServiceMeetingDialogs(
                    state = FieldServiceMeetingsUiState(
                        bundle = meetings,
                        dialog = if (process == 0) FieldServiceMeetingDialog.EditArrangement(saturday.id) else openedLater.value,
                    ),
                    onDismiss = {},
                    onSaveArrangement = { _, save -> saves += save },
                    onRetireArrangement = {},
                    onSaveDate = { _, _ -> },
                    onConfirmDate = { _, _ -> },
                    onOpen = {},
                    onRefresh = {},
                )
            }
        }

        // The Saturday meeting's editor: Cart Witnessing is chosen, not saved.
        composeRule.onNodeWithTag(FIELD_SERVICE_MEETING_EDIT_DIALOG_TAG).assertIsDisplayed()
        composeRule.onNodeWithText("Midweek").performScrollTo().assertIsSelected()
        composeRule.onNodeWithText("Cart Witnessing").performScrollTo().performClick()
        composeRule.onNodeWithText("Cart Witnessing").assertIsSelected()
        composeRule.onNodeWithText(CART_WITNESSING_LINE).performScrollTo().assertExists()

        // Android ends the app in the background; it comes back with no dialog open.
        restoration.emulateSavedInstanceStateRestore()
        composeRule.onAllNodes(hasTestTag(FIELD_SERVICE_MEETING_EDIT_DIALOG_TAG)).assertCountEquals(0)

        // The Sunday meeting is opened: it is still Midweek, with its own place and its conductor
        // section, and nothing says someone else changed it.
        composeRule.runOnIdle { openedLater.value = FieldServiceMeetingDialog.EditArrangement(sunday.id) }
        composeRule.onNodeWithTag(FIELD_SERVICE_MEETING_EDIT_DIALOG_TAG).assertIsDisplayed()
        composeRule.onNodeWithText("Midweek").performScrollTo().assertIsSelected()
        composeRule.onNodeWithText("Cart Witnessing").performScrollTo().assertIsNotSelected()
        composeRule.onAllNodesWithText(CART_WITNESSING_LINE).assertCountEquals(0)
        composeRule.onAllNodes(hasTestTag(DIALOG_PROBLEM_TAG)).assertCountEquals(0)
        composeRule.onNode(hasSetTextAction() and hasText("Main Road shops")).performScrollTo().assertExists()
        composeRule.onNodeWithText("Conductor").performScrollTo().assertExists()
        // Nothing was changed in it, so Save sends nothing.
        composeRule.onNodeWithText("Save").performClick()
        composeRule.runOnIdle { assertTrue(saves.isEmpty()) }

        // The Saturday meeting again: what was chosen for it is still there, under its own name.
        composeRule.runOnIdle { openedLater.value = null }
        composeRule.onAllNodes(hasTestTag(FIELD_SERVICE_MEETING_EDIT_DIALOG_TAG)).assertCountEquals(0)
        composeRule.runOnIdle { openedLater.value = FieldServiceMeetingDialog.EditArrangement(saturday.id) }
        composeRule.onNodeWithTag(FIELD_SERVICE_MEETING_EDIT_DIALOG_TAG).assertIsDisplayed()
        composeRule.onNodeWithText("Cart Witnessing").performScrollTo().assertIsSelected()
        composeRule.onNodeWithText(CART_WITNESSING_LINE).performScrollTo().assertExists()
    }

    @Test
    fun exportPdf_asksForTheChosenMonths() {
        show(FieldServiceMeetingsUiState(bundle = bundle))
        composeRule.onNodeWithTag(EXPORT_FIELD_SERVICE_MEETINGS_PDF_TAG).assertIsDisplayed().assertTextEquals(EXPORT_MEETINGS_PDF_LABEL).performClick()
        composeRule.runOnIdle { assertEquals(FieldServiceMeetingDialog.ExportPdf, state.dialog) }
        composeRule.onNodeWithTag(FIELD_SERVICE_MEETINGS_EXPORT_DIALOG_TAG).assertIsDisplayed()
        composeRule.onNodeWithText(EXPORT_MEETINGS_PDF_TITLE).assertExists()
        // The congregation's month comes first and is chosen; no earlier month is offered.
        composeRule.onNodeWithText("January 2030").performScrollTo().assertIsSelected()
        composeRule.onAllNodesWithText("December 2029").assertCountEquals(0)
        composeRule.onNodeWithText("June 2030").performScrollTo().assertIsNotSelected()
        composeRule.onAllNodesWithText("July 2030").assertCountEquals(0)
        composeRule.onNodeWithText("1 month").performScrollTo().assertIsSelected()
        composeRule.onNodeWithText(EXPORT_MEETINGS_EXPLANATION).performScrollTo().assertExists()

        composeRule.onNodeWithText("February 2030").performScrollTo().performClick()
        composeRule.onNodeWithText("3 months").performScrollTo().performClick()
        composeRule.onNodeWithTag(FIELD_SERVICE_MEETINGS_EXPORT_SHARE_TAG).assertTextEquals(EXPORT_MEETINGS_SHARE_LABEL).performClick()
        composeRule.runOnIdle { assertEquals(listOf(Triple(2, 2030, 3)), exports) }

        // While the PDF is prepared the button says so, and Cancel still closes the dialog.
        composeRule.runOnIdle { state = state.copy(pdfBusy = true) }
        composeRule.onNodeWithTag(FIELD_SERVICE_MEETINGS_EXPORT_SHARE_TAG).assertTextEquals("Preparing…")
        composeRule.onNodeWithTag(FIELD_SERVICE_MEETINGS_EXPORT_CANCEL_TAG).performClick()
        composeRule.runOnIdle { assertEquals(null, state.dialog) }
    }
}

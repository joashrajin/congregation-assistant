package za.org.congregationassistant.ui.screens

import androidx.activity.ComponentActivity
import androidx.compose.runtime.Composable
import androidx.compose.runtime.CompositionLocalProvider
import androidx.compose.runtime.key
import androidx.compose.runtime.mutableStateOf
import androidx.compose.ui.geometry.Offset
import androidx.compose.ui.platform.LocalDensity
import androidx.compose.ui.test.assertIsDisplayed
import androidx.compose.ui.test.assertIsOff
import androidx.compose.ui.test.assertIsOn
import androidx.compose.ui.test.assertCountEquals
import androidx.compose.ui.test.click
import androidx.compose.ui.test.hasClickAction
import androidx.compose.ui.test.hasScrollAction
import androidx.compose.ui.test.hasSetTextAction
import androidx.compose.ui.test.hasText
import androidx.compose.ui.test.isToggleable
import androidx.compose.ui.test.junit4.StateRestorationTester
import androidx.compose.ui.test.junit4.v2.createAndroidComposeRule
import androidx.compose.ui.test.onAllNodesWithText
import androidx.compose.ui.test.isDialog
import androidx.compose.ui.test.onNodeWithTag
import androidx.compose.ui.test.onNodeWithText
import androidx.compose.ui.test.performClick
import androidx.compose.ui.test.performScrollTo
import androidx.compose.ui.test.performScrollToNode
import androidx.compose.ui.test.performTextInput
import androidx.compose.ui.test.performTextReplacement
import androidx.compose.ui.test.performTouchInput
import androidx.compose.ui.unit.Density
import androidx.test.ext.junit.runners.AndroidJUnit4
import org.junit.Assert.assertEquals
import org.junit.Assert.assertTrue
import org.junit.Rule
import org.junit.Test
import org.junit.runner.RunWith
import za.org.congregationassistant.data.JsonCodec
import za.org.congregationassistant.data.MemorialAttendance
import za.org.congregationassistant.data.MemorialCounts
import za.org.congregationassistant.data.ShepherdingLastVisit
import za.org.congregationassistant.data.ShepherdingOverview
import za.org.congregationassistant.data.ShepherdingSkip
import za.org.congregationassistant.data.SpecialEventSave
import za.org.congregationassistant.data.SpecialEventType
import za.org.congregationassistant.data.SpecialEventsBundle
import za.org.congregationassistant.ui.ShepherdingDialog
import za.org.congregationassistant.ui.ShepherdingUiState
import za.org.congregationassistant.ui.SpecialEventDialog
import za.org.congregationassistant.ui.SpecialEventsUiState
import za.org.congregationassistant.ui.theme.CongregationAssistantTheme

/**
 * The Memorial's form, which meetings an event cancels, credit hours and the last visits. The large
 * text reaches the pages only: a dialog goes by the phone's own text size.
 */
@RunWith(AndroidJUnit4::class)
class EventsMemorialAndCreditTest {
    @get:Rule
    val composeRule = createAndroidComposeRule<ComponentActivity>()

    private val memorial = MemorialAttendance(
        today = "2030-05-02",
        year = 2030,
        counts = MemorialCounts("2030-04-17", null, null, null),
        dateFromEvent = true,
        canWritePartakers = true,
        partakersShown = true,
        previous = listOf(MemorialCounts("2029-03-29", 128, 21, 2), MemorialCounts("2028-04-09", 119, null, 1)),
    )

    @Composable
    private fun LargeText(content: @Composable () -> Unit) {
        CompositionLocalProvider(LocalDensity provides Density(LocalDensity.current.density, 2f)) {
            CongregationAssistantTheme(darkTheme = false, content = content)
        }
    }

    private fun type(label: String, value: String) {
        composeRule.onNode(hasText(label) and hasSetTextAction()).performScrollTo().performTextReplacement(value)
    }

    @Test
    fun memorial_refusesWhatCannotBeRightAndSendsTheCounts() {
        val saved = mutableListOf<MemorialCounts>()
        composeRule.setContent {
            LargeText { MemorialAttendanceDialog(memorial, canWrite = true, saving = false, error = null, onDismiss = {}, onSave = { saved += it }) }
        }
        composeRule.onNodeWithText("Previous years").performScrollTo().assertIsDisplayed()
        composeRule.onNodeWithText("128 in person, 21 online", substring = true).assertExists()

        composeRule.onNodeWithText("Save").assertIsDisplayed().performClick()
        composeRule.onNodeWithText("Enter at least one count.").assertIsDisplayed()
        type("In person", "130")
        type("Partakers", "131")
        composeRule.onNodeWithText("Save").assertIsDisplayed().performClick()
        composeRule.onNodeWithText("There cannot be more partakers than people who attended.").assertIsDisplayed()
        composeRule.runOnIdle { assertTrue(saved.isEmpty()) }

        type("Online", "12")
        // Not "displayed": the keyboard may just be opening over it.
        composeRule.onNodeWithText("Total: 142").assertExists()
        type("Partakers", "3")
        composeRule.onNodeWithText("Save").performClick()
        composeRule.runOnIdle { assertEquals(listOf(MemorialCounts("2030-04-17", 130, 12, 3)), saved) }
    }

    /** Android may close the app and bring its fields back later: never beside counts read since then. */
    @Test
    fun memorial_typedCountsComeBackOnlyBesideTheOnesTheyWereTypedOver() {
        // Not a state: the form on screen stays as it is, and the one that comes back gets the new counts.
        var read = memorial.copy(counts = MemorialCounts("2030-04-17", 100, null, 1))
        val restoration = StateRestorationTester(composeRule)
        restoration.setContent {
            CongregationAssistantTheme(darkTheme = false) {
                // As CongregationAssistantApp shows it.
                key(read.year, read.counts) {
                    MemorialAttendanceDialog(read, canWrite = true, saving = false, error = null, onDismiss = {}, onSave = {})
                }
            }
        }
        type("In person", "105")
        restoration.emulateSavedInstanceStateRestore()
        composeRule.onNode(hasText("105") and hasSetTextAction()).assertExists()

        // Somebody else saved 120 before the form came back.
        composeRule.runOnIdle { read = read.copy(counts = MemorialCounts("2030-04-17", 120, null, 1)) }
        restoration.emulateSavedInstanceStateRestore()
        composeRule.onNode(hasText("120") and hasSetTextAction()).assertExists()
        composeRule.onAllNodesWithText("105").assertCountEquals(0)
    }

    @Test
    fun memorial_warnsAndConfirmsBeforeClearingASavedRecord() {
        val saved = mutableListOf<MemorialCounts>()
        val existing = memorial.copy(counts = MemorialCounts("2030-04-17", 131, null, 2))
        composeRule.setContent {
            LargeText {
                MemorialAttendanceDialog(existing, canWrite = true, saving = false, error = null, onDismiss = {}, onSave = { saved += it })
            }
        }
        composeRule.onNodeWithText("Save").assertIsDisplayed()
        composeRule.onAllNodesWithText("All counts are empty. Clearing removes the saved Memorial 2030 record.").assertCountEquals(0)

        type("In person", "")
        // Partakers is still non-empty, so not clearing yet.
        composeRule.onNodeWithText("Save").assertIsDisplayed()
        composeRule.onAllNodesWithText("All counts are empty. Clearing removes the saved Memorial 2030 record.").assertCountEquals(0)

        type("Partakers", "")
        composeRule.onNodeWithText("All counts are empty. Clearing removes the saved Memorial 2030 record.").performScrollTo().assertIsDisplayed()
        composeRule.onNodeWithText("Clear record").assertIsDisplayed().performClick()

        // Confirmation dialog appears; keeping the record cancels without calling onSave.
        composeRule.onNodeWithText("Clear Memorial 2030 record?").assertIsDisplayed()
        composeRule.onNodeWithText("Keep record").assertIsDisplayed().performClick()
        composeRule.onAllNodesWithText("Clear Memorial 2030 record?").assertCountEquals(0)
        composeRule.runOnIdle { assertTrue(saved.isEmpty()) }

        // Confirming calls onSave with null counts.
        composeRule.onNodeWithText("Clear record").assertIsDisplayed().performClick()
        composeRule.onNodeWithText("Clear Memorial 2030 record?").assertIsDisplayed()
        composeRule.onAllNodesWithText("Clear record")[1].performClick()
        composeRule.runOnIdle { assertEquals(listOf(MemorialCounts("2030-04-17", null, null, null)), saved) }
    }

    @Test
    fun memorial_nonCoordinatorWithSavedPartakersSeesNoClearWarning() {
        val elder = memorial.copy(
            counts = MemorialCounts("2030-04-17", 131, null, 2),
            canWritePartakers = false,
            partakersShown = true,
        )
        composeRule.setContent {
            LargeText {
                MemorialAttendanceDialog(elder, canWrite = true, saving = false, error = null, onDismiss = {}, onSave = {})
            }
        }
        type("In person", "")
        composeRule.onNodeWithText("Save").assertIsDisplayed()
        composeRule.onAllNodesWithText("Clear record").assertCountEquals(0)
        composeRule.onAllNodesWithText("All counts are empty. Clearing removes the saved Memorial 2030 record.").assertCountEquals(0)
    }

    @Test
    fun event_saysWhichMeetingsItCancels() {
        val saved = mutableListOf<SpecialEventSave>()
        composeRule.setContent {
            LargeText {
                SpecialEventsDialogs(
                    state = SpecialEventsUiState(
                        bundle = SpecialEventsBundle(
                            today = "2030-01-09",
                            events = emptyList(),
                            cancellingTypes = setOf(SpecialEventType.ASSEMBLY, SpecialEventType.CONVENTION),
                        ),
                        dialog = SpecialEventDialog.Add,
                    ),
                    onDismiss = {},
                    onSave = { _, save -> saved += save },
                    onDelete = {},
                )
            }
        }
        fun box(label: String) = composeRule.onNode(hasText(label) and isToggleable()).performScrollTo()
        fun chooseType(type: SpecialEventType) =
            composeRule.onNode(hasText(type.defaultLabel) and hasClickAction() and !hasSetTextAction()).performScrollTo().performClick()

        box("Midweek meeting").assertIsOn()
        box("Weekend meeting").assertIsOn()
        chooseType(SpecialEventType.CIRCUIT_VISIT)
        composeRule.onAllNodesWithText(SPECIAL_EVENT_CANCELS_HEADING).assertCountEquals(0)
        chooseType(SpecialEventType.MEMORIAL)
        box("Midweek meeting").assertIsOff().performClick()
        box("Weekend meeting").assertIsOff()
        composeRule.onNodeWithText("Add event").assertIsDisplayed().performClick()
        composeRule.runOnIdle {
            assertEquals(listOf(Triple(SpecialEventType.MEMORIAL, true, false)), saved.map { Triple(it.type, it.cancelsMidweek, it.cancelsWeekend) })
        }
    }

    @Test
    fun warningBanner_showsActionNeededAndPersistsUntilDismissed() {
        var dismissed = 0
        val conflict = "Special event added. A public talk is planned for Sunday 29 November 2026. The weekend meeting is cancelled, so move the talk to another date."
        composeRule.mainClock.autoAdvance = false
        composeRule.setContent {
            CongregationAssistantTheme(darkTheme = false) {
                MessageBanner(
                    message = conflict,
                    isError = false,
                    isWarning = true,
                    onDismiss = { dismissed += 1 },
                    autoDismissMillis = null,
                )
            }
        }
        composeRule.mainClock.advanceTimeByFrame()
        composeRule.onNodeWithText("Action needed").assertIsDisplayed()
        composeRule.onNodeWithText(conflict).assertIsDisplayed()

        // Warning banners do not auto-dismiss after the routine 5-second notice window.
        composeRule.mainClock.advanceTimeBy(NOTICE_AUTO_DISMISS_MILLIS + 1_000L)
        composeRule.mainClock.autoAdvance = true
        composeRule.waitForIdle()
        assertEquals(0, dismissed)
        composeRule.onNodeWithText("Action needed").assertIsDisplayed()

        composeRule.onNodeWithText("Dismiss").performClick()
        composeRule.runOnIdle { assertEquals(1, dismissed) }
    }

    @Test
    fun event_editDialogBlocksOutsideTapAfterEditAndAllowsAfterRevert() {
        var dismissCount = 0
        composeRule.setContent {
            CongregationAssistantTheme(darkTheme = false) {
                SpecialEventsDialogs(
                    state = SpecialEventsUiState(
                        bundle = SpecialEventsBundle(
                            today = "2030-01-09",
                            events = emptyList(),
                            cancellingTypes = setOf(SpecialEventType.ASSEMBLY, SpecialEventType.CONVENTION),
                        ),
                        dialog = SpecialEventDialog.Add,
                    ),
                    onDismiss = { dismissCount += 1 },
                    onSave = { _, _ -> },
                    onDelete = {},
                )
            }
        }
        fun tapOutside() {
            // The dialog's window is as large as the screen; its corner is beside the card.
            composeRule.onNode(isDialog()).performTouchInput { click(Offset(2f, 2f)) }
        }

        // Unedited dialog dismisses on an outside tap.
        tapOutside()
        composeRule.runOnIdle { assertEquals(1, dismissCount) }

        // Editing a field blocks outside-tap dismissal.
        type("Title", "Circuit Assembly")
        tapOutside()
        composeRule.runOnIdle { assertEquals(1, dismissCount) }

        // Reverting back to the initial value restores outside-tap dismissal.
        type("Title", SpecialEventType.ASSEMBLY.defaultLabel)
        tapOutside()
        composeRule.runOnIdle { assertEquals(2, dismissCount) }
    }

    @Test
    fun creditHours_aDecimalCommaStaysADecimal() {
        val typed = mutableStateOf("")
        composeRule.setContent {
            LargeText { CreditHoursField(value = typed.value, enabled = true, onValueChange = { typed.value = it }) }
        }
        composeRule.onNodeWithTag(CREDIT_HOURS_TAG).performTextInput("12,5")
        composeRule.runOnIdle { assertEquals("12.5", typed.value) }
    }

    @Test
    fun lastVisits_showWhoIsDueAndEveryone() {
        val publishers = listOf(
            ShepherdingLastVisit("p1", "Naledi Example", "Group 1", null, due = true, visitPlanned = false, plannedVisitDate = null),
            ShepherdingLastVisit("p2", "Sam Example", "Group 2", "2028-11-02", due = true, visitPlanned = true, plannedVisitDate = null),
            ShepherdingLastVisit("p3", "Ruth Example", "Group 2", "2029-12-01", due = false, visitPlanned = false, plannedVisitDate = null),
        )
        composeRule.setContent {
            LargeText {
                ShepherdingScreen(
                    state = ShepherdingUiState(
                        lastVisits = ShepherdingOverview("2030-01-09", 12, ownFamilyLeftOut = true, publishers = publishers),
                        lastVisitsShown = true,
                    ),
                    onRefresh = {},
                    onOpen = {},
                    onMarkDone = {},
                )
            }
        }
        composeRule.onNode(hasText("Last visits") and hasClickAction()).performClick()
        fun show(text: String) = composeRule.onNode(hasScrollAction() and !hasSetTextAction()).performScrollToNode(hasText(text))
        show("2 of 3 due, including 1 with no visit recorded")
        show(NO_VISIT_RECORDED)
        show("Visit planned: Date TBD")
        composeRule.onAllNodesWithText("Ruth Example").assertCountEquals(0)
        show("Everyone")
        composeRule.onNodeWithText("Everyone").performClick()
        show("Ruth Example")
        composeRule.onNodeWithText("Ruth Example").assertIsDisplayed()
    }

    @Test
    fun lastVisits_offerASkipToWhoIsDueAndItsUndoing() {
        val bundle = JsonCodec.shepherdingBundle(
            """{"today":"2030-01-09","from":"2029-01-09","to":"2030-07-08","canDelete":true,"calls":[],"households":[],"visitors":[]}""",
        )
        val publishers = listOf(
            ShepherdingLastVisit("p1", "Naledi Example", "Group 1", null, due = true, visitPlanned = false, plannedVisitDate = null),
            ShepherdingLastVisit("p2", "Sam Example", "Group 1", null, due = false, visitPlanned = false, plannedVisitDate = null, skippedUntil = "2030-12-25"),
        )
        var asked: ShepherdingDialog? = null
        val undone = mutableListOf<String>()
        composeRule.setContent {
            LargeText {
                ShepherdingScreen(
                    state = ShepherdingUiState(
                        bundle = bundle,
                        lastVisits = ShepherdingOverview("2030-01-09", 12, ownFamilyLeftOut = false, publishers = publishers, skipUntil = "2031-01-09"),
                        lastVisitsShown = true,
                    ),
                    onRefresh = {},
                    onOpen = { asked = it },
                    onMarkDone = {},
                    onUndoSkip = { undone += it },
                )
            }
        }
        composeRule.onNode(hasText("Last visits") and hasClickAction()).performClick()
        fun show(text: String) = composeRule.onNode(hasScrollAction() and !hasSetTextAction()).performScrollToNode(hasText(text))
        show("1 of 2 due, including 1 with no visit recorded; 1 skipped")
        show("Everyone")
        composeRule.onNodeWithText("Everyone").performClick()
        show("Naledi Example")
        composeRule.onNodeWithText("Skip for 12 months").performScrollTo().performClick()
        show("Sam Example")
        composeRule.onNodeWithText("Undo skip").performScrollTo().performClick()
        composeRule.runOnIdle {
            assertEquals(ShepherdingDialog.ConfirmSkip(ShepherdingSkip("p1", skip = true, skippedUntil = "2031-01-09"), "Naledi Example", 12), asked)
            assertEquals(listOf("p2"), undone)
        }
    }
}

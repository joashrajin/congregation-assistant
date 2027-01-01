package za.org.congregationassistant.ui.screens

import androidx.compose.foundation.layout.Box
import androidx.compose.foundation.layout.Column
import androidx.compose.foundation.layout.width
import androidx.compose.runtime.Composable
import androidx.compose.runtime.CompositionLocalProvider
import androidx.compose.runtime.mutableStateOf
import androidx.compose.ui.Modifier
import androidx.compose.ui.platform.LocalDensity
import androidx.compose.ui.platform.testTag
import androidx.compose.ui.semantics.SemanticsActions
import androidx.compose.ui.semantics.getOrNull
import androidx.compose.ui.test.assertCountEquals
import androidx.compose.ui.test.assertHeightIsAtLeast
import androidx.compose.ui.test.assertIsDisplayed
import androidx.compose.ui.test.assertIsEnabled
import androidx.compose.ui.test.assertIsNotEnabled
import androidx.compose.ui.test.assertIsSelected
import androidx.compose.ui.test.assertWidthIsEqualTo
import androidx.compose.ui.test.hasAnyAncestor
import androidx.compose.ui.test.hasClickAction
import androidx.compose.ui.test.hasContentDescription
import androidx.compose.ui.test.hasScrollToNodeAction
import androidx.compose.ui.test.hasSetTextAction
import androidx.compose.ui.test.hasTestTag
import androidx.compose.ui.test.hasText
import androidx.compose.ui.test.isDialog
import androidx.compose.ui.test.isHeading
import androidx.compose.ui.test.isToggleable
import androidx.compose.ui.test.junit4.v2.createComposeRule
import androidx.compose.ui.test.onAllNodesWithText
import androidx.compose.ui.test.onNodeWithTag
import androidx.compose.ui.test.onNodeWithText
import androidx.compose.ui.test.performClick
import androidx.compose.ui.test.performScrollTo
import androidx.compose.ui.test.performScrollToNode
import androidx.compose.ui.test.performTextReplacement
import androidx.compose.ui.text.TextLayoutResult
import androidx.compose.ui.unit.Density
import androidx.compose.ui.unit.dp
import org.junit.Assert.assertEquals
import org.junit.Assert.assertTrue
import org.junit.Rule
import org.junit.Test
import za.org.congregationassistant.PeopleSwitcher
import za.org.congregationassistant.data.EmergencyFamilyWriteRequest
import za.org.congregationassistant.data.EmergencyParticipantOption
import za.org.congregationassistant.data.Family
import za.org.congregationassistant.data.FamilyList
import za.org.congregationassistant.data.FamilyMember
import za.org.congregationassistant.data.TerritoryGroup
import za.org.congregationassistant.ui.AppTab
import za.org.congregationassistant.ui.FamiliesUiState
import za.org.congregationassistant.ui.FamilyDialog
import za.org.congregationassistant.ui.theme.CongregationAssistantTheme
import za.org.congregationassistant.ui.theme.Dimens

/** People > Families: the list, its three states without one, and its dialogs. */
class FamiliesScreenTest {
    @get:Rule
    val composeRule = createComposeRule()

    private val alex = FamilyMember("m-1", "p-1", "Alex", "Example", "Father", isPrimaryContact = true, canReportForFamily = true, current = true)
    private val sam = FamilyMember("m-2", "p-2", "Sam", "Sample", null, isPrimaryContact = false, canReportForFamily = false, current = false)
    private val example = Family("f-1", 1, "North", "Example family", listOf(alex))
    // Another group with the same name.
    private val sample = Family("f-2", 2, "North", "Sample family", listOf(sam))
    private val list = FamilyList(listOf(TerritoryGroup(2, "North"), TerritoryGroup(1, "North")), listOf(sample, example))

    private val state = mutableStateOf<FamiliesUiState?>(null)
    private val opened = mutableListOf<FamilyDialog>()
    private val saved = mutableListOf<Pair<String?, EmergencyFamilyWriteRequest>>()
    private val deleted = mutableListOf<FamilyDialog.ConfirmDelete>()
    private var refreshed = 0
    private var retriedFamily = 0
    private var retriedPublishers = 0
    private var dismissed = 0

    @Composable
    private fun LargeText(content: @Composable () -> Unit) {
        CompositionLocalProvider(LocalDensity provides Density(LocalDensity.current.density, 2f)) {
            CongregationAssistantTheme(darkTheme = false, content = content)
        }
    }

    private fun showScreen(onOpenEmergency: (() -> Unit)? = {}) {
        composeRule.setContent {
            LargeText {
                FamiliesScreen(state.value, onRefresh = { refreshed += 1 }, onOpen = { opened += it }, onOpenEmergency)
            }
        }
    }

    private fun showDialogs() {
        composeRule.setContent {
            LargeText {
                state.value?.let { families ->
                    FamiliesDialogs(
                        state = families,
                        onDismiss = { dismissed += 1 },
                        onSave = { id, request -> saved += id to request },
                        onDelete = { deleted += it },
                        onRetryFamily = { retriedFamily += 1 },
                        onRetryPublishers = { retriedPublishers += 1 },
                    )
                }
            }
        }
    }

    private fun scrollTo(text: String) {
        composeRule.onNode(hasScrollToNodeAction()).performScrollToNode(hasText(text))
    }

    @Test
    fun loadingFailedAndEmptyAreThreeDifferentThings() {
        state.value = FamiliesUiState(loading = true)
        showScreen()
        scrollTo("Loading families…")
        composeRule.onNodeWithText("No families yet").assertDoesNotExist()
        composeRule.onNodeWithTag(ADD_FAMILY_TAG).assertIsNotEnabled()

        composeRule.runOnIdle { state.value = FamiliesUiState(loadError = "There is no connection.") }
        scrollTo("There is no connection.")
        composeRule.onNodeWithText("Families unavailable").assertExists()
        composeRule.onNodeWithText("No families yet").assertDoesNotExist()
        composeRule.onNodeWithText("Loading families…").assertDoesNotExist()
        composeRule.onNode(hasText("Try again") and hasClickAction()).performScrollTo().performClick()
        composeRule.runOnIdle { assertEquals(1, refreshed) }

        composeRule.runOnIdle { state.value = FamiliesUiState(list = list.copy(families = emptyList())) }
        scrollTo("No families yet")
        composeRule.onNodeWithTag(ADD_FAMILY_TAG).performScrollTo().assertIsEnabled().performClick()
        composeRule.runOnIdle { assertEquals(listOf<FamilyDialog>(FamilyDialog.Add), opened) }
    }

    @Test
    fun eachGroupShowsItsFamiliesWithWhoDoesWhat() {
        var emergency = 0
        state.value = FamiliesUiState(list = list)
        showScreen(onOpenEmergency = { emergency += 1 })

        composeRule.onNodeWithTag(FAMILIES_EMERGENCY_TAG).performScrollTo().assertHeightIsAtLeast(Dimens.minTouchTarget).performClick()
        composeRule.runOnIdle { assertEquals(1, emergency) }

        // The other group has the same name, and hides nothing.
        val rows = composeRule.onNode(hasScrollToNodeAction())
        rows.performScrollToNode(hasText("Sample family"))
        composeRule.onNode(hasText("Sample family") and isHeading()).assertExists()
        rows.performScrollToNode(hasText("Sam Sample"))
        composeRule.onNode(hasText(FAMILY_MEMBER_NOT_CURRENT_LABEL), useUnmergedTree = true).assertExists()
        composeRule.onNode(hasText("No primary contact chosen yet") and hasAnyAncestor(hasTestTag("family-card-f-2"))).assertExists()
        rows.performScrollToNode(hasTestTag("family-card-f-1"))
        composeRule.onNode(hasText("Alex Example (Father)") and hasText("Primary contact \u00b7 Can send reports")).assertExists()

        composeRule.onNode(hasContentDescription("Edit family: Example family")).performScrollTo()
            .assertHeightIsAtLeast(Dimens.minTouchTarget).performClick()
        composeRule.onNode(hasContentDescription("Delete family: Example family")).performScrollTo()
            .assertHeightIsAtLeast(Dimens.minTouchTarget).performClick()
        composeRule.runOnIdle {
            assertEquals(listOf(FamilyDialog.Edit("f-1"), FamilyDialog.ConfirmDelete("f-1")), opened)
        }

        // A refresh that failed keeps what was read, and says so above it.
        composeRule.runOnIdle { state.value = FamiliesUiState(list = list, loadError = "There is no connection.") }
        rows.performScrollToNode(hasText("There is no connection."))
        rows.performScrollToNode(hasText("Example family"))
    }

    @Test
    fun editingWaitsForTheFamilyAndSaysWhenItOrThePublishersCouldNotBeRead() {
        val edit = FamiliesUiState(list = list, dialog = FamilyDialog.Edit("f-1"), editingLoading = true, publishersLoading = true)
        state.value = edit
        showDialogs()
        // Never an empty form: saved, it would erase the notes.
        composeRule.onNodeWithTag(FAMILY_LOADING_DIALOG_TAG).assertExists()
        composeRule.onNodeWithText("Loading the family…").assertIsDisplayed()
        composeRule.onAllNodes(hasSetTextAction()).assertCountEquals(0)

        composeRule.runOnIdle { state.value = edit.copy(editingLoading = false, dialogError = "There is no connection.") }
        composeRule.onNode(hasText("Try again") and hasClickAction()).performScrollTo().performClick()
        composeRule.runOnIdle { assertEquals(1, retriedFamily) }

        val read = edit.copy(
            editingLoading = false,
            editing = example.copy(notes = "Blue gate.", updatedAt = "2030-01-08 19:05:00"),
            publishersLoading = false,
            publishersError = "The publishers could not be read.",
        )
        composeRule.runOnIdle { state.value = read }
        composeRule.onNodeWithTag(FAMILY_LOADING_DIALOG_TAG).assertDoesNotExist()
        composeRule.onNode(hasSetTextAction() and hasText("Blue gate.")).performScrollTo().assertExists()
        composeRule.onNodeWithText("The publishers could not be read.").performScrollTo().assertIsDisplayed()
        composeRule.onNodeWithText("No publishers in this group.").assertDoesNotExist()
        composeRule.onNode(hasText("Try again") and hasClickAction()).performScrollTo().performClick()
        composeRule.runOnIdle { assertEquals(1, retriedPublishers) }

        val jordan = EmergencyParticipantOption("p-3", 1, "Jordan", "Example")
        composeRule.runOnIdle { state.value = read.copy(publishersError = null, publishers = listOf(jordan)) }
        composeRule.onNode(hasText("Example, Jordan") and isToggleable()).performScrollTo().performClick()
        composeRule.onNode(hasSetTextAction() and hasText("Example family")).performScrollTo().performTextReplacement("Example family North")
        composeRule.onNode(hasText("Save") and hasClickAction()).performClick()
        composeRule.runOnIdle {
            val (id, request) = saved.single()
            assertEquals("f-1", id)
            assertEquals("Example family North", request.name)
            assertEquals("Blue gate.", request.notes)
            // Alex is not in the list WordPress sent, and is still in the family.
            assertEquals(setOf("p-1", "p-3"), request.members.map { it.participantId }.toSet())
            assertTrue(request.members.single { it.participantId == "p-1" }.isPrimaryContact)
        }
    }

    @Test
    fun deletingAsksFirstSaysWhatGoesAndWhyItWasRefused() {
        val ask = FamiliesUiState(list = list, dialog = FamilyDialog.ConfirmDelete("f-1"))
        state.value = ask
        showDialogs()
        composeRule.onNodeWithTag(FAMILY_DELETE_DIALOG_TAG).assertExists()
        composeRule.onNodeWithText("Delete Example family?").performScrollTo().assertIsDisplayed()
        composeRule.onNodeWithText("emergency info, its invitations", substring = true).performScrollTo().assertIsDisplayed()
        composeRule.onNode(hasText("Delete family") and hasClickAction()).performClick()
        composeRule.runOnIdle { assertEquals(listOf(FamilyDialog.ConfirmDelete("f-1")), deleted) }

        composeRule.runOnIdle { state.value = ask.copy(saving = true) }
        composeRule.onNode(hasText("Cancel") and hasClickAction()).assertIsNotEnabled()

        composeRule.runOnIdle { state.value = ask.copy(dialogError = "There is no connection.") }
        composeRule.onNodeWithText("There is no connection.").performScrollTo().assertIsDisplayed()
        composeRule.onNode(hasText("Cancel") and hasClickAction()).performClick()
        composeRule.runOnIdle { assertEquals(1, dismissed) }

        // Closed: nothing is left standing.
        composeRule.runOnIdle { state.value = FamiliesUiState(list = list) }
        composeRule.onAllNodes(isDialog()).assertCountEquals(0)
    }

    @Test
    fun thePeopleSwitcherBreaksNoWordOnASmallPhone() {
        val tabs = listOf(AppTab.DIRECTORY, AppTab.FAMILIES, AppTab.EMERGENCY)
        val scale = mutableStateOf(1f)
        var chosen: AppTab? = null
        composeRule.setContent {
            CompositionLocalProvider(LocalDensity provides Density(LocalDensity.current.density, scale.value)) {
                CongregationAssistantTheme(darkTheme = false) {
                    // In a Box, as the activity stretches what it holds to the whole screen.
                    Box {
                        Column(Modifier.width(320.dp).testTag("small phone")) {
                            PeopleSwitcher(tabs, selected = AppTab.FAMILIES, onSelect = { chosen = it })
                        }
                    }
                }
            }
        }
        composeRule.onNodeWithTag("small phone").assertWidthIsEqualTo(320.dp)
        listOf(1f, 1.3f, 2f).forEach { size ->
            composeRule.runOnIdle { scale.value = size }
            listOf("Directory", "Families", "Emergency info").forEach { label ->
                val layouts = mutableListOf<TextLayoutResult>()
                val readLayout = composeRule.onNodeWithText(label, useUnmergedTree = true).assertIsDisplayed().fetchSemanticsNode()
                    .config.getOrNull(SemanticsActions.GetTextLayoutResult)?.action
                assertTrue(label, readLayout?.invoke(layouts) == true)
                val layout = layouts.single()
                // A line may only end after a whole word.
                (0 until layout.lineCount - 1).forEach { line ->
                    assertTrue("$label at $size", label.substring(0, layout.getLineEnd(line)).endsWith(" "))
                }
                // Nothing is cut off. Not hasVisualOverflow: that compares the text with the room it
                // could have had, so it is true for every text narrower than its line.
                assertTrue("$label at $size", !layout.didOverflowHeight)
                (0 until layout.lineCount).forEach { line ->
                    assertTrue("$label at $size", layout.getLineRight(line) <= layout.size.width + 1f)
                }
            }
        }
        composeRule.onNode(hasText("Families") and hasClickAction()).assertIsSelected()
        val chip = composeRule.onNode(hasText("Emergency info") and hasClickAction())
        // The chip looks lower than what answers a finger.
        assertTrue(chip.fetchSemanticsNode().touchBoundsInRoot.height >= with(composeRule.density) { Dimens.minTouchTarget.toPx() } - 1f)
        chip.performClick()
        composeRule.runOnIdle { assertEquals(AppTab.EMERGENCY, chosen) }
        composeRule.onAllNodesWithText("Directory").assertCountEquals(1)
    }
}

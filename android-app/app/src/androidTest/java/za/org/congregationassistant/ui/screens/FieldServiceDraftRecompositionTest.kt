package za.org.congregationassistant.ui.screens

import androidx.activity.ComponentActivity
import androidx.compose.runtime.CompositionLocalProvider
import androidx.compose.runtime.SideEffect
import androidx.compose.runtime.getValue
import androidx.compose.runtime.key
import androidx.compose.runtime.mutableIntStateOf
import androidx.compose.runtime.mutableStateOf
import androidx.compose.runtime.remember
import androidx.compose.runtime.setValue
import androidx.compose.ui.test.assertIsDisplayed
import androidx.compose.ui.test.hasAnyAncestor
import androidx.compose.ui.test.hasScrollAction
import androidx.compose.ui.test.hasSetTextAction
import androidx.compose.ui.test.hasTestTag
import androidx.compose.ui.test.hasText
import androidx.compose.ui.test.junit4.v2.createAndroidComposeRule
import androidx.compose.ui.test.onNodeWithTag
import androidx.compose.ui.test.performScrollToNode
import androidx.compose.ui.test.performTextInput
import androidx.compose.ui.test.performTextReplacement
import androidx.test.espresso.Espresso
import androidx.test.ext.junit.runners.AndroidJUnit4
import java.time.LocalDate
import java.util.concurrent.atomic.AtomicInteger
import org.junit.Assert.assertEquals
import org.junit.Assert.assertTrue
import org.junit.Rule
import org.junit.Test
import org.junit.runner.RunWith
import za.org.congregationassistant.data.FieldServiceMonth
import za.org.congregationassistant.data.FieldServiceReport
import za.org.congregationassistant.data.TerritoryGroup
import za.org.congregationassistant.ui.AppUiState
import za.org.congregationassistant.ui.FieldServiceDraftState
import za.org.congregationassistant.ui.theme.CongregationAssistantTheme

/**
 * Verifies that isolating group report drafts in [FieldServiceDraftState] and memoizing derived
 * collections/summaries in [FieldServiceScreen] prevents typing from recomposing the parent root
 * or [FieldServiceSummaryCard], while keeping unsaved edits across search, reload, and rotation.
 */
@RunWith(AndroidJUnit4::class)
class FieldServiceDraftRecompositionTest {
    @get:Rule
    val composeRule = createAndroidComposeRule<ComponentActivity>()

    private fun sampleMonth(davidRemarks: String? = null): FieldServiceMonth = FieldServiceMonth(
        month = 11,
        year = 2026,
        reports = listOf(
            FieldServiceReport(
                id = "r-david",
                participantId = "p-david",
                displayName = "David Mokoena",
                groupId = 1,
                month = 11,
                year = 2026,
                ministry = true,
                bibleStudies = 1,
                hours = "50",
                pioneerAux = false,
                remarks = davidRemarks,
                pioneerStatus = "regular",
                participantActive = true,
                canEdit = true,
            ),
            FieldServiceReport(
                id = null,
                participantId = "p-sarah",
                displayName = "Sarah van der Merwe",
                groupId = 1,
                month = 11,
                year = 2026,
                ministry = false,
                bibleStudies = 0,
                hours = null,
                pioneerAux = false,
                remarks = null,
                pioneerStatus = "none",
                participantActive = true,
                canEdit = true,
            ),
        ),
        groups = listOf(TerritoryGroup(id = 1, label = "Group 1")),
        groupLeaderAccess = false,
        ownGroupId = 1,
    )

    @Test
    fun typingDoesNotRecomposeParentOrSummaryAndDraftsSurviveSearchReloadAndRotation() {
        var appState by mutableStateOf(AppUiState(loading = false, fieldService = sampleMonth()))
        var draftState by mutableStateOf(FieldServiceDraftState())
        var rotationEpoch by mutableIntStateOf(0)
        val parentCompositions = AtomicInteger(0)
        val summaryCompositions = AtomicInteger(0)

        composeRule.setContent {
            // Mirrors CongregationAssistantApp / OpenedApp reading AppUiState while deferring
            // draft snapshot reads to FieldServiceScreen via a reader lambda.
            val currentState = appState
            val epoch = rotationEpoch
            SideEffect { parentCompositions.incrementAndGet() }
            CongregationAssistantTheme {
                CompositionLocalProvider(
                    LocalFieldServiceSummaryCompositionCounter provides {
                        summaryCompositions.incrementAndGet()
                    },
                ) {
                    key(epoch) {
                        FieldServiceScreen(
                            month = currentState.fieldService,
                            year = 2026,
                            monthValue = 11,
                            loading = false,
                            saving = false,
                            canWrite = true,
                            onRefresh = {},
                            onSelectPeriod = { _, _ -> },
                            onSave = {},
                            today = LocalDate.of(2026, 12, 2),
                            readGroupDraftState = remember { { draftState } },
                            onUpdateGroupDraft = { month, updated ->
                                val next = draftState.withDraft(month, updated)
                                draftState = next
                                val unsaved = next.hasUnsaved()
                                if (appState.fieldServiceUnsaved != unsaved) {
                                    appState = appState.copy(fieldServiceUnsaved = unsaved)
                                }
                            },
                            onDiscardGroupDrafts = {
                                draftState = FieldServiceDraftState()
                                if (appState.fieldServiceUnsaved) {
                                    appState = appState.copy(fieldServiceUnsaved = false)
                                }
                            },
                        )
                    }
                }
            }
        }

        composeRule.waitForIdle()
        val initialSummaryCount = summaryCompositions.get()
        assertTrue("Expected summary card to compose initially", initialSummaryCount >= 1)

        val davidCard = hasTestTag(fieldServiceReportCardTag("p-david"))
        composeRule.onNode(hasScrollAction()).performScrollToNode(davidCard)
        val remarksField = hasAnyAncestor(davidCard) and hasSetTextAction() and hasText("Remarks")

        // First edit transitions fieldServiceUnsaved from false -> true (at most one parent update).
        composeRule.onNode(remarksField).performTextInput("H")
        composeRule.waitForIdle()
        val parentAfterFirstChar = parentCompositions.get()
        val summaryAfterFirstChar = summaryCompositions.get()

        // Subsequent keystrokes must not recompose the parent root or the S-1 summary card.
        for (ch in listOf("e", "l", "l", "o")) {
            composeRule.onNode(remarksField).performTextInput(ch)
            composeRule.waitForIdle()
        }
        assertEquals(parentAfterFirstChar, parentCompositions.get())
        assertEquals(summaryAfterFirstChar, summaryCompositions.get())
        assertEquals("Hello", draftState.drafts["p-david"]?.remarks)

        // With the keyboard open, the list goes back to the field that is being typed in.
        Espresso.closeSoftKeyboard()
        // Search filtering hides David's card; clearing search restores the edited text.
        composeRule.onNode(hasScrollAction()).performScrollToNode(hasTestTag(FIELD_SERVICE_SEARCH_TAG))
        composeRule.onNodeWithTag(FIELD_SERVICE_SEARCH_TAG).performTextReplacement("Sarah")
        composeRule.waitForIdle()
        composeRule.onNodeWithTag(FIELD_SERVICE_SEARCH_TAG).performTextReplacement("")
        Espresso.closeSoftKeyboard()
        composeRule.waitForIdle()
        composeRule.onNode(hasScrollAction()).performScrollToNode(davidCard)
        composeRule.onNode(hasAnyAncestor(davidCard) and hasText("Hello")).assertIsDisplayed()

        // Reloading the same month preserves David's draft.
        composeRule.runOnUiThread {
            val reloaded = sampleMonth()
            draftState = draftState.prunedFor(reloaded)
            appState = appState.copy(fieldService = reloaded)
        }
        composeRule.waitForIdle()
        composeRule.onNode(hasAnyAncestor(davidCard) and hasText("Hello")).assertIsDisplayed()

        // Recreating FieldServiceScreen (as on rotation) preserves hoisted drafts.
        composeRule.runOnUiThread { rotationEpoch += 1 }
        composeRule.waitForIdle()
        composeRule.onNode(hasScrollAction()).performScrollToNode(davidCard)
        composeRule.onNode(hasAnyAncestor(davidCard) and hasText("Hello")).assertIsDisplayed()
    }
}

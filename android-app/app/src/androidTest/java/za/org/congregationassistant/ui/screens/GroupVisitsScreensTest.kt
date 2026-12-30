package za.org.congregationassistant.ui.screens

import androidx.activity.ComponentActivity
import androidx.compose.runtime.getValue
import androidx.compose.runtime.mutableStateOf
import androidx.compose.runtime.setValue
import androidx.compose.ui.test.assertCountEquals
import androidx.compose.ui.test.hasText
import androidx.compose.ui.test.junit4.v2.createAndroidComposeRule
import androidx.compose.ui.test.onAllNodesWithText
import androidx.compose.ui.test.onNodeWithTag
import androidx.compose.ui.test.onNodeWithText
import androidx.compose.ui.test.performClick
import androidx.compose.ui.test.performScrollTo
import androidx.test.ext.junit.runners.AndroidJUnit4
import org.junit.Assert.assertEquals
import org.junit.Assert.assertTrue
import org.junit.Rule
import org.junit.Test
import org.junit.runner.RunWith
import za.org.congregationassistant.data.FieldServiceMeetingGroup
import za.org.congregationassistant.data.GeneratedGroupVisit
import za.org.congregationassistant.data.GroupVisit
import za.org.congregationassistant.data.GroupVisitGenerateRequest
import za.org.congregationassistant.data.GroupVisitGenerateResult
import za.org.congregationassistant.data.GroupVisitsBundle
import za.org.congregationassistant.data.ShepherdingStatus
import za.org.congregationassistant.ui.GroupVisitDialog
import za.org.congregationassistant.ui.GroupVisitsUiState
import za.org.congregationassistant.ui.theme.CongregationAssistantTheme

/**
 * More > Shepherding > Group visits as WordPress sends it (admin mode itself needs a screen
 * lock an emulator hasn't got): a Service Overseer gets group visits alone, a Coordinator
 * switches to them, and a generated rotation is saved only after a preview of those choices.
 */
@RunWith(AndroidJUnit4::class)
class GroupVisitsScreensTest {
    @get:Rule
    val composeRule = createAndroidComposeRule<ComponentActivity>()

    private val bundle = GroupVisitsBundle(
        today = "2030-01-09",
        from = "2029-01-09",
        to = "2031-07-13",
        groups = listOf(FieldServiceMeetingGroup(1, "Group 1"), FieldServiceMeetingGroup(2, "Group 2")),
        visits = listOf(
            GroupVisit(
                id = "gv-1",
                rowVersion = 1,
                groupId = 2,
                groupName = "Group 2",
                startDate = "2030-01-12",
                endDate = "2030-01-13",
                status = ShepherdingStatus.PLANNED,
                notes = null,
            ),
        ),
    )

    @Test
    fun serviceOverseerSeesGroupVisitsWithoutTheCallsSection() {
        val opened = mutableListOf<GroupVisitDialog>()
        var callsRefreshed = 0
        composeRule.setContent {
            CongregationAssistantTheme(darkTheme = false) {
                ShepherdingScreen(
                    state = null,
                    onRefresh = { callsRefreshed += 1 },
                    onOpen = {},
                    onMarkDone = {},
                    canManageCalls = false,
                    canManageGroupVisits = true,
                    groupVisitsState = GroupVisitsUiState(bundle = bundle),
                    onOpenGroupVisit = { opened += it },
                )
            }
        }
        composeRule.onNodeWithText("Service Overseer visit · Group 2").assertExists()
        composeRule.onAllNodesWithText("Calls").assertCountEquals(0)
        composeRule.onNodeWithTag(ADD_GROUP_VISIT_TAG).performClick()
        composeRule.onNodeWithText("Edit").performClick()
        composeRule.runOnIdle {
            assertEquals(listOf(GroupVisitDialog.Add, GroupVisitDialog.Edit("gv-1")), opened)
            assertEquals(0, callsRefreshed)
        }
    }

    @Test
    fun coordinatorSwitchesToGroupVisitsAndLoadsThem() {
        var groupVisitsState by mutableStateOf<GroupVisitsUiState?>(null)
        var groupVisitLoads = 0
        composeRule.setContent {
            CongregationAssistantTheme(darkTheme = false) {
                ShepherdingScreen(
                    state = null,
                    onRefresh = {},
                    onOpen = {},
                    onMarkDone = {},
                    canManageCalls = true,
                    canManageGroupVisits = true,
                    groupVisitsState = groupVisitsState,
                    onRefreshGroupVisits = {
                        groupVisitLoads += 1
                        groupVisitsState = GroupVisitsUiState(bundle = bundle)
                    },
                )
            }
        }
        composeRule.onNodeWithText("Group visits").performClick()
        composeRule.onNodeWithText("Service Overseer visit · Group 2").assertExists()
        composeRule.runOnIdle { assertEquals(1, groupVisitLoads) }
    }

    @Test
    fun generatedRotationIsSavedOnlyAfterAPreviewOfTheSameChoices() {
        var state by mutableStateOf(GroupVisitsUiState(bundle = bundle, dialog = GroupVisitDialog.Generate))
        val previews = mutableListOf<GroupVisitGenerateRequest>()
        val saves = mutableListOf<GroupVisitGenerateRequest>()
        composeRule.setContent {
            CongregationAssistantTheme(darkTheme = false) {
                GroupVisitsDialogs(
                    state = state,
                    onDismiss = {},
                    onSave = { _, _ -> },
                    onDelete = {},
                    onPreviewGenerate = { request ->
                        previews += request
                        state = state.copy(
                            preview = GroupVisitGenerateResult(
                                saved = false,
                                visits = listOf(
                                    GeneratedGroupVisit(1, "Group 1", "2030-01-12", "2030-01-13", ShepherdingStatus.PLANNED),
                                ),
                                skippedEvents = emptyList(),
                                alreadyPlanned = listOf(
                                    GeneratedGroupVisit(2, "Group 2", "2030-02-09", "2030-02-10", ShepherdingStatus.PLANNED),
                                ),
                            ),
                        )
                    },
                    onConfirmGenerate = { saves += it },
                    onExportPdf = { _, _ -> },
                )
            }
        }
        composeRule.onNodeWithText("Save schedule").performClick()
        composeRule.onNodeWithText(GROUP_VISITS_PREVIEW_FIRST_MESSAGE).assertExists()
        composeRule.runOnIdle { assertTrue(saves.isEmpty()) }

        composeRule.onNodeWithText("Preview dates").performScrollTo().performClick()
        composeRule.onNode(hasText("Left out, already planned", substring = true)).performScrollTo().assertExists()
        composeRule.onNodeWithText("Save schedule").performClick()
        composeRule.runOnIdle {
            assertEquals(1, previews.size)
            assertEquals(listOf(previews.single().copy(save = true)), saves)
        }

        // Other choices hide that preview, and Save asks for a new one.
        composeRule.onNodeWithText("Reverse order").performScrollTo().performClick()
        composeRule.onAllNodesWithText("Left out, already planned", substring = true).assertCountEquals(0)
        composeRule.onNodeWithText("Save schedule").performClick()
        composeRule.onNodeWithText(GROUP_VISITS_PREVIEW_FIRST_MESSAGE).assertExists()
        composeRule.runOnIdle { assertEquals(1, saves.size) }
    }
}

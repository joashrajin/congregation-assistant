package za.org.congregationassistant.ui.screens

import androidx.activity.ComponentActivity
import androidx.compose.ui.test.assertCountEquals
import androidx.compose.ui.test.assertIsDisplayed
import androidx.compose.ui.test.assertIsNotEnabled
import androidx.compose.ui.test.assertTextEquals
import androidx.compose.ui.test.hasAnyAncestor
import androidx.compose.ui.test.hasContentDescription
import androidx.compose.ui.test.hasScrollAction
import androidx.compose.ui.test.hasSetTextAction
import androidx.compose.ui.test.hasTestTag
import androidx.compose.ui.test.hasText
import androidx.compose.ui.test.junit4.v2.createAndroidComposeRule
import androidx.compose.ui.test.onAllNodesWithContentDescription
import androidx.compose.ui.test.onAllNodesWithTag
import androidx.compose.ui.test.onAllNodesWithText
import androidx.compose.ui.test.onNodeWithContentDescription
import androidx.compose.ui.test.onFirst
import androidx.compose.ui.test.onNodeWithTag
import androidx.compose.ui.test.onNodeWithText
import androidx.compose.ui.test.performClick
import androidx.compose.ui.test.performScrollTo
import androidx.compose.ui.test.performScrollToNode
import androidx.compose.ui.test.performTextInput
import androidx.compose.ui.test.performTextReplacement
import androidx.test.ext.junit.runners.AndroidJUnit4
import androidx.compose.runtime.mutableStateOf
import org.junit.Assert.assertEquals
import org.junit.Rule
import org.junit.Test
import org.junit.runner.RunWith
import za.org.congregationassistant.data.Appointment
import za.org.congregationassistant.data.Clearable
import za.org.congregationassistant.data.FieldServiceArrangement
import za.org.congregationassistant.data.FieldServiceArrangementSave
import za.org.congregationassistant.data.FieldServiceConductorCandidate
import za.org.congregationassistant.data.FieldServiceDateSave
import za.org.congregationassistant.data.FieldServiceMeeting
import za.org.congregationassistant.data.FieldServiceMeetingGroup
import za.org.congregationassistant.data.FieldServiceMeetingStatus
import za.org.congregationassistant.data.FieldServiceMeetingType
import za.org.congregationassistant.data.FieldServiceMeetingsBundle
import za.org.congregationassistant.data.FieldServiceRotationConductor
import za.org.congregationassistant.ui.FieldServiceMeetingDialog
import za.org.congregationassistant.ui.FieldServiceMeetingsUiState
import za.org.congregationassistant.ui.theme.CongregationAssistantTheme

/**
 * More > Field service meetings with whole-congregation meetings and brothers who take turns
 * (plugin 0.1.207): the rotation is built with buttons, a date whose brother is away offers
 * another conductor at once, and a Group Overseer sees whole-congregation meetings read-only.
 */
@RunWith(AndroidJUnit4::class)
class FieldServiceMeetingsRotationTest {
    @get:Rule
    val composeRule = createAndroidComposeRule<ComponentActivity>()

    private val oneConductor = FieldServiceArrangement(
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

    private val wholeCongregation = oneConductor.copy(
        id = "arr-sun",
        groupId = 0,
        groupName = "Whole congregation",
        weekday = 7,
        startTime = "09:30",
        conductorParticipantId = null,
        conductorName = null,
        conductorRotation = listOf(
            FieldServiceRotationConductor("elder-1", "Alan Elder"),
            FieldServiceRotationConductor("servant-2", "Ben Servant"),
        ),
        rotationStartDate = "2030-01-13",
    )

    private fun date(key: String, arrangement: FieldServiceArrangement, date: String, name: String, away: Boolean) = FieldServiceMeeting(
        key = key,
        arrangementId = arrangement.id,
        overrideId = null,
        rowVersion = null,
        date = date,
        status = FieldServiceMeetingStatus.SCHEDULED,
        changed = false,
        detailsChanged = false,
        groupId = arrangement.groupId,
        groupName = arrangement.groupName,
        startTime = arrangement.startTime,
        locationLabel = arrangement.locationLabel,
        conductorParticipantId = "id-$name",
        conductorName = name,
        zoomUrl = null,
        locationNotes = null,
        conductorFromRotation = true,
        conductorAway = away,
    )

    private val awayDate = date("arr-sat|2030-01-12", oneConductor, "2030-01-12", "Ben Servant", away = true)
    private val wholeAwayDate = date("arr-sun|2030-01-13", wholeCongregation, "2030-01-13", "Alan Elder", away = true)

    private val bundle = FieldServiceMeetingsBundle(
        today = "2030-01-09",
        from = "2030-01-09",
        to = "2030-02-19",
        canManageAllGroups = false,
        groups = listOf(FieldServiceMeetingGroup(1, "Group 1")),
        arrangements = listOf(oneConductor, wholeCongregation),
        meetings = listOf(awayDate, wholeAwayDate),
        candidates = listOf(
            FieldServiceConductorCandidate("elder-1", "Alan Elder", 1, Appointment.ELDER),
            FieldServiceConductorCandidate("servant-2", "Ben Servant", 1, Appointment.MINISTERIAL_SERVANT),
            FieldServiceConductorCandidate("elder-3", "Carl Elder", 2, Appointment.ELDER),
        ),
    )

    @Test
    fun takeTurns_buildsTheOrderWithButtonsAndSendsOnlyTheRotation() {
        val saves = mutableListOf<FieldServiceArrangementSave>()
        composeRule.setContent {
            CongregationAssistantTheme(darkTheme = false) {
                FieldServiceMeetingDialogs(
                    state = FieldServiceMeetingsUiState(bundle = bundle, dialog = FieldServiceMeetingDialog.EditArrangement("arr-sat")),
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
        composeRule.onNodeWithText("Take turns").performScrollTo().performClick()
        // The one brother chosen so far takes the first turn.
        composeRule.onNodeWithText("1. Alan Elder").performScrollTo().assertExists()
        composeRule.onNodeWithContentDescription("Move Alan Elder up").assertIsNotEnabled()
        composeRule.onNodeWithText(ROTATION_TOO_FEW_MESSAGE).assertDoesNotExist()
        composeRule.onNodeWithContentDescription("Add Ben Servant").performScrollTo().performClick()
        composeRule.onNodeWithContentDescription("Add Carl Elder").performScrollTo().performClick()
        composeRule.onNodeWithText("3. Carl Elder").performScrollTo().assertExists()
        composeRule.onNodeWithContentDescription("Move Carl Elder up").performScrollTo().performClick()
        composeRule.onNodeWithText("2. Carl Elder").performScrollTo().assertExists()
        composeRule.onNodeWithText("3. Ben Servant").performScrollTo().assertExists()
        // Everyone is in the list: nobody left to add.
        composeRule.onAllNodesWithContentDescription("Add Ben Servant").assertCountEquals(0)
        composeRule.onNodeWithText(ROTATION_NEXT_MEETING_LINE).performScrollTo().assertExists()
        composeRule.onNodeWithText("Save").performClick()
        composeRule.runOnIdle {
            assertEquals(
                listOf(FieldServiceArrangementSave(id = "arr-sat", rowVersion = 3, conductorRotation = listOf("elder-1", "elder-3", "servant-2"))),
                saves,
            )
        }
    }

    @Test
    fun awayDate_saysSoAndOffersAnotherConductorWhileWholeCongregationIsReadOnly() {
        val opened = mutableListOf<FieldServiceMeetingDialog>()
        composeRule.setContent {
            CongregationAssistantTheme(darkTheme = false) {
                FieldServiceMeetingsScreen(state = FieldServiceMeetingsUiState(bundle = bundle), onRefresh = {}, onOpen = { opened += it })
            }
        }
        val list = composeRule.onNode(hasScrollAction())
        // The repeating meetings come under their heading and their type, named by how they repeat.
        composeRule.onNodeWithText(REPEATING_MEETINGS_HEADING).assertExists()
        composeRule.onNodeWithTag(meetingTypeHeadingTag(FieldServiceMeetingType.MIDWEEK)).assertExists()
        composeRule.onNodeWithText("Every Saturday at 08:30").assertExists()
        composeRule.onAllNodesWithContentDescription("Edit: Every Saturday at 08:30, Group 1").assertCountEquals(1)
        // A Group Overseer sees the whole congregation's weekly meeting, without Edit or Retire.
        list.performScrollToNode(hasText("Taking turns: Alan Elder, Ben Servant"))
        composeRule.onNodeWithText("Every Sunday at 09:30").assertExists()
        composeRule.onAllNodesWithContentDescription("Edit: Every Sunday at 09:30, Whole congregation").assertCountEquals(0)
        composeRule.onAllNodesWithText(WHOLE_CONGREGATION_READ_ONLY_MESSAGE).onFirst().assertExists()
        list.performScrollToNode(hasText("Ben Servant’s turn, but he is away"))
        composeRule.onNodeWithText(CONDUCTOR_AWAY_BADGE).assertExists()
        composeRule.onNodeWithTag(FIELD_SERVICE_MEETING_AWAY_CHANGE_TAG).performScrollTo().performClick()
        // The whole congregation's away date is said too, but only those who manage every group can change it.
        list.performScrollToNode(hasText("Alan Elder’s turn, but he is away"))
        composeRule.onNodeWithText("Conductor away").assertExists()
        composeRule.onAllNodesWithTag(FIELD_SERVICE_MEETING_AWAY_CHANGE_TAG).assertCountEquals(1)
        composeRule.onAllNodes(hasContentDescription("Whole congregation", substring = true)).assertCountEquals(0)
        composeRule.runOnIdle { assertEquals(listOf<FieldServiceMeetingDialog>(FieldServiceMeetingDialog.ChangeOverseer("arr-sat", awayDate.key)), opened) }
        // From the repeating meeting too, to choose the date there; never for a meeting that is read-only.
        composeRule.onAllNodesWithContentDescription("Change overseer: Every Sunday at 09:30, Whole congregation").assertCountEquals(0)
        list.performScrollToNode(hasContentDescription("Change overseer: Every Saturday at 08:30, Group 1"))
        composeRule.onNodeWithContentDescription("Change overseer: Every Saturday at 08:30, Group 1").performClick()
        composeRule.runOnIdle { assertEquals(FieldServiceMeetingDialog.ChangeOverseer("arr-sat"), opened.last()) }
    }

    @Test
    fun changeOverseer_choosesTheDateThenTheBrotherAndSendsNothingElse() {
        val next = date("arr-sat|2030-01-19", oneConductor, "2030-01-19", "Alan Elder", away = false).copy(conductorParticipantId = "elder-1")
        val dates = bundle.copy(meetings = listOf(awayDate.copy(conductorParticipantId = "servant-2"), next))
        val state = mutableStateOf(
            FieldServiceMeetingsUiState(bundle = dates, dialog = FieldServiceMeetingDialog.ChangeOverseer("arr-sat")),
        )
        val saves = mutableListOf<FieldServiceDateSave>()
        composeRule.setContent {
            CongregationAssistantTheme(darkTheme = false) {
                FieldServiceMeetingDialogs(
                    state = state.value,
                    onDismiss = {},
                    onSaveArrangement = { _, _ -> },
                    onRetireArrangement = {},
                    onSaveDate = { _, save -> saves += save },
                    onConfirmDate = { _, _ -> },
                    onOpen = {},
                    onRefresh = {},
                )
            }
        }
        // The first date is chosen, and it says who has it now.
        composeRule.onNodeWithTag(CHANGE_OVERSEER_NOW_TAG).performScrollTo().assertTextEquals("Now: Ben Servant, who is away that day")
        composeRule.onNodeWithText("Save").performClick()
        composeRule.onNodeWithText(OVERSEER_MISSING_MESSAGE).assertIsDisplayed()
        composeRule.runOnIdle { assertEquals(emptyList<FieldServiceDateSave>(), saves) }

        composeRule.onNodeWithText("${friendlyDate("2030-01-19")} — Alan Elder").performScrollTo().performClick()
        composeRule.onNodeWithTag(CHANGE_OVERSEER_NOW_TAG).performScrollTo().assertTextEquals("Now: Alan Elder")
        // The brother who has the date is not offered, and neither is "No conductor".
        composeRule.onAllNodesWithText("Alan Elder").assertCountEquals(0)
        composeRule.onAllNodesWithText("No conductor").assertCountEquals(0)
        composeRule.onNodeWithText("Carl Elder").performScrollTo().performClick()
        composeRule.onNodeWithText("Save").performClick()
        composeRule.runOnIdle {
            assertEquals(
                listOf(FieldServiceDateSave(arrangementId = "arr-sat", date = "2030-01-19", conductorParticipantId = Clearable("elder-3"))),
                saves,
            )
        }

        // Someone else cancelled that date meanwhile: no other date is chosen for the person, and nothing can be saved.
        state.value = state.value.copy(bundle = dates.copy(meetings = dates.meetings.take(1)))
        composeRule.onNodeWithTag(CHANGE_OVERSEER_NOW_TAG).assertDoesNotExist()
        composeRule.onNodeWithText("Save").assertIsNotEnabled()
    }

    @Test
    fun wholeCongregation_isTheFirstGroupChoiceForThoseWhoManageEveryGroup() {
        val saves = mutableListOf<FieldServiceArrangementSave>()
        composeRule.setContent {
            CongregationAssistantTheme(darkTheme = false) {
                FieldServiceMeetingDialogs(
                    state = FieldServiceMeetingsUiState(
                        bundle = bundle.copy(canManageAllGroups = true),
                        dialog = FieldServiceMeetingDialog.AddArrangement,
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
        composeRule.onNodeWithText("Whole congregation").performScrollTo().performClick()
        composeRule.onNodeWithText("Sunday").performScrollTo().performClick()
        // The time is entered in the time dialog: two number boxes, hour first, and no ":" to type.
        composeRule.onNodeWithTag(MEETING_TIME_FIELD_TAG).performScrollTo().assertTextEquals(CHOOSE_MEETING_TIME_LABEL).performClick()
        val timeBoxes = composeRule.onAllNodes(hasSetTextAction() and hasAnyAncestor(hasTestTag(MEETING_TIME_DIALOG_TAG)))
        timeBoxes.assertCountEquals(2)
        timeBoxes[0].performTextReplacement("9")
        timeBoxes[1].performTextReplacement("30")
        composeRule.onNodeWithText("OK").assertIsDisplayed().performClick()
        composeRule.onNodeWithTag(MEETING_TIME_FIELD_TAG).assertTextEquals("09:30")
        composeRule.onNodeWithText("Where").performScrollTo().performTextInput("Kingdom Hall")
        composeRule.onNodeWithText("Add").performClick()
        composeRule.runOnIdle {
            assertEquals(
                listOf(FieldServiceArrangementSave(groupId = 0, weekday = 7, startTime = "09:30", locationLabel = "Kingdom Hall")),
                saves,
            )
        }
    }
}

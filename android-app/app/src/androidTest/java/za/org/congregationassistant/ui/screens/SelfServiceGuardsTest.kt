package za.org.congregationassistant.ui.screens

import androidx.activity.ComponentActivity
import androidx.compose.runtime.getValue
import androidx.compose.runtime.mutableStateOf
import androidx.compose.runtime.setValue
import androidx.compose.ui.test.assertIsDisplayed
import androidx.compose.ui.test.assertIsEnabled
import androidx.compose.ui.test.assertIsNotEnabled
import androidx.compose.ui.test.hasAnyAncestor
import androidx.compose.ui.test.hasScrollAction
import androidx.compose.ui.test.hasTestTag
import androidx.compose.ui.test.hasText
import androidx.compose.ui.test.junit4.StateRestorationTester
import androidx.compose.ui.test.junit4.v2.createAndroidComposeRule
import androidx.compose.ui.test.onNodeWithTag
import androidx.compose.ui.test.onNodeWithText
import androidx.compose.ui.test.performClick
import androidx.compose.ui.test.performScrollToNode
import androidx.test.ext.junit.runners.AndroidJUnit4
import java.time.LocalDate
import org.junit.Assert.assertEquals
import org.junit.Rule
import org.junit.Test
import org.junit.runner.RunWith
import za.org.congregationassistant.data.OwnAssignment
import za.org.congregationassistant.data.OwnAssignments
import za.org.congregationassistant.data.OwnNotice
import za.org.congregationassistant.data.OwnPublicTalkAssignment
import za.org.congregationassistant.data.PersonalTerritoriesState
import za.org.congregationassistant.data.SelfService
import za.org.congregationassistant.data.TerritoryRequest
import za.org.congregationassistant.ui.TerritoryDialog
import za.org.congregationassistant.ui.theme.CongregationAssistantTheme

@RunWith(AndroidJUnit4::class)
class SelfServiceGuardsTest {
    @get:Rule
    val composeRule = createAndroidComposeRule<ComponentActivity>()

    @Test
    fun overviewHeaderAndComingUp_withdrawNoticeConfirmsPreservesStateAndDisablesWhileSaving() {
        val restorationTester = StateRestorationTester(composeRule)
        val headerTarget = "midweek:w-1:p-1:student"
        val comingUpTarget = "talk:talk-1:chairman"
        val withdrawn = mutableListOf<String>()
        var noticeSaving by mutableStateOf(false)
        val assignments = OwnAssignments(
            from = "2030-01-01",
            to = "2030-03-31",
            assignments = listOf(
                OwnAssignment(
                    weekId = "w-1",
                    meetingDate = "2030-01-17",
                    cancelled = false,
                    partId = "p-1",
                    section = "treasures",
                    partNumber = 3,
                    title = "Bible Reading",
                    role = "student",
                    assignmentId = "a-1",
                    roleLabel = "Student",
                ),
            ),
            supportAssignments = emptyList(),
            serviceAssignments = emptyList(),
            publicTalkAssignments = listOf(
                OwnPublicTalkAssignment(
                    talkId = "talk-1",
                    date = "2030-01-20",
                    talkNumber = 42,
                    title = "A Hopeful Future",
                    status = "planned",
                    role = "chairman",
                    roleLabel = "Chairman",
                ),
            ),
            selfService = SelfService(
                today = "2030-01-02",
                awayDates = true,
                noticeMinDays = 3,
                reasonMaxLength = 200,
                noticeTargets = emptyMap(),
                notices = listOf(
                    OwnNotice(id = "n-header", target = headerTarget, date = "2030-01-17", seen = false),
                    OwnNotice(id = "n-row", target = comingUpTarget, date = "2030-01-20", seen = false),
                ),
            ),
        )

        restorationTester.setContent {
            CongregationAssistantTheme(darkTheme = false) {
                AssignmentsScreen(
                    assignments = assignments,
                    loading = false,
                    schedule = null,
                    siteToday = LocalDate.parse("2030-01-02"),
                    onSendNotice = { _, _ -> },
                    onWithdrawNotice = { withdrawn += it },
                    noticeSaving = noticeSaving,
                )
            }
        }

        // Overview header card: tapping "I can do it after all" opens the confirmation dialog without withdrawing.
        composeRule.onNodeWithTag(withdrawNoticeTag(headerTarget)).performClick()
        composeRule.runOnIdle { assertEquals(emptyList<String>(), withdrawn) }
        composeRule.onNodeWithTag(WITHDRAW_NOTICE_DIALOG_TAG).assertIsDisplayed()
        composeRule.onNodeWithText(WITHDRAW_NOTICE_DIALOG_TITLE).assertIsDisplayed()
        composeRule.onNodeWithText(
            "Tell the scheduler you can do Bible Reading on Thursday 17 January after all?",
        ).assertIsDisplayed()

        // Dialog state survives configuration changes.
        restorationTester.emulateSavedInstanceStateRestore()
        composeRule.onNodeWithTag(WITHDRAW_NOTICE_DIALOG_TAG).assertIsDisplayed()

        // Confirm action is disabled while noticeSaving is active.
        composeRule.runOnIdle { noticeSaving = true }
        composeRule.onNodeWithTag(WITHDRAW_NOTICE_CONFIRM_TAG).assertIsNotEnabled()
        composeRule.runOnIdle { noticeSaving = false }
        composeRule.onNodeWithTag(WITHDRAW_NOTICE_CONFIRM_TAG).assertIsEnabled()

        // Cancel leaves the notice open and makes no API call.
        composeRule.onNodeWithTag(WITHDRAW_NOTICE_CANCEL_TAG).performClick()
        composeRule.onNodeWithTag(WITHDRAW_NOTICE_DIALOG_TAG).assertDoesNotExist()
        composeRule.runOnIdle { assertEquals(emptyList<String>(), withdrawn) }

        // Confirming from the Overview header card invokes onWithdrawNotice once and closes the dialog.
        composeRule.onNodeWithTag(withdrawNoticeTag(headerTarget)).performClick()
        composeRule.onNodeWithTag(WITHDRAW_NOTICE_CONFIRM_TAG).performClick()
        composeRule.onNodeWithTag(WITHDRAW_NOTICE_DIALOG_TAG).assertDoesNotExist()
        composeRule.runOnIdle { assertEquals(listOf("n-header"), withdrawn) }

        // Coming-up row: tapping "I can do it after all" also opens the confirmation dialog first.
        composeRule.onNode(hasScrollAction()).performScrollToNode(hasTestTag(withdrawNoticeTag(comingUpTarget)))
        composeRule.onNodeWithTag(withdrawNoticeTag(comingUpTarget)).performClick()
        composeRule.runOnIdle { assertEquals(listOf("n-header"), withdrawn) }
        composeRule.onNodeWithTag(WITHDRAW_NOTICE_DIALOG_TAG).assertIsDisplayed()
        composeRule.onNodeWithText(
            "Tell the scheduler you can do Chairman on Sunday 20 January after all?",
        ).assertIsDisplayed()
        composeRule.onNodeWithTag(WITHDRAW_NOTICE_CONFIRM_TAG).performClick()
        composeRule.onNodeWithTag(WITHDRAW_NOTICE_DIALOG_TAG).assertDoesNotExist()
        composeRule.runOnIdle { assertEquals(listOf("n-header", "n-row"), withdrawn) }
    }

    @Test
    fun myTerritories_openRequestShowsPendingCardAndRestoresButtonWhenResolved() {
        val openRequest = TerritoryRequest(
            id = "req-open",
            territoryId = null,
            territoryNumber = null,
            territoryLocality = null,
            groupId = 2,
            status = "open",
            note = "Near home",
            createdAt = "2030-01-10 08:00:00",
            updatedAt = "2030-01-10 08:00:00",
            resolvedAt = null,
        )
        val approvedRequest = TerritoryRequest(
            id = "req-approved",
            territoryId = "terr-12",
            territoryNumber = 12,
            territoryLocality = "Riverside",
            groupId = 2,
            status = "approved",
            note = null,
            createdAt = "2030-01-01 08:00:00",
            updatedAt = "2030-01-02 08:00:00",
            resolvedAt = "2030-01-02 08:00:00",
        )
        var personal by mutableStateOf(
            PersonalTerritoriesState(
                today = "2030-01-12",
                groupId = 2,
                cards = emptyList(),
                requests = listOf(openRequest, approvedRequest),
            ),
        )
        val openedDialogs = mutableListOf<TerritoryDialog>()

        composeRule.setContent {
            CongregationAssistantTheme(darkTheme = false) {
                TerritoriesScreen(
                    portfolio = null,
                    detailState = null,
                    loading = false,
                    onRefresh = {},
                    onOpenCard = {},
                    onCloseCard = {},
                    canSaveOffline = false,
                    personalTerritories = personal,
                    onOpenDialog = { openedDialogs += it },
                )
            }
        }

        // Open request hides the button and shows the pending InfoPanel alongside historical requests.
        composeRule.onNodeWithTag(PERSONAL_TERRITORY_REQUEST_BUTTON_TAG).assertDoesNotExist()
        composeRule.onNodeWithText("Request a personal territory").assertDoesNotExist()
        composeRule.onNodeWithTag(PERSONAL_TERRITORY_PENDING_CARD_TAG).assertIsDisplayed()
        composeRule.onNode(
            hasText(PERSONAL_TERRITORY_PENDING_TITLE) and hasAnyAncestor(hasTestTag(PERSONAL_TERRITORY_PENDING_CARD_TAG)),
        ).assertIsDisplayed()
        composeRule.onNode(
            hasText("Any free card: Pending — Near home") and hasAnyAncestor(hasTestTag(PERSONAL_TERRITORY_PENDING_CARD_TAG)),
        ).assertIsDisplayed()
        composeRule.onNodeWithText("Territory 12: Approved").assertIsDisplayed()

        // Once no open request remains, the pending card disappears and the request button works normally.
        composeRule.runOnIdle {
            personal = personal.copy(requests = listOf(approvedRequest))
        }
        composeRule.onNodeWithTag(PERSONAL_TERRITORY_PENDING_CARD_TAG).assertDoesNotExist()
        composeRule.onNodeWithTag(PERSONAL_TERRITORY_REQUEST_BUTTON_TAG).assertIsDisplayed().performClick()
        composeRule.runOnIdle {
            assertEquals(listOf(TerritoryDialog.RequestPersonal), openedDialogs)
        }
    }
}

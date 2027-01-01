package za.org.congregationassistant.ui.screens

import android.view.WindowManager
import android.view.inspector.WindowInspector
import androidx.activity.ComponentActivity
import androidx.compose.runtime.getValue
import androidx.compose.runtime.mutableStateOf
import androidx.compose.runtime.setValue
import androidx.compose.ui.test.assertIsDisplayed
import androidx.compose.ui.test.assertIsEnabled
import androidx.compose.ui.test.assertIsNotEnabled
import androidx.compose.ui.test.hasAnyAncestor
import androidx.compose.ui.test.hasClickAction
import androidx.compose.ui.test.hasScrollAction
import androidx.compose.ui.test.hasSetTextAction
import androidx.compose.ui.test.hasTestTag
import androidx.compose.ui.test.hasText
import androidx.compose.ui.test.junit4.StateRestorationTester
import androidx.compose.ui.test.junit4.v2.createAndroidComposeRule
import androidx.compose.ui.test.onNodeWithTag
import androidx.compose.ui.test.onNodeWithText
import androidx.compose.ui.test.performClick
import androidx.compose.ui.test.performScrollTo
import androidx.compose.ui.test.performScrollToNode
import androidx.compose.ui.test.performTextInput
import androidx.test.espresso.Espresso
import androidx.test.ext.junit.runners.AndroidJUnit4
import java.time.LocalDate
import java.time.format.DateTimeFormatter
import java.util.Locale
import org.junit.Assert.assertEquals
import org.junit.Assert.assertNull
import org.junit.Rule
import org.junit.Test
import org.junit.runner.RunWith
import za.org.congregationassistant.data.EmergencyFamilyDetail
import za.org.congregationassistant.data.PersonalTerritoriesState
import za.org.congregationassistant.data.PersonalTerritoryCard
import za.org.congregationassistant.data.TerritoryAccessMode
import za.org.congregationassistant.data.TerritoryCardSummary
import za.org.congregationassistant.data.TerritoryGroup
import za.org.congregationassistant.data.TerritoryPortfolio
import za.org.congregationassistant.data.TerritoryRequest
import za.org.congregationassistant.ui.EmergencyManageUiState
import za.org.congregationassistant.ui.TerritoryDialog
import za.org.congregationassistant.ui.TerritoryDialogUiState
import za.org.congregationassistant.ui.theme.CongregationAssistantTheme

/**
 * Verifies hoisted territory write dialog persistence, inline error recovery, in-flight guards,
 * background refresh survival, and configuration-change draft restoration.
 */
@RunWith(AndroidJUnit4::class)
class TerritoryDialogPersistenceTest {
    @get:Rule
    val composeRule = createAndroidComposeRule<ComponentActivity>()

    private val cardSummary = TerritoryCardSummary(
        territoryId = "terr-1",
        number = 1,
        locality = "Hollybank",
        allocationType = "group",
        allocationPurpose = "general",
        responsibleLabel = "Group 1",
        assignedDate = "2029-11-02",
        estimatedCompletionDate = null,
        hasPreview = false,
    )

    private val portfolio = TerritoryPortfolio(
        contractVersion = 1,
        congregationName = "Example",
        accessMode = TerritoryAccessMode.ALLOCATED,
        groups = listOf(TerritoryGroup(1, "Group 1")),
        cards = listOf(cardSummary),
    )

    private val personalCard = PersonalTerritoryCard(
        assignmentId = "asgn-1",
        territoryId = "terr-1",
        number = 1,
        locality = "Hollybank",
        groupId = 1,
        groupLabel = "Group 1",
        allocationPurpose = "personal",
        dateAssigned = "2029-12-01",
        dueDate = "2030-03-01",
        daysOut = 31,
        isDueSoon = false,
        isOverdue = false,
        hasPreview = false,
    )

    private val personalState = PersonalTerritoriesState(
        today = "2030-01-01",
        groupId = 1,
        cards = listOf(personalCard),
        requests = emptyList(),
    )

    private val openRequest = TerritoryRequest(
        id = "req-1",
        territoryId = "terr-1",
        territoryNumber = 1,
        territoryLocality = "Hollybank",
        groupId = 1,
        status = "open",
        note = "Saturday morning",
        createdAt = "2029-12-30 10:00:00",
        updatedAt = "2029-12-30 10:00:00",
        resolvedAt = null,
    )

    @Test
    fun requestTerritoryDialog_preservesNoteAndShowsTryAgainOnFailureThenRetries() {
        var dialogState by mutableStateOf<TerritoryDialogUiState?>(null)
        val submittedNotes = mutableListOf<String>()
        var failNext = true

        composeRule.setContent {
            CongregationAssistantTheme(darkTheme = false) {
                TerritoriesScreen(
                    portfolio = portfolio,
                    detailState = null,
                    loading = false,
                    onRefresh = {},
                    onOpenCard = {},
                    onCloseCard = {},
                    canRequest = true,
                    canSaveOffline = false,
                    dialogState = dialogState,
                    onOpenDialog = { dialogState = TerritoryDialogUiState(it) },
                    onCloseDialog = { dialogState = null },
                    onClearDialogError = { dialogState = dialogState?.copy(error = null) },
                    onRequestCard = { input ->
                        submittedNotes += input.note.orEmpty()
                        if (failNext) {
                            failNext = false
                            dialogState = dialogState?.copy(
                                saving = false,
                                error = "Couldn't reach WordPress. Check your connection and try again.",
                            )
                        } else {
                            dialogState = null
                        }
                    },
                )
            }
        }

        composeRule.onNode(hasText("Request a territory card") and hasClickAction()).performClick()
        composeRule.onNodeWithTag(TERRITORY_REQUEST_DIALOG_TAG).assertIsDisplayed()

        val inDialog = hasAnyAncestor(hasTestTag(TERRITORY_REQUEST_DIALOG_TAG))
        composeRule.onNode(hasSetTextAction() and inDialog).performTextInput("Need a compact map for Saturday")
        composeRule.onNode(hasText("Send request") and hasClickAction() and inDialog).performClick()

        // Failure keeps the dialog open with inline error, Try again button, and preserved note.
        composeRule.onNodeWithTag(TERRITORY_REQUEST_DIALOG_TAG).assertIsDisplayed()
        composeRule.onNodeWithTag(DIALOG_PROBLEM_TAG).assertIsDisplayed()
        composeRule.onNodeWithText("Couldn't reach WordPress. Check your connection and try again.").assertIsDisplayed()
        composeRule.onNode(hasText("Need a compact map for Saturday") and hasSetTextAction() and inDialog).assertIsDisplayed()
        composeRule.onNode(hasText("Try again") and hasClickAction() and inDialog).assertIsDisplayed().performClick()

        composeRule.runOnIdle {
            assertEquals(
                listOf("Need a compact map for Saturday", "Need a compact map for Saturday"),
                submittedNotes,
            )
        }
        composeRule.onNodeWithTag(TERRITORY_REQUEST_DIALOG_TAG).assertDoesNotExist()
    }

    @Test
    fun personalTerritoryRequestDialog_survivesBackgroundRefreshAndRotation() {
        val restorationTester = StateRestorationTester(composeRule)
        var personal by mutableStateOf(personalState)
        var dialogState by mutableStateOf<TerritoryDialogUiState?>(
            TerritoryDialogUiState(TerritoryDialog.RequestPersonal),
        )

        restorationTester.setContent {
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
                    dialogState = dialogState,
                    onOpenDialog = { dialogState = TerritoryDialogUiState(it) },
                    onCloseDialog = { dialogState = null },
                    onClearDialogError = { dialogState = dialogState?.copy(error = null) },
                )
            }
        }

        val inDialog = hasAnyAncestor(hasTestTag(PERSONAL_TERRITORY_REQUEST_DIALOG_TAG))
        composeRule.onNodeWithTag(PERSONAL_TERRITORY_REQUEST_DIALOG_TAG).assertIsDisplayed()
        composeRule.onNode(hasSetTextAction() and inDialog).performTextInput("Near library")

        // Background refresh replaces the cards list; the hoisted dialog and note stay intact.
        composeRule.runOnIdle {
            personal = personal.copy(
                cards = listOf(personalCard.copy(daysOut = 32)),
            )
        }
        composeRule.onNodeWithTag(PERSONAL_TERRITORY_REQUEST_DIALOG_TAG).assertIsDisplayed()
        composeRule.onNode(hasText("Near library") and hasSetTextAction() and inDialog).assertIsDisplayed()

        // Simulated configuration change / process state restore keeps dialog and typed note.
        restorationTester.emulateSavedInstanceStateRestore()
        composeRule.onNodeWithTag(PERSONAL_TERRITORY_REQUEST_DIALOG_TAG).assertIsDisplayed()
        composeRule.onNode(hasText("Near library") and hasSetTextAction() and inDialog).assertIsDisplayed()
    }

    @Test
    fun requestTerritoryDialog_blocksDismissalAndDisablesControlsWhileSaving() {
        var dismissCount = 0

        composeRule.setContent {
            CongregationAssistantTheme(darkTheme = false) {
                TerritoryRequestDialog(
                    groups = listOf(TerritoryGroup(1, "Group 1")),
                    cards = emptyList(),
                    actionSaving = true,
                    serverError = null,
                    onClearError = {},
                    onDismiss = { dismissCount += 1 },
                    onSubmit = { _ -> },
                )
            }
        }

        val inDialog = hasAnyAncestor(hasTestTag(TERRITORY_REQUEST_DIALOG_TAG))
        composeRule.onNodeWithTag(TERRITORY_REQUEST_DIALOG_TAG).assertIsDisplayed()
        composeRule.onNode(hasText("Sending…") and inDialog).assertIsDisplayed().assertIsNotEnabled()
        composeRule.onNode(hasText("Cancel") and inDialog).assertIsDisplayed().assertIsNotEnabled()
        // A text field that is off takes no text, so it is found by its label.
        composeRule.onNode(hasText("Note for the manager") and inDialog).assertIsNotEnabled()

        // Espresso picks the window for Back once. Without the focus on the dialog yet, it picks
        // the page behind it, which never gets the focus back.
        composeRule.waitUntil(5_000) {
            WindowInspector.getGlobalWindowViews().any { window ->
                window.hasWindowFocus() &&
                    (window.layoutParams as WindowManager.LayoutParams).type != WindowManager.LayoutParams.TYPE_BASE_APPLICATION
            }
        }
        Espresso.pressBack()
        composeRule.runOnIdle { assertEquals(0, dismissCount) }
        composeRule.onNodeWithTag(TERRITORY_REQUEST_DIALOG_TAG).assertIsDisplayed()
    }

    /** A day in the calendar: Android names it in full, such as "Friday, January 4, 2030". */
    private fun calendarDay(date: String) = hasText(date, substring = true) and hasClickAction()

    @Test
    fun completeAndPersonalReturnDialogs_showInlineErrorAndPreserveNoteForRetry() {
        var showingPersonalReturn by mutableStateOf(false)
        var serverError by mutableStateOf<String?>("Server busy. Try again.")
        val completeDates = mutableListOf<String?>()
        val returnDates = mutableListOf<String>()

        composeRule.setContent {
            CongregationAssistantTheme(darkTheme = false) {
                if (!showingPersonalReturn) {
                    TerritoryCompleteDialog(
                        territoryNumber = 1,
                        actionSaving = false,
                        onDismiss = {},
                        onConfirm = { completeDates += it },
                        assignedDate = "2030-01-05",
                        today = "2030-01-15",
                        serverError = serverError,
                        onClearError = { serverError = null },
                    )
                } else {
                    PersonalTerritoryReturnDialog(
                        territoryNumber = 1,
                        dateAssigned = "2029-12-01",
                        today = "2030-01-01",
                        actionSaving = false,
                        onDismiss = {},
                        onConfirm = { returnDates += it },
                        serverError = serverError,
                        onClearError = { serverError = null },
                    )
                }
            }
        }

        val inComplete = hasAnyAncestor(hasTestTag(TERRITORY_COMPLETE_DIALOG_TAG))
        composeRule.onNodeWithTag(DIALOG_PROBLEM_TAG).assertIsDisplayed()
        composeRule.onNode(hasText("Try again") and hasClickAction() and inComplete).assertIsEnabled()
        composeRule.onNodeWithTag(TERRITORY_COMPLETE_DATE_TAG).performClick()
        // Days before the assignment date (Jan 4) and after today (Jan 16) are disabled.
        composeRule.onNode(calendarDay("January 4, 2030")).assertIsNotEnabled()
        composeRule.onNode(calendarDay("January 5, 2030")).assertIsEnabled()
        composeRule.onNode(calendarDay("January 16, 2030")).assertIsNotEnabled()
        composeRule.onNode(calendarDay("January 10, 2030")).performClick()
        composeRule.onNode(hasText("OK") and hasClickAction()).performClick()
        // Picking a date clears the inline error and restores the normal label.
        composeRule.onNodeWithTag(DIALOG_PROBLEM_TAG).assertDoesNotExist()
        composeRule.onNode(hasText("Mark complete") and hasClickAction() and inComplete).performClick()
        composeRule.runOnIdle { assertEquals(listOf("2030-01-10"), completeDates) }

        composeRule.runOnIdle {
            serverError = "Connection dropped."
            showingPersonalReturn = true
        }
        val inPersonalReturn = hasAnyAncestor(hasTestTag(PERSONAL_TERRITORY_RETURN_DIALOG_TAG))
        composeRule.onNodeWithTag(PERSONAL_TERRITORY_RETURN_DIALOG_TAG).assertIsDisplayed()
        composeRule.onNodeWithTag(DIALOG_PROBLEM_TAG).assertIsDisplayed()
        composeRule.onNode(hasText("Try again") and hasClickAction() and inPersonalReturn).assertIsEnabled().performClick()
        composeRule.runOnIdle { assertEquals(listOf("2030-01-01"), returnDates) }
    }

    @Test
    fun servantGiveOutAndDeclineDialogs_showInlineErrorAndRetry() {
        var showingDecline by mutableStateOf(false)
        var error by mutableStateOf<String?>("Could not save changes.")
        var giveOutCount = 0
        var declineCount = 0

        composeRule.setContent {
            CongregationAssistantTheme(darkTheme = false) {
                if (!showingDecline) {
                    TerritoryGiveOutDialog(
                        card = cardSummary,
                        groupLabel = "Group 1",
                        today = "2030-01-01",
                        actionSaving = false,
                        onDismiss = {},
                        onConfirm = { giveOutCount += 1 },
                        serverError = error,
                        onClearError = { error = null },
                    )
                } else {
                    TerritoryDeclineDialog(
                        request = openRequest,
                        actionSaving = false,
                        serverError = error,
                        onDismiss = {},
                        onConfirm = { declineCount += 1 },
                    )
                }
            }
        }

        val inGiveOut = hasAnyAncestor(hasTestTag(TERRITORY_GIVE_OUT_DIALOG_TAG))
        val giveOutList = composeRule.onNode(hasScrollAction() and inGiveOut)
        giveOutList.performScrollToNode(hasTestTag(DIALOG_PROBLEM_TAG))
        composeRule.onNodeWithTag(DIALOG_PROBLEM_TAG).assertIsDisplayed()
        giveOutList.performScrollToNode(hasText("Try again") and hasClickAction() and inGiveOut)
        composeRule.onNode(hasText("Try again") and hasClickAction() and inGiveOut).performClick()
        composeRule.runOnIdle { assertEquals(1, giveOutCount) }

        composeRule.runOnIdle {
            error = "Could not decline right now."
            showingDecline = true
        }
        val inDecline = hasAnyAncestor(hasTestTag(TERRITORY_DECLINE_DIALOG_TAG))
        composeRule.onNodeWithTag(TERRITORY_DECLINE_DIALOG_TAG).assertIsDisplayed()
        composeRule.onNodeWithTag(DIALOG_PROBLEM_TAG).assertIsDisplayed()
        composeRule.onNode(hasText("Try again") and hasClickAction() and inDecline).performClick()
        composeRule.runOnIdle { assertEquals(1, declineCount) }
    }

    @Test
    fun emergencyInviteExpiryPicker_selectsAndClearsOptionalExpiryDate() {
        val submittedExpiries = mutableListOf<String?>()
        val detail = EmergencyFamilyDetail(
            id = "fam-1",
            groupId = 1,
            name = "Sample",
            notes = null,
            updatedAt = "2030-01-01 08:00:00",
            members = emptyList(),
            record = null,
            invites = emptyList(),
        )
        composeRule.setContent {
            CongregationAssistantTheme(darkTheme = false) {
                EmergencyManageDialogsHost(
                    manage = EmergencyManageUiState(activeFamilyId = detail.id, activeFamily = detail),
                    groups = listOf(TerritoryGroup(1, "Group 1")),
                    familiesById = emptyMap(),
                    onDismissFamilyDetail = {},
                    onOpenEditFamily = {},
                    onSaveFamily = { _, _ -> },
                    onDismissFamilyEditor = {},
                    onDeleteFamily = {},
                    onOpenRecordEditor = {},
                    onSaveRecord = { _, _ -> },
                    onDismissRecordEditor = {},
                    onDeleteRecord = { _, _ -> },
                    onCreateInvite = { _, _, expiresAt, _ -> submittedExpiries += expiresAt },
                    onRevokeInvite = { _, _ -> },
                    onResolveDeletionRequest = { _, _ -> },
                    onDismissDeletionRequest = {},
                )
            }
        }

        val today = LocalDate.now()
        composeRule.onNodeWithTag(EMERGENCY_INVITE_EXPIRY_DATE_TAG).assertIsDisplayed()
        composeRule.onNodeWithText("No expiry date").assertIsDisplayed()
        composeRule.onNodeWithTag(EMERGENCY_INVITE_EXPIRY_CLEAR_TAG).assertDoesNotExist()

        // Pick today's date from the calendar, verify Clear appears, then clear it back to null.
        composeRule.onNodeWithTag(EMERGENCY_INVITE_EXPIRY_DATE_TAG).performClick()
        composeRule.onNode(calendarDay(today.format(DateTimeFormatter.ofPattern("MMMM d, yyyy", Locale.US)))).performClick()
        composeRule.onNode(hasText("OK") and hasClickAction()).performClick()

        composeRule.onNodeWithTag(EMERGENCY_INVITE_EXPIRY_CLEAR_TAG).assertIsDisplayed().performClick()
        composeRule.onNodeWithText("No expiry date").assertIsDisplayed()
        composeRule.onNodeWithTag(EMERGENCY_INVITE_EXPIRY_CLEAR_TAG).assertDoesNotExist()

        composeRule.onNode(hasText("Create invite") and hasClickAction()).performScrollTo().performClick()
        composeRule.runOnIdle {
            assertEquals(1, submittedExpiries.size)
            assertNull(submittedExpiries.single())
        }
    }
}

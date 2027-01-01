package za.org.congregationassistant.ui.screens

import androidx.activity.ComponentActivity
import androidx.compose.runtime.Composable
import androidx.compose.runtime.getValue
import androidx.compose.runtime.mutableStateOf
import androidx.compose.runtime.setValue
import androidx.compose.ui.test.assertIsDisplayed
import androidx.compose.ui.test.assertIsNotEnabled
import androidx.compose.ui.test.assertTextContains
import androidx.compose.ui.test.hasScrollToNodeAction
import androidx.compose.ui.test.hasText
import androidx.compose.ui.test.junit4.StateRestorationTester
import androidx.compose.ui.test.junit4.v2.createAndroidComposeRule
import androidx.compose.ui.test.onAllNodesWithText
import androidx.compose.ui.test.onLast
import androidx.compose.ui.test.onNodeWithContentDescription
import androidx.compose.ui.test.onNodeWithText
import androidx.compose.ui.test.performClick
import androidx.compose.ui.test.performScrollToNode
import androidx.compose.ui.test.performTextInput
import androidx.compose.ui.test.performTextReplacement
import androidx.test.ext.junit.runners.AndroidJUnit4
import org.junit.Assert.assertEquals
import org.junit.Rule
import org.junit.Test
import org.junit.runner.RunWith
import za.org.congregationassistant.data.MaintenanceAssignment
import za.org.congregationassistant.data.MaintenanceCardSummary
import za.org.congregationassistant.data.MaintenanceChecklistItem
import za.org.congregationassistant.data.MaintenanceChecklistSection
import za.org.congregationassistant.data.MaintenanceContacts
import za.org.congregationassistant.data.MaintenanceDueCard
import za.org.congregationassistant.data.MaintenanceHelperRequest
import za.org.congregationassistant.data.MaintenanceOverview
import za.org.congregationassistant.data.MaintenancePerson
import za.org.congregationassistant.ui.MaintenanceUiState
import za.org.congregationassistant.ui.maintenanceMonthLabel
import za.org.congregationassistant.ui.saved
import za.org.congregationassistant.ui.theme.CongregationAssistantTheme
import za.org.congregationassistant.ui.withAssignment

@RunWith(AndroidJUnit4::class)
class MaintenanceScreenTest {
    @get:Rule
    val rule = createAndroidComposeRule<ComponentActivity>()

    private val skipped = mutableListOf<Triple<String, String, Int?>>()
    private val answered = mutableListOf<Triple<String, String, List<String>>>()
    private val cancelled = mutableListOf<Pair<String, Int>>()
    private val completedWith = mutableListOf<Int>()
    private val minutesSaved = mutableListOf<Int?>()
    private var shown by mutableStateOf(MaintenanceUiState())

    @Test
    fun overdueCard_showsItsMonthAndIsSkippedAfterAQuestion() {
        show(MaintenanceUiState(overview = overview(isManager = true, due = listOf(DUE), cards = listOf(CARD))))
        rule.onNodeWithText("Manage (1 due)").performClick()
        val month = maintenanceMonthLabel("2026-10")
        scrollTo("Overdue: $month")
        rule.onNodeWithText("Overdue: $month").assertIsDisplayed()

        rule.onNodeWithText("Skip this month").performClick()
        rule.onNodeWithText("Skip $month?").assertIsDisplayed()
        assertEquals(emptyList<Triple<String, String, Int?>>(), skipped)
        rule.onAllNodesWithText("Skip this month").onLast().performClick()
        assertEquals(listOf<Triple<String, String, Int?>>(Triple("card-garden-tap", "2026-10", 4)), skipped)
    }

    @Test
    fun emptyPlan_saysWhereTheFirstCardIsAdded() {
        show(MaintenanceUiState(overview = overview(isManager = true)))
        rule.onNodeWithText("Manage (0 due)").performClick()
        rule.onNodeWithText("The yearly plan is empty").assertIsDisplayed()
        rule.onNodeWithText("Open yearly plan PDF").assertDoesNotExist()
    }

    @Test
    fun completedCard_showsItsTicksWithoutButtonsToTheTeam() {
        val task = TASK.copy(status = "completed")
        show(MaintenanceUiState(overview = overview(isManager = false, mine = listOf(task)), selectedAssignmentId = task.id))
        scrollTo("This card is completed. Its ticks can no longer be changed here.")
        rule.onNodeWithText("N/A").assertDoesNotExist()
    }

    @Test
    fun noteOnlyRequest_isApprovedOnlyWithAHelperChosen() {
        val request = MaintenanceHelperRequest(
            id = "req-1",
            assignmentId = TASK.id,
            requestedById = "p-main",
            requestedByName = "Alex Example",
            requestedPeople = emptyList(),
            note = "One more person, please.",
            status = "open",
        )
        val page = overview(isManager = true, cards = listOf(CARD)).copy(managedAssignments = listOf(TASK), openRequests = listOf(request))
        show(MaintenanceUiState(overview = page, candidates = listOf(MaintenancePerson("p-helper", "Robin Example"))))
        rule.onNodeWithText("Manage (0 due)").performClick()
        scrollTo("Alex Example · Garden tap check (EX-01)")
        rule.onNodeWithText("Approve & add").performClick()
        rule.onAllNodesWithText("Approve & add").onLast().assertIsNotEnabled()
        rule.onNodeWithText("Robin Example").performClick()
        rule.onAllNodesWithText("Approve & add").onLast().performClick()
        assertEquals(listOf(Triple("req-1", "approve", listOf("p-helper"))), answered)
    }

    @Test
    fun cardOfARequest_isWhereAManagerAnswersIt_andThePublisherSeesItWaits() {
        val request = MaintenanceHelperRequest(
            id = "req-1",
            assignmentId = TASK.id,
            requestedById = "p-main",
            requestedByName = "Alex Example",
            requestedPeople = emptyList(),
            note = "One more person, please.",
            status = "open",
        )
        val task = TASK.copy(helperRequests = listOf(request))
        show(
            MaintenanceUiState(
                overview = overview(isManager = true).copy(managedAssignments = listOf(task), openRequests = listOf(request)),
                selectedAssignmentId = task.id,
            ),
        )
        scrollTo("Alex Example · Garden tap check (EX-01)")
        rule.onNodeWithContentDescription("Decline: Alex Example · Garden tap check (EX-01)").performClick()
        assertEquals(listOf(Triple("req-1", "decline", emptyList<String>())), answered)

        rule.runOnIdle { shown = shown.copy(overview = overview(isManager = false, mine = listOf(task))) }
        scrollTo("Waiting for an answer: One more person, please.")
        rule.onNodeWithText("Decline").assertDoesNotExist()
    }

    @Test
    fun completionNotes_stayAfterARotationAndATick_andCloseOnceSaved() {
        val task = TASK.copy(canComplete = true)
        shown = MaintenanceUiState(overview = overview(isManager = false, mine = listOf(task)), selectedAssignmentId = task.id)
        val restoration = StateRestorationTester(rule)
        restoration.setContent { Page() }
        scrollTo("Complete this task card")
        rule.onNodeWithText("Complete this task card").performClick()
        rule.onNodeWithText("Notes and repairs still needed (optional)").performTextInput("The example tap drips.")
        restoration.emulateSavedInstanceStateRestore()
        rule.onNodeWithText("The example tap drips.").assertExists()

        // A tick answered while the completion is sent, and then the completion itself.
        rule.runOnIdle { shown = shown.copy(saving = true).withAssignment(task.copy(progressTicked = 1, rowVersion = 2)) }
        rule.onNodeWithText("The example tap drips.").assertExists()
        rule.runOnIdle { shown = shown.saved(task.copy(status = "completed", rowVersion = 3), inForm = true) }
        rule.onNodeWithText("Notes and repairs still needed (optional)").assertDoesNotExist()
    }

    @Test
    fun cardSomebodyHas_isOpenedFromTheDueListAndCancelledAfterAQuestion() {
        val due = DUE.copy(assignedTo = "Alex Example", assignmentId = TASK.id)
        val page = overview(isManager = true, due = listOf(due), cards = listOf(CARD)).copy(managedAssignments = listOf(TASK))
        show(MaintenanceUiState(overview = page))
        rule.onNodeWithText("Manage (1 due)").performClick()
        scrollTo("Alex Example has this card")
        rule.onNodeWithText("Assign").assertDoesNotExist()
        rule.onNodeWithText("Open").performClick()

        scrollTo("Cancel assignment")
        rule.onNodeWithText("Cancel assignment").performClick()
        rule.onNodeWithText("Cancel this task card?").assertIsDisplayed()
        rule.onNodeWithText("Alex Example and the helpers no longer see it.").assertIsDisplayed()
        assertEquals(emptyList<Pair<String, Int>>(), cancelled)
        rule.onAllNodesWithText("Cancel assignment").onLast().performClick()
        assertEquals(listOf(TASK.id to 1), cancelled)
        rule.onNodeWithText("Cancel this task card?").assertDoesNotExist()
    }

    @Test
    fun completion_replacesSomebodyElsesOnlyAfterARefusal() {
        val task = TASK.copy(canComplete = true)
        show(MaintenanceUiState(overview = overview(isManager = true, mine = listOf(task)), selectedAssignmentId = task.id))
        scrollTo("Complete this task card")
        rule.onNodeWithText("Complete this task card").performClick()
        rule.onNodeWithText("Notes and repairs still needed (optional)").performTextInput("The example tap drips.")
        // A tick, then the completion of somebody else that a reload brings.
        rule.runOnIdle { shown = shown.withAssignment(task.copy(progressTicked = 1, rowVersion = 2)) }
        rule.runOnIdle { shown = shown.withAssignment(task.copy(status = "completed", completedDate = "2026-12-12", repairNotes = "All good.", rowVersion = 3)) }
        rule.onNodeWithText("Saved meanwhile:", substring = true).assertTextContains("All good.", substring = true)
        rule.onNodeWithText("Save & complete card").performClick()
        assertEquals(listOf(2), completedWith)
        rule.runOnIdle { shown = shown.copy(saveError = "Somebody else changed it.") }
        rule.onNodeWithText("The example tap drips.").assertExists()
        rule.onNodeWithText("Save & complete card").performClick()
        assertEquals(listOf(2, 3), completedWith)
    }

    @Test
    fun completion_isNotSavedWithATimeThatIsNoWholeNumber() {
        val task = TASK.copy(canComplete = true)
        show(MaintenanceUiState(overview = overview(isManager = false, mine = listOf(task)), selectedAssignmentId = task.id))
        scrollTo("Complete this task card")
        rule.onNodeWithText("Complete this task card").performClick()
        val minutes = rule.onNodeWithText("Time needed in minutes (optional)")
        minutes.performTextInput("90 min")
        rule.onNodeWithText("Enter a whole number, or leave it empty.", useUnmergedTree = true).assertExists()
        rule.onNodeWithText("Save & complete card").performClick()
        assertEquals(emptyList<Int>(), completedWith)
        rule.onNodeWithText("Enter the time and the number of volunteers as whole numbers, or leave them empty.").assertExists()

        minutes.performTextReplacement("90")
        rule.onNodeWithText("Enter a whole number, or leave it empty.", useUnmergedTree = true).assertDoesNotExist()
        rule.onNodeWithText("Save & complete card").performClick()
        assertEquals(listOf(1), completedWith)
        assertEquals(listOf<Int?>(90), minutesSaved)
    }

    @Test
    fun back_closesTheOpenedCardFirst() {
        show(MaintenanceUiState(overview = overview(isManager = false, mine = listOf(TASK)), selectedAssignmentId = TASK.id))
        rule.onNodeWithText("Back to list").assertIsDisplayed()
        rule.runOnUiThread { rule.activity.onBackPressedDispatcher.onBackPressed() }
        rule.onNodeWithText("Open task card").assertIsDisplayed()
    }

    private fun scrollTo(text: String) {
        rule.onNode(hasScrollToNodeAction()).performScrollToNode(hasText(text))
    }

    private fun show(state: MaintenanceUiState) {
        shown = state
        rule.setContent { Page() }
    }

    @Composable
    private fun Page() {
        CongregationAssistantTheme {
            MaintenanceScreen(
                state = shown,
                pdfBusy = false,
                onRefresh = {},
                onShowManage = { shown = shown.copy(manageShown = it) },
                onSelectAssignment = { shown = shown.copy(selectedAssignmentId = it) },
                onToggleChecklist = { _, _, _ -> },
                onOpenHelperCandidates = {},
                onSubmitHelperRequest = { _, _, _ -> },
                onSubmitCompletion = { _, _, minutes, _, _, rowVersion ->
                    completedWith += rowVersion
                    minutesSaved += minutes
                },
                onRecordAssignment = {},
                onCancelAssignment = { id, rowVersion -> cancelled += id to rowVersion },
                onCreateAssignment = { _, _, _, _, _, _ -> },
                onSkipMonth = { card, month, revision -> skipped += Triple(card, month, revision) },
                onHandleHelperRequest = { id, decision, helpers -> answered += Triple(id, decision, helpers) },
                onOpenAssignmentPdf = { _, _ -> },
                onOpenCardPdf = {},
                onOpenYearlySchedulePdf = {},
            )
        }
    }

    private fun overview(
        isManager: Boolean,
        mine: List<MaintenanceAssignment> = emptyList(),
        due: List<MaintenanceDueCard> = emptyList(),
        cards: List<MaintenanceCardSummary> = emptyList(),
    ) = MaintenanceOverview(
        currentMonth = "2026-12",
        isManager = isManager,
        canPickHelperNames = false,
        contacts = MaintenanceContacts(),
        categories = emptyList(),
        myAssignments = mine,
        dueCards = due,
        managedAssignments = emptyList(),
        openRequests = emptyList(),
        cards = cards,
    )

    private companion object {
        val DUE = MaintenanceDueCard(
            cardId = "card-garden-tap",
            code = "EX-01",
            title = "Garden tap check",
            category = "building",
            categoryLabel = "Building",
            frequencyMonths = 6,
            isHighRisk = false,
            scheduledMonth = "2026-12",
            dueMonth = "2026-10",
            overdue = true,
        )
        val CARD = MaintenanceCardSummary(
            id = "card-garden-tap",
            code = "EX-01",
            title = "Garden tap check",
            category = "building",
            categoryLabel = "Building",
            frequencyMonths = 6,
            isHighRisk = false,
            hasSourcePdf = false,
            active = true,
            rowVersion = 4,
        )
        val TASK = MaintenanceAssignment(
            id = "asg-1",
            cardId = "card-garden-tap",
            cardCode = "EX-01",
            cardTitle = "Garden tap check",
            category = "building",
            frequencyMonths = 6,
            isHighRisk = false,
            reminders = emptyList(),
            checklist = listOf(
                MaintenanceChecklistSection("Example section", listOf(MaintenanceChecklistItem("s1-i1", "Turn the example tap.")), emptyList()),
            ),
            checklistState = emptyMap(),
            progressTicked = 0,
            progressTotal = 1,
            hasSourcePdf = false,
            mainAssigneeId = "p-main",
            mainAssigneeName = "Alex Example",
            helpers = emptyList(),
            dueDate = null,
            scheduledMonth = "2026-10",
            instructionsNote = "",
            status = "assigned",
            completedDate = null,
            durationMinutes = null,
            volunteerCount = null,
            repairNotes = "",
            completedAt = null,
            recordedAt = null,
            canTickChecklist = true,
            canComplete = false,
            canRequestHelp = false,
            canRecord = false,
            helperRequests = emptyList(),
            rowVersion = 1,
        )
    }
}

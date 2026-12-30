package za.org.congregationassistant.ui.screens

import androidx.activity.ComponentActivity
import androidx.compose.runtime.Composable
import androidx.compose.runtime.mutableStateOf
import androidx.compose.runtime.remember
import androidx.compose.ui.test.SemanticsNodeInteraction
import androidx.compose.ui.test.assertCountEquals
import androidx.compose.ui.test.assertIsDisplayed
import androidx.compose.ui.test.hasAnyAncestor
import androidx.compose.ui.test.hasClickAction
import androidx.compose.ui.test.hasScrollAction
import androidx.compose.ui.test.hasSetTextAction
import androidx.compose.ui.test.hasTestTag
import androidx.compose.ui.test.hasText
import androidx.compose.ui.test.isDialog
import androidx.compose.ui.test.junit4.StateRestorationTester
import androidx.compose.ui.test.junit4.v2.createAndroidComposeRule
import androidx.compose.ui.test.onFirst
import androidx.compose.ui.test.onNodeWithTag
import androidx.compose.ui.test.onNodeWithText
import androidx.compose.ui.test.performClick
import androidx.compose.ui.test.performScrollTo
import androidx.compose.ui.test.performScrollToNode
import androidx.compose.ui.test.performTextReplacement
import androidx.test.ext.junit.runners.AndroidJUnit4
import java.time.LocalDate
import org.junit.Assert.assertEquals
import org.junit.Rule
import org.junit.Test
import org.junit.runner.RunWith
import za.org.congregationassistant.DeviceBoundConnectedContent
import za.org.congregationassistant.data.Appointment
import za.org.congregationassistant.data.AwayDates
import za.org.congregationassistant.data.Clearable
import za.org.congregationassistant.data.EmergencyDeletionRequestDetail
import za.org.congregationassistant.data.EmergencyFamilyDetail
import za.org.congregationassistant.data.HallDutyAssignee
import za.org.congregationassistant.data.HallDutyChoice
import za.org.congregationassistant.data.HallDutyGroup
import za.org.congregationassistant.data.HallDutyPlan
import za.org.congregationassistant.data.HallDutyWeek
import za.org.congregationassistant.data.HallDutyWeekChange
import za.org.congregationassistant.data.PioneerHoursMonth
import za.org.congregationassistant.data.PioneerHoursYear
import za.org.congregationassistant.data.PublisherEmergencyPayload
import za.org.congregationassistant.data.ScheduleTerminology
import za.org.congregationassistant.data.SelfEmergencyInfo
import za.org.congregationassistant.data.ShepherdingBundle
import za.org.congregationassistant.data.ShepherdingCall
import za.org.congregationassistant.data.ShepherdingCallSave
import za.org.congregationassistant.data.ShepherdingHousehold
import za.org.congregationassistant.data.ShepherdingStatus
import za.org.congregationassistant.data.ShepherdingVisitor
import za.org.congregationassistant.data.ShepherdingVisitorCandidate
import za.org.congregationassistant.data.SpecialEvent
import za.org.congregationassistant.data.SpecialEventType
import za.org.congregationassistant.data.SpecialEventsBundle
import za.org.congregationassistant.data.TerritoryGroup
import za.org.congregationassistant.ui.AwayDatesUiState
import za.org.congregationassistant.ui.EmergencyManageUiState
import za.org.congregationassistant.ui.PioneerHoursUiState
import za.org.congregationassistant.ui.SelfEmergencyUiState
import za.org.congregationassistant.ui.ShepherdingDialog
import za.org.congregationassistant.ui.ShepherdingUiState
import za.org.congregationassistant.ui.SpecialEventDialog
import za.org.congregationassistant.ui.SpecialEventsUiState
import za.org.congregationassistant.ui.theme.CongregationAssistantTheme

/**
 * What was typed for one entry is never found again in the dialog of another one, when Android closed
 * the app in the background meanwhile. SavedStateKeyTest lists the dialogs this holds for.
 */
@RunWith(AndroidJUnit4::class)
class DialogSavedStateTest {
    @get:Rule
    val composeRule = createAndroidComposeRule<ComponentActivity>()

    private fun call(id: String, household: String, name: String, notes: String) = ShepherdingCall(
        id = id,
        rowVersion = 4,
        visitDate = "2027-01-20",
        status = ShepherdingStatus.PLANNED,
        householdParticipantId = household,
        householdName = name,
        visitors = listOf(
            ShepherdingVisitor("elder-1", "Alan Elder", Appointment.ELDER),
            ShepherdingVisitor("servant-2", "Ben Servant", Appointment.MINISTERIAL_SERVANT),
        ),
        notes = notes,
    )

    private val calls = ShepherdingBundle(
        today = "2027-01-11",
        from = "2026-10-13",
        to = "2027-07-10",
        calls = listOf(
            call("call-1", "h-1", "Dora Publisher", "Dora as stored"),
            call("call-2", "h-2", "Eve Publisher", "Eve as stored"),
        ),
        households = listOf(
            ShepherdingHousehold("h-1", "Dora Publisher", "Group 1", "Dora", "Publisher"),
            ShepherdingHousehold("h-2", "Eve Publisher", "Group 2", "Eve", "Publisher"),
        ),
        visitors = listOf(
            ShepherdingVisitorCandidate("elder-1", "Alan Elder", Appointment.ELDER),
            ShepherdingVisitorCandidate("servant-2", "Ben Servant", Appointment.MINISTERIAL_SERVANT),
        ),
    )

    private val north = EmergencyFamilyDetail(
        id = "fam-1",
        groupId = 1,
        name = "North family",
        notes = "North as stored",
        updatedAt = "2026-12-01 10:00:00",
    )
    private val south = north.copy(id = "fam-2", name = "South family", notes = "South as stored")

    /** After each restore the app starts as a new process does: with nothing open until it is opened. */
    private class Process<T>(private val first: T) {
        private var started = 0
        private val openedLater = mutableStateOf<T?>(null)

        @Composable
        fun open(): T? {
            val process = remember { started++ }
            return if (process == 0) first else openedLater.value
        }

        fun open(what: T?) {
            openedLater.value = what
        }
    }

    private fun field(label: String): SemanticsNodeInteraction =
        composeRule.onNode(hasText(label) and hasSetTextAction()).performScrollTo()

    private fun assertField(text: String) {
        composeRule.onNode(hasText(text) and hasSetTextAction()).performScrollTo().assertIsDisplayed()
    }

    private fun assertNoField(text: String) {
        composeRule.onAllNodes(hasText(text) and hasSetTextAction()).assertCountEquals(0)
    }

    private fun assertNothingOpen() {
        composeRule.onAllNodes(isDialog()).assertCountEquals(0)
    }

    @Test
    fun shepherdingCall_showsItsOwnNotesAfterAnotherCallWasTypedInBeforeARestart() {
        val process = Process("call-1")
        val saves = mutableListOf<ShepherdingCallSave>()
        val restoration = StateRestorationTester(composeRule)
        restoration.setContent {
            CongregationAssistantTheme(darkTheme = false) {
                ShepherdingDialogs(
                    state = ShepherdingUiState(bundle = calls, dialog = process.open()?.let(ShepherdingDialog::Edit)),
                    onDismiss = {},
                    onSave = { _, save -> saves += save },
                    onDelete = {},
                )
            }
        }
        field("Notes (optional)").performTextReplacement("Typed for Dora only")

        restoration.emulateSavedInstanceStateRestore()
        assertNothingOpen()

        // Another household's call: its own notes, and nothing changed in it to save.
        composeRule.runOnIdle { process.open("call-2") }
        assertField("Eve as stored")
        assertNoField("Typed for Dora only")
        composeRule.onNodeWithText("Save").performClick()
        composeRule.runOnIdle { assertEquals(emptyList<ShepherdingCallSave>(), saves) }

        // The first call again: what was typed is there, and is sent with the version it was typed over.
        composeRule.runOnIdle { process.open(null) }
        assertNothingOpen()
        composeRule.runOnIdle { process.open("call-1") }
        assertField("Typed for Dora only")
        composeRule.onNodeWithText("Save").performClick()
        composeRule.runOnIdle {
            assertEquals(listOf(ShepherdingCallSave(id = "call-1", rowVersion = 4, notes = Clearable("Typed for Dora only"))), saves)
        }
    }

    @Composable
    private fun EmergencyDialogs(manage: EmergencyManageUiState, onResolve: (String, Boolean) -> Unit = { _, _ -> }) {
        CongregationAssistantTheme(darkTheme = false) {
            EmergencyManageDialogsHost(
                manage = manage,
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
                onCreateInvite = { _, _, _, _ -> },
                onRevokeInvite = { _, _ -> },
                onResolveDeletionRequest = onResolve,
                onDismissDeletionRequest = {},
            )
        }
    }

    @Test
    fun emergencyFamily_showsItsOwnNameAndNotesAfterAnotherWasTypedInBeforeARestart() {
        val process = Process(north)
        val restoration = StateRestorationTester(composeRule)
        restoration.setContent {
            val family = process.open()
            EmergencyDialogs(EmergencyManageUiState(showFamilyEditor = family != null, editingExistingFamily = family))
        }
        field("Family name *").performTextReplacement("Typed name")
        field("Notes (optional)").performTextReplacement("Typed notes")

        restoration.emulateSavedInstanceStateRestore()
        assertNothingOpen()

        composeRule.runOnIdle { process.open(south) }
        assertField("South family")
        assertField("South as stored")
        assertNoField("Typed name")
        assertNoField("Typed notes")

        // Changed by a colleague since: WordPress takes no version here, so the newer text is shown.
        composeRule.runOnIdle { process.open(north.copy(notes = "North, newer", updatedAt = "2026-12-02 10:00:00")) }
        assertField("North, newer")
        assertNoField("Typed notes")

        // As it was when it was typed in: what was typed is there.
        composeRule.runOnIdle { process.open(north) }
        assertField("Typed name")
        assertField("Typed notes")
    }

    @Test
    fun emergencyDeletionRequest_asksAgainAfterAnotherOnesDeleteWasTappedBeforeARestart() {
        val request = EmergencyDeletionRequestDetail("request-1", "fam-1", 1, "pending", emptyMap())
        val process = Process(request)
        val resolved = mutableListOf<Pair<String, Boolean>>()
        val restoration = StateRestorationTester(composeRule)
        restoration.setContent {
            EmergencyDialogs(EmergencyManageUiState(activeDeletionRequest = process.open())) { id, delete -> resolved += id to delete }
        }
        composeRule.onNodeWithText("Delete record & resolve").performScrollTo().performClick()
        composeRule.onNodeWithText("Confirm delete record & resolve").assertExists()

        restoration.emulateSavedInstanceStateRestore()
        assertNothingOpen()

        // One tap on another household's request only asks.
        composeRule.runOnIdle { process.open(request.copy(id = "request-2", familyId = "fam-2")) }
        composeRule.onNodeWithText("Delete record & resolve").performScrollTo().performClick()
        composeRule.onNodeWithText("Confirm delete record & resolve").assertExists()
        composeRule.runOnIdle { assertEquals(emptyList<Pair<String, Boolean>>(), resolved) }
    }

    @Test
    fun specialEvent_showsANewerEventInsteadOfAnOldDraftAndKeepsTypingThroughAReload() {
        val stored = SpecialEvent(
            id = "event-1",
            type = SpecialEventType.ASSEMBLY,
            label = "Assembly",
            startDate = "2030-02-02",
            endDate = "2030-02-02",
            notes = "As stored",
            updatedAt = "2030-01-01 10:00:00",
        )
        val newer = stored.copy(notes = "Newer notes", updatedAt = "2030-01-02 10:00:00")
        val process = Process(stored)
        val restoration = StateRestorationTester(composeRule)
        restoration.setContent {
            val event = process.open()
            CongregationAssistantTheme(darkTheme = false) {
                SpecialEventsDialogs(
                    state = SpecialEventsUiState(
                        bundle = SpecialEventsBundle(today = "2030-01-09", events = listOfNotNull(event)),
                        dialog = event?.let { SpecialEventDialog.Edit(it.id) },
                    ),
                    onDismiss = {},
                    onSave = { _, _ -> },
                    onDelete = {},
                )
            }
        }
        field("Notes (optional)").performTextReplacement("Typed notes")

        restoration.emulateSavedInstanceStateRestore()
        assertNothingOpen()

        // WordPress takes no version here, so an old draft never comes back over a newer event.
        composeRule.runOnIdle { process.open(newer) }
        assertField("Newer notes")
        assertNoField("Typed notes")

        // Over the event it was typed over it does, and a reload while it is open leaves it alone.
        composeRule.runOnIdle { process.open(null) }
        assertNothingOpen()
        composeRule.runOnIdle { process.open(stored) }
        assertField("Typed notes")
        composeRule.runOnIdle { process.open(newer) }
        assertField("Typed notes")
    }

    @Test
    fun hallCleaningWeek_showsANewerPlanInsteadOfAnOldChoice() {
        val groups = listOf(HallDutyGroup(1, "Group 1"), HallDutyGroup(2, "Group 2"))
        val groupOne = HallDutyAssignee(groupId = 1, shared = false, label = "Group 1")
        val stored = HallDutyWeek("2030-01-07", cleaning = groupOne, gardening = null)
        val process = Process(stored)
        val saves = mutableListOf<HallDutyWeekChange>()
        val restoration = StateRestorationTester(composeRule)
        restoration.setContent {
            process.open()?.let { week ->
                CongregationAssistantTheme(darkTheme = false) {
                    HallWeekDialog(
                        plan = HallDutyPlan(true, null, "2030-01-07", "2030-01-07", "Riverton South", groups, listOf(week)),
                        week = week,
                        saving = false,
                        error = null,
                        onDismiss = {},
                        onSave = { saves += it },
                    )
                }
            }
        }
        composeRule.onAllNodes(hasText("Group 2") and hasClickAction()).onFirst().performScrollTo().performClick()

        restoration.emulateSavedInstanceStateRestore()
        assertNothingOpen()

        // Somebody else planned the gardening meanwhile: both duties are sent, so theirs is shown.
        composeRule.runOnIdle { process.open(stored.copy(gardening = groupOne)) }
        composeRule.onNodeWithText("Save").performClick()
        // The plan as it was: the choice is still there.
        composeRule.runOnIdle { process.open(null) }
        assertNothingOpen()
        composeRule.runOnIdle { process.open(stored) }
        composeRule.onNodeWithText("Save").performClick()
        composeRule.runOnIdle {
            assertEquals(
                listOf(
                    HallDutyWeekChange("2030-01-07", HallDutyChoice.Group(1), HallDutyChoice.Group(1)),
                    HallDutyWeekChange("2030-01-07", HallDutyChoice.Group(2), HallDutyChoice.NotPlanned),
                ),
                saves,
            )
        }
    }

    @Test
    fun newShepherdingCall_isNotFoundByTheNextPersonConnectedOnThePhone() {
        val process = Process<ShepherdingDialog>(ShepherdingDialog.Add)
        val deviceId = mutableStateOf("device-a")
        val restoration = StateRestorationTester(composeRule)
        restoration.setContent {
            val dialog = process.open()
            CongregationAssistantTheme(darkTheme = false) {
                // As CongregationAssistantApp hosts its dialogs.
                DeviceBoundConnectedContent(deviceId.value) {
                    ShepherdingDialogs(
                        state = ShepherdingUiState(bundle = calls, dialog = dialog),
                        onDismiss = {},
                        onSave = { _, _ -> },
                        onDelete = {},
                    )
                }
            }
        }
        field("Notes (optional)").performTextReplacement("Typed by the first person")

        restoration.emulateSavedInstanceStateRestore()
        assertNothingOpen()

        composeRule.runOnIdle {
            deviceId.value = "device-b"
            process.open(ShepherdingDialog.Add)
        }
        field("Notes (optional)")
        assertNoField("Typed by the first person")

        // The same connection finds it again.
        composeRule.runOnIdle { deviceId.value = "device-a" }
        assertField("Typed by the first person")
    }

    @Test
    fun ownEmergencyInfo_editorClosesAfterASaveWhenARestartCountsSavesFromZero() {
        val info = SelfEmergencyInfo(
            familyId = "fam-1",
            familyName = "North family",
            hasFamily = true,
            canEdit = true,
            hasRecord = true,
            payload = PublisherEmergencyPayload(contactName = "Dora Publisher"),
            updatedAt = "2030-01-01 10:00:00",
        )
        // Replaced, not changed: the open editor never sees the count go back.
        var state = mutableStateOf(SelfEmergencyUiState(info = info, loading = false, savedCount = 1))
        val restoration = StateRestorationTester(composeRule)
        restoration.setContent {
            CongregationAssistantTheme(darkTheme = false) {
                SelfEmergencyDialog(state = state.value, onRefresh = {}, onSave = {}, onDismissMessage = {}, onDismiss = {})
            }
        }
        composeRule.onNodeWithTag(SELF_EMERGENCY_EDIT_TAG).performScrollTo().performClick()
        field("Contact name").performTextReplacement("Typed name")

        state = mutableStateOf(SelfEmergencyUiState(info = info, loading = false))
        restoration.emulateSavedInstanceStateRestore()
        assertField("Typed name")

        composeRule.runOnIdle { state.value = state.value.copy(savedCount = 1) }
        composeRule.onNodeWithTag(SELF_EMERGENCY_DIALOG_TAG).assertDoesNotExist()
    }

    @Test
    fun ownEmergencyInfo_keepsWhatWasTypedUnderANewVersionAndStartsAgainOverOtherDetails() {
        val info = SelfEmergencyInfo(
            familyId = "fam-1",
            familyName = "North family",
            hasFamily = true,
            canEdit = true,
            hasRecord = true,
            payload = PublisherEmergencyPayload(contactName = "Dora Publisher", additionalNotes = "As stored"),
            updatedAt = "2030-01-01 10:00:00",
        )
        val state = mutableStateOf(SelfEmergencyUiState(info = info, loading = false))
        val saves = mutableListOf<PublisherEmergencyPayload>()
        val restoration = StateRestorationTester(composeRule)
        restoration.setContent {
            CongregationAssistantTheme(darkTheme = false) {
                SelfEmergencyDialog(state = state.value, onRefresh = {}, onSave = { saves += it }, onDismissMessage = {}, onDismiss = {})
            }
        }
        composeRule.onNodeWithTag(SELF_EMERGENCY_EDIT_TAG).performScrollTo().performClick()
        field("Contact name").performTextReplacement("Typed name")

        // "Still up to date" from somebody else in the family: the same details, a new version.
        composeRule.runOnIdle { state.value = state.value.copy(info = info.copy(updatedAt = "2030-01-02 10:00:00")) }
        assertField("Typed name")
        // Turned on its side, or closed by Android meanwhile: still there.
        restoration.emulateSavedInstanceStateRestore()
        assertField("Typed name")
        composeRule.onNodeWithText("Save").performClick()
        composeRule.runOnIdle {
            assertEquals(listOf(PublisherEmergencyPayload(contactName = "Typed name", additionalNotes = "As stored")), saves.map { it.copy(currentAddress = null, emergencyAddress = null) })
        }

        // Somebody changed the record: the form shows theirs, and not what was typed over the old one.
        composeRule.runOnIdle {
            state.value = state.value.copy(
                info = info.copy(payload = info.payload?.copy(additionalNotes = "Changed notes"), updatedAt = "2030-01-03 10:00:00"),
            )
        }
        assertField("Changed notes")
        assertNoField("Typed name")
        restoration.emulateSavedInstanceStateRestore()
        assertField("Dora Publisher")
        assertNoField("Typed name")
    }

    @Test
    fun awayDates_keepWhatWasTypedWhenARestartCountsSavesFromZero() {
        val dates = AwayDates(
            today = "2030-01-07",
            periods = emptyList(),
            canAdd = true,
            maxLengthDays = 366,
            latestStart = "2032-01-07",
            noteMaxLength = 200,
        )
        var state = mutableStateOf(AwayDatesUiState(dates = dates, addedCount = 1))
        val restoration = StateRestorationTester(composeRule)
        restoration.setContent {
            CongregationAssistantTheme(darkTheme = false) {
                AwayDatesDialog(
                    state = state.value,
                    terminology = ScheduleTerminology(),
                    onAdd = {},
                    onRemove = {},
                    onRetry = {},
                    onDismiss = {},
                )
            }
        }
        val list = composeRule.onNode(hasScrollAction() and hasAnyAncestor(hasTestTag(AWAY_DATES_DIALOG_TAG)))
        list.performScrollToNode(hasTestTag(AWAY_NOTE_TAG))
        composeRule.onNodeWithTag(AWAY_NOTE_TAG).performTextReplacement("Second time away")

        state = mutableStateOf(AwayDatesUiState(dates = dates))
        restoration.emulateSavedInstanceStateRestore()
        list.performScrollToNode(hasTestTag(AWAY_NOTE_TAG))
        composeRule.onNode(hasText("Second time away") and hasSetTextAction()).assertExists()

        // Once it is saved the form is emptied, as before.
        composeRule.runOnIdle { state.value = state.value.copy(addedCount = 1) }
        list.performScrollToNode(hasTestTag(AWAY_NOTE_TAG))
        assertNoField("Second time away")
    }

    @Test
    fun pioneerHours_dayFormStaysOpenWhenARestartCountsSavesFromZero() {
        val year = PioneerHoursYear(
            serviceYear = 2030,
            serviceYears = listOf(2030, 2029),
            yearGoalHours = 600,
            monthGoalHours = 50,
            today = LocalDate.of(2030, 1, 9),
            months = (0L..11L).map { LocalDate.of(2029, 9, 1).plusMonths(it) }
                .map { PioneerHoursMonth(it.year, it.monthValue, minutes = 0, creditMinutes = 0, entries = emptyList()) },
            totalMinutes = 0,
            totalCreditMinutes = 0,
        )
        var state = mutableStateOf(PioneerHoursUiState(year = year, savedCount = 1))
        val restoration = StateRestorationTester(composeRule)
        restoration.setContent {
            CongregationAssistantTheme(darkTheme = false) {
                PioneerHoursDialog(
                    state = state.value,
                    onSelectYear = {},
                    onSave = {},
                    onDelete = {},
                    onRetry = {},
                    onDismiss = {},
                )
            }
        }
        composeRule.onNode(hasScrollAction() and hasAnyAncestor(hasTestTag(PIONEER_HOURS_DIALOG_TAG)))
            .performScrollToNode(hasTestTag(PIONEER_HOURS_ADD_TAG))
        composeRule.onNodeWithTag(PIONEER_HOURS_ADD_TAG).performClick()
        field("Note (optional)").performTextReplacement("Typed note")

        state = mutableStateOf(PioneerHoursUiState(year = year))
        restoration.emulateSavedInstanceStateRestore()
        assertField("Typed note")

        composeRule.runOnIdle { state.value = state.value.copy(savedCount = 1) }
        assertNoField("Typed note")
    }
}

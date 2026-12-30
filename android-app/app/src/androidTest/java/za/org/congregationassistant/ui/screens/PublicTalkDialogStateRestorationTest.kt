package za.org.congregationassistant.ui.screens

import androidx.activity.ComponentActivity
import androidx.compose.runtime.Composable
import androidx.compose.runtime.getValue
import androidx.compose.runtime.mutableIntStateOf
import androidx.compose.runtime.mutableStateOf
import androidx.compose.runtime.setValue
import androidx.compose.ui.test.assertIsDisplayed
import androidx.compose.ui.test.assertIsOff
import androidx.compose.ui.test.assertIsOn
import androidx.compose.ui.test.hasAnyAncestor
import androidx.compose.ui.test.hasClickAction
import androidx.compose.ui.test.hasScrollAction
import androidx.compose.ui.test.hasSetTextAction
import androidx.compose.ui.test.hasTestTag
import androidx.compose.ui.test.hasText
import androidx.compose.ui.test.isToggleable
import androidx.compose.ui.test.junit4.StateRestorationTester
import androidx.compose.ui.test.junit4.v2.createAndroidComposeRule
import androidx.compose.ui.test.onNodeWithTag
import androidx.compose.ui.test.onNodeWithText
import androidx.compose.ui.test.performClick
import androidx.compose.ui.test.performScrollTo
import androidx.compose.ui.test.performScrollToNode
import androidx.compose.ui.test.performTextInput
import androidx.compose.ui.test.performTextReplacement
import androidx.test.espresso.Espresso
import androidx.test.ext.junit.runners.AndroidJUnit4
import java.time.LocalDate
import org.junit.Assert.assertEquals
import org.junit.Rule
import org.junit.Test
import org.junit.runner.RunWith
import za.org.congregationassistant.data.AwayTalk
import za.org.congregationassistant.data.Candidate
import za.org.congregationassistant.data.OwnPublicTalkOutlines
import za.org.congregationassistant.data.ProgrammeSpeaker
import za.org.congregationassistant.data.PublicTalk
import za.org.congregationassistant.data.PublicTalkCreateRequest
import za.org.congregationassistant.data.PublicTalkPeople
import za.org.congregationassistant.data.PublicTalkProgramme
import za.org.congregationassistant.data.TalkOutline
import za.org.congregationassistant.data.VisitingProgrammeSpeaker
import za.org.congregationassistant.ui.PublicTalkPeopleChoices
import za.org.congregationassistant.ui.PublicTalkProgrammeUiState
import za.org.congregationassistant.ui.theme.CongregationAssistantTheme

/**
 * Verifies configuration-change state restoration for PublicTalkEditDialog, PublicTalkCreateDialog,
 * PublicTalksScreen, ProgrammeDialogsHost (and its four programme dialogs), and OwnOutlineSuggestionDialog.
 */
@RunWith(AndroidJUnit4::class)
class PublicTalkDialogStateRestorationTest {
    @get:Rule
    val composeRule = createAndroidComposeRule<ComponentActivity>()

    private val today = LocalDate.of(2026, 12, 1)

    private val outlines = listOf(
        TalkOutline(id = "o-1", number = 1, title = "How Well Do You Know God?", active = true),
        TalkOutline(id = "o-42", number = 42, title = "How Love Conquers Hatred", active = true),
    )

    private val speakers = listOf(
        ProgrammeSpeaker(
            id = "p-ada",
            name = "Ada Elder",
            approved = true,
            active = true,
            elder = true,
            ministerialServant = false,
            outlineIds = listOf("o-1"),
        ),
    )

    private val visitingSpeakers = listOf(
        VisitingProgrammeSpeaker(
            id = "v-1",
            name = "Sam Visitor",
            congregation = "Hollybank",
            contact = "082 000 0000",
            active = true,
            outlineIds = listOf("o-42"),
        ),
    )

    private val awayTalk = AwayTalk(
        id = "away-1",
        date = "2026-12-06",
        participantId = "p-ada",
        speakerName = "Ada Elder",
        outlineId = "o-1",
        talkNumber = 1,
        title = "How Well Do You Know God?",
        customOutline = false,
        destination = "Northside",
        notes = "",
        rowVersion = 1,
    )

    private val programme = PublicTalkProgramme(
        suggestionsEnabled = true,
        outlines = outlines,
        speakers = speakers,
        visitingSpeakers = visitingSpeakers,
        awayTalks = listOf(awayTalk),
        suggestions = emptyList(),
    )

    private val noOpProgrammeActions = PublicTalkProgrammeActions(
        onReload = {},
        onSaveOutline = { _, _, _, _ -> },
        onSaveSpeaker = { _, _ -> },
        onSaveVisiting = { _, _, _, _, _, _ -> },
        onSaveAway = { _, _, _, _, _, _, _ -> },
        onDeleteAway = {},
        onPreviewAutoFill = { _, _, _, _ -> },
        onApplyAutoFill = { _, _, _, _ -> },
        onImportCsv = { _, _, _ -> },
        onToggleSuggestions = {},
        onReviewSuggestion = { _, _ -> },
    )

    @Composable
    private fun AwayTalksScreen(programmeState: PublicTalkProgrammeUiState, actions: PublicTalkProgrammeActions) {
        CongregationAssistantTheme(darkTheme = false) {
            PublicTalksScreen(
                schedule = null,
                loading = false,
                today = today,
                onRefresh = {},
                onOpenSchedule = null,
                canManageProgramme = true,
                programmeState = programmeState,
                onShowProgramme = {},
                programmeActions = actions,
            )
        }
    }

    /** While the keyboard opens, a dialog moves above it, and a tap can land beside its target. */
    private fun closeKeyboard() = Espresso.closeSoftKeyboard()

    private fun samplePublicTalk(rowVersion: Int = 1) = PublicTalk(
        id = "talk-1",
        date = "2026-12-06",
        talkNumber = 1,
        title = "Original Title",
        speakerName = "Sam Visitor",
        isLocal = false,
        speakerParticipantId = null,
        chairmanParticipantId = null,
        chairmanName = null,
        watchtowerReaderParticipantId = null,
        watchtowerReaderName = null,
        songNumber = 10,
        status = "planned",
        rowVersion = rowVersion,
        speakerCongregation = "Hollybank",
        hasMedia = false,
        speakerStays = false,
    )

    @Test
    fun publicTalkEditDialog_preservesDraftAndOpenPickersAcrossRecreationAndResetsOnNewVersion() {
        val restorationTester = StateRestorationTester(composeRule)
        var talk by mutableStateOf(samplePublicTalk(rowVersion = 1))
        val hosts = listOf(Candidate("h-1", "Grace Host", workedPreviousWeek = false, groupId = 1))
        val people = PublicTalkPeopleChoices(
            date = "2026-12-06",
            people = PublicTalkPeople(emptyList(), emptyList(), emptyList(), hospitalityHosts = hosts),
            loading = false,
        )

        restorationTester.setContent {
            CongregationAssistantTheme(darkTheme = false) {
                PublicTalkEditDialog(
                    talk = talk,
                    saving = false,
                    error = null,
                    onSave = {},
                    onDismiss = {},
                    people = people,
                    outlines = outlines,
                    visitingSpeakers = visitingSpeakers,
                )
            }
        }

        val inEdit = hasAnyAncestor(hasTestTag(PUBLIC_TALK_EDIT_DIALOG_TAG))
        composeRule.onNode(hasText("Title (optional)") and inEdit).performTextReplacement("Updated Talk Title")
        closeKeyboard()
        composeRule.onNodeWithTag(PUBLIC_TALK_PICK_OUTLINE_TAG).performClick()
        composeRule.onNodeWithText("Choose outline").assertIsDisplayed()

        // Recreation keeps the open outline picker and unsaved title draft intact.
        restorationTester.emulateSavedInstanceStateRestore()
        composeRule.onNodeWithText("Choose outline").assertIsDisplayed()
        composeRule.onNode(hasText("Close") and hasClickAction()).performClick()
        composeRule.onNode(hasText("Updated Talk Title") and hasSetTextAction() and inEdit).assertIsDisplayed()

        // Updating rowVersion resets the draft cleanly to the new server version.
        composeRule.runOnIdle {
            talk = samplePublicTalk(rowVersion = 2).copy(title = "Server Refreshed Title")
        }
        composeRule.onNode(hasText("Server Refreshed Title") and hasSetTextAction() and inEdit).assertIsDisplayed()
    }

    @Test
    fun publicTalkCreateDialog_preservesOpenPickerAcrossRecreation() {
        val restorationTester = StateRestorationTester(composeRule)
        val people = PublicTalkPeopleChoices(
            date = "2026-12-06",
            people = PublicTalkPeople(emptyList(), emptyList(), emptyList()),
            loading = false,
        )

        restorationTester.setContent {
            CongregationAssistantTheme(darkTheme = false) {
                PublicTalkCreateDialog(
                    dates = listOf(LocalDate.of(2026, 12, 6)),
                    people = people,
                    saving = false,
                    error = null,
                    onDateChosen = { _, _ -> },
                    onSave = {},
                    onDismiss = {},
                    outlines = outlines,
                )
            }
        }

        composeRule.onNodeWithText(friendlyDate("2026-12-06")).performClick()
        composeRule.onNodeWithTag(PUBLIC_TALK_PICK_OUTLINE_TAG).performClick()
        composeRule.onNodeWithText("Choose outline").assertIsDisplayed()

        restorationTester.emulateSavedInstanceStateRestore()
        composeRule.onNodeWithText("Choose outline").assertIsDisplayed()
    }

    @Test
    fun publicTalkCreateDialog_filledInForTheCircuitOverseer_keepsWhatWasTypedAcrossRecreation() {
        val restorationTester = StateRestorationTester(composeRule)
        val saved = mutableListOf<PublicTalkCreateRequest>()
        val carl = Candidate("p-carl", "Carl Elder", workedPreviousWeek = false, groupId = null)
        val people = PublicTalkPeopleChoices(
            date = "2026-12-06",
            people = PublicTalkPeople(emptyList(), listOf(carl), emptyList()),
            loading = false,
        )
        restorationTester.setContent {
            CongregationAssistantTheme(darkTheme = false) {
                PublicTalkCreateDialog(
                    dates = listOf(LocalDate.of(2026, 12, 6)),
                    people = people,
                    saving = false,
                    error = null,
                    onDateChosen = { _, _ -> },
                    onSave = { saved += it },
                    onDismiss = {},
                    start = PublicTalkStart("2026-12-06", "Morgan Example", "Walk With God"),
                )
            }
        }

        // It opens on the talk, not on the choice of a date.
        composeRule.onNode(hasText("Walk With God") and hasSetTextAction()).performTextReplacement("Walk With Him")
        closeKeyboard()
        composeRule.onNodeWithText("Carl Elder").performScrollTo().performClick()
        restorationTester.emulateSavedInstanceStateRestore()
        composeRule.onNodeWithText("Add talk").performClick()
        composeRule.runOnIdle {
            val request = saved.single()
            assertEquals(listOf("2026-12-06", "Walk With Him", "p-carl"), listOf(request.date, request.title, request.chairmanParticipantId))
            assertEquals("Morgan Example", request.visitingSpeaker?.name)
        }
    }

    @Test
    fun publicTalksScreen_preservesOpenDialogAndCsvWithinCapAcrossRecreation() {
        val restorationTester = StateRestorationTester(composeRule)
        restorationTester.setContent {
            AwayTalksScreen(PublicTalkProgrammeUiState(loading = false, programme = programme), noOpProgrammeActions)
        }

        // Switch to Programme > Import CSV, paste a normal payload, and verify it survives recreation.
        composeRule.onNodeWithText("Programme").performClick()
        composeRule.onNodeWithText("Import CSV").performClick()
        composeRule.onNode(hasText("CSV content") and hasSetTextAction())
            .performTextInput("visiting,2026-12-06,Sam Visitor")
        closeKeyboard()

        restorationTester.emulateSavedInstanceStateRestore()
        composeRule.onNode(hasText("visiting,2026-12-06,Sam Visitor") and hasSetTextAction()).assertIsDisplayed()

        // Switch to Away talks, open Edit away talk, and verify it stays open after recreation.
        composeRule.onNodeWithText("Away talks").performClick()
        composeRule.onNode(hasText("Edit") and hasClickAction()).performClick()
        composeRule.onNodeWithTag(PUBLIC_TALK_AWAY_DIALOG_TAG).assertIsDisplayed()

        restorationTester.emulateSavedInstanceStateRestore()
        composeRule.onNodeWithTag(PUBLIC_TALK_AWAY_DIALOG_TAG).assertIsDisplayed()
    }

    @Test
    fun awayTalkDialog_keepsWhatWasTypedWhenAColleagueDeletesTheTalk() {
        val restorationTester = StateRestorationTester(composeRule)
        var programmeState by mutableStateOf(PublicTalkProgrammeUiState(loading = false, programme = programme))
        val saved = mutableListOf<Pair<AwayTalk?, String>>()
        val actions = noOpProgrammeActions.copy(
            onSaveAway = { talk, _, _, _, _, destination, _ -> saved += talk to destination },
        )
        restorationTester.setContent { AwayTalksScreen(programmeState, actions) }

        composeRule.onNodeWithText("Away talks").performClick()
        composeRule.onNode(hasText("Edit") and hasClickAction()).performClick()
        val inAway = hasAnyAncestor(hasTestTag(PUBLIC_TALK_AWAY_DIALOG_TAG))
        composeRule.onNode(hasText("Destination congregation") and inAway).performScrollTo().performTextReplacement("Southside Hall")

        // A reload no longer has the talk: the dialog stays, with what was typed.
        composeRule.runOnIdle {
            programmeState = programmeState.copy(programme = programme.copy(awayTalks = emptyList()))
        }
        composeRule.onNode(hasText("Southside Hall") and hasSetTextAction() and inAway).performScrollTo().assertIsDisplayed()

        // It is sent as a change of that talk, for WordPress to refuse, and never as a new one.
        composeRule.onNode(hasText("Save") and hasClickAction() and inAway).performClick()
        composeRule.runOnIdle {
            assertEquals(listOf("away-1" to 1), saved.map { (talk, _) -> talk?.id to talk?.rowVersion })
            assertEquals(listOf("Southside Hall"), saved.map { (_, destination) -> destination })
            programmeState = programmeState.copy(mutationError = "Away talk not found.")
        }
        composeRule.onNode(hasText("Away talk not found.") and inAway).assertIsDisplayed()
        composeRule.onNode(hasText("Southside Hall") and hasSetTextAction() and inAway).assertExists()

        // Made again by Android, the screen has nothing to show of a talk that is gone.
        restorationTester.emulateSavedInstanceStateRestore()
        composeRule.onNodeWithTag(PUBLIC_TALK_AWAY_DIALOG_TAG).assertDoesNotExist()
    }

    @Test
    fun awayTalkDelete_closesItsQuestionOnceTheTalkIsDeleted() {
        var programmeState by mutableStateOf(PublicTalkProgrammeUiState(loading = false, programme = programme))
        composeRule.setContent { AwayTalksScreen(programmeState, noOpProgrammeActions) }

        composeRule.onNodeWithText("Away talks").performClick()
        composeRule.onNode(hasText("Delete") and hasClickAction()).performClick()
        composeRule.onNodeWithText("Delete this away talk?").assertIsDisplayed()

        composeRule.runOnIdle {
            programmeState = programmeState.copy(
                programme = programme.copy(awayTalks = emptyList()),
                mutationSuccessCount = programmeState.mutationSuccessCount + 1,
            )
        }
        composeRule.onNodeWithText("Delete this away talk?").assertDoesNotExist()
    }

    @Test
    fun outlineChecklist_keepsThePersonsTicksWhenAColleagueChangesTheOutlines() {
        var speaker by mutableStateOf(speakers.first())
        val saved = mutableListOf<Set<String>>()
        composeRule.setContent {
            CongregationAssistantTheme(darkTheme = false) {
                ProgrammeDialogsHost(
                    dialog = ProgrammeEditorDialog.SpeakerOutlines(speaker),
                    dialogKey = ProgrammeEditorDialog.SpeakerOutlines(speaker).toKey(openedAt = "1"),
                    programme = programme,
                    today = today,
                    weekendMeetingDay = "Sunday",
                    saving = false,
                    serverError = null,
                    mutationSuccessCount = 0,
                    actions = noOpProgrammeActions.copy(onSaveSpeaker = { _, outlineIds -> saved += outlineIds.toSet() }),
                    onDismiss = {},
                )
            }
        }
        val first = hasText("No. 1 · How Well Do You Know God?") and isToggleable()
        val second = hasText("No. 42 · How Love Conquers Hatred") and isToggleable()
        composeRule.onNode(first).performScrollTo().assertIsOn().performClick().assertIsOff()

        // A colleague gave this speaker another outline meanwhile.
        composeRule.runOnIdle { speaker = speaker.copy(outlineIds = listOf("o-1", "o-42")) }
        composeRule.onNode(first).performScrollTo().assertIsOff()
        composeRule.onNode(second).performScrollTo().assertIsOn()
        composeRule.onNode(hasText("Save") and hasClickAction()).performClick()
        composeRule.runOnIdle { assertEquals(listOf(setOf("o-42")), saved) }
    }

    @Test
    fun programmeDialogsHost_preservesAwayOutlineVisitingChecklistAndAutoCloseAcrossRecreation() {
        val restorationTester = StateRestorationTester(composeRule)
        var dialog by mutableStateOf<ProgrammeEditorDialog?>(ProgrammeEditorDialog.Away(awayTalk))
        var mutationSuccessCount by mutableIntStateOf(0)
        var dismissCount = 0

        restorationTester.setContent {
            CongregationAssistantTheme(darkTheme = false) {
                ProgrammeDialogsHost(
                    dialog = dialog,
                    dialogKey = dialog?.toKey(openedAt = "1"),
                    programme = programme,
                    today = today,
                    weekendMeetingDay = "Sunday",
                    saving = false,
                    serverError = null,
                    mutationSuccessCount = mutationSuccessCount,
                    actions = noOpProgrammeActions,
                    onDismiss = {
                        dismissCount += 1
                        dialog = null
                    },
                )
            }
        }

        // 1. AwayTalkEditorDialog preserves edited destination and notes across recreation.
        val inAway = hasAnyAncestor(hasTestTag(PUBLIC_TALK_AWAY_DIALOG_TAG))
        composeRule.onNode(hasScrollAction() and inAway)
            .performScrollToNode(hasText("Destination congregation"))
        composeRule.onNode(hasText("Destination congregation") and inAway)
            .performTextReplacement("Southside Hall")
        restorationTester.emulateSavedInstanceStateRestore()
        composeRule.onNode(hasScrollAction() and inAway)
            .performScrollToNode(hasText("Southside Hall"))
        composeRule.onNode(hasText("Southside Hall") and hasSetTextAction() and inAway).assertIsDisplayed()

        // 2. OutlineEditorDialog preserves typed title across recreation.
        composeRule.runOnIdle { dialog = ProgrammeEditorDialog.Outline(outlines.first()) }
        val inOutline = hasAnyAncestor(hasTestTag(PUBLIC_TALK_OUTLINE_DIALOG_TAG))
        composeRule.onNode(hasText("Title") and inOutline).performTextReplacement("Revised Outline Theme")
        restorationTester.emulateSavedInstanceStateRestore()
        composeRule.onNode(hasText("Revised Outline Theme") and hasSetTextAction() and inOutline).assertIsDisplayed()

        // 3. VisitingSpeakerEditorDialog preserves edited speaker name and search query.
        composeRule.runOnIdle { dialog = ProgrammeEditorDialog.Visiting(visitingSpeakers.first()) }
        val inVisiting = hasAnyAncestor(hasTestTag(PUBLIC_TALK_VISITING_DIALOG_TAG))
        composeRule.onNode(hasText("Speaker name") and inVisiting).performTextReplacement("Samuel Visitor")
        composeRule.onNode(hasScrollAction() and inVisiting).performScrollToNode(hasText("Search outlines"))
        composeRule.onNode(hasText("Search outlines") and inVisiting).performTextInput("Love")
        restorationTester.emulateSavedInstanceStateRestore()
        composeRule.onNode(hasText("Samuel Visitor") and hasSetTextAction() and inVisiting).assertIsDisplayed()

        // 4. OutlineChecklistDialog preserves query and toggled outline selection (including empty set).
        composeRule.runOnIdle { dialog = ProgrammeEditorDialog.SpeakerOutlines(speakers.first()) }
        composeRule.onNode(hasText("Search outlines by number or title") and hasSetTextAction())
            .performTextInput("God")
        closeKeyboard()
        composeRule.onNode(hasText("No. 1 · How Well Do You Know God?") and isToggleable())
            .assertIsOn()
            .performClick()
            .assertIsOff()
        restorationTester.emulateSavedInstanceStateRestore()
        composeRule.onNode(hasText("God") and hasSetTextAction()).assertIsDisplayed()
        composeRule.onNode(hasText("0 outlines selected")).assertIsDisplayed()

        // 5. An in-flight save completing during recreation advances mutationSuccessCount and auto-closes.
        val countBeforeSave = dismissCount
        composeRule.runOnIdle { mutationSuccessCount += 1 }
        composeRule.waitForIdle()
        composeRule.runOnIdle { assertEquals(countBeforeSave + 1, dismissCount) }
    }

    @Test
    fun publicTalkEditDialog_restoredWithAnotherTalk_keepsThatTalksOwnDetailsAndAsksNothing() {
        val restorationTester = StateRestorationTester(composeRule)
        // Not Compose state: the open dialog never sees the change, only the restored one does, as
        // when Android closed the app in the background and another talk is opened after it.
        var talk = samplePublicTalk()

        restorationTester.setContent {
            CongregationAssistantTheme(darkTheme = false) {
                PublicTalkEditDialog(
                    talk = talk,
                    saving = false,
                    error = null,
                    onSave = {},
                    onDismiss = {},
                    onDelete = {},
                )
            }
        }

        val inEdit = hasAnyAncestor(hasTestTag(PUBLIC_TALK_EDIT_DIALOG_TAG))
        composeRule.onNode(hasText("Title (optional)") and inEdit).performTextReplacement("Typed For The First Talk")
        closeKeyboard()
        composeRule.onNodeWithTag(PUBLIC_TALK_DELETE_TAG).performScrollTo().performClick()
        composeRule.onNodeWithTag(PUBLIC_TALK_DELETE_CONFIRM_TAG).assertIsDisplayed()

        talk = samplePublicTalk().copy(id = "talk-2", date = "2026-12-13", title = "Title Of The Second Talk")
        restorationTester.emulateSavedInstanceStateRestore()

        composeRule.onNodeWithTag(PUBLIC_TALK_DELETE_CONFIRM_TAG).assertDoesNotExist()
        composeRule.onNode(hasText("Title Of The Second Talk") and hasSetTextAction() and inEdit)
            .performScrollTo().assertIsDisplayed()
        composeRule.onNode(hasText("Typed For The First Talk")).assertDoesNotExist()
    }

    @Test
    fun awayTalkDialog_savesWithTheVersionItWasOpenedWithAfterANewerOneLoads() {
        val restorationTester = StateRestorationTester(composeRule)
        var programmeState by mutableStateOf(PublicTalkProgrammeUiState(loading = false, programme = programme))
        val saved = mutableListOf<Pair<AwayTalk?, String>>()
        val actions = noOpProgrammeActions.copy(
            onSaveAway = { talk, _, _, _, _, destination, _ -> saved += talk to destination },
        )

        restorationTester.setContent { AwayTalksScreen(programmeState, actions) }

        composeRule.onNodeWithText("Away talks").performClick()
        composeRule.onNode(hasText("Edit") and hasClickAction()).performClick()
        val inAway = hasAnyAncestor(hasTestTag(PUBLIC_TALK_AWAY_DIALOG_TAG))
        composeRule.onNode(hasText("Destination congregation") and inAway).performScrollTo().performTextReplacement("Southside Hall")

        // Turning the phone loads the programme again, and a colleague changed the talk meanwhile.
        composeRule.runOnIdle {
            val changed = awayTalk.copy(destination = "Eastside", rowVersion = 2)
            programmeState = programmeState.copy(programme = programme.copy(awayTalks = listOf(changed)))
        }
        restorationTester.emulateSavedInstanceStateRestore()
        composeRule.onNode(hasText("Save") and hasClickAction() and inAway).performClick()

        // WordPress refuses version 1, so the colleague's change is not undone unseen.
        composeRule.runOnIdle {
            assertEquals(listOf("away-1" to 1), saved.map { (talk, _) -> talk?.id to talk?.rowVersion })
            assertEquals(listOf("Southside Hall"), saved.map { (_, destination) -> destination })
        }
    }

    @Test
    fun programmeDialogsHost_closesAfterASaveWhenARestartCountsSavesFromZero() {
        val restorationTester = StateRestorationTester(composeRule)
        // Replaced, not changed: the open dialog never sees the count go back.
        var successCount = mutableIntStateOf(3)
        var dismissCount = 0

        restorationTester.setContent {
            CongregationAssistantTheme(darkTheme = false) {
                ProgrammeDialogsHost(
                    dialog = ProgrammeEditorDialog.Away(null),
                    dialogKey = ProgrammeEditorDialog.Away(null).toKey(openedAt = "1"),
                    programme = programme,
                    today = today,
                    weekendMeetingDay = "Sunday",
                    saving = false,
                    serverError = null,
                    mutationSuccessCount = successCount.intValue,
                    actions = noOpProgrammeActions,
                    onDismiss = { dismissCount += 1 },
                )
            }
        }
        composeRule.onNodeWithTag(PUBLIC_TALK_AWAY_DIALOG_TAG).assertIsDisplayed()

        successCount = mutableIntStateOf(0)
        restorationTester.emulateSavedInstanceStateRestore()
        composeRule.runOnIdle { assertEquals(0, dismissCount) }

        composeRule.runOnIdle { successCount.intValue = 1 }
        composeRule.waitForIdle()
        composeRule.runOnIdle { assertEquals(1, dismissCount) }
    }

    @Test
    fun awayTalkDialog_openedAfterAnotherTalkWasDeletedMeanwhile_showsItsOwnDetails() {
        val restorationTester = StateRestorationTester(composeRule)
        // Not Compose state, so only the restored screen sees that the talk is gone.
        var programmeState = PublicTalkProgrammeUiState(loading = false, programme = programme)

        restorationTester.setContent { AwayTalksScreen(programmeState, noOpProgrammeActions) }

        composeRule.onNodeWithText("Away talks").performClick()
        composeRule.onNode(hasText("Edit") and hasClickAction()).performClick()
        val inAway = hasAnyAncestor(hasTestTag(PUBLIC_TALK_AWAY_DIALOG_TAG))
        composeRule.onNode(hasText("Destination congregation") and inAway).performScrollTo().performTextReplacement("Southside Hall")

        val other = awayTalk.copy(id = "away-2", date = "2026-12-13", destination = "Westbrook")
        programmeState = programmeState.copy(programme = programme.copy(awayTalks = listOf(other)))
        restorationTester.emulateSavedInstanceStateRestore()
        composeRule.onNodeWithTag(PUBLIC_TALK_AWAY_DIALOG_TAG).assertDoesNotExist()

        composeRule.onNode(hasText("Edit") and hasClickAction()).performClick()
        composeRule.onNode(hasText("Westbrook") and hasSetTextAction() and inAway).performScrollTo().assertIsDisplayed()
        composeRule.onNode(hasText("Southside Hall")).assertDoesNotExist()
    }

    @Test
    fun ownOutlineSuggestionDialog_preservesChosenOutlinesAndQueryAcrossRecreation() {
        val restorationTester = StateRestorationTester(composeRule)
        val ownOutlines = OwnPublicTalkOutlines(
            outlines = outlines,
            selected = listOf("o-1"),
            pending = null,
        )

        restorationTester.setContent {
            CongregationAssistantTheme(darkTheme = false) {
                OwnOutlineSuggestionDialog(
                    outlines = ownOutlines,
                    loading = false,
                    saving = false,
                    error = null,
                    onDismiss = {},
                    onSave = {},
                )
            }
        }

        composeRule.onNode(hasText("No. 42 · How Love Conquers Hatred") and isToggleable())
            .assertIsOff()
            .performClick()
            .assertIsOn()
        composeRule.onNode(hasText("Search outlines by number or title") and hasSetTextAction())
            .performTextInput("Love")

        restorationTester.emulateSavedInstanceStateRestore()
        composeRule.onNode(hasText("2 outlines selected")).assertIsDisplayed()
        composeRule.onNode(hasText("Love") and hasSetTextAction()).assertIsDisplayed()
        composeRule.onNode(hasText("No. 42 · How Love Conquers Hatred") and isToggleable()).assertIsOn()
    }

    @Test
    fun awayTalkDialog_openedAgainAfterARestartNeverShowedIt_startsEmptyAndStaysOpen() {
        val restorationTester = StateRestorationTester(composeRule)
        // Replaced, not changed: only the restored screen is without the programme.
        var programmeState = mutableStateOf(PublicTalkProgrammeUiState(loading = false, programme = programme))
        val onScreen = mutableStateOf(true)
        restorationTester.setContent {
            if (onScreen.value) AwayTalksScreen(programmeState.value, noOpProgrammeActions)
        }
        val inAway = hasAnyAncestor(hasTestTag(PUBLIC_TALK_AWAY_DIALOG_TAG))
        composeRule.onNodeWithText("Away talks").performClick()
        composeRule.onNodeWithText("Add away talk").performClick()
        composeRule.onNode(hasText("Destination congregation") and inAway).performScrollTo().performTextReplacement("Typed Before")

        // After the restart the programme does not load, and the person leaves the screen.
        programmeState = mutableStateOf(PublicTalkProgrammeUiState(loading = true))
        restorationTester.emulateSavedInstanceStateRestore()
        composeRule.onNodeWithTag(PUBLIC_TALK_AWAY_DIALOG_TAG).assertDoesNotExist()
        composeRule.runOnIdle { onScreen.value = false }
        composeRule.waitForIdle()

        // Later it is there, and something was saved since: a new form is new, and is not closed at once.
        composeRule.runOnIdle {
            programmeState.value = PublicTalkProgrammeUiState(loading = false, programme = programme, mutationSuccessCount = 1)
            onScreen.value = true
        }
        composeRule.onNodeWithText("Away talks").performClick()
        composeRule.onNodeWithText("Add away talk").performClick()
        composeRule.onNodeWithTag(PUBLIC_TALK_AWAY_DIALOG_TAG).assertIsDisplayed()
        composeRule.onNode(hasText("Destination congregation") and inAway).performScrollTo().assertIsDisplayed()
        composeRule.onNode(hasText("Typed Before")).assertDoesNotExist()
    }

    /** Shows one dialog of the programme, restored with what [dialog] gives by then. */
    private fun showRestorable(actions: PublicTalkProgrammeActions, dialog: () -> ProgrammeEditorDialog): StateRestorationTester {
        val restorationTester = StateRestorationTester(composeRule)
        restorationTester.setContent {
            CongregationAssistantTheme(darkTheme = false) {
                val shown = dialog()
                ProgrammeDialogsHost(
                    dialog = shown,
                    dialogKey = shown.toKey(openedAt = "1"),
                    programme = programme,
                    today = today,
                    weekendMeetingDay = "Sunday",
                    saving = false,
                    serverError = null,
                    mutationSuccessCount = 0,
                    actions = actions,
                    onDismiss = {},
                )
            }
        }
        return restorationTester
    }

    @Test
    fun visitingSpeakerDialog_takesOverAColleaguesChangesWhereNothingWasTyped() {
        var speaker by mutableStateOf(visitingSpeakers.first())
        val saved = mutableListOf<List<Any?>>()
        val actions = noOpProgrammeActions.copy(
            onSaveVisiting = { id, name, congregation, contact, active, outlineIds ->
                saved += listOf(id, name, congregation, contact, active, outlineIds.toSet())
            },
        )
        val restorationTester = showRestorable(actions) { ProgrammeEditorDialog.Visiting(speaker) }
        val inVisiting = hasAnyAncestor(hasTestTag(PUBLIC_TALK_VISITING_DIALOG_TAG))
        composeRule.onNode(hasText("Speaker name") and inVisiting).performScrollTo().performTextReplacement("Samuel Visitor")
        closeKeyboard()

        // Turning the phone loads the programme again, with a colleague's changes in it.
        restorationTester.emulateSavedInstanceStateRestore()
        composeRule.runOnIdle { speaker = speaker.copy(contact = "083 111 1111", active = false, outlineIds = listOf("o-1", "o-42")) }
        composeRule.onNode(hasText("Save") and hasClickAction() and inVisiting).performClick()
        composeRule.runOnIdle {
            assertEquals(
                listOf(listOf("v-1", "Samuel Visitor", "Hollybank", "083 111 1111", false, setOf("o-1", "o-42"))),
                saved,
            )
        }
    }

    @Test
    fun outlineDialog_doesNotBringBackAnOutlineAColleagueRetired() {
        var outline by mutableStateOf(outlines.first())
        val saved = mutableListOf<List<Any?>>()
        val actions = noOpProgrammeActions.copy(
            onSaveOutline = { id, number, title, active -> saved += listOf(id, number, title, active) },
        )
        val restorationTester = showRestorable(actions) { ProgrammeEditorDialog.Outline(outline) }
        val inOutline = hasAnyAncestor(hasTestTag(PUBLIC_TALK_OUTLINE_DIALOG_TAG))
        composeRule.onNode(hasText("Title") and inOutline).performTextReplacement("Typed Title")
        closeKeyboard()

        restorationTester.emulateSavedInstanceStateRestore()
        composeRule.runOnIdle { outline = outline.copy(title = "Their Title", active = false) }
        composeRule.onNode(hasText("Save") and hasClickAction() and inOutline).performClick()
        composeRule.runOnIdle { assertEquals(listOf(listOf("o-1", 1, "Typed Title", false)), saved) }
    }
}

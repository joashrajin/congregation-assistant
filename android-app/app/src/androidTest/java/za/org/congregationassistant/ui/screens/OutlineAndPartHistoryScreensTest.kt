package za.org.congregationassistant.ui.screens

import androidx.activity.ComponentActivity
import androidx.compose.foundation.layout.Box
import androidx.compose.foundation.layout.height
import androidx.compose.foundation.layout.wrapContentHeight
import androidx.compose.foundation.lazy.items
import androidx.compose.material3.Text
import androidx.compose.runtime.CompositionLocalProvider
import androidx.compose.runtime.mutableStateOf
import androidx.compose.ui.Alignment
import androidx.compose.ui.Modifier
import androidx.compose.ui.platform.LocalDensity
import androidx.compose.ui.platform.ViewRootForTest
import androidx.compose.ui.semantics.SemanticsActions
import androidx.compose.ui.test.assertCountEquals
import androidx.compose.ui.test.assertIsDisplayed
import androidx.compose.ui.test.assertIsEnabled
import androidx.compose.ui.test.assertIsFocused
import androidx.compose.ui.test.assertIsNotDisplayed
import androidx.compose.ui.test.assertTextContains
import androidx.compose.ui.test.assertTextEquals
import androidx.compose.ui.test.getUnclippedBoundsInRoot
import androidx.compose.ui.test.hasAnyAncestor
import androidx.compose.ui.test.hasClickAction
import androidx.compose.ui.test.hasContentDescription
import androidx.compose.ui.test.hasScrollAction
import androidx.compose.ui.test.hasScrollToNodeAction
import androidx.compose.ui.test.hasSetTextAction
import androidx.compose.ui.test.hasText
import androidx.compose.ui.test.isDialog
import androidx.compose.ui.test.junit4.v2.createAndroidComposeRule
import androidx.compose.ui.test.onAllNodesWithText
import androidx.compose.ui.test.onNodeWithTag
import androidx.compose.ui.test.onNodeWithText
import androidx.compose.ui.test.performClick
import androidx.compose.ui.test.performScrollTo
import androidx.compose.ui.test.performScrollToNode
import androidx.compose.ui.test.performSemanticsAction
import androidx.compose.ui.test.performTextInput
import androidx.compose.ui.test.performTextReplacement
import androidx.compose.ui.unit.Density
import androidx.compose.ui.unit.dp
import androidx.compose.ui.unit.height
import androidx.core.graphics.Insets
import androidx.core.view.ViewCompat
import androidx.core.view.WindowInsetsCompat
import androidx.test.ext.junit.runners.AndroidJUnit4
import org.junit.Assert.assertEquals
import org.junit.Rule
import org.junit.Test
import org.junit.runner.RunWith
import za.org.congregationassistant.data.Candidate
import za.org.congregationassistant.data.CandidateHistory
import za.org.congregationassistant.data.CandidatePartner
import za.org.congregationassistant.data.OutlineUse
import za.org.congregationassistant.data.PublicTalk
import za.org.congregationassistant.data.PublicTalkDetailsRequest
import za.org.congregationassistant.data.PublicTalkPeople
import za.org.congregationassistant.data.TalkOutline
import za.org.congregationassistant.data.VisitingProgrammeSpeaker
import za.org.congregationassistant.ui.PublicTalkPeopleChoices
import za.org.congregationassistant.ui.SwapKind
import za.org.congregationassistant.ui.SwapTarget
import za.org.congregationassistant.ui.SwapUiState
import za.org.congregationassistant.ui.theme.CongregationAssistantTheme

/** The dates of an outline in a talk's dialog and of a midweek part in the list of names, at 200% text (plugin 0.1.316). */
@RunWith(AndroidJUnit4::class)
class OutlineAndPartHistoryScreensTest {
    @get:Rule
    val composeRule = createAndroidComposeRule<ComponentActivity>()

    private fun setLargeTextContent(content: @androidx.compose.runtime.Composable () -> Unit) {
        composeRule.setContent {
            CompositionLocalProvider(LocalDensity provides Density(LocalDensity.current.density, 2f)) {
                CongregationAssistantTheme(darkTheme = false, content = content)
            }
        }
    }

    @Test
    fun talkEditor_largeTextShowsTheDatesOfAnOutlineAndNotesARepeatWithoutStoppingTheSave() {
        val saved = mutableListOf<PublicTalkDetailsRequest>()
        val failed = mutableStateOf(false)
        val outlines = listOf(
            TalkOutline(
                "outline-12", 12, "God Respects Authority", active = true,
                uses = listOf(
                    OutlineUse("talk-1", "2030-01-13", given = false, speakerName = null),
                    OutlineUse("talk-0", "2029-11-04", given = true, speakerName = "Carlos Visitor"),
                ),
            ),
            TalkOutline("outline-18", 18, "Make Jehovah Your Stronghold", active = true, uses = emptyList()),
        )
        val talk = PublicTalk(
            id = "talk-1", date = "2030-01-13", talkNumber = 18, title = "Make Jehovah Your Stronghold", speakerName = "Vic Visitor",
            isLocal = false, speakerParticipantId = null, chairmanParticipantId = null, chairmanName = null,
            watchtowerReaderParticipantId = null, watchtowerReaderName = null, songNumber = null, status = "planned", rowVersion = 7,
            speakerCongregation = "Riverside",
        )
        setLargeTextContent {
            PublicTalkEditDialog(
                talk = talk, saving = false, error = null, onSave = { saved += it }, onDismiss = {}, outlines = outlines,
                programmeFailed = failed.value,
            )
        }
        composeRule.onNodeWithText("No record of it here", useUnmergedTree = true).performScrollTo().assertIsDisplayed()
        composeRule.onNodeWithTag(PUBLIC_TALK_REPEAT_NOTE_TAG).assertDoesNotExist()

        composeRule.onNodeWithTag(PUBLIC_TALK_PICK_OUTLINE_TAG).performScrollTo().performClick()
        // The talk being edited is not one of the outline's uses; outline 12 shows an inline repeat badge before selection.
        composeRule.onNode(hasText("No. 12 · God Respects Authority") and hasClickAction())
            .performScrollTo()
            .assertTextContains("Last given here ${shortDate("2029-11-04")}")
            .assertTextContains("Within 26 weeks")
            .performClick()

        val number = composeRule.onNode(hasText("Talk number (optional)") and hasSetTextAction())
        number.assertTextContains("12")
        composeRule.onNodeWithTag(PUBLIC_TALK_REPEAT_NOTE_TAG).performScrollTo()
        composeRule.onNodeWithText("Outline 12 was given here on ${shortDate("2029-11-04")} by Carlos Visitor.", substring = true).assertExists()
        composeRule.onNode(hasText("Save") and hasClickAction()).performClick()
        composeRule.runOnIdle { assertEquals(12, saved.single().talkNumber) }

        // The outlines could not be read again: their dates may be old, so they go, and the window says so.
        failed.value = true
        composeRule.onNodeWithTag(PUBLIC_TALK_REPEAT_NOTE_TAG).assertDoesNotExist()
        composeRule.onNodeWithText(OUTLINE_DATES_FAILED).performScrollTo().assertIsDisplayed()
        composeRule.onNodeWithTag(PUBLIC_TALK_PICK_OUTLINE_TAG).assertExists()
        failed.value = false
        composeRule.onNodeWithTag(PUBLIC_TALK_REPEAT_NOTE_TAG).assertExists()

        number.performScrollTo().performTextReplacement("18")
        composeRule.onNodeWithTag(PUBLIC_TALK_REPEAT_NOTE_TAG).assertDoesNotExist()
    }

    @Test
    fun namesForAPart_largeTextShowAndReadOutWhenEachHadItLast() {
        val partner = CandidatePartner("Sarah Sister", count = 2, lastDate = "2029-11-14")
        val candidates = listOf(
            Candidate("p-1", "Hannah Sister", workedPreviousWeek = true, groupId = null, history = CandidateHistory("2029-10-10", partner)),
            Candidate("p-2", "Lea Sister", workedPreviousWeek = false, groupId = null, history = CandidateHistory(null, partner.copy(count = 0, lastDate = null))),
        )
        val target = SwapTarget(
            kind = SwapKind.MEETING, key = "meeting:a-1", title = "Following Up, Assistant", role = "assistant",
            currentParticipantId = null, currentDisplayName = null, allowClear = false, allowChange = true,
        )
        setLargeTextContent {
            SwapCandidateDialog(
                state = SwapUiState(target = target, candidates = candidates, loading = false),
                onDismiss = {}, onRetryCandidates = {}, onSave = {},
            )
        }
        val list = composeRule.onNode(hasScrollAction())
        list.performScrollToNode(hasText("for the same partner go back six months", substring = true))
        val hannah = hasContentDescription(
            "Hannah Sister, had an assignment last week, last on this part: ${shortDate("2029-10-10")}, " +
                "with Sarah Sister: 2 times, last ${shortDate("2029-11-14")}",
        )
        list.performScrollToNode(hannah)
        composeRule.onNode(hannah).assertIsDisplayed()
        list.performScrollToNode(hasContentDescription("Lea Sister"))
        composeRule.onNode(hasContentDescription("Lea Sister")).assertIsDisplayed()
    }

    @Test
    fun talkEditor_virtualizedPickersRenderBeyondFiftyItemsWithLiveCountsAndInlineBadges() {
        val outlines = (1..60).map { i ->
            val uses = if (i == 1) {
                listOf(OutlineUse("talk-0", "2029-11-04", given = true, speakerName = "Carlos Visitor"))
            } else {
                emptyList()
            }
            TalkOutline("outline-$i", i, "Outline Theme $i", active = true, uses = uses)
        }
        val visitingSpeakers = (1..60).map { i ->
            VisitingProgrammeSpeaker("vis-$i", "Speaker %02d".format(i), "Congregation $i", "", active = true, outlineIds = emptyList())
        }
        val hosts = (1..60).map { i ->
            Candidate("host-$i", "Host %02d".format(i), workedPreviousWeek = false, groupId = 1)
        }
        val talk = PublicTalk(
            id = "talk-1", date = "2030-01-13", talkNumber = null, title = "", speakerName = "Vic Visitor",
            isLocal = false, speakerParticipantId = null, chairmanParticipantId = null, chairmanName = null,
            watchtowerReaderParticipantId = null, watchtowerReaderName = null, songNumber = null, status = "planned", rowVersion = 7,
            speakerCongregation = "Riverside",
        )
        val people = PublicTalkPeopleChoices(
            date = "2030-01-13",
            loading = false,
            people = PublicTalkPeople(speakers = emptyList(), chairmen = emptyList(), readers = emptyList(), hospitalityHosts = hosts),
        )
        setLargeTextContent {
            PublicTalkEditDialog(
                talk = talk, saving = false, error = null, onSave = {}, onDismiss = {},
                outlines = outlines, visitingSpeakers = visitingSpeakers, people = people,
            )
        }

        // Outline picker: live count, inline badge on outline 1, and scrollable past item 40/50.
        composeRule.onNodeWithTag(PUBLIC_TALK_PICK_OUTLINE_TAG).performScrollTo().performClick()
        composeRule.onNodeWithTag(PUBLIC_TALK_OUTLINE_PICKER_COUNT_TAG).assertTextContains("60 outlines")
        composeRule.onNode(hasText("No. 1 · Outline Theme 1") and hasClickAction())
            .assertTextContains("Within 26 weeks")
        composeRule.onNodeWithTag(PUBLIC_TALK_OUTLINE_PICKER_LIST_TAG)
            .performScrollToNode(hasText("No. 55 · Outline Theme 55"))
        composeRule.onNode(hasText("No. 55 · Outline Theme 55") and hasClickAction()).assertIsDisplayed()
        composeRule.onNode(hasText("Search by number or title") and hasSetTextAction()).performTextReplacement("55")
        composeRule.onNodeWithTag(PUBLIC_TALK_OUTLINE_PICKER_COUNT_TAG).assertTextContains("1 of 60 outlines")
        composeRule.onNode(hasText("No. 55 · Outline Theme 55") and hasClickAction()).performClick()

        // Visiting speaker picker: live count and scrollable past item 40/50.
        composeRule.onNodeWithTag(PUBLIC_TALK_PICK_VISITING_TAG).performScrollTo().performClick()
        composeRule.onNodeWithTag(PUBLIC_TALK_VISITING_PICKER_COUNT_TAG).assertTextContains("60 visiting speakers")
        composeRule.onNodeWithTag(PUBLIC_TALK_VISITING_PICKER_LIST_TAG)
            .performScrollToNode(hasText("Speaker 55"))
        composeRule.onNode(hasText("Speaker 55") and hasClickAction()).assertIsDisplayed().performClick()

        // Hospitality host picker: live count and scrollable past item 50.
        composeRule.onNodeWithTag(PUBLIC_TALK_PICK_HOSPITALITY_HOST_TAG).performScrollTo().performClick()
        composeRule.onNodeWithTag(PUBLIC_TALK_HOST_PICKER_COUNT_TAG).assertTextContains("60 publishers")
        composeRule.onNodeWithTag(PUBLIC_TALK_HOST_PICKER_LIST_TAG)
            .performScrollToNode(hasText("Host 55"))
        composeRule.onNode(hasText("Host 55") and hasClickAction()).assertIsDisplayed().performClick()
    }

    @Test
    fun talkPicker_inALowWindowItsSearchScrollsWithTheRowsAndTheyHaveTheRoom() {
        val low = mutableStateOf(true)
        val query = mutableStateOf("")
        setLargeTextContent {
            // What a phone on its side leaves between the title and the button.
            Box(modifier = Modifier.wrapContentHeight(Alignment.Top).height(140.dp)) {
                TalkPickerBody(
                    searchLabel = "Search publishers",
                    query = query.value,
                    onQueryChange = { query.value = it },
                    countLabel = "60 publishers",
                    countTag = PUBLIC_TALK_HOST_PICKER_COUNT_TAG,
                    listTag = PUBLIC_TALK_HOST_PICKER_LIST_TAG,
                    low = low.value,
                ) {
                    items((1..60).toList(), key = { it }) { Text("Host $it", modifier = Modifier.height(48.dp)) }
                }
            }
        }
        val list = composeRule.onNodeWithTag(PUBLIC_TALK_HOST_PICKER_LIST_TAG)
        val field = hasText("Search publishers") and hasSetTextAction()
        composeRule.onNode(field).assertIsDisplayed()
        list.performScrollToNode(hasText("Host 55"))
        composeRule.onNodeWithText("Host 55").assertIsDisplayed()
        // All of the height is the rows' by then.
        composeRule.onNodeWithTag(PUBLIC_TALK_HOST_PICKER_COUNT_TAG).assertIsNotDisplayed()
        assertEquals(140f, list.getUnclippedBoundsInRoot().height.value, 1f)
        // The search is there again at the top, and typing in it keeps it.
        list.performScrollToNode(field)
        composeRule.onNode(field).assertIsDisplayed().performTextInput("55")
        composeRule.runOnIdle { assertEquals("55", query.value) }
        composeRule.onNode(hasText("55") and hasSetTextAction()).assertIsFocused()

        // Elsewhere the search stays where it is, above the rows.
        composeRule.runOnIdle { low.value = false }
        composeRule.onNode(hasText("Search publishers") and hasSetTextAction() and hasAnyAncestor(hasScrollAction())).assertDoesNotExist()
        composeRule.onNode(field).assertIsDisplayed()
    }

    @Test
    fun swapDialog_aRefusedChangeShowsWhyAlsoFarDownTheNames() {
        val target = SwapTarget(
            kind = SwapKind.MEETING, key = "meeting:a-1", title = "Following Up, Student", role = "student",
            currentParticipantId = "p-current", currentDisplayName = "Current Holder", allowClear = true, allowChange = true,
        )
        val candidates = (1..40).map { Candidate("p-$it", "Eligible Person $it", workedPreviousWeek = false, groupId = null) }
        val state = mutableStateOf(SwapUiState(target = target, candidates = candidates, loading = false))
        composeRule.setContent {
            CongregationAssistantTheme(darkTheme = false) {
                SwapCandidateDialog(state = state.value, onDismiss = {}, onRetryCandidates = {}, onSave = {})
            }
        }
        composeRule.onNode(hasScrollToNodeAction()).performScrollToNode(hasContentDescription("Eligible Person 40"))
        composeRule.onNodeWithText("Replace: Following Up, Student").assertDoesNotExist()
        state.value = state.value.copy(error = "Someone else changed this assignment.")
        composeRule.waitForIdle()
        composeRule.onNodeWithText("Someone else changed this assignment.").assertIsDisplayed()
    }

    @Test
    fun swapDialog_keyboardUpLeavesTheNamesTheRoomOfTheOtherButtons() {
        val candidates = (1..20).map { Candidate("p-$it", "Eligible Person $it", workedPreviousWeek = false, groupId = null) }
        val target = SwapTarget(
            kind = SwapKind.MEETING, key = "meeting:a-1", title = "Following Up, Student", role = "student",
            currentParticipantId = "p-current", currentDisplayName = "Current Holder", allowClear = true, allowChange = true,
        )
        var dismissed = 0
        val low = mutableStateOf(false)
        composeRule.setContent {
            CongregationAssistantTheme(darkTheme = false) {
                SwapCandidateDialog(
                    state = SwapUiState(target = target, candidates = candidates, loading = false),
                    onDismiss = { dismissed += 1 }, onRetryCandidates = {}, onSave = {}, low = low.value,
                )
            }
        }
        val list = composeRule.onNode(hasScrollToNodeAction())
        fun assertButtons(others: Boolean) {
            composeRule.onNodeWithText("Review change").assertExists()
            listOf("Clear assignment", "Cancel").forEach {
                composeRule.onAllNodesWithText(it).assertCountEquals(if (others) 1 else 0)
            }
        }
        // Typed first, with whatever keyboard the device has; then one of a known height.
        composeRule.onNodeWithTag(SWAP_SEARCH_FIELD_TAG).performTextInput("Person 1")
        composeRule.onNodeWithTag(SWAP_SEARCH_FIELD_TAG).assertIsFocused()
        list.performScrollToNode(hasContentDescription("Eligible Person 12"))
        // Not a touch: the list scrolls a row to its top, which is under the search that stays there.
        composeRule.onNode(hasContentDescription("Eligible Person 12")).performSemanticsAction(SemanticsActions.OnClick)
        showKeyboard(0)
        assertButtons(others = true)
        list.performScrollToNode(hasText("Replace: Following Up, Student"))

        showKeyboard(700)
        assertButtons(others = false)
        // What is said above the search has made room for the names.
        composeRule.onNodeWithText("Replace: Following Up, Student").assertIsNotDisplayed()
        composeRule.onNode(hasContentDescription("Eligible Person 1")).assertIsDisplayed()
        composeRule.onNodeWithText("Selected: Eligible Person 12").assertExists()
        // The field is the same one, with the cursor still in it.
        composeRule.onNodeWithTag(SWAP_SEARCH_FIELD_TAG).assertIsFocused().assertTextContains("Person 1")

        // On its side they are beside each other, and stay. The change makes Android tell the window its
        // own keyboard again, so ours is told once more.
        low.value = true
        composeRule.waitForIdle()
        showKeyboard(700)
        assertButtons(others = true)
        low.value = false
        composeRule.waitForIdle()
        showKeyboard(700)
        assertButtons(others = false)

        showKeyboard(0)
        assertButtons(others = true)
        composeRule.onNodeWithText("Cancel").performClick()
        composeRule.runOnIdle { assertEquals(1, dismissed) }
    }

    /** Tells the dialog's window that a keyboard [height] pixels high is up, or none (0). */
    private fun showKeyboard(height: Int) {
        val dialog = (composeRule.onNode(isDialog()).fetchSemanticsNode().root as ViewRootForTest).view
        val insets = WindowInsetsCompat.Builder()
            .setInsets(WindowInsetsCompat.Type.ime(), Insets.of(0, 0, 0, height))
            .setVisible(WindowInsetsCompat.Type.ime(), height > 0)
            .build()
        composeRule.runOnUiThread { ViewCompat.dispatchApplyWindowInsets(dialog, insets) }
        composeRule.waitForIdle()
    }

    @Test
    fun swapDialog_searchAndConflictFilterKeepSelectionAndRecoverFromZeroMatches() {
        val candidates = listOf(
            Candidate("p-1", "Samuel Dlamini", workedPreviousWeek = false, groupId = null),
            Candidate("p-2", "Samson Khumalo", workedPreviousWeek = false, groupId = null, sameWeekConflict = true),
            Candidate("p-3", "David Nkosi", workedPreviousWeek = false, groupId = null),
        )
        val target = SwapTarget(
            kind = SwapKind.MEETING,
            key = "meeting:a-search",
            title = "Following Up, Student",
            role = "student",
            currentParticipantId = "p-current",
            currentDisplayName = "Current Holder",
            allowClear = true,
            allowChange = true,
        )
        setLargeTextContent {
            SwapCandidateDialog(
                state = SwapUiState(target = target, candidates = candidates, loading = false),
                onDismiss = {},
                onRetryCandidates = {},
                onSave = {},
            )
        }

        val list = composeRule.onNode(hasScrollAction())
        val searchField = composeRule.onNodeWithTag(SWAP_SEARCH_FIELD_TAG)
        val conflictToggle = composeRule.onNodeWithTag(SWAP_CONFLICT_FILTER_TAG)

        // Select Samuel Dlamini first, then filter him out and verify selection persists.
        list.performScrollToNode(hasContentDescription("Samuel Dlamini"))
        composeRule.onNode(hasContentDescription("Samuel Dlamini")).performClick()
        composeRule.onNodeWithText("Selected: Samuel Dlamini").assertIsDisplayed()

        // Filter by query.
        searchField.performTextInput("Sam")
        composeRule.onNodeWithTag(SWAP_RESULT_COUNT_TAG).assertTextEquals("Showing 2 of 3 names")
        composeRule.onNode(hasContentDescription("David Nkosi")).assertDoesNotExist()

        // Toggle same-week conflict filter to hide Samson Khumalo.
        conflictToggle.performClick()
        composeRule.onNodeWithTag(SWAP_RESULT_COUNT_TAG).assertTextEquals("Showing 1 of 3 names")
        composeRule.onNode(hasContentDescription("Samson Khumalo", substring = true)).assertDoesNotExist()

        // Type a query with zero matches; selected candidate stays shown and Clear filters restores all.
        searchField.performTextReplacement("Zzz")
        composeRule.onNodeWithTag(SWAP_RESULT_COUNT_TAG).assertTextEquals("Showing 0 of 3 names")
        composeRule.onNodeWithText("Selected: Samuel Dlamini").assertIsDisplayed()
        composeRule.onNodeWithText("Review change").assertIsEnabled()
        list.performScrollToNode(hasText("Clear filters"))
        composeRule.onNodeWithText("Clear filters").performClick()

        composeRule.onNodeWithTag(SWAP_RESULT_COUNT_TAG).assertTextEquals("Showing 3 of 3 names")
        composeRule.onNodeWithText("Selected: Samuel Dlamini").assertIsDisplayed()
    }
}

package za.org.congregationassistant.ui.screens

import androidx.activity.ComponentActivity
import androidx.compose.foundation.layout.Box
import androidx.compose.foundation.layout.Column
import androidx.compose.foundation.layout.size
import androidx.compose.foundation.layout.width
import androidx.compose.foundation.layout.wrapContentWidth
import androidx.compose.foundation.lazy.rememberLazyListState
import androidx.compose.foundation.rememberScrollState
import androidx.compose.foundation.verticalScroll
import androidx.compose.material3.Text
import androidx.compose.runtime.Composable
import androidx.compose.runtime.CompositionLocalProvider
import androidx.compose.runtime.getValue
import androidx.compose.runtime.mutableStateOf
import androidx.compose.runtime.remember
import androidx.compose.runtime.setValue
import androidx.compose.ui.Alignment
import androidx.compose.ui.Modifier
import androidx.compose.ui.platform.LocalDensity
import androidx.compose.ui.test.SemanticsMatcher
import androidx.compose.ui.test.SemanticsNodeInteraction
import androidx.compose.ui.test.assertCountEquals
import androidx.compose.ui.test.assertHeightIsAtLeast
import androidx.compose.ui.test.assertIsDisplayed
import androidx.compose.ui.test.assertIsEnabled
import androidx.compose.ui.test.assertIsNotEnabled
import androidx.compose.ui.test.assertIsNotSelected
import androidx.compose.ui.test.assertIsSelected
import androidx.compose.ui.test.hasAnyAncestor
import androidx.compose.ui.test.hasClickAction
import androidx.compose.ui.test.hasContentDescription
import androidx.compose.ui.test.hasScrollToNodeAction
import androidx.compose.ui.test.hasTestTag
import androidx.compose.ui.test.hasText
import androidx.compose.ui.test.junit4.StateRestorationTester
import androidx.compose.ui.test.junit4.v2.createAndroidComposeRule
import androidx.compose.ui.test.onAllNodesWithContentDescription
import androidx.compose.ui.test.onAllNodesWithTag
import androidx.compose.ui.test.onAllNodesWithText
import androidx.compose.ui.test.onNodeWithContentDescription
import androidx.compose.ui.test.onNodeWithTag
import androidx.compose.ui.test.onNodeWithText
import androidx.compose.ui.test.performClick
import androidx.compose.ui.test.performScrollTo
import androidx.compose.ui.test.performScrollToNode
import androidx.compose.ui.unit.Density
import androidx.compose.ui.unit.dp
import androidx.test.ext.junit.runners.AndroidJUnit4
import org.junit.Assert.assertEquals
import org.junit.Rule
import org.junit.Test
import org.junit.runner.RunWith
import za.org.congregationassistant.data.FieldServiceArrangement
import za.org.congregationassistant.data.FieldServiceArrangementSave
import za.org.congregationassistant.data.FieldServiceDateSave
import za.org.congregationassistant.data.FieldServiceGroupTurn
import za.org.congregationassistant.data.FieldServiceGroupTurns
import za.org.congregationassistant.data.FieldServiceMeeting
import za.org.congregationassistant.data.FieldServiceMeetingGroup
import za.org.congregationassistant.data.FieldServiceMeetingStatus
import za.org.congregationassistant.data.FieldServiceMeetingType
import za.org.congregationassistant.data.FieldServiceMeetingsBundle
import za.org.congregationassistant.data.FieldServiceRepeat
import za.org.congregationassistant.data.FieldServiceTurnEvent
import za.org.congregationassistant.data.FieldServiceTurnSkip
import za.org.congregationassistant.ui.FieldServiceDateAction
import za.org.congregationassistant.ui.FieldServiceMeetingDialog
import za.org.congregationassistant.ui.FieldServiceMeetingsUiState
import za.org.congregationassistant.ui.theme.CongregationAssistantTheme
import za.org.congregationassistant.ui.theme.Dimens
import za.org.congregationassistant.ui.withDialogClosed
import za.org.congregationassistant.ui.withDialogOpened
import za.org.congregationassistant.ui.withDialogSaved

/**
 * Cart Witnessing whose groups take turns (plugin 0.1.334): the order is made in the form, the
 * page and Whose turn say who goes on each date, and a turn is skipped or held from either.
 */
@RunWith(AndroidJUnit4::class)
class FieldServiceGroupTurnsTest {
    @get:Rule
    val composeRule = createAndroidComposeRule<ComponentActivity>()

    private val groups = (1..4).map { FieldServiceMeetingGroup(it, "Group $it") }

    private val cart = FieldServiceArrangement(
        id = "arr-cart",
        rowVersion = 3,
        groupId = 1,
        groupName = "Group 1",
        weekday = 6,
        startTime = "09:00",
        locationLabel = "Main Road shops",
        conductorParticipantId = null,
        conductorName = null,
        zoomUrl = null,
        locationNotes = null,
        type = FieldServiceMeetingType.CART_WITNESSING,
    )

    /** One Saturday: [turn] is the group whose turn it is, [goes] the one that goes. */
    private fun saturday(
        date: String,
        turn: Int,
        goes: Int = turn,
        skipped: FieldServiceTurnSkip = FieldServiceTurnSkip.NONE,
        events: List<FieldServiceTurnEvent> = emptyList(),
    ) = FieldServiceMeeting(
        key = "arr-turns|$date",
        arrangementId = "arr-turns",
        overrideId = "stored-$date".takeIf { goes != turn || skipped == FieldServiceTurnSkip.CANCELLED },
        rowVersion = 1.takeIf { goes != turn || skipped == FieldServiceTurnSkip.CANCELLED },
        date = date,
        status = if (skipped == FieldServiceTurnSkip.NONE) FieldServiceMeetingStatus.SCHEDULED else FieldServiceMeetingStatus.CANCELLED,
        changed = goes != turn || skipped == FieldServiceTurnSkip.CANCELLED,
        detailsChanged = goes != turn,
        groupId = goes,
        groupName = "Group $goes",
        startTime = "09:00",
        locationLabel = "Main Road shops",
        conductorParticipantId = null,
        conductorName = null,
        zoomUrl = null,
        locationNotes = null,
        type = FieldServiceMeetingType.CART_WITNESSING,
        groupTurn = FieldServiceGroupTurn(
            turnGroupId = turn,
            turnGroupName = "Group $turn",
            chosen = goes != turn,
            skipped = skipped,
            movesOn = skipped != FieldServiceTurnSkip.NONE,
            specialWeek = skipped == FieldServiceTurnSkip.SPECIAL_WEEK,
            events = events,
        ),
    )

    private val first = saturday("2027-01-16", turn = 2)
    private val chosen = saturday("2027-01-23", turn = 3, goes = 4)
    private val plain = saturday("2027-01-30", turn = 4)
    private val assembly = saturday(
        "2027-02-06",
        turn = 1,
        skipped = FieldServiceTurnSkip.SPECIAL_WEEK,
        events = listOf(FieldServiceTurnEvent("circuit_assembly", "Circuit Assembly")),
    )
    private val byHand = saturday("2027-02-20", turn = 2, skipped = FieldServiceTurnSkip.CANCELLED)

    /** After the six weeks: only Whose turn has it. */
    private val late = saturday("2027-03-06", turn = 3, events = listOf(FieldServiceTurnEvent("circuit_visit", "Circuit Visit Week")))
    private val dates = listOf(first, chosen, plain, assembly, saturday("2027-02-13", turn = 1), byHand, saturday("2027-02-27", turn = 2), late)

    private val turns = cart.copy(
        id = "arr-turns",
        groupId = 0,
        groupName = "Groups take turns",
        groupTurns = FieldServiceGroupTurns(startDate = "2027-01-16", groups = listOf(2, 3, 4, 1).map { groups[it - 1] }, dates = dates),
    )
    private val turnsName = "Every Saturday at 09:00, Groups take turns"

    private val bundle = FieldServiceMeetingsBundle(
        today = "2027-01-11",
        from = "2027-01-11",
        to = "2027-02-21",
        canManageAllGroups = true,
        groups = groups,
        arrangements = listOf(turns),
        meetings = dates.filter { it.date <= "2027-02-21" },
        candidates = emptyList(),
        groupTurnsSupported = true,
    )

    /** As an overseer of Group 1 sees it: there, but not his to change. */
    private val overseerBundle = bundle.copy(canManageAllGroups = false, groups = groups.take(1))

    private var state by mutableStateOf(FieldServiceMeetingsUiState())
    private val arrangementSaves = mutableListOf<FieldServiceArrangementSave>()
    private val dateSaves = mutableListOf<FieldServiceDateSave>()
    private val confirmed = mutableListOf<Pair<FieldServiceMeetingDialog.ConfirmDate, Boolean>>()
    private val opened = mutableListOf<FieldServiceMeetingDialog>()
    private var refreshed = 0

    @Composable
    private fun Dialogs(shown: FieldServiceMeetingsUiState) = FieldServiceMeetingDialogs(
        state = shown,
        onDismiss = { state = state.withDialogClosed() },
        onSaveArrangement = { _, save -> arrangementSaves += save },
        onRetireArrangement = {},
        onSaveDate = { _, save -> dateSaves += save },
        onConfirmDate = { dialog, movesOn -> confirmed += dialog to movesOn },
        onOpen = { state = state.withDialogOpened(it) },
        onRefresh = { refreshed++ },
    )

    /**
     * The page, and in its place the dialog it opens (the app shows the dialog over the page),
     * opened and closed as the view model does. [largeText] reaches the page only: a dialog's
     * window takes the text size of the phone.
     */
    private fun show(start: FieldServiceMeetingsUiState, largeText: Boolean = false) {
        state = start
        setContent(largeText) {
            if (state.dialog == null) {
                FieldServiceMeetingsScreen(state = state, onRefresh = {}, onOpen = { state = state.withDialogOpened(it) })
            } else {
                Dialogs(state)
            }
        }
    }

    /** What the Whose turn dialog shows, at large text in a low and narrow window. */
    private fun showWhoseTurnInALowWindow(shown: FieldServiceMeetingsUiState) = setContent(largeText = true) {
        Box(Modifier.size(width = 360.dp, height = 320.dp)) {
            WhoseTurnCard(
                arrangement = turns,
                state = shown,
                canChange = true,
                listState = rememberLazyListState(),
                onOpen = { opened += it },
                onRefresh = { refreshed++ },
                onDismiss = {},
            )
        }
    }

    private fun setContent(largeText: Boolean, content: @Composable () -> Unit) = composeRule.setContent {
        val density = LocalDensity.current
        CompositionLocalProvider(LocalDensity provides Density(density.density, if (largeText) 2f else density.fontScale)) {
            CongregationAssistantTheme(darkTheme = false) { content() }
        }
    }

    private fun open(dialog: FieldServiceMeetingDialog) = FieldServiceMeetingsUiState(bundle = bundle, dialog = dialog)

    private fun named(label: String, meeting: FieldServiceMeeting) = "$label: ${friendlyDate(meeting.date)} at 09:00, ${meeting.groupName}"

    /** On the page: scroll to [matcher], in whichever card it is. */
    private fun onPage(matcher: SemanticsMatcher): SemanticsNodeInteraction {
        composeRule.onNode(hasScrollToNodeAction()).performScrollToNode(matcher)
        return composeRule.onNode(matcher).performScrollTo()
    }

    /** In Whose turn: scroll to [matcher] in its list. */
    private fun inTurns(matcher: SemanticsMatcher): SemanticsNodeInteraction {
        composeRule.onNodeWithTag(WHOSE_TURN_LIST_TAG).performScrollToNode(matcher)
        return composeRule.onNode(matcher and hasAnyAncestor(hasTestTag(WHOSE_TURN_LIST_TAG))).performScrollTo()
    }

    /** The buttons on the card of [meeting] in Whose turn, by what they say. */
    private fun assertTurnButtons(meeting: FieldServiceMeeting, vararg labels: String) {
        val card = hasTestTag(whoseTurnDateTag(meeting))
        composeRule.onNodeWithTag(WHOSE_TURN_LIST_TAG).performScrollToNode(card)
        composeRule.onAllNodes(hasClickAction() and hasAnyAncestor(card)).assertCountEquals(labels.size)
        labels.forEach { composeRule.onNodeWithContentDescription(named(it, meeting)).assertExists() }
    }

    // ---- the form --------------------------------------------------------------------------

    @Test
    fun form_makesTheOrderWithButtonsAndSendsItWithTheFirstTurnShown() {
        show(FieldServiceMeetingsUiState(bundle = bundle.copy(arrangements = listOf(cart)), dialog = FieldServiceMeetingDialog.EditArrangement(cart.id)))
        composeRule.onNodeWithText(CART_WITNESSING_LINE).performScrollTo().assertExists()
        composeRule.onNodeWithText(WHO_GOES_CHOICES[1]).performScrollTo().performClick()
        // Every group, in the congregation's order, and no "Only the group is chosen".
        (1..4).forEach { composeRule.onNodeWithText("$it. Group $it").performScrollTo().assertExists() }
        composeRule.onAllNodesWithText(CART_WITNESSING_LINE).assertCountEquals(0)
        composeRule.onNodeWithText(groupTurnsExplanation(FieldServiceRepeat.WEEKLY)).performScrollTo().assertExists()
        composeRule.onNodeWithContentDescription("Move Group 1 up").performScrollTo().assertIsNotEnabled()
        composeRule.onNodeWithContentDescription("Move Group 4 down").performScrollTo().assertIsNotEnabled()
        // Everyone is in the list: nobody left to add.
        composeRule.onAllNodesWithText(GROUP_TURNS_ADD_LABEL).assertCountEquals(0)

        composeRule.onNodeWithContentDescription("Move Group 1 down").performScrollTo().performClick()
        composeRule.onNodeWithText("1. Group 2").performScrollTo().assertExists()
        composeRule.onNodeWithContentDescription("Remove Group 3").performScrollTo().performClick()
        composeRule.onNodeWithText("3. Group 4").performScrollTo().assertExists()
        composeRule.onNodeWithText(GROUP_TURNS_ADD_LABEL).performScrollTo().assertExists()
        composeRule.onNodeWithContentDescription("Add Group 3").performScrollTo().performClick()
        composeRule.onNodeWithText("4. Group 3").performScrollTo().assertExists()

        // The first turn is the next Saturday, as the form shows it.
        composeRule.onNodeWithText(GROUP_TURNS_START_LABEL).performScrollTo().assertExists()
        composeRule.onNodeWithText(friendlyDate("2027-01-16")).performScrollTo().assertExists()
        composeRule.onNodeWithText(groupTurnsStartHelp(FieldServiceRepeat.WEEKLY)).performScrollTo().assertExists()
        composeRule.onNodeWithText("Save").performClick()
        composeRule.runOnIdle {
            assertEquals(
                listOf(
                    FieldServiceArrangementSave(
                        id = cart.id,
                        rowVersion = 3,
                        groupId = 0,
                        groupTurns = listOf(2, 1, 4, 3),
                        groupTurnsStartDate = "2027-01-16",
                    ),
                ),
                arrangementSaves,
            )
        }
    }

    @Test
    fun form_asksForTwoGroupsAndForOneGroupOnceTheTurnsEnd() {
        show(open(FieldServiceMeetingDialog.EditArrangement(turns.id)))
        listOf(2, 3, 4).forEach { composeRule.onNodeWithContentDescription("Remove Group $it").performScrollTo().performClick() }
        composeRule.onNodeWithText("1. Group 1").performScrollTo().assertExists()
        composeRule.onNodeWithText("Save").performClick()
        // Under the list, and as why the save was not sent.
        composeRule.onAllNodesWithText(GROUP_TURNS_LIST_PROBLEM, substring = true).assertCountEquals(2)
        // No group is chosen for the person when the turns end.
        composeRule.onNodeWithText(WHO_GOES_CHOICES[0]).performScrollTo().performClick()
        groups.forEach { composeRule.onNodeWithText(it.name).performScrollTo().assertIsNotSelected() }
        composeRule.onNodeWithText("Group 3").performScrollTo().performClick()
        composeRule.onNodeWithText("Save").performClick()
        composeRule.runOnIdle {
            assertEquals(
                listOf(FieldServiceArrangementSave(id = turns.id, rowVersion = 3, groupId = 3, groupTurns = emptyList())),
                arrangementSaves,
            )
        }
    }

    @Test
    fun form_offersTurnsOnlyForCartWitnessingAndWithEveryGroup() {
        show(FieldServiceMeetingsUiState(bundle = bundle, dialog = FieldServiceMeetingDialog.AddArrangement))
        composeRule.onAllNodesWithText(WHO_GOES_HEADING).assertCountEquals(0)
        composeRule.onNodeWithText("Cart Witnessing").performScrollTo().performClick()
        composeRule.onNodeWithText(WHO_GOES_HEADING).performScrollTo().assertExists()
        // The first turn waits for the day.
        composeRule.onNodeWithText(WHO_GOES_CHOICES[1]).performScrollTo().performClick()
        composeRule.onAllNodesWithText(GROUP_TURNS_START_LABEL).assertCountEquals(0)
        composeRule.onNodeWithText("Sunday").performScrollTo().performClick()
        composeRule.onNodeWithText(friendlyDate("2027-01-17")).performScrollTo().assertExists()
        // An older plugin does not know the turns: the form is as it was.
        composeRule.runOnIdle {
            state = FieldServiceMeetingsUiState(
                bundle = bundle.copy(arrangements = listOf(cart), meetings = emptyList(), groupTurnsSupported = false),
                dialog = FieldServiceMeetingDialog.EditArrangement(cart.id),
            )
        }
        composeRule.onNodeWithText("Group 1").performScrollTo().assertIsSelected()
        composeRule.onAllNodesWithText(WHO_GOES_HEADING).assertCountEquals(0)
        composeRule.onNodeWithText(CART_WITNESSING_LINE).performScrollTo().assertExists()
    }

    @Test
    fun form_firstTurnIsNextWeekOnceTheTimeInTheFormIsPast() {
        // A Thursday meeting moved to Saturday, on a Saturday afternoon: at 09:00 today is over.
        val thursday = cart.copy(weekday = 4)
        show(
            FieldServiceMeetingsUiState(
                bundle = bundle.copy(today = "2027-01-16", now = "14:00", arrangements = listOf(thursday), meetings = emptyList()),
                dialog = FieldServiceMeetingDialog.EditArrangement(thursday.id),
            ),
        )
        composeRule.onNodeWithText(WHO_GOES_CHOICES[1]).performScrollTo().performClick()
        composeRule.onNodeWithText(friendlyDate("2027-01-21")).performScrollTo().assertExists()
        composeRule.onNodeWithText("Saturday").performScrollTo().performClick()
        composeRule.onNodeWithText(friendlyDate("2027-01-23")).performScrollTo().assertExists()
        composeRule.onNodeWithText("Save").performClick()
        composeRule.runOnIdle {
            assertEquals(
                listOf(
                    FieldServiceArrangementSave(
                        id = thursday.id,
                        rowVersion = 3,
                        groupId = 0,
                        weekday = 6,
                        groupTurns = listOf(1, 2, 3, 4),
                        groupTurnsStartDate = "2027-01-23",
                    ),
                ),
                arrangementSaves,
            )
        }
    }

    @Test
    fun form_largeTextKeepsTheButtonsOfTheOrder() {
        var order by mutableStateOf(listOf(2, 3))
        setContent(largeText = true) {
            // Loosened first: the activity stretches what it holds to the whole screen.
            Column(Modifier.wrapContentWidth(Alignment.Start).width(320.dp).verticalScroll(rememberScrollState())) {
                GroupTurnsEditor(turns = order, groups = groups, stored = emptyList(), repeat = FieldServiceRepeat.MONTHLY, enabled = true) { order = it }
            }
        }
        composeRule.onNodeWithText(groupTurnsExplanation(FieldServiceRepeat.MONTHLY)).performScrollTo().assertIsDisplayed()
        listOf("Move Group 3 up", "Move Group 3 down", "Remove Group 3", "Add Group 4").forEach { button ->
            composeRule.onNodeWithContentDescription(button).performScrollTo().assertIsDisplayed().assertHeightIsAtLeast(Dimens.minTouchTarget)
        }
        composeRule.onNodeWithContentDescription("Add Group 4").performClick()
        composeRule.onNodeWithContentDescription("Move Group 4 up").performScrollTo().performClick()
        composeRule.onNodeWithTag("${GROUP_TURN_ROW_TAG_PREFIX}1").performScrollTo().assertExists()
        composeRule.onNodeWithText("2. Group 4").performScrollTo().assertIsDisplayed()
        composeRule.runOnIdle { assertEquals(listOf(2, 4, 3), order) }
    }

    @Test
    fun changeThisDate_startsWithWhoeversTurnItIs() {
        show(open(FieldServiceMeetingDialog.ChangeDate(chosen.key)))
        composeRule.onNodeWithText("${friendlyDate(chosen.date)}. $GROUP_TURN_CHANGE_EXPLANATION").assertExists()
        composeRule.onNodeWithText(GROUP_FOR_DATE_HEADING).performScrollTo().assertExists()
        composeRule.onNodeWithText("Group 4").performScrollTo().assertIsSelected()
        composeRule.onNodeWithText(whoeversTurnLabel("Group 3")).performScrollTo().assertIsNotSelected().performClick()
        composeRule.onNodeWithText("Save").performClick()
        composeRule.runOnIdle {
            assertEquals(listOf(FieldServiceDateSave(overrideId = chosen.overrideId, rowVersion = 1, groupId = 0)), dateSaves)
        }
        // On a date nobody chose a group for, whoever's turn it is stands chosen.
        composeRule.runOnIdle { state = open(FieldServiceMeetingDialog.ChangeDate(late.key)) }
        composeRule.onNodeWithText(whoeversTurnLabel("Group 3")).performScrollTo().assertIsSelected()
        composeRule.onNodeWithText("Group 3").performScrollTo().assertIsNotSelected()
    }

    // ---- the page --------------------------------------------------------------------------

    @Test
    fun page_largeTextSaysWhoGoesOnTheMeetingAndOnEachDate() {
        show(FieldServiceMeetingsUiState(bundle = bundle), largeText = true)
        onPage(hasText("Groups take turns: Group 2, Group 3, Group 4, Group 1"))
        onPage(hasText("Next: Group 2 on ${friendlyDate(first.date)}"))
        onPage(hasContentDescription("Edit: $turnsName"))
        // A chosen group, with whose turn it was; the week's assembly; one skipped by hand.
        onPage(hasText(chosenGroupNote("Group 3", "Group 4")))
        onPage(hasContentDescription(named("Back to weekly", chosen)))
        onPage(hasText("09:00 · Skipped: Circuit Assembly. Group 1 goes next time."))
        onPage(hasContentDescription(named(HOLD_ANYWAY_LABEL, assembly)))
        composeRule.onAllNodesWithContentDescription(named("Change this date", assembly)).assertCountEquals(0)
        onPage(hasText("09:00 · Skipped. Group 2 goes next time."))
        onPage(hasContentDescription(named(UNDO_SKIP_LABEL, byHand))).performClick()
        composeRule.runOnIdle { assertEquals(FieldServiceMeetingDialog.ConfirmDate(byHand.key, FieldServiceDateAction.UNDO_SKIP), state.dialog) }
        composeRule.onNodeWithText(undoSkipQuestion(friendlyDate(byHand.date))).assertIsDisplayed()
        composeRule.onNodeWithText("Cancel").performClick()
        // Opened from the page, it closes to the page.
        composeRule.runOnIdle { assertEquals(null, state.dialog) }
        onPage(hasContentDescription("$WHOSE_TURN_LABEL: $turnsName")).assertHeightIsAtLeast(Dimens.minTouchTarget).performClick()
        composeRule.onNodeWithTag(WHOSE_TURN_DIALOG_TAG).assertIsDisplayed()
    }

    @Test
    fun groupOverseer_readsTheTurnsAndChangesNothing() {
        show(FieldServiceMeetingsUiState(bundle = overseerBundle))
        onPage(hasContentDescription("$WHOSE_TURN_LABEL: $turnsName"))
        composeRule.onAllNodesWithContentDescription("Edit: $turnsName").assertCountEquals(0)
        composeRule.onAllNodesWithContentDescription("Retire: $turnsName").assertCountEquals(0)
        onPage(hasText("09:00 · Group 2"))
        composeRule.onAllNodesWithContentDescription(named("Skip this week", first)).assertCountEquals(0)
        composeRule.onAllNodesWithText(WHOLE_CONGREGATION_READ_ONLY_MESSAGE).assertCountEquals(0)

        onPage(hasContentDescription("$WHOSE_TURN_LABEL: $turnsName")).performClick()
        inTurns(hasText(GROUP_TURNS_READ_ONLY_MESSAGE)).assertIsDisplayed()
        composeRule.onAllNodesWithText(whoseTurnHelp(FieldServiceRepeat.WEEKLY)).assertCountEquals(0)
        dates.forEach { assertTurnButtons(it) }
        composeRule.onNodeWithTag(WHOSE_TURN_CLOSE_TAG).performClick()
        composeRule.onAllNodesWithTag(WHOSE_TURN_DIALOG_TAG).assertCountEquals(0)
    }

    // ---- Whose turn ------------------------------------------------------------------------

    @Test
    fun whoseTurn_largeTextInALowWindowOffersEachDateItsButtons() {
        showWhoseTurnInALowWindow(open(FieldServiceMeetingDialog.WhoseTurn(turns.id)))
        inTurns(hasText(whoseTurnHelp(FieldServiceRepeat.WEEKLY))).assertIsDisplayed()
        assertTurnButtons(first, "Change this date", "Skip this week")
        assertTurnButtons(chosen, "Change this date", "Skip this week", "Back to weekly")
        inTurns(hasText(CHANGED_FOR_DATE_BADGE)).assertExists()
        inTurns(hasText(chosenGroupNote("Group 3", "Group 4"))).assertExists()
        assertTurnButtons(assembly, HOLD_ANYWAY_LABEL)
        inTurns(hasText("Skipped: Circuit Assembly. Group 1 goes next time.")).assertExists()
        assertTurnButtons(byHand, UNDO_SKIP_LABEL)
        inTurns(hasText("Skipped. Group 2 goes next time.")).assertExists()
        assertTurnButtons(late, "Change this date", "Skip this week")
        inTurns(hasText("This week: Circuit Visit Week")).assertExists()
        inTurns(hasContentDescription(named("Skip this week", late))).assertHeightIsAtLeast(Dimens.minTouchTarget).performClick()
        composeRule.runOnIdle {
            assertEquals(listOf<FieldServiceMeetingDialog>(FieldServiceMeetingDialog.ConfirmDate(late.key, FieldServiceDateAction.SKIP)), opened)
        }
        composeRule.onNodeWithTag(WHOSE_TURN_CLOSE_TAG).assertIsDisplayed()
    }

    @Test
    fun whoseTurn_isOpenAgainAtTheSameDateAfterAQuestion() {
        show(open(FieldServiceMeetingDialog.WhoseTurn(turns.id)))
        // Cancelled: the list is where it was, at the date after the six weeks.
        inTurns(hasContentDescription(named("Skip this week", late))).performClick()
        composeRule.onNodeWithText(skipTurnTitle(friendlyDate(late.date))).assertIsDisplayed()
        composeRule.onAllNodesWithTag(WHOSE_TURN_DIALOG_TAG).assertCountEquals(0)
        composeRule.onNodeWithText("Cancel").performClick()
        composeRule.onNodeWithTag(whoseTurnDateTag(late)).assertIsDisplayed()

        // Skipped: the first choice is chosen, and the second is sent when it is.
        inTurns(hasContentDescription(named("Skip this week", late))).performClick()
        composeRule.onNodeWithText(skipTurnMovesOnChoice("Group 3", FieldServiceRepeat.WEEKLY)).performScrollTo().assertIsSelected()
        composeRule.onNodeWithText(skipTurnMissesChoice("Group 3")).performScrollTo().assertIsNotSelected().performClick()
        composeRule.onNodeWithText("Skip this week").performClick()
        composeRule.runOnIdle {
            assertEquals(listOf(FieldServiceMeetingDialog.ConfirmDate(late.key, FieldServiceDateAction.SKIP) to false), confirmed)
            state = state.withDialogSaved(turnSkippedNotice(friendlyDate(late.date))).copy(loading = true)
        }
        // What was done is said in Whose turn, whose buttons wait for the new turns.
        composeRule.onNodeWithTag(WHOSE_TURN_RESULT_TAG).assertIsDisplayed()
        composeRule.onNodeWithText(turnSkippedNotice(friendlyDate(late.date))).assertIsDisplayed()
        inTurns(hasContentDescription(named("Skip this week", late))).assertIsNotEnabled()
        composeRule.onNodeWithTag(WHOSE_TURN_CLOSE_TAG).assertIsEnabled()
        composeRule.runOnIdle { state = state.copy(loading = false) }
        inTurns(hasContentDescription(named("Skip this week", late))).assertIsEnabled()
    }

    @Test
    fun whoseTurn_saysThatTheTurnsCouldNotBeLoadedAgain() {
        showWhoseTurnInALowWindow(open(FieldServiceMeetingDialog.WhoseTurn(turns.id)).copy(turnNotice = "It is skipped.", loadError = "No connection."))
        composeRule.onNodeWithText("It is skipped.").performScrollTo().assertExists()
        composeRule.onNode(hasText("No connection.") and hasAnyAncestor(hasTestTag(WHOSE_TURN_RESULT_TAG))).performScrollTo().assertExists()
        composeRule.onNode(hasText("Try again") and hasAnyAncestor(hasTestTag(WHOSE_TURN_RESULT_TAG))).performScrollTo().performClick()
        composeRule.runOnIdle { assertEquals(1, refreshed) }
        // The result scrolls by itself, so the dates and Close still have their room.
        composeRule.onNodeWithTag(WHOSE_TURN_CLOSE_TAG).assertIsDisplayed()
        assertTurnButtons(first, "Change this date", "Skip this week")
    }

    // ---- the skip question -----------------------------------------------------------------

    @Test
    fun skipQuestion_saysWhenAnotherGroupWasChosenForTheNextDate() {
        show(open(FieldServiceMeetingDialog.ConfirmDate(first.key, FieldServiceDateAction.SKIP)))
        composeRule.onNodeWithText(SKIP_TURN_HEADING).performScrollTo().assertExists()
        // Said with the first choice, which is the one it is about.
        composeRule.onNode(
            hasText(skipTurnMovesOnChoice("Group 2", FieldServiceRepeat.WEEKLY)) and
                hasText(skipTurnChosenNextNote("Group 4", friendlyDate(chosen.date), "Group 2")),
        ).performScrollTo().assertIsSelected()
        composeRule.onNodeWithText(skipTurnSeenLine("Group 2")).performScrollTo().assertExists()
        composeRule.onNodeWithText("Skip this week").assertIsDisplayed().performClick()
        composeRule.runOnIdle { assertEquals(listOf(true), confirmed.map { it.second }) }
        // Refused: why is said in the question, which can be tried again.
        composeRule.runOnIdle { state = state.copy(dialogError = "Someone else changed that date.") }
        composeRule.onNodeWithTag(DIALOG_PROBLEM_TAG).assertIsDisplayed()
        composeRule.onNode(hasText("Someone else changed that date.") and hasTestTag(DIALOG_PROBLEM_TAG)).assertExists()
        composeRule.onNodeWithText("Skip this week").assertIsEnabled()
    }

    /**
     * On a phone on its side, or with large text, the title of a question alone can fill the
     * dialog: it scrolls with the rest, so why it was refused and every answer can be reached.
     */
    @Test
    fun question_inALowWindowScrollsAsAWhole() {
        setContent(largeText = true) {
            Box(Modifier.size(width = 280.dp, height = 140.dp)) {
                ScrollingDialogBody(problem = "Someone else changed that date.", title = skipTurnTitle(friendlyDate(first.date))) {
                    Text("First answer")
                    Text("Last answer")
                }
            }
        }
        listOf("Someone else changed that date.", "First answer", "Last answer").forEach {
            composeRule.onNodeWithText(it, substring = true).performScrollTo().assertIsDisplayed()
        }
        composeRule.onNode(hasText("Last answer")).assertHeightIsAtLeast(24.dp)
    }

    /**
     * The choice is kept when Android recreates the screen. After it closed the app in the
     * background, the question about another date starts with the first choice again.
     */
    @Test
    fun skipQuestion_keepsItsChoiceButNeverForAnotherDate() {
        val question = { meeting: FieldServiceMeeting -> open(FieldServiceMeetingDialog.ConfirmDate(meeting.key, FieldServiceDateAction.SKIP)) }
        // The first restore is the phone turning: the question is still open. After the second the
        // app starts as a new process does: nothing is open until it is opened.
        var restores = 0
        val openedLater = mutableStateOf(FieldServiceMeetingsUiState(bundle = bundle))
        val restoration = StateRestorationTester(composeRule)
        restoration.setContent {
            val restored = remember { restores++ }
            CongregationAssistantTheme(darkTheme = false) {
                Dialogs(if (restored < 2) question(plain) else openedLater.value)
            }
        }
        composeRule.onNodeWithText(skipTurnMissesChoice("Group 4")).performScrollTo().performClick()
        restoration.emulateSavedInstanceStateRestore()
        composeRule.onNodeWithText(skipTurnMissesChoice("Group 4")).performScrollTo().assertIsSelected()

        restoration.emulateSavedInstanceStateRestore()
        composeRule.onAllNodesWithTag(FIELD_SERVICE_MEETING_CONFIRM_DIALOG_TAG).assertCountEquals(0)
        composeRule.runOnIdle { openedLater.value = question(late) }
        composeRule.onNodeWithText(skipTurnMovesOnChoice("Group 3", FieldServiceRepeat.WEEKLY)).performScrollTo().assertIsSelected()
        composeRule.onNodeWithText(skipTurnMissesChoice("Group 3")).performScrollTo().assertIsNotSelected()
    }
}

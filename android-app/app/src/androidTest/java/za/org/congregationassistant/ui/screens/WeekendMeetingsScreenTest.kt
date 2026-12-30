package za.org.congregationassistant.ui.screens

import androidx.activity.ComponentActivity
import androidx.compose.runtime.Composable
import androidx.compose.runtime.CompositionLocalProvider
import androidx.compose.ui.platform.LocalDensity
import androidx.compose.ui.test.assertCountEquals
import androidx.compose.ui.test.assertIsDisplayed
import androidx.compose.ui.test.assertIsEnabled
import androidx.compose.ui.test.assertIsNotEnabled
import androidx.compose.ui.test.hasAnyDescendant
import androidx.compose.ui.test.hasClickAction
import androidx.compose.ui.test.hasContentDescription
import androidx.compose.ui.test.hasScrollToNodeAction
import androidx.compose.ui.test.hasText
import androidx.compose.ui.test.junit4.v2.createAndroidComposeRule
import androidx.compose.ui.test.onAllNodesWithText
import androidx.compose.ui.test.onNodeWithText
import androidx.compose.ui.test.performClick
import androidx.compose.ui.test.performScrollToNode
import androidx.compose.ui.unit.Density
import androidx.test.ext.junit.runners.AndroidJUnit4
import java.time.LocalDate
import org.junit.Assert.assertEquals
import org.junit.Rule
import org.junit.Test
import org.junit.runner.RunWith
import za.org.congregationassistant.data.Candidate
import za.org.congregationassistant.data.CircuitVisitWeekend
import za.org.congregationassistant.data.PublicTalk
import za.org.congregationassistant.data.Schedule
import za.org.congregationassistant.data.WatchtowerConductor
import za.org.congregationassistant.data.WeekendMeeting
import za.org.congregationassistant.ui.SwapUiState
import za.org.congregationassistant.ui.conductorSwapTarget
import za.org.congregationassistant.ui.theme.CongregationAssistantTheme

/** The circuit overseer's weekend and the Watchtower conductor on the Schedule and in his chooser. */
@RunWith(AndroidJUnit4::class)
class WeekendMeetingsScreenTest {
    @get:Rule
    val composeRule = createAndroidComposeRule<ComponentActivity>()

    private val visit = CircuitVisitWeekend("event-1", "Morgan Example", null, "Keep On", 54)
    private val needed = WatchtowerConductor(null, null, needed = true, reason = "Ben Example is away that day.", version = "v2")

    private fun displacedTalk() = PublicTalk(
        id = "t-1",
        date = SUNDAY,
        talkNumber = 12,
        title = "Why Pray?",
        speakerName = "Peter Lang",
        isLocal = false,
        speakerParticipantId = null,
        chairmanParticipantId = null,
        chairmanName = null,
        watchtowerReaderParticipantId = null,
        watchtowerReaderName = null,
        songNumber = null,
        status = "planned",
        rowVersion = 1,
        displacedByVisit = true,
    )

    private fun show(fontScale: Float, dark: Boolean, content: @Composable () -> Unit) {
        composeRule.setContent {
            val density = LocalDensity.current
            CompositionLocalProvider(LocalDensity provides Density(density.density, fontScale)) {
                CongregationAssistantTheme(darkTheme = dark, content = content)
            }
        }
    }

    private fun showSchedule(weekend: WeekendMeeting, talks: List<PublicTalk>, fontScale: Float = 1f, onChooseVisitPeople: ((WeekendMeeting) -> Unit)? = null) {
        show(fontScale, dark = true) {
            ScheduleScreen(
                schedule = Schedule(
                    from = "2030-01-14",
                    to = "2030-02-03",
                    weeks = emptyList(),
                    serviceAssignments = emptyList(),
                    publicTalks = talks,
                    weekends = listOf(weekend),
                    siteToday = "2030-01-14",
                    canManagePublicTalks = onChooseVisitPeople != null,
                    contractVersion = 2,
                ),
                loading = false,
                scopes = listOf("schedule:read", "public-talks:swap"),
                editMode = onChooseVisitPeople != null,
                onChooseVisitPeople = onChooseVisitPeople ?: {},
                selectedWeekStart = LocalDate.of(2030, 1, 14),
                currentWeekStart = LocalDate.of(2030, 1, 14),
                showAllWeeks = false,
                onRefresh = {},
                onChangeAssignment = { _, _ -> },
                onChangeServiceAssignment = {},
                onChangePublicTalkAssignment = { _, _ -> },
            )
        }
    }

    private fun scrollTo(text: String) {
        composeRule.onNode(hasScrollToNodeAction()).performScrollToNode(hasText(text, substring = true))
        composeRule.onAllNodesWithText(text, substring = true)[0].assertExists()
    }

    @Test
    fun largeText_theVisitsWeekendShowsItsProgrammeAndTheTalkThatHasToBeMoved() {
        showSchedule(WeekendMeeting(SUNDAY, visit, WatchtowerConductor("p-ben", "Ben Example")), listOf(displacedTalk()), fontScale = 2f)
        listOf(
            CIRCUIT_VISIT_WEEK_TEXT, TITLE_TO_BE_ANNOUNCED, "Morgan Example", "30 minutes", "Ben Example",
            "Keep On — Morgan Example", "Song 54", MOVE_TALK_TEXT, moveTalkHint(displacedTalk(), ownTalk = false), "Peter Lang",
        ).forEach(::scrollTo)
    }

    @Test
    fun largeText_withoutATalkTheVisitsChairmanIsChosenFromHisRow() {
        val chosen = mutableListOf<String>()
        showSchedule(WeekendMeeting(SUNDAY, visit, null), emptyList(), fontScale = 2f) { chosen += it.date }
        scrollTo("Chairman")
        composeRule.onNode(hasAnyDescendantOrSelfText("Chairman") and hasClickAction()).performClick()
        composeRule.runOnIdle { assertEquals(listOf(SUNDAY), chosen) }
    }

    @Test
    fun withoutAConductorOrAVisit_nothingIsSaidAboutThem() {
        showSchedule(WeekendMeeting(SUNDAY, null, null), listOf(displacedTalk().copy(displacedByVisit = false)))
        composeRule.onNodeWithText("Peter Lang", substring = true).assertExists()
        listOf(WATCHTOWER_CONDUCTOR_LABEL, CONDUCTOR_NEEDED_TEXT, CIRCUIT_VISIT_WEEK_TEXT, MOVE_TALK_TEXT).forEach {
            composeRule.onAllNodesWithText(it, substring = true).assertCountEquals(0)
        }
    }

    @Test
    fun chooser_saysWhyOneIsNeededAndRefusesThatDaysChairman() {
        val saved = mutableListOf<String?>()
        val candidates = listOf(
            Candidate("p-carl", "Carl Example", workedPreviousWeek = false, groupId = null, blockedReason = "Weekend chairman that day"),
            Candidate("p-dan", "Dan Example", workedPreviousWeek = false, groupId = null),
        )
        show(fontScale = 1f, dark = false) {
            SwapCandidateDialog(
                state = SwapUiState(
                    target = conductorSwapTarget(WeekendMeeting(SUNDAY, null, needed)),
                    candidates = candidates,
                    loading = false,
                ),
                onDismiss = {},
                onRetryCandidates = {},
                onSave = { saved += it },
            )
        }
        composeRule.onNodeWithText("Conductor needed. Ben Example is away that day.").assertIsDisplayed()
        val list = composeRule.onNode(hasScrollToNodeAction())
        val carl = hasContentDescription("Carl Example, weekend chairman that day")
        list.performScrollToNode(carl)
        composeRule.onNode(carl).assertIsNotEnabled()
        val dan = hasContentDescription("Dan Example")
        list.performScrollToNode(dan)
        composeRule.onNode(dan).assertIsEnabled().performClick()
        composeRule.onNodeWithText("Review change").performClick()
        composeRule.runOnIdle { assertEquals(emptyList<String?>(), saved) }
    }

    private fun hasAnyDescendantOrSelfText(text: String) = hasText(text, substring = true) or hasAnyDescendant(hasText(text, substring = true))

    private companion object {
        const val SUNDAY = "2030-01-20"
    }
}

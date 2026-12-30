package za.org.congregationassistant.ui.screens

import androidx.activity.ComponentActivity
import androidx.compose.foundation.layout.Box
import androidx.compose.foundation.layout.fillMaxWidth
import androidx.compose.foundation.layout.width
import androidx.compose.foundation.layout.wrapContentWidth
import androidx.compose.foundation.lazy.LazyColumn
import androidx.compose.runtime.Composable
import androidx.compose.runtime.CompositionLocalProvider
import androidx.compose.runtime.getValue
import androidx.compose.runtime.mutableStateOf
import androidx.compose.runtime.setValue
import androidx.compose.ui.Alignment
import androidx.compose.ui.Modifier
import androidx.compose.ui.platform.LocalDensity
import androidx.compose.ui.test.assert
import androidx.compose.ui.test.assertContentDescriptionEquals
import androidx.compose.ui.test.assertCountEquals
import androidx.compose.ui.test.assertIsDisplayed
import androidx.compose.ui.test.assertIsEnabled
import androidx.compose.ui.test.assertIsNotEnabled
import androidx.compose.ui.test.assertTextContains
import androidx.compose.ui.test.getUnclippedBoundsInRoot
import androidx.compose.ui.test.hasAnyAncestor
import androidx.compose.ui.test.hasAnyDescendant
import androidx.compose.ui.test.hasContentDescription
import androidx.compose.ui.test.hasScrollToNodeAction
import androidx.compose.ui.test.hasTestTag
import androidx.compose.ui.test.hasText
import androidx.compose.ui.test.junit4.v2.createAndroidComposeRule
import androidx.compose.ui.test.onAllNodesWithText
import androidx.compose.ui.test.onLast
import androidx.compose.ui.test.onNodeWithTag
import androidx.compose.ui.test.onNodeWithText
import androidx.compose.ui.test.performClick
import androidx.compose.ui.test.performScrollTo
import androidx.compose.ui.test.performScrollToNode
import androidx.compose.ui.unit.Density
import androidx.compose.ui.unit.dp
import androidx.test.ext.junit.runners.AndroidJUnit4
import java.time.LocalDate
import java.time.YearMonth
import org.junit.Assert.assertEquals
import org.junit.Assert.assertTrue
import org.junit.Rule
import org.junit.Test
import org.junit.runner.RunWith
import za.org.congregationassistant.data.DraftKind
import za.org.congregationassistant.data.DraftProblem
import za.org.congregationassistant.data.MeetingWeek
import za.org.congregationassistant.data.OfflineFollowUpPick
import za.org.congregationassistant.data.Schedule
import za.org.congregationassistant.data.ScheduleDraft
import za.org.congregationassistant.data.ScheduleDraftDetail
import za.org.congregationassistant.data.ScheduleDraftPick
import za.org.congregationassistant.data.ServiceAssignment
import za.org.congregationassistant.data.SupportAssignment
import za.org.congregationassistant.ui.AdminNeed
import za.org.congregationassistant.ui.AdminNeedKind
import za.org.congregationassistant.ui.AdminNeeds
import za.org.congregationassistant.ui.AdminNeedsKnown
import za.org.congregationassistant.ui.DRAFT_CHANGED_TEXT
import za.org.congregationassistant.ui.DRAFT_LABEL
import za.org.congregationassistant.ui.DRAFT_NO_APP_TEXT
import za.org.congregationassistant.ui.DRAFT_NO_WAY_BACK_TEXT
import za.org.congregationassistant.ui.NOT_PUBLISHED_TEXT
import za.org.congregationassistant.ui.OfflineFollowUpGroup
import za.org.congregationassistant.ui.PublishedDraftHandoff
import za.org.congregationassistant.ui.ScheduleDraftUiState
import za.org.congregationassistant.ui.draftPickLine
import za.org.congregationassistant.ui.draftProblemText
import za.org.congregationassistant.ui.publishDraftSummary
import za.org.congregationassistant.ui.publishDraftTitle
import za.org.congregationassistant.ui.theme.CongregationAssistantTheme

/** What a month that is not published shows on the Schedule, and the dialog that publishes it. */
@RunWith(AndroidJUnit4::class)
class ScheduleDraftsScreenTest {
    @get:Rule
    val composeRule = createAndroidComposeRule<ComponentActivity>()

    private val january = YearMonth.of(2030, 1)
    private val monday = LocalDate.of(2030, 1, 14)
    private val supportDraft = ScheduleDraft(
        kind = DraftKind.SUPPORT,
        month = january,
        published = false,
        waiting = 14,
        people = 14,
        firstDate = LocalDate.of(2030, 1, 17),
        daysLeft = 3,
        urgent = true,
    )
    private val picks = List(14) { index ->
        ScheduleDraftPick(
            date = LocalDate.of(2030, 1, 17).plusWeeks(index / 7L),
            held = true,
            name = "Jordan Example $index",
            label = "Welcome attendant",
            context = "",
            problem = DraftProblem.AWAY.takeIf { index == 13 },
            noApp = index == 13,
        )
    }
    private val detail = ScheduleDraftDetail(
        draft = supportDraft,
        archived = false,
        stateToken = "a".repeat(64),
        withoutApp = 1,
        picks = picks,
        offlineFollowUp = listOf(
            OfflineFollowUpPick(LocalDate.of(2030, 1, 24), "participant-13", "Jordan Example 13", "Welcome attendant", ""),
        ),
    )

    /** 320 dp wide and with the largest text: as narrow and as big as a phone shows it. */
    private fun show(dark: Boolean = false, content: @Composable () -> Unit) {
        composeRule.setContent {
            val density = LocalDensity.current
            CompositionLocalProvider(LocalDensity provides Density(density.density, 2f)) {
                CongregationAssistantTheme(darkTheme = dark) {
                    Box(modifier = Modifier.fillMaxWidth().wrapContentWidth(Alignment.Start).width(320.dp)) { content() }
                }
            }
        }
    }

    private fun showSchedule(drafts: List<ScheduleDraft>?, onPublishDraft: (DraftKind, YearMonth) -> Unit = { _, _ -> }) {
        val week = MeetingWeek(
            id = "week-1",
            weekDate = "2030-01-17",
            bibleReading = "",
            meetingDate = "2030-01-17",
            sundayDate = "2030-01-20",
            cancelled = false,
            rowVersion = "row",
            parts = emptyList(),
            supportAssignments = listOf(
                SupportAssignment("s-1", "attendant", "p-1", "Jordan Example", roleLabel = "Welcome attendant", draft = drafts != null),
            ),
        )
        val service = ServiceAssignment(
            id = "svc-1",
            kind = "weekday_group_lead",
            slotKey = "2030-W03",
            date = "2030-01-15",
            groupId = 1,
            groupLabel = "",
            participantId = null,
            participantName = null,
            version = 1,
            canEdit = false,
            needsReview = false,
        )
        show(dark = true) {
            ScheduleScreen(
                schedule = Schedule(
                    from = "2030-01-14",
                    to = "2030-02-03",
                    weeks = listOf(week),
                    serviceAssignments = listOf(service),
                    publicTalks = emptyList(),
                    contractVersion = 2,
                    siteToday = "2030-01-14",
                    unpublishedMonths = mapOf(DraftKind.SUPPORT to setOf(january), DraftKind.SERVICE to setOf(january)),
                    drafts = drafts,
                ),
                loading = false,
                scopes = listOf("schedule:read"),
                selectedWeekStart = monday,
                currentWeekStart = monday,
                showAllWeeks = false,
                onRefresh = {},
                onChangeAssignment = { _, _ -> },
                onChangeServiceAssignment = {},
                onChangePublicTalkAssignment = { _, _ -> },
                onPublishDraft = onPublishDraft,
                publishableDrafts = setOf(DraftKind.SUPPORT),
            )
        }
    }

    @Test
    fun publishersSchedule_saysOnceWhatIsNotPublishedAndOffersNoPublishing() {
        showSchedule(drafts = null)
        val list = composeRule.onNode(hasScrollToNodeAction())
        list.performScrollToNode(hasTestTag(notPublishedTag(DraftKind.SERVICE, january)))
        composeRule.onNode(hasTestTag(notPublishedTag(DraftKind.SERVICE, january)))
            .assertExists()
            .assert(hasText(NOT_PUBLISHED_TEXT) and hasText(notPublishedMonthText(DraftKind.SERVICE, january)))
        composeRule.onAllNodesWithText("Publish", substring = true).assertCountEquals(0)
        composeRule.onAllNodesWithText(DRAFT_LABEL).assertCountEquals(0)
    }

    @Test
    fun plannersSchedule_marksTheNamesAndItsBarOpensThatMonth() {
        val opened = mutableListOf<Pair<DraftKind, YearMonth>>()
        showSchedule(drafts = listOf(supportDraft)) { kind, month -> opened += kind to month }
        val list = composeRule.onNode(hasScrollToNodeAction())
        // Each bar's button names its own schedule to TalkBack.
        val button = hasContentDescription("Publish the support roster for January 2030")
        list.performScrollToNode(button)
        composeRule.onNode(button).assertIsEnabled().performClick()
        val bounds = composeRule.onNode(button).getUnclippedBoundsInRoot()
        assertTrue("Must fit the phone's width: $bounds", bounds.left >= 0.dp && bounds.right <= 320.dp)
        composeRule.runOnIdle { assertEquals(listOf(DraftKind.SUPPORT to january), opened) }
        list.performScrollToNode(hasText("Jordan Example", substring = true))
        composeRule.onNode(hasText(DRAFT_LABEL) and hasAnyAncestor(hasTestTag(supportTeamTag("week-1"))), useUnmergedTree = true).assertExists()
    }

    @Test
    fun hoistedDraftBars_nameTheirScheduleAndMonthAndSayWhereToPublish() {
        val talksDraft = supportDraft.copy(
            kind = DraftKind.PUBLIC_TALKS,
            waiting = 2,
            people = 2,
            firstDate = LocalDate.of(2030, 1, 20),
            daysLeft = 6,
            urgent = true,
        )
        val serviceDraft = supportDraft.copy(
            kind = DraftKind.SERVICE,
            waiting = 3,
            people = 3,
            firstDate = LocalDate.of(2030, 1, 15),
            daysLeft = 1,
            urgent = true,
        )
        showSchedule(drafts = listOf(talksDraft, supportDraft, serviceDraft))
        val list = composeRule.onNode(hasScrollToNodeAction())

        // A card doesn't merge its texts into one node, so each is looked for inside it.
        list.performScrollToNode(hasText(DRAFTS_TO_PUBLISH_HEADING))
        composeRule.onNodeWithText(DRAFTS_TO_PUBLISH_HEADING).assertIsDisplayed()
        list.performScrollToNode(hasTestTag(scheduleDraftBarTag(DraftKind.SERVICE, january)))
        composeRule.onNodeWithTag(scheduleDraftBarTag(DraftKind.SERVICE, january))
            .assert(hasAnyDescendant(hasText("Field service schedule — January 2030")))
            .assert(hasAnyDescendant(hasText(PUBLISH_IN_WORDPRESS_TEXT, substring = true)))
        list.performScrollToNode(hasTestTag(scheduleDraftBarTag(DraftKind.SUPPORT, january)))
        composeRule.onNodeWithTag(scheduleDraftBarTag(DraftKind.SUPPORT, january))
            .assert(hasAnyDescendant(hasText("Support roster — January 2030")))
        composeRule.onNode(hasContentDescription("Publish the support roster for January 2030")).assertIsEnabled()
        list.performScrollToNode(hasTestTag(scheduleDraftBarTag(DraftKind.PUBLIC_TALKS, january)))
        composeRule.onNodeWithTag(scheduleDraftBarTag(DraftKind.PUBLIC_TALKS, january))
            .assert(hasAnyDescendant(hasText("Public talks — January 2030")))
    }

    @Test
    fun overview_rendersOneUrgentRowPerScheduleAndOpensEachDraftsFirstDate() {
        val talksDraft = supportDraft.copy(
            kind = DraftKind.PUBLIC_TALKS,
            waiting = 2,
            people = 2,
            firstDate = LocalDate.of(2030, 1, 20),
            daysLeft = 6,
            urgent = true,
        )
        val openedDates = mutableListOf<LocalDate>()
        show {
            LazyColumn {
                administratorOverviewItems(
                    administrator = AdministratorOverview(
                        needs = AdminNeeds(
                            needs = listOf(AdminNeed(AdminNeedKind.DRAFTS_TO_PUBLISH, 16)),
                            known = AdminNeedsKnown.ALL,
                        ),
                        reports = null,
                        attendance = null,
                        meetings = null,
                        scheduleLoaded = true,
                        canChoose = { false },
                        linked = false,
                        actions = AdministratorOverviewActions(onOpenDraft = { openedDates += it }),
                        drafts = listOf(supportDraft, talksDraft),
                        today = monday,
                    ),
                    today = monday,
                    loading = false,
                    onOpenSchedule = null,
                    topNotices = TopNoticesState(
                        notices = emptyList(),
                        opened = emptySet(),
                        visit = TopNoticesVisit(),
                        openingFile = null,
                        onToggle = {},
                        onOpenFile = { _, _ -> },
                        onSeeAll = null,
                    ),
                )
            }
        }
        val list = composeRule.onNode(hasScrollToNodeAction())
        val supportTag = adminNeedDraftTag(DraftKind.SUPPORT, january)
        val talksTag = adminNeedDraftTag(DraftKind.PUBLIC_TALKS, january)
        list.performScrollToNode(hasTestTag(supportTag))
        composeRule.onNodeWithTag(supportTag)
            .performScrollTo()
            .assertIsDisplayed()
            .assertContentDescriptionEquals("Publish the support roster, January 2030: 14 names, the first is on Thursday 17 January")
            .performClick()
        list.performScrollToNode(hasTestTag(talksTag))
        composeRule.onNodeWithTag(talksTag)
            .performScrollTo()
            .assertIsDisplayed()
            .assertContentDescriptionEquals("Publish the public talks, January 2030: 2 names, the first is on Sunday 20 January")
            .performClick()
        composeRule.runOnIdle {
            assertEquals(listOf(LocalDate.of(2030, 1, 17), LocalDate.of(2030, 1, 20)), openedDates)
        }
    }

    @Test
    fun publishDialog_largeText_showsEveryNameAndWhatPublishingDoes() {
        var published = 0
        show {
            PublishDraftDialog(
                state = ScheduleDraftUiState(DraftKind.SUPPORT, january, loading = false, detail = detail),
                onDismiss = {},
                onRetry = {},
                onPublish = { published++ },
            )
        }
        composeRule.onNodeWithText(publishDraftTitle(DraftKind.SUPPORT, january)).assertIsDisplayed()
        composeRule.onNodeWithText(publishDraftSummary(detail)).performScrollTo().assertIsDisplayed()
        composeRule.onNodeWithText("Needs a look (1)").performScrollTo().assertIsDisplayed()
        composeRule.onNodeWithText(draftProblemText(DraftProblem.AWAY), substring = true).assertExists()
        composeRule.onNodeWithText("No app: tell them yourself (1)").performScrollTo().assertIsDisplayed()
        composeRule.onNodeWithText("Copy list").performScrollTo().assertIsDisplayed()
        // Expand the collapsible full date-grouped list to inspect every name.
        composeRule.onNodeWithText("Show all 14 names by date").performScrollTo().performClick()
        // The one who needs a look stands at the top with his date, and again in the whole list.
        composeRule.onAllNodesWithText(draftPickLine(picks.last()), substring = true)
            .assertCountEquals(2)
            .onLast()
            .performScrollTo()
            .assertIsDisplayed()
            .assertTextContains(DRAFT_NO_APP_TEXT, substring = true)
        // The buttons and the warning stay in view under a long list.
        composeRule.onNodeWithText(DRAFT_NO_WAY_BACK_TEXT).assertIsDisplayed()
        composeRule.onNodeWithText("Not now").assertIsDisplayed()
        composeRule.onNodeWithText("Publish").assertIsDisplayed().performClick()
        composeRule.runOnIdle { assertEquals(1, published) }
    }

    @Test
    fun publishDialog_publishedHandoff_showsOfflineListAndDone() {
        var dismissed = 0
        show {
            PublishDraftDialog(
                state = ScheduleDraftUiState(
                    kind = DraftKind.SUPPORT,
                    month = january,
                    loading = false,
                    publishedHandoff = PublishedDraftHandoff(
                        told = 13,
                        withoutApp = 1,
                        offlineGroups = listOf(
                            OfflineFollowUpGroup(
                                name = "Jordan Example 13",
                                line = "Jordan Example 13 — Thu 24 Jan (Welcome attendant)",
                            ),
                        ),
                        copyText = "Jordan Example 13 — Thu 24 Jan (Welcome attendant)",
                    ),
                ),
                onDismiss = { dismissed++ },
                onRetry = {},
                onPublish = {},
            )
        }
        composeRule.onNodeWithText("Published").assertIsDisplayed()
        composeRule.onNodeWithText("13 people get a notice, and everyone can see these names.").performScrollTo().assertIsDisplayed()
        composeRule.onNodeWithText("No app: tell them yourself (1)").performScrollTo().assertIsDisplayed()
        composeRule.onNodeWithText("Copy list").performScrollTo().assertIsDisplayed()
        composeRule.onNodeWithText("Share").performScrollTo().assertIsDisplayed()
        composeRule.onNodeWithText("Done").assertIsDisplayed().performClick()
        composeRule.runOnIdle { assertEquals(1, dismissed) }
    }

    @Test
    fun publishDialog_publishesNothingBeforeTheNamesAreShownNorTwice() {
        var state by mutableStateOf(ScheduleDraftUiState(DraftKind.SUPPORT, january))
        var retries = 0
        show {
            PublishDraftDialog(state = state, onDismiss = {}, onRetry = { retries++ }, onPublish = {})
        }
        composeRule.onNodeWithText("Publish").assertIsNotEnabled()
        composeRule.onAllNodesWithText(DRAFT_NO_WAY_BACK_TEXT).assertCountEquals(0)

        composeRule.runOnIdle { state = state.copy(loading = false, error = "The connection was lost.") }
        composeRule.onNodeWithText("The connection was lost.").assertIsDisplayed()
        composeRule.onNodeWithText("Publish").assertIsNotEnabled()
        composeRule.onNodeWithText("Try again").performScrollTo().performClick()
        composeRule.runOnIdle { assertEquals(1, retries) }

        composeRule.runOnIdle { state = state.copy(error = null, detail = detail, changed = true) }
        composeRule.onNodeWithText(DRAFT_CHANGED_TEXT).assertIsDisplayed()
        composeRule.onNodeWithText("Publish").assertIsEnabled()

        composeRule.runOnIdle { state = state.copy(publishing = true) }
        composeRule.onNodeWithText("Publishing…").assertIsNotEnabled()
        composeRule.onNodeWithText("Not now").assertIsNotEnabled()
    }
}

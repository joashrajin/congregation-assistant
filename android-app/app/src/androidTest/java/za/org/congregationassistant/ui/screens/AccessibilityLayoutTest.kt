package za.org.congregationassistant.ui.screens

import androidx.compose.foundation.rememberScrollState
import androidx.compose.foundation.verticalScroll
import androidx.compose.runtime.key
import androidx.compose.ui.graphics.ImageBitmap
import androidx.compose.ui.test.assertIsOn
import androidx.compose.ui.test.performImeAction
import androidx.compose.ui.test.assert
import kotlinx.coroutines.CompletableDeferred
import za.org.congregationassistant.ui.NoticeFileError
import za.org.congregationassistant.ui.components.InfoTip
import za.org.congregationassistant.ui.theme.Dimens
import org.junit.Assert.assertNull
import androidx.compose.ui.test.assertHeightIsAtLeast
import androidx.compose.ui.test.assertIsOff
import androidx.compose.ui.test.performTextReplacement
import za.org.congregationassistant.data.HospitalityGroup
import za.org.congregationassistant.data.PublicTalkHospitality
import za.org.congregationassistant.data.AppConnections
import za.org.congregationassistant.data.HallCongregation
import za.org.congregationassistant.data.HallDuty
import za.org.congregationassistant.data.HallDutyAssignee
import za.org.congregationassistant.data.HallDutyChoice
import za.org.congregationassistant.data.HallDutyFill
import za.org.congregationassistant.data.HallDutyGroup
import za.org.congregationassistant.data.HallDutyPlan
import za.org.congregationassistant.data.HallDutyWeek
import za.org.congregationassistant.data.HallDutyWeekChange
import za.org.congregationassistant.data.PublicTalkCreateRequest
import za.org.congregationassistant.ui.MoreEntry
import za.org.congregationassistant.ui.MoreFacts
import za.org.congregationassistant.ui.PublicTalkPeopleChoices
import za.org.congregationassistant.ui.PublicTalkExportUiState
import za.org.congregationassistant.ui.StorageUiState
import za.org.congregationassistant.ui.NotificationAccessUiState
import za.org.congregationassistant.notifications.NotificationAccess
import za.org.congregationassistant.data.PublicTalkPeople
import za.org.congregationassistant.data.PublicTalkDetailsRequest
import za.org.congregationassistant.data.PublicTalkDeleteRequest
import za.org.congregationassistant.data.VisitingSpeaker
import androidx.activity.compose.BackHandler
import androidx.compose.ui.test.assertHasClickAction
import za.org.congregationassistant.data.PublicTalk
import android.graphics.Bitmap
import android.os.SystemClock
import android.text.format.DateFormat
import android.view.InputDevice
import android.view.MotionEvent
import android.view.WindowManager
import android.view.inspector.WindowInspector
import android.view.accessibility.AccessibilityNodeInfo
import androidx.activity.ComponentActivity
import androidx.compose.foundation.background
import androidx.compose.foundation.layout.Arrangement
import androidx.compose.foundation.layout.Box
import androidx.compose.foundation.layout.BoxWithConstraints
import androidx.compose.foundation.layout.Column
import androidx.compose.foundation.layout.WindowInsets
import androidx.compose.foundation.layout.fillMaxWidth
import androidx.compose.foundation.layout.height
import androidx.compose.foundation.layout.padding
import androidx.compose.foundation.layout.requiredHeight
import androidx.compose.foundation.layout.width
import androidx.compose.foundation.layout.wrapContentWidth
import androidx.compose.foundation.lazy.LazyListState
import androidx.compose.foundation.lazy.rememberLazyListState
import androidx.compose.material3.MaterialTheme
import androidx.compose.material3.NavigationBarDefaults
import androidx.compose.runtime.CompositionLocalProvider
import androidx.compose.runtime.LaunchedEffect
import androidx.compose.runtime.MutableState
import androidx.compose.runtime.SideEffect
import androidx.compose.runtime.State
import androidx.compose.runtime.mutableFloatStateOf
import androidx.compose.runtime.mutableIntStateOf
import androidx.compose.runtime.mutableStateOf
import androidx.compose.runtime.remember
import androidx.compose.ui.Alignment
import androidx.compose.ui.Modifier
import androidx.compose.ui.geometry.Offset
import androidx.compose.ui.graphics.Color
import androidx.compose.ui.graphics.toArgb
import androidx.compose.ui.graphics.toPixelMap
import androidx.compose.ui.platform.LocalDensity
import androidx.compose.ui.platform.testTag
import androidx.compose.ui.semantics.LiveRegionMode
import androidx.compose.ui.semantics.Role
import androidx.compose.ui.semantics.SemanticsActions
import androidx.compose.ui.semantics.SemanticsProperties
import androidx.compose.ui.semantics.getOrNull
import androidx.compose.ui.test.SemanticsMatcher
import androidx.compose.ui.test.SemanticsNodeInteraction
import androidx.compose.ui.test.assertCountEquals
import androidx.compose.ui.test.assertIsDisplayed
import androidx.compose.ui.test.hasSetTextAction
import androidx.compose.ui.test.assertIsEnabled
import androidx.compose.ui.test.assertIsFocused
import androidx.compose.ui.test.assertIsNotDisplayed
import androidx.compose.ui.test.assertIsNotEnabled
import androidx.compose.ui.test.assertIsNotSelected
import androidx.compose.ui.test.assertIsSelected
import androidx.compose.ui.test.captureToImage
import androidx.compose.ui.test.getUnclippedBoundsInRoot
import androidx.compose.ui.test.hasAnyAncestor
import androidx.compose.ui.test.hasAnySibling
import androidx.compose.ui.test.hasClickAction
import androidx.compose.ui.test.isHeading
import androidx.compose.ui.test.isEnabled
import androidx.compose.ui.test.isToggleable
import androidx.compose.ui.test.isDialog
import androidx.compose.ui.test.hasContentDescription
import androidx.compose.ui.test.assertHasNoClickAction
import androidx.compose.ui.test.assertContentDescriptionEquals
import androidx.compose.ui.test.hasStateDescription
import androidx.compose.ui.test.hasScrollAction
import androidx.compose.ui.test.hasTestTag
import androidx.compose.ui.test.hasText
import androidx.compose.ui.test.junit4.StateRestorationTester
import androidx.compose.ui.test.junit4.v2.createAndroidComposeRule
import androidx.compose.ui.test.onNodeWithContentDescription
import androidx.compose.ui.test.onFirst
import androidx.compose.ui.test.onLast
import androidx.compose.ui.test.onNodeWithTag
import androidx.compose.ui.test.onAllNodesWithTag
import androidx.compose.ui.test.onNodeWithText
import androidx.compose.ui.test.onRoot
import androidx.compose.ui.test.onAllNodesWithText
import androidx.compose.ui.test.performClick
import androidx.compose.ui.test.performScrollTo
import androidx.compose.ui.test.performScrollToIndex
import androidx.compose.ui.test.performTextClearance
import androidx.compose.ui.test.performScrollToNode
import androidx.compose.ui.test.performSemanticsAction
import androidx.compose.ui.test.performTextInput
import androidx.compose.ui.test.performTouchInput
import androidx.compose.ui.test.swipeDown
import androidx.compose.ui.test.swipeUp
import androidx.compose.ui.test.swipeRight
import androidx.compose.ui.test.swipeLeft
import androidx.compose.ui.unit.Density
import androidx.compose.ui.text.TextLayoutResult
import androidx.compose.ui.text.font.FontWeight
import androidx.compose.ui.unit.Dp
import androidx.compose.ui.unit.DpRect
import androidx.compose.ui.unit.dp
import androidx.compose.ui.unit.height
import androidx.test.ext.junit.runners.AndroidJUnit4
import org.junit.Assert.assertEquals
import org.junit.Assert.assertFalse
import org.junit.Assert.assertTrue
import org.junit.Rule
import org.junit.Test
import org.junit.runner.RunWith
import java.io.ByteArrayOutputStream
import java.io.IOException
import java.time.LocalDate
import java.time.YearMonth
import java.time.format.DateTimeFormatter
import java.util.Locale
import androidx.test.espresso.Espresso
import androidx.compose.ui.test.assertTextContains
import kotlin.math.abs
import androidx.test.platform.app.InstrumentationRegistry
import za.org.congregationassistant.ABOVE_SCREEN_TAG
import za.org.congregationassistant.AboveScreen
import za.org.congregationassistant.AppNavigationBar
import za.org.congregationassistant.ConnectedAppHeader
import za.org.congregationassistant.ConnectedScaffold
import za.org.congregationassistant.INBOX_NUMBER_TAG
import za.org.congregationassistant.data.TerritoryGroup
import za.org.congregationassistant.data.CongregationMessage
import za.org.congregationassistant.data.CongregationMessages
import za.org.congregationassistant.ui.EmergencyContactsUiState
import za.org.congregationassistant.data.EmergencyContacts
import za.org.congregationassistant.data.EmergencyContact
import za.org.congregationassistant.data.EmergencyOverview
import za.org.congregationassistant.data.EmergencyFamily
import za.org.congregationassistant.ui.PioneerHoursSummary
import za.org.congregationassistant.ui.PioneerHoursSummaryUiState
import za.org.congregationassistant.ui.SelfReportUiState
import za.org.congregationassistant.data.SelfReportPerson
import za.org.congregationassistant.data.SelfReportOverview
import za.org.congregationassistant.data.SelfReportMonth
import za.org.congregationassistant.data.SelfReportInput
import za.org.congregationassistant.data.FieldServiceReport
import za.org.congregationassistant.data.FieldServiceMonth
import za.org.congregationassistant.data.FieldServiceReportInput
import za.org.congregationassistant.data.DirectoryEntry
import za.org.congregationassistant.data.Directory
import za.org.congregationassistant.data.AttendanceCounts
import za.org.congregationassistant.data.AttendanceEntryDays
import za.org.congregationassistant.data.AttendanceMeetingInput
import za.org.congregationassistant.data.AttendanceMeeting
import za.org.congregationassistant.data.AttendanceKindTotals
import za.org.congregationassistant.data.AttendanceServiceYear
import za.org.congregationassistant.data.AttendanceSummaryMonth
import za.org.congregationassistant.data.RecentAttendance
import za.org.congregationassistant.data.RecentAttendanceMeeting
import za.org.congregationassistant.ui.AttendanceGraphUiState
import za.org.congregationassistant.ui.AttendanceGraphView
import za.org.congregationassistant.LockedConnectionScreen
import za.org.congregationassistant.data.AdminOverviewAttendance
import za.org.congregationassistant.data.AdminOverviewReports
import za.org.congregationassistant.data.OwnFieldServiceMeeting
import za.org.congregationassistant.data.AssignmentSlot
import za.org.congregationassistant.data.Candidate
import za.org.congregationassistant.data.ConnectLink
import za.org.congregationassistant.data.ConnectLinkOverview
import za.org.congregationassistant.data.ConnectLinkPerson
import za.org.congregationassistant.data.ConnectLinkStatus
import za.org.congregationassistant.data.CreatedConnectLink
import za.org.congregationassistant.data.DeviceMode
import za.org.congregationassistant.data.PairingDetails
import za.org.congregationassistant.data.PersonalTerritoriesState
import za.org.congregationassistant.data.PersonalTerritoryCard
import za.org.congregationassistant.data.MeetingPart
import za.org.congregationassistant.data.MeetingWeek
import za.org.congregationassistant.data.AnsweredNoticeProposal
import za.org.congregationassistant.data.NoticeAsItIs
import za.org.congregationassistant.data.NoticeAttachment
import za.org.congregationassistant.data.NoticeGroupOption
import za.org.congregationassistant.data.NoticeProposal
import za.org.congregationassistant.data.NoticeProposalAttempt
import za.org.congregationassistant.data.NoticeProposals
import za.org.congregationassistant.data.NoticeFile
import za.org.congregationassistant.data.NoticeFileLimits
import za.org.congregationassistant.data.NoticeDraft
import za.org.congregationassistant.data.OwnAssignment
import za.org.congregationassistant.data.OwnAssignments
import za.org.congregationassistant.data.AwayDates
import za.org.congregationassistant.data.AwayPeriod
import za.org.congregationassistant.data.AwayPeriodRequest
import za.org.congregationassistant.data.OwnNotice
import za.org.congregationassistant.data.PublisherNotice
import za.org.congregationassistant.data.SelfService
import za.org.congregationassistant.ui.AwayDatesUiState
import androidx.compose.ui.test.assertTextEquals
import androidx.compose.ui.test.click
import androidx.core.view.ViewCompat
import androidx.core.view.WindowCompat
import androidx.core.view.WindowInsetsCompat
import za.org.congregationassistant.ui.OfflineMapsUiState
import za.org.congregationassistant.data.OfflineTerritoryCard
import za.org.congregationassistant.data.ScheduleHistoryKind
import za.org.congregationassistant.data.ScheduleRevision
import za.org.congregationassistant.data.ScheduleRevisionHistory
import za.org.congregationassistant.ui.ScheduleHistoryTarget
import za.org.congregationassistant.ui.ScheduleHistoryUiState
import za.org.congregationassistant.data.OwnPublicTalkAssignment
import za.org.congregationassistant.data.OwnWitnessingShift
import za.org.congregationassistant.data.PartAssignment
import za.org.congregationassistant.data.Schedule
import za.org.congregationassistant.data.ScheduleTerminology
import za.org.congregationassistant.data.ServiceAssignment
import za.org.congregationassistant.data.SupportAssignment
import za.org.congregationassistant.data.TerritoryAccessMode
import za.org.congregationassistant.data.TerritoryCardDetail
import za.org.congregationassistant.data.TerritoryCardSummary
import za.org.congregationassistant.data.TerritoryMapCardReference
import za.org.congregationassistant.data.TerritoryPortfolio
import za.org.congregationassistant.data.TerritoryCardHolder
import za.org.congregationassistant.data.TerritoryIssueInput
import za.org.congregationassistant.data.TerritoryRequest
import za.org.congregationassistant.data.TerritoryReturnInput
import za.org.congregationassistant.data.TerritoryServantCardState
import za.org.congregationassistant.data.TerritoryServantState
import za.org.congregationassistant.data.picked
import za.org.congregationassistant.ui.TerritoryRecordUiState
import za.org.congregationassistant.ui.TerritoryDialog
import za.org.congregationassistant.ui.TerritoryDialogUiState
import za.org.congregationassistant.ui.AdminNeed
import za.org.congregationassistant.ui.AdminNeedKind
import za.org.congregationassistant.ui.AdminNeeds
import za.org.congregationassistant.ui.AdminNeedsKnown
import za.org.congregationassistant.ui.AppSession
import za.org.congregationassistant.ui.AppUiState
import za.org.congregationassistant.ui.moreGroups
import za.org.congregationassistant.ui.canChooseFor
import za.org.congregationassistant.ui.withScheduleStanding
import za.org.congregationassistant.ui.withValidatedTerritoryDialog
import za.org.congregationassistant.ui.AppTab
import za.org.congregationassistant.ui.FailedNoticeTry
import za.org.congregationassistant.ui.NoticeApprovals
import za.org.congregationassistant.ui.NoticeTakenBack
import za.org.congregationassistant.ui.availableTabs
import za.org.congregationassistant.ui.FILLS_BOTH_MEETINGS
import za.org.congregationassistant.ui.MESSAGES_UPDATE_MESSAGE
import za.org.congregationassistant.ui.MIDWEEK_MEETING
import za.org.congregationassistant.ui.MIN_NAVIGATION_LABEL_FONT_SCALE
import za.org.congregationassistant.ui.MeetingCard
import za.org.congregationassistant.ui.MeetingCards
import za.org.congregationassistant.ui.MeetingCardsWeek
import za.org.congregationassistant.ui.OpenPart
import za.org.congregationassistant.ui.OpenPartState
import za.org.congregationassistant.ui.OpenPartTarget
import za.org.congregationassistant.ui.PUBLIC_TALKS_SWAP_SCOPE
import za.org.congregationassistant.ui.ParticipantReminderUiState
import za.org.congregationassistant.ui.ReminderPermissionUiState
import za.org.congregationassistant.ui.SwapKind
import za.org.congregationassistant.ui.SwapTarget
import za.org.congregationassistant.ui.SwapUiState
import za.org.congregationassistant.ui.TappedNotices
import za.org.congregationassistant.ui.TerritoryDetailUiState
import za.org.congregationassistant.ui.WEEKEND_MEETING
import za.org.congregationassistant.ui.theme.CongregationAssistantTheme

/** How wide a Pixel 4 is, in dp. */
private const val PIXEL_4_WIDTH_DP = 393f
private const val CONNECTED_SCREEN_TAG = "connected-screen"

@RunWith(AndroidJUnit4::class)
class AccessibilityLayoutTest {
    @get:Rule
    val composeRule = createAndroidComposeRule<ComponentActivity>()

    @Test
    fun territoryPortfolio_largeTextKeepsReadOnlyCardsAndTappableRows() {
        var openedTerritory: String? = null
        var refreshes = 0
        val portfolio = TerritoryPortfolio(
            contractVersion = 1,
            congregationName = "Riverside North Congregation",
            accessMode = TerritoryAccessMode.ALLOCATED,
            cards = listOf(
                TerritoryCardSummary(
                    territoryId = "territory-12",
                    number = 12,
                    locality = "",
                    allocationType = "service_group",
                    allocationPurpose = "convention_campaign",
                    responsibleLabel = "North Group",
                    assignedDate = "2030-01-07",
                    estimatedCompletionDate = "2030-01-21",
                    hasPreview = true,
                ),
            ),
        )

        setContentWithFontScale(2f) {
            CongregationAssistantTheme(darkTheme = false) {
                TerritoriesScreen(
                    portfolio = portfolio,
                    detailState = null,
                    loading = false,
                    onRefresh = { refreshes += 1 },
                    onOpenCard = { openedTerritory = it },
                    onCloseCard = {},
                )
            }
        }

        // The whole card is one tappable row; refresh lives in the header and by pulling down.
        composeRule.onNodeWithContentDescription("Refresh territory cards").assertDoesNotExist()
        composeRule.onNode(hasScrollAction()).performScrollToNode(hasText("#12 · Locality not provided"))
        val viewCard = composeRule.onNode(
            hasText("#12 · Locality not provided") and hasClickAction(),
        )
        viewCard.assertIsDisplayed()
        val viewCardBounds = viewCard.getUnclippedBoundsInRoot()
        assertTrue(viewCardBounds.bottom - viewCardBounds.top >= 48.dp)
        viewCard.performClick()
        composeRule.runOnIdle {
            assertEquals("territory-12", openedTerritory)
            assertEquals(0, refreshes)
        }
    }

    @Test
    fun myTerritories_largeTextLongTitleKeepsItsOverdueBadgeInView() {
        setContentWithFontScale(2f) {
            CongregationAssistantTheme(darkTheme = false) {
                TerritoriesScreen(
                    portfolio = null,
                    detailState = null,
                    loading = false,
                    onRefresh = {},
                    onOpenCard = {},
                    onCloseCard = {},
                    personalTerritories = PersonalTerritoriesState(
                        today = "2030-06-01",
                        groupId = 2,
                        cards = listOf(
                            PersonalTerritoryCard(
                                assignmentId = "assignment-12",
                                territoryId = "territory-12",
                                number = 12,
                                locality = "Rondebosch East and the streets beyond the railway line",
                                groupId = 2,
                                groupLabel = "North Group",
                                allocationPurpose = "ordinary",
                                dateAssigned = "2030-01-07",
                                dueDate = "2030-05-07",
                                daysOut = 145,
                                isDueSoon = false,
                                isOverdue = true,
                                hasPreview = false,
                            ),
                        ),
                        requests = emptyList(),
                    ),
                )
            }
        }

        // A title that wraps over several lines still leaves the badge its full width.
        composeRule.onNode(hasScrollAction()).performScrollToNode(hasText("Overdue"))
        val badge = composeRule.onNodeWithText("Overdue", useUnmergedTree = true)
        badge.assertIsDisplayed()
        val badgeBounds = badge.getUnclippedBoundsInRoot()
        assertTrue(
            "The Overdue badge must keep its width beside a long title",
            badgeBounds.right - badgeBounds.left >= 24.dp,
        )
        val title = composeRule.onNodeWithText(
            "Territory 12 · Rondebosch East and the streets beyond the railway line",
            useUnmergedTree = true,
        )
        title.assertIsDisplayed()
        assertTrue(
            "The title must end before the badge starts",
            title.getUnclippedBoundsInRoot().right <= badgeBounds.left,
        )
    }

    @Test
    fun territoryDetail_largeTextKeepsReadOnlyMetadataAndRoadAlternativeReachable() {
        val detail = TerritoryCardDetail(
            territoryId = "territory-12",
            number = 12,
            locality = "Riverside North",
            allocationType = "service_group",
            allocationPurpose = "convention_campaign",
            responsibleLabel = "North Group",
            assignedDate = "2030-01-07",
            estimatedCompletionDate = "2030-01-21",
            mapCard = null,
            highlightedRoads = listOf("Example Avenue", "Long Sample Road"),
        )

        setContentWithFontScale(2f) {
            CongregationAssistantTheme(darkTheme = true) {
                TerritoriesScreen(
                    portfolio = null,
                    detailState = TerritoryDetailUiState(
                        territoryId = "territory-12",
                        detail = detail,
                        loading = false,
                    ),
                    loading = false,
                    onRefresh = {},
                    onOpenCard = {},
                    onCloseCard = {},
                )
            }
        }

        composeRule.onNode(hasScrollAction())
            .performScrollToNode(hasText("No saved preview"))
        composeRule.onNodeWithText("No saved preview").assertIsDisplayed()
        composeRule.onNode(hasScrollAction())
            .performScrollToNode(hasText("Highlighted roads — text alternative"))
        composeRule.onNodeWithText("Highlighted roads — text alternative").assertIsDisplayed()
        composeRule.onNodeWithText("2 road names are available.").assertIsDisplayed()
        composeRule.onNodeWithText("Long Sample Road").assertDoesNotExist()
        composeRule.onNode(hasScrollAction()).performScrollToNode(hasText("Show road names"))
        composeRule.onNodeWithText("Show road names").performClick()
        composeRule.onNode(hasScrollAction()).performScrollToNode(hasText("Long Sample Road"))
        composeRule.onNodeWithText("Long Sample Road").assertIsDisplayed()
        composeRule.onNode(hasScrollAction())
            .performScrollToNode(hasText("Map editing stays in WordPress"))
        composeRule.onNodeWithText("Map editing stays in WordPress").assertIsDisplayed()
    }

    @Test
    fun territoryPreview_largeTextKeepsZoomAndFullScreenControlsReachable() {
        val jpeg = territoryJpegFixture()
        val reference = TerritoryMapCardReference(
            revision = "a".repeat(64),
            byteSize = jpeg.size,
            width = 1_600,
            height = 800,
            capturedAt = "2030-01-07 10:30:00",
        )
        val detail = TerritoryCardDetail(
            territoryId = "territory-12",
            number = 12,
            locality = "Riverside North",
            allocationType = "service_group",
            allocationPurpose = "field_service",
            responsibleLabel = "North Group",
            assignedDate = "2030-01-07",
            estimatedCompletionDate = null,
            mapCard = reference,
            highlightedRoads = listOf("Example Avenue"),
        )

        setContentWithFontScale(2f) {
            CongregationAssistantTheme(darkTheme = false) {
                TerritoriesScreen(
                    portfolio = null,
                    detailState = TerritoryDetailUiState(
                        territoryId = detail.territoryId,
                        detail = detail,
                        mapImage = jpeg,
                        loading = false,
                    ),
                    loading = false,
                    onRefresh = {},
                    onOpenCard = {},
                    onCloseCard = {},
                )
            }
        }

        scrollToTerritoryMapCard()
        composeRule.onNodeWithContentDescription("Territory 12 map card").assertIsDisplayed()
        composeRule.onNode(hasScrollAction())
            .performScrollToNode(hasTestTag(TERRITORY_ZOOM_IN_TAG))
        composeRule.onNodeWithTag(TERRITORY_ZOOM_IN_TAG).assertIsDisplayed().performClick()
        composeRule.onNode(hasScrollAction())
            .performScrollToNode(hasTestTag(TERRITORY_FULL_SCREEN_TAG))
        composeRule.onNodeWithTag(TERRITORY_FULL_SCREEN_TAG).assertIsDisplayed().performClick()
        composeRule.onNodeWithText("Territory 12 card").assertIsDisplayed()
        composeRule.onNodeWithText("Close full screen").assertIsDisplayed().performClick()
    }

    @Test
    fun territoryPreview_swipingOverAnUnzoomedMapScrollsThePage() {
        val jpeg = territoryJpegFixture()
        val detail = TerritoryCardDetail(
            territoryId = "territory-12",
            number = 12,
            locality = "Riverside North",
            allocationType = "service_group",
            allocationPurpose = "field_service",
            responsibleLabel = "North Group",
            assignedDate = "2030-01-07",
            estimatedCompletionDate = null,
            mapCard = TerritoryMapCardReference(
                revision = "a".repeat(64),
                byteSize = jpeg.size,
                width = 1_600,
                height = 800,
                capturedAt = "2030-01-07 10:30:00",
            ),
            highlightedRoads = listOf("Example Avenue", "Second Street", "Third Road"),
        )
        setContentWithFontScale(2f) {
            CongregationAssistantTheme(darkTheme = false) {
                TerritoriesScreen(
                    portfolio = null,
                    detailState = TerritoryDetailUiState(
                        territoryId = detail.territoryId,
                        detail = detail,
                        mapImage = jpeg,
                        loading = false,
                    ),
                    loading = false,
                    onRefresh = {},
                    onOpenCard = {},
                    onCloseCard = {},
                )
            }
        }
        val map = composeRule.onNodeWithContentDescription("Territory 12 map card")
        scrollToTerritoryMapCard()

        val beforeSwipe = map.getUnclippedBoundsInRoot().top
        map.performTouchInput { swipeUp() }
        composeRule.waitForIdle()
        assertTrue(
            "A swipe over the unzoomed map must scroll the page",
            map.getUnclippedBoundsInRoot().top < beforeSwipe,
        )

        // Once zoomed in, the same swipe pans the card instead of the page.
        composeRule.onNode(hasScrollAction())
            .performScrollToNode(hasTestTag(TERRITORY_ZOOM_IN_TAG))
        composeRule.onNodeWithTag(TERRITORY_ZOOM_IN_TAG).performClick()
        composeRule.onNode(hasScrollAction())
            .performScrollToNode(hasContentDescription("Territory 12 map card"))
        val beforePan = map.getUnclippedBoundsInRoot().top
        map.performTouchInput { swipeUp() }
        composeRule.waitForIdle()
        assertEquals(beforePan.value, map.getUnclippedBoundsInRoot().top.value, 1f)
    }

    @Test
    fun emergency_adminsSeeContactsOnlyReadOnly() {
        val onFile = EmergencyFamily("family-1", 7, "Moyo family", 3, hasRecord = true, hasActiveInvite = false)
        val noRecord = EmergencyFamily("family-2", 7, "Dlamini family", 2, hasRecord = false, hasActiveInvite = false)
        val contacts = mutableStateOf<EmergencyContactsUiState?>(null)
        var shown: String? = null
        setContentWithFontScale(2f) {
            CongregationAssistantTheme(darkTheme = false) {
                EmergencyScreen(
                    overview = EmergencyOverview(
                        groups = listOf(TerritoryGroup(7, "North group")),
                        families = listOf(onFile, noRecord),
                    ),
                    loading = false,
                    onRefresh = {},
                    contacts = contacts.value,
                    onShowContacts = { shown = it.id },
                    onCloseContacts = { contacts.value = null },
                )
            }
        }

        // Only a family with a record on file offers its contacts.
        composeRule.onAllNodes(hasText("Show contacts") and hasClickAction()).assertCountEquals(1)
        composeRule.onNode(hasText("Show contacts") and hasClickAction()).performScrollTo().performClick()
        assertEquals("family-1", shown)

        contacts.value = EmergencyContactsUiState(
            family = onFile,
            loading = false,
            contacts = EmergencyContacts(
                familyId = "family-1",
                familyName = "Moyo family",
                household = EmergencyContact("Ruth Moyo", "+27 82 000 0000"),
                emergency = EmergencyContact("Thabo Moyo", "082 111 1111", "Brother"),
            ),
        )
        composeRule.waitForIdle()
        composeRule.onNodeWithText("Family contact").assertIsDisplayed()
        composeRule.onNodeWithText("Ruth Moyo").assertIsDisplayed()
        composeRule.onNodeWithText("+27 82 000 0000").assertIsDisplayed()
        composeRule.onNode(hasText("Thabo Moyo (Brother)")).performScrollTo().assertIsDisplayed()
        composeRule.onNode(hasText("Call Thabo Moyo") and hasClickAction()).performScrollTo().assertIsDisplayed()
        // Read-only: nothing to edit or save.
        composeRule.onAllNodes(hasSetTextAction()).assertCountEquals(0)
        composeRule.onNodeWithText("Save").assertDoesNotExist()

        composeRule.onNode(hasText("Close") and hasClickAction()).performClick()
        composeRule.onNodeWithText("Family contact").assertDoesNotExist()
    }

    @Test
    fun fieldService_participantOpensOnTheirOwnReportWithFamilyBelow() {
        var submitted: SelfReportInput? = null
        setContentWithFontScale(2f) {
            CongregationAssistantTheme(darkTheme = false) {
                FieldServiceScreen(
                    month = null,
                    year = 2030,
                    monthValue = 3,
                    loading = false,
                    saving = false,
                    canWrite = false,
                    onRefresh = {},
                    onSelectPeriod = { _, _ -> },
                    onSave = {},
                    showGroupReports = false,
                    selfReports = SelfReportUiState(overview = familyReportOverview(), loading = false),
                    onSubmitSelfReport = { submitted = it },
                )
            }
        }

        // The page opens on the phone's own report, with the family below it.
        composeRule.onNodeWithTag(SELF_REPORT_SECTION_TAG).assertIsDisplayed()
        composeRule.onNodeWithText("My report").assertIsDisplayed()
        scrollFieldServiceTo(hasText("Report for Anele Moyo"))
        composeRule.onNode(hasText("Report for Anele Moyo")).assertIsDisplayed()
        // A participant phone has no group reports or month picker.
        composeRule.onNodeWithText("Group reports").assertDoesNotExist()
        composeRule.onNodeWithText("Save reports").assertDoesNotExist()

        // February is due and was never sent, so it asks with "Send report"; its
        // accessible name keeps the month.
        composeRule.onAllNodes(hasContentDescription("Send report for February 2030") and hasClickAction())
            .onFirst()
            .assertTextEquals("Send report")
        // March is still running: not asked for, only offered early.
        composeRule.onAllNodes(hasContentDescription("Send report for March 2030") and hasClickAction())
            .assertCountEquals(0)
        scrollFieldServiceTo(hasText("Due from 1 April 2030. You can send it early."))
        composeRule.onAllNodesWithText("Due from 1 April 2030. You can send it early.").onFirst().assertIsDisplayed()
        scrollFieldServiceTo(hasContentDescription("Send report for March 2030 early"))
        composeRule.onAllNodes(hasContentDescription("Send report for March 2030 early") and hasClickAction())
            .onFirst()
            .assertTextEquals("Send early")
            .performScrollTo()
            .performClick()
        composeRule.onNodeWithTag(SELF_REPORT_SEND_TAG).performScrollTo().performClick()
        assertEquals("parent", submitted?.participantId)
        assertEquals(3, submitted?.month)
    }

    @Test
    fun fieldService_largeTextGoalCardShowsARegularPioneersLoggedHoursOrSaysTheyAreLoading() {
        val overview = familyReportOverview().let { family ->
            family.copy(people = family.people.map { if (it.isSelf) it.copy(pioneerStatus = "regular") else it })
        }
        // Not read yet: the first read of the log is still on its way.
        val log = mutableStateOf(PioneerHoursSummaryUiState())
        setContentWithFontScale(2f) {
            CongregationAssistantTheme(darkTheme = false) {
                FieldServiceScreen(
                    month = null,
                    year = 2030,
                    monthValue = 3,
                    loading = false,
                    saving = false,
                    canWrite = false,
                    onRefresh = {},
                    onSelectPeriod = { _, _ -> },
                    onSave = {},
                    showGroupReports = false,
                    selfReports = SelfReportUiState(overview = overview, loading = false),
                    onSubmitSelfReport = {},
                    pioneerHoursSummary = log.value,
                )
            }
        }

        // While the log is unknown the card says so and gives no figure, least of all 0.
        scrollFieldServiceTo(hasText(GOAL_LOG_LOADING_MESSAGE))
        composeRule.onNodeWithText("Ministry Goal & Progress").assertIsDisplayed()
        composeRule.onNodeWithText("Regular Pioneer Goal (50 hours)").assertIsDisplayed()
        composeRule.onNodeWithText(GOAL_LOG_LOADING_MESSAGE).assertIsDisplayed()
        composeRule.onAllNodes(hasText("of 50 hours", substring = true)).assertCountEquals(0)
        composeRule.onAllNodes(hasText("to go", substring = true)).assertCountEquals(0)

        // The log answered: this month's time, worded as the Pioneer hours screen words it.
        log.value = PioneerHoursSummaryUiState(PioneerHoursSummary(year = 2030, month = 3, doneMinutes = 1950, goalMinutes = 3000))
        composeRule.waitForIdle()
        scrollFieldServiceTo(hasText("17 h 30 min to go"))
        composeRule.onNodeWithText("32 h 30 min of 50 hours").assertIsDisplayed()
        composeRule.onNodeWithText("17 h 30 min to go").assertIsDisplayed()
        composeRule.onNodeWithText(GOAL_LOG_LOADING_MESSAGE).assertDoesNotExist()
        // Only the phone's own pioneer has the card: nobody else's report is measured against the log.
        composeRule.onAllNodesWithText("Ministry Goal & Progress").assertCountEquals(1)
    }

    @Test
    fun fieldService_aMonthSwitchConfirmationEndsWithTheUnsavedReportsItAskedAbout() {
        val march = FieldServiceMonth(
            month = 3,
            year = 2030,
            reports = listOf(
                fieldServiceReport("neighbour", "Lerato North", groupId = 7),
                fieldServiceReport("south-1", "Sipho South", groupId = 9),
            ),
            groups = listOf(TerritoryGroup(7, "North group"), TerritoryGroup(9, "South group")),
        )
        val shown = mutableStateOf(march)
        val picked = mutableListOf<Pair<Int, Int>>()
        composeRule.setContent {
            CongregationAssistantTheme(darkTheme = false) {
                FieldServiceScreen(
                    month = shown.value,
                    year = shown.value.year,
                    monthValue = shown.value.month,
                    loading = false,
                    saving = false,
                    canWrite = true,
                    onRefresh = {},
                    onSelectPeriod = { year, month -> picked += year to month },
                    onSave = {},
                    showGroupReports = true,
                    today = LocalDate.of(2030, 4, 17),
                )
            }
        }
        val ministryOf = { id: String ->
            isToggleable() and hasText("Shared in the ministry") and hasAnyAncestor(hasTestTag(fieldServiceReportCardTag(id)))
        }

        // One unsaved report, then the previous month: the page asks first.
        scrollFieldServiceTo(hasTestTag(fieldServiceReportCardTag("neighbour")))
        composeRule.onNode(ministryOf("neighbour")).performScrollTo().performClick()
        scrollFieldServiceTo(hasContentDescription("Previous month, February 2030"))
        composeRule.onNodeWithContentDescription("Previous month, February 2030").performClick()
        composeRule.onNodeWithTag(DISCARD_DIALOG_TAG).assertIsDisplayed()

        // The month is read again and that report was sent meanwhile: nothing is unsaved, so
        // the question is over.
        shown.value = march.copy(
            reports = listOf(march.reports[0].copy(id = "r-1", ministry = true), march.reports[1]),
        )
        composeRule.waitForIdle()
        composeRule.onNodeWithTag(DISCARD_DIALOG_TAG).assertDoesNotExist()

        // It does not come back with the next thing typed, and no month was switched.
        scrollFieldServiceTo(hasTestTag(fieldServiceReportCardTag("south-1")))
        composeRule.onNode(ministryOf("south-1")).performScrollTo().performClick()
        composeRule.waitForIdle()
        composeRule.onNodeWithTag(DISCARD_DIALOG_TAG).assertDoesNotExist()
        composeRule.runOnIdle { assertTrue(picked.isEmpty()) }
    }

    @Test
    fun fieldService_adminSeesTheirGroupThenOtherGroupsOnRequest() {
        val march = FieldServiceMonth(
            month = 3,
            year = 2030,
            reports = listOf(
                fieldServiceReport("parent", "Ruth Moyo", groupId = 7),
                fieldServiceReport("neighbour", "Lerato North", groupId = 7),
                fieldServiceReport("south-1", "Sipho South", groupId = 9),
            ),
            groups = listOf(TerritoryGroup(7, "North group"), TerritoryGroup(9, "South group")),
            ownParticipantId = "parent",
            ownGroupId = 7,
            branchReportNote = "2 late reports from earlier months also count in this S-1.",
        )
        val shown = mutableStateOf(march)
        // My report is on the page once the phone may send its own report (linked to a publisher).
        val selfReports = mutableStateOf<SelfReportUiState?>(null)
        val saved = mutableListOf<List<FieldServiceReportInput>>()
        var unsaved = false
        setContentWithFontScale(2f) {
            CongregationAssistantTheme(darkTheme = false) {
                FieldServiceScreen(
                    month = shown.value,
                    year = shown.value.year,
                    monthValue = shown.value.month,
                    loading = false,
                    saving = false,
                    canWrite = true,
                    onRefresh = {},
                    onSelectPeriod = { _, _ -> },
                    onSave = { saved += it },
                    showGroupReports = true,
                    selfReports = selfReports.value,
                    onUnsavedChange = { unsaved = it },
                )
            }
        }
        val inOwnCard = hasAnyAncestor(hasTestTag(fieldServiceReportCardTag("parent")))
        val ownMinistry = isToggleable() and hasText("Shared in the ministry") and inOwnCard

        // Without My report on the page their own row is changed like any other.
        scrollFieldServiceTo(hasTestTag(fieldServiceReportCardTag("parent")))
        composeRule.onNode(ownMinistry).performScrollTo().performClick()
        composeRule.waitForIdle()
        assertTrue(unsaved)

        // My report comes and is still loading: the row waits read-only, as WordPress sent it, with
        // no line yet, so what was typed in it is neither shown nor left unsaved.
        selfReports.value = SelfReportUiState()
        composeRule.waitForIdle()
        assertFalse(unsaved)
        scrollFieldServiceTo(hasTestTag(fieldServiceReportCardTag("parent")))
        composeRule.onNode(ownMinistry).assertIsOff()
        composeRule.onAllNodes(isToggleable() and inOwnCard).assertCountEquals(2)
        composeRule.onAllNodes((isToggleable() or hasSetTextAction()) and isEnabled() and inOwnCard).assertCountEquals(0)
        composeRule.onNodeWithText(FIELD_SERVICE_OWN_ROW_NOTE).assertDoesNotExist()

        // Loaded, My report offers March early, so it sends their March report.
        selfReports.value = SelfReportUiState(overview = familyReportOverview(), loading = false)

        // The admin's own report comes first, then their own group.
        scrollFieldServiceTo(hasText("My report"))
        composeRule.onNodeWithText("My report").assertIsDisplayed()
        // (The group chips above the list name the groups too, so look for the heading.)
        scrollFieldServiceTo(hasText("North group"))
        scrollFieldServiceTo(isHeading() and hasText("North group"))
        composeRule.onNode(isHeading() and hasText("North group")).assertIsDisplayed()
        val ownGroupAt = fieldServiceScrollPosition()
        scrollFieldServiceTo(hasText("Lerato North"))
        composeRule.onNode(hasText("Lerato North")).assertIsDisplayed()
        composeRule.onAllNodes(isToggleable() and isEnabled() and hasAnyAncestor(hasTestTag(fieldServiceReportCardTag("neighbour"))))
            .assertCountEquals(2)
        // Their own row is listed with their group, "You" read with its heading, but it is sent
        // only in My report above: read-only here, with a line saying so.
        scrollFieldServiceTo(hasText("Ruth Moyo"))
        composeRule.onNode(isHeading() and hasText("Ruth Moyo") and hasText("You")).assertIsDisplayed()
        composeRule.onNode(hasText(FIELD_SERVICE_OWN_ROW_NOTE) and hasAnyAncestor(hasTestTag(fieldServiceReportCardTag("parent"))))
            .assertExists()
        composeRule.onAllNodes(
            (isToggleable() or hasSetTextAction()) and isEnabled() and hasAnyAncestor(hasTestTag(fieldServiceReportCardTag("parent"))),
        ).assertCountEquals(0)
        // Save sends nothing for it, even with something typed there before My report came.
        assertFalse(unsaved)
        scrollFieldServiceTo(hasTestTag(FIELD_SERVICE_SAVE_TAG))
        composeRule.onNodeWithTag(FIELD_SERVICE_SAVE_TAG).performClick()
        scrollFieldServiceTo(hasText("No changes to save."))
        composeRule.onNodeWithText("No changes to save.").assertIsDisplayed()
        composeRule.runOnIdle { assertTrue(saved.isEmpty()) }
        // An administrator's page lists the other groups below their own, with nothing folded
        // away ("Show other groups" is the group overseer's page).
        assertNotInFieldServiceList(hasTestTag(FIELD_SERVICE_OTHER_GROUPS_TAG))
        scrollFieldServiceTo(isHeading() and hasText("South group"))
        composeRule.onNode(isHeading() and hasText("South group")).assertIsDisplayed()
        assertTrue("Their own group comes before the others", fieldServiceScrollPosition() > ownGroupAt)
        scrollFieldServiceTo(hasText("Sipho South"))
        composeRule.onNode(hasText("Sipho South")).assertIsDisplayed()
        // One group on request: its chip leaves only that group and names it in the summary.
        val groupChip = { label: String -> hasText(label) and hasClickAction() and !isHeading() }
        scrollFieldServiceTo(groupChip("South group"))
        composeRule.onNode(groupChip("South group")).performScrollTo().performClick()
        scrollFieldServiceTo(hasText("Monthly summary (S-1) \u2014 South group"))
        composeRule.onNodeWithText("2 late reports from earlier months also count in this S-1.").assertDoesNotExist()
        scrollFieldServiceTo(hasText("Sipho South"))
        composeRule.onNode(hasText("Sipho South")).assertIsDisplayed()
        assertNotInFieldServiceList(isHeading() and hasText("North group"))
        assertNotInFieldServiceList(hasText("Lerato North"))
        // "All groups" brings every group back.
        scrollFieldServiceTo(groupChip("All groups (2)"))
        composeRule.onNode(groupChip("All groups (2)")).performScrollTo().performClick()
        // What WordPress says about the whole congregation's S-1 stands under its card.
        scrollFieldServiceTo(hasText("2 late reports from earlier months also count in this S-1."))
        scrollFieldServiceTo(hasText("Lerato North"))
        composeRule.onNode(hasText("Lerato North")).assertIsDisplayed()
        scrollFieldServiceTo(hasText("Sipho South"))
        composeRule.onNode(hasText("Sipho South")).assertIsDisplayed()

        // January, which My report does not list: nothing else on the page changes their report
        // then, so the row is changed like any other, with no line, and Save sends it.
        shown.value = march.copy(month = 1, reports = march.reports.map { it.copy(month = 1) })
        scrollFieldServiceTo(hasTestTag(fieldServiceReportCardTag("parent")))
        composeRule.onNodeWithText(FIELD_SERVICE_OWN_ROW_NOTE).assertDoesNotExist()
        composeRule.onAllNodes(isToggleable() and isEnabled() and inOwnCard).assertCountEquals(2)
        composeRule.onNode(ownMinistry).performScrollTo().performClick()
        composeRule.waitForIdle()
        assertTrue(unsaved)
        scrollFieldServiceTo(hasTestTag(FIELD_SERVICE_SAVE_TAG))
        composeRule.onNodeWithTag(FIELD_SERVICE_SAVE_TAG).performClick()
        composeRule.runOnIdle { assertEquals(listOf("parent"), saved.single().map { it.participantId }) }
    }

    @Test
    fun fieldService_adminWaitsForTheMonthWordPressNames() {
        val shown = mutableStateOf<FieldServiceMonth?>(null)
        val loading = mutableStateOf(true)
        // Opened from "Reports missing" on the Overview.
        val showMissing = mutableStateOf(true)
        var picked: Pair<Int, Int>? = null
        var unsaved = false
        setContentWithFontScale(2f) {
            CongregationAssistantTheme(darkTheme = false) {
                FieldServiceScreen(
                    month = shown.value,
                    year = shown.value?.year ?: 0,
                    monthValue = shown.value?.month ?: 0,
                    loading = loading.value,
                    saving = false,
                    canWrite = true,
                    onRefresh = {},
                    onSelectPeriod = { year, month -> picked = month to year },
                    onSave = {},
                    showGroupReports = true,
                    // The congregation's date: March is the latest month due.
                    today = LocalDate.of(2030, 4, 17),
                    onUnsavedChange = { unsaved = it },
                    showMissing = showMissing.value,
                    onMissingShown = { showMissing.value = false },
                )
            }
        }

        // Until WordPress names the month the page opens on, the heading says so and the arrows wait.
        composeRule.onNodeWithText(LATEST_DUE_MONTH_LABEL).assertIsDisplayed()
        composeRule.onNodeWithContentDescription("Previous month, February 2030").assertIsNotEnabled()
        composeRule.onNodeWithContentDescription("Next month, April 2030").assertIsNotEnabled()
        composeRule.onNodeWithText("Loading the month's reports…").assertIsDisplayed()

        // If WordPress cannot name it, the arrows still reach the months around the latest one due.
        loading.value = false
        composeRule.onNodeWithText("Reports unavailable").assertIsDisplayed()
        composeRule.onNodeWithContentDescription("Next month, April 2030")
            .assertIsEnabled()
            .performClick()
        assertEquals(4 to 2030, picked)

        // WordPress names March: the page opens on it, and April is one tap away.
        picked = null
        shown.value = FieldServiceMonth(
            month = 3,
            year = 2030,
            reports = listOf(
                fieldServiceReport("reported", "Ayanda North", groupId = 7).copy(id = "r-1", ministry = true),
                fieldServiceReport("neighbour", "Lerato North", groupId = 7),
            ),
            groups = listOf(TerritoryGroup(7, "North group")),
            ownGroupId = 7,
        )
        composeRule.onNodeWithText("March 2030").assertIsDisplayed()
        // Asked for whose reports are missing, it shows those as the month comes, the filter in view.
        composeRule.onNode(hasText("Missing (1)") and hasClickAction()).assertIsSelected().assertIsDisplayed()
        composeRule.runOnIdle { assertFalse("Shown once, the filter is the person's own", showMissing.value) }
        assertNotInFieldServiceList(hasText("Ayanda North"))
        scrollFieldServiceTo(hasText("All (2)"))
        composeRule.onNode(hasText("All (2)") and hasClickAction()).performClick().assertIsSelected()
        scrollFieldServiceTo(hasText("Ayanda North"))
        scrollFieldServiceTo(hasText("Missing (1)"))
        composeRule.onNode(hasText("Missing (1)") and hasClickAction()).performClick()
        scrollFieldServiceTo(hasText("March 2030"))
        composeRule.onNodeWithText(LATEST_DUE_MONTH_LABEL).assertDoesNotExist()
        composeRule.onNodeWithContentDescription("Previous month, February 2030").assertIsEnabled()
        composeRule.onNodeWithContentDescription("Next month, April 2030")
            .assertIsEnabled()
            .performClick()
        assertEquals(4 to 2030, picked)

        // Typing in a report tells the app, so a reload keeps March until it is saved.
        assertFalse(unsaved)
        scrollFieldServiceTo(hasText("Shared in the ministry"))
        composeRule.onAllNodesWithText("Shared in the ministry").onFirst().performClick()
        composeRule.waitForIdle()
        assertTrue(unsaved)
    }

    @Test
    fun territoryPortfolio_offlineMapsAreOptionalAndSavedCopiesListWhenOffline() {
        val card = TerritoryCardSummary(
            territoryId = "territory-12",
            number = 12,
            locality = "Riverside North",
            allocationType = "service_group",
            allocationPurpose = "field_service",
            responsibleLabel = "North Group",
            assignedDate = "2030-01-07",
            estimatedCompletionDate = null,
            hasPreview = true,
        )
        val portfolio = mutableStateOf<TerritoryPortfolio?>(
            TerritoryPortfolio(
                contractVersion = 1,
                congregationName = "Riverside North Congregation",
                accessMode = TerritoryAccessMode.ALLOCATED,
                cards = listOf(card),
            ),
        )
        val savedCards = mutableStateOf(emptyList<OfflineTerritoryCard>())
        var saves = 0
        var opened: String? = null
        setContentWithFontScale(2f) {
            CongregationAssistantTheme(darkTheme = false) {
                TerritoriesScreen(
                    portfolio = portfolio.value,
                    detailState = null,
                    loading = false,
                    onRefresh = {},
                    onOpenCard = { opened = it },
                    onCloseCard = {},
                    offlineCards = savedCards.value,
                    offlineMaps = OfflineMapsUiState(savedCount = savedCards.value.size),
                    onSaveOffline = { saves += 1 },
                )
            }
        }

        // Nothing is saved until the person asks for it.
        val save = composeRule.onNode(hasText("Save maps offline") and hasClickAction())
        save.performScrollTo().assertIsDisplayed()
        composeRule.runOnIdle { assertEquals(0, saves) }
        save.performClick()
        composeRule.runOnIdle { assertEquals(1, saves) }

        // Offline, the card list can't load, so the saved copies are listed instead.
        composeRule.runOnUiThread {
            savedCards.value = listOf(
                OfflineTerritoryCard(
                    detail = TerritoryCardDetail(
                        territoryId = card.territoryId,
                        number = card.number,
                        locality = card.locality,
                        allocationType = card.allocationType,
                        allocationPurpose = card.allocationPurpose,
                        responsibleLabel = card.responsibleLabel,
                        assignedDate = card.assignedDate,
                        estimatedCompletionDate = null,
                        mapCard = TerritoryMapCardReference(
                            revision = "a".repeat(64),
                            byteSize = 10,
                            width = 1_600,
                            height = 800,
                            capturedAt = "2030-01-07 10:30:00",
                        ),
                        highlightedRoads = emptyList(),
                    ),
                    savedAt = "2030-01-08 09:00:00",
                ),
            )
            portfolio.value = null
        }
        composeRule.onNodeWithText("Showing maps saved on this phone").assertIsDisplayed()
        composeRule.onNodeWithTag(TERRITORY_OFFLINE_STATUS_TAG)
            .assertTextEquals("1 map saved for offline use")
        composeRule.onNode(hasText("#12 · Riverside North") and hasClickAction())
            .performScrollTo()
            .performClick()
        composeRule.runOnIdle { assertEquals("territory-12", opened) }
    }

    @Test
    fun territoryPortfolio_emptyAllocatedStateExplainsTheCurrentScope() {
        setContentWithFontScale(2f) {
            CongregationAssistantTheme(darkTheme = false) {
                TerritoriesScreen(
                    portfolio = TerritoryPortfolio(
                        contractVersion = 1,
                        congregationName = "Riverside North Congregation",
                        accessMode = TerritoryAccessMode.ALLOCATED,
                        cards = emptyList(),
                    ),
                    detailState = null,
                    loading = false,
                    onRefresh = {},
                    onOpenCard = {},
                    onCloseCard = {},
                )
            }
        }

        composeRule.onNodeWithText("No territory cards available").assertIsDisplayed()
        composeRule.onNodeWithText(
            "No active territory cards are currently allocated to your group.",
        ).assertIsDisplayed()
    }

    @Test
    fun territoryOpening_errorKeepsAReadableWayBack() {
        var backedOut = false
        setContentWithFontScale(2f) {
            CongregationAssistantTheme(darkTheme = true) {
                TerritoriesScreen(
                    portfolio = null,
                    detailState = TerritoryDetailUiState(
                        territoryId = "territory-12",
                        loading = false,
                        error = "This card is no longer allocated to this account.",
                    ),
                    loading = false,
                    onRefresh = {},
                    onOpenCard = {},
                    onCloseCard = { backedOut = true },
                )
            }
        }

        composeRule.onNodeWithText("Card unavailable").assertIsDisplayed()
        composeRule.onNodeWithText("This card is no longer allocated to this account.")
            .assertIsDisplayed()
        val back = composeRule.onNodeWithText("Back to territory cards")
            .assertIsDisplayed()
        val backBounds = back.getUnclippedBoundsInRoot()
        assertTrue(backBounds.bottom - backBounds.top >= 48.dp)
        back.performClick()
        composeRule.runOnIdle { assertTrue(backedOut) }
    }

    @Test
    fun territoryDetail_systemBackReturnsToTheCardList() {
        var backedOut = false
        setContentWithFontScale(2f) {
            CongregationAssistantTheme(darkTheme = false) {
                TerritoriesScreen(
                    portfolio = null,
                    detailState = TerritoryDetailUiState(
                        territoryId = "territory-12",
                        loading = true,
                    ),
                    loading = false,
                    onRefresh = {},
                    onOpenCard = {},
                    onCloseCard = { backedOut = true },
                )
            }
        }

        composeRule.activityRule.scenario.onActivity { activity ->
            activity.onBackPressedDispatcher.onBackPressed()
        }
        composeRule.runOnIdle { assertTrue(backedOut) }
    }

    @Test
    fun swapDialog_largeTextKeepsActionsReachableAndExposesSelection() {
        val target = SwapTarget(
            kind = SwapKind.MEETING,
            key = "meeting:assignment-1",
            title = "Living as Christians",
            role = "student",
            currentParticipantId = "participant-current",
            currentDisplayName = "Current Participant",
            allowClear = true,
            allowChange = true,
            // A duty that is for both of the week's meetings says so before it is saved.
            alsoChanges = "Also changes the Sunday meeting",
        )
        val candidates = buildList {
            add(
                Candidate(
                    id = "participant-conflict",
                    displayName = "Jordan Example",
                    workedPreviousWeek = false,
                    groupId = null,
                    sameWeekConflict = true,
                    sameWeekConflictToken = "b".repeat(64),
                    onSupportRoster = true,
                ),
            )
            repeat(14) { index ->
                add(
                    Candidate(
                        id = "participant-$index",
                        displayName = "Eligible Participant ${index + 1}",
                        workedPreviousWeek = index % 3 == 0,
                        groupId = null,
                    ),
                )
            }
        }
        val swapState = mutableStateOf(
            SwapUiState(target = target, candidates = candidates, loading = false),
        )
        val saved = mutableListOf<String?>()
        var dismissed = 0
        val sideways = mutableStateOf(false)

        // The dialog scrolls past its title while a keyboard is open, also one left by the test before.
        closeKeyboardLeftOpen()
        setContentWithFontScale(2f) {
            CongregationAssistantTheme(darkTheme = true) {
                SwapCandidateDialog(
                    state = swapState.value,
                    onDismiss = { dismissed += 1 },
                    onRetryCandidates = {},
                    onSave = { saved += it },
                    low = sideways.value,
                )
            }
        }

        composeRule.onNode(hasText("Replace: Living as Christians") and isHeading()).assertIsDisplayed()
        composeRule.onNodeWithText("Currently assigned: Current Participant").performScrollTo().assertIsDisplayed()
        composeRule.onNodeWithText("Clear assignment").assertIsDisplayed()
        composeRule.onNodeWithText("Cancel").assertIsDisplayed()

        val conflictMatcher =
            hasContentDescription("Jordan Example", substring = true) and hasClickAction()
        composeRule.onNode(hasScrollAction()).performScrollToNode(conflictMatcher)
        val conflictChoice = composeRule.onNode(conflictMatcher)
        conflictChoice.assertIsDisplayed().assertIsNotSelected().assertContentDescriptionEquals(
            "Jordan Example, already has an assignment this week, review required, on the support roster this Sunday",
        )
        conflictChoice.performClick().assertIsSelected()
        composeRule.onNodeWithText("Selected: Jordan Example").assertIsDisplayed()

        composeRule.onNodeWithText("Review change").assertIsDisplayed().performClick()
        composeRule.onNode(
            hasText("This person already has an assignment this week.", substring = true) and
                hasText("\n\nAlso changes the Sunday meeting.\n\n", substring = true),
        ).performScrollTo().assertIsDisplayed()
        composeRule.onNode(hasText("Review: Living as Christians") and isHeading()).assertExists()
        composeRule.onNodeWithText("Replace Current Participant with Jordan Example?", substring = true).assertExists()
        composeRule.onNodeWithText("Save change").assertIsDisplayed()
        composeRule.onNodeWithText("Go back").assertIsDisplayed().performClick()

        // Clearing it empties the other meeting's too.
        composeRule.onNodeWithText("Clear assignment").performClick()
        composeRule.onNode(hasText("Clear: Living as Christians") and isHeading()).assertIsDisplayed()
        composeRule.onNode(
            hasText("The slot will be left empty.\n\nAlso changes the Sunday meeting.", substring = true),
        ).performScrollTo().assertIsDisplayed()
        // In a low window as many buttons are beside each other as fit, in both steps: under each
        // other they left no room for the question. No label breaks inside a word for it.
        fun assertButtonsWhole(vararg labels: String) {
            val bounds = labels.map { label ->
                // The question is a dialog over the first one, which has a "Clear assignment" of its own.
                val layouts = mutableListOf<TextLayoutResult>()
                composeRule.onAllNodes(hasText(label) and !hasClickAction(), useUnmergedTree = true).onLast()
                    .performSemanticsAction(SemanticsActions.GetTextLayoutResult) { assertTrue(it(layouts)) }
                val text = layouts.single()
                (1 until text.lineCount).forEach { line ->
                    assertEquals("$label breaks at a space", ' ', label[text.getLineStart(line) - 1])
                }
                composeRule.onAllNodes(hasText(label) and hasClickAction()).onLast().assertIsDisplayed().getUnclippedBoundsInRoot()
            }
            bounds.zipWithNext().forEach { (one, next) ->
                assertTrue("${labels.toList()} do not overlap", one.right <= next.left || one.bottom <= next.top)
            }
        }
        sideways.value = true
        composeRule.onNode(hasText("Clear: Living as Christians") and isHeading()).assertIsDisplayed()
        composeRule.onNodeWithText("The slot will be left empty.", substring = true).assertIsDisplayed()
        assertButtonsWhole("Clear assignment", "Go back")
        composeRule.onNodeWithText("Go back").performClick()
        assertButtonsWhole("Clear assignment", "Review change", "Cancel")
        sideways.value = false
        composeRule.onNode(hasScrollAction()).performScrollToNode(conflictMatcher)
        conflictChoice.performClick()
        composeRule.onNodeWithText("Review change").performClick()

        val saveError = "The assignment changed on another device. Reload and try again."
        composeRule.runOnUiThread {
            swapState.value = swapState.value.copy(error = saveError)
        }
        composeRule.waitForIdle()
        composeRule.onNodeWithText("Save change").assertDoesNotExist()
        composeRule.onNodeWithText(saveError).performScrollTo().assertIsDisplayed()

        // Nobody has it yet: a name is chosen, not a replacement, and there is nobody to clear.
        composeRule.runOnUiThread {
            swapState.value = SwapUiState(
                target = target.copy(
                    key = "support:week-1:hallAttendant:empty",
                    title = "Hall attendant",
                    currentParticipantId = null,
                    currentDisplayName = null,
                    allowClear = false,
                    alsoChanges = FILLS_BOTH_MEETINGS,
                ),
                candidates = candidates,
                loading = false,
            )
        }
        composeRule.waitForIdle()
        // The list is still scrolled to the name chosen above, so its first rows may not exist yet: the
        // list itself is scrolled to each of them. (In the app every slot opens a dialog of its own.)
        listOf(
            hasText("Choose: Hall attendant") and isHeading(),
            hasText("Currently assigned: Nobody yet"),
            hasText("Fills both meetings"),
            hasText("Choose a name") and isHeading(),
        ).forEach { words ->
            composeRule.onNode(hasScrollAction()).performScrollToNode(words)
            composeRule.onNode(words).assertIsDisplayed()
        }
        composeRule.onNodeWithText("Clear assignment").assertDoesNotExist()

        // Nobody new can be chosen for a role that is no longer used: only the question is there.
        composeRule.runOnUiThread {
            swapState.value = SwapUiState(
                target = target.copy(key = "support:off", allowChange = false, alsoChanges = null),
                loading = false,
            )
        }
        composeRule.waitForIdle()
        composeRule.onNode(hasText("Clear: Living as Christians") and isHeading()).assertIsDisplayed()
        composeRule.onNodeWithText("Review change").assertDoesNotExist()
        val question = composeRule.onNodeWithText("Current Participant will be removed.", substring = true).getUnclippedBoundsInRoot()
        val gap = composeRule.onNode(hasText("Clear assignment") and hasClickAction()).getUnclippedBoundsInRoot().top - question.bottom
        assertTrue("The dialog is as tall as its words, with no empty space above the buttons: $gap", gap <= 40.dp)
        composeRule.onNodeWithText("Clear assignment").assertIsDisplayed().performClick()
        composeRule.runOnIdle { assertEquals(listOf<String?>(null), saved) }
        composeRule.runOnUiThread { swapState.value = swapState.value.copy(error = saveError) }
        composeRule.onNodeWithText(saveError).performScrollTo().assertIsDisplayed()
        composeRule.onNodeWithText("Cancel").performClick()
        composeRule.runOnIdle { assertEquals(1, dismissed) }
    }

    @Test
    fun swapDialog_candidateLoadErrorOffersOneClearRetryState() {
        var retries = 0
        val target = SwapTarget(
            kind = SwapKind.MEETING,
            key = "meeting:load-error",
            title = "Living as Christians",
            role = "assistant",
            currentParticipantId = "participant-current",
            currentDisplayName = "Current Participant",
            allowClear = false,
            allowChange = true,
        )
        setContentWithFontScale(2f) {
            CongregationAssistantTheme(darkTheme = true) {
                SwapCandidateDialog(
                    state = SwapUiState(
                        target = target,
                        candidates = emptyList(),
                        loading = false,
                        error = "Could not reach the congregation server.",
                    ),
                    onDismiss = {},
                    onRetryCandidates = { retries += 1 },
                    onSave = {},
                )
            }
        }

        composeRule.onNodeWithText("Couldn’t complete the change")
            .performScrollTo()
            .assertIsDisplayed()
        composeRule.onNodeWithText("No replacements found").assertDoesNotExist()
        // A lazy row exists only once scrolled near; on a small phone at double
        // text size the retry button starts below the fold.
        composeRule.onNode(hasScrollAction()).performScrollToNode(hasText("Try loading names again"))
        composeRule.onNodeWithText("Try loading names again")
            .assertIsDisplayed()
            .performClick()
        composeRule.runOnIdle { assertEquals(1, retries) }
    }

    @Test
    fun swapCandidateChoices_largeTextKeepControlsAlignedAcrossMixedContent() {
        val longConflictName =
            "Alexandria Example-With-A-Very-Long-Display-Name"
        val candidates = listOf(
            Candidate(
                id = "participant-conflict",
                displayName = longConflictName,
                workedPreviousWeek = false,
                groupId = null,
                sameWeekConflict = true,
                sameWeekConflictToken = "c".repeat(64),
            ),
            Candidate(
                id = "participant-plain",
                displayName = "Pat Example",
                workedPreviousWeek = false,
                groupId = null,
            ),
            Candidate(
                id = "participant-previous",
                displayName = "Morgan Example",
                workedPreviousWeek = true,
                groupId = null,
            ),
            Candidate(
                id = "participant-current",
                displayName = "Current Person",
                workedPreviousWeek = false,
                groupId = null,
            ),
        )
        val selected = mutableStateOf<String?>(null)
        var renderedNameLineHeight = 0.dp

        setContentWithFontScale(2f) {
            CongregationAssistantTheme(darkTheme = false) {
                val nameLineHeight = with(LocalDensity.current) {
                    MaterialTheme.typography.bodyLarge.lineHeight.toDp()
                }
                SideEffect { renderedNameLineHeight = nameLineHeight }
                Column(
                    // Loosened first: the activity stretches what it holds to the whole screen.
                    modifier = Modifier.wrapContentWidth(Alignment.Start).width(320.dp),
                    verticalArrangement = Arrangement.spacedBy(12.dp),
                ) {
                    candidates.forEach { candidate ->
                        SwapCandidateChoice(
                            candidate = candidate,
                            isCurrent = candidate.id == "participant-current",
                            isSelected = selected.value == candidate.id,
                            saving = false,
                            onSelect = { selected.value = candidate.id },
                        )
                    }
                }
            }
        }

        val candidateDescriptions = listOf(
            "$longConflictName, already has an assignment this week, review required",
            "Pat Example",
            "Morgan Example, had an assignment last week",
            "Current Person, current assignment",
        )
        val cards = candidateDescriptions.map(composeRule::onNodeWithContentDescription)
        val controls = composeRule.onAllNodesWithTag(
            SWAP_CANDIDATE_CONTROL_ANCHOR_TAG,
            useUnmergedTree = true,
        )
        val nameTexts = composeRule.onAllNodesWithTag(
            SWAP_CANDIDATE_NAME_TEXT_TAG,
            useUnmergedTree = true,
        )
        controls.assertCountEquals(candidates.size)
        nameTexts.assertCountEquals(candidates.size)

        val controlTopOffsets = candidates.indices.map { index ->
            val cardBounds = cards[index].getUnclippedBoundsInRoot()
            val controlBounds = controls[index].getUnclippedBoundsInRoot()
            val nameTextBounds = nameTexts[index].getUnclippedBoundsInRoot()
            assertTrue(
                "Every candidate card must retain at least a 72dp touch target",
                cardBounds.bottom - cardBounds.top >= 72.dp,
            )
            val controlCenter = (controlBounds.top + controlBounds.bottom) / 2f
            val firstNameLineCenter = nameTextBounds.top + renderedNameLineHeight / 2f
            val centerDelta = abs((controlCenter - firstNameLineCenter).value)
            assertTrue(
                "The control must align within 3dp of the first 200%-scale name line; " +
                    "control=$controlCenter, nameLine=$firstNameLineCenter, delta=${centerDelta}dp",
                centerDelta <= 3f,
            )
            controlBounds.top - cardBounds.top
        }
        val controlOffsetValues = controlTopOffsets.map { it.value }
        val controlOffsetSpread =
            requireNotNull(controlOffsetValues.maxOrNull()) -
                requireNotNull(controlOffsetValues.minOrNull())
        assertTrue(
            "Warnings and wrapped names must keep control offsets within 1dp; " +
                "offsets=$controlTopOffsets, spread=${controlOffsetSpread}dp",
            controlOffsetSpread <= 1f,
        )
        assertTrue(
            "The fixture must exercise genuinely different card heights",
            cards[0].getUnclippedBoundsInRoot().let { it.bottom - it.top } >
                cards[1].getUnclippedBoundsInRoot().let { it.bottom - it.top },
        )

        composeRule.onNode(
            hasContentDescription(longConflictName, substring = true) and hasClickAction(),
        ).performClick().assertIsSelected()
        composeRule.onNodeWithContentDescription(
            "Current Person, current assignment",
        ).assertIsNotEnabled()
    }

    @Test
    fun swapCandidateChoices_wrappedDefaultTextAlignsFirstNameLine() {
        val wrappedName = "A Very Long Candidate Name That Must Wrap"
        val candidates = listOf(
            Candidate(
                id = "participant-plain",
                displayName = "Pat Example",
                workedPreviousWeek = false,
                groupId = null,
            ),
            Candidate(
                id = "participant-wrapped",
                displayName = wrappedName,
                workedPreviousWeek = false,
                groupId = null,
            ),
        )
        var renderedNameLineHeight = 0.dp

        setContentWithFontScale(1f) {
            CongregationAssistantTheme(darkTheme = true) {
                val nameLineHeight = with(LocalDensity.current) {
                    MaterialTheme.typography.bodyLarge.lineHeight.toDp()
                }
                SideEffect { renderedNameLineHeight = nameLineHeight }
                Column(
                    // Loosened first: the activity stretches what it holds to the whole screen.
                    modifier = Modifier.wrapContentWidth(Alignment.Start).width(240.dp),
                    verticalArrangement = Arrangement.spacedBy(12.dp),
                ) {
                    candidates.forEach { candidate ->
                        SwapCandidateChoice(
                            candidate = candidate,
                            isCurrent = false,
                            isSelected = false,
                            saving = false,
                            onSelect = {},
                        )
                    }
                }
            }
        }

        val controls = composeRule.onAllNodesWithTag(
            SWAP_CANDIDATE_CONTROL_ANCHOR_TAG,
            useUnmergedTree = true,
        )
        val nameTexts = composeRule.onAllNodesWithTag(
            SWAP_CANDIDATE_NAME_TEXT_TAG,
            useUnmergedTree = true,
        )
        controls.assertCountEquals(candidates.size)
        nameTexts.assertCountEquals(candidates.size)
        val plainTextBounds = nameTexts[0].getUnclippedBoundsInRoot()
        val wrappedTextBounds = nameTexts[1].getUnclippedBoundsInRoot()
        assertTrue(
            "The fixture must wrap the longer candidate name",
            wrappedTextBounds.bottom - wrappedTextBounds.top >
                plainTextBounds.bottom - plainTextBounds.top,
        )
        candidates.indices.forEach { index ->
            val controlBounds = controls[index].getUnclippedBoundsInRoot()
            val nameTextBounds = nameTexts[index].getUnclippedBoundsInRoot()
            val controlCenter = (controlBounds.top + controlBounds.bottom) / 2f
            val firstNameLineCenter = nameTextBounds.top + renderedNameLineHeight / 2f
            val centerDelta = abs((controlCenter - firstNameLineCenter).value)
            assertTrue(
                "The control must align within 3dp of the first default-scale name line; " +
                    "control=$controlCenter, nameLine=$firstNameLineCenter, delta=${centerDelta}dp",
                centerDelta <= 3f,
            )
        }
    }

    @Test
    fun administratorSchedule_readOnlyUntilEditModeThenOffersHistory() {
        val schedule = administratorSchedule()
        val currentWeek = currentScheduleWeekStart(
            schedule = schedule,
            deviceToday = LocalDate.parse("2040-06-03"),
        )
        val editMode = mutableStateOf(false)
        val openedHistory = mutableListOf<ScheduleHistoryTarget>()
        setContentWithFontScale(2f) {
            CongregationAssistantTheme(darkTheme = false) {
                ScheduleScreen(
                    schedule = schedule,
                    loading = false,
                    scopes = listOf("schedule:swap"),
                    selectedWeekStart = currentWeek,
                    currentWeekStart = currentWeek,
                    showAllWeeks = false,
                    onRefresh = {},
                    onChangeAssignment = { _, _ -> },
                    onChangeServiceAssignment = {},
                    onChangePublicTalkAssignment = { _, _ -> },
                    editMode = editMode.value,
                    onEditModeChange = { editMode.value = it },
                    onOpenHistory = { openedHistory += it },
                )
            }
        }

        // Read-only by default: people are listed but cannot be tapped to change.
        composeRule.onNode(hasScrollAction()).performScrollToNode(hasText("Alex Example"))
        composeRule.onNode(hasText("Alex Example") and hasClickAction()).assertDoesNotExist()
        composeRule.onNode(hasText("Change history")).assertDoesNotExist()

        val toggle = composeRule.onNode(hasText("Edit mode") and hasClickAction())
        toggle.performScrollTo().assertIsDisplayed()
        val toggleBounds = toggle.getUnclippedBoundsInRoot()
        assertTrue(
            "The edit mode switch must keep a large touch target",
            toggleBounds.bottom - toggleBounds.top >= 48.dp,
        )
        toggle.performClick()
        composeRule.runOnIdle { assertTrue(editMode.value) }
        composeRule.onNode(hasText("Alex Example") and hasClickAction()).assertExists()

        composeRule.onNodeWithText("Change history")
            .performScrollTo()
            .assertIsDisplayed()
            .performClick()
        composeRule.runOnIdle {
            assertEquals(listOf(ScheduleHistoryKind.MEETING_WEEK), openedHistory.map { it.kind })
        }
    }

    @Test
    fun scheduleHistory_largeTextConfirmsBeforeRestoringAVersion() {
        val restored = mutableListOf<String>()
        setContentWithFontScale(2f) {
            CongregationAssistantTheme(darkTheme = true) {
                ScheduleHistoryDialog(
                    state = ScheduleHistoryUiState(
                        target = ScheduleHistoryTarget(
                            kind = ScheduleHistoryKind.MEETING_WEEK,
                            title = "Midweek meeting · week of 5 Oct",
                            weekId = "week-1",
                        ),
                        loading = false,
                        history = ScheduleRevisionHistory(
                            stateToken = "a".repeat(64),
                            revisions = listOf(
                                ScheduleRevision(
                                    id = "rev-new",
                                    action = "before_reassign",
                                    actorName = "Josh Example",
                                    createdAt = "2026-10-08 16:30:00",
                                    assignmentCount = 3,
                                    restorable = true,
                                ),
                                ScheduleRevision(
                                    id = "rev-old",
                                    action = "before_assign",
                                    actorName = "Sam Example",
                                    createdAt = "2026-10-01 08:00:00",
                                    assignmentCount = 2,
                                    restorable = false,
                                ),
                            ),
                        ),
                    ),
                    onDismiss = {},
                    onRetry = {},
                    onRestore = { restored += it },
                )
            }
        }

        composeRule.onNodeWithText("Before an assignment was changed").assertIsDisplayed()
        composeRule.onNodeWithText("Before a person was assigned").performScrollTo().assertIsDisplayed()
        composeRule.onNodeWithText(
            "Can’t be restored: the schedule layout has changed since.",
        ).performScrollTo().assertIsDisplayed()
        composeRule.onAllNodes(hasText("Restore this version") and hasClickAction()).assertCountEquals(1)

        composeRule.onNode(hasText("Restore this version") and hasClickAction())
            .performScrollTo()
            .performClick()
        composeRule.onNodeWithText("Restore this version?").assertIsDisplayed()
        composeRule.runOnIdle { assertEquals(emptyList<String>(), restored) }
        composeRule.onNode(hasText("Restore") and hasClickAction()).performClick()
        composeRule.runOnIdle { assertEquals(listOf("rev-new"), restored) }
    }

    @Test
    fun participantOverview_emptyStateSaysNothingComingUpOnce() {
        setContentWithFontScale(2f) {
            CongregationAssistantTheme(darkTheme = false) {
                AssignmentsScreen(
                    assignments = OwnAssignments(
                        from = "2040-06-01",
                        to = "2040-09-02",
                        assignments = emptyList(),
                        supportAssignments = emptyList(),
                        serviceAssignments = emptyList(),
                        publicTalkAssignments = emptyList(),
                    ),
                    loading = false,
                    onOpenReport = {},
                    schedule = null,
                    siteToday = LocalDate.parse("2040-06-03"),
                )
            }
        }

        composeRule.onNodeWithText("Nothing coming up").assertIsDisplayed()
        composeRule.onNodeWithText(EMPTY_OVERVIEW_DETAIL).assertIsDisplayed()
        composeRule.onNodeWithText("You have no upcoming assignments.").assertDoesNotExist()
    }

    @Test
    fun participantOverview_largeTextListsTheNextMeetingsWhenNothingIsAssigned() {
        val opened = mutableListOf<LocalDate>()
        // What each row opens the schedule at; null opens the week at its top.
        val openedAt = mutableListOf<String?>()
        val nothingAssigned = participantAssignments().copy(
            assignments = emptyList(),
            supportAssignments = emptyList(),
            serviceAssignments = emptyList(),
            publicTalkAssignments = emptyList(),
        )
        val assignments = mutableStateOf(nothingAssigned)
        val schedule = participantSchedule()
        // The assignments were fetched on Tuesday; the site's own date can move on without them.
        val fetchedOn = LocalDate.parse("2030-01-08")
        val siteToday = mutableStateOf(fetchedOn)
        setContentWithFontScale(2f) {
            CongregationAssistantTheme(darkTheme = false) {
                AssignmentsScreen(
                    assignments = assignments.value,
                    loading = false,
                    nextPublicTalk = nextPublicTalk(schedule, siteToday.value),
                    onOpenSchedule = { date, focus ->
                        opened += date
                        openedAt += focus
                    },
                    hallDuties = hallPlan(ownGroupId = 1),
                    schedule = schedule,
                    siteToday = siteToday.value,
                )
            }
        }

        // No part, but their group cleans the hall this week: the header says that, and never "Nothing coming up".
        composeRule.onNode(hasText("Coming up for you") and hasText("Hall cleaning") and hasText("Your group, this week"))
            .assertIsDisplayed()
        composeRule.onNodeWithText("Nothing coming up").assertDoesNotExist()
        composeRule.onNodeWithText(EMPTY_OVERVIEW_DETAIL).assertDoesNotExist()

        // The midweek meeting from the schedule the phone already holds, with its own label
        // and the schedule's notes: this week's was moved for a circuit overseer visit.
        val list = composeRule.onNode(hasScrollAction())
        list.performScrollToNode(hasTestTag(NEXT_MIDWEEK_MEETING_TAG))
        val midweek = composeRule.onNodeWithTag(NEXT_MIDWEEK_MEETING_TAG)
        midweek.assertIsDisplayed()
        composeRule.onNode(
            hasTestTag(NEXT_MIDWEEK_MEETING_TAG) and hasText("Thursday meeting") and
                hasText("Bible reading: Matthew 1–3") and hasText("Moved from 10 January") and
                hasText("Circuit overseer visit"),
        ).assertExists()
        assertEquals(
            OPEN_WEEK_SCHEDULE_LABEL,
            midweek.fetchSemanticsNode().config[SemanticsActions.OnClick].label,
        )
        midweek.performClick()
        composeRule.runOnIdle {
            assertEquals(listOf(LocalDate.parse("2030-01-09")), opened)
            // At that whole meeting.
            assertEquals(listOf<String?>("week:week-1"), openedAt)
        }

        // Then Sunday's public talk, which opens its own week at the talk.
        list.performScrollToNode(hasTestTag(NEXT_PUBLIC_TALK_TAG))
        composeRule.onNodeWithTag(NEXT_PUBLIC_TALK_TAG).assertIsDisplayed().performClick()
        composeRule.runOnIdle {
            assertEquals(LocalDate.parse("2030-01-13"), opened.last())
            assertEquals("talk:talk-sunday", openedAt.last())
        }

        // And one large button through to the whole schedule, on this week.
        list.performScrollToNode(hasTestTag(OPEN_FULL_SCHEDULE_TAG))
        val fullSchedule = composeRule.onNodeWithTag(OPEN_FULL_SCHEDULE_TAG)
        fullSchedule.assertIsDisplayed().assertTextEquals(OPEN_FULL_SCHEDULE_LABEL)
        val bounds = fullSchedule.getUnclippedBoundsInRoot()
        assertTrue("The schedule button must be at least 48dp tall", bounds.bottom - bounds.top >= 48.dp)
        fullSchedule.performClick()
        composeRule.runOnIdle {
            assertEquals(fetchedOn, opened.last())
            // Nothing in particular: the week at its top.
            assertNull(openedAt.last())
        }

        // By Thursday Wednesday's meeting is over, though the assignments are still the copy
        // fetched on Tuesday: the list and the button follow the site's date, as the talk does.
        siteToday.value = LocalDate.parse("2030-01-10")
        list.performScrollToNode(hasTestTag(NEXT_MIDWEEK_MEETING_TAG))
        composeRule.onNodeWithText("Bible reading: Matthew 4–6").assertIsDisplayed()
        composeRule.onNodeWithText("Bible reading: Matthew 1–3").assertDoesNotExist()
        list.performScrollToNode(hasTestTag(OPEN_FULL_SCHEDULE_TAG))
        composeRule.onNodeWithTag(OPEN_FULL_SCHEDULE_TAG).performClick()
        composeRule.runOnIdle { assertEquals(LocalDate.parse("2030-01-10"), opened.last()) }

        // Once something is assigned it leads the Overview, and that meeting is not in the list.
        siteToday.value = fetchedOn
        assignments.value = participantAssignments()
        val nextPart = hasText(NEXT_PART_HEADING) and hasText("Apply Yourself to Reading and Teaching") and
            hasText("Wednesday 9 January, tomorrow")
        list.performScrollToNode(nextPart)
        composeRule.onNode(nextPart).assertIsDisplayed()
        // In view, so the card of rows is there without it.
        list.performScrollToNode(hasTestTag(NEXT_PUBLIC_TALK_TAG))
        composeRule.onNodeWithTag(NEXT_PUBLIC_TALK_TAG).assertIsDisplayed()
        composeRule.onNodeWithTag(NEXT_MIDWEEK_MEETING_TAG).assertDoesNotExist()
    }

    @Test
    fun participantOverview_aNoticeIsAtTheTopUntilItWasRead() {
        var permissionRequests = 0
        var boardOpened = 0
        val promptDismissed = mutableStateOf(false)
        val openedHere = mutableStateOf(emptySet<String>())
        val visit = mutableIntStateOf(0)
        val notices = mutableStateOf(
            listOf(
                testMessage().copy(id = "m-1", title = "Parking at the hall", authorName = "Daniel Okafor"),
                testMessage().copy(id = "m-2", body = "Please bring your own chairs.", authorName = "Daniel Okafor"),
            ),
        )
        setContentWithFontScale(1f) {
            CongregationAssistantTheme(darkTheme = false) {
                key(visit.intValue) {
                    AssignmentsScreen(
                        assignments = OwnAssignments(
                            from = "2040-06-01",
                            to = "2040-09-02",
                            assignments = emptyList(),
                            supportAssignments = emptyList(),
                            serviceAssignments = emptyList(),
                            publicTalkAssignments = emptyList(),
                        ),
                        loading = false,
                        messages = notices.value,
                        openedNoticeIds = openedHere.value,
                        onOpenNotice = { openedHere.value = openedHere.value + it },
                        onSeeAllNotices = { boardOpened += 1 },
                        onAllowMessageNotifications = { permissionRequests += 1; Unit }.takeIf { !promptDismissed.value },
                        onDismissMessageNotificationPrompt = { promptDismissed.value = true },
                        schedule = null,
                        siteToday = LocalDate.parse("2040-06-03"),
                    )
                }
            }
        }

        // Under the header, by title and with its first words.
        val first = composeRule.onNodeWithTag(overviewNoticeTag("m-1")).assertIsDisplayed()
        composeRule.onNode(hasTestTag(overviewNoticeTag("m-1")) and hasText("Parking at the hall")).assertExists()
        composeRule.onNode(hasTestTag(overviewNoticeTag("m-2")) and hasText("Notice from Daniel Okafor") and hasText("Please bring your own chairs."))
            .assertExists()
        val header = composeRule.onNodeWithText(NEXT_PART_HEADING).assertIsDisplayed()
        assertTrue(
            "The header sits above the notices.",
            header.getUnclippedBoundsInRoot().bottom <= first.getUnclippedBoundsInRoot().top,
        )
        // Both are here, so the board has no others to see.
        composeRule.onNodeWithText("See all notices").assertDoesNotExist()

        // It opens where it stands, and closed again it keeps its place.
        val whole = composeRule.onNodeWithText("Meeting moved to 7 pm.\nBring a friend.")
        whole.assertDoesNotExist()
        first.performClick()
        whole.assertIsDisplayed()
        first.assert(hasStateDescription("Open"))
        composeRule.runOnIdle { assertEquals(setOf("m-1"), openedHere.value) }
        first.performClick()
        whole.assertDoesNotExist()
        first.assertIsDisplayed()

        // On the next visit only the unread and the pinned ones are there; the others are on the Notice board.
        composeRule.runOnIdle { visit.intValue += 1 }
        composeRule.onNodeWithTag(overviewNoticeTag("m-1")).assertDoesNotExist()
        composeRule.onNodeWithTag(overviewNoticeTag("m-2")).assertExists()
        composeRule.onNode(hasText("See all notices") and hasClickAction()).performScrollTo().assertHeightIsAtLeast(Dimens.minTouchTarget)
        composeRule.onNode(hasText("See all notices") and hasClickAction()).performClick()
        composeRule.runOnIdle { assertEquals(1, boardOpened) }
        composeRule.runOnIdle { notices.value = notices.value.map { if (it.id == "m-1") it.copy(isPinned = true) else it } }
        composeRule.onNodeWithTag(overviewNoticeTag("m-1")).assertExists()
        composeRule.onNode(hasTestTag(overviewNoticeTag("m-1")) and hasText("Pinned notice")).assertExists()
        composeRule.onNodeWithText("See all notices").assertDoesNotExist()
        // The pinned one stands open, on every visit, and a tap closes it for that one.
        whole.assertExists()
        first.assert(hasStateDescription("Open"))
        first.performScrollTo().performClick()
        whole.assertDoesNotExist()
        composeRule.runOnIdle { visit.intValue += 1 }
        whole.assertExists()
        // Corrected, it is new and amber until the person closes it or leaves; it is read by being shown.
        composeRule.runOnIdle { openedHere.value -= "m-1" }
        composeRule.onNode(hasTestTag(overviewNoticeTag("m-1")) and hasText("New notice · Pinned")).assertExists()
        composeRule.runOnIdle { assertTrue("m-1" in openedHere.value) }
        whole.assertExists()
        composeRule.runOnIdle { visit.intValue += 1 }
        composeRule.onNode(hasTestTag(overviewNoticeTag("m-1")) and hasText("Pinned notice")).assertExists()
        // One for the elders stays closed until somebody opens it: others may be looking.
        composeRule.runOnIdle { notices.value = notices.value.map { if (it.id == "m-1") it.copy(audienceType = "elders", audienceLabel = "Elders") else it } }
        whole.assertDoesNotExist()
        first.assert(hasStateDescription("Closed"))
        composeRule.runOnIdle { notices.value = notices.value.map { if (it.id == "m-1") it.copy(audienceType = "all") else it } }

        // Android still has to allow notifications, so the Overview offers it under the notices.
        composeRule.onNode(hasText("Allow notifications") and hasClickAction()).performScrollTo().performClick()
        composeRule.runOnIdle { assertEquals(1, permissionRequests) }
        composeRule.onNode(hasText("Not now") and hasClickAction()).performScrollTo().performClick()
        composeRule.onNodeWithTag(MESSAGE_NOTIFICATION_PROMPT_TAG).assertDoesNotExist()
    }

    @Test
    fun participantOverview_largeTextNotificationsOffCardOpensSettingsOrGoesAway() {
        var settingsOpened = 0
        val cardGone = mutableStateOf(false)
        setContentWithFontScale(2f) {
            CongregationAssistantTheme(darkTheme = false) {
                AssignmentsScreen(
                    assignments = OwnAssignments(
                        from = "2040-06-01",
                        to = "2040-09-02",
                        assignments = emptyList(),
                        supportAssignments = emptyList(),
                        serviceAssignments = emptyList(),
                        publicTalkAssignments = emptyList(),
                    ),
                    loading = false,
                    onOpenNotificationSettings = { settingsOpened += 1; Unit }.takeIf { !cardGone.value },
                    onDismissNotificationsOff = { cardGone.value = true },
                    schedule = null,
                    siteToday = LocalDate.parse("2040-06-03"),
                )
            }
        }

        // One heading, the reason, and two large actions; the buttons wrap when the text is large.
        composeRule.onNode(hasScrollAction()).performScrollToNode(hasText("Notifications are off"))
        composeRule.onNode(hasText("Notifications are off") and isHeading()).assertIsDisplayed()
        composeRule.onNodeWithText(notificationsOffText(remindersToo = true)).performScrollTo().assertIsDisplayed()
        composeRule.onNodeWithTag(NOTIFICATIONS_OFF_OPEN_SETTINGS_TAG)
            .performScrollTo()
            .assertIsDisplayed()
            .assertHeightIsAtLeast(Dimens.minTouchTarget)
            .performClick()
        composeRule.runOnIdle { assertEquals(1, settingsOpened) }
        composeRule.onNode(hasText("Not now") and hasClickAction())
            .performScrollTo()
            .assertHeightIsAtLeast(Dimens.minTouchTarget)
            .performClick()
        composeRule.onNodeWithTag(NOTIFICATIONS_OFF_CARD_TAG).assertDoesNotExist()
    }

    @Test
    fun connectedScreen_largeTextNotificationsOffCardLeavesTheScreenRoomAndKeepsItsButtonsReachable() {
        // A phone without an Overview (one with territory cards only) shows the
        // one-time card above its screens, here under a load error, at 200% text on a phone
        // as wide as a Pixel 4.
        var settingsOpened = 0
        val cardGone = mutableStateOf(false)
        composeRule.setContent {
            BoxWithConstraints {
                CompositionLocalProvider(
                    LocalDensity provides Density(constraints.maxWidth / PIXEL_4_WIDTH_DP, 2f),
                ) {
                    CongregationAssistantTheme(darkTheme = false) {
                        ConnectedScaffold(
                            topBar = {
                                ConnectedAppHeader(
                                    congregationName = "Riverside North Congregation",
                                    tab = AppTab.SETTINGS,
                                    onRefresh = {},
                                )
                            },
                            bottomBar = {
                                AppNavigationBar(
                                    tabs = listOf(AppTab.TERRITORIES, AppTab.SETTINGS),
                                    selectedTab = AppTab.SETTINGS,
                                    onSelect = {},
                                )
                            },
                        ) {
                            AboveScreen {
                                MessageBanner(
                                    message = "The schedule could not be loaded. Pull down to try again.",
                                    isError = true,
                                    onDismiss = {},
                                    modifier = Modifier.padding(horizontal = 16.dp, vertical = 8.dp),
                                )
                                if (!cardGone.value) {
                                    NotificationsOffCard(
                                        remindersToo = false,
                                        onOpenSettings = { settingsOpened += 1 },
                                        onDismiss = { cardGone.value = true },
                                        modifier = Modifier.padding(horizontal = 16.dp, vertical = 8.dp),
                                    )
                                }
                            }
                            Box(modifier = Modifier.weight(1f).fillMaxWidth().testTag(CONNECTED_SCREEN_TAG))
                        }
                    }
                }
            }
        }

        // The screen keeps at least half of the space between the bars; the banners scroll in the rest.
        val above = composeRule.onNodeWithTag(ABOVE_SCREEN_TAG).getUnclippedBoundsInRoot()
        val screen = composeRule.onNodeWithTag(CONNECTED_SCREEN_TAG).getUnclippedBoundsInRoot()
        val between = (above.bottom - above.top) + (screen.bottom - screen.top)
        assertTrue(
            "The screen must keep half of the space between the bars ($between); it has ${screen.bottom - screen.top}",
            // The two are laid out in whole pixels, so half of an odd number of them is a hair more than one has.
            screen.bottom - screen.top >= between / 2 - 0.5.dp,
        )
        // Both buttons can be scrolled to, above the bottom bar, and pressed.
        composeRule.onNodeWithTag(NOTIFICATIONS_OFF_OPEN_SETTINGS_TAG)
            .performScrollTo()
            .assertIsDisplayed()
            .assertHeightIsAtLeast(Dimens.minTouchTarget)
            .performClick()
        composeRule.runOnIdle { assertEquals(1, settingsOpened) }
        val notNow = composeRule.onNode(hasText("Not now") and hasClickAction()).performScrollTo()
        assertTrue(
            "\"Not now\" must sit above the screen, not under the bottom bar",
            notNow.getUnclippedBoundsInRoot().bottom <= screen.top + 1.dp,
        )
        notNow.assertIsDisplayed().assertHeightIsAtLeast(Dimens.minTouchTarget).performClick()
        composeRule.onNodeWithTag(NOTIFICATIONS_OFF_CARD_TAG).assertDoesNotExist()
        // Without the card the screen keeps its share; at this size the banner alone can still fill half.
        val screenAfter = composeRule.onNodeWithTag(CONNECTED_SCREEN_TAG).getUnclippedBoundsInRoot()
        assertTrue(screenAfter.bottom - screenAfter.top >= screen.bottom - screen.top)
    }

    @Test
    fun noticeBoard_largeTextAsksBeforePostingOrTurningOff() {
        val posted = mutableListOf<NoticeDraft>()
        val changed = mutableListOf<Pair<String, NoticeDraft>>()
        val turnedOff = mutableListOf<String>()
        val opened = mutableListOf<String>()
        val pinned = mutableListOf<Pair<String, Boolean>>()
        val sentCount = mutableIntStateOf(3)
        val waiting = NoticeFile("Programme.pdf", "application/pdf", ByteArray(2048))
        val file = NoticeAttachment("f-1", "Letter.pdf", "application/pdf", 2048L)
        val notice = mutableStateOf(testMessage().copy(title = "Accounts", attachments = listOf(file), revision = noticeRevision))
        setContentWithFontScale(2f) {
            CongregationAssistantTheme(darkTheme = false) {
                SendMessageScreen(
                    messages = postingBoard(notice.value),
                    writing = rememberNoticeForms(sentCount.intValue, listOf(notice.value), saving = false),
                    loading = false,
                    sending = false,
                    onRefresh = {},
                    onPost = { draft, _ -> posted += draft },
                    onChange = { id, draft -> changed += id to draft },
                    onSetPinned = { id, pin ->
                        pinned += id to pin
                        notice.value = notice.value.copy(isPinned = pin)
                    },
                    onTurnOff = { turnedOff += it },
                    files = listOf(waiting),
                    onAddFiles = { _, _, _ -> },
                    onDropFile = {},
                    onRemoveFile = { _, _ -> },
                    onOpenFile = { _, picked -> opened += picked.fileName },
                    openingFile = null,
                    openedNoticeIds = emptySet(),
                )
            }
        }
        fun dialogButton(text: String) = composeRule.onNode(hasText(text) and hasClickAction() and hasAnyAncestor(isDialog()))
        fun cardButton(label: String) {
            val button = hasContentDescription("$label: Accounts")
            composeRule.onNode(hasScrollAction()).performScrollToNode(button)
            composeRule.onNode(button).performClick()
        }

        composeRule.onNodeWithTag(MESSAGE_FIELD_TAG).performScrollTo().performTextInput("  Bring a friend on Sunday.  ")
        composeRule.onNodeWithTag(SEND_MESSAGE_BUTTON_TAG).performScrollTo().assertIsNotEnabled()
        composeRule.onNodeWithTag(NOTICE_TITLE_FIELD_TAG).performScrollTo().performTextInput("Sunday")
        // While the keyboard opens, the page moves, and a tap can land beside the button.
        Espresso.closeSoftKeyboard()
        composeRule.onNodeWithTag(SEND_MESSAGE_BUTTON_TAG).performScrollTo().assertIsEnabled().performClick()
        composeRule.onNodeWithText("Post this notice?").assertIsDisplayed()
        composeRule.onNode(hasText("Files: Programme.pdf", substring = true) and hasAnyAncestor(isDialog())).assertExists()
        dialogButton("Cancel").performClick()
        composeRule.runOnIdle { assertTrue("Cancel posts nothing.", posted.isEmpty()) }
        composeRule.onNodeWithTag(SEND_MESSAGE_BUTTON_TAG).performScrollTo().performClick()
        dialogButton("Post").performClick()
        composeRule.runOnIdle { assertEquals(listOf("Sunday" to "Bring a friend on Sunday."), posted.map { it.title to it.body }) }

        // A change keeps the end date, what was typed for the new notice waits, and a pin set
        // meanwhile is not undone by saving.
        cardButton("Edit")
        cardButton("Pin")
        composeRule.runOnIdle { assertEquals(listOf("m-1" to true), pinned) }
        composeRule.onNode(hasScrollAction()).performScrollToIndex(0)
        composeRule.onNode(hasText("Edit notice") and isHeading()).assertExists()
        composeRule.onNodeWithTag(SEND_MESSAGE_BUTTON_TAG).performScrollTo().performClick()
        dialogButton("Save").performClick()
        composeRule.runOnIdle {
            assertEquals(listOf("m-1" to null), changed.map { it.first to it.second.expiryDays })
            assertEquals("The box nobody touched is not sent.", listOf<Boolean?>(null), changed.map { it.second.isPinned })
        }
        composeRule.onNode(hasText("Pin to the top") and hasClickAction()).performScrollTo().assertIsOn().performClick()
        composeRule.onNodeWithTag(SEND_MESSAGE_BUTTON_TAG).performScrollTo().performClick()
        dialogButton("Save").performClick()
        composeRule.runOnIdle {
            assertEquals(listOf<Boolean?>(null, false), changed.map { it.second.isPinned })
            assertEquals(listOf<String?>(noticeRevision, noticeRevision), changed.map { it.second.revision })
            // Someone else changes the notice while the form is open.
            notice.value = notice.value.copy(body = "Read at 7 pm.", revision = laterRevision)
        }
        // The form says so and shows it, and the question says once more what saving does.
        Espresso.closeSoftKeyboard()
        composeRule.onNodeWithText(NOTICE_CHANGED_BEFORE_SAVING_NOTE).performScrollTo().assertIsDisplayed()
        composeRule.onNode(hasText("Text") and hasText("Read at 7 pm.")).assertExists()
        composeRule.onNodeWithTag(SEND_MESSAGE_BUTTON_TAG).performScrollTo().performClick()
        composeRule.onNode(hasText(NOTICE_CHANGED_BEFORE_SAVING_NOTE, substring = true) and hasAnyAncestor(isDialog())).assertExists()
        dialogButton("Save").performClick()
        composeRule.runOnIdle { assertEquals(laterRevision, changed.last().second.revision) }
        composeRule.onNode(hasText("Cancel") and hasClickAction()).performScrollTo().performClick()
        dialogButton("Discard changes").performClick()
        composeRule.onNodeWithTag(NOTICE_TITLE_FIELD_TAG).performScrollTo().assert(hasText("Sunday"))

        cardButton("Open notice and file")
        dialogButton("PDF document").performClick()
        composeRule.runOnIdle { assertEquals(listOf("Letter.pdf"), opened) }
        // The notice stays open while its file is fetched.
        dialogButton("Close").performClick()

        cardButton("Turn off")
        composeRule.onNodeWithText("Turn off this notice?").assertIsDisplayed()
        dialogButton("Keep showing").performClick()
        composeRule.runOnIdle { assertTrue("Keep showing turns nothing off.", turnedOff.isEmpty()) }
        cardButton("Turn off")
        dialogButton("Turn off").performClick()
        composeRule.runOnIdle { assertEquals(listOf("m-1"), turnedOff) }

        // Android closed the app while a file was picked: the count starts again, and what was typed
        // stays with its audience. Only a notice that went out empties the form.
        composeRule.runOnIdle { sentCount.intValue = 0 }
        composeRule.onNode(hasScrollAction()).performScrollToIndex(0)
        composeRule.onNodeWithTag(NOTICE_TITLE_FIELD_TAG).performScrollTo().assert(hasText("Sunday"))
        composeRule.runOnIdle { sentCount.intValue = 1 }
        composeRule.onNodeWithTag(NOTICE_TITLE_FIELD_TAG).performScrollTo().assert(!hasText("Sunday"))
    }

    @Test
    fun noticeBoard_whatIsTypedForANoticeThatGoesIsANewNotice() {
        val accounts = testMessage().copy(title = "Accounts", revision = noticeRevision)
        val showing = mutableStateOf(listOf(accounts))
        val saving = mutableStateOf(false)
        val turnedOff = mutableListOf<String>()
        val posted = mutableListOf<Pair<NoticeDraft, List<NoticeFile>>>()
        setContentWithFontScale(2f) {
            CongregationAssistantTheme(darkTheme = false) {
                SendMessageScreen(
                    messages = postingBoard(*showing.value.toTypedArray()),
                    writing = rememberNoticeForms(0, showing.value, saving.value),
                    loading = false,
                    sending = saving.value,
                    onRefresh = {},
                    onPost = { draft, files -> posted += draft to files },
                    onChange = { _, _ -> },
                    onSetPinned = { _, _ -> },
                    onTurnOff = {
                        turnedOff += it
                        saving.value = true
                    },
                    files = listOf(NoticeFile("Programme.pdf", "application/pdf", ByteArray(2048))),
                    onAddFiles = { _, _, _ -> },
                    onDropFile = {},
                    onRemoveFile = { _, _ -> },
                    onOpenFile = { _, _ -> },
                    openingFile = null,
                    openedNoticeIds = emptySet(),
                )
            }
        }
        fun dialogButton(text: String) = composeRule.onNode(hasText(text) and hasClickAction() and hasAnyAncestor(isDialog()))
        fun cardButton(label: String) {
            val button = hasContentDescription("$label: Accounts")
            composeRule.onNode(hasScrollAction()).performScrollToNode(button)
            composeRule.onNode(button).performClick()
        }
        fun text() = composeRule.onNode(hasScrollAction()).performScrollToIndex(0)
            .let { composeRule.onNodeWithTag(MESSAGE_FIELD_TAG).performScrollTo() }

        cardButton("Edit")
        text().performTextReplacement("Read at 6 pm.")
        // It could not be turned off, for instance without a connection: the change is still there.
        cardButton("Turn off")
        dialogButton("Turn off").performClick()
        composeRule.runOnIdle {
            assertEquals(listOf("m-1"), turnedOff)
            saving.value = false
        }
        text().assert(hasText("Read at 6 pm."))
        composeRule.onNode(hasText("Edit notice") and isHeading()).assertExists()

        // Somebody else turns it off: the form says so, and what was typed can be posted.
        composeRule.runOnIdle { showing.value = emptyList() }
        composeRule.onNodeWithText(NOTICE_GONE_NOTE).performScrollTo().assertIsDisplayed()
        composeRule.onNode(hasText("New notice") and isHeading()).assertExists()
        text().assert(hasText("Read at 6 pm."))
        // The file that waits belongs to the other new notice.
        composeRule.onNodeWithText("Programme.pdf", substring = true).assertDoesNotExist()
        composeRule.onNode(hasText("Cancel") and hasClickAction()).performScrollTo().performClick()
        dialogButton("Keep editing").performClick()
        composeRule.onNodeWithTag(SEND_MESSAGE_BUTTON_TAG).performScrollTo().performClick()
        dialogButton("Post").performClick()
        composeRule.runOnIdle {
            val (draft, files) = posted.single()
            assertEquals(listOf("Accounts", "Read at 6 pm.", null), listOf(draft.title, draft.body, draft.revision))
            assertTrue(files.isEmpty())
        }
    }

    @Test
    fun noticeBoard_whatIsTypedIsThereAgainAfterEveryWayOut() {
        val board = postingBoard(
            testMessage().copy(title = "Accounts", revision = noticeRevision),
            testMessage().copy(id = "m-2", title = "Parking", body = "Behind the hall.", revision = laterRevision),
        )
        val onScreen = mutableStateOf(true)
        setContentWithFontScale(2f) {
            CongregationAssistantTheme(darkTheme = false) {
                // The app holds them, as it does here.
                val writing = rememberNoticeForms(0, board.messages, saving = false)
                if (onScreen.value) {
                    SendMessageScreen(
                        messages = board,
                        writing = writing,
                        loading = false,
                        sending = false,
                        onRefresh = {},
                        onPost = { _, _ -> },
                        onChange = { _, _ -> },
                        onSetPinned = { _, _ -> },
                        onTurnOff = {},
                        files = emptyList(),
                        onAddFiles = { _, _, _ -> },
                        onDropFile = {},
                        onRemoveFile = { _, _ -> },
                        onOpenFile = { _, _ -> },
                        openingFile = null,
                        openedNoticeIds = emptySet(),
                    )
                }
            }
        }
        fun dialogButton(text: String) = composeRule.onNode(hasText(text) and hasClickAction() and hasAnyAncestor(isDialog()))
        fun edit(title: String) {
            val button = hasContentDescription("Edit: $title")
            composeRule.onNode(hasScrollAction()).performScrollToNode(button)
            composeRule.onNode(button).performClick()
            composeRule.waitForIdle()
        }
        fun assertText(text: String) {
            composeRule.onNode(hasScrollAction()).performScrollToIndex(0)
            composeRule.onNodeWithTag(MESSAGE_FIELD_TAG).performScrollTo().assert(hasText(text))
        }
        val cancel = hasText("Cancel") and hasClickAction()

        composeRule.onNodeWithTag(MESSAGE_FIELD_TAG).performScrollTo().performTextInput("Bring a friend.")
        edit("Accounts")
        composeRule.onNodeWithTag(MESSAGE_FIELD_TAG).performScrollTo().performTextReplacement("Read at 6 pm.")
        // Another notice does not wipe it, and nothing was changed in that one: it closes at once.
        edit("Parking")
        assertText("Behind the hall.")
        composeRule.onNode(cancel).performScrollTo().performClick()
        composeRule.onNode(isDialog()).assertDoesNotExist()
        assertText("Read at 6 pm.")
        // Another screen, and back.
        composeRule.runOnIdle { onScreen.value = false }
        composeRule.runOnIdle { onScreen.value = true }
        assertText("Read at 6 pm.")
        edit("Accounts")
        assertText("Read at 6 pm.")
        // Only Cancel lets it go, after a question.
        composeRule.onNode(cancel).performScrollTo().performClick()
        composeRule.onNodeWithText("Discard your changes?").assertIsDisplayed()
        dialogButton("Keep editing").performClick()
        assertText("Read at 6 pm.")
        composeRule.onNode(cancel).performScrollTo().performClick()
        dialogButton("Discard changes").performClick()
        assertText("Bring a friend.")
    }

    @Test
    fun noticeBoard_aDocumentIsEnoughWithATitle() {
        val pdf = NoticeFile("Announcements.pdf", "application/pdf", ByteArray(2048))
        val files = mutableStateOf(emptyList<NoticeFile>())
        val board = mutableStateOf(postingBoard().copy(textOptional = true))
        val posted = mutableListOf<Pair<NoticeDraft, List<NoticeFile>>>()
        setContentWithFontScale(2f) {
            CongregationAssistantTheme(darkTheme = false) {
                SendMessageScreen(
                    messages = board.value,
                    writing = rememberNoticeForms(0, emptyList(), saving = false),
                    loading = false,
                    sending = false,
                    onRefresh = {},
                    onPost = { draft, sent -> posted += draft to sent },
                    onChange = { _, _ -> },
                    onSetPinned = { _, _ -> },
                    onTurnOff = {},
                    files = files.value,
                    onAddFiles = { _, _, _ -> },
                    onDropFile = { files.value -= it },
                    onRemoveFile = { _, _ -> },
                    onOpenFile = { _, _ -> },
                    openingFile = null,
                    openedNoticeIds = emptySet(),
                )
            }
        }
        val text = composeRule.onNodeWithTag(MESSAGE_FIELD_TAG)
        val post = composeRule.onNodeWithTag(SEND_MESSAGE_BUTTON_TAG)
        fun assertInOrder() {
            val tops = listOf(composeRule.onNodeWithTag(NOTICE_TITLE_FIELD_TAG), composeRule.onNodeWithText("Document or picture"), text)
                .map { it.getUnclippedBoundsInRoot().top }
            assertEquals("The title, the document, then the text.", tops.sorted(), tops)
        }

        // The document is before the text already when none is chosen, so nothing changes places.
        assertInOrder()
        text.performScrollTo().assert(hasText("Notice"))
        composeRule.onNodeWithText(TEXT_OR_DOCUMENT_NOTE).assertDoesNotExist()
        composeRule.onNodeWithTag(NOTICE_TITLE_FIELD_TAG).performScrollTo().performTextInput("Announcements")
        Espresso.closeSoftKeyboard()
        composeRule.onNodeWithText(TEXT_OR_DOCUMENT_NOTE).performScrollTo().assertIsDisplayed()
        post.performScrollTo().assertIsNotEnabled()

        composeRule.runOnIdle { files.value = listOf(pdf) }
        assertInOrder()
        text.performScrollTo().assert(hasText("Text (optional)"))
        composeRule.onNodeWithText(TEXT_OR_DOCUMENT_NOTE).assertDoesNotExist()
        post.performScrollTo().assertIsEnabled()
        // Taken out again, the text is needed as before.
        composeRule.onNode(hasContentDescription("Remove Announcements.pdf")).performScrollTo().performClick()
        text.performScrollTo().assert(hasText("Notice"))
        post.performScrollTo().assertIsNotEnabled()
        composeRule.runOnIdle { files.value = listOf(pdf) }
        post.performScrollTo().performClick()
        composeRule.onNode(hasText("Post") and hasClickAction() and hasAnyAncestor(isDialog())).performClick()
        composeRule.runOnIdle {
            val (draft, sent) = posted.single()
            assertEquals("Announcements" to "", draft.title to draft.body)
            assertEquals(listOf(pdf), sent)
        }

        // An older plugin takes no notice without a text.
        composeRule.runOnIdle { board.value = postingBoard() }
        text.performScrollTo().assert(hasText("Notice"))
        post.performScrollTo().assertIsNotEnabled()
        // Without a place for files, what the site needs is said where it always was.
        composeRule.runOnIdle {
            board.value = postingBoard().copy(textOptional = true, attachmentsEnabled = false, attachmentsSetupMessage = "Set it up first.")
            files.value = emptyList()
        }
        composeRule.onNodeWithText("Document or picture").assertDoesNotExist()
        composeRule.onNodeWithText(TEXT_OR_DOCUMENT_NOTE).assertDoesNotExist()
        assertTrue(text.getUnclippedBoundsInRoot().bottom <= composeRule.onNodeWithText("Set it up first.").getUnclippedBoundsInRoot().top)
    }

    @Test
    fun notices_theDocumentIsAboveTheTextAndEnoughWithoutOne() {
        val file = NoticeAttachment("f-1", "Announcements.pdf", "application/pdf", 2048L)
        val document = testMessage().copy(title = "January", body = "", isPinned = true, attachments = listOf(file, file.copy(id = "f-2", fileName = "Map.pdf")))
        val letter = testMessage().copy(id = "m-2", title = "Letter", body = "Please read it.", attachments = listOf(file))
        val onOverview = mutableStateOf(false)
        val opened = mutableListOf<String>()
        setContentWithFontScale(1f) {
            CongregationAssistantTheme(darkTheme = false) {
                if (onOverview.value) {
                    AssignmentsScreen(
                        assignments = OwnAssignments(
                            from = "2040-06-01",
                            to = "2040-09-02",
                            assignments = emptyList(),
                            supportAssignments = emptyList(),
                            serviceAssignments = emptyList(),
                            publicTalkAssignments = emptyList(),
                        ),
                        loading = false,
                        messages = listOf(letter, document),
                        openedNoticeIds = setOf(document.id),
                        onOpenNotice = {},
                        onOpenNoticeFile = { id, picked -> opened += "$id ${picked.id}" },
                        schedule = null,
                        siteToday = LocalDate.parse("2040-06-03"),
                    )
                } else {
                    NoticeBoardScreen(
                        messages = postingBoard(document, letter).copy(canSend = false),
                        loading = false,
                        onRefresh = {},
                        onOpenFile = { id, picked -> opened += "$id ${picked.id}" },
                        openingFile = null,
                        openedNoticeIds = emptySet(),
                        onOpenNotice = {},
                    )
                }
            }
        }
        val openFile = hasText("PDF document") and hasClickAction()
        val openFirst = hasText("PDF document 1") and hasClickAction()
        fun assertAbove(above: SemanticsMatcher, below: SemanticsMatcher) = assertTrue(
            composeRule.onNode(above).getUnclippedBoundsInRoot().bottom <= composeRule.onNode(below).getUnclippedBoundsInRoot().top,
        )

        // On the board its card says what the files are, and opened it has them and nothing in place of a text.
        composeRule.onNodeWithText("2 PDF documents").assertIsDisplayed()
        composeRule.onNode(hasContentDescription("Open notice and files: January")).performScrollTo().performClick()
        composeRule.onNodeWithText("PDF document 2").assertIsDisplayed()
        composeRule.onAllNodes(hasText("") and hasAnyAncestor(isDialog())).assertCountEquals(0)
        composeRule.onNode(openFirst).assertHeightIsAtLeast(Dimens.minTouchTarget).performClick()
        composeRule.onNode(hasText("Close") and hasClickAction()).performClick()
        composeRule.onNode(hasContentDescription("Open notice and file: Letter")).performScrollTo().performClick()
        assertAbove(openFile, hasText("Please read it.") and hasAnyAncestor(isDialog()))
        composeRule.onNode(hasText("Close") and hasClickAction()).performClick()

        // Pinned, it stands open on the Overview.
        composeRule.runOnIdle { onOverview.value = true }
        composeRule.onNodeWithTag(overviewNoticeTag(document.id)).assert(hasStateDescription("Open"))
        composeRule.onNode(openFirst).performScrollTo().performClick()
        composeRule.runOnIdle { assertEquals(listOf("m-1 f-1", "m-1 f-1"), opened) }
        composeRule.onNodeWithTag(overviewNoticeTag(document.id)).performScrollTo().performClick()
        composeRule.onNode(openFirst).assertDoesNotExist()
        composeRule.onNodeWithTag(overviewNoticeTag(letter.id)).performScrollTo().performClick()
        assertAbove(openFile, hasText("Please read it."))
    }

    @Test
    fun noticeFiles_areShownThemselvesWithoutTheirNames() {
        fun file(id: String, name: String, type: String, size: Long = 617L * 1024) = NoticeAttachment(id, name, type, size)
        val picture = file("f-1", "Screenshot_2026-12-28.jpg", "image/jpeg")
        val letter = file("f-2", "Letter.pdf", "application/pdf")
        val large = file("f-3", "Poster.png", "image/png", 3L * 1024 * 1024)
        val locked = file("f-4", "Locked.pdf", "application/pdf")
        val asked = mutableListOf<String>()
        val opened = mutableListOf<String>()
        val arrived = CompletableDeferred<Unit>()
        val source = object : NoticePreviewSource {
            override fun kept(file: NoticeAttachment): ImageBitmap? = null

            override suspend fun read(noticeId: String, file: NoticeAttachment, forApproval: Boolean): ImageBitmap? {
                asked += "$noticeId ${file.id} $forApproval"
                arrived.await()
                return if (file.id == "f-4") null else ImageBitmap(720, if (file.id == "f-1") 1_600 else 1_018)
            }
        }
        val openingFile = mutableStateOf<String?>(null)
        composeRule.setContent {
            CongregationAssistantTheme {
                CompositionLocalProvider(LocalNoticePreviews provides source) {
                    Column(Modifier.verticalScroll(rememberScrollState())) {
                        NoticeFileViews("n-1", listOf(picture, letter, large, locked), openingFile.value, { opened += it.id })
                    }
                }
            }
        }
        val rows = listOf("Picture 1", "PDF document 1", "Picture 2", "PDF document 2")
        // Until they are read each is a row that says what it is.
        rows.forEach { composeRule.onNodeWithText(it).performScrollTo().assertIsDisplayed() }
        composeRule.runOnIdle {
            assertEquals("The large one is not read before somebody opens it.", setOf("n-1 f-1 false", "n-1 f-2 false", "n-1 f-4 false"), asked.toSet())
            arrived.complete(Unit)
        }

        // The picture has no row any more; who can't see it hears what it is.
        composeRule.onNodeWithText("Picture 1").assertDoesNotExist()
        val shown = composeRule.onNode(hasContentDescription("Picture 1") and hasClickAction()).performScrollTo().assertIsDisplayed()
        assertTrue("A long screenshot leaves the rest in reach.", shown.getUnclippedBoundsInRoot().height <= 640.dp)
        shown.performClick()
        // The page is above its row, which stays, and both open it.
        val page = composeRule.onNode(hasText("PDF document 1") and hasClickAction()).performScrollTo()
        assertTrue(page.getUnclippedBoundsInRoot().height > 200.dp)
        page.performClick()
        listOf("Picture 2", "PDF document 2").forEach { label ->
            val row = composeRule.onNode(hasText(label) and hasClickAction()).performScrollTo().assertHeightIsAtLeast(Dimens.minTouchTarget)
            assertTrue(label, row.getUnclippedBoundsInRoot().height < 200.dp)
            row.performClick()
        }
        composeRule.runOnIdle { assertEquals(listOf("f-1", "f-2", "f-3", "f-4"), opened) }
        composeRule.onAllNodes(hasText("Screenshot", substring = true) or hasText(".pdf", substring = true)).assertCountEquals(0)

        composeRule.runOnIdle { openingFile.value = "f-1" }
        shown.performScrollTo().assertIsNotEnabled()
        composeRule.onNode(hasText("PDF document 2") and hasClickAction()).performScrollTo().assertIsNotEnabled()
    }

    @Test
    fun noticeBoard_aTappedNotificationBringsTheNoticesIntoViewOnceUnderTheForm() {
        val old = testMessage().copy(id = "m-old", title = "Accounts")
        val messages = mutableStateOf(postingBoard(old))
        val tapped = mutableStateOf(TappedNotices.NONE)
        var shown = 0
        setPostingBoard(messages, tapped) { shown += 1 }

        // An ordinary visit opens on the form.
        assertBoardOnItsForm()
        // The notification was tapped: nothing moves until what it told of has been read.
        composeRule.runOnIdle { tapped.value = TappedNotices.READING }
        assertBoardOnItsForm()
        composeRule.runOnIdle {
            messages.value = postingBoard(testMessage().copy(id = "m-new", title = "Letter"), old)
            tapped.value = TappedNotices.READ
        }
        // The heading takes the focus, so a screen reader goes on with the notices, in their order.
        val heading = composeRule.onNodeWithText("Showing now")
        heading.assertIsDisplayed().assertIsFocused()
        assertTrue(heading.fetchSemanticsNode().config.contains(SemanticsProperties.Heading))
        val notice = composeRule.onNodeWithText("Letter")
        notice.assertIsDisplayed()
        assertTrue(heading.getUnclippedBoundsInRoot().bottom <= notice.getUnclippedBoundsInRoot().top)
        composeRule.runOnIdle { assertEquals(1, shown) }
        assertEquals(TappedNotices.NONE, tapped.value)

        // Not twice for one tap: the person goes to the form, and a later read leaves them there.
        composeRule.onNode(hasScrollAction()).performScrollToIndex(0)
        composeRule.runOnIdle { messages.value = postingBoard(old) }
        assertBoardOnItsForm()
        // Another tap brings them into view again.
        composeRule.runOnIdle { tapped.value = TappedNotices.READING }
        composeRule.runOnIdle { tapped.value = TappedNotices.READ }
        composeRule.onNodeWithText("Showing now").assertIsDisplayed().assertIsFocused()
        composeRule.runOnIdle { assertEquals(2, shown) }
    }

    @Test
    fun noticeBoard_aTappedNotificationClosesTheNoticeOpenInFullAndNoneOpensByItself() {
        val old = testMessage().copy(id = "m-old", title = "Accounts", body = "The accounts were read to the congregation. ".repeat(12))
        val between = Array(6) { testMessage().copy(id = "m-between-$it", title = "Notice $it") }
        val messages = mutableStateOf(postingBoard(*between, old))
        val tapped = mutableStateOf(TappedNotices.NONE)
        setPostingBoard(messages, tapped) {}
        val readAll = hasContentDescription("Read all: Accounts") and hasClickAction()
        fun openOld() {
            composeRule.onNode(hasScrollAction() and !hasAnyAncestor(isDialog())).performScrollToNode(readAll)
            composeRule.waitForIdle()
            composeRule.onAllNodes(isDialog()).assertCountEquals(0)
            composeRule.onNode(readAll).performClick()
            composeRule.onNode(isDialog()).assertIsDisplayed()
        }
        openOld()

        // Another notice's notification is tapped: it is what they see, with nothing in front of it.
        composeRule.runOnIdle { tapped.value = TappedNotices.READING }
        composeRule.runOnIdle {
            messages.value = postingBoard(testMessage().copy(id = "m-new", title = "Letter"), *between, old)
            tapped.value = TappedNotices.READ
        }
        composeRule.onNodeWithText("Letter").assertIsDisplayed()
        composeRule.onAllNodes(isDialog()).assertCountEquals(0)
        composeRule.onNodeWithText("Showing now").assertIsDisplayed().assertIsFocused()

        // The older one stays closed when its card comes back into view, until it is pressed again.
        openOld()

        // Turned off meanwhile, it closes, and does not open by itself when it is there again.
        composeRule.runOnIdle { messages.value = postingBoard(*between) }
        composeRule.onAllNodes(isDialog()).assertCountEquals(0)
        composeRule.runOnIdle { messages.value = postingBoard(*between, old) }
        composeRule.waitForIdle()
        composeRule.onAllNodes(isDialog()).assertCountEquals(0)

        assertATapShowsEveryCategory { notices -> messages.value = postingBoard(*notices); tapped }
    }

    @Test
    fun noticeBoard_aNoticeOpenedWhileTheTappedOneIsReadStaysOpen() {
        val old = testMessage().copy(id = "m-old", title = "Accounts", body = "The accounts were read to the congregation. ".repeat(12))
        val messages = mutableStateOf(postingBoard(old))
        val tapped = mutableStateOf(TappedNotices.NONE)
        var shown = 0
        setPostingBoard(messages, tapped) { shown += 1 }
        val readAll = hasContentDescription("Read all: Accounts") and hasClickAction()
        composeRule.onNode(hasScrollAction()).performScrollToNode(readAll)
        composeRule.runOnIdle { tapped.value = TappedNotices.READING }
        composeRule.onNode(readAll).performClick()
        composeRule.onNode(isDialog()).assertIsDisplayed()
        val top = composeRule.onNode(readAll).getUnclippedBoundsInRoot().top

        composeRule.runOnIdle { tapped.value = TappedNotices.READ }
        composeRule.waitForIdle()
        composeRule.onNode(isDialog()).assertIsDisplayed()
        assertEquals("the board moved", top, composeRule.onNode(readAll).getUnclippedBoundsInRoot().top)
        // It is done with this tap.
        assertEquals(1, shown)
        assertEquals(TappedNotices.NONE, tapped.value)
    }

    @Test
    fun noticeDetailDialog_staysOpenWhileOpeningFileAndShowsInlineError() {
        val firstFile = NoticeAttachment(
            id = "f-1",
            fileName = "CO-Visit-Schedule.pdf",
            mimeType = "application/pdf",
            byteSize = 420 * 1024L,
            createdAt = "2026-12-18 09:15:00",
        )
        val secondFile = NoticeAttachment(
            id = "f-2",
            fileName = "Field-Service-Groups.pdf",
            mimeType = "application/pdf",
            byteSize = 185 * 1024L,
            createdAt = "2026-12-18 09:15:00",
        )
        val notice = testMessage().copy(
            id = "m-files",
            title = "Circuit Overseer Visit Schedule",
            attachments = listOf(firstFile, secondFile),
        )
        val openNotice = mutableStateOf<CongregationMessage?>(notice)
        val openingFile = mutableStateOf<String?>(null)
        val fileError = mutableStateOf<NoticeFileError?>(null)
        val opened = mutableListOf<String>()
        setContentWithFontScale(1f) {
            CongregationAssistantTheme(darkTheme = false) {
                NoticeOpenInFull(
                    notice = openNotice.value,
                    openingFile = openingFile.value,
                    fileError = fileError.value,
                    onOpenFile = { _, file ->
                        opened += file.id
                        openingFile.value = file.id
                    },
                    onClose = { openNotice.value = null },
                )
            }
        }
        composeRule.onNode(isDialog()).assertIsDisplayed()
        composeRule.onNode(hasText("PDF document 1") and hasText("420 KB")).performClick()
        composeRule.waitForIdle()

        assertEquals(listOf("f-1"), opened)
        composeRule.onNode(isDialog()).assertIsDisplayed()
        composeRule.onNodeWithText("Opening…").assertIsDisplayed().assertIsNotEnabled()
        composeRule.onNode(hasText("PDF document 2") and hasText("185 KB")).assertIsDisplayed().assertIsNotEnabled()

        composeRule.runOnIdle {
            openingFile.value = null
            fileError.value = NoticeFileError("m-files", "Could not download the file.")
        }
        composeRule.waitForIdle()
        composeRule.onNode(isDialog()).assertIsDisplayed()
        composeRule.onNodeWithText("Could not download the file.").assertIsDisplayed()
        // What went wrong with one notice's file is not said in another notice.
        composeRule.runOnIdle { fileError.value = NoticeFileError("m-other", "Could not download the file.") }
        composeRule.onNodeWithText("Could not download the file.").assertDoesNotExist()
        composeRule.onNode(hasText("PDF document 1") and hasText("420 KB")).assertIsEnabled()
        composeRule.onNode(hasText("PDF document 2") and hasText("185 KB")).assertIsEnabled()
    }

    @Test
    fun notices_openingOneInFullForgetsWhatWentWrongWithItsFileBefore() {
        val notice = testMessage().copy(
            id = "m-files",
            title = "Accounts",
            attachments = listOf(NoticeAttachment("f-1", "Letter.pdf", "application/pdf", 2048L)),
        )
        val error = NoticeFileError(notice.id, "Could not download the file.")
        val fileError = mutableStateOf<NoticeFileError?>(null)
        val screen = mutableStateOf(0)
        val clear = { fileError.value = null }
        setContentWithFontScale(1f) {
            CongregationAssistantTheme(darkTheme = false) {
                when (screen.value) {
                    0 -> NoticeBoardScreen(
                        messages = postingBoard(notice).copy(canSend = false),
                        loading = false,
                        onRefresh = {},
                        onOpenFile = { _, _ -> },
                        openingFile = null,
                        fileError = fileError.value,
                        onClearFileError = clear,
                        openedNoticeIds = emptySet(),
                        onOpenNotice = {},
                    )
                    else -> SendMessageScreen(
                        messages = postingBoard(notice),
                        writing = rememberNoticeForms(0, listOf(notice), saving = false),
                        loading = false,
                        sending = false,
                        onRefresh = {},
                        onPost = { _, _ -> },
                        onChange = { _, _ -> },
                        onSetPinned = { _, _ -> },
                        onTurnOff = {},
                        files = emptyList(),
                        onAddFiles = { _, _, _ -> },
                        onDropFile = {},
                        onRemoveFile = { _, _ -> },
                        onOpenFile = { _, _ -> },
                        openingFile = null,
                        fileError = fileError.value,
                        onClearFileError = clear,
                        openedNoticeIds = emptySet(),
                        onOpenNotice = {},
                    )
                }
            }
        }
        val open = hasContentDescription("Open notice and file: Accounts") and hasClickAction()
        repeat(2) { index ->
            // The download failed after its notice was closed.
            composeRule.runOnIdle {
                screen.value = index
                fileError.value = error
            }
            composeRule.waitForIdle()
            composeRule.onNode(hasScrollAction()).performScrollToNode(open)
            composeRule.onNode(open).performClick()
            composeRule.onNode(isDialog()).assertIsDisplayed()
            composeRule.onNodeWithText(error.message).assertDoesNotExist()

            // What goes wrong while it is open is said, and stays.
            composeRule.runOnIdle { fileError.value = error }
            composeRule.onNodeWithText(error.message).performScrollTo().assertIsDisplayed()
            composeRule.onNode(hasText("Close") and hasClickAction()).performClick()
            composeRule.onAllNodes(isDialog()).assertCountEquals(0)
            composeRule.runOnIdle { assertEquals(null, fileError.value) }
        }
    }

    @Test
    fun noticeBoard_aTappedNotificationClosesTheNoticeThatAReaderHasOpen() {
        val old = testMessage().copy(id = "m-old", title = "Accounts", body = "The accounts were read to the congregation. ".repeat(12))
        val between = Array(6) { testMessage().copy(id = "m-between-$it", title = "Notice $it") }
        val letter = testMessage().copy(id = "m-new", title = "Letter")
        fun board(vararg notices: CongregationMessage) = postingBoard(*notices).copy(canSend = false)
        val messages = mutableStateOf(board(*between, old))
        val tapped = mutableStateOf(TappedNotices.NONE)
        var shown = 0
        setContentWithFontScale(2f) {
            CongregationAssistantTheme(darkTheme = false) {
                NoticeBoardScreen(
                    messages = messages.value,
                    loading = false,
                    onRefresh = {},
                    onOpenFile = { _, _ -> },
                    openingFile = null,
                    openedNoticeIds = emptySet(),
                    onOpenNotice = {},
                    tappedNotices = tapped.value,
                    onTappedNoticesShown = {
                        shown += 1
                        tapped.value = TappedNotices.NONE
                    },
                )
            }
        }
        val readAll = hasContentDescription("Read all: Accounts") and hasClickAction()
        fun openOld() {
            composeRule.onNode(hasScrollAction() and !hasAnyAncestor(isDialog())).performScrollToNode(readAll)
            composeRule.onNode(readAll).performClick()
            composeRule.onNode(isDialog()).assertIsDisplayed()
        }
        openOld()

        // Nothing moves until what the notification told of has been read; then it is what they see.
        composeRule.runOnIdle { tapped.value = TappedNotices.READING }
        composeRule.onNode(isDialog()).assertIsDisplayed()
        composeRule.runOnIdle {
            messages.value = board(letter, *between, old)
            tapped.value = TappedNotices.READ
        }
        composeRule.onAllNodes(isDialog()).assertCountEquals(0)
        composeRule.onNodeWithText("Letter").assertIsDisplayed()
        composeRule.runOnIdle { assertEquals(1, shown) }
        assertEquals(TappedNotices.NONE, tapped.value)

        // One they open while it is read stays, as the board does.
        composeRule.onNode(hasScrollAction()).performScrollToNode(readAll)
        composeRule.runOnIdle { tapped.value = TappedNotices.READING }
        openOld()
        composeRule.runOnIdle { tapped.value = TappedNotices.READ }
        composeRule.waitForIdle()
        composeRule.onNode(isDialog()).assertIsDisplayed()
        composeRule.onNode(readAll).assertIsDisplayed()
        composeRule.runOnIdle { assertEquals(2, shown) }

        // Gone from the board it closes, and it does not open by itself when it is there again.
        composeRule.runOnIdle { messages.value = board(letter, *between) }
        composeRule.onAllNodes(isDialog()).assertCountEquals(0)
        composeRule.runOnIdle { messages.value = board(letter, *between, old) }
        composeRule.waitForIdle()
        composeRule.onAllNodes(isDialog()).assertCountEquals(0)

        assertATapShowsEveryCategory { notices -> messages.value = board(*notices); tapped }
    }

    @Test
    fun noticeBoard_aTappedNotificationNeverMovesAwayFromWhatIsWrittenOrFromTheirOwnScrolling() {
        val messages = mutableStateOf(postingBoard(testMessage().copy(title = "Accounts")))
        val tapped = mutableStateOf(TappedNotices.NONE)
        val files = mutableStateOf(emptyList<NoticeFile>())
        var shown = 0
        setPostingBoard(messages, tapped, files) { shown += 1 }
        fun top() = composeRule.onNodeWithTag(NOTICE_TITLE_FIELD_TAG).getUnclippedBoundsInRoot().top
        /** Tapped, and read once [meanwhile] is done: the board has stayed where the person is. */
        fun tapLeavesTheBoardAlone(what: String, meanwhile: () -> Unit) {
            val before = shown
            composeRule.runOnIdle { tapped.value = TappedNotices.READING }
            composeRule.waitForIdle()
            meanwhile()
            val top = top()
            composeRule.runOnIdle { tapped.value = TappedNotices.READ }
            composeRule.waitForIdle()
            assertEquals("$what: the board moved", top, top())
            // It is done with this tap: emptying the form later must not move it either.
            assertEquals(what, before + 1, shown)
            assertEquals(what, TappedNotices.NONE, tapped.value)
        }

        val title = composeRule.onNodeWithTag(NOTICE_TITLE_FIELD_TAG)
        tapLeavesTheBoardAlone("Going to a field") { title.performClick() }
        title.assertIsFocused()
        tapLeavesTheBoardAlone("A title being written") { title.performTextInput("S") }
        title.assertIsFocused().performTextClearance()
        composeRule.waitForIdle()
        composeRule.onNodeWithTag(NOTICE_TITLE_FIELD_TAG).assertIsDisplayed()
        composeRule.runOnIdle { files.value = listOf(NoticeFile("Programme.pdf", "application/pdf", ByteArray(2048))) }
        tapLeavesTheBoardAlone("A file that waits to be posted") {}
        composeRule.runOnIdle { files.value = emptyList() }
        tapLeavesTheBoardAlone("Their own scrolling") {
            composeRule.onNode(hasScrollAction()).performTouchInput { swipeUp(startY = centerY, endY = centerY - 80f) }
        }
        // With nothing of the kind going on, the notices do come into view.
        composeRule.runOnIdle { tapped.value = TappedNotices.READING }
        composeRule.runOnIdle { tapped.value = TappedNotices.READ }
        composeRule.onNodeWithText("Showing now").assertIsDisplayed().assertIsFocused()
    }

    private fun postingBoard(vararg messages: CongregationMessage) = CongregationMessages(
        messages.toList(),
        canSend = true,
        version = "a".repeat(32),
        noticeBoard = true,
        attachmentsEnabled = true,
    )

    /** The Notice board of a phone that posts notices, at the largest text, whose taps are done once [onShown] says so. */
    private fun setPostingBoard(
        messages: State<CongregationMessages>,
        tapped: MutableState<TappedNotices>,
        files: State<List<NoticeFile>> = mutableStateOf(emptyList()),
        onShown: () -> Unit,
    ) = setContentWithFontScale(2f) {
        CongregationAssistantTheme(darkTheme = false) {
            SendMessageScreen(
                messages = messages.value,
                writing = rememberNoticeForms(0, messages.value.messages, saving = false),
                loading = false,
                sending = false,
                onRefresh = {},
                onPost = { _, _ -> },
                onChange = { _, _ -> },
                onSetPinned = { _, _ -> },
                onTurnOff = {},
                files = files.value,
                onAddFiles = { _, _, _ -> },
                onDropFile = {},
                onRemoveFile = { _, _ -> },
                onOpenFile = { _, _ -> },
                openingFile = null,
                openedNoticeIds = emptySet(),
                tappedNotices = tapped.value,
                onTappedNoticesShown = {
                    onShown()
                    tapped.value = TappedNotices.NONE
                },
            )
        }
    }

    /** With one category chosen on the board, a tapped notification of a notice of another one shows it all the same. */
    private fun assertATapShowsEveryCategory(show: (Array<CongregationMessage>) -> MutableState<TappedNotices>) {
        val letter = testMessage().copy(id = "m-c-letter", title = "From the branch", category = "letters")
        val general = testMessage().copy(id = "m-c-general", title = "Cleaning")
        val next = testMessage().copy(id = "m-c-next", title = "Assembly")
        fun choice(label: String) = hasText(label) and hasClickAction()
        composeRule.runOnIdle { show(arrayOf(letter, general)) }
        composeRule.onNode(hasScrollAction()).performScrollToNode(choice("All"))
        // A phone that posts notices has the same words in its form, above.
        composeRule.onAllNodes(choice("Letters")).onLast().performScrollTo().performClick()
        composeRule.onAllNodesWithText("Cleaning").assertCountEquals(0)

        composeRule.runOnIdle { show(arrayOf(letter, general)).value = TappedNotices.READING }
        composeRule.runOnIdle { show(arrayOf(next, letter, general)).value = TappedNotices.READ }
        composeRule.onNode(hasScrollAction()).performScrollToNode(choice("All"))
        composeRule.onNode(choice("All")).assertIsSelected()
        composeRule.onNode(hasScrollAction()).performScrollToNode(hasText("Assembly"))
        composeRule.onNodeWithText("Assembly").assertIsDisplayed()
    }

    private fun assertBoardOnItsForm() {
        composeRule.waitForIdle()
        composeRule.onNodeWithText("New notice").assertIsDisplayed()
        composeRule.onNodeWithText("Showing now").assertIsNotDisplayed()
    }

    /** The words of a text button start where the text above it does, not further in. */
    private fun assertStartsUnder(text: SemanticsMatcher, buttonWords: SemanticsMatcher) {
        fun start(words: SemanticsMatcher) = composeRule.onNode(words, useUnmergedTree = true).getUnclippedBoundsInRoot().left.value
        assertEquals("${buttonWords.description} starts under ${text.description}", start(text), start(buttonWords), 1f)
    }

    private fun testMessage() = CongregationMessage(
        id = "m-1",
        body = "Meeting moved to 7 pm.\nBring a friend.",
        authorName = "Josh Rowan",
        createdAt = "2040-06-03 08:00:00",
        expiresAt = "2040-06-10 08:00:00",
        mine = false,
    )

    @Test
    fun administratorSchedule_largeTextKeepsHierarchyAndActionsClear() {
        val loading = mutableStateOf(false)
        val schedule = administratorSchedule()
        val currentWeek = currentScheduleWeekStart(
            schedule = schedule,
            deviceToday = LocalDate.parse("2040-06-03"),
        )
        var refreshes = 0
        setContentWithFontScale(2f) {
            CongregationAssistantTheme(darkTheme = false) {
                ScheduleScreen(
                    editMode = true,
                    schedule = schedule,
                    loading = loading.value,
                    scopes = listOf("schedule:swap"),
                    selectedWeekStart = currentWeek,
                    currentWeekStart = currentWeek,
                    showAllWeeks = false,
                    onRefresh = { refreshes += 1 },
                    onChangeAssignment = { _, _ -> },
                    onChangeServiceAssignment = {},
                    onChangePublicTalkAssignment = { _, _ -> },
                )
            }
        }

        // Refreshing lives in the header and by pulling the list down; the screen has no button of its own.
        composeRule.onNode(hasContentDescription("Refresh schedule")).assertDoesNotExist()
        composeRule.onNodeWithTag(SCHEDULE_PULL_TO_REFRESH_TAG)
            .performTouchInput { swipeDown() }
        composeRule.waitUntil(timeoutMillis = 5_000) { refreshes == 1 }

        composeRule.onNodeWithText(
            "Tap an assignment to change it.",
        ).assertIsDisplayed()

        // Each assignment is one tappable row: the role, who holds it, and a chevron.
        val change = composeRule.onNode(hasText("Alex Example") and hasClickAction())
        composeRule.onNode(hasScrollAction()).performScrollToNode(
            hasText("Alex Example") and hasClickAction(),
        )
        change.performScrollTo().assertIsDisplayed()
        composeRule.onNode(hasText("Student") and hasText("Alex Example"))
            .assertExists()
        val changeBounds = change.getUnclippedBoundsInRoot()
        assertTrue(
            "Assignment rows must retain at least a 48dp touch target",
            changeBounds.bottom - changeBounds.top >= 48.dp,
        )

        composeRule.runOnUiThread { loading.value = true }
        composeRule.waitForIdle()
        composeRule.onNodeWithTag(SCHEDULE_PULL_TO_REFRESH_TAG)
            .performTouchInput { swipeDown() }
        composeRule.runOnIdle { assertEquals(1, refreshes) }
        // While loading, rows stay readable but cannot be tapped to change.
        composeRule.onNode(hasText("Alex Example") and hasClickAction()).assertDoesNotExist()
    }

    @Test
    fun circuitVisitServiceTalk_showsExternalSpeakerWithoutAssignmentAction() {
        val baseSchedule = administratorSchedule()
        val chairmanAssignment = PartAssignment(
            id = "assignment-chairman",
            role = "chairman",
            participantId = "participant-chairman",
            displayName = "Alex Chairman",
        )
        val prayerAssignment = PartAssignment(
            id = "assignment-prayer",
            role = "prayer",
            participantId = "participant-prayer",
            displayName = "Casey Prayer",
        )
        val concludingComments = MeetingPart(
            id = "part-concluding-comments",
            section = "living",
            partNumber = 9,
            title = "Concluding Comments",
            duration = 3,
            partType = "concludingComments",
            songNumber = null,
            startTimeOverride = "20:05",
            assignments = listOf(chairmanAssignment),
            assignmentSlots = listOf(
                AssignmentSlot(
                    role = "chairman",
                    assignment = chairmanAssignment,
                    canChange = false,
                    canClear = false,
                ),
            ),
            circuitVisitRole = "concludingComments",
        )
        val serviceTalk = MeetingPart(
            id = "part-circuit-service-talk",
            section = "living",
            partNumber = 10,
            title = "Service Talk — title TBD",
            duration = 30,
            partType = "talk",
            songNumber = null,
            startTimeOverride = null,
            assignments = emptyList(),
            // Contradictory slots must stay invisible even if a stale server sends one.
            assignmentSlots = listOf(
                AssignmentSlot(
                    role = "speaker",
                    assignment = null,
                    canChange = true,
                    canClear = false,
                ),
            ),
            externalSpeakerName = "Morgan Example",
            circuitVisitRole = "serviceTalk",
        )
        val closingSong = MeetingPart(
            id = "part-closing-song",
            section = "living",
            partNumber = 11,
            title = "Song TBD and Prayer",
            duration = 5,
            partType = "song",
            songNumber = null,
            startTimeOverride = null,
            assignments = emptyList(),
            assignmentSlots = emptyList(),
            circuitVisitRole = "closingSong",
        )
        val closingPrayer = MeetingPart(
            id = "part-closing-prayer",
            section = "living",
            partNumber = 12,
            title = "Closing Prayer",
            duration = null,
            partType = "prayer",
            songNumber = null,
            startTimeOverride = null,
            assignments = listOf(prayerAssignment),
            assignmentSlots = listOf(
                AssignmentSlot(
                    role = "prayer",
                    assignment = prayerAssignment,
                    canChange = true,
                    canClear = true,
                ),
            ),
            circuitVisitRole = "closingPrayer",
        )
        val circuitSchedule = baseSchedule.copy(
            weeks = baseSchedule.weeks.map { week ->
                week.copy(
                    circuitVisit = true,
                    parts = listOf(
                        concludingComments,
                        serviceTalk,
                        closingSong,
                        closingPrayer,
                    ),
                )
            },
        )
        var changedPartId: String? = null

        setContentWithFontScale(2f) {
            CongregationAssistantTheme(darkTheme = false) {
                ScheduleScreen(
                    editMode = true,
                    schedule = circuitSchedule,
                    loading = false,
                    scopes = listOf("schedule:swap"),
                    onRefresh = {},
                    onChangeAssignment = { part, _ -> changedPartId = part.id },
                    onChangeServiceAssignment = {},
                    onChangePublicTalkAssignment = { _, _ -> },
                )
            }
        }

        composeRule.onNode(hasScrollAction()).performScrollToNode(
            hasText("Circuit overseer visit this week."),
        )
        composeRule.onNodeWithText("Circuit overseer visit this week.").assertIsDisplayed()
        composeRule.onNode(hasScrollAction()).performScrollToNode(
            hasText("Starts at 20:05", substring = true),
        )
        composeRule.onNodeWithText("Concluding Comments").assertIsDisplayed()
        composeRule.onNodeWithText("3 min • Starts at 20:05").assertIsDisplayed()
        composeRule.onNode(hasScrollAction()).performScrollToNode(hasText("Morgan Example"))
        composeRule.onNodeWithText("Service Talk — title TBD").assertIsDisplayed()
        composeRule.onNodeWithText("Circuit overseer").assertIsDisplayed()
        composeRule.onNodeWithText("Morgan Example").assertIsDisplayed()
        composeRule.onNode(hasScrollAction()).performScrollToNode(
            hasText(
                "This visiting speaker is set in WordPress and cannot be changed from this app.",
            ),
        )
        composeRule.onNodeWithText(
            "This visiting speaker is set in WordPress and cannot be changed from this app.",
        ).assertIsDisplayed()
        composeRule.onNodeWithText("Assign speaker assignment").assertDoesNotExist()
        composeRule.onNodeWithText("Assign speaker").assertDoesNotExist()
        composeRule.onNodeWithText("Not assigned").assertDoesNotExist()
        composeRule.onNodeWithText("Congregation Bible Study").assertDoesNotExist()
        composeRule.onNode(hasScrollAction()).performScrollToNode(hasText("Song TBD and Prayer"))
        composeRule.onNodeWithText("Song TBD and Prayer").assertIsDisplayed()
        composeRule.onNode(hasScrollAction()).performScrollToNode(hasText("Closing Prayer"))
        composeRule.onNodeWithText("Closing Prayer").assertIsDisplayed()
        composeRule.onNode(hasScrollAction()).performScrollToNode(hasText("Casey Prayer"))
        composeRule.onNodeWithText("Casey Prayer").assertIsDisplayed()
        // The row for the prayer is tappable as a whole.
        composeRule.onNode(hasText("Casey Prayer") and hasClickAction())
            .assertIsDisplayed()
            .performClick()
        composeRule.runOnIdle { assertEquals("part-closing-prayer", changedPartId) }
    }

    @Test
    fun administratorSchedule_weekFilterLargeTextKeepsControlsAndActionsClear() {
        val selectedWeek = mutableStateOf(LocalDate.parse("2030-01-07"))
        val showAllWeeks = mutableStateOf(false)
        setContentWithFontScale(2f) {
            CongregationAssistantTheme(darkTheme = true) {
                ScheduleScreen(
                    editMode = true,
                    schedule = administratorSchedule(),
                    loading = false,
                    scopes = listOf("schedule:swap"),
                    selectedWeekStart = selectedWeek.value,
                    currentWeekStart = LocalDate.parse("2030-01-07"),
                    showAllWeeks = showAllWeeks.value,
                    onSelectedWeekChange = {
                        selectedWeek.value = it
                        showAllWeeks.value = false
                    },
                    onShowCurrentWeek = {
                        selectedWeek.value = LocalDate.parse("2030-01-07")
                        showAllWeeks.value = false
                    },
                    onShowAllWeeks = { showAllWeeks.value = true },
                    onRefresh = {},
                    onChangeAssignment = { _, _ -> },
                    onChangeServiceAssignment = {},
                    onChangePublicTalkAssignment = { _, _ -> },
                )
            }
        }

        // One slim row: previous, the week, next, and a menu for the rest.
        composeRule.onNode(
            hasText("7–13 January 2030") and
                SemanticsMatcher.expectValue(
                    SemanticsProperties.LiveRegion,
                    LiveRegionMode.Polite,
                ),
        ).assertIsDisplayed()
        composeRule.onNodeWithText("This week", useUnmergedTree = true).assertIsDisplayed()

        val nextWeek = composeRule.onNode(
            hasContentDescription("Next week, 14–20 January 2030") and hasClickAction(),
        )
        nextWeek.assertIsDisplayed()
        val nextWeekBounds = nextWeek.getUnclippedBoundsInRoot()
        assertTrue(
            "Week controls must retain at least a 48dp touch target",
            nextWeekBounds.bottom - nextWeekBounds.top >= 48.dp &&
                nextWeekBounds.right - nextWeekBounds.left >= 48.dp,
        )
        nextWeek.performClick()
        composeRule.runOnIdle {
            assertEquals(LocalDate.parse("2030-01-14"), selectedWeek.value)
        }
        composeRule.onNode(hasScrollAction())
            .performScrollToNode(hasText("No schedule items for this week."))
        composeRule.onNodeWithText("No schedule items for this week.").assertIsDisplayed()
        composeRule.onNode(hasText("Alex Example") and hasClickAction()).assertDoesNotExist()

        // The menu holds "back to this week" and "show all dates".
        composeRule.onNodeWithContentDescription("More week options").performClick()
        composeRule.onNodeWithText("Back to this week: 7–13 January 2030").assertIsDisplayed()
        composeRule.onAllNodesWithText("Show all dates").assertCountEquals(1)
        composeRule.onNodeWithText("Show all dates").performClick()
        composeRule.onNodeWithText("All loaded dates", useUnmergedTree = true).assertIsDisplayed()
        composeRule.onNode(hasScrollAction()).performScrollToNode(
            hasText("Alex Example") and hasClickAction(),
        )
        composeRule.onNode(hasText("Alex Example") and hasClickAction()).assertIsDisplayed()
    }

    @Test
    fun administratorSchedule_filterScrollPreservesInitialPositionAndResetsAfterChange() {
        val selectedWeek = mutableStateOf(LocalDate.parse("2030-01-07"))
        val darkTheme = mutableStateOf(false)
        lateinit var observedListState: LazyListState
        setContentWithFontScale(2f) {
            val listState = rememberLazyListState(initialFirstVisibleItemIndex = 1)
            observedListState = listState
            CongregationAssistantTheme(darkTheme = darkTheme.value) {
                // A short window keeps the list scrollable now that its rows are slimmer; the
                // theme's surface passes tight constraints, hence requiredHeight.
                Box(modifier = Modifier.requiredHeight(360.dp)) {
                ScheduleScreen(
                    editMode = true,
                    schedule = administratorSchedule(),
                    loading = false,
                    scopes = listOf("schedule:swap"),
                    selectedWeekStart = selectedWeek.value,
                    currentWeekStart = LocalDate.parse("2030-01-07"),
                    showAllWeeks = false,
                    onSelectedWeekChange = { selectedWeek.value = it },
                    onRefresh = {},
                    onChangeAssignment = { _, _ -> },
                    onChangeServiceAssignment = {},
                    onChangePublicTalkAssignment = { _, _ -> },
                    listState = listState,
                )
                }
            }
        }

        composeRule.runOnIdle {
            assertEquals(1, observedListState.firstVisibleItemIndex)
        }
        composeRule.runOnUiThread { darkTheme.value = true }
        composeRule.runOnIdle {
            assertEquals(1, observedListState.firstVisibleItemIndex)
        }

        composeRule.runOnUiThread {
            selectedWeek.value = LocalDate.parse("2030-01-14")
        }
        composeRule.waitUntil(timeoutMillis = 5_000) {
            observedListState.firstVisibleItemIndex == 0
        }
    }

    @Test
    fun connectedHeader_largeTextShowsCongregationSectionAndFallbackWithoutClipping() {
        val congregationName = mutableStateOf("Riverside North Congregation")
        val tab = mutableStateOf(AppTab.SCHEDULE)
        setContentWithFontScale(2f) {
            CongregationAssistantTheme(darkTheme = true) {
                // Loosened first: the activity stretches what it holds to the whole screen.
                Box(modifier = Modifier.wrapContentWidth(Alignment.Start).width(320.dp)) {
                    ConnectedAppHeader(
                        congregationName = congregationName.value,
                        tab = tab.value,
                    )
                }
            }
        }

        val name = composeRule.onNodeWithText(
            "Riverside North Congregation",
            useUnmergedTree = true,
        )
        name.assertIsDisplayed()
        composeRule.onNodeWithText("Schedule", useUnmergedTree = true).assertIsDisplayed()
        val textLayouts = mutableListOf<androidx.compose.ui.text.TextLayoutResult>()
        val getTextLayout = name.fetchSemanticsNode()
            .config[SemanticsActions.GetTextLayoutResult]
            .action
        assertTrue(getTextLayout?.invoke(textLayouts) == true)
        val layout = textLayouts.single()
        // Nothing is cut off: no line is ellipsized, the text keeps its full
        // height, and every line's glyphs end inside the text's own box. (A
        // name that fits on one line is laid out against the full width but
        // sized to its text, which hasVisualOverflow reports as overflow on
        // some Android versions although nothing is clipped.)
        assertFalse((0 until layout.lineCount).any(layout::isLineEllipsized))
        assertFalse(layout.didOverflowHeight)
        assertTrue((0 until layout.lineCount).all { layout.getLineRight(it) <= layout.size.width })

        composeRule.runOnUiThread {
            congregationName.value = " "
            tab.value = AppTab.SETTINGS
        }
        composeRule.onNodeWithText("Congregation Assistant", useUnmergedTree = true)
            .assertIsDisplayed()
        composeRule.onNodeWithText("Settings", useUnmergedTree = true).assertIsDisplayed()
    }

    @Test
    fun connectedHeader_refreshIsOneReachableButtonThatAnnouncesProgress() {
        val loading = mutableStateOf(false)
        var refreshes = 0
        setContentWithFontScale(2f) {
            CongregationAssistantTheme(darkTheme = false) {
                ConnectedAppHeader(
                    congregationName = "Riverside North Congregation",
                    tab = AppTab.SCHEDULE,
                    onRefresh = { refreshes += 1 },
                    refreshing = loading.value,
                )
            }
        }

        val refresh = composeRule.onNode(
            hasContentDescription("Refresh schedule") and hasClickAction(),
        )
        refresh.assertIsDisplayed()
        val bounds = refresh.getUnclippedBoundsInRoot()
        // The header's bounds come back through a float transform (47.999996dp for 48dp on
        // some densities), so a hair of rounding is allowed.
        val minimum = 48.dp - 0.01.dp
        assertTrue(
            "Refresh must retain at least a 48dp touch target (was ${bounds.right - bounds.left} x ${bounds.bottom - bounds.top})",
            bounds.bottom - bounds.top >= minimum && bounds.right - bounds.left >= minimum,
        )
        refresh.performClick()
        composeRule.runOnIdle { assertEquals(1, refreshes) }

        composeRule.runOnUiThread { loading.value = true }
        composeRule.onNode(
            hasContentDescription("Refresh schedule") and
                SemanticsMatcher.expectValue(
                    SemanticsProperties.StateDescription,
                    "Refresh in progress",
                ),
        ).assertIsNotEnabled()
    }

    @Test
    fun connectedHeader_theNumberOnTheBellIsWholeAndMovesNothing() {
        val unread = mutableIntStateOf(0)
        val fontScale = mutableFloatStateOf(1f)
        val dark = mutableStateOf(false)
        val badgeColor = mutableStateOf(Color.Unspecified)
        var opened = 0
        composeRule.setContent {
            CompositionLocalProvider(LocalDensity provides Density(LocalDensity.current.density, fontScale.floatValue)) {
                CongregationAssistantTheme(darkTheme = dark.value) {
                    badgeColor.value = MaterialTheme.colorScheme.error
                    ConnectedAppHeader(
                        congregationName = "Riverside North Congregation",
                        tab = AppTab.SCHEDULE,
                        onRefresh = {},
                        inboxUnreadCount = unread.intValue,
                        onOpenInbox = { opened += 1 },
                    )
                }
            }
        }

        val bell = composeRule.onNode(hasContentDescription("Inbox") and hasClickAction())
        val number = composeRule.onNodeWithTag(INBOX_NUMBER_TAG)
        // Nothing unread: no number, and nothing said of one.
        number.assertDoesNotExist()
        assertNull(bell.fetchSemanticsNode().config.getOrNull(SemanticsProperties.StateDescription))
        val places = mutableListOf<DpRect>()
        val heights = mutableMapOf<Float, Dp>()
        for (scale in listOf(1f, 1.3f, 2f)) {
            for ((count, said) in listOf(1 to "1 unread update", 16 to "16 unread updates", 150 to "150 unread updates")) {
                composeRule.runOnIdle {
                    fontScale.floatValue = scale
                    unread.intValue = count
                    dark.value = !dark.value
                }
                bell.assert(hasStateDescription(said)).assertHeightIsAtLeast(Dimens.minTouchTarget)
                val button = bell.getUnclippedBoundsInRoot().also(places::add)
                val badge = number.getUnclippedBoundsInRoot()
                heights[scale] = badge.bottom - badge.top
                val refresh = composeRule.onNode(hasContentDescription("Refresh schedule") and hasClickAction()).getUnclippedBoundsInRoot()
                assertTrue("$count at $scale must stay off the refresh button", badge.right <= refresh.left + 0.5.dp)
                assertTrue("$count at $scale must stay in the header", badge.top >= 0.dp && badge.left >= 0.dp)
                // Its own colour reaches both of its ends: nothing cuts it off.
                val header = composeRule.onRoot().captureToImage().toPixelMap()
                with(composeRule.density) {
                    val middle = ((badge.top + badge.bottom) / 2).roundToPx()
                    for (x in listOf(badge.left.roundToPx() + 1, badge.right.roundToPx() - 2)) {
                        assertEquals("$count at $scale is cut off", badgeColor.value.toArgb(), header[x, middle].toArgb())
                    }
                }
                bell.performClick()
            }
        }
        composeRule.runOnIdle { assertEquals("Each press opens the Inbox", 9, opened) }
        assertEquals("The bell stays where it is", 1, places.map { it.left to it.right }.distinct().size)
        // At the largest text it is no bigger than at 130%, or it would cover the bell.
        assertEquals(heights.getValue(1.3f).value, heights.getValue(2f).value, 0.5f)
    }

    @Test
    fun administratorNavigation_groupsSevenScreensIntoFiveReadableSlots() {
        var selected: AppTab? = null
        var openedMore = false
        val screen = mutableStateOf(NavigationScreen(widthDp = 411f, fontScale = 2f))
        val buttonsBesideTheBar = mutableStateOf(false)
        val tabs = mutableStateOf(AppTab.entries.toList())
        setNavigationBarContent(screen) {
            AppNavigationBar(
                tabs = tabs.value,
                selectedTab = AppTab.SCHEDULE,
                onSelect = { selected = it },
                onOpenMore = { openedMore = true },
                windowInsets = if (buttonsBesideTheBar.value) {
                    WindowInsets(right = 48.dp)
                } else {
                    NavigationBarDefaults.windowInsets
                },
            )
        }
        val slots = listOf("Overview", "Schedule", "Maps", "People", "More")

        // Five slots share the bar, so a narrow phone shrinks even normal-size labels a little.
        assertNavigationLabelsFitEverySize(screen, slots)
        screen.value = NavigationScreen(widthDp = 320f, fontScale = 1f)
        assertTrue("Five slots on a 320dp phone need labels below 100%", assertNavigationLabelsWhole(slots, screen.value) < 1f)
        // A small phone held sideways has room for 200%, until Android's buttons take 48dp beside the bar.
        screen.value = NavigationScreen(widthDp = 620f, fontScale = 2f)
        assertEquals(2f, assertNavigationLabelsWhole(slots, screen.value), 0f)
        buttonsBesideTheBar.value = true
        assertTrue("The buttons' room is left out", assertNavigationLabelsWhole(slots, screen.value) < 2f)
        buttonsBesideTheBar.value = false
        composeRule.onNodeWithText("Directory", useUnmergedTree = true).assertDoesNotExist()

        // A talk coordinator's bar has room for Service, and Public talks is under More.
        tabs.value = availableTabs(listOf("schedule:read", "assignments:self"), administrator = true)
        composeRule.onNodeWithContentDescription("Field service").assertExists()
        composeRule.onNodeWithContentDescription("More").assertExists()
        assertNavigationLabelsFitEverySize(screen, listOf("Overview", "Schedule", "Service", "More"))
        // Linked to nobody, a Coordinator has an Overview too; requests and connect links are under More.
        tabs.value = availableTabs(listOf("schedule:read"), administrator = true, canSeeRequests = true, canManageConnectLinks = true)
        composeRule.onNodeWithContentDescription("More").assertExists()
        assertNavigationLabelsFitEverySize(screen, listOf("Overview", "Schedule", "More"))
        tabs.value = AppTab.entries.toList()

        screen.value = NavigationScreen(widthDp = 411f, fontScale = 2f)
        composeRule.onNodeWithContentDescription("People: directory, families and emergency info").performClick()
        composeRule.runOnIdle { assertEquals(AppTab.DIRECTORY, selected) }
        // More also has rows that are not screens of their own, so its name lists nothing.
        composeRule.onNodeWithContentDescription("More").performClick()
        composeRule.runOnIdle { assertTrue(openedMore) }
    }

    @Test
    fun moreScreen_listsEachScreenAsOneLargeTappableRow() {
        val opened = mutableListOf<MoreEntry>()
        var refreshed = 0
        setContentWithFontScale(2f) {
            CongregationAssistantTheme(darkTheme = false) {
                MoreScreen(
                    groups = moreGroups(
                        tabs = listOf(
                            AppTab.REQUESTS, AppTab.FIELD_SERVICE, AppTab.PUBLIC_WITNESSING, AppTab.PUBLIC_TALKS,
                            AppTab.HALL_DUTIES, AppTab.MESSAGES, AppTab.SETTINGS,
                        ),
                        openRequests = 2,
                        facts = moreFacts(administrator = true, extras = setOf(MoreEntry.AWAY_DATES, MoreEntry.EMERGENCY_INFO)),
                    ),
                    onOpen = { opened += it },
                    onRefresh = { refreshed += 1 },
                )
            }
        }

        listOf("Meetings", "Field service", "Congregation", "For you", "This app").forEach { group ->
            composeRule.onNode(hasText(group) and isHeading()).performScrollTo().assertIsDisplayed()
        }
        // Every row is one button with its name and what is known about it, whole at 200% text.
        listOf(
            MoreEntry.REQUESTS to listOf("Requests", "2 waiting"),
            MoreEntry.PUBLIC_TALKS to listOf("Public talks"),
            MoreEntry.REPORTS to listOf("Reports", "61 of 79 in"),
            MoreEntry.PUBLIC_WITNESSING to listOf("Public witnessing", "2 shifts booked"),
            MoreEntry.NOTICE_BOARD to listOf("Notice board", "3 up now"),
            MoreEntry.HALL_CLEANING to listOf("Hall cleaning", "Lakeside Congregation"),
            MoreEntry.AWAY_DATES to listOf("Away dates"),
            MoreEntry.EMERGENCY_INFO to listOf("Emergency info", "Your family"),
            MoreEntry.SETTINGS to listOf("Settings"),
        ).forEach { (entry, words) ->
            val row = composeRule.onNodeWithTag(moreRowTag(entry)).performScrollTo()
            row.assertIsDisplayed().assertHasClickAction().assertHeightIsAtLeast(Dimens.minTouchTarget)
            assertEquals(words, row.fetchSemanticsNode().config[SemanticsProperties.Text].map { it.text })
            words.forEach { word ->
                val layouts = mutableListOf<TextLayoutResult>()
                assertTrue(
                    composeRule.onNode(hasText(word) and hasAnyAncestor(hasTestTag(moreRowTag(entry))), useUnmergedTree = true)
                        .fetchSemanticsNode().config[SemanticsActions.GetTextLayoutResult].action?.invoke(layouts) == true,
                )
                val layout = layouts.single()
                assertFalse("$word must not be cut short", (0 until layout.lineCount).any(layout::isLineEllipsized))
                assertFalse("$word must keep its height", layout.didOverflowHeight)
            }
            row.performClick()
        }
        composeRule.runOnIdle {
            assertEquals(
                listOf(
                    MoreEntry.REQUESTS, MoreEntry.PUBLIC_TALKS, MoreEntry.REPORTS, MoreEntry.PUBLIC_WITNESSING,
                    MoreEntry.NOTICE_BOARD, MoreEntry.HALL_CLEANING, MoreEntry.AWAY_DATES, MoreEntry.EMERGENCY_INFO,
                    MoreEntry.SETTINGS,
                ),
                opened,
            )
            assertEquals(0, refreshed)
        }
    }

    @Test
    fun moreScreen_aPublishersRowsStayReadableInTheDark() {
        val opened = mutableListOf<MoreEntry>()
        setContentWithFontScale(2f) {
            CongregationAssistantTheme(darkTheme = true) {
                MoreScreen(
                    groups = moreGroups(
                        tabs = listOf(AppTab.MESSAGES, AppTab.SETTINGS),
                        openRequests = null,
                        facts = moreFacts(administrator = false, extras = MoreEntry.entries.toSet()),
                    ),
                    onOpen = { opened += it },
                )
            }
        }

        listOf("Congregation", "For you", "This app").forEach { group ->
            composeRule.onNode(hasText(group) and isHeading()).performScrollTo().assertIsDisplayed()
        }
        composeRule.onNode(hasText("Pioneer hours") and hasText("32 of 50") and hasClickAction()).performScrollTo().assertIsDisplayed()
        composeRule.onNode(hasText("Talk outlines") and hasClickAction()).performScrollTo().performClick()
        composeRule.onNode(hasText("Reminders") and hasText("On") and hasClickAction()).performScrollTo().performClick()
        composeRule.onNode(hasText("Text size") and hasText("Default") and hasClickAction()).performScrollTo().performClick()
        composeRule.runOnIdle {
            assertEquals(listOf(MoreEntry.TALK_OUTLINES, MoreEntry.REMINDERS, MoreEntry.TEXT_SIZE), opened)
        }
    }

    private fun moreFacts(administrator: Boolean, extras: Set<MoreEntry>) = MoreFacts(
        administrator = administrator,
        extras = extras,
        nextPublicTalk = null,
        attendanceToEnter = false,
        nextSpecialEvent = null,
        reports = AdminOverviewReports(month = 12, year = 2029, received = 61, expected = 79),
        shiftsBooked = 2,
        noticesUp = 3,
        noticesToApprove = null,
        hallCleaning = "Lakeside Congregation",
        groupVisitsOnly = false,
        pioneerMonth = PioneerHoursSummary(year = 2030, month = 1, doneMinutes = 32 * 60, goalMinutes = 50 * 60),
        remindersOn = true,
        textSize = "Default",
    )

    @Test
    fun noticeBoard_aReaderSeesEveryNoticeAndOpensOneInFull() {
        val opened = mutableListOf<String>()
        val files = mutableListOf<String>()
        var refreshed = 0
        val messages = mutableStateOf<CongregationMessages?>(
            CongregationMessages(
                listOf(
                    testMessage().copy(
                        title = "Accounts",
                        category = "letters",
                        attachments = listOf(NoticeAttachment("f-1", "Letter.pdf", "application/pdf", 2048L)),
                    ),
                    testMessage().copy(id = "m-2", title = "Parking", body = List(40) { "Park behind the hall." }.joinToString(" ")),
                ),
                canSend = false,
                version = "a".repeat(32),
                // WordPress names the groups, and so that it has the Notice board, only to those who post.
                noticeBoard = false,
            ),
        )
        setContentWithFontScale(2f) {
            CongregationAssistantTheme(darkTheme = false) {
                NoticeBoardScreen(
                    messages = messages.value,
                    loading = false,
                    onRefresh = { refreshed += 1 },
                    onOpenFile = { _, file -> files += file.fileName },
                    openingFile = null,
                    openedNoticeIds = emptySet(),
                    onOpenNotice = { opened += it },
                )
            }
        }

        val list = composeRule.onNode(hasScrollAction())
        // Nothing is wrong with a board they only read, and it is not a saved copy.
        composeRule.onNodeWithText(MESSAGES_UPDATE_MESSAGE).assertDoesNotExist()
        composeRule.onNodeWithText(SAVED_NOTICES_MESSAGE).assertDoesNotExist()
        // Two categories: one can be chosen.
        composeRule.onNode(hasText("Letters") and hasClickAction()).performClick()
        list.performScrollToNode(hasText("Accounts"))
        composeRule.onNodeWithText("Parking").assertDoesNotExist()
        list.performScrollToNode(hasText("All"))
        composeRule.onNode(hasText("All") and hasClickAction()).performClick()
        // Nothing to post, change or turn off for someone who only reads.
        composeRule.onNodeWithTag(MESSAGE_FIELD_TAG).assertDoesNotExist()
        listOf("Turn off", "Edit", "Change", "Pin").forEach { composeRule.onNodeWithText(it).assertDoesNotExist() }
        val withFile = hasContentDescription("Open notice and file: Accounts")
        list.performScrollToNode(withFile)
        composeRule.onNode(withFile).performClick()
        composeRule.onNode(hasText("PDF document") and hasAnyAncestor(isDialog())).performScrollTo().performClick()
        composeRule.runOnIdle { assertEquals(listOf("Letter.pdf"), files) }
        // The notice stays open while its file is fetched.
        composeRule.onNode(hasText("Close") and hasClickAction()).performClick()

        // A long notice opens in full; that counts as opened, and it stays on the board.
        val readAll = hasContentDescription("Read all: Parking")
        list.performScrollToNode(readAll)
        composeRule.onNode(readAll).performClick()
        composeRule.onNode(isDialog()).assertExists()
        composeRule.runOnIdle { assertEquals(listOf("m-1", "m-2"), opened) }
        composeRule.onNode(hasText("Close") and hasClickAction()).performClick()
        composeRule.onNode(isDialog()).assertDoesNotExist()
        list.performScrollToNode(hasText("Parking"))

        // Not loaded says so; it never says that there are none.
        composeRule.runOnUiThread { messages.value = null }
        composeRule.onNodeWithText(NOTICES_NOT_LOADED_MESSAGE).assertIsDisplayed()
        composeRule.onNode(hasText("Try again") and hasClickAction()).performScrollTo().performClick()
        composeRule.runOnIdle { assertEquals(1, refreshed) }
    }

    @Test
    fun noticeBoard_aShortNoticeIsMarkedAsReadWithoutOpeningIt() {
        val marked = mutableListOf<String>()
        val opened = mutableStateOf(setOf("m-3"))
        val savedCopy = mutableStateOf(false)
        val messages = CongregationMessages(
            listOf(
                testMessage().copy(title = "Parking", body = "Park behind the hall."),
                testMessage().copy(id = "m-2", title = "Accounts", body = "The accounts were read."),
                testMessage().copy(id = "m-3", title = "Cleaning", body = "Bring gloves."),
                testMessage().copy(id = "m-4", title = "Convention", body = List(40) { "Take the early train." }.joinToString(" ")),
                testMessage().copy(
                    id = "m-5",
                    title = "Letter",
                    attachments = listOf(NoticeAttachment("f-1", "Letter.pdf", "application/pdf", 2048L)),
                ),
            ),
            canSend = false,
            version = "a".repeat(32),
        )
        setContentWithFontScale(2f) {
            CongregationAssistantTheme(darkTheme = true) {
                NoticeBoardScreen(
                    messages = messages,
                    loading = false,
                    onRefresh = {},
                    onOpenFile = { _, _ -> },
                    openingFile = null,
                    openedNoticeIds = opened.value,
                    onOpenNotice = { id ->
                        marked += id
                        opened.value += id
                    },
                    savedCopy = savedCopy.value,
                )
            }
        }

        val list = composeRule.onNode(hasScrollAction())
        fun markAsRead(title: String) = hasContentDescription("Mark as read: $title")
        fun inCard(title: String) = hasAnySibling(hasText(title) and isHeading())
        fun saysRead(title: String) = hasText("Read") and inCard(title)
        list.performScrollToNode(markAsRead("Parking"))
        composeRule.onNode(saysRead("Parking")).assertDoesNotExist()
        assertStartsUnder(
            hasText("Parking") and isHeading(),
            hasText("Mark as read") and hasAnyAncestor(markAsRead("Parking")),
        )
        // Its two dates each have their own line, so neither is cut in the middle.
        composeRule.onNode(hasText("Shows until", substring = true) and inCard("Parking"))
            .assert(!hasText("Sent", substring = true))
        composeRule.onNode(markAsRead("Parking")).assertIsDisplayed()
            .assertTextEquals("Mark as read")
            .assertHeightIsAtLeast(Dimens.minTouchTarget)
            .performClick()
        composeRule.runOnIdle { assertEquals(listOf("m-1"), marked) }
        // The button goes and the notice stays, with the focus on its heading, which says what happened.
        composeRule.onNode(markAsRead("Parking")).assertDoesNotExist()
        composeRule.onNode(hasText("Parking") and isHeading()).assertIsFocused().assert(hasStateDescription("Marked as read"))
        composeRule.onNodeWithText("Park behind the hall.").assertExists()
        // "Read" stands where the button was, as on one opened before; the others are as they were.
        composeRule.onNode(saysRead("Parking")).assertExists()
        list.performScrollToNode(markAsRead("Accounts"))
        composeRule.onNode(hasText("Accounts") and isHeading()).assert(!hasStateDescription("Marked as read"))
        composeRule.onNode(saysRead("Accounts")).assertDoesNotExist()
        list.performScrollToNode(saysRead("Cleaning"))
        composeRule.onNode(saysRead("Cleaning")).assertIsDisplayed()
        composeRule.onNode(markAsRead("Cleaning")).assertDoesNotExist()
        composeRule.onNode(hasText("Cleaning") and isHeading()).assert(!hasStateDescription("Marked as read"))
        // A long one and one with a file have more to open: their own button does that, and then they are read too.
        list.performScrollToNode(hasContentDescription("Read all: Convention"))
        composeRule.onNode(markAsRead("Convention")).assertDoesNotExist()
        composeRule.onNode(saysRead("Convention")).assertDoesNotExist()
        composeRule.runOnIdle { opened.value += "m-4" }
        list.performScrollToNode(saysRead("Convention"))
        composeRule.onNode(hasContentDescription("Read all: Convention")).assertExists()
        list.performScrollToNode(hasContentDescription("Open notice and file: Letter"))
        composeRule.onNode(markAsRead("Letter")).assertDoesNotExist()

        // Without a connection the board says that it is a saved copy, and a notice can still be marked.
        composeRule.runOnIdle { savedCopy.value = true }
        list.performScrollToIndex(0)
        composeRule.onNodeWithText(SAVED_NOTICES_MESSAGE).assertIsDisplayed()
        list.performScrollToNode(markAsRead("Accounts"))
        composeRule.onNode(markAsRead("Accounts")).performClick()
        composeRule.runOnIdle { assertEquals(listOf("m-1", "m-2"), marked) }
    }

    @Test
    fun noticeBoard_anElderTakesBackWhatWaitsAndSendsItAgain() {
        val waiting = noticeProposal().copy(mine = true)
        val answered = AnsweredNoticeProposal(
            id = "p-old", isChange = false, title = "Parking", authorName = "Eli Elder", mine = true, approved = false,
            createdAt = "2040-06-02 08:00:00", resolvedAt = "2040-06-02 09:00:00", resolvedByName = "Sam Secretary",
        )
        val approvals = mutableStateOf<NoticeApprovals?>(elderApprovals(waiting, answered = listOf(answered)))
        val takenBack = mutableListOf<String>()
        val sent = mutableListOf<Triple<NoticeProposalAttempt, NoticeDraft, String?>>()
        setEldersBoard(
            approvals,
            NoticeApprovalActions(
                onSend = { attempt, draft, noticeId -> sent += Triple(attempt, draft, noticeId) },
                onTakeBack = { takenBack += it },
                onTakenBackShown = { approvals.value = approvals.value?.copy(takenBack = emptyList()) },
            ),
        )
        val list = composeRule.onNode(hasScrollAction())

        // Only they and those who approve can read it here: it stands apart from what is up.
        list.performScrollToNode(hasText(WAITING_FOR_APPROVAL))
        composeRule.onNode(hasText(WAITING_FOR_APPROVAL) and isHeading()).assertIsDisplayed()
        val takeBack = hasContentDescription("Take back: Hall cleaning")
        list.performScrollToNode(hasTestTag(waitingNoticeTag("p-1")))
        composeRule.onNodeWithText("14 days from the day it is approved").assertExists()
        // An elder does not answer their own.
        listOf("Approve", "Not approved").forEach { composeRule.onNode(hasText(it) and hasClickAction()).assertDoesNotExist() }
        composeRule.onNode(takeBack).performScrollTo().assertHeightIsAtLeast(Dimens.minTouchTarget).performClick()
        composeRule.runOnIdle {
            assertEquals(listOf("p-1"), takenBack)
            approvals.value = approvals.value?.copy(saving = true, takingBack = "p-1")
        }
        composeRule.onNode(takeBack).assertDoesNotExist()
        composeRule.onNode(hasContentDescription("Taking back…: Hall cleaning")).assertIsNotEnabled()

        // It waits no more: its text is in the form, at the top, with the focus on the heading.
        composeRule.runOnIdle {
            approvals.value = elderApprovals(answered = listOf(answered)).copy(takenBack = listOf(NoticeTakenBack(waiting, null)))
        }
        composeRule.onNode(hasText("Write a notice") and isHeading()).assertIsDisplayed().assertIsFocused()
        composeRule.onNodeWithText(TAKEN_BACK_NOTE).assertExists()
        composeRule.onNodeWithText(WAITING_FOR_APPROVAL).assertDoesNotExist()
        composeRule.onNodeWithTag(NOTICE_TITLE_FIELD_TAG).performScrollTo().assert(hasText("Hall cleaning"))
        composeRule.onNodeWithTag(MESSAGE_FIELD_TAG).performScrollTo().assert(hasText("Please bring gloves."))
        composeRule.onNodeWithTag(SEND_FOR_APPROVAL_BUTTON_TAG).performScrollTo().assertIsEnabled().performClick()
        composeRule.runOnIdle {
            val (attempt, draft, noticeId) = sent.single()
            assertTrue("WordPress takes the old id no more.", attempt.id != "p-1")
            assertEquals("Please bring gloves.", draft.body)
            assertNull(noticeId)
        }

        // What was answered is folded, and says by whom.
        list.performScrollToNode(hasTestTag(ANSWERED_NOTICES_TAG))
        composeRule.onNodeWithTag(ANSWERED_NOTICES_TAG).assertHeightIsAtLeast(Dimens.minTouchTarget)
            .assert(hasStateDescription("Closed")).performClick()
        composeRule.onNodeWithTag(ANSWERED_NOTICES_TAG).assert(hasStateDescription("Open"))
        composeRule.onNode(hasText("Not approved by Sam Secretary", substring = true)).performScrollTo().assertIsDisplayed()
    }

    @Test
    fun noticeBoard_anElderCorrectsWhatWasNotApprovedAndSendsItAgain() {
        val sentBefore = noticeProposal().copy(id = "p-old", mine = true)
        val declined = AnsweredNoticeProposal(
            id = "p-old", isChange = false, title = "Hall cleaning", authorName = "Eli Elder", mine = true, approved = false,
            createdAt = "2040-06-02 08:00:00", resolvedAt = "2040-06-02 09:00:00", resolvedByName = "Sam Secretary",
            reason = "Please add the time.", sent = sentBefore, resent = false,
        )
        val sent = mutableListOf<Pair<NoticeProposalAttempt, NoticeDraft>>()
        val approvals = mutableStateOf<NoticeApprovals?>(elderApprovals(answered = listOf(declined)))
        setEldersBoard(approvals, NoticeApprovalActions(onSend = { attempt, draft, _ -> sent += attempt to draft }))
        val list = composeRule.onNode(hasScrollAction())
        fun dialogButton(text: String) = composeRule.onNode(hasText(text) and hasClickAction() and hasAnyAncestor(isDialog()))
        fun revise() {
            val button = hasContentDescription("Revise and resend: Hall cleaning")
            list.performScrollToNode(hasTestTag(ANSWERED_NOTICES_TAG))
            composeRule.onNode(button).performScrollTo().assertHeightIsAtLeast(Dimens.minTouchTarget).performClick()
            composeRule.waitForIdle()
        }
        val cancel = hasText("Cancel") and hasClickAction()

        // Whoever comes from the alert reads why, without opening a list first.
        list.performScrollToNode(hasTestTag(ANSWERED_NOTICES_TAG))
        composeRule.onNodeWithTag(ANSWERED_NOTICES_TAG).assert(hasStateDescription("Open"))
        composeRule.onNode(hasText("Reason: Please add the time.")).performScrollTo().assertIsDisplayed()
        // The text is folded, and says whether it is.
        composeRule.onNodeWithText("Please bring gloves.").assertDoesNotExist()
        composeRule.onNode(hasContentDescription("What was sent: Hall cleaning")).performScrollTo()
            .assertHeightIsAtLeast(Dimens.minTouchTarget).assert(hasStateDescription("Closed")).performClick()
        composeRule.onNodeWithText("Please bring gloves.").performScrollTo().assertIsDisplayed()

        revise()
        composeRule.onNode(hasText("Write a notice") and isHeading()).assertIsDisplayed().assertIsFocused()
        composeRule.onNodeWithText("Not approved. Reason: Please add the time.").assertExists()
        // WordPress still has these words: closing them needs no question.
        composeRule.onNode(cancel).performScrollTo().performClick()
        composeRule.onNode(isDialog()).assertDoesNotExist()

        revise()
        composeRule.onNodeWithTag(MESSAGE_FIELD_TAG).performScrollTo().performTextReplacement("Saturday at 9:00.")
        composeRule.onNode(cancel).performScrollTo().performClick()
        composeRule.onNodeWithText("What you sent before stays under “Answered”.").assertIsDisplayed()
        dialogButton("Keep writing").performClick()
        // Pressed again, the button does not start over.
        revise()
        composeRule.onNodeWithTag(MESSAGE_FIELD_TAG).performScrollTo().assert(hasText("Saturday at 9:00."))
        composeRule.onNodeWithTag(SEND_FOR_APPROVAL_BUTTON_TAG).performScrollTo().performClick()
        composeRule.runOnIdle {
            val (attempt, draft) = sent.single()
            assertTrue("It is another notice.", attempt.id != "p-old")
            assertEquals(listOf("Hall cleaning", "Saturday at 9:00.", 14, "p-old"), listOf(draft.title, draft.body, draft.expiryDays, draft.revises))
            // It waits now: there is nothing left to correct, and it cannot be sent twice.
            approvals.value = elderApprovals(
                sentBefore.copy(id = attempt.id, body = "Saturday at 9:00.", revises = "p-old"),
                answered = listOf(declined.copy(resent = true)),
            ).copy(sentIds = setOf(attempt.id))
        }
        list.performScrollToNode(hasTestTag(ANSWERED_NOTICES_TAG))
        composeRule.onNodeWithTag(ANSWERED_NOTICES_TAG).assert(hasStateDescription("Closed")).performClick()
        composeRule.onNodeWithText(SENT_AGAIN_NOTE).performScrollTo().assertIsDisplayed()
        composeRule.onNode(hasContentDescription("Revise and resend: Hall cleaning")).assertDoesNotExist()
    }

    @Test
    fun noticeBoard_largeTextElderWritesANoticeAndAChangeForApproval() {
        val approvals = mutableStateOf<NoticeApprovals?>(elderApprovals())
        val sent = mutableListOf<Triple<NoticeProposalAttempt, NoticeDraft, String?>>()
        setEldersBoard(approvals, NoticeApprovalActions(onSend = { attempt, draft, noticeId -> sent += Triple(attempt, draft, noticeId) }))
        fun dialogButton(text: String) = composeRule.onNode(hasText(text) and hasClickAction() and hasAnyAncestor(isDialog()))
        val send = composeRule.onNodeWithTag(SEND_FOR_APPROVAL_BUTTON_TAG)
        val title = composeRule.onNodeWithTag(NOTICE_TITLE_FIELD_TAG)

        composeRule.onNodeWithTag(WRITE_NOTICE_BUTTON_TAG).assertIsDisplayed().assertHeightIsAtLeast(Dimens.minTouchTarget).performClick()
        composeRule.onNode(hasText("Write a notice") and isHeading()).assertIsDisplayed().assertIsFocused()
        // Pins and posting are not theirs, and this plugin takes no files with a new notice.
        listOf("Pin to the top", "Document or picture", "Files", "Post notice").forEach { composeRule.onNodeWithText(it).assertDoesNotExist() }
        composeRule.onNodeWithTag(MESSAGE_FIELD_TAG).performScrollTo().performTextInput("Bring a friend on Sunday.")
        send.performScrollTo().assertIsNotEnabled()
        title.performScrollTo().performTextInput("Sunday")
        // While the keyboard opens, the page moves, and a tap can land beside the button.
        Espresso.closeSoftKeyboard()
        // One group: which one has to be said.
        composeRule.onNode(hasText("Field service group") and hasClickAction()).performScrollTo().performClick()
        send.performScrollTo().assertIsNotEnabled()
        composeRule.onNode(hasText("Group 3") and hasClickAction()).performScrollTo().performClick()
        composeRule.onNodeWithText(APPROVAL_HELP).performScrollTo().assertIsDisplayed()

        // Nothing that is written goes without a question.
        composeRule.onNode(hasText("Cancel") and hasClickAction()).performScrollTo().performClick()
        dialogButton("Keep writing").performClick()
        title.performScrollTo().assert(hasText("Sunday"))
        send.performScrollTo().assertIsEnabled().performClick()
        val first = composeRule.runOnIdle {
            val (attempt, draft, noticeId) = sent.single()
            assertEquals(listOf("Sunday", "Bring a friend on Sunday.", "group", 4), listOf(draft.title, draft.body, draft.audienceType, draft.audienceGroupId))
            assertNull(noticeId)
            attempt
        }
        // The answer was lost: it stays in the form, and goes again as the same notice.
        composeRule.runOnIdle { approvals.value = approvals.value?.copy(failedTry = FailedNoticeTry(first, first.failed(IOException("offline")))) }
        title.performScrollTo().assert(hasText("Sunday"))
        send.performScrollTo().performClick()
        composeRule.runOnIdle {
            assertEquals(listOf(first.id, first.id), sent.map { it.first.id })
            approvals.value = elderApprovals(noticeProposal().copy(id = first.id, mine = true)).copy(sentIds = setOf(first.id))
        }
        title.assertDoesNotExist()

        // A change to one that is up, which stays as it is until then.
        val list = composeRule.onNode(hasScrollAction())
        val change = hasContentDescription("Change: Accounts")
        list.performScrollToNode(change)
        listOf("Turn off", "Pin").forEach { composeRule.onNode(hasText(it) and hasClickAction()).assertDoesNotExist() }
        composeRule.onNode(change).performClick()
        composeRule.onNode(hasText("Change this notice") and isHeading()).assertIsDisplayed().assertIsFocused()
        composeRule.onNodeWithTag(MESSAGE_FIELD_TAG).performScrollTo().performTextReplacement("Meeting moved to 6 pm.")
        Espresso.closeSoftKeyboard()
        composeRule.onNode(hasText("Keep the end date") and hasClickAction()).performScrollTo().assertIsSelected()
        composeRule.onNodeWithText(CHANGE_WAITS_HELP).performScrollTo().assertIsDisplayed()
        send.performScrollTo().performClick()
        composeRule.runOnIdle {
            val (attempt, draft, noticeId) = sent.last()
            assertEquals("m-1", noticeId)
            assertEquals(listOf(noticeRevision, null, "Meeting moved to 6 pm."), listOf(draft.revision, draft.expiryDays, draft.body))
            // Somebody else changes the notice: the form says so, and shows what it says now.
            assertTrue(attempt.id != first.id)
            approvals.value = elderApprovals().copy(revisions = mapOf("m-1" to laterRevision))
        }
        composeRule.onNodeWithText(NOTICE_CHANGED_NOTE).performScrollTo().assertIsDisplayed()
        composeRule.onNode(hasText("The notice now") and isHeading()).assertExists()
        send.performScrollTo().performClick()
        composeRule.runOnIdle { assertEquals(laterRevision, sent.last().second.revision) }
        // It is on the board as it was, and no second change of it can be written meanwhile.
        composeRule.runOnIdle {
            val sentChange = noticeProposal().copy(id = sent.last().first.id, noticeId = "m-1", title = "Accounts", expiryDays = null, mine = true)
            approvals.value = elderApprovals(sentChange).copy(sentIds = setOf(sentChange.id))
        }
        list.performScrollToNode(hasText("Your change waits for approval."))
        composeRule.onNode(change).assertDoesNotExist()
    }

    @Test
    fun noticeBoard_anElderTakesTheTextOffANoticeThatHasADocument() {
        val approvals = mutableStateOf<NoticeApprovals?>(elderApprovals())
        val sent = mutableListOf<NoticeDraft>()
        val file = NoticeAttachment("f-1", "Accounts.pdf", "application/pdf", 2048L)
        setEldersBoard(
            approvals,
            NoticeApprovalActions(onSend = { _, draft, _ -> sent += draft }),
            notice = testMessage().copy(title = "Accounts", attachments = listOf(file)),
        )
        val text = composeRule.onNodeWithTag(MESSAGE_FIELD_TAG)
        val send = composeRule.onNodeWithTag(SEND_FOR_APPROVAL_BUTTON_TAG)

        // A new one has no document until one is added, which this plugin does not take.
        composeRule.onNodeWithTag(WRITE_NOTICE_BUTTON_TAG).performClick()
        composeRule.onNodeWithTag(NOTICE_TITLE_FIELD_TAG).performScrollTo().performTextInput("Sunday")
        text.performScrollTo().assert(hasText("Notice"))
        send.performScrollTo().assertIsNotEnabled()
        composeRule.onNodeWithTag(NOTICE_TITLE_FIELD_TAG).performScrollTo().performTextClearance()
        composeRule.onNode(hasText("Cancel") and hasClickAction()).performScrollTo().performClick()

        val change = hasContentDescription("Change: Accounts")
        composeRule.onNode(hasScrollAction()).performScrollToNode(change)
        composeRule.onNode(change).performClick()
        text.performScrollTo().assert(hasText("Text (optional)")).performTextClearance()
        // Its document stays on the notice: a change neither shows nor takes one.
        composeRule.onNodeWithText("Add files").assertDoesNotExist()
        send.performScrollTo().assertIsEnabled().performClick()
        composeRule.runOnIdle {
            assertEquals("", sent.single().body)
            val waits = noticeProposal().copy(noticeId = "m-1", title = "Accounts", body = "", expiryDays = null, mine = true)
            approvals.value = elderApprovals(waits)
        }
        // It waits, and says in words that it has no text.
        composeRule.onNode(hasScrollAction()).performScrollToNode(hasTestTag(waitingNoticeTag("p-1")))
        composeRule.onNode(hasText(ONLY_FILE_TEXT) and hasAnyAncestor(hasTestTag(waitingNoticeTag("p-1")))).performScrollTo().assertIsDisplayed()
    }

    @Test
    fun noticeBoard_anElderSendsADocumentWithATitle() {
        val pdf = NoticeFile("Hall-cleaning-in-June.pdf", "application/pdf", ByteArray(2048))
        val sentBefore = NoticeAttachment("file-7", "Hall-cleaning-in-May.pdf", "application/pdf", 2048L)
        val limits = NoticeFileLimits(true, "", 8L * 1024 * 1024, 11L * 1024 * 1024, maxAttachments = 3)
        fun board(vararg waiting: NoticeProposal) = elderApprovals(*waiting).let { it.copy(list = it.list?.copy(fileLimits = limits)) }
        val form = ProposalForm()
        val approvals = mutableStateOf<NoticeApprovals?>(board())
        val sent = mutableListOf<NoticeDraft>()
        val opened = mutableListOf<Pair<String, String>>()
        setEldersBoard(
            approvals,
            NoticeApprovalActions(
                onSend = { _, draft, _ -> sent += draft },
                onTakenBackShown = { approvals.value = approvals.value?.copy(takenBack = emptyList()) },
                onOpenFile = { id, file -> opened += id to file.id },
                onDropFile = { _, _ -> approvals.value = approvals.value?.copy(files = emptyMap()) },
            ),
            writing = mutableStateOf(listOf(form)),
        )
        val text = composeRule.onNodeWithTag(MESSAGE_FIELD_TAG)
        val send = composeRule.onNodeWithTag(SEND_FOR_APPROVAL_BUTTON_TAG)
        fun remove(name: String) = composeRule.onNode(hasContentDescription("Remove $name")).performScrollTo()
            .assertHeightIsAtLeast(Dimens.minTouchTarget).performClick()

        val tops = listOf(composeRule.onNodeWithTag(NOTICE_TITLE_FIELD_TAG), composeRule.onNodeWithText("Document or picture"), text)
            .map { it.getUnclippedBoundsInRoot().top }
        assertEquals("The title, the document, then the text.", tops.sorted(), tops)
        composeRule.onNodeWithTag(NOTICE_TITLE_FIELD_TAG).performScrollTo().performTextInput("June")
        // The keyboard that is still opening would bring the title back into view under the next lines.
        Espresso.closeSoftKeyboard()
        composeRule.onNode(hasText("Add files") and hasClickAction()).performScrollTo().assertIsDisplayed().assertHeightIsAtLeast(Dimens.minTouchTarget)
        text.performScrollTo().assert(hasText("Notice"))
        composeRule.onNodeWithText(TEXT_OR_DOCUMENT_NOTE).performScrollTo().assertIsDisplayed()
        send.performScrollTo().assertIsNotEnabled()

        composeRule.runOnIdle { approvals.value = board().copy(files = mapOf(form.id to listOf(pdf))) }
        composeRule.onNodeWithText("Hall-cleaning-in-June.pdf (2 KB)").performScrollTo().assertIsDisplayed()
        text.performScrollTo().assert(hasText("Text (optional)"))
        send.performScrollTo().assertIsEnabled().performClick()
        composeRule.runOnIdle { assertEquals(listOf("June", "", listOf(pdf)), sent.single().let { listOf(it.title, it.body, it.files) }) }
        remove("Hall-cleaning-in-June.pdf")
        send.performScrollTo().assertIsNotEnabled()

        // One that was taken back has its document still, until that is removed.
        composeRule.runOnIdle {
            val back = noticeProposal().copy(body = "", attachments = listOf(sentBefore))
            approvals.value = board().copy(takenBack = listOf(NoticeTakenBack(back, null)))
        }
        composeRule.onNodeWithText(TAKEN_BACK_NOTE).performScrollTo().assertIsDisplayed()
        send.performScrollTo().assertIsEnabled().performClick()
        composeRule.runOnIdle { assertEquals(listOf("file-7"), sent.last().keptFiles) }
        remove("Hall-cleaning-in-May.pdf")
        send.performScrollTo().assertIsNotEnabled()

        // One that waits shows its document to whoever reads it.
        composeRule.runOnIdle { approvals.value = board(noticeProposal().copy(mine = true, body = "", attachments = listOf(sentBefore))) }
        composeRule.onNode(hasScrollAction()).performScrollToNode(hasTestTag(waitingNoticeTag("p-1")))
        composeRule.onNode(hasText("PDF document") and hasClickAction()).performScrollTo()
            .assertIsDisplayed().assertHeightIsAtLeast(Dimens.minTouchTarget).performClick()
        composeRule.runOnIdle { assertEquals(listOf("p-1" to "file-7"), opened) }
    }

    @Test
    fun noticeBoard_anElderReadsThatTheFilesWentWithAClosedApp() {
        val limits = NoticeFileLimits(true, "", 8L * 1024 * 1024, 11L * 1024 * 1024, maxAttachments = 3)
        val ready = elderApprovals().let { it.copy(list = it.list?.copy(fileLimits = limits)) }
        val pdf = NoticeFile("Hall-cleaning-in-June.pdf", "application/pdf", ByteArray(2048))
        val approvals = mutableStateOf<NoticeApprovals?>(ready.copy(list = null, reading = true))
        val form = ProposalForm(words = NoticeForm(title = "June", text = "Please come."), written = true, lost = listOf(pdf.picked))
            .let { it.copy(attempt = it.attempt.sending(it.draft())) }
        setEldersBoard(approvals, NoticeApprovalActions(), writing = mutableStateOf(listOf(form)))
        val note = composeRule.onNodeWithText("Your phone closed the app, and the file went with it. Add it again: Hall-cleaning-in-June.pdf.")
        val send = composeRule.onNodeWithTag(SEND_FOR_APPROVAL_BUTTON_TAG)

        note.performScrollTo().assertIsDisplayed()
        composeRule.onNodeWithText(MAY_BE_SENT_NOTE).performScrollTo().assertIsDisplayed()
        // Not before it is known whether it waits already.
        send.performScrollTo().assertIsNotEnabled()
        composeRule.runOnIdle { approvals.value = ready }
        send.performScrollTo().assertIsEnabled()

        composeRule.runOnIdle { approvals.value = ready.copy(files = mapOf(form.id to listOf(pdf))) }
        composeRule.onNodeWithText("Hall-cleaning-in-June.pdf (2 KB)").performScrollTo().assertIsDisplayed()
        note.assertDoesNotExist()
        composeRule.onNodeWithText(MAY_BE_SENT_NOTE).assertDoesNotExist()
    }

    @Test
    fun noticeBoard_theCoordinatorAnswersWhatWaitsAfterAQuestion() {
        val new = noticeProposal()
        val now = NoticeAsItIs(
            title = "Accounts", body = "Meeting moved to 7 pm.", category = "general", audienceType = "all", audienceGroupId = null,
            audienceLabel = "All publishers", expiresAt = "2040-06-10 08:00:00", isStanding = false,
        )
        val change = new.copy(
            id = "p-2", noticeId = "m-1", title = "Accounts", body = "Meeting moved to 6 pm.", category = "general",
            audienceType = "all", audienceGroupId = null, audienceLabel = "All publishers", expiryDays = null, current = now,
        )
        val outdated = change.copy(id = "p-3", title = "Letter", current = now.copy(title = "Letter"), outdated = true)
        val approvals = mutableStateOf(
            NoticeApprovals(
                canApprove = true,
                list = noticeProposals(listOf(new, change, outdated), canApprove = true).copy(reasonMaxChars = 20),
            ),
        )
        val answers = mutableListOf<Triple<String, Boolean, String?>>()
        setContentWithFontScale(2f) {
            CongregationAssistantTheme(darkTheme = true) {
                SendMessageScreen(
                    messages = postingBoard(testMessage().copy(title = "Accounts")).copy(canApprove = true),
                    writing = rememberNoticeForms(0, emptyList(), saving = false),
                    loading = false,
                    sending = false,
                    onRefresh = {},
                    onPost = { _, _ -> },
                    onChange = { _, _ -> },
                    onSetPinned = { _, _ -> },
                    onTurnOff = {},
                    files = emptyList(),
                    onAddFiles = { _, _, _ -> },
                    onDropFile = {},
                    onRemoveFile = { _, _ -> },
                    onOpenFile = { _, _ -> },
                    openingFile = null,
                    openedNoticeIds = emptySet(),
                    approvals = approvals.value,
                    approvalActions = NoticeApprovalActions(onDecide = { id, approve, reason -> answers += Triple(id, approve, reason) }),
                )
            }
        }
        fun dialogButton(text: String) = composeRule.onNode(hasText(text) and hasClickAction() and hasAnyAncestor(isDialog()))
        fun inCard(id: String, matcher: SemanticsMatcher) = composeRule.onNode(matcher and hasAnyAncestor(hasTestTag(waitingNoticeTag(id))))
        val list = composeRule.onNode(hasScrollAction())

        // It is the first thing on their board, above the form.
        composeRule.onNode(hasText(WAITING_FOR_APPROVAL) and isHeading()).assertIsDisplayed()
        list.performScrollToNode(hasTestTag(waitingNoticeTag("p-1")))
        inCard("p-1", hasText("From Eli Elder")).assertExists()
        inCard("p-1", hasText("Please bring gloves.")).assertExists()
        val approve = hasContentDescription("Approve: Hall cleaning")
        composeRule.onNode(approve).performScrollTo().assertHeightIsAtLeast(Dimens.minTouchTarget).performClick()
        composeRule.onNodeWithText("Approve this notice?").assertIsDisplayed()
        dialogButton("Cancel").performClick()
        composeRule.runOnIdle { assertTrue("Cancel answers nothing.", answers.isEmpty()) }
        composeRule.onNode(approve).performScrollTo().performClick()
        dialogButton("Approve").performClick()
        composeRule.runOnIdle { assertEquals(listOf<Triple<String, Boolean, String?>>(Triple("p-1", true, null)), answers) }

        // A change says what the notice says now, and in words what would be another.
        list.performScrollToNode(hasTestTag(waitingNoticeTag("p-2")))
        listOf("Now", "After the change").forEach { inCard("p-2", hasText(it) and isHeading()).assertExists() }
        inCard("p-2", hasText("Text (changed)") and hasText("Meeting moved to 6 pm.")).assertExists()
        inCard("p-2", hasText("Text") and hasText("Meeting moved to 7 pm.")).assertExists()
        inCard("p-2", hasText("Title (changed)")).assertDoesNotExist()
        composeRule.onNode(hasContentDescription("Not approved: Accounts")).performScrollTo().performClick()
        val reason = composeRule.onNodeWithTag(NOTICE_REASON_FIELD_TAG)
        reason.performScrollTo().performTextReplacement("This is a reason that is too long.")
        dialogButton("Not approved").assertIsNotEnabled()
        reason.performTextReplacement(" It is at 7 pm. ")
        // Closed by mistake: the reason is still there.
        dialogButton("Cancel").performClick()
        composeRule.onNode(hasContentDescription("Not approved: Accounts")).performScrollTo().performClick()
        reason.performScrollTo().assert(hasText(" It is at 7 pm. "))
        dialogButton("Not approved").assertIsEnabled().performClick()
        composeRule.runOnIdle { assertEquals(Triple("p-2", false, "It is at 7 pm."), answers.last()) }

        // One that is out of date can only be answered with no.
        list.performScrollToNode(hasTestTag(waitingNoticeTag("p-3")))
        inCard("p-3", hasText(PROPOSAL_OUTDATED_NOTE)).assertExists()
        composeRule.onNode(hasContentDescription("Approve: Letter")).assertDoesNotExist()
        composeRule.onNode(hasContentDescription("Not approved: Letter")).performScrollTo().assertIsEnabled()
        composeRule.runOnIdle { approvals.value = approvals.value.copy(saving = true) }
        composeRule.onNode(hasContentDescription("Not approved: Letter")).assertIsNotEnabled()

        // Answered from another phone while the question stands: nothing is left to ask.
        composeRule.runOnIdle { approvals.value = approvals.value.copy(saving = false) }
        composeRule.onNode(hasContentDescription("Not approved: Letter")).performScrollTo().performClick()
        composeRule.onNode(isDialog()).assertExists()
        composeRule.runOnIdle { approvals.value = approvals.value.copy(list = noticeProposals(emptyList(), canApprove = true)) }
        composeRule.onNode(isDialog()).assertDoesNotExist()
        composeRule.onNodeWithText(WAITING_FOR_APPROVAL).assertDoesNotExist()
        composeRule.runOnIdle { assertEquals(2, answers.size) }
    }

    /** As WordPress makes them: 32 characters for what a notice says, and dashes only before its files. */
    private val noticeRevision = "1".repeat(32) + "-0a1b2c3d"
    private val laterRevision = "2".repeat(32) + "-0a1b2c3d"

    /** A new notice of an elder for one group, as it waits. */
    private fun noticeProposal() = NoticeProposal(
        id = "p-1",
        noticeId = null,
        title = "Hall cleaning",
        body = "Please bring gloves.",
        category = "schedules",
        audienceType = "group",
        audienceGroupId = 4,
        audienceLabel = "Group 3",
        isStanding = false,
        expiryDays = 14,
        authorName = "Eli Elder",
        mine = false,
        createdAt = "2040-06-03 08:00:00",
        outdated = false,
        current = null,
    )

    private fun noticeProposals(
        waiting: List<NoticeProposal>,
        answered: List<AnsweredNoticeProposal> = emptyList(),
        canApprove: Boolean = false,
    ) = NoticeProposals(
        canPropose = !canApprove,
        canApprove = canApprove,
        waiting = waiting,
        answered = answered,
        answeredDays = 30,
        groups = if (canApprove) emptyList() else listOf(NoticeGroupOption(4, "Group 3")),
        revisions = if (canApprove) emptyMap() else mapOf("m-1" to noticeRevision),
    )

    private fun elderApprovals(vararg waiting: NoticeProposal, answered: List<AnsweredNoticeProposal> = emptyList()) =
        noticeProposals(waiting.toList(), answered).let { NoticeApprovals(canApprove = false, list = it, revisions = it.revisions) }

    /** The Notice board of an elder at the largest text, with the notice "Accounts" on it. */
    private fun setEldersBoard(
        approvals: State<NoticeApprovals?>,
        actions: NoticeApprovalActions,
        notice: CongregationMessage = testMessage().copy(title = "Accounts"),
        writing: MutableState<List<ProposalForm>>? = null,
    ) = setContentWithFontScale(2f) {
        CongregationAssistantTheme(darkTheme = false) {
            NoticeBoardScreen(
                writing = writing ?: rememberProposalForms(),
                messages = CongregationMessages(
                    listOf(notice),
                    canSend = false,
                    version = "a".repeat(32),
                    canPropose = true,
                    textOptional = true,
                ),
                loading = false,
                onRefresh = {},
                onOpenFile = { _, _ -> },
                openingFile = null,
                openedNoticeIds = emptySet(),
                onOpenNotice = {},
                approvals = approvals.value,
                approvalActions = actions,
            )
        }
    }

    @Test
    fun settings_opensOnceAtTheCardMoreNames() {
        val openAt = mutableStateOf<SettingsSection?>(SettingsSection.TEXT_SIZE)
        var openedAt = 0
        setContentWithFontScale(2f) {
            CongregationAssistantTheme(darkTheme = false) {
                SettingsScreen(
                    profile = null,
                    loading = false,
                    onRefresh = {},
                    onDisconnect = {},
                    reminders = ParticipantReminderUiState(available = true),
                    openAt = openAt.value,
                    onOpenedAt = {
                        openedAt += 1
                        openAt.value = null
                    },
                )
            }
        }

        composeRule.onNode(hasText("Text size") and isHeading()).assertIsDisplayed()
        composeRule.runOnIdle { assertEquals(1, openedAt) }
        composeRule.runOnUiThread { openAt.value = SettingsSection.REMINDERS }
        composeRule.onNode(hasText("Assignment reminders") and isHeading()).assertIsDisplayed()
        composeRule.runOnIdle { assertEquals(2, openedAt) }
    }

    @Test
    fun attendance_largeTextLetsACoordinatorEnterCountsAndSaveOnlyWhatChanged() {
        var saved: List<AttendanceMeetingInput>? = null
        val selectedWeeks = mutableListOf<LocalDate>()
        val week = LocalDate.parse("2030-10-07")
        val meetings = listOf(
            AttendanceMeeting("midweek", "2030-10-07", "2030-10-10", null, false, false, null, false, null, false),
            AttendanceMeeting("weekend", "2030-10-07", "2030-10-13", 125, false, false, null, false, null, false),
        )
        setContentWithFontScale(2f) {
            CongregationAssistantTheme(darkTheme = false) {
                AttendanceScreen(
                    weekStart = week,
                    currentWeekStart = week,
                    meetings = meetings,
                    loading = false,
                    saving = false,
                    canWrite = true,
                    onRefresh = {},
                    onSelectWeek = { selectedWeeks += it },
                    onSave = { saved = it },
                )
            }
        }

        // One week at a time, like the Schedule page: Thursday's and Sunday's meetings.
        composeRule.onNodeWithText("7–13 October 2030").assertIsDisplayed()
        composeRule.onNodeWithText("Midweek meeting").assertIsDisplayed()
        composeRule.onNodeWithText("Thursday, 10 October 2030").assertIsDisplayed()
        // A swipe moves a week either way.
        composeRule.onNodeWithTag(ATTENDANCE_WEEK_TAG).performTouchInput { swipeLeft() }
        composeRule.onNodeWithTag(ATTENDANCE_WEEK_TAG).performTouchInput { swipeRight() }
        composeRule.runOnIdle { assertEquals(listOf(week.plusWeeks(1), week.minusWeeks(1)), selectedWeeks) }

        composeRule.onNode(hasScrollAction()).performScrollToNode(hasTestTag(ATTENDANCE_SAVE_TAG))
        composeRule.onNodeWithTag(ATTENDANCE_SAVE_TAG).assertIsNotEnabled()
        composeRule.onNode(hasScrollAction()).performScrollToNode(hasSetTextAction())
        composeRule.onAllNodes(hasSetTextAction())[0].performScrollTo().performTextInput("104")
        // Unsaved changes keep the week in place instead of being lost on a swipe.
        composeRule.onNodeWithTag(ATTENDANCE_WEEK_TAG).performTouchInput { swipeLeft() }
        composeRule.runOnIdle { assertEquals(2, selectedWeeks.size) }
        composeRule.onNode(hasScrollAction())
            .performScrollToNode(hasText("Save or discard this week's changes before moving to another week."))
        composeRule.onNode(hasScrollAction()).performScrollToNode(hasTestTag(ATTENDANCE_SAVE_TAG))
        composeRule.onNodeWithTag(ATTENDANCE_SAVE_TAG).assertIsEnabled().performClick()

        composeRule.runOnIdle {
            assertEquals(
                listOf(AttendanceMeetingInput("midweek", "2030-10-07", 104, false, "")),
                saved,
            )
        }
    }

    @Test
    fun attendance_largeTextAttendantEntersOnlyTheOpenCount() {
        var saved: List<AttendanceMeetingInput>? = null
        val week = LocalDate.parse("2030-10-07")
        val midweek = AttendanceMeeting(
            "midweek", "2030-10-07", "2030-10-10", 71, false, false, null, false, null, false,
            inPersonAttendance = 71, onlineExpected = true, inPersonLocked = true,
        )
        val total = AttendanceMeeting("weekend", "2030-10-07", "2030-10-13", 96, false, false, null, false, null, false)
        setContentWithFontScale(2f) {
            CongregationAssistantTheme(darkTheme = false) {
                AttendanceScreen(
                    weekStart = week,
                    currentWeekStart = week,
                    meetings = listOf(midweek, total),
                    loading = false,
                    saving = false,
                    canWrite = true,
                    onRefresh = {},
                    onSelectWeek = {},
                    onSave = { saved = it },
                    split = true,
                    entryDays = AttendanceEntryDays(LocalDate.parse("2030-09-30"), LocalDate.parse("2030-10-13")),
                )
            }
        }

        val list = composeRule.onNode(hasScrollAction())
        list.performScrollToNode(hasText("Online not entered yet"))
        composeRule.onNodeWithText("In person was entered by someone else, so you cannot change it.").assertExists()
        // A closed box takes no text, so it is found by its label and its count.
        composeRule.onNode(hasText("In person") and hasText("71")).assertIsNotEnabled()
        composeRule.onNode(hasSetTextAction() and hasText("Online")).performScrollTo().performTextInput("9")
        composeRule.onNodeWithText("Total: 80").assertExists()
        composeRule.onNodeWithText("Online not entered yet").assertDoesNotExist()
        // A meeting with only a total is the elders', and so is saying that none was held.
        list.performScrollToNode(hasText("Only an elder, the Secretary or the Coordinator can change this."))
        composeRule.onNodeWithText("Total: 96").assertExists()
        composeRule.onNodeWithText("No meeting held").assertDoesNotExist()

        list.performScrollToNode(hasTestTag(ATTENDANCE_SAVE_TAG))
        composeRule.onNodeWithTag(ATTENDANCE_SAVE_TAG).assertIsEnabled().performClick()
        composeRule.runOnIdle {
            assertEquals(
                listOf(
                    AttendanceMeetingInput(
                        "midweek", "2030-10-07", 80, false, "",
                        inPersonAttendance = 71,
                        onlineAttendance = 9,
                        expected = AttendanceCounts(71, 71, null, skipped = false, skipReason = null),
                    ),
                ),
                saved,
            )
        }
    }

    @Test
    fun attendance_readOnlyPhoneShowsCountsWithoutASaveButton() {
        val week = LocalDate.parse("2030-10-07")
        setContentWithFontScale(2f) {
            CongregationAssistantTheme(darkTheme = false) {
                AttendanceScreen(
                    weekStart = week,
                    currentWeekStart = week,
                    meetings = listOf(
                        AttendanceMeeting("weekend", "2030-10-07", "2030-10-13", 125, false, false, null, false, null, false),
                    ),
                    loading = false,
                    saving = false,
                    canWrite = false,
                    onRefresh = {},
                    onSelectWeek = {},
                    onSave = {},
                )
            }
        }

        composeRule.onNodeWithText("Weekend meeting").assertIsDisplayed()
        composeRule.onNodeWithTag(ATTENDANCE_SAVE_TAG).assertDoesNotExist()
        composeRule.onNode(hasScrollAction()).performScrollToNode(hasText("Read-only"))
        composeRule.onNodeWithText("Read-only").assertIsDisplayed()
    }

    @Test
    fun attendanceGraph_largeTextShowsMonthlyAveragesWithTheS88AsText() {
        val week = LocalDate.parse("2026-11-09")
        val showGraph = mutableStateOf(false)
        val graph = mutableStateOf(
            AttendanceGraphUiState(
                selectedServiceYear = 2027,
                currentServiceYear = 2027,
                serviceYears = mapOf(2027 to attendanceGraphServiceYear()),
            ),
        )
        val chosenYears = mutableListOf<Int>()
        setContentWithFontScale(2f) {
            CongregationAssistantTheme(darkTheme = false) {
                AttendanceScreen(
                    weekStart = week,
                    currentWeekStart = week,
                    meetings = listOf(
                        AttendanceMeeting("midweek", "2026-11-09", "2026-11-12", 101, false, false, null, false, null, false),
                    ),
                    loading = false,
                    saving = false,
                    canWrite = true,
                    onRefresh = {},
                    onSelectWeek = {},
                    onSave = {},
                    graphAvailable = true,
                    showGraph = showGraph.value,
                    onShowGraph = { showGraph.value = it },
                    graph = graph.value,
                    onSelectServiceYear = { year ->
                        chosenYears += year
                        graph.value = graph.value.copy(selectedServiceYear = year)
                    },
                )
            }
        }

        // Record | Graph leads the page, on Record; each choice is one large target.
        val record = hasText("Record") and hasClickAction()
        val graphChoice = hasText("Graph") and hasClickAction()
        composeRule.onNode(record).assertIsSelected()
        composeRule.onNode(graphChoice).assertIsNotSelected().assertIsEnabled().performClick()
        composeRule.runOnIdle { assertTrue(showGraph.value) }
        composeRule.onNode(graphChoice).assertIsSelected()
        composeRule.onNode(hasText("Monthly averages") and hasClickAction()).assertIsSelected()
        composeRule.onNode(hasText("Every meeting") and hasClickAction()).assertIsNotSelected()
        for (choice in listOf(record, graphChoice, hasText("Monthly averages") and hasClickAction())) {
            val bounds = composeRule.onNode(choice).getUnclippedBoundsInRoot()
            assertTrue("Each choice must be at least 48dp tall", bounds.bottom - bounds.top >= 48.dp)
        }

        // This service year, the months it covers, and no way on past it.
        composeRule.onNode(hasScrollAction()).performScrollToNode(hasText("September 2026 – August 2027"))
        composeRule.onNodeWithText("Service year 2027").assertIsDisplayed()
        composeRule.onNodeWithContentDescription("Next service year, 2028 (September 2027 – August 2028)")
            .assertIsNotEnabled()

        // The graph is one picture to TalkBack that says what it shows...
        composeRule.onNode(hasScrollAction()).performScrollToNode(hasTestTag(ATTENDANCE_GRAPH_CHART_TAG))
        composeRule.onNodeWithTag(ATTENDANCE_GRAPH_CHART_TAG)
            .assertIsDisplayed()
            .assert(
                hasContentDescription(
                    "Line graph of average attendance each month, September 2026 to August 2027. " +
                        "Midweek: lowest 99, highest 103. Weekend: lowest 125, highest 135. The numbers are listed below.",
                ),
            )
        // ...and every number in it follows as text: the S-88 month by month, then its averages.
        val september = "September 2026. Midweek: average 103, 4 meetings, 412 in all. " +
            "Weekend: average 130, 4 meetings, 520 in all."
        val august = "August 2027. Midweek: no meetings counted. Weekend: no meetings counted."
        val averages = "Average attendance each month: midweek 101, weekend 130."
        for (row in listOf(september, august, averages)) {
            composeRule.onNode(hasScrollAction()).performScrollToNode(hasContentDescription(row))
            composeRule.onNode(hasContentDescription(row)).assertIsDisplayed()
        }

        // An earlier year, one back at a time...
        composeRule.onNode(hasScrollAction()).performScrollToNode(hasText("Service year 2027"))
        composeRule.onNodeWithContentDescription("Previous service year, 2026 (September 2025 – August 2026)")
            .assertIsEnabled()
            .performClick()
        composeRule.runOnIdle { assertEquals(listOf(2026), chosenYears) }
        composeRule.onNodeWithText("Service year 2026").assertIsDisplayed()
        composeRule.onNode(hasScrollAction()).performScrollToNode(hasText("Loading the attendance graph…"))
        // ...as far as five years back, as on WordPress.
        graph.value = graph.value.copy(selectedServiceYear = 2022)
        composeRule.onNode(hasScrollAction()).performScrollToNode(hasText("Service year 2022"))
        composeRule.onNodeWithContentDescription("Previous service year, 2021 (September 2020 – August 2021)")
            .assertIsNotEnabled()
        composeRule.onNodeWithContentDescription("Next service year, 2023 (September 2022 – August 2023)")
            .assertIsEnabled()
    }

    @Test
    fun attendanceGraph_narrowLargeTextSplitsMidweekAndWeekendAndNamesEveryCount() {
        val week = LocalDate.parse("2026-11-09")
        val totals = attendanceGraphServiceYear()
        val year = totals.copy(
            months = totals.months.mapIndexed { index, month ->
                if (index != 2) month else month.copy(
                    weekend = month.weekend.copy(
                        inPerson = AttendanceKindTotals(2, 223, 112),
                        online = AttendanceKindTotals(2, 27, 14),
                    ),
                )
            },
        )
        val recent = attendanceGraphRecent().let { answer ->
            answer.copy(
                meetings = answer.meetings.map {
                    when (it.date) {
                        "2026-10-04" -> it.copy(inPersonAttendance = 130, onlineAttendance = 12)
                        "2026-11-12" -> it.copy(inPersonAttendance = 101, onlineAttendance = 0)
                        else -> it
                    }
                },
            )
        }
        val graph = mutableStateOf(
            AttendanceGraphUiState(
                view = AttendanceGraphView.EVERY_MEETING,
                selectedServiceYear = 2027,
                currentServiceYear = 2027,
                serviceYears = mapOf(2027 to year),
                recent = recent,
                recentMonths = 3,
            ),
        )
        composeRule.setContent {
            val density = LocalDensity.current
            CompositionLocalProvider(LocalDensity provides Density(density.density, 2f)) {
                CongregationAssistantTheme(darkTheme = false) {
                    Box(modifier = Modifier.fillMaxWidth().wrapContentWidth(Alignment.Start).width(320.dp)) {
                        AttendanceScreen(
                            weekStart = week,
                            currentWeekStart = week,
                            meetings = emptyList(),
                            loading = false,
                            saving = false,
                            canWrite = true,
                            onRefresh = {},
                            onSelectWeek = {},
                            onSave = {},
                            graphAvailable = true,
                            showGraph = true,
                            graph = graph.value,
                            onSelectGraphView = { graph.value = graph.value.copy(view = it) },
                            split = true,
                        )
                    }
                }
            }
        }

        fun chart(description: String) = hasTestTag(ATTENDANCE_GRAPH_CHART_TAG) and hasContentDescription(description, substring = true)
        fun show(matcher: SemanticsMatcher) {
            composeRule.onNode(hasScrollAction()).performScrollToNode(matcher)
            val bounds = composeRule.onNode(matcher).assertIsDisplayed().getUnclippedBoundsInRoot()
            assertTrue("Must fit the phone's width: $bounds", bounds.right <= 320.dp)
        }

        // Two graphs, each telling TalkBack about its own three lines.
        show(chart("every midweek meeting"))
        show(
            chart(
                "Total: 2 meetings counted, lowest 101, highest 110. In person: 1 meeting counted, 101. " +
                    "Online: 1 meeting counted, 0.",
            ),
        )
        show(chart("Total: 1 meeting counted, 142. In person: 1 meeting counted, 130. Online: 1 meeting counted, 12."))
        // A touch on the weekend graph, in October, names all three; the number stays beside its name.
        composeRule.onNode(chart("every weekend meeting")).performTouchInput { click(Offset(width * 0.6f, 60f)) }
        show(hasText("In\u00a0person\u00a0130 · Online\u00a012 · Total\u00a0142"))
        show(hasText("Thursday, 12 November 2026 · Midweek · In\u00a0person\u00a0101 · Online\u00a00 · Total\u00a0101"))
        show(hasText("Tuesday, 29 September 2026 · Midweek · Total\u00a0110 (circuit visit week)"))

        // Monthly averages: the note, the S-88 as it was, and then the averages in person and online.
        val monthly = hasText("Monthly averages") and hasClickAction()
        composeRule.onNode(hasScrollAction()).performScrollToNode(monthly)
        composeRule.onNode(monthly).performClick()
        show(chart("average weekend attendance each month"))
        show(hasText(ATTENDANCE_SPLIT_AVERAGES_NOTE))
        show(
            hasContentDescription(
                "November 2026. Midweek: average 99, 2 meetings, 198 in all. Weekend: average 125, 2 meetings, 250 in all.",
            ),
        )
        show(hasText("Weekend: in\u00a0person\u00a0112 · online\u00a014"))
    }

    @Test
    fun attendanceGraph_narrowLargeTextPutsEachLabelUnderItsAverage() {
        val week = LocalDate.parse("2026-11-09")
        val fontScale = mutableFloatStateOf(2f)
        val graph = AttendanceGraphUiState(
            selectedServiceYear = 2027,
            currentServiceYear = 2027,
            serviceYears = mapOf(2027 to attendanceGraphServiceYear()),
        )
        composeRule.setContent {
            val density = LocalDensity.current
            CompositionLocalProvider(LocalDensity provides Density(density.density, fontScale.floatValue)) {
                CongregationAssistantTheme(darkTheme = false) {
                    Box(modifier = Modifier.fillMaxWidth().wrapContentWidth(Alignment.Start).width(320.dp)) {
                        AttendanceScreen(
                            weekStart = week,
                            currentWeekStart = week,
                            meetings = emptyList(),
                            loading = false,
                            saving = false,
                            canWrite = true,
                            onRefresh = {},
                            onSelectWeek = {},
                            onSave = {},
                            graphAvailable = true,
                            showGraph = true,
                            graph = graph,
                        )
                    }
                }
            }
        }

        fun boundsOf(text: String): DpRect {
            composeRule.onNode(hasScrollAction()).performScrollToNode(hasText(text))
            return composeRule.onNodeWithText(text).getUnclippedBoundsInRoot()
        }
        val cards = listOf("Midweek Average" to "Midweek", "Weekend Average" to "Peak: 135")
        for ((average, label) in cards) {
            // Both are measured after the last scroll, so they share one position of the list.
            boundsOf(average)
            val below = boundsOf(label)
            val above = composeRule.onNodeWithText(average).getUnclippedBoundsInRoot()
            assertTrue("$label must stand under its average: $below, $above", below.top >= above.bottom)
            // 16sp a line, at twice the size: a second line would make it 64dp.
            assertTrue("$label must stay on one line: $below", below.bottom - below.top < 48.dp)
            assertTrue("$label must fit the phone's width: $below", below.left >= 0.dp && below.right <= 320.dp)
        }

        // At the normal size the label is still beside the average.
        composeRule.runOnIdle { fontScale.floatValue = 1f }
        for ((average, label) in cards) {
            boundsOf(average)
            val beside = boundsOf(label)
            val left = composeRule.onNodeWithText(average).getUnclippedBoundsInRoot()
            assertTrue("$label must stand beside its average: $beside, $left", beside.left >= left.right && beside.top < left.bottom + 16.dp)
        }
    }

    @Test
    fun attendanceGraph_darkNarrowEveryMeetingCutsTheRangeAndWaitsForUnsavedCounts() {
        val week = LocalDate.parse("2026-11-09")
        val showGraph = mutableStateOf(false)
        val graph = mutableStateOf(
            AttendanceGraphUiState(
                selectedServiceYear = 2027,
                currentServiceYear = 2027,
                serviceYears = mapOf(2027 to attendanceGraphServiceYear()),
                recent = attendanceGraphRecent(),
                recentMonths = 12,
            ),
        )
        val chosenMonths = mutableListOf<Int>()
        val fontScale = mutableFloatStateOf(2f)
        composeRule.setContent {
            val density = LocalDensity.current
            CompositionLocalProvider(LocalDensity provides Density(density.density, fontScale.floatValue)) {
                CongregationAssistantTheme(darkTheme = true) {
                    // The theme's Surface passes tight constraints, so a plain
                    // width(320.dp) would still fill the screen: let go of them.
                    Box(modifier = Modifier.fillMaxWidth().wrapContentWidth(Alignment.Start).width(320.dp)) {
                        AttendanceScreen(
                            weekStart = week,
                            currentWeekStart = week,
                            meetings = listOf(
                                AttendanceMeeting("midweek", "2026-11-09", "2026-11-12", null, false, false, null, false, null, false),
                            ),
                            loading = false,
                            saving = false,
                            canWrite = true,
                            onRefresh = {},
                            onSelectWeek = {},
                            onSave = {},
                            graphAvailable = true,
                            showGraph = showGraph.value,
                            onShowGraph = { showGraph.value = it },
                            graph = graph.value,
                            onSelectGraphView = { graph.value = graph.value.copy(view = it) },
                            onSelectRecentMonths = { months ->
                                chosenMonths += months
                                graph.value = graph.value.copy(recentMonths = months)
                            },
                        )
                    }
                }
            }
        }

        // A count typed but not saved keeps Graph waiting, so looking at the graph never drops it.
        val graphChoice = hasText("Graph") and hasClickAction()
        composeRule.onNode(hasScrollAction()).performScrollToNode(hasSetTextAction())
        composeRule.onAllNodes(hasSetTextAction())[0].performScrollTo().performTextInput("104")
        composeRule.onNode(hasScrollAction()).performScrollToNode(graphChoice)
        composeRule.onNode(graphChoice).assertIsNotEnabled()
        composeRule.onNode(hasScrollAction()).performScrollToNode(
            hasText("Save or discard this week's changes before moving to another week or opening the graph."),
        )
        // Taking the count out again frees it.
        composeRule.onNode(hasScrollAction()).performScrollToNode(hasSetTextAction())
        composeRule.onAllNodes(hasSetTextAction())[0].performScrollTo().performTextReplacement("")
        composeRule.onNode(hasScrollAction()).performScrollToNode(graphChoice)
        composeRule.onNode(graphChoice).assertIsEnabled().performClick()
        composeRule.runOnIdle { assertTrue(showGraph.value) }
        val everyMeeting = hasText("Every meeting") and hasClickAction()
        composeRule.onNode(hasScrollAction()).performScrollToNode(everyMeeting)
        composeRule.onNode(everyMeeting).performClick()

        // The three ranges fit a narrow phone at large text, each one whole, large target.
        for (label in listOf("Last 3 months", "Last 6 months", "Last 12 months")) {
            val choice = hasText(label) and hasClickAction()
            composeRule.onNode(hasScrollAction()).performScrollToNode(choice)
            val bounds = composeRule.onNode(choice).assertIsDisplayed().getUnclippedBoundsInRoot()
            assertTrue("$label must be at least 48dp tall", bounds.bottom - bounds.top >= 48.dp)
            assertTrue("$label must fit the phone's width: $bounds", bounds.right <= 320.dp)
        }
        composeRule.onNode(hasText("Last 12 months") and hasClickAction()).assertIsSelected()
        composeRule.onNode(hasScrollAction()).performScrollToNode(hasTestTag(ATTENDANCE_GRAPH_CHART_TAG))
        composeRule.onNodeWithTag(ATTENDANCE_GRAPH_CHART_TAG).assert(
            hasContentDescription(
                "Midweek: 3 meetings counted, lowest 98, highest 110. Weekend: 2 meetings counted, lowest 121, highest 142.",
                substring = true,
            ),
        )
        val oldest = "Thursday, 20 November 2025 · Midweek · 98"
        composeRule.onNode(hasScrollAction()).performScrollToNode(hasText(oldest))
        composeRule.onNodeWithText(oldest).assertIsDisplayed()

        // Three months: cut on the phone, the graph and the list both shorter.
        val three = hasText("Last 3 months") and hasClickAction()
        composeRule.onNode(hasScrollAction()).performScrollToNode(three)
        composeRule.onNode(three).performClick()
        composeRule.runOnIdle { assertEquals(listOf(3), chosenMonths) }
        composeRule.onNode(three).assertIsSelected()
        composeRule.onNode(hasScrollAction()).performScrollToNode(hasTestTag(ATTENDANCE_GRAPH_CHART_TAG))
        composeRule.onNodeWithTag(ATTENDANCE_GRAPH_CHART_TAG).assert(
            hasContentDescription(
                "Midweek: 2 meetings counted, lowest 101, highest 110. Weekend: 1 meeting counted, 142.",
                substring = true,
            ),
        )
        // The list now ends with September's meeting; the older ones are gone.
        composeRule.onNode(hasScrollAction())
            .performScrollToNode(hasText("Tuesday, 29 September 2026 · Midweek · 110 (circuit visit week)"))
        composeRule.onAllNodesWithText(oldest).assertCountEquals(0)
        composeRule.onAllNodesWithText("Thursday, 2 July 2026 · Midweek · Not held").assertCountEquals(0)

        // Back at the usual text size the choices lay out side by side and still read as chosen.
        fontScale.floatValue = 1f
        composeRule.onNode(hasScrollAction()).performScrollToNode(graphChoice)
        composeRule.onNode(graphChoice).assertIsSelected()
        composeRule.onNode(everyMeeting).assertIsSelected()
    }

    @Test
    fun directory_largeTextStartsWithSearchAndClosedGroupsThenOpensNames() {
        val directory = Directory(
            groups = listOf(TerritoryGroup(1, "North"), TerritoryGroup(2, "South")),
            entries = listOf(
                DirectoryEntry(id = "a", groupId = 1, displayName = "Monica Archer"),
                DirectoryEntry(id = "b", groupId = 1, displayName = "Edwin Bird"),
                DirectoryEntry(id = "c", groupId = 2, displayName = "Helen Bird"),
            ),
        )
        setContentWithFontScale(2f) {
            CongregationAssistantTheme(darkTheme = false) {
                DirectoryScreen(directory = directory, loading = false, onRefresh = {})
            }
        }

        composeRule.onNodeWithTag(DIRECTORY_SEARCH_TAG).assertIsDisplayed()
        composeRule.onNode(hasText("North") and hasClickAction()).assertIsDisplayed()
        composeRule.onNodeWithText("2 publishers", useUnmergedTree = true).assertIsDisplayed()
        // Every group starts closed.
        composeRule.onNodeWithText("Monica Archer").assertDoesNotExist()
        composeRule.onNodeWithText("Helen Bird").assertDoesNotExist()

        val north = composeRule.onNode(hasText("North") and hasClickAction())
        val bounds = north.getUnclippedBoundsInRoot()
        assertTrue("Group rows must be at least 48dp tall", bounds.bottom - bounds.top >= 48.dp)
        north.performClick()
        composeRule.onNodeWithText("Monica Archer").assertIsDisplayed()
        composeRule.onNodeWithText("Helen Bird").assertDoesNotExist()
        north.performClick()
        composeRule.onNodeWithText("Monica Archer").assertDoesNotExist()

        // Searching opens the matches inside their groups.
        composeRule.onNodeWithTag(DIRECTORY_SEARCH_TAG).performTextInput("bird")
        composeRule.onNodeWithText("Edwin Bird").assertIsDisplayed()
        composeRule.onNode(hasScrollAction()).performScrollToNode(hasText("Helen Bird"))
        composeRule.onNodeWithText("Helen Bird").assertIsDisplayed()
        composeRule.onNodeWithText("Monica Archer").assertDoesNotExist()
        composeRule.onNodeWithText("2 matches").assertExists()
        composeRule.onNodeWithContentDescription("Clear search").performClick()
        composeRule.onNodeWithText("Edwin Bird").assertDoesNotExist()
    }

    @Test
    fun scannerContent_largeTextKeepsPreviewInsideItsViewportAndActionsReachable() {
        setContentWithFontScale(2f) {
            MaterialTheme {
                QrScannerDialogContent(onDismiss = {}) {
                    Box(
                        modifier = Modifier
                            .matchParentSize()
                            .background(Color.Black)
                            .testTag("camera-preview-placeholder"),
                    )
                }
            }
        }

        val privacyText = composeRule.onNodeWithText(
            "Camera frames are processed on this phone. They are not saved or sent to a scanning service.",
        )
        privacyText.performScrollTo().assertIsDisplayed()
        composeRule.onNodeWithText("Cancel scanning").performScrollTo().assertIsDisplayed()

        val previewBounds = composeRule
            .onNodeWithTag("camera-preview-placeholder")
            .getUnclippedBoundsInRoot()
        val privacyBounds = privacyText.getUnclippedBoundsInRoot()
        assertTrue(
            "The camera preview must end before the privacy explanation starts",
            previewBounds.bottom <= privacyBounds.top,
        )
    }

    @Test
    fun messageBannersAnnounceStatusChanges() {
        setContentWithFontScale(2f) {
            MaterialTheme {
                Column {
                    MessageBanner(
                        message = "The schedule changed. Reload before trying again.",
                        isError = true,
                        onDismiss = {},
                    )
                    MessageBanner(
                        message = "The schedule is up to date.",
                        isError = false,
                        onDismiss = {},
                    )
                }
            }
        }

        composeRule.onNodeWithText("Action needed").assertIsDisplayed()
        composeRule.onAllNodesWithText("Dismiss").assertCountEquals(2)
        composeRule.onNode(
            SemanticsMatcher.expectValue(
                SemanticsProperties.LiveRegion,
                LiveRegionMode.Assertive,
            ),
        ).assertExists()
        composeRule.onNode(
            SemanticsMatcher.expectValue(
                SemanticsProperties.LiveRegion,
                LiveRegionMode.Polite,
            ),
        ).assertExists()
    }

    @Test
    fun participantNavigation_largeTextUsesReadableUnclippedLabel() {
        // A participant's bar: Overview, Schedule, Service (their monthly report) and More,
        // in the app's own type, which is larger than Material's default.
        val tabs = mutableStateOf(availableTabs(listOf("schedule:read", "assignments:self")))
        val screen = mutableStateOf(NavigationScreen(widthDp = 411f, fontScale = 2f))
        setNavigationBarContent(screen) {
            AppNavigationBar(
                tabs = tabs.value,
                selectedTab = tabs.value.first(),
                onSelect = {},
            )
        }

        composeRule.onNodeWithContentDescription("Assignment overview").assertExists()
        assertNavigationLabelsFitEverySize(screen, listOf("Overview", "Schedule", "Service", "More"))

        // A Group Overseer's bar has three labels.
        tabs.value = availableTabs(listOf("territories:cards:read", "field-service:read"))
        composeRule.onNodeWithContentDescription("Territories").assertExists()
        assertNavigationLabelsFitEverySize(screen, listOf("Service", "Maps", "More"))

        // A cleaning coordinator who is a territory servant has the widest bar, whose short
        // labels keep their full spoken names; hall cleaning is under More.
        tabs.value = availableTabs(listOf("schedule:read", "assignments:self"), canPlanHallDuties = true, isTerritoryServant = true)
        composeRule.onNodeWithContentDescription("Field service").assertExists()
        composeRule.onNodeWithContentDescription("Territories").assertExists()
        composeRule.onNodeWithContentDescription("More").assertExists()
        assertNavigationLabelsFitEverySize(screen, listOf("Overview", "Schedule", "Service", "Maps", "More"))
    }

    @Test
    fun territoryNavigation_largeTextUsesShortReadableUnclippedLabel() {
        val screen = mutableStateOf(NavigationScreen(widthDp = 411f, fontScale = 2f))
        setNavigationBarContent(screen) {
            AppNavigationBar(
                tabs = listOf(
                    AppTab.SCHEDULE,
                    AppTab.ASSIGNMENTS,
                    AppTab.TERRITORIES,
                    AppTab.SETTINGS,
                ),
                selectedTab = AppTab.TERRITORIES,
                onSelect = {},
            )
        }

        composeRule.onNodeWithContentDescription("Territories").assertExists()
        assertNavigationLabelsFitEverySize(screen, listOf("Overview", "Schedule", "Maps", "More"))
    }

    @Test
    fun participantOverview_largeTextKeepsTheNextPartAndTheRowsReadable() {
        setContentWithFontScale(2f) {
            CongregationAssistantTheme(darkTheme = true) {
                AssignmentsScreen(
                    assignments = participantAssignments(),
                    loading = false,
                    schedule = null,
                    siteToday = LocalDate.parse("2030-01-09"),
                )
            }
        }

        // The header has the next part and how far off it is.
        composeRule.onNode(
            hasText(NEXT_PART_HEADING) and hasText("Apply Yourself to Reading and Teaching") and
                hasText("Wednesday 9 January, today") and hasText("Student"),
        ).assertIsDisplayed()

        // The others follow by date. The tile's day is in what a screen reader says of the row.
        val list = composeRule.onNode(hasScrollAction())
        val lead = hasContentDescription("Weekday group lead, Your part, Friday 11 January")
        list.performScrollToNode(lead)
        composeRule.onNode(lead).assertIsDisplayed()
        composeRule.onNodeWithText("Coming up").assertExists()
        // The chairman of somebody else's talk is called by what he does, not by that talk.
        val talk = hasContentDescription("Chairman, Your part, Public talk: A hopeful future, Sunday 20 January")
        list.performScrollToNode(talk)
        composeRule.onNode(talk).assertIsDisplayed()
        assertTrue(
            "The rows go by date",
            composeRule.onNode(lead).getUnclippedBoundsInRoot().bottom <= composeRule.onNode(talk).getUnclippedBoundsInRoot().top,
        )
        // The next part is in the header only.
        composeRule.onNode(hasText("Apply Yourself to Reading and Teaching") and !hasText(NEXT_PART_HEADING)).assertDoesNotExist()
    }

    @Test
    fun participantOverview_showsFiveThingsUntilAllAreAskedFor() {
        val meetings = (12..17).map { day ->
            OwnFieldServiceMeeting("fsm-$day", "2030-01-$day", false, "Group 1", "09:30", "Kingdom Hall", "Daniel Okafor", null, null)
        }
        val shown = mutableStateOf(meetings)
        setContentWithFontScale(1.3f) {
            CongregationAssistantTheme(darkTheme = false) {
                AssignmentsScreen(
                    assignments = participantAssignments().copy(
                        serviceAssignments = emptyList(),
                        publicTalkAssignments = emptyList(),
                        fieldServiceMeetings = shown.value,
                    ),
                    loading = false,
                    onOpenSchedule = { _, _ -> },
                    schedule = null,
                    siteToday = LocalDate.parse("2030-01-09"),
                )
            }
        }

        val list = composeRule.onNode(hasScrollAction())
        list.performScrollToNode(hasTestTag(COMING_UP_ALL_TAG))
        composeRule.onAllNodesWithTag(OVERVIEW_FIELD_SERVICE_MEETING_TAG).assertCountEquals(5)
        // The list goes on, so what stands under it waits.
        composeRule.onNodeWithTag(OPEN_FULL_SCHEDULE_TAG).assertDoesNotExist()
        composeRule.onNodeWithTag(COMING_UP_ALL_TAG).assertTextEquals("See all").performClick()
        composeRule.onAllNodesWithTag(OVERVIEW_FIELD_SERVICE_MEETING_TAG).assertCountEquals(6)
        composeRule.onNodeWithTag(COMING_UP_ALL_TAG).assertTextEquals("Show less")
        list.performScrollToNode(hasTestTag(OPEN_FULL_SCHEDULE_TAG))
        composeRule.onNodeWithTag(OPEN_FULL_SCHEDULE_TAG).assertIsDisplayed()

        // A meeting for field service is not on the schedule: its row opens where it is.
        val meeting = hasContentDescription("Field service meeting, 09:30, Group 1, Saturday 12 January")
        list.performScrollToNode(meeting)
        composeRule.onNodeWithText("Conducted by Daniel Okafor").assertDoesNotExist()
        composeRule.onNode(meeting).assert(hasStateDescription("Closed")).performClick()
        composeRule.onNode(meeting).assert(hasStateDescription("Open"))
        composeRule.onNodeWithText("Conducted by Daniel Okafor").performScrollTo().assertIsDisplayed()
        // Not the day once more: the tile has it.
        composeRule.onNode(hasText("12 January", substring = true)).assertDoesNotExist()

        // The heading stands as close above its rows with the button beside it as without one.
        fun gap(): Float {
            list.performScrollToNode(hasText("Coming up") and isHeading())
            val heading = composeRule.onNode(hasText("Coming up") and isHeading()).getUnclippedBoundsInRoot()
            return (composeRule.onNode(meeting).getUnclippedBoundsInRoot().top - heading.bottom).value
        }
        val beside = gap()
        composeRule.runOnIdle { shown.value = meetings.take(4) }
        composeRule.onNodeWithTag(COMING_UP_ALL_TAG).assertDoesNotExist()
        assertEquals(gap(), beside, 1f)
    }

    @Test
    fun participantOverview_neverHidesAPartOfThisWeekBehindSeeAll() {
        // Six meetings for field service come before Friday's part, which "Coming up" would cut off at five.
        val meetings = (0..5).map { number ->
            OwnFieldServiceMeeting("fsm-$number", "2030-01-10", false, "Group ${number + 1}", "09:30", "Kingdom Hall", "Daniel Okafor", null, null)
        }
        // On Sunday the person conducts one, which is their own as much as a part is.
        val conducted = OwnFieldServiceMeeting("fsm-own", "2030-01-13", false, "Group 1", "14:00", "Kingdom Hall", "Alex Example", null, null, youConduct = true)
        val shown = mutableStateOf(meetings + conducted)
        setContentWithFontScale(2f) {
            CongregationAssistantTheme(darkTheme = false) {
                AssignmentsScreen(
                    assignments = participantAssignments().copy(publicTalkAssignments = emptyList(), fieldServiceMeetings = shown.value),
                    loading = false,
                    schedule = null,
                    siteToday = LocalDate.parse("2030-01-09"),
                )
            }
        }

        val list = composeRule.onNode(hasScrollAction())
        val lead = hasContentDescription("Weekday group lead, Your part, Friday 11 January")
        list.performScrollToNode(lead)
        composeRule.onNode(lead).assertIsDisplayed()
        val conducts = hasContentDescription("Field service meeting, You conduct, 14:00, Group 1, Sunday 13 January")
        list.performScrollToNode(conducts)
        composeRule.onNode(conducts).assertIsDisplayed()
        composeRule.onAllNodesWithTag(OVERVIEW_FIELD_SERVICE_MEETING_TAG).assertCountEquals(6)
        list.performScrollToNode(hasTestTag(COMING_UP_ALL_TAG))
        composeRule.onNodeWithTag(COMING_UP_ALL_TAG).assertTextEquals("See all").performClick()
        composeRule.onAllNodesWithTag(OVERVIEW_FIELD_SERVICE_MEETING_TAG).assertCountEquals(7)

        // Six rows and none left out: there is no more to see.
        composeRule.runOnIdle { shown.value = meetings.take(5) }
        composeRule.onNodeWithTag(COMING_UP_ALL_TAG).assertDoesNotExist()
        composeRule.onNode(lead).assertExists()
    }

    @Test
    fun participantOverview_aBookedShiftOpensItsAddressAndTheWayToAllShifts() {
        val shift = OwnWitnessingShift("shift-1", "2030-01-12", "09:30", "11:00", "Station Square", "1 Rail Road", away = true)
        // Nothing more to say about this one, on a phone without the page.
        val withoutAddress = shift.copy(date = "2030-01-13", locationAddress = null, away = false)
        val openPage = mutableStateOf<(() -> Unit)?>(null)
        var opened = 0
        setContentWithFontScale(2f) {
            CongregationAssistantTheme(darkTheme = false) {
                AssignmentsScreen(
                    assignments = participantAssignments().copy(witnessingShifts = listOf(withoutAddress, shift)),
                    loading = false,
                    onOpenPublicWitnessing = openPage.value,
                    schedule = null,
                    siteToday = LocalDate.parse("2030-01-09"),
                )
            }
        }

        val list = composeRule.onNode(hasScrollAction())
        val row = hasContentDescription(
            "Public witnessing, 09:30–11:00, Station Square, During your away dates, Saturday 12 January",
        )
        list.performScrollToNode(row)
        composeRule.onNode(row).assert(hasStateDescription("Closed")).performScrollTo().performClick()
        composeRule.onNodeWithText("1 Rail Road").performScrollTo().assertIsDisplayed()
        composeRule.onNodeWithText(SEE_ALL_SHIFTS_LABEL).assertDoesNotExist()
        // The row says it already.
        composeRule.onNodeWithText(WITNESSING_AWAY_TEXT).assertDoesNotExist()
        val plain = hasContentDescription("Public witnessing, 09:30–11:00, Station Square, Sunday 13 January")
        composeRule.onNode(plain).assertHasNoClickAction()

        composeRule.runOnIdle { openPage.value = { opened += 1 } }
        composeRule.onNode(plain).assertHasClickAction()
        composeRule.onNodeWithText(SEE_ALL_SHIFTS_LABEL).performScrollTo()
            .assertHeightIsAtLeast(Dimens.minTouchTarget).performClick()
        composeRule.runOnIdle { assertEquals(1, opened) }
    }

    @Test
    fun pairing_manualSetupDefaultsToAdministratorAndKeepsParticipantExplicit() {
        setContentWithFontScale(2f) {
            CongregationAssistantTheme(darkTheme = false) {
                PairingScreen(
                    pairing = false,
                    error = null,
                    suggestedDeviceName = "Test phone",
                    onPair = { _, _, _, _ -> },
                    onDismissError = {},
                )
            }
        }

        // Scanning comes first; the typed setup opens only when asked for.
        composeRule.onNodeWithText("Connection type").assertDoesNotExist()
        composeRule.onNodeWithTag(PAIRING_SCREEN_LIST_TAG)
            .performScrollToNode(hasTestTag(PAIRING_ADVANCED_TAG))
        composeRule.onNodeWithTag(PAIRING_ADVANCED_TAG).performClick()
        composeRule.onNodeWithTag(PAIRING_SCREEN_LIST_TAG)
            .performScrollToNode(hasText("Connection type"))
        composeRule.onNodeWithText("Connection type").assertIsDisplayed()
        composeRule.onNode(
            hasText("Administrator") and hasClickAction(),
        ).assertIsSelected()
        composeRule.onNode(
            hasText("Participant") and hasClickAction(),
        )
            .performScrollTo()
            .assertIsDisplayed()
            .performClick()
            .assertIsSelected()
        composeRule.onNodeWithText(
            "Your WordPress permissions. Needs a screen lock.",
        )
            .performScrollTo()
            .assertIsDisplayed()
    }

    @Test
    fun pairing_successfulAdminQrClearsRecoveryBannerScrollsToConnectAndLocksWordPressMode() {
        val error = mutableStateOf<String?>(
            "The secure connection for this phone was revoked. Scan a new pairing code.",
        )
        var pairedServer: String? = null
        var pairedCode: String? = null
        var pairedMode: DeviceMode? = null
        val expectedCode = "A".repeat(43)

        setContentWithFontScale(2f) {
            CongregationAssistantTheme(darkTheme = true) {
                PairingScreen(
                    pairing = false,
                    error = error.value,
                    suggestedDeviceName = "Test phone",
                    onPair = { server, code, mode, _ ->
                        pairedServer = server
                        pairedCode = code
                        pairedMode = mode
                    },
                    onDismissError = { error.value = null },
                    hasCameraPermission = { true },
                    scannerContent = { onResult, _, _ ->
                        LaunchedEffect(Unit) {
                            onResult(pairingQrPayload("admin", expectedCode))
                        }
                    },
                )
            }
        }

        composeRule.onNodeWithText("Action needed").assertIsDisplayed()
        composeRule.onNodeWithTag(PAIRING_SCREEN_LIST_TAG)
            .performScrollToNode(hasTestTag(PAIRING_ADVANCED_TAG))
        composeRule.onNodeWithTag(PAIRING_ADVANCED_TAG).performClick()
        composeRule.onNodeWithTag(PAIRING_SCREEN_LIST_TAG)
            .performScrollToNode(hasText("Show code"))
        composeRule.onNodeWithText("Show code").performClick()
        composeRule.onNodeWithText("Hide code").assertExists()
        composeRule.onNodeWithTag(PAIRING_SCREEN_LIST_TAG)
            .performScrollToNode(hasText("Scan pairing QR code"))
        composeRule.onNodeWithText("Scan pairing QR code").performClick()

        composeRule.waitUntil(timeoutMillis = 5_000) {
            composeRule.onAllNodesWithTag(PAIRING_CONNECT_BUTTON_TAG)
                .fetchSemanticsNodes().isNotEmpty()
        }
        composeRule.onNodeWithText("Action needed").assertDoesNotExist()
        // The successful scan scrolls the large-text layout down to Connect.
        // Explicitly return to the authoritative WordPress mode instead of
        // querying an item that LazyColumn is allowed to virtualize off-screen.
        composeRule.onNodeWithTag(PAIRING_SCREEN_LIST_TAG)
            .performScrollToNode(hasText("Administrator connection"))
        composeRule.onNodeWithText("Administrator connection").assertIsDisplayed()
        // The scanned website is named for the person to check, not left inside a long address.
        composeRule.onNodeWithText("Connects to example.org").assertExists()
        composeRule.onNode(
            hasText("Participant") and hasClickAction(),
        ).assertDoesNotExist()
        composeRule.onNode(
            hasText("Administrator") and hasClickAction(),
        ).assertDoesNotExist()
        composeRule.onNodeWithTag(PAIRING_SCREEN_LIST_TAG)
            .performScrollToNode(hasTestTag(PAIRING_CONNECT_BUTTON_TAG))
        composeRule.onNodeWithTag(PAIRING_CONNECT_BUTTON_TAG).assertIsDisplayed()
        // A scanned code is never shown: the review names the website instead
        // of the server address and code fields.
        composeRule.onNodeWithText("Show code").assertDoesNotExist()
        composeRule.onNodeWithText("Hide code").assertDoesNotExist()
        composeRule.onNodeWithText("Server address").assertDoesNotExist()
        composeRule.onNodeWithTag(PAIRING_ADVANCED_TAG).assertDoesNotExist()
        composeRule.onNodeWithTag(PAIRING_CONNECT_BUTTON_TAG).performClick()

        assertEquals("https://example.org/wp-json/clm-mobile/v1", pairedServer)
        assertEquals(expectedCode, pairedCode)
        assertEquals(DeviceMode.ADMIN, pairedMode)
    }

    @Test
    fun pairing_participantQrCannotOfferOrSubmitAdministratorMode() {
        var pairedMode: DeviceMode? = null
        val expectedCode = "B".repeat(43)
        val pairing = mutableStateOf(false)

        setContentWithFontScale(1f) {
            CongregationAssistantTheme(darkTheme = false) {
                PairingScreen(
                    pairing = pairing.value,
                    error = null,
                    suggestedDeviceName = "Test phone",
                    onPair = { _, _, mode, _ -> pairedMode = mode },
                    onDismissError = {},
                    hasCameraPermission = { true },
                    scannerContent = { onResult, _, _ ->
                        LaunchedEffect(Unit) {
                            onResult(pairingQrPayload("participant", expectedCode))
                        }
                    },
                )
            }
        }

        composeRule.onNodeWithText("Scan pairing QR code").performClick()
        composeRule.waitUntil(timeoutMillis = 5_000) {
            composeRule.onAllNodesWithTag(PAIRING_CONNECT_BUTTON_TAG)
                .fetchSemanticsNodes().isNotEmpty()
        }
        composeRule.onNodeWithText("Participant connection").assertExists()
        composeRule.onNodeWithText("Connects to example.org").assertExists()
        composeRule.onNode(
            hasText("Administrator") and hasClickAction(),
        ).assertDoesNotExist()
        composeRule.onNodeWithTag(PAIRING_CONNECT_BUTTON_TAG)
            .assertIsDisplayed()
            .performClick()

        assertEquals(DeviceMode.PARTICIPANT, pairedMode)

        // Connecting resets the scanned state; the form and Connect's progress must
        // stay on screen instead of folding back to the two start buttons.
        composeRule.runOnUiThread { pairing.value = true }
        composeRule.onNodeWithTag(PAIRING_CONNECT_BUTTON_TAG).assertExists()
        composeRule.onNodeWithText("Connecting securely…").assertExists()
        composeRule.onNodeWithTag(PAIRING_ADVANCED_TAG).assertDoesNotExist()
    }

    @Test
    fun pairing_invalidQrDoesNotDismissTheExistingRecoveryAction() {
        var recoveryDismissed = false
        val recoveryMessage = "This phone needs a fresh pairing code."

        setContentWithFontScale(1f) {
            CongregationAssistantTheme(darkTheme = false) {
                PairingScreen(
                    pairing = false,
                    error = recoveryMessage,
                    suggestedDeviceName = "Test phone",
                    onPair = { _, _, _, _ -> },
                    onDismissError = { recoveryDismissed = true },
                    hasCameraPermission = { true },
                    scannerContent = { onResult, _, _ ->
                        LaunchedEffect(Unit) { onResult("not a pairing QR code") }
                    },
                )
            }
        }

        composeRule.onNodeWithTag(PAIRING_SCREEN_LIST_TAG)
            .performScrollToNode(hasText("Scan pairing QR code"))
        composeRule.onNodeWithText("Scan pairing QR code").performClick()
        composeRule.onNodeWithText(recoveryMessage).assertExists()
        composeRule.runOnIdle { assertFalse(recoveryDismissed) }
    }

    @Test
    fun pairing_failedReplacementScanInvalidatesThePreviouslyLoadedCode() {
        var scanAttempt = 0
        var pairInvoked = false
        val previousCode = "C".repeat(43)

        setContentWithFontScale(1f) {
            CongregationAssistantTheme(darkTheme = false) {
                PairingScreen(
                    pairing = false,
                    error = null,
                    suggestedDeviceName = "Test phone",
                    onPair = { _, _, _, _ -> pairInvoked = true },
                    onDismissError = {},
                    hasCameraPermission = { true },
                    scannerContent = { onResult, _, _ ->
                        LaunchedEffect(Unit) {
                            scanAttempt += 1
                            onResult(
                                if (scanAttempt == 1) {
                                    pairingQrPayload("admin", previousCode)
                                } else {
                                    "invalid replacement code"
                                },
                            )
                        }
                    },
                )
            }
        }

        composeRule.onNodeWithText("Scan pairing QR code").performClick()
        composeRule.waitUntil(timeoutMillis = 5_000) {
            composeRule.onAllNodesWithTag(PAIRING_CONNECT_BUTTON_TAG)
                .fetchSemanticsNodes().isNotEmpty()
        }
        composeRule.onNodeWithTag(PAIRING_CONNECT_BUTTON_TAG).assertIsDisplayed()

        composeRule.onNodeWithTag(PAIRING_SCREEN_LIST_TAG)
            .performScrollToNode(hasText("Scan pairing QR code"))
        composeRule.onNodeWithText("Scan pairing QR code").performClick()
        // The old code is gone: the screen folds back, and the typed setup starts empty.
        composeRule.onAllNodesWithTag(PAIRING_CONNECT_BUTTON_TAG).assertCountEquals(0)
        composeRule.onNodeWithTag(PAIRING_SCREEN_LIST_TAG)
            .performScrollToNode(hasTestTag(PAIRING_ADVANCED_TAG))
        composeRule.onNodeWithTag(PAIRING_ADVANCED_TAG).performClick()
        composeRule.onNodeWithTag(PAIRING_SCREEN_LIST_TAG)
            .performScrollToNode(hasText("Connect securely"))
        composeRule.onNodeWithTag(PAIRING_CONNECT_BUTTON_TAG)
            .assertIsNotEnabled()
            .performClick()
        composeRule.runOnIdle { assertFalse(pairInvoked) }
    }

    @Test
    fun pairing_cancelledScannerPreservesAnExplicitManualDraft() {
        var pairedServer: String? = null
        var pairedCode: String? = null
        var pairedMode: DeviceMode? = null
        val manualServer = "https://example.org/wp-json/clm-mobile/v1"
        val manualCode = "D".repeat(43)

        setContentWithFontScale(1f) {
            CongregationAssistantTheme(darkTheme = false) {
                PairingScreen(
                    pairing = false,
                    error = null,
                    suggestedDeviceName = "Test phone",
                    onPair = { server, code, mode, _ ->
                        pairedServer = server
                        pairedCode = code
                        pairedMode = mode
                    },
                    onDismissError = {},
                    hasCameraPermission = { true },
                    scannerContent = { _, _, onDismiss ->
                        LaunchedEffect(Unit) { onDismiss() }
                    },
                )
            }
        }

        composeRule.onNodeWithTag(PAIRING_SCREEN_LIST_TAG)
            .performScrollToNode(hasTestTag(PAIRING_ADVANCED_TAG))
        composeRule.onNodeWithTag(PAIRING_ADVANCED_TAG).performClick()
        composeRule.onNodeWithTag(PAIRING_SCREEN_LIST_TAG)
            .performScrollToNode(hasText("Server address"))
        composeRule.onNodeWithText("Server address").performTextInput(manualServer)
        composeRule.onNodeWithTag(PAIRING_SCREEN_LIST_TAG)
            .performScrollToNode(hasText("Pairing code"))
        composeRule.onNodeWithText("Pairing code").performTextInput(manualCode)
        composeRule.onNodeWithTag(PAIRING_SCREEN_LIST_TAG)
            .performScrollToNode(hasText("Scan pairing QR code"))
        composeRule.onNodeWithText("Scan pairing QR code").performClick()

        composeRule.onNodeWithTag(PAIRING_SCREEN_LIST_TAG)
            .performScrollToNode(hasText("Connect securely"))
        composeRule.onNodeWithTag(PAIRING_CONNECT_BUTTON_TAG).performClick()

        assertEquals(manualServer, pairedServer)
        assertEquals(manualCode, pairedCode)
        assertEquals(DeviceMode.ADMIN, pairedMode)
    }

    @Test
    fun pairing_manualParticipantChoiceSurvivesAConnectionAttemptAndRetry() {
        val pairing = mutableStateOf(false)
        setContentWithFontScale(1f) {
            CongregationAssistantTheme(darkTheme = false) {
                PairingScreen(
                    pairing = pairing.value,
                    error = null,
                    suggestedDeviceName = "Test phone",
                    onPair = { _, _, _, _ -> },
                    onDismissError = {},
                )
            }
        }

        composeRule.onNodeWithTag(PAIRING_SCREEN_LIST_TAG)
            .performScrollToNode(hasTestTag(PAIRING_ADVANCED_TAG))
        composeRule.onNodeWithTag(PAIRING_ADVANCED_TAG).performClick()
        // The connection type sits below the paste-a-link field, so scroll the list to it first.
        composeRule.onNodeWithTag(PAIRING_SCREEN_LIST_TAG)
            .performScrollToNode(hasText("Connection type"))
        composeRule.onNode(
            hasText("Participant") and hasClickAction(),
        )
            .performScrollTo()
            .performClick()
            .assertIsSelected()

        composeRule.runOnUiThread { pairing.value = true }
        composeRule.onNodeWithText("Participant").assertIsSelected()

        composeRule.runOnUiThread { pairing.value = false }
        composeRule.onNode(
            hasText("Participant") and hasClickAction(),
        ).assertIsSelected()
    }

    @Test
    fun pairing_advancedStartsClosedAndHoldsEveryTypedField() {
        setContentWithFontScale(2f) {
            CongregationAssistantTheme(darkTheme = false) {
                PairingScreen(
                    pairing = false,
                    error = null,
                    suggestedDeviceName = "Test phone",
                    onPair = { _, _, _, _ -> },
                    onDismissError = {},
                )
            }
        }

        // The QR code is the way in; nothing typed is on screen until Advanced opens.
        composeRule.onNodeWithText("Scan pairing QR code").assertIsDisplayed()
        for (typed in listOf("Server address", "Pairing code", "Connection type", "Connect link", "Use this link")) {
            composeRule.onNodeWithText(typed).assertDoesNotExist()
        }
        composeRule.onNodeWithTag(PAIRING_CONNECT_BUTTON_TAG).assertDoesNotExist()
        composeRule.onNodeWithTag(PAIRING_SCREEN_LIST_TAG)
            .performScrollToNode(hasTestTag(PAIRING_ADVANCED_TAG))
        composeRule.onNodeWithTag(PAIRING_ADVANCED_TAG)
            .assertIsDisplayed()
            .assert(SemanticsMatcher.expectValue(SemanticsProperties.StateDescription, "Closed"))
            .assert(SemanticsMatcher.expectValue(SemanticsProperties.Role, androidx.compose.ui.semantics.Role.Button))
        composeRule.onNodeWithTag(PAIRING_ADVANCED_TAG).assertHeightIsAtLeast(Dimens.minTouchTarget)
        composeRule.onNodeWithTag(PAIRING_ADVANCED_TAG).performClick()
        composeRule.onNodeWithTag(PAIRING_ADVANCED_TAG)
            .assert(SemanticsMatcher.expectValue(SemanticsProperties.StateDescription, "Open"))
        for (typed in listOf("Connect link", "Connection type", "Server address", "Pairing code")) {
            composeRule.onNodeWithTag(PAIRING_SCREEN_LIST_TAG).performScrollToNode(hasText(typed))
            composeRule.onNodeWithText(typed).assertIsDisplayed()
        }
        composeRule.onNodeWithTag(PAIRING_SCREEN_LIST_TAG)
            .performScrollToNode(hasTestTag(PAIRING_CONNECT_BUTTON_TAG))
        composeRule.onNodeWithTag(PAIRING_CONNECT_BUTTON_TAG).assertIsNotEnabled()

        // Closing it folds every typed field away again.
        composeRule.onNodeWithTag(PAIRING_SCREEN_LIST_TAG)
            .performScrollToNode(hasTestTag(PAIRING_ADVANCED_TAG))
        composeRule.onNodeWithTag(PAIRING_ADVANCED_TAG).performClick()
        composeRule.onNodeWithText("Server address").assertDoesNotExist()
        composeRule.onNodeWithTag(PAIRING_CONNECT_BUTTON_TAG).assertDoesNotExist()
    }

    @Test
    fun pairing_openedConnectLinkShowsTheWebsiteAndConnectsOnlyAfterATap() {
        var paired: Triple<String, String, DeviceMode>? = null
        var shown = 0
        val code = "L".repeat(43)
        val link = mutableStateOf<PairingDetails?>(
            PairingDetails("https://example.test/wp-json/clm-mobile/v1", code, DeviceMode.PARTICIPANT),
        )
        setContentWithFontScale(2f) {
            CongregationAssistantTheme(darkTheme = true) {
                PairingScreen(
                    pairing = false,
                    error = null,
                    suggestedDeviceName = "Test phone",
                    onPair = { server, pairingCode, mode, _ -> paired = Triple(server, pairingCode, mode) },
                    onDismissError = {},
                    incomingLink = link.value,
                    onIncomingLinkShown = {
                        shown += 1
                        link.value = null
                    },
                )
            }
        }

        composeRule.waitUntil(timeoutMillis = 5_000) {
            composeRule.onAllNodesWithTag(PAIRING_CONNECT_BUTTON_TAG).fetchSemanticsNodes().isNotEmpty()
        }
        composeRule.runOnIdle {
            assertEquals(1, shown)
            assertNull("Opening a link must never connect by itself.", paired)
        }
        composeRule.onNodeWithTag(PAIRING_SCREEN_LIST_TAG)
            .performScrollToNode(hasText("Participant connection"))
        composeRule.onNodeWithText("Participant connection").assertIsDisplayed()
        composeRule.onNodeWithText("Connects to example.test").assertExists()
        composeRule.onNodeWithText(CONNECT_LINK_OPENED_STATUS).assertExists()
        composeRule.onNodeWithText("Server address").assertDoesNotExist()
        composeRule.onNodeWithText(code).assertDoesNotExist()
        composeRule.onNode(hasText("Administrator") and hasClickAction()).assertDoesNotExist()
        composeRule.onNodeWithTag(PAIRING_SCREEN_LIST_TAG)
            .performScrollToNode(hasTestTag(PAIRING_CONNECT_BUTTON_TAG))
        composeRule.onNodeWithTag(PAIRING_CONNECT_BUTTON_TAG).performClick()

        composeRule.runOnIdle {
            assertEquals(
                Triple("https://example.test/wp-json/clm-mobile/v1", code, DeviceMode.PARTICIPANT),
                paired,
            )
        }
    }

    @Test
    fun pairing_pastedConnectLinkGetsTheSameReviewAndABadOneExplainsItself() {
        var paired: Triple<String, String, DeviceMode>? = null
        val code = "P".repeat(43)
        setContentWithFontScale(1f) {
            CongregationAssistantTheme(darkTheme = false) {
                PairingScreen(
                    pairing = false,
                    error = null,
                    suggestedDeviceName = "Test phone",
                    onPair = { server, pairingCode, mode, _ -> paired = Triple(server, pairingCode, mode) },
                    onDismissError = {},
                )
            }
        }

        composeRule.onNodeWithTag(PAIRING_SCREEN_LIST_TAG)
            .performScrollToNode(hasTestTag(PAIRING_ADVANCED_TAG))
        composeRule.onNodeWithTag(PAIRING_ADVANCED_TAG).performClick()
        composeRule.onNodeWithTag(PAIRING_SCREEN_LIST_TAG)
            .performScrollToNode(hasTestTag(PAIRING_PASTE_LINK_FIELD_TAG))
        composeRule.onNodeWithTag(PAIRING_USE_LINK_TAG).assertIsNotEnabled()
        composeRule.onNodeWithTag(PAIRING_PASTE_LINK_FIELD_TAG)
            .performTextInput("https://example.test/clm/connect/#c=short&r=%2Fwp-json%2Fclm-mobile%2Fv1")
        pressUseThisLink()
        composeRule.onNodeWithTag(PAIRING_SCREEN_LIST_TAG)
            .performScrollToNode(hasText("This connect link is incomplete or was changed. Ask for a new link."))
        composeRule.onNodeWithTag(PAIRING_SCREEN_LIST_TAG)
            .performScrollToNode(hasTestTag(PAIRING_CONNECT_BUTTON_TAG))
        composeRule.onNodeWithTag(PAIRING_CONNECT_BUTTON_TAG).assertIsNotEnabled()

        composeRule.onNodeWithTag(PAIRING_SCREEN_LIST_TAG)
            .performScrollToNode(hasTestTag(PAIRING_PASTE_LINK_FIELD_TAG))
        composeRule.onNodeWithTag(PAIRING_PASTE_LINK_FIELD_TAG)
            .performTextReplacement("https://example.test/clm/connect/#c=$code&r=%2Fwp-json%2Fclm-mobile%2Fv1")
        // The keyboard's Go key uses the link without reaching for the button.
        composeRule.onNodeWithTag(PAIRING_PASTE_LINK_FIELD_TAG).performImeAction()
        composeRule.onNodeWithTag(PAIRING_SCREEN_LIST_TAG)
            .performScrollToNode(hasText("Connects to example.test"))
        composeRule.onNodeWithText("Participant connection").assertExists()
        composeRule.onNodeWithTag(PAIRING_PASTE_LINK_FIELD_TAG).assertDoesNotExist()
        composeRule.runOnIdle { assertNull(paired) }
        composeRule.onNodeWithTag(PAIRING_SCREEN_LIST_TAG)
            .performScrollToNode(hasTestTag(PAIRING_CONNECT_BUTTON_TAG))
        composeRule.onNodeWithTag(PAIRING_CONNECT_BUTTON_TAG).performClick()
        composeRule.runOnIdle {
            assertEquals(Triple("https://example.test/wp-json/clm-mobile/v1", code, DeviceMode.PARTICIPANT), paired)
        }
    }

    /**
     * An administrator's connect link (plugin 0.1.230, marked m=a) is reviewed as a WordPress
     * account connection, which says it needs a screen lock, and connects in administrator mode
     * only after a tap, as a scanned administrator code does.
     */
    @Test
    fun pairing_pastedAdministratorLinkIsReviewedAsAWordPressAccountConnection() {
        var paired: Triple<String, String, DeviceMode>? = null
        val code = "Q".repeat(43)
        setContentWithFontScale(2f) {
            CongregationAssistantTheme(darkTheme = false) {
                PairingScreen(
                    pairing = false,
                    error = null,
                    suggestedDeviceName = "Test phone",
                    onPair = { server, pairingCode, mode, _ -> paired = Triple(server, pairingCode, mode) },
                    onDismissError = {},
                )
            }
        }

        composeRule.onNodeWithTag(PAIRING_SCREEN_LIST_TAG)
            .performScrollToNode(hasTestTag(PAIRING_ADVANCED_TAG))
        composeRule.onNodeWithTag(PAIRING_ADVANCED_TAG).performClick()
        composeRule.onNodeWithTag(PAIRING_SCREEN_LIST_TAG)
            .performScrollToNode(hasTestTag(PAIRING_PASTE_LINK_FIELD_TAG))
        composeRule.onNodeWithTag(PAIRING_PASTE_LINK_FIELD_TAG)
            .performTextInput("https://example.test/clm/connect/#c=$code&r=%2Fwp-json%2Fclm-mobile%2Fv1&m=a")
        pressUseThisLink()

        composeRule.onNodeWithTag(PAIRING_SCREEN_LIST_TAG)
            .performScrollToNode(hasText("Administrator connection"))
        composeRule.onNodeWithText("Administrator connection").assertIsDisplayed()
        composeRule.onNodeWithText(ADMIN_CONNECTION_EXPLANATION).assertExists()
        composeRule.onNodeWithText("Connects to example.test").assertExists()
        composeRule.onNodeWithText("Participant connection").assertDoesNotExist()
        // The review, not the typed setup: no connection type to change and no code on screen.
        composeRule.onNode(hasText("Participant") and hasClickAction()).assertDoesNotExist()
        composeRule.onNodeWithText(code).assertDoesNotExist()
        composeRule.runOnIdle { assertNull("Opening a link must never connect by itself.", paired) }
        composeRule.onNodeWithTag(PAIRING_SCREEN_LIST_TAG)
            .performScrollToNode(hasTestTag(PAIRING_CONNECT_BUTTON_TAG))
        composeRule.onNodeWithTag(PAIRING_CONNECT_BUTTON_TAG).performClick()
        composeRule.runOnIdle {
            assertEquals(Triple("https://example.test/wp-json/clm-mobile/v1", code, DeviceMode.ADMIN), paired)
        }
    }

    @Test
    fun connectLinks_largeTextCreateShareAndRevokeEachAskFirst() {
        val created = mutableStateOf<CreatedConnectLink?>(null)
        val creates = mutableListOf<String>()
        val shares = mutableListOf<String>()
        val revokes = mutableListOf<String>()
        val overview = ConnectLinkOverview(
            people = listOf(
                ConnectLinkPerson("participant-1", "Jordan Ellis", "Group 1"),
                ConnectLinkPerson("participant-2", "Alex Mokoena", "Group 2"),
            ),
            links = listOf(
                ConnectLink(
                    id = "link-waiting",
                    participantId = "participant-2",
                    participantName = "Alex Mokoena",
                    groupLabel = "Group 2",
                    createdByName = "Sam Secretary",
                    createdAt = "2030-01-01 12:00:00",
                    expiresAt = "2030-01-02 12:00:00",
                    usedAt = null,
                    revokedAt = null,
                    revokedByName = null,
                    status = ConnectLinkStatus.WAITING,
                ),
                ConnectLink(
                    id = "link-used",
                    participantId = "participant-1",
                    participantName = "Jordan Ellis",
                    groupLabel = "Group 1",
                    createdByName = null,
                    createdAt = "2030-01-01 08:00:00",
                    expiresAt = "2030-01-02 08:00:00",
                    usedAt = "2030-01-01 08:30:00",
                    revokedAt = null,
                    revokedByName = null,
                    status = ConnectLinkStatus.USED,
                ),
            ),
        )
        setContentWithFontScale(2f) {
            CongregationAssistantTheme(darkTheme = false) {
                ConnectScreen(
                    showLinks = true,
                    overview = overview,
                    busy = false,
                    created = created.value,
                    onRefresh = {},
                    onCreate = { creates += it },
                    onRevoke = { revokes += it },
                    onDismissCreated = { created.value = null },
                    connections = AppConnections(emptyList()),
                    connectionsBusy = false,
                    connectionsError = null,
                    onRevokeConnection = {},
                    onShare = { shares += it.id },
                )
            }
        }

        composeRule.onNodeWithTag(CONNECT_LINK_CREATE_TAG)
            .assertIsDisplayed()
            .assertHeightIsAtLeast(Dimens.minTouchTarget)
            .performClick()
        composeRule.onNode(isDialog()).assertExists()
        composeRule.onNodeWithTag(CONNECT_LINK_CONFIRM_CREATE_TAG).assertIsNotEnabled()
        composeRule.onNodeWithTag(CONNECT_LINK_PERSON_SEARCH_TAG).performTextInput("jordan")
        composeRule.onNode(hasText("Alex Mokoena") and hasClickAction()).assertDoesNotExist()
        composeRule.onNode(hasText("Jordan Ellis") and hasClickAction()).performClick()
        composeRule.onNodeWithTag(CONNECT_LINK_CONFIRM_CREATE_TAG).assertIsEnabled().performClick()
        composeRule.runOnIdle { assertEquals(listOf("participant-1"), creates) }

        composeRule.runOnUiThread {
            created.value = CreatedConnectLink(
                "link-new",
                "https://example.test/clm/connect/#c=${"N".repeat(43)}&r=%2Fwp-json%2Fclm-mobile%2Fv1",
                "2030-01-02 12:00:00",
                "Jordan Ellis",
            )
        }
        composeRule.onNodeWithText("Link for Jordan Ellis is ready").assertExists()
        composeRule.onNodeWithText("N".repeat(43), substring = true).assertDoesNotExist()
        composeRule.onNodeWithTag(CONNECT_LINKS_LIST_TAG).performScrollToNode(hasTestTag(CONNECT_LINK_SHARE_TAG))
        composeRule.onNodeWithTag(CONNECT_LINK_SHARE_TAG).performClick()
        composeRule.runOnIdle { assertEquals(listOf("link-new"), shares) }

        // Only the waiting link can be revoked, and revoking warns twice: what happens, then the
        // person's name must be typed.
        composeRule.onNodeWithTag(CONNECT_LINKS_LIST_TAG).performScrollToNode(hasText("Alex Mokoena"))
        composeRule.onAllNodesWithText("Revoke").assertCountEquals(1)
        composeRule.onNodeWithText("Revoke").performScrollTo().performClick()
        composeRule.onNodeWithText("Revoke the link for Alex Mokoena?").assertExists()
        composeRule.onNodeWithText("It stops working at once", substring = true).assertExists()
        composeRule.onNodeWithTag(REVOKE_CONTINUE_TAG).performClick()
        composeRule.onNodeWithTag(REVOKE_CONFIRM_TAG).assertIsNotEnabled()
        composeRule.onNodeWithTag(REVOKE_NAME_FIELD_TAG).performTextInput("alex mokoena")
        composeRule.runOnIdle { assertEquals(emptyList<String>(), revokes) }
        composeRule.onNode(hasTestTag(REVOKE_CONFIRM_TAG) and hasAnyAncestor(isDialog())).assertIsEnabled().performClick()
        composeRule.runOnIdle { assertEquals(listOf("link-waiting"), revokes) }
    }

    @Test
    fun participantReminders_largeTextExposeFourSingleLargeToggleTargets() {
        val reminderChanges = mutableListOf<Pair<String, Boolean>>()
        setContentWithFontScale(2f) {
            CongregationAssistantTheme(darkTheme = true) {
                SettingsScreen(
                    profile = null,
                    loading = false,
                    onRefresh = {},
                    onDisconnect = {},
                    reminders = ParticipantReminderUiState(
                        available = true,
                        exactLeadTimesSupported = true,
                        sevenDaysBeforeEnabled = true,
                        oneDayBeforeEnabled = true,
                        dailyEnabled = true,
                        weeklyEnabled = true,
                        monthlyReportEnabled = true,
                        permission = ReminderPermissionUiState.NEEDS_ANDROID_PERMISSION,
                    ),
                    notificationAccess = NotificationAccessUiState(status = NotificationAccess.ASK),
                    onMonthlyReportReminderChanged = {
                        reminderChanges += "Monthly field service report" to it
                    },
                    onSevenDaysBeforeReminderChanged = {
                        reminderChanges += "7 days before" to it
                    },
                    onOneDayBeforeReminderChanged = {
                        reminderChanges += "1 day before" to it
                    },
                    onDailyReminderChanged = {
                        reminderChanges += "On the day" to it
                    },
                    onWeeklyReminderChanged = {
                        reminderChanges += "Weekly overview" to it
                    },
                )
            }
        }

        composeRule.onNode(hasScrollAction())
            .performScrollToNode(hasText("Assignment reminders"))
        composeRule.onNodeWithText("Assignment reminders").assertIsDisplayed()
        // The explanation lives behind one ⓘ button instead of a paragraph.
        composeRule.onNodeWithText(reminderInfo(checksAfterUnlock = false)).assertDoesNotExist()
        composeRule.onNode(hasContentDescription("About assignment reminders"))
            .performScrollTo()
            .assertIsDisplayed()
            .performClick()
        composeRule.onNodeWithText(reminderInfo(checksAfterUnlock = false)).assertIsDisplayed()
        // A finger tap on ⓘ again closes it, and it stays closed.
        tapLikeAFinger(composeRule.onNode(hasContentDescription("About assignment reminders")))
        composeRule.onNodeWithText(reminderInfo(checksAfterUnlock = false)).assertDoesNotExist()
        composeRule.onAllNodes(
            SemanticsMatcher.keyIsDefined(SemanticsProperties.ToggleableState) and
                !hasTestTag(MESSAGE_NOTIFICATIONS_TOGGLE_TAG) and
                !hasTestTag(MONTHLY_REPORT_REMINDER_TOGGLE_TAG),
            useUnmergedTree = true,
        ).assertCountEquals(4)

        val reminderTitles = listOf(
            "Weekly overview",
            "7 days before",
            "1 day before",
            "On the day",
            // Below the reminder time, and as large a target as the four above it.
            "Monthly field service report",
        )
        composeRule.onNode(hasTestTag(MONTHLY_REPORT_REMINDER_TOGGLE_TAG))
            .assert(hasText("Monthly field service report") and hasClickAction())
        reminderTitles.forEachIndexed { index, title ->
            val matcher = hasText(title) and hasClickAction()
            composeRule.onAllNodes(matcher).assertCountEquals(1)
            val toggle = composeRule.onNode(matcher)
            toggle.performScrollTo().assertIsDisplayed()
            val bounds = toggle.getUnclippedBoundsInRoot()
            assertTrue(
                "$title row must retain a large touch target",
                bounds.bottom - bounds.top >= 64.dp,
            )
            toggle.performClick()
            composeRule.runOnIdle {
                assertEquals(
                    reminderTitles.take(index + 1).map { it to false },
                    reminderChanges.toList(),
                )
            }
        }

        // The reminders say why nothing arrives; the one button that fixes it is in Notifications.
        composeRule.onNodeWithText("Notifications are off, so reminders can't arrive. See Notifications above.")
            .performScrollTo()
            .assertIsDisplayed()
        // With five switches at double text size the reminders fill more than the screen, so
        // the Notifications card above them has left the lazy list: scroll the list back to it.
        composeRule.onNode(hasScrollAction())
            .performScrollToNode(hasTestTag(NOTIFICATIONS_CARD_TAG))
        composeRule.onNodeWithText("Allow notifications")
            .performScrollTo()
            .assertIsDisplayed()
    }

    @Test
    fun settingsNotifications_largeTextSaysWhetherAllowedAndOffersOneWayToFixIt() {
        val access = mutableStateOf(NotificationAccessUiState(status = NotificationAccess.ASK))
        var allowTaps = 0
        setContentWithFontScale(2f) {
            CongregationAssistantTheme(darkTheme = false) {
                SettingsScreen(
                    profile = null,
                    loading = false,
                    onRefresh = {},
                    onDisconnect = {},
                    reminders = ParticipantReminderUiState(
                        available = true,
                        exactLeadTimesSupported = true,
                        oneDayBeforeEnabled = true,
                        dailyEnabled = true,
                    ),
                    notificationAccess = access.value,
                    onAllowNotifications = { allowTaps += 1 },
                )
            }
        }
        val list = composeRule.onNode(hasScrollAction())
        fun showCard() = list.performScrollToNode(hasTestTag(NOTIFICATIONS_CARD_TAG))

        // Android will still show its dialog: the card says Off and asks.
        showCard()
        composeRule.onNodeWithText("Notifications").assertIsDisplayed()
        composeRule.onNodeWithTag(NOTIFICATIONS_STATUS_TAG).assertTextEquals("Off")
        composeRule.onNodeWithTag(NotificationsCardAction.ALLOW.tag)
            .performScrollTo()
            .assertIsDisplayed()
            .assertHeightIsAtLeast(48.dp)
            .performClick()
        composeRule.runOnIdle { assertEquals(1, allowTaps) }
        composeRule.onNodeWithTag(NotificationsCardAction.OPEN_SETTINGS.tag).assertDoesNotExist()

        // Android won't ask again: one way left, its settings.
        access.value = NotificationAccessUiState(status = NotificationAccess.REFUSED)
        showCard()
        composeRule.onNodeWithTag(NotificationsCardAction.ALLOW.tag).assertDoesNotExist()
        composeRule.onNodeWithTag(NotificationsCardAction.OPEN_SETTINGS.tag)
            .performScrollTo()
            .assertIsDisplayed()
            .assertHeightIsAtLeast(48.dp)
        composeRule.onNodeWithText(
            "Android won't ask again. To get assignment reminders and notice board alerts, turn on " +
                "notifications for this app in Android's settings.",
        ).assertExists()

        // Allowed, but the reminder channel was turned off on its own.
        access.value = NotificationAccessUiState(status = NotificationAccess.ALLOWED, remindersChannelOff = true)
        showCard()
        composeRule.onNodeWithTag(NOTIFICATIONS_STATUS_TAG).assertTextEquals("Partly off")
        composeRule.onNodeWithTag(NotificationsCardAction.OPEN_REMINDER_SETTINGS.tag)
            .performScrollTo()
            .assertIsDisplayed()
            .assertHeightIsAtLeast(48.dp)
        composeRule.onNodeWithTag(NotificationsCardAction.OPEN_SETTINGS.tag).assertDoesNotExist()

        // Allowed: nothing to fix.
        access.value = NotificationAccessUiState(status = NotificationAccess.ALLOWED)
        showCard()
        composeRule.onNodeWithTag(NOTIFICATIONS_STATUS_TAG).assertTextEquals("Allowed")
        NotificationsCardAction.entries.forEach { action ->
            composeRule.onNodeWithTag(action.tag).assertDoesNotExist()
        }
    }

    @Test
    fun administratorReminders_largeTextExplainUnlockAndSaveReminderTime() {
        val savedTimes = mutableListOf<Pair<Int, Int>>()
        setContentWithFontScale(2f) {
            CongregationAssistantTheme(darkTheme = false) {
                SettingsScreen(
                    profile = null,
                    loading = false,
                    onRefresh = {},
                    onDisconnect = {},
                    reminders = ParticipantReminderUiState(
                        available = true,
                        exactLeadTimesSupported = true,
                        dailyEnabled = true,
                        reminderHour = 18,
                        reminderMinute = 30,
                        checksAfterUnlock = true,
                    ),
                    onReminderTimeChanged = { hour, minute -> savedTimes += hour to minute },
                )
            }
        }
        val timeLabel = reminderTimeLabel(
            hour = 18,
            minute = 30,
            is24Hour = DateFormat.is24HourFormat(composeRule.activity),
        )

        composeRule.onNode(hasContentDescription("About assignment reminders"))
            .performScrollTo()
            .performClick()
        composeRule.onNodeWithText(reminderInfo(checksAfterUnlock = true)).assertIsDisplayed()
        // A finger tap anywhere else closes it too. At double text size on a
        // small phone the explanation covers the heading, so tap the margin.
        tapScreenMarginBeside(composeRule.onNodeWithText(reminderInfo(checksAfterUnlock = true)))
        composeRule.onNodeWithText(reminderInfo(checksAfterUnlock = true)).assertDoesNotExist()
        // The time row is a button, so the four reminder switches stay distinct.
        // (The monthly report switch below the time is not an assignment reminder, and
        // the notice board alerts switch further down is not a reminder.)
        composeRule.onAllNodes(
            SemanticsMatcher.keyIsDefined(SemanticsProperties.ToggleableState) and
                !hasTestTag(MESSAGE_NOTIFICATIONS_TOGGLE_TAG) and
                !hasTestTag(MONTHLY_REPORT_REMINDER_TOGGLE_TAG),
            useUnmergedTree = true,
        ).assertCountEquals(4)
        val timeRow = composeRule.onNode(hasText(timeLabel) and hasClickAction())
        timeRow.performScrollTo().assertIsDisplayed().assertIsEnabled()
        val bounds = timeRow.getUnclippedBoundsInRoot()
        assertTrue(
            "Reminder time row must retain a large touch target",
            bounds.bottom - bounds.top >= 64.dp,
        )

        timeRow.performClick()
        composeRule.onNodeWithText("Cancel").assertIsDisplayed()
        composeRule.onNodeWithText("Save").assertIsDisplayed().performClick()
        composeRule.runOnIdle {
            assertEquals(listOf(18 to 30), savedTimes)
        }
    }

    @Test
    fun legacyReminderKeys_showReconnectGuidanceAndDisableToggles() {
        setContentWithFontScale(2f) {
            CongregationAssistantTheme(darkTheme = false) {
                SettingsScreen(
                    profile = null,
                    loading = false,
                    onRefresh = {},
                    onDisconnect = {},
                    reminders = ParticipantReminderUiState(
                        available = true,
                        reconnectRequired = true,
                    ),
                )
            }
        }

        composeRule.onNode(hasScrollAction())
            .performScrollToNode(hasText("Pair again to use reminders"))
        composeRule.onNodeWithText("Pair again to use reminders").assertIsDisplayed()
        listOf(
            "Weekly overview",
            "7 days before",
            "1 day before",
            "On the day",
        ).forEach { title ->
            composeRule.onNode(
                hasText(title) and
                    SemanticsMatcher.keyIsDefined(SemanticsProperties.Disabled),
            ).performScrollTo().assertIsNotEnabled()
        }
        composeRule.onNodeWithText("Disconnect and pair again")
            .performScrollTo()
            .assertIsDisplayed()
            .performClick()
        composeRule.onNodeWithText("Disconnect this phone?").assertIsDisplayed()
        composeRule.onNodeWithText("Keep connected").assertIsDisplayed()
    }

    @Test
    fun legacyServer_disablesOnlyUnavailableAdvanceReminderChoices() {
        val reminderChanges = mutableListOf<Pair<String, Boolean>>()
        setContentWithFontScale(2f) {
            CongregationAssistantTheme(darkTheme = false) {
                SettingsScreen(
                    profile = null,
                    loading = false,
                    onRefresh = {},
                    onDisconnect = {},
                    reminders = ParticipantReminderUiState(
                        available = true,
                        exactLeadTimesSupported = false,
                        sevenDaysBeforeEnabled = true,
                    ),
                    onSevenDaysBeforeReminderChanged = {
                        reminderChanges += "7 days before" to it
                    },
                )
            }
        }

        // The unavailable choices say why on their own rows.
        composeRule.onNode(hasScrollAction()).performScrollToNode(
            hasText("1 day before") and hasText("Needs a WordPress plugin update"),
        )
        composeRule.onNode(hasText("1 day before") and hasText("Needs a WordPress plugin update"))
            .assertIsDisplayed()
        composeRule.onNode(hasText("7 days before") and hasClickAction())
            .performScrollTo()
            .assertIsEnabled()
            .performClick()
        composeRule.runOnIdle {
            assertEquals(listOf("7 days before" to false), reminderChanges)
        }
        composeRule.onNode(
            hasText("1 day before") and
                SemanticsMatcher.keyIsDefined(SemanticsProperties.Disabled),
        )
            .performScrollTo()
            .assertIsNotEnabled()
        listOf("Weekly overview", "On the day").forEach { title ->
            composeRule.onNode(hasText(title) and hasClickAction())
                .performScrollTo()
                .assertIsEnabled()
        }
    }

    @Test
    fun settingsStorage_largeTextClearsTheSavedCopyAndDeletesMapsOnlyAfterConfirming() {
        val actions = mutableListOf<String>()
        val storage = mutableStateOf(StorageUiState(keepOfflineCopy = true, savedCopyBytes = 84_000, mapsBytes = 2_100_000))
        setContentWithFontScale(2f) {
            CongregationAssistantTheme(darkTheme = false) {
                SettingsScreen(
                    profile = null,
                    loading = false,
                    onRefresh = {},
                    onDisconnect = {},
                    storage = storage.value,
                    showDownloadedMaps = true,
                    downloadedMapCount = 3,
                    onShowStorage = { actions += "sizes" },
                    onKeepOfflineCopyChanged = { keep ->
                        actions += "keep $keep"
                        storage.value = storage.value.copy(keepOfflineCopy = keep)
                    },
                    onClearSavedCopy = {
                        actions += "clear"
                        storage.value = storage.value.copy(savedCopyBytes = 0)
                    },
                    onDeleteDownloadedMaps = { actions += "delete maps" },
                )
            }
        }

        // Opening Settings measures what is stored.
        composeRule.runOnIdle { assertEquals(listOf("sizes"), actions) }
        // The list composes only what is near the screen; on a small one the storage card starts below it.
        composeRule.onNode(hasScrollAction()).performScrollToNode(hasTestTag(KEEP_OFFLINE_COPY_TAG))
        // With a saved copy present, turning off offline copy asks first; canceling keeps it on.
        composeRule.onNodeWithTag(KEEP_OFFLINE_COPY_TAG).performScrollTo().performClick()
        composeRule.onNodeWithText("Turn off offline copy?").assertIsDisplayed()
        composeRule.onNodeWithText("network connection", substring = true).assertIsDisplayed()
        composeRule.onNodeWithText("Cancel").performClick()
        composeRule.runOnIdle {
            assertEquals(listOf("sizes"), actions)
            assertEquals(true, storage.value.keepOfflineCopy)
        }

        composeRule.onNode(hasScrollAction()).performScrollToNode(hasTestTag(CLEAR_SAVED_COPY_TAG))
        composeRule.onNodeWithTag(CLEAR_SAVED_COPY_TAG).performScrollTo().assertIsEnabled().performClick()
        // Nothing is erased until the dialog is confirmed.
        composeRule.onNodeWithText("Clear the saved copy?").assertIsDisplayed()
        composeRule.onNodeWithText("Cancel").performClick()
        composeRule.runOnIdle { assertEquals(listOf("sizes"), actions) }
        composeRule.onNodeWithTag(CLEAR_SAVED_COPY_TAG).performScrollTo().performClick()
        composeRule.onNode(hasText("Clear") and hasClickAction()).performClick()
        composeRule.onNodeWithText("No saved copy yet").performScrollTo().assertIsDisplayed()
        composeRule.onNodeWithTag(CLEAR_SAVED_COPY_TAG).assertIsNotEnabled()

        composeRule.onNodeWithTag(DELETE_DOWNLOADED_MAPS_TAG).performScrollTo().assertIsEnabled().performClick()
        composeRule.onNodeWithText("Delete downloaded maps?").assertIsDisplayed()
        composeRule.onNodeWithText("You can save them again from Maps.", substring = true).assertIsDisplayed()
        composeRule.onNode(hasText("Delete") and hasClickAction()).performClick()

        composeRule.onNodeWithTag(KEEP_OFFLINE_COPY_TAG).performScrollTo().performClick()
        composeRule.runOnIdle {
            assertEquals(listOf("sizes", "clear", "delete maps", "keep false"), actions)
        }
    }

    @Test
    fun openSourceNotices_largeTextKeepsDialogActionReachable() {
        setContentWithFontScale(2f) {
            MaterialTheme {
                SettingsScreen(
                    profile = null,
                    loading = false,
                    onRefresh = {},
                    onDisconnect = {},
                )
            }
        }

        composeRule.onNode(hasScrollAction())
            .performScrollToNode(hasText("Open-source licenses"))
        composeRule.onNodeWithText("Open-source licenses")
            .assertIsDisplayed()
            .performClick()

        composeRule.onNodeWithText("Open-source notices").assertIsDisplayed()
        composeRule.onNodeWithText("Apache License 2.0").assertExists()
        composeRule.onNodeWithText("Close").assertIsDisplayed()
    }

    @Test
    fun infoTip_aTextTallerThanTheScreenScrollsToItsEnd() {
        // A popup takes its text size from the phone, not from setContentWithFontScale, so the text
        // is long here instead of large: too tall for every phone the suite runs on.
        val text = List(8) { MESSAGE_NOTIFICATION_INFO }.joinToString(" ")
        composeRule.setContent {
            CongregationAssistantTheme(darkTheme = false) { InfoTip(text = text, topic = "notice board alerts") }
        }
        composeRule.onNode(hasContentDescription("About notice board alerts")).performClick()

        val explanation = composeRule.onNodeWithText(text).assertIsDisplayed()
        val scroll = { explanation.fetchSemanticsNode().config[SemanticsProperties.VerticalScrollAxisRange] }
        assertTrue("The text has to be taller than the screen here.", scroll().maxValue() > 0f)
        repeat(10) { explanation.performTouchInput { swipeUp() } }
        composeRule.waitForIdle()
        assertEquals(scroll().maxValue(), scroll().value(), 0.5f)
    }

    /**
     * A tap through Android's input system, like a finger. performClick goes
     * straight to the node and never reaches a popup window, so it can't show
     * how an open tooltip handles the tap. The UI settles between press and
     * release, as it does during a real ~100 ms tap.
     */
    private fun tapLikeAFinger(node: SemanticsNodeInteraction) {
        val target = node.fetchSemanticsNode()
        tapLikeAFingerAt(
            target.positionOnScreen + Offset(target.size.width / 2f, target.size.height / 2f),
        )
    }

    /**
     * A finger tap on the empty screen margin beside [node], level with its
     * middle: outside any popup, and on nothing that reacts to a tap.
     */
    private fun tapScreenMarginBeside(node: SemanticsNodeInteraction) {
        val target = node.fetchSemanticsNode()
        val screenWidth = composeRule.activity.window.decorView.width.toFloat()
        tapLikeAFingerAt(
            Offset(screenWidth - 4f, target.positionOnScreen.y + target.size.height / 2f),
        )
    }

    /**
     * Injected taps go to whichever window is on top. A busy emulator, which is
     * what CI runs, can leave a system "... isn't responding" dialog for the
     * launcher on screen. It is touch-modal, so it swallows every tap meant for
     * the app and an open tooltip never sees the tap outside it. Press its Wait
     * button so the tap reaches the app, and fail plainly if it will not close.
     */
    private fun dismissSystemNotRespondingDialog() {
        val automation = InstrumentationRegistry.getInstrumentation().uiAutomation
        fun waitButton() = automation.rootInActiveWindow
            ?.findAccessibilityNodeInfosByViewId("android:id/aerr_wait")
            ?.firstOrNull()
        repeat(3) {
            val button = waitButton() ?: return
            button.performAction(AccessibilityNodeInfo.ACTION_CLICK)
            try {
                composeRule.waitUntil(timeoutMillis = 5_000) { waitButton() == null }
            } catch (_: Throwable) {
                // Retry clicking the ANR dialog wait button on the next iteration.
            }
        }
        assertTrue(
            "A system \"isn't responding\" dialog is covering the app and would not close",
            waitButton() == null,
        )
    }

    private fun tapLikeAFingerAt(center: Offset) {
        dismissSystemNotRespondingDialog()
        val automation = InstrumentationRegistry.getInstrumentation().uiAutomation
        val downTime = SystemClock.uptimeMillis()
        listOf(MotionEvent.ACTION_DOWN, MotionEvent.ACTION_UP).forEach { action ->
            val event = MotionEvent.obtain(
                downTime,
                SystemClock.uptimeMillis(),
                action,
                center.x,
                center.y,
                0,
            )
            event.source = InputDevice.SOURCE_TOUCHSCREEN
            try {
                // Before Android 13 a tap outside a focusable popup is consumed by
                // the popup (that is how it closes) and reported as not delivered.
                // The caller asserts the tap's real effect instead.
                automation.injectInputEvent(event, true)
            } finally {
                event.recycle()
            }
            composeRule.waitForIdle()
        }
    }

    /**
     * The saved card is decoded off the main thread, which Compose's idling does
     * not wait for, so the map can appear after the screen first settles. Scroll
     * to the card's heading so its row is composed, wait for the decoded map to
     * be published, then scroll the map itself into view.
     */
    private fun scrollToTerritoryMapCard() {
        composeRule.onNode(hasScrollAction()).performScrollToNode(hasText("Saved S-12 preview"))
        composeRule.waitUntil(timeoutMillis = 10_000) {
            composeRule.onAllNodes(hasContentDescription("Territory 12 map card"))
                .fetchSemanticsNodes().isNotEmpty()
        }
        composeRule.onNode(hasScrollAction())
            .performScrollToNode(hasContentDescription("Territory 12 map card"))
    }

    /** Lazy rows exist only once scrolled near, so scroll the page's list, not the row. */
    private fun scrollFieldServiceTo(matcher: SemanticsMatcher) {
        composeRule.onNode(hasScrollAction()).performScrollToNode(matcher)
    }

    /** How far down the Field service list is scrolled: larger is further down the page. */
    private fun fieldServiceScrollPosition(): Float = composeRule.onNode(hasScrollAction())
        .fetchSemanticsNode()
        .config[SemanticsProperties.VerticalScrollAxisRange]
        .value()

    /** Nothing in the whole Field service list, on screen or scrolled out of it, matches [matcher]. */
    private fun assertNotInFieldServiceList(matcher: SemanticsMatcher) {
        val missing = runCatching { scrollFieldServiceTo(matcher) }.exceptionOrNull()
        assertTrue("Nothing in the Field service list should match ${matcher.description}", missing is AssertionError)
    }

    /** On a day in March 2030: February is due and was never sent; March is still running. */
    private fun familyReportMonths(): List<SelfReportMonth> = listOf(
        SelfReportMonth(2, 2030, null, due = true, dueFrom = LocalDate.parse("2030-03-01")),
        SelfReportMonth(3, 2030, null, due = false, dueFrom = LocalDate.parse("2030-04-01")),
    )

    private fun familyReportOverview(): SelfReportOverview = SelfReportOverview(
        people = listOf(
            SelfReportPerson(
                participantId = "parent",
                displayName = "Ruth Moyo",
                isSelf = true,
                pioneerStatus = "none",
                isContinuousAuxiliary = false,
                months = familyReportMonths(),
            ),
            SelfReportPerson(
                participantId = "child",
                displayName = "Anele Moyo",
                isSelf = false,
                pioneerStatus = "none",
                isContinuousAuxiliary = false,
                months = familyReportMonths(),
            ),
        ),
    )

    private fun fieldServiceReport(participantId: String, name: String, groupId: Int) = FieldServiceReport(
        id = null,
        participantId = participantId,
        groupId = groupId,
        displayName = name,
        month = 3,
        year = 2030,
        ministry = false,
        bibleStudies = 0,
        hours = null,
        pioneerAux = false,
        remarks = null,
    )

    /** A service year like the shared contract fixture's: counts in September to November only. */
    private fun attendanceGraphServiceYear(): AttendanceServiceYear {
        val none = AttendanceKindTotals(0, 0, null)
        val counted = mapOf(
            0 to (AttendanceKindTotals(4, 412, 103) to AttendanceKindTotals(4, 520, 130)),
            1 to (none to AttendanceKindTotals(4, 540, 135)),
            2 to (AttendanceKindTotals(2, 198, 99) to AttendanceKindTotals(2, 250, 125)),
        )
        return AttendanceServiceYear(
            serviceYear = 2027,
            currentServiceYear = 2027,
            months = List(12) { index ->
                AttendanceSummaryMonth(
                    month = (index + 8) % 12 + 1,
                    year = if (index < 4) 2026 else 2027,
                    midweek = counted[index]?.first ?: none,
                    weekend = counted[index]?.second ?: none,
                )
            },
            midweekAverage = 101,
            weekendAverage = 130,
        )
    }

    /** The last twelve months as in the shared contract fixture, up to Sunday 15 November 2026. */
    private fun attendanceGraphRecent() = RecentAttendance(
        today = "2026-11-15",
        from = "2025-11-16",
        to = "2026-11-15",
        meetings = listOf(
            RecentAttendanceMeeting("midweek", "2025-11-17", "2025-11-20", 98, skipped = false, circuitVisit = false),
            RecentAttendanceMeeting("weekend", "2025-11-17", "2025-11-23", 121, skipped = false, circuitVisit = false),
            RecentAttendanceMeeting("midweek", "2026-06-29", "2026-07-02", null, skipped = true, circuitVisit = false),
            RecentAttendanceMeeting("weekend", "2026-06-29", "2026-07-05", null, skipped = true, circuitVisit = false),
            RecentAttendanceMeeting("midweek", "2026-09-28", "2026-09-29", 110, skipped = false, circuitVisit = true),
            RecentAttendanceMeeting("weekend", "2026-09-28", "2026-10-04", 142, skipped = false, circuitVisit = false),
            RecentAttendanceMeeting("midweek", "2026-11-09", "2026-11-12", 101, skipped = false, circuitVisit = false),
            RecentAttendanceMeeting("weekend", "2026-11-09", "2026-11-15", null, skipped = false, circuitVisit = false),
        ),
    )

    /** How each of the app's open dialog windows meets the keyboard; call on the main thread. */
    private fun dialogKeyboardModes(): List<Int> =
        WindowInspector.getGlobalWindowViews()
            .mapNotNull { it.layoutParams as? WindowManager.LayoutParams }
            .filter { it.type == WindowManager.LayoutParams.TYPE_APPLICATION }
            .map { it.softInputMode and WindowManager.LayoutParams.SOFT_INPUT_MASK_ADJUST }

    /**
     * Presses "Use this link" the way a screen reader does. While the keyboard opens or closes, the
     * list still scrolls to follow the text field, and a touch on a moving list only stops it: the
     * tap was lost in full runs on API 35 and 37 (2026-12-22).
     */
    private fun pressUseThisLink() {
        composeRule.onNodeWithTag(PAIRING_SCREEN_LIST_TAG)
            .performScrollToNode(hasTestTag(PAIRING_USE_LINK_TAG))
        composeRule.onNodeWithTag(PAIRING_USE_LINK_TAG)
            .assertIsEnabled()
            .performSemanticsAction(SemanticsActions.OnClick)
    }

    /** Closes a keyboard that the test before this one left open, and waits until it is gone. */
    private fun closeKeyboardLeftOpen() {
        composeRule.waitUntil(timeoutMillis = 5_000) {
            composeRule.runOnUiThread {
                val window = composeRule.activity.window
                WindowCompat.getInsetsController(window, window.decorView).hide(WindowInsetsCompat.Type.ime())
                ViewCompat.getRootWindowInsets(window.decorView)?.isVisible(WindowInsetsCompat.Type.ime()) == false
            }
        }
    }

    private fun setContentWithFontScale(
        fontScale: Float,
        content: @androidx.compose.runtime.Composable () -> Unit,
    ) {
        composeRule.setContent {
            val density = LocalDensity.current
            CompositionLocalProvider(
                LocalDensity provides Density(density.density, fontScale),
                content = content,
            )
        }
    }

    /** How wide the phone is and how large the user's text is, for drawing the bottom bar. */
    private data class NavigationScreen(val widthDp: Float, val fontScale: Float)

    /**
     * Draws [bar] at the bottom of the app's own theme, on a phone exactly as wide as
     * [screen] says. Like Android's display-size setting, it changes how many pixels
     * make a dp, so even a wider-than-real screen keeps the whole bar in view.
     */
    private fun setNavigationBarContent(
        screen: State<NavigationScreen>,
        bar: @androidx.compose.runtime.Composable () -> Unit,
    ) {
        composeRule.setContent {
            BoxWithConstraints {
                val size = screen.value
                CompositionLocalProvider(
                    LocalDensity provides Density(constraints.maxWidth / size.widthDp, size.fontScale),
                ) {
                    CongregationAssistantTheme(darkTheme = false) {
                        // The theme's surface fills the screen; the column keeps the bar its own height.
                        Column(verticalArrangement = Arrangement.Bottom) { bar() }
                    }
                }
            }
        }
    }

    /**
     * Draws the bar on every phone from 320dp to 480dp wide at text sizes from 100% to
     * 200%, then held sideways, checking each time that [labels] are whole and share
     * one size (see [assertNavigationLabelsWhole]). Sideways, they keep the full 200%.
     */
    private fun assertNavigationLabelsFitEverySize(
        screen: MutableState<NavigationScreen>,
        labels: List<String>,
    ) {
        listOf(320f, 360f, 411f, 480f).forEach { widthDp ->
            listOf(1f, 1.3f, 1.5f, 2f).forEach { fontScale ->
                screen.value = NavigationScreen(widthDp, fontScale)
                assertNavigationLabelsWhole(labels, screen.value)
            }
        }
        screen.value = NavigationScreen(widthDp = 800f, fontScale = 2f)
        assertEquals(
            "Held sideways, the labels keep the user's full text size",
            2f,
            assertNavigationLabelsWhole(labels, screen.value),
            0f,
        )
    }

    /**
     * Checks that every one of [labels] is whole (never cut short with "…"), drawn in
     * the app's own label type, and that all share one size: the user's own, or the
     * largest the narrowest tab has room for. Returns that size as a font scale.
     */
    private fun assertNavigationLabelsWhole(labels: List<String>, screen: NavigationScreen): Float {
        val where = "${screen.widthDp.toInt()}dp at ${(screen.fontScale * 100).toInt()}%"
        composeRule.waitForIdle()
        val layouts = labels.map { label ->
            val visibleLabel = composeRule.onNodeWithText(label, useUnmergedTree = true)
            visibleLabel.assertIsDisplayed()
            val textLayouts = mutableListOf<TextLayoutResult>()
            val getTextLayout = visibleLabel.fetchSemanticsNode()
                .config[SemanticsActions.GetTextLayoutResult]
                .action
            assertTrue("The $label label must expose its text layout ($where)", getTextLayout?.invoke(textLayouts) == true)
            val layout = textLayouts.single()
            assertFalse("The $label label must not be cut short ($where)", layout.isLineEllipsized(0))
            // The app's 15sp SemiBold labels, not Material's smaller default.
            assertEquals("$label type size ($where)", 15f, layout.layoutInput.style.fontSize.value, 0f)
            assertEquals("$label type weight ($where)", FontWeight.SemiBold, layout.layoutInput.style.fontWeight)
            layout
        }
        val labelScales = layouts.map { it.layoutInput.density.fontScale }.distinct()
        assertEquals("Every label in the bar shares one size ($where): $labelScales", 1, labelScales.size)
        val labelScale = labelScales.single()
        assertTrue("Labels never grow past the user's text size ($where)", labelScale <= screen.fontScale)
        if (labelScale < screen.fontScale && labelScale > MIN_NAVIGATION_LABEL_FONT_SCALE) {
            // Shrunk only as far as needed: the widest label nearly fills the narrowest tab.
            val narrowestTab = composeRule
                .onAllNodes(SemanticsMatcher.expectValue(SemanticsProperties.Role, Role.Tab))
                .fetchSemanticsNodes()
                .minOf { it.boundsInRoot.width }
            val widestLabel = layouts.maxOf { it.size.width }.toFloat()
            assertTrue(
                "Labels at ${labelScale * 100}% use $widestLabel of $narrowestTab px; they could be larger ($where)",
                widestLabel >= narrowestTab * 0.95f,
            )
        }
        return labelScale
    }

    private fun territoryJpegFixture(): ByteArray {
        val bitmap = Bitmap.createBitmap(1_600, 800, Bitmap.Config.ARGB_8888)
        return try {
            ByteArrayOutputStream().use { output ->
                assertTrue(bitmap.compress(Bitmap.CompressFormat.JPEG, 90, output))
                output.toByteArray()
            }
        } finally {
            bitmap.recycle()
        }
    }

    private fun pairingQrPayload(mode: String, pairingCode: String): String =
        """{"version":2,"server":"https://example.org/wp-json/clm-mobile/v1","pairingCode":"$pairingCode","mode":"$mode","clientType":"android"}"""

    private fun administratorSchedule(): Schedule {
        val assignment = PartAssignment(
            id = "assignment-1",
            role = "student",
            participantId = "participant-1",
            displayName = "Alex Example",
        )
        val part = MeetingPart(
            id = "part-1",
            section = "living_as_christians",
            partNumber = 1,
            title = "Apply Yourself to Reading and Teaching",
            duration = 10,
            partType = "student",
            songNumber = null,
            startTimeOverride = null,
            assignments = listOf(assignment),
            assignmentSlots = listOf(
                AssignmentSlot(
                    role = "student",
                    assignment = assignment,
                    canChange = true,
                    canClear = true,
                ),
            ),
        )
        return Schedule(
            from = "2030-01-01",
            to = "2030-03-31",
            weeks = listOf(
                MeetingWeek(
                    id = "week-1",
                    weekDate = "2030-01-07",
                    bibleReading = "Matthew 1–3",
                    meetingDate = "2030-01-09",
                    sundayDate = "2030-01-13",
                    cancelled = false,
                    rowVersion = "1",
                    parts = listOf(part),
                    supportAssignments = emptyList(),
                ),
            ),
            serviceAssignments = emptyList(),
            publicTalks = emptyList(),
            contractVersion = 2,
            siteToday = "2030-01-09",
            congregationName = "Riverside Congregation",
        )
    }

    /**
     * The administrator fixture's week with a chairman, moved from Thursday to Wednesday for a
     * circuit overseer visit; an ordinary week after it; Sunday's talk; and the congregation's labels.
     */
    private fun participantSchedule(): Schedule {
        val base = administratorSchedule()
        val chairman = PartAssignment(
            id = "assignment-chairman",
            role = "chairman",
            participantId = "participant-2",
            displayName = "Chris Chair",
        )
        val chairmanPart = MeetingPart(
            id = "part-chairman",
            section = "treasures",
            partNumber = 0,
            title = "Chairman",
            duration = null,
            partType = "chairman",
            songNumber = null,
            startTimeOverride = null,
            assignments = listOf(chairman),
        )
        val visitWeek = base.weeks.single().let { week ->
            week.copy(
                parts = listOf(chairmanPart) + week.parts,
                nominalMeetingDate = "2030-01-10",
                rescheduled = true,
                circuitVisit = true,
            )
        }
        val nextWeek = visitWeek.copy(
            id = "week-2",
            weekDate = "2030-01-14",
            bibleReading = "Matthew 4–6",
            meetingDate = "2030-01-17",
            nominalMeetingDate = "2030-01-17",
            sundayDate = "2030-01-20",
            weekendDate = "2030-01-20",
            rescheduled = false,
            circuitVisit = false,
        )
        return base.copy(
            weeks = listOf(visitWeek, nextWeek),
            publicTalks = listOf(upcomingTalk(id = "talk-sunday", date = "2030-01-13")),
            terminology = ScheduleTerminology(
                midweekMeetingLabel = "Thursday meeting",
                weekendMeetingLabel = "Sunday meeting",
                publicTalkLabel = "Public talk",
            ),
        )
    }

    @Test
    fun lockedAdministratorConnection_largeTextProvidesOneClearRetryAction() {
        var retried = false
        setContentWithFontScale(2f) {
            CongregationAssistantTheme(darkTheme = false) {
                LockedConnectionScreen(
                    message = "Unlock this phone, then try the WordPress-account action again.",
                    onRetry = { retried = true },
                )
            }
        }

        composeRule.onNodeWithText("Unlock your phone").assertIsDisplayed()
        composeRule.onNodeWithText(
            "Unlock this phone, then try the WordPress-account action again.",
        ).assertIsDisplayed()
        composeRule.onNodeWithText("Try again")
            .assertIsDisplayed()
            .performClick()
        assertTrue(retried)
    }

    @Test
    fun connectedHeader_aScreenReachedFromAnotherHasALargeNamedBackButton() {
        var backs = 0
        val showBack = mutableStateOf(true)
        setContentWithFontScale(2f) {
            CongregationAssistantTheme(darkTheme = false) {
                ConnectedAppHeader(
                    congregationName = "Northbridge",
                    tab = AppTab.FIELD_SERVICE,
                    onBack = { backs += 1; Unit }.takeIf { showBack.value },
                    backDescription = "Back to More",
                )
            }
        }

        val back = composeRule.onNodeWithContentDescription("Back to More")
        back.assertIsDisplayed().assertHasClickAction()
        val bounds = back.getUnclippedBoundsInRoot()
        // Bounds come back through a float transform (47.999996dp for a 48dp button), so a
        // hair of rounding is allowed.
        val minimum = 48.dp - 0.01.dp
        assertTrue("The back button must be at least 48dp wide (was ${bounds.right - bounds.left})", bounds.right - bounds.left >= minimum)
        assertTrue("The back button must be at least 48dp tall (was ${bounds.bottom - bounds.top})", bounds.bottom - bounds.top >= minimum)
        back.performClick()
        composeRule.runOnIdle { assertEquals(1, backs) }
        composeRule.onNodeWithText("Field service").assertIsDisplayed()

        // A screen reached from the bottom bar has no back button.
        showBack.value = false
        composeRule.onNodeWithContentDescription("Back to More").assertDoesNotExist()
    }

    @Test
    fun connectedBack_anOpenTerritoryCardClosesBeforeTheAppNavigates() {
        var appBacks = 0
        var closed = false
        setContentWithFontScale(1f) {
            CongregationAssistantTheme(darkTheme = false) {
                // The app's own handler is registered first, as in the connected app.
                BackHandler { appBacks += 1 }
                TerritoriesScreen(
                    portfolio = null,
                    detailState = TerritoryDetailUiState(territoryId = "territory-12", loading = true),
                    loading = false,
                    onRefresh = {},
                    onOpenCard = {},
                    onCloseCard = { closed = true },
                )
            }
        }

        composeRule.activityRule.scenario.onActivity { activity ->
            activity.onBackPressedDispatcher.onBackPressed()
        }
        composeRule.runOnIdle {
            assertTrue(closed)
            assertEquals(0, appBacks)
        }
    }

    @Test
    fun overview_monthlyReportRowOpensTheReportOrHidesUntilNextMonth() {
        var opened = 0
        var hidden = 0
        val prompt = mutableStateOf<MonthlyReportRowText?>(
            MonthlyReportRowText("December report", "Not sent yet", "Your report for December 2029 has not been sent yet."),
        )
        setContentWithFontScale(2f) {
            CongregationAssistantTheme(darkTheme = false) {
                AssignmentsScreen(
                    assignments = participantAssignments(),
                    loading = false,
                    onOpenReport = { opened += 1 },
                    report = prompt.value,
                    onHideReport = { hidden += 1 },
                    schedule = null,
                    siteToday = LocalDate.parse("2030-01-09"),
                )
            }
        }

        composeRule.onNode(hasScrollAction()).performScrollToNode(hasTestTag(SELF_REPORT_OPEN_TAG))
        val row = composeRule.onNodeWithTag(SELF_REPORT_OPEN_TAG)
        row.assertIsDisplayed()
        composeRule.onNode(hasTestTag(SELF_REPORT_OPEN_TAG) and hasText("December report") and hasText("Not sent yet")).assertExists()
        // A screen reader hears the whole sentence, with the year.
        row.assertContentDescriptionEquals("December report, Your report for December 2029 has not been sent yet.")
        composeRule.onNode(hasScrollAction()).performScrollToNode(hasTestTag(SELF_REPORT_HIDE_TAG))
        val hide = composeRule.onNodeWithTag(SELF_REPORT_HIDE_TAG)
        hide.assertIsDisplayed().assertTextEquals("Hide until next month")
        val bounds = hide.getUnclippedBoundsInRoot()
        assertTrue("Hide must be at least 48dp tall", bounds.bottom - bounds.top >= 48.dp)
        hide.performClick()
        composeRule.runOnIdle {
            assertEquals(1, hidden)
            assertEquals(0, opened)
        }
        composeRule.onNode(hasScrollAction()).performScrollToNode(hasTestTag(SELF_REPORT_OPEN_TAG))
        row.performClick()
        composeRule.runOnIdle {
            assertEquals(1, opened)
            assertEquals(1, hidden)
        }

        // Nothing due (a month still running is never asked for): no row at all.
        composeRule.runOnIdle { prompt.value = null }
        composeRule.onNodeWithTag(SELF_REPORT_OPEN_TAG).assertDoesNotExist()
        composeRule.onNodeWithTag(SELF_REPORT_HIDE_TAG).assertDoesNotExist()
    }

    @Test
    fun overview_assignmentsAndTheNextPublicTalkOpenTheirWeeksSchedule() {
        val opened = mutableListOf<LocalDate>()
        val openedAt = mutableListOf<String?>()
        val assignments = mutableStateOf<OwnAssignments?>(participantAssignments())
        setContentWithFontScale(1f) {
            CongregationAssistantTheme(darkTheme = false) {
                AssignmentsScreen(
                    assignments = assignments.value,
                    loading = false,
                    nextPublicTalk = upcomingTalk(
                        id = "talk-visiting",
                        date = "2030-01-13",
                        speaker = "Vic Visitor",
                        local = false,
                    ),
                    onOpenSchedule = { date, focus ->
                        opened += date
                        openedAt += focus
                    },
                    schedule = null,
                    siteToday = LocalDate.parse("2030-01-09"),
                )
            }
        }

        val student = composeRule.onNode(hasText("Apply Yourself to Reading and Teaching") and hasClickAction())
        assertEquals(
            SHOW_ASSIGNMENT_IN_SCHEDULE_LABEL,
            student.fetchSemanticsNode().config[SemanticsActions.OnClick].label,
        )
        student.performClick()
        composeRule.runOnIdle {
            assertEquals(listOf(LocalDate.parse("2030-01-09")), opened)
            // At the part itself, by the Overview's id for it.
            assertEquals(listOf<String?>("meeting:assignment-1"), openedAt)
        }

        // The congregation's next talk stands among the person's own parts by its date, whoever is assigned.
        val list = composeRule.onNode(hasScrollAction())
        list.performScrollToNode(hasTestTag(NEXT_PUBLIC_TALK_TAG))
        val talk = composeRule.onNodeWithTag(NEXT_PUBLIC_TALK_TAG)
        talk.assertIsDisplayed()
        composeRule.onNode(
            hasTestTag(NEXT_PUBLIC_TALK_TAG) and hasText("Public talk: Vic Visitor") and hasText("Why Pray?"),
        ).assertExists()
        val top = talk.getUnclippedBoundsInRoot().top
        assertTrue(
            "Friday's part comes before Sunday's talk",
            composeRule.onNodeWithText("Weekday group lead").getUnclippedBoundsInRoot().top < top,
        )
        assertTrue(
            "The chairman's part a week later comes after it",
            composeRule.onNodeWithText("Chairman").getUnclippedBoundsInRoot().top > top,
        )
        talk.performClick()
        composeRule.runOnIdle {
            assertEquals(LocalDate.parse("2030-01-13"), opened.last())
            assertEquals("talk:talk-visiting", openedAt.last())
        }

        // A part's own row opens the schedule at that part.
        val chairman = hasText("Chairman") and hasText("Your part, Public talk: A hopeful future")
        list.performScrollToNode(chairman)
        composeRule.onNode(chairman and hasClickAction()).performClick()
        composeRule.runOnIdle {
            assertEquals(LocalDate.parse("2030-01-20"), opened.last())
            assertEquals("talk:talk-1:chairman", openedAt.last())
        }

        // It shows even when nothing is assigned.
        assignments.value = participantAssignments().copy(
            assignments = emptyList(),
            supportAssignments = emptyList(),
            serviceAssignments = emptyList(),
            publicTalkAssignments = emptyList(),
        )
        list.performScrollToNode(hasText("Nothing coming up"))
        composeRule.onNodeWithText("Nothing coming up").assertIsDisplayed()
        list.performScrollToNode(hasTestTag(NEXT_PUBLIC_TALK_TAG))
        composeRule.onNodeWithTag(NEXT_PUBLIC_TALK_TAG).assertIsDisplayed()
    }

    @Test
    fun overview_largeTextOffersHospitalityWhereTheTalkStands() {
        val answers = mutableListOf<Boolean>()
        val opened = mutableListOf<String?>()
        setContentWithFontScale(2f) {
            CongregationAssistantTheme(darkTheme = false) {
                AssignmentsScreen(
                    assignments = participantAssignments(),
                    loading = false,
                    nextPublicTalk = upcomingTalk(
                        id = "talk-visiting",
                        date = "2030-01-13",
                        speaker = "Vic Visitor",
                        local = false,
                        hospitality = PublicTalkHospitality(canOffer = true, arranged = false, mine = false),
                    ),
                    onOpenSchedule = { _, focus -> opened += focus },
                    onPublicTalkHospitality = { _, offer -> answers += offer },
                    schedule = null,
                    siteToday = LocalDate.parse("2030-01-09"),
                )
            }
        }

        val list = composeRule.onNode(hasScrollAction())
        list.performScrollToNode(hasTestTag(NEXT_PUBLIC_TALK_TAG))
        val talk = composeRule.onNodeWithTag(NEXT_PUBLIC_TALK_TAG)
        composeRule.onNode(hasTestTag(NEXT_PUBLIC_TALK_TAG) and hasText("Offer hospitality")).assertExists()
        // Pressing the row opens it where it is, and doesn't offer anything by itself.
        talk.performClick()
        talk.assert(hasStateDescription("Open"))
        composeRule.runOnIdle {
            assertEquals(emptyList<Boolean>(), answers)
            assertEquals(emptyList<String?>(), opened)
        }
        composeRule.onNode(hasText("Provide hospitality") and hasClickAction())
            .performScrollTo()
            .assertHeightIsAtLeast(Dimens.minTouchTarget)
            .performClick()
        // It is asked once more before WordPress hears of it.
        composeRule.runOnIdle { assertEquals(emptyList<Boolean>(), answers) }
        composeRule.onNode(hasText("Offer") and hasClickAction() and hasAnyAncestor(isDialog())).performClick()
        composeRule.runOnIdle { assertEquals(listOf(true), answers) }
        composeRule.onNode(hasText(SEE_SCHEDULE_LABEL) and hasClickAction() and !hasText(NEXT_PART_HEADING))
            .performScrollTo()
            .performClick()
        composeRule.runOnIdle { assertEquals(listOf<String?>("talk:talk-visiting"), opened) }
    }

    @Test
    fun administratorOverview_aNoticeIsAboveWhatWaits() {
        val openedIds = mutableStateOf(setOf("read"))
        setContentWithFontScale(1f) {
            CongregationAssistantTheme(darkTheme = false) {
                AssignmentsScreen(
                    assignments = null,
                    loading = false,
                    messages = listOf(
                        testMessage().copy(id = "read", title = "Convention badges", isPinned = true),
                        testMessage().copy(id = "new", title = "Memorial cleaning", body = "Meet at the hall at 08:30."),
                        testMessage().copy(id = "own", title = "My own words", mine = true),
                    ),
                    openedNoticeIds = openedIds.value,
                    onOpenNotice = { openedIds.value += it },
                    schedule = null,
                    siteToday = LocalDate.parse("2030-01-08"),
                    administrator = administratorOverview(
                        needs = AdminNeeds(listOf(AdminNeed(AdminNeedKind.REQUESTS, 2)), AdminNeedsKnown.ALL),
                        actions = AdministratorOverviewActions(),
                    ),
                )
            }
        }

        val new = composeRule.onNodeWithTag(overviewNoticeTag("new")).assertIsDisplayed()
        val read = composeRule.onNodeWithTag(overviewNoticeTag("read")).assertIsDisplayed()
        fun assertInOrder() {
            val header = composeRule.onNodeWithText("Needs you").getUnclippedBoundsInRoot().bottom
            val tops = listOf(new, read, composeRule.onNodeWithTag(adminNeedTag(AdminNeedKind.REQUESTS)))
                .map { it.getUnclippedBoundsInRoot().top }
            assertTrue("The header, the new notice, the pinned one, then what waits: $header, $tops.", listOf(header) + tops == (listOf(header) + tops).sorted())
        }
        assertInOrder()
        composeRule.onNodeWithTag(overviewNoticeTag("own")).assertDoesNotExist()

        // The pinned one stands open already; closed, both keep their places.
        read.assert(hasStateDescription("Open"))
        read.performClick()
        read.assert(hasStateDescription("Closed"))
        assertInOrder()
        new.performClick()
        composeRule.onNodeWithText("Meet at the hall at 08:30.").assertIsDisplayed()
        composeRule.runOnIdle { assertEquals(setOf("read", "new"), openedIds.value) }
    }

    @Test
    fun administratorOverview_largeTextSaysWhatWaitsAndOpensIt() {
        val opened = mutableListOf<String>()
        val needs = mutableStateOf(
            AdminNeeds(
                listOf(
                    AdminNeed(AdminNeedKind.REQUESTS, 2),
                    AdminNeed(AdminNeedKind.NOTICES_TO_APPROVE, 3),
                    AdminNeed(AdminNeedKind.REPORTS_MISSING, 18),
                    AdminNeed(AdminNeedKind.ATTENDANCE_TO_ENTER, 1),
                ),
                AdminNeedsKnown.ALL,
            ),
        )
        setContentWithFontScale(2f) {
            CongregationAssistantTheme(darkTheme = false) {
                AssignmentsScreen(
                    assignments = null,
                    loading = false,
                    schedule = null,
                    siteToday = LocalDate.parse("2030-01-08"),
                    administrator = administratorOverview(
                        needs = needs.value,
                        actions = AdministratorOverviewActions(
                            onOpenRequests = { opened += "requests" },
                            onOpenNotices = { opened += "notices" },
                            // This account may not open the reports, but it can put them away.
                            onOpenReports = null,
                            onHideReports = { opened += "hide" },
                            onOpenAttendance = { week -> opened += "attendance $week" },
                        ),
                    ),
                )
            }
        }

        composeRule.onNode(
            hasText("Needs you") and hasText("4 things to sort out") and hasText("Wednesday’s meeting is tomorrow"),
        ).assertIsDisplayed()
        val list = composeRule.onNode(hasScrollAction())
        fun row(kind: AdminNeedKind) = composeRule.onNodeWithTag(adminNeedTag(kind)).also {
            list.performScrollToNode(hasTestTag(adminNeedTag(kind)))
        }
        // The number is in the tile, and in what a screen reader says.
        row(AdminNeedKind.REQUESTS).assertIsDisplayed()
            .assertContentDescriptionEquals("Requests, 2, From publishers")
            .performClick()
        // Its words have the number, so a screen reader says it once.
        row(AdminNeedKind.NOTICES_TO_APPROVE).assertIsDisplayed()
            .assertContentDescriptionEquals("Notices to approve, 3 waiting")
            .performClick()
        row(AdminNeedKind.REPORTS_MISSING).assertIsDisplayed()
            .assertContentDescriptionEquals("Reports missing, 18, December: 61 of 79 are in")
            .assertHasNoClickAction()
        // Under that row and no other, and it does only that.
        list.performScrollToNode(hasText(HIDE_UNTIL_NEXT_MONTH))
        composeRule.onNodeWithText(HIDE_UNTIL_NEXT_MONTH).assertIsDisplayed()
            .assertContentDescriptionEquals("Hide until next month, Reports missing")
            .assertHeightIsAtLeast(48.dp)
            .performClick()
        row(AdminNeedKind.ATTENDANCE_TO_ENTER).performClick()
        composeRule.runOnIdle { assertEquals(listOf("requests", "notices", "hide", "attendance 2029-12-31"), opened) }

        // Nothing is said of an account that isn't linked to a publisher.
        composeRule.onNodeWithText(NEXT_PART_HEADING).assertDoesNotExist()
        composeRule.onNodeWithText(OWN_WEEK_HEADING).assertDoesNotExist()
        composeRule.onNodeWithText(assignmentsLoadMessage(loading = false)).assertDoesNotExist()

        // A number still on its way is not "nothing".
        needs.value = AdminNeeds(emptyList(), AdminNeedsKnown.CHECKING)
        list.performScrollToNode(hasText("Needs you"))
        composeRule.onNodeWithText("Checking what needs you…").assertIsDisplayed()
        composeRule.onNodeWithText("Nothing waiting").assertDoesNotExist()
        needs.value = AdminNeeds(emptyList(), AdminNeedsKnown.ALL)
        composeRule.onNodeWithText("Nothing waiting").assertIsDisplayed()
    }

    @Test
    fun administratorOverview_largeTextOpenPartsHaveAButtonOnlyWhereSomeoneCanBeChosen() {
        val chosen = mutableListOf<OpenPartTarget>()
        val alsoChanges = mutableListOf<String?>()
        val opened = mutableListOf<Pair<LocalDate, String?>>()
        // What the phone holds, as the view model keeps it: it decides who has a button and when it waits.
        val settled = AppUiState(
            session = AppSession("device-1", DeviceMode.ADMIN, listOf("schedule:swap", "support-roster:swap", PUBLIC_TALKS_SWAP_SCOPE)),
            schedule = participantSchedule(),
            adminDataFresh = true,
        ).withScheduleStanding()
        val phone = mutableStateOf(settled)
        val fontScale = mutableFloatStateOf(1f)
        composeRule.setContent {
            val density = LocalDensity.current
            CompositionLocalProvider(LocalDensity provides Density(density.density, fontScale.floatValue)) {
                CongregationAssistantTheme(darkTheme = false) {
                    AssignmentsScreen(
                        assignments = participantAssignments(),
                        loading = phone.value.loading,
                        onOpenSchedule = { date, focus -> opened += date to focus },
                        schedule = participantSchedule(),
                        siteToday = LocalDate.parse("2030-01-08"),
                        administrator = administratorOverview(
                            canChoose = phone.value::canChooseFor,
                            linked = true,
                            actions = AdministratorOverviewActions(
                                onReplaceSlot = { part, slot -> chosen += OpenPartTarget.Part(part, slot) },
                                onChooseSupport = { week, duty, also ->
                                    chosen += OpenPartTarget.Support(week, duty)
                                    alsoChanges += also
                                },
                                onChooseTalkRole = { talk, role -> chosen += OpenPartTarget.Talk(talk, role) },
                            ),
                        ),
                    )
                }
            }
        }

        val list = composeRule.onNode(hasScrollAction())
        val replace = chooseOpenPartTag(MIDWEEK_MEETING, "part:part-1:student:main")
        val platform = chooseOpenPartTag(MIDWEEK_MEETING, "support:platform")
        val choose = chooseOpenPartTag(WEEKEND_MEETING, "talk:talk-sunday:watchtower_reader")
        for (scale in listOf(1f, 2f)) {
            composeRule.runOnIdle { fontScale.floatValue = scale }
            chosen.clear()
            alsoChanges.clear()
            list.performScrollToNode(hasText("Wednesday meeting"))
            composeRule.onNodeWithText("9 January, tomorrow").assertIsDisplayed()
            // The card does not say how full the meeting is: only what is open.
            composeRule.onAllNodes(hasText("filled", substring = true)).assertCountEquals(0)
            list.performScrollToNode(hasTestTag(replace))
            composeRule.onNodeWithTag(replace).assertIsDisplayed()
                .assertTextEquals("Replace")
                .assertContentDescriptionEquals("Replace Leo Fischer, Bible Reading, Wednesday meeting")
                .assertHeightIsAtLeast(Dimens.minTouchTarget)
                .performClick()
            if (scale == 1f) {
                assertEquals(
                    "The button ends as far from the card's edge as the row's words start",
                    (composeRule.onRoot().getUnclippedBoundsInRoot().right - Dimens.screenPadding - Dimens.cardPadding).value,
                    composeRule.onNodeWithTag(replace).getUnclippedBoundsInRoot().right.value,
                    1f,
                )
            }
            composeRule.onNodeWithText("Leo Fischer can’t do it").assertExists()
            // Open at this meeting only, but one choice is for both: the row says so, and the button too.
            list.performScrollToNode(hasTestTag(platform))
            composeRule.onNodeWithText("Also changes the Sunday meeting").assertIsDisplayed()
            composeRule.onNodeWithTag(platform).assertIsDisplayed()
                .assertTextEquals("Choose")
                .assertContentDescriptionEquals("Choose Platform, Wednesday meeting, Also changes the Sunday meeting")
                .performClick()
            list.performScrollToNode(hasTestTag(choose))
            composeRule.onNodeWithTag(choose).assertTextEquals("Choose").performClick()
            composeRule.runOnIdle {
                assertEquals(listOf("student", "platform", "watchtower_reader"), chosen.map(::roleOf))
                assertEquals("The chooser is told what else it changes", listOf<String?>("Also changes the Sunday meeting"), alsoChanges)
            }
        }

        // The words open the schedule at the part, the day it is held.
        val bibleReading = openPartTag(MIDWEEK_MEETING, "part:part-1:student:main")
        list.performScrollToNode(hasTestTag(bibleReading))
        composeRule.onNodeWithTag(bibleReading).performClick()
        composeRule.runOnIdle { assertEquals(LocalDate.parse("2030-01-09") to "meeting:assignment-1", opened.last()) }

        // Their own part, below the meetings.
        list.performScrollToNode(hasText(OWN_WEEK_HEADING))
        composeRule.onNodeWithText(OWN_WEEK_HEADING).assertIsDisplayed()
        list.performScrollToNode(hasText("Apply Yourself to Reading and Teaching"))
        composeRule.onNodeWithText("Apply Yourself to Reading and Teaching").assertIsDisplayed()

        // While the schedule reloads the button waits where it is, so no row moves.
        list.performScrollToNode(hasTestTag(replace))
        val reloading = settled.copy(loading = true, adminDataFresh = false).withScheduleStanding()
        val before = composeRule.onNodeWithTag(replace).assertIsEnabled().getUnclippedBoundsInRoot()
        composeRule.runOnIdle { phone.value = reloading }
        composeRule.onNodeWithTag(replace).assertIsNotEnabled()
        assertEquals(before, composeRule.onNodeWithTag(replace).getUnclippedBoundsInRoot())
        composeRule.runOnIdle { phone.value = settled }
        composeRule.onNodeWithTag(replace).assertIsEnabled()

        // The load failed, so the schedule may be old: no button, and nothing said of what one would do.
        composeRule.runOnIdle { phone.value = reloading.copy(loading = false).withScheduleStanding() }
        list.performScrollToNode(hasTestTag(bibleReading))
        composeRule.onNodeWithTag(bibleReading).assertIsDisplayed()
        composeRule.onNodeWithTag(replace).assertDoesNotExist()
        list.performScrollToNode(hasTestTag(openPartTag(MIDWEEK_MEETING, "support:platform")))
        composeRule.onNodeWithTag(platform).assertDoesNotExist()
        composeRule.onNodeWithText("Also changes the Sunday meeting").assertDoesNotExist()
    }

    private fun roleOf(target: OpenPartTarget): String = when (target) {
        is OpenPartTarget.Part -> target.slot.role
        is OpenPartTarget.Support -> target.assignment.role
        is OpenPartTarget.Talk -> target.role
        is OpenPartTarget.Conductor -> WATCHTOWER_CONDUCTOR_ROLE
        is OpenPartTarget.VisitTalk -> "chairman"
    }

    /** An administrator's Overview for Tuesday 8 January 2030: a part someone can't do, and one nobody has. */
    private fun administratorOverview(
        needs: AdminNeeds = AdminNeeds(listOf(AdminNeed(AdminNeedKind.OPEN_PARTS, 2)), AdminNeedsKnown.ALL),
        canChoose: (OpenPart) -> Boolean = { true },
        linked: Boolean = false,
        actions: AdministratorOverviewActions,
    ): AdministratorOverview {
        val week = administratorSchedule().weeks.single()
        val part = week.parts.single()
        val cards = listOf(
            MeetingCard(
                meeting = MIDWEEK_MEETING,
                date = LocalDate.parse("2030-01-09"),
                note = null,
                visitingSpeaker = null,
                openParts = listOf(
                    OpenPart(
                        id = "part:part-1:student:main",
                        label = "Bible Reading",
                        state = OpenPartState.CANT_DO,
                        person = "Leo Fischer",
                        canChange = true,
                        bothMeetings = false,
                        target = OpenPartTarget.Part(part, part.assignmentSlots.single()),
                    ),
                    OpenPart(
                        id = "support:platform",
                        label = "Platform",
                        state = OpenPartState.EMPTY,
                        person = null,
                        canChange = true,
                        bothMeetings = false,
                        target = OpenPartTarget.Support(week, SupportAssignment("", "platform", "", "", "Platform")),
                        alsoChanges = LocalDate.parse("2030-01-13"),
                    ),
                ),
            ),
            MeetingCard(
                meeting = WEEKEND_MEETING,
                date = LocalDate.parse("2030-01-13"),
                note = null,
                visitingSpeaker = "Vic Visitor",
                openParts = listOf(
                    OpenPart(
                        id = "talk:talk-sunday:watchtower_reader",
                        label = "Watchtower reader",
                        state = OpenPartState.EMPTY,
                        person = null,
                        canChange = true,
                        bothMeetings = false,
                        target = OpenPartTarget.Talk(upcomingTalk(id = "talk-sunday", date = "2030-01-13"), "watchtower_reader"),
                    ),
                ),
            ),
        )
        return AdministratorOverview(
            needs = needs,
            reports = AdminOverviewReports(month = 12, year = 2029, received = 61, expected = 79),
            attendance = AdminOverviewAttendance(1, LocalDate.parse("2030-01-06"), LocalDate.parse("2029-12-31")),
            meetings = MeetingCards(MeetingCardsWeek.THIS, cards, canAddTalk = false),
            scheduleLoaded = true,
            canChoose = canChoose,
            linked = linked,
            actions = actions,
        )
    }

    @Test
    fun overview_largeTextTellsTheSchedulerAPartCantBeDoneOnlyWithEnoughNotice() {
        val sent = mutableListOf<Pair<String, String>>()
        val withdrawn = mutableListOf<String>()
        val sentCount = mutableStateOf(0)
        val selfService = SelfService(
            today = "2030-01-09",
            awayDates = true,
            noticeMinDays = 3,
            reasonMaxLength = 200,
            noticeTargets = mapOf(
                "meeting:assignment-1" to "2030-01-06",
                "service:service-1" to "2030-01-08",
                "talk:talk-1:chairman" to "2030-01-17",
            ),
            notices = emptyList(),
        )
        val assignments = mutableStateOf<OwnAssignments?>(participantAssignments().copy(selfService = selfService))
        val noticeError = mutableStateOf<String?>(null)
        setContentWithFontScale(2f) {
            CongregationAssistantTheme(darkTheme = false) {
                AssignmentsScreen(
                    assignments = assignments.value,
                    loading = false,
                    schedule = null,
                    siteToday = LocalDate.parse("2030-01-09"),
                    onSendNotice = { target, reason -> sent += target to reason },
                    onWithdrawNotice = { withdrawn += it },
                    noticeError = noticeError.value,
                    noticeSentCount = sentCount.value,
                )
            }
        }

        // Today's part is too soon to tell them in the app: it says to contact them.
        composeRule.onNode(hasScrollAction()).performScrollToNode(hasTestTag(cantDoPartTag("meeting:assignment-1")))
        val tooSoon = composeRule.onNodeWithTag(cantDoPartTag("meeting:assignment-1"))
        tooSoon.assertHeightIsAtLeast(48.dp)
        tooSoon.performClick()
        composeRule.onNodeWithText("Please contact them directly").assertIsDisplayed()
        composeRule.onNodeWithText(
            "Please contact whoever schedules it (usually the coordinator and the secretary) directly.",
            substring = true,
        ).assertIsDisplayed()
        composeRule.onNode(hasText("OK") and hasClickAction()).performClick()
        composeRule.onNodeWithText("Please contact them directly").assertDoesNotExist()
        composeRule.runOnIdle { assertTrue("A part inside the cutoff must not be sent", sent.isEmpty()) }

        // The talk is 11 days away: send it, with a reason only those who schedule talks see.
        composeRule.onNode(hasScrollAction()).performScrollToNode(hasTestTag(cantDoPartTag("talk:talk-1:chairman")))
        composeRule.onNodeWithTag(cantDoPartTag("talk:talk-1:chairman")).performClick()
        composeRule.onNode(hasText("Can’t do this part?") and hasAnyAncestor(isDialog())).assertIsDisplayed()
        // Everyone who schedules talks reads the reason, not only the talk coordinator.
        composeRule.onNodeWithText("(usually the coordinator and the public talk coordinator)", substring = true)
            .assertExists()
        // It is more than a week away, so it can be taken back in the app until then.
        composeRule.onNodeWithText("You can take it back in the app until ${friendlyDate("2030-01-13")}.", substring = true)
            .assertExists()
        composeRule.onNode(hasScrollAction() and hasAnyAncestor(isDialog())).performScrollToNode(hasTestTag(NOTICE_REASON_TAG))
        composeRule.onNodeWithText("Only those who schedule this part will see it.").assertIsDisplayed()
        composeRule.onNodeWithTag(NOTICE_REASON_TAG).performTextInput("Visiting family")
        composeRule.onNodeWithTag(NOTICE_SEND_TAG).performClick()
        composeRule.runOnIdle { assertEquals(listOf("talk:talk-1:chairman" to "Visiting family"), sent) }

        // A refusal shows above the fields at large text, in view however far the form scrolled.
        noticeError.value = "You’ve already said you can’t do this part."
        composeRule.onNodeWithTag(DIALOG_PROBLEM_TAG).assertIsDisplayed()
        composeRule.onNodeWithText("You’ve already said you can’t do this part.", substring = true).assertIsDisplayed()
        noticeError.value = null

        // Sent: the dialog closes and the part says so, with a way to take it back until a week before.
        sentCount.value = 1
        assignments.value = participantAssignments().copy(
            selfService = selfService.copy(notices = listOf(OwnNotice("n-1", "talk:talk-1:chairman", "2030-01-20", seen = false))),
        )
        composeRule.onNodeWithTag(NOTICE_REASON_TAG).assertDoesNotExist()
        composeRule.onNode(hasScrollAction()).performScrollToNode(hasTestTag(withdrawNoticeTag("talk:talk-1:chairman")))
        composeRule.onNodeWithText("You said you can’t do this part.", substring = true).assertIsDisplayed()
        composeRule.onNodeWithText("You can take it back here until ${friendlyDate("2030-01-13")}.", substring = true)
            .assertIsDisplayed()
        composeRule.onNodeWithTag(cantDoPartTag("talk:talk-1:chairman")).assertDoesNotExist()
        val takeBack = composeRule.onNode(hasTestTag(withdrawNoticeTag("talk:talk-1:chairman")) and hasText(TAKE_BACK_NOTICE_LABEL))
        takeBack.assertHeightIsAtLeast(48.dp)
        composeRule.onAllNodesWithText("Withdraw").assertCountEquals(0)
        takeBack.performClick()
        composeRule.runOnIdle { assertTrue("Withdrawal must wait for confirmation", withdrawn.isEmpty()) }
        composeRule.onNodeWithTag(WITHDRAW_NOTICE_DIALOG_TAG).assertIsDisplayed()
        composeRule.onNodeWithText(WITHDRAW_NOTICE_DIALOG_TITLE).assertIsDisplayed()
        composeRule.onNodeWithTag(WITHDRAW_NOTICE_CONFIRM_TAG).performClick()
        composeRule.onNodeWithTag(WITHDRAW_NOTICE_DIALOG_TAG).assertDoesNotExist()
        composeRule.runOnIdle { assertEquals(listOf("n-1"), withdrawn) }

        // Less than a week before the part it can't be taken back here: the row says whom to tell instead.
        assignments.value = participantAssignments().copy(
            selfService = selfService.copy(notices = listOf(OwnNotice("n-2", "service:service-1", "2030-01-11", seen = false))),
        )
        composeRule.onNode(hasScrollAction())
            .performScrollToNode(hasText("It’s less than a week away now.", substring = true))
        composeRule.onNodeWithText(
            "please tell whoever schedules it (usually the coordinator, the secretary and the service overseer) directly.",
            substring = true,
        ).assertIsDisplayed()
        composeRule.onNodeWithTag(withdrawNoticeTag("service:service-1")).assertDoesNotExist()
        composeRule.onAllNodesWithText(TAKE_BACK_NOTICE_LABEL).assertCountEquals(0)

        // Once the scheduler has seen it, it stays and can't be taken back here.
        assignments.value = participantAssignments().copy(
            selfService = selfService.copy(notices = listOf(OwnNotice("n-1", "talk:talk-1:chairman", "2030-01-20", seen = true))),
        )
        composeRule.onNodeWithText("You said you can’t do this part, and it was seen.").assertExists()
        composeRule.onNodeWithTag(withdrawNoticeTag("talk:talk-1:chairman")).assertDoesNotExist()

        // An older plugin sends no selfService: no notices are offered.
        assignments.value = participantAssignments()
        composeRule.onAllNodesWithText("Can’t do this part?").assertCountEquals(0)
    }

    @Test
    fun overview_aNoticeDialogWaitsForTheAssignmentsAfterARestoreButGoesWithAWipe() {
        val selfService = SelfService(
            today = "2030-01-09",
            awayDates = true,
            noticeMinDays = 3,
            reasonMaxLength = 200,
            noticeTargets = mapOf("talk:talk-1:chairman" to "2030-01-17"),
            notices = emptyList(),
        )
        val loaded = participantAssignments().copy(selfService = selfService)
        // Each composition after a restore stands for a new app process: it has nothing loaded
        // until the saved copy or the first load brings the assignments back.
        var processes = 0
        val dataBack = mutableStateOf(false)
        // What the app holds once loaded: an administrator phone's security wipe takes it away.
        val held = mutableStateOf<OwnAssignments?>(loaded)
        val wiped = mutableStateOf(false)
        val restoration = StateRestorationTester(composeRule)
        restoration.setContent {
            val process = remember { processes++ }
            CongregationAssistantTheme(darkTheme = false) {
                AssignmentsScreen(
                    assignments = held.value.takeIf { process == 0 || dataBack.value },
                    loading = false,
                    schedule = null,
                    siteToday = LocalDate.parse("2030-01-09"),
                    onSendNotice = { _, _ -> },
                    // Two notices went earlier in the first process; a new one counts from 0.
                    noticeSentCount = if (process == 0) 2 else 0,
                    connectedDataWiped = wiped.value,
                )
            }
        }

        // The publisher starts telling them they can't give the talk's chairman part.
        composeRule.onNode(hasScrollAction()).performScrollToNode(hasTestTag(cantDoPartTag("talk:talk-1:chairman")))
        composeRule.onNodeWithTag(cantDoPartTag("talk:talk-1:chairman")).performClick()
        composeRule.onNode(hasScrollAction() and hasAnyAncestor(isDialog())).performScrollToNode(hasTestTag(NOTICE_REASON_TAG))
        composeRule.onNodeWithTag(NOTICE_REASON_TAG).performTextInput("Visiting family")

        // Android ends the app in the background; it comes back with nothing loaded yet.
        restoration.emulateSavedInstanceStateRestore()
        composeRule.onNode(isDialog()).assertDoesNotExist()

        // Once the assignments are back, so is the dialog, with what they typed.
        dataBack.value = true
        composeRule.onNode(hasText("Can’t do this part?") and hasAnyAncestor(isDialog())).assertIsDisplayed()
        composeRule.onNodeWithTag(NOTICE_REASON_TAG).assertTextContains("Visiting family")

        // An administrator phone loses its screen lock while the dialog is open: the app wipes what
        // it loaded, and the dialog goes with it.
        held.value = null
        wiped.value = true
        composeRule.onNode(isDialog()).assertDoesNotExist()
        // A lock is set again and the assignments reload: the dialog doesn't come back by itself.
        held.value = loaded
        composeRule.onNode(isDialog()).assertDoesNotExist()
        // The part is back in the list, which starts at the top again: with large text on a small
        // phone the part is further down.
        composeRule.onNode(hasScrollAction()).performScrollToNode(hasTestTag(cantDoPartTag("talk:talk-1:chairman")))
        composeRule.onNodeWithTag(cantDoPartTag("talk:talk-1:chairman")).assertIsDisplayed()
        composeRule.onNode(isDialog()).assertDoesNotExist()
    }

    @Test
    fun awayDates_largeTextAddsOwnDatesAndRemovesOnlyThoseAfterConfirming() {
        val added = mutableListOf<AwayPeriodRequest>()
        val removed = mutableListOf<String>()
        val form = AwayDateFormState()
        val secretaryPeriod = AwayPeriod(null, "2030-02-01", "2030-02-03", "weekend", "", addedInApp = false)
        val ownKey = "0f1e2d3c4b5a69788796a5b4c3d2e1f00f1e2d3c4b5a69788796a5b4c3d2e1f0"
        val ownPeriod = AwayPeriod(ownKey, "2030-03-01", "2030-03-02", "midweek", "Wedding", addedInApp = true)
        val state = mutableStateOf(
            AwayDatesUiState(
                dates = AwayDates(
                    today = "2030-01-07",
                    // The secretary entered the same days twice: both show, neither can be removed here.
                    periods = listOf(secretaryPeriod, secretaryPeriod, ownPeriod),
                    canAdd = true,
                    maxLengthDays = 366,
                    latestStart = "2032-01-07",
                    noteMaxLength = 200,
                ),
            ),
        )
        setContentWithFontScale(2f) {
            CongregationAssistantTheme(darkTheme = false) {
                AwayDatesDialog(
                    state = state.value,
                    terminology = ScheduleTerminology(midweekMeetingLabel = "Thursday meeting", weekendMeetingLabel = "Sunday meeting"),
                    onAdd = { added += it },
                    onRemove = { removed += it },
                    onRetry = {},
                    onDismiss = {},
                    form = form,
                )
            }
        }

        // The secretary's dates show without their note and without Remove.
        val scroll = composeRule.onNode(hasScrollAction() and hasAnyAncestor(hasTestTag(AWAY_DATES_DIALOG_TAG)))
        // Listing the same days twice must not crash the list (it is keyed by position).
        scroll.performScrollToNode(hasTestTag(awayPeriodTag(secretaryPeriod)))
        composeRule.onAllNodes(
            hasText("Added by the congregation. Ask the secretary to change it.") and
                hasAnyAncestor(hasTestTag(awayPeriodTag(secretaryPeriod))),
        ).onFirst().assertIsDisplayed()
        composeRule.onNode(hasText("Remove") and hasAnyAncestor(hasTestTag(awayPeriodTag(secretaryPeriod))))
            .assertDoesNotExist()

        // Removing the publisher's own dates asks first.
        scroll.performScrollToNode(hasTestTag(awayPeriodTag(ownPeriod)))
        composeRule.onNodeWithText("Wedding").assertIsDisplayed()
        val remove = composeRule.onNode(hasText("Remove") and hasClickAction() and hasAnyAncestor(hasTestTag(awayPeriodTag(ownPeriod))))
        remove.assertHeightIsAtLeast(48.dp)
        remove.performClick()
        composeRule.onNodeWithText("Remove these away dates?").assertIsDisplayed()
        composeRule.onNode(hasText("Cancel") and hasClickAction()).performClick()
        composeRule.runOnIdle { assertTrue("Cancel must not remove", removed.isEmpty()) }
        remove.performClick()
        composeRule.onNodeWithTag(AWAY_REMOVE_CONFIRM_TAG).performClick()
        composeRule.runOnIdle { assertEquals(listOf(ownKey), removed) }

        // Saving without days says what is missing.
        scroll.performScrollToNode(hasTestTag(AWAY_SAVE_TAG))
        composeRule.onNodeWithTag(AWAY_SAVE_TAG).performClick()
        composeRule.onNodeWithTag(AWAY_FORM_PROBLEM_TAG).assertTextEquals("Choose the first day you’ll be away.")

        // The calendar opens from the day field, inside the secure dialog, and closes again.
        scroll.performScrollToNode(hasTestTag(AWAY_FIRST_DAY_TAG))
        composeRule.onNodeWithTag(AWAY_FIRST_DAY_TAG).performClick()
        composeRule.onNode(hasText("Cancel") and hasClickAction()).performClick()
        composeRule.runOnIdle { assertNull(form.start) }

        // Days chosen, Sunday only, with a note.
        composeRule.runOnIdle {
            form.start = LocalDate.parse("2030-01-20")
            form.end = LocalDate.parse("2030-01-27")
        }
        scroll.performScrollToNode(hasText("Sunday meeting only"))
        composeRule.onNode(hasText("Sunday meeting only") and hasClickAction()).performClick()
        scroll.performScrollToNode(hasTestTag(AWAY_NOTE_TAG))
        composeRule.onNodeWithTag(AWAY_NOTE_TAG).performTextInput("Assembly")
        // Pressed the way a screen reader does: the list still follows the keyboard (see pressUseThisLink).
        scroll.performScrollToNode(hasTestTag(AWAY_SAVE_TAG))
        composeRule.onNodeWithTag(AWAY_SAVE_TAG)
            .assertIsEnabled()
            .performSemanticsAction(SemanticsActions.OnClick)
        composeRule.runOnIdle {
            assertEquals(listOf(AwayPeriodRequest("2030-01-20", "2030-01-27", "weekend", "Assembly")), added)
        }

        // Refused: the reason shows below the list, in view wherever the list is scrolled, and the
        // typed form stays.
        state.value = state.value.copy(saveError = "You already have parts on these dates: Sun 20 Jan (Chairman).")
        composeRule.onNodeWithTag(AWAY_SAVE_RESULT_TAG).assertIsDisplayed()
        composeRule.onNodeWithText("You already have parts on these dates", substring = true).assertIsDisplayed()
        composeRule.runOnIdle { assertEquals(LocalDate.parse("2030-01-20"), form.start) }

        // Saved: it says so inside the screen, and the form clears for the next dates.
        state.value = state.value.copy(saveError = null, saved = "Your away dates were saved.", addedCount = 1)
        composeRule.onNodeWithText("Your away dates were saved.").assertIsDisplayed()
        composeRule.runOnIdle {
            assertNull(form.start)
            assertNull(form.end)
            assertEquals("both", form.days)
            assertEquals("", form.note)
        }
    }

    @Test
    fun administratorSchedule_publisherNoticesSitOnTopAndMarkTheirParts() {
        val handled = mutableListOf<String>()
        val selectedWeek = mutableStateOf(LocalDate.parse("2030-01-07"))
        val schedule = administratorSchedule().copy(
            publisherNotices = listOf(
                PublisherNotice(
                    id = "n-1",
                    kind = "midweek",
                    target = "meeting:assignment-1",
                    date = "2030-01-09",
                    participantName = "Alex Example",
                    part = "Apply Yourself to Reading and Teaching",
                    role = "Student",
                    reason = "Night shift",
                ),
            ),
        )
        setContentWithFontScale(2f) {
            CongregationAssistantTheme(darkTheme = false) {
                ScheduleScreen(
                    schedule = schedule,
                    loading = false,
                    scopes = listOf("schedule:swap"),
                    selectedWeekStart = selectedWeek.value,
                    currentWeekStart = LocalDate.parse("2030-01-07"),
                    showAllWeeks = false,
                    onSelectedWeekChange = { selectedWeek.value = it },
                    onRefresh = {},
                    onChangeAssignment = { _, _ -> },
                    onChangeServiceAssignment = {},
                    onChangePublicTalkAssignment = { _, _ -> },
                    onMarkNoticeHandled = { handled += it },
                )
            }
        }

        // The notices come first, above the week filter.
        val notices = composeRule.onNodeWithTag(PUBLISHER_NOTICES_TAG)
        notices.assertIsDisplayed()
        composeRule.onNode(hasText("Notices from publishers") and hasAnyAncestor(hasTestTag(PUBLISHER_NOTICES_TAG))).assertIsDisplayed()
        composeRule.onNode(hasScrollAction()).performScrollToNode(hasTestTag(markNoticeHandledTag("n-1")))
        composeRule.onNodeWithText("“Night shift”").assertIsDisplayed()
        val handledButton = composeRule.onNodeWithTag(markNoticeHandledTag("n-1"))
        handledButton.assertHeightIsAtLeast(48.dp)
        handledButton.performClick()
        composeRule.runOnIdle { assertEquals(listOf("n-1"), handled) }

        // The part itself is marked in its week.
        composeRule.onNode(hasScrollAction()).performScrollToNode(hasText(NOTICED_PART_LABEL))
        composeRule.onNodeWithText(NOTICED_PART_LABEL).assertIsDisplayed()

        // A week change opens on the week controls, not on the notices card above them. (The
        // next week is empty, too short to scroll; coming back to this one shows it.)
        composeRule.runOnIdle { selectedWeek.value = LocalDate.parse("2030-01-14") }
        composeRule.waitForIdle()
        composeRule.runOnIdle { selectedWeek.value = LocalDate.parse("2030-01-07") }
        val listTop = composeRule.onNode(hasScrollAction()).getUnclippedBoundsInRoot().top
        val weekLabel = composeRule.onNode(
            hasText("7–13 January 2030") and
                SemanticsMatcher.expectValue(SemanticsProperties.LiveRegion, LiveRegionMode.Polite),
        )
        weekLabel.assertIsDisplayed()
        assertTrue(
            "A week change must scroll to the week controls",
            weekLabel.getUnclippedBoundsInRoot().top - listTop < 120.dp,
        )
    }

    @Test
    fun overview_showsWhenThePublishersGroupCleansTheHall() {
        val plan = mutableStateOf(hallPlan(ownGroupId = 1))
        setContentWithFontScale(1f) {
            CongregationAssistantTheme(darkTheme = false) {
                AssignmentsScreen(
                    assignments = participantAssignments(),
                    loading = false,
                    hallDuties = plan.value,
                    schedule = null,
                    siteToday = LocalDate.parse("2030-01-09"),
                )
            }
        }

        val list = composeRule.onNode(hasScrollAction())
        val thisWeek = hasTestTag(OWN_HALL_DUTY_TAG) and hasText("Hall cleaning") and hasText("Your group, this week")
        val nextWeek = hasTestTag(OWN_HALL_DUTY_TAG) and hasText("Hall cleaning and gardening") and
            hasText("Your group, next week")
        list.performScrollToNode(thisWeek)
        composeRule.onNode(thisWeek).assertIsDisplayed()
        // A week that has begun counts as today, so it leads: before Friday's part.
        assertTrue(
            "This week's duty comes before Friday's part",
            composeRule.onNode(thisWeek).getUnclippedBoundsInRoot().bottom <=
                composeRule.onNodeWithText("Weekday group lead").getUnclippedBoundsInRoot().top,
        )
        // Opened, it says what the row doesn't, the days of that week, and not the rest once more.
        composeRule.onNodeWithText(hallWeekRange("2030-01-07")).assertDoesNotExist()
        composeRule.onNode(thisWeek).performClick()
        composeRule.onNodeWithText(hallWeekRange("2030-01-07")).performScrollTo().assertIsDisplayed()
        composeRule.onNode(hasText("Your group cleans", substring = true)).assertDoesNotExist()

        // Another group's week, or the shared congregation's, shows nothing.
        plan.value = hallPlan(ownGroupId = 2)
        composeRule.onNodeWithTag(OWN_HALL_DUTY_TAG).assertDoesNotExist()

        // Next week's duty is there already, since its reminder comes the day before (or 7 days
        // before): below this week's when the group has both.
        val ownGroup = HallDutyAssignee(groupId = 1, shared = false, label = "Group 1")
        val both = hallPlan(ownGroupId = 1).let { planned ->
            planned.copy(weeks = listOf(planned.weeks[0], planned.weeks[1].copy(cleaning = ownGroup, gardening = ownGroup)))
        }
        plan.value = both
        list.performScrollToNode(nextWeek)
        composeRule.onAllNodesWithTag(OWN_HALL_DUTY_TAG).assertCountEquals(2)
        assertTrue(
            "This week's duty must come before next week's",
            composeRule.onNode(thisWeek).getUnclippedBoundsInRoot().bottom <=
                composeRule.onNode(nextWeek).getUnclippedBoundsInRoot().top,
        )
        // Next week counts from its Monday: after Friday's part, before the talk at that week's end.
        val next = composeRule.onNode(nextWeek).getUnclippedBoundsInRoot()
        assertTrue(
            "Next week's duty comes after Friday's part",
            composeRule.onNodeWithText("Weekday group lead").getUnclippedBoundsInRoot().bottom <= next.top,
        )
        assertTrue(
            "Next week's duty comes before the talk of that week",
            next.bottom <= composeRule.onNodeWithText("Chairman").getUnclippedBoundsInRoot().top,
        )
        composeRule.onNode(nextWeek).performClick()
        composeRule.onNodeWithText(hallWeekRange("2030-01-14")).performScrollTo().assertIsDisplayed()
        plan.value = both.copy(weeks = listOf(both.weeks[0].copy(cleaning = null), both.weeks[1]))
        composeRule.onNode(nextWeek).assertExists()
        composeRule.onNode(thisWeek).assertDoesNotExist()
    }

    @Test
    fun hallDuties_largeTextChoosesAGroupOrTheSharedCongregationForAWeek() {
        val saved = mutableListOf<HallDutyWeekChange>()
        val edited = mutableListOf<String>()
        val plan = hallPlan(ownGroupId = 1)
        val editing = mutableStateOf(false)
        setContentWithFontScale(2f) {
            CongregationAssistantTheme(darkTheme = false) {
                HallDutiesScreen(
                    plan = plan,
                    loading = false,
                    onRefresh = {},
                    onEditWeek = { edited += it },
                )
                if (editing.value) {
                    HallWeekDialog(
                        plan = plan,
                        week = plan.weeks.first(),
                        saving = false,
                        error = null,
                        onDismiss = {},
                        onSave = { saved += it },
                    )
                }
            }
        }

        composeRule.onNodeWithText("Hall cleaning: Group 1").assertIsDisplayed()
        composeRule.onNodeWithText("Gardening: Riverton South").assertIsDisplayed()
        composeRule.onAllNodes(hasText("Change this week") and hasClickAction()).onFirst().performClick()
        composeRule.runOnIdle { assertEquals(listOf("2030-01-07"), edited) }

        editing.value = true
        composeRule.onNodeWithTag(HALL_WEEK_DIALOG_TAG).assertIsDisplayed()
        // Each duty lists both groups, the shared congregation and nobody; cleaning comes first.
        composeRule.onAllNodes(hasText("Group 2") and hasClickAction()).assertCountEquals(2)
        // Only the phone's own group is captioned, once in each duty.
        composeRule.onAllNodes(hasText("Your group") and hasClickAction()).assertCountEquals(2)
        composeRule.onAllNodesWithText("Our group").assertCountEquals(0)
        composeRule.onAllNodes(hasText("Group 2") and hasClickAction()).onFirst().performScrollTo().performClick()
        composeRule.onAllNodes(hasText("Not planned yet") and hasClickAction())[1].performScrollTo().performClick()
        composeRule.onNode(hasText("Save") and hasClickAction()).performClick()
        composeRule.runOnIdle {
            assertEquals(
                listOf(HallDutyWeekChange("2030-01-07", HallDutyChoice.Group(2), HallDutyChoice.NotPlanned)),
                saved,
            )
        }
    }

    @Test
    fun hallDuties_largeTextChoosesAmongTheCongregationsAtTheHall() {
        val saved = mutableListOf<HallDutyWeekChange>()
        val tools = mutableListOf<String>()
        val plan = hallPlanWithCongregations()
        val editing = mutableStateOf(false)
        setContentWithFontScale(2f) {
            CongregationAssistantTheme(darkTheme = false) {
                HallDutiesScreen(
                    plan = plan,
                    loading = false,
                    onRefresh = {},
                    onEditWeek = {},
                    onFillWeeks = { tools += "fill" },
                    onShareRota = { tools += "share" },
                )
                if (editing.value) {
                    HallWeekDialog(
                        plan = plan,
                        week = plan.weeks.first(),
                        saving = false,
                        error = null,
                        onDismiss = {},
                        onSave = { saved += it },
                    )
                }
            }
        }

        composeRule.onNodeWithTag(HALL_FILL_BUTTON_TAG).performScrollTo().assertIsDisplayed().assertHasClickAction()
        assertTrue(composeRule.onNodeWithTag(HALL_FILL_BUTTON_TAG).getUnclippedBoundsInRoot().let { it.bottom - it.top } >= 48.dp)
        composeRule.onNodeWithTag(HALL_FILL_BUTTON_TAG).performClick()
        composeRule.onNodeWithTag(HALL_ROTA_SHARE_BUTTON_TAG).performScrollTo().performClick()
        composeRule.runOnIdle { assertEquals(listOf("fill", "share"), tools) }
        composeRule.onNode(hasScrollAction()).performScrollToNode(hasText("Gardening: Lakeside"))
        composeRule.onNodeWithText("Gardening: Lakeside").assertIsDisplayed()

        editing.value = true
        composeRule.onNodeWithTag(HALL_WEEK_DIALOG_TAG).assertIsDisplayed()
        // Each duty lists both groups, both congregations and nobody; no single "shared" choice.
        composeRule.onAllNodes(hasText("Hillview") and hasClickAction()).assertCountEquals(2)
        composeRule.onAllNodes(hasText("Lakeside") and hasClickAction()).assertCountEquals(2)
        composeRule.onAllNodesWithText("Riverton South").assertCountEquals(0)
        composeRule.onAllNodes(hasText("Hillview") and hasClickAction()).onFirst().performScrollTo().performClick()
        composeRule.onNode(hasText("Save") and hasClickAction()).performClick()
        composeRule.runOnIdle {
            assertEquals(
                listOf(HallDutyWeekChange("2030-01-07", HallDutyChoice.Congregation(2), HallDutyChoice.Congregation(1))),
                saved,
            )
        }
    }

    @Test
    fun hallDuties_largeTextFillsUnplannedWeeksWithAPattern() {
        val filled = mutableListOf<HallDutyFill>()
        val plan = hallPlanWithCongregations()
        setContentWithFontScale(2f) {
            CongregationAssistantTheme(darkTheme = false) {
                HallFillDialog(plan = plan, saving = false, error = null, onDismiss = {}, onFill = { filled += it })
            }
        }

        composeRule.onNodeWithTag(HALL_FILL_DIALOG_TAG).assertIsDisplayed()
        // Nothing to fill until the pattern has an entry.
        composeRule.onNode(hasText("Fill weeks") and hasClickAction()).assertIsNotEnabled()
        composeRule.onNode(hasText("Add Group 2") and hasClickAction()).performScrollTo().performClick()
        composeRule.onNode(hasText("Add Hillview") and hasClickAction()).performScrollTo().performClick()
        composeRule.onNode(hasText("Add Lakeside") and hasClickAction()).performScrollTo().performClick()
        composeRule.onNode(hasText("Remove last") and hasClickAction()).performScrollTo().performClick()
        composeRule.onNodeWithTag(HALL_FILL_PATTERN_TAG).performScrollTo().assertTextEquals("In turn: Group 2, Hillview")
        composeRule.onNode(hasText("Gardening only") and hasClickAction()).performScrollTo().performClick()
        composeRule.onNode(hasText("26 weeks") and hasClickAction()).performScrollTo().performClick()
        composeRule.onNode(hasText("Later week") and hasClickAction()).performScrollTo().performClick()
        composeRule.onNode(hasText("Fill weeks") and hasClickAction()).assertIsEnabled().performClick()
        composeRule.runOnIdle {
            assertEquals(
                listOf(
                    HallDutyFill(
                        from = "2030-01-14",
                        weeks = 26,
                        duties = listOf(HallDuty.GARDENING),
                        pattern = listOf(HallDutyChoice.Group(2), HallDutyChoice.Congregation(2)),
                    ),
                ),
                filled,
            )
        }
    }

    private fun hallPlanWithCongregations(): HallDutyPlan = hallPlan(ownGroupId = 1).let { plan ->
        plan.copy(
            sharedCongregation = "Another congregation (update the app)",
            congregations = listOf(HallCongregation(1, "Lakeside"), HallCongregation(2, "Hillview")),
            weeks = listOf(
                plan.weeks[0].copy(
                    gardening = HallDutyAssignee(groupId = null, shared = true, label = "Lakeside", congregationId = 1),
                ),
                plan.weeks[1],
            ),
        )
    }

    private fun hallPlan(ownGroupId: Int?): HallDutyPlan = HallDutyPlan(
        canEdit = true,
        ownGroupId = ownGroupId,
        thisWeek = "2030-01-07",
        from = "2030-01-07",
        sharedCongregation = "Riverton South",
        groups = listOf(HallDutyGroup(1, "Group 1"), HallDutyGroup(2, "Group 2")),
        weeks = listOf(
            HallDutyWeek(
                weekStart = "2030-01-07",
                cleaning = HallDutyAssignee(groupId = 1, shared = false, label = "Group 1"),
                gardening = HallDutyAssignee(groupId = null, shared = true, label = "Riverton South"),
            ),
            HallDutyWeek(weekStart = "2030-01-14", cleaning = null, gardening = null),
        ),
    )

    @Test
    fun publicTalks_largeTextListsEveryUpcomingTalkWithItsMeetingRoles() {
        val opened = mutableListOf<LocalDate>()
        val openedAt = mutableListOf<String?>()
        setContentWithFontScale(2f) {
            CongregationAssistantTheme(darkTheme = false) {
                PublicTalksScreen(
                    schedule = Schedule(
                        from = "2030-01-01",
                        to = "2030-04-01",
                        weeks = emptyList(),
                        serviceAssignments = emptyList(),
                        publicTalks = listOf(
                            upcomingTalk(id = "past", date = "2030-01-06", title = "A Past Talk"),
                            upcomingTalk(id = "cancelled", date = "2030-01-27", title = "A Cancelled Talk", status = "cancelled"),
                            upcomingTalk(id = "visiting", date = "2030-01-20", speaker = "Vic Visitor", local = false, title = "Hope for the Future"),
                            upcomingTalk(id = "local", date = "2030-01-13", chairman = "Chris Chair"),
                        ),
                    ),
                    loading = false,
                    today = LocalDate.parse("2030-01-09"),
                    onRefresh = {},
                    onOpenSchedule = { date, focus ->
                        opened += date
                        openedAt += focus
                    },
                )
            }
        }

        composeRule.onNodeWithText("No. 7 · Why Pray?").assertIsDisplayed()
        composeRule.onNodeWithText("Chairman: Chris Chair").assertIsDisplayed()
        composeRule.onAllNodesWithText("Watchtower reader: Not assigned")[0].assertIsDisplayed()
        composeRule.onNodeWithText("A Past Talk", substring = true).assertDoesNotExist()
        composeRule.onNodeWithText("A Cancelled Talk", substring = true).assertDoesNotExist()
        composeRule.onNode(hasScrollAction()).performScrollToNode(hasText("Speaker: Vic Visitor (visiting from Hollybank)"))
        composeRule.onNode(hasText("No. 7 · Hope for the Future") and hasClickAction(), useUnmergedTree = false)
            .performClick()
        composeRule.runOnIdle {
            assertEquals(listOf(LocalDate.parse("2030-01-20")), opened)
            assertEquals(listOf<String?>("talk:visiting"), openedAt)
        }
    }

    @Test
    fun publicTalk_largeTextOffersAndWithdrawsHospitalityOnlyAfterConfirming() {
        val choices = mutableListOf<Boolean>()
        val hospitality = mutableStateOf(PublicTalkHospitality(canOffer = true, arranged = false, mine = false))
        val local = mutableStateOf(false)
        setContentWithFontScale(2f) {
            CongregationAssistantTheme(darkTheme = false) {
                PublicTalkCard(
                    talk = upcomingTalk(id = "talk-1", date = "2030-01-13", speaker = "Vic Visitor", local = local.value, hospitality = hospitality.value),
                    onOpen = null,
                    onHospitality = { choices += it },
                )
            }
        }

        composeRule.onNodeWithText("Would you like to take the speaker for coffee or a meal?").assertIsDisplayed()
        val offer = composeRule.onNode(hasText("Provide hospitality") and hasClickAction())
        assertTrue("Provide hospitality must be at least 48dp tall", offer.getUnclippedBoundsInRoot().let { it.bottom - it.top } >= 48.dp)
        offer.performClick()
        composeRule.onNodeWithText("Provide hospitality?").assertIsDisplayed()
        composeRule.onNode(hasText("Cancel") and hasClickAction()).performClick()
        composeRule.runOnIdle { assertTrue("Cancel must not offer", choices.isEmpty()) }
        offer.performClick()
        composeRule.onNode(hasText("Offer") and hasClickAction()).performClick()
        composeRule.runOnIdle { assertEquals(listOf(true), choices) }

        hospitality.value = PublicTalkHospitality(canOffer = true, arranged = true, mine = true)
        composeRule.onNodeWithText("You are providing hospitality. Thank you!").assertIsDisplayed()
        composeRule.onNode(hasText("Withdraw hospitality") and hasClickAction()).performClick()
        composeRule.onNode(hasText("Withdraw") and hasClickAction()).performClick()
        composeRule.runOnIdle { assertEquals(listOf(true, false), choices) }

        // Someone else is hosting: no button, and a manager sees who.
        hospitality.value = PublicTalkHospitality(canOffer = true, arranged = true, mine = false, hostName = "Ada Host")
        composeRule.onNodeWithText("Hospitality is arranged: Ada Host.").assertIsDisplayed()
        composeRule.onNodeWithText("Provide hospitality").assertDoesNotExist()
        composeRule.onNodeWithText("Withdraw hospitality").assertDoesNotExist()

        // A local speaker needs no hospitality.
        local.value = true
        composeRule.onNodeWithTag(PUBLIC_TALK_HOSPITALITY_TAG).assertDoesNotExist()
    }

    @Test
    fun publicTalk_largeTextHospitalityNamesTheGroupsThatMayOffer() {
        val groupTwo = listOf(HospitalityGroup(2, "Group 2"))
        val hospitality = mutableStateOf(PublicTalkHospitality(canOffer = false, arranged = false, mine = false, groups = groupTwo))
        setContentWithFontScale(2f) {
            CongregationAssistantTheme(darkTheme = false) {
                PublicTalkCard(
                    talk = upcomingTalk(id = "talk-1", date = "2030-01-13", speaker = "Vic Visitor", local = false, hospitality = hospitality.value),
                    onOpen = null,
                    onHospitality = {},
                )
            }
        }

        // A publisher of another group, or of none, is told who looks after it, with no offer.
        composeRule.onNodeWithText("Group 2 is looking after hospitality for this speaker.").assertIsDisplayed()
        composeRule.onNodeWithText("Provide hospitality").assertDoesNotExist()

        // A publisher of the group is asked, and told it's their group.
        hospitality.value = hospitality.value.copy(canOffer = true)
        composeRule.onNodeWithText(OWN_GROUP_HOSPITALITY_TEXT).assertIsDisplayed()
        composeRule.onNode(hasText("Provide hospitality") and hasClickAction()).assertIsDisplayed()

        // A phone that manages talks sees that no one has offered, and which groups may.
        hospitality.value = PublicTalkHospitality(canOffer = false, arranged = false, mine = false, hostShown = true, groups = groupTwo)
        composeRule.onNodeWithText(NO_HOSPITALITY_OFFER_TEXT).assertIsDisplayed()
        composeRule.onNodeWithText("Group 2 is looking after hospitality for this speaker.").assertIsDisplayed()

        // Once someone offers, only that is said.
        hospitality.value = hospitality.value.copy(arranged = true, hostName = "Ada Host")
        composeRule.onNodeWithText("Hospitality is arranged: Ada Host.").assertIsDisplayed()
        composeRule.onNodeWithText("Group 2 is looking after hospitality for this speaker.").assertDoesNotExist()

        // With no group named, anyone may offer and nothing is said about groups.
        hospitality.value = PublicTalkHospitality(canOffer = true, arranged = false, mine = false)
        composeRule.onNode(hasText("Provide hospitality") and hasClickAction()).assertIsDisplayed()
        composeRule.onNodeWithText(OWN_GROUP_HOSPITALITY_TEXT).assertDoesNotExist()

        // A host outside the named groups (who offered before they were named) is told,
        // before withdrawing, that they couldn't offer again.
        hospitality.value = PublicTalkHospitality(canOffer = false, arranged = true, mine = true, groups = groupTwo)
        composeRule.onNode(hasText("Withdraw hospitality") and hasClickAction()).performClick()
        composeRule.onNodeWithText("Group 2 is looking after hospitality for this speaker. $NO_OFFER_AFTER_WITHDRAW_TEXT").assertIsDisplayed()
        composeRule.onNode(hasText("Cancel") and hasClickAction()).performClick()
        composeRule.onNodeWithText(NO_OFFER_AFTER_WITHDRAW_TEXT, substring = true).assertDoesNotExist()
    }

    @Test
    fun publicTalkEdit_namesTheGroupsThatMayOfferHospitality() {
        // A dialog has its own window, which a test's font scale doesn't reach, so this runs
        // at the device's own text size: it checks what is ticked and sent, and the targets.
        val saved = mutableListOf<PublicTalkDetailsRequest>()
        val choices = mutableStateOf<List<HospitalityGroup>?>(listOf(HospitalityGroup(1, "Group 1"), HospitalityGroup(2, "Group 2")))
        val talk = mutableStateOf(
            // Group 3 is no longer active, so it has no box and isn't sent back.
            upcomingTalk(id = "talk-1", date = "2030-01-13", speaker = "Vic Visitor", local = false).copy(hospitalityGroupIds = listOf(2, 3)),
        )
        // Bumped to open the editor afresh; otherwise it stays open while the choices change.
        val opened = mutableIntStateOf(0)
        composeRule.setContent {
            CongregationAssistantTheme(darkTheme = false) {
                key(opened.intValue) {
                    PublicTalkEditDialog(
                        talk = talk.value,
                        saving = false,
                        error = null,
                        onSave = { saved += it },
                        onDismiss = {},
                        hospitalityGroupChoices = choices.value,
                    )
                }
            }
        }
        val save = hasText("Save") and hasClickAction()

        composeRule.onNodeWithTag(PUBLIC_TALK_HOSPITALITY_GROUPS_TAG).performScrollTo()
        composeRule.onNodeWithText(HOSPITALITY_GROUPS_EXPLANATION).assertExists()
        val groupOne = composeRule.onNodeWithTag(hospitalityGroupChoiceTag(1))
        val groupTwo = composeRule.onNodeWithTag(hospitalityGroupChoiceTag(2))
        val groupThree = composeRule.onNodeWithTag(hospitalityGroupChoiceTag(3))
        groupOne.performScrollTo().assertIsOff().assertHeightIsAtLeast(Dimens.minTouchTarget)
        groupTwo.performScrollTo().assertIsOn()
        groupThree.assertDoesNotExist()

        // Saved without touching them, the groups stay as WordPress has them.
        composeRule.onNode(save).performClick()
        composeRule.runOnIdle { assertNull(saved.last().hospitalityGroupIds) }

        groupOne.performScrollTo().performClick()
        groupOne.assertIsOn()
        composeRule.onNode(save).performClick()
        composeRule.runOnIdle { assertEquals(listOf(1, 2), saved.last().hospitalityGroupIds) }

        // Group 1 is retired while the editor is open: its box goes, and it isn't sent.
        composeRule.runOnIdle { choices.value = listOf(HospitalityGroup(2, "Group 2")) }
        groupOne.assertDoesNotExist()
        composeRule.onNode(save).performClick()
        composeRule.runOnIdle { assertEquals(listOf(2), saved.last().hospitalityGroupIds) }

        // Group 3 is active again: the talk still names it, so its box is ticked.
        composeRule.runOnIdle { choices.value = listOf(HospitalityGroup(2, "Group 2"), HospitalityGroup(3, "Group 3")) }
        groupThree.performScrollTo().assertIsOn()

        // Ticking none lets anyone offer.
        groupTwo.performScrollTo().performClick()
        groupThree.performScrollTo().performClick()
        composeRule.onNode(save).performClick()
        composeRule.runOnIdle { assertEquals(emptyList<Int>(), saved.last().hospitalityGroupIds) }

        // A local talk shows no groups until a visiting speaker is entered instead.
        composeRule.runOnIdle {
            talk.value = talk.value.copy(isLocal = true, speakerCongregation = null, hospitalityGroupIds = emptyList())
            opened.intValue++
        }
        composeRule.onNodeWithTag(PUBLIC_TALK_HOSPITALITY_GROUPS_TAG).assertDoesNotExist()
        composeRule.onNode(hasText("Use a visiting speaker instead") and hasClickAction()).performScrollTo().performClick()
        composeRule.onNodeWithTag(PUBLIC_TALK_HOSPITALITY_GROUPS_TAG).performScrollTo().assertIsDisplayed()

        // Without choices (an older plugin) the groups are neither shown nor sent.
        composeRule.runOnIdle {
            choices.value = null
            talk.value = talk.value.copy(isLocal = false, speakerCongregation = "Hollybank", hospitalityGroupIds = null)
            opened.intValue++
        }
        composeRule.onNodeWithTag(PUBLIC_TALK_HOSPITALITY_GROUPS_TAG).assertDoesNotExist()
        composeRule.onNode(save).performClick()
        composeRule.runOnIdle { assertNull(saved.last().hospitalityGroupIds) }
    }

    @Test
    fun publicTalkEdit_loadsWhoCanHostOnItsDateAndSaysWhenThatFails() {
        val saved = mutableListOf<PublicTalkDetailsRequest>()
        val asked = mutableListOf<Pair<String, Boolean>>()
        val people = mutableStateOf<PublicTalkPeopleChoices?>(null)
        val hal = Candidate(id = "p-hal", displayName = "Hal Host", workedPreviousWeek = false, groupId = 1)
        val ida = Candidate(id = "p-ida", displayName = "Ida Host", workedPreviousWeek = false, groupId = 1)
        composeRule.setContent {
            CongregationAssistantTheme(darkTheme = false) {
                PublicTalkEditDialog(
                    talk = upcomingTalk(id = "talk-1", date = "2030-01-13", speaker = "Vic Visitor", local = false)
                        .copy(hospitalityHostId = "p-hal"),
                    saving = false,
                    error = null,
                    onSave = { saved += it },
                    onDismiss = {},
                    people = people.value,
                    onLoadPeople = { date, retry ->
                        asked += date to retry
                        people.value = if (retry) {
                            PublicTalkPeopleChoices(
                                date = date,
                                people = PublicTalkPeople(emptyList(), emptyList(), emptyList(), hospitalityHosts = listOf(hal, ida)),
                                loading = false,
                            )
                        } else {
                            PublicTalkPeopleChoices(date = date, loading = false, error = "The connection timed out.")
                        }
                    },
                )
            }
        }

        // It asks for the talk's own date; when that fails it says so, with nobody to change to yet.
        composeRule.onNodeWithText("The connection timed out.").performScrollTo().assertIsDisplayed()
        composeRule.runOnIdle { assertEquals(listOf("2030-01-13" to false), asked) }
        composeRule.onNodeWithTag(PUBLIC_TALK_PICK_HOSPITALITY_HOST_TAG).performScrollTo().assertIsNotEnabled()

        composeRule.onNodeWithTag(PUBLIC_TALK_SPEAKERS_RETRY_TAG).performScrollTo().performClick()
        composeRule.onNodeWithText("The connection timed out.").assertDoesNotExist()
        composeRule.runOnIdle { assertEquals("2030-01-13" to true, asked.last()) }

        composeRule.onNodeWithTag(PUBLIC_TALK_PICK_HOSPITALITY_HOST_TAG).performScrollTo().assertIsEnabled().performClick()
        composeRule.onNode(hasText("Ida Host") and hasClickAction()).performScrollTo().performClick()
        composeRule.onNode(hasText("Save") and hasClickAction()).performClick()
        composeRule.runOnIdle {
            assertEquals("p-ida", saved.single().hospitalityHostId)
            assertTrue(saved.single().updateHospitalityHost)
        }
    }

    @Test
    fun publicTalkEdit_largeTextValidatesAndKeepsMediaWithTheSpeaker() {
        val saved = mutableListOf<PublicTalkDetailsRequest>()
        setContentWithFontScale(2f) {
            CongregationAssistantTheme(darkTheme = false) {
                PublicTalkEditDialog(
                    talk = upcomingTalk(id = "talk-1", date = "2030-01-13", speaker = "Vic Visitor", local = false),
                    saving = false,
                    error = null,
                    onSave = { saved += it },
                    onDismiss = {},
                )
            }
        }

        val stays = composeRule.onNode(hasText("Stays for hospitality") and hasClickAction())
        stays.performScrollTo().assertIsOn()
        // A new speaker starts without the previous speaker's media and hospitality.
        composeRule.onNode(hasText("Vic Visitor") and hasSetTextAction()).performScrollTo().performTextReplacement("Another Visitor")
        stays.performScrollTo().assertIsOff()
        composeRule.onNode(hasText("Another Visitor") and hasSetTextAction()).performTextReplacement("Vic Visitor")
        stays.performScrollTo().assertIsOn()

        composeRule.onNode(hasText("Talk number (optional)") and hasSetTextAction()).performScrollTo().performTextReplacement("1000")
        composeRule.onNode(hasText("Save") and hasClickAction()).performClick()
        // The reason shows above the fields, without scrolling.
        composeRule.onNodeWithTag(DIALOG_PROBLEM_TAG).assertIsDisplayed()
        composeRule.onNodeWithText("Talk number must be a number from 1 to 999, or left blank.").assertIsDisplayed()
        composeRule.runOnIdle { assertTrue(saved.isEmpty()) }

        composeRule.onNode(hasText("1000") and hasSetTextAction()).performScrollTo().performTextReplacement("")
        composeRule.onNode(hasText("Song (optional)") and hasSetTextAction()).performScrollTo().performTextReplacement("54")
        composeRule.onNode(hasText("Save") and hasClickAction()).performClick()
        composeRule.runOnIdle {
            assertEquals(
                PublicTalkDetailsRequest(
                    talkId = "talk-1",
                    talkNumber = null,
                    title = "Why Pray?",
                    songNumber = 54,
                    visitingSpeaker = VisitingSpeaker("Vic Visitor", "Hollybank"),
                    hasMedia = true,
                    speakerStays = true,
                    expectedVersion = 1,
                ),
                saved.single(),
            )
        }
    }

    @Test
    fun publicTalkEdit_largeTextDeleteAsksFirstAndSendsTheVersionShown() {
        val deleted = mutableListOf<PublicTalkDeleteRequest>()
        val error = mutableStateOf<String?>(null)
        val canDelete = mutableStateOf(true)
        val talk = mutableStateOf(upcomingTalk(id = "talk-1", date = "2030-01-13", speaker = "Vic Visitor", local = false))
        setContentWithFontScale(2f) {
            CongregationAssistantTheme(darkTheme = false) {
                PublicTalkEditDialog(
                    talk = talk.value,
                    saving = false,
                    error = error.value,
                    onSave = {},
                    onDismiss = {},
                    onDelete = { request: PublicTalkDeleteRequest -> deleted += request }.takeIf { canDelete.value },
                )
            }
        }

        // "Keep it" deletes nothing.
        composeRule.onNodeWithTag(PUBLIC_TALK_DELETE_TAG).performScrollTo().assertIsDisplayed().performClick()
        composeRule.onNodeWithTag(PUBLIC_TALK_DELETE_CONFIRM_TAG).assertIsDisplayed()
        composeRule.onNodeWithText("No. 7 · Why Pray?").assertIsDisplayed()
        composeRule.onNodeWithText("This can't be undone.", substring = true).performScrollTo().assertIsDisplayed()
        composeRule.onNode(hasText("Keep it") and hasClickAction()).assertIsDisplayed().performClick()
        composeRule.onNodeWithTag(PUBLIC_TALK_DELETE_CONFIRM_TAG).assertDoesNotExist()
        composeRule.runOnIdle { assertTrue(deleted.isEmpty()) }

        // WordPress changes the talk while the question is open (a reload brings
        // version 2): the question closes rather than delete that version unseen.
        composeRule.onNodeWithTag(PUBLIC_TALK_DELETE_TAG).performScrollTo().performClick()
        composeRule.onNodeWithTag(PUBLIC_TALK_DELETE_CONFIRM_TAG).assertIsDisplayed()
        talk.value = talk.value.copy(rowVersion = 2, title = "Why Pray Now?")
        composeRule.onNodeWithTag(PUBLIC_TALK_DELETE_CONFIRM_TAG).assertDoesNotExist()
        composeRule.runOnIdle { assertTrue(deleted.isEmpty()) }

        // Asked again, it shows the talk as it is now, and "Delete" sends that version.
        composeRule.onNodeWithTag(PUBLIC_TALK_DELETE_TAG).performScrollTo().performClick()
        composeRule.onNodeWithText("No. 7 · Why Pray Now?").assertIsDisplayed()
        composeRule.onNode(hasText("Delete") and hasClickAction()).assertIsDisplayed().performClick()
        composeRule.onNodeWithTag(PUBLIC_TALK_DELETE_CONFIRM_TAG).assertDoesNotExist()
        composeRule.runOnIdle { assertEquals(listOf(PublicTalkDeleteRequest(talkId = "talk-1", expectedVersion = 2)), deleted) }

        // A refusal says what did not happen, above the fields, without scrolling.
        error.value = "This public talk changed after you opened it. Refresh and try again."
        composeRule.onNodeWithTag(DIALOG_PROBLEM_TAG).assertIsDisplayed()
        composeRule.onNodeWithText("Not deleted").assertIsDisplayed()

        // Without onDelete the dialog offers no delete at all.
        canDelete.value = false
        composeRule.onAllNodesWithTag(PUBLIC_TALK_DELETE_TAG).assertCountEquals(0)
    }

    @Test
    fun publicTalkCreate_largeTextChoosesTheSundayFirstThenTheTalk() {
        val saved = mutableListOf<PublicTalkCreateRequest>()
        val asked = mutableListOf<String>()
        var closed = 0
        val dates = listOf(LocalDate.parse("2030-01-20"), LocalDate.parse("2030-01-27"))
        // Seth runs sound on the 20th but may still give the talk; he is marked, not hidden.
        val seth = Candidate(id = "p-seth", displayName = "Seth Holloway", workedPreviousWeek = false, groupId = 1, onSupportRoster = true)
        val chair = Candidate(id = "p-chair", displayName = "Carl Chair", workedPreviousWeek = false, groupId = 1)
        val people = mutableStateOf<PublicTalkPeopleChoices?>(null)
        setContentWithFontScale(2f) {
            CongregationAssistantTheme(darkTheme = false) {
                PublicTalkCreateDialog(
                    dates = dates,
                    people = people.value,
                    saving = false,
                    error = null,
                    onDateChosen = { date, _ ->
                        asked += date
                        // Nobody local is free on the 27th.
                        people.value = PublicTalkPeopleChoices(
                            date = date,
                            people = if (date == "2030-01-20") {
                                PublicTalkPeople(speakers = listOf(seth), chairmen = listOf(chair, seth), readers = emptyList())
                            } else {
                                PublicTalkPeople(emptyList(), emptyList(), emptyList())
                            },
                            loading = false,
                        )
                    },
                    onSave = { saved += it },
                    onDismiss = { closed += 1 },
                )
            }
        }

        // First only the date: no talk fields, no Add talk, and nobody asked for yet.
        composeRule.onNodeWithTag(PUBLIC_TALK_CREATE_DIALOG_TAG).assertIsDisplayed()
        composeRule.onNodeWithTag(PUBLIC_TALK_DATE_STEP_TAG).assertIsDisplayed()
        composeRule.onNodeWithText("Which Sunday?").assertIsDisplayed()
        composeRule.onAllNodes(hasText("Talk number (optional)")).assertCountEquals(0)
        composeRule.onAllNodes(hasText("Add talk") and hasClickAction()).assertCountEquals(0)
        composeRule.runOnIdle { assertTrue(asked.isEmpty()) }

        // The Sunday chosen heads the talk, which asks who is free that day.
        composeRule.onNode(hasText(friendlyDate("2030-01-20")) and hasClickAction()).performScrollTo().performClick()
        composeRule.onNodeWithTag(PUBLIC_TALK_CHOSEN_DATE_TAG).assertIsDisplayed().assertTextEquals(friendlyDate("2030-01-20"))
        composeRule.onNodeWithTag(PUBLIC_TALK_CHANGE_DATE_TAG).assertIsDisplayed()
        composeRule.runOnIdle { assertEquals(listOf("2030-01-20"), asked) }
        // The keyboard never slides the dialog while someone types: it pads itself above it.
        composeRule.runOnIdle {
            @Suppress("DEPRECATION")
            val neverPans = if (android.os.Build.VERSION.SDK_INT >= android.os.Build.VERSION_CODES.S) {
                WindowManager.LayoutParams.SOFT_INPUT_ADJUST_NOTHING
            } else {
                WindowManager.LayoutParams.SOFT_INPUT_ADJUST_RESIZE
            }
            assertEquals(listOf(neverPans), dialogKeyboardModes())
        }

        // A local talk needs its speaker, and the reason shows without scrolling.
        composeRule.onNode(hasText("Add talk") and hasClickAction()).performClick()
        composeRule.onNodeWithTag(DIALOG_PROBLEM_TAG).assertIsDisplayed()
        composeRule.onNodeWithText(CHOOSE_LOCAL_SPEAKER_MESSAGE).assertIsDisplayed()
        composeRule.runOnIdle { assertTrue(saved.isEmpty()) }
        composeRule.onAllNodes(hasText(ON_SUPPORT_ROSTER_NOTE)).onFirst().performScrollTo().assertIsDisplayed()
        composeRule.onAllNodes(hasText("Seth Holloway") and hasClickAction()).onFirst().performScrollTo().performClick()
        // The same brother cannot also chair.
        composeRule.onAllNodes(hasText("Seth Holloway") and hasClickAction())[1].performScrollTo().performClick()
        composeRule.onNode(hasText("Add talk") and hasClickAction()).performClick()
        composeRule.onNodeWithText(DIFFERENT_TALK_PEOPLE_MESSAGE).assertIsDisplayed()
        composeRule.onNode(hasText("Carl Chair") and hasClickAction()).performScrollTo().performClick()
        composeRule.onNode(hasText("Add talk") and hasClickAction()).performClick()
        composeRule.runOnIdle {
            assertEquals(
                listOf(PublicTalkCreateRequest("2030-01-20", null, "", null, "p-seth", null, false, false, "p-chair", null)),
                saved,
            )
        }
        saved.clear()

        // Change date keeps what was typed and marks the date chosen; Back returns to the talk.
        composeRule.onNode(hasText("Talk number (optional)") and hasSetTextAction()).performScrollTo().performTextReplacement("23")
        // Back below would only close a keyboard that is still up.
        Espresso.closeSoftKeyboard()
        composeRule.onNodeWithTag(PUBLIC_TALK_CHANGE_DATE_TAG).performScrollTo().performClick()
        composeRule.onNodeWithTag(PUBLIC_TALK_DATE_STEP_TAG).assertIsDisplayed()
        composeRule.onNodeWithContentDescription("Chosen").assertIsDisplayed()
        Espresso.pressBack()
        composeRule.onNodeWithTag(PUBLIC_TALK_CHOSEN_DATE_TAG).assertTextEquals(friendlyDate("2030-01-20"))
        composeRule.onNode(hasText("Talk number (optional)") and hasSetTextAction()).assertTextContains("23")
        composeRule.runOnIdle { assertEquals(0, closed) }

        // Another date asks again; nobody local is free, so a visiting speaker is entered.
        composeRule.onNodeWithTag(PUBLIC_TALK_CHANGE_DATE_TAG).performScrollTo().performClick()
        composeRule.onNode(hasText(friendlyDate("2030-01-27")) and hasClickAction()).performScrollTo().performClick()
        composeRule.onNodeWithTag(PUBLIC_TALK_CHOSEN_DATE_TAG).assertTextEquals(friendlyDate("2030-01-27"))
        composeRule.runOnIdle { assertEquals(listOf("2030-01-20", "2030-01-27"), asked) }
        composeRule.onNode(hasText("No local elder or ministerial servant is free on this date.", substring = true))
            .performScrollTo().assertIsDisplayed()
        composeRule.onNode(hasText("Talk number (optional)") and hasSetTextAction()).assertTextContains("23")
        composeRule.onNode(hasText("Visiting speaker") and hasClickAction()).performScrollTo().performClick()
        composeRule.onNode(hasText("Add talk") and hasClickAction()).performClick()
        composeRule.onNodeWithTag(DIALOG_PROBLEM_TAG).assertIsDisplayed()
        composeRule.onNodeWithText("Enter the visiting speaker's name.").assertIsDisplayed()
        composeRule.runOnIdle { assertTrue(saved.isEmpty()) }

        composeRule.onNode(hasText("Visiting speaker") and hasSetTextAction()).performScrollTo().performTextReplacement("Vic Visitor")
        composeRule.onNode(hasText("Congregation") and hasSetTextAction()).performScrollTo().performTextReplacement("Hollybank")
        composeRule.onNode(hasText("Add talk") and hasClickAction()).performClick()
        composeRule.runOnIdle {
            assertEquals(
                listOf(PublicTalkCreateRequest("2030-01-27", 23, "", null, null, VisitingSpeaker("Vic Visitor", "Hollybank"), false, false)),
                saved,
            )
            assertEquals(0, closed)
        }
    }

    @Test
    fun publicTalkExport_largeTextSharesTheChosenMonths() {
        val shared = mutableListOf<Triple<Int, Int, Int>>()
        val export = mutableStateOf(PublicTalkExportUiState())
        var cancelled = 0
        setContentWithFontScale(2f) {
            CongregationAssistantTheme(darkTheme = false) {
                PublicTalkExportDialog(
                    state = export.value,
                    today = LocalDate.parse("2030-11-14"),
                    onShare = { month, year, months -> shared += Triple(month, year, months) },
                    onDismiss = { cancelled += 1 },
                )
            }
        }
        val monthName = DateTimeFormatter.ofPattern("MMMM uuuu", Locale.getDefault())
        fun month(value: String) = YearMonth.parse(value).format(monthName)

        // It starts on this month, for one month.
        composeRule.onNodeWithTag(PUBLIC_TALK_EXPORT_DIALOG_TAG).assertIsDisplayed()
        composeRule.onNode(hasText(month("2030-11")) and hasClickAction()).assertIsSelected()
        composeRule.onNode(hasText("1 month") and hasClickAction()).performScrollTo().assertIsSelected()
        composeRule.onNodeWithTag(PUBLIC_TALK_EXPORT_SHARE_TAG).assertIsEnabled().performClick()
        composeRule.runOnIdle { assertEquals(listOf(Triple(11, 2030, 1)), shared) }

        // December for three months runs into the next year.
        composeRule.onNode(hasText(month("2030-12")) and hasClickAction()).performScrollTo().performClick()
        composeRule.onNode(hasText("3 months") and hasClickAction()).performScrollTo().performClick()
        composeRule.onNode(hasText(month("2031-02"), substring = true) and hasText("A PDF of the talks in", substring = true))
            .performScrollTo().assertIsDisplayed()
        composeRule.onNodeWithTag(PUBLIC_TALK_EXPORT_SHARE_TAG).performClick()
        composeRule.runOnIdle { assertEquals(Triple(12, 2030, 3), shared.last()) }

        // While WordPress prepares it, it can't be pressed twice, but Cancel still stops it;
        // a refusal shows above the choices.
        export.value = PublicTalkExportUiState(busy = true)
        composeRule.onNodeWithTag(PUBLIC_TALK_EXPORT_SHARE_TAG).assertIsNotEnabled().assertTextEquals("Preparing…")
        composeRule.onNodeWithTag(PUBLIC_TALK_EXPORT_CANCEL_TAG).assertIsEnabled().performClick()
        composeRule.runOnIdle { assertEquals(1, cancelled) }
        export.value = PublicTalkExportUiState(error = "This phone has prepared several PDFs already. Wait a few minutes before preparing another.")
        composeRule.onNodeWithTag(DIALOG_PROBLEM_TAG).assertIsDisplayed()
        composeRule.onNodeWithText("Not shared").assertIsDisplayed()
        composeRule.onNodeWithTag(PUBLIC_TALK_EXPORT_SHARE_TAG).assertIsEnabled()
    }

    @Test
    fun publicTalks_offerTheEditorOnlyToPhonesThatManageTalks() {
        val edited = mutableListOf<String>()
        val manager = mutableStateOf(true)
        val schedule = Schedule(
            from = "2030-01-01",
            to = "2030-04-01",
            weeks = emptyList(),
            serviceAssignments = emptyList(),
            publicTalks = listOf(
                upcomingTalk(id = "visiting", date = "2030-01-13", speaker = "Vic Visitor", local = false),
                upcomingTalk(id = "cancelled", date = "2030-01-20", status = "cancelled"),
            ),
        )
        setContentWithFontScale(1f) {
            CongregationAssistantTheme(darkTheme = false) {
                PublicTalksScreen(
                    schedule = schedule,
                    loading = false,
                    today = LocalDate.parse("2030-01-09"),
                    onRefresh = {},
                    onOpenSchedule = null,
                    onEdit = { talk: PublicTalk -> edited += talk.id }.takeIf { manager.value },
                    onAdd = { edited += "add" }.takeIf { manager.value },
                    onExport = { edited += "export" }.takeIf { manager.value },
                )
            }
        }

        composeRule.onNodeWithTag(PUBLIC_TALK_ADD_TAG).performClick()
        composeRule.runOnIdle { assertEquals(listOf("add"), edited) }
        edited.clear()
        composeRule.onNodeWithTag(PUBLIC_TALK_EXPORT_TAG).performClick()
        composeRule.runOnIdle { assertEquals(listOf("export"), edited) }
        edited.clear()
        composeRule.onAllNodesWithTag(PUBLIC_TALK_EDIT_TAG).assertCountEquals(1)
        composeRule.onNodeWithTag(PUBLIC_TALK_EDIT_TAG).performClick()
        composeRule.runOnIdle { assertEquals(listOf("visiting"), edited) }
        manager.value = false
        composeRule.onAllNodesWithTag(PUBLIC_TALK_EDIT_TAG).assertCountEquals(0)
        composeRule.onAllNodesWithTag(PUBLIC_TALK_ADD_TAG).assertCountEquals(0)
        composeRule.onAllNodesWithTag(PUBLIC_TALK_EXPORT_TAG).assertCountEquals(0)
    }

    private fun upcomingTalk(
        id: String,
        date: String,
        title: String = "Why Pray?",
        speaker: String = "Sam Local",
        local: Boolean = true,
        chairman: String? = null,
        status: String = "planned",
        hospitality: PublicTalkHospitality? = null,
    ) = PublicTalk(
        id = id,
        date = date,
        talkNumber = 7,
        title = title,
        speakerName = speaker,
        isLocal = local,
        speakerParticipantId = null,
        chairmanParticipantId = null,
        chairmanName = chairman,
        watchtowerReaderParticipantId = null,
        watchtowerReaderName = null,
        songNumber = null,
        status = status,
        rowVersion = 1,
        hospitality = hospitality,
        speakerCongregation = if (local) null else "Hollybank",
        hasMedia = !local,
        speakerStays = !local,
    )

    private fun participantAssignments(): OwnAssignments = OwnAssignments(
        from = "2030-01-09",
        to = "2030-04-09",
        assignments = listOf(
            OwnAssignment(
                weekId = "week-1",
                meetingDate = "2030-01-09",
                cancelled = false,
                partId = "part-1",
                section = "living_as_christians",
                partNumber = 1,
                title = "Apply Yourself to Reading and Teaching",
                role = "student",
                assignmentId = "assignment-1",
                roleLabel = "Student",
            ),
        ),
        supportAssignments = emptyList(),
        serviceAssignments = listOf(
            ServiceAssignment(
                id = "service-1",
                kind = "weekday_group_lead",
                slotKey = "weekday_group_lead:2030-01-11",
                date = "2030-01-11",
                groupId = 1,
                groupLabel = "Group 1",
                participantId = "participant-1",
                participantName = "Alex Example",
                version = 1,
                canEdit = false,
                needsReview = false,
                kindLabel = "Weekday group lead",
            ),
        ),
        publicTalkAssignments = listOf(
            OwnPublicTalkAssignment(
                talkId = "talk-1",
                date = "2030-01-20",
                talkNumber = 12,
                title = "A hopeful future",
                status = "planned",
                role = "chairman",
                roleLabel = "Chairman",
            ),
        ),
        terminology = ScheduleTerminology(
            midweekMeetingLabel = "Midweek meeting",
            weekendMeetingLabel = "Weekend meeting",
            publicTalkLabel = "Public talk",
        ),
    )

    // ---- territory servant ---------------------------------------------------------

    @Test
    fun territoryServant_largeTextListSaysWhoHasEachCardAndOffersTheS13() {
        // Plus a request for territory 1, which Group 1 has out.
        val servant = territoryServantFixture().let { fixture ->
            fixture.copy(
                requests = fixture.requests + fixture.requests[1].copy(
                    id = "req-4",
                    territoryId = "terr-1",
                    territoryNumber = 1,
                    territoryLocality = "Hollybank",
                    groupId = 1,
                ),
            )
        }
        var recordOpened = 0
        var openedCard: String? = null
        setContentWithFontScale(2f) {
            CongregationAssistantTheme(darkTheme = false) {
                TerritoriesScreen(
                    portfolio = servant.portfolio,
                    detailState = null,
                    loading = false,
                    onRefresh = {},
                    onOpenCard = { openedCard = it },
                    onCloseCard = {},
                    requests = servant.requests,
                    canManage = true,
                    canSaveOffline = false,
                    servant = servant,
                    onOpenRecord = { recordOpened += 1 },
                )
            }
        }

        // A publisher's servant phone saves no maps offline.
        composeRule.onNodeWithTag(TERRITORY_OFFLINE_STATUS_TAG).assertDoesNotExist()
        composeRule.onNodeWithTag(TERRITORY_RECORD_BUTTON_TAG).assertIsDisplayed()
            .assertTextContains("S-13 territory record").performClick()
        composeRule.runOnIdle { assertEquals(1, recordOpened) }
        // A request that names no card can be approved here: the servant chooses the card.
        composeRule.onNodeWithText("Open-ended requests need a specific card chosen in WordPress before approval.")
            .assertDoesNotExist()
        // A note keeps its line break.
        val note = "Need a card for Saturday\nNorth side please"
        composeRule.onNode(hasScrollAction()).performScrollToNode(hasText(note))
        composeRule.onNodeWithText(note).assertIsDisplayed()
        // A request for a card that is out offers Decline only, and says why.
        val cardOut = "Territory 1 is out. Decline it, or mark the card returned first."
        composeRule.onNode(hasScrollAction()).performScrollToNode(hasText(cardOut))
        composeRule.onNodeWithText(cardOut).assertIsDisplayed()
        listOf(
            "Out: Group 1 since ${territoryTestDate("2029-11-02")}",
            "Out: circuit overseer Brother Visiting since ${territoryTestDate("2029-12-15")}",
            "Available",
            "Not given out by a group",
        ).forEach { status ->
            composeRule.onNode(hasScrollAction()).performScrollToNode(hasText(status))
            composeRule.onNodeWithText(status).assertIsDisplayed()
        }
        composeRule.onNode(hasScrollAction()).performScrollToNode(hasText("#1 · Hollybank"))
        composeRule.onNode(hasText("#1 · Hollybank") and hasClickAction()).performClick()
        composeRule.runOnIdle { assertEquals("terr-1", openedCard) }
    }

    @Test
    fun territoryServant_giveOutDialogGivesTheCardToItsGroupOrTheCircuitOverseer() {
        val servant = territoryServantFixture()
        val given = mutableListOf<TerritoryIssueInput>()
        val dialog = mutableStateOf<TerritoryDialogUiState?>(null)
        setContentWithFontScale(2f) {
            CongregationAssistantTheme(darkTheme = false) {
                TerritoriesScreen(
                    portfolio = servant.portfolio,
                    detailState = TerritoryDetailUiState("terr-3", servantCardDetail("terr-3", 3, "Knoll"), loading = false),
                    loading = false,
                    onRefresh = {},
                    onOpenCard = {},
                    onCloseCard = {},
                    canSaveOffline = false,
                    servant = servant,
                    dialogState = dialog.value,
                    onOpenDialog = { dialog.value = TerritoryDialogUiState(it) },
                    onCloseDialog = { dialog.value = null },
                    onGiveOut = {
                        given += it
                        dialog.value = null
                    },
                )
            }
        }

        composeRule.onNodeWithText("Available").assertIsDisplayed()
        composeRule.onNodeWithTag(TERRITORY_MARK_RETURNED_TAG).assertDoesNotExist()
        composeRule.onNode(hasScrollAction()).performScrollToNode(hasTestTag(TERRITORY_GIVE_OUT_TAG))
        composeRule.onNodeWithTag(TERRITORY_GIVE_OUT_TAG).assertIsDisplayed().performClick()

        val inDialog = hasAnyAncestor(hasTestTag(TERRITORY_GIVE_OUT_DIALOG_TAG))
        val dialogList = composeRule.onNode(hasScrollAction() and inDialog)
        composeRule.onNodeWithText("Give out territory 3").assertIsDisplayed()
        dialogList.performScrollToNode(hasText("Giving a card to a named overseer stays in WordPress."))
        // The card's own group comes first and is chosen.
        dialogList.performScrollToNode(hasText("Group 2"))
        composeRule.onNode(hasText("Group 2") and hasClickAction() and inDialog).assertIsSelected()
        dialogList.performScrollToNode(hasText("Circuit overseer"))
        composeRule.onNode(hasText("Circuit overseer") and hasClickAction() and inDialog).performClick()

        val giveOut = hasText("Give out") and hasClickAction() and inDialog
        dialogList.performScrollToNode(giveOut)
        composeRule.onNode(giveOut).performClick()
        dialogList.performScrollToNode(hasText("Enter the circuit overseer's name."))
        composeRule.onNodeWithText("Enter the circuit overseer's name.").assertIsDisplayed()

        dialogList.performScrollToNode(hasText("Circuit overseer's name") and hasSetTextAction())
        composeRule.onNode(hasText("Circuit overseer's name") and hasSetTextAction()).performTextReplacement("Brother Visiting")
        // While the keyboard opens, the page moves, and a tap can land beside the button.
        Espresso.closeSoftKeyboard()
        // The calendar starts on the congregation's today, and no later day can be chosen.
        dialogList.performScrollToNode(hasTestTag(TERRITORY_GIVE_OUT_DATE_TAG))
        composeRule.onNodeWithTag(TERRITORY_GIVE_OUT_DATE_TAG).performClick()
        composeRule.onNode(calendarDay("January 2, 2030")).assertIsNotEnabled()
        composeRule.onNode(calendarDay("January 1, 2030")).assertIsEnabled()
        composeRule.onNode(hasText("OK") and hasClickAction()).performClick()
        composeRule.runOnIdle { assertTrue(given.isEmpty()) }
        dialogList.performScrollToNode(giveOut)
        composeRule.onNode(giveOut).performClick()
        composeRule.runOnIdle {
            assertEquals(listOf(TerritoryIssueInput("terr-3", "circuit_overseer", "Brother Visiting", "2030-01-01")), given)
        }
        composeRule.onNodeWithTag(TERRITORY_GIVE_OUT_DIALOG_TAG).assertDoesNotExist()
    }

    @Test
    fun territoryServant_aDialogTheCardsChangeClosedDoesNotComeBackByItself() {
        val available = territoryServantFixture()
        val out = available.copy(
            cardStates = available.cardStates.map { state ->
                if (state.territoryId == "terr-3") {
                    state.copy(issuable = false, holder = TerritoryCardHolder("group", "Group 2", "2030-01-01", false))
                } else {
                    state
                }
            },
        )
        val servant = mutableStateOf(available)
        val detail = TerritoryDetailUiState("terr-3", servantCardDetail("terr-3", 3, "Knoll"), loading = false)
        val dialog = mutableStateOf<TerritoryDialogUiState?>(null)
        fun updateServant(next: TerritoryServantState) {
            servant.value = next
            dialog.value = AppUiState(
                territoryServant = next,
                territoryDetail = detail,
                territoryDialog = dialog.value,
            ).withValidatedTerritoryDialog().territoryDialog
        }
        setContentWithFontScale(2f) {
            CongregationAssistantTheme(darkTheme = false) {
                TerritoriesScreen(
                    portfolio = servant.value.portfolio,
                    detailState = detail,
                    loading = false,
                    onRefresh = {},
                    onOpenCard = {},
                    onCloseCard = {},
                    canSaveOffline = false,
                    servant = servant.value,
                    dialogState = dialog.value,
                    onOpenDialog = { dialog.value = TerritoryDialogUiState(it) },
                    onCloseDialog = { dialog.value = null },
                )
            }
        }

        composeRule.onNode(hasScrollAction()).performScrollToNode(hasTestTag(TERRITORY_GIVE_OUT_TAG))
        composeRule.onNodeWithTag(TERRITORY_GIVE_OUT_TAG).performClick()
        composeRule.onNodeWithTag(TERRITORY_GIVE_OUT_DIALOG_TAG).assertIsDisplayed()

        // Another phone gave the card out meanwhile: the dialog closes, and Mark returned shows.
        composeRule.runOnIdle { updateServant(out) }
        composeRule.onNodeWithTag(TERRITORY_GIVE_OUT_DIALOG_TAG).assertDoesNotExist()
        composeRule.onNode(hasScrollAction()).performScrollToNode(hasTestTag(TERRITORY_MARK_RETURNED_TAG))
        composeRule.onNodeWithTag(TERRITORY_MARK_RETURNED_TAG).assertIsDisplayed().performClick()
        composeRule.onNodeWithTag(TERRITORY_RETURN_DIALOG_TAG).assertIsDisplayed()

        // Returned elsewhere: the Mark returned dialog closes, and Give out doesn't open by itself.
        composeRule.runOnIdle { updateServant(available) }
        composeRule.onNodeWithTag(TERRITORY_RETURN_DIALOG_TAG).assertDoesNotExist()
        composeRule.onNodeWithTag(TERRITORY_GIVE_OUT_DIALOG_TAG).assertDoesNotExist()
        composeRule.onNode(hasScrollAction()).performScrollToNode(hasTestTag(TERRITORY_GIVE_OUT_TAG))
        composeRule.onNodeWithTag(TERRITORY_GIVE_OUT_TAG).assertIsDisplayed()

        // Out again: neither dialog comes back.
        composeRule.runOnIdle { updateServant(out) }
        composeRule.onNodeWithTag(TERRITORY_RETURN_DIALOG_TAG).assertDoesNotExist()
        composeRule.onNodeWithTag(TERRITORY_GIVE_OUT_DIALOG_TAG).assertDoesNotExist()
    }

    @Test
    fun territoryServant_markReturnedDialogKeepsTheDateBetweenGivingOutAndToday() {
        val servant = territoryServantFixture()
        val returned = mutableListOf<TerritoryReturnInput>()
        val dialog = mutableStateOf<TerritoryDialogUiState?>(null)
        setContentWithFontScale(2f) {
            CongregationAssistantTheme(darkTheme = true) {
                TerritoriesScreen(
                    portfolio = servant.portfolio,
                    detailState = TerritoryDetailUiState("terr-1", servantCardDetail("terr-1", 1, "Hollybank"), loading = false),
                    loading = false,
                    onRefresh = {},
                    onOpenCard = {},
                    onCloseCard = {},
                    canSaveOffline = false,
                    servant = servant,
                    dialogState = dialog.value,
                    onOpenDialog = { dialog.value = TerritoryDialogUiState(it) },
                    onCloseDialog = { dialog.value = null },
                    onMarkReturned = {
                        returned += it
                        dialog.value = null
                    },
                )
            }
        }

        composeRule.onNodeWithText("Out: Group 1 since ${territoryTestDate("2029-11-02")}").assertIsDisplayed()
        composeRule.onNodeWithTag(TERRITORY_GIVE_OUT_TAG).assertDoesNotExist()
        composeRule.onNode(hasScrollAction()).performScrollToNode(hasTestTag(TERRITORY_MARK_RETURNED_TAG))
        composeRule.onNodeWithTag(TERRITORY_MARK_RETURNED_TAG).assertIsDisplayed().performClick()

        val inDialog = hasAnyAncestor(hasTestTag(TERRITORY_RETURN_DIALOG_TAG))
        val markReturned = hasText("Mark returned") and hasClickAction() and inDialog
        composeRule.onNodeWithText("Mark territory 1 returned").assertIsDisplayed()
        // Neither a day after today nor one before the card went out can be chosen.
        composeRule.onNodeWithTag(TERRITORY_RETURN_DATE_TAG).performScrollTo().performClick()
        composeRule.onNode(calendarDay("January 2, 2030")).assertIsNotEnabled()
        val previousMonth = composeRule.onNode(hasContentDescription("Change to previous month") and hasClickAction())
        previousMonth.performSemanticsAction(SemanticsActions.OnClick)
        composeRule.onNode(calendarDay("December 1, 2029")).assertIsEnabled()
        previousMonth.performSemanticsAction(SemanticsActions.OnClick)
        composeRule.onNode(calendarDay("November 1, 2029")).assertIsNotEnabled()
        composeRule.onNode(calendarDay("November 2, 2029")).assertIsEnabled()
        composeRule.onNode(hasContentDescription("Change to next month") and hasClickAction())
            .performSemanticsAction(SemanticsActions.OnClick)
        composeRule.onNode(calendarDay("December 1, 2029")).performSemanticsAction(SemanticsActions.OnClick)
        composeRule.onNode(hasText("OK") and hasClickAction()).performClick()
        composeRule.onNode(markReturned).performScrollTo().performClick()
        composeRule.runOnIdle { assertEquals(listOf(TerritoryReturnInput("terr-1", "2029-12-01")), returned) }
        composeRule.onNodeWithTag(TERRITORY_RETURN_DIALOG_TAG).assertDoesNotExist()
    }

    @Test
    fun territoryServant_approvingAnOpenEndedRequestChoosesAFreeCardOfItsGroup() {
        val servant = mutableStateOf(territoryServantFixture())
        val approved = mutableListOf<List<String?>>()
        val dialog = mutableStateOf<TerritoryDialogUiState?>(null)
        setContentWithFontScale(2f) {
            CongregationAssistantTheme(darkTheme = false) {
                TerritoriesScreen(
                    portfolio = servant.value.portfolio,
                    detailState = null,
                    loading = false,
                    onRefresh = {},
                    onOpenCard = {},
                    onCloseCard = {},
                    requests = servant.value.requests,
                    canManage = true,
                    canSaveOffline = false,
                    servant = servant.value,
                    dialogState = dialog.value,
                    onOpenDialog = { dialog.value = TerritoryDialogUiState(it) },
                    onCloseDialog = { dialog.value = null },
                    onApproveRequest = { request, assigneeType, name, date, territoryId ->
                        approved += listOf(request.id, assigneeType, name, date, territoryId)
                        dialog.value = null
                    },
                )
            }
        }

        val approve = hasText("Approve") and hasClickAction()
        composeRule.onNode(hasScrollAction()).performScrollToNode(approve)
        // The first open request names no card.
        composeRule.onAllNodes(approve)[0].performClick()
        val dialogList = composeRule.onNode(hasScrollAction() and hasAnyAncestor(isDialog()))
        composeRule.onNodeWithText("Approve Any available card?").assertIsDisplayed()
        // Group 2's one free card is chosen; cards that are out are not offered.
        dialogList.performScrollToNode(hasText("Territory 3 · Knoll"))
        composeRule.onNode(hasText("Territory 3 · Knoll") and hasClickAction()).assertIsSelected()
        composeRule.onNodeWithText("Territory 2 · Westbrook").assertDoesNotExist()
        val approveRequest = hasText("Approve request") and hasClickAction()
        dialogList.performScrollToNode(approveRequest)
        composeRule.onNode(approveRequest).assertIsEnabled().performClick()
        composeRule.runOnIdle { assertEquals(listOf(listOf("req-1", "group", null, "2030-01-01", "terr-3")), approved) }

        // Group 1 has no free card: WordPress chooses one.
        servant.value = servant.value.copy(
            requests = servant.value.requests.map { if (it.id == "req-1") it.copy(groupId = 1) else it },
        )
        composeRule.onNode(hasScrollAction()).performScrollToNode(approve)
        composeRule.onAllNodes(approve)[0].performClick()
        dialogList.performScrollToNode(hasText("No free card for this group. Choose one in WordPress."))
        composeRule.onNodeWithText("No free card for this group. Choose one in WordPress.").assertIsDisplayed()
        dialogList.performScrollToNode(approveRequest)
        composeRule.onNode(approveRequest).assertIsNotEnabled()
    }

    @Test
    fun territoryRecord_largeTextSharesTheChosenServiceYear() {
        val shared = mutableListOf<Int>()
        val record = mutableStateOf(TerritoryRecordUiState())
        var cancelled = 0
        setContentWithFontScale(2f) {
            CongregationAssistantTheme(darkTheme = false) {
                TerritoryRecordDialog(
                    state = record.value,
                    serviceYears = listOf(2030, 2029, 2028, 2027, 2026, 2025),
                    currentServiceYear = 2030,
                    onShare = { shared += it },
                    onDismiss = { cancelled += 1 },
                )
            }
        }

        // It starts on this service year.
        composeRule.onNodeWithTag(TERRITORY_RECORD_DIALOG_TAG).assertIsDisplayed()
        composeRule.onNodeWithText("S-13 territory record").assertIsDisplayed()
        composeRule.onNode(hasText("Service year 2030") and hasClickAction()).performScrollTo().assertIsSelected()
        composeRule.onNodeWithTag(TERRITORY_RECORD_SHARE_TAG).assertIsEnabled().performClick()
        composeRule.runOnIdle { assertEquals(listOf(2030), shared) }

        composeRule.onNode(hasText("Service year 2025") and hasClickAction()).performScrollTo().performClick()
        composeRule.onNode(hasText("in service year 2025", substring = true)).performScrollTo().assertIsDisplayed()
        composeRule.onNodeWithTag(TERRITORY_RECORD_SHARE_TAG).performClick()
        composeRule.runOnIdle { assertEquals(2025, shared.last()) }

        // While WordPress prepares it, it can't be pressed twice, but Cancel still stops it;
        // a refusal shows above the choices.
        record.value = TerritoryRecordUiState(busy = true)
        composeRule.onNodeWithTag(TERRITORY_RECORD_SHARE_TAG).assertIsNotEnabled().assertTextEquals("Preparing…")
        composeRule.onNodeWithTag(TERRITORY_RECORD_CANCEL_TAG).assertIsEnabled().performClick()
        composeRule.runOnIdle { assertEquals(1, cancelled) }
        record.value = TerritoryRecordUiState(error = "This S-13 territory record is too long to make on a phone. Make it in WordPress.")
        composeRule.onNodeWithTag(DIALOG_PROBLEM_TAG).assertIsDisplayed()
        composeRule.onNodeWithText("Not shared").assertIsDisplayed()
        composeRule.onNodeWithTag(TERRITORY_RECORD_SHARE_TAG).assertIsEnabled()
    }

    /** A date as the territory screens show it on this phone: "2 Nov 2029". */
    private fun territoryTestDate(value: String): String =
        LocalDate.parse(value).format(DateTimeFormatter.ofPattern("d MMM yyyy", Locale.getDefault()))

    private fun servantCardDetail(territoryId: String, number: Int, locality: String) = TerritoryCardDetail(
        territoryId = territoryId,
        number = number,
        locality = locality,
        allocationType = "service_group",
        allocationPurpose = "field_service",
        responsibleLabel = "Group ${if (number == 1) 1 else 2}",
        assignedDate = null,
        estimatedCompletionDate = null,
        mapCard = null,
        highlightedRoads = emptyList(),
    )

    /** The territory servant's answer in contracts/fixtures/mobile-territory-servant-v1.json. */
    /** A day in the calendar: Android names it in full, such as "Tuesday, January 1, 2030". */
    private fun calendarDay(date: String) = hasText(date, substring = true) and hasClickAction()

    private fun territoryServantFixture(): TerritoryServantState {
        fun card(id: String, number: Int, locality: String, type: String, label: String) = TerritoryCardSummary(
            territoryId = id,
            number = number,
            locality = locality,
            allocationType = type,
            allocationPurpose = "field_service",
            responsibleLabel = label,
            assignedDate = null,
            estimatedCompletionDate = null,
            hasPreview = false,
        )
        fun request(
            id: String,
            territoryId: String?,
            number: Int?,
            locality: String?,
            groupId: Int,
            status: String,
            note: String? = null,
        ) =
            TerritoryRequest(
                id = id,
                territoryId = territoryId,
                territoryNumber = number,
                territoryLocality = locality,
                groupId = groupId,
                status = status,
                note = note,
                createdAt = "2029-12-30 08:00:00",
                updatedAt = "2029-12-30 08:00:00",
                resolvedAt = "2029-12-31 08:00:00".takeIf { status != "open" },
            )
        return TerritoryServantState(
            today = "2030-01-01",
            currentServiceYear = 2030,
            recordServiceYears = listOf(2030, 2029, 2028, 2027, 2026, 2025),
            timeZone = "Africa/Johannesburg",
            portfolio = TerritoryPortfolio(
                contractVersion = 1,
                congregationName = "Riverside Demo Congregation",
                accessMode = TerritoryAccessMode.ALL,
                groups = listOf(TerritoryGroup(1, "Group 1"), TerritoryGroup(2, "Group 2")),
                cards = listOf(
                    card("terr-1", 1, "Hollybank", "service_group", "Group 1"),
                    card("terr-2", 2, "Westbrook", "service_group", "Group 2"),
                    card("terr-3", 3, "Knoll", "service_group", "Group 2"),
                    card("terr-4", 4, "Greenway", "unassigned", "Unassigned"),
                ),
            ),
            cardStates = listOf(
                TerritoryServantCardState("terr-1", 1, false, TerritoryCardHolder("group", "Group 1", "2029-11-02", false)),
                TerritoryServantCardState(
                    "terr-2",
                    2,
                    false,
                    TerritoryCardHolder("circuit_overseer", "Brother Visiting", "2029-12-15", false),
                ),
                TerritoryServantCardState("terr-3", 2, true, null),
                TerritoryServantCardState("terr-4", null, false, null),
            ),
            requests = listOf(
                request("req-1", null, null, null, 2, "open", note = "Need a card for Saturday\nNorth side please"),
                request("req-2", "terr-3", 3, "Knoll", 2, "open"),
                request("req-3", "terr-1", 1, "Hollybank", 1, "declined"),
            ),
        )
    }

    @Test
    fun fieldService_largeTextSharePdfDialogScrollsToLastGroupAndShares() {
        val groups = (1..14).map { TerritoryGroup(it, "Group $it") }
        val march = FieldServiceMonth(
            month = 3,
            year = 2030,
            reports = listOf(fieldServiceReport("pub-1", "Ruth Moyo", groupId = 1)),
            groups = groups,
        )
        var sharedGroup: Int? = -1
        setContentWithFontScale(2f) {
            CongregationAssistantTheme(darkTheme = false) {
                FieldServiceScreen(
                    month = march,
                    year = march.year,
                    monthValue = march.month,
                    loading = false,
                    saving = false,
                    canWrite = true,
                    onRefresh = {},
                    onSelectPeriod = { _, _ -> },
                    onSave = {},
                    onShareReport = { sharedGroup = it },
                )
            }
        }
        scrollFieldServiceTo(hasTestTag(FIELD_SERVICE_SHARE_PDF_TAG))
        composeRule.onNodeWithTag(FIELD_SERVICE_SHARE_PDF_TAG).assertIsDisplayed().performClick()

        val lastGroup = composeRule.onNode(hasText("Group 14") and hasAnyAncestor(isDialog()))
        lastGroup.performScrollTo().assertIsDisplayed().performClick()
        composeRule.onNodeWithTag(FIELD_SERVICE_SHARE_PDF_CONFIRM_TAG).assertIsDisplayed().performClick()
        composeRule.runOnIdle { assertEquals(14, sharedGroup) }
    }

    @Test
    fun noticeFiles_largeTextStacksFilenameAboveWrappingOpenAndRemoveButtons() {
        val filename = "Congregation-weekend-schedule-and-cleaning-rota.pdf"
        var openedIndex: Int? = null
        var removedIndex: Int? = null
        setContentWithFontScale(2f) {
            CongregationAssistantTheme(darkTheme = false) {
                Column(modifier = Modifier.width(260.dp)) {
                    NoticeFiles(
                        rules = postingBoard(),
                        enabled = true,
                        files = listOf(filename to 2048L),
                        savedAtOnce = true,
                        onAdd = {},
                        onRemove = { removedIndex = it },
                        fileIds = listOf("file-1"),
                        onOpen = { openedIndex = it },
                    )
                }
            }
        }
        val filenameNode = composeRule.onNodeWithText("$filename (2 KB)").assertIsDisplayed()
        val openNode = composeRule.onNode(hasContentDescription("Open $filename")).assertIsDisplayed()
        val removeNode = composeRule.onNode(hasContentDescription("Remove $filename")).assertIsDisplayed()

        val filenameBounds = filenameNode.getUnclippedBoundsInRoot()
        val openBounds = openNode.getUnclippedBoundsInRoot()
        val removeBounds = removeNode.getUnclippedBoundsInRoot()
        assertTrue("Filename should sit above Open button.", filenameBounds.bottom <= openBounds.top)
        assertTrue("Filename should sit above Remove button.", filenameBounds.bottom <= removeBounds.top)
        assertTrue(
            "Open and Remove buttons should not overlap.",
            openBounds.right <= removeBounds.left || openBounds.bottom <= removeBounds.top,
        )

        openNode.performClick()
        removeNode.performClick()
        composeRule.runOnIdle {
            assertEquals(0, openedIndex)
            assertEquals(0, removedIndex)
        }
    }
}

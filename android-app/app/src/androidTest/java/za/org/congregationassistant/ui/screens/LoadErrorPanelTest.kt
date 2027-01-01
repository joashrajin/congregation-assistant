package za.org.congregationassistant.ui.screens

import androidx.compose.runtime.Composable
import androidx.compose.runtime.mutableStateOf
import androidx.compose.ui.semantics.LiveRegionMode
import androidx.compose.ui.semantics.SemanticsProperties
import androidx.compose.ui.test.SemanticsMatcher
import androidx.compose.ui.test.assertIsDisplayed
import androidx.compose.ui.test.assertIsEnabled
import androidx.compose.ui.test.assertIsNotEnabled
import androidx.compose.ui.test.getUnclippedBoundsInRoot
import androidx.compose.ui.test.junit4.v2.createComposeRule
import androidx.compose.ui.test.onNodeWithText
import androidx.compose.ui.test.performClick
import androidx.compose.ui.unit.dp
import java.time.LocalDate
import org.junit.Assert.assertEquals
import org.junit.Assert.assertTrue
import org.junit.Rule
import org.junit.Test
import za.org.congregationassistant.data.TerritoryCardDetail
import za.org.congregationassistant.data.TerritoryMapCardReference
import za.org.congregationassistant.ui.SpecialEventsUiState
import za.org.congregationassistant.ui.TerritoryDetailUiState
import za.org.congregationassistant.ui.components.LoadErrorPanel
import za.org.congregationassistant.ui.theme.CongregationAssistantTheme

class LoadErrorPanelTest {
    @get:Rule
    val composeRule = createComposeRule()

    private val shown = mutableStateOf<(@Composable () -> Unit)?>(null)

    /** Shows [screen] in place of the one before: a test may set its content only once. */
    private fun show(screen: @Composable () -> Unit) {
        val first = shown.value == null
        shown.value = screen
        if (first) composeRule.setContent { shown.value?.invoke() }
        composeRule.waitForIdle()
    }

    @Test
    fun loadErrorPanel_announcesAssertivelyDisablesWhileLoadingAndRetriesOnClick() {
        val loading = mutableStateOf(false)
        var retries = 0
        show {
            CongregationAssistantTheme(darkTheme = false) {
                LoadErrorPanel(
                    title = "Data unavailable",
                    message = "Couldn’t load data. Check your connection and try again.",
                    loading = loading.value,
                    onRetry = { retries++ },
                )
            }
        }

        assertAssertiveLiveRegion()
        composeRule.onNodeWithText("Data unavailable").assertIsDisplayed()
        val button = composeRule.onNodeWithText("Try again").assertIsDisplayed().assertIsEnabled()
        val bounds = button.getUnclippedBoundsInRoot()
        assertTrue(bounds.bottom - bounds.top >= 48.dp)

        button.performClick()
        composeRule.runOnIdle { assertEquals(1, retries) }

        loading.value = true
        composeRule.onNodeWithText("Try again").assertIsNotEnabled()
    }

    @Test
    fun attendanceDirectoryEmergencyAndFieldService_showLoadErrorPanelAndRetry() {
        val today = LocalDate.of(2026, 12, 24)
        val weekStart = LocalDate.of(2026, 12, 21)

        var attendanceRetries = 0
        show {
            CongregationAssistantTheme {
                AttendanceScreen(
                    weekStart = weekStart,
                    currentWeekStart = weekStart,
                    meetings = null,
                    loading = false,
                    saving = false,
                    canWrite = true,
                    onRefresh = { attendanceRetries++ },
                    onSelectWeek = {},
                    onSave = {},
                )
            }
        }
        assertLoadErrorAndRetry("Attendance unavailable") { attendanceRetries }

        var directoryRetries = 0
        show {
            CongregationAssistantTheme {
                DirectoryScreen(
                    directory = null,
                    loading = false,
                    onRefresh = { directoryRetries++ },
                )
            }
        }
        assertLoadErrorAndRetry("Directory unavailable") { directoryRetries }

        var emergencyRetries = 0
        show {
            CongregationAssistantTheme {
                EmergencyScreen(
                    overview = null,
                    loading = false,
                    onRefresh = { emergencyRetries++ },
                )
            }
        }
        assertLoadErrorAndRetry("Emergency info unavailable") { emergencyRetries }

        var fieldServiceRetries = 0
        show {
            CongregationAssistantTheme {
                FieldServiceScreen(
                    month = null,
                    year = 2026,
                    monthValue = 12,
                    loading = false,
                    saving = false,
                    canWrite = true,
                    onRefresh = { fieldServiceRetries++ },
                    onSelectPeriod = { _, _ -> },
                    onSave = {},
                    today = today,
                )
            }
        }
        assertLoadErrorAndRetry("Reports unavailable") { fieldServiceRetries }
    }

    @Test
    fun hallDutiesPublicTalksScheduleAndSpecialEvents_showLoadErrorPanelAndRetry() {
        val today = LocalDate.of(2026, 12, 24)

        var hallRetries = 0
        show {
            CongregationAssistantTheme {
                HallDutiesScreen(
                    plan = null,
                    loading = false,
                    onRefresh = { hallRetries++ },
                    onEditWeek = {},
                )
            }
        }
        assertLoadErrorAndRetry("Hall cleaning unavailable") { hallRetries }

        var talkRetries = 0
        show {
            CongregationAssistantTheme {
                PublicTalksScreen(
                    schedule = null,
                    loading = false,
                    today = today,
                    onRefresh = { talkRetries++ },
                    onOpenSchedule = null,
                )
            }
        }
        assertLoadErrorAndRetry("Public talks unavailable") { talkRetries }

        var scheduleRetries = 0
        show {
            CongregationAssistantTheme {
                ScheduleScreen(
                    schedule = null,
                    loading = false,
                    scopes = listOf("schedule:read"),
                    onRefresh = { scheduleRetries++ },
                    onChangeAssignment = { _, _ -> },
                    onChangeServiceAssignment = {},
                    onChangePublicTalkAssignment = { _, _ -> },
                )
            }
        }
        assertLoadErrorAndRetry("Schedule unavailable") { scheduleRetries }

        val specialEventsLoading = mutableStateOf(false)
        var specialEventsRetries = 0
        show {
            CongregationAssistantTheme {
                SpecialEventsScreen(
                    state = SpecialEventsUiState(
                        loading = specialEventsLoading.value,
                        loadError = "Connection timed out.",
                    ),
                    onRefresh = { specialEventsRetries++ },
                    onOpen = {},
                )
            }
        }
        assertLoadErrorAndRetry("Special events unavailable") { specialEventsRetries }
        specialEventsLoading.value = true
        composeRule.onNodeWithText("Try again").assertIsNotEnabled()
    }

    @Test
    fun territoriesScreen_portfolioCardOpenAndPreviewFailuresRetryInline() {
        var portfolioRetries = 0
        show {
            CongregationAssistantTheme {
                TerritoriesScreen(
                    portfolio = null,
                    detailState = null,
                    loading = false,
                    onRefresh = { portfolioRetries++ },
                    onOpenCard = {},
                    onCloseCard = {},
                )
            }
        }
        assertLoadErrorAndRetry("Territory cards unavailable") { portfolioRetries }

        var retriedCardId: String? = null
        show {
            CongregationAssistantTheme {
                TerritoriesScreen(
                    portfolio = null,
                    detailState = TerritoryDetailUiState(
                        territoryId = "territory-42",
                        loading = false,
                        error = "Server unreachable.",
                    ),
                    loading = false,
                    onRefresh = {},
                    onOpenCard = { retriedCardId = it },
                    onCloseCard = {},
                )
            }
        }
        assertAssertiveLiveRegion()
        composeRule.onNodeWithText("Card unavailable").assertIsDisplayed()
        composeRule.onNodeWithText("Try again").assertIsEnabled().performClick()
        composeRule.runOnIdle { assertEquals("territory-42", retriedCardId) }

        var retriedPreviewId: String? = null
        val detail = TerritoryCardDetail(
            territoryId = "territory-77",
            number = 77,
            locality = "Northside",
            allocationType = "group",
            allocationPurpose = "field_service",
            responsibleLabel = "Group 1",
            assignedDate = "2026-12-01",
            estimatedCompletionDate = null,
            mapCard = TerritoryMapCardReference(
                revision = "a".repeat(64),
                byteSize = 1024,
                width = 800,
                height = 600,
                capturedAt = "2026-12-01 10:00:00",
            ),
            highlightedRoads = emptyList(),
        )
        show {
            CongregationAssistantTheme {
                TerritoriesScreen(
                    portfolio = null,
                    detailState = TerritoryDetailUiState(
                        territoryId = "territory-77",
                        detail = detail,
                        mapImage = null,
                        loading = false,
                        error = "Preview failed to download.",
                    ),
                    loading = false,
                    onRefresh = {},
                    onOpenCard = { retriedPreviewId = it },
                    onCloseCard = {},
                )
            }
        }
        assertAssertiveLiveRegion()
        composeRule.onNodeWithText("Preview unavailable").assertIsDisplayed()
        composeRule.onNodeWithText("Try again").assertIsEnabled().performClick()
        composeRule.runOnIdle { assertEquals("territory-77", retriedPreviewId) }
    }

    private fun assertAssertiveLiveRegion() {
        composeRule.onNode(
            SemanticsMatcher.expectValue(
                SemanticsProperties.LiveRegion,
                LiveRegionMode.Assertive,
            ),
        ).assertExists()
    }

    private fun assertLoadErrorAndRetry(title: String, retryCount: () -> Int) {
        assertAssertiveLiveRegion()
        composeRule.onNodeWithText(title).assertIsDisplayed()
        composeRule.onNodeWithText("Try again").assertIsDisplayed().assertIsEnabled().performClick()
        composeRule.runOnIdle { assertEquals(1, retryCount()) }
    }
}

package za.org.congregationassistant.ui.screens

import androidx.activity.ComponentActivity
import androidx.compose.runtime.getValue
import androidx.compose.runtime.mutableStateOf
import androidx.compose.runtime.setValue
import androidx.compose.ui.test.assertCountEquals
import androidx.compose.ui.test.assertIsDisplayed
import androidx.compose.ui.test.junit4.v2.createAndroidComposeRule
import androidx.compose.ui.test.onAllNodesWithTag
import androidx.compose.ui.test.onAllNodesWithText
import androidx.compose.ui.test.onNodeWithTag
import androidx.compose.ui.test.onNodeWithText
import androidx.compose.ui.test.performScrollTo
import androidx.test.ext.junit.runners.AndroidJUnit4
import java.time.LocalDate
import org.junit.Assert.assertEquals
import org.junit.Assert.assertNull
import org.junit.Rule
import org.junit.Test
import org.junit.runner.RunWith
import za.org.congregationassistant.data.AuxiliaryPioneerForm
import za.org.congregationassistant.data.AuxiliaryPioneerMonth
import za.org.congregationassistant.data.SelfReport
import za.org.congregationassistant.data.SelfReportMonth
import za.org.congregationassistant.data.SelfReportOverview
import za.org.congregationassistant.data.SelfReportPerson
import za.org.congregationassistant.ui.AuxiliaryPioneerUiState
import za.org.congregationassistant.ui.SelfReportUiState
import za.org.congregationassistant.ui.theme.CongregationAssistantTheme

/** An administrator's More > My report and Auxiliary pioneer open what they are called, on the Field service page. */
@RunWith(AndroidJUnit4::class)
class OwnServiceFromMoreTest {
    @get:Rule
    val composeRule = createAndroidComposeRule<ComponentActivity>()

    private var openOwn by mutableStateOf<OwnServicePart?>(null)
    private var reports by mutableStateOf(SelfReportUiState(overview = null, loading = true))
    private var applications by mutableStateOf<AuxiliaryPioneerUiState?>(null)
    private var opened = 0

    private fun show(part: OwnServicePart) {
        openOwn = part
        composeRule.setContent {
            CongregationAssistantTheme {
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
                    selfReports = reports,
                    auxiliaryPioneer = applications,
                    openOwn = openOwn,
                    onOwnOpened = {
                        opened += 1
                        openOwn = null
                    },
                )
            }
        }
    }

    @Test
    fun myReport_opensTheFormOfTheMonthThatIsDueOnceItHasLoaded() {
        show(OwnServicePart.REPORT)
        composeRule.waitForIdle()
        composeRule.onAllNodesWithTag(SELF_REPORT_SEND_TAG).assertCountEquals(0)
        composeRule.runOnIdle { assertEquals(OwnServicePart.REPORT, openOwn) }

        reports = SelfReportUiState(overview = overview(february = null), loading = false)
        composeRule.waitForIdle()
        // One form, the person's own February, and not March, which is still running.
        composeRule.onAllNodesWithTag(SELF_REPORT_SEND_TAG).assertCountEquals(1)
        composeRule.onNodeWithText("February 2030").assertIsDisplayed()
        composeRule.onNodeWithTag(SELF_REPORT_SEND_TAG).performScrollTo().assertIsDisplayed()
        composeRule.runOnIdle {
            assertNull(openOwn)
            assertEquals(1, opened)
        }
    }

    @Test
    fun myReport_showsWhatWasSentWhenNoMonthIsDue() {
        reports = SelfReportUiState(overview = overview(february = sent), loading = false)
        show(OwnServicePart.REPORT)
        composeRule.waitForIdle()
        composeRule.onNodeWithTag(SELF_REPORT_SECTION_TAG).assertIsDisplayed()
        composeRule.onAllNodesWithTag(SELF_REPORT_SEND_TAG).assertCountEquals(0)
        composeRule.runOnIdle { assertNull(openOwn) }
    }

    @Test
    fun auxiliaryPioneer_opensTheApplicationWhenAMonthCanBeAppliedFor() {
        reports = SelfReportUiState(overview = overview(february = null), loading = false)
        applications = AuxiliaryPioneerUiState(loading = true)
        show(OwnServicePart.AUXILIARY_PIONEER)
        composeRule.waitForIdle()
        composeRule.onAllNodesWithText(AUXILIARY_FORM_TITLE).assertCountEquals(0)

        applications = AuxiliaryPioneerUiState(form = form(eligible = true, reason = null))
        composeRule.waitForIdle()
        composeRule.onNodeWithText(AUXILIARY_FORM_TITLE).assertIsDisplayed()
        composeRule.runOnIdle { assertNull(openOwn) }
    }

    @Test
    fun auxiliaryPioneer_saysWhyWhenThereIsNothingToApplyFor() {
        reports = SelfReportUiState(overview = overview(february = null), loading = false)
        applications = AuxiliaryPioneerUiState(form = form(eligible = false, reason = "not_baptized"))
        show(OwnServicePart.AUXILIARY_PIONEER)
        composeRule.waitForIdle()
        composeRule.onAllNodesWithText(AUXILIARY_FORM_TITLE).assertCountEquals(0)
        composeRule.onNodeWithTag(AUXILIARY_SECTION_TAG).assertIsDisplayed()
        composeRule.onNodeWithText("Only baptized publishers can apply to auxiliary pioneer.").assertIsDisplayed()

        // It could not be loaded: that is said too, in place of an empty page.
        applications = AuxiliaryPioneerUiState()
        composeRule.waitForIdle()
        composeRule.onNodeWithText(AUXILIARY_NOT_LOADED).assertIsDisplayed()
    }

    @Test
    fun auxiliaryPioneer_opensAlsoWhenTheReportCouldNotBeLoaded() {
        reports = SelfReportUiState(overview = null, loading = false, error = "No connection.")
        applications = AuxiliaryPioneerUiState(form = form(eligible = true, reason = null))
        show(OwnServicePart.AUXILIARY_PIONEER)
        composeRule.waitForIdle()
        composeRule.onNodeWithText(AUXILIARY_FORM_TITLE).assertIsDisplayed()
        composeRule.runOnIdle { assertNull(openOwn) }
    }

    private val sent = SelfReport(
        sharedInMinistry = true,
        bibleStudies = 0,
        auxiliaryPioneer = false,
        hours = null,
        remarks = null,
        sentBy = "you",
        locked = false,
    )

    private fun overview(february: SelfReport?) = SelfReportOverview(
        people = listOf(
            SelfReportPerson(
                participantId = "p-1",
                displayName = "Ruth Moyo",
                isSelf = true,
                pioneerStatus = "none",
                isContinuousAuxiliary = false,
                months = listOf(
                    SelfReportMonth(2, 2030, february, due = true, dueFrom = LocalDate.of(2030, 3, 1)),
                    SelfReportMonth(3, 2030, null, due = false, dueFrom = LocalDate.of(2030, 4, 1)),
                ),
            ),
        ),
    )

    private fun form(eligible: Boolean, reason: String?) = AuxiliaryPioneerForm(
        eligible = eligible,
        reason = reason,
        openMonths = if (eligible) listOf(AuxiliaryPioneerMonth(2030, 4)) else emptyList(),
        applicantName = "Ruth Moyo",
        today = LocalDate.of(2030, 3, 15),
        applications = emptyList(),
    )
}

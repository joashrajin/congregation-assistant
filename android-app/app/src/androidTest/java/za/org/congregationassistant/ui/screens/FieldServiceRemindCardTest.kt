package za.org.congregationassistant.ui.screens

import androidx.activity.ComponentActivity
import androidx.compose.runtime.getValue
import androidx.compose.runtime.mutableStateOf
import androidx.compose.runtime.setValue
import androidx.compose.ui.test.assertIsDisplayed
import androidx.compose.ui.test.junit4.v2.createAndroidComposeRule
import androidx.compose.ui.test.onNodeWithTag
import androidx.compose.ui.test.onNodeWithText
import androidx.compose.ui.test.performClick
import androidx.test.ext.junit.runners.AndroidJUnit4
import org.junit.Assert.assertEquals
import org.junit.Rule
import org.junit.Test
import org.junit.runner.RunWith
import za.org.congregationassistant.data.FieldServiceReport
import za.org.congregationassistant.ui.theme.CongregationAssistantTheme

@RunWith(AndroidJUnit4::class)
class FieldServiceRemindCardTest {
    @get:Rule
    val composeRule = createAndroidComposeRule<ComponentActivity>()

    private fun sampleItem(id: String? = null) = FieldServiceReport(
        id = id,
        participantId = "pub-1",
        groupId = 7,
        displayName = "Sipho Dlamini",
        month = 7,
        year = 2030,
        ministry = id != null,
        bibleStudies = 0,
        hours = null,
        pioneerAux = false,
        remarks = null,
        participantActive = true,
        canEdit = id == null,
    ).toEditable()

    @Test
    fun remindButtonTriggersCallbackAndTransitionsToRemindedPill() {
        var reminded by mutableStateOf(false)
        var clicks = 0

        composeRule.setContent {
            CongregationAssistantTheme {
                FieldServiceReportCard(
                    item = sampleItem(),
                    isOwnRow = false,
                    inMyReport = false,
                    enabled = true,
                    sentState = FieldServiceRowSentState.NOT_SENT,
                    showRemarks = false,
                    canRemind = true,
                    reminding = false,
                    reminded = reminded,
                    onRemind = {
                        clicks += 1
                        reminded = true
                    },
                    onChange = {},
                )
            }
        }

        composeRule.onNodeWithTag(fieldServiceRemindButtonTag("pub-1")).assertIsDisplayed().performClick()
        composeRule.waitForIdle()

        assertEquals(1, clicks)
        composeRule.onNodeWithTag(fieldServiceRemindedTag("pub-1")).assertIsDisplayed()
        composeRule.onNodeWithText("Reminded").assertIsDisplayed()
        composeRule.onNodeWithTag(fieldServiceRemindButtonTag("pub-1")).assertDoesNotExist()
    }

    @Test
    fun remindButtonIsHiddenWhenNotEligible() {
        composeRule.setContent {
            CongregationAssistantTheme {
                FieldServiceReportCard(
                    item = sampleItem(id = "report-99"),
                    isOwnRow = false,
                    inMyReport = false,
                    enabled = false,
                    sentState = FieldServiceRowSentState.SENT,
                    showRemarks = false,
                    canRemind = false,
                    reminding = false,
                    reminded = false,
                    onRemind = {},
                    onChange = {},
                )
            }
        }

        composeRule.onNodeWithTag(fieldServiceRemindButtonTag("pub-1")).assertDoesNotExist()
        composeRule.onNodeWithTag(fieldServiceRemindedTag("pub-1")).assertDoesNotExist()
    }

    @Test
    fun noAppStatusShowsPassiveLabelWithoutRemindButton() {
        composeRule.setContent {
            CongregationAssistantTheme {
                FieldServiceReportCard(
                    item = sampleItem(),
                    isOwnRow = false,
                    inMyReport = false,
                    enabled = true,
                    sentState = FieldServiceRowSentState.NOT_SENT,
                    showRemarks = false,
                    canRemind = false,
                    reminding = false,
                    reminded = false,
                    remindStatus = FieldServiceRemindStatus.NO_APP,
                    onRemind = {},
                    onChange = {},
                )
            }
        }

        composeRule.onNodeWithTag(fieldServiceNoAppTag("pub-1")).assertIsDisplayed()
        composeRule.onNodeWithText("No app").assertIsDisplayed()
        composeRule.onNodeWithTag(fieldServiceRemindButtonTag("pub-1")).assertDoesNotExist()
        composeRule.onNodeWithTag(fieldServiceRemindedTag("pub-1")).assertDoesNotExist()
    }
}

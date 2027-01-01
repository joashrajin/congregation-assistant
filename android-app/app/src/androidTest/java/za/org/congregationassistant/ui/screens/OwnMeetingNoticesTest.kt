package za.org.congregationassistant.ui.screens

import androidx.activity.ComponentActivity
import androidx.compose.runtime.mutableStateOf
import androidx.compose.ui.test.assert
import androidx.compose.ui.test.assertCountEquals
import androidx.compose.ui.test.assertHeightIsAtLeast
import androidx.compose.ui.test.assertIsDisplayed
import androidx.compose.ui.test.hasAnyAncestor
import androidx.compose.ui.test.hasContentDescription
import androidx.compose.ui.test.hasScrollAction
import androidx.compose.ui.test.hasStateDescription
import androidx.compose.ui.test.hasTestTag
import androidx.compose.ui.test.hasText
import androidx.compose.ui.test.isDialog
import androidx.compose.ui.test.junit4.v2.createAndroidComposeRule
import androidx.compose.ui.test.onAllNodesWithText
import androidx.compose.ui.test.onNodeWithTag
import androidx.compose.ui.test.onNodeWithText
import androidx.compose.ui.test.performClick
import androidx.compose.ui.test.performScrollToNode
import androidx.compose.ui.test.performTextInput
import androidx.test.espresso.Espresso
import androidx.test.ext.junit.runners.AndroidJUnit4
import java.time.LocalDate
import org.junit.Assert.assertEquals
import org.junit.Rule
import org.junit.Test
import org.junit.runner.RunWith
import za.org.congregationassistant.data.OwnAssignments
import za.org.congregationassistant.data.OwnFieldServiceMeeting
import za.org.congregationassistant.data.OwnNotice
import za.org.congregationassistant.data.SelfService
import za.org.congregationassistant.ui.theme.CongregationAssistantTheme
import za.org.congregationassistant.ui.theme.Dimens

/** The Overview: the brother who conducts a field service meeting says he can't make it (plugin 0.1.312). */
@RunWith(AndroidJUnit4::class)
class OwnMeetingNoticesTest {
    @get:Rule
    val composeRule = createAndroidComposeRule<ComponentActivity>()

    private val target = "fsm:arr-sat:2030-01-19"

    private fun meeting(key: String, date: String, group: String, conductor: String, noticeTarget: String?) =
        OwnFieldServiceMeeting(key, date, false, group, "08:30", "Kingdom Hall", conductor, null, null, youConduct = noticeTarget != null, noticeTarget = noticeTarget)

    @Test
    fun ownMeeting_isTheOnlyOneWithTheButtonAndTheNoticeIsSentAndTakenBack() {
        val sent = mutableListOf<Pair<String, String>>()
        val withdrawn = mutableListOf<String>()
        val sentCount = mutableStateOf(0)
        val selfService = SelfService(
            today = "2030-01-09",
            awayDates = true,
            noticeMinDays = 3,
            reasonMaxLength = 200,
            noticeTargets = mapOf(target to "2030-01-16"),
            notices = emptyList(),
        )
        val assignments = mutableStateOf(
            OwnAssignments(
                from = "2030-01-07",
                to = "2030-04-14",
                assignments = emptyList(),
                supportAssignments = emptyList(),
                serviceAssignments = emptyList(),
                publicTalkAssignments = emptyList(),
                fieldServiceMeetings = listOf(
                    meeting("arr-tue|2030-01-15", "2030-01-15", "Group 1", "Ben Servant", null),
                    meeting("arr-sat|2030-01-19", "2030-01-19", "Group 2", "Alan Elder", target),
                ),
                selfService = selfService,
            ),
        )
        composeRule.setContent {
            CongregationAssistantTheme(darkTheme = false) {
                AssignmentsScreen(
                    assignments = assignments.value,
                    loading = false,
                    schedule = null,
                    siteToday = LocalDate.parse("2030-01-09"),
                    onSendNotice = { to, reason -> sent += to to reason },
                    onWithdrawNotice = { withdrawn += it },
                    noticeSentCount = sentCount.value,
                )
            }
        }
        val list = composeRule.onNode(hasScrollAction())
        list.performScrollToNode(hasTestTag(cantDoPartTag(target)))
        // Under the row, without opening it first, as under a part.
        composeRule.onAllNodesWithText(CANT_MAKE_MEETING_LABEL).assertCountEquals(1)
        composeRule.onNode(hasContentDescription("Field service meeting, You conduct, 08:30, Group 2, Saturday 19 January"))
            .assert(hasStateDescription("Closed"))
        composeRule.onNodeWithTag(cantDoPartTag(target)).assertHeightIsAtLeast(Dimens.minTouchTarget).performClick()

        composeRule.onNode(hasText(CANT_MAKE_MEETING_LABEL) and hasAnyAncestor(isDialog())).assertIsDisplayed()
        composeRule.onNodeWithText("Field service meeting — Group 2, 08:30 on Saturday 19 January.", substring = true).assertExists()
        composeRule.onNodeWithTag(NOTICE_REASON_TAG).performTextInput("Working that Saturday")
        // While the keyboard opens, the dialog moves above it, and a tap can land beside the button.
        Espresso.closeSoftKeyboard()
        composeRule.onNodeWithTag(NOTICE_SEND_TAG).performClick()
        composeRule.runOnIdle { assertEquals(listOf(target to "Working that Saturday"), sent) }

        sentCount.value = 1
        assignments.value = assignments.value.copy(
            selfService = selfService.copy(notices = listOf(OwnNotice("n-1", target, "2030-01-19", seen = false))),
        )
        composeRule.onNodeWithTag(NOTICE_REASON_TAG).assertDoesNotExist()
        list.performScrollToNode(hasTestTag(withdrawNoticeTag(target)))
        composeRule.onNodeWithTag(cantDoPartTag(target)).assertDoesNotExist()
        composeRule.onNodeWithTag(withdrawNoticeTag(target)).performClick()
        composeRule.runOnIdle { assertEquals(emptyList<String>(), withdrawn) }
        composeRule.onNodeWithTag(WITHDRAW_NOTICE_DIALOG_TAG).assertIsDisplayed()
        composeRule.onNodeWithText(WITHDRAW_NOTICE_DIALOG_TITLE).assertIsDisplayed()
        composeRule.onNodeWithText(
            "Tell the scheduler you can do Field service meeting — Group 2, 08:30 on Saturday 19 January after all?",
        ).assertExists()
        composeRule.onNodeWithTag(WITHDRAW_NOTICE_CONFIRM_TAG).performClick()
        composeRule.onNodeWithTag(WITHDRAW_NOTICE_DIALOG_TAG).assertDoesNotExist()
        composeRule.runOnIdle { assertEquals(listOf("n-1"), withdrawn) }
    }
}

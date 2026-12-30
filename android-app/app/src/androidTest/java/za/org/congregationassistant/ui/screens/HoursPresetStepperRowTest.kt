package za.org.congregationassistant.ui.screens

import androidx.activity.ComponentActivity
import androidx.compose.runtime.getValue
import androidx.compose.runtime.mutableStateOf
import androidx.compose.runtime.setValue
import androidx.compose.ui.semantics.Role
import androidx.compose.ui.semantics.SemanticsProperties
import androidx.compose.ui.test.SemanticsMatcher
import androidx.compose.ui.test.assert
import androidx.compose.ui.test.assertCountEquals
import androidx.compose.ui.test.assertIsEnabled
import androidx.compose.ui.test.assertIsNotEnabled
import androidx.compose.ui.test.junit4.v2.createAndroidComposeRule
import androidx.compose.ui.test.onAllNodesWithText
import androidx.compose.ui.test.onNodeWithContentDescription
import androidx.compose.ui.test.onNodeWithText
import androidx.compose.ui.test.performClick
import androidx.test.ext.junit.runners.AndroidJUnit4
import org.junit.Assert.assertEquals
import org.junit.Rule
import org.junit.Test
import org.junit.runner.RunWith
import za.org.congregationassistant.ui.theme.CongregationAssistantTheme

@RunWith(AndroidJUnit4::class)
class HoursPresetStepperRowTest {
    @get:Rule
    val composeRule = createAndroidComposeRule<ComponentActivity>()

    @Test
    fun presetsAndSteppersUpdateHoursAndExposeTalkBackLabels() {
        var hours by mutableStateOf("2.5")
        val buttonRole = SemanticsMatcher.expectValue(SemanticsProperties.Role, Role.Button)

        composeRule.setContent {
            CongregationAssistantTheme {
                HoursPresetStepperRow(
                    hours = hours,
                    enabled = true,
                    onHoursChange = { hours = it },
                )
            }
        }

        listOf("15h preset", "30h preset", "50h preset").forEach { label ->
            composeRule.onNodeWithText(label)
                .assertIsEnabled()
                .assert(buttonRole)
        }
        composeRule.onNodeWithContentDescription("Subtract one hour")
            .assertIsEnabled()
            .assert(buttonRole)
        composeRule.onNodeWithContentDescription("Add one hour")
            .assertIsEnabled()
            .assert(buttonRole)
        // Visual "-1h" / "+1h" labels are cleared from TalkBack semantics in favor of full descriptions.
        composeRule.onAllNodesWithText("-1h").assertCountEquals(0)
        composeRule.onAllNodesWithText("+1h").assertCountEquals(0)

        composeRule.onNodeWithContentDescription("Add one hour").performClick()
        composeRule.runOnIdle { assertEquals("3.5", hours) }

        composeRule.onNodeWithContentDescription("Subtract one hour").performClick()
        composeRule.runOnIdle { assertEquals("2.5", hours) }

        composeRule.onNodeWithText("15h preset").performClick()
        composeRule.runOnIdle { assertEquals("15", hours) }

        composeRule.onNodeWithText("30h preset").performClick()
        composeRule.runOnIdle { assertEquals("30", hours) }

        composeRule.onNodeWithText("50h preset").performClick()
        composeRule.runOnIdle { assertEquals("50", hours) }

        composeRule.runOnIdle { hours = "0.5" }
        composeRule.onNodeWithContentDescription("Subtract one hour").performClick()
        composeRule.runOnIdle { assertEquals("0", hours) }

        composeRule.onNodeWithContentDescription("Subtract one hour").performClick()
        composeRule.runOnIdle { assertEquals("0", hours) }

        composeRule.runOnIdle { hours = "" }
        composeRule.onNodeWithContentDescription("Add one hour").performClick()
        composeRule.runOnIdle { assertEquals("1", hours) }
    }

    @Test
    fun disabledRowIgnoresPresetAndStepperClicks() {
        var hours by mutableStateOf("10")
        var changes = 0

        composeRule.setContent {
            CongregationAssistantTheme {
                HoursPresetStepperRow(
                    hours = hours,
                    enabled = false,
                    onHoursChange = {
                        hours = it
                        changes++
                    },
                )
            }
        }

        listOf("15h preset", "30h preset", "50h preset").forEach { label ->
            composeRule.onNodeWithText(label)
                .assertIsNotEnabled()
                .performClick()
        }
        composeRule.onNodeWithContentDescription("Subtract one hour")
            .assertIsNotEnabled()
            .performClick()
        composeRule.onNodeWithContentDescription("Add one hour")
            .assertIsNotEnabled()
            .performClick()

        composeRule.runOnIdle {
            assertEquals("10", hours)
            assertEquals(0, changes)
        }
    }
}

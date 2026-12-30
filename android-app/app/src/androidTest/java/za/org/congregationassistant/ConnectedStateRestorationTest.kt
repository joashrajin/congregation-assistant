package za.org.congregationassistant

import androidx.activity.ComponentActivity
import androidx.compose.foundation.layout.height
import androidx.compose.foundation.lazy.LazyColumn
import androidx.compose.foundation.lazy.LazyListState
import androidx.compose.foundation.lazy.items
import androidx.compose.foundation.lazy.rememberLazyListState
import androidx.compose.material3.Text
import androidx.compose.runtime.MutableState
import androidx.compose.runtime.mutableStateOf
import androidx.compose.runtime.saveable.rememberSaveable
import androidx.compose.ui.Modifier
import androidx.compose.ui.platform.testTag
import androidx.compose.ui.test.junit4.StateRestorationTester
import androidx.compose.ui.test.junit4.v2.createAndroidComposeRule
import androidx.compose.ui.test.onNodeWithTag
import androidx.compose.ui.test.performScrollToIndex
import androidx.compose.ui.unit.dp
import androidx.test.ext.junit.runners.AndroidJUnit4
import org.junit.Assert.assertEquals
import org.junit.Rule
import org.junit.Test
import org.junit.runner.RunWith

@RunWith(AndroidJUnit4::class)
class ConnectedStateRestorationTest {
    @get:Rule
    val composeRule = createAndroidComposeRule<ComponentActivity>()

    @Test
    fun restoredWeekAndScrollStateAreClearedWhenAnotherDeviceIsPaired() {
        val restorationTester = StateRestorationTester(composeRule)
        val deviceId = mutableStateOf("device-a")
        var selectedWeek: MutableState<String>? = null
        var listState: LazyListState? = null

        restorationTester.setContent {
            DeviceBoundConnectedContent(deviceId.value) {
                selectedWeek = rememberSaveable {
                    mutableStateOf("default-${deviceId.value}")
                }
                listState = rememberLazyListState()
                LazyColumn(
                    state = requireNotNull(listState),
                    modifier = Modifier.height(100.dp).testTag("device-bound-list"),
                ) {
                    items((0..12).toList()) { index ->
                        Text("Schedule item $index", modifier = Modifier.height(48.dp))
                    }
                }
            }
        }

        composeRule.runOnIdle {
            requireNotNull(selectedWeek).value = "2030-02-04"
        }
        composeRule.onNodeWithTag("device-bound-list").performScrollToIndex(5)
        composeRule.runOnIdle {
            assertEquals(5, requireNotNull(listState).firstVisibleItemIndex)
        }

        restorationTester.emulateSavedInstanceStateRestore()
        composeRule.runOnIdle {
            assertEquals("2030-02-04", requireNotNull(selectedWeek).value)
            assertEquals(5, requireNotNull(listState).firstVisibleItemIndex)
            deviceId.value = "device-b"
        }

        composeRule.waitForIdle()
        composeRule.runOnIdle {
            assertEquals("default-device-b", requireNotNull(selectedWeek).value)
            assertEquals(0, requireNotNull(listState).firstVisibleItemIndex)
        }
    }
}

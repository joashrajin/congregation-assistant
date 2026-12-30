package za.org.congregationassistant.ui.screens

import androidx.activity.ComponentActivity
import androidx.compose.foundation.layout.Box
import androidx.compose.foundation.layout.requiredHeight
import androidx.compose.runtime.Composable
import androidx.compose.runtime.CompositionLocalProvider
import androidx.compose.ui.Modifier
import androidx.compose.ui.platform.LocalDensity
import androidx.compose.ui.platform.LocalUriHandler
import androidx.compose.ui.platform.UriHandler
import androidx.compose.ui.test.SemanticsMatcher
import androidx.compose.ui.test.assertHeightIsAtLeast
import androidx.compose.ui.test.assertIsDisplayed
import androidx.compose.ui.test.hasAnyAncestor
import androidx.compose.ui.test.hasScrollAction
import androidx.compose.ui.test.hasTestTag
import androidx.compose.ui.test.hasText
import androidx.compose.ui.test.isDialog
import androidx.compose.ui.test.junit4.v2.createAndroidComposeRule
import androidx.compose.ui.test.onNodeWithTag
import androidx.compose.ui.test.onNodeWithText
import androidx.compose.ui.test.performClick
import androidx.compose.ui.test.performScrollToNode
import androidx.compose.ui.unit.Density
import androidx.compose.ui.unit.Dp
import androidx.compose.ui.unit.dp
import androidx.test.ext.junit.runners.AndroidJUnit4
import org.junit.Assert.assertEquals
import org.junit.Rule
import org.junit.Test
import org.junit.runner.RunWith
import za.org.congregationassistant.data.DeviceMode
import za.org.congregationassistant.data.PairingDetails
import za.org.congregationassistant.ui.theme.CongregationAssistantTheme
import za.org.congregationassistant.ui.theme.Dimens

/** The app's privacy policy can be read from Settings and before a phone is connected. */
@RunWith(AndroidJUnit4::class)
class PrivacyPolicyButtonTest {
    @get:Rule
    val composeRule = createAndroidComposeRule<ComponentActivity>()

    private val opened = mutableListOf<String>()
    private var hasBrowser = true

    /** Stands in for Android's own handler, which throws the same way when no app can open a page. */
    private val browser = object : UriHandler {
        override fun openUri(uri: String) {
            if (!hasBrowser) throw IllegalArgumentException("Can't open $uri.")
            opened += uri
        }
    }

    @Test
    fun settings_opensThePolicyInTheBrowserAtLargeText() {
        showSettings()

        openPolicy(list = hasScrollAction())

        composeRule.runOnIdle { assertEquals(listOf(PRIVACY_POLICY_URL), opened) }
        composeRule.onNode(isDialog()).assertDoesNotExist()
    }

    @Test
    fun settings_withoutABrowserShowsTheAddress() {
        hasBrowser = false
        showSettings()

        openPolicy(list = hasScrollAction())

        composeRule.onNode(hasText(PRIVACY_POLICY_URL, substring = true) and hasAnyAncestor(isDialog()))
            .assertIsDisplayed()
        composeRule.onNodeWithText("Close").performClick()
        composeRule.onNode(isDialog()).assertDoesNotExist()
        composeRule.runOnIdle { assertEquals(emptyList<String>(), opened) }
    }

    @Test
    fun connectScreen_offersThePolicyBeforeAndAfterAdvancedIsOpened() {
        showConnectScreen(link = null)

        openPolicy()
        composeRule.onNodeWithTag(PAIRING_SCREEN_LIST_TAG)
            .performScrollToNode(hasTestTag(PAIRING_ADVANCED_TAG))
        composeRule.onNodeWithTag(PAIRING_ADVANCED_TAG).performClick()
        composeRule.onNodeWithTag(PAIRING_SCREEN_LIST_TAG)
            .performScrollToNode(hasTestTag(PAIRING_CONNECT_BUTTON_TAG))
        composeRule.onNodeWithTag(PAIRING_CONNECT_BUTTON_TAG).assertIsDisplayed()
        openPolicy()

        composeRule.runOnIdle { assertEquals(listOf(PRIVACY_POLICY_URL, PRIVACY_POLICY_URL), opened) }
    }

    @Test
    fun connectScreen_stillBringsTheWebsiteToCheckIntoViewAboveThePolicy() {
        showConnectScreen(
            PairingDetails("https://example.test/wp-json/clm-mobile/v1", "R".repeat(43), DeviceMode.PARTICIPANT),
            // Too low for the review and what follows it, so the end of the list can't stand in for the review.
            height = 400.dp,
        )

        // The opened link scrolls to its review by itself, though the policy now ends the list.
        composeRule.onNodeWithText("Participant connection").assertIsDisplayed()
        composeRule.onNodeWithText("Connects to example.test").assertIsDisplayed()
        openPolicy()

        composeRule.runOnIdle { assertEquals(listOf(PRIVACY_POLICY_URL), opened) }
    }

    /** [list]: the connect screen's typed fields scroll too, so it is found by its tag. */
    private fun openPolicy(list: SemanticsMatcher = hasTestTag(PAIRING_SCREEN_LIST_TAG)) {
        composeRule.onNode(list).performScrollToNode(hasTestTag(PRIVACY_POLICY_TAG))
        composeRule.onNodeWithTag(PRIVACY_POLICY_TAG)
            .assertIsDisplayed()
            .assertHeightIsAtLeast(Dimens.minTouchTarget)
            .performClick()
    }

    private fun showSettings() = show {
        SettingsScreen(profile = null, loading = false, onRefresh = {}, onDisconnect = {})
    }

    private fun showConnectScreen(link: PairingDetails?, height: Dp? = null) = show {
        Box(if (height == null) Modifier else Modifier.requiredHeight(height)) {
            PairingScreen(
                pairing = false,
                error = null,
                suggestedDeviceName = "Test phone",
                onPair = { _, _, _, _ -> },
                onDismissError = {},
                incomingLink = link,
            )
        }
    }

    /** Double text size, where a button at the end of a list is the hardest to reach. */
    private fun show(content: @Composable () -> Unit) {
        composeRule.setContent {
            CompositionLocalProvider(
                LocalDensity provides Density(LocalDensity.current.density, 2f),
                LocalUriHandler provides browser,
            ) {
                CongregationAssistantTheme(darkTheme = false) { content() }
            }
        }
    }
}

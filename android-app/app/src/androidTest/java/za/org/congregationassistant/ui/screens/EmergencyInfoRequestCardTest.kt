package za.org.congregationassistant.ui.screens

import androidx.compose.foundation.layout.Box
import androidx.compose.foundation.layout.Column
import androidx.compose.foundation.layout.width
import androidx.compose.foundation.rememberScrollState
import androidx.compose.foundation.verticalScroll
import androidx.compose.runtime.CompositionLocalProvider
import androidx.compose.runtime.mutableStateOf
import androidx.compose.ui.Modifier
import androidx.compose.ui.platform.LocalDensity
import androidx.compose.ui.test.assertHeightIsAtLeast
import androidx.compose.ui.test.assertIsDisplayed
import androidx.compose.ui.test.getUnclippedBoundsInRoot
import androidx.compose.ui.test.hasAnyAncestor
import androidx.compose.ui.test.hasClickAction
import androidx.compose.ui.test.hasScrollToNodeAction
import androidx.compose.ui.test.hasTestTag
import androidx.compose.ui.test.hasText
import androidx.compose.ui.test.isHeading
import androidx.compose.ui.test.junit4.v2.createComposeRule
import androidx.compose.ui.test.onNodeWithTag
import androidx.compose.ui.test.onNodeWithText
import androidx.compose.ui.test.performClick
import androidx.compose.ui.test.performScrollTo
import androidx.compose.ui.test.performScrollToNode
import androidx.compose.ui.unit.Density
import androidx.compose.ui.unit.dp
import java.time.LocalDate
import org.junit.Assert.assertEquals
import org.junit.Assert.assertTrue
import org.junit.Rule
import org.junit.Test
import za.org.congregationassistant.data.EmergencyAddress
import za.org.congregationassistant.data.EmergencyInfoRequest
import za.org.congregationassistant.data.OwnAssignments
import za.org.congregationassistant.data.PublisherEmergencyPayload
import za.org.congregationassistant.data.SelfEmergencyInfo
import za.org.congregationassistant.ui.AdminNeeds
import za.org.congregationassistant.ui.AdminNeedsKnown
import za.org.congregationassistant.ui.SelfEmergencyUiState
import za.org.congregationassistant.ui.theme.CongregationAssistantTheme
import za.org.congregationassistant.ui.theme.Dimens

/** The Overview's card that asks for the family's emergency info, on both kinds of phone, and the record it asks about. */
class EmergencyInfoRequestCardTest {
    @get:Rule
    val composeRule = createComposeRule()

    private val today = LocalDate.of(2030, 1, 9)

    /** As long as WordPress lets it be. */
    private val longMessage = "Please look at your family emergency contact details. ".repeat(12).take(599) + "."
    private val request = EmergencyInfoRequest(2, longMessage, "2030-01-07 08:00:00", "f-1", "Example family", hasRecord = true)

    private val administrator = AdministratorOverview(
        needs = AdminNeeds(needs = emptyList(), known = AdminNeedsKnown.ALL),
        reports = null,
        attendance = null,
        meetings = null,
        scheduleLoaded = true,
        canChoose = { false },
        linked = true,
        actions = AdministratorOverviewActions(),
        today = today,
    )

    @Test
    fun theLongestMessageInTheLargestTextScrollsWithAPublishersOverview() = cardScrollsWithTheOverview(null)

    @Test
    fun theLongestMessageInTheLargestTextScrollsWithAnAdministratorsOverview() = cardScrollsWithTheOverview(administrator)

    /** Every field the form has, filled in, with an address that has more parts than the form. */
    private val record = PublisherEmergencyPayload(
        contactName = "Alex Example",
        contactPhone = "000 000 0001",
        contactEmail = "alex.with.a.long.name@example.org",
        currentAddress = EmergencyAddress("1 Sample Street", "Block C", "Flat 2", "Northville", "Riverton", "East", "0001", "Exampleland"),
        emergencyContactName = "Bea Example",
        emergencyContactRelationship = "Sister",
        emergencyContactPhone = "000 000 0002",
        emergencyContactEmail = "bea.with.a.long.name@example.org",
        emergencyAddress = EmergencyAddress(line1 = "5 Test Road", city = "Riverton", country = "Exampleland"),
        additionalNotes = "Alex is allergic to nuts.\nThe key is with Bea.",
    )

    /** A label and its value are read as one. */
    private fun detail(label: String, value: String) = composeRule.onNode(hasText(label) and hasText(value))

    @Test
    fun everyDetailOfTheRecordStandsAboveStillUpToDate() {
        val shown = mutableStateOf(record)
        composeRule.setContent {
            CongregationAssistantTheme(darkTheme = false) {
                SelfEmergencyDialog(
                    state = SelfEmergencyUiState(
                        info = SelfEmergencyInfo("f-1", "Example family", hasFamily = true, canEdit = true, hasRecord = true, payload = shown.value, updatedAt = "2029-06-30 10:00:00"),
                        loading = false,
                    ),
                    onRefresh = {},
                    onSave = {},
                    onDismissMessage = {},
                    onDismiss = {},
                    showConfirmUpToDate = true,
                )
            }
        }
        fun assertAboveTheButton(details: List<Pair<String, String>>) {
            val button = composeRule.onNodeWithTag(SELF_EMERGENCY_CONFIRM_TAG).getUnclippedBoundsInRoot()
            details.forEach { (label, value) ->
                val above = detail(label, value).getUnclippedBoundsInRoot()
                assertTrue(label, above.bottom <= button.top)
            }
            details.forEach { (label, value) -> detail(label, value).performScrollTo().assertIsDisplayed() }
            composeRule.onNodeWithTag(SELF_EMERGENCY_CONFIRM_TAG).performScrollTo().assertIsDisplayed()
        }
        assertAboveTheButton(
            listOf(
                "Contact name" to "Alex Example",
                "Contact phone" to "000 000 0001",
                "Contact email" to "alex.with.a.long.name@example.org",
                "Current address" to "Flat 2, 1 Sample Street, Block C, Northville, Riverton, East, 0001, Exampleland",
                "Emergency contact name" to "Bea Example",
                "Relationship" to "Sister",
                "Emergency contact phone" to "000 000 0002",
                "Emergency contact email" to "bea.with.a.long.name@example.org",
                "Emergency contact address" to "5 Test Road, Riverton, Exampleland",
                "Additional notes" to "Alex is allergic to nuts.\nThe key is with Bea.",
            ),
        )

        // Only notes, an address of the emergency contact and a number without a name.
        composeRule.runOnIdle {
            shown.value = PublisherEmergencyPayload(
                contactPhone = "000 000 0001",
                emergencyAddress = EmergencyAddress(line1 = "5 Test Road"),
                additionalNotes = "Ring the bell twice.",
            )
        }
        assertAboveTheButton(
            listOf(
                "Contact phone" to "000 000 0001",
                "Emergency contact address" to "5 Test Road",
                "Additional notes" to "Ring the bell twice.",
            ),
        )
        composeRule.onNodeWithText("Contact name").assertDoesNotExist()
    }

    @Test
    fun theDetailsHaveTheWholeWidthInTheLargestText() {
        // Not in its dialog: a dialog has the phone's own text size, whatever a test sets.
        composeRule.setContent {
            CompositionLocalProvider(LocalDensity provides Density(LocalDensity.current.density, 2f)) {
                CongregationAssistantTheme(darkTheme = false) {
                    // In a Box, as the activity stretches what it holds to the whole screen.
                    Box { Column(Modifier.width(240.dp).verticalScroll(rememberScrollState())) { SelfEmergencyDetails(record) } }
                }
            }
        }
        selfEmergencyDetails(record).forEach { (label, value) ->
            detail(label, value).performScrollTo().assertIsDisplayed()
            val name = composeRule.onNode(hasText(label), useUnmergedTree = true).getUnclippedBoundsInRoot()
            val text = composeRule.onNode(hasText(value), useUnmergedTree = true).getUnclippedBoundsInRoot()
            assertTrue(label, name.bottom <= text.top)
            assertEquals(label, name.left, text.left)
            assertTrue(label, text.right < 241.dp)
        }
    }

    private fun cardScrollsWithTheOverview(administrator: AdministratorOverview?) {
        val asked = mutableStateOf<EmergencyInfoRequest?>(request)
        var opened = 0
        composeRule.setContent {
            CompositionLocalProvider(LocalDensity provides Density(LocalDensity.current.density, 2f)) {
                CongregationAssistantTheme(darkTheme = false) {
                    AssignmentsScreen(
                        assignments = OwnAssignments(
                            from = "2030-01-07",
                            to = "2030-04-14",
                            assignments = emptyList(),
                            supportAssignments = emptyList(),
                            serviceAssignments = emptyList(),
                            publicTalkAssignments = emptyList(),
                        ),
                        loading = false,
                        schedule = null,
                        siteToday = today,
                        administrator = administrator,
                        emergencyRequest = asked.value,
                        onOpenEmergencyInfo = { opened += 1 },
                    )
                }
            }
        }

        // An item of the Overview's one list: its button can be reached however tall the card is.
        val list = composeRule.onNode(hasScrollToNodeAction())
        list.performScrollToNode(hasTestTag(EMERGENCY_REQUEST_CARD_TAG))
        composeRule.onNode(hasText("Review family emergency info") and isHeading()).assertExists()
        composeRule.onNode(hasText(longMessage) and hasAnyAncestor(hasTestTag(EMERGENCY_REQUEST_CARD_TAG))).assertExists()
        composeRule.onNodeWithTag(EMERGENCY_REQUEST_OPEN_TAG)
            .performScrollTo()
            .assertIsDisplayed()
            .assertHeightIsAtLeast(Dimens.minTouchTarget)
            .performClick()
        composeRule.runOnIdle { assertEquals(1, opened) }
        composeRule.onNodeWithText("Family: Example family").assertExists()

        // No record yet: the same card asks for one.
        composeRule.runOnIdle { asked.value = request.copy(message = "Please fill it in.", hasRecord = false) }
        list.performScrollToNode(hasTestTag(EMERGENCY_REQUEST_CARD_TAG))
        composeRule.onNode(hasText("Enter emergency info") and hasClickAction()).performScrollTo().assertIsDisplayed()

        // Answered: it goes at once.
        composeRule.runOnIdle { asked.value = null }
        composeRule.onNodeWithTag(EMERGENCY_REQUEST_CARD_TAG).assertDoesNotExist()
    }
}

package za.org.congregationassistant.ui.screens

import androidx.activity.ComponentActivity
import androidx.compose.runtime.getValue
import androidx.compose.runtime.mutableStateOf
import androidx.compose.runtime.setValue
import androidx.compose.ui.test.assertCountEquals
import androidx.compose.ui.test.assertIsDisplayed
import androidx.compose.ui.test.assertIsNotSelected
import androidx.compose.ui.test.assertIsSelected
import androidx.compose.ui.test.hasClickAction
import androidx.compose.ui.test.hasScrollAction
import androidx.compose.ui.test.hasText
import androidx.compose.ui.test.junit4.StateRestorationTester
import androidx.compose.ui.test.junit4.v2.createAndroidComposeRule
import androidx.compose.ui.test.onAllNodesWithTag
import androidx.compose.ui.test.onAllNodesWithText
import androidx.compose.ui.test.onNodeWithText
import androidx.compose.ui.test.performClick
import androidx.compose.ui.test.performScrollToNode
import androidx.test.ext.junit.runners.AndroidJUnit4
import org.junit.Rule
import org.junit.Test
import org.junit.runner.RunWith
import za.org.congregationassistant.data.TerritoryAccessMode
import za.org.congregationassistant.data.TerritoryCardDetail
import za.org.congregationassistant.data.TerritoryCardSummary
import za.org.congregationassistant.data.TerritoryPortfolio
import za.org.congregationassistant.data.TerritoryRequest
import za.org.congregationassistant.ui.TerritoryDetailUiState
import za.org.congregationassistant.ui.theme.CongregationAssistantTheme

/** The type of a card in Territories: said only when it is not house-to-house. */
@RunWith(AndroidJUnit4::class)
class TerritoryTypesScreenTest {
    @get:Rule
    val composeRule = createAndroidComposeRule<ComponentActivity>()

    private fun card(number: Int, locality: String, type: String) = TerritoryCardSummary(
        territoryId = "terr-$number",
        number = number,
        locality = locality,
        allocationType = "service_group",
        allocationPurpose = "field_service",
        responsibleLabel = "Group 1",
        assignedDate = null,
        estimatedCompletionDate = null,
        hasPreview = false,
        territoryType = type,
    )

    private fun portfolio(cards: List<TerritoryCardSummary>) = TerritoryPortfolio(
        contractVersion = 1,
        congregationName = "Riverside Congregation",
        accessMode = TerritoryAccessMode.ALL,
        cards = cards,
    )

    private val mixed = portfolio(
        listOf(
            card(1, "Hollybank", "house_to_house"),
            card(2, "Station Road", "business"),
            card(3, "Knoll", "house_to_house"),
        ),
    )

    private val business = TerritoryCardDetail(
        territoryId = "terr-2",
        number = 2,
        locality = "Station Road",
        allocationType = "service_group",
        allocationPurpose = "field_service",
        responsibleLabel = "Group 1",
        assignedDate = null,
        estimatedCompletionDate = null,
        mapCard = null,
        highlightedRoads = emptyList(),
        territoryType = "business",
    )

    private fun chip(label: String) = composeRule.onNode(hasText(label) and hasClickAction())

    private fun scrollTo(text: String) {
        composeRule.onNode(hasScrollAction()).performScrollToNode(hasText(text))
    }

    @Test
    fun mixedList_showsOneTypeAtATimeAndKeepsItAcrossACardAndARecreation() {
        var detail by mutableStateOf<TerritoryDetailUiState?>(null)
        var shown by mutableStateOf(mixed)
        val restoration = StateRestorationTester(composeRule)
        restoration.setContent {
            CongregationAssistantTheme(darkTheme = false) {
                TerritoriesScreen(
                    portfolio = shown,
                    detailState = detail,
                    loading = false,
                    onRefresh = {},
                    onOpenCard = { detail = TerritoryDetailUiState(it, detail = business, loading = false) },
                    onCloseCard = { detail = null },
                    canSaveOffline = false,
                )
            }
        }

        chip("All 3").assertIsSelected()
        chip("House-to-house 2").assertIsNotSelected()
        chip("Business 1").performClick()
        chip("Business 1").assertIsSelected()
        composeRule.onNodeWithText("#2 · Station Road").assertIsDisplayed()
        composeRule.onAllNodesWithText("#1 · Hollybank").assertCountEquals(0)
        composeRule.onAllNodesWithText("#3 · Knoll").assertCountEquals(0)

        // The card says its type, and Back keeps what was chosen, also after a recreation.
        composeRule.onNode(hasText("#2 · Station Road") and hasClickAction()).performClick()
        scrollTo("Type:")
        composeRule.onNodeWithText("Type:").assertIsDisplayed()
        composeRule.runOnIdle { detail = null }
        restoration.emulateSavedInstanceStateRestore()
        chip("Business 1").assertIsSelected()
        composeRule.onAllNodesWithText("#1 · Hollybank").assertCountEquals(0)

        // Once no card has that type any more, every card shows again.
        composeRule.runOnIdle { shown = portfolio(mixed.cards.map { it.copy(territoryType = "house_to_house") }) }
        composeRule.onAllNodesWithTag(TERRITORY_TYPE_FILTER_TAG).assertCountEquals(0)
        composeRule.onNodeWithText("#1 · Hollybank").assertIsDisplayed()
    }

    @Test
    fun listOfOneType_hasNoFilterAndSaysNothingAboutHouseToHouse() {
        composeRule.setContent {
            CongregationAssistantTheme(darkTheme = false) {
                TerritoriesScreen(
                    portfolio = portfolio(listOf(card(1, "Hollybank", "house_to_house"), card(3, "Knoll", "house_to_house"))),
                    detailState = null,
                    loading = false,
                    onRefresh = {},
                    onOpenCard = {},
                    onCloseCard = {},
                    canSaveOffline = false,
                )
            }
        }

        composeRule.onNodeWithText("#1 · Hollybank").assertIsDisplayed()
        composeRule.onAllNodesWithTag(TERRITORY_TYPE_FILTER_TAG).assertCountEquals(0)
        composeRule.onAllNodesWithText("House-to-house", substring = true).assertCountEquals(0)
    }

    @Test
    fun approveDialog_saysWhichFreeCardIsNotHouseToHouse() {
        composeRule.setContent {
            CongregationAssistantTheme(darkTheme = true) {
                TerritoryApproveDialog(
                    request = TerritoryRequest(
                        id = "req-1",
                        territoryId = null,
                        territoryNumber = null,
                        territoryLocality = null,
                        groupId = 1,
                        status = "open",
                        note = null,
                        createdAt = "2030-01-01 08:00:00",
                        updatedAt = "2030-01-01 08:00:00",
                        resolvedAt = null,
                    ),
                    actionSaving = false,
                    onDismiss = {},
                    onConfirm = { _, _, _, _ -> },
                    freeCards = mixed.cards,
                    today = "2030-01-02",
                )
            }
        }

        scrollTo("Territory 1 · Hollybank")
        composeRule.onNodeWithText("Territory 1 · Hollybank").assertIsDisplayed()
        scrollTo("Territory 2 · Station Road · Business")
        composeRule.onNodeWithText("Territory 2 · Station Road · Business").assertIsDisplayed()
    }
}

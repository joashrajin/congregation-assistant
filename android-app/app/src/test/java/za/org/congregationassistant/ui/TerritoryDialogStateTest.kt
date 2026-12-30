package za.org.congregationassistant.ui

import java.nio.file.Files
import java.nio.file.Path
import org.json.JSONObject
import org.junit.Assert.assertEquals
import org.junit.Assert.assertFalse
import org.junit.Assert.assertNull
import org.junit.Assert.assertTrue
import org.junit.Test
import za.org.congregationassistant.data.DeviceMode
import za.org.congregationassistant.data.JsonCodec
import za.org.congregationassistant.data.PersonalTerritoriesState
import za.org.congregationassistant.data.PersonalTerritoryCard
import za.org.congregationassistant.data.TerritoryAccessMode
import za.org.congregationassistant.data.TerritoryCardHolder
import za.org.congregationassistant.data.TerritoryCardSummary
import za.org.congregationassistant.data.TerritoryGroup
import za.org.congregationassistant.data.TerritoryPortfolio
import za.org.congregationassistant.data.TerritoryRequest
import za.org.congregationassistant.data.TerritoryServantState

/**
 * Unit tests for hoisted territory write dialog lifecycle, validation across background refreshes,
 * scope/permission loss, and detail navigation.
 */
class TerritoryDialogStateTest {
    private val fixture = JSONObject(Files.readString(findRepositoryFile("contracts/fixtures/mobile-territory-servant-v1.json")))
    private val servant: TerritoryServantState =
        requireNotNull(JsonCodec.territoryServant(fixture.getJSONObject("servant").toString()))

    private val coordinatorScopes = listOf(
        SCHEDULE_READ_SCOPE,
        ASSIGNMENTS_SELF_SCOPE,
        TERRITORY_CARDS_READ_SCOPE,
        TERRITORY_REQUEST_SCOPE,
        TERRITORY_COMPLETE_SCOPE,
        TERRITORY_MANAGE_SCOPE,
    )

    private val personalCard = PersonalTerritoryCard(
        assignmentId = "asgn-1",
        territoryId = "terr-1",
        number = 1,
        locality = "Hollybank",
        groupId = 1,
        groupLabel = "Group 1",
        allocationPurpose = "personal",
        dateAssigned = "2029-12-01",
        dueDate = "2030-03-01",
        daysOut = 31,
        isDueSoon = false,
        isOverdue = false,
        hasPreview = false,
    )

    private val personalState = PersonalTerritoriesState(
        today = "2030-01-01",
        groupId = 1,
        cards = listOf(personalCard),
        requests = emptyList(),
    )

    private val portfolio = TerritoryPortfolio(
        contractVersion = 1,
        congregationName = "Example",
        accessMode = TerritoryAccessMode.ALLOCATED,
        groups = listOf(TerritoryGroup(1, "Group 1")),
        cards = listOf(
            TerritoryCardSummary(
                territoryId = "terr-1",
                number = 1,
                locality = "Hollybank",
                allocationType = "group",
                allocationPurpose = "general",
                responsibleLabel = "Group 1",
                assignedDate = "2029-11-02",
                estimatedCompletionDate = null,
                hasPreview = false,
            ),
        ),
    )

    private val openRequest = TerritoryRequest(
        id = "req-1",
        territoryId = null,
        territoryNumber = null,
        territoryLocality = null,
        groupId = 2,
        status = "open",
        note = "Saturday morning",
        createdAt = "2029-12-30 10:00:00",
        updatedAt = "2029-12-30 10:00:00",
        resolvedAt = null,
    )

    @Test
    fun `detail dialogs are distinguished from list-level dialogs`() {
        assertTrue(TerritoryDialog.CompleteCard("terr-1").isDetailDialog())
        assertTrue(TerritoryDialog.ReturnPersonalCard("terr-1").isDetailDialog())
        assertTrue(TerritoryDialog.GiveOutCard("terr-3").isDetailDialog())
        assertTrue(TerritoryDialog.MarkReturnedCard("terr-1").isDetailDialog())

        assertFalse(TerritoryDialog.RequestCard.isDetailDialog())
        assertFalse(TerritoryDialog.RequestPersonal.isDetailDialog())
        assertFalse(TerritoryDialog.ApproveRequest("req-1").isDetailDialog())
        assertFalse(TerritoryDialog.DeclineRequest("req-1").isDetailDialog())
    }

    @Test
    fun `signing out clears any open territory dialog`() {
        val state = AppUiState(
            session = AppSession("device-1", DeviceMode.ADMIN, coordinatorScopes),
            territories = portfolio,
            territoryDialog = TerritoryDialogUiState(
                dialog = TerritoryDialog.RequestCard,
                saving = false,
                error = "Connection lost",
            ),
        )
        assertNull(state.withoutConnectedData().territoryDialog)
    }

    @Test
    fun `leaving card detail closes detail dialogs but preserves list dialogs`() {
        val detailDialogs = listOf(
            TerritoryDialog.CompleteCard("terr-1"),
            TerritoryDialog.ReturnPersonalCard("terr-1"),
            TerritoryDialog.GiveOutCard("terr-3"),
            TerritoryDialog.MarkReturnedCard("terr-1"),
        )
        detailDialogs.forEach { dialog ->
            val state = AppUiState(
                territoryDetail = TerritoryDetailUiState("terr-1", loading = false),
                territoryDialog = TerritoryDialogUiState(dialog),
            )
            assertNull(dialog.toString(), state.withoutTerritoryDetail().territoryDialog)
        }

        val listDialogs = listOf(
            TerritoryDialog.RequestCard,
            TerritoryDialog.RequestPersonal,
            TerritoryDialog.ApproveRequest("req-1"),
            TerritoryDialog.DeclineRequest("req-1"),
        )
        listDialogs.forEach { dialog ->
            val state = AppUiState(
                territoryDetail = TerritoryDetailUiState("terr-1", loading = false),
                territoryDialog = TerritoryDialogUiState(dialog),
            )
            assertEquals(dialog.toString(), dialog, state.withoutTerritoryDetail().territoryDialog?.dialog)
        }
    }

    @Test
    fun `request dialogs stay open across background card list refreshes until permission is lost`() {
        val requestState = AppUiState(
            session = AppSession("device-1", DeviceMode.ADMIN, coordinatorScopes),
            territories = portfolio,
            territoryDialog = TerritoryDialogUiState(TerritoryDialog.RequestCard, error = "Offline"),
        )
        val refreshedPortfolio = portfolio.copy(
            cards = portfolio.cards + portfolio.cards.first().copy(territoryId = "terr-2", number = 2, locality = "Westbrook"),
        )
        val afterPortfolioRefresh = requestState.copy(territories = refreshedPortfolio).withValidatedTerritoryDialog()
        assertEquals(TerritoryDialog.RequestCard, afterPortfolioRefresh.territoryDialog?.dialog)
        assertEquals("Offline", afterPortfolioRefresh.territoryDialog?.error)

        // Losing TERRITORY_REQUEST_SCOPE closes the dialog.
        val withoutScope = requestState.copy(
            session = AppSession("device-1", DeviceMode.ADMIN, listOf(TERRITORY_CARDS_READ_SCOPE)),
        ).withValidatedTerritoryDialog()
        assertNull(withoutScope.territoryDialog)

        val personalRequestState = AppUiState(
            session = AppSession("device-1", DeviceMode.PARTICIPANT, listOf(SCHEDULE_READ_SCOPE)),
            personalTerritories = personalState,
            territoryDialog = TerritoryDialogUiState(TerritoryDialog.RequestPersonal),
        )
        val refreshedPersonal = personalState.copy(cards = emptyList())
        val afterPersonalRefresh = personalRequestState.copy(personalTerritories = refreshedPersonal).withValidatedTerritoryDialog()
        assertEquals(TerritoryDialog.RequestPersonal, afterPersonalRefresh.territoryDialog?.dialog)

        // Losing personal territory access closes the dialog.
        val withoutPersonal = personalRequestState.copy(personalTerritories = null).withValidatedTerritoryDialog()
        assertNull(withoutPersonal.territoryDialog)
    }

    @Test
    fun `detail dialogs close when card changes, disappears, or servant state changes`() {
        val completeOpen = AppUiState(
            session = AppSession("device-1", DeviceMode.ADMIN, coordinatorScopes),
            territoryDetail = TerritoryDetailUiState("terr-1", loading = false),
            territoryDialog = TerritoryDialogUiState(TerritoryDialog.CompleteCard("terr-1")),
        )
        assertEquals(TerritoryDialog.CompleteCard("terr-1"), completeOpen.withValidatedTerritoryDialog().territoryDialog?.dialog)
        assertNull(completeOpen.copy(territoryDetail = TerritoryDetailUiState("terr-2", loading = false)).withValidatedTerritoryDialog().territoryDialog)
        assertNull(completeOpen.copy(session = AppSession("device-1", DeviceMode.ADMIN, listOf(TERRITORY_CARDS_READ_SCOPE))).withValidatedTerritoryDialog().territoryDialog)

        val returnPersonalOpen = AppUiState(
            personalTerritories = personalState,
            territoryDetail = TerritoryDetailUiState("terr-1", loading = false),
            territoryDialog = TerritoryDialogUiState(TerritoryDialog.ReturnPersonalCard("terr-1")),
        )
        assertEquals(TerritoryDialog.ReturnPersonalCard("terr-1"), returnPersonalOpen.withValidatedTerritoryDialog().territoryDialog?.dialog)
        assertNull(returnPersonalOpen.copy(personalTerritories = personalState.copy(cards = emptyList())).withValidatedTerritoryDialog().territoryDialog)

        // Servant GiveOutCard closes when another phone gives the card out.
        val giveOutOpen = AppUiState(
            territoryServant = servant,
            territoryDetail = TerritoryDetailUiState("terr-3", loading = false),
            territoryDialog = TerritoryDialogUiState(TerritoryDialog.GiveOutCard("terr-3")),
        )
        assertEquals(TerritoryDialog.GiveOutCard("terr-3"), giveOutOpen.withValidatedTerritoryDialog().territoryDialog?.dialog)
        val cardNowOut = servant.copy(
            cardStates = servant.cardStates.map { card ->
                if (card.territoryId == "terr-3") {
                    card.copy(issuable = false, holder = TerritoryCardHolder("group", "Group 2", "2030-01-01", false))
                } else {
                    card
                }
            },
        )
        assertNull(giveOutOpen.copy(territoryServant = cardNowOut).withValidatedTerritoryDialog().territoryDialog)

        // Servant MarkReturnedCard closes when another phone returns the card.
        val returnOpen = AppUiState(
            territoryServant = servant,
            territoryDetail = TerritoryDetailUiState("terr-1", loading = false),
            territoryDialog = TerritoryDialogUiState(TerritoryDialog.MarkReturnedCard("terr-1")),
        )
        assertEquals(TerritoryDialog.MarkReturnedCard("terr-1"), returnOpen.withValidatedTerritoryDialog().territoryDialog?.dialog)
        val cardNowReturned = servant.copy(
            cardStates = servant.cardStates.map { card ->
                if (card.territoryId == "terr-1") card.copy(issuable = true, holder = null) else card
            },
        )
        assertNull(returnOpen.copy(territoryServant = cardNowReturned).withValidatedTerritoryDialog().territoryDialog)
    }

    @Test
    fun `approve and decline dialogs close when the request disappears or permissions are lost`() {
        val approveOpen = AppUiState(
            session = AppSession("device-1", DeviceMode.ADMIN, coordinatorScopes),
            territoryRequests = listOf(openRequest),
            territoryDialog = TerritoryDialogUiState(TerritoryDialog.ApproveRequest("req-1")),
        )
        assertEquals(TerritoryDialog.ApproveRequest("req-1"), approveOpen.withValidatedTerritoryDialog().territoryDialog?.dialog)
        assertNull(approveOpen.copy(territoryRequests = emptyList()).withValidatedTerritoryDialog().territoryDialog)
        assertNull(approveOpen.copy(session = AppSession("device-1", DeviceMode.ADMIN, listOf(TERRITORY_CARDS_READ_SCOPE))).withValidatedTerritoryDialog().territoryDialog)

        // Territory servant without TERRITORY_MANAGE_SCOPE can still keep Approve/Decline open for servant requests.
        val servantDeclineOpen = AppUiState(
            session = AppSession("device-1", DeviceMode.PARTICIPANT, listOf(SCHEDULE_READ_SCOPE)),
            territoryServant = servant,
            territoryDialog = TerritoryDialogUiState(TerritoryDialog.DeclineRequest("req-1")),
        )
        assertEquals(TerritoryDialog.DeclineRequest("req-1"), servantDeclineOpen.withValidatedTerritoryDialog().territoryDialog?.dialog)
        assertNull(servantDeclineOpen.copy(territoryServant = null).withValidatedTerritoryDialog().territoryDialog)
    }

    /** Every territory dialog, open on a phone that shows Territories. */
    private val dialogsOnTerritories: List<AppUiState> = listOf(
        TerritoryDialog.RequestPersonal,
        TerritoryDialog.RequestCard,
        TerritoryDialog.ApproveRequest("req-1"),
        TerritoryDialog.DeclineRequest("req-1"),
        TerritoryDialog.CompleteCard("terr-1"),
        TerritoryDialog.ReturnPersonalCard("terr-1"),
        TerritoryDialog.GiveOutCard("terr-3"),
        TerritoryDialog.MarkReturnedCard("terr-1"),
    ).map { dialog ->
        AppUiState(
            session = AppSession("device-1", DeviceMode.ADMIN, coordinatorScopes),
            tab = AppTab.TERRITORIES,
            territoryDialog = TerritoryDialogUiState(dialog, error = "Offline"),
        )
    }

    @Test
    fun `a territory dialog closes on every other tab`() {
        // Whichever way the tab changes: chosen, opened by a notification, or no longer available.
        dialogsOnTerritories.forEach { shown ->
            (AppTab.entries - AppTab.TERRITORIES).forEach { tab ->
                val left = shown.copy(tab = tab).withoutHiddenTerritoryDialog()
                assertNull("${shown.territoryDialog?.dialog} on $tab", left.territoryDialog)
                // The notification question and the one-time prompts no longer wait for it.
                assertFalse(left.appDialogOpen())
                assertNull(left.copy(tab = AppTab.TERRITORIES).withoutHiddenTerritoryDialog().territoryDialog)
            }
        }
    }

    @Test
    fun `a territory dialog closes when the Inbox takes the place of Territories`() {
        dialogsOnTerritories.forEach { shown ->
            val inbox = shown.copy(inboxOpen = true).withoutHiddenTerritoryDialog()
            assertNull(shown.territoryDialog?.dialog.toString(), inbox.territoryDialog)
            assertFalse(inbox.appDialogOpen())
            assertNull(inbox.copy(inboxOpen = false).withoutHiddenTerritoryDialog().territoryDialog)
        }
    }

    @Test
    fun `a territory dialog closes when More takes the place of Territories`() {
        dialogsOnTerritories.forEach { shown ->
            val more = shown.copy(moreOpen = true).withoutHiddenTerritoryDialog()
            assertNull(shown.territoryDialog?.dialog.toString(), more.territoryDialog)
            assertFalse(more.appDialogOpen())
            assertNull(more.copy(moreOpen = false).withoutHiddenTerritoryDialog().territoryDialog)
        }
    }

    @Test
    fun `a territory dialog stays while Territories is on screen`() {
        dialogsOnTerritories.forEach { shown ->
            assertEquals(shown, shown.withoutHiddenTerritoryDialog())
            // A refresh, a save under way and the card requests an Inbox item opens are all Territories.
            listOf(
                shown.copy(loading = true),
                shown.copy(territoryActionSaving = true, territoryDialog = shown.territoryDialog?.copy(saving = true)),
                shown.copy(cardRequests = CardRequestsRead.LOADING),
                // The app shows no Inbox on a phone without an Overview, whatever was open before.
                shown.copy(
                    session = AppSession("device-1", DeviceMode.ADMIN, coordinatorScopes - ASSIGNMENTS_SELF_SCOPE),
                    inboxOpen = true,
                ),
            ).forEach { assertEquals(it, it.withoutHiddenTerritoryDialog()) }
        }
    }

    @Test
    fun `a save that fails after Territories was left shows as a normal error`() {
        dialogsOnTerritories.forEach { shown ->
            val saving = shown.copy(
                territoryActionSaving = true,
                territoryDialog = shown.territoryDialog?.copy(saving = true, error = null),
            )
            listOf(saving.copy(tab = AppTab.SETTINGS), saving.copy(inboxOpen = true)).forEach { next ->
                val left = next.withoutHiddenTerritoryDialog()
                // The save goes on, and no second one starts beside it.
                assertTrue(left.territoryActionSaving)
                val failed = left.withFailedTerritoryWrite("No connection").withoutHiddenTerritoryDialog()
                assertEquals("No connection", failed.error)
                assertNull(failed.territoryDialog)
                assertFalse(failed.territoryActionSaving)
            }

            val stayed = saving.withoutHiddenTerritoryDialog().withFailedTerritoryWrite("No connection")
            assertNull(stayed.error)
            assertEquals(shown.territoryDialog?.copy(error = "No connection"), stayed.territoryDialog)
            assertFalse(stayed.territoryActionSaving)
        }
    }

    @Test
    fun `every change of what the app shows closes a territory dialog out of sight`() {
        val source = Files.readString(
            findRepositoryFile("android-app/app/src/main/java/za/org/congregationassistant/ui/AppViewModel.kt"),
        )
        val setter = source.substringAfter("    var state: AppUiState\n", "").substringBefore("\n        }\n")
        assertTrue(
            "AppViewModel.state must close a hidden territory dialog on every write",
            setter.contains("private set(value) {\n            shownState = value.withoutHiddenTerritoryDialog()"),
        )
        // Nothing writes past that setter.
        assertEquals(1, Regex("""\bshownState = """).findAll(source).count())
    }

    @Test
    fun `an administrator's late answer about a territory is dropped before it changes anything`() {
        val write = Files.readString(
            findRepositoryFile("android-app/app/src/main/java/za/org/congregationassistant/ui/AppViewModel.kt"),
        ).substringAfter("private fun <T> territoryAdminWrite(").substringBefore("\n    }\n")
        val late = write.indexOf("if (answerArrivedTooLate(session)) return@launch")
        assertTrue(late > write.indexOf("returnToPairingIfConnectionWasCleared(it)"))
        assertTrue(late in 0 until write.indexOf("onSuccess()\n"))
        assertTrue(late < write.lastIndexOf("failTerritoryWrite("))
    }

    private fun findRepositoryFile(relativePath: String): Path {
        val start = Path.of(System.getProperty("user.dir")).toAbsolutePath()
        return generateSequence(start) { it.parent }
            .map { it.resolve(relativePath) }
            .firstOrNull(Files::isRegularFile)
            ?: error("Could not find repository file: $relativePath")
    }
}

package za.org.congregationassistant.data

import java.io.IOException
import java.nio.file.Files
import java.nio.file.Path
import org.json.JSONObject
import org.junit.Assert.assertEquals
import org.junit.Assert.assertFalse
import org.junit.Assert.assertNull
import org.junit.Assert.assertThrows
import org.junit.Assert.assertTrue
import org.junit.Test
import za.org.congregationassistant.ui.AppSession
import za.org.congregationassistant.ui.AppTab
import za.org.congregationassistant.ui.AppUiState
import za.org.congregationassistant.ui.availableTabs
import za.org.congregationassistant.ui.inboxDestinationTab
import za.org.congregationassistant.ui.TerritoryDetailUiState
import za.org.congregationassistant.ui.keepsOpenTerritoryCard
import za.org.congregationassistant.ui.mayOpenTerritoryCard
import za.org.congregationassistant.ui.personalTerritoriesAfterLoad
import za.org.congregationassistant.ui.PERSONAL_TERRITORY_GONE_NOTICE
import za.org.congregationassistant.ui.personalTerritoryDetailLeft
import za.org.congregationassistant.ui.personalTerritoryRefusalMessage
import za.org.congregationassistant.ui.personalTerritoryRefused
import za.org.congregationassistant.ui.personalTerritoryRequestRefusal
import za.org.congregationassistant.ui.personalTerritoryReturnRefusal

class PersonalTerritoriesTest {

    /** The same answers the plugin's and the web app's tests read. */
    private val fixture = JSONObject(Files.readString(findRepositoryFile("contracts/fixtures/mobile-personal-territories-v1.json")))

    private fun part(name: String): String = fixture.getJSONObject(name).toString()

    @Test
    fun `reads the list WordPress sends, with who asked`() {
        val state = JsonCodec.personalTerritories(part("list"))
        assertEquals("2030-04-10", state.today)
        assertEquals(1, state.groupId)
        val card = state.cards.single()
        assertEquals("terr-1", card.territoryId)
        assertEquals(10, card.number)
        assertEquals("Group 1", card.groupLabel)
        assertEquals("letter_writing", card.territoryType)
        assertEquals(95, card.daysOut)
        assertTrue(card.isDueSoon)
        assertFalse(card.isOverdue)
        val request = state.requests.single()
        assertEquals("p-pub1", request.participantId)
        assertEquals("Sam Publisher", request.requesterName)
    }

    @Test
    fun `reads one card with the same checks as every territory card`() {
        val detail = JsonCodec.territoryCard(part("card"))
        assertEquals("terr-1", detail.territoryId)
        assertEquals("service_group", detail.allocationType)
        assertEquals("letter_writing", detail.territoryType)
    }

    @Test
    fun `reads the answers to returning a card and to asking for one`() {
        assertEquals("2030-04-10", JsonCodec.completedTerritoryAssignment(part("returned")).dateCompleted)
        assertEquals("open", JsonCodec.createdTerritoryRequest(part("requested")).status)
    }

    @Test
    fun `rejects an impossible date on a card`() {
        val list = JSONObject(part("list"))
        list.getJSONArray("cards").getJSONObject(0).put("dateAssigned", "2030-02-30")
        assertThrows(IllegalArgumentException::class.java) { JsonCodec.personalTerritories(list.toString()) }
    }

    @Test
    fun `a failed or unasked load keeps the cards, a refusal takes them away`() {
        val shown = JsonCodec.personalTerritories(part("list"))
        assertEquals(shown, personalTerritoriesAfterLoad(shown, null))
        assertEquals(shown, personalTerritoriesAfterLoad(shown, Result.failure(IOException("offline"))))
        assertNull(personalTerritoriesAfterLoad(shown, Result.failure(ApiException(403, "off", "personal_territories_off"))))
        assertNull(personalTerritoriesAfterLoad(shown, Result.success(null)))
    }

    @Test
    fun `a load that started before a return or request keeps the newer list`() {
        val older = JsonCodec.personalTerritories(part("list"))
        val afterReturn = older.copy(cards = emptyList())
        // The load's answer still has the returned card: it is dropped.
        assertEquals(afterReturn, personalTerritoriesAfterLoad(afterReturn, Result.success(older), changedMeanwhile = true))
        assertEquals(
            afterReturn,
            personalTerritoriesAfterLoad(
                afterReturn,
                Result.failure(ApiException(403, "personal_territories_off", "off")),
                changedMeanwhile = true,
            ),
        )
        // A load that started afterwards is taken as before.
        assertEquals(older, personalTerritoriesAfterLoad(afterReturn, Result.success(older), changedMeanwhile = false))
    }

    @Test
    fun `a refused return or request is told from a failure that says nothing about the list`() {
        for (status in listOf(403, 404, 409)) {
            assertTrue("$status", personalTerritoryRefused(ApiException(status, "not_found", "No")))
        }
        for (status in listOf(400, 401, 422, 429, 500, 503)) {
            assertFalse("$status", personalTerritoryRefused(ApiException(status, "other", "No")))
        }
        assertFalse(personalTerritoryRefused(IOException("offline")))
        assertFalse(personalTerritoryRefused(null))
    }

    @Test
    fun `a refusal says plainly what happened and whether the list was refreshed`() {
        assertEquals(
            "This card is no longer checked out to you.",
            personalTerritoryReturnRefusal(ApiException(404, "not_found", "Territory card not found.")),
        )
        // Anything else keeps WordPress's own words.
        assertNull(personalTerritoryReturnRefusal(ApiException(403, "personal_territories_off", "Off.")))
        // WordPress's REST routes send every code with the clm_ prefix; the contract leaves it out.
        for (code in listOf("request_exists", "clm_request_exists")) {
            assertEquals(
                "A request from you is already waiting for an answer.",
                personalTerritoryRequestRefusal(ApiException(409, code, "You already have an open territory request.")),
            )
        }
        assertNull(personalTerritoryRequestRefusal(ApiException(409, "other", "No")))
        assertNull(personalTerritoryRequestRefusal(ApiException(403, "request_exists", "No")))
        assertEquals(
            "This card is no longer checked out to you. Your territories were refreshed.",
            personalTerritoryRefusalMessage("This card is no longer checked out to you.", refreshed = true),
        )
        assertEquals(
            "This card is no longer checked out to you. " +
                "Your territories could not be refreshed, so pull down to see them as they are now.",
            personalTerritoryRefusalMessage("This card is no longer checked out to you.", refreshed = false),
        )
        assertEquals(
            "That territory card is no longer checked out to you. Your territories were refreshed.",
            PERSONAL_TERRITORY_GONE_NOTICE,
        )
    }

    @Test
    fun `an open card closes only when it was the publisher's own and left the list`() {
        val shown = JsonCodec.personalTerritories(part("list"))
        val openId = shown.cards.first().territoryId
        val without = shown.copy(cards = emptyList())
        assertTrue(personalTerritoryDetailLeft(shown, without, openId))
        assertTrue(personalTerritoryDetailLeft(shown, null, openId))
        assertFalse(personalTerritoryDetailLeft(shown, shown, openId))
        // A group's card open on the same phone is not one of these.
        assertFalse(personalTerritoryDetailLeft(shown, without, "another-card"))
        assertFalse(personalTerritoryDetailLeft(null, without, openId))
        assertFalse(personalTerritoryDetailLeft(shown, without, null))
    }

    @Test
    fun `a publisher's phone opens its own card, without the card scope it never has`() {
        val own = JsonCodec.personalTerritories(part("list"))
        val ownId = own.cards.first().territoryId
        val scopes = listOf("schedule:read", "session:self")
        val phone = AppUiState(
            session = AppSession("device-1", DeviceMode.PARTICIPANT, scopes),
            personalTerritories = own,
        )
        assertTrue(phone.mayOpenTerritoryCard(ownId, scopes))
        // Nobody else's card, and not its own once it is back or own cards are switched off.
        assertFalse(phone.mayOpenTerritoryCard("another-card", scopes))
        assertFalse(phone.copy(personalTerritories = own.copy(cards = emptyList())).mayOpenTerritoryCard(ownId, scopes))
        assertFalse(phone.copy(personalTerritories = null).mayOpenTerritoryCard(ownId, scopes))
    }

    @Test
    fun `a publisher's own card stays open when they come back to the app`() {
        val own = JsonCodec.personalTerritories(part("list"))
        val scopes = listOf("schedule:read", "session:self")
        val open = AppUiState(
            session = AppSession("device-1", DeviceMode.PARTICIPANT, scopes),
            personalTerritories = own,
            territoryDetail = TerritoryDetailUiState(territoryId = own.cards.first().territoryId),
        )
        assertTrue(open.keepsOpenTerritoryCard(scopes))
        // Not a card that is not theirs, nor one of a connection that lost the card scope.
        assertFalse(open.copy(territoryDetail = TerritoryDetailUiState(territoryId = "another-card")).keepsOpenTerritoryCard(scopes))
        assertFalse(open.copy(personalTerritories = null).keepsOpenTerritoryCard(scopes))
        assertFalse(open.copy(territoryDetail = null).keepsOpenTerritoryCard(scopes))
        assertTrue(open.copy(personalTerritories = null).keepsOpenTerritoryCard(scopes + "territories:cards:read"))
    }

    @Test
    fun `an administrator's phone opens its own card without the card scope, and any card with it`() {
        val own = JsonCodec.personalTerritories(part("list"))
        val ownId = own.cards.first().territoryId
        val secretary = listOf("schedule:read", "session:self", "participants:read")
        val secretaryPhone = AppUiState(
            session = AppSession("device-1", DeviceMode.ADMIN, secretary),
            personalTerritories = own,
        )
        assertTrue(secretaryPhone.mayOpenTerritoryCard(ownId, secretary))
        assertFalse(secretaryPhone.mayOpenTerritoryCard("another-card", secretary))

        val withCards = secretary + "territories:cards:read"
        val coordinatorPhone = AppUiState(session = AppSession("device-1", DeviceMode.ADMIN, withCards))
        assertTrue(coordinatorPhone.mayOpenTerritoryCard("another-card", withCards))
        // The scope must still be in the connection as well as in what WordPress last said.
        assertFalse(coordinatorPhone.mayOpenTerritoryCard("another-card", secretary))
    }

    @Test
    fun `ordinary publisher sees Territories tab when personal territories are available`() {
        val tabsWithPersonal = availableTabs(
            scopes = setOf("schedule:read", "assignments:self"),
            hasPersonalTerritories = true,
        )
        assertTrue(AppTab.TERRITORIES in tabsWithPersonal)

        val tabsWithoutPersonal = availableTabs(
            scopes = setOf("schedule:read", "assignments:self"),
            hasPersonalTerritories = false,
        )
        assertFalse(AppTab.TERRITORIES in tabsWithoutPersonal)
    }

    @Test
    fun `territory reminder inbox items route to Territories tab when available`() {
        val tabs = listOf(AppTab.ASSIGNMENTS, AppTab.TERRITORIES, AppTab.SETTINGS)
        assertEquals(
            AppTab.TERRITORIES,
            inboxDestinationTab("assignments", tabs, AppTab.ASSIGNMENTS, kind = "territory_due_soon"),
        )
        assertEquals(
            AppTab.TERRITORIES,
            inboxDestinationTab("assignments", tabs, AppTab.ASSIGNMENTS, kind = "territory_overdue"),
        )
        assertEquals(
            AppTab.TERRITORIES,
            inboxDestinationTab("assignments", tabs, AppTab.ASSIGNMENTS, kind = "territory_holder_left"),
        )
        assertEquals(
            AppTab.ASSIGNMENTS,
            inboxDestinationTab("assignments", listOf(AppTab.ASSIGNMENTS, AppTab.SETTINGS), AppTab.ASSIGNMENTS, kind = "territory_due_soon"),
        )
    }

    @Test
    fun `the servant's publisher list reads under the key WordPress sends`() {
        val servant = JSONObject(
            Files.readString(findRepositoryFile("contracts/fixtures/mobile-territory-servant-v1.json")),
        ).getJSONObject("servant").put("publishers", fixture.getJSONArray("publishers"))
        val state = JsonCodec.territoryServant(servant.toString())
        assertEquals("Sam Publisher", state?.publishers?.single()?.name)
    }

    private fun findRepositoryFile(relativePath: String): Path {
        val start = Path.of(System.getProperty("user.dir")).toAbsolutePath()
        return generateSequence(start) { it.parent }
            .map { it.resolve(relativePath) }
            .firstOrNull(Files::isRegularFile)
            ?: error("Could not find repository file: $relativePath")
    }
}

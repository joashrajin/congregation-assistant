package za.org.congregationassistant.ui

import java.nio.file.Files
import java.nio.file.Path
import java.util.Locale
import org.json.JSONObject
import org.junit.Assert.assertEquals
import org.junit.Assert.assertFalse
import org.junit.Assert.assertNull
import org.junit.Assert.assertSame
import org.junit.Assert.assertTrue
import org.junit.Test
import za.org.congregationassistant.data.ApiException
import za.org.congregationassistant.data.DeviceMode
import za.org.congregationassistant.data.JsonCodec
import za.org.congregationassistant.data.TerritoryCardHolder
import za.org.congregationassistant.data.TerritoryServantCardState
import za.org.congregationassistant.data.TerritoryServantState
import za.org.congregationassistant.ui.screens.freeCardsForRequest
import za.org.congregationassistant.ui.screens.noFreeCardMessage
import za.org.congregationassistant.ui.screens.territoryRequestApprovalBlock
import za.org.congregationassistant.ui.screens.territoryRequestDay
import za.org.congregationassistant.ui.screens.territoryServantCardStatus
import za.org.congregationassistant.ui.screens.territoryServantDateProblem

/**
 * A publisher ticked as territory servant gets Territories on a phone paired as a plain
 * participant: from WordPress's answer, never from a scope. Read from the shared fixture.
 */
class TerritoryServantPolicyTest {
    private val fixture = JSONObject(Files.readString(findRepositoryFile("contracts/fixtures/mobile-territory-servant-v1.json")))
    private val servant: TerritoryServantState =
        requireNotNull(JsonCodec.territoryServant(fixture.getJSONObject("servant").toString()))
    private val participantScopes = listOf(SCHEDULE_READ_SCOPE, ASSIGNMENTS_SELF_SCOPE)
    private val todaysParticipantTabs = listOf(AppTab.ASSIGNMENTS, AppTab.SCHEDULE, AppTab.FIELD_SERVICE, AppTab.SETTINGS)

    @Test
    fun `a participant phone gets Territories only when WordPress says it is a territory servant's`() {
        assertEquals(todaysParticipantTabs, availableTabs(participantScopes))
        assertEquals(todaysParticipantTabs, availableTabs(participantScopes, isTerritoryServant = false))
        assertEquals(
            listOf(AppTab.ASSIGNMENTS, AppTab.SCHEDULE, AppTab.TERRITORIES, AppTab.FIELD_SERVICE, AppTab.SETTINGS),
            availableTabs(participantScopes, isTerritoryServant = true),
        )
        // It still opens on the Overview.
        assertEquals(AppTab.ASSIGNMENTS, defaultTab(participantScopes))

        val participant = AppUiState(session = AppSession("device-1", DeviceMode.PARTICIPANT, participantScopes))
        assertFalse(participant.isTerritoryServant())
        val phoneTabs = todaysParticipantTabs - AppTab.SETTINGS + AppTab.MESSAGES + AppTab.SETTINGS
        assertEquals(phoneTabs, participant.tabsFor(participantScopes))
        val servantPhone = participant.copy(territoryServant = servant)
        assertTrue(servantPhone.isTerritoryServant())
        assertTrue(AppTab.TERRITORIES in servantPhone.tabsFor(participantScopes))
        // "Not a territory servant" from WordPress parses to no tools at all.
        val notServant = participant.copy(territoryServant = JsonCodec.territoryServant(fixture.getJSONObject("notServant").toString()))
        assertEquals(phoneTabs, notServant.tabsFor(participantScopes))
    }

    @Test
    fun `phones that already see territories keep the same tabs with the tick`() {
        val coordinator = listOf(
            SCHEDULE_READ_SCOPE, ASSIGNMENTS_SELF_SCOPE, TERRITORY_CARDS_READ_SCOPE, TERRITORY_REQUEST_SCOPE,
            TERRITORY_COMPLETE_SCOPE, TERRITORY_MANAGE_SCOPE, FIELD_SERVICE_READ_SCOPE,
        )
        assertEquals(availableTabs(coordinator), availableTabs(coordinator, isTerritoryServant = true))
        // A Secretary's phone whose linked publisher is ticked gains Maps in its bar.
        val secretary = listOf(SCHEDULE_READ_SCOPE, FIELD_SERVICE_READ_SCOPE, PARTICIPANTS_READ_SCOPE, EMERGENCY_READ_SCOPE)
        val tabs = availableTabs(secretary, administrator = true, isTerritoryServant = true)
        assertTrue(AppTab.TERRITORIES in tabs)
        assertEquals(AppTab.SETTINGS, tabs.last())
        assertTrue(NavSlot.TERRITORIES in groupedNavigationSlots(tabs))
    }

    @Test
    fun `a participant servant's bar has Maps beside Service and More, whatever else More holds`() {
        val servantTabs = availableTabs(participantScopes, isTerritoryServant = true)
        val slots = groupedNavigationSlots(servantTabs)
        assertEquals(MAX_NAVIGATION_SLOTS, slots.size)
        assertEquals(
            listOf("Overview", "Schedule", "Service", "Maps", "More"),
            slots.map { za.org.congregationassistant.navigationSlotVisibleLabel(it) },
        )
        assertEquals(listOf(AppTab.SETTINGS), NavSlot.MORE.availableTabs(servantTabs))

        val withHallCleaning = availableTabs(participantScopes, canPlanHallDuties = true, isTerritoryServant = true)
        assertEquals(slots, groupedNavigationSlots(withHallCleaning))
        assertEquals(listOf(AppTab.HALL_DUTIES, AppTab.SETTINGS), NavSlot.MORE.availableTabs(withHallCleaning))
    }

    @Test
    fun `a phone without its connected data loses the servant's tools and tab`() {
        val state = AppUiState(
            session = AppSession("device-1", DeviceMode.PARTICIPANT, participantScopes),
            territoryServant = servant,
            territoryRecord = TerritoryRecordUiState(),
            tab = AppTab.TERRITORIES,
        )
        val cleared = state.withoutConnectedData()
        assertNull(cleared.territoryServant)
        assertNull(cleared.territoryRecord)
        assertEquals(AppTab.ASSIGNMENTS, cleared.tab)
    }

    @Test
    fun `the S-13 dialog holds back Android's notification dialog`() {
        assertTrue(AppUiState(territoryRecord = TerritoryRecordUiState()).appDialogOpen())
        assertFalse(AppUiState(territoryServant = servant).appDialogOpen())
    }

    @Test
    fun `WordPress's refusals map to closing the tools, reloading the list, or the usual message`() {
        val errors = fixture.getJSONObject("errors")
        fun failure(name: String): ApiException = errors.getJSONObject(name).let {
            ApiException(it.getInt("status"), it.getString("code"), "Refused")
        }

        assertEquals(TerritoryServantFailure.NOT_SERVANT, territoryServantFailure(failure("notServant")))
        listOf("alreadyOut", "notIssued", "requestNotOpen", "requestGroupMismatch").forEach { name ->
            assertEquals(name, TerritoryServantFailure.CHANGED, territoryServantFailure(failure(name)))
        }
        listOf(
            "cardRequired",
            "recordTooLarge",
            "rateLimited",
            "badAssignmentDate",
            "badCompletionDate",
            "namedOverseer",
            "tooManyRequests",
        ).forEach { name ->
            assertEquals(name, TerritoryServantFailure.OTHER, territoryServantFailure(failure(name)))
        }
        // Every error the fixture lists is sorted above.
        assertEquals(12, errors.length())
        // Only WordPress's own refusal closes the tools, not any 403.
        assertEquals(TerritoryServantFailure.OTHER, territoryServantFailure(ApiException(403, "mobile_scope_forbidden", "No")))
        assertEquals(TerritoryServantFailure.OTHER, territoryServantFailure(java.io.IOException("offline")))

        assertEquals("This phone can no longer manage territories.", TERRITORY_SERVANT_LOST_MESSAGE)
        assertEquals("Something changed, so the list was refreshed.", TERRITORY_SERVANT_CHANGED_NOTICE)
        assertEquals(TERRITORY_RECORD_TOO_LARGE_MESSAGE, territoryRecordFailureMessage(failure("recordTooLarge")))
        assertEquals("Refused", territoryRecordFailureMessage(failure("rateLimited")))
        assertEquals(
            TERRITORY_RECORD_UPDATE_MESSAGE,
            territoryRecordFailureMessage(ApiException(404, "rest_no_route", "No route")),
        )
        assertEquals(
            TERRITORY_RECORD_TIMEOUT_MESSAGE,
            territoryRecordFailureMessage(java.net.SocketTimeoutException("slow")),
        )
        assertNull(territoryRecordFailureMessage(failure("notServant")))
        assertEquals("service year 2030", territoryRecordPeriodLabel(2030))
    }

    @Test
    fun `each card says who has it in plain words`() {
        val english = Locale.ENGLISH
        assertEquals(
            listOf(
                "Out: Group 1 since 2 Nov 2029",
                "Out: circuit overseer Brother Visiting since 15 Dec 2029",
                "Available",
                "Not given out by a group",
            ),
            servant.cardStates.map { territoryServantCardStatus(it, english) },
        )
        fun held(holder: TerritoryCardHolder) = TerritoryServantCardState("terr-9", 1, false, holder)
        assertEquals("Out: you since 1 Jan 2030", territoryServantCardStatus(held(TerritoryCardHolder("overseer", "Brother Named", "2030-01-01", true)), english))
        assertEquals("Out: Brother Named", territoryServantCardStatus(held(TerritoryCardHolder("overseer", "Brother Named", null, false)), english))
        assertEquals("Out: circuit overseer", territoryServantCardStatus(held(TerritoryCardHolder("circuit_overseer", null, null, false)), english))
        assertEquals("Not available to give out", territoryServantCardStatus(TerritoryServantCardState("terr-9", 1, false, null), english))
    }

    @Test
    fun `an open-ended request offers only free cards of its own group`() {
        val openEnded = servant.requests.first { it.id == "req-1" }
        assertEquals(listOf("terr-3"), freeCardsForRequest(servant, openEnded).map { it.territoryId })
        // A request that names its card has nothing to choose.
        assertEquals(emptyList<Any>(), freeCardsForRequest(servant, servant.requests.first { it.id == "req-2" }))
        // Group 1's only card is out, so there is no free card for it.
        assertEquals(emptyList<Any>(), freeCardsForRequest(servant, openEnded.copy(groupId = 1)))
    }

    @Test
    fun `a publisher's own request offers every free card, whatever its group`() {
        // The publisher is in Group 1, whose only card is out; Group 2's card is free.
        val own = servant.requests.first { it.id == "req-1" }
            .copy(groupId = 1, participantId = "p-pub1", requesterName = "Publisher One")
        assertEquals(listOf("terr-3"), freeCardsForRequest(servant, own).map { it.territoryId })
        // The group's own request for the same thing keeps the group rule.
        val groups = own.copy(participantId = null, requesterName = null)
        assertEquals(emptyList<Any>(), freeCardsForRequest(servant, groups))
        assertEquals("No free card for this group. Choose one in WordPress.", noFreeCardMessage(groups))
        // With nothing free, a publisher's request is not said to lack a card "for this group".
        assertEquals("No free card to give out. Choose one in WordPress.", noFreeCardMessage(own))
        // Cards that are out, or that no group gives out, are never offered.
        val issuable = servant.cardStates.filter { it.issuable }.map { it.territoryId }
        assertEquals(issuable, freeCardsForRequest(servant, own).map { it.territoryId })
    }

    @Test
    fun `give-out and return dates are real dates up to today and not before the card went out`() {
        val english = Locale.ENGLISH
        assertNull(territoryServantDateProblem("2030-01-01", servant.today))
        assertNull(territoryServantDateProblem("2029-11-02", servant.today, notBefore = "2029-11-02"))
        assertEquals("Enter the date as YYYY-MM-DD.", territoryServantDateProblem("1/1/2030", servant.today))
        assertEquals("Enter the date as YYYY-MM-DD.", territoryServantDateProblem("2030-02-30", servant.today))
        assertEquals("The date can't be later than today.", territoryServantDateProblem("2030-01-02", servant.today))
        assertEquals(
            "The date can't be before the card went out on 2 Nov 2029.",
            territoryServantDateProblem("2029-11-01", servant.today, notBefore = "2029-11-02", locale = english),
        )
    }

    @Test
    fun `an offline, slow, rate-limited or unreadable load keeps the servant's tab and open card`() {
        val open = AppUiState(
            session = AppSession("device-1", DeviceMode.PARTICIPANT, participantScopes),
            territoryServant = servant,
            territoryDetail = TerritoryDetailUiState("terr-1", loading = false),
            tab = AppTab.TERRITORIES,
        )
        listOf(
            java.io.IOException("offline"),
            java.net.SocketTimeoutException("slow"),
            ApiException(429, "rate_limited", "Too many requests"),
            ApiException(500, "internal_error", "Server error"),
            ApiException(413, "too_many_territory_requests", "Too many requests are open"),
            // Any other 403 is not WordPress saying the tick is gone.
            ApiException(403, "mobile_scope_forbidden", "No"),
            IllegalArgumentException("Invalid territory servant time offset"),
        ).forEach { failure ->
            val kept = territoryServantAfterLoad(open.territoryServant, Result.failure(failure))
            assertSame(failure.toString(), servant, kept)
            // As the participant and administrator loads use it: the tab stays, and so does the card.
            val after = open.copy(territoryServant = kept)
            assertTrue(failure.toString(), after.tab in after.tabsFor(participantScopes))
            assertTrue(failure.toString(), territoryDetailStillAllocated(kept?.portfolio, open.territoryDetail))
        }
        // A phone that never had the tools doesn't gain them from a failure either.
        assertNull(territoryServantAfterLoad(null, Result.failure(java.io.IOException("offline"))))
    }

    @Test
    fun `only WordPress takes the servant's tools away`() {
        val newer = servant.copy(today = "2030-01-02")
        assertSame(newer, territoryServantAfterLoad(servant, Result.success(newer)))
        // Unticked: WordPress answers that this is not a territory servant's phone.
        assertNull(territoryServantAfterLoad(servant, Result.success(null)))
        assertNull(territoryServantAfterLoad(servant, Result.failure(ApiException(403, "territory_servant_required", "No"))))
        // What WordPress really sends: every route family puts "clm_" before the code.
        assertNull(territoryServantAfterLoad(servant, Result.failure(ApiException(403, "clm_territory_servant_required", "No"))))
        assertEquals(
            TerritoryServantFailure.NOT_SERVANT,
            territoryServantFailure(ApiException(403, "clm_territory_servant_required", "No")),
        )
        // An older plugin has no servant route.
        assertNull(territoryServantAfterLoad(servant, Result.failure(ApiException(404, "rest_no_route", "No route"))))
        // A schedule edit's reload doesn't ask again.
        assertSame(servant, territoryServantAfterLoad(servant, null))
        val participantTabs = AppUiState(territoryServant = null).tabsFor(participantScopes)
        assertFalse(AppTab.TERRITORIES in participantTabs)
    }

    @Test
    fun `a load that started before a servant change never puts older servant state back`() {
        val older = servant.copy(cardStates = servant.cardStates.map { it.copy(holder = null, issuable = it.groupId != null) })
        listOf(
            Result.success(older),
            Result.success(null),
            Result.failure(ApiException(403, "territory_servant_required", "No")),
            Result.failure(ApiException(404, "rest_no_route", "No route")),
        ).forEach { result ->
            assertSame(result.toString(), servant, territoryServantAfterLoad(servant, result, changedMeanwhile = true))
        }
        // Tools closed meanwhile (unticked): an older load can't bring them back.
        assertNull(territoryServantAfterLoad(null, Result.success(older), changedMeanwhile = true))
    }

    @Test
    fun `a request that names its card is approved only while that card is free and still its group's`() {
        val openEnded = servant.requests.first { it.id == "req-1" }
        val namesFreeCard = servant.requests.first { it.id == "req-2" }
        assertNull(territoryRequestApprovalBlock(servant, openEnded))
        assertNull(territoryRequestApprovalBlock(servant, namesFreeCard))
        assertEquals(
            "Territory 1 is out. Decline it, or mark the card returned first.",
            territoryRequestApprovalBlock(servant, namesFreeCard.copy(territoryId = "terr-1", territoryNumber = 1, groupId = 1)),
        )
        assertEquals(
            "Territory 3 now belongs to another group. Decline it.",
            territoryRequestApprovalBlock(servant, namesFreeCard.copy(groupId = 1)),
        )
        assertEquals(
            "Territory 4 can't be given out now. Decline it.",
            territoryRequestApprovalBlock(servant, namesFreeCard.copy(territoryId = "terr-4", territoryNumber = null)),
        )
        // A card that left the list (deleted in WordPress, say).
        assertEquals(
            "This card can't be given out now. Decline it.",
            territoryRequestApprovalBlock(servant, namesFreeCard.copy(territoryId = "terr-9", territoryNumber = null)),
        )
    }

    @Test
    fun `request days are the congregation's, from WordPress's UTC times and the site time zone`() {
        assertEquals("Africa/Johannesburg", servant.timeZone)
        val asked = servant.requests.first { it.id == "req-1" }.createdAt
        assertEquals("2029-12-30", territoryRequestDay(asked, servant.timeZone))
        assertEquals("2029-12-31", territoryRequestDay("2029-12-30 23:30:00", "Africa/Johannesburg"))
        assertEquals("2029-12-30", territoryRequestDay("2029-12-30 21:59:59", "Africa/Johannesburg"))
        // Fixed offsets, as wp_timezone_string() gives a site set to "UTC+2" and the like.
        assertEquals("2029-12-31", territoryRequestDay("2029-12-30 23:30:00", "+02:00"))
        assertEquals("2029-12-30", territoryRequestDay("2029-12-31 01:00:00", "-05:00"))
        assertEquals("2029-12-31", territoryRequestDay("2029-12-30 18:30:00", "+05:30"))
        assertEquals("2030-01-01", territoryRequestDay("2029-12-31 10:00:00", "+14:00"))
        assertEquals("2029-12-30", territoryRequestDay("2029-12-31 13:59:59", "-14:00"))
        assertEquals("2029-12-30", territoryRequestDay("2029-12-30 23:30:00", "+00:00"))
        assertEquals("2029-12-30", territoryRequestDay("2029-12-30 23:30:00", "UTC"))
    }

    @Test
    fun `request days follow daylight saving at the time of the request, not today's offset`() {
        // GMT in winter: 23:30 UTC is still the 15th in London.
        assertEquals("2030-01-15", territoryRequestDay("2030-01-15 23:30:00", "Europe/London"))
        // BST in summer: 23:30 UTC is 00:30 on the 16th.
        assertEquals("2030-07-16", territoryRequestDay("2030-07-15 23:30:00", "Europe/London"))
        // 04:30 UTC either side of the 2030 US change (10 March, 07:00 UTC): 23:30 EST the
        // night before, then 00:30 EDT the same day.
        assertEquals("2030-03-09", territoryRequestDay("2030-03-10 04:30:00", "America/New_York"))
        assertEquals("2030-03-11", territoryRequestDay("2030-03-11 04:30:00", "America/New_York"))
    }

    @Test
    fun `request days fall back to the UTC day, never a crash`() {
        // Any other phone has no zone and shows the day as before.
        assertEquals("2029-12-30", territoryRequestDay("2029-12-30 23:30:00", null))
        // A zone this phone's java.time doesn't know.
        assertEquals("2029-12-30", territoryRequestDay("2029-12-30 23:30:00", "Mars/Olympus_Mons"))
        assertEquals("2029-12-30", territoryRequestDay("2029-12-30 23:30:00", ""))
        assertEquals("2029-12-30", territoryRequestDay("2029-12-30 23:30:00", "+99:00"))
        // A time that isn't WordPress's shape keeps its first ten characters.
        assertEquals("2029-12-30", territoryRequestDay("2029-12-30T23:30:00Z", "Africa/Johannesburg"))
        assertEquals("garbled", territoryRequestDay("garbled", "Africa/Johannesburg"))
    }

    private fun findRepositoryFile(relativePath: String): Path {
        val start = Path.of(System.getProperty("user.dir")).toAbsolutePath()
        return generateSequence(start) { it.parent }
            .map { it.resolve(relativePath) }
            .firstOrNull(Files::isRegularFile)
            ?: error("Could not find repository file: $relativePath")
    }
}

package za.org.congregationassistant.ui

import java.nio.file.Files
import org.json.JSONObject
import org.junit.Assert.assertEquals
import org.junit.Assert.assertFalse
import org.junit.Assert.assertNull
import org.junit.Assert.assertSame
import org.junit.Assert.assertTrue
import org.junit.Test
import za.org.congregationassistant.data.DeviceMode
import za.org.congregationassistant.data.DeviceProfile
import za.org.congregationassistant.data.JsonCodec
import za.org.congregationassistant.data.MeetingsContractHarness
import za.org.congregationassistant.data.ParticipantIdentity
import za.org.congregationassistant.data.Schedule
import za.org.congregationassistant.data.TerritoryServantState
import za.org.congregationassistant.ui.screens.cardRequestsMessage

/** Where an Inbox item about a waiting request leads, from what the phone knows when it is tapped. */
class InboxRequestRouteTest {
    private val servant: TerritoryServantState = requireNotNull(
        JsonCodec.territoryServant(
            JSONObject(Files.readString(MeetingsContractHarness.findRepositoryFile("contracts/fixtures/mobile-territory-servant-v1.json")))
                .getJSONObject("servant").toString(),
        ),
    )
    private val publisher = AppUiState(
        session = AppSession("device-1", DeviceMode.PARTICIPANT, listOf(SCHEDULE_READ_SCOPE, ASSIGNMENTS_SELF_SCOPE)),
    )
    private val overseer = AppUiState(
        session = AppSession("device-1", DeviceMode.ADMIN, listOf(SCHEDULE_READ_SCOPE, ASSIGNMENTS_SELF_SCOPE)),
    )
    private val schedule = Schedule("2030-01-01", "2030-01-31", emptyList(), emptyList(), emptyList())

    private fun AppUiState.card(loadRunning: Boolean = false) = inboxRequestRoute(TERRITORY_REQUEST_INBOX_KIND, loadRunning)
    private fun AppUiState.part(loadRunning: Boolean = false, afterLoad: Boolean = false) =
        inboxRequestRoute(PUBLISHER_REQUEST_INBOX_KIND, loadRunning, afterLoad)

    @Test
    fun aCardRequestOpensOnAPhoneThatAnswersThemAndAnyOtherAsksWordPressFirst() {
        // The app was opened from the notification: the first connected load has not answered, so
        // the phone does not know yet that it is a territory servant's.
        val opening = publisher.copy(loading = true, startupLoad = true, inboxOpen = true)
        assertEquals(InboxRequestRoute.ASK, opening.card(loadRunning = true))
        assertEquals(InboxRequestRoute.OPEN, opening.copy(loading = false, startupLoad = false, territoryServant = servant).card())
        // That read failed, or the person was ticked since: the load has ended and the phone still asks.
        assertEquals(InboxRequestRoute.ASK, publisher.card())
        // The person's own cards give Territories, but not the requests.
        assertEquals(InboxRequestRoute.ASK, publisher.copy(tab = AppTab.TERRITORIES).card())
        // An administrator connection that manages territories says so itself.
        val manager = overseer.copy(
            session = overseer.session?.copy(scopes = listOf(SCHEDULE_READ_SCOPE, TERRITORY_CARDS_READ_SCOPE, TERRITORY_MANAGE_SCOPE)),
        )
        assertEquals(InboxRequestRoute.OPEN, manager.card(loadRunning = true))
        assertEquals(InboxRequestRoute.ASK, overseer.card())
        // After a load that failed too, so every tap asks: WordPress says it without the schedule.
        assertEquals(InboxRequestRoute.ASK, publisher.inboxRequestRoute(TERRITORY_REQUEST_INBOX_KIND, loadRunning = false, afterLoad = true))
    }

    @Test
    fun aPublishersRequestWaitsForTheScheduleThatSaysWhetherThisPhoneAnswersIt() {
        val opening = overseer.copy(loading = true, startupLoad = true, inboxOpen = true)
        assertEquals(InboxRequestRoute.ASK, opening.part(loadRunning = true))
        // Also while a saved copy without notices shows.
        assertEquals(InboxRequestRoute.ASK, opening.copy(schedule = schedule, savedScheduleAt = "2030-01-01 08:00:00").part(loadRunning = true))
        assertEquals(InboxRequestRoute.OPEN, opening.copy(schedule = schedule.copy(publisherNotices = emptyList())).part(loadRunning = true))

        val loaded = overseer.copy(schedule = schedule)
        assertEquals(InboxRequestRoute.NOT_HERE, loaded.part())
        assertEquals(InboxRequestRoute.OPEN, loaded.copy(schedule = schedule.copy(publisherNotices = emptyList())).part())

        // A publisher connection never schedules parts, loaded or not.
        assertEquals(InboxRequestRoute.NOT_HERE, publisher.part(loadRunning = true))
        assertEquals(InboxRequestRoute.NOT_HERE, publisher.part())
        assertEquals(
            InboxRequestRoute.NOT_HERE,
            overseer.copy(session = overseer.session?.copy(scopes = listOf(ASSIGNMENTS_SELF_SCOPE))).part(loadRunning = true),
        )
        assertTrue(isRequestInboxKind(PUBLISHER_REQUEST_INBOX_KIND) && isRequestInboxKind(TERRITORY_REQUEST_INBOX_KIND))
        assertFalse(isRequestInboxKind("territory_overdue") || isRequestInboxKind(AUXILIARY_PIONEER_APPLICATION_INBOX_KIND) || isRequestInboxKind(null))
    }

    @Test
    fun aPublishersRequestTappedAfterAFailedLoadStartsTheLoadAgainOnceForEachTap() {
        val saved = "2030-01-01 08:00:00"
        val withNotices = schedule.copy(publisherNotices = emptyList())
        // The first load did not reach the schedule: nothing shows, or a copy saved on the phone,
        // whose notices are from before this request.
        val failed = listOf(
            overseer,
            overseer.copy(schedule = schedule, savedScheduleAt = saved),
            overseer.copy(schedule = withNotices, savedScheduleAt = saved),
            // GET /me answered and the schedule did not: the Coordinator's phone has Requests for
            // the applications, but the page has no notices and would not read them.
            overseer.copy(
                profile = DeviceProfile(
                    deviceId = "device-1",
                    mode = DeviceMode.ADMIN,
                    scopes = listOf(SCHEDULE_READ_SCOPE, ASSIGNMENTS_SELF_SCOPE),
                    participant = ParticipantIdentity("p-1", "Cora Example"),
                    accessExpiresAt = "2030-01-01T09:00:00Z",
                    refreshExpiresAt = "2030-02-01T09:00:00Z",
                    canDecideAuxiliaryPioneer = true,
                ),
            ).also { assertTrue(it.canSeeRequests()) },
        )
        failed.forEach { state ->
            // As that load ends, an item that waited for it is told, which starts nothing.
            assertEquals(InboxRequestRoute.UNKNOWN, state.part(afterLoad = true))
            // Tapped again, or for the first time: the load starts, and the item waits for its end.
            assertEquals(InboxRequestRoute.LOAD, state.part())
            assertEquals(InboxRequestRoute.ASK, state.part(loadRunning = true))
            // Now it reached the schedule.
            assertEquals(
                InboxRequestRoute.OPEN,
                state.copy(schedule = withNotices, savedScheduleAt = null).part(afterLoad = true),
            )
            assertEquals(
                InboxRequestRoute.NOT_HERE,
                state.copy(schedule = schedule, savedScheduleAt = null).part(afterLoad = true),
            )
        }
    }

    @Test
    fun whatTheLastTryCouldNotDoIsNotSaidWhileTheItemWaitsAgainNorOnceTheInboxIsLeft() {
        val request = PendingInboxRequest(PUBLISHER_REQUEST_INBOX_KIND, "item-1", alreadyRead = false)
        val failed = overseer.copy(inboxOpen = true, error = INBOX_REQUEST_UNKNOWN_MESSAGE)
        val waiting = failed.withPendingInboxRequest(request)
        assertEquals(request, waiting.pendingInboxRequest)
        assertEquals(INBOX_REQUEST_OPENING_NOTICE, waiting.notice)
        assertNull(waiting.error)
        assertNull(failed.withoutPendingInboxRequest().error)
        // Any other error stays.
        assertEquals("Other.", failed.copy(error = "Other.").withPendingInboxRequest(request).error)
        assertEquals("Other.", failed.copy(error = "Other.").withoutPendingInboxRequest().error)
    }

    @Test
    fun anItemStopsWaitingWithItsNoteWhenTheInboxIsLeft() {
        val waiting = publisher.copy(
            inboxOpen = true,
            pendingInboxRequest = PendingInboxRequest(TERRITORY_REQUEST_INBOX_KIND, "item-1", alreadyRead = false),
            notice = INBOX_REQUEST_OPENING_NOTICE,
        )
        val left = waiting.withoutPendingInboxRequest()
        assertNull(left.pendingInboxRequest)
        assertNull(left.notice)
        // Any other note stays.
        assertEquals("Marked handled.", waiting.copy(notice = "Marked handled.").withoutPendingInboxRequest().notice)
    }

    @Test
    fun openingCardRequestsClosesTheCardThatWasOpenInTerritories() {
        val picture = byteArrayOf(1, 2, 3)
        val open = publisher.copy(
            territoryServant = servant,
            tab = AppTab.TERRITORIES,
            territoryDetail = TerritoryDetailUiState("terr-1", mapImage = picture, loading = false),
        )
        val requests = open.withCardRequestsOpening()
        // TerritoriesScreen shows the list, and so the requests, only with no card open.
        assertNull(requests.territoryDetail)
        assertEquals(CardRequestsRead.LOADING, requests.cardRequests)
        assertEquals(AppTab.TERRITORIES, requests.tab)
        assertSame(servant, requests.territoryServant)
        assertTrue(picture.all { it == 0.toByte() })
    }

    @Test
    fun cardRequestsSayThatThereAreNoneOnlyOnceWordPressHasAnswered() {
        val none = emptyList<za.org.congregationassistant.data.TerritoryRequest>()
        assertEquals("Loading card requests…", cardRequestsMessage(CardRequestsRead.LOADING, none))
        // An older list shows meanwhile, and does not pass for the latest.
        assertEquals("Loading card requests…", cardRequestsMessage(CardRequestsRead.LOADING, servant.requests))
        assertEquals("No card requests.", cardRequestsMessage(CardRequestsRead.LOADED, none))
        assertNull(cardRequestsMessage(CardRequestsRead.LOADED, servant.requests))
        val failed = "The card requests could not be loaded. Pull down to try again."
        assertEquals(failed, cardRequestsMessage(CardRequestsRead.FAILED, none))
        assertEquals(failed, cardRequestsMessage(CardRequestsRead.FAILED, servant.requests))
        // Opened from the bottom bar, the list speaks for itself, as before.
        assertNull(cardRequestsMessage(null, none))

        // Pulling down settles a failed read when WordPress answers, and leaves one under way to itself.
        assertEquals(CardRequestsRead.LOADED, CardRequestsRead.FAILED.afterLoad(read = true))
        assertEquals(CardRequestsRead.FAILED, CardRequestsRead.FAILED.afterLoad(read = false))
        assertEquals(CardRequestsRead.LOADING, CardRequestsRead.LOADING.afterLoad(read = true))
        assertNull((null as CardRequestsRead?).afterLoad(read = true))
    }
}

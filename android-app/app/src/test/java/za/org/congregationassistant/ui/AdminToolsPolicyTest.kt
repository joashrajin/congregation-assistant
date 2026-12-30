package za.org.congregationassistant.ui

import java.io.IOException
import org.junit.Assert.assertEquals
import org.junit.Assert.assertFalse
import org.junit.Assert.assertNull
import org.junit.Assert.assertTrue
import org.junit.Test
import za.org.congregationassistant.data.ApiException
import za.org.congregationassistant.data.AppConnections
import za.org.congregationassistant.data.ConnectLinkOverview
import za.org.congregationassistant.data.DeviceMode
import za.org.congregationassistant.data.DeviceProfile
import za.org.congregationassistant.data.ParticipantIdentity
import za.org.congregationassistant.data.PublisherRequests

/** The decisions behind More > Requests and More > Connect that don't need a screen. */
class AdminToolsPolicyTest {
    @Test
    fun `an answer is shown only to the connection that asked, while its screen lock is still there`() {
        assertTrue(connectedAnswerStillWanted(askedBy = "device-1", connectedNow = "device-1", accessBlocked = false))
        // The screen lock (or key) went while the request ran: the answer is dropped.
        assertFalse(connectedAnswerStillWanted(askedBy = "device-1", connectedNow = "device-1", accessBlocked = true))
        // Disconnected, or connected again as another device.
        assertFalse(connectedAnswerStillWanted(askedBy = "device-1", connectedNow = null, accessBlocked = false))
        assertFalse(connectedAnswerStillWanted(askedBy = "device-1", connectedNow = "device-2", accessBlocked = false))
    }

    @Test
    fun `a refused disconnect tells this connection's refusal from the account's`() {
        val forbidden = ApiException(403, "clm_forbidden", "You do not have permission to manage connected devices.")
        val olderPlugin = ApiException(404, "rest_no_route", "No route was found.")
        // The list is refused as well: the account may no longer manage any connection.
        assertEquals(ConnectionRevokeRefusal.ACCOUNT, connectionRevokeRefusal(forbidden))
        assertEquals(ConnectionRevokeRefusal.ACCOUNT, connectionRevokeRefusal(olderPlugin))
        // The list loads (or only the network failed): just that connection was refused.
        assertEquals(ConnectionRevokeRefusal.THIS_CONNECTION, connectionRevokeRefusal(null))
        assertEquals(ConnectionRevokeRefusal.THIS_CONNECTION, connectionRevokeRefusal(IOException("offline")))
        assertEquals(
            ConnectionRevokeRefusal.THIS_CONNECTION,
            connectionRevokeRefusal(ApiException(500, "clm_internal_error", "The request could not be completed.")),
        )
    }

    @Test
    fun `a Requests answer asked for before a notice was marked handled is not shown, and is asked for again`() {
        val order = RequestsRefreshOrder()
        val first = requireNotNull(order.begin("device-1"))
        // Marked handled while the list was being read: that answer still lists the notice as open.
        order.markedHandled()
        // The refresh asked for after the mark waits for the running one instead of being dropped.
        assertNull(order.begin("device-1"))
        assertEquals(RequestsRefreshOrder.Outcome(show = false, again = true), order.finish(first))
        val second = requireNotNull(order.begin("device-1"))
        assertEquals(RequestsRefreshOrder.Outcome(show = true, again = false), order.finish(second))

        // A refresh asked for during one with nothing marked runs once more after it.
        val third = requireNotNull(order.begin("device-1"))
        assertNull(order.begin("device-1"))
        assertEquals(RequestsRefreshOrder.Outcome(show = true, again = true), order.finish(third))

        // One that ended without an answer (disconnected, locked) takes the one asked for after it along.
        val fourth = requireNotNull(order.begin("device-1"))
        assertNull(order.begin("device-1"))
        order.abandon(fourth)
        val fifth = requireNotNull(order.begin("device-1"))
        assertEquals(RequestsRefreshOrder.Outcome(show = true, again = false), order.finish(fifth))
    }

    @Test
    fun `a refresh after pairing again starts at once, and the old connection's end doesn't drop it`() {
        val order = RequestsRefreshOrder()
        val old = requireNotNull(order.begin("device-1"))
        // Paired again as device-2 while device-1's refresh runs: device-2's doesn't wait behind it.
        val new = requireNotNull(order.begin("device-2"))
        // device-1's answer, should it still come, isn't shown: device-2's took its place.
        assertNull(order.finish(old))
        // device-1's ends without an answer (its connection is gone); device-2's carries on.
        order.abandon(old)
        assertNull(order.begin("device-2"))
        assertEquals(RequestsRefreshOrder.Outcome(show = true, again = true), order.finish(new))
    }

    @Test
    fun `an answer not to show only stops the spinner, so nothing spins with nothing running`() {
        val shown = PublisherRequests(listOf("midweek"), 14, emptyList(), emptyList())
        val before = AppUiState(requestsBusy = true, publisherRequests = shown)
        val newer = PublisherRequests(listOf("midweek", "support"), 14, emptyList(), emptyList())

        // Asked for before a notice was marked handled: the list stays, and the refresh asked for
        // again starts the spinner itself, if it can run at all.
        val stale = before.withRequestsAnswer(
            RequestsRefreshOrder.Outcome(show = false, again = true),
            Result.success(newer),
        ) { "unused" }
        assertFalse(stale.requestsBusy)
        assertEquals(shown, stale.publisherRequests)

        val current = before.withRequestsAnswer(
            RequestsRefreshOrder.Outcome(show = true, again = false),
            Result.success(newer),
        ) { "unused" }
        assertFalse(current.requestsBusy)
        assertEquals(newer, current.publisherRequests)

        val failed = before.withRequestsAnswer(
            RequestsRefreshOrder.Outcome(show = true, again = false),
            Result.failure(IOException("offline")),
        ) { "No connection." }
        assertFalse(failed.requestsBusy)
        assertEquals(shown, failed.publisherRequests)
        assertEquals("No connection.", failed.error)
    }

    @Test
    fun `connect links load without touching the banner, and say why they failed in their own place`() {
        // The load has just shown its own error; it then asks for the links Connect still needs.
        val loadError = "WordPress couldn't be reached. The schedule shown may be out of date."
        val links = ConnectLinkOverview(emptyList(), emptyList())
        val loading = AppUiState(error = loadError, connectLinks = links, connectLinksError = "Earlier.").loadingConnectLinks()
        assertTrue(loading.connectLinkBusy)
        assertNull(loading.connectLinksError)
        assertEquals(loadError, loading.error)

        val failed = loading.withConnectLinksAnswer(Result.failure(IOException("offline"))) { "No connection." }
        assertFalse(failed.connectLinkBusy)
        assertEquals("No connection.", failed.connectLinksError)
        assertEquals(loadError, failed.error)
        // The links already shown stay.
        assertEquals(links, failed.connectLinks)

        val loaded = failed.loadingConnectLinks().withConnectLinksAnswer(Result.success(links)) { "unused" }
        assertNull(loaded.connectLinksError)
        assertEquals(loadError, loaded.error)
    }

    @Test
    fun `connect links load once WordPress says this phone makes them, if Connect is open`() {
        val session = AppSession("device-1", DeviceMode.ADMIN, listOf("schedule:read"))
        fun profile(role: String?) = DeviceProfile(
            deviceId = "device-1",
            mode = DeviceMode.ADMIN,
            scopes = listOf("schedule:read"),
            participant = ParticipantIdentity(null, null),
            accessExpiresAt = "2030-01-01 00:00:00",
            refreshExpiresAt = "2030-01-01 00:00:00",
            wpRole = role,
        )
        val opened = AppUiState(session = session, tab = AppTab.CONNECT, appConnections = AppConnections(emptyList()))
        // Opened before the profile loaded: no links were asked for, and none can be yet.
        assertFalse(opened.connectLinksStillToLoad())
        // The profile now says Coordinator: the links are asked for.
        assertTrue(opened.copy(profile = profile("clm_coordinator")).connectLinksStillToLoad())
        // Not while they load, once they have, on another screen, or for another role.
        assertFalse(opened.copy(profile = profile("clm_coordinator"), connectLinkBusy = true).connectLinksStillToLoad())
        assertFalse(
            opened.copy(profile = profile("clm_coordinator"), connectLinks = ConnectLinkOverview(emptyList(), emptyList()))
                .connectLinksStillToLoad(),
        )
        assertFalse(opened.copy(profile = profile("clm_coordinator"), tab = AppTab.SETTINGS).connectLinksStillToLoad())
        assertFalse(opened.copy(profile = profile("clm_service_overseer")).connectLinksStillToLoad())
        // After a failure a load doesn't ask again each time: pulling Connect down or opening it again does.
        assertFalse(opened.copy(profile = profile("clm_coordinator"), connectLinksError = "No connection.").connectLinksStillToLoad())
    }
}

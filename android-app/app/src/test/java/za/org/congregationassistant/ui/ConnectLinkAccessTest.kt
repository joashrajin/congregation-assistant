package za.org.congregationassistant.ui

import org.junit.Assert.assertEquals
import org.junit.Assert.assertFalse
import org.junit.Assert.assertNull
import org.junit.Assert.assertTrue
import org.junit.Test
import za.org.congregationassistant.connectLinkFrom
import za.org.congregationassistant.data.DeviceMode
import za.org.congregationassistant.data.DeviceProfile
import za.org.congregationassistant.data.ParticipantIdentity

class ConnectLinkAccessTest {
    private val scopes = listOf("schedule:read", "participants:read")

    @Test
    fun `only the Coordinator's or Secretary's administrator phone may send connect links`() {
        val expected = mapOf(
            "clm_coordinator" to true,
            "clm_secretary" to true,
            "clm_service_overseer" to false,
            "clm_group_overseer" to false,
            null to false,
        )
        for ((role, allowed) in expected) {
            val state = state(DeviceMode.ADMIN, role)
            assertEquals(role.toString(), allowed, state.canManageConnectLinks())
            // Every administrator phone has Connect for its app connections, as WordPress's
            // Mobile App page is open to every account that may manage devices.
            assertTrue(role.toString(), AppTab.CONNECT in state.tabsFor(scopes))
            assertTrue(role.toString(), state.canManageConnections())
        }
        // A participant phone has neither.
        val participant = state(DeviceMode.PARTICIPANT, null)
        assertFalse(participant.canManageConnections())
        assertFalse(AppTab.CONNECT in participant.tabsFor(scopes))
        // A participant phone never does, whatever role a profile claims.
        assertFalse(state(DeviceMode.PARTICIPANT, "clm_coordinator").canManageConnectLinks())
        assertFalse(AppUiState(session = AppSession("device-1", DeviceMode.ADMIN, scopes)).canManageConnectLinks())
    }

    @Test
    fun `only a VIEW intent carrying a connect link is taken from outside`() {
        val link = "congregation-assistant://connect?server=https%3A%2F%2Fexample.test%2Fwp-json%2Fclm-mobile%2Fv1&code=x"
        assertEquals(link, connectLinkFrom("android.intent.action.VIEW", link))
        assertNull(connectLinkFrom("android.intent.action.MAIN", link))
        assertNull(connectLinkFrom("android.intent.action.SEND", link))
        assertNull(connectLinkFrom("android.intent.action.VIEW", "congregation-assistant://my-assignments/today"))
        assertNull(connectLinkFrom("android.intent.action.VIEW", "https://example.test/clm/connect/#c=x"))
        assertNull(connectLinkFrom("android.intent.action.VIEW", null))
        assertTrue(connectLinkFrom("android.intent.action.VIEW", link.uppercase()) != null)
        // Reopened from Recents: the replayed link was handled when it first arrived.
        assertNull(connectLinkFrom("android.intent.action.VIEW", link, android.content.Intent.FLAG_ACTIVITY_LAUNCHED_FROM_HISTORY))
        assertEquals(link, connectLinkFrom("android.intent.action.VIEW", link, android.content.Intent.FLAG_ACTIVITY_NEW_TASK))
    }

    @Test
    fun `a link reaching a connected or locked phone is never used, and is dropped mid-pairing`() {
        val connected = AppUiState(session = AppSession("device-1", DeviceMode.PARTICIPANT, listOf("schedule:read")))
        assertEquals(ConnectLinkArrival.ALREADY_CONNECTED, connectLinkArrival(connected))
        // A start-up load running at the time changes nothing.
        assertEquals(ConnectLinkArrival.ALREADY_CONNECTED, connectLinkArrival(connected.copy(loading = true)))
        assertEquals(ConnectLinkArrival.ALREADY_CONNECTED, connectLinkArrival(AppUiState(connectionTemporarilyLocked = true)))
        assertEquals(ConnectLinkArrival.IGNORED, connectLinkArrival(AppUiState(pairing = true)))
        assertEquals(ConnectLinkArrival.REVIEW, connectLinkArrival(AppUiState()))
        // A link handed back with a recreated activity reopens the review on a phone that is
        // still not connected, and is dropped without the "not used" dialog on one that is.
        assertEquals(ConnectLinkArrival.REVIEW, connectLinkArrival(AppUiState(), restored = true))
        assertEquals(ConnectLinkArrival.IGNORED, connectLinkArrival(connected, restored = true))
        assertEquals(ConnectLinkArrival.IGNORED, connectLinkArrival(AppUiState(connectionTemporarilyLocked = true), restored = true))
        assertEquals(ConnectLinkArrival.IGNORED, connectLinkArrival(AppUiState(pairing = true), restored = true))
        // The dialog flag is site data: locking an administrator phone clears it.
        assertFalse(connected.copy(connectLinkNotUsed = true).withoutConnectedData().connectLinkNotUsed)
    }

    private fun state(mode: DeviceMode, role: String?) = AppUiState(
        session = AppSession("device-1", mode, scopes),
        profile = DeviceProfile(
            deviceId = "device-1",
            mode = mode,
            scopes = scopes,
            participant = ParticipantIdentity(null, null),
            accessExpiresAt = "2030-01-01 00:00:00",
            refreshExpiresAt = "2030-01-01 00:00:00",
            wpRole = role,
        ),
    )
}

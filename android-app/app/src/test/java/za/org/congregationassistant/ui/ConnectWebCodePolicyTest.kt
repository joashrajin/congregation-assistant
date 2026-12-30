package za.org.congregationassistant.ui

import java.io.IOException
import org.junit.Assert.assertEquals
import org.junit.Assert.assertFalse
import org.junit.Assert.assertNull
import org.junit.Assert.assertTrue
import org.junit.Test
import za.org.congregationassistant.data.ApiException
import za.org.congregationassistant.data.ConnectClientType
import za.org.congregationassistant.data.ConnectLinkNotShownException
import za.org.congregationassistant.data.ConnectLinkOverview
import za.org.congregationassistant.data.ConnectLinkPerson
import za.org.congregationassistant.data.CreatedConnectLink
import za.org.congregationassistant.data.CreatedWebCode
import za.org.congregationassistant.data.DeviceMode
import za.org.congregationassistant.data.DeviceProfile
import za.org.congregationassistant.data.ParticipantIdentity

/**
 * More > Connect's iPhone/iPad web app codes (plugin 0.1.230, app 0.64.0): when they are offered,
 * what a code's answer does to the screen, and the words for WordPress's refusals.
 */
class ConnectWebCodePolicyTest {
    private val people = listOf(ConnectLinkPerson("participant-1", "Jordan Ellis", "Group 1"))
    private val withCodes = ConnectLinkOverview(people, emptyList(), webCodes = true)
    private val code = CreatedWebCode("code-1", "7KQ4M9X2B6TD", "https://example.test/clm/app/", "2030-01-02 12:00:00", "Jordan Ellis")
    private val link = CreatedConnectLink("link-1", "https://example.test/clm/connect/#c=x", "2030-01-02 12:00:00", "Jordan Ellis")

    @Test
    fun `codes are offered only on the Coordinator's or Secretary's phone, where WordPress says the site has the web app`() {
        assertTrue(state(DeviceMode.ADMIN, "clm_coordinator", withCodes).canCreateWebCodes())
        assertTrue(state(DeviceMode.ADMIN, "clm_secretary", withCodes).canCreateWebCodes())
        // An older plugin (or a site without HTTPS and permalinks) says no, or nothing.
        assertFalse(state(DeviceMode.ADMIN, "clm_coordinator", withCodes.copy(webCodes = false)).canCreateWebCodes())
        assertFalse(state(DeviceMode.ADMIN, "clm_coordinator", ConnectLinkOverview(people, emptyList())).canCreateWebCodes())
        // Before the list has loaded.
        assertFalse(state(DeviceMode.ADMIN, "clm_coordinator", null).canCreateWebCodes())
        // No one else, whatever the list says.
        assertFalse(state(DeviceMode.ADMIN, "clm_service_overseer", withCodes).canCreateWebCodes())
        assertFalse(state(DeviceMode.ADMIN, null, withCodes).canCreateWebCodes())
        assertFalse(state(DeviceMode.PARTICIPANT, "clm_coordinator", withCodes).canCreateWebCodes())
    }

    @Test
    fun `making a link or a code forgets the one made before, so only one shows`() {
        for (before in listOf(AppUiState(createdConnectLink = link), AppUiState(createdWebCode = code))) {
            val making = before.copy(error = "Earlier.", notice = "Link revoked. It no longer works.").creatingConnect()
            assertTrue(making.connectLinkBusy)
            assertNull(making.createdConnectLink)
            assertNull(making.createdWebCode)
            assertNull(making.error)
            assertNull(making.notice)
        }
    }

    @Test
    fun `a code made shows with the list read again, or the list as it was`() {
        val making = state(DeviceMode.ADMIN, "clm_coordinator", withCodes).copy(connectLinksError = "Earlier.").creatingConnect()
        val reread = withCodes.copy(people = people + ConnectLinkPerson("participant-2", "Alex Mokoena", "Group 2"))

        val made = making.withWebCodeAnswer(Result.success(code), reread) { "unused" }
        assertFalse(made.connectLinkBusy)
        assertEquals(code, made.createdWebCode)
        assertEquals(reread, made.connectLinks)
        assertNull(made.connectLinksError)
        assertNull(made.error)

        // The list couldn't be read again: the code still shows, with the list and its error as they were.
        val notReread = making.withWebCodeAnswer(Result.success(code), null) { "unused" }
        assertEquals(code, notReread.createdWebCode)
        assertEquals(withCodes, notReread.connectLinks)
        assertEquals("Earlier.", notReread.connectLinksError)
    }

    @Test
    fun `a site that can't serve the web app stops offering codes until the list says otherwise`() {
        val making = state(DeviceMode.ADMIN, "clm_coordinator", withCodes).creatingConnect()
        val unavailable = ApiException(409, WEB_APP_UNAVAILABLE_CODE, "The participant web app needs HTTPS.")

        val refused = making.withWebCodeAnswer(Result.failure(unavailable), null) { connectCreateFailureMessage(it) ?: "unused" }
        assertFalse(refused.connectLinkBusy)
        assertNull(refused.createdWebCode)
        assertEquals(WEB_CODES_UNAVAILABLE_MESSAGE, refused.error)
        assertFalse(refused.connectLinks!!.webCodes)
        assertFalse(refused.canCreateWebCodes())
        // The people and links stay.
        assertEquals(people, refused.connectLinks!!.people)

        // Any other failure leaves codes offered.
        for (failure in listOf(IOException("offline"), ApiException(429, "rate_limited", "Wait."), ApiException(409, "clm_version_conflict", "x"))) {
            val failed = making.withWebCodeAnswer(Result.failure(failure)) { "Not made." }
            assertTrue(failure.toString(), failed.connectLinks!!.webCodes)
            assertEquals("Not made.", failed.error)
            assertNull(failed.createdWebCode)
        }
    }

    @Test
    fun `the list is read again when one was made, even one this phone wouldn't show`() {
        val notShown = ConnectLinkNotShownException("WordPress’s answer couldn’t be read, so the new code was revoked. Try again.")
        assertTrue(connectListChangedBy(Result.success(code)))
        assertTrue(connectListChangedBy(Result.success(link)))
        assertTrue(connectListChangedBy(Result.failure<CreatedWebCode>(notShown)))
        assertTrue(
            connectListChangedBy(
                Result.failure<CreatedConnectLink>(ConnectLinkNotShownException("The server returned a connect link for another website.")),
            ),
        )
        // Nothing was made, so the list stays as it was.
        assertFalse(connectListChangedBy(Result.failure<CreatedWebCode>(ApiException(429, "rate_limited", "Wait."))))
        assertFalse(connectListChangedBy(Result.failure<CreatedWebCode>(IOException("offline"))))
        assertFalse(connectListChangedBy(Result.failure<CreatedWebCode>(IllegalArgumentException("Invalid participant ID"))))

        // The list read again shows what became of it, and the banner says why it isn't shown.
        val making = state(DeviceMode.ADMIN, "clm_coordinator", withCodes).copy(connectLinksError = "Earlier.").creatingConnect()
        val reread = withCodes.copy(people = people + ConnectLinkPerson("participant-2", "Alex Mokoena", "Group 2"))
        val answered = making.withWebCodeAnswer(Result.failure(notShown), reread) { connectCreateFailureMessage(it) ?: it.message.orEmpty() }
        assertFalse(answered.connectLinkBusy)
        assertNull(answered.createdWebCode)
        assertEquals(reread, answered.connectLinks)
        assertNull(answered.connectLinksError)
        assertEquals("WordPress’s answer couldn’t be read, so the new code was revoked. Try again.", answered.error)
        // Codes are still offered: only WordPress's own refusal stops them.
        assertTrue(answered.canCreateWebCodes())
    }

    @Test
    fun `WordPress's refusals to make one are worded for the Coordinator or Secretary`() {
        assertEquals(
            WEB_CODES_UNAVAILABLE_MESSAGE,
            connectCreateFailureMessage(ApiException(409, "participant_web_configuration_required", "x")),
        )
        assertEquals(
            CONNECT_LINKS_UNAVAILABLE_MESSAGE,
            connectCreateFailureMessage(ApiException(409, "mobile_connection_configuration_required", "x")),
        )
        assertEquals(CONNECT_FORBIDDEN_MESSAGE, connectCreateFailureMessage(ApiException(403, "forbidden", "x")))
        assertEquals(CONNECT_FORBIDDEN_MESSAGE, connectCreateFailureMessage(ApiException(403, "clm_mobile_scope_forbidden", "x")))
        // Too many waiting (50 links and codes), or too many requests from this phone.
        assertEquals(CONNECT_RATE_LIMITED_MESSAGE, connectCreateFailureMessage(ApiException(429, "rate_limited", "x")))
        assertEquals(CONNECT_RATE_LIMITED_MESSAGE, connectCreateFailureMessage(ApiException(429, "unknown_error", "x")))
        assertTrue(CONNECT_RATE_LIMITED_MESSAGE.contains("50 links and codes"))
        assertEquals(CONNECT_PERSON_GONE_MESSAGE, connectCreateFailureMessage(ApiException(404, "not_found", "x")))
        assertEquals(CONNECT_LINKS_UPDATE_MESSAGE, connectCreateFailureMessage(ApiException(404, "rest_no_route", "x")))
        // Anything else keeps the app's usual words.
        assertNull(connectCreateFailureMessage(ApiException(409, "clm_version_conflict", "x")))
        assertNull(connectCreateFailureMessage(ApiException(500, "clm_internal_error", "x")))
        assertNull(connectCreateFailureMessage(IOException("offline")))
        assertNull(connectCreateFailureMessage(IllegalArgumentException("The server returned a web app address for another website.")))
    }

    @Test
    fun `refusals to revoke, and the banner after, name a code as a code`() {
        val used = ApiException(409, "connect_link_used", "This link was already used.")
        assertEquals(
            "This code was already used, so it can’t be revoked. To sign that web app out, disconnect it under App connections.",
            connectRevokeFailureMessage(used, ConnectClientType.WEB),
        )
        assertEquals(
            "This link was already used, so it can’t be revoked. To sign that phone out, disconnect it under App connections.",
            connectRevokeFailureMessage(used, ConnectClientType.ANDROID),
        )
        assertEquals(
            "This code is gone already, so there’s nothing to revoke.",
            connectRevokeFailureMessage(ApiException(404, "not_found", "x"), ConnectClientType.WEB),
        )
        assertEquals(CONNECT_FORBIDDEN_MESSAGE, connectRevokeFailureMessage(ApiException(403, "forbidden", "x"), ConnectClientType.WEB))
        assertNull(connectRevokeFailureMessage(IOException("offline"), ConnectClientType.WEB))
        assertNull(connectRevokeFailureMessage(ApiException(500, "clm_internal_error", "x"), ConnectClientType.ANDROID))

        assertEquals("Code revoked. It no longer works.", connectRevokedNotice(ConnectClientType.WEB))
        assertEquals("Link revoked. It no longer works.", connectRevokedNotice(ConnectClientType.ANDROID))
        assertEquals("Link revoked. It no longer works.", connectRevokedNotice(ConnectClientType.OTHER))
    }

    @Test
    fun `a code just made is shown in the page, not as a dialog, and goes when the connection's data does`() {
        assertFalse(AppUiState(createdWebCode = code).appDialogOpen())
        assertNull(AppUiState(createdWebCode = code, connectLinks = withCodes).withoutConnectedData().createdWebCode)
    }

    private fun AppUiState.withWebCodeAnswer(created: Result<CreatedWebCode>, describe: (Throwable) -> String) =
        withWebCodeAnswer(created, null, describe)

    private fun state(mode: DeviceMode, role: String?, overview: ConnectLinkOverview?) = AppUiState(
        session = AppSession("device-1", mode, listOf("schedule:read")),
        profile = DeviceProfile(
            deviceId = "device-1",
            mode = mode,
            scopes = listOf("schedule:read"),
            participant = ParticipantIdentity(null, null),
            accessExpiresAt = "2030-01-01 00:00:00",
            refreshExpiresAt = "2030-01-01 00:00:00",
            wpRole = role,
        ),
        connectLinks = overview,
    )
}

package za.org.congregationassistant.ui

import java.io.IOException
import java.nio.file.Files
import java.nio.file.Path
import org.json.JSONObject
import org.junit.Assert.assertEquals
import org.junit.Assert.assertFalse
import org.junit.Assert.assertNull
import org.junit.Assert.assertTrue
import org.junit.Test
import za.org.congregationassistant.data.ApiException
import za.org.congregationassistant.data.ConnectClientType
import za.org.congregationassistant.data.ConnectKind
import za.org.congregationassistant.data.ConnectLinkNotShownException
import za.org.congregationassistant.data.ConnectLinkOverview
import za.org.congregationassistant.data.ConnectLinkPerson
import za.org.congregationassistant.data.CreatedConnectLink
import za.org.congregationassistant.data.CreatedWebCode
import za.org.congregationassistant.data.DeviceMode
import za.org.congregationassistant.data.DeviceProfile
import za.org.congregationassistant.data.ParticipantIdentity

/**
 * More > Connect once WordPress decides from the person whether a link or code is a publisher's or
 * an administrator's (plugin 0.1.230, app 0.64.0): when the phone names the device, who it asks
 * for, and the words for WordPress's refusals and the revokes of an administrator's.
 */
class ConnectCombinedPolicyTest {
    private val jordan = ConnectLinkPerson("participant-1", "Jordan Ellis", "Group 1")
    private val sam = ConnectLinkPerson("participant-3", "Sam Secretary", "Group 1", ConnectKind.ADMINISTRATOR, "Secretary")
    private val chris = ConnectLinkPerson(
        "participant-4", "Chris Coordinator", "Group 2", ConnectKind.ADMINISTRATOR, "Coordinator",
        available = false, reason = "Only the Coordinator can connect another administrator's app.",
    )
    private val combined = ConnectLinkOverview(listOf(jordan, sam, chris), emptyList(), webCodes = true, decidesKind = true)

    @Test
    fun `the device is named only to a plugin whose list says webCodes, true or false`() {
        assertTrue(state(combined).connectNamesDevice())
        // A site without the web app: no codes, but its plugin still decides the kind.
        val noCodes = combined.copy(webCodes = false)
        assertTrue(state(noCodes).connectNamesDevice())
        assertFalse(state(noCodes).canCreateWebCodes())
        // An older plugin refuses clientType and makes publisher links only.
        assertFalse(state(ConnectLinkOverview(listOf(jordan), emptyList())).connectNamesDevice())
        assertFalse(state(null).connectNamesDevice())
    }

    @Test
    fun `nobody WordPress listed as unavailable to this phone is asked for`() {
        val loaded = state(combined)
        assertTrue(loaded.mayConnect("participant-1"))
        assertTrue(loaded.mayConnect("participant-3"))
        assertFalse(loaded.mayConnect("participant-4"))
        // Someone not listed (yet) is left to WordPress, which checks every request.
        assertTrue(loaded.mayConnect("participant-9"))
        assertTrue(state(null).mayConnect("participant-4"))
    }

    @Test
    fun `a refusal because the list is out of date reads the list again, and says so`() {
        val forbidden = ApiException(403, CONNECT_ADMINISTRATOR_FORBIDDEN_CODE, "Only the Coordinator can connect another administrator's app.")
        val needsDevice = ApiException(409, ADMINISTRATOR_NEEDS_NEW_APP_CODE, "Update the app.")
        assertTrue(connectListChangedBy(Result.failure<CreatedConnectLink>(forbidden)))
        assertTrue(connectListChangedBy(Result.failure<CreatedWebCode>(forbidden)))
        assertTrue(connectListChangedBy(Result.failure<CreatedConnectLink>(needsDevice)))
        // Other refusals made nothing, and the list stays as it was.
        assertFalse(connectListChangedBy(Result.failure<CreatedConnectLink>(ApiException(403, "forbidden", "x"))))
        assertFalse(connectListChangedBy(Result.failure<CreatedConnectLink>(ApiException(409, "clm_version_conflict", "x"))))
        assertFalse(connectListChangedBy(Result.failure<CreatedConnectLink>(ApiException(404, CONNECT_ADMINISTRATOR_FORBIDDEN_CODE, "x"))))

        assertEquals(CONNECT_ADMINISTRATOR_FORBIDDEN_MESSAGE, connectCreateFailureMessage(forbidden))
        assertEquals(
            "Nothing was made. Only the Coordinator can connect another administrator’s app.",
            CONNECT_ADMINISTRATOR_FORBIDDEN_MESSAGE,
        )
        assertEquals(CONNECT_LIST_OUTDATED_MESSAGE, connectCreateFailureMessage(needsDevice))
        // Any other 403 keeps its words.
        assertEquals(CONNECT_FORBIDDEN_MESSAGE, connectCreateFailureMessage(ApiException(403, "forbidden", "x")))

        // Read the same with 426, which older apps show as "update the app", should WordPress answer so.
        val needsDeviceUpgrade = ApiException(426, ADMINISTRATOR_NEEDS_NEW_APP_CODE, "Update the app.")
        assertTrue(connectListChangedBy(Result.failure<CreatedConnectLink>(needsDeviceUpgrade)))
        assertEquals(CONNECT_LIST_OUTDATED_MESSAGE, connectCreateFailureMessage(needsDeviceUpgrade))
        assertEquals(
            "This pairing code requires the latest Android app. Update the app, then try again.",
            needsDeviceUpgrade.userMessage,
        )
        // Another 426 is not this refusal, and nor is the code with another status.
        assertNull(connectCreateFailureMessage(ApiException(426, "clm_mobile_client_update_required", "x")))
        assertFalse(connectListChangedBy(Result.failure<CreatedConnectLink>(ApiException(400, ADMINISTRATOR_NEEDS_NEW_APP_CODE, "x"))))
    }

    @Test
    fun `the contract's refusals, as WordPress sends them with clm_ before the code, are read for what they are`() {
        val refusals = JSONObject(Files.readString(findRepositoryFile("contracts/fixtures/mobile-connect-links-v1.json")))
            .getJSONObject("combined")
            .getJSONObject("refusals")
        fun sent(name: String): ApiException = refusals.getJSONObject(name).let {
            ApiException(it.getInt("status"), "clm_" + it.getString("code"), "x")
        }

        val olderApp = sent("olderAppForAdministrator")
        assertTrue(olderApp.isAdministratorNeedsDevice())
        assertFalse(olderApp.isConnectAdministratorForbidden())
        assertTrue(connectListChangedBy(Result.failure<CreatedConnectLink>(olderApp)))
        assertEquals(CONNECT_LIST_OUTDATED_MESSAGE, connectCreateFailureMessage(olderApp))

        val anotherAdministrator = sent("anotherAdministrator")
        assertTrue(anotherAdministrator.isConnectAdministratorForbidden())
        assertFalse(anotherAdministrator.isAdministratorNeedsDevice())
        assertTrue(connectListChangedBy(Result.failure<CreatedWebCode>(anotherAdministrator)))
        assertEquals(CONNECT_ADMINISTRATOR_FORBIDDEN_MESSAGE, connectCreateFailureMessage(anotherAdministrator))
    }

    @Test
    fun `a link made shows with the list read again, or the list as it was`() {
        val making = state(combined).copy(connectLinksError = "Earlier.").creatingConnect()
        val link = CreatedConnectLink(
            "link-1", "https://example.test/clm/connect/#c=x&m=a", "2030-01-02 12:30:00", "Sam Secretary",
            ConnectKind.ADMINISTRATOR, "Secretary",
        )
        val reread = combined.copy(people = combined.people.dropLast(1))

        val made = making.withConnectLinkAnswer(Result.success(link), reread) { "unused" }
        assertFalse(made.connectLinkBusy)
        assertEquals(link, made.createdConnectLink)
        assertEquals(reread, made.connectLinks)
        assertNull(made.connectLinksError)
        assertNull(made.error)

        val notReread = making.withConnectLinkAnswer(Result.success(link), null) { "unused" }
        assertEquals(link, notReread.createdConnectLink)
        assertEquals(combined, notReread.connectLinks)
        assertEquals("Earlier.", notReread.connectLinksError)

        // Refused for another administrator: nothing shows, the list read again marks them unavailable.
        val forbidden = ApiException(403, CONNECT_ADMINISTRATOR_FORBIDDEN_CODE, "x")
        val marked = combined.copy(people = listOf(jordan, sam.copy(available = false, reason = "Not now."), chris))
        val refused = making.withConnectLinkAnswer(Result.failure(forbidden), marked) { connectCreateFailureMessage(it) ?: "unused" }
        assertFalse(refused.connectLinkBusy)
        assertNull(refused.createdConnectLink)
        assertEquals(CONNECT_ADMINISTRATOR_FORBIDDEN_MESSAGE, refused.error)
        assertFalse(refused.mayConnect("participant-3"))
        // Not made for another reason: the list stays.
        val notMade = making.withConnectLinkAnswer(Result.failure(IOException("offline")), null) { "No internet connection." }
        assertEquals("No internet connection.", notMade.error)
        assertEquals(combined, notMade.connectLinks)
    }

    @Test
    fun `WordPress's refusals are read with the clm_ its REST answers put before each code`() {
        // Controller::run sends a Domain_Error's code as clm_<code>; the contract names the code alone.
        for (prefix in listOf("clm_", "")) {
            val forbidden = ApiException(403, "${prefix}connect_administrator_forbidden", "x")
            val needsDevice = ApiException(409, "${prefix}administrator_needs_new_app", "x")
            val noWebApp = ApiException(409, "${prefix}participant_web_configuration_required", "x")
            assertEquals(prefix, CONNECT_ADMINISTRATOR_FORBIDDEN_MESSAGE, connectCreateFailureMessage(forbidden))
            assertEquals(prefix, CONNECT_LIST_OUTDATED_MESSAGE, connectCreateFailureMessage(needsDevice))
            assertTrue(prefix, connectListChangedBy(Result.failure<CreatedConnectLink>(forbidden)))
            assertTrue(prefix, connectListChangedBy(Result.failure<CreatedConnectLink>(needsDevice)))
            assertEquals(prefix, WEB_CODES_UNAVAILABLE_MESSAGE, connectCreateFailureMessage(noWebApp))
            assertFalse(prefix, state(combined).withWebCodeAnswer(Result.failure(noWebApp), null) { "x" }.canCreateWebCodes())
            assertEquals(
                prefix,
                CONNECT_LINKS_UNAVAILABLE_MESSAGE,
                connectCreateFailureMessage(ApiException(409, "${prefix}mobile_connection_configuration_required", "x")),
            )
            assertEquals(prefix, CONNECT_PERSON_GONE_MESSAGE, connectCreateFailureMessage(ApiException(404, "${prefix}not_found", "x")))
            assertEquals(
                prefix,
                "This code was already used, so it can’t be revoked. To sign that web app out, disconnect it under App connections.",
                connectRevokeFailureMessage(ApiException(409, "${prefix}connect_link_used", "x"), ConnectClientType.WEB),
            )
            assertEquals(
                prefix,
                "This link is gone already, so there’s nothing to revoke.",
                connectRevokeFailureMessage(ApiException(404, "${prefix}not_found", "x"), ConnectClientType.ANDROID),
            )
        }
        // A missing route is WordPress's own, without the prefix, and still says to update the plugin.
        assertEquals(CONNECT_LINKS_UPDATE_MESSAGE, connectCreateFailureMessage(ApiException(404, "rest_no_route", "x")))
    }

    @Test
    fun `an administrator's link or code is named so when it is revoked or can't be`() {
        assertEquals("administrator link", connectNoun(ConnectClientType.ANDROID, ConnectKind.ADMINISTRATOR))
        assertEquals("administrator code", connectNoun(ConnectClientType.WEB, ConnectKind.ADMINISTRATOR))
        assertEquals("link", connectNoun(ConnectClientType.ANDROID, ConnectKind.OTHER))
        assertEquals("code", connectNoun(ConnectClientType.WEB))
        assertEquals("Administrator link revoked. It no longer works.", connectRevokedNotice(ConnectClientType.ANDROID, ConnectKind.ADMINISTRATOR))
        assertEquals("Administrator code revoked. It no longer works.", connectRevokedNotice(ConnectClientType.WEB, ConnectKind.ADMINISTRATOR))
        assertEquals(
            "This administrator link was already used, so it can’t be revoked. To sign that device out, disconnect it under App connections.",
            connectRevokeFailureMessage(ApiException(409, "connect_link_used", "x"), ConnectClientType.ANDROID, ConnectKind.ADMINISTRATOR),
        )
        assertEquals(
            "This administrator code is gone already, so there’s nothing to revoke.",
            connectRevokeFailureMessage(ApiException(404, "not_found", "x"), ConnectClientType.WEB, ConnectKind.ADMINISTRATOR),
        )
    }

    private fun findRepositoryFile(relativePath: String): Path {
        val start = Path.of(System.getProperty("user.dir")).toAbsolutePath()
        return generateSequence(start) { it.parent }
            .map { it.resolve(relativePath) }
            .firstOrNull { Files.isRegularFile(it) }
            ?: error("Could not find shared contract fixture: $relativePath")
    }

    private fun state(overview: ConnectLinkOverview?) = AppUiState(
        session = AppSession("device-1", DeviceMode.ADMIN, listOf("schedule:read")),
        profile = DeviceProfile(
            deviceId = "device-1",
            mode = DeviceMode.ADMIN,
            scopes = listOf("schedule:read"),
            participant = ParticipantIdentity(null, null),
            accessExpiresAt = "2030-01-01 00:00:00",
            refreshExpiresAt = "2030-01-01 00:00:00",
            wpRole = "clm_secretary",
        ),
        connectLinks = overview,
    )
}

package za.org.congregationassistant.ui.screens

import java.time.ZoneId
import java.util.Locale
import org.junit.Assert.assertEquals
import org.junit.Assert.assertFalse
import org.junit.Assert.assertNull
import org.junit.Assert.assertTrue
import org.junit.Test
import za.org.congregationassistant.data.ConnectClientType
import za.org.congregationassistant.data.ConnectKind
import za.org.congregationassistant.data.ConnectLink
import za.org.congregationassistant.data.ConnectLinkPerson
import za.org.congregationassistant.data.ConnectLinkStatus
import za.org.congregationassistant.data.CreatedConnectLink
import za.org.congregationassistant.data.CreatedWebCode

class ConnectLinksScreenTest {
    private val zone = ZoneId.of("Africa/Johannesburg")
    private val people = listOf(
        ConnectLinkPerson("p-1", "Jordan Ellis", "Group 1"),
        ConnectLinkPerson("p-2", "Alex Mokoena", "Group 2"),
        ConnectLinkPerson("p-3", "Jordan Mokoena", "Group 1"),
    )

    @Test
    fun `search keeps WordPress order and matches every word in the name or group`() {
        assertEquals(people, filterConnectLinkPeople(people, "  "))
        assertEquals(listOf("p-1", "p-3"), filterConnectLinkPeople(people, "jordan").map { it.id })
        assertEquals(listOf("p-3"), filterConnectLinkPeople(people, "JORDAN mok").map { it.id })
        assertEquals(listOf("p-2"), filterConnectLinkPeople(people, "group 2").map { it.id })
        assertEquals(emptyList<ConnectLinkPerson>(), filterConnectLinkPeople(people, "nobody"))
    }

    @Test
    fun `each status reads as one plain sentence in the phone's own time`() {
        val waiting = link(ConnectLinkStatus.WAITING)
        assertEquals("Not used yet. Works until Wed 2 Jan, 14:00.", connectLinkStatusLabel(waiting, zone, true, Locale.UK))
        assertEquals(
            "Used Tue 1 Jan, 11:20. The device is connected.",
            connectLinkStatusLabel(link(ConnectLinkStatus.USED, usedAt = "2030-01-01 09:20:00"), zone, true, Locale.UK),
        )
        assertEquals(
            "Revoked by Chris Coordinator. It no longer works.",
            connectLinkStatusLabel(link(ConnectLinkStatus.REVOKED, revokedByName = "Chris Coordinator"), zone, true, Locale.UK),
        )
        assertEquals("Expired without being used.", connectLinkStatusLabel(link(ConnectLinkStatus.EXPIRED), zone, true, Locale.UK))
        assertEquals("Wed 2 Jan, 2:00 pm", connectLinkTimeLabel("2030-01-02 12:00:00", zone, false, Locale.UK))
    }

    @Test
    fun `the shared text is just the link and when it expires`() {
        val url = "https://example.test/clm/connect/#c=${"A".repeat(43)}&r=%2Fwp-json%2Fclm-mobile%2Fv1"
        val text = connectLinkShareText(CreatedConnectLink("link-1", url, "2030-01-02 12:00:00", "Jordan Ellis"))
        assertEquals("$url\n\nIt expires in 24 hours.", text)
        assertFalse(text.contains("Jordan"))
    }

    @Test
    fun `each recent one says which app it is for, and a used code that the web app is connected`() {
        assertEquals("Connect link", connectLinkKindLabel(link(ConnectLinkStatus.WAITING, kind = ConnectClientType.ANDROID)))
        assertEquals("Connection code", connectLinkKindLabel(link(ConnectLinkStatus.WAITING, kind = ConnectClientType.WEB)))
        // A kind from a newer plugin is listed without a name.
        assertNull(connectLinkKindLabel(link(ConnectLinkStatus.WAITING, kind = ConnectClientType.OTHER)))
        assertEquals(
            "Used Tue 1 Jan, 11:20. The web app is connected.",
            connectLinkStatusLabel(
                link(ConnectLinkStatus.USED, usedAt = "2030-01-01 09:20:00", kind = ConnectClientType.WEB),
                zone,
                true,
                Locale.UK,
            ),
        )
        assertEquals(
            "Not used yet. Works until Wed 2 Jan, 14:00.",
            connectLinkStatusLabel(link(ConnectLinkStatus.WAITING, kind = ConnectClientType.WEB), zone, true, Locale.UK),
        )
    }

    @Test
    fun `revoking a code warns about a code, and a link or an unknown kind about a link`() {
        val code = connectLinkRevokeWarning(link(ConnectLinkStatus.WAITING, kind = ConnectClientType.WEB), "Not used yet.")
        assertEquals("Revoke the code for Jordan Ellis?", code.title)
        assertEquals("Revoke code", code.action)
        assertEquals("revoke the code", code.verb)
        assertEquals("Group 1. Not used yet.", code.detail)
        assertEquals(
            "It stops working at once: Jordan Ellis can’t connect with it. To connect, they will need a new code.",
            code.consequence,
        )
        assertFalse(code.title.contains("link"))
        for (kind in listOf(ConnectClientType.ANDROID, ConnectClientType.OTHER)) {
            val link = connectLinkRevokeWarning(link(ConnectLinkStatus.WAITING, kind = kind), "Not used yet.")
            assertEquals("Revoke the link for Jordan Ellis?", link.title)
            assertEquals("Revoke link", link.action)
            assertTrue(link.consequence.endsWith("they will need a new connect link or one-time code."))
        }
    }

    @Test
    fun `a new code is spelled out for TalkBack and comes with WordPress's three steps`() {
        val code = CreatedWebCode("code-1", "7KQ4M9X2B6TD", "https://example.test/clm/app/", "2030-01-02 12:00:00", "Jordan Ellis")
        assertEquals("Connection code: 7 K Q 4, M 9 X 2, B 6 T D", webCodeSpokenLabel(code))
        assertEquals(3, WEB_CODE_STEPS.size)
        assertTrue(WEB_CODE_STEPS[0].contains("Safari"))
        assertTrue(WEB_CODE_STEPS[1].contains("Add to Home Screen"))
        assertTrue(WEB_CODE_STEPS[2].contains("Cong. Assistant") && WEB_CODE_STEPS[2].contains("Paste"))
        // As WordPress says beside its codes.
        assertEquals("The web app needs iOS or iPadOS 16.4 or newer.", WEB_CODE_IOS_NOTE)
        assertEquals(listOf("Android phone", "iPhone or iPad"), CONNECT_KIND_CHOICES)
        // The choice is named, so TalkBack says what it is about.
        assertEquals("Their device", CONNECT_KIND_HEADING)
    }

    @Test
    fun `the code's message holds the address, the grouped code and the expiry, never the name`() {
        val code = CreatedWebCode("code-1", "ABCDEFGHJKMN", "https://example.test:8443/site/clm/app/", "2030-01-02 12:00:00", "Jordan Ellis")
        val text = webCodeShareText(code)
        assertEquals(
            "$WEB_CODE_HOW_TO\n\nWeb app address: https://example.test:8443/site/clm/app/\n" +
                "One-time code: ABCD-EFGH-JKMN\n\nIt works once and expires in 24 hours.",
            text,
        )
        assertFalse(text.contains("Jordan"))
        assertFalse(text.contains("ABCDEFGHJKMN"))
    }

    @Test
    fun `older Android is told the clipboard text is sensitive by the key Android 13 named`() {
        assertEquals(android.content.ClipDescription.EXTRA_IS_SENSITIVE, IS_SENSITIVE_EXTRA)
    }

    @Test
    fun `an administrator's recent link or code says so, with the role WordPress named`() {
        fun admin(device: ConnectClientType, role: String?) =
            link(ConnectLinkStatus.WAITING, kind = device, who = ConnectKind.ADMINISTRATOR, roleLabel = role)

        assertEquals("Administrator Android link (Secretary)", connectLinkKindLabel(admin(ConnectClientType.ANDROID, "Secretary")))
        assertEquals("Administrator Connection code (Coordinator)", connectLinkKindLabel(admin(ConnectClientType.WEB, "Coordinator")))
        assertEquals("Administrator Android link", connectLinkKindLabel(admin(ConnectClientType.ANDROID, null)))
        // A role with nothing visible in it isn't shown.
        assertEquals("Administrator Android link", connectLinkKindLabel(admin(ConnectClientType.ANDROID, "​")))
        assertEquals("Administrator (Secretary)", connectLinkKindLabel(admin(ConnectClientType.OTHER, "Secretary")))
        // A kind from a newer plugin is named by its device only.
        assertEquals(
            "Connect link",
            connectLinkKindLabel(link(ConnectLinkStatus.WAITING, who = ConnectKind.OTHER, roleLabel = "Secretary")),
        )
        // A used administrator link's device is connected, as a publisher's is.
        assertEquals(
            "Used Tue 1 Jan, 11:20. The device is connected.",
            connectLinkStatusLabel(
                link(ConnectLinkStatus.USED, usedAt = "2030-01-01 09:20:00", who = ConnectKind.ADMINISTRATOR),
                zone,
                true,
                Locale.UK,
            ),
        )
    }

    @Test
    fun `revoking an administrator's link or code warns about an administrator link or code`() {
        val link = connectLinkRevokeWarning(
            link(ConnectLinkStatus.WAITING, who = ConnectKind.ADMINISTRATOR, roleLabel = "Secretary"),
            "Not used yet.",
        )
        assertEquals("Revoke the administrator link for Jordan Ellis?", link.title)
        assertEquals("Revoke administrator link", link.action)
        assertEquals("revoke the administrator link", link.verb)
        assertEquals("Jordan Ellis", link.name)
        assertTrue(link.consequence.endsWith("they will need a new connect link or one-time code."))
        val code = connectLinkRevokeWarning(
            link(ConnectLinkStatus.WAITING, kind = ConnectClientType.WEB, who = ConnectKind.ADMINISTRATOR),
            "Not used yet.",
        )
        assertEquals("Revoke the administrator code for Jordan Ellis?", code.title)
        assertEquals("Revoke administrator code", code.action)
        assertTrue(code.consequence.endsWith("they will need a new code."))
        // An unknown kind's warning reads as a link's, without the word administrator.
        assertEquals(
            "Revoke the link for Jordan Ellis?",
            connectLinkRevokeWarning(link(ConnectLinkStatus.WAITING, who = ConnectKind.OTHER), "Not used yet.").title,
        )
    }

    @Test
    fun `the card for a new one names what it is and, for an administrator's, what it gives`() {
        assertEquals(
            "Link for Thandi Dube is ready",
            createdConnectTitle(ConnectClientType.ANDROID, ConnectKind.PUBLISHER, "Thandi Dube", null),
        )
        assertEquals(
            "Code for Thandi Dube is ready",
            createdConnectTitle(ConnectClientType.WEB, ConnectKind.PUBLISHER, "Thandi Dube", "Secretary"),
        )
        assertEquals(
            "Administrator code for Sam Secretary (Secretary) is ready",
            createdConnectTitle(ConnectClientType.WEB, ConnectKind.ADMINISTRATOR, "Sam Secretary", "Secretary"),
        )
        assertEquals(
            "Administrator link for Sam Secretary (Secretary) is ready",
            createdConnectTitle(ConnectClientType.ANDROID, ConnectKind.ADMINISTRATOR, "Sam Secretary", "Secretary"),
        )
        assertEquals(
            "Send it only to Thandi Dube. Whoever opens it first connects as them. Works once, until Wed 2 Jan, 14:00.",
            createdConnectWarning(ConnectClientType.ANDROID, ConnectKind.PUBLISHER, "Thandi Dube", "Wed 2 Jan, 14:00"),
        )
        assertEquals(
            "Send it only to Thandi Dube. Whoever enters it first connects as them. Works once, until Wed 2 Jan, 14:00.",
            createdConnectWarning(ConnectClientType.WEB, ConnectKind.PUBLISHER, "Thandi Dube", "Wed 2 Jan, 14:00"),
        )
        assertEquals(
            "Send it only to Sam Secretary. Whoever opens it first gets their administrator access. Works once, until Wed 2 Jan, 14:30.",
            createdConnectWarning(ConnectClientType.ANDROID, ConnectKind.ADMINISTRATOR, "Sam Secretary", "Wed 2 Jan, 14:30"),
        )
        assertEquals(
            "Send it only to Sam Secretary. Whoever enters it first gets their administrator access. Works once, until Wed 2 Jan, 14:30.",
            createdConnectWarning(ConnectClientType.WEB, ConnectKind.ADMINISTRATOR, "Sam Secretary", "Wed 2 Jan, 14:30"),
        )
        // An administrator link's card says what the phone that opens it needs: a screen lock, and an
        // app that reads the link's mark (0.63.0, in Google Play, refuses it as a changed link).
        assertEquals(
            "Their Android phone needs a screen lock (a PIN, pattern or password) and Congregation Assistant 0.64.0 " +
                "or newer to connect as an administrator. An older app can’t use this link, so they need to update it first.",
            ADMINISTRATOR_LINK_PHONE_NOTE,
        )
        // Shared in the same words, whoever it is for: the link alone, or the iPhone/iPad message.
        val url = "https://example.test/clm/connect/#c=${"A".repeat(43)}&r=%2Fwp-json%2Fclm-mobile%2Fv1&m=a"
        assertEquals(
            "$url\n\nIt expires in 24 hours.",
            connectLinkShareText(
                CreatedConnectLink("link-1", url, "2030-01-02 12:00:00", "Sam Secretary", ConnectKind.ADMINISTRATOR, "Secretary"),
            ),
        )
        val admin = CreatedWebCode(
            "code-1", "ABCDEFGHJKMN", "https://example.test/clm/app/", "2030-01-02 12:00:00", "Sam Secretary",
            ConnectKind.ADMINISTRATOR, "Secretary",
        )
        assertEquals(webCodeShareText(admin.copy(kind = ConnectKind.PUBLISHER, roleLabel = null)), webCodeShareText(admin))
        assertFalse(webCodeShareText(admin).contains("Secretary"))
    }

    @Test
    fun `the person dialog says who would get an administrator's, and why someone can't be chosen`() {
        val secretary = ConnectLinkPerson("p-7", "Sam Secretary", "Group 1", ConnectKind.ADMINISTRATOR, "Secretary")
        val coordinator = ConnectLinkPerson(
            "p-8", "Chris Coordinator", "Group 2", ConnectKind.ADMINISTRATOR, "Coordinator",
            available = false, reason = "Only the Coordinator can connect another administrator's app.",
        )
        assertEquals("Administrator · Secretary", connectPersonKindLine(secretary))
        assertEquals("Administrator · Secretary\nGroup 1", connectPersonDetails(secretary))
        assertEquals("Administrator", connectPersonKindLine(secretary.copy(roleLabel = null)))
        assertNull(connectPersonUnavailableReason(secretary))
        assertEquals("Only the Coordinator can connect another administrator's app.", connectPersonUnavailableReason(coordinator))
        // WordPress said no without saying why.
        assertEquals(CONNECT_PERSON_UNAVAILABLE, connectPersonUnavailableReason(coordinator.copy(reason = null)))
        // A publisher's line is just the group, as before; a newer kind isn't named.
        assertNull(connectPersonKindLine(people[0]))
        assertEquals("Group 1", connectPersonDetails(people[0]))
        assertNull(connectPersonDetails(ConnectLinkPerson("p-9", "No Group", "", ConnectKind.OTHER, "Owner")))
        // The search still finds administrators by name or group.
        assertEquals(listOf("p-7"), filterConnectLinkPeople(people + secretary + coordinator, "sam").map { it.id })
        assertEquals(listOf("p-2", "p-8"), filterConnectLinkPeople(people + secretary + coordinator, "group 2").map { it.id })
    }

    @Test
    fun `the device step says what it makes, and the Connect links part who gets an administrator's`() {
        assertEquals("A link to open on their Android phone.", connectDeviceNote(ConnectKind.PUBLISHER, ConnectClientType.ANDROID))
        assertEquals("A code to enter in the web app on their iPhone or iPad.", connectDeviceNote(ConnectKind.PUBLISHER, ConnectClientType.WEB))
        assertEquals(connectDeviceNote(ConnectKind.PUBLISHER, ConnectClientType.WEB), connectDeviceNote(ConnectKind.OTHER, ConnectClientType.WEB))
        assertEquals(
            "An administrator link to open on their Android phone. It connects with their WordPress account’s administrator " +
                "access. Their phone needs a screen lock and Congregation Assistant 0.64.0 or newer.",
            connectDeviceNote(ConnectKind.ADMINISTRATOR, ConnectClientType.ANDROID),
        )
        // The web app comes from WordPress itself, so an administrator's code asks nothing of the app.
        val adminCode = connectDeviceNote(ConnectKind.ADMINISTRATOR, ConnectClientType.WEB)
        assertTrue(adminCode.startsWith("An administrator code") && adminCode.contains("administrator access"))
        assertFalse(adminCode.contains(ADMINISTRATOR_LINK_MIN_APP_VERSION))
        // The create button names what WordPress will make, as the device step and the card do.
        assertEquals("Create link", connectCreateLabel(ConnectClientType.ANDROID, ConnectKind.PUBLISHER))
        assertEquals("Create code", connectCreateLabel(ConnectClientType.WEB, ConnectKind.PUBLISHER))
        assertEquals("Create administrator link", connectCreateLabel(ConnectClientType.ANDROID, ConnectKind.ADMINISTRATOR))
        assertEquals("Create administrator code", connectCreateLabel(ConnectClientType.WEB, ConnectKind.ADMINISTRATOR))
        assertEquals("Create link", connectCreateLabel(ConnectClientType.ANDROID, ConnectKind.OTHER))
        assertEquals(
            "For the Coordinator, the Secretary, the Service Overseer and a Group Overseer who coordinates public talks, " +
                "WordPress makes an administrator link or code, " +
                "with their WordPress account’s access.",
            connectAdministratorNote(codes = true),
        )
        assertTrue(connectAdministratorNote(codes = false).contains("administrator link,"))
        assertEquals("Connect someone", CONNECT_SOMEONE)
    }

    private fun link(
        status: ConnectLinkStatus,
        usedAt: String? = null,
        revokedByName: String? = null,
        kind: ConnectClientType = ConnectClientType.ANDROID,
        who: ConnectKind = ConnectKind.PUBLISHER,
        roleLabel: String? = null,
    ) = ConnectLink(
        id = "link-1",
        participantId = "p-1",
        participantName = "Jordan Ellis",
        groupLabel = "Group 1",
        createdByName = "Sam Secretary",
        createdAt = "2030-01-01 12:00:00",
        expiresAt = "2030-01-02 12:00:00",
        usedAt = usedAt,
        revokedAt = null,
        revokedByName = revokedByName,
        status = status,
        clientType = kind,
        kind = who,
        roleLabel = roleLabel,
    )
}

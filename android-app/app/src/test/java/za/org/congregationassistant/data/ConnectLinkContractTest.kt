package za.org.congregationassistant.data

import java.nio.file.Files
import java.nio.file.Path
import kotlinx.coroutines.runBlocking
import org.json.JSONObject
import org.junit.Assert.assertEquals
import org.junit.Assert.assertFalse
import org.junit.Assert.assertNotEquals
import org.junit.Assert.assertNull
import org.junit.Assert.assertThrows
import org.junit.Assert.assertTrue
import org.junit.Test

/**
 * Connect links against contracts/fixtures/mobile-connect-links-v1.json, the
 * fixture the plugin's server, WordPress page and landing page are tested with,
 * and since plugin 0.1.230 the iPhone/iPad web app codes made on the same route.
 */
class ConnectLinkContractTest {
    private val fixture = JSONObject(Files.readString(findRepositoryFile("contracts/fixtures/mobile-connect-links-v1.json")))
    private val server = fixture.getString("server")
    private val code = fixture.getString("code")

    /** Plugin 0.1.230's combined links and codes, where WordPress decides the kind from the person. */
    private val combined = fixture.getJSONObject("combined")

    @Test
    fun `the link and the app link from the connect page both make a participant connection`() {
        val expected = PairingDetails(server = server, pairingCode = code, mode = DeviceMode.PARTICIPANT)
        assertEquals(expected, PairingPayloadParser.fromConnectLink(fixture.getString("link")))
        assertEquals(expected, PairingPayloadParser.fromConnectLink(fixture.getString("appLink")))
        assertEquals(expected, PairingPayloadParser.fromConnectLink("  ${fixture.getString("link")}\n"))
        assertTrue(PairingPayloadParser.isConnectLink(fixture.getString("link")))
        assertTrue(PairingPayloadParser.isConnectLink(fixture.getString("appLink")))
        assertFalse(PairingPayloadParser.isConnectLink("""{"version":2}"""))
    }

    @Test
    fun `a pasted link without the trailing slash and on another port still names its own website`() {
        val link = "https://example.test:8443/clm/connect#c=$code&r=%2Fwp-json%2Fclm-mobile%2Fv1"
        assertEquals(
            "https://example.test:8443/wp-json/clm-mobile/v1",
            PairingPayloadParser.fromConnectLink(link).server,
        )
    }

    @Test
    fun `an administrator's link and the app link the connect page makes of it both make a WordPress account connection`() {
        val adminCode = combined.getString("adminCode")
        val expected = PairingDetails(server = server, pairingCode = adminCode, mode = DeviceMode.ADMIN)
        val link = combined.getJSONObject("createdAdminLink").getString("url")
        val appLink = combined.getString("adminAppLink")

        assertEquals(expected, PairingPayloadParser.fromConnectLink(link))
        assertEquals(expected, PairingPayloadParser.fromConnectLink(appLink))
        assertTrue(PairingPayloadParser.isConnectLink(link))
        assertTrue(PairingPayloadParser.isConnectLink(appLink))
        // In any order, and in a pasted link without the trailing slash.
        assertEquals(
            expected,
            PairingPayloadParser.fromConnectLink("https://example.test/clm/connect#m=a&r=%2Fwp-json%2Fclm-mobile%2Fv1&c=$adminCode"),
        )
        assertEquals(
            expected,
            PairingPayloadParser.fromConnectLink(
                "CONGREGATION-ASSISTANT://CONNECT?mode=admin&code=$adminCode&server=https%3A%2F%2Fexample.test%2Fwp-json%2Fclm-mobile%2Fv1",
            ),
        )
        // The mark goes after "#" with the code: one a messaging app adds to the query counts for nothing.
        assertEquals(
            DeviceMode.PARTICIPANT,
            PairingPayloadParser.fromConnectLink(fixture.getString("link").replace("/clm/connect/#", "/clm/connect/?m=a#")).mode,
        )
        // A publisher's link, as a 0.1.230 plugin makes it for a new app, stays a participant connection.
        assertEquals(
            PairingDetails(server = server, pairingCode = code, mode = DeviceMode.PARTICIPANT),
            PairingPayloadParser.fromConnectLink(combined.getJSONObject("createdPublisherLink").getString("url")),
        )
        // The code is never printed.
        assertFalse(PairingPayloadParser.fromConnectLink(appLink).toString().contains(adminCode))
    }

    @Test
    fun `a query a messaging app added to a pasted link is ignored`() {
        val link = fixture.getString("link")
        assertEquals(
            PairingPayloadParser.fromConnectLink(link),
            PairingPayloadParser.fromConnectLink(link.replace("/clm/connect/#", "/clm/connect/?fbclid=abc&x=1#")),
        )
    }

    @Test
    fun `changed, incomplete or foreign links are refused`() {
        val link = fixture.getString("link")
        val appLink = fixture.getString("appLink")
        val encodedServer = "https%3A%2F%2Fexample.test%2Fwp-json%2Fclm-mobile%2Fv1"
        val refused = listOf(
            "",
            "not a link",
            link.replace("https://", "http://"),
            link.replace("/clm/connect/", "/clm/app/"),
            link.replace("https://", "https://user@"),
            "https://example.test/clm/connect/#c=$code",
            "https://example.test/clm/connect/#c=${code.drop(1)}&r=%2Fwp-json%2Fclm-mobile%2Fv1",
            // An administrator's link is marked m=a after "#", and nothing else.
            "https://example.test/clm/connect/#c=$code&r=%2Fwp-json%2Fclm-mobile%2Fv1&mode=admin",
            "https://example.test/clm/connect/#c=$code&r=%2Fwp-json%2Fclm-mobile%2Fv1&m=admin",
            "https://example.test/clm/connect/#c=$code&r=%2Fwp-json%2Fclm-mobile%2Fv1&m=A",
            "https://example.test/clm/connect/#c=$code&r=%2Fwp-json%2Fclm-mobile%2Fv1&m=p",
            "https://example.test/clm/connect/#c=$code&r=%2Fwp-json%2Fclm-mobile%2Fv1&m=",
            "https://example.test/clm/connect/#c=$code&r=%2Fwp-json%2Fclm-mobile%2Fv1&m=a&m=a",
            "https://example.test/clm/connect/#c=$code&r=%2Fwp-json%2Fclm-mobile%2Fv1&m=a&x=1",
            "https://example.test/clm/connect/?m=a#c=$code&r=%2Fwp-json%2Fclm-mobile%2Fv1&m=b",
            "https://example.test/clm/connect/#c=$code&m=a",
            "https://example.test/clm/connect/#c=$code&c=$code&r=%2Fwp-json%2Fclm-mobile%2Fv1",
            // The REST path must stay on the link's own website.
            "https://example.test/clm/connect/#c=$code&r=%2F%2Fevil.example%2Fwp-json%2Fclm-mobile%2Fv1",
            "https://example.test/clm/connect/#c=$code&r=%2Fwp-json%2Fother%2Fv1",
            "https://example.test/clm/connect/#c=$code+&r=%2Fwp-json%2Fclm-mobile%2Fv1",
            "https://example.test/clm/connect/#c=$code&r=%ZZ",
            appLink.replace("://connect?", "://my-assignments?"),
            appLink.replace("://connect?", "://connect/today?"),
            appLink.replace("://connect?", "://connect:1?"),
            "$appLink#fragment",
            "congregation-assistant://connect?code=$code",
            "congregation-assistant://connect?server=${encodedServer.replace("https", "http")}&code=$code",
            // And its app link mode=admin, and nothing else.
            "congregation-assistant://connect?server=$encodedServer&code=$code&mode=participant",
            "congregation-assistant://connect?server=$encodedServer&code=$code&mode=ADMIN",
            "congregation-assistant://connect?server=$encodedServer&code=$code&mode=",
            "congregation-assistant://connect?server=$encodedServer&code=$code&mode=admin&mode=admin",
            "congregation-assistant://connect?server=$encodedServer&code=$code&m=a",
            "congregation-assistant://connect?server=$encodedServer&code=$code&mode=admin&x=1",
            "congregation-assistant://connect?server=$encodedServer&mode=admin",
            "congregation-assistant://connect?server=$encodedServer&code=$code&mode=admin#m=a",
            "congregation-assistant://my-assignments/today",
            "javascript:alert(1)",
            "intent://connect?server=$encodedServer&code=$code#Intent;scheme=congregation-assistant;end",
            link.replace("#", " #"),
            link + "x".repeat(1100),
        )
        for (candidate in refused) {
            assertThrows(candidate, IllegalArgumentException::class.java) {
                PairingPayloadParser.fromConnectLink(candidate)
            }
        }
    }

    @Test
    fun `the overview reads every status the server sends and nothing else`() {
        val overview = JsonCodec.connectLinkOverview(fixture.getJSONObject("overview").toString())

        assertEquals(listOf("participant-1", "participant-2"), overview.people.map(ConnectLinkPerson::id))
        assertEquals("Group 1", overview.people.first().groupLabel)
        assertEquals(
            listOf(ConnectLinkStatus.WAITING, ConnectLinkStatus.USED, ConnectLinkStatus.REVOKED, ConnectLinkStatus.EXPIRED),
            overview.links.map(ConnectLink::status),
        )
        val used = overview.links[1]
        assertEquals("2030-01-01 09:20:00", used.usedAt)
        assertEquals("Chris Coordinator", overview.links[2].revokedByName)
        assertNull(overview.links[3].createdByName)

        val unknownStatus = JSONObject(fixture.getJSONObject("overview").toString()).also {
            it.getJSONArray("links").getJSONObject(0).put("status", "surprise")
        }
        assertThrows(IllegalArgumentException::class.java) { JsonCodec.connectLinkOverview(unknownStatus.toString()) }
        val badTime = JSONObject(fixture.getJSONObject("overview").toString()).also {
            it.getJSONArray("links").getJSONObject(0).put("expiresAt", "tomorrow")
        }
        assertThrows(IllegalArgumentException::class.java) { JsonCodec.connectLinkOverview(badTime.toString()) }
        val duplicate = JSONObject(fixture.getJSONObject("overview").toString()).also {
            val links = it.getJSONArray("links")
            links.put(JSONObject(links.getJSONObject(0).toString()))
        }
        assertThrows(IllegalArgumentException::class.java) { JsonCodec.connectLinkOverview(duplicate.toString()) }
        assertThrows(IllegalArgumentException::class.java) { JsonCodec.connectLinkOverview("""{"people":[]}""") }
        // A WordPress display name may be up to 250 characters.
        val longName = JSONObject(fixture.getJSONObject("overview").toString()).also {
            it.getJSONArray("links").getJSONObject(0).put("createdByName", "N".repeat(250))
        }
        assertEquals("N".repeat(250), JsonCodec.connectLinkOverview(longName.toString()).links.first().createdByName)
    }

    @Test
    fun `a created link is read exactly and never printed`() {
        val created = JsonCodec.createdConnectLink(fixture.getJSONObject("created").toString())

        assertEquals(fixture.getString("link"), created.url)
        assertEquals("Jordan Ellis", created.participantName)
        assertEquals("2030-01-02 12:00:00", created.expiresAt)
        assertFalse(created.toString().contains(code))
        assertFalse(created.toString().contains("Jordan"))
        assertFalse(PairingPayloadParser.fromConnectLink(created.url).toString().contains(code))

        val extra = JSONObject(fixture.getJSONObject("created").toString()).put("pairingCode", code)
        assertThrows(IllegalArgumentException::class.java) { JsonCodec.createdConnectLink(extra.toString()) }
        val missing = JSONObject(fixture.getJSONObject("created").toString()).also { it.remove("url") }
        assertThrows(IllegalArgumentException::class.java) { JsonCodec.createdConnectLink(missing.toString()) }
        // The answer to the participant alone is only ever a publisher's link, without kind or device.
        assertEquals(ConnectKind.PUBLISHER, created.kind)
        assertNull(created.roleLabel)
        for (key in listOf("createdPublisherLink", "createdAdminLink")) {
            assertThrows(key, IllegalArgumentException::class.java) {
                JsonCodec.createdConnectLink(combined.getJSONObject(key).toString())
            }
        }
    }

    @Test
    fun `a link asked for with its device is read exactly, a publisher's or an administrator's with its role`() {
        val publisher = JsonCodec.createdAndroidLink(combined.getJSONObject("createdPublisherLink").toString())
        assertEquals(fixture.getString("link"), publisher.url)
        assertEquals("Jordan Ellis", publisher.participantName)
        assertEquals(ConnectKind.PUBLISHER, publisher.kind)
        assertNull(publisher.roleLabel)

        val admin = JsonCodec.createdAndroidLink(combined.getJSONObject("createdAdminLink").toString())
        assertEquals("3c2b1a09-8f7e-4d6c-9b5a-4e3d2c1b0a99", admin.id)
        assertEquals(combined.getJSONObject("createdAdminLink").getString("url"), admin.url)
        assertEquals("2030-01-02 12:30:00", admin.expiresAt)
        assertEquals("Sam Secretary", admin.participantName)
        assertEquals(ConnectKind.ADMINISTRATOR, admin.kind)
        assertEquals("Secretary", admin.roleLabel)
        assertFalse(admin.toString().contains(combined.getString("adminCode")))
        assertFalse(admin.toString().contains("Sam"))

        fun changed(key: String, edit: (JSONObject) -> Unit) =
            JSONObject(combined.getJSONObject(key).toString()).also(edit).toString()
        val refused = listOf(
            // The answer to the participant alone is not the answer to a request naming the device.
            fixture.getJSONObject("created").toString(),
            changed("createdPublisherLink") { it.remove("clientType") },
            changed("createdPublisherLink") { it.put("clientType", "web") },
            changed("createdPublisherLink") { it.put("clientType", JSONObject.NULL) },
            changed("createdPublisherLink") { it.remove("kind") },
            changed("createdPublisherLink") { it.put("kind", "participant") },
            changed("createdPublisherLink") { it.put("kind", "Publisher") },
            changed("createdPublisherLink") { it.put("kind", JSONObject.NULL) },
            // A publisher's link has no role; an administrator's must say it.
            changed("createdPublisherLink") { it.put("roleLabel", "Secretary") },
            changed("createdAdminLink") { it.remove("roleLabel") },
            changed("createdAdminLink") { it.put("roleLabel", " ") },
            changed("createdAdminLink") { it.put("roleLabel", JSONObject.NULL) },
            changed("createdAdminLink") { it.put("roleLabel", 7) },
            changed("createdAdminLink") { it.put("roleLabel", "R".repeat(65)) },
            changed("createdAdminLink") { it.put("roleLabel", "Secre\ntary") },
            changed("createdAdminLink") { it.put("kind", "admin") },
            changed("createdAdminLink") { it.put("mode", "admin") },
            changed("createdAdminLink") { it.put("pairingCode", combined.getString("adminCode")) },
            changed("createdAdminLink") { it.remove("url") },
            changed("createdAdminLink") { it.put("expiresAt", "tomorrow") },
            changed("createdAdminLink") { it.put("id", "../revoke") },
        )
        for (candidate in refused) {
            assertThrows(candidate, IllegalArgumentException::class.java) { JsonCodec.createdAndroidLink(candidate) }
        }
        // A role of up to 64 characters is read, trimmed.
        assertEquals("R".repeat(64), JsonCodec.createdAndroidLink(changed("createdAdminLink") { it.put("roleLabel", " ${"R".repeat(64)} ") }).roleLabel)
        // Nor is a code read as a link, or a link as a code.
        assertThrows(IllegalArgumentException::class.java) { JsonCodec.createdAndroidLink(combined.getJSONObject("createdAdminWeb").toString()) }
        assertThrows(IllegalArgumentException::class.java) { JsonCodec.createdWebCode(combined.getJSONObject("createdAdminLink").toString()) }
    }

    @Test
    fun `an administrator's web code is read exactly with its role, and shared in the same words as a publisher's`() {
        val created = JsonCodec.createdWebCode(combined.getJSONObject("createdAdminWeb").toString())

        assertEquals("5e4d3c2b-1a09-4f8e-8d7c-6b5a4e3d2c1b", created.id)
        assertEquals("4HJ8K2MP7QRT", created.code)
        assertEquals("4HJ8-K2MP-7QRT", created.groupedCode)
        assertEquals("https://example.test/clm/app/", created.appUrl)
        assertEquals("Sam Secretary", created.participantName)
        assertEquals(ConnectKind.ADMINISTRATOR, created.kind)
        assertEquals("Secretary", created.roleLabel)
        assertFalse(created.toString().contains("4HJ8"))
        val text = za.org.congregationassistant.ui.screens.webCodeShareText(created)
        assertEquals(combined.getString("adminShareTextFromAndroid"), text)
        // The web app's code box finds the code in it, as in a publisher's, also in plugin 0.1.299 and older.
        val paste = Regex("one-time code:\\s*([^\\r\\n]+)", RegexOption.IGNORE_CASE)
        assertEquals("4HJ8-K2MP-7QRT", paste.find(text)?.groupValues?.get(1))

        fun changed(edit: (JSONObject) -> Unit) = JSONObject(combined.getJSONObject("createdAdminWeb").toString()).also(edit).toString()
        for (candidate in listOf(
            changed { it.remove("roleLabel") },
            changed { it.put("roleLabel", "") },
            changed { it.remove("kind") },
            changed { it.put("kind", "publisher") },
            changed { it.put("kind", "administrator ") },
            changed { it.put("clientType", "android") },
        )) {
            assertThrows(candidate, IllegalArgumentException::class.java) { JsonCodec.createdWebCode(candidate) }
        }
    }

    @Test
    fun `since plugin 0_1_230 each row says which app it is for and the overview whether codes are offered`() {
        val overview = JsonCodec.connectLinkOverview(fixture.getJSONObject("overviewSince0_1_230").toString())

        assertTrue(overview.webCodes)
        assertEquals(
            listOf(
                ConnectClientType.ANDROID,
                ConnectClientType.WEB,
                ConnectClientType.ANDROID,
                ConnectClientType.ANDROID,
                ConnectClientType.ANDROID,
            ),
            overview.links.map(ConnectLink::clientType),
        )
        val code = overview.links.single { it.id == "code-waiting" }
        assertEquals(ConnectLinkStatus.WAITING, code.status)
        assertEquals("Alex Mokoena", code.participantName)

        // Saying webCodes at all is what marks a plugin that decides the kind and takes clientType.
        assertTrue(overview.decidesKind)

        // An older plugin sends neither: no codes are offered, and every row is an Android link,
        // a publisher's. It is never sent clientType.
        val older = JsonCodec.connectLinkOverview(fixture.getJSONObject("overview").toString())
        assertFalse(older.webCodes)
        assertFalse(older.decidesKind)
        assertTrue(older.links.all { it.clientType == ConnectClientType.ANDROID })
        assertTrue(older.links.all { it.kind == ConnectKind.PUBLISHER && it.roleLabel == null })
        assertTrue(older.people.all { it.kind == ConnectKind.PUBLISHER && it.available && it.reason == null && it.roleLabel == null })
        // So does a null.
        val nulls = JSONObject(fixture.getJSONObject("overviewSince0_1_230").toString()).also {
            it.put("webCodes", JSONObject.NULL)
            it.getJSONArray("links").getJSONObject(1).put("clientType", JSONObject.NULL)
        }
        val readNulls = JsonCodec.connectLinkOverview(nulls.toString())
        assertFalse(readNulls.webCodes)
        assertFalse(readNulls.decidesKind)
        assertEquals(ConnectClientType.ANDROID, readNulls.links[1].clientType)
        // A site that can't serve the web app offers no codes, but its plugin still decides the kind.
        val noCodes = JsonCodec.connectLinkOverview(
            JSONObject(fixture.getJSONObject("overviewSince0_1_230").toString()).put("webCodes", false).toString(),
        )
        assertFalse(noCodes.webCodes)
        assertTrue(noCodes.decidesKind)
    }

    @Test
    fun `the combined list reads each person's kind, role and whether this phone may connect them, and each row's kind`() {
        val overview = JsonCodec.connectLinkOverview(combined.getJSONObject("overviewAsSecretary").toString())

        assertTrue(overview.webCodes)
        assertTrue(overview.decidesKind)
        assertEquals(
            listOf(ConnectKind.PUBLISHER, ConnectKind.PUBLISHER, ConnectKind.ADMINISTRATOR, ConnectKind.ADMINISTRATOR),
            overview.people.map(ConnectLinkPerson::kind),
        )
        assertEquals(listOf(null, null, "Secretary", "Coordinator"), overview.people.map(ConnectLinkPerson::roleLabel))
        assertEquals(listOf(true, true, true, false), overview.people.map(ConnectLinkPerson::available))
        assertEquals(
            listOf(null, null, null, "Only the Coordinator can connect another administrator's app."),
            overview.people.map(ConnectLinkPerson::reason),
        )
        val adminLink = overview.links.first()
        assertEquals("admin-link-waiting", adminLink.id)
        assertEquals(ConnectKind.ADMINISTRATOR, adminLink.kind)
        assertEquals("Secretary", adminLink.roleLabel)
        assertEquals(ConnectClientType.ANDROID, adminLink.clientType)
        assertTrue(overview.links.drop(1).all { it.kind == ConnectKind.PUBLISHER && it.roleLabel == null })
        assertEquals(ConnectClientType.WEB, overview.links.single { it.id == "code-waiting" }.clientType)
    }

    @Test
    fun `what WordPress adds for showing never fails the list, and only a plain true or nothing makes a person available`() {
        fun person(edit: (JSONObject) -> Unit): ConnectLinkPerson {
            val sent = JSONObject(combined.getJSONObject("overviewAsSecretary").toString()).also {
                edit(it.getJSONArray("people").getJSONObject(2))
            }
            val overview = JsonCodec.connectLinkOverview(sent.toString())
            assertEquals(4, overview.people.size)
            assertEquals(6, overview.links.size)
            return overview.people[2]
        }
        // A kind from a newer plugin is not named; a missing or null kind is a publisher's.
        for (unknown in listOf<Any>("owner", "", "ADMINISTRATOR", 7, JSONObject(), true)) {
            assertEquals(unknown.toString(), ConnectKind.OTHER, person { it.put("kind", unknown) }.kind)
        }
        assertEquals(ConnectKind.PUBLISHER, person { it.remove("kind") }.kind)
        assertEquals(ConnectKind.PUBLISHER, person { it.put("kind", JSONObject.NULL) }.kind)
        // Only an administrator has a role; one that can't be shown is left out.
        assertNull(person { it.put("kind", "publisher") }.roleLabel)
        for (odd in listOf<Any>(7, "", "  ", "R".repeat(65), "Secre\u0000tary", JSONObject.NULL)) {
            assertNull(odd.toString(), person { it.put("roleLabel", odd) }.roleLabel)
        }
        assertEquals("Secretary", person { it.put("roleLabel", "  Secretary ") }.roleLabel)
        // Missing (an older plugin) is available; anything but a plain true is not.
        assertTrue(person { it.remove("available") }.available)
        for (odd in listOf<Any>(false, "true", 1, JSONObject.NULL, JSONObject())) {
            assertFalse(odd.toString(), person { it.put("available", odd) }.available)
        }
        // The reason shows only beside someone unavailable, and only when it can be shown.
        assertNull(person { it.put("reason", "Not now.") }.reason)
        val unavailable = person {
            it.put("available", false)
            it.put("reason", "  Not from this phone. ")
        }
        assertEquals("Not from this phone.", unavailable.reason)
        for (odd in listOf<Any>(7, "", "x".repeat(301), "Line\none", JSONObject.NULL)) {
            assertNull(odd.toString(), person {
                it.put("available", false)
                it.put("reason", odd)
            }.reason)
        }
        // A row's kind and role are read the same way.
        val rows = JSONObject(combined.getJSONObject("overviewAsSecretary").toString()).also {
            val links = it.getJSONArray("links")
            links.getJSONObject(0).put("roleLabel", 12)
            links.getJSONObject(1).put("kind", "owner")
            links.getJSONObject(2).remove("kind")
        }
        val read = JsonCodec.connectLinkOverview(rows.toString())
        assertEquals(ConnectKind.ADMINISTRATOR, read.links[0].kind)
        assertNull(read.links[0].roleLabel)
        assertEquals(ConnectKind.OTHER, read.links[1].kind)
        assertEquals(ConnectKind.PUBLISHER, read.links[2].kind)
    }

    @Test
    fun `a kind of row from a newer plugin is listed without a name and the rest still show`() {
        for (unknown in listOf<Any>("ios", "", "WEB", 7, JSONObject(), true)) {
            val newer = JSONObject(fixture.getJSONObject("overviewSince0_1_230").toString()).also {
                it.getJSONArray("links").getJSONObject(1).put("clientType", unknown)
            }
            val overview = JsonCodec.connectLinkOverview(newer.toString())
            assertEquals(unknown.toString(), 5, overview.links.size)
            assertEquals(unknown.toString(), ConnectClientType.OTHER, overview.links[1].clientType)
            assertEquals(ConnectClientType.ANDROID, overview.links[0].clientType)
        }
        // Only a plain true offers codes. Anything else reads as no, and the list (which is also
        // the answer to a revoke) still shows with every Revoke button.
        for (odd in listOf<Any>("true", 1, JSONObject(), org.json.JSONArray().put(true))) {
            val sent = JSONObject(fixture.getJSONObject("overviewSince0_1_230").toString()).put("webCodes", odd)
            val overview = JsonCodec.connectLinkOverview(sent.toString())
            assertFalse(odd.toString(), overview.webCodes)
            // Nor is a plugin that sends something odd told the device.
            assertFalse(odd.toString(), overview.decidesKind)
            assertEquals(odd.toString(), 5, overview.links.size)
            assertEquals(odd.toString(), 2, overview.links.count { it.status == ConnectLinkStatus.WAITING })
        }
    }

    @Test
    fun `a created web app code is read exactly, shown grouped and never printed`() {
        val created = JsonCodec.createdWebCode(fixture.getJSONObject("createdWeb").toString())

        assertEquals("6b1d9e2f-3c4a-4b5d-8e6f-7a8b9c0d1e2f", created.id)
        assertEquals("7KQ4M9X2B6TD", created.code)
        assertEquals("7KQ4-M9X2-B6TD", created.groupedCode)
        assertEquals("https://example.test/clm/app/", created.appUrl)
        assertEquals("2030-01-02 12:00:00", created.expiresAt)
        assertEquals("Jordan Ellis", created.participantName)
        assertEquals(ConnectKind.PUBLISHER, created.kind)
        assertNull(created.roleLabel)
        assertFalse(created.toString().contains("7KQ4"))
        assertFalse(created.toString().contains("Jordan"))

        fun changed(edit: (JSONObject) -> Unit) = JSONObject(fixture.getJSONObject("createdWeb").toString()).also(edit).toString()
        val refused = listOf(
            changed { it.put("pairingCode", "7KQ4M9X2B6TD") },
            changed { it.remove("appUrl") },
            changed { it.remove("clientType") },
            // Plugin 0.1.230 always says whose code it made.
            changed { it.remove("kind") },
            changed { it.put("kind", JSONObject.NULL) },
            changed { it.put("kind", "participant") },
            changed { it.put("roleLabel", "Secretary") },
            changed { it.put("kind", "administrator") },
            changed { it.put("clientType", "android") },
            changed { it.put("clientType", JSONObject.NULL) },
            changed { it.put("code", "7KQ4-M9X2-B6TD") },
            changed { it.put("code", "7kq4m9x2b6td") },
            changed { it.put("code", "7KQ4M9X2B6T") },
            changed { it.put("code", "7KQ4M9X2B6TDX") },
            // Crockford's alphabet has no I, L, O or U.
            changed { it.put("code", "7KQ4M9X2B6TI") },
            changed { it.put("code", "7KQ4M9X2B6TL") },
            changed { it.put("code", "7KQ4M9X2B6TO") },
            changed { it.put("code", "7KQ4M9X2B6TU") },
            changed { it.put("code", 123456789012L) },
            changed { it.put("expiresAt", "tomorrow") },
            changed { it.put("participantName", " ") },
            changed { it.put("id", "../revoke") },
            changed { it.put("appUrl", "https://example.test/" + "a".repeat(1100)) },
        )
        for (candidate in refused) {
            assertThrows(candidate, IllegalArgumentException::class.java) { JsonCodec.createdWebCode(candidate) }
        }
        // Each answer is read only as what was asked for.
        assertThrows(IllegalArgumentException::class.java) {
            JsonCodec.createdWebCode(fixture.getJSONObject("created").toString())
        }
        assertThrows(IllegalArgumentException::class.java) {
            JsonCodec.createdConnectLink(fixture.getJSONObject("createdWeb").toString())
        }
    }

    @Test
    fun `the shared or copied message is the fixture's, and an older site's Paste finds only the code in it`() {
        val created = JsonCodec.createdWebCode(fixture.getJSONObject("createdWeb").toString())
        val text = za.org.congregationassistant.ui.screens.webCodeShareText(created)

        assertEquals(fixture.getString("iphoneShareTextFromAndroid"), text)
        // Paste in the web app of plugin 0.1.299 and older reads only /one-time code:\s*([^\r\n]+)/i;
        // newer ones read /(?:connection|one-time) code:\s*([^\r\n]+)/i.
        val paste = Regex("one-time code:\\s*([^\\r\\n]+)", RegexOption.IGNORE_CASE)
        assertEquals("7KQ4-M9X2-B6TD", paste.find(text)?.groupValues?.get(1))
        val codeLine = Regex("(?:connection|one-time) code:", RegexOption.IGNORE_CASE)
        assertEquals(1, text.lines().count { codeLine.containsMatchIn(it) })
        // Only the words before the code differ from the message WordPress and the web app make.
        val copy = fixture.getJSONObject("onboardingCopy")
        assertEquals(
            fixture.getString("iphoneShareText").replace(copy.getString("webCodeFieldPrefix"), copy.getString("legacyWebCodeFieldPrefix")),
            text,
        )
        assertTrue(text.contains("Web app address: https://example.test/clm/app/\n"))
        assertFalse(text.contains("Jordan"))
    }

    @Test
    fun `Android onboarding labels and web-code copy match the shared onboardingCopy contract fixture`() {
        val copy = fixture.getJSONObject("onboardingCopy")
        assertEquals(copy.getString("webCodeLabel"), za.org.congregationassistant.ui.screens.WEB_CODE_LABEL)
        assertEquals(copy.getString("webCodeHowTo"), za.org.congregationassistant.ui.screens.WEB_CODE_HOW_TO)
        assertEquals(copy.getString("webCodeExpiryText"), za.org.congregationassistant.ui.screens.WEB_CODE_EXPIRY_TEXT)
        assertEquals(copy.getString("adminModeLabel"), za.org.congregationassistant.ui.screens.ADMIN_MODE_LABEL)
        assertEquals(copy.getString("adminConnectionHeading"), za.org.congregationassistant.ui.screens.ADMIN_CONNECTION_HEADING)
        assertEquals(copy.getString("participantModeLabel"), za.org.congregationassistant.ui.screens.PARTICIPANT_MODE_LABEL)
        assertEquals(copy.getString("participantConnectionHeading"), za.org.congregationassistant.ui.screens.PARTICIPANT_CONNECTION_HEADING)

        val created = JsonCodec.createdWebCode(fixture.getJSONObject("createdWeb").toString())
        assertEquals(
            "${copy.getString("webCodeLabel")}: 7 K Q 4, M 9 X 2, B 6 T D",
            za.org.congregationassistant.ui.screens.webCodeSpokenLabel(created),
        )
    }

    @Test
    fun `a web app address counts only on the phone's own site, as a link's page does`() {
        val site = PairingPayloadParser.siteOf(server)
        assertEquals("example.test", site)
        assertEquals(site, PairingPayloadParser.siteOfWebApp("https://example.test/clm/app/"))
        assertEquals(site, PairingPayloadParser.siteOfWebApp("HTTPS://Example.TEST:443/clm/app/"))
        // WordPress in a folder of the site.
        assertEquals(site, PairingPayloadParser.siteOfWebApp("https://example.test/congregation/clm/app/"))
        assertEquals("example.test:8443", PairingPayloadParser.siteOfWebApp("https://example.test:8443/clm/app/"))
        assertEquals("[2001:db8::1]", PairingPayloadParser.siteOfWebApp("https://[2001:db8::1]/clm/app/"))
        val refused = listOf(
            "",
            "example.test/clm/app/",
            "http://example.test/clm/app/",
            "https://user@example.test/clm/app/",
            "https://example.test/clm/app/#c=7KQ4M9X2B6TD",
            "https://example.test/clm/%61pp/",
            "https://example.test/clm/../app/",
            "https://example.test/clm/app/ ",
            " https://example.test/clm/app/",
            "https://example.test/clm/\napp/",
            "https:///clm/app/",
            "https://example.test:0/clm/app/",
            "https://example.test:70000/clm/app/",
            "javascript:alert(1)",
            "https://example.test/" + "a".repeat(1100),
        )
        for (candidate in refused) {
            assertNull(candidate, PairingPayloadParser.siteOfWebApp(candidate))
        }
        // Another site never matches, however close.
        assertNotEquals(site, PairingPayloadParser.siteOfWebApp("https://example.test.evil.example/clm/app/"))
        assertNotEquals(site, PairingPayloadParser.siteOfWebApp("https://example.test:8443/clm/app/"))
    }

    @Test
    fun `a code is asked for with exactly the fixture's request and must come back made`() = runBlocking {
        val requests = mutableListOf<MobileHttpRequest>()
        val client = client(requests) { MobileHttpResponse(201, fixture.getJSONObject("createdWeb").toString()) }

        val created = client.createWebCode("participant-1")

        assertEquals("7KQ4M9X2B6TD", created.code)
        val request = requests.single()
        assertEquals("POST", request.method)
        assertEquals("$server/connect-links", request.url)
        assertEquals(
            CanonicalJson.encode(jsonValue(fixture.getJSONObject("webRequest"))),
            request.body.toString(Charsets.UTF_8),
        )
        // A link for an older plugin is still asked for with the participant alone, as it requires.
        val linkRequests = mutableListOf<MobileHttpRequest>()
        client(linkRequests) { MobileHttpResponse(201, fixture.getJSONObject("created").toString()) }
            .createConnectLink("participant-1", namesDevice = false)
        assertEquals("""{"participantId":"participant-1"}""", linkRequests.single().body.toString(Charsets.UTF_8))
        // An administrator's code is asked for the same way: WordPress decides from the person.
        val adminRequests = mutableListOf<MobileHttpRequest>()
        val admin = client(adminRequests) { MobileHttpResponse(201, combined.getJSONObject("createdAdminWeb").toString()) }
            .createWebCode("participant-3")
        assertEquals(ConnectKind.ADMINISTRATOR, admin.kind)
        assertEquals(
            CanonicalJson.encode(jsonValue(combined.getJSONObject("adminWebRequest"))),
            adminRequests.single().body.toString(Charsets.UTF_8),
        )

        // Anything but 201 Created is not taken as made.
        val ok = client(mutableListOf()) { MobileHttpResponse(200, fixture.getJSONObject("createdWeb").toString()) }
        assertThrows(ApiException::class.java) { runBlocking { ok.createWebCode("participant-1") } }
        // An ID that could change the address is never sent.
        val unsafe = mutableListOf<MobileHttpRequest>()
        for (id in listOf("", "../x", "a b", "p".repeat(65))) {
            assertThrows(id, IllegalArgumentException::class.java) {
                runBlocking { client(unsafe) { MobileHttpResponse(201, "{}") }.createWebCode(id) }
            }
        }
        assertTrue(unsafe.isEmpty())
    }

    @Test
    fun `a plugin that decides the kind is told the device, with exactly the fixture's requests`() = runBlocking {
        for ((request, answer) in listOf(
            "publisherLinkRequest" to "createdPublisherLink",
            "adminLinkRequest" to "createdAdminLink",
        )) {
            val requests = mutableListOf<MobileHttpRequest>()
            val sent = combined.getJSONObject(request)
            val created = client(requests) { MobileHttpResponse(201, combined.getJSONObject(answer).toString()) }
                .createConnectLink(sent.getString("participantId"), namesDevice = true)

            assertEquals(combined.getJSONObject(answer).getString("url"), created.url)
            val made = requests.single()
            assertEquals("POST", made.method)
            assertEquals("$server/connect-links", made.url)
            assertEquals(CanonicalJson.encode(jsonValue(sent)), made.body.toString(Charsets.UTF_8))
        }
        // WordPress's kind comes back with the link, for its card.
        val admin = client(mutableListOf()) { MobileHttpResponse(201, combined.getJSONObject("createdAdminLink").toString()) }
            .createConnectLink("participant-3", namesDevice = true)
        assertEquals(ConnectKind.ADMINISTRATOR, admin.kind)
        assertEquals("Secretary", admin.roleLabel)
        // Each request takes only its own answer: the old one isn't the new one's, nor the new the old's.
        for ((namesDevice, answer) in listOf(
            true to fixture.getJSONObject("created").toString(),
            false to combined.getJSONObject("createdPublisherLink").toString(),
            false to combined.getJSONObject("createdAdminLink").toString(),
        )) {
            val requests = mutableListOf<MobileHttpRequest>()
            val client = client(requests) { request ->
                if (request.url.endsWith("/revoke")) {
                    MobileHttpResponse(200, fixture.getJSONObject("overview").toString())
                } else {
                    MobileHttpResponse(201, answer)
                }
            }
            val failure = assertThrows(answer, ConnectLinkNotShownException::class.java) {
                runBlocking { client.createConnectLink("participant-1", namesDevice) }
            }
            assertEquals("WordPress’s answer couldn’t be read, so the new link was revoked. Try again.", failure.message)
            assertEquals(answer, 2, requests.size)
        }
    }

    @Test
    fun `a link that says otherwise than WordPress's answer about whose it is is revoked and never shown`() = runBlocking {
        fun changed(key: String, edit: (JSONObject) -> Unit) =
            JSONObject(combined.getJSONObject(key).toString()).also(edit).toString()
        val adminUrl = combined.getJSONObject("createdAdminLink").getString("url")
        val mismatched = listOf(
            // An administrator's link without its mark would pair as a publisher, and fail.
            true to changed("createdAdminLink") { it.put("url", adminUrl.removeSuffix("&m=a")) },
            // A publisher's link with the mark would ask for administrator pairing.
            true to changed("createdPublisherLink") { it.put("url", fixture.getString("link") + "&m=a") },
            // So would one made for the participant alone.
            false to JSONObject(fixture.getJSONObject("created").toString()).put("url", fixture.getString("link") + "&m=a").toString(),
        )
        for ((namesDevice, answer) in mismatched) {
            val requests = mutableListOf<MobileHttpRequest>()
            val client = client(requests) { request ->
                if (request.url.endsWith("/revoke")) {
                    MobileHttpResponse(200, fixture.getJSONObject("overview").toString())
                } else {
                    MobileHttpResponse(201, answer)
                }
            }
            val failure = assertThrows(answer, ConnectLinkNotShownException::class.java) {
                runBlocking { client.createConnectLink("participant-1", namesDevice) }
            }
            assertEquals("WordPress’s answer couldn’t be read, so the new link was revoked. Try again.", failure.message)
            assertEquals(answer, 2, requests.size)
            assertEquals("$server/connect-links/${JSONObject(answer).getString("id")}/revoke", requests[1].url)
        }
        // An administrator's link to another website is revoked like any other.
        val requests = mutableListOf<MobileHttpRequest>()
        val elsewhere = client(requests) { request ->
            if (request.url.endsWith("/revoke")) {
                MobileHttpResponse(200, fixture.getJSONObject("overview").toString())
            } else {
                MobileHttpResponse(201, changed("createdAdminLink") { it.put("url", adminUrl.replace("example.test", "evil.example")) })
            }
        }
        assertEquals(
            "The server returned a connect link for another website.",
            assertThrows(ConnectLinkNotShownException::class.java) {
                runBlocking { elsewhere.createConnectLink("participant-3", namesDevice = true) }
            }.message,
        )
        assertEquals("$server/connect-links/3c2b1a09-8f7e-4d6c-9b5a-4e3d2c1b0a99/revoke", requests[1].url)
        // An administrator's code whose web app is elsewhere too.
        val codeRequests = mutableListOf<MobileHttpRequest>()
        val codeElsewhere = client(codeRequests) { request ->
            if (request.url.endsWith("/revoke")) {
                MobileHttpResponse(200, fixture.getJSONObject("overview").toString())
            } else {
                MobileHttpResponse(201, changed("createdAdminWeb") { it.put("appUrl", "https://evil.example/clm/app/") })
            }
        }
        assertEquals(
            "The server returned a web app address for another website.",
            assertThrows(ConnectLinkNotShownException::class.java) {
                runBlocking { codeElsewhere.createWebCode("participant-3") }
            }.message,
        )
        assertEquals("$server/connect-links/5e4d3c2b-1a09-4f8e-8d7c-6b5a4e3d2c1b/revoke", codeRequests[1].url)
    }

    @Test
    fun `a code whose web app is on another site is revoked and never shown`() = runBlocking {
        val elsewhere = listOf(
            "https://evil.example/clm/app/",
            "https://example.test:8443/clm/app/",
            "http://example.test/clm/app/",
            "https://example.test/clm/app/#x",
        )
        for (appUrl in elsewhere) {
            val requests = mutableListOf<MobileHttpRequest>()
            val answer = JSONObject(fixture.getJSONObject("createdWeb").toString()).put("appUrl", appUrl).toString()
            val client = client(requests) { request ->
                if (request.url.endsWith("/revoke")) {
                    MobileHttpResponse(200, fixture.getJSONObject("overview").toString())
                } else {
                    MobileHttpResponse(201, answer)
                }
            }

            // Not shown, so the screen reads the list again to show it revoked.
            val failure = assertThrows(appUrl, ConnectLinkNotShownException::class.java) {
                runBlocking { client.createWebCode("participant-1") }
            }

            assertEquals("The server returned a web app address for another website.", failure.message)
            assertEquals(appUrl, 2, requests.size)
            assertEquals("$server/connect-links/6b1d9e2f-3c4a-4b5d-8e6f-7a8b9c0d1e2f/revoke", requests[1].url)
        }
        // A revoke that fails still says why the code wasn't shown.
        val client = client(mutableListOf()) { request ->
            if (request.url.endsWith("/revoke")) {
                MobileHttpResponse(500, """{"code":"clm_internal_error","message":"Down."}""")
            } else {
                MobileHttpResponse(201, JSONObject(fixture.getJSONObject("createdWeb").toString()).put("appUrl", "https://evil.example/clm/app/").toString())
            }
        }
        val failure = assertThrows(ConnectLinkNotShownException::class.java) { runBlocking { client.createWebCode("participant-1") } }
        assertEquals("The server returned a web app address for another website.", failure.message)
    }

    @Test
    fun `a new code or link whose answer can't be read is revoked, never shown, and said in plain words`() = runBlocking {
        fun changed(key: String, edit: (JSONObject) -> Unit) =
            JSONObject(fixture.getJSONObject(key).toString()).also(edit).toString()
        val revokedAnswer = fixture.getJSONObject("overview").toString()

        // Each of these still names what WordPress made, so it is revoked.
        val unreadable = listOf(
            changed("createdWeb") { it.put("pairingCode", "7KQ4M9X2B6TD") },
            changed("createdWeb") { it.put("code", "7kq4m9x2b6td") },
            changed("createdWeb") { it.put("code", "7KQ4-M9X2-B6TD") },
            changed("createdWeb") { it.put("clientType", "android") },
            changed("createdWeb") { it.put("expiresAt", "tomorrow") },
            changed("createdWeb") { it.put("appUrl", "https://example.test/" + "a".repeat(1100)) },
            // Whose it is must be said, with an administrator's role.
            changed("createdWeb") { it.remove("kind") },
            JSONObject(combined.getJSONObject("createdAdminWeb").toString()).also { it.remove("roleLabel") }.toString(),
            // A link made when a code was asked for.
            fixture.getJSONObject("created").toString(),
            combined.getJSONObject("createdAdminLink").toString(),
        )
        for (answer in unreadable) {
            val requests = mutableListOf<MobileHttpRequest>()
            val client = client(requests) { request ->
                if (request.url.endsWith("/revoke")) MobileHttpResponse(200, revokedAnswer) else MobileHttpResponse(201, answer)
            }

            val failure = assertThrows(answer, ConnectLinkNotShownException::class.java) {
                runBlocking { client.createWebCode("participant-1") }
            }

            assertEquals("WordPress’s answer couldn’t be read, so the new code was revoked. Try again.", failure.message)
            assertEquals(answer, 2, requests.size)
            assertEquals("$server/connect-links/${JSONObject(answer).getString("id")}/revoke", requests[1].url)
        }

        // An answer that names nothing plainly can't be revoked: the person is told what to look for.
        val nameless = listOf(
            "",
            "<html>Created</html>",
            "[${fixture.getJSONObject("createdWeb")}]",
            fixture.getJSONObject("createdWeb").toString() + "{}",
            changed("createdWeb") { it.remove("id") },
            changed("createdWeb") { it.put("id", "../revoke") },
            changed("createdWeb") { it.put("id", 7) },
        )
        for (answer in nameless) {
            val requests = mutableListOf<MobileHttpRequest>()
            val failure = assertThrows(answer, ConnectLinkNotShownException::class.java) {
                runBlocking { client(requests) { MobileHttpResponse(201, answer) }.createWebCode("participant-1") }
            }
            assertEquals(
                "WordPress’s answer couldn’t be read. If the new code is listed as waiting, revoke it, then try again.",
                failure.message,
            )
            assertEquals(answer, 1, requests.size)
        }

        // So is one whose revoke fails too.
        val failingRevoke = client(mutableListOf()) { request ->
            if (request.url.endsWith("/revoke")) {
                MobileHttpResponse(500, """{"code":"clm_internal_error","message":"Down."}""")
            } else {
                MobileHttpResponse(201, changed("createdWeb") { it.put("code", "7kq4m9x2b6td") })
            }
        }
        assertEquals(
            "WordPress’s answer couldn’t be read. If the new code is listed as waiting, revoke it, then try again.",
            assertThrows(ConnectLinkNotShownException::class.java) {
                runBlocking { failingRevoke.createWebCode("participant-1") }
            }.message,
        )

        // A link's answer is handled the same way.
        val linkRequests = mutableListOf<MobileHttpRequest>()
        val linkClient = client(linkRequests) { request ->
            if (request.url.endsWith("/revoke")) {
                MobileHttpResponse(200, revokedAnswer)
            } else {
                MobileHttpResponse(201, changed("created") { it.put("pairingCode", code) })
            }
        }
        assertEquals(
            "WordPress’s answer couldn’t be read, so the new link was revoked. Try again.",
            assertThrows(ConnectLinkNotShownException::class.java) {
                runBlocking { linkClient.createConnectLink("participant-1", namesDevice = false) }
            }.message,
        )
        assertEquals("$server/connect-links/0f7c1b2a-5d4e-4c3b-9a8f-7e6d5c4b3a21/revoke", linkRequests[1].url)
        // As is a link to another website.
        val elsewhere = client(mutableListOf()) { request ->
            if (request.url.endsWith("/revoke")) {
                MobileHttpResponse(200, revokedAnswer)
            } else {
                MobileHttpResponse(201, changed("created") { it.put("url", fixture.getString("link").replace("example.test", "evil.example")) })
            }
        }
        assertEquals(
            "The server returned a connect link for another website.",
            assertThrows(ConnectLinkNotShownException::class.java) {
                runBlocking { elsewhere.createConnectLink("participant-1", namesDevice = false) }
            }.message,
        )
    }

    @Test
    fun `the ID of an answer that can't be read is taken only when plain`() {
        val createdWeb = fixture.getJSONObject("createdWeb")
        assertEquals("6b1d9e2f-3c4a-4b5d-8e6f-7a8b9c0d1e2f", JsonCodec.createdConnectIdOrNull(createdWeb.toString()))
        assertEquals(
            "0f7c1b2a-5d4e-4c3b-9a8f-7e6d5c4b3a21",
            JsonCodec.createdConnectIdOrNull(fixture.getJSONObject("created").toString()),
        )
        for (answer in listOf("", "null", "{", "<html>", "[{\"id\":\"a\"}]", """{"id":"a"} {}""", """{"id":"a b"}""", """{"id":1}""", """{"id":"${"a".repeat(65)}"}""")) {
            assertNull(answer, JsonCodec.createdConnectIdOrNull(answer))
        }
    }

    private fun findRepositoryFile(relativePath: String): Path {
        val start = Path.of(System.getProperty("user.dir")).toAbsolutePath()
        return generateSequence(start) { it.parent }
            .map { it.resolve(relativePath) }
            .firstOrNull { Files.isRegularFile(it) }
            ?: error("Could not find shared contract fixture: $relativePath")
    }

    /** A fixture value as the plain maps and lists CanonicalJson encodes. */
    private fun jsonValue(value: Any?): Any? = when (value) {
        JSONObject.NULL, null -> null
        is JSONObject -> value.keys().asSequence().associateWith { jsonValue(value.get(it)) }
        is org.json.JSONArray -> (0 until value.length()).map { jsonValue(value.get(it)) }
        else -> value
    }

    /** A client connected to the fixture's site as the Coordinator's phone. */
    private fun client(
        requests: MutableList<MobileHttpRequest>,
        response: suspend (MobileHttpRequest) -> MobileHttpResponse,
    ): MobileApiClient = MobileApiClient(
        sessionStore = FixedSessionStore(
            MobileSession(
                server = server,
                deviceId = "device-1",
                mode = DeviceMode.ADMIN,
                scopes = listOf("schedule:read"),
                accessToken = "access-token",
                accessExpiresAt = "2030-01-01 00:15:00",
                refreshToken = "refresh-token",
                refreshExpiresAt = "2030-01-31 00:00:00",
            ),
        ),
        keyManager = NoKey,
        transport = { request ->
            requests += request
            response(request)
        },
    )

    private class FixedSessionStore(private var session: MobileSession?) : MobileSessionStore {
        private var recoveryReason: MobileRecoveryReason? = null

        override fun save(session: MobileSession) {
            this.session = session
        }

        override fun load(): MobileSession? = session

        override fun loadWithOwnership(): MobileSessionOwnership? = session?.let { MobileSessionOwnership(it, 1L) }

        override fun replaceIfOwned(ownership: MobileSessionOwnership, session: MobileSession): Boolean {
            if (ownership.session != this.session) return false
            this.session = session
            return true
        }

        override fun clear(deleteKey: Boolean) {
            session = null
        }

        override fun clearIfOwned(ownership: MobileSessionOwnership, deleteKey: Boolean): OwnedSessionClearResult {
            if (session == null) return OwnedSessionClearResult(ownershipMatched = false)
            clear(deleteKey)
            return OwnedSessionClearResult(ownershipMatched = true)
        }

        override fun recoveryRequiredReason(): MobileRecoveryReason? = recoveryReason

        override fun markRecoveryRequired(reason: MobileRecoveryReason): Boolean {
            recoveryReason = reason
            return true
        }

        override fun clearRecoveryRequired(reason: MobileRecoveryReason): Boolean {
            if (recoveryReason != reason) return false
            recoveryReason = null
            return true
        }

        override fun markRefreshStarted(ownership: MobileSessionOwnership): Boolean = ownership.session == session

        override fun cancelRefresh(ownership: MobileSessionOwnership): Boolean = session != null
    }

    private object NoKey : MobileSigningKey {
        override fun publicKeyBase64(mode: DeviceMode): String = "unused"

        override fun sign(bytes: ByteArray, mode: DeviceMode): ByteArray = ByteArray(64) { bytes.size.toByte() }

        override fun reset() = Unit
    }
}

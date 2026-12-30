package za.org.congregationassistant.ui.screens

import java.time.LocalDate
import java.time.ZoneId
import java.util.Locale
import org.junit.Assert.assertEquals
import org.junit.Assert.assertFalse
import org.junit.Assert.assertNull
import org.junit.Assert.assertTrue
import org.junit.Test
import za.org.congregationassistant.data.AppConnection
import za.org.congregationassistant.data.AppConnectionStatus
import za.org.congregationassistant.data.ConnectLink
import za.org.congregationassistant.data.ConnectLinkStatus
import za.org.congregationassistant.data.PublicTalk
import za.org.congregationassistant.data.PublicTalkHospitality
import za.org.congregationassistant.data.PublisherNotice
import za.org.congregationassistant.data.ScheduleTerminology
import za.org.congregationassistant.ui.appConnectionPerson
import za.org.congregationassistant.ui.appConnectionRevokedNotice

/** The words and sums of More > Requests, More > Connect and the hospitality summary. */
class AdminToolsTextTest {
    private val terminology = ScheduleTerminology(
        midweekMeetingLabel = "Thursday meeting",
        weekendMeetingLabel = "Sunday meeting",
    )

    private fun notice(id: String, kind: String, date: String, part: String = "Bible reading", role: String = "Student") =
        PublisherNotice(
            id = id,
            kind = kind,
            target = "meeting:$id",
            date = date,
            participantName = "Ada Example",
            part = part,
            role = role,
            reason = "",
            sentAt = "2030-01-07T09:00:00Z",
        )

    // ---- Requests ----

    @Test
    fun `open requests are grouped by the week of their part from the congregation's today`() {
        // Wednesday 9 January 2030: its week starts on Monday 7 January.
        val today = LocalDate.of(2030, 1, 9)
        val weeks = requestWeeks(
            listOf(
                notice("later", "midweek", "2030-01-31"),
                notice("next", "support", "2030-01-17"),
                notice("this", "midweek", "2030-01-10"),
                notice("sunday", "public_talk", "2030-01-13"),
                notice("broken", "service", "not a date"),
            ),
            today,
            Locale.UK,
        )
        assertEquals(listOf("This week", "Next week", "Week of 28 January", "Later"), weeks.map(RequestWeek::heading))
        assertEquals(listOf("this", "sunday"), weeks[0].notices.map(PublisherNotice::id))
        assertEquals(listOf("next"), weeks[1].notices.map(PublisherNotice::id))
        assertEquals(listOf("broken"), weeks[3].notices.map(PublisherNotice::id))
        assertEquals(emptyList<RequestWeek>(), requestWeeks(emptyList(), today))
    }

    @Test
    fun `parts in past weeks, from a copy saved on the phone, share one Earlier group`() {
        // Wednesday 23 January 2030; a saved copy still holds parts from two past weeks.
        val today = LocalDate.of(2030, 1, 23)
        val weeks = requestWeeks(
            listOf(
                notice("two-weeks-ago", "midweek", "2030-01-10"),
                notice("this", "midweek", "2030-01-24"),
                notice("last-week", "public_talk", "2030-01-20"),
                notice("last-week-too", "midweek", "2030-01-17"),
            ),
            today,
            Locale.UK,
        )
        assertEquals(listOf("Earlier", "This week"), weeks.map(RequestWeek::heading))
        assertEquals(listOf("two-weeks-ago", "last-week-too", "last-week"), weeks[0].notices.map(PublisherNotice::id))
        // The list keys every heading by its week: two past weeks once gave the same key and crashed the screen.
        assertEquals(weeks.size, weeks.map(RequestWeek::key).distinct().size)
        assertEquals(listOf("earlier", "2030-01-21"), weeks.map(RequestWeek::key))
    }

    @Test
    fun `counts by kind show every kind the account schedules, even with none open`() {
        val open = listOf(
            notice("a", "public_talk", "2030-01-13"),
            notice("b", "midweek", "2030-01-10"),
            notice("c", "public_talk", "2030-01-20"),
        )
        assertEquals(
            listOf("midweek" to 1, "service" to 0, "public_talk" to 2),
            requestCountsByKind(open, listOf("public_talk", "service", "midweek")),
        )
        // Before WordPress says which kinds, only those with a request show.
        assertEquals(listOf("midweek" to 1, "public_talk" to 2), requestCountsByKind(open, null))
        assertEquals(emptyList<Pair<String, Int>>(), requestCountsByKind(emptyList(), null))
    }

    @Test
    fun `a request names its part, or its kind, and how soon it is`() {
        assertEquals("Bible reading · Student", requestPartLabel("Bible reading", "Student", "midweek", terminology))
        assertEquals("Thursday meeting", requestPartLabel("", "", "midweek", terminology))
        assertEquals("Sunday meeting — Public talk", requestPartLabel(" ", "", "public_talk", terminology))
        val today = LocalDate.of(2030, 1, 9)
        assertEquals("Today", requestDueLabel("2030-01-09", today))
        assertEquals("Tomorrow", requestDueLabel("2030-01-10", today))
        assertEquals("In 8 days", requestDueLabel("2030-01-17", today))
        assertNull(requestDueLabel("2030-01-08", today))
        assertNull(requestDueLabel("soon", today))
    }

    @Test
    fun `send and handled times show in the phone's own time zone`() {
        val johannesburg = ZoneId.of("Africa/Johannesburg")
        assertEquals("Mon 7 Jan, 11:00", requestTimeLabel("2030-01-07T09:00:00Z", johannesburg, is24Hour = true, locale = Locale.UK))
        // The day-period marker's case differs between Java versions.
        assertEquals("mon 7 jan, 11:00 am", requestTimeLabel("2030-01-07T09:00:00Z", johannesburg, is24Hour = false, locale = Locale.UK)?.lowercase())
        assertNull(requestTimeLabel(null, johannesburg, is24Hour = true))
        assertNull(requestTimeLabel("2030-01-07 09:00:00", johannesburg, is24Hour = true))
    }

    // ---- Revoking: the second warning ----

    @Test
    fun `revoking goes ahead only once the name is typed, case, spacing and accents aside`() {
        assertTrue(revokeNameMatches("Jordan Ellis", "Jordan Ellis"))
        assertTrue(revokeNameMatches("  jordan   ELLIS ", "Jordan Ellis"))
        assertTrue(revokeNameMatches("Zoe Muller", "Zoë Müller"))
        assertTrue(revokeNameMatches("zoë müller", "Zoe Muller"))
        assertFalse(revokeNameMatches("Jordan", "Jordan Ellis"))
        assertFalse(revokeNameMatches("Jordan Elis", "Jordan Ellis"))
        assertFalse(revokeNameMatches("", "Jordan Ellis"))
        // Nothing to type is never a match.
        assertFalse(revokeNameMatches("", " "))
        // Characters most keyboards can't type: curly apostrophes, unusual dashes and spaces.
        assertTrue(revokeNameMatches("Sean O'Brien", "Seán O’Brien"))
        assertTrue(revokeNameMatches("Mary-Jane Smith", "Mary–Jane\u00A0Smith"))
        assertTrue(revokeNameMatches("Thandi Nkosi", "Thandi\u202FNkosi\u200B"))
        assertFalse(revokeNameMatches("Sean OBrien", "Seán O’Brien"))
        // Characters that show nothing don't count: a soft hyphen, zero-width joiners and spaces.
        assertTrue(revokeNameMatches("Anaïs Dube", "Ana\u00ADïs\u200C Du\u200Dbe"))
        assertTrue(revokeNameMatches("Jordan Ellis", "Jor\u200Bdan\u2060 Ellis"))
        // A name with nothing visible in it never matches, whatever is typed.
        assertFalse(revokeNameMatches("", "\u200B\u200C"))
        assertFalse(revokeNameMatches("\u200B", "\u200B"))
        // Joiners are kept on screen but never have to be typed.
        assertTrue(revokeNameMatches("\u0639\u0644\u06CC\u0631\u0636\u0627", "\u0639\u0644\u06CC\u200C\u0631\u0636\u0627"))
    }

    @Test
    fun `details read as sentences without doubling a full stop a name ends with`() {
        assertEquals("Group 2. Not used yet.", sentences(listOf("Group 2", "Not used yet")))
        assertEquals("Group 2. Not used yet.", sentences(listOf("Group 2.", "Not used yet.")))
        assertEquals("St. Mary’s! Last used Wed 9 Jan, 10:15.", sentences(listOf(" St. Mary’s! ", "", null, "Last used Wed 9 Jan, 10:15")))
        assertNull(sentences(listOf(" ", null)))
    }

    // ---- Connect: app connections ----

    private fun device(
        id: String = "d-1",
        administrator: Boolean = false,
        web: Boolean = false,
        participantName: String? = "Jordan Ellis",
        ownerName: String? = null,
        deviceName: String = "Galaxy A15",
        status: AppConnectionStatus = AppConnectionStatus.CONNECTED,
    ) = AppConnection(
        id = id,
        administrator = administrator,
        web = web,
        deviceName = deviceName,
        participantName = participantName,
        ownerName = ownerName,
        pairedByName = null,
        lastSeenAt = "2030-01-09 08:15:00",
        status = status,
        thisDevice = false,
    )

    @Test
    fun `a connection names its person, its kind and when it was last used`() {
        assertEquals("Jordan Ellis", appConnectionPerson(device()))
        assertEquals("Sam Secretary", appConnectionPerson(device(administrator = true, participantName = null, ownerName = "Sam Secretary")))
        // An administrator connection is named by its account, as WordPress names it, not its linked publisher.
        assertEquals(
            "Chris Coordinator",
            appConnectionPerson(device(administrator = true, participantName = "Chris Example", ownerName = "Chris Coordinator")),
        )
        assertEquals("Chris Example", appConnectionPerson(device(administrator = true, participantName = "Chris Example", ownerName = " ")))
        assertEquals("Galaxy A15", appConnectionPerson(device(participantName = null)))
        assertEquals("A publisher", appConnectionPerson(device(participantName = " ", deviceName = "")))
        // A name of only characters that show nothing can't be read or typed: the next name is used.
        assertEquals("Galaxy A15", appConnectionPerson(device(participantName = "\u200B\u200D\u00AD")))
        assertEquals("Jordan Ellis", appConnectionPerson(device(participantName = "\u200BJordan Ellis\u00AD")))
        assertEquals("Publisher · Android app", appConnectionKind(device(deviceName = "\u200B")))
        // Joiners stay on screen: they hold an emoji together and shape a Persian name.
        val family = "Family \uD83D\uDC68\u200D\uD83D\uDC69\u200D\uD83D\uDC67"
        assertEquals("Publisher · Android app · $family", appConnectionKind(device(deviceName = family)))
        val alireza = "\u0639\u0644\u06CC\u200C\u0631\u0636\u0627"
        assertEquals(alireza, appConnectionPerson(device(participantName = "\u200F$alireza\u200E")))
        assertEquals("Publisher · Android app · Galaxy A15", appConnectionKind(device()))
        assertEquals("Administrator · web app", appConnectionKind(device(administrator = true, web = true, deviceName = " ")))
        // An administrator linked to a publisher of another name says so; the same name doesn't repeat.
        assertEquals(
            "Linked to Chris Example",
            appConnectionLinkedTo(device(administrator = true, participantName = "Chris Example", ownerName = "Chris Coordinator")),
        )
        assertNull(appConnectionLinkedTo(device(administrator = true, participantName = "Chris Coordinator", ownerName = "Chris Coordinator")))
        assertNull(appConnectionLinkedTo(device()))
        // Without the owner's name the publisher's heads the card already, so it isn't repeated (as in WordPress).
        assertNull(appConnectionLinkedTo(device(administrator = true, participantName = "Chris Example", ownerName = " ")))
        assertNull(appConnectionLinkedTo(device(administrator = true, participantName = "Chris Example", ownerName = null)))
        assertEquals(
            "Last used Wed 9 Jan, 10:15",
            appConnectionLastUsed(device(), ZoneId.of("Africa/Johannesburg"), is24Hour = true, locale = Locale.UK, today = LocalDate.of(2030, 1, 9)),
        )
        assertEquals("Not used yet", appConnectionLastUsed(device().copy(lastSeenAt = null), ZoneId.of("UTC"), is24Hour = true))
        // Logins never expire, so a use long ago says its year.
        assertEquals(
            "Last used Wed 9 Jan 2030, 10:15",
            appConnectionLastUsed(device(), ZoneId.of("Africa/Johannesburg"), is24Hour = true, locale = Locale.UK, today = LocalDate.of(2031, 3, 1)),
        )
        assertEquals(
            "Last used Wed 9 Jan, 10:15",
            appConnectionLastUsed(device(), ZoneId.of("Africa/Johannesburg"), is24Hour = true, locale = Locale.UK, today = LocalDate.of(2030, 12, 31)),
        )
        // Only Connected counts as connected, as on WordPress's Mobile App page.
        assertEquals(
            listOf(true, false, false, false),
            AppConnectionStatus.entries.map(::appConnectionShowsAsConnected),
        )
        assertEquals(
            listOf("Connected", "Needs attention", "Expired", "Disconnected"),
            AppConnectionStatus.entries.map(::appConnectionStatusLabel),
        )
    }

    @Test
    fun `the first warning says what happens and what they need to connect again`() {
        val publisher = appConnectionRevokeWarning(device(), "Last used Wed 9 Jan, 10:15")
        assertEquals("Disconnect Jordan Ellis’s phone?", publisher.title)
        assertTrue(publisher.consequence.contains("signed out on that phone at once"))
        // Connect links pair only a publisher's Android app.
        assertTrue(publisher.consequence.contains("a new connect link or one-time code"))
        assertEquals("Jordan Ellis", publisher.name)
        assertEquals("Disconnect", publisher.action)
        // Which phone: the kind, the device and its last use, so one person's two phones differ.
        assertEquals("Publisher · Android app · Galaxy A15. Last used Wed 9 Jan, 10:15.", publisher.detail)

        val publisherWeb = appConnectionRevokeWarning(device(web = true, deviceName = "iPhone"), "Not used yet")
        assertEquals("Disconnect Jordan Ellis’s web app?", publisherWeb.title)
        assertTrue(publisherWeb.consequence.contains("a new one-time code from WordPress"))
        assertFalse(publisherWeb.consequence.contains("connect link"))
        assertEquals("Publisher · web app · iPhone. Not used yet.", publisherWeb.detail)

        val admin = appConnectionRevokeWarning(device(administrator = true, web = true, participantName = null, ownerName = "Sam Secretary"), "Not used yet")
        assertEquals("Disconnect Sam Secretary’s web app?", admin.title)
        assertTrue(admin.consequence.contains("a new one-time code from WordPress"))
        assertEquals("Sam Secretary", admin.name)
        val adminPhone = appConnectionRevokeWarning(device(administrator = true, participantName = null, ownerName = "Sam Secretary"), "Not used yet")
        assertTrue(adminPhone.consequence.contains("a new one-time code from WordPress"))

        val link = connectLinkRevokeWarning(
            ConnectLink(
                id = "link-1",
                participantId = "p-1",
                participantName = "Alex Mokoena",
                groupLabel = "Group 2",
                createdByName = null,
                createdAt = "2030-01-01 12:00:00",
                expiresAt = "2030-01-02 12:00:00",
                usedAt = null,
                revokedAt = null,
                revokedByName = null,
                status = ConnectLinkStatus.WAITING,
            ),
            "Not used yet. Works until Thu 2 Jan, 14:00.",
        )
        assertEquals("Revoke the link for Alex Mokoena?", link.title)
        assertEquals("Group 2. Not used yet. Works until Thu 2 Jan, 14:00.", link.detail)
        // A device or group name that ends with a full stop gets no second one.
        assertEquals(
            "Publisher · Android app · Galaxy A15. Last used Wed 9 Jan, 10:15.",
            appConnectionRevokeWarning(device(deviceName = "Galaxy A15."), "Last used Wed 9 Jan, 10:15").detail,
        )
        assertTrue(link.consequence.startsWith("It stops working at once"))
        assertEquals("Alex Mokoena", link.name)
        assertEquals("Revoke link", link.action)

        // The banner afterwards names the app and says what it needs, by kind of connection.
        assertEquals(
            "Disconnected Jordan Ellis’s phone. To use it again they need a new connect link or one-time code.",
            appConnectionRevokedNotice(device()),
        )
        assertEquals(
            "Disconnected Jordan Ellis’s web app. To use it again they need a new one-time code from WordPress.",
            appConnectionRevokedNotice(device(web = true)),
        )
        assertEquals(
            "Disconnected Sam Secretary’s phone. To use it again they need a new one-time code from WordPress.",
            appConnectionRevokedNotice(device(administrator = true, participantName = null, ownerName = "Sam Secretary")),
        )
    }

    // ---- Hospitality ----

    private fun talk(
        id: String,
        isLocal: Boolean = false,
        hospitality: PublicTalkHospitality? = PublicTalkHospitality(canOffer = false, arranged = false, mine = false, hostShown = true),
        status: String = "planned",
        speakerStays: Boolean? = null,
    ) = PublicTalk(
        id = id,
        date = "2030-04-14",
        talkNumber = 12,
        title = "A Hope for the Future",
        speakerName = "Vic Visitor",
        isLocal = isLocal,
        speakerParticipantId = null,
        chairmanParticipantId = null,
        chairmanName = null,
        watchtowerReaderParticipantId = null,
        watchtowerReaderName = null,
        songNumber = null,
        status = status,
        rowVersion = 1,
        hospitality = hospitality,
        speakerStays = speakerStays,
    )

    @Test
    fun `a phone told who hosts sums up the visiting speakers and their hosts`() {
        val hosted = PublicTalkHospitality(canOffer = false, arranged = true, mine = false, hostName = "Ada Host", hostShown = true)
        val rows = requireNotNull(
            hospitalityRows(
                listOf(
                    talk("arranged", hospitality = hosted),
                    talk("open", speakerStays = true),
                    talk("local", isLocal = true),
                    talk("cancelled", status = "cancelled"),
                ),
            ),
        )
        assertEquals(listOf("arranged" to "Ada Host", "open" to null), rows.map { it.talk.id to it.host })
        assertEquals("1 of 2 visiting speakers has a host.", hospitalitySummaryLine(rows))
        assertEquals("2 of 3 visiting speakers have a host.", hospitalitySummaryLine(listOf(rows[0], rows[0], rows[1])))
        assertEquals("All 2 visiting speakers have a host.", hospitalitySummaryLine(rows.map { it.copy(host = "Ada Host") }))
        assertEquals("The visiting speaker has no host yet.", hospitalitySummaryLine(rows.drop(1)))
        assertEquals("The visiting speaker has a host.", hospitalitySummaryLine(rows.take(1)))
        // An arranged offer whose name WordPress didn't send still counts as hosted.
        assertEquals("Someone", hospitalityRows(listOf(talk("x", hospitality = hosted.copy(hostName = null))))?.single()?.host)
    }

    @Test
    fun `a publisher's phone is never told who hosts, so it gets no summary`() {
        val publisherView = PublicTalkHospitality(canOffer = true, arranged = true, mine = false)
        assertNull(hospitalityRows(listOf(talk("a", hospitality = publisherView))))
        assertNull(hospitalityRows(listOf(talk("b", hospitality = null))))
        assertNull(hospitalityRows(emptyList()))
    }
}

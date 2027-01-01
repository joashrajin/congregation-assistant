package za.org.congregationassistant.ui.screens

import java.time.LocalDate
import java.util.Locale
import kotlinx.coroutines.runBlocking
import org.json.JSONArray
import org.json.JSONObject
import org.junit.After
import org.junit.Assert.assertEquals
import org.junit.Assert.assertFalse
import org.junit.Assert.assertNull
import org.junit.Assert.assertTrue
import org.junit.Before
import org.junit.Test
import za.org.congregationassistant.data.CircuitVisitWeekend
import za.org.congregationassistant.data.JsonCodec
import za.org.congregationassistant.data.MeetingsContractHarness
import za.org.congregationassistant.data.MobileHttpRequest
import za.org.congregationassistant.data.MobileHttpResponse
import za.org.congregationassistant.data.PublicTalk
import za.org.congregationassistant.data.Schedule
import za.org.congregationassistant.data.ScheduleTerminology
import za.org.congregationassistant.data.WatchtowerConductor
import za.org.congregationassistant.data.WeekendMeeting
import za.org.congregationassistant.ui.conductorSwapTarget

/** The circuit overseer's weekend and the Watchtower conductor, in the words of the web app. */
class WeekendMeetingsTest {
    private val originalLocale = Locale.getDefault()

    @Before
    fun useEnglish() = Locale.setDefault(Locale.ENGLISH)

    @After
    fun restoreLocale() = Locale.setDefault(originalLocale)

    private val sunday = "2030-01-20"
    private val today = LocalDate.of(2030, 1, 14)
    private val visit = CircuitVisitWeekend("event-1", "Morgan Example", null, null, null)
    private val ben = WatchtowerConductor("p-ben", "Ben Example", version = "v1")
    private val needed = WatchtowerConductor(null, null, needed = true, reason = "Ben Example is away that day.", version = "v2")

    private fun talk(id: String, date: String = sunday, displaced: Boolean = false) = PublicTalk(
        id = id,
        date = date,
        talkNumber = 12,
        title = "Why Pray?",
        speakerName = "Peter Lang",
        isLocal = false,
        speakerParticipantId = null,
        chairmanParticipantId = null,
        chairmanName = null,
        watchtowerReaderParticipantId = null,
        watchtowerReaderName = null,
        songNumber = null,
        status = "planned",
        rowVersion = 1,
        displacedByVisit = displaced,
    )

    private fun schedule(weekends: List<WeekendMeeting>, vararg talks: PublicTalk) = Schedule(
        from = "2030-01-14",
        to = "2030-02-03",
        weeks = emptyList(),
        serviceAssignments = emptyList(),
        publicTalks = talks.toList(),
        weekends = weekends,
        siteToday = today.toString(),
    )

    private fun keys(schedule: Schedule): List<String> =
        scheduleEntries(scheduleSectionsForWeek(schedule, today), ScheduleTerminology()).map(ScheduleEntry::key)

    @Test
    fun `the schedule's weekends are read one by one, and an older plugin sends none`() {
        fun parsed(change: JSONObject.() -> Unit): Schedule = JsonCodec.schedule(
            JSONObject()
                .put("contractVersion", 2)
                .put("from", "2030-01-14")
                .put("to", "2030-02-03")
                .put("today", "2030-01-14")
                .put("weeks", JSONArray())
                .put("serviceAssignments", JSONArray())
                .put("publicTalks", JSONArray())
                .apply(change)
                .toString(),
        )
        assertEquals(emptyList<WeekendMeeting>(), parsed {}.weekends)
        val weekends = parsed {
            put(
                "weekends",
                JSONArray(
                    """[
                      {"date": "2030-01-27", "circuitVisit": null, "conductor": {"participantId": null, "name": null, "regular": true, "needed": true, "reason": "Ben Example is away that day.", "version": "v2"}},
                      {"date": "not a date", "circuitVisit": null, "conductor": null},
                      {"date": "2030-01-20", "circuitVisit": {"eventId": "event-1", "label": "Visit", "overseerName": "Morgan Example", "publicTalkTitle": null, "concludingTalkTitle": null, "closingSongNumber": null, "watchtowerMinutes": 30, "talkId": null}, "conductor": {"participantId": "p-ben", "name": "Ben Example"}}
                    ]""",
                ),
            )
        }.weekends
        assertEquals(
            listOf(WeekendMeeting(sunday, visit, ben.copy(version = null)), WeekendMeeting("2030-01-27", null, needed)),
            weekends,
        )
    }

    @Test
    fun `the visit says what is not known yet`() {
        assertEquals(
            VisitWeekendWords("Morgan Example", "Title to be announced", "30 minutes", "Title to be announced — Morgan Example", "To be announced"),
            visitWeekendWords(visit),
        )
        val typed = visitWeekendWords(CircuitVisitWeekend("event-1", null, "Seek Peace", "Keep On", 54))
        assertEquals(VisitWeekendWords("Circuit overseer", "Seek Peace", "30 minutes", "Keep On — Circuit overseer", "Song 54"), typed)
    }

    @Test
    fun `the next public talk is the circuit overseer's in the week of his visit`() {
        val weekend = WeekendMeeting(sunday, visit, null)
        val his = requireNotNull(nextPublicTalk(schedule(listOf(weekend), talk("t-1", displaced = true), talk("t-2", "2030-01-27")), today))
        assertEquals(listOf("visit-event-1", sunday, "Morgan Example", ""), listOf(his.id, his.date, his.speakerName, his.title))
        assertNull(his.hospitality)
        // A talk that is held that day, or sooner, comes first.
        assertEquals("t-1", nextPublicTalk(schedule(listOf(weekend), talk("t-1")), today)?.id)
        assertEquals("t-0", nextPublicTalk(schedule(listOf(weekend), talk("t-0", "2030-01-15")), today)?.id)
        // His own talk has the title from Special events, also where nobody typed one with the talk.
        val titled = WeekendMeeting(sunday, visit.copy(publicTalkTitle = "Walk With God"), null)
        assertEquals("Walk With God", nextPublicTalk(schedule(listOf(titled), talk("t-1").copy(title = "")), today)?.title)
        assertEquals("Why Pray?", talk("t-1", displaced = true).asVisitTalk(titled.circuitVisit).title)
        // And his name, where the talk only says "Circuit overseer".
        val own = talk("t-1").copy(isLocal = false, speakerName = "Circuit overseer")
        assertEquals("Morgan Example", nextPublicTalk(schedule(listOf(weekend), own), today)?.speakerName)
        assertEquals("Circuit overseer", own.asVisitTalk(visit.copy(overseerName = null)).speakerName)
        // Neither a weekend without a visit nor a visit that is over has a talk of its own.
        assertNull(nextPublicTalk(schedule(listOf(WeekendMeeting(sunday, null, ben))), today))
        assertNull(nextPublicTalk(schedule(listOf(weekend)), today.plusDays(7)))
    }

    @Test
    fun `a weekend is on its talk's card, or on its own before a talk that has to be moved`() {
        val weekend = WeekendMeeting(sunday, visit, ben)
        val conductor = "talk:$sunday:watchtower_conductor"

        val held = schedule(listOf(weekend), talk("t-1"))
        assertEquals(listOf("talk:t-1"), keys(held).filterNot { it.startsWith("heading") })
        assertEquals("talk:t-1", scheduleFocusEntryKey(conductor, scheduleSectionsForWeek(held, today)))

        val displaced = schedule(listOf(weekend), talk("t-1", displaced = true))
        assertEquals(listOf("weekend-programme:$sunday", "talk:t-1"), keys(displaced).filterNot { it.startsWith("heading") })
        val sections = scheduleSectionsForWeek(displaced, today)
        assertEquals("weekend-programme:$sunday", scheduleFocusEntryKey(conductor, sections))
        assertEquals("weekend-programme:$sunday", scheduleFocusEntryKey("talk:visit-event-1", sections))
        assertEquals("talk:t-1", scheduleFocusEntryKey("talk:t-1", sections))

        // Without a talk the week is not empty; one with nothing to say about its weekend is.
        val alone = schedule(listOf(weekend))
        assertFalse(scheduleSectionsForWeek(alone, today).isEmpty)
        assertEquals(listOf("weekend-programme:$sunday"), keys(alone).filterNot { it.startsWith("heading") })
        assertTrue(scheduleSectionsForWeek(schedule(listOf(WeekendMeeting(sunday, null, null))), today).isEmpty)
        assertTrue(scheduleSectionsForWeek(alone, today.plusDays(7)).isEmpty)
        assertEquals("weekend-programme:$sunday", scheduleFocusEntryKey(visitChairmanAnchor(sunday), scheduleSectionsForWeek(alone, today)))
        assertNull(scheduleFocusEntryKey(visitChairmanAnchor(sunday), scheduleSectionsForWeek(held, today)))
    }

    @Test
    fun `the circuit overseer's own talk is filled in, without a title that is too long for a talk`() {
        assertEquals(PublicTalkStart(sunday, "Circuit overseer", ""), visitTalkStart(WeekendMeeting(sunday, visit, null)))
        val typed = CircuitVisitWeekend("event-1", null, "x".repeat(200), null, null)
        assertEquals(PublicTalkStart(sunday, "Circuit overseer", "x".repeat(200)), visitTalkStart(WeekendMeeting(sunday, typed, null)))
        assertEquals("", visitTalkStart(WeekendMeeting(sunday, typed.copy(publicTalkTitle = "x".repeat(201)), null))?.title)
        assertNull(visitTalkStart(WeekendMeeting(sunday, null, ben)))
    }

    @Test
    fun `visitPeopleStart keeps full title for display, blanks stored title over 200 chars, and locks speaker to Circuit overseer`() {
        val longTitle = "x".repeat(201)
        val visitWeekend = WeekendMeeting(
            date = sunday,
            circuitVisit = CircuitVisitWeekend("event-1", "Morgan Example", longTitle, "Keep Strong", 54, watchtowerMinutes = 30),
            conductor = ben,
        )
        val start = requireNotNull(visitPeopleStart(visitWeekend))
        assertEquals(sunday, start.date)
        assertEquals(longTitle, start.fullTitle)
        assertEquals("", start.safeTitle)
        assertEquals("Morgan Example", start.overseerName)
        assertEquals(30, start.watchtowerMinutes)
        assertEquals("Ben Example", start.conductorName)
        assertEquals("Ben Example (draft)", visitPeopleStart(visitWeekend.copy(conductor = ben.copy(draft = true)))?.conductorName)

        val duplicate = buildVisitTalkCreateRequest(start, chairmanId = "p-cal", readerId = "p-cal")
        assertTrue(duplicate.isFailure)

        val request = buildVisitTalkCreateRequest(start, chairmanId = "p-cal", readerId = "p-abe").getOrThrow()
        assertEquals(sunday, request.date)
        assertEquals("", request.title)
        assertEquals("Circuit overseer", request.visitingSpeaker?.name)
        assertEquals("", request.visitingSpeaker?.congregation)
        assertNull(request.speakerParticipantId)
        assertEquals("p-cal", request.chairmanParticipantId)
        assertEquals("p-abe", request.watchtowerReaderParticipantId)
        assertNull(visitPeopleStart(WeekendMeeting(sunday, null, ben)))
    }

    @Test
    fun `a talk to move says what to do, also when it is his own under another name`() {
        val again = "The circuit overseer gives the talk this weekend, so move this talk to another date. " +
            "Its chairman and reader move with it, so choose them again for the visit weekend."
        val local = talk("t-1", displaced = true).copy(isLocal = true)
        val visiting = local.copy(isLocal = false)
        assertEquals(again, moveTalkHint(local, ownTalk = false))
        assertEquals("$again If it is the circuit overseer’s own talk, change its speaker to “Circuit overseer” instead.", moveTalkHint(visiting, ownTalk = false))
        val beside = "The circuit overseer gives the talk this weekend, so move this talk to another date. Its chairman and reader move with it."
        assertEquals(listOf(beside, beside), listOf(local, visiting).map { moveTalkHint(it, ownTalk = true) })
        assertFalse(listOf(visiting).hasHeldTalkOn(sunday))
        assertTrue(listOf(visiting, talk("t-2")).hasHeldTalkOn(sunday))
    }

    @Test
    fun `the chooser of a conductor says why one is needed and that it is only for that weekend`() {
        val target = conductorSwapTarget(WeekendMeeting(sunday, null, needed))
        assertEquals("Choose: Watchtower conductor", swapTitle(target))
        assertEquals("Conductor needed. Ben Example is away that day.", target.currentReason)
        assertEquals("Only for ${friendlyDate(sunday)}", target.alsoChanges)
        assertFalse(target.allowClear)
        val held = conductorSwapTarget(WeekendMeeting(sunday, null, ben))
        assertNull(held.currentReason)
        assertEquals("Replace: Watchtower conductor", swapTitle(held))
        // The names answered for it are for the same dialog.
        assertEquals(target.key, held.key)
    }

    @Test
    fun `the candidates say who has another duty that day, and the choice sends the version it was read with`() {
        val requests = mutableListOf<MobileHttpRequest>()
        val client = MeetingsContractHarness.recordingClient(requests) { request ->
            MobileHttpResponse(
                200,
                if (request.method == "GET") {
                    """{"date": "2030-01-20", "conductor": {"participantId": "p-ben", "name": "Ben Example", "regular": true, "needed": false, "reason": null, "version": "v1"}, "regularName": "Ben Example", "candidates": [
                      {"id": "p-ben", "displayName": "Ben Example", "regular": true, "duty": null, "onSupportRoster": false},
                      {"id": "p-carl", "displayName": "Carl Example", "regular": false, "duty": "chairman", "onSupportRoster": false},
                      {"id": "p-dan", "displayName": "Dan Example", "regular": false, "duty": "watchtower_reader", "onSupportRoster": true},
                      {"id": "p-eli", "displayName": "Eli Example", "regular": false, "duty": null, "givesPublicTalk": true, "onSupportRoster": false}
                    ]}"""
                } else {
                    """{"conductor": null}"""
                },
            )
        }
        val choices = runBlocking {
            client.conductorChoices(sunday).also { client.chooseConductor(sunday, "p-ben", "v1") }
        }
        assertEquals(ben, choices.conductor)
        assertEquals(listOf(true, false, false, false), choices.candidates.map { it.regularConductor })
        assertEquals(
            listOf(null, "Weekend chairman that day", "Watchtower reader that day", null),
            choices.candidates.map { it.blockedReason },
        )
        assertEquals(listOf(null, null, null, "Gives the public talk that day"), choices.candidates.map { it.dutyNote })
        assertEquals("https://example.org/wp-json/clm-mobile/v1/public-talks/conductor-candidates?date=2030-01-20", requests[0].url)
        assertEquals("PUT" to "https://example.org/wp-json/clm-mobile/v1/public-talks/conductor", requests[1].method to requests[1].url)
        assertEquals("""{"date":"2030-01-20","expectedVersion":"v1","participantId":"p-ben"}""", String(requests[1].body, Charsets.UTF_8))
    }

    @Test
    fun `inline conductor picker is offered only for current or future weekends needing a conductor with a version`() {
        val currentWeekend = WeekendMeeting(sunday, null, needed)
        assertTrue(canChooseConductorInline(currentWeekend, today))
        assertTrue(canChooseConductorInline(currentWeekend, LocalDate.parse(sunday)))
        assertFalse(canChooseConductorInline(currentWeekend, LocalDate.parse(sunday).plusDays(1)))
        assertFalse(canChooseConductorInline(WeekendMeeting(sunday, null, needed.copy(version = null)), today))
        assertFalse(canChooseConductorInline(WeekendMeeting(sunday, null, needed.copy(version = "  ")), today))
        assertFalse(canChooseConductorInline(WeekendMeeting(sunday, null, ben), today))
        assertFalse(canChooseConductorInline(WeekendMeeting(sunday, null, null), today))
        assertFalse(canChooseConductorInline(null, today))
    }
}

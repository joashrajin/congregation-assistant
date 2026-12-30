package za.org.congregationassistant.ui.screens

import java.time.LocalDate
import org.junit.Assert.assertEquals
import org.junit.Assert.assertFalse
import org.junit.Assert.assertNull
import org.junit.Assert.assertTrue
import org.junit.Test
import za.org.congregationassistant.data.CircuitVisitWeekend
import za.org.congregationassistant.data.HospitalityGroup
import za.org.congregationassistant.data.PublicTalk
import za.org.congregationassistant.data.PublicTalkHospitality
import za.org.congregationassistant.data.Schedule
import za.org.congregationassistant.data.WatchtowerConductor
import za.org.congregationassistant.data.WeekendMeeting

class PublicTalksTest {
    private val today = LocalDate.parse("2026-10-10")

    @Test
    fun `when only some groups may offer, everyone is told which, as WordPress lists them`() {
        val two = HospitalityGroup(2, "Group 2")
        assertEquals("Group 2 is looking after hospitality for this speaker.", hospitalityGroupsText(listOf(two)))
        assertEquals(
            "Group 1 and Group 2 are looking after hospitality for this speaker.",
            hospitalityGroupsText(listOf(HospitalityGroup(1, "Group 1"), two)),
        )
        assertEquals(
            "North, South and Hillside are looking after hospitality for this speaker.",
            hospitalityGroupsText(listOf(HospitalityGroup(1, "North"), HospitalityGroup(2, "South"), HospitalityGroup(3, "Hillside"))),
        )
        assertEquals("Hospitality from Group 1, Group 2", hospitalityFromText(listOf(HospitalityGroup(1, "Group 1"), two)))
        assertNull(hospitalityFromText(emptyList()))
        assertEquals("Your group is looking after hospitality for this speaker.", OWN_GROUP_HOSPITALITY_TEXT)
    }

    @Test
    fun upcomingTalksStartTodaySkipCancelledOnesAndRunSoonestFirst() {
        val schedule = schedule(
            talk("later", "2026-10-25"),
            talk("past", "2026-10-04"),
            talk("cancelled", "2026-10-18", status = "cancelled"),
            talk("today", "2026-10-10"),
            talk("broken", "not-a-date"),
            talk("next", "2026-10-11"),
        )
        assertEquals(listOf("today", "next", "later"), upcomingPublicTalks(schedule, today).map { it.id })
        assertEquals("today", nextPublicTalk(schedule, today)?.id)
    }

    @Test
    fun `a talk on a cancelled weekend stays in the list, but is not the next talk and needs no host`() {
        val cancelled = talk("cancelled-weekend", "2026-10-11", local = false).copy(
            weekendCancelled = true,
            hospitality = PublicTalkHospitality(canOffer = false, arranged = false, mine = false, hostShown = true),
        )
        val schedule = schedule(cancelled, talk("held", "2026-10-18"))
        assertEquals(listOf("cancelled-weekend", "held"), upcomingPublicTalks(schedule, today).map { it.id })
        assertEquals("held", nextPublicTalk(schedule, today)?.id)
        assertNull(hospitalityRows(listOf(cancelled)))
        assertEquals(1, hospitalityRows(listOf(cancelled.copy(weekendCancelled = false)))?.size)
        assertEquals(false, cancelled.hasHospitality())
    }

    @Test
    fun thereIsNoNextTalkWithoutAScheduleOrAnUpcomingTalk() {
        assertNull(nextPublicTalk(null, today))
        assertNull(nextPublicTalk(schedule(talk("past", "2026-10-04")), today))
    }

    @Test
    fun theTitleShowsTheTalkNumberAndAPlaceholderUntilItIsSet() {
        assertEquals("No. 23 · Who Rules the World?", publicTalkTitle(talk("a", "2026-10-11", number = 23, title = " Who Rules the World? ")))
        assertEquals("Who Rules the World?", publicTalkTitle(talk("a", "2026-10-11", number = null, title = "Who Rules the World?")))
        assertEquals("No. 23 · Title to be announced", publicTalkTitle(talk("a", "2026-10-11", number = 23, title = " ")))
    }

    @Test
    fun theSpeakerSaysWhenTheyAreVisiting() {
        assertEquals("Speaker: Sam Local", publicTalkSpeaker(talk("a", "2026-10-11", speaker = "Sam Local", local = true)))
        assertEquals("Speaker: Vic Visitor (visiting)", publicTalkSpeaker(talk("a", "2026-10-11", speaker = "Vic Visitor", local = false)))
        assertEquals("Speaker to be announced", publicTalkSpeaker(talk("a", "2026-10-11", speaker = " ")))
    }

    @Test
    fun aPhoneThatManagesTalksSeesTheVisitingCongregation() {
        val visiting = talk("a", "2026-10-11", speaker = "Vic Visitor", local = false)
        assertEquals("Speaker: Vic Visitor (visiting from Hollybank)", publicTalkSpeaker(visiting.copy(speakerCongregation = " Hollybank ")))
        assertEquals("(visiting from Hollybank)", visitingSpeakerNote(visiting.copy(speakerCongregation = "Hollybank")))
        // Other phones are not sent the congregation, and a blank one says nothing more.
        assertEquals("Speaker: Vic Visitor (visiting)", publicTalkSpeaker(visiting.copy(speakerCongregation = null)))
        assertEquals("Speaker: Vic Visitor (visiting)", publicTalkSpeaker(visiting.copy(speakerCongregation = "  ")))
        assertEquals(null, visitingSpeakerNote(talk("b", "2026-10-11", local = true).copy(speakerCongregation = "Ignored")))
    }

    private fun schedule(vararg talks: PublicTalk) = Schedule(
        from = "2026-10-01",
        to = "2027-01-01",
        weeks = emptyList(),
        serviceAssignments = emptyList(),
        publicTalks = talks.toList(),
    )

    private fun talk(
        id: String,
        date: String,
        status: String = "planned",
        number: Int? = 23,
        title: String = "Who Rules the World?",
        speaker: String = "Sam Local",
        local: Boolean = true,
    ) = PublicTalk(
        id = id,
        date = date,
        talkNumber = number,
        title = title,
        speakerName = speaker,
        isLocal = local,
        speakerParticipantId = null,
        chairmanParticipantId = null,
        chairmanName = null,
        watchtowerReaderParticipantId = null,
        watchtowerReaderName = null,
        songNumber = null,
        status = status,
        rowVersion = 1,
    )

    @Test
    fun `a host outside the named groups is told before withdrawing that they couldn't offer again`() {
        val groupTwo = listOf(HospitalityGroup(2, "Group 2"))
        val outside = PublicTalkHospitality(canOffer = false, arranged = true, mine = true, groups = groupTwo)
        assertEquals(
            "Group 2 is looking after hospitality for this speaker. If you withdraw, you can't offer again.",
            withdrawHospitalityText(outside, upcoming = true),
        )
        val someoneElse = "Someone else will then be able to offer."
        // A host in a named group, or with no group named, could offer again.
        assertEquals(someoneElse, withdrawHospitalityText(outside.copy(canOffer = true), upcoming = true))
        assertEquals(someoneElse, withdrawHospitalityText(outside.copy(canOffer = true, groups = emptyList()), upcoming = true))
        // For a talk already given, nobody offers again anyway.
        assertEquals(someoneElse, withdrawHospitalityText(outside, upcoming = false))
    }

    @Test
    fun `buildPublicTalkScheduleIndex indexes weekends, visits, talk dates, and held talk dates`() {
        val visit = CircuitVisitWeekend(
            eventId = "visit-1",
            overseerName = "Brother Overseer",
            publicTalkTitle = "Walk With God",
            concludingTalkTitle = "Keep Enduring",
            closingSongNumber = 42,
        )
        val weekends = listOf(
            WeekendMeeting("2026-10-11", circuitVisit = null, conductor = WatchtowerConductor(null, "Regular Ben")),
            WeekendMeeting("2026-10-18", circuitVisit = visit, conductor = WatchtowerConductor(null, "Visit Conductor")),
            WeekendMeeting("2026-10-25", circuitVisit = null, conductor = null),
            WeekendMeeting("2026-11-01", circuitVisit = null, conductor = null),
        )
        val talks = listOf(
            talk("held", "2026-10-11", local = false).copy(
                hospitality = PublicTalkHospitality(canOffer = false, arranged = true, mine = false, hostShown = true, hostName = "Host A"),
            ),
            talk("displaced", "2026-10-18", local = false).copy(
                displacedByVisit = true,
                hospitality = PublicTalkHospitality(canOffer = false, arranged = false, mine = false, hostShown = true),
            ),
            talk("weekend-cancelled", "2026-10-25", local = false).copy(
                weekendCancelled = true,
                hospitality = PublicTalkHospitality(canOffer = false, arranged = false, mine = false, hostShown = true),
            ),
            talk("cancelled", "2026-11-01", status = "cancelled"),
        )

        val index = buildPublicTalkScheduleIndex(talks, weekends)

        assertEquals(weekends.first(), index.weekendsByDate["2026-10-11"])
        assertEquals(weekends[1], index.weekendsByDate["2026-10-18"])
        assertEquals(listOf(weekends[1]), index.visitWeekends)
        assertEquals(setOf("2026-10-11", "2026-10-18", "2026-10-25", "2026-11-01"), index.talkDates)
        assertEquals(setOf("2026-10-11"), index.heldTalkDates)
        for (date in listOf("2026-10-11", "2026-10-18", "2026-10-25", "2026-11-01", "2026-11-08")) {
            assertEquals(talks.hasHeldTalkOn(date), date in index.heldTalkDates)
        }
        assertEquals(listOf("held"), index.hospitalityRows?.map { it.talk.id })
        assertEquals(listOf("Host A"), index.hospitalityRows?.map { it.host })
    }

    @Test
    fun `buildPublicTalkScheduleIndex preserves first-match semantics for duplicate weekend dates`() {
        val firstVisit = CircuitVisitWeekend(
            eventId = "visit-first",
            overseerName = "First Overseer",
            publicTalkTitle = "First Visit Title",
            concludingTalkTitle = null,
            closingSongNumber = null,
        )
        val secondVisit = CircuitVisitWeekend(
            eventId = "visit-second",
            overseerName = "Second Overseer",
            publicTalkTitle = "Second Visit Title",
            concludingTalkTitle = null,
            closingSongNumber = null,
        )
        val firstWeekend = WeekendMeeting("2026-10-18", circuitVisit = firstVisit, conductor = WatchtowerConductor(null, "First Conductor"))
        val secondWeekend = WeekendMeeting("2026-10-18", circuitVisit = secondVisit, conductor = WatchtowerConductor(null, "Second Conductor"))
        val visitingTalk = talk("t-visit", "2026-10-18", speaker = "Original Speaker", local = false).copy(
            hospitality = PublicTalkHospitality(canOffer = false, arranged = false, mine = false, hostShown = true),
        )

        val index = buildPublicTalkScheduleIndex(listOf(visitingTalk), listOf(firstWeekend, secondWeekend))

        assertEquals(firstWeekend, index.weekendsByDate["2026-10-18"])
        assertEquals("First Conductor", index.weekendsByDate["2026-10-18"]?.conductor?.name)
        assertEquals("First Overseer", index.hospitalityRows?.single()?.talk?.speakerName)
        assertEquals("First Visit Title", index.hospitalityRows?.single()?.talk?.title)
    }

    @Test
    fun `indexed schedule lookups match baseline linear scans on realistic schedules`() {
        val start = LocalDate.parse("2026-10-11")
        val weekends = (0 until 104).map { week ->
            val date = start.plusWeeks(week.toLong()).toString()
            val visit = if (week % 26 == 0) {
                CircuitVisitWeekend(
                    eventId = "visit-$week",
                    overseerName = "Overseer $week",
                    publicTalkTitle = "Visit Talk $week",
                    concludingTalkTitle = "Concluding $week",
                    closingSongNumber = 10 + (week % 50),
                )
            } else {
                null
            }
            WeekendMeeting(date = date, circuitVisit = visit, conductor = WatchtowerConductor(null, "Conductor $week"))
        }
        val talks = (0 until 104).map { week ->
            val date = start.plusWeeks(week.toLong()).toString()
            talk(
                id = "talk-$week",
                date = date,
                speaker = "Speaker $week",
                local = week % 2 == 0,
            ).copy(
                displacedByVisit = week % 26 == 0 && week % 52 != 0,
                hospitality = if (week % 2 != 0) {
                    PublicTalkHospitality(
                        canOffer = week % 4 == 1,
                        arranged = week % 4 == 3,
                        mine = false,
                        hostShown = true,
                        hostName = if (week % 4 == 3) "Host $week" else null,
                    )
                } else {
                    null
                },
            )
        }

        fun runBaseline(): Triple<List<HospitalityRow>?, List<Boolean>, List<Pair<String?, Boolean>>> {
            val rows = hospitalityRows(talks.map { t -> t.asVisitTalk(weekends.firstOrNull { it.date == t.date }?.circuitVisit) })
            val visitPlanned = weekends.filter { it.circuitVisit != null }.map { w -> talks.any { it.date == w.date } }
            val cards = talks.map { t ->
                val itsWeekend = weekends.firstOrNull { it.date == t.date }
                itsWeekend?.conductor?.name to talks.hasHeldTalkOn(t.date)
            }
            return Triple(rows, visitPlanned, cards)
        }

        fun runIndexed(index: PublicTalkScheduleIndex): Triple<List<HospitalityRow>?, List<Boolean>, List<Pair<String?, Boolean>>> {
            val visitPlanned = index.visitWeekends.map { w -> w.date in index.talkDates }
            val cards = talks.map { t ->
                val itsWeekend = index.weekendsByDate[t.date]
                itsWeekend?.conductor?.name to (t.date in index.heldTalkDates)
            }
            return Triple(index.hospitalityRows, visitPlanned, cards)
        }

        val index = buildPublicTalkScheduleIndex(talks, weekends)
        assertEquals(runBaseline(), runIndexed(index))

        // Warm up JIT before measuring.
        repeat(50) {
            runBaseline()
            runIndexed(index)
        }

        val iterations = 200
        val baselineStart = System.nanoTime()
        repeat(iterations) { runBaseline() }
        val baselineNanos = System.nanoTime() - baselineStart

        val indexedStart = System.nanoTime()
        val builtIndex = buildPublicTalkScheduleIndex(talks, weekends)
        repeat(iterations) { runIndexed(builtIndex) }
        val indexedNanos = System.nanoTime() - indexedStart

        println(
            "PublicTalksScheduleIndex benchmark ($iterations recompositions, ${talks.size} talks x ${weekends.size} weekends): " +
                "baseline=${baselineNanos / 1_000_000.0} ms, indexed=${indexedNanos / 1_000_000.0} ms",
        )
        assertTrue(baselineNanos > 0L && indexedNanos > 0L)
        assertFalse(builtIndex.visitWeekends.isEmpty())
    }
}

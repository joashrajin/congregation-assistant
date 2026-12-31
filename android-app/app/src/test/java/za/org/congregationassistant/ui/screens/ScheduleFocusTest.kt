package za.org.congregationassistant.ui.screens

import java.nio.file.Files
import java.nio.file.Path
import java.time.LocalDate
import org.junit.Assert.assertEquals
import org.junit.Assert.assertNull
import org.junit.Assert.assertTrue
import org.junit.Test
import za.org.congregationassistant.data.AssignmentSlot
import za.org.congregationassistant.data.JsonCodec
import za.org.congregationassistant.data.MeetingPart
import za.org.congregationassistant.data.MeetingWeek
import za.org.congregationassistant.data.OwnAssignment
import za.org.congregationassistant.data.OwnAssignments
import za.org.congregationassistant.data.OwnPublicTalkAssignment
import za.org.congregationassistant.data.OwnSupportAssignment
import za.org.congregationassistant.data.PartAssignment
import za.org.congregationassistant.data.PublicTalk
import za.org.congregationassistant.data.Schedule
import za.org.congregationassistant.data.ScheduleTerminology
import za.org.congregationassistant.data.ServiceAssignment
import za.org.congregationassistant.data.SupportAssignment
import za.org.congregationassistant.data.toOverview

class ScheduleFocusTest {
    private val terminology = ScheduleTerminology(
        midweekMeetingLabel = "Thursday meeting",
        weekendMeetingLabel = "Sunday meeting",
        publicTalkLabel = "Public talk",
    )

    // Two weeks; the publisher's parts are all in the second, a later week.
    private val firstWeek = week("week-1", meeting = "2030-01-10", weekend = "2030-01-13")
    private val laterWeek = week(
        "week-2",
        meeting = "2030-01-17",
        weekend = "2030-01-20",
        parts = listOf(
            part("part-chairman", "treasures", slot("chairman", "a-chairman", "Chris Chair")),
            part(
                "part-demonstration",
                "ministry",
                slot("student", "a-student", "Ruth Reader"),
                slot("assistant", "a-assistant", "Anele Assist"),
            ),
            part("part-bible-study", "living", slot("conductor", "a-conductor", "Thabo Teach"), slot("reader", "a-reader", "Ruth Reader")),
            // The circuit overseer's talk has no slots the schedule shows.
            part("part-service-talk", "living", slot("speaker", "a-hidden", "Someone"), circuitVisitRole = "serviceTalk"),
        ),
        support = listOf(
            support("s-attendant", "attendant", "Ruth Reader", scope = "both"),
            support("s-sound", "sound", "Anele Assist", scope = "midweek"),
            support("s-platform", "platform", "Thabo Teach", scope = "weekend"),
        ),
    )
    private val laterTalk = talk("t-2", "2030-01-20")
    private val laterService = service("svc-2", "2030-01-18", kind = "cart_group")
    private val schedule = Schedule(
        from = "2030-01-07",
        to = "2030-01-27",
        weeks = listOf(firstWeek, laterWeek),
        serviceAssignments = listOf(service("svc-1", "2030-01-11"), laterService),
        publicTalks = listOf(talk("t-1", "2030-01-13"), laterTalk),
        contractVersion = 2,
        terminology = terminology,
    )
    private val laterSections = scheduleSectionsForWeek(schedule, LocalDate.parse("2030-01-14"))

    @Test
    fun `each overview id names the entry that shows it`() {
        mapOf(
            "meeting:a-chairman" to "week:week-2",
            "meeting:a-assistant" to "week:week-2",
            "meeting:a-reader" to "week:week-2",
            // The week's support team shows once, on its own card: a role for both meetings is one
            // row there, which either meeting's duty opens at, and so is a role for one meeting.
            "support:s-attendant:midweek" to "support-team:week-2",
            "support:s-attendant:weekend" to "support-team:week-2",
            "support:s-sound:midweek" to "support-team:week-2",
            "support:s-platform:weekend" to "support-team:week-2",
            "talk:t-2:speaker" to "talk:t-2",
            "talk:t-2:chairman" to "talk:t-2",
            "talk:t-2:watchtower_reader" to "talk:t-2",
            "talk:t-2:hospitality_host" to "talk:t-2",
            // A livestream's prayers have no row of their own either.
            "talk:t-2:opening_prayer" to "talk:t-2",
            "talk:t-2:closing_prayer" to "talk:t-2",
            "service:svc-2" to "service:svc-2",
            // The Overview's next meetings: a whole midweek meeting and a whole public talk.
            "week:week-2" to "week:week-2",
            "talk:t-2" to "talk:t-2",
        ).forEach { (target, entry) ->
            assertEquals(target, entry, scheduleFocusEntryKey(target, laterSections))
        }
    }

    @Test
    fun `a cancelled weekend stands in the place of its talk, unless the talk shows and says it itself`() {
        fun keys(week: MeetingWeek, vararg talks: PublicTalk): List<String> = scheduleEntries(
            scheduleSectionsForWeek(schedule.copy(weeks = listOf(week), publicTalks = talks.toList()), LocalDate.parse("2030-01-14")),
            terminology,
        ).map(ScheduleEntry::key).filter { it.startsWith("weekend:") || it.startsWith("talk:") || it == "heading:public-talks" }

        assertEquals(listOf("heading:public-talks", "weekend:week-2"), keys(laterWeek.copy(cancelledMeeting = "weekend")))
        assertEquals(listOf("heading:public-talks", "weekend:week-2"), keys(laterWeek.copy(cancelled = true)))
        assertEquals(emptyList<String>(), keys(laterWeek.copy(cancelledMeeting = "midweek")))
        // Whoever manages the talks still sees the one that has to be moved.
        assertEquals(
            listOf("heading:public-talks", "talk:t-2"),
            keys(laterWeek.copy(cancelledMeeting = "weekend"), laterTalk.copy(weekendCancelled = true)),
        )
        // A cancelled talk only says that it is cancelled itself, so the weekend says it.
        val cancelledTalk = keys(laterWeek.copy(cancelledMeeting = "weekend"), laterTalk.copy(status = "cancelled", weekendCancelled = true))
        assertEquals(setOf("heading:public-talks", "weekend:week-2", "talk:t-2"), cancelledTalk.toSet())
        assertEquals(3, cancelledTalk.size)
        // A talk on another day of that week is not on the cancelled weekend.
        assertEquals(
            listOf("heading:public-talks", "talk:t-3", "weekend:week-2"),
            keys(laterWeek.copy(cancelledMeeting = "weekend"), talk("t-3", "2030-01-18")),
        )
    }

    @Test
    fun `a cancelled meeting's programme shows only while somebody is assigned in it`() {
        assertTrue(showsMidweekProgramme(firstWeek))
        assertTrue(showsMidweekProgramme(laterWeek.copy(cancelled = true)))
        val empty = laterWeek.copy(parts = laterWeek.parts.map { part -> part.copy(assignmentSlots = part.assignmentSlots.map { it.copy(assignment = null) }) })
        assertTrue(showsMidweekProgramme(empty.copy(cancelledMeeting = "weekend")))
        assertEquals(false, showsMidweekProgramme(empty.copy(cancelledMeeting = "midweek")))
        assertEquals(false, showsMidweekProgramme(empty.copy(cancelled = true)))
    }

    @Test
    fun `a talk opens at its whole card for its hospitality host too`() {
        // Each role with a row on the card opens at that row; the host has none.
        assertEquals(listOf("talk:t-2", "talk:t-2:hospitality_host", "talk:t-2:opening_prayer", "talk:t-2:closing_prayer"), publicTalkCardAnchors("t-2"))
    }

    @Test
    fun `a target this view has not got names no entry`() {
        // Another week is showing.
        val firstSections = scheduleSectionsForWeek(schedule, LocalDate.parse("2030-01-07"))
        listOf("meeting:a-student", "support:s-attendant:weekend", "talk:t-2:speaker", "service:svc-2", "week:week-2")
            .forEach { assertNull(it, scheduleFocusEntryKey(it, firstSections)) }
        listOf(
            "",
            "meeting",
            "meeting:",
            "meeting: ",
            "meeting:a-student:extra",
            "meeting:a-gone",
            // Shown nowhere: the circuit overseer's talk.
            "meeting:a-hidden",
            // A support duty on a meeting its role doesn't serve at, or on none.
            "support:s-sound:weekend",
            "support:s-platform:midweek",
            "support:s-attendant",
            "support:s-attendant:sunday",
            "support::weekend",
            "talk:t-2:host",
            "talk:t-1:speaker",
            "service:svc-2:extra",
            "week:week-2:extra",
            "week:week-1",
            "elsewhere:week-2",
            "a:b:c:d",
        ).forEach { assertNull(it, scheduleFocusEntryKey(it, laterSections)) }
    }

    @Test
    fun `every assignment on the overview is on the schedule of its own week`() {
        // The same assignments WordPress lists for Ruth, through the app's own overview ids.
        val ruth = OwnAssignments(
            from = "2030-01-07",
            to = "2030-01-27",
            assignments = listOf(
                ownMeeting("a-student", "part-demonstration", "student"),
                ownMeeting("a-reader", "part-bible-study", "reader"),
            ),
            supportAssignments = listOf(
                OwnSupportAssignment(
                    assignmentId = "s-attendant",
                    weekId = "week-2",
                    meetingDate = "2030-01-17",
                    sundayDate = "2030-01-20",
                    cancelled = false,
                    role = "attendant",
                    meetingScope = "both",
                ),
            ),
            serviceAssignments = listOf(laterService),
            publicTalkAssignments = listOf(
                OwnPublicTalkAssignment(
                    talkId = "t-2",
                    date = "2030-01-20",
                    talkNumber = 2,
                    title = "Talk t-2",
                    status = "scheduled",
                    role = "watchtower_reader",
                ),
            ),
            terminology = terminology,
        )
        val occurrences = ruth.toOverview(LocalDate.parse("2030-01-08")).all
        assertEquals(6, occurrences.size)
        occurrences.forEach { occurrence ->
            // The card opens the schedule on its date's week, as the app does.
            val sections = scheduleSectionsForWeek(schedule, scheduleWeekStart(occurrence.date))
            val entry = scheduleFocusEntryKey(occurrence.stableId, sections)
            assertTrue(occurrence.stableId, scheduleEntries(sections, terminology).any { it.key == entry })
        }
    }

    @Test
    fun `the shared contract schedule has a row for every assignment it lists`() {
        val shared = JsonCodec.schedule(Files.readString(findRepositoryFile("contracts/fixtures/mobile-schedule-v2.json")))
        val week = shared.weeks.single()
        val sections = scheduleSectionsForWeek(shared, parseScheduleDateOrNull(week.meetingDate))
        val shown = week.parts.flatMap { part ->
            visibleMeetingSlots(part).mapNotNull { slot -> slot.assignment?.let { "meeting:${it.id}" } }
        }
        assertTrue(shown.isNotEmpty())
        shown.forEach { target -> assertEquals(target, "week:${week.id}", scheduleFocusEntryKey(target, sections)) }
        // Each support duty, opened on its own meeting's week, is on the week's one support card.
        assertTrue(week.supportAssignments.isNotEmpty())
        week.supportAssignments.forEach { support ->
            supportRoleMeetings(support.meetingScope).forEach { meeting ->
                val date = if (meeting == "midweek") week.meetingDate else week.weekendDate
                val meetingSections = scheduleSectionsForWeek(shared, parseScheduleDateOrNull(date))
                assertEquals("support-team:${week.id}", scheduleFocusEntryKey("support:${support.id}:$meeting", meetingSections))
            }
        }
        shared.publicTalks.forEach { talk ->
            val talkSections = scheduleSectionsForWeek(shared, parseScheduleDateOrNull(talk.date))
            listOf("speaker", "chairman", "watchtower_reader").forEach { role ->
                assertEquals("talk:${talk.id}", scheduleFocusEntryKey("talk:${talk.id}:$role", talkSections))
            }
        }
        shared.serviceAssignments.forEach { service ->
            val serviceSections = scheduleSectionsForWeek(shared, parseScheduleDateOrNull(service.date))
            assertEquals("service:${service.id}", scheduleFocusEntryKey("service:${service.id}", serviceSections))
        }
    }

    @Test
    fun `entries keep the schedule's order under their headings`() {
        assertEquals(
            listOf(
                "heading:midweek",
                "week:week-2",
                "heading:support-team",
                "support-team:week-2",
                "heading:public-talks",
                "talk:t-2",
                "heading:service",
                "service:svc-2",
            ),
            scheduleEntries(laterSections, terminology).map { it.key },
        )
        val headings = scheduleEntries(laterSections, terminology).filterIsInstance<ScheduleEntry.Heading>()
        assertEquals(
            listOf("Thursday meeting", "Support team", "Sunday meeting — Public talk", "Service schedule"),
            headings.map { it.title },
        )
        // One support card for the week, also when its midweek card isn't in this view.
        listOf(laterSections, laterSections.copy(meetingWeeks = emptyList())).forEach { sections ->
            assertEquals(
                listOf("support-team:week-2"),
                scheduleEntries(sections, terminology).filterIsInstance<ScheduleEntry.Support>().map { it.key },
            )
        }
        assertTrue(scheduleEntries(laterSections.copy(meetingWeeks = emptyList(), supportTeams = emptyList(), publicTalks = emptyList(), serviceAssignments = emptyList()), terminology).isEmpty())
        // All loaded dates: every week, each key once.
        val all = scheduleEntries(scheduleSectionsForWeek(schedule, null), terminology).map { it.key }
        assertEquals(all.distinct(), all)
        assertTrue(all.containsAll(listOf("week:week-1", "week:week-2", "talk:t-1", "talk:t-2", "service:svc-1", "service:svc-2")))
    }

    @Test
    fun `the cards above the schedule come in their order`() {
        assertEquals(
            listOf(ScheduleLead.UNAVAILABLE),
            scheduleLeads(loaded = false, hasNotices = true, adminScope = true, adminChangesSupported = true, empty = false),
        )
        assertEquals(
            listOf(ScheduleLead.WEEK_FILTER),
            scheduleLeads(loaded = true, hasNotices = false, adminScope = false, adminChangesSupported = true, empty = false),
        )
        assertEquals(
            listOf(ScheduleLead.NOTICES, ScheduleLead.WEEK_FILTER, ScheduleLead.EDIT_MODE),
            scheduleLeads(loaded = true, hasNotices = true, adminScope = true, adminChangesSupported = true, empty = false),
        )
        assertEquals(
            listOf(ScheduleLead.WEEK_FILTER, ScheduleLead.UPDATE_NEEDED, ScheduleLead.EMPTY),
            scheduleLeads(loaded = true, hasNotices = false, adminScope = true, adminChangesSupported = false, empty = true),
        )
    }

    @Test
    fun `the list keeps a card's top while the target fits and else leaves a quarter of the screen above it`() {
        // A 1,000 px list with 40 px padding at the top.
        // The target fits below the card's top: the card's date stays in view.
        assertEquals(0, scheduleFocusScrollOffset(targetTopInItem = 500, targetHeight = 200, viewportHeight = 1_000, topPadding = 40))
        // Just too low: the target goes a quarter of the way down.
        assertEquals(290, scheduleFocusScrollOffset(targetTopInItem = 500, targetHeight = 421, viewportHeight = 1_000, topPadding = 40))
        // Far down a long card, as with large text.
        assertEquals(2_540, scheduleFocusScrollOffset(targetTopInItem = 2_750, targetHeight = 300, viewportHeight = 1_000, topPadding = 40))
        // Taller than three quarters of the screen: it starts higher, so as much of it as fits shows.
        assertEquals(2_640, scheduleFocusScrollOffset(targetTopInItem = 2_750, targetHeight = 850, viewportHeight = 1_000, topPadding = 40))
        // Taller than the screen: it starts just below the list's own padding.
        assertEquals(2_750, scheduleFocusScrollOffset(targetTopInItem = 2_750, targetHeight = 1_400, viewportHeight = 1_000, topPadding = 40))
        // Never above the item's own top.
        assertEquals(0, scheduleFocusScrollOffset(targetTopInItem = 0, targetHeight = 1_400, viewportHeight = 1_000, topPadding = 40))
    }

    private fun ownMeeting(assignmentId: String, partId: String, role: String): OwnAssignment = OwnAssignment(
        weekId = "week-2",
        meetingDate = "2030-01-17",
        cancelled = false,
        partId = partId,
        section = "ministry",
        partNumber = 3,
        title = partId,
        role = role,
        assignmentId = assignmentId,
    )

    private fun week(
        id: String,
        meeting: String,
        weekend: String,
        parts: List<MeetingPart> = emptyList(),
        support: List<SupportAssignment> = emptyList(),
    ): MeetingWeek = MeetingWeek(
        id = id,
        weekDate = meeting,
        bibleReading = "",
        meetingDate = meeting,
        sundayDate = weekend,
        cancelled = false,
        rowVersion = "row-$id",
        parts = parts,
        supportAssignments = support,
        weekendDate = weekend,
    )

    private fun part(
        id: String,
        section: String,
        vararg slots: AssignmentSlot,
        circuitVisitRole: String? = null,
    ): MeetingPart = MeetingPart(
        id = id,
        section = section,
        partNumber = 1,
        title = id,
        duration = 5,
        partType = id,
        songNumber = null,
        startTimeOverride = null,
        assignments = slots.mapNotNull { it.assignment },
        assignmentSlots = slots.toList(),
        circuitVisitRole = circuitVisitRole,
    )

    private fun slot(role: String, assignmentId: String, name: String): AssignmentSlot = AssignmentSlot(
        role = role,
        assignment = PartAssignment(id = assignmentId, role = role, participantId = "p-$name", displayName = name),
        canChange = true,
        canClear = true,
    )

    private fun support(id: String, role: String, name: String, scope: String): SupportAssignment = SupportAssignment(
        id = id,
        role = role,
        participantId = "p-$name",
        displayName = name,
        roleLabel = role,
        meetingScope = scope,
    )

    private fun talk(id: String, date: String): PublicTalk = PublicTalk(
        id = id,
        date = date,
        talkNumber = 2,
        title = "Talk $id",
        speakerName = "Speaker $id",
        isLocal = true,
        speakerParticipantId = "speaker-$id",
        chairmanParticipantId = "chairman-$id",
        chairmanName = "Chairman $id",
        watchtowerReaderParticipantId = "reader-$id",
        watchtowerReaderName = "Reader $id",
        songNumber = 1,
        status = "scheduled",
        rowVersion = 7,
    )

    private fun service(id: String, date: String, kind: String = "weekday_group_lead"): ServiceAssignment = ServiceAssignment(
        id = id,
        kind = kind,
        slotKey = "$id:$date",
        date = date,
        groupId = 1,
        groupLabel = "Group 1",
        participantId = if (kind == "cart_group") null else "participant-$id",
        participantName = if (kind == "cart_group") null else "Participant $id",
        version = 3,
        canEdit = true,
        needsReview = false,
    )

    private fun findRepositoryFile(relativePath: String): Path {
        val start = Path.of(System.getProperty("user.dir")).toAbsolutePath()
        return generateSequence(start) { it.parent }
            .map { it.resolve(relativePath) }
            .firstOrNull { Files.isRegularFile(it) }
            ?: error("Could not find shared contract fixture: $relativePath")
    }
}

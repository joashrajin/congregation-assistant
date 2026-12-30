package za.org.congregationassistant.data

import java.time.LocalDate
import org.junit.Assert.assertEquals
import org.junit.Assert.assertNull
import org.junit.Test

class AssignmentOverviewTest {
    private val today = LocalDate.parse("2030-01-09")

    @Test
    fun `overview combines every supported assignment type in date order`() {
        val overview = assignments(
            meetingAssignments = listOf(meeting("meeting-1", "2030-01-09")),
            supportAssignments = listOf(support("support-1", "both")),
            serviceAssignments = listOf(service("service-1", "2030-01-10")),
            publicTalkAssignments = listOf(talk("talk-1", "2030-01-13")),
        ).toOverview(today)

        assertEquals(
            listOf(
                "meeting:meeting-1",
                "support:support-1:midweek",
                "service:service-1",
                // On the Sunday the talk comes first, as in WordPress's own list.
                "talk:talk-1:chairman",
                "support:support-1:weekend",
            ),
            overview.all.map(AssignmentOccurrence::stableId),
        )
        assertEquals(2, overview.todayCount)
        assertEquals(5, overview.thisWeekCount)
        assertEquals(5, overview.upcomingCount)
        assertEquals("meeting:meeting-1", overview.nextActive?.stableId)
    }

    @Test
    fun `the parts of one day are in WordPress's order, so both apps call the same one the next part`() {
        val sunday = "2030-01-13"
        val types = listOf("support", "service", "public_talk", "meeting_part")
        val remote = RemoteAssignmentOverview(
            contractVersion = 2,
            generatedAt = "2030-01-09T08:00:00Z",
            timezone = "Africa/Johannesburg",
            today = "2030-01-09",
            weekStart = "2030-01-07",
            weekEnd = "2030-01-13",
            revision = "rev-1",
            items = types.map { type ->
                RemoteAssignmentOverviewItem(
                    id = "$type:1",
                    occurrenceDate = sunday,
                    type = type,
                    // By title they would be the other way round.
                    title = "${types.indexOf(type)}",
                    role = "role",
                    roleLabel = "Role",
                    status = "active",
                    contextLabel = null,
                    previousDate = null,
                    rescheduled = false,
                    circuitVisit = false,
                    bucket = "thisWeek",
                    revision = "item-1",
                )
            },
        )
        val fromWordPress = assignments().copy(overview = remote).toOverview(today)
        assertEquals(
            listOf("meeting_part:1", "public_talk:1", "service:1", "support:1"),
            fromWordPress.all.map(AssignmentOccurrence::stableId),
        )
        assertEquals("meeting_part:1", fromWordPress.nextActive?.stableId)

        // The same worked out here, from a plugin without the overview.
        val workedOut = assignments(
            meetingAssignments = listOf(meeting("part", sunday)),
            supportAssignments = listOf(support("sound", "weekend")),
            serviceAssignments = listOf(service("cart", sunday)),
            publicTalkAssignments = listOf(talk("chair", sunday)),
        ).toOverview(today)
        assertEquals(
            listOf("meeting:part", "talk:chair:chairman", "service:cart", "support:sound:weekend"),
            workedOut.all.map(AssignmentOccurrence::stableId),
        )
    }

    @Test
    fun `cancelled duties remain visible but do not inflate glance counts`() {
        val overview = assignments(
            meetingAssignments = listOf(meeting("meeting-1", "2030-01-09", cancelled = true)),
            publicTalkAssignments = listOf(talk("talk-1", "2030-01-13", status = "cancelled")),
        ).toOverview(today)

        assertEquals(2, overview.all.size)
        assertEquals(0, overview.todayCount)
        assertEquals(0, overview.thisWeekCount)
        assertEquals(0, overview.upcomingCount)
        assertNull(overview.nextActive)
    }

    @Test
    fun `week buckets use Monday through Sunday and exclude past occurrences`() {
        val overview = assignments(
            serviceAssignments = listOf(
                service("past", "2030-01-08"),
                service("today", "2030-01-09"),
                service("sunday", "2030-01-13"),
                service("monday", "2030-01-14"),
            ),
        ).toOverview(today)

        assertEquals(listOf("service:today"), overview.today.map(AssignmentOccurrence::stableId))
        assertEquals(listOf("service:sunday"), overview.restOfWeek.map(AssignmentOccurrence::stableId))
        assertEquals(listOf("service:monday"), overview.later.map(AssignmentOccurrence::stableId))
    }

    @Test
    fun `support occurrence respects meeting scope and requested range`() {
        val overview = assignments(
            from = "2030-01-11",
            supportAssignments = listOf(support("support-1", "both")),
        ).toOverview(today)

        assertEquals(
            listOf("support:support-1:weekend"),
            overview.all.map(AssignmentOccurrence::stableId),
        )
    }

    @Test
    fun `malformed dates are omitted and reported without crashing the overview`() {
        val overview = assignments(
            meetingAssignments = listOf(meeting("meeting-1", "not-a-date")),
            serviceAssignments = listOf(service("service-1", "2030-01-09")),
        ).toOverview(today)

        assertEquals(listOf("service:service-1"), overview.all.map(AssignmentOccurrence::stableId))
        assertEquals(1, overview.invalidItemCount)
    }

    @Test
    fun `duplicate derived chairman projections are not separate duties`() {
        val shared = meeting("shared", "2030-01-09")
        val overview = assignments(
            meetingAssignments = listOf(
                shared.copy(
                    assignmentId = "opening-assignment",
                    partId = "opening",
                    role = "chairman",
                    title = "Opening comments",
                ),
                shared.copy(
                    assignmentId = "concluding-assignment",
                    partId = "conclusion",
                    role = "chairman",
                    title = "Concluding Comments",
                ),
            ),
        ).toOverview(today)

        assertEquals(0, overview.all.size)
    }

    @Test
    fun `rescheduled and circuit visit context survives overview normalization`() {
        val overview = assignments(
            meetingAssignments = listOf(
                meeting("meeting-1", "2030-01-09").copy(
                    nominalMeetingDate = "2030-01-08",
                    rescheduled = true,
                    circuitVisit = true,
                ),
            ),
        ).toOverview(today)

        val occurrence = overview.all.single()
        assertEquals(LocalDate.parse("2030-01-08"), occurrence.previousDate)
        assertEquals(true, occurrence.circuitVisit)
    }

    private fun assignments(
        from: String = "2030-01-01",
        meetingAssignments: List<OwnAssignment> = emptyList(),
        supportAssignments: List<OwnSupportAssignment> = emptyList(),
        serviceAssignments: List<ServiceAssignment> = emptyList(),
        publicTalkAssignments: List<OwnPublicTalkAssignment> = emptyList(),
    ) = OwnAssignments(
        from = from,
        to = "2030-03-31",
        assignments = meetingAssignments,
        supportAssignments = supportAssignments,
        serviceAssignments = serviceAssignments,
        publicTalkAssignments = publicTalkAssignments,
        terminology = ScheduleTerminology(
            midweekMeetingLabel = "Midweek meeting",
            weekendMeetingLabel = "Weekend meeting",
            publicTalkLabel = "Public talk",
        ),
    )

    @Test
    fun `away talks appear in overview timeline and glance card`() {
        val remoteOverview = RemoteAssignmentOverview(
            contractVersion = 2,
            generatedAt = "2030-01-09T08:00:00Z",
            timezone = "Africa/Johannesburg",
            today = "2030-01-09",
            weekStart = "2030-01-07",
            weekEnd = "2030-01-13",
            revision = "rev-1",
            items = listOf(
                RemoteAssignmentOverviewItem(
                    id = "away-talk:away-1",
                    occurrenceDate = "2030-01-13",
                    type = "public_talk",
                    title = "No. 42 · How Love Conquers Hatred",
                    role = "away_speaker",
                    roleLabel = "Away speaker · Hollybank",
                    status = "active",
                    contextLabel = null,
                    previousDate = null,
                    rescheduled = false,
                    circuitVisit = false,
                    bucket = "thisWeek",
                    revision = "item-rev-1",
                ),
            ),
        )
        val fromRemote = assignments().copy(overview = remoteOverview).toOverview(today)
        assertEquals(0, fromRemote.invalidItemCount)
        assertEquals(1, fromRemote.thisWeekCount)
        val occurrence = fromRemote.restOfWeek.single()
        assertEquals("away-talk:away-1", occurrence.stableId)
        assertEquals("Away public talk", occurrence.categoryLabel)
        assertEquals("Away speaker · Hollybank", occurrence.roleLabel)
        assertEquals("away-talk:away-1", fromRemote.nextActive?.stableId)

        val fromFallback = assignments().copy(
            awayTalkAssignments = listOf(
                OwnAwayTalkAssignment(
                    id = "away-2",
                    date = "2030-01-20",
                    talkNumber = 7,
                    title = "Imitate the God of Mercy",
                    destination = "Westside",
                ),
            ),
        ).toOverview(today)
        assertEquals(0, fromFallback.invalidItemCount)
        val fallbackOccurrence = fromFallback.later.single()
        assertEquals("away-talk:away-2", fallbackOccurrence.stableId)
        assertEquals("Away public talk", fallbackOccurrence.categoryLabel)
        assertEquals("No. 7 · Imitate the God of Mercy", fallbackOccurrence.title)
        assertEquals("Away speaker · Westside", fallbackOccurrence.roleLabel)
    }

    @Test
    fun `hospitality host assignments appear in remote and fallback overview under public_talk`() {
        val remoteOverview = RemoteAssignmentOverview(
            contractVersion = 2,
            generatedAt = "2030-01-09T08:00:00Z",
            timezone = "Africa/Johannesburg",
            today = "2030-01-09",
            weekStart = "2030-01-07",
            weekEnd = "2030-01-13",
            revision = "rev-hosp-1",
            items = listOf(
                RemoteAssignmentOverviewItem(
                    id = "talk:talk-9:hospitality_host",
                    occurrenceDate = "2030-01-13",
                    type = "public_talk",
                    title = "No. 23 · Why Pray?",
                    role = "hospitality_host",
                    roleLabel = "Hospitality host",
                    status = "active",
                    contextLabel = "Vic Visitor",
                    previousDate = null,
                    rescheduled = false,
                    circuitVisit = false,
                    bucket = "thisWeek",
                    revision = "item-rev-hosp-1",
                ),
            ),
        )
        val fromRemote = assignments().copy(overview = remoteOverview).toOverview(today)
        assertEquals(0, fromRemote.invalidItemCount)
        assertEquals(1, fromRemote.thisWeekCount)
        val remoteItem = fromRemote.restOfWeek.single()
        assertEquals("talk:talk-9:hospitality_host", remoteItem.stableId)
        assertEquals("Weekend meeting — Public talk", remoteItem.categoryLabel)
        assertEquals("Hospitality host", remoteItem.roleLabel)
        assertEquals("talk:talk-9:hospitality_host", fromRemote.nextActive?.stableId)

        val fromFallback = assignments(
            publicTalkAssignments = listOf(
                OwnPublicTalkAssignment(
                    talkId = "talk-9",
                    date = "2030-01-13",
                    role = "hospitality_host",
                    roleLabel = "Hospitality host",
                    title = "Why Pray?",
                    talkNumber = 23,
                    status = "planned",
                ),
            ),
        ).toOverview(today)
        assertEquals(0, fromFallback.invalidItemCount)
        assertEquals(1, fromFallback.thisWeekCount)
        val fallbackItem = fromFallback.restOfWeek.single()
        assertEquals("talk:talk-9:hospitality_host", fallbackItem.stableId)
        assertEquals("Hospitality host", fallbackItem.roleLabel)
    }

    private fun meeting(
        id: String,
        date: String,
        cancelled: Boolean = false,
    ) = OwnAssignment(
        weekId = "week-$id",
        meetingDate = date,
        cancelled = cancelled,
        partId = "part-$id",
        section = "living_as_christians",
        partNumber = 1,
        title = "Apply Yourself to Reading and Teaching",
        role = "student",
        assignmentId = id,
        roleLabel = "Student",
    )

    private fun support(id: String, scope: String) = OwnSupportAssignment(
        assignmentId = id,
        weekId = "week-$id",
        meetingDate = "2030-01-09",
        sundayDate = "2030-01-13",
        cancelled = false,
        role = "attendant",
        roleLabel = "Attendant",
        meetingScope = scope,
        weekendDate = "2030-01-13",
    )

    private fun service(id: String, date: String) = ServiceAssignment(
        id = id,
        kind = "weekday_group_lead",
        slotKey = "weekday_group_lead:$date",
        date = date,
        groupId = 1,
        groupLabel = "Group 1",
        participantId = "participant-1",
        participantName = "Example Person",
        version = 1,
        canEdit = false,
        needsReview = false,
        kindLabel = "Weekday group lead",
    )

    private fun talk(
        id: String,
        date: String,
        status: String = "planned",
    ) = OwnPublicTalkAssignment(
        talkId = id,
        date = date,
        talkNumber = 12,
        title = "A hopeful future",
        status = status,
        role = "chairman",
        roleLabel = "Chairman",
    )
}

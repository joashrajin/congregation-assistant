package za.org.congregationassistant.ui.screens

import org.junit.Assert.assertEquals
import org.junit.Assert.assertFalse
import org.junit.Assert.assertNull
import org.junit.Assert.assertTrue
import org.junit.Test
import za.org.congregationassistant.data.MeetingPart
import za.org.congregationassistant.data.MeetingWeek
import za.org.congregationassistant.data.OwnAssignment
import za.org.congregationassistant.data.OwnAssignments
import za.org.congregationassistant.data.PartAssignment
import za.org.congregationassistant.data.PublicTalk
import za.org.congregationassistant.data.Schedule
import za.org.congregationassistant.data.ScheduleTerminology
import za.org.congregationassistant.data.toOverview
import java.time.LocalDate

class NextMeetingsTest {
    private val thisWeek = week("2030-01-07", meeting = "2030-01-10")
    // A convention week has no midweek meeting.
    private val convention = week("2030-01-14", meeting = "2030-01-17", cancelled = true)
    // A circuit overseer visit moves the midweek meeting from Thursday to Tuesday.
    private val circuitVisit = week(
        "2030-01-21",
        meeting = "2030-01-22",
        nominal = "2030-01-24",
        rescheduled = true,
        circuitVisit = true,
    )
    private val schedule = Schedule(
        from = "2030-01-07",
        to = "2030-01-27",
        // Out of order on purpose: the soonest meeting wins, not the first row.
        weeks = listOf(circuitVisit, convention, thisWeek),
        serviceAssignments = emptyList(),
        publicTalks = emptyList(),
        terminology = ScheduleTerminology(midweekMeetingLabel = "Thursday meeting"),
    )

    private fun midweekDate(today: String): LocalDate? =
        nextMidweekMeeting(schedule, LocalDate.parse(today))?.date

    @Test
    fun `the next midweek meeting is the soonest one from today on`() {
        assertEquals(LocalDate.parse("2030-01-10"), midweekDate("2030-01-08"))
        // On the meeting day itself it is still the next meeting.
        assertEquals(LocalDate.parse("2030-01-10"), midweekDate("2030-01-10"))
    }

    @Test
    fun `a cancelled week is skipped and a moved meeting keeps its new day`() {
        assertEquals(LocalDate.parse("2030-01-22"), midweekDate("2030-01-11"))
        // Once the moved Tuesday meeting is over it is not "next", even before its usual Thursday.
        assertNull(midweekDate("2030-01-23"))
    }

    @Test
    fun `a week without a weekend meeting still has its midweek one, and the other way round`() {
        fun next(cancelledMeeting: String) = nextMidweekMeeting(
            schedule.copy(weeks = listOf(thisWeek.copy(cancelledMeeting = cancelledMeeting), circuitVisit)),
            LocalDate.parse("2030-01-08"),
        )?.date
        assertEquals(LocalDate.parse("2030-01-10"), next("weekend"))
        assertEquals(LocalDate.parse("2030-01-22"), next("midweek"))
    }

    @Test
    fun `the midweek meeting carries the congregation's own name for it`() {
        assertEquals("Thursday meeting", nextMidweekMeeting(schedule, LocalDate.parse("2030-01-08"))?.label)
    }

    @Test
    fun `there is no next midweek meeting without a schedule or after its last week`() {
        assertNull(nextMidweekMeeting(null, LocalDate.parse("2030-01-08")))
        assertNull(midweekDate("2030-01-25"))
        val unreadable = schedule.copy(weeks = listOf(week("2030-01-07", meeting = "soon")))
        assertNull(nextMidweekMeeting(unreadable, LocalDate.parse("2030-01-08")))
    }

    @Test
    fun `the next meetings are listed soonest first`() {
        val sunday = talk("2030-01-13")
        fun listed(today: String): List<String> = LocalDate.parse(today).let {
            comingUpItems(it, overview = null, nextPublicTalk = sunday, midweekMeeting = nextMidweekMeeting(schedule, it))
        }.map(ComingUpItem::key)
        assertEquals(listOf("midweek:week-2030-01-07", "talk:talk-2030-01-13"), listed("2030-01-08"))
        // On Saturday the public talk comes first.
        assertEquals(listOf("talk:talk-2030-01-13", "midweek:week-2030-01-21"), listed("2030-01-12"))
    }

    @Test
    fun `nothing is assigned only when the overview holds nothing at all`() {
        val nothing = OwnAssignments(
            from = "2030-01-07",
            to = "2030-04-07",
            assignments = emptyList(),
            supportAssignments = emptyList(),
            serviceAssignments = emptyList(),
            publicTalkAssignments = emptyList(),
        )
        val today = LocalDate.parse("2030-01-08")
        assertTrue(nothingAssigned(nothing.toOverview(today)))

        val reading = OwnAssignment(
            weekId = "week-2030-01-21",
            meetingDate = "2030-03-07",
            cancelled = false,
            partId = "part-reading",
            section = "treasures",
            partNumber = 3,
            title = "Bible Reading",
            role = "student",
            assignmentId = "assignment-reading",
            roleLabel = "Student",
        )
        // An assignment two months away is something, and it leads the Overview.
        assertFalse(nothingAssigned(nothing.copy(assignments = listOf(reading)).toOverview(today)))
    }

    private fun talk(date: String) = PublicTalk(
        id = "talk-$date",
        date = date,
        talkNumber = 7,
        title = "Why Pray?",
        speakerName = "Sam Local",
        isLocal = true,
        speakerParticipantId = null,
        chairmanParticipantId = null,
        chairmanName = null,
        watchtowerReaderParticipantId = null,
        watchtowerReaderName = null,
        songNumber = null,
        status = "planned",
        rowVersion = 1,
    )

    private fun week(
        weekDate: String,
        meeting: String,
        cancelled: Boolean = false,
        nominal: String = meeting,
        rescheduled: Boolean = false,
        circuitVisit: Boolean = false,
    ): MeetingWeek {
        val reading = PartAssignment(id = "assignment-reading", role = "student", participantId = "participant-2", displayName = "Jordan Ellis")
        return MeetingWeek(
            id = "week-$weekDate",
            weekDate = weekDate,
            bibleReading = "Proverbs 4–6",
            meetingDate = meeting,
            sundayDate = weekDate,
            cancelled = cancelled,
            rowVersion = "1",
            parts = listOf(
                MeetingPart(
                    id = "part-reading",
                    section = "treasures",
                    partNumber = 3,
                    title = "Bible Reading",
                    duration = 4,
                    partType = "student",
                    songNumber = null,
                    startTimeOverride = null,
                    assignments = listOf(reading),
                ),
            ),
            supportAssignments = emptyList(),
            nominalMeetingDate = nominal,
            circuitVisit = circuitVisit,
            rescheduled = rescheduled,
        )
    }
}

package za.org.congregationassistant.ui.screens

import java.time.LocalDate
import java.time.YearMonth
import java.util.Locale
import org.junit.After
import org.junit.Assert.assertEquals
import org.junit.Assert.assertFalse
import org.junit.Assert.assertNull
import org.junit.Assert.assertTrue
import org.junit.Before
import org.junit.Test
import za.org.congregationassistant.data.AssignmentSlot
import za.org.congregationassistant.data.ConfiguredSupportRole
import za.org.congregationassistant.data.DraftKind
import za.org.congregationassistant.data.DraftTalkRole
import za.org.congregationassistant.data.MeetingPart
import za.org.congregationassistant.data.MeetingWeek
import za.org.congregationassistant.data.PartAssignment
import za.org.congregationassistant.data.PublicTalk
import za.org.congregationassistant.data.Schedule
import za.org.congregationassistant.data.ScheduleDraft
import za.org.congregationassistant.data.ScheduleTerminology
import za.org.congregationassistant.data.ServiceAssignment
import za.org.congregationassistant.data.StudentSlip
import za.org.congregationassistant.data.SupportAssignment
import za.org.congregationassistant.data.SupportCopy
import za.org.congregationassistant.data.SupportCopySection
import za.org.congregationassistant.data.SupportPolicy

/** Where the schedule says that a month is not published, and where whoever plans it publishes it. */
class ScheduleDraftSectionsTest {
    private val originalLocale = Locale.getDefault()

    @Before
    fun useEnglish() = Locale.setDefault(Locale.ENGLISH)

    @After
    fun restoreLocale() = Locale.setDefault(originalLocale)

    private val january = YearMonth.of(2030, 1)
    private val february = YearMonth.of(2030, 2)
    private val terminology = ScheduleTerminology(
        midweekMeetingDay = "thursday",
        midweekMeetingDayLabel = "Thursday",
        midweekMeetingLabel = "Thursday meeting",
        weekendMeetingDay = "sunday",
        weekendMeetingDayLabel = "Sunday",
        weekendMeetingLabel = "Sunday meeting",
        publicTalkLabel = "Public talk",
    )

    // The week of Monday 28 January is January's, also its meetings of 31 January and 3 February.
    private val lastOfJanuary = week("week-jan", "2030-01-31", "2030-02-03", support = listOf(support("s-jan", "Jordan")))
    private val firstOfFebruary = week("week-feb", "2030-02-07", "2030-02-10")
    private val schedule = Schedule(
        from = "2030-01-28",
        to = "2030-02-28",
        weeks = listOf(lastOfJanuary, firstOfFebruary),
        serviceAssignments = listOf(service("svc-jan", "2030-02-02"), service("svc-feb", "2030-02-05", name = "")),
        publicTalks = listOf(talk("t-jan", "2030-02-03")),
        contractVersion = 2,
        terminology = terminology,
    )
    private val januaryWeek = LocalDate.of(2030, 1, 28)
    private val februaryWeek = LocalDate.of(2030, 2, 4)

    private fun keys(schedule: Schedule, weekStart: LocalDate?): List<String> =
        scheduleEntries(scheduleSectionsForWeek(schedule, weekStart), terminology).map(ScheduleEntry::key)

    private fun hidden(vararg kinds: DraftKind, month: YearMonth = february) = kinds.associateWith { setOf(month) }

    private fun draft(kind: DraftKind, month: YearMonth, published: Boolean = false, waiting: Int = 2) = ScheduleDraft(
        kind = kind,
        month = month,
        published = published,
        waiting = waiting,
        people = waiting,
        firstDate = null,
        daysLeft = null,
        urgent = false,
    )

    @Test
    fun `an older plugin's schedule is as it was`() {
        val sections = scheduleSectionsForWeek(schedule, februaryWeek)
        assertEquals(emptyList<ScheduleDraft>(), sections.drafts)
        assertTrue(sections.notPublished.isEmpty())
        assertEquals(
            listOf("heading:midweek", "week:week-feb", "heading:service", "service:svc-feb"),
            keys(schedule, februaryWeek),
        )
    }

    @Test
    fun `a section with nothing published in the week's month says it once`() {
        val waiting = schedule.copy(unpublishedMonths = hidden(DraftKind.SUPPORT, DraftKind.SERVICE, DraftKind.PUBLIC_TALKS))
        assertEquals(
            listOf(
                "heading:midweek", "week:week-feb",
                "heading:support-team", "not-published:support:2030-02",
                "heading:public-talks", "not-published:publicTalks:2030-02",
                // In the place of its rows, which have no name.
                "heading:service", "not-published:service:2030-02",
            ),
            keys(waiting, februaryWeek),
        )
        // January is published, so its week says nothing of it.
        assertFalse(keys(waiting, januaryWeek).any { it.startsWith("not-published") })
        // With every week in view the note stands after January's rows.
        assertEquals(
            listOf("heading:service", "service:svc-jan", "not-published:service:2030-02"),
            keys(waiting, null).takeLast(3),
        )
    }

    @Test
    fun `a schedule this congregation does not use says nothing`() {
        val unused = schedule.copy(
            weeks = schedule.weeks.map { it.copy(supportAssignments = emptyList()) },
            serviceAssignments = emptyList(),
            publicTalks = emptyList(),
            unpublishedMonths = hidden(DraftKind.SUPPORT, DraftKind.SERVICE, DraftKind.PUBLIC_TALKS),
        )
        assertEquals(listOf("heading:midweek", "week:week-feb"), keys(unused, februaryWeek))
        assertFalse(unused.hidesTalkOn("2030-02-10"))
    }

    @Test
    fun `a week without meetings has no support team still to come`() {
        val away = schedule.copy(
            weeks = listOf(lastOfJanuary, firstOfFebruary.copy(cancelled = true)),
            unpublishedMonths = hidden(DraftKind.SUPPORT),
        )
        assertFalse(keys(away, februaryWeek).any { it.startsWith("not-published") })
    }

    @Test
    fun `whoever plans has one bar for each month with something to say hoisted above sections`() {
        val planned = schedule.copy(
            unpublishedMonths = hidden(DraftKind.MIDWEEK, DraftKind.SERVICE),
            drafts = listOf(
                draft(DraftKind.MIDWEEK, february, waiting = 0),
                draft(DraftKind.SUPPORT, january, published = true, waiting = 0),
                draft(DraftKind.SERVICE, january, published = true),
                draft(DraftKind.SERVICE, february),
                draft(DraftKind.PUBLIC_TALKS, YearMonth.of(2030, 3)),
            ),
        )
        assertEquals(
            listOf(
                "heading:drafts", "draft:service:2030-02", "draft:midweek:2030-02",
                "heading:midweek", "week:week-feb",
                "heading:service", "service:svc-feb",
            ),
            keys(planned, februaryWeek),
        )
        assertEquals(
            listOf("heading:drafts", "draft:service:2030-01", "heading:midweek"),
            keys(planned, januaryWeek).take(3),
        )
        assertEquals(
            listOf("heading:service", "service:svc-jan"),
            keys(planned, januaryWeek).takeLast(2),
        )
        // Every week in view: active draft bars are hoisted above all sections.
        assertEquals(
            listOf(
                "heading:drafts",
                "draft:service:2030-01",
                "draft:service:2030-02",
                "draft:publicTalks:2030-03",
                "draft:midweek:2030-02",
                "heading:midweek",
            ),
            keys(planned, null).take(6),
        )
    }

    @Test
    fun `hoisted draft bars place urgent soonest-first drafts before non-urgent and empty drafts`() {
        val planned = schedule.copy(
            drafts = listOf(
                draft(DraftKind.MIDWEEK, january, waiting = 0),
                draft(DraftKind.SERVICE, january, waiting = 3).copy(firstDate = LocalDate.of(2030, 1, 29), urgent = false),
                draft(DraftKind.PUBLIC_TALKS, january, waiting = 2).copy(firstDate = LocalDate.of(2030, 2, 3), urgent = true),
                draft(DraftKind.SUPPORT, january, waiting = 6).copy(firstDate = LocalDate.of(2030, 1, 31), urgent = true),
            ),
        )
        assertEquals(
            listOf(
                "heading:drafts",
                "draft:support:2030-01",
                "draft:publicTalks:2030-01",
                "draft:service:2030-01",
                "draft:midweek:2030-01",
                "heading:midweek",
            ),
            keys(planned, januaryWeek).take(6),
        )
    }

    @Test
    fun `a support team that is only there to say it is locked has no bar about choosing names`() {
        fun barsFor(policy: SupportPolicy) = scheduleSectionsForWeek(
            schedule.copy(
                weeks = listOf(lastOfJanuary, firstOfFebruary.copy(supportPolicy = policy)),
                supportRoles = mapOf("sound" to ConfiguredSupportRole("Sound", enabled = true, meetingScope = "both")),
                drafts = listOf(draft(DraftKind.SUPPORT, february, waiting = 0)),
            ),
            februaryWeek,
            canChangeSupport = true,
        )
        val open = barsFor(SupportPolicy(canEdit = true, canClear = true))
        assertEquals(1, open.supportTeams.size)
        assertEquals(listOf(february), open.drafts.map { it.month })
        val locked = barsFor(SupportPolicy(canEdit = false, canClear = false, actionReasonCode = "support_month_archived"))
        assertEquals(1, locked.supportTeams.size)
        assertEquals(emptyList<ScheduleDraft>(), locked.drafts)
    }

    @Test
    fun `an afternoon lead belongs to the month of its own date`() {
        val lead = service("svc-lead", "2030-02-02").copy(kind = "first_week_afternoon_lead", draft = true)
        val planned = schedule.copy(serviceAssignments = listOf(lead), drafts = listOf(draft(DraftKind.SERVICE, february)))
        // Shown in the last week of January, and its February publish bar is hoisted to the top.
        val entries = keys(planned, januaryWeek)
        assertEquals(listOf("heading:drafts", "draft:service:2030-02", "heading:midweek"), entries.take(3))
        assertEquals(listOf("heading:service", "service:svc-lead"), entries.takeLast(2))
    }

    @Test
    fun `the list of public talks says which months are to come`() {
        val talks = listOf(talk("t-jan", "2030-02-03"), talk("t-feb", "2030-02-10"))
        fun keys(schedule: Schedule, today: LocalDate = LocalDate.of(2030, 1, 30)) = publicTalkEntries(schedule, schedule.publicTalks, today).map(ScheduleEntry::key)
        assertEquals(listOf("talk:t-jan"), keys(schedule))
        assertEquals(
            listOf("talk:t-jan", "not-published:publicTalks:2030-02"),
            keys(schedule.copy(unpublishedMonths = hidden(DraftKind.PUBLIC_TALKS))),
        )
        val planned = schedule.copy(publicTalks = talks, drafts = listOf(draft(DraftKind.PUBLIC_TALKS, february), draft(DraftKind.PUBLIC_TALKS, january)))
        assertEquals(listOf("draft:publicTalks:2030-01", "talk:t-jan", "draft:publicTalks:2030-02", "talk:t-feb"), keys(planned))
        assertFalse("draft:publicTalks:2030-01" in keys(planned, LocalDate.of(2030, 2, 6)))
    }

    @Test
    fun `an empty place of a talk says whether it is not assigned or not published`() {
        val talk = talk("t", "2030-02-10")
        assertEquals("Riley", talk.placeText(DraftTalkRole.CHAIRMAN, "Riley"))
        assertEquals("Not assigned", talk.placeText(DraftTalkRole.CHAIRMAN, null))
        val waiting = talk.copy(notPublished = setOf(DraftTalkRole.CHAIRMAN))
        assertEquals("Not published yet", waiting.placeText(DraftTalkRole.CHAIRMAN, " "))
        assertFalse(waiting.talkNotPublished)
        assertTrue(waiting.copy(notPublished = setOf(DraftTalkRole.SPEAKER), title = "", talkNumber = null, speakerName = "").talkNotPublished)

        val hidden = schedule.copy(unpublishedMonths = hidden(DraftKind.PUBLIC_TALKS))
        assertTrue(hidden.hidesTalkOn("2030-02-10"))
        // Sunday 3 February is in January's last week.
        assertFalse(hidden.hidesTalkOn("2030-02-03"))
        assertFalse(hidden.copy(drafts = emptyList()).hidesTalkOn("2030-02-10"))
        assertFalse(hidden.copy(weeks = listOf(firstOfFebruary.copy(cancelledMeeting = "weekend"))).hidesTalkOn("2030-02-10"))
    }

    @Test
    fun `a copied text says that a name in it waits`() {
        val slips = listOf(slip("part-1", "Name: Ruth"), slip("part-2", "Name: Anele"))
        val copy = SupportCopy(
            message = "Welcome: Jordan\nSound: Robin",
            sections = listOf(copySection("welcome", "Welcome: Jordan"), copySection("sound", "Sound: Robin")),
            complete = true,
        )
        val week = lastOfJanuary.copy(
            parts = listOf(part("part-1", "Ruth", draft = true), part("part-2", "Anele", draft = false)),
            supportAssignments = listOf(support("s-1", "Jordan"), support("s-2", "Robin", draft = true)),
            studentSlips = slips,
            supportCopy = copy,
        )
        assertEquals(listOf("Draft, not published yet\n\nName: Ruth", "Name: Anele"), week.markedStudentSlips().map(StudentSlip::message))
        val marked = requireNotNull(week.markedSupportCopy())
        assertEquals("Draft, not published yet\n\nWelcome: Jordan\nSound: Robin", marked.message)
        assertEquals(listOf("Welcome: Jordan", "Draft, not published yet\n\nSound: Robin"), marked.sections.map(SupportCopySection::message))
        assertNull(lastOfJanuary.markedSupportCopy())

        assertTrue(week.showsAnyName())
        assertFalse(lastOfJanuary.copy(parts = listOf(part("part-1", null, draft = false))).showsAnyName())
    }

    private fun week(id: String, meeting: String, weekend: String, support: List<SupportAssignment> = emptyList()) = MeetingWeek(
        id = id,
        weekDate = meeting,
        bibleReading = "",
        meetingDate = meeting,
        sundayDate = weekend,
        cancelled = false,
        rowVersion = "row-$id",
        parts = listOf(part("part-$id", "Chris", draft = false)),
        supportAssignments = support,
        weekendDate = weekend,
    )

    private fun part(id: String, name: String?, draft: Boolean): MeetingPart {
        val assignment = name?.let { PartAssignment(id = "a-$id", role = "student", participantId = "p-$it", displayName = it, draft = draft) }
        return MeetingPart(
            id = id,
            section = "ministry",
            partNumber = 1,
            title = id,
            duration = 5,
            partType = "startingConversation",
            songNumber = null,
            startTimeOverride = null,
            assignments = listOfNotNull(assignment),
            assignmentSlots = listOf(AssignmentSlot(role = "student", assignment = assignment, canChange = true, canClear = true)),
        )
    }

    private fun support(id: String, name: String, draft: Boolean = false) = SupportAssignment(
        id = id,
        role = "attendant",
        participantId = "p-$name",
        displayName = name,
        draft = draft,
    )

    private fun copySection(key: String, message: String) =
        SupportCopySection(key = key, label = key, message = message, assigned = 1, total = 1)

    private fun slip(partId: String, message: String) = StudentSlip(
        weekId = "week-jan",
        partId = partId,
        partNumber = 1,
        title = partId,
        classroom = "main",
        classroomLabel = "Main hall",
        studentName = "",
        month = 1,
        year = 2030,
        message = message,
    )

    private fun service(id: String, date: String, name: String = "Thabo") = ServiceAssignment(
        id = id,
        kind = "weekday_group_lead",
        slotKey = "$id:$date",
        date = date,
        groupId = 1,
        groupLabel = "Group 1",
        participantId = "p-$id",
        participantName = name,
        version = 1,
        canEdit = true,
        needsReview = false,
    )

    private fun talk(id: String, date: String) = PublicTalk(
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
        status = "planned",
        rowVersion = 1,
    )
}

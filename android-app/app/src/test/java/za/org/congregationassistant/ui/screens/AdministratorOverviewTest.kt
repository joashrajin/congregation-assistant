package za.org.congregationassistant.ui.screens

import java.nio.file.Files
import java.nio.file.Path
import java.time.LocalDate
import java.time.YearMonth
import java.util.Locale
import org.json.JSONObject
import org.junit.After
import org.junit.Assert.assertEquals
import org.junit.Assert.assertFalse
import org.junit.Assert.assertNotNull
import org.junit.Assert.assertNull
import org.junit.Assert.assertTrue
import org.junit.Before
import org.junit.Test
import za.org.congregationassistant.data.AdminOverview
import za.org.congregationassistant.data.AdminOverviewAttendance
import za.org.congregationassistant.data.AdminOverviewReports
import za.org.congregationassistant.data.DeviceMode
import za.org.congregationassistant.data.DraftKind
import za.org.congregationassistant.data.JsonCodec
import za.org.congregationassistant.data.Schedule
import za.org.congregationassistant.data.ScheduleDraft
import za.org.congregationassistant.ui.AdminNeed
import za.org.congregationassistant.ui.AdminNeedKind
import za.org.congregationassistant.ui.AdminNeeds
import za.org.congregationassistant.ui.AdminNeedsKnown
import za.org.congregationassistant.ui.AdminOverviewRead
import za.org.congregationassistant.ui.AdminOverviewUiState
import za.org.congregationassistant.ui.AppSession
import za.org.congregationassistant.ui.AppUiState
import za.org.congregationassistant.ui.MeetingCard
import za.org.congregationassistant.ui.MeetingCardNote
import za.org.congregationassistant.ui.MeetingCards
import za.org.congregationassistant.ui.MeetingCardsWeek
import za.org.congregationassistant.ui.OpenPart
import za.org.congregationassistant.ui.OpenPartState
import za.org.congregationassistant.ui.meetingCards

/** The words of an administrator's Overview, and that what is not known is never said as nothing. */
class AdministratorOverviewTest {
    private val originalLocale = Locale.getDefault()
    private val fixture = JSONObject(Files.readString(repositoryFile("contracts/fixtures/mobile-overview-meeting-cards-v1.json")))

    /** Tuesday of the fixture's first week: both its meetings are still to come. */
    private val today = LocalDate.of(2030, 1, 8)

    @Before
    fun useEnglish() = Locale.setDefault(Locale.ENGLISH)

    @After
    fun restoreLocale() = Locale.setDefault(originalLocale)

    private fun schedule(): Schedule = JsonCodec.schedule(fixture.getJSONObject("schedules").getJSONObject("coordinator").toString())

    private fun needs(known: AdminNeedsKnown, vararg needs: Pair<AdminNeedKind, Int>) =
        AdminNeeds(needs.map { (kind, count) -> AdminNeed(kind, count) }, known)

    private fun administrator(
        needs: AdminNeeds,
        reports: AdminOverviewReports? = null,
        attendance: AdminOverviewAttendance? = null,
        drafts: List<ScheduleDraft> = emptyList(),
        actions: AdministratorOverviewActions = AdministratorOverviewActions(),
        today: LocalDate? = null,
    ) = AdministratorOverview(
        needs = needs,
        reports = reports,
        attendance = attendance,
        meetings = null,
        scheduleLoaded = false,
        canChoose = { false },
        linked = false,
        actions = actions,
        drafts = drafts,
        today = today,
    )

    private fun card(date: LocalDate, note: MeetingCardNote? = null, speaker: String? = null) =
        MeetingCard("midweek", date, note, visitingSpeaker = speaker, openParts = emptyList())

    @Test
    fun `the header counts kinds, and says nothing waits only when that is known`() {
        val all = AdminNeedsKnown.ALL
        assertEquals("Nothing waiting", adminNeedsTitle(needs(all)))
        assertEquals("1 thing to sort out", adminNeedsTitle(needs(all, AdminNeedKind.REPORTS_MISSING to 18)))
        val two = arrayOf(AdminNeedKind.REQUESTS to 2, AdminNeedKind.OPEN_PARTS to 3)
        assertEquals("2 things to sort out", adminNeedsTitle(needs(all, *two)))
        assertNull(adminNeedsNote(needs(all, *two)))

        assertEquals("Checking what needs you…", adminNeedsTitle(needs(AdminNeedsKnown.CHECKING)))
        assertEquals("Some numbers could not be loaded.", adminNeedsTitle(needs(AdminNeedsKnown.SOME)))
        // Said once: as the title, or under the number that may still grow.
        assertNull(adminNeedsNote(needs(AdminNeedsKnown.SOME)))
        assertEquals("Some numbers could not be loaded.", adminNeedsNote(needs(AdminNeedsKnown.SOME, *two)))
        assertEquals("Checking what needs you…", adminNeedsNote(needs(AdminNeedsKnown.CHECKING, *two)))
    }

    @Test
    fun `the header says when the next meeting is`() {
        fun line(vararg cards: MeetingCard) = nextMeetingLine(MeetingCards(MeetingCardsWeek.THIS, cards.toList(), canAddTalk = false), today)
        assertEquals("Thursday’s meeting is in 2 days", line(card(LocalDate.of(2030, 1, 10)), card(LocalDate.of(2030, 1, 13))))
        assertEquals("Tuesday’s meeting is today", line(card(today)))
        assertEquals("Wednesday’s meeting is tomorrow", line(card(today.plusDays(1))))
        // One that is not held is not the next meeting.
        assertEquals(
            "Sunday’s meeting is in 5 days",
            line(card(LocalDate.of(2030, 1, 10), MeetingCardNote.CANCELLED), card(LocalDate.of(2030, 1, 13))),
        )
        assertNull(line(card(today, MeetingCardNote.CANCELLED)))
        assertNull(nextMeetingLine(null, today))
    }

    @Test
    fun `each row says its number and what it is about`() {
        val rows = adminNeedRows(
            administrator(
                needs = needs(
                    AdminNeedsKnown.ALL,
                    AdminNeedKind.REQUESTS to 2,
                    AdminNeedKind.CARD_REQUESTS to 1,
                    AdminNeedKind.NOTICES_TO_APPROVE to 3,
                    AdminNeedKind.REPORTS_MISSING to 18,
                    AdminNeedKind.ATTENDANCE_TO_ENTER to 1,
                    AdminNeedKind.OPEN_PARTS to 3,
                ),
                reports = AdminOverviewReports(month = 12, year = 2029, received = 61, expected = 79),
                attendance = AdminOverviewAttendance(1, LocalDate.of(2030, 1, 6), LocalDate.of(2029, 12, 31)),
            ),
        )
        assertEquals(
            listOf(
                "Requests, 2, From publishers",
                "Map card requests, 1, Waiting for an answer",
                // Its line has the number already.
                "Notices to approve, 3 waiting",
                "Reports missing, 18, December: 61 of 79 are in",
                "Attendance to enter, 1, Sunday 6 January",
            ),
            rows.map(AdminNeedRow::label),
        )
        // Open parts stand on the meeting cards, not in a row of their own.
        assertFalse(rows.any { it.kind == AdminNeedKind.OPEN_PARTS })

        val several = administrator(
            needs = needs(AdminNeedsKnown.ALL, AdminNeedKind.ATTENDANCE_TO_ENTER to 3),
            attendance = AdminOverviewAttendance(3, LocalDate.of(2030, 1, 6), LocalDate.of(2029, 12, 31)),
        )
        assertEquals("3 meetings, latest Sunday 6 January", adminNeedRows(several).single().line)
        assertEquals(emptyList<AdminNeedRow>(), adminNeedRows(administrator(needs(AdminNeedsKnown.SOME))))
    }

    @Test
    fun `multiple urgent drafts render one row per schedule and month with its own firstDate opener`() {
        val supportDraft = ScheduleDraft(
            kind = DraftKind.SUPPORT,
            month = YearMonth.of(2030, 1),
            published = false,
            waiting = 6,
            people = 6,
            firstDate = LocalDate.of(2030, 1, 9),
            daysLeft = 1,
            urgent = true,
        )
        val talksDraft = ScheduleDraft(
            kind = DraftKind.PUBLIC_TALKS,
            month = YearMonth.of(2030, 1),
            published = false,
            waiting = 2,
            people = 2,
            firstDate = LocalDate.of(2030, 1, 13),
            daysLeft = 5,
            urgent = true,
        )
        val serviceDraft = ScheduleDraft(
            kind = DraftKind.SERVICE,
            month = YearMonth.of(2030, 2),
            published = false,
            waiting = 1,
            people = 1,
            firstDate = LocalDate.of(2030, 1, 20),
            daysLeft = 12,
            urgent = true,
        )
        val opened = mutableListOf<LocalDate>()
        val admin = administrator(
            needs = needs(
                AdminNeedsKnown.ALL,
                AdminNeedKind.REQUESTS to 1,
                AdminNeedKind.DRAFTS_TO_PUBLISH to 9,
            ),
            drafts = listOf(supportDraft, talksDraft, serviceDraft),
            actions = AdministratorOverviewActions(onOpenDraft = { opened += it }),
            today = today,
        )

        val rows = adminNeedRows(admin)
        assertEquals(4, rows.size)
        val draftRows = rows.filter { it.kind == AdminNeedKind.DRAFTS_TO_PUBLISH }
        assertEquals(3, draftRows.size)
        assertEquals(listOf(6, 2, 1), draftRows.map(AdminNeedRow::count))
        assertEquals(
            listOf(
                "Publish the support roster",
                "Publish the public talks",
                "Publish the field service schedule",
            ),
            draftRows.map(AdminNeedRow::title),
        )
        assertEquals(
            listOf(
                "January 2030: 6 names, the first is tomorrow",
                "January 2030: 2 names, the first is on Sunday 13 January",
                "February 2030: 1 name, the first is on Sunday 20 January",
            ),
            draftRows.map(AdminNeedRow::line),
        )
        assertEquals(
            listOf(
                "Publish the support roster, January 2030: 6 names, the first is tomorrow",
                "Publish the public talks, January 2030: 2 names, the first is on Sunday 13 January",
                "Publish the field service schedule, February 2030: 1 name, the first is on Sunday 20 January",
            ),
            draftRows.map(AdminNeedRow::label),
        )
        assertEquals(
            listOf(
                "admin-need:draft:support:2030-01",
                "admin-need:draft:publicTalks:2030-01",
                "admin-need:draft:service:2030-02",
            ),
            draftRows.map(AdminNeedRow::testTag),
        )
        assertEquals(3, draftRows.map(AdminNeedRow::rowKey).toSet().size)

        draftRows.forEach { row ->
            val opener = requireNotNull(adminNeedOpener(row, admin))
            assertEquals("Open schedule", opener.label)
            opener.onClick()
        }
        assertEquals(
            listOf(LocalDate.of(2030, 1, 9), LocalDate.of(2030, 1, 13), LocalDate.of(2030, 1, 20)),
            opened,
        )
    }

    @Test
    fun `a meeting is named by the day it is held`() {
        // Moved to Tuesday for the circuit overseer: not "Thursday meeting".
        assertEquals("Tuesday meeting", meetingCardTitle(card(today)))
        assertEquals("8 January, today", meetingCardLine(card(today), today))
        assertEquals("10 January, in 2 days", meetingCardLine(card(LocalDate.of(2030, 1, 10)), today))
        assertEquals("13 January, Peter Lang visiting", meetingCardLine(card(LocalDate.of(2030, 1, 13), speaker = "Peter Lang"), today))
    }

    @Test
    fun `an open part says who can't do it, never why, and its button names it`() {
        val parts = requireNotNull(meetingCards(schedule(), today)).cards.flatMap { card -> card.openParts.map { card to it } }
        val (cantDo, empty) = parts.partition { (_, part) -> part.state == OpenPartState.CANT_DO }
        val (card, part) = cantDo.first()
        val person = requireNotNull(part.person)
        val title = meetingCardTitle(card)
        assertEquals("$person can’t do it", openPartLine(part))
        assertEquals("Replace $person, ${part.label}, $title", openPartButtonLabel(part, title))
        assertEquals("a notice without a name", "Can’t do it", openPartLine(part.copy(person = null)))
        assertEquals("Replace ${part.label}, $title", openPartButtonLabel(part.copy(person = " "), title))

        val (emptyCard, nobody) = empty.first()
        assertEquals("Nobody yet", openPartLine(nobody))
        assertEquals("Choose ${nobody.label}, ${meetingCardTitle(emptyCard)}", openPartButtonLabel(nobody, meetingCardTitle(emptyCard)))
    }

    @Test
    fun `an open part opens the schedule at itself where it has a row there`() {
        val parts = requireNotNull(meetingCards(schedule(), today)).cards
            .flatMap { card -> card.openParts.map { openPartFocus(it, card.meeting) to it } }
        fun focus(match: (OpenPart) -> Boolean): String? = parts.first { match(it.second) }.first
        // Someone has it, so the schedule knows that part by its assignment.
        assertTrue(focus { it.id.startsWith("part:") && it.state == OpenPartState.CANT_DO }.orEmpty().startsWith("meeting:"))
        parts.filter { (_, part) -> part.id.startsWith("part:") && part.state == OpenPartState.EMPTY }
            .forEach { (focus, _) -> assertNull(focus) }
        parts.filter { (_, part) -> part.id.startsWith("talk:") }.forEach { (focus, part) -> assertEquals(part.id, focus) }
    }

    @Test
    fun `only an administrator's phone with the schedule has it, and its own week only when linked`() {
        val admin = AppUiState(
            session = AppSession("device-1", DeviceMode.ADMIN, listOf("schedule:read")),
            schedule = schedule(),
            adminOverview = AdminOverviewUiState(AdminOverview(), AdminOverviewRead.ANSWERED),
            adminDataFresh = true,
        )
        val actions = AdministratorOverviewActions()
        val unlinked = requireNotNull(admin.administratorOverview(today, actions))
        assertFalse(unlinked.linked)
        assertNotNull(unlinked.meetings)
        assertTrue(unlinked.hasContent)

        val linked = admin.copy(session = AppSession("device-1", DeviceMode.ADMIN, listOf("schedule:read", "assignments:self")))
        assertTrue(requireNotNull(linked.administratorOverview(today, actions)).linked)

        // Nothing loaded: no meetings and no numbers, and nothing that says so as zero.
        val waiting = requireNotNull(AppUiState(session = admin.session, loading = true).administratorOverview(today, actions))
        assertNull(waiting.meetings)
        assertFalse(waiting.hasContent)
        assertEquals("Checking what needs you…", adminNeedsTitle(waiting.needs))

        val publisher = AppSession("device-1", DeviceMode.PARTICIPANT, listOf("schedule:read", "assignments:self"))
        assertNull(admin.copy(session = publisher).administratorOverview(today, actions))
        assertNull(admin.copy(session = AppSession("device-1", DeviceMode.ADMIN, listOf("territories:read"))).administratorOverview(today, actions))
    }

    @Test
    fun `schedule and own-week load failure messages and retry tags are distinct from loading copy`() {
        assertTrue(SCHEDULE_LOAD_ERROR_MESSAGE.contains("This week’s meetings could not be loaded."))
        assertTrue(OWN_WEEK_LOAD_ERROR_MESSAGE.contains("Your own week could not be loaded."))
        assertEquals("overview-hero-retry", OVERVIEW_HERO_RETRY_TAG)
        assertEquals("overview-schedule-retry", OVERVIEW_SCHEDULE_RETRY_TAG)
        assertEquals("overview-own-week-retry", OVERVIEW_OWN_WEEK_RETRY_TAG)
        assertEquals("overview-assignments-retry", OVERVIEW_ASSIGNMENTS_RETRY_TAG)
    }

    private fun repositoryFile(relativePath: String): Path {
        val start = Path.of(System.getProperty("user.dir")).toAbsolutePath()
        return generateSequence(start) { it.parent }
            .map { it.resolve(relativePath) }
            .firstOrNull(Files::isRegularFile)
            ?: error("Could not find repository file: $relativePath")
    }
}

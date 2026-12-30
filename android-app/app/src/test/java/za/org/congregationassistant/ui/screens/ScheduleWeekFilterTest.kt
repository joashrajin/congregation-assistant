package za.org.congregationassistant.ui.screens

import java.time.Duration
import java.time.Instant
import java.time.LocalDate
import java.time.ZoneId
import org.junit.Assert.assertEquals
import org.junit.Assert.assertFalse
import org.junit.Assert.assertNull
import org.junit.Assert.assertSame
import org.junit.Assert.assertTrue
import org.junit.Test
import kotlinx.coroutines.runBlocking
import za.org.congregationassistant.data.ConfiguredSupportRole
import za.org.congregationassistant.data.MeetingWeek
import za.org.congregationassistant.data.PublicTalk
import za.org.congregationassistant.data.Schedule
import za.org.congregationassistant.data.ServiceAssignment
import za.org.congregationassistant.data.SupportAssignment
import za.org.congregationassistant.data.SupportCopy

class ScheduleWeekFilterTest {
    @Test
    fun siteTimezoneControlsTheLiveDateAndExactMidnightRefreshDelay() {
        val fallback = ZoneId.of("UTC")
        val sameInstant = Instant.parse("2030-01-06T10:30:00Z")

        assertEquals(
            LocalDate.parse("2030-01-07"),
            scheduleSiteDate("Pacific/Kiritimati", sameInstant, fallback),
        )
        assertEquals(
            LocalDate.parse("2030-01-06"),
            scheduleSiteDate("Africa/Johannesburg", sameInstant, fallback),
        )
        assertEquals(
            Duration.ofSeconds(30).toMillis(),
            scheduleDayRolloverDelayMillis(
                siteTimezone = "Pacific/Kiritimati",
                now = Instant.parse("2030-01-06T09:59:30Z"),
                fallbackZone = fallback,
            ),
        )
        assertEquals(
            Duration.ofHours(23).toMillis(),
            scheduleDayRolloverDelayMillis(
                siteTimezone = "America/New_York",
                now = Instant.parse("2030-03-10T05:00:00Z"),
                fallbackZone = fallback,
            ),
        )
        assertEquals(
            LocalDate.parse("2030-01-06"),
            scheduleSiteDate(null, sameInstant, fallback),
        )
    }

    @Test
    fun foregroundRolloverWaitsForSiteMidnightThenReadsTheInjectedClockAgain() = runBlocking {
        val instants = ArrayDeque(
            listOf(
                Instant.parse("2030-01-06T09:59:30Z"),
                Instant.parse("2030-01-06T10:00:01Z"),
            ),
        )
        val events = mutableListOf<String>()
        var observedDelay: Long? = null
        var rolledDate: LocalDate? = null
        var refreshes = 0

        performScheduleSiteDayRollover(
            siteTimezone = "Pacific/Kiritimati",
            fallbackZone = ZoneId.of("UTC"),
            now = {
                events += "now"
                instants.removeFirst()
            },
            wait = {
                events += "wait"
                observedDelay = it
            },
            onDateChanged = {
                events += "date"
                rolledDate = it
            },
            refresh = {
                events += "refresh"
                refreshes += 1
            },
        )

        assertEquals(Duration.ofSeconds(30).toMillis(), observedDelay)
        assertEquals(LocalDate.parse("2030-01-07"), rolledDate)
        assertEquals(1, refreshes)
        assertEquals(listOf("now", "wait", "now", "date", "refresh"), events)
        assertTrue(instants.isEmpty())
    }

    @Test
    fun resumeAfterSiteMidnightAdvancesLocallyAndRequestsAuthoritativeReconciliation() {
        var displayedDate: LocalDate? = null
        var refreshes = 0

        assertTrue(
            reconcileScheduleSiteDateOnResume(
                currentSiteToday = "2030-01-06",
                siteTimezone = "Pacific/Kiritimati",
                now = Instant.parse("2030-01-06T10:00:01Z"),
                fallbackZone = ZoneId.of("UTC"),
                onDateChanged = { displayedDate = it },
                refresh = { refreshes += 1 },
            ),
        )
        assertEquals(LocalDate.parse("2030-01-07"), displayedDate)
        assertEquals(1, refreshes)

        assertFalse(
            reconcileScheduleSiteDateOnResume(
                currentSiteToday = "2030-01-07",
                siteTimezone = "Pacific/Kiritimati",
                now = Instant.parse("2030-01-06T10:30:00Z"),
                fallbackZone = ZoneId.of("UTC"),
                onDateChanged = { displayedDate = it },
                refresh = { refreshes += 1 },
            ),
        )
        assertFalse(
            reconcileScheduleSiteDateOnResume(
                currentSiteToday = "2030-01-07",
                siteTimezone = "Pacific/Kiritimati",
                now = Instant.parse("2030-01-06T09:59:59Z"),
                fallbackZone = ZoneId.of("UTC"),
                onDateChanged = { displayedDate = it },
                refresh = { refreshes += 1 },
            ),
        )
        assertEquals(LocalDate.parse("2030-01-07"), displayedDate)
        assertEquals(1, refreshes)
    }

    @Test
    fun aLaggingServerDateReloadsOnlyOncePerSiteDay() {
        var refreshes = 0
        var displayedDate: LocalDate? = null
        repeat(3) {
            reconcileScheduleSiteDateOnResume(
                currentSiteToday = "2030-01-06",
                siteTimezone = "UTC",
                now = Instant.parse("2030-01-07T08:00:00Z"),
                fallbackZone = ZoneId.of("UTC"),
                onDateChanged = { displayedDate = it },
                refresh = { refreshes += 1 },
                alreadyRefreshedFor = if (refreshes > 0) displayedDate else null,
            )
        }

        assertEquals(LocalDate.parse("2030-01-07"), displayedDate)
        assertEquals(1, refreshes)
    }

    @Test
    fun pullRefreshCoalescesWhileARefreshIsAlreadyRunning() {
        var refreshes = 0

        refreshScheduleIfIdle(loading = true) { refreshes += 1 }
        assertEquals(0, refreshes)

        refreshScheduleIfIdle(loading = false) { refreshes += 1 }
        assertEquals(1, refreshes)
    }

    @Test
    fun weekRangeIsMondayThroughSundayAcrossCalendarBoundaries() {
        assertEquals(
            LocalDate.parse("2030-12-30"),
            scheduleWeekStart(LocalDate.parse("2031-01-05")),
        )
        assertEquals(
            LocalDate.parse("2030-12-30"),
            scheduleWeekStart(LocalDate.parse("2030-12-30")),
        )
        assertEquals(
            "30 December 2030 – 5 January 2031",
            scheduleWeekRangeLabel(LocalDate.parse("2031-01-02")),
        )
        assertEquals(
            "25 February – 3 March 2030",
            scheduleWeekRangeLabel(LocalDate.parse("2030-02-25")),
        )
    }

    @Test
    fun selectedWeekFiltersEachOccurrenceByItsDisplayedDate() {
        val meetingInWeek = week(
            id = "meeting-in",
            meetingDate = "2030-12-31",
            weekendDate = "2031-01-12",
            withSupport = true,
        )
        val weekendInWeek = week(
            id = "weekend-in",
            meetingDate = "2030-12-24",
            weekendDate = "2031-01-05",
            withSupport = true,
        )
        val talkInWeek = talk("talk-in", "2031-01-05")
        val talkOutside = talk("talk-out", "2031-01-06")
        val serviceInWeek = service("service-in", "2031-01-04")
        val serviceOutside = service("service-out", "2030-12-29")
        val schedule = schedule(
            weeks = listOf(meetingInWeek, weekendInWeek),
            talks = listOf(talkInWeek, talkOutside),
            service = listOf(serviceInWeek, serviceOutside),
        )

        val result = scheduleSectionsForWeek(
            schedule,
            LocalDate.parse("2030-12-30"),
        )

        assertEquals(listOf("meeting-in"), result.meetingWeeks.map { it.id })
        // The support team serves at both meetings, so either one in the week brings it: even a
        // week whose only role is for its weekend shows for its midweek date.
        assertEquals(listOf("meeting-in", "weekend-in"), result.supportTeams.map { it.week.id })
        assertEquals(listOf("talk-in"), result.publicTalks.map { it.id })
        assertEquals(listOf("service-in"), result.serviceAssignments.map { it.id })
        assertSame(meetingInWeek, result.meetingWeeks.single())
        assertSame(meetingInWeek, result.supportTeams.first().week)
        assertSame(weekendInWeek, result.supportTeams.last().week)
        assertSame(talkInWeek, result.publicTalks.single())
        assertSame(serviceInWeek, result.serviceAssignments.single())
    }

    @Test
    fun cancelledArchivedAndReadOnlyMeetingRemainsVisible() {
        val protectedWeek = week(
            id = "protected",
            meetingDate = "2030-02-28",
            weekendDate = "2030-03-03",
        ).copy(
            cancelled = true,
            archived = true,
            readOnly = true,
            rowVersion = "server-row-version",
        )

        val result = scheduleSectionsForWeek(
            schedule(weeks = listOf(protectedWeek)),
            LocalDate.parse("2030-02-25"),
        )

        assertSame(protectedWeek, result.meetingWeeks.single())
        assertTrue(result.meetingWeeks.single().cancelled)
        assertTrue(result.meetingWeeks.single().archived)
        assertTrue(result.meetingWeeks.single().readOnly)
        assertEquals("server-row-version", result.meetingWeeks.single().rowVersion)
    }

    @Test
    fun allUpcomingPreservesOrderingAndMutationObjects() {
        val firstWeek = week("first", "2030-01-08", "2030-01-13")
        val secondWeek = week("second", "2030-01-15", "2030-01-20")
        val firstTalk = talk("talk-first", "2030-01-13")
        val secondTalk = talk("talk-second", "2030-01-20")
        val firstService = service("service-first", "2030-01-09")
        val secondService = service("service-second", "2030-01-16")
        val schedule = schedule(
            weeks = listOf(firstWeek, secondWeek),
            talks = listOf(firstTalk, secondTalk),
            service = listOf(firstService, secondService),
        )

        val result = scheduleSectionsForWeek(schedule, null)

        assertSame(schedule.weeks, result.meetingWeeks)
        assertSame(schedule.publicTalks, result.publicTalks)
        assertSame(schedule.serviceAssignments, result.serviceAssignments)
        assertSame(firstWeek, result.meetingWeeks.first())
        assertSame(secondTalk, result.publicTalks.last())
        assertSame(secondService, result.serviceAssignments.last())
    }

    @Test
    fun emptyAndMalformedSelectedWeeksFailClosedWithoutCrashing() {
        val malformed = week(
            id = "malformed",
            meetingDate = "not-a-date",
            weekendDate = "also-not-a-date",
            withSupport = true,
        )
        val result = scheduleSectionsForWeek(
            schedule(
                weeks = listOf(malformed),
                talks = listOf(talk("bad-talk", "2030-02-30")),
                service = listOf(service("bad-service", "")),
            ),
            LocalDate.parse("2030-02-25"),
        )

        assertTrue(result.isEmpty)
        assertNull(parseScheduleDateOrNull("2030-02-30"))
        assertFalse(scheduleSectionsForWeek(schedule(), null).isEmpty)
    }

    @Test
    fun boundsCoverEveryWeekInTheDownloadedRange() {
        assertEquals(
            ScheduleWeekBounds(
                first = LocalDate.parse("2030-01-07"),
                last = LocalDate.parse("2030-03-25"),
            ),
            scheduleWeekBounds(
                schedule().copy(from = "2030-01-09", to = "2030-03-31"),
            ),
        )
        assertEquals(
            LocalDate.parse("2030-04-08"),
            scheduleWeekBounds(
                schedule().copy(
                    to = "2030-03-31",
                    weeks = listOf(
                        week(
                            id = "returned-boundary",
                            meetingDate = "2030-04-09",
                            weekendDate = "2030-04-14",
                        ),
                    ),
                ),
            )?.last,
        )
        assertNull(scheduleWeekBounds(schedule().copy(from = "invalid")))
        assertNull(
            scheduleWeekBounds(
                schedule().copy(from = "2030-04-01", to = "2030-03-31"),
            ),
        )
    }

    @Test
    fun currentWeekUsesSiteCalendarAndSelectionCanFollowOrStayManual() {
        val bounds = ScheduleWeekBounds(
            first = LocalDate.parse("2030-01-07"),
            last = LocalDate.parse("2030-03-25"),
        )
        val siteSchedule = schedule().copy(siteToday = "2030-01-13")
        val currentWeek = currentScheduleWeekStart(
            schedule = siteSchedule,
            deviceToday = LocalDate.parse("2040-06-03"),
        )

        assertEquals(LocalDate.parse("2030-01-07"), currentWeek)
        assertEquals(
            currentWeek,
            normalizedScheduleWeekSelection(
                storedWeek = "2030-02-04",
                followCurrentWeek = true,
                currentWeek = currentWeek,
                bounds = bounds,
            ),
        )
        assertEquals(
            LocalDate.parse("2030-02-04"),
            normalizedScheduleWeekSelection(
                storedWeek = "2030-02-04",
                followCurrentWeek = false,
                currentWeek = currentWeek,
                bounds = bounds,
            ),
        )
        val rolledCurrentWeek = currentScheduleWeekStart(
            schedule = siteSchedule.copy(siteToday = "2030-01-14"),
            deviceToday = LocalDate.parse("2040-06-03"),
        )
        assertEquals(LocalDate.parse("2030-01-14"), rolledCurrentWeek)
        assertEquals(
            rolledCurrentWeek,
            normalizedScheduleWeekSelection(
                storedWeek = currentWeek.toString(),
                followCurrentWeek = true,
                currentWeek = rolledCurrentWeek,
                bounds = bounds,
            ),
        )
        assertEquals(
            currentWeek,
            normalizedScheduleWeekSelection(
                storedWeek = currentWeek.toString(),
                followCurrentWeek = false,
                currentWeek = rolledCurrentWeek,
                bounds = bounds,
            ),
        )
        assertEquals(
            bounds.last,
            normalizedScheduleWeekSelection(
                storedWeek = "2031-01-06",
                followCurrentWeek = false,
                currentWeek = currentWeek,
                bounds = bounds,
            ),
        )
        assertEquals(
            LocalDate.parse("2030-01-07"),
            currentScheduleWeekStart(
                schedule = siteSchedule.copy(siteToday = "invalid"),
                deviceToday = LocalDate.parse("2030-01-13"),
            ),
        )
    }

    @Test
    fun `a week shows its support team when someone serves, an editor has roles to fill, or its message can be copied`() {
        val roles = mapOf(
            "attendant" to ConfiguredSupportRole("Attendant", enabled = true, meetingScope = "weekend"),
            "microphones" to ConfiguredSupportRole("Microphones", enabled = true, meetingScope = "both"),
            "sound" to ConfiguredSupportRole("Sound", enabled = true, meetingScope = "midweek"),
            "stage" to ConfiguredSupportRole("Stage", enabled = false, meetingScope = "weekend"),
        )
        val filled = week("w1", "2030-01-08", "2030-01-13", withSupport = true)
        val empty = week("w2", "2030-01-15", "2030-01-20").copy(canEdit = true)
        val withMessage = week("w3", "2030-01-22", "2030-01-27").copy(
            supportCopy = SupportCopy(sections = emptyList(), message = "Support assignments", complete = false),
        )
        val cancelled = week("w4", "2030-01-29", "2030-02-03").copy(cancelled = true)
        val archived = week("w5", "2030-02-05", "2030-02-10").copy(archived = true)
        val all = schedule(weeks = listOf(filled, empty, withMessage, cancelled, archived)).copy(supportRoles = roles)

        // Read-only: the weeks someone serves at, and the one whose message can be copied.
        assertEquals(listOf("w1", "w3"), scheduleSectionsForWeek(all, null).supportTeams.map { it.week.id })
        // An editor also gets the open weeks with roles to fill; a cancelled or archived week takes none.
        assertEquals(listOf("w1", "w2", "w3"), scheduleSectionsForWeek(all, null, canChangeSupport = true).supportTeams.map { it.week.id })
        assertEquals(listOf("w2"), scheduleSectionsForWeek(all, LocalDate.parse("2030-01-14"), canChangeSupport = true).supportTeams.map { it.week.id })
        assertTrue(scheduleSectionsForWeek(all, LocalDate.parse("2030-01-14")).supportTeams.isEmpty())
    }

    private fun schedule(
        weeks: List<MeetingWeek> = listOf(week("default", "2030-01-08", "2030-01-13")),
        talks: List<PublicTalk> = emptyList(),
        service: List<ServiceAssignment> = emptyList(),
    ): Schedule = Schedule(
        from = "2030-01-01",
        to = "2030-03-31",
        weeks = weeks,
        serviceAssignments = service,
        publicTalks = talks,
        contractVersion = 2,
    )

    private fun week(
        id: String,
        meetingDate: String,
        weekendDate: String,
        withSupport: Boolean = false,
    ): MeetingWeek = MeetingWeek(
        id = id,
        weekDate = "2030-01-07",
        bibleReading = "",
        meetingDate = meetingDate,
        sundayDate = weekendDate,
        cancelled = false,
        rowVersion = "row-$id",
        parts = emptyList(),
        supportAssignments = if (withSupport) {
            listOf(
                SupportAssignment(
                    id = "support-$id",
                    role = "attendant",
                    participantId = "participant-$id",
                    displayName = "Participant $id",
                    roleLabel = "Attendant",
                    meetingScope = "weekend",
                ),
            )
        } else {
            emptyList()
        },
        weekendDate = weekendDate,
    )

    private fun talk(id: String, date: String): PublicTalk = PublicTalk(
        id = id,
        date = date,
        talkNumber = 1,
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

    private fun service(id: String, date: String): ServiceAssignment = ServiceAssignment(
        id = id,
        kind = "weekday_group_lead",
        slotKey = "$id:$date",
        date = date,
        groupId = 1,
        groupLabel = "Group 1",
        participantId = "participant-$id",
        participantName = "Participant $id",
        version = 3,
        canEdit = true,
        needsReview = false,
        expectedToken = "token-$id",
    )
}

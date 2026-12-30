package za.org.congregationassistant.ui

import java.io.IOException
import java.nio.file.Files
import java.nio.file.Path
import java.time.LocalDate
import org.json.JSONArray
import org.json.JSONObject
import org.junit.Assert.assertEquals
import org.junit.Assert.assertFalse
import org.junit.Assert.assertNull
import org.junit.Assert.assertTrue
import org.junit.Test
import za.org.congregationassistant.connectedScreenTitle
import za.org.congregationassistant.data.AdminOverview
import za.org.congregationassistant.data.AdminOverviewAttendance
import za.org.congregationassistant.data.AdminOverviewReports
import za.org.congregationassistant.data.AttendanceEntryDays
import za.org.congregationassistant.data.CongregationMessage
import za.org.congregationassistant.data.CongregationMessages
import za.org.congregationassistant.data.DeviceMode
import za.org.congregationassistant.data.DeviceProfile
import za.org.congregationassistant.data.HallDutyAssignee
import za.org.congregationassistant.data.HallDutyPlan
import za.org.congregationassistant.data.HallDutyWeek
import za.org.congregationassistant.data.OwnAssignments
import za.org.congregationassistant.data.OwnWitnessingShift
import za.org.congregationassistant.data.ParticipantIdentity
import za.org.congregationassistant.data.PublicSpecialEvent
import za.org.congregationassistant.data.PublicTalk
import za.org.congregationassistant.data.Schedule
import za.org.congregationassistant.data.SelfService
import za.org.congregationassistant.data.SpecialEventType

/** What More lists for each kind of phone, and what its rows say, and don't say, about it. */
class MoreRowsTest {
    /** Tuesday of the week that starts on 7 January. */
    private val today = LocalDate.of(2030, 1, 8)
    private val publisherScopes = listOf(SCHEDULE_READ_SCOPE, ASSIGNMENTS_SELF_SCOPE)

    private val nothingKnown = MoreFacts(
        administrator = false,
        extras = MoreEntry.entries.filter { it.tab == null }.toSet(),
        nextPublicTalk = null,
        attendanceToEnter = false,
        nextSpecialEvent = null,
        reports = null,
        shiftsBooked = null,
        noticesUp = null,
        noticesToApprove = null,
        hallCleaning = null,
        groupVisitsOnly = false,
        pioneerMonth = null,
        remindersOn = false,
        textSize = "Default",
    )

    private fun phone(mode: DeviceMode, scopes: List<String>) = AppUiState(
        session = AppSession(deviceId = "device-1", mode = mode, scopes = scopes),
    )

    private fun List<MoreGroup>.listed(): Map<String, List<MoreEntry>> = associate { it.title to it.rows.map(MoreRow::entry) }

    private fun List<MoreGroup>.status(entry: MoreEntry): MoreStatus? = flatMap { it.rows }.single { it.entry == entry }.status

    private fun status(entry: MoreEntry, facts: MoreFacts, openRequests: Int? = null): MoreStatus? =
        moreGroups(AppTab.entries, openRequests, facts).status(entry)

    private fun AppUiState.more(): List<MoreGroup> =
        moreGroups(NavSlot.MORE.availableTabs(tabsFor(effectiveScopes())), openRequestsCount(), moreFacts(today))

    // ---- What is listed --------------------------------------------------------------

    @Test
    fun `every screen behind More has a row on every phone, and only one`() {
        val listed = MORE_LAYOUT.flatMap { it.entries }
        assertEquals(MoreEntry.entries.toSet(), listed.toSet())
        assertEquals(MoreEntry.entries.size, listed.size)
        assertEquals(NavSlot.MORE.tabs.toSet(), listed.mapNotNull(MoreEntry::tab).toSet())
        listOf(true, false).forEach { administrator ->
            val shown = moreGroups(AppTab.entries, null, nothingKnown.copy(administrator = administrator)).flatMap { it.rows }.map(MoreRow::entry)
            assertTrue(shown.mapNotNull(MoreEntry::tab).toSet().containsAll(NavSlot.MORE.tabs))
            // A publisher has the report and the application on the Service page, in the bar; an
            // administrator has the reminders and the text size in Settings.
            assertEquals(
                if (administrator) setOf(MoreEntry.REMINDERS, MoreEntry.TEXT_SIZE) else setOf(MoreEntry.MY_REPORT, MoreEntry.AUXILIARY_PIONEER),
                MoreEntry.entries.toSet() - shown.toSet(),
            )
        }
    }

    @Test
    fun `the headings and rows are in the order the web app has them in`() {
        val contract = JSONObject(Files.readString(repositoryFile("contracts/fixtures/more-order-v1.json")))
        fun strings(array: JSONArray) = List(array.length()) { array.getString(it) }
        val webOnly = strings(contract.getJSONArray("webOnlyRows")).toSet()
        val groups = contract.getJSONArray("groups").let { array -> List(array.length()) { array.getJSONObject(it) } }
        assertEquals(
            groups.map { it.getString("title") to strings(it.getJSONArray("rows")).filterNot(webOnly::contains) },
            MORE_LAYOUT.map { group -> group.title to group.entries.map(MoreEntry::title) },
        )
    }

    @Test
    fun `an administrator's More has their own things only when linked to a publisher`() {
        assertEquals(
            listOf("Meetings", "Field service", "Congregation", "For you", "This app"),
            moreGroups(AppTab.entries, openRequests = 0, facts = nothingKnown.copy(administrator = true)).map(MoreGroup::title),
        )
        // Linked to nobody: nothing of their own, and no heading over nothing.
        val unlinked = phone(DeviceMode.ADMIN, listOf(SCHEDULE_READ_SCOPE)).more()
        assertFalse("For you" in unlinked.map(MoreGroup::title))
        assertTrue(unlinked.all { it.rows.isNotEmpty() })
        fun forYou(profile: DeviceProfile?, change: AppUiState.() -> AppUiState = { this }) =
            phone(DeviceMode.ADMIN, publisherScopes).copy(profile = profile).change().more().listed()["For you"]
        // Before WordPress has said who it is.
        assertEquals(listOf(MoreEntry.MY_REPORT, MoreEntry.EMERGENCY_INFO), forYou(null))
        assertEquals(
            listOf(
                MoreEntry.MY_REPORT,
                MoreEntry.AWAY_DATES,
                MoreEntry.TALK_OUTLINES,
                MoreEntry.PIONEER_HOURS,
                MoreEntry.AUXILIARY_PIONEER,
                MoreEntry.EMERGENCY_INFO,
            ),
            // Cards of their own are behind Maps, in the bar.
            forYou(profile().copy(pioneerHoursAuxiliary = true, personalTerritories = true)) {
                copy(ownAssignments = ownAssignments(awayDates = true, outlines = true))
            },
        )
    }

    @Test
    fun `the application for auxiliary pioneer is offered to whoever may need it`() {
        fun offered(profile: DeviceProfile?, applications: AuxiliaryPioneerUiState? = null) = phone(DeviceMode.ADMIN, publisherScopes)
            .copy(profile = profile, auxiliaryPioneer = applications)
            .more().flatMap { it.rows }.any { it.entry == MoreEntry.AUXILIARY_PIONEER }
        assertTrue(offered(profile()))
        assertTrue(offered(profile().copy(pioneerHoursAuxiliary = true)))
        assertTrue(offered(profile(), AuxiliaryPioneerUiState()))
        // Pioneers already, linked to nobody, or a WordPress without applications.
        assertFalse(offered(profile(pioneerHours = true)))
        assertFalse(offered(profile().copy(pioneerHoursTotals = true)))
        assertFalse(offered(profile().copy(participant = ParticipantIdentity(null, null))))
        assertFalse(offered(null))
        assertFalse(offered(profile(), AuxiliaryPioneerUiState(unavailable = true)))
    }

    @Test
    fun `a group overseer and an elder find the group's reports in the bar, not in More`() {
        val overseer = phone(DeviceMode.PARTICIPANT, publisherScopes)
            .copy(profile = profile(canViewAttendance = true, canManageShepherding = true), deviceSecure = true)
        assertTrue(NavSlot.SERVICE in groupedNavigationSlots(overseer.tabsFor(overseer.effectiveScopes())))
        assertEquals(
            mapOf(
                "Meetings" to listOf(MoreEntry.ATTENDANCE),
                "Congregation" to listOf(MoreEntry.NOTICE_BOARD, MoreEntry.SHEPHERDING),
                "For you" to listOf(MoreEntry.EMERGENCY_INFO),
                "This app" to listOf(MoreEntry.TEXT_SIZE, MoreEntry.SETTINGS),
            ),
            overseer.more().listed(),
        )
    }

    @Test
    fun `a publisher's More leaves out the headings with nothing under them`() {
        val publisher = phone(DeviceMode.PARTICIPANT, publisherScopes)
        assertEquals(
            mapOf(
                // Before its notices have come, or when they could not be read.
                "Congregation" to listOf(MoreEntry.NOTICE_BOARD),
                "For you" to listOf(MoreEntry.EMERGENCY_INFO),
                "This app" to listOf(MoreEntry.TEXT_SIZE, MoreEntry.SETTINGS),
            ),
            publisher.more().listed(),
        )
        assertEquals(listOf("Congregation", "For you", "This app"), publisher.more().map(MoreGroup::title))
        assertNull(publisher.more().status(MoreEntry.NOTICE_BOARD))
        // WordPress answered that it has no notices.
        assertFalse(MoreEntry.NOTICE_BOARD in publisher.copy(noticesMissing = true).more().listed().values.flatten())

        val everything = publisher.copy(
            profile = profile(pioneerHours = true, canViewAttendance = true, canManageShepherding = true),
            messages = notices(1),
            hallDuties = plan(canEdit = true),
            reminders = ParticipantReminderUiState(available = true),
            ownAssignments = ownAssignments(awayDates = true, outlines = true),
        )
        assertEquals(
            mapOf(
                "Meetings" to listOf(MoreEntry.ATTENDANCE),
                "Congregation" to listOf(
                    MoreEntry.NOTICE_BOARD,
                    MoreEntry.HALL_CLEANING,
                    MoreEntry.SHEPHERDING,
                ),
                "For you" to listOf(
                    MoreEntry.AWAY_DATES,
                    MoreEntry.TALK_OUTLINES,
                    MoreEntry.PIONEER_HOURS,
                    MoreEntry.EMERGENCY_INFO,
                ),
                "This app" to listOf(MoreEntry.REMINDERS, MoreEntry.TEXT_SIZE, MoreEntry.SETTINGS),
            ),
            everything.more().listed(),
        )
        assertEquals(listOf("Meetings", "Congregation", "For you", "This app"), everything.more().map(MoreGroup::title))
        // Away dates and talk outlines are there only when WordPress offers them.
        val neither = everything.copy(ownAssignments = ownAssignments(awayDates = false, outlines = false)).more()
        assertFalse(neither.flatMap { it.rows }.any { it.entry == MoreEntry.AWAY_DATES || it.entry == MoreEntry.TALK_OUTLINES })
        val notApproved = everything.copy(
            ownAssignments = ownAssignments(awayDates = true, outlines = true).let {
                it.copy(selfService = it.selfService?.copy(publicTalkOutlinesApproved = false))
            },
        )
        assertFalse(MoreEntry.TALK_OUTLINES in notApproved.more().flatMap { it.rows }.map(MoreRow::entry))
    }

    @Test
    fun `attendance is a row under Meetings for an elder and for an attendant, and for nobody else`() {
        val publisher = phone(DeviceMode.PARTICIPANT, publisherScopes)
        val attendant = profile().copy(attendanceEntry = AttendanceEntryDays(LocalDate.of(2029, 12, 31), today))
        // What an administrator phone would be told: a publisher's never is.
        val overview = AdminOverviewUiState(
            AdminOverview(attendance = AdminOverviewAttendance(1, LocalDate.of(2030, 1, 6), LocalDate.of(2029, 12, 31))),
            AdminOverviewRead.ANSWERED,
        )
        listOf(profile(canViewAttendance = true), attendant).forEach { profile ->
            val more = publisher.copy(profile = profile, adminOverview = overview).more()
            assertEquals(listOf(MoreEntry.ATTENDANCE), more.listed()["Meetings"])
            assertEquals("Attendance", more.flatMap { it.rows }.single { it.entry == MoreEntry.ATTENDANCE }.title)
            assertNull(more.status(MoreEntry.ATTENDANCE))
        }
        // Neither, and a phone that has only its saved copy: WordPress has not said who they are yet.
        listOf(publisher.copy(profile = profile()), publisher.copy(savedScheduleAt = "2030-01-07 10:00:00")).forEach { phone ->
            assertFalse("Meetings" in phone.more().map(MoreGroup::title))
            assertEquals(listOf(MoreEntry.NOTICE_BOARD), phone.more().listed()["Congregation"])
        }
    }

    @Test
    fun `an approved publisher and an administrator both have public witnessing under Field service`() {
        val approved = profile(canViewAttendance = true).copy(publicWitnessing = true)
        val publisher = phone(DeviceMode.PARTICIPANT, publisherScopes).copy(profile = approved)
        assertEquals(
            listOf(MoreEntry.ATTENDANCE),
            publisher.more().listed()["Meetings"],
        )
        assertEquals(
            listOf(MoreEntry.PUBLIC_WITNESSING),
            publisher.more().listed()["Field service"],
        )
        assertEquals(
            listOf(MoreEntry.NOTICE_BOARD),
            publisher.more().listed()["Congregation"],
        )
        // Linked to a publisher who is approved: beside the congregation's reports and meetings.
        val administrator = phone(DeviceMode.ADMIN, publisherScopes).copy(profile = approved)
        assertEquals(listOf(MoreEntry.PUBLIC_WITNESSING), administrator.more().listed()["Field service"])
        // Not approved, or before WordPress has said so.
        listOf(DeviceMode.PARTICIPANT, DeviceMode.ADMIN).forEach { mode ->
            listOf(phone(mode, publisherScopes), phone(mode, publisherScopes).copy(profile = profile())).forEach { other ->
                assertFalse(MoreEntry.PUBLIC_WITNESSING in other.more().listed().values.flatten())
            }
        }
    }

    @Test
    fun `public witnessing says how many shifts are booked from today, and nothing without one`() {
        fun shift(date: String) = OwnWitnessingShift("shift-1", date, "09:30", "11:00", "Station Square", "1 Rail Road", away = false)
        val state = phone(DeviceMode.PARTICIPANT, publisherScopes).copy(profile = profile().copy(publicWitnessing = true))
        fun booked(vararg dates: String) = state
            .copy(ownAssignments = ownAssignments(awayDates = false, outlines = false).copy(witnessingShifts = dates.map(::shift)))
            .more().status(MoreEntry.PUBLIC_WITNESSING)
        assertEquals(MoreStatus("1 shift booked"), booked("2030-01-08"))
        assertEquals(MoreStatus("3 shifts booked"), booked("2030-01-07", "2030-01-08", "2030-01-15", "2030-03-01"))
        // None, only one that is over, or not known.
        assertNull(booked())
        assertNull(booked("2030-01-07"))
        assertNull(state.more().status(MoreEntry.PUBLIC_WITNESSING))
    }

    @Test
    fun `field service is a row of More only while the bar has no room for it`() {
        val publisher = phone(DeviceMode.PARTICIPANT, publisherScopes)
        assertFalse(MoreEntry.REPORTS in publisher.more().flatMap { it.rows }.map(MoreRow::entry))
        val everyScreen = phone(
            DeviceMode.ADMIN,
            publisherScopes + listOf(
                TERRITORY_CARDS_READ_SCOPE, FIELD_SERVICE_READ_SCOPE, PARTICIPANTS_READ_SCOPE, EMERGENCY_READ_SCOPE,
            ),
        )
        assertEquals(listOf(MoreEntry.REPORTS), everyScreen.more().listed()["Field service"])
    }

    // ---- What the rows say -----------------------------------------------------------

    @Test
    fun `what is not known is left out, never shown as none or zero`() {
        listOf(nothingKnown, nothingKnown.copy(administrator = true)).forEach { facts ->
            moreGroups(AppTab.entries, openRequests = null, facts = facts).flatMap { it.rows }.forEach { row ->
                val expected = when (row.entry) {
                    MoreEntry.EMERGENCY_INFO -> MoreStatus("Your family")
                    MoreEntry.REMINDERS -> MoreStatus("Off")
                    MoreEntry.TEXT_SIZE -> MoreStatus("Default")
                    else -> null
                }
                assertEquals(row.title, expected, row.status)
            }
        }
        // A phone that has just connected.
        val fresh = phone(DeviceMode.ADMIN, publisherScopes + listOf(FIELD_SERVICE_READ_SCOPE, ATTENDANCE_READ_SCOPE, ATTENDANCE_WRITE_SCOPE))
        fresh.more().flatMap { it.rows }.filter { it.entry != MoreEntry.EMERGENCY_INFO }.forEach { assertNull(it.title, it.status) }
        // A read of the pioneer's hours that failed, or a month that is over.
        val pioneer = phone(DeviceMode.PARTICIPANT, publisherScopes).copy(profile = profile(pioneerHours = true))
        val month = PioneerHoursSummary(year = 2030, month = 1, doneMinutes = 0, goalMinutes = 3_000)
        fun hours(summary: PioneerHoursSummaryUiState?) = pioneer.copy(pioneerHoursSummary = summary).more().status(MoreEntry.PIONEER_HOURS)
        assertNull(hours(null))
        assertNull(hours(PioneerHoursSummaryUiState()))
        assertNull(hours(PioneerHoursSummaryUiState(month = month, failed = true)))
        assertNull(hours(PioneerHoursSummaryUiState(month = month.copy(year = 2029, month = 12))))
        assertNull(hours(PioneerHoursSummaryUiState(month = month.copy(auxiliary = true, approved = false))))
        assertEquals(MoreStatus("0 of 50"), hours(PioneerHoursSummaryUiState(month = month)))
    }

    @Test
    fun `the rows say what is waiting, how far things are and when they are`() {
        assertEquals(MoreStatus("2 waiting", waiting = true), status(MoreEntry.REQUESTS, nothingKnown, openRequests = 2))
        assertEquals(MoreStatus("None waiting"), status(MoreEntry.REQUESTS, nothingKnown, openRequests = 0))
        assertEquals(MoreStatus("To enter", waiting = true), status(MoreEntry.ATTENDANCE, nothingKnown.copy(attendanceToEnter = true)))
        assertEquals(
            MoreStatus("61 of 79 in"),
            status(MoreEntry.REPORTS, nothingKnown.copy(administrator = true, reports = AdminOverviewReports(12, 2029, 61, 79))),
        )
        assertEquals(MoreStatus("3 up now"), status(MoreEntry.NOTICE_BOARD, nothingKnown.copy(noticesUp = 3)))
        assertEquals(MoreStatus("None up now"), status(MoreEntry.NOTICE_BOARD, nothingKnown.copy(noticesUp = 0)))
        // For who approves them, what waits comes before what is up.
        assertEquals(MoreStatus("2 waiting", waiting = true), status(MoreEntry.NOTICE_BOARD, nothingKnown.copy(noticesUp = 3, noticesToApprove = 2)))
        assertEquals(MoreStatus("1 waiting", waiting = true), status(MoreEntry.NOTICE_BOARD, nothingKnown.copy(noticesToApprove = 1)))
        assertEquals(MoreStatus("3 up now"), status(MoreEntry.NOTICE_BOARD, nothingKnown.copy(noticesUp = 3, noticesToApprove = 0)))
        assertEquals(MoreStatus("Group 3"), status(MoreEntry.HALL_CLEANING, nothingKnown.copy(hallCleaning = "Group 3")))
        assertEquals(
            MoreStatus("32 of 50"),
            status(MoreEntry.PIONEER_HOURS, nothingKnown.copy(pioneerMonth = PioneerHoursSummary(2030, 1, 32 * 60 + 45, 50 * 60))),
        )
        assertEquals(MoreStatus("On"), status(MoreEntry.REMINDERS, nothingKnown.copy(remindersOn = true)))
        assertEquals(MoreStatus("Large"), status(MoreEntry.TEXT_SIZE, nothingKnown.copy(textSize = TextScale.LARGE.label)))
        assertTrue(status(MoreEntry.SPECIAL_EVENTS, nothingKnown.copy(nextSpecialEvent = LocalDate.of(2030, 1, 30)))!!.text.startsWith("30 "))
        assertTrue(status(MoreEntry.PUBLIC_TALKS, nothingKnown.copy(nextPublicTalk = LocalDate.of(2030, 1, 13)))!!.text.startsWith("13 "))
    }

    @Test
    fun `away dates have no status, whatever is known`() {
        val state = phone(DeviceMode.PARTICIPANT, publisherScopes).copy(ownAssignments = ownAssignments(awayDates = true, outlines = false))
        assertNull(state.more().status(MoreEntry.AWAY_DATES))
    }

    /** An administrator's phone that knows what every row of theirs says. */
    private val coordinator = phone(DeviceMode.ADMIN, publisherScopes + listOf(FIELD_SERVICE_READ_SCOPE, ATTENDANCE_READ_SCOPE, ATTENDANCE_WRITE_SCOPE))
        .copy(
            schedule = schedule(
                events = listOf(
                    event("past", "2030-01-01", "2030-01-06"),
                    event("later", "2030-02-02", "2030-02-02"),
                    event("next", "2030-01-30", "2030-01-31"),
                ),
                talks = listOf(talk("2030-01-06"), talk("2030-01-20"), talk("2030-01-13")),
            ),
            adminOverview = AdminOverviewUiState(
                AdminOverview(
                    reports = AdminOverviewReports(month = 12, year = 2029, received = 61, expected = 79),
                    attendance = AdminOverviewAttendance(1, LocalDate.of(2030, 1, 6), LocalDate.of(2029, 12, 31)),
                ),
                AdminOverviewRead.ANSWERED,
            ),
            messages = notices(3),
            hallDuties = plan(canEdit = true),
        )

    @Test
    fun `the facts are read from what the phone already holds`() {
        val facts = coordinator.moreFacts(today)
        assertTrue(facts.administrator)
        assertEquals(LocalDate.of(2030, 1, 30), facts.nextSpecialEvent)
        assertEquals(LocalDate.of(2030, 1, 13), facts.nextPublicTalk)
        assertEquals(61, facts.reports?.received)
        assertTrue(facts.attendanceToEnter)
        assertEquals(3, facts.noticesUp)
        assertEquals("Group 1", facts.hallCleaning)
        // An event that has started counts from today.
        val during = coordinator.copy(schedule = schedule(events = listOf(event("now", "2030-01-07", "2030-01-10"))))
        assertEquals(today, during.moreFacts(today).nextSpecialEvent)
        // Everything entered: nothing to say.
        assertFalse(
            coordinator.copy(adminOverview = AdminOverviewUiState(AdminOverview(attendance = AdminOverviewAttendance(0, null, null)), AdminOverviewRead.ANSWERED))
                .moreFacts(today).attendanceToEnter,
        )
    }

    @Test
    fun `a row says nothing of what was changed here, until it is read again`() {
        val requests = coordinator.copy(
            session = AppSession("device-1", DeviceMode.ADMIN, coordinator.effectiveScopes() + "schedule:swap"),
            schedule = coordinator.schedule?.copy(publisherNotices = emptyList(), canDecideAuxiliaryPioneer = true, auxiliaryPioneerOpenCount = 2),
        )
        fun AppUiState.said(): Map<MoreEntry, MoreStatus?> =
            moreGroups(AppTab.entries, openRequestsCount(), moreFacts(today)).flatMap { it.rows }.associate { it.entry to it.status }
        val known = requests.said()
        // The rows that go by something this phone can change.
        val rowsOf = mapOf(
            AdminNumber.ATTENDANCE to setOf(MoreEntry.ATTENDANCE),
            AdminNumber.REPORTS to setOf(MoreEntry.REPORTS),
            AdminNumber.PUBLISHER_NOTICES to setOf(MoreEntry.REQUESTS),
            AdminNumber.APPLICATIONS to setOf(MoreEntry.REQUESTS),
            AdminNumber.NOTICE_BOARD to setOf(MoreEntry.NOTICE_BOARD),
            AdminNumber.NOTICES_TO_APPROVE to setOf(MoreEntry.NOTICE_BOARD),
            AdminNumber.HALL_CLEANING to setOf(MoreEntry.HALL_CLEANING),
            AdminNumber.SCHEDULE to setOf(MoreEntry.PUBLIC_TALKS, MoreEntry.SPECIAL_EVENTS),
            // Map card requests are on the Overview only.
            AdminNumber.CARD_REQUESTS to emptySet(),
        )
        assertEquals(AdminNumber.entries.toSet(), rowsOf.keys)
        rowsOf.forEach { (number, rows) ->
            rows.forEach { assertTrue("$number $it", known[it] != null) }
            val changed = requests.copy(adminOverview = requests.adminOverview.changedHere(number))
            val after = changed.said()
            assertEquals(number.name, known.mapValues { (entry, status) -> status.takeUnless { entry in rows } }, after)
            // A read that was sent before the change says no more; one sent after it does.
            assertEquals(number.name, after, changed.withNumbersRead(number, sent = 0).said())
            assertEquals(number.name, known, changed.withNumbersRead(number).said())
        }
        // A read that failed without a change keeps what the rows say.
        val offline = requests.copy(adminOverview = requests.adminOverview.afterRead(Result.failure(IOException("offline"))))
        assertEquals(known, offline.said())
    }

    @Test
    fun `this week's cleaning goes by the congregation's date, and an unplanned week says nothing`() {
        val state = phone(DeviceMode.PARTICIPANT, publisherScopes).copy(hallDuties = plan(canEdit = true))
        assertEquals("Group 1", state.moreFacts(today).hallCleaning)
        // Read last week, and still on screen on Monday.
        assertEquals("Lakeside", state.moreFacts(LocalDate.of(2030, 1, 14)).hallCleaning)
        assertNull(state.moreFacts(LocalDate.of(2030, 1, 21)).hallCleaning)
        assertNull(state.moreFacts(LocalDate.of(2030, 1, 28)).hallCleaning)
    }

    @Test
    fun `a saved copy does not say how many notices are up, as it leaves some out`() {
        val state = phone(DeviceMode.PARTICIPANT, publisherScopes).copy(messages = notices(2))
        assertEquals(MoreStatus("2 up now"), state.more().status(MoreEntry.NOTICE_BOARD))
        val saved = state.copy(messagesFromSavedCopy = true)
        assertNull(saved.more().status(MoreEntry.NOTICE_BOARD))
        assertNull(saved.copy(savedOverviewAt = null, savedScheduleAt = null).more().status(MoreEntry.NOTICE_BOARD))
        // It goes by where the notices came from: these are WordPress's, beside a saved schedule and Overview.
        listOf(state.copy(savedOverviewAt = "2030-01-07 10:00:00"), state.copy(savedScheduleAt = "2030-01-07 10:00:00")).forEach {
            assertEquals(MoreStatus("2 up now"), it.more().status(MoreEntry.NOTICE_BOARD))
        }

        val source = Files.readString(
            repositoryFile("android-app/app/src/main/java/za/org/congregationassistant/ui/AppViewModel.kt"),
        )
        val restore = source.substringAfter("private fun restoreSavedCopy(").substringBefore("\n    }\n")
        assertTrue(restore.contains("messagesFromSavedCopy = state.messagesFromSavedCopy || (state.messages == null && restoredMessages != null)"))
        // Every answer of WordPress ends there: both loads, the board's own read and a change to it.
        val answered = source.substringAfter("private suspend fun showMessages(").substringBefore("\n    }\n")
        assertTrue(answered.contains("messagesFromSavedCopy = false"))
        val app = Files.readString(repositoryFile("android-app/app/src/main/java/za/org/congregationassistant/CongregationAssistantApp.kt"))
        assertTrue(app.contains("savedCopy = state.messagesFromSavedCopy,"))
    }

    @Test
    fun `a text that sends somebody to a page calls it what it is called`() {
        fun screen(name: String) = Files.readString(
            repositoryFile("android-app/app/src/main/java/za/org/congregationassistant/ui/screens/$name.kt"),
        )
        // The outlines moved from the Overview to More, and Territories is called Maps in the bar and on its page.
        assertEquals("Talk outlines", MoreEntry.TALK_OUTLINES.title)
        assertTrue(screen("PublicTalkProgrammeScreen").contains("their prepared outlines from More, Talk outlines. Changes"))
        assertEquals("Maps", connectedScreenTitle(AppTab.TERRITORIES))
        assertTrue(screen("SettingsScreen").contains("You can save them again from Maps."))
    }

    @Test
    fun `reminders are on when one is switched on and Android shows it`() {
        val state = phone(DeviceMode.PARTICIPANT, publisherScopes)
        fun on(reminders: ParticipantReminderUiState) = state.copy(reminders = reminders).moreFacts(today).remindersOn
        val granted = ParticipantReminderUiState(
            available = true,
            monthlyReportEnabled = false,
            permission = ReminderPermissionUiState.GRANTED,
        )
        assertFalse(on(granted))
        listOf(
            granted.copy(sevenDaysBeforeEnabled = true),
            granted.copy(oneDayBeforeEnabled = true),
            granted.copy(dailyEnabled = true),
            granted.copy(weeklyEnabled = true),
            granted.copy(monthlyReportEnabled = true),
        ).forEach { reminders ->
            assertTrue(on(reminders))
            assertFalse(on(reminders.copy(permission = ReminderPermissionUiState.BLOCKED_IN_ANDROID_SETTINGS)))
            assertFalse(on(reminders.copy(reconnectRequired = true)))
        }
    }

    @Test
    fun `an account that schedules only group visits finds them under that name`() {
        fun title(facts: MoreFacts) =
            moreGroups(listOf(AppTab.SHEPHERDING), null, facts).flatMap { it.rows }.single { it.entry == MoreEntry.SHEPHERDING }.title
        assertEquals("Shepherding", title(nothingKnown))
        assertEquals("Group visits", title(nothingKnown.copy(groupVisitsOnly = true)))
    }

    @Test
    fun `no name reaches More`() {
        val state = phone(DeviceMode.ADMIN, publisherScopes + listOf(FIELD_SERVICE_READ_SCOPE, ATTENDANCE_READ_SCOPE)).copy(
            profile = profile(pioneerHours = true, canViewAttendance = true, canManageShepherding = true),
            messages = notices(2),
            hallDuties = plan(canEdit = true),
            reminders = ParticipantReminderUiState(available = true),
            ownAssignments = ownAssignments(awayDates = true, outlines = true),
            schedule = schedule(talks = listOf(talk("2030-01-13")), events = listOf(event("next", "2030-01-30", "2030-01-31"))),
        )
        val shown = state.more().flatMap { group -> listOf(group.title) + group.rows.flatMap { listOfNotNull(it.title, it.status?.text) } }
        val facts = state.moreFacts(today).toString()
        assertTrue("Public talks" in shown)
        listOf("Ruth", "Moyo", "Peter", "Lang", "Naledi", "Khumalo", "Thandi", "Dlamini").forEach { name ->
            assertFalse(name, shown.any { it.contains(name) })
            assertFalse(name, facts.contains(name))
        }
    }

    // ---- What the phone holds --------------------------------------------------------

    private fun profile(
        pioneerHours: Boolean = false,
        canViewAttendance: Boolean = false,
        canManageShepherding: Boolean = false,
    ) = DeviceProfile(
        deviceId = "device-1",
        mode = DeviceMode.PARTICIPANT,
        scopes = publisherScopes,
        participant = ParticipantIdentity("p-1", "Ruth Moyo"),
        accessExpiresAt = "2030-01-01 00:00:00",
        refreshExpiresAt = "2030-02-01 00:00:00",
        pioneerHours = pioneerHours,
        canViewAttendance = canViewAttendance,
        canManageShepherding = canManageShepherding,
    )

    private fun ownAssignments(awayDates: Boolean, outlines: Boolean) = OwnAssignments(
        from = "2030-01-08",
        to = "2030-04-08",
        assignments = emptyList(),
        supportAssignments = emptyList(),
        serviceAssignments = emptyList(),
        publicTalkAssignments = emptyList(),
        selfService = SelfService(
            today = today.toString(),
            awayDates = awayDates,
            noticeMinDays = 1,
            reasonMaxLength = 200,
            noticeTargets = emptyMap(),
            notices = emptyList(),
            publicTalkOutlinesEnabled = outlines,
            publicTalkOutlinesApproved = outlines,
        ),
    )

    private fun notices(count: Int) = CongregationMessages(
        messages = List(count) { index ->
            CongregationMessage(
                id = "m-$index",
                body = "Please speak to Thandi Dlamini.",
                authorName = "Naledi Khumalo",
                createdAt = "2030-01-07 08:00:00",
                expiresAt = "2030-01-20 08:00:00",
                mine = false,
                title = "A note from Naledi Khumalo",
            )
        },
        canSend = false,
        version = "v1",
        noticeBoard = true,
    )

    private fun plan(canEdit: Boolean) = HallDutyPlan(
        canEdit = canEdit,
        ownGroupId = 1,
        thisWeek = "2030-01-07",
        from = "2030-01-07",
        sharedCongregation = "Lakeside",
        groups = emptyList(),
        weeks = listOf(
            HallDutyWeek("2030-01-07", HallDutyAssignee(1, shared = false, label = "Group 1"), null),
            HallDutyWeek("2030-01-14", HallDutyAssignee(null, shared = true, label = "Lakeside"), null),
            HallDutyWeek("2030-01-21", null, HallDutyAssignee(2, shared = false, label = "Group 2")),
        ),
    )

    private fun schedule(
        events: List<PublicSpecialEvent> = emptyList(),
        talks: List<PublicTalk> = emptyList(),
    ) = Schedule("2030-01-07", "2030-03-31", emptyList(), emptyList(), talks).copy(specialEvents = events)

    private fun event(id: String, start: String, end: String) =
        PublicSpecialEvent(id, SpecialEventType.entries.first(), "Event $id", start, end)

    private fun talk(date: String) = PublicTalk(
        id = "talk-$date",
        date = date,
        talkNumber = 23,
        title = "A talk",
        speakerName = "Peter Lang",
        isLocal = true,
        speakerParticipantId = "p-9",
        chairmanParticipantId = "p-1",
        chairmanName = "Ruth Moyo",
        watchtowerReaderParticipantId = null,
        watchtowerReaderName = null,
        songNumber = null,
        status = "confirmed",
        rowVersion = 1,
    )

    private fun repositoryFile(relativePath: String): Path {
        val start = Path.of(System.getProperty("user.dir")).toAbsolutePath()
        return generateSequence(start) { it.parent }.map { it.resolve(relativePath) }.first(Files::exists)
    }
}

package za.org.congregationassistant.ui

import java.io.IOException
import java.nio.file.Files
import java.nio.file.Path
import java.time.LocalDate
import java.time.YearMonth
import org.json.JSONArray
import org.json.JSONObject
import org.junit.Assert.assertEquals
import org.junit.Assert.assertFalse
import org.junit.Assert.assertNotNull
import org.junit.Assert.assertNull
import org.junit.Assert.assertTrue
import org.junit.Test
import za.org.congregationassistant.data.AdminOverview
import za.org.congregationassistant.data.ApiException
import za.org.congregationassistant.data.AppRole
import za.org.congregationassistant.data.AttendanceEntryDays
import za.org.congregationassistant.data.CongregationMessages
import za.org.congregationassistant.data.DeviceMode
import za.org.congregationassistant.data.DeviceProfile
import za.org.congregationassistant.data.FieldServiceMonth
import za.org.congregationassistant.data.FieldServiceReport
import za.org.congregationassistant.data.JsonCodec
import za.org.congregationassistant.data.MobileRequestNotSentException
import za.org.congregationassistant.data.ParticipantIdentity
import za.org.congregationassistant.data.Schedule
import za.org.congregationassistant.data.TerritoryRequest
import za.org.congregationassistant.ui.screens.AdministratorOverviewActions
import za.org.congregationassistant.ui.screens.adminNeedsTitle
import za.org.congregationassistant.ui.screens.openPartAlsoChanges
import za.org.congregationassistant.ui.screens.openPartButtonLabel
import za.org.congregationassistant.ui.screens.openPartChooserNote
import za.org.congregationassistant.ui.screens.swapTitle

/** What an administrator's Overview and More screens say, and what they say while a number is unknown. */
class AdminOverviewTest {
    private val cardFixture = JSONObject(Files.readString(repositoryFile("contracts/fixtures/mobile-overview-meeting-cards-v1.json")))
    private val overviewFixture = JSONObject(Files.readString(repositoryFile("contracts/fixtures/mobile-admin-overview-v1.json")))

    /** Tuesday of the fixture's first week: both its meetings are still to come. */
    private val today = LocalDate.of(2030, 1, 8)

    private val scopes = listOf(
        SCHEDULE_READ_SCOPE,
        "schedule:swap",
        "support-roster:swap",
        PUBLIC_TALKS_SWAP_SCOPE,
        TERRITORY_MANAGE_SCOPE,
        TERRITORY_REQUEST_SCOPE,
        FIELD_SERVICE_READ_SCOPE,
        ATTENDANCE_READ_SCOPE,
        ATTENDANCE_WRITE_SCOPE,
    )

    private fun JSONArray.objects(): List<JSONObject> = List(length(), ::getJSONObject)

    private fun scheduleOf(name: String, replace: JSONObject = JSONObject()): Schedule {
        val answer = JSONObject(cardFixture.getJSONObject("schedules").getJSONObject(name).toString())
        replace.keys().forEach { key -> answer.put(key, replace.get(key)) }
        return JsonCodec.schedule(answer.toString())
    }

    private fun overview(name: String): AdminOverviewUiState = AdminOverviewUiState(
        numbers = JsonCodec.adminOverview(overviewFixture.getJSONObject(name).toString()),
        read = AdminOverviewRead.ANSWERED,
    )

    private fun cardRequest(id: String, status: String = "open") = TerritoryRequest(
        id = id,
        territoryId = null,
        territoryNumber = null,
        territoryLocality = null,
        groupId = 2,
        status = status,
        note = null,
        createdAt = "2030-01-05 10:00:00",
        updatedAt = "2030-01-05 10:00:00",
        resolvedAt = null,
    )

    /** An administrator phone not linked to a publisher, with everything it asks for answered. */
    private val answered = AppUiState(
        session = AppSession("device-1", DeviceMode.ADMIN, scopes),
        schedule = scheduleOf("coordinator"),
        territoryRequests = listOf(cardRequest("req-1"), cardRequest("req-2", status = "approved")),
        adminOverview = overview("administrator"),
        adminDataFresh = true,
    )

    private fun AppUiState.needs(): AdminNeeds = adminNeeds(this, today)

    /** What the Overview says at its top when nothing waits, and only then. */
    private fun saysNothingWaiting(needs: AdminNeeds): Boolean = adminNeedsTitle(needs) == "Nothing waiting"

    // ---- The meeting cards -----------------------------------------------------------

    @Test
    fun `the meeting cards are those of the shared cases`() {
        // This app does not know a livestream from the branch office yet (plugin 0.1.337).
        val cases = cardFixture.getJSONArray("cases").objects().filterNot { it.optBoolean("livestream") }
        assertTrue(cases.size >= 15)
        cases.forEach { case ->
            val name = case.getString("name")
            val cards = requireNotNull(
                meetingCards(
                    scheduleOf(case.getString("schedule"), case.getJSONObject("replace")),
                    LocalDate.parse(case.getString("today")),
                ),
            ) { name }
            assertEquals(name, expected(case.getJSONObject("expected")), shown(cards))
        }
    }

    private fun expected(cards: JSONObject): List<String> = buildList {
        add("${cards.getString("week")}, ${cards.getInt("openParts")} open, needs you ${cards.getBoolean("needsYou")}")
        cards.getJSONArray("cards").objects().forEach { card ->
            fun text(key: String): String = if (card.isNull(key)) "-" else card.get(key).toString()
            add("${text("meeting")} ${text("date")} ${text("note")} ${text("visitingSpeaker")}")
            card.getJSONArray("rows").objects().forEach { row ->
                val person = if (row.isNull("person")) "-" else row.getString("person")
                add(
                    "${row.getString("id")} | ${row.getString("label")} | ${row.getString("state")} | $person | " +
                        "${row.getBoolean("canChange")} | ${row.getBoolean("bothMeetings")} | " +
                        if (row.isNull("alsoChanges")) "-" else row.getString("alsoChanges"),
                )
            }
        }
    }

    private fun shown(cards: MeetingCards): List<String> = buildList {
        add("${cards.week.name.lowercase()}, ${cards.openParts} open, needs you ${cards.needsYou}")
        cards.cards.forEach { card ->
            add("${card.meeting} ${card.date} ${card.note?.name?.lowercase() ?: "-"} ${card.visitingSpeaker ?: "-"}")
            card.openParts.forEach {
                // The shared cases name the other meeting; the row has the day it is on.
                val also = it.alsoChanges?.let { day -> cards.cards.single { other -> other.date == day }.meeting }
                add(
                    "${it.id} | ${it.label} | ${it.state.name.lowercase()} | ${it.person ?: "-"} | " +
                        "${it.canChange} | ${it.bothMeetings} | ${also ?: "-"}",
                )
            }
        }
    }

    @Test
    fun `a week the schedule does not reach is unknown, not empty`() {
        val schedule = scheduleOf("coordinator")
        // A copy saved on the phone long ago ends before today, and one can begin after it.
        assertNull(meetingCards(schedule, LocalDate.of(2030, 4, 1)))
        assertNull(meetingCards(schedule, LocalDate.of(2030, 1, 6)))
        // The last Sunday it holds: both meetings are over, and the next week was not loaded.
        assertNull(meetingCards(schedule, LocalDate.of(2030, 3, 31)))
        // Nor is a day made up for a week that is not stored when WordPress did not name the days.
        val noDays = scheduleOf("coordinator", JSONObject().put("terminology", JSONObject()))
        assertNull(meetingCards(noDays, LocalDate.of(2030, 2, 25)))
        assertNotNull(meetingCards(noDays, today))
    }

    @Test
    fun `a row opens the chooser of its own part`() {
        val rows = requireNotNull(meetingCards(scheduleOf("coordinator"), today)).cards.flatMap(MeetingCard::openParts)
        val reading = rows.first { it.label == "Bible Reading" }.target as OpenPartTarget.Part
        assertEquals("w1-reading", reading.part.id)
        assertEquals("w1-reading-main-student", reading.slot.assignment?.id)
        val attendant = rows.first { it.label == "Hall attendant" }.target as OpenPartTarget.Support
        // As an empty role is chosen for on the Schedule.
        assertEquals("w1", attendant.week.id)
        assertEquals("", attendant.assignment.participantId)
        val reader = rows.first { it.label == "Watchtower reader" }.target as OpenPartTarget.Talk
        assertEquals("talk-w1" to "watchtower_reader", reader.talk.id to reader.role)
        assertEquals(
            setOf("schedule:swap", "support-roster:swap", "public-talks:swap"),
            rows.map { it.target.scope }.toSet(),
        )
    }

    @Test
    fun `choosing needs fresh data and the phone's own scope`() {
        val rows = requireNotNull(meetingCards(requireNotNull(answered.schedule), today)).cards.flatMap(MeetingCard::openParts)
        assertTrue(rows.all(answered::canChooseFor))
        // The saved copy, and data that could not be read again.
        assertTrue(rows.none(answered.copy(savedScheduleAt = "2030-01-07 07:00:00", loading = true)::canChooseFor))
        assertTrue(rows.none(answered.copy(adminDataFresh = false)::canChooseFor))
        // A phone paired before it could change public talks.
        val older = answered.copy(session = AppSession("device-1", DeviceMode.ADMIN, scopes - PUBLIC_TALKS_SWAP_SCOPE))
        assertEquals(setOf("Watchtower reader"), rows.filterNot(older::canChooseFor).map(OpenPart::label).toSet())
        // An account that may only look.
        val viewOnly = answered.copy(schedule = scheduleOf("serviceOverseer"))
        val seen = requireNotNull(meetingCards(requireNotNull(viewOnly.schedule), today)).cards.flatMap(MeetingCard::openParts)
        assertTrue(seen.isNotEmpty())
        assertTrue(seen.none(viewOnly::canChooseFor))
    }

    @Test
    fun `the buttons stay while the schedule is read again, and go when it could not be`() {
        val rows = requireNotNull(meetingCards(requireNotNull(answered.schedule), today)).cards.flatMap(MeetingCard::openParts)
        val settled = answered.withScheduleStanding()
        assertTrue(rows.all(settled::canChooseFor))

        // As a refresh, or the save of the last choice, starts its load.
        val reloading = settled.copy(loading = true, adminDataFresh = false).withScheduleStanding()
        assertTrue(rows.all(reloading::canChooseFor))
        // The schedule is on the screen, but no other list may think its data is fresh.
        assertTrue(reloading.scheduleActionScopes().isEmpty())

        // It failed: no buttons now, nor while the next load runs, until one has succeeded.
        val failed = reloading.copy(loading = false).withScheduleStanding()
        assertTrue(rows.none(failed::canChooseFor))
        val again = failed.copy(loading = true).withScheduleStanding()
        assertTrue(rows.none(again::canChooseFor))
        val read = again.copy(loading = false, adminDataFresh = true).withScheduleStanding()
        assertTrue(rows.all(read::canChooseFor))
    }

    @Test
    fun `a duty for both meetings that is open at one names the other, on the button and in the chooser`() {
        val cards = requireNotNull(meetingCards(requireNotNull(answered.schedule), today))
        val platform = cards.cards.flatMap(MeetingCard::openParts).single { it.id == "support:platform" }
        // The other card's own day, not the usual one: the week's midweek meeting is on the Thursday.
        assertEquals(cards.cards.first().date, platform.alsoChanges)
        assertEquals("Also changes the Thursday meeting", openPartAlsoChanges(platform))
        assertTrue(openPartButtonLabel(platform, "Saturday meeting").endsWith(", Saturday meeting, Also changes the Thursday meeting"))

        val duty = platform.target as OpenPartTarget.Support
        val chosen = mutableListOf<String?>()
        AdministratorOverviewActions(onChooseSupport = { _, _, also -> chosen += also }).choose(platform)
        assertEquals(listOf<String?>("Also changes the Thursday meeting"), chosen)
        assertEquals(chosen.single(), supportSwapTarget(duty.week, duty.assignment, chosen.single())?.alsoChanges)
        assertNull("the Schedule shows such a duty once", supportSwapTarget(duty.week, duty.assignment)?.alsoChanges)

        // Open at both: the row says "Both meetings" already, and the chooser that one choice fills both.
        val both = cards.cards.flatMap(MeetingCard::openParts).first { it.id == "support:hallAttendant" }
        assertTrue(both.bothMeetings)
        assertNull(openPartAlsoChanges(both))
        assertFalse(openPartButtonLabel(both, "Thursday meeting").contains("Also"))
        chosen.clear()
        AdministratorOverviewActions(onChooseSupport = { _, _, also -> chosen += also }).choose(both)
        assertEquals(listOf<String?>("Fills both meetings"), chosen)
        // A duty of one meeting changes nothing else.
        val one = cards.cards.flatMap(MeetingCard::openParts).first { !it.bothMeetings && it.alsoChanges == null }
        assertNull(openPartChooserNote(one))
    }

    @Test
    fun `the dialog that chooses somebody calls a part what its row does`() {
        val parts = requireNotNull(meetingCards(requireNotNull(answered.schedule), today)).cards.flatMap(MeetingCard::openParts)
        var compared = 0
        parts.forEach { part ->
            val target = when (val opens = part.target) {
                is OpenPartTarget.Part -> meetingSwapTarget(opens.part, opens.slot)
                is OpenPartTarget.Support -> supportSwapTarget(opens.week, opens.assignment)
                is OpenPartTarget.Talk -> publicTalkSwapTarget(opens.talk, opens.role)
                is OpenPartTarget.Conductor -> conductorSwapTarget(opens.weekend)
                is OpenPartTarget.VisitTalk -> null
            } ?: return@forEach
            assertEquals(part.label, target.title)
            assertEquals(
                "${if (part.state == OpenPartState.CANT_DO) "Replace" else "Choose"}: ${part.label}",
                swapTitle(target),
            )
            compared += 1
        }
        assertTrue(compared >= 5)
    }

    // ---- Needs you -------------------------------------------------------------------

    @Test
    fun `needs you counts kinds, in order`() {
        val needs = answered.needs()
        assertEquals(
            listOf(
                // Five notices and one auxiliary pioneer application.
                AdminNeed(AdminNeedKind.REQUESTS, 6),
                AdminNeed(AdminNeedKind.CARD_REQUESTS, 1),
                AdminNeed(AdminNeedKind.NOTICES_TO_APPROVE, 1),
                AdminNeed(AdminNeedKind.REPORTS_MISSING, 18),
                AdminNeed(AdminNeedKind.ATTENDANCE_TO_ENTER, 1),
                AdminNeed(AdminNeedKind.OPEN_PARTS, 6),
            ),
            needs.needs,
        )
        assertEquals(AdminNeedsKnown.ALL, needs.known)
        assertEquals("6 things to sort out", adminNeedsTitle(needs))
        assertEquals(18, needs.count(AdminNeedKind.REPORTS_MISSING))
    }

    @Test
    fun `notices to approve are a kind only for who approves them`() {
        fun numbered(name: String) = answered.copy(adminOverview = overview(name))
        assertEquals(1, answered.needs().count(AdminNeedKind.NOTICES_TO_APPROVE))
        // Another administrator is sent no such number: neither listed nor waited for.
        listOf("groupOverseer", "neitherReportsNorAttendance").forEach { name ->
            assertNull(name, numbered(name).needs().count(AdminNeedKind.NOTICES_TO_APPROVE))
            assertFalse(name, numbered(name).approvesNotices())
        }
        // Who approves is not told the number: it is missing, not zero. The other numbers are there.
        val approver = nothingLeft.copy(messages = CongregationMessages(emptyList(), canSend = true, version = "v1", canApprove = true))
        assertTrue(saysNothingWaiting(adminNeeds(approver, fullWeek)))
        val untold = approver.copy(
            adminOverview = approver.adminOverview.copy(numbers = approver.adminOverview.numbers?.copy(noticesWaiting = null)),
        )
        assertEquals("Some numbers could not be loaded.", adminNeedsTitle(adminNeeds(untold, fullWeek)))
        // Answered here, and the number is on its way.
        val decided = approver.copy(adminOverview = approver.adminOverview.changedHere(AdminNumber.NOTICES_TO_APPROVE))
        assertEquals("Checking what needs you…", adminNeedsTitle(adminNeeds(decided, fullWeek)))
        // Beside an older plugin there are none.
        val older = answered.copy(adminOverview = AdminOverviewUiState(read = AdminOverviewRead.OLDER_PLUGIN), messages = approver.messages)
        assertNull(older.needs().count(AdminNeedKind.NOTICES_TO_APPROVE))
    }

    @Test
    fun `missing reports can be hidden for their month, but not from the Secretary`() {
        fun account(role: AppRole) = answered.copy(
            profile = DeviceProfile(
                deviceId = "device-1",
                mode = DeviceMode.ADMIN,
                scopes = scopes,
                participant = ParticipantIdentity("p-1", "Sam Example"),
                accessExpiresAt = "2030-01-31 00:00:00",
                refreshExpiresAt = "2030-01-31 00:00:00",
                appRole = role,
            ),
        )
        val due = dueReportsMonth(today)
        assertEquals(YearMonth.from(today).minusMonths(1), due)
        fun reports(state: AppUiState, hiddenFor: YearMonth?) = adminNeeds(state, today, hiddenFor).count(AdminNeedKind.REPORTS_MISSING)

        for (role in listOf(AppRole.COORDINATOR, AppRole.SERVICE_OVERSEER, AppRole.ADMINISTRATOR)) {
            assertTrue(role.name, account(role).canHideMissingReports())
            assertEquals(role.name, 18, reports(account(role), null))
            assertNull(role.name, reports(account(role), due))
            // The next month's reports are a new thing to know.
            assertEquals(role.name, 18, reports(account(role), due.minusMonths(1)))
        }
        // Who this is, is not known yet.
        assertFalse(answered.canHideMissingReports())
        // Hidden already: they stay so while GET /me has not answered.
        assertNull(reports(answered, dueReportsMonth(today)))
        val secretary = account(AppRole.SECRETARY)
        assertFalse(secretary.canHideMissingReports())
        assertEquals(18, reports(secretary, due))

        // Hidden, they are not waited for either, and More still has them.
        val coordinator = account(AppRole.COORDINATOR)
        val outdated = coordinator.copy(adminOverview = coordinator.adminOverview.changedHere(AdminNumber.REPORTS))
        assertEquals(AdminNeedsKnown.CHECKING, adminNeeds(outdated, today).known)
        assertEquals(AdminNeedsKnown.ALL, adminNeeds(outdated, today, due).known)
        assertEquals(18, coordinator.reportsProgress(today)?.missing)
    }

    @Test
    fun `open parts are a kind only for an account that may do something about one`() {
        val needs = answered.copy(schedule = scheduleOf("serviceOverseer")).needs()
        assertNull(needs.count(AdminNeedKind.OPEN_PARTS))
        assertEquals(AdminNeedsKnown.ALL, needs.known)
    }

    /** Everything is done: no requests, all reports in, no attendance to enter, and a full week. */
    private val nothingLeft = answered.copy(
        schedule = scheduleOf(
            "coordinator",
            JSONObject().put("publisherNotices", JSONArray()).put("auxiliaryPioneerOpenCount", 0),
        ),
        territoryRequests = emptyList(),
        adminOverview = overview("nothingToDo"),
    )
    private val fullWeek = LocalDate.of(2030, 2, 18)

    @Test
    fun `nothing waiting is said only when every number has come`() {
        assertTrue(saysNothingWaiting(adminNeeds(nothingLeft, fullWeek)))

        val unknown = mapOf(
            "the schedule" to nothingLeft.copy(schedule = null),
            "the schedule, saved on the phone" to nothingLeft.copy(savedScheduleAt = "2030-02-17 07:00:00", adminDataFresh = false),
            "the schedule, not read again" to nothingLeft.copy(adminDataFresh = false),
            "a week the schedule does not reach" to nothingLeft.copy(schedule = scheduleOf("secretary")),
            "the applications" to nothingLeft.copy(
                schedule = nothingLeft.schedule?.copy(auxiliaryPioneerOpenCount = null),
            ),
            "the map card requests" to nothingLeft.copy(territoryRequests = null),
            "who answers map card requests" to nothingLeft.copy(territoryServantUnanswered = true),
            "the reports" to nothingLeft.copy(
                adminOverview = nothingLeft.adminOverview.copy(numbers = nothingLeft.adminOverview.numbers?.copy(reports = null)),
            ),
            "the attendance" to nothingLeft.copy(
                adminOverview = nothingLeft.adminOverview.copy(numbers = nothingLeft.adminOverview.numbers?.copy(attendance = null)),
            ),
            "the overview's numbers" to nothingLeft.copy(adminOverview = AdminOverviewUiState(read = AdminOverviewRead.FAILED)),
            "the overview's numbers, not read again" to nothingLeft.copy(
                adminOverview = nothingLeft.adminOverview.afterRead(Result.failure(IOException("offline"))),
            ),
        )
        unknown.forEach { (what, state) ->
            val needs = adminNeeds(state, fullWeek)
            assertFalse(what, saysNothingWaiting(needs))
            assertEquals(what, AdminNeedsKnown.SOME, needs.known)
            // Nor does the unknown one show as a row with a zero.
            assertTrue(what, needs.needs.all { it.count > 0 })
        }
    }

    @Test
    fun `numbers on their way are being checked`() {
        val starting = AppUiState(session = AppSession("device-1", DeviceMode.ADMIN, scopes), loading = true)
        assertEquals(AdminNeeds(emptyList(), AdminNeedsKnown.CHECKING), starting.needs())
        // The load has ended, and the numbers asked for after it have not come.
        assertEquals(AdminNeedsKnown.CHECKING, nothingLeft.copy(adminOverview = AdminOverviewUiState()).needs().known)
        // The saved copy shows what it holds meanwhile.
        val savedCopy = answered.copy(savedScheduleAt = "2030-01-07 07:00:00", adminDataFresh = false, loading = true)
        assertEquals(AdminNeedsKnown.CHECKING, savedCopy.needs().known)
        assertEquals(6, savedCopy.needs().count(AdminNeedKind.REQUESTS))
        // A refresh of numbers already here does not take them back.
        assertTrue(saysNothingWaiting(adminNeeds(nothingLeft.copy(loading = true, adminDataFresh = false), fullWeek)))
        // The app's first load shows its schedule before the rest has been answered.
        assertEquals(AdminNeedsKnown.CHECKING, adminNeeds(nothingLeft.copy(startupLoad = true, loading = true, adminDataFresh = false), fullWeek).known)
        // But one after a load that failed starts from a schedule that is already out of date.
        val failed = nothingLeft.copy(adminDataFresh = false).withScheduleStanding()
        assertEquals(AdminNeedsKnown.SOME, adminNeeds(failed, fullWeek).known)
        val again = adminNeeds(failed.copy(loading = true).withScheduleStanding(), fullWeek)
        assertEquals("Checking what needs you…", adminNeedsTitle(again))
        assertEquals(AdminNeedsKnown.CHECKING, again.known)
        // Nothing is on its way to a phone whose screens were emptied.
        assertEquals(AdminNeedsKnown.SOME, answered.withoutConnectedData().needs().known)
    }

    @Test
    fun `a number that is read again after a change here is being checked, not missing`() {
        fun changed(number: AdminNumber) = nothingLeft.copy(adminOverview = nothingLeft.adminOverview.changedHere(number))
        fun title(state: AppUiState) = adminNeedsTitle(adminNeeds(state, fullWeek))
        val checking = "Checking what needs you…"
        val missing = "Some numbers could not be loaded."
        listOf(AdminNumber.PUBLISHER_NOTICES, AdminNumber.APPLICATIONS).forEach { number ->
            assertEquals(number.name, checking, title(changed(number).copy(loading = true)))
            assertEquals(number.name, missing, title(changed(number)))
        }
        // The map card requests have a read of their own, and an answer of their own to a change.
        val cards = changed(AdminNumber.CARD_REQUESTS)
        assertEquals(missing, title(cards))
        assertEquals(checking, title(cards.copy(loading = true)))
        assertEquals(checking, title(cards.copy(territoryActionSaving = true)))
        assertEquals(checking, title(cards.copy(adminOverview = cards.adminOverview.copy(cardRequestsReading = true))))
        // One that is known is not taken back while it is read again.
        assertEquals("Nothing waiting", title(nothingLeft.copy(adminOverview = nothingLeft.adminOverview.copy(cardRequestsReading = true))))
        // Beside an older plugin the reports are counted from their month.
        val older = nothingLeft.copy(
            adminOverview = AdminOverviewUiState(read = AdminOverviewRead.OLDER_PLUGIN).changedHere(AdminNumber.REPORTS),
        )
        assertEquals(checking, title(older.copy(fieldServiceLoading = true)))
        assertEquals(missing, title(older))
    }

    @Test
    fun `an application of their own puts Requests out of date only on a phone that answers them`() {
        val applied = answered.copy(adminOverview = answered.adminOverview.changedHere(AdminNumber.APPLICATIONS))
        assertTrue(applied.requestsOutdated())
        assertNull(applied.openRequestsCount())
        // Another account sees its notices as before, and a publisher's phone has nothing to read again.
        val scheduler = applied.copy(
            schedule = applied.schedule?.copy(canDecideAuxiliaryPioneer = false, auxiliaryPioneerOpenCount = null),
        )
        assertFalse(scheduler.requestsOutdated())
        assertEquals(scheduler.schedule?.publisherNotices?.size, scheduler.openRequestsCount())
        assertFalse(applied.copy(session = AppSession("device-1", DeviceMode.PARTICIPANT, scopes)).requestsOutdated())
    }

    @Test
    fun `notices WordPress could not read are unknown, not none`() {
        val unread = nothingLeft.copy(schedule = nothingLeft.schedule?.copy(publisherNotices = null, auxiliaryPioneerOpenCount = 2))
        val needs = adminNeeds(unread, fullWeek)
        assertEquals("Some numbers could not be loaded.", adminNeedsTitle(needs))
        assertEquals(AdminNeedsKnown.SOME, needs.known)
        // The two applications alone would say too little, so Requests says nothing here or on More.
        assertNull(needs.count(AdminNeedKind.REQUESTS))
        assertNull(unread.openRequestsCount())
        // The meetings are still drawn, by what is known.
        assertNotNull(meetingCards(requireNotNull(unread.schedule), fullWeek))
        // The same for an account that answers no applications.
        val scheduler = unread.copy(schedule = unread.schedule.copy(canDecideAuxiliaryPioneer = false, auxiliaryPioneerOpenCount = null))
        assertEquals(AdminNeedsKnown.SOME, adminNeeds(scheduler, fullWeek).known)

        // A plugin from before the notices has no such route either, and is not a failure.
        val older = unread.copy(adminOverview = AdminOverviewUiState(read = AdminOverviewRead.OLDER_PLUGIN))
        assertFalse(older.publisherNoticesUnreadable())
        assertEquals(2, older.openRequestsCount())
        // Nor is an account that changes no kind of part, which WordPress sends none.
        val looking = unread.copy(session = AppSession("device-1", DeviceMode.ADMIN, listOf(SCHEDULE_READ_SCOPE)))
        assertFalse(looking.publisherNoticesUnreadable())
        assertEquals(2, looking.openRequestsCount())
    }

    @Test
    fun `without the notices the count is not known until the overview's route is known to be missing`() {
        // The schedule came without them, and holds two applications. As the web app's openRequests.
        // The account has nothing else to wait for, so Requests alone says what is known.
        val without = nothingLeft.copy(
            session = AppSession("device-1", DeviceMode.ADMIN, listOf(SCHEDULE_READ_SCOPE, "schedule:swap")),
            schedule = nothingLeft.schedule?.copy(publisherNotices = null, auxiliaryPioneerOpenCount = 2),
        )
        val route = nothingLeft.adminOverview
        listOf(
            Triple("answered", route, AdminNeedsKnown.SOME),
            Triple("not yet", AdminOverviewUiState(), AdminNeedsKnown.CHECKING),
            Triple("failed", AdminOverviewUiState(read = AdminOverviewRead.FAILED), AdminNeedsKnown.SOME),
            Triple("answered before, failed now", route.afterRead(Result.failure(IOException("offline"))), AdminNeedsKnown.SOME),
        ).forEach { (what, overview, known) ->
            val state = without.copy(adminOverview = overview)
            assertNull(what, state.openRequestsCount())
            assertNull(what, adminNeeds(state, fullWeek).count(AdminNeedKind.REQUESTS))
            assertEquals(what, known, adminNeeds(state, fullWeek).known)
            // So it is for an account that answers no applications.
            val scheduler = state.copy(schedule = state.schedule?.copy(canDecideAuxiliaryPioneer = false, auxiliaryPioneerOpenCount = null))
            assertNull(what, scheduler.openRequestsCount())
            assertEquals(what, known, adminNeeds(scheduler, fullWeek).known)
        }
        // Only an older plugin never sent them: the applications are all it has.
        val older = without.copy(adminOverview = AdminOverviewUiState(read = AdminOverviewRead.OLDER_PLUGIN))
        assertEquals(2, older.openRequestsCount())
        assertEquals(AdminNeeds(listOf(AdminNeed(AdminNeedKind.REQUESTS, 2)), AdminNeedsKnown.ALL), adminNeeds(older, fullWeek))
        // Before the schedule is here at all, its number is not known either.
        assertNull(without.copy(schedule = null, adminOverview = AdminOverviewUiState()).openRequestsCount())
        // With the notices, the two are added up in every one of these states.
        AdminOverviewRead.entries.forEach { read ->
            val state = without.copy(schedule = without.schedule?.copy(publisherNotices = emptyList()), adminOverview = AdminOverviewUiState(read = read))
            assertEquals(read.name, 2, state.openRequestsCount())
        }
    }

    @Test
    fun `notices WordPress could not read keep Requests, with its way to try again and without a number`() {
        val without = nothingLeft.copy(
            schedule = nothingLeft.schedule?.copy(publisherNotices = null, canDecideAuxiliaryPioneer = false, auxiliaryPioneerOpenCount = null),
        )
        assertTrue(without.publisherNoticesUnreadable())
        assertFalse(without.receivesPublisherNotices())
        assertTrue(without.showsPublisherNotices() && without.canSeeRequests())
        val tabs = without.tabsFor(without.effectiveScopes())
        assertTrue(AppTab.REQUESTS in tabs)
        val row = moreGroups(tabs, without.openRequestsCount(), without.moreFacts(today)).flatMap { it.rows }.single { it.entry == MoreEntry.REQUESTS }
        assertNull(row.status)
        // An Inbox item about a request leads there too.
        assertEquals(
            InboxRequestRoute.OPEN,
            without.copy(savedScheduleAt = null).inboxRequestRoute(PUBLISHER_REQUEST_INBOX_KIND, loadRunning = false),
        )

        // Not known to be so, or an older plugin, or an account that changes no part: as before.
        listOf(AdminOverviewUiState(), AdminOverviewUiState(read = AdminOverviewRead.OLDER_PLUGIN)).forEach { overview ->
            assertFalse(without.copy(adminOverview = overview).canSeeRequests())
        }
        assertFalse(without.copy(session = AppSession("device-1", DeviceMode.ADMIN, listOf(SCHEDULE_READ_SCOPE))).canSeeRequests())
        assertFalse(without.copy(session = AppSession("device-1", DeviceMode.PARTICIPANT, scopes)).canSeeRequests())
        // And not on a phone that no longer has a schedule on its screens.
        assertFalse(without.withoutConnectedData().canSeeRequests())
    }

    @Test
    fun `a kind the account has nothing to do with is not waited for`() {
        val scheduleOnly = AppUiState(
            session = AppSession("device-1", DeviceMode.ADMIN, listOf(SCHEDULE_READ_SCOPE)),
            schedule = scheduleOf("serviceOverseer", JSONObject().put("canDecideAuxiliaryPioneer", false)).copy(publisherNotices = null),
            adminDataFresh = true,
        )
        // It is still waiting for the numbers of the route, and expects none of them.
        assertTrue(saysNothingWaiting(scheduleOnly.needs()))
        assertNull(territoryRequestsWaiting(scheduleOnly.copy(territoryRequests = listOf(cardRequest("req-1")))))
        assertNull(scheduleOnly.copy(adminOverview = overview("administrator")).reportsProgress(today))
        assertNull(scheduleOnly.copy(adminOverview = overview("administrator")).attendanceToEnter())
        // A publisher's phone has none of this, whatever it holds.
        val publisher = answered.copy(session = AppSession("device-1", DeviceMode.PARTICIPANT, scopes))
        assertNull(publisher.reportsProgress(today))
        assertNull(publisher.attendanceToEnter())
    }

    @Test
    fun `a hall attendant's administrator phone enters counts and has no number of them`() {
        val attendantScopes = listOf(SCHEDULE_READ_SCOPE)
        val phone = AppUiState(
            session = AppSession("device-1", DeviceMode.ADMIN, attendantScopes),
            profile = DeviceProfile(
                deviceId = "device-1",
                mode = DeviceMode.ADMIN,
                scopes = attendantScopes,
                participant = ParticipantIdentity("p-1", "Sam Sound"),
                accessExpiresAt = "2030-01-31 00:00:00",
                refreshExpiresAt = "2030-01-31 00:00:00",
                attendanceEntry = AttendanceEntryDays(LocalDate.of(2029, 12, 31), today),
            ),
            schedule = scheduleOf("serviceOverseer", JSONObject().put("canDecideAuxiliaryPioneer", false)).copy(publisherNotices = null),
            adminOverview = AdminOverviewUiState(AdminOverview(), AdminOverviewRead.ANSWERED),
            adminDataFresh = true,
        )
        assertTrue(phone.canOpenAttendance() && hasAttendanceWriteScope(phone))
        assertTrue(saysNothingWaiting(phone.needs()))
        // So a count saved here leaves nothing to wait for, and nothing that could not be loaded.
        val saved = phone.copy(adminOverview = phone.adminOverview.changedHere(AdminNumber.ATTENDANCE))
        assertEquals(phone.needs(), saved.needs())
        // Whatever else an answer might hold. The number of notices to approve goes only to who approves them.
        val administrators = overview("administrator").let { it.copy(numbers = it.numbers?.copy(noticesWaiting = null)) }
        assertEquals(phone.needs().needs, phone.copy(adminOverview = administrators).needs().needs)
    }

    @Test
    fun `a Group Overseer's phone without a schedule has its own groups' reports`() {
        val phone = AppUiState(
            session = AppSession("device-1", DeviceMode.ADMIN, listOf(TERRITORY_CARDS_READ_SCOPE, FIELD_SERVICE_READ_SCOPE)),
            adminOverview = overview("groupOverseer"),
        )
        assertEquals(3, phone.reportsProgress(today)?.missing)
        assertEquals(AdminNeeds(listOf(AdminNeed(AdminNeedKind.REPORTS_MISSING, 3)), AdminNeedsKnown.ALL), phone.needs())
    }

    @Test
    fun `a servant's own list is counted before the group's`() {
        val territoryFixture = JSONObject(Files.readString(repositoryFile("contracts/fixtures/mobile-territory-servant-v1.json")))
        val servant = requireNotNull(JsonCodec.territoryServant(territoryFixture.getJSONObject("servant").toString()))
        val state = AppUiState(
            session = AppSession("device-1", DeviceMode.ADMIN, listOf(SCHEDULE_READ_SCOPE)),
            territoryServant = servant,
            territoryRequests = emptyList(),
        )
        assertEquals(servant.requests.count { it.status == "open" }, territoryRequestsWaiting(state))
        assertTrue(requireNotNull(territoryRequestsWaiting(state)) > 0)

        assertFalse(territoryServantUnanswered(null))
        assertFalse(territoryServantUnanswered(Result.success(null)))
        assertFalse(territoryServantUnanswered(Result.failure(ApiException(404, "rest_no_route", "No route"))))
        assertFalse(territoryServantUnanswered(Result.failure(ApiException(403, "clm_territory_servant_required", "No"))))
        assertTrue(territoryServantUnanswered(Result.failure(IOException("offline"))))
        assertTrue(territoryServantUnanswered(Result.failure(ApiException(429, "clm_rate_limited", "Later"))))
    }

    // ---- An older plugin, and failed reads -------------------------------------------

    private fun report(id: String?, active: Boolean = true) = FieldServiceReport(
        id = id,
        participantId = "p-${id ?: "none"}",
        groupId = 1,
        displayName = "Pat Example",
        month = 12,
        year = 2029,
        ministry = true,
        bibleStudies = 0,
        hours = null,
        pioneerAux = false,
        remarks = null,
        participantActive = active,
    )

    @Test
    fun `an older plugin counts the loaded reports, and has no attendance row`() {
        val error = overviewFixture.getJSONObject("errors").getJSONObject("olderPlugin")
        val missing = ApiException(error.getInt("status"), error.getString("code"), "No route was found")
        val older = AdminOverviewUiState().afterRead(Result.failure(missing))
        assertEquals(AdminOverviewRead.OLDER_PLUGIN, older.read)

        val reports = listOf(report("r-1"), report("r-2"), report(null), report("r-3", active = false), report(null, active = false))
        val december = answered.copy(adminOverview = older, fieldService = FieldServiceMonth(12, 2029, reports))
        // As the Field service page: only active publishers are expected.
        assertEquals(1, december.reportsProgress(today)?.missing)
        assertEquals(3, december.reportsProgress(today)?.expected)
        assertNull(december.attendanceToEnter())
        assertNull(december.needs().count(AdminNeedKind.ATTENDANCE_TO_ENTER))
        assertEquals(AdminNeedsKnown.ALL, december.needs().known)

        // Another month picked on that page is not the one now due, and is not counted for it.
        val november = december.copy(fieldService = FieldServiceMonth(11, 2029, reports))
        assertNull(november.reportsProgress(today))
        assertEquals(AdminNeedsKnown.SOME, november.needs().known)
        // Nor are the reports in memory used beside a plugin that has the route.
        assertEquals(18, december.copy(adminOverview = overview("administrator")).reportsProgress(today)?.missing)
        assertNull(december.copy(adminOverview = AdminOverviewUiState()).reportsProgress(today))

        // It is remembered over a refresh that could not ask, and forgotten once there is an answer.
        assertEquals(older, older.afterRead(Result.failure(IOException("offline"))))
        assertEquals(overview("administrator"), older.afterRead(Result.success(requireNotNull(overview("administrator").numbers))))
    }

    @Test
    fun `a failed read keeps the last numbers, and a refusal does not`() {
        val shown = overview("administrator")
        val offline = shown.afterRead(Result.failure(IOException("offline")))
        assertEquals(shown.numbers, offline.numbers)
        assertEquals(AdminOverviewRead.FAILED, offline.read)
        val error = overviewFixture.getJSONObject("errors").getJSONObject("publisherDevice")
        assertEquals(
            AdminOverviewUiState(read = AdminOverviewRead.FAILED),
            shown.afterRead(Result.failure(ApiException(error.getInt("status"), error.getString("code"), error.getString("message")))),
        )
        assertEquals(AdminOverviewUiState(AdminOverview(), AdminOverviewRead.ANSWERED), offline.afterRead(Result.success(AdminOverview())))
    }

    // ---- What was changed here since it was read -------------------------------------

    @Test
    fun `a number changed here is not shown until a read that was sent after the change has answered`() {
        val before = overview("administrator")
        val after = requireNotNull(before.numbers).let { it.copy(attendance = it.attendance?.copy(toEnter = 0, latestDate = null, latestWeekStart = null)) }
        // Attendance was saved here: what the phone still holds says that one is to enter.
        val saved = answered.copy(adminOverview = before.changedHere(AdminNumber.ATTENDANCE))
        assertNull(saved.attendanceToEnter())
        assertFalse(saved.moreFacts(today).attendanceToEnter)
        assertNull(saved.needs().count(AdminNeedKind.ATTENDANCE_TO_ENTER))
        assertEquals("the numbers are being read again", AdminNeedsKnown.CHECKING, saved.needs().known)
        // Only that one: the others are what they were.
        assertEquals(before.numbers.reports, saved.reportsProgress(today))
        assertEquals(answered.needs().needs.filter { it.kind != AdminNeedKind.ATTENDANCE_TO_ENTER }, saved.needs().needs)

        // The read that follows fails: not known, on More and on the Overview.
        val sent = saved.adminOverview.changes
        val failed = saved.copy(adminOverview = saved.adminOverview.afterRead(Result.failure(IOException("offline")), sent))
        assertNull(failed.attendanceToEnter())
        assertFalse(failed.moreFacts(today).attendanceToEnter)
        assertNull(failed.needs().count(AdminNeedKind.ATTENDANCE_TO_ENTER))
        assertEquals(AdminNeedsKnown.SOME, failed.needs().known)
        assertEquals(18, failed.reportsProgress(today)?.missing)
        val alone = nothingLeft.copy(
            adminOverview = nothingLeft.adminOverview.changedHere(AdminNumber.ATTENDANCE).let { it.afterRead(Result.failure(IOException("offline")), it.changes) },
        )
        assertEquals("Some numbers could not be loaded.", adminNeedsTitle(adminNeeds(alone, fullWeek)))

        // The next one answers.
        val read = failed.copy(adminOverview = failed.adminOverview.afterRead(Result.success(after), sent))
        assertEquals(0, read.attendanceToEnter()?.toEnter)
        assertNull(read.needs().count(AdminNeedKind.ATTENDANCE_TO_ENTER))
        assertEquals(AdminNeedsKnown.ALL, read.needs().known)
    }

    @Test
    fun `the reports in are not counted by what the phone held before some were saved here`() {
        val saved = answered.copy(adminOverview = overview("administrator").changedHere(AdminNumber.REPORTS))
        val failed = saved.copy(adminOverview = saved.adminOverview.afterRead(Result.failure(IOException("offline")), sent = 1))
        mapOf(saved to AdminNeedsKnown.CHECKING, failed to AdminNeedsKnown.SOME).forEach { (state, known) ->
            assertNull(state.reportsProgress(today))
            assertNull(state.moreFacts(today).reports)
            assertNull(state.needs().count(AdminNeedKind.REPORTS_MISSING))
            assertEquals(known, state.needs().known)
            assertEquals(1, state.attendanceToEnter()?.toEnter)
        }
        val read = failed.copy(adminOverview = failed.adminOverview.afterRead(Result.success(requireNotNull(overview("administrator").numbers)), sent = 1))
        assertEquals(18, read.reportsProgress(today)?.missing)
    }

    @Test
    fun `a read that was under way when the change was saved is no answer for it`() {
        val numbers = requireNotNull(overview("administrator").numbers)
        val start = overview("administrator")
        // Sent before the save, answered after it.
        val sentBefore = start.changes
        val saved = start.changedHere(AdminNumber.ATTENDANCE)
        val late = saved.afterRead(Result.success(numbers), sentBefore)
        assertTrue(late.outdated(AdminNumber.ATTENDANCE))
        assertFalse(late.outdated(AdminNumber.REPORTS))
        assertNull(answered.copy(adminOverview = late).attendanceToEnter())

        // Two saves, and the read between them.
        val between = saved.changes
        val again = saved.changedHere(AdminNumber.ATTENDANCE, AdminNumber.REPORTS)
        val answeredBetween = again.afterRead(Result.success(numbers), between)
        assertTrue(answeredBetween.outdated(AdminNumber.ATTENDANCE))
        assertTrue(answeredBetween.outdated(AdminNumber.REPORTS))
        val last = answeredBetween.afterRead(Result.success(numbers), again.changes)
        assertFalse(AdminNumber.entries.any(last::outdated))
        // One from before them that comes last is what the phone then holds.
        assertTrue(last.answered(between, AdminNumber.REPORTS).outdated(AdminNumber.REPORTS))
        // A change to something else does not take the answer back.
        assertFalse(last.changedHere(AdminNumber.HALL_CLEANING).outdated(AdminNumber.REPORTS))
        // Nor does a refusal make a changed number known.
        val refused = saved.afterRead(Result.failure(ApiException(403, "clm_admin_required", "No")), saved.changes)
        assertNull(refused.numbers)
        assertTrue(refused.outdated(AdminNumber.ATTENDANCE))
    }

    @Test
    fun `what waits is not known either once it was changed here`() {
        fun changed(number: AdminNumber) = answered.copy(adminOverview = overview("administrator").changedHere(number))
        // Each takes its own kind away, and says that something is not known.
        mapOf(
            AdminNumber.PUBLISHER_NOTICES to AdminNeedKind.REQUESTS,
            AdminNumber.APPLICATIONS to AdminNeedKind.REQUESTS,
            AdminNumber.CARD_REQUESTS to AdminNeedKind.CARD_REQUESTS,
        ).forEach { (number, kind) ->
            val state = changed(number)
            assertEquals(number.name, answered.needs().needs.filter { it.kind != kind }, state.needs().needs)
            assertEquals(number.name, AdminNeedsKnown.SOME, state.needs().known)
            // Read again after the change, it is back.
            assertEquals(number.name, answered.needs(), state.withNumbersRead(number).needs())
            // By a read from before it, it is not.
            assertEquals(number.name, state.needs(), state.withNumbersRead(number, sent = 0).needs())
        }
        assertNull(changed(AdminNumber.PUBLISHER_NOTICES).openRequestsCount())
        assertNull(changed(AdminNumber.APPLICATIONS).openRequestsCount())
        assertNull(territoryRequestsWaiting(changed(AdminNumber.CARD_REQUESTS)))

        // The open parts stay on the screen, but not as all there is.
        val schedule = changed(AdminNumber.SCHEDULE)
        assertEquals(answered.needs().needs, schedule.needs().needs)
        assertEquals(AdminNeedsKnown.SOME, schedule.needs().known)
        // While the schedule is read again, as after every other choice.
        assertEquals(answered.needs(), schedule.copy(loading = true).needs())

        // More's own rows are no kind of need.
        listOf(AdminNumber.NOTICE_BOARD, AdminNumber.HALL_CLEANING).forEach { number ->
            assertEquals(number.name, answered.needs(), changed(number).needs())
        }
        // A phone that is sent no notices has none that could have changed: its applications stand.
        val answersOnly = answered.copy(
            schedule = answered.schedule?.copy(publisherNotices = null),
            session = AppSession("device-1", DeviceMode.ADMIN, listOf(SCHEDULE_READ_SCOPE)),
            adminOverview = overview("administrator").changedHere(AdminNumber.PUBLISHER_NOTICES),
        )
        assertEquals(1, answersOnly.openRequestsCount())
    }

    @Test
    fun `a change WordPress refused changed nothing, and one without an answer may have`() {
        listOf(400, 403, 404, 409, 422, 429).forEach { status ->
            assertFalse("$status", ApiException(status, "clm_refused", "No").mayHaveBeenSaved())
        }
        // Nor has one that never left the phone.
        assertFalse(MobileRequestNotSentException(IOException("no network")).mayHaveBeenSaved())
        // A success other than the one that was expected, a failure on the way, and no answer at all.
        listOf(200, 500, 502, 503, 504).forEach { status ->
            assertTrue("$status", ApiException(status, "internal_server_error", "Later").mayHaveBeenSaved())
        }
        assertTrue(IOException("timeout").mayHaveBeenSaved())
    }

    @Test
    fun `beside an older plugin the reports are known again once the group's have been read`() {
        val older = answered.copy(
            adminOverview = AdminOverviewUiState(read = AdminOverviewRead.OLDER_PLUGIN).changedHere(AdminNumber.REPORTS),
            fieldService = FieldServiceMonth(12, 2029, listOf(report("r-1"), report(null))),
        )
        assertNull(older.reportsProgress(today))
        assertEquals(AdminNeedsKnown.SOME, older.needs().known)
        assertNull(older.withGroupReportsRead(sent = 0).reportsProgress(today))
        assertEquals(1, older.withGroupReportsRead(sent = 1).reportsProgress(today)?.missing)
        // With the route the count is its own, so the group's reports are no answer.
        val route = answered.copy(adminOverview = overview("administrator").changedHere(AdminNumber.REPORTS))
        assertNull(route.withGroupReportsRead(sent = 1).reportsProgress(today))
    }

    @Test
    fun `a load answers for what it has read, and for nothing else`() {
        assertEquals(emptySet<AdminNumber>(), numbersLoaded(schedule = false, hallCleaning = false, cardRequests = false).toSet())
        assertEquals(
            setOf(AdminNumber.SCHEDULE, AdminNumber.PUBLISHER_NOTICES, AdminNumber.APPLICATIONS),
            numbersLoaded(schedule = true, hallCleaning = false, cardRequests = false).toSet(),
        )
        assertEquals(setOf(AdminNumber.HALL_CLEANING), numbersLoaded(schedule = false, hallCleaning = true, cardRequests = false).toSet())
        assertEquals(setOf(AdminNumber.CARD_REQUESTS), numbersLoaded(schedule = false, hallCleaning = false, cardRequests = true).toSet())
        // Without a change nothing is remembered.
        assertEquals(answered, answered.withNumbersRead(*AdminNumber.entries.toTypedArray()))
    }

    @Test
    fun `the numbers leave memory with everything else from the site`() {
        val cleared = answered.copy(
            territoryServantUnanswered = true,
            adminOverview = answered.adminOverview.changedHere(AdminNumber.REPORTS),
        ).withoutConnectedData()
        assertEquals(AdminOverviewUiState(), cleared.adminOverview)
        assertFalse(cleared.territoryServantUnanswered)
    }

    // ---- The family's emergency info ----------------------------------------------

    @Test
    fun `the family's emergency info is dropped when More is left`() {
        val open = AppUiState(
            session = AppSession("device-1", DeviceMode.PARTICIPANT, listOf(SCHEDULE_READ_SCOPE, ASSIGNMENTS_SELF_SCOPE)),
            tab = AppTab.SETTINGS,
            moreOpen = true,
            selfEmergency = SelfEmergencyUiState(),
        )
        assertEquals(open, open.withoutLeftHouseholdEmergency())
        assertNull(open.copy(moreOpen = false, tab = AppTab.ASSIGNMENTS).withoutLeftHouseholdEmergency().selfEmergency)
        assertNull(open.copy(moreOpen = false, inboxOpen = true).withoutLeftHouseholdEmergency().selfEmergency)
        // Settings has it no more, so it goes there too.
        assertNull(open.copy(moreOpen = false).withoutLeftHouseholdEmergency().selfEmergency)
        // A save on its way keeps it until the answer has come.
        val saving = open.copy(moreOpen = false, tab = AppTab.ASSIGNMENTS, selfEmergency = SelfEmergencyUiState(saving = true))
        assertEquals(saving, saving.withoutLeftHouseholdEmergency())
        assertNull(saving.copy(selfEmergency = SelfEmergencyUiState(savedCount = 1)).withoutLeftHouseholdEmergency().selfEmergency)
    }

    @Test
    fun `the Overview's card opens the family's emergency info over the Overview`() {
        val card = AppUiState(
            session = AppSession("device-1", DeviceMode.PARTICIPANT, listOf(SCHEDULE_READ_SCOPE, ASSIGNMENTS_SELF_SCOPE)),
            tab = AppTab.ASSIGNMENTS,
            selfEmergency = SelfEmergencyUiState(overOverview = true),
        )
        // The state's setter leaves it open, and it is drawn there: More is not open.
        assertEquals(card, card.withoutLeftHouseholdEmergency())
        assertEquals(card.selfEmergency, card.shownSelfEmergency())
        // An administrator's Overview is the same page.
        val administrator = card.copy(session = AppSession("device-1", DeviceMode.ADMIN, listOf(SCHEDULE_READ_SCOPE, ASSIGNMENTS_SELF_SCOPE)))
        assertEquals(card.selfEmergency, administrator.withoutLeftHouseholdEmergency().shownSelfEmergency())

        // The record leaves the phone's memory whichever way the Overview is left.
        listOf(card.copy(tab = AppTab.SCHEDULE), card.copy(moreOpen = true), card.copy(inboxOpen = true)).forEach { left ->
            assertNull(left.shownSelfEmergency())
            assertNull(left.withoutLeftHouseholdEmergency().selfEmergency)
        }
        // Opened from More it belongs to More, also on a phone whose Overview is behind it.
        val more = card.copy(moreOpen = true, selfEmergency = SelfEmergencyUiState())
        assertEquals(more, more.withoutLeftHouseholdEmergency())
        assertNull(more.copy(moreOpen = false).withoutLeftHouseholdEmergency().selfEmergency)

        // A refusal shows in the open dialog, and in the app's message once that has gone.
        val refused = SelfEmergencyUiState(saveError = "There is no connection.", overOverview = true)
        assertNull(card.withSavedHouseholdEmergency(refused).error)
        assertEquals("There is no connection.", card.copy(tab = AppTab.SCHEDULE).withSavedHouseholdEmergency(refused).error)

        val source = Files.readString(
            repositoryFile("android-app/app/src/main/java/za/org/congregationassistant/ui/AppViewModel.kt"),
        )
        assertTrue(
            source.substringAfter("fun openSelfEmergencyInfo() {").substringBefore("\n    }\n")
                .contains("SelfEmergencyUiState(overOverview = !state.moreOpen)"),
        )
        val app = Files.readString(
            repositoryFile("android-app/app/src/main/java/za/org/congregationassistant/CongregationAssistantApp.kt"),
        )
        assertTrue(app.contains("state.shownSelfEmergency()?.let { info ->\n        SelfEmergencyDialog("))
        // In the Overview's own list, for a publisher and for an administrator, so that it scrolls.
        val overviewSource = Files.readString(
            repositoryFile("android-app/app/src/main/java/za/org/congregationassistant/ui/screens/AssignmentsScreen.kt"),
        )
        val overview = overviewSource.substringAfter("        LazyColumn(\n")
        assertEquals(2, overview.split("emergencyRequestItem(emergencyRequest, onOpenEmergencyInfo)").size - 1)
        // An Overview with nothing but this card is not empty.
        assertTrue(overviewSource.contains("emergencyRequest != null ||"))
        assertTrue(app.contains("emergencyRequest = state.profile?.emergencyInfoRequest,"))
        assertTrue(app.contains("onOpenEmergencyInfo = viewModel::openSelfEmergencyInfo,"))
    }

    @Test
    fun `a family's save that failed after More was left says so`() {
        val saving = AppUiState(
            session = AppSession("device-1", DeviceMode.PARTICIPANT, listOf(SCHEDULE_READ_SCOPE, ASSIGNMENTS_SELF_SCOPE)),
            tab = AppTab.ASSIGNMENTS,
            selfEmergency = SelfEmergencyUiState(saving = true),
        )
        val refused = SelfEmergencyUiState(saveError = "There is no connection.")
        // As the state's setter leaves it: the record is gone, and why it was not saved is not.
        val left = saving.withSavedHouseholdEmergency(refused).withoutLeftHouseholdEmergency()
        assertNull(left.selfEmergency)
        assertEquals("There is no connection.", left.error)
        // With More open its own dialog says it, once.
        val open = saving.copy(moreOpen = true).withSavedHouseholdEmergency(refused).withoutLeftHouseholdEmergency()
        assertEquals(refused, open.selfEmergency)
        assertNull(open.error)
        // A save that went well says nothing, and leaves another message alone.
        val saved = SelfEmergencyUiState(savedCount = 1)
        assertNull(saving.withSavedHouseholdEmergency(saved).error)
        assertEquals("An earlier error", saving.copy(error = "An earlier error").withSavedHouseholdEmergency(saved).error)

        val source = Files.readString(
            repositoryFile("android-app/app/src/main/java/za/org/congregationassistant/ui/AppViewModel.kt"),
        )
        val submit = source.substringAfter("fun submitSelfEmergencyInfo(").substringBefore("\n    }\n")
        assertTrue(submit.contains("state = state.withSavedHouseholdEmergency("))
    }

    @Test
    fun `the Reports rows open Field service on the month they count`() {
        val source = Files.readString(
            repositoryFile("android-app/app/src/main/java/za/org/congregationassistant/ui/AppViewModel.kt"),
        )
        val pick = source.substringAfter("    fun pickDueReportsMonth() {", "").substringBefore("\n    }\n")
        val inOrder = listOf(
            "val due = state.adminOverview.numbers?.reports ?: return",
            "state = state.withReportAlertMonth(due.month, due.year, YearMonth.now())",
            // Another month on the page went with that, and an administrator's page does not read as it opens.
            "if (state.fieldService == null) refreshGroupFieldService()",
        ).map(pick::indexOf)
        assertTrue(inOrder.toString(), inOrder.all { it >= 0 } && inOrder == inOrder.sorted())

        val app = Files.readString(
            repositoryFile("android-app/app/src/main/java/za/org/congregationassistant/CongregationAssistantApp.kt"),
        )
        fun picksFirst(from: String, open: String) {
            val row = app.substringAfter(from, "").substringBefore(open)
            assertTrue(from, row.length < 200 && row.contains("viewModel.pickDueReportsMonth()"))
        }
        picksFirst("onOpenReports = openTab(AppTab.FIELD_SERVICE)?.let { open ->", "open()")
        picksFirst("MoreEntry.REPORTS -> {", "selectFromMore(AppTab.FIELD_SERVICE)")
    }

    // ---- The view model --------------------------------------------------------------

    @Test
    fun `the numbers are read quietly after a load, and again after what changes them`() {
        val source = Files.readString(
            repositoryFile("android-app/app/src/main/java/za/org/congregationassistant/ui/AppViewModel.kt"),
        )
        fun body(start: String): String {
            assertTrue(start, source.contains(start))
            return source.substringAfter(start).substringBefore("\n    }\n")
        }
        // Not among the requests of the load, and not for a reload after a schedule edit.
        val load = body("private suspend fun loadConnectedData(")
        assertTrue(load.substringAfter("} finally {").contains("if (!scheduleOnly) readAdminOverview(askOlderPlugin = !automatic)"))
        // What was changed while it ran is not in its answers; what it knows of is not asked for again.
        assertTrue(load.indexOf("val sent = state.adminOverview.changes") in 0 until load.indexOf("loadConnectedDataNow("))
        assertTrue(load.substringAfter("} finally {").contains("if (state.adminOverview.changes > sent) readOutdatedNumbers()"))
        assertFalse(
            source.substringAfter("private suspend fun loadConnectedDataNow(").substringBefore("private suspend fun fetchProfile(")
                .contains("adminOverview("),
        )
        listOf("fun saveAttendance(", "fun saveFieldServiceReports(", "fun submitSelfReport(").forEach { save ->
            assertTrue(save, body(save).contains("readAdminOverview()"))
        }

        val read = body("private fun readAdminOverview(")
        assertTrue(read.contains("session.mode != DeviceMode.ADMIN || state.session?.deviceId != session.deviceId"))
        // An answer for another connection, or for a phone that lost its lock, is dropped.
        val late = read.indexOf("if (answerArrivedTooLate(session)) return@launch")
        assertTrue(late >= 0)
        assertTrue(late < read.indexOf("afterRead(result, sent)"))
        // How many changes it knows of is noted before it goes, not when it answers.
        assertTrue(read.indexOf("val sent = state.adminOverview.changes") in 0 until read.indexOf("viewModelScope.launch {"))
        // It holds nothing up and shows no error.
        listOf("loading = ", "error = ", "notice = ").forEach { assertFalse(it, read.contains(it)) }
    }

    @Test
    fun `every change made here says which numbers it puts out of date`() {
        val source = Files.readString(
            repositoryFile("android-app/app/src/main/java/za/org/congregationassistant/ui/AppViewModel.kt"),
        )
        val schedule = "captureChange(AdminNumber.SCHEDULE, AdminNumber.PUBLISHER_NOTICES)"
        val cards = "captureChange(AdminNumber.CARD_REQUESTS)"
        mapOf(
            "fun saveAttendance(" to "captureChange(AdminNumber.ATTENDANCE) { api.saveAttendance(",
            "fun saveFieldServiceReports(" to "captureChange(AdminNumber.REPORTS) { api.saveFieldService(",
            "fun submitSelfReport(" to "captureChange(AdminNumber.REPORTS) { api.submitSelfReport(",
            "private fun changeNotices(" to "captureChange(AdminNumber.NOTICE_BOARD) { change() }",
            "private fun changeNoticeProposals(" to "captureChange(*numbers, block = change)",
            "fun decideNotice(" to "numbers = arrayOf(AdminNumber.NOTICES_TO_APPROVE)",
            "fun saveHallWeek(" to "captureChange(AdminNumber.HALL_CLEANING) { api.saveHallDuties(",
            "fun fillHallDuties(" to "captureChange(AdminNumber.HALL_CLEANING) { api.fillHallDuties(",
            "fun sendAssignmentNotice(" to "captureChange(AdminNumber.PUBLISHER_NOTICES) { api.sendAssignmentNotice(",
            "fun withdrawAssignmentNotice(" to "captureChange(AdminNumber.PUBLISHER_NOTICES) { api.withdrawAssignmentNotice(",
            "fun markAssignmentNoticeHandled(" to "captureChange(AdminNumber.PUBLISHER_NOTICES) { api.markAssignmentNoticeHandled(",
            "fun decideAuxiliaryPioneer(" to "captureChange(AdminNumber.APPLICATIONS) { api.decideAuxiliaryPioneer(",
            "private fun changeAuxiliaryPioneer(" to "captureChange(AdminNumber.APPLICATIONS) { request() }",
            "fun savePublicTalkDetails(" to "$schedule { api.updatePublicTalkDetails(",
            "fun createPublicTalk(" to "$schedule { api.createPublicTalk(",
            "fun deletePublicTalk(" to "$schedule { api.deletePublicTalk(",
            "private fun writeSpecialEvent(" to "$schedule { write() }",
            // Another conductor answers a "Can't make it?" notice.
            "private fun writeFieldServiceMeeting(" to "captureChange(AdminNumber.PUBLISHER_NOTICES) { write() }",
            "private fun mutateProgramme(" to "$schedule { block() }",
            "fun importProgrammeCsv(" to "if (mode == \"commit\") arrayOf(AdminNumber.SCHEDULE, AdminNumber.PUBLISHER_NOTICES) else emptyArray()",
            "fun requestTerritoryCard(" to "$cards { api.requestTerritory(",
            "fun approveTerritoryRequest(" to "$cards {\n                api.approveTerritoryRequest(",
            "fun declineTerritoryRequest(" to "$cards { api.declineTerritoryRequest(",
            "fun requestPersonalTerritory(" to "$cards { api.requestPersonalTerritory(",
            "private fun <T> territoryServantWrite(" to "$cards { request() }",
            // Requests keeps its number while the schedule is read again, unless that does not answer.
            "private fun executeSwap(" to "reloadAfterScheduleChange(keepNotice = true)",
            "fun undoLastScheduleChange(" to "reloadAfterScheduleChange(keepNotice = true)",
            "fun restoreScheduleRevision(" to "reloadAfterScheduleChange(keepNotice = true)",
        ).forEach { (function, change) ->
            assertTrue(function, source.contains("    $function"))
            assertTrue(function, source.substringAfter("    $function").substringBefore("\n    }\n").contains(change))
        }
        val reload = source.substringAfter("private suspend fun reloadAfterScheduleChange(").substringBefore("\n    }\n")
        val after = listOf(
            "val before = scheduleReads.sent",
            "loadConnectedData(keepNotice = keepNotice, keepError = keepError, scheduleOnly = true)",
            // An older load's answer that came meanwhile is not the one after the change.
            "if (!changed || scheduleReads.shown > before) return",
            "numbersChangedHere(AdminNumber.PUBLISHER_NOTICES)",
            "if (fullLoadsRunning > 0) numbersChangedHere(AdminNumber.SCHEDULE)",
        ).map(reload::indexOf)
        assertTrue(after.toString(), after.all { it >= 0 } && after == after.sorted())
        // Saved or without an answer, and only while it is still this phone's connection.
        val capture = source.substringAfter("private suspend fun <T> captureChange(").substringBefore("\n    }\n")
        assertTrue(capture.contains("result.exceptionOrNull()?.mayHaveBeenSaved() ?: true"))
        assertTrue(capture.contains("if (changed && state.session?.deviceId == deviceId) numbersChangedHere(*numbers)"))
    }

    @Test
    fun `a schedule asked for before the one shown does not take its place`() {
        val reads = ScheduleReadOrder()
        val load = reads.send()
        assertFalse(reads.isOlder(load))
        // A choice is saved while that load waits for its other answers, and its reload comes first.
        val afterChoice = reads.send()
        assertFalse(reads.isOlder(afterChoice))
        reads.show(afterChoice)
        assertTrue(reads.isOlder(load))
        // A later one is taken again, and one that never answered stands in nobody's way.
        val failed = reads.send()
        assertFalse(reads.isOlder(failed))
        assertEquals(afterChoice, reads.shown)
        assertEquals(failed, reads.sent)

        val source = Files.readString(
            repositoryFile("android-app/app/src/main/java/za/org/congregationassistant/ui/AppViewModel.kt"),
        )
        assertTrue(source.contains("val scheduleRead = scheduleReads.send()"))
        // Both loads: an administrator's and a publisher's.
        listOf(
            "val olderSchedule = state.schedule != null && scheduleReads.isOlder(scheduleRead)",
            "if (scheduleLoaded) scheduleReads.show(scheduleRead)",
            // Nor does the load's end undo what was done to the answers it had shown already.
            "olderAssignments || (firstShown?.assignments != null && state.ownAssignments != null) -> state.ownAssignments",
            "scheduleRevision = if (scheduleLoaded && (firstShown?.schedule == null || state.schedule == null)) {",
            "state.messages.takeIf { firstShown != null } ?: it, sent)",
            "schedule = scheduleLoaded,",
        ).forEach { assertEquals(it, 3, source.split(it).size) }
    }

    @Test
    fun `a read notes what was changed here before it is sent`() {
        val source = Files.readString(
            repositoryFile("android-app/app/src/main/java/za/org/congregationassistant/ui/AppViewModel.kt"),
        )
        val noted = "val sent = state.adminOverview.changes"
        mapOf(
            "private suspend fun loadConnectedDataNow(" to "api.",
            "fun refreshRequests(" to "viewModelScope.launch",
            "private suspend fun readCardRequests(" to "api.territoryServant()",
            "private suspend fun reloadTerritoryServant(" to "api.territoryServant()",
            "private fun readMessages(" to "viewModelScope.launch",
            "fun refreshNoticeProposals(" to "viewModelScope.launch",
            "private suspend fun readBoardForProposals(" to "captureRequest",
            "private fun refreshHallDutiesQuietly(" to "viewModelScope.launch",
            "private fun loadAuxiliaryApplications(" to "viewModelScope.launch",
        ).forEach { (function, request) ->
            assertTrue(function, source.contains("    $function"))
            val body = source.substringAfter("    $function").substringBefore("\n    }\n")
            val at = body.indexOf(noted)
            assertTrue(function, at >= 0 && at < body.replace("api.currentSession()", "------------------").indexOf(request))
            assertTrue(function, body.substring(at + noted.length).contains("sent"))
        }
    }

    @Test
    fun `More reads again what failed or was changed here, as it opens`() {
        val source = Files.readString(
            repositoryFile("android-app/app/src/main/java/za/org/congregationassistant/ui/AppViewModel.kt"),
        )
        fun body(start: String) = source.substringAfter("    $start").substringBefore("\n    }\n")
        assertTrue(body("fun openMore() {").substringAfter("if (!state.moreOpen) {").substringBefore("\n        }\n").contains("readOutdatedNumbers(alsoMissed = true)"))
        val again = body("private fun readOutdatedNumbers(")
        listOf(
            "overview.read == AdminOverviewRead.FAILED",
            "overview.outdated(AdminNumber.ATTENDANCE) || overview.outdated(AdminNumber.REPORTS)",
            "overview.outdated(AdminNumber.NOTICES_TO_APPROVE)",
            "if (readAgain && !jobs.isActive(ViewModelJobSlot.ADMIN_OVERVIEW)) readAdminOverview()",
            // A load that is under way asks for what the last one missed itself.
            "if (alsoMissed && fullLoadsRunning == 0) overview.missed else emptySet()",
            "fun again(number: AdminNumber) = overview.outdated(number) || number in missed",
            "if (again(AdminNumber.HALL_CLEANING)) refreshHallDutiesQuietly(session.deviceId)",
            "overview.outdated(AdminNumber.CARD_REQUESTS)",
            "if (again(AdminNumber.NOTICE_BOARD))",
            "readOutdatedSchedule(missed = AdminNumber.SCHEDULE in missed)",
        ).forEach { assertTrue(it, again.contains(it)) }
        val schedule = body("private fun readOutdatedSchedule(")
        assertTrue(schedule.contains("!overview.outdated(AdminNumber.SCHEDULE) && !state.requestsOutdated()"))
        assertTrue(schedule.contains("val onItsWay = fullLoadsRunning > 0 && changesAtLastLoad >= overview.changes"))
    }

    @Test
    fun `what a load asked for and did not get is noted until it is read`() {
        val offline = Result.failure<Any?>(IOException("offline"))
        val refused = Result.failure<Any?>(ApiException(403, "clm_forbidden", "Not allowed."))
        val noRoute = Result.failure<Any?>(ApiException(404, "rest_no_route", "No route."))
        val busy = Result.failure<Any?>(ApiException(503, "unavailable", "Busy."))
        val loaded = Result.success<Any?>("answer")
        fun AppUiState.missed() = adminOverview.missed

        val first = answered.withNumbersMissed(
            AdminNumber.SCHEDULE to loaded,
            AdminNumber.HALL_CLEANING to offline,
            AdminNumber.CARD_REQUESTS to busy,
            AdminNumber.NOTICE_BOARD to refused,
        )
        assertEquals(setOf(AdminNumber.HALL_CLEANING, AdminNumber.CARD_REQUESTS), first.missed())
        // A reload after a schedule change asks for fewer: the others stay as they were.
        val second = first.withNumbersMissed(AdminNumber.SCHEDULE to offline, AdminNumber.HALL_CLEANING to null, AdminNumber.CARD_REQUESTS to noRoute)
        assertEquals(setOf(AdminNumber.SCHEDULE, AdminNumber.HALL_CLEANING), second.missed())
        // Read by itself since, or in a later load.
        assertEquals(setOf(AdminNumber.SCHEDULE), second.withNumbersRead(AdminNumber.HALL_CLEANING).missed())
        assertEquals(emptySet<AdminNumber>(), second.withNumbersMissed(AdminNumber.SCHEDULE to loaded, AdminNumber.HALL_CLEANING to loaded).missed())
    }

    @Test
    fun `leaving More drops the family's answer that is still on its way`() {
        val source = Files.readString(
            repositoryFile("android-app/app/src/main/java/za/org/congregationassistant/ui/AppViewModel.kt"),
        )
        val setter = source.substringAfter("    var state: AppUiState\n", "").substringBefore("\n        }\n")
        assertTrue(setter.contains(".withoutLeftHouseholdEmergency()"))
        assertTrue(setter.contains(".withScheduleStanding()"))
        assertTrue(setter.contains("if (value.selfEmergency != null && shownState.selfEmergency == null) selfEmergencyGeneration += 1"))
        // More opens whatever the bar looks like, and never waits for a screen lock.
        val more = source.substringAfter("    fun openMore() {").substringBefore("\n    }\n")
        assertFalse(more.contains("groupedNavigationSlots"))
        assertFalse(more.contains("return"))
    }

    private fun repositoryFile(relativePath: String): Path {
        val start = Path.of(System.getProperty("user.dir")).toAbsolutePath()
        return generateSequence(start) { it.parent }.map { it.resolve(relativePath) }.first(Files::exists)
    }
}

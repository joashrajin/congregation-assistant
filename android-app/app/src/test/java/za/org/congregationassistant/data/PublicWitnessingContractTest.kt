package za.org.congregationassistant.data

import java.nio.file.Files
import java.time.Instant
import java.time.LocalDate
import java.time.LocalDateTime
import java.time.ZoneId
import kotlinx.coroutines.runBlocking
import org.json.JSONArray
import org.json.JSONObject
import org.junit.Assert.assertEquals
import org.junit.Assert.assertFalse
import org.junit.Assert.assertNotNull
import org.junit.Assert.assertNull
import org.junit.Assert.assertThrows
import org.junit.Assert.assertTrue
import org.junit.Test
import za.org.congregationassistant.notifications.ReminderOccurrenceKey
import za.org.congregationassistant.notifications.witnessingReminderOccurrences
import za.org.congregationassistant.ui.AppTab
import za.org.congregationassistant.ui.AppUiState
import za.org.congregationassistant.ui.MAX_READS_AFTER_CHANGES
import za.org.congregationassistant.ui.NavSlot
import za.org.congregationassistant.ui.PublicWitnessingFilter
import za.org.congregationassistant.ui.PublicWitnessingUiState
import za.org.congregationassistant.ui.WITNESSING_SHIFT_GONE_MESSAGE
import za.org.congregationassistant.ui.WitnessingDifference
import za.org.congregationassistant.ui.WitnessingQuestion
import za.org.congregationassistant.ui.WitnessingRefusal
import za.org.congregationassistant.ui.afterFailedRead
import za.org.congregationassistant.ui.asksForRead
import za.org.congregationassistant.ui.availableTabs
import za.org.congregationassistant.ui.groupedNavigationSlots
import za.org.congregationassistant.ui.inboxDestinationTab
import za.org.congregationassistant.ui.loadKeepsShownAssignments
import za.org.congregationassistant.ui.readAfterLastChange
import za.org.congregationassistant.ui.screens.inboxCategoryLabel
import za.org.congregationassistant.ui.screens.overviewWitnessingShifts
import za.org.congregationassistant.ui.screens.witnessingBlockedText
import za.org.congregationassistant.ui.screens.witnessingNamesText
import za.org.congregationassistant.ui.screens.witnessingPlacesText
import za.org.congregationassistant.ui.screens.witnessingQuestionText
import za.org.congregationassistant.ui.siteTime
import za.org.congregationassistant.ui.withShiftsOnPage
import za.org.congregationassistant.ui.withWitnessingAnswer
import za.org.congregationassistant.ui.withoutPublicWitnessing
import za.org.congregationassistant.ui.witnessingDifference
import za.org.congregationassistant.ui.witnessingProblem
import za.org.congregationassistant.ui.witnessingRefusal
import za.org.congregationassistant.ui.witnessingShiftsShown

/**
 * Public witnessing against contracts/fixtures/mobile-public-witnessing-v1.json, which the
 * plugin's own tests produce: the page, the Overview, reminders, Inbox and every refusal.
 */
class PublicWitnessingContractTest {
    private val fixture = JSONObject(
        Files.readString(MeetingsContractHarness.findRepositoryFile("contracts/fixtures/mobile-public-witnessing-v1.json")),
    )
    private val bundle = JsonCodec.publicWitnessing(fixture.getJSONObject("list").toString())
    private val station = WitnessingShiftKey("123e4567-e89b-42d3-a456-426614174007", "2030-04-10")

    private fun shift(date: String, idEnd: String) = bundle.shifts.single { it.date == date && it.shiftId.endsWith(idEnd) }

    private fun client(requests: MutableList<MobileHttpRequest>, status: Int, body: JSONObject) =
        MeetingsContractHarness.recordingClient(requests) { MobileHttpResponse(status, body.toString()) }

    private fun refusal(error: JSONObject) = ApiException(error.getInt("status"), error.getString("code"), error.getString("message"))

    private fun errors(): List<JSONObject> = fixture.getJSONArray("errors").let { list -> List(list.length()) { list.getJSONObject(it) } }

    private fun assignments(shifts: JSONArray): OwnAssignments = JsonCodec.ownAssignments(
        JSONObject().put("from", "2030-04-08").put("to", "2030-07-08").put("assignments", JSONArray())
            .put("witnessingShifts", shifts).toString(),
    )

    @Test
    fun `the list says what this publisher may see and do`() {
        assertEquals("2030-04-08", bundle.today)
        assertEquals(48, bundle.lateNoticeHours)
        assertEquals(9, bundle.shifts.size)
        val own = shift("2030-04-10", "007")
        assertEquals(station, own.key)
        assertEquals("Station Square", own.locationName)
        assertEquals("1 Rail Road", own.locationAddress)
        assertEquals("The key is at the kiosk.", own.locationNotes)
        assertEquals("Bring the banner.", own.shiftNotes)
        assertTrue(own.booked && own.canCancel && !own.canBook)
        assertEquals("With Daniel Osei", witnessingNamesText(own))
        // The names on every shift, and nothing should WordPress stop sending them one day.
        assertTrue(bundle.shifts.all { it.names != null })
        assertNull(witnessingNamesText(own.copy(names = null)))
        val overlapping = shift("2030-04-10", "00a")
        assertNull(overlapping.locationAddress)
        assertEquals("North", overlapping.groupName)
        assertEquals("You have another shift at this time.", witnessingBlockedText(overlapping))
        assertNull(witnessingBlockedText(shift("2030-04-12", "00d")))
        assertEquals("Full", witnessingPlacesText(shift("2030-04-12", "00d").freePlaces))
        assertEquals("1 free place", witnessingPlacesText(overlapping.freePlaces))
        assertEquals("2 free places", witnessingPlacesText(shift("2030-04-17", "007").freePlaces))
        assertTrue(shift("2030-04-17", "007").away)
    }

    @Test
    fun `the three choices show all shifts, those that can be booked, and the publisher's own`() {
        assertEquals(9, witnessingShiftsShown(bundle.shifts, PublicWitnessingFilter.ALL).size)
        assertEquals(6, witnessingShiftsShown(bundle.shifts, PublicWitnessingFilter.FREE).size)
        assertEquals(listOf(station), witnessingShiftsShown(bundle.shifts, PublicWitnessingFilter.MINE).map { it.key })
    }

    @Test
    fun `a shift that says nothing about names is left out rather than read as nobody`() {
        val list = JSONObject(fixture.getJSONObject("list").toString())
        list.getJSONArray("shifts").getJSONObject(0).remove("names")
        assertEquals(8, JsonCodec.publicWitnessing(list.toString()).shifts.size)
        assertThrows(IllegalArgumentException::class.java) { JsonCodec.publicWitnessing("""{"today":"2030-04-08","lateNoticeHours":48}""") }
    }

    @Test
    fun `booking and cancelling send the date and read the answer`() = runBlocking {
        val requests = mutableListOf<MobileHttpRequest>()
        val booked = client(requests, 200, fixture.getJSONObject("booked")).bookWitnessingShift(station, awayConfirmed = false)
        assertTrue(booked?.booked == true)
        client(requests, 200, fixture.getJSONObject("booked")).bookWitnessingShift(station.copy(date = "2030-04-17"), awayConfirmed = true)
        val cancelled = client(requests, 200, fixture.getJSONObject("cancelled")).cancelWitnessingShift(station)
        assertFalse(cancelled?.booked == true)
        assertNull(client(requests, 200, fixture.getJSONObject("gone")).cancelWitnessingShift(station))
        val route = "https://example.org/wp-json/clm-mobile/v1/public-witnessing/shifts/${station.shiftId}"
        assertEquals(listOf("$route/book", "$route/book", "$route/cancel", "$route/cancel"), requests.map { it.url })
        assertTrue(requests.all { it.method == "POST" })
        val bodies = requests.map { String(it.body, Charsets.UTF_8) }
        assertEquals(MeetingsContractHarness.canonical(fixture.getJSONObject("bookRequest")), bodies[0])
        assertEquals(MeetingsContractHarness.canonical(fixture.getJSONObject("awayRequest")), bodies[1])
        assertEquals(bodies[0], bodies[2])
    }

    @Test
    fun `the list after an answer has the shift as it is now, or not at all`() {
        val cancelled = JsonCodec.witnessingShiftAnswer(fixture.getJSONObject("cancelled").toString())
        val after = bundle.withShift(station, cancelled)
        assertEquals(9, after.shifts.size)
        assertFalse(after.shift(station)?.booked == true)
        // Only that date: the same weekly shift on other days stays.
        val gone = bundle.withShift(station, null)
        assertEquals(8, gone.shifts.size)
        assertNull(gone.shift(station))
        assertEquals("2030-04-17", gone.shift(station.copy(date = "2030-04-17"))?.date)
    }

    @Test
    fun `every refusal shows WordPress's own words`() {
        errors().forEach { error ->
            assertTrue(error.getString("code"), error.getString("code") in WITNESSING_MESSAGE_CODES)
            assertEquals(error.getString("message"), refusal(error).userMessage)
        }
    }

    @Test
    fun `a refusal asks, ends the page, or reads the list again`() {
        val expected = errors().associate { error ->
            error.getString("code") to when (error.getString("code")) {
                WITNESSING_AWAY_CODE -> WitnessingRefusal.ASK_ABOUT_AWAY
                WITNESSING_NOT_APPROVED_CODE -> WitnessingRefusal.END
                else -> WitnessingRefusal.RELOAD
            }
        }
        assertEquals(expected, errors().associate { it.getString("code") to witnessingRefusal(refusal(it)) })
        val gone = ApiException(404, "clm_not_found", "Not found.")
        assertEquals(WitnessingRefusal.RELOAD, witnessingRefusal(gone))
        assertEquals(WITNESSING_SHIFT_GONE_MESSAGE, witnessingProblem(gone))
        assertEquals(WitnessingRefusal.SAY, witnessingRefusal(ApiException(500, "server_error", "Oops")))
        assertEquals(WitnessingRefusal.SAY, witnessingRefusal(java.io.IOException("offline")))
        assertNull(witnessingProblem(java.io.IOException("offline")))
    }

    @Test
    fun `the questions name the shift, and a late cancellation says who is told`() {
        val own = shift("2030-04-10", "007")
        val cancel = witnessingQuestionText(WitnessingQuestion.Cancel(own.key), own, 48)
        assertEquals("Cancel your booking?", cancel.title)
        assertEquals("Cancel my booking", cancel.confirm)
        assertTrue(cancel.text.startsWith("Station Square, "))
        assertFalse("Coordinator" in cancel.text)
        val late = witnessingQuestionText(WitnessingQuestion.Cancel(own.key), own.copy(lateToCancel = true), 48).text
        assertTrue(late, "less than 48 hours" in late && "The Service Overseer and the Coordinator will be told" in late)
        val away = shift("2030-04-17", "007")
        val book = witnessingQuestionText(WitnessingQuestion.BookWhileAway(away.key), away, 48)
        assertEquals("Book during your away dates?", book.title)
        assertEquals("Book anyway", book.confirm)
        assertTrue("You can still book the shift." in book.text)
    }

    @Test
    fun `a started shift says so instead of offering a button`() {
        val own = shift("2030-04-10", "007").copy(canCancel = false)
        assertEquals("This shift has started.", witnessingBlockedText(own))
        val open = shift("2030-04-17", "007").copy(canBook = false)
        assertEquals("This shift has started.", witnessingBlockedText(open))
        assertEquals("Nobody else is booked yet.", witnessingNamesText(own.copy(names = emptyList())))
    }

    @Test
    fun `the Overview shows every one of the publisher's own shifts from today, by date and time`() {
        val sent = JSONArray()
        val first = fixture.getJSONArray("witnessingShifts").getJSONObject(0)
        listOf("2030-05-08", "2030-04-07", "2030-04-24", "2030-04-10", "2030-05-01", "2030-04-17").forEach { date ->
            sent.put(JSONObject(first.toString()).put("date", date))
        }
        sent.put(
            JSONObject(first.toString()).put("shiftId", "123e4567-e89b-42d3-a456-426614174099")
                .put("date", "2030-04-17").put("startTime", "07:00").put("endTime", "08:30"),
        )
        val shown = overviewWitnessingShifts(assignments(sent), LocalDate.parse("2030-04-08"))
        assertEquals(
            listOf(
                "2030-04-10 09:30", "2030-04-17 07:00", "2030-04-17 09:30", "2030-04-24 09:30", "2030-05-01 09:30", "2030-05-08 09:30",
            ),
            shown.map { "${it.date} ${it.startTime}" },
        )
        assertEquals(emptyList<OwnWitnessingShift>(), overviewWitnessingShifts(null, LocalDate.parse("2030-04-08")))
        assertEquals(emptyList<OwnWitnessingShift>(), overviewWitnessingShifts(assignments(sent), null))
    }

    @Test
    fun `the Overview's shifts follow what WordPress answers on the page at once`() {
        val booked = assignments(fixture.getJSONArray("witnessingShifts"))
        val own = booked.witnessingShifts.single()
        val answer = JsonCodec.witnessingShiftAnswer(fixture.getJSONObject("booked").toString())
        // Booked here, or booked already: once either way, as the next read says it.
        assertEquals(listOf(own), booked.copy(witnessingShifts = emptyList()).withWitnessingAnswer(station, answer)?.witnessingShifts)
        assertEquals(listOf(own), booked.withWitnessingAnswer(station, answer)?.witnessingShifts)
        // Cancelled, or no longer there: only that date goes.
        val nextWeek = own.copy(date = "2030-04-17")
        val two = booked.copy(witnessingShifts = listOf(own, nextWeek))
        val cancelled = JsonCodec.witnessingShiftAnswer(fixture.getJSONObject("cancelled").toString())
        assertEquals(listOf(nextWeek), two.withWitnessingAnswer(station, cancelled)?.witnessingShifts)
        assertEquals(listOf(nextWeek), two.withWitnessingAnswer(station, null)?.witnessingShifts)
        // Assignments that were never read stay unknown.
        assertNull((null as OwnAssignments?).withWitnessingAnswer(station, answer))
    }

    @Test
    fun `a load leaves the assignments shown when the shifts changed after it was sent`() {
        val shown = assignments(fixture.getJSONArray("witnessingShifts"))
        assertFalse(loadKeepsShownAssignments(shown, scheduleIsOlder = false, shiftsChanged = false))
        assertTrue(loadKeepsShownAssignments(shown, scheduleIsOlder = false, shiftsChanged = true))
        assertTrue(loadKeepsShownAssignments(shown, scheduleIsOlder = true, shiftsChanged = false))
        // With nothing to keep, an older answer is better than none.
        assertFalse(loadKeepsShownAssignments(null, scheduleIsOlder = true, shiftsChanged = true))
    }

    @Test
    fun `assignments read while the shifts changed are read again, but not without end`() = runBlocking {
        var changes = 0
        var reads = 0
        suspend fun read(changingDuring: Set<Int>, answer: (Int) -> String? = { "answer $it" }): String? {
            reads = 0
            return readAfterLastChange({ changes }) {
                reads += 1
                if (reads in changingDuring) changes += 1
                answer(reads)
            }
        }
        assertEquals("answer 1", read(emptySet()))
        assertEquals(1, reads)
        // The first answer may be from before the change, even when it failed.
        assertEquals("answer 2", read(setOf(1)))
        assertEquals("answer 2", read(setOf(1)) { if (it == 1) null else "answer $it" })
        assertEquals(2, reads)
        // A failure is not tried again by itself.
        assertNull(read(emptySet()) { null })
        assertEquals(1, reads)
        assertNull(read((1..100).toSet()))
        assertEquals(MAX_READS_AFTER_CHANGES, reads)
    }

    @Test
    fun `the page's own shifts are the ones the assignments have`() {
        val morning = LocalDateTime.parse("2030-04-08T08:00")
        val same = assignments(fixture.getJSONArray("witnessingShifts"))
        assertEquals(same.witnessingShifts, same.withShiftsOnPage(bundle).witnessingShifts)
        assertNull(witnessingDifference(bundle, same, morning))
        // Assignments that were never read say nothing to compare with.
        assertNull(witnessingDifference(bundle, null, morning))
    }

    @Test
    fun `what an overseer changed is seen on the page, whatever part of the shift it is`() {
        val morning = LocalDateTime.parse("2030-04-08T08:00")
        val same = assignments(fixture.getJSONArray("witnessingShifts"))
        val own = same.witnessingShifts.single()
        val nextWeek = own.copy(date = "2030-04-17")
        assertEquals(
            WitnessingDifference(onlyOnPage = setOf(own), onlyInAssignments = emptySet()),
            witnessingDifference(bundle, same.copy(witnessingShifts = emptyList()), morning),
        )
        assertEquals(
            WitnessingDifference(onlyOnPage = emptySet(), onlyInAssignments = setOf(nextWeek)),
            witnessingDifference(bundle, same.copy(witnessingShifts = listOf(nextWeek, own)), morning),
        )
        listOf(
            own.copy(startTime = "09:00"), own.copy(endTime = "11:30"), own.copy(locationName = "Library"),
            own.copy(locationAddress = null), own.copy(away = true),
        ).forEach { before ->
            val shown = same.copy(witnessingShifts = listOf(before))
            assertEquals(
                WitnessingDifference(onlyOnPage = setOf(own), onlyInAssignments = setOf(before)),
                witnessingDifference(bundle, shown, morning),
            )
            assertNull(witnessingDifference(bundle, shown.withShiftsOnPage(bundle), morning))
        }
    }

    @Test
    fun `a shift that is over is no difference, on either side`() {
        val same = assignments(fixture.getJSONArray("witnessingShifts"))
        val own = same.witnessingShifts.single()
        val today = bundle.copy(today = own.date)
        val without = today.copy(shifts = today.shifts.filterNot { it.booked })
        val yesterday = same.copy(witnessingShifts = listOf(own, own.copy(date = "2030-04-09")))
        val underWay = LocalDateTime.parse("2030-04-10T10:59:59")
        val over = LocalDateTime.parse("2030-04-10T11:00")
        // Until it ends a shift of today that is gone from the page was cancelled.
        assertNotNull(witnessingDifference(without, same, underWay))
        assertNull(witnessingDifference(without, same, over))
        assertNull(witnessingDifference(today, same.copy(witnessingShifts = emptyList()), over))
        assertNull(witnessingDifference(today, yesterday, underWay))
    }

    @Test
    fun `a difference that a read left is not read for again`() {
        val morning = LocalDateTime.parse("2030-04-08T08:00")
        val same = assignments(fixture.getJSONArray("witnessingShifts"))
        val own = same.witnessingShifts.single()
        // The page has no such shift, and GET /assignments keeps sending it.
        val unread = own.copy(date = "2030-04-17")
        val left = witnessingDifference(bundle, same.copy(witnessingShifts = listOf(own, unread)), morning)
        assertTrue(left.asksForRead(null))
        assertFalse(left.asksForRead(left))
        assertFalse((null as WitnessingDifference?).asksForRead(left))
        // Another change beside it is a new one.
        val more = witnessingDifference(bundle, same.copy(witnessingShifts = listOf(unread)), morning)
        assertTrue(more.asksForRead(left))
    }

    @Test
    fun `the time compared with is the congregation's`() {
        val now = Instant.parse("2030-04-10T22:30:00Z")
        val phone = ZoneId.of("America/New_York")
        val plain = assignments(fixture.getJSONArray("witnessingShifts"))
        assertEquals(LocalDateTime.parse("2030-04-10T18:30"), plain.siteTime(now, phone))
        assertEquals(LocalDateTime.parse("2030-04-10T18:30"), (null as OwnAssignments?).siteTime(now, phone))
        val overview = RemoteAssignmentOverview(
            contractVersion = 1,
            generatedAt = "2030-04-10T22:30:00Z",
            timezone = "Africa/Johannesburg",
            today = "2030-04-11",
            weekStart = "2030-04-08",
            weekEnd = "2030-04-14",
            revision = "r1",
            items = emptyList(),
        )
        assertEquals(LocalDateTime.parse("2030-04-11T00:30"), plain.copy(overview = overview).siteTime(now, phone))
    }

    @Test
    fun `assignments that could not be read keep their shifts unless the same load says not approved`() {
        val shown = assignments(fixture.getJSONArray("witnessingShifts"))
        val approved = DeviceProfile(
            deviceId = "device-1",
            mode = DeviceMode.PARTICIPANT,
            scopes = listOf("assignments:self", "session:self"),
            participant = ParticipantIdentity("p-1", "Daniel Osei"),
            accessExpiresAt = "2030-05-01 00:00:00",
            refreshExpiresAt = "2030-05-01 00:00:00",
            publicWitnessing = true,
        )
        assertEquals(shown, shown.afterFailedRead(approved))
        // GET /me failed too, or the phone is offline: nothing says the approval is gone.
        assertEquals(shown, shown.afterFailedRead(null))
        assertEquals(shown.copy(witnessingShifts = emptyList()), shown.afterFailedRead(approved.copy(publicWitnessing = false)))
        assertNull((null as OwnAssignments?).afterFailedRead(approved.copy(publicWitnessing = false)))
    }

    @Test
    fun `an older plugin sends no own shifts, and a broken one is left out`() {
        val plain = JSONObject().put("from", "2030-04-08").put("to", "2030-07-08").put("assignments", JSONArray())
        assertTrue(JsonCodec.ownAssignments(plain.toString()).witnessingShifts.isEmpty())
        val sent = JSONArray(fixture.getJSONArray("witnessingShifts").toString())
        sent.put(JSONObject(sent.getJSONObject(0).toString()).put("date", "2030-02-30"))
        val own = assignments(sent).witnessingShifts.single()
        assertEquals("Station Square", own.locationName)
        assertEquals("1 Rail Road", own.locationAddress)
        assertFalse(own.away)
    }

    @Test
    fun `each own shift has its own reminder`() {
        assertEquals(
            listOf(ReminderOccurrenceKey("public_witnessing:${station.shiftId}:2030-04-10", LocalDate.parse("2030-04-10"))),
            witnessingReminderOccurrences(assignments(fixture.getJSONArray("witnessingShifts"))),
        )
    }

    @Test
    fun `an approved publisher has the page under More, however few pages they have`() {
        val scopes = listOf("assignments:self", "session:self")
        val approved = availableTabs(scopes, canUsePublicWitnessing = true)
        assertTrue(AppTab.PUBLIC_WITNESSING in approved)
        assertEquals(listOf(AppTab.PUBLIC_WITNESSING, AppTab.SETTINGS), NavSlot.MORE.availableTabs(approved))
        val others = availableTabs(scopes, canUsePublicWitnessing = false)
        assertFalse(AppTab.PUBLIC_WITNESSING in others)
        assertEquals(listOf(AppTab.SETTINGS), NavSlot.MORE.availableTabs(others))
        assertEquals(groupedNavigationSlots(others), groupedNavigationSlots(approved))
    }

    @Test
    fun `an Inbox item about the publisher's own shift opens the page`() {
        val tabs = listOf(AppTab.ASSIGNMENTS, AppTab.FIELD_SERVICE, AppTab.PUBLIC_WITNESSING, AppTab.SETTINGS)
        listOf("assigned", "changed", "cancelled").forEach { kind ->
            assertEquals(AppTab.PUBLIC_WITNESSING, inboxDestinationTab("field_service", tabs, AppTab.SETTINGS, kind = "public_witnessing_$kind"))
        }
        // No longer approved, or somebody else's place to fill in WordPress: the Overview, not the reports.
        val without = tabs - AppTab.PUBLIC_WITNESSING
        assertEquals(AppTab.ASSIGNMENTS, inboxDestinationTab("field_service", without, AppTab.SETTINGS, kind = "public_witnessing_cancelled"))
        assertEquals(AppTab.ASSIGNMENTS, inboxDestinationTab("field_service", tabs, AppTab.SETTINGS, kind = "public_witnessing_late_cancel"))
        assertEquals(AppTab.FIELD_SERVICE, inboxDestinationTab("field_service", tabs, AppTab.SETTINGS, kind = "field_service_report_missing"))
        assertEquals("Public witnessing", inboxCategoryLabel("public_witnessing"))
    }

    @Test
    fun `losing the approval ends the page and takes the shifts off the Overview`() {
        val state = AppUiState(
            publicWitnessing = PublicWitnessingUiState(bundle = bundle),
            ownAssignments = assignments(fixture.getJSONArray("witnessingShifts")),
        ).withoutPublicWitnessing("You are not approved for public witnessing. Ask the Service Overseer.")
        assertNull(state.publicWitnessing)
        assertTrue(state.ownAssignments?.witnessingShifts?.isEmpty() == true)
        assertEquals("You are not approved for public witnessing. Ask the Service Overseer.", state.error)
    }
}

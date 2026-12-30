package za.org.congregationassistant.data

import java.io.File
import java.io.IOException
import java.lang.reflect.Modifier
import java.time.LocalDate
import kotlinx.coroutines.runBlocking
import org.json.JSONArray
import org.json.JSONObject
import org.junit.Assert.assertEquals
import org.junit.Assert.assertFalse
import org.junit.Assert.assertNotNull
import org.junit.Assert.assertNull
import org.junit.Assert.assertSame
import org.junit.Assert.assertThrows
import org.junit.Assert.assertTrue
import org.junit.Test
import za.org.congregationassistant.ui.AppSession
import za.org.congregationassistant.ui.AppTab
import za.org.congregationassistant.ui.AppUiState
import za.org.congregationassistant.ui.PIONEER_CREDIT_LIMIT_PATTERN
import za.org.congregationassistant.ui.PIONEER_CREDIT_THIS_MONTH_PATTERN
import za.org.congregationassistant.ui.PIONEER_HOURS_UPDATE_MESSAGE
import za.org.congregationassistant.ui.PioneerHoursSummary
import za.org.congregationassistant.ui.PioneerHoursSummaryUiState
import za.org.congregationassistant.ui.PioneerHoursUiState
import za.org.congregationassistant.ui.PioneerSummaryAnswers
import za.org.congregationassistant.ui.appDialogOpen
import za.org.congregationassistant.ui.canChange
import za.org.congregationassistant.ui.canUsePioneerHours
import za.org.congregationassistant.ui.asksAuxiliaryPioneerHours
import za.org.congregationassistant.ui.canChooseMonthGoal
import za.org.congregationassistant.ui.hasNoMonthLeft
import za.org.congregationassistant.ui.pioneerHoursAreStale
import za.org.congregationassistant.ui.pioneerHoursNeedFreshProfile
import za.org.congregationassistant.ui.goalCardSummary
import za.org.congregationassistant.ui.monthCredit
import za.org.congregationassistant.ui.pioneerMonthCredit
import za.org.congregationassistant.ui.pioneerMonthCreditIsStale
import za.org.congregationassistant.ui.pioneerHoursAfterChange
import za.org.congregationassistant.ui.pioneerHoursAfterLoad
import za.org.congregationassistant.ui.pioneerHoursSummaryAfterChange
import za.org.congregationassistant.ui.pioneerHoursSummaryAfterLoad
import za.org.congregationassistant.ui.pioneerSummaryReadAfterLoad
import za.org.congregationassistant.ui.refusesPioneerHours
import za.org.congregationassistant.ui.screens.PIONEER_ASSIGNMENT_LABEL
import za.org.congregationassistant.ui.screens.PIONEER_CHOOSE_ASSIGNMENT_MESSAGE
import za.org.congregationassistant.ui.screens.PIONEER_CREDIT_EMPTY_MESSAGE
import za.org.congregationassistant.ui.screens.PIONEER_CREDIT_HOURS_HEADING
import za.org.congregationassistant.ui.screens.PIONEER_DAY_LABEL_CREDIT_ONLY_PATTERN
import za.org.congregationassistant.ui.screens.PIONEER_DAY_LABEL_CREDIT_PATTERN
import za.org.congregationassistant.ui.screens.PIONEER_DAY_LABEL_EMPTY_PATTERN
import za.org.congregationassistant.ui.screens.PIONEER_DAY_LABEL_PATTERN
import za.org.congregationassistant.ui.screens.PIONEER_MONTH_TOTALS_PATTERN
import za.org.congregationassistant.ui.screens.PioneerDayFields
import za.org.congregationassistant.ui.screens.PioneerHoursDraft
import za.org.congregationassistant.ui.screens.PioneerHoursView
import za.org.congregationassistant.ui.screens.entryOn
import za.org.congregationassistant.ui.screens.pioneerShownMonths
import za.org.congregationassistant.ui.screens.pioneerChosenCreditKind
import za.org.congregationassistant.ui.screens.pioneerCreditEntries
import za.org.congregationassistant.ui.screens.pioneerCreditTotals
import za.org.congregationassistant.ui.screens.pioneerDayFields
import za.org.congregationassistant.ui.screens.pioneerDefaultCreditKind
import za.org.congregationassistant.ui.screens.pioneerDayFieldsAfterPick
import za.org.congregationassistant.ui.screens.pioneerDuration
import za.org.congregationassistant.ui.screens.pioneerEntryRange
import za.org.congregationassistant.ui.screens.pioneerEntrySummary
import za.org.congregationassistant.ui.screens.pioneerHoursDraft
import za.org.congregationassistant.ui.screens.pioneerHoursField
import za.org.congregationassistant.ui.screens.pioneerLatestEnterableDate
import za.org.congregationassistant.ui.screens.pioneerMinutes
import za.org.congregationassistant.ui.screens.pioneerMinutesField
import za.org.congregationassistant.ui.screens.pioneerMonthCreditHint
import za.org.congregationassistant.ui.screens.pioneerMonthEntryRange
import za.org.congregationassistant.ui.screens.pioneerMonthProgress
import za.org.congregationassistant.ui.screens.pioneerProgressLabel
import za.org.congregationassistant.ui.screens.pioneerRemainingLabel
import za.org.congregationassistant.ui.screens.pioneerServiceYearLabel
import za.org.congregationassistant.ui.screens.pioneerYearProgress
import za.org.congregationassistant.ui.withChange

/**
 * A regular pioneer's own day-by-day hours, against contracts/fixtures/mobile-pioneer-hours-v1.json,
 * the fixture the plugin and the iPhone/iPad web app are tested with too: what GET /me says,
 * what the phone reads and sends, and what its screen does with each answer. No scope is
 * added for it, and the log is never kept on the phone.
 */
class PioneerHoursContractTest {
    private val harness = MeetingsContractHarness("contracts/fixtures/mobile-pioneer-hours-v1.json")
    private val fixture = harness.fixture
    private val limits = fixture.getJSONObject("limits")
    private val overview = requireNotNull(JsonCodec.pioneerHours(fixture.getJSONObject("overview").toString()))

    // ---- GET /me ---------------------------------------------------------------------

    @Test
    fun `GET me says whether the phone's publisher is a regular pioneer, and only true counts`() {
        assertTrue(JsonCodec.profile(me("meEligible")).pioneerHours)
        assertFalse(fixture.getJSONObject("meNotEligible").has("pioneerHours"))
        assertFalse(JsonCodec.profile(me("meNotEligible")).pioneerHours)
        // Anything but true reads as "no", and never fails the profile.
        listOf(false, JSONObject.NULL, "true", 1, JSONObject()).forEach { value ->
            val raw = JSONObject(me("meEligible")).put("pioneerHours", value).toString()
            assertFalse(value.toString(), JsonCodec.profile(raw).pioneerHours)
        }
        // An administrator phone linked to a regular pioneer is told the same way.
        val admin = JSONObject(me("meEligible"))
            .put("mode", "admin")
            .put("scopes", JSONArray(listOf("schedule:read", "assignments:self", "field-service:read")))
            .toString()
        assertTrue(JsonCodec.profile(admin, expectedMode = DeviceMode.ADMIN).pioneerHours)
    }

    @Test
    fun `the entry point needs the flag and the existing own-reports scope, and no new scope`() {
        val profile = JsonCodec.profile(me("meEligible"))
        val session = AppSession(deviceId = profile.deviceId, mode = DeviceMode.PARTICIPANT, scopes = profile.scopes)

        assertTrue(AppUiState(session = session, profile = profile).canUsePioneerHours())
        assertFalse(AppUiState(session = session, profile = profile.copy(pioneerHours = false)).canUsePioneerHours())
        assertFalse(AppUiState(session = session, profile = JsonCodec.profile(me("meNotEligible"))).canUsePioneerHours())
        assertFalse(
            AppUiState(session = session, profile = profile.copy(scopes = listOf("schedule:read"))).canUsePioneerHours(),
        )
        assertFalse(AppUiState(session = session).canUsePioneerHours())

        assertEquals("assignments:self", fixture.getString("scope"))
        assertTrue(fixture.getString("scope") in JsonCodec.KNOWN_SERVER_SCOPES)
        assertTrue(JsonCodec.KNOWN_SERVER_SCOPES.none { "pioneer" in it || "auxiliary" in it || "hours" in it })
    }

    // ---- GET /pioneer-hours ----------------------------------------------------------

    @Test
    fun `a service year is read as twelve months from September with WordPress's totals`() {
        val json = fixture.getJSONObject("overview")

        assertEquals(json.getInt("serviceYear"), overview.serviceYear)
        assertEquals(listOf(2027, 2026), overview.serviceYears)
        assertEquals(limits.getInt("yearGoalHours"), overview.yearGoalHours)
        assertEquals(limits.getInt("monthGoalHours"), overview.monthGoalHours)
        assertEquals(limits.getInt("monthCreditLimitHours"), overview.monthCreditLimitHours)
        assertEquals(LocalDate.parse(fixture.getString("today")), overview.today)
        assertEquals(12, overview.months.size)
        assertEquals(listOf(9, 10, 11, 12, 1, 2, 3, 4, 5, 6, 7, 8), overview.months.map(PioneerHoursMonth::month))
        assertEquals(listOf(2026, 2026, 2026, 2026) + List(8) { 2027 }, overview.months.map(PioneerHoursMonth::year))
        assertEquals(json.getInt("totalMinutes"), overview.totalMinutes)
        assertEquals(json.getInt("totalCreditMinutes"), overview.totalCreditMinutes)
        // Every month and day is what the fixture holds, in its order.
        val monthsJson = json.getJSONArray("months")
        overview.months.forEachIndexed { index, month ->
            val expected = monthsJson.getJSONObject(index)
            assertEquals(expected.getInt("minutes"), month.minutes)
            assertEquals(expected.getInt("creditMinutes"), month.creditMinutes)
            val entries = expected.getJSONArray("entries")
            assertEquals(entries.length(), month.entries.size)
            month.entries.forEachIndexed { at, entry ->
                val day = entries.getJSONObject(at)
                assertEquals(
                    PioneerHoursEntry(
                        date = LocalDate.parse(day.getString("date")),
                        minutes = day.getInt("minutes"),
                        creditMinutes = day.getInt("creditMinutes"),
                        note = day.getString("note"),
                        creditKind = if (day.isNull("creditKind")) null else day.getString("creditKind"),
                    ),
                    entry,
                )
                // Credit time and its assignment come together, or neither.
                assertEquals(entry.creditMinutes > 0, entry.creditKind != null)
            }
        }
        assertEquals("Letter writing with Zoë’s group", overview.months[2].entries.single().note)

        val previous = requireNotNull(JsonCodec.pioneerHours(fixture.getJSONObject("overviewPreviousYear").toString()))
        assertEquals(2026, previous.serviceYear)
        assertEquals(LocalDate.parse("2026-08-29"), previous.months.last().entries.single().date)
        assertEquals(510, previous.totalMinutes)
        assertEquals(limits.getInt("monthCreditLimitHours"), previous.monthCreditLimitHours)
    }

    @Test
    fun `not a regular pioneer is an answer with nothing else in it, not an error`() {
        val raw = fixture.getJSONObject("notEligible")

        assertEquals(setOf("contractVersion", "eligible"), raw.keys().asSequence().toSet())
        assertNull(JsonCodec.pioneerHours(raw.toString()))
    }

    @Test
    fun `an answer that does not hold together is refused whole`() {
        fun changed(change: (JSONObject) -> Unit): String = harness.copy(fixture.getJSONObject("overview")).also(change).toString()
        fun december(json: JSONObject): JSONObject = json.getJSONArray("months").getJSONObject(3)
        val broken = listOf(
            changed { it.put("contractVersion", 2) },
            changed { it.put("eligible", "yes") },
            changed { it.remove("serviceYears") },
            changed { it.put("serviceYears", JSONArray(listOf(2026, 2025))) },
            changed { it.getJSONArray("months").remove(11) },
            changed { december(it).put("month", 11) },
            changed { december(it).getJSONArray("entries").getJSONObject(0).put("date", "2026-11-30") },
            changed { december(it).getJSONArray("entries").getJSONObject(0).put("date", "2026-12-05") },
            changed { december(it).getJSONArray("entries").getJSONObject(0).put("minutes", limits.getInt("maxMinutes") + 1) },
            changed { december(it).getJSONArray("entries").getJSONObject(0).put("creditMinutes", -1) },
            changed { december(it).getJSONArray("entries").getJSONObject(0).put("minutes", "120") },
            changed { december(it).getJSONArray("entries").getJSONObject(0).put("note", "x".repeat(limits.getInt("noteMaxLength") + 1)) },
            changed { it.put("totalMinutes", -1) },
            changed { it.put("today", "13 December") },
        )
        broken.forEach { raw ->
            assertThrows(raw.take(80), IllegalArgumentException::class.java) { JsonCodec.pioneerHours(raw) }
        }
        // A note that fills the limit, or is missing, still reads.
        val full = changed { december(it).getJSONArray("entries").getJSONObject(0).put("note", "ë".repeat(limits.getInt("noteMaxLength"))) }
        assertEquals(limits.getInt("noteMaxLength"), requireNotNull(JsonCodec.pioneerHours(full)).months[3].entries[0].note.length)
        val none = changed { december(it).getJSONArray("entries").getJSONObject(0).put("note", JSONObject.NULL) }
        assertEquals("", requireNotNull(JsonCodec.pioneerHours(none)).months[3].entries[0].note)
    }

    @Test
    fun `the limits are the plugin's`() {
        assertEquals(limits.getInt("maxMinutes"), MAX_PIONEER_DAY_MINUTES)
        assertEquals(limits.getInt("noteMaxLength"), MAX_PIONEER_HOURS_NOTE_CODE_POINTS)
    }

    // ---- What the phone sends --------------------------------------------------------

    @Test
    fun `the year is asked for with or without serviceYear, signed, on the fixture's route`() = runBlocking {
        val requests = mutableListOf<MobileHttpRequest>()
        val client = harness.client(requests) { MobileHttpResponse(200, fixture.getJSONObject("overview").toString()) }

        assertEquals(overview, client.pioneerHours())
        assertEquals(overview, client.pioneerHours(serviceYear = 2027))

        assertEquals("GET", harness.route("read").getString("method"))
        assertEquals(harness.url("read"), requests[0].url)
        assertEquals("${harness.url("read")}?serviceYear=2027", requests[1].url)
        requests.forEach { request ->
            assertEquals("GET", request.method)
            assertEquals(0, request.body.size)
        }
        assertEquals(
            listOf("serviceYear", "auxiliary", "totals"),
            harness.route("read").getJSONArray("query").let { q -> List(q.length()) { q.getString(it) } },
        )
        // A regular pioneer's request never carries auxiliary: it is what it was before plugin 0.1.269.
        assertTrue(requests.none { it.url.contains("auxiliary") })
    }

    @Test
    fun `an auxiliary pioneer's months are asked for with auxiliary=1, and only when GET me said so`() = runBlocking {
        val requests = mutableListOf<MobileHttpRequest>()
        val client = harness.client(requests) { MobileHttpResponse(200, fixture.getJSONObject("auxiliaryOverview").toString()) }
        val asked = fixture.getJSONObject("auxiliaryReadRequest").getJSONObject("query")
        assertEquals(setOf("auxiliary"), asked.keys().asSequence().toSet())

        val aux = requireNotNull(client.pioneerHours(auxiliary = true))
        client.pioneerHours(serviceYear = 2027, auxiliary = true)

        assertTrue(aux.isAuxiliary)
        assertEquals("${harness.url("read")}?auxiliary=${asked.getString("auxiliary")}", requests[0].url)
        assertEquals("${harness.url("read")}?auxiliary=1&serviceYear=2027", requests[1].url)
        requests.forEach { request ->
            assertEquals("GET", request.method)
            assertEquals(0, request.body.size)
        }

        // The view model sends it for exactly the publisher GET /me names with pioneerHoursAuxiliary.
        val session = AppSession(deviceId = "device", mode = DeviceMode.PARTICIPANT, scopes = listOf("schedule:read", "assignments:self"))
        fun state(name: String) = AppUiState(session = session, profile = JsonCodec.profile(me(name)))
        assertTrue(state("meAuxiliary").asksAuxiliaryPioneerHours())
        assertTrue(state("meAuxiliaryReadOnly").asksAuxiliaryPioneerHours())
        assertFalse(state("meEligible").asksAuxiliaryPioneerHours())
        assertFalse(state("meNotEligible").asksAuxiliaryPioneerHours())
        assertFalse(AppUiState(session = session).asksAuxiliaryPioneerHours())
        // Both keys at once is not something WordPress sends; a regular pioneer's request would win.
        val both = state("meEligible").let { it.copy(profile = it.profile?.copy(pioneerHoursAuxiliary = true)) }
        assertFalse(both.asksAuxiliaryPioneerHours())
        val load = source("ui/AppViewModel.kt").substringAfter("private fun loadPioneerHours(session: MobileSession, serviceYear: Int?) {")
            .substringBefore("fun savePioneerHours(")
        assertTrue(load.indexOf("val auxiliary = state.asksAuxiliaryPioneerHours()") in 0 until load.indexOf("viewModelScope.launch"))
        assertTrue(load.contains("readPioneerHours(session, serviceYear, auxiliary, totals) ?: return@launch"))
        assertTrue(source("ui/AppViewModel.kt").contains("val result = captureRequest { api.pioneerHours(serviceYear, auxiliary, totals) }"))

        // An app from before plugin 0.1.269 never sends it and is answered "no log", which reads as that.
        val older = fixture.getJSONObject("olderClients").getJSONObject("readWithoutAuxiliary")
        assertEquals(fixture.getJSONObject("notEligible").toString(), older.toString())
        assertNull(JsonCodec.pioneerHours(older.toString()))
    }

    @Test
    fun `a regular pioneer who became an auxiliary pioneer keeps Pioneer hours after a no-log answer`() {
        val aux = requireNotNull(JsonCodec.pioneerHours(fixture.getJSONObject("auxiliaryOverview").toString()))
        val noLog = Result.success(JsonCodec.pioneerHours(fixture.getJSONObject("notEligible").toString()))
        val forbidden = Result.failure<PioneerHoursYear?>(refusal("notEligible"))

        // Asked as a regular pioneer and answered "no log", either way WordPress says it: GET /me is read again.
        assertTrue(pioneerHoursNeedFreshProfile(askedByMode = false, result = noLog))
        assertTrue(pioneerHoursNeedFreshProfile(askedByMode = false, result = forbidden))
        // Asked with auxiliary=1: WordPress already looked at both, so its answer stands.
        assertFalse(pioneerHoursNeedFreshProfile(askedByMode = true, result = noLog))
        assertFalse(pioneerHoursNeedFreshProfile(askedByMode = true, result = forbidden))
        // A log, or a failure that says nothing about the publisher, is no reason to ask.
        assertFalse(pioneerHoursNeedFreshProfile(askedByMode = false, result = Result.success(aux)))
        assertFalse(pioneerHoursNeedFreshProfile(askedByMode = false, result = Result.failure(IOException("offline"))))
        assertFalse(pioneerHoursNeedFreshProfile(askedByMode = false, result = Result.failure(refusal("creditNotAllowed"))))

        // Only a fresh GET /me that names him an auxiliary pioneer sends auxiliary=1.
        assertTrue(JsonCodec.profile(me("meAuxiliary")).asksAuxiliaryPioneerHours())
        assertTrue(JsonCodec.profile(me("meAuxiliaryReadOnly")).asksAuxiliaryPioneerHours())
        assertFalse(JsonCodec.profile(me("meEligible")).asksAuxiliaryPioneerHours())
        assertFalse(JsonCodec.profile(me("meNotEligible")).asksAuxiliaryPioneerHours())

        // The read after "Credit hours are for regular pioneers only" goes through the same load,
        // which reads GET /me, takes its flags and asks again before the entry point can go.
        val load = source("ui/AppViewModel.kt").substringAfter("private fun loadPioneerHours(session: MobileSession, serviceYear: Int?) {")
            .substringBefore("fun savePioneerHours(")
        val asked = load.indexOf("val result = readPioneerHours(session, serviceYear, auxiliary, totals) ?: return@launch")
        assertTrue(asked in 0 until load.indexOf(".withoutPioneerHoursEntryIf(notEligible)"))
        val read = load.substringAfter("private suspend fun readPioneerHours(")
        val steps = listOf(
            "val result = captureRequest { api.pioneerHours(serviceYear, auxiliary, totals) }",
            "if (!pioneerHoursNeedFreshProfile(auxiliary || totals, result)) return result",
            "val fresh = captureRequest { api.profile() }",
            "val auxiliaryNow = fresh.getOrNull()?.asksAuxiliaryPioneerHours() == true",
            "val totalsNow = fresh.getOrNull()?.asksPioneerHoursTotals() == true",
            "if (!auxiliaryNow && !totalsNow) return result",
            "pioneerHoursAuxiliary = auxiliaryNow,",
            "return readPioneerHours(session, serviceYear, auxiliaryNow, totalsNow)",
        ).map(read::indexOf)
        assertTrue(steps.toString(), steps.none { it < 0 })
        assertEquals(steps.sorted(), steps)
        // Each answer is checked against the connection before it is used: the log's and GET /me's.
        assertEquals(2, Regex("answerArrivedTooLate\\(session\\)\\) return null").findAll(read).count())
        // auxiliary=1 is asked for nowhere in the view model without GET /me's word.
        assertEquals(0, source("ui/AppViewModel.kt").split("auxiliary = true)").size - 1)
        val change = source("ui/AppViewModel.kt").substringAfter("private fun changePioneerHours(")
            .substringBefore("private fun AppUiState.withoutPioneerHoursEntryIf(")
        assertTrue(change.contains("if (result.exceptionOrNull().pioneerHoursAreStale()) reloadPioneerHours()"))
    }

    @Test
    fun `an auxiliary pioneer's goal is saved with exactly goalHours, to its own month`() = runBlocking {
        val requests = mutableListOf<MobileHttpRequest>()
        val client = harness.client(requests) { MobileHttpResponse(200, fixture.getJSONObject("auxiliarySaveGoalResponse").toString()) }
        val request = fixture.getJSONObject("auxiliarySaveGoalRequest")
        val body = request.getJSONObject("body")
        val period = request.getString("period")

        val change = client.savePioneerHoursGoal(
            year = period.substringBefore("-").toInt(),
            month = period.substringAfter("-").toInt(),
            goalHours = body.getInt("goalHours"),
        )

        assertEquals("PUT", harness.route("saveGoal").getString("method"))
        assertEquals("/clm-mobile/v1/pioneer-hours/goal/{period}", harness.route("saveGoal").getString("path"))
        harness.assertWrite(requests.single(), "saveGoal", body, id = period)
        assertTrue(requests.single().url.endsWith("/pioneer-hours/goal/2026-12"))
        val sent = JSONObject(String(requests.single().body))
        assertEquals(setOf("goalHours"), sent.keys().asSequence().toSet())
        assertEquals(30, sent.getInt("goalHours"))
        assertEquals(2027, change.serviceYear)
        assertTrue(change.month.approved)
        assertEquals(body.getInt("goalHours"), change.month.goalHours)
        assertEquals(360, change.totalMinutes)

        // A one-digit month is sent with two digits, and nothing that is not a month or a goal leaves the phone.
        client.savePioneerHoursGoal(2027, 4, 15)
        assertTrue(requests.last().url.endsWith("/pioneer-hours/goal/2027-04"))
        listOf(Triple(2027, 0, 15), Triple(2027, 13, 15), Triple(1999, 4, 15), Triple(2027, 4, 0), Triple(2027, 4, -15)).forEach { (y, m, goal) ->
            assertThrows("$y-$m $goal", IllegalArgumentException::class.java) { runBlocking { client.savePioneerHoursGoal(y, m, goal) } }
        }
        assertEquals(2, requests.size)
    }

    @Test
    fun `a day is saved with exactly the fixture's four keys, to its own date`() = runBlocking {
        val requests = mutableListOf<MobileHttpRequest>()
        val client = harness.client(requests) { MobileHttpResponse(200, fixture.getJSONObject("saveResponse").toString()) }
        val request = fixture.getJSONObject("saveRequest")
        val body = request.getJSONObject("body")

        val change = client.savePioneerHours(
            PioneerHoursInput(
                date = LocalDate.parse(request.getString("date")),
                minutes = body.getInt("minutes"),
                creditMinutes = body.getInt("creditMinutes"),
                note = body.getString("note"),
            ),
        )

        harness.assertWrite(requests.single(), "save", body, id = request.getString("date"))
        val sent = JSONObject(String(requests.single().body))
        assertEquals(setOf("minutes", "creditMinutes", "creditKind", "note"), sent.keys().asSequence().toSet())
        // A day without credit time names no assignment: the key is there and null.
        assertTrue(body.isNull("creditKind") && sent.isNull("creditKind"))
        assertEquals(2027, change.serviceYear)
        assertEquals(3, change.month.entries.size)
        assertEquals(1200, change.totalMinutes)
    }

    @Test
    fun `credit hours are saved with their assignment`() = runBlocking {
        val requests = mutableListOf<MobileHttpRequest>()
        val client = harness.client(requests) { MobileHttpResponse(200, fixture.getJSONObject("saveCreditResponse").toString()) }
        val request = fixture.getJSONObject("saveCreditRequest")
        val body = request.getJSONObject("body")

        val change = client.savePioneerHours(
            PioneerHoursInput(
                date = LocalDate.parse(request.getString("date")),
                minutes = body.getInt("minutes"),
                creditMinutes = body.getInt("creditMinutes"),
                note = body.getString("note"),
                creditKind = body.getString("creditKind"),
            ),
        )

        harness.assertWrite(requests.single(), "save", body, id = request.getString("date"))
        assertEquals("ldc", JSONObject(String(requests.single().body)).getString("creditKind"))
        val saved = change.month.entries.single { it.date == LocalDate.parse(request.getString("date")) }
        assertEquals(PioneerHoursEntry(saved.date, 60, 120, "Kingdom Hall roof", "ldc"), saved)
        assertEquals(360, change.totalCreditMinutes)
        // The credit view adds up the days it shows: this save moves LDC from 3 to 5 hours.
        assertEquals(
            listOf("ldc" to 300, "assembly" to 60),
            pioneerCreditTotals(overview.withChange(change)).map { it.kind to it.minutes },
        )
    }

    @Test
    fun `a day is removed with DELETE and no body`() = runBlocking {
        val requests = mutableListOf<MobileHttpRequest>()
        val client = harness.client(requests) { MobileHttpResponse(200, fixture.getJSONObject("deleteResponse").toString()) }
        val date = fixture.getJSONObject("deleteRequest").getString("date")

        val change = client.deletePioneerHours(LocalDate.parse(date))

        val sent = requests.single()
        assertEquals("DELETE", harness.route("delete").getString("method"))
        assertEquals("DELETE", sent.method)
        assertEquals(harness.url("delete", date), sent.url)
        assertEquals(0, sent.body.size)
        assertEquals(0, harness.route("delete").getJSONArray("bodyKeys").length())
        assertEquals(listOf(LocalDate.parse("2026-12-05")), change.month.entries.map(PioneerHoursEntry::date))
    }

    @Test
    fun `carry forward posts year and month and parses the carried minutes and target month`() = runBlocking {
        val requests = mutableListOf<MobileHttpRequest>()
        val client = harness.client(requests) { MobileHttpResponse(200, fixture.getJSONObject("carryForwardResponse").toString()) }
        val body = fixture.getJSONObject("carryForwardRequest").getJSONObject("body")

        val result = client.carryForwardPioneerHours(body.getInt("year"), body.getInt("month"))

        harness.assertWrite(requests.single(), "carryForward", body)
        assertEquals(30, result.carriedMinutes)
        assertEquals(LocalDate.parse("2026-12-01"), result.targetDate)
        assertEquals(2027, result.change.serviceYear)
        assertEquals(150, result.change.month.minutes)
        // Moved, not added: the service year holds what it held before.
        assertEquals(1050, result.change.totalMinutes)
        assertEquals(30, result.change.month.entries.first().minutes)

        assertThrows(IllegalArgumentException::class.java) { runBlocking { client.carryForwardPioneerHours(2026, 0) } }
        assertThrows(IllegalArgumentException::class.java) { runBlocking { client.carryForwardPioneerHours(2026, 13) } }
        Unit
    }

    @Test
    fun `nothing that WordPress would refuse is sent`() {
        val requests = mutableListOf<MobileHttpRequest>()
        val client = harness.client(requests) { MobileHttpResponse(200, "{}") }
        val day = LocalDate.parse("2026-12-13")
        listOf(
            PioneerHoursInput(day, 0, 0, ""),
            PioneerHoursInput(day, limits.getInt("maxMinutes") + 1, 0, ""),
            PioneerHoursInput(day, 60, -1, ""),
            PioneerHoursInput(day, 60, 0, "x".repeat(limits.getInt("noteMaxLength") + 1)),
            // Credit time without its assignment, an assignment without credit time, and no kind at all.
            PioneerHoursInput(day, 60, 30, ""),
            PioneerHoursInput(day, 60, 0, "", creditKind = "ldc"),
            PioneerHoursInput(day, 60, 30, "", creditKind = "LDC work"),
        ).forEach { input ->
            assertThrows(input.toString(), IllegalArgumentException::class.java) { runBlocking { client.savePioneerHours(input) } }
        }
        assertThrows(IllegalArgumentException::class.java) { runBlocking { client.pioneerHours(serviceYear = 20267) } }
        assertTrue(requests.isEmpty())
    }

    @Test
    fun `each refusal reaches the screen with WordPress's own sentence`() {
        val refusals = fixture.getJSONObject("refusals")
        refusals.keys().forEach { name ->
            val refusal = refusals.getJSONObject(name)
            val requests = mutableListOf<MobileHttpRequest>()
            val client = harness.client(requests) { MobileHttpResponse(refusal.getInt("status"), refusal.getJSONObject("body").toString()) }

            val error = assertThrows(name, ApiException::class.java) {
                runBlocking { client.savePioneerHours(PioneerHoursInput(LocalDate.parse("2026-12-13"), 60, 0, "")) }
            }

            assertEquals(refusal.getInt("status"), error.status)
            assertEquals(refusal.getJSONObject("body").getString("code"), error.code)
            // Every refusal about the hours themselves is shown as WordPress words it. One about the
            // phone (no publisher) or a malformed request keeps the app's general sentence.
            val general = name in setOf("noPerson", "invalidMinutes", "invalidCreditKind", "creditKindWithoutCredit")
            assertEquals(name, !general, refusal.getJSONObject("body").getString("message") == error.userMessage)
            assertTrue(error.userMessage.isNotBlank())
            assertEquals(name == "notEligible", error.refusesPioneerHours())
            assertEquals(name == "creditLimit", error.pioneerMonthCreditIsStale())
        }
    }

    // ---- The screen's state ----------------------------------------------------------

    @Test
    fun `a saved or removed day replaces its month and the totals, in its own service year only`() {
        val saved = JsonCodec.pioneerHoursChange(fixture.getJSONObject("saveResponse").toString())
        val after = overview.withChange(saved)

        assertEquals(saved.month, after.months[3])
        assertEquals(overview.months.take(3), after.months.take(3))
        assertEquals(overview.months.drop(4), after.months.drop(4))
        assertEquals(1200, after.totalMinutes)
        assertEquals(240, after.totalCreditMinutes)
        assertEquals("Cart witnessing", after.entryOn(LocalDate.parse("2026-12-13"))?.note)

        val removed = JsonCodec.pioneerHoursChange(fixture.getJSONObject("deleteResponse").toString())
        val without = overview.withChange(removed)
        assertNull(without.entryOn(LocalDate.parse("2026-12-02")))
        assertEquals(930, without.totalMinutes)

        // The other service year's screen is left as it is.
        val previous = requireNotNull(JsonCodec.pioneerHours(fixture.getJSONObject("overviewPreviousYear").toString()))
        assertSame(previous, previous.withChange(saved))
        // An answer without the congregation's date is no answer.
        val undated = harness.copy(fixture.getJSONObject("saveResponse")).also { it.remove("today") }.toString()
        assertThrows(IllegalArgumentException::class.java) { JsonCodec.pioneerHoursChange(undated) }
        // A month outside its service year is no answer.
        val stray = harness.copy(fixture.getJSONObject("saveResponse")).put("serviceYear", 2026).toString()
        assertThrows(IllegalArgumentException::class.java) { JsonCodec.pioneerHoursChange(stray) }
    }

    @Test
    fun `the congregation's date is taken from every answer, so a screen left open overnight offers the new day`() {
        val today = LocalDate.parse("2026-12-13")
        assertEquals(today, JsonCodec.pioneerHoursChange(fixture.getJSONObject("saveResponse").toString()).today)
        assertEquals(today, JsonCodec.pioneerHoursChange(fixture.getJSONObject("deleteResponse").toString()).today)

        // Opened on the 12th and still open on the 13th: the 13th cannot be entered yet ...
        val stale = overview.copy(today = LocalDate.parse("2026-12-12"))
        assertEquals(LocalDate.parse("2026-12-12"), pioneerEntryRange(stale)?.endInclusive)
        // ... until any save or removal answers, in either service year.
        listOf("saveResponse", "deleteResponse").forEach { name ->
            val change = JsonCodec.pioneerHoursChange(fixture.getJSONObject(name).toString())
            assertEquals(name, today, stale.withChange(change).today)
            assertEquals(name, today, pioneerEntryRange(stale.withChange(change))?.endInclusive)
            val open = PioneerHoursUiState(year = stale, saving = true)
            assertEquals(name, today, pioneerHoursAfterChange(open, Result.success(change), "done") { "unused" }.year?.today)
        }
        val previous = requireNotNull(JsonCodec.pioneerHours(fixture.getJSONObject("overviewPreviousYear").toString()))
        val otherYear = previous.copy(today = LocalDate.parse("2026-12-12"))
            .withChange(JsonCodec.pioneerHoursChange(fixture.getJSONObject("saveResponse").toString()))
        assertEquals(today, otherYear.today)
        assertEquals(previous.months, otherYear.months)
        assertEquals(previous.totalMinutes, otherYear.totalMinutes)

        // Back in the app with the screen open, the shown year is read again, on every return.
        val viewModel = source("ui/AppViewModel.kt")
        val resume = viewModel.substringAfter("fun onResume() {").substringBefore("fun selectTab(")
        assertTrue(
            resume.indexOf("refreshOpenPioneerHours()") in
                resume.indexOf("blockInsecureAdminAccess(session.mode) {") until resume.indexOf("shouldRefreshOnResume("),
        )
        val refresh = viewModel.substringAfter("private fun refreshOpenPioneerHours() {").substringBefore("fun reloadPioneerHours() {")
        assertTrue(refresh.contains("val current = state.pioneerHours ?: return"))
        assertTrue(refresh.contains("reloadPioneerHours()"))
        val reload = viewModel.substringAfter("fun reloadPioneerHours() {").substringBefore("fun selectPioneerServiceYear(")
        assertTrue(reload.contains("loadPioneerHours(session, current.requestedYear)"))
        // Save waits while that read runs, instead of doing nothing when tapped.
        val dialog = source("ui/screens/PioneerHoursDialog.kt")
        assertTrue(dialog.contains("loading = state.loading,"))
        assertTrue(dialog.contains("enabled = !saving && !loading && !needsKind && monthCredit?.allowed != false,"))
    }

    @Test
    fun `an answer asked for before the screen was closed is not shown on the one opened after it`() {
        val viewModel = source("ui/AppViewModel.kt")
        val close = viewModel.substringAfter("fun closePioneerHours() {").substringBefore("fun dismissPioneerHoursResult()")
        assertTrue(close.indexOf("pioneerHoursGeneration += 1") in 0 until close.indexOf("state = state.copy(pioneerHours = null)"))
        val load = viewModel.substringAfter("private fun loadPioneerHours(session: MobileSession, serviceYear: Int?) {")
            .substringBefore("fun savePioneerHours(")
        // Numbered before the request leaves, checked before the answer touches the screen.
        assertTrue(load.indexOf("val generation = ++pioneerHoursGeneration") in 0 until load.indexOf("viewModelScope.launch"))
        val check = load.indexOf("if (generation != pioneerHoursGeneration) return@launch")
        val asked = load.indexOf("readPioneerHours(session, serviceYear, auxiliary, totals) ?: return@launch")
        assertTrue(asked >= 0)
        assertTrue(check in asked until load.indexOf("state.pioneerHours ?: return@launch"))
        // Every read goes through it: opening, Try again, the other service year, back in the app.
                // The only other read is the report form's own, which never writes state.pioneerHours.
        val reportPrefill = viewModel.substringAfter("suspend fun loadPioneerHoursForReport(")
            .substringBefore("suspend fun carryForwardPioneerHoursForReport(")
        assertFalse(reportPrefill.contains("pioneerHours ="))
        assertEquals(1, Regex("api\\.pioneerHours\\(").findAll(reportPrefill).count())
        assertEquals(2, Regex("api\\.pioneerHours\\(").findAll(viewModel).count())
    }

    @Test
    fun `a new day starts empty, and a day that already has hours shows them`() {
        val today = LocalDate.parse("2026-12-13")
        val saved = requireNotNull(overview.entryOn(LocalDate.parse("2026-12-02")))
        val savedFields = pioneerDayFields(saved)
        assertEquals(PioneerDayFields(), pioneerDayFields(null))
        assertEquals(pioneerHoursField(saved.minutes), savedFields.hours)
        assertEquals(pioneerMinutesField(saved.minutes), savedFields.minutes)
        assertEquals(saved.note, savedFields.note)
        assertNull(savedFields.creditKind)
        // A day with credit time shows its assignment; picking a day with none forgets it again.
        val credit = requireNotNull(overview.entryOn(LocalDate.parse("2026-12-05")))
        assertEquals("ldc", pioneerDayFields(credit).creditKind)
        assertEquals(PioneerDayFields(), pioneerDayFieldsAfterPick(typed = pioneerDayFields(credit), previous = credit, picked = null))
        assertEquals("ldc", pioneerDayFieldsAfterPick(typed = PioneerDayFields(), previous = null, picked = credit).creditKind)

        // The form opened on a day with hours; another day with none is picked: nothing of the
        // first day's hours, credit or note stays in the fields.
        assertNull(overview.entryOn(today))
        assertEquals(PioneerDayFields(), pioneerDayFieldsAfterPick(typed = savedFields, previous = saved, picked = overview.entryOn(today)))
        // Picking a day that has hours shows them, whatever was in the fields.
        assertEquals(savedFields, pioneerDayFieldsAfterPick(typed = PioneerDayFields(), previous = null, picked = saved))
        assertEquals(savedFields, pioneerDayFieldsAfterPick(typed = PioneerDayFields(hours = "5"), previous = null, picked = saved))
        // What was typed for a new day stays when only the day is corrected.
        val typed = PioneerDayFields(hours = "2", minutes = "30", note = "Letters")
        assertEquals(typed, pioneerDayFieldsAfterPick(typed = typed, previous = null, picked = null))
        assertEquals(typed, pioneerDayFieldsAfterPick(typed = typed, previous = saved, picked = null))
        assertEquals(PioneerDayFields(), pioneerDayFieldsAfterPick(typed = PioneerDayFields(), previous = null, picked = null))

        val dialog = source("ui/screens/PioneerHoursDialog.kt")
        val form = dialog.substringAfter("private fun PioneerEntryDialog(").substringBefore("internal data class PioneerDayFields(")
        assertTrue(form.contains("val start = pioneerDayFields(existing ?: year.entryOn(initialDate))"))
        assertTrue(form.contains("previous = date?.let(year::entryOn),"))
        assertTrue(form.contains("picked = year.entryOn(picked),"))
        assertFalse(form.contains("year.entryOn(picked)?.let"))
        assertTrue(form.contains("This day already has hours. Saving replaces them."))
    }

    @Test
    fun `a load shows the year, a calm note for an older plugin or a lost status, or the error with what was shown`() {
        val loading = PioneerHoursUiState(loading = true)

        val shown = pioneerHoursAfterLoad(loading, Result.success(overview)) { "unused" }
        assertEquals(overview, shown.year)
        assertEquals(2027, shown.requestedYear)
        assertFalse(shown.loading || shown.needsUpdate || shown.notEligible)

        val notEligible = pioneerHoursAfterLoad(loading, Result.success(null)) { "unused" }
        assertTrue(notEligible.notEligible)
        assertNull(notEligible.year)

        val older = pioneerHoursAfterLoad(loading, Result.failure(ApiException(404, "rest_no_route", "No route"))) { "unused" }
        assertTrue(older.needsUpdate)
        assertNull(older.error)

        // Switching years failed: last year stays on screen, and Try again asks for it again.
        val switching = shown.copy(requestedYear = 2026, loading = true)
        val failed = pioneerHoursAfterLoad(switching, Result.failure(IOException("offline"))) { "Could not reach the congregation server." }
        assertEquals(overview, failed.year)
        assertEquals(2027, failed.requestedYear)
        assertEquals("Could not reach the congregation server.", failed.error)
        assertFalse(failed.loading)
    }

    @Test
    fun `a change closes its form once, and a refusal stays in it`() {
        val open = PioneerHoursUiState(year = overview, saving = true)
        val saved = JsonCodec.pioneerHoursChange(fixture.getJSONObject("saveResponse").toString())

        val done = pioneerHoursAfterChange(open, Result.success(saved), "Hours saved for 13 December 2026.") { "unused" }
        assertEquals(1, done.savedCount)
        assertEquals("Hours saved for 13 December 2026.", done.saved)
        assertNull(done.saveError)
        assertFalse(done.saving)
        assertEquals(1200, done.year?.totalMinutes)

        val future = refusal("futureDate")
        val refused = pioneerHoursAfterChange(open, Result.failure(future), "unused") { (it as ApiException).userMessage }
        assertEquals(0, refused.savedCount)
        assertEquals("You cannot enter hours for a day that has not come yet.", refused.saveError)
        assertEquals(overview, refused.year)

        // No longer a regular pioneer: the log leaves the screen.
        val lost = pioneerHoursAfterChange(open, Result.failure(refusal("notEligible")), "unused") { "unused" }
        assertTrue(lost.notEligible)
        assertNull(lost.year)

        val older = pioneerHoursAfterChange(open, Result.failure(ApiException(404, "rest_no_route", "No route")), "unused") { "unused" }
        assertEquals(PIONEER_HOURS_UPDATE_MESSAGE, older.saveError)
    }

    @Test
    fun `the open screen holds back Android's own questions, and leaves with the connection`() {
        val session = AppSession(deviceId = "dev-ruth", mode = DeviceMode.PARTICIPANT, scopes = listOf("schedule:read", "assignments:self"))

        assertFalse(AppUiState(session = session).appDialogOpen())
        assertFalse(
            AppUiState(session = session, pioneerHoursSummary = PioneerHoursSummaryUiState(overview.goalCardSummary())).appDialogOpen(),
        )
        assertTrue(AppUiState(session = session, pioneerHours = PioneerHoursUiState(year = overview)).appDialogOpen())
        assertNull(AppUiState().pioneerHours)
        assertNull(AppUiState().pioneerHoursSummary)
    }

    @Test
    fun `the Field service goal card keeps only this month's total, never the days or notes`() {
        val previous = requireNotNull(JsonCodec.pioneerHours(fixture.getJSONObject("overviewPreviousYear").toString()))
        val month = requireNotNull(pioneerMonthProgress(overview))
        val kept = overview.goalCardSummary()
        assertEquals(
            PioneerHoursSummary(overview.today.year, overview.today.monthValue, month.doneMinutes, month.goalMinutes),
            kept,
        )
        assertFalse(kept.auxiliary)
        assertTrue(kept.approved)
        // The whole of what is held: five numbers and three yes/no answers. No entry, date or note has a field to sit in.
        assertEquals(
            setOf("year", "month", "doneMinutes", "goalMinutes", "auxiliary", "approved", "totalsOnly", "creditMinutes"),
            PioneerHoursSummary::class.java.declaredFields.filterNot { Modifier.isStatic(it.modifiers) }.map { it.name }.toSet(),
        )
        assertEquals(
            setOf("month", "failed"),
            PioneerHoursSummaryUiState::class.java.declaredFields.filterNot { Modifier.isStatic(it.modifiers) }.map { it.name }.toSet(),
        )
        // A year that does not list the congregation's month counts as nothing logged in it.
        assertEquals(0, overview.copy(months = emptyList()).goalCardSummary().doneMinutes)

        val loaded = PioneerHoursSummaryUiState(kept)
        assertEquals(loaded, pioneerHoursSummaryAfterLoad(null, Result.success(overview)))
        // The previous service year does not hold the running month.
        assertSame(loaded, pioneerHoursSummaryAfterLoad(loaded, Result.success(previous), currentYearAsked = false))
        assertNull(pioneerHoursSummaryAfterLoad(null, Result.success(previous), currentYearAsked = false))
        // Not a regular pioneer (any more): nothing is kept.
        assertNull(pioneerHoursSummaryAfterLoad(loaded, Result.success(null)))
        assertNull(pioneerHoursSummaryAfterLoad(loaded, Result.failure(refusal("notEligible"))))

        // Not read yet (null) is not the same as a read that failed, and neither is a month of 0.
        val failedFirst = pioneerHoursSummaryAfterLoad(null, Result.failure(IOException("offline")))
        assertEquals(PioneerHoursSummaryUiState(month = null, failed = true), failedFirst)
        assertEquals(
            PioneerHoursSummaryUiState(month = null, failed = true),
            pioneerHoursSummaryAfterLoad(null, Result.failure(ApiException(404, "rest_no_route", "No route"))),
        )
        // A later failure keeps the total an earlier read brought, marked; the next success clears the mark.
        val stale = pioneerHoursSummaryAfterLoad(loaded, Result.failure(IOException("offline")))
        assertEquals(loaded.copy(failed = true), stale)
        assertEquals(loaded, pioneerHoursSummaryAfterLoad(stale, Result.success(overview)))
        assertEquals(loaded, pioneerHoursSummaryAfterLoad(failedFirst, Result.success(overview)))
        // The screen's read of last service year failing says nothing about this month.
        assertSame(loaded, pioneerHoursSummaryAfterLoad(loaded, Result.failure(IOException("offline")), currentYearAsked = false))
        assertNull(pioneerHoursSummaryAfterLoad(null, Result.failure(IOException("offline")), currentYearAsked = false))

        // Saving a day in the current service year updates the total, even when none was read yet.
        val saved = JsonCodec.pioneerHoursChange(fixture.getJSONObject("saveResponse").toString())
        val currentOpen = PioneerHoursUiState(year = overview, saving = true)
        val afterSave = pioneerHoursAfterChange(currentOpen, Result.success(saved), "Hours saved.") { "unused" }
        val expected = PioneerHoursSummaryUiState(requireNotNull(afterSave.year).goalCardSummary())
        assertEquals(expected, pioneerHoursSummaryAfterChange(null, Result.success(saved), afterSave))
        assertEquals(expected, pioneerHoursSummaryAfterChange(stale, Result.success(saved), afterSave))
        // A refused save leaves it.
        val refusedSave = Result.failure<PioneerHoursChange>(IOException("offline"))
        val afterRefused = pioneerHoursAfterChange(currentOpen, refusedSave, "unused") { "unused" }
        assertSame(loaded, pioneerHoursSummaryAfterChange(loaded, refusedSave, afterRefused))

        // A change in the previous service year cannot touch the running month.
        val previousOpen = PioneerHoursUiState(year = previous, saving = true)
        val previousResult = Result.success(saved.copy(serviceYear = previous.serviceYear))
        val afterPrevious = pioneerHoursAfterChange(previousOpen, previousResult, "Hours saved.") { "unused" }
        assertSame(loaded, pioneerHoursSummaryAfterChange(loaded, previousResult, afterPrevious))

        // Becoming ineligible clears it.
        val lost = pioneerHoursAfterChange(currentOpen, Result.failure(refusal("notEligible")), "unused") { "unused" }
        assertNull(pioneerHoursSummaryAfterChange(loaded, Result.failure(refusal("notEligible")), lost))
    }

    @Test
    fun `the goal card's answer is not dropped when the screen opens or closes, and an old one never replaces a newer`() {
        // The page asks (1); Pioneer hours is opened before the answer (2) and closed again.
        // Both answers are this connection's current log: the card takes them, whatever the screen did.
        var answers = PioneerSummaryAnswers()
        val page = answers.next()
        val screen = answers.next()
        assertTrue(answers.accepts(page, success = true))
        assertTrue(answers.accepts(screen, success = true))

        // Out of order: the older answer arrives last and is not shown over the newer one.
        answers = PioneerSummaryAnswers()
        val first = answers.next()
        val second = answers.next()
        assertTrue(answers.accepts(second, success = true))
        assertFalse(answers.accepts(first, success = true))
        assertFalse(answers.accepts(first, success = false))

        // A newer read that failed does not hide an older one that then succeeds, but an older
        // failure never replaces a newer failure or success.
        answers = PioneerSummaryAnswers()
        val slow = answers.next()
        val failing = answers.next()
        assertTrue(answers.accepts(failing, success = false))
        assertTrue(answers.accepts(slow, success = true))
        answers = PioneerSummaryAnswers()
        val early = answers.next()
        val late = answers.next()
        assertTrue(answers.accepts(late, success = false))
        assertFalse(answers.accepts(early, success = false))

        // A day saved after a read was sent: that read's answer may predate the save.
        answers = PioneerSummaryAnswers()
        val beforeSave = answers.next()
        answers.changed()
        assertFalse(answers.accepts(beforeSave, success = true))
        assertTrue(answers.accepts(answers.next(), success = true))
    }

    @Test
    fun `a read on its way is counted until it ends, however it ends`() {
        val answers = PioneerSummaryAnswers()
        assertFalse(answers.awaiting)
        val first = answers.next()
        val second = answers.next()
        assertTrue(answers.awaiting)
        answers.accepts(first, success = false)
        answers.answered()
        assertTrue(answers.awaiting)
        // The second never reaches the card (another connection's answer, say): it still ends.
        assertTrue(second > first)
        answers.answered()
        assertFalse(answers.awaiting)
        answers.answered()
        assertFalse(answers.awaiting)
        answers.next()
        assertTrue(answers.awaiting)
    }

    @Test
    fun `a schedule-only reload reads the goal card's month only when the card would wait for nothing`() {
        val profile = JsonCodec.profile(me("meEligible"))
        val session = AppSession(deviceId = profile.deviceId, mode = DeviceMode.PARTICIPANT, scopes = profile.scopes)
        val page = AppUiState(session = session, profile = profile, tab = AppTab.FIELD_SERVICE)
        val read = PioneerHoursSummaryUiState(overview.goalCardSummary())

        // GET /me newly offers the log while Field service is open: the card says "Loading",
        // so the one read is sent, unless one is already on its way.
        assertTrue(page.pioneerSummaryReadAfterLoad(scheduleOnly = true, readOnItsWay = false))
        assertFalse(page.pioneerSummaryReadAfterLoad(scheduleOnly = true, readOnItsWay = true))
        // Read before, or read and failed (the card says so and offers a refresh): no request.
        assertFalse(page.copy(pioneerHoursSummary = read).pioneerSummaryReadAfterLoad(scheduleOnly = true, readOnItsWay = false))
        assertFalse(
            page.copy(pioneerHoursSummary = PioneerHoursSummaryUiState(failed = true))
                .pioneerSummaryReadAfterLoad(scheduleOnly = true, readOnItsWay = false),
        )
        // Never when GET /me does not offer the log, and never on another page.
        assertFalse(
            page.copy(profile = profile.copy(pioneerHours = false))
                .pioneerSummaryReadAfterLoad(scheduleOnly = true, readOnItsWay = false),
        )
        assertFalse(page.copy(tab = AppTab.SETTINGS).pioneerSummaryReadAfterLoad(scheduleOnly = true, readOnItsWay = false))

        // A full load with the page open reads it as before (and drops a kept total when the
        // log is no longer offered); on another page it does not.
        assertTrue(page.copy(pioneerHoursSummary = read).pioneerSummaryReadAfterLoad(scheduleOnly = false, readOnItsWay = true))
        assertTrue(
            page.copy(profile = profile.copy(pioneerHours = false))
                .pioneerSummaryReadAfterLoad(scheduleOnly = false, readOnItsWay = false),
        )
        assertFalse(page.copy(tab = AppTab.SETTINGS).pioneerSummaryReadAfterLoad(scheduleOnly = false, readOnItsWay = false))

        // More has the month's hours as a row's number, whatever is under it: a refresh there reads
        // them again, and so does the load that first says the publisher has them.
        val more = page.copy(tab = AppTab.ASSIGNMENTS, moreOpen = true)
        assertTrue(more.copy(pioneerHoursSummary = read).pioneerSummaryReadAfterLoad(scheduleOnly = false, readOnItsWay = false))
        assertTrue(more.pioneerSummaryReadAfterLoad(scheduleOnly = true, readOnItsWay = false))
        assertFalse(more.copy(moreOpen = false).pioneerSummaryReadAfterLoad(scheduleOnly = false, readOnItsWay = false))
        // Coming back to the app goes by the same rule.
        val resume = File(System.getProperty("user.dir"), "src/main/java/za/org/congregationassistant/ui/AppViewModel.kt")
            .readText().substringAfter("    fun onResume() {").substringBefore("\n    }\n")
        assertTrue(resume.contains("if (state.showsPioneerHoursSummary()) loadPioneerHoursSummary()"))
    }

    @Test
    fun `the view model gives the goal card its answer before the screen's check, and both loads ask for a missing one`() {
        val source = File(System.getProperty("user.dir"), "src/main/java/za/org/congregationassistant/ui/AppViewModel.kt")
            .readText()
        val load = source.substringAfter("private fun loadPioneerHours(session: MobileSession, serviceYear: Int?) {")
            .substringBefore("fun savePioneerHours(")
        val sent = load.indexOf("val summaryRequest = pioneerSummaryAnswers.next()")
        val launched = load.indexOf("viewModelScope.launch {")
        // The read gives null for another connection's answer (readPioneerHours checks each one).
        val connectionGuard = load.indexOf("val result = readPioneerHours(session, serviceYear, auxiliary, totals) ?: return@launch")
        val cardTakes = load.indexOf("if (pioneerSummaryAnswers.accepts(summaryRequest, success = result.isSuccess)) {")
        val cardWritten = load.indexOf("state = state.copy(pioneerHoursSummary = summary)")
        val screenGuard = load.indexOf("if (generation != pioneerHoursGeneration) return@launch")
        val ended = load.indexOf("} finally {")
        // Numbered when sent; another connection's answer never reaches the card; the card is
        // written before the check that drops an answer because the screen opened or closed.
        listOf(sent, launched, connectionGuard, cardTakes, cardWritten, screenGuard, ended).let { order ->
            assertTrue(order.toString(), order.none { it < 0 })
            assertEquals(order.sorted(), order)
        }
        assertEquals(1, Regex("readPioneerHours\\(session, serviceYear, auxiliary, totals\\) \\?: return@launch").findAll(load).count())
        assertTrue(load.substringAfter("private suspend fun readPioneerHours(").contains("if (answerArrivedTooLate(session)) return null"))
        assertEquals(1, Regex("generation != pioneerHoursGeneration").findAll(load).count())
        // Every read that was counted is counted off again, whichever return ended it.
        assertTrue(load.substringAfter("} finally {").contains("pioneerSummaryAnswers.answered()"))

        // A saved or removed day makes the card newer than every read still on its way.
        val change = source.substringAfter("private fun changePioneerHours(")
            .substringBefore("private fun AppUiState.withoutPioneerHoursEntryIf(")
        val changeGuard = change.indexOf("if (answerArrivedTooLate(session)) return@launch")
        val changed = change.indexOf("if (result.isSuccess) pioneerSummaryAnswers.changed()")
        val changeWritten = change.indexOf("state = state.copy(pioneerHours = after, pioneerHoursSummary = summary)")
        assertTrue(changeGuard >= 0)
        assertTrue(changeGuard < changed)
        assertTrue(changed < changeWritten)

        // The page's own read is skipped unless GET /me offers the log.
        val summary = source.substringAfter("private fun loadPioneerHoursSummary() {").substringBefore("fun openPioneerHours()")
        assertTrue(summary.indexOf("if (!state.canUsePioneerHours()) {") in 0 until summary.indexOf("loadPioneerHours(session"))

        // Both loads (administrator and participant) end by asking, a schedule-only one included.
        val ask = "if (state.pioneerSummaryReadAfterLoad(scheduleOnly, pioneerSummaryAnswers.awaiting)) loadPioneerHoursSummary()"
        val adminLoad = source.substringAfter("private suspend fun loadConnectedDataNow(")
            .substringBefore("private suspend fun loadParticipantData(")
        val participantLoad = source.substringAfter("private suspend fun loadParticipantData(")
        assertEquals(1, adminLoad.split(ask).size - 1)
        assertEquals(1, participantLoad.split(ask).size - 1)
        assertEquals(2, source.split(ask).size - 1)
        // Neither sits inside a block that a schedule-only reload skips.
        assertFalse(Regex("if \\(!scheduleOnly[^\n]*loadPioneerHoursSummary").containsMatchIn(source))
        assertTrue(
            adminLoad.substringBefore(ask).trimEnd().endsWith("}"),
        )
    }

    // ---- The day form ----------------------------------------------------------------

    @Test
    fun `the form builds exactly the fixture's request`() {
        val request = fixture.getJSONObject("saveRequest")
        val body = request.getJSONObject("body")
        val range = requireNotNull(pioneerEntryRange(overview))

        val draft = pioneerHoursDraft(LocalDate.parse(request.getString("date")), "2", "30", "", "", "  Cart   witnessing ", range)

        assertEquals(
            PioneerHoursDraft.Valid(
                PioneerHoursInput(LocalDate.parse(request.getString("date")), body.getInt("minutes"), body.getInt("creditMinutes"), body.getString("note")),
            ),
            draft,
        )
        // Credit alone is a day too, with its assignment.
        assertEquals(
            PioneerHoursDraft.Valid(PioneerHoursInput(LocalDate.parse("2026-12-05"), 0, 180, "", creditKind = "ldc")),
            pioneerHoursDraft(LocalDate.parse("2026-12-05"), "", "", "3", "0", "", range, creditKind = "ldc"),
        )
        // The fixture's day with credit, as the form builds it.
        val credit = fixture.getJSONObject("saveCreditRequest")
        val creditBody = credit.getJSONObject("body")
        assertEquals(
            PioneerHoursDraft.Valid(
                PioneerHoursInput(
                    date = LocalDate.parse(credit.getString("date")),
                    minutes = creditBody.getInt("minutes"),
                    creditMinutes = creditBody.getInt("creditMinutes"),
                    note = creditBody.getString("note"),
                    creditKind = creditBody.getString("creditKind"),
                ),
            ),
            pioneerHoursDraft(LocalDate.parse(credit.getString("date")), "1", "", "2", "", "Kingdom Hall roof", range, creditKind = "ldc"),
        )
        // The credit time was cleared again: the assignment chosen for it is not sent.
        assertEquals(
            PioneerHoursDraft.Valid(PioneerHoursInput(LocalDate.parse("2026-12-12"), 60, 0, "")),
            pioneerHoursDraft(LocalDate.parse("2026-12-12"), "1", "", "", "0", "", range, creditKind = "ldc"),
        )
    }

    @Test
    fun `the form refuses in WordPress's words what WordPress would refuse`() {
        val range = requireNotNull(pioneerEntryRange(overview))
        val today = overview.today
        fun message(draft: PioneerHoursDraft): String = (draft as PioneerHoursDraft.Invalid).message

        assertEquals(refusalMessage("futureDate"), message(pioneerHoursDraft(today.plusDays(1), "1", "", "", "", "", range)))
        assertEquals(refusalMessage("empty"), message(pioneerHoursDraft(today, "", "", "0", "", "", range)))
        // Credit time without an assignment; a day of zeros is asked for its time first, as WordPress does.
        assertEquals(refusalMessage("creditKindRequired"), message(pioneerHoursDraft(today, "1", "", "", "30", "", range)))
        assertEquals(refusalMessage("creditKindRequired"), message(pioneerHoursDraft(today, "", "", "2", "", "", range, creditKind = null)))
        assertEquals(refusalMessage("empty"), message(pioneerHoursDraft(today, "", "", "", "", "", range, creditKind = "ldc")))
        assertEquals(
            refusalMessage("noteTooLong"),
            message(pioneerHoursDraft(today, "1", "", "", "", "x".repeat(limits.getInt("noteMaxLength") + 1), range)),
        )
        assertTrue(pioneerHoursDraft(null, "1", "", "", "", "", range) is PioneerHoursDraft.Invalid)
        assertTrue(pioneerHoursDraft(LocalDate.parse("2026-08-31"), "1", "", "", "", "", range) is PioneerHoursDraft.Invalid)
        assertTrue(pioneerHoursDraft(today, "24", "1", "", "", "", range) is PioneerHoursDraft.Invalid)
        assertTrue(pioneerHoursDraft(today, "1", "60", "", "", "", range) is PioneerHoursDraft.Invalid)
        assertTrue(pioneerHoursDraft(today, "1", "", "25", "", "", range) is PioneerHoursDraft.Invalid)
        // A whole day is the most one day holds.
        assertEquals(limits.getInt("maxMinutes"), pioneerMinutes("24", ""))
        assertNull(pioneerMinutes("23", "60"))
        assertNull(pioneerMinutes("2.5", ""))
        assertNull(pioneerMinutes("-1", ""))
    }

    @Test
    fun `days can be entered from 1 September of the year shown to today, never later`() {
        assertEquals(LocalDate.parse("2026-09-01")..LocalDate.parse("2026-12-13"), pioneerEntryRange(overview))
        val previous = requireNotNull(JsonCodec.pioneerHours(fixture.getJSONObject("overviewPreviousYear").toString()))
        assertEquals(LocalDate.parse("2025-09-01")..LocalDate.parse("2026-08-31"), pioneerEntryRange(previous))

        assertEquals(LocalDate.parse("2026-11-01")..LocalDate.parse("2026-11-30"), pioneerMonthEntryRange(overview, overview.months[2]))
        assertEquals(LocalDate.parse("2026-12-01")..LocalDate.parse("2026-12-13"), pioneerMonthEntryRange(overview, overview.months[3]))
        // January has not started.
        assertNull(pioneerMonthEntryRange(overview, overview.months[4]))
        // On the first day of a service year nothing of the next one can be entered.
        assertNull(pioneerEntryRange(overview.copy(serviceYear = 2028)))
    }

    @Test
    fun `time shows as hours and minutes, and the goals count hours and credit together`() {
        assertEquals("12 h 30 min", pioneerDuration(750))
        assertEquals("12 h", pioneerDuration(720))
        assertEquals("45 min", pioneerDuration(45))
        assertEquals("0 h", pioneerDuration(0))

        val year = requireNotNull(pioneerYearProgress(overview))
        assertEquals("21 h 30 min of 600 hours", pioneerProgressLabel(year))
        assertEquals("578 h 30 min to go", pioneerRemainingLabel(year))
        assertFalse(year.reached)
        val month = requireNotNull(pioneerMonthProgress(overview))
        assertEquals("5 h of 50 hours", pioneerProgressLabel(month))
        val reached = requireNotNull(pioneerYearProgress(overview.copy(totalMinutes = 600 * 60)))
        assertEquals("Goal reached", pioneerRemainingLabel(reached))
        assertEquals(1f, reached.fraction)
        // Last service year has no "this month".
        val previous = requireNotNull(JsonCodec.pioneerHours(fixture.getJSONObject("overviewPreviousYear").toString()))
        assertNull(pioneerMonthProgress(previous))

        assertEquals("September 2026 to August 2027", pioneerServiceYearLabel(2027))
        assertEquals("3 h · Credit 1 h", pioneerEntrySummary(overview.months[0].entries[1]))
        assertEquals("Credit 3 h", pioneerEntrySummary(overview.months[3].entries[1]))
        assertEquals("2" to "30", pioneerHoursField(150) to pioneerMinutesField(150))
        assertEquals("" to "", pioneerHoursField(0) to pioneerMinutesField(null))
    }

    // ---- Credit hours by assignment -------------------------------------------------

    @Test
    fun `the assignments are WordPress's, in its order, with the same words as the web app`() {
        val listed = fixture.getJSONArray("creditKinds").let { list -> List(list.length()) { list.getJSONObject(it) } }
        val wording = fixture.getJSONObject("wording")

        // The app's own copy, for an answer without the list ...
        assertEquals(listed.map { it.getString("kind") }, PIONEER_CREDIT_KINDS)
        assertEquals(listed.map { PioneerCreditKind(it.getString("kind"), it.getString("label")) }, DEFAULT_PIONEER_CREDIT_KINDS)
        val labels = wording.getJSONObject("creditKinds")
        assertEquals(labels.keys().asSequence().toSet(), PIONEER_CREDIT_KIND_LABELS.keys)
        PIONEER_CREDIT_KIND_LABELS.forEach { (kind, label) -> assertEquals(kind, labels.getString(kind), label) }
        assertEquals(wording.getString("unknownCreditKind"), PIONEER_UNKNOWN_CREDIT_KIND_LABEL)
        assertEquals(PIONEER_UNKNOWN_CREDIT_KIND_LABEL, PIONEER_CREDIT_KIND_LABELS[PIONEER_OTHER_CREDIT_KIND])
        assertTrue(PIONEER_CREDIT_KINDS.all(PIONEER_CREDIT_KIND_PATTERN::matches))
        // ... and what GET /pioneer-hours sends is the same list.
        assertEquals(DEFAULT_PIONEER_CREDIT_KINDS, overview.creditKinds)
        assertEquals("LDC (construction or maintenance)", overview.creditKindLabel("ldc"))

        // No list (a plugin that does not send one), or one that is no list: the app's own copy.
        fun changed(change: (JSONObject) -> Unit): PioneerHoursYear =
            requireNotNull(JsonCodec.pioneerHours(harness.copy(fixture.getJSONObject("overview")).also(change).toString()))
        listOf<(JSONObject) -> Unit>(
            { it.remove("creditKinds") },
            { it.put("creditKinds", JSONObject.NULL) },
            { it.put("creditKinds", "ldc") },
            { it.put("creditKinds", JSONArray()) },
            { it.put("creditKinds", JSONArray(listOf("ldc", 7))) },
        ).forEach { change -> assertEquals(DEFAULT_PIONEER_CREDIT_KINDS, changed(change).creditKinds) }

        // A newer plugin's list is offered as sent, in its order; what is not a kind with a label is left out.
        val newer = changed {
            it.put(
                "creditKinds",
                JSONArray()
                    .put(JSONObject().put("kind", "circuit").put("label", " Circuit work "))
                    .put(JSONObject().put("kind", "ldc").put("label", "LDC"))
                    .put(JSONObject().put("kind", "ldc").put("label", "LDC again"))
                    .put(JSONObject().put("kind", "Not A Kind").put("label", "x"))
                    .put(JSONObject().put("kind", "bethel").put("label", ""))
                    .put(JSONObject().put("kind", "school"))
                    .put(JSONObject().put("kind", "hlc").put("label", "x".repeat(200)))
                    .put("other"),
            )
        }
        assertEquals(listOf(PioneerCreditKind("circuit", "Circuit work"), PioneerCreditKind("ldc", "LDC")), newer.creditKinds)
        // Its days still show: the September day's "assembly" is no longer offered, so it reads as other.
        assertEquals("other", newer.creditKindOf(newer.months[0].entries[1]))
        assertEquals(PIONEER_UNKNOWN_CREDIT_KIND_LABEL, newer.creditKindLabel("assembly"))
    }

    @Test
    fun `a day's assignment is read tolerantly and never drops the screen`() {
        fun december(value: Any?, creditMinutes: Int = 180): PioneerHoursEntry {
            val raw = harness.copy(fixture.getJSONObject("overview")).also { json ->
                val day = json.getJSONArray("months").getJSONObject(3).getJSONArray("entries").getJSONObject(1)
                day.put("creditMinutes", creditMinutes)
                if (creditMinutes == 0) day.put("minutes", 60)
                if (value == null) day.remove("creditKind") else day.put("creditKind", value)
            }.toString()
            return requireNotNull(JsonCodec.pioneerHours(raw)).months[3].entries[1]
        }

        assertEquals("ldc", december("ldc").creditKind)
        // A kind of a newer plugin is kept as sent and shown as "Other approved assignment".
        val newer = december("circuit_work")
        assertEquals("circuit_work", newer.creditKind)
        assertEquals("other", overview.creditKindOf(newer))
        assertEquals(fixture.getJSONObject("wording").getString("unknownCreditKind"), overview.creditKindLabel(newer.creditKind))
        // Something that is no kind at all reads as other.
        listOf<Any>("Not A Kind", "", "x".repeat(17), 7, true, JSONObject(), JSONArray()).forEach { value ->
            assertEquals(value.toString(), "other", december(value).creditKind)
        }
        // No kind with credit time (an answer from before the kinds): none, and the form asks for it.
        assertNull(december(null).creditKind)
        assertNull(december(JSONObject.NULL).creditKind)
        assertEquals(PIONEER_UNKNOWN_CREDIT_KIND_LABEL, overview.creditKindLabel(null))
        // Without credit time there is no assignment, whatever was sent.
        assertNull(december("ldc", creditMinutes = 0).creditKind)
        assertNull(december(null, creditMinutes = 0).creditKind)

        // A saved or removed day's month is read the same way.
        val change = harness.copy(fixture.getJSONObject("saveCreditResponse")).also { json ->
            json.getJSONObject("month").getJSONArray("entries").getJSONObject(2).put("creditKind", "circuit_work")
        }.toString()
        assertEquals("circuit_work", JsonCodec.pioneerHoursChange(change).month.entries[2].creditKind)
    }

    @Test
    fun `the credit view adds up the days shown by assignment, newest day first`() {
        assertEquals(
            listOf(LocalDate.parse("2026-12-05"), LocalDate.parse("2026-09-19")),
            pioneerCreditEntries(overview).map(PioneerHoursEntry::date),
        )
        val totals = pioneerCreditTotals(overview)
        // Only the assignments that have time, in WordPress's order: LDC before assembly work.
        assertEquals(listOf("ldc" to 180, "assembly" to 60), totals.map { it.kind to it.minutes })
        assertEquals(listOf("LDC (construction or maintenance)", "Assembly or convention work"), totals.map { it.label })
        assertEquals(overview.totalCreditMinutes, totals.sumOf { it.minutes })

        val previous = requireNotNull(JsonCodec.pioneerHours(fixture.getJSONObject("overviewPreviousYear").toString()))
        assertEquals(listOf("other" to 30), pioneerCreditTotals(previous).map { it.kind to it.minutes })
        assertEquals(previous.totalCreditMinutes, pioneerCreditTotals(previous).sumOf { it.minutes })

        // A kind this app is not told about, and a day with none, count under "Other approved assignment", once.
        val mixed = overview.copy(
            months = overview.months.mapIndexed { index, month ->
                when (index) {
                    0 -> month.copy(entries = month.entries.map { it.copy(creditKind = it.creditKind?.let { "circuit_work" }) })
                    3 -> month.copy(entries = month.entries.map { it.copy(creditKind = null) })
                    else -> month
                }
            },
        )
        assertEquals(
            listOf(PioneerCreditTotalRow("other", PIONEER_UNKNOWN_CREDIT_KIND_LABEL, 240)),
            pioneerCreditTotals(mixed).map { PioneerCreditTotalRow(it.kind, it.label, it.minutes) },
        )
        // No credit time: nothing to list, and the view says so in the fixture's words.
        val none = overview.copy(months = overview.months.map { month -> month.copy(entries = month.entries.filter { it.creditMinutes == 0 }) })
        assertTrue(pioneerCreditEntries(none).isEmpty() && pioneerCreditTotals(none).isEmpty())
        assertEquals(fixture.getJSONObject("wording").getString("creditEmpty"), PIONEER_CREDIT_EMPTY_MESSAGE)
        assertEquals(fixture.getJSONObject("wording").getString("creditHours"), PIONEER_CREDIT_HOURS_HEADING)
    }

    @Test
    fun `the day form starts on the assignment used most recently, and Save waits for one`() {
        val wording = fixture.getJSONObject("wording")
        assertEquals(wording.getString("assignment"), PIONEER_ASSIGNMENT_LABEL)
        assertEquals(wording.getString("chooseAssignment"), PIONEER_CHOOSE_ASSIGNMENT_MESSAGE)
        assertEquals(refusalMessage("creditKindRequired"), PIONEER_CHOOSE_ASSIGNMENT_MESSAGE)

        // The latest day with credit time in the year shown ...
        assertEquals("ldc", pioneerDefaultCreditKind(overview, lastSaved = null))
        val previous = requireNotNull(JsonCodec.pioneerHours(fixture.getJSONObject("overviewPreviousYear").toString()))
        assertEquals("other", pioneerDefaultCreditKind(previous, lastSaved = null))
        // ... unless one was saved from this screen since.
        assertEquals("bethel", pioneerDefaultCreditKind(overview, lastSaved = "bethel"))
        // None used yet: none chosen, and the pioneer chooses.
        val none = overview.copy(months = overview.months.map { it.copy(entries = emptyList()) })
        assertNull(pioneerDefaultCreditKind(none, lastSaved = null))
        assertNull(pioneerChosenCreditKind(none, picked = null, default = null))

        // What was tapped, or saved with the day, wins over the default.
        assertEquals("hlc", pioneerChosenCreditKind(overview, picked = "hlc", default = "ldc"))
        assertEquals("ldc", pioneerChosenCreditKind(overview, picked = null, default = "ldc"))
        // A day saved with a kind this app is not told about opens on "Other approved assignment".
        assertEquals("other", pioneerChosenCreditKind(overview, picked = "circuit_work", default = "ldc"))
        assertEquals("other", pioneerDefaultCreditKind(none, lastSaved = "circuit_work"))

        // The screen remembers the assignment of the credit hours it saved last.
        val open = PioneerHoursUiState(year = overview, saving = true)
        val change = JsonCodec.pioneerHoursChange(fixture.getJSONObject("saveCreditResponse").toString())
        val saved = pioneerHoursAfterChange(open, Result.success(change), "done", creditKind = "bethel") { "unused" }
        assertEquals("bethel", saved.lastCreditKind)
        // A day without credit time, a removal or a refusal leaves it.
        val again = pioneerHoursAfterChange(saved.copy(saving = true), Result.success(change), "done") { "unused" }
        assertEquals("bethel", again.lastCreditKind)
        val refused = pioneerHoursAfterChange(saved, Result.failure(refusal("creditKindRequired")), "unused", creditKind = "ldc") {
            (it as ApiException).userMessage
        }
        assertEquals("bethel", refused.lastCreditKind)
        assertEquals(PIONEER_CHOOSE_ASSIGNMENT_MESSAGE, refused.saveError)
        val viewModel = source("ui/AppViewModel.kt")
        assertTrue(viewModel.contains("creditKind = input.creditKind"))
        assertTrue(viewModel.contains("pioneerHoursAfterChange(open, result, done, creditKind, ::readable)"))

        // The choice shows only with credit time; without one chosen there is a hint and Save waits.
        val dialog = source("ui/screens/PioneerHoursDialog.kt")
        val form = dialog.substringAfter("private fun PioneerEntryDialog(").substringBefore("internal data class PioneerDayFields(")
        assertTrue(form.contains("val hasCredit = year.allowCredit && (pioneerMinutes(creditHours, creditMinutes) ?: 0) > 0"))
        assertTrue(form.contains("val creditKind = pioneerChosenCreditKind(year, picked = pickedKind, default = defaultCreditKind)"))
        assertTrue(form.contains("val needsKind = hasCredit && creditKind == null"))
        assertTrue(form.indexOf("if (hasCredit) {") in 0 until form.indexOf("Text(PIONEER_ASSIGNMENT_LABEL"))
        assertTrue(form.indexOf("if (needsKind) {") in 0 until form.indexOf("PIONEER_CHOOSE_ASSIGNMENT_MESSAGE,"))
        assertTrue(form.contains("year.creditKinds.forEach { kind ->"))
        assertTrue(form.contains("val draft = pioneerHoursDraft("))
        assertTrue(form.contains("allowCredit = year.allowCredit,"))
        assertTrue(form.contains("allowedMonth = if (year.isAuxiliary) { d -> pioneerDayCanBeEntered(year, d) } else null,"))
        // It is one of the app's form dialogs, which stay steady above the keyboard.
        assertTrue(form.contains("FormAlertDialog("))
        assertTrue(form.contains("ScrollingDialogBody(problem = problem ?: error, tries = tries) {"))
    }

    @Test
    fun `a month's credit hours stop at WordPress's limit, in the fixture's words, before anything is sent`() {
        val wording = fixture.getJSONObject("wording")
        val limit = limits.getInt("monthCreditLimitHours")
        assertEquals(55, limit)
        assertEquals(wording.getString("creditThisMonth"), PIONEER_CREDIT_THIS_MONTH_PATTERN.replace("{limit}", "$limit"))
        assertEquals(wording.getString("creditLimit"), PIONEER_CREDIT_LIMIT_PATTERN.replace("{limit}", "$limit"))
        assertEquals(refusalMessage("creditLimit"), wording.getString("creditLimit"))

        // The fixture's worked rows, which the server and the web app replay too.
        val examples = fixture.getJSONArray("creditLimitExamples")
        assertEquals(9, examples.length())
        (0 until examples.length()).map(examples::getJSONObject).forEach { example ->
            val case = example.getString("case")
            val check = pioneerMonthCredit(
                otherDaysCreditMinutes = example.getInt("otherDaysCreditMinutes"),
                storedCreditMinutes = example.getInt("storedCreditMinutes"),
                creditMinutes = example.getInt("creditMinutes"),
                limitHours = limit,
            )
            assertEquals(case, example.getInt("monthCreditMinutesAfter"), check.minutesAfter)
            assertEquals(case, example.getBoolean("allowed"), check.allowed)
            assertEquals(case, example.getString("hint"), pioneerMonthCreditHint(check))
        }

        // From the year on screen: December holds 180 minutes of credit, on the 5th.
        val newDay = LocalDate.parse("2026-12-12")
        val stored = LocalDate.parse("2026-12-05")
        assertEquals("Credit this month: 5 h of 55 hours.", pioneerMonthCreditHint(requireNotNull(overview.monthCredit(newDay, 120))))
        assertEquals("Credit this month: 3 h of 55 hours.", pioneerMonthCreditHint(requireNotNull(overview.monthCredit(newDay, 0))))
        // The day's own stored credit time is replaced, not added.
        assertEquals(240, overview.monthCredit(stored, 240)?.minutesAfter)
        assertEquals(true, overview.monthCredit(stored, 3300)?.allowed)
        assertEquals(false, overview.monthCredit(newDay, 3300 - 180 + 1)?.allowed)
        assertEquals(true, overview.monthCredit(newDay, 3300 - 180)?.allowed)
        // Each calendar month alone: September's 60 minutes do not count in December, nor December's in November.
        assertEquals(60, overview.monthCredit(LocalDate.parse("2026-09-30"), 0)?.minutesAfter)
        assertEquals(0, overview.monthCredit(LocalDate.parse("2026-11-30"), 0)?.minutesAfter)

        // An older plugin sends no limit: no hint and no check, WordPress decides. So does a limit that is not one.
        fun limitOf(change: (JSONObject) -> Unit): Int? =
            requireNotNull(JsonCodec.pioneerHours(harness.copy(fixture.getJSONObject("overview")).also(change).toString()))
                .monthCreditLimitHours
        assertNull(limitOf { it.remove("monthCreditLimitHours") })
        listOf<Any>(0, -1, 10_001, "55", 55.5, true, JSONObject.NULL).forEach { value ->
            assertNull("$value", limitOf { it.put("monthCreditLimitHours", value) })
        }
        assertEquals(60, limitOf { it.put("monthCreditLimitHours", 60) })
        val older = overview.copy(monthCreditLimitHours = null)
        assertNull(older.monthCredit(newDay, 6000))
        // Another limit is said with its own number.
        val wider = overview.copy(monthCreditLimitHours = 60)
        assertEquals("Credit this month: 58 h of 60 hours.", pioneerMonthCreditHint(requireNotNull(wider.monthCredit(newDay, 3300))))
        assertEquals(
            "Credit hours cannot be more than 60 hours in a month.",
            pioneerMonthCreditHint(requireNotNull(wider.monthCredit(newDay, 3421))),
        )
        // Nothing to check without a day, with credit that is not a time, or outside the year shown.
        assertNull(overview.monthCredit(null, 60))
        assertNull(overview.monthCredit(newDay, null))
        assertNull(overview.monthCredit(LocalDate.parse("2027-09-01"), 60))

        // The form shows the line under the credit fields, and Save waits while WordPress would refuse.
        val dialog = source("ui/screens/PioneerHoursDialog.kt")
        val form = dialog.substringAfter("private fun PioneerEntryDialog(").substringBefore("internal data class PioneerDayFields(")
        assertTrue(form.contains("val monthCredit = if (year.allowCredit) year.monthCredit(date, pioneerMinutes(creditHours, creditMinutes)) else null"))
        assertTrue(form.indexOf("minutesLabel = \"Credit minutes\"") in 0 until form.indexOf("pioneerMonthCreditHint(monthCredit),"))
        assertTrue(form.indexOf("pioneerMonthCreditHint(monthCredit),") in 0 until form.indexOf("if (hasCredit) {"))
        assertTrue(form.contains("enabled = !saving && !loading && !needsKind && monthCredit?.allowed != false,"))

        // WordPress still refuses when another device filled the month: its sentence shows, and the year is read again.
        val open = PioneerHoursUiState(year = overview, saving = true)
        val refused = pioneerHoursAfterChange(open, Result.failure(refusal("creditLimit")), "unused") { (it as ApiException).userMessage }
        assertEquals(wording.getString("creditLimit"), refused.saveError)
        assertEquals(0, refused.savedCount)
        assertSame(overview, refused.year)
        assertFalse(refusal("creditKindRequired").pioneerMonthCreditIsStale())
        assertFalse((null as Throwable?).pioneerMonthCreditIsStale())
        val change = source("ui/AppViewModel.kt").substringAfter("private fun changePioneerHours(")
            .substringBefore("private fun AppUiState.withoutPioneerHoursEntryIf(")
        assertTrue(refusal("creditLimit").pioneerHoursAreStale())
        assertTrue(change.contains("if (result.exceptionOrNull().pioneerHoursAreStale()) reloadPioneerHours()"))
    }

    @Test
    fun `the screen has the Calendar, Table and Credit views of the web app, Calendar first`() {
        val wording = fixture.getJSONObject("wording")
        val views = wording.getJSONObject("views")
        assertEquals(
            listOf(views.getString("calendar"), views.getString("table"), views.getString("credit")),
            PioneerHoursView.entries.map(PioneerHoursView::label),
        )
        assertEquals(PioneerHoursView.CALENDAR, PioneerHoursView.entries.first())
        assertEquals(wording.getString("monthTotals"), PIONEER_MONTH_TOTALS_PATTERN)
        assertEquals(wording.getString("dayLabel"), PIONEER_DAY_LABEL_PATTERN)
        assertEquals(wording.getString("dayLabelCredit"), PIONEER_DAY_LABEL_CREDIT_PATTERN)
        assertEquals(wording.getString("dayLabelCreditOnly"), PIONEER_DAY_LABEL_CREDIT_ONLY_PATTERN)
        assertEquals(wording.getString("dayLabelEmpty"), PIONEER_DAY_LABEL_EMPTY_PATTERN)

        val dialog = source("ui/screens/PioneerHoursDialog.kt")
        assertTrue(dialog.contains("var viewIndex by rememberSaveable { mutableIntStateOf(PioneerHoursView.CALENDAR.ordinal) }"))
        assertTrue(dialog.contains("options = visibleViews.map(PioneerHoursView::label),"))
        assertTrue(dialog.contains("PioneerHoursView.entries.filter { it != PioneerHoursView.CREDIT }"))
        // The progress toward the goals stays above the switch, so every view shows it.
        assertTrue(dialog.indexOf("item(key = \"progress\")") in 0 until dialog.indexOf("item(key = \"views\")"))
        listOf("PioneerHoursView.CALENDAR -> item(key = \"calendar\")", "PioneerHoursView.TABLE -> {", "PioneerHoursView.CREDIT -> item(key = \"credit\")")
            .forEach { assertTrue(it, dialog.contains(it)) }
        // A tapped day opens the day form: to change a day with hours, else a new day on that date.
        assertTrue(dialog.contains("entryForm = if (year.entryOn(date) != null) date.toString() else \"day:\$date\""))
        // A day that has hours can be removed from its form, after the same question as in the table.
        assertTrue(dialog.contains("removingDay = entry.date.toString()"))
        assertTrue(dialog.contains("if (existing != null && onRemove != null) {"))
    }

    @Test
    fun `auxiliary pioneer overview and goal response match the fixture and enforce approved months without credit`() {
        val aux = requireNotNull(JsonCodec.pioneerHours(fixture.getJSONObject("auxiliaryOverview").toString()))
        assertTrue(aux.isAuxiliary)
        assertFalse(aux.allowCredit)
        assertNull(aux.yearGoalHours)
        assertEquals(listOf(30, 15), aux.monthGoalOptions)
        assertNull(pioneerYearProgress(aux))

        val approved = pioneerShownMonths(aux)
        assertEquals(listOf("2026-12", "2027-04"), approved.map { "%04d-%02d".format(it.year, it.month) })
        val dec = approved.first()
        assertEquals(15, aux.monthGoalHoursFor(dec))
        val decProgress = pioneerMonthProgress(aux, dec)
        assertEquals("6 h of 15 hours", pioneerProgressLabel(decProgress))
        assertEquals("9 h to go", pioneerRemainingLabel(decProgress))
        assertEquals(LocalDate.parse("2026-12-13"), pioneerLatestEnterableDate(aux))

        val range = requireNotNull(pioneerEntryRange(aux))
        // Unapproved month is rejected.
        val unapproved = pioneerHoursDraft(
            date = LocalDate.parse("2026-11-05"),
            hours = "2",
            minutes = "0",
            creditHours = "",
            creditMinutes = "",
            note = "",
            range = range,
            allowCredit = false,
            allowedMonth = { date -> approved.any { it.year == date.year && it.month == date.monthValue } },
        )
        assertEquals(refusalMessage("monthNotApproved"), (unapproved as PioneerHoursDraft.Invalid).message)

        // Credit time is ignored/zeroed when allowCredit = false.
        val ministryOnly = pioneerHoursDraft(
            date = LocalDate.parse("2026-12-06"),
            hours = "1",
            minutes = "30",
            creditHours = "2",
            creditMinutes = "0",
            note = "Campaign",
            range = range,
            creditKind = "ldc",
            allowCredit = false,
            allowedMonth = { date -> approved.any { it.year == date.year && it.month == date.monthValue } },
        ) as PioneerHoursDraft.Valid
        assertEquals(90, ministryOnly.input.minutes)
        assertEquals(0, ministryOnly.input.creditMinutes)
        assertNull(ministryOnly.input.creditKind)

        // Parsing auxiliarySaveGoalResponse preserves approved and chosen goalHours.
        val change = requireNotNull(JsonCodec.pioneerHoursChange(fixture.getJSONObject("auxiliarySaveGoalResponse").toString()))
        assertTrue(change.month.approved)
        assertEquals(30, change.month.goalHours)
        assertEquals(360, change.month.minutes)

        // A day with no time: WordPress's sentence without "credit", as the fixture words it for an auxiliary pioneer.
        fun empty(allowCredit: Boolean) = pioneerHoursDraft(
            date = LocalDate.parse("2026-12-06"),
            hours = "",
            minutes = "",
            creditHours = "",
            creditMinutes = "",
            note = "",
            range = range,
            allowCredit = allowCredit,
        ) as PioneerHoursDraft.Invalid
        assertEquals(fixture.getJSONObject("auxiliaryWording").getString("emptyDay"), empty(allowCredit = false).message)
        assertEquals(refusalMessage("emptyAuxiliary"), empty(allowCredit = false).message)
        assertFalse(empty(allowCredit = false).message.contains("credit", ignoreCase = true))
        assertEquals(refusalMessage("empty"), empty(allowCredit = true).message)
    }

    @Test
    fun `GET me names an auxiliary pioneer with its own key, and an older plugin's answer reads as before`() {
        val session = AppSession(deviceId = "device", mode = DeviceMode.PARTICIPANT, scopes = listOf("schedule:read", "assignments:self"))
        listOf("meAuxiliary", "meAuxiliaryReadOnly").forEach { name ->
            // Never the key the apps from before plugin 0.1.269 read.
            assertFalse(name, fixture.getJSONObject(name).has("pioneerHours"))
            val profile = JsonCodec.profile(me(name))
            assertTrue(name, profile.pioneerHoursAuxiliary)
            assertFalse(name, profile.pioneerHours)
            // The same entry point, with no scope added for it.
            assertEquals(listOf("schedule:read", "assignments:self"), profile.scopes)
            assertTrue(name, AppUiState(session = session, profile = profile).canUsePioneerHours())
            assertFalse(name, AppUiState(session = session, profile = profile.copy(scopes = listOf("schedule:read"))).canUsePioneerHours())
        }
        // An older plugin, or anyone else: no key, so nothing is offered and nothing is asked for.
        listOf("meEligible", "meNotEligible").forEach { name ->
            assertFalse(name, fixture.getJSONObject(name).has("pioneerHoursAuxiliary"))
            assertFalse(name, JsonCodec.profile(me(name)).pioneerHoursAuxiliary)
        }
        // Only true counts, as for pioneerHours.
        listOf<Any>(false, 1, "true", JSONObject.NULL).forEach { value ->
            val raw = JSONObject(me("meAuxiliary")).put("pioneerHoursAuxiliary", value).toString()
            assertFalse(value.toString(), JsonCodec.profile(raw).pioneerHoursAuxiliary)
        }
        // WordPress never sends both; if it did, the regular pioneer's log would be the one read.
        val both = JsonCodec.profile(JSONObject(me("meEligible")).put("pioneerHoursAuxiliary", true).toString())
        assertTrue(both.pioneerHours)
        assertFalse(both.pioneerHoursAuxiliary)
        // "No log (any more)" takes the entry point away for either kind.
        val gone = source("ui/AppViewModel.kt").substringAfter("private fun AppUiState.withoutPioneerHoursEntryIf(").substringBefore("// ----")
        assertTrue(gone.contains("profile?.copy(pioneerHours = false, pioneerHoursAuxiliary = false, pioneerHoursTotals = false)"))
    }

    @Test
    fun `a mode this app does not know means no Pioneer hours, and fields a regular answer leaves out keep their old meaning`() {
        // A newer plugin's mode: not available, and nothing throws.
        listOf<Any>("special", "", 7, true, JSONObject()).forEach { mode ->
            val raw = harness.copy(fixture.getJSONObject("auxiliaryOverview")).put("mode", mode).toString()
            assertNull(mode.toString(), JsonCodec.pioneerHours(raw))
        }
        val unknown = harness.copy(fixture.getJSONObject("auxiliaryOverview")).put("mode", "special").toString()
        val shown = pioneerHoursAfterLoad(PioneerHoursUiState(loading = true), Result.success(JsonCodec.pioneerHours(unknown))) { "unused" }
        assertTrue(shown.notEligible)
        assertNull(shown.year)
        assertNull(shown.error)
        assertNull(pioneerHoursSummaryAfterLoad(null, Result.success(JsonCodec.pioneerHours(unknown))))

        // A regular pioneer's answer has none of the new fields: all twelve months approved, credit counts.
        val regular = fixture.getJSONObject("overview")
        listOf("mode", "allowCredit", "monthGoalOptions").forEach { assertFalse(it, regular.has(it)) }
        assertFalse(overview.isAuxiliary)
        assertEquals("regular", overview.mode)
        assertTrue(overview.allowCredit)
        assertTrue(overview.monthGoalOptions.isEmpty())
        assertEquals(600, overview.yearGoalHours)
        assertEquals(12, pioneerShownMonths(overview).size)
        overview.months.forEach { month ->
            assertTrue(month.approved)
            assertFalse(month.readOnly)
            assertNull(month.goalHours)
            assertTrue(overview.canEnterIn(month))
        }
        // Said outright, "regular" is the same answer; without a year goal it is still refused.
        assertEquals(overview, JsonCodec.pioneerHours(harness.copy(regular).put("mode", "regular").toString()))
        assertEquals(overview, JsonCodec.pioneerHours(harness.copy(regular).put("mode", JSONObject.NULL).toString()))
        assertThrows(IllegalArgumentException::class.java) {
            JsonCodec.pioneerHours(harness.copy(regular).put("yearGoalHours", JSONObject.NULL).toString())
        }

        // The auxiliary answer: months that are neither approved nor read-only carry neither key.
        val aux = requireNotNull(JsonCodec.pioneerHours(fixture.getJSONObject("auxiliaryOverview").toString()))
        val other = aux.months.first { !it.approved }
        assertFalse(other.readOnly)
        assertNull(other.goalHours)
        assertFalse(aux.canEnterIn(other))
        // An auxiliary answer without its extras still reads: no credit, the default goal, nothing to choose.
        val bare = harness.copy(fixture.getJSONObject("auxiliaryOverview")).apply {
            remove("allowCredit")
            remove("monthGoalOptions")
            remove("yearGoalHours")
        }
        val read = requireNotNull(JsonCodec.pioneerHours(bare.toString()))
        assertTrue(read.isAuxiliary)
        assertFalse(read.allowCredit)
        assertTrue(read.monthGoalOptions.isEmpty())
        assertNull(read.yearGoalHours)
        // Credit is never switched on for an auxiliary pioneer, whatever the answer says.
        val credit = harness.copy(fixture.getJSONObject("auxiliaryOverview")).put("allowCredit", true)
        assertFalse(requireNotNull(JsonCodec.pioneerHours(credit.toString())).allowCredit)

        // readOnly is only ever true, and only on a month that is not approved.
        fun december(change: (JSONObject) -> Unit): PioneerHoursMonth {
            val raw = harness.copy(fixture.getJSONObject("auxiliaryReadOnlyOverview"))
            change(raw.getJSONArray("months").getJSONObject(3))
            return requireNotNull(JsonCodec.pioneerHours(raw.toString())).months[3]
        }
        assertTrue(december {}.readOnly)
        assertFalse(december {}.approved)
        assertEquals(15, december {}.goalHours)
        assertEquals(1, december {}.entries.size)
        listOf<Any>(false, 1, "true", JSONObject.NULL).forEach { value ->
            assertFalse(value.toString(), december { it.put("readOnly", value) }.readOnly)
        }
        assertFalse(december { it.remove("readOnly") }.readOnly)
        assertFalse(december { it.put("approved", true) }.readOnly)
        // The answer to removing its last day: no longer approved, no longer read-only, nothing in it.
        val removed = JsonCodec.pioneerHoursChange(fixture.getJSONObject("auxiliaryReadOnlyDeleteResponse").toString()).month
        assertFalse(removed.approved)
        assertFalse(removed.readOnly)
        assertNull(removed.goalHours)
        assertTrue(removed.entries.isEmpty())
    }

    @Test
    fun `a chosen goal reaches the screen and the goal card, and a refusal is said and the log read again`() {
        val aux = requireNotNull(JsonCodec.pioneerHours(fixture.getJSONObject("auxiliaryOverview").toString()))
        val december = aux.months.single { it.year == 2026 && it.month == 12 }
        assertEquals(15, december.goalHours)

        // Only a goal WordPress offers, for an approved month, and not the one it already has, is sent.
        assertTrue(aux.canChooseMonthGoal(2026, 12, 30))
        assertFalse(aux.canChooseMonthGoal(2026, 12, 15))
        assertFalse(aux.canChooseMonthGoal(2026, 12, 20))
        assertTrue(aux.canChooseMonthGoal(2027, 4, 15))
        assertFalse(aux.canChooseMonthGoal(2027, 4, 30))
        assertFalse(aux.canChooseMonthGoal(2026, 11, 15))
        assertFalse(aux.canChooseMonthGoal(2025, 12, 15))
        assertFalse(overview.canChooseMonthGoal(2026, 12, 30))
        val stopped = requireNotNull(JsonCodec.pioneerHours(fixture.getJSONObject("auxiliaryReadOnlyOverview").toString()))
        assertFalse(stopped.canChooseMonthGoal(2026, 12, 30))
        assertTrue(stopped.canChooseMonthGoal(2026, 11, 15))

        // The answer: the month now has the goal, the screen says so, and the card follows without a new read.
        val open = PioneerHoursUiState(year = aux, saving = true)
        val result = Result.success(JsonCodec.pioneerHoursChange(fixture.getJSONObject("auxiliarySaveGoalResponse").toString()))
        val after = pioneerHoursAfterChange(open, result, "Goal set to 30 hours for December 2026.") { "unused" }
        assertFalse(after.saving)
        assertNull(after.saveError)
        assertEquals("Goal set to 30 hours for December 2026.", after.saved)
        assertEquals(1, after.savedCount)
        val changed = requireNotNull(after.year).months.single { it.year == 2026 && it.month == 12 }
        assertEquals(30, changed.goalHours)
        assertEquals(december.entries, changed.entries)
        assertEquals("6 h of 30 hours", pioneerProgressLabel(pioneerMonthProgress(requireNotNull(after.year), changed)))
        val before = PioneerHoursSummaryUiState(aux.goalCardSummary())
        assertEquals(PioneerHoursSummary(2026, 12, doneMinutes = 360, goalMinutes = 900, auxiliary = true, approved = true), before.month)
        assertEquals(
            PioneerHoursSummaryUiState(PioneerHoursSummary(2026, 12, doneMinutes = 360, goalMinutes = 1800, auxiliary = true, approved = true)),
            pioneerHoursSummaryAfterChange(before, result, after),
        )

        // A refusal: WordPress's sentence, nothing changed on screen or on the card, and the log is read again.
        listOf("monthNotApproved", "creditNotAllowed", "goalNotChangeable").forEach { name ->
            val refused = Result.failure<PioneerHoursChange>(refusal(name))
            val shown = pioneerHoursAfterChange(open, refused, "unused") { (it as ApiException).userMessage }
            assertFalse(name, shown.saving)
            assertEquals(name, refusalMessage(name), shown.saveError)
            assertNull(name, shown.saved)
            assertEquals(name, 0, shown.savedCount)
            assertSame(name, aux, shown.year)
            assertFalse(name, shown.notEligible)
            assertSame(name, before, pioneerHoursSummaryAfterChange(before, refused, shown))
            assertTrue(name, refusal(name).pioneerHoursAreStale())
            assertFalse(name, refusal(name).pioneerMonthCreditIsStale())
        }
        // Each only with its own status; any other refusal leaves the screen as it is.
        assertFalse(ApiException(400, "clm_pioneer_hours_month_not_approved", "x").pioneerHoursAreStale())
        assertFalse(ApiException(403, "clm_pioneer_hours_credit_not_allowed", "x").pioneerHoursAreStale())
        assertFalse(ApiException(403, "clm_pioneer_hours_goal_not_changeable", "x").pioneerHoursAreStale())
        listOf("invalidGoal", "empty", "emptyAuxiliary", "futureDate", "noteTooLong", "notEligible").forEach { name ->
            assertFalse(name, refusal(name).pioneerHoursAreStale())
        }
        assertFalse((null as Throwable?).pioneerHoursAreStale())
        assertFalse(IOException("offline").pioneerHoursAreStale())
        // No longer a pioneer of either kind: the log leaves the screen, as for a day.
        val gone = pioneerHoursAfterChange(open, Result.failure(refusal("notEligible")), "unused") { "unused" }
        assertTrue(gone.notEligible)
        assertNull(gone.year)

        // The goal goes the way of every other change: one at a time, for this connection and this open screen.
        val viewModel = source("ui/AppViewModel.kt")
        val goal = viewModel.substringAfter("fun savePioneerHoursGoal(").substringBefore("private fun changePioneerHours(")
        assertTrue(goal.indexOf("if (!shown.canChooseMonthGoal(year, month, goalHours)) return") in 0 until goal.indexOf("changePioneerHours("))
        assertTrue(goal.contains("api.savePioneerHoursGoal(year, month, goalHours)"))
        assertEquals(1, Regex("api\\.savePioneerHoursGoal\\(").findAll(viewModel).count())
        val change = viewModel.substringAfter("private fun changePioneerHours(").substringBefore("private fun reloadCurrentPioneerHours(")
        listOf(
            "if (!current.canChange) return",
            "state = state.copy(pioneerHours = current.copy(saving = true, saveError = null, saved = null))",
            "if (answerArrivedTooLate(session)) return@launch",
            "val open = state.pioneerHours ?: return@launch",
        ).zipWithNext().forEach { (first, second) ->
            assertTrue(first, change.indexOf(first) in 0 until change.indexOf(second))
        }
        // While it is sent the choice waits, and the screen cannot be closed under it.
        val dialog = source("ui/screens/PioneerHoursDialog.kt")
        assertTrue(dialog.contains("enabledOptions = year.monthGoalOptions.map { enabled },"))
        assertTrue(dialog.substringAfter("item(key = \"progress\")").substringBefore("item(key = \"views\")").contains("enabled = !busy,"))
        assertTrue(source("CongregationAssistantApp.kt").contains("onSelectMonthGoal = viewModel::savePioneerHoursGoal,"))
    }

    @Test
    fun `removing the last day of a read-only month takes the month away, and the log is read again when none is left`() {
        val stopped = requireNotNull(JsonCodec.pioneerHours(fixture.getJSONObject("auxiliaryReadOnlyOverview").toString()))
        val open = PioneerHoursUiState(year = stopped, saving = true)
        assertFalse(open.hasNoMonthLeft())
        val result = Result.success(JsonCodec.pioneerHoursChange(fixture.getJSONObject("auxiliaryReadOnlyDeleteResponse").toString()))
        val after = pioneerHoursAfterChange(open, result, "Hours removed.") { "unused" }
        val year = requireNotNull(after.year)
        // November, still approved, stays; December is gone from the calendar and the table.
        assertEquals(listOf("2026-11"), pioneerShownMonths(year).map { "%04d-%02d".format(it.year, it.month) })
        assertEquals(120, year.totalMinutes)
        assertFalse(after.hasNoMonthLeft())
        // The card never took anything from the month that was not approved.
        val card = stopped.goalCardSummary()
        assertEquals(PioneerHoursSummary(2026, 12, doneMinutes = 0, goalMinutes = 1800, auxiliary = true, approved = false), card)
        assertEquals(card, year.goalCardSummary())

        // Someone whose only month was the read-only one: nothing is left to show, so WordPress is asked.
        val onlyDecember = stopped.copy(months = stopped.months.map { if (it.month == 11) it.copy(approved = false, entries = emptyList(), minutes = 0) else it })
        val last = pioneerHoursAfterChange(PioneerHoursUiState(year = onlyDecember, saving = true), result, "Hours removed.") { "unused" }
        assertTrue(last.hasNoMonthLeft())
        assertFalse(PioneerHoursUiState(year = overview.copy(months = emptyList())).hasNoMonthLeft())
        assertFalse(PioneerHoursUiState().hasNoMonthLeft())
        val change = source("ui/AppViewModel.kt").substringAfter("private fun changePioneerHours(")
            .substringBefore("private fun AppUiState.withoutPioneerHoursEntryIf(")
        assertTrue(change.contains("if (result.isSuccess && after.hasNoMonthLeft()) reloadCurrentPioneerHours()"))
        assertTrue(change.contains("loadPioneerHours(session, serviceYear = null)"))
    }

    // ---- Where it lives --------------------------------------------------------------

    @Test
    fun `the log is read from WordPress each time and never kept on the phone`() {
        assertFalse(source("data/OfflineSnapshotStore.kt").contains("pioneer", ignoreCase = true))
        val viewModel = source("ui/AppViewModel.kt")
        assertFalse(viewModel.contains("keepSavedCopy(session.deviceId, OfflineSnapshotStore.Kind.PIONEER"))
        // The entry point sits with My report on the Field service page, only when GET /me says so.
        val app = source("CongregationAssistantApp.kt")
        assertTrue(app.contains("onOpenPioneerHours = viewModel::openPioneerHours.takeIf { state.canUsePioneerHours() }"))
        assertNotNull(Regex("afterOwnReport = \\{\\s+onOpenPioneerHours\\?\\.let").find(source("ui/screens/FieldServiceScreen.kt")))
    }

    // ---- Helpers ---------------------------------------------------------------------

    private data class PioneerCreditTotalRow(val kind: String, val label: String, val minutes: Int)

    /** A /me example from the fixture, with the expiry times every real answer carries. */
    private fun me(name: String): String =
        JSONObject(fixture.getJSONObject(name).toString())
            .put("accessExpiresAt", "2030-01-01 00:15:00")
            .put("refreshExpiresAt", "2030-01-31 00:00:00")
            .toString()

    private fun refusalMessage(name: String): String =
        fixture.getJSONObject("refusals").getJSONObject(name).getJSONObject("body").getString("message")

    private fun refusal(name: String): ApiException {
        val json = fixture.getJSONObject("refusals").getJSONObject(name)
        return ApiException(json.getInt("status"), json.getJSONObject("body").getString("code"), json.getJSONObject("body").getString("message"))
    }

    @Test
    fun `Remove is never dropped by a reload - the question's button waits on the same answer as the change`() {
        // A change starts only on a loaded year, with no other change and no reload under way.
        assertTrue(PioneerHoursUiState(year = overview).canChange)
        assertFalse(PioneerHoursUiState(year = overview, loading = true).canChange)
        assertFalse(PioneerHoursUiState(year = overview, saving = true).canChange)
        assertFalse(PioneerHoursUiState().canChange)

        // The view model refuses a change on exactly that answer and no other...
        val change = source("ui/AppViewModel.kt").substringAfter("private fun changePioneerHours(").substringBefore("viewModelScope.launch")
        assertTrue(change.contains("if (!current.canChange) return"))
        assertFalse(change.contains("current.loading"))
        assertFalse(change.contains("current.saving ||"))

        // ...and the question's Remove is disabled on it, busy, so it stays open instead of closing unsent.
        val dialog = source("ui/screens/PioneerHoursDialog.kt")
        val asked = dialog.substringAfter("removing?.let { entry ->").substringBefore("private fun PioneerRemoveDialog(")
        assertTrue(asked.contains("canRemove = state.canChange,"))
        val question = dialog.substringAfter("private fun PioneerRemoveDialog(").substringBefore("private fun PioneerProgressCard(")
        assertTrue(question.contains("onClick = onConfirm,\n                enabled = canRemove,"))
        assertTrue(question.contains("if (canRemove) Text(\"Remove\") else ButtonProgressIndicator()"))
        // Cancel always works.
        assertTrue(question.contains("dismissButton = { TextButton(onClick = onDismiss) { Text(\"Cancel\") } },"))
    }

    private fun source(path: String): String =
        File(System.getProperty("user.dir"), "src/main/java/za/org/congregationassistant/$path").readText()
}

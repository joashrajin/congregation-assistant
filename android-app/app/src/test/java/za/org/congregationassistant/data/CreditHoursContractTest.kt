package za.org.congregationassistant.data

import java.nio.file.Files
import kotlinx.coroutines.runBlocking
import org.json.JSONObject
import org.junit.Assert.assertEquals
import org.junit.Assert.assertFalse
import org.junit.Assert.assertNull
import org.junit.Assert.assertThrows
import org.junit.Assert.assertTrue
import org.junit.Test
import za.org.congregationassistant.data.MeetingsContractHarness.Companion.findRepositoryFile
import za.org.congregationassistant.ui.AppSession
import za.org.congregationassistant.ui.AppUiState
import za.org.congregationassistant.ui.asksAuxiliaryPioneerHours
import za.org.congregationassistant.ui.asksPioneerHoursTotals
import za.org.congregationassistant.ui.canUsePioneerHours
import za.org.congregationassistant.ui.goalCardSummary
import za.org.congregationassistant.ui.screens.FieldServiceSaveValidation
import za.org.congregationassistant.ui.screens.SelfReportDraft
import za.org.congregationassistant.ui.screens.decimalHoursTyped
import za.org.congregationassistant.ui.screens.fieldServiceSummary
import za.org.congregationassistant.ui.screens.initialSelfReportDraft
import za.org.congregationassistant.ui.screens.ministryGoalProgress
import za.org.congregationassistant.ui.screens.pioneerMonthProgress
import za.org.congregationassistant.ui.screens.pioneerTotalsLines
import za.org.congregationassistant.ui.screens.pioneerYearProgress
import za.org.congregationassistant.ui.screens.sameAsLoaded
import za.org.congregationassistant.ui.screens.selfReportDraft
import za.org.congregationassistant.ui.screens.selfReportSummary
import za.org.congregationassistant.ui.screens.toEditable
import za.org.congregationassistant.ui.screens.validateReportsForSave

/**
 * Credit hours on the monthly report (plugin schema 1.0.86), which are never part of the hours,
 * and Pioneer hours without a goal for a special pioneer or a field missionary.
 */
class CreditHoursContractTest {
    private val pioneer = MeetingsContractHarness("contracts/fixtures/mobile-pioneer-hours-v1.json")
    private val self = MeetingsContractHarness("contracts/fixtures/mobile-self-reports-v1.json")
    private val leader = MeetingsContractHarness("contracts/fixtures/mobile-group-leader-v1.json")

    private fun overview() = JSONObject(self.fixture.getJSONObject("overview").toString())
    private fun ruth(raw: JSONObject = overview()) = JsonCodec.selfReportOverview(raw.toString()).people.first()

    /** The contract's first row, saved, as another kind of publisher's. */
    private fun row(status: String = "regular", credit: Any? = 12.5, change: JSONObject.() -> Unit = {}): FieldServiceReport {
        val list = JSONObject(leader.fixture.getJSONObject("leaderList").toString())
        list.getJSONArray("reports").getJSONObject(0)
            .put("canEdit", true).put("pioneerStatus", status).put("hours", 50).put("creditHours", credit ?: JSONObject.NULL)
            .apply(change)
        return JsonCodec.fieldServiceMonth(list.toString()).reports.first()
    }

    private fun sentBody(request: MobileHttpRequest) = JSONObject(String(request.body, Charsets.UTF_8))

    @Test
    fun `the own report reads its credit hours, and has the box only when WordPress says so`() {
        val ruth = ruth()
        assertTrue(ruth.reportsCredit)
        assertEquals("12.5", ruth.months[0].report?.creditHours)
        assertEquals("12.5", initialSelfReportDraft(ruth, ruth.months[0]).creditHours)
        assertTrue(selfReportSummary(ruth.months[0].report!!).endsWith("50.5 hours · 12.5 credit hours"))

        // A plugin from before: no key anywhere, so no box and no credit.
        val older = overview().apply {
            getJSONArray("people").getJSONObject(0).apply {
                remove("reportsCredit")
                getJSONArray("reports").getJSONObject(0).getJSONObject("report").remove("creditHours")
            }
        }
        assertFalse(ruth(older).reportsCredit)
        assertNull(ruth(older).months[0].report?.creditHours)
        val odd = overview().apply {
            getJSONArray("people").getJSONObject(0).getJSONArray("reports").getJSONObject(0).getJSONObject("report").put("creditHours", "12")
        }
        assertThrows(IllegalArgumentException::class.java) { ruth(odd) }
    }

    @Test
    fun `the own report sends credit hours only from a form with the box`() = runBlocking {
        fun input(person: SelfReportPerson, credit: String) =
            (selfReportDraft(person, person.months[0], true, "2", false, "50", "", credit) as SelfReportDraft.Valid).input
        val requests = mutableListOf<MobileHttpRequest>()
        val client = self.client(requests) { MobileHttpResponse(200, overview().toString()) }

        client.submitSelfReport(input(ruth(), "7.50"))
        client.submitSelfReport(input(ruth(), " "))
        client.submitSelfReport(input(ruth().copy(reportsCredit = false), "7.5"))

        val (filled, emptied, noBox) = requests.map(::sentBody)
        assertEquals("7.5", filled.getString("creditHours"))
        assertEquals("50", filled.getString("hours"))
        // Emptied is said openly; without the box nothing is said, and WordPress keeps what it has.
        assertTrue(emptied.has("creditHours") && emptied.isNull("creditHours"))
        assertFalse(noBox.has("creditHours"))
        assertTrue(selfReportDraft(ruth(), ruth().months[0], true, "", false, "50", "", "745") is SelfReportDraft.Invalid)
    }

    @Test
    fun `a group report has the box for those who report credit, and where some is saved`() {
        assertTrue(row().reportsCredit)
        assertTrue(row(status = "special", credit = null).reportsCredit)
        assertTrue(row(status = "field_missionary", credit = null).reportsCredit)
        assertFalse(row(status = "none", credit = null).reportsCredit)
        assertTrue(row(status = "none", credit = 4).reportsCredit)
        // An older plugin sends no key at all.
        assertFalse(row { remove("creditHours") }.reportsCredit)
    }

    @Test
    fun `a group report says what the box holds, and nothing without it`() = runBlocking {
        fun save(report: FieldServiceReport, change: String?): FieldServiceSaveValidation {
            val row = report.toEditable().copy(bibleStudies = "9")
            return listOf(change?.let { row.copy(creditHours = it) } ?: row).validateReportsForSave()
        }
        assertEquals(CreditHoursInput("12.5"), save(row(), null).inputs.single().credit)
        assertEquals(CreditHoursInput(null), save(row(), "").inputs.single().credit)
        assertEquals(CreditHoursInput(null), save(row(), "0").inputs.single().credit)
        assertNull(save(row { remove("creditHours") }, null).inputs.single().credit)
        assertTrue(save(row(), "745").error.orEmpty().contains("credit hours for Thandi Dlamini"))
        assertFalse(row().toEditable().copy(creditHours = "8").sameAsLoaded())
        // A saved report whose only content left is credit is not cleared.
        val creditOnly = row().toEditable().copy(ministry = false, bibleStudies = "", hours = "", remarks = "")
        assertFalse(listOf(creditOnly).validateReportsForSave().inputs.single().clear)

        val requests = mutableListOf<MobileHttpRequest>()
        val client = leader.client(requests) { MobileHttpResponse(200, """{"saved": 2, "cleared": 0}""") }
        client.saveFieldService(11, 2026, save(row(), "8").inputs + save(row { remove("creditHours") }, null).inputs)
        val sent = sentBody(requests.single()).getJSONArray("reports")
        assertEquals("8", sent.getJSONObject(0).getString("creditHours"))
        assertFalse(sent.getJSONObject(1).has("creditHours"))
    }

    @Test
    fun `the month's summary adds credit up apart from the hours`() {
        val summary = fieldServiceSummary(listOf(row(), row(status = "special", credit = 8) { put("ministry", false) }))
        assertEquals("50", summary.totalHours.toPlainString())
        assertEquals("50", summary.regularPioneerHours.toPlainString())
        assertEquals("20.5", summary.totalCredit.toPlainString())
    }

    @Test
    fun `a sent report's credit counts towards a regular pioneer's goal, and the card says so`() {
        val card = requireNotNull(ministryGoalProgress(ruth()))
        assertEquals("October report: 63 of 50 hours", card.completedLabel)
        assertEquals("With 12.5 credit hours.", card.notice)
    }

    @Test
    fun `a special pioneer's log is asked for with totals=1 and has no goal`() = runBlocking {
        val requests = mutableListOf<MobileHttpRequest>()
        val client = pioneer.client(requests) { MobileHttpResponse(200, pioneer.fixture.getJSONObject("totalsOverview").toString()) }
        val year = requireNotNull(client.pioneerHours(totals = true))
        assertEquals("1", pioneer.fixture.getJSONObject("totalsReadRequest").getJSONObject("query").getString("totals"))
        assertEquals("${pioneer.url("read")}?totals=1", requests.single().url)

        assertTrue(year.isTotalsOnly && year.allowCredit)
        assertFalse(year.isAuxiliary)
        assertNull(year.yearGoalHours)
        assertNull(year.monthCreditLimitHours)
        assertNull(pioneerYearProgress(year))
        assertNull(pioneerMonthProgress(year))
        assertEquals(12, year.shownMonths.size)
        assertEquals(
            listOf("Hours 16 h 30 min · Credit 8 h", "Together: 24 h 30 min", "This month: Hours 6 h 30 min · Credit 8 h"),
            pioneerTotalsLines(year),
        )
        val summary = year.goalCardSummary()
        assertTrue(summary.totalsOnly)
        assertEquals(listOf(390, 480), listOf(summary.doneMinutes, summary.creditMinutes))
    }

    @Test
    fun `GET me offers the log without a goal by a key of its own`() {
        val session = AppSession(deviceId = "device", mode = DeviceMode.PARTICIPANT, scopes = listOf("schedule:read", "assignments:self"))
        fun state(name: String, change: JSONObject.() -> Unit = {}) = AppUiState(
            session = session,
            profile = JsonCodec.profile(
                JSONObject(pioneer.fixture.getJSONObject(name).toString())
                    .put("accessExpiresAt", "2030-01-01 00:15:00")
                    .put("refreshExpiresAt", "2030-01-31 00:00:00")
                    .apply(change)
                    .toString(),
            ),
        )
        val special = state("meTotals")
        assertTrue(special.canUsePioneerHours() && special.asksPioneerHoursTotals())
        assertFalse(special.asksAuxiliaryPioneerHours())
        assertFalse(state("meEligible") { put("pioneerHoursTotals", true) }.asksPioneerHoursTotals())
        assertFalse(state("meNotEligible").canUsePioneerHours())
        // The card on Field service takes "no goal" from the same answer, not from the report that may still be loading.
        val app = Files.readString(findRepositoryFile("android-app/app/src/main/java/za/org/congregationassistant/CongregationAssistantApp.kt"))
        assertTrue(app.contains("pioneerHoursHaveGoal = !state.asksPioneerHoursTotals(),"))
    }

    @Test
    fun `a decimal comma typed in an hours box is a point, never dropped`() {
        // Key by key, as the box is typed in.
        assertEquals("12.5", "12,5".fold("") { box, key -> decimalHoursTyped(box + key) })
        assertEquals("12.5", decimalHoursTyped("12.5 h"))
        // Two points stay, and the form refuses them.
        assertEquals("1.2.5", decimalHoursTyped("1,2,5"))
        assertTrue(selfReportDraft(ruth(), ruth().months[0], true, "", false, "50", "", "1.2.5") is SelfReportDraft.Invalid)
    }

    @Test
    fun `carry forward says credit is separate only when it is`() = runBlocking {
        val requests = mutableListOf<MobileHttpRequest>()
        val client = pioneer.client(requests) { MobileHttpResponse(200, pioneer.fixture.getJSONObject("carryForwardResponse").toString()) }
        client.carryForwardPioneerHours(2026, 11, separateCredit = true)
        client.carryForwardPioneerHours(2026, 11)
        assertEquals(true, sentBody(requests[0]).get("separateCredit"))
        // A plugin from before refuses a key it does not know.
        assertFalse(sentBody(requests[1]).has("separateCredit"))
    }
}

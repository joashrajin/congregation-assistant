package za.org.congregationassistant.ui.screens

import java.time.LocalDate
import java.util.Locale
import org.junit.After
import org.junit.Assert.assertEquals
import org.junit.Assert.assertFalse
import org.junit.Assert.assertNull
import org.junit.Assert.assertTrue
import org.junit.Before
import org.junit.Test
import za.org.congregationassistant.data.ApiException
import za.org.congregationassistant.data.PioneerHoursMonth
import za.org.congregationassistant.data.SelfReport
import za.org.congregationassistant.data.SelfReportMonth
import za.org.congregationassistant.data.SelfReportPerson
import za.org.congregationassistant.ui.PioneerHoursSummary
import za.org.congregationassistant.ui.PioneerHoursSummaryUiState
import za.org.congregationassistant.ui.isMissingRoute

class SelfReportFormTest {
    private val originalLocale = Locale.getDefault()

    @Before
    fun useEnglish() = Locale.setDefault(Locale.ENGLISH)

    @After
    fun restoreLocale() = Locale.setDefault(originalLocale)

    @Test
    fun `studies, hours, or auxiliary pioneering tick shared in the ministry`() {
        val draft = valid(publisher(), studies = "2", shared = false)
        assertTrue(draft.sharedInMinistry)
        assertEquals(2, draft.bibleStudies)
        assertNull("Hours are only for pioneers and auxiliary pioneers.", draft.hours)

        val auxiliary = valid(publisher(), auxiliary = true, hours = "12.50", shared = false)
        assertTrue(auxiliary.sharedInMinistry)
        assertTrue(auxiliary.auxiliaryPioneer)
        assertEquals("12.5", auxiliary.hours)

        val quiet = valid(publisher(), shared = false)
        assertFalse(quiet.sharedInMinistry)
        assertEquals(0, quiet.bibleStudies)
    }

    @Test
    fun `My report opens on the first month that is due and not sent`() {
        val sent = SelfReport(true, 0, false, null, null, "you", locked = false)
        fun month(number: Int, report: SelfReport?, due: Boolean) =
            SelfReportMonth(number, 2030, report, due, LocalDate.of(2030, number + 1, 1))
        fun toSend(vararg months: SelfReportMonth) = selfReportMonthToSend(publisher().copy(months = months.toList()))?.month
        assertEquals(2, toSend(month(3, null, due = false), month(2, null, due = true)))
        assertEquals(1, toSend(month(2, null, due = true), month(1, null, due = true)))
        assertEquals(2, toSend(month(2, null, due = true), month(1, sent, due = true)))
        // Sent, or still running: nothing opens by itself.
        assertNull(toSend(month(2, sent, due = true), month(3, null, due = false)))
        assertNull(toSend())
    }

    @Test
    fun `the form and the request agree on when the ministry counts as shared`() {
        assertFalse(selfReportImpliesMinistry(studies = 0, auxiliary = false, hours = null))
        assertFalse(selfReportImpliesMinistry(studies = 0, auxiliary = false, hours = java.math.BigDecimal.ZERO))
        assertTrue(selfReportImpliesMinistry(studies = 1, auxiliary = false, hours = null))
        assertTrue(selfReportImpliesMinistry(studies = 0, auxiliary = true, hours = null))
        assertTrue(selfReportImpliesMinistry(studies = 0, auxiliary = false, hours = java.math.BigDecimal("0.25")))
        // A regular pioneer's hours count even though no switch was touched.
        assertTrue(valid(publisher(pioneer = "regular"), shared = false, hours = "10").sharedInMinistry)
    }

    @Test
    fun `regular pioneers report hours and never auxiliary pioneering`() {
        val draft = valid(publisher(pioneer = "regular"), auxiliary = true, hours = "50", remarks = "  School  ")
        assertFalse(draft.auxiliaryPioneer)
        assertEquals("50", draft.hours)
        assertEquals("School", draft.remarks)
    }

    @Test
    fun `invalid numbers are explained`() {
        listOf(
            draft(publisher(), studies = "1000"),
            draft(publisher(pioneer = "regular"), hours = "800"),
            draft(publisher(pioneer = "regular"), hours = "1.234"),
            draft(publisher(pioneer = "regular"), hours = "1..2"),
            draft(publisher(), remarks = "x".repeat(1_001)),
        ).forEach { assertTrue(it is SelfReportDraft.Invalid) }
    }

    @Test
    fun `labels say who sent a report`() {
        val person = publisher()
        assertEquals("Not sent yet.", selfReportSentLabel(null, person))
        assertEquals("Sent by you.", selfReportSentLabel(report("you"), person))
        assertEquals("Sent by Anele Moyo.", selfReportSentLabel(report("publisher"), person))
        assertTrue(selfReportSentLabel(report("congregation"), person).startsWith("Recorded by the secretary"))
        assertEquals(
            "Shared in the ministry · 1 Bible study · Auxiliary pioneer · 12.5 hours",
            selfReportSummary(report("you").copy(bibleStudies = 1, auxiliaryPioneer = true, hours = "12.50")),
        )
        assertEquals("February 2030", selfReportMonthLabel(2, 2030))
    }

    @Test
    fun `a month is asked for only once WordPress says it is due`() {
        val person = publisher()
        // Last month, never sent: asked for.
        assertEquals("Not sent yet.", selfReportStatusLabel(month(2, due = true), person))
        // This month is still running: not asked for, but it can go early.
        assertEquals("Due from 1 April 2030. You can send it early.", selfReportStatusLabel(month(3, due = false), person))
        // Before the publisher joined: no report at all.
        assertEquals(
            "No report is needed for this month: it was before joining the congregation.",
            selfReportStatusLabel(month(2, due = false, dueFrom = null), person),
        )
        // A report sent early, or recorded, says who sent it whatever the month.
        assertEquals("Sent by you.", selfReportStatusLabel(month(3, due = false, report = report("you")), person))
        assertTrue(
            selfReportStatusLabel(month(2, due = false, dueFrom = null, report = report("congregation")), person)
                .startsWith("Recorded by the secretary"),
        )
        assertEquals("1 December 2026", selfReportDayLabel(LocalDate.parse("2026-12-01")))
        assertEquals("Send report for March 2030 early", selfReportActionDescription(sent = false, monthLabel = "March 2030", early = true))
        assertEquals("Send report for February 2030", selfReportActionDescription(sent = false, monthLabel = "February 2030"))
        assertEquals("Correct report for March 2030", selfReportActionDescription(sent = true, monthLabel = "March 2030", early = true))
    }

    @Test
    fun `report rule errors show the plain-language message from WordPress`() {
        listOf(
            ApiException(409, "clm_report_month_closed", "Reports can be sent only for last month or this month."),
            ApiException(409, "clm_report_recorded_by_congregation", "The secretary has already recorded this month."),
            ApiException(409, "clm_report_outside_membership", "This publisher was not in the congregation in that month."),
            ApiException(400, "clm_report_needs_ministry", "Tick Shared in the ministry."),
            ApiException(400, "clm_hours_not_reported", "Only pioneers and auxiliary pioneers report hours."),
            ApiException(403, "clm_report_not_allowed", "This device cannot report for that publisher."),
        ).forEach { error -> assertEquals(error.message, error.userMessage) }
        // Other conflicts keep their generic wording.
        assertEquals(
            "The schedule changed. Reload it before trying again.",
            ApiException(409, "clm_version_conflict_x", "Anything").userMessage,
        )
    }

    @Test
    fun `only a missing route asks for a plugin update`() {
        assertTrue(ApiException(404, "rest_no_route", "No route").isMissingRoute())
        assertFalse(ApiException(404, "participant_not_found", "Participant not found").isMissingRoute())
        assertFalse(ApiException(409, "report_month_closed", "Closed").isMissingRoute())
    }

    @Test
    fun `pioneer log prefill math computes whole hours and leftover minutes, with credit time apart`() {
        val month = PioneerHoursMonth(
            year = 2026,
            month = 11,
            minutes = 210,
            creditMinutes = 90,
            entries = emptyList(),
        )
        val prefill = pioneerLogPrefillFromMonth(month)
        assertEquals(3, prefill.wholeHours)
        assertEquals(210, prefill.loggedMinutes)
        assertEquals(90, prefill.creditMinutes)
        assertEquals(30, prefill.leftoverMinutes)
        assertEquals(
            "Filled in 3 hours and 1.5 credit hours from your pioneer log. 30 min left over.",
            pioneerLogPrefillSummary(prefill, "November 2026", reportsCredit = true),
        )
        // An older plugin: no box, so the credit time is left out and said to be.
        assertEquals(
            "Filled in 3 hours from your pioneer log. 30 min left over. Your credit time (1 h 30 min) is not included.",
            pioneerLogPrefillSummary(prefill, "November 2026"),
        )

        val withLeftover = pioneerLogPrefillFromMonth(
            PioneerHoursMonth(year = 2026, month = 11, minutes = 210, creditMinutes = 0, entries = emptyList()),
        )
        assertEquals(3, withLeftover.wholeHours)
        assertEquals(30, withLeftover.leftoverMinutes)
        assertEquals(
            "Filled in 3 hours from your pioneer log. 30 min left over.",
            pioneerLogPrefillSummary(withLeftover, "November 2026"),
        )

        val empty = pioneerLogPrefillFromMonth(null)
        assertEquals(0, empty.wholeHours)
        assertEquals(0, empty.leftoverMinutes)
        assertEquals("No pioneer hours are logged for November 2026.", pioneerLogPrefillSummary(empty, "November 2026"))
    }

    @Test
    fun `pioneer log prefill is gated to the own log and uses the right service year`() {
        val selfRegular = publisher(pioneer = "regular").copy(isSelf = true)
        val delegatedRegular = publisher(pioneer = "regular").copy(isSelf = false)

        assertTrue(canPrefillFromPioneerLog(selfRegular, pioneerHoursAvailable = true))
        assertFalse(canPrefillFromPioneerLog(selfRegular, pioneerHoursAvailable = false))
        assertFalse(canPrefillFromPioneerLog(delegatedRegular, pioneerHoursAvailable = true))

        assertTrue(canPrefillFromPioneerLog(publisher().copy(isSelf = true), pioneerHoursAvailable = true))
        // GET /me offers the log to a special pioneer and a field missionary too (pioneerHoursTotals).
        assertTrue(canPrefillFromPioneerLog(publisher(pioneer = "special").copy(isSelf = true), pioneerHoursAvailable = true))
        assertFalse(canPrefillFromPioneerLog(publisher(pioneer = "special").copy(isSelf = true), pioneerHoursAvailable = false))
        // An auxiliary pioneer's report counts time in the ministry only.
        val withCredit = PioneerHoursMonth(year = 2026, month = 11, minutes = 600, creditMinutes = 90, entries = emptyList())
        assertEquals(10, pioneerLogPrefillFromMonth(withCredit, includeCredit = false).wholeHours)
        assertEquals(0, pioneerLogPrefillFromMonth(withCredit, includeCredit = false).leftoverMinutes)

        // Service year boundary: August belongs to year, September belongs to year + 1.
        assertEquals(2026, pioneerServiceYearForMonth(2026, 8))
        assertEquals(2027, pioneerServiceYearForMonth(2026, 9))
        assertEquals(2027, pioneerServiceYearForMonth(2027, 1))
    }

    @Test
    fun `carry forward is offered only when the month is due and has leftover minutes`() {
        val withLeftover = PioneerLogPrefill(wholeHours = 3, loggedMinutes = 210, creditMinutes = 0, leftoverMinutes = 30)
        val noLeftover = PioneerLogPrefill(wholeHours = 5, loggedMinutes = 300, creditMinutes = 0, leftoverMinutes = 0)

        assertTrue(canCarryForwardPioneerMinutes(month(11, due = true), withLeftover))
        assertFalse(canCarryForwardPioneerMinutes(month(11, due = true), noLeftover))
        assertFalse(canCarryForwardPioneerMinutes(month(12, due = false, dueFrom = "2031-01-01"), withLeftover))
        assertFalse(canCarryForwardPioneerMinutes(month(11, due = true), null))
        // Without the credit box WordPress counts credit time among what is left over: nothing is carried.
        val withCredit = withLeftover.copy(creditMinutes = 90)
        assertFalse(canCarryForwardPioneerMinutes(month(11, due = true), withCredit))
        assertTrue(canCarryForwardPioneerMinutes(month(11, due = true), withCredit, reportsCredit = true))
    }

    // ---- The "Ministry Goal & Progress" card ----------------------------------------------

    private val nov = SelfReportMonth(11, 2026, null, due = true, dueFrom = LocalDate.parse("2026-12-01"))
    private val dec = SelfReportMonth(12, 2026, null, due = false, dueFrom = LocalDate.parse("2027-01-01"))
    private val jan = SelfReportMonth(1, 2027, null, due = false, dueFrom = LocalDate.parse("2027-02-01"))
    private fun SelfReportMonth.sent(hours: String?, auxiliary: Boolean = false) =
        copy(report = report("you").copy(hours = hours, auxiliaryPioneer = auxiliary))

    private fun ownPioneer(vararg months: SelfReportMonth) =
        publisher(pioneer = "regular").copy(isSelf = true, months = months.toList())

    /** The log's total for December 2026, as the page holds it once GET /pioneer-hours answered. */
    private fun logged(minutes: Int, year: Int = 2026, month: Int = 12, failed: Boolean = false) =
        PioneerHoursSummaryUiState(PioneerHoursSummary(year, month, doneMinutes = minutes, goalMinutes = 3000), failed)

    private fun card(person: SelfReportPerson, log: PioneerHoursSummaryUiState? = null) =
        requireNotNull(ministryGoalProgress(person, log))

    @Test
    fun `the goal card's sent report is the newest month that has one, else the first month listed`() {
        assertEquals(nov, selfReportGoalMonth(publisher().copy(months = listOf(nov, dec))))
        assertEquals(nov.sent("62"), selfReportGoalMonth(publisher().copy(months = listOf(nov.sent("62"), dec))))
        assertEquals(dec.sent("9"), selfReportGoalMonth(publisher().copy(months = listOf(nov.sent("62"), dec.sent("9")))))
        assertEquals(jan.sent("3"), selfReportGoalMonth(publisher().copy(months = listOf(dec.sent("9"), jan.sent("3")))))
        assertEquals(jan.sent("3"), selfReportGoalMonth(publisher().copy(months = listOf(dec, jan.sent("3")))))
        assertNull(selfReportGoalMonth(publisher()))
    }

    @Test
    fun `the phone's own regular pioneer with time logged sees the running month, worded like Pioneer hours`() {
        val log = card(ownPioneer(nov.sent("62"), dec), logged(1950))
        assertTrue(log.isPioneer)
        assertEquals(50, log.targetHours)
        assertEquals(0.65f, requireNotNull(log.fraction), 0.0001f)
        assertEquals("32 h 30 min of 50 hours", log.completedLabel)
        assertEquals("17 h 30 min to go", log.remainingLabel)
        assertNull(log.notice)
        // The same two helpers as the Pioneer hours screen.
        val progress = PioneerProgress(doneMinutes = 1950, goalMinutes = 3000)
        assertEquals(pioneerProgressLabel(progress), log.completedLabel)
        assertEquals(pioneerRemainingLabel(progress), log.remainingLabel)

        // Exactly 50 hours is reached; more never overfills the bar.
        val exact = card(ownPioneer(nov, dec), logged(3000))
        assertEquals(1f, requireNotNull(exact.fraction), 0f)
        assertEquals("50 h of 50 hours", exact.completedLabel)
        assertEquals("Goal reached", exact.remainingLabel)
        val under = card(ownPioneer(nov, dec), logged(2999))
        assertTrue(requireNotNull(under.fraction) < 1f)
        assertEquals("1 min to go", under.remainingLabel)
        val over = card(ownPioneer(nov, dec), logged(3060))
        assertEquals(1f, requireNotNull(over.fraction), 0f)
        assertEquals("51 h of 50 hours", over.completedLabel)
        assertEquals("Goal reached", over.remainingLabel)
    }

    @Test
    fun `a log and a sent report for the same month show the larger, never the sum`() {
        // December was sent early with 52 hours; one hour is then logged: the card does not drop.
        val reportLarger = card(ownPioneer(nov.sent("62"), dec.sent("52")), logged(60))
        assertEquals("December report: 52 of 50 hours", reportLarger.completedLabel)
        assertEquals("Goal reached", reportLarger.remainingLabel)
        assertEquals(1f, requireNotNull(reportLarger.fraction), 0f)

        // The log passes the early report: the log, not 12.5 + 20.
        val logLarger = card(ownPioneer(nov.sent("62"), dec.sent("12.50")), logged(1200))
        assertEquals("20 h of 50 hours", logLarger.completedLabel)
        assertEquals("30 h to go", logLarger.remainingLabel)
        assertEquals(0.4f, requireNotNull(logLarger.fraction), 0.0001f)

        // Equal: the log's wording.
        assertEquals("12 h 30 min of 50 hours", card(ownPioneer(dec.sent("12.50")), logged(750)).completedLabel)
        // A report without hours never beats logged time.
        assertEquals("1 h of 50 hours", card(ownPioneer(dec.sent(null)), logged(60)).completedLabel)
    }

    @Test
    fun `nothing logged this month shows the sent report, as before the log reached the card`() {
        // Log 0 and last month's report: the report, named by its month.
        val lastMonth = card(ownPioneer(nov.sent("62"), dec), logged(0))
        assertEquals("November report: 62 of 50 hours", lastMonth.completedLabel)
        assertEquals("Goal reached", lastMonth.remainingLabel)
        assertEquals(1f, requireNotNull(lastMonth.fraction), 0f)
        assertNull(lastMonth.notice)
        // Log 0 and this month's report sent early.
        val early = card(ownPioneer(nov.sent("62"), dec.sent("12.50")), logged(0))
        assertEquals("December report: 12.5 of 50 hours", early.completedLabel)
        assertEquals("37.5 hours to go", early.remainingLabel)
        assertEquals(0.25f, requireNotNull(early.fraction), 0.0001f)
        // Log 0 and nothing sent: a known 0, against the first month listed.
        val nothing = card(ownPioneer(nov, dec), logged(0))
        assertEquals("0 of 50 hours", nothing.completedLabel)
        assertEquals("50 hours to go", nothing.remainingLabel)
        assertEquals(0f, requireNotNull(nothing.fraction), 0f)
        // One hour short reads as English.
        assertEquals("1 hour to go", card(ownPioneer(nov.sent("49"), dec), logged(0)).remainingLabel)
    }

    @Test
    fun `a log that is not read yet, or could not be read, is never shown as 0`() {
        // Not read yet: a loading line and no figure, with or without a sent report.
        for (person in listOf(ownPioneer(nov, dec), ownPioneer(nov.sent("62"), dec), ownPioneer())) {
            val loading = card(person, PioneerHoursSummaryUiState())
            assertEquals(GOAL_LOG_LOADING_MESSAGE, loading.notice)
            assertNull(loading.fraction)
            assertNull(loading.completedLabel)
            assertNull(loading.remainingLabel)
            assertTrue(loading.isPioneer)
            assertEquals(50, loading.targetHours)
        }

        // Could not be read, nothing sent: it says so and shows no figure.
        val failed = card(ownPioneer(nov, dec), PioneerHoursSummaryUiState(failed = true))
        assertEquals(GOAL_LOG_FAILED_MESSAGE, failed.notice)
        assertNull(failed.fraction)
        assertNull(failed.completedLabel)
        assertNull(failed.remainingLabel)

        // Could not be read, a report was sent: the report, named as one, beside the message.
        val failedWithReport = card(ownPioneer(nov.sent("62"), dec), PioneerHoursSummaryUiState(failed = true))
        assertEquals(GOAL_LOG_FAILED_MESSAGE, failedWithReport.notice)
        assertEquals("November report: 62 of 50 hours", failedWithReport.completedLabel)
        assertEquals("Goal reached", failedWithReport.remainingLabel)

        // A refresh failed after an earlier read: the earlier total stays, and the card says it may be old.
        val stale = card(ownPioneer(nov, dec), logged(1950, failed = true))
        assertEquals("32 h 30 min of 50 hours", stale.completedLabel)
        assertEquals(GOAL_LOG_STALE_MESSAGE, stale.notice)
        // So does an earlier 0: time logged elsewhere since then is unknown, and the card says so.
        val staleZero = card(ownPioneer(nov, dec), logged(0, failed = true))
        assertEquals("0 of 50 hours", staleZero.completedLabel)
        assertEquals(GOAL_LOG_STALE_MESSAGE, staleZero.notice)
        val staleZeroWithReport = card(ownPioneer(nov.sent("62"), dec), logged(0, failed = true))
        assertEquals("November report: 62 of 50 hours", staleZeroWithReport.completedLabel)
        assertEquals(GOAL_LOG_STALE_MESSAGE, staleZeroWithReport.notice)
        // A 0 that was just read is a known 0 and carries no message; nor does anyone else's card.
        assertNull(card(ownPioneer(nov, dec), logged(0)).notice)
        assertNull(card(ownPioneer(nov.sent("62"), dec), logged(0)).notice)
        assertNull(card(ownPioneer(nov, dec).copy(isSelf = false), logged(0, failed = true)).notice)

        assertEquals("Loading your logged hours…", GOAL_LOG_LOADING_MESSAGE)
        assertEquals("Your logged hours could not be loaded. Pull down to try again.", GOAL_LOG_FAILED_MESSAGE)
        assertEquals("Your logged hours could not be updated. Pull down to try again.", GOAL_LOG_STALE_MESSAGE)
    }

    @Test
    fun `the log's month is its own, whatever months the report list holds`() {
        // The reports were read in November (October, November); the log now answers for December.
        val oct = SelfReportMonth(10, 2026, null, due = true, dueFrom = LocalDate.parse("2026-11-01")).sent("70")
        val older = ownPioneer(oct, nov.sent("80"))
        // December's log is not compared with November's larger report, nor added to it.
        val december = card(older, logged(600))
        assertEquals("10 h of 50 hours", december.completedLabel)
        assertEquals("40 h to go", december.remainingLabel)
        // Nothing logged in December yet: the newest sent report, under its own month's name.
        assertEquals("November report: 80 of 50 hours", card(older, logged(0)).completedLabel)
        // Over New Year the same month number of another year is another month.
        val lastDecember = ownPioneer(SelfReportMonth(12, 2025, null, due = true, dueFrom = null).sent("90"))
        assertEquals("10 h of 50 hours", card(lastDecember, logged(600)).completedLabel)
    }

    @Test
    fun `someone the phone reports for keeps the sent report and never this phone's log`() {
        val wife = publisher(pioneer = "regular").copy(isSelf = false, months = listOf(nov.sent("62"), dec))
        for (log in listOf(logged(1950), logged(0), PioneerHoursSummaryUiState(), PioneerHoursSummaryUiState(failed = true), null)) {
            val shown = card(wife, log)
            assertEquals("November report: 62 of 50 hours", shown.completedLabel)
            assertEquals("Goal reached", shown.remainingLabel)
            assertNull(shown.notice)
        }
        // Nothing sent yet: 0 against the first month listed, as it always was.
        val unsent = card(wife.copy(months = listOf(nov, dec)), logged(1950))
        assertEquals("0 of 50 hours", unsent.completedLabel)
        assertEquals("50 hours to go", unsent.remainingLabel)

        // A special pioneer and a field missionary have no goal, whatever was logged or sent: no card.
        for (status in listOf("special", "field_missionary")) {
            val noGoal = publisher(pioneer = status).copy(isSelf = true, months = listOf(nov.sent("100"), dec))
            for (log in listOf(logged(1950), PioneerHoursSummaryUiState(), null)) assertNull(ministryGoalProgress(noGoal, log))
        }
        // A phone without the log (GET /me does not offer it) shows its regular pioneer's report.
        assertEquals("November report: 62 of 50 hours", card(ownPioneer(nov.sent("62"), dec), null).completedLabel)
        // No months at all: no card, as before.
        assertNull(ministryGoalProgress(publisher(pioneer = "regular"), null))
    }

    @Test
    fun `an auxiliary pioneer's card follows the month of the sent report`() {
        // A one-month approval for December, in December: November's ordinary report decides, so no card yet.
        val approvedDec = dec.copy(auxiliaryApproved = true)
        assertNull(ministryGoalProgress(publisher().copy(isSelf = true, months = listOf(nov.sent(null), approvedDec)), logged(1950)))
        // In January, before December is sent: the approved month counts, with nothing yet.
        val january = publisher().copy(isSelf = true, months = listOf(approvedDec, jan))
        val waiting = card(january, logged(1950))
        assertFalse(waiting.isPioneer)
        assertEquals(30, waiting.targetHours)
        assertEquals("0 of 30 hours", waiting.completedLabel)
        assertEquals("30 hours to go", waiting.remainingLabel)
        assertNull(waiting.notice)
        // Once December's report is sent the card shows its hours, and still does not disappear.
        val sent = card(january.copy(months = listOf(approvedDec.sent("31", auxiliary = true), jan)))
        assertEquals("December report: 31 of 30 hours", sent.completedLabel)
        assertEquals("Goal reached", sent.remainingLabel)
        // Sent early in December, it shows at once.
        val early = card(publisher().copy(isSelf = true, months = listOf(nov.sent(null), approvedDec.sent("12.50", auxiliary = true))))
        assertEquals("December report: 12.5 of 30 hours", early.completedLabel)
        assertEquals("17.5 hours to go", early.remainingLabel)

        // Continuous auxiliary pioneer: last month's sent report; a month sent without the tick has no card.
        val continuous = publisher().copy(isSelf = true, isContinuousAuxiliary = true, months = listOf(nov, dec))
        assertEquals("0 of 30 hours", card(continuous).completedLabel)
        assertEquals(
            "November report: 30 of 30 hours",
            card(continuous.copy(months = listOf(nov.sent("30", auxiliary = true), dec))).completedLabel,
        )
        assertNull(ministryGoalProgress(continuous.copy(months = listOf(nov.sent(null, auxiliary = false), dec))))
        // Someone else's auxiliary month, on a regular pioneer's phone: never the phone's log.
        assertEquals(
            "November report: 30 of 30 hours",
            card(continuous.copy(isSelf = false, months = listOf(nov.sent("30", auxiliary = true), dec)), logged(1950)).completedLabel,
        )

        // A plain publisher has no card.
        assertNull(ministryGoalProgress(publisher().copy(isSelf = true, months = listOf(nov, dec)), logged(1950)))
    }

    /** An auxiliary pioneer's log for December 2026, with the goal he chose for the month. */
    private fun auxiliaryLogged(minutes: Int, goalHours: Int = 15, approved: Boolean = true, failed: Boolean = false) =
        PioneerHoursSummaryUiState(
            PioneerHoursSummary(2026, 12, doneMinutes = minutes, goalMinutes = goalHours * 60, auxiliary = true, approved = approved),
            failed,
        )

    @Test
    fun `the phone's own auxiliary pioneer with time logged sees the running month against the goal he chose`() {
        val approvedDec = dec.copy(auxiliaryApproved = true)
        val own = publisher().copy(isSelf = true, months = listOf(nov.sent(null), approvedDec))

        // 6 hours logged toward 15: shown from the log, though the newest sent report is November's ordinary one.
        val log = card(own, auxiliaryLogged(360))
        assertFalse(log.isPioneer)
        assertEquals(15, log.targetHours)
        assertEquals(0.4f, requireNotNull(log.fraction), 0.0001f)
        assertEquals("6 h of 15 hours", log.completedLabel)
        assertEquals("9 h to go", log.remainingLabel)
        assertNull(log.notice)
        // The same two helpers as the Pioneer hours screen.
        val progress = PioneerProgress(doneMinutes = 360, goalMinutes = 900)
        assertEquals(pioneerProgressLabel(progress), log.completedLabel)
        assertEquals(pioneerRemainingLabel(progress), log.remainingLabel)
        // The usual 30 hours when that is the month's goal; reached is said, and the bar never overfills.
        val thirty = card(own, auxiliaryLogged(360, goalHours = 30))
        assertEquals(30, thirty.targetHours)
        assertEquals("6 h of 30 hours", thirty.completedLabel)
        assertEquals("24 h to go", thirty.remainingLabel)
        val reached = card(own, auxiliaryLogged(930))
        assertEquals("15 h 30 min of 15 hours", reached.completedLabel)
        assertEquals("Goal reached", reached.remainingLabel)
        assertEquals(1f, requireNotNull(reached.fraction), 0f)
        // A continuous auxiliary pioneer sees it the same way.
        val continuous = publisher().copy(isSelf = true, isContinuousAuxiliary = true, months = listOf(nov.sent("30", auxiliary = true), dec))
        assertEquals("6 h of 15 hours", card(continuous, auxiliaryLogged(360)).completedLabel)

        // A report already sent for December and the log: the larger, never the sum, against the chosen goal.
        val sentEarly = own.copy(months = listOf(nov.sent(null), approvedDec.sent("12.50", auxiliary = true)))
        val reportLarger = card(sentEarly, auxiliaryLogged(360))
        assertFalse(reportLarger.isPioneer)
        assertEquals(15, reportLarger.targetHours)
        assertEquals("December report: 12.5 of 15 hours", reportLarger.completedLabel)
        assertEquals("2.5 hours to go", reportLarger.remainingLabel)
        val logLarger = card(sentEarly, auxiliaryLogged(840))
        assertEquals("14 h of 15 hours", logLarger.completedLabel)
        assertEquals("1 h to go", logLarger.remainingLabel)
        // Exactly the same: the log's own wording.
        assertEquals("12 h 30 min of 15 hours", card(sentEarly, auxiliaryLogged(750)).completedLabel)
    }

    @Test
    fun `an auxiliary pioneer with nothing logged keeps the sent report, against the goal chosen for that very month`() {
        val approvedDec = dec.copy(auxiliaryApproved = true)
        val own = publisher().copy(isSelf = true, months = listOf(nov.sent(null), approvedDec))
        // Nothing logged and December not sent: November's ordinary report decides, so no card (as without a log).
        assertNull(ministryGoalProgress(own, auxiliaryLogged(0)))
        // December sent early, nothing logged: its hours against the 15 chosen for December.
        val sentEarly = own.copy(months = listOf(nov.sent(null), approvedDec.sent("12.50", auxiliary = true)))
        val fallback = card(sentEarly, auxiliaryLogged(0))
        assertFalse(fallback.isPioneer)
        assertEquals(15, fallback.targetHours)
        assertEquals("December report: 12.5 of 15 hours", fallback.completedLabel)
        assertEquals("2.5 hours to go", fallback.remainingLabel)
        assertNull(fallback.notice)
        // Without the log the same report is measured against the usual 30.
        assertEquals("December report: 12.5 of 30 hours", card(sentEarly).completedLabel)
        // The goal belongs to December only: November's auxiliary report keeps 30.
        val continuous = publisher().copy(isSelf = true, isContinuousAuxiliary = true, months = listOf(nov.sent("20", auxiliary = true), dec))
        val november = card(continuous, auxiliaryLogged(0))
        assertEquals(30, november.targetHours)
        assertEquals("November report: 20 of 30 hours", november.completedLabel)
        assertEquals("10 hours to go", november.remainingLabel)

        // A month that is not approved (also a read-only one) gives nothing from the log: the report, at 30.
        for (log in listOf(auxiliaryLogged(360, approved = false), auxiliaryLogged(0, approved = false))) {
            assertEquals("December report: 12.5 of 30 hours", card(sentEarly, log).completedLabel)
            assertNull(card(sentEarly, log).notice)
            assertNull(ministryGoalProgress(own, log))
        }

        // Not read yet, or the first read failed: an auxiliary pioneer's card neither waits nor warns, and never shows 0 from it.
        for (log in listOf(PioneerHoursSummaryUiState(), PioneerHoursSummaryUiState(failed = true))) {
            assertNull(ministryGoalProgress(own, log))
            val shown = card(sentEarly, log)
            assertEquals("December report: 12.5 of 30 hours", shown.completedLabel)
            assertNull(shown.notice)
            assertTrue(shown.fraction != null)
        }
        // A newer read failed: the earlier total stays and is marked, on the log and on the report beside it.
        val stale = card(own, auxiliaryLogged(360, failed = true))
        assertEquals("6 h of 15 hours", stale.completedLabel)
        assertEquals(GOAL_LOG_STALE_MESSAGE, stale.notice)
        assertEquals(GOAL_LOG_STALE_MESSAGE, card(sentEarly, auxiliaryLogged(0, failed = true)).notice)
        assertEquals(GOAL_LOG_STALE_MESSAGE, card(sentEarly, auxiliaryLogged(360, failed = true)).notice)
    }

    @Test
    fun `an auxiliary pioneer's log is only ever the phone's own publisher's, and never a regular pioneer's`() {
        val approvedDec = dec.copy(auxiliaryApproved = true)
        // Someone the phone reports for: the sent report at 30, never this phone's log or its goal.
        val child = publisher().copy(isSelf = false, months = listOf(nov.sent(null), approvedDec.sent("12.50", auxiliary = true)))
        for (log in listOf(auxiliaryLogged(360), auxiliaryLogged(0), null)) {
            assertEquals("December report: 12.5 of 30 hours", card(child, log).completedLabel)
        }
        assertNull(ministryGoalProgress(child.copy(months = listOf(nov.sent(null), approvedDec)), auxiliaryLogged(360)))
        // A regular pioneer's phone that still holds an auxiliary total from before: the report, no waiting line.
        val nowRegular = ownPioneer(nov.sent("62"), dec)
        val shown = card(nowRegular, auxiliaryLogged(360))
        assertTrue(shown.isPioneer)
        assertEquals("November report: 62 of 50 hours", shown.completedLabel)
        assertNull(shown.notice)
        // A regular pioneer's total on the phone of someone who is one no longer: not used either.
        val nowPublisher = publisher().copy(isSelf = true, months = listOf(nov.sent(null), approvedDec.sent("12.50", auxiliary = true)))
        assertEquals("December report: 12.5 of 30 hours", card(nowPublisher, logged(1950)).completedLabel)
    }

    private fun valid(
        person: SelfReportPerson,
        shared: Boolean = true,
        studies: String = "",
        auxiliary: Boolean = false,
        hours: String = "",
        remarks: String = "",
    ) = (draft(person, shared, studies, auxiliary, hours, remarks) as SelfReportDraft.Valid).input

    private fun draft(
        person: SelfReportPerson,
        shared: Boolean = true,
        studies: String = "",
        auxiliary: Boolean = false,
        hours: String = "",
        remarks: String = "",
    ) = selfReportDraft(person, month(2, due = true), shared, studies, auxiliary, hours, remarks)

    private fun month(month: Int, due: Boolean, dueFrom: String? = "2030-%02d-01".format(month + 1), report: SelfReport? = null) =
        SelfReportMonth(month, 2030, report, due = due, dueFrom = dueFrom?.let(LocalDate::parse))

    private fun publisher(pioneer: String = "none") = SelfReportPerson(
        participantId = "child",
        displayName = "Anele Moyo",
        isSelf = false,
        pioneerStatus = pioneer,
        isContinuousAuxiliary = false,
        months = emptyList(),
    )

    private fun report(sentBy: String) = SelfReport(
        sharedInMinistry = true,
        bibleStudies = 0,
        auxiliaryPioneer = false,
        hours = null,
        remarks = null,
        sentBy = sentBy,
        locked = sentBy == "congregation",
    )
}

package za.org.congregationassistant.ui

import java.io.IOException
import java.nio.file.Files
import java.nio.file.Path
import java.time.LocalDate
import java.time.YearMonth
import java.util.Locale
import org.json.JSONObject
import org.junit.After
import org.junit.Assert.assertEquals
import org.junit.Assert.assertFalse
import org.junit.Assert.assertNull
import org.junit.Assert.assertSame
import org.junit.Assert.assertTrue
import org.junit.Before
import org.junit.Test
import za.org.congregationassistant.data.JsonCodec
import za.org.congregationassistant.data.SelfReportOverview
import za.org.congregationassistant.ui.screens.monthlyReportRowText

class MonthlyReportPromptTest {
    private val originalLocale = Locale.getDefault()

    /** GET /reports on 16 November 2026, from contracts/fixtures/mobile-self-reports-v1.json. */
    private val fixture = JSONObject(Files.readString(findRepositoryFile("contracts/fixtures/mobile-self-reports-v1.json")))
    private val overview: SelfReportOverview = JsonCodec.selfReportOverview(fixture.getJSONObject("overview").toString())

    @Before
    fun useEnglish() = Locale.setDefault(Locale.ENGLISH)

    @After
    fun restoreLocale() = Locale.setDefault(originalLocale)

    @Test
    fun theCardShowsUntilItIsHidden() {
        assertTrue(monthlyReportPromptVisible(hiddenFor = null, today = LocalDate.parse("2026-10-10")))
    }

    @Test
    fun aHiddenCardStaysHiddenForTheRestOfThatMonth() {
        val october = YearMonth.parse("2026-10")
        assertFalse(monthlyReportPromptVisible(october, LocalDate.parse("2026-10-10")))
        assertFalse(monthlyReportPromptVisible(october, LocalDate.parse("2026-10-31")))
    }

    @Test
    fun theCardComesBackWhenTheNextReportIsDue() {
        assertTrue(monthlyReportPromptVisible(YearMonth.parse("2026-10"), LocalDate.parse("2026-11-01")))
        assertTrue(monthlyReportPromptVisible(YearMonth.parse("2026-12"), LocalDate.parse("2027-01-01")))
        // A phone whose clock was set back still shows it rather than hiding it for good.
        assertTrue(monthlyReportPromptVisible(YearMonth.parse("2026-11"), LocalDate.parse("2026-10-31")))
    }

    @Test
    fun nothingIsAskedForWhileTheMonthIsStillRunning() {
        // Ruth sent October, and November is not due until 1 December: no card at all.
        val ruth = overview.copy(people = overview.people.take(1))
        assertNull(monthlyReportPromptText(ruth))
        // Nothing loaded yet asks for nothing either.
        assertNull(monthlyReportPromptText(null))
    }

    @Test
    fun aDueMonthThatWasNeverSentIsAskedFor() {
        // Anele's October is the only due month without a report; Thabo joined in November.
        assertEquals("Anele Moyo’s report for October 2026 has not been sent yet.", monthlyReportPromptText(overview))

        val ruth = overview.people[0]
        val ruthUnsent = ruth.copy(months = listOf(ruth.months[0].copy(report = null), ruth.months[1]))
        assertEquals(
            "Your report for October 2026 has not been sent yet.",
            monthlyReportPromptText(overview.copy(people = listOf(ruthUnsent))),
        )
        assertEquals(
            "2 reports for October 2026 have not been sent yet.",
            monthlyReportPromptText(overview.copy(people = listOf(ruthUnsent) + overview.people.drop(1))),
        )
    }

    @Test
    fun theRowSaysTheMonthAndWhoseReportIsMissing() {
        val ruth = overview.people[0]
        val ruthUnsent = ruth.copy(months = listOf(ruth.months[0].copy(report = null), ruth.months[1]))
        val own = monthlyReportRowText(overview.copy(people = listOf(ruthUnsent)))
        assertEquals("October report", own?.title)
        assertEquals("Not sent yet", own?.line)
        // A screen reader hears the whole sentence.
        assertEquals("Your report for October 2026 has not been sent yet.", own?.sentence)

        val anele = monthlyReportRowText(overview)
        assertEquals("October report", anele?.title)
        assertEquals("Anele Moyo, not sent yet", anele?.line)

        val both = monthlyReportRowText(overview.copy(people = listOf(ruthUnsent) + overview.people.drop(1)))
        assertEquals("October reports", both?.title)
        assertEquals("2 not sent yet", both?.line)

        // Nothing due, or nothing loaded: no row.
        assertNull(monthlyReportRowText(overview.copy(people = overview.people.take(1))))
        assertNull(monthlyReportRowText(null))
    }

    @Test
    fun anOlderPluginKeepsTheCardForEveryUnsentMonth() {
        val older = JSONObject(fixture.getJSONObject("overview").toString())
        val people = older.getJSONArray("people")
        for (index in 0 until people.length()) {
            val months = people.getJSONObject(index).getJSONArray("reports")
            for (month in 0 until months.length()) {
                months.getJSONObject(month).remove("due")
                months.getJSONObject(month).remove("dueFrom")
            }
        }

        assertEquals(
            "6 reports for October 2026 and November 2026 have not been sent yet.",
            monthlyReportPromptText(JsonCodec.selfReportOverview(older.toString())),
        )
    }

    @Test
    fun aFullLoadReadsTheReportsForTheCardAndKeepsThemWhenItCannot() {
        val shown = SelfReportUiState(overview = overview, loading = false, message = "Report for October 2026 sent.", sentCount = 1)
        val fresh = overview.copy(people = overview.people.take(1))

        val loaded = selfReportsAfterLoad(shown, Result.success(fresh), permitted = true)
        assertEquals(fresh, loaded?.overview)
        assertEquals(1, loaded?.sentCount)
        assertEquals("Report for October 2026 sent.", loaded?.message)
        assertFalse(loaded!!.loading)
        assertEquals(fresh, selfReportsAfterLoad(null, Result.success(fresh), permitted = true)?.overview)
        // Offline or refused: the last reports stay, and no error is added.
        assertSame(shown, selfReportsAfterLoad(shown, Result.failure(IOException("offline")), permitted = true))
        assertNull(selfReportsAfterLoad(null, Result.failure(IOException("offline")), permitted = true))
        // Not read this time (the card is hidden): what is shown stays.
        assertSame(shown, selfReportsAfterLoad(shown, null, permitted = true))
        // A report being sent keeps its own state until WordPress answers it.
        val sending = shown.copy(saving = true)
        assertSame(sending, selfReportsAfterLoad(sending, Result.success(fresh), permitted = true))
        // A phone that can no longer send reports keeps none.
        assertNull(selfReportsAfterLoad(shown, Result.success(fresh), permitted = false))
    }

    private fun findRepositoryFile(relativePath: String): Path {
        val start = Path.of(System.getProperty("user.dir")).toAbsolutePath()
        return generateSequence(start) { it.parent }
            .map { it.resolve(relativePath) }
            .firstOrNull { Files.isRegularFile(it) }
            ?: error("Could not find shared contract fixture: $relativePath")
    }
}

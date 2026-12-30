package za.org.congregationassistant.ui.screens

import java.time.LocalDate
import java.time.YearMonth
import java.util.Locale
import org.junit.Assert.assertEquals
import org.junit.Assert.assertFalse
import org.junit.Assert.assertNull
import org.junit.Assert.assertTrue
import org.junit.Test
import za.org.congregationassistant.data.ApiException
import za.org.congregationassistant.data.AwayTalk
import za.org.congregationassistant.data.awayTalkScheduleFileName
import za.org.congregationassistant.data.isReportFileName
import za.org.congregationassistant.ui.PUBLIC_TALK_EXPORT_TIMEOUT_MESSAGE
import za.org.congregationassistant.ui.PUBLIC_TALK_EXPORT_UPDATE_MESSAGE
import za.org.congregationassistant.ui.PdfShare
import za.org.congregationassistant.ui.publicTalkExportFailureMessage
import za.org.congregationassistant.ui.publicTalkSchedulePeriodLabel

class PublicTalkExportTest {
    @Test
    fun `the schedule starts from last month to four months ahead, for one to three months`() {
        assertEquals(
            listOf("2026-10", "2026-11", "2026-12", "2027-01", "2027-02", "2027-03").map(YearMonth::parse),
            publicTalkExportStartMonths(LocalDate.parse("2026-11-14")),
        )
        assertEquals(listOf(1, 2, 3), PUBLIC_TALK_EXPORT_MONTH_COUNTS)
    }

    @Test
    fun `the months are named as the PDF names them`() {
        assertEquals("December 2026", publicTalkSchedulePeriodLabel(12, 2026, 1, Locale.ENGLISH))
        assertEquals("December 2026 – February 2027", publicTalkSchedulePeriodLabel(12, 2026, 3, Locale.ENGLISH))
        assertEquals("November 2026 – December 2026", publicTalkSchedulePeriodLabel(11, 2026, 2, Locale.ENGLISH))
    }

    @Test
    fun `a shared schedule is offered as the talk schedule, a report as before`() {
        val report = PdfShare("content://x/1", "clm-field-service-2026-10-all-groups.pdf", "October 2026")
        assertEquals("Field service report, October 2026", report.subject)
        assertEquals("Share field-service report", report.chooserTitle)
    }

    @Test
    fun `a failed export says what to do in the schedule's own words`() {
        // An older plugin has no route for it.
        assertEquals(
            PUBLIC_TALK_EXPORT_UPDATE_MESSAGE,
            publicTalkExportFailureMessage(ApiException(404, "rest_no_route", "No route was found")),
        )
        assertEquals(PUBLIC_TALK_EXPORT_TIMEOUT_MESSAGE, publicTalkExportFailureMessage(java.net.SocketTimeoutException()))
        // The shared PDF allowance is used up: the server's own words.
        val limited = ApiException(429, "rate_limited", "This phone has prepared several PDFs already. Wait a few minutes before preparing another.")
        assertEquals(limited.message, publicTalkExportFailureMessage(limited))
        // Anything else is left to the usual message.
        assertNull(publicTalkExportFailureMessage(ApiException(403, "forbidden", "No")))
        assertNull(publicTalkExportFailureMessage(java.io.IOException("offline")))
    }

    @Test
    fun `the first step asks for the congregation's weekend meeting day`() {
        val sundays = listOf(LocalDate.parse("2026-11-15"), LocalDate.parse("2026-11-22"))
        val saturdays = listOf(LocalDate.parse("2026-11-14"), LocalDate.parse("2026-11-21"))
        val defaultLocale = Locale.getDefault()
        Locale.setDefault(Locale.ENGLISH)
        try {
            assertEquals("Which Sunday?", publicTalkDateQuestion(sundays))
            assertEquals("Which Saturday?", publicTalkDateQuestion(saturdays))
            assertEquals("Which date?", publicTalkDateQuestion(sundays + saturdays))
            assertEquals("Which date?", publicTalkDateQuestion(emptyList()))
        } finally {
            Locale.setDefault(defaultLocale)
        }
    }

    @Test
    fun `what was typed survives the dialog being recreated`() {
        val draft = PublicTalkDetailsDraft("23", "Who Rules?", "54", true, "Vic Visitor", "Hollybank", true, false)
        val saved = with(PublicTalkDetailsDraftSaver) { androidx.compose.runtime.saveable.SaverScope { true }.save(draft) }
        assertEquals(draft, PublicTalkDetailsDraftSaver.restore(requireNotNull(saved)))
        assertEquals(PublicTalkDetailsDraft("", "", "", false, "", "", false, false), NEW_PUBLIC_TALK_DRAFT)
    }

    @Test
    fun `away talks PDF file names and default date range match the plugin`() {
        assertEquals("clm-away-talks-2026-12.pdf", awayTalkScheduleFileName("2026-12-06", "2026-12-27"))
        assertEquals("clm-away-talks-2026-12-to-2027-03.pdf", awayTalkScheduleFileName("2026-12-06", "2027-03-14"))
        assertTrue(isReportFileName("clm-away-talks-2026-12.pdf"))
        assertTrue(isReportFileName("clm-away-talks-2026-12-to-2027-03.pdf"))
        assertFalse(isReportFileName("../clm-away-talks-2026-12.pdf"))

        val today = LocalDate.parse("2026-11-25")
        val talks = listOf(
            AwayTalk("a-past", "2026-11-08", "p-1", "Ada", null, 1, "Past", false, "North", "", 1),
            AwayTalk("a-1", "2026-12-06", "p-1", "Ada", null, 42, "Love", false, "Hollybank", "", 1),
            AwayTalk("a-2", "2027-02-14", "p-2", "Ben", null, 7, "Mercy", false, "Westside", "", 1),
        )
        assertEquals(
            LocalDate.parse("2026-12-06") to LocalDate.parse("2027-02-14"),
            defaultAwayTalkExportRange(talks, today),
        )
        assertEquals(
            today to today.plusDays(180),
            defaultAwayTalkExportRange(emptyList(), today),
        )
    }
}

package za.org.congregationassistant.ui

import java.io.IOException
import java.net.SocketTimeoutException
import org.junit.Assert.assertEquals
import org.junit.Assert.assertNull
import org.junit.Assert.assertTrue
import org.junit.Test
import za.org.congregationassistant.data.ApiException

class ReportShareFailureMessageTest {
    @Test
    fun `a plugin without the report route asks for an update`() {
        val missing = ApiException(404, "rest_no_route", "No route was found matching the URL and request method.")

        assertEquals(REPORT_PDF_UPDATE_MESSAGE, reportShareFailureMessage(missing))
    }

    @Test
    fun `a slow render is not reported as a lost connection`() {
        val message = reportShareFailureMessage(SocketTimeoutException("Read timed out"))

        assertEquals(REPORT_PDF_TIMEOUT_MESSAGE, message)
        assertTrue(!message!!.contains("internet connection"))
    }

    @Test
    fun `the server's own rate-limit answer is shown as sent`() {
        val limited = ApiException(429, "rate_limited", "This phone has prepared several report PDFs already. Wait a few minutes before preparing another.")

        assertEquals(limited.message, reportShareFailureMessage(limited))
    }

    @Test
    fun `other failures keep the usual messages`() {
        assertNull(reportShareFailureMessage(ApiException(403, "group_forbidden", "You are not allowed to access this group.")))
        assertNull(reportShareFailureMessage(ApiException(404, "local_binary_request_failed", "Request failed")))
        assertNull(reportShareFailureMessage(IOException("connection reset")))
        assertNull(reportShareFailureMessage(IllegalArgumentException("bad month")))
    }
}

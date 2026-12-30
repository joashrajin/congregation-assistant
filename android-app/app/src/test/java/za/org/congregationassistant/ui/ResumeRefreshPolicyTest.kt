package za.org.congregationassistant.ui

import org.junit.Assert.assertFalse
import org.junit.Assert.assertTrue
import org.junit.Test
import za.org.congregationassistant.data.ApiException

class ResumeRefreshPolicyTest {
    @Test
    fun `returning to the app reloads only when the last load is a few minutes old`() {
        val loadedAt = 1_000_000L

        assertFalse(shouldRefreshOnResume(loadedAt, loadedAt + 30_000, hasData = true))
        assertFalse(
            shouldRefreshOnResume(loadedAt, loadedAt + RESUME_REFRESH_INTERVAL_MILLIS - 1, hasData = true),
        )
        assertTrue(
            shouldRefreshOnResume(loadedAt, loadedAt + RESUME_REFRESH_INTERVAL_MILLIS, hasData = true),
        )
    }

    @Test
    fun `nothing on screen, a first load, or a reset clock always reloads`() {
        assertTrue(shouldRefreshOnResume(1_000L, 2_000L, hasData = false))
        assertTrue(shouldRefreshOnResume(null, 2_000L, hasData = true))
        // elapsedRealtime restarts after a reboot; never trust a "future" load.
        assertTrue(shouldRefreshOnResume(5_000L, 2_000L, hasData = true))
    }

    @Test
    fun `only the server's request limit counts as rate limited`() {
        assertTrue(ApiException(429, "clm_rate_limited", "Too many").isRateLimited())
        assertTrue(ApiException(429, "unknown_error", "Too many").isRateLimited())
        assertFalse(ApiException(503, "unavailable", "Down").isRateLimited())
        assertFalse(IllegalStateException("no").isRateLimited())
    }

    @Test
    fun aTappedMessageNotificationNeedsAReadThatBeganAfterTheTap() {
        val tapped = 1_000_000L
        assertTrue(messagesReadNeeded(tapped, null))
        // Opened 140 seconds ago: no load is due, and the one there was did not see the message.
        assertTrue(messagesReadNeeded(tapped, tapped - 140_000))
        // The return to the app started a load, which brings the messages itself.
        assertFalse(messagesReadNeeded(tapped, tapped))
        assertFalse(messagesReadNeeded(tapped, tapped + 20))
    }
}

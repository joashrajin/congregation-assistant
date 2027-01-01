package za.org.congregationassistant.ui.screens

import java.time.LocalDate
import org.junit.Assert.assertEquals
import org.junit.Test

class TerritoryDialogShellTest {
    @Test
    fun `territoryDateBounds clamps to congregation today and notBefore`() {
        val fallback = LocalDate.parse("2030-06-15")
        assertEquals(
            LocalDate.parse("2020-01-15")..LocalDate.parse("2030-01-15"),
            territoryDateBounds(today = "2030-01-15", fallbackToday = fallback),
        )
        assertEquals(
            LocalDate.parse("2029-11-02")..LocalDate.parse("2030-01-15"),
            territoryDateBounds(today = "2030-01-15", notBefore = "2029-11-02", fallbackToday = fallback),
        )
        // A notBefore later than today never produces an empty or inverted calendar range.
        assertEquals(
            LocalDate.parse("2030-01-15")..LocalDate.parse("2030-01-15"),
            territoryDateBounds(today = "2030-01-15", notBefore = "2030-02-01", fallbackToday = fallback),
        )
        assertEquals(
            LocalDate.parse("2020-06-15")..fallback,
            territoryDateBounds(today = null, notBefore = "invalid", fallbackToday = fallback),
        )
    }

    @Test
    fun `territoryDialogConfirmLabel switches between saving, retry, and default labels`() {
        assertEquals(
            "Working…",
            territoryDialogConfirmLabel(
                actionSaving = true,
                hasServerError = false,
                confirmLabel = "Mark complete",
            ),
        )
        assertEquals(
            "Sending…",
            territoryDialogConfirmLabel(
                actionSaving = true,
                hasServerError = true,
                confirmLabel = "Send request",
                savingLabel = "Sending…",
            ),
        )
        assertEquals(
            "Try again",
            territoryDialogConfirmLabel(
                actionSaving = false,
                hasServerError = true,
                confirmLabel = "Approve request",
            ),
        )
        assertEquals(
            "Give out",
            territoryDialogConfirmLabel(
                actionSaving = false,
                hasServerError = false,
                confirmLabel = "Give out",
            ),
        )
    }
}

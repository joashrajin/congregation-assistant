package za.org.congregationassistant.ui.screens

import org.junit.Assert.assertEquals
import org.junit.Test

class TerritoryDialogShellTest {
    @Test
    fun `filterIsoDateInput keeps only digits and hyphens up to ten characters`() {
        assertEquals("2030-01-15", filterIsoDateInput("2030-01-15"))
        assertEquals("2030-01-15", filterIsoDateInput("2030-01-1599"))
        assertEquals("203001-15", filterIsoDateInput(" 2030/01-15abc! "))
        assertEquals("2030-01-15", filterIsoDateInput("a2b0c3d0-01-15"))
        assertEquals("", filterIsoDateInput("abc/def"))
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

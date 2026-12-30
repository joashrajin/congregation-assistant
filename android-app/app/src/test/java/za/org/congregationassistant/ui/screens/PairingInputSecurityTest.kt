package za.org.congregationassistant.ui.screens

import androidx.compose.foundation.ExperimentalFoundationApi
import androidx.compose.foundation.text.input.TextFieldState
import androidx.compose.foundation.text.input.setTextAndPlaceCursorAtEnd
import org.junit.Assert.assertEquals
import org.junit.Assert.assertFalse
import org.junit.Test

class PairingInputSecurityTest {
    @Test
    fun `server input is bounded before validation`() {
        val oversized = "x".repeat(MAX_PAIRING_SERVER_LENGTH + 20)

        assertEquals(
            MAX_PAIRING_SERVER_LENGTH,
            boundedPairingServerInput(oversized).length,
        )
    }

    @Test
    fun `ordinary server input is preserved`() {
        val server = "https://example.org/wp-json/clm-mobile/v1"

        assertEquals(server, boundedPairingServerInput(server))
    }

    @OptIn(ExperimentalFoundationApi::class)
    @Test
    fun `programmatic pairing secrets cannot be restored through undo`() {
        val state = TextFieldState()
        state.setTextAndPlaceCursorAtEnd("older-secret")

        setPairingCodeWithoutUndoHistory(state, "newer-secret")
        assertFalse(state.undoState.canUndo)

        setPairingCodeWithoutUndoHistory(state, "")
        assertFalse(state.undoState.canUndo)
        assertEquals("", state.text.toString())
    }
}

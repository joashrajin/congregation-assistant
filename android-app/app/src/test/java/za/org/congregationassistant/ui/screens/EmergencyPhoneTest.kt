package za.org.congregationassistant.ui.screens

import org.junit.Assert.assertEquals
import org.junit.Assert.assertNull
import org.junit.Test

/** What the Call button hands to the dialler from a phone number typed as free text. */
class EmergencyPhoneTest {
    @Test
    fun `an ordinary number is dialled without its spacing`() {
        assertEquals("0821111111", dialableNumber("082 111 1111"))
        assertEquals("+27820000000", dialableNumber("+27 82 000 0000"))
        assertEquals("0111234567", dialableNumber("(011) 123-4567"))
        assertEquals("0821234567", dialableNumber("082.123.4567"))
        assertEquals("0821234567", dialableNumber("082 123 4567"))
        assertEquals("112", dialableNumber("112"))
    }

    @Test
    fun `notes around a number are left out`() {
        assertEquals("0821234567", dialableNumber("Home: 082 123 4567"))
        assertEquals("0821234567", dialableNumber("082 123 4567 (work)"))
        assertEquals("0821234567", dialableNumber("082 123 4567 / 083 765 4321"))
        assertEquals("0821234567", dialableNumber("082 123 4567 ext 12"))
    }

    @Test
    fun `codes and pauses never reach the dialler`() {
        // Star and hash codes can change phone settings on some networks.
        assertEquals("0821234567", dialableNumber("**21*0821234567#"))
        assertEquals("0821234567", dialableNumber("0821234567,,,*21#"))
        assertEquals("0821234567", dialableNumber("0821234567;123"))
        assertNull(dialableNumber("*#06#"))
        assertNull(dialableNumber("#31#"))
        for (typed in listOf("**21*0821234567#", "0821234567,,1#", "tel:+27821234567?x=1", "082 123 4567 wait")) {
            val number = checkNotNull(dialableNumber(typed))
            assertEquals(typed, true, number.all { it == '+' || it in '0'..'9' })
            assertEquals(typed, false, number.drop(1).contains('+'))
        }
    }

    @Test
    fun `text with no usable number offers nothing to call`() {
        assertNull(dialableNumber(""))
        assertNull(dialableNumber("ask at the hall"))
        assertNull(dialableNumber("12"))
        assertNull(dialableNumber("+"))
        assertNull(dialableNumber("9".repeat(21)))
    }
}

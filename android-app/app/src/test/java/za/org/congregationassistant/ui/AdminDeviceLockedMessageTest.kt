package za.org.congregationassistant.ui

import org.junit.Assert.assertEquals
import org.junit.Test

class AdminDeviceLockedMessageTest {
    @Test
    fun `older phones are told to lock and unlock while newer ones are told to unlock`() {
        assertEquals("Lock and unlock this phone, then try again.", adminDeviceLockedMessage(sdkInt = 29))
        assertEquals("Lock and unlock this phone, then try again.", adminDeviceLockedMessage(sdkInt = 34))
        assertEquals(
            "Unlock this phone, then try the WordPress-account action again.",
            adminDeviceLockedMessage(sdkInt = 35),
        )
    }
}

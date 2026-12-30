package za.org.congregationassistant.data

import org.junit.Assert.assertEquals
import org.junit.Assert.assertFalse
import org.junit.Assert.assertNull
import org.junit.Assert.assertTrue
import org.junit.Test

class DeviceSecurityPolicyTest {
    @Test
    fun `administrator pairing requires android ten before any key is created`() {
        assertEquals(
            AdminPairingBlockReason.ANDROID_VERSION,
            adminPairingBlockReason(
                mode = DeviceMode.ADMIN,
                sdkInt = 28,
                deviceSecure = true,
            ),
        )
        assertEquals(
            AdminPairingBlockReason.SCREEN_LOCK,
            adminPairingBlockReason(
                mode = DeviceMode.ADMIN,
                sdkInt = 29,
                deviceSecure = false,
            ),
        )
        assertNull(
            adminPairingBlockReason(
                mode = DeviceMode.ADMIN,
                sdkInt = 29,
                deviceSecure = true,
            ),
        )
        assertNull(
            adminPairingBlockReason(
                mode = DeviceMode.ADMIN,
                sdkInt = 35,
                deviceSecure = true,
            ),
        )
        assertNull(
            adminPairingBlockReason(
                mode = DeviceMode.PARTICIPANT,
                sdkInt = 29,
                deviceSecure = false,
            ),
        )
    }

    @Test
    fun `admin session is rejected when device has no secure screen lock`() {
        assertTrue(
            adminSessionRequiresSecureDevice(
                mode = DeviceMode.ADMIN,
                deviceSecure = false,
            ),
        )
    }

    @Test
    fun `admin session is allowed when device has secure screen lock`() {
        assertFalse(
            adminSessionRequiresSecureDevice(
                mode = DeviceMode.ADMIN,
                deviceSecure = true,
            ),
        )
    }

    @Test
    fun `participant session remains allowed without screen lock`() {
        assertFalse(
            adminSessionRequiresSecureDevice(
                mode = DeviceMode.PARTICIPANT,
                deviceSecure = false,
            ),
        )
    }
}

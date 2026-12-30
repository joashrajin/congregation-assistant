package za.org.congregationassistant.ui.screens

import org.junit.Assert.assertEquals
import org.junit.Test
import za.org.congregationassistant.data.DeviceMode
import za.org.congregationassistant.data.DeviceProfile
import za.org.congregationassistant.data.ParticipantIdentity

class InitialStateCopyTest {
    @Test
    fun `loading copy changes to a refresh instruction after failure`() {
        assertEquals("Loading the meeting schedule…", scheduleLoadMessage(loading = true))
        assertEquals(
            "The schedule isn’t available yet. Select Refresh to try again.",
            scheduleLoadMessage(loading = false),
        )
        assertEquals("Loading your assignments…", assignmentsLoadMessage(loading = true))
        assertEquals(
            "Your assignments aren’t available yet. Refresh to try again.",
            assignmentsLoadMessage(loading = false),
        )
    }

    @Test
    fun `connection heading reflects profile and refresh state`() {
        assertEquals(
            "Checking secure connection…",
            secureConnectionHeading(profileAvailable = false, loading = true),
        )
        assertEquals(
            "Secure connection saved",
            secureConnectionHeading(profileAvailable = false, loading = false),
        )
        assertEquals(
            "Connected securely",
            secureConnectionHeading(profileAvailable = true, loading = false),
        )
    }

    @Test
    fun `linked administrator identity includes the participant name`() {
        assertEquals(
            "WordPress account access — linked to Jonah Rowan",
            connectionIdentity(
                profile = profile(
                    mode = DeviceMode.ADMIN,
                    participantName = "Jonah Rowan",
                ),
                loading = false,
            ),
        )
        assertEquals(
            "WordPress account access",
            connectionIdentity(
                profile = profile(mode = DeviceMode.ADMIN),
                loading = false,
            ),
        )
    }

    @Test
    fun `role labels distinguish coordinator service secretary and group overseer`() {
        assertEquals(
            "Coordinator access",
            connectionIdentity(profile(mode = DeviceMode.ADMIN, wpRole = "clm_coordinator"), loading = false),
        )
        assertEquals(
            "Service Overseer access",
            connectionIdentity(profile(mode = DeviceMode.ADMIN, wpRole = "clm_service_overseer"), loading = false),
        )
        assertEquals(
            "Secretary access",
            connectionIdentity(profile(mode = DeviceMode.ADMIN, wpRole = "clm_secretary"), loading = false),
        )
        assertEquals(
            "Group Overseer access",
            connectionIdentity(profile(mode = DeviceMode.ADMIN, wpRole = "clm_group_overseer"), loading = false),
        )
        assertEquals(
            "Administrator access",
            connectionIdentity(profile(mode = DeviceMode.ADMIN, isAdministrator = true), loading = false),
        )
    }

    @Test
    fun `participant identity and loading fallbacks remain unchanged`() {
        assertEquals(
            "Keith Rowan",
            connectionIdentity(
                profile = profile(
                    mode = DeviceMode.PARTICIPANT,
                    participantName = "Keith Rowan",
                ),
                loading = false,
            ),
        )
        assertEquals("Checking this phone…", connectionIdentity(null, loading = true))
        assertEquals(
            "Profile details aren’t available yet.",
            connectionIdentity(null, loading = false),
        )
    }

    private fun profile(
        mode: DeviceMode,
        participantName: String? = null,
        wpRole: String? = null,
        isAdministrator: Boolean = false,
    ) = DeviceProfile(
        deviceId = "device-1",
        mode = mode,
        scopes = listOf("schedule:read"),
        participant = ParticipantIdentity(
            id = participantName?.let { "participant-1" },
            displayName = participantName,
        ),
        accessExpiresAt = "2030-01-01 00:15:00",
        refreshExpiresAt = "2030-01-31 00:00:00",
        wpRole = wpRole,
        isAdministrator = isAdministrator,
    )
}

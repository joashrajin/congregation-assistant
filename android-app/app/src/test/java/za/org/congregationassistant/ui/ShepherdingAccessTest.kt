package za.org.congregationassistant.ui

import java.nio.file.Files
import java.nio.file.Path
import org.junit.Assert.assertEquals
import org.junit.Assert.assertFalse
import org.junit.Assert.assertTrue
import org.junit.Test
import za.org.congregationassistant.data.DeviceMode
import za.org.congregationassistant.data.DeviceProfile
import za.org.congregationassistant.data.ParticipantIdentity
import za.org.congregationassistant.data.Schedule

/** Who gets More > Shepherding calls, on which phone, and what goes when that changes. */
class ShepherdingAccessTest {
    private val adminScopes = listOf("schedule:read", "assignments:self")
    private val participantScopes = listOf("session:self", "assignments:self")
    private val schedule = Schedule("2030-01-01", "2030-01-31", emptyList(), emptyList(), emptyList())

    private fun profile(mode: DeviceMode, scopes: List<String>, canManageShepherding: Boolean) = DeviceProfile(
        deviceId = "device-1",
        mode = mode,
        scopes = scopes,
        participant = ParticipantIdentity("p-1", "Carl Elder"),
        accessExpiresAt = "2030-01-01 00:00:00",
        refreshExpiresAt = "2030-02-01 00:00:00",
        canManageShepherding = canManageShepherding,
    )

    @Test
    fun anAdministratorPhoneFollowsMeOrTheSchedule() {
        // An elder who is not the Coordinator: /schedule says false (Coordinator only), /me says true.
        assertEquals(ShepherdingAccess.SHOWN, shepherdingAccess(administrator = true, profileSays = true, scheduleSays = false, deviceSecure = true))
        // The Coordinator with an older plugin, whose /me has no flag.
        assertEquals(ShepherdingAccess.SHOWN, shepherdingAccess(administrator = true, profileSays = false, scheduleSays = true, deviceSecure = true))
        assertEquals(ShepherdingAccess.NONE, shepherdingAccess(administrator = true, profileSays = false, scheduleSays = false, deviceSecure = true))
        // An administrator phone has its own screen-lock block, so the lock does not change this.
        assertEquals(ShepherdingAccess.SHOWN, shepherdingAccess(administrator = true, profileSays = true, scheduleSays = false, deviceSecure = false))
    }

    @Test
    fun aPublisherPhoneFollowsMeAndNeedsAScreenLock() {
        assertEquals(ShepherdingAccess.SHOWN, shepherdingAccess(administrator = false, profileSays = true, scheduleSays = false, deviceSecure = true))
        assertEquals(
            ShepherdingAccess.SCREEN_LOCK_NEEDED,
            shepherdingAccess(administrator = false, profileSays = true, scheduleSays = false, deviceSecure = false),
        )
        // The schedule's flag is never a publisher phone's.
        assertEquals(ShepherdingAccess.NONE, shepherdingAccess(administrator = false, profileSays = false, scheduleSays = true, deviceSecure = true))
    }

    @Test
    fun anAdminElderKeepsShepherdingWhenTheScheduleSaysCoordinatorOnly() {
        val session = AppSession("device-1", DeviceMode.ADMIN, adminScopes)
        val state = AppUiState(
            session = session,
            profile = profile(DeviceMode.ADMIN, adminScopes, canManageShepherding = true),
            schedule = schedule.copy(canManageShepherding = false),
        )
        assertTrue(state.canManageShepherding())
        assertTrue(AppTab.SHEPHERDING in state.tabsFor(adminScopes))
        val notAnElder = state.copy(profile = profile(DeviceMode.ADMIN, adminScopes, canManageShepherding = false))
        assertFalse(notAnElder.canManageShepherding())
        assertFalse(AppTab.SHEPHERDING in notAnElder.tabsFor(adminScopes))
    }

    @Test
    fun aPublisherPhoneWithoutAScreenLockKeepsTheTabButLoadsNothing() {
        val session = AppSession("device-1", DeviceMode.PARTICIPANT, participantScopes)
        val unlocked = AppUiState(
            session = session,
            profile = profile(DeviceMode.PARTICIPANT, participantScopes, canManageShepherding = true),
            deviceSecure = false,
        )
        assertEquals(ShepherdingAccess.SCREEN_LOCK_NEEDED, unlocked.shepherdingAccess())
        assertFalse(unlocked.canManageShepherding())
        assertTrue(AppTab.SHEPHERDING in unlocked.tabsFor(participantScopes))
        val locked = unlocked.copy(deviceSecure = true)
        assertTrue(locked.canManageShepherding())
        assertTrue(AppTab.SHEPHERDING in locked.tabsFor(participantScopes))
    }

    @Test
    fun theOverviewIsReadAgainAfterASaveWhenThePhoneHasOne() {
        val session = AppSession("device-1", DeviceMode.PARTICIPANT, participantScopes)
        val state = AppUiState(session = session, loading = false)
        assertTrue(state.reloadsOverviewAfterShepherdingWrite())
        // A load already on its way reads the assignments.
        assertFalse(state.copy(loading = true).reloadsOverviewAfterShepherdingWrite())
        // An administrator phone not linked to a publisher has no Overview.
        val noOverview = AppUiState(session = AppSession("device-1", DeviceMode.ADMIN, listOf("schedule:read")), loading = false)
        assertFalse(noOverview.reloadsOverviewAfterShepherdingWrite())
    }

    @Test
    fun theParticipantLoadKeepsOrDropsShepherdingAndRefreshesAnOpenPage() {
        val source = Files.readString(findRepositoryFile("android-app/app/src/main/java/za/org/congregationassistant/ui/AppViewModel.kt"))
        val participantLoad = source.substringAfter("private suspend fun loadParticipantData(")
            .substringBefore("private fun loadedTerritoryServant(")
        // The tab is offered as /me says (the bottom bar's tabsFor does the same), so a reload
        // never closes an open Shepherding page and its Edit dialog.
        assertTrue(participantLoad.contains("profileSays = nextProfile?.canManageShepherding == true,"))
        assertTrue(participantLoad.contains("deviceSecure = deviceSecure,\n        )\n        val available = availableTabs("))
        assertTrue(participantLoad.contains("canManageShepherding = shepherdingAfterLoad != ShepherdingAccess.NONE,"))
        // The calls and their notes leave memory with the access or the screen lock.
        assertTrue(participantLoad.contains("shepherding = state.shepherding.takeIf { shepherdingAfterLoad == ShepherdingAccess.SHOWN },"))
        // An open page is read again after a full load, not after a reload a refusal started.
        assertTrue(
            participantLoad.contains(
                "if (!scheduleOnly && state.tab == AppTab.SHEPHERDING && state.canManageShepherding()) refreshShepherding()",
            ),
        )
        val adminLoad = source.substringAfter("private suspend fun loadConnectedDataNow(")
            .substringBefore("private suspend fun loadParticipantData(")
        assertTrue(adminLoad.contains("scheduleOnly = scheduleOnly,\n                    )"))
    }

    @Test
    fun loadsAndSavesReadTheScreenLockFirstAndASaveRereadsTheOverview() {
        val source = Files.readString(findRepositoryFile("android-app/app/src/main/java/za/org/congregationassistant/ui/AppViewModel.kt"))
        val refresh = source.substringAfter("fun refreshShepherding() {").substringBefore("fun openShepherdingDialog(")
        assertTrue(refresh.indexOf("recheckShepherdingScreenLock()") in 0 until refresh.indexOf("if (!state.canManageShepherding()) return"))
        val write = source.substringAfter("private fun writeShepherding(").substringBefore("// ---- More > Shepherding > Group visits")
        assertTrue(write.indexOf("recheckShepherdingScreenLock()") in 0 until write.indexOf("if (!state.canManageShepherding()) return"))
        assertTrue(write.contains("if (state.reloadsOverviewAfterShepherdingWrite()) {"))
        assertTrue(write.contains("loadConnectedData(keepNotice = true, scheduleOnly = true)"))
        // Without a lock the calls and their notes go at once.
        val recheck = source.substringAfter("private fun recheckShepherdingScreenLock() {").substringBefore("private fun recheckGroupLeaderScreenLock()")
        assertTrue(recheck.contains("if (state.shepherding != null && !state.canManageShepherding()) state = state.copy(shepherding = null)"))
    }

    private fun findRepositoryFile(relativePath: String): Path {
        val start = Path.of(System.getProperty("user.dir")).toAbsolutePath()
        return generateSequence(start) { it.parent }
            .map { it.resolve(relativePath) }
            .firstOrNull(Files::isRegularFile)
            ?: error("Could not find repository file: $relativePath")
    }
}

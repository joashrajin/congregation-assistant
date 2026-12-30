package za.org.congregationassistant.ui

import java.io.IOException
import java.nio.file.Files
import java.nio.file.Path
import org.junit.Assert.assertNull
import org.junit.Assert.assertSame
import org.junit.Assert.assertTrue
import org.junit.Test
import za.org.congregationassistant.data.ApiException
import za.org.congregationassistant.data.HallDutyPlan

/** What a full load keeps, and which tabs it offers, for the hall plan and Connect links. */
class LoadTabsPolicyTest {
    private val shown = HallDutyPlan(true, 1, "2030-01-06", "2030-01-06", "Example North", emptyList(), emptyList())
    private val loaded = HallDutyPlan(false, 1, "2030-01-06", "2030-01-06", "Example North", emptyList(), emptyList())

    @Test
    fun theHallPlanFollowsWordPressAndAFailedLoadKeepsTheLastOne() {
        assertSame(loaded, hallDutiesAfterLoad(shown, Result.success(loaded)))
        // Offline or a server error: the last plan stays, and with it the tab.
        assertSame(shown, hallDutiesAfterLoad(shown, Result.failure(IOException("offline"))))
        assertSame(shown, hallDutiesAfterLoad(shown, Result.failure(ApiException(503, "unavailable", "Busy"))))
        // An older plugin without the route has no plan.
        assertNull(hallDutiesAfterLoad(shown, Result.failure(ApiException(404, "rest_no_route", "No route"))))
        // A reload that did not ask keeps what is shown.
        assertSame(shown, hallDutiesAfterLoad(shown, null))
    }

    @Test
    fun aParticipantPhoneAsksForTheHallPlanAndAnAdminReloadKeepsConnectLinks() {
        val source = Files.readString(
            findRepositoryFile("android-app/app/src/main/java/za/org/congregationassistant/ui/AppViewModel.kt"),
        )
        val participantLoad = source.substringAfter("private suspend fun loadParticipantData(")
            .substringBefore("private fun loadedTerritoryServant(")
        // A cleaning coordinator paired as a plain participant gets Hall cleaning.
        assertTrue(participantLoad.contains("captureRequest { api.hallDuties() }"))
        assertTrue(participantLoad.contains("canPlanHallDuties = hallDuties?.canEdit == true"))
        // The administrator load's tabs include Connect links for the Coordinator and Secretary,
        // so a reload never moves them off it.
        val adminTabs = source.substringAfter("val hallDuties = hallDutiesAfterLoad(state.hallDuties, hallDutiesResult)")
            .substringBefore("state = state.copy(")
        assertTrue(adminTabs.contains("canManageConnectLinks = current.mode == DeviceMode.ADMIN"))
    }

    @Test
    fun bothLoadsReadThePhonesOwnReportsForTheOverviewCard() {
        val source = Files.readString(
            findRepositoryFile("android-app/app/src/main/java/za/org/congregationassistant/ui/AppViewModel.kt"),
        )
        val participantLoad = source.substringAfter("private suspend fun loadParticipantData(")
            .substringBefore("private fun loadedTerritoryServant(")
        assertTrue(participantLoad.contains("if (includeOwnAssignments && reportPromptWanted()) {"))
        assertTrue(participantLoad.contains("selfReports = selfReportsAfterLoad(state.selfReports, selfReportsResult, canSendOwnReports(participantScopes))"))
        // An administrator linked to a publisher has the Overview too; a schedule edit's reload skips it.
        val adminLoad = source.substringAfter("private suspend fun loadConnectedDataNow(")
            .substringBefore("private suspend fun loadParticipantData(")
        assertTrue(adminLoad.contains("if (!scheduleOnly && loadPlan.ownAssignments && reportPromptWanted()) {"))
        assertTrue(adminLoad.contains("canSendOwnReports(effectiveScopes),"))
    }

    private fun findRepositoryFile(relativePath: String): Path {
        val start = Path.of(System.getProperty("user.dir")).toAbsolutePath()
        return generateSequence(start) { it.parent }
            .map { it.resolve(relativePath) }
            .firstOrNull(Files::isRegularFile)
            ?: error("Could not find repository file: $relativePath")
    }
}

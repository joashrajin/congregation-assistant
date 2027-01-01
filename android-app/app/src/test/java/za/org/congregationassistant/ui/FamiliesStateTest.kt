package za.org.congregationassistant.ui

import java.io.File
import java.io.IOException
import org.junit.Assert.assertEquals
import org.junit.Assert.assertFalse
import org.junit.Assert.assertNull
import org.junit.Assert.assertTrue
import org.junit.Test
import za.org.congregationassistant.data.ApiException
import za.org.congregationassistant.data.DeviceMode
import za.org.congregationassistant.data.EmergencyOverview
import za.org.congregationassistant.data.EmergencyParticipantOption
import za.org.congregationassistant.data.Family
import za.org.congregationassistant.data.FamilyList
import za.org.congregationassistant.data.FamilyMember
import za.org.congregationassistant.data.TerritoryGroup
import za.org.congregationassistant.ui.screens.familyMemberTasks
import za.org.congregationassistant.ui.screens.familyMemberTitle

/** People > Families: what the page holds, and what a change or a refusal does to it. */
class FamiliesStateTest {
    private val alex = FamilyMember("m-1", "p-1", "Alex", "Example", "Father", isPrimaryContact = true, canReportForFamily = true, current = true)
    private val sam = FamilyMember("m-2", "p-2", "Sam", "Sample", null, isPrimaryContact = false, canReportForFamily = false, current = false)
    private val example = Family("f-1", 1, "North", "Example family", listOf(alex))
    private val sample = Family("f-2", 2, "North", "Sample family", listOf(sam))
    private val second = Family("f-3", 1, "North", "Second family", emptyList())
    private val list = FamilyList(listOf(TerritoryGroup(2, "North"), TerritoryGroup(1, "North")), listOf(sample, example, second))
    private val session = AppSession("device-1", DeviceMode.ADMIN, listOf(SCHEDULE_READ_SCOPE, PARTICIPANTS_READ_SCOPE, EMERGENCY_READ_SCOPE))
    private val manager = AppUiState(
        session = session,
        tab = AppTab.FAMILIES,
        emergency = EmergencyOverview(emptyList(), emptyList(), canManageEmergency = true),
        families = FamiliesUiState(list = list),
    )

    // ---- The list ------------------------------------------------------------------

    @Test
    fun `two groups with the same name keep their own families, in WordPress's order`() {
        assertEquals(
            listOf(FamilyGroup(2, "North", listOf(sample)), FamilyGroup(1, "North", listOf(example, second))),
            list.byGroup(),
        )
        assertEquals(emptyList<FamilyGroup>(), list.copy(families = emptyList()).byGroup())
    }

    @Test
    fun `a member's line says who it is and what they do for the others`() {
        assertEquals("Alex Example (Father)", familyMemberTitle(alex))
        assertEquals("Primary contact \u00b7 Can send reports", familyMemberTasks(alex))
        assertEquals("Can send reports", familyMemberTasks(alex.copy(isPrimaryContact = false)))
        assertEquals("Sam Sample", familyMemberTitle(sam))
        assertNull(familyMemberTasks(sam))
        // What the form fills in by itself is no relationship.
        assertEquals("Sam Sample", familyMemberTitle(sam.copy(relationship = "Member")))
        assertEquals("Unnamed publisher", familyMemberTitle(sam.copy(firstName = "", lastName = "")))
    }

    // ---- The dialogs ---------------------------------------------------------------

    @Test
    fun `an open dialog goes with its family, and what was read for it goes too`() {
        assertTrue(familyDialogStillOpen(FamilyDialog.Add, list))
        assertTrue(familyDialogStillOpen(FamilyDialog.Edit("f-1"), list))
        assertFalse(familyDialogStillOpen(FamilyDialog.Edit("f-9"), list))
        assertFalse(familyDialogStillOpen(FamilyDialog.ConfirmDelete("f-9"), list))
        assertFalse(familyDialogStillOpen(FamilyDialog.Add, null))

        val open = FamiliesUiState(
            list = list,
            dialog = FamilyDialog.Edit("f-1"),
            editing = example.copy(notes = "Blue gate."),
            publishers = listOf(EmergencyParticipantOption("p-1", 1, "Alex", "Example")),
            publishersError = "There is no connection.",
            dialogError = "Not saved.",
        )
        assertEquals(FamiliesUiState(list = list), open.withoutDialog())
        assertTrue(AppUiState(families = open).appDialogOpen())
        assertFalse(AppUiState(families = open.withoutDialog()).appDialogOpen())
    }

    @Test
    fun `the form offers the group's publishers, and a member WordPress no longer offers`() {
        val offered = listOf(EmergencyParticipantOption("p-3", 2, "Jordan", "Example"))
        assertEquals(offered, FamiliesUiState(list = list, publishers = offered).memberChoices())
        val editing = FamiliesUiState(list = list, editing = sample, publishers = offered)
        assertEquals(offered + EmergencyParticipantOption("p-2", 2, "Sam", "Sample", active = false), editing.memberChoices())
        // Once: one that is offered is not added again.
        val withSam = offered + EmergencyParticipantOption("p-2", 2, "Sam", "Sample", active = false)
        assertEquals(withSam, editing.copy(publishers = withSam).memberChoices())
        // While they are read, or could not be, the form says that.
        assertEquals(emptyList<EmergencyParticipantOption>(), editing.copy(publishers = emptyList()).memberChoices())
    }

    @Test
    fun `a family in a group that is no longer offered keeps it in the form`() {
        assertEquals(list.groups, list.groupChoices(null))
        assertEquals(list.groups, list.groupChoices(example))
        assertEquals(list.groups + TerritoryGroup(7, "Old group"), list.groupChoices(example.copy(groupId = 7, groupLabel = "Old group")))
    }

    // ---- Refusals ------------------------------------------------------------------

    @Test
    fun `an older plugin is told in plain words`() {
        val old = ApiException(404, "rest_no_route", "No route was found matching the URL and request method.")
        assertEquals(FAMILIES_UPDATE_MESSAGE, familyProblem(old))
        assertTrue(FAMILIES_UPDATE_MESSAGE.contains("update the WordPress plugin"))
        // It is not a family that has gone.
        assertFalse(familyWriteRefusal(old, letsMembersReport = false).accessLost)
        assertNull(familyProblem(IOException("down")))
    }

    @Test
    fun `a refusal for one group leaves the page, any other ends it`() {
        val oneGroup = ApiException(403, "group_forbidden", "You are not allowed to access this group.")
        val reports = familyWriteRefusal(oneGroup, letsMembersReport = true)
        assertEquals(FAMILY_REPORTS_REFUSED_MESSAGE, reports.message)
        assertFalse(reports.accessLost)
        // Without that choice WordPress's own words are the right ones.
        assertNull(familyWriteRefusal(oneGroup, letsMembersReport = false).message)

        val none = familyWriteRefusal(ApiException(403, "forbidden", "You cannot do that."), letsMembersReport = true)
        assertEquals(FAMILIES_REFUSED_MESSAGE, none.message)
        assertTrue(none.accessLost)

        val gone = familyWriteRefusal(ApiException(404, "not_found", "Family not found."), letsMembersReport = false)
        assertTrue(gone.reload)
        assertFalse(gone.accessLost)
        assertEquals(
            FAMILY_MOVE_REFUSED_MESSAGE,
            familyWriteRefusal(ApiException(409, "rekey_required", "Move requires a rekey."), letsMembersReport = false).message,
        )
    }

    @Test
    fun `a family that somebody else changed is not said to be gone`() {
        val said = "This family was changed after you opened it, so nothing was saved."
        for (code in listOf("stale_row", "clm_stale_row")) {
            val changed = familyWriteRefusal(ApiException(409, code, said), letsMembersReport = false)
            assertEquals(said, changed.message)
            assertTrue(changed.reload)
            assertFalse(changed.accessLost)
        }
        val gone = familyWriteRefusal(ApiException(404, "not_found", "Family not found."), letsMembersReport = false)
        assertEquals("This family is no longer there. The list has been refreshed.", gone.message)
    }

    @Test
    fun `an account that may no longer manage families keeps nothing of them`() {
        val still = EmergencyOverview(listOf(TerritoryGroup(1, "North")), emptyList(), canManageEmergency = true)
        assertEquals(manager.copy(emergency = still), manager.withEmergencyFamilies(still))
        assertTrue(manager.canManageFamilies())

        val onlySees = still.copy(canManageEmergency = false)
        val left = manager.copy(emergencyManage = EmergencyManageUiState(showFamilyEditor = true)).withEmergencyFamilies(onlySees)
        assertNull(left.families)
        assertEquals(EmergencyManageUiState(), left.emergencyManage)
        assertEquals(AppTab.EMERGENCY, left.tab)
        assertEquals(FAMILIES_REFUSED_MESSAGE, left.error)
        assertFalse(left.canManageFamilies())
        // On another screen nothing is said: nothing was taken from what the person sees.
        val elsewhere = manager.copy(tab = AppTab.SCHEDULE).withEmergencyFamilies(onlySees)
        assertEquals(AppTab.SCHEDULE, elsewhere.tab)
        assertNull(elsewhere.error)
        assertNull(elsewhere.families)
    }

    @Test
    fun `the tab is there for whoever may manage families, and for nobody else`() {
        val scopes = session.scopes
        assertTrue(AppTab.FAMILIES in manager.tabsFor(scopes))
        assertFalse(AppTab.FAMILIES in manager.copy(emergency = null).tabsFor(scopes))
        val onlySees = manager.copy(emergency = EmergencyOverview(emptyList(), emptyList(), canManageEmergency = false))
        assertFalse(AppTab.FAMILIES in onlySees.tabsFor(scopes))
        assertTrue(AppTab.EMERGENCY in onlySees.tabsFor(scopes))
    }

    // ---- The view model ------------------------------------------------------------

    private val viewModel = File(System.getProperty("user.dir"), "src/main/java/za/org/congregationassistant/ui/AppViewModel.kt").readText()

    private fun body(start: String): String {
        assertTrue(start, start in viewModel)
        return viewModel.substringAfter(start).substringBefore("\n    }\n")
    }

    @Test
    fun `the publishers are read again each time a family is added or edited`() {
        val open = body("fun openFamilyDialog(")
        assertTrue(open.contains("families.withoutDialog().copy(dialog = dialog)"))
        assertTrue(open.contains("if (dialog !is FamilyDialog.ConfirmDelete) loadFamilyPublishers()"))
        assertTrue(open.contains("if (dialog is FamilyDialog.Edit) loadEditedFamily()"))
        // On Emergency info too, where they were read once until the app was started again.
        listOf("fun openAddEmergencyFamily() {", "fun openEditEmergencyFamily() {").forEach { start ->
            assertTrue(start, body(start).trimEnd().endsWith("loadEmergencyParticipants()"))
        }
        assertFalse("participantsLoaded" in viewModel)
    }

    @Test
    fun `a change is told on Families, where it was made`() {
        val save = body("fun saveFamily(")
        assertTrue(save.contains("\"Family added.\""))
        assertTrue(save.contains("\"Family updated.\""))
        assertTrue(body("fun deleteFamily(dialog: FamilyDialog.ConfirmDelete) {").contains("\"Family deleted.\""))
        val write = body("private fun writeFamily(")
        assertTrue(write.contains("notice = notice,"))
        // Not left behind on Emergency info, whose own messages show there.
        assertFalse(write.contains("updateEmergencyManage"))
        assertTrue(write.contains("refreshFamilies()"))
        assertTrue(write.contains("rereadEmergencyFamilies(session)"))
    }

    @Test
    fun `the families leave the phone's memory with the connection and with the right to them`() {
        assertNull(manager.withoutConnectedData().families)
        val adminLoad = viewModel.substringAfter("private suspend fun loadConnectedDataNow(").substringBefore("private suspend fun loadParticipantData(")
        assertTrue(adminLoad.contains("families = state.families.takeIf { AppTab.FAMILIES in available },"))
        assertTrue(adminLoad.contains("canManageFamilies = emergencyAfterLoad?.canManageEmergency == true,"))
    }
}

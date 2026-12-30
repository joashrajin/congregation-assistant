package za.org.congregationassistant.ui

import java.nio.file.Files
import java.nio.file.Path
import org.junit.Assert.assertFalse
import org.junit.Assert.assertTrue
import org.junit.Test
import za.org.congregationassistant.ui.screens.SPECIAL_EVENT_CIRCUIT_OVERSEER_ADD_HINT
import za.org.congregationassistant.ui.screens.SPECIAL_EVENT_NOTES_HINT
import za.org.congregationassistant.ui.screens.SPECIAL_EVENT_TITLE_HINT

/** What a reload keeps of More > Special events, what a save reloads, and what the dialog says. */
class SpecialEventsLoadPolicyTest {
    private val viewModel: String by lazy {
        Files.readString(findRepositoryFile("android-app/app/src/main/java/za/org/congregationassistant/ui/AppViewModel.kt"))
    }

    @Test
    fun aFullLoadKeepsTheCoordinatorOnSpecialEventsAndDropsItWhenAccessGoes() {
        val adminLoad = viewModel.substringAfter("private suspend fun loadConnectedDataNow(")
            .substringBefore("private suspend fun loadParticipantData(")
        val tabs = adminLoad.substringAfter("val available = availableTabs(").substringBefore("val nextProfile =")
        assertTrue(
            tabs.contains(
                "canManageSpecialEvents = current.mode == DeviceMode.ADMIN && scheduleAfterLoad?.canManageSpecialEvents == true",
            ),
        )
        // The bundle (notes included) and any open dialog go with the screen.
        assertTrue(adminLoad.contains("specialEvents = state.specialEvents.takeIf { AppTab.SPECIAL_EVENTS in available },"))
    }

    @Test
    fun aSaveReloadsOnlyTheScheduleAndKeepsItsNotice() {
        val writer = viewModel.substringAfter("private fun writeSpecialEvent(")
            .substringBefore("private fun reloadScheduleAfterRefusal(")
        assertTrue(writer.contains("loadConnectedData(keepNotice = true, keepError = true, scheduleOnly = true)"))
        assertFalse(writer.contains("scheduleOnly = false"))
    }

    @Test
    fun theDialogSaysWhoSeesTitlesAndNotes() {
        assertTrue(SPECIAL_EVENT_TITLE_HINT.contains("all publishers"))
        assertTrue(SPECIAL_EVENT_NOTES_HINT.contains("Never shown to publishers"))
        assertFalse(SPECIAL_EVENT_NOTES_HINT.contains("Coordinator"))
        assertTrue(SPECIAL_EVENT_CIRCUIT_OVERSEER_ADD_HINT.isNotBlank())
        val dialog = Files.readString(
            findRepositoryFile("android-app/app/src/main/java/za/org/congregationassistant/ui/screens/SpecialEventsDialogs.kt"),
        )
        assertTrue(dialog.contains("supportingText = { Text(SPECIAL_EVENT_TITLE_HINT) }"))
        assertTrue(dialog.contains("supportingText = { Text(SPECIAL_EVENT_NOTES_HINT) }"))
        assertFalse(dialog.contains("Coordinator only"))
        // WordPress does not require the name, so neither does the app.
        assertFalse(dialog.contains("Enter the Circuit Overseer's name"))
    }

    @Test
    fun aTalkConflictNoticeSetsWarningAndStaysPersistent() {
        val writer = viewModel.substringAfter("private fun writeSpecialEvent(")
            .substringBefore("private fun reloadScheduleAfterRefusal(")
        assertTrue(writer.contains("noticeWarning = talkNotice != null,"))

        // Dismissing an error about something else leaves it: only its own Dismiss takes it away.
        val dismissMessage = viewModel.substringAfter("fun dismissMessage() {").substringBefore("fun dismissNotice() {")
        assertTrue(dismissMessage.contains("notice = state.notice.takeIf { state.noticeWarning },"))

        val app = Files.readString(
            findRepositoryFile("android-app/app/src/main/java/za/org/congregationassistant/CongregationAssistantApp.kt"),
        )
        assertTrue(app.contains("isWarning = state.noticeWarning,"))
        assertTrue(app.contains("autoDismissMillis = NOTICE_AUTO_DISMISS_MILLIS.takeIf { !hasUndo && !state.noticeWarning },"))

        val common = Files.readString(
            findRepositoryFile("android-app/app/src/main/java/za/org/congregationassistant/ui/screens/Common.kt"),
        )
        assertTrue(common.contains("isWarning -> InfoPanelSeverity.Warning"))
        assertTrue(common.contains("""title = if (isError || isWarning) "Action needed" else "Done","""))
    }

    @Test
    fun theEditDialogGuardsUnsavedChangesFromOutsideTaps() {
        val dialog = Files.readString(
            findRepositoryFile("android-app/app/src/main/java/za/org/congregationassistant/ui/screens/SpecialEventsDialogs.kt"),
        )
        assertTrue(dialog.contains("dismissOnClickOutside = unchanged,"))
    }

    private fun findRepositoryFile(relativePath: String): Path {
        val start = Path.of(System.getProperty("user.dir")).toAbsolutePath()
        return generateSequence(start) { it.parent }
            .map { it.resolve(relativePath) }
            .firstOrNull(Files::isRegularFile)
            ?: error("Could not find repository file: $relativePath")
    }
}

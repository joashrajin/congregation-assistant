package za.org.congregationassistant.ui

import java.io.IOException
import org.junit.Assert.assertEquals
import org.junit.Assert.assertFalse
import org.junit.Assert.assertNull
import org.junit.Assert.assertTrue
import org.junit.Test
import za.org.congregationassistant.data.ApiException
import za.org.congregationassistant.data.DeviceMode
import za.org.congregationassistant.data.Directory
import za.org.congregationassistant.data.DirectoryEntry
import za.org.congregationassistant.data.TerritoryGroup

/**
 * Unit tests for ViewModel-owned publisher dialog state transitions (`saveParticipant` and
 * `addParticipant`), inline error delivery, saving guards, background refresh survival, and
 * cleanup on scope loss, tab navigation, or disconnection.
 */
class DirectoryDialogStateTest {
    private val writeScopes = listOf(SCHEDULE_READ_SCOPE, PARTICIPANTS_READ_SCOPE, PARTICIPANTS_WRITE_SCOPE)
    private val readOnlyScopes = listOf(SCHEDULE_READ_SCOPE, PARTICIPANTS_READ_SCOPE)

    private val directory = Directory(
        groups = listOf(TerritoryGroup(1, "North"), TerritoryGroup(2, "South")),
        entries = listOf(
            DirectoryEntry("p-1", 1, "Monica Archer", "Monica", "Archer"),
            DirectoryEntry("p-2", 2, "Edwin Bird", "Edwin", "Bird"),
        ),
    )

    private fun directoryState(
        scopes: List<String> = writeScopes,
        tab: AppTab = AppTab.DIRECTORY,
        currentDirectory: Directory? = directory,
    ) = AppUiState(
        session = AppSession("device-1", DeviceMode.ADMIN, scopes),
        directory = currentDirectory,
        tab = tab,
    )

    @Test
    fun `opening create and edit dialogs requires write scope and valid target`() {
        val openedCreate = directoryState().withOpenedDirectoryDialog(DirectoryDialog.Create)
        assertEquals(DirectoryDialog.Create, openedCreate.directoryDialog)
        assertNull(openedCreate.directoryDialogError)
        assertTrue(openedCreate.appDialogOpen())

        val openedEdit = directoryState().withOpenedDirectoryDialog(DirectoryDialog.Edit("p-1"))
        assertEquals(DirectoryDialog.Edit("p-1"), openedEdit.directoryDialog)
        assertNull(openedEdit.directoryDialogError)
        assertTrue(openedEdit.appDialogOpen())

        // Unknown entry or empty groups cannot open a dialog.
        assertNull(directoryState().withOpenedDirectoryDialog(DirectoryDialog.Edit("missing")).directoryDialog)
        assertNull(
            directoryState(currentDirectory = directory.copy(groups = emptyList()))
                .withOpenedDirectoryDialog(DirectoryDialog.Create)
                .directoryDialog,
        )

        // Read-only devices cannot open publisher dialogs.
        assertNull(directoryState(scopes = readOnlyScopes).withOpenedDirectoryDialog(DirectoryDialog.Create).directoryDialog)
        assertNull(directoryState(scopes = readOnlyScopes).withOpenedDirectoryDialog(DirectoryDialog.Edit("p-1")).directoryDialog)
    }

    @Test
    fun `dismissal and reopening are ignored while directorySaving is true`() {
        val savingEdit = directoryState()
            .withOpenedDirectoryDialog(DirectoryDialog.Edit("p-1"))
            .withDirectoryWriteStarted()
        assertTrue(savingEdit.directorySaving)
        assertEquals(DirectoryDialog.Edit("p-1"), savingEdit.directoryDialog)

        val afterCloseAttempt = savingEdit.withClosedDirectoryDialog()
        assertEquals(DirectoryDialog.Edit("p-1"), afterCloseAttempt.directoryDialog)
        assertTrue(afterCloseAttempt.directorySaving)

        val afterReopenAttempt = savingEdit.withOpenedDirectoryDialog(DirectoryDialog.Create)
        assertEquals(DirectoryDialog.Edit("p-1"), afterReopenAttempt.directoryDialog)
    }

    @Test
    fun `saveParticipant failure keeps edit dialog open with inline error and clears main-screen error`() {
        val started = directoryState()
            .withOpenedDirectoryDialog(DirectoryDialog.Edit("p-1"))
            .withDirectoryWriteStarted()

        val failed = started.withDirectoryWriteFailed("Server unavailable. Try again.")
        assertFalse(failed.directorySaving)
        assertEquals(DirectoryDialog.Edit("p-1"), failed.directoryDialog)
        assertEquals("Server unavailable. Try again.", failed.directoryDialogError)
        assertNull(failed.error)

        // Retrying clears the previous inline error immediately.
        val retried = failed.withDirectoryWriteStarted()
        assertTrue(retried.directorySaving)
        assertNull(retried.directoryDialogError)

        // Succeeding closes the dialog and sets the saved notice.
        val succeeded = retried.withDirectoryWriteSucceeded(added = false, savedDisplayName = "Monica Archer")
        assertFalse(succeeded.directorySaving)
        assertNull(succeeded.directoryDialog)
        assertNull(succeeded.directoryDialogError)
        assertEquals("Saved Monica Archer.", succeeded.notice)
        assertFalse(succeeded.appDialogOpen())
    }

    @Test
    fun `addParticipant failure keeps create dialog open with inline error and closes on success`() {
        val started = directoryState()
            .withOpenedDirectoryDialog(DirectoryDialog.Create)
            .withDirectoryWriteStarted()

        val failed = started.withDirectoryWriteFailed("Duplicate name.")
        assertFalse(failed.directorySaving)
        assertEquals(DirectoryDialog.Create, failed.directoryDialog)
        assertEquals("Duplicate name.", failed.directoryDialogError)
        assertNull(failed.error)

        val succeeded = failed
            .withDirectoryWriteStarted()
            .withDirectoryWriteSucceeded(added = true, savedDisplayName = "Helen Bird")
        assertFalse(succeeded.directorySaving)
        assertNull(succeeded.directoryDialog)
        assertNull(succeeded.directoryDialogError)
        assertEquals("Added Helen Bird.", succeeded.notice)
    }

    @Test
    fun `failure after dialog already closed falls back to main-screen error`() {
        val failed = directoryState()
            .copy(directorySaving = true)
            .withDirectoryWriteFailed("Connection lost.")
        assertFalse(failed.directorySaving)
        assertNull(failed.directoryDialog)
        assertNull(failed.directoryDialogError)
        assertEquals("Connection lost.", failed.error)
    }

    @Test
    fun `background directory refresh keeps open dialog until target or write scope is lost`() {
        val editOpen = directoryState()
            .withOpenedDirectoryDialog(DirectoryDialog.Edit("p-1"))
            .copy(directoryDialogError = "Try again")

        val refreshedDirectory = directory.copy(
            entries = directory.entries + DirectoryEntry("p-3", 2, "Helen Bird", "Helen", "Bird"),
        )
        val afterRefresh = editOpen.copy(directory = refreshedDirectory).withValidatedDirectoryDialog()
        assertEquals(DirectoryDialog.Edit("p-1"), afterRefresh.directoryDialog)
        assertEquals("Try again", afterRefresh.directoryDialogError)

        // Removing the edited entry closes the edit dialog.
        val entryRemoved = editOpen.copy(
            directory = directory.copy(entries = directory.entries.filterNot { it.id == "p-1" }),
        ).withValidatedDirectoryDialog()
        assertNull(entryRemoved.directoryDialog)
        assertNull(entryRemoved.directoryDialogError)

        // Losing participants:write scope closes the dialog cleanly.
        val scopeLost = editOpen.copy(
            session = AppSession("device-1", DeviceMode.ADMIN, readOnlyScopes),
        ).withValidatedDirectoryDialog()
        assertNull(scopeLost.directoryDialog)
        assertNull(scopeLost.directoryDialogError)
    }

    @Test
    fun `scope loss during write, leaving directory tab, and disconnection close dialog cleanly`() {
        val openEdit = directoryState()
            .withOpenedDirectoryDialog(DirectoryDialog.Edit("p-1"))
            .copy(directoryDialogError = "Offline")

        val scopeLostWrite = openEdit.withDirectoryWriteScopeLost()
        assertFalse(scopeLostWrite.directorySaving)
        assertNull(scopeLostWrite.directoryDialog)
        assertNull(scopeLostWrite.directoryDialogError)
        assertEquals("This phone is no longer allowed to change publisher records.", scopeLostWrite.error)

        val leftTab = openEdit.copy(tab = AppTab.SCHEDULE).withoutHiddenDirectoryDialog()
        assertNull(leftTab.directoryDialog)
        assertNull(leftTab.directoryDialogError)

        val disconnected = openEdit.withoutConnectedData()
        assertNull(disconnected.directoryDialog)
        assertNull(disconnected.directoryDialogError)
        assertFalse(disconnected.directorySaving)
    }

    @Test
    fun `a new save takes an older error off the screen`() {
        val started = directoryState().copy(error = "Older error", notice = "Older notice")
            .withOpenedDirectoryDialog(DirectoryDialog.Edit("p-1"))
            .withDirectoryWriteStarted()
        assertNull(started.error)
        assertNull(started.notice)
    }

    @Test
    fun `no other publisher opens while the answer of a save from before the lock is awaited`() {
        val locked = directoryState()
            .withOpenedDirectoryDialog(DirectoryDialog.Edit("p-1"))
            .withDirectoryWriteStarted()
            .withoutConnectedData()
        assertNull(locked.directoryDialog)
        val unlocked = locked.copy(directory = directory, tab = AppTab.DIRECTORY)
        assertNull(unlocked.withOpenedDirectoryDialog(DirectoryDialog.Edit("p-2")).directoryDialog)

        val answered = unlocked.withDirectoryWriteFailed("Connection lost.")
        assertEquals("Connection lost.", answered.error)
        assertEquals(
            DirectoryDialog.Edit("p-2"),
            answered.withOpenedDirectoryDialog(DirectoryDialog.Edit("p-2")).directoryDialog,
        )
    }

    @Test
    fun `only an added publisher whose answer was lost may be there already`() {
        val lost = IOException("timeout")
        assertTrue(publisherNotSavedMessage("No answer.", lost, added = true).startsWith("No answer. The publisher may have been added already"))
        // Saving the same names again changes nothing, and a refusal added nobody.
        assertEquals("No answer.", publisherNotSavedMessage("No answer.", lost, added = false))
        assertEquals("Refused.", publisherNotSavedMessage("Refused.", ApiException(409, "conflict", "Refused."), added = true))
    }
}

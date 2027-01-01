package za.org.congregationassistant.ui.screens

import androidx.activity.ComponentActivity
import androidx.compose.runtime.getValue
import androidx.compose.runtime.mutableStateOf
import androidx.compose.runtime.setValue
import androidx.compose.ui.test.assertIsDisplayed
import androidx.compose.ui.test.assertIsNotEnabled
import androidx.compose.ui.test.hasAnyAncestor
import androidx.compose.ui.test.hasClickAction
import androidx.compose.ui.test.hasScrollAction
import androidx.compose.ui.test.hasSetTextAction
import androidx.compose.ui.test.hasTestTag
import androidx.compose.ui.test.hasText
import androidx.compose.ui.test.junit4.StateRestorationTester
import androidx.compose.ui.test.junit4.v2.createAndroidComposeRule
import androidx.compose.ui.test.onNodeWithTag
import androidx.compose.ui.test.performClick
import androidx.compose.ui.test.performScrollToNode
import androidx.compose.ui.test.performTextInput
import androidx.compose.ui.test.performTextReplacement
import androidx.test.espresso.Espresso
import androidx.test.ext.junit.runners.AndroidJUnit4
import org.junit.Assert.assertEquals
import org.junit.Assert.assertNull
import org.junit.Rule
import org.junit.Test
import org.junit.runner.RunWith
import za.org.congregationassistant.data.Directory
import za.org.congregationassistant.data.DirectoryEntry
import za.org.congregationassistant.data.NewParticipantInput
import za.org.congregationassistant.data.ParticipantInput
import za.org.congregationassistant.data.TerritoryGroup
import za.org.congregationassistant.ui.DirectoryDialog
import za.org.congregationassistant.ui.theme.CongregationAssistantTheme

/**
 * Verifies publisher dialog persistence while saving, inline server error recovery,
 * configuration-change draft restoration, and survival across background directory refreshes.
 */
@RunWith(AndroidJUnit4::class)
class DirectoryDialogPersistenceTest {
    @get:Rule
    val composeRule = createAndroidComposeRule<ComponentActivity>()

    private val groups = listOf(
        TerritoryGroup(1, "North"),
        TerritoryGroup(2, "South"),
    )

    private val initialDirectory = Directory(
        groups = groups,
        entries = listOf(
            DirectoryEntry("p-1", 1, "Monica Archer", "Monica", "Archer"),
            DirectoryEntry("p-2", 2, "Edwin Bird", "Edwin", "Bird"),
        ),
    )

    @Test
    fun editDialog_blocksDismissalAndDisablesControlsWhileSaving() {
        var dialog by mutableStateOf<DirectoryDialog?>(DirectoryDialog.Edit("p-1"))
        var saving by mutableStateOf(false)
        var dismissCount = 0

        composeRule.setContent {
            CongregationAssistantTheme(darkTheme = false) {
                DirectoryScreen(
                    directory = initialDirectory,
                    loading = false,
                    onRefresh = {},
                    canWrite = true,
                    saving = saving,
                    dialog = dialog,
                    dialogError = null,
                    onOpenEdit = { dialog = DirectoryDialog.Edit(it) },
                    onOpenCreate = { dialog = DirectoryDialog.Create },
                    onDismissDialog = {
                        dismissCount += 1
                        if (!saving) dialog = null
                    },
                    onSave = { _, _ -> saving = true },
                )
            }
        }

        val inDialog = hasAnyAncestor(hasTestTag(PARTICIPANT_EDIT_DIALOG_TAG))
        composeRule.onNodeWithTag(PARTICIPANT_EDIT_DIALOG_TAG).assertIsDisplayed()
        composeRule.onNode(hasScrollAction() and inDialog)
            .performScrollToNode(hasText("Save changes") and hasClickAction())
        composeRule.onNode(hasText("Save changes") and hasClickAction() and inDialog).performClick()

        // Dialog stays open, shows Saving..., and disables buttons while saving.
        composeRule.onNodeWithTag(PARTICIPANT_EDIT_DIALOG_TAG).assertIsDisplayed()
        composeRule.onNode(hasText("Saving…") and inDialog).assertIsDisplayed().assertIsNotEnabled()
        composeRule.onNode(hasText("Cancel") and hasClickAction() and inDialog).assertIsNotEnabled()

        // System back press does not dismiss the dialog while saving.
        Espresso.pressBack()
        composeRule.waitForIdle()
        composeRule.onNodeWithTag(PARTICIPANT_EDIT_DIALOG_TAG).assertIsDisplayed()
        assertEquals(0, dismissCount)
    }

    @Test
    fun editDialog_showsInlineServerErrorPreservesFieldsAndClosesOnRetrySuccess() {
        var dialog by mutableStateOf<DirectoryDialog?>(DirectoryDialog.Edit("p-1"))
        var dialogError by mutableStateOf<String?>(null)
        val submitted = mutableListOf<ParticipantInput>()
        var failNext = true

        composeRule.setContent {
            CongregationAssistantTheme(darkTheme = false) {
                DirectoryScreen(
                    directory = initialDirectory,
                    loading = false,
                    onRefresh = {},
                    canWrite = true,
                    saving = false,
                    dialog = dialog,
                    dialogError = dialogError,
                    onDismissDialog = {
                        dialog = null
                        dialogError = null
                    },
                    onSave = { _, input ->
                        submitted += input
                        if (failNext) {
                            failNext = false
                            dialogError = "Couldn't reach WordPress. Check your connection and try again."
                        } else {
                            dialog = null
                            dialogError = null
                        }
                    },
                )
            }
        }

        val inDialog = hasAnyAncestor(hasTestTag(PARTICIPANT_EDIT_DIALOG_TAG))
        composeRule.onNode(hasSetTextAction() and hasText("First name") and inDialog)
            .performTextReplacement("Miriam")
        // While the keyboard opens, the window moves, and a tap can land on Cancel.
        Espresso.closeSoftKeyboard()
        composeRule.onNode(hasScrollAction() and inDialog)
            .performScrollToNode(hasText("Save changes") and hasClickAction())
        composeRule.onNode(hasText("Save changes") and hasClickAction() and inDialog).performClick()

        // Failure keeps the dialog open with inline error and typed first name preserved.
        composeRule.onNodeWithTag(PARTICIPANT_EDIT_DIALOG_TAG).assertIsDisplayed()
        composeRule.onNode(hasScrollAction() and inDialog)
            .performScrollToNode(hasTestTag(PARTICIPANT_DIALOG_ERROR_TAG))
        composeRule.onNodeWithTag(PARTICIPANT_DIALOG_ERROR_TAG).assertIsDisplayed()
        composeRule.onNode(hasText("Couldn't reach WordPress. Check your connection and try again.") and inDialog)
            .assertIsDisplayed()

        // Retry submits the preserved edited input and closes the dialog on success.
        composeRule.onNode(hasScrollAction() and inDialog)
            .performScrollToNode(hasText("Save changes") and hasClickAction())
        composeRule.onNode(hasText("Save changes") and hasClickAction() and inDialog).performClick()

        composeRule.waitForIdle()
        assertNull(dialog)
        assertEquals(2, submitted.size)
        assertEquals("Miriam", submitted[0].firstName)
        assertEquals("Miriam", submitted[1].firstName)
    }

    @Test
    fun createDialog_persistsTypedFieldsAcrossRotationAndBackgroundRefresh() {
        val restorationTester = StateRestorationTester(composeRule)
        var directory by mutableStateOf(initialDirectory)
        var dialog by mutableStateOf<DirectoryDialog?>(DirectoryDialog.Create)
        var addedInput: NewParticipantInput? = null

        restorationTester.setContent {
            CongregationAssistantTheme(darkTheme = false) {
                DirectoryScreen(
                    directory = directory,
                    loading = false,
                    onRefresh = {},
                    canWrite = true,
                    saving = false,
                    dialog = dialog,
                    dialogError = null,
                    onDismissDialog = { dialog = null },
                    onAdd = { input ->
                        addedInput = input
                        dialog = null
                    },
                )
            }
        }

        val inDialog = hasAnyAncestor(hasTestTag(PARTICIPANT_EDIT_DIALOG_TAG))
        composeRule.onNode(hasSetTextAction() and hasText("First name") and inDialog)
            .performTextInput("Clara")
        composeRule.onNode(hasSetTextAction() and hasText("Last name") and inDialog)
            .performTextInput("Nolan")
        // While the keyboard opens, the window moves, and a tap can land on Cancel.
        Espresso.closeSoftKeyboard()
        composeRule.onNode(hasScrollAction() and inDialog)
            .performScrollToNode(hasText("South"))
        composeRule.onNode(hasText("South") and inDialog).performClick()
        composeRule.onNode(hasScrollAction() and inDialog)
            .performScrollToNode(hasText("Sister"))
        composeRule.onNode(hasText("Sister") and inDialog).performClick()

        // Background directory refresh updates entries while the create dialog stays open.
        composeRule.runOnIdle {
            directory = directory.copy(
                entries = directory.entries + DirectoryEntry("p-3", 1, "Arthur Reed", "Arthur", "Reed"),
            )
        }
        composeRule.waitForIdle()

        // Simulate rotation / activity recreation.
        restorationTester.emulateSavedInstanceStateRestore()
        composeRule.waitForIdle()

        composeRule.onNode(hasScrollAction() and inDialog)
            .performScrollToNode(hasText("Add publisher") and hasClickAction())
        composeRule.onNode(hasText("Add publisher") and hasClickAction() and inDialog).performClick()

        assertEquals(
            NewParticipantInput(firstName = "Clara", lastName = "Nolan", groupId = 2, gender = "F"),
            addedInput,
        )
    }

    @Test
    fun editDialog_persistsTypedFieldsAcrossRotationAndBackgroundRefresh() {
        val restorationTester = StateRestorationTester(composeRule)
        var directory by mutableStateOf(initialDirectory)
        var dialog by mutableStateOf<DirectoryDialog?>(DirectoryDialog.Edit("p-1"))
        var savedInput: ParticipantInput? = null

        restorationTester.setContent {
            CongregationAssistantTheme(darkTheme = false) {
                DirectoryScreen(
                    directory = directory,
                    loading = false,
                    onRefresh = {},
                    canWrite = true,
                    saving = false,
                    dialog = dialog,
                    dialogError = null,
                    onDismissDialog = { dialog = null },
                    onSave = { _, input ->
                        savedInput = input
                        dialog = null
                    },
                )
            }
        }

        val inDialog = hasAnyAncestor(hasTestTag(PARTICIPANT_EDIT_DIALOG_TAG))
        composeRule.onNode(hasSetTextAction() and hasText("First name") and inDialog)
            .performTextReplacement("Miriam")
        // While the keyboard opens, the window moves, and a tap can land on Cancel.
        Espresso.closeSoftKeyboard()
        composeRule.onNode(hasScrollAction() and inDialog)
            .performScrollToNode(hasText("South"))
        composeRule.onNode(hasText("South") and inDialog).performClick()

        // Background directory refresh updates the entry list while the edit dialog stays open.
        composeRule.runOnIdle {
            directory = directory.copy(
                entries = listOf(
                    DirectoryEntry("p-1", 1, "Monica Archer", "Monica", "Archer"),
                    DirectoryEntry("p-2", 2, "Edwin Bird", "Edwin", "Bird"),
                    DirectoryEntry("p-3", 1, "Arthur Reed", "Arthur", "Reed"),
                ),
            )
        }
        composeRule.waitForIdle()

        // Simulate rotation / activity recreation.
        restorationTester.emulateSavedInstanceStateRestore()
        composeRule.waitForIdle()

        composeRule.onNode(hasScrollAction() and inDialog)
            .performScrollToNode(hasText("Save changes") and hasClickAction())
        composeRule.onNode(hasText("Save changes") and hasClickAction() and inDialog).performClick()

        assertEquals(
            ParticipantInput(firstName = "Miriam", lastName = "Archer", groupId = 2),
            savedInput,
        )

        // Somebody else changed this very person meanwhile: their names and group are shown, and
        // saving does not put the older ones back.
        composeRule.runOnIdle { dialog = DirectoryDialog.Edit("p-1") }
        composeRule.onNode(hasSetTextAction() and hasText("First name") and inDialog)
            .performTextReplacement("Miriam")
        // While the keyboard opens, the window moves, and a tap can land on Cancel.
        Espresso.closeSoftKeyboard()
        composeRule.runOnIdle {
            directory = directory.copy(
                entries = listOf(DirectoryEntry("p-1", 2, "Monique Archer", "Monique", "Archer")),
            )
        }
        composeRule.onNode(hasScrollAction() and inDialog)
            .performScrollToNode(hasText("Save changes") and hasClickAction())
        composeRule.onNode(hasText("Save changes") and hasClickAction() and inDialog).performClick()
        assertEquals(
            ParticipantInput(firstName = "Monique", lastName = "Archer", groupId = 2),
            savedInput,
        )
    }
}

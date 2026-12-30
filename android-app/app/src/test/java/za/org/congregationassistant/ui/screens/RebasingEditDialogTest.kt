package za.org.congregationassistant.ui.screens

import org.junit.Assert.assertEquals
import org.junit.Assert.assertNull
import org.junit.Test

class RebasingEditDialogTest {
    private data class TestDraft(val title: String, val notes: String)
    private data class TestBase(val draft: TestDraft, val version: Int)

    private fun same(a: TestDraft, b: TestDraft): Boolean =
        a.title == b.title && a.notes.trim() == b.notes.trim()

    private fun rebase(draft: TestDraft, opened: TestDraft, now: TestDraft): TestDraft = TestDraft(
        title = if (draft.title == opened.title) now.title else draft.title,
        notes = if (draft.notes.trim() == opened.notes.trim()) now.notes else draft.notes,
    )

    @Test
    fun `returns null when stored is null or unchanged`() {
        val opened = TestBase(TestDraft("Hall", "Initial"), version = 1)
        val edited = opened.draft.copy(notes = "Typed")

        assertNull(rebaseEditState(opened, edited, stored = null, TestBase::draft, ::same, ::rebase))
        assertNull(rebaseEditState(opened, edited, stored = opened, TestBase::draft, ::same, ::rebase))
    }

    @Test
    fun `untouched refresh advances base and draft without conflict banner`() {
        val opened = TestBase(TestDraft("Hall", "Initial"), version = 1)
        val stored = TestBase(TestDraft("Zoom", "Updated"), version = 2)

        val untouched = rebaseEditState(opened, opened.draft, stored, TestBase::draft, ::same, ::rebase)
        assertEquals(RebaseTransition(opened = stored, draft = stored.draft, editedMeanwhile = false), untouched)

        // Semantically equivalent draft (whitespace around notes) is also conflict-free.
        val trimmedSame = opened.draft.copy(notes = "  Initial  ")
        val transition = rebaseEditState(opened, trimmedSame, stored, TestBase::draft, ::same, ::rebase)
        assertEquals(RebaseTransition(opened = stored, draft = stored.draft, editedMeanwhile = false), transition)
    }

    @Test
    fun `edited refresh rebases typed fields onto newer stored base and flags conflict`() {
        val opened = TestBase(TestDraft("Hall", "Initial"), version = 1)
        val stored = TestBase(TestDraft("Zoom", "Server note"), version = 2)
        val typed = opened.draft.copy(notes = "My note")

        val transition = rebaseEditState(opened, typed, stored, TestBase::draft, ::same, ::rebase)
        assertEquals(
            RebaseTransition(
                opened = stored,
                draft = TestDraft(title = "Zoom", notes = "My note"),
                editedMeanwhile = true,
            ),
            transition,
        )
    }
}

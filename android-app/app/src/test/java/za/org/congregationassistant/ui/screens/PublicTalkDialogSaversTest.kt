package za.org.congregationassistant.ui.screens

import androidx.compose.runtime.saveable.SaverScope
import java.nio.file.Files
import java.nio.file.Path
import java.time.LocalDate
import org.junit.Assert.assertEquals
import org.junit.Assert.assertNull
import org.junit.Assert.assertTrue
import org.junit.Test
import za.org.congregationassistant.data.AwayTalk
import za.org.congregationassistant.data.ProgrammeSpeaker
import za.org.congregationassistant.data.PublicTalkProgramme
import za.org.congregationassistant.data.TalkOutline
import za.org.congregationassistant.data.VisitingProgrammeSpeaker

class PublicTalkDialogSaversTest {
    private val bundleScope = SaverScope { value -> isBundleSafe(value) }

    private fun isBundleSafe(value: Any?): Boolean = when (value) {
        null, is Boolean, is Int, is Long, is Float, is Double, is String -> true
        is ArrayList<*> -> value.all(::isBundleSafe)
        else -> false
    }

    private val awayTalk = AwayTalk(
        id = "away-1",
        date = "2026-12-06",
        participantId = "p-ada",
        speakerName = "Ada Elder",
        outlineId = "o-1",
        talkNumber = 1,
        title = "How Well Do You Know God?",
        customOutline = false,
        destination = "Hollybank",
        notes = "Confirm time",
        rowVersion = 2,
    )

    private val outline = TalkOutline(
        id = "o-1",
        number = 1,
        title = "How Well Do You Know God?",
        active = true,
    )

    private val speaker = ProgrammeSpeaker(
        id = "p-ada",
        name = "Ada Elder",
        approved = true,
        active = true,
        elder = true,
        ministerialServant = false,
        outlineIds = listOf("o-1"),
    )

    private val visiting = VisitingProgrammeSpeaker(
        id = "v-1",
        name = "Sam Visitor",
        congregation = "Hollybank",
        contact = "082 000 0000",
        active = true,
        outlineIds = listOf("o-1"),
    )

    private val programme = PublicTalkProgramme(
        suggestionsEnabled = true,
        outlines = listOf(outline),
        speakers = listOf(speaker),
        visitingSpeakers = listOf(visiting),
        awayTalks = listOf(awayTalk),
        suggestions = emptyList(),
    )

    @Test
    fun `ProgrammeDialogKeySaver round-trips every dialog kind with Bundle-safe values`() {
        val dialogs = listOf(
            ProgrammeEditorDialog.Away(null),
            ProgrammeEditorDialog.Away(awayTalk),
            ProgrammeEditorDialog.DeleteAway(awayTalk),
            ProgrammeEditorDialog.Outline(null),
            ProgrammeEditorDialog.Outline(outline),
            ProgrammeEditorDialog.SpeakerOutlines(speaker),
            ProgrammeEditorDialog.Visiting(null),
            ProgrammeEditorDialog.Visiting(visiting),
        )
        for (dialog in dialogs) {
            val key = dialog.toKey(openedAt = "1798243200000")
            val saved = with(ProgrammeDialogKeySaver) { bundleScope.save(key) }
            assertTrue("Saved value must be Bundle-safe for $key", isBundleSafe(saved))
            val restored = ProgrammeDialogKeySaver.restore(requireNotNull(saved))
            assertEquals(key, restored)
            assertEquals(dialog, restored?.resolve(programme))
        }

        val savedNull = with(ProgrammeDialogKeySaver) { bundleScope.save(null) }
        assertTrue(isBundleSafe(savedNull))
        assertNull(ProgrammeDialogKeySaver.restore(requireNotNull(savedNull)))
    }

    @Test
    fun `ProgrammeDialogKey resolve returns null when referenced entity no longer exists`() {
        val emptyProgramme = programme.copy(
            outlines = emptyList(),
            speakers = emptyList(),
            visitingSpeakers = emptyList(),
            awayTalks = emptyList(),
        )
        assertNull(ProgrammeDialogKey(ProgrammeDialogKey.KIND_AWAY, "away-missing").resolve(emptyProgramme))
        assertNull(ProgrammeDialogKey(ProgrammeDialogKey.KIND_DELETE_AWAY, "away-missing").resolve(emptyProgramme))
        assertNull(ProgrammeDialogKey(ProgrammeDialogKey.KIND_OUTLINE, "o-missing").resolve(emptyProgramme))
        assertNull(ProgrammeDialogKey(ProgrammeDialogKey.KIND_SPEAKER_OUTLINES, "p-missing").resolve(emptyProgramme))
        assertNull(ProgrammeDialogKey(ProgrammeDialogKey.KIND_VISITING, "v-missing").resolve(emptyProgramme))
        assertNull(ProgrammeDialogKey("unknown-kind", "x").resolve(emptyProgramme))

        // Null entityId still resolves create dialogs even when collections are empty.
        assertEquals(
            ProgrammeEditorDialog.Away(null),
            ProgrammeDialogKey(ProgrammeDialogKey.KIND_AWAY, null).resolve(emptyProgramme),
        )
        assertEquals(
            ProgrammeEditorDialog.Outline(null),
            ProgrammeDialogKey(ProgrammeDialogKey.KIND_OUTLINE, null).resolve(emptyProgramme),
        )
        assertEquals(
            ProgrammeEditorDialog.Visiting(null),
            ProgrammeDialogKey(ProgrammeDialogKey.KIND_VISITING, null).resolve(emptyProgramme),
        )
    }

    @Test
    fun `ImportCsvSaver preserves payloads up to 64 KiB UTF-8 and drops oversized pastes`() {
        val smallCsv = "type,date,speaker\nvisiting,2026-12-06,Sam Visitor"
        val savedSmall = with(ImportCsvSaver) { bundleScope.save(smallCsv) }
        assertTrue(isBundleSafe(savedSmall))
        assertEquals(smallCsv, ImportCsvSaver.restore(requireNotNull(savedSmall)))

        val atCap = "a".repeat(PUBLIC_TALK_IMPORT_CSV_MAX_SAVE_BYTES)
        val savedAtCap = with(ImportCsvSaver) { bundleScope.save(atCap) }
        assertEquals(atCap, ImportCsvSaver.restore(requireNotNull(savedAtCap)))

        val overCapAscii = "a".repeat(PUBLIC_TALK_IMPORT_CSV_MAX_SAVE_BYTES + 1)
        val savedOverAscii = with(ImportCsvSaver) { bundleScope.save(overCapAscii) }
        assertEquals("", ImportCsvSaver.restore(requireNotNull(savedOverAscii)))

        // Multi-byte UTF-8 characters whose char count is under 64K but UTF-8 byte count exceeds 64 KiB.
        val overCapMultibyte = "é".repeat((PUBLIC_TALK_IMPORT_CSV_MAX_SAVE_BYTES / 2) + 1)
        val savedOverMultibyte = with(ImportCsvSaver) { bundleScope.save(overCapMultibyte) }
        assertEquals("", ImportCsvSaver.restore(requireNotNull(savedOverMultibyte)))
    }

    @Test
    fun `LocalDateSaver round-trips ISO-8601 dates and handles invalid input`() {
        val date = LocalDate.of(2026, 12, 13)
        val saved = with(LocalDateSaver) { bundleScope.save(date) }
        assertTrue(isBundleSafe(saved))
        assertEquals(date, LocalDateSaver.restore(requireNotNull(saved)))
        assertNull(LocalDateSaver.restore(listOf("not-a-date")))
    }

    @Test
    fun `StringSetSaver preserves both populated and empty sets with Bundle-safe values`() {
        val populated = setOf("o-1", "o-42")
        val savedPopulated = with(StringSetSaver) { bundleScope.save(populated) }
        assertTrue(isBundleSafe(savedPopulated))
        assertEquals(populated, StringSetSaver.restore(requireNotNull(savedPopulated)))

        // Empty set must still save a non-null marker so restore does not revert to initial selection.
        val savedEmpty = with(StringSetSaver) { bundleScope.save(emptySet()) }
        assertTrue(isBundleSafe(savedEmpty))
        assertEquals(emptySet<String>(), StringSetSaver.restore(requireNotNull(savedEmpty)))
    }

    @Test
    fun `a second opening of the same dialog is another one`() {
        val first = ProgrammeEditorDialog.Away(null).toKey(openedAt = "1")
        val second = ProgrammeEditorDialog.Away(null).toKey(openedAt = "2")
        assertTrue(first != second)
        val screen = source("ui/screens/PublicTalksScreen.kt")
        assertEquals(2, Regex(Regex.escape("target.toKey(openedAt = System.currentTimeMillis().toString())")).findAll(screen).count())
        assertTrue(screen.contains("dialogKey = openDialogKey,"))
    }

    @Test
    fun `a reload changes only the fields the person left alone`() {
        assertEquals("newer", typedOverNewer("opened", opened = "opened", stored = "newer"))
        assertEquals("typed", typedOverNewer("typed", opened = "opened", stored = "newer"))
        assertEquals(false, typedOverNewer(true, opened = true, stored = false))
    }

    @Test
    fun `a reload keeps the person's own ticks and does not undo a colleague's`() {
        val opened = setOf("o-1", "o-2")
        // The person unticked 2 and ticked 3; a colleague meanwhile took 1 away and gave 4.
        assertEquals(setOf("o-3", "o-4"), ticksOverNewerOutlines(setOf("o-1", "o-3"), opened, stored = setOf("o-2", "o-4")))
        // Nothing new came: the ticks are as they were, also when there are none.
        assertEquals(setOf("o-1", "o-3"), ticksOverNewerOutlines(setOf("o-1", "o-3"), opened, stored = opened))
        assertEquals(emptySet<String>(), ticksOverNewerOutlines(emptySet(), opened, stored = opened))
        // Nothing was touched: the newer list is shown.
        assertEquals(setOf("o-4"), ticksOverNewerOutlines(opened, opened, stored = setOf("o-4")))
    }

    /** Saved state is found again by its place in the app, whatever talk or dialog is open there now. */
    @Test
    fun `what a dialog keeps is only found again for the talk or dialog it was typed in`() {
        val app = source("CongregationAssistantApp.kt")
        val editorCall = app.substringBefore("PublicTalkEditDialog(\n").substringAfterLast("?.let { talk ->")
        assertTrue(editorCall.contains("key(talk.id) {"))

        val editor = source("ui/screens/PublicTalkEditDialog.kt")
            .substringAfter("internal fun PublicTalkEditDialog(")
            .substringBefore("internal fun PublicTalkCreateDialog(")
        assertTrue(editor.contains("var draft by key(talk.id, talk.rowVersion) {"))
        assertTrue(editor.contains("var confirmingDelete by key(talk.id, talk.rowVersion) {"))

        val host = source("ui/screens/PublicTalkProgrammeScreen.kt")
            .substringAfter("internal fun ProgrammeDialogsHost(")
            .substringBefore("private fun AwayTalkEditorDialog(")
        val key = host.indexOf("key(dialogKey) {")
        assertTrue(key in 0 until host.indexOf("rememberSaveable"))
        assertTrue(key in 0 until host.indexOf("when (dialog) {"))
        // Saved with the version it was opened with, so WordPress still refuses an outdated save.
        assertTrue(host.contains("actions.onSaveAway(dialog.talk?.copy(rowVersion = openedVersion),"))
    }

    private fun source(name: String): String {
        val relative = "android-app/app/src/main/java/za/org/congregationassistant/$name"
        val start = Path.of("").toAbsolutePath().normalize()
        val file = generateSequence(start) { it.parent }.map { it.resolve(relative) }.first { Files.isRegularFile(it) }
        return Files.readString(file)
    }
}

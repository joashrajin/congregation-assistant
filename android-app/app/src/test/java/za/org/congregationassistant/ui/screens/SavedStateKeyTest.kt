package za.org.congregationassistant.ui.screens

import java.nio.file.Files
import java.nio.file.Path
import org.junit.Assert.assertEquals
import org.junit.Assert.assertTrue
import org.junit.Test

/**
 * Saved state is found again by where it sits in the app, not by the inputs of rememberSaveable. A
 * dialog about one entry that is not inside a key() of that entry can therefore show, and save, what
 * was typed for another one before Android closed the app. FieldServiceMeetingDialogs.kt says more.
 *
 * Every dialog or form that keeps something, and everything else that gives rememberSaveable an
 * input, is in one of these three lists. A new one fails here until it is put in the right one.
 *
 * This proves that a key() is there, not that it names the right thing: whether it is the entry's,
 * and holds its version where WordPress takes none, is for whoever writes it. DialogSavedStateTest
 * and PublicTalkDialogStateRestorationTest show on a device what several of these dialogs do.
 */
class SavedStateKeyTest {
    /** Keeps everything inside a key() of its own. */
    private val keyedInside = setOf(
        "ChangeOverseerDialog",
        "EmergencyDeletionRequestDialog",
        "EmergencyFamilyDetailDialog",
        "EmergencyFamilyEditorDialog",
        "EmergencyRecordEditorDialog",
        "HallWeekDialog",
        "ParticipantEditDialog",
        "PersonalTerritoryReturnDialog",
        "ProgrammeDialogsHost",
        "RebasingFormEditDialog",
        "SkipTurnDialog",
        "SpecialEventEditDialog",
        "TerritoryApproveDialog",
        "TerritoryCompleteDialog",
        "TerritoryGiveOutDialog",
        "TerritoryReturnDialog",
    )

    /** Is only ever called inside a key(). */
    private val keyedByItsCaller = setOf(
        "AssignmentNoticeDialog",
        "AwayTalkEditorDialog",
        "MaintenanceApproveDialog",
        "MaintenanceAssignDialog",
        "MaintenanceCompleteDialog",
        "MaintenanceHelperRequestDialog",
        "MemorialAttendanceDialog",
        "OutlineChecklistDialog",
        "OutlineEditorDialog",
        "PioneerEntryDialog",
        "PublicTalkCreateDialog",
        "PublicTalkEditDialog",
        "RevokeConfirmation",
        "RotationEditor",
        "VisitPeopleDialog",
        "VisitingSpeakerEditorDialog",
    )

    /** Is not about one stored entry, or keeps the entry's id with what was typed. */
    private val aboutNoEntry = setOf(
        // A new entry, or the person's own only one.
        "AuxiliaryPioneerFormDialog",
        "ConnectPersonDialog",
        "GroupVisitGenerateDialog",
        "HallFillDialog",
        "OwnOutlineSuggestionDialog",
        "PersonalTerritoryRequestDialog",
        "TerritoryRequestDialog",
        // The form holds the id and version of what it changes.
        "AwayDateForm",
        "AwayDatesDialog",
        "rememberNoticeForms",
        "rememberProposalForms",
        // Which day is open, by its date.
        "PioneerHoursDialog",
        // Whether the editor is open; the editor's draft is keyed by the record's version.
        "SelfEmergencyDialog",
        "SelfEmergencyEditDialog",
        // What to look for, or what to put in a file.
        "AwayTalkExportDialog",
        "FieldServiceMeetingExportPdfDialog",
        "GroupVisitExportPdfDialog",
        "HospitalityHostPickerDialog",
        "PublicTalkExportDialog",
        "TalkOutlinePickerDialog",
        "TerritoryRecordDialog",
        "VisitingSpeakerPickerDialog",
        // Which part of the page is shown, by what the phone may do.
        "PublicTalksScreen",
        "ShepherdingScreen",
    )

    private class Use(val function: String, val hasInput: Boolean, val keyed: Boolean)

    /** The app's sources without their comments. */
    private val sources: Map<String, String> by lazy {
        val relative = "android-app/app/src/main/java/za/org/congregationassistant"
        val root = generateSequence(Path.of("").toAbsolutePath().normalize()) { it.parent }
            .map { it.resolve(relative) }
            .first { Files.isDirectory(it) }
        Files.walk(root).use { files ->
            files.filter { it.toString().endsWith(".kt") }.toList().associate { file ->
                file.fileName.toString() to Files.readAllLines(file)
                    .filterNot { line -> line.trimStart().let { it.startsWith("//") || it.startsWith("*") || it.startsWith("/*") } }
                    .joinToString("\n")
            }
        }
    }

    private val functionStart = Regex("""^(?:[a-z]+ )*fun (?:<[^>]*> )?(?:[\w.]+\.)?(\w+)\(""", RegexOption.MULTILINE)
    private val keyOrBrace = Regex("""(?<![.\w])key\((?:"[^"\n]*"|[^(){}"]|\([^()]*\))*\)\s*\{|[{}]""")
    private val saveable = Regex("""\brememberSaveable(?:<[^>]*>)?\s*([({])""")
    private val dialogName = Regex("Dialog|Editor|Form|Confirmation|Question|Sheet")

    /** Whether [position] is inside a key() block of the top-level function that starts at [start]. */
    private fun keyed(source: String, start: Int, position: Int): Boolean {
        val open = ArrayDeque<Boolean>()
        keyOrBrace.findAll(source.substring(start, position)).forEach { match ->
            if (match.value == "}") open.removeLast() else open.addLast(match.value != "{")
        }
        return open.any { it }
    }

    private fun functionAt(source: String, position: Int): MatchResult? =
        functionStart.findAll(source).takeWhile { it.range.first < position }.lastOrNull()

    /** The arguments that name what is kept, without the saver. */
    private fun inputs(source: String, open: Int): String {
        var depth = 0
        val close = (open until source.length).first { index ->
            when (source[index]) {
                '(' -> depth++
                ')' -> depth--
            }
            depth == 0
        }
        return source.substring(open + 1, close).replace(Regex("""(?s)(stateSaver|saver)\s*=.*"""), "").trim(' ', ',', '\n')
    }

    private val uses: List<Use> by lazy {
        sources.values.flatMap { source ->
            saveable.findAll(source).mapNotNull { match ->
                val function = functionAt(source, match.range.first) ?: return@mapNotNull null
                Use(
                    function = function.groupValues[1],
                    hasInput = match.groupValues[1] == "(" && inputs(source, match.range.last).isNotEmpty(),
                    keyed = keyed(source, function.range.first, match.range.first),
                )
            }.toList()
        }
    }

    @Test
    fun `every dialog that keeps what was typed is known here`() {
        val lists = keyedInside.toList() + keyedByItsCaller + aboutNoEntry
        assertEquals("One list each.", lists.size, lists.toSet().size)
        val found = uses.filter { it.hasInput || dialogName.containsMatchIn(it.function) || it.function == "ProgrammeDialogsHost" }
            .map(Use::function)
            .toSortedSet()
        assertEquals(lists.toSortedSet(), found)
    }

    @Test
    fun `a dialog about one entry keeps everything inside a key of that entry`() {
        val outside = uses.filter { it.function in keyedInside && !it.keyed }.map(Use::function)
        assertEquals(emptyList<String>(), outside)
    }

    @Test
    fun `a dialog keyed by its caller is never called outside a key`() {
        for (name in keyedByItsCaller) {
            val calls = sources.values.flatMap { source ->
                Regex("""(?<!fun )\b$name\(""").findAll(source).map { call ->
                    val function = requireNotNull(functionAt(source, call.range.first)) { name }
                    keyed(source, function.range.first, call.range.first)
                }.toList()
            }
            assertTrue("$name is not called.", calls.isNotEmpty())
            assertTrue("$name is called outside a key().", calls.all { it })
        }
    }

    @Test
    fun `the dialogs over the pages belong to the connection`() {
        val app = sources.getValue("CongregationAssistantApp.kt")
        val opened = app.substringAfter("private fun OpenedApp(").substringBefore("\n}\n")
        assertTrue(opened.endsWith("DeviceBoundConnectedContent(state.session.deviceId) {\n        ConnectedDialogs(viewModel)\n    }"))
        assertEquals(1, Regex("""(?<!fun )\bConnectedDialogs\(""").findAll(app).count())
        val dialogs = app.substringAfter("private fun ConnectedDialogs(").substringBefore("\n}\n")
        listOf("ShepherdingDialogs(", "GroupVisitsDialogs(", "SpecialEventsDialogs(", "PioneerHoursDialog(", "AwayDatesDialog(", "SelfEmergencyDialog(", "HallWeekDialog(").forEach {
            assertTrue(it, dialogs.contains(it))
            assertTrue(it, !opened.contains(it))
        }
    }

    /** The view model counts saves from 0 again in a new process; the count kept beside a form does not. */
    @Test
    fun `a restart is not taken for a save`() {
        assertTrue(sources.getValue("AwayDatesDialog.kt").contains("if (state.addedCount > clearedFor) form.clear()\n        clearedFor = state.addedCount\n"))
        assertTrue(sources.getValue("PioneerHoursDialog.kt").contains("if (state.savedCount > closedFor) entryForm = null\n        closedFor = state.savedCount\n"))
        assertTrue(sources.getValue("FieldServiceScreen.kt").contains("if (auxiliarySent > auxiliaryFormClosedFor) auxiliaryFormOpen = false\n        auxiliaryFormClosedFor = auxiliarySent\n"))
        assertTrue(sources.getValue("EmergencyScreen.kt").contains("if (state.savedCount < openedSavedCount) openedSavedCount = state.savedCount\n"))
    }

    @Test
    fun `the household's own record and a question about one week or message are keyed where they stand`() {
        assertTrue(sources.getValue("EmergencyScreen.kt").contains("var draft by key(info.familyId, info.payload) {\n"))
        assertTrue(sources.getValue("AttendanceScreen.kt").contains("var confirmingDiscard by key(weekStart) {"))
        assertTrue(sources.getValue("CongregationAssistantApp.kt").contains("var openInFull by key(message.id) {"))
    }
}

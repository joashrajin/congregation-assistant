package za.org.congregationassistant.ui.screens

import java.nio.file.Files
import org.json.JSONObject
import org.junit.Assert.assertEquals
import org.junit.Assert.assertFalse
import org.junit.Assert.assertTrue
import org.junit.Test
import za.org.congregationassistant.data.GroupTurnsFixture
import za.org.congregationassistant.data.GroupTurnsFixture.turnsDate
import za.org.congregationassistant.data.GroupTurnsFixture.turnsMeeting
import za.org.congregationassistant.data.MAX_GROUP_TURNS
import za.org.congregationassistant.data.MeetingsContractHarness
import za.org.congregationassistant.ui.FieldServiceDateAction
import za.org.congregationassistant.ui.FieldServiceMeetingDialog
import za.org.congregationassistant.ui.fieldServiceDateActions
import za.org.congregationassistant.ui.fieldServiceMeetingDialogStillOpen
import za.org.congregationassistant.ui.meeting

/**
 * What the screens of groups that take turns put together from the bundle and the wording. The
 * texts themselves are compared with the fixture in FieldServiceMeetingWordingTest, and the
 * screens are used in the instrumented FieldServiceGroupTurnsTest.
 */
class FieldServiceGroupTurnsScreensTest {
    private val bundle = GroupTurnsFixture.bundle()

    private val screens: Map<String, String> by lazy {
        val folder = MeetingsContractHarness
            .findRepositoryFile("android-app/app/src/main/java/za/org/congregationassistant/ui/screens/FieldServiceMeetingDialogs.kt")
            .parent
        Files.list(folder).use { files ->
            files.filter { it.fileName.toString().startsWith("FieldService") }.toList().associate { file ->
                file.fileName.toString() to Files.readAllLines(file)
                    .filterNot { line -> line.trimStart().let { it.startsWith("//") || it.startsWith("*") || it.startsWith("/*") } }
                    .joinToString("\n")
                    // A long text is written as several that are joined.
                    .replace(Regex("""" \+\n\s*""""), "")
            }
        }
    }

    @Test
    fun everyButtonOpensItsOwnDialogAlsoBeyondTheSixWeeks() {
        val dates = requireNotNull(bundle.turnsMeeting.groupTurns).dates
        assertTrue("A date beyond the six weeks is in it.", dates.any { date -> bundle.meetings.none { it.key == date.key } })
        dates.forEach { date ->
            fieldServiceDateActions(date).forEach { action ->
                val opened = openedByDateAction(date, action)
                if (action == FieldServiceDateAction.CHANGE) {
                    assertEquals(FieldServiceMeetingDialog.ChangeDate(date.key), opened)
                } else {
                    assertEquals(FieldServiceMeetingDialog.ConfirmDate(date.key, action), opened)
                }
                assertTrue("$opened", fieldServiceMeetingDialogStillOpen(opened, bundle))
                assertEquals(date.key, bundle.meeting(date.key)?.key)
            }
        }
    }

    @Test
    fun aButtonNamesTheDateAndTheGroupForTalkBack() {
        val date = bundle.turnsDate("2027-01-16")
        assertEquals("${friendlyDate("2027-01-16")} at 09:00", date.dateAndTime())
        assertEquals("${friendlyDate("2027-01-16")} at 09:00, Group 2", date.dateTimeAndGroup())
        // Skipped, it still names the group whose turn it is.
        assertEquals("${friendlyDate("2027-02-06")} at 09:00, Group 1", bundle.turnsDate("2027-02-06").dateTimeAndGroup())
    }

    @Test
    fun aQuestionSaysTheDateOnceAndAlwaysThePlace() {
        val held = bundle.turnsDate("2027-01-30")
        assertEquals(listOf("09:00 · Main Road shops"), questionAbout(held, bundle.skipTurnQuestion(held).title))
        val assembly = bundle.turnsDate("2027-02-06")
        assertEquals(listOf("09:00 · Main Road shops"), questionAbout(assembly, dateQuestion(assembly, FieldServiceDateAction.HOLD).title))
        val byHand = bundle.turnsDate("2027-02-20")
        assertEquals(listOf("09:00 · Main Road shops"), questionAbout(byHand, dateQuestion(byHand, FieldServiceDateAction.UNDO_SKIP).title))
        // "Back to the weekly meeting?" does not say which date.
        val chosen = bundle.turnsDate("2027-01-23")
        assertEquals(
            listOf("${friendlyDate("2027-01-23")} at 09:00", "Main Road shops"),
            questionAbout(chosen, dateQuestion(chosen, FieldServiceDateAction.RESTORE).title),
        )
    }

    @Test
    fun theListSaysWhenItIsTooShortOrFull() {
        assertEquals(GROUP_TURNS_LIST_PROBLEM, groupTurnsListNote(turns = 0, left = 4))
        assertEquals(GROUP_TURNS_LIST_PROBLEM, groupTurnsListNote(turns = 1, left = 3))
        assertEquals(null, groupTurnsListNote(turns = 2, left = 2))
        assertEquals(null, groupTurnsListNote(turns = MAX_GROUP_TURNS, left = 0))
        // Full while other groups are left: why none of them can be added.
        assertEquals(GROUP_TURNS_LIST_PROBLEM, groupTurnsListNote(turns = MAX_GROUP_TURNS, left = 1))
    }

    @Test
    fun theTextsAreWrittenInOnePlaceOnly() {
        val wording: JSONObject = GroupTurnsFixture.harness.fixture.getJSONObject("wording").getJSONObject("groupTurns")
        val onlyWording = setOf("FieldServiceMeetingWording.kt")
        // "Publishers in … see it as cancelled." also starts the question before an ordinary date is
        // cancelled, and the numbers of the list's problem are the app's limits.
        wording.keys().asSequence().filterNot { it in setOf("_comment", "skipSeen", "listProblem") }.forEach { key ->
            val text = wording.getString(key)
            val parts = if ("{" in text) text.split(Regex("""\{\w+\}""")).filter { it.length >= 12 } else listOf("\"$text\"")
            parts.forEach { part ->
                assertEquals("$key: $part", onlyWording, screens.filterValues { part in it }.keys)
            }
        }
        listOf("CHANGED_FOR_DATE_BADGE", "NOT_DONE_TITLE", "LOADING_FIELD_SERVICE_MEETINGS_TEXT", "FIELD_SERVICE_MEETINGS_LOAD_ERROR_TITLE").forEach { name ->
            val text = screens.values.firstNotNullOf { Regex("""const val $name = ("[^"]+")""").find(it) }.groupValues[1]
            assertEquals(text, 1, screens.values.sumOf { it.split(text).size - 1 })
        }
    }

    @Test
    fun skippingAsksItsTwoChoicesWithTheFirstChosenAndSendsTheOneThatIs() {
        val dialogs = screens.getValue("FieldServiceMeetingDialogs.kt")
        val asked = dialogs.substringAfter("if (dialog.action == FieldServiceDateAction.SKIP) {").substringBefore("} else {")
        assertTrue(asked.contains("question = bundle.skipTurnQuestion(meeting)"))
        assertTrue(asked.contains("onConfirm = { turnMovesOn -> onConfirmDate(dialog, turnMovesOn) }"))
        assertFalse(asked.contains("MeetingConfirmDialog("))
        val question = screens.getValue("FieldServiceGroupTurns.kt")
            .substringAfter("internal fun SkipTurnDialog(")
            .substringBefore("internal fun groupTurnsListNote(")
        assertTrue(question.contains("key(\"skip-turn:\${meeting.key}\") {\n        var movesOn by rememberSaveable { mutableStateOf(true) }"))
        assertTrue(question.contains("{ onConfirm(movesOn) }"))
    }
}

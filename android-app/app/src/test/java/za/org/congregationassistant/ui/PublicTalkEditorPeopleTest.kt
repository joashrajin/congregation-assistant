package za.org.congregationassistant.ui

import java.nio.file.Files
import java.nio.file.Path
import org.junit.Assert.assertEquals
import org.junit.Assert.assertFalse
import org.junit.Assert.assertNull
import org.junit.Assert.assertTrue
import org.junit.Test
import za.org.congregationassistant.data.PublicTalk
import za.org.congregationassistant.data.Schedule

/** Who can host is loaded for the talk open in the editor, as it is for a new talk's date. */
class PublicTalkEditorPeopleTest {
    private fun talk(id: String, date: String) = PublicTalk(
        id = id,
        date = date,
        talkNumber = null,
        title = "",
        speakerName = "Vic Visitor",
        isLocal = false,
        speakerParticipantId = null,
        chairmanParticipantId = null,
        chairmanName = null,
        watchtowerReaderParticipantId = null,
        watchtowerReaderName = null,
        songNumber = null,
        status = "planned",
        rowVersion = 7,
    )

    private val shown = AppUiState(
        schedule = Schedule(
            from = "2030-01-01",
            to = "2030-03-31",
            weeks = emptyList(),
            serviceAssignments = emptyList(),
            publicTalks = listOf(talk("talk-1", "2030-01-13"), talk("talk-2", "2030-01-20")),
        ),
    )

    @Test
    fun `people are wanted for a new talk's date and for the date of the talk being edited`() {
        assertFalse(shown.wantsPublicTalkPeople("2030-01-13"))
        assertTrue(shown.copy(addingPublicTalk = true).wantsPublicTalkPeople("2030-02-03"))

        val editing = shown.withPublicTalkEditor("talk-1")
        assertTrue(editing.wantsPublicTalkPeople("2030-01-13"))
        assertFalse(editing.wantsPublicTalkPeople("2030-01-20"))
        assertFalse(editing.withPublicTalkEditor(null).wantsPublicTalkPeople("2030-01-13"))
    }

    @Test
    fun `opening another talk or closing the editor clears the people of the talk before`() {
        val loaded = shown.withPublicTalkEditor("talk-1")
            .copy(publicTalkPeople = PublicTalkPeopleChoices("2030-01-13", loading = false), publicTalkEditError = "Not saved.")

        val other = loaded.withPublicTalkEditor("talk-2")
        assertEquals("talk-2", other.editingPublicTalkId)
        assertNull(other.publicTalkPeople)
        assertNull(other.publicTalkEditError)

        val closed = loaded.withPublicTalkEditor(null)
        assertNull(closed.editingPublicTalkId)
        assertNull(closed.publicTalkPeople)
        assertNull(closed.publicTalkEditError)
    }

    @Test
    fun `the editor asks for its talk's date, and every way it closes clears the people`() {
        val sources = Path.of(System.getProperty("user.dir"), "src/main/java/za/org/congregationassistant")
        val viewModel = Files.readString(sources.resolve("ui/AppViewModel.kt"))
        val loading = viewModel.substringAfter("fun loadPublicTalkPeople(").substringBefore("viewModelScope.launch")
        assertTrue(loading.contains("if (!state.wantsPublicTalkPeople(date)) return"))
        assertTrue(viewModel.substringAfter("fun openPublicTalkEditor(").substringBefore("\n    }\n").contains("state.withPublicTalkEditor(talkId)"))
        for (closing in listOf("closePublicTalkEditor", "savePublicTalkDetails", "deletePublicTalk")) {
            assertTrue(closing, viewModel.substringAfter("fun $closing(").substringBefore("\n    }\n").contains("state.withPublicTalkEditor(null)"))
        }

        val editor = Files.readString(sources.resolve("CongregationAssistantApp.kt")).substringAfter("PublicTalkEditDialog(").substringBefore("\n            )\n")
        assertTrue(editor.contains("people = state.publicTalkPeople?.takeIf { it.date == talk.date }"))
        assertTrue(editor.contains("onLoadPeople = viewModel::loadPublicTalkPeople"))
    }
}

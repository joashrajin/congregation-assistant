package za.org.congregationassistant.ui.screens

import java.nio.file.Files
import java.nio.file.Path
import java.util.Locale
import org.json.JSONArray
import org.json.JSONObject
import org.junit.After
import org.junit.Assert.assertEquals
import org.junit.Assert.assertFalse
import org.junit.Assert.assertNull
import org.junit.Assert.assertTrue
import org.junit.Before
import org.junit.Test
import za.org.congregationassistant.data.DEFAULT_OUTLINE_REPEAT_WEEKS
import za.org.congregationassistant.data.JsonCodec

/** When an outline was last given here, and who had a midweek part last (plugin 0.1.316), in WordPress's words. */
class OutlineAndPartHistoryTest {
    private val locale = Locale.getDefault()

    /** contracts/fixtures/mobile-outline-and-part-history-v1.json, shared with the plugin and the web app. */
    private val fixture = JSONObject(
        Files.readString(
            generateSequence(Path.of(System.getProperty("user.dir")).toAbsolutePath()) { it.parent }
                .map { it.resolve("contracts/fixtures/mobile-outline-and-part-history-v1.json") }
                .first { Files.isRegularFile(it) },
        ),
    )

    private fun JSONArray.objects() = List(length()) { getJSONObject(it) }
    private fun JSONObject.textOrNull(key: String) = if (isNull(key)) null else getString(key)

    @Before
    fun englishDates() = Locale.setDefault(Locale.UK)

    @After
    fun restoreLocale() = Locale.setDefault(locale)

    @Test
    fun `an outline says when it was last given here and when it is planned`() {
        val programme = JsonCodec.publicTalkProgramme(fixture.getJSONObject("programme").toString())
        val outlines = programme.outlines.associateBy { it.number }
        fixture.getJSONArray("outlineHistory").objects().forEach {
            assertEquals(it.getString("text"), outlineHistoryText(outlines.getValue(it.getInt("number")), it.textOrNull("talkId")))
        }
        fixture.getJSONArray("repeatNotes").objects().forEach {
            val outline = outlines.getValue(it.getInt("number"))
            val date = it.getString("date")
            val talkId = it.textOrNull("talkId")
            val expected = it.textOrNull("text")
            assertEquals(expected, outlineRepeatNote(outline, date, programme.repeatWeeks, talkId))
            assertEquals(
                if (expected != null) "Within ${programme.repeatWeeks} weeks" else null,
                outlineRepeatBadgeText(outline, date, programme.repeatWeeks, talkId),
            )
        }
    }

    @Test
    fun `the repeat gap is the one WordPress sends`() {
        val programme = JsonCodec.publicTalkProgramme(fixture.getJSONObject("programme").put("repeatWeeks", 8).toString())
        val outline = programme.outlines.first { it.number == 12 }
        // 56 days before the planned talk: exactly eight weeks.
        assertNull(outlineRepeatNote(outline, "2027-01-10", programme.repeatWeeks, null))
        assertNull(outlineRepeatBadgeText(outline, "2027-01-10", programme.repeatWeeks, null))
        assertTrue(outlineRepeatNote(outline, "2027-01-11", programme.repeatWeeks, null).orEmpty().contains("less than 8 weeks"))
        assertEquals("Within 8 weeks", outlineRepeatBadgeText(outline, "2027-01-11", programme.repeatWeeks, null))
    }

    @Test
    fun `an older plugin sends no dates, so nothing is said of them`() {
        val programme = JsonCodec.publicTalkProgramme(
            """{"outlines":[{"id":"o-1","number":12,"title":"God Respects Authority","active":true}]}""",
        )
        assertEquals(DEFAULT_OUTLINE_REPEAT_WEEKS, programme.repeatWeeks)
        assertNull(outlineHistoryText(programme.outlines.single(), null))
        assertNull(outlineRepeatNote(programme.outlines.single(), "2027-01-10", programme.repeatWeeks, null))

        val candidates = JsonCodec.candidates("""{"candidates":[{"id":"p-1","displayName":"Leo Fischer","workedPreviousWeek":true}]}""")
        assertNull(candidates.single().history)
        assertEquals(emptyList<String>(), candidateHistoryLines(candidates.single()))
        assertNull(candidateHistoryHelp(candidates))
    }

    @Test
    fun `a date that can't be read is left out and the names still load`() {
        val programme = JsonCodec.publicTalkProgramme(
            """{"repeatWeeks":0,"outlines":[{"id":"o-1","number":12,"title":"T","active":true,"uses":[{"talkId":"t","date":"soon","given":true},7]}]}""",
        )
        assertEquals("No record of it here", outlineHistoryText(programme.outlines.single(), null))
        assertEquals(DEFAULT_OUTLINE_REPEAT_WEEKS, programme.repeatWeeks)

        val candidate = JsonCodec.candidates(
            """{"candidates":[{"id":"p-1","displayName":"Leo Fischer","lastAssignedForPartType":"soon","counterpartPairCount":"2"}]}""",
        ).single()
        assertEquals(emptyList<String>(), candidateHistoryLines(candidate))
        assertNull(candidate.history?.partner)
    }

    @Test
    fun `a person says when the part was last theirs, and how often with the same partner`() {
        val candidates = JsonCodec.candidates(fixture.getJSONObject("candidates").toString())
        val lines = fixture.getJSONObject("candidateLines")
        candidates.forEach { candidate ->
            val expected = lines.getJSONArray(candidate.id).let { array -> List(array.length()) { array.getString(it) } }
            assertEquals(expected, candidateHistoryLines(candidate))
        }
        val help = fixture.getJSONObject("candidateHelp")
        assertEquals(help.getString("withPartner"), candidateHistoryHelp(candidates))
        // Nobody has the other half yet: nothing is said about a partner.
        val alone = candidates.map { it.copy(history = it.history?.copy(partner = null)) }
        assertEquals(help.getString("withoutPartner"), candidateHistoryHelp(alone))
        assertFalse(alone.any { candidate -> candidateHistoryLines(candidate).any { it.startsWith("With ") } })
    }

    @Test
    fun `after a failed read the outlines stay without their old dates`() {
        val outlines = JsonCodec.publicTalkProgramme(fixture.getJSONObject("programme").toString()).outlines
        assertEquals(outlines, outlines.datedAsRead(failed = false))
        val kept = outlines.datedAsRead(failed = true)
        assertEquals(outlines.map { it.number to it.title }, kept.map { it.number to it.title })
        kept.forEach {
            assertNull(outlineHistoryText(it, null))
            assertNull(outlineRepeatNote(it, "2027-01-10", DEFAULT_OUTLINE_REPEAT_WEEKS, null))
        }
    }

    @Test
    fun `a talk's dialog reads the outlines again each time it opens`() {
        val viewModel = Files.readString(
            Path.of(System.getProperty("user.dir"), "src/main/java/za/org/congregationassistant/ui/AppViewModel.kt"),
        )
        listOf("fun openPublicTalkEditor(", "fun openPublicTalkCreator(").forEach { opener ->
            assertTrue(opener, viewModel.substringAfter(opener).substringBefore("\n    }\n").contains("showPublicTalkProgramme()"))
        }
        assertTrue(
            viewModel.substringAfter("fun showPublicTalkProgramme(").substringBefore("\n    }\n")
                .contains("if (state.publicTalkProgramme == null) openPublicTalkProgramme() else reloadPublicTalkProgramme()"),
        )
        // A save can start while they are read. Only its own answer lets Save be tapped again.
        val reload = viewModel.substringAfter("fun reloadPublicTalkProgramme(").substringBefore("\n    }\n")
        assertTrue(reload.contains("loading = false,"))
        assertTrue(!reload.contains("saving = "))
    }
}

package za.org.congregationassistant.ui.screens

import java.nio.file.Files
import java.nio.file.Path
import java.util.Locale
import org.json.JSONArray
import org.json.JSONObject
import org.junit.After
import org.junit.Assert.assertEquals
import org.junit.Assert.assertNull
import org.junit.Before
import org.junit.Test
import za.org.congregationassistant.data.JsonCodec

/** When a brother last had a weekend or a support duty, and whether he has one the week after, in WordPress's words. */
class PickerRecencyTest {
    private val locale = Locale.getDefault()

    /** contracts/fixtures/mobile-recent-duties-v1.json, shared with the plugin and the web app. */
    private val fixture = JSONObject(
        Files.readString(
            generateSequence(Path.of(System.getProperty("user.dir")).toAbsolutePath()) { it.parent }
                .map { it.resolve("contracts/fixtures/mobile-recent-duties-v1.json") }
                .first { Files.isRegularFile(it) },
        ),
    )

    private fun JSONArray.strings() = List(length()) { getString(it) }

    @Before
    fun englishDates() = Locale.setDefault(Locale.UK)

    @After
    fun restoreLocale() = Locale.setDefault(locale)

    @Test
    fun `a name says when his last duty was and whether he has one the week after`() {
        listOf("weekend", "support").forEach { kind ->
            val list = fixture.getJSONObject(kind)
            val lines = list.getJSONObject("lines")
            val candidates = JsonCodec.candidates(list.getJSONObject("answer").toString())
            assertEquals(lines.keys().asSequence().toSet(), candidates.map { it.id }.toSet())
            candidates.forEach { candidate ->
                val isCurrent = candidate.id == list.getString("currentId")
                assertEquals(candidate.id, lines.getJSONArray(candidate.id).strings(), swapCandidateLines(candidate, isCurrent))
            }
            assertEquals(list.getString("help"), recentDutyHelp(candidates))
            // The midweek history has its own lines and help.
            assertNull(candidateHistoryHelp(candidates))
        }
    }

    @Test
    fun `nothing is said about the brother who has the duty now`() {
        val fred = JsonCodec.candidates(fixture.getJSONObject("weekend").getJSONObject("answer").toString()).first { it.id == "p-fred" }
        assertEquals(listOf("Last weekend duty: 5 Oct 2025"), swapCandidateLines(fred, isCurrent = false))
        assertEquals(emptyList<String>(), swapCandidateLines(fred, isCurrent = true))
    }

    @Test
    fun `the lists for a new talk have the same lines after what he does that day`() {
        val rows = fixture.getJSONObject("weekend").getJSONObject("answer").getJSONArray("candidates")
        val people = JsonCodec.publicTalkPeople(
            JSONObject().put("candidates", rows).put("chairmen", rows).put("readers", rows).toString(),
        )
        listOf(people.speakers, people.chairmen, people.readers).forEach { candidates ->
            val notes = candidates.associate { it.id to talkCandidateNote(it) }
            assertNull(notes["p-dan"])
            assertEquals("Last weekend duty: 11 Jan 2026. Last in this role: 2 Nov 2025", notes["p-ben"])
            assertEquals("$ON_SUPPORT_ROSTER_NOTE. Last weekend duty: 1 Feb 2026. Has a weekend duty the next weekend", notes["p-eli"])
        }
    }

    @Test
    fun `a name to host the visiting speaker says why it is where it is`() {
        val rows = fixture.getJSONObject("weekend").getJSONObject("answer").getJSONArray("candidates")
        val hosts = JsonCodec.publicTalkPeople(
            JSONObject().put("candidates", rows).put("chairmen", rows).put("readers", rows).put("hospitalityHosts", rows).toString(),
        ).hospitalityHosts
        val notes = hosts.associate { it.id to hospitalityHostNote(it, isCurrent = false) }
        assertNull(notes["p-dan"])
        assertEquals("Last weekend duty: 11 Jan 2026. Last in this role: 2 Nov 2025", notes["p-ben"])
        assertEquals("Last weekend duty: 1 Feb 2026. Has a weekend duty the next weekend", notes["p-eli"])
        assertNull(hospitalityHostNote(hosts.first { it.id == "p-ben" }, isCurrent = true))
        assertEquals(fixture.getJSONObject("weekend").getString("help"), recentDutyHelp(hosts))
    }

    @Test
    fun `an older plugin sends none of it, and a date that can't be read is left out`() {
        val older = JsonCodec.candidates("""{"candidates":[{"id":"p-1","displayName":"Leo Fischer","workedPreviousWeek":false}]}""")
        assertNull(older.single().recentDuty)
        assertEquals(emptyList<String>(), recentDutyLines(older.single()))
        assertNull(recentDutyHelp(older))

        val unreadable = JsonCodec.candidates(
            """{"candidates":[{"id":"p-1","displayName":"Leo Fischer","lastAssignedDate":"soon","lastAssignedForRole":7,"weekendDutyNextWeek":false}]}""",
        )
        assertEquals(emptyList<String>(), recentDutyLines(unreadable.single()))
    }
}

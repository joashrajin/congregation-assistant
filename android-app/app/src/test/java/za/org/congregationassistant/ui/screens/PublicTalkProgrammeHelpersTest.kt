package za.org.congregationassistant.ui.screens

import java.nio.file.Files
import java.time.LocalDate
import org.junit.Assert.assertEquals
import org.junit.Assert.assertNotNull
import org.junit.Assert.assertNull
import org.junit.Assert.assertTrue
import org.json.JSONObject
import org.junit.Test
import za.org.congregationassistant.data.AwayTalk
import za.org.congregationassistant.data.Candidate
import za.org.congregationassistant.data.MeetingsContractHarness
import za.org.congregationassistant.data.OutlineSuggestion
import za.org.congregationassistant.data.ProgrammeSpeaker
import za.org.congregationassistant.data.TalkOutline
import za.org.congregationassistant.data.VisitingProgrammeSpeaker

class PublicTalkProgrammeHelpersTest {
    private val outlines = listOf(
        TalkOutline(id = "o-1", number = 1, title = "How Well Do You Know God?", active = true),
        TalkOutline(id = "o-42", number = 42, title = "How Love Conquers Hatred", active = true),
        TalkOutline(id = "o-99", number = 99, title = "Retired Theme", active = false),
    )

    private val speakers = listOf(
        ProgrammeSpeaker(
            id = "p-ada",
            name = "Ada Elder",
            approved = true,
            active = true,
            elder = true,
            ministerialServant = false,
            outlineIds = listOf("o-42"),
        ),
        ProgrammeSpeaker(
            id = "p-ben",
            name = "Ben Servant",
            approved = false,
            active = true,
            elder = false,
            ministerialServant = true,
            outlineIds = listOf("o-1"),
        ),
        ProgrammeSpeaker(
            id = "p-left",
            name = "Carl Left",
            approved = true,
            active = false,
            elder = true,
            ministerialServant = false,
            outlineIds = emptyList(),
        ),
    )

    private val visiting = listOf(
        VisitingProgrammeSpeaker(
            id = "v-1",
            name = "Sam Visitor",
            congregation = "Hollybank",
            contact = "082 000 0000",
            active = true,
            outlineIds = listOf("o-42"),
        ),
        VisitingProgrammeSpeaker(
            id = "v-2",
            name = "Old Visitor",
            congregation = "Westside",
            contact = "",
            active = false,
            outlineIds = emptyList(),
        ),
    )

    @Test
    fun `nextWeekendDate picks the next matching weekend day`() {
        val wednesday = LocalDate.parse("2026-11-25")
        assertEquals(LocalDate.parse("2026-11-29"), nextWeekendDate(wednesday, "Sunday"))
        assertEquals(LocalDate.parse("2026-11-28"), nextWeekendDate(wednesday, "Saturday"))
        assertEquals(LocalDate.parse("2026-11-29"), nextWeekendDate(LocalDate.parse("2026-11-29"), "Sunday"))
    }

    @Test
    fun `awayTalkBrotherChoices lists active elders and servants plus current brother when editing`() {
        val creating = awayTalkBrotherChoices(speakers, editing = null)
        assertEquals(listOf("p-ada", "p-ben"), creating.map(AwayBrotherChoice::id))

        val legacyTalk = AwayTalk(
            id = "away-1",
            date = "2026-12-06",
            participantId = "p-left",
            speakerName = "Carl Left",
            outlineId = "o-1",
            talkNumber = 1,
            title = "How Well Do You Know God?",
            customOutline = false,
            destination = "Hollybank",
            notes = "",
            rowVersion = 1,
        )
        val editing = awayTalkBrotherChoices(speakers, editing = legacyTalk)
        assertEquals(listOf("p-left", "p-ada", "p-ben"), editing.map(AwayBrotherChoice::id))
        assertEquals("Current assignment", editing.first().subtitle)
    }

    @Test
    fun `awayTalksFiltered separates upcoming from past talks`() {
        val today = LocalDate.parse("2026-11-25")
        val talks = listOf(
            AwayTalk("a-past", "2026-11-15", "p-ada", "Ada Elder", null, 1, "Past", false, "North", "", 1),
            AwayTalk("a-later", "2026-12-13", "p-ada", "Ada Elder", null, 42, "Later", false, "South", "", 1),
            AwayTalk("a-soon", "2026-11-29", "p-ben", "Ben Servant", null, 1, "Soon", false, "East", "", 1),
        )
        assertEquals(listOf("a-soon", "a-later"), awayTalksFiltered(talks, today, AwayTalkFilter.UPCOMING).map(AwayTalk::id))
        assertEquals(listOf("a-later", "a-soon", "a-past"), awayTalksFiltered(talks, today, AwayTalkFilter.ALL).map(AwayTalk::id))
    }

    @Test
    fun `prioritizedOutlines puts speaker prepared outlines first and matches number or title`() {
        val ordered = prioritizedOutlines(outlines, preparedIds = setOf("o-42"), query = "")
        assertEquals(listOf("o-42", "o-1"), ordered.map(TalkOutline::id))

        val byNumber = prioritizedOutlines(outlines, preparedIds = emptySet(), query = "42")
        assertEquals(listOf("o-42"), byNumber.map(TalkOutline::id))

        val keepingRetired = prioritizedOutlines(outlines, preparedIds = emptySet(), query = "", keepIds = setOf("o-99"))
        assertEquals(listOf("o-1", "o-42", "o-99"), keepingRetired.map(TalkOutline::id))
    }

    @Test
    fun `checklistOutlines keeps a speaker's retired outline visible after it is unticked`() {
        val linked = setOf("o-99", "o-42")
        val opened = checklistOutlines(outlines, initialIds = linked, selected = linked, query = "", limit = 40)
        assertEquals(listOf("o-42", "o-99", "o-1"), opened.map(TalkOutline::id))

        // Unticked, the retired outline stays on the list, so it can be ticked again.
        val unticked = checklistOutlines(outlines, initialIds = linked, selected = setOf("o-42"), query = "", limit = 40)
        assertTrue(unticked.any { it.id == "o-99" })

        // A departed brother's list (no room for others) shows only what he has.
        val departed = checklistOutlines(outlines, initialIds = linked, selected = linked, query = "", limit = 0)
        assertEquals(listOf("o-42", "o-99"), departed.map(TalkOutline::id))

        // The limit counts only outlines he does not have.
        val limited = checklistOutlines(outlines, initialIds = setOf("o-99"), selected = setOf("o-99"), query = "", limit = 1)
        assertEquals(listOf("o-99", "o-1"), limited.map(TalkOutline::id))

        assertEquals("No. 99 · Retired Theme (retired)", checklistOutlineTitle(outlines[2]))
        assertEquals("No. 42 · How Love Conquers Hatred", checklistOutlineTitle(outlines[1]))
    }

    @Test
    fun `preparedOutlineIdsFor links local and visiting speakers to their catalogue outlines`() {
        assertEquals(
            setOf("o-42"),
            preparedOutlineIdsFor(
                visiting = false,
                localSpeakerId = "p-ada",
                visitingName = "",
                visitingCongregation = "",
                visitingSpeakers = visiting,
                programmeSpeakers = speakers,
            ),
        )
        assertEquals(
            setOf("o-42"),
            preparedOutlineIdsFor(
                visiting = true,
                localSpeakerId = null,
                visitingName = "sam visitor",
                visitingCongregation = "hollybank",
                visitingSpeakers = visiting,
                programmeSpeakers = speakers,
            ),
        )
    }

    @Test
    fun `suggestionOutlineDiff computes added and removed outlines`() {
        val suggestion = OutlineSuggestion(
            id = "s-1",
            participantId = "p-ada",
            name = "Ada Elder",
            outlineIds = listOf("o-1"),
            currentOutlineIds = listOf("o-42"),
        )
        val (added, removed) = suggestionOutlineDiff(suggestion, outlines.associateBy(TalkOutline::id))
        assertEquals(listOf("o-1"), added.map(TalkOutline::id))
        assertEquals(listOf("o-42"), removed.map(TalkOutline::id))
    }

    @Test
    fun `draft validators enforce required fields and bounds`() {
        val date = LocalDate.parse("2026-11-29")
        assertNotNull(validateAwayTalkDraft(null, "p-ada", false, "", "Hollybank", ""))
        assertNotNull(validateAwayTalkDraft(date, "", false, "", "Hollybank", ""))
        assertNotNull(validateAwayTalkDraft(date, "p-ada", true, "   ", "Hollybank", ""))
        assertNotNull(validateAwayTalkDraft(date, "p-ada", false, "", "", ""))
        assertNull(validateAwayTalkDraft(date, "p-ada", false, "", "Hollybank", "Private note"))

        assertTrue(validateOutlineDraft("0", "Title").isFailure)
        assertTrue(validateOutlineDraft("42", "").isFailure)
        assertEquals(42 to "Love", validateOutlineDraft("42", " Love ").getOrThrow())

        assertNotNull(validateVisitingSpeakerDraft("", "Hollybank", ""))
        assertNotNull(validateVisitingSpeakerDraft("Sam", "", ""))
        assertNull(validateVisitingSpeakerDraft("Sam", "Hollybank", "082 000 0000"))

        val today = LocalDate.parse("2026-11-25")
        assertTrue(validateAutoFillDraft(null, "12", "26", today).isFailure)
        assertTrue(validateAutoFillDraft(date, "0", "26", today).isFailure)
        assertTrue(validateAutoFillDraft(date, "27", "26", today).isFailure)
        assertEquals(
            ValidatedAutoFill("2026-11-29", 12, 26),
            validateAutoFillDraft(date, "12", "26", today).getOrThrow(),
        )
    }

    @Test
    fun `validateAutoFillDraft keeps to WordPress's limits`() {
        val today = LocalDate.parse("2026-11-25")
        // Public_Talk_Autofill: from today (autofill_past), repeat gap 4 to 104 weeks.
        assertEquals(
            AUTO_FILL_PAST_MESSAGE,
            validateAutoFillDraft(today.minusDays(1), "12", "26", today).exceptionOrNull()?.message,
        )
        assertEquals("2026-11-25", validateAutoFillDraft(today, "12", "26", today).getOrThrow().startDate)
        assertTrue(validateAutoFillDraft(today, "12", "3", today).isFailure)
        assertEquals(4, validateAutoFillDraft(today, "12", "4", today).getOrThrow().repeatGap)
        assertEquals(104, validateAutoFillDraft(today, "12", "104", today).getOrThrow().repeatGap)
        assertTrue(validateAutoFillDraft(today, "12", "105", today).isFailure)
        assertEquals(26, validateAutoFillDraft(today, "26", "26", today).getOrThrow().weeks)
    }

    @Test
    fun `auto-fill limits are WordPress's`() {
        // The plugin's PHPUnit test pins Public_Talk_Autofill to the same fixture.
        val limits = JSONObject(
            Files.readString(
                MeetingsContractHarness.findRepositoryFile(
                    "contracts/fixtures/mobile-public-talk-autofill-limits-v1.json",
                ),
            ),
        )
        assertEquals(limits.getInt("maxWeeks"), AUTO_FILL_MAX_WEEKS)
        assertEquals(limits.getInt("minRepeatWeeks"), AUTO_FILL_MIN_REPEAT_WEEKS)
        assertEquals(limits.getInt("maxRepeatWeeks"), AUTO_FILL_MAX_REPEAT_WEEKS)
        assertEquals(
            limits.getJSONObject("errors").getJSONObject("autofill_past").getString("message"),
            AUTO_FILL_PAST_MESSAGE,
        )
    }

    @Test
    fun `awayTalkStartsWithCustomTitle preserves explicit custom and legacy untyped titles`() {
        val catalogueTalk = AwayTalk("a-1", "2026-11-29", "p-ada", "Ada", "o-42", 42, "Love", false, "Hollybank", "", 1)
        val customTalk = AwayTalk("a-2", "2026-11-29", "p-ada", "Ada", null, null, "Special Theme", true, "Hollybank", "", 1)
        val legacyTitled = AwayTalk("a-3", "2026-11-29", "p-ada", "Ada", null, null, "Legacy Theme", false, "Hollybank", "", 1)
        val tbaTalk = AwayTalk("a-4", "2026-11-29", "p-ada", "Ada", null, null, "", false, "Hollybank", "", 1)

        assertEquals(false, awayTalkStartsWithCustomTitle(null))
        assertEquals(false, awayTalkStartsWithCustomTitle(catalogueTalk))
        assertEquals(true, awayTalkStartsWithCustomTitle(customTalk))
        assertEquals(true, awayTalkStartsWithCustomTitle(legacyTitled))
        assertEquals(false, awayTalkStartsWithCustomTitle(tbaTalk))
    }

    @Test
    fun `pickerResultCountLabel formats total and filtered counts`() {
        assertEquals("194 outlines", pickerResultCountLabel(194, 194, "outline", "outlines", ""))
        assertEquals("1 outline", pickerResultCountLabel(1, 1, "outline", "outlines", "   "))
        assertEquals("12 of 194 outlines", pickerResultCountLabel(12, 194, "outline", "outlines", "kingdom"))
        assertEquals("0 of 1 outline", pickerResultCountLabel(0, 1, "outline", "outlines", "missing"))
        assertEquals("60 publishers", pickerResultCountLabel(60, 60, "publisher", "publishers", ""))
    }

    @Test
    fun `picker filters keep all entries beyond 50 without truncation`() {
        val manyOutlines = (1..60).map { i -> TalkOutline("o-$i", i, "Outline Theme $i", active = true) }
        val manyHosts = (1..60).map { i -> Candidate("h-$i", "Host Publisher $i", workedPreviousWeek = false, groupId = 1) }
        val manyVisiting = (1..60).map { i ->
            VisitingProgrammeSpeaker("v-$i", "Visitor $i", "Congregation $i", "", active = true, outlineIds = emptyList())
        }

        val allOutlines = prioritizedOutlines(manyOutlines, preparedIds = setOf("o-55"), query = "")
        assertEquals(60, allOutlines.size)
        assertEquals("o-55", allOutlines.first().id)
        assertEquals("o-60", allOutlines.last().id)

        val allHosts = filterHospitalityHosts(manyHosts, query = "")
        assertEquals(60, allHosts.size)
        assertEquals("h-60", allHosts.last().id)
        assertEquals(listOf("h-55"), filterHospitalityHosts(manyHosts, query = "55").map(Candidate::id))

        val allVisiting = filterVisitingSpeakers(manyVisiting, query = "")
        assertEquals(60, allVisiting.size)
        assertTrue(allVisiting.any { it.id == "v-55" })
    }

    @Test
    fun `filterProgrammeSpeakers sorts by approval and activity tiers then case-insensitively by name`() {
        val mixed = listOf(
            ProgrammeSpeaker("inactive-z", "Zed Inactive", approved = true, active = false, elder = true, ministerialServant = false, outlineIds = emptyList()),
            ProgrammeSpeaker("inactive-a", "alan inactive", approved = false, active = false, elder = false, ministerialServant = true, outlineIds = emptyList()),
            ProgrammeSpeaker("unapproved-b", "Ben Pending", approved = false, active = true, elder = false, ministerialServant = true, outlineIds = emptyList()),
            ProgrammeSpeaker("unapproved-a", "adam pending", approved = false, active = true, elder = false, ministerialServant = true, outlineIds = emptyList()),
            ProgrammeSpeaker("approved-c", "charlie approved", approved = true, active = true, elder = true, ministerialServant = false, outlineIds = emptyList()),
            ProgrammeSpeaker("approved-b", "Beta Approved", approved = true, active = true, elder = true, ministerialServant = false, outlineIds = emptyList()),
            ProgrammeSpeaker("approved-a", "alpha approved", approved = true, active = true, elder = true, ministerialServant = false, outlineIds = emptyList()),
        )

        assertEquals(
            listOf("approved-a", "approved-b", "approved-c", "unapproved-a", "unapproved-b", "inactive-a", "inactive-z"),
            filterProgrammeSpeakers(mixed, query = "").map(ProgrammeSpeaker::id),
        )
        assertEquals(
            listOf("approved-a", "approved-b", "approved-c"),
            filterProgrammeSpeakers(mixed, query = "  APPROVED ").map(ProgrammeSpeaker::id),
        )
        assertEquals(
            listOf("approved-a", "unapproved-a", "inactive-a"),
            filterProgrammeSpeakers(mixed, query = "a").map(ProgrammeSpeaker::id).filter { it.endsWith("-a") },
        )
    }

    @Test
    fun `filterVisitingSpeakers sorts active first then case-insensitively by name and matches congregation`() {
        val mixed = listOf(
            VisitingProgrammeSpeaker("v-inactive-b", "Bruno Old", "Westside", "", active = false, outlineIds = emptyList()),
            VisitingProgrammeSpeaker("v-inactive-a", "albert old", "Hollybank", "", active = false, outlineIds = emptyList()),
            VisitingProgrammeSpeaker("v-active-c", "carl active", "Northside", "", active = true, outlineIds = emptyList()),
            VisitingProgrammeSpeaker("v-active-b", "Brian Active", "Hollybank", "", active = true, outlineIds = emptyList()),
            VisitingProgrammeSpeaker("v-active-a", "alan active", "Southside", "", active = true, outlineIds = emptyList()),
        )

        assertEquals(
            listOf("v-active-a", "v-active-b", "v-active-c", "v-inactive-a", "v-inactive-b"),
            filterVisitingSpeakers(mixed, query = "").map(VisitingProgrammeSpeaker::id),
        )
        assertEquals(
            listOf("v-active-b", "v-inactive-a"),
            filterVisitingSpeakers(mixed, query = "  hollYBANK ").map(VisitingProgrammeSpeaker::id),
        )
        assertEquals(
            listOf("v-active-a", "v-inactive-a"),
            filterVisitingSpeakers(mixed, query = "AL").map(VisitingProgrammeSpeaker::id),
        )
    }

    @Test
    fun `precomputed speaker sort keys match baseline comparator on realistic catalogs`() {
        val localCatalog = (1..120).map { i ->
            val prefix = if (i % 2 == 0) "brother" else "Brother"
            ProgrammeSpeaker(
                id = "p-$i",
                name = "$prefix ${('Z' - (i % 26))}${i.toString().padStart(3, '0')}",
                approved = i % 3 != 0,
                active = i % 7 != 0,
                elder = i % 2 == 0,
                ministerialServant = i % 2 != 0,
                outlineIds = emptyList(),
            )
        }
        val visitingCatalog = (1..250).map { i ->
            val prefix = if (i % 2 == 0) "visitor" else "Visitor"
            VisitingProgrammeSpeaker(
                id = "v-$i",
                name = "$prefix ${('Z' - (i % 26))}${i.toString().padStart(3, '0')}",
                congregation = "Congregation ${i % 20}",
                contact = "",
                active = i % 5 != 0,
                outlineIds = emptyList(),
            )
        }

        fun baselineProgramme(list: List<ProgrammeSpeaker>, query: String): List<ProgrammeSpeaker> {
            val needle = query.trim().lowercase()
            return list
                .filter { needle.isEmpty() || it.name.lowercase().contains(needle) }
                .sortedWith(
                    compareByDescending<ProgrammeSpeaker> { it.active && it.approved }
                        .thenByDescending { it.active }
                        .thenBy { it.name.lowercase() },
                )
        }

        fun baselineVisiting(list: List<VisitingProgrammeSpeaker>, query: String): List<VisitingProgrammeSpeaker> {
            val needle = query.trim().lowercase()
            return list
                .filter { s ->
                    needle.isEmpty() ||
                        s.name.lowercase().contains(needle) ||
                        s.congregation.lowercase().contains(needle)
                }
                .sortedWith(
                    compareByDescending<VisitingProgrammeSpeaker> { it.active }
                        .thenBy { it.name.lowercase() },
                )
        }

        for (query in listOf("", "brother", "1", "congregation 5")) {
            assertEquals(baselineProgramme(localCatalog, query), filterProgrammeSpeakers(localCatalog, query))
            assertEquals(baselineVisiting(visitingCatalog, query), filterVisitingSpeakers(visitingCatalog, query))
        }

        repeat(50) {
            baselineProgramme(localCatalog, "")
            filterProgrammeSpeakers(localCatalog, "")
            baselineVisiting(visitingCatalog, "")
            filterVisitingSpeakers(visitingCatalog, "")
        }

        val iterations = 200
        val baselineStart = System.nanoTime()
        repeat(iterations) {
            baselineProgramme(localCatalog, "")
            baselineVisiting(visitingCatalog, "")
        }
        val baselineNanos = System.nanoTime() - baselineStart

        val optimizedStart = System.nanoTime()
        repeat(iterations) {
            filterProgrammeSpeakers(localCatalog, "")
            filterVisitingSpeakers(visitingCatalog, "")
        }
        val optimizedNanos = System.nanoTime() - optimizedStart

        println(
            "Speaker sorting benchmark ($iterations runs, ${localCatalog.size} local + ${visitingCatalog.size} visiting): " +
                "baseline=${baselineNanos / 1_000_000.0} ms, precomputed=${optimizedNanos / 1_000_000.0} ms",
        )
        assertTrue(baselineNanos > 0L && optimizedNanos > 0L)
    }
}

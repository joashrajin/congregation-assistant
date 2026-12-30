package za.org.congregationassistant.ui.screens

import java.io.File
import org.json.JSONArray
import org.json.JSONObject
import org.junit.Assert.assertEquals
import org.junit.Assert.assertFalse
import org.junit.Assert.assertTrue
import org.junit.Test
import za.org.congregationassistant.data.CongregationMessage
import za.org.congregationassistant.data.NoticeAttachment

class OverviewStartupLoadingTest {
    @Test
    fun `the Overview has nothing to show only without assignments, messages or cards`() {
        assertTrue(overviewHasNothingToShow(assignmentsShown = false, otherCardsShown = false))
        // A saved copy shows at once, while the load still runs.
        assertFalse(overviewHasNothingToShow(assignmentsShown = true, otherCardsShown = false))
        // So does a card that is already there, such as the one-time notifications card.
        assertFalse(overviewHasNothingToShow(assignmentsShown = false, otherCardsShown = true))
    }

    @Test
    fun `a notice that was opened is not on the Overview, so it does not end the start-up`() {
        val notices = listOf(notice("notice-1"), notice("notice-2"))
        assertTrue(overviewShowsNotices(notices, setOf("notice-1"), asksForNotifications = false))
        assertFalse(overviewShowsNotices(notices, setOf("notice-1", "notice-2"), asksForNotifications = false))
        // The card that asks for notifications stands there for opened notices too, but not for none.
        assertTrue(overviewShowsNotices(notices, setOf("notice-1", "notice-2"), asksForNotifications = true))
        assertFalse(overviewShowsNotices(emptyList(), emptySet(), asksForNotifications = true))
        // A pinned one stays there once it is opened.
        val pinned = listOf(notice("notice-1").copy(isPinned = true))
        assertTrue(overviewShowsNotices(pinned, setOf("notice-1"), asksForNotifications = false))
    }

    @Test
    fun `the notices at the top of the Overview are the ones the web app shows too`() {
        val top = JSONObject(File("../../contracts/fixtures/mobile-overview-notices-v1.json").readText()).getJSONObject("top")
        assertEquals(top.getInt("limit"), TOP_NOTICES)
        fun JSONArray.ids() = List(length()) { getString(it) }
        val cases = top.getJSONArray("cases")
        for (index in 0 until cases.length()) {
            val case = cases.getJSONObject(index)
            val pinned = case.getJSONArray("pinned").ids()
            val notices = top.getJSONArray("board").let { board ->
                List(board.length()) { board.getJSONObject(it) }.map {
                    notice(it.getString("id")).copy(
                        isPinned = it.getBoolean("isPinned") || it.getString("id") in pinned,
                        mine = it.getBoolean("mine"),
                    )
                }
            }.sortedByDescending(CongregationMessage::isPinned)
            val shown = topNotices(
                notices,
                opened = case.getJSONArray("opened").ids().toSet(),
                openedHere = case.getJSONArray("openedHere").ids(),
                reading = if (case.has("reading")) case.getString("reading") else null,
            )
            assertEquals(case.getString("name"), case.getJSONArray("top").ids(), shown.map(CongregationMessage::id))
        }
    }

    @Test
    fun `the pinned notice stands open by itself, but not one for the elders`() {
        val cases = JSONObject(File("../../contracts/fixtures/mobile-overview-notices-v1.json").readText())
            .getJSONObject("open").getJSONArray("cases")
        for (index in 0 until cases.length()) {
            val case = cases.getJSONObject(index)
            val change = case.getJSONObject("change")
            val message = notice("notice-1").copy(
                isPinned = change.optBoolean("isPinned"),
                mine = change.optBoolean("mine"),
                audienceType = change.optString("audienceType", "all"),
            )
            assertEquals(case.getString("name"), case.getBoolean("open"), message.standsOpen)
            assertEquals(case.getString("name"), case.getBoolean("open"), TopNoticesVisit().isOpen(message))
        }
    }

    @Test
    fun `back in the app after half an hour is a new visit`() {
        val open = JSONObject(File("../../contracts/fixtures/mobile-overview-notices-v1.json").readText()).getJSONObject("open")
        assertEquals(open.getInt("newVisitMinutes"), NEW_VISIT_MINUTES)
        val left = 1_800_000_000_000L
        assertFalse(isNewVisit(left, left + 30 * 60_000L - 1))
        assertTrue(isNewVisit(left, left + 30 * 60_000L))
        assertFalse("never left", isNewVisit(0L, left))
        assertFalse("the clock was put back", isNewVisit(left, left - 60_000L))
    }

    @Test
    fun `a tap closes the pinned notice for this visit, and one that is corrected is open again`() {
        val pinned = notice("notice-1").copy(isPinned = true)
        val plain = notice("notice-2")
        // Shown open while it was new: read, and amber until it is closed.
        val shown = TopNoticesVisit().shown(listOf("notice-1"))
        assertEquals(TopNoticesVisit(openedHere = listOf("notice-1"), shownNew = listOf("notice-1")), shown)
        val closed = shown.toggled(pinned, wasNew = false)
        assertFalse(closed.isOpen(pinned))
        assertEquals(emptyList<String>(), closed.shownNew)
        val open = closed.toggled(pinned, wasNew = false)
        assertTrue(open.isOpen(pinned))
        assertEquals(listOf("notice-1"), open.expanded)
        assertFalse(open.toggled(pinned, wasNew = false).isOpen(pinned))
        assertTrue(closed.shown(listOf("notice-1")).isOpen(pinned))
        // Another one opens and closes as before, and only one that was new keeps its place.
        assertEquals(listOf("notice-1", "notice-2"), shown.toggled(plain, wasNew = true).openedHere)
        assertEquals(listOf("notice-1"), shown.toggled(plain, wasNew = false).openedHere)
        assertFalse(shown.toggled(plain, wasNew = true).toggled(plain, wasNew = false).isOpen(plain))
    }

    @Test
    fun `a closed notice says its first words, but not those of one for the elders`() {
        assertEquals("One line. Another.", topNoticeSnippet(notice("n1").copy(body = "One line.\n\nAnother.")))
        assertEquals("Elders", topNoticeSnippet(notice("n1").copy(audienceType = "elders", audienceLabel = "Elders")))
        assertEquals("For the elders", topNoticeSnippet(notice("n1").copy(audienceType = "elders")))
        // One without a text says what its files are, and one for the elders not even that.
        val document = notice("n1").copy(body = "", attachments = listOf(NoticeAttachment("f1", "Accounts.pdf", "application/pdf", 10L)))
        assertEquals("PDF document", topNoticeSnippet(document))
        assertEquals("Elders", topNoticeSnippet(document.copy(audienceType = "elders", audienceLabel = "Elders")))
    }

    private fun notice(id: String) = CongregationMessage(
        id = id,
        body = "A notice.",
        authorName = "Pat Example",
        createdAt = "2030-01-01 10:00:00",
        expiresAt = "2030-02-01 10:00:00",
        mine = false,
    )
}

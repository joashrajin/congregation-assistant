package za.org.congregationassistant.ui.screens

import androidx.compose.runtime.saveable.SaverScope
import org.junit.Assert.assertEquals
import org.junit.Assert.assertFalse
import org.junit.Assert.assertNull
import org.junit.Assert.assertTrue
import org.junit.Test
import za.org.congregationassistant.data.CongregationMessage

/** What the Coordinator or Secretary has typed and not saved, on every way out of its form. */
class NoticeFormsTest {
    private val letter = CongregationMessage(
        id = "n-1",
        body = "Please read.",
        authorName = "Sam",
        createdAt = "2030-01-10 09:00:00",
        expiresAt = "2030-02-10 23:30:00",
        mine = true,
        title = "Letter",
        category = "letters",
        revision = "r1-f1",
    )
    private val parking = letter.copy(id = "n-2", title = "Parking", body = "Behind the hall.", revision = "p1")
    private val started = NoticeForms(new = NoticeForm(title = "Sunday", text = "Bring a friend.", audienceType = "elders"))

    private fun NoticeForms.writing(text: String) = typed(open.copy(text = text))

    @Test
    fun `another notice never takes the place of an unfinished change`() {
        val both = started.opening(letter).writing("Read it by Friday.").opening(parking).writing("On the street.")
        assertEquals("n-2", both.open.editingId)
        // Pressed again: it goes on where it was, and does not start over.
        val again = both.opening(letter)
        assertEquals("n-1" to "Read it by Friday.", again.open.editingId to again.open.text)
        // Each comes back once the one before it is saved or closed, and the new notice last.
        val afterOne = again.closed()
        assertEquals("n-2" to "On the street.", afterOne.open.editingId to afterOne.open.text)
        assertEquals(started, afterOne.closed())
        assertEquals(NoticeForms(), started.closed())
    }

    @Test
    fun `a change with nothing changed in it is not kept and closes without a question`() {
        val opened = started.opening(letter)
        assertFalse(opened.edit!!.isChanged)
        assertEquals(started, opened.unfinished())
        assertEquals(listOf("n-2"), opened.opening(parking).edits.map { it.noticeId })
        val typed = opened.writing("Other")
        assertTrue(typed.edit!!.isChanged)
        assertEquals(typed, typed.unfinished())
        assertFalse(typed.writing(letter.body).edit!!.isChanged)
        // Taking the text away is a change too: with a file the notice needs none.
        assertTrue(typed.writing("").edit!!.isChanged)
        // Every field counts, the pin and the days too.
        listOf<NoticeForm.() -> NoticeForm>(
            { copy(title = "Other") }, { copy(category = "general") }, { copy(audienceType = "elders") },
            { copy(isPinned = true) }, { copy(isStanding = true) }, { copy(expiryDays = 14) },
        ).forEach { change -> assertTrue(opened.typed(opened.open.change()).edit!!.isChanged) }
        // A failed try to save the pin, which was then set back, is nothing to lose.
        val back = opened.typed(opened.open.copy(isPinned = true).sent()).let { it.typed(it.open.copy(isPinned = false)) }
        assertFalse(back.edit!!.isChanged)
    }

    @Test
    fun `a pin set on the board is no change made in the form`() {
        val pinned = letter.copy(isPinned = true)
        val untouched = started.opening(letter).beside(listOf(pinned))
        assertFalse(untouched.edit!!.isChanged)
        assertTrue(untouched.open.isPinned)
        val typed = started.opening(letter).writing("Other").beside(listOf(pinned))
        assertEquals("Other", typed.open.text)
        assertNull("Saving does not send a pin nobody touched.", typed.open.draft().isPinned)
        assertFalse(typed.writing(letter.body).edit!!.isChanged)
    }

    @Test
    fun `a change is behind only when the notice says something else`() {
        val typed = started.opening(letter).writing("Read it by Friday.")
        val now = letter.copy(body = "Read it by Monday.", revision = "r2-f1")
        val beside = typed.beside(listOf(now))
        assertEquals("What was typed stays, and says what it was made on.", typed, beside)
        assertTrue(beside.edit!!.isBehind(now))
        // A file added to it, here or by somebody else, is none of its words.
        assertFalse(beside.edit!!.isBehind(letter.copy(revision = "r1-f1-f2")))
        // An older plugin names no revision, and one that is gone has none.
        assertFalse(beside.edit!!.isBehind(now.copy(revision = null)))
        assertFalse(beside.edit!!.isBehind(null))
        // Nothing typed: it simply shows what the notice says now.
        val fresh = started.opening(letter).beside(listOf(now))
        assertEquals(NoticeForm.of(now), fresh.open)
        assertFalse(fresh.edit!!.isBehind(now))
        // It was saved, and only the answer was lost.
        val arrived = typed.beside(listOf(letter.copy(body = "Read it by Friday.", revision = "r3-f1")))
        assertFalse(arrived.edit!!.isChanged)
        assertEquals("r3-f1", arrived.open.revision)
    }

    @Test
    fun `turning a notice off takes only the change to it, and only once it is off`() {
        val both = started.opening(letter).writing("One").opening(parking).writing("Two")
        val asked = both.turningOff("n-2")
        assertEquals("Until WordPress has done it, nothing is gone.", both.edits, asked.beside(listOf(letter, parking)).edits)
        assertEquals("n-1" to "One", asked.beside(listOf(letter)).open.let { it.editingId to it.text })
        // It was refused, and somebody else turns the notice off later: that is no reason to lose the words.
        val refused = asked.saved().beside(listOf(letter))
        assertTrue(refused.edit!!.noticeGone)
        assertEquals("Two", refused.open.text)
    }

    @Test
    fun `a change to a notice that has gone is a new notice, beside the one that is being written`() {
        val gone = started.opening(letter).writing("Read it by Friday.").beside(listOf(parking))
        assertTrue(gone.edit!!.noticeGone && gone.edit!!.isChanged)
        assertEquals("Letter" to "Read it by Friday.", gone.open.title to gone.open.text)
        val draft = gone.open.draft()
        assertNull(gone.open.editingId)
        assertNull(draft.revision)
        // It has no end date to keep, and says whether it is pinned, as every new one.
        assertEquals(DEFAULT_NOTICE_DAYS to false, draft.expiryDays to draft.isPinned)
        assertEquals(gone, gone.beside(emptyList()))
        assertEquals(gone, gone.unfinished())
        // The one that was being written comes back after it.
        assertEquals(started, gone.closed())
        assertEquals(gone, gone.opening(parking).closed())
        // Nothing was changed in it: there is nothing to keep.
        assertEquals(started, started.opening(letter).beside(emptyList()))
    }

    @Test
    fun `a reason is kept until its answer is given`() {
        val forms = started.withReason("p-1", "Add the time.").withReason("p-2", "Not now.")
        assertEquals(setOf("p-1", "p-2"), forms.withReasonsFor(listOf("p-1", "p-2", "p-3")).reasons.keys)
        assertEquals(mapOf("p-2" to "Not now."), forms.withReasonsFor(listOf("p-2")).reasons)
        assertEquals(setOf("p-1"), forms.withReason("p-2", "").reasons.keys)
        assertEquals(forms.reasons, forms.opening(letter).closed().reasons)
    }

    @Test
    fun `Android brings all of it back`() {
        val forms = started.opening(letter).writing("One").opening(parking).writing("Two").withReason("p-1", "Add the time.")
            .beside(listOf(parking)).turningOff("n-2")
        val saved = with(NoticeForms.Saver) { SaverScope { true }.save(forms) }
        assertEquals(forms, NoticeForms.Saver.restore(checkNotNull(saved)))
    }
}

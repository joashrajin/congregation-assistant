package za.org.congregationassistant.ui.screens

import java.io.File
import org.junit.Assert.assertEquals
import org.junit.Assert.assertTrue
import org.junit.Test

class FormDialogFrameTest {
    @Test
    fun `a form dialog is centred in the space the bars and the keyboard leave`() {
        // 2280 px screen, 66 px status bar, 66 px navigation bar: a 1000 px dialog is centred between them.
        assertEquals(66 + (2280 - 132 - 1000) / 2, formDialogOffset(windowSize = 2280, dialogSize = 1000, freeStart = 66, freeEnd = 66))
        // With an 822 px keyboard it is centred above the keyboard instead, and its bottom stays above it.
        val top = formDialogOffset(windowSize = 2280, dialogSize = 1000, freeStart = 66, freeEnd = 822)
        assertEquals(66 + (2280 - 66 - 822 - 1000) / 2, top)
        assertEquals(true, top + 1000 <= 2280 - 822)
        // A dialog as tall as the free space (its fields scroll) starts right under the status bar.
        assertEquals(66, formDialogOffset(windowSize = 2280, dialogSize = 1392, freeStart = 66, freeEnd = 822))
        assertEquals(66, formDialogOffset(windowSize = 2280, dialogSize = 1500, freeStart = 66, freeEnd = 822))
        assertEquals(66, formDialogOffset(windowSize = 100, dialogSize = 50, freeStart = 66, freeEnd = 822))
    }

    @Test
    fun `a screen-wide form dialog is centred in the width the bars leave`() {
        // Landscape, 2280 px wide, with a 126 px navigation bar on the right: the dialog stays clear of it.
        val left = formDialogOffset(windowSize = 2280, dialogSize = 2024, freeStart = 0, freeEnd = 126)
        assertEquals((2280 - 126 - 2024) / 2, left)
        assertEquals(true, left + 2024 <= 2280 - 126)
        // A camera cut-out on the left pushes it right by as much.
        assertEquals(100 + (2280 - 100 - 2024) / 2, formDialogOffset(windowSize = 2280, dialogSize = 2024, freeStart = 100, freeEnd = 0))
    }

    @Test
    fun `while someone types a form dialog's top stays put`() {
        // 2280 px window, 66 px status bar, 822 px keyboard: the dialog's top was at 300.
        // A search leaves fewer names and the dialog gets shorter: its top stays.
        assertEquals(300, formDialogTopWhileTyping(previousTop = 300, windowHeight = 2280, dialogHeight = 400, freeTop = 66, freeBottom = 822))
        // A field gains a line: it grows downwards while there is room above the keyboard.
        assertEquals(300, formDialogTopWhileTyping(previousTop = 300, windowHeight = 2280, dialogHeight = 1000, freeTop = 66, freeBottom = 822))
        // Then it moves up only as far as it must to stay above the keyboard...
        assertEquals(2280 - 822 - 1200, formDialogTopWhileTyping(previousTop = 300, windowHeight = 2280, dialogHeight = 1200, freeTop = 66, freeBottom = 822))
        // ...and never above the status bar.
        assertEquals(66, formDialogTopWhileTyping(previousTop = 300, windowHeight = 2280, dialogHeight = 1500, freeTop = 66, freeBottom = 822))
    }

    @Test
    fun `a form dialog follows the keyboard as it opens, then stays put while it changes height`() {
        // 2280 px window, 66 px status and navigation bars, a 1000 px dialog: it first shows centred.
        val noKeyboard = FormDialogSpace(windowHeight = 2280, freeTop = 66, freeBottom = 66, keyboardShown = false, keyboardOpeningOrClosing = true)
        var top = formDialogTop(previousTop = 0, previous = null, now = noKeyboard, dialogHeight = 1000)
        assertEquals(66 + (2280 - 132 - 1000) / 2, top)
        // The keyboard slides up: the dialog is centred above it at each step.
        var previous = noKeyboard
        for (bottom in listOf(300, 600, 822)) {
            val opening = noKeyboard.copy(freeBottom = bottom, keyboardShown = true)
            top = formDialogTop(top, previous, opening, dialogHeight = 1000)
            assertEquals(formDialogOffset(2280, 1000, 66, bottom), top)
            previous = opening
        }
        val open = noKeyboard.copy(freeBottom = 822, keyboardShown = true, keyboardOpeningOrClosing = false)
        top = formDialogTop(top, previous, open, dialogHeight = 1000)
        assertEquals(66 + (2280 - 66 - 822 - 1000) / 2, top)
        // Gboard's top strip gets taller after the first key: the dialog still fits above it and stays put.
        val taller = open.copy(freeBottom = 900)
        assertEquals(top, formDialogTop(top, open, taller, dialogHeight = 1000))
        // Its emoji panel is much taller: the dialog moves up only as far as it must.
        val emoji = open.copy(freeBottom = 1100)
        assertEquals(2280 - 1100 - 1000, formDialogTop(top, taller, emoji, dialogHeight = 1000))
        // The keyboard closes: the dialog is centred again.
        val closing = emoji.copy(freeBottom = 400, keyboardOpeningOrClosing = true)
        assertEquals(formDialogOffset(2280, 1000, 66, 400), formDialogTop(180, emoji, closing, dialogHeight = 1000))
    }

    @Test
    fun `a keyboard that appears at once still gets the dialog centred above it`() {
        val noKeyboard = FormDialogSpace(windowHeight = 2280, freeTop = 66, freeBottom = 66, keyboardShown = false, keyboardOpeningOrClosing = true)
        val open = noKeyboard.copy(freeBottom = 822, keyboardShown = true, keyboardOpeningOrClosing = false)
        assertEquals(formDialogOffset(2280, 1000, 66, 822), formDialogTop(640, noKeyboard, open, dialogHeight = 1000))
    }

    @Test
    fun `turning the phone with the keyboard up centres the dialog again`() {
        val upright = FormDialogSpace(windowHeight = 2280, freeTop = 66, freeBottom = 822, keyboardShown = true, keyboardOpeningOrClosing = false)
        val onItsSide = FormDialogSpace(windowHeight = 1080, freeTop = 66, freeBottom = 683, keyboardShown = true, keyboardOpeningOrClosing = false)
        assertEquals(formDialogOffset(1080, 300, 66, 683), formDialogTop(262, upright, onItsSide, dialogHeight = 300))
    }

    @Test
    fun `with little room above the keyboard a form dialog keeps its size and scrolls`() {
        // Upright, 1392 px are free above the keyboard: the dialog fits in that.
        assertEquals(1392, formDialogMaxHeight(room = 1392, keyboardRoom = 1392, roomWithoutKeyboard = 2082, keyboardShown = true, shortRoom = 660))
        // On its side only 331 px are free above the keyboard: the dialog keeps the 948 px it had
        // without the keyboard, so nothing in it moves, and scrolls.
        assertEquals(948, formDialogMaxHeight(room = 331, keyboardRoom = 331, roomWithoutKeyboard = 948, keyboardShown = true, shortRoom = 660))
        // Android's first, shorter measure of the window (948 px high, so 199 px free) gets the same.
        assertEquals(948, formDialogMaxHeight(room = 199, keyboardRoom = 331, roomWithoutKeyboard = 948, keyboardShown = true, shortRoom = 660))
        // Halfway up its slide the keyboard leaves 640 px, but the room is judged from where it ends
        // (331 px), so the dialog keeps its size from the start instead of shrinking first.
        assertEquals(948, formDialogMaxHeight(room = 640, keyboardRoom = 331, roomWithoutKeyboard = 948, keyboardShown = true, shortRoom = 660))
        // Without the keyboard it gets the free space, whatever the text size: its own list scrolls.
        assertEquals(948, formDialogMaxHeight(room = 948, keyboardRoom = 948, roomWithoutKeyboard = 948, keyboardShown = false, shortRoom = 990))
        assertEquals(816, formDialogMaxHeight(room = 816, keyboardRoom = 948, roomWithoutKeyboard = 948, keyboardShown = false, shortRoom = 990))
    }

    @Test
    fun `the frame tells the keyboard opening and closing from a change of height`() {
        // Each step is one placed frame: the keyboard's height now, and the height it slides to.
        var keyboard = FormDialogKeyboard()
        fun frame(height: Int, target: Int): Pair<Boolean, Int> =
            (keyboard.openingOrClosing(target) to keyboard.heightForRoom(height, target)).also {
                keyboard = keyboard.after(height, target)
            }
        // Opening from down: the whole slide is an opening, and the room is judged from where it ends.
        assertEquals(true to 822, frame(0, 822))
        assertEquals(true to 822, frame(400, 822))
        assertEquals(true to 822, frame(822, 822))
        // Up and still: not opening, so the dialog keeps its top.
        assertEquals(false to 822, frame(822, 822))
        // The emoji panel makes it taller: a change of height, not an opening.
        assertEquals(false to 1100, frame(900, 1100))
        assertEquals(false to 1100, frame(1100, 1100))
        // Closed (here by a back swipe, which leaves Compose's own starting height behind): closing,
        // and the room is still judged from the tallest it was, so the dialog isn't squeezed on the way.
        assertEquals(true to 1100, frame(600, 0))
        assertEquals(true to 0, frame(0, 0))
        // Opened again: seen as an opening, so the dialog is centred above it.
        assertEquals(true to 822, frame(0, 822))
    }

    @Test
    fun `a keyboard sent back down partway up keeps the room it was judged by`() {
        // Android 10 emulates the slide; sent back down before it ends, the keyboard heads for 0 while
        // still low. The room stays judged from the height it was heading for, so nothing flips.
        var keyboard = FormDialogKeyboard()
        keyboard = keyboard.after(0, 822)
        keyboard = keyboard.after(300, 822)
        assertEquals(822, keyboard.heightForRoom(300, 0))
        keyboard = keyboard.after(300, 0)
        assertEquals(822, keyboard.heightForRoom(100, 0))
        keyboard = keyboard.after(0, 0)
        assertEquals(0, keyboard.heightForRoom(0, 0))
    }

    @Test
    fun `both of Android's measures of the window decide the same near the short room`() {
        // A tablet on its side at large text: 852 px free above the keyboard (720 px is short), but
        // Android's first measure is shorter and leaves 660 px. Deciding from the real height, both
        // measures squeeze the dialog into their free space, so neither scrolls its lists back.
        assertEquals(660, formDialogMaxHeight(room = 660, keyboardRoom = 852, roomWithoutKeyboard = 1552, keyboardShown = true, shortRoom = 720))
        assertEquals(852, formDialogMaxHeight(room = 852, keyboardRoom = 852, roomWithoutKeyboard = 1552, keyboardShown = true, shortRoom = 720))
    }

    @Test
    fun `every alert dialog people type into scrolls its fields`() {
        // A short dialog (large text, a phone on its side) squeezes an AlertDialog's text. Text that
        // doesn't scroll loses its fields: "Who is the link for?" lost its search field and list.
        val root = File(System.getProperty("user.dir"), "src/main/java/za/org/congregationassistant")
        var dialogs = 0
        root.walkTopDown().filter { it.isFile && it.extension == "kt" }.forEach { file ->
            val code = file.readText()
            val starts = FORM_ALERT_DIALOG_CALL.findAll(code).map { it.range.first }.toList()
            dialogs += starts.size
            starts.forEachIndexed { index, start ->
                val end = starts.getOrElse(index + 1) { code.length }
                assertTrue(
                    "FormAlertDialog ${index + 1} in ${file.name} must put its fields in ScrollingDialogBody or TalkPickerBody.",
                    SCROLLING_BODY_CALL.containsMatchIn(code.substring(start, end)),
                )
            }
        }
        // The scan found the app's typing dialogs, so it is reading the real sources.
        assertTrue("Only $dialogs typing dialogs were found.", dialogs >= 4)
    }

    private companion object {
        /** A call, not the definition. */
        val FORM_ALERT_DIALOG_CALL = Regex("""(?<!fun )\bFormAlertDialog\(""")
        /** A talk's pickers have a long list, whose own scrolling takes the search along in a low window. */
        val SCROLLING_BODY_CALL = Regex("""(?<!fun )\b(ScrollingDialogBody|TalkPickerBody)\(""")
    }
}

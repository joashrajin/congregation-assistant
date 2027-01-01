package za.org.congregationassistant.data

import org.junit.Assert.assertEquals
import org.junit.Assert.assertFalse
import org.junit.Assert.assertThrows
import org.junit.Assert.assertTrue
import org.junit.Test

class JsonNestingTest {
    @Test
    fun `nesting up to the limit is accepted and one level more is refused`() {
        assertFalse(jsonNestsDeeperThan(nested(MAX_JSON_NESTING), MAX_JSON_NESTING))
        assertTrue(jsonNestsDeeperThan(nested(MAX_JSON_NESTING + 1), MAX_JSON_NESTING))
        assertTrue(jsonNestsDeeperThan("{\"a\":".repeat(MAX_JSON_NESTING + 1), MAX_JSON_NESTING))
        // Closed siblings do not add up: only what is open at once counts.
        assertFalse(jsonNestsDeeperThan("[" + "[[]],".repeat(10_000) + "[]]", 3))
    }

    @Test
    fun `brackets inside strings are not nesting`() {
        val brackets = "[{".repeat(200)
        assertFalse(jsonNestsDeeperThan("""{"text":"$brackets"}""", 1))
        assertFalse(jsonNestsDeeperThan("""{"text":'$brackets'}""", 1))
        assertFalse(jsonNestsDeeperThan("""{"text":"a \" $brackets","other":"\\"}""", 1))
        assertFalse(jsonNestsDeeperThan("""{"text":"it's $brackets"}""", 1))
    }

    @Test
    fun `text the parser reads as structure is counted even when it looks quoted`() {
        val deep = "[".repeat(200)
        // The string ends at the escaped backslash, so the brackets after it are real.
        assertTrue(jsonNestsDeeperThan("""["\\",$deep""", 100))
        // A quote in the middle of an unquoted word does not start a string.
        assertTrue(jsonNestsDeeperThan("{a\"b:$deep", 100))
        assertTrue(jsonNestsDeeperThan("{a'b=$deep", 100))
        // A quote inside a comment does not start a string either.
        assertTrue(jsonNestsDeeperThan("/* \" */$deep", 100))
        assertTrue(jsonNestsDeeperThan("// '\n$deep", 100))
        assertTrue(jsonNestsDeeperThan("# \"\r$deep", 100))
        // A slash-star-slash does not close its own comment; the quote after it is still inside.
        assertTrue(jsonNestsDeeperThan("/*/ \" */$deep", 100))
        // An object name is read as a value, so nesting there counts too.
        assertTrue(jsonNestsDeeperThan("{$deep", 100))
        // A byte-order mark before the first value is skipped, not read as a word.
        assertTrue(jsonNestsDeeperThan("\uFEFF$deep", 100))
    }

    @Test
    fun `comments and arrows are skipped the way the parser skips them`() {
        val brackets = "[".repeat(200)
        assertFalse(jsonNestsDeeperThan("{\"a\"=>\"$brackets\"}", 1))
        assertFalse(jsonNestsDeeperThan("{\"a\":>'$brackets'}", 1))
        assertFalse(jsonNestsDeeperThan("/* $brackets */ {\"a\":1} // $brackets\n# $brackets", 1))
    }

    @Test
    fun `unfinished text never fails the scan itself`() {
        for (raw in listOf("", "\"", "'abc\\", "/*", "/", "//", "#", "{\"a\":", "[1,", "\\", "abc")) {
            assertFalse(raw, jsonNestsDeeperThan(raw, MAX_JSON_NESTING))
        }
    }

    @Test
    fun `every decoder refuses deep nesting as an ordinary invalid response`() {
        val deepArray = "[".repeat(100_000)
        val deepObject = "{\"a\":".repeat(100_000)
        val decoders = listOf<(String) -> Any?>(
            { JsonCodec.schedule(it) },
            { JsonCodec.ownAssignments(it) },
            { JsonCodec.profile(it) },
            { JsonCodec.candidates(it) },
            { JsonCodec.publicTalkPeople(it) },
            { JsonCodec.publicTalkDetails(it) },
            { JsonCodec.publicTalkHospitalityResponse(it) },
            { JsonCodec.confirmedSuccess(it) },
            { JsonCodec.credentials("https://example.org/wp-json/clm-mobile/v1", it) },
        )
        for (raw in listOf(deepArray, deepObject, "{\"weeks\":$deepArray")) {
            for (decode in decoders) {
                val failure = assertThrows(IllegalArgumentException::class.java) {
                    error("Expected IllegalArgumentException, got ${decode(raw)}")
                }
                assertEquals(JSON_TOO_DEEP_MESSAGE, failure.message)
            }
            assertEquals("unknown_error" to null, JsonCodec.error(raw))
            assertThrows(IllegalArgumentException::class.java) { PairingPayloadParser.fromQr(raw) }
        }
    }

    @Test
    fun `a stack overflow inside the parser becomes an ordinary failure`() {
        fun overflow(): Int = overflow() + 1
        val failure = assertThrows(IllegalArgumentException::class.java) {
            parseShallowJson("{}") { overflow() }
        }
        assertEquals(JSON_TOO_DEEP_MESSAGE, failure.message)
    }

    private fun nested(levels: Int): String = "[".repeat(levels) + "]".repeat(levels)
}

package za.org.congregationassistant.data

/**
 * The deepest nesting of objects and arrays the app accepts in JSON it did not write itself.
 * The deepest real response nests about ten levels.
 */
internal const val MAX_JSON_NESTING = 64

internal const val JSON_TOO_DEEP_MESSAGE = "The server response was nested too deeply"

private const val LITERAL_END = "{}[]/\\:,=;# \t\u000C\r\n"

/**
 * Refuses JSON that nests objects and arrays more than [limit] levels deep, then parses it.
 *
 * Android's org.json parser calls itself once per nesting level. A body of 100,000 `[`
 * characters fits well inside the response size limit and overflows the stack. That is an
 * Error, not an Exception, so the app's failure handling does not catch it and the app
 * closes, again at every start. The check runs before the parser; catching the overflow as
 * well covers any text the check should ever count differently from the parser.
 */
internal inline fun <T> parseShallowJson(raw: String, limit: Int = MAX_JSON_NESTING, parse: (String) -> T): T {
    requireShallowJson(raw, limit)
    return try {
        parse(raw)
    } catch (_: StackOverflowError) {
        throw IllegalArgumentException(JSON_TOO_DEEP_MESSAGE)
    }
}

internal fun requireShallowJson(raw: String, limit: Int = MAX_JSON_NESTING) {
    require(!jsonNestsDeeperThan(raw, limit)) { JSON_TOO_DEEP_MESSAGE }
}

/**
 * Whether Android's JSONTokener would open more than [limit] objects and arrays at once
 * while reading [raw].
 *
 * JSONTokener is lenient, so counting brackets outside double-quoted strings is not enough:
 * text the scan took for a string could be structure to the parser. This scan therefore
 * splits [raw] into tokens exactly as JSONTokener does:
 *
 * - a string starts with `"` or `'` only where a token starts, and a backslash keeps the
 *   character after it;
 * - an unquoted word runs to the next structural character or line end, quotes included;
 * - block comments and `//` and `#` line comments are skipped between tokens;
 * - one `>` straight after `:` or `=` is skipped.
 *
 * Where the parser would stop with a syntax error the two may part, which is harmless: the
 * parser reads no further. The scan also reads text after the first value, which the
 * parser ignores, so it can only count more levels than the parser, never fewer.
 */
internal fun jsonNestsDeeperThan(raw: String, limit: Int): Boolean {
    val length = raw.length
    var pos = if (raw.startsWith('\uFEFF')) 1 else 0
    var depth = 0
    while (pos < length) {
        when (val token = raw[pos++]) {
            '{', '[' -> if (++depth > limit) return true
            '}', ']' -> if (depth > 0) depth--
            '"', '\'' -> {
                while (pos < length) {
                    val character = raw[pos++]
                    if (character == token) break
                    if (character == '\\') pos++
                }
            }
            '/' -> when (raw.getOrNull(pos)) {
                '*' -> {
                    val end = raw.indexOf("*/", pos + 1)
                    pos = if (end == -1) length else end + 2
                }
                '/' -> pos = afterLineEnd(raw, pos + 1)
                else -> Unit
            }
            '#' -> pos = afterLineEnd(raw, pos)
            ':', '=' -> if (raw.getOrNull(pos) == '>') pos++
            ' ', '\t', '\n', '\r', '\u000C', '\\', ',', ';' -> Unit
            else -> while (pos < length && raw[pos] !in LITERAL_END) pos++
        }
    }
    return false
}

private fun afterLineEnd(raw: String, from: Int): Int {
    for (index in from until raw.length) {
        if (raw[index] == '\r' || raw[index] == '\n') return index + 1
    }
    return raw.length
}

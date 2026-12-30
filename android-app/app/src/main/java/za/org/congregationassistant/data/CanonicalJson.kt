package za.org.congregationassistant.data

import java.security.MessageDigest
import java.util.Base64

/** Protocol JSON and request canonicalization without locale-sensitive output. */
object CanonicalJson {
    fun encode(value: Any?): String = when (value) {
        null -> "null"
        is String -> quote(value)
        is Boolean, is Byte, is Short, is Int, is Long -> value.toString()
        is Float -> finiteNumber(value.toDouble())
        is Double -> finiteNumber(value)
        is Map<*, *> -> value.entries
            .map { entry ->
                val key = entry.key as? String ?: error("JSON object keys must be strings")
                key to entry.value
            }
            .sortedBy { it.first }
            .joinToString(prefix = "{", postfix = "}", separator = ",") { (key, item) ->
                "${quote(key)}:${encode(item)}"
            }
        is Iterable<*> -> value.joinToString(prefix = "[", postfix = "]", separator = ",") { encode(it) }
        is Array<*> -> value.joinToString(prefix = "[", postfix = "]", separator = ",") { encode(it) }
        else -> error("Unsupported JSON value: ${value::class.java.simpleName}")
    }

    fun request(
        method: String,
        route: String,
        query: Map<String, Any?>,
        body: ByteArray,
        timestamp: String,
        nonce: String,
        token: String,
    ): ByteArray = listOf(
        "CLM-MOBILE-V1",
        method.uppercase(),
        route,
        encode(query),
        sha256Hex(body),
        timestamp,
        nonce,
        sha256Hex(token.toByteArray(Charsets.UTF_8)),
    ).joinToString("\n").toByteArray(Charsets.UTF_8)

    fun sha256Hex(bytes: ByteArray): String = lowercaseHex(MessageDigest.getInstance("SHA-256").digest(bytes))

    /** Lowercase hex, the same as "%02x" per byte, without a format call per byte. */
    fun lowercaseHex(bytes: ByteArray): String {
        val out = CharArray(bytes.size * 2)
        bytes.forEachIndexed { index, byte ->
            val value = byte.toInt() and 0xff
            out[index * 2] = HEX_DIGITS[value ushr 4]
            out[index * 2 + 1] = HEX_DIGITS[value and 0x0f]
        }
        return String(out)
    }

    private val HEX_DIGITS = "0123456789abcdef".toCharArray()

    fun base64Url(bytes: ByteArray): String = Base64.getUrlEncoder().withoutPadding().encodeToString(bytes)

    private fun finiteNumber(value: Double): String {
        require(value.isFinite()) { "JSON numbers must be finite" }
        return value.toString()
    }

    private fun quote(value: String): String = buildString(value.length + 2) {
        append('"')
        value.forEach { character ->
            when (character) {
                '"' -> append("\\\"")
                '\\' -> append("\\\\")
                '\b' -> append("\\b")
                '\u000C' -> append("\\f")
                '\n' -> append("\\n")
                '\r' -> append("\\r")
                '\t' -> append("\\t")
                else -> if (character.code < 0x20) {
                    append("\\u%04x".format(character.code))
                } else {
                    append(character)
                }
            }
        }
        append('"')
    }
}

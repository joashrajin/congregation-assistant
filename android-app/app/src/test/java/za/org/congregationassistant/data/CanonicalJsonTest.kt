package za.org.congregationassistant.data

import org.junit.Assert.assertEquals
import org.junit.Test

class CanonicalJsonTest {
    @Test
    fun `request matches the WordPress protocol ordering`() {
        val body = "{\"example\":true}".toByteArray()
        val actual = CanonicalJson.request(
            method = "get",
            route = "/clm-mobile/v1/schedule",
            query = mapOf(
                "z" to "last",
                "a" to mapOf("y" to "2", "x" to "1"),
            ),
            body = body,
            timestamp = "1893456000",
            nonce = "example_nonce_1234567890",
            token = "example_access_token",
        ).toString(Charsets.UTF_8)

        val expected = listOf(
            "CLM-MOBILE-V1",
            "GET",
            "/clm-mobile/v1/schedule",
            "{\"a\":{\"x\":\"1\",\"y\":\"2\"},\"z\":\"last\"}",
            CanonicalJson.sha256Hex(body),
            "1893456000",
            "example_nonce_1234567890",
            CanonicalJson.sha256Hex("example_access_token".toByteArray()),
        ).joinToString("\n")

        assertEquals(expected, actual)
    }

    @Test
    fun `json keeps unicode and slashes while escaping control characters`() {
        assertEquals(
            "{\"a\":\"München/東京\",\"b\":\"line\\nnext\"}",
            CanonicalJson.encode(mapOf("b" to "line\nnext", "a" to "München/東京")),
        )
    }

    @Test
    fun `lists keep their original order`() {
        assertEquals("{\"items\":[\"second\",\"first\"]}", CanonicalJson.encode(mapOf("items" to listOf("second", "first"))))
    }

    @Test
    fun `empty query encodes as an empty object matching the server`() {
        assertEquals("{}", CanonicalJson.encode(emptyMap<String, Any?>()))
    }

    @Test
    fun `request with no query params keeps the query line as an object`() {
        val actual = CanonicalJson.request(
            method = "put",
            route = "/clm-mobile/v1/assignment-slots",
            query = emptyMap(),
            body = "{\"participantId\":\"participant-1\"}".toByteArray(),
            timestamp = "1893456000",
            nonce = "example_nonce_1234567890",
            token = "example_access_token",
        ).toString(Charsets.UTF_8)

        assertEquals("{}", actual.split("\n")[3])
    }
}

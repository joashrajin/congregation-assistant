package za.org.congregationassistant.data

import org.junit.Assert.assertEquals
import org.junit.Assert.assertThrows
import org.junit.Test

class PairingServerValidationTest {
    @Test
    fun `normalizes a valid WordPress mobile endpoint`() {
        assertEquals(
            "https://example.org/wp-json/clm-mobile/v1",
            PairingPayloadParser.validateServer(" HTTPS://Example.ORG/wp-json/clm-mobile/v1/ "),
        )
        assertEquals(
            "https://[2001:db8::1]/wp-json/clm-mobile/v1",
            PairingPayloadParser.validateServer(
                "https://[2001:DB8::1]/wp-json/clm-mobile/v1",
            ),
        )
    }

    @Test
    fun `rejects cleartext credentials queries and unrelated endpoints`() {
        listOf(
            "http://example.org/wp-json/clm-mobile/v1",
            "https://user@example.org/wp-json/clm-mobile/v1",
            "https://example.org/wp-json/clm-mobile/v1?token=secret",
            "https://example.org/other/../wp-json/clm-mobile/v1",
            "https://example.org/wp-json%2fclm-mobile/v1",
            "https://example.org/wp-json/clm/v1",
        ).forEach { value ->
            assertThrows(IllegalArgumentException::class.java) {
                PairingPayloadParser.validateServer(value)
            }
        }
    }
}

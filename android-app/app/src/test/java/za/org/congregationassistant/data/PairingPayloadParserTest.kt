package za.org.congregationassistant.data

import org.junit.Assert.assertEquals
import org.junit.Assert.assertNull
import org.junit.Assert.assertThrows
import org.junit.Test

class PairingPayloadParserTest {
    @Test
    fun `version two qr preserves its authoritative pairing mode`() {
        for (mode in DeviceMode.entries) {
            val details = PairingPayloadParser.fromQr(
                """
                {
                  "version":2,
                  "server":"$SERVER",
                  "pairingCode":"$PAIRING_CODE",
                  "mode":"${mode.wireValue}",
                  "clientType":"android"
                }
                """.trimIndent(),
            )

            assertEquals(mode, details.mode)
            assertEquals(2, details.contractVersion)
            assertEquals(SERVER, details.server)
            assertEquals(PAIRING_CODE, details.pairingCode)
        }
    }

    @Test
    fun `web incomplete and ambiguous qr payloads are rejected by Android`() {
        assertThrows(IllegalArgumentException::class.java) {
            PairingPayloadParser.fromQr(
                """
                {
                  "version":2,
                  "server":"$SERVER",
                  "pairingCode":"$PAIRING_CODE",
                  "mode":"participant"
                }
                """.trimIndent(),
            )
        }
        assertThrows(IllegalArgumentException::class.java) {
            PairingPayloadParser.fromQr(
                """
                {
                  "version":2,
                  "server":"$SERVER",
                  "pairingCode":"$PAIRING_CODE",
                  "mode":"participant",
                  "clientType":"web"
                }
                """.trimIndent(),
            )
        }
        assertThrows(IllegalArgumentException::class.java) {
            PairingPayloadParser.fromQr(
                """
                {
                  "version":"2",
                  "server":"$SERVER",
                  "pairingCode":"$PAIRING_CODE",
                  "mode":"participant",
                  "clientType":"android"
                }
                """.trimIndent(),
            )
        }
        assertThrows(IllegalArgumentException::class.java) {
            PairingPayloadParser.fromQr(
                """
                {
                  "version":2,
                  "server":"$SERVER",
                  "pairingCode":"$PAIRING_CODE",
                  "mode":"participant",
                  "clientType":null
                }
                """.trimIndent(),
            )
        }
        assertThrows(IllegalArgumentException::class.java) {
            PairingPayloadParser.fromQr(
                """
                {
                  "version":2,
                  "server":"$SERVER",
                  "pairingCode":"$PAIRING_CODE",
                  "mode":"participant",
                  "unexpected":"value"
                }
                """.trimIndent(),
            )
        }
    }

    @Test
    fun `manual entry requires and preserves the selected mode`() {
        val details = PairingPayloadParser.fromManual(
            server = SERVER,
            pairingCode = PAIRING_CODE,
            mode = DeviceMode.ADMIN,
        )

        assertEquals(DeviceMode.ADMIN, details.mode)
        assertEquals(2, details.contractVersion)
    }

    @Test
    fun `legacy or mode-less qr cannot fall back to a participant key policy`() {
        assertThrows(IllegalArgumentException::class.java) {
            PairingPayloadParser.fromQr(
                """{"version":1,"server":"$SERVER","pairingCode":"$PAIRING_CODE"}""",
            )
        }
        assertThrows(IllegalArgumentException::class.java) {
            PairingPayloadParser.fromQr(
                """{"version":2,"server":"$SERVER","pairingCode":"$PAIRING_CODE"}""",
            )
        }
        assertThrows(IllegalArgumentException::class.java) {
            PairingPayloadParser.fromQr(
                """{"version":2,"server":"$SERVER","pairingCode":"$PAIRING_CODE","mode":"owner"}""",
            )
        }
    }

    @Test
    fun `the website shown for checking is the host the app will really contact`() {
        assertEquals("example.org", PairingPayloadParser.siteOf(SERVER))
        assertEquals("example.org", PairingPayloadParser.siteOf("HTTPS://Example.ORG:443/wp-json/clm-mobile/v1/"))
        assertEquals("example.org:8443", PairingPayloadParser.siteOf("https://example.org:8443/wp-json/clm-mobile/v1"))
        // A lookalike is shown whole, not shortened to the part that looks familiar.
        assertEquals(
            "example.org.sign-in.example.net",
            PairingPayloadParser.siteOf("https://example.org.sign-in.example.net/wp-json/clm-mobile/v1"),
        )
        // An international name shows in its plain-letter form, where lookalike letters cannot hide.
        assertEquals(
            "xn--exmple-cua.org",
            PairingPayloadParser.siteOf("https://xn--exmple-cua.org/wp-json/clm-mobile/v1"),
        )
        // The same name written with the special letter itself is refused outright.
        assertNull(PairingPayloadParser.siteOf("https://ex\u00e4mple.org/wp-json/clm-mobile/v1"))
        assertEquals("[2001:db8::1]", PairingPayloadParser.siteOf("https://[2001:db8::1]/wp-json/clm-mobile/v1"))
        // Nothing is shown for an address the app would refuse.
        assertNull(PairingPayloadParser.siteOf("https://user@example.org/wp-json/clm-mobile/v1"))
        assertNull(PairingPayloadParser.siteOf("http://example.org/wp-json/clm-mobile/v1"))
        assertNull(PairingPayloadParser.siteOf("https://example.org/"))
        assertNull(PairingPayloadParser.siteOf(""))
    }

    @Test
    fun `connect links accept case-insensitive app scheme and host and reject path traversal`() {
        val details = PairingPayloadParser.fromConnectLink(
            "CONGREGATION-ASSISTANT://CONNECT?server=https%3A%2F%2Fexample.org%2Fwp-json%2Fclm-mobile%2Fv1&code=$PAIRING_CODE",
        )
        assertEquals(DeviceMode.PARTICIPANT, details.mode)
        assertEquals(SERVER, details.server)
        assertEquals(PAIRING_CODE, details.pairingCode)

        assertThrows(IllegalArgumentException::class.java) {
            PairingPayloadParser.fromConnectLink(
                "https://example.org/a/../clm/connect/#c=$PAIRING_CODE&r=%2Fwp-json%2Fclm-mobile%2Fv1",
            )
        }
    }

    @Test
    fun `an administrator's connect link pairs in the mode a typed administrator code does`() {
        val appLink = PairingPayloadParser.fromConnectLink(
            "congregation-assistant://connect?server=https%3A%2F%2Fexample.org%2Fwp-json%2Fclm-mobile%2Fv1&code=$PAIRING_CODE&mode=admin",
        )
        val pageLink = PairingPayloadParser.fromConnectLink(
            "https://example.org/clm/connect/#c=$PAIRING_CODE&r=%2Fwp-json%2Fclm-mobile%2Fv1&m=a",
        )
        val typed = PairingPayloadParser.fromManual(server = SERVER, pairingCode = PAIRING_CODE, mode = DeviceMode.ADMIN)

        assertEquals(typed, appLink)
        assertEquals(typed, pageLink)
        // Without the mark, as every link before plugin 0.1.230, it stays a participant's.
        assertEquals(
            DeviceMode.PARTICIPANT,
            PairingPayloadParser.fromConnectLink("https://example.org/clm/connect/#c=$PAIRING_CODE&r=%2Fwp-json%2Fclm-mobile%2Fv1").mode,
        )
        // Each form has its own mark; the other's is a changed link.
        assertThrows(IllegalArgumentException::class.java) {
            PairingPayloadParser.fromConnectLink("https://example.org/clm/connect/#c=$PAIRING_CODE&r=%2Fwp-json%2Fclm-mobile%2Fv1&mode=admin")
        }
        assertThrows(IllegalArgumentException::class.java) {
            PairingPayloadParser.fromConnectLink(
                "congregation-assistant://connect?server=https%3A%2F%2Fexample.org%2Fwp-json%2Fclm-mobile%2Fv1&code=$PAIRING_CODE&m=a",
            )
        }
    }

    private companion object {
        const val SERVER = "https://example.org/wp-json/clm-mobile/v1"
        const val PAIRING_CODE = "AAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAA"
    }
}

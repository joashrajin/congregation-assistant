package za.org.congregationassistant.data

import org.junit.Assert.assertEquals
import org.junit.Assert.assertFalse
import org.junit.Assert.assertNull
import org.junit.Assert.assertThrows
import org.junit.Assert.assertTrue
import org.junit.Test

class TerritoryRequestCardsCodecTest {
    @Test
    fun `request list parses free, checked-out, and pending cards`() {
        val listed = JsonCodec.territoryRequestList(
            envelope(
                """
                [{
                  "territoryId": "territory-1",
                  "territoryNumber": 1,
                  "territoryLocality": "North",
                  "groupId": 7,
                  "holder": null,
                  "requestPending": false
                }, {
                  "territoryId": "territory-2",
                  "territoryNumber": 2,
                  "territoryLocality": null,
                  "groupId": 7,
                  "holder": {"type": "overseer", "name": "Brother Smith", "since": "2030-08-03", "isYou": false},
                  "requestPending": false
                }, {
                  "territoryId": "territory-3",
                  "territoryNumber": 3,
                  "territoryLocality": "  ",
                  "groupId": 7,
                  "holder": {"type": "circuit_overseer", "name": null, "since": "2030-08-05", "isYou": false},
                  "requestPending": false
                }, {
                  "territoryId": "territory-4",
                  "territoryNumber": 4,
                  "territoryLocality": "East",
                  "territoryType": "business",
                  "groupId": 7,
                  "holder": null,
                  "requestPending": true
                }]
                """,
            ),
        )

        assertEquals(4, listed.cards.size)
        assertNull(listed.cards[0].holder)
        assertEquals("North", listed.cards[0].locality)
        assertNull(listed.cards[1].locality)
        assertEquals(
            TerritoryCardHolder(type = "overseer", name = "Brother Smith", since = "2030-08-03", isYou = false),
            listed.cards[1].holder,
        )
        assertNull("A blank locality is treated as absent.", listed.cards[2].locality)
        assertNull(listed.cards[2].holder?.name)
        assertTrue(listed.cards[3].requestPending)
        assertEquals("business", listed.cards[3].territoryType)
        assertEquals("An older plugin sends no type.", "house_to_house", listed.cards[0].territoryType)
        assertFalse(listed.cards[0].requestPending)
    }

    @Test
    fun `a holder without a usable date still parses`() {
        val listed = JsonCodec.territoryRequestList(
            envelope(
                """
                [{
                  "territoryId": "territory-1",
                  "territoryNumber": 1,
                  "territoryLocality": "North",
                  "groupId": 7,
                  "holder": {"type": "overseer", "name": "Brother Smith", "since": null, "isYou": false},
                  "requestPending": false
                }]
                """,
            ),
        )

        assertNull(listed.cards.single().holder?.since)
    }

    @Test
    fun `an older server without cards still parses`() {
        val listed = JsonCodec.territoryRequestList("""{"groups": [], "requests": []}""")
        assertEquals(emptyList<RequestableTerritoryCard>(), listed.cards)
    }

    @Test
    fun `malformed cards are rejected`() {
        val card = """
            "territoryId": "territory-1", "territoryNumber": 1, "territoryLocality": "North",
            "groupId": 7, "requestPending": false
        """
        listOf(
            """[{$card, "holder": {"type": "visitor", "name": "X", "since": "2030-08-03", "isYou": false}}]""",
            """[{$card, "holder": {"type": "overseer", "name": "X", "since": "03/08/2030", "isYou": false}}]""",
            """[{$card, "holder": {"type": "overseer", "name": "X", "since": "2030-08-03"}}]""",
            """[{$card, "holder": "Brother Smith"}]""",
            """[{$card, "holder": null}, {$card, "holder": null}]""",
            """[{"territoryId": "territory-1", "territoryNumber": 1, "groupId": 7, "holder": null}]""",
        ).forEach { cards ->
            assertThrows(cards, IllegalArgumentException::class.java) {
                JsonCodec.territoryRequestList(envelope(cards))
            }
        }
    }

    private fun envelope(cards: String): String =
        """{"groups": [{"id": 7, "label": "Group 7"}], "requests": [], "cards": ${cards.trimIndent()}}"""
}

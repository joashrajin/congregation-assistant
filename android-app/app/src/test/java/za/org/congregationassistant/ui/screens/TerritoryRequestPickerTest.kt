package za.org.congregationassistant.ui.screens

import org.junit.Assert.assertEquals
import org.junit.Assert.assertFalse
import org.junit.Assert.assertTrue
import org.junit.Test
import za.org.congregationassistant.data.RequestableTerritoryCard
import za.org.congregationassistant.data.TerritoryCardHolder

class TerritoryRequestPickerTest {
    @Test
    fun `only free cards without a pending request can be chosen`() {
        assertTrue(isRequestable(card()))
        assertFalse(isRequestable(card(holder = holder("overseer", "Brother Smith"))))
        assertFalse(isRequestable(card(requestPending = true)))
    }

    @Test
    fun `status names who holds a checked-out card and since when`() {
        assertEquals("Available", requestableCardStatus(card()))
        assertEquals("Already requested for this group", requestableCardStatus(card(requestPending = true)))
        assertEquals(
            "With Brother Smith since 3 Aug 2030",
            requestableCardStatus(card(holder = holder("overseer", "Brother Smith"))),
        )
        assertEquals(
            "With you since 3 Aug 2030",
            requestableCardStatus(card(holder = holder("overseer", "Me", isYou = true))),
        )
        assertEquals(
            "With Brother Jones (circuit overseer) since 3 Aug 2030",
            requestableCardStatus(card(holder = holder("circuit_overseer", "Brother Jones"))),
        )
        assertEquals(
            "With the circuit overseer since 3 Aug 2030",
            requestableCardStatus(card(holder = holder("circuit_overseer", null))),
        )
        assertEquals(
            "With Group 7 since 3 Aug 2030",
            requestableCardStatus(card(holder = holder("group", "Group 7"))),
        )
        assertEquals(
            "With another overseer since 3 Aug 2030",
            requestableCardStatus(card(holder = holder("overseer", null))),
        )
        assertEquals(
            "With Brother Smith",
            requestableCardStatus(card(holder = holder("overseer", "Brother Smith").copy(since = null))),
        )
    }

    @Test
    fun `titles include the locality when there is one`() {
        assertEquals("Territory 14 · North", requestableCardTitle(card()))
        assertEquals("Territory 14", requestableCardTitle(card(locality = null)))
    }

    private fun card(
        locality: String? = "North",
        holder: TerritoryCardHolder? = null,
        requestPending: Boolean = false,
    ) = RequestableTerritoryCard(
        territoryId = "territory-14",
        number = 14,
        locality = locality,
        groupId = 7,
        holder = holder,
        requestPending = requestPending,
    )

    private fun holder(type: String, name: String?, isYou: Boolean = false) =
        TerritoryCardHolder(type = type, name = name, since = "2030-08-03", isYou = isYou)
}

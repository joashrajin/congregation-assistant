package za.org.congregationassistant.ui.screens

import androidx.compose.ui.geometry.Offset
import androidx.compose.ui.unit.IntSize
import org.junit.Assert.assertEquals
import org.junit.Assert.assertFalse
import org.junit.Assert.assertTrue
import org.junit.Test
import za.org.congregationassistant.data.MAX_TERRITORY_MAP_CARD_BYTES
import za.org.congregationassistant.data.TerritoryCardSummary
import za.org.congregationassistant.data.TerritoryMapCardReference
import za.org.congregationassistant.data.TerritoryRequest

class TerritoriesScreenPolicyTest {
    @Test
    fun blankLocalityUsesAnExplicitReadableFallback() {
        assertEquals("Locality not provided", territoryLocalityLabel(""))
        assertEquals("Locality not provided", territoryLocalityLabel("   "))
        assertEquals("Riverside", territoryLocalityLabel("Riverside"))
    }

    @Test
    fun allocationPurposesHavePlainLanguageLabels() {
        assertEquals("Field Service", territoryPurposeLabel("field_service"))
        assertEquals("Convention Campaign", territoryPurposeLabel("convention_campaign"))
        assertEquals("Memorial Campaign", territoryPurposeLabel("memorial_campaign"))
    }

    @Test
    fun onlyACardThatIsNotHouseToHouseSaysItsType() {
        assertEquals("House-to-house", territoryTypeLabel("house_to_house"))
        assertEquals(null, specialTerritoryTypeLabel("house_to_house"))
        assertEquals("Business", specialTerritoryTypeLabel("business"))
        assertEquals("Letter writing", specialTerritoryTypeLabel("letter_writing"))
        assertEquals("Phone calls", specialTerritoryTypeLabel("phone_calls"))
        assertEquals("Territory 3", withTerritoryType("Territory 3", "house_to_house"))
        assertEquals("Territory 3 · Business", withTerritoryType("Territory 3", "business"))
    }

    @Test
    fun theTypesInUseKeepTheirOrderAndAnUnknownOneComesLast() {
        val cards = listOf("phone_calls", "letter_writing", "house_to_house", "house_to_house").mapIndexed { index, type ->
            TerritoryCardSummary(
                territoryId = "terr-$index",
                number = index + 1,
                locality = "",
                allocationType = "unassigned",
                allocationPurpose = "field_service",
                responsibleLabel = "Unassigned",
                assignedDate = null,
                estimatedCompletionDate = null,
                hasPreview = false,
                territoryType = type,
            )
        }

        assertEquals(listOf("house_to_house" to 2, "letter_writing" to 1, "phone_calls" to 1), territoryTypesInUse(cards))
        assertEquals(emptyList<Pair<String, Int>>(), territoryTypesInUse(emptyList()))
    }

    @Test
    fun mapZoomAndPanningRemainBounded() {
        assertEquals(4f, territoryZoomScale(4f, 2f))
        assertEquals(1f, territoryZoomScale(1f, 0.1f))
        assertEquals(135, territoryZoomPercent(territoryZoomScale(1f, 1.35f)))
        assertEquals(
            Offset(500f, -250f),
            constrainTerritoryPan(
                offset = Offset(9_000f, -9_000f),
                scale = 2f,
                viewportSize = IntSize(1_000, 500),
            ),
        )
        assertEquals(
            Offset.Zero,
            constrainTerritoryPan(Offset(100f, 100f), 1f, IntSize(1_000, 500)),
        )
        assertEquals(
            Offset.Zero,
            constrainTerritoryPan(Offset(100f, 100f), 2f, IntSize.Zero),
        )
    }

    @Test
    fun mapMetadataRejectsMismatchedAndExcessiveImagesBeforeDecoding() {
        val reference = TerritoryMapCardReference(
            revision = "a".repeat(64),
            byteSize = 1_024,
            width = 1_600,
            height = 800,
            capturedAt = "2030-01-02 10:30:00",
        )

        assertTrue(territoryJpegMetadataIsSafe(reference, 1_024))
        assertFalse(territoryJpegMetadataIsSafe(reference, 1_023))
        assertFalse(
            territoryJpegMetadataIsSafe(
                reference.copy(byteSize = MAX_TERRITORY_MAP_CARD_BYTES + 1),
                MAX_TERRITORY_MAP_CARD_BYTES + 1,
            ),
        )
        assertFalse(
            territoryJpegMetadataIsSafe(
                reference.copy(width = 10_000, height = 10_000),
                1_024,
            ),
        )
    }

    @Test
    fun jpegShapeCheckRejectsTruncationAndWrongSignatures() {
        assertTrue(
            looksLikeJpeg(
                byteArrayOf(0xff.toByte(), 0xd8.toByte(), 0xff.toByte(), 0xd9.toByte()),
            ),
        )
        assertFalse(looksLikeJpeg(byteArrayOf(0xff.toByte(), 0xd8.toByte(), 0xd9.toByte())))
        assertFalse(looksLikeJpeg(byteArrayOf(0x00, 0xd8.toByte(), 0xff.toByte(), 0xd9.toByte())))
    }

    @Test
    fun personalTerritoryRequestsSeparateOpenAndDecidedItemsWithoutDuplicating() {
        val openWithNote = TerritoryRequest(
            id = "req-open",
            territoryId = null,
            territoryNumber = null,
            territoryLocality = null,
            groupId = 2,
            status = "open",
            note = "  Near home  ",
            createdAt = "2030-01-10 08:00:00",
            updatedAt = "2030-01-10 08:00:00",
            resolvedAt = null,
        )
        val approved = TerritoryRequest(
            id = "req-approved",
            territoryId = "terr-12",
            territoryNumber = 12,
            territoryLocality = "Riverside",
            groupId = 2,
            status = "approved",
            note = null,
            createdAt = "2030-01-01 08:00:00",
            updatedAt = "2030-01-02 08:00:00",
            resolvedAt = "2030-01-02 08:00:00",
        )
        val declined = approved.copy(id = "req-declined", territoryNumber = null, status = "declined", note = "Try next month")
        val all = listOf(openWithNote, approved, declined)

        val open = personalTerritoryOpenRequests(all)
        val decided = personalTerritoryDecidedRequests(all)

        assertEquals(listOf(openWithNote), open)
        assertEquals(listOf(approved, declined), decided)
        assertEquals("Any free card: Pending — Near home", personalTerritoryPendingDetails(open))
        assertEquals("Territory 12: Approved", personalTerritoryRequestLine(approved))
        assertEquals("Any free card: Declined — Try next month", personalTerritoryRequestLine(declined))
    }
}

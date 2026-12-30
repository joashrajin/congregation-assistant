package za.org.congregationassistant.ui.screens

import org.junit.Assert.assertEquals
import org.junit.Assert.assertFalse
import org.junit.Assert.assertNull
import org.junit.Assert.assertTrue
import org.junit.Test
import za.org.congregationassistant.loadErrorBanner
import za.org.congregationassistant.savedCopyMessage
import za.org.congregationassistant.ui.AppUiState
import za.org.congregationassistant.ui.TerritoryDetailUiState
import za.org.congregationassistant.ui.scheduleRevisionTime

class StorageSettingsTest {
    private val size = { bytes: Long -> "${bytes / 1000} kB" }

    @Test
    fun disablingOfflineCopyConfirmsOnlyWhenASavedCopyExists() {
        assertTrue(shouldConfirmDisableOfflineCopy(keep = false, savedCopyBytes = 48_000))
        assertFalse(shouldConfirmDisableOfflineCopy(keep = false, savedCopyBytes = 0))
        assertFalse(shouldConfirmDisableOfflineCopy(keep = true, savedCopyBytes = 48_000))
        assertFalse(shouldConfirmDisableOfflineCopy(keep = true, savedCopyBytes = 0))
        assertEquals(
            "Turning off offline copy erases your saved copy (48 kB) from this phone. " +
                "Getting it back needs a network connection.",
            disableOfflineCopyMessage(48_000, size),
        )
    }

    @Test
    fun theStorageCardSaysWhatIsSavedAndHowMuch() {
        assertEquals("No saved copy yet", savedCopySummary(0, size))
        assertEquals("Saved copy: 84 kB", savedCopySummary(84_000, size))
        assertEquals("No downloaded maps", downloadedMapsSummary(0, 0, size))
        // Before the first load counts them, maps on the phone still show by size.
        assertEquals("Downloaded maps: 900 kB", downloadedMapsSummary(0, 900_000, size))
        assertEquals("1 downloaded map, 700 kB", downloadedMapsSummary(1, 700_000, size))
        assertEquals("3 downloaded maps, 2100 kB", downloadedMapsSummary(3, 2_100_000, size))
    }

    @Test
    fun theSavedCopyNoteShowsOnlyTheSaveTime() {
        val savedAt = "2026-10-16 08:00:00"
        assertEquals(scheduleRevisionTime(savedAt), savedCopyMessage(savedAt))
    }

    @Test
    fun offlineTheBannerSaysSoAboveASavedCopyToo() {
        val savedAt = "2026-10-16 08:00:00"
        val offline = "Could not reach the congregation server. Check your internet connection and try again."
        // The saved copy's note gives only when it was saved, so the banner says the phone is offline.
        val showingSavedCopies = AppUiState(
            offlineMessage = offline,
            savedScheduleAt = savedAt,
            savedOverviewAt = savedAt,
        )
        assertEquals(offline, loadErrorBanner(showingSavedCopies))
        // A screen without a saved copy says why too.
        assertEquals(offline, loadErrorBanner(AppUiState(offlineMessage = offline)))
        // An error from an action, or a refusal from the server, takes its place.
        val refused = "Refresh the schedule before making this change."
        assertEquals(refused, loadErrorBanner(showingSavedCopies.copy(error = refused)))
        // Online, with nothing wrong, there is no banner.
        assertNull(loadErrorBanner(AppUiState(savedScheduleAt = savedAt)))
    }

    @Test
    fun aSavedTerritoryCardsOfflineMessageGoesWithTheCard() {
        val offline = "Could not reach the congregation server. Check your internet connection and try again."
        val savedCard = TerritoryDetailUiState(
            territoryId = "territory-1",
            loading = false,
            offlineSavedAt = "2026-10-16 08:00:00",
            offlineMessage = offline,
        )
        assertEquals(offline, loadErrorBanner(AppUiState(territoryDetail = savedCard)))
        // A card that loaded fresh, or no card at all, leaves no stale banner behind.
        assertNull(loadErrorBanner(AppUiState(territoryDetail = TerritoryDetailUiState(territoryId = "territory-2"))))
        assertNull(loadErrorBanner(AppUiState()))
    }
}

package za.org.congregationassistant.ui

import org.junit.Assert.assertFalse
import org.junit.Assert.assertTrue
import org.junit.Test
import za.org.congregationassistant.data.DeviceMode
import za.org.congregationassistant.data.OwnAssignments
import za.org.congregationassistant.data.SelfService

/** Away dates and "can't do this part" notices show only where WordPress offers them. */
class AwayDatesAccessTest {
    private val selfService = SelfService(
        today = "2030-01-07",
        awayDates = true,
        noticeMinDays = 3,
        reasonMaxLength = 200,
        noticeTargets = emptyMap(),
        notices = emptyList(),
    )

    private fun state(selfService: SelfService?, scopes: List<String> = listOf(ASSIGNMENTS_SELF_SCOPE)) = AppUiState(
        session = AppSession(deviceId = "phone-1", mode = DeviceMode.PARTICIPANT, scopes = scopes),
        ownAssignments = OwnAssignments(
            from = "2030-01-01",
            to = "2030-03-31",
            assignments = emptyList(),
            supportAssignments = emptyList(),
            serviceAssignments = emptyList(),
            publicTalkAssignments = emptyList(),
            selfService = selfService,
        ),
    )

    @Test
    fun bothFeaturesNeedThePluginToOfferThemAndTheOwnAssignmentsScope() {
        assertTrue(state(selfService).canUseAwayDates())
        // An older plugin sends no selfService.
        assertFalse(state(null).canUseAwayDates())
        // The plugin turned them off: neither away dates nor notices are offered.
        assertFalse(state(selfService.copy(awayDates = false)).canUseAwayDates())
        // A phone without its own assignments (an administrator-only pairing) has neither.
        assertFalse(state(selfService, scopes = listOf("schedule:read")).canUseAwayDates())
        assertFalse(AppUiState().canUseAwayDates())
    }
}

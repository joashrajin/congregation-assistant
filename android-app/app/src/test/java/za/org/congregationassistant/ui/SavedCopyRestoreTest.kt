package za.org.congregationassistant.ui

import org.junit.Assert.assertEquals
import org.junit.Assert.assertNull
import org.junit.Assert.assertSame
import org.junit.Test
import za.org.congregationassistant.data.DeviceMode
import za.org.congregationassistant.data.DeviceProfile
import za.org.congregationassistant.data.OwnAssignments
import za.org.congregationassistant.data.ParticipantIdentity
import za.org.congregationassistant.data.Schedule
import za.org.congregationassistant.MORE_OFFLINE_MESSAGE
import za.org.congregationassistant.moreSavedCopyMessage
import za.org.congregationassistant.savedCopyTime

class SavedCopyRestoreTest {
    private val cachedSchedule = Schedule("2026-10-12", "2026-11-08", emptyList(), emptyList(), emptyList())
    private val freshSchedule = cachedSchedule.copy(from = "2026-10-19")
    private val cachedAssignments = OwnAssignments("2026-10-12", "2026-11-08", emptyList(), emptyList(), emptyList(), emptyList())
    private val both = listOf(SCHEDULE_READ_SCOPE, ASSIGNMENTS_SELF_SCOPE)
    private val schedule = cachedSchedule to "2026-10-15 07:00:00"
    private val assignments = cachedAssignments to "2026-10-14 07:00:00"

    @Test
    fun `on a cold start both saved copies are shown, each with its own time`() {
        val plan = requireNotNull(planSavedCopyRestore(AppUiState(), both, schedule, assignments))
        assertSame(cachedSchedule, plan.schedule)
        assertEquals("2026-10-15 07:00:00", plan.scheduleSavedAt)
        assertSame(cachedAssignments, plan.assignments)
        assertEquals("2026-10-14 07:00:00", plan.overviewSavedAt)
        assertSame(cachedSchedule, plan.context)
    }

    @Test
    fun `a kind a load already filled is left alone, the other still restores against it`() {
        val plan = requireNotNull(planSavedCopyRestore(AppUiState(schedule = freshSchedule), both, schedule, assignments))
        assertNull(plan.schedule)
        assertNull(plan.scheduleSavedAt)
        assertSame(cachedAssignments, plan.assignments)
        assertSame(freshSchedule, plan.context)
        // Both filled: nothing to restore.
        assertNull(planSavedCopyRestore(AppUiState(schedule = freshSchedule, ownAssignments = cachedAssignments), both, schedule, assignments))
    }

    @Test
    fun `a profile that narrowed the scopes keeps a withdrawn schedule off the screen`() {
        // A load finished first and found the schedule no longer granted (state.schedule stays null).
        val narrowed = AppUiState(profile = profile(listOf(ASSIGNMENTS_SELF_SCOPE)))
        val plan = requireNotNull(planSavedCopyRestore(narrowed, both, schedule, assignments))
        assertNull(plan.schedule)
        assertSame(cachedAssignments, plan.assignments)
        assertNull(planSavedCopyRestore(AppUiState(profile = profile(emptyList())), both, schedule, assignments))
    }

    @Test
    fun `each saved time clears on its own fresh answer, or when that kind is no longer permitted`() {
        assertEquals("t", savedCopyTimeAfterLoad("t", permitted = true, loaded = false))
        assertNull(savedCopyTimeAfterLoad("t", permitted = true, loaded = true))
        assertNull(savedCopyTimeAfterLoad("t", permitted = false, loaded = false))
        val state = AppUiState(savedScheduleAt = "2026-10-15 07:00:00", savedOverviewAt = null)
        assertEquals("2026-10-15 07:00:00", savedCopyTime(state, AppTab.SCHEDULE))
        assertNull(savedCopyTime(state, AppTab.ASSIGNMENTS))
        assertNull(savedCopyTime(state, AppTab.SETTINGS))
    }

    @Test
    fun `More says why rows are missing while the phone is offline and shows its saved copy`() {
        val saved = AppUiState(offline = true, savedOverviewAt = "2026-10-14 07:00:00")
        assertEquals(MORE_OFFLINE_MESSAGE, moreSavedCopyMessage(saved))
        assertEquals(MORE_OFFLINE_MESSAGE, moreSavedCopyMessage(AppUiState(offline = true, savedScheduleAt = "2026-10-14 07:00:00")))
        // Read before the connection went, so nothing is missing; or WordPress answered with an error.
        assertNull(moreSavedCopyMessage(AppUiState(offline = true)))
        assertNull(moreSavedCopyMessage(saved.copy(offline = false)))
    }

    @Test
    fun `an administrator's Overview also says when only its meetings are the saved copy`() {
        val phone = AppUiState(session = AppSession("device-1", DeviceMode.ADMIN, listOf(SCHEDULE_READ_SCOPE)))
        // Linked to nobody: it has no saved Overview, and shows the schedule's meetings.
        val unlinked = phone.copy(savedScheduleAt = "2026-10-15 07:00:00")
        assertEquals("2026-10-15 07:00:00", savedCopyTime(unlinked, AppTab.ASSIGNMENTS))
        // The older of the two, whichever that is.
        val linked = unlinked.copy(savedOverviewAt = "2026-10-14 07:00:00")
        assertEquals("2026-10-14 07:00:00", savedCopyTime(linked, AppTab.ASSIGNMENTS))
        assertEquals("2026-10-14 07:00:00", savedCopyTime(linked.copy(savedScheduleAt = null), AppTab.ASSIGNMENTS))
        assertEquals("2026-10-15 07:00:00", savedCopyTime(linked.copy(savedOverviewAt = "2026-10-16 07:00:00"), AppTab.ASSIGNMENTS))
        assertNull(savedCopyTime(phone, AppTab.ASSIGNMENTS))
        // A publisher's Overview goes by his own assignments alone.
        val publisher = linked.copy(
            session = AppSession("device-1", DeviceMode.PARTICIPANT, both),
            savedOverviewAt = null,
        )
        assertNull(savedCopyTime(publisher, AppTab.ASSIGNMENTS))
    }

    @Test
    fun `starting offline, the saved participant id still marks the phone's own rows`() {
        // A cold start with no connection: /me never answers, so only the saved id says whose rows are whose.
        val plan = requireNotNull(planSavedCopyRestore(AppUiState(), both, schedule, assignments, " p-1 "))
        assertEquals("p-1", plan.participantId)
        val offline = AppUiState(schedule = plan.schedule, savedParticipantId = plan.participantId)
        assertEquals("p-1", scheduleOwnParticipantId(offline))
        // Nothing saved, or a blank id: no row is marked.
        assertNull(requireNotNull(planSavedCopyRestore(AppUiState(), both, schedule, assignments)).participantId)
        assertNull(requireNotNull(planSavedCopyRestore(AppUiState(), both, schedule, assignments, " ")).participantId)
        assertNull(scheduleOwnParticipantId(AppUiState(schedule = cachedSchedule)))
        // Only the id left to restore (a fresh schedule and Overview won the race) still restores it.
        val loaded = AppUiState(schedule = freshSchedule, ownAssignments = cachedAssignments)
        assertEquals("p-1", planSavedCopyRestore(loaded, both, schedule, assignments, "p-1")?.participantId)
    }

    @Test
    fun `once a profile has answered it says whose rows are whose, never the saved id`() {
        // A profile that loaded first wins; the saved id is not restored over it.
        val answered = AppUiState(profile = profile(both, participantId = "p-2"))
        assertNull(planSavedCopyRestore(answered, both, schedule, assignments, "p-1")?.participantId)
        assertEquals("p-2", scheduleOwnParticipantId(answered.copy(savedParticipantId = "p-1")))
        // A phone linked to nobody marks no rows, whatever was saved before.
        val nobody = AppUiState(profile = profile(both, participantId = null), savedParticipantId = "p-1")
        assertNull(scheduleOwnParticipantId(nobody))
        // The first load showed its schedule, and whose rows are this phone's (or nobody's), before it ends.
        val first = AppUiState(startupLoad = true, loading = true, schedule = freshSchedule)
        assertNull(planSavedCopyRestore(first, both, schedule, assignments, "p-1")?.participantId)
        // A phone that may no longer see the schedule restores no id.
        val withoutSchedule = listOf(ASSIGNMENTS_SELF_SCOPE)
        assertNull(planSavedCopyRestore(AppUiState(), withoutSchedule, null, assignments, "p-1")?.participantId)
    }

    private fun profile(scopes: List<String>, participantId: String? = "p-1") = DeviceProfile(
        deviceId = "device-1",
        mode = DeviceMode.PARTICIPANT,
        scopes = scopes,
        participant = ParticipantIdentity(participantId, "Pat Example"),
        accessExpiresAt = "2030-01-01 00:00:00",
        refreshExpiresAt = "2030-01-01 00:00:00",
    )
}

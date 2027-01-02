package za.org.congregationassistant.ui

import java.io.IOException
import org.junit.Assert.assertEquals
import org.junit.Assert.assertNotNull
import org.junit.Assert.assertNull
import org.junit.Assert.assertSame
import org.junit.Test
import za.org.congregationassistant.data.DeviceMode
import za.org.congregationassistant.data.DeviceProfile
import za.org.congregationassistant.data.OwnAssignments
import za.org.congregationassistant.data.ParticipantIdentity
import za.org.congregationassistant.data.Schedule

/** What the app's first load may show before it ends: [planFirstAnswers]. */
class FirstAnswersTest {
    private val opening = AppUiState(loading = true, startupLoad = true)
    private val both = listOf(SCHEDULE_READ_SCOPE, ASSIGNMENTS_SELF_SCOPE)
    private val schedule = Schedule("2027-01-04", "2027-01-31", emptyList(), emptyList(), emptyList())
    private val assignments = OwnAssignments("2027-01-04", "2027-01-31", emptyList(), emptyList(), emptyList(), emptyList())
    private val failed = IOException("No network connection")

    @Test
    fun `the schedule and the assignments show together, with whose rows they are`() {
        val first = requireNotNull(
            planFirstAnswers(opening, profile(both), Result.success(schedule), Result.success(assignments)),
        )
        assertSame(schedule, first.schedule)
        assertEquals(assignments.withScheduleContext(schedule), first.assignments)
        assertEquals("p-1", first.participantId)
    }

    @Test
    fun `a phone that asks for only one of them shows that one`() {
        val scheduleOnly = requireNotNull(
            planFirstAnswers(opening, profile(listOf(SCHEDULE_READ_SCOPE), participantId = null), Result.success(schedule), null),
        )
        assertSame(schedule, scheduleOnly.schedule)
        assertNull(scheduleOnly.assignments)
        // Linked to nobody: no row is marked.
        assertNull(scheduleOnly.participantId)

        val overviewOnly = requireNotNull(
            planFirstAnswers(opening, profile(listOf(ASSIGNMENTS_SELF_SCOPE)), null, Result.success(assignments)),
        )
        assertNull(overviewOnly.schedule)
        assertSame(assignments, overviewOnly.assignments)
        assertNull(overviewOnly.participantId)

        // It opens on something else, which comes as the load ends.
        assertNull(planFirstAnswers(opening, profile(emptyList()), null, null))
    }

    @Test
    fun `after any failure everything waits for the end of the load, which says what went wrong`() {
        val who = profile(both)
        assertNotNull(planFirstAnswers(opening, who, Result.success(schedule), Result.success(assignments)))
        assertNull(planFirstAnswers(opening, Result.failure(failed), Result.success(schedule), Result.success(assignments)))
        assertNull(planFirstAnswers(opening, who, Result.failure(failed), Result.success(assignments)))
        assertNull(planFirstAnswers(opening, who, Result.success(schedule), Result.failure(failed)))
    }

    @Test
    fun `what WordPress no longer allows this phone is not shown`() {
        assertNull(
            planFirstAnswers(opening, profile(listOf(ASSIGNMENTS_SELF_SCOPE)), Result.success(schedule), Result.success(assignments)),
        )
        assertNull(
            planFirstAnswers(opening, profile(listOf(SCHEDULE_READ_SCOPE)), Result.success(schedule), Result.success(assignments)),
        )
    }

    @Test
    fun `a later refresh shows its answers together, as it ends`() {
        val refreshing = AppUiState(loading = true, schedule = schedule, ownAssignments = assignments)
        assertNull(planFirstAnswers(refreshing, profile(both), Result.success(schedule), Result.success(assignments)))
    }

    private fun profile(scopes: List<String>, participantId: String? = "p-1"): Result<DeviceProfile> = Result.success(
        DeviceProfile(
            deviceId = "device-1",
            mode = DeviceMode.PARTICIPANT,
            scopes = scopes,
            participant = ParticipantIdentity(participantId, "Pat Example"),
            accessExpiresAt = "2030-01-01 00:00:00",
            refreshExpiresAt = "2030-01-01 00:00:00",
        ),
    )
}

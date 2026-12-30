package za.org.congregationassistant.notifications

import org.junit.After
import org.junit.Assert.assertEquals
import org.junit.Assert.assertNull
import org.junit.Assert.assertSame
import org.junit.Test
import za.org.congregationassistant.data.OwnAssignments
import za.org.congregationassistant.ui.loadedOwnAssignments
import za.org.congregationassistant.ui.mobileScheduleDateRange
import java.time.LocalDate

class ParticipantReminderHandoffTest {
    private val assignments = OwnAssignments(
        from = "2026-10-05",
        to = "2027-01-10",
        assignments = emptyList(),
        supportAssignments = emptyList(),
        serviceAssignments = emptyList(),
        publicTalkAssignments = emptyList(),
    )

    @After
    fun tearDown() {
        ParticipantReminderHandoff.clear()
    }

    @Test
    fun `a foreground load always covers what the reminder check reads`() {
        // Every weekday, so the Monday-to-Sunday rounding is exercised.
        (0L until 14L).map { LocalDate.parse("2026-10-05").plusDays(it) }.forEach { today ->
            val (from, to) = mobileScheduleDateRange(today)
            ParticipantReminderHandoff.offer(DEVICE, requireNotNull(loadedOwnAssignments(assignments, from, to)), now = 1_000L)

            assertSame("$today", assignments, ParticipantReminderHandoff.take(DEVICE, today, now = 1_500L))
        }
    }

    @Test
    fun `the handoff is used once, then the worker fetches again`() {
        offerFor(TODAY, now = 1_000L)

        assertSame(assignments, ParticipantReminderHandoff.take(DEVICE, TODAY, now = 2_000L))
        assertNull(ParticipantReminderHandoff.take(DEVICE, TODAY, now = 2_001L))
    }

    @Test
    fun `stale, mismatched, short, or cleared handoffs are never used`() {
        offerFor(TODAY, now = 1_000L)
        assertNull(
            ParticipantReminderHandoff.take(DEVICE, TODAY, now = 1_000L + ParticipantReminderHandoff.MAX_AGE_MILLIS + 1),
        )

        offerFor(TODAY, now = 1_000L)
        assertNull(ParticipantReminderHandoff.take("other-device", TODAY, now = 1_500L))

        // elapsedRealtime restarts after a reboot; a "future" load is not trusted.
        offerFor(TODAY, now = 5_000L)
        assertNull(ParticipantReminderHandoff.take(DEVICE, TODAY, now = 1_000L))

        ParticipantReminderHandoff.offer(
            DEVICE,
            LoadedOwnAssignments(assignments, from = TODAY, to = TODAY.plusDays(30)),
            now = 1_000L,
        )
        assertNull(ParticipantReminderHandoff.take(DEVICE, TODAY, now = 1_500L))

        offerFor(TODAY, now = 1_000L)
        ParticipantReminderHandoff.clear()
        assertNull(ParticipantReminderHandoff.take(DEVICE, TODAY, now = 1_500L))
    }

    @Test
    fun `the plan starts on the Monday on or before yesterday`() {
        // Tuesday 2026-10-13: yesterday is Monday the 12th.
        assertEquals(LocalDate.parse("2026-10-12"), reminderPlanStart(LocalDate.parse("2026-10-13")))
        // Monday 2026-10-12: yesterday is Sunday, whose week began on the 5th.
        assertEquals(LocalDate.parse("2026-10-05"), reminderPlanStart(LocalDate.parse("2026-10-12")))
    }

    private fun offerFor(today: LocalDate, now: Long) {
        val (from, to) = mobileScheduleDateRange(today)
        ParticipantReminderHandoff.offer(DEVICE, requireNotNull(loadedOwnAssignments(assignments, from, to)), now = now)
    }

    private companion object {
        const val DEVICE = "device-1"
        val TODAY: LocalDate = LocalDate.parse("2026-10-09")
    }
}

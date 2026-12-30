package za.org.congregationassistant.notifications

import android.os.SystemClock
import za.org.congregationassistant.data.OwnAssignments
import java.time.DayOfWeek
import java.time.LocalDate
import java.time.temporal.TemporalAdjusters

/** Own assignments the app just fetched for [from]..[to], straight from `/assignments`. */
internal class LoadedOwnAssignments(
    val assignments: OwnAssignments,
    val from: LocalDate,
    val to: LocalDate,
)

/**
 * Passes the assignments a foreground load just fetched to the reminder check
 * that load starts, so that check doesn't request the same data again. Every
 * request counts against the plugin's per-phone limit.
 *
 * Held in memory only, taken once, and only while a minute old or less, for
 * the same paired connection, and covering every date a reminder plan reads.
 * Anything else falls back to the worker's own fetch.
 */
internal object ParticipantReminderHandoff {
    internal const val MAX_AGE_MILLIS = 60_000L

    private class Entry(
        val deviceId: String,
        val loaded: LoadedOwnAssignments,
        val loadedAt: Long,
    )

    private var entry: Entry? = null

    @Synchronized
    fun offer(
        deviceId: String,
        loaded: LoadedOwnAssignments,
        now: Long = SystemClock.elapsedRealtime(),
    ) {
        entry = Entry(deviceId, loaded, now)
    }

    /** The handed-off assignments, or null when the worker must fetch them itself. */
    @Synchronized
    fun take(
        deviceId: String,
        deviceToday: LocalDate,
        now: Long = SystemClock.elapsedRealtime(),
    ): OwnAssignments? {
        val current = entry ?: return null
        entry = null
        val fresh = now >= current.loadedAt && now - current.loadedAt <= MAX_AGE_MILLIS
        val covers = current.loaded.from <= reminderPlanStart(deviceToday) &&
            current.loaded.to >= deviceToday.plusDays(PARTICIPANT_REMINDER_FETCH_GUARD_DAYS)
        return current.loaded.assignments.takeIf {
            current.deviceId == deviceId && fresh && covers
        }
    }

    @Synchronized
    fun clear() {
        entry = null
    }
}

/**
 * The earliest date a reminder plan reads: the Monday of the site's week. The
 * site date is at most a day behind this phone's, so that is the Monday on or
 * before yesterday. Later dates are covered by the fetch guard.
 */
internal fun reminderPlanStart(deviceToday: LocalDate): LocalDate =
    deviceToday.minusDays(1).with(TemporalAdjusters.previousOrSame(DayOfWeek.MONDAY))

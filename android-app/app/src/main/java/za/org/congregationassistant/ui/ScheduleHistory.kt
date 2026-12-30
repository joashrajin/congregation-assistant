package za.org.congregationassistant.ui

import za.org.congregationassistant.data.ApiException
import za.org.congregationassistant.data.REVISION_CLASSROOM_CLOSED_CODE
import za.org.congregationassistant.data.Schedule
import za.org.congregationassistant.data.ScheduleHistoryKind
import za.org.congregationassistant.data.ScheduleRevisionHistory
import za.org.congregationassistant.data.ScheduleUndoReceipt
import za.org.congregationassistant.ui.screens.isArchivedMonth
import za.org.congregationassistant.ui.screens.scheduleSectionsForWeek
import za.org.congregationassistant.ui.screens.scheduleWeekStart
import java.time.LocalDate
import java.time.LocalDateTime
import java.time.YearMonth
import java.time.ZoneId
import java.time.ZoneOffset
import java.time.ZonedDateTime
import java.time.format.DateTimeFormatter
import java.time.format.DateTimeParseException
import java.util.Locale

/** One WordPress revision history the app can open: a meeting week or a month. */
data class ScheduleHistoryTarget(
    val kind: ScheduleHistoryKind,
    val title: String,
    val weekId: String? = null,
    val month: Int? = null,
    val year: Int? = null,
)

data class ScheduleHistoryUiState(
    val target: ScheduleHistoryTarget,
    val loading: Boolean = true,
    val history: ScheduleRevisionHistory? = null,
    val error: String? = null,
    val restoringRevisionId: String? = null,
)

/** Undo is offered only while its own notice is still the one on screen. */
data class ScheduleUndoUiState(
    val receipt: ScheduleUndoReceipt,
    val notice: String,
)

internal const val SCHEDULE_HISTORY_UPDATE_MESSAGE =
    "Update the WordPress plugin to see change history in the app. " +
        "The history is still available on the WordPress Schedule page."

internal const val SCHEDULE_UNDO_UPDATE_MESSAGE =
    "Update the WordPress plugin to undo changes from the app. " +
        "You can still restore the earlier version from the WordPress Schedule page’s history."

internal const val SCHEDULE_UNDO_STALE_MESSAGE =
    "This part of the schedule has changed since, so the change can’t be undone automatically. " +
        "Turn on Edit mode and open History to choose a version."

/** What a refused Undo says; null leaves it to the usual message, which can be WordPress's own words. */
internal fun scheduleUndoFailureMessage(failure: Throwable): String? = when {
    failure is ApiException && failure.code == REVISION_CLASSROOM_CLOSED_CODE -> null
    // Nothing changed there: the month was archived since, and no other version can be put back either.
    failure is ApiException && isArchivedMonth(failure.code.removePrefix("clm_")) -> null
    failure is ApiException && failure.status == 409 -> SCHEDULE_UNDO_STALE_MESSAGE
    // Older plugins return undo details for service and support
    // changes but have no restore route for the app yet.
    failure.isMissingRoute() -> SCHEDULE_UNDO_UPDATE_MESSAGE
    else -> null
}

internal fun ScheduleHistoryKind.swapScope(): String = when (this) {
    ScheduleHistoryKind.MEETING_WEEK -> "schedule:swap"
    ScheduleHistoryKind.SERVICE_MONTH -> "service-schedule:swap"
    ScheduleHistoryKind.SUPPORT_MONTH -> "support-roster:swap"
}

/**
 * Histories for the selected week. Midweek versions are kept per meeting week;
 * support and service versions per calendar month, so a week that spans two
 * months offers both.
 */
internal fun scheduleHistoryTargets(
    schedule: Schedule,
    selectedWeekStart: LocalDate,
    scopes: Collection<String>,
): List<ScheduleHistoryTarget> = buildList {
    val start = scheduleWeekStart(selectedWeekStart)
    if (ScheduleHistoryKind.MEETING_WEEK.swapScope() in scopes) {
        scheduleSectionsForWeek(schedule, start).meetingWeeks.forEach { week ->
            add(
                ScheduleHistoryTarget(
                    kind = ScheduleHistoryKind.MEETING_WEEK,
                    title = "${schedule.terminology.midweekMeetingLabel} · week of " +
                        start.format(DateTimeFormatter.ofPattern("d MMM", Locale.getDefault())),
                    weekId = week.id,
                ),
            )
        }
    }
    val months = listOf(YearMonth.from(start), YearMonth.from(start.plusDays(6))).distinct()
    listOf(
        ScheduleHistoryKind.SUPPORT_MONTH to "Support team",
        ScheduleHistoryKind.SERVICE_MONTH to "Service schedule",
    ).forEach { (kind, label) ->
        if (kind.swapScope() !in scopes) return@forEach
        months.forEach { month ->
            add(
                ScheduleHistoryTarget(
                    kind = kind,
                    title = "$label · " +
                        month.format(DateTimeFormatter.ofPattern("MMMM yyyy", Locale.getDefault())),
                    month = month.monthValue,
                    year = month.year,
                ),
            )
        }
    }
}

/** The same wording as the WordPress Schedule page's history dialogs. */
internal fun scheduleRevisionLabel(kind: ScheduleHistoryKind, action: String): String = when (kind) {
    ScheduleHistoryKind.MEETING_WEEK -> when (action) {
        "before_assign" -> "Before a person was assigned"
        "before_reassign" -> "Before an assignment was changed"
        "before_clear" -> "Before an assignment was cleared"
        "before_auto_fill" -> "Before auto-fill"
        "before_reset" -> "Before assignments were cleared"
        "before_restore" -> "Before an earlier version was restored"
        else -> "Saved version"
    }
    ScheduleHistoryKind.SERVICE_MONTH -> when (action) {
        "before_assign", "before_create" -> "Before a service assignment was added"
        "before_reassign", "before_update", "before_assignment_change" ->
            "Before a service assignment was changed"
        "before_clear" -> "Before a service assignment was cleared"
        "before_restore" -> "Before an earlier version was restored"
        else -> "Saved service-schedule version"
    }
    ScheduleHistoryKind.SUPPORT_MONTH -> when (action) {
        "before_assign" -> "Before an assignment was added"
        "before_reassign", "before_assignment_change" -> "Before an assignment was changed"
        "before_clear" -> "Before an assignment was cleared"
        "before_auto_fill" -> "Before auto-fill"
        "before_reset_auto_fill" -> "Before Auto-fill was reset"
        "before_restore" -> "Before an earlier version was restored"
        else -> "Saved roster version"
    }
}

/** A WordPress UTC "yyyy-MM-dd HH:mm:ss" time in [zone], or null when it isn't one. */
internal fun wordPressUtcTime(value: String, zone: ZoneId): ZonedDateTime? =
    try {
        LocalDateTime.parse(value, WORDPRESS_UTC_FORMAT)
            .atOffset(ZoneOffset.UTC)
            .atZoneSameInstant(zone)
    } catch (_: DateTimeParseException) {
        null
    }

/** WordPress stores revision times in UTC; show them in the phone's time zone. */
internal fun scheduleRevisionTime(createdAt: String, zone: ZoneId = ZoneId.systemDefault()): String =
    wordPressUtcTime(createdAt, zone)
        ?.format(DateTimeFormatter.ofPattern("d MMM yyyy, HH:mm", Locale.getDefault()))
        ?: createdAt

internal fun scheduleRestoreScope(kind: ScheduleHistoryKind): String = when (kind) {
    ScheduleHistoryKind.MEETING_WEEK -> "this week’s meeting assignments"
    ScheduleHistoryKind.SERVICE_MONTH -> "the whole month’s service schedule"
    ScheduleHistoryKind.SUPPORT_MONTH -> "the whole month’s support team"
}

private val WORDPRESS_UTC_FORMAT: DateTimeFormatter = DateTimeFormatter.ofPattern("yyyy-MM-dd HH:mm:ss")

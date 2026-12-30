package za.org.congregationassistant.ui.screens

import java.time.DayOfWeek
import java.time.LocalDate
import java.time.format.DateTimeFormatter
import java.time.temporal.ChronoUnit
import java.util.Locale
import za.org.congregationassistant.data.Clearable
import za.org.congregationassistant.data.GROUP_VISITS_MAX_SPAN_DAYS
import za.org.congregationassistant.data.GroupVisit
import za.org.congregationassistant.data.GroupVisitSave
import za.org.congregationassistant.data.GroupVisitsBundle
import za.org.congregationassistant.data.MAX_GROUP_VISIT_NOTES_CHARS
import za.org.congregationassistant.data.ShepherdingStatus
import za.org.congregationassistant.ui.GROUP_VISITS_DATE_WINDOW_MESSAGE
import za.org.congregationassistant.ui.groupVisitsRange

/** What the Service Overseer group visit editor holds before it becomes a save. */
internal data class GroupVisitDraft(
    val groupId: Int?,
    val startDate: String?,
    val endDate: String?,
    val status: ShepherdingStatus,
    val notes: String,
)

internal fun GroupVisit.draft(): GroupVisitDraft = GroupVisitDraft(
    groupId = groupId,
    startDate = startDate,
    endDate = endDate,
    status = status,
    notes = notes.orEmpty(),
)

/** What an open group visit editor started from: the visit's [draft] at [rowVersion]. */
internal data class GroupVisitEditBase(val draft: GroupVisitDraft, val rowVersion: Int)

internal fun GroupVisit.editBase(): GroupVisitEditBase = GroupVisitEditBase(draft(), rowVersion)

internal fun GroupVisitDraft.sameAs(other: GroupVisitDraft): Boolean =
    groupId == other.groupId &&
        startDate == other.startDate &&
        endDate == other.endDate &&
        status == other.status &&
        notes.trim() == other.notes.trim()

internal fun GroupVisitDraft.rebasedOnto(opened: GroupVisitDraft, now: GroupVisitDraft): GroupVisitDraft = GroupVisitDraft(
    groupId = if (groupId == opened.groupId) now.groupId else groupId,
    startDate = if (startDate == opened.startDate) now.startDate else startDate,
    endDate = if (endDate == opened.endDate) now.endDate else endDate,
    status = if (status == opened.status) now.status else status,
    notes = if (notes.trim() == opened.notes.trim()) now.notes else notes,
)

/** First Saturday on or after [date], used as the default weekend visit start. */
internal fun nextSaturdayOnOrAfter(date: LocalDate): LocalDate {
    val diff = (DayOfWeek.SATURDAY.value - date.dayOfWeek.value + 7) % 7
    return date.plusDays(diff.toLong())
}

/** Suggested end date for [start]: Sunday when [start] is Saturday, else [start] itself. */
internal fun suggestedGroupVisitEnd(start: LocalDate): LocalDate =
    if (start.dayOfWeek == DayOfWeek.SATURDAY) start.plusDays(1) else start

internal fun newGroupVisitDraft(bundle: GroupVisitsBundle): GroupVisitDraft {
    val today = parseScheduleDateOrNull(bundle.today) ?: LocalDate.now()
    val start = nextSaturdayOnOrAfter(today)
    return GroupVisitDraft(
        groupId = bundle.groups.firstOrNull()?.id,
        startDate = start.toString(),
        endDate = suggestedGroupVisitEnd(start).toString(),
        status = ShepherdingStatus.PLANNED,
        notes = "",
    )
}

internal fun groupVisitsDateWindow(bundle: GroupVisitsBundle): ClosedRange<LocalDate> {
    val today = parseScheduleDateOrNull(bundle.today) ?: LocalDate.now()
    val (earliest, latest) = groupVisitsRange(today)
    val from = parseScheduleDateOrNull(bundle.from)?.let { maxOf(it, earliest) } ?: earliest
    val to = parseScheduleDateOrNull(bundle.to)?.let { minOf(it, latest) } ?: latest
    return from..maxOf(from, to)
}

internal const val CHOOSE_GROUP_FOR_VISIT_MESSAGE = "Choose the field service group to visit."
internal const val CHOOSE_GROUP_VISIT_START_MESSAGE = "Choose the start date of the visit."
internal const val CHOOSE_GROUP_VISIT_END_MESSAGE = "Choose the end date of the visit."
internal const val GROUP_VISIT_END_BEFORE_START_MESSAGE = "The end date must not be before the start date."
internal const val GROUP_VISIT_SPAN_TOO_LONG_MESSAGE = "A group visit can span at most $GROUP_VISITS_MAX_SPAN_DAYS days."

internal fun GroupVisitDraft.problem(
    opened: GroupVisitDraft? = null,
    window: ClosedRange<LocalDate>? = null,
): String? {
    val start = startDate?.let(::parseScheduleDateOrNull)
    val end = endDate?.let(::parseScheduleDateOrNull)
    val datesChanged = opened == null || startDate != opened.startDate || endDate != opened.endDate
    return when {
        groupId == null || groupId < 1 -> CHOOSE_GROUP_FOR_VISIT_MESSAGE
        start == null -> CHOOSE_GROUP_VISIT_START_MESSAGE
        end == null -> CHOOSE_GROUP_VISIT_END_MESSAGE
        end.isBefore(start) -> GROUP_VISIT_END_BEFORE_START_MESSAGE
        ChronoUnit.DAYS.between(start, end) + 1 > GROUP_VISITS_MAX_SPAN_DAYS -> GROUP_VISIT_SPAN_TOO_LONG_MESSAGE
        datesChanged && window != null && (start !in window || end !in window) -> GROUP_VISITS_DATE_WINDOW_MESSAGE
        notes.trim().let { it.codePointCount(0, it.length) } > MAX_GROUP_VISIT_NOTES_CHARS ->
            "The notes can be up to $MAX_GROUP_VISIT_NOTES_CHARS characters."
        else -> null
    }
}

internal fun GroupVisitDraft.save(
    original: GroupVisit?,
    opened: GroupVisitEditBase? = original?.editBase(),
    window: ClosedRange<LocalDate>? = null,
): Result<GroupVisitSave?> {
    problem(opened?.draft, window)?.let { return Result.failure(IllegalArgumentException(it)) }
    val text = notes.trim()
    if (original == null || opened == null) {
        return Result.success(
            GroupVisitSave(
                groupId = groupId,
                startDate = startDate,
                endDate = endDate,
                status = status,
                notes = Clearable(text),
            ),
        )
    }
    val stored = opened.draft
    val save = GroupVisitSave(
        id = original.id,
        rowVersion = opened.rowVersion,
        groupId = groupId.takeIf { it != stored.groupId },
        startDate = startDate.takeIf { it != stored.startDate },
        endDate = endDate.takeIf { it != stored.endDate },
        status = status.takeIf { it != stored.status },
        notes = if (text == stored.notes.trim()) null else Clearable(text.ifEmpty { null }),
    )
    val nothing = save.groupId == null && save.startDate == null && save.endDate == null &&
        save.status == null && save.notes == null
    return Result.success(save.takeUnless { nothing })
}

internal fun markGroupVisitDoneSave(visit: GroupVisit): GroupVisitSave =
    GroupVisitSave(id = visit.id, rowVersion = visit.rowVersion, status = ShepherdingStatus.COMPLETED)

/** Which group visits the list shows. Unlike the calls' filter there is no Completed choice, as on the web app. */
internal enum class GroupVisitsFilter(val label: String) {
    UPCOMING("Upcoming"),
    PAST("Past"),
    ALL("All"),
}

/** Filter group visits by Upcoming (endDate >= today), Past (endDate < today), or All. */
internal fun groupVisitsShown(visits: List<GroupVisit>, today: LocalDate, filter: GroupVisitsFilter): List<GroupVisit> {
    val dated = visits.mapNotNull { visit ->
        val start = parseScheduleDateOrNull(visit.startDate) ?: return@mapNotNull null
        val end = parseScheduleDateOrNull(visit.endDate) ?: return@mapNotNull null
        Triple(visit, start, end)
    }
    return when (filter) {
        GroupVisitsFilter.UPCOMING -> dated.filterNot { it.third.isBefore(today) }.sortedBy { it.second }
        GroupVisitsFilter.PAST -> dated.filter { it.third.isBefore(today) }.sortedByDescending { it.second }
        GroupVisitsFilter.ALL -> dated.sortedBy { it.second }
    }.map { it.first }
}

/** Format a group visit date span: "5–6 December 2026" or "5 December 2026". */
internal fun formatGroupVisitDateRange(startDate: String, endDate: String): String {
    val start = parseScheduleDateOrNull(startDate) ?: return startDate
    val end = parseScheduleDateOrNull(endDate) ?: return startDate
    val locale = Locale.getDefault()
    val monthYearFmt = DateTimeFormatter.ofPattern("MMMM yyyy", locale)
    val dayMonthFmt = DateTimeFormatter.ofPattern("d MMMM", locale)
    val fullDateFmt = DateTimeFormatter.ofPattern("d MMMM yyyy", locale)
    return when {
        start == end -> start.format(fullDateFmt)
        start.year == end.year && start.month == end.month ->
            "${start.dayOfMonth}–${end.dayOfMonth} ${end.format(monthYearFmt)}"
        start.year == end.year ->
            "${start.format(dayMonthFmt)} – ${end.format(fullDateFmt)}"
        else ->
            "${start.format(fullDateFmt)} – ${end.format(fullDateFmt)}"
    }
}

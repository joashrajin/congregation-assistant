package za.org.congregationassistant.data

import java.time.DayOfWeek
import java.time.LocalDate

/** In the order WordPress lists the parts of one day, which is the order the lists here sort by. */
enum class AssignmentCategory {
    MIDWEEK,
    PUBLIC_TALK,
    SERVICE,
    SUPPORT,
}

enum class AssignmentStatus {
    ACTIVE,
    CANCELLED,
    NEEDS_REVIEW,
}

data class AssignmentOccurrence(
    val stableId: String,
    val date: LocalDate,
    val category: AssignmentCategory,
    val categoryLabel: String,
    val title: String,
    val roleLabel: String,
    val contextLabel: String? = null,
    val previousDate: LocalDate? = null,
    val circuitVisit: Boolean = false,
    val status: AssignmentStatus = AssignmentStatus.ACTIVE,
    /** What the student works on, as the workbook prints it ("th study 10"). */
    val studyPoint: String? = null,
) {
    val countsAsAssignment: Boolean
        get() = status == AssignmentStatus.ACTIVE
}

data class AssignmentOverview(
    val referenceDate: LocalDate,
    val today: List<AssignmentOccurrence>,
    val restOfWeek: List<AssignmentOccurrence>,
    val later: List<AssignmentOccurrence>,
    val invalidItemCount: Int = 0,
) {
    val all: List<AssignmentOccurrence>
        get() = today + restOfWeek + later

    val todayCount: Int
        get() = today.count(AssignmentOccurrence::countsAsAssignment)

    val thisWeekCount: Int
        get() = todayCount + restOfWeek.count(AssignmentOccurrence::countsAsAssignment)

    val upcomingCount: Int
        get() = thisWeekCount + later.count(AssignmentOccurrence::countsAsAssignment)

    val nextActive: AssignmentOccurrence?
        get() = today.firstOrNull(AssignmentOccurrence::countsAsAssignment)
            ?: restOfWeek.firstOrNull(AssignmentOccurrence::countsAsAssignment)
            ?: later.firstOrNull(AssignmentOccurrence::countsAsAssignment)
}

fun OwnAssignments.toOverview(today: LocalDate? = null): AssignmentOverview {
    val referenceToday = today
        ?: overview?.today?.let { runCatching { LocalDate.parse(it) }.getOrNull() }
        ?: LocalDate.now()
    overview?.let { remote ->
        return remote.toLocalOverview(
            terminology = terminology,
            today = referenceToday,
            useRemoteWeekBoundary = today == null,
        )
    }

    var invalidItemCount = 0
    val occurrences = buildList {
        assignments
            .filterNot(OwnAssignment::isLegacyDerivedChairmanProjection)
            .forEach { assignment ->
                addIfValid(
                    occurrence = AssignmentOccurrenceInput(
                        stableId = "meeting:${assignment.assignmentId}",
                        date = assignment.meetingDate,
                        category = AssignmentCategory.MIDWEEK,
                        categoryLabel = terminology.midweekMeetingLabel,
                        title = assignment.title,
                        roleLabel = assignment.roleLabel,
                        contextLabel = run {
                            val section = readableAssignmentLabel(assignment.section)
                            if (assignment.classroom != "main") {
                                val room = assignment.classroomLabel ?: classroomLabel(assignment.classroom)
                                if (section != null) "$section · $room" else room
                            } else {
                                section
                            }
                        },
                        previousDate = assignment.nominalMeetingDate.takeIf {
                            assignment.rescheduled && it != assignment.meetingDate
                        },
                        circuitVisit = assignment.circuitVisit,
                        status = if (assignment.cancelled) {
                            AssignmentStatus.CANCELLED
                        } else {
                            AssignmentStatus.ACTIVE
                        },
                    ),
                    onInvalid = { invalidItemCount += 1 },
                )
            }

        supportAssignments.forEach { assignment ->
            val dates = when (assignment.meetingScope) {
                "midweek" -> listOf("midweek" to assignment.meetingDate)
                "weekend" -> listOf("weekend" to assignment.weekendDate)
                "both" -> listOf(
                    "midweek" to assignment.meetingDate,
                    "weekend" to assignment.weekendDate,
                ).distinctBy { it.second }
                else -> {
                    invalidItemCount += 1
                    emptyList()
                }
            }
            dates
                .filter { (_, date) -> date in from..to }
                .forEach { (meeting, date) ->
                    addIfValid(
                        occurrence = AssignmentOccurrenceInput(
                            stableId = "support:${assignment.assignmentId}:$meeting",
                            date = date,
                            category = AssignmentCategory.SUPPORT,
                            categoryLabel = "Support team",
                            title = assignment.roleLabel,
                            roleLabel = "Support assignment",
                            contextLabel = if (meeting == "weekend") {
                                terminology.weekendMeetingLabel
                            } else {
                                terminology.midweekMeetingLabel
                            },
                            previousDate = assignment.nominalMeetingDate.takeIf {
                                meeting == "midweek" &&
                                    assignment.rescheduled &&
                                    it != assignment.meetingDate
                            },
                            circuitVisit = meeting == "midweek" && assignment.circuitVisit,
                            status = if (assignment.cancelled) {
                                AssignmentStatus.CANCELLED
                            } else {
                                AssignmentStatus.ACTIVE
                            },
                        ),
                        onInvalid = { invalidItemCount += 1 },
                    )
                }
        }

        serviceAssignments.forEach { assignment ->
            addIfValid(
                occurrence = AssignmentOccurrenceInput(
                    stableId = "service:${assignment.id}",
                    date = assignment.date,
                    category = AssignmentCategory.SERVICE,
                    categoryLabel = "Service schedule",
                    title = assignment.kindLabel,
                    // A cart duty belongs to a group; any other service duty is
                    // this person's, so its own name says it best ("Weekday group lead").
                    roleLabel = if (assignment.kind == "cart_group") {
                        assignment.groupLabel
                    } else {
                        assignment.kindLabel.ifBlank { "Service assignment" }
                    },
                    status = if (assignment.needsReview) {
                        AssignmentStatus.NEEDS_REVIEW
                    } else {
                        AssignmentStatus.ACTIVE
                    },
                ),
                onInvalid = { invalidItemCount += 1 },
            )
        }

        publicTalkAssignments.forEach { assignment ->
            val publicTalkLabel = terminology.publicTalkLabel
            addIfValid(
                occurrence = AssignmentOccurrenceInput(
                    stableId = "talk:${assignment.talkId}:${assignment.role}",
                    date = assignment.date,
                    category = AssignmentCategory.PUBLIC_TALK,
                    categoryLabel = "${terminology.weekendMeetingLabel} — $publicTalkLabel",
                    title = assignment.title.ifBlank { publicTalkLabel },
                    roleLabel = assignment.roleLabel,
                    status = if (assignment.status == "cancelled") {
                        AssignmentStatus.CANCELLED
                    } else {
                        AssignmentStatus.ACTIVE
                    },
                ),
                onInvalid = { invalidItemCount += 1 },
            )
        }

        awayTalkAssignments.forEach { away ->
            val titleText = away.title.trim()
            val formattedTitle = when {
                away.talkNumber != null && titleText.isNotEmpty() -> "No. ${away.talkNumber} · $titleText"
                away.talkNumber != null -> "Talk No. ${away.talkNumber}"
                titleText.isNotEmpty() -> titleText
                else -> "Away public talk"
            }
            val destination = away.destination.trim()
            val roleLabel = if (destination.isNotEmpty()) "Away speaker · $destination" else "Away speaker"
            addIfValid(
                occurrence = AssignmentOccurrenceInput(
                    stableId = "away-talk:${away.id}",
                    date = away.date,
                    category = AssignmentCategory.PUBLIC_TALK,
                    categoryLabel = "Away public talk",
                    title = formattedTitle,
                    roleLabel = roleLabel,
                    status = AssignmentStatus.ACTIVE,
                ),
                onInvalid = { invalidItemCount += 1 },
            )
        }
    }
        .filter { !it.date.isBefore(referenceToday) }
        .sortedWith(
            compareBy<AssignmentOccurrence>(
                AssignmentOccurrence::date,
                { it.category.ordinal },
                AssignmentOccurrence::title,
                AssignmentOccurrence::stableId,
            ),
        )

    val endOfWeek = referenceToday.with(DayOfWeek.SUNDAY)
    return AssignmentOverview(
        referenceDate = referenceToday,
        today = occurrences.filter { it.date == referenceToday },
        restOfWeek = occurrences.filter {
            it.date > referenceToday && it.date <= endOfWeek
        },
        later = occurrences.filter { it.date > endOfWeek },
        invalidItemCount = invalidItemCount,
    )
}

private fun RemoteAssignmentOverview.toLocalOverview(
    terminology: ScheduleTerminology,
    today: LocalDate,
    useRemoteWeekBoundary: Boolean,
): AssignmentOverview {
    var invalidItemCount = 0
    val occurrences = buildList {
        items.forEach { item ->
            val category = when (item.type) {
                "meeting_part" -> AssignmentCategory.MIDWEEK
                "support" -> AssignmentCategory.SUPPORT
                "service" -> AssignmentCategory.SERVICE
                "public_talk" -> AssignmentCategory.PUBLIC_TALK
                else -> {
                    invalidItemCount += 1
                    return@forEach
                }
            }
            val status = when (item.status) {
                "active" -> AssignmentStatus.ACTIVE
                "cancelled" -> AssignmentStatus.CANCELLED
                "needs_review" -> AssignmentStatus.NEEDS_REVIEW
                else -> {
                    invalidItemCount += 1
                    return@forEach
                }
            }
            val isAwayTalk = category == AssignmentCategory.PUBLIC_TALK &&
                (item.id.startsWith("away-talk:") || item.role == "away_speaker")
            val categoryLabel = when (category) {
                AssignmentCategory.MIDWEEK -> terminology.midweekMeetingLabel
                AssignmentCategory.SUPPORT -> "Support team"
                AssignmentCategory.SERVICE -> "Service schedule"
                AssignmentCategory.PUBLIC_TALK ->
                    if (isAwayTalk) "Away public talk"
                    else "${terminology.weekendMeetingLabel} — ${terminology.publicTalkLabel}"
            }
            addIfValid(
                occurrence = AssignmentOccurrenceInput(
                    stableId = item.id,
                    date = item.occurrenceDate,
                    category = category,
                    categoryLabel = categoryLabel,
                    title = item.title,
                    roleLabel = when (category) {
                        AssignmentCategory.SERVICE ->
                            item.contextLabel?.takeIf(String::isNotBlank)
                                ?: item.title.ifBlank { "Service assignment" }
                        else -> item.roleLabel
                    },
                    contextLabel = when (category) {
                        AssignmentCategory.SERVICE -> null
                        AssignmentCategory.PUBLIC_TALK -> if (isAwayTalk) item.contextLabel else null
                        else -> item.contextLabel
                    },
                    previousDate = item.previousDate,
                    circuitVisit = item.circuitVisit,
                    status = status,
                    studyPoint = item.studyPoint,
                ),
                onInvalid = { invalidItemCount += 1 },
            )
        }
    }
        .filter { !it.date.isBefore(today) }
        .sortedWith(
            compareBy<AssignmentOccurrence>(
                AssignmentOccurrence::date,
                { it.category.ordinal },
                AssignmentOccurrence::title,
                AssignmentOccurrence::stableId,
            ),
        )
    val remoteWeekEnd = if (useRemoteWeekBoundary) {
        runCatching { LocalDate.parse(weekEnd) }.getOrNull()
    } else {
        null
    }
    val endOfWeek = remoteWeekEnd ?: today.with(DayOfWeek.SUNDAY)
    return AssignmentOverview(
        referenceDate = today,
        today = occurrences.filter { it.date == today },
        restOfWeek = occurrences.filter { it.date > today && it.date <= endOfWeek },
        later = occurrences.filter { it.date > endOfWeek },
        invalidItemCount = invalidItemCount + if (useRemoteWeekBoundary && remoteWeekEnd == null) 1 else 0,
    )
}

private data class AssignmentOccurrenceInput(
    val stableId: String,
    val date: String,
    val category: AssignmentCategory,
    val categoryLabel: String,
    val title: String,
    val roleLabel: String,
    val contextLabel: String? = null,
    val previousDate: String? = null,
    val circuitVisit: Boolean = false,
    val status: AssignmentStatus,
    val studyPoint: String? = null,
)

private fun MutableList<AssignmentOccurrence>.addIfValid(
    occurrence: AssignmentOccurrenceInput,
    onInvalid: () -> Unit,
) {
    val date = runCatching { LocalDate.parse(occurrence.date) }.getOrNull()
    if (date == null || occurrence.stableId.isBlank()) {
        onInvalid()
        return
    }
    val previousDate = occurrence.previousDate?.let {
        runCatching { LocalDate.parse(it) }.getOrNull().also { parsed ->
            if (parsed == null) onInvalid()
        }
    }
    add(
        AssignmentOccurrence(
            stableId = occurrence.stableId,
            date = date,
            category = occurrence.category,
            categoryLabel = occurrence.categoryLabel,
            title = occurrence.title,
            roleLabel = occurrence.roleLabel,
            contextLabel = occurrence.contextLabel,
            previousDate = previousDate,
            circuitVisit = occurrence.circuitVisit,
            status = occurrence.status,
            studyPoint = occurrence.studyPoint,
        ),
    )
}

private fun readableAssignmentLabel(value: String): String = value
    .replace('_', ' ')
    .replace('-', ' ')
    .trim()
    .split(Regex("\\s+"))
    .filter(String::isNotBlank)
    .joinToString(" ") { word -> word.replaceFirstChar(Char::titlecase) }

private fun OwnAssignment.isLegacyDerivedChairmanProjection(): Boolean =
    role == "chairman" &&
        title.trim().lowercase() in setOf("opening comments", "concluding comments")

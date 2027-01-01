package za.org.congregationassistant.ui

import java.time.LocalDate
import java.time.YearMonth
import java.time.format.DateTimeFormatter
import java.util.Locale
import za.org.congregationassistant.data.ApiException
import za.org.congregationassistant.data.MaintenanceAssignment
import za.org.congregationassistant.data.MaintenanceDueCard
import za.org.congregationassistant.data.MaintenanceHelperRequest
import za.org.congregationassistant.data.MaintenanceOverview
import za.org.congregationassistant.data.MaintenancePerson
import za.org.congregationassistant.data.NO_SERVER_MESSAGE

/** UI state for maintenance task cards screen. */
data class MaintenanceUiState(
    val loading: Boolean = false,
    val saving: Boolean = false,
    val overview: MaintenanceOverview? = null,
    /** Why the page could not be read. */
    val error: String? = null,
    /** Why the last save from a dialog failed. */
    val saveError: String? = null,
    /** Grows with each save from a dialog that WordPress has taken, which closes that dialog. */
    val formSaves: Int = 0,
    val selectedAssignmentId: String? = null,
    /** The assignment an Inbox message is about, until the next answer of WordPress has it. */
    val askedForId: String? = null,
    /** A manager looks at "Manage", not at "My tasks". */
    val manageShown: Boolean = false,
    val candidates: List<MaintenancePerson> = emptyList(),
    val candidatesLoading: Boolean = false,
    val candidatesError: String? = null,
)

/** Shows [updated], unless a newer version of it is already shown: two quick ticks can be answered in the other order. */
internal fun MaintenanceUiState.withAssignment(updated: MaintenanceAssignment): MaintenanceUiState {
    val swap: (List<MaintenanceAssignment>) -> List<MaintenanceAssignment> = { list ->
        list.map { if (it.id == updated.id && updated.rowVersion >= it.rowVersion) updated else it }
    }
    return copy(
        overview = overview?.copy(
            myAssignments = swap(overview.myAssignments),
            managedAssignments = swap(overview.managedAssignments),
        ),
    )
}

internal const val MAINTENANCE_DUE_INBOX_KIND = "maintenance_due"

internal const val TASK_CARD_GONE_NOTICE = "That task card is not here any more. These are the task cards there are now."

/**
 * Opened from an Inbox message: the card it is about ([assignmentId]) at once when it is known, else
 * as soon as the next answer has it, and until then no other card. One about cards to give out
 * opens the list they are on. Any read under way is from before the tap, so a new one starts.
 */
internal fun MaintenanceUiState?.openedFromInbox(kind: String?, assignmentId: String?): MaintenanceUiState {
    val shown = this ?: MaintenanceUiState()
    val known = shown.overview?.assignment(assignmentId) != null
    return shown.copy(
        loading = false,
        overview = shown.overview.takeIf { known || assignmentId == null },
        selectedAssignmentId = assignmentId.takeIf { known },
        askedForId = assignmentId,
        manageShown = shown.manageShown || kind == MAINTENANCE_DUE_INBOX_KIND,
    )
}

/** What WordPress answered. The card that was open, or asked for, shows if it is still there. */
internal fun MaintenanceUiState.withOverview(overview: MaintenanceOverview): MaintenanceUiState {
    val open = overview.assignment(askedForId ?: selectedAssignmentId)
    return copy(
        loading = false,
        overview = overview,
        error = null,
        selectedAssignmentId = open?.id,
        askedForId = null,
        // Back then leads to the list that has the card.
        manageShown = overview.isManager &&
            (manageShown || (open != null && overview.myAssignments.none { it.id == open.id })),
    )
}

internal fun MaintenanceOverview.assignment(id: String?): MaintenanceAssignment? =
    myAssignments.firstOrNull { it.id == id } ?: managedAssignments.firstOrNull { it.id == id }

/** Two cards can have the same title, so the code stands with it. */
private fun cardName(title: String, code: String): String = if (code.isBlank()) title else "$title ($code)"

internal fun MaintenanceAssignment.cardName(): String = cardName(cardTitle, cardCode)

internal fun MaintenanceDueCard.cardName(): String = cardName(title, code)

/** What somebody asked for and nobody has answered yet: "Waiting for an answer: Robin Example · One more, please." */
internal fun MaintenanceAssignment.waitingRequests(): List<String> = helperRequests.filter { it.status == "open" }.map { asked ->
    val what = listOf(asked.requestedPeople.joinToString(", ") { it.displayName }, asked.note).filter { it.isNotBlank() }
    "Waiting for an answer: ${what.joinToString(" · ").ifEmpty { "helpers" }}"
}

/** Who can join the team of [candidates]: those asked for first, as they are ticked; never the main assignee. */
internal fun MaintenanceHelperRequest.peopleToOffer(candidates: List<MaintenancePerson>, mainAssigneeId: String?): List<MaintenancePerson> {
    val asked = requestedPeople.map { it.participantId }.toSet()
    return candidates.filter { it.participantId != mainAssigneeId }.sortedByDescending { it.participantId in asked }
}

/** Opens a card, or the list with null. "This task card ..." above the page is about the card before this one. */
internal fun AppUiState.withMaintenanceCard(assignmentId: String?): AppUiState {
    val current = maintenance ?: return this
    return copy(
        maintenance = current.copy(selectedAssignmentId = assignmentId, askedForId = null, candidatesError = null),
        error = error.takeIf { assignmentId == null },
    )
}

/** A change was saved; only one sent from a dialog closes the dialog. */
internal fun MaintenanceUiState.saved(updated: MaintenanceAssignment?, inForm: Boolean): MaintenanceUiState =
    (updated?.let { if (it.status == "cancelled") withoutAssignment(it.id) else withAssignment(it) } ?: this).copy(
        saving = false,
        saveError = null,
        formSaves = if (inForm) formSaves + 1 else formSaves,
    )

/** The team no longer has it: gone at once, and its page closes. */
private fun MaintenanceUiState.withoutAssignment(id: String): MaintenanceUiState = copy(
    overview = overview?.copy(
        myAssignments = overview.myAssignments.filter { it.id != id },
        managedAssignments = overview.managedAssignments.filter { it.id != id },
        openRequests = overview.openRequests.filter { it.assignmentId != id },
    ),
    selectedAssignmentId = selectedAssignmentId.takeIf { it != id },
)

/** What an open completion form was filled in from. Ticks are not part of it. */
internal fun MaintenanceAssignment.completionShown(): String =
    listOf(status.takeIf { it == "completed" || it == "recorded" || it == "cancelled" }, completedDate, durationMinutes, volunteerCount, repairNotes)
        .joinToString("\n")

/** A manager takes a card back from its team until it is recorded. */
internal fun MaintenanceAssignment.canBeCancelled(isManager: Boolean): Boolean =
    isManager && status != "recorded" && status != "cancelled"

internal fun MaintenanceAssignment.cancelQuestion(): String =
    if (congregationId != null) {
        "${congregationName ?: "The other congregation"} no longer has it."
    } else {
        "$mainAssigneeName and the helpers no longer see it."
    }

/** Who has a card of the Due list that is not done yet; null when it can be given out. */
internal fun MaintenanceDueCard.whoHasIt(): String? =
    if (assignmentId == null) null else "${assignedTo ?: "Somebody"} has this card"

/** Somebody else changed or removed it first, so the page shows something old and is read again. */
internal fun maintenanceChangedMeanwhile(failure: Throwable): Boolean =
    failure is ApiException && (failure.status == 409 || failure.status == 404)

/**
 * Why WordPress refused a change of Maintenance, in its own words: they name the person, the month
 * or what changed meanwhile. Null for every other failure. Its codes are general ones
 * ("clm_stale_version"), so [ApiException.userMessage] can't tell that they are about a task card.
 */
internal fun maintenanceRefusal(failure: Throwable): String? = (failure as? ApiException)
    ?.takeIf { it.status in setOf(400, 403, 404, 409, 422) && it.code.startsWith("clm_") && !it.code.startsWith("clm_mobile_") }
    ?.message
    ?.takeIf { it.isNotBlank() && it != NO_SERVER_MESSAGE }

/** What somebody reported: "1 January 2027 · 30 minutes · 3 volunteers · The hinge needs oil." */
internal fun MaintenanceAssignment.completionText(): String = listOfNotNull(
    completedDate?.let { day -> runCatching { LocalDate.parse(day).format(DateTimeFormatter.ofPattern("d MMMM yyyy", Locale.getDefault())) }.getOrDefault(day) },
    durationMinutes?.let { if (it == 1) "1 minute" else "$it minutes" },
    volunteerCount?.let { if (it == 1) "1 volunteer" else "$it volunteers" },
    repairNotes.takeIf { it.isNotBlank() },
).joinToString(" · ")

/** "October 2026" for "2026-10"; anything else as it came. */
internal fun maintenanceMonthLabel(month: String): String =
    runCatching { YearMonth.parse(month).format(DateTimeFormatter.ofPattern("MMMM yyyy", Locale.getDefault())) }
        .getOrDefault(month)

/** The month a card on the Due list was planned for: "Overdue: October 2026" or "Due: December 2026". */
internal fun maintenanceDueText(card: MaintenanceDueCard): String =
    "${if (card.overdue) "Overdue" else "Due"}: ${maintenanceMonthLabel(card.plannedMonth())}"

/** The planned month an assignment from the Due list is for: the overdue one before this month's. */
internal fun MaintenanceDueCard.plannedMonth(): String = dueMonth ?: scheduledMonth

/** The revision a skip sends: the due card's own, or the one of the same card in the plan. */
internal fun MaintenanceOverview.cardRevision(card: MaintenanceDueCard): Int? =
    card.rowVersion ?: cards.firstOrNull { it.id == card.cardId }?.rowVersion

/**
 * Whether the ticks can still be changed. Once a card is completed only a manager may, until it
 * is recorded. WordPress decides; this also closes them while an older answer is on the screen.
 */
internal fun MaintenanceAssignment.ticksOpen(isManager: Boolean): Boolean = canTickChecklist && when (status) {
    "recorded", "cancelled" -> false
    "completed" -> isManager
    else -> true
}

package za.org.congregationassistant.ui.screens

import androidx.compose.foundation.layout.Column
import androidx.compose.foundation.layout.fillMaxWidth
import androidx.compose.foundation.selection.selectableGroup
import androidx.compose.material3.AlertDialog
import androidx.compose.material3.MaterialTheme
import androidx.compose.material3.OutlinedTextField
import androidx.compose.material3.Text
import androidx.compose.material3.TextButton
import androidx.compose.runtime.Composable
import androidx.compose.runtime.getValue
import androidx.compose.runtime.key
import androidx.compose.runtime.mutableIntStateOf
import androidx.compose.runtime.mutableStateOf
import androidx.compose.runtime.saveable.rememberSaveable
import androidx.compose.runtime.setValue
import androidx.compose.ui.Modifier
import androidx.compose.ui.platform.testTag
import java.time.LocalDate
import java.time.ZoneId
import java.time.format.DateTimeFormatter
import java.util.Locale
import za.org.congregationassistant.data.TerritoryCardSummary
import za.org.congregationassistant.data.TerritoryIssueInput
import za.org.congregationassistant.data.TerritoryPublisherOption
import za.org.congregationassistant.data.TerritoryRequest
import za.org.congregationassistant.data.TerritoryReturnInput
import za.org.congregationassistant.data.TerritoryServantCardState
import za.org.congregationassistant.data.TerritoryServantState
import za.org.congregationassistant.ui.TerritoryRecordUiState
import za.org.congregationassistant.ui.components.SectionHeading
import za.org.congregationassistant.ui.components.SelectableChoiceRow
import za.org.congregationassistant.ui.wordPressUtcTime

internal const val TERRITORY_GIVE_OUT_TAG = "territory-give-out"
internal const val TERRITORY_MARK_RETURNED_TAG = "territory-mark-returned"
internal const val TERRITORY_GIVE_OUT_DIALOG_TAG = "territory-give-out-dialog"
internal const val TERRITORY_GIVE_OUT_DATE_TAG = "territory-give-out-date"
internal const val TERRITORY_RETURN_DIALOG_TAG = "territory-return-dialog"
internal const val TERRITORY_RETURN_DATE_TAG = "territory-return-date"
internal const val TERRITORY_RECORD_BUTTON_TAG = "territory-record-button"
internal const val TERRITORY_RECORD_DIALOG_TAG = "territory-record-dialog"
internal const val TERRITORY_RECORD_SHARE_TAG = "territory-record-share"
internal const val TERRITORY_RECORD_CANCEL_TAG = "territory-record-cancel"
internal const val PERSONAL_TERRITORY_REQUEST_DIALOG_TAG = "personal-territory-request-dialog"
internal const val PERSONAL_TERRITORY_RETURN_DIALOG_TAG = "personal-territory-return-dialog"
internal const val PERSONAL_TERRITORY_RETURN_DATE_TAG = "personal-territory-return-date"

/** WordPress keeps the circuit overseer's name in territory_assignments.overseer_name, varchar(190). */
private const val CIRCUIT_OVERSEER_NAME_LIMIT = 190

private val TERRITORY_DATE_PATTERN = Regex("\\d{4}-\\d{2}-\\d{2}")

/**
 * Who has a card, as its row and its page say: "Out: Group 1 since 2 Nov 2029",
 * "Out: circuit overseer Brother Visiting since 15 Dec 2029", "Available", or
 * "Not given out by a group" for a card no service group is responsible for.
 */
internal fun territoryServantCardStatus(
    state: TerritoryServantCardState,
    locale: Locale = Locale.getDefault(),
): String {
    val holder = state.holder
    if (holder != null) {
        val who = when {
            holder.isYou -> "you"
            holder.type == "circuit_overseer" -> holder.name?.let { "circuit overseer $it" } ?: "circuit overseer"
            holder.type == "group" -> holder.name ?: "the group"
            holder.type == "publisher" -> holder.name ?: "a publisher"
            else -> holder.name ?: "an overseer"
        }
        return holder.since?.let { "Out: $who since ${territoryShortDate(it, locale)}" } ?: "Out: $who"
    }
    return when {
        state.groupId == null -> "Not given out by a group"
        state.issuable -> "Available"
        else -> "Not available to give out"
    }
}

/** "2 Nov 2029"; anything that isn't a date is shown as it is. */
internal fun territoryShortDate(value: String, locale: Locale = Locale.getDefault()): String = try {
    LocalDate.parse(value).format(DateTimeFormatter.ofPattern("d MMM yyyy", locale))
} catch (_: Exception) {
    value
}

/**
 * The cards a territory servant can choose for a request that names none, in list order: free
 * cards of the request's own group, or, for a publisher's own request, every free card the
 * servant may give out (WordPress gives that publisher any group's card, as when a card is
 * given out directly). Empty for a request that already names its card.
 */
internal fun freeCardsForRequest(servant: TerritoryServantState, request: TerritoryRequest): List<TerritoryCardSummary> {
    if (request.territoryId != null) return emptyList()
    val anyGroup = request.participantId != null
    return servant.portfolio.cards.filter { card ->
        servant.cardState(card.territoryId)?.let { it.issuable && (anyGroup || it.groupId == request.groupId) } == true
    }
}

/** What the approval says when [request], which names no card, has none to choose from. */
internal fun noFreeCardMessage(request: TerritoryRequest): String =
    if (request.participantId != null) {
        "No free card to give out. Choose one in WordPress."
    } else {
        "No free card for this group. Choose one in WordPress."
    }

/**
 * What is wrong with a date typed for giving out or returning a card, or null when it is fine:
 * a real date, not after the congregation's [today], and not before [notBefore] (the day the
 * card went out) when given.
 */
internal fun territoryServantDateProblem(
    value: String,
    today: String,
    notBefore: String? = null,
    locale: Locale = Locale.getDefault(),
): String? {
    val text = value.trim()
    val date = if (TERRITORY_DATE_PATTERN.matches(text)) runCatching { LocalDate.parse(text) }.getOrNull() else null
    if (date == null) return "Enter the date as YYYY-MM-DD."
    val latest = runCatching { LocalDate.parse(today) }.getOrNull()
    if (latest != null && date.isAfter(latest)) return "The date can't be later than today."
    val earliest = notBefore?.let { runCatching { LocalDate.parse(it) }.getOrNull() }
    if (earliest != null && date.isBefore(earliest)) {
        return "The date can't be before the card went out on ${territoryShortDate(notBefore, locale)}."
    }
    return null
}

/**
 * Why a territory servant can't approve [request], which names its card, or null when it can:
 * the card must be free to give out and still be the request's group's. Decline always works.
 * A request that names no card is approved by choosing one of [freeCardsForRequest].
 */
internal fun territoryRequestApprovalBlock(servant: TerritoryServantState, request: TerritoryRequest): String? {
    val territoryId = request.territoryId ?: return null
    val number = request.territoryNumber
        ?: servant.portfolio.cards.firstOrNull { it.territoryId == territoryId }?.number
    val card = number?.let { "Territory $it" } ?: "This card"
    val state = servant.cardState(territoryId)
    return when {
        state?.holder != null -> "$card is out. Decline it, or mark the card returned first."
        state == null || !state.issuable -> "$card can't be given out now. Decline it."
        state.groupId != request.groupId -> "$card now belongs to another group. Decline it."
        else -> null
    }
}

/**
 * The congregation's own day, "yyyy-MM-dd", for a request time WordPress sends in UTC
 * ("2029-12-30 23:30:00"), in the site's [timeZone] with the offset that applied at that moment,
 * so daylight saving moves it correctly. Without a zone (any phone but a territory servant's),
 * or with one this phone's java.time doesn't know, the UTC day as before.
 */
internal fun territoryRequestDay(timestamp: String, timeZone: String?): String {
    val zone = timeZone?.let { runCatching { ZoneId.of(it) }.getOrNull() } ?: return timestamp.take(10)
    return runCatching { wordPressUtcTime(timestamp, zone)?.toLocalDate()?.toString() }
        .getOrNull()
        ?: timestamp.take(10)
}

/**
 * Give a card out: to its own group or to the circuit overseer, on a date up to today.
 * Giving it to a named overseer stays in WordPress.
 */
@Composable
internal fun TerritoryGiveOutDialog(
    card: TerritoryCardSummary,
    /** The card's own group, or null when no service group has it: then only the circuit overseer. */
    groupLabel: String?,
    today: String,
    actionSaving: Boolean,
    onDismiss: () -> Unit,
    onConfirm: (TerritoryIssueInput) -> Unit,
    publishers: List<TerritoryPublisherOption> = emptyList(),
    serverError: String? = null,
    onClearError: () -> Unit = {},
) {
    // What is typed is only found again for the same card: FieldServiceMeetingDialogs.kt says why.
    key(card.territoryId) {
        var assigneeType by rememberSaveable(card.territoryId) {
            mutableStateOf(if (groupLabel != null) "group" else "circuit_overseer")
        }
        var circuitName by rememberSaveable(card.territoryId) { mutableStateOf("") }
        var selectedPublisherId by rememberSaveable(card.territoryId) { mutableStateOf("") }
        var date by rememberSaveable(card.territoryId) { mutableStateOf(today) }
        var validationError by rememberSaveable(card.territoryId) { mutableStateOf<String?>(null) }
        val activePublisherId = selectedPublisherId.takeIf { id -> publishers.any { it.id == id } }.orEmpty()
        val activeError = validationError ?: serverError
        val errorTitle = if (validationError != null) "Check the card" else "Could not give out"
        TerritoryLazyActionDialog(
            dialogTag = TERRITORY_GIVE_OUT_DIALOG_TAG,
            title = "Give out territory ${card.number}",
            subtitle = "Giving a card to a named overseer stays in WordPress.",
            dismissOnClickOutside = false,
            actionSaving = actionSaving,
            activeError = activeError,
            errorTitle = errorTitle,
            hasServerError = serverError != null,
            confirmLabel = "Give out",
            onConfirm = {
                val problem = territoryServantDateProblem(date, today)
                    ?: "Enter the circuit overseer's name.".takeIf {
                        assigneeType == "circuit_overseer" && circuitName.isBlank()
                    }
                    ?: "Choose a publisher.".takeIf {
                        assigneeType == "publisher" && activePublisherId.isBlank()
                    }
                if (problem != null) {
                    validationError = problem
                    return@TerritoryLazyActionDialog
                }
                validationError = null
                onClearError()
                onConfirm(
                    TerritoryIssueInput(
                        territoryId = card.territoryId,
                        assigneeType = assigneeType,
                        circuitOverseerName = circuitName.trim().takeIf { assigneeType == "circuit_overseer" },
                        dateAssigned = date.trim(),
                        participantId = activePublisherId.takeIf { assigneeType == "publisher" },
                    ),
                )
            },
            onDismiss = onDismiss,
        ) {
            item { SectionHeading("Give to") }
            item {
                Column(modifier = Modifier.selectableGroup()) {
                    if (groupLabel != null) {
                        SelectableChoiceRow(
                            title = groupLabel,
                            explanation = "The card's own group",
                            selected = assigneeType == "group",
                            enabled = !actionSaving,
                            onSelect = {
                                assigneeType = "group"
                                validationError = null
                                onClearError()
                            },
                        )
                    }
                    if (publishers.isNotEmpty()) {
                        SelectableChoiceRow(
                            title = "Publisher",
                            explanation = "Check out directly to an active publisher",
                            selected = assigneeType == "publisher",
                            enabled = !actionSaving,
                            onSelect = {
                                assigneeType = "publisher"
                                validationError = null
                                onClearError()
                            },
                        )
                    }
                    SelectableChoiceRow(
                        title = "Circuit overseer",
                        explanation = "Record the visiting circuit overseer by name",
                        selected = assigneeType == "circuit_overseer",
                        enabled = !actionSaving,
                        onSelect = {
                            assigneeType = "circuit_overseer"
                            validationError = null
                            onClearError()
                        },
                    )
                }
            }
            if (assigneeType == "publisher" && publishers.isNotEmpty()) {
                item { SectionHeading("Publisher") }
                item {
                    Column(modifier = Modifier.selectableGroup()) {
                        publishers.forEach { pub ->
                            SelectableChoiceRow(
                                title = pub.name,
                                explanation = null,
                                selected = activePublisherId == pub.id,
                                enabled = !actionSaving,
                                onSelect = {
                                    selectedPublisherId = pub.id
                                    validationError = null
                                    onClearError()
                                },
                            )
                        }
                    }
                }
            }
            if (assigneeType == "circuit_overseer") {
                item {
                    OutlinedTextField(
                        value = circuitName,
                        onValueChange = { value ->
                            circuitName = value.take(CIRCUIT_OVERSEER_NAME_LIMIT)
                            validationError = null
                            onClearError()
                        },
                        enabled = !actionSaving,
                        label = { Text("Circuit overseer's name") },
                        singleLine = true,
                        modifier = Modifier.fillMaxWidth(),
                    )
                }
            }
            item {
                val dateBounds = territoryDateBounds(today = today)
                val selectedDate = runCatching { LocalDate.parse(date.trim()) }.getOrNull()
                SecureDatePickerField(
                    label = "Date given out",
                    date = selectedDate,
                    earliest = dateBounds.start,
                    latest = dateBounds.endInclusive,
                    enabled = !actionSaving,
                    labelIsHeading = false,
                    buttonTestTag = TERRITORY_GIVE_OUT_DATE_TAG,
                    defaultSelected = dateBounds.endInclusive,
                    onPick = { picked ->
                        date = picked.toString()
                        validationError = null
                        onClearError()
                    },
                )
            }
        }
    }
}

/** Mark a card returned, on a date up to today and not before it went out. */
@Composable
internal fun TerritoryReturnDialog(
    card: TerritoryCardSummary,
    state: TerritoryServantCardState,
    today: String,
    actionSaving: Boolean,
    onDismiss: () -> Unit,
    onConfirm: (TerritoryReturnInput) -> Unit,
    serverError: String? = null,
    onClearError: () -> Unit = {},
) {
    // What is typed is only found again for the same card: FieldServiceMeetingDialogs.kt says why.
    key(card.territoryId) {
        var date by rememberSaveable(card.territoryId) { mutableStateOf(today) }
        var validationError by rememberSaveable(card.territoryId) { mutableStateOf<String?>(null) }
        val since = state.holder?.since
        val activeError = validationError ?: serverError
        val errorTitle = if (validationError != null) "Check the date" else "Could not mark returned"
        TerritoryActionDialog(
            dialogTag = TERRITORY_RETURN_DIALOG_TAG,
            title = "Mark territory ${card.number} returned",
            subtitle = "${territoryServantCardStatus(state)}. Once it is returned, the card can be given out again.",
            dismissOnClickOutside = false,
            actionSaving = actionSaving,
            activeError = activeError,
            errorTitle = errorTitle,
            hasServerError = serverError != null,
            confirmLabel = "Mark returned",
            onConfirm = {
                val problem = territoryServantDateProblem(date, today, notBefore = since)
                if (problem != null) {
                    validationError = problem
                    return@TerritoryActionDialog
                }
                validationError = null
                onClearError()
                onConfirm(TerritoryReturnInput(territoryId = card.territoryId, dateCompleted = date.trim()))
            },
            onDismiss = onDismiss,
        ) {
            val dateBounds = territoryDateBounds(today = today, notBefore = since)
            val selectedDate = runCatching { LocalDate.parse(date.trim()) }.getOrNull()
            SecureDatePickerField(
                label = "Date returned",
                date = selectedDate,
                earliest = dateBounds.start,
                latest = dateBounds.endInclusive,
                enabled = !actionSaving,
                labelIsHeading = false,
                buttonTestTag = TERRITORY_RETURN_DATE_TAG,
                defaultSelected = dateBounds.endInclusive,
                onPick = { picked ->
                    date = picked.toString()
                    validationError = null
                    onClearError()
                },
            )
        }
    }
}

/**
 * Share one service year's S-13 territory record as a PDF. WordPress makes it, the same
 * one its territory record export makes, and the phone's share sheet sends it on. Cancel
 * works while it is being prepared too, and then nothing is shared.
 */
@Composable
internal fun TerritoryRecordDialog(
    state: TerritoryRecordUiState,
    serviceYears: List<Int>,
    currentServiceYear: Int,
    onShare: (serviceYear: Int) -> Unit,
    onDismiss: () -> Unit,
) {
    var chosen by rememberSaveable { mutableIntStateOf(currentServiceYear) }
    val year = chosen.takeIf { it in serviceYears } ?: serviceYears.firstOrNull() ?: currentServiceYear
    AlertDialog(
        onDismissRequest = onDismiss,
        modifier = Modifier.testTag(TERRITORY_RECORD_DIALOG_TAG),
        // A stray tap outside never stops a PDF being prepared; Cancel and Back do.
        properties = secureDialogProperties(dismissOnClickOutside = !state.busy),
        title = {
            SecureDialogWindow()
            Text("S-13 territory record")
        },
        text = {
            ScrollingDialogBody(problem = state.error, problemTitle = "Not shared") {
                SectionHeading("Service year")
                Column(modifier = Modifier.selectableGroup()) {
                    serviceYears.forEach { option ->
                        // The year alone: WordPress decides which month a service year starts in.
                        SelectableChoiceRow(
                            title = "Service year $option",
                            explanation = null,
                            selected = option == year,
                            enabled = !state.busy,
                            onSelect = { chosen = option },
                        )
                    }
                }
                Text(
                    "A PDF of who had each card in service year $year, and when it went out and came back.",
                    style = MaterialTheme.typography.bodyMedium,
                )
            }
        },
        confirmButton = {
            TextButton(
                enabled = !state.busy,
                onClick = { onShare(year) },
                modifier = Modifier.testTag(TERRITORY_RECORD_SHARE_TAG),
            ) { Text(if (state.busy) "Preparing…" else "Share PDF") }
        },
        dismissButton = {
            TextButton(onClick = onDismiss, modifier = Modifier.testTag(TERRITORY_RECORD_CANCEL_TAG)) { Text("Cancel") }
        },
    )
}

@Composable
internal fun PersonalTerritoryRequestDialog(
    actionSaving: Boolean,
    onDismiss: () -> Unit,
    onSubmit: (note: String?) -> Unit,
    serverError: String? = null,
    onClearError: () -> Unit = {},
) {
    var note by rememberSaveable { mutableStateOf("") }
    FormAlertDialog(
        onDismissRequest = { if (!actionSaving) onDismiss() },
        dismissOnClickOutside = !actionSaving,
        modifier = Modifier.testTag(PERSONAL_TERRITORY_REQUEST_DIALOG_TAG),
        title = { Text("Request a personal territory") },
        text = {
            ScrollingDialogBody(problem = serverError, problemTitle = "Request not sent") {
                Text(
                    "Your Territory Servant will assign an available card to you.",
                    style = MaterialTheme.typography.bodyMedium,
                )
                OutlinedTextField(
                    value = note,
                    onValueChange = { value ->
                        note = value.take(240)
                        onClearError()
                    },
                    enabled = !actionSaving,
                    label = { Text("Note (optional)") },
                    singleLine = true,
                    modifier = Modifier.fillMaxWidth(),
                )
            }
        },
        confirmButton = {
            TextButton(
                enabled = !actionSaving,
                onClick = {
                    onClearError()
                    onSubmit(note.trim().takeIf(String::isNotEmpty))
                },
            ) {
                Text(
                    when {
                        actionSaving -> "Sending…"
                        serverError != null -> "Try again"
                        else -> "Send request"
                    },
                )
            }
        },
        dismissButton = {
            TextButton(enabled = !actionSaving, onClick = onDismiss) { Text("Cancel") }
        },
    )
}

@Composable
internal fun PersonalTerritoryReturnDialog(
    territoryNumber: Int,
    dateAssigned: String,
    today: String,
    actionSaving: Boolean,
    onDismiss: () -> Unit,
    onConfirm: (dateCompleted: String) -> Unit,
    serverError: String? = null,
    onClearError: () -> Unit = {},
) {
    // What is typed is only found again for the same card: FieldServiceMeetingDialogs.kt says why.
    key(territoryNumber) {
        var date by rememberSaveable(territoryNumber) { mutableStateOf(today) }
        var validationError by rememberSaveable(territoryNumber) { mutableStateOf<String?>(null) }
        val activeError = validationError ?: serverError
        val errorTitle = if (validationError != null) "Check the date" else "Not returned"
        FormAlertDialog(
            onDismissRequest = { if (!actionSaving) onDismiss() },
            dismissOnClickOutside = !actionSaving,
            modifier = Modifier.testTag(PERSONAL_TERRITORY_RETURN_DIALOG_TAG),
            title = { Text("Return territory $territoryNumber") },
            text = {
                ScrollingDialogBody(problem = activeError, problemTitle = errorTitle) {
                    Text(
                        "Record the date you finished working this territory card.",
                        style = MaterialTheme.typography.bodyMedium,
                    )
                    val dateBounds = territoryDateBounds(today = today, notBefore = dateAssigned)
                    val selectedDate = runCatching { LocalDate.parse(date.trim()) }.getOrNull()
                    SecureDatePickerField(
                        label = "Date completed",
                        date = selectedDate,
                        earliest = dateBounds.start,
                        latest = dateBounds.endInclusive,
                        enabled = !actionSaving,
                        labelIsHeading = false,
                        buttonTestTag = PERSONAL_TERRITORY_RETURN_DATE_TAG,
                        defaultSelected = dateBounds.endInclusive,
                        onPick = { picked ->
                            date = picked.toString()
                            validationError = null
                            onClearError()
                        },
                    )
                }
            },
            confirmButton = {
                TextButton(
                    enabled = !actionSaving,
                    onClick = {
                        val problem = territoryServantDateProblem(date, today, notBefore = dateAssigned)
                        if (problem != null) {
                            validationError = problem
                            return@TextButton
                        }
                        validationError = null
                        onClearError()
                        onConfirm(date.trim())
                    },
                ) {
                    Text(
                        when {
                            actionSaving -> "Returning…"
                            serverError != null -> "Try again"
                            else -> "Return card"
                        },
                    )
                }
            },
            dismissButton = {
                TextButton(enabled = !actionSaving, onClick = onDismiss) { Text("Cancel") }
            },
        )
    }
}


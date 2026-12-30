package za.org.congregationassistant.ui.screens

import androidx.compose.foundation.layout.Arrangement
import androidx.compose.foundation.layout.Column
import androidx.compose.foundation.layout.PaddingValues
import androidx.compose.foundation.layout.fillMaxSize
import androidx.compose.foundation.layout.fillMaxWidth
import androidx.compose.foundation.layout.heightIn
import androidx.compose.foundation.layout.padding
import androidx.compose.foundation.lazy.LazyColumn
import androidx.compose.foundation.lazy.items
import androidx.compose.material3.AlertDialog
import androidx.compose.material3.Button
import androidx.compose.material3.ButtonDefaults
import androidx.compose.material3.MaterialTheme
import androidx.compose.material3.OutlinedButton
import androidx.compose.material3.Text
import androidx.compose.material3.TextButton
import androidx.compose.runtime.Composable
import androidx.compose.runtime.getValue
import androidx.compose.runtime.mutableStateOf
import androidx.compose.runtime.remember
import androidx.compose.runtime.saveable.rememberSaveable
import androidx.compose.runtime.setValue
import androidx.compose.ui.Modifier
import androidx.compose.ui.platform.testTag
import androidx.compose.ui.semantics.contentDescription
import androidx.compose.ui.semantics.heading
import androidx.compose.ui.semantics.semantics
import androidx.compose.ui.text.font.FontWeight
import java.time.LocalDate
import za.org.congregationassistant.data.OwnAssignments
import za.org.congregationassistant.data.OwnWitnessingShift
import za.org.congregationassistant.data.PublicWitnessingShift
import za.org.congregationassistant.data.WitnessingShiftKey
import za.org.congregationassistant.ui.PublicWitnessingFilter
import za.org.congregationassistant.ui.PublicWitnessingUiState
import za.org.congregationassistant.ui.WitnessingQuestion
import za.org.congregationassistant.ui.components.AppCard
import za.org.congregationassistant.ui.components.AppPullToRefreshBox
import za.org.congregationassistant.ui.components.ChoiceSwitcher
import za.org.congregationassistant.ui.components.InfoPanel
import za.org.congregationassistant.ui.components.InfoPanelSeverity
import za.org.congregationassistant.ui.components.SectionHeading
import za.org.congregationassistant.ui.components.StatusBadge
import za.org.congregationassistant.ui.components.StatusKind
import za.org.congregationassistant.ui.theme.Dimens
import za.org.congregationassistant.ui.witnessingShiftText
import za.org.congregationassistant.ui.witnessingShiftsShown

internal const val PUBLIC_WITNESSING_PULL_TO_REFRESH_TAG = "public-witnessing-pull-to-refresh"
internal const val WITNESSING_SHIFT_TAG = "public-witnessing-shift"
internal const val WITNESSING_QUESTION_TAG = "public-witnessing-question"
internal const val OVERVIEW_WITNESSING_SHIFT_TAG = "overview-witnessing-shift"
internal const val WITNESSING_AWAY_TEXT = "Your away dates include this day."

internal fun witnessingPlacesText(freePlaces: Int): String = when {
    freePlaces <= 0 -> "Full"
    freePlaces == 1 -> "1 free place"
    else -> "$freePlaces free places"
}

/** Said above every Book button: the names on a shift are shown to the others who may book it. */
internal const val WITNESSING_NAME_SEEN_TEXT = "Other approved publishers will see your name."

/** Who else is on a shift, when WordPress sends the names; null shows nothing. */
internal fun witnessingNamesText(shift: PublicWitnessingShift): String? {
    val names = shift.names ?: return null
    return when {
        names.isNotEmpty() -> "${if (shift.booked) "With" else "Booked:"} ${names.joinToString(", ")}"
        shift.booked -> "Nobody else is booked yet."
        else -> null
    }
}

/** Why a shift has no button; null when it has one, or when its places say it is full. */
internal fun witnessingBlockedText(shift: PublicWitnessingShift): String? = when {
    shift.booked -> "This shift has started.".takeUnless { shift.canCancel }
    shift.canBook -> null
    shift.overlapsOwn -> "You have another shift at this time."
    shift.freePlaces > 0 -> "This shift has started."
    else -> null
}

/** What the page asks: title, text and the button that goes on. */
internal data class WitnessingQuestionText(val title: String, val text: String, val confirm: String)

internal fun witnessingQuestionText(
    question: WitnessingQuestion,
    shift: PublicWitnessingShift,
    lateNoticeHours: Int,
): WitnessingQuestionText {
    val which = "${witnessingShiftText(shift, friendlyDate(shift.date))}."
    return when (question) {
        is WitnessingQuestion.BookWhileAway -> WitnessingQuestionText(
            title = "Book during your away dates?",
            text = "$which\n\n$WITNESSING_AWAY_TEXT You can still book the shift.",
            confirm = "Book anyway",
        )
        is WitnessingQuestion.Cancel -> WitnessingQuestionText(
            title = "Cancel your booking?",
            text = if (shift.lateToCancel) {
                "$which\n\nThe shift starts in less than $lateNoticeHours hours. The Service Overseer and the " +
                    "Coordinator will be told that your place is free."
            } else {
                which
            },
            confirm = "Cancel my booking",
        )
    }
}

/** More > Public witnessing: a publisher approved for it books places on shifts, and cancels their own. */
@Composable
internal fun PublicWitnessingScreen(
    state: PublicWitnessingUiState?,
    onRefresh: () -> Unit,
    onBook: (WitnessingShiftKey) -> Unit,
    onCancel: (WitnessingShiftKey) -> Unit,
    onConfirm: (WitnessingQuestion) -> Unit,
    onDismiss: () -> Unit,
) {
    var filter by rememberSaveable { mutableStateOf(PublicWitnessingFilter.ALL) }
    val bundle = state?.bundle
    val shown = remember(bundle, filter) { witnessingShiftsShown(bundle?.shifts.orEmpty(), filter).groupBy { it.date } }
    val loading = state?.loading ?: true
    AppPullToRefreshBox(
        isRefreshing = loading,
        onRefresh = { if (!loading) onRefresh() },
        modifier = Modifier
            .fillMaxSize()
            .testTag(PUBLIC_WITNESSING_PULL_TO_REFRESH_TAG),
    ) {
        LazyColumn(
            modifier = Modifier.fillMaxSize(),
            contentPadding = PaddingValues(horizontal = Dimens.screenPadding, vertical = Dimens.screenPaddingVertical),
            verticalArrangement = Arrangement.spacedBy(Dimens.listSpacing),
        ) {
            state?.loadError?.let { problem ->
                item(key = "load-error") {
                    InfoPanel(
                        title = "Couldn’t load the shifts",
                        message = problem,
                        severity = InfoPanelSeverity.Error,
                        live = true,
                        extraContent = { TextButton(onClick = onRefresh, enabled = !loading) { Text("Try again") } },
                    )
                }
            }
            if (bundle == null) {
                if (state?.loadError == null) {
                    item(key = "loading") { Text("Loading public witnessing shifts…", style = MaterialTheme.typography.bodyLarge) }
                }
                return@LazyColumn
            }
            item(key = "filter") {
                ChoiceSwitcher(
                    options = PublicWitnessingFilter.entries.map(PublicWitnessingFilter::label),
                    selectedIndex = filter.ordinal,
                    onSelect = { filter = PublicWitnessingFilter.entries[it] },
                )
            }
            if (shown.isEmpty()) {
                item(key = "empty") {
                    Text(
                        when (filter) {
                            PublicWitnessingFilter.ALL -> "There are no shifts in the next four weeks."
                            PublicWitnessingFilter.FREE -> "There is no shift with a free place you can book."
                            PublicWitnessingFilter.MINE -> "You have not booked a shift."
                        },
                        style = MaterialTheme.typography.bodyLarge,
                    )
                }
            }
            shown.forEach { (date, shifts) ->
                item(key = "day:$date") {
                    SectionHeading(friendlyDate(date), modifier = Modifier.padding(top = Dimens.spaceSm))
                }
                items(shifts, key = { "shift:${it.shiftId}:${it.date}" }) { shift ->
                    WitnessingShiftCard(
                        shift = shift,
                        busy = state.busy,
                        onBook = { onBook(shift.key) },
                        onCancel = { onCancel(shift.key) },
                    )
                }
            }
        }
    }
    val question = state?.question ?: return
    val asked = bundle?.shift(question.key) ?: return
    WitnessingQuestionDialog(
        question = question,
        text = witnessingQuestionText(question, asked, bundle.lateNoticeHours),
        onConfirm = { onConfirm(question) },
        onDismiss = onDismiss,
    )
}

@Composable
private fun WitnessingShiftCard(
    shift: PublicWitnessingShift,
    busy: WitnessingShiftKey?,
    onBook: () -> Unit,
    onCancel: () -> Unit,
) {
    AppCard(
        modifier = Modifier.testTag(WITNESSING_SHIFT_TAG),
        verticalArrangement = Arrangement.spacedBy(Dimens.spaceMd),
    ) {
        Column(
            modifier = Modifier
                .fillMaxWidth()
                .semantics(mergeDescendants = true) {},
            verticalArrangement = Arrangement.spacedBy(Dimens.spaceXs),
        ) {
            Text(
                "${shift.startTime}–${shift.endTime}",
                style = MaterialTheme.typography.labelLarge,
                color = MaterialTheme.colorScheme.primary,
            )
            Text(
                shift.locationName,
                style = MaterialTheme.typography.titleMedium,
                fontWeight = FontWeight.Bold,
                modifier = Modifier.semantics { heading() },
            )
            shift.locationAddress?.let { Text(it, style = MaterialTheme.typography.bodyMedium) }
            if (shift.booked) {
                StatusBadge(kind = StatusKind.Active, label = "You are booked")
            } else {
                StatusBadge(
                    kind = if (shift.freePlaces > 0) StatusKind.Today else StatusKind.Neutral,
                    label = witnessingPlacesText(shift.freePlaces),
                )
            }
            shift.groupName?.let { Text("Only for $it", style = MaterialTheme.typography.bodyMedium) }
            listOfNotNull(shift.locationNotes, shift.shiftNotes).forEach { notes ->
                Text(notes, style = MaterialTheme.typography.bodyMedium, color = MaterialTheme.colorScheme.onSurfaceVariant)
            }
            witnessingNamesText(shift)?.let { Text(it, style = MaterialTheme.typography.bodyMedium) }
            if (shift.booked && shift.freePlaces > 0) {
                Text(witnessingPlacesText(shift.freePlaces), style = MaterialTheme.typography.bodyMedium)
            }
            if (shift.away) StatusBadge(kind = StatusKind.NeedsReview, label = WITNESSING_AWAY_TEXT)
            witnessingBlockedText(shift)?.let {
                Text(it, style = MaterialTheme.typography.bodyMedium, color = MaterialTheme.colorScheme.onSurfaceVariant)
            }
        }
        val sending = busy == shift.key
        val which = witnessingShiftText(shift, friendlyDate(shift.date))
        val button = Modifier
            .fillMaxWidth()
            .heightIn(min = Dimens.buttonHeight)
        when {
            shift.canCancel -> OutlinedButton(
                onClick = onCancel,
                enabled = busy == null,
                modifier = button.semantics { contentDescription = "Cancel my booking: $which" },
            ) { Text(if (sending) "Cancelling…" else "Cancel my booking") }
            shift.canBook -> Column(verticalArrangement = Arrangement.spacedBy(Dimens.spaceXs)) {
                Text(
                    WITNESSING_NAME_SEEN_TEXT,
                    style = MaterialTheme.typography.bodySmall,
                    color = MaterialTheme.colorScheme.onSurfaceVariant,
                )
                Button(
                    onClick = onBook,
                    enabled = busy == null,
                    modifier = button.semantics { contentDescription = "Book this shift: $which" },
                ) { Text(if (sending) "Booking…" else "Book this shift") }
            }
        }
    }
}

@Composable
private fun WitnessingQuestionDialog(
    question: WitnessingQuestion,
    text: WitnessingQuestionText,
    onConfirm: () -> Unit,
    onDismiss: () -> Unit,
) {
    AlertDialog(
        onDismissRequest = onDismiss,
        modifier = Modifier.testTag(WITNESSING_QUESTION_TAG),
        properties = secureDialogProperties(),
        title = {
            SecureDialogWindow()
            Text(text.title)
        },
        text = { Text(text.text) },
        confirmButton = {
            TextButton(
                onClick = onConfirm,
                colors = if (question is WitnessingQuestion.Cancel) {
                    ButtonDefaults.textButtonColors(contentColor = MaterialTheme.colorScheme.error)
                } else {
                    ButtonDefaults.textButtonColors()
                },
            ) { Text(text.confirm) }
        },
        dismissButton = {
            TextButton(onClick = onDismiss) {
                Text(if (question is WitnessingQuestion.Cancel) "Keep my booking" else "Don’t book")
            }
        },
    )
}

/** The shifts this publisher is booked on from [today], by date and, on one day, by the clock. */
internal fun overviewWitnessingShifts(assignments: OwnAssignments?, today: LocalDate?): List<OwnWitnessingShift> {
    today ?: return emptyList()
    return assignments?.witnessingShifts.orEmpty()
        .mapNotNull { shift -> parseScheduleDateOrNull(shift.date)?.let { shift to it } }
        .filterNot { (_, date) -> date.isBefore(today) }
        .sortedWith(compareBy({ it.second }, { it.first.startTime }))
        .map { it.first }
}

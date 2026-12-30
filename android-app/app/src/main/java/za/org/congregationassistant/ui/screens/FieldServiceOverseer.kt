package za.org.congregationassistant.ui.screens

import androidx.compose.foundation.layout.Column
import androidx.compose.foundation.layout.fillMaxWidth
import androidx.compose.foundation.layout.heightIn
import androidx.compose.foundation.selection.selectableGroup
import androidx.compose.material3.MaterialTheme
import androidx.compose.material3.Text
import androidx.compose.material3.TextButton
import androidx.compose.runtime.Composable
import androidx.compose.runtime.getValue
import androidx.compose.runtime.key
import androidx.compose.runtime.mutableIntStateOf
import androidx.compose.runtime.mutableStateOf
import androidx.compose.runtime.remember
import androidx.compose.runtime.saveable.rememberSaveable
import androidx.compose.runtime.setValue
import androidx.compose.ui.Modifier
import androidx.compose.ui.platform.testTag
import androidx.compose.ui.semantics.LiveRegionMode
import androidx.compose.ui.semantics.contentDescription
import androidx.compose.ui.semantics.liveRegion
import androidx.compose.ui.semantics.semantics
import za.org.congregationassistant.data.Clearable
import za.org.congregationassistant.data.FieldServiceDateSave
import za.org.congregationassistant.data.FieldServiceMeeting
import za.org.congregationassistant.data.FieldServiceMeetingsBundle
import za.org.congregationassistant.ui.FieldServiceMeetingDialog
import za.org.congregationassistant.ui.arrangement
import za.org.congregationassistant.ui.components.SectionHeading
import za.org.congregationassistant.ui.components.SelectableChoiceRow
import za.org.congregationassistant.ui.theme.Dimens

/*
 * "Change overseer": another brother for one date of a meeting for field service, for when the
 * brother who has it can't come. Only that date's conductor is sent, so its time and place, the
 * repeating meeting and the order in which brothers take turns all stay as they are: he misses
 * that turn, nobody moves up, and his next one comes when it always would.
 *
 * Each text is one value of "wording.changeOverseer" in
 * contracts/fixtures/mobile-field-service-meetings-v1.json, as WordPress and the web app say it.
 */

internal const val CHANGE_OVERSEER_LABEL = "Change overseer"
internal const val OVERSEER_DATE_HEADING = "Date"
internal const val NEW_OVERSEER_HEADING = "New overseer"
internal const val OVERSEER_MISSING_MESSAGE = "Choose a brother."
internal const val OVERSEER_NO_DATES_MESSAGE = "This meeting has no dates to change in the next six weeks."
internal const val OVERSEER_ONE_DATE_LINE = "Only this date changes. The other dates stay the same."
internal const val OVERSEER_TURNS_LINE = "Only this date changes. The order stays the same, and nobody else’s turn moves."
internal const val OVERSEER_ONE_OFF_LINE = "Only the overseer changes. The time and place stay the same."
internal const val OVERSEER_AWAY_HEADING = "Away on this date"
internal const val OVERSEER_NOTICE_CANCELLED = "That meeting has been cancelled, so its overseer can't be changed."
internal const val OVERSEER_NOTICE_STARTED = "That meeting has already started, so its overseer can't be changed."
internal const val OVERSEER_NOTICE_CART = "That meeting has no overseer to change."
internal const val OVERSEER_NOTICE_FORBIDDEN = "You can't change the overseer for that group's meeting."
internal const val OVERSEER_NOTICE_UNAVAILABLE = "That meeting is outside the next six weeks or no longer takes place, so its overseer can't be changed here."

internal const val CHANGE_OVERSEER_DIALOG_TAG = "field-service-overseer-dialog"
internal const val CHANGE_OVERSEER_NOW_TAG = "field-service-overseer-now"

private fun FieldServiceMeeting.overseerName(): String =
    conductorName?.trim()?.takeIf(String::isNotEmpty) ?: "Name not available"

/** A date in the dialog's list and who has it: "Saturday, 16 January 2027 — Ben Servant (away)". */
internal fun overseerChoiceLine(meeting: FieldServiceMeeting): String {
    val date = friendlyDate(meeting.date)
    return when {
        meeting.conductorParticipantId == null -> "$date — nobody yet"
        meeting.conductorAway -> "$date — ${meeting.overseerName()} (away)"
        else -> "$date — ${meeting.overseerName()}"
    }
}

/** Who has the date now. */
internal fun overseerNowLine(meeting: FieldServiceMeeting): String = when {
    meeting.conductorParticipantId == null -> "Now: nobody yet"
    meeting.conductorAway -> "Now: ${meeting.overseerName()}, who is away that day"
    else -> "Now: ${meeting.overseerName()}"
}

internal fun overseerSavedNotice(name: String, date: String): String = "$name takes the meeting on ${friendlyDate(date)}."

/** Whether another brother can be chosen: not for a cancelled date, and Cart Witnessing has no conductor. */
internal val FieldServiceMeeting.canChangeOverseer: Boolean get() = !cancelled && !cart

/** The dates [dialog] offers: its one date, or those of its repeating meeting that have not started. */
internal fun FieldServiceMeetingsBundle.overseerDates(dialog: FieldServiceMeetingDialog.ChangeOverseer): List<FieldServiceMeeting> =
    meetings.filter { meeting ->
        meeting.canChangeOverseer && canManageMeetingsOf(meeting) &&
            if (dialog.meetingKey != null) meeting.key == dialog.meetingKey else meeting.arrangementId == dialog.arrangementId && !meeting.started
    }

/** Change overseer on the date a notice names ("fsm:{meeting}:{date}"); null when it can't be changed here. */
internal fun FieldServiceMeetingsBundle.overseerDialogFor(noticeTarget: String): FieldServiceMeetingDialog.ChangeOverseer? =
    meetings.firstOrNull { "fsm:${it.arrangementId ?: it.overrideId}:${it.date}" == noticeTarget }
        ?.takeUnless { it.started }
        ?.let { FieldServiceMeetingDialog.ChangeOverseer(it.arrangementId, it.key) }
        ?.takeIf { overseerDates(it).isNotEmpty() }

/** Why a notice's target date cannot open Change overseer, or null when it can. */
internal fun FieldServiceMeetingsBundle.overseerNoticeProblem(noticeTarget: String): String? {
    val meeting = meetings.firstOrNull { "fsm:${it.arrangementId ?: it.overrideId}:${it.date}" == noticeTarget }
        ?: return OVERSEER_NOTICE_UNAVAILABLE
    return when {
        meeting.cancelled -> OVERSEER_NOTICE_CANCELLED
        meeting.started -> OVERSEER_NOTICE_STARTED
        meeting.cart -> OVERSEER_NOTICE_CART
        !canManageMeetingsOf(meeting) -> OVERSEER_NOTICE_FORBIDDEN
        else -> null
    }
}

/** The save that gives [meeting] to another brother: its conductor, and nothing else about the date. */
internal fun overseerSave(meeting: FieldServiceMeeting, participantId: String): FieldServiceDateSave =
    meeting.dateAddress().copy(conductorParticipantId = Clearable(participantId))

/** What the app says once [save] from Change overseer is stored. */
internal fun FieldServiceMeetingsBundle.overseerSavedNotice(meeting: FieldServiceMeeting, save: FieldServiceDateSave): String =
    candidates.firstOrNull { it.id == save.conductorParticipantId?.value }
        ?.let { overseerSavedNotice(it.displayName, meeting.date) }
        ?: "Meeting saved for that date."

/** "Change overseer" on a repeating meeting or on one date. */
@Composable
internal fun ChangeOverseerButton(meetingName: String, enabled: Boolean, onClick: () -> Unit) {
    TextButton(
        onClick = onClick,
        enabled = enabled,
        modifier = Modifier
            .heightIn(min = Dimens.minTouchTarget)
            .semantics { contentDescription = "$CHANGE_OVERSEER_LABEL: $meetingName" },
    ) { Text(CHANGE_OVERSEER_LABEL) }
}

/**
 * Choose the date (opened from a repeating meeting), then the brother who takes it. The dates
 * and who has them follow a refresh, so one that someone else changed meanwhile shows as it is.
 */
@Composable
internal fun ChangeOverseerDialog(
    dialog: FieldServiceMeetingDialog.ChangeOverseer,
    bundle: FieldServiceMeetingsBundle,
    saving: Boolean,
    error: String?,
    onDismiss: () -> Unit,
    onSave: (FieldServiceDateSave) -> Unit,
) {
    val dates = remember(bundle, dialog) { bundle.overseerDates(dialog) }
    // The view model closes it when a refresh leaves nothing to change.
    val first = dates.firstOrNull() ?: return
    // What was chosen belongs to this meeting, and is never restored into another's dialog.
    key("overseer:${dialog.arrangementId}:${dialog.meetingKey}") {
        var dateKey by rememberSaveable { mutableStateOf(first.key) }
        var brother by rememberSaveable { mutableStateOf<String?>(null) }
        var problem by rememberSaveable { mutableStateOf<String?>(null) }
        var failedTries by remember { mutableIntStateOf(0) }
        // Null once the date chosen is gone (someone cancelled it): another one is chosen by hand.
        val meeting = dates.firstOrNull { it.key == dateKey }
        // The brother who has the date is not offered: choosing him would change nothing.
        val choices = remember(bundle, meeting) {
            conductorChoices(
                bundle.candidates,
                meeting?.groupId,
                bundle.groups,
                storedId = null,
                storedName = null,
                awayOnDate = meeting?.date,
            ).filterNot { it.id == meeting?.conductorParticipantId }
        }
        val chosen = brother.takeIf { id -> choices.any { it.id == id && it.enabled } }
        FormAlertDialog(
            onDismissRequest = { if (!saving) onDismiss() },
            modifier = Modifier.testTag(CHANGE_OVERSEER_DIALOG_TAG),
            dismissOnClickOutside = chosen == null,
            title = { Text(CHANGE_OVERSEER_LABEL) },
            text = {
                ScrollingDialogBody(problem = problem ?: error, tries = failedTries) {
                    if (dialog.meetingKey != null) {
                        Text(first.dateTimeAndGroup(), style = MaterialTheme.typography.titleSmall)
                    } else {
                        Text(first.groupName, style = MaterialTheme.typography.titleSmall)
                        SectionHeading(OVERSEER_DATE_HEADING)
                        Column(modifier = Modifier.fillMaxWidth().selectableGroup()) {
                            dates.forEach { date ->
                                key(date.key) {
                                    SelectableChoiceRow(
                                        title = overseerChoiceLine(date),
                                        explanation = null,
                                        selected = date.key == dateKey,
                                        enabled = !saving,
                                        onSelect = {
                                            dateKey = date.key
                                            val selectedAway = brother != null && bundle.candidates
                                                .firstOrNull { it.id == brother }
                                                ?.awayDates
                                                ?.contains(date.date) == true
                                            if (brother == date.conductorParticipantId || selectedAway) {
                                                brother = null
                                            }
                                        },
                                    )
                                }
                            }
                        }
                    }
                    if (meeting == null) return@ScrollingDialogBody
                    Text(
                        overseerNowLine(meeting),
                        style = MaterialTheme.typography.bodyLarge,
                        modifier = Modifier.semantics { liveRegion = LiveRegionMode.Polite }.testTag(CHANGE_OVERSEER_NOW_TAG),
                    )
                    Text(
                        when {
                            meeting.oneOff -> OVERSEER_ONE_OFF_LINE
                            meeting.arrangementId?.let(bundle::arrangement)?.takesTurns == true -> OVERSEER_TURNS_LINE
                            else -> OVERSEER_ONE_DATE_LINE
                        },
                        style = MaterialTheme.typography.bodyMedium,
                        color = MaterialTheme.colorScheme.onSurfaceVariant,
                    )
                    SectionHeading(NEW_OVERSEER_HEADING)
                    ConductorChoices(choices = choices, chosen = chosen, enabled = !saving, offerNone = false) {
                        brother = it
                        problem = null
                    }
                }
            },
            confirmButton = {
                TextButton(
                    enabled = !saving && meeting != null,
                    onClick = {
                        problem = OVERSEER_MISSING_MESSAGE.takeIf { chosen == null }
                        if (meeting != null && chosen != null) onSave(overseerSave(meeting, chosen)) else failedTries += 1
                    },
                ) { Text(if (saving) "Saving…" else "Save") }
            },
            dismissButton = { TextButton(enabled = !saving, onClick = onDismiss) { Text("Cancel") } },
        )
    }
}

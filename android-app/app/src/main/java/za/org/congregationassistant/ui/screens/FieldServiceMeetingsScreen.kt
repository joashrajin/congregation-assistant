package za.org.congregationassistant.ui.screens

import androidx.compose.foundation.layout.Arrangement
import androidx.compose.foundation.layout.FlowRow
import androidx.compose.foundation.layout.PaddingValues
import androidx.compose.foundation.layout.fillMaxSize
import androidx.compose.foundation.layout.fillMaxWidth
import androidx.compose.foundation.layout.heightIn
import androidx.compose.foundation.lazy.LazyColumn
import androidx.compose.foundation.lazy.items
import androidx.compose.material3.Button
import androidx.compose.material3.MaterialTheme
import androidx.compose.material3.OutlinedButton
import androidx.compose.material3.Text
import androidx.compose.material3.TextButton
import za.org.congregationassistant.ui.components.AppPullToRefreshBox
import androidx.compose.runtime.Composable
import androidx.compose.ui.Modifier
import androidx.compose.ui.platform.testTag
import androidx.compose.ui.semantics.contentDescription
import androidx.compose.ui.semantics.heading
import androidx.compose.ui.semantics.semantics
import androidx.compose.ui.text.font.FontWeight
import java.util.Locale
import za.org.congregationassistant.data.FieldServiceArrangement
import za.org.congregationassistant.data.FieldServiceMeeting
import za.org.congregationassistant.data.FieldServiceMeetingType
import za.org.congregationassistant.ui.FIELD_SERVICE_MEETINGS_WEEKS
import za.org.congregationassistant.ui.FieldServiceDateAction
import za.org.congregationassistant.ui.FieldServiceMeetingDialog
import za.org.congregationassistant.ui.FieldServiceMeetingsUiState
import za.org.congregationassistant.ui.components.AppCard
import za.org.congregationassistant.ui.components.InfoPanel
import za.org.congregationassistant.ui.components.InfoPanelSeverity
import za.org.congregationassistant.ui.components.SectionHeading
import za.org.congregationassistant.ui.components.StatusBadge
import za.org.congregationassistant.ui.components.StatusKind
import za.org.congregationassistant.ui.fieldServiceDateActions
import za.org.congregationassistant.ui.theme.Dimens

internal const val FIELD_SERVICE_MEETINGS_PULL_TO_REFRESH_TAG = "field-service-meetings-pull-to-refresh"
internal const val ADD_REPEATING_MEETING_TAG = "field-service-meetings-add-repeating"
internal const val ADD_ONE_OFF_MEETING_TAG = "field-service-meetings-add-one-off"
internal const val EXPORT_FIELD_SERVICE_MEETINGS_PDF_TAG = "field-service-meetings-export-pdf"

/** The tag of a type's sub-heading under "Repeating meetings". */
internal fun meetingTypeHeadingTag(type: FieldServiceMeetingType): String = "type-heading:${type.wire}"

/** The type as the small label above a dated meeting: "CART WITNESSING". */
internal fun meetingTypeLabel(type: FieldServiceMeetingType): String = type.label.uppercase(Locale.ROOT)

/**
 * More > Field service meetings: the repeating meetings (weekly and monthly) of the groups this
 * account arranges them for, under their types, and every meeting of the next six weeks in
 * date order, each date changeable on its own.
 */
@Composable
internal fun FieldServiceMeetingsScreen(
    state: FieldServiceMeetingsUiState?,
    onRefresh: () -> Unit,
    onOpen: (FieldServiceMeetingDialog) -> Unit,
) {
    val loading = state?.loading ?: true
    AppPullToRefreshBox(
        isRefreshing = loading,
        onRefresh = { if (!loading) onRefresh() },
        modifier = Modifier
            .fillMaxSize()
            .testTag(FIELD_SERVICE_MEETINGS_PULL_TO_REFRESH_TAG),
    ) {
        LazyColumn(
            modifier = Modifier.fillMaxSize(),
            contentPadding = PaddingValues(horizontal = Dimens.screenPadding, vertical = Dimens.screenPaddingVertical),
            verticalArrangement = Arrangement.spacedBy(Dimens.listSpacing),
        ) {
            state?.loadError?.let { problem ->
                item(key = "load-error") {
                    InfoPanel(
                        title = FIELD_SERVICE_MEETINGS_LOAD_ERROR_TITLE,
                        message = problem,
                        severity = InfoPanelSeverity.Error,
                        live = true,
                        extraContent = { TextButton(onClick = onRefresh, enabled = !loading) { Text("Try again") } },
                    )
                }
            }
            val bundle = state?.bundle
            if (bundle == null) {
                if (state?.loadError == null) {
                    item(key = "loading") { Text(LOADING_FIELD_SERVICE_MEETINGS_TEXT, style = MaterialTheme.typography.bodyLarge) }
                }
                return@LazyColumn
            }
            val busy = state.saving || state.pdfBusy
            val canAdd = bundle.meetingGroupChoices().isNotEmpty()
            item(key = "export-pdf") {
                OutlinedButton(
                    onClick = { onOpen(FieldServiceMeetingDialog.ExportPdf) },
                    enabled = !busy,
                    modifier = Modifier
                        .fillMaxWidth()
                        .heightIn(min = Dimens.buttonHeight)
                        .testTag(EXPORT_FIELD_SERVICE_MEETINGS_PDF_TAG),
                ) { Text(if (state.pdfBusy) "Preparing PDF…" else EXPORT_MEETINGS_PDF_LABEL) }
            }
            // The types head the repeating meetings only; a one-off shows its type on its date below.
            item(key = "repeating-heading") { SectionHeading(REPEATING_MEETINGS_HEADING) }
            FieldServiceMeetingType.entries.forEach { type ->
                val ofType = bundle.arrangements.filter { it.type == type }
                item(key = meetingTypeHeadingTag(type)) {
                    Text(
                        type.label,
                        style = MaterialTheme.typography.titleSmall,
                        modifier = Modifier.semantics { heading() }.testTag(meetingTypeHeadingTag(type)),
                    )
                }
                if (ofType.isEmpty()) {
                    item(key = "type-empty:${type.wire}") {
                        Text(NO_REPEATING_MEETINGS_OF_TYPE, style = MaterialTheme.typography.bodyLarge)
                    }
                }
                items(ofType, key = { "repeating:${it.id}" }) { arrangement ->
                    ArrangementCard(
                        arrangement = arrangement,
                        canChange = bundle.canManageMeetingsOf(arrangement),
                        busy = busy,
                        onWhoseTurn = { onOpen(FieldServiceMeetingDialog.WhoseTurn(arrangement.id)) },
                        onChangeOverseer = { onOpen(FieldServiceMeetingDialog.ChangeOverseer(arrangement.id)) },
                        onEdit = { onOpen(FieldServiceMeetingDialog.EditArrangement(arrangement.id)) },
                        onRetire = { onOpen(FieldServiceMeetingDialog.RetireArrangement(arrangement.id)) },
                    )
                }
            }
            if (canAdd) {
                item(key = "repeating-add") {
                    OutlinedButton(
                        onClick = { onOpen(FieldServiceMeetingDialog.AddArrangement) },
                        enabled = !busy,
                        modifier = Modifier
                            .fillMaxWidth()
                            .heightIn(min = Dimens.buttonHeight)
                            .testTag(ADD_REPEATING_MEETING_TAG),
                    ) { Text(ADD_REPEATING_MEETING_LABEL) }
                }
            }
            item(key = "dates-heading") { SectionHeading("Next $FIELD_SERVICE_MEETINGS_WEEKS weeks") }
            if (bundle.meetings.isEmpty()) {
                item(key = "dates-empty") {
                    Text("No meetings in the next $FIELD_SERVICE_MEETINGS_WEEKS weeks.", style = MaterialTheme.typography.bodyLarge)
                }
            }
            items(bundle.meetings, key = { "date:${it.key}" }) { meeting ->
                DatedMeetingCard(
                    meeting = meeting,
                    canChange = bundle.canManageMeetingsOf(meeting),
                    busy = busy,
                    onChangeOverseer = { onOpen(FieldServiceMeetingDialog.ChangeOverseer(meeting.arrangementId, meeting.key)) },
                    onOpen = onOpen,
                )
            }
            if (canAdd) {
                item(key = "one-off-add") {
                    OutlinedButton(
                        onClick = { onOpen(FieldServiceMeetingDialog.AddOneOff) },
                        enabled = !busy,
                        modifier = Modifier
                            .fillMaxWidth()
                            .heightIn(min = Dimens.buttonHeight)
                            .testTag(ADD_ONE_OFF_MEETING_TAG),
                    ) { Text("Add a one-off meeting") }
                }
            }
        }
    }
}

internal const val FIELD_SERVICE_MEETINGS_LOAD_ERROR_TITLE = "Couldn’t load the meetings"
internal const val LOADING_FIELD_SERVICE_MEETINGS_TEXT = "Loading meetings for field service…"

/** The badge of a date that is not as its repeating meeting is. */
internal const val CHANGED_FOR_DATE_BADGE = "Changed for this date"

internal const val FIELD_SERVICE_MEETING_READ_ONLY_TAG = "field-service-meeting-read-only"
internal const val FIELD_SERVICE_MEETING_AWAY_CHANGE_TAG = "field-service-meeting-away-change"

/** Said on a whole-congregation meeting this account can see but not change. */
internal const val WHOLE_CONGREGATION_READ_ONLY_MESSAGE =
    "For the whole congregation. Only the Coordinator, Service Overseer or Secretary can change it."

/** "Conducted by Alan Elder", or that nobody is chosen yet. */
internal fun conductorLine(name: String?): String =
    name?.trim()?.takeIf(String::isNotEmpty)?.let { "Conducted by $it" } ?: "No conductor chosen yet"

@Composable
private fun ArrangementCard(
    arrangement: FieldServiceArrangement,
    canChange: Boolean,
    busy: Boolean,
    onWhoseTurn: () -> Unit,
    onChangeOverseer: () -> Unit,
    onEdit: () -> Unit,
    onRetire: () -> Unit,
) {
    val name = "${arrangement.whenLabel()}, ${arrangement.groupName}"
    AppCard(verticalArrangement = Arrangement.spacedBy(Dimens.spaceXs)) {
        Text(arrangement.whenLabel(), style = MaterialTheme.typography.titleMedium, modifier = Modifier.semantics { heading() })
        // The groups that take turns are named, with who goes next, instead of the one group.
        if (arrangement.groupTurns != null) {
            GroupTurnsLines(arrangement.groupTurns)
        } else {
            Text(arrangement.groupName, style = MaterialTheme.typography.bodyMedium, color = MaterialTheme.colorScheme.onSurfaceVariant)
        }
        MeetingDetails(
            locationLabel = arrangement.locationLabel,
            conductorName = arrangement.conductorName,
            zoomUrl = arrangement.zoomUrl,
            locationNotes = arrangement.locationNotes,
            conductorText = when {
                // Cart Witnessing has no conductor: no line about one.
                arrangement.cart -> null
                arrangement.takesTurns -> rotationLine(arrangement.conductorRotation)
                else -> conductorLine(arrangement.conductorName)
            },
        )
        arrangement.rotationStartDate?.takeIf { arrangement.takesTurns && !arrangement.cart }?.let { start ->
            Text(
                rotationFirstTurnLine(arrangement.repeat, friendlyDate(start)),
                style = MaterialTheme.typography.bodyMedium,
                color = MaterialTheme.colorScheme.onSurfaceVariant,
            )
        }
        if (!canChange) MeetingReadOnlyLine(arrangement.groupsTakeTurns)
        // Whose turn only shows the turns, so everyone who sees the meeting has it.
        if (!canChange && !arrangement.groupsTakeTurns) return@AppCard
        FlowRow(
            modifier = Modifier.fillMaxWidth(),
            horizontalArrangement = Arrangement.spacedBy(Dimens.spaceSm),
        ) {
            if (arrangement.groupsTakeTurns) WhoseTurnButton(meetingName = name, enabled = !busy, onClick = onWhoseTurn)
            if (canChange) {
                // Cart Witnessing has no conductor to change.
                if (!arrangement.cart) ChangeOverseerButton(meetingName = name, enabled = !busy, onClick = onChangeOverseer)
                TextButton(
                    onClick = onEdit,
                    enabled = !busy,
                    modifier = Modifier.heightIn(min = Dimens.minTouchTarget).semantics { contentDescription = "Edit: $name" },
                ) { Text("Edit") }
                TextButton(
                    onClick = onRetire,
                    enabled = !busy,
                    modifier = Modifier.heightIn(min = Dimens.minTouchTarget).semantics { contentDescription = "Retire: $name" },
                ) { Text("Retire") }
            }
        }
    }
}

/** What a date's button says. */
internal fun dateActionLabel(meeting: FieldServiceMeeting, action: FieldServiceDateAction): String = when (action) {
    FieldServiceDateAction.CHANGE -> when {
        // Changing a cancelled date restores it with what is chosen.
        meeting.cancelled -> "Change and restore"
        meeting.oneOff -> "Change"
        else -> "Change this date"
    }
    FieldServiceDateAction.CANCEL -> if (meeting.oneOff) "Cancel" else "Cancel this date"
    FieldServiceDateAction.RESTORE -> if (meeting.oneOff || meeting.cancelled) "Restore" else backToMeetingLabel(meeting.repeat.ofMeeting)
    FieldServiceDateAction.DELETE -> "Remove"
    FieldServiceDateAction.SKIP -> skipTurnLabel(meeting.repeat.ofMeeting)
    FieldServiceDateAction.HOLD -> HOLD_ANYWAY_LABEL
    FieldServiceDateAction.UNDO_SKIP -> UNDO_SKIP_LABEL
}

/** What [action] on [meeting]'s date opens, on the page and in Whose turn alike: the date's editor, or the question before it. */
internal fun openedByDateAction(meeting: FieldServiceMeeting, action: FieldServiceDateAction): FieldServiceMeetingDialog =
    if (action == FieldServiceDateAction.CHANGE) {
        FieldServiceMeetingDialog.ChangeDate(meeting.key)
    } else {
        FieldServiceMeetingDialog.ConfirmDate(meeting.key, action)
    }

/** The buttons of what can be done to [meeting]'s date, each named with the date and the group for TalkBack. */
@Composable
internal fun DateActionButtons(meeting: FieldServiceMeeting, enabled: Boolean, onOpen: (FieldServiceMeetingDialog) -> Unit) {
    fieldServiceDateActions(meeting).forEach { action ->
        val label = dateActionLabel(meeting, action)
        TextButton(
            onClick = { onOpen(openedByDateAction(meeting, action)) },
            enabled = enabled,
            modifier = Modifier
                .heightIn(min = Dimens.minTouchTarget)
                .semantics { contentDescription = "$label: ${meeting.dateTimeAndGroup()}" },
        ) { Text(label) }
    }
}

@Composable
private fun DatedMeetingCard(
    meeting: FieldServiceMeeting,
    canChange: Boolean,
    busy: Boolean,
    onChangeOverseer: () -> Unit,
    onOpen: (FieldServiceMeetingDialog) -> Unit,
) {
    val name = meeting.dateTimeAndGroup()
    AppCard(verticalArrangement = Arrangement.spacedBy(Dimens.spaceXs)) {
        // The dated list is one list in date order: the type is said on each date.
        Text(
            meetingTypeLabel(meeting.type),
            style = MaterialTheme.typography.labelSmall,
            color = MaterialTheme.colorScheme.primary,
            fontWeight = FontWeight.Bold,
        )
        Text(friendlyDate(meeting.date), style = MaterialTheme.typography.titleMedium, modifier = Modifier.semantics { heading() })
        Text(
            "${meeting.startTime} · ${groupTurnText(meeting)}",
            style = MaterialTheme.typography.bodyMedium,
            color = MaterialTheme.colorScheme.onSurfaceVariant,
        )
        GroupTurnNotes(meeting)
        MeetingDetails(
            locationLabel = meeting.locationLabel,
            conductorName = meeting.conductorName,
            zoomUrl = meeting.zoomUrl,
            locationNotes = meeting.locationNotes,
            // Cart Witnessing has no conductor: no line, and so nobody away to replace.
            conductorText = if (meeting.cart) null else meetingConductorLine(meeting),
        )
        val away = meeting.conductorAway && !meeting.cancelled && !meeting.cart
        when {
            meeting.groupTurn != null -> GroupTurnDateBadge(meeting)
            meeting.cancelled -> StatusBadge(kind = StatusKind.Cancelled, label = "Cancelled")
            away -> StatusBadge(kind = StatusKind.NeedsReview, label = if (canChange) CONDUCTOR_AWAY_BADGE else "Conductor away")
            meeting.oneOff -> StatusBadge(kind = StatusKind.Neutral, label = "One-off meeting")
            meeting.changed -> StatusBadge(kind = StatusKind.NeedsReview, label = CHANGED_FOR_DATE_BADGE)
        }
        if (!canChange) {
            MeetingReadOnlyLine(groupsTakeTurns = meeting.groupTurn != null)
            return@AppCard
        }
        // The brother who conducts is away: choosing someone else for this date is one tap.
        if (away) {
            Button(
                onClick = onChangeOverseer,
                enabled = !busy,
                modifier = Modifier
                    .fillMaxWidth()
                    .heightIn(min = Dimens.buttonHeight)
                    .testTag(FIELD_SERVICE_MEETING_AWAY_CHANGE_TAG)
                    .semantics { contentDescription = "$CHANGE_OVERSEER_LABEL: $name" },
            ) { Text(CHANGE_OVERSEER_LABEL) }
        }
        FlowRow(
            modifier = Modifier.fillMaxWidth(),
            horizontalArrangement = Arrangement.spacedBy(Dimens.spaceSm),
        ) {
            if (!away && meeting.canChangeOverseer) ChangeOverseerButton(meetingName = name, enabled = !busy, onClick = onChangeOverseer)
            DateActionButtons(meeting = meeting, enabled = !busy, onOpen = onOpen)
        }
    }
}

/** Why this account can see a meeting but not change it: it is for the whole congregation, or its groups take turns. */
@Composable
internal fun MeetingReadOnlyLine(groupsTakeTurns: Boolean) {
    Text(
        if (groupsTakeTurns) GROUP_TURNS_READ_ONLY_MESSAGE else WHOLE_CONGREGATION_READ_ONLY_MESSAGE,
        style = MaterialTheme.typography.bodyMedium,
        color = MaterialTheme.colorScheme.onSurfaceVariant,
        modifier = Modifier.testTag(FIELD_SERVICE_MEETING_READ_ONLY_TAG),
    )
}

/**
 * Where, who conducts, and the Zoom link and notes when there are any. A null [conductorText]
 * prints no conductor line (Cart Witnessing has no conductor).
 */
@Composable
internal fun MeetingDetails(
    locationLabel: String,
    conductorName: String?,
    zoomUrl: String?,
    locationNotes: String?,
    conductorText: String? = conductorLine(conductorName),
) {
    Text(locationLabel, style = MaterialTheme.typography.bodyLarge)
    conductorText?.let { Text(it, style = MaterialTheme.typography.bodyLarge) }
    zoomUrl?.trim()?.takeIf(String::isNotEmpty)?.let { zoom -> ZoomLine(zoom) }
    locationNotes?.trim()?.takeIf(String::isNotEmpty)?.let { notes ->
        Text(notes, style = MaterialTheme.typography.bodyMedium, color = MaterialTheme.colorScheme.onSurfaceVariant)
    }
}

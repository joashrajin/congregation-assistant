package za.org.congregationassistant.ui.screens

import android.content.ActivityNotFoundException
import android.content.Intent
import androidx.compose.foundation.BorderStroke
import androidx.compose.foundation.layout.Arrangement
import androidx.compose.foundation.layout.Column
import androidx.compose.foundation.layout.FlowRow
import androidx.compose.foundation.layout.fillMaxWidth
import androidx.compose.foundation.layout.heightIn
import androidx.compose.foundation.layout.padding
import androidx.compose.foundation.rememberScrollState
import androidx.compose.foundation.verticalScroll
import androidx.compose.material3.AlertDialog
import androidx.compose.material3.Button
import androidx.compose.material3.MaterialTheme
import androidx.compose.material3.OutlinedButton
import androidx.compose.material3.Surface
import androidx.compose.material3.Text
import androidx.compose.material3.TextButton
import androidx.compose.runtime.Composable
import androidx.compose.runtime.LaunchedEffect
import androidx.compose.runtime.getValue
import androidx.compose.runtime.mutableStateOf
import androidx.compose.runtime.remember
import androidx.compose.runtime.setValue
import androidx.compose.ui.Modifier
import androidx.compose.ui.platform.LocalContext
import androidx.compose.ui.semantics.LiveRegionMode
import androidx.compose.ui.semantics.heading
import androidx.compose.ui.semantics.liveRegion
import androidx.compose.ui.semantics.semantics
import androidx.compose.ui.unit.dp
import java.time.LocalDate
import za.org.congregationassistant.data.ScheduleDraftDetail
import za.org.congregationassistant.data.ScheduleDraftPick
import za.org.congregationassistant.ui.DRAFT_ARCHIVED_TEXT
import za.org.congregationassistant.ui.DRAFT_CHANGED_TEXT
import za.org.congregationassistant.ui.DRAFT_NOT_HELD_TEXT
import za.org.congregationassistant.ui.DRAFT_NO_APP_TEXT
import za.org.congregationassistant.ui.DRAFT_NO_WAY_BACK_TEXT
import za.org.congregationassistant.ui.OfflineFollowUpGroup
import za.org.congregationassistant.ui.PublishConflictItem
import za.org.congregationassistant.ui.PublishedDraftHandoff
import za.org.congregationassistant.ui.ScheduleDraftUiState
import za.org.congregationassistant.ui.components.InfoPanel
import za.org.congregationassistant.ui.components.InfoPanelSeverity
import za.org.congregationassistant.ui.components.StatusBadge
import za.org.congregationassistant.ui.components.StatusKind
import za.org.congregationassistant.ui.draftPickLine
import za.org.congregationassistant.ui.draftProblemText
import za.org.congregationassistant.ui.formatOfflineFollowUpText
import za.org.congregationassistant.ui.offlineFollowUpGroups
import za.org.congregationassistant.ui.publishConflictItems
import za.org.congregationassistant.ui.publishDraftSummary
import za.org.congregationassistant.ui.publishDraftTitle
import za.org.congregationassistant.ui.publishedHandoffSummary
import za.org.congregationassistant.ui.theme.Dimens

/** Every name that becomes visible when a month of a schedule is published, and the button that does it. */
@Composable
internal fun PublishDraftDialog(
    state: ScheduleDraftUiState,
    onDismiss: () -> Unit,
    onRetry: () -> Unit,
    onPublish: () -> Unit,
) {
    val detail = state.detail
    val handoff = state.publishedHandoff
    val scroll = rememberScrollState()
    // What is new stands at the top: a problem, a refreshed list, or the published handoff.
    LaunchedEffect(detail?.stateToken, state.error, state.changed, handoff != null) { scroll.scrollTo(0) }
    AlertDialog(
        onDismissRequest = { if (!state.publishing) onDismiss() },
        properties = secureDialogProperties(),
        title = {
            SecureDialogWindow()
            Text(if (handoff != null) "Published" else publishDraftTitle(state.kind, state.month))
        },
        text = {
            Column(verticalArrangement = Arrangement.spacedBy(Dimens.spaceSm)) {
                Column(
                    modifier = Modifier
                        .weight(1f, fill = false)
                        .verticalScroll(scroll),
                    verticalArrangement = Arrangement.spacedBy(Dimens.spaceSm),
                ) {
                    if (handoff != null) {
                        PublishedHandoffBody(handoff)
                    } else {
                        state.error?.let { message ->
                            InfoPanel(message = message, severity = InfoPanelSeverity.Error, live = true)
                        }
                        if (state.changed) {
                            InfoPanel(message = DRAFT_CHANGED_TEXT, severity = InfoPanelSeverity.Warning, live = true)
                        }
                        when {
                            detail != null -> DraftNames(detail)
                            state.loading -> Text("Loading the names…", style = MaterialTheme.typography.bodyLarge)
                            else -> OutlinedButton(
                                onClick = onRetry,
                                modifier = Modifier.fillMaxWidth().heightIn(min = Dimens.buttonHeight),
                            ) { Text("Try again") }
                        }
                    }
                }
                // Outside the list, which can be long: it is read before the button is tapped.
                if (handoff == null && (state.canPublish || state.publishing)) {
                    Text(DRAFT_NO_WAY_BACK_TEXT, style = MaterialTheme.typography.bodyMedium)
                }
            }
        },
        confirmButton = {
            if (handoff != null) {
                TextButton(onClick = onDismiss) { Text("Done") }
            } else {
                TextButton(onClick = onPublish, enabled = state.canPublish) {
                    Text(if (state.publishing) "Publishing…" else "Publish")
                }
            }
        },
        dismissButton = {
            if (handoff == null) {
                TextButton(onClick = onDismiss, enabled = !state.publishing) { Text("Not now") }
            }
        },
    )
}

@Composable
private fun PublishedHandoffBody(handoff: PublishedDraftHandoff) {
    Text(
        publishedHandoffSummary(handoff.told),
        style = MaterialTheme.typography.bodyLarge,
        modifier = Modifier.semantics { liveRegion = LiveRegionMode.Polite },
    )
    OfflineFollowUpCallout(
        groups = handoff.offlineGroups,
        fallbackCount = handoff.withoutApp,
        copyText = handoff.copyText,
        showShare = true,
        primaryCopy = true,
    )
}

@Composable
private fun DraftNames(detail: ScheduleDraftDetail) {
    if (detail.archived) {
        InfoPanel(message = DRAFT_ARCHIVED_TEXT, severity = InfoPanelSeverity.Warning)
    }
    if (detail.picks.isEmpty()) {
        Text("No names wait to be published in this month.", style = MaterialTheme.typography.bodyLarge)
        return
    }
    val conflicts = remember(detail.picks) { publishConflictItems(detail.picks) }
    val offlineGroups = remember(detail.offlineFollowUp) { offlineFollowUpGroups(detail.offlineFollowUp) }
    val offlineCopyText = remember(offlineGroups) { formatOfflineFollowUpText(offlineGroups) }
    val hasCallouts = conflicts.isNotEmpty() || detail.withoutApp > 0 || offlineGroups.isNotEmpty()
    var showAllDates by remember(detail.stateToken, hasCallouts) { mutableStateOf(!hasCallouts) }

    Text(publishDraftSummary(detail), style = MaterialTheme.typography.bodyLarge)
    if (conflicts.isNotEmpty()) {
        ConflictsCallout(conflicts)
    }
    if (detail.withoutApp > 0 || offlineGroups.isNotEmpty()) {
        OfflineFollowUpCallout(
            groups = offlineGroups,
            fallbackCount = detail.withoutApp,
            copyText = offlineCopyText,
            showShare = false,
            primaryCopy = false,
        )
    }
    if (hasCallouts) {
        val label = if (detail.picks.size == 1) {
            if (showAllDates) "Hide 1 name by date" else "Show 1 name by date"
        } else {
            if (showAllDates) "Hide all ${detail.picks.size} names by date" else "Show all ${detail.picks.size} names by date"
        }
        TextButton(onClick = { showAllDates = !showAllDates }) {
            Text(label)
        }
    }
    if (showAllDates) {
        detail.picks.groupBy(ScheduleDraftPick::date).toSortedMap().forEach { (date, picks) -> DraftDate(date, picks) }
    }
}

@Composable
private fun ConflictsCallout(conflicts: List<PublishConflictItem>) {
    Surface(
        color = MaterialTheme.colorScheme.tertiaryContainer,
        shape = MaterialTheme.shapes.medium,
        border = BorderStroke(1.dp, MaterialTheme.colorScheme.outlineVariant),
        modifier = Modifier.fillMaxWidth(),
    ) {
        Column(
            modifier = Modifier.padding(Dimens.spaceSm),
            verticalArrangement = Arrangement.spacedBy(Dimens.spaceXs),
        ) {
            Text(
                "Needs a look (${conflicts.size})",
                style = MaterialTheme.typography.titleSmall,
                color = MaterialTheme.colorScheme.onTertiaryContainer,
                modifier = Modifier.semantics { heading() },
            )
            conflicts.forEach { conflict ->
                Column(
                    modifier = Modifier.semantics(mergeDescendants = true) {},
                    verticalArrangement = Arrangement.spacedBy(2.dp),
                ) {
                    Text(
                        conflict.summary,
                        style = MaterialTheme.typography.bodyMedium,
                        color = MaterialTheme.colorScheme.onTertiaryContainer,
                    )
                    StatusBadge(kind = StatusKind.NeedsReview, label = conflict.reason)
                }
            }
        }
    }
}

@Composable
private fun OfflineFollowUpCallout(
    groups: List<OfflineFollowUpGroup>,
    fallbackCount: Int,
    copyText: String,
    showShare: Boolean,
    primaryCopy: Boolean,
) {
    val count = if (groups.isNotEmpty()) groups.size else fallbackCount
    if (count <= 0) return
    val context = LocalContext.current
    var copyStatus by remember(copyText) { mutableStateOf<String?>(null) }

    fun copyToClipboard() {
        val copied = copySensitiveTextToClipboard(context, "No app: tell them yourself", copyText)
        copyStatus = if (copied) "The list is copied." else "The list could not be copied."
    }

    fun shareList() {
        val send = Intent(Intent.ACTION_SEND).apply {
            type = "text/plain"
            putExtra(Intent.EXTRA_TEXT, copyText)
        }
        try {
            context.startActivity(Intent.createChooser(send, "Share the list"))
        } catch (_: ActivityNotFoundException) {
            copyStatus = "No app to share with was found. Use Copy list instead."
        }
    }

    Surface(
        color = MaterialTheme.colorScheme.surfaceVariant,
        shape = MaterialTheme.shapes.medium,
        border = BorderStroke(1.dp, MaterialTheme.colorScheme.outlineVariant),
        modifier = Modifier.fillMaxWidth(),
    ) {
        Column(
            modifier = Modifier.padding(Dimens.spaceSm),
            verticalArrangement = Arrangement.spacedBy(Dimens.spaceXs),
        ) {
            Text(
                "No app: tell them yourself ($count)",
                style = MaterialTheme.typography.titleSmall,
                color = MaterialTheme.colorScheme.onSurfaceVariant,
                modifier = Modifier.semantics { heading() },
            )
            if (groups.isNotEmpty()) {
                groups.forEach { group ->
                    Text(
                        group.line,
                        style = MaterialTheme.typography.bodyMedium,
                        color = MaterialTheme.colorScheme.onSurfaceVariant,
                    )
                }
            } else {
                Text(
                    if (count == 1) "1 person doesn’t use the app: tell them yourself." else "$count people don’t use the app: tell them yourself.",
                    style = MaterialTheme.typography.bodyMedium,
                    color = MaterialTheme.colorScheme.onSurfaceVariant,
                )
            }
            if (copyText.isNotEmpty()) {
                FlowRow(
                    modifier = Modifier.fillMaxWidth(),
                    horizontalArrangement = Arrangement.spacedBy(Dimens.spaceXs),
                    verticalArrangement = Arrangement.spacedBy(Dimens.spaceXs),
                ) {
                    if (primaryCopy) {
                        Button(onClick = ::copyToClipboard) { Text("Copy list") }
                    } else {
                        OutlinedButton(onClick = ::copyToClipboard) { Text("Copy list") }
                    }
                    if (showShare) {
                        OutlinedButton(onClick = ::shareList) { Text("Share") }
                    }
                }
            }
            copyStatus?.let { status ->
                Text(
                    status,
                    style = MaterialTheme.typography.bodySmall,
                    color = MaterialTheme.colorScheme.onSurfaceVariant,
                    modifier = Modifier.semantics { liveRegion = LiveRegionMode.Polite },
                )
            }
        }
    }
}

/** The names of one date. A meeting that is not held is said once, unless only some of the date's are not. */
@Composable
private fun DraftDate(date: LocalDate, picks: List<ScheduleDraftPick>) {
    val noneHeld = picks.none(ScheduleDraftPick::held)
    Column(verticalArrangement = Arrangement.spacedBy(Dimens.spaceXs)) {
        Text(
            friendlyDate(date.toString()),
            style = MaterialTheme.typography.titleSmall,
            modifier = Modifier.semantics { heading() },
        )
        if (noneHeld) Text(DRAFT_NOT_HELD_TEXT, style = MaterialTheme.typography.bodyMedium)
        picks.forEach { pick ->
            Column(
                modifier = Modifier.semantics(mergeDescendants = true) {},
                verticalArrangement = Arrangement.spacedBy(Dimens.spaceXs),
            ) {
                Text(draftPickLine(pick), style = MaterialTheme.typography.bodyLarge)
                pick.problem?.let { StatusBadge(kind = StatusKind.NeedsReview, label = draftProblemText(it)) }
                if (!pick.held && !noneHeld) Text(DRAFT_NOT_HELD_TEXT, style = MaterialTheme.typography.bodyMedium)
                if (pick.noApp) Text(DRAFT_NO_APP_TEXT, style = MaterialTheme.typography.bodyMedium)
            }
        }
    }
}

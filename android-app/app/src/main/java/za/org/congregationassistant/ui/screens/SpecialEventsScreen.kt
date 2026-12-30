package za.org.congregationassistant.ui.screens

import androidx.compose.foundation.layout.Arrangement
import androidx.compose.foundation.layout.FlowRow
import androidx.compose.foundation.layout.PaddingValues
import androidx.compose.foundation.layout.fillMaxSize
import androidx.compose.foundation.layout.fillMaxWidth
import androidx.compose.foundation.layout.heightIn
import androidx.compose.foundation.lazy.LazyColumn
import androidx.compose.foundation.lazy.items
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
import java.util.Locale
import za.org.congregationassistant.data.SpecialEvent
import za.org.congregationassistant.data.SpecialEventType
import za.org.congregationassistant.ui.SpecialEventDialog
import za.org.congregationassistant.ui.SpecialEventFilter
import za.org.congregationassistant.ui.SpecialEventsUiState
import za.org.congregationassistant.ui.components.AppCard
import za.org.congregationassistant.ui.components.AppPullToRefreshBox
import za.org.congregationassistant.ui.components.ChoiceSwitcher
import za.org.congregationassistant.ui.components.LoadErrorPanel
import za.org.congregationassistant.ui.filterSpecialEvents
import za.org.congregationassistant.ui.theme.Dimens

internal const val SPECIAL_EVENTS_PULL_TO_REFRESH_TAG = "special-events-pull-to-refresh"
internal const val ADD_SPECIAL_EVENT_TAG = "special-events-add"

/** More > Special events: Coordinator management of assemblies, conventions, memorial, and special visits. */
@Composable
internal fun SpecialEventsScreen(
    state: SpecialEventsUiState?,
    onRefresh: () -> Unit,
    onOpen: (SpecialEventDialog) -> Unit,
) {
    var filter by rememberSaveable { mutableStateOf(SpecialEventFilter.UPCOMING) }
    val bundle = state?.bundle
    val shown = remember(bundle, filter) {
        bundle?.let { filterSpecialEvents(it.events, it.today, filter) }.orEmpty()
    }

    AppPullToRefreshBox(
        isRefreshing = state?.loading == true,
        onRefresh = onRefresh,
        modifier = Modifier
            .fillMaxSize()
            .testTag(SPECIAL_EVENTS_PULL_TO_REFRESH_TAG),
    ) {
        LazyColumn(
            modifier = Modifier.fillMaxSize(),
            contentPadding = PaddingValues(
                horizontal = Dimens.screenPadding,
                vertical = Dimens.screenPaddingVertical,
            ),
            verticalArrangement = Arrangement.spacedBy(Dimens.listSpacing),
        ) {
            state?.loadError?.let { loadError ->
                item(key = "special-events-load-error") {
                    LoadErrorPanel(
                        title = "Special events unavailable",
                        message = loadError,
                        loading = state.loading,
                        onRetry = onRefresh,
                    )
                }
            }
            item(key = "special-events-intro") {
                AppCard(verticalArrangement = Arrangement.spacedBy(Dimens.spaceSm)) {
                    Text(
                        "Special events & weeks",
                        style = MaterialTheme.typography.titleMedium,
                        modifier = Modifier.semantics { heading() },
                    )
                    Text(
                        "Publishers see upcoming special events on Overview and on overlapping Schedule weeks. Notes stay Coordinator-only.",
                        style = MaterialTheme.typography.bodyMedium,
                        color = MaterialTheme.colorScheme.onSurfaceVariant,
                    )
                    OutlinedButton(
                        onClick = { onOpen(SpecialEventDialog.Add) },
                        enabled = bundle != null && state.saving.not(),
                        modifier = Modifier
                            .fillMaxWidth()
                            .heightIn(min = Dimens.buttonHeight)
                            .testTag(ADD_SPECIAL_EVENT_TAG),
                    ) {
                        Text("Add special event")
                    }
                }
            }
            if (bundle != null) {
                item(key = "special-events-filter") {
                    ChoiceSwitcher(
                        options = SpecialEventFilter.entries.map(SpecialEventFilter::label),
                        selectedIndex = filter.ordinal,
                        onSelect = { filter = SpecialEventFilter.entries[it] },
                    )
                }
                if (shown.isEmpty()) {
                    item(key = "special-events-empty") {
                        AppCard {
                            Text(
                                when (filter) {
                                    SpecialEventFilter.UPCOMING -> "No upcoming special events."
                                    SpecialEventFilter.PAST -> "No special events in the last year."
                                    SpecialEventFilter.ALL -> "No special events have been added."
                                },
                                style = MaterialTheme.typography.bodyLarge,
                            )
                        }
                    }
                } else {
                    items(shown, key = { "special-event-row:${it.id}" }) { event ->
                        SpecialEventCard(
                            event = event,
                            saving = state.saving,
                            weekendProgramme = bundle.weekendProgramme,
                            onEdit = { onOpen(SpecialEventDialog.Edit(event.id)) },
                            onDelete = { onOpen(SpecialEventDialog.ConfirmDelete(event.id)) },
                        )
                    }
                }
            } else if (state?.loading == true) {
                item(key = "special-events-loading") {
                    AppCard {
                        Text("Loading special events…", style = MaterialTheme.typography.bodyLarge)
                    }
                }
            }
        }
    }
}

@Composable
private fun SpecialEventCard(
    event: SpecialEvent,
    saving: Boolean,
    weekendProgramme: Boolean,
    onEdit: () -> Unit,
    onDelete: () -> Unit,
) {
    AppCard(
        modifier = Modifier.testTag("special-event-card-${event.id}"),
        verticalArrangement = Arrangement.spacedBy(Dimens.spaceXs),
    ) {
        Text(
            event.type.defaultLabel.uppercase(Locale.ENGLISH),
            style = MaterialTheme.typography.labelSmall,
            color = MaterialTheme.colorScheme.tertiary,
        )
        Text(
            event.label,
            style = MaterialTheme.typography.titleMedium,
            modifier = Modifier.semantics { heading() },
        )
        Text(
            formatGroupVisitDateRange(event.startDate, event.endDate),
            style = MaterialTheme.typography.bodyMedium,
            color = MaterialTheme.colorScheme.primary,
        )
        specialEventCancelsText(event)?.let { cancels ->
            Text(cancels, style = MaterialTheme.typography.bodyMedium)
        }
        if (event.type == SpecialEventType.CIRCUIT_VISIT) {
            event.circuitOverseerName?.let { co ->
                Text("Circuit overseer: $co", style = MaterialTheme.typography.bodyMedium)
            }
            event.serviceTalkTitle?.let { talk ->
                Text(
                    "Service talk: $talk",
                    style = MaterialTheme.typography.bodySmall,
                    color = MaterialTheme.colorScheme.onSurfaceVariant,
                )
            }
            if (weekendProgramme) {
                listOf(
                    "Weekend public talk: ${event.publicTalkTitle ?: TITLE_TO_BE_ANNOUNCED}",
                    "Weekend concluding talk: ${event.concludingTalkTitle ?: TITLE_TO_BE_ANNOUNCED}",
                    "Weekend closing song: ${event.weekendClosingSongNumber ?: "To be announced"}",
                ).forEach { Text(it, style = MaterialTheme.typography.bodyMedium) }
            }
        }
        event.notes?.takeIf { it.isNotBlank() }?.let { notes ->
            Text(
                notes,
                style = MaterialTheme.typography.bodySmall,
                color = MaterialTheme.colorScheme.onSurfaceVariant,
            )
        }
        FlowRow(horizontalArrangement = Arrangement.spacedBy(Dimens.spaceXs)) {
            TextButton(
                onClick = onEdit,
                enabled = !saving,
                modifier = Modifier
                    .heightIn(min = Dimens.minTouchTarget)
                    .semantics { contentDescription = "Edit ${event.label}" },
            ) {
                Text("Edit")
            }
            TextButton(
                onClick = onDelete,
                enabled = !saving,
                colors = ButtonDefaults.textButtonColors(contentColor = MaterialTheme.colorScheme.error),
                modifier = Modifier
                    .heightIn(min = Dimens.minTouchTarget)
                    .semantics { contentDescription = "Delete ${event.label}" },
            ) {
                Text("Delete")
            }
        }
    }
}

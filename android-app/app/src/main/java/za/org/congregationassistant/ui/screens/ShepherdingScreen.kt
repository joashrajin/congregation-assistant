package za.org.congregationassistant.ui.screens

import androidx.compose.foundation.layout.Arrangement
import androidx.compose.foundation.layout.FlowRow
import androidx.compose.foundation.layout.PaddingValues
import androidx.compose.foundation.layout.fillMaxSize
import androidx.compose.foundation.layout.fillMaxWidth
import androidx.compose.foundation.layout.heightIn
import androidx.compose.foundation.lazy.LazyColumn
import androidx.compose.foundation.lazy.items
import androidx.compose.material3.MaterialTheme
import androidx.compose.material3.OutlinedButton
import androidx.compose.material3.Text
import androidx.compose.material3.TextButton
import za.org.congregationassistant.ui.components.AppPullToRefreshBox
import androidx.compose.runtime.Composable
import androidx.compose.runtime.LaunchedEffect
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
import java.time.LocalDate
import za.org.congregationassistant.data.GroupVisit
import za.org.congregationassistant.data.ShepherdingCall
import za.org.congregationassistant.data.ShepherdingStatus
import za.org.congregationassistant.data.ShepherdingVisitor
import za.org.congregationassistant.ui.GroupVisitDialog
import za.org.congregationassistant.ui.GroupVisitsUiState
import za.org.congregationassistant.ui.ShepherdingDialog
import za.org.congregationassistant.ui.ShepherdingUiState
import za.org.congregationassistant.ui.canMarkDone
import za.org.congregationassistant.ui.components.AppCard
import za.org.congregationassistant.ui.components.ChoiceSwitcher
import za.org.congregationassistant.ui.components.InfoPanel
import za.org.congregationassistant.ui.components.InfoPanelSeverity
import za.org.congregationassistant.ui.components.StatusBadge
import za.org.congregationassistant.ui.components.StatusKind
import za.org.congregationassistant.ui.theme.Dimens

internal const val SHEPHERDING_PULL_TO_REFRESH_TAG = "shepherding-pull-to-refresh"
internal const val ADD_SHEPHERDING_CALL_TAG = "shepherding-add-call"
internal const val ADD_GROUP_VISIT_TAG = "group-visits-add"
internal const val GENERATE_GROUP_VISITS_TAG = "group-visits-generate"
internal const val EXPORT_GROUP_VISITS_PDF_TAG = "group-visits-export-pdf"
internal const val SHEPHERDING_SCREEN_LOCK_TAG = "shepherding-screen-lock"
internal const val SHEPHERDING_SCREEN_LOCK_MESSAGE =
    "The list of shepherding calls shows on this phone only while it has a screen lock. " +
        "Set a PIN, pattern or password in Android's settings, then come back."

internal enum class ShepherdingSection(val label: String) {
    CALLS("Calls"),
    LAST_VISITS("Last visits"),
    GROUP_VISITS("Group visits"),
}

/** "Alan Elder (elder) and Ben Servant (ministerial servant)". */
internal fun visitorsLine(visitors: List<ShepherdingVisitor>): String =
    if (visitors.isEmpty()) {
        "No one is going yet"
    } else {
        namesSentence(visitors.map { visitor -> visitor.appointment?.let { "${visitor.name} (${it.label.lowercase()})" } ?: visitor.name })
    }

/**
 * More > Shepherding: Coordinators manage both individual shepherding calls and Service Overseer
 * group visits; Service Overseers manage group visits alone. Whoever manages the calls also sees
 * when each publisher was last visited.
 */
@Composable
internal fun ShepherdingScreen(
    state: ShepherdingUiState?,
    onRefresh: () -> Unit,
    onOpen: (ShepherdingDialog) -> Unit,
    onMarkDone: (String) -> Unit,
    canManageCalls: Boolean = true,
    /** An elder's publisher phone without a screen lock: a card asks for one instead of the calls. */
    callsNeedScreenLock: Boolean = false,
    canManageGroupVisits: Boolean = false,
    groupVisitsState: GroupVisitsUiState? = null,
    onRefreshGroupVisits: () -> Unit = {},
    onOpenGroupVisit: (GroupVisitDialog) -> Unit = {},
    onMarkGroupVisitDone: (String) -> Unit = {},
    /** Whether the page shows Last visits now, so they are read only then. */
    onShowLastVisits: (Boolean) -> Unit = {},
    /** Undo the skip of a publisher in Last visits. */
    onUndoSkip: (String) -> Unit = {},
) {
    var section by rememberSaveable(canManageCalls, canManageGroupVisits) {
        mutableStateOf(if (canManageCalls) ShepherdingSection.CALLS else ShepherdingSection.GROUP_VISITS)
    }
    val activeSection = when {
        !canManageCalls -> ShepherdingSection.GROUP_VISITS
        section == ShepherdingSection.GROUP_VISITS && !canManageGroupVisits -> ShepherdingSection.CALLS
        else -> section
    }
    val sections = ShepherdingSection.entries.filter { it != ShepherdingSection.GROUP_VISITS || canManageGroupVisits }
    LaunchedEffect(activeSection, state == null) { onShowLastVisits(activeSection == ShepherdingSection.LAST_VISITS) }
    // Nothing loads while the page only asks for a screen lock.
    val screenLockOnly = callsNeedScreenLock && !canManageCalls && !canManageGroupVisits
    val callsLoading = state?.loading ?: true
    val groupVisitsLoading = groupVisitsState?.loading ?: true
    val loading = when {
        screenLockOnly -> false
        activeSection == ShepherdingSection.CALLS -> callsLoading
        activeSection == ShepherdingSection.LAST_VISITS -> callsLoading || state?.lastVisitsLoading == true
        else -> groupVisitsLoading
    }
    var filter by rememberSaveable { mutableStateOf(ShepherdingFilter.UPCOMING) }
    var groupVisitsFilter by rememberSaveable { mutableStateOf(GroupVisitsFilter.UPCOMING) }
    val lastVisitsFilters = rememberSaveable(saver = LastVisitsFiltersSaver) { mutableStateOf(LastVisitsFilters()) }
    val bundle = state?.bundle
    val today = bundle?.today?.let(::parseScheduleDateOrNull) ?: LocalDate.now()
    val shown = remember(bundle, today, filter) { shepherdingCallsShown(bundle?.calls.orEmpty(), today, filter) }
    val gvBundle = groupVisitsState?.bundle
    val gvToday = gvBundle?.today?.let(::parseScheduleDateOrNull) ?: LocalDate.now()
    val gvShown = remember(gvBundle, gvToday, groupVisitsFilter) {
        groupVisitsShown(gvBundle?.visits.orEmpty(), gvToday, groupVisitsFilter)
    }
    AppPullToRefreshBox(
        isRefreshing = loading,
        onRefresh = {
            if (!loading) {
                if (screenLockOnly || activeSection != ShepherdingSection.GROUP_VISITS) onRefresh() else onRefreshGroupVisits()
            }
        },
        modifier = Modifier
            .fillMaxSize()
            .testTag(SHEPHERDING_PULL_TO_REFRESH_TAG),
    ) {
        LazyColumn(
            modifier = Modifier.fillMaxSize(),
            contentPadding = PaddingValues(horizontal = Dimens.screenPadding, vertical = Dimens.screenPaddingVertical),
            verticalArrangement = Arrangement.spacedBy(Dimens.listSpacing),
        ) {
            if (screenLockOnly) {
                item(key = "screen-lock") {
                    InfoPanel(
                        title = GROUP_REPORTS_SCREEN_LOCK_TITLE,
                        message = SHEPHERDING_SCREEN_LOCK_MESSAGE,
                        severity = InfoPanelSeverity.Info,
                        modifier = Modifier.testTag(SHEPHERDING_SCREEN_LOCK_TAG),
                    )
                }
                return@LazyColumn
            }
            if (canManageCalls) {
                item(key = "section-switcher") {
                    ChoiceSwitcher(
                        options = sections.map(ShepherdingSection::label),
                        selectedIndex = sections.indexOf(activeSection),
                        onSelect = { index ->
                            val picked = sections[index]
                            section = picked
                            if (picked == ShepherdingSection.GROUP_VISITS && groupVisitsState?.bundle == null && groupVisitsState?.loading != true) {
                                onRefreshGroupVisits()
                            } else if (picked == ShepherdingSection.CALLS && state?.bundle == null && state?.loading != true) {
                                onRefresh()
                            }
                        },
                    )
                }
            }
            if (activeSection == ShepherdingSection.GROUP_VISITS) {
                item(key = "gv-intro") {
                    Text(
                        "Schedule when the Service Overseer visits each field service group. Both the Coordinator and Service Overseer can plan the schedule; the Service Overseer conducts every visit.",
                        style = MaterialTheme.typography.bodyMedium,
                        color = MaterialTheme.colorScheme.onSurfaceVariant,
                    )
                }
                groupVisitsState?.loadError?.let { problem ->
                    item(key = "gv-load-error") {
                        InfoPanel(
                            title = "Couldn’t load group visits",
                            message = problem,
                            severity = InfoPanelSeverity.Error,
                            live = true,
                            extraContent = { TextButton(onClick = onRefreshGroupVisits, enabled = !groupVisitsLoading) { Text("Try again") } },
                        )
                    }
                }
                if (gvBundle == null) {
                    if (groupVisitsState?.loadError == null) {
                        item(key = "gv-loading") { Text("Loading group visits…", style = MaterialTheme.typography.bodyLarge) }
                    }
                    return@LazyColumn
                }
                val gvBusy = groupVisitsState.saving || groupVisitsState.pdfBusy
                item(key = "gv-actions") {
                    FlowRow(
                        modifier = Modifier.fillMaxWidth(),
                        horizontalArrangement = Arrangement.spacedBy(Dimens.spaceSm),
                        verticalArrangement = Arrangement.spacedBy(Dimens.spaceXs),
                    ) {
                        OutlinedButton(
                            onClick = { onOpenGroupVisit(GroupVisitDialog.Add) },
                            enabled = !gvBusy && gvBundle.groups.isNotEmpty(),
                            modifier = Modifier.heightIn(min = Dimens.buttonHeight).testTag(ADD_GROUP_VISIT_TAG),
                        ) { Text("Add group visit") }
                        OutlinedButton(
                            onClick = { onOpenGroupVisit(GroupVisitDialog.Generate) },
                            enabled = !gvBusy && gvBundle.groups.isNotEmpty(),
                            modifier = Modifier.heightIn(min = Dimens.buttonHeight).testTag(GENERATE_GROUP_VISITS_TAG),
                        ) { Text("Generate schedule") }
                        OutlinedButton(
                            onClick = { onOpenGroupVisit(GroupVisitDialog.ExportPdf) },
                            enabled = !gvBusy,
                            modifier = Modifier.heightIn(min = Dimens.buttonHeight).testTag(EXPORT_GROUP_VISITS_PDF_TAG),
                        ) { Text(if (groupVisitsState.pdfBusy) "Preparing PDF…" else "Export PDF") }
                    }
                }
                item(key = "gv-filter") {
                    ChoiceSwitcher(
                        options = GroupVisitsFilter.entries.map(GroupVisitsFilter::label),
                        selectedIndex = groupVisitsFilter.ordinal,
                        onSelect = { groupVisitsFilter = GroupVisitsFilter.entries[it] },
                    )
                }
                if (gvShown.isEmpty()) {
                    item(key = "gv-empty") {
                        Text(
                            when (groupVisitsFilter) {
                                GroupVisitsFilter.UPCOMING -> "No Service Overseer group visits are arranged from today."
                                GroupVisitsFilter.PAST -> "No group visits in the last year."
                                GroupVisitsFilter.ALL -> "No group visits are arranged."
                            },
                            style = MaterialTheme.typography.bodyLarge,
                        )
                    }
                }
                items(gvShown, key = { "gv:${it.id}" }) { visit ->
                    GroupVisitCard(
                        visit = visit,
                        busy = gvBusy,
                        onEdit = { onOpenGroupVisit(GroupVisitDialog.Edit(visit.id)) },
                        onMarkDone = { onMarkGroupVisitDone(visit.id) },
                        onDelete = { onOpenGroupVisit(GroupVisitDialog.ConfirmDelete(visit.id)) },
                    )
                }
                return@LazyColumn
            }
            if (activeSection == ShepherdingSection.LAST_VISITS) {
                lastVisitsItems(
                    state,
                    lastVisitsFilters,
                    onRetry = onRefresh,
                    onAddCall = { onOpen(ShepherdingDialog.AddFor(it)) },
                    onSkip = onOpen,
                    onUndoSkip = onUndoSkip,
                )
                return@LazyColumn
            }
            state?.loadError?.let { problem ->
                item(key = "load-error") {
                    InfoPanel(
                        title = "Couldn’t load the calls",
                        message = problem,
                        severity = InfoPanelSeverity.Error,
                        live = true,
                        extraContent = { TextButton(onClick = onRefresh, enabled = !callsLoading) { Text("Try again") } },
                    )
                }
            }
            if (bundle == null) {
                if (state?.loadError == null) {
                    item(key = "loading") { Text("Loading shepherding calls…", style = MaterialTheme.typography.bodyLarge) }
                }
                return@LazyColumn
            }
            val busy = state.saving
            item(key = "add") {
                OutlinedButton(
                    onClick = { onOpen(ShepherdingDialog.Add) },
                    enabled = !busy,
                    modifier = Modifier
                        .fillMaxWidth()
                        .heightIn(min = Dimens.buttonHeight)
                        .testTag(ADD_SHEPHERDING_CALL_TAG),
                ) { Text("Add a shepherding call") }
            }
            item(key = "filter") {
                ChoiceSwitcher(
                    options = ShepherdingFilter.entries.map(ShepherdingFilter::label),
                    selectedIndex = filter.ordinal,
                    onSelect = { filter = ShepherdingFilter.entries[it] },
                )
            }
            if (shown.isEmpty()) {
                item(key = "empty") {
                    Text(
                        when (filter) {
                            ShepherdingFilter.UPCOMING -> "No calls are arranged from today."
                            ShepherdingFilter.COMPLETED -> "No completed calls in this period."
                            ShepherdingFilter.PAST -> "No calls in the last year."
                            ShepherdingFilter.ALL -> "No calls are arranged."
                        },
                        style = MaterialTheme.typography.bodyLarge,
                    )
                }
            }
            items(shown, key = { "call:${it.id}" }) { call ->
                ShepherdingCallCard(
                    call = call,
                    busy = busy,
                    canDelete = bundle.canDelete,
                    onEdit = { onOpen(ShepherdingDialog.Edit(call.id)) },
                    onMarkDone = { onMarkDone(call.id) },
                    onDelete = { onOpen(ShepherdingDialog.ConfirmDelete(call.id)) },
                )
            }
        }
    }
}

internal fun shepherdingStatusBadge(status: ShepherdingStatus): StatusKind = when (status) {
    ShepherdingStatus.PLANNED -> StatusKind.Neutral
    ShepherdingStatus.COMPLETED -> StatusKind.Active
    ShepherdingStatus.POSTPONED -> StatusKind.NeedsReview
    ShepherdingStatus.CANCELLED -> StatusKind.Cancelled
}

@Composable
private fun ShepherdingCallCard(
    call: ShepherdingCall,
    busy: Boolean,
    canDelete: Boolean,
    onEdit: () -> Unit,
    onMarkDone: () -> Unit,
    onDelete: () -> Unit,
) {
    val name = "${shepherdingDateLabel(call.visitDate)}, visit to ${call.householdName}"
    AppCard(verticalArrangement = Arrangement.spacedBy(Dimens.spaceXs)) {
        Text(
            shepherdingDateLabel(call.visitDate),
            style = MaterialTheme.typography.labelLarge,
            color = MaterialTheme.colorScheme.primary,
            modifier = Modifier.semantics { heading() },
        )
        Text("Visit to ${call.householdName}", style = MaterialTheme.typography.titleMedium)
        Text("Going: ${visitorsLine(call.visitors)}", style = MaterialTheme.typography.bodyLarge)
        StatusBadge(kind = shepherdingStatusBadge(call.status), label = call.status.label)
        call.notes?.trim()?.takeIf(String::isNotEmpty)?.let { notes ->
            Text(notes, style = MaterialTheme.typography.bodyMedium, color = MaterialTheme.colorScheme.onSurfaceVariant)
        }
        FlowRow(
            modifier = Modifier.fillMaxWidth(),
            horizontalArrangement = Arrangement.spacedBy(Dimens.spaceSm),
        ) {
            TextButton(
                onClick = onEdit,
                enabled = !busy,
                modifier = Modifier.heightIn(min = Dimens.minTouchTarget).semantics { contentDescription = "Edit: $name" },
            ) { Text("Edit") }
            if (call.canMarkDone()) {
                TextButton(
                    onClick = onMarkDone,
                    enabled = !busy,
                    modifier = Modifier.heightIn(min = Dimens.minTouchTarget).semantics { contentDescription = "Mark done: $name" },
                ) { Text("Mark done") }
            }
            if (canDelete) {
                TextButton(
                    onClick = onDelete,
                    enabled = !busy,
                    modifier = Modifier.heightIn(min = Dimens.minTouchTarget).semantics { contentDescription = "Delete: $name" },
                ) { Text("Delete") }
            }
        }
    }
}

@Composable
private fun GroupVisitCard(
    visit: GroupVisit,
    busy: Boolean,
    onEdit: () -> Unit,
    onMarkDone: () -> Unit,
    onDelete: () -> Unit,
) {
    val dates = formatGroupVisitDateRange(visit.startDate, visit.endDate)
    val name = "$dates, ${visit.groupName}"
    AppCard(verticalArrangement = Arrangement.spacedBy(Dimens.spaceXs)) {
        Text(
            dates,
            style = MaterialTheme.typography.labelLarge,
            color = MaterialTheme.colorScheme.primary,
            modifier = Modifier.semantics { heading() },
        )
        Text("Service Overseer visit · ${visit.groupName}", style = MaterialTheme.typography.titleMedium)
        StatusBadge(kind = shepherdingStatusBadge(visit.status), label = visit.status.label)
        visit.notes?.trim()?.takeIf(String::isNotEmpty)?.let { notes ->
            Text(notes, style = MaterialTheme.typography.bodyMedium, color = MaterialTheme.colorScheme.onSurfaceVariant)
        }
        FlowRow(
            modifier = Modifier.fillMaxWidth(),
            horizontalArrangement = Arrangement.spacedBy(Dimens.spaceSm),
        ) {
            TextButton(
                onClick = onEdit,
                enabled = !busy,
                modifier = Modifier.heightIn(min = Dimens.minTouchTarget).semantics { contentDescription = "Edit: $name" },
            ) { Text("Edit") }
            if (visit.canMarkDone()) {
                TextButton(
                    onClick = onMarkDone,
                    enabled = !busy,
                    modifier = Modifier.heightIn(min = Dimens.minTouchTarget).semantics { contentDescription = "Mark done: $name" },
                ) { Text("Mark done") }
            }
            TextButton(
                onClick = onDelete,
                enabled = !busy,
                modifier = Modifier.heightIn(min = Dimens.minTouchTarget).semantics { contentDescription = "Delete: $name" },
            ) { Text("Delete") }
        }
    }
}

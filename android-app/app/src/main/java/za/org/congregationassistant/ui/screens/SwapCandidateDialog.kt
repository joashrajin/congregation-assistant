package za.org.congregationassistant.ui.screens

import androidx.compose.foundation.ExperimentalFoundationApi
import androidx.compose.foundation.selection.selectable
import androidx.compose.foundation.selection.selectableGroup
import androidx.compose.foundation.layout.Arrangement
import androidx.compose.foundation.layout.Box
import androidx.compose.foundation.layout.Column
import androidx.compose.foundation.layout.ExperimentalLayoutApi
import androidx.compose.foundation.layout.FlowRow
import androidx.compose.foundation.layout.Row
import androidx.compose.foundation.layout.WindowInsets
import androidx.compose.foundation.layout.fillMaxHeight
import androidx.compose.foundation.layout.fillMaxWidth
import androidx.compose.foundation.layout.heightIn
import androidx.compose.foundation.layout.isImeVisible
import androidx.compose.foundation.layout.padding
import androidx.compose.foundation.layout.size
import androidx.compose.foundation.lazy.LazyColumn
import androidx.compose.foundation.lazy.items
import androidx.compose.foundation.lazy.rememberLazyListState
import androidx.compose.material3.Button
import androidx.compose.material3.ButtonDefaults
import androidx.compose.material3.CircularProgressIndicator
import androidx.compose.material3.FilterChip
import androidx.compose.material3.FilterChipDefaults
import androidx.compose.material3.Icon
import androidx.compose.material3.IconButton
import androidx.compose.material3.MaterialTheme
import androidx.compose.material3.OutlinedButton
import androidx.compose.material3.OutlinedTextField
import androidx.compose.material3.RadioButton
import androidx.compose.material3.Surface
import androidx.compose.material3.Text
import androidx.compose.runtime.Composable
import androidx.compose.runtime.LaunchedEffect
import androidx.compose.runtime.getValue
import androidx.compose.runtime.mutableStateOf
import androidx.compose.runtime.remember
import androidx.compose.runtime.setValue
import androidx.compose.ui.Alignment
import androidx.compose.ui.Modifier
import androidx.compose.ui.layout.Layout
import androidx.compose.ui.platform.LocalDensity
import androidx.compose.ui.platform.LocalWindowInfo
import androidx.compose.ui.platform.testTag
import androidx.compose.ui.semantics.LiveRegionMode
import androidx.compose.ui.semantics.Role
import androidx.compose.ui.semantics.clearAndSetSemantics
import androidx.compose.ui.semantics.contentDescription
import androidx.compose.ui.semantics.disabled
import androidx.compose.ui.semantics.heading
import androidx.compose.ui.semantics.liveRegion
import androidx.compose.ui.semantics.onClick
import androidx.compose.ui.semantics.role
import androidx.compose.ui.semantics.selected as semanticsSelected
import androidx.compose.ui.semantics.semantics
import androidx.compose.ui.text.font.FontWeight
import androidx.compose.ui.text.style.TextAlign
import androidx.compose.ui.unit.Constraints
import androidx.compose.ui.unit.dp
import androidx.compose.ui.window.Dialog
import za.org.congregationassistant.data.Candidate
import za.org.congregationassistant.ui.FILLS_BOTH_MEETINGS
import za.org.congregationassistant.ui.SwapTarget
import za.org.congregationassistant.ui.SwapUiState
import za.org.congregationassistant.ui.components.ButtonProgressIndicator
import za.org.congregationassistant.ui.components.InfoPanel
import za.org.congregationassistant.ui.components.InfoPanelSeverity
import za.org.congregationassistant.ui.components.StatusBadge
import za.org.congregationassistant.ui.components.StatusKind
import za.org.congregationassistant.ui.theme.AppIcons
import za.org.congregationassistant.ui.theme.accessibleOutlinedTextFieldColors

private const val REMOVE_CHOICE = "\u0000remove"
internal const val SWAP_CANDIDATE_CONTROL_ANCHOR_TAG = "swap-candidate-control-anchor"
internal const val SWAP_CANDIDATE_NAME_TEXT_TAG = "swap-candidate-name-text"
internal const val SWAP_SEARCH_FIELD_TAG = "swap-search-field"
internal const val SWAP_CONFLICT_FILTER_TAG = "swap-conflict-filter"
internal const val SWAP_RESULT_COUNT_TAG = "swap-result-count"

/** Filters [candidates] client-side by case-insensitive display name and optional same-week conflict exclusion while preserving server order. */
internal fun filterSwapCandidates(
    candidates: List<Candidate>,
    query: String,
    hideSameWeekConflicts: Boolean,
): List<Candidate> {
    val trimmed = query.trim()
    return candidates.filter { candidate ->
        (!hideSameWeekConflicts || !candidate.sameWeekConflict) &&
            (trimmed.isEmpty() || candidate.displayName.contains(trimmed, ignoreCase = true))
    }
}

/** Live count announced above the swap candidate list. */
internal fun swapCandidateCountText(visible: Int, total: Int): String =
    "Showing $visible of $total ${if (total == 1) "name" else "names"}"

/*
 * What the dialog says, which is what the web app's says too (openSwapDialog in admin-web-app.mjs):
 * the part has the Overview's own name everywhere, and nothing speaks of a change or a replacement
 * while nobody has it.
 */

/** "Replace: Following Up, Student", or "Choose: Hall attendant" while nobody has it. */
internal fun swapTitle(target: SwapTarget): String =
    "${if (target.currentDisplayName == null) "Choose" else "Replace"}: ${target.title}"

internal fun swapCurrentText(target: SwapTarget): String = "Currently assigned: ${target.currentDisplayName ?: "Nobody yet"}"

internal fun swapChooseHeading(target: SwapTarget): String =
    if (target.currentDisplayName == null) "Choose a name" else "Choose a replacement"

/** The lines under a candidate's name for a midweek part, in WordPress's words; none for what was not in the six months. */
internal fun candidateHistoryLines(candidate: Candidate): List<String> {
    val history = candidate.history ?: return emptyList()
    return listOfNotNull(
        history.lastOnPart?.let { "Last on this part: ${shortDate(it)}" },
        history.partner?.lastDate?.let { lastDate ->
            val date = shortDate(lastDate)
            val name = history.partner.name.ifEmpty { "the same partner" }
            "With $name: ${if (history.partner.count > 1) "${history.partner.count} times, last $date" else date}"
        },
    )
}

/** What the dates mean, and a missing one; null where there are none to explain. */
internal fun candidateHistoryHelp(candidates: List<Candidate>): String? {
    val known = candidates.mapNotNull(Candidate::history).ifEmpty { return null }
    // Nothing about a partner while nobody has the other half: that would read as "never together".
    return if (known.any { it.partner != null }) {
        "The dates for “Last on this part” and for the same partner go back six months. No date: not in that time."
    } else {
        "The dates for “Last on this part” go back six months. No date: not in that time."
    }
}

/** The lines under a brother's name for a weekend or a support duty, in WordPress's words. */
internal fun recentDutyLines(candidate: Candidate): List<String> {
    val duty = candidate.recentDuty ?: return emptyList()
    return listOfNotNull(
        duty.lastDate?.let { "Last ${if (duty.weekend) "weekend" else "support"} duty: ${shortDate(it)}" },
        duty.lastInRole?.takeIf { it != duty.lastDate }?.let { "Last in this role: ${shortDate(it)}" },
        (if (duty.weekend) "Has a weekend duty the next weekend" else "Has a support duty the next week").takeIf { duty.nextWeek },
    )
}

/** What those dates count; null where there are none to explain. */
internal fun recentDutyHelp(candidates: List<Candidate>): String? {
    val duty = candidates.firstNotNullOfOrNull(Candidate::recentDuty) ?: return null
    return if (duty.weekend) {
        "“Last weekend duty” is the last one in the six months before this meeting: the talk, chairman, reader, a prayer or hosting. " +
            "Midweek parts, talks in other congregations and conducting the Watchtower study do not count. No date: none in that time."
    } else {
        "“Last support duty” is the last one in the six months before that week. Parts in the meetings do not count. " +
            "No date: none in that time."
    }
}

/** What a name's earlier parts and duties say under it. Whoever has the duty now is not compared with the others. */
internal fun swapCandidateLines(candidate: Candidate, isCurrent: Boolean): List<String> =
    candidateHistoryLines(candidate) + if (isCurrent) emptyList() else recentDutyLines(candidate)

internal fun swapReviewTitle(target: SwapTarget): String = "Review: ${target.title}"

/** The question before [candidate] gets the part, with what else that does and what speaks against it. */
internal fun swapReviewText(target: SwapTarget, candidate: Candidate): String = listOfNotNull(
    target.currentDisplayName?.let { "Replace $it with ${candidate.displayName}?" } ?: "Assign ${candidate.displayName}?",
    target.alsoChanges?.let { "$it." },
    "This person already has an assignment this week. Confirm only after reviewing the extra same-week duty."
        .takeIf { candidate.sameWeekConflict },
).joinToString("\n\n")

internal fun swapClearTitle(target: SwapTarget): String = "Clear: ${target.title}"

/** The question before the part is left without anyone. A support role goes for the whole week. */
internal fun swapClearText(target: SwapTarget): String {
    val name = target.currentDisplayName ?: "The current assignment"
    return listOfNotNull(
        target.supportWeekDate?.let { "$name will be removed for the week of ${friendlyDate(it)}." }
            ?: "$name will be removed. The slot will be left empty.",
        // Only choosing somebody fills anything.
        target.alsoChanges?.takeUnless { it == FILLS_BOTH_MEETINGS }?.let { "$it." },
    ).joinToString("\n\n")
}

private const val CLEAR_ASSIGNMENT_LABEL = "Clear assignment"

/**
 * Whether a window is as low as a phone held sideways, or half of one in split screen: buttons under
 * each other would leave the words no room.
 */
internal fun isLowWindow(heightDp: Float): Boolean = heightDp < 480f

/**
 * How many of a dialog's buttons, counted from the last, fit beside each other in [available], each as
 * wide as the others and none narrower than its longest word, given in [narrowest]. The rest go above.
 */
internal fun buttonsBesideEachOther(narrowest: List<Int>, available: Int, gap: Int): Int =
    (narrowest.size downTo 2).firstOrNull { count ->
        narrowest.takeLast(count).max() * count + gap * (count - 1) <= available
    } ?: 1

@Composable
internal fun inLowWindow(): Boolean =
    isLowWindow(with(LocalDensity.current) { LocalWindowInfo.current.containerSize.height.toDp().value })

/** [low]: the buttons go beside each other where they fit, so that the names and the questions have the height there is. */
@OptIn(ExperimentalFoundationApi::class, ExperimentalLayoutApi::class)
@Composable
fun SwapCandidateDialog(
    state: SwapUiState,
    onDismiss: () -> Unit,
    onRetryCandidates: () -> Unit,
    onSave: (String?) -> Unit,
    low: Boolean = inLowWindow(),
) {
    val target = state.target
    if (!target.allowChange) {
        // Nobody new can be chosen here, so the one question is whether to clear it.
        SwapConfirmationDialog(
            title = swapClearTitle(target),
            message = swapClearText(target),
            error = state.error,
            saving = state.saving,
            confirmLabel = CLEAR_ASSIGNMENT_LABEL,
            clears = true,
            dismissLabel = "Cancel",
            low = low,
            onConfirm = { onSave(null) },
            onDismiss = onDismiss,
        )
        return
    }
    var selected by remember(target.key) { mutableStateOf<String?>(null) }
    var reviewing by remember(target.key) { mutableStateOf(false) }
    var searchQuery by remember(target.key) { mutableStateOf("") }
    var hideSameWeekConflicts by remember(target.key) { mutableStateOf(false) }
    val selectedCandidate = state.candidates.firstOrNull { it.id == selected }
    val hasSameWeekConflicts = remember(state.candidates) { state.candidates.any { it.sameWeekConflict } }
    val effectiveHideConflicts = hideSameWeekConflicts && hasSameWeekConflicts
    val filteredCandidates = remember(state.candidates, searchQuery, effectiveHideConflicts) {
        filterSwapCandidates(state.candidates, searchQuery, effectiveHideConflicts)
    }

    LaunchedEffect(state.error) {
        if (state.error != null) reviewing = false
    }
    LaunchedEffect(state.loading, state.candidates) {
        if (
            state.loading ||
            selected != null &&
            selected != REMOVE_CHOICE &&
            state.candidates.none { it.id == selected }
        ) {
            selected = null
            reviewing = false
        }
    }

    val filtersScroll = low || LocalDensity.current.fontScale >= 1.5f
    val filterBar: @Composable () -> Unit = {
        Surface(
            modifier = Modifier.fillMaxWidth(),
            color = MaterialTheme.colorScheme.surface,
            tonalElevation = 6.dp,
        ) {
            Column(
                modifier = Modifier.fillMaxWidth().padding(bottom = 4.dp),
                verticalArrangement = Arrangement.spacedBy(8.dp),
            ) {
                OutlinedTextField(
                    value = searchQuery,
                    onValueChange = { searchQuery = it },
                    label = { Text("Search eligible participants") },
                    singleLine = true,
                    enabled = !state.saving,
                    colors = accessibleOutlinedTextFieldColors(),
                    leadingIcon = {
                        Icon(
                            imageVector = AppIcons.Search,
                            contentDescription = null,
                        )
                    },
                    trailingIcon = if (searchQuery.isNotEmpty()) {
                        {
                            IconButton(
                                onClick = { searchQuery = "" },
                                enabled = !state.saving,
                            ) {
                                Icon(
                                    imageVector = AppIcons.Close,
                                    contentDescription = "Clear search",
                                )
                            }
                        }
                    } else {
                        null
                    },
                    modifier = Modifier
                        .fillMaxWidth()
                        .testTag(SWAP_SEARCH_FIELD_TAG),
                )
                FlowRow(
                    modifier = Modifier.fillMaxWidth(),
                    horizontalArrangement = Arrangement.spacedBy(10.dp),
                    verticalArrangement = Arrangement.spacedBy(6.dp),
                    itemVerticalAlignment = Alignment.CenterVertically,
                ) {
                    if (hasSameWeekConflicts) {
                        FilterChip(
                            selected = effectiveHideConflicts,
                            onClick = { hideSameWeekConflicts = !hideSameWeekConflicts },
                            enabled = !state.saving,
                            label = { Text("Hide same-week conflicts") },
                            leadingIcon = if (effectiveHideConflicts) {
                                {
                                    Icon(
                                        imageVector = AppIcons.Check,
                                        contentDescription = null,
                                        modifier = Modifier.size(FilterChipDefaults.IconSize),
                                    )
                                }
                            } else {
                                null
                            },
                            modifier = Modifier
                                .heightIn(min = 48.dp)
                                .testTag(SWAP_CONFLICT_FILTER_TAG),
                        )
                    }
                    Text(
                        text = swapCandidateCountText(
                            filteredCandidates.size,
                            state.candidates.size,
                        ),
                        style = MaterialTheme.typography.bodyMedium,
                        color = MaterialTheme.colorScheme.onSurfaceVariant,
                        modifier = Modifier
                            .semantics { liveRegion = LiveRegionMode.Polite }
                            .testTag(SWAP_RESULT_COUNT_TAG),
                    )
                }
            }
        }
    }

    FormDialog(
        onDismissRequest = onDismiss,
        usePlatformDefaultWidth = false,
        keepsSizeWithKeyboard = true,
    ) {
        // With the keyboard up, three buttons under each other would leave the names no room. Back closes
        // the keyboard, and then they are there again. In a low window they are beside each other.
        val typing = !low && WindowInsets.isImeVisible
        val list = rememberLazyListState()
        // The names come right under the search then, not below what is said above it.
        val rowsAboveFilterBar = if (state.error == null) 3 else 4
        LaunchedEffect(typing) {
            if (typing) list.scrollToItem(rowsAboveFilterBar)
        }
        // Why a change was refused stands above the names, which may have been scrolled far down.
        LaunchedEffect(state.error) {
            if (state.error != null) list.scrollToItem(0)
        }
        Surface(
            modifier = Modifier.fillMaxWidth(0.94f).fillMaxHeight(if (low || typing) 1f else 0.9f),
            shape = MaterialTheme.shapes.extraLarge,
            tonalElevation = 6.dp,
        ) {
            Column(
                modifier = Modifier.padding(horizontal = 20.dp, vertical = if (typing) 12.dp else 20.dp),
                verticalArrangement = Arrangement.spacedBy(if (typing) 8.dp else 14.dp),
            ) {
                LazyColumn(
                    state = list,
                    modifier = Modifier.fillMaxWidth().weight(1f).selectableGroup(),
                    verticalArrangement = Arrangement.spacedBy(14.dp),
                ) {
                    item {
                        Text(
                            swapTitle(target),
                            style = MaterialTheme.typography.titleLarge,
                            modifier = Modifier.semantics { heading() },
                        )
                    }
                    item {
                        Column(verticalArrangement = Arrangement.spacedBy(4.dp)) {
                            Text(swapCurrentText(target), style = MaterialTheme.typography.bodyLarge)
                            target.currentReason?.let { Text(it, style = MaterialTheme.typography.bodyLarge, fontWeight = FontWeight.Bold) }
                            target.alsoChanges?.let {
                                Text(
                                    it,
                                    style = MaterialTheme.typography.bodyLarge,
                                    color = MaterialTheme.colorScheme.onSurfaceVariant,
                                )
                            }
                        }
                    }

                    state.error?.let { error -> item { SwapErrorPanel(error) } }

                    when {
                        state.loading -> {
                            item {
                                Column(
                                    modifier = Modifier.fillMaxWidth().padding(vertical = 24.dp),
                                    horizontalAlignment = Alignment.CenterHorizontally,
                                    verticalArrangement = Arrangement.spacedBy(12.dp),
                                ) {
                                    CircularProgressIndicator(
                                        modifier = Modifier.semantics {
                                            contentDescription = "Loading eligible replacements"
                                        },
                                    )
                                    Text(
                                        "Finding eligible replacements…",
                                        style = MaterialTheme.typography.bodyLarge,
                                    )
                                }
                            }
                        }
                        state.error != null && state.candidates.isEmpty() -> {
                            item {
                                OutlinedButton(
                                    onClick = onRetryCandidates,
                                    enabled = !state.saving,
                                    modifier = Modifier.fillMaxWidth().heightIn(min = 56.dp),
                                ) {
                                    Text("Try loading names again")
                                }
                            }
                        }
                        state.candidates.isEmpty() -> {
                            item {
                                InfoPanel(
                                    title = "No replacements found",
                                    message = "No eligible replacements are available for this assignment.",
                                    severity = InfoPanelSeverity.Info,
                                )
                            }
                        }
                        else -> {
                            item {
                                Column(verticalArrangement = Arrangement.spacedBy(4.dp)) {
                                    Text(
                                        swapChooseHeading(target),
                                        style = MaterialTheme.typography.titleMedium,
                                        modifier = Modifier.semantics { heading() },
                                    )
                                    Text(
                                        "Select one name. You will review the change before it is saved.",
                                        style = MaterialTheme.typography.bodyLarge,
                                    )
                                    val datesHelp = candidateHistoryHelp(state.candidates) ?: recentDutyHelp(state.candidates)
                                    datesHelp?.let {
                                        Text(it, style = MaterialTheme.typography.bodyMedium)
                                    }
                                }
                            }
                            // Stays in sight while the names scroll, unless it would leave them little room.
                            if (filtersScroll) {
                                item(key = "swap-filter-bar") { filterBar() }
                            } else {
                                stickyHeader(key = "swap-filter-bar") { filterBar() }
                            }
                            if (filteredCandidates.isEmpty()) {
                                item(key = "swap-empty-matches") {
                                    Column(verticalArrangement = Arrangement.spacedBy(10.dp)) {
                                        InfoPanel(
                                            title = "No matching names",
                                            message = "No eligible names match the current search or conflict filter.",
                                            severity = InfoPanelSeverity.Info,
                                        )
                                        OutlinedButton(
                                            onClick = {
                                                searchQuery = ""
                                                hideSameWeekConflicts = false
                                            },
                                            enabled = !state.saving,
                                            modifier = Modifier.fillMaxWidth().heightIn(min = 56.dp),
                                        ) {
                                            Text("Clear filters", textAlign = TextAlign.Center)
                                        }
                                    }
                                }
                            } else {
                                items(filteredCandidates, key = { it.id }) { candidate ->
                                    val isCurrent = candidate.id == target.currentParticipantId
                                    val isSelected = selected == candidate.id
                                    SwapCandidateChoice(
                                        candidate = candidate,
                                        isCurrent = isCurrent,
                                        isSelected = isSelected,
                                        saving = state.saving,
                                        onSelect = { selected = candidate.id },
                                    )
                                }
                            }
                        }
                    }
                }

                Column(verticalArrangement = Arrangement.spacedBy(10.dp)) {
                    selectedCandidate?.let {
                        Text(
                            "Selected: ${it.displayName}",
                            style = MaterialTheme.typography.titleMedium,
                        )
                    }
                    DialogButtons(low = low) { buttonModifier ->
                        if (target.allowClear && !typing) {
                            OutlinedButton(
                                onClick = {
                                    selected = REMOVE_CHOICE
                                    reviewing = true
                                },
                                enabled = !state.loading && !state.saving,
                                colors = ButtonDefaults.outlinedButtonColors(contentColor = MaterialTheme.colorScheme.error),
                                modifier = buttonModifier,
                            ) {
                                Text(CLEAR_ASSIGNMENT_LABEL, textAlign = TextAlign.Center)
                            }
                        }
                        Button(
                            onClick = { reviewing = true },
                            enabled = selectedCandidate != null && !state.saving,
                            modifier = buttonModifier,
                        ) {
                            if (state.saving) {
                                SavingButtonContent()
                            } else {
                                Text("Review change", textAlign = TextAlign.Center)
                            }
                        }
                        if (!typing) {
                            OutlinedButton(
                                onClick = onDismiss,
                                enabled = !state.saving,
                                modifier = buttonModifier,
                            ) {
                                Text("Cancel", textAlign = TextAlign.Center)
                            }
                        }
                    }
                }
            }
        }
    }

    val removing = selected == REMOVE_CHOICE
    if (reviewing && (removing || selectedCandidate != null)) {
        SwapConfirmationDialog(
            title = if (removing) swapClearTitle(target) else swapReviewTitle(target),
            message = selectedCandidate?.let { swapReviewText(target, it) } ?: swapClearText(target),
            // A refusal closes this one and shows above the names.
            error = null,
            saving = state.saving,
            confirmLabel = if (removing) CLEAR_ASSIGNMENT_LABEL else "Save change",
            clears = removing,
            dismissLabel = "Go back",
            low = low,
            onConfirm = { onSave(if (removing) null else selected) },
            onDismiss = { reviewing = false },
        )
    }
}

@Composable
private fun SwapErrorPanel(error: String) {
    InfoPanel(title = "Couldn’t complete the change", message = error, severity = InfoPanelSeverity.Error)
}

@Composable
internal fun SwapCandidateChoice(
    candidate: Candidate,
    isCurrent: Boolean,
    isSelected: Boolean,
    saving: Boolean,
    onSelect: () -> Unit,
    modifier: Modifier = Modifier,
) {
    val historyLines = swapCandidateLines(candidate, isCurrent)
    val candidateDescription = buildString {
        append(candidate.displayName)
        when {
            isCurrent -> append(", current assignment")
            candidate.blockedReason != null -> append(", ").append(candidate.blockedReason.replaceFirstChar(Char::lowercase))
            candidate.sameWeekConflict ->
                append(", already has an assignment this week, review required")
            candidate.workedPreviousWeek -> append(", had an assignment last week")
        }
        candidate.dutyNote?.let { append(", ").append(it.replaceFirstChar(Char::lowercase)) }
        if (candidate.regularConductor) append(", ").append(REGULAR_CONDUCTOR_NOTE.replaceFirstChar(Char::lowercase))
        if (!isCurrent && candidate.onSupportRoster) append(", ").append(ON_SUPPORT_ROSTER_NOTE.replaceFirstChar(Char::lowercase))
        historyLines.forEach { append(", ").append(it.replaceFirstChar(Char::lowercase)) }
    }
    val enabled = !isCurrent && !saving && candidate.blockedReason == null
    val nameLineHeight = with(LocalDensity.current) {
        MaterialTheme.typography.bodyLarge.lineHeight.toDp()
    }
    val controlTopPadding = ((nameLineHeight - 48.dp) / 2f).coerceAtLeast(0.dp)
    val nameTopPadding = ((48.dp - nameLineHeight) / 2f).coerceAtLeast(0.dp)
    Surface(
        modifier = modifier
            .fillMaxWidth()
            .heightIn(min = 72.dp)
            .clearAndSetSemantics {
                contentDescription = candidateDescription
                role = Role.RadioButton
                semanticsSelected = isSelected
                if (enabled) {
                    onClick(label = "Select ${candidate.displayName}") {
                        onSelect()
                        true
                    }
                } else {
                    disabled()
                }
            }
            .selectable(
                selected = isSelected,
                enabled = enabled,
                role = Role.RadioButton,
                onClick = onSelect,
            ),
        shape = MaterialTheme.shapes.medium,
        color = if (isSelected) {
            MaterialTheme.colorScheme.primaryContainer
        } else {
            MaterialTheme.colorScheme.surfaceVariant
        },
        contentColor = if (isSelected) {
            MaterialTheme.colorScheme.onPrimaryContainer
        } else {
            MaterialTheme.colorScheme.onSurfaceVariant
        },
    ) {
        Row(
            modifier = Modifier.fillMaxWidth().padding(horizontal = 12.dp, vertical = 12.dp),
            horizontalArrangement = Arrangement.spacedBy(12.dp),
            verticalAlignment = Alignment.Top,
        ) {
            Box(
                modifier = Modifier
                    .padding(top = controlTopPadding)
                    .size(48.dp),
                contentAlignment = Alignment.Center,
            ) {
                RadioButton(
                    selected = isSelected,
                    onClick = null,
                    enabled = enabled,
                    modifier = Modifier.testTag(SWAP_CANDIDATE_CONTROL_ANCHOR_TAG),
                )
            }
            Column(
                modifier = Modifier.weight(1f),
                verticalArrangement = Arrangement.spacedBy(4.dp),
            ) {
                Box(
                    modifier = Modifier
                        .fillMaxWidth()
                        .heightIn(min = 48.dp),
                    contentAlignment = Alignment.TopStart,
                ) {
                    Text(
                        candidate.displayName,
                        style = MaterialTheme.typography.bodyLarge,
                        modifier = Modifier
                            .padding(top = nameTopPadding)
                            .testTag(SWAP_CANDIDATE_NAME_TEXT_TAG),
                    )
                }
                when {
                    isCurrent -> Text(
                        "Current assignment",
                        style = MaterialTheme.typography.bodyMedium,
                    )
                    candidate.blockedReason != null -> StatusBadge(kind = StatusKind.NeedsReview, label = candidate.blockedReason)
                    candidate.sameWeekConflict -> StatusBadge(
                        kind = StatusKind.NeedsReview,
                        label = "Already has an assignment this week — review required",
                    )
                    candidate.workedPreviousWeek -> Text(
                        "Had an assignment last week",
                        style = MaterialTheme.typography.bodyMedium,
                    )
                }
                candidate.dutyNote?.let { Text(it, style = MaterialTheme.typography.bodyMedium) }
                if (candidate.regularConductor) Text(REGULAR_CONDUCTOR_NOTE, style = MaterialTheme.typography.bodyMedium)
                // He may still take the talk duty; the support roster then needs someone else.
                if (!isCurrent && candidate.onSupportRoster) {
                    Text(ON_SUPPORT_ROSTER_NOTE, style = MaterialTheme.typography.bodyMedium)
                }
                historyLines.forEach { Text(it, style = MaterialTheme.typography.bodyMedium) }
            }
        }
    }
}

@Composable
private fun SavingButtonContent() {
    ButtonProgressIndicator()
    Text("Saving…", modifier = Modifier.padding(start = 10.dp))
}

/** The dialog's buttons: under each other, or in a [low] window as many beside each other as fit. */
@Composable
private fun DialogButtons(low: Boolean, buttons: @Composable (Modifier) -> Unit) {
    val button = Modifier.heightIn(min = 56.dp)
    if (!low) {
        Column(verticalArrangement = Arrangement.spacedBy(10.dp)) { buttons(button.fillMaxWidth()) }
        return
    }
    Layout(content = { buttons(button) }, modifier = Modifier.fillMaxWidth()) { measurables, constraints ->
        val gap = 10.dp.roundToPx()
        val width = constraints.maxWidth
        val beside = buttonsBesideEachOther(measurables.map { it.minIntrinsicWidth(Constraints.Infinity) }, width, gap)
        val rows = measurables.dropLast(beside).map { listOf(it) } + listOf(measurables.takeLast(beside))
        val placed = rows.map { row ->
            val each = (width - gap * (row.size - 1)) / row.size
            val height = row.maxOf { it.minIntrinsicHeight(each) }
            row.map { it.measure(Constraints.fixed(each, height)) }
        }
        layout(width, placed.sumOf { it.first().height } + gap * (placed.size - 1)) {
            var top = 0
            placed.forEach { row ->
                row.forEachIndexed { index, item -> item.placeRelative(index * (item.width + gap), top) }
                top += row.first().height + gap
            }
        }
    }
}

@Composable
private fun SwapConfirmationDialog(
    title: String,
    message: String,
    error: String?,
    saving: Boolean,
    confirmLabel: String,
    /** The button takes a person away, so it is red. */
    clears: Boolean,
    dismissLabel: String,
    low: Boolean,
    onConfirm: () -> Unit,
    onDismiss: () -> Unit,
) {
    Dialog(
        onDismissRequest = { if (!saving) onDismiss() },
        properties = secureDialogProperties(usePlatformDefaultWidth = false),
    ) {
        SecureDialogWindow()
        Surface(
            // As tall as what is in it. A part of the window's height would be taken twice: Android
            // measures the window again at the height that came out the first time.
            modifier = Modifier.fillMaxWidth(0.94f),
            shape = MaterialTheme.shapes.extraLarge,
            tonalElevation = 6.dp,
        ) {
            Column(
                modifier = Modifier.padding(20.dp),
                verticalArrangement = Arrangement.spacedBy(14.dp),
            ) {
                LazyColumn(
                    modifier = Modifier.fillMaxWidth().weight(1f, fill = false),
                    verticalArrangement = Arrangement.spacedBy(14.dp),
                ) {
                    item {
                        Text(
                            title,
                            style = MaterialTheme.typography.titleLarge,
                            modifier = Modifier.semantics { heading() },
                        )
                    }
                    item {
                        Text(message, style = MaterialTheme.typography.bodyLarge)
                    }
                    error?.let { item { SwapErrorPanel(it) } }
                }
                DialogButtons(low = low) { buttonModifier ->
                    Button(
                        onClick = onConfirm,
                        enabled = !saving,
                        colors = if (clears) {
                            ButtonDefaults.buttonColors(
                                containerColor = MaterialTheme.colorScheme.error,
                                contentColor = MaterialTheme.colorScheme.onError,
                            )
                        } else {
                            ButtonDefaults.buttonColors()
                        },
                        modifier = buttonModifier,
                    ) {
                        if (saving) {
                            SavingButtonContent()
                        } else {
                            Text(confirmLabel, textAlign = TextAlign.Center)
                        }
                    }
                    OutlinedButton(
                        onClick = onDismiss,
                        enabled = !saving,
                        modifier = buttonModifier,
                    ) {
                        Text(dismissLabel, textAlign = TextAlign.Center)
                    }
                }
            }
        }
    }
}

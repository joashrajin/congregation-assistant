package za.org.congregationassistant.ui.screens

import androidx.compose.foundation.layout.Arrangement
import androidx.compose.foundation.layout.Column
import androidx.compose.foundation.layout.FlowRow
import androidx.compose.foundation.layout.fillMaxWidth
import androidx.compose.foundation.layout.heightIn
import androidx.compose.foundation.lazy.LazyListScope
import androidx.compose.foundation.lazy.items
import androidx.compose.material3.FilterChip
import androidx.compose.material3.MaterialTheme
import androidx.compose.material3.OutlinedTextField
import androidx.compose.material3.Text
import androidx.compose.material3.TextButton
import androidx.compose.runtime.Composable
import androidx.compose.runtime.MutableState
import androidx.compose.runtime.mutableStateOf
import androidx.compose.runtime.saveable.listSaver
import androidx.compose.ui.Modifier
import androidx.compose.ui.semantics.LiveRegionMode
import androidx.compose.ui.semantics.contentDescription
import androidx.compose.ui.semantics.heading
import androidx.compose.ui.semantics.liveRegion
import androidx.compose.ui.semantics.semantics
import java.text.Normalizer
import java.util.Locale
import za.org.congregationassistant.data.ShepherdingLastVisit
import za.org.congregationassistant.data.ShepherdingOverview
import za.org.congregationassistant.data.ShepherdingSkip
import za.org.congregationassistant.ui.ShepherdingDialog
import za.org.congregationassistant.ui.ShepherdingUiState
import za.org.congregationassistant.ui.components.AppCard
import za.org.congregationassistant.ui.components.ChoiceSwitcher
import za.org.congregationassistant.ui.components.InfoPanel
import za.org.congregationassistant.ui.components.InfoPanelSeverity
import za.org.congregationassistant.ui.components.StatusBadge
import za.org.congregationassistant.ui.components.StatusKind
import za.org.congregationassistant.ui.theme.Dimens

/*
 * More > Shepherding > Last visits: when each publisher was last visited, with the same words,
 * count and choices as the WordPress console and the iPhone/iPad web app.
 */

/** Said for a publisher with no visit recorded: an earlier one may not have been written down. */
internal const val NO_VISIT_RECORDED = "No visit recorded"

/** What the last visits show. */
internal data class LastVisitsFilters(
    val everyone: Boolean = false,
    /** A group's name, "" for publishers in no group, null for all groups. */
    val group: String? = null,
    val query: String = "",
)

internal val LastVisitsFiltersSaver = listSaver<MutableState<LastVisitsFilters>, Any?>(
    save = { listOf(it.value.everyone, it.value.group, it.value.query) },
    restore = { mutableStateOf(LastVisitsFilters(it[0] as Boolean, it[1] as String?, it[2] as String)) },
)

private val DIGITS = Regex("\\d+")
private val ACCENTS = Regex("\\p{M}+")

/** The groups to choose from, Group 2 before Group 10, and those in no group ("") last. */
internal fun lastVisitGroups(publishers: List<ShepherdingLastVisit>): List<String> =
    publishers.map { it.groupName.orEmpty() }.distinct().sortedWith(
        compareBy<String> { it.isEmpty() }
            .thenBy { label -> label.lowercase(Locale.ROOT).replace(DIGITS) { it.value.padStart(8, '0') } },
    )

private fun plainName(value: String): String = Normalizer.normalize(value, Normalizer.Form.NFD).replace(ACCENTS, "")

/** The publishers of the chosen group, whom the count is about; a group no longer listed means all. */
internal fun lastVisitsInGroup(publishers: List<ShepherdingLastVisit>, group: String?): List<ShepherdingLastVisit> =
    if (group == null || publishers.none { it.groupName.orEmpty() == group }) {
        publishers
    } else {
        publishers.filter { it.groupName.orEmpty() == group }
    }

/** Those the list shows, in WordPress's order: whoever needs a visit most comes first. */
internal fun lastVisitsShown(publishers: List<ShepherdingLastVisit>, filters: LastVisitsFilters): List<ShepherdingLastVisit> {
    val words = searchWords(plainName(filters.query))
    return lastVisitsInGroup(publishers, filters.group).filter { person ->
        (filters.everyone || person.due) &&
            plainName(person.displayName).lowercase(Locale.ROOT).let { name -> words.all(name::contains) }
    }
}

/** "8 of 74 due", with how many of those have no visit recorded, and how many are skipped. */
internal fun lastVisitsCount(publishers: List<ShepherdingLastVisit>): String {
    val due = publishers.filter { it.due }
    val unrecorded = due.count { it.lastVisitDate == null }
    val skipped = publishers.count { it.skippedUntil != null }
    return "${due.size} of ${publishers.size} due" +
        (if (unrecorded > 0) ", including $unrecorded with no visit recorded" else "") +
        if (skipped > 0) "; $skipped skipped" else ""
}

/** The question before [person] is skipped, or null: not due, or a plugin that knows no skips. */
internal fun skipQuestion(person: ShepherdingLastVisit, overview: ShepherdingOverview): ShepherdingDialog.ConfirmSkip? {
    val until = overview.skipUntil.takeIf { person.due } ?: return null
    return ShepherdingDialog.ConfirmSkip(ShepherdingSkip(person.id, skip = true, skippedUntil = until), person.displayName, overview.dueAfterMonths)
}

internal fun skipLabel(months: Int): String = "Skip for $months months"

internal fun skipQuestionTitle(dialog: ShepherdingDialog.ConfirmSkip): String = "Skip ${dialog.name} for ${dialog.months} months?"

internal fun skipQuestionText(dialog: ShepherdingDialog.ConfirmSkip): String =
    "${dialog.name} will not be due for a visit until ${shortDate(dialog.skip.skippedUntil)}. " +
        "All elders see this, and a visit before then still counts."

/** Said once the publisher is skipped. */
internal fun skippedNotice(dialog: ShepherdingDialog.ConfirmSkip): String =
    "${dialog.name} is skipped until ${shortDate(dialog.skip.skippedUntil)}."

internal fun skippedText(person: ShepherdingLastVisit): String? = person.skippedUntil?.let { "Skipped until ${shortDate(it)}" }

internal fun lastVisitText(person: ShepherdingLastVisit): String =
    person.lastVisitDate?.let { "Last visit: ${shortDate(it)}" } ?: NO_VISIT_RECORDED

/** The planned call to this publisher, or null when none is coming. */
internal fun plannedVisitText(person: ShepherdingLastVisit): String? =
    if (person.visitPlanned) "Visit planned: ${person.plannedVisitDate?.let(::shortDate) ?: "Date TBD"}" else null

internal fun lastVisitsIntro(overview: ShepherdingOverview): String =
    "The last completed call to each publisher. A publisher is due when that was more than ${overview.dueAfterMonths} months ago, " +
        "or when no visit is recorded: an earlier visit may not have been written down here." +
        if (overview.ownFamilyLeftOut) " You and anyone in your emergency family are not listed." else ""

internal fun LazyListScope.lastVisitsItems(
    state: ShepherdingUiState?,
    filtersState: MutableState<LastVisitsFilters>,
    onRetry: () -> Unit,
    onAddCall: (String) -> Unit,
    onSkip: (ShepherdingDialog.ConfirmSkip) -> Unit,
    onUndoSkip: (String) -> Unit,
) {
    val overview = state?.lastVisits
    // A call is added in the calls' own form, so without the calls their problem is said here too.
    val problem = state?.lastVisitsError ?: state?.loadError?.takeIf { state.bundle == null }
    if (problem != null) {
        item(key = "lv-load-error") {
            InfoPanel(
                title = if (state?.lastVisitsError != null) "Couldn’t load the last visits" else "Couldn’t load the calls",
                message = problem,
                severity = InfoPanelSeverity.Error,
                live = true,
                extraContent = {
                    TextButton(onClick = onRetry, enabled = state?.loading != true && state?.lastVisitsLoading != true) { Text("Try again") }
                },
            )
        }
    }
    if (overview == null) {
        if (problem == null) {
            item(key = "lv-loading") { Text("Loading last visits…", style = MaterialTheme.typography.bodyLarge) }
        }
        return
    }
    val filters = filtersState.value
    val groups = lastVisitGroups(overview.publishers)
    val shown = lastVisitsShown(overview.publishers, filters)
    item(key = "lv-intro") {
        Text(lastVisitsIntro(overview), style = MaterialTheme.typography.bodyMedium, color = MaterialTheme.colorScheme.onSurfaceVariant)
    }
    item(key = "lv-count") {
        Text(
            lastVisitsCount(lastVisitsInGroup(overview.publishers, filters.group)),
            style = MaterialTheme.typography.titleMedium,
            modifier = Modifier.semantics { liveRegion = LiveRegionMode.Polite },
        )
    }
    item(key = "lv-filters") {
        Column(verticalArrangement = Arrangement.spacedBy(Dimens.spaceSm)) {
            ChoiceSwitcher(
                options = listOf("Due", "Everyone"),
                selectedIndex = if (filters.everyone) 1 else 0,
                onSelect = { filtersState.value = filters.copy(everyone = it == 1) },
            )
            if (groups.size > 1) {
                val chosen = filters.group?.takeIf { it in groups }
                FlowRow(horizontalArrangement = Arrangement.spacedBy(Dimens.spaceXs)) {
                    (listOf<String?>(null) + groups).forEach { group ->
                        FilterChip(
                            selected = chosen == group,
                            onClick = { filtersState.value = filters.copy(group = group) },
                            label = { Text(if (group == null) "All groups" else group.ifEmpty { "No group" }) },
                        )
                    }
                }
            }
            OutlinedTextField(
                value = filters.query,
                onValueChange = { filtersState.value = filtersState.value.copy(query = it.take(80)) },
                label = { Text("Find a publisher") },
                singleLine = true,
                modifier = Modifier.fillMaxWidth(),
            )
        }
    }
    if (shown.isEmpty()) {
        item(key = "lv-empty") {
            Text(
                if (filters.query.isBlank()) "No one is due for a visit." else "No publishers match.",
                style = MaterialTheme.typography.bodyLarge,
            )
        }
    }
    val offered = state.bundle?.households.orEmpty().mapTo(HashSet()) { it.id }
    items(shown, key = { "lv:${it.id}" }) { person ->
        LastVisitCard(
            person = person,
            skipQuestion = skipQuestion(person, overview),
            canAdd = !state.saving && person.id in offered,
            // The question is hosted with the calls, as every Shepherding dialog is.
            canSkip = !state.saving && state.bundle != null,
            onAddCall = { onAddCall(person.id) },
            onSkip = onSkip,
            onUndoSkip = { onUndoSkip(person.id) },
        )
    }
}

@Composable
private fun LastVisitCard(
    person: ShepherdingLastVisit,
    skipQuestion: ShepherdingDialog.ConfirmSkip?,
    canAdd: Boolean,
    canSkip: Boolean,
    onAddCall: () -> Unit,
    onSkip: (ShepherdingDialog.ConfirmSkip) -> Unit,
    onUndoSkip: () -> Unit,
) {
    AppCard(verticalArrangement = Arrangement.spacedBy(Dimens.spaceXs)) {
        Text(person.displayName, style = MaterialTheme.typography.titleMedium, modifier = Modifier.semantics { heading() })
        person.groupName?.let {
            Text(it, style = MaterialTheme.typography.bodyMedium, color = MaterialTheme.colorScheme.onSurfaceVariant)
        }
        Text(lastVisitText(person), style = MaterialTheme.typography.bodyLarge)
        // No record has its own words, not the badge.
        if (person.due && person.lastVisitDate != null) StatusBadge(kind = StatusKind.NeedsReview, label = "Due")
        skippedText(person)?.let { Text(it, style = MaterialTheme.typography.bodyLarge) }
        plannedVisitText(person)?.let { Text(it, style = MaterialTheme.typography.bodyLarge) }
        FlowRow(horizontalArrangement = Arrangement.spacedBy(Dimens.spaceSm)) {
            LastVisitButton("Add call", person.displayName, enabled = canAdd, onClick = onAddCall)
            if (person.skippedUntil != null) {
                LastVisitButton("Undo skip", person.displayName, enabled = canSkip, onClick = onUndoSkip)
            } else if (skipQuestion != null) {
                LastVisitButton(skipLabel(skipQuestion.months), person.displayName, enabled = canSkip, onClick = { onSkip(skipQuestion) })
            }
        }
    }
}

@Composable
private fun LastVisitButton(label: String, name: String, enabled: Boolean, onClick: () -> Unit) {
    TextButton(
        onClick = onClick,
        enabled = enabled,
        modifier = Modifier.heightIn(min = Dimens.minTouchTarget).semantics { contentDescription = "$label: $name" },
    ) { Text(label) }
}

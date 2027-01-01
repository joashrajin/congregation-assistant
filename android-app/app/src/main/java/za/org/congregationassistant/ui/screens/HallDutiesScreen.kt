package za.org.congregationassistant.ui.screens

import androidx.compose.foundation.layout.Arrangement
import androidx.compose.foundation.layout.Column
import androidx.compose.foundation.layout.PaddingValues
import androidx.compose.foundation.layout.FlowRow
import androidx.compose.foundation.layout.fillMaxWidth
import androidx.compose.foundation.layout.fillMaxSize
import androidx.compose.foundation.layout.heightIn
import androidx.compose.foundation.lazy.LazyColumn
import androidx.compose.foundation.lazy.items
import androidx.compose.foundation.selection.selectableGroup
import androidx.compose.material3.AlertDialog
import androidx.compose.material3.MaterialTheme
import androidx.compose.material3.OutlinedButton
import androidx.compose.material3.Text
import androidx.compose.material3.TextButton
import za.org.congregationassistant.ui.components.AppPullToRefreshBox
import androidx.compose.runtime.Composable
import androidx.compose.runtime.getValue
import androidx.compose.runtime.key
import androidx.compose.runtime.mutableIntStateOf
import androidx.compose.runtime.mutableStateOf
import androidx.compose.runtime.remember
import androidx.compose.runtime.saveable.Saver
import androidx.compose.runtime.saveable.rememberSaveable
import androidx.compose.runtime.setValue
import androidx.compose.ui.Modifier
import androidx.compose.ui.platform.testTag
import androidx.compose.ui.semantics.LiveRegionMode
import androidx.compose.ui.semantics.heading
import androidx.compose.ui.semantics.liveRegion
import androidx.compose.ui.semantics.semantics
import java.time.DayOfWeek
import java.time.LocalDate
import java.time.format.DateTimeFormatter
import java.time.temporal.TemporalAdjusters
import java.util.Locale
import za.org.congregationassistant.data.HallDuty
import za.org.congregationassistant.data.HallDutyAssignee
import za.org.congregationassistant.data.HallDutyChoice
import za.org.congregationassistant.data.HallDutyFill
import za.org.congregationassistant.data.HallDutyPlan
import za.org.congregationassistant.data.HallDutyWeek
import za.org.congregationassistant.data.HallDutyWeekChange
import za.org.congregationassistant.data.JsonCodec
import za.org.congregationassistant.ui.components.AppCard
import za.org.congregationassistant.ui.components.InfoPanel
import za.org.congregationassistant.ui.components.InfoPanelSeverity
import za.org.congregationassistant.ui.components.LoadErrorPanel
import za.org.congregationassistant.ui.components.SectionHeading
import za.org.congregationassistant.ui.components.SelectableChoiceRow
import za.org.congregationassistant.ui.theme.Dimens

internal const val HALL_DUTIES_PULL_TO_REFRESH_TAG = "hall-duties-pull-to-refresh"
internal const val OWN_HALL_DUTY_TAG = "own-hall-duty"
internal const val HALL_WEEK_DIALOG_TAG = "hall-week-dialog"
internal const val HALL_FILL_DIALOG_TAG = "hall-fill-dialog"
internal const val HALL_FILL_BUTTON_TAG = "hall-fill-button"
internal const val HALL_ROTA_SHARE_BUTTON_TAG = "hall-rota-share-button"
internal const val HALL_FILL_PATTERN_TAG = "hall-fill-pattern"

/** "12 – 18 Oct 2026": the week from its Monday to its Sunday. */
internal fun hallWeekRange(weekStart: String): String {
    val monday = runCatching { LocalDate.parse(weekStart) }.getOrNull() ?: return weekStart
    val sunday = monday.plusDays(6)
    val dayMonth = DateTimeFormatter.ofPattern("d MMM", Locale.getDefault())
    val full = DateTimeFormatter.ofPattern("d MMM yyyy", Locale.getDefault())
    return "${monday.format(dayMonth)} – ${sunday.format(full)}"
}

/** Who does a duty, or "Not planned yet". */
internal fun hallDutyAssigneeText(assignee: HallDutyAssignee?): String =
    assignee?.label ?: "Not planned yet"

/** What this phone's publisher's group does in one week, this one or the next, cleaning first. */
internal data class OwnHallDutyWeek(val weekStart: String, val nextWeek: Boolean, val duties: List<HallDuty>)

/**
 * The weeks the Overview tells this phone's publisher about: this week and next week, each only
 * when their group has a duty in it. Next week's shows from this week's Monday on, because a
 * reminder counts to the duty's Monday and can come 7 days before it, or the day before, a
 * Sunday: the Overview it opens must already have the duty.
 *
 * [siteToday] is the congregation's date now. It moves the weeks on when the plan was loaded in
 * an earlier week; it never moves them back.
 */
internal fun ownHallDutyWeeks(plan: HallDutyPlan?, siteToday: LocalDate? = null): List<OwnHallDutyWeek> {
    val group = plan?.ownGroupId ?: return emptyList()
    val loadedIn = runCatching { LocalDate.parse(plan.thisWeek) }.getOrNull() ?: return emptyList()
    val now = siteToday?.with(TemporalAdjusters.previousOrSame(DayOfWeek.MONDAY))
    val thisWeek = if (now != null && now.isAfter(loadedIn)) now else loadedIn
    return listOf(thisWeek to false, thisWeek.plusWeeks(1) to true).mapNotNull { (monday, nextWeek) ->
        val week = plan.weeks.firstOrNull { it.weekStart == monday.toString() } ?: return@mapNotNull null
        HallDuty.entries
            .filter { duty -> week.assignee(duty)?.let { !it.shared && it.groupId == group } == true }
            .takeIf { it.isNotEmpty() }
            ?.let { duties -> OwnHallDutyWeek(week.weekStart, nextWeek, duties) }
    }
}

/** The editor's starting choice for a duty. A plugin before 0.1.200 names no congregation: Shared. */
internal fun hallDutyChoice(assignee: HallDutyAssignee?): HallDutyChoice = when {
    assignee == null -> HallDutyChoice.NotPlanned
    assignee.shared -> assignee.congregationId?.let(HallDutyChoice::Congregation) ?: HallDutyChoice.Shared
    else -> assignee.groupId?.let(HallDutyChoice::Group) ?: HallDutyChoice.NotPlanned
}

/** One editor option: its choice, title and explanation. */
internal data class HallDutyOption(val choice: HallDutyChoice, val title: String, val explanation: String?)

internal const val HALL_CONGREGATION_EXPLANATION = "They do it; we are not assigned"

/**
 * What an editor can choose for one duty: each active group, each other congregation at the
 * hall, or nobody yet. A group that has since closed, or a congregation no longer listed,
 * stays listed while it is still chosen, so saving the other duty never changes it. A plugin
 * before 0.1.200 lists no congregations and offers its single shared congregation instead.
 */
internal fun hallDutyOptions(plan: HallDutyPlan, saved: HallDutyAssignee?): List<HallDutyOption> = buildList {
    // A group needs no caption beyond its name; only this phone's own group is marked.
    plan.groups.forEach { group ->
        add(HallDutyOption(HallDutyChoice.Group(group.id), group.label, "Your group".takeIf { group.id == plan.ownGroupId }))
    }
    if (saved != null && !saved.shared && saved.groupId != null && plan.groups.none { it.id == saved.groupId }) {
        add(HallDutyOption(HallDutyChoice.Group(saved.groupId), saved.label, "This group has closed"))
    }
    val congregations = plan.congregations
    if (congregations == null) {
        add(HallDutyOption(HallDutyChoice.Shared, plan.sharedCongregation, HALL_CONGREGATION_EXPLANATION))
    } else {
        congregations.forEach { congregation ->
            add(HallDutyOption(HallDutyChoice.Congregation(congregation.id), congregation.name, HALL_CONGREGATION_EXPLANATION))
        }
        val held = saved?.congregationId
        if (saved != null && saved.shared && held != null && congregations.none { it.id == held }) {
            add(HallDutyOption(HallDutyChoice.Congregation(held), saved.label, "No longer listed for the hall"))
        }
    }
    add(HallDutyOption(HallDutyChoice.NotPlanned, "Not planned yet", "Nobody is chosen for this week"))
}

/**
 * What the rotation helper's pattern can hold: each active group, then each other
 * congregation at the hall. Empty with a plugin before 0.1.200, which has no helper.
 */
internal fun hallPatternOptions(plan: HallDutyPlan): List<HallDutyOption> {
    val congregations = plan.congregations ?: return emptyList()
    return plan.groups.map { group ->
        HallDutyOption(HallDutyChoice.Group(group.id), group.label, "Your group".takeIf { group.id == plan.ownGroupId })
    } + congregations.map { congregation ->
        HallDutyOption(HallDutyChoice.Congregation(congregation.id), congregation.name, null)
    }
}

/** Whether this plugin has the rotation helper and the rota PDF (0.1.200 and later). */
internal fun hallRotaToolsAvailable(plan: HallDutyPlan): Boolean = plan.canEdit && plan.congregations != null

/** Who week [index] of a run gets: the pattern's entries in turn, round and round. */
internal fun hallPatternChoiceFor(pattern: List<HallDutyChoice>, index: Int): HallDutyChoice? =
    if (pattern.isEmpty() || index < 0) null else pattern[index % pattern.size]

/** "Group 1, Lakeside, Group 2": the pattern by name, or null when it is empty. */
internal fun hallPatternText(plan: HallDutyPlan, pattern: List<HallDutyChoice>): String? {
    if (pattern.isEmpty()) return null
    val names = hallPatternOptions(plan).associate { it.choice to it.title }
    return pattern.joinToString(", ") { names[it] ?: "?" }
}

/** How many weeks the rotation helper can fill: 4, 8, 13, 26 or 52 (the plugin allows 1 to 60). */
internal val HALL_FILL_WEEK_COUNTS = listOf(4, 8, 13, 26, 52)

/** The duties the rotation helper fills: both, cleaning only, or gardening only. */
internal val HALL_FILL_DUTY_CHOICES = listOf(
    listOf(HallDuty.CLEANING, HallDuty.GARDENING) to "Hall cleaning and gardening",
    listOf(HallDuty.CLEANING) to "Hall cleaning only",
    listOf(HallDuty.GARDENING) to "Gardening only",
)

/** Every planned week, for the Coordinator and cleaning coordinators. */
@Composable
internal fun HallDutiesScreen(
    plan: HallDutyPlan?,
    loading: Boolean,
    onRefresh: () -> Unit,
    onEditWeek: (String) -> Unit,
    onFillWeeks: () -> Unit = {},
    onShareRota: () -> Unit = {},
    rotaPdfBusy: Boolean = false,
    loadError: String? = null,
) {
    AppPullToRefreshBox(
        isRefreshing = loading,
        onRefresh = { if (!loading) onRefresh() },
        modifier = Modifier
            .fillMaxSize()
            .testTag(HALL_DUTIES_PULL_TO_REFRESH_TAG),
    ) {
        LazyColumn(
            modifier = Modifier.fillMaxSize(),
            contentPadding = PaddingValues(
                horizontal = Dimens.screenPadding,
                vertical = Dimens.screenPaddingVertical,
            ),
            verticalArrangement = Arrangement.spacedBy(Dimens.listSpacing),
        ) {
            if (plan == null) {
                item {
                    if (loading) {
                        InfoPanel(
                            message = "Loading hall cleaning…",
                            severity = InfoPanelSeverity.Info,
                        )
                    } else {
                        LoadErrorPanel(
                            title = "Hall cleaning unavailable",
                            message = loadError ?: "Couldn’t load hall cleaning. Check your connection and try again.",
                            loading = false,
                            onRetry = onRefresh,
                        )
                    }
                }
            } else {
                if (hallRotaToolsAvailable(plan)) {
                    item(key = "hall-tools") {
                        HallRotaTools(onFillWeeks = onFillWeeks, onShareRota = onShareRota, rotaPdfBusy = rotaPdfBusy)
                    }
                }
                // Each week's card says who cleans and who gardens; no introduction needed.
                items(plan.weeks, key = { "hall-week:${it.weekStart}" }) { week ->
                    HallWeekCard(
                        week = week,
                        thisWeek = week.weekStart == plan.thisWeek,
                        onEdit = { onEditWeek(week.weekStart) }.takeIf { plan.canEdit },
                    )
                }
            }
        }
    }
}

/** The rotation helper and the rota PDF, for the Coordinator and cleaning coordinators. */
@Composable
private fun HallRotaTools(onFillWeeks: () -> Unit, onShareRota: () -> Unit, rotaPdfBusy: Boolean) {
    AppCard(verticalArrangement = Arrangement.spacedBy(Dimens.spaceXs)) {
        Text(
            "Plan several weeks",
            style = MaterialTheme.typography.titleMedium,
            modifier = Modifier.semantics { heading() },
        )
        Text(
            "Fill weeks nobody is planned for with groups and congregations in turn, or share the rota with the other congregations. The rota shows congregations only, not groups.",
            style = MaterialTheme.typography.bodyMedium,
            color = MaterialTheme.colorScheme.onSurfaceVariant,
        )
        OutlinedButton(
            onClick = onFillWeeks,
            modifier = Modifier
                .fillMaxWidth()
                .heightIn(min = Dimens.minTouchTarget)
                .testTag(HALL_FILL_BUTTON_TAG),
        ) { Text("Fill weeks with a pattern") }
        OutlinedButton(
            onClick = onShareRota,
            enabled = !rotaPdfBusy,
            modifier = Modifier
                .fillMaxWidth()
                .heightIn(min = Dimens.minTouchTarget)
                .testTag(HALL_ROTA_SHARE_BUTTON_TAG),
        ) { Text(if (rotaPdfBusy) "Preparing the rota…" else "Share rota (PDF)") }
    }
}

@Composable
private fun HallWeekCard(week: HallDutyWeek, thisWeek: Boolean, onEdit: (() -> Unit)?) {
    AppCard(verticalArrangement = Arrangement.spacedBy(Dimens.spaceXs)) {
        Text(
            if (thisWeek) "${hallWeekRange(week.weekStart)} (this week)" else hallWeekRange(week.weekStart),
            style = MaterialTheme.typography.titleMedium,
            modifier = Modifier.semantics { heading() },
        )
        HallDuty.entries.forEach { duty ->
            Text("${duty.label}: ${hallDutyAssigneeText(week.assignee(duty))}", style = MaterialTheme.typography.bodyLarge)
        }
        onEdit?.let { edit ->
            TextButton(onClick = edit, modifier = Modifier.heightIn(min = Dimens.minTouchTarget)) {
                Text("Change this week")
            }
        }
    }
}

/** Choose who cleans and who gardens in one week. */
@Composable
internal fun HallWeekDialog(
    plan: HallDutyPlan,
    week: HallDutyWeek,
    saving: Boolean,
    error: String?,
    onDismiss: () -> Unit,
    onSave: (HallDutyWeekChange) -> Unit,
) {
    // What the week had when it was opened, held while it is open so a reload resets nothing. Not
    // saved: after a restart it is read afresh.
    val openedWith = remember(week.weekStart) {
        "${hallDutyChoiceKey(hallDutyChoice(week.cleaning))}|${hallDutyChoiceKey(hallDutyChoice(week.gardening))}"
    }
    // What is chosen is only found again for the same week: FieldServiceMeetingDialogs.kt says why.
    // Both duties are always saved, and WordPress takes no version with them, so also only over the
    // same plan: over a newer one it would undo somebody else's change without a word.
    key(week.weekStart, openedWith) {
        var cleaning by rememberSaveable(week.weekStart, stateSaver = HallDutyChoiceSaver) {
            mutableStateOf(hallDutyChoice(week.cleaning))
        }
        var gardening by rememberSaveable(week.weekStart, stateSaver = HallDutyChoiceSaver) {
            mutableStateOf(hallDutyChoice(week.gardening))
        }
        AlertDialog(
            onDismissRequest = { if (!saving) onDismiss() },
            modifier = Modifier.testTag(HALL_WEEK_DIALOG_TAG),
            properties = secureDialogProperties(),
            title = {
                SecureDialogWindow()
                Text("Hall cleaning")
            },
            text = {
                ScrollingDialogBody(problem = error) {
                    Text(hallWeekRange(week.weekStart), style = MaterialTheme.typography.bodyMedium)
                    HallDuty.entries.forEach { duty ->
                        SectionHeading(duty.label)
                        val selected = if (duty == HallDuty.CLEANING) cleaning else gardening
                        Column(modifier = Modifier.selectableGroup()) {
                            hallDutyOptions(plan, week.assignee(duty)).forEach { option ->
                                SelectableChoiceRow(
                                    title = option.title,
                                    explanation = option.explanation,
                                    selected = selected == option.choice,
                                    enabled = !saving,
                                    onSelect = {
                                        if (duty == HallDuty.CLEANING) cleaning = option.choice else gardening = option.choice
                                    },
                                )
                            }
                        }
                    }
                }
            },
            confirmButton = {
                TextButton(
                    onClick = { onSave(HallDutyWeekChange(week.weekStart, cleaning, gardening)) },
                    enabled = !saving,
                ) { Text(if (saving) "Saving…" else "Save") }
            },
            dismissButton = {
                TextButton(onClick = onDismiss, enabled = !saving) { Text("Cancel") }
            },
        )
    }
}

/** A choice as saved text: "none", "shared", "c<id>" for a congregation, or a group id. */
internal fun hallDutyChoiceKey(choice: HallDutyChoice): String = when (choice) {
    HallDutyChoice.NotPlanned -> "none"
    HallDutyChoice.Shared -> "shared"
    is HallDutyChoice.Congregation -> "c${choice.id}"
    is HallDutyChoice.Group -> choice.id.toString()
}

internal fun hallDutyChoiceFromKey(saved: String): HallDutyChoice? = when {
    saved == "none" -> HallDutyChoice.NotPlanned
    saved == "shared" -> HallDutyChoice.Shared
    saved.startsWith("c") -> saved.drop(1).toIntOrNull()?.let(HallDutyChoice::Congregation)
    else -> saved.toIntOrNull()?.let(HallDutyChoice::Group)
}

/** Keeps the editor's choices across rotation. */
private val HallDutyChoiceSaver = Saver<HallDutyChoice, String>(
    save = { hallDutyChoiceKey(it) },
    restore = { hallDutyChoiceFromKey(it) },
)

/** Keeps the rotation helper's pattern across rotation. */
private val HallPatternSaver = Saver<List<HallDutyChoice>, String>(
    save = { pattern -> pattern.joinToString(",", transform = ::hallDutyChoiceKey) },
    restore = { saved -> if (saved.isEmpty()) emptyList() else saved.split(",").mapNotNull(::hallDutyChoiceFromKey) },
)

/**
 * The rotation helper: fill the weeks nobody is planned for with groups and congregations
 * in turn. The first week of the run gets the pattern's first entry, the next week the
 * second, and so on round; duties already planned keep who has them.
 */
@Composable
internal fun HallFillDialog(
    plan: HallDutyPlan,
    saving: Boolean,
    error: String?,
    onDismiss: () -> Unit,
    onFill: (HallDutyFill) -> Unit,
) {
    val weeks = plan.weeks.map(HallDutyWeek::weekStart)
    var startIndex by rememberSaveable { mutableIntStateOf(weeks.indexOf(plan.thisWeek).coerceAtLeast(0)) }
    var count by rememberSaveable { mutableIntStateOf(HALL_FILL_WEEK_COUNTS[2]) }
    var dutyIndex by rememberSaveable { mutableIntStateOf(0) }
    var pattern by rememberSaveable(stateSaver = HallPatternSaver) { mutableStateOf(emptyList<HallDutyChoice>()) }
    val options = hallPatternOptions(plan)
    val start = weeks.getOrNull(startIndex.coerceIn(0, (weeks.size - 1).coerceAtLeast(0)))
    AlertDialog(
        onDismissRequest = { if (!saving) onDismiss() },
        modifier = Modifier.testTag(HALL_FILL_DIALOG_TAG),
        properties = secureDialogProperties(),
        title = {
            SecureDialogWindow()
            Text("Fill weeks with a pattern")
        },
        text = {
            ScrollingDialogBody(problem = error) {
                Text(
                    "Only weeks nobody is planned for are filled. Weeks already planned keep who has them.",
                    style = MaterialTheme.typography.bodyMedium,
                )
                SectionHeading("First week")
                Text(start?.let(::hallWeekRange) ?: "No weeks to fill", style = MaterialTheme.typography.bodyLarge)
                FlowRow(
                    modifier = Modifier.fillMaxWidth(),
                    horizontalArrangement = Arrangement.spacedBy(Dimens.spaceXs),
                    verticalArrangement = Arrangement.spacedBy(Dimens.spaceXs),
                ) {
                    TextButton(
                        onClick = { startIndex -= 1 },
                        enabled = !saving && startIndex > 0,
                        modifier = Modifier.heightIn(min = Dimens.minTouchTarget),
                    ) { Text("Earlier week") }
                    TextButton(
                        onClick = { startIndex += 1 },
                        enabled = !saving && startIndex < weeks.size - 1,
                        modifier = Modifier.heightIn(min = Dimens.minTouchTarget),
                    ) { Text("Later week") }
                }
                SectionHeading("How many weeks")
                Column(modifier = Modifier.selectableGroup()) {
                    HALL_FILL_WEEK_COUNTS.forEach { weeksInRun ->
                        SelectableChoiceRow(
                            title = "$weeksInRun weeks",
                            explanation = null,
                            selected = count == weeksInRun,
                            enabled = !saving,
                            onSelect = { count = weeksInRun },
                        )
                    }
                }
                SectionHeading("Duties")
                Column(modifier = Modifier.selectableGroup()) {
                    HALL_FILL_DUTY_CHOICES.forEachIndexed { index, (_, label) ->
                        SelectableChoiceRow(
                            title = label,
                            explanation = null,
                            selected = dutyIndex == index,
                            enabled = !saving,
                            onSelect = { dutyIndex = index },
                        )
                    }
                }
                SectionHeading("Pattern")
                Text(
                    hallPatternText(plan, pattern)?.let { "In turn: $it" }
                        ?: "Tap groups and congregations below in the order they take the weeks.",
                    style = MaterialTheme.typography.bodyLarge,
                    modifier = Modifier
                        .testTag(HALL_FILL_PATTERN_TAG)
                        .semantics { liveRegion = LiveRegionMode.Polite },
                )
                options.forEach { option ->
                    OutlinedButton(
                        onClick = { pattern = pattern + option.choice },
                        enabled = !saving && pattern.size < JsonCodec.MAX_HALL_DUTY_PATTERN,
                        modifier = Modifier
                            .fillMaxWidth()
                            .heightIn(min = Dimens.minTouchTarget),
                    ) { Text("Add ${option.title}") }
                }
                FlowRow(
                    modifier = Modifier.fillMaxWidth(),
                    horizontalArrangement = Arrangement.spacedBy(Dimens.spaceXs),
                    verticalArrangement = Arrangement.spacedBy(Dimens.spaceXs),
                ) {
                    TextButton(
                        onClick = { pattern = pattern.dropLast(1) },
                        enabled = !saving && pattern.isNotEmpty(),
                        modifier = Modifier.heightIn(min = Dimens.minTouchTarget),
                    ) { Text("Remove last") }
                    TextButton(
                        onClick = { pattern = emptyList() },
                        enabled = !saving && pattern.isNotEmpty(),
                        modifier = Modifier.heightIn(min = Dimens.minTouchTarget),
                    ) { Text("Clear") }
                }
            }
        },
        confirmButton = {
            TextButton(
                onClick = {
                    if (start != null) {
                        onFill(HallDutyFill(start, count, HALL_FILL_DUTY_CHOICES[dutyIndex].first, pattern))
                    }
                },
                enabled = !saving && start != null && pattern.isNotEmpty(),
            ) { Text(if (saving) "Filling…" else "Fill weeks") }
        },
        dismissButton = {
            TextButton(onClick = onDismiss, enabled = !saving) { Text("Cancel") }
        },
    )
}

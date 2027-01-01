package za.org.congregationassistant.ui.screens

import androidx.compose.foundation.ExperimentalFoundationApi
import androidx.compose.material3.IconButton
import androidx.compose.runtime.saveable.rememberSaveable
import androidx.compose.ui.semantics.LiveRegionMode
import androidx.compose.ui.semantics.liveRegion
import androidx.compose.ui.semantics.stateDescription
import androidx.compose.foundation.layout.Arrangement
import androidx.compose.foundation.layout.Column
import androidx.compose.foundation.layout.PaddingValues
import androidx.compose.foundation.layout.Row
import androidx.compose.foundation.layout.fillMaxSize
import androidx.compose.foundation.layout.fillMaxWidth
import androidx.compose.foundation.layout.heightIn
import androidx.compose.foundation.layout.padding
import androidx.compose.foundation.lazy.LazyColumn
import androidx.compose.foundation.lazy.items
import androidx.compose.material3.Button
import androidx.compose.material3.MaterialTheme
import androidx.compose.material3.OutlinedButton
import androidx.compose.material3.OutlinedTextField
import androidx.compose.material3.Surface
import androidx.compose.material3.Text
import za.org.congregationassistant.ui.components.AppPullToRefreshBox
import androidx.compose.runtime.Composable
import androidx.compose.runtime.getValue
import androidx.compose.runtime.key
import androidx.compose.runtime.mutableStateOf
import androidx.compose.runtime.remember
import androidx.compose.runtime.setValue
import androidx.compose.ui.Alignment
import androidx.compose.ui.Modifier
import androidx.compose.ui.platform.testTag
import androidx.compose.ui.semantics.heading
import androidx.compose.ui.semantics.semantics
import za.org.congregationassistant.data.Directory
import za.org.congregationassistant.data.DirectoryEntry
import za.org.congregationassistant.data.NewParticipantInput
import za.org.congregationassistant.data.ParticipantInput
import za.org.congregationassistant.data.TerritoryGroup
import za.org.congregationassistant.ui.DirectoryDialog
import za.org.congregationassistant.ui.components.InfoPanel
import za.org.congregationassistant.ui.components.InfoPanelSeverity
import za.org.congregationassistant.ui.components.LoadErrorPanel
import za.org.congregationassistant.ui.components.SectionHeading
import za.org.congregationassistant.ui.components.SelectableChoiceRow
import za.org.congregationassistant.ui.theme.Dimens
import androidx.compose.foundation.clickable
import androidx.compose.material3.Icon
import androidx.compose.ui.semantics.Role
import za.org.congregationassistant.ui.theme.AppIcons

internal const val DIRECTORY_PULL_TO_REFRESH_TAG = "directory-pull-to-refresh"
internal const val PARTICIPANT_EDIT_DIALOG_TAG = "participant-edit-dialog"
internal const val PARTICIPANT_DIALOG_ERROR_TAG = "participant-dialog-error"

/**
 * Add a publisher ([entry] null), with whether they are a brother or a sister,
 * which must be chosen; or change one's names and group. Brother or sister is
 * then changed only in WordPress, so an edit never sends it.
 */
@Composable
private fun ParticipantEditDialog(
    entry: DirectoryEntry?,
    groups: List<TerritoryGroup>,
    saving: Boolean,
    dialogError: String?,
    onDismiss: () -> Unit,
    onSubmit: (ParticipantInput) -> Unit,
    onAdd: (NewParticipantInput) -> Unit,
) {
    // What is typed belongs to this person as the list had them: WordPress takes no version here, so
    // kept text beside newer names or a newer group would undo somebody else's change without a word.
    key(entry?.id ?: "new", entry?.firstName, entry?.lastName, entry?.groupId) {
        var firstName by rememberSaveable(entry?.id) { mutableStateOf(entry?.firstName.orEmpty()) }
        var lastName by rememberSaveable(entry?.id) { mutableStateOf(entry?.lastName.orEmpty()) }
        // A group this phone doesn't list stays as it is: saving a name fix never moves them.
        var selectedGroupId by rememberSaveable(entry?.id) { mutableStateOf(entry?.groupId ?: groups.firstOrNull()?.id) }
        // Only when adding, with nothing chosen for them: "M" or "F".
        var gender by rememberSaveable(entry?.id) { mutableStateOf<String?>(null) }
        var validationError by rememberSaveable(entry?.id) { mutableStateOf<String?>(null) }
        val displayedError = validationError ?: dialogError
        FormDialog(onDismissRequest = { if (!saving) onDismiss() }) {
            Surface(
                color = MaterialTheme.colorScheme.surface,
                modifier = Modifier.testTag(PARTICIPANT_EDIT_DIALOG_TAG),
            ) {
                LazyColumn(
                    modifier = Modifier.padding(Dimens.screenPadding),
                    verticalArrangement = Arrangement.spacedBy(Dimens.spaceMd),
                ) {
                    item {
                        Text(
                            if (entry == null) "Add publisher" else "Edit publisher",
                            style = MaterialTheme.typography.titleLarge,
                            modifier = Modifier.semantics { heading() },
                        )
                    }
                    item {
                        Text(
                            if (entry == null) {
                                "Names, group, and whether this is a brother or a sister. Once added, brother or " +
                                    "sister is changed only in WordPress, like appointments and other details."
                            } else {
                                "Names and group only. Whether this is a brother or a sister, appointments and other " +
                                    "details are changed in WordPress."
                            },
                            style = MaterialTheme.typography.bodyMedium,
                            color = MaterialTheme.colorScheme.onSurfaceVariant,
                        )
                    }
                    item {
                        OutlinedTextField(
                            value = firstName,
                            onValueChange = { value -> firstName = value.take(100) },
                            enabled = !saving,
                            label = { Text("First name") },
                            singleLine = true,
                            modifier = Modifier.fillMaxWidth(),
                        )
                    }
                    item {
                        OutlinedTextField(
                            value = lastName,
                            onValueChange = { value -> lastName = value.take(100) },
                            enabled = !saving,
                            label = { Text("Last name") },
                            singleLine = true,
                            modifier = Modifier.fillMaxWidth(),
                        )
                    }
                    item { SectionHeading("Group") }
                    items(groups, key = TerritoryGroup::id) { group ->
                        SelectableChoiceRow(
                            title = group.label,
                            explanation = "Publisher group",
                            selected = selectedGroupId == group.id,
                            enabled = !saving,
                            onSelect = { selectedGroupId = group.id },
                        )
                    }
                    if (entry == null) {
                        item { SectionHeading("Brother or sister") }
                        item {
                            SelectableChoiceRow(
                                title = "Brother",
                                explanation = "Can be given every kind of part",
                                selected = gender == "M",
                                enabled = !saving,
                                onSelect = { gender = "M" },
                            )
                        }
                        item {
                            SelectableChoiceRow(
                                title = "Sister",
                                explanation = "Not given parts for brothers only",
                                selected = gender == "F",
                                enabled = !saving,
                                onSelect = { gender = "F" },
                            )
                        }
                    }
                    displayedError?.let {
                        item {
                            InfoPanel(
                                title = "Check the record",
                                message = it,
                                severity = InfoPanelSeverity.Error,
                                live = true,
                                modifier = Modifier.testTag(PARTICIPANT_DIALOG_ERROR_TAG),
                            )
                        }
                    }
                    item {
                        Button(
                            onClick = {
                                val groupId = selectedGroupId
                                when {
                                    firstName.trim().isEmpty() || firstName.trim().length > 100 -> {
                                        validationError = "Enter a first name."
                                        return@Button
                                    }
                                    lastName.trim().isEmpty() || lastName.trim().length > 100 -> {
                                        validationError = "Enter a last name."
                                        return@Button
                                    }
                                    groupId == null -> {
                                        validationError = "Choose the publisher's group."
                                        return@Button
                                    }
                                    entry == null && gender == null -> {
                                        validationError = "Choose brother or sister."
                                        return@Button
                                    }
                                    entry == null -> {
                                        validationError = null
                                        onAdd(
                                            NewParticipantInput(
                                                firstName = firstName.trim(),
                                                lastName = lastName.trim(),
                                                groupId = groupId,
                                                gender = requireNotNull(gender),
                                            ),
                                        )
                                    }
                                    else -> {
                                        validationError = null
                                        onSubmit(
                                            ParticipantInput(
                                                firstName = firstName.trim(),
                                                lastName = lastName.trim(),
                                                groupId = groupId,
                                            ),
                                        )
                                    }
                                }
                            },
                            enabled = !saving,
                            modifier = Modifier.fillMaxWidth().heightIn(min = Dimens.buttonHeight),
                        ) {
                            Text(if (saving) "Saving…" else if (entry == null) "Add publisher" else "Save changes")
                        }
                    }
                    item {
                        OutlinedButton(
                            onClick = onDismiss,
                            enabled = !saving,
                            modifier = Modifier.fillMaxWidth().heightIn(min = Dimens.buttonHeight),
                        ) {
                            Text("Cancel")
                        }
                    }
                }
            }
        }
    }
}

/**
 * Active-publisher directory for the device's groups. Names only.
 *
 * The search box comes first. Below it every group is one collapsed row with its size; open
 * a group to see its names. Typing shows only the matches, already opened inside their groups.
 */
@OptIn(ExperimentalFoundationApi::class)
@Composable
fun DirectoryScreen(
    directory: Directory?,
    loading: Boolean,
    onRefresh: () -> Unit,
    canWrite: Boolean = false,
    saving: Boolean = false,
    dialog: DirectoryDialog? = null,
    dialogError: String? = null,
    onOpenEdit: (entryId: String) -> Unit = {},
    onOpenCreate: () -> Unit = {},
    onDismissDialog: () -> Unit = {},
    onSave: (entryId: String, input: ParticipantInput) -> Unit = { _, _ -> },
    /** Adds a publisher, with brother or sister chosen; WordPress changes that afterwards. */
    onAdd: (NewParticipantInput) -> Unit = {},
    loadError: String? = null,
) {
    var query by rememberSaveable { mutableStateOf("") }
    var openGroups by rememberSaveable { mutableStateOf(emptyList<Int>()) }
    val groups = directory?.groups.orEmpty()
    val searching = query.isNotBlank()
    val sections = remember(directory, query) {
        directory?.let { directorySections(it, query) }.orEmpty()
    }

    AppPullToRefreshBox(
        isRefreshing = loading,
        onRefresh = { if (!loading) onRefresh() },
        modifier = Modifier
            .fillMaxSize()
            .testTag(DIRECTORY_PULL_TO_REFRESH_TAG),
    ) {
        LazyColumn(
            modifier = Modifier.fillMaxSize(),
            contentPadding = PaddingValues(
                start = Dimens.screenPadding,
                end = Dimens.screenPadding,
                bottom = Dimens.screenPaddingVertical,
            ),
            verticalArrangement = Arrangement.spacedBy(Dimens.spaceSm),
        ) {
            if (directory == null) {
                item {
                    if (loading) {
                        InfoPanel(
                            message = "Loading the publisher directory…",
                            severity = InfoPanelSeverity.Info,
                            modifier = Modifier.padding(top = Dimens.screenPaddingVertical),
                        )
                    } else {
                        LoadErrorPanel(
                            title = "Directory unavailable",
                            message = loadError ?: "Couldn’t load the publisher directory. Check your connection and try again.",
                            loading = false,
                            onRetry = onRefresh,
                            modifier = Modifier.padding(top = Dimens.screenPaddingVertical),
                        )
                    }
                }
                return@LazyColumn
            }
            // The search box stays at the top while the list scrolls under it.
            stickyHeader(key = "search") {
                Surface(color = MaterialTheme.colorScheme.background) {
                    OutlinedTextField(
                        value = query,
                        onValueChange = { query = it },
                        label = { Text("Search publishers or groups") },
                        leadingIcon = { Icon(imageVector = AppIcons.Search, contentDescription = null) },
                        trailingIcon = if (searching) {
                            {
                                IconButton(onClick = { query = "" }) {
                                    Icon(imageVector = AppIcons.Close, contentDescription = "Clear search")
                                }
                            }
                        } else {
                            null
                        },
                        singleLine = true,
                        modifier = Modifier
                            .fillMaxWidth()
                            .padding(vertical = Dimens.spaceMd)
                            .testTag(DIRECTORY_SEARCH_TAG),
                    )
                }
            }
            item(key = "summary") {
                Text(
                    directorySummary(directory, sections, searching),
                    style = MaterialTheme.typography.bodyMedium,
                    color = MaterialTheme.colorScheme.onSurfaceVariant,
                    modifier = Modifier.semantics { liveRegion = LiveRegionMode.Polite },
                )
            }
            if (searching && sections.isEmpty()) {
                item(key = "no-matches") {
                    InfoPanel(
                        title = "Nobody matches",
                        message = "Try part of a first name, a last name, or a group.",
                        severity = InfoPanelSeverity.Info,
                    )
                }
            }
            sections.forEach { section ->
                // A lone group has nothing to choose between, so it starts open.
                val open = searching || sections.size == 1 || section.group.id in openGroups
                item(key = "group:${section.group.id}") {
                    DirectoryGroupHeader(
                        section = section,
                        open = open,
                        toggleable = !searching && sections.size > 1,
                        onToggle = {
                            openGroups = if (section.group.id in openGroups) {
                                openGroups - section.group.id
                            } else {
                                openGroups + section.group.id
                            }
                        },
                    )
                }
                if (open) {
                    if (section.entries.isEmpty()) {
                        item(key = "empty:${section.group.id}") {
                            Text(
                                "No publishers in this group.",
                                style = MaterialTheme.typography.bodyMedium,
                                color = MaterialTheme.colorScheme.onSurfaceVariant,
                                modifier = Modifier.padding(start = Dimens.spaceLg, bottom = Dimens.spaceSm),
                            )
                        }
                    }
                    items(section.entries, key = { "person:${it.id}" }) { entry ->
                        DirectoryPersonRow(
                            entry = entry,
                            canWrite = canWrite,
                            enabled = canWrite && !saving && !loading,
                            onEdit = { onOpenEdit(entry.id) },
                        )
                    }
                }
            }
            if (canWrite) {
                item(key = "add") {
                    Button(
                        onClick = onOpenCreate,
                        enabled = !saving && !loading && groups.isNotEmpty(),
                        modifier = Modifier
                            .fillMaxWidth()
                            .padding(top = Dimens.spaceSm)
                            .heightIn(min = Dimens.buttonHeight),
                    ) {
                        Text("Add publisher")
                    }
                }
            }
        }
    }
    when (dialog) {
        is DirectoryDialog.Edit -> {
            val entry = directory?.entries?.firstOrNull { it.id == dialog.entryId }
            if (entry != null) {
                ParticipantEditDialog(
                    entry = entry,
                    groups = groups,
                    saving = saving,
                    dialogError = dialogError,
                    onDismiss = onDismissDialog,
                    onSubmit = { input -> onSave(entry.id, input) },
                    onAdd = {},
                )
            }
        }
        DirectoryDialog.Create -> {
            ParticipantEditDialog(
                entry = null,
                groups = groups,
                saving = saving,
                dialogError = dialogError,
                onDismiss = onDismissDialog,
                onSubmit = {},
                onAdd = onAdd,
            )
        }
        null -> Unit
    }
}

@Composable
private fun DirectoryGroupHeader(
    section: DirectorySection,
    open: Boolean,
    toggleable: Boolean,
    onToggle: () -> Unit,
) {
    val count = if (section.entries.size == section.total) {
        publisherCount(section.total)
    } else {
        "${section.entries.size} of ${publisherCount(section.total)}"
    }
    Surface(
        modifier = Modifier
            .fillMaxWidth()
            .padding(top = Dimens.spaceXs)
            .testTag("$DIRECTORY_GROUP_TAG_PREFIX${section.group.id}"),
        shape = MaterialTheme.shapes.medium,
        color = MaterialTheme.colorScheme.surfaceVariant,
        contentColor = MaterialTheme.colorScheme.onSurfaceVariant,
    ) {
        Row(
            modifier = Modifier
                .then(
                    if (toggleable) {
                        Modifier.clickable(
                            onClickLabel = if (open) "Hide names" else "Show names",
                            role = Role.Button,
                            onClick = onToggle,
                        )
                    } else {
                        Modifier
                    },
                )
                .semantics(mergeDescendants = true) {
                    heading()
                    if (toggleable) stateDescription = if (open) "Open" else "Closed"
                }
                .heightIn(min = Dimens.rowHeight)
                .padding(horizontal = Dimens.cardPadding, vertical = Dimens.spaceSm),
            verticalAlignment = Alignment.CenterVertically,
        ) {
            Column(modifier = Modifier.weight(1f)) {
                Text(
                    section.group.label,
                    style = MaterialTheme.typography.titleMedium,
                    color = MaterialTheme.colorScheme.onSurface,
                )
                Text(count, style = MaterialTheme.typography.bodyMedium)
            }
            if (toggleable) {
                Icon(
                    imageVector = if (open) AppIcons.ExpandLess else AppIcons.ExpandMore,
                    contentDescription = null,
                )
            }
        }
    }
}

@Composable
private fun DirectoryPersonRow(
    entry: DirectoryEntry,
    canWrite: Boolean,
    enabled: Boolean,
    onEdit: () -> Unit,
) {
    Row(
        modifier = Modifier
            .fillMaxWidth()
            .then(
                if (canWrite) {
                    Modifier.clickable(
                        enabled = enabled,
                        onClickLabel = "Edit ${entry.displayName}",
                        role = Role.Button,
                        onClick = onEdit,
                    )
                } else {
                    Modifier
                },
            )
            .heightIn(min = Dimens.minTouchTarget)
            .padding(start = Dimens.spaceLg, end = Dimens.spaceSm),
        verticalAlignment = Alignment.CenterVertically,
    ) {
        Text(
            entry.displayName,
            style = MaterialTheme.typography.bodyLarge,
            modifier = Modifier.weight(1f),
        )
        if (canWrite) {
            Icon(
                imageVector = AppIcons.ChevronRight,
                contentDescription = null,
                tint = MaterialTheme.colorScheme.onSurfaceVariant,
            )
        }
    }
}

internal const val DIRECTORY_SEARCH_TAG = "directory-search"
internal const val DIRECTORY_GROUP_TAG_PREFIX = "directory-group:"

/** One group as the directory shows it: the names to list and how many it holds in all. */
internal data class DirectorySection(
    val group: TerritoryGroup,
    val entries: List<DirectoryEntry>,
    val total: Int,
)

/**
 * Groups in the server's order, each with the names that match [query]. A query naming a group
 * ("group 2", "north") shows that whole group; otherwise names are matched on any part. Groups
 * without a match are left out while searching.
 */
internal fun directorySections(directory: Directory, query: String): List<DirectorySection> {
    val needle = query.trim()
    val known = directory.groups.map(TerritoryGroup::id).toSet()
    val groups = directory.groups + directory.entries
        .map(DirectoryEntry::groupId)
        .distinct()
        .filter { it !in known }
        .map { TerritoryGroup(id = it, label = "Group $it") }
    return groups.mapNotNull { group ->
        val all = directory.entries.filter { it.groupId == group.id }
        if (needle.isEmpty()) return@mapNotNull DirectorySection(group, all, all.size)
        val shown = if (group.label.contains(needle, ignoreCase = true)) {
            all
        } else {
            all.filter { it.matches(needle) }
        }
        shown.takeIf(List<DirectoryEntry>::isNotEmpty)?.let { DirectorySection(group, it, all.size) }
    }
}

private fun DirectoryEntry.matches(needle: String): Boolean =
    displayName.contains(needle, ignoreCase = true) ||
        "$firstName $lastName".contains(needle, ignoreCase = true) ||
        "$lastName $firstName".contains(needle, ignoreCase = true)

internal fun directorySummary(
    directory: Directory,
    sections: List<DirectorySection>,
    searching: Boolean,
): String {
    if (searching) {
        val matches = sections.sumOf { it.entries.size }
        return when (matches) {
            0 -> "No matches"
            1 -> "1 match"
            else -> "$matches matches"
        }
    }
    val groupCount = sections.size
    return "${publisherCount(directory.entries.size)} in $groupCount group${if (groupCount == 1) "" else "s"}"
}

private fun publisherCount(count: Int): String =
    if (count == 1) "1 publisher" else "$count publishers"

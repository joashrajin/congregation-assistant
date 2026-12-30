package za.org.congregationassistant.ui.screens

import androidx.compose.foundation.layout.Arrangement
import androidx.compose.foundation.layout.Column
import androidx.compose.foundation.layout.FlowRow
import androidx.compose.foundation.layout.PaddingValues
import androidx.compose.foundation.layout.fillMaxSize
import androidx.compose.foundation.layout.fillMaxWidth
import androidx.compose.foundation.layout.heightIn
import androidx.compose.foundation.layout.padding
import androidx.compose.foundation.lazy.LazyColumn
import androidx.compose.foundation.lazy.items
import androidx.compose.material3.Button
import androidx.compose.material3.ButtonDefaults
import androidx.compose.material3.MaterialTheme
import androidx.compose.material3.OutlinedButton
import androidx.compose.material3.Text
import androidx.compose.material3.TextButton
import androidx.compose.runtime.Composable
import androidx.compose.runtime.remember
import androidx.compose.ui.Modifier
import androidx.compose.ui.platform.testTag
import androidx.compose.ui.semantics.contentDescription
import androidx.compose.ui.semantics.heading
import androidx.compose.ui.semantics.semantics
import za.org.congregationassistant.data.Family
import za.org.congregationassistant.data.FamilyMember
import za.org.congregationassistant.ui.FamiliesUiState
import za.org.congregationassistant.ui.FamilyDialog
import za.org.congregationassistant.ui.byGroup
import za.org.congregationassistant.ui.components.AppCard
import za.org.congregationassistant.ui.components.AppPullToRefreshBox
import za.org.congregationassistant.ui.components.LoadErrorPanel
import za.org.congregationassistant.ui.components.StatusBadge
import za.org.congregationassistant.ui.components.StatusKind
import za.org.congregationassistant.ui.fullName
import za.org.congregationassistant.ui.theme.Dimens

internal const val FAMILIES_PULL_TO_REFRESH_TAG = "families-pull-to-refresh"
internal const val ADD_FAMILY_TAG = "families-add"
internal const val FAMILIES_EMERGENCY_TAG = "families-emergency"

/** WordPress says only that somebody is no longer a current publisher, not which of the two it is. */
internal const val FAMILY_MEMBER_NOT_CURRENT_LABEL = "Inactive or left"

/**
 * People > Families (since plugin 0.1.336), for an account that may manage them: who belongs
 * together in each service group. It never loads a family's emergency information or invitations.
 */
@Composable
internal fun FamiliesScreen(
    state: FamiliesUiState?,
    onRefresh: () -> Unit,
    onOpen: (FamilyDialog) -> Unit,
    /** Goes to Emergency info; null while this phone may not see it. */
    onOpenEmergency: (() -> Unit)?,
) {
    val list = state?.list
    val groups = remember(list) { list?.byGroup().orEmpty() }
    val saving = state?.saving == true

    AppPullToRefreshBox(
        isRefreshing = state?.loading == true,
        onRefresh = onRefresh,
        modifier = Modifier
            .fillMaxSize()
            .testTag(FAMILIES_PULL_TO_REFRESH_TAG),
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
                item(key = "families-load-error") {
                    LoadErrorPanel(
                        title = "Families unavailable",
                        message = loadError,
                        loading = state.loading,
                        onRetry = onRefresh,
                    )
                }
            }
            item(key = "families-intro") {
                AppCard(verticalArrangement = Arrangement.spacedBy(Dimens.spaceSm)) {
                    Text(
                        "Who belongs together in each group. The primary contact looks after the family's emergency info, " +
                            "which is kept under Emergency info and not shown here.",
                        style = MaterialTheme.typography.bodyMedium,
                        color = MaterialTheme.colorScheme.onSurfaceVariant,
                    )
                    Button(
                        onClick = { onOpen(FamilyDialog.Add) },
                        // A family goes in one of these groups, so there is nothing to add without them.
                        enabled = list?.groups?.isNotEmpty() == true && !saving,
                        modifier = Modifier
                            .fillMaxWidth()
                            .heightIn(min = Dimens.buttonHeight)
                            .testTag(ADD_FAMILY_TAG),
                    ) { Text("Add family") }
                    onOpenEmergency?.let { open ->
                        OutlinedButton(
                            onClick = open,
                            modifier = Modifier
                                .fillMaxWidth()
                                .heightIn(min = Dimens.buttonHeight)
                                .testTag(FAMILIES_EMERGENCY_TAG),
                        ) { Text("Open emergency info") }
                    }
                }
            }
            when {
                list == null -> if (state?.loadError == null) {
                    item(key = "families-loading") {
                        AppCard { Text("Loading families…", style = MaterialTheme.typography.bodyLarge) }
                    }
                }
                groups.isEmpty() -> item(key = "families-empty") {
                    AppCard {
                        Text(
                            "No families yet",
                            style = MaterialTheme.typography.titleMedium,
                            modifier = Modifier.semantics { heading() },
                        )
                        if (list.groups.isNotEmpty()) {
                            Text(
                                "Tap “Add family” to say who belongs together.",
                                style = MaterialTheme.typography.bodyLarge,
                            )
                        }
                    }
                }
                else -> groups.forEach { group ->
                    item(key = "family-group:${group.id}") {
                        Text(
                            group.label,
                            style = MaterialTheme.typography.titleMedium,
                            modifier = Modifier
                                .padding(top = Dimens.spaceSm)
                                .semantics { heading() },
                        )
                    }
                    items(group.families, key = { "family:${it.id}" }) { family ->
                        FamilyCard(
                            family = family,
                            saving = saving,
                            onEdit = { onOpen(FamilyDialog.Edit(family.id)) },
                            onDelete = { onOpen(FamilyDialog.ConfirmDelete(family.id)) },
                        )
                    }
                }
            }
        }
    }
}

@Composable
private fun FamilyCard(
    family: Family,
    saving: Boolean,
    onEdit: () -> Unit,
    onDelete: () -> Unit,
) {
    AppCard(
        modifier = Modifier.testTag("family-card-${family.id}"),
        verticalArrangement = Arrangement.spacedBy(Dimens.spaceSm),
    ) {
        Text(
            family.name,
            style = MaterialTheme.typography.titleMedium,
            modifier = Modifier.semantics { heading() },
        )
        if (family.members.isEmpty()) {
            Text("No members yet", style = MaterialTheme.typography.bodyLarge)
        } else {
            family.members.forEach { member -> FamilyMemberRow(member) }
            if (family.members.none(FamilyMember::isPrimaryContact)) {
                Text(
                    "No primary contact chosen yet",
                    style = MaterialTheme.typography.bodyMedium,
                    color = MaterialTheme.colorScheme.onSurfaceVariant,
                )
            }
        }
        FlowRow(horizontalArrangement = Arrangement.spacedBy(Dimens.spaceXs)) {
            TextButton(
                onClick = onEdit,
                enabled = !saving,
                modifier = Modifier
                    .heightIn(min = Dimens.minTouchTarget)
                    .semantics { contentDescription = "Edit family: ${family.name}" },
            ) { Text("Edit family") }
            TextButton(
                onClick = onDelete,
                enabled = !saving,
                colors = ButtonDefaults.textButtonColors(contentColor = MaterialTheme.colorScheme.error),
                modifier = Modifier
                    .heightIn(min = Dimens.minTouchTarget)
                    .semantics { contentDescription = "Delete family: ${family.name}" },
            ) { Text("Delete family") }
        }
    }
}

@Composable
private fun FamilyMemberRow(member: FamilyMember) {
    Column(
        modifier = Modifier
            .fillMaxWidth()
            .semantics(mergeDescendants = true) { },
        verticalArrangement = Arrangement.spacedBy(Dimens.spaceXs),
    ) {
        Text(familyMemberTitle(member), style = MaterialTheme.typography.bodyLarge)
        familyMemberTasks(member)?.let { tasks ->
            Text(
                tasks,
                style = MaterialTheme.typography.bodyMedium,
                color = MaterialTheme.colorScheme.onSurfaceVariant,
            )
        }
        if (!member.current) StatusBadge(kind = StatusKind.Neutral, label = FAMILY_MEMBER_NOT_CURRENT_LABEL)
    }
}

/** "Alex Example (Father)". The form's own "member" says nothing about anybody, so it is left out. */
internal fun familyMemberTitle(member: FamilyMember): String {
    val relationship = member.relationship?.trim().orEmpty()
    return if (relationship.isEmpty() || relationship.equals(DEFAULT_FAMILY_RELATIONSHIP, ignoreCase = true)) {
        member.fullName()
    } else {
        "${member.fullName()} ($relationship)"
    }
}

/** What this member does for the others, or null when that is nothing. */
internal fun familyMemberTasks(member: FamilyMember): String? =
    listOfNotNull(
        "Primary contact".takeIf { member.isPrimaryContact },
        CAN_SEND_REPORTS_LABEL.takeIf { member.canReportForFamily },
    ).joinToString(" \u00b7 ").ifEmpty { null }

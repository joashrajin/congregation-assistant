package za.org.congregationassistant.ui.screens

import androidx.compose.foundation.clickable
import androidx.compose.foundation.layout.Arrangement
import androidx.compose.foundation.layout.Column
import androidx.compose.foundation.layout.FlowRow
import androidx.compose.foundation.layout.Row
import androidx.compose.foundation.layout.fillMaxSize
import androidx.compose.foundation.layout.fillMaxWidth
import androidx.compose.foundation.layout.heightIn
import androidx.compose.foundation.layout.padding
import androidx.compose.foundation.layout.size
import androidx.compose.foundation.rememberScrollState
import androidx.compose.foundation.shape.RoundedCornerShape
import androidx.compose.foundation.verticalScroll
import androidx.compose.material3.Icon
import androidx.compose.material3.MaterialTheme
import androidx.compose.material3.Surface
import androidx.compose.material3.Text
import androidx.compose.runtime.Composable
import androidx.compose.ui.Alignment
import androidx.compose.ui.Modifier
import androidx.compose.ui.graphics.painter.Painter
import androidx.compose.ui.graphics.vector.rememberVectorPainter
import androidx.compose.ui.platform.testTag
import androidx.compose.ui.res.painterResource
import androidx.compose.ui.semantics.Role
import androidx.compose.ui.semantics.heading
import androidx.compose.ui.semantics.semantics
import androidx.compose.ui.text.font.FontWeight
import androidx.compose.ui.tooling.preview.Preview
import androidx.compose.ui.unit.dp
import java.time.LocalDate
import za.org.congregationassistant.R
import za.org.congregationassistant.data.AdminOverviewReports
import za.org.congregationassistant.navigationIconResource
import za.org.congregationassistant.ui.AppTab
import za.org.congregationassistant.ui.MoreEntry
import za.org.congregationassistant.ui.MoreFacts
import za.org.congregationassistant.ui.MoreGroup
import za.org.congregationassistant.ui.MoreRow
import za.org.congregationassistant.ui.MoreStatus
import za.org.congregationassistant.ui.PioneerHoursSummary
import za.org.congregationassistant.ui.components.AppPullToRefreshBox
import za.org.congregationassistant.ui.moreGroups
import za.org.congregationassistant.ui.theme.AppIcons
import za.org.congregationassistant.ui.theme.CongregationAssistantTheme
import za.org.congregationassistant.ui.theme.Dimens

internal const val HOUSEHOLD_EMERGENCY_ENTRY_TAG = "household-emergency-entry"

internal fun moreRowTag(entry: MoreEntry): String = when (entry) {
    MoreEntry.AWAY_DATES -> AWAY_DATES_CARD_TAG
    MoreEntry.EMERGENCY_INFO -> HOUSEHOLD_EMERGENCY_ENTRY_TAG
    else -> "more:${entry.name}"
}

/** Everything that is not in the bottom bar, in groups, with what is known about it now (see MoreRows.kt). */
@Composable
internal fun MoreScreen(
    groups: List<MoreGroup>,
    onOpen: (MoreEntry) -> Unit,
    loading: Boolean = false,
    onRefresh: () -> Unit = {},
) {
    AppPullToRefreshBox(
        isRefreshing = loading,
        onRefresh = { if (!loading) onRefresh() },
        modifier = Modifier.fillMaxSize(),
    ) {
        Column(
            modifier = Modifier
                .fillMaxSize()
                .verticalScroll(rememberScrollState())
                .padding(horizontal = Dimens.screenPadding, vertical = Dimens.spaceMd),
            verticalArrangement = Arrangement.spacedBy(Dimens.spaceMd),
        ) {
            groups.forEach { group ->
                Column(verticalArrangement = Arrangement.spacedBy(Dimens.spaceXs)) {
                    Text(
                        group.title,
                        style = MaterialTheme.typography.titleSmall,
                        fontWeight = FontWeight.Bold,
                        color = MaterialTheme.colorScheme.primary,
                        modifier = Modifier
                            .padding(horizontal = Dimens.spaceXs)
                            .semantics { heading() },
                    )
                    OverviewRows(
                        group.rows.map { row -> OverviewRowItem(row.entry.name) { MoreRowView(row) { onOpen(row.entry) } } },
                    )
                }
            }
        }
    }
}

/** An icon, the row's name and its status, one button; the status goes under the name when they don't fit side by side. */
@Composable
private fun MoreRowView(row: MoreRow, onClick: () -> Unit) {
    Row(
        modifier = Modifier
            .fillMaxWidth()
            .testTag(moreRowTag(row.entry))
            .clickable(role = Role.Button, onClick = onClick)
            .heightIn(min = 52.dp)
            .padding(start = Dimens.cardPadding, end = Dimens.spaceSm, top = 6.dp, bottom = 6.dp),
        horizontalArrangement = Arrangement.spacedBy(14.dp),
        verticalAlignment = Alignment.CenterVertically,
    ) {
        Icon(
            painter = moreIcon(row.entry),
            contentDescription = null,
            tint = MaterialTheme.colorScheme.primary,
            modifier = Modifier.size(25.dp),
        )
        FlowRow(
            modifier = Modifier.weight(1f),
            horizontalArrangement = Arrangement.SpaceBetween,
            verticalArrangement = Arrangement.spacedBy(Dimens.spaceXs / 2),
            itemVerticalAlignment = Alignment.CenterVertically,
        ) {
            Text(
                row.title,
                style = MaterialTheme.typography.titleMedium,
                modifier = Modifier.padding(end = Dimens.spaceMd),
            )
            row.status?.let { MoreStatusView(it) }
        }
        Icon(
            imageVector = AppIcons.ChevronRight,
            contentDescription = null,
            tint = MaterialTheme.colorScheme.onSurfaceVariant,
            modifier = Modifier.size(22.dp),
        )
    }
}

@Composable
private fun MoreStatusView(status: MoreStatus) {
    if (!status.waiting) {
        Text(
            status.text,
            style = MaterialTheme.typography.bodyMedium,
            color = MaterialTheme.colorScheme.onSurfaceVariant,
        )
        return
    }
    Surface(
        shape = RoundedCornerShape(10.dp),
        color = MaterialTheme.colorScheme.tertiaryContainer,
        contentColor = MaterialTheme.colorScheme.onTertiaryContainer,
    ) {
        Text(
            status.text,
            style = MaterialTheme.typography.labelMedium,
            modifier = Modifier.padding(horizontal = 10.dp, vertical = 3.dp),
        )
    }
}

@Composable
private fun moreIcon(entry: MoreEntry): Painter = when (entry) {
    MoreEntry.MY_REPORT -> rememberVectorPainter(AppIcons.Description)
    MoreEntry.AWAY_DATES -> rememberVectorPainter(AppIcons.Flight)
    MoreEntry.TALK_OUTLINES -> rememberVectorPainter(AppIcons.Article)
    MoreEntry.TEXT_SIZE -> rememberVectorPainter(AppIcons.TextSize)
    MoreEntry.PIONEER_HOURS, MoreEntry.AUXILIARY_PIONEER -> painterResource(navigationIconResource(AppTab.FIELD_SERVICE))
    MoreEntry.EMERGENCY_INFO -> painterResource(navigationIconResource(AppTab.EMERGENCY))
    MoreEntry.REMINDERS -> painterResource(R.drawable.ic_nav_inbox)
    else -> painterResource(navigationIconResource(requireNotNull(entry.tab)))
}

// =========================================================================
// PREVIEWS (a publisher and an administrator, dark, 1.5x font scale)
// =========================================================================

@Preview(name = "More - Publisher (412dp)", widthDp = 412, heightDp = 915)
@Composable
internal fun MoreScreenPublisherPreview() {
    CongregationAssistantTheme(darkTheme = false) { MoreScreenPreviewContent(administrator = false) }
}

@Preview(name = "More - Administrator (412dp)", widthDp = 412, heightDp = 915)
@Composable
internal fun MoreScreenAdministratorPreview() {
    CongregationAssistantTheme(darkTheme = false) { MoreScreenPreviewContent(administrator = true) }
}

@Preview(name = "More - Dark Theme (360dp)", widthDp = 360, heightDp = 740)
@Composable
internal fun MoreScreenDarkPreview() {
    CongregationAssistantTheme(darkTheme = true) { MoreScreenPreviewContent(administrator = true) }
}

@Preview(name = "More - Large Font Scale (1.5x)", widthDp = 360, fontScale = 1.5f)
@Composable
internal fun MoreScreenLargeFontPreview() {
    CongregationAssistantTheme(darkTheme = false) { MoreScreenPreviewContent(administrator = false) }
}

@Composable
private fun MoreScreenPreviewContent(administrator: Boolean) {
    MoreScreen(
        groups = moreGroups(
            tabs = if (administrator) {
                AppTab.entries
            } else {
                listOf(AppTab.MESSAGES, AppTab.PUBLIC_WITNESSING, AppTab.SETTINGS)
            },
            openRequests = 2,
            facts = MoreFacts(
                administrator = administrator,
                extras = MoreEntry.entries.toSet(),
                nextPublicTalk = LocalDate.of(2027, 1, 17),
                attendanceToEnter = true,
                nextSpecialEvent = LocalDate.of(2027, 1, 30),
                reports = AdminOverviewReports(month = 12, year = 2026, received = 61, expected = 79),
                shiftsBooked = 2,
                noticesUp = 3,
                noticesToApprove = 2.takeIf { administrator },
                hallCleaning = "Group 3",
                groupVisitsOnly = false,
                pioneerMonth = PioneerHoursSummary(year = 2027, month = 1, doneMinutes = 32 * 60, goalMinutes = 50 * 60),
                remindersOn = true,
                textSize = "Default",
            ),
        ),
        onOpen = {},
    )
}

package za.org.congregationassistant.ui.screens

import android.text.format.DateFormat
import androidx.compose.foundation.BorderStroke
import androidx.compose.foundation.clickable
import androidx.compose.foundation.layout.Arrangement
import androidx.compose.foundation.layout.Column
import androidx.compose.foundation.layout.PaddingValues
import androidx.compose.foundation.layout.Row
import androidx.compose.foundation.layout.fillMaxSize
import androidx.compose.foundation.layout.fillMaxWidth
import androidx.compose.foundation.layout.padding
import androidx.compose.foundation.lazy.LazyColumn
import androidx.compose.foundation.lazy.items
import androidx.compose.material3.MaterialTheme
import androidx.compose.material3.OutlinedButton
import androidx.compose.material3.Surface
import androidx.compose.material3.Text
import androidx.compose.runtime.Composable
import androidx.compose.ui.Alignment
import androidx.compose.ui.Modifier
import androidx.compose.ui.platform.LocalContext
import androidx.compose.ui.platform.LocalLocale
import androidx.compose.ui.platform.testTag
import androidx.compose.ui.semantics.Role
import androidx.compose.ui.text.font.FontWeight
import androidx.compose.ui.unit.dp
import java.time.OffsetDateTime
import java.time.ZoneId
import java.time.format.DateTimeFormatter
import za.org.congregationassistant.data.InboxFeed
import za.org.congregationassistant.data.InboxNotification
import za.org.congregationassistant.ui.components.AppCard
import za.org.congregationassistant.ui.components.AppPullToRefreshBox
import za.org.congregationassistant.ui.components.InfoPanel
import za.org.congregationassistant.ui.components.InfoPanelSeverity
import za.org.congregationassistant.ui.components.StatusBadge
import za.org.congregationassistant.ui.components.StatusKind
import za.org.congregationassistant.ui.theme.Dimens
import za.org.congregationassistant.ui.wordPressUtcTime

internal const val INBOX_PULL_TO_REFRESH_TAG = "inbox-pull-to-refresh"
internal const val INBOX_MARK_ALL_READ_TAG = "inbox-mark-all-read"

internal fun inboxCategoryLabel(category: String): String = when (category) {
    "field_service_report" -> "Field service report"
    "midweek_part" -> "Midweek meeting"
    "support_duty" -> "Support duty"
    "field_service_meeting" -> "Field service meeting"
    "public_talk" -> "Public talk"
    "away_talk" -> "Talk away"
    "auxiliary_pioneer" -> "Auxiliary pioneer"
    "territory" -> "Territory"
    "public_witnessing" -> "Public witnessing"
    "notice_board" -> "Notice board"
    "emergency" -> "Emergency"
    "maintenance" -> "Maintenance"
    else -> "Update"
}

/** "2 unread updates": on the Inbox itself, and what a screen reader says of the number on the bell. */
internal fun unreadUpdates(count: Int): String = if (count == 1) "1 unread update" else "$count unread updates"

@Composable
private fun inboxTimestampLabel(raw: String): String {
    val context = LocalContext.current
    val locale = LocalLocale.current.platformLocale
    val zone = ZoneId.systemDefault()
    val local = runCatching { OffsetDateTime.parse(raw).atZoneSameInstant(zone) }.getOrNull()
        ?: wordPressUtcTime(raw, zone)
        ?: return raw
    val timePattern = if (DateFormat.is24HourFormat(context)) "HH:mm" else "h:mm a"
    return local.format(DateTimeFormatter.ofPattern("d MMM yyyy, $timePattern", locale))
}

@Composable
internal fun InboxScreen(
    feed: InboxFeed?,
    loading: Boolean,
    error: String?,
    onRefresh: () -> Unit,
    onMarkAllRead: () -> Unit,
    onOpenNotification: (InboxNotification) -> Unit,
) {
    AppPullToRefreshBox(
        isRefreshing = loading,
        onRefresh = { if (!loading) onRefresh() },
        modifier = Modifier
            .fillMaxSize()
            .testTag(INBOX_PULL_TO_REFRESH_TAG),
    ) {
        LazyColumn(
            modifier = Modifier.fillMaxSize(),
            contentPadding = PaddingValues(Dimens.screenPadding),
            verticalArrangement = Arrangement.spacedBy(Dimens.itemSpacing),
        ) {
            if (!error.isNullOrBlank()) {
                item(key = "inbox-error") {
                    InfoPanel(
                        title = "Inbox could not be updated",
                        message = error,
                        severity = InfoPanelSeverity.Warning,
                    )
                }
            }
            if (feed == null) {
                item(key = "inbox-loading") {
                    AppCard {
                        Text(
                            text = if (loading) "Loading inbox…" else "Pull down to check your inbox.",
                            style = MaterialTheme.typography.bodyLarge,
                        )
                    }
                }
                return@LazyColumn
            }
            item(key = "inbox-toolbar") {
                Row(
                    modifier = Modifier.fillMaxWidth(),
                    horizontalArrangement = Arrangement.SpaceBetween,
                    verticalAlignment = Alignment.CenterVertically,
                ) {
                    Text(
                        text = if (feed.unreadCount == 0) "All caught up" else unreadUpdates(feed.unreadCount),
                        style = MaterialTheme.typography.titleSmall,
                        color = MaterialTheme.colorScheme.onSurfaceVariant,
                    )
                    if (feed.unreadCount > 0) {
                        OutlinedButton(
                            onClick = onMarkAllRead,
                            enabled = !loading,
                            modifier = Modifier.testTag(INBOX_MARK_ALL_READ_TAG),
                        ) {
                            Text("Mark all read")
                        }
                    }
                }
            }
            if (feed.items.isEmpty()) {
                item(key = "inbox-empty") {
                    AppCard {
                        Text(
                            text = "No notifications yet.",
                            style = MaterialTheme.typography.bodyLarge,
                            color = MaterialTheme.colorScheme.onSurfaceVariant,
                        )
                    }
                }
            } else {
                items(feed.items, key = InboxNotification::id) { item ->
                    val unread = item.readAt == null
                    Surface(
                        modifier = Modifier
                            .fillMaxWidth()
                            .clickable(role = Role.Button) { onOpenNotification(item) },
                        shape = MaterialTheme.shapes.large,
                        color = if (unread) {
                            MaterialTheme.colorScheme.secondaryContainer.copy(alpha = 0.35f)
                        } else {
                            MaterialTheme.colorScheme.surface
                        },
                        border = if (unread) {
                            BorderStroke(1.5.dp, MaterialTheme.colorScheme.primary)
                        } else {
                            BorderStroke(1.dp, MaterialTheme.colorScheme.outlineVariant)
                        },
                    ) {
                        Column(
                            modifier = Modifier.padding(Dimens.cardPadding),
                            verticalArrangement = Arrangement.spacedBy(Dimens.spaceXs),
                        ) {
                            Row(
                                modifier = Modifier.fillMaxWidth(),
                                horizontalArrangement = Arrangement.SpaceBetween,
                                verticalAlignment = Alignment.CenterVertically,
                            ) {
                                Text(
                                    text = inboxCategoryLabel(item.category),
                                    style = MaterialTheme.typography.labelMedium,
                                    color = MaterialTheme.colorScheme.primary,
                                    fontWeight = FontWeight.SemiBold,
                                )
                                Row(
                                    horizontalArrangement = Arrangement.spacedBy(8.dp),
                                    verticalAlignment = Alignment.CenterVertically,
                                ) {
                                    if (unread) {
                                        StatusBadge(label = "Unread", kind = StatusKind.Today)
                                    }
                                    Text(
                                        text = inboxTimestampLabel(item.createdAt),
                                        style = MaterialTheme.typography.bodySmall,
                                        color = MaterialTheme.colorScheme.onSurfaceVariant,
                                    )
                                }
                            }
                            Text(
                                text = item.title,
                                style = MaterialTheme.typography.titleMedium,
                                fontWeight = if (unread) FontWeight.Bold else FontWeight.SemiBold,
                            )
                            Text(
                                text = item.body,
                                style = MaterialTheme.typography.bodyMedium,
                                color = MaterialTheme.colorScheme.onSurface,
                            )
                        }
                    }
                }
            }
        }
    }
}

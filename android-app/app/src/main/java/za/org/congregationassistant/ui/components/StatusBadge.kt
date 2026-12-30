package za.org.congregationassistant.ui.components

import androidx.compose.foundation.layout.Arrangement
import androidx.compose.foundation.layout.Row
import androidx.compose.foundation.layout.padding
import androidx.compose.foundation.layout.size
import androidx.compose.material3.Icon
import androidx.compose.material3.MaterialTheme
import androidx.compose.material3.Surface
import androidx.compose.material3.Text
import androidx.compose.runtime.Composable
import androidx.compose.ui.Alignment
import androidx.compose.ui.Modifier
import androidx.compose.ui.graphics.vector.ImageVector
import androidx.compose.ui.unit.dp
import za.org.congregationassistant.ui.theme.AppIcons
import za.org.congregationassistant.ui.theme.Dimens

internal enum class StatusKind { Active, Today, NeedsReview, Cancelled, Neutral }

/**
 * Compact status pill: assignment state is shown with an icon + label instead
 * of recoloring an entire card, so status stays visible without overwhelming
 * the layout.
 */
@Composable
internal fun StatusBadge(
    kind: StatusKind,
    label: String,
    modifier: Modifier = Modifier,
) {
    val colorScheme = MaterialTheme.colorScheme
    val (containerColor, contentColor) = when (kind) {
        StatusKind.Active -> colorScheme.secondaryContainer to colorScheme.onSecondaryContainer
        StatusKind.Today -> colorScheme.primaryContainer to colorScheme.onPrimaryContainer
        StatusKind.NeedsReview -> colorScheme.tertiaryContainer to colorScheme.onTertiaryContainer
        StatusKind.Cancelled -> colorScheme.errorContainer to colorScheme.onErrorContainer
        StatusKind.Neutral -> colorScheme.surfaceVariant to colorScheme.onSurfaceVariant
    }
    Surface(
        modifier = modifier,
        shape = MaterialTheme.shapes.small,
        color = containerColor,
        contentColor = contentColor,
    ) {
        Row(
            modifier = Modifier.padding(horizontal = 10.dp, vertical = 6.dp),
            horizontalArrangement = Arrangement.spacedBy(6.dp),
            verticalAlignment = Alignment.CenterVertically,
        ) {
            Icon(
                imageVector = kind.icon(),
                contentDescription = null,
                modifier = Modifier.size(Dimens.badgeIconSize),
            )
            Text(label, style = MaterialTheme.typography.labelMedium)
        }
    }
}

private fun StatusKind.icon(): ImageVector = when (this) {
    StatusKind.Active -> AppIcons.CheckCircle
    StatusKind.Today -> AppIcons.CalendarToday
    StatusKind.NeedsReview -> AppIcons.Warning
    StatusKind.Cancelled -> AppIcons.Cancel
    StatusKind.Neutral -> AppIcons.Info
}

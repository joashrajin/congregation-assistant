package za.org.congregationassistant.ui.components

import androidx.compose.foundation.layout.size
import androidx.compose.material3.FilledTonalIconButton
import androidx.compose.material3.Icon
import androidx.compose.material3.IconButton
import androidx.compose.runtime.Composable
import androidx.compose.ui.Modifier
import androidx.compose.ui.res.painterResource
import androidx.compose.ui.semantics.contentDescription
import androidx.compose.ui.semantics.semantics
import androidx.compose.ui.semantics.stateDescription
import androidx.compose.ui.unit.dp
import za.org.congregationassistant.R

/**
 * Accessible refresh affordance shared by the list screens. Announces
 * "Refresh in progress" / "Ready to refresh" and disables itself while a
 * refresh is running; visual progress is shown by the header's horizontal bar.
 */
@Composable
internal fun RefreshIconButton(
    loading: Boolean,
    onRefresh: () -> Unit,
    refreshContentDescription: String,
    modifier: Modifier = Modifier,
    compact: Boolean = false,
) {
    if (compact) {
        IconButton(
            onClick = onRefresh,
            enabled = !loading,
            modifier = modifier
                .size(48.dp)
                .semantics {
                    contentDescription = refreshContentDescription
                    stateDescription = if (loading) "Refresh in progress" else "Ready to refresh"
                },
        ) {
            Icon(
                painter = painterResource(R.drawable.ic_refresh),
                contentDescription = null,
                modifier = Modifier.size(24.dp),
            )
        }
        return
    }
    FilledTonalIconButton(
        onClick = onRefresh,
        enabled = !loading,
        modifier = modifier
            .size(56.dp)
            .semantics {
                contentDescription = refreshContentDescription
                stateDescription = if (loading) {
                    "Refresh in progress"
                } else {
                    "Ready to refresh"
                }
            },
    ) {
        Icon(
            painter = painterResource(R.drawable.ic_refresh),
            contentDescription = null,
            modifier = Modifier.size(28.dp),
        )
    }
}

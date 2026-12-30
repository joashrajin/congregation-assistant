package za.org.congregationassistant.ui.components

import androidx.compose.foundation.layout.Arrangement
import androidx.compose.foundation.layout.Row
import androidx.compose.foundation.layout.fillMaxWidth
import androidx.compose.foundation.layout.size
import androidx.compose.material3.Icon
import androidx.compose.material3.IconButton
import androidx.compose.material3.MaterialTheme
import androidx.compose.material3.Text
import androidx.compose.runtime.Composable
import androidx.compose.ui.Alignment
import androidx.compose.ui.Modifier
import androidx.compose.ui.semantics.contentDescription
import androidx.compose.ui.semantics.heading
import androidx.compose.ui.semantics.semantics
import androidx.compose.ui.text.style.TextAlign
import za.org.congregationassistant.ui.theme.AppIcons
import za.org.congregationassistant.ui.theme.Dimens

/**
 * ‹ October 2026 ›. Arrows rather than "Previous"/"Next" words, which wrapped letter by
 * letter on narrow screens. Also picks a service year on the attendance graph.
 */
@Composable
internal fun MonthSelector(
    label: String,
    previousDescription: String,
    nextDescription: String,
    enabled: Boolean,
    onPrevious: () -> Unit,
    onNext: () -> Unit,
    modifier: Modifier = Modifier,
    /** False at the first period offered: the ‹ arrow is shown disabled. */
    canGoPrevious: Boolean = true,
    /** False at the last period offered: the › arrow is shown disabled. */
    canGoNext: Boolean = true,
) {
    Row(
        modifier = modifier.fillMaxWidth(),
        horizontalArrangement = Arrangement.SpaceBetween,
        verticalAlignment = Alignment.CenterVertically,
    ) {
        IconButton(
            onClick = onPrevious,
            enabled = enabled && canGoPrevious,
            modifier = Modifier
                .size(Dimens.buttonHeight)
                .semantics { contentDescription = previousDescription },
        ) {
            Icon(imageVector = AppIcons.ChevronLeft, contentDescription = null)
        }
        Text(
            label,
            style = MaterialTheme.typography.titleMedium,
            textAlign = TextAlign.Center,
            modifier = Modifier.weight(1f).semantics { heading() },
        )
        IconButton(
            onClick = onNext,
            enabled = enabled && canGoNext,
            modifier = Modifier
                .size(Dimens.buttonHeight)
                .semantics { contentDescription = nextDescription },
        ) {
            Icon(imageVector = AppIcons.ChevronRight, contentDescription = null)
        }
    }
}

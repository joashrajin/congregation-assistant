package za.org.congregationassistant.ui.components

import androidx.compose.foundation.layout.Row
import androidx.compose.foundation.layout.size
import androidx.compose.material3.CircularProgressIndicator
import androidx.compose.material3.LocalContentColor
import androidx.compose.material3.MaterialTheme
import androidx.compose.material3.Text
import androidx.compose.runtime.Composable
import androidx.compose.ui.Modifier
import androidx.compose.ui.semantics.heading
import androidx.compose.ui.semantics.semantics
import androidx.compose.ui.text.style.TextOverflow
import androidx.compose.ui.unit.dp
import androidx.compose.foundation.layout.Arrangement
import androidx.compose.ui.Alignment
import za.org.congregationassistant.ui.theme.Dimens

/**
 * Canonical in-control progress spinner. Inherits the control's content color
 * so it works inside filled, tonal, and outlined buttons alike.
 */
@Composable
internal fun ButtonProgressIndicator(modifier: Modifier = Modifier) {
    CircularProgressIndicator(
        modifier = modifier.size(Dimens.progressIndicatorSize),
        color = LocalContentColor.current,
        strokeWidth = 2.5.dp,
    )
}

/** Canonical section heading used by every list screen. */
@Composable
internal fun SectionHeading(
    title: String,
    modifier: Modifier = Modifier,
) {
    Text(
        text = title,
        style = MaterialTheme.typography.titleMedium,
        color = MaterialTheme.colorScheme.primary,
        modifier = modifier.semantics { heading() },
    )
}

/** A bullet row with a hanging indent so wrapped lines stay aligned. */
@Composable
internal fun BulletRow(
    text: String,
    modifier: Modifier = Modifier,
) {
    Row(
        modifier = modifier.semantics(mergeDescendants = true) { },
        horizontalArrangement = Arrangement.spacedBy(Dimens.itemSpacing),
        verticalAlignment = Alignment.Top,
    ) {
        Text(
            text = "•",
            style = MaterialTheme.typography.bodyLarge,
            maxLines = 1,
            overflow = TextOverflow.Clip,
        )
        Text(text, style = MaterialTheme.typography.bodyLarge)
    }
}

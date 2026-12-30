package za.org.congregationassistant.ui.components

import androidx.compose.foundation.BorderStroke
import androidx.compose.foundation.layout.Arrangement
import androidx.compose.foundation.layout.Column
import androidx.compose.foundation.layout.ColumnScope
import androidx.compose.foundation.layout.PaddingValues
import androidx.compose.foundation.layout.fillMaxWidth
import androidx.compose.foundation.layout.padding
import androidx.compose.material3.Card
import androidx.compose.material3.CardDefaults
import androidx.compose.material3.MaterialTheme
import androidx.compose.runtime.Composable
import androidx.compose.ui.Modifier
import androidx.compose.ui.graphics.Color
import androidx.compose.ui.unit.dp
import za.org.congregationassistant.ui.theme.Dimens

/**
 * Standard content card: large corner radius, consistent inner padding and
 * item spacing. Neutral cards sit on [MaterialTheme.colorScheme.surface] with
 * a hairline border for crisp separation from the tinted background; colored
 * cards (status containers) drop the border automatically.
 */
@Composable
internal fun AppCard(
    modifier: Modifier = Modifier,
    containerColor: Color = MaterialTheme.colorScheme.surface,
    contentColor: Color = MaterialTheme.colorScheme.onSurface,
    contentPadding: PaddingValues = PaddingValues(Dimens.cardPadding),
    verticalArrangement: Arrangement.Vertical = Arrangement.spacedBy(Dimens.itemSpacing),
    /** Replaces the usual border while set, as when the schedule highlights the card. */
    highlightBorder: BorderStroke? = null,
    content: @Composable ColumnScope.() -> Unit,
) {
    val border = highlightBorder ?: if (containerColor == MaterialTheme.colorScheme.surface) {
        BorderStroke(1.dp, MaterialTheme.colorScheme.outlineVariant)
    } else {
        null
    }
    Card(
        modifier = modifier.fillMaxWidth(),
        shape = MaterialTheme.shapes.large,
        colors = CardDefaults.cardColors(
            containerColor = containerColor,
            contentColor = contentColor,
        ),
        border = border,
    ) {
        Column(
            modifier = Modifier.fillMaxWidth().padding(contentPadding),
            verticalArrangement = verticalArrangement,
            content = content,
        )
    }
}

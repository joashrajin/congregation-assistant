package za.org.congregationassistant.ui.components

import androidx.compose.foundation.layout.Arrangement
import androidx.compose.foundation.layout.Row
import androidx.compose.foundation.layout.fillMaxWidth
import androidx.compose.foundation.layout.padding
import androidx.compose.foundation.layout.size
import androidx.compose.foundation.layout.wrapContentWidth
import androidx.compose.foundation.shape.RoundedCornerShape
import androidx.compose.material3.Icon
import androidx.compose.material3.MaterialTheme
import androidx.compose.material3.Surface
import androidx.compose.material3.Text
import androidx.compose.runtime.Composable
import androidx.compose.ui.Alignment
import androidx.compose.ui.Modifier
import za.org.congregationassistant.ui.theme.AppIcons
import za.org.congregationassistant.ui.theme.Dimens
import za.org.congregationassistant.ui.theme.onOverviewHeader
import za.org.congregationassistant.ui.theme.overviewHeaderInset

/**
 * One slim line, in the middle of the screen's width, that says a screen shows the copy saved on
 * this phone, and from when. On the Overview it stands on the [navy] of the header and has its colours.
 */
@Composable
internal fun SavedCopyNote(savedAt: String, modifier: Modifier = Modifier, navy: Boolean = false) {
    val colors = MaterialTheme.colorScheme
    Surface(
        modifier = Modifier.fillMaxWidth().wrapContentWidth().then(modifier),
        shape = RoundedCornerShape(Dimens.spaceMd),
        color = if (navy) colors.overviewHeaderInset else colors.secondaryContainer,
        contentColor = if (navy) colors.onOverviewHeader else colors.onSecondaryContainer,
    ) {
        Row(
            modifier = Modifier.padding(horizontal = Dimens.spaceMd, vertical = Dimens.spaceSm),
            horizontalArrangement = Arrangement.spacedBy(Dimens.itemSpacing),
            verticalAlignment = Alignment.CenterVertically,
        ) {
            Icon(AppIcons.Info, contentDescription = null, modifier = Modifier.size(Dimens.badgeIconSize))
            Text("Saved copy from $savedAt", style = MaterialTheme.typography.bodyMedium)
        }
    }
}

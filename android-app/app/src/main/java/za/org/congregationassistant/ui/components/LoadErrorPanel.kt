package za.org.congregationassistant.ui.components

import androidx.compose.foundation.BorderStroke
import androidx.compose.foundation.layout.Spacer
import androidx.compose.foundation.layout.heightIn
import androidx.compose.foundation.layout.size
import androidx.compose.foundation.layout.width
import androidx.compose.material3.ButtonDefaults
import androidx.compose.material3.Icon
import androidx.compose.material3.MaterialTheme
import androidx.compose.material3.OutlinedButton
import androidx.compose.material3.Text
import androidx.compose.runtime.Composable
import androidx.compose.ui.Modifier
import androidx.compose.ui.unit.dp
import za.org.congregationassistant.ui.theme.AppIcons
import za.org.congregationassistant.ui.theme.Dimens

/**
 * Shared load-failure panel with high-contrast error styling, immediate TalkBack
 * announcement ([InfoPanelSeverity.Error] + `live = true`), and an inline
 * "Try again" action that disables itself while a retry is in flight.
 */
@Composable
internal fun LoadErrorPanel(
    title: String,
    message: String,
    loading: Boolean,
    onRetry: () -> Unit,
    modifier: Modifier = Modifier,
) {
    val onErrorContainer = MaterialTheme.colorScheme.onErrorContainer
    InfoPanel(
        title = title,
        message = message,
        severity = InfoPanelSeverity.Error,
        modifier = modifier,
        live = true,
        extraContent = {
            OutlinedButton(
                onClick = onRetry,
                enabled = !loading,
                colors = ButtonDefaults.outlinedButtonColors(
                    contentColor = onErrorContainer,
                    disabledContentColor = onErrorContainer.copy(alpha = 0.38f),
                ),
                border = BorderStroke(
                    width = 1.dp,
                    color = onErrorContainer.copy(alpha = if (loading) 0.38f else 1f),
                ),
                modifier = Modifier.heightIn(min = Dimens.buttonHeight),
            ) {
                Icon(
                    imageVector = AppIcons.Refresh,
                    contentDescription = null,
                    modifier = Modifier.size(Dimens.badgeIconSize),
                )
                Spacer(Modifier.width(Dimens.spaceSm))
                Text("Try again")
            }
        },
    )
}

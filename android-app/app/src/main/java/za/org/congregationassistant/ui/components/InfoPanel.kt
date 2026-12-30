package za.org.congregationassistant.ui.components

import androidx.compose.animation.core.Animatable
import androidx.compose.animation.core.LinearEasing
import androidx.compose.animation.core.tween
import androidx.compose.foundation.Canvas
import androidx.compose.foundation.layout.Arrangement
import androidx.compose.foundation.layout.Row
import androidx.compose.foundation.layout.Spacer
import androidx.compose.foundation.layout.heightIn
import androidx.compose.foundation.layout.size
import androidx.compose.foundation.layout.width
import androidx.compose.material3.Icon
import androidx.compose.material3.MaterialTheme
import androidx.compose.material3.Text
import androidx.compose.material3.TextButton
import androidx.compose.runtime.Composable
import androidx.compose.runtime.LaunchedEffect
import androidx.compose.runtime.getValue
import androidx.compose.runtime.remember
import androidx.compose.runtime.rememberUpdatedState
import androidx.compose.ui.Alignment
import androidx.compose.ui.Modifier
import androidx.compose.ui.graphics.Color
import androidx.compose.ui.graphics.StrokeCap
import androidx.compose.ui.graphics.drawscope.Stroke
import androidx.compose.ui.graphics.vector.ImageVector
import androidx.compose.ui.semantics.LiveRegionMode
import androidx.compose.ui.platform.LocalAccessibilityManager
import androidx.compose.ui.semantics.clearAndSetSemantics
import androidx.compose.ui.semantics.heading
import androidx.compose.ui.semantics.liveRegion
import androidx.compose.ui.semantics.semantics
import androidx.compose.ui.unit.dp
import kotlinx.coroutines.delay
import kotlinx.coroutines.launch
import za.org.congregationassistant.ui.theme.AppIcons
import za.org.congregationassistant.ui.theme.Dimens

// Longer waits (including "never") leave the banner up until it is dismissed.
private const val MAX_AUTO_DISMISS_MILLIS = 10L * 60L * 1000L

internal enum class InfoPanelSeverity { Info, Success, Warning, Error }

/**
 * Unified titled message panel used for banners, admin notices, and inline
 * status messages. When [live] is true the panel announces itself to screen
 * readers (assertively for errors, politely otherwise).
 */
@Composable
internal fun InfoPanel(
    message: String,
    severity: InfoPanelSeverity,
    modifier: Modifier = Modifier,
    title: String? = null,
    onDismiss: (() -> Unit)? = null,
    live: Boolean = false,
    autoDismissMillis: Long? = null,
    extraContent: (@Composable () -> Unit)? = null,
) {
    val colorScheme = MaterialTheme.colorScheme
    val (containerColor, contentColor) = when (severity) {
        InfoPanelSeverity.Info -> colorScheme.secondaryContainer to colorScheme.onSecondaryContainer
        InfoPanelSeverity.Success -> colorScheme.primaryContainer to colorScheme.onPrimaryContainer
        InfoPanelSeverity.Warning -> colorScheme.tertiaryContainer to colorScheme.onTertiaryContainer
        InfoPanelSeverity.Error -> colorScheme.errorContainer to colorScheme.onErrorContainer
    }
    // Android's accessibility timeout ("Time to take action") can lengthen the wait; with
    // TalkBack on, a banner that has a Dismiss button never closes by itself.
    val accessibilityManager = LocalAccessibilityManager.current
    val autoDismissDuration = autoDismissMillis
        ?.takeIf { it > 0L && onDismiss != null }
        ?.let { original ->
            accessibilityManager?.calculateRecommendedTimeoutMillis(
                originalTimeoutMillis = original,
                containsIcons = false,
                containsText = true,
                containsControls = true,
            ) ?: original
        }
        ?.takeIf { it <= MAX_AUTO_DISMISS_MILLIS }
    val currentOnDismiss by rememberUpdatedState(onDismiss)
    val remaining = remember(message, autoDismissDuration) { Animatable(1f) }
    if (autoDismissDuration != null) {
        LaunchedEffect(message, autoDismissDuration) {
            remaining.snapTo(1f)
            val animationJob = launch {
                remaining.animateTo(
                    targetValue = 0f,
                    animationSpec = tween(
                        durationMillis = autoDismissDuration.toInt(),
                        easing = LinearEasing,
                    ),
                )
            }
            try {
                // Keep the banner visible for the full wall-clock duration even when
                // Android animations are turned off (animator_duration_scale = 0).
                delay(autoDismissDuration)
                currentOnDismiss?.invoke()
            } finally {
                animationJob.cancel()
            }
        }
    }
    val liveModifier = if (live) {
        Modifier.semantics(mergeDescendants = true) {
            liveRegion = if (severity == InfoPanelSeverity.Error) {
                LiveRegionMode.Assertive
            } else {
                LiveRegionMode.Polite
            }
        }
    } else {
        Modifier
    }
    AppCard(
        modifier = modifier.then(liveModifier),
        containerColor = containerColor,
        contentColor = contentColor,
    ) {
        if (title != null) {
            Row(
                horizontalArrangement = Arrangement.spacedBy(Dimens.itemSpacing),
                verticalAlignment = Alignment.CenterVertically,
            ) {
                Icon(
                    imageVector = severity.icon(),
                    contentDescription = null,
                    modifier = Modifier.size(Dimens.badgeIconSize),
                )
                Text(
                    text = title,
                    style = MaterialTheme.typography.titleMedium,
                    modifier = Modifier.semantics { heading() },
                )
            }
        }
        Text(message, style = MaterialTheme.typography.bodyLarge)
        extraContent?.invoke()
        if (onDismiss != null) {
            TextButton(
                onClick = onDismiss,
                modifier = Modifier
                    .align(Alignment.End)
                    .heightIn(min = Dimens.minTouchTarget),
            ) {
                if (autoDismissDuration != null) {
                    AutoDismissTimerRing(
                        remaining = remaining.value,
                        color = contentColor,
                        modifier = Modifier.size(16.dp),
                    )
                    Spacer(Modifier.width(6.dp))
                }
                Text("Dismiss")
            }
        }
    }
}

@Composable
private fun AutoDismissTimerRing(
    remaining: Float,
    color: Color,
    modifier: Modifier = Modifier,
) {
    val fraction = remaining.coerceIn(0f, 1f)
    Canvas(modifier = modifier.clearAndSetSemantics { }) {
        val stroke = Stroke(width = 2.dp.toPx(), cap = StrokeCap.Round)
        drawCircle(
            color = color.copy(alpha = 0.25f),
            style = stroke,
        )
        if (fraction > 0f) {
            drawArc(
                color = color,
                startAngle = -90f,
                sweepAngle = 360f * fraction,
                useCenter = false,
                style = stroke,
            )
        }
    }
}

private fun InfoPanelSeverity.icon(): ImageVector = when (this) {
    InfoPanelSeverity.Info -> AppIcons.Info
    InfoPanelSeverity.Success -> AppIcons.CheckCircle
    InfoPanelSeverity.Warning -> AppIcons.Warning
    InfoPanelSeverity.Error -> AppIcons.Warning
}

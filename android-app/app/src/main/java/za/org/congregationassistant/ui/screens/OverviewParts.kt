package za.org.congregationassistant.ui.screens

import androidx.compose.foundation.BorderStroke
import androidx.compose.foundation.clickable
import androidx.compose.foundation.layout.Arrangement
import androidx.compose.foundation.layout.Box
import androidx.compose.foundation.layout.Column
import androidx.compose.foundation.layout.ColumnScope
import androidx.compose.foundation.layout.FlowRow
import androidx.compose.foundation.layout.PaddingValues
import androidx.compose.foundation.layout.Row
import androidx.compose.foundation.layout.Spacer
import androidx.compose.foundation.layout.WindowInsets
import androidx.compose.foundation.layout.WindowInsetsSides
import androidx.compose.foundation.layout.displayCutout
import androidx.compose.foundation.layout.fillMaxWidth
import androidx.compose.foundation.layout.heightIn
import androidx.compose.foundation.layout.offset
import androidx.compose.foundation.layout.only
import androidx.compose.foundation.layout.padding
import androidx.compose.foundation.layout.size
import androidx.compose.foundation.layout.systemBars
import androidx.compose.foundation.layout.union
import androidx.compose.foundation.layout.widthIn
import androidx.compose.foundation.layout.windowInsetsPadding
import androidx.compose.foundation.shape.CircleShape
import androidx.compose.foundation.shape.RoundedCornerShape
import androidx.compose.material3.ButtonDefaults
import androidx.compose.material3.FilledTonalButton
import androidx.compose.material3.HorizontalDivider
import androidx.compose.material3.Icon
import androidx.compose.material3.MaterialTheme
import androidx.compose.material3.OutlinedButton
import androidx.compose.material3.Surface
import androidx.compose.material3.Text
import androidx.compose.material3.TextButton
import androidx.compose.runtime.Composable
import androidx.compose.runtime.key
import androidx.compose.runtime.remember
import androidx.compose.ui.Alignment
import androidx.compose.ui.Modifier
import androidx.compose.ui.draw.clip
import androidx.compose.ui.graphics.Color
import androidx.compose.ui.graphics.painter.Painter
import androidx.compose.ui.layout.layout
import androidx.compose.ui.platform.LocalDensity
import androidx.compose.ui.platform.LocalLocale
import androidx.compose.ui.platform.LocalWindowInfo
import androidx.compose.ui.semantics.LiveRegionMode
import androidx.compose.ui.semantics.Role
import androidx.compose.ui.semantics.clearAndSetSemantics
import androidx.compose.ui.semantics.contentDescription
import androidx.compose.ui.semantics.heading
import androidx.compose.ui.semantics.liveRegion
import androidx.compose.ui.semantics.semantics
import androidx.compose.ui.semantics.stateDescription
import androidx.compose.ui.semantics.text
import androidx.compose.ui.text.AnnotatedString
import androidx.compose.ui.text.TextStyle
import androidx.compose.ui.text.font.FontWeight
import androidx.compose.ui.unit.dp
import java.time.LocalDate
import java.time.format.DateTimeFormatter
import za.org.congregationassistant.ui.components.AppCard
import za.org.congregationassistant.ui.components.StatusBadge
import za.org.congregationassistant.ui.theme.AppIcons
import za.org.congregationassistant.ui.theme.Dimens
import za.org.congregationassistant.ui.theme.onOverviewHeader
import za.org.congregationassistant.ui.theme.overviewHeader

/*
 * What the Overview is drawn with, for a publisher and for an administrator: the navy header,
 * headings with something beside them, and cards of rows that start with a tile.
 */

private val HeaderShape = RoundedCornerShape(bottomStart = 28.dp, bottomEnd = 28.dp)
private val TileShape = RoundedCornerShape(14.dp)
private val TileGap = 14.dp

/** Where a row's words start, beside its tile. */
private val WordsStart = Dimens.cardPadding + Dimens.minTouchTarget + TileGap

/**
 * Whether a row's words go under its tile instead of beside it: at large text on a phone they
 * would have only a few letters' width left.
 */
internal fun stackOverviewRow(windowWidthDp: Float, fontScale: Float): Boolean =
    fontScale >= 1.5f && windowWidthDp < 600f

@Composable
internal fun overviewRowsStacked(): Boolean {
    val density = LocalDensity.current
    val width = with(density) { LocalWindowInfo.current.containerSize.width.toDp().value }
    return stackOverviewRow(windowWidthDp = width, fontScale = density.fontScale)
}

/**
 * Clear of the camera cutout and of Android's buttons at the sides of a phone held sideways, where
 * the frame doesn't see to that already (see ConnectedScaffold's `sideToSide`).
 */
@Composable
internal fun Modifier.clearOfSides(): Modifier =
    windowInsetsPadding(WindowInsets.systemBars.union(WindowInsets.displayCutout).only(WindowInsetsSides.Horizontal))

/**
 * The navy header of an Overview, from edge to edge and rounded at the bottom; its words start
 * where the title in the bar above does. With [onOpen] the whole header is one button, and
 * [openLabel] is drawn on it as one; [actions] stand beside that.
 */
@Composable
internal fun OverviewHeader(
    eyebrow: String,
    title: String?,
    lines: List<String>,
    modifier: Modifier = Modifier,
    onOpen: (() -> Unit)? = null,
    /** What the drawn button says, and what a screen reader says a double tap does. */
    openLabel: String = "",
    openDescription: String = openLabel,
    actions: (@Composable () -> Unit)? = null,
) {
    val clickable = onOpen?.let {
        Modifier.clickable(onClickLabel = openDescription, role = Role.Button, onClick = it)
    } ?: Modifier.semantics(mergeDescendants = true) {}
    Surface(
        modifier = modifier.fillMaxWidth().clip(HeaderShape).then(clickable),
        color = MaterialTheme.colorScheme.overviewHeader,
        contentColor = MaterialTheme.colorScheme.onOverviewHeader,
    ) {
        Column(
            modifier = Modifier.clearOfSides().padding(
                start = Dimens.screenPadding,
                end = Dimens.screenPadding,
                top = Dimens.spaceMd,
                bottom = Dimens.spaceXl,
            ),
            verticalArrangement = Arrangement.spacedBy(Dimens.spaceXs),
        ) {
            Text(
                eyebrow,
                style = MaterialTheme.typography.labelLarge,
                fontWeight = FontWeight.Bold,
                modifier = Modifier.semantics { heading() },
            )
            title?.let { Text(it, style = MaterialTheme.typography.headlineMedium) }
            lines.forEach { UnbrokenText(it, style = MaterialTheme.typography.bodyLarge) }
            if (onOpen != null || actions != null) {
                FlowRow(
                    modifier = Modifier.fillMaxWidth().padding(top = Dimens.spaceMd),
                    horizontalArrangement = Arrangement.spacedBy(10.dp),
                    verticalArrangement = Arrangement.spacedBy(Dimens.spaceSm),
                    itemVerticalAlignment = Alignment.CenterVertically,
                ) {
                    if (onOpen != null) HeaderPill(openLabel)
                    actions?.invoke()
                }
            }
        }
    }
}

/** [text] with its days and months, and the dot before a talk's title, kept on one line ([unbroken]); it is read as [text]. */
@Composable
internal fun UnbrokenText(text: String, style: TextStyle, modifier: Modifier = Modifier, color: Color = Color.Unspecified) {
    Text(unbroken(text), style = style, color = color, modifier = modifier.semantics { this.text = AnnotatedString(text) })
}

/** Looks like a button, and is one with the header around it: a part has one thing to press, not two. */
@Composable
private fun HeaderPill(label: String) {
    Surface(
        shape = CircleShape,
        color = MaterialTheme.colorScheme.onOverviewHeader,
        contentColor = MaterialTheme.colorScheme.overviewHeader,
    ) {
        Box(
            modifier = Modifier.heightIn(min = Dimens.minTouchTarget).padding(horizontal = 20.dp, vertical = Dimens.spaceSm),
            contentAlignment = Alignment.Center,
        ) {
            Text(label, style = MaterialTheme.typography.labelLarge, fontWeight = FontWeight.Bold)
        }
    }
}

/** A second button on the navy header. */
@Composable
internal fun OverviewHeaderButton(
    label: String,
    onClick: () -> Unit,
    modifier: Modifier = Modifier,
    enabled: Boolean = true,
) {
    val color = MaterialTheme.colorScheme.onOverviewHeader
    OutlinedButton(
        onClick = onClick,
        enabled = enabled,
        modifier = modifier.heightIn(min = Dimens.minTouchTarget),
        shape = CircleShape,
        border = BorderStroke(1.5.dp, color),
        // Material greys a button that waits; grey on navy can't be read.
        colors = ButtonDefaults.outlinedButtonColors(contentColor = color, disabledContentColor = color),
        contentPadding = PaddingValues(horizontal = 20.dp, vertical = Dimens.spaceSm),
    ) {
        Text(label, style = MaterialTheme.typography.labelLarge, fontWeight = FontWeight.Bold)
    }
}

/** Inline error card for an Overview section that failed to load, with a Try again button. */
@Composable
internal fun OverviewLoadErrorCard(
    message: String,
    onRetry: () -> Unit,
    modifier: Modifier = Modifier,
    retrying: Boolean = false,
    buttonLabel: String = "Try again",
    retryingLabel: String = "Trying again…",
    buttonModifier: Modifier = Modifier,
) {
    val colorScheme = MaterialTheme.colorScheme
    AppCard(
        modifier = modifier.semantics {
            liveRegion = LiveRegionMode.Polite
        },
        containerColor = colorScheme.errorContainer,
        contentColor = colorScheme.onErrorContainer,
        highlightBorder = BorderStroke(1.dp, colorScheme.error.copy(alpha = 0.3f)),
    ) {
        Text(
            text = message,
            style = MaterialTheme.typography.bodyLarge,
        )
        FilledTonalButton(
            onClick = onRetry,
            enabled = !retrying,
            modifier = buttonModifier.heightIn(min = Dimens.minTouchTarget),
        ) {
            Text(
                text = if (retrying) retryingLabel else buttonLabel,
                style = MaterialTheme.typography.labelLarge,
                fontWeight = FontWeight.Bold,
            )
        }
    }
}

/** A section's heading, with a button or a few words beside it. */
@Composable
internal fun OverviewSectionHeading(
    title: String,
    modifier: Modifier = Modifier,
    beside: (@Composable () -> Unit)? = null,
) {
    FlowRow(
        modifier = modifier.fillMaxWidth().padding(top = Dimens.spaceSm),
        horizontalArrangement = Arrangement.SpaceBetween,
        itemVerticalAlignment = Alignment.CenterVertically,
    ) {
        Text(
            title,
            style = MaterialTheme.typography.titleMedium,
            fontWeight = FontWeight.Bold,
            color = MaterialTheme.colorScheme.onBackground,
            modifier = Modifier.semantics { heading() },
        )
        beside?.invoke()
    }
}

/**
 * For a button beside an [OverviewSectionHeading]: its touch area is taller than the line it stands
 * on and reaches into the free space above and below, so a heading with one is no further from its card.
 */
internal fun Modifier.besideHeading(): Modifier = layout { measurable, constraints ->
    val button = measurable.measure(constraints)
    val reach = Dimens.spaceMd.roundToPx()
    layout(button.width, button.height - 2 * reach) { button.placeRelative(0, -reach) }
}

/** One row of an [OverviewRows] card; [key] keeps its state (open or closed) when the rows change. */
internal class OverviewRowItem(val key: String, val content: @Composable () -> Unit)

/** A card of rows with a line between them. */
@Composable
internal fun OverviewRows(rows: List<OverviewRowItem>, modifier: Modifier = Modifier) {
    AppCard(
        modifier = modifier,
        contentPadding = PaddingValues(0.dp),
        verticalArrangement = Arrangement.spacedBy(0.dp),
    ) {
        rows.forEachIndexed { index, row ->
            key(row.key) {
                if (index > 0) OverviewRowDivider()
                row.content()
            }
        }
    }
}

@Composable
internal fun OverviewRowDivider() {
    HorizontalDivider(
        modifier = Modifier.padding(horizontal = Dimens.cardPadding),
        color = MaterialTheme.colorScheme.outlineVariant,
    )
}

/** What pressing a row does, which its arrow shows: it goes somewhere, or opens where it is. */
internal sealed interface OverviewRowAction {
    val onClick: () -> Unit
    val label: String

    data class Open(override val label: String, override val onClick: () -> Unit) : OverviewRowAction

    data class Expand(val expanded: Boolean, override val onClick: () -> Unit) : OverviewRowAction {
        override val label: String get() = if (expanded) "Hide the details" else "Show the details"
    }
}

/**
 * One row of a card: its tile, a title, a line under it and what is different about it. The words
 * and the tile are one node, read as [label]; [below] stands under them, inside the row.
 */
@Composable
internal fun OverviewRow(
    title: String,
    line: String,
    label: String,
    tile: @Composable () -> Unit,
    modifier: Modifier = Modifier,
    flags: List<ComingUpFlag> = emptyList(),
    action: OverviewRowAction? = null,
    below: (@Composable ColumnScope.() -> Unit)? = null,
) {
    val clickable = action?.let {
        Modifier.clickable(onClickLabel = it.label, role = Role.Button, onClick = it.onClick)
    } ?: Modifier
    val stacked = overviewRowsStacked()
    Column(modifier = Modifier.fillMaxWidth()) {
        Column(
            modifier = modifier
                .fillMaxWidth()
                .then(clickable)
                .semantics(mergeDescendants = true) {
                    contentDescription = label
                    if (action is OverviewRowAction.Expand) {
                        stateDescription = if (action.expanded) "Open" else "Closed"
                    }
                }
                .heightIn(min = Dimens.rowHeight)
                .padding(horizontal = Dimens.cardPadding, vertical = 10.dp),
            verticalArrangement = Arrangement.spacedBy(Dimens.spaceSm, Alignment.CenterVertically),
        ) {
            Row(
                modifier = Modifier.fillMaxWidth(),
                horizontalArrangement = Arrangement.spacedBy(TileGap),
                verticalAlignment = Alignment.CenterVertically,
            ) {
                tile()
                if (stacked) Spacer(Modifier.weight(1f)) else OverviewRowWords(title, line, flags, Modifier.weight(1f))
                action?.let {
                    Icon(
                        imageVector = when {
                            it !is OverviewRowAction.Expand -> AppIcons.ChevronRight
                            it.expanded -> AppIcons.ExpandLess
                            else -> AppIcons.ExpandMore
                        },
                        contentDescription = null,
                        tint = MaterialTheme.colorScheme.onSurfaceVariant,
                    )
                }
            }
            if (stacked) OverviewRowWords(title, line, flags)
        }
        below?.let {
            Column(
                modifier = Modifier
                    .fillMaxWidth()
                    .padding(start = if (stacked) Dimens.cardPadding else WordsStart, end = Dimens.cardPadding, bottom = Dimens.spaceSm),
                verticalArrangement = Arrangement.spacedBy(Dimens.spaceXs),
                content = it,
            )
        }
    }
}

@Composable
private fun OverviewRowWords(title: String, line: String, flags: List<ComingUpFlag>, modifier: Modifier = Modifier) {
    Column(modifier = modifier, verticalArrangement = Arrangement.spacedBy(Dimens.spaceXs / 2)) {
        Text(title, style = MaterialTheme.typography.titleMedium, fontWeight = FontWeight.Bold)
        if (line.isNotBlank()) {
            UnbrokenText(
                line,
                style = MaterialTheme.typography.bodyMedium,
                color = MaterialTheme.colorScheme.onSurfaceVariant,
            )
        }
        if (flags.isNotEmpty()) {
            FlowRow(
                modifier = Modifier.padding(top = Dimens.spaceXs),
                horizontalArrangement = Arrangement.spacedBy(Dimens.spaceSm),
                verticalArrangement = Arrangement.spacedBy(Dimens.spaceXs),
            ) {
                flags.forEach { StatusBadge(kind = it.kind, label = it.label) }
            }
        }
    }
}

/** A row's tile says nothing of its own: the row's words, or its label, say the day or the number. */
@Composable
private fun OverviewTile(
    containerColor: Color,
    contentColor: Color,
    content: @Composable ColumnScope.() -> Unit,
) {
    Surface(
        modifier = Modifier.clearAndSetSemantics {},
        shape = TileShape,
        color = containerColor,
        contentColor = contentColor,
    ) {
        Column(
            modifier = Modifier
                .widthIn(min = Dimens.minTouchTarget)
                .heightIn(min = Dimens.minTouchTarget)
                .padding(horizontal = 6.dp, vertical = Dimens.spaceXs),
            horizontalAlignment = Alignment.CenterHorizontally,
            verticalArrangement = Arrangement.Center,
            content = content,
        )
    }
}

/** The weekday and the day of the month; navy on the person's own part. */
@Composable
internal fun OverviewDayTile(date: LocalDate, own: Boolean) {
    val locale = LocalLocale.current.platformLocale
    val weekday = remember(locale) { DateTimeFormatter.ofPattern("EEE", locale) }
    OverviewTile(
        containerColor = if (own) MaterialTheme.colorScheme.primary else MaterialTheme.colorScheme.secondaryContainer,
        contentColor = if (own) MaterialTheme.colorScheme.onPrimary else MaterialTheme.colorScheme.onSecondaryContainer,
    ) {
        Text(date.format(weekday), style = MaterialTheme.typography.labelSmall, fontWeight = FontWeight.Bold)
        Text(date.dayOfMonth.toString(), style = MaterialTheme.typography.titleMedium, fontWeight = FontWeight.Bold)
    }
}

/** An icon; amber when it is something still to be done. */
@Composable
internal fun OverviewIconTile(icon: Painter, amber: Boolean = false) {
    OverviewTile(
        containerColor = if (amber) MaterialTheme.colorScheme.tertiaryContainer else MaterialTheme.colorScheme.secondaryContainer,
        contentColor = if (amber) MaterialTheme.colorScheme.onTertiaryContainer else MaterialTheme.colorScheme.onSecondaryContainer,
    ) {
        Icon(painter = icon, contentDescription = null, modifier = Modifier.size(24.dp))
    }
}

/** How many wait, in amber. */
@Composable
internal fun OverviewCountTile(count: Int) {
    OverviewTile(
        containerColor = MaterialTheme.colorScheme.tertiaryContainer,
        contentColor = MaterialTheme.colorScheme.onTertiaryContainer,
    ) {
        Text(count.toString(), style = MaterialTheme.typography.titleMedium, fontWeight = FontWeight.Bold)
    }
}

/** On the rows of the Overview that ask for reports: they come back when the next month's are due. */
internal const val HIDE_UNTIL_NEXT_MONTH = "Hide until next month"

/** A plain text button inside a row; its words start where the row's words do. */
@Composable
internal fun OverviewRowButton(
    label: String,
    onClick: () -> Unit,
    modifier: Modifier = Modifier,
    enabled: Boolean = true,
) {
    TextButton(
        onClick = onClick,
        enabled = enabled,
        modifier = modifier.offset(x = -Dimens.spaceSm).heightIn(min = Dimens.minTouchTarget),
        contentPadding = PaddingValues(horizontal = Dimens.spaceSm),
    ) { Text(label) }
}

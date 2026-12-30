package za.org.congregationassistant.ui.screens

import androidx.compose.foundation.Canvas
import androidx.compose.foundation.gestures.detectTapGestures
import androidx.compose.foundation.layout.Arrangement
import androidx.compose.foundation.layout.BoxWithConstraints
import androidx.compose.foundation.layout.Column
import androidx.compose.foundation.layout.FlowRow
import androidx.compose.foundation.layout.IntrinsicSize
import androidx.compose.foundation.layout.Row
import androidx.compose.foundation.layout.fillMaxHeight
import androidx.compose.foundation.layout.fillMaxWidth
import androidx.compose.foundation.layout.height
import androidx.compose.foundation.layout.heightIn
import androidx.compose.foundation.layout.padding
import androidx.compose.foundation.layout.size
import androidx.compose.foundation.lazy.LazyListScope
import androidx.compose.foundation.lazy.items
import androidx.compose.foundation.shape.RoundedCornerShape
import androidx.compose.material3.MaterialTheme
import androidx.compose.material3.OutlinedButton
import androidx.compose.material3.Surface
import androidx.compose.material3.Text
import androidx.compose.runtime.Composable
import androidx.compose.runtime.getValue
import androidx.compose.runtime.mutableStateOf
import androidx.compose.runtime.remember
import androidx.compose.runtime.setValue
import androidx.compose.ui.Alignment
import androidx.compose.ui.Modifier
import androidx.compose.ui.geometry.Offset
import androidx.compose.ui.geometry.Size
import androidx.compose.ui.graphics.Color
import androidx.compose.ui.graphics.Path
import androidx.compose.ui.graphics.PathEffect
import androidx.compose.ui.graphics.StrokeCap
import androidx.compose.ui.graphics.StrokeJoin
import androidx.compose.ui.graphics.drawscope.DrawScope
import androidx.compose.ui.graphics.drawscope.Stroke
import androidx.compose.ui.input.pointer.pointerInput
import androidx.compose.ui.platform.LocalDensity
import androidx.compose.ui.semantics.clearAndSetSemantics
import androidx.compose.ui.semantics.contentDescription
import androidx.compose.ui.semantics.heading
import androidx.compose.ui.semantics.semantics
import androidx.compose.ui.semantics.testTag as semanticsTestTag
import androidx.compose.ui.text.TextMeasurer
import androidx.compose.ui.text.TextStyle
import androidx.compose.ui.text.drawText
import androidx.compose.ui.text.font.FontWeight
import androidx.compose.ui.text.rememberTextMeasurer
import androidx.compose.ui.text.style.TextAlign
import androidx.compose.ui.unit.Dp
import androidx.compose.ui.unit.dp
import androidx.compose.ui.unit.isSpecified
import java.time.LocalDate
import java.time.Month
import java.time.YearMonth
import java.time.format.DateTimeFormatter
import java.time.format.TextStyle as DateTextStyle
import java.time.temporal.ChronoUnit
import java.util.Locale
import kotlin.math.abs
import kotlin.math.roundToInt
import za.org.congregationassistant.data.AttendanceKindTotals
import za.org.congregationassistant.data.AttendanceServiceYear
import za.org.congregationassistant.data.AttendanceSummaryMonth
import za.org.congregationassistant.data.RecentAttendance
import za.org.congregationassistant.data.RecentAttendanceMeeting
import za.org.congregationassistant.ui.ATTENDANCE_GRAPH_UPDATE_MESSAGE
import za.org.congregationassistant.ui.ATTENDANCE_RECENT_MONTH_CHOICES
import za.org.congregationassistant.ui.AttendanceGraphUiState
import za.org.congregationassistant.ui.AttendanceGraphView
import za.org.congregationassistant.ui.attendanceServiceYearRange
import za.org.congregationassistant.ui.components.AppCard
import za.org.congregationassistant.ui.components.ChoiceSwitcher
import za.org.congregationassistant.ui.components.InfoPanel
import za.org.congregationassistant.ui.components.InfoPanelSeverity
import za.org.congregationassistant.ui.components.MonthSelector
import za.org.congregationassistant.ui.components.SectionHeading
import za.org.congregationassistant.ui.components.StatusBadge
import za.org.congregationassistant.ui.components.StatusKind
import za.org.congregationassistant.ui.shownServiceYear
import za.org.congregationassistant.ui.theme.Dimens

internal const val ATTENDANCE_GRAPH_TAG = "attendance-graph"
internal const val ATTENDANCE_GRAPH_CHART_TAG = "attendance-graph-chart"

internal val ATTENDANCE_MODE_LABELS = listOf("Record", "Graph")
internal val ATTENDANCE_GRAPH_VIEW_LABELS = listOf("Monthly averages", "Every meeting")

/**
 * Record | Graph at the top of Attendance.
 */
@Composable
internal fun AttendanceModeSwitch(
    showGraph: Boolean,
    graphEnabled: Boolean,
    onShowGraph: (Boolean) -> Unit,
    modifier: Modifier = Modifier,
) {
    ChoiceSwitcher(
        options = ATTENDANCE_MODE_LABELS,
        selectedIndex = if (showGraph) 1 else 0,
        onSelect = { index -> onShowGraph(index == 1) },
        enabledOptions = listOf(true, showGraph || graphEnabled),
        modifier = modifier,
    )
}

/**
 * The Graph side of Attendance.
 */
internal fun LazyListScope.attendanceGraphItems(
    graph: AttendanceGraphUiState,
    onSelectView: (AttendanceGraphView) -> Unit,
    onSelectServiceYear: (Int) -> Unit,
    onSelectRecentMonths: (Int) -> Unit,
    onRetry: () -> Unit,
) {
    item(key = "graph-view") {
        ChoiceSwitcher(
            options = ATTENDANCE_GRAPH_VIEW_LABELS,
            selectedIndex = graph.view.ordinal,
            onSelect = { index -> onSelectView(AttendanceGraphView.entries[index]) },
        )
    }
    if (graph.needsPluginUpdate) {
        item(key = "graph-update") {
            InfoPanel(
                title = "Graphs unavailable",
                message = ATTENDANCE_GRAPH_UPDATE_MESSAGE,
                severity = InfoPanelSeverity.Info,
            )
        }
        return
    }
    graph.error?.let { error ->
        item(key = "graph-error") {
            InfoPanel(
                title = "Graph unavailable",
                message = error,
                severity = InfoPanelSeverity.Error,
                live = true,
                extraContent = {
                    OutlinedButton(
                        onClick = onRetry,
                        enabled = !graph.loading,
                        modifier = Modifier.heightIn(min = Dimens.buttonHeight),
                    ) {
                        Text("Try again")
                    }
                },
            )
        }
    }
    when (graph.view) {
        AttendanceGraphView.MONTHLY -> monthlyAverageItems(graph, onSelectServiceYear)
        AttendanceGraphView.EVERY_MEETING -> everyMeetingItems(graph, onSelectRecentMonths)
    }
}

/** Modern M3 Hero Stat Tiles displaying Average Attendance & Peak Metrics. */
@Composable
private fun AttendanceStatHeroCards(
    midweekAvg: Int?,
    weekendAvg: Int?,
    peakAttendance: Int?,
) {
    BoxWithConstraints(modifier = Modifier.fillMaxWidth()) {
        val fontScale = LocalDensity.current.fontScale
        val isBigPhone = maxWidth >= 400.dp && fontScale <= 1.15f

        if (isBigPhone) {
            Row(
                modifier = Modifier
                    .fillMaxWidth()
                    .height(IntrinsicSize.Min),
                horizontalArrangement = Arrangement.spacedBy(Dimens.spaceSm),
            ) {
                Surface(
                    modifier = Modifier
                        .weight(1f)
                        .fillMaxHeight(),
                    shape = RoundedCornerShape(20.dp),
                    color = MaterialTheme.colorScheme.primaryContainer,
                    contentColor = MaterialTheme.colorScheme.onPrimaryContainer,
                ) {
                    Column(
                        modifier = Modifier.padding(Dimens.cardPadding),
                        verticalArrangement = Arrangement.SpaceBetween,
                    ) {
                        Text("Midweek Average", style = MaterialTheme.typography.labelMedium)
                        Text(
                            text = midweekAvg?.toString() ?: "—",
                            style = MaterialTheme.typography.headlineLarge,
                            fontWeight = FontWeight.Bold,
                        )
                        Text("Midweek", style = MaterialTheme.typography.labelSmall)
                    }
                }

                Surface(
                    modifier = Modifier
                        .weight(1f)
                        .fillMaxHeight(),
                    shape = RoundedCornerShape(20.dp),
                    color = MaterialTheme.colorScheme.tertiaryContainer,
                    contentColor = MaterialTheme.colorScheme.onTertiaryContainer,
                ) {
                    Column(
                        modifier = Modifier.padding(Dimens.cardPadding),
                        verticalArrangement = Arrangement.SpaceBetween,
                    ) {
                        Text("Weekend Average", style = MaterialTheme.typography.labelMedium)
                        Text(
                            text = weekendAvg?.toString() ?: "—",
                            style = MaterialTheme.typography.headlineLarge,
                            fontWeight = FontWeight.Bold,
                        )
                        Text("Peak: ${peakAttendance ?: "—"}", style = MaterialTheme.typography.labelSmall)
                    }
                }
            }
        } else {
            Column(verticalArrangement = Arrangement.spacedBy(Dimens.spaceSm)) {
                Surface(
                    modifier = Modifier.fillMaxWidth(),
                    shape = RoundedCornerShape(20.dp),
                    color = MaterialTheme.colorScheme.primaryContainer,
                    contentColor = MaterialTheme.colorScheme.onPrimaryContainer,
                ) {
                    // Beside the average while both fit, otherwise under it.
                    FlowRow(
                        modifier = Modifier
                            .fillMaxWidth()
                            .padding(Dimens.cardPadding),
                        horizontalArrangement = Arrangement.SpaceBetween,
                        verticalArrangement = Arrangement.spacedBy(Dimens.spaceSm),
                        itemVerticalAlignment = Alignment.CenterVertically,
                    ) {
                        Column(modifier = Modifier.padding(end = Dimens.spaceSm)) {
                            Text("Midweek Average", style = MaterialTheme.typography.labelMedium)
                            Text(
                                text = midweekAvg?.toString() ?: "—",
                                style = MaterialTheme.typography.headlineMedium,
                                fontWeight = FontWeight.Bold,
                            )
                        }
                        StatusBadge(kind = StatusKind.Active, label = "Midweek")
                    }
                }

                Surface(
                    modifier = Modifier.fillMaxWidth(),
                    shape = RoundedCornerShape(20.dp),
                    color = MaterialTheme.colorScheme.tertiaryContainer,
                    contentColor = MaterialTheme.colorScheme.onTertiaryContainer,
                ) {
                    // Beside the average while both fit, otherwise under it.
                    FlowRow(
                        modifier = Modifier
                            .fillMaxWidth()
                            .padding(Dimens.cardPadding),
                        horizontalArrangement = Arrangement.SpaceBetween,
                        verticalArrangement = Arrangement.spacedBy(Dimens.spaceSm),
                        itemVerticalAlignment = Alignment.CenterVertically,
                    ) {
                        Column(modifier = Modifier.padding(end = Dimens.spaceSm)) {
                            Text("Weekend Average", style = MaterialTheme.typography.labelMedium)
                            Text(
                                text = weekendAvg?.toString() ?: "—",
                                style = MaterialTheme.typography.headlineMedium,
                                fontWeight = FontWeight.Bold,
                            )
                        }
                        StatusBadge(kind = StatusKind.Today, label = "Peak: ${peakAttendance ?: "—"}")
                    }
                }
            }
        }
    }
}

private fun LazyListScope.monthlyAverageItems(
    graph: AttendanceGraphUiState,
    onSelectServiceYear: (Int) -> Unit,
) {
    val selected = graph.selectedServiceYear
    val current = graph.currentServiceYear
    if (selected != null && current != null) {
        item(key = "service-year") {
            ServiceYearSelector(selected, attendanceServiceYearRange(current), onSelectServiceYear)
        }
    }
    val year = graph.shownServiceYear()
    if (year == null) {
        if (graph.error == null) graphLoadingItem()
        return
    }

    val chart = monthlyAverageChart(year)
    val peak = (year.months.mapNotNull { it.midweek.average } + year.months.mapNotNull { it.weekend.average }).maxOrNull()

    item(key = "monthly-stat-heroes") {
        AttendanceStatHeroCards(
            midweekAvg = year.midweekAverage,
            weekendAvg = year.weekendAverage,
            peakAttendance = peak,
        )
    }

    if (chart == null) {
        item(key = "monthly-empty") {
            InfoPanel(
                message = "No attendance has been recorded for this service year yet.",
                severity = InfoPanelSeverity.Info,
            )
        }
        return
    }
    val split = monthlySplitCharts(year)
    if (split.isEmpty()) {
        item(key = "monthly-chart") { AttendanceChartCard(title = "Average attendance each month", chart = chart) }
    } else {
        attendanceSplitChartItems("monthly", "Average attendance each month", split, "this service year")
        item(key = "monthly-split-note") {
            Text(ATTENDANCE_SPLIT_AVERAGES_NOTE, style = MaterialTheme.typography.bodyMedium)
        }
    }
    item(key = "s88-heading") { SectionHeading("Congregation Meeting Attendance Record (S-88)") }
    items(year.months, key = { "s88-${it.year}-${it.month}" }) { month -> AttendanceSummaryMonthCard(month) }
    item(key = "s88-average") {
        AppCard(modifier = Modifier.clearAndSetSemantics { contentDescription = attendanceAverageDescription(year) }) {
            Text(attendanceAverageLine(year), style = MaterialTheme.typography.bodyLarge)
        }
    }
    if (split.isNotEmpty()) {
        item(key = "split-average-heading") { SectionHeading("In person and online averages") }
        item(key = "split-averages") { AttendanceSplitAveragesCard(year) }
    }
}

private fun LazyListScope.everyMeetingItems(
    graph: AttendanceGraphUiState,
    onSelectRecentMonths: (Int) -> Unit,
) {
    item(key = "recent-range") {
        ChoiceSwitcher(
            options = ATTENDANCE_RECENT_MONTH_CHOICES.map(::attendanceRecentRangeLabel),
            selectedIndex = ATTENDANCE_RECENT_MONTH_CHOICES.indexOf(graph.recentMonths),
            onSelect = { index -> onSelectRecentMonths(ATTENDANCE_RECENT_MONTH_CHOICES[index]) },
        )
    }
    val recent = graph.recent
    if (recent == null) {
        if (graph.error == null) graphLoadingItem()
        return
    }
    val today = recentAttendanceToday(recent) ?: return
    val months = graph.recentMonths
    val meetings = recentAttendanceWindow(recent.meetings, today, months)
    val chart = everyMeetingChart(meetings, today, months)
    val split = everyMeetingSplitCharts(meetings, today, months)

    val validCounts = meetings.mapNotNull { it.attendance }
    val midweekCounts = meetings.filter { it.kind == "midweek" }.mapNotNull { it.attendance }
    val weekendCounts = meetings.filter { it.kind == "weekend" }.mapNotNull { it.attendance }

    item(key = "recent-stat-heroes") {
        AttendanceStatHeroCards(
            midweekAvg = if (midweekCounts.isNotEmpty()) midweekCounts.average().roundToInt() else null,
            weekendAvg = if (weekendCounts.isNotEmpty()) weekendCounts.average().roundToInt() else null,
            peakAttendance = validCounts.maxOrNull(),
        )
    }

    if (chart == null) {
        item(key = "recent-empty") {
            InfoPanel(
                message = "No meetings were counted in the last $months months.",
                severity = InfoPanelSeverity.Info,
            )
        }
    } else if (split.isEmpty()) {
        item(key = "recent-chart") { AttendanceChartCard(title = "Attendance at each meeting", chart = chart) }
    } else {
        attendanceSplitChartItems("recent", "Attendance at each meeting", split, "the last $months months")
    }
    if (meetings.isNotEmpty()) {
        item(key = "recent-heading") { SectionHeading("Each meeting, newest first") }
        items(recentAttendanceByMonth(meetings), key = { "recent-${it.month}" }) { group ->
            AppCard {
                Text(
                    fieldServicePeriodLabel(group.month.year, group.month.monthValue),
                    style = MaterialTheme.typography.titleMedium,
                    modifier = Modifier.semantics { heading() },
                )
                group.meetings.forEach { meeting ->
                    Text(recentAttendanceRow(meeting, split = split.isNotEmpty()), style = MaterialTheme.typography.bodyLarge)
                }
            }
        }
    }
}

private fun LazyListScope.graphLoadingItem() {
    item(key = "graph-loading") {
        InfoPanel(message = "Loading the attendance graph…", severity = InfoPanelSeverity.Info)
    }
}

@Composable
private fun ServiceYearSelector(
    selected: Int,
    range: IntRange,
    onSelect: (Int) -> Unit,
) {
    Column(verticalArrangement = Arrangement.spacedBy(Dimens.spaceXs)) {
        MonthSelector(
            label = "Service year $selected",
            previousDescription = "Previous service year, ${attendanceServiceYearLabel(selected - 1)}",
            nextDescription = "Next service year, ${attendanceServiceYearLabel(selected + 1)}",
            enabled = true,
            onPrevious = { onSelect(selected - 1) },
            onNext = { onSelect(selected + 1) },
            canGoPrevious = selected > range.first,
            canGoNext = selected < range.last,
        )
        Text(
            attendanceServiceYearMonths(selected),
            style = MaterialTheme.typography.bodyMedium,
            color = MaterialTheme.colorScheme.onSurfaceVariant,
            textAlign = TextAlign.Center,
            modifier = Modifier.fillMaxWidth(),
        )
    }
}

@Composable
private fun AttendanceSummaryMonthCard(month: AttendanceSummaryMonth) {
    AppCard(modifier = Modifier.clearAndSetSemantics { contentDescription = attendanceSummaryDescription(month) }) {
        Text(
            fieldServicePeriodLabel(month.year, month.month),
            style = MaterialTheme.typography.titleMedium,
        )
        Text(attendanceSummaryLine("Midweek", month.midweek), style = MaterialTheme.typography.bodyLarge)
        Text(attendanceSummaryLine("Weekend", month.weekend), style = MaterialTheme.typography.bodyLarge)
    }
}

@Composable
private fun AttendanceChartCard(title: String, chart: AttendanceChart) {
    var selection by remember(chart) { mutableStateOf<AttendanceChartSelection?>(null) }
    val scheme = MaterialTheme.colorScheme
    val midweek = AttendanceLineLook("Midweek", scheme.primary, AttendanceMarker.CIRCLE)
    val weekend = AttendanceLineLook("Weekend", scheme.tertiary, AttendanceMarker.SQUARE, DASH, DASH_GAP)
    val plot = remember(chart, midweek, weekend) {
        AttendancePlot(listOf(chart.weekend to weekend, chart.midweek to midweek), chart.xLabels, chart.maxValue)
    }

    AppCard {
        Text(title, style = MaterialTheme.typography.titleMedium, modifier = Modifier.semantics { heading() })
        Column(
            modifier = Modifier
                .fillMaxWidth()
                .clearAndSetSemantics {
                    contentDescription = chart.description
                    semanticsTestTag = ATTENDANCE_GRAPH_CHART_TAG
                },
            verticalArrangement = Arrangement.spacedBy(Dimens.spaceMd),
        ) {
            AttendanceLineChart(
                plot = plot,
                selectedX = selection?.x,
                onTap = { fraction -> selection = selectAttendancePoint(chart, fraction) },
            )
            AttendanceChartLegend(listOf(midweek, weekend))
        }

        selection?.let { item ->
            Surface(
                shape = RoundedCornerShape(12.dp),
                color = MaterialTheme.colorScheme.surfaceContainerHigh,
                modifier = Modifier.fillMaxWidth(),
            ) {
                Row(
                    modifier = Modifier
                        .fillMaxWidth()
                        .padding(horizontal = 12.dp, vertical = 8.dp),
                    horizontalArrangement = Arrangement.SpaceBetween,
                    verticalAlignment = Alignment.CenterVertically,
                ) {
                    Text(
                        if (item.label.isNotEmpty()) "Selected: ${item.label}" else "Selected",
                        style = MaterialTheme.typography.labelMedium,
                        fontWeight = FontWeight.Bold,
                    )
                    Text("Midweek: ${item.midweek ?: "—"}", style = MaterialTheme.typography.labelSmall, color = MaterialTheme.colorScheme.primary)
                    Text("Weekend: ${item.weekend ?: "—"}", style = MaterialTheme.typography.labelSmall, color = MaterialTheme.colorScheme.tertiary)
                }
            }
        }
    }
}

internal enum class AttendanceMarker { CIRCLE, SQUARE, DIAMOND }

/** How one line looks, in the graph and in its legend: the dash and the marker tell it apart without the colour. */
internal data class AttendanceLineLook(
    val label: String,
    val color: Color,
    val marker: AttendanceMarker,
    val dash: Dp? = null,
    val dashGap: Dp = 0.dp,
)

/** What the canvas draws: the lines, the last one on top, and the scale from 0 to [maxValue]. */
internal data class AttendancePlot(
    val lines: List<Pair<List<AttendanceChartPoint>, AttendanceLineLook>>,
    val xLabels: List<AttendanceAxisLabel>,
    val maxValue: Int,
)

private data class AttendanceChartColors(
    val grid: Color,
    val label: Color,
    val surface: Color,
)

@Composable
private fun attendanceChartColors(): AttendanceChartColors {
    val scheme = MaterialTheme.colorScheme
    return AttendanceChartColors(
        grid = scheme.outlineVariant,
        label = scheme.onSurfaceVariant,
        surface = scheme.surface,
    )
}

/** Interactive Touch Line Chart; [onTap] gets how far along the period the touch was, 0 to 1. */
@Composable
internal fun AttendanceLineChart(
    plot: AttendancePlot,
    selectedX: Float?,
    onTap: (Float) -> Unit,
) {
    val colors = attendanceChartColors()
    val labelStyle = MaterialTheme.typography.labelMedium
    val textMeasurer = rememberTextMeasurer()
    val density = LocalDensity.current
    val labelHeight = with(density) {
        (if (labelStyle.lineHeight.isSpecified) labelStyle.lineHeight else labelStyle.fontSize).toDp()
    }
    val plotHeight = maxOf(MIN_PLOT_HEIGHT, labelHeight * PLOT_HEIGHT_IN_LABELS)

    Canvas(
        modifier = Modifier
            .fillMaxWidth()
            .height(labelHeight / 2 + plotHeight + X_LABEL_GAP + labelHeight)
            .pointerInput(plot, labelStyle, plotHeight, labelHeight) {
                detectTapGestures { offset ->
                    val gap = LABEL_GAP.toPx()
                    val plotHeightPx = plotHeight.toPx()
                    val labelHeightPx = labelHeight.toPx()
                    val intervals = (plotHeightPx / (labelHeightPx * 1.6f)).toInt().coerceIn(1, MAX_Y_INTERVALS)
                    val axis = attendanceAxis(plot.maxValue, intervals)
                    val yLabelWidth = axis.ticks.maxOf {
                        textMeasurer.measure(it.toString(), labelStyle, softWrap = false, maxLines = 1).size.width
                    }
                    val plotLeft = yLabelWidth + gap
                    val plotWidth = (size.width - MARKER_ROOM.toPx() - plotLeft).coerceAtLeast(1f)
                    val tappedFraction = ((offset.x - plotLeft) / plotWidth).coerceIn(0f, 1f)
                    onTap(tappedFraction)
                }
            },
    ) {
        drawAttendanceChart(
            plot = plot,
            colors = colors,
            textMeasurer = textMeasurer,
            labelStyle = labelStyle,
            labelHeight = labelHeight.toPx(),
            plotHeight = plotHeight.toPx(),
            selectedX = selectedX,
        )
    }
}

private fun DrawScope.drawAttendanceChart(
    plot: AttendancePlot,
    colors: AttendanceChartColors,
    textMeasurer: TextMeasurer,
    labelStyle: TextStyle,
    labelHeight: Float,
    plotHeight: Float,
    selectedX: Float? = null,
) {
    val gap = LABEL_GAP.toPx()
    val plotTop = labelHeight / 2
    val plotBottom = plotTop + plotHeight
    val intervals = (plotHeight / (labelHeight * 1.6f)).toInt().coerceIn(1, MAX_Y_INTERVALS)
    val axis = attendanceAxis(plot.maxValue, intervals)
    val yLabels = axis.ticks.map { textMeasurer.measure(it.toString(), labelStyle, softWrap = false, maxLines = 1) }
    val plotLeft = yLabels.maxOf { it.size.width } + gap
    val plotWidth = (size.width - MARKER_ROOM.toPx() - plotLeft).coerceAtLeast(1f)
    fun xOf(fraction: Float) = plotLeft + fraction * plotWidth
    fun yOf(value: Int) = plotBottom - value.toFloat() / axis.top * plotHeight

    axis.ticks.forEachIndexed { index, tick ->
        val y = yOf(tick)
        drawLine(colors.grid, Offset(plotLeft, y), Offset(size.width, y), strokeWidth = GRID_WIDTH.toPx())
        val label = yLabels[index]
        drawText(
            label,
            color = colors.label,
            topLeft = Offset(plotLeft - gap - label.size.width, y - label.size.height / 2f),
        )
    }

    val xLabels = plot.xLabels.map { textMeasurer.measure(it.text, labelStyle, softWrap = false, maxLines = 1) }
    val centers = plot.xLabels.map { xOf(it.x) }
    val widths = xLabels.map { it.size.width.toFloat() }
    val step = attendanceLabelStep(centers, widths, gap, plotLeft, size.width)
    for (index in plot.xLabels.indices step step) {
        drawText(
            xLabels[index],
            color = colors.label,
            topLeft = Offset(
                attendanceLabelLeft(centers[index], widths[index], plotLeft, size.width),
                plotBottom + X_LABEL_GAP.toPx(),
            ),
        )
    }

    selectedX?.let { sx ->
        val guideX = xOf(sx.coerceIn(0f, 1f))
        drawLine(
            color = colors.label.copy(alpha = 0.4f),
            start = Offset(guideX, plotTop),
            end = Offset(guideX, plotBottom),
            strokeWidth = 2.dp.toPx(),
            pathEffect = PathEffect.dashPathEffect(floatArrayOf(6f, 6f)),
        )
    }

    plot.lines.forEach { (points, look) -> drawAttendanceSeries(points, look, colors.surface, ::xOf, ::yOf) }
}

private fun DrawScope.drawAttendanceSeries(
    points: List<AttendanceChartPoint>,
    look: AttendanceLineLook,
    surface: Color,
    xOf: (Float) -> Float,
    yOf: (Int) -> Float,
) {
    val positions = points.map { point -> point.value?.let { Offset(xOf(point.x), yOf(it)) } }
    val runs = attendanceSeriesRuns(points)
    val path = Path()
    for (run in runs) {
        if (run.size < 2) continue
        val first = positions[run.first()] ?: continue
        path.moveTo(first.x, first.y)
        for (index in run.drop(1)) positions[index]?.let { path.lineTo(it.x, it.y) }
    }
    drawPath(
        path,
        look.color,
        style = Stroke(
            width = LINE_WIDTH.toPx(),
            cap = if (look.dash != null) StrokeCap.Butt else StrokeCap.Round,
            join = StrokeJoin.Round,
            pathEffect = dashEffect(look),
        ),
    )
    for (index in attendanceMarkerIndices(points, xOf(1f) - xOf(0f), MIN_MARKER_SPACING.toPx())) {
        positions[index]?.let { drawAttendanceMarker(it, look, surface) }
    }
}

private fun DrawScope.dashEffect(look: AttendanceLineLook): PathEffect? =
    look.dash?.let { PathEffect.dashPathEffect(floatArrayOf(it.toPx(), look.dashGap.toPx())) }

private fun DrawScope.drawAttendanceMarker(center: Offset, look: AttendanceLineLook, surface: Color) {
    val ring = MARKER_RING.toPx()
    when (look.marker) {
        AttendanceMarker.SQUARE -> {
            val half = SQUARE_MARKER.toPx() / 2
            drawRect(surface, Offset(center.x - half - ring, center.y - half - ring), Size(2 * (half + ring), 2 * (half + ring)))
            drawRect(look.color, Offset(center.x - half, center.y - half), Size(2 * half, 2 * half))
        }
        AttendanceMarker.CIRCLE -> {
            val radius = CIRCLE_MARKER_RADIUS.toPx()
            drawCircle(surface, radius + ring, center)
            drawCircle(look.color, radius, center)
        }
        AttendanceMarker.DIAMOND -> {
            val reach = DIAMOND_MARKER_REACH.toPx()
            drawPath(diamond(center, reach + ring * DIAGONAL), surface)
            drawPath(diamond(center, reach), look.color)
        }
    }
}

private fun diamond(center: Offset, reach: Float): Path = Path().apply {
    moveTo(center.x, center.y - reach)
    lineTo(center.x + reach, center.y)
    lineTo(center.x, center.y + reach)
    lineTo(center.x - reach, center.y)
    close()
}

@Composable
internal fun AttendanceChartLegend(lines: List<AttendanceLineLook>) {
    val colors = attendanceChartColors()
    FlowRow(
        horizontalArrangement = Arrangement.spacedBy(Dimens.spaceLg),
        verticalArrangement = Arrangement.spacedBy(Dimens.spaceXs),
    ) {
        lines.forEach { look -> AttendanceLegendItem(look, colors.surface) }
    }
}

@Composable
private fun AttendanceLegendItem(look: AttendanceLineLook, surface: Color) {
    Row(
        verticalAlignment = Alignment.CenterVertically,
        horizontalArrangement = Arrangement.spacedBy(Dimens.spaceSm),
    ) {
        Canvas(modifier = Modifier.size(width = LEGEND_KEY_WIDTH, height = LEGEND_KEY_HEIGHT)) {
            val y = size.height / 2
            drawLine(
                look.color,
                Offset(0f, y),
                Offset(size.width, y),
                strokeWidth = LINE_WIDTH.toPx(),
                cap = if (look.dash != null) StrokeCap.Butt else StrokeCap.Round,
                pathEffect = dashEffect(look),
            )
            drawAttendanceMarker(Offset(size.width / 2, y), look, surface)
        }
        Text(look.label, style = MaterialTheme.typography.bodyMedium)
    }
}

private val MIN_PLOT_HEIGHT: Dp = 200.dp
private const val PLOT_HEIGHT_IN_LABELS = 6
private const val MAX_Y_INTERVALS = 4
private val LABEL_GAP: Dp = 8.dp
private val X_LABEL_GAP: Dp = 8.dp
private val MARKER_ROOM: Dp = 8.dp
private val GRID_WIDTH: Dp = 1.dp
private val LINE_WIDTH: Dp = 2.5.dp
private val DASH: Dp = 8.dp
private val DASH_GAP: Dp = 5.dp
private val CIRCLE_MARKER_RADIUS: Dp = 4.5.dp
private val SQUARE_MARKER: Dp = 8.5.dp
private val DIAMOND_MARKER_REACH: Dp = 5.5.dp
private val MARKER_RING: Dp = 2.dp
/** How much further a diamond's corner stands out than its side, so that the ring is as wide all round. */
private const val DIAGONAL = 1.414f
private val MIN_MARKER_SPACING: Dp = 14.dp
private val LEGEND_KEY_WIDTH: Dp = 36.dp
private val LEGEND_KEY_HEIGHT: Dp = 16.dp

internal data class AttendanceChartPoint(val x: Float, val value: Int?)

internal data class AttendanceAxisLabel(val x: Float, val text: String)

internal data class AttendanceChart(
    val midweek: List<AttendanceChartPoint>,
    val weekend: List<AttendanceChartPoint>,
    val xLabels: List<AttendanceAxisLabel>,
    val description: String,
) {
    val maxValue: Int get() = (midweek + weekend).maxOfOrNull { it.value ?: 0 } ?: 0
}

internal data class AttendanceAxis(val top: Int, val step: Int) {
    val ticks: List<Int> get() = (0..top step step).toList()
}

internal fun attendanceAxis(maxValue: Int, maxIntervals: Int = MAX_Y_INTERVALS): AttendanceAxis {
    val intervals = maxIntervals.coerceAtLeast(1)
    val highest = maxValue.coerceAtLeast(MIN_AXIS_TOP)
    val rough = highest.toDouble() / intervals
    var magnitude = 1
    while (magnitude * 10 <= rough) magnitude *= 10
    val step = listOfNotNull(
        magnitude,
        2 * magnitude,
        (5 * magnitude / 2).takeIf { magnitude >= 10 },
        5 * magnitude,
        10 * magnitude,
    ).first { it >= rough }
    val top = (highest + step - 1) / step * step
    return AttendanceAxis(top = top, step = step)
}

private const val MIN_AXIS_TOP = 4

internal val ATTENDANCE_LABEL_STEPS = listOf(1, 2, 3, 4, 6, 12)

internal fun attendanceLabelLeft(center: Float, width: Float, minX: Float, maxX: Float): Float =
    (center - width / 2).coerceAtMost(maxX - width).coerceAtLeast(minX)

internal fun attendanceLabelStep(
    centers: List<Float>,
    widths: List<Float>,
    gap: Float,
    minX: Float,
    maxX: Float,
): Int {
    if (centers.size <= 1) return 1
    for (step in ATTENDANCE_LABEL_STEPS) {
        var previousRight: Float? = null
        var fits = true
        for (index in centers.indices step step) {
            val left = attendanceLabelLeft(centers[index], widths[index], minX, maxX)
            if (previousRight != null && left < previousRight + gap) {
                fits = false
                break
            }
            previousRight = left + widths[index]
        }
        if (fits) return step
    }
    return centers.size
}

internal fun attendanceSeriesRuns(points: List<AttendanceChartPoint>): List<List<Int>> {
    val runs = mutableListOf<List<Int>>()
    var run = mutableListOf<Int>()
    points.forEachIndexed { index, point ->
        if (point.value == null) {
            if (run.isNotEmpty()) runs += run
            run = mutableListOf()
        } else {
            run += index
        }
    }
    if (run.isNotEmpty()) runs += run
    return runs
}

internal fun attendanceMinimumSpacing(points: List<AttendanceChartPoint>): Float =
    points.filter { it.value != null }.zipWithNext { a, b -> b.x - a.x }.minOrNull() ?: 1f

internal fun attendanceMarkerIndices(
    points: List<AttendanceChartPoint>,
    plotWidth: Float,
    minSpacing: Float,
): List<Int> {
    val runs = attendanceSeriesRuns(points)
    return if (attendanceMinimumSpacing(points) * plotWidth >= minSpacing) runs.flatten() else runs.map { it.last() }
}

internal fun monthlyAverageChart(year: AttendanceServiceYear, locale: Locale = Locale.getDefault()): AttendanceChart? {
    if (year.months.none { it.midweek.average != null || it.weekend.average != null }) return null
    val count = year.months.size
    fun x(index: Int) = (index + 0.5f) / count
    return AttendanceChart(
        midweek = year.months.mapIndexed { index, month -> AttendanceChartPoint(x(index), month.midweek.average) },
        weekend = year.months.mapIndexed { index, month -> AttendanceChartPoint(x(index), month.weekend.average) },
        xLabels = year.months.mapIndexed { index, month ->
            AttendanceAxisLabel(x(index), attendanceShortMonth(month.month, locale))
        },
        description = monthlyAverageDescription(year, locale),
    )
}

internal fun monthlyAverageDescription(year: AttendanceServiceYear, locale: Locale = Locale.getDefault()): String {
    val first = year.months.first()
    val last = year.months.last()
    return "Line graph of average attendance each month, " +
        "${attendanceMonthName(first.month, locale)} ${first.year} to ${attendanceMonthName(last.month, locale)} ${last.year}. " +
        averagesSummary("Midweek", year.months.mapNotNull { it.midweek.average }) + " " +
        averagesSummary("Weekend", year.months.mapNotNull { it.weekend.average }) +
        " The numbers are listed below."
}

internal fun averagesSummary(label: String, values: List<Int>): String = when (values.size) {
    0 -> "$label: no meetings counted."
    1 -> "$label: ${values.single()}."
    else -> "$label: lowest ${values.min()}, highest ${values.max()}."
}

internal fun attendanceWindowStart(today: LocalDate, months: Int): LocalDate =
    today.minusMonths(months.toLong()).plusDays(1)

internal fun recentAttendanceToday(recent: RecentAttendance): LocalDate? =
    runCatching { LocalDate.parse(recent.today) }.getOrNull()

internal fun recentAttendanceWindow(
    meetings: List<RecentAttendanceMeeting>,
    today: LocalDate,
    months: Int,
): List<RecentAttendanceMeeting> {
    val start = attendanceWindowStart(today, months)
    return meetings
        .filter { meeting ->
            val date = runCatching { LocalDate.parse(meeting.date) }.getOrNull()
            date != null && !date.isBefore(start) && !date.isAfter(today)
        }
        .sortedWith(compareBy(RecentAttendanceMeeting::date, RecentAttendanceMeeting::kind))
}

internal fun everyMeetingChart(
    meetings: List<RecentAttendanceMeeting>,
    today: LocalDate,
    months: Int,
    locale: Locale = Locale.getDefault(),
): AttendanceChart? {
    if (meetings.none { it.attendance != null }) return null
    val start = attendanceWindowStart(today, months)
    val span = ChronoUnit.DAYS.between(start, today).coerceAtLeast(1L).toFloat()
    fun x(date: LocalDate) = ChronoUnit.DAYS.between(start, date) / span
    fun series(kind: String) = meetings.filter { it.kind == kind }.map { meeting ->
        AttendanceChartPoint(x(LocalDate.parse(meeting.date)), meeting.attendance)
    }
    val labels = buildList {
        var month = YearMonth.from(start).let { if (start.dayOfMonth == 1) it else it.plusMonths(1) }
        while (!month.atDay(1).isAfter(today)) {
            add(AttendanceAxisLabel(x(month.atDay(1)), attendanceShortMonth(month.monthValue, locale)))
            month = month.plusMonths(1)
        }
    }
    val midweek = series("midweek")
    val weekend = series("weekend")
    val dates = DateTimeFormatter.ofPattern("d MMMM yyyy", locale)
    return AttendanceChart(
        midweek = midweek,
        weekend = weekend,
        xLabels = labels,
        description = "Line graph of attendance at each meeting, ${start.format(dates)} to ${today.format(dates)}. " +
            countsSummary("Midweek", midweek.mapNotNull { it.value }) + " " +
            countsSummary("Weekend", weekend.mapNotNull { it.value }) +
            " The meetings are listed below.",
    )
}

internal fun countsSummary(label: String, values: List<Int>): String = when (values.size) {
    0 -> "$label: no meetings counted."
    1 -> "$label: 1 meeting counted, ${values.single()}."
    else -> "$label: ${values.size} meetings counted, lowest ${values.min()}, highest ${values.max()}."
}

internal fun attendanceRecentRangeLabel(months: Int): String = "Last $months months"

internal data class RecentAttendanceMonthGroup(
    val month: YearMonth,
    val meetings: List<RecentAttendanceMeeting>,
)

internal fun recentAttendanceByMonth(meetings: List<RecentAttendanceMeeting>): List<RecentAttendanceMonthGroup> =
    meetings
        .sortedWith(compareByDescending(RecentAttendanceMeeting::date).thenBy(RecentAttendanceMeeting::kind))
        .groupBy { YearMonth.from(LocalDate.parse(it.date)) }
        .map { (month, inMonth) -> RecentAttendanceMonthGroup(month, inMonth) }

/** One line of the list; in a period with counts in person or online ([split]) every count is named. */
internal fun recentAttendanceRow(meeting: RecentAttendanceMeeting, split: Boolean = false): String {
    val count = when {
        meeting.attendance == null -> if (meeting.skipped) "Not held" else "Not recorded"
        !split -> meeting.attendance.toString()
        meeting.inPersonAttendance == null && meeting.onlineAttendance == null -> splitCount("Total", meeting.attendance)
        else -> splitCounts(meeting)
    }
    val visit = if (meeting.circuitVisit) " (circuit visit week)" else ""
    return "${friendlyDate(meeting.date)} · ${attendanceKindLabel(meeting.kind)} · $count$visit"
}

internal fun attendanceKindLabel(kind: String): String = if (kind == "weekend") "Weekend" else "Midweek"

internal fun attendanceSummaryLine(label: String, totals: AttendanceKindTotals): String {
    val average = totals.average
    if (totals.meetings == 0 || average == null) return "$label: —"
    return "$label: average $average · ${meetingCount(totals.meetings)} · ${totals.total} in all"
}

internal fun attendanceSummaryDescription(month: AttendanceSummaryMonth): String =
    "${fieldServicePeriodLabel(month.year, month.month)}. " +
        spokenTotals("Midweek", month.midweek) + " " + spokenTotals("Weekend", month.weekend)

private fun spokenTotals(label: String, totals: AttendanceKindTotals): String {
    val average = totals.average
    if (totals.meetings == 0 || average == null) return "$label: no meetings counted."
    return "$label: average $average, ${meetingCount(totals.meetings)}, ${totals.total} in all."
}

internal fun meetingCount(count: Int): String = if (count == 1) "1 meeting" else "$count meetings"

internal fun attendanceAverageLine(year: AttendanceServiceYear): String =
    "Average attendance each month: midweek ${year.midweekAverage ?: "—"}, weekend ${year.weekendAverage ?: "—"}"

internal fun attendanceAverageDescription(year: AttendanceServiceYear): String =
    "Average attendance each month: midweek ${year.midweekAverage ?: "none counted"}, " +
        "weekend ${year.weekendAverage ?: "none counted"}."

internal fun attendanceServiceYearMonths(serviceYear: Int, locale: Locale = Locale.getDefault()): String =
    "${attendanceMonthName(9, locale)} ${serviceYear - 1} – ${attendanceMonthName(8, locale)} $serviceYear"

internal fun attendanceServiceYearLabel(serviceYear: Int, locale: Locale = Locale.getDefault()): String =
    "$serviceYear (${attendanceServiceYearMonths(serviceYear, locale)})"

internal fun attendanceMonthName(month: Int, locale: Locale): String =
    Month.of(month).getDisplayName(DateTextStyle.FULL, locale)

internal data class AttendanceChartSelection(
    val x: Float,
    val label: String,
    val midweek: Int?,
    val weekend: Int?,
)

internal fun selectAttendancePoint(
    chart: AttendanceChart,
    fraction: Float,
): AttendanceChartSelection? {
    val monthlyAligned = chart.xLabels.isNotEmpty() &&
        chart.midweek.size == chart.xLabels.size &&
        chart.weekend.size == chart.xLabels.size
    if (monthlyAligned) {
        val index = chart.xLabels.indices.minByOrNull { abs(chart.xLabels[it].x - fraction) } ?: return null
        return AttendanceChartSelection(
            x = chart.xLabels[index].x,
            label = chart.xLabels[index].text,
            midweek = chart.midweek[index].value,
            weekend = chart.weekend[index].value,
        )
    }
    val recorded = (chart.midweek + chart.weekend).filter { it.value != null }
    val nearest = recorded.minByOrNull { abs(it.x - fraction) } ?: return null
    val eps = 1e-4f
    val midweekVal = chart.midweek.firstOrNull { it.value != null && abs(it.x - nearest.x) <= eps }?.value
    val weekendVal = chart.weekend.firstOrNull { it.value != null && abs(it.x - nearest.x) <= eps }?.value
    val label = chart.xLabels.lastOrNull { it.x <= nearest.x + eps }?.text
        ?: chart.xLabels.firstOrNull()?.text.orEmpty()
    return AttendanceChartSelection(
        x = nearest.x,
        label = label,
        midweek = midweekVal,
        weekend = weekendVal,
    )
}

internal fun attendanceShortMonth(month: Int, locale: Locale = Locale.getDefault()): String =
    Month.of(month).getDisplayName(DateTextStyle.SHORT, locale)

package za.org.congregationassistant.ui.screens

import androidx.compose.foundation.layout.Arrangement
import androidx.compose.foundation.layout.Column
import androidx.compose.foundation.layout.fillMaxWidth
import androidx.compose.foundation.layout.padding
import androidx.compose.foundation.lazy.LazyListScope
import androidx.compose.foundation.lazy.items
import androidx.compose.foundation.shape.RoundedCornerShape
import androidx.compose.material3.MaterialTheme
import androidx.compose.material3.Surface
import androidx.compose.material3.Text
import androidx.compose.runtime.Composable
import androidx.compose.runtime.getValue
import androidx.compose.runtime.mutableStateOf
import androidx.compose.runtime.remember
import androidx.compose.runtime.setValue
import androidx.compose.ui.Modifier
import androidx.compose.ui.graphics.luminance
import androidx.compose.ui.semantics.clearAndSetSemantics
import androidx.compose.ui.semantics.contentDescription
import androidx.compose.ui.semantics.heading
import androidx.compose.ui.semantics.semantics
import androidx.compose.ui.semantics.testTag as semanticsTestTag
import androidx.compose.ui.text.font.FontWeight
import androidx.compose.ui.unit.Dp
import androidx.compose.ui.unit.dp
import java.time.LocalDate
import java.time.format.DateTimeFormatter
import java.time.temporal.ChronoUnit
import java.util.Locale
import kotlin.math.abs
import za.org.congregationassistant.data.AttendanceKindTotals
import za.org.congregationassistant.data.AttendanceServiceYear
import za.org.congregationassistant.data.AttendanceSummaryMonth
import za.org.congregationassistant.data.RecentAttendanceMeeting
import za.org.congregationassistant.ui.components.AppCard
import za.org.congregationassistant.ui.components.SectionHeading
import za.org.congregationassistant.ui.theme.ChartInPersonDark
import za.org.congregationassistant.ui.theme.ChartInPersonLight
import za.org.congregationassistant.ui.theme.ChartOnlineDark
import za.org.congregationassistant.ui.theme.ChartOnlineLight
import za.org.congregationassistant.ui.theme.Dimens

/*
 * The attendance graphs of a period in which meetings were counted in person and online: one for Midweek and one for
 * Weekend, on the same scale, each with Total, In person and Online. A period without any such count (and any answer
 * from a plugin before 0.1.311) keeps the single graph of AttendanceGraph.kt.
 */

internal const val ATTENDANCE_SPLIT_AVERAGES_NOTE =
    "In person and Online are averages of only the meetings where that count was entered, " +
        "so they may not add up to the total."

/** One month or one meeting: null leaves a gap in that line. [heading] and [counts] are read out when it is chosen. */
internal data class AttendanceSplitPoint(
    val x: Float,
    val total: Int?,
    val inPerson: Int?,
    val online: Int?,
    val heading: String,
    val counts: String,
)

internal data class AttendanceSplitChart(
    /** "midweek" or "weekend". */
    val kind: String,
    val points: List<AttendanceSplitPoint>,
    val xLabels: List<AttendanceAxisLabel>,
    /** The highest total of either kind, so that both graphs have the same scale. */
    val maxValue: Int,
    val description: String,
) {
    val hasCounts: Boolean get() = points.any { it.total != null }

    /** The month or meeting nearest to a touch, counted or not. */
    fun nearest(fraction: Float): AttendanceSplitPoint? = points.minByOrNull { abs(it.x - fraction) }
}

private val ATTENDANCE_KINDS = listOf("midweek", "weekend")

private fun AttendanceSummaryMonth.totals(kind: String): AttendanceKindTotals = if (kind == "weekend") weekend else midweek

private fun AttendanceKindTotals.isSplit(): Boolean = inPerson != null || online != null

/** Midweek and Weekend of a service year, or nothing when no meeting in it was counted in person or online. */
internal fun monthlySplitCharts(
    year: AttendanceServiceYear,
    locale: Locale = Locale.getDefault(),
): List<AttendanceSplitChart> {
    val single = monthlyAverageChart(year, locale) ?: return emptyList()
    if (year.months.none { it.midweek.isSplit() || it.weekend.isSplit() }) return emptyList()
    val first = year.months.first()
    val last = year.months.last()
    val period = "${attendanceMonthName(first.month, locale)} ${first.year} to ${attendanceMonthName(last.month, locale)} ${last.year}"
    val charts = ATTENDANCE_KINDS.map { kind ->
        val points = year.months.mapIndexed { index, month ->
            val totals = month.totals(kind)
            AttendanceSplitPoint(
                x = single.xLabels[index].x,
                total = totals.average,
                inPerson = totals.inPerson?.average,
                online = totals.online?.average,
                heading = fieldServicePeriodLabel(month.year, month.month),
                counts = splitAverages(totals),
            )
        }
        AttendanceSplitChart(
            kind = kind,
            points = points,
            xLabels = single.xLabels,
            maxValue = 0,
            description = "Line graph of average $kind attendance each month, $period. " +
                splitSummary(points, ::averagesSummary) + " The numbers are listed below.",
        )
    }
    // An average of only some of a month's meetings can be higher than the average of them all.
    return onOneScale(charts)
}

/** Midweek and Weekend of the shown months, or nothing when no meeting in them was counted in person or online. */
internal fun everyMeetingSplitCharts(
    meetings: List<RecentAttendanceMeeting>,
    today: LocalDate,
    months: Int,
    locale: Locale = Locale.getDefault(),
): List<AttendanceSplitChart> {
    val single = everyMeetingChart(meetings, today, months, locale) ?: return emptyList()
    if (meetings.none { it.inPersonAttendance != null || it.onlineAttendance != null }) return emptyList()
    val start = attendanceWindowStart(today, months)
    val span = ChronoUnit.DAYS.between(start, today).coerceAtLeast(1L).toFloat()
    val dates = DateTimeFormatter.ofPattern("d MMMM yyyy", locale)
    val charts = ATTENDANCE_KINDS.map { kind ->
        val points = meetings.filter { it.kind == kind }.map { meeting ->
            AttendanceSplitPoint(
                x = ChronoUnit.DAYS.between(start, LocalDate.parse(meeting.date)) / span,
                total = meeting.attendance,
                inPerson = meeting.inPersonAttendance,
                online = meeting.onlineAttendance,
                heading = friendlyDate(meeting.date) + if (meeting.circuitVisit) " (circuit visit week)" else "",
                counts = when {
                    meeting.attendance != null -> splitCounts(meeting)
                    meeting.skipped -> "Not held"
                    else -> "Not recorded"
                },
            )
        }
        AttendanceSplitChart(
            kind = kind,
            points = points,
            xLabels = single.xLabels,
            maxValue = 0,
            description = "Line graph of attendance at every $kind meeting, ${start.format(dates)} to ${today.format(dates)}. " +
                splitSummary(points, ::countsSummary) + " The meetings are listed below.",
        )
    }
    return onOneScale(charts)
}

private fun onOneScale(charts: List<AttendanceSplitChart>): List<AttendanceSplitChart> {
    val highest = charts.flatMap { it.points }.maxOf { maxOf(it.total ?: 0, it.inPerson ?: 0, it.online ?: 0) }
    return charts.map { it.copy(maxValue = highest) }
}

private fun splitSummary(points: List<AttendanceSplitPoint>, summary: (String, List<Int>) -> String): String = listOf(
    summary("Total", points.mapNotNull { it.total }),
    summary("In person", points.mapNotNull { it.inPerson }),
    summary("Online", points.mapNotNull { it.online }),
).joinToString(" ")

/** "In person 90 · Online 11 · Total 101": a count nobody entered is said to be missing, never 0. */
internal fun splitCounts(meeting: RecentAttendanceMeeting): String = listOf(
    splitCount("In person", meeting.inPersonAttendance),
    splitCount("Online", meeting.onlineAttendance),
    splitCount("Total", meeting.attendance),
).joinToString(" · ")

/** The spaces do not break, so that the name and its number stay on one line. */
internal fun splitCount(label: String, count: Int?): String =
    if (count == null) "$label not entered" else "$label $count".replace(' ', '\u00a0')

private fun splitAverages(totals: AttendanceKindTotals): String {
    if (totals.average == null) return "No meetings counted"
    fun line(label: String, counted: AttendanceKindTotals?) =
        if (counted?.average == null) "$label: not entered" else "$label: average ${counted.average} · ${meetingCount(counted.meetings)}"
    return listOf(line("In person", totals.inPerson), line("Online", totals.online), line("Total", totals)).joinToString("\n")
}

/** The months with an average in person or online, each with a line for the kinds of meeting that have one. */
internal fun attendanceSplitAverages(year: AttendanceServiceYear): List<Pair<String, List<String>>> =
    year.months.filter { it.midweek.isSplit() || it.weekend.isSplit() }.map { month ->
        fieldServicePeriodLabel(month.year, month.month) to ATTENDANCE_KINDS.filter { month.totals(it).isSplit() }.map { kind ->
            val totals = month.totals(kind)
            "${attendanceKindLabel(kind)}: " + splitCount("in person", totals.inPerson?.average) + " · " +
                splitCount("online", totals.online?.average)
        }
    }

internal fun LazyListScope.attendanceSplitChartItems(
    key: String,
    title: String,
    charts: List<AttendanceSplitChart>,
    period: String,
) {
    item(key = "$key-split-heading") { SectionHeading(title) }
    items(charts, key = { "$key-split-${it.kind}" }) { chart -> AttendanceSplitChartCard(chart, period) }
}

@Composable
private fun attendanceSplitLooks(): List<AttendanceLineLook> {
    val scheme = MaterialTheme.colorScheme
    val dark = scheme.surface.luminance() < 0.5f
    return listOf(
        AttendanceLineLook("Total", scheme.onSurface, AttendanceMarker.CIRCLE),
        AttendanceLineLook(
            "In person", if (dark) ChartInPersonDark else ChartInPersonLight, AttendanceMarker.SQUARE, IN_PERSON_DASH, IN_PERSON_GAP,
        ),
        AttendanceLineLook(
            "Online", if (dark) ChartOnlineDark else ChartOnlineLight, AttendanceMarker.DIAMOND, ONLINE_DASH, ONLINE_GAP,
        ),
    )
}

@Composable
private fun AttendanceSplitChartCard(chart: AttendanceSplitChart, period: String) {
    var selected by remember(chart) { mutableStateOf<AttendanceSplitPoint?>(null) }
    val looks = attendanceSplitLooks()
    val plot = remember(chart, looks) {
        val lines = listOf<(AttendanceSplitPoint) -> Int?>({ it.total }, { it.inPerson }, { it.online })
        AttendancePlot(
            lines = lines.mapIndexed { index, value -> chart.points.map { AttendanceChartPoint(it.x, value(it)) } to looks[index] },
            xLabels = chart.xLabels,
            maxValue = chart.maxValue,
        )
    }
    AppCard {
        Text(
            attendanceKindLabel(chart.kind),
            style = MaterialTheme.typography.titleMedium,
            modifier = Modifier.semantics { heading() },
        )
        if (!chart.hasCounts) {
            Text("No ${chart.kind} meetings were counted in $period.", style = MaterialTheme.typography.bodyLarge)
            return@AppCard
        }
        Column(
            modifier = Modifier
                .fillMaxWidth()
                .clearAndSetSemantics {
                    contentDescription = chart.description
                    semanticsTestTag = ATTENDANCE_GRAPH_CHART_TAG
                },
            verticalArrangement = Arrangement.spacedBy(Dimens.spaceMd),
        ) {
            AttendanceLineChart(plot = plot, selectedX = selected?.x, onTap = { selected = chart.nearest(it) })
            AttendanceChartLegend(looks)
        }
        selected?.let { point ->
            Surface(
                shape = RoundedCornerShape(12.dp),
                color = MaterialTheme.colorScheme.surfaceContainerHigh,
                modifier = Modifier.fillMaxWidth(),
            ) {
                Column(modifier = Modifier.padding(horizontal = 12.dp, vertical = 8.dp)) {
                    Text(point.heading, style = MaterialTheme.typography.labelLarge, fontWeight = FontWeight.Bold)
                    Text(point.counts, style = MaterialTheme.typography.bodyMedium)
                }
            }
        }
    }
}

/** Beside the S-88, which has only totals. */
@Composable
internal fun AttendanceSplitAveragesCard(year: AttendanceServiceYear) {
    AppCard {
        attendanceSplitAverages(year).forEach { (month, lines) ->
            Column(modifier = Modifier.semantics(mergeDescendants = true) {}) {
                Text(month, style = MaterialTheme.typography.titleSmall)
                lines.forEach { Text(it, style = MaterialTheme.typography.bodyLarge) }
            }
        }
    }
}

private val IN_PERSON_DASH: Dp = 7.dp
private val IN_PERSON_GAP: Dp = 4.dp
private val ONLINE_DASH: Dp = 2.dp
private val ONLINE_GAP: Dp = 4.dp

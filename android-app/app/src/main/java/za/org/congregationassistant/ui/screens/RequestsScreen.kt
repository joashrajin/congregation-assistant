package za.org.congregationassistant.ui.screens

import android.text.format.DateFormat
import androidx.compose.foundation.layout.Arrangement
import androidx.compose.foundation.layout.FlowRow
import androidx.compose.foundation.layout.PaddingValues
import androidx.compose.foundation.layout.fillMaxSize
import androidx.compose.foundation.layout.fillMaxWidth
import androidx.compose.foundation.layout.heightIn
import androidx.compose.foundation.lazy.LazyColumn
import androidx.compose.foundation.lazy.LazyListScope
import androidx.compose.foundation.lazy.items
import androidx.compose.material3.Button
import androidx.compose.material3.MaterialTheme
import androidx.compose.material3.OutlinedButton
import androidx.compose.material3.Text
import za.org.congregationassistant.ui.components.AppPullToRefreshBox
import androidx.compose.runtime.Composable
import androidx.compose.runtime.LaunchedEffect
import androidx.compose.runtime.getValue
import androidx.compose.runtime.mutableStateOf
import androidx.compose.runtime.saveable.rememberSaveable
import androidx.compose.runtime.setValue
import androidx.compose.ui.Modifier
import androidx.compose.ui.platform.LocalContext
import androidx.compose.ui.platform.testTag
import androidx.compose.ui.semantics.contentDescription
import androidx.compose.ui.semantics.heading
import androidx.compose.ui.semantics.semantics
import androidx.compose.ui.text.font.FontWeight
import java.time.LocalDate
import java.time.OffsetDateTime
import java.time.ZoneId
import java.time.format.DateTimeFormatter
import java.time.format.DateTimeParseException
import java.time.temporal.ChronoUnit
import java.util.Locale
import za.org.congregationassistant.data.HandledNotice
import za.org.congregationassistant.data.PublisherNotice
import za.org.congregationassistant.data.PublisherRequests
import za.org.congregationassistant.data.ScheduleTerminology
import za.org.congregationassistant.ui.AuxiliaryApplicationsUiState
import za.org.congregationassistant.ui.canDecide
import za.org.congregationassistant.ui.components.AppCard
import za.org.congregationassistant.ui.components.InsetPanel
import za.org.congregationassistant.ui.components.SectionHeading
import za.org.congregationassistant.ui.theme.Dimens

internal const val REQUESTS_LIST_TAG = "requests-list"
internal const val REQUESTS_SUMMARY_TAG = "requests-summary"
internal const val REQUESTS_HANDLED_HEADING_TAG = "requests-handled-heading"
internal const val REQUESTS_NOT_LOADED_MESSAGE = "The requests could not be loaded."
internal fun requestCardTag(id: String) = "request:$id"
internal fun requestShowInScheduleTag(id: String) = "request-show:$id"
internal fun requestHandledTag(id: String) = "request-handled:$id"
internal fun handledRequestTag(id: String) = "request-done:$id"

/** The kinds of part in the order the schedule shows them. */
private val REQUEST_KINDS = listOf("midweek", "support", "service", FIELD_SERVICE_NOTICE_KIND, "public_talk")

/** Notices WordPress keeps in the handled list when it doesn't say: Assignment_Notices::HANDLED_HISTORY_DAYS. */
internal const val DEFAULT_HANDLED_DAYS = 14

/**
 * One week of open requests: its heading and the requests in it, soonest first. [key] is
 * unique among the weeks, as the list needs: every past week shares the one "Earlier" group.
 */
internal data class RequestWeek(val key: String, val heading: String, val notices: List<PublisherNotice>)

/** How many open requests there are of each kind this phone's account schedules. */
internal fun requestCountsByKind(open: List<PublisherNotice>, kinds: List<String>?): List<Pair<String, Int>> {
    val counts = open.groupingBy(PublisherNotice::kind).eachCount()
    val shown = kinds?.toSet() ?: counts.keys
    return REQUEST_KINDS.filter { it in shown || (counts[it] ?: 0) > 0 }.map { it to (counts[it] ?: 0) }
}

/**
 * Open requests by the week (Monday to Sunday) of their part: "This week", "Next week",
 * then "Week of 8 December", counted from the congregation's [today]. Parts in any past week
 * share one "Earlier" group first: WordPress sends only parts from today on, but a copy saved
 * on the phone for a while can still hold older ones. A part whose date can't be read goes
 * last, under "Later".
 */
internal fun requestWeeks(open: List<PublisherNotice>, today: LocalDate, locale: Locale = Locale.getDefault()): List<RequestWeek> {
    val thisWeek = scheduleWeekStart(today)
    val format = DateTimeFormatter.ofPattern("d MMMM", locale)
    return open
        .map { notice -> notice to parseScheduleDateOrNull(notice.date) }
        .sortedWith(compareBy({ it.second == null }, { it.second }))
        .groupBy { (_, date) ->
            val week = date?.let(::scheduleWeekStart)
            when {
                week == null -> null
                week.isBefore(thisWeek) -> EARLIER_WEEK
                else -> week
            }
        }
        .map { (week, entries) ->
            val (key, heading) = when (week) {
                null -> "later" to "Later"
                EARLIER_WEEK -> "earlier" to "Earlier"
                thisWeek -> week.toString() to "This week"
                thisWeek.plusWeeks(1) -> week.toString() to "Next week"
                else -> week.toString() to "Week of ${week.format(format)}"
            }
            RequestWeek(key = key, heading = heading, notices = entries.map { it.first })
        }
}

/** Stands for every week before this one, which share one group. */
private val EARLIER_WEEK: LocalDate = LocalDate.MIN

/** "Sent Tue 18 Nov, 09:00", in the phone's time zone and clock style; null when unknown. */
internal fun requestTimeLabel(
    iso: String?,
    zone: ZoneId,
    is24Hour: Boolean,
    locale: Locale = Locale.getDefault(),
): String? {
    val time = iso?.let {
        try {
            OffsetDateTime.parse(it).atZoneSameInstant(zone)
        } catch (_: DateTimeParseException) {
            null
        }
    } ?: return null
    val pattern = if (is24Hour) "EEE d MMM, HH:mm" else "EEE d MMM, h:mm a"
    return time.format(DateTimeFormatter.ofPattern(pattern, locale))
}

/** The part as a notice names it, or its kind when the part has no title. */
internal fun requestPartLabel(part: String, role: String, kind: String, terminology: ScheduleTerminology): String =
    listOf(part, role).filter(String::isNotBlank).joinToString(" · ").ifBlank { publisherNoticeKindLabel(kind, terminology) }

/** "In 3 days" for a part still to come, counted from the congregation's [today]. */
internal fun requestDueLabel(date: String, today: LocalDate): String? {
    val day = parseScheduleDateOrNull(date) ?: return null
    return when (val days = ChronoUnit.DAYS.between(today, day)) {
        0L -> "Today"
        1L -> "Tomorrow"
        in 2L..Long.MAX_VALUE -> "In $days days"
        else -> null
    }
}

/**
 * More > Requests: a small dashboard of the parts publishers said in the app they can't do,
 * for the kinds of part this phone's account schedules. Counts by kind and by week, each
 * open request with who, which part, the part's own day beside its name, and why, a way to the part in the schedule, and
 * those marked handled lately. Nobody was unassigned by a request, as WordPress says.
 *
 * On the Coordinator's, the Secretary's or the Service Overseer's phone the auxiliary pioneer
 * applications come first ([applications]): those waiting, each with Approve and Not approved
 * behind a question, and those answered lately. Such a phone whose account schedules no part
 * shows only them ([showNotices] false).
 */
@Composable
internal fun RequestsScreen(
    /** The open requests, as the schedule carries them; null until they load, and when WordPress could not read them. */
    open: List<PublisherNotice>?,
    /** The handled list and the kinds this account schedules; null until it loads. */
    requests: PublisherRequests?,
    /** An older plugin sends no handled list. */
    historyUnavailable: Boolean,
    terminology: ScheduleTerminology,
    /** The congregation's date. */
    today: LocalDate,
    loading: Boolean,
    saving: Boolean,
    onRefresh: () -> Unit,
    onMarkHandled: (String) -> Unit,
    /** Opens the schedule on the part's week, at the part; null when this phone has no schedule. */
    onShowInSchedule: ((PublisherNotice) -> Unit)?,
    /** Opens Change overseer on a field service meeting's date; null when this phone does not arrange them. */
    onChangeOverseer: ((PublisherNotice) -> Unit)? = null,
    zone: ZoneId = ZoneId.systemDefault(),
    /** The auxiliary pioneer applications this phone's account answers; null on a phone that answers none. */
    applications: AuxiliaryApplicationsUiState? = null,
    /** Approve (true) or answer "Not approved" (false), once the question was confirmed. */
    onDecideApplication: (id: String, approve: Boolean) -> Unit = { _, _ -> },
    /** Whether the publishers' notices show: false when this phone's account schedules no kind of part. */
    showNotices: Boolean = true,
) {
    val is24Hour = DateFormat.is24HourFormat(LocalContext.current)
    val notices = open.orEmpty()
    val handledDays = requests?.handledDays ?: DEFAULT_HANDLED_DAYS
    // The answer being asked about, as "approve:<id>" or "decline:<id>"; kept across a rotation.
    var asking by rememberSaveable { mutableStateOf<String?>(null) }
    asking?.let { question ->
        val approve = question.startsWith("approve:")
        // One's own application is another approver's to answer: it is never asked about.
        val application = applications?.applications?.open?.firstOrNull { it.id == question.substringAfter(':') && !it.own }
        if (application == null) {
            // Answered or withdrawn meanwhile: nothing to ask.
            LaunchedEffect(question) { asking = null }
        } else {
            AuxiliaryDecisionDialog(
                application = application,
                approve = approve,
                today = today,
                // The lists are read again on a return to the app: the answer waits for them.
                canDecide = applications?.canDecide == true,
                onConfirm = {
                    asking = null
                    onDecideApplication(application.id, approve)
                },
                onDismiss = { asking = null },
            )
        }
    }
    val refreshing = loading || applications?.loading == true
    AppPullToRefreshBox(
        isRefreshing = refreshing,
        onRefresh = { if (!refreshing) onRefresh() },
        modifier = Modifier.fillMaxSize(),
    ) {
        LazyColumn(
            modifier = Modifier
                .fillMaxSize()
                .testTag(REQUESTS_LIST_TAG),
            contentPadding = PaddingValues(horizontal = Dimens.screenPadding, vertical = Dimens.screenPaddingVertical),
            verticalArrangement = Arrangement.spacedBy(Dimens.listSpacing),
        ) {
            applications?.let { state ->
                auxiliaryApplicationItems(
                    state = state,
                    zone = zone,
                    is24Hour = is24Hour,
                    onAsk = { id, approve -> asking = (if (approve) "approve:" else "decline:") + id },
                )
            }
            if (!showNotices) return@LazyColumn
            item(key = "summary") {
                RequestsSummaryCard(
                    open = open,
                    requests = requests,
                    terminology = terminology,
                    today = today,
                    handledDays = handledDays,
                    loading = loading,
                    onRefresh = onRefresh,
                )
            }
            if (open != null && notices.isNotEmpty()) {
                item(key = "explanation") {
                    Text(
                        "They can’t do these parts. Nobody was unassigned: give each part to someone else, " +
                            "then mark the request handled. A request is hidden while someone else has the part.",
                        style = MaterialTheme.typography.bodyMedium,
                    )
                }
            }
            requestWeeks(notices, today).forEach { week ->
                item(key = "week:${week.key}") {
                    SectionHeading("${week.heading} (${week.notices.size})")
                }
                items(week.notices, key = { "open:${it.id}" }) { notice ->
                    OpenRequestCard(
                        notice = notice,
                        terminology = terminology,
                        today = today,
                        sentLabel = requestTimeLabel(notice.sentAt, zone, is24Hour),
                        saving = saving,
                        onMarkHandled = { onMarkHandled(notice.id) },
                        onShowInSchedule = onShowInSchedule?.takeUnless { notice.forFieldServiceMeeting }?.let { show -> { show(notice) } },
                        onChangeOverseer = onChangeOverseer?.takeIf { notice.forFieldServiceMeeting }?.let { change -> { change(notice) } },
                    )
                }
            }
            handledItems(
                requests = requests,
                historyUnavailable = historyUnavailable,
                loading = loading,
                handledDays = handledDays,
                terminology = terminology,
                zone = zone,
                is24Hour = is24Hour,
            )
        }
    }
}

@Composable
private fun RequestsSummaryCard(
    open: List<PublisherNotice>?,
    requests: PublisherRequests?,
    terminology: ScheduleTerminology,
    today: LocalDate,
    handledDays: Int,
    loading: Boolean,
    onRefresh: () -> Unit,
) {
    AppCard(modifier = Modifier.testTag(REQUESTS_SUMMARY_TAG)) {
        Text(
            "Requests from publishers",
            style = MaterialTheme.typography.titleMedium,
            modifier = Modifier.semantics { heading() },
        )
        if (open == null) {
            Text(
                if (loading) "Loading requests…" else REQUESTS_NOT_LOADED_MESSAGE,
                style = MaterialTheme.typography.bodyLarge,
            )
            if (!loading) {
                OutlinedButton(
                    onClick = onRefresh,
                    modifier = Modifier
                        .fillMaxWidth()
                        .heightIn(min = Dimens.buttonHeight),
                ) { Text("Try again") }
            }
            return@AppCard
        }
        val count = open.size
        Text(
            if (count == 0) "No open requests" else "$count open",
            style = MaterialTheme.typography.headlineSmall,
            fontWeight = FontWeight.SemiBold,
            color = if (count == 0) MaterialTheme.colorScheme.onSurface else MaterialTheme.colorScheme.primary,
        )
        if (count == 0) {
            Text(
                "When a publisher says in the app that they can’t do a part you schedule, it shows here and at the top of the schedule.",
                style = MaterialTheme.typography.bodyMedium,
            )
        }
        val byKind = requestCountsByKind(open, requests?.kinds)
        if (byKind.isNotEmpty()) {
            InsetPanel(verticalArrangement = Arrangement.spacedBy(Dimens.spaceXs)) {
                Text("By kind of part", style = MaterialTheme.typography.labelLarge)
                byKind.forEach { (kind, kindCount) ->
                    Text(
                        "${publisherNoticeKindLabel(kind, terminology)}: $kindCount",
                        style = MaterialTheme.typography.bodyMedium,
                    )
                }
            }
        }
        val weeks = requestWeeks(open, today)
        if (weeks.isNotEmpty()) {
            InsetPanel(verticalArrangement = Arrangement.spacedBy(Dimens.spaceXs)) {
                Text("By week", style = MaterialTheme.typography.labelLarge)
                weeks.forEach { week ->
                    Text("${week.heading}: ${week.notices.size}", style = MaterialTheme.typography.bodyMedium)
                }
            }
        }
        requests?.let {
            Text(
                "Handled in the last $handledDays days: ${it.handled.size}",
                style = MaterialTheme.typography.bodyMedium,
            )
        }
    }
}

@Composable
private fun OpenRequestCard(
    notice: PublisherNotice,
    terminology: ScheduleTerminology,
    today: LocalDate,
    sentLabel: String?,
    saving: Boolean,
    onMarkHandled: () -> Unit,
    onShowInSchedule: (() -> Unit)?,
    onChangeOverseer: (() -> Unit)?,
) {
    val part = requestPartLabel(notice.part, notice.role, notice.kind, terminology)
    val assignmentDate = friendlyDate(notice.date)
    AppCard(
        modifier = Modifier.testTag(requestCardTag(notice.id)),
        verticalArrangement = Arrangement.spacedBy(Dimens.spaceXs),
    ) {
        RequestPartAndDate(part = part, date = assignmentDate)
        requestDueLabel(notice.date, today)?.let { due ->
            Text(due, style = MaterialTheme.typography.bodyMedium, color = MaterialTheme.colorScheme.onSurfaceVariant)
        }
        Text(publisherNoticeKindLabel(notice.kind, terminology), style = MaterialTheme.typography.bodyMedium)
        Text("${notice.participantName} can’t do it", style = MaterialTheme.typography.bodyLarge, fontWeight = FontWeight.SemiBold)
        Text(
            if (notice.reason.isBlank()) "No reason given" else "Reason: “${notice.reason}”",
            style = MaterialTheme.typography.bodyMedium,
            color = if (notice.reason.isBlank()) MaterialTheme.colorScheme.onSurfaceVariant else MaterialTheme.colorScheme.onSurface,
        )
        sentLabel?.let {
            Text(
                "Sent $it",
                style = MaterialTheme.typography.bodySmall,
                color = MaterialTheme.colorScheme.onSurfaceVariant,
            )
        }
        FlowRow(
            modifier = Modifier.fillMaxWidth(),
            horizontalArrangement = Arrangement.spacedBy(Dimens.spaceSm),
            verticalArrangement = Arrangement.spacedBy(Dimens.spaceXs),
        ) {
            onShowInSchedule?.let { show ->
                OutlinedButton(
                    onClick = show,
                    modifier = Modifier
                        .heightIn(min = Dimens.minTouchTarget)
                        .semantics { contentDescription = "Show in schedule: $part, ${notice.participantName}" }
                        .testTag(requestShowInScheduleTag(notice.id)),
                ) { Text("Show in schedule") }
            }
            onChangeOverseer?.let { change ->
                OutlinedButton(
                    onClick = change,
                    modifier = Modifier
                        .heightIn(min = Dimens.minTouchTarget)
                        .semantics { contentDescription = "$CHANGE_OVERSEER_LABEL: $part, ${notice.participantName}" }
                        .testTag(requestChangeOverseerTag(notice.id)),
                ) { Text(CHANGE_OVERSEER_LABEL) }
            }
            Button(
                onClick = onMarkHandled,
                enabled = !saving,
                modifier = Modifier
                    .heightIn(min = Dimens.minTouchTarget)
                    .semantics { contentDescription = "Mark handled: $part, ${notice.participantName}" }
                    .testTag(requestHandledTag(notice.id)),
            ) { Text("Mark handled") }
        }
    }
}

private fun LazyListScope.handledItems(
    requests: PublisherRequests?,
    historyUnavailable: Boolean,
    loading: Boolean,
    handledDays: Int,
    terminology: ScheduleTerminology,
    zone: ZoneId,
    is24Hour: Boolean,
) {
    item(key = "handled-heading") {
        SectionHeading(
            "Handled in the last $handledDays days",
            modifier = Modifier.testTag(REQUESTS_HANDLED_HEADING_TAG),
        )
    }
    val handled = requests?.handled
    when {
        historyUnavailable -> item(key = "handled-unavailable") {
            Text(
                "Ask an administrator to update the WordPress plugin to see the requests handled lately.",
                style = MaterialTheme.typography.bodyLarge,
            )
        }
        handled == null -> item(key = "handled-loading") {
            Text(
                if (loading) "Loading…" else "The handled requests aren’t loaded yet. Pull down to try again.",
                style = MaterialTheme.typography.bodyLarge,
            )
        }
        handled.isEmpty() -> item(key = "handled-none") {
            Text("None in the last $handledDays days.", style = MaterialTheme.typography.bodyLarge)
        }
        else -> items(handled, key = { "handled:${it.id}" }) { notice ->
            HandledRequestCard(notice, terminology, requestTimeLabel(notice.handledAt, zone, is24Hour))
        }
    }
}

@Composable
private fun HandledRequestCard(notice: HandledNotice, terminology: ScheduleTerminology, handledLabel: String?) {
    AppCard(
        modifier = Modifier.testTag(handledRequestTag(notice.id)),
        verticalArrangement = Arrangement.spacedBy(Dimens.spaceXs),
    ) {
        val part = requestPartLabel(notice.part, notice.role, notice.kind, terminology)
        RequestPartAndDate(part = part, date = friendlyDate(notice.date), prominent = false)
        Text(notice.participantName, style = MaterialTheme.typography.bodyLarge)
        Text(
            listOfNotNull(
                "Handled",
                notice.handledByName?.let { "by $it" },
                handledLabel,
            ).joinToString(" "),
            style = MaterialTheme.typography.bodyMedium,
            color = MaterialTheme.colorScheme.onSurfaceVariant,
        )
    }
}

/**
 * The part and the day it falls on, side by side when they fit and one under the other when
 * they don't. The day is the assignment's own date (the full weekday and date), not when the
 * request was sent.
 */
@Composable
private fun RequestPartAndDate(part: String, date: String, prominent: Boolean = true) {
    val title = if (prominent) MaterialTheme.typography.titleMedium else MaterialTheme.typography.titleSmall
    FlowRow(
        modifier = Modifier.fillMaxWidth(),
        horizontalArrangement = Arrangement.spacedBy(Dimens.spaceMd),
        verticalArrangement = Arrangement.spacedBy(Dimens.spaceXs),
    ) {
        Text(part, style = title, modifier = Modifier.semantics { heading() })
        Text(
            date,
            style = title,
            fontWeight = FontWeight.SemiBold,
            color = MaterialTheme.colorScheme.primary,
        )
    }
}

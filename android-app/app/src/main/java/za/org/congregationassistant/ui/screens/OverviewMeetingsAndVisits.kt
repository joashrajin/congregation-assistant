package za.org.congregationassistant.ui.screens

import androidx.compose.material3.MaterialTheme
import androidx.compose.material3.Text
import androidx.compose.runtime.Composable
import androidx.compose.ui.platform.LocalUriHandler
import androidx.compose.ui.text.LinkAnnotation
import androidx.compose.ui.text.SpanStyle
import androidx.compose.ui.text.TextLinkStyles
import androidx.compose.ui.text.buildAnnotatedString
import androidx.compose.ui.text.style.TextDecoration
import androidx.compose.ui.text.withLink
import java.time.LocalDate
import za.org.congregationassistant.data.FIELD_SERVICE_MEETINGS_OVERVIEW_DAYS
import za.org.congregationassistant.data.GROUP_VISITS_OVERVIEW_DAYS
import za.org.congregationassistant.data.GroupVisitReminder
import za.org.congregationassistant.data.MAX_OWN_FIELD_SERVICE_MEETINGS
import za.org.congregationassistant.data.MAX_OWN_GROUP_VISITS
import za.org.congregationassistant.data.MAX_OWN_SHEPHERDING_VISITS
import za.org.congregationassistant.data.OwnAssignments
import za.org.congregationassistant.data.FieldServiceMeetingType
import za.org.congregationassistant.data.OwnFieldServiceMeeting
import za.org.congregationassistant.data.OwnGroupVisit
import za.org.congregationassistant.data.OwnShepherdingVisit
import za.org.congregationassistant.data.PublicSpecialEvent
import za.org.congregationassistant.data.MAX_OWN_SPECIAL_EVENTS
import za.org.congregationassistant.data.SPECIAL_EVENTS_OVERVIEW_DAYS
import za.org.congregationassistant.data.ShepherdingStatus

internal const val OVERVIEW_FIELD_SERVICE_MEETING_TAG = "overview-field-service-meeting"
internal const val OVERVIEW_GROUP_VISIT_TAG = "overview-group-visit"
internal const val OVERVIEW_SHEPHERDING_VISIT_TAG = "overview-shepherding-visit"
internal const val OVERVIEW_SPECIAL_EVENT_TAG = "overview-special-event"

/**
 * The publisher's own group's meetings for field service the Overview shows: from [today]
 * for two weeks, cancelled ones too, soonest first. A saved copy can be days old, so the
 * dates are counted from the congregation's date now, not the day it was loaded.
 */
internal fun overviewFieldServiceMeetings(assignments: OwnAssignments?, today: LocalDate?): List<OwnFieldServiceMeeting> {
    today ?: return emptyList()
    val last = today.plusDays(FIELD_SERVICE_MEETINGS_OVERVIEW_DAYS - 1)
    return assignments?.fieldServiceMeetings.orEmpty()
        .mapNotNull { meeting -> parseScheduleDateOrNull(meeting.date)?.let { meeting to it } }
        .filter { (_, date) -> !date.isBefore(today) && !date.isAfter(last) }
        .sortedWith(compareBy({ it.second }, { it.first.startTime }))
        .map { it.first }
        .take(MAX_OWN_FIELD_SERVICE_MEETINGS)
}

/** The shepherding calls this brother goes on from [today], planned or postponed, soonest first. */
internal fun overviewShepherdingVisits(assignments: OwnAssignments?, today: LocalDate?): List<OwnShepherdingVisit> {
    today ?: return emptyList()
    return assignments?.shepherdingVisits.orEmpty()
        .filter { it.status == ShepherdingStatus.PLANNED || it.status == ShepherdingStatus.POSTPONED }
        .mapNotNull { visit ->
            if (visit.visitDate == null) {
                visit to null
            } else {
                parseScheduleDateOrNull(visit.visitDate)?.takeUnless { it.isBefore(today) }?.let { visit to it }
            }
        }
        .sortedWith(compareBy<Pair<OwnShepherdingVisit, LocalDate?>> { it.second != null }.thenBy { it.second })
        .map { it.first }
        .take(MAX_OWN_SHEPHERDING_VISITS)
}

/** Upcoming Service Overseer group visits for this publisher's Overview, soonest first. */
internal fun overviewGroupVisits(assignments: OwnAssignments?, today: LocalDate?): List<OwnGroupVisit> {
    today ?: return emptyList()
    val horizon = today.plusDays(GROUP_VISITS_OVERVIEW_DAYS)
    return assignments?.groupVisits.orEmpty()
        .filter { it.status == ShepherdingStatus.PLANNED || it.status == ShepherdingStatus.POSTPONED }
        .mapNotNull { visit ->
            val start = parseScheduleDateOrNull(visit.startDate) ?: return@mapNotNull null
            val end = parseScheduleDateOrNull(visit.endDate) ?: return@mapNotNull null
            Triple(visit, start, end)
        }
        .filter { (_, start, end) -> !end.isBefore(today) && !start.isAfter(horizon) }
        .sortedBy { it.second }
        .map { it.first }
        .take(MAX_OWN_GROUP_VISITS)
}

internal fun groupVisitReminderLine(role: GroupVisitReminder): String = when (role) {
    GroupVisitReminder.GROUP_OVERSEER ->
        "Group Overseer: the week before the visit, meet with the Service Overseer to discuss publishers who need help in the ministry and review service records."
    GroupVisitReminder.SECRETARY ->
        "Secretary: please make the service records available for this visit."
}

/** "With Ben Servant", or "Just you" when he goes alone. */
internal fun visitCompanionsLine(otherVisitors: List<String>): String =
    if (otherVisitors.isEmpty()) "Just you" else "With ${namesSentence(otherVisitors)}"

/** Upcoming special events & weeks for Overview, soonest first (without private notes). */
internal fun overviewSpecialEvents(assignments: OwnAssignments?, today: LocalDate?): List<PublicSpecialEvent> {
    today ?: return emptyList()
    val horizon = today.plusDays(SPECIAL_EVENTS_OVERVIEW_DAYS)
    return assignments?.specialEvents.orEmpty()
        .mapNotNull { event ->
            val start = parseScheduleDateOrNull(event.startDate) ?: return@mapNotNull null
            val end = parseScheduleDateOrNull(event.endDate) ?: return@mapNotNull null
            Triple(event, start, end)
        }
        .filter { (_, start, end) -> !end.isBefore(today) && !start.isAfter(horizon) }
        .sortedWith(compareBy<Triple<PublicSpecialEvent, LocalDate, LocalDate>> { it.second }.thenBy { it.third }.thenBy { it.first.id })
        .map { it.first }
        .take(MAX_OWN_SPECIAL_EVENTS)
}

/** What opens under a field service meeting's row: where, who conducts, and how to join. */
@Composable
internal fun OwnFieldServiceMeetingDetails(meeting: OwnFieldServiceMeeting) {
    if (meeting.cancelled) {
        Text(meeting.locationLabel, style = MaterialTheme.typography.bodyLarge)
    } else {
        MeetingDetails(
            locationLabel = meeting.locationLabel,
            conductorName = meeting.conductorName,
            zoomUrl = meeting.zoomUrl,
            locationNotes = meeting.locationNotes,
            conductorText = ownMeetingConductorLine(meeting),
        )
    }
}

/**
 * Who conducts one of the group's meetings; null (no line) for Cart Witnessing, which has no
 * conductor, and for one the person conducts, whose row says so already.
 */
internal fun ownMeetingConductorLine(meeting: OwnFieldServiceMeeting): String? =
    if (meeting.type == FieldServiceMeetingType.CART_WITNESSING || meeting.youConduct) null else conductorLine(meeting.conductorName)

/**
 * A meeting's Zoom link. Only an https address opens in the browser; anything else typed
 * into WordPress shows as plain text.
 */
@Composable
internal fun ZoomLine(zoom: String) {
    val link = openableLink(zoom)
    if (link == null) {
        Text("Zoom: $zoom", style = MaterialTheme.typography.bodyMedium)
        return
    }
    val uriHandler = LocalUriHandler.current
    val linkStyle = SpanStyle(color = MaterialTheme.colorScheme.primary, textDecoration = TextDecoration.Underline)
    Text(
        buildAnnotatedString {
            append("Zoom: ")
            withLink(
                LinkAnnotation.Url(link, TextLinkStyles(style = linkStyle)) {
                    // No browser on the phone: the link stays on screen to copy.
                    try {
                        uriHandler.openUri(link)
                    } catch (_: Throwable) {
                        // Leave the link on screen to copy when no handler is available.
                    }
                },
            ) { append(link) }
        },
        style = MaterialTheme.typography.bodyMedium,
    )
}

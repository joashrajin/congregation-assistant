package za.org.congregationassistant.ui.screens

import za.org.congregationassistant.data.AssignmentCategory
import za.org.congregationassistant.data.AssignmentOccurrence
import za.org.congregationassistant.data.OwnFieldServiceMeeting
import za.org.congregationassistant.data.PublisherNotice

/*
 * "Can't make it?" on a meeting for field service this brother conducts (plugin 0.1.312). It is
 * the notice every other part has: under the meeting's row on the Overview it is handed to the
 * same section and dialog as a part. He stays its conductor until someone else is chosen, and
 * those who plan every group's meetings (the Coordinator, the Service Overseer and the
 * Secretary) see it under Requests.
 */

/** Assignment_Notices::FIELD_SERVICE, the kind of these notices. */
internal const val FIELD_SERVICE_NOTICE_KIND = "field_service"
internal const val FIELD_SERVICE_MEETING_LABEL = "Field service meeting"
internal const val CANT_MAKE_MEETING_LABEL = "Can’t make it?"
private const val FIELD_SERVICE_TARGET_PREFIX = "fsm:"

internal fun requestChangeOverseerTag(id: String) = "request-overseer:$id"

/** This request is about a meeting for field service, which is not in the schedule. */
internal val PublisherNotice.forFieldServiceMeeting: Boolean get() = kind == FIELD_SERVICE_NOTICE_KIND

/** The button and the dialog's title that say this person can't do [part]. */
internal fun noticeAskLabel(part: AssignmentOccurrence): String =
    if (part.stableId.startsWith(FIELD_SERVICE_TARGET_PREFIX)) CANT_MAKE_MEETING_LABEL else CANT_DO_PART_LABEL

/** The meeting as the notice section and dialog take a part; null when he can't send a notice for it. */
internal fun OwnFieldServiceMeeting.asNoticePart(): AssignmentOccurrence? {
    val target = noticeTarget?.takeUnless { cancelled } ?: return null
    return AssignmentOccurrence(
        stableId = target,
        date = parseScheduleDateOrNull(date) ?: return null,
        // Scheduled by the same brothers as the service parts: the notice names them that way.
        category = AssignmentCategory.SERVICE,
        categoryLabel = FIELD_SERVICE_MEETING_LABEL,
        // As WordPress names it to those who receive the notice.
        title = "$FIELD_SERVICE_MEETING_LABEL — $groupName, $startTime",
        roleLabel = "",
    )
}

/** The meeting a notice names among everything [comingUp], while it is still this brother's. */
internal fun ownMeetingNoticePart(comingUp: List<ComingUpItem>, target: String): AssignmentOccurrence? =
    comingUp.firstNotNullOfOrNull { item ->
        (item as? ComingUpItem.ServiceMeeting)?.meeting?.takeIf { it.noticeTarget == target }?.asNoticePart()
    }

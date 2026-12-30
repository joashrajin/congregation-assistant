package za.org.congregationassistant.notifications

import java.net.URI
import java.time.LocalDate

internal enum class ParticipantNotificationDestination {
    TODAY,
    WEEK,
    MESSAGES,
    INBOX,
    FIELD_SERVICE,

    /** The Schedule at one week; [ParticipantNotificationDeepLink.scheduleItem] says which. */
    SCHEDULE,
}

/** The Inbox item about a schedule that is not published yet, and the day its first name is for. */
data class ScheduleItemLink(val itemId: String, val date: LocalDate)

internal object ParticipantNotificationDeepLink {
    const val TODAY_URI = "congregation-assistant://my-assignments/today"
    const val WEEK_URI = "congregation-assistant://my-assignments/week"
    const val MESSAGES_URI = "congregation-assistant://my-assignments/messages"
    const val INBOX_URI = "congregation-assistant://my-assignments/inbox"
    const val FIELD_SERVICE_URI = "congregation-assistant://my-assignments/field-service"
    private const val SCHEDULE_PATH = "/schedule/"
    private val SCHEDULE_ITEM = Regex("$SCHEDULE_PATH(\\d{4}-\\d{2}-\\d{2})/([A-Za-z0-9:_-]{1,128})")

    /** The Schedule at the week of [item], which is then read in the Inbox too. */
    fun scheduleItemUri(item: ScheduleItemLink): String = "$SCHEME://$HOST$SCHEDULE_PATH${item.date}/${item.itemId}"

    /** What a [ParticipantNotificationDestination.SCHEDULE] link is about; null for any other link. */
    fun scheduleItem(raw: String?): ScheduleItemLink? = uri(raw)?.path?.let(::scheduleItemFromPath)

    private fun scheduleItemFromPath(path: String): ScheduleItemLink? {
        val (date, itemId) = SCHEDULE_ITEM.matchEntire(path)?.destructured ?: return null
        return runCatching { LocalDate.parse(date) }.getOrNull()?.let { ScheduleItemLink(itemId, it) }
    }

    fun parse(raw: String?): ParticipantNotificationDestination? {
        val path = uri(raw)?.path ?: return null
        return when (path) {
            "/today" -> ParticipantNotificationDestination.TODAY
            "/week" -> ParticipantNotificationDestination.WEEK
            "/messages" -> ParticipantNotificationDestination.MESSAGES
            "/inbox" -> ParticipantNotificationDestination.INBOX
            "/field-service" -> ParticipantNotificationDestination.FIELD_SERVICE
            else -> ParticipantNotificationDestination.SCHEDULE.takeIf { scheduleItemFromPath(path) != null }
        }
    }

    /** [raw] when it is one of this app's own links. */
    private fun uri(raw: String?): URI? {
        if (raw.isNullOrBlank()) return null
        val uri = runCatching { URI(raw) }.getOrNull() ?: return null
        if (
            uri.scheme != SCHEME ||
            uri.host != HOST ||
            uri.port != -1 ||
            uri.userInfo != null ||
            uri.query != null ||
            uri.fragment != null
        ) {
            return null
        }
        return uri
    }

    private const val SCHEME = "congregation-assistant"
    private const val HOST = "my-assignments"
}

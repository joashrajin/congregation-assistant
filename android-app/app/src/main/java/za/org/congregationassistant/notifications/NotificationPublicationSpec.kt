package za.org.congregationassistant.notifications

internal enum class ParticipantReminderKind {
    SEVEN_DAYS_BEFORE,
    ONE_DAY_BEFORE,
    ON_DAY,
    WEEKLY_OVERVIEW,
    MONTHLY_REPORT_REMINDER,
}

internal data class NotificationPublicationSpec(
    val kind: ParticipantReminderKind,
    val notificationId: Int,
    val timeoutMillis: Long,
    val silent: Boolean,
)

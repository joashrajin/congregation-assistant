package za.org.congregationassistant.ui.screens

import androidx.compose.foundation.layout.Arrangement
import androidx.compose.foundation.layout.Column
import androidx.compose.foundation.layout.FlowRow
import androidx.compose.foundation.layout.fillMaxWidth
import androidx.compose.foundation.layout.heightIn
import androidx.compose.foundation.rememberScrollState
import androidx.compose.foundation.verticalScroll
import androidx.compose.material3.AlertDialog
import androidx.compose.material3.Button
import androidx.compose.material3.MaterialTheme
import androidx.compose.ui.text.font.FontWeight
import androidx.compose.material3.OutlinedButton
import androidx.compose.material3.OutlinedTextField
import androidx.compose.material3.Text
import androidx.compose.material3.TextButton
import androidx.compose.runtime.Composable
import androidx.compose.runtime.LaunchedEffect
import androidx.compose.runtime.getValue
import androidx.compose.runtime.mutableIntStateOf
import androidx.compose.runtime.mutableStateOf
import androidx.compose.runtime.saveable.rememberSaveable
import androidx.compose.runtime.setValue
import androidx.compose.runtime.staticCompositionLocalOf
import androidx.compose.ui.Modifier
import androidx.compose.ui.platform.testTag
import androidx.compose.ui.semantics.heading
import androidx.compose.ui.semantics.semantics
import java.time.LocalDate
import java.time.format.DateTimeFormatter
import java.util.Locale
import za.org.congregationassistant.data.AssignmentCategory
import za.org.congregationassistant.data.AssignmentOccurrence
import za.org.congregationassistant.data.AssignmentStatus
import za.org.congregationassistant.data.DEFAULT_WITHDRAW_MIN_DAYS
import za.org.congregationassistant.data.OwnNotice
import za.org.congregationassistant.data.SelfService
import za.org.congregationassistant.data.PublisherNotice
import za.org.congregationassistant.data.ScheduleTerminology
import za.org.congregationassistant.ui.components.AppCard
import za.org.congregationassistant.ui.components.ButtonProgressIndicator
import za.org.congregationassistant.ui.components.InsetPanel
import za.org.congregationassistant.ui.theme.Dimens

/** The parts publishers said they can't do, as their notices name them; the schedule marks these. */
internal val LocalNoticedParts = staticCompositionLocalOf<Set<String>> { emptySet() }

/** The mark on a part someone said they can't do; [where] names the meeting, for a part at each. */
internal fun noticedPartLabel(where: String? = null): String =
    "Can’t do this part${where?.let { " ($it)" }.orEmpty()}: see Notices from publishers"
internal val NOTICED_PART_LABEL = noticedPartLabel()

internal const val AWAY_DATES_CARD_TAG = "overview-away-dates"
internal const val NOTICE_REASON_TAG = "notice-reason"
internal const val NOTICE_SEND_TAG = "notice-send"
internal const val WITHDRAW_NOTICE_DIALOG_TAG = "withdraw-notice-dialog"
internal const val WITHDRAW_NOTICE_CONFIRM_TAG = "withdraw-notice-confirm"
internal const val WITHDRAW_NOTICE_CANCEL_TAG = "withdraw-notice-cancel"
internal const val PUBLISHER_NOTICES_TAG = "publisher-notices"
internal fun cantDoPartTag(target: String) = "cant-do:$target"
internal fun withdrawNoticeTag(target: String) = "withdraw-notice:$target"
internal fun markNoticeHandledTag(id: String) = "notice-handled:$id"

/** The button that opens the notice, and the title of the dialog it opens. */
internal const val CANT_DO_PART_LABEL = "Can’t do this part?"

/** The button that takes the publisher's own open notice back (the withdraw route). */
internal const val TAKE_BACK_NOTICE_LABEL = "I can do it after all"

/** The title and confirm button label of the withdrawal confirmation dialog. */
internal const val WITHDRAW_NOTICE_DIALOG_TITLE = "Withdraw this notice?"
internal const val WITHDRAW_NOTICE_CONFIRM_LABEL = "Withdraw notice"

/**
 * Who usually schedules each kind of part. WordPress shows a notice, and its
 * reason, to everyone whose role or duty schedules that kind of part, and a
 * congregation can change who that is, so the app says "usually".
 */
internal fun noticeSchedulers(category: AssignmentCategory): String = when (category) {
    AssignmentCategory.MIDWEEK -> "the coordinator and the secretary"
    AssignmentCategory.SUPPORT -> "the coordinator"
    AssignmentCategory.SERVICE -> "the coordinator, the secretary and the service overseer"
    AssignmentCategory.PUBLIC_TALK -> "the coordinator and the public talk coordinator"
}

/** The notice a part needs: "more than 2 days’ notice" when it must be at least 3 days away. */
internal fun noticeLeadTime(minDays: Int): String = when (val days = minDays - 1) {
    in Int.MIN_VALUE..0 -> "notice before the day"
    1 -> "more than 1 day’s notice"
    else -> "more than $days days’ notice"
}

/** "Thursday 9 January": the part's day in the notice dialog. */
internal fun noticeDialogDate(date: LocalDate): String =
    date.format(DateTimeFormatter.ofPattern("EEEE d MMMM", Locale.getDefault()))

/** "Bible Reading on Thursday 9 January.", and the chairman of a talk "Chairman on …": the part as the Overview calls it. */
internal fun noticePartSentence(part: AssignmentOccurrence): String =
    "${overviewOwnPart(part).title} on ${noticeDialogDate(part.date)}."

/** Plain-language confirmation prompt matching Participant Web before taking a notice back. */
internal fun withdrawNoticeConfirmMessage(part: AssignmentOccurrence): String =
    "Tell the scheduler you can do ${overviewOwnPart(part).title} on ${noticeDialogDate(part.date)} after all?"

/** Whether a notice for a part can still be sent today: until its last day, more than 2 days before. */
internal fun noticeStillPossible(until: LocalDate, today: LocalDate): Boolean = !today.isAfter(until)

/**
 * The last day a notice can be taken back in the app: WordPress's own date, or, from a
 * plugin that doesn't send one, [DEFAULT_WITHDRAW_MIN_DAYS] before the part, as it counts.
 */
internal fun noticeTakeBackUntil(notice: OwnNotice): LocalDate? =
    notice.withdrawUntil?.let(::isoDateOrNull)
        ?: isoDateOrNull(notice.date)?.minusDays(DEFAULT_WITHDRAW_MIN_DAYS.toLong())

/**
 * Whether the publisher can take a notice back here on the congregation's [today]: while
 * nobody has handled it, until its last day (a part exactly 7 days away still can). Without
 * a date to count from it can't, as WordPress would refuse it closer to the part.
 */
internal fun noticeCanBeTakenBack(notice: OwnNotice, today: LocalDate?): Boolean {
    if (notice.seen || today == null) return false
    val until = noticeTakeBackUntil(notice) ?: return false
    return !today.isAfter(until)
}

/**
 * What a part's card says about the publisher's open notice: until when it can be taken
 * back here, or, less than a week before the part, to tell whoever schedules it directly.
 * "A week" is [DEFAULT_WITHDRAW_MIN_DAYS], which a contract test keeps equal to WordPress's.
 */
internal fun openNoticeText(notice: OwnNotice, category: AssignmentCategory, today: LocalDate?): String {
    val sent = "You said you can’t do this part. Those who schedule it can see that; " +
        "it stays yours until they give it to someone else."
    val until = noticeTakeBackUntil(notice)
    return when {
        until != null && noticeCanBeTakenBack(notice, today) ->
            "$sent You can take it back here until ${friendlyDate(until.toString())}."
        // Without the congregation's date the app can't say how close the part is.
        until == null || today == null -> sent
        else -> "$sent It’s less than a week away now. If you can do it after all, please tell whoever " +
            "schedules it (usually ${noticeSchedulers(category)}) directly."
    }
}

/** What the send dialog says about taking the notice back later, from the part's [date] and [today]. */
internal fun noticeTakeBackHint(date: LocalDate, today: LocalDate): String {
    val until = date.minusDays(DEFAULT_WITHDRAW_MIN_DAYS.toLong())
    return if (!today.isAfter(until)) {
        "You can take it back in the app until ${friendlyDate(until.toString())}."
    } else {
        "It’s less than a week away, so once it’s sent you can’t take it back in the app."
    }
}

private fun isoDateOrNull(value: String): LocalDate? = runCatching { LocalDate.parse(value) }.getOrNull()

/** What the Overview's parts need to offer and show notices. */
internal class OverviewNotices(
    val selfService: SelfService?,
    /** The congregation's date now, never the phone's; null hides the way to take a notice back. */
    val today: LocalDate?,
    val busy: Boolean,
    val onCantDo: (String) -> Unit,
    val onWithdraw: (OwnNotice) -> Unit,
) {
    fun noticeFor(stableId: String): OwnNotice? = selfService?.notices?.firstOrNull { it.target == stableId }

    /** The last day a notice can be sent, when this part can take one. */
    fun untilFor(stableId: String): LocalDate? = selfService?.noticeTargets?.get(stableId)?.let(::isoDateOrNull)

    /** Whether there is something to say about [part]: a notice already sent, or the way to send one. */
    fun concern(part: AssignmentOccurrence): Boolean =
        selfService != null && part.status == AssignmentStatus.ACTIVE &&
            (noticeFor(part.stableId) != null || untilFor(part.stableId) != null)
}

/**
 * What a part's row, or the header, says about telling whoever schedules it that the
 * publisher can't do it: a button, the notice already sent (with a way to
 * take it back until a week before the part), or nothing.
 */
@Composable
internal fun OccurrenceNoticeSection(
    occurrence: AssignmentOccurrence,
    notices: OverviewNotices,
    /** Draws the section's one button; the navy header of the Overview has its own kind. */
    button: @Composable (label: String, modifier: Modifier, onClick: () -> Unit) -> Unit = { label, modifier, onClick ->
        OverviewRowButton(label = label, onClick = onClick, modifier = modifier, enabled = !notices.busy)
    },
) {
    if (!notices.concern(occurrence)) return
    val notice = notices.noticeFor(occurrence.stableId)
    when {
        notice == null -> button(noticeAskLabel(occurrence), Modifier.testTag(cantDoPartTag(occurrence.stableId))) {
            notices.onCantDo(occurrence.stableId)
        }
        // Anyone who schedules the part may have marked it handled, so don't name one.
        notice.seen -> Text(
            "You said you can’t do this part, and it was seen.",
            style = MaterialTheme.typography.bodyMedium,
        )
        else -> Column(verticalArrangement = Arrangement.spacedBy(Dimens.spaceXs)) {
            Text(openNoticeText(notice, occurrence.category, notices.today), style = MaterialTheme.typography.bodyMedium)
            // Less than a week before the part WordPress refuses it, so the text says whom to tell instead.
            if (noticeCanBeTakenBack(notice, notices.today)) {
                button(TAKE_BACK_NOTICE_LABEL, Modifier.testTag(withdrawNoticeTag(occurrence.stableId))) { notices.onWithdraw(notice) }
            }
        }
    }
}

/**
 * Tell whoever schedules a part that the publisher can't do it, with an
 * optional reason. Once the part is closer than [minDays] to the
 * congregation's today it only says to contact them.
 */
@Composable
internal fun AssignmentNoticeDialog(
    occurrence: AssignmentOccurrence,
    until: LocalDate,
    today: LocalDate,
    /** Days between today and the part that a notice needs at least, as WordPress says. */
    minDays: Int,
    reasonMaxLength: Int,
    saving: Boolean,
    error: String?,
    /** Notices sent so far; the dialog closes when this changes. */
    sentCount: Int,
    onSend: (String) -> Unit,
    onDismiss: () -> Unit,
) {
    val schedulers = noticeSchedulers(occurrence.category)
    // Kept across a rotation, so a send answered meanwhile still closes the dialog. A count below it
    // is a new app process's (Android ended the app while the dialog was open): count from there.
    var openedAt by rememberSaveable { mutableIntStateOf(sentCount) }
    LaunchedEffect(sentCount) {
        when {
            sentCount < openedAt -> openedAt = sentCount
            sentCount != openedAt -> onDismiss()
        }
    }
    if (!noticeStillPossible(until, today)) {
        AlertDialog(
            onDismissRequest = onDismiss,
            properties = secureDialogProperties(),
            title = {
                SecureDialogWindow()
                Text("Please contact them directly")
            },
            text = {
                Text(
                    "${overviewOwnPart(occurrence).title} is too soon to tell them in the app: it needs ${noticeLeadTime(minDays)} " +
                        "(until ${friendlyDate(until.toString())}). Please contact whoever schedules it " +
                        "(usually $schedulers) directly.",
                    modifier = Modifier.verticalScroll(rememberScrollState()),
                )
            },
            confirmButton = { TextButton(onClick = onDismiss) { Text("OK") } },
        )
        return
    }
    var reason by rememberSaveable { mutableStateOf("") }
    FormAlertDialog(
        onDismissRequest = { if (!saving) onDismiss() },
        title = { Text(noticeAskLabel(occurrence)) },
        text = {
            // At large text the reason stays reachable, and a refusal shows above it and is announced.
            ScrollingDialogBody(problem = error, problemTitle = "Not sent") {
                Text(noticePartSentence(occurrence), style = MaterialTheme.typography.titleSmall)
                Text(
                    "Those who schedule this part (usually $schedulers) will see that you can’t do it. " +
                        "It stays yours until they give it to someone else. " +
                        noticeTakeBackHint(occurrence.date, today),
                    style = MaterialTheme.typography.bodyMedium,
                )
                OutlinedTextField(
                    value = reason,
                    onValueChange = { value ->
                        if (value.codePointCount(0, value.length) <= reasonMaxLength) reason = value
                    },
                    label = { Text("Reason (optional)") },
                    supportingText = { Text("Only those who schedule this part will see it.") },
                    enabled = !saving,
                    minLines = 2,
                    maxLines = 4,
                    modifier = Modifier.fillMaxWidth().testTag(NOTICE_REASON_TAG),
                )
            }
        },
        confirmButton = {
            Button(
                onClick = { onSend(reason.trim()) },
                enabled = !saving,
                modifier = Modifier.testTag(NOTICE_SEND_TAG),
            ) {
                if (saving) ButtonProgressIndicator() else Text("Send")
            }
        },
        dismissButton = { TextButton(onClick = onDismiss, enabled = !saving) { Text("Cancel") } },
    )
}

/**
 * Confirms before taking an open assignment notice back ("I can do it after all"), matching
 * Participant Web and sibling Android withdrawal dialogs.
 */
@Composable
internal fun WithdrawNoticeConfirmationDialog(
    occurrence: AssignmentOccurrence,
    saving: Boolean,
    onConfirm: () -> Unit,
    onDismiss: () -> Unit,
) {
    AlertDialog(
        onDismissRequest = { if (!saving) onDismiss() },
        properties = secureDialogProperties(),
        modifier = Modifier.testTag(WITHDRAW_NOTICE_DIALOG_TAG),
        title = {
            SecureDialogWindow()
            Text(WITHDRAW_NOTICE_DIALOG_TITLE)
        },
        text = {
            Text(
                withdrawNoticeConfirmMessage(occurrence),
                modifier = Modifier.verticalScroll(rememberScrollState()),
            )
        },
        confirmButton = {
            Button(
                onClick = onConfirm,
                enabled = !saving,
                modifier = Modifier.testTag(WITHDRAW_NOTICE_CONFIRM_TAG),
            ) { Text(WITHDRAW_NOTICE_CONFIRM_LABEL) }
        },
        dismissButton = {
            TextButton(
                onClick = onDismiss,
                enabled = !saving,
                modifier = Modifier.testTag(WITHDRAW_NOTICE_CANCEL_TAG),
            ) { Text("Cancel") }
        },
    )
}

/** The part and the day it falls on, next to each other. The day is the assignment's date. */
@Composable
private fun NoticePartAndDate(part: String, date: String) {
    FlowRow(
        modifier = Modifier.fillMaxWidth(),
        horizontalArrangement = Arrangement.spacedBy(Dimens.spaceMd),
        verticalArrangement = Arrangement.spacedBy(Dimens.spaceXs),
    ) {
        Text(part, style = MaterialTheme.typography.titleSmall, modifier = Modifier.semantics { heading() })
        Text(
            date,
            style = MaterialTheme.typography.titleSmall,
            fontWeight = FontWeight.SemiBold,
            color = MaterialTheme.colorScheme.primary,
        )
    }
}

/** A kind of part as the schedule names it. */
internal fun publisherNoticeKindLabel(kind: String, terminology: ScheduleTerminology): String = when (kind) {
    "midweek" -> terminology.midweekMeetingLabel
    "support" -> "Support team"
    "service" -> "Field service"
    FIELD_SERVICE_NOTICE_KIND -> FIELD_SERVICE_MEETING_LABEL
    else -> "${terminology.weekendMeetingLabel} — ${terminology.publicTalkLabel}"
}

/**
 * Notices from publishers who can't do a part, at the top of the schedule on
 * a phone whose account schedules those parts. Nobody was unassigned.
 */
@Composable
internal fun PublisherNoticesCard(
    notices: List<PublisherNotice>,
    terminology: ScheduleTerminology,
    busy: Boolean,
    onMarkHandled: (String) -> Unit,
) {
    AppCard(
        modifier = Modifier.testTag(PUBLISHER_NOTICES_TAG),
        verticalArrangement = Arrangement.spacedBy(Dimens.spaceSm),
    ) {
        Text(
            "Notices from publishers",
            style = MaterialTheme.typography.titleMedium,
            modifier = Modifier.semantics { heading() },
        )
        Text(
            "They can’t do these parts. Nobody was unassigned: give each part to someone else, then mark it handled. " +
                "A notice is hidden while someone else has the part, and shows again if the part goes back to them.",
            style = MaterialTheme.typography.bodyMedium,
        )
        notices.forEach { notice ->
            InsetPanel {
                NoticePartAndDate(
                    part = listOf(notice.part, notice.role).filter(String::isNotBlank).joinToString(" · ")
                        .ifBlank { publisherNoticeKindLabel(notice.kind, terminology) },
                    date = friendlyDate(notice.date),
                )
                Text(publisherNoticeKindLabel(notice.kind, terminology), style = MaterialTheme.typography.bodyMedium)
                Text(notice.participantName, style = MaterialTheme.typography.bodyLarge)
                if (notice.reason.isNotBlank()) {
                    Text("“${notice.reason}”", style = MaterialTheme.typography.bodyMedium)
                }
                OutlinedButton(
                    onClick = { onMarkHandled(notice.id) },
                    enabled = !busy,
                    modifier = Modifier.heightIn(min = Dimens.minTouchTarget).testTag(markNoticeHandledTag(notice.id)),
                ) { Text("Mark handled") }
            }
        }
    }
}

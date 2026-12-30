package za.org.congregationassistant.ui.screens

import android.net.Uri
import android.text.format.DateFormat
import androidx.compose.foundation.clickable
import androidx.compose.foundation.layout.Arrangement
import androidx.compose.foundation.layout.Column
import androidx.compose.foundation.layout.FlowRow
import androidx.compose.foundation.layout.PaddingValues
import androidx.compose.foundation.layout.Row
import androidx.compose.foundation.layout.fillMaxWidth
import androidx.compose.foundation.layout.heightIn
import androidx.compose.foundation.layout.padding
import androidx.compose.foundation.lazy.LazyListScope
import androidx.compose.material3.Button
import androidx.compose.material3.Icon
import androidx.compose.material3.MaterialTheme
import androidx.compose.material3.OutlinedTextField
import androidx.compose.material3.Text
import androidx.compose.material3.TextButton
import androidx.compose.runtime.Composable
import androidx.compose.runtime.getValue
import androidx.compose.runtime.key
import androidx.compose.runtime.mutableStateOf
import androidx.compose.runtime.saveable.rememberSaveable
import androidx.compose.runtime.setValue
import androidx.compose.ui.Alignment
import androidx.compose.ui.Modifier
import androidx.compose.ui.platform.LocalContext
import androidx.compose.ui.platform.testTag
import androidx.compose.ui.semantics.Role
import androidx.compose.ui.semantics.contentDescription
import androidx.compose.ui.semantics.heading
import androidx.compose.ui.semantics.semantics
import androidx.compose.ui.semantics.stateDescription
import androidx.compose.ui.text.font.FontWeight
import java.time.ZoneId
import za.org.congregationassistant.data.AnsweredNoticeProposal
import za.org.congregationassistant.data.CongregationMessage
import za.org.congregationassistant.data.NoticeAsItIs
import za.org.congregationassistant.data.NoticeAttachment
import za.org.congregationassistant.data.NoticeDraft
import za.org.congregationassistant.data.NoticeFile
import za.org.congregationassistant.data.NoticeProposal
import za.org.congregationassistant.data.NoticeProposalAttempt
import za.org.congregationassistant.data.noticeFilesText
import za.org.congregationassistant.ui.NoticeApprovals
import za.org.congregationassistant.ui.components.AppCard
import za.org.congregationassistant.ui.components.InfoPanel
import za.org.congregationassistant.ui.components.InfoPanelSeverity
import za.org.congregationassistant.ui.components.SectionHeading
import za.org.congregationassistant.ui.components.StatusBadge
import za.org.congregationassistant.ui.components.StatusKind
import za.org.congregationassistant.ui.name
import za.org.congregationassistant.ui.theme.AppIcons
import za.org.congregationassistant.ui.theme.Dimens

/*
 * "Waiting for approval" on the Notice board, above its notices: an elder's own, each to take back,
 * or everybody's for the Coordinator and Secretary, each to answer. Under it what was answered
 * lately, folded, with the reason, the text and the files of what was not approved. The web app and
 * WordPress have the same words.
 */

internal const val WAITING_FOR_APPROVAL = "Waiting for approval"
internal const val PROPOSALS_NOT_LOADED_MESSAGE =
    "The notices waiting for approval could not be loaded. Check your connection and try again."
internal const val PROPOSAL_OUTDATED_NOTE =
    "The notice was changed or taken down after this was written, so it can’t be approved any more."
/** In place of a button to change a notice, or to send a change to it again. */
internal const val CHANGE_WAITS_NOTE = "Your change waits for approval."
/** In place of the text of a notice that is only a title and a file, for who approves it or reads what was sent. */
internal const val ONLY_FILE_TEXT = "Only the file, no text"
/** In place of the button to send one again. */
internal const val SENT_AGAIN_NOTE = "Sent again"
internal const val NOTICE_REASON_FIELD_TAG = "notice-reason-field"
internal const val ANSWERED_NOTICES_TAG = "answered-notices"
internal fun waitingNoticeTag(id: String): String = "waiting-notice:$id"

/** What the board can do with them; the phone of who approves uses only [onDecide], [onOpenFile] and [onRefresh]. */
internal class NoticeApprovalActions(
    val onRefresh: () -> Unit = {},
    /** With the notice it changes; null for a new one. */
    val onSend: (NoticeProposalAttempt, NoticeDraft, String?) -> Unit = { _, _, _ -> },
    val onTakeBack: (String) -> Unit = {},
    /** The texts taken back are in the form. */
    val onTakenBackShown: () -> Unit = {},
    /** With the reason when it is not approved and one was written. */
    val onDecide: (id: String, approve: Boolean, reason: String?) -> Unit = { _, _, _ -> },
    /** A file of one that waits, or that was not approved. */
    val onOpenFile: (id: String, file: NoticeAttachment) -> Unit = { _, _ -> },
    /** With the form they are for, and the sizes of the files it has from an earlier notice. */
    val onAddFiles: (picked: List<Uri>, formId: String, kept: List<Long>) -> Unit = { _, _, _ -> },
    val onDropFile: (formId: String, file: NoticeFile) -> Unit = { _, _ -> },
)

/** One item of the list above the notices. */
internal sealed interface NoticeApprovalRow {
    val key: String

    data object NotLoaded : NoticeApprovalRow {
        override val key = "proposals-not-loaded"
    }

    data object Heading : NoticeApprovalRow {
        override val key = "proposals-heading"
    }

    data class Waiting(val item: NoticeProposal) : NoticeApprovalRow {
        override val key = "proposal:${item.id}"
    }

    data class Answered(val items: List<AnsweredNoticeProposal>, val days: Int) : NoticeApprovalRow {
        override val key = "proposals-answered"
    }
}

/** What stands above the notices, in order; nothing when there is nothing to say. */
internal fun noticeApprovalRows(approvals: NoticeApprovals?): List<NoticeApprovalRow> = buildList {
    if (approvals == null) return@buildList
    if (approvals.readFailed) add(NoticeApprovalRow.NotLoaded)
    val list = approvals.list ?: return@buildList
    if (list.waiting.isNotEmpty()) {
        add(NoticeApprovalRow.Heading)
        list.waiting.forEach { add(NoticeApprovalRow.Waiting(it)) }
    }
    if (list.answered.isNotEmpty()) add(NoticeApprovalRow.Answered(list.answered, list.answeredDays))
}

internal fun LazyListScope.noticeApprovalItems(
    rows: List<NoticeApprovalRow>,
    approvals: NoticeApprovals?,
    actions: NoticeApprovalActions,
    /** Asks first: the screen shows the question, then answers. */
    onAsk: (id: String, approve: Boolean) -> Unit,
    /** The id of the file on its way, of one of these or of a notice on the board. */
    openingFile: String?,
    answersOpen: Boolean,
    onToggleAnswers: () -> Unit,
    /** Opens the text of one's own that was not approved, to correct and send again. */
    onRevise: (AnsweredNoticeProposal, NoticeProposal) -> Unit = { _, _ -> },
    /** Notices currently on the board, to resolve target notice attachments on change proposals. */
    notices: List<CongregationMessage> = emptyList(),
    /** Opens an existing file on a notice on the board. */
    onOpenNoticeFile: (String, NoticeAttachment) -> Unit = { _, _ -> },
) {
    if (approvals == null) return
    rows.forEach { row ->
        item(key = row.key) {
            when (row) {
                NoticeApprovalRow.NotLoaded -> InfoPanel(
                    message = PROPOSALS_NOT_LOADED_MESSAGE,
                    severity = InfoPanelSeverity.Error,
                    extraContent = {
                        TextButton(
                            onClick = actions.onRefresh,
                            enabled = !approvals.reading && !approvals.saving,
                            modifier = Modifier.heightIn(min = Dimens.minTouchTarget),
                        ) { Text("Try again") }
                    },
                )
                NoticeApprovalRow.Heading -> SectionHeading(WAITING_FOR_APPROVAL)
                is NoticeApprovalRow.Waiting -> {
                    val targetNotice = row.item.noticeId?.let { id -> notices.firstOrNull { it.id == id } }
                    val existingFiles = if (row.item.isChange) targetNotice?.attachments.orEmpty() else emptyList()
                    WaitingNoticeCard(
                        item = row.item,
                        canApprove = approvals.canApprove,
                        enabled = !approvals.saving,
                        takingBack = approvals.takingBack == row.item.id,
                        openingFile = openingFile,
                        existingFiles = existingFiles,
                        onOpenNoticeFile = { file -> targetNotice?.let { onOpenNoticeFile(it.id, file) } },
                        onOpenFile = { actions.onOpenFile(row.item.id, it) },
                        onAsk = { approve -> onAsk(row.item.id, approve) },
                        onTakeBack = { actions.onTakeBack(row.item.id) },
                    )
                }
                is NoticeApprovalRow.Answered -> AnsweredNotices(
                    row = row,
                    canApprove = approvals.canApprove,
                    open = answersOpen,
                    onToggle = onToggleAnswers,
                    changesWaiting = approvals.list?.changesWaiting().orEmpty(),
                    enabled = !approvals.saving,
                    openingFile = openingFile,
                    onOpenFile = actions.onOpenFile,
                    onRevise = onRevise,
                )
            }
        }
    }
}

@Composable
private fun WaitingNoticeCard(
    item: NoticeProposal,
    canApprove: Boolean,
    enabled: Boolean,
    takingBack: Boolean,
    openingFile: String?,
    existingFiles: List<NoticeAttachment>,
    onOpenNoticeFile: (NoticeAttachment) -> Unit,
    onOpenFile: (NoticeAttachment) -> Unit,
    onAsk: (approve: Boolean) -> Unit,
    onTakeBack: () -> Unit,
) {
    val zone = ZoneId.systemDefault()
    val name = item.name(forApprover = canApprove)
    val now = item.current.takeIf { canApprove }
    AppCard(
        modifier = Modifier.testTag(waitingNoticeTag(item.id)),
        verticalArrangement = Arrangement.spacedBy(Dimens.spaceSm),
    ) {
        StatusBadge(kind = StatusKind.NeedsReview, label = if (item.isChange) "Change" else "New notice")
        Text(name, style = MaterialTheme.typography.titleSmall, modifier = Modifier.semantics { heading() })
        if (canApprove) Text("From ${item.authorName}", style = MaterialTheme.typography.labelLarge)
        UnbrokenText(
            messageSentLabel(item.createdAt, zone, DateFormat.is24HourFormat(LocalContext.current)),
            style = MaterialTheme.typography.bodyMedium,
        )
        if (now != null) {
            if (existingFiles.isNotEmpty()) {
                Text("Existing files", style = MaterialTheme.typography.labelLarge)
                item.noticeId?.let { NoticeFileViews(it, existingFiles, openingFile, onOpenNoticeFile) }
            }
            val before = noticeWords(now, zone)
            val after = noticeWords(item, zone)
            NoticeVersion("Now", replacedWords(before, after))
            NoticeVersion("After the change", after, before)
        } else {
            if (item.isChange) {
                if (existingFiles.isNotEmpty()) {
                    Text("Existing files", style = MaterialTheme.typography.labelLarge)
                    item.noticeId?.let { NoticeFileViews(it, existingFiles, openingFile, onOpenNoticeFile) }
                }
            } else {
                NoticeFileViews(item.id, item.attachments, openingFile, onOpenFile, forApproval = true)
            }
            Text(item.body.ifEmpty { ONLY_FILE_TEXT }, style = MaterialTheme.typography.bodyLarge)
            Column {
                listOf(
                    "Category: ${noticeCategoryLabel(item.category)}",
                    "For: ${item.audienceLabel}".takeIf { item.audienceLabel.isNotBlank() },
                    proposalEnd(item, zone),
                ).filterNotNull().forEach { UnbrokenText(it, style = MaterialTheme.typography.bodyMedium) }
            }
        }
        if (item.outdated) {
            Text(PROPOSAL_OUTDATED_NOTE, style = MaterialTheme.typography.bodyMedium, fontWeight = FontWeight.Bold)
        } else if (item.isChange && !canApprove) {
            Text(CHANGE_WAITS_HELP, style = MaterialTheme.typography.bodyMedium)
        }
        FlowRow(
            modifier = Modifier.fillMaxWidth(),
            horizontalArrangement = Arrangement.spacedBy(Dimens.spaceSm),
            verticalArrangement = Arrangement.spacedBy(Dimens.spaceXs),
        ) {
            if (canApprove) {
                if (!item.outdated) {
                    Button(
                        onClick = { onAsk(true) },
                        enabled = enabled,
                        modifier = Modifier
                            .heightIn(min = Dimens.buttonHeight)
                            .semantics { contentDescription = "Approve: $name" },
                    ) { Text("Approve") }
                }
                NoticeButton("Not approved", name, enabled) { onAsk(false) }
            } else if (item.mine) {
                NoticeButton(if (takingBack) "Taking back…" else "Take back", name, enabled, onTakeBack)
            }
        }
    }
}

/** What was answered lately, opened by its first line. */
@Composable
private fun AnsweredNotices(
    row: NoticeApprovalRow.Answered,
    canApprove: Boolean,
    open: Boolean,
    onToggle: () -> Unit,
    changesWaiting: Set<String>,
    enabled: Boolean,
    openingFile: String?,
    onOpenFile: (String, NoticeAttachment) -> Unit,
    onRevise: (AnsweredNoticeProposal, NoticeProposal) -> Unit,
) {
    val title = "Answered in the last ${row.days} days"
    AppCard(contentPadding = PaddingValues(), verticalArrangement = Arrangement.spacedBy(Dimens.spaceXs)) {
        Row(
            modifier = Modifier
                .testTag(ANSWERED_NOTICES_TAG)
                .fillMaxWidth()
                .clickable(
                    onClickLabel = if (open) "Close this list" else "Open this list",
                    role = Role.Button,
                    onClick = onToggle,
                )
                .semantics(mergeDescendants = true) { stateDescription = if (open) "Open" else "Closed" }
                .heightIn(min = Dimens.rowHeight)
                .padding(horizontal = Dimens.cardPadding, vertical = Dimens.spaceMd),
            horizontalArrangement = Arrangement.spacedBy(Dimens.itemSpacing),
            verticalAlignment = Alignment.CenterVertically,
        ) {
            Text(title, style = MaterialTheme.typography.titleSmall, modifier = Modifier.weight(1f))
            Icon(if (open) AppIcons.ExpandLess else AppIcons.ExpandMore, contentDescription = null)
        }
        if (!open) return@AppCard
        Column(
            modifier = Modifier
                .fillMaxWidth()
                .padding(start = Dimens.cardPadding, end = Dimens.cardPadding, bottom = Dimens.cardPadding),
            verticalArrangement = Arrangement.spacedBy(Dimens.spaceMd),
        ) {
            val zone = ZoneId.systemDefault()
            val is24Hour = DateFormat.is24HourFormat(LocalContext.current)
            row.items.forEach { item ->
                Column {
                    Column(modifier = Modifier.semantics(mergeDescendants = true) { }) {
                        Text(item.title, style = MaterialTheme.typography.bodyLarge, fontWeight = FontWeight.Bold)
                        Text(answeredFrom(item, canApprove), style = MaterialTheme.typography.bodyMedium)
                        UnbrokenText(answeredBy(item, zone, is24Hour), style = MaterialTheme.typography.bodyMedium)
                        item.reason?.let { Text("Reason: $it", style = MaterialTheme.typography.bodyMedium, fontWeight = FontWeight.Bold) }
                    }
                    item.sent?.let { sent ->
                        key(item.id) { WhatWasSent(item.id, sent, openingFile) { onOpenFile(item.id, it) } }
                        if (item.mine && !canApprove) {
                            when {
                                item.resent == true -> Text(SENT_AGAIN_NOTE, style = MaterialTheme.typography.bodyMedium)
                                sent.noticeId in changesWaiting -> Text(CHANGE_WAITS_NOTE, style = MaterialTheme.typography.bodyMedium)
                                else -> NoticeButton("Revise and resend", item.title, enabled) { onRevise(item, sent) }
                            }
                        }
                    }
                }
            }
        }
    }
}

/** The files and the text of one that was not approved, folded: only its author and who approves can read it. */
@Composable
private fun WhatWasSent(id: String, sent: NoticeProposal, openingFile: String?, onOpenFile: (NoticeAttachment) -> Unit) {
    var open by rememberSaveable { mutableStateOf(false) }
    TextButton(
        onClick = { open = !open },
        modifier = Modifier
            .heightIn(min = Dimens.minTouchTarget)
            .semantics {
                contentDescription = "What was sent: ${sent.title}"
                stateDescription = if (open) "Open" else "Closed"
            },
    ) {
        Text("What was sent")
        Icon(if (open) AppIcons.ExpandLess else AppIcons.ExpandMore, contentDescription = null)
    }
    if (open) {
        NoticeFileViews(id, sent.attachments, openingFile, onOpenFile, forApproval = true)
        Text(sent.body.ifEmpty { ONLY_FILE_TEXT }, style = MaterialTheme.typography.bodyLarge)
    }
}

internal fun answeredFrom(item: AnsweredNoticeProposal, canApprove: Boolean): String {
    val what = if (item.isChange) "Change" else "Notice"
    return if (canApprove) "$what from ${item.authorName}" else what
}

/** "Not approved by Sam Secretary, Sun 6 Jan, 19:30". */
internal fun answeredBy(item: AnsweredNoticeProposal, zone: ZoneId, is24Hour: Boolean): String {
    val answer = if (item.approved) "Approved" else "Not approved"
    val by = item.resolvedByName?.takeIf(String::isNotBlank)?.let { " by $it" }.orEmpty()
    return listOfNotNull(answer + by, noticeTime(item.resolvedAt, zone, is24Hour)).joinToString(", ")
}

/** One thing a notice says, with what it is. */
internal data class NoticeWords(val label: String, val words: String)

/** What a notice says and who sees it for how long, in the order it is read. */
private fun noticeWords(
    title: String,
    body: String,
    category: String,
    audienceType: String,
    audienceLabel: String,
    shown: String,
) = listOf(
    NoticeWords("Title", title.ifBlank { "No title" }),
    NoticeWords("Text", body.ifEmpty { ONLY_FILE_TEXT }),
    NoticeWords("Category", noticeCategoryLabel(category)),
    NoticeWords("Who sees it", audienceLabel.ifBlank { noticeAudienceLabel(audienceType) }),
    NoticeWords("Shown", shown),
)

internal fun noticeWords(now: NoticeAsItIs, zone: ZoneId): List<NoticeWords> =
    noticeWords(now.title, now.body, now.category, now.audienceType, now.audienceLabel, noticeEnd(now.isStanding, now.expiresAt, zone))

internal fun noticeWords(notice: CongregationMessage, zone: ZoneId): List<NoticeWords> = noticeWords(
    notice.title, notice.body, notice.category, notice.audienceType, notice.audienceLabel,
    noticeEnd(notice.isStanding, notice.expiresAt, zone),
)

internal fun noticeWords(item: NoticeProposal, zone: ZoneId): List<NoticeWords> =
    noticeWords(item.title, item.body, item.category, item.audienceType, item.audienceLabel, proposalEnd(item, zone))

private fun noticeEnd(isStanding: Boolean, expiresAt: String?, zone: ZoneId): String =
    expiresAt?.takeUnless { isStanding }?.let { noticeDate(it, zone) }?.let { "Until $it" } ?: "Until it is turned off"

/** How long one that waits is to show: its days count from the day it is approved. */
internal fun proposalEnd(item: NoticeProposal, zone: ZoneId): String {
    val now = item.current
    return when {
        item.isStanding -> "Until it is turned off"
        item.expiryDays != null -> "${item.expiryDays} days from the day it is approved"
        now != null && !now.isStanding -> noticeEnd(isStanding = false, now.expiresAt, zone)
        else -> "Keeps its end date"
    }
}

/** One version of a notice, field by field. Those that are not as [before] say so, in a word and not by colour alone. */
@Composable
internal fun NoticeVersion(title: String, words: List<NoticeWords>, before: List<NoticeWords>? = null) {
    Column(verticalArrangement = Arrangement.spacedBy(Dimens.spaceXs)) {
        Text(
            title,
            style = MaterialTheme.typography.titleSmall,
            color = MaterialTheme.colorScheme.primary,
            modifier = Modifier.semantics { heading() },
        )
        changedWords(words, before).forEach { (field, changed) ->
            Column(modifier = Modifier.semantics(mergeDescendants = true) { }) {
                Text(
                    if (changed) "${field.label} (changed)" else field.label,
                    style = MaterialTheme.typography.labelMedium,
                    color = if (changed) MaterialTheme.colorScheme.tertiary else MaterialTheme.colorScheme.onSurfaceVariant,
                )
                Text(
                    field.words,
                    style = MaterialTheme.typography.bodyLarge,
                    fontWeight = FontWeight.Bold.takeIf { changed },
                )
            }
        }
    }
}

/** [words], each with whether it is another than in [before]. */
internal fun changedWords(words: List<NoticeWords>, before: List<NoticeWords>?): List<Pair<NoticeWords, Boolean>> =
    words.mapIndexed { index, field -> field to (before != null && before.getOrNull(index)?.words != field.words) }

/** Of what a notice says now, only what the change would make different, so that the rest is read once. */
internal fun replacedWords(now: List<NoticeWords>, after: List<NoticeWords>): List<NoticeWords> =
    changedWords(now, after).filter { (_, changed) -> changed }.map { (field, _) -> field }.ifEmpty { now }

/** The question before one is answered: an approval tells people's phones, and an answer stays. */
@Composable
internal fun NoticeDecisionQuestion(item: NoticeProposal, approve: Boolean, onConfirm: () -> Unit, onDismiss: () -> Unit) {
    NoticeQuestion(
        title = decisionTitle(item, approve),
        text = decisionText(item, approve),
        confirm = if (approve) "Approve" else "Not approved",
        cancel = "Cancel",
        onConfirm = onConfirm,
        onDismiss = onDismiss,
    )
}

/** The question before "Not approved", with room to say why. */
@Composable
internal fun NotApprovedDialog(
    item: NoticeProposal,
    /** What is typed; the board keeps it until the answer is given. */
    reason: String,
    onReason: (String) -> Unit,
    maxChars: Int,
    /** With the reason, empty for none. */
    onConfirm: (String) -> Unit,
    onDismiss: () -> Unit,
) {
    val sent = reason.trim()
    val length = sent.codePointCount(0, sent.length)
    FormAlertDialog(
        onDismissRequest = onDismiss,
        dismissOnClickOutside = false,
        title = { Text(decisionTitle(item, approve = false)) },
        text = {
            ScrollingDialogBody(problem = null) {
                Text(decisionText(item, approve = false))
                OutlinedTextField(
                    value = reason,
                    onValueChange = { onReason(it.take(maxChars * 2)) },
                    label = { Text("Reason (optional)") },
                    minLines = 2,
                    isError = length > maxChars,
                    supportingText = { Text("$length of $maxChars characters") },
                    modifier = Modifier
                        .fillMaxWidth()
                        .testTag(NOTICE_REASON_FIELD_TAG),
                )
                Text(reasonHelp(item), style = MaterialTheme.typography.bodyMedium)
            }
        },
        confirmButton = {
            TextButton(
                onClick = {
                    onDismiss()
                    onConfirm(sent)
                },
                enabled = length <= maxChars,
            ) { Text("Not approved") }
        },
        dismissButton = { TextButton(onClick = onDismiss) { Text("Cancel") } },
    )
}

internal fun reasonHelp(item: NoticeProposal): String =
    if (item.outdated) {
        "Without a reason, ${item.authorName} reads that the notice was changed or taken down meanwhile."
    } else {
        "${item.authorName} reads it with your answer, and can correct the text and send it again."
    }

internal fun decisionTitle(item: NoticeProposal, approve: Boolean): String = when {
    !approve -> "Answer “Not approved”?"
    item.isChange -> "Approve this change?"
    else -> "Approve this notice?"
}

internal fun decisionText(item: NoticeProposal, approve: Boolean): String {
    val about = "“${item.name(forApprover = true)}”, from ${item.authorName}." +
        (if (approve && item.audienceLabel.isNotBlank()) " For: ${item.audienceLabel}." else "") +
        if (approve && item.attachments.isNotEmpty()) " Attached: ${noticeFilesText(item.attachments)}." else ""
    val then = when {
        approve && item.isChange -> "The notice on the board is changed now. Phones are not told again."
        approve -> "It goes on the notice board now, and the phones of those who see it are told there is a new notice."
        item.isChange -> "The notice stays as it is, and ${item.authorName} can see that the change was not approved."
        else -> "It does not go on the notice board, and ${item.authorName} can see that it was not approved."
    }
    return "$about\n\n$then You can’t change your answer afterwards."
}

package za.org.congregationassistant.ui.screens

import android.net.Uri
import androidx.compose.foundation.focusable
import androidx.compose.foundation.layout.fillMaxWidth
import androidx.compose.foundation.layout.heightIn
import androidx.compose.material3.Button
import androidx.compose.material3.MaterialTheme
import androidx.compose.material3.OutlinedButton
import androidx.compose.material3.Text
import androidx.compose.runtime.Composable
import androidx.compose.runtime.LaunchedEffect
import androidx.compose.runtime.MutableState
import androidx.compose.runtime.mutableStateOf
import androidx.compose.runtime.remember
import androidx.compose.runtime.saveable.Saver
import androidx.compose.runtime.saveable.listSaver
import androidx.compose.runtime.saveable.rememberSaveable
import androidx.compose.runtime.withFrameNanos
import androidx.compose.ui.Modifier
import androidx.compose.ui.focus.FocusRequester
import androidx.compose.ui.focus.focusRequester
import androidx.compose.ui.platform.testTag
import androidx.compose.ui.semantics.LiveRegionMode
import androidx.compose.ui.semantics.heading
import androidx.compose.ui.semantics.liveRegion
import androidx.compose.ui.semantics.semantics
import java.time.ZoneId
import za.org.congregationassistant.data.AnsweredNoticeProposal
import za.org.congregationassistant.data.CongregationMessage
import za.org.congregationassistant.data.NoticeAttachment
import za.org.congregationassistant.data.NoticeDraft
import za.org.congregationassistant.data.NoticeFile
import za.org.congregationassistant.data.NoticeFileRules
import za.org.congregationassistant.data.NoticeGroupOption
import za.org.congregationassistant.data.NoticeProposal
import za.org.congregationassistant.data.NoticeProposalAttempt
import za.org.congregationassistant.data.PickedFile
import za.org.congregationassistant.data.picked
import za.org.congregationassistant.ui.NoticeApprovals
import za.org.congregationassistant.ui.NoticeTakenBack
import za.org.congregationassistant.ui.components.AppCard
import za.org.congregationassistant.ui.theme.Dimens

/*
 * What an elder or the Service Overseer writes for the Notice board: a new notice, or a change to
 * one that is up. The Coordinator or Secretary approves it (NoticeApprovalSection.kt), so it has no
 * pin and nothing to turn off, which are theirs. A new notice can bring files; a change leaves those
 * of its notice as they are.
 */

internal const val WRITE_NOTICE_BUTTON_TAG = "write-notice-button"
internal const val SEND_FOR_APPROVAL_BUTTON_TAG = "send-for-approval-button"

internal const val APPROVAL_HELP = "The coordinator or secretary reads it first. Until then only you and they can see it."
internal const val CHANGE_WAITS_HELP = "The notice stays as it is until your change is approved."
internal const val TAKEN_BACK_NOTE = "It does not wait for approval any more. Send it again when it is ready."
internal const val NOT_APPROVED_NOTE = "Not approved. Correct it, then send it again."
internal const val NOTICE_GONE_NOTE = "The notice you changed is no longer on the board, so this is a new notice now."
internal const val NOTICE_CHANGED_NOTE = "The notice was changed after you wrote this. Compare the two before you send it."
internal const val MAY_BE_SENT_NOTE = "It may have been sent already. Look below before you send it again."

internal fun filesLostNote(files: List<PickedFile>): String =
    (if (files.size == 1) "Your phone closed the app, and the file went with it. Add it again: " else "Your phone closed the app, and the files went with it. Add them again: ") +
        files.joinToString { it.fileName } + "."

/** One notice being written for approval: its words and files, and what goes with sending them. */
internal data class ProposalForm(
    /** [NoticeForm.editingId] is the notice it changes, and [NoticeForm.revision] that notice as it was opened. */
    val words: NoticeForm = NoticeForm(),
    val attempt: NoticeProposalAttempt = NoticeProposalAttempt(),
    /** The notice it changes has an end date, which stays unless days are chosen. */
    val keepsEnd: Boolean = false,
    /** Something was written in it, so it is not closed without asking. */
    val written: Boolean = false,
    val takenBack: Boolean = false,
    /** The notice it was to change is not on the board any more: it is a new one now. */
    val noticeGone: Boolean = false,
    /** The notice says something else since this was written: the form shows what. */
    val noticeChanged: Boolean = false,
    /** It starts with the text of the one with this id, which was not approved. */
    val revisionOf: String? = null,
    /** Why that was not approved, when that was said. */
    val reason: String? = null,
    /** [NoticeDraft.revises]: the one that was not approved, also once its text was sent again and taken back. */
    val revises: String? = null,
    /** The files that were sent with the text it starts with; WordPress has them. */
    val kept: List<NoticeAttachment> = emptyList(),
    /** The files picked for it. The view model holds them under [id], in memory only, so they are not saved with the rest. */
    val files: List<NoticeFile> = emptyList(),
    /** Those that were picked and are not there any more: Android closed the app in the background. */
    val lost: List<PickedFile> = emptyList(),
    /** Stays the same while [attempt] gets another one. */
    val id: String = attempt.id,
    /** The proposal id that holds [kept] on WordPress, so they can be opened before resending. */
    val keptFrom: String? = null,
) {
    val isChange: Boolean get() = words.editingId != null

    /** Whether something would be lost when it is closed. */
    val holdsWords: Boolean
        get() = files.isNotEmpty() || (written && (words.title.isNotBlank() || words.text.isNotBlank() || kept.isNotEmpty()))

    fun draft(): NoticeDraft = words.draft().copy(revises = revises, keptFiles = kept.map { it.id }, files = files)

    /** The picked files that [attempt] was sent with, when nothing else was written since; also once they are [lost]. */
    fun filesOfSame(attempt: NoticeProposalAttempt): List<PickedFile>? = files.map { it.picked }.let { listOf(it, lost + it) }
        .firstOrNull { attempt.sentWords != null && attempt.sending(draft(), it) == attempt }

    companion object {
        /** A change to [notice], a notice on the board as [revision] has it. */
        fun of(notice: CongregationMessage, revision: String) =
            ProposalForm(words = NoticeForm.of(notice).copy(revision = revision), keepsEnd = !notice.isStanding)

        /** The text and files of [back], put back in the form. It has a new id: WordPress takes the old one no more. */
        fun of(back: NoticeTakenBack): ProposalForm =
            of(back.item, back.revision).copy(written = true, takenBack = true, revises = back.item.revises)

        /** The text of [answered], which was not approved, to correct and send as another one. [sent] is that text. */
        fun of(answered: AnsweredNoticeProposal, sent: NoticeProposal, revision: String?): ProposalForm =
            of(sent, revision).copy(revisionOf = answered.id, reason = answered.reason, revises = answered.id.takeIf { answered.resent != null })

        /** [revision] is the notice it changes, from the same list as [item]. */
        private fun of(item: NoticeProposal, revision: String?): ProposalForm {
            // Without a revision there is nothing on the board that it could change.
            val now = item.current.takeIf { revision != null }
            return ProposalForm(
                words = NoticeForm(
                    editingId = item.noticeId.takeIf { now != null },
                    title = item.title,
                    text = item.body,
                    category = item.category,
                    audienceType = item.audienceType,
                    audienceGroupId = item.audienceGroupId,
                    isStanding = item.isStanding,
                    expiryDays = item.expiryDays ?: DEFAULT_NOTICE_DAYS.takeIf { now == null || now.isStanding },
                    revision = revision.takeIf { now != null },
                ),
                keepsEnd = now?.isStanding == false,
                noticeGone = item.isChange && now == null,
                noticeChanged = item.outdated && now != null,
                kept = item.attachments,
                keptFrom = item.id.takeIf { item.attachments.isNotEmpty() },
            )
        }

        /** Every unfinished form of the screen; the last is the one that is open. */
        val ListSaver: Saver<List<ProposalForm>, Any> = listSaver(
            save = { forms ->
                forms.map {
                    arrayListOf(
                        ArrayList(with(NoticeForm.Saver) { checkNotNull(save(it.words)) } as List<*>),
                        it.attempt.id, it.attempt.sentWords, it.attempt.taken,
                        it.keepsEnd, it.written, it.takenBack, it.noticeGone, it.noticeChanged, it.revisionOf, it.reason, it.revises,
                        ArrayList(it.kept.map { file -> arrayListOf(file.id, file.fileName, file.mimeType, file.byteSize) }), it.id,
                        ArrayList((it.lost + it.files.map { file -> file.picked }).map { file -> arrayListOf(file.fileName, file.byteSize, file.sha256) }),
                        it.keptFrom,
                    )
                }
            },
            restore = { saved ->
                saved.map {
                    // Not in what app 0.93.0 or 0.94.0 saved, which an update can leave behind.
                    val kept = (it.getOrNull(12) as List<*>?).orEmpty().map { file ->
                        (file as List<*>).let { NoticeAttachment(it[0] as String, it[1] as String, it[2] as String, it[3] as Long) }
                    }
                    ProposalForm(
                        words = checkNotNull(NoticeForm.Saver.restore(checkNotNull(it[0]))),
                        attempt = NoticeProposalAttempt(it[1] as String, it[2] as String?, it[3] as Boolean),
                        keepsEnd = it[4] as Boolean,
                        written = it[5] as Boolean,
                        takenBack = it[6] as Boolean,
                        noticeGone = it[7] as Boolean,
                        noticeChanged = it[8] as Boolean,
                        revisionOf = it[9] as String?,
                        reason = it[10] as String?,
                        revises = it[11] as String?,
                        kept = kept,
                        id = it.getOrNull(13) as String? ?: it[1] as String,
                        lost = (it.getOrNull(14) as List<*>?).orEmpty().map { file ->
                            (file as List<*>).let { PickedFile(it[0] as String, it[1] as Long, it[2] as String) }
                        },
                        keptFrom = if (it.size > 15) it[15] as String? else (it[9] as String?).takeIf { kept.isNotEmpty() },
                    )
                }
            },
        )
    }
}

/** The forms of the Notice board, as long as whatever remembers them: a turned phone brings them back. */
@Composable
internal fun rememberProposalForms(): MutableState<List<ProposalForm>> =
    rememberSaveable(stateSaver = ProposalForm.ListSaver) { mutableStateOf(emptyList()) }

/** These forms with the files picked for each ([NoticeApprovals.files]): a turned phone brings back only the rest. */
internal fun List<ProposalForm>.withFiles(files: Map<String, List<NoticeFile>>): List<ProposalForm> = map { form ->
    val picked = files[form.id].orEmpty()
    form.copy(files = picked, lost = form.lost.filter { lost -> picked.none { it.sha256 == lost.sha256 } })
}

/** Those with something in them, or with something to say: what is left of them on another screen. */
internal fun List<ProposalForm>.unfinished(): List<ProposalForm> = filter { it.holdsWords || it.lost.isNotEmpty() }

/**
 * These forms with [form] open, above the ones that are not finished: they come back once it is
 * sent or closed, so that nothing typed is lost. One that is open and has nothing in it goes, and a
 * change to a notice that was started before goes on where it was, as does a text that was not
 * approved and is being corrected already, or was sent again and taken back.
 */
internal fun List<ProposalForm>.opening(form: ProposalForm): List<ProposalForm> {
    val unfinished = unfinished()
    val before = when {
        form.takenBack -> null
        form.revisionOf != null -> unfinished.lastOrNull { form.revisionOf == it.revisionOf || form.revisionOf == it.revises }
        form.isChange -> unfinished.lastOrNull { it.words.editingId == form.words.editingId }
        else -> null
    }
    return if (before != null) unfinished - before + before else unfinished + form
}

/**
 * These forms beside what WordPress says now ([approvals], and the [notices] on the board): one that
 * was sent goes, one whose try failed keeps its text under the id that is right for it, and a change
 * follows its notice.
 */
internal fun List<ProposalForm>.beside(approvals: NoticeApprovals, notices: List<CongregationMessage>): List<ProposalForm> =
    withFiles(approvals.files).mapNotNull { it.afterTry(approvals)?.besideNotice(notices, approvals.revisions) }

/** Null once WordPress has the notice, word for word: also when its answer was lost and it is among those that wait. */
private fun ProposalForm.afterTry(approvals: NoticeApprovals): ProposalForm? {
    val tried = approvals.failedTry?.takeIf { it.sent == attempt }
        ?.let { copy(attempt = it.next, kept = if (it.keptFilesGone) emptyList() else kept) } ?: this
    val id = tried.attempt.id
    val sentFiles = tried.filesOfSame(tried.attempt)
    val unchanged = sentFiles != null
    val list = approvals.list
    return when {
        id in approvals.sentIds || (sentFiles != null && list?.waiting.orEmpty().any { it.id == id && it.says(tried.draft(), sentFiles) }) ->
            // Other words by now, written while the answer was lost: they are a notice of their own.
            if (unchanged) null else tried.copy(attempt = NoticeProposalAttempt())
        // An earlier try arrived with other words, and those were answered: nothing to take back, so
        // these are a notice of their own too. That list has no texts, so an answer to a try that was
        // lost does not close the form by itself: sent again, the same words are the same notice.
        tried.attempt.taken && list?.answered.orEmpty().any { it.id == id } -> tried.copy(attempt = NoticeProposalAttempt())
        else -> tried
    }
}

private fun NoticeProposal.says(draft: NoticeDraft, files: List<PickedFile>): Boolean =
    title == draft.sentTitle && body == draft.sentBody && category == draft.category &&
        audienceType == draft.audienceType && (audienceType != "group" || audienceGroupId == draft.audienceGroupId) &&
        isStanding == draft.isStanding && (isStanding || expiryDays == draft.expiryDays) && brings(draft.keptFiles, files)

/** WordPress may have given a picked file another name, so that one is known by its size. */
private fun NoticeProposal.brings(keptFiles: List<String>, files: List<PickedFile>): Boolean {
    val (kept, picked) = attachments.partition { it.id in keptFiles }
    return kept.size == keptFiles.size && picked.map { it.byteSize }.sorted() == files.map { it.byteSize }.sorted()
}

/** A change beside its notice as the board has it now; [revisions] is null while that is not known. Null when it was opened and nothing written. */
private fun ProposalForm.besideNotice(notices: List<CongregationMessage>, revisions: Map<String, String>?): ProposalForm? {
    val id = words.editingId
    if (id == null || revisions == null) return this
    val notice = notices.firstOrNull { it.id == id }
    val revision = revisions[id]
    // It only shows the notice; the text of one that was not approved is not the notice's.
    val untouched = !written && revisionOf == null
    return when {
        notice == null || revision == null -> if (untouched) null else copy(
            words = words.copy(editingId = null, revision = null, expiryDays = words.expiryDays ?: DEFAULT_NOTICE_DAYS),
            attempt = NoticeProposalAttempt(),
            keepsEnd = false,
            noticeGone = true,
            noticeChanged = false,
        )
        revision == words.revision -> this
        untouched -> ProposalForm.of(notice, revision)
        else -> copy(
            words = words.copy(
                revision = revision,
                expiryDays = words.expiryDays ?: DEFAULT_NOTICE_DAYS.takeIf { notice.isStanding },
            ),
            keepsEnd = !notice.isStanding,
            noticeChanged = true,
        )
    }
}

/** The form that is open, at the top of the board. */
@Composable
internal fun NoticeProposalFormCard(
    form: ProposalForm,
    onForm: (ProposalForm) -> Unit,
    groups: List<NoticeGroupOption>,
    /** The notice it changes, as it is on the board now. */
    notice: CongregationMessage?,
    /** WordPress takes a change without a text to a notice that has a file. */
    textOptionalWithFile: Boolean,
    /** The files a new notice can bring; null while that is not known, and beside an older plugin. */
    fileRules: NoticeFileRules?,
    /** Those it cannot take are named by the app. */
    onAddFiles: (List<Uri>) -> Unit,
    onDropFile: (NoticeFile) -> Unit,
    readingFiles: Boolean,
    enabled: Boolean,
    sending: Boolean,
    onSend: () -> Unit,
    onCancel: () -> Unit,
    /** It was just opened: its heading takes the focus, which TalkBack and a keyboard follow. */
    takesFocus: Boolean,
    onFocusTaken: () -> Unit,
    modifier: Modifier = Modifier,
    openingFile: String? = null,
    onOpenFile: (String, NoticeAttachment) -> Unit = { _, _ -> },
) {
    val fileCount = form.kept.size + form.files.size
    val textOptional = if (form.isChange) textOptionalWithFile && notice?.attachments.orEmpty().isNotEmpty() else fileCount > 0
    val headingFocus = remember { FocusRequester() }
    LaunchedEffect(takesFocus) {
        if (!takesFocus) return@LaunchedEffect
        // The heading can take the focus once it has been drawn.
        withFrameNanos { }
        try {
            headingFocus.requestFocus()
        } catch (_: Throwable) {
            // Focus target may no longer be attached if the form was dismissed.
        }
        onFocusTaken()
    }
    AppCard(modifier = modifier) {
        Text(
            if (form.isChange) "Change this notice" else "Write a notice",
            style = MaterialTheme.typography.titleMedium,
            modifier = Modifier
                .focusRequester(headingFocus)
                .focusable()
                .semantics { heading() },
        )
        if (form.takenBack) Text(TAKEN_BACK_NOTE, style = MaterialTheme.typography.bodyMedium)
        if (form.revisionOf != null) {
            Text(form.reason?.let { "Not approved. Reason: $it" } ?: NOT_APPROVED_NOTE, style = MaterialTheme.typography.bodyMedium)
        }
        if (form.noticeGone) NoteThatCame(NOTICE_GONE_NOTE)
        if (form.noticeChanged && notice != null) {
            NoteThatCame(NOTICE_CHANGED_NOTE)
            NoticeVersion("The notice now", noticeWords(notice, ZoneId.systemDefault()))
        }
        if (form.lost.isNotEmpty()) {
            NoteThatCame(filesLostNote(form.lost))
            if (form.attempt.sentWords != null) NoteThatCame(MAY_BE_SENT_NOTE)
        }
        val filesCanBeAdded = fileRules?.attachmentsEnabled == true
        val keptProposalId = form.keptFrom ?: form.revisionOf
        val noticeFiles: @Composable () -> Unit = {
            if (!form.isChange) {
                NoticeFiles(
                    rules = fileRules,
                    enabled = enabled,
                    files = form.kept.map { it.fileName to it.byteSize } + form.files.map { it.fileName to it.bytes.size.toLong() },
                    savedAtOnce = false,
                    onAdd = onAddFiles,
                    onRemove = { index ->
                        form.kept.getOrNull(index)?.let { onForm(form.copy(kept = form.kept - it, written = true)) }
                            ?: onDropFile(form.files[index - form.kept.size])
                    },
                    fileIds = form.kept.map { if (keptProposalId != null) it.id else null } + List(form.files.size) { null },
                    openingFile = openingFile,
                    onOpen = if (form.kept.isNotEmpty() && keptProposalId != null) {
                        { index ->
                            form.kept.getOrNull(index)?.let { onOpenFile(keptProposalId, it) }
                        }
                    } else {
                        null
                    },
                )
            }
        }
        NoticeFields(
            form = form.words,
            onForm = { onForm(form.copy(words = it, written = true)) },
            enabled = enabled,
            groups = groups,
            keepsEnd = "Keep the end date".takeIf { form.keepsEnd },
            forApproval = true,
            textOptional = textOptional,
            files = { if (filesCanBeAdded) noticeFiles() },
        )
        if (!filesCanBeAdded) noticeFiles()
        if (!form.isChange && form.words.needsTextOrDocument(fileRules, fileCount)) {
            Text(TEXT_OR_DOCUMENT_NOTE, style = MaterialTheme.typography.bodyMedium)
        }
        Text(APPROVAL_HELP, style = MaterialTheme.typography.bodyMedium, color = MaterialTheme.colorScheme.onSurfaceVariant)
        if (form.isChange) {
            Text(CHANGE_WAITS_HELP, style = MaterialTheme.typography.bodyMedium, color = MaterialTheme.colorScheme.onSurfaceVariant)
        }
        Button(
            onClick = onSend,
            // Its files are not on screen while it is not known whether WordPress takes any, nor
            // whether a notice whose files are lost waits there already.
            enabled = enabled && form.words.canSave(groups, textOptional) && (fileCount + form.lost.size == 0 || fileRules != null),
            modifier = Modifier
                .fillMaxWidth()
                .heightIn(min = Dimens.buttonHeight)
                .testTag(SEND_FOR_APPROVAL_BUTTON_TAG),
        ) {
            Text(
                when {
                    sending -> "Sending…"
                    readingFiles -> "Adding files…"
                    else -> "Send for approval"
                },
            )
        }
        OutlinedButton(
            onClick = onCancel,
            enabled = enabled,
            modifier = Modifier
                .fillMaxWidth()
                .heightIn(min = Dimens.buttonHeight),
        ) { Text("Cancel") }
    }
}

/** It can come while the person writes, so a screen reader says it. */
@Composable
internal fun NoteThatCame(text: String) {
    Text(
        text,
        style = MaterialTheme.typography.bodyMedium,
        modifier = Modifier.semantics { liveRegion = LiveRegionMode.Polite },
    )
}

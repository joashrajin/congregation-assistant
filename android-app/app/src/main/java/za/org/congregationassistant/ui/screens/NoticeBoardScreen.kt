package za.org.congregationassistant.ui.screens

import androidx.compose.foundation.layout.Arrangement
import androidx.compose.foundation.layout.Column
import androidx.compose.foundation.layout.PaddingValues
import androidx.compose.foundation.layout.fillMaxSize
import androidx.compose.foundation.layout.fillMaxWidth
import androidx.compose.foundation.layout.heightIn
import androidx.compose.foundation.lazy.LazyColumn
import androidx.compose.foundation.lazy.rememberLazyListState
import androidx.compose.material3.Button
import androidx.compose.material3.MaterialTheme
import androidx.compose.material3.OutlinedButton
import androidx.compose.material3.Text
import androidx.compose.runtime.Composable
import androidx.compose.runtime.LaunchedEffect
import androidx.compose.runtime.MutableState
import androidx.compose.runtime.getValue
import androidx.compose.runtime.mutableStateOf
import androidx.compose.runtime.remember
import androidx.compose.runtime.rememberUpdatedState
import androidx.compose.runtime.saveable.rememberSaveable
import androidx.compose.runtime.setValue
import androidx.compose.runtime.snapshotFlow
import androidx.compose.ui.Modifier
import androidx.compose.ui.platform.testTag
import kotlinx.coroutines.flow.first
import za.org.congregationassistant.data.CongregationMessages
import za.org.congregationassistant.data.NoticeAttachment
import za.org.congregationassistant.ui.NoticeApprovals
import za.org.congregationassistant.ui.NoticeFileError
import za.org.congregationassistant.ui.TappedNotices
import za.org.congregationassistant.ui.components.AppPullToRefreshBox
import za.org.congregationassistant.ui.components.SectionHeading
import za.org.congregationassistant.ui.theme.Dimens

internal const val NOTICES_NOT_LOADED_MESSAGE =
    "The notices could not be loaded. Check your connection and try again."

/**
 * Whether what was answered is folded out: at first while something of theirs has to be corrected, so
 * that whoever comes from the alert sees it, then as they [fold]ed it until there is [another][toRevise] one.
 */
internal fun answersOpen(fold: Boolean?, seen: List<String>, toRevise: List<String>): Boolean =
    if (fold != null && seen.containsAll(toRevise)) fold else toRevise.isNotEmpty()

/**
 * More > Notice board for everyone who doesn't post on it: every notice for this person, opened
 * before or not, in WordPress's order (pinned first). An elder and the Service Overseer also write
 * notices here, and changes to those that are up, which the Coordinator or Secretary approves
 * ([approvals]); those two have [SendMessageScreen] there.
 */
@Composable
internal fun NoticeBoardScreen(
    messages: CongregationMessages?,
    loading: Boolean,
    onRefresh: () -> Unit,
    onOpenFile: (String, NoticeAttachment) -> Unit,
    openingFile: String?,
    fileError: NoticeFileError? = null,
    onClearFileError: () -> Unit = {},
    /** The notices opened on this phone, by id. */
    openedNoticeIds: Set<String>,
    /** A notice was opened here, or marked as read, by its id. */
    onOpenNotice: (String) -> Unit,
    /** The notices are the copy saved on this phone, which leaves some out. */
    savedCopy: Boolean = false,
    /** A tapped notification told of a notice: it is brought into view once it has been read. */
    tappedNotices: TappedNotices = TappedNotices.NONE,
    /** That is done, or the board stays as it is because the person has used it meanwhile. */
    onTappedNoticesShown: () -> Unit = {},
    /** What this person sent for approval; null for everyone who writes no notices, and beside an older plugin. */
    approvals: NoticeApprovals? = null,
    approvalActions: NoticeApprovalActions = NoticeApprovalActions(),
    /**
     * What is written and not sent, the open one last. The app keeps it while another screen is
     * open: a notice may still be on its way to WordPress then, and not arrive.
     */
    writing: MutableState<List<ProposalForm>> = rememberProposalForms(),
) {
    var forms by writing
    var formOpened by remember { mutableStateOf(false) }
    var confirmDiscard by rememberSaveable { mutableStateOf(false) }
    // How the person folded what was answered, null until they do, and which of theirs were not approved then.
    var answersFold by rememberSaveable { mutableStateOf<Boolean?>(null) }
    var answersSeen by rememberSaveable { mutableStateOf(emptyList<String>()) }
    val answersToRevise = approvals?.list?.answersToRevise().orEmpty()
    val answersOpen = answersOpen(answersFold, answersSeen, answersToRevise)
    var filterCategory by rememberSaveable { mutableStateOf("all") }
    var openNotice by rememberSaveable { mutableStateOf<String?>(null) }
    val listState = rememberLazyListState()
    val approvalRows = noticeApprovalRows(approvals)

    // The form is the first thing on the board: it comes into view as it opens.
    fun openForm(form: ProposalForm) {
        forms = forms.opening(form)
        listState.requestScrollToItem(0)
        formOpened = true
    }
    LaunchedEffect(approvals, messages) {
        if (approvals == null) return@LaunchedEffect
        forms = forms.beside(approvals, messages?.messages.orEmpty())
        if (approvals.takenBack.isNotEmpty()) {
            approvals.takenBack.forEach { openForm(ProposalForm.of(it)) }
            approvalActions.onTakenBackShown()
        }
    }

    // As on a phone that posts notices (SendMessageScreen): the one that is open in full closes, so
    // that the new one can be seen, but not under someone who scrolls or opens one while it is read.
    var usedSinceTap by remember { mutableStateOf(false) }
    val noticesShown by rememberUpdatedState(onTappedNoticesShown)
    LaunchedEffect(tappedNotices) {
        when (tappedNotices) {
            TappedNotices.NONE -> Unit
            TappedNotices.READING -> {
                usedSinceTap = false
                snapshotFlow { listState.isScrollInProgress }.first { it }
                usedSinceTap = true
            }
            TappedNotices.READ -> {
                if (!usedSinceTap && forms.isEmpty()) {
                    openNotice = null
                    // The new one may be of another category than the one chosen.
                    filterCategory = "all"
                    // After what waits for approval, if there is any.
                    listState.requestScrollToItem(if (approvalRows.isEmpty()) 0 else approvalRows.size + 1)
                }
                noticesShown()
            }
        }
    }

    AppPullToRefreshBox(
        isRefreshing = loading,
        onRefresh = { if (!loading) onRefresh() },
        modifier = Modifier
            .fillMaxSize()
            .testTag(MESSAGES_PULL_TO_REFRESH_TAG),
    ) {
        LazyColumn(
            state = listState,
            modifier = Modifier.fillMaxSize(),
            contentPadding = PaddingValues(
                horizontal = Dimens.screenPadding,
                vertical = Dimens.screenPaddingVertical,
            ),
            verticalArrangement = Arrangement.spacedBy(Dimens.listSpacing),
        ) {
            if (messages == null && !loading) {
                item {
                    Column(verticalArrangement = Arrangement.spacedBy(Dimens.itemSpacing)) {
                        Text(NOTICES_NOT_LOADED_MESSAGE, style = MaterialTheme.typography.bodyLarge)
                        OutlinedButton(
                            onClick = onRefresh,
                            modifier = Modifier
                                .fillMaxWidth()
                                .heightIn(min = Dimens.buttonHeight),
                        ) { Text("Try again") }
                    }
                }
                return@LazyColumn
            }
            if (approvals != null) {
                item(key = "write-notice") {
                    val form = forms.withFiles(approvals.files).lastOrNull()
                    if (form == null) {
                        Button(
                            onClick = { openForm(ProposalForm()) },
                            enabled = !approvals.saving,
                            modifier = Modifier
                                .fillMaxWidth()
                                .heightIn(min = Dimens.buttonHeight)
                                .testTag(WRITE_NOTICE_BUTTON_TAG),
                        ) { Text("Write a notice") }
                    } else {
                        NoticeProposalFormCard(
                            form = form,
                            onForm = { forms = forms.dropLast(1) + it },
                            groups = approvals.list?.groups.orEmpty(),
                            notice = messages?.messages?.firstOrNull { it.id == form.words.editingId },
                            textOptionalWithFile = messages?.textOptional == true,
                            fileRules = approvals.list?.fileLimits,
                            onAddFiles = { picked -> approvalActions.onAddFiles(picked, form.id, form.kept.map { it.byteSize }) },
                            onDropFile = { approvalActions.onDropFile(form.id, it) },
                            readingFiles = approvals.readingFiles,
                            enabled = !approvals.saving && !approvals.readingFiles,
                            sending = approvals.saving && approvals.takingBack == null,
                            onSend = {
                                val draft = form.draft()
                                val attempt = form.attempt.sending(draft)
                                forms = forms.dropLast(1) + form.copy(attempt = attempt)
                                approvalActions.onSend(attempt, draft, form.words.editingId)
                            },
                            onCancel = { if (form.holdsWords) confirmDiscard = true else forms = forms.dropLast(1) },
                            takesFocus = formOpened,
                            onFocusTaken = { formOpened = false },
                            openingFile = openingFile,
                            onOpenFile = approvalActions.onOpenFile,
                        )
                    }
                }
                noticeApprovalItems(
                    rows = approvalRows,
                    approvals = approvals,
                    actions = approvalActions,
                    onRevise = { answered, sent ->
                        // From the same list as the text, so what was changed since is refused, not written over.
                        openForm(ProposalForm.of(answered, sent, sent.noticeId?.let { approvals.list?.revisions?.get(it) }))
                    },
                    // Nobody answers them here: who approves notices also posts them, on the other screen.
                    onAsk = { _, _ -> },
                    openingFile = openingFile,
                    answersOpen = answersOpen,
                    onToggleAnswers = {
                        answersFold = !answersOpen
                        answersSeen = answersToRevise
                    },
                    notices = messages?.messages.orEmpty(),
                    onOpenNoticeFile = onOpenFile,
                )
                if (approvalRows.isNotEmpty()) item(key = "showing-now") { SectionHeading("Showing now") }
            }
            val changesWaiting = approvals?.list?.changesWaiting().orEmpty()
            // Nothing here about an older plugin: WordPress tells only those who post whether it takes a notice.
            noticeBoardItems(messages, loading, savedCopy, filterCategory, onFilter = { filterCategory = it }) { message ->
                CongregationMessageCard(
                    message = message,
                    openingFile = openingFile,
                    onOpenInFull = {
                        onClearFileError()
                        openNotice = message.id
                        if (tappedNotices == TappedNotices.READING) usedSinceTap = true
                    },
                    onOpen = { onOpenNotice(message.id) },
                    read = (message.id in openedNoticeIds).takeUnless { message.mine },
                    actionEnabled = approvals?.saving != true,
                    // Any that is on this board, once its text here is known to be the latest.
                    onEdit = approvals?.revisions?.get(message.id)?.takeUnless { message.id in changesWaiting }?.let { revision ->
                        { openForm(ProposalForm.of(message, revision)) }
                    },
                    editLabel = "Change",
                    showsUntil = true,
                    note = CHANGE_WAITS_NOTE.takeIf { message.id in changesWaiting },
                )
            }
        }
    }

    ForgetNoticeThatIsGone(openNotice, messages, savedCopy) { openNotice = null }
    NoticeOpenInFull(
        notice = messages?.messages?.firstOrNull { it.id == openNotice },
        openingFile = openingFile,
        fileError = fileError,
        onOpenFile = onOpenFile,
        onClose = {
            openNotice = null
            onClearFileError()
        },
    )
    if (confirmDiscard) {
        NoticeQuestion(
            title = "Discard what you wrote?",
            text = if (forms.lastOrNull()?.revisionOf != null) "What you sent before stays under “Answered”." else "It was not sent for approval.",
            confirm = "Discard",
            cancel = "Keep writing",
            onConfirm = { forms = forms.dropLast(1) },
            onDismiss = { confirmDiscard = false },
        )
    }
}

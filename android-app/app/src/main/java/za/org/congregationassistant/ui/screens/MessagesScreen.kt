package za.org.congregationassistant.ui.screens

import android.net.Uri
import android.text.format.DateFormat
import androidx.activity.compose.rememberLauncherForActivityResult
import androidx.activity.result.contract.ActivityResultContracts
import androidx.compose.foundation.focusable
import androidx.compose.foundation.layout.Arrangement
import androidx.compose.foundation.layout.Column
import androidx.compose.foundation.layout.FlowRow
import androidx.compose.foundation.layout.PaddingValues
import androidx.compose.foundation.layout.fillMaxSize
import androidx.compose.foundation.layout.fillMaxWidth
import androidx.compose.foundation.layout.heightIn
import androidx.compose.foundation.lazy.LazyColumn
import androidx.compose.foundation.lazy.LazyListScope
import androidx.compose.foundation.lazy.items
import androidx.compose.foundation.lazy.rememberLazyListState
import androidx.compose.foundation.rememberScrollState
import androidx.compose.foundation.verticalScroll
import androidx.compose.material3.AlertDialog
import androidx.compose.material3.Button
import androidx.compose.material3.FilterChip
import androidx.compose.material3.MaterialTheme
import androidx.compose.material3.OutlinedButton
import androidx.compose.material3.OutlinedTextField
import androidx.compose.material3.Text
import androidx.compose.material3.TextButton
import androidx.compose.runtime.Composable
import androidx.compose.runtime.LaunchedEffect
import androidx.compose.runtime.MutableState
import androidx.compose.runtime.getValue
import androidx.compose.runtime.mutableStateOf
import androidx.compose.runtime.remember
import androidx.compose.runtime.rememberCoroutineScope
import androidx.compose.runtime.rememberUpdatedState
import androidx.compose.runtime.saveable.Saver
import androidx.compose.runtime.saveable.listSaver
import androidx.compose.runtime.saveable.rememberSaveable
import androidx.compose.runtime.setValue
import androidx.compose.runtime.snapshotFlow
import androidx.compose.runtime.withFrameNanos
import androidx.compose.ui.Alignment
import androidx.compose.ui.Modifier
import androidx.compose.ui.focus.FocusRequester
import androidx.compose.ui.focus.focusRequester
import androidx.compose.ui.focus.onFocusChanged
import androidx.compose.ui.platform.LocalContext
import androidx.compose.ui.platform.testTag
import androidx.compose.ui.semantics.contentDescription
import androidx.compose.ui.semantics.heading
import androidx.compose.ui.semantics.semantics
import androidx.compose.ui.semantics.stateDescription
import java.time.ZoneId
import java.time.format.DateTimeFormatter
import java.util.Locale
import kotlin.coroutines.cancellation.CancellationException
import kotlinx.coroutines.currentCoroutineContext
import kotlinx.coroutines.ensureActive
import kotlinx.coroutines.flow.first
import kotlinx.coroutines.launch
import za.org.congregationassistant.data.CongregationMessage
import za.org.congregationassistant.data.CongregationMessages
import za.org.congregationassistant.data.MAX_CONGREGATION_MESSAGE_CHARS
import za.org.congregationassistant.data.MAX_CONGREGATION_MESSAGE_TITLE_CHARS
import za.org.congregationassistant.data.NOTICE_FILE_TYPES
import za.org.congregationassistant.data.NoticeAttachment
import za.org.congregationassistant.data.NoticeDraft
import za.org.congregationassistant.data.NoticeFile
import za.org.congregationassistant.data.NoticeFileRules
import za.org.congregationassistant.data.NoticeGroupOption
import za.org.congregationassistant.ui.MESSAGES_UPDATE_MESSAGE
import za.org.congregationassistant.ui.NoticeApprovals
import za.org.congregationassistant.ui.NoticeFileError
import za.org.congregationassistant.ui.TappedNotices
import za.org.congregationassistant.ui.components.AppCard
import za.org.congregationassistant.ui.components.AppPullToRefreshBox
import za.org.congregationassistant.ui.components.CheckboxRow
import za.org.congregationassistant.ui.components.InfoPanel
import za.org.congregationassistant.ui.components.InfoPanelSeverity
import za.org.congregationassistant.ui.components.SectionHeading
import za.org.congregationassistant.ui.megabytes
import za.org.congregationassistant.ui.theme.Dimens
import za.org.congregationassistant.ui.wordPressUtcTime

internal const val MESSAGES_PULL_TO_REFRESH_TAG = "messages-pull-to-refresh"
internal const val MESSAGE_FIELD_TAG = "message-field"
internal const val NOTICE_TITLE_FIELD_TAG = "notice-title-field"
internal const val SEND_MESSAGE_BUTTON_TAG = "send-message-button"

private val NOTICE_CATEGORY_LABELS = linkedMapOf(
    "general" to "General",
    "letters" to "Letters",
    "accounts" to "Accounts",
    "schedules" to "Schedules",
    "field_service" to "Field service",
)

private val NOTICE_AUDIENCE_LABELS = linkedMapOf(
    "all" to "All publishers",
    "elders" to "Elders",
    "ministerial_servants" to "Ministerial servants",
    "pioneers" to "Pioneers",
    "group" to "Field service group",
)

private val NOTICE_EXPIRY_OPTIONS = listOf(7, 14, 30, 90, 180, 365)

/** How long a notice shows unless other days are chosen. */
internal const val DEFAULT_NOTICE_DAYS = 30

/** A longer notice shows only its start on its card. */
private const val NOTICE_PREVIEW_CHARS = 280

internal fun noticeCategoryLabel(category: String): String =
    NOTICE_CATEGORY_LABELS[category] ?: "General"

internal fun noticeAudienceLabel(audienceType: String): String =
    NOTICE_AUDIENCE_LABELS[audienceType] ?: NOTICE_AUDIENCE_LABELS.getValue("elders")

internal fun noticePreview(body: String): String {
    if (body.length <= NOTICE_PREVIEW_CHARS) return body
    val start = body.take(NOTICE_PREVIEW_CHARS)
    // Never half of a character that takes two, such as an emoji.
    return (if (start.last().isHighSurrogate()) start.dropLast(1) else start).trimEnd() + "…"
}

internal fun formatAttachmentSize(bytes: Long): String = when {
    bytes >= 1024L * 1024L -> String.format(Locale.getDefault(), "%.1f MB", bytes / (1024.0 * 1024.0))
    bytes >= 1024L -> "${maxOf(1L, (bytes + 512L) / 1024L)} KB"
    else -> "$bytes B"
}

/** What is typed for one notice: a new one, or a change to [editingId]. */
internal data class NoticeForm(
    val editingId: String? = null,
    val title: String = "",
    val text: String = "",
    val category: String = "general",
    val audienceType: String = "all",
    val audienceGroupId: Int? = null,
    val isPinned: Boolean = false,
    val isStanding: Boolean = false,
    /** Null keeps the end date the notice has. */
    val expiryDays: Int? = DEFAULT_NOTICE_DAYS,
    /** The pin the notice being changed has: the box is saved only when it was changed in the form. */
    val wasPinned: Boolean? = null,
    /** The notice as the form opened it; see [CongregationMessage.revision]. */
    val revision: String? = null,
    /** A changed pin was sent once: from then on the box is always sent, as WordPress may have saved it although its answer was lost. */
    val pinSent: Boolean = false,
) {
    val titleLength: Int get() = title.trim().let { it.codePointCount(0, it.length) }
    val textLength: Int get() = text.trim().let { it.codePointCount(0, it.length) }

    /**
     * [groups]' ids: a notice for a group that is gone has to be given another one. [textOptional]: it has
     * a file, and WordPress takes it without a text.
     */
    fun canSave(groups: List<NoticeGroupOption>, textOptional: Boolean = false): Boolean =
        titleLength in 1..MAX_CONGREGATION_MESSAGE_TITLE_CHARS &&
            textLength in (if (textOptional) 0 else 1)..MAX_CONGREGATION_MESSAGE_CHARS &&
            (audienceType != "group" || groups.any { it.id == audienceGroupId })

    /** It has a title but neither a text nor a file ([fileCount]), and either would do by these [rules]. */
    fun needsTextOrDocument(rules: NoticeFileRules?, fileCount: Int): Boolean =
        rules != null && rules.textOptional && rules.attachmentsEnabled && fileCount == 0 && titleLength > 0 && textLength == 0

    fun audienceText(groups: List<NoticeGroupOption>): String =
        if (audienceType == "group") {
            groups.firstOrNull { it.id == audienceGroupId }?.label ?: "a field service group"
        } else {
            NOTICE_AUDIENCE_LABELS.getValue(audienceType)
        }

    fun draft() = NoticeDraft(
        title = title.trim(),
        body = text.trim(),
        category = category,
        isPinned = isPinned.takeIf { pinSent || it != wasPinned },
        isStanding = isStanding,
        expiryDays = expiryDays,
        audienceType = audienceType,
        audienceGroupId = audienceGroupId,
        revision = revision,
    )

    /** After the form was sent; see [pinSent]. */
    fun sent(): NoticeForm = copy(pinSent = pinSent || isPinned != wasPinned)

    /** The notice being changed was pinned or unpinned meanwhile, here or by someone else: the box shows it. */
    fun withPin(pinned: Boolean): NoticeForm =
        if (editingId == null || pinned == wasPinned) this else copy(isPinned = pinned, wasPinned = pinned)

    companion object {
        /** A change to [message] keeps its end date unless another one is chosen. */
        fun of(message: CongregationMessage) = NoticeForm(
            editingId = message.id,
            title = message.title,
            text = message.body,
            category = message.category,
            audienceType = message.audienceType,
            audienceGroupId = message.audienceGroupId,
            isPinned = message.isPinned,
            isStanding = message.isStanding,
            expiryDays = if (message.isStanding) DEFAULT_NOTICE_DAYS else null,
            wasPinned = message.isPinned,
            revision = message.revision,
        )

        val Saver: Saver<NoticeForm, Any> = listSaver(
            save = {
                listOf(
                    it.editingId, it.title, it.text, it.category, it.audienceType, it.audienceGroupId,
                    it.isPinned, it.isStanding, it.expiryDays, it.wasPinned, it.revision, it.pinSent,
                )
            },
            restore = {
                NoticeForm(
                    it[0] as String?, it[1] as String, it[2] as String, it[3] as String, it[4] as String,
                    it[5] as Int?, it[6] as Boolean, it[7] as Boolean, it[8] as Int?, it[9] as Boolean?, it[10] as String?,
                    it[11] as Boolean,
                )
            },
        )
    }
}

/**
 * More > Notice board, for the Coordinator and Secretary: answer the notices that elders and the
 * Service Overseer sent for approval, post a notice, change it, add files, pin it and turn it off.
 * Answering, posting and turning off ask first, so nothing goes out or away by mistake.
 */
@Composable
internal fun SendMessageScreen(
    messages: CongregationMessages?,
    loading: Boolean,
    sending: Boolean,
    onRefresh: () -> Unit,
    /** With the files that go with it. */
    onPost: (NoticeDraft, List<NoticeFile>) -> Unit,
    onChange: (String, NoticeDraft) -> Unit,
    onSetPinned: (String, Boolean) -> Unit,
    onTurnOff: (String) -> Unit,
    /** The files that post with the new notice. */
    files: List<NoticeFile>,
    /** The picked files, and the showing notice they are for with its revision; null for the new one. */
    onAddFiles: (List<Uri>, String?, String?) -> Unit,
    onDropFile: (NoticeFile) -> Unit,
    onRemoveFile: (String, String) -> Unit,
    onOpenFile: (String, NoticeAttachment) -> Unit,
    openingFile: String?,
    fileError: NoticeFileError? = null,
    onClearFileError: () -> Unit = {},
    /** The notices opened on this phone, by id. */
    openedNoticeIds: Set<String>,
    /** A notice was opened here, or marked as read, by its id. */
    onOpenNotice: (String) -> Unit = {},
    /** The notices are the copy saved on this phone, which leaves some out. */
    savedCopy: Boolean = false,
    /** A tapped notification told of a notice: the notices, which are under the form, come into view once read. */
    tappedNotices: TappedNotices = TappedNotices.NONE,
    /** They have come into view, or stay where they are because the person writes or scrolls here. */
    onTappedNoticesShown: () -> Unit = {},
    /** What waits for this person's answer; null beside a plugin from before that. */
    approvals: NoticeApprovals? = null,
    approvalActions: NoticeApprovalActions = NoticeApprovalActions(),
    /** What is typed and not sent; the app keeps it, with [files], while another screen is open. */
    writing: MutableState<NoticeForms>,
) {
    var forms by writing
    val form = forms.open
    /** The open form is a change whose notice has gone. The files that wait are for the other new notice, under it. */
    val noticeGone = forms.edit?.noticeGone == true
    var confirmDiscard by rememberSaveable { mutableStateOf(false) }
    var filterCategory by rememberSaveable { mutableStateOf("all") }
    var confirmSend by rememberSaveable { mutableStateOf(false) }
    var confirmTurnOff by rememberSaveable { mutableStateOf<String?>(null) }
    var confirmRemoveFile by rememberSaveable { mutableStateOf<String?>(null) }
    var openNotice by rememberSaveable { mutableStateOf<String?>(null) }
    var askAbout by rememberSaveable { mutableStateOf<String?>(null) }
    var askApprove by rememberSaveable { mutableStateOf(false) }
    var answersOpen by rememberSaveable { mutableStateOf(false) }
    val listState = rememberLazyListState()
    val scope = rememberCoroutineScope()
    val approvalRows = noticeApprovalRows(approvals)
    /** Where "Showing now" stands in the list: after what waits, and after the form. */
    val showingNowItem by rememberUpdatedState(approvalRows.size + 1)

    // Why one was not approved is kept until that answer is given, here or on another phone.
    LaunchedEffect(approvals?.list) {
        approvals?.list?.let { list -> forms = forms.withReasonsFor(list.waiting.map { it.id }) }
    }

    // The notices a tapped notification told of come into view once, never under someone who has
    // written something, or who scrolls, goes to the form or opens a notice while they are read.
    // "Showing now" takes the focus, which TalkBack and a keyboard follow, so they go on with the
    // notices.
    var formFocused by remember { mutableStateOf(false) }
    var usedSinceTap by remember { mutableStateOf(false) }
    var showingNowFocused by remember { mutableStateOf(false) }
    val showingNowFocus = remember { FocusRequester() }
    val noticesShown by rememberUpdatedState(onTappedNoticesShown)
    LaunchedEffect(tappedNotices) {
        when (tappedNotices) {
            TappedNotices.NONE -> Unit
            TappedNotices.READING -> {
                usedSinceTap = false
                val focusedBefore = formFocused
                snapshotFlow { listState.isScrollInProgress || (formFocused && !focusedBefore) }.first { it }
                usedSinceTap = true
            }
            TappedNotices.READ -> {
                if (!usedSinceTap && form == NoticeForm() && files.isEmpty()) {
                    try {
                        snapshotFlow { listState.layoutInfo.totalItemsCount }.first { it > showingNowItem }
                        // One open in full would stay in front of them.
                        openNotice = null
                        // The new one may be of another category than the one chosen.
                        filterCategory = "all"
                        listState.scrollToItem(showingNowItem)
                        showingNowFocused = true
                        // The heading can take the focus once it has been drawn so.
                        withFrameNanos { }
                        try {
                            showingNowFocus.requestFocus()
                        } catch (_: Throwable) {
                            // Focus target may no longer be attached if the screen moved away.
                        }
                    } catch (scrolled: CancellationException) {
                        // The person's own scrolling wins; the screen going is another matter.
                        currentCoroutineContext().ensureActive()
                    }
                }
                noticesShown()
            }
        }
    }

    // What waits comes after the board, above the form that is at the top of it by then: it is brought
    // into view, unless the person has written something or is further down.
    val firstApprovalRow = approvalRows.firstOrNull()?.key
    LaunchedEffect(firstApprovalRow) {
        val atTop = listState.firstVisibleItemIndex <= approvalRows.size && listState.firstVisibleItemScrollOffset == 0
        if (firstApprovalRow != null && atTop && form == NoticeForm() && files.isEmpty()) listState.requestScrollToItem(0)
    }

    val groups = messages?.groups.orEmpty()
    val editing = form.editingId?.let { id -> messages?.messages?.firstOrNull { it.id == id } }
    /** The notice as somebody else has changed it since the open change to it was started. */
    val changedMeanwhile = editing?.takeIf { !savedCopy && forms.edit?.isBehind(it) == true }
    val zone = ZoneId.systemDefault()
    /** Names and sizes of the files of the notice in the form: the ones chosen for a new one, or on the one being changed. */
    val formFiles = when {
        noticeGone -> emptyList()
        form.editingId == null -> files.map { it.fileName to it.bytes.size.toLong() }
        else -> editing?.attachments.orEmpty().map { it.fileName to it.byteSize }
    }
    val textOptional = messages?.textOptional == true && formFiles.isNotEmpty()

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
            noticeApprovalItems(
                rows = approvalRows,
                approvals = approvals,
                actions = approvalActions,
                onAsk = { id, approve ->
                    askAbout = id
                    askApprove = approve
                },
                openingFile = openingFile,
                answersOpen = answersOpen,
                onToggleAnswers = { answersOpen = !answersOpen },
                notices = messages?.messages.orEmpty(),
                onOpenNoticeFile = onOpenFile,
            )
            item(key = "notice-form") {
                if (messages != null && !messages.noticeBoard) {
                    InfoPanel(message = MESSAGES_UPDATE_MESSAGE, severity = InfoPanelSeverity.Info)
                    return@item
                }
                AppCard(modifier = Modifier.onFocusChanged { formFocused = it.hasFocus }) {
                    Text(
                        if (form.editingId != null) "Edit notice" else "New notice",
                        style = MaterialTheme.typography.titleMedium,
                        modifier = Modifier.semantics { heading() },
                    )
                    if (noticeGone) NoteThatCame(NOTICE_GONE_NOTE)
                    if (changedMeanwhile != null) {
                        NoteThatCame(NOTICE_CHANGED_BEFORE_SAVING_NOTE)
                        NoticeVersion("The notice now", noticeWords(changedMeanwhile, zone))
                    }
                    // The notice being changed may be missing from a saved copy; the waiting files are not its own.
                    val takesFiles = !noticeGone && (form.editingId == null || editing != null)
                    val filesCanBeAdded = messages?.attachmentsEnabled == true
                    val noticeFiles: @Composable () -> Unit = {
                        if (!noticeGone) NoticeFiles(
                            rules = messages,
                            enabled = !sending && takesFiles,
                            files = formFiles,
                            savedAtOnce = form.editingId != null,
                            onAdd = { onAddFiles(it, form.editingId, form.revision) },
                            onRemove = { index ->
                                if (editing != null) confirmRemoveFile = editing.attachments[index].id else onDropFile(files[index])
                            },
                            fileIds = if (editing != null) editing.attachments.map { it.id } else emptyList(),
                            openingFile = openingFile,
                            onOpen = editing?.let { notice -> { index: Int -> onOpenFile(notice.id, notice.attachments[index]) } },
                        )
                    }
                    NoticeFields(
                        form = form,
                        onForm = { forms = forms.typed(it) },
                        enabled = !sending,
                        groups = groups,
                        keepsEnd = editing?.takeIf { !it.isStanding }?.let { noticeDate(it.expiresAt, zone) }?.let { "Until $it" },
                        textOptional = textOptional,
                        files = { if (filesCanBeAdded) noticeFiles() },
                    )
                    if (!filesCanBeAdded) noticeFiles()
                    if (takesFiles && form.needsTextOrDocument(messages, formFiles.size)) {
                        Text(TEXT_OR_DOCUMENT_NOTE, style = MaterialTheme.typography.bodyMedium)
                    }
                    Button(
                        onClick = { confirmSend = true },
                        enabled = !sending && messages != null && form.canSave(groups, textOptional),
                        modifier = Modifier
                            .fillMaxWidth()
                            .heightIn(min = Dimens.buttonHeight)
                            .testTag(SEND_MESSAGE_BUTTON_TAG),
                    ) {
                        Text(
                            when {
                                sending -> "Saving…"
                                form.editingId != null -> "Save changes"
                                else -> "Post notice"
                            },
                        )
                    }
                    if (forms.edit != null) {
                        OutlinedButton(
                            onClick = { if (forms.edit?.isChanged == true) confirmDiscard = true else forms = forms.closed() },
                            enabled = !sending,
                            modifier = Modifier
                                .fillMaxWidth()
                                .heightIn(min = Dimens.buttonHeight),
                        ) {
                            Text("Cancel")
                        }
                    }
                }
            }
            item(key = "showing-now") {
                SectionHeading(
                    "Showing now",
                    modifier = if (showingNowFocused) Modifier.focusRequester(showingNowFocus).focusable() else Modifier,
                )
            }
            // A plugin from before the notice board can only turn a message off.
            val canChange = messages?.noticeBoard == true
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
                    actionLabel = "Turn off",
                    actionEnabled = !sending,
                    onAction = { confirmTurnOff = message.id },
                    onTogglePin = { onSetPinned(message.id, !message.isPinned) }.takeIf { canChange },
                    onEdit = {
                        forms = forms.opening(message)
                        scope.launch { listState.animateScrollToItem(approvalRows.size) }
                        Unit
                    }.takeIf { canChange },
                    showsUntil = true,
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

    askAbout?.let { id ->
        // Answered or taken back from another phone meanwhile, or out of date, which can't be approved:
        // there is nothing left to ask.
        val item = approvals?.list?.waiting?.firstOrNull { it.id == id && !(askApprove && it.outdated) }
        if (item == null) {
            LaunchedEffect(id) { askAbout = null }
        } else {
            val reasonMaxChars = approvals.list.reasonMaxChars
            if (askApprove || reasonMaxChars == null) {
                NoticeDecisionQuestion(
                    item = item,
                    approve = askApprove,
                    onConfirm = { approvalActions.onDecide(id, askApprove, null) },
                    onDismiss = { askAbout = null },
                )
            } else {
                NotApprovedDialog(
                    item = item,
                    reason = forms.reasons[id].orEmpty(),
                    onReason = { forms = forms.withReason(id, it) },
                    maxChars = reasonMaxChars,
                    onConfirm = { reason -> approvalActions.onDecide(id, false, reason.takeIf(String::isNotEmpty)) },
                    onDismiss = { askAbout = null },
                )
            }
        }
    }

    if (confirmSend) {
        val editingId = form.editingId
        NoticeQuestion(
            title = if (editingId != null) "Save this change?" else "Post this notice?",
            text = if (editingId != null) {
                "“${form.title.trim()}” shows to: ${form.audienceText(groups)}. No new notification is sent." +
                    if (changedMeanwhile != null) "\n\n$NOTICE_CHANGED_BEFORE_SAVING_NOTE" else ""
            } else {
                "“${form.title.trim()}” goes to: ${form.audienceText(groups)}. Their connected phones get a notification." +
                    if (files.isEmpty() || noticeGone) "" else "\n\nFiles: ${files.joinToString { it.fileName }}"
            },
            confirm = if (editingId != null) "Save" else "Post",
            cancel = "Cancel",
            onConfirm = {
                if (editingId != null) {
                    // They were shown what it says by now, and that it goes.
                    onChange(editingId, form.draft().let { if (changedMeanwhile != null) it.copy(revision = changedMeanwhile.revision) else it })
                    forms = forms.typed(form.sent())
                } else {
                    onPost(form.draft(), if (noticeGone) emptyList() else files)
                }
            },
            onDismiss = { confirmSend = false },
        )
    }

    if (confirmDiscard) {
        NoticeQuestion(
            title = "Discard your changes?",
            text = if (noticeGone) "The notice is no longer on the board, so this text is only here." else "The notice stays as it is.",
            confirm = "Discard changes",
            cancel = "Keep editing",
            onConfirm = { forms = forms.closed() },
            onDismiss = { confirmDiscard = false },
        )
    }

    confirmTurnOff?.let { id ->
        NoticeQuestion(
            title = "Turn off this notice?",
            text = "It stops showing for everyone and can’t be turned back on." +
                if (forms.edits.any { it.noticeId == id && it.isChanged }) " The changes you have not saved go too." else "",
            confirm = "Turn off",
            cancel = "Keep showing",
            onConfirm = {
                forms = forms.turningOff(id)
                onTurnOff(id)
            },
            onDismiss = { confirmTurnOff = null },
        )
    }

    confirmRemoveFile?.let { fileId ->
        val name = editing?.attachments?.firstOrNull { it.id == fileId }?.fileName
        NoticeQuestion(
            title = "Remove this file?",
            text = "“${name ?: "The file"}” is deleted from the notice.",
            confirm = "Remove",
            cancel = "Keep it",
            onConfirm = { form.editingId?.let { onRemoveFile(it, fileId) } },
            onDismiss = { confirmRemoveFile = null },
        )
    }
}

@Composable
internal fun NoticeFields(
    form: NoticeForm,
    onForm: (NoticeForm) -> Unit,
    enabled: Boolean,
    groups: List<NoticeGroupOption>,
    /** What the choice to keep the end date is called, for a notice being changed that has one. */
    keepsEnd: String?,
    /** It is sent for approval: the days count from then, and the pin belongs to who approves it. */
    forApproval: Boolean = false,
    /** See [NoticeForm.canSave]. */
    textOptional: Boolean = false,
    /** Its document, right under the title: with one, the text may stay empty. */
    files: @Composable () -> Unit = {},
) {
    OutlinedTextField(
        value = form.title,
        onValueChange = { onForm(form.copy(title = it.replace('\n', ' ').take(MAX_CONGREGATION_MESSAGE_TITLE_CHARS * 2))) },
        enabled = enabled,
        singleLine = true,
        label = { Text("Title") },
        isError = form.titleLength > MAX_CONGREGATION_MESSAGE_TITLE_CHARS,
        supportingText = { Text("${form.titleLength} of $MAX_CONGREGATION_MESSAGE_TITLE_CHARS characters") },
        modifier = Modifier
            .fillMaxWidth()
            .testTag(NOTICE_TITLE_FIELD_TAG),
    )
    files()
    OutlinedTextField(
        value = form.text,
        onValueChange = { onForm(form.copy(text = it.take(MAX_MESSAGE_FIELD_CHARS))) },
        enabled = enabled,
        label = { Text(if (textOptional) "Text (optional)" else "Notice") },
        minLines = 4,
        isError = form.textLength > MAX_CONGREGATION_MESSAGE_CHARS,
        supportingText = { Text("${form.textLength} of $MAX_CONGREGATION_MESSAGE_CHARS characters") },
        modifier = Modifier
            .fillMaxWidth()
            .testTag(MESSAGE_FIELD_TAG),
    )
    Text("Category", style = MaterialTheme.typography.labelLarge)
    ChoiceChips(NOTICE_CATEGORY_LABELS, form.category, enabled) { onForm(form.copy(category = it)) }
    Text("Who sees it", style = MaterialTheme.typography.labelLarge)
    ChoiceChips(
        choices = if (groups.isEmpty()) NOTICE_AUDIENCE_LABELS - "group" else NOTICE_AUDIENCE_LABELS,
        selected = form.audienceType,
        enabled = enabled,
    ) { onForm(form.copy(audienceType = it)) }
    if (form.audienceType == "group") {
        Text("Field service group", style = MaterialTheme.typography.labelLarge)
        ChoiceChips(groups.associate { it.id to it.label }, form.audienceGroupId, enabled) {
            onForm(form.copy(audienceGroupId = it))
        }
    }
    CheckboxRow(
        title = "Shows until it is turned off",
        checked = form.isStanding,
        enabled = enabled,
        onCheckedChange = { onForm(form.copy(isStanding = it)) },
        contentPadding = PaddingValues(vertical = Dimens.spaceSm),
    )
    if (!form.isStanding) {
        Text("How long it shows", style = MaterialTheme.typography.labelLarge)
        // The web app and WordPress have other days too, which a notice that was taken back may have.
        val days = (NOTICE_EXPIRY_OPTIONS + listOfNotNull(form.expiryDays)).distinct().sorted().associate { (it as Int?) to "$it days" }
        ChoiceChips(
            choices = if (keepsEnd != null) mapOf<Int?, String>(null to keepsEnd) + days else days,
            selected = form.expiryDays,
            enabled = enabled,
        ) { onForm(form.copy(expiryDays = it)) }
        if (forApproval && form.expiryDays != null) {
            Text(
                "The days count from the day it is approved.",
                style = MaterialTheme.typography.bodyMedium,
                color = MaterialTheme.colorScheme.onSurfaceVariant,
            )
        }
    }
    if (forApproval) return
    CheckboxRow(
        title = "Pin to the top",
        checked = form.isPinned,
        enabled = enabled,
        onCheckedChange = { onForm(form.copy(isPinned = it)) },
        contentPadding = PaddingValues(vertical = Dimens.spaceSm),
    )
    Text(PINNED_NOTICE_HELP, style = MaterialTheme.typography.bodyMedium, color = MaterialTheme.colorScheme.onSurfaceVariant)
}

/** Above the button that posts, while it can't be pressed for this. */
internal const val TEXT_OR_DOCUMENT_NOTE = "Write the text, or add a document or picture."

internal const val NOTICE_CHANGED_BEFORE_SAVING_NOTE =
    "Someone changed this notice after you opened it. Saving puts your version in its place."

/** What to say once a notice is pinned or unpinned: one is pinned at a time, so it takes the place of another. */
internal fun noticePinnedText(board: List<CongregationMessage>, noticeId: String, pinned: Boolean): String {
    if (!pinned) return "Notice unpinned."
    val other = board.firstOrNull { it.isPinned && it.id != noticeId } ?: return "Notice pinned."
    return "Notice pinned in place of “${other.title.ifBlank { "the other one" }}”."
}

/** Under the box that pins a notice, here and in WordPress. */
internal const val PINNED_NOTICE_HELP = "The pinned notice stands open at the top of the Overview, until you unpin it or it ends. " +
    "Only one can be pinned: pinning this one unpins the other."

internal fun noticeFilesHelp(rules: NoticeFileRules, savedAtOnce: Boolean): String = listOfNotNull(
    "A PDF or a picture.",
    "With a file, the text is optional.".takeIf { rules.textOptional },
    "Up to ${rules.maxAttachments} files, ${megabytes(rules.attachmentMaxBytes)} each, " +
        "${megabytes(rules.attachmentMaxTotalBytes)} together.",
    "They are added and removed at once, without Save changes.".takeIf { savedAtOnce },
).joinToString(" ")

/** The files of the notice in the form: name and size, an optional way to open, a way to take each off, and a way to add more. */
@Composable
internal fun NoticeFiles(
    rules: NoticeFileRules?,
    enabled: Boolean,
    files: List<Pair<String, Long>>,
    savedAtOnce: Boolean,
    onAdd: (List<Uri>) -> Unit,
    onRemove: (Int) -> Unit,
    fileIds: List<String?> = emptyList(),
    openingFile: String? = null,
    onOpen: ((Int) -> Unit)? = null,
) {
    if (rules == null) return
    val picker = rememberLauncherForActivityResult(ActivityResultContracts.OpenMultipleDocuments()) { picked ->
        if (picked.isNotEmpty()) onAdd(picked)
    }
    Text(if (rules.attachmentsEnabled) "Document or picture" else "Files", style = MaterialTheme.typography.labelLarge)
    files.forEachIndexed { index, (name, size) ->
        val fileId = fileIds.getOrNull(index)
        val isOpening = fileId != null && openingFile == fileId
        Column(
            modifier = Modifier.fillMaxWidth(),
            verticalArrangement = Arrangement.spacedBy(Dimens.spaceXs),
        ) {
            Text(
                "$name (${formatAttachmentSize(size)})",
                style = MaterialTheme.typography.bodyMedium,
                modifier = Modifier.fillMaxWidth(),
            )
            FlowRow(
                modifier = Modifier.fillMaxWidth(),
                horizontalArrangement = Arrangement.spacedBy(Dimens.spaceSm),
                verticalArrangement = Arrangement.spacedBy(Dimens.spaceXs),
            ) {
                if (onOpen != null) {
                    TextButton(
                        onClick = { onOpen(index) },
                        enabled = enabled && fileId != null && openingFile == null,
                        modifier = Modifier
                            .heightIn(min = Dimens.minTouchTarget)
                            .semantics {
                                contentDescription = if (isOpening) "Opening $name" else "Open $name"
                            },
                    ) { Text(if (isOpening) "Opening…" else "Open") }
                }
                TextButton(
                    onClick = { onRemove(index) },
                    enabled = enabled,
                    modifier = Modifier
                        .heightIn(min = Dimens.minTouchTarget)
                        .semantics { contentDescription = "Remove $name" },
                ) { Text("Remove") }
            }
        }
    }
    if (!rules.attachmentsEnabled) {
        Text(
            rules.attachmentsSetupMessage.ifBlank { "Files can’t be added yet." },
            style = MaterialTheme.typography.bodySmall,
        )
        return
    }
    Text(
        noticeFilesHelp(rules, savedAtOnce),
        style = MaterialTheme.typography.bodySmall,
    )
    if (files.size < rules.maxAttachments) {
        OutlinedButton(
            onClick = { picker.launch(NOTICE_FILE_TYPES.toTypedArray()) },
            enabled = enabled,
            modifier = Modifier.heightIn(min = Dimens.buttonHeight),
        ) { Text("Add files") }
    }
}

@Composable
private fun <T> ChoiceChips(
    choices: Map<T, String>,
    selected: T,
    enabled: Boolean = true,
    onSelect: (T) -> Unit,
) {
    FlowRow(
        horizontalArrangement = Arrangement.spacedBy(Dimens.spaceXs),
        verticalArrangement = Arrangement.spacedBy(Dimens.spaceXs),
    ) {
        choices.forEach { (key, label) ->
            FilterChip(selected = selected == key, onClick = { onSelect(key) }, enabled = enabled, label = { Text(label) })
        }
    }
}

@Composable
internal fun NoticeQuestion(
    title: String,
    text: String,
    confirm: String,
    cancel: String,
    onConfirm: () -> Unit,
    onDismiss: () -> Unit,
) {
    AlertDialog(
        onDismissRequest = onDismiss,
        properties = secureDialogProperties(),
        title = {
            SecureDialogWindow()
            Text(title)
        },
        text = { Text(text, modifier = Modifier.verticalScroll(rememberScrollState())) },
        confirmButton = {
            TextButton(
                onClick = {
                    onDismiss()
                    onConfirm()
                },
            ) { Text(confirm) }
        },
        dismissButton = { TextButton(onClick = onDismiss) { Text(cancel) } },
    )
}

/** Every notice on the board, with a choice of category when there is more than one, each drawn by [card]. */
internal fun LazyListScope.noticeBoardItems(
    messages: CongregationMessages?,
    loading: Boolean,
    /** They are the copy saved on this phone, which leaves out those for the elders. */
    savedCopy: Boolean,
    filterCategory: String,
    onFilter: (String) -> Unit,
    card: @Composable (CongregationMessage) -> Unit,
) {
    if (savedCopy) {
        item(key = "saved-notices") {
            InfoPanel(title = "Saved copy", message = SAVED_NOTICES_MESSAGE, severity = InfoPanelSeverity.Info)
        }
    }
    val showing = messages?.messages.orEmpty()
    val presentCategories = showing.map { it.category }.toSet()
    // The chosen category's last notice may have gone.
    val category = filterCategory.takeIf { it in presentCategories } ?: "all"
    if (presentCategories.size > 1) {
        item(key = "notice-categories") {
            ChoiceChips(
                choices = mapOf("all" to "All") + NOTICE_CATEGORY_LABELS.filterKeys { it in presentCategories },
                selected = category,
                onSelect = onFilter,
            )
        }
    }
    val visible = showing.filter { category == "all" || it.category == category }
    if (visible.isEmpty()) {
        item(key = "no-notices") {
            Text(
                when {
                    messages == null && loading -> "Loading notices…"
                    savedCopy -> "No notices are saved on this phone."
                    else -> "No notices are showing."
                },
                style = MaterialTheme.typography.bodyLarge,
            )
        }
    }
    items(visible, key = CongregationMessage::id) { card(it) }
}

internal const val SAVED_NOTICES_MESSAGE =
    "Not every notice is kept on this phone. Refresh to see the latest ones."

@Composable
internal fun CongregationMessageCard(
    message: CongregationMessage,
    /** The id of the file on its way, of this notice or another. */
    openingFile: String?,
    /** The screen shows the whole notice: see [NoticeOpenInFull]. */
    onOpenInFull: () -> Unit,
    modifier: Modifier = Modifier,
    /** The whole notice was opened from its card, or marked as read. */
    onOpen: () -> Unit = {},
    /**
     * Whether it was opened on this phone or marked as read, which the card then says; one that was not
     * has "Mark as read" when there is nothing more to open. Null for the person's own, which is never
     * new to them.
     */
    read: Boolean? = null,
    actionLabel: String? = null,
    actionEnabled: Boolean = true,
    onAction: (() -> Unit)? = null,
    onTogglePin: (() -> Unit)? = null,
    onEdit: (() -> Unit)? = null,
    /** What that is called: "Change" for who sends it for approval. */
    editLabel: String = "Edit",
    /** Says when it stops showing, for the person who can change that. */
    showsUntil: Boolean = false,
    /** A line about it in place of a button that is not there. */
    note: String? = null,
) {
    val preview = noticePreview(message.textOrFiles)
    val title = noticeTitle(message)
    val opens = preview != message.body || message.attachments.isNotEmpty()
    // Pressed here, and the button has gone: the heading takes its focus, which TalkBack and a
    // keyboard follow, and says so. A notice that says something else later has the button again.
    var pressedMarkRead by remember(message.id) { mutableStateOf(false) }
    val markedRead = pressedMarkRead && read == true
    val headingFocus = remember { FocusRequester() }
    LaunchedEffect(markedRead) {
        if (markedRead) headingFocus.requestFocus()
    }

    AppCard(
        modifier = modifier,
        containerColor = MaterialTheme.colorScheme.tertiaryContainer,
        contentColor = MaterialTheme.colorScheme.onTertiaryContainer,
        verticalArrangement = Arrangement.spacedBy(Dimens.spaceSm),
    ) {
        Text(noticeFacts(message).joinToString(" · "), style = MaterialTheme.typography.labelMedium)
        Text(
            title,
            style = MaterialTheme.typography.titleSmall,
            modifier = Modifier
                .then(if (markedRead) Modifier.focusRequester(headingFocus).focusable() else Modifier)
                .semantics {
                    heading()
                    if (markedRead) stateDescription = "Marked as read"
                },
        )
        if (message.title.isNotBlank()) {
            Text("From ${message.authorName}", style = MaterialTheme.typography.labelLarge)
        }
        if (preview.isNotEmpty()) Text(preview, style = MaterialTheme.typography.bodyLarge)
        val zone = ZoneId.systemDefault()
        val sent = messageSentLabel(message.createdAt, zone, DateFormat.is24HourFormat(LocalContext.current))
        val until = when {
            !showsUntil -> null
            message.isStanding -> "Shows until turned off"
            else -> noticeDate(message.expiresAt, zone)?.let { "Shows until $it" }
        }
        // Each on its own line: together they end a line in the middle of a date.
        Column {
            listOfNotNull(sent, until).forEach { UnbrokenText(it, style = MaterialTheme.typography.bodyMedium) }
        }
        val hasButtons = opens || onTogglePin != null || onEdit != null || onAction != null
        if (hasButtons) FlowRow(
            modifier = Modifier.fillMaxWidth(),
            horizontalArrangement = Arrangement.spacedBy(Dimens.spaceSm),
            verticalArrangement = Arrangement.spacedBy(Dimens.spaceXs),
        ) {
            if (opens) {
                val opening = message.attachments.any { it.id == openingFile }
                NoticeButton(
                    label = when {
                        opening -> "Opening file…"
                        message.attachments.isEmpty() -> "Read all"
                        message.attachments.size == 1 -> "Open notice and file"
                        else -> "Open notice and files"
                    },
                    about = title,
                    enabled = !opening,
                    onClick = {
                        onOpenInFull()
                        onOpen()
                    },
                )
            }
            onTogglePin?.let { NoticeButton(if (message.isPinned) "Unpin" else "Pin", title, actionEnabled, it) }
            onEdit?.let { NoticeButton(editLabel, title, actionEnabled, it) }
            if (actionLabel != null && onAction != null) NoticeButton(actionLabel, title, actionEnabled, onAction)
        }
        if (note != null) Text(note, style = MaterialTheme.typography.bodyMedium)
        if (read == true) {
            Text("Read", style = MaterialTheme.typography.bodyMedium)
        } else if (read == false && !opens) {
            OverviewRowButton(
                label = "Mark as read",
                onClick = {
                    pressedMarkRead = true
                    onOpen()
                },
                modifier = Modifier.semantics { contentDescription = "Mark as read: $title" },
            )
        }
    }
}

internal fun noticeTitle(message: CongregationMessage): String = message.title.ifBlank { "Notice from ${message.authorName}" }

/**
 * Calls [onGone] once the notices read from WordPress no longer hold the one that is open in full, so
 * that it does not open by itself if it comes back. The saved copy leaves some out, and says nothing
 * about those.
 */
@Composable
internal fun ForgetNoticeThatIsGone(openNotice: String?, messages: CongregationMessages?, savedCopy: Boolean, onGone: () -> Unit) {
    val gone = openNotice != null && !savedCopy && messages != null && messages.messages.none { it.id == openNotice }
    LaunchedEffect(gone) {
        if (gone) onGone()
    }
}

/**
 * The [notice] whose card was pressed, in full; null when none is open. The screen has it, not the
 * card: a card scrolled out of view would take it away, and open it again on coming back.
 */
@Composable
internal fun NoticeOpenInFull(
    notice: CongregationMessage?,
    openingFile: String?,
    onOpenFile: (String, NoticeAttachment) -> Unit,
    onClose: () -> Unit,
    fileError: NoticeFileError? = null,
) {
    if (notice == null) return
    NoticeDetailDialog(
        message = notice,
        title = noticeTitle(notice),
        openingFile = openingFile,
        fileError = fileError?.takeIf { it.noticeId == notice.id }?.message,
        onOpenFile = { onOpenFile(notice.id, it) },
        onDismiss = onClose,
    )
}

/** A card's button; a screen reader also hears which notice it is for. */
@Composable
internal fun NoticeButton(label: String, about: String, enabled: Boolean, onClick: () -> Unit) {
    OutlinedButton(
        onClick = onClick,
        enabled = enabled,
        modifier = Modifier
            .heightIn(min = Dimens.buttonHeight)
            .semantics { contentDescription = "$label: $about" },
    ) { Text(label) }
}

/** Pinned, category, who else sees it when that isn't everyone, and how many files. */
internal fun noticeFacts(message: CongregationMessage): List<String> = listOfNotNull(
    "Pinned".takeIf { message.isPinned },
    noticeCategoryLabel(message.category),
    message.audienceLabel.takeIf { it.isNotBlank() && message.audienceType != "all" },
    when (val count = message.attachments.size) {
        0 -> null
        1 -> "1 file"
        else -> "$count files"
    },
)

/** "Thu 10 Jan 2030" in the phone's time zone; null for a time that can't be read. */
internal fun noticeDate(utc: String, zone: ZoneId, locale: Locale = Locale.getDefault()): String? =
    wordPressUtcTime(utc, zone)?.format(DateTimeFormatter.ofPattern("EEE d MMM yyyy", locale))

/** One notice in full: its files, then its text, if it has one. */
@Composable
internal fun NoticeDetailDialog(
    message: CongregationMessage,
    title: String,
    openingFile: String?,
    onOpenFile: (NoticeAttachment) -> Unit,
    onDismiss: () -> Unit,
    fileError: String? = null,
) {
    AlertDialog(
        onDismissRequest = onDismiss,
        properties = secureDialogProperties(),
        title = {
            SecureDialogWindow()
            Text(title)
        },
        text = {
            Column(
                modifier = Modifier.verticalScroll(rememberScrollState()),
                verticalArrangement = Arrangement.spacedBy(Dimens.spaceSm),
            ) {
                Text(
                    (noticeFacts(message) + "From ${message.authorName}").joinToString(" · "),
                    style = MaterialTheme.typography.labelMedium,
                )
                fileError?.let { error ->
                    InfoPanel(
                        title = "The file could not be opened",
                        message = error,
                        severity = InfoPanelSeverity.Error,
                        live = true,
                    )
                }
                NoticeFileViews(message.id, message.attachments, openingFile, onOpenFile)
                if (message.body.isNotEmpty()) Text(message.body, style = MaterialTheme.typography.bodyLarge)
            }
        },
        confirmButton = {
            TextButton(onClick = onDismiss) { Text("Close") }
        },
    )
}

internal const val MESSAGE_NOTIFICATION_PROMPT_TAG = "message-notification-prompt"
internal const val NOTIFICATIONS_OFF_CARD_TAG = "notifications-off-card"
internal const val NOTIFICATIONS_OFF_OPEN_SETTINGS_TAG = "notifications-off-open-settings"

/** What the one-time card says; a phone without reminders gets only notices. */
internal fun notificationsOffText(remindersToo: Boolean): String {
    val what = if (remindersToo) "Assignment reminders and notice board alerts" else "Notice board alerts"
    return "$what can't reach this phone. To get them, turn on notifications for this app in Android's settings."
}

/**
 * Said once, when the ask after connecting found notifications off and
 * Android no longer showing its dialog: Android's settings are the way left.
 * Either button ends it for good, and so does allowing notifications.
 */
@Composable
internal fun NotificationsOffCard(
    remindersToo: Boolean,
    onOpenSettings: () -> Unit,
    onDismiss: () -> Unit,
    modifier: Modifier = Modifier,
) {
    AppCard(modifier = modifier.testTag(NOTIFICATIONS_OFF_CARD_TAG)) {
        Text(
            "Notifications are off",
            style = MaterialTheme.typography.titleMedium,
            modifier = Modifier.semantics { heading() },
        )
        Text(notificationsOffText(remindersToo), style = MaterialTheme.typography.bodyLarge)
        FlowRow(
            modifier = Modifier.fillMaxWidth(),
            horizontalArrangement = Arrangement.spacedBy(Dimens.spaceSm, Alignment.End),
            verticalArrangement = Arrangement.spacedBy(Dimens.spaceXs),
        ) {
            TextButton(
                onClick = onDismiss,
                modifier = Modifier.heightIn(min = Dimens.minTouchTarget),
            ) { Text("Not now") }
            Button(
                onClick = onOpenSettings,
                modifier = Modifier
                    .heightIn(min = Dimens.minTouchTarget)
                    .testTag(NOTIFICATIONS_OFF_OPEN_SETTINGS_TAG),
            ) { Text("Open Android settings") }
        }
    }
}

/** Under a notice on the Overview, while Android still needs to allow notifications. */
@Composable
internal fun MessageNotificationPrompt(onAllow: () -> Unit, onDismiss: () -> Unit) {
    AppCard(modifier = Modifier.testTag(MESSAGE_NOTIFICATION_PROMPT_TAG)) {
        Text(
            "Get a notification for new notices?",
            style = MaterialTheme.typography.bodyLarge,
        )
        FlowRow(
            modifier = Modifier.fillMaxWidth(),
            horizontalArrangement = Arrangement.spacedBy(Dimens.spaceSm, Alignment.End),
            verticalArrangement = Arrangement.spacedBy(Dimens.spaceXs),
        ) {
            TextButton(
                onClick = onDismiss,
                modifier = Modifier.heightIn(min = Dimens.minTouchTarget),
            ) { Text("Not now") }
            Button(
                onClick = onAllow,
                modifier = Modifier.heightIn(min = Dimens.minTouchTarget),
            ) { Text("Allow notifications") }
        }
    }
}

/** "Sent Thu 9 Oct, 14:05" (or "2:05 PM") in the phone's own time zone and clock style. */
internal fun messageSentLabel(
    createdAtUtc: String,
    zone: ZoneId,
    is24Hour: Boolean,
    locale: Locale = Locale.getDefault(),
): String = "Sent " + (noticeTime(createdAtUtc, zone, is24Hour, locale) ?: "recently")

/** "Thu 9 Oct, 14:05"; null for a time that can't be read. */
internal fun noticeTime(utc: String, zone: ZoneId, is24Hour: Boolean, locale: Locale = Locale.getDefault()): String? =
    wordPressUtcTime(utc, zone)?.format(DateTimeFormatter.ofPattern(if (is24Hour) "EEE d MMM, HH:mm" else "EEE d MMM, h:mm a", locale))

/** The notices a phone without an Overview shows at the top of its screens. */
internal fun bannerMessages(messages: CongregationMessages?, hidden: Set<String>): List<CongregationMessage> =
    messages?.messages.orEmpty().filter { it.id !in hidden }

/** Room to paste a little over the limit and see the count turn red, without unbounded input. */
private const val MAX_MESSAGE_FIELD_CHARS = MAX_CONGREGATION_MESSAGE_CHARS * 2

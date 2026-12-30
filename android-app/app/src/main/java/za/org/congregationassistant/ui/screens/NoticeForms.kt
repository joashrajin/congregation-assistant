package za.org.congregationassistant.ui.screens

import androidx.compose.runtime.Composable
import androidx.compose.runtime.LaunchedEffect
import androidx.compose.runtime.MutableState
import androidx.compose.runtime.getValue
import androidx.compose.runtime.mutableIntStateOf
import androidx.compose.runtime.mutableStateOf
import androidx.compose.runtime.saveable.Saver
import androidx.compose.runtime.saveable.listSaver
import androidx.compose.runtime.saveable.rememberSaveable
import androidx.compose.runtime.setValue
import za.org.congregationassistant.data.CongregationMessage

/** A change to a notice that is up: what the form has now, and what it had when it was opened. */
internal data class NoticeEdit(
    val form: NoticeForm,
    val opened: NoticeForm = form,
    /** The notice is not on the board any more: what was changed is a new notice now, with nothing to save it to. */
    val noticeGone: Boolean = false,
) {
    val noticeId: String? get() = form.editingId

    /** Whether something would be lost when it is closed. */
    val isChanged: Boolean get() = form.copy(pinSent = false) != opened

    /** The notice says something else than the text this was made on: saving it takes that away. */
    fun isBehind(notice: CongregationMessage?): Boolean =
        isChanged && notice?.revision != null && notice.revision.words() != form.revision?.words()

    /** Beside the notice as the board has it now. One in which nothing is changed simply shows that. */
    fun beside(notice: CongregationMessage?): NoticeEdit {
        if (notice == null) return this
        val pinned = NoticeEdit(form.withPin(notice.isPinned), opened.withPin(notice.isPinned))
        val now = NoticeForm.of(notice)
        // Also when the answer to saving it was lost, and the notice says so by now.
        val same = !pinned.isChanged || pinned.form.copy(revision = now.revision, pinSent = false) == now
        return if (same && pinned.form.revision != now.revision) NoticeEdit(now) else pinned
    }

    fun asNewNotice(): NoticeEdit = copy(
        form = form.copy(editingId = null, revision = null, wasPinned = null, expiryDays = form.expiryDays ?: DEFAULT_NOTICE_DAYS),
        noticeGone = true,
    )
}

/** The part of a revision that stands for what the notice says; its files come after it. */
private fun String.words(): String = substringBefore('-')

/**
 * What the Coordinator or Secretary has typed on the Notice board and not posted, saved or sent. The
 * app holds it, not the screen, so it is still there when they come back from another one.
 */
internal data class NoticeForms(
    /** The new notice. It waits here while another one is being changed. */
    val new: NoticeForm = NoticeForm(),
    /** The changes that are not finished; the last one is open. */
    val edits: List<NoticeEdit> = emptyList(),
    /** Why something was not approved, by its id, until that answer is given. */
    val reasons: Map<String, String> = emptyMap(),
    /** The notice that is being turned off here, until that is done or refused: the change to it goes with it. */
    val turningOff: String? = null,
) {
    val edit: NoticeEdit? get() = edits.lastOrNull()

    /** The form on screen. */
    val open: NoticeForm get() = edit?.form ?: new

    /** The form on screen says [form] now. */
    fun typed(form: NoticeForm): NoticeForms =
        edit?.let { copy(edits = edits.dropLast(1) + it.copy(form = form)) } ?: copy(new = form)

    /** [notice] is to be changed: a change to it that was not finished goes on where it was. */
    fun opening(notice: CongregationMessage): NoticeForms {
        val others = unfinished().edits
        val before = others.lastOrNull { it.noticeId == notice.id }
        return copy(edits = if (before != null) others - before + before else others + NoticeEdit(NoticeForm.of(notice)))
    }

    /** The form on screen was closed or saved. What was not finished before it is there again. */
    fun closed(): NoticeForms = if (edit != null) copy(edits = edits.dropLast(1)) else copy(new = NoticeForm())

    /** The notice with [id] is to be turned off. */
    fun turningOff(id: String): NoticeForms = copy(turningOff = id)

    /** Nothing is being saved any more: whatever is still on the board was not turned off. */
    fun saved(): NoticeForms = copy(turningOff = null)

    /** What is left of them on another screen: a change with nothing changed in it is not. */
    fun unfinished(): NoticeForms = copy(edits = edits.filter { it.isChanged })

    /** Beside the board as it is now. What was typed for a notice that has gone from it is a new one, unless it was turned off here. */
    fun beside(notices: List<CongregationMessage>): NoticeForms = copy(
        edits = edits.mapNotNull { edit ->
            val notice = notices.firstOrNull { it.id == edit.noticeId }
            when {
                notice != null || edit.noticeGone -> edit.beside(notice)
                !edit.isChanged || edit.noticeId == turningOff -> null
                else -> edit.asNewNotice()
            }
        },
    )

    fun withReason(id: String, reason: String): NoticeForms =
        copy(reasons = if (reason.isEmpty()) reasons - id else reasons + (id to reason))

    /** Only the reasons for what still waits. */
    fun withReasonsFor(waiting: Collection<String>): NoticeForms = copy(reasons = reasons.filterKeys { it in waiting })

    companion object {
        val Saver: Saver<NoticeForms, Any> = listSaver(
            save = { forms ->
                fun saved(form: NoticeForm) = ArrayList(with(NoticeForm.Saver) { checkNotNull(save(form)) } as List<*>)
                listOf(
                    saved(forms.new),
                    ArrayList(forms.edits.map { arrayListOf(saved(it.form), saved(it.opened), it.noticeGone) }),
                    HashMap(forms.reasons),
                    forms.turningOff,
                )
            },
            restore = { saved ->
                fun form(value: Any?) = checkNotNull(NoticeForm.Saver.restore(checkNotNull(value)))
                NoticeForms(
                    new = form(saved[0]),
                    edits = (saved[1] as List<*>).map { edit -> (edit as List<*>).let { NoticeEdit(form(it[0]), form(it[1]), it[2] as Boolean) } },
                    reasons = (saved[2] as Map<*, *>).entries.associate { it.key as String to it.value as String },
                    turningOff = saved[3] as String?,
                )
            },
        )
    }
}

/**
 * The forms of the phone that posts notices, as long as whatever remembers them. [sentCount] goes up
 * when the form that is open has been saved, [notices] are the ones on the board, or null while
 * they are not known, and [saving] is true while something on it is being changed from here.
 */
@Composable
internal fun rememberNoticeForms(sentCount: Int, notices: List<CongregationMessage>?, saving: Boolean): MutableState<NoticeForms> {
    val forms = rememberSaveable(stateSaver = NoticeForms.Saver) { mutableStateOf(NoticeForms()) }
    var handledSentCount by rememberSaveable { mutableIntStateOf(sentCount) }
    LaunchedEffect(sentCount) {
        // The count starts again at 0 when Android has closed the app meanwhile, for instance while
        // a file was picked: the form it brings back was not sent.
        if (sentCount > handledSentCount) forms.value = forms.value.closed()
        handledSentCount = sentCount
    }
    LaunchedEffect(notices, saving) {
        if (notices != null) forms.value = forms.value.beside(notices)
        if (!saving) forms.value = forms.value.saved()
    }
    return forms
}

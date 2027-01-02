package za.org.congregationassistant.ui

import za.org.congregationassistant.data.ATTACHMENT_GONE
import za.org.congregationassistant.data.ApiException
import za.org.congregationassistant.data.HeldNoticeProposals
import za.org.congregationassistant.data.NoticeFile
import za.org.congregationassistant.data.NoticeProposal
import za.org.congregationassistant.data.NoticeProposalAttempt
import za.org.congregationassistant.data.NoticeProposals
import za.org.congregationassistant.data.showsOutdatedProposals

/*
 * The notices that wait for the Coordinator or Secretary, as the app holds them: in memory only,
 * never in the saved copy, and gone with everything else when the connection ends or the phone's
 * screens are emptied. Nothing here is a screen.
 */

/** The attempt a try was sent as, and what the form goes on with after it failed. */
data class FailedNoticeTry(
    val sent: NoticeProposalAttempt,
    val next: NoticeProposalAttempt,
    /** WordPress no longer has a file that was sent with an earlier one: the form lets go of those. */
    val keptFilesGone: Boolean = false,
)

/** The author's own notice that is taken back, as the list had it, to put its text back in the form. */
data class NoticeTakenBack(
    val item: NoticeProposal,
    /** The revision of the notice it changes, from that same list: what was changed since is refused, not written over. */
    val revision: String?,
)

data class NoticeProposalsUiState(
    val held: HeldNoticeProposals? = null,
    /**
     * The board ([za.org.congregationassistant.data.CongregationMessages.version]) that was read
     * after [held]: only there does a notice's text go with its revision. Null until then.
     */
    val boardVersion: String? = null,
    val reading: Boolean = false,
    /** The last read did not bring the list; [held] is an earlier one, if there was one. */
    val readFailed: Boolean = false,
    /** WordPress refused the list, or its plugin is older again: the board is as it is without it. */
    val unavailable: Boolean = false,
    /** Something is being sent, taken back or answered. One thing at a time. */
    val saving: Boolean = false,
    /** The notices sent from here that WordPress has: their forms are done. */
    val sentIds: Set<String> = emptySet(),
    val failedTry: FailedNoticeTry? = null,
    /** Being taken back, or that may have been: a later list says so. */
    val takingBack: List<NoticeTakenBack> = emptyList(),
    /** Taken back, and not in the form yet. */
    val takenBack: List<NoticeTakenBack> = emptyList(),
)

/**
 * [read] is what waits now. It settles what was being taken back, also when no answer came: one
 * that neither waits nor was answered is taken back, and any other is not.
 */
internal fun NoticeProposalsUiState.withList(read: HeldNoticeProposals): NoticeProposalsUiState {
    // Another publisher is on this phone now: nothing here is theirs.
    if (held != null && held.readFor(read.deviceId, read.participantId) == null) {
        return NoticeProposalsUiState(saving = saving).withList(read)
    }
    val list = read.proposals
    val answered = list.answered.map { it.id }.toSet()
    val waiting = list.waiting.map { it.id }.toSet()
    val gone = takingBack.filter { it.item.id !in waiting && it.item.id !in answered }
    return copy(
        held = read,
        boardVersion = boardVersion.takeIf { held?.proposals?.revisions == list.revisions },
        reading = false,
        readFailed = false,
        unavailable = false,
        takingBack = emptyList(),
        takenBack = takenBack + gone,
    )
}

/** The list could not be read. After a refusal nothing of it stays; else what is held does, until it can be. */
internal fun NoticeProposalsUiState.afterFailedRead(error: Throwable): NoticeProposalsUiState =
    if (error is ApiException && (error.status == 403 || error.status == 404)) {
        NoticeProposalsUiState(unavailable = true, saving = saving)
    } else {
        copy(reading = false, readFailed = true)
    }

/** Something is on its way to WordPress. A read that is under way is overtaken by its answer. */
internal fun NoticeProposalsUiState.whileSaving(): NoticeProposalsUiState =
    copy(saving = true, reading = false, failedTry = null)

/** [sent] has arrived; [read] is the list after it. */
internal fun NoticeProposalsUiState.afterSending(sent: NoticeProposalAttempt, read: HeldNoticeProposals): NoticeProposalsUiState =
    copy(saving = false, sentIds = sentIds + sent.id).withList(read)

/** [sent] ended with [error]: the form keeps its text, and goes on with the id that is right for it now. */
internal fun NoticeProposalsUiState.afterFailedSending(sent: NoticeProposalAttempt, error: Throwable): NoticeProposalsUiState = copy(
    saving = false,
    failedTry = FailedNoticeTry(sent = sent, next = sent.failed(error), keptFilesGone = (error as? ApiException)?.code == ATTACHMENT_GONE),
)

/** [item], one's own, is being taken back. Its text is kept here until a list says whether it was. */
internal fun NoticeProposalsUiState.whileTakingBack(item: NoticeProposal): NoticeProposalsUiState = whileSaving().copy(
    takingBack = takingBack.filter { it.item.id != item.id } +
        NoticeTakenBack(item, item.noticeId?.let { held?.proposals?.revisions?.get(it) }),
)

/** Taking back the one with [id] ended with [error]. Nothing is open any more when WordPress plainly refused, or never heard of it. */
internal fun NoticeProposalsUiState.afterFailedTakingBack(id: String, error: Throwable): NoticeProposalsUiState = copy(
    saving = false,
    takingBack = if (error.mayHaveBeenSaved() || error.showsOutdatedProposals()) takingBack else takingBack.filter { it.item.id != id },
)

/** Whether the list has to be read again after a change that ended with this error. */
internal fun Throwable.leavesProposalsUnknown(): Boolean = mayHaveBeenSaved() || showsOutdatedProposals()

/**
 * What the Notice board shows of all this; null on a phone that neither sends notices for approval
 * nor approves them, beside an older plugin, and under the saved copy, which says nothing about it.
 */
internal data class NoticeApprovals(
    /** This phone approves them; else it sends its own. */
    val canApprove: Boolean,
    /** Null until it was read for this connection and publisher. */
    val list: NoticeProposals? = null,
    /** The revisions of the notices on the board as it is on screen; null while they may not go with its text. */
    val revisions: Map<String, String>? = null,
    val reading: Boolean = false,
    val readFailed: Boolean = false,
    val saving: Boolean = false,
    /** The one that is being taken back now. */
    val takingBack: String? = null,
    val sentIds: Set<String> = emptySet(),
    val failedTry: FailedNoticeTry? = null,
    val takenBack: List<NoticeTakenBack> = emptyList(),
    /** [AppUiState.proposalFiles]. */
    val files: Map<String, List<NoticeFile>> = emptyMap(),
    /** Files picked for a form are being read. */
    val readingFiles: Boolean = false,
)

internal fun AppUiState.noticeApprovals(): NoticeApprovals? {
    val board = messages?.takeIf { it.hasProposals && !messagesFromSavedCopy && !publisherNotKnownYet() } ?: return null
    val proposals = noticeProposals.takeUnless { it.unavailable } ?: return null
    val list = proposals.held?.readFor(session?.deviceId, profile?.participant?.id)
    return NoticeApprovals(
        canApprove = board.canApprove,
        list = list,
        revisions = list?.revisions?.takeIf { proposals.boardVersion == board.version },
        reading = proposals.reading,
        readFailed = proposals.readFailed,
        saving = proposals.saving,
        takingBack = proposals.takingBack.lastOrNull()?.item?.id?.takeIf { proposals.saving },
        sentIds = proposals.sentIds,
        failedTry = proposals.failedTry,
        takenBack = if (list == null) emptyList() else proposals.takenBack,
        files = proposalFiles,
        readingFiles = readingProposalFiles,
    )
}

/**
 * This state with [read] as what waits, which was asked for after [sent] changes made here (see
 * [AdminOverviewUiState]). For who approves it also is the number on the Overview and in More.
 */
internal fun AppUiState.withNoticeProposals(
    read: HeldNoticeProposals,
    sent: Int,
    /** What else the answer says, before the list is taken in. */
    after: NoticeProposalsUiState.(HeldNoticeProposals) -> NoticeProposalsUiState = NoticeProposalsUiState::withList,
): AppUiState {
    val next = copy(noticeProposals = noticeProposals.after(read))
    val numbers = adminOverview.numbers
    if (!read.proposals.canApprove || numbers == null) return next
    return next.copy(
        adminOverview = adminOverview
            .copy(numbers = numbers.copy(noticesWaiting = read.proposals.waiting.size))
            .answered(sent, AdminNumber.NOTICES_TO_APPROVE),
    )
}

/** Whether what this phone may do is no longer what the board on screen says: then the board is read again. */
internal fun AppUiState.noticeRightsChanged(list: NoticeProposals): Boolean =
    messages?.let { it.canApprove != list.canApprove || it.canPropose != list.canPropose } == true

/**
 * How many notices wait for this account to approve them. Null for everybody who approves none, and
 * while that is not known: before the first answer, or after one was answered here and before the
 * list came back.
 */
internal fun AppUiState.noticesToApprove(): Int? =
    adminOverview.numbers?.noticesWaiting?.takeUnless { adminOverview.outdated(AdminNumber.NOTICES_TO_APPROVE) }

/** Whether this is the phone of somebody who approves them. WordPress sends only those the number, and tells their phone so with the notices. */
internal fun AppUiState.approvesNotices(): Boolean =
    isAdministratorPhone() && (adminOverview.numbers?.noticesWaiting != null || messages?.canApprove == true)

/** Whether the numbers say that this account approves notices, and the notices held here do not say so yet. */
internal fun AppUiState.approvesNoticesUnknownToBoard(): Boolean =
    adminOverview.numbers?.noticesWaiting != null && !messagesFromSavedCopy && messages?.canApprove == false

/** What a notice is called: who approves knows the one a change is for by its title now. */
internal fun NoticeProposal.name(forApprover: Boolean): String =
    current?.title?.takeIf { forApprover && it.isNotBlank() } ?: title

internal fun noticeDecisionDone(item: NoticeProposal, approve: Boolean): String =
    "${if (approve) "Approved" else "Not approved"}: ${item.name(forApprover = true)}."

/** After the error when no answer came to a notice that was sent for approval. */
internal const val NOTICE_KEPT_AFTER_LOST_ANSWER =
    " Your notice is still in the form on the Notice board. You can send it again: it will be there only once."

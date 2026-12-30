package za.org.congregationassistant.data

import java.util.UUID

/*
 * Notices elders write that wait for the Coordinator or Secretary (plugin 0.1.322,
 * contracts/fixtures/mobile-notice-proposals-v1.json). Until one is approved only its author and
 * those two may read it, so nothing here is ever saved on the phone: not in the saved copies, not
 * in preferences, and not in a notification. The app holds it in memory, as [HeldNoticeProposals].
 */

/** A new notice, or a change to one that is up, that waits for approval. */
data class NoticeProposal(
    val id: String,
    /** The notice it changes; null for a new one. */
    val noticeId: String?,
    val title: String,
    /** Up to 4,000 characters; may contain line breaks. Empty for one that is only a title and a file. */
    val body: String,
    val category: String,
    val audienceType: String,
    val audienceGroupId: Int?,
    val audienceLabel: String,
    val isStanding: Boolean,
    /** The days it will stay up, counted from its approval. Null when [isStanding], and for a change that [keepsEndDate]. */
    val expiryDays: Int?,
    val authorName: String,
    /** Written by this phone's own publisher or account, who can take it back. */
    val mine: Boolean,
    /** When it was sent, UTC "yyyy-MM-dd HH:mm:ss". */
    val createdAt: String,
    /** A change that can no longer be made, because its notice was changed or is off the board: it can only be declined or taken back. */
    val outdated: Boolean,
    /** What the notice says now; null for a new one, and when the notice is off the board. */
    val current: NoticeAsItIs?,
    /** [NoticeDraft.revises], to send with it again after it was taken back. */
    val revises: String? = null,
    /** The files of a new notice. A change leaves those of its notice as they are, and a plugin before 0.1.330 has none here. */
    val attachments: List<NoticeAttachment> = emptyList(),
) {
    val isChange: Boolean get() = noticeId != null

    /** A change that leaves the notice's end date as it is. */
    val keepsEndDate: Boolean get() = isChange && !isStanding && expiryDays == null
}

/** What a notice that somebody wants to change says now. */
data class NoticeAsItIs(
    /** Empty for a notice from before notices had titles. */
    val title: String,
    val body: String,
    val category: String,
    val audienceType: String,
    val audienceGroupId: Int?,
    val audienceLabel: String,
    /** UTC "yyyy-MM-dd HH:mm:ss"; null when [isStanding]. */
    val expiresAt: String?,
    val isStanding: Boolean,
)

/** One that was approved or declined lately. */
data class AnsweredNoticeProposal(
    val id: String,
    val isChange: Boolean,
    val title: String,
    val authorName: String,
    val mine: Boolean,
    /** Approved, or else "Not approved". */
    val approved: Boolean,
    val createdAt: String,
    /** When it was answered, UTC "yyyy-MM-dd HH:mm:ss". */
    val resolvedAt: String,
    /** Who answered it, when WordPress still knows the account. */
    val resolvedByName: String?,
    /** Why it was not approved, when that was said; may contain line breaks. */
    val reason: String? = null,
    /** What was sent, when it was not approved. Null for an approved one, and beside a plugin before 0.1.328. */
    val sent: NoticeProposal? = null,
    /** Its text was sent again, and that was not taken back. Null for an approved one, and beside a plugin that does not take [NoticeDraft.revises]. */
    val resent: Boolean? = null,
)

/** The files that a new notice sent for approval can bring. */
data class NoticeFileLimits(
    override val attachmentsEnabled: Boolean,
    override val attachmentsSetupMessage: String,
    override val attachmentMaxBytes: Long,
    override val attachmentMaxTotalBytes: Long,
    override val maxAttachments: Int,
) : NoticeFileRules {
    /** Every plugin that takes them takes a notice without a text too. */
    override val textOptional: Boolean get() = true
}

/** GET /messages/proposals, and the answer to every change of it: this person's own, or everybody's for who approves. */
data class NoticeProposals(
    /** This phone sends notices for approval. Never together with [canApprove]. */
    val canPropose: Boolean,
    /** This phone approves them. */
    val canApprove: Boolean,
    /** Oldest first. */
    val waiting: List<NoticeProposal>,
    /** Newest first, of the last [answeredDays] days. */
    val answered: List<AnsweredNoticeProposal>,
    val answeredDays: Int,
    /** The field service groups a notice can be for; empty for who approves. */
    val groups: List<NoticeGroupOption>,
    /** [NoticeDraft.revision] for a change, by notice id. A notice that is not here can't be changed from this phone. */
    val revisions: Map<String, String>,
    /** How long a reason for "Not approved" may be. Null for who does not approve, and beside a plugin before 0.1.328, which would lose it. */
    val reasonMaxChars: Int? = null,
    /** Null for who approves, and beside a plugin before 0.1.330, which takes no files with a new notice. */
    val fileLimits: NoticeFileLimits? = null,
) {
    /** The notices this person's own changes wait for: WordPress takes one of each at a time. */
    fun changesWaiting(): Set<String> = waiting.filter { it.mine }.mapNotNull { it.noticeId }.toSet()

    /** This person's own that were not approved, and that they have not sent again. */
    fun answersToRevise(): List<String> = answered.filter { canPropose && it.mine && it.resent == false }.map { it.id }
}

/**
 * What the phone holds of it: in memory only, and only for the connection and the publisher that
 * read it. For any other it is not there, so it is gone when the phone is disconnected, connected
 * again or linked to someone else, whatever else the app still shows.
 */
data class HeldNoticeProposals(
    val deviceId: String,
    /** The phone's publisher as it was read; null when its account is linked to none. */
    val participantId: String?,
    val proposals: NoticeProposals,
) {
    fun readFor(deviceId: String?, participantId: String?): NoticeProposals? =
        proposals.takeIf { deviceId == this.deviceId && participantId == this.participantId }
}

/**
 * The id one form sends its notice under. WordPress takes the same notice under the same id as one,
 * so a try whose answer was lost, or that failed otherwise, is sent again with it, and with words
 * changed since then as well: if the first try did arrive, WordPress says so instead of keeping two.
 * Only then, and only once the words are others again, is it another notice with an id of its own.
 * Its files count as words do.
 *
 * A form starts with a new one: when it is opened, once its notice was sent, and after "Take back",
 * whose old id WordPress takes no more. The three values are plain, so a form can keep them the way
 * it keeps what is typed.
 */
data class NoticeProposalAttempt(
    val id: String = UUID.randomUUID().toString(),
    /** Stands for the words and files last sent under [id]; null before the first try. */
    val sentWords: String? = null,
    /** WordPress has a notice under [id] already, with other words than the ones last sent. */
    val taken: Boolean = false,
) {
    /** To send [draft] now, under its [id]. [files] stand for the ones picked for it. */
    fun sending(draft: NoticeDraft, files: List<PickedFile> = draft.files.map { it.picked }): NoticeProposalAttempt {
        val words = CanonicalJson.sha256Hex(
            CanonicalJson.encode(
                listOf(
                    draft.sentTitle,
                    draft.sentBody,
                    draft.category,
                    draft.audienceType,
                    draft.audienceGroupId,
                    draft.isStanding,
                    draft.expiryDays,
                ) + draft.keptFiles + files.map { listOf(it.fileName, it.sha256) },
            ).toByteArray(Charsets.UTF_8),
        )
        return if (taken && words != sentWords) NoticeProposalAttempt(sentWords = words) else copy(sentWords = words)
    }

    /** After a try that ended with [error]; what is typed stays in the form. */
    fun failed(error: Throwable): NoticeProposalAttempt = when ((error as? ApiException)?.code) {
        PROPOSAL_EXISTS -> copy(taken = true)
        // Taken back meanwhile, from another phone: what is in the form is a notice of its own.
        PROPOSAL_NOT_OPEN -> NoticeProposalAttempt()
        else -> this
    }
}

private const val PROPOSAL_EXISTS = "clm_proposal_exists"
private const val PROPOSAL_NOT_OPEN = "clm_proposal_not_open"
internal const val PROPOSAL_RESENT = "clm_proposal_resent"

/** What a form can keep of a file that was picked for it: enough to name it and to know it again. */
data class PickedFile(val fileName: String, val byteSize: Long, val sha256: String)

internal val NoticeFile.picked: PickedFile get() = PickedFile(fileName, bytes.size.toLong(), sha256)

/**
 * Whether what waits has to be read again after this refusal: something was answered, taken back or
 * sent from another phone, a notice was changed or has gone, or this person may no longer do it.
 */
internal fun Throwable.showsOutdatedProposals(): Boolean =
    this is ApiException && code != "rest_no_route" &&
        (status == 403 || status == 404 || code in OUTDATED_PROPOSAL_CODES)

/** WordPress asks for a text. The app does too unless the notice has a file, so that file is gone. */
internal const val MESSAGE_REQUIRED = "clm_message_required"

/** A file sent with an earlier notice, [NoticeDraft.keptFiles], is not on WordPress any more. */
internal const val ATTACHMENT_GONE = "clm_attachment_gone"

/** The notice to approve has a file that this phone did not show. */
internal const val ATTACHMENTS_NOT_SHOWN = "clm_attachments_not_shown"

private val OUTDATED_PROPOSAL_CODES = setOf(
    MESSAGE_REQUIRED,
    ATTACHMENT_GONE,
    ATTACHMENTS_NOT_SHOWN,
    PROPOSAL_EXISTS,
    PROPOSAL_NOT_OPEN,
    PROPOSAL_RESENT,
    "clm_proposal_waiting",
    "clm_too_many_proposals",
    "clm_proposal_outdated",
    "clm_stale_row",
)

package za.org.congregationassistant.ui

import za.org.congregationassistant.data.ApiException
import za.org.congregationassistant.data.DeviceProfile
import za.org.congregationassistant.data.PRIVACY_NOTICE_CHANGED_CODE
import za.org.congregationassistant.data.PrivacyNotice

/**
 * The congregation's privacy notice, waiting on this phone for its person to read it. While
 * it is set, the notice's screen shows instead of the connected app. It lives in memory only:
 * a start from the saved copy, without an answer from WordPress, shows none.
 */
data class PrivacyNoticeUiState(
    val notice: PrivacyNotice,
    /** The "I have read" answer is on its way to WordPress. */
    val sending: Boolean = false,
    /** Why the last try failed; tapping the button tries again. */
    val error: String? = null,
    /**
     * WordPress said this notice is no longer the current one, and what replaces it could not be
     * read. The screen says so, and its button reads it again instead of answering the old text.
     */
    val outOfDate: Boolean = false,
)

/**
 * The notice to show once a load has ended, or has its first answers. A GET /me that failed ([loaded] is null) changes
 * nothing: a waiting notice keeps waiting, and one already answered does not come back. A
 * fresh answer decides: no notice, a new one, or the one on screen (kept as it is, with a send
 * in progress). An answer older than this phone's own "I have read" ([acknowledgedRevision])
 * can still name that revision, and is not shown again.
 */
internal fun privacyNoticeAfterProfile(
    shown: PrivacyNoticeUiState?,
    loaded: DeviceProfile?,
    acknowledgedRevision: Int?,
): PrivacyNoticeUiState? {
    if (loaded == null) return shown
    val notice = loaded.privacyNotice ?: return null
    if (notice.revision == acknowledgedRevision) return null
    return shown?.takeIf { it.notice == notice }?.copy(outOfDate = false) ?: PrivacyNoticeUiState(notice)
}

/** The notice as its button is tapped, or null when nothing may be sent (none waiting, or one send is running). */
internal fun privacyNoticeSending(shown: PrivacyNoticeUiState?): PrivacyNoticeUiState? =
    shown?.takeUnless { it.sending }?.copy(sending = true, error = null)

/**
 * After WordPress recorded [revision]: its notice leaves the screen at once. A newer notice that
 * arrived meanwhile stays, since nobody has read that one yet.
 */
internal fun privacyNoticeAfterAcknowledged(shown: PrivacyNoticeUiState?, revision: Int): PrivacyNoticeUiState? =
    shown?.takeUnless { it.notice.revision == revision }

/** After a send of [revision] failed: its notice stays, with the reason. */
internal fun privacyNoticeAfterFailure(
    shown: PrivacyNoticeUiState?,
    revision: Int,
    message: String,
): PrivacyNoticeUiState? = when {
    shown == null -> null
    shown.notice.revision != revision -> shown
    else -> shown.copy(sending = false, error = message)
}

/**
 * After WordPress refused [revision] as out of date and GET /me was read again. Its answer
 * decides what shows, as after any load. Without one ([reloaded] is null) the old notice stays,
 * marked out of date, until the button reads GET /me again.
 */
internal fun privacyNoticeAfterReload(
    shown: PrivacyNoticeUiState?,
    revision: Int,
    reloaded: DeviceProfile?,
    acknowledgedRevision: Int?,
): PrivacyNoticeUiState? = when {
    shown == null -> null
    shown.notice.revision != revision -> shown
    reloaded == null -> shown.copy(sending = false, error = null, outOfDate = true)
    // A new look at the answer: the refused notice does not keep its "sending" mark.
    else -> privacyNoticeAfterProfile(shown = null, loaded = reloaded, acknowledgedRevision = acknowledgedRevision)
}

/**
 * Whether WordPress's refusal means the notice on screen is out of date, so GET /me is read
 * again and whatever it says is shown: the notice changed or was switched off, or this phone
 * is no longer linked to a person.
 */
internal fun privacyNoticeIsOutOfDate(error: Throwable): Boolean =
    error is ApiException && (
        (error.status == 409 && error.errorCode() == PRIVACY_NOTICE_CHANGED_CODE) ||
            (error.status == 403 && error.errorCode() == "participant_required")
        )

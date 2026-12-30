package za.org.congregationassistant.ui

import java.time.LocalDate
import za.org.congregationassistant.data.ApiException
import za.org.congregationassistant.data.FieldServiceArrangement
import za.org.congregationassistant.data.FieldServiceDateSave
import za.org.congregationassistant.data.FieldServiceGroupTurn
import za.org.congregationassistant.data.FieldServiceMeeting
import za.org.congregationassistant.data.FieldServiceMeetingsBundle
import za.org.congregationassistant.data.FieldServiceTurnSkip
import za.org.congregationassistant.data.GROUP_VISITS_FUTURE_DAYS
import za.org.congregationassistant.data.GROUP_VISITS_PAST_DAYS
import za.org.congregationassistant.data.GroupVisit
import za.org.congregationassistant.data.GroupVisitGenerateResult
import za.org.congregationassistant.data.GroupVisitGenerateRequest
import za.org.congregationassistant.data.GroupVisitsBundle
import za.org.congregationassistant.data.MAX_GROUP_VISIT_GENERATE
import za.org.congregationassistant.data.MAX_ROTATION_CONDUCTORS
import za.org.congregationassistant.data.MIN_ROTATION_CONDUCTORS
import za.org.congregationassistant.data.SHEPHERDING_FUTURE_DAYS
import za.org.congregationassistant.data.SHEPHERDING_PAST_DAYS
import za.org.congregationassistant.data.ShepherdingBundle
import za.org.congregationassistant.data.ShepherdingCall
import za.org.congregationassistant.data.ShepherdingOverview
import za.org.congregationassistant.data.ShepherdingSkip
import za.org.congregationassistant.data.ShepherdingStatus
import za.org.congregationassistant.data.SpecialEvent
import za.org.congregationassistant.data.SpecialEventsBundle
import za.org.congregationassistant.ui.screens.CART_WITNESSING_LINE
import za.org.congregationassistant.ui.screens.GROUP_TURN_DATE_OVER_MESSAGE
import za.org.congregationassistant.ui.screens.MEETING_TIME_MESSAGE
import za.org.congregationassistant.ui.screens.TOO_MANY_MEETINGS_MESSAGE
import za.org.congregationassistant.ui.screens.backToMeetingNotice
import za.org.congregationassistant.ui.screens.canManageMeetingsOf
import za.org.congregationassistant.ui.screens.cancelDateSave
import za.org.congregationassistant.ui.screens.friendlyDate
import za.org.congregationassistant.ui.screens.holdTurnSave
import za.org.congregationassistant.ui.screens.meetingGroupChoices
import za.org.congregationassistant.ui.screens.ofMeeting
import za.org.congregationassistant.ui.screens.overseerDates
import za.org.congregationassistant.ui.screens.restoreDateSave
import za.org.congregationassistant.ui.screens.skipTurnSave
import za.org.congregationassistant.ui.screens.turnHeldNotice
import za.org.congregationassistant.ui.screens.turnSkippedNotice

/*
 * More > Field service meetings and More > Shepherding: what the view model keeps for them.
 * Their dialogs are named by what they edit (a repeating meeting's id, a date's key, a call's
 * id), never by a list position, and close when a refresh no longer has it.
 */

/** Weeks of meetings More > Field service meetings lists, from the congregation's today. */
internal const val FIELD_SERVICE_MEETINGS_WEEKS = 6L

/** The dates More > Field service meetings asks for: six weeks from [today]. */
internal fun fieldServiceMeetingsRange(today: LocalDate): Pair<LocalDate, LocalDate> =
    today to today.plusDays(FIELD_SERVICE_MEETINGS_WEEKS * 7 - 1)

/**
 * The dates More > Shepherding asks for: a year back to 180 days ahead of [today]. WordPress
 * takes a visit date only within the same window, so every call can be reached from here.
 */
internal fun shepherdingRange(today: LocalDate): Pair<LocalDate, LocalDate> =
    today.minusDays(SHEPHERDING_PAST_DAYS) to today.plusDays(SHEPHERDING_FUTURE_DAYS)

/** What a date's buttons do. */
enum class FieldServiceDateAction {
    /** Change the time, place, conductor or details of this date only. */
    CHANGE,

    /** Cancel this date. */
    CANCEL,

    /** Bring a date back as its repeating meeting is now, or a cancelled one-off back. */
    RESTORE,

    /** Remove a one-off meeting. */
    DELETE,

    /** Skip a date of a meeting whose groups take turns; the question asks what happens to the turn. */
    SKIP,

    /** Hold a date of such a meeting that is skipped by itself. */
    HOLD,

    /** Hold a date of such a meeting that was skipped by hand. */
    UNDO_SKIP,
}

/** How a date is restored. */
internal enum class FieldServiceRestore {
    /**
     * Its stored change is removed: a repeating meeting's date that was only cancelled, or that
     * goes ahead changed, comes back as the repeating meeting is now.
     */
    REMOVE_CHANGE,

    /**
     * It is saved as going ahead again, with what was changed for it: a cancelled one-off, or a
     * cancelled date of a repeating meeting whose time, place, conductor or details were changed too. Its
     * conductor is checked again. A date of groups that take turns is saved so in a special week
     * too: without a stored date it would be skipped again.
     */
    KEEP_CHANGES,
}

/** How restoring [meeting] is done, or null when there is nothing to restore. */
internal fun fieldServiceRestore(meeting: FieldServiceMeeting): FieldServiceRestore? = when {
    meeting.overrideId == null || meeting.rowVersion == null -> null
    meeting.groupTurn != null -> groupTurnRestore(meeting, meeting.groupTurn)
    meeting.oneOff -> FieldServiceRestore.KEEP_CHANGES.takeIf { meeting.cancelled }
    meeting.cancelled && meeting.detailsChanged -> FieldServiceRestore.KEEP_CHANGES
    else -> FieldServiceRestore.REMOVE_CHANGE
}

/**
 * How a stored date of groups that take turns goes back. One skipped by hand is held again
 * ("Undo skip"). One held with changes of its own goes "Back to weekly", but not in a special
 * week, where removing what is stored would skip it; one that changes nothing has nothing to undo.
 */
private fun groupTurnRestore(meeting: FieldServiceMeeting, turn: FieldServiceGroupTurn): FieldServiceRestore? = when (turn.skipped) {
    FieldServiceTurnSkip.CANCELLED ->
        if (turn.specialWeek || meeting.detailsChanged) FieldServiceRestore.KEEP_CHANGES else FieldServiceRestore.REMOVE_CHANGE
    FieldServiceTurnSkip.SPECIAL_WEEK -> null
    FieldServiceTurnSkip.NONE -> FieldServiceRestore.REMOVE_CHANGE.takeIf { meeting.detailsChanged && !turn.specialWeek }
}

/** What a date of groups that take turns is marked with. */
internal enum class GroupTurnBadge { SKIPPED, CHANGED }

/** The badge of [meeting]'s date, or null: for a date that is held as planned, and for one whose groups don't take turns. */
internal fun groupTurnBadge(meeting: FieldServiceMeeting): GroupTurnBadge? = when {
    meeting.groupTurn == null -> null
    meeting.groupTurn.skipped != FieldServiceTurnSkip.NONE -> GroupTurnBadge.SKIPPED
    meeting.detailsChanged -> GroupTurnBadge.CHANGED
    else -> null
}

/** What can be done to a date of groups that take turns: the fixture's "groupTurns.buttons", in its order. */
private fun groupTurnActions(meeting: FieldServiceMeeting, turn: FieldServiceGroupTurn): List<FieldServiceDateAction> = when (turn.skipped) {
    FieldServiceTurnSkip.SPECIAL_WEEK -> listOf(FieldServiceDateAction.HOLD)
    FieldServiceTurnSkip.CANCELLED -> listOf(FieldServiceDateAction.UNDO_SKIP)
    FieldServiceTurnSkip.NONE -> listOfNotNull(
        FieldServiceDateAction.CHANGE,
        FieldServiceDateAction.SKIP,
        FieldServiceDateAction.RESTORE.takeIf { fieldServiceRestore(meeting) != null },
    )
}

/**
 * What can be done to [meeting]: change or cancel a date that goes ahead; restore one that
 * was changed or cancelled ([fieldServiceRestore]); delete a one-off. A cancelled date that is
 * restored with its own changes can also be changed as it is restored, so a conductor who
 * can't take it now can be replaced. A date of groups that take turns has its own
 * ([groupTurnActions]).
 */
internal fun fieldServiceDateActions(meeting: FieldServiceMeeting): List<FieldServiceDateAction> {
    meeting.groupTurn?.let { return groupTurnActions(meeting, it) }
    return buildList {
        val restore = fieldServiceRestore(meeting)
        if (!meeting.cancelled || restore == FieldServiceRestore.KEEP_CHANGES) add(FieldServiceDateAction.CHANGE)
        if (!meeting.cancelled) add(FieldServiceDateAction.CANCEL)
        if (restore != null) add(FieldServiceDateAction.RESTORE)
        if (meeting.oneOff && meeting.overrideId != null) add(FieldServiceDateAction.DELETE)
    }
}

/** What an action on one date sends once its question is confirmed. */
internal sealed interface FieldServiceDateWrite {
    data class Save(val save: FieldServiceDateSave) : FieldServiceDateWrite

    /**
     * What is stored for the date (or the one-off) is removed, at the version shown.
     * [turnGroupId] is whose turn it was as shown, when that undoes a skip.
     */
    data class Remove(val overrideId: String, val rowVersion: Int, val turnGroupId: Int? = null) : FieldServiceDateWrite
}

/**
 * What [action] on [meeting] sends, or null when the date does not offer it or, for a change,
 * has its own editor. [turnMovesOn] is the choice made in the question before a date is skipped.
 */
internal fun fieldServiceDateWrite(
    meeting: FieldServiceMeeting,
    action: FieldServiceDateAction,
    turnMovesOn: Boolean = true,
): FieldServiceDateWrite? {
    if (action !in fieldServiceDateActions(meeting)) return null
    val remove = if (meeting.overrideId != null && meeting.rowVersion != null) {
        FieldServiceDateWrite.Remove(meeting.overrideId, meeting.rowVersion)
    } else {
        null
    }
    return when (action) {
        FieldServiceDateAction.CHANGE -> null
        FieldServiceDateAction.CANCEL -> FieldServiceDateWrite.Save(cancelDateSave(meeting))
        FieldServiceDateAction.SKIP -> FieldServiceDateWrite.Save(skipTurnSave(meeting, turnMovesOn))
        FieldServiceDateAction.HOLD -> FieldServiceDateWrite.Save(holdTurnSave(meeting))
        FieldServiceDateAction.DELETE -> remove
        // The question said which of the two this is.
        FieldServiceDateAction.RESTORE, FieldServiceDateAction.UNDO_SKIP -> when (fieldServiceRestore(meeting)) {
            // Goes ahead again with what was changed for it; its conductor is checked again.
            FieldServiceRestore.KEEP_CHANGES -> FieldServiceDateWrite.Save(restoreDateSave(meeting))
            // Without its stored change, the repeating meeting is back as it is now.
            FieldServiceRestore.REMOVE_CHANGE ->
                if (action == FieldServiceDateAction.UNDO_SKIP) remove?.copy(turnGroupId = meeting.groupTurn?.turnGroupId) else remove
            null -> null
        }
    }
}

/** What the app says once [action] on [meeting] is done. */
internal fun fieldServiceDateNotice(meeting: FieldServiceMeeting, action: FieldServiceDateAction): String = when (action) {
    FieldServiceDateAction.CANCEL -> "Meeting cancelled for that date."
    FieldServiceDateAction.RESTORE -> if (meeting.cancelled) "Meeting restored." else backToMeetingNotice(meeting.repeat.ofMeeting)
    FieldServiceDateAction.DELETE -> "Meeting removed."
    FieldServiceDateAction.SKIP -> turnSkippedNotice(friendlyDate(meeting.date))
    FieldServiceDateAction.HOLD, FieldServiceDateAction.UNDO_SKIP -> turnHeldNotice(meeting.groupName, friendlyDate(meeting.date))
    FieldServiceDateAction.CHANGE -> "Meeting saved for that date."
}

/** Which Field service meetings dialog is open, by what it edits. */
sealed interface FieldServiceMeetingDialog {
    data object AddArrangement : FieldServiceMeetingDialog
    data class EditArrangement(val arrangementId: String) : FieldServiceMeetingDialog
    data class RetireArrangement(val arrangementId: String) : FieldServiceMeetingDialog
    data object AddOneOff : FieldServiceMeetingDialog
    data class ChangeDate(val meetingKey: String) : FieldServiceMeetingDialog

    /**
     * Another brother for one date and nothing else: the date [meetingKey], or, when null, one
     * chosen in the dialog among the coming dates of the repeating meeting [arrangementId].
     */
    data class ChangeOverseer(val arrangementId: String?, val meetingKey: String? = null) : FieldServiceMeetingDialog

    /** The question before [action] (cancel, restore or delete; skip or hold a turn) is done to a date. */
    data class ConfirmDate(val meetingKey: String, val action: FieldServiceDateAction) : FieldServiceMeetingDialog

    /**
     * Whose turn it is on the coming dates of the repeating meeting [arrangementId], whose groups
     * take turns. A dialog opened from it gives way to it again ([FieldServiceMeetingsUiState.returnTo]).
     */
    data class WhoseTurn(val arrangementId: String) : FieldServiceMeetingDialog

    /** Which months of the coming meetings to share as a PDF. */
    data object ExportPdf : FieldServiceMeetingDialog
}

/** A dialog about one date (or a new one-off), rather than about a repeating meeting or the PDF. */
internal val FieldServiceMeetingDialog.isDateDialog: Boolean
    get() = this is FieldServiceMeetingDialog.ChangeDate ||
        this is FieldServiceMeetingDialog.ChangeOverseer ||
        this is FieldServiceMeetingDialog.ConfirmDate ||
        this == FieldServiceMeetingDialog.AddOneOff

/** More > Field service meetings. */
data class FieldServiceMeetingsUiState(
    /** Null until it first loads. */
    val bundle: FieldServiceMeetingsBundle? = null,
    val loading: Boolean = false,
    /** Why the meetings couldn't be loaded. */
    val loadError: String? = null,
    val dialog: FieldServiceMeetingDialog? = null,
    /** Whose turn, when [dialog] was opened from it: it shows again once that one is done or closed. */
    val returnTo: FieldServiceMeetingDialog.WhoseTurn? = null,
    /** What was just done from Whose turn, said in it: a notice above the screen would be behind it. */
    val turnNotice: String? = null,
    /** The notice's target Requests > Change overseer was tapped for: its date opens once the meetings load. */
    val overseerFor: String? = null,
    /** A save or removal is on its way. */
    val saving: Boolean = false,
    /** Why the open dialog's save was refused, shown in it. */
    val dialogError: String? = null,
    /**
     * WordPress can no longer read the Zoom link and notes stored for what the open editor
     * changes: its next save sends both as shown, so they are replaced.
     */
    val detailsUnreadable: Boolean = false,
    /** The schedule PDF is being prepared for the open Export dialog. */
    val pdfBusy: Boolean = false,
)

internal fun FieldServiceMeetingsBundle.arrangement(id: String): FieldServiceArrangement? =
    arrangements.firstOrNull { it.id == id }

/** The date [key] names: one of the six weeks, or a later one of a meeting whose groups take turns. */
internal fun FieldServiceMeetingsBundle.meeting(key: String): FieldServiceMeeting? =
    meetings.firstOrNull { it.key == key }
        ?: arrangements.firstNotNullOfOrNull { arrangement -> arrangement.groupTurns?.dates?.firstOrNull { it.key == key } }

/** [dialog] is shown. Opened from Whose turn, it gives way to that again. */
internal fun FieldServiceMeetingsUiState.withDialogOpened(dialog: FieldServiceMeetingDialog): FieldServiceMeetingsUiState = copy(
    dialog = dialog,
    returnTo = (this.dialog as? FieldServiceMeetingDialog.WhoseTurn ?: returnTo).takeUnless { dialog is FieldServiceMeetingDialog.WhoseTurn },
    turnNotice = null,
    dialogError = null,
    detailsUnreadable = false,
)

/** Whose turn again, when the open dialog came from it and its meeting is still there; else no dialog. */
private fun FieldServiceMeetingsUiState.withDialogDone(turnNotice: String?): FieldServiceMeetingsUiState {
    val back = returnTo?.takeIf { fieldServiceMeetingDialogStillOpen(it, bundle) }
    return copy(
        dialog = back,
        returnTo = null,
        turnNotice = turnNotice.takeIf { back != null },
        dialogError = null,
        detailsUnreadable = false,
    )
}

/** The open dialog was closed or its question cancelled. */
internal fun FieldServiceMeetingsUiState.withDialogClosed(): FieldServiceMeetingsUiState = withDialogDone(turnNotice = null)

/** What the open dialog saved is stored; [notice] is said in Whose turn when that shows again. */
internal fun FieldServiceMeetingsUiState.withDialogSaved(notice: String): FieldServiceMeetingsUiState = withDialogDone(notice).copy(saving = false)

/**
 * The state with [bundle], as a reload brought it (null once refused): the open dialog stays
 * while it still has what it edits. One that no longer has gives way to Whose turn when it was
 * opened from there, which then says what the dialog had to say.
 */
internal fun FieldServiceMeetingsUiState.withReloadedBundle(bundle: FieldServiceMeetingsBundle?): FieldServiceMeetingsUiState {
    val kept = dialog?.takeIf { fieldServiceMeetingDialogStillOpen(it, bundle) }
    val back = returnTo?.takeIf { fieldServiceMeetingDialogStillOpen(it, bundle) }
    val shown = kept ?: back.takeIf { dialog != null }
    return copy(
        bundle = bundle,
        dialog = shown,
        returnTo = back.takeIf { kept != null },
        turnNotice = turnNotice.takeIf { shown != null },
        dialogError = dialogError.takeIf { shown != null },
        detailsUnreadable = detailsUnreadable && kept != null,
    )
}

/**
 * Whether [dialog] still has what it edits in [bundle]: a repeating meeting retired, or a date
 * gone or no longer offering the action, closes it. An Add dialog needs a group to add to. A
 * whole-congregation meeting, and one whose groups take turns, is changed only by an account that
 * manages every group; Whose turn itself only shows, so it stays while its groups take turns. The
 * PDF export edits nothing: it stays while there are meetings to list.
 */
internal fun fieldServiceMeetingDialogStillOpen(dialog: FieldServiceMeetingDialog, bundle: FieldServiceMeetingsBundle?): Boolean {
    bundle ?: return false
    return when (dialog) {
        FieldServiceMeetingDialog.AddArrangement, FieldServiceMeetingDialog.AddOneOff -> bundle.meetingGroupChoices().isNotEmpty()
        FieldServiceMeetingDialog.ExportPdf -> true
        is FieldServiceMeetingDialog.EditArrangement ->
            bundle.arrangement(dialog.arrangementId)?.let { bundle.canManageMeetingsOf(it) } == true
        is FieldServiceMeetingDialog.RetireArrangement ->
            bundle.arrangement(dialog.arrangementId)?.let { bundle.canManageMeetingsOf(it) } == true
        is FieldServiceMeetingDialog.ChangeDate -> bundle.meeting(dialog.meetingKey)?.let {
            bundle.canManageMeetingsOf(it) && FieldServiceDateAction.CHANGE in fieldServiceDateActions(it)
        } == true
        is FieldServiceMeetingDialog.ChangeOverseer -> bundle.overseerDates(dialog).isNotEmpty()
        is FieldServiceMeetingDialog.ConfirmDate -> bundle.meeting(dialog.meetingKey)?.let {
            bundle.canManageMeetingsOf(it) && dialog.action in fieldServiceDateActions(it)
        } == true
        is FieldServiceMeetingDialog.WhoseTurn -> bundle.arrangement(dialog.arrangementId)?.groupsTakeTurns == true
    }
}

/** Which Shepherding dialog is open, by the call it edits. */
sealed interface ShepherdingDialog {
    data object Add : ShepherdingDialog
    /** Add a call for one publisher, from the last visits. */
    data class AddFor(val publisherId: String) : ShepherdingDialog
    data class Edit(val callId: String) : ShepherdingDialog
    data class ConfirmDelete(val callId: String) : ShepherdingDialog
    /** Asks before a publisher in the last visits is skipped for [months] months; [skip] names the day shown. */
    data class ConfirmSkip(val skip: ShepherdingSkip, val name: String, val months: Int) : ShepherdingDialog
}

/** More > Shepherding. */
data class ShepherdingUiState(
    val bundle: ShepherdingBundle? = null,
    val loading: Boolean = false,
    val loadError: String? = null,
    val dialog: ShepherdingDialog? = null,
    val saving: Boolean = false,
    val dialogError: String? = null,
    /** Whether the page shows Last visits, which are read only then. */
    val lastVisitsShown: Boolean = false,
    val lastVisits: ShepherdingOverview? = null,
    val lastVisitsLoading: Boolean = false,
    val lastVisitsError: String? = null,
)

internal const val LAST_VISITS_UPDATE_MESSAGE =
    "Ask an administrator to update the WordPress plugin to see the last visits in this app."

/**
 * The page once the last visits were read, or [failure] says why not in [message] (the app's
 * usual wording). A failure keeps what is shown; a refusal (403) takes the calls away too.
 */
internal fun ShepherdingUiState.withLastVisits(
    overview: ShepherdingOverview?,
    failure: Throwable?,
    message: String?,
): ShepherdingUiState {
    if (failure == null) return copy(lastVisits = overview, lastVisitsLoading = false, lastVisitsError = null)
    val problem = if (failure.isMissingRoute()) LAST_VISITS_UPDATE_MESSAGE else shepherdingProblem(failure) ?: message
    return if (failure.refusesTheScreen()) {
        withoutAccess(problem)
    } else {
        copy(lastVisitsLoading = false, lastVisitsError = problem)
    }
}

/** WordPress no longer lets this phone see the calls: they, their notes and the last visits go. */
private fun ShepherdingUiState.withoutAccess(problem: String?): ShepherdingUiState = copy(
    bundle = null,
    loadError = problem,
    dialog = null,
    dialogError = null,
    lastVisits = null,
    lastVisitsLoading = false,
    lastVisitsError = problem,
)

internal fun ShepherdingBundle.call(id: String): ShepherdingCall? = calls.firstOrNull { it.id == id }

internal fun shepherdingDialogStillOpen(dialog: ShepherdingDialog, bundle: ShepherdingBundle?): Boolean {
    bundle ?: return false
    return when (dialog) {
        ShepherdingDialog.Add -> true
        is ShepherdingDialog.AddFor -> bundle.households.any { it.id == dialog.publisherId }
        is ShepherdingDialog.Edit -> bundle.call(dialog.callId) != null
        // Only the Coordinator deletes: the question closes once WordPress says this phone no longer may.
        is ShepherdingDialog.ConfirmDelete -> bundle.canDelete && bundle.call(dialog.callId) != null
        // WordPress refuses a skip that no longer fits.
        is ShepherdingDialog.ConfirmSkip -> true
    }
}

/** Whether a call can be marked done straight from its card: never one still Date TBD. */
internal fun ShepherdingCall.canMarkDone(): Boolean =
    visitDate != null && (status == ShepherdingStatus.PLANNED || status == ShepherdingStatus.POSTPONED)

/** Said when a skip in the last visits no longer fits: there is nothing in its question to correct. */
internal const val SKIP_CHANGED_FIRST_MESSAGE = "Someone else changed this first. The list now shows the latest."

/** The same before the list is read again. */
internal const val SKIP_CHANGED_FIRST_READING = "Someone else changed this first."

/** What [shown] above the screen becomes once the last visits were [read] again after such a refusal, or could not be. */
internal fun skipChangedFirstAfterReading(shown: String?, read: Boolean): String? = when {
    shown != SKIP_CHANGED_FIRST_READING -> shown
    read -> SKIP_CHANGED_FIRST_MESSAGE
    else -> "$SKIP_CHANGED_FIRST_READING Refresh to see the latest."
}

internal const val STALE_ROW_MESSAGE = "Someone else changed this. Refresh and try again."

/** Said in an open editor when a refresh brought a newer version of what it edits. */
internal const val EDITED_MEANWHILE_MESSAGE =
    "Someone else changed this meanwhile. Their changes are now shown here, and what you typed is kept. Check it before you save."

/** A refusal that means what is shown is out of date: the list is loaded again. */
internal fun Throwable.showsOutdatedList(): Boolean =
    this is ApiException && (errorCode() == "stale_row" || errorCode() == "not_found" || status == 404 && code != "rest_no_route")

/** WordPress's error code without the "clm_" both route families put before it. */
internal fun ApiException.errorCode(): String = code.removePrefix("clm_")

private fun Throwable.errorCodeOrNull(): String? = (this as? ApiException)?.errorCode()

/** What a refused Field service meetings load or save says, or null for the app's usual wording. */
internal fun fieldServiceMeetingProblem(error: Throwable): String? {
    if (error !is ApiException) return null
    return when (error.errorCode()) {
        "stale_row" -> STALE_ROW_MESSAGE
        "not_found" -> "This meeting is no longer there. The list has been refreshed."
        // WordPress says which group: the meeting's own, or another group's date it would change.
        "group_forbidden" -> error.message.takeIf { it.isNotBlank() } ?: "You can't arrange meetings for that group."
        "group_inactive" -> "That group is no longer active. The list has been refreshed."
        "conductor_not_eligible" -> "That brother can't conduct on this date. Choose someone else, or no conductor."
        "conductor_away" -> "That brother is away on this date. Choose someone else, or no conductor."
        "invalid_time" -> MEETING_TIME_MESSAGE
        // WordPress says which day is wrong: the meeting's own, or a first turn's.
        "invalid_weekday" -> error.message.takeIf { it.isNotBlank() } ?: "Choose a day the meeting is held."
        "location_required" -> "Enter where the meeting is."
        "details_too_long" -> "Some of the details are too long. Shorten them and try again."
        "details_unreadable" -> FIELD_SERVICE_DETAILS_UNREADABLE_MESSAGE
        // WordPress's own sentence: the limit counts every type, weekly and monthly.
        "too_many_arrangements" -> error.message.takeIf { it.isNotBlank() } ?: TOO_MANY_MEETINGS_MESSAGE
        "too_many_candidates" -> "There are too many brothers to list on a phone. Arrange the meetings in WordPress."
        "rotation_invalid" -> FIELD_SERVICE_ROTATION_INVALID_MESSAGE
        "invalid_request" -> "WordPress couldn't read this change. Refresh and try again."
        "range_too_long" -> DATES_REFUSED_MESSAGE
        else -> if (error.status == 403) FIELD_SERVICE_MEETINGS_REFUSED_MESSAGE else null
    }
}

/** The dates a screen asked for are more than WordPress lists at once. */
private const val DATES_REFUSED_MESSAGE = "WordPress refused the dates asked for. Update the app and try again."

internal const val FIELD_SERVICE_ROTATION_INVALID_MESSAGE =
    "Choose $MIN_ROTATION_CONDUCTORS to $MAX_ROTATION_CONDUCTORS different brothers to take turns, or one brother to conduct."
internal const val FIELD_SERVICE_MEETINGS_REFUSED_MESSAGE = "This phone can no longer arrange meetings for field service."
internal const val FIELD_SERVICE_DETAILS_UNREADABLE_MESSAGE =
    "The Zoom link and notes saved for this meeting can no longer be read. Check them here and save: both are saved as shown."
private const val FIELD_SERVICE_DETAILS_UNREADABLE_ELSEWHERE_MESSAGE =
    "The Zoom link and notes saved for this meeting can no longer be read. Edit the meeting to enter them again."

/**
 * Said when a save names a meeting's type, repeat or week of the month and WordPress does not
 * know the key: a plugin before 0.1.219. Midweek weekly and one-off meetings still save there.
 */
internal const val FIELD_SERVICE_MEETING_TYPES_UPDATE_MESSAGE =
    "Ask an administrator to update the WordPress plugin to use meeting types and monthly meetings from this app."

/** Said when the schedule PDF's route is missing: a plugin before 0.1.219. */
internal const val FIELD_SERVICE_MEETINGS_PDF_UPDATE_MESSAGE =
    "Ask an administrator to update the WordPress plugin to share the field service meetings from this app."

/** What a plugin before 0.1.219 answers (400 invalid_request) for each key this app added. */
private val FIELD_SERVICE_MEETING_UNKNOWN_KEY_MESSAGES =
    setOf("Unknown field: type", "Unknown field: repeat", "Unknown field: monthWeek")

/** Whether [failure] is an older plugin refusing a key of meeting types or monthly meetings. */
internal fun Throwable.refusesMeetingTypeKeys(): Boolean =
    this is ApiException && status == 400 && errorCode() == "invalid_request" && message in FIELD_SERVICE_MEETING_UNKNOWN_KEY_MESSAGES

/** What a refused write does: what the dialog (or the screen) says, and what is loaded again. */
internal data class MeetingWriteRefusal(
    /** Null: the app's usual wording for the failure. */
    val message: String?,
    /** What is shown is out of date: the list is loaded again. */
    val reload: Boolean,
    /**
     * WordPress no longer lets this phone use the screen at all: what it showed (notes
     * included) is dropped, and the schedule says again whether the screen stays.
     */
    val accessLost: Boolean,
    /** The open editor's next save sends the Zoom link and the notes as shown. */
    val detailsUnreadable: Boolean = false,
)

/**
 * A refused Field service meetings write from [dialog]. A 403 that names one group (the
 * meeting's group, or the one chosen) leaves the screen as it is; any other 403 means the
 * phone may no longer arrange meetings. A date dialog refused for its weekday was opened on a
 * list someone else changed (the repeating meeting moved to another day, or became monthly):
 * that list is reloaded. So is one refused with WordPress's sentence that Cart Witnessing has no
 * conductor: the app never names a conductor for a meeting it lists as Cart Witnessing, so the
 * meeting became one meanwhile, and no other brother would be accepted either. A date that is over
 * for groups that take turns keeps WordPress's sentence, which says what to do instead; the list
 * is reloaded too, as it no longer has that date. A plugin that
 * does not know a meeting's type, repeat or week of the month is said to need updating, and
 * nothing is reloaded.
 */
internal fun fieldServiceMeetingWriteRefusal(dialog: FieldServiceMeetingDialog, failure: Throwable): MeetingWriteRefusal {
    val code = failure.errorCodeOrNull()
    val status = (failure as? ApiException)?.status
    if (status == 403 && code != "group_forbidden") {
        return MeetingWriteRefusal(FIELD_SERVICE_MEETINGS_REFUSED_MESSAGE, reload = false, accessLost = true)
    }
    val turnDateOver = code == "invalid_weekday" && dialog.isDateDialog && failure.message == GROUP_TURN_DATE_OVER_MESSAGE
    val weekdayMovedMeanwhile = code == "invalid_weekday" && dialog.isDateDialog && !turnDateOver
    val becameCartMeanwhile = code == "conductor_not_eligible" && failure.message == CART_WITNESSING_LINE
    val restoring = dialog is FieldServiceMeetingDialog.ConfirmDate && dialog.action == FieldServiceDateAction.RESTORE
    val editor = dialog is FieldServiceMeetingDialog.EditArrangement || dialog is FieldServiceMeetingDialog.ChangeDate
    val message = when {
        failure.refusesMeetingTypeKeys() -> FIELD_SERVICE_MEETING_TYPES_UPDATE_MESSAGE
        weekdayMovedMeanwhile || becameCartMeanwhile -> STALE_ROW_MESSAGE
        // A restore can't choose another conductor; the Change and restore button can.
        restoring && code == "conductor_away" ->
            "That brother is away on this date. Use Change and restore to choose someone else, or no conductor."
        restoring && code == "conductor_not_eligible" ->
            "That brother can't conduct on this date. Use Change and restore to choose someone else, or no conductor."
        // Change overseer gives the date to another brother, never to nobody.
        dialog is FieldServiceMeetingDialog.ChangeOverseer && code == "conductor_away" ->
            "That brother is away on this date. Choose someone else."
        dialog is FieldServiceMeetingDialog.ChangeOverseer && code == "conductor_not_eligible" ->
            "That brother can't conduct on this date. Choose someone else."
        code == "details_unreadable" && !editor -> FIELD_SERVICE_DETAILS_UNREADABLE_ELSEWHERE_MESSAGE
        else -> fieldServiceMeetingProblem(failure)
    }
    return MeetingWriteRefusal(
        message = message,
        reload = failure.showsOutdatedList() || weekdayMovedMeanwhile || turnDateOver || becameCartMeanwhile || code == "group_inactive",
        accessLost = false,
        detailsUnreadable = code == "details_unreadable" && editor,
    )
}

/** What a refused Shepherding load or save says, or null for the app's usual wording. */
internal fun shepherdingProblem(error: Throwable): String? {
    if (error !is ApiException) return null
    return when (error.errorCode()) {
        "stale_row" -> STALE_ROW_MESSAGE
        "not_found" -> "This call is no longer there. The list has been refreshed."
        "shepherding_forbidden" -> SHEPHERDING_REFUSED_MESSAGE
        // Another elder arranges a call that visits this one (the app's fixed words, as for
        // the other Shepherding codes: a reply without a message would otherwise read "Request failed").
        "shepherding_own_call" -> SHEPHERDING_OWN_CALL_MESSAGE
        // Every count other than two: none or one, or three or more.
        "visitors_required", "too_many_visitors" -> SHEPHERDING_TWO_VISITORS_MESSAGE
        "date_required" -> SHEPHERDING_DATE_REQUIRED_MESSAGE
        "elder_required" -> SHEPHERDING_ELDER_REQUIRED_MESSAGE
        "visitor_not_eligible" ->
            "One of the brothers can't go on this call: he can no longer go on calls, or he is the one visited. Choose someone else."
        "household_not_found" -> "That publisher is no longer listed. Choose someone else."
        "household_unavailable" -> "That publisher has left by the visit date. Choose another date or publisher."
        "group_inactive" -> "Someone chosen here is in a group that is no longer active. The list has been refreshed."
        "date_out_of_range" -> SHEPHERDING_DATE_WINDOW_MESSAGE
        "notes_too_long" -> "The notes are too long. Shorten them and try again."
        "too_many_calls" -> "There are as many calls in this period as WordPress allows. Delete old ones first."
        "too_many_people" -> "There are too many people to list on a phone. Arrange the calls in WordPress."
        "invalid_request" -> "WordPress couldn't read this change. Refresh and try again."
        "invalid_status" -> "WordPress doesn't know that status. Update the app and try again."
        "range_too_long" -> DATES_REFUSED_MESSAGE
        else -> if (error.status == 403) SHEPHERDING_REFUSED_MESSAGE else null
    }
}

internal const val SHEPHERDING_REFUSED_MESSAGE = "This phone can no longer arrange shepherding calls."

/** An elder who is not the Coordinator saved a call that visits him (409 shepherding_own_call, plugin 0.1.235). */
internal const val SHEPHERDING_OWN_CALL_MESSAGE = "Another elder must arrange a call that visits you."

/** A visit date outside the year back and 180 days ahead that WordPress takes. */
internal const val SHEPHERDING_DATE_WINDOW_MESSAGE = "Choose a visit date within the last year or the next six months."

/**
 * A refused Shepherding write: any 403 means this phone may no longer arrange calls. A call that
 * visits this elder himself (shepherding_own_call) is not: he keeps Shepherding, WordPress's words
 * are said, and the calls are loaded again, which leaves out the ones that visit him.
 */
internal fun shepherdingWriteRefusal(failure: Throwable): MeetingWriteRefusal {
    val status = (failure as? ApiException)?.status
    val code = failure.errorCodeOrNull()
    val ownCall = code == "shepherding_own_call"
    if (status == 403 && !ownCall) return MeetingWriteRefusal(SHEPHERDING_REFUSED_MESSAGE, reload = false, accessLost = true)
    return MeetingWriteRefusal(
        message = shepherdingProblem(failure),
        reload = ownCall || failure.showsOutdatedList() || code == "group_inactive",
        accessLost = false,
    )
}

/** A refused bundle load: a 403 means WordPress no longer stands behind what is shown. */
internal fun Throwable.refusesTheScreen(): Boolean = this is ApiException && status == 403

internal const val SHEPHERDING_ELDER_REQUIRED_MESSAGE = "At least one of the brothers going must be an elder."

/** A call is always made by exactly two brothers. */
internal const val SHEPHERDING_TWO_VISITORS_MESSAGE = "Choose two visiting brothers."

/** A call with no date (Date TBD) can only be planned or postponed. */
internal const val SHEPHERDING_DATE_REQUIRED_MESSAGE = "Choose the visit date before marking the call done or cancelled."

/** The dates More > Shepherding > Group visits asks for: a year back to 18 months ahead of [today]. */
internal fun groupVisitsRange(today: LocalDate): Pair<LocalDate, LocalDate> =
    today.minusDays(GROUP_VISITS_PAST_DAYS) to today.plusDays(GROUP_VISITS_FUTURE_DAYS)

/** Which Group Visits dialog is open, by the visit it edits. */
sealed interface GroupVisitDialog {
    data object Add : GroupVisitDialog
    data class Edit(val visitId: String) : GroupVisitDialog
    data object Generate : GroupVisitDialog
    data object ExportPdf : GroupVisitDialog
    data class ConfirmDelete(val visitId: String) : GroupVisitDialog
}

/** More > Shepherding > Group visits. */
data class GroupVisitsUiState(
    val bundle: GroupVisitsBundle? = null,
    val loading: Boolean = false,
    val loadError: String? = null,
    val dialog: GroupVisitDialog? = null,
    val saving: Boolean = false,
    val dialogError: String? = null,
    val previewBusy: Boolean = false,
    val preview: GroupVisitGenerateResult? = null,
    val pdfBusy: Boolean = false,
)

internal fun GroupVisitsBundle.visit(id: String): GroupVisit? = visits.firstOrNull { it.id == id }

internal fun groupVisitDialogStillOpen(dialog: GroupVisitDialog, bundle: GroupVisitsBundle?): Boolean {
    bundle ?: return false
    return when (dialog) {
        GroupVisitDialog.Add, GroupVisitDialog.Generate -> bundle.groups.isNotEmpty()
        GroupVisitDialog.ExportPdf -> true
        is GroupVisitDialog.Edit -> bundle.visit(dialog.visitId) != null
        is GroupVisitDialog.ConfirmDelete -> bundle.visit(dialog.visitId) != null
    }
}

/** Whether a group visit can be marked done straight from its card. */
internal fun GroupVisit.canMarkDone(): Boolean =
    status == ShepherdingStatus.PLANNED || status == ShepherdingStatus.POSTPONED

internal const val GROUP_VISITS_REFUSED_MESSAGE = "This phone can no longer schedule Service Overseer group visits."
internal const val GROUP_VISITS_DATE_WINDOW_MESSAGE = "Choose visit dates within the last year or the next 18 months."

/** What a refused Group Visits load or write says, or null for the app's usual wording. */
internal fun groupVisitProblem(error: Throwable): String? {
    if (error !is ApiException) return null
    return when (error.errorCode()) {
        "stale_row" -> STALE_ROW_MESSAGE
        "not_found" -> "This group visit is no longer there. The list has been refreshed."
        "group_visits_forbidden" -> GROUP_VISITS_REFUSED_MESSAGE
        "group_inactive" -> "That group is no longer active. The list has been refreshed."
        "invalid_date_range" -> "The end date must not be before the start date."
        "span_too_long" -> "A group visit can span at most 7 days."
        "date_out_of_range" -> GROUP_VISITS_DATE_WINDOW_MESSAGE
        "invalid_status" -> "WordPress doesn't know that status. Update the app and try again."
        "invalid_interval" -> "WordPress doesn't know that cadence. Update the app and try again."
        "notes_too_long" -> "The notes are too long. Shorten them and try again."
        "too_many_visits" -> "There are as many group visits in this period as WordPress allows. Delete old ones first."
        "no_groups" -> "Add an active field service group before generating visits."
        // WordPress names the date it got stuck at.
        "no_free_date" -> error.message.takeIf { it.isNotBlank() }
            ?: "No weekend near that date is free of assemblies, conventions and circuit visits. Choose another first date."
        "invalid_request" -> "WordPress couldn't read this change. Refresh and try again."
        "range_too_long" -> DATES_REFUSED_MESSAGE
        else -> if (error.status == 403) GROUP_VISITS_REFUSED_MESSAGE else null
    }
}

/** A refused Group Visits write: any 403 means this phone may no longer manage group visits. */
internal fun groupVisitWriteRefusal(failure: Throwable): MeetingWriteRefusal {
    val status = (failure as? ApiException)?.status
    if (status == 403) return MeetingWriteRefusal(GROUP_VISITS_REFUSED_MESSAGE, reload = false, accessLost = true)
    return MeetingWriteRefusal(
        message = groupVisitProblem(failure),
        reload = failure.showsOutdatedList() || failure.errorCodeOrNull() == "group_inactive",
        accessLost = false,
    )
}

internal const val GROUP_VISITS_MAX_GENERATE_MESSAGE = "Choose between 1 and $MAX_GROUP_VISIT_GENERATE visits."

/** What saving a generated rotation says: how many were added, and how many groups already had a visit then. */
internal fun generatedGroupVisitsNotice(result: GroupVisitGenerateResult): String {
    val added = result.visits.size
    val kept = result.alreadyPlanned.size
    val addedText = when (added) {
        0 -> "No group visits were added"
        1 -> "Added 1 group visit"
        else -> "Added $added group visits"
    }
    return when (kept) {
        0 -> "$addedText."
        1 -> "$addedText. 1 group already had a visit on its dates."
        else -> "$addedText. $kept groups already had a visit on their dates."
    }
}

/** The generate request the dialog's choices make, without [GroupVisitGenerateRequest.save], to match a preview against. */
internal fun GroupVisitGenerateRequest.previewKey(): GroupVisitGenerateRequest = copy(save = false)

internal enum class SpecialEventFilter(val label: String) {
    UPCOMING("Upcoming"),
    PAST("Past"),
    ALL("All"),
}

/** What dialog More > Special events has open. */
sealed interface SpecialEventDialog {
    data object Add : SpecialEventDialog
    data class Edit(val eventId: String) : SpecialEventDialog
    data class ConfirmDelete(val eventId: String) : SpecialEventDialog
}

/** More > Special events (Coordinator only). */
data class SpecialEventsUiState(
    val bundle: SpecialEventsBundle? = null,
    val loading: Boolean = false,
    val loadError: String? = null,
    val dialog: SpecialEventDialog? = null,
    val saving: Boolean = false,
    val dialogError: String? = null,
)

internal fun SpecialEventsBundle.event(id: String): SpecialEvent? = events.firstOrNull { it.id == id }

internal fun specialEventDialogStillOpen(dialog: SpecialEventDialog, bundle: SpecialEventsBundle?): Boolean {
    bundle ?: return false
    return when (dialog) {
        SpecialEventDialog.Add -> true
        is SpecialEventDialog.Edit -> bundle.event(dialog.eventId) != null
        is SpecialEventDialog.ConfirmDelete -> bundle.event(dialog.eventId) != null
    }
}

internal fun filterSpecialEvents(
    events: List<SpecialEvent>,
    today: String,
    filter: SpecialEventFilter,
): List<SpecialEvent> = when (filter) {
    SpecialEventFilter.UPCOMING -> events
        .filter { it.endDate >= today }
        .sortedWith(compareBy<SpecialEvent> { it.startDate }.thenBy { it.endDate }.thenBy { it.id })
    SpecialEventFilter.PAST -> events
        .filter { it.endDate < today }
        .sortedWith(compareByDescending<SpecialEvent> { it.startDate }.thenByDescending { it.endDate }.thenBy { it.id })
    SpecialEventFilter.ALL -> events
        .sortedWith(compareBy<SpecialEvent> { it.startDate }.thenBy { it.endDate }.thenBy { it.id })
}

internal const val SPECIAL_EVENTS_REFUSED_MESSAGE = "Only the Coordinator can manage special events."

/**
 * The 409s WordPress sends when an event's dates cannot be saved (Events.php), shown in its own
 * words. They are exactly the 409 codes of contracts/fixtures/mobile-special-events-v1.json.
 */
internal val SPECIAL_EVENT_CONFLICT_CODES = setOf(
    "circuit_visit_week_span",
    "circuit_visit_week_conflict",
    "calendar_assignments_locked",
)

internal fun specialEventProblem(error: Throwable): String? {
    if (error !is ApiException) return null
    return when (error.errorCode()) {
        "special_events_forbidden" -> SPECIAL_EVENTS_REFUSED_MESSAGE
        "not_found" -> "This special event is no longer there. The list has been refreshed."
        "invalid_request" -> error.message.takeIf { it.isNotBlank() } ?: "WordPress couldn't read this change. Refresh and try again."
        // WordPress says why it refused the dates; reloading would not help.
        in SPECIAL_EVENT_CONFLICT_CODES ->
            error.message.takeIf { it.isNotBlank() } ?: "Those dates conflict with another congregation event or schedule."
        else -> if (error.status == 403) SPECIAL_EVENTS_REFUSED_MESSAGE else null
    }
}

internal fun specialEventWriteRefusal(failure: Throwable): MeetingWriteRefusal {
    val api = failure as? ApiException
    if (api?.status == 403 || api?.errorCode() == "special_events_forbidden") {
        return MeetingWriteRefusal(SPECIAL_EVENTS_REFUSED_MESSAGE, reload = false, accessLost = true)
    }
    return MeetingWriteRefusal(
        message = specialEventProblem(failure),
        reload = failure.showsOutdatedList(),
        accessLost = false,
    )
}

package za.org.congregationassistant.ui

import za.org.congregationassistant.data.ApiException
import za.org.congregationassistant.data.EmergencyOverview
import za.org.congregationassistant.data.EmergencyParticipantOption
import za.org.congregationassistant.data.Family
import za.org.congregationassistant.data.FamilyList
import za.org.congregationassistant.data.FamilyMember
import za.org.congregationassistant.data.TerritoryGroup

/** What dialog People > Families has open. */
sealed interface FamilyDialog {
    data object Add : FamilyDialog
    data class Edit(val familyId: String) : FamilyDialog
    data class ConfirmDelete(val familyId: String) : FamilyDialog
}

/** People > Families. Never a family's emergency information or its invitations. */
data class FamiliesUiState(
    val list: FamilyList? = null,
    val loading: Boolean = false,
    val loadError: String? = null,
    val dialog: FamilyDialog? = null,
    /** The family [FamilyDialog.Edit] is open for, with its notes, which the list leaves out. Null until it is read. */
    val editing: Family? = null,
    val editingLoading: Boolean = false,
    /** Who can be a member: read again each time a family is added or edited. */
    val publishers: List<EmergencyParticipantOption> = emptyList(),
    val publishersLoading: Boolean = false,
    val publishersError: String? = null,
    val saving: Boolean = false,
    val dialogError: String? = null,
)

/** The families of one service group, under its heading. */
internal data class FamilyGroup(val id: Int, val label: String, val families: List<Family>)

/**
 * The families under their service groups, in the order WordPress sends them. By the group's id,
 * as two groups can have the same name.
 */
internal fun FamilyList.byGroup(): List<FamilyGroup> =
    families.groupBy(Family::groupId).map { (id, members) -> FamilyGroup(id, members.first().groupLabel, members) }

internal fun FamilyList.family(id: String): Family? = families.firstOrNull { it.id == id }

internal fun FamilyMember.fullName(): String =
    "$firstName $lastName".trim().ifEmpty { "Unnamed publisher" }

/** The groups a family can be in; its own too when that one is no longer active. */
internal fun FamilyList.groupChoices(editing: Family?): List<TerritoryGroup> =
    if (editing == null || groups.any { it.id == editing.groupId }) groups else groups + TerritoryGroup(editing.groupId, editing.groupLabel)

/**
 * Who the form can choose from. A member WordPress no longer offers (inactive, left, or in a group
 * this account does not have) stays in it, so that the family can be corrected.
 */
internal fun FamiliesUiState.memberChoices(): List<EmergencyParticipantOption> {
    val family = editing ?: return publishers
    // Not while they are still read, or could not be: the form then says that instead.
    if (publishers.isEmpty()) return publishers
    val known = publishers.mapTo(HashSet()) { it.id }
    return publishers + family.members.filter { it.participantId !in known }.map { member ->
        EmergencyParticipantOption(member.participantId, family.groupId, member.firstName, member.lastName, member.current)
    }
}

internal fun familyDialogStillOpen(dialog: FamilyDialog, list: FamilyList?): Boolean {
    list ?: return false
    return when (dialog) {
        FamilyDialog.Add -> true
        is FamilyDialog.Edit -> list.family(dialog.familyId) != null
        is FamilyDialog.ConfirmDelete -> list.family(dialog.familyId) != null
    }
}

/**
 * The emergency families read again. An account that may no longer manage them keeps nothing of
 * the Families page, and goes from there to Emergency info, which it may still see.
 */
internal fun AppUiState.withEmergencyFamilies(overview: EmergencyOverview): AppUiState {
    if (overview.canManageEmergency) return copy(emergency = overview)
    return copy(
        emergency = overview,
        emergencyManage = EmergencyManageUiState(),
        families = null,
        tab = if (tab == AppTab.FAMILIES) AppTab.EMERGENCY else tab,
        error = if (tab == AppTab.FAMILIES) FAMILIES_REFUSED_MESSAGE else error,
    )
}

/** This page without its dialog, and without what was read for it. */
internal fun FamiliesUiState.withoutDialog(): FamiliesUiState = copy(
    dialog = null,
    editing = null,
    editingLoading = false,
    publishers = emptyList(),
    publishersLoading = false,
    publishersError = null,
    dialogError = null,
)

/** Families come with plugin 0.1.336; Emergency info can add and edit them with an older one. */
internal const val FAMILIES_UPDATE_MESSAGE =
    "Ask an administrator to update the WordPress plugin to see the families here. " +
        "Until then, you can add and edit families under Emergency info."

internal const val FAMILIES_REFUSED_MESSAGE = "Your WordPress account may no longer manage families."

internal const val FAMILY_MOVE_REFUSED_MESSAGE =
    "A family can only move to another group while it has no members and no emergency information."

/** Letting a member send the family's reports also takes field service rights for the group. */
internal const val FAMILY_REPORTS_REFUSED_MESSAGE =
    "Your WordPress account can't choose who sends reports in this group. " +
        "Turn off “Can send reports” for every member, or ask an administrator."

/** What a refused Families load or save says, or null for the app's usual wording. */
internal fun familyProblem(error: Throwable): String? {
    if (error !is ApiException) return null
    return when {
        error.isMissingRoute() -> FAMILIES_UPDATE_MESSAGE
        // Changed meanwhile, and still there: WordPress says what to do with what was typed.
        error.errorCode() == "stale_row" -> error.message
        error.showsOutdatedList() -> "This family is no longer there. The list has been refreshed."
        error.errorCode() == "rekey_required" -> FAMILY_MOVE_REFUSED_MESSAGE
        // One group only: WordPress's own sentence.
        error.errorCode() == "group_forbidden" -> null
        error.status == 403 -> FAMILIES_REFUSED_MESSAGE
        else -> null
    }
}

/**
 * A refused write: a 403 for one group leaves the page as it is, any other one ends it.
 * [letsMembersReport] says the write let a member send the family's reports.
 */
internal fun familyWriteRefusal(failure: Throwable, letsMembersReport: Boolean): MeetingWriteRefusal {
    val oneGroup = (failure as? ApiException)?.errorCode() == "group_forbidden"
    return MeetingWriteRefusal(
        message = if (oneGroup && letsMembersReport) FAMILY_REPORTS_REFUSED_MESSAGE else familyProblem(failure),
        reload = failure.showsOutdatedList(),
        accessLost = failure.refusesTheScreen() && !oneGroup,
    )
}

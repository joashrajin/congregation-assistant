package za.org.congregationassistant.ui.screens

import android.content.ActivityNotFoundException
import android.content.Intent
import android.net.Uri
import androidx.compose.foundation.layout.Arrangement
import androidx.compose.foundation.layout.Column
import androidx.compose.foundation.layout.FlowRow
import androidx.compose.foundation.layout.PaddingValues
import androidx.compose.foundation.layout.Row
import androidx.compose.foundation.layout.fillMaxSize
import androidx.compose.foundation.layout.fillMaxWidth
import androidx.compose.foundation.layout.heightIn
import androidx.compose.foundation.lazy.LazyColumn
import androidx.compose.foundation.lazy.items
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
import za.org.congregationassistant.ui.components.AppPullToRefreshBox
import androidx.compose.runtime.Composable
import androidx.compose.runtime.LaunchedEffect
import androidx.compose.runtime.getValue
import androidx.compose.runtime.key
import androidx.compose.runtime.mutableIntStateOf
import androidx.compose.runtime.mutableStateOf
import androidx.compose.runtime.saveable.listSaver
import androidx.compose.runtime.saveable.rememberSaveable
import androidx.compose.runtime.setValue
import androidx.compose.ui.Alignment
import androidx.compose.ui.Modifier
import androidx.compose.ui.platform.LocalContext
import androidx.compose.ui.platform.testTag
import androidx.compose.ui.semantics.heading
import androidx.compose.ui.semantics.semantics
import za.org.congregationassistant.data.EmergencyAddress
import za.org.congregationassistant.data.EmergencyContact
import za.org.congregationassistant.data.EmergencyDeletionRequestSummary
import za.org.congregationassistant.data.EmergencyFamily
import za.org.congregationassistant.data.EmergencyFamilyWriteRequest
import za.org.congregationassistant.data.EmergencyOverview
import za.org.congregationassistant.data.PublisherEmergencyPayload
import za.org.congregationassistant.data.SelfEmergencyInfo
import za.org.congregationassistant.data.TerritoryGroup
import za.org.congregationassistant.ui.EmergencyContactsUiState
import za.org.congregationassistant.ui.EmergencyManageUiState
import za.org.congregationassistant.ui.SELF_EMERGENCY_NOT_PRIMARY_MESSAGE
import za.org.congregationassistant.ui.SELF_EMERGENCY_NO_FAMILY_MESSAGE
import za.org.congregationassistant.ui.SELF_EMERGENCY_UPDATE_MESSAGE
import za.org.congregationassistant.ui.SelfEmergencyUiState
import za.org.congregationassistant.ui.components.AppCard
import za.org.congregationassistant.ui.components.BulletRow
import za.org.congregationassistant.ui.components.InfoPanel
import za.org.congregationassistant.ui.components.InfoPanelSeverity
import za.org.congregationassistant.ui.components.LoadErrorPanel
import za.org.congregationassistant.ui.components.StatusBadge
import za.org.congregationassistant.ui.components.StatusKind
import za.org.congregationassistant.ui.theme.Dimens
import za.org.congregationassistant.ui.theme.accessibleOutlinedTextFieldColors

internal const val EMERGENCY_PULL_TO_REFRESH_TAG = "emergency-pull-to-refresh"
internal const val SELF_EMERGENCY_CARD_TAG = "self-emergency-card"
internal const val SELF_EMERGENCY_EDIT_TAG = "self-emergency-edit"
internal const val SELF_EMERGENCY_RETRY_TAG = "self-emergency-retry"
internal const val SELF_EMERGENCY_DIALOG_TAG = "self-emergency-dialog"
internal const val SELF_EMERGENCY_VIEW_TAG = "self-emergency-view"
internal const val SELF_EMERGENCY_REFRESH_TAG = "self-emergency-refresh"
internal const val SELF_EMERGENCY_CONFIRM_TAG = "self-emergency-confirm"

/** The families' emergency info of the groups this phone may see (emergency:read). */
@Composable
fun EmergencyScreen(
    overview: EmergencyOverview?,
    loading: Boolean,
    onRefresh: () -> Unit,
    contacts: EmergencyContactsUiState? = null,
    onShowContacts: (EmergencyFamily) -> Unit = {},
    onCloseContacts: () -> Unit = {},
    manage: EmergencyManageUiState = EmergencyManageUiState(),
    onOpenAddFamily: () -> Unit = {},
    onManageFamily: (String) -> Unit = {},
    onCloseFamilyDetail: () -> Unit = {},
    onOpenEditFamily: () -> Unit = {},
    onSaveFamily: (String?, EmergencyFamilyWriteRequest) -> Unit = { _, _ -> },
    onDismissFamilyEditor: () -> Unit = {},
    onDeleteFamily: (String) -> Unit = {},
    onOpenRecordEditor: (String?) -> Unit = {},
    onSaveRecord: (String, PublisherEmergencyPayload) -> Unit = { _, _ -> },
    onDismissRecordEditor: () -> Unit = {},
    onDeleteRecord: (String, String) -> Unit = { _, _ -> },
    onCreateInvite: (String, String, String?, Int) -> Unit = { _, _, _, _ -> },
    onRevokeInvite: (String, String) -> Unit = { _, _ -> },
    onLoadDeletionRequests: () -> Unit = {},
    onOpenDeletionRequest: (String) -> Unit = {},
    onResolveDeletionRequest: (String, Boolean) -> Unit = { _, _ -> },
    onDismissDeletionRequest: () -> Unit = {},
    onDismissManageMessage: () -> Unit = {},
    loadError: String? = null,
) {
    contacts?.let { state ->
        EmergencyContactsDialog(
            state = state,
            onRetry = { onShowContacts(state.family) },
            onDismiss = onCloseContacts,
        )
    }

    val groups = overview?.groups.orEmpty()
    val families = overview?.families.orEmpty()
    val canManage = overview?.canManageEmergency == true
    val familiesById = families.associate { it.id to it.name }

    if (canManage) {
        EmergencyManageDialogsHost(
            manage = manage,
            groups = groups,
            familiesById = familiesById,
            onDismissFamilyDetail = onCloseFamilyDetail,
            onOpenEditFamily = onOpenEditFamily,
            onSaveFamily = onSaveFamily,
            onDismissFamilyEditor = onDismissFamilyEditor,
            onDeleteFamily = onDeleteFamily,
            onOpenRecordEditor = onOpenRecordEditor,
            onSaveRecord = onSaveRecord,
            onDismissRecordEditor = onDismissRecordEditor,
            onDeleteRecord = onDeleteRecord,
            onCreateInvite = onCreateInvite,
            onRevokeInvite = onRevokeInvite,
            onResolveDeletionRequest = onResolveDeletionRequest,
            onDismissDeletionRequest = onDismissDeletionRequest,
        )
    }

    var showingRequests by rememberSaveable { mutableStateOf(false) }
    var selectedGroupId by rememberSaveable { mutableIntStateOf(0) }
    val effectiveGroupId = if (selectedGroupId > 0 && groups.any { it.id == selectedGroupId }) selectedGroupId else 0
    val effectiveRequestsMode = canManage && showingRequests

    LaunchedEffect(effectiveRequestsMode) {
        if (effectiveRequestsMode && manage.deletionRequests == null && !manage.deletionRequestsLoading) {
            onLoadDeletionRequests()
        }
    }

    AppPullToRefreshBox(
        isRefreshing = loading || (effectiveRequestsMode && manage.deletionRequestsLoading),
        onRefresh = {
            if (effectiveRequestsMode) {
                onLoadDeletionRequests()
            } else if (!loading) {
                onRefresh()
            }
        },
        modifier = Modifier
            .fillMaxSize()
            .testTag(EMERGENCY_PULL_TO_REFRESH_TAG),
    ) {
        LazyColumn(
            modifier = Modifier.fillMaxSize(),
            contentPadding = PaddingValues(
                horizontal = Dimens.screenPadding,
                vertical = Dimens.screenPaddingVertical,
            ),
            verticalArrangement = Arrangement.spacedBy(Dimens.listSpacing),
        ) {
            when {
                overview == null -> item {
                    if (loading) {
                        InfoPanel(
                            message = "Loading emergency info…",
                            severity = InfoPanelSeverity.Info,
                        )
                    } else {
                        LoadErrorPanel(
                            title = "Emergency info unavailable",
                            message = loadError ?: "Couldn’t load emergency info. Check your connection and try again.",
                            loading = false,
                            onRetry = onRefresh,
                        )
                    }
                }
                else -> {
                    if (canManage) {
                        manage.message?.let { msg ->
                            item(key = "manage-msg") {
                                InfoPanel(
                                    title = msg,
                                    message = "Emergency changes saved.",
                                    severity = InfoPanelSeverity.Success,
                                    onDismiss = onDismissManageMessage,
                                )
                            }
                        }
                        if (!manage.hasOpenDialog && manage.error != null) {
                            item(key = "manage-err") {
                                InfoPanel(
                                    title = "Emergency update failed",
                                    message = manage.error,
                                    severity = InfoPanelSeverity.Error,
                                    live = true,
                                    onDismiss = onDismissManageMessage,
                                )
                            }
                        }
                        item(key = "manage-tabs") {
                            FlowRow(
                                modifier = Modifier.fillMaxWidth(),
                                horizontalArrangement = Arrangement.spacedBy(Dimens.spaceXs),
                                verticalArrangement = Arrangement.spacedBy(Dimens.spaceXs),
                            ) {
                                FilterChip(
                                    selected = !showingRequests,
                                    onClick = { showingRequests = false },
                                    label = { Text("Families") },
                                )
                                FilterChip(
                                    selected = showingRequests,
                                    onClick = {
                                        showingRequests = true
                                        onLoadDeletionRequests()
                                    },
                                    label = { Text("Deletion requests") },
                                )
                            }
                        }
                        if (groups.size > 1) {
                            item(key = "manage-group-filter") {
                                FlowRow(
                                    modifier = Modifier.fillMaxWidth(),
                                    horizontalArrangement = Arrangement.spacedBy(Dimens.spaceXs),
                                    verticalArrangement = Arrangement.spacedBy(Dimens.spaceXs),
                                ) {
                                    FilterChip(
                                        selected = effectiveGroupId == 0,
                                        onClick = { selectedGroupId = 0 },
                                        label = { Text("All groups (${groups.size})") },
                                    )
                                    groups.forEach { g ->
                                        FilterChip(
                                            selected = effectiveGroupId == g.id,
                                            onClick = { selectedGroupId = g.id },
                                            label = { Text(g.label) },
                                        )
                                    }
                                }
                            }
                        }
                        if (!effectiveRequestsMode) {
                            item(key = "manage-add-family") {
                                Button(
                                    onClick = onOpenAddFamily,
                                    modifier = Modifier.fillMaxWidth().heightIn(min = Dimens.buttonHeight),
                                ) { Text("Add family") }
                            }
                        }
                    }

                    if (effectiveRequestsMode) {
                        val allRequests = manage.deletionRequests.orEmpty()
                        val visibleRequests = if (effectiveGroupId > 0) {
                            allRequests.filter { it.groupId == effectiveGroupId }
                        } else {
                            allRequests
                        }
                        if (manage.deletionRequestsLoading && manage.deletionRequests == null) {
                            item {
                                Text("Loading deletion requests…", style = MaterialTheme.typography.bodyLarge)
                            }
                        } else if (visibleRequests.isEmpty()) {
                            item {
                                InfoPanel(
                                    title = "No deletion requests",
                                    message = "No deletion requests are recorded for your groups.",
                                    severity = InfoPanelSeverity.Info,
                                )
                            }
                        } else {
                            items(visibleRequests, key = EmergencyDeletionRequestSummary::id) { req ->
                                EmergencyDeletionRequestCard(
                                    request = req,
                                    familyName = req.familyId?.let { familiesById[it] } ?: "Family",
                                    groupLabel = groupLabel(groups, req.groupId),
                                    onOpen = { onOpenDeletionRequest(req.id) },
                                )
                            }
                        }
                    } else {
                        val visibleFamilies = if (effectiveGroupId > 0) {
                            families.filter { it.groupId == effectiveGroupId }
                        } else {
                            families
                        }
                        if (visibleFamilies.isEmpty()) {
                            item {
                                InfoPanel(
                                    title = "No families yet",
                                    message = "There are no families in your groups yet.",
                                    severity = InfoPanelSeverity.Info,
                                )
                            }
                        } else {
                            item {
                                Text(
                                    if (visibleFamilies.size == 1) "1 family" else "${visibleFamilies.size} families",
                                    style = MaterialTheme.typography.bodyMedium,
                                    color = MaterialTheme.colorScheme.onSurfaceVariant,
                                )
                            }
                            items(visibleFamilies, key = EmergencyFamily::id) { family ->
                                EmergencyFamilyCard(
                                    family = family,
                                    groupLabel = if (groups.size > 1) groupLabel(groups, family.groupId) else null,
                                    canManage = canManage,
                                    onShowContacts = { onShowContacts(family) },
                                    onManage = { onManageFamily(family.id) },
                                )
                            }
                        }
                    }
                }
            }
        }
    }
}

/**
 * The phone's own family's record, over More or the Overview: read when it opens and on
 * Refresh, and kept only while it is open. Edit opens the form over it.
 */
@Composable
internal fun SelfEmergencyDialog(
    state: SelfEmergencyUiState,
    onRefresh: () -> Unit,
    onSave: (PublisherEmergencyPayload) -> Unit,
    onDismissMessage: () -> Unit,
    onDismiss: () -> Unit,
    /** The congregation asks for this record, so it can also be confirmed as it is. */
    showConfirmUpToDate: Boolean = false,
    onConfirmUpToDate: () -> Unit = {},
) {
    var showEditor by rememberSaveable { mutableStateOf(false) }
    var openedSavedCount by rememberSaveable { mutableIntStateOf(0) }
    LaunchedEffect(state.savedCount) {
        // The count starts again at 0 when Android has closed the app meanwhile: the next save must
        // still close the editor it brought back.
        if (state.savedCount < openedSavedCount) openedSavedCount = state.savedCount
        if (showEditor && state.savedCount > openedSavedCount) showEditor = false
    }
    // An open editor stays open through a refresh; it closes if the phone may no longer
    // change the record. Only a record read successfully that this phone may change is ever
    // edited, so a failed or unfinished read can never send an empty form over it.
    val editable = state.info?.takeIf { it.canEdit && !state.needsUpdate }
    val editorOpen = showEditor && editable != null
    if (showEditor && editable != null) {
        SelfEmergencyEditDialog(
            info = editable,
            saving = state.saving,
            error = state.saveError,
            onSave = onSave,
            onDismiss = {
                showEditor = false
                onDismissMessage()
            },
        )
    }
    AlertDialog(
        onDismissRequest = { if (!state.saving) onDismiss() },
        properties = secureDialogProperties(),
        modifier = Modifier.testTag(SELF_EMERGENCY_VIEW_TAG),
        title = {
            SecureDialogWindow()
            Text("Emergency info")
        },
        text = {
            Column(
                modifier = Modifier.verticalScroll(rememberScrollState()),
                verticalArrangement = Arrangement.spacedBy(Dimens.spaceMd),
            ) {
                SelfEmergencyContent(
                    state = state,
                    showSaveError = !editorOpen,
                    onEdit = {
                        onDismissMessage()
                        openedSavedCount = state.savedCount
                        showEditor = true
                    },
                    onRetry = onRefresh,
                    showConfirmUpToDate = showConfirmUpToDate,
                    onConfirmUpToDate = onConfirmUpToDate,
                )
            }
        },
        confirmButton = {
            TextButton(
                onClick = onRefresh,
                enabled = !state.loading && !state.saving,
                modifier = Modifier.testTag(SELF_EMERGENCY_REFRESH_TAG),
            ) { Text("Refresh") }
        },
        dismissButton = {
            TextButton(onClick = onDismiss, enabled = !state.saving) { Text("Close") }
        },
    )
}

/** What the family's card says, worked out from its state (see [selfEmergencyCardContent]). */
internal enum class SelfEmergencyCardKind {
    LOADING,
    NEEDS_UPDATE,
    LOAD_FAILED,
    NO_FAMILY,
    NOT_PRIMARY,
    EDITABLE,
}

internal fun selfEmergencyCardKind(state: SelfEmergencyUiState): SelfEmergencyCardKind {
    val info = state.info
    return when {
        state.needsUpdate -> SelfEmergencyCardKind.NEEDS_UPDATE
        info == null && state.loadError != null -> SelfEmergencyCardKind.LOAD_FAILED
        info == null -> SelfEmergencyCardKind.LOADING
        !info.hasFamily -> SelfEmergencyCardKind.NO_FAMILY
        !info.canEdit -> SelfEmergencyCardKind.NOT_PRIMARY
        else -> SelfEmergencyCardKind.EDITABLE
    }
}

/** "Still up to date" needs a record to say it of, and its version: a save after it sends the next one. */
internal fun selfEmergencyCanConfirm(info: SelfEmergencyInfo?): Boolean =
    info?.canEdit == true && info.hasRecord && info.updatedAt != null

/** For someone who isn't the family's primary contact: who can change it, and whether a record exists. */
internal fun selfEmergencyNotPrimaryText(hasRecord: Boolean): String =
    SELF_EMERGENCY_NOT_PRIMARY_MESSAGE + if (hasRecord) {
        " Your family has a record on file."
    } else {
        " Your family has no record on file yet."
    }

@Composable
private fun SelfEmergencyContent(
    state: SelfEmergencyUiState,
    showSaveError: Boolean,
    onEdit: () -> Unit,
    onRetry: () -> Unit,
    showConfirmUpToDate: Boolean = false,
    onConfirmUpToDate: () -> Unit = {},
) {
    val info: SelfEmergencyInfo? = state.info
    val kind = selfEmergencyCardKind(state)
    val hasRecord = info?.hasRecord == true

    Column(
        modifier = Modifier.testTag(SELF_EMERGENCY_CARD_TAG),
        verticalArrangement = Arrangement.spacedBy(Dimens.spaceSm),
    ) {
        Row(
            modifier = Modifier.fillMaxWidth(),
            horizontalArrangement = Arrangement.spacedBy(Dimens.spaceSm),
            verticalAlignment = Alignment.Top,
        ) {
            Column(
                modifier = Modifier.weight(1f),
                verticalArrangement = Arrangement.spacedBy(Dimens.spaceXs),
            ) {
                info?.familyName?.let { name ->
                    Text(
                        name,
                        style = MaterialTheme.typography.bodyMedium,
                        color = MaterialTheme.colorScheme.onSurfaceVariant,
                    )
                }
            }
            if (kind == SelfEmergencyCardKind.EDITABLE || kind == SelfEmergencyCardKind.NOT_PRIMARY) {
                StatusBadge(
                    kind = if (hasRecord) StatusKind.Active else StatusKind.Neutral,
                    label = if (hasRecord) "On file" else "No record",
                )
            }
        }

        state.message?.let { message ->
            InfoPanel(message = message, severity = InfoPanelSeverity.Success, live = true)
        }
        state.saveError?.takeIf { showSaveError }?.let { error ->
            InfoPanel(
                title = "Not saved",
                message = error,
                severity = InfoPanelSeverity.Error,
                live = true,
            )
        }

        when (kind) {
            SelfEmergencyCardKind.LOADING -> Text(
                "Loading your family's emergency info…",
                style = MaterialTheme.typography.bodyLarge,
            )
            SelfEmergencyCardKind.NEEDS_UPDATE -> InfoPanel(
                message = SELF_EMERGENCY_UPDATE_MESSAGE,
                severity = InfoPanelSeverity.Info,
            )
            SelfEmergencyCardKind.LOAD_FAILED -> Unit
            SelfEmergencyCardKind.NO_FAMILY -> InfoPanel(
                message = SELF_EMERGENCY_NO_FAMILY_MESSAGE,
                severity = InfoPanelSeverity.Info,
            )
            SelfEmergencyCardKind.NOT_PRIMARY -> InfoPanel(
                message = selfEmergencyNotPrimaryText(hasRecord),
                severity = InfoPanelSeverity.Info,
            )
            SelfEmergencyCardKind.EDITABLE -> info?.payload?.takeIf { hasRecord }?.let { SelfEmergencyDetails(it) }
        }

        // A read that failed: with nothing shown yet, or over the copy already shown.
        state.loadError?.takeIf { !state.needsUpdate && !state.loading }?.let { error ->
            InfoPanel(
                title = "Emergency info unavailable",
                message = error,
                severity = InfoPanelSeverity.Error,
                live = true,
            )
            OutlinedButton(
                onClick = onRetry,
                modifier = Modifier
                    .fillMaxWidth()
                    .heightIn(min = Dimens.buttonHeight)
                    .testTag(SELF_EMERGENCY_RETRY_TAG),
            ) { Text("Try again") }
        }

        if (kind == SelfEmergencyCardKind.EDITABLE) {
            Button(
                onClick = onEdit,
                enabled = state.canEdit && !state.saving,
                modifier = Modifier
                    .fillMaxWidth()
                    .heightIn(min = Dimens.buttonHeight)
                    .testTag(SELF_EMERGENCY_EDIT_TAG),
            ) {
                Text(if (hasRecord) "Edit emergency info" else "Add emergency info")
            }
            if (showConfirmUpToDate && selfEmergencyCanConfirm(info)) {
                OutlinedButton(
                    onClick = onConfirmUpToDate,
                    enabled = state.canEdit && !state.saving,
                    modifier = Modifier
                        .fillMaxWidth()
                        .heightIn(min = Dimens.buttonHeight)
                        .testTag(SELF_EMERGENCY_CONFIRM_TAG),
                ) {
                    Text("Still up to date")
                }
            }
        }
    }
}

/**
 * Every field of the family's record that is filled in, by its label, in the form's order. "Still
 * up to date" is said of all of them, so none is left out: also not the parts of an address that
 * the form does not have. Only map coordinates are, as nobody can check those by eye.
 */
internal fun selfEmergencyDetails(payload: PublisherEmergencyPayload): List<Pair<String, String>> {
    fun EmergencyAddress?.inOneLine(): String? = this
        ?.run { listOf(unit, line1, line2, suburb, city, province, postalCode, country) }
        ?.filterNot(String?::isNullOrBlank)
        ?.joinToString(", ")
    return listOf(
        "Contact name" to payload.contactName,
        "Contact phone" to payload.contactPhone,
        "Contact email" to payload.contactEmail,
        "Current address" to payload.currentAddress.inOneLine(),
        "Emergency contact name" to payload.emergencyContactName,
        "Relationship" to payload.emergencyContactRelationship,
        "Emergency contact phone" to payload.emergencyContactPhone,
        "Emergency contact email" to payload.emergencyContactEmail,
        "Emergency contact address" to payload.emergencyAddress.inOneLine(),
        "Additional notes" to payload.additionalNotes,
    ).mapNotNull { (label, value) -> value?.takeIf(String::isNotBlank)?.let { label to it } }
}

/** [selfEmergencyDetails], each label over its value, so neither is squeezed in the largest text. */
@Composable
internal fun SelfEmergencyDetails(payload: PublisherEmergencyPayload) {
    Column(verticalArrangement = Arrangement.spacedBy(Dimens.spaceSm)) {
        selfEmergencyDetails(payload).forEach { (label, value) ->
            Column(modifier = Modifier.fillMaxWidth().semantics(mergeDescendants = true) { }) {
                Text(
                    label,
                    style = MaterialTheme.typography.labelLarge,
                    color = MaterialTheme.colorScheme.onSurfaceVariant,
                )
                Text(value, style = MaterialTheme.typography.bodyLarge)
            }
        }
    }
}

/** The editor's fields as typed, kept across a configuration change and Android ending the app. */
internal data class SelfEmergencyDraft(
    val contactName: String = "",
    val contactPhone: String = "",
    val contactEmail: String = "",
    val addressLine1: String = "",
    val addressSuburb: String = "",
    val addressCity: String = "",
    val addressProvince: String = "",
    val addressPostalCode: String = "",
    val addressCountry: String = "",
    val emergencyContactName: String = "",
    val emergencyContactRelationship: String = "",
    val emergencyContactPhone: String = "",
    val emergencyContactEmail: String = "",
    val emergencyAddressLine1: String = "",
    val emergencyAddressCity: String = "",
    val emergencyAddressCountry: String = "",
    val additionalNotes: String = "",
) {
    fun fields(): List<String> = listOf(
        contactName, contactPhone, contactEmail,
        addressLine1, addressSuburb, addressCity, addressProvince, addressPostalCode, addressCountry,
        emergencyContactName, emergencyContactRelationship, emergencyContactPhone, emergencyContactEmail,
        emergencyAddressLine1, emergencyAddressCity, emergencyAddressCountry,
        additionalNotes,
    )

    /**
     * The record to save: what was typed, over [existing] so the fields this editor doesn't
     * show (a second address line, a unit, map coordinates) are kept, not cleared.
     */
    fun toPayload(existing: PublisherEmergencyPayload?): PublisherEmergencyPayload {
        fun String.orNull(): String? = trim().ifEmpty { null }
        val base = existing ?: PublisherEmergencyPayload()
        val current = base.currentAddress ?: EmergencyAddress()
        val emergency = base.emergencyAddress ?: EmergencyAddress()
        return base.copy(
            contactName = contactName.orNull(),
            contactPhone = contactPhone.orNull(),
            contactEmail = contactEmail.orNull(),
            currentAddress = current.copy(
                line1 = addressLine1.orNull(),
                suburb = addressSuburb.orNull(),
                city = addressCity.orNull(),
                province = addressProvince.orNull(),
                postalCode = addressPostalCode.orNull(),
                country = addressCountry.orNull(),
            ),
            emergencyContactName = emergencyContactName.orNull(),
            emergencyContactRelationship = emergencyContactRelationship.orNull(),
            emergencyContactPhone = emergencyContactPhone.orNull(),
            emergencyContactEmail = emergencyContactEmail.orNull(),
            emergencyAddress = emergency.copy(
                line1 = emergencyAddressLine1.orNull(),
                city = emergencyAddressCity.orNull(),
                country = emergencyAddressCountry.orNull(),
            ),
            additionalNotes = additionalNotes.orNull(),
        )
    }

    companion object {
        fun from(payload: PublisherEmergencyPayload?): SelfEmergencyDraft = SelfEmergencyDraft(
            contactName = payload?.contactName.orEmpty(),
            contactPhone = payload?.contactPhone.orEmpty(),
            contactEmail = payload?.contactEmail.orEmpty(),
            addressLine1 = payload?.currentAddress?.line1.orEmpty(),
            addressSuburb = payload?.currentAddress?.suburb.orEmpty(),
            addressCity = payload?.currentAddress?.city.orEmpty(),
            addressProvince = payload?.currentAddress?.province.orEmpty(),
            addressPostalCode = payload?.currentAddress?.postalCode.orEmpty(),
            addressCountry = payload?.currentAddress?.country.orEmpty(),
            emergencyContactName = payload?.emergencyContactName.orEmpty(),
            emergencyContactRelationship = payload?.emergencyContactRelationship.orEmpty(),
            emergencyContactPhone = payload?.emergencyContactPhone.orEmpty(),
            emergencyContactEmail = payload?.emergencyContactEmail.orEmpty(),
            emergencyAddressLine1 = payload?.emergencyAddress?.line1.orEmpty(),
            emergencyAddressCity = payload?.emergencyAddress?.city.orEmpty(),
            emergencyAddressCountry = payload?.emergencyAddress?.country.orEmpty(),
            additionalNotes = payload?.additionalNotes.orEmpty(),
        )

        fun fromFields(fields: List<String>): SelfEmergencyDraft {
            require(fields.size == FIELD_COUNT)
            return SelfEmergencyDraft(
                fields[0], fields[1], fields[2],
                fields[3], fields[4], fields[5], fields[6], fields[7], fields[8],
                fields[9], fields[10], fields[11], fields[12],
                fields[13], fields[14], fields[15],
                fields[16],
            )
        }

        const val FIELD_COUNT = 17

        val Saver = listSaver<SelfEmergencyDraft, String>(
            save = { it.fields() },
            restore = { fromFields(it) },
        )
    }
}

@Composable
private fun SelfEmergencyEditDialog(
    info: SelfEmergencyInfo,
    saving: Boolean,
    error: String?,
    onSave: (PublisherEmergencyPayload) -> Unit,
    onDismiss: () -> Unit,
) {
    // The fields start from the record as read, and start again when it holds other details (read
    // after somebody changed it), so a save always goes over the details shown. Not when only its
    // version is new: "Still up to date" changes nothing, so what was typed stays.
    // Keyed, as saved state is found again whatever its inputs were: a draft Android kept would
    // otherwise come back over a changed record, and be saved with that one's version.
    var draft by key(info.familyId, info.payload) {
        rememberSaveable(stateSaver = SelfEmergencyDraft.Saver) { mutableStateOf(SelfEmergencyDraft.from(info.payload)) }
    }
    var failedTries by rememberSaveable { mutableIntStateOf(0) }
    LaunchedEffect(error) { if (error != null) failedTries += 1 }
    val tfColors = accessibleOutlinedTextFieldColors()

    @Composable
    fun Field(label: String, value: String, singleLine: Boolean = true, onValueChange: (String) -> Unit) {
        OutlinedTextField(
            value = value,
            onValueChange = onValueChange,
            label = { Text(label) },
            singleLine = singleLine,
            minLines = if (singleLine) 1 else 2,
            enabled = !saving,
            colors = tfColors,
            modifier = Modifier.fillMaxWidth(),
        )
    }

    @Composable
    fun Heading(text: String) {
        Text(
            text,
            style = MaterialTheme.typography.titleSmall,
            modifier = Modifier.semantics { heading() },
        )
    }

    FormAlertDialog(
        onDismissRequest = { if (!saving) onDismiss() },
        modifier = Modifier.testTag(SELF_EMERGENCY_DIALOG_TAG),
        // Seventeen fields: a tap just outside never throws what was typed away.
        dismissOnClickOutside = false,
        title = { Text("Emergency info") },
        text = {
            ScrollingDialogBody(problem = error, tries = failedTries) {
                Heading("Contact info")
                Field("Contact name", draft.contactName) { draft = draft.copy(contactName = it) }
                Field("Contact phone", draft.contactPhone) { draft = draft.copy(contactPhone = it) }
                Field("Contact email", draft.contactEmail) { draft = draft.copy(contactEmail = it) }

                Heading("Current address")
                Field("Street address line 1", draft.addressLine1) { draft = draft.copy(addressLine1 = it) }
                Field("Suburb", draft.addressSuburb) { draft = draft.copy(addressSuburb = it) }
                Field("City", draft.addressCity) { draft = draft.copy(addressCity = it) }
                Field("Province", draft.addressProvince) { draft = draft.copy(addressProvince = it) }
                Field("Postal code", draft.addressPostalCode) { draft = draft.copy(addressPostalCode = it) }
                Field("Country", draft.addressCountry) { draft = draft.copy(addressCountry = it) }

                Heading("Emergency contact")
                Field("Emergency contact name", draft.emergencyContactName) {
                    draft = draft.copy(emergencyContactName = it)
                }
                Field("Relationship (e.g. Brother, Friend)", draft.emergencyContactRelationship) {
                    draft = draft.copy(emergencyContactRelationship = it)
                }
                Field("Emergency contact phone", draft.emergencyContactPhone) {
                    draft = draft.copy(emergencyContactPhone = it)
                }
                Field("Emergency contact email", draft.emergencyContactEmail) {
                    draft = draft.copy(emergencyContactEmail = it)
                }

                Heading("Emergency contact address")
                Field("Emergency street address", draft.emergencyAddressLine1) {
                    draft = draft.copy(emergencyAddressLine1 = it)
                }
                Field("Emergency city", draft.emergencyAddressCity) { draft = draft.copy(emergencyAddressCity = it) }
                Field("Emergency country", draft.emergencyAddressCountry) {
                    draft = draft.copy(emergencyAddressCountry = it)
                }

                Heading("Additional notes")
                Field("Additional notes (optional)", draft.additionalNotes, singleLine = false) {
                    draft = draft.copy(additionalNotes = it)
                }
            }
        },
        confirmButton = {
            Button(
                enabled = !saving,
                onClick = { onSave(draft.toPayload(info.payload)) },
            ) {
                Text(if (saving) "Saving…" else "Save")
            }
        },
        dismissButton = {
            TextButton(enabled = !saving, onClick = onDismiss) { Text("Cancel") }
        },
    )
}

private fun groupLabel(groups: List<TerritoryGroup>, groupId: Int): String =
    groups.firstOrNull { it.id == groupId }?.label ?: "Group $groupId"

@Composable
private fun EmergencyFamilyCard(
    family: EmergencyFamily,
    groupLabel: String?,
    canManage: Boolean,
    onShowContacts: () -> Unit,
    onManage: () -> Unit,
) {
    AppCard {
        Row(
            modifier = Modifier.fillMaxWidth(),
            horizontalArrangement = Arrangement.spacedBy(Dimens.spaceSm),
            verticalAlignment = Alignment.Top,
        ) {
            Column(
                modifier = Modifier.weight(1f),
                verticalArrangement = Arrangement.spacedBy(Dimens.spaceXs),
            ) {
                Text(
                    family.name,
                    style = MaterialTheme.typography.titleMedium,
                    modifier = Modifier.semantics { heading() },
                )
                val sub = if (groupLabel != null) {
                    "${memberLabel(family.memberCount)} \u00b7 $groupLabel"
                } else {
                    memberLabel(family.memberCount)
                }
                Text(
                    sub,
                    style = MaterialTheme.typography.bodyMedium,
                    color = MaterialTheme.colorScheme.onSurfaceVariant,
                )
            }
            StatusBadge(
                kind = if (family.hasRecord) StatusKind.Active else StatusKind.Neutral,
                label = if (family.hasRecord) "On file" else "No record",
            )
        }
        if (family.hasActiveInvite) {
            BulletRow("The family has an open invite.")
        }
        if (family.hasRecord) {
            OutlinedButton(
                onClick = onShowContacts,
                modifier = Modifier.fillMaxWidth().heightIn(min = Dimens.buttonHeight),
            ) { Text("Show contacts") }
        }
        if (canManage) {
            Button(
                onClick = onManage,
                modifier = Modifier.fillMaxWidth().heightIn(min = Dimens.buttonHeight),
            ) { Text("Manage") }
        }
    }
}

@Composable
private fun EmergencyDeletionRequestCard(
    request: EmergencyDeletionRequestSummary,
    familyName: String,
    groupLabel: String,
    onOpen: () -> Unit,
) {
    AppCard {
        Row(
            modifier = Modifier.fillMaxWidth(),
            horizontalArrangement = Arrangement.spacedBy(Dimens.spaceSm),
            verticalAlignment = Alignment.Top,
        ) {
            Column(
                modifier = Modifier.weight(1f),
                verticalArrangement = Arrangement.spacedBy(Dimens.spaceXs),
            ) {
                Text(
                    familyName,
                    style = MaterialTheme.typography.titleMedium,
                    modifier = Modifier.semantics { heading() },
                )
                val sub = buildList {
                    add(groupLabel)
                    request.requestedAt?.let { add("Requested $it") }
                }.joinToString(" \u00b7 ")
                Text(
                    sub,
                    style = MaterialTheme.typography.bodyMedium,
                    color = MaterialTheme.colorScheme.onSurfaceVariant,
                )
            }
            StatusBadge(
                kind = if (request.status == "resolved") StatusKind.Neutral else StatusKind.NeedsReview,
                label = if (request.status == "resolved") "Resolved" else "Open",
            )
        }
        OutlinedButton(
            onClick = onOpen,
            modifier = Modifier.fillMaxWidth().heightIn(min = Dimens.buttonHeight),
        ) { Text("Reveal & resolve") }
    }
}

/** Names, relationship and phone numbers only; addresses and notes stay in WordPress. */
@Composable
private fun EmergencyContactsDialog(
    state: EmergencyContactsUiState,
    onRetry: () -> Unit,
    onDismiss: () -> Unit,
) {
    AlertDialog(
        onDismissRequest = onDismiss,
        properties = secureDialogProperties(),
        title = {
            SecureDialogWindow()
            Text(state.family.name)
        },
        text = {
            Column(
                modifier = Modifier.verticalScroll(rememberScrollState()),
                verticalArrangement = Arrangement.spacedBy(Dimens.spaceMd),
            ) {
                val contacts = state.contacts
                when {
                    contacts != null && contacts.household == null && contacts.emergency == null -> Text(
                        "No contacts in this record.",
                        style = MaterialTheme.typography.bodyLarge,
                    )
                    contacts != null -> {
                        contacts.household?.let { EmergencyContactBlock("Family contact", it) }
                        contacts.emergency?.let { EmergencyContactBlock("Emergency contact", it) }
                    }
                    state.loading -> Text("Loading contacts…", style = MaterialTheme.typography.bodyLarge)
                    else -> {
                        InfoPanel(
                            title = "Contacts unavailable",
                            message = state.error ?: "Try again.",
                            severity = InfoPanelSeverity.Error,
                            live = true,
                        )
                        OutlinedButton(
                            onClick = onRetry,
                            modifier = Modifier.fillMaxWidth().heightIn(min = Dimens.buttonHeight),
                        ) { Text("Try again") }
                    }
                }
            }
        },
        confirmButton = {},
        dismissButton = {
            TextButton(onClick = onDismiss) { Text("Close") }
        },
    )
}

@Composable
private fun EmergencyContactBlock(title: String, contact: EmergencyContact) {
    val context = LocalContext.current
    Column(verticalArrangement = Arrangement.spacedBy(Dimens.spaceXs)) {
        Text(
            title,
            style = MaterialTheme.typography.titleSmall,
            modifier = Modifier.semantics { heading() },
        )
        contact.name?.let { name ->
            Text(
                contact.relationship?.let { "$name ($it)" } ?: name,
                style = MaterialTheme.typography.bodyLarge,
            )
        }
        contact.phone?.let { phone ->
            Text(phone, style = MaterialTheme.typography.bodyLarge)
            dialableNumber(phone)?.let { number ->
                OutlinedButton(
                    onClick = {
                        try {
                            context.startActivity(Intent(Intent.ACTION_DIAL, Uri.fromParts("tel", number, null)))
                        } catch (_: ActivityNotFoundException) {
                        }
                    },
                    modifier = Modifier.fillMaxWidth().heightIn(min = Dimens.buttonHeight),
                ) { Text("Call ${contact.name ?: phone}") }
            }
        }
    }
}

internal fun dialableNumber(typed: String): String? =
    PHONE_NUMBER_RUN.findAll(typed)
        .map { run -> run.value.filter { it == '+' || it in '0'..'9' } }
        .firstOrNull { number -> number.count { it in '0'..'9' } in MIN_PHONE_DIGITS..MAX_PHONE_DIGITS }

private val PHONE_NUMBER_RUN = Regex("""\+?[0-9][0-9 \u00A0().-]*""")
private const val MIN_PHONE_DIGITS = 3
private const val MAX_PHONE_DIGITS = 20

internal fun memberLabel(memberCount: Int): String =
    if (memberCount == 1) "1 member" else "$memberCount members"

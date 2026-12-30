package za.org.congregationassistant.ui.screens

import androidx.compose.foundation.layout.Arrangement
import androidx.compose.foundation.layout.Column
import androidx.compose.foundation.layout.FlowRow
import androidx.compose.foundation.layout.PaddingValues
import androidx.compose.foundation.layout.fillMaxWidth
import androidx.compose.foundation.layout.heightIn
import androidx.compose.foundation.lazy.LazyListScope
import androidx.compose.foundation.lazy.items
import androidx.compose.foundation.selection.selectableGroup
import androidx.compose.material3.AlertDialog
import androidx.compose.material3.Button
import androidx.compose.material3.MaterialTheme
import androidx.compose.material3.OutlinedButton
import androidx.compose.material3.Text
import androidx.compose.material3.TextButton
import androidx.compose.runtime.Composable
import androidx.compose.runtime.getValue
import androidx.compose.runtime.mutableIntStateOf
import androidx.compose.runtime.mutableStateOf
import androidx.compose.runtime.saveable.rememberSaveable
import androidx.compose.runtime.setValue
import androidx.compose.ui.Modifier
import androidx.compose.ui.platform.testTag
import androidx.compose.ui.semantics.contentDescription
import androidx.compose.ui.semantics.heading
import androidx.compose.ui.semantics.semantics
import java.time.LocalDate
import java.time.OffsetDateTime
import java.time.YearMonth
import java.time.ZoneId
import java.time.format.DateTimeParseException
import za.org.congregationassistant.data.AuxiliaryPioneerApplication
import za.org.congregationassistant.data.AuxiliaryPioneerForm
import za.org.congregationassistant.data.AuxiliaryPioneerMonth
import za.org.congregationassistant.data.AuxiliaryPioneerRequest
import za.org.congregationassistant.ui.AUXILIARY_OWN_APPLICATION_MESSAGE
import za.org.congregationassistant.ui.AUXILIARY_PIONEER_UPDATE_MESSAGE
import za.org.congregationassistant.ui.AuxiliaryApplicationsUiState
import za.org.congregationassistant.ui.AuxiliaryPioneerUiState
import za.org.congregationassistant.ui.auxiliaryMonthLabel
import za.org.congregationassistant.ui.components.AppCard
import za.org.congregationassistant.ui.components.ButtonProgressIndicator
import za.org.congregationassistant.ui.components.CheckboxRow
import za.org.congregationassistant.ui.components.InfoPanel
import za.org.congregationassistant.ui.components.InfoPanelSeverity
import za.org.congregationassistant.ui.components.SectionHeading
import za.org.congregationassistant.ui.components.SelectableChoiceRow
import za.org.congregationassistant.ui.components.StatusBadge
import za.org.congregationassistant.ui.components.StatusKind
import za.org.congregationassistant.ui.pioneerDayLabel
import za.org.congregationassistant.ui.theme.Dimens

// The form's wording: contracts/fixtures/mobile-auxiliary-pioneer-v1.json "wording", which the
// iPhone/iPad web app and WordPress show too.
internal const val AUXILIARY_FORM_TITLE = "Application for auxiliary pioneer service"
internal const val AUXILIARY_CONTINUOUS_LABEL = "I wish to serve continuously as an auxiliary pioneer until further notice"
internal const val AUXILIARY_DECLARATION =
    "I am of good moral standing and habits. I have made plans that will enable me to meet the hour requirement."
internal const val AUXILIARY_SEND_LABEL = "Send"
internal const val AUXILIARY_WITHDRAW_LABEL = "Withdraw"
internal const val AUXILIARY_APPROVER_SECTION = "Auxiliary pioneer applications"
internal const val AUXILIARY_APPROVE_LABEL = "Approve"
internal const val AUXILIARY_DECLINE_LABEL = "Not approved"
/** WordPress's own words when the declaration is not ticked. */
internal const val AUXILIARY_DECLARATION_REQUIRED = "Tick the box to confirm the declaration."

internal const val AUXILIARY_SECTION_TAG = "auxiliary-pioneer-section"
internal const val AUXILIARY_HEADING_ITEM = "auxiliary-heading"
internal const val AUXILIARY_NOT_LOADED = "Your applications could not be loaded. Pull down to try again."
internal const val AUXILIARY_APPLY_TAG = "auxiliary-pioneer-apply"
internal const val AUXILIARY_SEND_TAG = "auxiliary-pioneer-send"
internal const val AUXILIARY_DECLARATION_TAG = "auxiliary-pioneer-declaration"
internal const val AUXILIARY_APPLICATIONS_HEADING_TAG = "auxiliary-applications-heading"
internal const val AUXILIARY_DECISION_CONFIRM_TAG = "auxiliary-decision-confirm"
internal fun auxiliaryApplicationTag(id: String) = "auxiliary-application:$id"
internal fun auxiliaryWithdrawTag(id: String) = "auxiliary-withdraw:$id"
internal fun auxiliaryApproveTag(id: String) = "auxiliary-approve:$id"
internal fun auxiliaryDeclineTag(id: String) = "auxiliary-decline:$id"
internal fun auxiliaryAnsweredTag(id: String) = "auxiliary-answered:$id"
internal fun auxiliaryOwnTag(id: String) = "auxiliary-own:$id"

/** An application's status as every screen names it. */
internal fun auxiliaryStatusLabel(status: String): String = when (status) {
    "open" -> "Waiting for approval"
    "approved" -> "Approved"
    "declined" -> "Not approved"
    "withdrawn" -> "Withdrawn"
    else -> "Sent"
}

internal fun auxiliaryStatusKind(status: String): StatusKind = when (status) {
    "open" -> StatusKind.Today
    "approved" -> StatusKind.Active
    "declined" -> StatusKind.Cancelled
    else -> StatusKind.Neutral
}

/** Why the publisher cannot apply now, in the words WordPress uses when it refuses. */
internal fun auxiliaryReasonText(reason: String?): String = when (reason) {
    "not_baptized" -> "Only baptized publishers can apply to auxiliary pioneer."
    "already_pioneer" -> "You are already a pioneer, so you do not need to apply."
    "already_continuous" -> "You are already a continuous auxiliary pioneer, so you do not need to apply."
    "not_active" -> "Only current publishers can apply to auxiliary pioneer."
    else -> "You cannot apply to auxiliary pioneer now."
}

/** Whether the form can be opened: WordPress says the publisher may apply and offers a month. */
internal fun auxiliaryCanApply(form: AuxiliaryPioneerForm?): Boolean =
    form != null && form.eligible && form.openMonths.isNotEmpty()

/**
 * Whether the Field service page shows the Auxiliary pioneer section: the publisher can apply
 * now, or has an application to show. A pioneer, or anyone else with neither, sees nothing.
 */
internal fun auxiliarySectionShown(state: AuxiliaryPioneerUiState?): Boolean {
    val form = state?.form ?: return false
    return !state.unavailable && (auxiliaryCanApply(form) || form.applications.isNotEmpty())
}

/** The day an application was sent or answered, in the phone's time zone; null when unknown. */
internal fun auxiliaryDayLabel(iso: String?, zone: ZoneId): String? = iso?.let {
    try {
        pioneerDayLabel(OffsetDateTime.parse(it).atZoneSameInstant(zone).toLocalDate())
    } catch (_: DateTimeParseException) {
        null
    }
}

/**
 * The Auxiliary pioneer section of the Field service page, under My report: the publisher's
 * applications with their status, and the way into the form while a month can be applied for.
 */
internal fun LazyListScope.auxiliaryPioneerItems(
    state: AuxiliaryPioneerUiState?,
    /** The form is open: its own dialog shows a refusal, so the page does not repeat it. */
    formOpen: Boolean,
    onApply: () -> Unit,
    onWithdraw: (String) -> Unit,
    zone: ZoneId = ZoneId.systemDefault(),
    /** Opened by its row of More: then there is always an answer, also when there is nothing to apply for. */
    askedFor: Boolean = false,
) {
    if (state == null || !(askedFor || auxiliarySectionShown(state))) return
    item(key = AUXILIARY_HEADING_ITEM) {
        SectionHeading("Auxiliary pioneer", modifier = Modifier.testTag(AUXILIARY_SECTION_TAG))
    }
    val form = state.form
    if (form == null) {
        item(key = "auxiliary-not-loaded") {
            Text(
                when {
                    state.loading -> "Loading your applications…"
                    state.unavailable -> auxiliaryReasonText(null)
                    else -> AUXILIARY_NOT_LOADED
                },
                style = MaterialTheme.typography.bodyMedium,
                color = MaterialTheme.colorScheme.onSurfaceVariant,
            )
        }
        return
    }
    state.message?.let { message ->
        item(key = "auxiliary-message") {
            InfoPanel(message = message, severity = InfoPanelSeverity.Success, live = true)
        }
    }
    state.saveError?.takeIf { !formOpen }?.let { problem ->
        item(key = "auxiliary-error") {
            InfoPanel(title = "Not sent", message = problem, severity = InfoPanelSeverity.Error, live = true)
        }
    }
    items(form.applications, key = { "auxiliary:${it.id}" }) { application ->
        AuxiliaryApplicationCard(
            application = application,
            enabled = !state.saving && !state.loading,
            zone = zone,
            onWithdraw = { onWithdraw(application.id) },
        )
    }
    if (auxiliaryCanApply(form)) {
        item(key = "auxiliary-apply") {
            AppCard {
                Text(
                    "Apply to serve as an auxiliary pioneer for a month. The elders answer your application here.",
                    style = MaterialTheme.typography.bodyMedium,
                )
                Button(
                    onClick = onApply,
                    enabled = !state.saving && !state.loading,
                    modifier = Modifier
                        .fillMaxWidth()
                        .heightIn(min = Dimens.buttonHeight)
                        .testTag(AUXILIARY_APPLY_TAG),
                ) { Text("Apply to auxiliary pioneer") }
            }
        }
    } else if (!form.eligible || form.applications.isEmpty()) {
        item(key = "auxiliary-reason") {
            Text(
                auxiliaryReasonText(form.reason),
                style = MaterialTheme.typography.bodyMedium,
                color = MaterialTheme.colorScheme.onSurfaceVariant,
            )
        }
    }
}

@Composable
private fun AuxiliaryApplicationCard(
    application: AuxiliaryPioneerApplication,
    enabled: Boolean,
    zone: ZoneId,
    onWithdraw: () -> Unit,
) {
    var withdrawing by rememberSaveable { mutableStateOf(false) }
    val month = auxiliaryMonthLabel(application.month, application.year)
    AppCard(
        modifier = Modifier.testTag(auxiliaryApplicationTag(application.id)),
        verticalArrangement = Arrangement.spacedBy(Dimens.spaceXs),
    ) {
        Text(month, style = MaterialTheme.typography.titleMedium, modifier = Modifier.semantics { heading() })
        StatusBadge(kind = auxiliaryStatusKind(application.status), label = auxiliaryStatusLabel(application.status))
        if (application.continuous) {
            Text("Continuously, until further notice", style = MaterialTheme.typography.bodyMedium)
        }
        auxiliaryDayLabel(application.createdAt, zone)?.let {
            Text("Sent $it", style = MaterialTheme.typography.bodyMedium, color = MaterialTheme.colorScheme.onSurfaceVariant)
        }
        if (application.status == "open") {
            OutlinedButton(
                onClick = { withdrawing = true },
                enabled = enabled,
                modifier = Modifier
                    .heightIn(min = Dimens.minTouchTarget)
                    .semantics { contentDescription = "Withdraw the application for $month" }
                    .testTag(auxiliaryWithdrawTag(application.id)),
            ) { Text(AUXILIARY_WITHDRAW_LABEL) }
        }
    }
    if (withdrawing) {
        AlertDialog(
            onDismissRequest = { withdrawing = false },
            properties = secureDialogProperties(),
            title = {
                SecureDialogWindow()
                Text("Withdraw this application?")
            },
            text = { Text("$month. You can apply again while the month is still open.") },
            confirmButton = {
                TextButton(
                    onClick = {
                        withdrawing = false
                        onWithdraw()
                    },
                ) { Text(AUXILIARY_WITHDRAW_LABEL) }
            },
            dismissButton = { TextButton(onClick = { withdrawing = false }) { Text("Cancel") } },
        )
    }
}

/** What the form sends, or what is still missing on it. */
internal sealed interface AuxiliaryApplicationDraft {
    data class Valid(val month: AuxiliaryPioneerMonth, val continuous: Boolean) : AuxiliaryApplicationDraft
    data class Invalid(val message: String) : AuxiliaryApplicationDraft
}

internal fun auxiliaryApplicationDraft(
    form: AuxiliaryPioneerForm,
    /** The chosen month's place among the open months. */
    monthIndex: Int,
    continuous: Boolean,
    declared: Boolean,
): AuxiliaryApplicationDraft {
    val month = form.openMonths.getOrNull(monthIndex)
        ?: return AuxiliaryApplicationDraft.Invalid("Choose the month.")
    if (!declared) return AuxiliaryApplicationDraft.Invalid(AUXILIARY_DECLARATION_REQUIRED)
    return AuxiliaryApplicationDraft.Valid(month, continuous)
}

/**
 * The application for auxiliary pioneer service (the S-205b's own part): the month, whether
 * to serve continuously, the declaration, and the applicant's name and today's date.
 */
@Composable
internal fun AuxiliaryPioneerFormDialog(
    form: AuxiliaryPioneerForm,
    saving: Boolean,
    error: String?,
    onSend: (year: Int, month: Int, continuous: Boolean) -> Unit,
    onDismiss: () -> Unit,
) {
    var monthIndex by rememberSaveable { mutableIntStateOf(0) }
    var continuous by rememberSaveable { mutableStateOf(false) }
    var declared by rememberSaveable { mutableStateOf(false) }
    var problem by rememberSaveable { mutableStateOf<String?>(null) }
    var tries by rememberSaveable { mutableIntStateOf(0) }
    FormAlertDialog(
        onDismissRequest = { if (!saving) onDismiss() },
        dismissOnClickOutside = false,
        title = { Text(AUXILIARY_FORM_TITLE) },
        text = {
            ScrollingDialogBody(problem = problem ?: error, problemTitle = "Not sent", tries = tries) {
                Text("Month", style = MaterialTheme.typography.titleSmall)
                Column(modifier = Modifier.selectableGroup()) {
                    form.openMonths.forEachIndexed { index, month ->
                        SelectableChoiceRow(
                            title = auxiliaryMonthLabel(month.month, month.year),
                            explanation = null,
                            selected = index == monthIndex,
                            enabled = !saving,
                            onSelect = {
                                monthIndex = index
                                problem = null
                            },
                        )
                    }
                }
                CheckboxRow(
                    title = AUXILIARY_CONTINUOUS_LABEL,
                    checked = continuous,
                    enabled = !saving,
                    onCheckedChange = { continuous = it },
                    contentPadding = PaddingValues(vertical = Dimens.spaceSm),
                )
                CheckboxRow(
                    title = AUXILIARY_DECLARATION,
                    checked = declared,
                    enabled = !saving,
                    onCheckedChange = {
                        declared = it
                        problem = null
                    },
                    modifier = Modifier.testTag(AUXILIARY_DECLARATION_TAG),
                    contentPadding = PaddingValues(vertical = Dimens.spaceSm),
                )
                if (form.applicantName.isNotBlank()) {
                    Text("Name: ${form.applicantName}", style = MaterialTheme.typography.bodyLarge)
                }
                Text("Date: ${pioneerDayLabel(form.today)}", style = MaterialTheme.typography.bodyLarge)
            }
        },
        confirmButton = {
            Button(
                onClick = {
                    tries++
                    when (val draft = auxiliaryApplicationDraft(form, monthIndex, continuous, declared)) {
                        is AuxiliaryApplicationDraft.Invalid -> problem = draft.message
                        is AuxiliaryApplicationDraft.Valid -> {
                            problem = null
                            onSend(draft.month.year, draft.month.month, draft.continuous)
                        }
                    }
                },
                enabled = !saving,
                modifier = Modifier.testTag(AUXILIARY_SEND_TAG),
            ) {
                if (saving) ButtonProgressIndicator() else Text(AUXILIARY_SEND_LABEL)
            }
        },
        dismissButton = { TextButton(onClick = onDismiss, enabled = !saving) { Text("Cancel") } },
    )
}

// ---- More > Requests: the applications an approver answers ----------------------------

/** "Auxiliary pioneer applications (2)" once the list is loaded. */
internal fun auxiliaryApplicationsHeading(open: Int?): String =
    if (open == null) AUXILIARY_APPROVER_SECTION else "$AUXILIARY_APPROVER_SECTION ($open)"

/** What the question asks before an application is answered. */
internal fun auxiliaryDecisionQuestion(approve: Boolean): String =
    if (approve) "Approve this application?" else "Answer “Not approved”?"

/** Whether the month applied for has started on the congregation's date [today]. */
internal fun auxiliaryMonthStarted(application: AuxiliaryPioneerRequest, today: LocalDate): Boolean =
    !YearMonth.of(application.year, application.month).isAfter(YearMonth.from(today))

/**
 * Who and which month, and what the answer does, under [auxiliaryDecisionQuestion]. Continuous
 * service is ticked on the record when the approved month starts, so only an application for
 * a month that [monthStarted] is said to be ticked on approval.
 */
internal fun auxiliaryDecisionExplanation(
    application: AuxiliaryPioneerRequest,
    approve: Boolean,
    monthStarted: Boolean,
): String {
    val month = auxiliaryMonthLabel(application.month, application.year)
    val who = "${application.displayName}, $month."
    return when {
        !approve -> "$who They will be told it was not approved."
        application.continuous && monthStarted ->
            "$who They asked to serve continuously, so Continuous auxiliary pioneer is ticked on their record. " +
                "They will be told it was approved."
        application.continuous ->
            "$who They asked to serve continuously, so “Continuous auxiliary pioneer” will be ticked on their " +
                "record when $month starts. They will be told it was approved."
        else -> "$who They will be told it was approved."
    }
}

/**
 * The applications at the top of Requests, for the Coordinator, the Secretary or the Service
 * Overseer: those waiting, each with Approve and Not approved, then those answered lately.
 */
internal fun LazyListScope.auxiliaryApplicationItems(
    state: AuxiliaryApplicationsUiState,
    zone: ZoneId,
    is24Hour: Boolean,
    /** Asks first: the screen shows the question, then answers. */
    onAsk: (id: String, approve: Boolean) -> Unit,
) {
    val lists = state.applications
    item(key = "auxiliary-applications-heading") {
        SectionHeading(
            auxiliaryApplicationsHeading(lists?.open?.size),
            modifier = Modifier.testTag(AUXILIARY_APPLICATIONS_HEADING_TAG),
        )
    }
    state.message?.let { message ->
        item(key = "auxiliary-applications-message") {
            InfoPanel(message = message, severity = InfoPanelSeverity.Success, live = true)
        }
    }
    state.error?.let { problem ->
        item(key = "auxiliary-applications-error") {
            InfoPanel(
                title = "The applications could not be loaded or answered",
                message = problem,
                severity = InfoPanelSeverity.Error,
                live = true,
            )
        }
    }
    when {
        state.needsUpdate -> item(key = "auxiliary-applications-update") {
            Text(AUXILIARY_PIONEER_UPDATE_MESSAGE, style = MaterialTheme.typography.bodyLarge)
        }
        lists == null -> item(key = "auxiliary-applications-loading") {
            Text(
                if (state.loading) "Loading…" else "The applications aren’t loaded yet. Pull down to try again.",
                style = MaterialTheme.typography.bodyLarge,
            )
        }
        else -> {
            if (lists.open.isEmpty()) {
                item(key = "auxiliary-applications-none") {
                    Text("No applications are waiting for an answer.", style = MaterialTheme.typography.bodyLarge)
                }
            }
            items(lists.open, key = { "auxiliary-open:${it.id}" }) { application ->
                OpenAuxiliaryApplicationCard(
                    application = application,
                    sentLabel = requestTimeLabel(application.createdAt, zone, is24Hour),
                    enabled = !state.saving && !state.loading,
                    onAsk = { approve -> onAsk(application.id, approve) },
                )
            }
            item(key = "auxiliary-answered-heading") {
                SectionHeading("Answered in the last ${lists.recentDays} days")
            }
            if (lists.recent.isEmpty()) {
                item(key = "auxiliary-answered-none") {
                    Text("None in the last ${lists.recentDays} days.", style = MaterialTheme.typography.bodyLarge)
                }
            }
            items(lists.recent, key = { "auxiliary-answered:${it.id}" }) { application ->
                AnsweredAuxiliaryApplicationCard(
                    application = application,
                    answeredLabel = requestTimeLabel(application.resolvedAt, zone, is24Hour),
                )
            }
        }
    }
}

@Composable
private fun OpenAuxiliaryApplicationCard(
    application: AuxiliaryPioneerRequest,
    sentLabel: String?,
    enabled: Boolean,
    onAsk: (approve: Boolean) -> Unit,
) {
    val month = auxiliaryMonthLabel(application.month, application.year)
    AppCard(
        modifier = Modifier.testTag(auxiliaryApplicationTag(application.id)),
        verticalArrangement = Arrangement.spacedBy(Dimens.spaceXs),
    ) {
        Text(application.displayName, style = MaterialTheme.typography.titleMedium, modifier = Modifier.semantics { heading() })
        Text("Auxiliary pioneer in $month", style = MaterialTheme.typography.bodyLarge)
        if (application.continuous) {
            Text("Wishes to serve continuously, until further notice", style = MaterialTheme.typography.bodyMedium)
        }
        application.groupName.takeIf(String::isNotBlank)?.let {
            Text(it, style = MaterialTheme.typography.bodyMedium, color = MaterialTheme.colorScheme.onSurfaceVariant)
        }
        sentLabel?.let {
            Text("Sent $it", style = MaterialTheme.typography.bodySmall, color = MaterialTheme.colorScheme.onSurfaceVariant)
        }
        if (application.own) {
            // Nobody answers their own application: WordPress refuses it with this sentence.
            Text(
                AUXILIARY_OWN_APPLICATION_MESSAGE,
                style = MaterialTheme.typography.bodyMedium,
                modifier = Modifier.testTag(auxiliaryOwnTag(application.id)),
            )
            return@AppCard
        }
        FlowRow(
            modifier = Modifier.fillMaxWidth(),
            horizontalArrangement = Arrangement.spacedBy(Dimens.spaceSm),
            verticalArrangement = Arrangement.spacedBy(Dimens.spaceXs),
        ) {
            OutlinedButton(
                onClick = { onAsk(false) },
                enabled = enabled,
                modifier = Modifier
                    .heightIn(min = Dimens.minTouchTarget)
                    .semantics { contentDescription = "$AUXILIARY_DECLINE_LABEL: ${application.displayName}, $month" }
                    .testTag(auxiliaryDeclineTag(application.id)),
            ) { Text(AUXILIARY_DECLINE_LABEL) }
            Button(
                onClick = { onAsk(true) },
                enabled = enabled,
                modifier = Modifier
                    .heightIn(min = Dimens.minTouchTarget)
                    .semantics { contentDescription = "$AUXILIARY_APPROVE_LABEL: ${application.displayName}, $month" }
                    .testTag(auxiliaryApproveTag(application.id)),
            ) { Text(AUXILIARY_APPROVE_LABEL) }
        }
    }
}

@Composable
private fun AnsweredAuxiliaryApplicationCard(application: AuxiliaryPioneerRequest, answeredLabel: String?) {
    AppCard(
        modifier = Modifier.testTag(auxiliaryAnsweredTag(application.id)),
        verticalArrangement = Arrangement.spacedBy(Dimens.spaceXs),
    ) {
        Text(application.displayName, style = MaterialTheme.typography.titleSmall, modifier = Modifier.semantics { heading() })
        Text(
            "Auxiliary pioneer in ${auxiliaryMonthLabel(application.month, application.year)}",
            style = MaterialTheme.typography.bodyLarge,
        )
        val status = application.status.orEmpty()
        StatusBadge(kind = auxiliaryStatusKind(status), label = auxiliaryStatusLabel(status))
        listOfNotNull(application.resolvedByName?.let { "By $it" }, answeredLabel)
            .takeIf { it.isNotEmpty() }
            ?.let {
                Text(
                    it.joinToString(", "),
                    style = MaterialTheme.typography.bodyMedium,
                    color = MaterialTheme.colorScheme.onSurfaceVariant,
                )
            }
    }
}

/** The question before an application is answered: approving or declining is not undone in the app. */
@Composable
internal fun AuxiliaryDecisionDialog(
    application: AuxiliaryPioneerRequest,
    approve: Boolean,
    /** The congregation's date: whether the month applied for has started. */
    today: LocalDate,
    /**
     * False while the answer could not start (the lists are being read again, or another answer
     * is being sent): the confirm button is disabled, with the busy look, and the tap is not lost.
     */
    canDecide: Boolean,
    onConfirm: () -> Unit,
    onDismiss: () -> Unit,
) {
    AlertDialog(
        onDismissRequest = onDismiss,
        properties = secureDialogProperties(),
        title = {
            SecureDialogWindow()
            Text(auxiliaryDecisionQuestion(approve))
        },
        text = { Text(auxiliaryDecisionExplanation(application, approve, auxiliaryMonthStarted(application, today))) },
        confirmButton = {
            TextButton(
                onClick = onConfirm,
                enabled = canDecide,
                modifier = Modifier.testTag(AUXILIARY_DECISION_CONFIRM_TAG),
            ) {
                if (canDecide) Text(if (approve) AUXILIARY_APPROVE_LABEL else AUXILIARY_DECLINE_LABEL) else ButtonProgressIndicator()
            }
        },
        dismissButton = { TextButton(onClick = onDismiss) { Text("Cancel") } },
    )
}

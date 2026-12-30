package za.org.congregationassistant.ui.screens

import androidx.compose.foundation.layout.Arrangement
import androidx.compose.foundation.layout.Column
import androidx.compose.foundation.layout.ColumnScope
import androidx.compose.foundation.layout.fillMaxWidth
import androidx.compose.foundation.layout.heightIn
import androidx.compose.foundation.layout.padding
import androidx.compose.foundation.lazy.LazyColumn
import androidx.compose.foundation.lazy.LazyListScope
import androidx.compose.foundation.rememberScrollState
import androidx.compose.foundation.verticalScroll
import androidx.compose.material3.Button
import androidx.compose.material3.HorizontalDivider
import androidx.compose.material3.MaterialTheme
import androidx.compose.material3.OutlinedButton
import androidx.compose.material3.OutlinedTextField
import androidx.compose.material3.Surface
import androidx.compose.material3.Text
import androidx.compose.runtime.Composable
import androidx.compose.ui.Modifier
import androidx.compose.ui.platform.testTag
import androidx.compose.ui.semantics.heading
import androidx.compose.ui.semantics.semantics
import za.org.congregationassistant.ui.components.InfoPanel
import za.org.congregationassistant.ui.components.InfoPanelSeverity
import za.org.congregationassistant.ui.theme.Dimens

/** Keep only ISO date characters (digits and hyphens) up to YYYY-MM-DD length. */
internal fun filterIsoDateInput(value: String): String =
    value.filter { it.isDigit() || it == '-' }.take(10)

/** Shared primary button label switch for territory action dialogs. */
internal fun territoryDialogConfirmLabel(
    actionSaving: Boolean,
    hasServerError: Boolean,
    confirmLabel: String,
    savingLabel: String = "Working…",
): String = when {
    actionSaving -> savingLabel
    hasServerError -> "Try again"
    else -> confirmLabel
}

/**
 * Single-line ISO date input shared across territory dialogs. Filters out non-date characters
 * and passes the filtered value to [onValueChange] so callers update state and clear errors.
 */
@Composable
internal fun TerritoryIsoDateField(
    value: String,
    onValueChange: (String) -> Unit,
    label: String,
    enabled: Boolean,
    modifier: Modifier = Modifier,
) {
    OutlinedTextField(
        value = value,
        onValueChange = { raw -> onValueChange(filterIsoDateInput(raw)) },
        enabled = enabled,
        label = { Text(label) },
        singleLine = true,
        modifier = modifier.fillMaxWidth(),
    )
}

/**
 * Scrollable [Column] dialog shell for territory actions. Stateless: callers keep any
 * `rememberSaveable` fields inside their own `key(...)` block.
 */
@Composable
internal fun TerritoryActionDialog(
    dialogTag: String,
    title: String,
    subtitle: String,
    dismissOnClickOutside: Boolean,
    actionSaving: Boolean,
    activeError: String?,
    errorTitle: String,
    hasServerError: Boolean,
    confirmLabel: String,
    onConfirm: () -> Unit,
    onDismiss: () -> Unit,
    savingLabel: String = "Working…",
    confirmEnabled: Boolean = true,
    content: @Composable ColumnScope.() -> Unit = {},
) {
    FormDialog(
        onDismissRequest = { if (!actionSaving) onDismiss() },
        dismissOnClickOutside = dismissOnClickOutside,
    ) {
        Surface(
            color = MaterialTheme.colorScheme.surface,
            modifier = Modifier.testTag(dialogTag),
        ) {
            // At large text, with the keyboard open, the buttons stay reachable.
            Column(
                modifier = Modifier
                    .verticalScroll(rememberScrollState())
                    .padding(Dimens.screenPadding),
                verticalArrangement = Arrangement.spacedBy(Dimens.spaceMd),
            ) {
                TerritoryDialogTitle(title)
                TerritoryDialogSubtitle(subtitle)
                content()
                TerritoryDialogActionBlock(
                    activeError = activeError,
                    errorTitle = errorTitle,
                    hasServerError = hasServerError,
                    actionSaving = actionSaving,
                    savingLabel = savingLabel,
                    confirmLabel = confirmLabel,
                    confirmEnabled = confirmEnabled,
                    onConfirm = onConfirm,
                    onDismiss = onDismiss,
                )
            }
        }
    }
}

/**
 * [LazyColumn] dialog shell for territory actions with selectable lists. Supports either inline
 * list items for the error panel and action buttons, or a pinned footer below a divider when
 * [pinActionsToFooter] is true. Stateless: callers keep any `rememberSaveable` fields inside
 * their own `key(...)` block.
 */
@Composable
internal fun TerritoryLazyActionDialog(
    dialogTag: String,
    title: String,
    subtitle: String,
    dismissOnClickOutside: Boolean,
    actionSaving: Boolean,
    activeError: String?,
    errorTitle: String,
    hasServerError: Boolean,
    confirmLabel: String,
    onConfirm: () -> Unit,
    onDismiss: () -> Unit,
    savingLabel: String = "Working…",
    confirmEnabled: Boolean = true,
    keepsSizeWithKeyboard: Boolean = false,
    pinActionsToFooter: Boolean = false,
    content: LazyListScope.() -> Unit,
) {
    FormDialog(
        onDismissRequest = { if (!actionSaving) onDismiss() },
        dismissOnClickOutside = dismissOnClickOutside,
        keepsSizeWithKeyboard = keepsSizeWithKeyboard,
    ) {
        Surface(
            color = MaterialTheme.colorScheme.surface,
            modifier = Modifier.testTag(dialogTag),
        ) {
            if (pinActionsToFooter) {
                Column {
                    LazyColumn(
                        modifier = Modifier
                            .weight(1f, fill = false)
                            .padding(Dimens.screenPadding),
                        verticalArrangement = Arrangement.spacedBy(Dimens.spaceMd),
                    ) {
                        item { TerritoryDialogTitle(title) }
                        item { TerritoryDialogSubtitle(subtitle) }
                        content()
                    }
                    HorizontalDivider()
                    Column(
                        modifier = Modifier
                            .fillMaxWidth()
                            .padding(Dimens.screenPadding),
                        verticalArrangement = Arrangement.spacedBy(Dimens.spaceSm),
                    ) {
                        TerritoryDialogActionBlock(
                            activeError = activeError,
                            errorTitle = errorTitle,
                            hasServerError = hasServerError,
                            actionSaving = actionSaving,
                            savingLabel = savingLabel,
                            confirmLabel = confirmLabel,
                            confirmEnabled = confirmEnabled,
                            onConfirm = onConfirm,
                            onDismiss = onDismiss,
                        )
                    }
                }
            } else {
                LazyColumn(
                    modifier = Modifier.padding(Dimens.screenPadding),
                    verticalArrangement = Arrangement.spacedBy(Dimens.spaceMd),
                ) {
                    item { TerritoryDialogTitle(title) }
                    item { TerritoryDialogSubtitle(subtitle) }
                    content()
                    territoryDialogActionItems(
                        activeError = activeError,
                        errorTitle = errorTitle,
                        hasServerError = hasServerError,
                        actionSaving = actionSaving,
                        savingLabel = savingLabel,
                        confirmLabel = confirmLabel,
                        confirmEnabled = confirmEnabled,
                        onConfirm = onConfirm,
                        onDismiss = onDismiss,
                    )
                }
            }
        }
    }
}

@Composable
private fun TerritoryDialogTitle(title: String) {
    Text(
        title,
        style = MaterialTheme.typography.titleLarge,
        modifier = Modifier.semantics { heading() },
    )
}

@Composable
private fun TerritoryDialogSubtitle(subtitle: String) {
    Text(
        subtitle,
        style = MaterialTheme.typography.bodyLarge,
        color = MaterialTheme.colorScheme.onSurfaceVariant,
    )
}

@Composable
private fun TerritoryDialogErrorPanel(
    title: String,
    message: String,
) {
    InfoPanel(
        title = title,
        message = message,
        severity = InfoPanelSeverity.Error,
        live = true,
        modifier = Modifier.testTag(DIALOG_PROBLEM_TAG),
    )
}

@Composable
private fun TerritoryDialogConfirmButton(
    actionSaving: Boolean,
    hasServerError: Boolean,
    savingLabel: String,
    confirmLabel: String,
    confirmEnabled: Boolean,
    onConfirm: () -> Unit,
) {
    Button(
        onClick = onConfirm,
        enabled = !actionSaving && confirmEnabled,
        modifier = Modifier.fillMaxWidth().heightIn(min = Dimens.buttonHeight),
    ) {
        Text(
            territoryDialogConfirmLabel(
                actionSaving = actionSaving,
                hasServerError = hasServerError,
                confirmLabel = confirmLabel,
                savingLabel = savingLabel,
            ),
        )
    }
}

@Composable
private fun TerritoryDialogCancelButton(
    actionSaving: Boolean,
    onDismiss: () -> Unit,
) {
    OutlinedButton(
        onClick = onDismiss,
        enabled = !actionSaving,
        modifier = Modifier.fillMaxWidth().heightIn(min = Dimens.buttonHeight),
    ) {
        Text("Cancel")
    }
}

@Composable
private fun TerritoryDialogActionBlock(
    activeError: String?,
    errorTitle: String,
    hasServerError: Boolean,
    actionSaving: Boolean,
    savingLabel: String,
    confirmLabel: String,
    confirmEnabled: Boolean,
    onConfirm: () -> Unit,
    onDismiss: () -> Unit,
) {
    activeError?.let {
        TerritoryDialogErrorPanel(
            title = errorTitle,
            message = it,
        )
    }
    TerritoryDialogConfirmButton(
        actionSaving = actionSaving,
        hasServerError = hasServerError,
        savingLabel = savingLabel,
        confirmLabel = confirmLabel,
        confirmEnabled = confirmEnabled,
        onConfirm = onConfirm,
    )
    TerritoryDialogCancelButton(
        actionSaving = actionSaving,
        onDismiss = onDismiss,
    )
}

private fun LazyListScope.territoryDialogActionItems(
    activeError: String?,
    errorTitle: String,
    hasServerError: Boolean,
    actionSaving: Boolean,
    savingLabel: String,
    confirmLabel: String,
    confirmEnabled: Boolean,
    onConfirm: () -> Unit,
    onDismiss: () -> Unit,
) {
    activeError?.let { errorMessage ->
        item {
            TerritoryDialogErrorPanel(
                title = errorTitle,
                message = errorMessage,
            )
        }
    }
    item {
        TerritoryDialogConfirmButton(
            actionSaving = actionSaving,
            hasServerError = hasServerError,
            savingLabel = savingLabel,
            confirmLabel = confirmLabel,
            confirmEnabled = confirmEnabled,
            onConfirm = onConfirm,
        )
    }
    item {
        TerritoryDialogCancelButton(
            actionSaving = actionSaving,
            onDismiss = onDismiss,
        )
    }
}

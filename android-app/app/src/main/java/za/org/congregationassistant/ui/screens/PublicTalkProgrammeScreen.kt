package za.org.congregationassistant.ui.screens

import androidx.compose.foundation.layout.Arrangement
import androidx.compose.foundation.layout.Column
import androidx.compose.foundation.layout.FlowRow
import androidx.compose.foundation.layout.PaddingValues
import androidx.compose.foundation.layout.fillMaxWidth
import androidx.compose.foundation.layout.heightIn
import androidx.compose.foundation.lazy.LazyListScope
import androidx.compose.foundation.lazy.items
import androidx.compose.foundation.text.KeyboardOptions
import androidx.compose.material3.AlertDialog
import androidx.compose.material3.Button
import androidx.compose.material3.ButtonDefaults
import androidx.compose.material3.FilterChip
import androidx.compose.material3.MaterialTheme
import androidx.compose.material3.OutlinedButton
import androidx.compose.material3.OutlinedTextField
import androidx.compose.material3.Text
import androidx.compose.material3.TextButton
import androidx.compose.runtime.Composable
import androidx.compose.runtime.LaunchedEffect
import androidx.compose.runtime.getValue
import androidx.compose.runtime.key
import androidx.compose.runtime.mutableIntStateOf
import androidx.compose.runtime.mutableStateOf
import androidx.compose.runtime.remember
import androidx.compose.runtime.saveable.Saver
import androidx.compose.runtime.saveable.listSaver
import androidx.compose.runtime.saveable.rememberSaveable
import androidx.compose.runtime.setValue
import androidx.compose.ui.Modifier
import androidx.compose.ui.platform.testTag
import androidx.compose.ui.semantics.heading
import androidx.compose.ui.semantics.semantics
import androidx.compose.ui.text.input.KeyboardType
import java.time.LocalDate
import za.org.congregationassistant.data.AutoFillPreview
import za.org.congregationassistant.data.AwayTalk
import za.org.congregationassistant.data.OwnPublicTalkOutlines
import za.org.congregationassistant.data.ProgrammeSpeaker
import za.org.congregationassistant.data.PublicTalkProgramme
import za.org.congregationassistant.data.TalkImportResult
import za.org.congregationassistant.data.TalkOutline
import za.org.congregationassistant.data.VisitingProgrammeSpeaker
import za.org.congregationassistant.ui.AUTO_FILL_DRAFT_TEXT
import za.org.congregationassistant.ui.PublicTalkProgrammeUiState
import za.org.congregationassistant.ui.REPLACED_TALKS_TEXT
import za.org.congregationassistant.ui.components.AppCard
import za.org.congregationassistant.ui.components.CheckboxRow
import za.org.congregationassistant.ui.components.ChoiceSwitcher
import za.org.congregationassistant.ui.components.InfoPanel
import za.org.congregationassistant.ui.components.InfoPanelSeverity
import za.org.congregationassistant.ui.components.InsetPanel
import za.org.congregationassistant.ui.components.SectionHeading
import za.org.congregationassistant.ui.components.SelectableChoiceRow
import za.org.congregationassistant.ui.components.StatusBadge
import za.org.congregationassistant.ui.components.StatusKind
import za.org.congregationassistant.ui.components.ToggleRow
import za.org.congregationassistant.ui.theme.Dimens

internal const val PUBLIC_TALK_ADD_AWAY_TAG = "public-talk-add-away"
internal const val PUBLIC_TALK_EXPORT_AWAY_TAG = "public-talk-export-away"
internal const val PUBLIC_TALK_AWAY_DIALOG_TAG = "public-talk-away-dialog"
internal const val PUBLIC_TALK_OUTLINE_DIALOG_TAG = "public-talk-outline-dialog"
internal const val PUBLIC_TALK_VISITING_DIALOG_TAG = "public-talk-visiting-dialog"
internal const val PUBLIC_TALK_AUTOFILL_PREVIEW_TAG = "public-talk-autofill-preview"

/**
 * Callbacks for every public-talk programme action in the Public talks workspace.
 */
internal data class PublicTalkProgrammeActions(
    val onReload: () -> Unit,
    val onSaveOutline: (String?, Int, String, Boolean) -> Unit,
    val onSaveSpeaker: (ProgrammeSpeaker, List<String>) -> Unit,
    val onSaveVisiting: (String?, String, String, String, Boolean, List<String>) -> Unit,
    val onSaveAway: (AwayTalk?, String, String, String?, String, String, String) -> Unit,
    val onDeleteAway: (AwayTalk) -> Unit,
    val onPreviewAutoFill: (String, Int, Int, Boolean) -> Unit,
    val onApplyAutoFill: (String, Int, Int, Boolean) -> Unit,
    val onImportCsv: (String, String, String) -> Unit,
    val onToggleSuggestions: (Boolean) -> Unit,
    val onReviewSuggestion: (String, String) -> Unit,
    val onClearMutationError: () -> Unit = {},
)

/**
 * Dialog target currently open from the Away talks or Programme tabs.
 */
internal sealed interface ProgrammeEditorDialog {
    data class Away(val talk: AwayTalk?) : ProgrammeEditorDialog
    data class DeleteAway(val talk: AwayTalk) : ProgrammeEditorDialog
    data class Outline(val outline: TalkOutline?) : ProgrammeEditorDialog
    data class SpeakerOutlines(val speaker: ProgrammeSpeaker) : ProgrammeEditorDialog
    data class Visiting(val speaker: VisitingProgrammeSpeaker?) : ProgrammeEditorDialog
}

/**
 * Compact Bundle-safe key identifying an open [ProgrammeEditorDialog] by kind and optional entity ID.
 * [openedAt] tells one opening from the next: what was typed in a dialog that Android never got to
 * show again must not fill in, or close, the same dialog when it is opened later.
 */
internal data class ProgrammeDialogKey(
    val kind: String,
    val entityId: String? = null,
    val openedAt: String = "",
) {
    fun resolve(programme: PublicTalkProgramme): ProgrammeEditorDialog? = when (kind) {
        KIND_AWAY -> if (entityId == null) {
            ProgrammeEditorDialog.Away(null)
        } else {
            programme.awayTalks.firstOrNull { it.id == entityId }?.let(ProgrammeEditorDialog::Away)
        }
        KIND_DELETE_AWAY -> entityId
            ?.let { id -> programme.awayTalks.firstOrNull { it.id == id } }
            ?.let(ProgrammeEditorDialog::DeleteAway)
        KIND_OUTLINE -> if (entityId == null) {
            ProgrammeEditorDialog.Outline(null)
        } else {
            programme.outlines.firstOrNull { it.id == entityId }?.let(ProgrammeEditorDialog::Outline)
        }
        KIND_SPEAKER_OUTLINES -> entityId
            ?.let { id -> programme.speakers.firstOrNull { it.id == id } }
            ?.let(ProgrammeEditorDialog::SpeakerOutlines)
        KIND_VISITING -> if (entityId == null) {
            ProgrammeEditorDialog.Visiting(null)
        } else {
            programme.visitingSpeakers.firstOrNull { it.id == entityId }?.let(ProgrammeEditorDialog::Visiting)
        }
        else -> null
    }

    companion object {
        const val KIND_AWAY = "away"
        const val KIND_DELETE_AWAY = "delete_away"
        const val KIND_OUTLINE = "outline"
        const val KIND_SPEAKER_OUTLINES = "speaker_outlines"
        const val KIND_VISITING = "visiting"
    }
}

internal fun ProgrammeEditorDialog.toKey(openedAt: String): ProgrammeDialogKey = when (this) {
    is ProgrammeEditorDialog.Away -> ProgrammeDialogKey(ProgrammeDialogKey.KIND_AWAY, talk?.id, openedAt)
    is ProgrammeEditorDialog.DeleteAway -> ProgrammeDialogKey(ProgrammeDialogKey.KIND_DELETE_AWAY, talk.id, openedAt)
    is ProgrammeEditorDialog.Outline -> ProgrammeDialogKey(ProgrammeDialogKey.KIND_OUTLINE, outline?.id, openedAt)
    is ProgrammeEditorDialog.SpeakerOutlines -> ProgrammeDialogKey(ProgrammeDialogKey.KIND_SPEAKER_OUTLINES, speaker.id, openedAt)
    is ProgrammeEditorDialog.Visiting -> ProgrammeDialogKey(ProgrammeDialogKey.KIND_VISITING, speaker?.id, openedAt)
}

/** Stores only a Boolean sentinel or ArrayList<String> so Bundle serialization never fails. */
internal val ProgrammeDialogKeySaver: Saver<ProgrammeDialogKey?, Any> = Saver(
    save = { key ->
        when {
            key == null -> false
            key.entityId == null -> arrayListOf(key.kind, key.openedAt)
            else -> arrayListOf(key.kind, key.openedAt, key.entityId)
        }
    },
    restore = { saved ->
        val list = saved as? List<*> ?: return@Saver null
        val kind = list.getOrNull(0) as? String ?: return@Saver null
        val openedAt = list.getOrNull(1) as? String ?: return@Saver null
        val entityId = list.getOrNull(2) as? String
        ProgrammeDialogKey(kind = kind, entityId = entityId, openedAt = openedAt)
    },
)

/** Reusable Bundle-safe saver for [LocalDate] stored as an ISO-8601 string. */
internal val LocalDateSaver = listSaver<LocalDate, String>(
    save = { listOf(it.toString()) },
    restore = { saved -> saved.firstOrNull()?.let(::parseScheduleDateOrNull) },
)

/**
 * Reusable Bundle-safe saver for [Set] of strings stored as a wrapped [ArrayList] so even
 * an empty set is saved and restored instead of falling back to initial state.
 */
internal val StringSetSaver = listSaver<Set<String>, Any>(
    save = { listOf(ArrayList(it)) },
    restore = { saved ->
        (saved.firstOrNull() as? List<*>)?.filterIsInstance<String>()?.toSet().orEmpty()
    },
)

/**
 * Away talks section inside the unified Public talks screen.
 */
internal fun LazyListScope.awayTalksTabItems(
    state: PublicTalkProgrammeUiState?,
    today: LocalDate,
    filter: AwayTalkFilter,
    filteredTalks: List<AwayTalk>,
    onFilterChange: (AwayTalkFilter) -> Unit,
    onReload: () -> Unit,
    onOpenDialog: (ProgrammeEditorDialog) -> Unit,
    onExportAway: (() -> Unit)? = null,
) {
    val programme = state?.programme
    val loading = state?.loading == true
    val saving = state?.saving == true
    item(key = "away-intro") {
        Text(
            "Talks our brothers give at other congregations. Each brother sees his own away talks on Overview, and is kept off local weekend duties on the same date.",
            style = MaterialTheme.typography.bodyMedium,
            color = MaterialTheme.colorScheme.onSurfaceVariant,
        )
    }
    state?.error?.let { problem ->
        item(key = "away-error") {
            ProgrammeErrorPanel(problem = problem, loading = loading, onReload = onReload)
        }
    }
    if (programme == null) {
        if (state?.error == null) {
            item(key = "away-loading") {
                Text("Loading away talks…", style = MaterialTheme.typography.bodyLarge)
            }
        }
        return
    }
    item(key = "away-actions") {
        FlowRow(
            horizontalArrangement = Arrangement.spacedBy(Dimens.spaceSm),
            verticalArrangement = Arrangement.spacedBy(Dimens.spaceSm),
        ) {
            Button(
                onClick = { onOpenDialog(ProgrammeEditorDialog.Away(null)) },
                enabled = !saving,
                modifier = Modifier
                    .heightIn(min = Dimens.minTouchTarget)
                    .testTag(PUBLIC_TALK_ADD_AWAY_TAG),
            ) { Text("Add away talk") }
            if (onExportAway != null) {
                OutlinedButton(
                    onClick = onExportAway,
                    enabled = !saving,
                    modifier = Modifier
                        .heightIn(min = Dimens.minTouchTarget)
                        .testTag(PUBLIC_TALK_EXPORT_AWAY_TAG),
                ) { Text("Export PDF") }
            }
        }
    }
    item(key = "away-filter") {
        ChoiceSwitcher(
            options = AwayTalkFilter.entries.map(AwayTalkFilter::label),
            selectedIndex = filter.ordinal,
            onSelect = { onFilterChange(AwayTalkFilter.entries[it]) },
        )
    }
    if (filteredTalks.isEmpty()) {
        item(key = "away-empty") {
            AppCard {
                Text(
                    if (filter == AwayTalkFilter.UPCOMING) {
                        "No upcoming away talks are scheduled."
                    } else {
                        "No away talks have been recorded yet."
                    },
                    style = MaterialTheme.typography.bodyLarge,
                )
            }
        }
    } else {
        items(filteredTalks, key = { "away:${it.id}" }) { talk ->
            val talkDate = parseScheduleDateOrNull(talk.date)
            val past = talkDate != null && talkDate.isBefore(today)
            AppCard(verticalArrangement = Arrangement.spacedBy(Dimens.spaceXs)) {
                Text(
                    friendlyDate(talk.date),
                    style = MaterialTheme.typography.labelLarge,
                    color = MaterialTheme.colorScheme.primary,
                    modifier = Modifier.semantics { heading() },
                )
                Text(awayTalkDisplayTitle(talk), style = MaterialTheme.typography.titleMedium)
                Text("Speaker: ${talk.speakerName.ifBlank { "Brother" }}", style = MaterialTheme.typography.bodyLarge)
                Text(
                    "At ${talk.destination}",
                    style = MaterialTheme.typography.bodyMedium,
                    color = MaterialTheme.colorScheme.onSurfaceVariant,
                )
                if (past) {
                    StatusBadge(kind = StatusKind.NeedsReview, label = "Past")
                }
                if (talk.notes.isNotBlank()) {
                    InsetPanel {
                        Text(
                            talk.notes,
                            style = MaterialTheme.typography.bodyMedium,
                            color = MaterialTheme.colorScheme.onSurfaceVariant,
                        )
                    }
                }
                FlowRow(
                    horizontalArrangement = Arrangement.spacedBy(Dimens.spaceSm),
                    verticalArrangement = Arrangement.spacedBy(Dimens.spaceXs),
                ) {
                    TextButton(
                        onClick = { onOpenDialog(ProgrammeEditorDialog.Away(talk)) },
                        enabled = !saving,
                        modifier = Modifier.heightIn(min = Dimens.minTouchTarget),
                    ) { Text("Edit") }
                    TextButton(
                        onClick = { onOpenDialog(ProgrammeEditorDialog.DeleteAway(talk)) },
                        enabled = !saving,
                        colors = ButtonDefaults.textButtonColors(contentColor = MaterialTheme.colorScheme.error),
                        modifier = Modifier.heightIn(min = Dimens.minTouchTarget),
                    ) { Text("Delete") }
                }
            }
        }
    }
}

/**
 * Programme management section inside the unified Public talks screen:
 * Our speakers, Visiting speakers, Outlines, Auto-fill, Suggestions, and Import CSV.
 */
internal fun LazyListScope.programmeTabItems(
    state: PublicTalkProgrammeUiState?,
    today: LocalDate,
    weekendMeetingDay: String,
    /** WordPress keeps what auto-fill chooses a draft until it is published. */
    autoFillStaysDraft: Boolean,
    activeTool: ProgrammeTool,
    onToolChange: (ProgrammeTool) -> Unit,
    speakerQuery: String,
    filteredSpeakers: List<ProgrammeSpeaker>,
    onSpeakerQueryChange: (String) -> Unit,
    visitingQuery: String,
    filteredVisitingSpeakers: List<VisitingProgrammeSpeaker>,
    onVisitingQueryChange: (String) -> Unit,
    outlineQuery: String,
    filteredOutlines: List<TalkOutline>,
    onOutlineQueryChange: (String) -> Unit,
    outlineFilter: OutlineStatusFilter,
    onOutlineFilterChange: (OutlineStatusFilter) -> Unit,
    autoFillStartDate: LocalDate,
    onAutoFillStartDateChange: (LocalDate) -> Unit,
    autoFillWeeks: String,
    onAutoFillWeeksChange: (String) -> Unit,
    autoFillRepeatGap: String,
    onAutoFillRepeatGapChange: (String) -> Unit,
    autoFillReplaceUnlocked: Boolean,
    onAutoFillReplaceUnlockedChange: (Boolean) -> Unit,
    autoFillProblem: String?,
    onAutoFillProblemChange: (String?) -> Unit,
    importCsv: String,
    onImportCsvChange: (String) -> Unit,
    importPolicy: ImportConflictPolicy,
    onImportPolicyChange: (ImportConflictPolicy) -> Unit,
    actions: PublicTalkProgrammeActions,
    onOpenDialog: (ProgrammeEditorDialog) -> Unit,
) {
    val programme = state?.programme
    val loading = state?.loading == true
    val saving = state?.saving == true
    val pendingSuggestions = programme?.suggestions?.size ?: 0

    item(key = "programme-tool-chips") {
        FlowRow(
            horizontalArrangement = Arrangement.spacedBy(Dimens.spaceSm),
            verticalArrangement = Arrangement.spacedBy(Dimens.spaceXs),
        ) {
            ProgrammeTool.entries.forEach { tool ->
                val chipLabel = if (tool == ProgrammeTool.SUGGESTIONS && pendingSuggestions > 0) {
                    "${tool.label} ($pendingSuggestions)"
                } else {
                    tool.label
                }
                FilterChip(
                    selected = activeTool == tool,
                    onClick = { onToolChange(tool) },
                    label = { Text(chipLabel) },
                    modifier = Modifier.heightIn(min = Dimens.minTouchTarget),
                )
            }
        }
    }

    state?.error?.let { problem ->
        item(key = "programme-error") {
            ProgrammeErrorPanel(problem = problem, loading = loading, onReload = actions.onReload)
        }
    }
    state?.mutationError?.let { problem ->
        item(key = "programme-mutation-error") {
            InfoPanel(
                title = "Not saved",
                message = problem,
                severity = InfoPanelSeverity.Error,
                live = true,
                onDismiss = actions.onClearMutationError,
            )
        }
    }

    if (programme == null) {
        if (state?.error == null) {
            item(key = "programme-loading") {
                Text("Loading talk programme…", style = MaterialTheme.typography.bodyLarge)
            }
        }
        return
    }

    when (activeTool) {
        ProgrammeTool.OUR_SPEAKERS -> ourSpeakersItems(
            filtered = filteredSpeakers,
            query = speakerQuery,
            onQueryChange = onSpeakerQueryChange,
            saving = saving,
            onEditSpeaker = { onOpenDialog(ProgrammeEditorDialog.SpeakerOutlines(it)) },
        )
        ProgrammeTool.VISITING -> visitingSpeakersItems(
            filtered = filteredVisitingSpeakers,
            query = visitingQuery,
            onQueryChange = onVisitingQueryChange,
            saving = saving,
            onOpenVisiting = { onOpenDialog(ProgrammeEditorDialog.Visiting(it)) },
        )
        ProgrammeTool.OUTLINES -> outlinesItems(
            filtered = filteredOutlines,
            query = outlineQuery,
            onQueryChange = onOutlineQueryChange,
            filter = outlineFilter,
            onFilterChange = onOutlineFilterChange,
            saving = saving,
            onEditOutline = { onOpenDialog(ProgrammeEditorDialog.Outline(it)) },
            onToggleOutlineActive = { outline ->
                actions.onSaveOutline(outline.id, outline.number, outline.title, !outline.active)
            },
        )
        ProgrammeTool.AUTO_FILL -> autoFillItems(
            today = today,
            weekendMeetingDay = weekendMeetingDay,
            startDate = autoFillStartDate,
            onStartDateChange = onAutoFillStartDateChange,
            weeks = autoFillWeeks,
            onWeeksChange = onAutoFillWeeksChange,
            repeatGap = autoFillRepeatGap,
            onRepeatGapChange = onAutoFillRepeatGapChange,
            replaceUnlocked = autoFillReplaceUnlocked,
            onReplaceUnlockedChange = onAutoFillReplaceUnlockedChange,
            problem = autoFillProblem,
            onProblemChange = onAutoFillProblemChange,
            preview = state.preview,
            staysDraft = autoFillStaysDraft,
            saving = saving,
            onPreview = actions.onPreviewAutoFill,
            onApply = actions.onApplyAutoFill,
        )
        ProgrammeTool.SUGGESTIONS -> suggestionsItems(
            programme = programme,
            saving = saving,
            onToggleSuggestions = actions.onToggleSuggestions,
            onReview = actions.onReviewSuggestion,
        )
        ProgrammeTool.IMPORT -> importCsvItems(
            csv = importCsv,
            onCsvChange = onImportCsvChange,
            policy = importPolicy,
            onPolicyChange = onImportPolicyChange,
            result = state.importResult,
            saving = saving,
            onImport = actions.onImportCsv,
        )
    }
}

@Composable
private fun ProgrammeErrorPanel(problem: String, loading: Boolean, onReload: () -> Unit) {
    InfoPanel(
        title = "Couldn’t load talk programme",
        message = problem,
        severity = InfoPanelSeverity.Error,
        live = true,
        extraContent = {
            TextButton(
                onClick = onReload,
                enabled = !loading,
                modifier = Modifier.heightIn(min = Dimens.minTouchTarget),
            ) { Text("Try again") }
        },
    )
}

private fun LazyListScope.ourSpeakersItems(
    filtered: List<ProgrammeSpeaker>,
    query: String,
    onQueryChange: (String) -> Unit,
    saving: Boolean,
    onEditSpeaker: (ProgrammeSpeaker) -> Unit,
) {
    item(key = "speakers-intro") {
        Text(
            "Manage which talk outlines each local brother prepares. Speaker approval itself is managed in WordPress.",
            style = MaterialTheme.typography.bodyMedium,
            color = MaterialTheme.colorScheme.onSurfaceVariant,
        )
    }
    item(key = "speakers-search") {
        OutlinedTextField(
            value = query,
            onValueChange = onQueryChange,
            label = { Text("Search local speakers") },
            singleLine = true,
            modifier = Modifier.fillMaxWidth(),
        )
    }
    if (filtered.isEmpty()) {
        item(key = "speakers-empty") {
            AppCard {
                Text(
                    if (query.isBlank()) "No local speakers found." else "No speakers match “${query.trim()}”.",
                    style = MaterialTheme.typography.bodyLarge,
                )
            }
        }
    } else {
        items(filtered, key = { "speaker:${it.id}" }) { speaker ->
            val role = when {
                speaker.elder -> "Elder"
                speaker.ministerialServant -> "Ministerial servant"
                else -> ""
            }
            val countText = when (speaker.outlineIds.size) {
                0 -> "No outlines recorded"
                1 -> "1 outline prepared"
                else -> "${speaker.outlineIds.size} outlines prepared"
            }
            AppCard(verticalArrangement = Arrangement.spacedBy(Dimens.spaceXs)) {
                Text(speaker.name, style = MaterialTheme.typography.titleMedium)
                if (role.isNotEmpty()) {
                    Text(role, style = MaterialTheme.typography.bodyMedium, color = MaterialTheme.colorScheme.onSurfaceVariant)
                }
                when {
                    !speaker.active -> StatusBadge(kind = StatusKind.Cancelled, label = "Left or inactive")
                    speaker.approved -> StatusBadge(kind = StatusKind.Active, label = "Approved public speaker")
                    else -> StatusBadge(kind = StatusKind.NeedsReview, label = "Not approved yet")
                }
                Text(countText, style = MaterialTheme.typography.bodyMedium)
                TextButton(
                    onClick = { onEditSpeaker(speaker) },
                    enabled = !saving,
                    modifier = Modifier.heightIn(min = Dimens.minTouchTarget),
                ) { Text("Edit outlines") }
            }
        }
    }
}

private fun LazyListScope.visitingSpeakersItems(
    filtered: List<VisitingProgrammeSpeaker>,
    query: String,
    onQueryChange: (String) -> Unit,
    saving: Boolean,
    onOpenVisiting: (VisitingProgrammeSpeaker?) -> Unit,
) {
    item(key = "visiting-intro") {
        Text(
            "Directory of visiting speakers from nearby congregations. You can pick directly from this list when scheduling a local weekend talk.",
            style = MaterialTheme.typography.bodyMedium,
            color = MaterialTheme.colorScheme.onSurfaceVariant,
        )
    }
    item(key = "visiting-add") {
        Button(
            onClick = { onOpenVisiting(null) },
            enabled = !saving,
            modifier = Modifier
                .fillMaxWidth()
                .heightIn(min = Dimens.minTouchTarget),
        ) { Text("Add visiting speaker") }
    }
    item(key = "visiting-search") {
        OutlinedTextField(
            value = query,
            onValueChange = onQueryChange,
            label = { Text("Search by name or congregation") },
            singleLine = true,
            modifier = Modifier.fillMaxWidth(),
        )
    }
    if (filtered.isEmpty()) {
        item(key = "visiting-empty") {
            AppCard {
                Text(
                    if (query.isBlank()) "No visiting speakers recorded yet." else "No visiting speakers match “${query.trim()}”.",
                    style = MaterialTheme.typography.bodyLarge,
                )
            }
        }
    } else {
        items(filtered, key = { "visiting:${it.id}" }) { speaker ->
            val countText = when (speaker.outlineIds.size) {
                0 -> "No outlines recorded"
                1 -> "1 outline"
                else -> "${speaker.outlineIds.size} outlines"
            }
            AppCard(verticalArrangement = Arrangement.spacedBy(Dimens.spaceXs)) {
                Text(speaker.name, style = MaterialTheme.typography.titleMedium)
                Text(
                    speaker.congregation,
                    style = MaterialTheme.typography.bodyLarge,
                    color = MaterialTheme.colorScheme.onSurfaceVariant,
                )
                if (!speaker.active) {
                    StatusBadge(kind = StatusKind.Cancelled, label = "Inactive")
                }
                if (speaker.contact.isNotBlank()) {
                    Text(speaker.contact, style = MaterialTheme.typography.bodyMedium)
                }
                Text(countText, style = MaterialTheme.typography.bodyMedium, color = MaterialTheme.colorScheme.onSurfaceVariant)
                TextButton(
                    onClick = { onOpenVisiting(speaker) },
                    enabled = !saving,
                    modifier = Modifier.heightIn(min = Dimens.minTouchTarget),
                ) { Text("Edit") }
            }
        }
    }
}

private fun LazyListScope.outlinesItems(
    filtered: List<TalkOutline>,
    query: String,
    onQueryChange: (String) -> Unit,
    filter: OutlineStatusFilter,
    onFilterChange: (OutlineStatusFilter) -> Unit,
    saving: Boolean,
    onEditOutline: (TalkOutline?) -> Unit,
    onToggleOutlineActive: (TalkOutline) -> Unit,
) {
    item(key = "outlines-add") {
        Button(
            onClick = { onEditOutline(null) },
            enabled = !saving,
            modifier = Modifier
                .fillMaxWidth()
                .heightIn(min = Dimens.minTouchTarget),
        ) { Text("Add outline") }
    }
    item(key = "outlines-filter") {
        ChoiceSwitcher(
            options = OutlineStatusFilter.entries.map(OutlineStatusFilter::label),
            selectedIndex = filter.ordinal,
            onSelect = { onFilterChange(OutlineStatusFilter.entries[it]) },
        )
    }
    item(key = "outlines-search") {
        OutlinedTextField(
            value = query,
            onValueChange = onQueryChange,
            label = { Text("Search outlines by number or title") },
            singleLine = true,
            modifier = Modifier.fillMaxWidth(),
        )
    }
    if (filtered.isEmpty()) {
        item(key = "outlines-empty") {
            AppCard {
                Text(
                    if (query.isBlank()) {
                        if (filter == OutlineStatusFilter.ACTIVE) "No active outlines." else "No retired outlines."
                    } else {
                        "No outlines match “${query.trim()}”."
                    },
                    style = MaterialTheme.typography.bodyLarge,
                )
            }
        }
    } else {
        items(filtered, key = { "outline:${it.id}" }) { outline ->
            AppCard(verticalArrangement = Arrangement.spacedBy(Dimens.spaceXs)) {
                Text(
                    "No. ${outline.number}",
                    style = MaterialTheme.typography.labelLarge,
                    color = MaterialTheme.colorScheme.primary,
                )
                Text(outline.title, style = MaterialTheme.typography.titleMedium)
                if (!outline.active) {
                    StatusBadge(kind = StatusKind.Cancelled, label = "Retired")
                }
                FlowRow(
                    horizontalArrangement = Arrangement.spacedBy(Dimens.spaceSm),
                    verticalArrangement = Arrangement.spacedBy(Dimens.spaceXs),
                ) {
                    TextButton(
                        onClick = { onEditOutline(outline) },
                        enabled = !saving,
                        modifier = Modifier.heightIn(min = Dimens.minTouchTarget),
                    ) { Text("Edit") }
                    TextButton(
                        onClick = { onToggleOutlineActive(outline) },
                        enabled = !saving,
                        modifier = Modifier.heightIn(min = Dimens.minTouchTarget),
                    ) { Text(if (outline.active) "Retire" else "Restore") }
                }
            }
        }
    }
}

private fun LazyListScope.autoFillItems(
    today: LocalDate,
    weekendMeetingDay: String,
    startDate: LocalDate,
    onStartDateChange: (LocalDate) -> Unit,
    weeks: String,
    onWeeksChange: (String) -> Unit,
    repeatGap: String,
    onRepeatGapChange: (String) -> Unit,
    replaceUnlocked: Boolean,
    onReplaceUnlockedChange: (Boolean) -> Unit,
    problem: String?,
    onProblemChange: (String?) -> Unit,
    preview: AutoFillPreview?,
    /** WordPress keeps what auto-fill chooses a draft; an older plugin does not. */
    staysDraft: Boolean,
    saving: Boolean,
    onPreview: (String, Int, Int, Boolean) -> Unit,
    onApply: (String, Int, Int, Boolean) -> Unit,
) {
    item(key = "autofill-form") {
        AppCard(verticalArrangement = Arrangement.spacedBy(Dimens.spaceSm)) {
            SectionHeading("Auto-fill local talks")
            Text(
                "Propose upcoming $weekendMeetingDay talks using approved local speakers, their prepared outlines, away talks, and away dates. Nothing is saved until you confirm Apply.",
                style = MaterialTheme.typography.bodyMedium,
                color = MaterialTheme.colorScheme.onSurfaceVariant,
            )
            problem?.let { message ->
                InfoPanel(title = "Check auto-fill details", message = message, severity = InfoPanelSeverity.Error, live = true)
            }
            MeetingDateField(
                label = "Start date",
                date = startDate,
                // WordPress refuses a start before the congregation's today (autofill_past).
                earliest = today,
                latest = today.plusYears(1),
                enabled = !saving,
                initial = startDate,
                onPick = {
                    onProblemChange(null)
                    onStartDateChange(it)
                },
            )
            OutlinedTextField(
                value = weeks,
                onValueChange = {
                    onProblemChange(null)
                    onWeeksChange(it.filter(Char::isDigit).take(2))
                },
                label = { Text("Weeks to plan (1–$AUTO_FILL_MAX_WEEKS)") },
                singleLine = true,
                keyboardOptions = KeyboardOptions(keyboardType = KeyboardType.Number),
                enabled = !saving,
                modifier = Modifier.fillMaxWidth(),
            )
            OutlinedTextField(
                value = repeatGap,
                onValueChange = {
                    onProblemChange(null)
                    onRepeatGapChange(it.filter(Char::isDigit).take(3))
                },
                label = { Text("Minimum weeks before repeating an outline ($AUTO_FILL_MIN_REPEAT_WEEKS–$AUTO_FILL_MAX_REPEAT_WEEKS)") },
                singleLine = true,
                keyboardOptions = KeyboardOptions(keyboardType = KeyboardType.Number),
                enabled = !saving,
                modifier = Modifier.fillMaxWidth(),
            )
            CheckboxRow(
                title = "Replace unlocked auto-filled talks",
                checked = replaceUnlocked,
                enabled = !saving,
                onCheckedChange = onReplaceUnlockedChange,
                contentPadding = PaddingValues(vertical = Dimens.spaceXs),
            )
            Button(
                onClick = {
                    validateAutoFillDraft(startDate, weeks, repeatGap, today).fold(
                        onSuccess = { valid ->
                            onProblemChange(null)
                            onPreview(valid.startDate, valid.weeks, valid.repeatGap, replaceUnlocked)
                        },
                        onFailure = { onProblemChange(it.message) },
                    )
                },
                enabled = !saving,
                modifier = Modifier
                    .fillMaxWidth()
                    .heightIn(min = Dimens.minTouchTarget)
                    .testTag(PUBLIC_TALK_AUTOFILL_PREVIEW_TAG),
            ) { Text(if (saving) "Working…" else "Preview schedule") }
        }
    }
    if (preview != null) {
        item(key = "autofill-preview") {
            AppCard(verticalArrangement = Arrangement.spacedBy(Dimens.spaceSm)) {
                SectionHeading("Preview")
                Text(
                    "${preview.proposals.size} proposed · ${preview.kept} kept · ${preview.unfilled.size} unfilled",
                    style = MaterialTheme.typography.bodyLarge,
                )
                if (preview.proposals.isEmpty()) {
                    Text(
                        "No open weekends could be filled with the current settings.",
                        style = MaterialTheme.typography.bodyMedium,
                        color = MaterialTheme.colorScheme.onSurfaceVariant,
                    )
                } else {
                    preview.proposals.forEach { proposal ->
                        InsetPanel(verticalArrangement = Arrangement.spacedBy(Dimens.spaceXs)) {
                            Text(
                                friendlyDate(proposal.date),
                                style = MaterialTheme.typography.labelLarge,
                                color = MaterialTheme.colorScheme.primary,
                            )
                            Text("No. ${proposal.outlineNumber} · ${proposal.title}", style = MaterialTheme.typography.titleSmall)
                            Text("Speaker: ${proposal.participantName}", style = MaterialTheme.typography.bodyMedium)
                            proposal.note?.let { Text(it, style = MaterialTheme.typography.bodyMedium) }
                            if (proposal.replacesTalkId != null) {
                                StatusBadge(kind = StatusKind.NeedsReview, label = "Replaces unlocked talk")
                            }
                        }
                    }
                }
                if (preview.unfilled.isNotEmpty()) {
                    InfoPanel(
                        title = "Dates left unfilled",
                        message = preview.unfilled.joinToString(", ") { friendlyDate(it) },
                        severity = InfoPanelSeverity.Warning,
                    )
                }
                if (preview.proposals.isNotEmpty()) {
                    if (staysDraft) {
                        Text(AUTO_FILL_DRAFT_TEXT, style = MaterialTheme.typography.bodyMedium)
                        if (preview.proposals.any { it.replacesTalkId != null }) {
                            Text(REPLACED_TALKS_TEXT, style = MaterialTheme.typography.bodyMedium)
                        }
                    }
                    Button(
                        onClick = {
                            validateAutoFillDraft(startDate, weeks, repeatGap, today).fold(
                                onSuccess = { valid ->
                                    onProblemChange(null)
                                    onApply(valid.startDate, valid.weeks, valid.repeatGap, replaceUnlocked)
                                },
                                onFailure = { onProblemChange(it.message) },
                            )
                        },
                        enabled = !saving,
                        modifier = Modifier
                            .fillMaxWidth()
                            .heightIn(min = Dimens.minTouchTarget),
                    ) { Text(if (saving) "Applying…" else "Apply ${preview.proposals.size} talks") }
                }
            }
        }
    }
}

private fun LazyListScope.suggestionsItems(
    programme: PublicTalkProgramme,
    saving: Boolean,
    onToggleSuggestions: (Boolean) -> Unit,
    onReview: (String, String) -> Unit,
) {
    val outlinesById = programme.outlines.associateBy(TalkOutline::id)
    item(key = "suggestions-toggle") {
        AppCard {
            ToggleRow(
                title = "Allow speaker outline suggestions",
                explanation = "Approved local speakers can suggest updates to their prepared outlines from More, Talk outlines. Changes only apply after you approve them.",
                checked = programme.suggestionsEnabled,
                enabled = !saving,
                onCheckedChange = onToggleSuggestions,
                contentPadding = PaddingValues(vertical = Dimens.spaceXs),
            )
        }
    }
    if (programme.suggestions.isEmpty()) {
        item(key = "suggestions-empty") {
            AppCard {
                Text("No outline suggestions are waiting for review.", style = MaterialTheme.typography.bodyLarge)
            }
        }
    } else {
        items(programme.suggestions, key = { "suggestion:${it.id}" }) { suggestion ->
            val (added, removed) = suggestionOutlineDiff(suggestion, outlinesById)
            AppCard(verticalArrangement = Arrangement.spacedBy(Dimens.spaceXs)) {
                Text(suggestion.name, style = MaterialTheme.typography.titleMedium)
                Text(
                    "${suggestion.outlineIds.size} outlines proposed (currently ${suggestion.currentOutlineIds.size})",
                    style = MaterialTheme.typography.bodyMedium,
                    color = MaterialTheme.colorScheme.onSurfaceVariant,
                )
                if (added.isNotEmpty()) {
                    InsetPanel(verticalArrangement = Arrangement.spacedBy(Dimens.spaceXs)) {
                        Text("Added", style = MaterialTheme.typography.labelLarge, color = MaterialTheme.colorScheme.primary)
                        added.forEach { outline ->
                            Text("+ No. ${outline.number} · ${outline.title}", style = MaterialTheme.typography.bodyMedium)
                        }
                    }
                }
                if (removed.isNotEmpty()) {
                    InsetPanel(verticalArrangement = Arrangement.spacedBy(Dimens.spaceXs)) {
                        Text("Removed", style = MaterialTheme.typography.labelLarge, color = MaterialTheme.colorScheme.error)
                        removed.forEach { outline ->
                            Text("− No. ${outline.number} · ${outline.title}", style = MaterialTheme.typography.bodyMedium)
                        }
                    }
                }
                FlowRow(
                    horizontalArrangement = Arrangement.spacedBy(Dimens.spaceSm),
                    verticalArrangement = Arrangement.spacedBy(Dimens.spaceXs),
                ) {
                    Button(
                        onClick = { onReview(suggestion.id, "accept") },
                        enabled = !saving,
                        modifier = Modifier.heightIn(min = Dimens.minTouchTarget),
                    ) { Text("Accept") }
                    OutlinedButton(
                        onClick = { onReview(suggestion.id, "reject") },
                        enabled = !saving,
                        modifier = Modifier.heightIn(min = Dimens.minTouchTarget),
                    ) { Text("Reject") }
                }
            }
        }
    }
}

private fun LazyListScope.importCsvItems(
    csv: String,
    onCsvChange: (String) -> Unit,
    policy: ImportConflictPolicy,
    onPolicyChange: (ImportConflictPolicy) -> Unit,
    result: TalkImportResult?,
    saving: Boolean,
    onImport: (String, String, String) -> Unit,
) {
    item(key = "import-form") {
        AppCard(verticalArrangement = Arrangement.spacedBy(Dimens.spaceSm)) {
            SectionHeading("Import talks from CSV")
            Text(
                "Paste CSV rows with columns: type, date, speaker, congregation, outline_number, custom_title, destination, notes, chairman, reader. Check the file first before committing.",
                style = MaterialTheme.typography.bodyMedium,
                color = MaterialTheme.colorScheme.onSurfaceVariant,
            )
            ChoiceSwitcher(
                options = ImportConflictPolicy.entries.map(ImportConflictPolicy::label),
                selectedIndex = policy.ordinal,
                onSelect = { onPolicyChange(ImportConflictPolicy.entries[it]) },
            )
            OutlinedTextField(
                value = csv,
                onValueChange = onCsvChange,
                label = { Text("CSV content") },
                minLines = 5,
                enabled = !saving,
                modifier = Modifier.fillMaxWidth(),
            )
            FlowRow(
                horizontalArrangement = Arrangement.spacedBy(Dimens.spaceSm),
                verticalArrangement = Arrangement.spacedBy(Dimens.spaceXs),
            ) {
                OutlinedButton(
                    onClick = { onImport(csv, "preview", policy.wire) },
                    enabled = !saving && csv.isNotBlank(),
                    modifier = Modifier.heightIn(min = Dimens.minTouchTarget),
                ) { Text("Check CSV") }
                Button(
                    onClick = { onImport(csv, "commit", policy.wire) },
                    enabled = !saving && csv.isNotBlank(),
                    modifier = Modifier.heightIn(min = Dimens.minTouchTarget),
                ) { Text(if (saving) "Importing…" else "Import") }
            }
        }
    }
    if (result != null) {
        item(key = "import-result") {
            val severity = when {
                result.blocked > 0 -> InfoPanelSeverity.Warning
                result.mode == "commit" -> InfoPanelSeverity.Success
                else -> InfoPanelSeverity.Info
            }
            InfoPanel(
                title = if (result.mode == "commit") "Import completed" else "CSV check result",
                message = buildString {
                    append("${result.saved} saved · ${result.ready} ready · ${result.blocked} blocked")
                    if (result.messages.isNotEmpty()) {
                        append("\n")
                        append(result.messages.take(10).joinToString("\n"))
                    }
                },
                severity = severity,
            )
        }
    }
}

/**
 * Renders whichever editor or confirmation dialog is open for the Away talks / Programme tabs.
 * Dialogs stay open while saving so server errors (such as a local-duty conflict) appear in place
 * without losing what the user entered, closing automatically once [mutationSuccessCount] advances.
 */
@Composable
internal fun ProgrammeDialogsHost(
    dialog: ProgrammeEditorDialog?,
    /** This opening of [dialog], with its own time. */
    dialogKey: ProgrammeDialogKey?,
    programme: PublicTalkProgramme?,
    today: LocalDate,
    weekendMeetingDay: String,
    saving: Boolean,
    serverError: String?,
    mutationSuccessCount: Int,
    actions: PublicTalkProgrammeActions,
    onDismiss: () -> Unit,
) {
    val data = programme ?: return
    // What is typed belongs to the dialog it was typed in. Saved state is found again by where it
    // sits in the app, not by the inputs it was remembered with, so without this key what was kept
    // for an away talk deleted meanwhile filled in the next one opened here.
    key(dialogKey) {
        var openSuccessCount by rememberSaveable { mutableIntStateOf(mutationSuccessCount) }
        LaunchedEffect(mutationSuccessCount) {
            // When Android restarted the app the saves are counted from 0 again, and the count kept
            // from before would leave the dialog open after a save that worked.
            if (mutationSuccessCount < openSuccessCount) openSuccessCount = mutationSuccessCount
            if (dialog != null && mutationSuccessCount > openSuccessCount) onDismiss()
        }
        val closeDialog: () -> Unit = {
            actions.onClearMutationError()
            onDismiss()
        }
        when (dialog) {
            null -> Unit
            is ProgrammeEditorDialog.Away -> AwayTalkEditorDialog(
                editing = dialog.talk,
                programme = data,
                today = today,
                weekendMeetingDay = weekendMeetingDay,
                saving = saving,
                serverError = serverError,
                onSave = { openedVersion, date, participantId, outlineId, customTitle, destination, notes ->
                    actions.onSaveAway(dialog.talk?.copy(rowVersion = openedVersion), date, participantId, outlineId, customTitle, destination, notes)
                },
                onDismiss = closeDialog,
            )
            is ProgrammeEditorDialog.DeleteAway -> AlertDialog(
                onDismissRequest = { if (!saving) closeDialog() },
                properties = secureDialogProperties(),
                title = {
                    SecureDialogWindow()
                    Text("Delete this away talk?")
                },
                text = {
                    Column(verticalArrangement = Arrangement.spacedBy(Dimens.spaceXs)) {
                        serverError?.let { error ->
                            InfoPanel(
                                title = "Not deleted",
                                message = error,
                                severity = InfoPanelSeverity.Error,
                                live = true,
                            )
                        }
                        Text(friendlyDate(dialog.talk.date), style = MaterialTheme.typography.bodyMedium)
                        Text(awayTalkDisplayTitle(dialog.talk), style = MaterialTheme.typography.titleSmall)
                        Text(
                            "${dialog.talk.speakerName} at ${dialog.talk.destination}. This removes it from his Overview as well.",
                            style = MaterialTheme.typography.bodyMedium,
                        )
                    }
                },
                confirmButton = {
                    TextButton(
                        enabled = !saving,
                        colors = ButtonDefaults.textButtonColors(contentColor = MaterialTheme.colorScheme.error),
                        onClick = { actions.onDeleteAway(dialog.talk) },
                    ) { Text(if (saving) "Deleting…" else "Delete") }
                },
                dismissButton = {
                    TextButton(enabled = !saving, onClick = closeDialog) { Text("Keep it") }
                },
            )
            is ProgrammeEditorDialog.Outline -> OutlineEditorDialog(
                editing = dialog.outline,
                saving = saving,
                serverError = serverError,
                onSave = { number, title, active ->
                    actions.onSaveOutline(dialog.outline?.id, number, title, active)
                },
                onDismiss = closeDialog,
            )
            is ProgrammeEditorDialog.SpeakerOutlines -> OutlineChecklistDialog(
                title = "${dialog.speaker.name}’s outlines",
                outlines = data.outlines,
                initialSelected = dialog.speaker.outlineIds,
                speakerActive = dialog.speaker.active,
                saving = saving,
                serverError = serverError,
                onSave = { selected ->
                    actions.onSaveSpeaker(dialog.speaker, selected)
                },
                onDismiss = closeDialog,
            )
            is ProgrammeEditorDialog.Visiting -> VisitingSpeakerEditorDialog(
                editing = dialog.speaker,
                outlines = data.outlines,
                saving = saving,
                serverError = serverError,
                onSave = { name, congregation, contact, active, outlineIds ->
                    actions.onSaveVisiting(dialog.speaker?.id, name, congregation, contact, active, outlineIds)
                },
                onDismiss = closeDialog,
            )
        }
    }
}

/**
 * Native dialog to add or edit an away talk, with Material 3 calendar date picker,
 * searchable brother selector, and searchable outline selector.
 */
@Composable
private fun AwayTalkEditorDialog(
    editing: AwayTalk?,
    programme: PublicTalkProgramme,
    today: LocalDate,
    weekendMeetingDay: String,
    saving: Boolean,
    serverError: String?,
    /** With the version the talk had when it was opened here, so WordPress refuses a save over a newer one. */
    onSave: (openedVersion: Int, date: String, participantId: String, outlineId: String?, customTitle: String, destination: String, notes: String) -> Unit,
    onDismiss: () -> Unit,
) {
    val brothers = remember(programme.speakers, editing) { awayTalkBrotherChoices(programme.speakers, editing) }
    val defaultDate = remember(today, weekendMeetingDay) { nextWeekendDate(today, weekendMeetingDay) }
    val initialCustom = remember(editing?.id) { awayTalkStartsWithCustomTitle(editing) }
    // The fields keep what they were opened with while a reload brings a newer version of the talk,
    // so the version is kept with them: sent with the newer one, they would undo that change unseen.
    val openedVersion = rememberSaveable(editing?.id) { editing?.rowVersion ?: 0 }
    var date by rememberSaveable(editing?.id, stateSaver = LocalDateSaver) {
        mutableStateOf(editing?.date?.let(::parseScheduleDateOrNull) ?: defaultDate)
    }
    // A new away talk starts with no brother chosen, so Save asks rather than picking one.
    var participantId by rememberSaveable(editing?.id) { mutableStateOf(editing?.participantId.orEmpty()) }
    var brotherQuery by rememberSaveable(editing?.id) { mutableStateOf("") }
    var customOutline by rememberSaveable(editing?.id) { mutableStateOf(initialCustom) }
    var outlineId by rememberSaveable(editing?.id) { mutableStateOf(editing?.outlineId) }
    var outlineQuery by rememberSaveable(editing?.id) { mutableStateOf("") }
    var customTitle by rememberSaveable(editing?.id) { mutableStateOf(if (initialCustom) editing?.title.orEmpty() else "") }
    var destination by rememberSaveable(editing?.id) { mutableStateOf(editing?.destination.orEmpty()) }
    var notes by rememberSaveable(editing?.id) { mutableStateOf(editing?.notes.orEmpty()) }
    var problem by rememberSaveable(editing?.id) { mutableStateOf<String?>(null) }
    var tries by remember { mutableIntStateOf(0) }

    val selectedBrother = brothers.firstOrNull { it.id == participantId }
    val preparedIds = selectedBrother?.outlineIds.orEmpty()
    val filteredBrothers = remember(brothers, brotherQuery, participantId) {
        val needle = brotherQuery.trim().lowercase()
        val matching = brothers.filter { needle.isEmpty() || it.name.lowercase().contains(needle) }
        val chosen = brothers.firstOrNull { it.id == participantId }
        if (chosen != null && matching.none { it.id == chosen.id }) listOf(chosen) + matching else matching
    }
    val filteredOutlines = remember(programme.outlines, preparedIds, outlineQuery, outlineId) {
        prioritizedOutlines(programme.outlines, preparedIds, outlineQuery, keepIds = setOfNotNull(outlineId)).take(25)
    }
    val selectedOutline = remember(programme.outlines, outlineId) {
        outlineId?.let { id -> programme.outlines.firstOrNull { it.id == id } }
    }

    FormAlertDialog(
        onDismissRequest = { if (!saving) onDismiss() },
        modifier = Modifier.testTag(PUBLIC_TALK_AWAY_DIALOG_TAG),
        dismissOnClickOutside = false,
        title = { Text(if (editing == null) "Add away talk" else "Edit away talk") },
        text = {
            ScrollingDialogBody(problem = problem ?: serverError, tries = tries) {
                MeetingDateField(
                    label = "Date",
                    date = date,
                    earliest = today.minusYears(1),
                    latest = today.plusYears(2),
                    enabled = !saving,
                    initial = date,
                    onPick = {
                        problem = null
                        date = it
                    },
                )
                SectionHeading("Brother")
                if (brothers.isEmpty()) {
                    Text(
                        "No active elders or ministerial servants are listed.",
                        style = MaterialTheme.typography.bodyMedium,
                        color = MaterialTheme.colorScheme.error,
                    )
                } else {
                    if (brothers.size > 6) {
                        OutlinedTextField(
                            value = brotherQuery,
                            onValueChange = { brotherQuery = it },
                            label = { Text("Search brothers") },
                            singleLine = true,
                            enabled = !saving,
                            modifier = Modifier.fillMaxWidth(),
                        )
                    }
                    filteredBrothers.take(12).forEach { brother ->
                        SelectableChoiceRow(
                            title = brother.name,
                            explanation = brother.subtitle.ifBlank { null },
                            selected = brother.id == participantId,
                            enabled = !saving,
                            onSelect = {
                                problem = null
                                participantId = brother.id
                            },
                        )
                    }
                    if (filteredBrothers.size > 12) {
                        Text(
                            "Type to narrow ${filteredBrothers.size} brothers.",
                            style = MaterialTheme.typography.bodySmall,
                            color = MaterialTheme.colorScheme.onSurfaceVariant,
                        )
                    }
                }
                SectionHeading("Talk")
                ToggleRow(
                    title = "Use a custom title",
                    explanation = if (customOutline) "Type a title that is not in the outline catalogue." else "Pick an outline from the catalogue below, or leave it to be announced.",
                    checked = customOutline,
                    enabled = !saving,
                    onCheckedChange = {
                        problem = null
                        customOutline = it
                        if (it) outlineId = null
                    },
                    contentPadding = PaddingValues(vertical = Dimens.spaceXs),
                )
                if (customOutline) {
                    OutlinedTextField(
                        value = customTitle,
                        onValueChange = { customTitle = it },
                        label = { Text("Custom talk title") },
                        enabled = !saving,
                        modifier = Modifier.fillMaxWidth(),
                    )
                } else {
                    if (selectedOutline != null) {
                        InsetPanel {
                            Text(
                                "Selected: No. ${selectedOutline.number} · ${selectedOutline.title}",
                                style = MaterialTheme.typography.bodyMedium,
                            )
                        }
                    }
                    OutlinedTextField(
                        value = outlineQuery,
                        onValueChange = { outlineQuery = it },
                        label = { Text("Search outlines by number or title") },
                        singleLine = true,
                        enabled = !saving,
                        modifier = Modifier.fillMaxWidth(),
                    )
                    SelectableChoiceRow(
                        title = "To be announced",
                        explanation = "Leave the outline blank for now.",
                        selected = outlineId == null,
                        enabled = !saving,
                        onSelect = { outlineId = null },
                    )
                    filteredOutlines.forEach { outline ->
                        SelectableChoiceRow(
                            title = "No. ${outline.number} · ${outline.title}",
                            explanation = if (outline.id in preparedIds) "Prepared by ${selectedBrother?.name ?: "this speaker"}" else null,
                            selected = outline.id == outlineId,
                            enabled = !saving,
                            onSelect = { outlineId = outline.id },
                        )
                    }
                }
                SectionHeading("Destination")
                OutlinedTextField(
                    value = destination,
                    onValueChange = {
                        problem = null
                        destination = it
                    },
                    label = { Text("Destination congregation") },
                    singleLine = true,
                    enabled = !saving,
                    modifier = Modifier.fillMaxWidth(),
                )
                OutlinedTextField(
                    value = notes,
                    onValueChange = { notes = it },
                    label = { Text("Private notes (optional)") },
                    supportingText = { Text("Visible only to public talk overseers, never on the speaker’s Overview.") },
                    minLines = 2,
                    enabled = !saving,
                    modifier = Modifier.fillMaxWidth(),
                )
            }
        },
        confirmButton = {
            TextButton(
                enabled = !saving,
                onClick = {
                    val error = validateAwayTalkDraft(date, participantId, customOutline, customTitle, destination, notes)
                    if (error != null) {
                        problem = error
                        tries += 1
                    } else {
                        onSave(
                            openedVersion,
                            requireNotNull(date).toString(),
                            participantId,
                            if (customOutline) null else outlineId,
                            if (customOutline) customTitle.trim() else "",
                            destination.trim(),
                            notes.trim(),
                        )
                    }
                },
            ) { Text(if (saving) "Saving…" else "Save") }
        },
        dismissButton = {
            TextButton(enabled = !saving, onClick = onDismiss) { Text("Cancel") }
        },
    )
}

@Composable
private fun OutlineEditorDialog(
    editing: TalkOutline?,
    saving: Boolean,
    serverError: String?,
    onSave: (number: Int, title: String, active: Boolean) -> Unit,
    onDismiss: () -> Unit,
) {
    var numberText by rememberSaveable(editing?.id) { mutableStateOf(editing?.number?.toString().orEmpty()) }
    var title by rememberSaveable(editing?.id) { mutableStateOf(editing?.title.orEmpty()) }
    var active by rememberSaveable(editing?.id) { mutableStateOf(editing?.active ?: true) }
    var openedNumber by rememberSaveable { mutableStateOf(numberText) }
    var openedTitle by rememberSaveable { mutableStateOf(title) }
    var openedActive by rememberSaveable { mutableStateOf(active) }
    LaunchedEffect(editing) {
        // WordPress takes no version with this save, and every field is sent: what a colleague
        // changed meanwhile is taken over in the fields the person left alone.
        val stored = editing ?: return@LaunchedEffect
        val storedNumber = stored.number.toString()
        numberText = typedOverNewer(numberText, opened = openedNumber, stored = storedNumber)
        title = typedOverNewer(title, opened = openedTitle, stored = stored.title)
        active = typedOverNewer(active, opened = openedActive, stored = stored.active)
        openedNumber = storedNumber
        openedTitle = stored.title
        openedActive = stored.active
    }
    var problem by rememberSaveable(editing?.id) { mutableStateOf<String?>(null) }
    var tries by remember { mutableIntStateOf(0) }

    FormAlertDialog(
        onDismissRequest = { if (!saving) onDismiss() },
        modifier = Modifier.testTag(PUBLIC_TALK_OUTLINE_DIALOG_TAG),
        dismissOnClickOutside = false,
        title = { Text(if (editing == null) "Add outline" else "Edit outline") },
        text = {
            ScrollingDialogBody(problem = problem ?: serverError, tries = tries) {
                OutlinedTextField(
                    value = numberText,
                    onValueChange = {
                        problem = null
                        numberText = it.filter(Char::isDigit).take(3)
                    },
                    label = { Text("Outline number") },
                    singleLine = true,
                    keyboardOptions = KeyboardOptions(keyboardType = KeyboardType.Number),
                    enabled = !saving,
                    modifier = Modifier.fillMaxWidth(),
                )
                OutlinedTextField(
                    value = title,
                    onValueChange = {
                        problem = null
                        title = it
                    },
                    label = { Text("Title") },
                    enabled = !saving,
                    modifier = Modifier.fillMaxWidth(),
                )
                if (editing != null) {
                    ToggleRow(
                        title = "Active outline",
                        explanation = "Retired outlines stay on past talks but are hidden from new schedules.",
                        checked = active,
                        enabled = !saving,
                        onCheckedChange = { active = it },
                        contentPadding = PaddingValues(vertical = Dimens.spaceXs),
                    )
                }
            }
        },
        confirmButton = {
            TextButton(
                enabled = !saving,
                onClick = {
                    validateOutlineDraft(numberText, title).fold(
                        onSuccess = { (number, cleanTitle) -> onSave(number, cleanTitle, active) },
                        onFailure = {
                            problem = it.message
                            tries += 1
                        },
                    )
                },
            ) { Text(if (saving) "Saving…" else "Save") }
        },
        dismissButton = {
            TextButton(enabled = !saving, onClick = onDismiss) { Text("Cancel") }
        },
    )
}

@Composable
private fun VisitingSpeakerEditorDialog(
    editing: VisitingProgrammeSpeaker?,
    outlines: List<TalkOutline>,
    saving: Boolean,
    serverError: String?,
    onSave: (name: String, congregation: String, contact: String, active: Boolean, outlineIds: List<String>) -> Unit,
    onDismiss: () -> Unit,
) {
    var name by rememberSaveable(editing?.id) { mutableStateOf(editing?.name.orEmpty()) }
    var congregation by rememberSaveable(editing?.id) { mutableStateOf(editing?.congregation.orEmpty()) }
    var contact by rememberSaveable(editing?.id) { mutableStateOf(editing?.contact.orEmpty()) }
    var active by rememberSaveable(editing?.id) { mutableStateOf(editing?.active ?: true) }
    val initialOutlines = remember(editing?.id, editing?.outlineIds) { editing?.outlineIds.orEmpty().toSet() }
    var selectedOutlines by rememberSaveable(editing?.id, stateSaver = StringSetSaver) {
        mutableStateOf(initialOutlines)
    }
    var openedName by rememberSaveable { mutableStateOf(name) }
    var openedCongregation by rememberSaveable { mutableStateOf(congregation) }
    var openedContact by rememberSaveable { mutableStateOf(contact) }
    var openedActive by rememberSaveable { mutableStateOf(active) }
    var openedOutlines by rememberSaveable(stateSaver = StringSetSaver) { mutableStateOf(initialOutlines) }
    LaunchedEffect(editing) {
        // As in Edit outline: a colleague's newer values stay where the person changed nothing.
        val stored = editing ?: return@LaunchedEffect
        name = typedOverNewer(name, opened = openedName, stored = stored.name)
        congregation = typedOverNewer(congregation, opened = openedCongregation, stored = stored.congregation)
        contact = typedOverNewer(contact, opened = openedContact, stored = stored.contact)
        active = typedOverNewer(active, opened = openedActive, stored = stored.active)
        selectedOutlines = ticksOverNewerOutlines(selectedOutlines, opened = openedOutlines, stored = initialOutlines)
        openedName = stored.name
        openedCongregation = stored.congregation
        openedContact = stored.contact
        openedActive = stored.active
        openedOutlines = initialOutlines
    }
    var outlineQuery by rememberSaveable(editing?.id) { mutableStateOf("") }
    var problem by rememberSaveable(editing?.id) { mutableStateOf<String?>(null) }
    var tries by remember { mutableIntStateOf(0) }

    val shownOutlines = remember(outlines, outlineQuery, initialOutlines, selectedOutlines) {
        checklistOutlines(outlines, initialOutlines, selectedOutlines, outlineQuery, limit = 30)
    }

    FormAlertDialog(
        onDismissRequest = { if (!saving) onDismiss() },
        modifier = Modifier.testTag(PUBLIC_TALK_VISITING_DIALOG_TAG),
        dismissOnClickOutside = false,
        title = { Text(if (editing == null) "Add visiting speaker" else "Edit visiting speaker") },
        text = {
            ScrollingDialogBody(problem = problem ?: serverError, tries = tries) {
                OutlinedTextField(
                    value = name,
                    onValueChange = {
                        problem = null
                        name = it
                    },
                    label = { Text("Speaker name") },
                    singleLine = true,
                    enabled = !saving,
                    modifier = Modifier.fillMaxWidth(),
                )
                OutlinedTextField(
                    value = congregation,
                    onValueChange = {
                        problem = null
                        congregation = it
                    },
                    label = { Text("Congregation") },
                    singleLine = true,
                    enabled = !saving,
                    modifier = Modifier.fillMaxWidth(),
                )
                OutlinedTextField(
                    value = contact,
                    onValueChange = { contact = it },
                    label = { Text("Contact (optional)") },
                    singleLine = true,
                    enabled = !saving,
                    modifier = Modifier.fillMaxWidth(),
                )
                if (editing != null) {
                    ToggleRow(
                        title = "Active",
                        explanation = "Inactive speakers stay on past talks but are hidden from new pickers.",
                        checked = active,
                        enabled = !saving,
                        onCheckedChange = { active = it },
                        contentPadding = PaddingValues(vertical = Dimens.spaceXs),
                    )
                }
                SectionHeading("Prepared outlines (${selectedOutlines.size})")
                OutlinedTextField(
                    value = outlineQuery,
                    onValueChange = { outlineQuery = it },
                    label = { Text("Search outlines") },
                    singleLine = true,
                    enabled = !saving,
                    modifier = Modifier.fillMaxWidth(),
                )
                shownOutlines.forEach { outline ->
                    CheckboxRow(
                        title = checklistOutlineTitle(outline),
                        checked = outline.id in selectedOutlines,
                        enabled = !saving,
                        onCheckedChange = { checked ->
                            selectedOutlines = if (checked) selectedOutlines + outline.id else selectedOutlines - outline.id
                        },
                        contentPadding = PaddingValues(vertical = Dimens.spaceXs),
                    )
                }
            }
        },
        confirmButton = {
            TextButton(
                enabled = !saving,
                onClick = {
                    val error = validateVisitingSpeakerDraft(name, congregation, contact)
                    if (error != null) {
                        problem = error
                        tries += 1
                    } else {
                        onSave(name.trim(), congregation.trim(), contact.trim(), active, selectedOutlines.toList())
                    }
                },
            ) { Text(if (saving) "Saving…" else "Save") }
        },
        dismissButton = {
            TextButton(enabled = !saving, onClick = onDismiss) { Text("Cancel") }
        },
    )
}

/** What the person made of a field that was [opened] with another value, or what is [stored] now if they left it alone. */
internal fun <T> typedOverNewer(typed: T, opened: T, stored: T): T = if (typed == opened) stored else typed

/** What the person ticked and unticked since the list was [opened], on top of what is [stored] now. */
internal fun ticksOverNewerOutlines(selected: Set<String>, opened: Set<String>, stored: Set<String>): Set<String> =
    stored + (selected - opened) - (opened - selected)

/**
 * A local speaker's prepared outlines. A brother who has left or is inactive can only
 * have outlines taken away (WordPress refuses new ones: participant_inactive).
 */
@Composable
private fun OutlineChecklistDialog(
    title: String,
    outlines: List<TalkOutline>,
    initialSelected: List<String>,
    speakerActive: Boolean,
    saving: Boolean,
    serverError: String?,
    onSave: (List<String>) -> Unit,
    onDismiss: () -> Unit,
) {
    val initialIds = remember(initialSelected) { initialSelected.toSet() }
    // ProgrammeDialogsHost keys this dialog by its speaker. A reload can bring outlines a colleague
    // changed meanwhile: the person's own ticks stay, and the colleague's are not undone.
    var opened by rememberSaveable(stateSaver = StringSetSaver) { mutableStateOf(initialIds) }
    var selected by rememberSaveable(stateSaver = StringSetSaver) { mutableStateOf(initialIds) }
    LaunchedEffect(initialIds) {
        selected = ticksOverNewerOutlines(selected, opened = opened, stored = initialIds)
        opened = initialIds
    }
    var query by rememberSaveable { mutableStateOf("") }
    val shown = remember(outlines, query, initialIds, selected) {
        checklistOutlines(outlines, initialIds, selected, query, limit = if (speakerActive) 40 else 0)
    }

    FormAlertDialog(
        onDismissRequest = { if (!saving) onDismiss() },
        dismissOnClickOutside = false,
        title = { Text(title) },
        text = {
            ScrollingDialogBody(problem = serverError) {
                if (!speakerActive) {
                    Text(INACTIVE_SPEAKER_OUTLINES_TEXT, style = MaterialTheme.typography.bodyMedium)
                }
                Text(
                    "${selected.size} outlines selected",
                    style = MaterialTheme.typography.bodyMedium,
                    color = MaterialTheme.colorScheme.onSurfaceVariant,
                )
                OutlinedTextField(
                    value = query,
                    onValueChange = { query = it },
                    label = { Text("Search outlines by number or title") },
                    singleLine = true,
                    enabled = !saving,
                    modifier = Modifier.fillMaxWidth(),
                )
                shown.forEach { outline ->
                    CheckboxRow(
                        title = checklistOutlineTitle(outline),
                        checked = outline.id in selected,
                        // A departed brother's list holds only the outlines he had (no others are offered).
                        enabled = !saving,
                        onCheckedChange = { checked ->
                            selected = if (checked) selected + outline.id else selected - outline.id
                        },
                        contentPadding = PaddingValues(vertical = Dimens.spaceXs),
                    )
                }
            }
        },
        confirmButton = {
            TextButton(
                enabled = !saving,
                onClick = { onSave(selected.toList()) },
            ) { Text(if (saving) "Saving…" else "Save") }
        },
        dismissButton = {
            TextButton(enabled = !saving, onClick = onDismiss) { Text("Cancel") }
        },
    )
}

@Composable
internal fun OwnOutlineSuggestionDialog(
    outlines: OwnPublicTalkOutlines?,
    loading: Boolean,
    saving: Boolean,
    error: String?,
    onDismiss: () -> Unit,
    onSave: (List<String>) -> Unit,
) {
    var chosen by rememberSaveable(outlines, stateSaver = StringSetSaver) {
        mutableStateOf(ownSuggestionStartIds(outlines))
    }
    var query by rememberSaveable { mutableStateOf("") }
    val visibleOutlines = remember(outlines, query, chosen) {
        prioritizedOutlines(outlines?.outlines.orEmpty(), chosen, query).take(40)
    }
    FormAlertDialog(
        onDismissRequest = { if (!saving) onDismiss() },
        title = { Text("Your public talk outlines") },
        text = {
            ScrollingDialogBody(problem = error, problemTitle = "Not sent") {
                Text(
                    "Send a list to the public talk overseer. It is not used until they approve it.",
                    style = MaterialTheme.typography.bodyMedium,
                )
                if (outlines?.pending != null) {
                    InfoPanel(
                        title = "Suggestion waiting",
                        message = "A suggestion is already waiting for review. Sending a new list replaces it.",
                        severity = InfoPanelSeverity.Info,
                    )
                }
                if (loading || outlines == null) {
                    Text(
                        if (loading) "Loading outlines…" else "Outlines are not available.",
                        style = MaterialTheme.typography.bodyLarge,
                    )
                } else {
                    Text(
                        "${chosen.size} outlines selected",
                        style = MaterialTheme.typography.bodyMedium,
                        color = MaterialTheme.colorScheme.onSurfaceVariant,
                    )
                    OutlinedTextField(
                        value = query,
                        onValueChange = { query = it },
                        label = { Text("Search outlines by number or title") },
                        singleLine = true,
                        enabled = !saving,
                        modifier = Modifier.fillMaxWidth(),
                    )
                    visibleOutlines.forEach { outline ->
                        CheckboxRow(
                            title = "No. ${outline.number} · ${outline.title}",
                            checked = outline.id in chosen,
                            enabled = !saving,
                            onCheckedChange = { checked ->
                                chosen = if (checked) chosen + outline.id else chosen - outline.id
                            },
                            contentPadding = PaddingValues(vertical = Dimens.spaceXs),
                        )
                    }
                }
            }
        },
        confirmButton = {
            TextButton(
                onClick = { onSave(chosen.toList()) },
                enabled = !saving && outlines != null,
            ) { Text(if (saving) "Sending…" else "Send") }
        },
        dismissButton = { TextButton(enabled = !saving, onClick = onDismiss) { Text("Close") } },
    )
}

/**
 * The ids the suggestion dialog starts with: the speaker's current outlines that are still in
 * the active catalogue. Retired outlines are not shown, so they cannot be unticked, and the
 * server refuses them (outline_inactive); leave them out like the web app does.
 */
internal fun ownSuggestionStartIds(outlines: OwnPublicTalkOutlines?): Set<String> {
    if (outlines == null) return emptySet()
    val active = outlines.outlines.filter { it.active }.map { it.id }.toSet()
    return outlines.selected.filter { it in active }.toSet()
}

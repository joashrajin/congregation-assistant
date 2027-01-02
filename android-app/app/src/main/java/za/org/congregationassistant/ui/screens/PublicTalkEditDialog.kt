package za.org.congregationassistant.ui.screens

import androidx.compose.foundation.clickable
import androidx.compose.foundation.layout.Arrangement
import androidx.compose.foundation.layout.Column
import androidx.compose.foundation.layout.ColumnScope
import androidx.compose.foundation.layout.FlowRow
import androidx.compose.foundation.layout.PaddingValues
import androidx.compose.foundation.layout.Row
import androidx.compose.foundation.layout.fillMaxWidth
import androidx.compose.foundation.layout.heightIn
import androidx.compose.foundation.layout.padding
import androidx.compose.foundation.lazy.LazyColumn
import androidx.compose.foundation.lazy.LazyListScope
import androidx.compose.foundation.lazy.items
import androidx.compose.foundation.relocation.BringIntoViewRequester
import androidx.compose.foundation.relocation.bringIntoViewRequester
import androidx.compose.foundation.rememberScrollState
import androidx.compose.foundation.selection.selectableGroup
import androidx.compose.foundation.text.KeyboardOptions
import androidx.compose.foundation.verticalScroll
import androidx.compose.material3.AlertDialog
import androidx.compose.material3.ButtonDefaults
import androidx.compose.material3.HorizontalDivider
import androidx.compose.material3.Icon
import androidx.compose.material3.MaterialTheme
import androidx.compose.material3.OutlinedTextField
import androidx.compose.material3.Text
import androidx.compose.material3.TextButton
import androidx.compose.runtime.Composable
import androidx.compose.runtime.LaunchedEffect
import androidx.compose.runtime.derivedStateOf
import androidx.compose.runtime.getValue
import androidx.compose.runtime.key
import androidx.compose.runtime.mutableIntStateOf
import androidx.compose.runtime.mutableStateOf
import androidx.compose.runtime.remember
import androidx.compose.runtime.saveable.listSaver
import androidx.compose.runtime.saveable.rememberSaveable
import androidx.compose.runtime.setValue
import androidx.compose.ui.Alignment
import androidx.compose.ui.Modifier
import androidx.compose.ui.platform.testTag
import androidx.compose.ui.semantics.Role
import androidx.compose.ui.semantics.heading
import androidx.compose.ui.semantics.semantics
import androidx.compose.ui.text.input.KeyboardType
import androidx.compose.ui.unit.dp
import java.time.DayOfWeek
import java.time.LocalDate
import java.time.format.TextStyle
import java.time.temporal.TemporalAdjusters
import java.util.Locale
import za.org.congregationassistant.data.Candidate
import za.org.congregationassistant.data.DEFAULT_OUTLINE_REPEAT_WEEKS
import za.org.congregationassistant.data.HospitalityGroup
import za.org.congregationassistant.data.ProgrammeSpeaker
import za.org.congregationassistant.data.PublicTalk
import za.org.congregationassistant.data.PublicTalkCreateRequest
import za.org.congregationassistant.data.PublicTalkDeleteRequest
import za.org.congregationassistant.data.PublicTalkDetailsRequest
import za.org.congregationassistant.data.PublicTalkPeople
import za.org.congregationassistant.data.Schedule
import za.org.congregationassistant.data.TalkOutline
import za.org.congregationassistant.data.VisitingProgrammeSpeaker
import za.org.congregationassistant.data.VisitingSpeaker
import za.org.congregationassistant.ui.PublicTalkPeopleChoices
import za.org.congregationassistant.ui.components.InfoPanel
import za.org.congregationassistant.ui.components.InfoPanelSeverity
import za.org.congregationassistant.ui.components.SectionHeading
import za.org.congregationassistant.ui.components.CheckboxRow
import za.org.congregationassistant.ui.components.SelectableChoiceRow
import za.org.congregationassistant.ui.components.ToggleRow
import za.org.congregationassistant.ui.theme.AppIcons
import za.org.congregationassistant.ui.theme.Dimens
import androidx.compose.material3.OutlinedButton
import androidx.compose.material3.Surface

internal const val PUBLIC_TALK_EDIT_DIALOG_TAG = "public-talk-edit-dialog"
internal const val PUBLIC_TALK_CREATE_DIALOG_TAG = "public-talk-create-dialog"
internal const val VISIT_PEOPLE_DIALOG_TAG = "visit-people-dialog"
internal const val DIALOG_PROBLEM_TAG = "dialog-problem"
internal const val PUBLIC_TALK_SPEAKERS_RETRY_TAG = "public-talk-speakers-retry"
internal const val PUBLIC_TALK_DELETE_TAG = "public-talk-delete"
internal const val PUBLIC_TALK_DELETE_CONFIRM_TAG = "public-talk-delete-confirm"
internal const val PUBLIC_TALK_DATE_STEP_TAG = "public-talk-date-step"
internal const val PUBLIC_TALK_CHOSEN_DATE_TAG = "public-talk-chosen-date"
internal const val PUBLIC_TALK_CHANGE_DATE_TAG = "public-talk-change-date"
internal const val PUBLIC_TALK_HOSPITALITY_GROUPS_TAG = "public-talk-hospitality-groups"
internal const val PUBLIC_TALK_HOSPITALITY_HOST_TAG = "public-talk-hospitality-host"
internal const val PUBLIC_TALK_PICK_HOSPITALITY_HOST_TAG = "public-talk-pick-hospitality-host"
internal const val PUBLIC_TALK_PICK_OUTLINE_TAG = "public-talk-pick-outline"
internal const val OUTLINE_DATES_FAILED = "When an outline was last given here could not be loaded."
internal const val PUBLIC_TALK_REPEAT_NOTE_TAG = "public-talk-repeat-note"
internal const val PUBLIC_TALK_PICK_VISITING_TAG = "public-talk-pick-visiting"
internal const val PUBLIC_TALK_OUTLINE_PICKER_LIST_TAG = "public-talk-outline-picker-list"
internal const val PUBLIC_TALK_OUTLINE_PICKER_COUNT_TAG = "public-talk-outline-picker-count"
internal const val PUBLIC_TALK_HOST_PICKER_LIST_TAG = "public-talk-host-picker-list"
internal const val PUBLIC_TALK_HOST_PICKER_COUNT_TAG = "public-talk-host-picker-count"
internal const val PUBLIC_TALK_VISITING_PICKER_LIST_TAG = "public-talk-visiting-picker-list"
internal const val PUBLIC_TALK_VISITING_PICKER_COUNT_TAG = "public-talk-visiting-picker-count"
internal fun hospitalityGroupChoiceTag(groupId: Int) = "public-talk-hospitality-group:$groupId"

internal const val HOSPITALITY_GROUPS_EXPLANATION =
    "Only publishers in the ticked groups can offer to take the speaker for coffee or a meal. Tick none to let anyone offer. An offer already made stays."

internal const val CHOOSE_LOCAL_SPEAKER_MESSAGE = "Choose the local speaker, or turn on Visiting speaker."
internal const val DIFFERENT_TALK_PEOPLE_MESSAGE = "The speaker, chairman and reader must be different people."
internal const val ON_SUPPORT_ROSTER_NOTE = "On the support roster this Sunday"

/** The server's limits (Public_Talks::values() and private_values()). */
internal const val MAX_TALK_TITLE_CHARS = 200
private const val MAX_VISITING_SPEAKER_CHARS = 120

/** What the edit screen holds, before it becomes a request. */
internal data class PublicTalkDetailsDraft(
    val talkNumber: String,
    val title: String,
    val songNumber: String,
    val visiting: Boolean,
    val speakerName: String,
    val speakerCongregation: String,
    val hasMedia: Boolean,
    val speakerStays: Boolean,
    /**
     * The groups ticked under Hospitality from (none: anyone may offer), as ascending ids.
     * It may hold a group not offered now (retired, or not yet loaded), which then has no box
     * and is never sent. Null when WordPress offers no choices: the groups are then neither
     * shown nor sent.
     */
    val hospitalityGroupIds: List<Int>? = null,
    /** Assigned hospitality host participant ID for a visiting speaker, or null when unassigned. */
    val hospitalityHostId: String? = null,
)

internal fun PublicTalk.detailsDraft(choices: List<HospitalityGroup>? = null): PublicTalkDetailsDraft = PublicTalkDetailsDraft(
    talkNumber = talkNumber?.toString().orEmpty(),
    title = title,
    songNumber = songNumber?.toString().orEmpty(),
    visiting = !isLocal,
    speakerName = if (isLocal) "" else speakerName,
    speakerCongregation = if (isLocal) "" else speakerCongregation.orEmpty(),
    hasMedia = hasMedia == true,
    speakerStays = speakerStays == true,
    // The groups as WordPress stores them; each one still offered gets a ticked box, so a
    // group re-activated while the editor is open shows ticked. Null when nothing is offered,
    // or when the talk's list couldn't be read: the groups are then left as they are.
    hospitalityGroupIds = hospitalityGroupIds?.takeUnless { choices.isNullOrEmpty() }?.distinct()?.sorted(),
    hospitalityHostId = hospitalityHostId?.takeIf { !isLocal && it.isNotBlank() },
)

/**
 * The ticked groups that are offered now: a box shows ticked for each, and only these are
 * sent, so a group retired or combined while the editor is open is never sent back. Null
 * when WordPress offers no choices (a plugin older than 0.1.192, or no active group): the
 * talk's groups are then left as they are.
 */
internal fun offeredHospitalityGroups(stored: List<Int>?, choices: List<HospitalityGroup>?): List<Int>? {
    if (choices.isNullOrEmpty()) return null
    val offered = choices.map(HospitalityGroup::id).toSet()
    return stored.orEmpty().filter { it in offered }.distinct()
}

/** The visiting speaker as entered, compared the way a person would read it. */
private fun PublicTalkDetailsDraft.speakerIdentity(): List<String>? =
    if (visiting) {
        listOf(speakerName, speakerCongregation).map { it.trim().replace(Regex("\\s+"), " ") }
    } else {
        null
    }

/** Whether this draft names a different speaker from the talk as loaded. */
internal fun PublicTalkDetailsDraft.speakerChangedFrom(original: PublicTalkDetailsDraft): Boolean =
    speakerIdentity() != original.speakerIdentity()

/**
 * The request for a valid draft, or the first problem to show. Number and
 * song may be blank: they are not always known when a talk is scheduled.
 */
internal fun PublicTalkDetailsDraft.toRequest(
    talk: PublicTalk,
    /** The draft as the editor opened, to tell whether the groups were changed. */
    original: PublicTalkDetailsDraft? = null,
    /** The groups offered now. */
    choices: List<HospitalityGroup>? = null,
): Result<PublicTalkDetailsRequest> =
    validated().map { details ->
        val nextHostId = hospitalityHostId?.takeIf { visiting && it.isNotBlank() }
        val hostChanged = if (original != null) {
            // WordPress releases the host with the speaker, so the same host must be sent again.
            nextHostId != original.hospitalityHostId || (nextHostId != null && speakerChangedFrom(original))
        } else {
            nextHostId != null
        }
        PublicTalkDetailsRequest(
            talkId = talk.id,
            talkNumber = details.talkNumber,
            title = details.title,
            songNumber = details.songNumber,
            visitingSpeaker = details.visitingSpeaker,
            hasMedia = details.hasMedia,
            speakerStays = details.speakerStays,
            expectedVersion = talk.rowVersion,
            hospitalityGroupIds = hospitalityGroupsToSend(original, choices),
            hospitalityHostId = nextHostId,
            updateHospitalityHost = hostChanged,
        )
    }

/**
 * The groups an edit sends: nothing at all when they weren't changed, so they stay as
 * WordPress has them (a group retired or re-activated since can't be lost or refused);
 * otherwise none for a local speaker, or the ticked groups that are offered now.
 */
private fun PublicTalkDetailsDraft.hospitalityGroupsToSend(
    original: PublicTalkDetailsDraft?,
    choices: List<HospitalityGroup>?,
): List<Int>? {
    val ticked = hospitalityGroupIds ?: return null
    return when {
        original != null && ticked == original.hospitalityGroupIds -> null
        // Hospitality groups are for a visiting speaker only.
        !visiting -> emptyList()
        else -> offeredHospitalityGroups(ticked, choices)
    }
}

/** The host chosen for a new talk, when offered on its date: a host chosen for another date may be away then. */
internal fun PublicTalkDetailsDraft.hostOffered(hosts: List<Candidate>?): String? =
    hospitalityHostId?.takeIf { id -> hosts?.any { it.id == id } == true }

/** Who can host on the date of the talk being edited; null while that is loading, or when it did not load. */
internal fun PublicTalkPeopleChoices?.hostsOffered(): List<Candidate>? =
    this?.takeIf { !it.loading && it.error == null }?.people?.hospitalityHosts

/**
 * The request to add a talk on [date] given by [localSpeakerId] or by the
 * visiting speaker entered, with the chairman and reader if chosen, or the
 * first problem to show. WordPress keeps no local talk without its speaker.
 */
internal fun PublicTalkDetailsDraft.toCreateRequest(
    date: LocalDate,
    localSpeakerId: String?,
    chairmanId: String? = null,
    readerId: String? = null,
    /** The groups offered now. */
    choices: List<HospitalityGroup>? = null,
    /** Who can host on [date]. */
    hosts: List<Candidate>? = null,
): Result<PublicTalkCreateRequest> {
    val details = validated().getOrElse { return Result.failure(it) }
    if (!visiting && localSpeakerId.isNullOrBlank()) {
        return Result.failure(IllegalArgumentException(CHOOSE_LOCAL_SPEAKER_MESSAGE))
    }
    val people = listOfNotNull(localSpeakerId.takeUnless { visiting }, chairmanId, readerId)
    if (people.size != people.distinct().size) {
        return Result.failure(IllegalArgumentException(DIFFERENT_TALK_PEOPLE_MESSAGE))
    }
    return Result.success(
        PublicTalkCreateRequest(
            date = date.toString(),
            talkNumber = details.talkNumber,
            title = details.title,
            songNumber = details.songNumber,
            speakerParticipantId = if (visiting) null else localSpeakerId,
            visitingSpeaker = details.visitingSpeaker,
            hasMedia = details.hasMedia,
            speakerStays = details.speakerStays,
            chairmanParticipantId = chairmanId,
            watchtowerReaderParticipantId = readerId,
            // Hospitality groups are for a visiting speaker only, and only those offered now.
            hospitalityGroupIds = hospitalityGroupIds?.let { offeredHospitalityGroups(it, choices) }.takeIf { visiting },
            hospitalityHostId = hostOffered(hosts)?.takeIf { visiting && it.isNotBlank() },
        ),
    )
}

/** A draft that passed every check, shared by editing and adding a talk. */
private data class ValidatedTalkDetails(
    val talkNumber: Int?,
    val title: String,
    val songNumber: Int?,
    val visitingSpeaker: VisitingSpeaker?,
    val hasMedia: Boolean,
    val speakerStays: Boolean,
)

private fun PublicTalkDetailsDraft.validated(): Result<ValidatedTalkDetails> {
    fun optionalNumber(value: String, label: String): Result<Int?> {
        val text = value.trim()
        if (text.isEmpty()) return Result.success(null)
        val number = text.toIntOrNull()
        return if (number == null || number !in 1..999) {
            Result.failure(IllegalArgumentException("$label must be a number from 1 to 999, or left blank."))
        } else {
            Result.success(number)
        }
    }
    val talkNumber = optionalNumber(talkNumber, "Talk number").getOrElse { return Result.failure(it) }
    val songNumber = optionalNumber(songNumber, "Song").getOrElse { return Result.failure(it) }
    val cleanTitle = title.trim()
    if (cleanTitle.codePointCount(0, cleanTitle.length) > MAX_TALK_TITLE_CHARS) {
        return Result.failure(IllegalArgumentException("The title can be up to $MAX_TALK_TITLE_CHARS characters."))
    }
    val speaker = if (visiting) {
        val name = speakerName.trim()
        val congregation = speakerCongregation.trim()
        when {
            name.isEmpty() -> return Result.failure(IllegalArgumentException("Enter the visiting speaker's name."))
            name.codePointCount(0, name.length) > MAX_VISITING_SPEAKER_CHARS ->
                return Result.failure(IllegalArgumentException("The speaker's name can be up to $MAX_VISITING_SPEAKER_CHARS characters."))
            congregation.codePointCount(0, congregation.length) > MAX_VISITING_SPEAKER_CHARS ->
                return Result.failure(IllegalArgumentException("The congregation can be up to $MAX_VISITING_SPEAKER_CHARS characters."))
        }
        VisitingSpeaker(name = name, congregation = congregation)
    } else {
        null
    }
    return Result.success(
        ValidatedTalkDetails(
            talkNumber = talkNumber,
            title = cleanTitle,
            songNumber = songNumber,
            visitingSpeaker = speaker,
            hasMedia = hasMedia,
            speakerStays = speakerStays,
        ),
    )
}

/**
 * Weekend meeting dates from [today] that have no talk yet (a cancelled one
 * does not count), soonest first: the dates a new talk can be added on.
 *
 * Only dates inside the loaded schedule are offered (it ends about 13 weeks
 * ahead): a later date may already have a talk the phone hasn't seen, and the
 * server would refuse it only after the whole talk was filled in.
 */
internal fun freePublicTalkDates(schedule: Schedule?, today: LocalDate, count: Int = 12): List<LocalDate> {
    schedule ?: return emptyList()
    val lastLoaded = runCatching { LocalDate.parse(schedule.to) }.getOrNull() ?: return emptyList()
    val weekendDay = schedule.terminology.weekendMeetingDay.trim().uppercase()
        .let { name -> DayOfWeek.entries.firstOrNull { it.name == name } }
        ?: DayOfWeek.SUNDAY
    val taken = schedule.publicTalks
        .filter { it.status != "cancelled" }
        .mapNotNull { runCatching { LocalDate.parse(it.date) }.getOrNull() }
        .toSet()
    // A weekend whose meeting an event cancels takes no talk.
    val cancelling = schedule.specialEvents.filter { it.cancelsWeekend == true }.mapNotNull { event ->
        val start = parseScheduleDateOrNull(event.startDate) ?: return@mapNotNull null
        val end = parseScheduleDateOrNull(event.endDate) ?: return@mapNotNull null
        scheduleWeekStart(start)..scheduleWeekStart(end).plusDays(6)
    }
    val first = today.with(TemporalAdjusters.nextOrSame(weekendDay))
    return generateSequence(first) { it.plusWeeks(1) }
        .takeWhile { !it.isAfter(lastLoaded) }
        .filterNot { date -> date in taken || cancelling.any { date in it } }
        .take(count)
        .toList()
}

/**
 * Change a public talk's details on the go: number, title and song, a
 * visiting speaker entered by hand, and whether the speaker brings media or
 * stays for hospitality. A local speaker is changed from the schedule.
 * With [onDelete] the talk can also be deleted, after a second question.
 */
@Composable
internal fun PublicTalkEditDialog(
    talk: PublicTalk,
    saving: Boolean,
    error: String?,
    onSave: (PublicTalkDetailsRequest) -> Unit,
    onDismiss: () -> Unit,
    /** Set on a phone that manages public talks, with a plugin that can delete one. */
    onDelete: ((PublicTalkDeleteRequest) -> Unit)? = null,
    /** The groups a visiting talk's hospitality can be limited to; null from a plugin older than 0.1.192. */
    hospitalityGroupChoices: List<HospitalityGroup>? = null,
    /** Who can host on the talk's date, or why that did not load; null until it is asked for. */
    people: PublicTalkPeopleChoices? = null,
    /** Asks who is free on the talk's date; again with retry after a failure. */
    onLoadPeople: (date: String, retry: Boolean) -> Unit = { _, _ -> },
    /** Outlines catalogue from the talk programme, when loaded. */
    outlines: List<TalkOutline> = emptyList(),
    /** Visiting speaker directory from the talk programme, when loaded. */
    visitingSpeakers: List<VisitingProgrammeSpeaker> = emptyList(),
    /** Local speakers and their prepared outlines from the talk programme, when loaded. */
    programmeSpeakers: List<ProgrammeSpeaker> = emptyList(),
    /** True while the talk programme catalogue is still loading. */
    programmeLoading: Boolean = false,
    /** True when it could not be loaded and there is no earlier copy. */
    programmeFailed: Boolean = false,
    /** An outline used here again within this many weeks gets a note. */
    repeatWeeks: Int = DEFAULT_OUTLINE_REPEAT_WEEKS,
) {
    val original = remember(talk.id, talk.rowVersion) { talk.detailsDraft(hospitalityGroupChoices) }
    // What is typed belongs to this version of this talk. Saved state is found again by where it
    // sits in the app, not by the inputs it was remembered with, so without this key a draft kept
    // when Android closed the app in the background was handed to the next talk opened here, and
    // saved onto that other talk. (The rest of what is kept here has the talk's key from the caller.)
    var draft by key(talk.id, talk.rowVersion) {
        rememberSaveable(stateSaver = PublicTalkDetailsDraftSaver) { mutableStateOf(original) }
    }
    var pickingOutline by rememberSaveable(talk.id) { mutableStateOf(false) }
    var pickingVisiting by rememberSaveable(talk.id) { mutableStateOf(false) }
    var pickingHost by rememberSaveable(talk.id) { mutableStateOf(false) }
    // Who is free depends on the date, which a reload can change while this is open.
    LaunchedEffect(talk.id, talk.date) { onLoadPeople(talk.date, false) }
    val hosts = people.hostsOffered()
    val preparedOutlineIds = remember(draft.visiting, draft.speakerName, draft.speakerCongregation, talk.speakerParticipantId, visitingSpeakers, programmeSpeakers) {
        preparedOutlineIdsFor(
            visiting = draft.visiting,
            localSpeakerId = talk.speakerParticipantId,
            visitingName = draft.speakerName,
            visitingCongregation = draft.speakerCongregation,
            visitingSpeakers = visitingSpeakers,
            programmeSpeakers = programmeSpeakers,
        )
    }
    val datedOutlines = remember(outlines, programmeFailed) { outlines.datedAsRead(programmeFailed) }
    val activeOutlines = remember(datedOutlines) { datedOutlines.filter(TalkOutline::active) }
    val activeVisiting = remember(visitingSpeakers) { visitingSpeakers.filter(VisitingProgrammeSpeaker::active) }
    // Read here, the draft itself would rebuild the dialog's window on every key;
    // this changes only when the first change is made or undone.
    val unchanged by remember(talk.id, talk.rowVersion) { derivedStateOf { draft == original } }
    var problem by rememberSaveable(talk.id) { mutableStateOf<String?>(null) }
    // Counts the Saves that failed, so the same problem comes back into view on each.
    var failedTries by remember { mutableIntStateOf(0) }
    // The question is about the talk as shown. A newer version (changed in
    // WordPress while it was open) closes it, so Delete never sends that
    // version unseen; asking again shows the talk as it is now. Keyed like the draft, so a
    // question kept for one talk is never asked about another.
    var confirmingDelete by key(talk.id, talk.rowVersion) { rememberSaveable { mutableStateOf(false) } }
    // Which button asked last, so a failure says what did not happen.
    var deleteAsked by rememberSaveable(talk.id) { mutableStateOf(false) }
    // Media and hospitality describe the speaker: a new speaker starts without
    // them, and changing back restores what the loaded speaker had.
    fun withSpeaker(next: PublicTalkDetailsDraft): PublicTalkDetailsDraft = when {
        !next.speakerChangedFrom(original) -> next.copy(
            hasMedia = original.hasMedia,
            speakerStays = original.speakerStays,
            hospitalityHostId = original.hospitalityHostId,
        )
        !draft.speakerChangedFrom(original) -> next.copy(
            hasMedia = false,
            speakerStays = false,
            hospitalityHostId = null,
        )
        else -> next
    }
    FormAlertDialog(
        onDismissRequest = { if (!saving) onDismiss() },
        modifier = Modifier.testTag(PUBLIC_TALK_EDIT_DIALOG_TAG),
        // Once something is changed, a tap just outside the dialog doesn't throw it away.
        dismissOnClickOutside = unchanged,
        title = { Text("Edit public talk") },
        text = {
            ScrollingDialogBody(
                problem = problem ?: error,
                problemTitle = if (problem == null && deleteAsked) "Not deleted" else "Not saved",
                tries = failedTries,
            ) {
                Text(friendlyDate(talk.date), style = MaterialTheme.typography.bodyMedium)
                OutlineCatalogueButton(activeOutlines, programmeLoading, programmeFailed, enabled = !saving) { pickingOutline = true }
                TalkNumberTitleSongFields(draft, datedOutlines, talk.date, repeatWeeks, talk.id) { draft = it }
                if (talk.isLocal) {
                    Text(
                        "Speaker: ${talk.speakerName.trim().ifEmpty { "not assigned" }} (change a local speaker in the schedule)",
                        style = MaterialTheme.typography.bodyMedium,
                    )
                    ToggleRow(
                        title = "Use a visiting speaker instead",
                        explanation = null,
                        checked = draft.visiting,
                        enabled = !saving,
                        onCheckedChange = { draft = withSpeaker(draft.copy(visiting = it)) },
                        contentPadding = PaddingValues(vertical = Dimens.spaceXs),
                    )
                }
                if (draft.visiting) {
                    if (activeVisiting.isNotEmpty()) {
                        OutlinedButton(
                            onClick = { pickingVisiting = true },
                            enabled = !saving,
                            modifier = Modifier
                                .fillMaxWidth()
                                .heightIn(min = Dimens.minTouchTarget)
                                .testTag(PUBLIC_TALK_PICK_VISITING_TAG),
                        ) { Text("Choose from visiting speakers") }
                    }
                    VisitingSpeakerFields(draft) { draft = withSpeaker(it) }
                }
                SpeakerNeedsToggles(draft, saving) { draft = it }
                if (draft.visiting && people != null && hosts == null) {
                    PeopleLoadingOrFailed(people, enabled = !saving) { onLoadPeople(talk.date, true) }
                }
                if (draft.visiting && (!hosts.isNullOrEmpty() || draft.hospitalityHostId != null)) {
                    val currentHostLabel = hosts?.firstOrNull { it.id == draft.hospitalityHostId }?.displayName
                        ?: talk.hospitality?.hostName?.takeIf { draft.hospitalityHostId == talk.hospitalityHostId }
                    HospitalityHostRow(
                        hostLabel = currentHostLabel,
                        hasHost = draft.hospitalityHostId != null,
                        enabled = !saving,
                        canPick = hosts != null,
                        onPick = { pickingHost = true },
                        onClear = { draft = draft.copy(hospitalityHostId = null) },
                    )
                }
                HospitalityGroupChoices(draft, hospitalityGroupChoices, saving) { draft = it }
                if (onDelete != null) {
                    TextButton(
                        enabled = !saving,
                        onClick = { confirmingDelete = true },
                        colors = ButtonDefaults.textButtonColors(contentColor = MaterialTheme.colorScheme.error),
                        modifier = Modifier
                            .heightIn(min = Dimens.minTouchTarget)
                            .testTag(PUBLIC_TALK_DELETE_TAG),
                    ) { Text(if (saving && deleteAsked) "Deleting…" else "Delete talk") }
                }
            }
        },
        confirmButton = {
            TextButton(
                enabled = !saving,
                onClick = {
                    deleteAsked = false
                    draft.toRequest(talk, original, hospitalityGroupChoices).fold(
                        onSuccess = { request ->
                            problem = null
                            // A local talk keeps its speaker unless a visiting one was entered.
                            onSave(if (talk.isLocal && !draft.visiting) request.copy(visitingSpeaker = null) else request)
                        },
                        onFailure = {
                            problem = it.message
                            failedTries += 1
                        },
                    )
                },
            ) { Text(if (saving && !deleteAsked) "Saving…" else "Save") }
        },
        dismissButton = { TextButton(enabled = !saving, onClick = onDismiss) { Text("Cancel") } },
    )
    if (pickingOutline) {
        TalkOutlinePickerDialog(
            outlines = activeOutlines,
            preparedIds = preparedOutlineIds,
            currentNumber = draft.talkNumber.trim().toIntOrNull(),
            date = talk.date,
            repeatWeeks = repeatWeeks,
            talkId = talk.id,
            onPick = { outline ->
                draft = draft.copy(talkNumber = outline.number.toString(), title = outline.title)
                pickingOutline = false
            },
            onDismiss = { pickingOutline = false },
        )
    }
    if (pickingVisiting) {
        VisitingSpeakerPickerDialog(
            speakers = activeVisiting,
            currentName = draft.speakerName,
            currentCongregation = draft.speakerCongregation,
            onPick = { speaker ->
                draft = withSpeaker(
                    draft.copy(
                        visiting = true,
                        speakerName = speaker.name,
                        speakerCongregation = speaker.congregation,
                    ),
                )
                pickingVisiting = false
            },
            onDismiss = { pickingVisiting = false },
        )
    }
    if (pickingHost) {
        HospitalityHostPickerDialog(
            hosts = hosts.orEmpty(),
            currentHostId = draft.hospitalityHostId,
            onPick = { hostId ->
                draft = draft.copy(hospitalityHostId = hostId)
                pickingHost = false
            },
            onDismiss = { pickingHost = false },
        )
    }
    if (confirmingDelete && onDelete != null) {
        AlertDialog(
            onDismissRequest = { confirmingDelete = false },
            modifier = Modifier.testTag(PUBLIC_TALK_DELETE_CONFIRM_TAG),
            properties = secureDialogProperties(),
            title = {
                SecureDialogWindow()
                Text("Delete this public talk?")
            },
            text = {
                Column(
                    modifier = Modifier.verticalScroll(rememberScrollState()),
                    verticalArrangement = Arrangement.spacedBy(Dimens.spaceXs),
                ) {
                    Text(friendlyDate(talk.date), style = MaterialTheme.typography.bodyMedium)
                    Text(publicTalkTitle(talk), style = MaterialTheme.typography.titleSmall)
                    Text(
                        "It is removed for everyone, with its chairman, reader and any hospitality offer. " +
                            "This can't be undone.",
                        style = MaterialTheme.typography.bodyMedium,
                    )
                }
            },
            confirmButton = {
                TextButton(
                    enabled = !saving,
                    onClick = {
                        confirmingDelete = false
                        deleteAsked = true
                        problem = null
                        onDelete(PublicTalkDeleteRequest(talkId = talk.id, expectedVersion = talk.rowVersion))
                    },
                    colors = ButtonDefaults.textButtonColors(contentColor = MaterialTheme.colorScheme.error),
                ) { Text("Delete") }
            },
            dismissButton = { TextButton(onClick = { confirmingDelete = false }) { Text("Keep it") } },
        )
    }
}

/** Opens the outline catalogue, and says when it is loading, or when it or its dates could not be loaded. */
@Composable
private fun OutlineCatalogueButton(
    outlines: List<TalkOutline>,
    loading: Boolean,
    failed: Boolean,
    enabled: Boolean,
    onOpen: () -> Unit,
) {
    if (outlines.isNotEmpty()) {
        OutlinedButton(
            onClick = onOpen,
            enabled = enabled,
            modifier = Modifier
                .fillMaxWidth()
                .heightIn(min = Dimens.minTouchTarget)
                .testTag(PUBLIC_TALK_PICK_OUTLINE_TAG),
        ) { Text("Choose from outline catalogue") }
    }
    if (failed || (loading && outlines.isEmpty())) {
        Text(
            when {
                loading -> "Loading outline catalogue…"
                outlines.isEmpty() -> "The outline catalogue could not be loaded. You can still enter the talk number and title."
                else -> OUTLINE_DATES_FAILED
            },
            style = MaterialTheme.typography.bodySmall,
            color = MaterialTheme.colorScheme.onSurfaceVariant,
        )
    }
}

/**
 * Under the number: when the outline with that number was last given here, and a note when that is
 * too close to this talk's [date]. [talkId] is the talk being edited, which does not count.
 */
@Composable
private fun TalkNumberTitleSongFields(
    draft: PublicTalkDetailsDraft,
    outlines: List<TalkOutline>,
    date: String,
    repeatWeeks: Int,
    talkId: String?,
    onChange: (PublicTalkDetailsDraft) -> Unit,
) {
    val outline = draft.talkNumber.trim().toIntOrNull()?.let { number -> outlines.firstOrNull { it.number == number } }
    val history = outline?.let { outlineHistoryText(it, talkId) }
    OutlinedTextField(
        value = draft.talkNumber,
        onValueChange = { onChange(draft.copy(talkNumber = it.take(4))) },
        label = { Text("Talk number (optional)") },
        supportingText = history?.let { { Text(it) } },
        singleLine = true,
        keyboardOptions = KeyboardOptions(keyboardType = KeyboardType.Number),
        modifier = Modifier.fillMaxWidth(),
    )
    outline?.let { outlineRepeatNote(it, date, repeatWeeks, talkId) }?.let {
        InfoPanel(
            message = it,
            severity = InfoPanelSeverity.Warning,
            live = true,
            modifier = Modifier.testTag(PUBLIC_TALK_REPEAT_NOTE_TAG),
        )
    }
    OutlinedTextField(
        value = draft.title,
        onValueChange = { onChange(draft.copy(title = it)) },
        label = { Text("Title (optional)") },
        modifier = Modifier.fillMaxWidth(),
    )
    OutlinedTextField(
        value = draft.songNumber,
        onValueChange = { onChange(draft.copy(songNumber = it.take(4))) },
        label = { Text("Song (optional)") },
        singleLine = true,
        keyboardOptions = KeyboardOptions(keyboardType = KeyboardType.Number),
        modifier = Modifier.fillMaxWidth(),
    )
}

@Composable
private fun VisitingSpeakerFields(draft: PublicTalkDetailsDraft, onChange: (PublicTalkDetailsDraft) -> Unit) {
    OutlinedTextField(
        value = draft.speakerName,
        onValueChange = { onChange(draft.copy(speakerName = it)) },
        label = { Text("Visiting speaker") },
        singleLine = true,
        modifier = Modifier.fillMaxWidth(),
    )
    OutlinedTextField(
        value = draft.speakerCongregation,
        onValueChange = { onChange(draft.copy(speakerCongregation = it)) },
        label = { Text("Congregation") },
        singleLine = true,
        modifier = Modifier.fillMaxWidth(),
    )
}

@Composable
private fun SpeakerNeedsToggles(draft: PublicTalkDetailsDraft, saving: Boolean, onChange: (PublicTalkDetailsDraft) -> Unit) {
    ToggleRow(
        title = "Brings media",
        explanation = null,
        checked = draft.hasMedia,
        enabled = !saving,
        onCheckedChange = { onChange(draft.copy(hasMedia = it)) },
        contentPadding = PaddingValues(vertical = Dimens.spaceXs),
    )
    ToggleRow(
        title = "Stays for hospitality",
        explanation = null,
        checked = draft.speakerStays,
        enabled = !saving,
        onCheckedChange = { onChange(draft.copy(speakerStays = it)) },
        contentPadding = PaddingValues(vertical = Dimens.spaceXs),
    )
}

/**
 * "Hospitality from": a box for each active group, for a visiting speaker, when WordPress
 * offers the choices (since plugin 0.1.192). None ticked lets anyone offer.
 */
@Composable
private fun HospitalityGroupChoices(
    draft: PublicTalkDetailsDraft,
    choices: List<HospitalityGroup>?,
    saving: Boolean,
    onChange: (PublicTalkDetailsDraft) -> Unit,
) {
    val ticked = draft.hospitalityGroupIds ?: return
    if (!draft.visiting || choices.isNullOrEmpty()) return
    Column(
        modifier = Modifier.testTag(PUBLIC_TALK_HOSPITALITY_GROUPS_TAG),
        verticalArrangement = Arrangement.spacedBy(Dimens.spaceXs),
    ) {
        Text("Hospitality from", style = MaterialTheme.typography.titleSmall, modifier = Modifier.semantics { heading() })
        Text(
            HOSPITALITY_GROUPS_EXPLANATION,
            style = MaterialTheme.typography.bodyMedium,
            color = MaterialTheme.colorScheme.onSurfaceVariant,
        )
        choices.forEach { group ->
            CheckboxRow(
                title = group.label,
                checked = group.id in ticked,
                enabled = !saving,
                onCheckedChange = { checked ->
                    onChange(draft.copy(hospitalityGroupIds = (if (checked) ticked + group.id else ticked - group.id).distinct().sorted()))
                },
                modifier = Modifier.testTag(hospitalityGroupChoiceTag(group.id)),
                contentPadding = PaddingValues(vertical = Dimens.spaceXs),
            )
        }
    }
}

/** The empty details of a new talk. */
internal val NEW_PUBLIC_TALK_DRAFT = PublicTalkDetailsDraft("", "", "", false, "", "", false, false)

/** Keeps what was typed into Add public talk when the phone turns or Android recreates the screen. */
internal val PublicTalkDetailsDraftSaver = listSaver<PublicTalkDetailsDraft, Any>(
    save = {
        listOf(
            it.talkNumber, it.title, it.songNumber, it.visiting, it.speakerName, it.speakerCongregation, it.hasMedia, it.speakerStays,
            // A Bundle holds an ArrayList of Integer; "none offered" is saved as no list at all.
            it.hospitalityGroupIds?.let { ids -> ArrayList<Int>(ids) } ?: false,
            it.hospitalityHostId ?: false,
        )
    },
    restore = {
        PublicTalkDetailsDraft(
            talkNumber = it[0] as String,
            title = it[1] as String,
            songNumber = it[2] as String,
            visiting = it[3] as Boolean,
            speakerName = it[4] as String,
            speakerCongregation = it[5] as String,
            hasMedia = it[6] as Boolean,
            speakerStays = it[7] as Boolean,
            hospitalityGroupIds = (it.getOrNull(8) as? List<*>)?.filterIsInstance<Int>(),
            hospitalityHostId = it.getOrNull(9) as? String,
        )
    },
)

/** "Which Sunday?", in the congregation's own weekend meeting day. */
internal fun publicTalkDateQuestion(dates: List<LocalDate>): String {
    val day = dates.map { it.dayOfWeek }.distinct().singleOrNull() ?: return "Which date?"
    return "Which ${day.getDisplayName(TextStyle.FULL, Locale.getDefault())}?"
}

/**
 * Add a public talk from an administrator phone, in two steps. First the date:
 * a list of the weekend meetings that have no talk yet. Then the talk, with
 * that date at the top and "Change date" to pick another: the number, title and
 * song if known, its speaker (a local brother free that date, or a visiting
 * speaker entered by hand), and the chairman and reader if already known. A
 * brother on that Sunday's support roster may be chosen; he is marked so the
 * support roster can be changed.
 *
 * What was typed is kept while the date changes. A tap just outside the dialog
 * never closes it once a date is chosen; Back from "Change date" returns to the
 * talk.
 */
@Composable
internal fun PublicTalkCreateDialog(
    dates: List<LocalDate>,
    people: PublicTalkPeopleChoices?,
    saving: Boolean,
    error: String?,
    onDateChosen: (date: String, retry: Boolean) -> Unit,
    onSave: (PublicTalkCreateRequest) -> Unit,
    onDismiss: () -> Unit,
    /** The groups a visiting talk's hospitality can be limited to; null from a plugin older than 0.1.192. */
    hospitalityGroupChoices: List<HospitalityGroup>? = null,
    /** Outlines catalogue from the talk programme, when loaded. */
    outlines: List<TalkOutline> = emptyList(),
    /** Visiting speaker directory from the talk programme, when loaded. */
    visitingSpeakers: List<VisitingProgrammeSpeaker> = emptyList(),
    /** Local speakers and their prepared outlines from the talk programme, when loaded. */
    programmeSpeakers: List<ProgrammeSpeaker> = emptyList(),
    /** True while the talk programme catalogue is still loading. */
    programmeLoading: Boolean = false,
    /** True when it could not be loaded and there is no earlier copy. */
    programmeFailed: Boolean = false,
    /** An outline used here again within this many weeks gets a note. */
    repeatWeeks: Int = DEFAULT_OUTLINE_REPEAT_WEEKS,
    /** The visiting speaker's talk it opens with, past the choice of a date; the caller keys the dialog by it. */
    start: PublicTalkStart? = null,
) {
    var draft by rememberSaveable(stateSaver = PublicTalkDetailsDraftSaver) {
        mutableStateOf(
            NEW_PUBLIC_TALK_DRAFT.copy(
                title = start?.title.orEmpty(),
                visiting = start != null,
                speakerName = start?.speakerName.orEmpty(),
                hospitalityGroupIds = offeredHospitalityGroups(null, hospitalityGroupChoices),
            ),
        )
    }
    // Null until a date is chosen: the first step lists the dates.
    var date by rememberSaveable { mutableStateOf(start?.date) }
    var changingDate by rememberSaveable { mutableStateOf(false) }
    var speakerId by rememberSaveable { mutableStateOf<String?>(null) }
    var chairmanId by rememberSaveable { mutableStateOf<String?>(null) }
    var readerId by rememberSaveable { mutableStateOf<String?>(null) }
    var problem by rememberSaveable { mutableStateOf<String?>(null) }
    // Counts the tries that failed, so the same problem comes back into view on each.
    var failedTries by remember { mutableIntStateOf(0) }
    var pickingOutline by rememberSaveable { mutableStateOf(false) }
    var pickingVisiting by rememberSaveable { mutableStateOf(false) }
    var pickingHost by rememberSaveable { mutableStateOf(false) }
    LaunchedEffect(date) { date?.let { onDateChosen(it, false) } }
    val chosenDate = date
    val choosingDate = chosenDate == null || changingDate
    // Who is free depends on the date: a brother chosen for another date may not be.
    val offered = people?.takeIf { it.date == chosenDate && !it.loading && it.error == null }?.people
    fun String?.offeredIn(list: (PublicTalkPeople) -> List<Candidate>): String? =
        this?.takeIf { id -> offered?.let(list)?.any { it.id == id && it.blockedReason == null } == true }
    val chosenSpeaker = speakerId.offeredIn { it.speakers }
    val chosenChairman = chairmanId.offeredIn { it.chairmen }
    val chosenReader = readerId.offeredIn { it.readers }
    val chosenHost = draft.hostOffered(offered?.hospitalityHosts)
    val datedOutlines = remember(outlines, programmeFailed) { outlines.datedAsRead(programmeFailed) }
    val activeOutlines = remember(datedOutlines) { datedOutlines.filter(TalkOutline::active) }
    val activeVisiting = remember(visitingSpeakers) { visitingSpeakers.filter(VisitingProgrammeSpeaker::active) }
    val preparedOutlineIds = remember(draft.visiting, chosenSpeaker, draft.speakerName, draft.speakerCongregation, visitingSpeakers, programmeSpeakers) {
        preparedOutlineIdsFor(
            visiting = draft.visiting,
            localSpeakerId = chosenSpeaker,
            visitingName = draft.speakerName,
            visitingCongregation = draft.speakerCongregation,
            visitingSpeakers = visitingSpeakers,
            programmeSpeakers = programmeSpeakers,
        )
    }
    FormAlertDialog(
        onDismissRequest = {
            when {
                saving -> Unit
                // Back from "Change date" returns to the talk as it was.
                chosenDate != null && changingDate -> changingDate = false
                else -> onDismiss()
            }
        },
        modifier = Modifier.testTag(PUBLIC_TALK_CREATE_DIALOG_TAG),
        dismissOnClickOutside = chosenDate == null,
        title = { Text("Add public talk") },
        text = {
            if (choosingDate) {
                PublicTalkDateStep(dates = dates, chosen = chosenDate, enabled = !saving) { option ->
                    problem = null
                    date = option
                    changingDate = false
                }
            } else {
                ScrollingDialogBody(problem = problem ?: error, tries = failedTries) {
                    // The date on its own line, so large text never squeezes it beside the button.
                    Column(modifier = Modifier.fillMaxWidth()) {
                        Text(
                            friendlyDate(chosenDate),
                            style = MaterialTheme.typography.titleMedium,
                            modifier = Modifier
                                .semantics { heading() }
                                .testTag(PUBLIC_TALK_CHOSEN_DATE_TAG),
                        )
                        TextButton(
                            enabled = !saving,
                            onClick = { changingDate = true },
                            modifier = Modifier
                                .align(Alignment.End)
                                .heightIn(min = Dimens.minTouchTarget)
                                .testTag(PUBLIC_TALK_CHANGE_DATE_TAG),
                        ) { Text("Change date") }
                    }
                    SectionHeading("Talk")
                    OutlineCatalogueButton(activeOutlines, programmeLoading, programmeFailed, enabled = !saving) { pickingOutline = true }
                    TalkNumberTitleSongFields(draft, datedOutlines, chosenDate, repeatWeeks, talkId = null) { draft = it }
                    SectionHeading("Speaker")
                    ToggleRow(
                        title = "Visiting speaker",
                        explanation = if (draft.visiting) null else "Off: choose a local speaker below.",
                        checked = draft.visiting,
                        enabled = !saving,
                        onCheckedChange = { draft = draft.copy(visiting = it) },
                        contentPadding = PaddingValues(vertical = Dimens.spaceXs),
                    )
                    if (draft.visiting) {
                        if (activeVisiting.isNotEmpty()) {
                            OutlinedButton(
                                onClick = { pickingVisiting = true },
                                enabled = !saving,
                                modifier = Modifier
                                    .fillMaxWidth()
                                    .heightIn(min = Dimens.minTouchTarget)
                                    .testTag(PUBLIC_TALK_PICK_VISITING_TAG),
                            ) { Text("Choose from visiting speakers") }
                        }
                        VisitingSpeakerFields(draft) { draft = it }
                    }
                    if (offered == null) {
                        PeopleLoadingOrFailed(people?.takeIf { it.date == chosenDate }, enabled = !saving) {
                            onDateChosen(chosenDate, true)
                        }
                    } else {
                        RecentDutyHelp(offered.speakers + offered.chairmen + offered.readers)
                        if (!draft.visiting) {
                            TalkPersonChoices(
                                candidates = offered.speakers,
                                chosen = chosenSpeaker,
                                optional = false,
                                nobodyFree = "No local elder or ministerial servant is free on this date. Choose another date, or a visiting speaker.",
                                enabled = !saving,
                                onChoose = { speakerId = it },
                            )
                        }
                    }
                    SpeakerNeedsToggles(draft, saving) { draft = it }
                    val hostChoices = offered?.hospitalityHosts.orEmpty()
                    if (draft.visiting && hostChoices.isNotEmpty()) {
                        val currentHostLabel = hostChoices.firstOrNull { it.id == chosenHost }?.displayName
                        HospitalityHostRow(
                            hostLabel = currentHostLabel,
                            hasHost = chosenHost != null,
                            enabled = !saving,
                            onPick = { pickingHost = true },
                            onClear = { draft = draft.copy(hospitalityHostId = null) },
                        )
                    }
                    HospitalityGroupChoices(draft, hospitalityGroupChoices, saving) { draft = it }
                    if (offered != null) {
                        SectionHeading("Chairman")
                        TalkPersonChoices(
                            candidates = offered.chairmen,
                            chosen = chosenChairman,
                            optional = true,
                            nobodyFree = "No approved chairman is free on this date. Choose one later in the schedule.",
                            enabled = !saving,
                            onChoose = { chairmanId = it },
                        )
                        SectionHeading("Watchtower reader")
                        TalkPersonChoices(
                            candidates = offered.readers,
                            chosen = chosenReader,
                            optional = true,
                            nobodyFree = "No approved reader is free on this date. Choose one later in the schedule.",
                            enabled = !saving,
                            onChoose = { readerId = it },
                        )
                    }
                }
            }
        },
        confirmButton = {
            if (!choosingDate) {
                TextButton(
                    enabled = !saving,
                    onClick = {
                        val chosen = runCatching { LocalDate.parse(chosenDate) }.getOrNull() ?: return@TextButton
                        draft.toCreateRequest(
                            chosen,
                            chosenSpeaker,
                            chosenChairman,
                            chosenReader,
                            hospitalityGroupChoices,
                            offered?.hospitalityHosts,
                        ).fold(
                            onSuccess = { request ->
                                problem = null
                                onSave(request)
                            },
                            onFailure = {
                                problem = it.message
                                failedTries += 1
                            },
                        )
                    },
                ) { Text(if (saving) "Adding…" else "Add talk") }
            }
        },
        dismissButton = {
            if (chosenDate != null && changingDate) {
                TextButton(enabled = !saving, onClick = { changingDate = false }) { Text("Back") }
            } else {
                TextButton(enabled = !saving, onClick = onDismiss) { Text("Cancel") }
            }
        },
    )
    if (pickingOutline) {
        TalkOutlinePickerDialog(
            outlines = activeOutlines,
            preparedIds = preparedOutlineIds,
            currentNumber = draft.talkNumber.trim().toIntOrNull(),
            date = chosenDate.orEmpty(),
            repeatWeeks = repeatWeeks,
            talkId = null,
            onPick = { outline ->
                draft = draft.copy(talkNumber = outline.number.toString(), title = outline.title)
                pickingOutline = false
            },
            onDismiss = { pickingOutline = false },
        )
    }
    if (pickingVisiting) {
        VisitingSpeakerPickerDialog(
            speakers = activeVisiting,
            currentName = draft.speakerName,
            currentCongregation = draft.speakerCongregation,
            onPick = { speaker ->
                draft = draft.copy(
                    visiting = true,
                    speakerName = speaker.name,
                    speakerCongregation = speaker.congregation,
                )
                pickingVisiting = false
            },
            onDismiss = { pickingVisiting = false },
        )
    }
    if (pickingHost) {
        HospitalityHostPickerDialog(
            hosts = offered?.hospitalityHosts.orEmpty(),
            currentHostId = chosenHost,
            onPick = { hostId ->
                draft = draft.copy(hospitalityHostId = hostId)
                pickingHost = false
            },
            onDismiss = { pickingHost = false },
        )
    }
}

/**
 * Focused dialog for choosing the chairman and Watchtower reader for a Circuit Overseer visit
 * weekend without exposing unrelated talk, outline, speaker, media, or hospitality fields.
 */
@Composable
internal fun VisitPeopleDialog(
    start: VisitPeopleStart,
    people: PublicTalkPeopleChoices?,
    saving: Boolean,
    error: String?,
    onLoadPeople: (date: String, retry: Boolean) -> Unit,
    onSave: (PublicTalkCreateRequest) -> Unit,
    onDismiss: () -> Unit,
) {
    var chairmanId by rememberSaveable { mutableStateOf<String?>(null) }
    var readerId by rememberSaveable { mutableStateOf<String?>(null) }
    var problem by rememberSaveable { mutableStateOf<String?>(null) }
    var failedTries by remember { mutableIntStateOf(0) }
    LaunchedEffect(start.date) { onLoadPeople(start.date, false) }
    val offered = people?.takeIf { it.date == start.date && !it.loading && it.error == null }?.people
    fun String?.offeredIn(list: (PublicTalkPeople) -> List<Candidate>): String? =
        this?.takeIf { id -> offered?.let(list)?.any { it.id == id && it.blockedReason == null } == true }
    val chosenChairman = chairmanId.offeredIn { it.chairmen }
    val chosenReader = readerId.offeredIn { it.readers }
    val speakerSummary = start.overseerName
        ?.trim()
        ?.takeIf { it.isNotEmpty() && !it.equals("Circuit overseer", ignoreCase = true) }
        ?.let { "$it (Circuit overseer)" }
        ?: "Circuit overseer"
    val watchtowerSummary = buildString {
        append("Watchtower study: ${start.watchtowerMinutes} minutes")
        start.conductorName?.trim()?.takeIf { it.isNotEmpty() }?.let { append(" · Conductor: $it") }
    }
    FormAlertDialog(
        onDismissRequest = { if (!saving) onDismiss() },
        modifier = Modifier.testTag(VISIT_PEOPLE_DIALOG_TAG),
        dismissOnClickOutside = false,
        title = { Text(CHOOSE_VISIT_PEOPLE_TEXT) },
        text = {
            ScrollingDialogBody(problem = problem ?: error, tries = failedTries) {
                Surface(
                    shape = MaterialTheme.shapes.medium,
                    color = MaterialTheme.colorScheme.secondaryContainer.copy(alpha = 0.45f),
                    modifier = Modifier.fillMaxWidth(),
                ) {
                    Column(
                        modifier = Modifier.padding(Dimens.spaceMd),
                        verticalArrangement = Arrangement.spacedBy(Dimens.spaceXs),
                    ) {
                        Text(
                            friendlyDate(start.date),
                            style = MaterialTheme.typography.titleMedium,
                            modifier = Modifier.semantics { heading() },
                        )
                        Text(
                            "Public talk: ${start.fullTitle.ifBlank { TITLE_TO_BE_ANNOUNCED }}",
                            style = MaterialTheme.typography.bodyMedium,
                            color = MaterialTheme.colorScheme.onSurface,
                        )
                        Text(
                            "Speaker: $speakerSummary",
                            style = MaterialTheme.typography.bodyMedium,
                            color = MaterialTheme.colorScheme.onSurfaceVariant,
                        )
                        Text(
                            watchtowerSummary,
                            style = MaterialTheme.typography.bodyMedium,
                            color = MaterialTheme.colorScheme.onSurfaceVariant,
                        )
                    }
                }
                if (offered == null) {
                    PeopleLoadingOrFailed(people?.takeIf { it.date == start.date }, enabled = !saving) {
                        onLoadPeople(start.date, true)
                    }
                } else {
                    RecentDutyHelp(offered.chairmen + offered.readers)
                    SectionHeading("Chairman (optional)")
                    TalkPersonChoices(
                        candidates = offered.chairmen,
                        chosen = chosenChairman,
                        optional = true,
                        nobodyFree = "No approved chairman is free on this date. Choose one later in the schedule.",
                        enabled = !saving,
                        onChoose = { chairmanId = it },
                    )
                    if ((offered.chairmen + offered.readers).any { it.blockedReason != null }) {
                        Text(
                            "The conductor cannot also be the weekend chairman or the Watchtower reader that day.",
                            style = MaterialTheme.typography.bodySmall,
                            color = MaterialTheme.colorScheme.onSurfaceVariant,
                        )
                    }
                    SectionHeading("Watchtower reader (optional)")
                    TalkPersonChoices(
                        candidates = offered.readers,
                        chosen = chosenReader,
                        optional = true,
                        nobodyFree = "No approved reader is free on this date. Choose one later in the schedule.",
                        enabled = !saving,
                        onChoose = { readerId = it },
                    )
                }
            }
        },
        confirmButton = {
            TextButton(
                enabled = !saving && offered != null,
                onClick = {
                    buildVisitTalkCreateRequest(start, chosenChairman, chosenReader).fold(
                        onSuccess = { request ->
                            problem = null
                            onSave(request)
                        },
                        onFailure = {
                            problem = it.message
                            failedTries += 1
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
private fun HospitalityHostRow(
    hostLabel: String?,
    hasHost: Boolean,
    enabled: Boolean,
    onPick: () -> Unit,
    onClear: () -> Unit,
    /** False while there is nobody to choose from yet. */
    canPick: Boolean = true,
) {
    Column(
        modifier = Modifier
            .fillMaxWidth()
            .testTag(PUBLIC_TALK_HOSPITALITY_HOST_TAG),
        verticalArrangement = Arrangement.spacedBy(Dimens.spaceXs),
    ) {
        Text("Hospitality host", style = MaterialTheme.typography.titleSmall, modifier = Modifier.semantics { heading() })
        Text(
            hostLabel?.takeIf(String::isNotBlank) ?: if (hasHost) "Assigned" else "Unassigned",
            style = MaterialTheme.typography.bodyMedium,
            color = MaterialTheme.colorScheme.onSurfaceVariant,
        )
        FlowRow(
            modifier = Modifier.fillMaxWidth(),
            horizontalArrangement = Arrangement.spacedBy(Dimens.spaceXs),
            verticalArrangement = Arrangement.spacedBy(Dimens.spaceXs),
        ) {
            OutlinedButton(
                onClick = onPick,
                enabled = enabled && canPick,
                modifier = Modifier
                    .heightIn(min = Dimens.minTouchTarget)
                    .testTag(PUBLIC_TALK_PICK_HOSPITALITY_HOST_TAG),
            ) { Text(if (hasHost) "Change host" else "Assign host") }
            if (hasHost) {
                TextButton(
                    onClick = onClear,
                    enabled = enabled,
                    modifier = Modifier.heightIn(min = Dimens.minTouchTarget),
                ) { Text("Clear") }
            }
        }
    }
}

/**
 * One of a talk's pickers: a search field, how many of the names or outlines it leaves, and the [rows].
 * [listTag] and [countTag] are for the tests.
 */
@Composable
private fun TalkPickerDialog(
    title: String,
    searchLabel: String,
    query: String,
    onQueryChange: (String) -> Unit,
    countLabel: String,
    countTag: String,
    listTag: String,
    onDismiss: () -> Unit,
    rows: LazyListScope.() -> Unit,
) {
    val low = inLowWindow()
    FormAlertDialog(
        onDismissRequest = onDismiss,
        title = { Text(title) },
        text = { TalkPickerBody(searchLabel, query, onQueryChange, countLabel, countTag, listTag, low, rows) },
        confirmButton = {},
        dismissButton = { TextButton(onClick = onDismiss) { Text("Close") } },
    )
}

/**
 * The search field and the count stay above the [rows], which scroll. In a [low] window (a phone on its
 * side) they would leave the rows no height at all, so there they scroll with them.
 */
@Composable
internal fun TalkPickerBody(
    searchLabel: String,
    query: String,
    onQueryChange: (String) -> Unit,
    countLabel: String,
    countTag: String,
    listTag: String,
    low: Boolean,
    rows: LazyListScope.() -> Unit,
) {
    val search: @Composable () -> Unit = {
        Column(verticalArrangement = Arrangement.spacedBy(Dimens.spaceSm)) {
            OutlinedTextField(
                value = query,
                onValueChange = onQueryChange,
                label = { Text(searchLabel) },
                singleLine = true,
                modifier = Modifier.fillMaxWidth(),
            )
            Text(
                countLabel,
                style = MaterialTheme.typography.bodySmall,
                color = MaterialTheme.colorScheme.onSurfaceVariant,
                modifier = Modifier
                    .align(Alignment.End)
                    .testTag(countTag),
            )
            HorizontalDivider(color = MaterialTheme.colorScheme.outlineVariant)
        }
    }
    Column(verticalArrangement = Arrangement.spacedBy(Dimens.spaceSm)) {
        if (!low) search()
        LazyColumn(
            modifier = Modifier
                .fillMaxWidth()
                .weight(1f, fill = false)
                .then(if (low) Modifier else Modifier.heightIn(max = 360.dp))
                .testTag(listTag),
        ) {
            if (low) item(key = "picker-search") { search() }
            rows()
        }
    }
}

/** What a picker says where nothing matches the search. */
private fun LazyListScope.noPickerMatches(message: String) {
    item(key = "picker-empty") {
        Text(
            message,
            style = MaterialTheme.typography.bodyMedium,
            modifier = Modifier.padding(vertical = Dimens.spaceSm),
        )
    }
}

@Composable
private fun HospitalityHostPickerDialog(
    hosts: List<Candidate>,
    currentHostId: String?,
    onPick: (String?) -> Unit,
    onDismiss: () -> Unit,
) {
    var query by rememberSaveable { mutableStateOf("") }
    val filtered = remember(hosts, query) { filterHospitalityHosts(hosts, query) }
    val countLabel = pickerResultCountLabel(filtered.size, hosts.size, "publisher", "publishers", query)
    TalkPickerDialog(
        title = "Choose hospitality host",
        searchLabel = "Search publishers",
        query = query,
        onQueryChange = { query = it },
        countLabel = countLabel,
        countTag = PUBLIC_TALK_HOST_PICKER_COUNT_TAG,
        listTag = PUBLIC_TALK_HOST_PICKER_LIST_TAG,
        onDismiss = onDismiss,
    ) {
        // The names are in the order of these dates.
        item(key = "recent-duty-help") { RecentDutyHelp(hosts) }
        item(key = "unassigned") {
            SelectableChoiceRow(
                title = "Unassigned",
                explanation = "Leave hospitality open for volunteers",
                selected = currentHostId == null,
                enabled = true,
                onSelect = { onPick(null) },
            )
        }
        if (filtered.isEmpty()) noPickerMatches("No publishers match.")
        items(filtered, key = { it.id }) { host ->
            SelectableChoiceRow(
                title = host.displayName,
                explanation = hospitalityHostNote(host, isCurrent = host.id == currentHostId),
                selected = host.id == currentHostId,
                enabled = true,
                onSelect = { onPick(host.id) },
            )
        }
    }
}

/**
 * Matches the currently selected local or visiting speaker to their prepared outlines in
 * the talk programme, so the outline picker surfaces their prepared talks at the top.
 */
internal fun preparedOutlineIdsFor(
    visiting: Boolean,
    localSpeakerId: String?,
    visitingName: String,
    visitingCongregation: String,
    visitingSpeakers: List<VisitingProgrammeSpeaker>,
    programmeSpeakers: List<ProgrammeSpeaker>,
): Set<String> {
    if (!visiting) {
        val id = localSpeakerId?.takeIf(String::isNotBlank) ?: return emptySet()
        return programmeSpeakers.firstOrNull { it.id == id }?.outlineIds.orEmpty().toSet()
    }
    val cleanName = visitingName.trim()
    val cleanCong = visitingCongregation.trim()
    if (cleanName.isEmpty()) return emptySet()
    val matched = visitingSpeakers.firstOrNull {
        it.name.equals(cleanName, ignoreCase = true) &&
            (cleanCong.isEmpty() || it.congregation.equals(cleanCong, ignoreCase = true))
    }
    return matched?.outlineIds.orEmpty().toSet()
}

@Composable
private fun TalkOutlinePickerDialog(
    outlines: List<TalkOutline>,
    preparedIds: Set<String>,
    currentNumber: Int?,
    date: String,
    repeatWeeks: Int,
    /** The talk being edited, which does not count as a use of its outline. */
    talkId: String?,
    onPick: (TalkOutline) -> Unit,
    onDismiss: () -> Unit,
) {
    var query by rememberSaveable { mutableStateOf("") }
    val filtered = remember(outlines, preparedIds, query) {
        prioritizedOutlines(outlines, preparedIds, query)
    }
    val countLabel = pickerResultCountLabel(filtered.size, outlines.size, "outline", "outlines", query)
    TalkPickerDialog(
        title = "Choose outline",
        searchLabel = "Search by number or title",
        query = query,
        onQueryChange = { query = it },
        countLabel = countLabel,
        countTag = PUBLIC_TALK_OUTLINE_PICKER_COUNT_TAG,
        listTag = PUBLIC_TALK_OUTLINE_PICKER_LIST_TAG,
        onDismiss = onDismiss,
    ) {
        if (filtered.isEmpty()) noPickerMatches("No outlines match.")
        items(filtered, key = { it.id }) { outline ->
            SelectableChoiceRow(
                title = "No. ${outline.number} · ${outline.title}",
                explanation = if (outline.id in preparedIds) "Prepared by selected speaker" else null,
                note = outlineHistoryText(outline, talkId),
                noteBadge = outlineRepeatBadgeText(outline, date, repeatWeeks, talkId),
                selected = outline.number == currentNumber,
                enabled = true,
                onSelect = { onPick(outline) },
            )
        }
    }
}

@Composable
private fun VisitingSpeakerPickerDialog(
    speakers: List<VisitingProgrammeSpeaker>,
    currentName: String,
    currentCongregation: String,
    onPick: (VisitingProgrammeSpeaker) -> Unit,
    onDismiss: () -> Unit,
) {
    var query by rememberSaveable { mutableStateOf("") }
    val filtered = remember(speakers, query) { filterVisitingSpeakers(speakers, query) }
    val countLabel = pickerResultCountLabel(filtered.size, speakers.size, "visiting speaker", "visiting speakers", query)
    TalkPickerDialog(
        title = "Choose visiting speaker",
        searchLabel = "Search by name or congregation",
        query = query,
        onQueryChange = { query = it },
        countLabel = countLabel,
        countTag = PUBLIC_TALK_VISITING_PICKER_COUNT_TAG,
        listTag = PUBLIC_TALK_VISITING_PICKER_LIST_TAG,
        onDismiss = onDismiss,
    ) {
        if (filtered.isEmpty()) noPickerMatches("No visiting speakers match.")
        items(filtered, key = { it.id }) { speaker ->
            val outlinesNote = when (speaker.outlineIds.size) {
                0 -> null
                1 -> "1 prepared outline"
                else -> "${speaker.outlineIds.size} prepared outlines"
            }
            val detail = listOfNotNull(speaker.congregation.takeIf(String::isNotBlank), outlinesNote).joinToString(" · ")
            val selected = speaker.name.equals(currentName.trim(), ignoreCase = true) &&
                speaker.congregation.equals(currentCongregation.trim(), ignoreCase = true)
            SelectableChoiceRow(
                title = speaker.name,
                explanation = detail.ifBlank { null },
                selected = selected,
                enabled = true,
                onSelect = { onPick(speaker) },
            )
        }
    }
}

/**
 * The first step: the weekend meetings that have no talk yet, soonest first.
 * Tapping one goes on to the talk; the date already chosen, if any, is marked.
 */
@Composable
private fun PublicTalkDateStep(dates: List<LocalDate>, chosen: String?, enabled: Boolean, onChoose: (String) -> Unit) {
    Column(
        modifier = Modifier
            .verticalScroll(rememberScrollState())
            .testTag(PUBLIC_TALK_DATE_STEP_TAG),
    ) {
        Text(
            publicTalkDateQuestion(dates),
            style = MaterialTheme.typography.titleMedium,
            modifier = Modifier
                .padding(bottom = Dimens.spaceXs)
                .semantics { heading() },
        )
        if (dates.isEmpty()) {
            Text(
                "Every weekend in the next 3 months already has a talk. Add later talks in WordPress.",
                style = MaterialTheme.typography.bodyMedium,
            )
        }
        dates.forEach { option ->
            val value = option.toString()
            val current = value == chosen
            Row(
                modifier = Modifier
                    .fillMaxWidth()
                    .heightIn(min = Dimens.minTouchTarget)
                    .clickable(
                        enabled = enabled,
                        role = Role.Button,
                        onClickLabel = "Choose this date",
                        onClick = { onChoose(value) },
                    )
                    .padding(vertical = Dimens.spaceSm),
                verticalAlignment = Alignment.CenterVertically,
                horizontalArrangement = Arrangement.spacedBy(Dimens.spaceSm),
            ) {
                Text(
                    friendlyDate(value),
                    style = MaterialTheme.typography.titleMedium,
                    modifier = Modifier.weight(1f),
                )
                if (current) {
                    Icon(
                        imageVector = AppIcons.CheckCircle,
                        contentDescription = "Chosen",
                        tint = MaterialTheme.colorScheme.primary,
                    )
                } else {
                    Icon(imageVector = AppIcons.ChevronRight, contentDescription = null)
                }
            }
            HorizontalDivider()
        }
    }
}

/** Who is free on the chosen date is still loading, or why it did not load. */
@Composable
private fun PeopleLoadingOrFailed(people: PublicTalkPeopleChoices?, enabled: Boolean, onRetry: () -> Unit) {
    val failure = people?.error
    if (failure == null) {
        Text("Loading who is free on this date…", style = MaterialTheme.typography.bodyMedium)
        return
    }
    Text(failure, style = MaterialTheme.typography.bodyMedium, color = MaterialTheme.colorScheme.error)
    TextButton(onClick = onRetry, enabled = enabled, modifier = Modifier.testTag(PUBLIC_TALK_SPEAKERS_RETRY_TAG)) {
        Text("Try again")
    }
}

/** What to note under a brother's name: what he does that day, last week's assignment, and his weekend duties. */
internal fun talkCandidateNote(candidate: Candidate): String? =
    (
        listOfNotNull(
            candidate.blockedReason,
            candidate.dutyNote,
            ON_SUPPORT_ROSTER_NOTE.takeIf { candidate.onSupportRoster },
            "Had an assignment last week".takeIf { candidate.workedPreviousWeek },
        ) + recentDutyLines(candidate)
        ).joinToString(". ").ifEmpty { null }

/** The weekend duties under a host's name. Whoever hosts now is not compared with the others. */
internal fun hospitalityHostNote(host: Candidate, isCurrent: Boolean): String? =
    if (isCurrent) null else recentDutyLines(host).joinToString(". ").ifEmpty { null }

/** What the dates under the names count, once above the lists. */
@Composable
private fun RecentDutyHelp(candidates: List<Candidate>) {
    recentDutyHelp(candidates)?.let {
        Text(it, style = MaterialTheme.typography.bodySmall, color = MaterialTheme.colorScheme.onSurfaceVariant)
    }
}

/** One duty's choices; an optional duty may be left for the schedule. */
@Composable
private fun TalkPersonChoices(
    candidates: List<Candidate>,
    chosen: String?,
    optional: Boolean,
    nobodyFree: String,
    enabled: Boolean,
    onChoose: (String?) -> Unit,
) {
    if (candidates.isEmpty()) {
        Text(nobodyFree, style = MaterialTheme.typography.bodyMedium)
        return
    }
    Column(modifier = Modifier.selectableGroup()) {
        if (optional) {
            SelectableChoiceRow(
                title = "Not chosen yet",
                explanation = "Choose later in the schedule",
                selected = chosen == null,
                enabled = enabled,
                onSelect = { onChoose(null) },
            )
        }
        candidates.forEach { candidate ->
            SelectableChoiceRow(
                title = candidate.displayName,
                explanation = talkCandidateNote(candidate),
                selected = chosen == candidate.id,
                // Nobody is both the Watchtower conductor and the chairman or the reader.
                enabled = enabled && candidate.blockedReason == null,
                onSelect = { onChoose(candidate.id) },
            )
        }
    }
}

/**
 * A dialog's fields in a scrolling column, with any problem pinned above
 * them. A message under a long list of fields was out of sight, so a tap on
 * the confirm button seemed to do nothing. [tries] counts the confirms that
 * failed, so the same problem is brought into view again on each.
 *
 * With a [title] everything scrolls together, the title too. A long question
 * on a phone on its side or with large text left no room for the answers under
 * it, so such a dialog has its title here and none of its own.
 */
@Composable
internal fun ScrollingDialogBody(
    problem: String?,
    problemTitle: String = "Not saved",
    tries: Int = 0,
    title: String? = null,
    content: @Composable ColumnScope.() -> Unit,
) {
    Column(
        modifier = if (title == null) Modifier else Modifier.verticalScroll(rememberScrollState()),
        verticalArrangement = Arrangement.spacedBy(Dimens.spaceSm),
    ) {
        title?.let {
            Text(
                it,
                style = MaterialTheme.typography.headlineSmall,
                color = MaterialTheme.colorScheme.onSurface,
                modifier = Modifier.semantics { heading() },
            )
        }
        problem?.let {
            // A dialog that scrolls as a whole (a phone on its side with the keyboard up) can
            // have the panel above what is shown, so the panel brings itself into view: when it
            // appears, and on each try that fails again ([tries]), even with the same problem.
            val inView = remember { BringIntoViewRequester() }
            LaunchedEffect(it, tries) { inView.bringIntoView() }
            InfoPanel(
                title = problemTitle,
                message = it,
                severity = InfoPanelSeverity.Error,
                live = true,
                modifier = Modifier.bringIntoViewRequester(inView).testTag(DIALOG_PROBLEM_TAG),
            )
        }
        Column(
            modifier = if (title == null) {
                Modifier.weight(1f, fill = false).verticalScroll(rememberScrollState())
            } else {
                Modifier
            },
            verticalArrangement = Arrangement.spacedBy(Dimens.spaceSm),
            content = content,
        )
    }
}

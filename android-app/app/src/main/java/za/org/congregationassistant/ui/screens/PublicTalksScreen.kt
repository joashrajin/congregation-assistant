package za.org.congregationassistant.ui.screens

import androidx.activity.compose.BackHandler
import androidx.compose.foundation.clickable
import androidx.compose.foundation.layout.Arrangement
import androidx.compose.foundation.layout.Column
import androidx.compose.foundation.layout.FlowRow
import androidx.compose.foundation.layout.PaddingValues
import androidx.compose.foundation.layout.Spacer
import androidx.compose.foundation.layout.fillMaxSize
import androidx.compose.foundation.layout.fillMaxWidth
import androidx.compose.foundation.layout.heightIn
import androidx.compose.foundation.layout.padding
import androidx.compose.foundation.layout.size
import androidx.compose.foundation.layout.width
import androidx.compose.foundation.lazy.LazyColumn
import androidx.compose.foundation.lazy.items
import androidx.compose.foundation.shape.RoundedCornerShape
import androidx.compose.material3.AlertDialog
import androidx.compose.material3.Button
import androidx.compose.material3.Icon
import androidx.compose.material3.MaterialTheme
import androidx.compose.material3.OutlinedButton
import androidx.compose.material3.Surface
import androidx.compose.material3.Text
import androidx.compose.material3.TextButton
import za.org.congregationassistant.data.WatchtowerConductor
import za.org.congregationassistant.data.WeekendMeeting
import za.org.congregationassistant.ui.components.AppPullToRefreshBox
import androidx.compose.runtime.Composable
import androidx.compose.runtime.LaunchedEffect
import androidx.compose.runtime.SideEffect
import androidx.compose.runtime.getValue
import androidx.compose.runtime.mutableStateOf
import androidx.compose.runtime.remember
import androidx.compose.runtime.saveable.Saver
import androidx.compose.runtime.saveable.rememberSaveable
import androidx.compose.runtime.setValue
import androidx.compose.ui.Alignment
import androidx.compose.ui.Modifier
import androidx.compose.ui.platform.testTag
import androidx.compose.ui.semantics.Role
import androidx.compose.ui.semantics.heading
import androidx.compose.ui.semantics.semantics
import androidx.compose.ui.text.font.FontWeight
import androidx.compose.ui.unit.dp
import java.time.LocalDate
import java.time.YearMonth
import za.org.congregationassistant.data.DraftKind
import za.org.congregationassistant.data.DraftTalkRole
import za.org.congregationassistant.data.HospitalityGroup
import za.org.congregationassistant.data.PublicTalk
import za.org.congregationassistant.data.PublicTalkHospitality
import za.org.congregationassistant.data.Schedule
import za.org.congregationassistant.ui.NOT_PUBLISHED_TEXT
import za.org.congregationassistant.ui.PublicTalkProgrammeUiState
import za.org.congregationassistant.ui.components.AppCard
import za.org.congregationassistant.ui.components.ChoiceSwitcher
import za.org.congregationassistant.ui.components.InfoPanel
import za.org.congregationassistant.ui.components.InfoPanelSeverity
import za.org.congregationassistant.ui.components.InsetPanel
import za.org.congregationassistant.ui.components.LoadErrorPanel
import za.org.congregationassistant.ui.components.StatusBadge
import za.org.congregationassistant.ui.components.StatusKind
import za.org.congregationassistant.ui.theme.AppIcons
import za.org.congregationassistant.ui.theme.Dimens

internal const val PUBLIC_TALKS_PULL_TO_REFRESH_TAG = "public-talks-pull-to-refresh"
internal const val NEXT_PUBLIC_TALK_TAG = "next-public-talk"
internal const val PUBLIC_TALK_HOSPITALITY_TAG = "public-talk-hospitality"
internal const val PUBLIC_TALK_EDIT_TAG = "public-talk-edit"
internal const val PUBLIC_TALK_ADD_TAG = "public-talk-add"
internal const val PUBLIC_TALK_EXPORT_TAG = "public-talk-export"
internal const val HOSPITALITY_SUMMARY_TAG = "public-talk-hospitality-summary"
internal fun hospitalitySummaryRowTag(talkId: String) = "hospitality-summary:$talkId"

/** What a phone that manages public talks shows for a visiting speaker no one has offered to host. */
internal const val NO_HOSPITALITY_OFFER_TEXT = "No hospitality offer yet."

/** What a publisher of a group named for a talk's hospitality is told above the offer. */
internal const val OWN_GROUP_HOSPITALITY_TEXT = "Your group is looking after hospitality for this speaker."

/**
 * Who looks after a speaker's hospitality when only some groups may offer: "Group 2 is
 * looking after hospitality for this speaker.", "Group 1 and Group 2 are …". Groups are
 * named by their WordPress labels, in display order.
 */
internal fun hospitalityGroupsText(groups: List<HospitalityGroup>): String {
    val labels = groups.map(HospitalityGroup::label)
    val named = if (labels.size == 1) labels.single() else "${labels.dropLast(1).joinToString(", ")} and ${labels.last()}"
    return "$named ${if (labels.size == 1) "is" else "are"} looking after hospitality for this speaker."
}

/** Added when a host withdrawing could not offer again. */
internal const val NO_OFFER_AFTER_WITHDRAW_TEXT = "If you withdraw, you can't offer again."

/**
 * What Withdraw my offer asks. A host outside the talk's named groups (who offered before
 * the groups were named) could not offer again, so they are told so before confirming.
 */
internal fun withdrawHospitalityText(hospitality: PublicTalkHospitality, upcoming: Boolean): String =
    if (upcoming && !hospitality.canOffer && hospitality.groups.isNotEmpty()) {
        "${hospitalityGroupsText(hospitality.groups)} $NO_OFFER_AFTER_WITHDRAW_TEXT"
    } else {
        "Someone else will then be able to offer."
    }

/** "Hospitality from Group 1, Group 2", as WordPress's talk list says it; null when anyone may offer. */
internal fun hospitalityFromText(groups: List<HospitalityGroup>): String? =
    groups.takeIf { it.isNotEmpty() }?.joinToString(", ", prefix = "Hospitality from ") { it.label }

/** One visiting speaker still to come, and who offered to host them, if anyone. */
internal data class HospitalityRow(
    val talk: PublicTalk,
    /** Null until someone offers. */
    val host: String?,
)

/**
 * The visiting speakers still to come and who offered to host each, for a phone that
 * manages public talks (WordPress tells only such phones who). Null on any other phone,
 * or when no visiting speaker is coming. WordPress lists "Hosted by" in its talk table.
 */
internal fun hospitalityRows(talks: List<PublicTalk>): List<HospitalityRow>? {
    val visiting = talks.filter { !it.isLocal && it.isHeld() && it.hospitality?.hostShown == true }
    if (visiting.isEmpty()) return null
    return visiting.map { talk ->
        val hospitality = requireNotNull(talk.hospitality)
        HospitalityRow(talk = talk, host = if (hospitality.arranged) hospitality.hostName ?: "Someone" else null)
    }
}

/** "2 of 3 visiting speakers have a host.", "1 of 2 … has a host." */
internal fun hospitalitySummaryLine(rows: List<HospitalityRow>): String {
    val hosted = rows.count { it.host != null }
    return when {
        rows.size == 1 -> if (hosted == 1) "The visiting speaker has a host." else "The visiting speaker has no host yet."
        hosted == rows.size -> "All ${rows.size} visiting speakers have a host."
        hosted == 1 -> "1 of ${rows.size} visiting speakers has a host."
        else -> "$hosted of ${rows.size} visiting speakers have a host."
    }
}

/** The congregation's public talks from [today] on, soonest first, without cancelled ones. */
internal fun upcomingPublicTalks(schedule: Schedule?, today: LocalDate): List<PublicTalk> =
    schedule?.publicTalks.orEmpty()
        .filter { it.status != "cancelled" }
        .mapNotNull { talk -> runCatching { LocalDate.parse(talk.date) }.getOrNull()?.let { talk to it } }
        .filter { (_, date) -> !date.isBefore(today) }
        .sortedBy { (_, date) -> date }
        .map { (talk, _) -> talk }

/** Pre-indexed weekend and talk lookups for the Public talks schedule tab. */
internal data class PublicTalkScheduleIndex(
    val weekendsByDate: Map<String, WeekendMeeting>,
    val visitWeekends: List<WeekendMeeting>,
    val talkDates: Set<String>,
    val heldTalkDates: Set<String>,
    val hospitalityRows: List<HospitalityRow>?,
)

/**
 * Builds date-keyed indexes for [talks] and [weekends], preserving first-match semantics
 * when duplicate weekend dates exist.
 */
internal fun buildPublicTalkScheduleIndex(
    talks: List<PublicTalk>,
    weekends: List<WeekendMeeting>,
): PublicTalkScheduleIndex {
    val weekendsByDate = LinkedHashMap<String, WeekendMeeting>(weekends.size)
    val visitWeekends = mutableListOf<WeekendMeeting>()
    for (weekend in weekends) {
        weekendsByDate.putIfAbsent(weekend.date, weekend)
        if (weekend.circuitVisit != null) {
            visitWeekends.add(weekend)
        }
    }
    val talkDates = HashSet<String>(talks.size)
    val heldTalkDates = HashSet<String>(talks.size)
    val visitAdjustedTalks = ArrayList<PublicTalk>(talks.size)
    for (talk in talks) {
        talkDates.add(talk.date)
        if (talk.isHeld()) {
            heldTalkDates.add(talk.date)
        }
        visitAdjustedTalks.add(talk.asVisitTalk(weekendsByDate[talk.date]?.circuitVisit))
    }
    return PublicTalkScheduleIndex(
        weekendsByDate = weekendsByDate,
        visitWeekends = visitWeekends,
        talkDates = talkDates,
        heldTalkDates = heldTalkDates,
        hospitalityRows = hospitalityRows(visitAdjustedTalks),
    )
}

/** "No. 23 · Who Really Rules the World?", or a placeholder until the title is set, or published. */
internal fun publicTalkTitle(talk: PublicTalk): String {
    if (talk.talkNotPublished) return NOT_PUBLISHED_TEXT
    val title = talk.title.trim().ifBlank { TITLE_TO_BE_ANNOUNCED }
    return talk.talkNumber?.let { "No. $it · $title" } ?: title
}

/**
 * "(visiting from Hollybank)" for a visiting speaker. Only phones that manage
 * public talks receive the congregation; the others see "(visiting)".
 */
internal fun visitingSpeakerNote(talk: PublicTalk): String? {
    if (talk.isLocal) return null
    val congregation = talk.speakerCongregation?.trim().orEmpty()
    return if (congregation.isEmpty()) "(visiting)" else "(visiting from $congregation)"
}

/** "Speaker: John Smith (visiting from Hollybank)", or a placeholder until a speaker is set. */
internal fun publicTalkSpeaker(talk: PublicTalk): String {
    val name = talk.speakerName.trim()
    return when {
        name.isEmpty() && DraftTalkRole.SPEAKER in talk.notPublished -> "Speaker: $NOT_PUBLISHED_TEXT"
        name.isEmpty() -> "Speaker to be announced"
        else -> listOfNotNull("Speaker: $name", visitingSpeakerNote(talk)).joinToString(" ")
    }
}

/**
 * Taking a visiting speaker for coffee or a meal.
 */
@Composable
internal fun PublicTalkHospitalitySection(
    talk: PublicTalk,
    saving: Boolean,
    onSet: ((Boolean) -> Unit)?,
    upcoming: Boolean = true,
) {
    val hospitality = talk.hospitality ?: return
    if (talk.isLocal || talk.status == "cancelled") return
    // Nobody offers to host a speaker they are not told of; who did can still withdraw.
    if (talk.talkNotPublished && !hospitality.mine) return
    // Nobody needs to host the speaker of a talk that is not held on its date.
    val held = talk.isHeld()
    var confirming by remember(talk.id) { mutableStateOf<Boolean?>(null) }
    Column(
        modifier = Modifier.testTag(PUBLIC_TALK_HOSPITALITY_TAG),
        verticalArrangement = Arrangement.spacedBy(Dimens.spaceXs),
    ) {
        when {
            hospitality.mine -> {
                if (held) {
                    StatusBadge(kind = StatusKind.Active, label = "You are providing hospitality. Thank you!")
                }
                onSet?.let {
                    OutlinedButton(
                        onClick = { confirming = false },
                        enabled = !saving,
                        modifier = Modifier.heightIn(min = Dimens.minTouchTarget),
                    ) { Text("Withdraw hospitality") }
                }
            }
            hospitality.arranged -> {
                StatusBadge(
                    kind = StatusKind.Active,
                    label = hospitality.hostName?.let { "Hospitality is arranged: $it." } ?: "Hospitality is arranged.",
                )
                if (DraftTalkRole.HOST in talk.draftRoles) DraftBadge()
            }
            !held -> Unit
            hospitality.hostShown && upcoming && !(hospitality.canOffer && onSet != null) -> {
                StatusBadge(kind = StatusKind.NeedsReview, label = NO_HOSPITALITY_OFFER_TEXT)
                if (hospitality.groups.isNotEmpty()) {
                    Text(hospitalityGroupsText(hospitality.groups), style = MaterialTheme.typography.bodyMedium)
                }
            }
            hospitality.canOffer && onSet != null -> {
                if (hospitality.hostShown) {
                    StatusBadge(kind = StatusKind.NeedsReview, label = NO_HOSPITALITY_OFFER_TEXT)
                }
                if (hospitality.groups.isNotEmpty()) {
                    Text(OWN_GROUP_HOSPITALITY_TEXT, style = MaterialTheme.typography.bodyMedium)
                }
                Text(
                    "Would you like to take the speaker for coffee or a meal?",
                    style = MaterialTheme.typography.bodyMedium,
                )
                Button(
                    onClick = { confirming = true },
                    enabled = !saving,
                    modifier = Modifier.heightIn(min = Dimens.minTouchTarget),
                ) {
                    Icon(
                        imageVector = AppIcons.CheckCircle,
                        contentDescription = null,
                        modifier = Modifier.size(18.dp),
                    )
                    Spacer(modifier = Modifier.width(Dimens.spaceXs))
                    Text("Provide hospitality")
                }
            }
            hospitality.groups.isNotEmpty() && upcoming -> Text(
                hospitalityGroupsText(hospitality.groups),
                style = MaterialTheme.typography.bodyMedium,
            )
        }
    }
    confirming?.let { offer ->
        AlertDialog(
            onDismissRequest = { confirming = null },
            properties = secureDialogProperties(),
            title = {
                SecureDialogWindow()
                Text(if (offer) "Provide hospitality?" else "Withdraw hospitality?")
            },
            text = {
                Text(
                    if (offer) {
                        "Offer to take ${talk.speakerName.trim().ifEmpty { "the visiting speaker" }} for coffee or a meal. The coordinator will see your name."
                    } else {
                        withdrawHospitalityText(hospitality, upcoming && held)
                    },
                )
            },
            confirmButton = {
                TextButton(onClick = {
                    confirming = null
                    onSet?.invoke(offer)
                }) { Text(if (offer) "Offer" else "Withdraw") }
            },
            dismissButton = { TextButton(onClick = { confirming = null }) { Text("Cancel") } },
        )
    }
}

/**
 * One public talk: when, what and who. High-contrast detail card with song badges.
 */
@Composable
internal fun PublicTalkCard(
    talk: PublicTalk,
    onOpen: (() -> Unit)?,
    modifier: Modifier = Modifier,
    heading: String? = null,
    showMeetingRoles: Boolean = false,
    hospitalitySaving: Boolean = false,
    onHospitality: ((Boolean) -> Unit)? = null,
    onEdit: (() -> Unit)? = null,
    /** Who conducts the Watchtower study that weekend, beside the other meeting roles. */
    conductor: WatchtowerConductor? = null,
    /** Opens the conductor picker inline when a Watchtower conductor is needed and this phone may manage talks. */
    onChooseConductor: (() -> Unit)? = null,
    /** On the weekend of a visit: whether the circuit overseer's own talk is planned beside this one. */
    ownTalkPlanned: Boolean = false,
) {
    val clickable = onOpen?.let { open ->
        Modifier.clickable(
            onClickLabel = "Open this week's schedule",
            role = Role.Button,
            onClick = open,
        )
    } ?: Modifier.semantics(mergeDescendants = true) {}

    AppCard(
        modifier = modifier.then(clickable),
        verticalArrangement = Arrangement.spacedBy(Dimens.spaceXs),
    ) {
        if (heading != null || talk.songNumber != null) {
            FlowRow(
                modifier = Modifier.fillMaxWidth(),
                horizontalArrangement = Arrangement.spacedBy(Dimens.spaceSm),
                verticalArrangement = Arrangement.spacedBy(Dimens.spaceXs),
                itemVerticalAlignment = Alignment.CenterVertically,
            ) {
                heading?.let {
                    Text(
                        it,
                        style = MaterialTheme.typography.labelLarge,
                        color = MaterialTheme.colorScheme.primary,
                        modifier = Modifier.semantics { heading() },
                    )
                }
                talk.songNumber?.let { song ->
                    Surface(
                        shape = RoundedCornerShape(8.dp),
                        color = MaterialTheme.colorScheme.primaryContainer,
                        contentColor = MaterialTheme.colorScheme.onPrimaryContainer,
                    ) {
                        Text(
                            "Song $song",
                            style = MaterialTheme.typography.labelSmall,
                            fontWeight = FontWeight.Bold,
                            modifier = Modifier.padding(horizontal = 8.dp, vertical = 2.dp),
                        )
                    }
                }
            }
        }

        Text(
            friendlyDate(talk.date),
            style = if (heading == null) MaterialTheme.typography.labelLarge else MaterialTheme.typography.bodyMedium,
            color = if (heading == null) MaterialTheme.colorScheme.primary else MaterialTheme.colorScheme.onSurfaceVariant,
        )
        Text(publicTalkTitle(talk), style = MaterialTheme.typography.titleMedium, fontWeight = FontWeight.Bold)
        if (!talk.talkNotPublished) {
            DraftableText(
                publicTalkSpeaker(talk),
                draft = DraftTalkRole.SPEAKER in talk.draftRoles,
                style = MaterialTheme.typography.bodyLarge,
            )
        }
        if (talk.weekendCancelled) {
            StatusBadge(kind = StatusKind.Cancelled, label = WEEKEND_MEETING_CANCELLED_TEXT)
            Text("Move the talk to another date.", style = MaterialTheme.typography.bodyMedium)
        } else if (talk.displacedByVisit) {
            StatusBadge(kind = StatusKind.NeedsReview, label = MOVE_TALK_TEXT)
            Text(moveTalkHint(talk, ownTalkPlanned), style = MaterialTheme.typography.bodyMedium)
        }

        if (showMeetingRoles) {
            Surface(
                shape = RoundedCornerShape(12.dp),
                color = MaterialTheme.colorScheme.surfaceContainerLow,
                modifier = Modifier.fillMaxWidth(),
            ) {
                Column(
                    modifier = Modifier.padding(Dimens.spaceSm),
                    verticalArrangement = Arrangement.spacedBy(Dimens.spaceXs),
                ) {
                    DraftableText(
                        "Chairman: ${talk.placeText(DraftTalkRole.CHAIRMAN, talk.chairmanName)}",
                        draft = DraftTalkRole.CHAIRMAN in talk.draftRoles,
                        style = MaterialTheme.typography.bodyMedium,
                    )
                    conductor?.let { ConductorLine(it, onChooseConductor = onChooseConductor) }
                    DraftableText(
                        "Watchtower reader: ${talk.placeText(DraftTalkRole.WATCHTOWER_READER, talk.watchtowerReaderName)}",
                        draft = DraftTalkRole.WATCHTOWER_READER in talk.draftRoles,
                        style = MaterialTheme.typography.bodyMedium,
                    )
                }
            }
        }
        PublicTalkHospitalitySection(talk = talk, saving = hospitalitySaving, onSet = onHospitality)
        onEdit?.let { edit ->
            TextButton(
                onClick = edit,
                modifier = Modifier
                    .heightIn(min = Dimens.minTouchTarget)
                    .testTag(PUBLIC_TALK_EDIT_TAG),
            ) { Text("Edit talk details") }
        }
    }
}

/**
 * Who offered to host each visiting speaker still to come, at the top of More > Public
 * talks on a phone that manages them.
 */
@Composable
internal fun HospitalitySummaryCard(
    rows: List<HospitalityRow>,
    onOpen: ((PublicTalk) -> Unit)?,
) {
    AppCard(
        modifier = Modifier.testTag(HOSPITALITY_SUMMARY_TAG),
        verticalArrangement = Arrangement.spacedBy(Dimens.spaceSm),
    ) {
        Text("Hospitality", style = MaterialTheme.typography.titleMedium, modifier = Modifier.semantics { heading() })
        Text(hospitalitySummaryLine(rows), style = MaterialTheme.typography.bodyLarge)
        rows.forEach { row ->
            val open = onOpen?.let { Modifier.clickable(onClickLabel = "Open this week's schedule", role = Role.Button) { it(row.talk) } }
                ?: Modifier.semantics(mergeDescendants = true) {}
            InsetPanel(
                modifier = Modifier
                    .testTag(hospitalitySummaryRowTag(row.talk.id))
                    .then(open),
                verticalArrangement = Arrangement.spacedBy(Dimens.spaceXs),
            ) {
                Text(friendlyDate(row.talk.date), style = MaterialTheme.typography.labelLarge)
                DraftableText(
                    listOfNotNull(
                        row.talk.speakerName.trim().ifEmpty { "Visiting speaker to be announced" },
                        visitingSpeakerNote(row.talk),
                    ).joinToString(" "),
                    draft = DraftTalkRole.SPEAKER in row.talk.draftRoles,
                    style = MaterialTheme.typography.titleSmall,
                )
                if (row.host != null) {
                    StatusBadge(kind = StatusKind.Active, label = "Host: ${row.host}")
                    if (DraftTalkRole.HOST in row.talk.draftRoles) DraftBadge()
                } else {
                    StatusBadge(kind = StatusKind.NeedsReview, label = "No offer yet")
                }
                hospitalityFromText(row.talk.hospitality?.groups.orEmpty())?.let {
                    Text(it, style = MaterialTheme.typography.bodyMedium)
                }
                if (row.talk.speakerStays == true) {
                    Text("Stays for hospitality", style = MaterialTheme.typography.bodyMedium)
                }
            }
        }
    }
}

/** Maximum UTF-8 byte length persisted to saved instance state for pasted CSV imports. */
internal const val PUBLIC_TALK_IMPORT_CSV_MAX_SAVE_BYTES = 64 * 1024

/**
 * Persists a string only while its UTF-8 encoding stays within [maxUtf8Bytes],
 * keeping Android Bundle transactions safely below Binder limits.
 */
internal fun cappedStringSaver(maxUtf8Bytes: Int): Saver<String, Any> = Saver(
    save = { value ->
        if (value.length <= maxUtf8Bytes && value.toByteArray(Charsets.UTF_8).size <= maxUtf8Bytes) {
            value
        } else {
            ""
        }
    },
    restore = { saved -> saved as? String ?: "" },
)

internal val ImportCsvSaver = cappedStringSaver(PUBLIC_TALK_IMPORT_CSV_MAX_SAVE_BYTES)

/** Every upcoming public talk, plus Away talks and Programme tools for talk overseers (More > Public talks). */
@Composable
internal fun PublicTalksScreen(
    schedule: Schedule?,
    loading: Boolean,
    today: LocalDate,
    onRefresh: () -> Unit,
    onOpenSchedule: ((LocalDate, String?) -> Unit)?,
    saving: Boolean = false,
    onHospitality: ((PublicTalk, Boolean) -> Unit)? = null,
    onEdit: ((PublicTalk) -> Unit)? = null,
    onAdd: (() -> Unit)? = null,
    /** Opens Add public talk for the circuit overseer's own talk, to choose its chairman and reader. */
    onChooseVisitPeople: ((WeekendMeeting) -> Unit)? = null,
    /** Opens the Watchtower conductor picker for a weekend needing a conductor; null when read-only. */
    onChooseConductor: ((WeekendMeeting) -> Unit)? = null,
    onExport: (() -> Unit)? = null,
    onExportAway: (() -> Unit)? = null,
    canManageProgramme: Boolean = false,
    programmeState: PublicTalkProgrammeUiState? = null,
    onShowProgramme: (() -> Unit)? = null,
    programmeActions: PublicTalkProgrammeActions? = null,
    /** Opens the talks and names that wait in one month, to publish them; null when this phone may not. */
    onPublishDraft: ((DraftKind, YearMonth) -> Unit)? = null,
) {
    val unifiedProgramme = canManageProgramme && programmeActions != null
    var section by rememberSaveable(unifiedProgramme) { mutableStateOf(PublicTalkSection.SCHEDULE) }
    val activeSection = if (unifiedProgramme) section else PublicTalkSection.SCHEDULE
    var awayFilter by rememberSaveable { mutableStateOf(AwayTalkFilter.UPCOMING) }
    var activeTool by rememberSaveable { mutableStateOf(ProgrammeTool.OUR_SPEAKERS) }
    var speakerQuery by rememberSaveable { mutableStateOf("") }
    var visitingQuery by rememberSaveable { mutableStateOf("") }
    var outlineQuery by rememberSaveable { mutableStateOf("") }
    var outlineFilter by rememberSaveable { mutableStateOf(OutlineStatusFilter.ACTIVE) }
    val weekendMeetingDay = schedule?.terminology?.weekendMeetingDay?.takeIf(String::isNotBlank) ?: "Sunday"
    var autoFillStart by rememberSaveable { mutableStateOf<String?>(null) }
    var autoFillWeeks by rememberSaveable { mutableStateOf("12") }
    var autoFillRepeatGap by rememberSaveable { mutableStateOf("26") }
    var autoFillReplace by rememberSaveable { mutableStateOf(false) }
    var autoFillProblem by rememberSaveable { mutableStateOf<String?>(null) }
    var importCsv by rememberSaveable(stateSaver = ImportCsvSaver) { mutableStateOf("") }
    var importPolicy by rememberSaveable { mutableStateOf(ImportConflictPolicy.SKIP) }
    var openDialogKey by rememberSaveable(stateSaver = ProgrammeDialogKeySaver) {
        mutableStateOf<ProgrammeDialogKey?>(null)
    }
    val programme = programmeState?.programme
    val listedDialog = programme?.let { openDialogKey?.resolve(it) }
    // A colleague can delete what is being edited. The dialog then stays as it was, with what was
    // typed, and WordPress refuses the save. Only when Android made the screen again since is there
    // nothing left to show, and the dialog goes.
    var lastListedDialog by remember(openDialogKey) { mutableStateOf<ProgrammeEditorDialog?>(null) }
    SideEffect { if (listedDialog != null) lastListedDialog = listedDialog }
    val openDialog = listedDialog ?: lastListedDialog
    LaunchedEffect(openDialogKey, programme) {
        if (openDialogKey != null && programme != null && openDialog == null) {
            openDialogKey = null
        }
    }

    val talks = remember(schedule, today) { upcomingPublicTalks(schedule, today) }
    val weekends = remember(schedule, today) {
        schedule?.weekends.orEmpty().filter { parseScheduleDateOrNull(it.date)?.isBefore(today) == false }
    }
    val entries = remember(schedule, talks, today) {
        schedule?.let { publicTalkEntries(it, talks, today) }.orEmpty()
    }
    val scheduleIndex = remember(talks, weekends) {
        buildPublicTalkScheduleIndex(talks, weekends)
    }
    val filteredAwayTalks = remember(programme?.awayTalks, today, awayFilter) {
        programme?.awayTalks?.let { awayTalksFiltered(it, today, awayFilter) }.orEmpty()
    }
    val filteredSpeakers = remember(programme?.speakers, speakerQuery) {
        programme?.speakers?.let { filterProgrammeSpeakers(it, speakerQuery) }.orEmpty()
    }
    val filteredVisitingSpeakers = remember(programme?.visitingSpeakers, visitingQuery) {
        programme?.visitingSpeakers?.let { filterVisitingSpeakers(it, visitingQuery) }.orEmpty()
    }
    val filteredOutlines = remember(programme?.outlines, outlineQuery, outlineFilter) {
        programme?.outlines?.let { filterOutlines(it, outlineQuery, outlineFilter) }.orEmpty()
    }
    val isRefreshing = if (activeSection == PublicTalkSection.SCHEDULE) {
        loading
    } else {
        programmeState?.loading == true
    }

    fun selectSection(target: PublicTalkSection, tool: ProgrammeTool? = null) {
        section = target
        if (tool != null) activeTool = tool
    }

    LaunchedEffect(activeSection) {
        if (activeSection != PublicTalkSection.SCHEDULE) onShowProgramme?.invoke()
    }
    BackHandler(enabled = activeSection != PublicTalkSection.SCHEDULE) {
        section = PublicTalkSection.SCHEDULE
    }

    AppPullToRefreshBox(
        isRefreshing = isRefreshing,
        onRefresh = {
            if (!isRefreshing) {
                if (activeSection == PublicTalkSection.SCHEDULE) {
                    onRefresh()
                } else {
                    onShowProgramme?.invoke()
                }
            }
        },
        modifier = Modifier
            .fillMaxSize()
            .testTag(PUBLIC_TALKS_PULL_TO_REFRESH_TAG),
    ) {
        LazyColumn(
            modifier = Modifier.fillMaxSize(),
            contentPadding = PaddingValues(
                horizontal = Dimens.screenPadding,
                vertical = Dimens.screenPaddingVertical,
            ),
            verticalArrangement = Arrangement.spacedBy(Dimens.listSpacing),
        ) {
            if (canManageProgramme && programmeActions != null) {
                item(key = "public-talk-section-switcher") {
                    ChoiceSwitcher(
                        options = PublicTalkSection.entries.map(PublicTalkSection::label),
                        selectedIndex = activeSection.ordinal,
                        onSelect = { index -> selectSection(PublicTalkSection.entries[index]) },
                    )
                }
            }

            when (activeSection) {
                PublicTalkSection.SCHEDULE -> {
                    val hasScheduleActions = (schedule != null && (onAdd != null || onExport != null)) ||
                        unifiedProgramme
                    if (hasScheduleActions) {
                        item(key = "public-talk-actions") {
                            FlowRow(
                                horizontalArrangement = Arrangement.spacedBy(Dimens.spaceSm),
                                verticalArrangement = Arrangement.spacedBy(Dimens.spaceSm),
                            ) {
                                if (schedule != null && onAdd != null) {
                                    Button(
                                        onClick = onAdd,
                                        modifier = Modifier
                                            .heightIn(min = Dimens.minTouchTarget)
                                            .testTag(PUBLIC_TALK_ADD_TAG),
                                    ) { Text("Add public talk") }
                                }
                                if (unifiedProgramme) {
                                    OutlinedButton(
                                        onClick = { selectSection(PublicTalkSection.PROGRAMME, ProgrammeTool.AUTO_FILL) },
                                        modifier = Modifier.heightIn(min = Dimens.minTouchTarget),
                                    ) { Text("Auto-fill") }
                                }
                                if (schedule != null && onExport != null) {
                                    OutlinedButton(
                                        onClick = onExport,
                                        modifier = Modifier
                                            .heightIn(min = Dimens.minTouchTarget)
                                            .testTag(PUBLIC_TALK_EXPORT_TAG),
                                    ) { Text("Share schedule (PDF)") }
                                }
                            }
                        }
                    }
                    val pendingSuggestions = programmeState?.programme?.suggestions?.size ?: 0
                    if (unifiedProgramme && pendingSuggestions > 0) {
                        item(key = "pending-outline-suggestions") {
                            InfoPanel(
                                title = if (pendingSuggestions == 1) {
                                    "1 speaker outline suggestion waiting"
                                } else {
                                    "$pendingSuggestions speaker outline suggestions waiting"
                                },
                                message = "Review proposed changes to prepared talk outlines.",
                                severity = InfoPanelSeverity.Info,
                                extraContent = {
                                    TextButton(
                                        onClick = { selectSection(PublicTalkSection.PROGRAMME, ProgrammeTool.SUGGESTIONS) },
                                        modifier = Modifier.heightIn(min = Dimens.minTouchTarget),
                                    ) { Text("Review") }
                                },
                            )
                        }
                    }
                    scheduleIndex.hospitalityRows?.let { rows ->
                        item(key = "hospitality-summary") {
                            HospitalitySummaryCard(
                                rows = rows,
                                onOpen = onOpenSchedule?.let { open ->
                                    { talk: PublicTalk -> parseScheduleDateOrNull(talk.date)?.let { date -> open(date, publicTalkFocus(talk)) } }
                                },
                            )
                        }
                    }
                    when {
                        schedule == null -> item {
                            if (loading) {
                                InfoPanel(
                                    message = "Loading public talks…",
                                    severity = InfoPanelSeverity.Info,
                                )
                            } else {
                                LoadErrorPanel(
                                    title = "Public talks unavailable",
                                    message = "Couldn’t load public talks. Check your connection and try again.",
                                    loading = false,
                                    onRetry = onRefresh,
                                )
                            }
                        }
                        entries.isEmpty() && scheduleIndex.visitWeekends.isEmpty() -> item {
                            AppCard {
                                Text(
                                    if (schedule.drafts == null && schedule.unpublishedMonths[DraftKind.PUBLIC_TALKS].orEmpty().isNotEmpty()) {
                                        "No public talks are published for the next 3 months."
                                    } else {
                                        "No public talks are scheduled in the next 3 months."
                                    },
                                    style = MaterialTheme.typography.bodyLarge,
                                )
                            }
                        }
                        else -> {
                            // A visit weekend is told of first: the circuit overseer gives the talk, whether or not one is planned.
                            items(scheduleIndex.visitWeekends, key = { "visit-weekend:${it.date}" }) { weekend ->
                                val visit = requireNotNull(weekend.circuitVisit)
                                val planned = weekend.date in scheduleIndex.talkDates
                                VisitWeekendSummaryCard(
                                    weekend = weekend,
                                    visit = visit,
                                    showConductor = !planned,
                                    onOpen = onOpenSchedule?.let { open ->
                                        { parseScheduleDateOrNull(weekend.date)?.let { date -> open(date, watchtowerConductorAnchor(weekend.date)) } }
                                    },
                                    onChooseConductor = onChooseConductor
                                        ?.takeIf { !planned && canChooseConductorInline(weekend, today) }
                                        ?.let { choose -> { choose(weekend) } },
                                    onChoosePeople = onChooseVisitPeople?.takeIf { !planned }?.let { choose -> { choose(weekend) } },
                                )
                            }
                            items(entries, key = { if (it is ScheduleEntry.Talk) "public-talk:${it.talk.id}" else it.key }) { entry ->
                                when (entry) {
                                    is ScheduleEntry.Draft -> ScheduleDraftBar(
                                        draft = entry.draft,
                                        today = today,
                                        enabled = !loading && !saving,
                                        onPublish = onPublishDraft?.let { publish -> { publish(entry.draft.kind, entry.draft.month) } },
                                    )
                                    is ScheduleEntry.NotPublished -> NotPublishedCard(entry.kind, entry.month)
                                    is ScheduleEntry.Talk -> {
                                        val talk = entry.talk
                                        val itsWeekend = scheduleIndex.weekendsByDate[talk.date]
                                        PublicTalkCard(
                                            talk = talk.asVisitTalk(itsWeekend?.circuitVisit),
                                            ownTalkPlanned = talk.date in scheduleIndex.heldTalkDates,
                                            conductor = itsWeekend?.shownConductor()?.takeUnless { talk.weekendCancelled },
                                            onChooseConductor = onChooseConductor
                                                ?.takeIf { !talk.weekendCancelled && canChooseConductorInline(itsWeekend, today) }
                                                ?.let { choose -> itsWeekend?.let { weekend -> { choose(weekend) } } },
                                            onOpen = onOpenSchedule?.let { open ->
                                                { parseScheduleDateOrNull(talk.date)?.let { date -> open(date, publicTalkFocus(talk)) } }
                                            },
                                            showMeetingRoles = true,
                                            hospitalitySaving = saving,
                                            onHospitality = onHospitality?.let { set -> { offer: Boolean -> set(talk, offer) } },
                                            onEdit = onEdit?.takeIf { talk.status != "cancelled" }?.let { edit -> { edit(talk) } },
                                        )
                                    }
                                    else -> Unit
                                }
                            }
                        }
                    }
                }
                PublicTalkSection.AWAY_TALKS -> awayTalksTabItems(
                    state = programmeState,
                    today = today,
                    filter = awayFilter,
                    filteredTalks = filteredAwayTalks,
                    onFilterChange = { awayFilter = it },
                    onReload = { onShowProgramme?.invoke() },
                    onOpenDialog = { target ->
                        programmeActions?.onClearMutationError?.invoke()
                        openDialogKey = target.toKey(openedAt = System.currentTimeMillis().toString())
                    },
                    onExportAway = onExportAway,
                )
                PublicTalkSection.PROGRAMME -> {
                    val parsedStart = autoFillStart?.let(::parseScheduleDateOrNull) ?: nextWeekendDate(today, weekendMeetingDay)
                    programmeActions?.let { actions ->
                        programmeTabItems(
                            state = programmeState,
                            today = today,
                            weekendMeetingDay = weekendMeetingDay,
                            autoFillStaysDraft = schedule?.drafts != null,
                            activeTool = activeTool,
                            onToolChange = { activeTool = it },
                            speakerQuery = speakerQuery,
                            filteredSpeakers = filteredSpeakers,
                            onSpeakerQueryChange = { speakerQuery = it },
                            visitingQuery = visitingQuery,
                            filteredVisitingSpeakers = filteredVisitingSpeakers,
                            onVisitingQueryChange = { visitingQuery = it },
                            outlineQuery = outlineQuery,
                            filteredOutlines = filteredOutlines,
                            onOutlineQueryChange = { outlineQuery = it },
                            outlineFilter = outlineFilter,
                            onOutlineFilterChange = { outlineFilter = it },
                            autoFillStartDate = parsedStart,
                            onAutoFillStartDateChange = { autoFillStart = it.toString() },
                            autoFillWeeks = autoFillWeeks,
                            onAutoFillWeeksChange = { autoFillWeeks = it },
                            autoFillRepeatGap = autoFillRepeatGap,
                            onAutoFillRepeatGapChange = { autoFillRepeatGap = it },
                            autoFillReplaceUnlocked = autoFillReplace,
                            onAutoFillReplaceUnlockedChange = { autoFillReplace = it },
                            autoFillProblem = autoFillProblem,
                            onAutoFillProblemChange = { autoFillProblem = it },
                            importCsv = importCsv,
                            onImportCsvChange = { importCsv = it },
                            importPolicy = importPolicy,
                            onImportPolicyChange = { importPolicy = it },
                            actions = actions,
                            onOpenDialog = { target ->
                                actions.onClearMutationError()
                                openDialogKey = target.toKey(openedAt = System.currentTimeMillis().toString())
                            },
                        )
                    }
                }
            }
        }
    }
    if (canManageProgramme && programmeActions != null) {
        ProgrammeDialogsHost(
            dialog = openDialog,
            dialogKey = openDialogKey,
            programme = programmeState?.programme,
            today = today,
            weekendMeetingDay = weekendMeetingDay,
            saving = programmeState?.saving == true,
            serverError = programmeState?.mutationError,
            mutationSuccessCount = programmeState?.mutationSuccessCount ?: 0,
            actions = programmeActions,
            onDismiss = { openDialogKey = null },
        )
    }
}

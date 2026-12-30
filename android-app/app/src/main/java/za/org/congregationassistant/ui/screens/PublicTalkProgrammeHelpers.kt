package za.org.congregationassistant.ui.screens

import java.time.DayOfWeek
import java.time.LocalDate
import java.time.temporal.ChronoUnit
import java.time.temporal.TemporalAdjusters
import java.util.Locale
import kotlin.math.abs
import za.org.congregationassistant.data.AwayTalk
import za.org.congregationassistant.data.Candidate
import za.org.congregationassistant.data.OutlineSuggestion
import za.org.congregationassistant.data.OutlineUse
import za.org.congregationassistant.data.ProgrammeSpeaker
import za.org.congregationassistant.data.TalkOutline
import za.org.congregationassistant.data.VisitingProgrammeSpeaker

internal enum class PublicTalkSection(val label: String) {
    SCHEDULE("Schedule"),
    AWAY_TALKS("Away talks"),
    PROGRAMME("Programme"),
}

internal enum class ProgrammeTool(val label: String) {
    OUR_SPEAKERS("Our speakers"),
    VISITING("Visiting"),
    OUTLINES("Outlines"),
    AUTO_FILL("Auto-fill"),
    SUGGESTIONS("Suggestions"),
    IMPORT("Import CSV"),
}

internal enum class AwayTalkFilter(val label: String) {
    UPCOMING("Upcoming"),
    ALL("All"),
}

internal enum class OutlineStatusFilter(val label: String) {
    ACTIVE("Active"),
    RETIRED("Retired"),
}

internal enum class ImportConflictPolicy(val wire: String, val label: String) {
    SKIP("skip", "Skip conflicts"),
    REJECT("reject", "Reject all"),
}

internal data class AwayBrotherChoice(
    val id: String,
    val name: String,
    val subtitle: String,
    val outlineIds: Set<String> = emptySet(),
)

/** Next weekend meeting date on or after [today], matching the congregation's weekend day. */
internal fun nextWeekendDate(today: LocalDate, weekendMeetingDay: String): LocalDate {
    val day = weekendMeetingDay.trim().uppercase()
        .let { name -> DayOfWeek.entries.firstOrNull { it.name == name } }
        ?: DayOfWeek.SUNDAY
    return today.with(TemporalAdjusters.nextOrSame(day))
}

/**
 * Active elders and ministerial servants who may give an away talk, plus the brother an
 * edited away talk already names so editing never silently replaces him.
 */
internal fun awayTalkBrotherChoices(
    speakers: List<ProgrammeSpeaker>,
    editing: AwayTalk?,
): List<AwayBrotherChoice> {
    val choices = speakers
        .filter { it.active && (it.elder || it.ministerialServant) }
        .sortedBy { it.name.lowercase() }
        .map { speaker ->
            val role = when {
                speaker.elder -> "Elder"
                speaker.ministerialServant -> "Ministerial servant"
                else -> ""
            }
            val count = speaker.outlineIds.size
            val subtitle = listOfNotNull(
                role.takeIf(String::isNotEmpty),
                when (count) {
                    0 -> null
                    1 -> "1 outline"
                    else -> "$count outlines"
                },
            ).joinToString(" · ")
            AwayBrotherChoice(
                id = speaker.id,
                name = speaker.name,
                subtitle = subtitle,
                outlineIds = speaker.outlineIds.toSet(),
            )
        }
        .toMutableList()
    if (editing != null && choices.none { it.id == editing.participantId }) {
        choices.add(
            0,
            AwayBrotherChoice(
                id = editing.participantId,
                name = editing.speakerName.ifBlank { "Current brother" },
                subtitle = "Current assignment",
            ),
        )
    }
    return choices
}

/** Away talks filtered for the Away talks tab: upcoming soonest-first, or all newest-first. */
internal fun awayTalksFiltered(
    talks: List<AwayTalk>,
    today: LocalDate,
    filter: AwayTalkFilter,
): List<AwayTalk> {
    val parsed = talks.map { talk -> talk to parseScheduleDateOrNull(talk.date) }
    return when (filter) {
        AwayTalkFilter.UPCOMING -> parsed
            .filter { (_, date) -> date == null || !date.isBefore(today) }
            .sortedWith(compareBy<Pair<AwayTalk, LocalDate?>> { it.second ?: LocalDate.MAX }.thenBy { it.first.speakerName })
            .map { it.first }
        AwayTalkFilter.ALL -> parsed
            .sortedWith(compareByDescending<Pair<AwayTalk, LocalDate?>> { it.second ?: LocalDate.MIN }.thenBy { it.first.speakerName })
            .map { it.first }
    }
}

/** Whether editing [editing] should start in custom-title mode so an untyped legacy title is kept. */
internal fun awayTalkStartsWithCustomTitle(editing: AwayTalk?): Boolean =
    editing != null && (editing.customOutline || (editing.outlineId == null && editing.title.isNotBlank()))

/** "No. 42 · Who Really Rules the World?", or a placeholder when untitled. */
internal fun awayTalkDisplayTitle(talk: AwayTalk): String {
    val cleanTitle = talk.title.trim()
    return when {
        talk.talkNumber != null && cleanTitle.isNotEmpty() -> "No. ${talk.talkNumber} · $cleanTitle"
        talk.talkNumber != null -> "Talk No. ${talk.talkNumber}"
        cleanTitle.isNotEmpty() -> cleanTitle
        else -> "Title to be announced"
    }
}

/** Outlines matching [query] (by number or title) and optional active/retired filter. */
internal fun filterOutlines(
    outlines: List<TalkOutline>,
    query: String,
    statusFilter: OutlineStatusFilter? = null,
): List<TalkOutline> {
    val needle = query.trim().lowercase()
    return outlines
        .asSequence()
        .filter { outline ->
            when (statusFilter) {
                OutlineStatusFilter.ACTIVE -> outline.active
                OutlineStatusFilter.RETIRED -> !outline.active
                null -> true
            }
        }
        .filter { outline ->
            needle.isEmpty() ||
                outline.number.toString().contains(needle) ||
                outline.title.lowercase().contains(needle)
        }
        .sortedBy(TalkOutline::number)
        .toList()
}

/** After a failed read the outlines are from an earlier one: still good to choose from, but without their old dates. */
internal fun List<TalkOutline>.datedAsRead(failed: Boolean): List<TalkOutline> = if (failed) map { it.copy(uses = null) } else this

/** The other talks at this hall with the outline, newest first; the talk being edited is not one of them. */
private fun TalkOutline.usesBeside(talkId: String?): List<OutlineUse>? = uses?.filter { it.talkId != talkId }

/**
 * "Last given here 4 Oct 2026, planned here 7 Mar 2027": what WordPress says beside an outline.
 * Null when WordPress did not send it.
 */
internal fun outlineHistoryText(outline: TalkOutline, talkId: String?): String? {
    val uses = outline.usesBeside(talkId) ?: return null
    return listOfNotNull(
        uses.firstOrNull(OutlineUse::given)?.let { "last given here ${shortDate(it.date)}" },
        uses.lastOrNull { !it.given }?.let { "planned here ${shortDate(it.date)}" },
    ).joinToString(", ").ifEmpty { "no record of it here" }.replaceFirstChar(Char::uppercase)
}

/** Names the talk nearest to [date], before or after it, when it is within the repeat gap. It never stops a save. */
internal fun outlineRepeatNote(outline: TalkOutline, date: String, repeatWeeks: Int, talkId: String?): String? {
    val day = parseScheduleDateOrNull(date) ?: return null
    val (nearest, _) = outline.usesBeside(talkId).orEmpty()
        .mapNotNull { use -> parseScheduleDateOrNull(use.date)?.let { use to abs(ChronoUnit.DAYS.between(it, day)) } }
        .filter { (_, days) -> days < repeatWeeks * 7L }
        .minByOrNull { (_, days) -> days }
        ?: return null
    val what = if (nearest.given) {
        "was given here on ${shortDate(nearest.date)}${nearest.speakerName?.let { " by $it" }.orEmpty()}"
    } else {
        "is also planned here for ${shortDate(nearest.date)}"
    }
    return "Outline ${outline.number} $what. That is less than $repeatWeeks weeks from this talk. You can still save it."
}

/** Short inline warning badge label when [outline] falls inside [repeatWeeks] of [date]; null when clear. */
internal fun outlineRepeatBadgeText(outline: TalkOutline, date: String, repeatWeeks: Int, talkId: String?): String? =
    if (outlineRepeatNote(outline, date, repeatWeeks, talkId) != null) "Within $repeatWeeks weeks" else null

/** Live match count shown above virtualized picker lists (e.g. "194 outlines" or "12 of 194 outlines"). */
internal fun pickerResultCountLabel(
    matched: Int,
    total: Int,
    singular: String,
    plural: String,
    query: String,
): String {
    val noun = if (total == 1) singular else plural
    return if (query.isBlank()) "$total $noun" else "$matched of $total $noun"
}

/** Filters hospitality host candidates by display name without slicing the list. */
internal fun filterHospitalityHosts(
    hosts: List<Candidate>,
    query: String,
): List<Candidate> {
    val needle = query.trim().lowercase(Locale.getDefault())
    return if (needle.isEmpty()) hosts
    else hosts.filter { it.displayName.lowercase(Locale.getDefault()).contains(needle) }
}

/**
 * Active outlines (plus any retired one in [keepIds]) matching [query], with outlines in
 * [preparedIds] ordered first so an overseer sees the speaker's prepared talks immediately.
 */
internal fun prioritizedOutlines(
    outlines: List<TalkOutline>,
    preparedIds: Set<String>,
    query: String,
    keepIds: Set<String> = emptySet(),
): List<TalkOutline> {
    val needle = query.trim().lowercase()
    return outlines
        .asSequence()
        .filter { it.active || it.id in keepIds }
        .filter { outline ->
            needle.isEmpty() ||
                outline.number.toString().contains(needle) ||
                outline.title.lowercase().contains(needle)
        }
        .sortedWith(
            compareByDescending<TalkOutline> { it.id in preparedIds }
                .thenBy(TalkOutline::number),
        )
        .toList()
}

/**
 * The rows of an outline checklist: every outline the speaker had when the dialog opened
 * ([initialIds]) or has ticked since ([selected]) that matches [query], retired ones
 * included, so each can still be unticked and none is saved back unseen; then up to
 * [limit] other active outlines. Ticked ones come first.
 */
internal fun checklistOutlines(
    outlines: List<TalkOutline>,
    initialIds: Set<String>,
    selected: Set<String>,
    query: String,
    limit: Int,
): List<TalkOutline> {
    val always = initialIds + selected
    var others = 0
    return prioritizedOutlines(outlines, selected, query, keepIds = always).filter { outline ->
        outline.id in always || others++ < limit
    }
}

/** A checklist row's words; a retired outline says so, as the Outlines list does. */
internal fun checklistOutlineTitle(outline: TalkOutline): String =
    "No. ${outline.number} · ${outline.title}" + if (outline.active) "" else " (retired)"

/**
 * What a speaker's outline checklist says when he has left or is inactive:
 * WordPress then accepts only an empty list (Public_Talk_Outlines::assert_can_link_speaker).
 */
internal const val INACTIVE_SPEAKER_OUTLINES_TEXT = "Left or inactive: his outlines can only be taken away all together. Untick them all to save."

internal fun filterProgrammeSpeakers(
    speakers: List<ProgrammeSpeaker>,
    query: String,
): List<ProgrammeSpeaker> {
    val needle = query.trim().lowercase()
    return speakers
        .mapNotNull { speaker ->
            val nameLower = speaker.name.lowercase()
            if (needle.isEmpty() || nameLower.contains(needle)) speaker to nameLower else null
        }
        .sortedWith(
            compareByDescending<Pair<ProgrammeSpeaker, String>> { it.first.active && it.first.approved }
                .thenByDescending { it.first.active }
                .thenBy { it.second },
        )
        .map { it.first }
}

internal fun filterVisitingSpeakers(
    speakers: List<VisitingProgrammeSpeaker>,
    query: String,
): List<VisitingProgrammeSpeaker> {
    val needle = query.trim().lowercase()
    return speakers
        .mapNotNull { speaker ->
            val nameLower = speaker.name.lowercase()
            val matches = needle.isEmpty() ||
                nameLower.contains(needle) ||
                speaker.congregation.lowercase().contains(needle)
            if (matches) speaker to nameLower else null
        }
        .sortedWith(
            compareByDescending<Pair<VisitingProgrammeSpeaker, String>> { it.first.active }
                .thenBy { it.second },
        )
        .map { it.first }
}

/** Returns `(added, removed)` outlines for an outline suggestion review card. */
internal fun suggestionOutlineDiff(
    suggestion: OutlineSuggestion,
    outlinesById: Map<String, TalkOutline>,
): Pair<List<TalkOutline>, List<TalkOutline>> {
    val current = suggestion.currentOutlineIds.toSet()
    val proposed = suggestion.outlineIds.toSet()
    val added = (proposed - current).mapNotNull(outlinesById::get).sortedBy(TalkOutline::number)
    val removed = (current - proposed).mapNotNull(outlinesById::get).sortedBy(TalkOutline::number)
    return added to removed
}

internal fun validateAwayTalkDraft(
    date: LocalDate?,
    participantId: String?,
    customOutline: Boolean,
    customTitle: String,
    destination: String,
    notes: String,
): String? = when {
    date == null -> "Choose a date on the calendar."
    participantId.isNullOrBlank() -> "Choose the brother giving the away talk."
    customOutline && customTitle.trim().isEmpty() -> "Enter a custom talk title, or turn off Custom title."
    customTitle.trim().codePointCount(0, customTitle.trim().length) > 200 -> "The talk title can be up to 200 characters."
    destination.trim().isEmpty() -> "Enter the destination congregation."
    destination.trim().codePointCount(0, destination.trim().length) > 120 -> "The destination congregation can be up to 120 characters."
    notes.trim().codePointCount(0, notes.trim().length) > 500 -> "Notes can be up to 500 characters."
    else -> null
}

internal fun validateOutlineDraft(numberText: String, title: String): Result<Pair<Int, String>> {
    val number = numberText.trim().toIntOrNull()
    if (number == null || number !in 1..999) {
        return Result.failure(IllegalArgumentException("Enter an outline number from 1 to 999."))
    }
    val cleanTitle = title.trim()
    if (cleanTitle.isEmpty()) {
        return Result.failure(IllegalArgumentException("Enter the outline title."))
    }
    if (cleanTitle.codePointCount(0, cleanTitle.length) > 200) {
        return Result.failure(IllegalArgumentException("The outline title can be up to 200 characters."))
    }
    return Result.success(number to cleanTitle)
}

internal fun validateVisitingSpeakerDraft(
    name: String,
    congregation: String,
    contact: String,
): String? = when {
    name.trim().isEmpty() -> "Enter the visiting speaker’s name."
    name.trim().codePointCount(0, name.trim().length) > 120 -> "The speaker’s name can be up to 120 characters."
    congregation.trim().isEmpty() -> "Enter the speaker’s congregation."
    congregation.trim().codePointCount(0, congregation.trim().length) > 120 -> "The congregation can be up to 120 characters."
    contact.trim().codePointCount(0, contact.trim().length) > 200 -> "Contact details can be up to 200 characters."
    else -> null
}

internal data class ValidatedAutoFill(
    val startDate: String,
    val weeks: Int,
    val repeatGap: Int,
)

/** Public_Talk_Autofill::MAX_WEEKS. */
internal const val AUTO_FILL_MAX_WEEKS = 26

/** Public_Talk_Autofill::MIN_REPEAT_WEEKS and MAX_REPEAT_WEEKS. */
internal const val AUTO_FILL_MIN_REPEAT_WEEKS = 4
internal const val AUTO_FILL_MAX_REPEAT_WEEKS = 104

/** WordPress's own words (autofill_past) for a start before the congregation's today. */
internal const val AUTO_FILL_PAST_MESSAGE = "Auto-fill starts today or later."

internal fun validateAutoFillDraft(
    startDate: LocalDate?,
    weeksText: String,
    repeatGapText: String,
    today: LocalDate,
): Result<ValidatedAutoFill> {
    if (startDate == null) {
        return Result.failure(IllegalArgumentException("Choose a start date on the calendar."))
    }
    if (startDate.isBefore(today)) {
        return Result.failure(IllegalArgumentException(AUTO_FILL_PAST_MESSAGE))
    }
    val weeks = weeksText.trim().toIntOrNull()
    if (weeks == null || weeks !in 1..AUTO_FILL_MAX_WEEKS) {
        return Result.failure(IllegalArgumentException("Weeks must be a number from 1 to $AUTO_FILL_MAX_WEEKS."))
    }
    val repeatGap = repeatGapText.trim().toIntOrNull()
    if (repeatGap == null || repeatGap !in AUTO_FILL_MIN_REPEAT_WEEKS..AUTO_FILL_MAX_REPEAT_WEEKS) {
        return Result.failure(
            IllegalArgumentException(
                "Repeat gap must be a number from $AUTO_FILL_MIN_REPEAT_WEEKS to $AUTO_FILL_MAX_REPEAT_WEEKS weeks.",
            ),
        )
    }
    return Result.success(ValidatedAutoFill(startDate = startDate.toString(), weeks = weeks, repeatGap = repeatGap))
}

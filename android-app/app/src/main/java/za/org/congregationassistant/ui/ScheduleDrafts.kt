package za.org.congregationassistant.ui

import java.time.LocalDate
import java.time.YearMonth
import java.time.format.DateTimeFormatter
import java.time.format.TextStyle
import java.util.Locale
import za.org.congregationassistant.data.ApiException
import za.org.congregationassistant.data.DRAFT_CHANGED_CODE
import za.org.congregationassistant.data.DraftKind
import za.org.congregationassistant.data.DraftProblem
import za.org.congregationassistant.data.NOTHING_TO_PUBLISH_CODE
import za.org.congregationassistant.data.OfflineFollowUpPick
import za.org.congregationassistant.data.Schedule
import za.org.congregationassistant.data.ScheduleDraft
import za.org.congregationassistant.data.ScheduleDraftDetail
import za.org.congregationassistant.data.ScheduleDraftPick

// Schedules that stay a draft until they are published: the words for them, which WordPress and
// the web app have too (contracts/fixtures/mobile-schedule-drafts-v1.json), and the Publish dialog.

/** The badge beside a name that waits to be published. */
internal const val DRAFT_LABEL = "Draft"

/** What an empty place says to those who are sent no name that waits. */
internal const val NOT_PUBLISHED_TEXT = "Not published yet"

/** The first line of a copied or shared text with such a name in it; WordPress's own exports have the same. */
internal const val DRAFT_TEXT_LINE = "Draft, not published yet"

/** What auto-fill chooses always waits, in a published month too. */
internal const val AUTO_FILL_DRAFT_TEXT = "The names stay a draft until you publish them."

/** What replacing earlier auto-filled talks does at once, when WordPress keeps drafts. */
internal const val REPLACED_TALKS_TEXT =
    "A speaker whose published talk goes to somebody else is told now. The new speaker waits until you publish."

internal const val DRAFT_CHANGED_TEXT = "The draft changed. Look at it again."
internal const val PUBLISHED_ALREADY_TEXT = "It was published already."
internal const val DRAFT_ARCHIVED_TEXT = "This month is archived. Restore it in WordPress before you publish it."

/** Publishing got no answer, and WordPress could not be asked what came of it. */
internal const val PUBLISH_UNCERTAIN_TEXT =
    "WordPress did not answer, so it is not certain that this was published. Check your connection and try again."

/** "midweek schedule", as in "Publish the midweek schedule for January 2030?". */
internal val DraftKind.scheduleName: String
    get() = when (this) {
        DraftKind.MIDWEEK -> "midweek schedule"
        DraftKind.SUPPORT -> "support roster"
        DraftKind.SERVICE -> "field service schedule"
        DraftKind.PUBLIC_TALKS -> "public talks"
    }

/** The scope publishing a month needs: the one that changes the same schedule. */
internal val DraftKind.publishScope: String
    get() = when (this) {
        DraftKind.MIDWEEK -> "schedule:swap"
        DraftKind.SUPPORT -> "support-roster:swap"
        DraftKind.SERVICE -> "service-schedule:swap"
        DraftKind.PUBLIC_TALKS -> "public-talks:swap"
    }

/** The schedules whose months this phone may publish. */
internal fun AppUiState.publishableDrafts(): Set<DraftKind> =
    if (schedule?.drafts == null || !canUseMobileAdminChanges(schedule)) {
        emptySet()
    } else {
        DraftKind.entries.filter { it.publishScope in effectiveScopes() }.toSet()
    }

/** "January 2030". */
internal fun draftMonthLabel(month: YearMonth): String =
    month.format(DateTimeFormatter.ofPattern("MMMM yyyy", Locale.getDefault()))

/** "Support roster — January 2030": identifies a hoisted draft bar by its schedule and month. */
internal fun draftBarTitle(draft: ScheduleDraft): String =
    "${draft.kind.scheduleName.replaceFirstChar(Char::uppercase)} — ${draftMonthLabel(draft.month)}"

/** "Publish the support roster": the title of an urgent draft row on the administrator's Overview. */
internal fun draftNeedTitle(draft: ScheduleDraft): String =
    "Publish the ${draft.kind.scheduleName}"

/** "January 2030: 6 names, the first is tomorrow": the subtitle of an urgent draft row on Overview. */
internal fun draftNeedLine(draft: ScheduleDraft, today: LocalDate?): String {
    val first = firstDraftDateText(draft, today)
        ?.removeSuffix(".")
        ?.replaceFirstChar(Char::lowercase)
    val count = namesCount(draft.waiting)
    val summary = "${draftMonthLabel(draft.month)}: $count"
    return if (first == null) summary else "$summary, $first"
}

private fun namesCount(count: Int): String = if (count == 1) "1 name" else "$count names"

/** What a schedule says about one of its months, to whoever plans it. */
internal data class DraftBarText(
    val message: String,
    /** "Publish January…"; null while no name waits. */
    val button: String?,
    /** What a screen reader says for the button: a week can have one for each of the four schedules. */
    val buttonLabel: String?,
    /** The month has names that wait and its first meeting is near. */
    val urgent: Boolean,
)

/** The bar over a month of one schedule; null for a published month without names that wait. */
internal fun draftBarText(draft: ScheduleDraft, today: LocalDate?): DraftBarText? {
    val month = draftMonthLabel(draft.month)
    val waits = draft.waiting > 0
    val message = when {
        draft.published && !waits -> return null
        draft.published -> "${namesCount(draft.waiting)} in $month ${if (draft.waiting == 1) "waits" else "wait"} to be published."
        waits -> "$month is not published yet. " +
            "${namesCount(draft.waiting)} ${if (draft.waiting == 1) "is" else "are"} hidden from publishers."
        else -> "$month is not published yet. Names you choose stay hidden until you publish."
    }
    val monthName = draft.month.month.getDisplayName(TextStyle.FULL_STANDALONE, Locale.getDefault())
    return DraftBarText(
        message = listOfNotNull(message, firstDraftDateText(draft, today).takeIf { draft.urgent && waits }).joinToString(" "),
        button = when {
            !waits -> null
            draft.published -> "Publish ${namesCount(draft.waiting)}…"
            else -> "Publish $monthName…"
        },
        buttonLabel = if (waits) "Publish the ${draft.kind.scheduleName} for $month" else null,
        urgent = draft.urgent && waits,
    )
}

/** "The first is on Tuesday 15 January.", by the congregation's [today]; null when none is to come. */
internal fun firstDraftDateText(draft: ScheduleDraft, today: LocalDate?): String? {
    val first = draft.firstDate ?: return null
    return when {
        today != null && first < today -> null
        first == today -> "The first is today."
        first == today?.plusDays(1) -> "The first is tomorrow."
        else -> "The first is on ${first.format(DateTimeFormatter.ofPattern("EEEE d MMMM", Locale.getDefault()))}."
    }
}

/** The drafts whose first meeting is near, soonest first: what the Overview of whoever plans them tells of. */
internal fun Schedule.urgentDrafts(today: LocalDate): List<ScheduleDraft> = drafts.orEmpty()
    .filter { draft -> draft.urgent && draft.waiting > 0 && draft.firstDate?.isBefore(today) == false }
    .sortedWith(compareBy({ it.firstDate }, ScheduleDraft::kind))

/** [text] with a line on top that says it is a draft, when a name in it waits; WordPress may have said so itself. */
internal fun draftMarkedText(text: String, waits: Boolean): String =
    if (!waits || DRAFT_TEXT_LINE in text) text else "$DRAFT_TEXT_LINE\n\n$text"

// ---- Publishing a month ----------------------------------------------------------------

/** What the dialog shows once the month is published, when somebody in it has no app. */
data class PublishedDraftHandoff(
    val told: Int,
    val withoutApp: Int,
    val offlineGroups: List<OfflineFollowUpGroup>,
    val copyText: String,
)

/** One conflicted pick surfaced in the "Needs a look" callout. */
internal data class PublishConflictItem(
    val date: LocalDate,
    val dateLabel: String,
    val name: String,
    val role: String,
    val reason: String,
    val summary: String,
)

/** Somebody without the app, with all their dates and parts in one line. */
data class OfflineFollowUpGroup(
    val name: String,
    val line: String,
)

/** The Publish dialog: one month of one schedule, with every name that becomes visible. */
data class ScheduleDraftUiState(
    val kind: DraftKind,
    val month: YearMonth,
    val loading: Boolean = true,
    /** What WordPress sent last; its token goes with Publish, so nothing is published that was not shown. */
    val detail: ScheduleDraftDetail? = null,
    val error: String? = null,
    /** The draft changed since it was shown, so the list has to be looked at again. */
    val changed: Boolean = false,
    val publishing: Boolean = false,
    /** The month is published, and these people still have to be told; null until then. */
    val publishedHandoff: PublishedDraftHandoff? = null,
) {
    /** Nothing is sent before the names have been shown, nor twice. */
    val canPublish: Boolean
        get() = !loading && !publishing && publishedHandoff == null && detail != null && !detail.archived && detail.picks.isNotEmpty()
}

private fun draftShortDate(date: LocalDate): String =
    date.format(DateTimeFormatter.ofPattern("EEE d MMM", Locale.getDefault()))

/** Every pick flagged with a conflict (away or left), in chronological order. */
internal fun publishConflictItems(picks: List<ScheduleDraftPick>): List<PublishConflictItem> =
    picks.mapNotNull { pick ->
        val problem = pick.problem ?: return@mapNotNull null
        val name = pick.name.ifEmpty { "Nobody chosen yet" }
        val role = if (pick.context.isEmpty()) pick.label else "${pick.label} (${pick.context})"
        val dateLabel = draftShortDate(pick.date)
        PublishConflictItem(
            date = pick.date,
            dateLabel = dateLabel,
            name = name,
            role = role,
            reason = draftProblemText(problem),
            summary = "$dateLabel · $name — $role",
        )
    }

/** What to tell each of the people without the app, one line for each person, who has a part first standing first. */
internal fun offlineFollowUpGroups(items: List<OfflineFollowUpPick>): List<OfflineFollowUpGroup> {
    val byPerson = LinkedHashMap<String, Pair<String, MutableList<String>>>()
    items.forEach { item ->
        val name = item.name.ifEmpty { "Nobody chosen yet" }
        val key = item.participantId?.let { "id:$it" } ?: "name:$name"
        val role = if (item.context.isEmpty()) item.label else "${item.label} (${item.context})"
        val part = "${draftShortDate(item.date)} ($role)"
        val bucket = byPerson.getOrPut(key) { name to mutableListOf() }
        bucket.second.add(part)
    }
    return byPerson.values.map { (name, parts) ->
        OfflineFollowUpGroup(name = name, line = "$name — ${parts.joinToString(", ")}")
    }
}

/** The same as a text to copy or share. */
internal fun formatOfflineFollowUpText(groups: List<OfflineFollowUpGroup>): String =
    groups.joinToString("\n") { it.line }

/** Notice count sentence shown inside the post-publish handoff view. */
internal fun publishedHandoffSummary(told: Int): String = when (told) {
    0 -> "Everyone can see these names. Nobody gets a notice."
    1 -> "1 person gets a notice, and everyone can see these names."
    else -> "$told people get a notice, and everyone can see these names."
}

/** "Publish the support roster for January 2030?" */
internal fun publishDraftTitle(kind: DraftKind, month: YearMonth): String =
    "Publish the ${kind.scheduleName} for ${draftMonthLabel(month)}?"

/** "12 people will get a notice, and everyone will see these names." */
internal fun publishDraftSummary(detail: ScheduleDraftDetail): String {
    val seen = if (detail.picks.size == 1) "this name" else "these names"
    return when (val people = maxOf(0, detail.draft.people - detail.withoutApp)) {
        0 -> "Everyone will see $seen. Nobody gets a notice."
        1 -> "1 person will get a notice, and everyone will see $seen."
        else -> "$people people will get a notice, and everyone will see $seen."
    }
}

/** "3 people don’t use the app: tell them yourself."; null when everybody does. */
internal fun publishDraftWithoutApp(detail: ScheduleDraftDetail): String? = when (val count = detail.withoutApp) {
    0 -> null
    1 -> "1 person doesn’t use the app: tell them yourself."
    else -> "$count people don’t use the app: tell them yourself."
}

/** "2 names need a look."; null when none does. */
internal fun publishDraftProblems(detail: ScheduleDraftDetail): String? =
    when (val count = detail.picks.count { it.problem != null }) {
        0 -> null
        1 -> "1 name needs a look."
        else -> "$count names need a look."
    }

/** "Robin Example — Welcome attendant", with the part or the talk behind it. A talk may wait without a speaker. */
internal fun draftPickLine(pick: ScheduleDraftPick): String {
    val part = "${pick.name.ifEmpty { "Nobody chosen yet" }} — ${pick.label}"
    return if (pick.context.isEmpty()) part else "$part (${pick.context})"
}

internal fun draftProblemText(problem: DraftProblem): String = when (problem) {
    DraftProblem.AWAY -> "Away on this date"
    DraftProblem.LEFT -> "No longer in the congregation"
}

internal const val DRAFT_NO_APP_TEXT = "No app"
internal const val DRAFT_NOT_HELD_TEXT = "No meeting on this date: nobody is told."
internal const val DRAFT_NO_WAY_BACK_TEXT = "You can’t go back to a draft afterwards."

/** What the screen says once a month is published. */
internal fun draftPublishedNotice(told: Int): String = when (told) {
    0 -> "Published."
    1 -> "Published. 1 person gets a notice."
    else -> "Published. $told people get a notice."
}

/** What a refused or unanswered Publish leads to. */
internal enum class PublishDraftFailure {
    /** The draft changed since it was shown: the new list is read and shown. */
    CHANGED,

    /** Somebody else published it: the schedule is read again. */
    PUBLISHED_ALREADY,

    /** No answer, or a failure on the way: WordPress is asked what came of it. */
    UNCERTAIN,

    /** WordPress said no, or nothing left the phone. */
    REFUSED,
}

internal fun publishDraftFailure(error: Throwable): PublishDraftFailure = when {
    error is ApiException && error.code == DRAFT_CHANGED_CODE -> PublishDraftFailure.CHANGED
    error is ApiException && error.code == NOTHING_TO_PUBLISH_CODE -> PublishDraftFailure.PUBLISHED_ALREADY
    error.mayHaveBeenSaved() -> PublishDraftFailure.UNCERTAIN
    else -> PublishDraftFailure.REFUSED
}

/** Whether [detail], read after an unanswered Publish, says that it went through: no name of the month waits any more. */
internal fun wentThrough(detail: ScheduleDraftDetail): Boolean = detail.draft.published && detail.picks.isEmpty()

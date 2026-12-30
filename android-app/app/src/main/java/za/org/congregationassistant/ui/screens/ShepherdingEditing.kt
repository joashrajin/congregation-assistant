package za.org.congregationassistant.ui.screens

import java.text.Collator
import java.time.LocalDate
import java.util.Locale
import za.org.congregationassistant.data.Appointment
import za.org.congregationassistant.data.Clearable
import za.org.congregationassistant.data.MAX_SHEPHERDING_HOUSEHOLDS
import za.org.congregationassistant.data.MAX_SHEPHERDING_NOTES_CHARS
import za.org.congregationassistant.data.MAX_SHEPHERDING_VISITORS
import za.org.congregationassistant.data.MIN_SHEPHERDING_VISITORS
import za.org.congregationassistant.data.ShepherdingBundle
import za.org.congregationassistant.data.ShepherdingCall
import za.org.congregationassistant.data.ShepherdingCallSave
import za.org.congregationassistant.data.ShepherdingHousehold
import za.org.congregationassistant.data.ShepherdingStatus
import za.org.congregationassistant.ui.SHEPHERDING_DATE_REQUIRED_MESSAGE
import za.org.congregationassistant.ui.SHEPHERDING_DATE_WINDOW_MESSAGE
import za.org.congregationassistant.ui.SHEPHERDING_ELDER_REQUIRED_MESSAGE
import za.org.congregationassistant.ui.SHEPHERDING_TWO_VISITORS_MESSAGE
import za.org.congregationassistant.ui.shepherdingRange

/** What the shepherding call editor holds before it becomes a save. */
internal data class ShepherdingDraft(
    val dateTbd: Boolean = false,
    /** The date shown when Date TBD is not ticked; kept while it is, so unticking brings it back. */
    val visitDate: String?,
    val householdIds: List<String>,
    val status: ShepherdingStatus,
    /** In the order they were ticked. */
    val visitorIds: List<String>,
    val notes: String,
)

internal fun ShepherdingCall.draft(): ShepherdingDraft = ShepherdingDraft(
    dateTbd = visitDate == null,
    visitDate = visitDate,
    householdIds = households.map { it.participantId }.ifEmpty {
        listOfNotNull(householdParticipantId.takeIf(String::isNotEmpty))
    },
    status = status,
    visitorIds = visitors.map { it.participantId },
    notes = notes.orEmpty(),
)

/** What an open call editor started from: the call's [draft] at [rowVersion]. */
internal data class ShepherdingEditBase(val draft: ShepherdingDraft, val rowVersion: Int)

internal fun ShepherdingCall.editBase(): ShepherdingEditBase = ShepherdingEditBase(draft(), rowVersion)

private fun ShepherdingDraft.effectiveVisitDate(): String? = if (dateTbd) null else visitDate

/**
 * The draft with Date TBD ticked or unticked. Ticking keeps the date; unticking shows the date
 * the draft last had, else the call's [stored] date, else [today], so a call is never moved to
 * today by a tick and untick.
 */
internal fun ShepherdingDraft.withDateTbd(tbd: Boolean, stored: ShepherdingDraft?, today: String): ShepherdingDraft =
    if (tbd) {
        copy(dateTbd = true)
    } else {
        copy(dateTbd = false, visitDate = visitDate ?: stored?.visitDate ?: today)
    }

/** Whether the draft says the same as [other], as a save reads both (sets in any order). */
internal fun ShepherdingDraft.sameAs(other: ShepherdingDraft): Boolean =
    dateTbd == other.dateTbd &&
        effectiveVisitDate() == other.effectiveVisitDate() &&
        householdIds.toSet() == other.householdIds.toSet() &&
        status == other.status &&
        visitorIds.toSet() == other.visitorIds.toSet() &&
        notes.trim() == other.notes.trim()

/**
 * The draft once the call it edits was changed by someone else meanwhile, from [opened] to
 * [now]: what the person changed stays as typed, everything else takes the newer value.
 */
internal fun ShepherdingDraft.rebasedOnto(opened: ShepherdingDraft, now: ShepherdingDraft): ShepherdingDraft {
    val dateUnchanged = dateTbd == opened.dateTbd && effectiveVisitDate() == opened.effectiveVisitDate()
    return ShepherdingDraft(
        dateTbd = if (dateUnchanged) now.dateTbd else dateTbd,
        visitDate = if (dateUnchanged) now.visitDate else visitDate,
        householdIds = if (householdIds.toSet() == opened.householdIds.toSet()) now.householdIds else householdIds,
        status = if (status == opened.status) now.status else status,
        visitorIds = if (visitorIds.toSet() == opened.visitorIds.toSet()) now.visitorIds else visitorIds,
        notes = if (notes.trim() == opened.notes.trim()) now.notes else notes,
    )
}

/**
 * The visit dates the editor offers: a year back to 180 days ahead of the congregation's today,
 * as WordPress takes them, and within the dates loaded, so the call stays in the list.
 */
internal fun shepherdingDateWindow(bundle: ShepherdingBundle): ClosedRange<LocalDate> {
    val today = parseScheduleDateOrNull(bundle.today) ?: LocalDate.now()
    val (earliest, latest) = shepherdingRange(today)
    val from = parseScheduleDateOrNull(bundle.from)?.let { maxOf(it, earliest) } ?: earliest
    val to = parseScheduleDateOrNull(bundle.to)?.let { minOf(it, latest) } ?: latest
    return from..maxOf(from, to)
}

internal val NEW_SHEPHERDING_DRAFT = ShepherdingDraft(
    dateTbd = false,
    visitDate = null,
    householdIds = emptyList(),
    status = ShepherdingStatus.PLANNED,
    visitorIds = emptyList(),
    notes = "",
)

/** A new call, with [publisherId] already ticked when it is started from the last visits. */
internal fun newShepherdingDraft(publisherId: String?): ShepherdingDraft =
    NEW_SHEPHERDING_DRAFT.copy(householdIds = listOfNotNull(publisherId))

internal const val CHOOSE_VISIT_DATE_MESSAGE = "Choose the date of the visit or tick Date TBD."
internal const val CHOOSE_HOUSEHOLD_MESSAGE = "Choose at least one publisher or family to visit."
internal const val CHOOSE_VISITOR_MESSAGE = SHEPHERDING_TWO_VISITORS_MESSAGE
internal const val HOUSEHOLD_AMONG_VISITORS_MESSAGE = "A publisher visited can't also be one of the brothers going."

/** Display text for a visit date or Date TBD. */
internal fun shepherdingDateLabel(visitDate: String?): String =
    visitDate?.let(::friendlyDate) ?: "Date TBD"

/**
 * Each visitor's appointment: as the bundle lists him now, or as the call stored him when
 * he is no longer listed.
 */
internal fun visitorAppointments(bundle: ShepherdingBundle?, call: ShepherdingCall?): Map<String, Appointment?> =
    call?.visitors.orEmpty().associate { it.participantId to it.appointment } +
        bundle?.visitors.orEmpty().associate { it.id to it.appointment }

/**
 * The first problem with the draft, or null; [opened] is what an editor of a stored call
 * started from. As WordPress checks them: the two visitors on create or whenever the visitor
 * list changes; the elder among them also whenever the date changes, Date TBD included; a
 * historical call can still be marked done. A call with no date is only planned or postponed.
 */
internal fun ShepherdingDraft.problem(
    appointments: Map<String, Appointment?>,
    opened: ShepherdingDraft? = null,
    window: ClosedRange<LocalDate>? = null,
): String? {
    val effectiveDate = effectiveVisitDate()
    val openedEffectiveDate = opened?.effectiveVisitDate()
    val dateChanged = opened == null || effectiveDate != openedEffectiveDate
    val visitorsChanged = opened == null || visitorIds.toSet() != opened.visitorIds.toSet()
    val visitorsOrDateChanged = visitorsChanged || dateChanged
    val date = effectiveDate?.let(::parseScheduleDateOrNull)
    return when {
        !dateTbd && visitDate == null -> CHOOSE_VISIT_DATE_MESSAGE
        !dateTbd && dateChanged && window != null && (date == null || date !in window) -> SHEPHERDING_DATE_WINDOW_MESSAGE
        dateTbd && (status == ShepherdingStatus.COMPLETED || status == ShepherdingStatus.CANCELLED) ->
            SHEPHERDING_DATE_REQUIRED_MESSAGE
        householdIds.isEmpty() -> CHOOSE_HOUSEHOLD_MESSAGE
        householdIds.size > MAX_SHEPHERDING_HOUSEHOLDS -> "Choose up to $MAX_SHEPHERDING_HOUSEHOLDS publishers."
        visitorsChanged && visitorIds.size !in MIN_SHEPHERDING_VISITORS..MAX_SHEPHERDING_VISITORS -> CHOOSE_VISITOR_MESSAGE
        householdIds.any { it in visitorIds } -> HOUSEHOLD_AMONG_VISITORS_MESSAGE
        visitorsOrDateChanged && visitorIds.none { appointments[it] == Appointment.ELDER } -> SHEPHERDING_ELDER_REQUIRED_MESSAGE
        notes.trim().let { it.codePointCount(0, it.length) } > MAX_SHEPHERDING_NOTES_CHARS ->
            "The notes can be up to $MAX_SHEPHERDING_NOTES_CHARS characters."
        else -> null
    }
}

/**
 * The save for a new call ([original] null), or for what changed from what the editor
 * [opened] with: only those keys, at that version. Success with null: nothing changed.
 */
internal fun ShepherdingDraft.save(
    original: ShepherdingCall?,
    appointments: Map<String, Appointment?>,
    opened: ShepherdingEditBase? = original?.editBase(),
    window: ClosedRange<LocalDate>? = null,
): Result<ShepherdingCallSave?> {
    problem(appointments, opened?.draft, window)?.let { return Result.failure(IllegalArgumentException(it)) }
    val text = notes.trim()
    val effectiveDate = effectiveVisitDate()
    if (original == null || opened == null) {
        return Result.success(
            ShepherdingCallSave(
                visitDate = Clearable(effectiveDate),
                householdParticipantIds = householdIds,
                status = status,
                visitorParticipantIds = visitorIds,
                notes = Clearable(text),
            ),
        )
    }
    val stored = opened.draft
    val storedEffectiveDate = stored.effectiveVisitDate()
    val save = ShepherdingCallSave(
        id = original.id,
        rowVersion = opened.rowVersion,
        visitDate = if (effectiveDate != storedEffectiveDate) Clearable(effectiveDate) else null,
        householdParticipantIds = householdIds.takeIf { it.toSet() != stored.householdIds.toSet() },
        status = status.takeIf { it != stored.status },
        visitorParticipantIds = visitorIds.takeIf { it.toSet() != stored.visitorIds.toSet() },
        notes = if (text == stored.notes.trim()) null else Clearable(text.ifEmpty { null }),
    )
    val nothing = save.visitDate == null && save.householdParticipantIds == null &&
        save.householdParticipantId == null && save.status == null &&
        save.visitorParticipantIds == null && save.notes == null
    return Result.success(save.takeUnless { nothing })
}

/** Marking a call done: its status alone, at the version shown. */
internal fun markDoneSave(call: ShepherdingCall): ShepherdingCallSave =
    ShepherdingCallSave(id = call.id, rowVersion = call.rowVersion, status = ShepherdingStatus.COMPLETED)

/** Which calls the list shows. */
internal enum class ShepherdingFilter(val label: String) {
    UPCOMING("Upcoming"),
    COMPLETED("Completed"),
    PAST("Past"),
    ALL("All"),
}

/**
 * The calls [filter] shows: Date TBD first then soonest for Upcoming/All (excluding Completed from Upcoming),
 * and latest first for Completed and Past.
 */
internal fun shepherdingCallsShown(calls: List<ShepherdingCall>, today: LocalDate, filter: ShepherdingFilter): List<ShepherdingCall> {
    val parsed = calls.mapNotNull { call ->
        val date = call.visitDate?.let(::parseScheduleDateOrNull)
        if (call.visitDate != null && date == null) null else call to date
    }
    val ascendingWithTbd = compareBy<Pair<ShepherdingCall, LocalDate?>> { it.second != null }
        .thenBy { it.second }
        .thenBy { it.first.id }
    val descendingLatest = compareByDescending<Pair<ShepherdingCall, LocalDate?>> { it.second }
        .thenBy { it.first.id }
    return when (filter) {
        ShepherdingFilter.UPCOMING -> parsed.filter {
            it.first.status != ShepherdingStatus.COMPLETED && (it.second == null || !it.second!!.isBefore(today))
        }.sortedWith(ascendingWithTbd)
        ShepherdingFilter.COMPLETED -> parsed.filter { it.first.status == ShepherdingStatus.COMPLETED }
            .sortedWith(descendingLatest)
        ShepherdingFilter.PAST -> parsed.filter { it.second != null && it.second!!.isBefore(today) }
            .sortedWith(descendingLatest)
        ShepherdingFilter.ALL -> parsed.sortedWith(ascendingWithTbd)
    }.map { it.first }
}

/** One publisher row in the visited checklist (possibly stored-only if no longer listed). */
internal data class ShepherdingHouseholdEntry(
    val id: String,
    val displayName: String,
    val firstName: String,
    val lastName: String,
    val groupName: String?,
    val familyId: String?,
    val familyName: String?,
    val storedOnly: Boolean = false,
)

/** A standalone publisher or a surname/Emergency-family group in the visited checklist. */
internal sealed interface ShepherdingHouseholdSection {
    data class FamilyGroup(
        val key: String,
        val label: String,
        val members: List<ShepherdingHouseholdEntry>,
    ) : ShepherdingHouseholdSection

    data class Single(val entry: ShepherdingHouseholdEntry) : ShepherdingHouseholdSection
}

private fun shepherdingSurname(entry: ShepherdingHouseholdEntry): String {
    if (entry.lastName.isNotBlank()) return entry.lastName.trim()
    val parts = entry.displayName.trim().split(Regex("\\s+")).filter { it.isNotEmpty() }
    return if (parts.size > 1) parts.last() else parts.firstOrNull().orEmpty()
}

private fun shepherdingFirstName(entry: ShepherdingHouseholdEntry): String =
    entry.firstName.trim().ifEmpty { entry.displayName.trim() }

private fun compareHouseholdEntries(
    left: ShepherdingHouseholdEntry,
    right: ShepherdingHouseholdEntry,
    collator: Collator,
): Int {
    val lastCmp = collator.compare(shepherdingSurname(left), shepherdingSurname(right))
    if (lastCmp != 0) return lastCmp
    val firstCmp = collator.compare(shepherdingFirstName(left), shepherdingFirstName(right))
    if (firstCmp != 0) return firstCmp
    val nameCmp = collator.compare(left.displayName, right.displayName)
    if (nameCmp != 0) return nameCmp
    return left.id.compareTo(right.id)
}

/**
 * Group publishers by Emergency family ([ShepherdingHousehold.familyId]) or shared unlinked
 * surname (2+ people), sorted by surname then first name. Stored publishers not currently
 * listed are preserved as standalone "(not eligible now)" rows.
 */
internal fun groupShepherdingHouseholds(
    offered: List<ShepherdingHousehold>,
    call: ShepherdingCall? = null,
): List<ShepherdingHouseholdSection> {
    val entries = mutableListOf<ShepherdingHouseholdEntry>()
    val seen = mutableSetOf<String>()
    for (h in offered) {
        if (!seen.add(h.id)) continue
        entries += ShepherdingHouseholdEntry(
            id = h.id,
            displayName = h.displayName,
            firstName = h.firstName,
            lastName = h.lastName,
            groupName = h.groupName,
            familyId = h.familyId,
            familyName = h.familyName,
            storedOnly = false,
        )
    }
    for (stored in call?.households.orEmpty()) {
        if (!seen.add(stored.participantId)) continue
        entries += ShepherdingHouseholdEntry(
            id = stored.participantId,
            displayName = stored.name,
            firstName = "",
            lastName = "",
            groupName = null,
            familyId = null,
            familyName = null,
            storedOnly = true,
        )
    }
    val collator = Collator.getInstance(Locale.getDefault()).apply { strength = Collator.PRIMARY }
    entries.sortWith { left, right -> compareHouseholdEntries(left, right, collator) }

    val unlinkedSurnameCounts = mutableMapOf<String, Int>()
    for (entry in entries) {
        if (entry.storedOnly || entry.familyId != null) continue
        val key = shepherdingSurname(entry).trim().lowercase(Locale.ROOT)
        if (key.isEmpty()) continue
        unlinkedSurnameCounts[key] = (unlinkedSurnameCounts[key] ?: 0) + 1
    }

    val buckets = linkedMapOf<String, MutableList<ShepherdingHouseholdEntry>>()
    val labels = mutableMapOf<String, String>()
    val firstEntries = mutableMapOf<String, ShepherdingHouseholdEntry>()
    val sections = mutableListOf<Pair<ShepherdingHouseholdEntry, ShepherdingHouseholdSection?>>()

    for (entry in entries) {
        val surname = shepherdingSurname(entry)
        val surnameKey = surname.trim().lowercase(Locale.ROOT)
        val groupKey: String?
        val groupLabel: String?
        when {
            entry.familyId != null -> {
                groupKey = "family:${entry.familyId}"
                groupLabel = entry.familyName?.takeIf(String::isNotBlank) ?: "${surname.ifBlank { "Family" }} family"
            }
            !entry.storedOnly && surnameKey.isNotEmpty() && (unlinkedSurnameCounts[surnameKey] ?: 0) >= 2 -> {
                groupKey = "surname:$surnameKey"
                groupLabel = "$surname family"
            }
            else -> {
                groupKey = null
                groupLabel = null
            }
        }
        if (groupKey != null && groupLabel != null) {
            if (groupKey !in buckets) {
                buckets[groupKey] = mutableListOf()
                labels[groupKey] = groupLabel
                firstEntries[groupKey] = entry
            }
            buckets.getValue(groupKey) += entry
        } else {
            sections += entry to ShepherdingHouseholdSection.Single(entry)
        }
    }
    for ((key, members) in buckets) {
        sections += firstEntries.getValue(key) to ShepherdingHouseholdSection.FamilyGroup(
            key = key,
            label = labels.getValue(key),
            members = members.toList(),
        )
    }
    return sections
        .sortedWith { left, right -> compareHouseholdEntries(left.first, right.first, collator) }
        .mapNotNull { it.second }
}

/** Publishers whose name, group or family holds every word typed. */
internal fun filterHouseholds(households: List<ShepherdingHousehold>, query: String): List<ShepherdingHousehold> {
    val words = searchWords(query)
    if (words.isEmpty()) return households
    return households.filter { household ->
        "${household.displayName} ${household.groupName.orEmpty()} ${household.familyName.orEmpty()}"
            .lowercase(Locale.ROOT)
            .let { text -> words.all(text::contains) }
    }
}

/** Filters household sections while keeping ticked publishers visible. */
internal fun filterHouseholdSections(
    sections: List<ShepherdingHouseholdSection>,
    query: String,
    chosenIds: Set<String>,
): List<ShepherdingHouseholdSection> {
    val words = searchWords(query)
    if (words.isEmpty()) return sections
    fun matches(text: String): Boolean = text.lowercase(Locale.ROOT).let { clean -> words.all(clean::contains) }
    val out = mutableListOf<ShepherdingHouseholdSection>()
    for (section in sections) {
        when (section) {
            is ShepherdingHouseholdSection.Single -> {
                val e = section.entry
                val hay = "${e.displayName} ${e.groupName.orEmpty()} ${e.familyName.orEmpty()}"
                if (e.id in chosenIds || matches(hay)) out += section
            }
            is ShepherdingHouseholdSection.FamilyGroup -> {
                if (matches(section.label)) {
                    out += section
                } else {
                    val matched = section.members.filter { e ->
                        val hay = "${e.displayName} ${e.groupName.orEmpty()} ${section.label}"
                        e.id in chosenIds || matches(hay)
                    }
                    if (matched.isNotEmpty()) {
                        out += section.copy(members = matched)
                    }
                }
            }
        }
    }
    return out
}

/** How many publishers the unsearched list shows at once; typing narrows any congregation. */
internal const val MAX_HOUSEHOLDS_SHOWN = 30

/**
 * Returns visible household sections for the editor: when [query] is blank, always keeps
 * any chosen publisher or family group visible before showing up to [limit] remaining sections.
 */
internal fun visibleHouseholdSections(
    sections: List<ShepherdingHouseholdSection>,
    query: String,
    chosenIds: Set<String>,
    limit: Int = MAX_HOUSEHOLDS_SHOWN,
): List<ShepherdingHouseholdSection> {
    if (query.isNotBlank()) return filterHouseholdSections(sections, query, chosenIds)
    val chosenSections = sections.filter { section ->
        when (section) {
            is ShepherdingHouseholdSection.Single -> section.entry.id in chosenIds
            is ShepherdingHouseholdSection.FamilyGroup -> section.members.any { it.id in chosenIds }
        }
    }
    val remaining = sections.filterNot { it in chosenSections }.take(limit)
    return chosenSections + remaining
}

/** "Alan Elder and Ben Servant", or "Alan Elder, Ben Servant and Carl Elder". */
internal fun namesSentence(names: List<String>): String = when (names.size) {
    0 -> ""
    1 -> names.single()
    else -> names.dropLast(1).joinToString(", ") + " and " + names.last()
}

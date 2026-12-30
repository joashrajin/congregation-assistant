package za.org.congregationassistant.ui

import java.time.Instant
import java.time.LocalDateTime
import java.time.ZoneId
import java.time.temporal.ChronoUnit
import za.org.congregationassistant.data.ApiException
import za.org.congregationassistant.data.DeviceProfile
import za.org.congregationassistant.data.OwnAssignments
import za.org.congregationassistant.data.OwnWitnessingShift
import za.org.congregationassistant.data.PublicWitnessingBundle
import za.org.congregationassistant.data.PublicWitnessingShift
import za.org.congregationassistant.data.WITNESSING_AWAY_CODE
import za.org.congregationassistant.data.WITNESSING_NOT_APPROVED_CODE
import za.org.congregationassistant.data.WitnessingShiftKey

/** Which shifts the Public witnessing page shows. */
internal enum class PublicWitnessingFilter(val label: String) {
    ALL("All"),
    FREE("Free places"),
    MINE("My shifts"),
}

/** What the page asks before it sends anything. */
sealed interface WitnessingQuestion {
    val key: WitnessingShiftKey

    /** The publisher's away dates include the shift's day. */
    data class BookWhileAway(override val key: WitnessingShiftKey) : WitnessingQuestion

    data class Cancel(override val key: WitnessingShiftKey) : WitnessingQuestion
}

/** More > Public witnessing, for a publisher approved for it. */
data class PublicWitnessingUiState(
    val bundle: PublicWitnessingBundle? = null,
    val loading: Boolean = false,
    val loadError: String? = null,
    val question: WitnessingQuestion? = null,
    /** The shift whose booking or cancellation is on its way. */
    val busy: WitnessingShiftKey? = null,
)

internal fun witnessingShiftsShown(
    shifts: List<PublicWitnessingShift>,
    filter: PublicWitnessingFilter,
): List<PublicWitnessingShift> = when (filter) {
    PublicWitnessingFilter.ALL -> shifts
    PublicWitnessingFilter.FREE -> shifts.filter { it.canBook }
    PublicWitnessingFilter.MINE -> shifts.filter { it.booked }
}

/** What follows a booking or cancellation WordPress did not accept. */
internal enum class WitnessingRefusal {
    /** Ask whether to book during the away dates. */
    ASK_ABOUT_AWAY,

    /** No longer approved: the page ends. */
    END,

    /** The list on screen is out of date: say why and read it again. */
    RELOAD,

    /** Say why. */
    SAY,
}

internal fun witnessingRefusal(failure: Throwable): WitnessingRefusal {
    val answer = failure as? ApiException ?: return WitnessingRefusal.SAY
    return when {
        answer.code == WITNESSING_AWAY_CODE -> WitnessingRefusal.ASK_ABOUT_AWAY
        answer.code == WITNESSING_NOT_APPROVED_CODE || answer.refusesTheScreen() -> WitnessingRefusal.END
        answer.status == 409 || answer.showsOutdatedList() -> WitnessingRefusal.RELOAD
        else -> WitnessingRefusal.SAY
    }
}

internal const val WITNESSING_SHIFT_GONE_MESSAGE = "This shift is no longer there. The list has been refreshed."

/** What a refused booking or cancellation says, or null for the app's usual wording. */
internal fun witnessingProblem(failure: Throwable): String? =
    WITNESSING_SHIFT_GONE_MESSAGE.takeIf { failure is ApiException && failure.errorCode() == "not_found" }

/** "Station Square, Wednesday, 10 April 2030, 09:30–11:00": which shift, in a message. */
internal fun witnessingShiftText(shift: PublicWitnessingShift, dateText: String): String =
    "${shift.locationName}, $dateText, ${shift.startTime}–${shift.endTime}"

/**
 * The publisher's own shifts with one as WordPress has just answered it on the page, so the Overview
 * and More say the same as the page before the assignments are read again. [answer] is null when the
 * shift is no longer there.
 */
internal fun OwnAssignments?.withWitnessingAnswer(key: WitnessingShiftKey, answer: PublicWitnessingShift?): OwnAssignments? {
    this ?: return null
    val booked = answer?.takeIf { it.booked }?.asOwnShift()
    return copy(
        witnessingShifts = witnessingShifts.filterNot { WitnessingShiftKey(it.shiftId, it.date) == key } + listOfNotNull(booked),
    )
}

/** A shift this publisher is booked on, as GET /assignments says it. */
private fun PublicWitnessingShift.asOwnShift() = OwnWitnessingShift(
    shiftId = shiftId,
    date = date,
    startTime = startTime,
    endTime = endTime,
    locationName = locationName,
    locationAddress = locationAddress,
    away = away,
)

/** The assignments with this publisher's shifts as the page has just read them. */
internal fun OwnAssignments.withShiftsOnPage(page: PublicWitnessingBundle): OwnAssignments =
    copy(witnessingShifts = page.shifts.filter { it.booked }.map { it.asOwnShift() })

/** What the page and the assignments say differently about the publisher's own shifts. */
internal data class WitnessingDifference(
    val onlyOnPage: Set<OwnWitnessingShift>,
    val onlyInAssignments: Set<OwnWitnessingShift>,
)

/**
 * How the page's booked shifts differ from the [assignments]' own, or null when they agree or the
 * assignments were never read. WordPress sends both from today for as many days, without the shifts
 * that are over, but not at the same moment: what is over at [siteNow] counts on neither side.
 */
internal fun witnessingDifference(
    page: PublicWitnessingBundle,
    assignments: OwnAssignments?,
    siteNow: LocalDateTime,
): WitnessingDifference? {
    assignments ?: return null
    val now = siteNow.truncatedTo(ChronoUnit.MINUTES).toString()
    fun OwnAssignments.stillToCome() =
        witnessingShifts.filter { it.date >= page.today && "${it.date}T${it.endTime}" > now }.toSet()
    val onPage = assignments.withShiftsOnPage(page).stillToCome()
    val own = assignments.stillToCome()
    return WitnessingDifference(onlyOnPage = onPage - own, onlyInAssignments = own - onPage).takeIf { onPage != own }
}

/**
 * Whether the assignments follow the page and are read again for this difference: not for the one the
 * last such read [left], such as a shift this app can read in one of the two answers only.
 */
internal fun WitnessingDifference?.asksForRead(left: WitnessingDifference?): Boolean = this != null && this != left

/** The time at the congregation, whose dates and times the shifts have. */
internal fun OwnAssignments?.siteTime(now: Instant, phoneZone: ZoneId): LocalDateTime =
    LocalDateTime.ofInstant(now, this?.overview?.timezone?.let { runCatching { ZoneId.of(it) }.getOrNull() } ?: phoneZone)

/**
 * Whether a full load leaves the assignments that are [shown]: a load sent later is shown already, or
 * the publisher's shifts changed after this one was sent, so its own answer may be from before that.
 */
internal fun loadKeepsShownAssignments(shown: OwnAssignments?, scheduleIsOlder: Boolean, shiftsChanged: Boolean): Boolean =
    shown != null && (scheduleIsOlder || shiftsChanged)

/**
 * The assignments shown, after a load that could not read them. Their shifts go when the same load's
 * GET /me, [loadedProfile], says this publisher is no longer approved; when it failed too, all stays.
 */
internal fun OwnAssignments?.afterFailedRead(loadedProfile: DeviceProfile?): OwnAssignments? =
    if (loadedProfile?.publicWitnessing == false) withoutWitnessingShifts() else this

/** How often one read is sent again because the shifts changed while it was on its way. */
internal const val MAX_READS_AFTER_CHANGES = 3

/**
 * The answer of a [read] during which [changes] stayed the same. One the publisher's shifts changed
 * under may be from before that and is asked for again, up to [MAX_READS_AFTER_CHANGES] times in all;
 * null when the read failed or they kept changing.
 */
internal suspend fun <T : Any> readAfterLastChange(changes: () -> Int, read: suspend () -> T?): T? {
    repeat(MAX_READS_AFTER_CHANGES) {
        val before = changes()
        val answer = read()
        if (changes() == before) return answer
    }
    return null
}

/** WordPress no longer counts this publisher as approved: their page and their coming shifts go. */
internal fun AppUiState.withoutPublicWitnessing(message: String): AppUiState = copy(
    profile = profile?.copy(publicWitnessing = false),
    publicWitnessing = null,
    ownAssignments = ownAssignments.withoutWitnessingShifts(),
    error = message,
    notice = null,
)

internal fun OwnAssignments?.withoutWitnessingShifts(): OwnAssignments? = this?.copy(witnessingShifts = emptyList())

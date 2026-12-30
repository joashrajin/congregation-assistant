package za.org.congregationassistant.data

/** The furthest-ahead shifts WordPress sends; a longer list shows its first ones. */
internal const val MAX_WITNESSING_SHIFTS = 1_000
internal const val MAX_OWN_WITNESSING_SHIFTS = 120
internal const val MAX_WITNESSING_PEOPLE = 50
internal const val MAX_WITNESSING_NAME_CHARS = 120
internal const val MAX_WITNESSING_ADDRESS_CHARS = 200
internal const val MAX_WITNESSING_NOTES_CHARS = 1_000

/** One shift on one date: a weekly shift has the same id every week. */
data class WitnessingShiftKey(val shiftId: String, val date: String)

/**
 * A public witnessing shift this publisher is booked on, in GET /assignments (plugin 0.1.308;
 * contracts/fixtures/mobile-public-witnessing-v1.json, "witnessingShifts"). Never who else is.
 */
data class OwnWitnessingShift(
    val shiftId: String,
    val date: String,
    val startTime: String,
    val endTime: String,
    val locationName: String,
    val locationAddress: String?,
    /** The publisher's away dates include this day. */
    val away: Boolean,
)

/** One shift on one date as this publisher may see it. WordPress decides what they may do with it. */
data class PublicWitnessingShift(
    val shiftId: String,
    val date: String,
    val startTime: String,
    val endTime: String,
    val locationName: String,
    val locationAddress: String?,
    val locationNotes: String?,
    val shiftNotes: String?,
    /** The only group the shift is for; null when it is for everyone approved. */
    val groupName: String?,
    val freePlaces: Int,
    val booked: Boolean,
    /** Who else is booked; null when WordPress does not tell this publisher. */
    val names: List<String>?,
    val overlapsOwn: Boolean,
    val away: Boolean,
    val canBook: Boolean,
    val canCancel: Boolean,
    /** Cancelling now is at short notice: the Service Overseer and the Coordinator are told. */
    val lateToCancel: Boolean,
) {
    val key: WitnessingShiftKey get() = WitnessingShiftKey(shiftId, date)
}

/** GET /public-witnessing: the shifts from [today] on, by date and time. */
data class PublicWitnessingBundle(
    val today: String,
    val lateNoticeHours: Int,
    val shifts: List<PublicWitnessingShift>,
) {
    fun shift(key: WitnessingShiftKey): PublicWitnessingShift? = shifts.firstOrNull { it.key == key }

    /** The same list with one shift as WordPress answered it: null when it is no longer there. */
    fun withShift(key: WitnessingShiftKey, answer: PublicWitnessingShift?): PublicWitnessingBundle =
        copy(shifts = shifts.mapNotNull { if (it.key == key) answer else it })
}

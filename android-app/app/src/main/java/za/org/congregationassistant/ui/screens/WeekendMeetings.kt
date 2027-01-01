package za.org.congregationassistant.ui.screens

import androidx.compose.foundation.clickable
import androidx.compose.foundation.layout.Arrangement
import androidx.compose.foundation.layout.Column
import androidx.compose.foundation.layout.fillMaxWidth
import androidx.compose.foundation.layout.heightIn
import androidx.compose.foundation.layout.padding
import androidx.compose.foundation.shape.RoundedCornerShape
import androidx.compose.material3.Button
import androidx.compose.material3.MaterialTheme
import androidx.compose.material3.OutlinedButton
import androidx.compose.material3.Surface
import androidx.compose.material3.Text
import androidx.compose.runtime.Composable
import androidx.compose.ui.Modifier
import androidx.compose.ui.platform.testTag
import androidx.compose.ui.semantics.Role
import androidx.compose.ui.semantics.heading
import androidx.compose.ui.semantics.semantics
import androidx.compose.ui.unit.dp
import java.time.LocalDate
import za.org.congregationassistant.data.CircuitVisitWeekend
import za.org.congregationassistant.data.DraftTalkRole
import za.org.congregationassistant.data.PublicTalk
import za.org.congregationassistant.data.PublicTalkCreateRequest
import za.org.congregationassistant.data.Schedule
import za.org.congregationassistant.data.VisitingSpeaker
import za.org.congregationassistant.data.WatchtowerConductor
import za.org.congregationassistant.data.WeekendMeeting
import za.org.congregationassistant.ui.components.AppCard
import za.org.congregationassistant.ui.components.StatusBadge
import za.org.congregationassistant.ui.components.StatusKind
import za.org.congregationassistant.ui.theme.Dimens

/*
 * The weekend programme of a circuit overseer's visit and the Watchtower conductor, in the words
 * of the iPhone and iPad app (visitWeekendWords in participant-web-core-v1.mjs).
 */

/** What every surface shows for a talk whose title is not known yet. */
internal const val TITLE_TO_BE_ANNOUNCED = "Title to be announced"
internal const val WATCHTOWER_CONDUCTOR_LABEL = "Watchtower conductor"
internal const val WATCHTOWER_CONDUCTOR_ROLE = "watchtower_conductor"
internal const val CONDUCTOR_NEEDED_TEXT = "Conductor needed"
internal const val REGULAR_CONDUCTOR_NOTE = "Regular conductor"
internal const val CIRCUIT_VISIT_WEEK_TEXT = "Circuit overseer visit this week."
internal const val MOVE_TALK_TEXT = "Circuit Overseer visit: move this talk"
internal const val CHOOSE_VISIT_PEOPLE_TEXT = "Choose chairman and reader"
internal const val CHOOSE_CONDUCTOR_TEXT = "Choose Watchtower conductor"

/** The id the conductor's part has on the Overview, in a notice and on his Schedule row. The date is not a talk's id. */
internal fun watchtowerConductorAnchor(date: String): String = "talk:$date:$WATCHTOWER_CONDUCTOR_ROLE"

/** The id his empty chairman has on the Overview and the Schedule, while no talk is entered for the visit. */
internal fun visitChairmanAnchor(date: String): String = "talk:$date:chairman"

/** The circuit overseer's weekend in words: what he gives, how long the study is, and the song. */
internal data class VisitWeekendWords(
    val speaker: String,
    val publicTalk: String,
    val study: String,
    val concludingTalk: String,
    val closingSong: String,
)

internal fun visitWeekendWords(visit: CircuitVisitWeekend): VisitWeekendWords {
    val speaker = visit.overseerName ?: "Circuit overseer"
    return VisitWeekendWords(
        speaker = speaker,
        publicTalk = visit.publicTalkTitle ?: TITLE_TO_BE_ANNOUNCED,
        study = "${visit.watchtowerMinutes} minutes",
        concludingTalk = "${visit.concludingTalkTitle ?: TITLE_TO_BE_ANNOUNCED} — $speaker",
        closingSong = visit.closingSongNumber?.let { "Song $it" } ?: "To be announced",
    )
}

/**
 * What to do with [talk] on the weekend of a visit; [ownTalk]: the circuit overseer's own is planned
 * as well. A talk typed by hand may have him under another name.
 */
internal fun moveTalkHint(talk: PublicTalk, ownTalk: Boolean): String {
    val move = "The circuit overseer gives the talk this weekend, so move this talk to another date. Its chairman and reader move with it"
    if (ownTalk) return "$move."
    val again = "$move, so choose them again for the visit weekend."
    return if (talk.isLocal) again else "$again If it is the circuit overseer’s own talk, change its speaker to “Circuit overseer” instead."
}

/** Whether a talk is held on [date]: on the weekend of a visit that is the circuit overseer's own. */
internal fun List<PublicTalk>.hasHeldTalkOn(date: String): Boolean = any { it.date == date && it.isHeld() }

/** What Add public talk starts with, for a visiting speaker's talk that is already known. */
data class PublicTalkStart(val date: String, val speakerName: String, val title: String)

/**
 * The circuit overseer's own talk, which holds the chairman and the reader of his weekend. Its speaker
 * is not his name, which can be longer than a talk has room for: "Circuit overseer" stays his when the
 * event's name is changed. A talk also has less room for a title than the visit. The programme shows
 * the visit's name and title either way.
 */
internal fun visitTalkStart(weekend: WeekendMeeting): PublicTalkStart? = weekend.circuitVisit?.let { visit ->
    val title = visit.publicTalkTitle.orEmpty()
    PublicTalkStart(
        date = weekend.date,
        speakerName = "Circuit overseer",
        title = title.takeIf { it.codePointCount(0, it.length) <= MAX_TALK_TITLE_CHARS }.orEmpty(),
    )
}

/**
 * Everything the focused "Choose chairman and reader" dialog displays and submits for a Circuit
 * Overseer visit weekend. [fullTitle] is shown in the read-only summary even when it exceeds
 * [MAX_TALK_TITLE_CHARS]; [safeTitle] is what POST /public-talks receives.
 */
data class VisitPeopleStart(
    val date: String,
    val fullTitle: String,
    val safeTitle: String,
    val overseerName: String?,
    val watchtowerMinutes: Int,
    val conductorName: String?,
)

internal fun visitPeopleStart(weekend: WeekendMeeting): VisitPeopleStart? = weekend.circuitVisit?.let { visit ->
    val fullTitle = visit.publicTalkTitle.orEmpty().trim()
    VisitPeopleStart(
        date = weekend.date,
        fullTitle = fullTitle,
        safeTitle = fullTitle.takeIf { it.codePointCount(0, it.length) <= MAX_TALK_TITLE_CHARS }.orEmpty(),
        overseerName = visit.overseerName?.trim()?.takeIf { it.isNotEmpty() },
        watchtowerMinutes = visit.watchtowerMinutes,
        conductorName = weekend.conductor?.takeIf { !it.needed }?.let { conductor ->
            conductor.name?.trim()?.takeIf { it.isNotEmpty() }?.let { if (conductor.draft) "$it (draft)" else it }
        },
    )
}

internal fun buildVisitTalkCreateRequest(
    start: VisitPeopleStart,
    chairmanId: String?,
    readerId: String?,
): Result<PublicTalkCreateRequest> {
    if (chairmanId != null && readerId != null && chairmanId == readerId) {
        return Result.failure(IllegalArgumentException("Chairman and Watchtower reader must be different people."))
    }
    return Result.success(
        PublicTalkCreateRequest(
            date = start.date,
            talkNumber = null,
            title = start.safeTitle,
            songNumber = null,
            speakerParticipantId = null,
            visitingSpeaker = VisitingSpeaker(name = "Circuit overseer", congregation = ""),
            hasMedia = false,
            speakerStays = false,
            chairmanParticipantId = chairmanId,
            watchtowerReaderParticipantId = readerId,
            hospitalityGroupIds = null,
            hospitalityHostId = null,
        ),
    )
}

/** The circuit overseer's own talk with its title and his name from Special events, as publishers and the PDF have them. */
internal fun PublicTalk.asVisitTalk(visit: CircuitVisitWeekend?): PublicTalk =
    if (visit == null || !isHeld()) {
        this
    } else {
        copy(
            title = visit.publicTalkTitle ?: title,
            speakerName = visit.overseerName ?: speakerName,
            // The visit is public, so who speaks never waits.
            draftRoles = draftRoles - DraftTalkRole.SPEAKER,
            notPublished = notPublished - DraftTalkRole.SPEAKER,
        )
    }

/** The weekend's conductor when there is something to say about him: his name, or that one is needed. */
internal fun WeekendMeeting.shownConductor(): WatchtowerConductor? = conductor?.takeIf { it.needed || it.name != null }

/** Whether the talk is held on its date: not cancelled, nor to be moved for a visit. */
internal fun PublicTalk.isHeld(): Boolean = status != "cancelled" && !weekendCancelled && !displacedByVisit

/** The talk whose card [this] weekend belongs on; null for a weekend with a card of its own. */
internal fun WeekendMeeting.heldTalk(talks: List<PublicTalk>): PublicTalk? = talks.firstOrNull { it.date == date && it.isHeld() }

/** The id of the circuit overseer's talk while no talk is planned for it, as WordPress names it. */
internal fun visitTalkId(visit: CircuitVisitWeekend): String = "visit-${visit.eventId}".take(64)

/**
 * The congregation's next public talk that takes place, shown on everyone's Overview: in a week of
 * the circuit overseer's visit his, whether or not a talk is planned for it. Null while the next one
 * is not published, for whoever plans it too: a later talk is never told of as the next.
 * [notToldOf]: WordPress says itself that it has none to tell of.
 */
internal fun nextPublicTalk(schedule: Schedule?, today: LocalDate, notToldOf: Boolean = false): PublicTalk? {
    if (notToldOf) return null
    val talk = upcomingPublicTalks(schedule, today).firstOrNull(PublicTalk::isHeld)
    val next = nextTalkOrVisit(schedule, today, talk)
    // A weekend before it that has no talk here, because its month is not published.
    val hidden = schedule?.weeks.orEmpty().any { week ->
        parseScheduleDateOrNull(week.weekendDate)?.isBefore(today) == false &&
            (next == null || week.weekendDate < next.date) && schedule?.hidesTalkOn(week.weekendDate) == true &&
            schedule.publicTalks.none { it.date == week.weekendDate }
    }
    return next?.takeUnless { hidden || DraftTalkRole.SPEAKER in it.draftRoles || it.talkNotPublished }
}

private fun nextTalkOrVisit(schedule: Schedule?, today: LocalDate, talk: PublicTalk?): PublicTalk? {
    val (date, visit) = schedule?.weekends.orEmpty()
        .firstNotNullOfOrNull { weekend ->
            weekend.circuitVisit?.takeIf { parseScheduleDateOrNull(weekend.date)?.isBefore(today) == false }?.let { weekend.date to it }
        } ?: return talk
    if (talk != null && talk.date <= date) return talk.asVisitTalk(visit.takeIf { talk.date == date })
    return PublicTalk(
        id = visitTalkId(visit),
        date = date,
        talkNumber = null,
        title = visit.publicTalkTitle.orEmpty(),
        speakerName = visit.overseerName ?: "Circuit overseer",
        isLocal = false,
        speakerParticipantId = null,
        chairmanParticipantId = null,
        chairmanName = null,
        watchtowerReaderParticipantId = null,
        watchtowerReaderName = null,
        songNumber = null,
        status = "planned",
        rowVersion = 0,
        // Nothing of it is changed here: it is not a talk of the programme.
        actionStateValid = false,
    )
}

internal const val VISIT_WEEKEND_CARD_TAG = "visit-weekend-card"

/** Whether [weekend] may show the inline Watchtower conductor picker on a Public talks card. */
internal fun canChooseConductorInline(weekend: WeekendMeeting?, today: LocalDate): Boolean {
    val conductor = weekend?.shownConductor() ?: return false
    if (!conductor.needed || conductor.version.isNullOrBlank()) return false
    val date = parseScheduleDateOrNull(weekend.date)
    return date == null || !date.isBefore(today)
}

/** A visit's weekend in More > Public talks, above the planned talks. */
@Composable
internal fun VisitWeekendSummaryCard(
    weekend: WeekendMeeting,
    visit: CircuitVisitWeekend,
    showConductor: Boolean,
    onChoosePeople: (() -> Unit)?,
    onOpen: (() -> Unit)? = null,
    onChooseConductor: (() -> Unit)? = null,
) {
    val words = visitWeekendWords(visit)
    val clickable = onOpen?.let { open ->
        Modifier.clickable(
            onClickLabel = "Open this week's schedule",
            role = Role.Button,
            onClick = open,
        )
    } ?: Modifier.semantics(mergeDescendants = true) {}
    AppCard(
        modifier = Modifier
            .testTag(VISIT_WEEKEND_CARD_TAG)
            .then(clickable),
        verticalArrangement = Arrangement.spacedBy(Dimens.spaceXs),
    ) {
        Text(friendlyDate(weekend.date), style = MaterialTheme.typography.labelLarge, color = MaterialTheme.colorScheme.primary)
        Text("Circuit Overseer visit", style = MaterialTheme.typography.titleMedium, modifier = Modifier.semantics { heading() })
        listOf(
            "Public talk: ${words.publicTalk} — ${words.speaker}",
            "Watchtower study: ${words.study}",
            "Concluding talk: ${words.concludingTalk}",
            "Closing song: ${words.closingSong.removePrefix("Song ")}",
        ).forEach { Text(it, style = MaterialTheme.typography.bodyLarge) }
        if (showConductor) {
            weekend.shownConductor()?.let { conductor ->
                Surface(
                    shape = RoundedCornerShape(12.dp),
                    color = MaterialTheme.colorScheme.surfaceContainerLow,
                    modifier = Modifier.fillMaxWidth(),
                ) {
                    Column(
                        modifier = Modifier.padding(Dimens.spaceSm),
                        verticalArrangement = Arrangement.spacedBy(Dimens.spaceXs),
                    ) {
                        ConductorLine(conductor, onChooseConductor = onChooseConductor)
                    }
                }
            }
        }
        onChoosePeople?.let { choose ->
            OutlinedButton(
                onClick = choose,
                modifier = Modifier
                    .fillMaxWidth()
                    .heightIn(min = Dimens.minTouchTarget),
            ) { Text(CHOOSE_VISIT_PEOPLE_TEXT) }
        }
    }
}

/** "Watchtower conductor: Ben", or that one is needed and why, with an inline picker when permitted. */
@Composable
internal fun ConductorLine(
    conductor: WatchtowerConductor,
    onChooseConductor: (() -> Unit)? = null,
) {
    if (conductor.needed) {
        StatusBadge(kind = StatusKind.NeedsReview, label = CONDUCTOR_NEEDED_TEXT)
        conductor.reason?.takeIf { it.isNotBlank() }?.let { reason ->
            Text(
                reason,
                style = MaterialTheme.typography.bodyMedium,
            )
        }
        onChooseConductor?.let { choose ->
            Button(
                onClick = choose,
                modifier = Modifier
                    .fillMaxWidth()
                    .heightIn(min = Dimens.minTouchTarget),
            ) {
                Text(CHOOSE_CONDUCTOR_TEXT)
            }
        }
    } else {
        DraftableText(
            "$WATCHTOWER_CONDUCTOR_LABEL: ${conductor.name}",
            draft = conductor.draft,
            style = MaterialTheme.typography.bodyMedium,
        )
    }
}

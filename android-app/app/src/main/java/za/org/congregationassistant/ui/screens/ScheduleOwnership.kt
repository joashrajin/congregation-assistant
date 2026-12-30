package za.org.congregationassistant.ui.screens

import androidx.compose.foundation.BorderStroke
import androidx.compose.material3.MaterialTheme
import androidx.compose.runtime.Composable
import androidx.compose.runtime.staticCompositionLocalOf
import androidx.compose.ui.graphics.Color
import androidx.compose.ui.graphics.lerp
import androidx.compose.ui.unit.dp
import za.org.congregationassistant.data.PublicTalk
import za.org.congregationassistant.data.ServiceAssignment

/** Tests locate rows for the signed-in publisher's assignments. */
internal const val SCHEDULE_OWN_ASSIGNMENT_TAG = "schedule-own-assignment"

internal val LocalOwnParticipantId = staticCompositionLocalOf<String?> { null }

/** Background blend for the signed-in publisher's assignment rows (primary over surface variant). */
internal const val SCHEDULE_OWN_TINT = 0.4f

/**
 * True when [holderParticipantId] is the same non-blank id as [ownParticipantId].
 * Matching is by linked participant id only, never by display name.
 */
internal fun scheduleAssignmentIsMine(ownParticipantId: String?, holderParticipantId: String?): Boolean {
    val own = ownParticipantId?.trim()?.takeIf { it.isNotEmpty() } ?: return false
    val holder = holderParticipantId?.trim()?.takeIf { it.isNotEmpty() } ?: return false
    return own == holder
}

internal fun publicTalkHolderParticipantId(talk: PublicTalk, role: String): String? = when (role) {
    "speaker" -> talk.speakerParticipantId
    "chairman" -> talk.chairmanParticipantId
    "watchtower_reader" -> talk.watchtowerReaderParticipantId
    else -> null
}

@Composable
internal fun scheduleRowContainerColor(isOwn: Boolean, highlight: Float): Color {
    val colors = MaterialTheme.colorScheme
    var color = colors.surfaceVariant
    if (isOwn) color = lerp(color, colors.primaryContainer, SCHEDULE_OWN_TINT)
    return lerp(color, colors.tertiaryContainer, highlight)
}

@Composable
internal fun scheduleRowContentColor(isOwn: Boolean, highlight: Float): Color {
    val colors = MaterialTheme.colorScheme
    var color = colors.onSurfaceVariant
    if (isOwn) color = lerp(color, colors.onPrimaryContainer, SCHEDULE_OWN_TINT)
    return lerp(color, colors.onTertiaryContainer, highlight)
}

@Composable
internal fun scheduleRowNameColor(isOwn: Boolean, highlight: Float): Color {
    val colors = MaterialTheme.colorScheme
    var color = colors.onSurface
    if (isOwn) color = lerp(color, colors.onPrimaryContainer, SCHEDULE_OWN_TINT.coerceAtMost(0.75f))
    return lerp(color, colors.onTertiaryContainer, highlight)
}

@Composable
internal fun scheduleRowBorder(isOwn: Boolean, highlight: Float): BorderStroke? {
    scheduleHighlightBorder(highlight)?.let { return it }
    if (isOwn) {
        return BorderStroke(2.dp, MaterialTheme.colorScheme.primary.copy(alpha = 0.55f))
    }
    return null
}

/**
 * What TalkBack adds to an own row, after its role and name: "Your Speaker assignment".
 * [role] is what the person holds: the row's label, or a service duty's kind (its row
 * says only "Assigned to").
 */
internal fun scheduleOwnAssignmentStateDescription(role: String): String = "Your $role assignment"

/** What the holder of a service duty holds: the duty's kind, not its row's "Assigned to" or "Group". */
internal fun serviceAssignmentOwnRole(assignment: ServiceAssignment): String = assignment.kindLabel

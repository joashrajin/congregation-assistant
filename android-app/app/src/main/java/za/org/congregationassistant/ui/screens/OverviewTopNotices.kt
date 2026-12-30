package za.org.congregationassistant.ui.screens

import android.text.format.DateFormat
import androidx.compose.foundation.clickable
import androidx.compose.foundation.layout.Arrangement
import androidx.compose.foundation.layout.Column
import androidx.compose.foundation.layout.PaddingValues
import androidx.compose.foundation.layout.Row
import androidx.compose.foundation.layout.fillMaxWidth
import androidx.compose.foundation.layout.heightIn
import androidx.compose.foundation.layout.padding
import androidx.compose.foundation.layout.size
import androidx.compose.foundation.lazy.LazyListScope
import androidx.compose.material3.Icon
import androidx.compose.material3.MaterialTheme
import androidx.compose.material3.Text
import androidx.compose.runtime.Composable
import androidx.compose.runtime.saveable.listSaver
import androidx.compose.ui.Alignment
import androidx.compose.ui.Modifier
import androidx.compose.ui.platform.LocalContext
import androidx.compose.ui.platform.testTag
import androidx.compose.ui.res.painterResource
import androidx.compose.ui.semantics.Role
import androidx.compose.ui.semantics.contentDescription
import androidx.compose.ui.semantics.semantics
import androidx.compose.ui.semantics.stateDescription
import androidx.compose.ui.text.font.FontWeight
import androidx.compose.ui.text.style.TextOverflow
import java.time.ZoneId
import za.org.congregationassistant.R
import za.org.congregationassistant.data.CongregationMessage
import za.org.congregationassistant.data.NoticeAttachment
import za.org.congregationassistant.ui.components.AppCard
import za.org.congregationassistant.ui.theme.AppIcons
import za.org.congregationassistant.ui.theme.Dimens

/** How many notices stand at the top of the Overview; the others are on the Notice board. */
internal const val TOP_NOTICES = 3

/** After this long in the background, coming back to the Overview is a new visit. The web app has the same rule. */
internal const val NEW_VISIT_MINUTES = 30

/** Whether somebody who left the app at [leftAt] (0: did not) and is back at [now], in milliseconds, starts a new visit. */
internal fun isNewVisit(leftAt: Long, now: Long): Boolean = leftAt > 0 && now - leftAt >= NEW_VISIT_MINUTES * 60_000L

internal fun overviewNoticeTag(id: String): String = "overview-notice:$id"

/**
 * Whether a notice stands open at the top of the Overview without a tap: the pinned one does (since
 * plugin 0.1.329, where one is pinned at a time). One for the elders alone shows its words only when
 * somebody opens it: others may be looking at the screen.
 */
internal val CongregationMessage.standsOpen: Boolean get() = isPinned && !forElders

/**
 * The notices at the top of the Overview, of [messages] in WordPress's order (the pinned one first):
 * the new ones, then the pinned one, which stays until it is unpinned or ends, also when there are
 * more new ones than fit. (Before plugin 0.1.329 several could be pinned.) A notice is new until it
 * was [opened] on this phone, but never to who wrote it. One of [openedHere], which was new when it
 * was opened on this visit, keeps its place, and the one the person is [reading] stays when newer
 * notices come in: nothing moves away while it is read. The web app has the same rule
 * (contracts/fixtures/mobile-overview-notices-v1.json).
 */
internal fun topNotices(
    messages: List<CongregationMessage>,
    opened: Set<String>,
    openedHere: List<String> = emptyList(),
    reading: String? = null,
): List<CongregationMessage> {
    val (new, read) = messages.partition { it.isNew(opened) || it.id in openedHere }
    val all = new + read.filter(CongregationMessage::isPinned)
    val stays = setOfNotNull(all.firstOrNull(CongregationMessage::isPinned)?.id, reading)
    val others = all.filterNot { it.id in stays }
    val pushedOut = others.drop(TOP_NOTICES - (all.size - others.size)).toSet()
    return all - pushedOut
}

internal fun CongregationMessage.isNew(opened: Set<String>): Boolean = !mine && id !in opened

/** What a closed notice says of its text, or what its files are when it has none: nothing of it for one that is for the elders alone. */
internal fun topNoticeSnippet(message: CongregationMessage): String =
    if (message.forElders) message.audienceLabel.ifBlank { "For the elders" } else noticePreview(message.textOrFiles).replace(WHITE_SPACE, " ").trim()

private val WHITE_SPACE = Regex("\\s+")

/**
 * What was tapped among them since the person came to the Overview. The pinned notice stands open
 * already, and a tap closes it until the next visit. It is read by being shown, so it counts as
 * opened then, and is amber for that visit alone.
 */
internal data class TopNoticesVisit(
    /** The ones that were new when they were opened: they keep their place. */
    val openedHere: List<String> = emptyList(),
    /** Opened by a tap, the last one last. */
    val expanded: List<String> = emptyList(),
    /** Of the ones that stand open, those closed by a tap. */
    val closed: List<String> = emptyList(),
    /** Of the ones that stand open, those that were new. */
    val shownNew: List<String> = emptyList(),
) {
    fun isOpen(message: CongregationMessage): Boolean =
        message.id in expanded || (message.standsOpen && message.id !in closed)

    fun toggled(message: CongregationMessage, wasNew: Boolean): TopNoticesVisit = if (isOpen(message)) {
        copy(expanded = expanded - message.id, closed = closed + message.id, shownNew = shownNew - message.id)
    } else {
        copy(
            // A pinned one that was read before has its place already, after the new ones.
            openedHere = if (wasNew) openedHere - message.id + message.id else openedHere,
            expanded = expanded + message.id,
            closed = closed - message.id,
            shownNew = shownNew - message.id,
        )
    }

    /** These stand open and were new: read now. One whose words were corrected is open again. */
    fun shown(ids: List<String>): TopNoticesVisit = copy(
        openedHere = openedHere - ids.toSet() + ids,
        closed = closed - ids.toSet(),
        shownNew = shownNew - ids.toSet() + ids,
    )

    companion object {
        val Saver = listSaver<TopNoticesVisit, List<String>>(
            save = { listOf(it.openedHere, it.expanded, it.closed, it.shownNew) },
            restore = { TopNoticesVisit(it[0], it[1], it[2], it[3]) },
        )
    }
}

internal class TopNoticesState(
    val notices: List<CongregationMessage>,
    val opened: Set<String>,
    val visit: TopNoticesVisit,
    val openingFile: String?,
    val onToggle: (String) -> Unit,
    val onOpenFile: (String, NoticeAttachment) -> Unit,
    /** Opens the Notice board; null when it has no others, or this phone has none. */
    val onSeeAll: (() -> Unit)?,
)

/** Right under the navy header, before everything else that waits. */
internal fun LazyListScope.topNoticeItems(state: TopNoticesState) {
    state.notices.forEach { message ->
        item(key = "top-notice-${message.id}") {
            InPage {
                TopNoticeCard(
                    message = message,
                    isNew = message.isNew(state.opened) || message.id in state.visit.shownNew,
                    expanded = state.visit.isOpen(message),
                    openingFile = state.openingFile,
                    onToggle = { state.onToggle(message.id) },
                    onOpenFile = { state.onOpenFile(message.id, it) },
                )
            }
        }
    }
    if (state.notices.isNotEmpty() && state.onSeeAll != null) {
        item(key = "all-notices") {
            InPage { OverviewRowButton(label = "See all notices", onClick = state.onSeeAll) }
        }
    }
}

/** One notice: its title and first words, and all of it once it is tapped (the pinned one at once). Amber until it was opened here. */
@Composable
private fun TopNoticeCard(
    message: CongregationMessage,
    isNew: Boolean,
    expanded: Boolean,
    openingFile: String?,
    onToggle: () -> Unit,
    onOpenFile: (NoticeAttachment) -> Unit,
) {
    val colors = MaterialTheme.colorScheme
    val kind = when {
        isNew && message.isPinned -> "New notice · Pinned"
        isNew -> "New notice"
        message.isPinned -> "Pinned notice"
        else -> "Notice"
    }
    val title = noticeTitle(message)
    // Read already: its title is enough to find it again.
    val snippet = if (expanded || !isNew) "" else topNoticeSnippet(message)
    AppCard(
        containerColor = if (isNew) colors.tertiaryContainer else colors.surface,
        contentColor = if (isNew) colors.onTertiaryContainer else colors.onSurface,
        contentPadding = PaddingValues(),
        verticalArrangement = Arrangement.spacedBy(Dimens.spaceXs),
    ) {
        Column(
            modifier = Modifier
                .testTag(overviewNoticeTag(message.id))
                .fillMaxWidth()
                .clickable(
                    onClickLabel = if (expanded) "Close this notice" else "Read this notice",
                    role = Role.Button,
                    onClick = onToggle,
                )
                .semantics(mergeDescendants = true) {
                    contentDescription = listOf(kind, title, snippet).filter(String::isNotEmpty).joinToString(", ")
                    stateDescription = if (expanded) "Open" else "Closed"
                }
                .heightIn(min = Dimens.rowHeight)
                .padding(horizontal = Dimens.cardPadding, vertical = Dimens.spaceMd),
            verticalArrangement = Arrangement.spacedBy(Dimens.spaceXs, Alignment.CenterVertically),
        ) {
            Row(
                modifier = Modifier.fillMaxWidth(),
                horizontalArrangement = Arrangement.spacedBy(Dimens.itemSpacing),
                verticalAlignment = Alignment.CenterVertically,
            ) {
                Icon(painterResource(R.drawable.ic_nav_messages), contentDescription = null, modifier = Modifier.size(Dimens.badgeIconSize))
                Text(kind, style = MaterialTheme.typography.labelLarge, fontWeight = FontWeight.Bold, modifier = Modifier.weight(1f))
                Icon(if (expanded) AppIcons.ExpandLess else AppIcons.ExpandMore, contentDescription = null)
            }
            Text(title, style = MaterialTheme.typography.titleMedium, fontWeight = FontWeight.Bold)
            if (snippet.isNotEmpty()) {
                Text(snippet, style = MaterialTheme.typography.bodyLarge, maxLines = 2, overflow = TextOverflow.Ellipsis)
            }
        }
        if (expanded) TopNoticeText(message, openingFile, onOpenFile)
    }
}

@Composable
private fun TopNoticeText(message: CongregationMessage, openingFile: String?, onOpenFile: (NoticeAttachment) -> Unit) {
    Column(
        modifier = Modifier
            .fillMaxWidth()
            .padding(start = Dimens.cardPadding, end = Dimens.cardPadding, bottom = Dimens.cardPadding),
        verticalArrangement = Arrangement.spacedBy(Dimens.spaceMd),
    ) {
        NoticeFileViews(message.id, message.attachments, openingFile, onOpenFile)
        if (message.body.isNotEmpty()) Text(message.body, style = MaterialTheme.typography.bodyLarge)
        val sent = messageSentLabel(message.createdAt, ZoneId.systemDefault(), DateFormat.is24HourFormat(LocalContext.current))
        Column {
            Text("From ${message.authorName}", style = MaterialTheme.typography.bodyMedium)
            UnbrokenText(sent, style = MaterialTheme.typography.bodyMedium)
            if (message.audienceType != "all" && message.audienceLabel.isNotBlank()) {
                Text("For: ${message.audienceLabel}", style = MaterialTheme.typography.bodyMedium)
            }
        }
    }
}

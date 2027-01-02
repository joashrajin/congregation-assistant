package za.org.congregationassistant.ui.screens

import android.content.ActivityNotFoundException
import android.content.Intent
import android.os.Build
import android.text.format.DateFormat
import android.widget.Toast
import androidx.activity.compose.BackHandler
import androidx.compose.foundation.layout.Arrangement
import androidx.compose.foundation.layout.Column
import androidx.compose.foundation.layout.PaddingValues
import androidx.compose.foundation.layout.Row
import androidx.compose.foundation.layout.fillMaxSize
import androidx.compose.foundation.layout.fillMaxWidth
import androidx.compose.foundation.layout.heightIn
import androidx.compose.foundation.lazy.LazyColumn
import androidx.compose.foundation.lazy.items
import androidx.compose.foundation.selection.selectableGroup
import androidx.compose.foundation.text.selection.SelectionContainer
import androidx.compose.material3.AlertDialog
import androidx.compose.material3.Button
import androidx.compose.material3.ButtonDefaults
import androidx.compose.material3.MaterialTheme
import androidx.compose.material3.OutlinedButton
import androidx.compose.material3.OutlinedTextField
import androidx.compose.material3.Text
import androidx.compose.material3.TextButton
import za.org.congregationassistant.ui.components.AppPullToRefreshBox
import androidx.compose.runtime.Composable
import androidx.compose.runtime.LaunchedEffect
import androidx.compose.runtime.getValue
import androidx.compose.runtime.key
import androidx.compose.runtime.mutableStateOf
import androidx.compose.runtime.remember
import androidx.compose.runtime.saveable.rememberSaveable
import androidx.compose.runtime.setValue
import androidx.compose.ui.Alignment
import androidx.compose.ui.Modifier
import androidx.compose.ui.platform.LocalContext
import androidx.compose.ui.platform.testTag
import androidx.compose.ui.semantics.LiveRegionMode
import androidx.compose.ui.semantics.clearAndSetSemantics
import androidx.compose.ui.semantics.contentDescription
import androidx.compose.ui.semantics.heading
import androidx.compose.ui.semantics.liveRegion
import androidx.compose.ui.semantics.semantics
import androidx.compose.ui.text.font.FontFamily
import java.time.LocalDate
import java.time.ZoneId
import java.time.format.DateTimeFormatter
import java.util.Locale
import za.org.congregationassistant.data.AppConnection
import za.org.congregationassistant.data.AppConnectionStatus
import za.org.congregationassistant.data.AppConnections
import za.org.congregationassistant.data.ConnectClientType
import za.org.congregationassistant.data.ConnectKind
import za.org.congregationassistant.data.ConnectLink
import za.org.congregationassistant.data.ConnectLinkOverview
import za.org.congregationassistant.data.ConnectLinkPerson
import za.org.congregationassistant.data.ConnectLinkStatus
import za.org.congregationassistant.data.CreatedConnectLink
import za.org.congregationassistant.data.CreatedWebCode
import za.org.congregationassistant.ui.CONNECT_LINK_WHILE_CONNECTED_MESSAGE
import za.org.congregationassistant.ui.appConnectionApp
import za.org.congregationassistant.ui.appConnectionPerson
import za.org.congregationassistant.ui.appConnectionReconnectHow
import za.org.congregationassistant.ui.connectNoun
import za.org.congregationassistant.ui.components.AppCard
import za.org.congregationassistant.ui.components.ChoiceSwitcher
import za.org.congregationassistant.ui.components.SectionHeading
import za.org.congregationassistant.ui.components.SelectableChoiceRow
import za.org.congregationassistant.ui.components.StatusBadge
import za.org.congregationassistant.ui.components.StatusKind
import za.org.congregationassistant.ui.theme.Dimens
import za.org.congregationassistant.ui.visibleText
import za.org.congregationassistant.ui.wordPressUtcTime

internal const val CONNECT_LINKS_LIST_TAG = "connect-links-list"
internal const val CONNECT_LINK_CREATE_TAG = "connect-link-create"
internal const val CONNECT_LINK_SHARE_TAG = "connect-link-share"
internal const val CONNECT_LINK_PERSON_SEARCH_TAG = "connect-link-person-search"
internal const val CONNECT_LINK_CONFIRM_CREATE_TAG = "connect-link-confirm-create"
internal const val CONNECT_PERSON_NEXT_TAG = "connect-person-next"
internal const val CONNECT_DEVICE_BACK_TAG = "connect-device-back"
internal const val CONNECT_KIND_CHOICE_TAG = "connect-kind-choice"
internal const val CREATED_LINK_CARD_TAG = "created-link-card"
internal const val WEB_CODE_CARD_TAG = "web-code-card"
internal const val WEB_CODE_ADDRESS_TAG = "web-code-address"
internal const val WEB_CODE_TAG = "web-code"
internal const val WEB_CODE_SHARE_TAG = "web-code-share"
internal const val WEB_CODE_COPY_TAG = "web-code-copy"
internal const val APP_CONNECTIONS_HEADING_TAG = "app-connections-heading"
internal fun appConnectionCardTag(id: String) = "app-connection:$id"
internal fun appConnectionRevokeTag(id: String) = "app-connection-revoke:$id"
internal fun connectLinkCardTag(id: String) = "connect-link:$id"

/**
 * More > Connect on an administrator phone, in two parts. Connect links, on the
 * Coordinator's or Secretary's phone ([showLinks]), mirror that section of WordPress's
 * Mobile App page and use the same server code: a link is for one participant, works once
 * and expires after 24 hours; the link itself is shown once, to share, then forgotten.
 * Where the site can serve the iPhone/iPad web app (plugin 0.1.230), the same part makes
 * one-time codes for it too: a link can't carry a code into that web app, so the person
 * gets its address and a code to enter there, shown once like a link.
 * One action, Connect someone, asks for the person, then (where codes are offered) the device.
 * From plugin 0.1.230 WordPress decides from the person whether a link or code is a publisher's
 * or an administrator's (for the Coordinator, the Secretary, the Service Overseer and a Group
 * Overseer who coordinates public talks); the screen only shows which, and who this phone may not
 * connect, with WordPress's reason.
 * App connections list every phone and web app the account may manage there, as
 * WordPress lists them for it, and disconnect one. Revoking either needs two warnings
 * ([RevokeConfirmation]); this phone is disconnected from Settings, never from the list.
 */
@Composable
fun ConnectScreen(
    showLinks: Boolean,
    overview: ConnectLinkOverview?,
    busy: Boolean,
    /** Why the connect links couldn't be loaded, shown in their part of the screen. */
    linksError: String? = null,
    created: CreatedConnectLink?,
    onRefresh: () -> Unit,
    onCreate: (participantId: String) -> Unit,
    onRevoke: (linkId: String) -> Unit,
    /** Closes the card of the link or code just made. */
    onDismissCreated: () -> Unit,
    connections: AppConnections?,
    connectionsBusy: Boolean,
    connectionsError: String?,
    onRevokeConnection: (deviceId: String) -> Unit,
    onShare: (CreatedConnectLink) -> Unit = rememberConnectLinkSharer(),
    zone: ZoneId = ZoneId.systemDefault(),
    /** An iPhone/iPad web app code just made, shown in place of [created]. */
    createdCode: CreatedWebCode? = null,
    /** Make a code for the iPhone/iPad web app; offered only when [overview] says the site has it. */
    onCreateCode: (participantId: String) -> Unit = {},
    onShareCode: (CreatedWebCode) -> Unit = rememberWebCodeSharer(),
    onCopyCode: (CreatedWebCode) -> Unit = rememberWebCodeCopier(),
) {
    var choosing by rememberSaveable { mutableStateOf(false) }
    var confirmRevoke by rememberSaveable { mutableStateOf<String?>(null) }
    var confirmDisconnect by rememberSaveable { mutableStateOf<String?>(null) }
    var showDisconnected by rememberSaveable { mutableStateOf(false) }
    val is24Hour = DateFormat.is24HourFormat(LocalContext.current)
    val people = overview?.people.orEmpty()
    val anyBusy = busy || connectionsBusy
    // Codes only where WordPress says the site can serve the web app; an older plugin never does.
    val offerCodes = overview?.webCodes == true
    // Administrator links and codes only where WordPress decides the kind from the person.
    val decidesKind = overview?.decidesKind == true

    AppPullToRefreshBox(
        isRefreshing = anyBusy && ((showLinks && overview == null) || connections == null),
        onRefresh = { if (!anyBusy) onRefresh() },
        modifier = Modifier.fillMaxSize(),
    ) {
        LazyColumn(
            modifier = Modifier
                .fillMaxSize()
                .testTag(CONNECT_LINKS_LIST_TAG),
            contentPadding = PaddingValues(
                horizontal = Dimens.screenPadding,
                vertical = Dimens.screenPaddingVertical,
            ),
            verticalArrangement = Arrangement.spacedBy(Dimens.listSpacing),
        ) {
            if (showLinks) connectLinkItems(
                overview = overview,
                busy = busy,
                error = linksError,
                created = created,
                createdCode = createdCode,
                people = people,
                offerCodes = offerCodes,
                decidesKind = decidesKind,
                zone = zone,
                is24Hour = is24Hour,
                onChoose = { choosing = true },
                onShare = onShare,
                onShareCode = onShareCode,
                onCopyCode = onCopyCode,
                onDismissCreated = onDismissCreated,
                onRevoke = { confirmRevoke = it },
            )
            appConnectionItems(
                connections = connections,
                busy = connectionsBusy,
                error = connectionsError,
                showDisconnected = showDisconnected,
                onShowDisconnected = { showDisconnected = it },
                zone = zone,
                is24Hour = is24Hour,
                onDisconnect = { confirmDisconnect = it },
            )
        }
    }

    if (choosing) {
        ConnectPersonDialog(
            people = people,
            offerCodes = offerCodes,
            onDismiss = { choosing = false },
            onCreate = { id, device ->
                choosing = false
                if (device == ConnectClientType.WEB) onCreateCode(id) else onCreate(id)
            },
        )
    }

    // A warning saved when Android closed the app waits for its list's first load here. Once
    // the list has loaded, a list emptied afterwards (the screen lock removed, or WordPress
    // refusing the account) ends the warning, so it never comes back by itself.
    val linksLoadedHere = rememberLoadedHere(overview != null)
    val connectionsLoadedHere = rememberLoadedHere(connections != null)

    // A link used or revoked meanwhile has nothing left to revoke.
    val revokingLink = confirmRevoke?.let { id ->
        overview?.links?.firstOrNull { it.id == id && it.status == ConnectLinkStatus.WAITING }
    }
    if (confirmRevoke != null && linksLoadedHere && revokingLink == null) {
        LaunchedEffect(confirmRevoke) { confirmRevoke = null }
    }
    revokingLink?.let { link ->
        // Keyed by the link, so a warning's saved step and typed name stay with that link and
        // never carry over to another one's.
        key("revoke-link:${link.id}") {
            RevokeConfirmation(
                warning = connectLinkRevokeWarning(link, connectLinkStatusLabel(link, zone, is24Hour)),
                onConfirm = {
                    confirmRevoke = null
                    onRevoke(link.id)
                },
                onDismiss = { confirmRevoke = null },
            )
        }
    }

    // So has a connection disconnected meanwhile, or gone from the list.
    val disconnecting = confirmDisconnect?.let { id ->
        connections?.devices?.firstOrNull { it.id == id }
            ?.takeIf { !it.thisDevice && it.status != AppConnectionStatus.DISCONNECTED }
    }
    if (confirmDisconnect != null && connectionsLoadedHere && disconnecting == null) {
        LaunchedEffect(confirmDisconnect) { confirmDisconnect = null }
    }
    disconnecting?.let { device ->
        key("disconnect:${device.id}") {
            RevokeConfirmation(
                warning = appConnectionRevokeWarning(device, appConnectionLastUsed(device, zone, is24Hour)),
                onConfirm = {
                    confirmDisconnect = null
                    onRevokeConnection(device.id)
                },
                onDismiss = { confirmDisconnect = null },
            )
        }
    }
}

/**
 * Whether [loaded] has been true since this screen was shown, or shown again after Android
 * closed the app. Not saved: a screen restored with its list still loading starts at false.
 */
@Composable
private fun rememberLoadedHere(loaded: Boolean): Boolean {
    var seen by remember { mutableStateOf(loaded) }
    LaunchedEffect(loaded) { if (loaded) seen = true }
    return seen || loaded
}

/**
 * The Connect links part: make and share a link (or, where the site has the web app, a code
 * for an iPhone or iPad), and the links and codes of the last day.
 */
private fun androidx.compose.foundation.lazy.LazyListScope.connectLinkItems(
    overview: ConnectLinkOverview?,
    busy: Boolean,
    error: String?,
    created: CreatedConnectLink?,
    createdCode: CreatedWebCode?,
    people: List<ConnectLinkPerson>,
    offerCodes: Boolean,
    decidesKind: Boolean,
    zone: ZoneId,
    is24Hour: Boolean,
    onChoose: () -> Unit,
    onShare: (CreatedConnectLink) -> Unit,
    onShareCode: (CreatedWebCode) -> Unit,
    onCopyCode: (CreatedWebCode) -> Unit,
    onDismissCreated: () -> Unit,
    onRevoke: (String) -> Unit,
) {
    item {
        AppCard {
            Text(
                if (offerCodes) "Send a connect link or code" else "Send a connect link",
                style = MaterialTheme.typography.titleMedium,
                modifier = Modifier.semantics { heading() },
            )
            if (offerCodes) {
                Text(
                    "Make a link or a code for one person and send it by WhatsApp, SMS or email.",
                    style = MaterialTheme.typography.bodyMedium,
                )
                Text(
                    "A link is for an Android phone: when they open it and confirm, the app connects as them.",
                    style = MaterialTheme.typography.bodyMedium,
                )
                Text(
                    "A code is for an iPhone or iPad: they open the web app’s address and enter the code there. " +
                        "A publisher can also paste a link there.",
                    style = MaterialTheme.typography.bodyMedium,
                )
            } else {
                Text(
                    "Make a link for one person and send it by WhatsApp, SMS or email. " +
                        "When they open it on their Android phone and confirm, the app connects as them.",
                    style = MaterialTheme.typography.bodyMedium,
                )
            }
            if (decidesKind) {
                Text(connectAdministratorNote(offerCodes), style = MaterialTheme.typography.bodyMedium)
            }
            Text(
                if (offerCodes) "Each works once and stops working after 24 hours." else "Each link works once and stops working after 24 hours.",
                style = MaterialTheme.typography.bodyMedium,
            )
            Button(
                onClick = onChoose,
                enabled = !busy && people.isNotEmpty(),
                modifier = Modifier
                    .fillMaxWidth()
                    .heightIn(min = Dimens.buttonHeight)
                    .testTag(CONNECT_LINK_CREATE_TAG),
            ) {
                Text(
                    if (busy && created == null && createdCode == null && overview != null) "Working…" else CONNECT_SOMEONE,
                )
            }
        }
    }
    created?.let { link ->
        item(key = "created-${link.id}") {
            CreatedConnectLinkCard(
                link = link,
                expiresLabel = connectLinkTimeLabel(link.expiresAt, zone, is24Hour),
                onShare = { onShare(link) },
                onDone = onDismissCreated,
            )
        }
    }
    createdCode?.let { code ->
        item(key = "created-code-${code.id}") {
            CreatedWebCodeCard(
                code = code,
                expiresLabel = connectLinkTimeLabel(code.expiresAt, zone, is24Hour),
                onShare = { onShareCode(code) },
                onCopy = { onCopyCode(code) },
                onDone = onDismissCreated,
            )
        }
    }
    val links = overview?.links.orEmpty()
    // Codes are named once the site offers them, or once one is listed.
    val withCodes = offerCodes || links.any { it.clientType == ConnectClientType.WEB }
    item { SectionHeading(if (withCodes) "Recent links and codes" else "Recent links") }
    // Why the links couldn't be loaded: above those still shown, or in their place.
    error?.let { message ->
        item(key = "connect-links-error") { Text(message, style = MaterialTheme.typography.bodyLarge) }
    }
    if (links.isEmpty() && (overview != null || error == null)) {
        item {
            Text(
                when {
                    overview == null -> "Loading links…"
                    withCodes -> "No links or codes in the last day."
                    else -> "No links in the last day."
                },
                style = MaterialTheme.typography.bodyLarge,
            )
        }
    }
    items(links, key = ConnectLink::id) { link ->
        ConnectLinkCard(
            link = link,
            statusLabel = connectLinkStatusLabel(link, zone, is24Hour),
            revokeEnabled = !busy,
            onRevoke = { onRevoke(link.id) },
        )
    }
}

/**
 * The App connections part: each phone and web app the account may manage, as WordPress's
 * Mobile App page lists them for it, connected ones first, as WordPress does.
 */
private fun androidx.compose.foundation.lazy.LazyListScope.appConnectionItems(
    connections: AppConnections?,
    busy: Boolean,
    error: String?,
    showDisconnected: Boolean,
    onShowDisconnected: (Boolean) -> Unit,
    zone: ZoneId,
    is24Hour: Boolean,
    onDisconnect: (String) -> Unit,
) {
    item(key = "app-connections-heading") {
        Column(verticalArrangement = Arrangement.spacedBy(Dimens.spaceXs)) {
            SectionHeading("App connections", modifier = Modifier.testTag(APP_CONNECTIONS_HEADING_TAG))
            Text(
                "Every phone and web app connected as someone your WordPress account looks after. " +
                    "Disconnecting one signs it out at once.",
                style = MaterialTheme.typography.bodyMedium,
            )
        }
    }
    if (connections == null) {
        item(key = "app-connections-state") {
            Text(
                error ?: if (busy) "Loading app connections…" else "App connections aren’t loaded yet. Pull down to try again.",
                style = MaterialTheme.typography.bodyLarge,
            )
        }
        return
    }
    val (connected, disconnected) = connections.devices.partition { appConnectionShowsAsConnected(it.status) }
    item(key = "app-connections-filter") {
        ChoiceSwitcher(
            options = listOf("Connected (${connected.size})", "Disconnected (${disconnected.size})"),
            selectedIndex = if (showDisconnected) 1 else 0,
            onSelect = { onShowDisconnected(it == 1) },
        )
    }
    error?.let { message ->
        item(key = "app-connections-error") { Text(message, style = MaterialTheme.typography.bodyLarge) }
    }
    val shown = if (showDisconnected) disconnected else connected
    if (shown.isEmpty()) {
        item(key = "app-connections-empty") {
            Text(
                if (showDisconnected) "No disconnected apps." else "No connected apps.",
                style = MaterialTheme.typography.bodyLarge,
            )
        }
    }
    items(shown, key = { "app-connection:${it.id}" }) { device ->
        AppConnectionCard(
            device = device,
            lastUsed = appConnectionLastUsed(device, zone, is24Hour),
            revokeEnabled = !busy,
            onDisconnect = { onDisconnect(device.id) },
        )
    }
}

/**
 * Only a connection that is connected shows under Connected, as on WordPress's Mobile App page;
 * Needs attention, Expired and Disconnected all show under Disconnected.
 */
internal fun appConnectionShowsAsConnected(status: AppConnectionStatus): Boolean =
    status == AppConnectionStatus.CONNECTED

@Composable
private fun AppConnectionCard(
    device: AppConnection,
    lastUsed: String,
    revokeEnabled: Boolean,
    onDisconnect: () -> Unit,
) {
    AppCard(modifier = Modifier.testTag(appConnectionCardTag(device.id))) {
        Text(
            appConnectionPerson(device),
            style = MaterialTheme.typography.titleMedium,
            modifier = Modifier.semantics { heading() },
        )
        Text(appConnectionKind(device), style = MaterialTheme.typography.bodyMedium)
        appConnectionLinkedTo(device)?.let { Text(it, style = MaterialTheme.typography.bodyMedium) }
        device.pairedByName?.let { Text("Paired by $it", style = MaterialTheme.typography.bodyMedium) }
        Text(lastUsed, style = MaterialTheme.typography.bodyMedium)
        StatusBadge(kind = device.status.badgeKind(), label = appConnectionStatusLabel(device.status))
        when {
            device.thisDevice -> Text(
                "This is the phone you’re using. To disconnect it, use Settings > Disconnect.",
                style = MaterialTheme.typography.bodyMedium,
            )
            device.status != AppConnectionStatus.DISCONNECTED -> OutlinedButton(
                onClick = onDisconnect,
                enabled = revokeEnabled,
                colors = ButtonDefaults.outlinedButtonColors(contentColor = MaterialTheme.colorScheme.error),
                modifier = Modifier
                    .fillMaxWidth()
                    .heightIn(min = Dimens.buttonHeight)
                    .testTag(appConnectionRevokeTag(device.id)),
            ) { Text("Disconnect") }
        }
    }
}

private fun AppConnectionStatus.badgeKind(): StatusKind = when (this) {
    AppConnectionStatus.CONNECTED -> StatusKind.Active
    AppConnectionStatus.NEEDS_ATTENTION -> StatusKind.NeedsReview
    AppConnectionStatus.EXPIRED -> StatusKind.Neutral
    AppConnectionStatus.DISCONNECTED -> StatusKind.Cancelled
}

/** WordPress's words for each state ("Needs attention": its person or account changed). */
internal fun appConnectionStatusLabel(status: AppConnectionStatus): String = when (status) {
    AppConnectionStatus.CONNECTED -> "Connected"
    AppConnectionStatus.NEEDS_ATTENTION -> "Needs attention"
    AppConnectionStatus.EXPIRED -> "Expired"
    AppConnectionStatus.DISCONNECTED -> "Disconnected"
}

/** "Administrator · Android app · Pixel 8", or "Publisher · web app". */
internal fun appConnectionKind(device: AppConnection): String =
    listOfNotNull(
        if (device.administrator) "Administrator" else "Publisher",
        if (device.web) "web app" else "Android app",
        visibleText(device.deviceName),
    ).joinToString(" · ")

/**
 * An administrator connection linked to a publisher other than its owner says so, as WordPress's
 * Mobile App page does: only when the owner's name is known, as the card is otherwise headed by
 * the publisher's name already.
 */
internal fun appConnectionLinkedTo(device: AppConnection): String? {
    if (!device.administrator) return null
    val owner = visibleText(device.ownerName) ?: return null
    val linked = visibleText(device.participantName) ?: return null
    return if (linked == owner) null else "Linked to $linked"
}

/**
 * "Last used Thu 13 Nov, 14:05" in the phone's own time zone and clock style, with the year
 * when it isn't this year ("Last used Sat 2 Nov 2030, 14:05"): logins never expire, so a
 * connection may last have been used long ago. "Not used yet" when it never was.
 */
internal fun appConnectionLastUsed(
    device: AppConnection,
    zone: ZoneId,
    is24Hour: Boolean,
    locale: Locale = Locale.getDefault(),
    today: LocalDate = LocalDate.now(zone),
): String {
    val seen = device.lastSeenAt ?: return "Not used yet"
    val time = wordPressUtcTime(seen, zone) ?: return "Last used $seen"
    val year = if (time.year == today.year) "" else " yyyy"
    val pattern = if (is24Hour) "EEE d MMM$year, HH:mm" else "EEE d MMM$year, h:mm a"
    return "Last used ${time.format(DateTimeFormatter.ofPattern(pattern, locale))}"
}

/**
 * The two warnings before a connection is disconnected. They name the kind of app, the device
 * and its last use ([lastUsed]), so two of one person's phones can be told apart.
 */
internal fun appConnectionRevokeWarning(device: AppConnection, lastUsed: String): RevokeWarning {
    val person = appConnectionPerson(device)
    val app = appConnectionApp(device)
    return RevokeWarning(
        title = "Disconnect $person’s $app?",
        detail = sentences(listOf(appConnectionKind(device), lastUsed)),
        consequence = "$person is signed out on that $app at once. To use Congregation Assistant there again, " +
            "they will need ${appConnectionReconnectHow(device)}. WordPress’s Audit Log keeps a record.",
        name = person,
        action = "Disconnect",
        verb = "disconnect it",
    )
}

/**
 * The two warnings before a waiting connect link, or iPhone/iPad code, is revoked; [status]
 * says until when it works. An administrator's is called so, as its card says.
 */
internal fun connectLinkRevokeWarning(link: ConnectLink, status: String): RevokeWarning {
    val noun = connectNoun(link.clientType, link.kind)
    return RevokeWarning(
        title = "Revoke the $noun for ${link.participantName}?",
        detail = sentences(listOf(link.groupLabel, status)),
        consequence = "It stops working at once: ${link.participantName} can’t connect with it. " +
            if (link.clientType == ConnectClientType.WEB) {
                "To connect, they will need a new code."
            } else {
                "To connect, they will need a new connect link or one-time code."
            },
        name = link.participantName,
        action = "Revoke $noun",
        verb = "revoke the $noun",
    )
}

/**
 * What each recent one is, as its card says: "Connect link" or "Connection code" and, for an
 * administrator's, so ("Administrator Android link (Secretary)"). An administrator's link works
 * only on an Android phone; a publisher's also in the iPhone/iPad web app. Null when neither is
 * known (kinds from a newer plugin).
 */
internal fun connectLinkKindLabel(link: ConnectLink): String? {
    val administrator = link.kind == ConnectKind.ADMINISTRATOR
    val device = when (link.clientType) {
        ConnectClientType.ANDROID -> if (administrator) "Android link" else "Connect link"
        ConnectClientType.WEB -> "Connection code"
        ConnectClientType.OTHER -> null
    }
    if (!administrator) return device
    return listOfNotNull("Administrator", device).joinToString(" ") + link.roleLabel.roleSuffix()
}

/** " (Secretary)" after an administrator's link or code, or nothing when WordPress didn't name the role. */
private fun String?.roleSuffix(): String = visibleText(this)?.let { " ($it)" }.orEmpty()

/**
 * The new link or code card's title, naming what it is: "Link for Jordan Ellis is ready", or
 * "Administrator code for Sam Secretary (Secretary) is ready".
 */
internal fun createdConnectTitle(
    clientType: ConnectClientType,
    kind: ConnectKind,
    participantName: String,
    roleLabel: String?,
): String {
    val what = connectNoun(clientType, kind).replaceFirstChar(Char::titlecase)
    val role = if (kind == ConnectKind.ADMINISTRATOR) roleLabel.roleSuffix() else ""
    return "$what for $participantName$role is ready"
}

/**
 * Who it may go to, on the new link or code card. An administrator's gives whoever uses it first
 * that account's administrator access, so it says so.
 */
internal fun createdConnectWarning(
    clientType: ConnectClientType,
    kind: ConnectKind,
    participantName: String,
    expiresLabel: String,
): String {
    val uses = if (clientType == ConnectClientType.WEB) "enters" else "opens"
    val gets = if (kind == ConnectKind.ADMINISTRATOR) "gets their administrator access" else "connects as them"
    return "Send it only to $participantName. Whoever $uses it first $gets. Works once, until $expiresLabel."
}

/**
 * The first app that reads an administrator link's mark (`m=a`, `mode=admin`). An older one, 0.63.0
 * in Google Play among them, refuses such a link as changed.
 */
internal const val ADMINISTRATOR_LINK_MIN_APP_VERSION = "0.64.0"

/**
 * On an administrator link's card: administrator mode needs a screen lock on the phone that opens
 * it, and an app new enough to read the link ([ADMINISTRATOR_LINK_MIN_APP_VERSION]).
 */
internal const val ADMINISTRATOR_LINK_PHONE_NOTE =
    "Their Android phone needs a screen lock (a PIN, pattern or password) and Congregation Assistant " +
        "$ADMINISTRATOR_LINK_MIN_APP_VERSION or newer to connect as an administrator. " +
        "An older app can’t use this link, so they need to update it first."

@Composable
private fun CreatedConnectLinkCard(
    link: CreatedConnectLink,
    expiresLabel: String,
    onShare: () -> Unit,
    onDone: () -> Unit,
) {
    AppCard(
        modifier = Modifier.testTag(CREATED_LINK_CARD_TAG),
        containerColor = MaterialTheme.colorScheme.secondaryContainer,
        contentColor = MaterialTheme.colorScheme.onSecondaryContainer,
    ) {
        Text(
            createdConnectTitle(ConnectClientType.ANDROID, link.kind, link.participantName, link.roleLabel),
            style = MaterialTheme.typography.titleMedium,
            // Read out when the card appears, once the person dialog has closed.
            modifier = Modifier.semantics {
                heading()
                liveRegion = LiveRegionMode.Polite
            },
        )
        Text(
            createdConnectWarning(ConnectClientType.ANDROID, link.kind, link.participantName, expiresLabel),
            style = MaterialTheme.typography.bodyMedium,
        )
        if (link.kind == ConnectKind.ADMINISTRATOR) {
            Text(ADMINISTRATOR_LINK_PHONE_NOTE, style = MaterialTheme.typography.bodyMedium)
        }
        Button(
            onClick = onShare,
            modifier = Modifier
                .fillMaxWidth()
                .heightIn(min = Dimens.buttonHeight)
                .testTag(CONNECT_LINK_SHARE_TAG),
        ) { Text("Share link") }
        OutlinedButton(
            onClick = onDone,
            modifier = Modifier
                .fillMaxWidth()
                .heightIn(min = Dimens.buttonHeight),
        ) { Text("Done") }
    }
}

/**
 * An iPhone/iPad web app code just made: the web app's address, the code, how the person
 * connects with them, and Share or Copy for one message holding all of it. The web app's
 * code box reads the code from that message.
 */
@Composable
private fun CreatedWebCodeCard(
    code: CreatedWebCode,
    expiresLabel: String,
    onShare: () -> Unit,
    onCopy: () -> Unit,
    onDone: () -> Unit,
) {
    AppCard(
        modifier = Modifier.testTag(WEB_CODE_CARD_TAG),
        containerColor = MaterialTheme.colorScheme.secondaryContainer,
        contentColor = MaterialTheme.colorScheme.onSecondaryContainer,
    ) {
        Text(
            createdConnectTitle(ConnectClientType.WEB, code.kind, code.participantName, code.roleLabel),
            style = MaterialTheme.typography.titleMedium,
            // Read out when the card appears, once the person dialog has closed.
            modifier = Modifier.semantics {
                heading()
                liveRegion = LiveRegionMode.Polite
            },
        )
        Text("Web app address", style = MaterialTheme.typography.labelLarge)
        SelectionContainer {
            Text(
                code.appUrl,
                style = MaterialTheme.typography.bodyLarge,
                modifier = Modifier.testTag(WEB_CODE_ADDRESS_TAG),
            )
        }
        // TalkBack hears the label with the code itself, once.
        Text(
            WEB_CODE_LABEL,
            style = MaterialTheme.typography.labelLarge,
            modifier = Modifier.clearAndSetSemantics { },
        )
        Text(
            code.groupedCode,
            style = MaterialTheme.typography.headlineSmall.copy(fontFamily = FontFamily.Monospace),
            modifier = Modifier
                .testTag(WEB_CODE_TAG)
                // Read a character at a time, as a code is typed, not as a word.
                .semantics { contentDescription = webCodeSpokenLabel(code) },
        )
        WEB_CODE_STEPS.forEachIndexed { index, step -> WebCodeStep(number = index + 1, text = step) }
        Text(WEB_CODE_IOS_NOTE, style = MaterialTheme.typography.bodyMedium)
        Text(
            createdConnectWarning(ConnectClientType.WEB, code.kind, code.participantName, expiresLabel),
            style = MaterialTheme.typography.bodyMedium,
        )
        Button(
            onClick = onShare,
            modifier = Modifier
                .fillMaxWidth()
                .heightIn(min = Dimens.buttonHeight)
                .testTag(WEB_CODE_SHARE_TAG),
        ) { Text("Share") }
        OutlinedButton(
            onClick = onCopy,
            modifier = Modifier
                .fillMaxWidth()
                .heightIn(min = Dimens.buttonHeight)
                .testTag(WEB_CODE_COPY_TAG),
        ) { Text("Copy address and code") }
        OutlinedButton(
            onClick = onDone,
            modifier = Modifier
                .fillMaxWidth()
                .heightIn(min = Dimens.buttonHeight),
        ) { Text("Done") }
    }
}

/** One numbered step, its number hanging so a wrapped line stays aligned. */
@Composable
private fun WebCodeStep(number: Int, text: String) {
    Row(
        modifier = Modifier.semantics(mergeDescendants = true) { },
        horizontalArrangement = Arrangement.spacedBy(Dimens.itemSpacing),
        verticalAlignment = Alignment.Top,
    ) {
        Text("$number.", style = MaterialTheme.typography.bodyMedium)
        Text(text, style = MaterialTheme.typography.bodyMedium)
    }
}

/** How the person connects, as WordPress's participant web app dialog says it. */
internal val WEB_CODE_STEPS = listOf(
    "On their iPhone or iPad, open the address in Safari.",
    "Tap Share, then Add to Home Screen.",
    "Open Cong. Assistant from the Home Screen and enter the code. Or copy the message, press and hold in the code box and tap Paste.",
)

/** As WordPress says beside its own codes: an older iPhone or iPad can't use one. */
internal const val WEB_CODE_IOS_NOTE = "The web app needs iOS or iPadOS 16.4 or newer."

/** "Connection code: 7 K Q 4, M 9 X 2, B 6 T D", so TalkBack spells the code out. */
internal fun webCodeSpokenLabel(code: CreatedWebCode): String =
    "$WEB_CODE_LABEL: " + code.groupedCode.split('-').joinToString(", ") { group -> group.toList().joinToString(" ") }

@Composable
private fun ConnectLinkCard(
    link: ConnectLink,
    statusLabel: String,
    revokeEnabled: Boolean,
    onRevoke: () -> Unit,
) {
    AppCard(modifier = Modifier.testTag(connectLinkCardTag(link.id))) {
        Text(
            link.participantName,
            style = MaterialTheme.typography.titleMedium,
            modifier = Modifier.semantics { heading() },
        )
        connectLinkKindLabel(link)?.let { Text(it, style = MaterialTheme.typography.bodyMedium) }
        if (link.groupLabel.isNotBlank()) {
            Text(link.groupLabel, style = MaterialTheme.typography.bodyMedium)
        }
        Text(statusLabel, style = MaterialTheme.typography.bodyLarge)
        link.createdByName?.let { Text("Made by $it", style = MaterialTheme.typography.bodyMedium) }
        if (link.status == ConnectLinkStatus.WAITING) {
            OutlinedButton(
                onClick = onRevoke,
                enabled = revokeEnabled,
                modifier = Modifier
                    .fillMaxWidth()
                    .heightIn(min = Dimens.buttonHeight),
            ) { Text("Revoke") }
        }
    }
}

/**
 * Connect someone: who it is for, then, where the site has the iPhone/iPad web app
 * ([offerCodes]), their device, an Android phone (a link, first) or an iPhone or iPad (a code).
 * Without codes the person is all it asks, and what an administrator's link gives shows under the
 * people once one is chosen. WordPress decides from the person whether it is a publisher's or an
 * administrator's: the list only shows which (and so does the create button), and the people this
 * phone may not connect, with WordPress's reason, who can't be chosen. One dialog, whose content
 * changes with the step, so TalkBack stays in it. Android's Back (and TalkBack's) on the device
 * step goes back to the people, as its Back button does; a tap outside still closes the dialog.
 */
@Composable
private fun ConnectPersonDialog(
    people: List<ConnectLinkPerson>,
    offerCodes: Boolean,
    onDismiss: () -> Unit,
    onCreate: (participantId: String, device: ConnectClientType) -> Unit,
) {
    var query by rememberSaveable { mutableStateOf("") }
    var selected by rememberSaveable { mutableStateOf<String?>(null) }
    var choosingDevice by rememberSaveable { mutableStateOf(false) }
    var forIphone by rememberSaveable { mutableStateOf(false) }
    val shown = remember(people, query) { filterConnectLinkPeople(people, query) }
    // Only someone still shown under the search, whom this phone may connect, can be chosen, so
    // the link is never made for a person hidden by what was typed, or WordPress turned away.
    val chosen = selected?.let { id -> shown.firstOrNull { it.id == id && it.available } }
    // The device step, for that person while they are still listed and codes are offered.
    val deviceFor = chosen?.takeIf { choosingDevice && offerCodes }
    if (choosingDevice && deviceFor == null) {
        LaunchedEffect(Unit) { choosingDevice = false }
    }
    val device = if (deviceFor != null && forIphone) ConnectClientType.WEB else ConnectClientType.ANDROID
    FormAlertDialog(
        onDismissRequest = onDismiss,
        title = {
            Text(
                when {
                    deviceFor != null -> "Connect ${deviceFor.displayName}"
                    offerCodes -> "Who is it for?"
                    else -> "Who is the link for?"
                },
                // TalkBack reads the new title when Next or Back changes the step.
                modifier = Modifier.semantics { liveRegion = LiveRegionMode.Polite },
            )
        },
        text = {
            // Registered inside the dialog, so it is asked before the dialog's own Back, which closes
            // it and forgets the person chosen.
            BackHandler(enabled = deviceFor != null) { choosingDevice = false }
            // The search and the people scroll together, as one list. Squeezed into a short dialog
            // (large text, a phone on its side), the field lost its height and a list of its own
            // all of it; and a list scrolling inside the scrolling body hid people from TalkBack's
            // page scroll and had to be scrolled to its end before the dialog moved.
            ScrollingDialogBody(problem = null) {
                if (deviceFor != null) {
                    ConnectDeviceChoice(person = deviceFor, forIphone = forIphone, onForIphone = { forIphone = it })
                } else {
                    ConnectPersonChoice(
                        shown = shown,
                        query = query,
                        onQuery = { query = it.take(80) },
                        selected = selected,
                        onSelect = { selected = it },
                        // Without a device step, what an administrator's link gives shows before it is made.
                        note = chosen?.takeIf { !offerCodes && it.kind == ConnectKind.ADMINISTRATOR }
                            ?.let { connectDeviceNote(it.kind, ConnectClientType.ANDROID) },
                    )
                }
            }
        },
        confirmButton = {
            when {
                deviceFor != null -> TextButton(
                    onClick = { onCreate(deviceFor.id, device) },
                    modifier = Modifier.testTag(CONNECT_LINK_CONFIRM_CREATE_TAG),
                ) { Text(connectCreateLabel(device, deviceFor.kind)) }
                // Where codes are offered the device comes next; it starts at Android each time.
                offerCodes -> TextButton(
                    onClick = {
                        forIphone = false
                        choosingDevice = true
                    },
                    enabled = chosen != null,
                    modifier = Modifier.testTag(CONNECT_PERSON_NEXT_TAG),
                ) { Text("Next") }
                else -> TextButton(
                    onClick = { chosen?.let { onCreate(it.id, ConnectClientType.ANDROID) } },
                    enabled = chosen != null,
                    modifier = Modifier.testTag(CONNECT_LINK_CONFIRM_CREATE_TAG),
                ) { Text(connectCreateLabel(ConnectClientType.ANDROID, chosen?.kind ?: ConnectKind.PUBLISHER)) }
            }
        },
        dismissButton = {
            if (deviceFor != null) {
                TextButton(
                    onClick = { choosingDevice = false },
                    modifier = Modifier.testTag(CONNECT_DEVICE_BACK_TAG),
                ) { Text("Back") }
            } else {
                TextButton(onClick = onDismiss) { Text("Cancel") }
            }
        },
    )
}

/**
 * The first step: a search, and the people it leaves, each with what they are and whether they can
 * be chosen. [note], under the people, says what will be made for the one chosen, where no device
 * step follows to say it.
 */
@Composable
private fun ConnectPersonChoice(
    shown: List<ConnectLinkPerson>,
    query: String,
    onQuery: (String) -> Unit,
    selected: String?,
    onSelect: (String) -> Unit,
    note: String? = null,
) {
    OutlinedTextField(
        value = query,
        onValueChange = onQuery,
        label = { Text("Search by name") },
        singleLine = true,
        modifier = Modifier
            .fillMaxWidth()
            .testTag(CONNECT_LINK_PERSON_SEARCH_TAG),
    )
    Column(modifier = Modifier.fillMaxWidth().selectableGroup()) {
        if (shown.isEmpty()) {
            Text("No one matches.", style = MaterialTheme.typography.bodyLarge)
        }
        shown.forEach { person ->
            key(person.id) {
                SelectableChoiceRow(
                    title = person.displayName,
                    explanation = connectPersonDetails(person),
                    selected = selected == person.id && person.available,
                    enabled = person.available,
                    onSelect = { onSelect(person.id) },
                    note = connectPersonUnavailableReason(person),
                )
            }
        }
    }
    note?.let {
        Text(
            it,
            style = MaterialTheme.typography.bodyMedium,
            // Read out when an administrator is chosen.
            modifier = Modifier.semantics { liveRegion = LiveRegionMode.Polite },
        )
    }
}

/**
 * The second step: the person chosen, their device, and what that makes. An administrator's says
 * it carries their WordPress account's administrator access.
 */
@Composable
private fun ConnectDeviceChoice(
    person: ConnectLinkPerson,
    forIphone: Boolean,
    onForIphone: (Boolean) -> Unit,
) {
    connectPersonDetails(person)?.let { Text(it, style = MaterialTheme.typography.bodyMedium) }
    // Named, as the title names the person: TalkBack otherwise hears only "Android phone,
    // selected" with nothing to say what is being chosen.
    SectionHeading(CONNECT_KIND_HEADING)
    ChoiceSwitcher(
        options = CONNECT_KIND_CHOICES,
        selectedIndex = if (forIphone) 1 else 0,
        onSelect = { onForIphone(it == 1) },
        modifier = Modifier.testTag(CONNECT_KIND_CHOICE_TAG),
    )
    Text(
        connectDeviceNote(person.kind, if (forIphone) ConnectClientType.WEB else ConnectClientType.ANDROID),
        style = MaterialTheme.typography.bodyMedium,
        // Read out again when the other device is chosen.
        modifier = Modifier.semantics { liveRegion = LiveRegionMode.Polite },
    )
}

/** The device step's two choices, in this order: a link for Android first, then a code. */
internal val CONNECT_KIND_CHOICES = listOf("Android phone", "iPhone or iPad")

/** What the device step's two choices are about. */
internal const val CONNECT_KIND_HEADING = "Their device"

/** The one action that makes a link or code. */
internal const val CONNECT_SOMEONE = "Connect someone"

/**
 * Under a person in the dialog: what WordPress would make for them, when it is an administrator's
 * ("Administrator · Secretary"), then their group. Null when there is neither.
 */
internal fun connectPersonDetails(person: ConnectLinkPerson): String? =
    listOfNotNull(
        connectPersonKindLine(person),
        person.groupLabel.takeIf(String::isNotBlank),
    ).joinToString("\n").takeIf(String::isNotEmpty)

/** "Administrator · Secretary" for someone whose link or code would be an administrator's; null for anyone else. */
internal fun connectPersonKindLine(person: ConnectLinkPerson): String? =
    if (person.kind == ConnectKind.ADMINISTRATOR) {
        listOfNotNull("Administrator", visibleText(person.roleLabel)).joinToString(" · ")
    } else {
        null
    }

/** Why someone can't be chosen on this phone, in WordPress's words; null for someone who can. */
internal fun connectPersonUnavailableReason(person: ConnectLinkPerson): String? =
    if (person.available) null else visibleText(person.reason) ?: CONNECT_PERSON_UNAVAILABLE

/** When WordPress gave no reason for someone this phone may not connect. */
internal const val CONNECT_PERSON_UNAVAILABLE = "WordPress doesn’t allow it from this phone."

/**
 * What the device step makes, for someone WordPress lists as [kind], on [device]; without a device
 * step, what the person step says once an administrator is chosen. An administrator's link needs
 * what [ADMINISTRATOR_LINK_PHONE_NOTE] says on its card; a code needs nothing of the kind, as
 * WordPress serves the web app itself.
 */
internal fun connectDeviceNote(kind: ConnectKind, device: ConnectClientType): String {
    val administrator = kind == ConnectKind.ADMINISTRATOR
    return when {
        device == ConnectClientType.WEB && administrator ->
            "An administrator code to enter in the web app on their iPhone or iPad. " +
                "It connects with their WordPress account’s administrator access."
        device == ConnectClientType.WEB -> "A code to enter in the web app on their iPhone or iPad."
        administrator ->
            "An administrator link to open on their Android phone. " +
                "It connects with their WordPress account’s administrator access. " +
                "Their phone needs a screen lock and Congregation Assistant $ADMINISTRATOR_LINK_MIN_APP_VERSION or newer."
        else -> "A link to open on their Android phone."
    }
}

/** The dialog's create button, naming what WordPress will make: "Create link", "Create administrator code". */
internal fun connectCreateLabel(device: ConnectClientType, kind: ConnectKind): String =
    "Create ${connectNoun(device, kind)}"

/**
 * Once WordPress decides the kind from the person (plugin 0.1.230): who gets an administrator
 * link (or code, where [codes] are offered) rather than a publisher's.
 */
internal fun connectAdministratorNote(codes: Boolean): String =
    "For the Coordinator, the Secretary, the Service Overseer and a Group Overseer who coordinates " +
        "public talks, WordPress makes an administrator " +
        (if (codes) "link or code" else "link") + ", with their WordPress account’s access."

/** A connect link opened on a phone that is already connected: say why nothing happened. */
@Composable
internal fun ConnectLinkNotUsedDialog(onDismiss: () -> Unit) {
    AlertDialog(
        onDismissRequest = onDismiss,
        properties = secureDialogProperties(),
        title = {
            SecureDialogWindow()
            Text("This phone is already connected")
        },
        text = { Text(CONNECT_LINK_WHILE_CONNECTED_MESSAGE) },
        confirmButton = {
            TextButton(onClick = onDismiss) { Text("OK") }
        },
    )
}

/** People whose name or group contains every word typed, in WordPress's order. */
internal fun filterConnectLinkPeople(people: List<ConnectLinkPerson>, query: String): List<ConnectLinkPerson> {
    val words = query.trim().lowercase(Locale.ROOT).split(Regex("\\s+")).filter(String::isNotEmpty)
    if (words.isEmpty()) return people
    return people.filter { person ->
        val text = "${person.displayName} ${person.groupLabel}".lowercase(Locale.ROOT)
        words.all(text::contains)
    }
}

/** "Thu 13 Nov, 14:05" (or "2:05 PM") in the phone's own time zone and clock style. */
internal fun connectLinkTimeLabel(
    utc: String,
    zone: ZoneId,
    is24Hour: Boolean,
    locale: Locale = Locale.getDefault(),
): String {
    val time = wordPressUtcTime(utc, zone) ?: return utc
    val pattern = if (is24Hour) "EEE d MMM, HH:mm" else "EEE d MMM, h:mm a"
    return time.format(DateTimeFormatter.ofPattern(pattern, locale))
}

/** What became of a link, in one line. */
internal fun connectLinkStatusLabel(
    link: ConnectLink,
    zone: ZoneId,
    is24Hour: Boolean,
    locale: Locale = Locale.getDefault(),
): String = when (link.status) {
    ConnectLinkStatus.WAITING ->
        "Not used yet. Works until ${connectLinkTimeLabel(link.expiresAt, zone, is24Hour, locale)}."
    ConnectLinkStatus.USED ->
        "Used ${link.usedAt?.let { connectLinkTimeLabel(it, zone, is24Hour, locale) } ?: "already"}. " +
            if (link.clientType == ConnectClientType.WEB) "The web app is connected." else "The device is connected."
    ConnectLinkStatus.REVOKED ->
        "Revoked${link.revokedByName?.let { " by $it" }.orEmpty()}. It no longer works."
    ConnectLinkStatus.EXPIRED -> "Expired without being used."
}

/**
 * The text that goes with a shared link: the link and how long it lasts
 * (WordPress's connect links expire 24 hours after they are made).
 */
internal fun connectLinkShareText(link: CreatedConnectLink): String =
    "${link.url}\n\n$CONNECT_LINK_EXPIRY_TEXT"

/** Mobile::CONNECT_LINK_TTL is 86400 seconds. */
internal const val CONNECT_LINK_EXPIRY_TEXT = "It expires in 24 hours."

internal const val WEB_CODE_LABEL = "Connection code"

/**
 * What goes with an iPhone/iPad web app code, shared or copied: how to connect, the address and
 * the code. The web app's code box reads the code from the "One-time code:" line, which no other
 * line has (contracts/fixtures/mobile-connect-links-v1.json, iphoneShareTextFromAndroid).
 *
 * That line keeps the older words on purpose, although the screen says [WEB_CODE_LABEL]: a site's
 * plugin is updated apart from this app, and the web app of plugin 0.1.299 and older reads
 * only "One-time code:". It may say [WEB_CODE_LABEL] too once every site runs a plugin
 * whose web app reads both.
 */
internal fun webCodeShareText(code: CreatedWebCode): String =
    "$WEB_CODE_HOW_TO\n\nWeb app address: ${code.appUrl}\nOne-time code: ${code.groupedCode}\n\n$WEB_CODE_EXPIRY_TEXT"

internal const val WEB_CODE_HOW_TO =
    "Open the address below in Safari on your iPhone or iPad. Tap Share, then Add to Home Screen. " +
        "Open Cong. Assistant from your Home Screen and enter the code. " +
        "Or copy this message, press and hold in the code box and tap Paste."

/** A web app code is a pairing grant that works once and expires 24 hours after it is made. */
internal const val WEB_CODE_EXPIRY_TEXT = "It works once and expires in 24 hours."

/** Opens Android's share sheet with the address and code, so they can go out by WhatsApp, SMS or email. */
@Composable
internal fun rememberWebCodeSharer(): (CreatedWebCode) -> Unit {
    val context = LocalContext.current
    return remember(context) {
        { code ->
            val send = Intent(Intent.ACTION_SEND).apply {
                type = "text/plain"
                putExtra(Intent.EXTRA_SUBJECT, "Connect Congregation Assistant")
                putExtra(Intent.EXTRA_TEXT, webCodeShareText(code))
            }
            try {
                context.startActivity(Intent.createChooser(send, "Send address and code"))
            } catch (_: ActivityNotFoundException) {
                // Nothing on this phone can send text; the card stays open to copy it instead.
            }
        }
    }
}

/**
 * Copies the same message as Share. It is marked sensitive, so Android doesn't show the code in
 * its clipboard preview or keyboard suggestions. Android 13 and later say it was copied; on
 * older phones the app says so.
 */
@Composable
internal fun rememberWebCodeCopier(): (CreatedWebCode) -> Unit {
    val context = LocalContext.current
    return remember(context) {
        { code ->
            val copied = copySensitiveTextToClipboard(context, "Address and code", webCodeShareText(code))
            if (!copied) {
                Toast.makeText(context, "Could not copy the address and code.", Toast.LENGTH_SHORT).show()
            } else if (Build.VERSION.SDK_INT < Build.VERSION_CODES.TIRAMISU) {
                Toast.makeText(context, "Copied the address and code.", Toast.LENGTH_SHORT).show()
            }
        }
    }
}

/** Opens Android's share sheet with the link, so it can go out by WhatsApp, SMS or email. */
@Composable
internal fun rememberConnectLinkSharer(): (CreatedConnectLink) -> Unit {
    val context = LocalContext.current
    return remember(context) {
        { link ->
            val send = Intent(Intent.ACTION_SEND).apply {
                type = "text/plain"
                putExtra(Intent.EXTRA_SUBJECT, "Connect Congregation Assistant")
                putExtra(Intent.EXTRA_TEXT, connectLinkShareText(link))
            }
            try {
                context.startActivity(Intent.createChooser(send, "Send connect link"))
            } catch (_: ActivityNotFoundException) {
                // Nothing on this phone can send text; the card stays open to try again.
            }
        }
    }
}

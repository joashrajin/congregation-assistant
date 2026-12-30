package za.org.congregationassistant.ui.screens

import android.Manifest
import android.content.Context
import android.content.pm.PackageManager
import androidx.activity.compose.rememberLauncherForActivityResult
import androidx.activity.result.contract.ActivityResultContracts
import androidx.compose.foundation.ExperimentalFoundationApi
import androidx.compose.foundation.Image
import androidx.compose.foundation.clickable
import androidx.compose.foundation.layout.Arrangement
import androidx.compose.foundation.layout.Column
import androidx.compose.foundation.layout.PaddingValues
import androidx.compose.foundation.layout.Row
import androidx.compose.foundation.layout.WindowInsets
import androidx.compose.foundation.layout.fillMaxSize
import androidx.compose.foundation.layout.fillMaxWidth
import androidx.compose.foundation.layout.heightIn
import androidx.compose.foundation.layout.padding
import androidx.compose.foundation.layout.safeDrawing
import androidx.compose.foundation.layout.size
import androidx.compose.foundation.layout.windowInsetsPadding
import androidx.compose.foundation.lazy.LazyColumn
import androidx.compose.foundation.lazy.rememberLazyListState
import androidx.compose.foundation.selection.selectableGroup
import androidx.compose.foundation.text.KeyboardActions
import androidx.compose.foundation.text.KeyboardOptions
import androidx.compose.foundation.text.input.InputTransformation
import androidx.compose.foundation.text.input.TextObfuscationMode
import androidx.compose.foundation.text.input.TextFieldState
import androidx.compose.foundation.text.input.maxLengthReject
import androidx.compose.foundation.text.input.setTextAndPlaceCursorAtEnd
import androidx.compose.material3.Button
import androidx.compose.material3.HorizontalDivider
import androidx.compose.material3.Icon
import androidx.compose.material3.MaterialTheme
import androidx.compose.material3.OutlinedButton
import androidx.compose.material3.OutlinedSecureTextField
import androidx.compose.material3.OutlinedTextField
import androidx.compose.material3.Text
import androidx.compose.material3.TextButton
import androidx.compose.runtime.Composable
import androidx.compose.runtime.LaunchedEffect
import androidx.compose.runtime.getValue
import androidx.compose.runtime.mutableIntStateOf
import androidx.compose.runtime.mutableStateOf
import androidx.compose.runtime.remember
import androidx.compose.runtime.setValue
import androidx.compose.runtime.withFrameNanos
import androidx.compose.ui.Alignment
import androidx.compose.ui.Modifier
import androidx.compose.ui.layout.ContentScale
import androidx.compose.ui.platform.LocalContext
import androidx.compose.ui.res.painterResource
import androidx.compose.ui.semantics.contentDescription
import androidx.compose.ui.semantics.Role
import androidx.compose.ui.semantics.heading
import androidx.compose.ui.semantics.semantics
import androidx.compose.ui.semantics.stateDescription
import androidx.compose.ui.text.input.ImeAction
import androidx.compose.ui.text.input.KeyboardType
import androidx.compose.ui.text.style.TextAlign
import androidx.compose.ui.platform.testTag
import androidx.compose.ui.unit.dp
import androidx.core.content.ContextCompat
import za.org.congregationassistant.R
import za.org.congregationassistant.data.DeviceMode
import za.org.congregationassistant.data.PairingDetails
import za.org.congregationassistant.data.PairingPayloadParser
import za.org.congregationassistant.ui.components.ButtonProgressIndicator
import za.org.congregationassistant.ui.components.SelectableChoiceRow
import za.org.congregationassistant.ui.theme.AppIcons
import za.org.congregationassistant.ui.theme.Dimens
import za.org.congregationassistant.ui.theme.accessibleOutlinedTextFieldColors

internal const val MAX_PAIRING_SERVER_LENGTH = 512
internal const val MAX_PAIRING_CODE_LENGTH = 96
internal const val PAIRING_CONNECT_BUTTON_TAG = "pairing-connect-button"
internal const val PAIRING_ADVANCED_TAG = "pairing-advanced"
internal const val PAIRING_PASTE_LINK_FIELD_TAG = "pairing-paste-link"
internal const val PAIRING_USE_LINK_TAG = "pairing-use-link"
internal const val CONNECT_LINK_OPENED_STATUS =
    "Connect link opened. Check the website and the phone name, then connect."

/** Canonical mode labels shared with contracts/fixtures/mobile-connect-links-v1.json (onboardingCopy). */
internal const val ADMIN_MODE_LABEL = "Administrator"
internal const val ADMIN_CONNECTION_HEADING = "Administrator connection"
internal const val PARTICIPANT_MODE_LABEL = "Participant"
internal const val PARTICIPANT_CONNECTION_HEADING = "Participant connection"

/** What an administrator connection is, wherever it is chosen or reviewed. */
internal const val ADMIN_CONNECTION_EXPLANATION = "Your WordPress permissions. Needs a screen lock."
private const val MAX_PASTED_LINK_LENGTH = 1024

internal typealias PairingScannerContent = @Composable (
    onResult: (String) -> Unit,
    onError: (String) -> Unit,
    onDismiss: () -> Unit,
) -> Unit

internal fun boundedPairingServerInput(value: String): String =
    value.take(MAX_PAIRING_SERVER_LENGTH)

@OptIn(ExperimentalFoundationApi::class)
internal fun setPairingCodeWithoutUndoHistory(
    state: TextFieldState,
    value: String,
) {
    state.setTextAndPlaceCursorAtEnd(value)
    state.undoState.clearHistory()
}

@Composable
fun PairingScreen(
    pairing: Boolean,
    error: String?,
    suggestedDeviceName: String,
    onPair: (
        server: String,
        code: String,
        mode: DeviceMode,
        deviceName: String,
    ) -> Unit,
    onDismissError: () -> Unit,
    hasCameraPermission: (Context) -> Boolean = { context ->
        ContextCompat.checkSelfPermission(
            context,
            Manifest.permission.CAMERA,
        ) == PackageManager.PERMISSION_GRANTED
    },
    scannerContent: PairingScannerContent = { onResult, onError, onDismiss ->
        QrScannerDialog(
            onResult = onResult,
            onError = onError,
            onDismiss = onDismiss,
        )
    },
    /** A connect link opened from outside the app; shown for checking, never connected by itself. */
    incomingLink: PairingDetails? = null,
    onIncomingLinkShown: () -> Unit = {},
) {
    var server by remember { mutableStateOf("") }
    // Pairing codes must not enter Activity saved-instance state. The
    // rememberTextFieldState helper is saveable across process recreation, so
    // keep this one-time secret only in the current composition.
    // Recreate rather than programmatically editing the state when pairing
    // starts. That also drops Compose's in-memory undo history, so a consumed
    // code cannot be restored with a hardware-keyboard undo action.
    val code = remember(pairing) { TextFieldState() }
    var pairingCodeVisible by remember(pairing) { mutableStateOf(false) }
    var mode by remember { mutableStateOf(DeviceMode.ADMIN) }
    var scannedMode by remember(pairing) { mutableStateOf<DeviceMode?>(null) }
    // Most phones pair by scanning, so the typed setup stays folded under
    // Advanced until asked for.
    var manualOpen by remember { mutableStateOf(false) }
    var deviceName by remember { mutableStateOf(suggestedDeviceName) }
    var scanStatus by remember(pairing) { mutableStateOf<Pair<String, Boolean>?>(null) }
    var scannerOpen by remember { mutableStateOf(false) }
    var successfulScanGeneration by remember { mutableIntStateOf(0) }
    // A pasted connect link holds a one-time code, so it stays out of saved state too.
    var pastedLink by remember(pairing) { mutableStateOf("") }
    val listState = rememberLazyListState()
    val context = LocalContext.current
    val textFieldColors = accessibleOutlinedTextFieldColors()
    val openScanner = {
        // A replacement scan invalidates a previously scanned credential
        // before the camera opens. An invalid or cancelled replacement must
        // never leave the old one-time grant ready to submit. Preserve an
        // explicitly typed manual draft if the user merely checks the scanner.
        if (scannedMode != null) {
            scannedMode = null
            server = ""
            setPairingCodeWithoutUndoHistory(code, "")
            pairingCodeVisible = false
        }
        scannerOpen = true
        scanStatus = null
    }
    val cameraPermission = rememberLauncherForActivityResult(
        ActivityResultContracts.RequestPermission(),
    ) { granted ->
        if (granted) {
            openScanner()
        } else {
            manualOpen = true
            scanStatus = "Camera permission was not granted. Enter the server and code under Advanced instead." to true
        }
    }

    // A scanned code, an opened connect link and a pasted one all end in the
    // same review: where it connects, this phone's name, and a tap on Connect.
    val reviewDetails: (PairingDetails, String) -> Unit = { details, status ->
        server = boundedPairingServerInput(details.server)
        setPairingCodeWithoutUndoHistory(code, details.pairingCode.take(MAX_PAIRING_CODE_LENGTH))
        pairingCodeVisible = false
        mode = details.mode
        scannedMode = details.mode
        // The scanned code replaces any typed draft on screen.
        manualOpen = false
        pastedLink = ""
        onDismissError()
        scanStatus = status to false
        successfulScanGeneration += 1
    }

    val usePastedLink = {
        try {
            reviewDetails(PairingPayloadParser.fromConnectLink(pastedLink), CONNECT_LINK_OPENED_STATUS)
        } catch (failure: IllegalArgumentException) {
            scanStatus = (failure.message ?: "This is not a valid connect link.") to true
        }
    }

    LaunchedEffect(incomingLink, pairing) {
        val link = incomingLink ?: return@LaunchedEffect
        if (pairing) return@LaunchedEffect
        reviewDetails(link, CONNECT_LINK_OPENED_STATUS)
        onIncomingLinkShown()
    }

    LaunchedEffect(successfulScanGeneration) {
        if (successfulScanGeneration == 0) return@LaunchedEffect
        // Wait for the old recovery banner to leave and the scan confirmation
        // to enter the lazy layout before deriving the stable bottom-relative
        // position. The review of the website comes just before the phone
        // name, Connect and the privacy policy.
        withFrameNanos { }
        val reviewItemIndex = (listState.layoutInfo.totalItemsCount - 4).coerceAtLeast(0)
        listState.animateScrollToItem(reviewItemIndex)
    }

    LazyColumn(
        state = listState,
        modifier = Modifier
            .fillMaxSize()
            .windowInsetsPadding(WindowInsets.safeDrawing)
            .testTag(PAIRING_SCREEN_LIST_TAG),
        contentPadding = PaddingValues(horizontal = Dimens.spaceXl, vertical = Dimens.spaceXl),
        horizontalAlignment = Alignment.CenterHorizontally,
        verticalArrangement = Arrangement.spacedBy(Dimens.spaceLg),
    ) {
        item {
            Image(
                painter = painterResource(R.drawable.ic_launcher),
                contentDescription = null,
                contentScale = ContentScale.Fit,
                modifier = Modifier.size(88.dp),
            )
        }
        item {
            Column(horizontalAlignment = Alignment.CenterHorizontally) {
                Text(
                    "Congregation Assistant",
                    style = MaterialTheme.typography.headlineLarge,
                    textAlign = TextAlign.Center,
                    modifier = Modifier.semantics { heading() },
                )
                Text(
                    "Your schedules and assignments, kept simple and secure.",
                    style = MaterialTheme.typography.bodyLarge,
                    color = MaterialTheme.colorScheme.onSurfaceVariant,
                    textAlign = TextAlign.Center,
                )
            }
        }
        if (error != null) {
            item { MessageBanner(error, isError = true, onDismiss = onDismissError) }
        }
        if (scanStatus != null) {
            item {
                MessageBanner(
                    message = scanStatus!!.first,
                    isError = scanStatus!!.second,
                    onDismiss = { scanStatus = null },
                )
            }
        }
        item {
            Button(
                onClick = {
                    if (hasCameraPermission(context)) {
                        openScanner()
                    } else {
                        cameraPermission.launch(Manifest.permission.CAMERA)
                    }
                },
                enabled = !pairing,
                modifier = Modifier.fillMaxWidth().heightIn(min = Dimens.buttonHeight),
            ) {
                Text("Scan pairing QR code")
            }
        }
        // A scanned code shows only what the person should check: where it
        // connects and this phone's name. Connecting resets the scanned state,
        // so keep that review (and Connect's progress) on screen until the
        // attempt finishes.
        val reviewing = scannedMode != null || (pairing && !manualOpen)
        if (reviewing) {
            item {
                Column(
                    modifier = Modifier.fillMaxWidth(),
                    verticalArrangement = Arrangement.spacedBy(8.dp),
                ) {
                    HorizontalDivider(modifier = Modifier.padding(top = Dimens.spaceSm))
                    Text(
                        if (mode == DeviceMode.ADMIN) {
                            ADMIN_CONNECTION_HEADING
                        } else {
                            PARTICIPANT_CONNECTION_HEADING
                        },
                        style = MaterialTheme.typography.titleMedium,
                    )
                    // An administrator's QR code or connect link: said before Connect, as typed
                    // setup says it, since Connect refuses without a screen lock.
                    if (mode == DeviceMode.ADMIN) {
                        Text(
                            ADMIN_CONNECTION_EXPLANATION,
                            style = MaterialTheme.typography.bodyMedium,
                            color = MaterialTheme.colorScheme.onSurfaceVariant,
                        )
                    }
                    // A code can come from anywhere, so the website it leads to is shown to be checked.
                    PairingPayloadParser.siteOf(server)?.let { site ->
                        Text(
                            "Connects to $site",
                            style = MaterialTheme.typography.titleMedium,
                        )
                        Text(
                            "Check that this is your congregation's website before you connect.",
                            style = MaterialTheme.typography.bodyMedium,
                            color = MaterialTheme.colorScheme.onSurfaceVariant,
                        )
                    }
                    TextButton(
                        onClick = {
                            scannedMode = null
                            server = ""
                            setPairingCodeWithoutUndoHistory(code, "")
                            pairingCodeVisible = false
                            scanStatus = null
                            manualOpen = true
                        },
                        enabled = !pairing,
                    ) {
                        Text("Use manual setup instead")
                    }
                }
            }
        } else {
            item {
                Text(
                    "Your congregation's coordinator or secretary can show you the QR code to scan, " +
                        "or send you a connect link to open on this phone.",
                    style = MaterialTheme.typography.bodyMedium,
                    color = MaterialTheme.colorScheme.onSurfaceVariant,
                    textAlign = TextAlign.Center,
                    modifier = Modifier.fillMaxWidth(),
                )
            }
            // The typed server address and code are for helpers and unusual
            // set-ups, so they stay folded under Advanced until asked for.
            item {
                PairingAdvancedToggle(
                    open = manualOpen,
                    enabled = !pairing,
                    onToggle = { manualOpen = !manualOpen },
                )
            }
            if (!manualOpen) {
                item { PrivacyPolicyButton(outlined = false, enabled = !pairing) }
                return@LazyColumn
            }
            item {
                Column(
                    modifier = Modifier.fillMaxWidth(),
                    verticalArrangement = Arrangement.spacedBy(Dimens.spaceSm),
                ) {
                    Text(
                        "Paste a connect link",
                        style = MaterialTheme.typography.titleMedium,
                        modifier = Modifier.semantics { heading() },
                    )
                    Text(
                        "If tapping the link didn't open this app, copy it from your message and paste it here.",
                        style = MaterialTheme.typography.bodyMedium,
                        color = MaterialTheme.colorScheme.onSurfaceVariant,
                    )
                    OutlinedTextField(
                        value = pastedLink,
                        onValueChange = { pastedLink = it.take(MAX_PASTED_LINK_LENGTH) },
                        label = { Text("Connect link") },
                        singleLine = true,
                        // The keyboard covers the button below, so its action key uses the link too.
                        keyboardOptions = KeyboardOptions(keyboardType = KeyboardType.Uri, imeAction = ImeAction.Go),
                        keyboardActions = KeyboardActions(onGo = { if (pastedLink.isNotBlank()) usePastedLink() }),
                        enabled = !pairing,
                        colors = textFieldColors,
                        modifier = Modifier.fillMaxWidth().testTag(PAIRING_PASTE_LINK_FIELD_TAG),
                    )
                    OutlinedButton(
                        onClick = usePastedLink,
                        enabled = !pairing && pastedLink.isNotBlank(),
                        modifier = Modifier
                            .fillMaxWidth()
                            .heightIn(min = Dimens.buttonHeight)
                            .testTag(PAIRING_USE_LINK_TAG),
                    ) {
                        Text("Use this link")
                    }
                    HorizontalDivider(modifier = Modifier.padding(vertical = Dimens.spaceSm))
                    Text(
                        "Enter the details shown in WordPress",
                        style = MaterialTheme.typography.titleMedium,
                        modifier = Modifier.semantics { heading() },
                    )
                    Text(
                        "Use these when the QR code can't be scanned, or when you were sent a code.",
                        style = MaterialTheme.typography.bodyMedium,
                        color = MaterialTheme.colorScheme.onSurfaceVariant,
                    )
                }
            }
            item {
                Column(
                    modifier = Modifier.fillMaxWidth().selectableGroup(),
                    verticalArrangement = Arrangement.spacedBy(Dimens.itemSpacing),
                ) {
                    Text(
                        "Connection type",
                        style = MaterialTheme.typography.titleMedium,
                    )
                    SelectableChoiceRow(
                        title = ADMIN_MODE_LABEL,
                        explanation = ADMIN_CONNECTION_EXPLANATION,
                        selected = mode == DeviceMode.ADMIN,
                        enabled = !pairing,
                        onSelect = { mode = DeviceMode.ADMIN },
                    )
                    SelectableChoiceRow(
                        title = PARTICIPANT_MODE_LABEL,
                        explanation = "Your own assignments and reminders.",
                        selected = mode == DeviceMode.PARTICIPANT,
                        enabled = !pairing,
                        onSelect = { mode = DeviceMode.PARTICIPANT },
                    )
                }
            }
            item {
                OutlinedTextField(
                    value = server,
                    onValueChange = { server = boundedPairingServerInput(it) },
                    label = { Text("Server address") },
                    placeholder = { Text("https://example.org/wp-json/clm-mobile/v1") },
                    singleLine = true,
                    keyboardOptions = KeyboardOptions(keyboardType = KeyboardType.Uri),
                    enabled = !pairing,
                    colors = textFieldColors,
                    modifier = Modifier.fillMaxWidth(),
                )
            }
            item {
                OutlinedSecureTextField(
                    state = code,
                    label = { Text("Pairing code") },
                    supportingText = { Text("Works once and expires after 24 hours.") },
                    trailingIcon = {
                        TextButton(
                            onClick = { pairingCodeVisible = !pairingCodeVisible },
                            enabled = !pairing,
                        ) {
                            Text(if (pairingCodeVisible) "Hide code" else "Show code")
                        }
                    },
                    inputTransformation = InputTransformation.maxLengthReject(MAX_PAIRING_CODE_LENGTH),
                    textObfuscationMode = if (pairingCodeVisible) {
                        TextObfuscationMode.Visible
                    } else {
                        TextObfuscationMode.Hidden
                    },
                    enabled = !pairing,
                    colors = textFieldColors,
                    modifier = Modifier.fillMaxWidth(),
                )
            }
        }
        item {
            OutlinedTextField(
                value = deviceName,
                onValueChange = { deviceName = it.take(120) },
                label = { Text("Name for this phone") },
                singleLine = true,
                enabled = !pairing,
                colors = textFieldColors,
                modifier = Modifier.fillMaxWidth(),
            )
        }
        item {
            Button(
                onClick = {
                    onPair(
                        server,
                        code.text.toString(),
                        mode,
                        deviceName,
                    )
                },
                enabled = !pairing &&
                    server.isNotBlank() &&
                    code.text.isNotBlank() &&
                    deviceName.isNotBlank(),
                modifier = Modifier
                    .fillMaxWidth()
                    .heightIn(min = Dimens.buttonHeight)
                    .testTag(PAIRING_CONNECT_BUTTON_TAG),
            ) {
                if (pairing) {
                    Row(
                        horizontalArrangement = Arrangement.spacedBy(10.dp),
                        verticalAlignment = Alignment.CenterVertically,
                    ) {
                        ButtonProgressIndicator(
                            modifier = Modifier.semantics {
                                contentDescription = "Connecting securely"
                            },
                        )
                        Text("Connecting securely…")
                    }
                } else {
                    Text("Connect securely")
                }
            }
        }
        item { PrivacyPolicyButton(outlined = false, enabled = !pairing) }
    }

    if (scannerOpen) {
        scannerContent(
            { raw ->
                scannerOpen = false
                try {
                    // A QR code of a connect link works the same as opening the link.
                    val details = if (PairingPayloadParser.isConnectLink(raw)) {
                        PairingPayloadParser.fromConnectLink(raw)
                    } else {
                        PairingPayloadParser.fromQr(raw)
                    }
                    // The connection type and website show just below, so the note only says what to do next.
                    reviewDetails(details, "Pairing code scanned. Check the website and the phone name, then connect.")
                } catch (failure: IllegalArgumentException) {
                    scanStatus = (failure.message ?: "This is not a valid pairing code.") to true
                }
            },
            { message ->
                // The camera failed, so open the typed setup the message points to.
                scannerOpen = false
                manualOpen = true
                scanStatus = message to true
            },
            { scannerOpen = false },
        )
    }
}

/**
 * The fold for the typed server address and code: a quiet full-width row,
 * so the QR code stays the obvious way to connect.
 */
@Composable
private fun PairingAdvancedToggle(
    open: Boolean,
    enabled: Boolean,
    onToggle: () -> Unit,
) {
    Row(
        modifier = Modifier
            .fillMaxWidth()
            .heightIn(min = Dimens.rowHeight)
            .clickable(
                enabled = enabled,
                onClickLabel = if (open) "Hide advanced options" else "Show advanced options",
                role = Role.Button,
                onClick = onToggle,
            )
            .semantics(mergeDescendants = true) {
                stateDescription = if (open) "Open" else "Closed"
            }
            .padding(horizontal = Dimens.spaceSm, vertical = Dimens.spaceSm)
            .testTag(PAIRING_ADVANCED_TAG),
        verticalAlignment = Alignment.CenterVertically,
    ) {
        Column(modifier = Modifier.weight(1f)) {
            Text("Advanced", style = MaterialTheme.typography.titleMedium)
            Text(
                "Paste a connect link, or enter a server address and code",
                style = MaterialTheme.typography.bodyMedium,
                color = MaterialTheme.colorScheme.onSurfaceVariant,
            )
        }
        Icon(
            imageVector = if (open) AppIcons.ExpandLess else AppIcons.ExpandMore,
            contentDescription = null,
        )
    }
}

internal const val PAIRING_SCREEN_LIST_TAG = "pairing-screen-list"

package za.org.congregationassistant.ui.screens

import android.graphics.Bitmap
import android.graphics.BitmapFactory
import androidx.activity.compose.BackHandler
import androidx.compose.foundation.Image
import androidx.compose.foundation.background
import androidx.compose.foundation.gestures.rememberTransformableState
import androidx.compose.foundation.gestures.transformable
import androidx.compose.foundation.layout.Arrangement
import za.org.congregationassistant.ui.theme.AppIcons
import androidx.compose.ui.semantics.Role
import androidx.compose.material3.Icon
import androidx.compose.foundation.clickable
import androidx.compose.foundation.layout.Box
import androidx.compose.foundation.layout.Column
import androidx.compose.foundation.layout.PaddingValues
import androidx.compose.foundation.layout.FlowRow
import androidx.compose.foundation.layout.Row
import androidx.compose.foundation.layout.fillMaxSize
import androidx.compose.foundation.layout.fillMaxWidth
import androidx.compose.foundation.layout.heightIn
import androidx.compose.foundation.layout.padding
import androidx.compose.foundation.layout.safeDrawingPadding
import androidx.compose.foundation.layout.size
import androidx.compose.foundation.lazy.LazyColumn
import androidx.compose.foundation.lazy.LazyListScope
import androidx.compose.foundation.lazy.items
import androidx.compose.material3.Button
import androidx.compose.material3.CircularProgressIndicator
import androidx.compose.material3.FilterChip
import androidx.compose.material3.MaterialTheme
import androidx.compose.material3.OutlinedButton
import androidx.compose.material3.OutlinedTextField
import androidx.compose.material3.Surface
import androidx.compose.material3.Text
import za.org.congregationassistant.ui.components.AppPullToRefreshBox
import androidx.compose.runtime.Composable
import androidx.compose.runtime.LaunchedEffect
import androidx.compose.runtime.getValue
import androidx.compose.runtime.key
import androidx.compose.runtime.mutableFloatStateOf
import androidx.compose.runtime.mutableStateOf
import androidx.compose.runtime.remember
import androidx.compose.runtime.saveable.rememberSaveable
import androidx.compose.runtime.setValue
import androidx.compose.ui.Alignment
import androidx.compose.ui.Modifier
import androidx.compose.ui.draw.clipToBounds
import androidx.compose.ui.geometry.Offset
import androidx.compose.ui.graphics.ImageBitmap
import androidx.compose.ui.graphics.asImageBitmap
import androidx.compose.ui.graphics.graphicsLayer
import androidx.compose.ui.layout.ContentScale
import androidx.compose.ui.layout.onSizeChanged
import androidx.compose.ui.platform.testTag
import androidx.compose.ui.semantics.contentDescription
import androidx.compose.ui.semantics.heading
import androidx.compose.ui.semantics.semantics
import androidx.compose.ui.semantics.stateDescription
import androidx.compose.ui.unit.IntSize
import androidx.compose.ui.unit.dp
import androidx.compose.ui.window.Dialog
import kotlinx.coroutines.Dispatchers
import kotlinx.coroutines.NonCancellable
import kotlinx.coroutines.ensureActive
import kotlinx.coroutines.withContext
import za.org.congregationassistant.data.MAX_TERRITORY_MAP_CARD_BYTES
import za.org.congregationassistant.data.PersonalTerritoriesState
import za.org.congregationassistant.data.PersonalTerritoryCard
import za.org.congregationassistant.data.RequestableTerritoryCard
import za.org.congregationassistant.data.TerritoryAccessMode
import za.org.congregationassistant.data.TerritoryCardDetail
import za.org.congregationassistant.data.TerritoryCardSummary
import za.org.congregationassistant.data.TerritoryGroup
import za.org.congregationassistant.data.TerritoryMapCardReference
import za.org.congregationassistant.data.TerritoryPortfolio
import za.org.congregationassistant.data.TerritoryPublisherOption
import za.org.congregationassistant.data.TerritoryRequest
import za.org.congregationassistant.data.TerritoryRequestInput
import za.org.congregationassistant.data.TerritoryIssueInput
import za.org.congregationassistant.data.TerritoryReturnInput
import za.org.congregationassistant.data.TerritoryServantCardState
import za.org.congregationassistant.data.TerritoryServantState
import za.org.congregationassistant.data.TerritoryType
import za.org.congregationassistant.ui.CardRequestsRead
import za.org.congregationassistant.ui.TerritoryDetailUiState
import za.org.congregationassistant.ui.TerritoryDialog
import za.org.congregationassistant.ui.TerritoryDialogUiState
import za.org.congregationassistant.ui.components.AppCard
import za.org.congregationassistant.ui.components.BulletRow
import za.org.congregationassistant.ui.components.InfoPanel
import za.org.congregationassistant.ui.components.InfoPanelSeverity
import za.org.congregationassistant.ui.components.LoadErrorPanel
import za.org.congregationassistant.ui.components.SavedCopyNote
import za.org.congregationassistant.ui.components.SelectableChoiceRow
import za.org.congregationassistant.ui.components.SectionHeading
import za.org.congregationassistant.ui.components.StatusBadge
import za.org.congregationassistant.ui.components.StatusKind
import za.org.congregationassistant.ui.theme.Dimens
import java.time.LocalDate
import java.util.concurrent.atomic.AtomicReference
import kotlin.coroutines.coroutineContext
import androidx.compose.material3.AlertDialog
import androidx.compose.material3.LinearProgressIndicator
import androidx.compose.material3.TextButton
import za.org.congregationassistant.data.OfflineTerritoryCard
import za.org.congregationassistant.ui.OfflineMapsUiState
import za.org.congregationassistant.ui.components.InfoTip
import za.org.congregationassistant.ui.scheduleRevisionTime

internal const val TERRITORIES_PULL_TO_REFRESH_TAG = "territories-pull-to-refresh"
internal const val TERRITORY_CARDS_LOADING_MESSAGE = "Loading territory cards…"
internal const val TERRITORY_DETAIL_TAG = "territory-detail"
internal const val TERRITORY_TYPE_FILTER_TAG = "territory-type-filter"
internal const val TERRITORY_MAP_TAG = "territory-map"
internal const val TERRITORY_OFFLINE_STATUS_TAG = "territory-offline-status"
internal const val TERRITORY_ZOOM_IN_TAG = "territory-zoom-in"
internal const val TERRITORY_ZOOM_OUT_TAG = "territory-zoom-out"
internal const val TERRITORY_ZOOM_RESET_TAG = "territory-zoom-reset"
internal const val TERRITORY_FULL_SCREEN_TAG = "territory-full-screen"
internal const val TERRITORY_REQUEST_DIALOG_TAG = "territory-request-dialog"
internal const val TERRITORY_COMPLETE_DIALOG_TAG = "territory-complete-dialog"
internal const val TERRITORY_APPROVE_DIALOG_TAG = "territory-approve-dialog"
internal const val TERRITORY_DECLINE_DIALOG_TAG = "territory-decline-dialog"
internal const val PERSONAL_TERRITORY_REQUEST_BUTTON_TAG = "personal-territory-request-button"
internal const val PERSONAL_TERRITORY_PENDING_CARD_TAG = "personal-territory-pending-card"
internal const val PERSONAL_TERRITORY_PENDING_TITLE =
    "Your request for a personal territory is waiting for an answer."

private const val TERRITORY_BITMAP_MAX_PIXELS = 24_000_000L
private const val TERRITORY_MIN_ZOOM = 1f
private const val TERRITORY_MAX_ZOOM = 4f
private const val TERRITORY_ZOOM_STEP = 1.35f

/** Static S-12 card library for an authorized WordPress account. Card
 * geometry stays read-only; requests and completion are separate actions.
 * On a territory servant's phone ([servant]) every card says who has it, and
 * cards can be given out and marked returned, and the S-13 shared. */
@Composable
fun TerritoriesScreen(
    portfolio: TerritoryPortfolio?,
    detailState: TerritoryDetailUiState?,
    loading: Boolean,
    onRefresh: () -> Unit,
    onOpenCard: (territoryId: String) -> Unit,
    onCloseCard: () -> Unit,
    requests: List<TerritoryRequest>? = null,
    /** Opened from an Inbox item about a card request: Card requests come before everything else. */
    cardRequests: CardRequestsRead? = null,
    requestCards: List<RequestableTerritoryCard> = emptyList(),
    /**
     * The groups this phone may request a card for: its own card list's, never the territory
     * servant's list of every group, which WordPress would refuse requests for.
     */
    requestGroups: List<TerritoryGroup> = portfolio?.groups.orEmpty(),
    canRequest: Boolean = false,
    canComplete: Boolean = false,
    canManage: Boolean = false,
    actionSaving: Boolean = false,
    dialogState: TerritoryDialogUiState? = null,
    onOpenDialog: (TerritoryDialog) -> Unit = {},
    onCloseDialog: () -> Unit = {},
    onClearDialogError: () -> Unit = {},
    onRequestCard: (TerritoryRequestInput) -> Unit = {},
    onCompleteCard: (territoryId: String, dateCompleted: String?) -> Unit = { _, _ -> },
    onApproveRequest: (
        request: TerritoryRequest,
        assigneeType: String,
        circuitOverseerName: String?,
        dateAssigned: String?,
        /** The card chosen for a request that names none (territory servant only). */
        territoryId: String?,
    ) -> Unit = { _, _, _, _, _ -> },
    onDeclineRequest: (requestId: String) -> Unit = {},
    offlineMaps: OfflineMapsUiState = OfflineMapsUiState(),
    offlineCards: List<OfflineTerritoryCard> = emptyList(),
    onSaveOffline: () -> Unit = {},
    onRemoveOffline: () -> Unit = {},
    /** Offline maps are for phones that hold the card list themselves, not a publisher's servant phone. */
    canSaveOffline: Boolean = true,
    /** The territory servant's tools; null on any other phone, which then works as before. */
    servant: TerritoryServantState? = null,
    onGiveOut: (TerritoryIssueInput) -> Unit = {},
    onMarkReturned: (TerritoryReturnInput) -> Unit = {},
    onOpenRecord: () -> Unit = {},
    personalTerritories: PersonalTerritoriesState? = null,
    onReturnPersonalCard: (territoryId: String, dateCompleted: String) -> Unit = { _, _ -> },
    onRequestPersonalTerritory: (note: String?) -> Unit = {},
    loadError: String? = null,
) {
    val effectiveSaving = actionSaving || dialogState?.saving == true
    val dialogError = dialogState?.error
    // The type of card the list shows; null is every card. Kept here, so that Back from a card finds it again.
    var shownType by rememberSaveable { mutableStateOf<String?>(null) }
    BackHandler(enabled = detailState != null, onBack = onCloseCard)
    if (detailState == null) {
        TerritoryPortfolioContent(
            portfolio = portfolio,
            shownType = shownType,
            onShowType = { shownType = it },
            loading = loading,
            onRefresh = onRefresh,
            onOpenCard = onOpenCard,
            requests = requests,
            cardRequests = cardRequests,
            canRequest = canRequest && requestGroups.isNotEmpty(),
            canManage = canManage,
            actionSaving = effectiveSaving,
            onShowRequestDialog = { onOpenDialog(TerritoryDialog.RequestCard) },
            onApproveRequest = { onOpenDialog(TerritoryDialog.ApproveRequest(it.id)) },
            onDeclineRequest = { onOpenDialog(TerritoryDialog.DeclineRequest(it.id)) },
            offlineMaps = offlineMaps,
            offlineCards = offlineCards,
            onSaveOffline = onSaveOffline,
            onRemoveOffline = onRemoveOffline,
            canSaveOffline = canSaveOffline,
            servant = servant,
            onOpenRecord = onOpenRecord,
            personalTerritories = personalTerritories,
            onShowPersonalRequestDialog = { onOpenDialog(TerritoryDialog.RequestPersonal) },
            loadError = loadError,
        )
        when (val activeDialog = dialogState?.dialog) {
            TerritoryDialog.RequestPersonal -> if (personalTerritories != null) {
                PersonalTerritoryRequestDialog(
                    actionSaving = effectiveSaving,
                    serverError = dialogError,
                    onClearError = onClearDialogError,
                    onDismiss = onCloseDialog,
                    onSubmit = onRequestPersonalTerritory,
                )
            }
            TerritoryDialog.RequestCard -> if (canRequest) {
                TerritoryRequestDialog(
                    groups = requestGroups,
                    cards = requestCards,
                    actionSaving = effectiveSaving,
                    serverError = dialogError,
                    onClearError = onClearDialogError,
                    onDismiss = onCloseDialog,
                    onSubmit = onRequestCard,
                )
            }
            is TerritoryDialog.ApproveRequest -> {
                requests?.firstOrNull { it.id == activeDialog.requestId }?.let { request ->
                    TerritoryApproveDialog(
                        request = request,
                        actionSaving = effectiveSaving,
                        serverError = dialogError,
                        onClearError = onClearDialogError,
                        onDismiss = onCloseDialog,
                        onConfirm = { assigneeType, name, date, territoryId ->
                            onApproveRequest(request, assigneeType, name, date, territoryId)
                        },
                        // A territory servant chooses the card for a request that names none.
                        freeCards = servant?.let { freeCardsForRequest(it, request) }?.takeIf { request.territoryId == null },
                        today = servant?.today,
                    )
                }
            }
            is TerritoryDialog.DeclineRequest -> {
                requests?.firstOrNull { it.id == activeDialog.requestId }?.let { request ->
                    TerritoryDeclineDialog(
                        request = request,
                        actionSaving = effectiveSaving,
                        serverError = dialogError,
                        onDismiss = onCloseDialog,
                        onConfirm = { onDeclineRequest(request.id) },
                    )
                }
            }
            else -> Unit
        }
        return
    }

    val detail = detailState.detail
    if (detail == null) {
        TerritoryOpeningContent(
            loading = detailState.loading,
            error = detailState.error,
            onBack = onCloseCard,
            onRetry = { onOpenCard(detailState.territoryId) },
        )
        return
    }

    // A saved copy is read-only; changing it needs the server.
    val servantCard = servant?.takeIf { detailState.offlineSavedAt == null }?.let { tools ->
        tools.cardState(detail.territoryId)?.let { state ->
            ServantCard(
                state = state,
                groupLabel = state.groupId?.let { id -> tools.portfolio.groups.firstOrNull { it.id == id }?.label },
                today = tools.today,
                publishers = tools.publishers,
            )
        }
    }
    val personalCard = personalTerritories?.takeIf { detailState.offlineSavedAt == null }?.let { personal ->
        personal.cards.firstOrNull { it.territoryId == detail.territoryId }?.let { card ->
            PersonalCardContext(card = card, today = personal.today)
        }
    }
    TerritoryDetailContent(
        detail = detail,
        cardImageJpeg = detailState.mapImage,
        loading = detailState.loading,
        error = detailState.error,
        offlineSavedAt = detailState.offlineSavedAt,
        // A saved copy is read-only; marking it complete needs the server.
        canComplete = canComplete && detailState.offlineSavedAt == null,
        actionSaving = effectiveSaving,
        dialogState = dialogState,
        onOpenDialog = onOpenDialog,
        onCloseDialog = onCloseDialog,
        onClearDialogError = onClearDialogError,
        onBack = onCloseCard,
        onRetry = { onOpenCard(detailState.territoryId) },
        onCompleteCard = onCompleteCard,
        servantCard = servantCard,
        onGiveOut = onGiveOut,
        onMarkReturned = onMarkReturned,
        personalCard = personalCard,
        onReturnPersonalCard = onReturnPersonalCard,
    )
}

/** What a territory servant's card page needs: who has the card, its group's name, and today. */
private data class ServantCard(
    val state: TerritoryServantCardState,
    val groupLabel: String?,
    val today: String,
    val publishers: List<TerritoryPublisherOption> = emptyList(),
)

private data class PersonalCardContext(
    val card: PersonalTerritoryCard,
    val today: String,
)

/**
 * What Card requests says above its list when an Inbox item about one led there. The list is
 * from before that item until it has been read again, so it never says that there are none, nor
 * passes for the latest, before then.
 */
internal fun cardRequestsMessage(read: CardRequestsRead?, requests: List<TerritoryRequest>?): String? = when (read) {
    null -> null
    CardRequestsRead.LOADING -> "Loading card requests…"
    CardRequestsRead.FAILED -> "The card requests could not be loaded. Pull down to try again."
    CardRequestsRead.LOADED -> "No card requests.".takeIf { requests.isNullOrEmpty() }
}

@Composable
private fun TerritoryPortfolioContent(
    portfolio: TerritoryPortfolio?,
    shownType: String?,
    onShowType: (String?) -> Unit,
    loading: Boolean,
    onRefresh: () -> Unit,
    onOpenCard: (String) -> Unit,
    requests: List<TerritoryRequest>?,
    cardRequests: CardRequestsRead?,
    canRequest: Boolean,
    canManage: Boolean,
    actionSaving: Boolean,
    onShowRequestDialog: () -> Unit,
    onApproveRequest: (TerritoryRequest) -> Unit,
    onDeclineRequest: (TerritoryRequest) -> Unit,
    offlineMaps: OfflineMapsUiState,
    offlineCards: List<OfflineTerritoryCard>,
    onSaveOffline: () -> Unit,
    onRemoveOffline: () -> Unit,
    canSaveOffline: Boolean,
    servant: TerritoryServantState?,
    onOpenRecord: () -> Unit,
    personalTerritories: PersonalTerritoriesState? = null,
    onShowPersonalRequestDialog: () -> Unit = {},
    loadError: String? = null,
) {
    val requestsMessage = cardRequestsMessage(cardRequests, requests)
    val typesInUse = remember(portfolio) { territoryTypesInUse(portfolio?.cards.orEmpty()) }
    // A type that no card has any more is not filtered by: every card shows again.
    val activeType = shownType?.takeIf { type -> typesInUse.size > 1 && typesInUse.any { it.first == type } }
    val cardRequestItems: LazyListScope.() -> Unit = {
        if (!requests.isNullOrEmpty() || requestsMessage != null) {
            item {
                SectionHeading("Card requests")
            }
            if (requestsMessage != null) {
                item {
                    InfoPanel(
                        message = requestsMessage,
                        severity = if (cardRequests == CardRequestsRead.FAILED) InfoPanelSeverity.Error else InfoPanelSeverity.Info,
                        live = true,
                    )
                }
            }
            items(requests.orEmpty(), key = TerritoryRequest::id) { request ->
                TerritoryRequestCard(
                    request = request,
                    canManage = canManage,
                    canChooseCard = servant != null,
                    approvalBlock = servant?.let { territoryRequestApprovalBlock(it, request) },
                    timeZone = servant?.timeZone,
                    actionSaving = actionSaving,
                    onApprove = { onApproveRequest(request) },
                    onDecline = { onDeclineRequest(request) },
                )
            }
        }
    }
    AppPullToRefreshBox(
        isRefreshing = loading,
        onRefresh = { if (!loading) onRefresh() },
        modifier = Modifier
            .fillMaxSize()
            .testTag(TERRITORIES_PULL_TO_REFRESH_TAG),
    ) {
        LazyColumn(
            modifier = Modifier.fillMaxSize(),
            contentPadding = PaddingValues(
                horizontal = Dimens.screenPadding,
                vertical = Dimens.screenPaddingVertical,
            ),
            verticalArrangement = Arrangement.spacedBy(Dimens.listSpacing),
        ) {
            if (cardRequests != null) cardRequestItems()
            // Only a narrowed list needs saying; a full list speaks for itself.
            if (personalTerritories != null) {
                item { SectionHeading("My territories") }
                if (personalTerritories.cards.isEmpty()) {
                    item {
                        InfoPanel(
                            title = "No personal territory cards",
                            message = "You do not have any personal territory cards checked out right now.",
                            severity = InfoPanelSeverity.Info,
                        )
                    }
                } else {
                    items(personalTerritories.cards, key = { "personal-${it.assignmentId}" }) { card ->
                        AppCard(
                            modifier = Modifier
                                .fillMaxWidth()
                                .clickable(role = Role.Button) { onOpenCard(card.territoryId) },
                        ) {
                            Column(
                                modifier = Modifier.padding(Dimens.cardPadding),
                                verticalArrangement = Arrangement.spacedBy(Dimens.spaceXs),
                            ) {
                                Row(
                                    modifier = Modifier.fillMaxWidth(),
                                    horizontalArrangement = Arrangement.spacedBy(Dimens.spaceSm),
                                    verticalAlignment = Alignment.CenterVertically,
                                ) {
                                    // The title takes what the badge leaves, so a long or large one wraps beside it.
                                    Text(
                                        text = if (card.locality != null) "Territory ${card.number} · ${card.locality}" else "Territory ${card.number}",
                                        style = MaterialTheme.typography.titleMedium,
                                        modifier = Modifier.weight(1f),
                                    )
                                    if (card.isOverdue || card.isDueSoon) {
                                        StatusBadge(
                                            label = if (card.isOverdue) "Overdue" else "Due soon",
                                            kind = if (card.isOverdue) StatusKind.Cancelled else StatusKind.NeedsReview,
                                        )
                                    }
                                }
                                specialTerritoryTypeLabel(card.territoryType)?.let {
                                    StatusBadge(kind = StatusKind.Neutral, label = it)
                                }
                                Text(
                                    text = "Assigned ${territoryShortDate(card.dateAssigned)} · Due ${territoryShortDate(card.dueDate)}",
                                    style = MaterialTheme.typography.bodyMedium,
                                    color = MaterialTheme.colorScheme.onSurfaceVariant,
                                )
                            }
                        }
                    }
                }
                val openPersonalRequests = personalTerritoryOpenRequests(personalTerritories.requests)
                val decidedPersonalRequests = personalTerritoryDecidedRequests(personalTerritories.requests)
                if (openPersonalRequests.isNotEmpty()) {
                    item(key = "personal-territory-pending") {
                        InfoPanel(
                            title = PERSONAL_TERRITORY_PENDING_TITLE,
                            message = personalTerritoryPendingDetails(openPersonalRequests),
                            severity = InfoPanelSeverity.Info,
                            modifier = Modifier.testTag(PERSONAL_TERRITORY_PENDING_CARD_TAG),
                        )
                    }
                } else {
                    item(key = "personal-territory-request") {
                        OutlinedButton(
                            onClick = onShowPersonalRequestDialog,
                            enabled = !loading && !actionSaving,
                            modifier = Modifier
                                .fillMaxWidth()
                                .heightIn(min = Dimens.buttonHeight)
                                .testTag(PERSONAL_TERRITORY_REQUEST_BUTTON_TAG),
                        ) {
                            Text("Request a personal territory")
                        }
                    }
                }
                if (decidedPersonalRequests.isNotEmpty()) {
                    items(decidedPersonalRequests, key = { "personal-req-${it.id}" }) { req ->
                        BulletRow(text = personalTerritoryRequestLine(req))
                    }
                }
            }
            if (portfolio?.accessMode == TerritoryAccessMode.ALLOCATED) {
                item {
                    Text(
                        "Cards for your groups",
                        style = MaterialTheme.typography.bodyMedium,
                        color = MaterialTheme.colorScheme.onSurfaceVariant,
                    )
                }
            }
            if (servant != null && servant.recordServiceYears.isNotEmpty()) {
                item {
                    OutlinedButton(
                        onClick = onOpenRecord,
                        enabled = !loading,
                        modifier = Modifier
                            .fillMaxWidth()
                            .heightIn(min = Dimens.buttonHeight)
                            .testTag(TERRITORY_RECORD_BUTTON_TAG),
                    ) {
                        Text("S-13 territory record")
                    }
                }
            }
            if (
                canSaveOffline &&
                (portfolio?.cards.orEmpty().any { it.hasPreview } || offlineMaps.savedCount > 0)
            ) {
                item {
                    OfflineMapsCard(
                        state = offlineMaps,
                        enabled = !loading && portfolio != null,
                        onSave = onSaveOffline,
                        onRemove = onRemoveOffline,
                    )
                }
            }
            if (canRequest) {
                item {
                    OutlinedButton(
                        onClick = onShowRequestDialog,
                        enabled = !loading && !actionSaving,
                        modifier = Modifier
                            .fillMaxWidth()
                            .heightIn(min = Dimens.buttonHeight),
                    ) {
                        Text("Request a territory card")
                    }
                }
            }
            if (cardRequests == null) cardRequestItems()

            when {
                portfolio == null && !loading && offlineCards.isNotEmpty() -> {
                    item {
                        InfoPanel(
                            title = "Showing maps saved on this phone",
                            message = "Refresh when you're back online for the latest cards.",
                            severity = InfoPanelSeverity.Info,
                        )
                    }
                    items(offlineCards, key = { it.detail.territoryId }) { saved ->
                        TerritorySummaryCard(card = saved.detail.toSummary(), onOpenCard = onOpenCard)
                    }
                }
                // A publisher with cards of their own has no congregation or group list to miss.
                portfolio == null && personalTerritories != null && servant == null -> Unit
                portfolio == null -> item {
                    if (loading) {
                        InfoPanel(
                            message = TERRITORY_CARDS_LOADING_MESSAGE,
                            severity = InfoPanelSeverity.Info,
                        )
                    } else {
                        LoadErrorPanel(
                            title = "Territory cards unavailable",
                            message = loadError ?: "Couldn’t load territory cards. Check your connection and try again.",
                            loading = false,
                            onRetry = onRefresh,
                        )
                    }
                }
                portfolio.cards.isEmpty() -> item {
                    InfoPanel(
                        title = "No territory cards available",
                        message = if (portfolio.accessMode == TerritoryAccessMode.ALLOCATED) {
                            "No active territory cards are currently allocated to your group."
                        } else {
                            "No active territory cards yet."
                        },
                        severity = InfoPanelSeverity.Info,
                    )
                }
                else -> {
                    if (typesInUse.size > 1) {
                        item(key = "territory-types") {
                            TerritoryTypeFilter(
                                total = portfolio.cards.size,
                                types = typesInUse,
                                selected = activeType,
                                onSelect = onShowType,
                            )
                        }
                    }
                    items(
                        portfolio.cards.filter { activeType == null || it.territoryType == activeType },
                        key = TerritoryCardSummary::territoryId,
                    ) { card ->
                        TerritorySummaryCard(
                            card = card,
                            onOpenCard = onOpenCard,
                            status = servant?.cardState(card.territoryId)?.let { territoryServantCardStatus(it) },
                        )
                    }
                }
            }
        }
    }
}

/** Shows the cards of one type. Only drawn while the list has more than one. */
@Composable
private fun TerritoryTypeFilter(
    total: Int,
    types: List<Pair<String, Int>>,
    selected: String?,
    onSelect: (String?) -> Unit,
) {
    FlowRow(
        modifier = Modifier.fillMaxWidth().testTag(TERRITORY_TYPE_FILTER_TAG),
        horizontalArrangement = Arrangement.spacedBy(Dimens.spaceXs),
        verticalArrangement = Arrangement.spacedBy(Dimens.spaceXs),
    ) {
        FilterChip(
            selected = selected == null,
            onClick = { onSelect(null) },
            label = { Text("All $total") },
        )
        types.forEach { (type, count) ->
            FilterChip(
                selected = selected == type,
                onClick = { onSelect(type) },
                label = { Text("${territoryTypeLabel(type)} $count") },
            )
        }
    }
}

@Composable
private fun OfflineMapsCard(
    state: OfflineMapsUiState,
    enabled: Boolean,
    onSave: () -> Unit,
    onRemove: () -> Unit,
) {
    var confirmRemove by remember { mutableStateOf(false) }
    AppCard {
        Row(verticalAlignment = Alignment.CenterVertically) {
            Text(
                when {
                    state.saving -> "Saving maps… ${state.progressDone} of ${state.progressTotal}"
                    state.savedCount == 1 -> "1 map saved for offline use"
                    state.savedCount > 1 -> "${state.savedCount} maps saved for offline use"
                    else -> "Offline maps"
                },
                style = MaterialTheme.typography.titleSmall,
                modifier = Modifier.weight(1f).testTag(TERRITORY_OFFLINE_STATUS_TAG),
            )
            InfoTip(text = OFFLINE_MAPS_INFO, topic = "offline maps")
        }
        if (state.saving) {
            LinearProgressIndicator(
                progress = {
                    if (state.progressTotal == 0) 0f else state.progressDone.toFloat() / state.progressTotal
                },
                modifier = Modifier.fillMaxWidth(),
            )
        } else {
            FlowRow(
                modifier = Modifier.fillMaxWidth(),
                horizontalArrangement = Arrangement.spacedBy(Dimens.spaceSm),
                verticalArrangement = Arrangement.spacedBy(Dimens.spaceXs),
            ) {
                OutlinedButton(
                    onClick = onSave,
                    enabled = enabled,
                    modifier = Modifier.heightIn(min = Dimens.buttonHeight),
                ) {
                    Text(if (state.savedCount > 0) "Update" else "Save maps offline")
                }
                if (state.savedCount > 0) {
                    TextButton(
                        onClick = { confirmRemove = true },
                        modifier = Modifier.heightIn(min = Dimens.buttonHeight),
                    ) {
                        Text("Remove")
                    }
                }
            }
        }
        state.message?.let { message ->
            Text(
                message,
                style = MaterialTheme.typography.bodyMedium,
                color = MaterialTheme.colorScheme.onSurfaceVariant,
            )
        }
    }
    if (confirmRemove) {
        AlertDialog(
            onDismissRequest = { confirmRemove = false },
            properties = secureDialogProperties(),
            title = {
                SecureDialogWindow()
                Text("Remove offline maps?")
            },
            text = { Text("The maps saved on this phone are deleted. Cards still open online.") },
            confirmButton = {
                TextButton(
                    onClick = {
                        confirmRemove = false
                        onRemove()
                    },
                ) { Text("Remove") }
            },
            dismissButton = {
                TextButton(onClick = { confirmRemove = false }) { Text("Keep") }
            },
        )
    }
}

internal const val OFFLINE_MAPS_INFO =
    "Saves the map of each card in this list on this phone, encrypted, so you can open it " +
        "without a connection. Up to 20 cards per tap. Saved maps are removed when you " +
        "disconnect or a card leaves your list."

internal fun TerritoryCardDetail.toSummary(): TerritoryCardSummary = TerritoryCardSummary(
    territoryId = territoryId,
    number = number,
    locality = locality,
    allocationType = allocationType,
    allocationPurpose = allocationPurpose,
    responsibleLabel = responsibleLabel,
    assignedDate = assignedDate,
    estimatedCompletionDate = estimatedCompletionDate,
    hasPreview = mapCard != null,
    territoryType = territoryType,
)

@Composable
private fun TerritorySummaryCard(
    card: TerritoryCardSummary,
    onOpenCard: (String) -> Unit,
    /** Who has the card, on a territory servant's phone. */
    status: String? = null,
) {
    val place = "territory ${card.number}, ${territoryLocalityLabel(card.locality)}"
    AppCard(
        modifier = Modifier
            .semantics(mergeDescendants = true) {}
            .clickable(
                onClickLabel = if (card.hasPreview) "Preview $place" else "View details for $place",
                role = Role.Button,
            ) { onOpenCard(card.territoryId) },
    ) {
        Row(
            modifier = Modifier.fillMaxWidth(),
            horizontalArrangement = Arrangement.spacedBy(Dimens.spaceMd),
            verticalAlignment = Alignment.Top,
        ) {
            Column(
                modifier = Modifier.weight(1f),
                verticalArrangement = Arrangement.spacedBy(Dimens.spaceXs),
            ) {
                Text(
                    "#${card.number} · ${territoryLocalityLabel(card.locality)}",
                    style = MaterialTheme.typography.titleLarge,
                    modifier = Modifier.semantics { heading() },
                )
                specialTerritoryTypeLabel(card.territoryType)?.let {
                    StatusBadge(kind = StatusKind.Neutral, label = it)
                }
                Text(
                    territorySummaryLine(card.responsibleLabel, card.allocationPurpose),
                    style = MaterialTheme.typography.bodyLarge,
                )
                status?.let {
                    Text(
                        it,
                        style = MaterialTheme.typography.bodyLarge,
                        color = MaterialTheme.colorScheme.primary,
                    )
                }
                // Short dates keep each row on one line; the card's detail has the long form.
                card.assignedDate?.let { TerritoryLabelValue("Assigned", shortDate(it)) }
                card.estimatedCompletionDate?.let {
                    TerritoryLabelValue("Target", shortDate(it))
                }
                if (!card.hasPreview) {
                    StatusBadge(kind = StatusKind.Neutral, label = "No preview")
                }
            }
            Icon(
                imageVector = AppIcons.ChevronRight,
                contentDescription = null,
                tint = MaterialTheme.colorScheme.onSurfaceVariant,
                modifier = Modifier.padding(top = Dimens.spaceXs),
            )
        }
    }
}

@Composable
private fun TerritoryRequestCard(
    request: TerritoryRequest,
    canManage: Boolean,
    /** A territory servant chooses the card for a request that names none, so it can be approved here. */
    canChooseCard: Boolean,
    /** Why the territory servant can't approve it now (its card is out, say); only Decline is offered then. */
    approvalBlock: String? = null,
    /** The site's time zone on a territory servant's phone, which shows the request's days as the congregation's. */
    timeZone: String? = null,
    actionSaving: Boolean,
    onApprove: () -> Unit,
    onDecline: () -> Unit,
) {
    AppCard {
        Row(
            modifier = Modifier.fillMaxWidth(),
            horizontalArrangement = Arrangement.spacedBy(Dimens.spaceSm),
            verticalAlignment = Alignment.Top,
        ) {
            Text(
                requestTitle(request),
                style = MaterialTheme.typography.titleMedium,
                modifier = Modifier.weight(1f).semantics { heading() },
            )
            StatusBadge(
                kind = when (request.status) {
                    "approved" -> StatusKind.Active
                    "declined" -> StatusKind.Cancelled
                    else -> StatusKind.NeedsReview
                },
                label = when (request.status) {
                    "approved" -> "Approved"
                    "declined" -> "Declined"
                    else -> "Open"
                },
            )
        }
        request.requesterName?.let { TerritoryLabelValue("Asked for by", it) }
        request.note?.let { TerritoryLabelValue("Note", it) }
        TerritoryLabelValue("Requested", friendlyDate(territoryRequestDay(request.createdAt, timeZone)))
        request.resolvedAt?.let {
            TerritoryLabelValue("Decided", friendlyDate(territoryRequestDay(it, timeZone)))
        }
        if (canManage && request.status == "open") {
            FlowRow(
                modifier = Modifier.fillMaxWidth(),
                horizontalArrangement = Arrangement.spacedBy(Dimens.spaceSm),
                verticalArrangement = Arrangement.spacedBy(Dimens.spaceXs),
            ) {
                if (approvalBlock == null) {
                    Button(
                        onClick = onApprove,
                        enabled = !actionSaving,
                        modifier = Modifier.heightIn(min = Dimens.buttonHeight),
                    ) {
                        Text(if (actionSaving) "Working…" else "Approve")
                    }
                }
                OutlinedButton(
                    onClick = onDecline,
                    enabled = !actionSaving,
                    modifier = Modifier.heightIn(min = Dimens.buttonHeight),
                ) {
                    Text("Decline")
                }
            }
            if (request.territoryId == null && !canChooseCard) {
                Text(
                    "Open-ended requests need a specific card chosen in WordPress before approval.",
                    style = MaterialTheme.typography.bodyMedium,
                    color = MaterialTheme.colorScheme.onSurfaceVariant,
                )
            }
            approvalBlock?.let {
                Text(
                    it,
                    style = MaterialTheme.typography.bodyMedium,
                    color = MaterialTheme.colorScheme.onSurfaceVariant,
                )
            }
        }
    }
}

internal fun requestTitle(request: TerritoryRequest): String {
    val number = request.territoryNumber
    return if (number != null) {
        val base = "Territory $number" + if (request.territoryLocality.isNullOrBlank()) {
            ""
        } else {
            " · ${request.territoryLocality}"
        }
        request.territoryType?.let { withTerritoryType(base, it) } ?: base
    } else {
        "Any available card"
    }
}

/** A card can be requested only while it is free and not already requested. */
internal fun isRequestable(card: RequestableTerritoryCard): Boolean =
    card.holder == null && !card.requestPending

internal fun requestableCardTitle(card: RequestableTerritoryCard): String =
    card.locality?.let { "Territory ${card.number} · $it" } ?: "Territory ${card.number}"

/** Why a card is or is not available, naming who holds it when it is checked out. */
internal fun requestableCardStatus(card: RequestableTerritoryCard): String {
    val holder = card.holder
    return when {
        holder != null -> {
            val who = when {
                holder.isYou -> "you"
                holder.type == "circuit_overseer" ->
                    holder.name?.let { "$it (circuit overseer)" } ?: "the circuit overseer"
                holder.type == "group" -> holder.name ?: "the whole group"
                else -> holder.name ?: "another overseer"
            }
            holder.since?.let { "With $who since ${shortDate(it)}" } ?: "With $who"
        }
        card.requestPending -> "Already requested for this group"
        else -> "Available"
    }
}

@Composable
internal fun TerritoryRequestDialog(
    groups: List<TerritoryGroup>,
    cards: List<RequestableTerritoryCard>,
    actionSaving: Boolean,
    onDismiss: () -> Unit,
    onSubmit: (TerritoryRequestInput) -> Unit,
    serverError: String? = null,
    onClearError: () -> Unit = {},
) {
    var note by rememberSaveable { mutableStateOf("") }
    var selectedGroupId by rememberSaveable { mutableStateOf(groups.firstOrNull()?.id) }
    var selectedTerritoryId by rememberSaveable { mutableStateOf<String?>(null) }
    var validationError by rememberSaveable { mutableStateOf<String?>(null) }
    val activeGroupId = selectedGroupId?.takeIf { id -> groups.any { it.id == id } } ?: groups.firstOrNull()?.id
    val groupCards = cards.filter { it.groupId == activeGroupId }
    val activeTerritoryId = selectedTerritoryId?.takeIf { id ->
        groupCards.any { it.territoryId == id && isRequestable(it) }
    }
    val activeError = validationError ?: serverError
    val errorTitle = if (validationError != null) "Check the request" else "Request not sent"
    TerritoryLazyActionDialog(
        dialogTag = TERRITORY_REQUEST_DIALOG_TAG,
        title = "Request a territory card",
        subtitle = "Choose a free card, or ask a territory manager for any available card for the group.",
        dismissOnClickOutside = !actionSaving,
        actionSaving = actionSaving,
        activeError = activeError,
        errorTitle = errorTitle,
        hasServerError = serverError != null,
        savingLabel = "Sending…",
        confirmLabel = "Send request",
        keepsSizeWithKeyboard = true,
        pinActionsToFooter = true,
        onConfirm = {
            val groupId = activeGroupId
            if (groupId == null) {
                validationError = "Choose the group this request is for."
                return@TerritoryLazyActionDialog
            }
            validationError = null
            onClearError()
            onSubmit(
                TerritoryRequestInput(
                    territoryId = activeTerritoryId,
                    groupId = groupId,
                    note = note.trim(),
                ),
            )
        },
        onDismiss = onDismiss,
    ) {
        item {
            SectionHeading("Group")
        }
        items(groups, key = TerritoryGroup::id) { group ->
            SelectableChoiceRow(
                title = group.label,
                explanation = "Request for this group",
                selected = activeGroupId == group.id,
                enabled = !actionSaving,
                onSelect = {
                    if (activeGroupId != group.id) {
                        selectedGroupId = group.id
                        selectedTerritoryId = null
                    }
                    validationError = null
                    onClearError()
                },
            )
        }
        item {
            SectionHeading("Card")
        }
        item {
            SelectableChoiceRow(
                title = "Any available card",
                explanation = "A territory manager chooses the card",
                selected = activeTerritoryId == null,
                enabled = !actionSaving,
                onSelect = {
                    selectedTerritoryId = null
                    validationError = null
                    onClearError()
                },
            )
        }
        items(groupCards, key = RequestableTerritoryCard::territoryId) { card ->
            SelectableChoiceRow(
                title = withTerritoryType(requestableCardTitle(card), card.territoryType),
                explanation = requestableCardStatus(card),
                selected = activeTerritoryId == card.territoryId,
                enabled = !actionSaving && isRequestable(card),
                onSelect = {
                    selectedTerritoryId = card.territoryId
                    validationError = null
                    onClearError()
                },
            )
        }
        item {
            OutlinedTextField(
                value = note,
                onValueChange = { value ->
                    note = value.take(500)
                    validationError = null
                    onClearError()
                },
                enabled = !actionSaving,
                label = { Text("Note for the manager") },
                placeholder = { Text("Optional") },
                minLines = 2,
                modifier = Modifier.fillMaxWidth(),
            )
        }
    }
}

@Composable
internal fun TerritoryCompleteDialog(
    territoryNumber: Int,
    actionSaving: Boolean,
    onDismiss: () -> Unit,
    onConfirm: (dateCompleted: String?) -> Unit,
    assignedDate: String? = null,
    today: String? = null,
    serverError: String? = null,
    onClearError: () -> Unit = {},
) {
    // What is typed is only found again for the same card: FieldServiceMeetingDialogs.kt says why.
    key(territoryNumber) {
        val dateBounds = territoryDateBounds(today = today, notBefore = assignedDate)
        var date by rememberSaveable(territoryNumber) { mutableStateOf(dateBounds.endInclusive.toString()) }
        var validationError by rememberSaveable(territoryNumber) { mutableStateOf<String?>(null) }
        val activeError = validationError ?: serverError
        val errorTitle = if (validationError != null) "Check the date" else "Could not mark complete"
        TerritoryActionDialog(
            dialogTag = TERRITORY_COMPLETE_DIALOG_TAG,
            title = "Mark territory $territoryNumber complete?",
            subtitle = "The card leaves your open list. Managers can still correct the date in WordPress.",
            dismissOnClickOutside = !actionSaving,
            actionSaving = actionSaving,
            activeError = activeError,
            errorTitle = errorTitle,
            hasServerError = serverError != null,
            confirmLabel = "Mark complete",
            onConfirm = {
                val parsed = runCatching { LocalDate.parse(date.trim()) }.getOrNull()
                if (parsed == null) {
                    validationError = "Choose a completion date."
                    return@TerritoryActionDialog
                }
                validationError = null
                onClearError()
                onConfirm(parsed.toString())
            },
            onDismiss = onDismiss,
        ) {
            val selectedDate = runCatching { LocalDate.parse(date.trim()) }.getOrNull()
            SecureDatePickerField(
                label = "Completion date",
                date = selectedDate,
                earliest = dateBounds.start,
                latest = dateBounds.endInclusive,
                enabled = !actionSaving,
                labelIsHeading = false,
                buttonTestTag = TERRITORY_COMPLETE_DATE_TAG,
                defaultSelected = dateBounds.endInclusive,
                onPick = { picked ->
                    date = picked.toString()
                    validationError = null
                    onClearError()
                },
            )
        }
    }
}

internal const val TERRITORY_COMPLETE_DATE_TAG = "territory-complete-date"
internal const val TERRITORY_APPROVE_DATE_TAG = "territory-approve-date"

internal fun todayIsoDate(): String = LocalDate.now().toString()

@Composable
internal fun TerritoryApproveDialog(
    request: TerritoryRequest,
    actionSaving: Boolean,
    onDismiss: () -> Unit,
    onConfirm: (
        assigneeType: String,
        circuitOverseerName: String?,
        dateAssigned: String?,
        territoryId: String?,
    ) -> Unit,
    /** For a territory servant approving a request that names no card: see [freeCardsForRequest]. */
    freeCards: List<TerritoryCardSummary>? = null,
    /** The congregation's today on a territory servant's phone: the date can't be later. */
    today: String? = null,
    serverError: String? = null,
    onClearError: () -> Unit = {},
) {
    // What is typed is only found again for the same request: FieldServiceMeetingDialogs.kt says why.
    key(request.id) {
        val dateBounds = territoryDateBounds(today = today)
        var assigneeType by rememberSaveable(request.id) { mutableStateOf("group") }
        var circuitName by rememberSaveable(request.id) { mutableStateOf("") }
        var dateAssigned by rememberSaveable(request.id) { mutableStateOf(dateBounds.endInclusive.toString()) }
        var chosenCard by rememberSaveable(request.id) { mutableStateOf(freeCards?.singleOrNull()?.territoryId) }
        var validationError by rememberSaveable(request.id) { mutableStateOf<String?>(null) }
        val noFreeCard = freeCards != null && freeCards.isEmpty()
        // A card given out elsewhere meanwhile leaves the list, and the choice with it.
        val chosen = chosenCard?.takeIf { id -> freeCards?.any { it.territoryId == id } == true }
        val activeError = validationError ?: serverError
        val errorTitle = if (validationError != null) "Check the approval" else "Could not approve"
        TerritoryLazyActionDialog(
            dialogTag = TERRITORY_APPROVE_DIALOG_TAG,
            title = "Approve ${requestTitle(request)}?",
            subtitle = "The service year defaults to the congregation's current one. " +
                "Assigning to a named overseer stays in WordPress.",
            dismissOnClickOutside = !actionSaving,
            actionSaving = actionSaving,
            activeError = activeError,
            errorTitle = errorTitle,
            hasServerError = serverError != null,
            confirmLabel = "Approve request",
            confirmEnabled = !noFreeCard,
            onConfirm = {
                if (freeCards != null && chosen == null) {
                    validationError = "Choose the card to give out."
                    return@TerritoryLazyActionDialog
                }
                val parsedDate = runCatching { LocalDate.parse(dateAssigned.trim()) }.getOrNull()
                if (parsedDate == null) {
                    validationError = "Choose an assignment date."
                    return@TerritoryLazyActionDialog
                }
                today?.let { latest ->
                    territoryServantDateProblem(parsedDate.toString(), latest)?.let {
                        validationError = it
                        return@TerritoryLazyActionDialog
                    }
                }
                if (assigneeType == "circuit_overseer" && circuitName.trim().isEmpty()) {
                    validationError = "Enter the circuit overseer's name."
                    return@TerritoryLazyActionDialog
                }
                validationError = null
                onClearError()
                onConfirm(
                    assigneeType,
                    circuitName.trim().ifEmpty { null },
                    parsedDate.toString(),
                    chosen.takeIf { freeCards != null },
                )
            },
            onDismiss = onDismiss,
        ) {
            if (freeCards != null) {
                item { SectionHeading("Card") }
                if (freeCards.isEmpty()) {
                    item {
                        InfoPanel(
                            title = null,
                            message = noFreeCardMessage(request),
                            severity = InfoPanelSeverity.Info,
                        )
                    }
                }
                items(freeCards, key = TerritoryCardSummary::territoryId) { card ->
                    SelectableChoiceRow(
                        title = withTerritoryType(
                            "Territory ${card.number} · ${territoryLocalityLabel(card.locality)}",
                            card.territoryType,
                        ),
                        explanation = "Available",
                        selected = chosen == card.territoryId,
                        enabled = !actionSaving,
                        onSelect = {
                            chosenCard = card.territoryId
                            validationError = null
                            onClearError()
                        },
                    )
                }
            }
            // A publisher's own request can only be answered to that publisher: WordPress
            // reads the "group" sent here as "whoever asked".
            if (request.participantId != null) {
                item {
                    Text(
                        "The card goes to ${request.requesterName ?: "the publisher who asked"}.",
                        style = MaterialTheme.typography.bodyLarge,
                    )
                }
            } else {
                item { SectionHeading("Assign to") }
                item {
                    SelectableChoiceRow(
                        title = "Service group",
                        explanation = "Assign the card to the requesting group",
                        selected = assigneeType == "group",
                        enabled = !actionSaving,
                        onSelect = {
                            assigneeType = "group"
                            validationError = null
                            onClearError()
                        },
                    )
                }
                item {
                    SelectableChoiceRow(
                        title = "Circuit overseer",
                        explanation = "Record a visiting circuit overseer by name",
                        selected = assigneeType == "circuit_overseer",
                        enabled = !actionSaving,
                        onSelect = {
                            assigneeType = "circuit_overseer"
                            validationError = null
                            onClearError()
                        },
                    )
                }
            }
            if (assigneeType == "circuit_overseer") {
                item {
                    OutlinedTextField(
                        value = circuitName,
                        onValueChange = { value ->
                            circuitName = value.take(190)
                            validationError = null
                            onClearError()
                        },
                        enabled = !actionSaving,
                        label = { Text("Circuit overseer name") },
                        singleLine = true,
                        modifier = Modifier.fillMaxWidth(),
                    )
                }
            }
            item {
                val selectedDate = runCatching { LocalDate.parse(dateAssigned.trim()) }.getOrNull()
                SecureDatePickerField(
                    label = "Date assigned",
                    date = selectedDate,
                    earliest = dateBounds.start,
                    latest = dateBounds.endInclusive,
                    enabled = !actionSaving,
                    labelIsHeading = false,
                    buttonTestTag = TERRITORY_APPROVE_DATE_TAG,
                    defaultSelected = dateBounds.endInclusive,
                    onPick = { picked ->
                        dateAssigned = picked.toString()
                        validationError = null
                        onClearError()
                    },
                )
            }
        }
    }
}

@Composable
internal fun TerritoryDeclineDialog(
    request: TerritoryRequest,
    actionSaving: Boolean,
    onDismiss: () -> Unit,
    onConfirm: () -> Unit,
    serverError: String? = null,
) {
    TerritoryActionDialog(
        dialogTag = TERRITORY_DECLINE_DIALOG_TAG,
        title = "Decline ${requestTitle(request)}?",
        subtitle = "The requesting group stays without a new card. This cannot be undone here.",
        dismissOnClickOutside = !actionSaving,
        actionSaving = actionSaving,
        activeError = serverError,
        errorTitle = "Could not decline",
        hasServerError = serverError != null,
        confirmLabel = "Decline request",
        onConfirm = onConfirm,
        onDismiss = onDismiss,
    )
}

@Composable
private fun TerritoryOpeningContent(
    loading: Boolean,
    error: String?,
    onBack: () -> Unit,
    onRetry: () -> Unit,
) {
    Column(
        modifier = Modifier.fillMaxSize().padding(Dimens.screenPadding),
        verticalArrangement = Arrangement.spacedBy(Dimens.listSpacing),
    ) {
        OutlinedButton(
            onClick = onBack,
            modifier = Modifier.fillMaxWidth().heightIn(min = Dimens.buttonHeight),
        ) {
            Text("Back to territory cards")
        }
        if (loading && error == null) {
            InfoPanel(
                title = "Opening territory card",
                message = "Loading this card…",
                severity = InfoPanelSeverity.Info,
            )
        } else {
            LoadErrorPanel(
                title = "Card unavailable",
                message = error ?: "Couldn’t load this territory card. Check your connection and try again.",
                loading = loading,
                onRetry = onRetry,
            )
        }
    }
}

/** Named highlighted roads worth listing. Server fallbacks for nameless OSM ways
 * ("Unnamed road", "Unnamed residential road (OSM way …)", …) carry no
 * orientation value, so the text alternative omits them. */
fun visibleRoadNames(roads: List<String>): List<String> =
    roads.filterNot { road -> road.startsWith("Unnamed ") }

@Composable
private fun TerritoryDetailContent(
    detail: TerritoryCardDetail,
    cardImageJpeg: ByteArray?,
    loading: Boolean,
    error: String?,
    offlineSavedAt: String?,
    canComplete: Boolean,
    actionSaving: Boolean,
    dialogState: TerritoryDialogUiState?,
    onOpenDialog: (TerritoryDialog) -> Unit,
    onCloseDialog: () -> Unit,
    onClearDialogError: () -> Unit,
    onBack: () -> Unit,
    onRetry: () -> Unit,
    onCompleteCard: (territoryId: String, dateCompleted: String?) -> Unit,
    servantCard: ServantCard? = null,
    onGiveOut: (TerritoryIssueInput) -> Unit = {},
    onMarkReturned: (TerritoryReturnInput) -> Unit = {},
    personalCard: PersonalCardContext? = null,
    onReturnPersonalCard: (territoryId: String, dateCompleted: String) -> Unit = { _, _ -> },
) {
    // The road-name list stays hidden until asked for: most cards only carry
    // unnamed-road fallbacks, and the map image itself already shows the area.
    var showRoadNames by remember(detail.territoryId) { mutableStateOf(false) }
    val namedRoads = remember(detail.highlightedRoads) { visibleRoadNames(detail.highlightedRoads) }
    val dialogError = dialogState?.error
    LazyColumn(
        modifier = Modifier.fillMaxSize().testTag(TERRITORY_DETAIL_TAG),
        contentPadding = PaddingValues(
            horizontal = Dimens.screenPadding,
            vertical = Dimens.screenPaddingVertical,
        ),
        verticalArrangement = Arrangement.spacedBy(Dimens.listSpacing),
    ) {
        item {
            OutlinedButton(
                onClick = onBack,
                modifier = Modifier.fillMaxWidth().heightIn(min = Dimens.buttonHeight),
            ) {
                Text("Back to territory cards")
            }
        }
        item {
            Text(
                "Territory ${detail.number}",
                style = MaterialTheme.typography.headlineMedium,
                modifier = Modifier.semantics { heading() },
            )
        }
        offlineSavedAt?.let { savedAt ->
            item { SavedCopyNote(savedAt = scheduleRevisionTime(savedAt)) }
        }
        personalCard?.let { personal ->
            item {
                Column(verticalArrangement = Arrangement.spacedBy(Dimens.spaceXs)) {
                    Text(
                        "Assigned ${territoryShortDate(personal.card.dateAssigned)} · Due ${territoryShortDate(personal.card.dueDate)}",
                        style = MaterialTheme.typography.titleMedium,
                    )
                    if (personal.card.isOverdue || personal.card.isDueSoon) {
                        StatusBadge(
                            label = if (personal.card.isOverdue) "Overdue" else "Due soon",
                            kind = if (personal.card.isOverdue) StatusKind.Cancelled else StatusKind.NeedsReview,
                        )
                    }
                }
            }
            item {
                Button(
                    onClick = { onOpenDialog(TerritoryDialog.ReturnPersonalCard(detail.territoryId)) },
                    enabled = !actionSaving,
                    modifier = Modifier.fillMaxWidth().heightIn(min = Dimens.buttonHeight),
                ) {
                    Text(if (actionSaving) "Returning…" else "Return card")
                }
            }
        }
        servantCard?.let { card ->
            item {
                Text(
                    territoryServantCardStatus(card.state),
                    style = MaterialTheme.typography.titleMedium,
                )
            }
            if (card.state.issuable) {
                item {
                    Button(
                        onClick = { onOpenDialog(TerritoryDialog.GiveOutCard(detail.territoryId)) },
                        enabled = !actionSaving,
                        modifier = Modifier
                            .fillMaxWidth()
                            .heightIn(min = Dimens.buttonHeight)
                            .testTag(TERRITORY_GIVE_OUT_TAG),
                    ) {
                        Text(if (actionSaving) "Working…" else "Give out")
                    }
                }
            }
            if (card.state.holder != null) {
                item {
                    Button(
                        onClick = { onOpenDialog(TerritoryDialog.MarkReturnedCard(detail.territoryId)) },
                        enabled = !actionSaving,
                        modifier = Modifier
                            .fillMaxWidth()
                            .heightIn(min = Dimens.buttonHeight)
                            .testTag(TERRITORY_MARK_RETURNED_TAG),
                    ) {
                        Text(if (actionSaving) "Working…" else "Mark returned")
                    }
                }
            }
        }
        if (canComplete) {
            item {
                Button(
                    onClick = { onOpenDialog(TerritoryDialog.CompleteCard(detail.territoryId)) },
                    enabled = !loading && !actionSaving,
                    modifier = Modifier.fillMaxWidth().heightIn(min = Dimens.buttonHeight),
                ) {
                    Text(if (actionSaving) "Working…" else "Mark complete")
                }
            }
        }
        item {
            AppCard(
                containerColor = MaterialTheme.colorScheme.primaryContainer,
                contentColor = MaterialTheme.colorScheme.onPrimaryContainer,
                contentPadding = PaddingValues(Dimens.cardPaddingLarge),
            ) {
                Text(
                    territoryLocalityLabel(detail.locality),
                    style = MaterialTheme.typography.headlineSmall,
                )
                TerritoryLabelValue("Responsible", detail.responsibleLabel)
                TerritoryLabelValue("Purpose", territoryPurposeLabel(detail.allocationPurpose))
                specialTerritoryTypeLabel(detail.territoryType)?.let { TerritoryLabelValue("Type", it) }
                detail.assignedDate?.let { TerritoryLabelValue("Assigned", friendlyDate(it)) }
                detail.estimatedCompletionDate?.let {
                    TerritoryLabelValue("Target", friendlyDate(it))
                }
            }
        }
        if (error != null && (detail.mapCard == null || cardImageJpeg != null || loading)) {
            item {
                LoadErrorPanel(
                    title = "Preview unavailable",
                    message = error,
                    loading = loading,
                    onRetry = onRetry,
                )
            }
        }

        item { SectionHeading("Saved S-12 preview") }
        when {
            detail.mapCard == null -> item {
                InfoPanel(
                    title = "No saved preview",
                    message = "This territory does not have a saved S-12 image yet. An administrator " +
                        "can create or save it in WordPress.",
                    severity = InfoPanelSeverity.Info,
                )
            }
            cardImageJpeg == null && loading -> item {
                AppCard {
                    Row(
                        modifier = Modifier.fillMaxWidth(),
                        horizontalArrangement = Arrangement.spacedBy(Dimens.spaceMd),
                        verticalAlignment = Alignment.CenterVertically,
                    ) {
                        CircularProgressIndicator(
                            modifier = Modifier.size(32.dp),
                            strokeWidth = 3.dp,
                        )
                        Text(
                            "Loading the secure territory card…",
                            style = MaterialTheme.typography.bodyLarge,
                        )
                    }
                }
            }
            cardImageJpeg == null -> item {
                LoadErrorPanel(
                    title = "Preview unavailable",
                    message = error ?: "Couldn’t load the saved S-12 preview. Check your connection and try again.",
                    loading = false,
                    onRetry = onRetry,
                )
            }
            else -> item {
                TerritoryCardImageSection(
                    territoryNumber = detail.number,
                    reference = detail.mapCard,
                    jpegBytes = cardImageJpeg,
                )
            }
        }

        item {
            AppCard(
                containerColor = MaterialTheme.colorScheme.secondaryContainer,
                contentColor = MaterialTheme.colorScheme.onSecondaryContainer,
            ) {
                Text(
                    "Highlighted roads — text alternative",
                    style = MaterialTheme.typography.titleMedium,
                    modifier = Modifier.semantics { heading() },
                )
                if (namedRoads.isEmpty()) {
                    Text(
                        "No road names were supplied with this card.",
                        style = MaterialTheme.typography.bodyLarge,
                    )
                } else {
                    Text(
                        "${namedRoads.size} road names are available.",
                        style = MaterialTheme.typography.bodyLarge,
                    )
                    OutlinedButton(
                        onClick = { showRoadNames = !showRoadNames },
                        modifier = Modifier.fillMaxWidth().heightIn(min = Dimens.buttonHeight),
                    ) {
                        Text(if (showRoadNames) "Hide road names" else "Show road names")
                    }
                }
            }
        }
        if (showRoadNames) {
            items(namedRoads, key = { road -> road }) { road ->
                AppCard { BulletRow(road) }
            }
        }
        item {
            InfoPanel(
                title = "Map editing stays in WordPress",
                message = "Edit territory boundaries, roads, assignments, and card framing in WordPress.",
                severity = InfoPanelSeverity.Info,
            )
        }
    }
    when (val activeDialog = dialogState?.dialog) {
        is TerritoryDialog.CompleteCard -> if (activeDialog.territoryId == detail.territoryId && canComplete) {
            TerritoryCompleteDialog(
                territoryNumber = detail.number,
                actionSaving = actionSaving,
                assignedDate = detail.assignedDate,
                today = servantCard?.today ?: personalCard?.today,
                serverError = dialogError,
                onClearError = onClearDialogError,
                onDismiss = onCloseDialog,
                onConfirm = { date -> onCompleteCard(detail.territoryId, date) },
            )
        }
        is TerritoryDialog.ReturnPersonalCard -> if (activeDialog.territoryId == detail.territoryId && personalCard != null) {
            PersonalTerritoryReturnDialog(
                territoryNumber = detail.number,
                dateAssigned = personalCard.card.dateAssigned,
                today = personalCard.today,
                actionSaving = actionSaving,
                serverError = dialogError,
                onClearError = onClearDialogError,
                onDismiss = onCloseDialog,
                onConfirm = { date -> onReturnPersonalCard(detail.territoryId, date) },
            )
        }
        is TerritoryDialog.GiveOutCard -> servantCard?.takeIf {
            activeDialog.territoryId == detail.territoryId && it.state.issuable
        }?.let { card ->
            TerritoryGiveOutDialog(
                card = detail.toSummary(),
                groupLabel = card.groupLabel.takeIf { card.state.groupId != null },
                today = card.today,
                actionSaving = actionSaving,
                serverError = dialogError,
                onClearError = onClearDialogError,
                onDismiss = onCloseDialog,
                onConfirm = onGiveOut,
                publishers = card.publishers,
            )
        }
        is TerritoryDialog.MarkReturnedCard -> servantCard?.takeIf {
            activeDialog.territoryId == detail.territoryId && it.state.holder != null
        }?.let { card ->
            TerritoryReturnDialog(
                card = detail.toSummary(),
                state = card.state,
                today = card.today,
                actionSaving = actionSaving,
                serverError = dialogError,
                onClearError = onClearDialogError,
                onDismiss = onCloseDialog,
                onConfirm = onMarkReturned,
            )
        }
        else -> Unit
    }
}

@Composable
private fun TerritoryLabelValue(label: String, value: String) {
    Row(
        modifier = Modifier.fillMaxWidth(),
        horizontalArrangement = Arrangement.spacedBy(Dimens.spaceSm),
    ) {
        Text(
            "$label:",
            style = MaterialTheme.typography.labelLarge,
            color = MaterialTheme.colorScheme.onSurfaceVariant,
        )
        Text(value, style = MaterialTheme.typography.bodyLarge)
    }
}

@Composable
private fun TerritoryCardImageSection(
    territoryNumber: Int,
    reference: TerritoryMapCardReference,
    jpegBytes: ByteArray,
) {
    val imageKey = "$territoryNumber:${reference.revision}:${jpegBytes.size}"
    var bitmap by remember(imageKey) { mutableStateOf<Bitmap?>(null) }
    var decodeFinished by remember(imageKey) { mutableStateOf(false) }
    LaunchedEffect(imageKey, jpegBytes, reference) {
        // Establish private ownership on Main before the first suspension.
        // Closing/backgrounding the card may zero the ViewModel-owned source
        // while BitmapFactory is still running on Default.
        val decodeBytes = jpegBytes.copyOf()
        val pendingOwner = AtomicReference<Bitmap?>(null)
        var pending: Bitmap? = null
        try {
            // BitmapFactory allocates roughly 5 MiB for a 1600×800 ARGB card.
            // Decode away from the main dispatcher so scrolling and TalkBack
            // remain responsive. NonCancellable keeps ownership until this
            // coroutine can either publish or explicitly recycle the bitmap.
            withContext(NonCancellable + Dispatchers.Default) {
                pendingOwner.set(decodeTerritoryJpeg(decodeBytes, reference))
            }
            pending = pendingOwner.getAndSet(null)
            coroutineContext.ensureActive()
            bitmap = pending
            pending = null
            decodeFinished = true
        } finally {
            pending?.recycle()
            pendingOwner.getAndSet(null)?.recycle()
            decodeBytes.fill(0)
        }
    }
    val imageBitmap = remember(bitmap) { bitmap?.asImageBitmap() }
    var showFullScreen by remember(imageKey) { mutableStateOf(false) }

    if (imageBitmap == null) {
        InfoPanel(
            title = if (decodeFinished) {
                "Card image could not be displayed"
            } else {
                "Preparing territory card"
            },
            message = if (decodeFinished) {
                "Refresh the card. If this continues, ask an administrator to replace the saved preview."
            } else {
                "Preparing the secure saved preview…"
            },
            severity = if (decodeFinished) InfoPanelSeverity.Error else InfoPanelSeverity.Info,
        )
        return
    }

    AppCard {
        Text(
            "Captured ${reference.capturedAt}",
            style = MaterialTheme.typography.bodyMedium,
            color = MaterialTheme.colorScheme.onSurfaceVariant,
        )
        ZoomableTerritoryCard(
            image = imageBitmap,
            imageKey = imageKey,
            territoryNumber = territoryNumber,
            modifier = Modifier.fillMaxWidth().heightIn(min = 280.dp, max = 460.dp),
            onFullScreen = { showFullScreen = true },
        )
    }

    if (showFullScreen) {
        TerritoryFullScreenCardDialog(
            image = imageBitmap,
            imageKey = imageKey,
            territoryNumber = territoryNumber,
            onDismiss = { showFullScreen = false },
        )
    }
}

@Composable
private fun ZoomableTerritoryCard(
    image: ImageBitmap,
    imageKey: String,
    territoryNumber: Int,
    modifier: Modifier,
    onFullScreen: (() -> Unit)?,
) {
    var scale by remember(imageKey) { mutableFloatStateOf(TERRITORY_MIN_ZOOM) }
    var offset by remember(imageKey) { mutableStateOf(Offset.Zero) }
    var viewportSize by remember(imageKey) { mutableStateOf(IntSize.Zero) }
    val transformableState = rememberTransformableState { _, zoomChange, panChange, _ ->
        val newScale = territoryZoomScale(scale, zoomChange)
        scale = newScale
        offset = constrainTerritoryPan(offset + panChange, newScale, viewportSize)
    }

    fun updateZoom(multiplier: Float) {
        scale = territoryZoomScale(scale, multiplier)
        offset = constrainTerritoryPan(offset, scale, viewportSize)
    }

    Column(modifier = modifier, verticalArrangement = Arrangement.spacedBy(Dimens.spaceMd)) {
        Box(
            modifier = Modifier
                .fillMaxWidth()
                .weight(1f)
                .clipToBounds()
                .background(MaterialTheme.colorScheme.surfaceVariant)
                .onSizeChanged {
                    viewportSize = it
                    offset = constrainTerritoryPan(offset, scale, it)
                }
                // A one-finger drag pans only a zoomed card. Otherwise it is left to
                // the page, so scrolling works anywhere, including over the map.
                .transformable(transformableState, canPan = { scale > TERRITORY_MIN_ZOOM })
                .semantics {
                    contentDescription = "Territory $territoryNumber map card"
                    stateDescription = "Zoom ${territoryZoomPercent(scale)} percent"
                }
                .testTag(TERRITORY_MAP_TAG),
            contentAlignment = Alignment.Center,
        ) {
            Image(
                bitmap = image,
                contentDescription = null,
                contentScale = ContentScale.Fit,
                modifier = Modifier.fillMaxSize().graphicsLayer {
                    scaleX = scale
                    scaleY = scale
                    translationX = offset.x
                    translationY = offset.y
                },
            )
        }
        FlowRow(
            modifier = Modifier.fillMaxWidth(),
            horizontalArrangement = Arrangement.spacedBy(Dimens.spaceSm),
            verticalArrangement = Arrangement.spacedBy(Dimens.spaceXs),
        ) {
            OutlinedButton(
                onClick = { updateZoom(TERRITORY_ZOOM_STEP) },
                enabled = scale < TERRITORY_MAX_ZOOM,
                modifier = Modifier.heightIn(min = Dimens.buttonHeight)
                    .testTag(TERRITORY_ZOOM_IN_TAG),
            ) { Text("Zoom in") }
            OutlinedButton(
                onClick = { updateZoom(1f / TERRITORY_ZOOM_STEP) },
                enabled = scale > TERRITORY_MIN_ZOOM,
                modifier = Modifier.heightIn(min = Dimens.buttonHeight)
                    .testTag(TERRITORY_ZOOM_OUT_TAG),
            ) { Text("Zoom out") }
        }
        FlowRow(
            modifier = Modifier.fillMaxWidth(),
            horizontalArrangement = Arrangement.spacedBy(Dimens.spaceSm),
            verticalArrangement = Arrangement.spacedBy(Dimens.spaceXs),
        ) {
            OutlinedButton(
                onClick = {
                    scale = TERRITORY_MIN_ZOOM
                    offset = Offset.Zero
                },
                enabled = scale > TERRITORY_MIN_ZOOM || offset != Offset.Zero,
                modifier = Modifier.heightIn(min = Dimens.buttonHeight)
                    .testTag(TERRITORY_ZOOM_RESET_TAG),
            ) { Text("Reset view") }
            onFullScreen?.let { openFullScreen ->
                Button(
                    onClick = openFullScreen,
                    modifier = Modifier.heightIn(min = Dimens.buttonHeight)
                        .testTag(TERRITORY_FULL_SCREEN_TAG),
                ) { Text("Full screen") }
            }
        }
    }
}

@Composable
private fun TerritoryFullScreenCardDialog(
    image: ImageBitmap,
    imageKey: String,
    territoryNumber: Int,
    onDismiss: () -> Unit,
) {
    Dialog(
        onDismissRequest = onDismiss,
        properties = secureDialogProperties(usePlatformDefaultWidth = false),
    ) {
        SecureDialogWindow()
        Surface(modifier = Modifier.fillMaxSize(), color = MaterialTheme.colorScheme.surface) {
            Column(
                modifier = Modifier.fillMaxSize().safeDrawingPadding().padding(Dimens.screenPadding),
                verticalArrangement = Arrangement.spacedBy(Dimens.spaceLg),
            ) {
                Text(
                    "Territory $territoryNumber card",
                    style = MaterialTheme.typography.titleLarge,
                    modifier = Modifier.semantics { heading() },
                )
                ZoomableTerritoryCard(
                    image = image,
                    imageKey = "fullscreen:$imageKey",
                    territoryNumber = territoryNumber,
                    modifier = Modifier.fillMaxWidth().weight(1f),
                    onFullScreen = null,
                )
                Button(
                    onClick = onDismiss,
                    modifier = Modifier.fillMaxWidth().heightIn(min = Dimens.buttonHeight),
                ) { Text("Close full screen") }
            }
        }
    }
}

internal fun territoryLocalityLabel(locality: String): String =
    locality.ifBlank { "Locality not provided" }

/** "North Group", or "North Group · Memorial Campaign": ordinary field service goes unsaid. */
internal fun territorySummaryLine(responsibleLabel: String, purpose: String): String =
    if (purpose == "field_service") {
        responsibleLabel
    } else {
        "$responsibleLabel · ${territoryPurposeLabel(purpose)}"
    }

internal fun territoryPurposeLabel(purpose: String): String = when (purpose) {
    "field_service" -> "Field Service"
    "convention_campaign" -> "Convention Campaign"
    "memorial_campaign" -> "Memorial Campaign"
    else -> wireLabel(purpose)
}

/** A type WordPress adds later is written from its key: "Phone calls" for phone_calls. */
internal fun territoryTypeLabel(type: String): String = when (type) {
    TerritoryType.HOUSE_TO_HOUSE -> "House-to-house"
    TerritoryType.BUSINESS -> "Business"
    TerritoryType.LETTER_WRITING -> "Letter writing"
    else -> type.replace(Regex("_+"), " ").trim().replaceFirstChar(Char::titlecase)
}

/** The words for a card that is not house-to-house, or null: an ordinary card says nothing about its type. */
internal fun specialTerritoryTypeLabel(type: String): String? =
    type.takeIf { it != TerritoryType.HOUSE_TO_HOUSE }?.let(::territoryTypeLabel)

internal fun withTerritoryType(title: String, type: String): String =
    specialTerritoryTypeLabel(type)?.let { "$title · $it" } ?: title

/** The types these cards have, with how many: the known ones in their usual order, then any others. */
internal fun territoryTypesInUse(cards: List<TerritoryCardSummary>): List<Pair<String, Int>> {
    val counts = cards.groupingBy(TerritoryCardSummary::territoryType).eachCount()
    val order = TerritoryType.KNOWN + (counts.keys - TerritoryType.KNOWN.toSet()).sorted()
    return order.mapNotNull { type -> counts[type]?.let { type to it } }
}

internal fun territoryZoomScale(currentScale: Float, multiplier: Float): Float =
    (currentScale * multiplier).coerceIn(TERRITORY_MIN_ZOOM, TERRITORY_MAX_ZOOM)

internal fun territoryZoomPercent(scale: Float): Int = (scale * 100f).toInt()

internal fun constrainTerritoryPan(
    offset: Offset,
    scale: Float,
    viewportSize: IntSize,
): Offset {
    if (scale <= TERRITORY_MIN_ZOOM || viewportSize == IntSize.Zero) return Offset.Zero
    val maxX = viewportSize.width * (scale - 1f) / 2f
    val maxY = viewportSize.height * (scale - 1f) / 2f
    return Offset(
        x = offset.x.coerceIn(-maxX, maxX),
        y = offset.y.coerceIn(-maxY, maxY),
    )
}

internal fun personalTerritoryOpenRequests(requests: List<TerritoryRequest>): List<TerritoryRequest> =
    requests.filter { it.status == "open" }

internal fun personalTerritoryDecidedRequests(requests: List<TerritoryRequest>): List<TerritoryRequest> =
    requests.filter { it.status != "open" }

internal fun personalTerritoryRequestLine(req: TerritoryRequest): String {
    val statusLabel = when (req.status) {
        "open" -> "Pending"
        "approved" -> "Approved"
        else -> "Declined"
    }
    val note = req.note?.trim().orEmpty()
    return buildString {
        append(if (req.territoryNumber != null) "Territory ${req.territoryNumber}" else "Any free card")
        append(": ")
        append(statusLabel)
        if (note.isNotEmpty()) {
            append(" — ")
            append(note)
        }
    }
}

internal fun personalTerritoryPendingDetails(openRequests: List<TerritoryRequest>): String =
    openRequests.joinToString("\n", transform = ::personalTerritoryRequestLine)

internal fun territoryJpegMetadataIsSafe(
    reference: TerritoryMapCardReference,
    byteCount: Int,
): Boolean =
    byteCount in 4..MAX_TERRITORY_MAP_CARD_BYTES &&
        reference.byteSize == byteCount &&
        reference.width > 0 &&
        reference.height > 0 &&
        reference.width.toLong() * reference.height.toLong() <= TERRITORY_BITMAP_MAX_PIXELS

internal fun looksLikeJpeg(bytes: ByteArray): Boolean =
    bytes.size >= 4 &&
        bytes[0] == 0xff.toByte() &&
        bytes[1] == 0xd8.toByte() &&
        bytes[bytes.lastIndex - 1] == 0xff.toByte() &&
        bytes[bytes.lastIndex] == 0xd9.toByte()

private fun decodeTerritoryJpeg(
    bytes: ByteArray,
    reference: TerritoryMapCardReference,
): Bitmap? {
    if (!territoryJpegMetadataIsSafe(reference, bytes.size) || !looksLikeJpeg(bytes)) return null
    val bounds = BitmapFactory.Options().apply { inJustDecodeBounds = true }
    BitmapFactory.decodeByteArray(bytes, 0, bytes.size, bounds)
    if (bounds.outWidth != reference.width || bounds.outHeight != reference.height) return null
    val bitmap = BitmapFactory.decodeByteArray(
        bytes,
        0,
        bytes.size,
        BitmapFactory.Options().apply { inPreferredConfig = Bitmap.Config.ARGB_8888 },
    ) ?: return null
    if (bitmap.width != reference.width || bitmap.height != reference.height) {
        bitmap.recycle()
        return null
    }
    return bitmap
}

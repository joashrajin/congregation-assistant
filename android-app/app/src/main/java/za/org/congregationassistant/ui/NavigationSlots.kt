package za.org.congregationassistant.ui

/**
 * The bottom bar's slots, the same for every phone: the everyday screens this phone has, and More
 * last. More than [MAX_NAVIGATION_SLOTS] labels would not stay readable, so on a phone with every
 * other slot (an administrator's) [SERVICE] gives way, and Field service is a row of More.
 * Attendance is a row of More for everybody who may open it: an elder, a hall attendant or sound
 * operator who enters the latest counts, and an administrator. So is Public witnessing, for a
 * publisher who is approved for it.
 */
internal enum class NavSlot(val tabs: List<AppTab>) {
    HOME(listOf(AppTab.ASSIGNMENTS)),
    SCHEDULE(listOf(AppTab.SCHEDULE)),
    SERVICE(listOf(AppTab.FIELD_SERVICE)),
    TERRITORIES(listOf(AppTab.TERRITORIES)),
    PEOPLE(listOf(AppTab.DIRECTORY, AppTab.FAMILIES, AppTab.EMERGENCY)),
    MORE(
        listOf(
            AppTab.REQUESTS,
            // Only while SERVICE has no room (see availableTabs).
            AppTab.FIELD_SERVICE,
            AppTab.FIELD_SERVICE_MEETINGS,
            AppTab.PUBLIC_WITNESSING,
            AppTab.MAINTENANCE,
            AppTab.ATTENDANCE,
            AppTab.PUBLIC_TALKS,
            AppTab.HALL_DUTIES,
            AppTab.SHEPHERDING,
            AppTab.SPECIAL_EVENTS,
            AppTab.MESSAGES,
            AppTab.CONNECT,
            AppTab.SETTINGS,
        ),
    ),
}

internal const val MAX_NAVIGATION_SLOTS = 5

/** The slots in the bar of a phone with [tabs]. More is always there: it also has what is not a screen. */
internal fun groupedNavigationSlots(tabs: List<AppTab>): List<NavSlot> {
    val slots = NavSlot.entries.filter { slot -> slot == NavSlot.MORE || slot.tabs.any { it in tabs } }
    return if (slots.size <= MAX_NAVIGATION_SLOTS) slots else slots - NavSlot.SERVICE
}

/** The screens a slot opens, in order, limited to those this phone may use; each is in one slot of its bar. */
internal fun NavSlot.availableTabs(tabs: List<AppTab>): List<AppTab> {
    val available = this.tabs.filter { it in tabs }
    val serviceInBar = this == NavSlot.MORE && NavSlot.SERVICE in groupedNavigationSlots(tabs)
    return if (serviceInBar) available - AppTab.FIELD_SERVICE else available
}

/** The slot of the bar that leads to a screen, on a phone with [tabs]. */
internal fun navSlotFor(tab: AppTab, tabs: List<AppTab> = AppTab.entries): NavSlot =
    groupedNavigationSlots(tabs).first { tab in it.availableTabs(tabs) }

/**
 * The one top-level surface shown in a connected session: a tab screen, the
 * More list, or the personal Inbox overlay. Keeping them in one sealed
 * type makes Inbox and More mutually exclusive by construction.
 */
internal sealed interface ConnectedSurface {
    data class Tab(val tab: AppTab) : ConnectedSurface
    data object More : ConnectedSurface
    data object Inbox : ConnectedSurface
}

/** Resolves the single active connected surface from navigation state. */
internal fun resolveConnectedSurface(
    tab: AppTab,
    inboxOpen: Boolean,
    moreOpen: Boolean,
): ConnectedSurface = when {
    inboxOpen -> ConnectedSurface.Inbox
    moreOpen -> ConnectedSurface.More
    else -> ConnectedSurface.Tab(tab)
}

/** The single active top-level surface for this UI state. */
internal fun AppUiState.activeSurface(): ConnectedSurface = resolveConnectedSurface(
    tab = tab,
    // A publisher's own: an administrator phone linked to nobody has an Overview, and still no Inbox.
    inboxOpen = inboxOpen && canViewOwnAssignments(effectiveScopes()),
    moreOpen = moreOpen,
)

/**
 * How the screen on show was reached, when it was opened from another one rather than from the
 * bottom bar: the oldest step first, so back takes them one at a time (the schedule, Requests, the
 * Overview). It says nothing on a screen reached any other way, a tapped notification say.
 */
internal data class ScreenTrail(val steps: List<Step> = emptyList()) {
    /**
     * [screen] was opened from [from], or from the More list when that is null: by a row of its own
     * there ([ownRow]: My report), also where the screen itself is in the bar.
     */
    data class Step(val screen: AppTab, val from: AppTab?, val ownRow: Boolean = false)

    /** Whether these steps led to [screen]; after a tapped notification, say, they led somewhere else. */
    fun leadsTo(screen: AppTab): Boolean = steps.lastOrNull()?.screen == screen

    /** [screen] opened from [from], the screen on show; or from the More list, which starts anew. */
    fun opening(screen: AppTab, from: AppTab?): ScreenTrail {
        val before = if (from != null && leadsTo(from)) steps else emptyList()
        return ScreenTrail(before + Step(screen, from))
    }

    /** [screen] opened by a row of More that is there wherever the screen itself is. */
    fun openingByOwnRow(screen: AppTab): ScreenTrail = ScreenTrail(listOf(Step(screen, from = null, ownRow = true)))

    /** After going back one step. */
    fun back(): ScreenTrail = ScreenTrail(steps.dropLast(1))

    /** The screen whose row, card or button opened [screen], if this phone still has it. */
    fun openerOf(screen: AppTab, tabs: List<AppTab>): AppTab? =
        steps.lastOrNull()?.takeIf { it.screen == screen }?.from?.takeIf { it in tabs }

    /** Whether More opened [screen] and still has a row for it: a reload can give it a place in the bar. */
    fun fromMore(screen: AppTab, tabs: List<AppTab>): Boolean =
        steps.lastOrNull()?.let {
            it.screen == screen && it.from == null && (it.ownRow || screen in NavSlot.MORE.availableTabs(tabs))
        } == true

    /** For saved state, which keeps strings; [restored] reads it. */
    fun saved(): List<String> = steps.map { "${it.screen.name}<${if (it.ownRow) OWN_ROW else it.from?.name.orEmpty()}" }

    companion object {
        private const val OWN_ROW = "*"

        fun restored(saved: List<String>): ScreenTrail {
            fun tab(name: String) = AppTab.entries.firstOrNull { it.name == name }
            return ScreenTrail(
                saved.mapNotNull { step ->
                    tab(step.substringBefore('<'))?.let {
                        val opener = step.substringAfter('<')
                        Step(it, tab(opener), ownRow = opener == OWN_ROW)
                    }
                },
            )
        }
    }
}

/** Where the system back gesture goes from a connected screen. */
internal enum class ConnectedBack {
    /** Close the personal Inbox overlay and return to the screen underneath. */
    CLOSE_INBOX,

    /** Back to the screen whose card opened this one (the schedule from the Overview, say). */
    OPENING_SCREEN,

    /** Back to the More list a screen was opened from. */
    MORE_LIST,

    /** Back to the first screen, as Android's bottom-bar apps do. */
    START_SCREEN,
}

/**
 * What back does: Inbox closes to the underlying screen, the More list returns
 * to [startTab], a screen opened from a card returns to that card's screen,
 * a screen opened from More returns to the More list, and every other screen
 * returns to [startTab]. Only on [startTab] does back leave the app (null).
 */
internal fun connectedBack(
    surface: ConnectedSurface,
    openedFromMore: Boolean,
    startTab: AppTab,
    openedFrom: AppTab? = null,
): ConnectedBack? = when (surface) {
    ConnectedSurface.Inbox -> ConnectedBack.CLOSE_INBOX
    ConnectedSurface.More -> ConnectedBack.START_SCREEN
    is ConnectedSurface.Tab -> when {
        openedFrom != null && openedFrom != surface.tab -> ConnectedBack.OPENING_SCREEN
        openedFromMore -> ConnectedBack.MORE_LIST
        surface.tab != startTab -> ConnectedBack.START_SCREEN
        else -> null
    }
}

/**
 * Legacy boolean-based overload delegating to the unified [ConnectedSurface] back logic.
 */
internal fun connectedBack(
    moreOpen: Boolean,
    openedFromMore: Boolean,
    tab: AppTab,
    startTab: AppTab,
    openedFrom: AppTab? = null,
): ConnectedBack? = connectedBack(
    surface = if (moreOpen) ConnectedSurface.More else ConnectedSurface.Tab(tab),
    openedFromMore = openedFromMore,
    startTab = startTab,
    openedFrom = openedFrom,
)

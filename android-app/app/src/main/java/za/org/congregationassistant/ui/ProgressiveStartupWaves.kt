package za.org.congregationassistant.ui

import kotlinx.coroutines.CancellationException
import kotlinx.coroutines.CoroutineScope
import kotlinx.coroutines.Job
import kotlinx.coroutines.launch
import za.org.congregationassistant.data.MobileApiClient

/**
 * Planned Wave 1 (critical startup) and Wave 2 (deferred secondary) HTTP requests for a connected
 * load. Wave 1 is capped at [MobileApiClient.MAX_PARALLEL_REQUESTS] (4) so the landing Overview
 * and Schedule commit in one network round trip instead of waiting behind secondary endpoints.
 */
internal data class StartupWavePlan(
    val wave1Profile: Boolean = true,
    val wave1Schedule: Boolean,
    val wave1OwnAssignments: Boolean,
    val wave1Messages: Boolean,
    val wave1FieldService: Boolean = false,
    val wave2Territories: Boolean = false,
    val wave2FieldService: Boolean = false,
    val wave2TerritoryRequests: Boolean = false,
    val wave2Directory: Boolean = false,
    val wave2Emergency: Boolean = false,
    val wave2Inbox: Boolean = false,
    val wave2HallDuties: Boolean = false,
    val wave2TerritoryServant: Boolean = false,
    val wave2PersonalTerritories: Boolean = false,
    val wave2SelfReports: Boolean = false,
) {
    /** Exact number of HTTP requests issued in Wave 1 before the first UI state commit. */
    val wave1RequestCount: Int
        get() = listOf(
            wave1Profile,
            wave1Schedule,
            wave1OwnAssignments,
            wave1Messages,
            wave1FieldService,
        ).count { it }

    /** True when Wave 2 has at least one secondary endpoint to fetch after Wave 1 commits. */
    val hasWave2: Boolean
        get() = wave2Territories ||
            wave2FieldService ||
            wave2TerritoryRequests ||
            wave2Directory ||
            wave2Emergency ||
            wave2Inbox ||
            wave2HallDuties ||
            wave2TerritoryServant ||
            wave2PersonalTerritories ||
            wave2SelfReports

    /** Secondary tabs whose Wave 2 requests will be in flight after Wave 1 commits. */
    val wave2Tabs: Set<AppTab>
        get() = buildSet {
            if (wave2Territories || wave2TerritoryRequests || wave2TerritoryServant || wave2PersonalTerritories) {
                add(AppTab.TERRITORIES)
            }
            if (wave2FieldService) add(AppTab.FIELD_SERVICE)
            if (wave2Directory) add(AppTab.DIRECTORY)
            if (wave2Emergency) add(AppTab.EMERGENCY)
            if (wave2HallDuties) add(AppTab.HALL_DUTIES)
        }
}

internal fun adminStartupWavePlan(
    loadPlan: ConnectedLoadPlan,
    scheduleOnly: Boolean,
    withFieldService: Boolean,
    wantSelfReports: Boolean,
): StartupWavePlan {
    val wave1Messages = !scheduleOnly
    val wave1FieldService = scheduleOnly && withFieldService && loadPlan.fieldService
    val plan = StartupWavePlan(
        wave1Profile = true,
        wave1Schedule = loadPlan.schedule,
        wave1OwnAssignments = loadPlan.ownAssignments,
        wave1Messages = wave1Messages,
        wave1FieldService = wave1FieldService,
        wave2Territories = !scheduleOnly && loadPlan.territoryCards,
        wave2FieldService = !scheduleOnly && loadPlan.fieldService,
        wave2TerritoryRequests = !scheduleOnly && loadPlan.territoryRequests,
        wave2Directory = !scheduleOnly && loadPlan.directory,
        wave2Emergency = !scheduleOnly && loadPlan.emergency,
        wave2Inbox = !scheduleOnly && loadPlan.ownAssignments,
        wave2HallDuties = !scheduleOnly,
        wave2TerritoryServant = !scheduleOnly,
        wave2PersonalTerritories = !scheduleOnly && loadPlan.ownAssignments,
        wave2SelfReports = !scheduleOnly && loadPlan.ownAssignments && wantSelfReports,
    )
    check(plan.wave1RequestCount <= MobileApiClient.MAX_PARALLEL_REQUESTS) {
        "Wave 1 admin startup exceeded MAX_PARALLEL_REQUESTS (${MobileApiClient.MAX_PARALLEL_REQUESTS}): ${plan.wave1RequestCount}"
    }
    return plan
}

internal fun participantStartupWavePlan(
    includeOwnAssignments: Boolean,
    scheduleOnly: Boolean,
    wantSelfReports: Boolean,
): StartupWavePlan {
    val plan = StartupWavePlan(
        wave1Profile = true,
        wave1Schedule = true,
        wave1OwnAssignments = includeOwnAssignments,
        wave1Messages = true,
        wave2Inbox = !scheduleOnly && includeOwnAssignments,
        wave2HallDuties = !scheduleOnly,
        wave2TerritoryServant = !scheduleOnly,
        wave2PersonalTerritories = !scheduleOnly && includeOwnAssignments,
        wave2SelfReports = !scheduleOnly && includeOwnAssignments && wantSelfReports,
    )
    check(plan.wave1RequestCount <= MobileApiClient.MAX_PARALLEL_REQUESTS) {
        "Wave 1 participant startup exceeded MAX_PARALLEL_REQUESTS (${MobileApiClient.MAX_PARALLEL_REQUESTS}): ${plan.wave1RequestCount}"
    }
    return plan
}

/**
 * Merges scoped secondary-tab failures into [existing], clearing any tab whose Wave 2 read
 * succeeded (or was cleared by permission changes) and setting a readable message for any tab
 * whose Wave 2 read failed without disturbing primary screen errors.
 */
internal fun mergeSecondaryTabErrors(
    existing: Map<AppTab, String>,
    outcomes: Map<AppTab, String?>,
): Map<AppTab, String> {
    if (outcomes.isEmpty()) return existing
    val next = existing.toMutableMap()
    for ((tab, errorMessage) in outcomes) {
        if (errorMessage == null) {
            next.remove(tab)
        } else {
            next[tab] = errorMessage
        }
    }
    return next
}

/**
 * Keeps [currentTab] when it remains in [available] after a Wave 2 commit, or falls back to
 * [defaultTab] with explicit [administrator] flag.
 */
internal fun resolveSecondaryWaveTab(
    currentTab: AppTab,
    available: List<AppTab>,
    scopes: Collection<String>,
    administrator: Boolean,
): AppTab = currentTab.takeIf { it in available } ?: defaultTab(scopes, administrator = administrator)

/**
 * Executes Wave 1 to completion, commits Wave 1 immediately, and then launches Wave 2
 * non-blockingly in [wave2Scope] (registered via [registerWave2Job]). If [shouldRunWave2] returns
 * false (for example, a session change or disconnect), Wave 2 is not started.
 */
internal suspend fun <W1> executeTwoWaveStartup(
    wave2Scope: CoroutineScope,
    registerWave2Job: (Job) -> Unit,
    fetchWave1: suspend () -> W1,
    commitWave1: suspend (W1) -> Boolean,
    runWave2: suspend (W1) -> Unit,
): Job? {
    val wave1 = fetchWave1()
    val launchWave2 = commitWave1(wave1)
    if (!launchWave2) return null
    val job = wave2Scope.launch {
        try {
            runWave2(wave1)
        } catch (error: CancellationException) {
            throw error
        }
    }
    registerWave2Job(job)
    return job
}

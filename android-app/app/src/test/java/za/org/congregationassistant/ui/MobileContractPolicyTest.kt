package za.org.congregationassistant.ui

import java.nio.file.Files
import java.nio.file.Path
import java.time.LocalDate
import java.time.YearMonth
import org.junit.Assert.assertEquals
import org.junit.Assert.assertFalse
import org.junit.Assert.assertNull
import org.junit.Assert.assertTrue
import org.junit.Test
import za.org.congregationassistant.data.DeviceMode
import za.org.congregationassistant.data.FieldServiceMonth
import za.org.congregationassistant.data.MobileSession
import za.org.congregationassistant.data.Schedule
import za.org.congregationassistant.data.TerritoryAccessMode
import za.org.congregationassistant.data.TerritoryCardSummary
import za.org.congregationassistant.data.TerritoryPortfolio
import za.org.congregationassistant.data.TerritoryRequest
import za.org.congregationassistant.ui.screens.LATEST_DUE_MONTH_LABEL
import za.org.congregationassistant.ui.screens.fieldServicePeriodKnown
import za.org.congregationassistant.ui.screens.fieldServicePeriodLabel
import za.org.congregationassistant.ui.screens.fieldServiceStepBase
import za.org.congregationassistant.ui.screens.nextPeriod
import za.org.congregationassistant.ui.screens.previousPeriod
import za.org.congregationassistant.ui.screens.requestTitle

class MobileContractPolicyTest {
    @Test
    fun `territory cards stay read-only while request and complete actions are narrowly scoped`() {
        val source = listOf(
            "android-app/app/src/main/java/za/org/congregationassistant/CongregationAssistantApp.kt",
            "android-app/app/src/main/java/za/org/congregationassistant/data/MobileApiClient.kt",
            "android-app/app/src/main/java/za/org/congregationassistant/ui/AppViewModel.kt",
            "android-app/app/src/main/java/za/org/congregationassistant/ui/screens/TerritoriesScreen.kt",
        ).joinToString("\n") { Files.readString(findRepositoryFile(it)) }

        // Geometry, boundaries, assignments, and do-not-calls remain
        // WordPress-only: the app may only request cards and mark its own
        // visible assignments complete.
        listOf(
            "territories:assigned:complete",
            "territories:request:create",
            "territories:dnc:create",
            "/territories/requests",
            "/do-not-calls",
            "addTerritoryDoNotCall",
            "onAddDoNotCall",
        ).forEach { forbidden ->
            assertFalse("Read-only territory source contains $forbidden", source.contains(forbidden))
        }
        listOf(
            "requestTerritory",
            "completeTerritoryCard",
            "onRequestCard",
            "onCompleteCard",
            "/territory-requests",
            "territories:request",
            "territories:complete",
            // A territory servant's phone gives cards out, marks them returned and shares the
            // S-13 through its own routes, on the scopes every phone has.
            "/territory-servant",
            "giveOutTerritoryCard",
            "returnTerritoryCard",
            "onGiveOut",
            "onMarkReturned",
            "territoryRecordPdf",
            "isTerritoryServant",
        ).forEach { expected ->
            assertTrue("Territory action surface is missing $expected", source.contains(expected))
        }
    }

    @Test
    fun `successful schedule refresh revisions advance and wrap safely`() {
        assertEquals(1L, nextScheduleRevision(0L))
        assertEquals(0L, nextScheduleRevision(Long.MAX_VALUE))
    }

    @Test
    fun `version two schedule enables mobile admin changes`() {
        assertTrue(canUseMobileAdminChanges(schedule(contractVersion = 2)))
    }

    @Test
    fun `legacy and missing schedules remain view only`() {
        assertFalse(canUseMobileAdminChanges(schedule(contractVersion = 1)))
        assertFalse(canUseMobileAdminChanges(null))
    }

    @Test
    fun `public talk live authority defaults closed`() {
        assertFalse(schedule(contractVersion = 2).canManagePublicTalks)
        assertTrue(
            schedule(contractVersion = 2).copy(canManagePublicTalks = true).canManagePublicTalks,
        )
    }

    @Test
    fun `pairing can start only from an idle unpaired state`() {
        assertTrue(canBeginPairing(AppUiState()))
        assertFalse(canBeginPairing(AppUiState(pairing = true)))
        assertFalse(canBeginPairing(AppUiState(session = session().toAppSession())))
        assertFalse(canBeginPairing(AppUiState(connectionTemporarilyLocked = true)))
        // Not while the app is still reading the connection saved on the phone as it opens.
        assertFalse(canBeginPairing(AppUiState(connectionReading = true)))
    }

    @Test
    fun `assignment overview availability follows the granted scope`() {
        assertTrue(canViewOwnAssignments(listOf("schedule:read", "assignments:self")))
        assertFalse(canViewOwnAssignments(listOf("schedule:read", "schedule:swap")))
        // A phone linked to a publisher sends their own report from Field service.
        assertEquals(
            listOf(AppTab.ASSIGNMENTS, AppTab.SCHEDULE, AppTab.FIELD_SERVICE, AppTab.SETTINGS),
            availableTabs(listOf("schedule:read", "assignments:self", "schedule:swap")),
        )
        assertEquals(
            listOf(AppTab.SCHEDULE, AppTab.SETTINGS),
            availableTabs(listOf("schedule:read", "schedule:swap")),
        )
    }

    @Test
    fun `an administrator phone has an Overview without being linked to a publisher`() {
        val scopes = listOf(SCHEDULE_READ_SCOPE, "schedule:swap", FIELD_SERVICE_READ_SCOPE)

        assertEquals(AppTab.ASSIGNMENTS, availableTabs(scopes, administrator = true).first())
        assertEquals(AppTab.ASSIGNMENTS, defaultTab(scopes, administrator = true))
        // The same scopes on any other phone, and a Group Overseer's phone without a schedule: none.
        assertFalse(AppTab.ASSIGNMENTS in availableTabs(scopes))
        assertEquals(AppTab.SCHEDULE, defaultTab(scopes))
        val territoryOnly = listOf(TERRITORY_CARDS_READ_SCOPE, FIELD_SERVICE_READ_SCOPE)
        assertFalse(AppTab.ASSIGNMENTS in availableTabs(territoryOnly, administrator = true))
        assertEquals(AppTab.TERRITORIES, defaultTab(territoryOnly, administrator = true))
        assertEquals(AppTab.FIELD_SERVICE, defaultTab(listOf(FIELD_SERVICE_READ_SCOPE), administrator = true))

        // It is not the publisher's own: no parts of its own are asked for, and it has no Inbox.
        assertFalse(connectedLoadPlan(scopes).ownAssignments)
        assertFalse(canViewOwnAssignments(scopes))

        val phone = AppUiState(session = AppSession("device-1", DeviceMode.ADMIN, scopes), tab = AppTab.REQUESTS)
        assertEquals(AppTab.ASSIGNMENTS, phone.tabsFor(scopes).first())
        assertEquals(AppTab.ASSIGNMENTS, phone.withoutConnectedData().tab)
    }

    @Test
    fun `every place that picks the first screen says whether the phone is an administrator's`() {
        val source = Files.readString(
            findRepositoryFile("android-app/app/src/main/java/za/org/congregationassistant/ui/AppViewModel.kt"),
        )
        val calls = source.lines().filter { "defaultTab(" in it && "fun defaultTab(" !in it }
        assertEquals(12, calls.size)
        calls.forEach { call ->
            assertTrue(call.trim(), "administrator = " in call || "isAdministratorPhone()" in call)
        }
    }

    @Test
    fun `territory only operators never receive a schedule tab`() {
        val scopes = listOf(TERRITORY_CARDS_READ_SCOPE)

        assertTrue(canViewTerritoryCards(scopes))
        assertFalse(canViewSchedule(scopes))
        assertEquals(
            listOf(AppTab.TERRITORIES, AppTab.SETTINGS),
            availableTabs(scopes),
        )
        assertEquals(AppTab.TERRITORIES, defaultTab(scopes))
        assertEquals(
            ConnectedLoadPlan(
                schedule = false,
                ownAssignments = false,
                territoryCards = true,
                fieldService = false,
                territoryRequests = false,
                directory = false,
                emergency = false,
            ),
            connectedLoadPlan(scopes),
        )
    }

    @Test
    fun `group overseer field service and request scopes add their tabs and loads`() {        val scopes = listOf(
            "session:self",
            TERRITORY_CARDS_READ_SCOPE,
            TERRITORY_REQUEST_SCOPE,
            TERRITORY_COMPLETE_SCOPE,
            FIELD_SERVICE_READ_SCOPE,
            FIELD_SERVICE_WRITE_SCOPE,
        )

        assertTrue(canViewFieldService(scopes))
        assertTrue(canRequestTerritories(scopes))
        assertTrue(canCompleteTerritories(scopes))
        assertTrue(canWriteFieldService(scopes))
        assertEquals(
            listOf(AppTab.TERRITORIES, AppTab.FIELD_SERVICE, AppTab.SETTINGS),
            availableTabs(scopes),
        )
        assertEquals(AppTab.TERRITORIES, defaultTab(scopes))
        assertEquals(
            ConnectedLoadPlan(
                schedule = false,
                ownAssignments = false,
                territoryCards = true,
                fieldService = true,
                territoryRequests = true,
                directory = false,
                emergency = false,
            ),
            connectedLoadPlan(scopes),
        )
    }

    @Test
    fun `field service period helpers bound navigation safely`() {
        assertEquals("January 2030", fieldServicePeriodLabel(2030, 1))
        assertEquals("Select a month", fieldServicePeriodLabel(1999, 13))
        assertEquals(12 to 2029, previousPeriod(2030, 1))
        assertEquals(1 to 2031, nextPeriod(2030, 12))
        assertEquals(5 to 2030, previousPeriod(2030, 6))
    }

    @Test
    fun `the Field service page follows WordPress's month until one is picked`() {
        // Nothing loaded or picked yet: no month to show or to step from.
        val fresh = AppUiState()
        assertNull(pickedFieldServicePeriod(fresh))
        assertNull(shownFieldServicePeriod(fresh))
        assertEquals(0 to 0, fieldServiceMonthValue(fresh) to fieldServiceYear(fresh))
        assertFalse(fieldServicePeriodKnown(fieldServiceYear(fresh), fieldServiceMonthValue(fresh)))
        assertEquals("Latest month due", LATEST_DUE_MONTH_LABEL)

        // WordPress named October: shown, but not picked, so the next full load asks WordPress again.
        val opened = AppUiState(fieldService = FieldServiceMonth(10, 2026, emptyList()))
        assertNull(pickedFieldServicePeriod(opened))
        assertEquals(10 to 2026, shownFieldServicePeriod(opened))
        assertEquals(10 to 2026, fieldServiceMonthValue(opened) to fieldServiceYear(opened))
        assertTrue(fieldServicePeriodKnown(fieldServiceYear(opened), fieldServiceMonthValue(opened)))

        // November picked with the arrows stays, even before its reports arrive.
        val picked = opened.copy(fieldService = null, fieldServiceYear = 2026, fieldServiceMonthValue = 11)
        assertEquals(11 to 2026, pickedFieldServicePeriod(picked))
        assertEquals(11 to 2026, shownFieldServicePeriod(picked))
        assertEquals("November 2026", fieldServicePeriodLabel(fieldServiceYear(picked), fieldServiceMonthValue(picked)))

        // Half a month, or one out of range, is no pick.
        assertNull(pickedFieldServicePeriod(AppUiState(fieldServiceYear = 2026)))
        assertNull(pickedFieldServicePeriod(AppUiState(fieldServiceMonthValue = 11)))
        assertNull(pickedFieldServicePeriod(AppUiState(fieldServiceYear = 1999, fieldServiceMonthValue = 5)))
    }

    @Test
    fun `a load keeps typed reports' month, keeps a pick within its month, and otherwise follows WordPress`() {
        val november2026 = YearMonth.of(2026, 11)
        val october = FieldServiceMonth(10, 2026, emptyList())
        // Nothing loaded or picked: ask WordPress for the latest due month.
        assertEquals(FieldServiceRequest(null, null), fieldServiceRequest(AppUiState(), november2026))
        // October on screen, nothing typed: follow WordPress (it names October all month, then November).
        val open = AppUiState(tab = AppTab.FIELD_SERVICE, fieldService = october)
        assertEquals(FieldServiceRequest(null, null), fieldServiceRequest(open, YearMonth.of(2026, 12)))
        // Reports being typed keep their month, even after the 1st, so a reload never swaps them away.
        assertEquals(FieldServiceRequest(10 to 2026, null), fieldServiceRequest(open.copy(fieldServiceUnsaved = true), YearMonth.of(2026, 12)))
        // A month picked with the arrows stays until a new month starts.
        val picked = open.copy(
            fieldService = null,
            fieldServiceYear = 2026,
            fieldServiceMonthValue = 9,
            fieldServicePickedIn = november2026,
        )
        assertEquals(FieldServiceRequest(9 to 2026, 9 to 2026), fieldServiceRequest(picked, november2026))
        assertEquals(FieldServiceRequest(null, null), fieldServiceRequest(picked, YearMonth.of(2026, 12)))
        assertEquals(FieldServiceRequest(9 to 2026, 9 to 2026), fieldServiceRequest(picked.copy(fieldServiceUnsaved = true), YearMonth.of(2026, 12)))
    }

    @Test
    fun `an answer keeps a pick in force and otherwise follows WordPress`() {
        val november = FieldServiceMonth(11, 2026, emptyList())
        val pickedState = AppUiState(fieldServiceYear = 2026, fieldServiceMonthValue = 11, fieldServicePickedIn = YearMonth.of(2026, 11))
        val kept = pickedState.withFieldServiceLoaded(november, picked = 11 to 2026)
        assertEquals(11 to 2026, pickedFieldServicePeriod(kept))
        assertEquals(YearMonth.of(2026, 11), kept.fieldServicePickedIn)
        // A pick that expired was not asked for: the answer is WordPress's month and the pick goes.
        val followed = pickedState.withFieldServiceLoaded(november, picked = null)
        assertEquals(november, followed.fieldService)
        assertNull(pickedFieldServicePeriod(followed))
        assertNull(followed.fieldServicePickedIn)
        assertEquals(11 to 2026, shownFieldServicePeriod(followed))
        // Save and the report PDF use the month whose reports are loaded, never a picked month still loading.
        assertEquals(11 to 2026, loadedFieldServicePeriod(followed))
        assertNull(loadedFieldServicePeriod(pickedState))
    }

    @Test
    fun `a full load's answer replaces the page, a failure or no request leaves it, and lost access clears it`() {
        val october = FieldServiceMonth(10, 2026, emptyList())
        val november = FieldServiceMonth(11, 2026, emptyList())
        val before = AppUiState(fieldService = october, fieldServiceYear = 2026, fieldServiceMonthValue = 10, fieldServicePickedIn = YearMonth.of(2026, 11))

        val answered = before.withFullLoadFieldService(allowed = true, answer = Result.success(november), picked = null)
        assertEquals(november, answered.fieldService)
        assertNull(pickedFieldServicePeriod(answered))
        assertEquals(before, before.withFullLoadFieldService(allowed = true, answer = Result.failure(IllegalStateException("offline")), picked = null))
        assertEquals(before, before.withFullLoadFieldService(allowed = true, answer = null, picked = null))
        val lost = before.withFullLoadFieldService(allowed = false, answer = Result.success(november), picked = 10 to 2026)
        assertNull(lost.fieldService)
        assertNull(pickedFieldServicePeriod(lost))
        assertNull(lost.fieldServicePickedIn)
    }

    @Test
    fun `a page refresh's answer is dropped when the connection changed meanwhile`() {
        val november = FieldServiceMonth(11, 2026, emptyList())
        // The month's read has its own mark; another screen's load keeps its own.
        val loading = AppUiState(loading = true, fieldServiceLoading = true)
        val readable: (Throwable) -> String = { it.message.orEmpty() }

        assertNull(loading.afterFieldServiceRefresh("device-a", "device-b", Result.success(november), null, readable))
        assertNull(loading.afterFieldServiceRefresh("device-a", null, Result.success(november), null, readable))
        val shown = loading.afterFieldServiceRefresh("device-a", "device-a", Result.success(november), null, readable)!!
        assertEquals(november, shown.fieldService)
        assertFalse(shown.fieldServiceLoading)
        assertTrue(shown.loading)
        val failed = loading.afterFieldServiceRefresh("device-a", "device-a", Result.failure(IllegalStateException("Offline.")), null, readable)!!
        assertNull(failed.fieldService)
        assertFalse(failed.fieldServiceLoading)
        assertEquals("Offline.", failed.error)
    }

    @Test
    fun `the month arrows step from the month shown, or from the month before today when none is known`() {
        assertEquals(YearMonth.of(2026, 10), fieldServiceStepBase(2026, 10, LocalDate.of(2027, 3, 1)))
        // WordPress has not named a month (or could not): the month before the congregation's today.
        assertEquals(YearMonth.of(2026, 10), fieldServiceStepBase(0, 0, LocalDate.of(2026, 11, 17)))
        assertEquals(YearMonth.of(2026, 12), fieldServiceStepBase(0, 0, LocalDate.of(2027, 1, 1)))
    }

    @Test
    fun `the phone asks WordPress for the opening month and saves to the month on screen`() {
        val viewModel = Files.readString(
            findRepositoryFile("android-app/app/src/main/java/za/org/congregationassistant/ui/AppViewModel.kt"),
        )
        // An administrator's full loads and page refreshes ask by the same tested rule and apply
        // answers through tested functions. A group leader's publisher phone reads the month only
        // through the page refresh, never in its full load.
        assertEquals(2, viewModel.split("fieldServiceRequest(state, YearMonth.now())").size - 1)
        assertTrue(viewModel.contains("if (period == null) api.latestDueFieldService() else api.fieldService(period.first, period.second)"))
        assertTrue(
            viewModel.contains(
                "state.afterFieldServiceRefresh(\n                    deviceId,\n                    api.currentSession()?.deviceId,\n" +
                    "                    result,\n                    request.picked,\n                    ::readable,\n",
            ),
        )
        assertTrue(viewModel.contains(").withFullLoadFieldService(\n"))
        assertFalse("The full load no longer sets the month fields inline.", viewModel.contains("fieldServiceYear = fieldServicePicked"))
        // Save, the report PDF and Remind all take the month whose reports are loaded.
        val loadedMonth = "val (month, year) = loadedFieldServicePeriod(state) ?: return"
        assertEquals(3, viewModel.split(loadedMonth).size - 1)
        // A group leader's phone sends only the rows he filled in; an administrator's sends them all.
        assertTrue(viewModel.contains("captureChange(AdminNumber.REPORTS) { api.saveFieldService(month, year, sending) }"))
        assertTrue(viewModel.contains("?.let { groupLeaderSaveInputs(it, reports) } ?: reports"))
        assertFalse("The phone's clock no longer picks the month.", viewModel.contains("currentFieldServicePeriod"))
    }

    @Test
    fun `territory management scope is separate from request and complete scopes`() {
        val groupScopes = listOf(
            "session:self",
            TERRITORY_CARDS_READ_SCOPE,
            TERRITORY_REQUEST_SCOPE,
            TERRITORY_COMPLETE_SCOPE,
            FIELD_SERVICE_READ_SCOPE,
            FIELD_SERVICE_WRITE_SCOPE,
        )
        assertFalse(canManageTerritories(groupScopes))

        val managerScopes = groupScopes + TERRITORY_MANAGE_SCOPE
        assertTrue(canManageTerritories(managerScopes))
        assertTrue(canRequestTerritories(managerScopes))
        assertTrue(canCompleteTerritories(managerScopes))
    }

    @Test
    fun `coordinator scopes unlock every tab starting at the overview`() {
        val scopes = listOf(
            SCHEDULE_READ_SCOPE,
            ASSIGNMENTS_SELF_SCOPE,
            "schedule:candidates",
            "schedule:swap",
            "service-schedule:candidates",
            "service-schedule:swap",
            "public-talks:candidates",
            "public-talks:swap",
            "support-roster:candidates",
            "support-roster:swap",
            FIELD_SERVICE_READ_SCOPE,
            FIELD_SERVICE_WRITE_SCOPE,
            TERRITORY_CARDS_READ_SCOPE,
            TERRITORY_REQUEST_SCOPE,
            TERRITORY_COMPLETE_SCOPE,
            TERRITORY_MANAGE_SCOPE,
            PARTICIPANTS_READ_SCOPE,
            PARTICIPANTS_WRITE_SCOPE,
            EMERGENCY_READ_SCOPE,
        )

        assertTrue(canManageTerritories(scopes))
        assertTrue(canViewDirectory(scopes))
        assertTrue(canWriteDirectory(scopes))
        assertTrue(canViewEmergency(scopes))
        assertEquals(
            listOf(
                AppTab.ASSIGNMENTS,
                AppTab.SCHEDULE,
                AppTab.TERRITORIES,
                AppTab.FIELD_SERVICE,
                AppTab.DIRECTORY,
                AppTab.EMERGENCY,
                AppTab.SETTINGS,
            ),
            availableTabs(scopes),
        )
        assertEquals(AppTab.ASSIGNMENTS, defaultTab(scopes))
        assertEquals(
            AppTab.SCHEDULE,
            defaultTab(scopes.filterNot { it == ASSIGNMENTS_SELF_SCOPE }),
        )
        assertEquals(
            ConnectedLoadPlan(
                schedule = true,
                ownAssignments = true,
                territoryCards = true,
                fieldService = true,
                territoryRequests = true,
                directory = true,
                emergency = true,
            ),
            connectedLoadPlan(scopes),
        )
    }

    @Test
    fun `secretary directory and emergency scopes add their tabs and loads`() {
        val scopes = listOf(
            SCHEDULE_READ_SCOPE,
            "schedule:candidates",
            "schedule:swap",
            "service-schedule:candidates",
            "service-schedule:swap",
            FIELD_SERVICE_READ_SCOPE,
            FIELD_SERVICE_WRITE_SCOPE,
            PARTICIPANTS_READ_SCOPE,
            EMERGENCY_READ_SCOPE,
        )

        assertTrue(canViewDirectory(scopes))
        assertTrue(canViewEmergency(scopes))
        assertFalse(canViewTerritoryCards(scopes))
        assertEquals(
            listOf(
                AppTab.SCHEDULE,
                AppTab.FIELD_SERVICE,
                AppTab.DIRECTORY,
                AppTab.EMERGENCY,
                AppTab.SETTINGS,
            ),
            availableTabs(scopes),
        )
        assertEquals(AppTab.SCHEDULE, defaultTab(scopes))
        assertEquals(
            ConnectedLoadPlan(
                schedule = true,
                ownAssignments = false,
                territoryCards = false,
                fieldService = true,
                territoryRequests = false,
                directory = true,
                emergency = true,
            ),
            connectedLoadPlan(scopes),
        )
    }

    @Test
    fun `territory request titles describe specific and open cards`() {
        val base = TerritoryRequest(
            id = "request-1",
            territoryId = "territory-7",
            territoryNumber = 14,
            territoryLocality = "North",
            groupId = 7,
            status = "open",
            note = null,
            createdAt = "2030-01-01 00:00:00",
            updatedAt = "2030-01-01 00:00:00",
            resolvedAt = null,
        )
        assertEquals("Territory 14 · North", requestTitle(base))
        assertEquals("Territory 14 · North", requestTitle(base.copy(territoryType = "house_to_house")))
        assertEquals("Territory 14 · North · Business", requestTitle(base.copy(territoryType = "business")))
        assertEquals("Territory 14 · North · Letter writing", requestTitle(base.copy(territoryType = "letter_writing")))
        assertEquals(
            "Any available card",
            requestTitle(
                base.copy(
                    territoryId = null,
                    territoryNumber = null,
                    territoryLocality = null,
                    territoryType = null,
                ),
            ),
        )
    }

    @Test
    fun `mixed operator tabs follow scopes without changing linked admin default`() {
        val scopes = listOf(
            SCHEDULE_READ_SCOPE,
            ASSIGNMENTS_SELF_SCOPE,
            TERRITORY_CARDS_READ_SCOPE,
        )

        assertEquals(
            listOf(
                AppTab.ASSIGNMENTS,
                AppTab.SCHEDULE,
                AppTab.TERRITORIES,
                AppTab.FIELD_SERVICE,
                AppTab.SETTINGS,
            ),
            availableTabs(scopes),
        )
        assertEquals(AppTab.ASSIGNMENTS, defaultTab(scopes))
        assertEquals(
            ConnectedLoadPlan(
                schedule = true,
                ownAssignments = true,
                territoryCards = true,
                fieldService = false,
                territoryRequests = false,
                directory = false,
                emergency = false,
            ),
            connectedLoadPlan(scopes),
        )
    }

    @Test
    fun `successful portfolio refresh retains only an allocated open card`() {
        val visibleCard = territoryCardSummary("territory-5")
        val portfolio = TerritoryPortfolio(
            contractVersion = 1,
            congregationName = "Riverside Congregation",
            accessMode = TerritoryAccessMode.ALLOCATED,
            cards = listOf(visibleCard),
        )

        assertTrue(territoryDetailStillAllocated(portfolio, detail = null))
        assertTrue(
            territoryDetailStillAllocated(
                portfolio,
                TerritoryDetailUiState(territoryId = visibleCard.territoryId),
            ),
        )
        assertFalse(
            territoryDetailStillAllocated(
                portfolio,
                TerritoryDetailUiState(territoryId = "territory-removed"),
            ),
        )
        assertFalse(
            territoryDetailStillAllocated(
                portfolio = null,
                detail = TerritoryDetailUiState(territoryId = visibleCard.territoryId),
            ),
        )
    }

    @Test
    fun `a session without readable modules opens settings safely`() {
        assertEquals(listOf(AppTab.SETTINGS), availableTabs(listOf("session:self")))
        assertEquals(AppTab.SETTINGS, defaultTab(listOf("session:self")))
    }

    @Test
    fun `sessions with own assignments start on their overview regardless of mode`() {
        assertEquals(
            AppTab.ASSIGNMENTS,
            defaultTab(listOf("schedule:read", "assignments:self")),
        )
        assertEquals(AppTab.SCHEDULE, defaultTab(listOf("schedule:read", "schedule:swap")))
    }

    @Test
    fun `linked admin keeps fresh assignments when profile or schedule fails`() {
        val scheduleFailure = IllegalStateException("schedule unavailable")
        val profileFailure = IllegalStateException("profile unavailable")

        val reconciled = reconcileAdminLoad(
            profileResult = Result.failure<String>(profileFailure),
            scheduleResult = Result.failure<String>(scheduleFailure),
            assignmentsResult = Result.success("fresh assignments"),
            previousProfile = "previous profile",
            previousSchedule = "previous schedule",
            previousAssignments = "previous assignments",
        )

        assertEquals("previous profile", reconciled.profile)
        assertEquals("previous schedule", reconciled.schedule)
        assertEquals("fresh assignments", reconciled.assignments)
        assertEquals(scheduleFailure, reconciled.failure)
        assertFalse(reconciled.adminDataFresh)
    }

    @Test
    fun `linked admin assignment failure preserves old overview without blocking fresh admin data`() {
        val assignmentsFailure = IllegalStateException("assignments unavailable")

        val reconciled = reconcileAdminLoad(
            profileResult = Result.success("fresh profile"),
            scheduleResult = Result.success("fresh schedule"),
            assignmentsResult = Result.failure<String>(assignmentsFailure),
            previousProfile = "previous profile",
            previousSchedule = "previous schedule",
            previousAssignments = "previous assignments",
        )

        assertEquals("fresh profile", reconciled.profile)
        assertEquals("fresh schedule", reconciled.schedule)
        assertEquals("previous assignments", reconciled.assignments)
        assertEquals(assignmentsFailure, reconciled.failure)
        assertTrue(reconciled.adminDataFresh)
    }

    @Test
    fun `unlinked admin clears any obsolete assignment overview`() {
        val reconciled = reconcileAdminLoad(
            profileResult = Result.success("fresh profile"),
            scheduleResult = Result.success("fresh schedule"),
            assignmentsResult = null,
            previousProfile = "previous profile",
            previousSchedule = "previous schedule",
            previousAssignments = "obsolete assignments",
        )

        assertEquals(null, reconciled.assignments)
        assertEquals(null, reconciled.failure)
        assertTrue(reconciled.adminDataFresh)
    }

    @Test
    fun `schedule downloads complete weeks with a timezone guard day`() {
        assertEquals(
            "2029-12-31" to "2030-04-14",
            mobileScheduleDateRange(LocalDate.parse("2030-01-07")),
        )
        assertEquals(
            "2030-01-07" to "2030-04-14",
            mobileScheduleDateRange(LocalDate.parse("2030-01-13")),
        )
    }

    @Test
    fun `observable session summary contains no credentials`() {
        val summary = session().toAppSession()

        assertEquals("device-1", summary.deviceId)
        assertEquals(DeviceMode.PARTICIPANT, summary.mode)
        assertEquals(listOf("schedule:read", "assignments:self"), summary.scopes)
        assertFalse(
            AppSession::class.java.declaredFields.any {
                it.name.contains("token", ignoreCase = true) ||
                    it.name.equals("server", ignoreCase = true)
            },
        )
    }

    @Test
    fun `admin action scopes remain empty until a complete fresh load`() {
        val appSession = session().copy(
            mode = DeviceMode.ADMIN,
            scopes = listOf("schedule:read", "schedule:swap"),
        ).toAppSession()

        assertTrue(
            AppUiState(
                session = appSession,
                adminDataFresh = false,
            ).scheduleActionScopes().isEmpty(),
        )
        assertEquals(
            listOf("schedule:read", "schedule:swap"),
            AppUiState(
                session = appSession,
                adminDataFresh = true,
            ).scheduleActionScopes(),
        )
    }

    @Test
    fun `closing a territory card clears its sensitive image bytes`() {
        val image = byteArrayOf(1, 2, 3, 4)
        val cleared = AppUiState(
            territoryDetail = TerritoryDetailUiState(
                territoryId = "territory-1",
                mapImage = image,
            ),
        ).withoutTerritoryDetail()

        assertEquals(null, cleared.territoryDetail)
        assertTrue(image.all { it == 0.toByte() })
    }

    @Test
    fun `resume surfaces background recovery over an existing connected screen`() {
        val recoveryMessage =
            "For safety, revoke the old device in WordPress before pairing again."

        val reconciled = resumedDisconnectedState(
            currentState = AppUiState(
                session = session().toAppSession(),
                loading = true,
                notice = "Schedule refreshed.",
            ),
            recoveryMessage = recoveryMessage,
        )

        requireNotNull(reconciled)
        assertEquals(recoveryMessage, reconciled.error)
        assertEquals(null, reconciled.session)
        assertFalse(reconciled.loading)
        assertEquals(null, reconciled.notice)
        assertFalse(reconciled.reminders.available)
    }

    @Test
    fun `resume leaves an ordinary unpaired screen unchanged`() {
        assertEquals(
            null,
            resumedDisconnectedState(
                currentState = AppUiState(),
                recoveryMessage = null,
            ),
        )
    }

    private fun schedule(contractVersion: Int) = Schedule(
        from = "2030-01-01",
        to = "2030-01-31",
        weeks = emptyList(),
        serviceAssignments = emptyList(),
        publicTalks = emptyList(),
        contractVersion = contractVersion,
    )

    private fun session() = MobileSession(
        server = "https://example.org/wp-json/clm-mobile/v1",
        deviceId = "device-1",
        mode = DeviceMode.PARTICIPANT,
        scopes = listOf("schedule:read", "assignments:self"),
        accessToken = "access",
        accessExpiresAt = "2030-01-01 00:15:00",
        refreshToken = "refresh",
        refreshExpiresAt = "2030-01-31 00:00:00",
    )

    private fun territoryCardSummary(territoryId: String) = TerritoryCardSummary(
        territoryId = territoryId,
        number = 5,
        locality = "Ardley North",
        allocationType = "midweek_group",
        allocationPurpose = "convention_campaign",
        responsibleLabel = "Midweek Group",
        assignedDate = "2030-01-02",
        estimatedCompletionDate = "2030-01-19",
        hasPreview = true,
    )

    private fun findRepositoryFile(relativePath: String): Path {
        val start = Path.of(System.getProperty("user.dir")).toAbsolutePath()
        return generateSequence(start) { it.parent }
            .map { it.resolve(relativePath) }
            .firstOrNull(Files::isRegularFile)
            ?: error("Could not find repository file: $relativePath")
    }

    @Test
    fun aScheduleEditReloadsOnlyTheScheduleAndOwnAssignments() {
        val everything = connectedLoadPlan(
            listOf(
                "schedule:read", "assignments:self", "territories:cards:read", "territories:request",
                "field-service:read", "participants:read", "emergency:read",
            ),
        )
        val afterEdit = everything.afterScheduleEdit()

        assertEquals(
            ConnectedLoadPlan(
                schedule = true,
                ownAssignments = true,
                territoryCards = false,
                fieldService = false,
                territoryRequests = false,
                directory = false,
                emergency = false,
            ),
            afterEdit,
        )
        // A phone without the schedule never starts loading it because of an edit.
        assertEquals(false, connectedLoadPlan(listOf("assignments:self")).afterScheduleEdit().schedule)
    }
}

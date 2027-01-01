package za.org.congregationassistant.data

import java.nio.file.Files
import kotlinx.coroutines.runBlocking
import org.json.JSONArray
import org.json.JSONObject
import org.junit.Assert.assertEquals
import org.junit.Assert.assertFalse
import org.junit.Assert.assertNull
import org.junit.Assert.assertTrue
import org.junit.Test
import za.org.congregationassistant.ui.AppTab
import za.org.congregationassistant.ui.AppUiState
import za.org.congregationassistant.ui.MaintenanceUiState
import za.org.congregationassistant.ui.NavSlot
import za.org.congregationassistant.ui.asksWhetherMaintenanceOpens
import za.org.congregationassistant.ui.availableTabs
import za.org.congregationassistant.ui.canBeCancelled
import za.org.congregationassistant.ui.cancelQuestion
import za.org.congregationassistant.ui.cardName
import za.org.congregationassistant.ui.cardRevision
import za.org.congregationassistant.ui.completionShown
import za.org.congregationassistant.ui.completionText
import za.org.congregationassistant.ui.groupedNavigationSlots
import za.org.congregationassistant.ui.inboxDestinationTab
import za.org.congregationassistant.ui.maintenanceChangedMeanwhile
import za.org.congregationassistant.ui.maintenanceDueText
import za.org.congregationassistant.ui.maintenanceMonthLabel
import za.org.congregationassistant.ui.maintenanceRefusal
import za.org.congregationassistant.ui.navSlotFor
import za.org.congregationassistant.ui.openedFromInbox
import za.org.congregationassistant.ui.peopleToOffer
import za.org.congregationassistant.ui.plannedMonth
import za.org.congregationassistant.ui.saved
import za.org.congregationassistant.ui.tellsOfRequests
import za.org.congregationassistant.ui.ticksOpen
import za.org.congregationassistant.ui.waitingRequests
import za.org.congregationassistant.ui.whoHasIt
import za.org.congregationassistant.ui.withAssignment
import za.org.congregationassistant.ui.withMaintenanceCard
import za.org.congregationassistant.ui.withOverview

class MaintenanceContractTest {
    private val fixture = JSONObject(
        Files.readString(MeetingsContractHarness.findRepositoryFile("contracts/fixtures/mobile-maintenance-v1.json")),
    )

    @Test
    fun `parses overview and candidates from contract fixture`() {
        val overview = JsonCodec.maintenanceOverview(fixture.getJSONObject("overview").toString())
        assertEquals("2026-12", overview.currentMonth)
        assertTrue(overview.isManager)
        assertTrue(overview.canPickHelperNames)
        assertEquals("Casey Example", overview.contacts.khcName)
        assertEquals("Jordan Example", overview.contacts.assistantName)
        assertEquals(8, overview.categories.size)
        assertEquals(listOf(MaintenanceCongregation(id = 1, name = "Example East")), overview.congregations)
        assertEquals(1, overview.myAssignments.size)
        val task = overview.myAssignments.single()
        assertEquals("EX-02", task.cardCode)
        assertEquals("Example gate check", task.cardTitle)
        assertTrue(task.isHighRisk)
        assertTrue(task.hasSourcePdf)
        assertEquals(1, task.progressTicked)
        assertEquals(2, task.progressTotal)
        assertEquals("done", task.checklistState["s1-i1"]?.status)
        assertEquals("Robin Example", task.helpers.single().displayName)
        assertEquals(listOf("EX-01", "EX-03"), overview.dueCards.map { it.code })
        assertEquals(listOf(true, false), overview.dueCards.map { it.overdue })
        assertEquals(listOf("2026-10", "2026-12"), overview.dueCards.map { it.dueMonth })
        assertEquals(1, overview.openRequests.size)

        val otherJson = JSONObject(fixture.getJSONObject("overview").getJSONArray("managedAssignments").getJSONObject(0).toString()).apply {
            put("mainAssigneeId", "")
            put("mainAssigneeName", "Example East")
            put("congregationId", 1)
            put("congregationName", "Example East")
            put("canRequestHelp", false)
        }
        val otherTask = JsonCodec.maintenanceAssignment(otherJson.toString())
        assertEquals(1, otherTask.congregationId)
        assertEquals("Example East", otherTask.congregationName)
        assertFalse(otherTask.canRequestHelp)

        val candidates = JsonCodec.maintenanceCandidates(fixture.getJSONObject("candidates").toString())
        assertEquals(listOf("Dana Example", "Robin Example"), candidates.map { it.displayName })
    }

    @Test
    fun `parses profile maintenance flag defaulting false when absent`() {
        fun profileJson(maintenance: Boolean? = null): String = JSONObject(
            """{"deviceId":"dev-1","mode":"participant","scopes":["session:self","assignments:self"],
                "participant":{"participantId":"p-1","displayName":"Alex Example"},
                "accessExpiresAt":"2030-01-01 00:00:00","refreshExpiresAt":"2030-02-01 00:00:00"}""",
        ).apply {
            if (maintenance != null) put("maintenance", maintenance)
        }.toString()

        assertTrue(JsonCodec.profile(profileJson(maintenance = true)).maintenance)
        assertFalse(JsonCodec.profile(profileJson(maintenance = null)).maintenance)
    }

    @Test
    fun `places Maintenance tab in More slot only when enabled and routes all inbox kinds`() {
        val hidden = availableTabs(
            scopes = setOf("assignments:self"),
            administrator = false,
            canUseMaintenance = false,
        )
        assertFalse(AppTab.MAINTENANCE in hidden)

        val shown = availableTabs(
            scopes = setOf("assignments:self"),
            administrator = false,
            canUseMaintenance = true,
        )
        assertTrue(AppTab.MAINTENANCE in shown)
        assertTrue(NavSlot.MORE in groupedNavigationSlots(shown))
        assertTrue(AppTab.MAINTENANCE in NavSlot.MORE.availableTabs(shown))
        assertEquals(NavSlot.MORE, navSlotFor(AppTab.MAINTENANCE, shown))

        val kinds = fixture.getJSONObject("inbox").getJSONArray("kinds")
        val targetTab = fixture.getJSONObject("inbox").getString("targetTab")
        for (i in 0 until kinds.length()) {
            val kind = kinds.getString(i)
            assertEquals(
                "Inbox kind $kind should open Maintenance",
                AppTab.MAINTENANCE,
                inboxDestinationTab(targetTab = targetTab, tabs = shown, current = AppTab.ASSIGNMENTS, kind = kind),
            )
        }
    }

    @Test
    fun `an overdue card shows its month, and that month is assigned`() {
        val (tap, frame) = overview().dueCards
        assertEquals("Overdue: ${maintenanceMonthLabel("2026-10")}", maintenanceDueText(tap))
        assertEquals("Due: ${maintenanceMonthLabel("2026-12")}", maintenanceDueText(frame))
        assertEquals("2026-10", tap.plannedMonth())
        assertEquals("2026-12", frame.plannedMonth())
        assertEquals("not a month", maintenanceMonthLabel("not a month"))
    }

    @Test
    fun `a due card without the overdue fields is due this month and offers no skip`() {
        val json = JSONObject(fixture.getJSONObject("overview").toString())
        json.getJSONArray("dueCards").getJSONObject(0).apply {
            remove("overdue")
            remove("dueMonth")
        }
        val card = JsonCodec.maintenanceOverview(json.toString()).dueCards.first()
        assertFalse(card.overdue)
        assertNull(card.dueMonth)
        assertEquals("2026-12", card.plannedMonth())
    }

    @Test
    fun `an overdue card somebody still has says who`() {
        assertEquals(listOf(null, null), overview().dueCards.map { it.assignmentId ?: it.assignedTo })
        val json = JSONObject(fixture.getJSONObject("overview").toString())
        json.getJSONArray("dueCards").put(fixture.getJSONObject("dueCardSomebodyHas"))
        val card = JsonCodec.maintenanceOverview(json.toString()).dueCards.last()
        assertEquals("Alex Example has this card", card.whoHasIt())
        assertEquals("Somebody has this card", card.copy(assignedTo = null).whoHasIt())
        assertNull(overview().dueCards.first().whoHasIt())
        assertEquals("asg-2", card.assignmentId)
        assertEquals("2026-11", card.plannedMonth())
    }

    @Test
    fun `a completion and a cancellation send the version that was shown`() = runBlocking {
        val requests = mutableListOf<MobileHttpRequest>()
        val task = overview().myAssignments.single()
        val client = MeetingsContractHarness.recordingClient(requests) {
            MobileHttpResponse(200, fixture.getJSONObject("overview").getJSONArray("myAssignments").getJSONObject(0).toString())
        }
        client.completeMaintenanceAssignment(
            assignmentId = task.id,
            completedDate = "2026-12-12",
            durationMinutes = 45,
            volunteerCount = 2,
            repairNotes = "Made-up note: the example hinge needs oil.",
            rowVersion = task.rowVersion,
        )
        client.cancelMaintenanceAssignment(task.id, task.rowVersion)
        listOf("complete", "cancel").zip(requests).forEach { (name, request) ->
            val expected = fixture.getJSONObject(name)
            assertEquals("POST", request.method)
            assertEquals("https://example.org/wp-json/clm-mobile/v1${expected.getString("path")}", request.url)
            assertEquals(MeetingsContractHarness.canonical(expected.getJSONObject("body")), String(request.body, Charsets.UTF_8))
        }
        assertEquals(2, requests.size)
        val conflicts = fixture.getJSONArray("conflicts")
        for (i in 0 until conflicts.length()) {
            val conflict = conflicts.getJSONObject(i)
            assertTrue(maintenanceChangedMeanwhile(ApiException(conflict.getInt("status"), conflict.getString("code"), "Reload.")))
        }
    }

    @Test
    fun `a manager takes a card back until it is recorded, and it is gone at once`() {
        val task = overview().managedAssignments.single()
        assertTrue(task.canBeCancelled(isManager = true))
        assertTrue(task.copy(status = "completed").canBeCancelled(isManager = true))
        assertFalse(task.canBeCancelled(isManager = false))
        listOf("recorded", "cancelled").forEach { assertFalse(task.copy(status = it).canBeCancelled(isManager = true)) }
        assertEquals("Alex Example and the helpers no longer see it.", task.cancelQuestion())
        assertEquals("Example East no longer has it.", task.copy(congregationId = 1, congregationName = "Example East").cancelQuestion())

        val after = MaintenanceUiState(overview = overview(), saving = true, selectedAssignmentId = task.id)
            .saved(task.copy(status = "cancelled", rowVersion = 3), inForm = false)
        assertNull(after.selectedAssignmentId)
        assertEquals(emptyList<MaintenanceAssignment>(), after.overview?.myAssignments)
        assertEquals(emptyList<MaintenanceAssignment>(), after.overview?.managedAssignments)
        assertEquals(emptyList<MaintenanceHelperRequest>(), after.overview?.openRequests)
    }

    @Test
    fun `a cancelled assignment is not one of my tasks`() {
        val json = JSONObject(fixture.getJSONObject("overview").toString())
        json.getJSONArray("myAssignments").getJSONObject(0).put("status", "cancelled")
        assertTrue(JsonCodec.maintenanceOverview(json.toString()).myAssignments.isEmpty())
    }

    @Test
    fun `a tick does not count as another completion`() {
        val task = overview().myAssignments.single()
        assertEquals(task.completionShown(), task.copy(rowVersion = 3, progressTicked = 2, status = "assigned").completionShown())
        assertFalse(task.completionShown() == task.copy(rowVersion = 3, status = "completed", completedDate = "2026-12-12").completionShown())
    }

    @Test
    fun `a helper request in the Inbox waits for an answer`() {
        fun inbox(kind: String) = InboxFeed(
            items = listOf(InboxNotification(id = "n-1", category = "maintenance", kind = kind, title = "", body = "", targetTab = "assignments", createdAt = "2026-12-09 08:30:00")),
            unreadCount = 1,
            version = "v1",
        )
        assertTrue(inbox("maintenance_helper_request").tellsOfRequests())
        assertFalse(inbox("maintenance_assigned").tellsOfRequests())
    }

    @Test
    fun `the message about a first card asks WordPress whether Maintenance opens`() {
        val without = listOf(AppTab.ASSIGNMENTS, AppTab.SETTINGS)
        assertTrue(asksWhetherMaintenanceOpens("maintenance_assigned", without))
        assertFalse(asksWhetherMaintenanceOpens("maintenance_assigned", without + AppTab.MAINTENANCE))
        assertFalse(asksWhetherMaintenanceOpens("assignment_assigned", without))
        assertFalse(asksWhetherMaintenanceOpens(null, without))

        val source = Files.readString(
            MeetingsContractHarness.findRepositoryFile("android-app/app/src/main/java/za/org/congregationassistant/ui/AppViewModel.kt"),
        )
        val open = source.substringAfter("private fun openMaintenanceFromInbox(").substringBefore("\n    }\n")
        // Only after WordPress has answered, and not over something else opened meanwhile.
        assertTrue(open.indexOf("api.profile()") in 0 until open.indexOf("if (!state.inboxOpen) return@launch"))
        assertTrue(open.indexOf("if (!state.inboxOpen) return@launch") < open.indexOf("selectTab(AppTab.MAINTENANCE)"))
        // The card of the message, on a phone with Maintenance too.
        val asked = "state.copy(maintenance = state.maintenance.openedFromInbox(kind, assignmentId))"
        assertTrue(open.indexOf(asked) in 0 until open.indexOf("selectTab(AppTab.MAINTENANCE)"))
        val tap = source.substringAfter("fun markInboxNotificationRead(").substringBefore("\n    }\n")
        assertTrue(tap.indexOf(asked) in 0 until tap.indexOf("selectTab(destinationTab)"))
    }

    @Test
    fun `each Maintenance PDF has a name the app can open and share`() = runBlocking {
        suspend fun names(disposition: String?): List<String> {
            val client = MeetingsContractHarness.recordingClient(
                mutableListOf(),
                binary = { MobileBinaryHttpResponse(200, "%PDF-1.4 made up %%EOF".toByteArray(), "application/pdf", disposition) },
            ) { MobileHttpResponse(500, "") }
            return listOf(client.maintenanceAssignmentPdf("asg-1"), client.maintenanceCardPdf("card-1"), client.maintenanceYearlySchedulePdf()).map { it.fileName }
        }
        val own = names(null)
        assertEquals(listOf("clm-task-card.pdf", "clm-task-card-original.pdf", "clm-maintenance-schedule.pdf"), own)
        // As the plugin names them (Maintenance_Card_Export); an imported file keeps any name there.
        val sent = listOf("clm-task-card-ex-01-garden-tap-check-19ff7112.pdf", "clm-maintenance-schedule-2026.pdf")
        sent.forEach { assertEquals(it, names("attachment; filename=\"$it\"").first()) }
        assertEquals(own, names("attachment; filename=\"../My card.pdf\""))
        (own + sent).forEach { assertTrue(it, isReportFileName(it)) }
        // WordPress keeps an imported file that has a few bytes after its end.
        assertTrue(isPdfDocument("%PDF-1.4 made up %%EOF${" ".repeat(500)}".toByteArray()))
        assertFalse(isPdfDocument("%PDF-1.4 made up %%EOF${"x".repeat(5000)}".toByteArray()))
    }

    @Test
    fun `an original PDF opens with any number of bytes after its end`() = runBlocking {
        fun client(body: String) = MeetingsContractHarness.recordingClient(
            mutableListOf(),
            binary = { MobileBinaryHttpResponse(200, body.toByteArray(), "application/pdf", null) },
        ) { MobileHttpResponse(500, "") }
        val stored = "%PDF-1.4 made up %%EOF${"x".repeat(5000)}"
        assertEquals(stored.length, client(stored).maintenanceCardPdf("card-1").bytes.size)
        // What the plugin makes itself has no such bytes, and a file that is no PDF is still refused.
        assertTrue(runCatching { client(stored).maintenanceAssignmentPdf("asg-1") }.exceptionOrNull() is ApiException)
        assertTrue(runCatching { client("%PDF-1.4 no end at all").maintenanceCardPdf("card-1") }.exceptionOrNull() is ApiException)
    }

    @Test
    fun `an Inbox message names the card it is about`() {
        fun item(json: JSONObject) = JsonCodec.inboxFeed(
            JSONObject().put("unreadCount", 1).put("version", "0123456789abcdef").put(
                "items",
                JSONArray().put(
                    json.put("id", "n-1").put("category", "maintenance").put("targetTab", "assignments").put("createdAt", "2026-12-09 08:30:00"),
                ),
            ).toString(),
        ).items.single()

        val items = fixture.getJSONObject("inbox").getJSONArray("items")
        val read = (0 until items.length()).map { item(JSONObject(items.getJSONObject(it).toString())) }
        assertEquals("asg-1", read.first { it.title == "Maintenance task assigned" }.assignmentId)
        assertNull(read.first { it.title == "Maintenance task cancelled" }.assignmentId)
        // One that can't be used opens the list; the message itself stays.
        listOf("a/b", "", 7, JSONObject.NULL).forEach { id ->
            assertNull(item(JSONObject(items.getJSONObject(0).toString()).put("assignmentId", id)).assignmentId)
        }
    }

    @Test
    fun `a message opens its card, once WordPress has answered when it is new`() {
        val page = overview()
        val other = page.myAssignments.single().copy(id = "asg-other")
        val before = MaintenanceUiState(loading = true, overview = page.copy(myAssignments = listOf(other), managedAssignments = emptyList()), selectedAssignmentId = other.id)

        // Not known yet: no other card shows meanwhile, and a read from before the tap does not count.
        val waiting = before.openedFromInbox("maintenance_assigned", "asg-1")
        assertFalse(waiting.loading)
        assertNull(waiting.overview)
        assertNull(waiting.selectedAssignmentId)
        val opened = waiting.withOverview(page)
        assertEquals("asg-1", opened.selectedAssignmentId)
        assertNull(opened.askedForId)
        // Also as the first thing the page shows, and at once when the card is known.
        assertEquals("asg-1", (null as MaintenanceUiState?).openedFromInbox("maintenance_assigned", "asg-1").withOverview(page).selectedAssignmentId)
        assertEquals("asg-1", opened.copy(selectedAssignmentId = null).openedFromInbox("maintenance_assigned", "asg-1").selectedAssignmentId)

        // Gone, or a message without a card: the list, and not the card that was open before.
        assertNull(waiting.copy(askedForId = "asg-gone").withOverview(page).selectedAssignmentId)
        assertNull(before.openedFromInbox("maintenance_assigned", null).selectedAssignmentId)
        // A reload keeps the open card open.
        assertEquals("asg-1", opened.withOverview(page).selectedAssignmentId)
    }

    @Test
    fun `Back from the card of a message leads to the list that has it`() {
        val page = overview().copy(isManager = true)
        val waiting = (null as MaintenanceUiState?).openedFromInbox("maintenance_completed", "asg-1")
        assertFalse(waiting.withOverview(page).manageShown)
        assertTrue(waiting.withOverview(page.copy(myAssignments = emptyList())).manageShown)
        assertTrue((null as MaintenanceUiState?).openedFromInbox("maintenance_due", null).withOverview(page).manageShown)
        assertFalse((null as MaintenanceUiState?).openedFromInbox("maintenance_due", null).withOverview(page.copy(isManager = false)).manageShown)
    }

    @Test
    fun `the code stands with the title, and what was asked for waits`() {
        val due = overview().dueCards.first()
        assertEquals("${due.title} (${due.code})", due.cardName())
        assertEquals(due.title, due.copy(code = "").cardName())

        val request = MaintenanceHelperRequest("r-1", "asg-1", "p-1", "Alex Example", listOf(MaintenancePerson("p-2", "Robin Example")), "One more, please.", "open")
        val task = overview().myAssignments.single()
        assertEquals(
            listOf("Waiting for an answer: Robin Example · One more, please.", "Waiting for an answer: helpers"),
            task.copy(helperRequests = listOf(request, request.copy(status = "handled"), request.copy(requestedPeople = emptyList(), note = ""))).waitingRequests(),
        )
    }

    @Test
    fun `who was asked for comes first when a request is approved`() {
        val people = listOf("a", "b", "c", "main").map { MaintenancePerson(it, "Example $it") }
        val request = MaintenanceHelperRequest("r1", "t1", "main", "Example main", listOf(people[2]), "", "open")
        assertEquals(listOf("c", "a", "b"), request.peopleToOffer(people, "main").map { it.participantId })
        assertEquals(listOf("c"), request.peopleToOffer(request.requestedPeople, "main").map { it.participantId })
    }

    @Test
    fun `opening another card takes the message about the last one away`() {
        val state = AppUiState(maintenance = MaintenanceUiState(), error = "This task card is not waiting any more.")
        assertEquals(null, state.withMaintenanceCard("t2").error)
        assertEquals("t2", state.withMaintenanceCard("t2").maintenance?.selectedAssignmentId)
        // Back to the list, it stays: a cancelled card closes by itself and says why.
        assertEquals(state.error, state.withMaintenanceCard(null).error)
    }

    @Test
    fun `a manager skips the overdue month with the card's revision`() = runBlocking {
        val requests = mutableListOf<MobileHttpRequest>()
        val client = MeetingsContractHarness.recordingClient(requests) {
            MobileHttpResponse(200, fixture.getJSONObject("overview").toString())
        }
        val overview = overview()
        val card = overview.dueCards.first()
        client.skipMaintenanceMonth(card.cardId, card.plannedMonth(), overview.cardRevision(card))

        val expected = fixture.getJSONObject("skipMonth")
        val request = requests.single()
        assertEquals("POST", request.method)
        assertEquals("https://example.org/wp-json/clm-mobile/v1${expected.getString("path")}", request.url)
        assertEquals(MeetingsContractHarness.canonical(expected.getJSONObject("body")), String(request.body, Charsets.UTF_8))

        assertTrue(runCatching { client.skipMaintenanceMonth(card.cardId, "2026-13", 1) }.isFailure)
        assertEquals(1, requests.size)
    }

    @Test
    fun `ticks close for the team once the card is completed and for managers once it is recorded`() {
        val task = overview().myAssignments.single()
        assertTrue(task.ticksOpen(isManager = false))
        assertFalse(task.copy(canTickChecklist = false).ticksOpen(isManager = true))
        val completed = task.copy(status = "completed")
        assertFalse(completed.ticksOpen(isManager = false))
        assertTrue(completed.ticksOpen(isManager = true))
        assertFalse(task.copy(status = "recorded").ticksOpen(isManager = true))
        assertFalse(task.copy(status = "cancelled").ticksOpen(isManager = true))
    }

    @Test
    fun `a new site has an empty plan`() {
        val json = JSONObject(fixture.getJSONObject("overview").toString())
        listOf("myAssignments", "dueCards", "managedAssignments", "openRequests", "cards").forEach { json.put(it, JSONArray()) }
        val overview = JsonCodec.maintenanceOverview(json.toString())
        assertTrue(overview.cards.isEmpty())
        assertTrue(overview.dueCards.isEmpty())
    }

    @Test
    fun `an older tick answer does not replace a newer one and closes no dialog`() {
        val shown = MaintenanceUiState(overview = overview(), saving = true, saveError = "Not saved yet.", formSaves = 3)
        val task = overview().myAssignments.single()
        val newer = shown.withAssignment(task.copy(progressTicked = 2, rowVersion = 4))
        assertEquals(2, newer.overview?.myAssignments?.single()?.progressTicked)
        assertEquals(2, newer.overview?.managedAssignments?.single()?.progressTicked)
        assertEquals(newer, newer.withAssignment(task.copy(progressTicked = 1, rowVersion = 3)))
        // A completion that is still being sent keeps its dialog and what was typed in it.
        assertTrue(newer.saving)
        assertEquals("Not saved yet.", newer.saveError)
        assertEquals(3, newer.formSaves)
    }

    @Test
    fun `only a save from a dialog closes the dialog`() {
        val sending = MaintenanceUiState(overview = overview(), saving = true)
        val completed = overview().myAssignments.single().copy(status = "completed", rowVersion = 3)
        val fromDialog = sending.saved(completed, inForm = true)
        assertFalse(fromDialog.saving)
        assertEquals(1, fromDialog.formSaves)
        assertEquals("completed", fromDialog.overview?.myAssignments?.single()?.status)
        assertEquals(0, sending.saved(completed, inForm = false).formSaves)
        assertEquals(overview(), sending.saved(null, inForm = true).overview)
    }

    @Test
    fun `the page is read again only when somebody else was first`() {
        assertTrue(maintenanceChangedMeanwhile(ApiException(409, "clm_month_not_due", "Reload and try again.")))
        assertTrue(maintenanceChangedMeanwhile(ApiException(404, "clm_request_not_found", "Helper request not found.")))
        assertFalse(maintenanceChangedMeanwhile(ApiException(422, "clm_invalid_helper", "Choose an active publisher.")))
        assertFalse(maintenanceChangedMeanwhile(java.io.IOException("offline")))
    }

    @Test
    fun `a refusal is said in the words of WordPress`() {
        val conflicts = fixture.getJSONArray("conflicts")
        (0 until conflicts.length()).map { conflicts.getJSONObject(it) }.forEach {
            val failure = ApiException(it.getInt("status"), "clm_${it.getString("code")}", "Alex Example was first.")
            assertEquals("Alex Example was first.", maintenanceRefusal(failure))
        }
        // Without a reason, or about the connection: the app's own words.
        assertNull(maintenanceRefusal(ApiException(409, "clm_stale_version", NO_SERVER_MESSAGE)))
        assertNull(maintenanceRefusal(ApiException(403, "clm_mobile_scope_forbidden", "Scope.")))
        assertNull(maintenanceRefusal(ApiException(404, "rest_no_route", "No route was found.")))
        assertNull(maintenanceRefusal(ApiException(500, "clm_internal_error", "Oops.")))
        assertNull(maintenanceRefusal(java.io.IOException("offline")))
        // Every failure of Maintenance goes through it.
        val source = Files.readString(
            MeetingsContractHarness.findRepositoryFile("android-app/app/src/main/java/za/org/congregationassistant/ui/AppViewModel.kt"),
        ).substringAfter("// ---- Maintenance task cards").substringBefore("private fun isAnyPdfExportBusy")
        assertEquals(source.split("readable(failure)").size, source.split("maintenanceRefusal(failure) ?: readable(failure)").size)
    }

    @Test
    fun `what somebody else reported is told in one line`() {
        val done = overview().myAssignments.single()
            .copy(completedDate = "2026-12-12", durationMinutes = 30, volunteerCount = 1, repairNotes = "The example hinge needs oil.")
        assertEquals("12 December 2026 · 30 minutes · 1 volunteer · The example hinge needs oil.", done.completionText())
        assertEquals("", done.copy(completedDate = null, durationMinutes = null, volunteerCount = null, repairNotes = "").completionText())
    }

    @Test
    fun `somebody without a task card gets no contacts`() {
        val json = JSONObject(fixture.getJSONObject("overview").toString())
        val contacts = json.getJSONObject("contacts")
        contacts.keys().asSequence().toList().forEach { contacts.put(it, JSONObject.NULL) }
        assertEquals(MaintenanceContacts(), JsonCodec.maintenanceOverview(json.toString()).contacts)
    }

    private fun overview() = JsonCodec.maintenanceOverview(fixture.getJSONObject("overview").toString())
}

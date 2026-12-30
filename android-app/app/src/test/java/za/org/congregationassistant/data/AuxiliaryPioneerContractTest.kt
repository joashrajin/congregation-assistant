package za.org.congregationassistant.data

import java.io.File
import java.io.IOException
import java.nio.file.Files
import java.time.LocalDate
import java.time.ZoneOffset
import kotlinx.coroutines.runBlocking
import org.json.JSONArray
import org.json.JSONObject
import org.junit.Assert.assertEquals
import org.junit.Assert.assertFalse
import org.junit.Assert.assertNotEquals
import org.junit.Assert.assertNull
import org.junit.Assert.assertThrows
import org.junit.Assert.assertTrue
import org.junit.Test
import za.org.congregationassistant.ui.AUXILIARY_CONTINUOUS_PENDING_NOTICE
import za.org.congregationassistant.ui.AUXILIARY_OWN_APPLICATION_MESSAGE
import za.org.congregationassistant.ui.AUXILIARY_PIONEER_APPLICATION_INBOX_KIND
import za.org.congregationassistant.ui.AUXILIARY_PIONEER_SENT_NOTICE
import za.org.congregationassistant.ui.AUXILIARY_PIONEER_UPDATE_MESSAGE
import za.org.congregationassistant.ui.AdminOverviewRead
import za.org.congregationassistant.ui.AdminOverviewUiState
import za.org.congregationassistant.ui.AppSession
import za.org.congregationassistant.ui.AppTab
import za.org.congregationassistant.ui.AppUiState
import za.org.congregationassistant.ui.AuxiliaryApplicationsUiState
import za.org.congregationassistant.ui.AuxiliaryPioneerUiState
import za.org.congregationassistant.ui.MoreEntry
import za.org.congregationassistant.ui.MoreStatus
import za.org.congregationassistant.ui.auxiliaryApplicationsAfterDecision
import za.org.congregationassistant.ui.auxiliaryApplicationsAfterLoad
import za.org.congregationassistant.ui.auxiliaryApplicationsAreStale
import za.org.congregationassistant.ui.auxiliaryDecisionNotice
import za.org.congregationassistant.ui.auxiliaryMonthLabel
import za.org.congregationassistant.ui.auxiliaryPioneerAfterChange
import za.org.congregationassistant.ui.auxiliaryPioneerAfterLoad
import za.org.congregationassistant.ui.auxiliaryPioneerFormIsStale
import za.org.congregationassistant.ui.canDecide
import za.org.congregationassistant.ui.canDecideAuxiliaryPioneer
import za.org.congregationassistant.ui.canSeeRequests
import za.org.congregationassistant.ui.inboxDestinationTab
import za.org.congregationassistant.ui.isAuxiliaryPioneerInboxKind
import za.org.congregationassistant.ui.moreFacts
import za.org.congregationassistant.ui.moreGroups
import za.org.congregationassistant.ui.openRequestsCount
import za.org.congregationassistant.ui.receivesPublisherNotices
import za.org.congregationassistant.ui.requestsShownAfterLoad
import za.org.congregationassistant.ui.screens.AUXILIARY_APPROVER_SECTION
import za.org.congregationassistant.ui.screens.AUXILIARY_APPROVE_LABEL
import za.org.congregationassistant.ui.screens.AUXILIARY_CONTINUOUS_LABEL
import za.org.congregationassistant.ui.screens.AUXILIARY_DECLARATION
import za.org.congregationassistant.ui.screens.AUXILIARY_DECLARATION_REQUIRED
import za.org.congregationassistant.ui.screens.AUXILIARY_DECLINE_LABEL
import za.org.congregationassistant.ui.screens.AUXILIARY_FORM_TITLE
import za.org.congregationassistant.ui.screens.AUXILIARY_SEND_LABEL
import za.org.congregationassistant.ui.screens.AUXILIARY_WITHDRAW_LABEL
import za.org.congregationassistant.ui.screens.AuxiliaryApplicationDraft
import za.org.congregationassistant.ui.screens.auxiliaryApplicationDraft
import za.org.congregationassistant.ui.screens.auxiliaryApplicationsHeading
import za.org.congregationassistant.ui.screens.auxiliaryCanApply
import za.org.congregationassistant.ui.screens.auxiliaryDayLabel
import za.org.congregationassistant.ui.screens.auxiliaryDecisionExplanation
import za.org.congregationassistant.ui.screens.auxiliaryMonthStarted
import za.org.congregationassistant.ui.screens.auxiliaryReasonText
import za.org.congregationassistant.ui.screens.auxiliarySectionShown
import za.org.congregationassistant.ui.screens.auxiliaryStatusLabel
import za.org.congregationassistant.ui.screens.carryTypedGroupReports
import za.org.congregationassistant.ui.screens.fieldServiceAuxiliaryDefault
import za.org.congregationassistant.ui.screens.fieldServiceHasUnsavedReports
import za.org.congregationassistant.ui.screens.inboxCategoryLabel
import za.org.congregationassistant.ui.screens.sameAsLoaded
import za.org.congregationassistant.ui.screens.selfReportAuxiliaryDefault
import za.org.congregationassistant.ui.screens.toEditable
import za.org.congregationassistant.ui.screens.validateReportsForSave
import za.org.congregationassistant.ui.tabsFor
import za.org.congregationassistant.ui.withAuxiliaryApplications

/**
 * Applications for auxiliary pioneer service, against
 * contracts/fixtures/mobile-auxiliary-pioneer-v1.json, the fixture the plugin, the iPhone/iPad
 * web app and WordPress are tested with too: the publisher's form, what the phone sends, what
 * the Coordinator, Secretary or Service Overseer answers in Requests, and what an approved
 * month does to a report form. No scope is added for any of it.
 */
class AuxiliaryPioneerContractTest {
    private val harness = MeetingsContractHarness("contracts/fixtures/mobile-auxiliary-pioneer-v1.json")
    private val fixture = harness.fixture
    private val wording = fixture.getJSONObject("wording")
    private val newId = "123e4567-e89b-42d3-a456-426614174001"

    // ---- The publisher's form ---------------------------------------------------------

    @Test
    fun `the form says who may apply, for which months, and lists his applications`() {
        val form = form("form")

        assertTrue(form.eligible)
        assertNull(form.reason)
        assertEquals(listOf(AuxiliaryPioneerMonth(2027, 1)), form.openMonths)
        assertEquals("Anele Dube", form.applicantName)
        assertEquals(LocalDate.parse(fixture.getString("today")), form.today)
        assertEquals(
            listOf(
                AuxiliaryPioneerApplication(
                    id = "app-declined-nov",
                    year = 2026,
                    month = 11,
                    continuous = false,
                    status = "declined",
                    createdAt = "2026-10-20T07:15:00Z",
                    resolvedAt = "2026-10-22T16:40:00Z",
                ),
            ),
            form.applications,
        )
        assertTrue(auxiliaryCanApply(form))

        // In a month's first week that month is offered too, first.
        assertEquals(listOf(AuxiliaryPioneerMonth(2026, 12), AuxiliaryPioneerMonth(2027, 1)), form("formFirstWeek").openMonths)
        assertEquals(LocalDate.parse(fixture.getString("firstWeekToday")), form("formFirstWeek").today)
    }

    @Test
    fun `every example of the form in the fixture reads`() {
        listOf("form", "formFirstWeek", "applyResponse", "formWaiting", "withdrawResponse", "formApproved", "formDeclined").forEach { name ->
            val json = fixture.getJSONObject(name)
            val form = form(name)
            assertEquals(name, json.getBoolean("eligible"), form.eligible)
            assertEquals(name, json.getJSONArray("applications").length(), form.applications.size)
            assertEquals(name, json.getJSONArray("openMonths").length(), form.openMonths.size)
        }
        val waiting = form("formWaiting").applications.first()
        assertEquals("open", waiting.status)
        assertTrue(waiting.continuous)
        assertNull(waiting.resolvedAt)
        assertFalse(auxiliaryCanApply(form("formWaiting")))
        // A continuous application approved for a month still to come: the record is ticked when
        // that month starts, so until then he is not "already continuous"; no month is offered.
        assertTrue(form("formApproved").eligible)
        assertNull(form("formApproved").reason)
        assertTrue(form("formApproved").openMonths.isEmpty())
        assertFalse(auxiliaryCanApply(form("formApproved")))
        assertEquals("approved", form("formApproved").applications.first().status)
    }

    @Test
    fun `someone who may not apply gets the reason and no month`() {
        val reasons = fixture.getJSONArray("reasons").let { all -> List(all.length()) { all.getString(it) } }
        assertEquals(reasons.toSet(), AUXILIARY_PIONEER_REASONS)
        reasons.forEach { reason ->
            val form = JsonCodec.auxiliaryPioneerForm(fixture.getJSONObject("formNotEligible").getJSONObject(reason).toString())
            assertFalse(form.eligible)
            assertEquals(reason, form.reason)
            assertTrue(form.openMonths.isEmpty())
            assertFalse(auxiliaryCanApply(form))
            assertNotEquals(auxiliaryReasonText("something_new"), auxiliaryReasonText(reason))
            // With nothing to apply for and nothing sent, the Field service page shows no section.
            assertFalse(auxiliarySectionShown(AuxiliaryPioneerUiState(form = form)))
        }
        // The sentences are WordPress's own, as its refusals word them.
        assertEquals(refusalMessage("notEligibleNotBaptized"), auxiliaryReasonText("not_baptized"))
        assertEquals(refusalMessage("notEligibleAlreadyPioneer"), auxiliaryReasonText("already_pioneer"))
        assertEquals(refusalMessage("notEligibleAlreadyContinuous"), auxiliaryReasonText("already_continuous"))
        // A month listed for someone who may not apply is never offered.
        val listed = harness.copy(fixture.getJSONObject("formNotEligible").getJSONObject("not_baptized"))
            .put("openMonths", fixture.getJSONObject("form").getJSONArray("openMonths"))
        assertTrue(JsonCodec.auxiliaryPioneerForm(listed.toString()).openMonths.isEmpty())
        // A reason a newer plugin adds still reads, in plain words.
        val newer = harness.copy(fixture.getJSONObject("formNotEligible").getJSONObject("not_baptized")).put("reason", "something_new")
        assertEquals("something_new", JsonCodec.auxiliaryPioneerForm(newer.toString()).reason)
    }

    @Test
    fun `a status this app does not know leaves that application out, and a broken answer is refused`() {
        val statuses = fixture.getJSONArray("statuses").let { all -> List(all.length()) { all.getString(it) } }
        statuses.forEach { status ->
            assertEquals(wording.getJSONObject("statuses").getString(status), auxiliaryStatusLabel(status))
        }
        val newer = harness.copy(fixture.getJSONObject("formWaiting"))
        newer.getJSONArray("applications").getJSONObject(0).put("status", "on_hold")
        assertEquals(listOf("app-declined-nov"), JsonCodec.auxiliaryPioneerForm(newer.toString()).applications.map { it.id })

        fun changed(change: (JSONObject) -> Unit): String = harness.copy(fixture.getJSONObject("form")).also(change).toString()
        listOf(
            changed { it.put("contractVersion", 2) },
            changed { it.put("eligible", 1) },
            changed { it.remove("openMonths") },
            changed { it.getJSONArray("openMonths").getJSONObject(0).put("month", 13) },
            changed { it.remove("applications") },
            changed { it.put("today", "today") },
            changed { it.getJSONArray("applications").put(it.getJSONArray("applications").getJSONObject(0)) },
        ).forEach { raw ->
            assertThrows(raw.take(80), IllegalArgumentException::class.java) { JsonCodec.auxiliaryPioneerForm(raw) }
        }
    }

    @Test
    fun `the form's wording is the fixture's, word for word`() {
        assertEquals(wording.getString("title"), AUXILIARY_FORM_TITLE)
        assertEquals(wording.getString("continuous"), AUXILIARY_CONTINUOUS_LABEL)
        assertEquals(wording.getString("declaration"), AUXILIARY_DECLARATION)
        assertEquals(wording.getString("send"), AUXILIARY_SEND_LABEL)
        assertEquals(wording.getString("withdraw"), AUXILIARY_WITHDRAW_LABEL)
        assertEquals(wording.getString("approverSection"), AUXILIARY_APPROVER_SECTION)
        assertEquals(wording.getString("approve"), AUXILIARY_APPROVE_LABEL)
        assertEquals(wording.getString("decline"), AUXILIARY_DECLINE_LABEL)
        assertEquals(refusalMessage("declarationRequired"), AUXILIARY_DECLARATION_REQUIRED)
    }

    @Test
    fun `nothing is sent until the declaration is ticked and a month is chosen`() {
        val form = form("formFirstWeek")

        assertEquals(
            AuxiliaryApplicationDraft.Invalid(refusalMessage("declarationRequired")),
            auxiliaryApplicationDraft(form, monthIndex = 0, continuous = false, declared = false),
        )
        assertTrue(auxiliaryApplicationDraft(form, monthIndex = 5, continuous = false, declared = true) is AuxiliaryApplicationDraft.Invalid)
        assertEquals(
            AuxiliaryApplicationDraft.Valid(AuxiliaryPioneerMonth(2027, 1), continuous = true),
            auxiliaryApplicationDraft(form, monthIndex = 1, continuous = true, declared = true),
        )
    }

    // ---- What the phone sends --------------------------------------------------------

    @Test
    fun `the form is read and an application sent with exactly the fixture's four keys`() = runBlocking {
        val requests = mutableListOf<MobileHttpRequest>()
        val client = harness.client(requests) { request ->
            if (request.method == "GET") {
                MobileHttpResponse(200, fixture.getJSONObject("form").toString())
            } else {
                MobileHttpResponse(harness.route("apply").getInt("status"), fixture.getJSONObject("applyResponse").toString())
            }
        }
        val body = fixture.getJSONObject("applyRequest")

        assertEquals(form("form"), client.auxiliaryPioneerForm())
        val sent = client.applyAuxiliaryPioneer(body.getInt("year"), body.getInt("month"), body.getBoolean("continuous"))

        assertEquals("GET", requests[0].method)
        assertEquals(harness.url("form"), requests[0].url)
        assertEquals(0, requests[0].body.size)
        harness.assertWrite(requests[1], "apply", body)
        assertEquals(setOf("year", "month", "continuous", "declared"), JSONObject(String(requests[1].body)).keys().asSequence().toSet())
        assertTrue(JSONObject(String(requests[1].body)).getBoolean("declared"))
        // The answer is the form after the change: the month is taken, the application waits.
        assertTrue(sent.openMonths.isEmpty())
        assertEquals(newId, sent.applications.first().id)
        assertEquals("open", sent.applications.first().status)
    }

    @Test
    fun `an application is withdrawn, approved or declined by its id with no body`() = runBlocking {
        val requests = mutableListOf<MobileHttpRequest>()
        val client = harness.client(requests) { request ->
            MobileHttpResponse(
                200,
                when {
                    request.url.endsWith("/withdraw") -> fixture.getJSONObject("withdrawResponse")
                    request.url.endsWith("/approve") -> fixture.getJSONObject("approveResponse")
                    request.url.endsWith("/decline") -> fixture.getJSONObject("declineResponse")
                    else -> fixture.getJSONObject("applications")
                }.toString(),
            )
        }

        val withdrawn = client.withdrawAuxiliaryPioneer(newId)
        val lists = client.auxiliaryPioneerApplications()
        val approved = client.decideAuxiliaryPioneer(newId, approve = true)
        val declined = client.decideAuxiliaryPioneer(newId, approve = false)

        assertEquals(
            listOf(harness.url("withdraw", newId), harness.url("applications"), harness.url("approve", newId), harness.url("decline", newId)),
            requests.map(MobileHttpRequest::url),
        )
        assertEquals(listOf("POST", "GET", "POST", "POST"), requests.map(MobileHttpRequest::method))
        requests.forEach { assertEquals(it.url, 0, it.body.size) }
        listOf("withdraw", "approve", "decline").forEach { assertEquals(0, harness.route(it).getJSONArray("bodyKeys").length()) }

        assertEquals("withdrawn", withdrawn.applications.first().status)
        assertEquals(listOf(AuxiliaryPioneerMonth(2027, 1)), withdrawn.openMonths)
        assertEquals(2, lists.open.size)
        assertTrue(approved.continuousPending)
        assertNull(approved.continuousSet)
        assertEquals("approved", approved.application?.status)
        assertNull(declined.continuousSet)
        assertEquals("declined", declined.application?.status)
        assertEquals("Themba Service", declined.application?.resolvedByName)
    }

    @Test
    fun `an id that is not one is never put in a path`() {
        val requests = mutableListOf<MobileHttpRequest>()
        val client = harness.client(requests) { MobileHttpResponse(200, "{}") }
        listOf("", "../applications", "a b", "x".repeat(65)).forEach { id ->
            assertThrows(id, IllegalArgumentException::class.java) { runBlocking { client.withdrawAuxiliaryPioneer(id) } }
            assertThrows(id, IllegalArgumentException::class.java) { runBlocking { client.decideAuxiliaryPioneer(id, approve = true) } }
        }
        assertThrows(IllegalArgumentException::class.java) { runBlocking { client.applyAuxiliaryPioneer(2027, 13, continuous = false) } }
        assertTrue(requests.isEmpty())
    }

    @Test
    fun `each refusal reaches the screen with WordPress's own sentence`() {
        val refusals = fixture.getJSONObject("refusals")
        refusals.keys().forEach { name ->
            val refusal = refusals.getJSONObject(name)
            val client = harness.client(mutableListOf()) { MobileHttpResponse(refusal.getInt("status"), refusal.getJSONObject("body").toString()) }

            val error = assertThrows(name, ApiException::class.java) {
                runBlocking { client.applyAuxiliaryPioneer(2027, 1, continuous = false) }
            }

            assertEquals(refusal.getInt("status"), error.status)
            // Every refusal about the application is shown as WordPress words it. One about the
            // phone (no publisher) or an application that is gone keeps the app's general sentence.
            val general = name in setOf("noPerson", "notFound")
            assertEquals(name, !general, refusal.getJSONObject("body").getString("message") == error.userMessage)
            assertTrue(error.userMessage.isNotBlank())
        }
    }

    // ---- The Field service page's section --------------------------------------------

    @Test
    fun `the section shows while there is a month to apply for or an application to show`() {
        assertFalse(auxiliarySectionShown(null))
        assertFalse(auxiliarySectionShown(AuxiliaryPioneerUiState(loading = true)))
        assertTrue(auxiliarySectionShown(AuxiliaryPioneerUiState(form = form("form"))))
        assertTrue(auxiliarySectionShown(AuxiliaryPioneerUiState(form = form("formWaiting"))))
        assertTrue(auxiliarySectionShown(AuxiliaryPioneerUiState(form = form("formApproved"))))
        assertFalse(auxiliarySectionShown(AuxiliaryPioneerUiState(form = form("form"), unavailable = true)))
        // Sent on the congregation's date, shown as a day.
        assertEquals("13 December 2026", auxiliaryDayLabel("2026-12-13T06:31:00Z", ZoneOffset.UTC))
        assertNull(auxiliaryDayLabel("soon", ZoneOffset.UTC))
        assertEquals("January 2027", auxiliaryMonthLabel(1, 2027))
    }

    @Test
    fun `a load hides the section for an older plugin or a refused phone, and keeps it through a lost connection`() {
        val shown = AuxiliaryPioneerUiState(form = form("form"), loading = true)

        val loaded = auxiliaryPioneerAfterLoad(AuxiliaryPioneerUiState(loading = true), Result.success(form("formWaiting")))
        assertEquals(form("formWaiting"), loaded.form)
        assertFalse(loaded.loading || loaded.unavailable)

        val older = auxiliaryPioneerAfterLoad(shown, Result.failure(ApiException(404, "rest_no_route", "No route")))
        assertTrue(older.unavailable)
        assertNull(older.form)
        val noPerson = auxiliaryPioneerAfterLoad(shown, Result.failure(refusal("noPerson")))
        assertTrue(noPerson.unavailable)
        assertNull(noPerson.form)

        val offline = auxiliaryPioneerAfterLoad(shown, Result.failure(IOException("offline")))
        assertEquals(form("form"), offline.form)
        assertFalse(offline.unavailable || offline.loading)
    }

    @Test
    fun `sending closes the form once, and a refusal stays in it with what WordPress said`() {
        val open = AuxiliaryPioneerUiState(form = form("form"), saving = true)

        val sent = auxiliaryPioneerAfterChange(open, Result.success(form("applyResponse")), AUXILIARY_PIONEER_SENT_NOTICE) { "unused" }
        assertEquals(1, sent.sentCount)
        assertEquals(AUXILIARY_PIONEER_SENT_NOTICE, sent.message)
        assertEquals(form("applyResponse"), sent.form)
        assertFalse(sent.saving)

        listOf("exists", "monthClosed", "notEligibleAlreadyPioneer", "withdrawAnswered", "notFound").forEach { name ->
            val refused = auxiliaryPioneerAfterChange(open, Result.failure(refusal(name)), "unused") { (it as ApiException).userMessage }
            assertEquals(0, refused.sentCount)
            if (name != "notFound") assertEquals(refusalMessage(name), refused.saveError)
            assertTrue(refused.saveError?.isNotBlank() == true)
            assertEquals(form("form"), refused.form)
            // What is on screen is out of date: the form is read again.
            assertTrue(name, refusal(name).auxiliaryPioneerFormIsStale())
        }
        assertFalse(refusal("declarationRequired").auxiliaryPioneerFormIsStale())
        assertFalse(IOException("offline").auxiliaryPioneerFormIsStale())
        assertFalse(ApiException(404, "rest_no_route", "No route").auxiliaryPioneerFormIsStale())
    }

    // ---- Who answers: the flags ------------------------------------------------------

    @Test
    fun `GET me and the schedule say whether this administrator phone answers applications`() {
        val approver = JsonCodec.profile(me(fixture.getJSONObject("meApprover")), expectedMode = DeviceMode.ADMIN)
        assertTrue(approver.canDecideAuxiliaryPioneer)
        assertFalse(approver.pioneerHours)
        // Absent, or anything but true, is "no"; a publisher phone never answers them.
        val without = harness.copy(fixture.getJSONObject("meApprover")).also { it.remove("canDecideAuxiliaryPioneer") }
        assertFalse(JsonCodec.profile(me(without), expectedMode = DeviceMode.ADMIN).canDecideAuxiliaryPioneer)
        val publisher = JSONObject(me(fixture.getJSONObject("applicant")))
            .put("participant", JSONObject().put("participantId", "p-anele").put("displayName", "Anele Dube"))
            .put("canDecideAuxiliaryPioneer", true)
        assertFalse(JsonCodec.profile(publisher.toString(), expectedMode = DeviceMode.PARTICIPANT).canDecideAuxiliaryPioneer)

        val base = JSONObject(Files.readString(MeetingsContractHarness.findRepositoryFile("contracts/fixtures/mobile-schedule-v2.json")))
        val plain = JsonCodec.schedule(base.toString())
        assertFalse(plain.canDecideAuxiliaryPioneer)
        assertNull(plain.auxiliaryPioneerOpenCount)
        val flags = fixture.getJSONObject("scheduleApprover")
        val withFlags = JsonCodec.schedule(
            JSONObject(base.toString())
                .put("canDecideAuxiliaryPioneer", flags.getBoolean("canDecideAuxiliaryPioneer"))
                .put("auxiliaryPioneerOpenCount", flags.getInt("auxiliaryPioneerOpenCount"))
                .toString(),
        )
        assertTrue(withFlags.canDecideAuxiliaryPioneer)
        assertEquals(2, withFlags.auxiliaryPioneerOpenCount)
        // A count without the flag, or one that is no count, is dropped; the schedule still loads.
        assertNull(JsonCodec.schedule(JSONObject(base.toString()).put("auxiliaryPioneerOpenCount", 2).toString()).auxiliaryPioneerOpenCount)
        assertNull(
            JsonCodec.schedule(
                JSONObject(base.toString()).put("canDecideAuxiliaryPioneer", true).put("auxiliaryPioneerOpenCount", "2").toString(),
            ).auxiliaryPioneerOpenCount,
        )
    }

    @Test
    fun `Requests shows for an approver even with no notices, and More counts both kinds`() {
        // An account that changes no kind of part, so WordPress sends it no notices.
        val scopes = fixture.getJSONObject("meApprover").getJSONArray("scopes").let { all -> List(all.length()) { all.getString(it) } }
            .filterNot { it.endsWith(":swap") }
        val session = AppSession(deviceId = "admin-1", mode = DeviceMode.ADMIN, scopes = scopes)
        val schedule = Schedule(from = "2026-12-07", to = "2027-01-31", weeks = emptyList(), serviceAssignments = emptyList(), publicTalks = emptyList())
        val nobody = AppUiState(session = session, schedule = schedule)
        // A Secretary or Service Overseer who schedules no part: no notices come with the schedule.
        val approver = AppUiState(
            session = session,
            schedule = schedule.copy(canDecideAuxiliaryPioneer = true, auxiliaryPioneerOpenCount = 2),
        )

        assertFalse(nobody.canSeeRequests())
        assertNull(nobody.openRequestsCount())
        assertTrue(approver.canDecideAuxiliaryPioneer())
        assertFalse(approver.receivesPublisherNotices())
        assertTrue(approver.canSeeRequests())
        assertTrue(AppTab.REQUESTS in approver.tabsFor(scopes))
        assertEquals(2, approver.openRequestsCount())
        val requestsRow = moreGroups(approver.tabsFor(scopes), approver.openRequestsCount(), approver.moreFacts(LocalDate.parse("2030-01-07")))
            .flatMap { it.rows }.single { it.entry == MoreEntry.REQUESTS }
        assertEquals(MoreStatus("2 waiting", waiting = true), requestsRow.status)

        // GET /me alone is enough, before the schedule has loaded.
        val profile = JsonCodec.profile(me(fixture.getJSONObject("meApprover")), expectedMode = DeviceMode.ADMIN)
        assertTrue(AppUiState(session = session, profile = profile).canSeeRequests())
        // A publisher phone never answers applications, whatever an answer says.
        val publisher = AppSession(deviceId = "pub-1", mode = DeviceMode.PARTICIPANT, scopes = listOf("schedule:read", "assignments:self"))
        assertFalse(AppUiState(session = publisher, schedule = approver.schedule).canSeeRequests())
        // Nor an administrator phone without schedule:read, the approver routes' scope.
        assertEquals("schedule:read", fixture.getJSONObject("scopes").getString("approver"))
        assertFalse(AppUiState(session = session.copy(scopes = listOf("field-service:read")), schedule = approver.schedule).canDecideAuxiliaryPioneer())

        // With notices too, the two are added up; the loaded list keeps the count in step.
        val notice = PublisherNotice("n1", "midweek", "meeting:part-1", "2026-12-17", "Sipho Zulu", "Bible reading", "Student", "")
        val both = approver.copy(schedule = approver.schedule?.copy(publisherNotices = listOf(notice)))
        assertTrue(both.receivesPublisherNotices())
        assertEquals(3, both.openRequestsCount())
        val answered = both.withAuxiliaryApplications(
            AuxiliaryApplicationsUiState(applications = JsonCodec.auxiliaryPioneerDecision(fixture.getJSONObject("approveResponse").toString()).applications),
        )
        assertEquals(1, answered.schedule?.auxiliaryPioneerOpenCount)
        assertEquals(2, answered.openRequestsCount())
        // An account that only schedules parts is as before.
        val scheduler = AppUiState(session = session, schedule = schedule.copy(publisherNotices = listOf(notice)))
        assertTrue(scheduler.canSeeRequests())
        assertFalse(scheduler.canDecideAuxiliaryPioneer())
        assertEquals(1, scheduler.openRequestsCount())
    }

    // ---- Requests: the applications --------------------------------------------------

    @Test
    fun `the lists are those waiting, oldest first, and those answered lately`() {
        val lists = JsonCodec.auxiliaryPioneerApplications(fixture.getJSONObject("applications").toString())

        assertEquals(fixture.getJSONObject("limits").getInt("recentDays"), lists.recentDays)
        assertEquals(listOf("app-sipho-jan", newId), lists.open.map(AuxiliaryPioneerRequest::id))
        assertEquals(
            AuxiliaryPioneerRequest(
                id = "app-sipho-jan",
                participantId = "p-sipho",
                displayName = "Sipho Zulu",
                groupName = "Group 1",
                year = 2027,
                month = 1,
                continuous = false,
                createdAt = "2026-12-12T15:20:00Z",
            ),
            lists.open.first(),
        )
        val answered = lists.recent.single()
        assertEquals("declined", answered.status)
        assertEquals("2026-10-22T16:40:00Z", answered.resolvedAt)
        assertEquals("Sam Mokoena", answered.resolvedByName)
        assertEquals("Auxiliary pioneer applications (2)", auxiliaryApplicationsHeading(lists.open.size))
        assertEquals("Auxiliary pioneer applications", auxiliaryApplicationsHeading(null))
        assertTrue(lists.open.none(AuxiliaryPioneerRequest::own))

        // Who answered may be unknown; one answered in a way this app does not know is left out.
        val edge = harness.copy(fixture.getJSONObject("approveResponse"))
        edge.getJSONArray("recent").getJSONObject(0).put("resolvedByName", JSONObject.NULL)
        edge.getJSONArray("recent").getJSONObject(1).put("status", "on_hold")
        val read = JsonCodec.auxiliaryPioneerApplications(edge.toString())
        assertEquals(listOf(newId), read.recent.map(AuxiliaryPioneerRequest::id))
        assertNull(read.recent.single().resolvedByName)

        fun changed(change: (JSONObject) -> Unit): String = harness.copy(fixture.getJSONObject("applications")).also(change).toString()
        listOf(
            changed { it.put("contractVersion", 2) },
            changed { it.remove("open") },
            changed { it.remove("recent") },
            changed { it.put("recentDays", 0) },
            changed { it.getJSONArray("open").getJSONObject(0).put("createdAt", "yesterday") },
            changed { it.getJSONArray("open").getJSONObject(0).put("continuous", "no") },
            changed { it.getJSONArray("open").put(it.getJSONArray("open").getJSONObject(0)) },
        ).forEach { raw ->
            assertThrows(raw.take(80), IllegalArgumentException::class.java) { JsonCodec.auxiliaryPioneerApplications(raw) }
        }
    }

    @Test
    fun `nobody answers their own application - it shows WordPress's sentence instead of the two buttons`() {
        val ownItem = fixture.getJSONObject("applicationsOwnItem")
        assertTrue(ownItem.getBoolean("own"))
        assertEquals(wording.getString("ownApplication"), AUXILIARY_OWN_APPLICATION_MESSAGE)
        assertEquals(refusalMessage("ownApplication"), AUXILIARY_OWN_APPLICATION_MESSAGE)

        val raw = harness.copy(fixture.getJSONObject("applications"))
        raw.put("open", JSONArray().put(raw.getJSONArray("open").getJSONObject(0)).put(ownItem))
        val lists = JsonCodec.auxiliaryPioneerApplications(raw.toString())
        assertEquals(listOf(false, true), lists.open.map(AuxiliaryPioneerRequest::own))
        // It still counts as waiting, in the heading and under More.
        assertEquals("Auxiliary pioneer applications (2)", auxiliaryApplicationsHeading(lists.open.size))

        // Only true counts, and only on one still waiting.
        raw.getJSONArray("open").getJSONObject(1).put("own", "yes")
        assertFalse(JsonCodec.auxiliaryPioneerApplications(raw.toString()).open[1].own)
        val answered = harness.copy(fixture.getJSONObject("approveResponse"))
        answered.getJSONArray("recent").getJSONObject(0).put("own", true)
        answered.getJSONObject("application").put("own", true)
        val decision = JsonCodec.auxiliaryPioneerDecision(answered.toString())
        assertFalse(decision.applications.recent.first().own)
        assertFalse(requireNotNull(decision.application).own)

        // The 403 is shown as WordPress words it, not as "This phone is not allowed ...".
        assertEquals(403, refusal("ownApplication").status)
        assertEquals(AUXILIARY_OWN_APPLICATION_MESSAGE, refusal("ownApplication").userMessage)

        // The card shows the sentence and no button; the question is never asked, nor the answer sent.
        val card = source("ui/screens/AuxiliaryPioneer.kt").substringAfter("private fun OpenAuxiliaryApplicationCard(")
            .substringBefore("private fun AnsweredAuxiliaryApplicationCard(")
        val ownBranch = card.substringAfter("if (application.own) {").substringBefore("FlowRow(")
        assertTrue(ownBranch.contains("AUXILIARY_OWN_APPLICATION_MESSAGE"))
        assertTrue(ownBranch.contains("return@AppCard"))
        assertTrue(source("ui/screens/RequestsScreen.kt").contains("it.id == question.substringAfter(':') && !it.own }"))
        val decide = source("ui/AppViewModel.kt").substringAfter("fun decideAuxiliaryPioneer(").substringBefore("viewModelScope.launch")
        assertTrue(decide.contains("if (asked.own) return"))
    }

    @Test
    fun `an answer says what happened, and when continuous service is ticked on the record`() {
        fun decision(name: String) = JsonCodec.auxiliaryPioneerDecision(fixture.getJSONObject(name).toString())
        val lists = JsonCodec.auxiliaryPioneerApplications(fixture.getJSONObject("applications").toString())
        val anele = lists.open[1]
        val sipho = lists.open[0]
        val saving = AuxiliaryApplicationsUiState(applications = lists, saving = true)

        // Exactly one of the two for a continuous application; neither otherwise.
        assertTrue(decision("approveResponse").continuousPending)
        assertNull(decision("approveResponse").continuousSet)
        assertFalse(fixture.getJSONObject("approveResponse").has("continuousSet"))
        assertEquals(true, decision("approveResponseContinuousSet").continuousSet)
        assertFalse(decision("approveResponseContinuousSet").continuousPending)
        assertEquals(false, decision("approveResponseContinuousNotSet").continuousSet)
        assertFalse(decision("approveResponseContinuousNotSet").continuousPending)
        assertNull(decision("approveResponseOneMonth").continuousSet)
        assertFalse(decision("approveResponseOneMonth").continuousPending)
        assertFalse(fixture.getJSONObject("approveResponseOneMonth").has("continuousSet"))
        assertNull(decision("declineResponse").continuousSet)
        assertFalse(decision("declineResponse").continuousPending)
        // Only true counts, and what is on the record now wins over "later".
        val odd = harness.copy(fixture.getJSONObject("approveResponse")).put("continuousPending", "yes")
        assertFalse(JsonCodec.auxiliaryPioneerDecision(odd.toString()).continuousPending)
        val both = harness.copy(fixture.getJSONObject("approveResponse")).put("continuousSet", true)
        assertFalse(JsonCodec.auxiliaryPioneerDecision(both.toString()).continuousPending)

        // January approved in December: nothing is ticked now, and the notice says when it will be.
        assertEquals(wording.getString("continuousPending"), AUXILIARY_CONTINUOUS_PENDING_NOTICE)
        val approved = auxiliaryApplicationsAfterDecision(saving, anele, approved = true, Result.success(decision("approveResponse"))) { "unused" }
        assertEquals(
            "Approved: Anele Dube, January 2027. “Continuous auxiliary pioneer” will be ticked on Anele Dube’s record when January 2027 starts.",
            approved.message,
        )
        assertFalse(requireNotNull(approved.message).contains("now ticked"))
        assertEquals(listOf("app-sipho-jan"), approved.applications?.open?.map(AuxiliaryPioneerRequest::id))
        assertEquals(newId, approved.applications?.recent?.first()?.id)
        assertFalse(approved.saving)

        // The month applied for is the current one: ticked at once.
        val set = auxiliaryApplicationsAfterDecision(saving, anele, approved = true, Result.success(decision("approveResponseContinuousSet"))) { "unused" }
        assertEquals("Approved: Anele Dube, December 2026. Continuous auxiliary pioneer is now ticked on the record.", set.message)

        val notSet = auxiliaryApplicationsAfterDecision(saving, anele, approved = true, Result.success(decision("approveResponseContinuousNotSet"))) { "unused" }
        assertEquals(
            "Approved: Anele Dube, December 2026. Continuous auxiliary pioneer could not be ticked on the record. Set it in WordPress.",
            notSet.message,
        )
        val oneMonth = auxiliaryApplicationsAfterDecision(saving, sipho, approved = true, Result.success(decision("approveResponseOneMonth"))) { "unused" }
        assertEquals("Approved: Sipho Zulu, January 2027.", oneMonth.message)
        assertTrue(oneMonth.applications?.open?.isEmpty() == true)
        val declined = auxiliaryApplicationsAfterDecision(saving, anele, approved = false, Result.success(decision("declineResponse"))) { "unused" }
        assertEquals("Not approved: Anele Dube, January 2027.", declined.message)
        assertEquals("Not approved: Anele Dube, January 2027.", auxiliaryDecisionNotice(anele, approved = false, continuousSet = null))

        // The question before answering names the person and the month, and what approving does.
        // It never promises a tick now for a month that has not started.
        val today = LocalDate.parse(fixture.getString("today"))
        assertFalse(auxiliaryMonthStarted(anele, today))
        assertTrue(auxiliaryMonthStarted(anele, LocalDate.parse("2027-01-01")))
        assertTrue(auxiliaryMonthStarted(anele.copy(year = 2026, month = 12), today))
        val later = auxiliaryDecisionExplanation(anele, approve = true, monthStarted = false)
        assertTrue(later.startsWith("Anele Dube, January 2027."))
        assertTrue(later.contains("“Continuous auxiliary pioneer” will be ticked on their record when January 2027 starts."))
        assertFalse(later.contains("is ticked"))
        val now = auxiliaryDecisionExplanation(anele, approve = true, monthStarted = true)
        assertTrue(now.contains("Continuous auxiliary pioneer is ticked on their record."))
        assertFalse(auxiliaryDecisionExplanation(sipho, approve = true, monthStarted = false).contains("Continuous"))
        assertTrue(auxiliaryDecisionExplanation(anele, approve = false, monthStarted = false).contains("not approved"))
        assertTrue(source("ui/screens/RequestsScreen.kt").contains("today = today,"))
    }

    @Test
    fun `an application that can no longer be approved says why, and stays to be answered Not approved`() {
        val lists = JsonCodec.auxiliaryPioneerApplications(fixture.getJSONObject("applications").toString())
        val saving = AuxiliaryApplicationsUiState(applications = lists, saving = true)

        listOf("approveNotActive", "approveNotBaptized", "approveAlreadyPioneer", "monthPassed").forEach { name ->
            assertEquals(name, 409, refusal(name).status)
            assertTrue(name, refusalMessage(name).startsWith("This application cannot be approved: "))
            // WordPress's sentence for the approver, never the applicant's or "The schedule changed".
            assertEquals(name, refusalMessage(name), refusal(name).userMessage)
            val refused = auxiliaryApplicationsAfterDecision(saving, lists.open[0], approved = true, Result.failure(refusal(name))) {
                (it as ApiException).userMessage
            }
            assertEquals(name, refusalMessage(name), refused.error)
            // The lists are read again, and the sentence stays above them with the application still waiting.
            val reread = auxiliaryApplicationsAfterLoad(refused.copy(loading = true), Result.success(lists), keepError = true) { "unused" }
            assertEquals(name, refusalMessage(name), reread.error)
            assertEquals(name, lists.open, reread.applications?.open)
        }
        // The publisher's side: the fourth application for one month.
        assertEquals(3, fixture.getJSONObject("limits").getInt("maxPerMonth"))
        assertEquals(refusalMessage("tooMany"), refusal("tooMany").userMessage)
        assertTrue(refusal("tooMany").auxiliaryPioneerFormIsStale())
    }

    @Test
    fun `a refused answer shows WordPress's sentence, and the list is read again`() {
        val lists = JsonCodec.auxiliaryPioneerApplications(fixture.getJSONObject("applications").toString())
        val saving = AuxiliaryApplicationsUiState(applications = lists, saving = true)

        listOf("notOpen", "changed", "notFound", "forbidden").forEach { name ->
            val refused = auxiliaryApplicationsAfterDecision(saving, lists.open[0], approved = true, Result.failure(refusal(name))) {
                (it as ApiException).userMessage
            }
            if (name != "notFound") assertEquals(refusalMessage(name), refused.error)
            assertTrue(refused.error?.isNotBlank() == true)
            assertNull(refused.message)
            assertFalse(refused.saving)
            assertTrue(name, refusal(name).auxiliaryApplicationsAreStale())
        }
        assertFalse(IOException("offline").auxiliaryApplicationsAreStale())

        // The read that follows a refused answer keeps what WordPress said about it: without
        // this the card just left the list, as if the approval had gone through.
        val refused = auxiliaryApplicationsAfterDecision(saving, lists.open[0], approved = true, Result.failure(refusal("notOpen"))) {
            (it as ApiException).userMessage
        }
        val current = JsonCodec.auxiliaryPioneerApplications(fixture.getJSONObject("declineResponse").toString())
        val reread = auxiliaryApplicationsAfterLoad(refused.copy(loading = true), Result.success(current), keepError = true) { "unused" }
        assertEquals(refusalMessage("notOpen"), reread.error)
        assertEquals(current, reread.applications)
        assertFalse(reread.loading)
        // Any other read says only what it found itself.
        assertNull(auxiliaryApplicationsAfterLoad(refused.copy(loading = true), Result.success(current)) { "unused" }.error)
        val viewModel = source("ui/AppViewModel.kt")
        val decide = viewModel.substringAfter("fun decideAuxiliaryPioneer(").substringBefore("private fun loadSelfReports()")
        assertTrue(decide.contains("if (result.exceptionOrNull().auxiliaryApplicationsAreStale()) loadAuxiliaryApplications(keepError = true)"))
        val load = viewModel.substringAfter("private fun loadAuxiliaryApplications(keepError: Boolean) {").substringBefore("fun decideAuxiliaryPioneer(")
        assertTrue(load.contains("shown.copy(loading = true, error = shown.error.takeIf { keepError })"))
        assertTrue(load.contains("auxiliaryApplicationsAfterLoad(current, result, keepError = keepError, describe = ::readable)"))
        assertTrue(viewModel.contains("fun refreshAuxiliaryApplications() = loadAuxiliaryApplications(keepError = false)"))

        // Reading the list: an older plugin is said calmly; a refusal empties what was shown.
        val loading = AuxiliaryApplicationsUiState(applications = lists, loading = true)
        val older = auxiliaryApplicationsAfterLoad(loading, Result.failure(ApiException(404, "rest_no_route", "No route"))) { "unused" }
        assertTrue(older.needsUpdate)
        assertNull(older.error)
        assertNull(older.applications)
        assertEquals(
            AUXILIARY_PIONEER_UPDATE_MESSAGE,
            auxiliaryApplicationsAfterDecision(saving, lists.open[0], approved = true, Result.failure(ApiException(404, "rest_no_route", "No route"))) { "unused" }.error,
        )
        val forbidden = auxiliaryApplicationsAfterLoad(loading, Result.failure(refusal("forbidden"))) { (it as ApiException).userMessage }
        assertNull(forbidden.applications)
        assertEquals(refusalMessage("forbidden"), forbidden.error)
        val offline = auxiliaryApplicationsAfterLoad(loading, Result.failure(IOException("offline"))) { "Could not reach the congregation server." }
        assertEquals(lists, offline.applications)
        assertEquals("Could not reach the congregation server.", offline.error)
        val loaded = auxiliaryApplicationsAfterLoad(AuxiliaryApplicationsUiState(loading = true), Result.success(lists)) { "unused" }
        assertEquals(lists, loaded.applications)
        assertFalse(loaded.loading || loaded.needsUpdate)
    }

    // ---- What an approved month does to the report forms -----------------------------

    @Test
    fun `an approved month starts My report with Auxiliary pioneer ticked, and sends nothing by itself`() {
        val reports = JSONObject(Files.readString(MeetingsContractHarness.findRepositoryFile("contracts/fixtures/mobile-self-reports-v1.json")))
            .getJSONObject("overview")
        val approvedMonth = fixture.getJSONObject("reportsMonth")
        assertTrue(approvedMonth.getBoolean("auxiliaryApproved"))
        // The fixture's month, on a publisher who is no pioneer.
        val overview = JSONObject(reports.toString())
        overview.getJSONArray("people").getJSONObject(1).put("reports", JSONArray().put(approvedMonth))
        val person = JsonCodec.selfReportOverview(overview.toString()).people[1]
        val month = person.months.single()

        assertEquals("none", person.pioneerStatus)
        assertFalse(person.isContinuousAuxiliary)
        assertTrue(month.auxiliaryApproved)
        assertNull(month.report)
        assertTrue(selfReportAuxiliaryDefault(person, month))
        // Without the key (every other month, and an older plugin) nothing is ticked.
        val plain = JsonCodec.selfReportOverview(reports.toString())
        assertTrue(plain.people.flatMap { it.months }.none { it.auxiliaryApproved })
        assertFalse(selfReportAuxiliaryDefault(person, month.copy(auxiliaryApproved = false)))
        // As a continuous auxiliary pioneer's form already did.
        assertTrue(selfReportAuxiliaryDefault(person.copy(isContinuousAuxiliary = true), month.copy(auxiliaryApproved = false)))
        // A pioneer reports no auxiliary month; a report already sent says what it says.
        assertFalse(selfReportAuxiliaryDefault(person.copy(pioneerStatus = "regular"), month))
        val sent = SelfReport(sharedInMinistry = true, bibleStudies = 0, auxiliaryPioneer = false, hours = null, remarks = null, sentBy = "you", locked = false)
        assertFalse(selfReportAuxiliaryDefault(person, month.copy(report = sent)))
        // Anything but true is "no", and never fails the page.
        val odd = JSONObject(overview.toString())
        odd.getJSONArray("people").getJSONObject(1).getJSONArray("reports").getJSONObject(0).put("auxiliaryApproved", "yes")
        assertFalse(JsonCodec.selfReportOverview(odd.toString()).people[1].months.single().auxiliaryApproved)
    }

    @Test
    fun `the staff list ticks Auxiliary pioneer for an approved month with no saved report, and saves nothing by it`() {
        val row = fixture.getJSONObject("fieldServiceRow")
        val month = JsonCodec.fieldServiceMonth(
            JSONObject()
                .put("month", row.getInt("month"))
                .put("year", row.getInt("year"))
                .put("groups", JSONArray().put(JSONObject().put("id", row.getInt("groupId")).put("label", "Group 2")))
                .put("reports", JSONArray().put(row))
                .toString(),
        )
        val report = month.reports.single()

        assertTrue(report.auxiliaryApproved)
        assertNull(report.id)
        // What WordPress saved stays what it says: no report, so no auxiliary month recorded.
        assertFalse(report.pioneerAux)
        assertTrue(fieldServiceAuxiliaryDefault(report))
        assertTrue(report.toEditable().pioneerAux)
        // The tick alone is no change: nothing is sent until something is typed.
        assertEquals("No changes to save.", listOf(report.toEditable()).validateReportsForSave().error)
        val typed = listOf(report.toEditable().copy(hours = "30")).validateReportsForSave()
        assertNull(typed.error)
        assertTrue(typed.inputs.single().pioneerAux)
        // Unticked and left empty, it is still nothing to save ...
        val unticked = report.toEditable().copy(pioneerAux = false)
        assertEquals("No changes to save.", listOf(unticked).validateReportsForSave().error)
        // ... so it is not unsaved work either: the page has nothing it could save.
        assertTrue(unticked.sameAsLoaded())
        assertFalse(fieldServiceHasUnsavedReports(listOf(report), listOf(unticked)))
        assertFalse(fieldServiceHasUnsavedReports(listOf(report), listOf(report.toEditable())))
        // A group leader's reload does not carry it as something typed.
        assertEquals(listOf(report.toEditable()), carryTypedGroupReports(listOf(unticked), listOf(report), groupLeaderAccess = true))
        // Anything typed on the row is unsaved work, ticked or not.
        assertTrue(fieldServiceHasUnsavedReports(listOf(report), listOf(unticked.copy(hours = "3"))))
        assertTrue(fieldServiceHasUnsavedReports(listOf(report), listOf(report.toEditable().copy(ministry = true))))
        assertEquals(
            listOf(unticked.copy(ministry = true)),
            carryTypedGroupReports(listOf(unticked.copy(ministry = true)), listOf(report), groupLeaderAccess = true),
        )
        // Unticking a saved report's tick is a change to save, as it always was.
        val saved = report.copy(id = "r-1", pioneerAux = true, ministry = true)
        assertFalse(saved.toEditable().copy(pioneerAux = false).sameAsLoaded())
        assertTrue(fieldServiceHasUnsavedReports(listOf(saved), listOf(saved.toEditable().copy(pioneerAux = false))))
        // Rows that are not the month's are never "nothing to save".
        assertTrue(fieldServiceHasUnsavedReports(listOf(report), emptyList()))

        // A saved report says what it says; a pioneer has no auxiliary month; no key, no tick.
        assertFalse(fieldServiceAuxiliaryDefault(report.copy(id = "r-1")))
        assertTrue(fieldServiceAuxiliaryDefault(report.copy(id = "r-1", pioneerAux = true)))
        assertFalse(fieldServiceAuxiliaryDefault(report.copy(pioneerStatus = "regular")))
        assertFalse(fieldServiceAuxiliaryDefault(report.copy(auxiliaryApproved = false)))
        val without = JSONObject(row.toString()).also { it.remove("auxiliaryApproved") }
        val plain = JsonCodec.fieldServiceMonth(
            JSONObject()
                .put("month", row.getInt("month"))
                .put("year", row.getInt("year"))
                .put("reports", JSONArray().put(without))
                .toString(),
        )
        assertFalse(plain.reports.single().auxiliaryApproved)
        assertFalse(plain.reports.single().toEditable().pioneerAux)
    }

    // ---- The inbox -------------------------------------------------------------------

    @Test
    fun `the three alerts read, are named, and open where their answer is`() {
        val inbox = fixture.getJSONObject("inbox")
        val feed = JsonCodec.inboxFeed(
            JSONObject()
                .put("items", JSONArray().put(inbox.getJSONObject("waiting")).put(inbox.getJSONObject("approved")).put(inbox.getJSONObject("declined")))
                .put("unreadCount", 3)
                .put("version", "0123456789abcdef")
                .toString(),
        )

        assertEquals(3, feed.items.size)
        feed.items.forEach { item ->
            assertEquals("Auxiliary pioneer", inboxCategoryLabel(item.category))
            assertEquals("field_service", item.targetTab)
            assertEquals(1, item.month)
            assertEquals(2027, item.year)
            assertTrue(isAuxiliaryPioneerInboxKind(item.kind))
        }
        assertEquals(AUXILIARY_PIONEER_APPLICATION_INBOX_KIND, feed.items[0].kind)
        assertFalse(isAuxiliaryPioneerInboxKind("field_service_report_due"))
        assertFalse(isAuxiliaryPioneerInboxKind(null))

        val approverTabs = listOf(AppTab.ASSIGNMENTS, AppTab.SCHEDULE, AppTab.FIELD_SERVICE, AppTab.REQUESTS, AppTab.SETTINGS)
        val publisherTabs = listOf(AppTab.ASSIGNMENTS, AppTab.SCHEDULE, AppTab.FIELD_SERVICE, AppTab.SETTINGS)
        // "An application is waiting" opens Requests where the phone answers them ...
        assertEquals(AppTab.REQUESTS, inboxDestinationTab("field_service", approverTabs, AppTab.ASSIGNMENTS, feed.items[0].kind))
        // ... and Field service on an approver's publisher phone, which cannot.
        assertEquals(AppTab.FIELD_SERVICE, inboxDestinationTab("field_service", publisherTabs, AppTab.ASSIGNMENTS, feed.items[0].kind))
        // The applicant's answer opens Field service, where the application shows its status.
        assertEquals(AppTab.FIELD_SERVICE, inboxDestinationTab("field_service", approverTabs, AppTab.ASSIGNMENTS, feed.items[1].kind))
        assertEquals(AppTab.FIELD_SERVICE, inboxDestinationTab("field_service", publisherTabs, AppTab.ASSIGNMENTS, feed.items[2].kind))
        // Other alerts are as before.
        assertEquals(AppTab.FIELD_SERVICE, inboxDestinationTab("field_service", approverTabs, AppTab.ASSIGNMENTS))
    }

    // ---- Where it lives --------------------------------------------------------------

    @Test
    fun `no scope was added, and the screens are wired where the contract puts them`() {
        val scopes = fixture.getJSONObject("scopes")
        assertEquals("assignments:self", scopes.getString("publisher"))
        assertEquals("schedule:read", scopes.getString("approver"))
        assertTrue(scopes.getString("publisher") in JsonCodec.KNOWN_SERVER_SCOPES)
        assertTrue(scopes.getString("approver") in JsonCodec.KNOWN_SERVER_SCOPES)
        assertTrue(JsonCodec.KNOWN_SERVER_SCOPES.none { "pioneer" in it || "auxiliary" in it || "hours" in it })

        val viewModel = source("ui/AppViewModel.kt")
        // Requests reads the applications before the notices, which an approver may not have.
        val refresh = viewModel.substringAfter("fun refreshRequests() {").substringBefore("viewModelScope.launch")
        assertTrue(refresh.indexOf("refreshAuxiliaryApplications()") in 0 until refresh.indexOf("if (!state.showsPublisherNotices()) return"))
        assertTrue(refresh.indexOf("if (!state.showsPublisherNotices()) return") < refresh.indexOf("requestsOrder.begin("))
        // The applications are never kept with the saved copy.
        assertFalse(source("data/OfflineSnapshotStore.kt").contains("auxiliary", ignoreCase = true))
        val app = source("CongregationAssistantApp.kt")
        assertTrue(app.contains("openRequests = state.openRequestsCount(),"))
        assertTrue(app.contains("showNotices = state.showsPublisherNotices(),"))
        assertTrue(app.contains(".takeIf { state.canDecideAuxiliaryPioneer() },"))
    }

    @Test
    fun `a full load keeps an approver who schedules no part on Requests, and reads the applications again`() {
        val scopes = fixture.getJSONObject("meApprover").getJSONArray("scopes").let { all -> List(all.length()) { all.getString(it) } }
        val schedule = Schedule(from = "2026-12-07", to = "2027-01-31", weeks = emptyList(), serviceAssignments = emptyList(), publicTalks = emptyList())
            .copy(canDecideAuxiliaryPioneer = true)
        assertNull(schedule.publisherNotices)
        val profile = JsonCodec.profile(me(fixture.getJSONObject("meApprover")), expectedMode = DeviceMode.ADMIN)

        // The Secretary or Service Overseer: no notices, only the applications.
        val unread = AdminOverviewUiState()
        assertTrue(requestsShownAfterLoad(administrator = true, scopes = scopes, schedule = schedule, profile = null, overview = unread))
        // GET /me says so too, when the schedule could not be read this time.
        assertTrue(
            requestsShownAfterLoad(
                administrator = true,
                scopes = scopes,
                schedule = schedule.copy(canDecideAuxiliaryPioneer = false),
                profile = profile,
                overview = unread,
            ),
        )
        // Exactly AppUiState.canSeeRequests(), which More and the tab bar use.
        val session = AppSession(deviceId = "dev-admin", mode = DeviceMode.ADMIN, scopes = scopes)
        val noFlag = schedule.copy(canDecideAuxiliaryPioneer = false)
        val answered = AdminOverviewUiState(numbers = AdminOverview(), read = AdminOverviewRead.ANSWERED)
        val overviews = listOf(
            unread,
            answered,
            AdminOverviewUiState(read = AdminOverviewRead.FAILED),
            // Read before, and not this time.
            answered.copy(read = AdminOverviewRead.FAILED),
            AdminOverviewUiState(read = AdminOverviewRead.OLDER_PLUGIN),
        )
        listOf(schedule, noFlag, schedule.copy(publisherNotices = emptyList()), noFlag.copy(publisherNotices = emptyList())).forEach { loaded ->
            listOf(profile, null).forEach { me ->
                overviews.forEach { overview ->
                    assertEquals(
                        AppUiState(session = session, schedule = loaded, profile = me, adminOverview = overview).canSeeRequests(),
                        requestsShownAfterLoad(administrator = true, scopes = scopes, schedule = loaded, profile = me, overview = overview),
                    )
                }
            }
        }
        // The notices WordPress could not read this time do not take a scheduler off Requests either.
        assertTrue(requestsShownAfterLoad(administrator = true, scopes = scopes, schedule = noFlag, profile = null, overview = answered))
        assertFalse(requestsShownAfterLoad(administrator = true, scopes = scopes, schedule = noFlag, profile = null, overview = unread))
        assertFalse(requestsShownAfterLoad(administrator = false, scopes = scopes, schedule = schedule, profile = profile, overview = answered))
        assertFalse(
            requestsShownAfterLoad(administrator = true, scopes = listOf("field-service:read"), schedule = schedule, profile = profile, overview = answered),
        )
        // A scheduler's notices show Requests as before.
        assertTrue(
            requestsShownAfterLoad(
                administrator = true,
                scopes = scopes,
                schedule = noFlag.copy(publisherNotices = emptyList()),
                profile = null,
                overview = unread,
            ),
        )

        val adminLoad = source("ui/AppViewModel.kt").substringAfter("private suspend fun loadConnectedDataNow(")
            .substringBefore("private suspend fun loadParticipantData(")
        val tabs = adminLoad.substringAfter("val available = availableTabs(").substringBefore("val nextProfile =")
        assertTrue(tabs.contains("canSeeRequests = requestsShownAfterLoad("))
        assertTrue(tabs.contains("overview = state.adminOverview,"))
        assertFalse(tabs.contains("canSeeRequests = current.mode == DeviceMode.ADMIN && scheduleAfterLoad?.publisherNotices != null"))
        assertTrue(adminLoad.contains("if (state.tab == AppTab.REQUESTS) refreshAuxiliaryApplications()"))
    }

    // ---- Helpers ---------------------------------------------------------------------

    private fun form(name: String): AuxiliaryPioneerForm = JsonCodec.auxiliaryPioneerForm(fixture.getJSONObject(name).toString())

    /** A /me example from the fixture, with the expiry times every real answer carries. */
    private fun me(json: JSONObject): String =
        JSONObject(json.toString())
            .put("accessExpiresAt", "2030-01-01 00:15:00")
            .put("refreshExpiresAt", "2030-01-31 00:00:00")
            .toString()

    private fun refusalMessage(name: String): String =
        fixture.getJSONObject("refusals").getJSONObject(name).getJSONObject("body").getString("message")

    private fun refusal(name: String): ApiException {
        val json = fixture.getJSONObject("refusals").getJSONObject(name)
        return ApiException(json.getInt("status"), json.getJSONObject("body").getString("code"), json.getJSONObject("body").getString("message"))
    }

    @Test
    fun `an answer is never dropped by a reload - the question's button waits on the same answer as the decision`() {
        val lists = JsonCodec.auxiliaryPioneerApplications(fixture.getJSONObject("applications").toString())
        assertTrue(AuxiliaryApplicationsUiState(applications = lists).canDecide)
        assertFalse(AuxiliaryApplicationsUiState(applications = lists, loading = true).canDecide)
        assertFalse(AuxiliaryApplicationsUiState(applications = lists, saving = true).canDecide)

        // The view model refuses an answer on exactly that answer and no other...
        val decide = source("ui/AppViewModel.kt").substringAfter("fun decideAuxiliaryPioneer(").substringBefore("viewModelScope.launch")
        assertTrue(decide.contains("if (!shown.canDecide) return"))
        assertFalse(decide.contains("shown.loading"))
        assertFalse(decide.contains("shown.saving"))

        // ...and Approve / Not approved is disabled on it, busy, so the question stays open instead of closing unsent.
        val asked = source("ui/screens/RequestsScreen.kt").substringAfter("AuxiliaryDecisionDialog(").substringBefore("onDismiss = { asking = null },")
        assertTrue(asked.contains("canDecide = applications?.canDecide == true,"))
        val question = source("ui/screens/AuxiliaryPioneer.kt").substringAfter("internal fun AuxiliaryDecisionDialog(")
        assertTrue(question.contains("onClick = onConfirm,\n                enabled = canDecide,"))
        assertTrue(
            question.contains("if (canDecide) Text(if (approve) AUXILIARY_APPROVE_LABEL else AUXILIARY_DECLINE_LABEL) else ButtonProgressIndicator()"),
        )
        // Cancel always works.
        assertTrue(question.contains("dismissButton = { TextButton(onClick = onDismiss) { Text(\"Cancel\") } },"))
    }

    private fun source(path: String): String =
        File(System.getProperty("user.dir"), "src/main/java/za/org/congregationassistant/$path").readText()
}

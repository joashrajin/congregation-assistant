package za.org.congregationassistant.ui.screens

import java.io.File
import java.io.IOException
import org.junit.Assert.assertEquals
import org.junit.Assert.assertFalse
import org.junit.Assert.assertTrue
import org.junit.Test
import za.org.congregationassistant.data.ApiException
import za.org.congregationassistant.data.FieldServiceMonth
import za.org.congregationassistant.data.FieldServiceReport
import za.org.congregationassistant.data.JsonCodec
import za.org.congregationassistant.data.TerritoryGroup
import za.org.congregationassistant.ui.AppUiState
import za.org.congregationassistant.ui.BulkRemindEnd
import za.org.congregationassistant.ui.BulkRemindTotals
import za.org.congregationassistant.ui.FIELD_SERVICE_REMIND_BATCH_LIMIT
import za.org.congregationassistant.ui.FieldServiceDraftState
import za.org.congregationassistant.ui.applyFieldServiceDrafts
import za.org.congregationassistant.ui.bulkRemindEnd
import za.org.congregationassistant.ui.chunkFieldServiceRemindIds
import za.org.congregationassistant.ui.fieldServiceBulkRemindNotice
import za.org.congregationassistant.ui.formatNoAppReminderList
import za.org.congregationassistant.ui.reportNotRemindedNotice
import za.org.congregationassistant.ui.withFieldServiceLoaded
import za.org.congregationassistant.ui.withoutOldReminders

class FieldServiceRemindTest {
    private fun sampleMonth(ownParticipantId: String? = "leader-1") = FieldServiceMonth(
        month = 7,
        year = 2030,
        reports = emptyList(),
        groups = listOf(TerritoryGroup(7, "North")),
        ownParticipantId = ownParticipantId,
        ownGroupId = 7,
        groupLeaderAccess = true,
    )

    private fun sampleReport(
        participantId: String = "pub-1",
        id: String? = null,
        participantActive: Boolean = true,
        canEdit: Boolean = true,
        canRemind: Boolean = true,
        remindStatus: String? = null,
    ) = FieldServiceReport(
        id = id,
        participantId = participantId,
        groupId = 7,
        displayName = "Sipho Dlamini",
        month = 7,
        year = 2030,
        ministry = id != null,
        bibleStudies = 0,
        hours = null,
        pioneerAux = false,
        remarks = null,
        participantActive = participantActive,
        canEdit = canEdit,
        canRemind = canRemind,
        remindStatus = remindStatus,
    )

    @Test
    fun `fieldServiceRowRemindStatus derives ready, reminded, no_app, and null from server state`() {
        val month = sampleMonth(ownParticipantId = "leader-1")

        assertEquals(
            FieldServiceRemindStatus.READY,
            fieldServiceRowRemindStatus(month, sampleReport(canRemind = true, remindStatus = "ready"), canWrite = true),
        )
        assertEquals(
            FieldServiceRemindStatus.REMINDED,
            fieldServiceRowRemindStatus(month, sampleReport(canRemind = false, remindStatus = "reminded"), canWrite = true),
        )
        assertEquals(
            FieldServiceRemindStatus.NO_APP,
            fieldServiceRowRemindStatus(month, sampleReport(canRemind = false, remindStatus = "no_app"), canWrite = true),
        )
        assertEquals(
            FieldServiceRemindStatus.REMINDED,
            fieldServiceRowRemindStatus(month, sampleReport(canRemind = true, remindStatus = "ready"), canWrite = true, remindedInSession = true),
        )
        assertEquals(
            null,
            fieldServiceRowRemindStatus(month, sampleReport(participantId = "leader-1", canRemind = false, remindStatus = "no_app"), canWrite = true),
        )
        assertEquals(
            null,
            fieldServiceRowRemindStatus(month, sampleReport(id = "r-1", canRemind = false, remindStatus = "no_app"), canWrite = true),
        )
        assertEquals(
            null,
            fieldServiceRowRemindStatus(month, sampleReport(canRemind = false, remindStatus = null), canWrite = true),
        )
        assertEquals(
            null,
            fieldServiceRowRemindStatus(month, sampleReport(participantActive = false, canRemind = true, remindStatus = "ready"), canWrite = true),
        )
        assertEquals(
            null,
            fieldServiceRowRemindStatus(month, sampleReport(canEdit = false, canRemind = true, remindStatus = "ready"), canWrite = true),
        )
        assertEquals(
            null,
            fieldServiceRowRemindStatus(month, sampleReport(canRemind = true, remindStatus = "ready"), canWrite = false),
        )
    }

    @Test
    fun `fieldServiceRemindKey scopes reminder state by period and participant`() {
        assertEquals("2030-7:pub-1", fieldServiceRemindKey(2030, 7, "pub-1"))
    }

    @Test
    fun `a publisher can be reminded again once the last reminder is a day old`() {
        val day = 24 * 60 * 60 * 1000L
        val state = AppUiState(fieldServiceRemindedAt = mapOf("2030-7:early" to 1_000L, "2030-7:late" to 5_000L))

        assertEquals(state, state.withoutOldReminders(now = 1_000L + day - 1))
        assertEquals(setOf("2030-7:late"), state.withoutOldReminders(now = 1_000L + day).fieldServiceRemindedAt.keys)
        assertEquals(emptySet<String>(), state.withoutOldReminders(now = 5_000L + day).fieldServiceRemindedAt.keys)
        // The phone's clock was set back.
        assertEquals(setOf("2030-7:early"), state.withoutOldReminders(now = 2_000L).fieldServiceRemindedAt.keys)
    }

    @Test
    fun `JsonCodec parses fieldServiceRemindResult counts`() {
        val result = JsonCodec.fieldServiceRemindResult(
            """{"sent":1,"skipped":2,"rateLimited":3}""",
        )

        assertEquals(1, result.sent)
        assertEquals(2, result.skipped)
        assertEquals(3, result.rateLimited)
        assertEquals(emptyMap<String, String>(), result.statuses)
    }

    @Test
    fun `a reminder nobody will see is never called sent`() {
        val result = JsonCodec.fieldServiceRemindResult(
            """{"sent":0,"skipped":1,"rateLimited":0,"results":[{"participantId":"pub-1","status":"no_app"}]}""",
        )

        assertEquals(
            "Sipho Dlamini does not use the app, so no reminder was sent.",
            reportNotRemindedNotice(result.statuses["pub-1"], "Sipho Dlamini"),
        )
        assertEquals("Sipho Dlamini's report is already in.", reportNotRemindedNotice("already_reported", "Sipho Dlamini"))
        listOf("inactive", "self", "something_new", null).forEach { status ->
            assertEquals("No reminder was sent to Sipho Dlamini.", reportNotRemindedNotice(status, "Sipho Dlamini"))
        }
    }

    @Test
    fun `chunkFieldServiceRemindIds splits large congregations into batches of 250`() {
        val ids = (1..260).map { "pub-$it" }
        val chunks = chunkFieldServiceRemindIds(ids)

        assertEquals(250, FIELD_SERVICE_REMIND_BATCH_LIMIT)
        assertEquals(2, chunks.size)
        assertEquals(250, chunks[0].size)
        assertEquals(10, chunks[1].size)
        assertEquals("pub-1", chunks[0].first())
        assertEquals("pub-250", chunks[0].last())
        assertEquals("pub-251", chunks[1].first())
        assertEquals("pub-260", chunks[1].last())
    }

    @Test
    fun `fieldServiceBulkRemindNotice formats mixed server results matching web clients`() {
        assertEquals(
            "Reminder sent to 1 publisher, 1 already reminded in the last 24 hours, 1 already reported, 1 without the app.",
            fieldServiceBulkRemindNotice(sent = 1, rateLimited = 1, alreadyReported = 1, noApp = 1),
        )
        assertEquals(
            "Reminders sent to 3 publishers.",
            fieldServiceBulkRemindNotice(sent = 3, rateLimited = 0, alreadyReported = 0, noApp = 0),
        )
        assertEquals(
            "2 already reminded in the last 24 hours.",
            fieldServiceBulkRemindNotice(sent = 0, rateLimited = 2, alreadyReported = 0, noApp = 0),
        )
        assertEquals(
            "No reminders were sent.",
            fieldServiceBulkRemindNotice(sent = 0, rateLimited = 0, alreadyReported = 0, noApp = 0),
        )
    }

    @Test
    fun `formatNoAppReminderList is the overseer's own list, with the words of the other clients`() {
        assertEquals(
            "No report yet for July 2030, and no app: ask them yourself.\n- Martha Lindqvist\n- Peter Ndlovu",
            formatNoAppReminderList(listOf("Martha Lindqvist", "Peter Ndlovu"), "July 2030"),
        )
    }

    @Test
    fun `a report typed or just saved here is neither reminded of nor on the no-app list`() {
        val ready = listOf("ready-1", "ready-typed", "ready-saved", "ready-sent")
            .map { sampleReport(participantId = it, remindStatus = "ready") }
        val noApp = listOf("no-app-1", "no-app-typed")
            .map { sampleReport(participantId = it, canRemind = false, remindStatus = "no_app") }
        val reports = ready + noApp
        val month = sampleMonth().copy(reports = reports)
        val rows = reports.map { it.toEditable() }.map { row ->
            if (row.report.participantId.endsWith("-typed")) row.copy(bibleStudies = "2") else row
        }.associateBy { it.report.participantId }

        fun ids(status: FieldServiceRemindStatus, typed: Map<String, EditableReport>, saved: Set<String>) =
            fieldServiceReportsWithRemindStatus(
                status = status,
                month = month,
                reports = reports,
                canWrite = true,
                remindedKeys = setOf("2030-7:ready-sent"),
                rows = typed,
                savedRows = saved,
            ).map { it.participantId }

        assertEquals(listOf("ready-1"), ids(FieldServiceRemindStatus.READY, rows, setOf("ready-saved")))
        assertEquals(listOf("no-app-1"), ids(FieldServiceRemindStatus.NO_APP, rows, setOf("ready-saved")))
        // Taken back, they are missing again.
        assertEquals(
            listOf("ready-1", "ready-typed", "ready-saved"),
            ids(FieldServiceRemindStatus.READY, reports.associate { it.participantId to it.toEditable() }, emptySet()),
        )
    }

    private val refused: (Throwable) -> String = { "Refused." }

    @Test
    fun `a report that came in meanwhile always has the month read again, also after a failure`() {
        assertEquals(
            BulkRemindEnd("Reminder sent to 1 publisher, 1 already reported.", error = false, reload = true),
            bulkRemindEnd(BulkRemindTotals(sent = 1, alreadyReported = 1), failure = null, readable = refused),
        )
        assertEquals(
            BulkRemindEnd("1 already reported. Refused.", error = true, reload = true),
            bulkRemindEnd(BulkRemindTotals(alreadyReported = 1), IOException("offline"), refused),
        )
        assertEquals(
            BulkRemindEnd("Reminders sent to 2 publishers.", error = false, reload = false),
            bulkRemindEnd(BulkRemindTotals(sent = 2), failure = null, readable = refused),
        )
        // Whatever is typed: nothing may hold the read back, or Save could replace that report.
        val source = File("src/main/java/za/org/congregationassistant/ui/AppViewModel.kt").readText()
            .substringAfter("fun remindFieldServicePublishers(").substringBefore("private fun AppUiState.withFieldServiceRemindStatus(")
        assertTrue(source.contains("if (end.reload) refreshGroupFieldService()"))
        assertFalse(source.contains("fieldServiceUnsaved"))
    }

    @Test
    fun `the month read again shows the report that came in and keeps what is typed for another`() {
        val typedOver = sampleReport(participantId = "pub-a", remindStatus = "ready")
        val cameIn = sampleReport(participantId = "pub-b", remindStatus = "ready")
        val before = sampleMonth().copy(reports = listOf(typedOver, cameIn))
        val drafts = FieldServiceDraftState().withDraft(before, typedOver.toEditable().copy(bibleStudies = "3"))
        val after = before.copy(reports = listOf(typedOver, cameIn.copy(id = "r-b", ministry = true, canEdit = false)))

        val state = AppUiState(fieldService = before, fieldServiceUnsaved = true)
            .withFieldServiceLoaded(after, picked = null, drafts = drafts)
        assertEquals("r-b", state.fieldService?.reports?.last()?.id)
        assertTrue(state.fieldServiceUnsaved)
        val kept = drafts.prunedFor(after)
        assertEquals("3", applyFieldServiceDrafts(after, kept.drafts, kept.period).first().bibleStudies)
    }

    @Test
    fun `somebody deleted or moved stops the reminders, which the page says as it reads the month again`() {
        listOf(404 to "clm_participant_not_found", 403 to "clm_group_forbidden").forEach { (status, code) ->
            val failure = ApiException(status, code, "Refused.")
            assertEquals(
                BulkRemindEnd("The list has changed, so no reminder was sent. Check it and try again.", error = true, reload = true),
                bulkRemindEnd(BulkRemindTotals(), failure, refused),
            )
            assertEquals(
                BulkRemindEnd(
                    "Reminders sent to 250 publishers. The list has changed, so the others were not reminded. Check it and try again.",
                    error = true,
                    reload = true,
                ),
                bulkRemindEnd(BulkRemindTotals(sent = 250), failure, refused),
            )
        }
    }

    @Test
    fun `nobody reminded is said only when WordPress itself refused it`() {
        fun textFor(failure: Throwable) = bulkRemindEnd(BulkRemindTotals(), failure, refused).text

        assertEquals("No reminder was sent. Refused.", textFor(ApiException(409, "clm_report_month_closed", "Refused.")))
        assertEquals("No reminder was sent. Refused.", textFor(ApiException(500, "clm_internal_error", "Refused.")))
        assertEquals("Refused.", textFor(ApiException(504, "http_504", "Refused.")))
        assertEquals("Refused.", textFor(IOException("offline")))
    }

    @Test
    fun `an answer that comes after another month was picked names its own month and reads nothing again`() {
        assertEquals(
            BulkRemindEnd("July 2030: 1 already reported.", error = false, reload = false),
            bulkRemindEnd(BulkRemindTotals(alreadyReported = 1), null, refused, askedMonth = "July 2030"),
        )
        assertEquals(
            BulkRemindEnd("July 2030: No reminder was sent. Refused.", error = true, reload = false),
            bulkRemindEnd(BulkRemindTotals(), ApiException(404, "clm_participant_not_found", "Refused."), refused, askedMonth = "July 2030"),
        )
    }
}

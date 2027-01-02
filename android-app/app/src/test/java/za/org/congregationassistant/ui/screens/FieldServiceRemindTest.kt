package za.org.congregationassistant.ui.screens

import org.junit.Assert.assertEquals
import org.junit.Assert.assertFalse
import org.junit.Assert.assertTrue
import org.junit.Test
import za.org.congregationassistant.data.FieldServiceMonth
import za.org.congregationassistant.data.FieldServiceReport
import za.org.congregationassistant.data.JsonCodec
import za.org.congregationassistant.data.TerritoryGroup
import za.org.congregationassistant.ui.AppUiState
import za.org.congregationassistant.ui.FIELD_SERVICE_REMIND_BATCH_LIMIT
import za.org.congregationassistant.ui.chunkFieldServiceRemindIds
import za.org.congregationassistant.ui.fieldServiceBulkRemindNotice
import za.org.congregationassistant.ui.formatNoAppReminderList
import za.org.congregationassistant.ui.reportNotRemindedNotice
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
    fun `formatNoAppReminderList includes only display names and generic month reminder text`() {
        val text = formatNoAppReminderList(
            names = listOf("Martha Lindqvist", "Peter Ndlovu"),
            periodLabel = "July 2030",
        )

        assertTrue(text.contains("Field-service report reminder (July 2030):"))
        assertTrue(text.contains("Please remember to send your field-service report for July 2030."))
        assertTrue(text.contains("- Martha Lindqvist"))
        assertTrue(text.contains("- Peter Ndlovu"))
        assertFalse(text.contains("@"))
    }
}

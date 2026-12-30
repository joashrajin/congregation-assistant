package za.org.congregationassistant.data

import org.json.JSONArray
import org.json.JSONObject
import org.junit.Assert.assertEquals
import org.junit.Assert.assertFalse
import org.junit.Assert.assertNull
import org.junit.Assert.assertThrows
import org.junit.Assert.assertTrue
import org.junit.Test

class ScheduleRevisionJsonTest {
    @Test
    fun `history keeps the server's version metadata and current state`() {
        val history = JsonCodec.scheduleRevisionHistory(
            historyJson(
                revision("rev-new", "before_reassign", restorable = true),
                revision("rev-old", "before_assign", restorable = false),
            ).put("readOnly", false).toString(),
        )

        assertEquals(TOKEN_A, history.stateToken)
        assertEquals(listOf("rev-new", "rev-old"), history.revisions.map { it.id })
        assertEquals("before_reassign", history.revisions[0].action)
        assertEquals("Josh Example", history.revisions[0].actorName)
        assertEquals("2026-10-08 16:30:00", history.revisions[0].createdAt)
        assertEquals(3, history.revisions[0].assignmentCount)
        assertTrue(history.revisions[0].restorable)
        assertFalse(history.revisions[1].restorable)
        assertFalse(history.readOnly)
    }

    @Test
    fun `an archived month is read only`() {
        val history = JsonCodec.scheduleRevisionHistory(
            historyJson(revision("rev-1", "before_create", restorable = true))
                .put("archived", true)
                .toString(),
        )

        assertTrue(history.readOnly)
    }

    @Test
    fun `history rejects unsafe ids, times, tokens, and oversized lists`() {
        listOf(
            historyJson(revision("../etc", "before_assign", restorable = true)),
            historyJson(revision("rev-1", "before_assign", restorable = true).put("createdAt", "8 Oct")),
            historyJson(revision("rev-1", "Before Assign", restorable = true)),
            historyJson(revision("rev-1", "before_assign", restorable = true)).put("stateToken", "not-a-token"),
            historyJson(
                *Array(31) { index -> revision("rev-$index", "before_assign", restorable = true) },
            ),
        ).forEach { json ->
            assertThrows(Exception::class.java) {
                JsonCodec.scheduleRevisionHistory(json.toString())
            }
        }
    }

    @Test
    fun `a midweek swap yields its undo receipt`() {
        val receipt = JsonCodec.meetingSwapUndo(
            JSONObject()
                .put("assignment", JSONObject.NULL)
                .put(
                    "undo",
                    JSONObject()
                        .put("weekId", "week-july")
                        .put("revisionId", "rev-1")
                        .put("stateToken", TOKEN_A),
                )
                .toString(),
        )

        assertEquals(
            ScheduleUndoReceipt(ScheduleHistoryKind.MEETING_WEEK, "week-july", "rev-1", TOKEN_A),
            receipt,
        )
    }

    @Test
    fun `no-op, older-plugin, and malformed swaps offer no undo`() {
        assertNull(
            JsonCodec.meetingSwapUndo(
                JSONObject().put(
                    "undo",
                    JSONObject().put("weekId", "week-july").put("revisionId", JSONObject.NULL).put("stateToken", TOKEN_A),
                ).toString(),
            ),
        )
        assertNull(JsonCodec.meetingSwapUndo(JSONObject().put("assignment", JSONObject.NULL).toString()))
        assertNull(JsonCodec.meetingSwapUndo("not json"))
        assertNull(
            JsonCodec.meetingSwapUndo(
                JSONObject().put(
                    "undo",
                    JSONObject().put("weekId", "week/../x").put("revisionId", "rev-1").put("stateToken", TOKEN_A),
                ).toString(),
            ),
        )
    }

    @Test
    fun `service and support swaps reuse the receipt WordPress already returns`() {
        assertEquals(
            ScheduleUndoReceipt(ScheduleHistoryKind.SERVICE_MONTH, null, "svc-1", TOKEN_A),
            JsonCodec.serviceSwapUndo(
                JSONObject()
                    .put("success", true)
                    .put("assignment", JSONObject.NULL)
                    .put("revisionId", "svc-1")
                    .put("stateToken", TOKEN_A)
                    .toString(),
            ),
        )
        assertEquals(
            ScheduleUndoReceipt(ScheduleHistoryKind.SUPPORT_MONTH, null, "sup-1", TOKEN_B),
            JsonCodec.supportSwapUndo(
                JSONObject()
                    .put(
                        "assignment",
                        JSONObject()
                            .put("success", true)
                            .put("revisionId", "sup-1")
                            .put("stateToken", TOKEN_B),
                    )
                    .toString(),
            ),
        )
        assertNull(
            JsonCodec.serviceSwapUndo(
                JSONObject().put("revisionId", JSONObject.NULL).put("stateToken", TOKEN_A).toString(),
            ),
        )
    }

    @Test
    fun `a restore can itself be undone through its checkpoint`() {
        val raw = JSONObject()
            .put("restored", 2)
            .put("revisionId", "rev-1")
            .put("checkpointRevisionId", "rev-2")
            .put("stateToken", TOKEN_B)
            .toString()

        assertEquals(
            ScheduleUndoReceipt(ScheduleHistoryKind.MEETING_WEEK, "week-july", "rev-2", TOKEN_B),
            JsonCodec.restoredRevisionUndo(raw, ScheduleHistoryKind.MEETING_WEEK, "week-july"),
        )
        // Restoring a version identical to the live schedule saves no checkpoint.
        assertNull(
            JsonCodec.restoredRevisionUndo(
                JSONObject(raw).put("checkpointRevisionId", JSONObject.NULL).toString(),
                ScheduleHistoryKind.MEETING_WEEK,
                "week-july",
            ),
        )
    }

    private fun historyJson(vararg revisions: JSONObject): JSONObject = JSONObject()
        .put("weekId", "week-july")
        .put("assignmentCount", 2)
        .put("stateToken", TOKEN_A)
        .put("revisions", JSONArray(revisions.toList()))

    private fun revision(id: String, action: String, restorable: Boolean): JSONObject = JSONObject()
        .put("id", id)
        .put("action", action)
        .put("assignmentCount", 3)
        .put("actorName", "Josh Example")
        .put("createdAt", "2026-10-08 16:30:00")
        .put("restorable", restorable)
        .put("restoredFromRevisionId", JSONObject.NULL)

    private companion object {
        val TOKEN_A = "a".repeat(64)
        val TOKEN_B = "b".repeat(64)
    }
}

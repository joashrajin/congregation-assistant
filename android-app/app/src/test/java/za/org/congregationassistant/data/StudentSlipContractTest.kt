package za.org.congregationassistant.data

import java.net.URI
import java.nio.file.Files
import kotlinx.coroutines.runBlocking
import org.junit.Assert.assertArrayEquals
import org.junit.Assert.assertEquals
import org.junit.Assert.assertFalse
import org.junit.Assert.assertNull
import org.junit.Assert.assertTrue
import org.junit.Test
import za.org.congregationassistant.ui.studentSlipRefusal

class StudentSlipContractTest {
    @Test
    fun `a slip is staged for sharing under the name the plugin gives it, and no other`() {
        val pdf = "%PDF-1.7\nsingle slip\n%%EOF".toByteArray(Charsets.UTF_8)
        val cache = Files.createTempDirectory("slips").toFile()
        try {
            listOf(
                studentSlipFileName(2030, 7, 4, "main") to "S-89_2030_07_part_4.pdf",
                studentSlipFileName(2030, 7, 4, "aux_2") to "S-89_2030_07_part_4_aux_2.pdf",
                studentSlipFileName(2030, 7, 0, "main") to "S-89_2030_07_part.pdf",
            ).forEach { (made, expected) ->
                assertEquals(expected, made)
                assertEquals(expected, SharedReportFiles.stage(cache, StudentSlipPdf(made, pdf)).name)
            }
            // A newer plugin adds the day; without a number and in an auxiliary classroom too.
            listOf("S-89_2030_07_04_part_4.pdf", "S-89_2030_07_04_part.pdf", "S-89_2030_07_04_part_4_aux_2.pdf").forEach { named ->
                val name = reportFileNameFromDisposition("""attachment; filename="$named"""", studentSlipFileName(2030, 7, 4, "main"))
                assertEquals(named, name)
                assertEquals(named, SharedReportFiles.stage(cache, StudentSlipPdf(name, pdf)).name)
            }
            listOf("../S-89_2030_07_part_4.pdf", "S-89_2030_07_part_4_aux_3.pdf", "S-89_2030_07_4_part_4.pdf", "S-89_2030_07_04_04_part_4.pdf", "S-89.pdf").forEach {
                assertFalse(it, isReportFileName(it))
            }
        } finally {
            cache.deleteRecursively()
        }
    }

    @Test
    fun `schedule parser reads studentSlips when present and defaults to empty when absent`() {
        val raw = """
            {
              "from": "2030-07-01",
              "to": "2030-07-31",
              "weeks": [
                {
                  "id": "week-1",
                  "weekDate": "JULY 4",
                  "meetingDate": "2030-07-04",
                  "sundayDate": "2030-07-07",
                  "rowVersion": "v1",
                  "month": 7,
                  "year": 2030,
                  "parts": [],
                  "studentSlips": [
                    {
                      "weekId": "week-1",
                      "partId": "conv",
                      "classroom": "aux_1",
                      "classroomLabel": "Auxiliary classroom 1",
                      "partNumber": 4,
                      "title": "Starting a Conversation",
                      "studentName": "Sis Amy Student",
                      "assistantName": "Sis Beth Helper",
                      "month": 7,
                      "year": 2030,
                      "message": "OUR CHRISTIAN LIFE AND MINISTRY MEETING ASSIGNMENT (S-89)\nName: Sis Amy Student"
                    }
                  ]
                },
                {
                  "id": "week-2",
                  "weekDate": "JULY 11",
                  "meetingDate": "2030-07-11",
                  "sundayDate": "2030-07-14",
                  "rowVersion": "v2",
                  "month": 7,
                  "year": 2030,
                  "parts": []
                }
              ]
            }
        """.trimIndent()

        val schedule = JsonCodec.schedule(raw)
        assertEquals(2, schedule.weeks.size)

        val slips = schedule.weeks[0].studentSlips
        assertEquals(1, slips.size)
        assertEquals("week-1", slips[0].weekId)
        assertEquals("conv", slips[0].partId)
        assertEquals("aux_1", slips[0].classroom)
        assertEquals("Auxiliary classroom 1", slips[0].classroomLabel)
        assertEquals(4, slips[0].partNumber)
        assertEquals("Starting a Conversation", slips[0].title)
        assertEquals("Sis Amy Student", slips[0].studentName)
        assertEquals("Sis Beth Helper", slips[0].assistantName)
        assertEquals(7, slips[0].month)
        assertEquals(2030, slips[0].year)
        assertTrue(slips[0].message.contains("Sis Amy Student"))

        assertTrue(schedule.weeks[1].studentSlips.isEmpty())
    }

    @Test
    fun `a slip keeps the fingerprint WordPress gave it, and counts without one`() {
        val print = "0123456789abcdef".repeat(4)
        fun slip(partId: String, fingerprint: String) = """{"weekId": "week-1", "partId": "$partId", "classroom": "main",
            "month": 7, "year": 2030, "message": "Slip"$fingerprint}"""
        val slips = JsonCodec.schedule(
            """{"from": "2030-07-01", "to": "2030-07-31", "weeks": [{"id": "week-1", "weekDate": "JULY 4", "meetingDate": "2030-07-04",
            "sundayDate": "2030-07-07", "rowVersion": "v1", "month": 7, "year": 2030, "parts": [], "studentSlips": [
            ${slip("whole", """, "fingerprint": "$print"""")}, ${slip("short", """, "fingerprint": "a1"""")}, ${slip("older", "")},
            ${slip("null", """, "fingerprint": null""")}, ${slip("number", """, "fingerprint": 12""")},
            ${slip("empty", """, "fingerprint": """"")}, ${slip("capitals", """, "fingerprint": "ABCDEF"""")},
            ${slip("long", """, "fingerprint": "${print}0"""")}]}]}""",
        ).weeks.single().studentSlips

        assertEquals(
            mapOf(
                "whole" to print, "short" to "a1", "older" to null, "null" to null,
                "number" to null, "empty" to null, "capitals" to null, "long" to null,
            ),
            slips.associate { it.partId to it.fingerprint },
        )
    }

    @Test
    fun `a slip whose part has changed is refused in WordPress's words, and its fingerprint is sent along`() = runBlocking {
        val requests = mutableListOf<MobileHttpRequest>()
        val words = "This part has changed. Refresh the schedule and try again."
        val client = MobileApiClient(
            sessionStore = FakeSessionStore(adminSession),
            keyManager = FakeSigningKey,
            transport = { error("JSON transport must not receive a student slip PDF") },
            binaryTransport = { request ->
                requests += request
                MobileBinaryHttpResponse(
                    status = 409,
                    body = """{"code":"clm_slip_changed","message":"$words","data":{"status":409}}""".toByteArray(),
                    contentType = "application/json; charset=UTF-8",
                )
            },
        )

        val refusal = runCatching {
            client.scheduleSlipPdf(7, 2030, "week-1", "conv", "main", partNumber = 4, fingerprint = "a1b2")
        }.exceptionOrNull()

        assertEquals("fingerprint=a1b2", URI(requests.single().url).rawQuery.split("&").single { it.startsWith("fingerprint") })
        assertEquals(words, studentSlipRefusal(checkNotNull(refusal)))
        // Any other failure, and a 409 that is not from WordPress, keeps the app's own words.
        assertNull(studentSlipRefusal(ApiException(403, "clm_forbidden", "No.")))
        assertNull(studentSlipRefusal(ApiException(409, "local_binary_request_failed", "Request failed")))
        assertNull(studentSlipRefusal(java.io.IOException("reset")))
    }

    private val adminSession = MobileSession(
        server = "https://example.org/wp-json/clm-mobile/v1",
        deviceId = "device-1",
        mode = DeviceMode.ADMIN,
        scopes = listOf("schedule:read", "schedule:swap"),
        accessToken = "access-token",
        accessExpiresAt = "2030-01-01 00:15:00",
        refreshToken = "refresh-token",
        refreshExpiresAt = "2030-02-01 00:00:00",
    )

    @Test
    fun `scheduleSlipPdf requests signed slip-pdf route with query parameters and validates pdf bytes`() = runBlocking {
        val requests = mutableListOf<MobileHttpRequest>()
        val pdfBytes = "%PDF-1.7\nsingle slip\n%%EOF".toByteArray(Charsets.UTF_8)
        val client = MobileApiClient(
            sessionStore = FakeSessionStore(adminSession),
            keyManager = FakeSigningKey,
            transport = { error("JSON transport must not receive a student slip PDF") },
            binaryTransport = { request ->
                requests += request
                MobileBinaryHttpResponse(
                    status = 200,
                    body = pdfBytes,
                    contentType = "application/pdf",
                    contentDisposition = """attachment; filename="S-89_2030_07_04_part_4_aux_1.pdf"""",
                )
            },
        )

        val result = client.scheduleSlipPdf(
            month = 7,
            year = 2030,
            weekId = "week-1",
            partId = "conv",
            classroom = "aux_1",
            partNumber = 4,
        )

        assertEquals(1, requests.size)
        val uri = URI(requests.single().url)
        assertEquals("/wp-json/clm-mobile/v1/schedule/slip-pdf", uri.path)
        val params = uri.rawQuery.split("&").associate { pair ->
            val parts = pair.split("=", limit = 2)
            parts[0] to parts.getOrElse(1) { "" }
        }
        assertEquals(
            mapOf(
                "month" to "7",
                "year" to "2030",
                "weekId" to "week-1",
                "partId" to "conv",
                "classroom" to "aux_1",
            ),
            params,
        )
        // The plugin's name for it, with the day the app does not know.
        assertEquals("S-89_2030_07_04_part_4_aux_1.pdf", result.fileName)
        assertArrayEquals(pdfBytes, result.bytes)
    }

    private class FakeSessionStore(private var session: MobileSession?) : MobileSessionStore {
        private var ownerEpoch: Long = if (session == null) 0L else 1L
        private var recoveryReason: MobileRecoveryReason? = null

        override fun save(session: MobileSession) {
            ownerEpoch += 1L
            this.session = session
            recoveryReason = null
        }

        override fun load(): MobileSession? = session

        override fun loadWithOwnership(): MobileSessionOwnership? =
            session?.let { MobileSessionOwnership(it, ownerEpoch) }

        override fun replaceIfOwned(
            ownership: MobileSessionOwnership,
            session: MobileSession,
        ): Boolean {
            if (ownership.epoch != ownerEpoch || ownership.session != this.session) return false
            this.session = session
            return true
        }

        override fun clear(deleteKey: Boolean) {
            ownerEpoch += 1L
            session = null
        }

        override fun clearIfOwned(
            ownership: MobileSessionOwnership,
            deleteKey: Boolean,
        ): OwnedSessionClearResult {
            if (ownership.epoch != ownerEpoch || session == null) {
                return OwnedSessionClearResult(ownershipMatched = false)
            }
            clear(deleteKey)
            return OwnedSessionClearResult(ownershipMatched = true)
        }

        override fun recoveryRequiredReason(): MobileRecoveryReason? = recoveryReason

        override fun markRecoveryRequired(reason: MobileRecoveryReason): Boolean {
            recoveryReason = reason
            return true
        }

        override fun clearRecoveryRequired(reason: MobileRecoveryReason): Boolean {
            if (recoveryReason != reason) return false
            recoveryReason = null
            return true
        }

        override fun markRefreshStarted(
            ownership: MobileSessionOwnership,
        ): Boolean = ownership.epoch == ownerEpoch && ownership.session == session

        override fun cancelRefresh(
            ownership: MobileSessionOwnership,
        ): Boolean = ownership.epoch == ownerEpoch && session != null
    }

    private object FakeSigningKey : MobileSigningKey {
        override fun publicKeyBase64(mode: DeviceMode): String = "unused"

        override fun sign(bytes: ByteArray, mode: DeviceMode): ByteArray =
            ByteArray(64) { bytes.size.toByte() }

        override fun reset() = Unit
    }
}

package za.org.congregationassistant.data

import org.junit.Assert.assertEquals
import org.junit.Assert.assertFalse
import org.junit.Assert.assertTrue
import org.junit.Assert.fail
import org.junit.Test

class CredentialSecurityTest {
    @Test
    fun `credential keys remain available to opted in background reminders`() {
        assertFalse(BackgroundCredentialKeyPolicy.USER_AUTHENTICATION_REQUIRED)
        assertFalse(
            BackgroundCredentialKeyPolicy.PARTICIPANT_REQUIRES_CURRENTLY_UNLOCKED_DEVICE,
        )
        assertTrue(
            BackgroundCredentialKeyPolicy.ADMIN_REQUIRES_CURRENTLY_UNLOCKED_DEVICE,
        )
    }

    @Test
    fun `android fifteen requires a creation marker before background key use`() {
        assertEquals(
            BackgroundCredentialAccessState.COMPATIBLE,
            BackgroundCredentialKeyPolicy.accessState(
                sdkInt = 34,
                aliasExists = true,
                marker = null,
                mode = DeviceMode.PARTICIPANT,
            ),
        )
        assertEquals(
            BackgroundCredentialAccessState.REPAIR_REQUIRED,
            BackgroundCredentialKeyPolicy.accessState(
                sdkInt = 35,
                aliasExists = true,
                marker = null,
                mode = DeviceMode.PARTICIPANT,
            ),
        )
        assertEquals(
            BackgroundCredentialAccessState.REPAIR_REQUIRED,
            BackgroundCredentialKeyPolicy.accessState(
                sdkInt = 35,
                aliasExists = true,
                marker = "unexpected-policy",
                mode = DeviceMode.PARTICIPANT,
            ),
        )
        assertEquals(
            BackgroundCredentialAccessState.COMPATIBLE,
            BackgroundCredentialKeyPolicy.accessState(
                sdkInt = 35,
                aliasExists = true,
                marker = "background-compatible-v1",
                mode = DeviceMode.PARTICIPANT,
            ),
        )
    }

    @Test
    fun `administrator keys use unlocked only markers on fifteen and biometric markers below`() {
        assertEquals(
            BackgroundCredentialAccessState.REPAIR_REQUIRED,
            BackgroundCredentialKeyPolicy.accessState(
                sdkInt = 28,
                aliasExists = true,
                marker = BackgroundCredentialKeyPolicy.ADMIN_LEGACY_COMPATIBLE_MARKER,
                mode = DeviceMode.ADMIN,
            ),
        )
        assertEquals(
            BackgroundCredentialAccessState.COMPATIBLE,
            BackgroundCredentialKeyPolicy.accessState(
                sdkInt = 29,
                aliasExists = true,
                marker = BackgroundCredentialKeyPolicy.ADMIN_LEGACY_COMPATIBLE_MARKER,
                mode = DeviceMode.ADMIN,
            ),
        )
        assertEquals(
            BackgroundCredentialAccessState.REPAIR_REQUIRED,
            BackgroundCredentialKeyPolicy.accessState(
                sdkInt = 34,
                aliasExists = true,
                marker = BackgroundCredentialKeyPolicy.ADMIN_COMPATIBLE_MARKER,
                mode = DeviceMode.ADMIN,
            ),
        )
        assertEquals(
            BackgroundCredentialAccessState.REPAIR_REQUIRED,
            BackgroundCredentialKeyPolicy.accessState(
                sdkInt = 35,
                aliasExists = true,
                marker = BackgroundCredentialKeyPolicy.ADMIN_LEGACY_COMPATIBLE_MARKER,
                mode = DeviceMode.ADMIN,
            ),
        )
        assertEquals(
            BackgroundCredentialAccessState.REPAIR_REQUIRED,
            BackgroundCredentialKeyPolicy.accessState(
                sdkInt = 35,
                aliasExists = true,
                marker = BackgroundCredentialKeyPolicy.PARTICIPANT_COMPATIBLE_MARKER,
                mode = DeviceMode.ADMIN,
            ),
        )
        assertEquals(
            BackgroundCredentialAccessState.COMPATIBLE,
            BackgroundCredentialKeyPolicy.accessState(
                sdkInt = 35,
                aliasExists = true,
                marker = BackgroundCredentialKeyPolicy.ADMIN_COMPATIBLE_MARKER,
                mode = DeviceMode.ADMIN,
            ),
        )
    }

    @Test
    fun `legacy participant key remains usable in foreground but admin stays strict`() {
        assertTrue(
            BackgroundCredentialKeyPolicy.foregroundKeyUseAllowed(
                mode = DeviceMode.PARTICIPANT,
                aliasExists = true,
                backgroundAccessState = BackgroundCredentialAccessState.REPAIR_REQUIRED,
            ),
        )
        assertFalse(
            BackgroundCredentialKeyPolicy.foregroundKeyUseAllowed(
                mode = DeviceMode.ADMIN,
                aliasExists = true,
                backgroundAccessState = BackgroundCredentialAccessState.REPAIR_REQUIRED,
            ),
        )
        assertFalse(
            BackgroundCredentialKeyPolicy.foregroundKeyUseAllowed(
                mode = DeviceMode.PARTICIPANT,
                aliasExists = false,
                backgroundAccessState = BackgroundCredentialAccessState.COMPATIBLE,
            ),
        )
    }

    @Test
    fun `a missing credential alias always blocks background use`() {
        assertEquals(
            BackgroundCredentialAccessState.REPAIR_REQUIRED,
            BackgroundCredentialKeyPolicy.accessState(
                sdkInt = 34,
                aliasExists = false,
                marker = "background-compatible-v1",
                mode = DeviceMode.PARTICIPANT,
            ),
        )
    }

    @Test
    fun `credential response is accepted only with the backend wire formats`() {
        val session = JsonCodec.credentials(
            server = SERVER,
            raw = credentials(),
            expectedDeviceId = DEVICE_ID,
        )

        assertEquals(DEVICE_ID, session.deviceId)
        assertEquals(DeviceMode.ADMIN, session.mode)
        assertEquals(listOf("schedule:read", "schedule:swap"), session.scopes)
        assertEquals(ACCESS_TOKEN, session.accessToken)
        assertEquals(REFRESH_TOKEN, session.refreshToken)
    }

    @Test
    fun `remote revocation requires the exact success acknowledgement`() {
        JsonCodec.confirmedSuccess("""{"success":true}""")

        listOf(
            "{}",
            """{"success":false}""",
            """{"success":"true"}""",
            """{"success":true,"extra":true}""",
            """{"success":true} trailing-data""",
            """{"success":true}{"success":true}""",
        ).forEach { raw ->
            assertRejected { JsonCodec.confirmedSuccess(raw) }
        }
    }

    @Test
    fun `a Coordinator's full administrator scope list pairs and refreshes`() {
        // The exact list WordPress grants a Coordinator who is linked to a participant.
        val coordinator = listOf(
            "schedule:read", "assignments:self", "schedule:candidates", "schedule:swap",
            "service-schedule:candidates", "service-schedule:swap", "public-talks:candidates",
            "public-talks:swap", "support-roster:candidates", "support-roster:swap",
            "field-service:read", "field-service:write", "territories:cards:read",
            "territories:request", "territories:complete", "territories:manage",
            "participants:read", "participants:write", "emergency:read",
        )
        assertEquals(19, coordinator.size)
        val json = coordinator.joinToString(prefix = "[", postfix = "]") { "\"$it\"" }

        val paired = JsonCodec.credentials(SERVER, credentials(scopes = json), expectedMode = DeviceMode.ADMIN)
        assertEquals(coordinator, paired.scopes)

        // A later refresh of that device keeps the same list, and the server may only widen it.
        val refreshed = JsonCodec.credentials(
            server = SERVER,
            raw = credentials(scopes = json),
            expectedDeviceId = DEVICE_ID,
            expectedMode = DeviceMode.ADMIN,
            expectedScopes = coordinator,
        )
        assertEquals(coordinator, refreshed.scopes)
        val widened = JsonCodec.credentials(
            server = SERVER,
            raw = credentials(scopes = json),
            expectedDeviceId = DEVICE_ID,
            expectedMode = DeviceMode.ADMIN,
            expectedScopes = coordinator.take(15),
        )
        assertEquals(coordinator, widened.scopes)
        assertTrue(coordinator.all { it in JsonCodec.KNOWN_SERVER_SCOPES })
    }

    @Test
    fun `an absurdly long scope list is still rejected`() {
        val tooMany = (1..(MAX_MOBILE_SCOPES + 1)).joinToString(prefix = "[", postfix = "]") { "\"scope:n$it\"" }
        assertRejected { JsonCodec.credentials(SERVER, credentials(scopes = tooMany)) }
    }

    @Test
    fun `credential parser rejects malformed or internally inconsistent secrets`() {
        listOf(
            credentials(accessToken = "short"),
            credentials(refreshToken = "not+unpadded/base64"),
            credentials(refreshToken = ACCESS_TOKEN),
            credentials(deviceId = "device id with spaces"),
            credentials(scopes = """["schedule:read","schedule:read"]"""),
            credentials(scopes = """["Schedule:Read"]"""),
            credentials(accessExpiresAt = "2026-02-30 00:00:00"),
            credentials(refreshExpiresAt = "2026-01-01 00:00:00"),
        ).forEach { raw ->
            assertRejected { JsonCodec.credentials(SERVER, raw) }
        }
    }

    @Test
    fun `a login that lasts until it is disconnected is accepted`() {
        // Since plugin 0.1.183 a login never expires and carries the last DATETIME.
        val session = JsonCodec.credentials(SERVER, credentials(refreshExpiresAt = "9999-12-31 23:59:59"))

        assertEquals("9999-12-31 23:59:59", session.refreshExpiresAt)
    }

    @Test
    fun `refresh credentials are rejected when the device binding changes`() {
        val failure = assertRejected {
            JsonCodec.credentials(
                server = SERVER,
                raw = credentials(deviceId = "different-device"),
                expectedDeviceId = DEVICE_ID,
            )
        }

        assertTrue(failure.message.orEmpty().contains("different device"))

        assertRejected {
            JsonCodec.credentials(
                server = SERVER,
                raw = credentials(mode = "admin"),
                expectedDeviceId = DEVICE_ID,
                expectedMode = DeviceMode.PARTICIPANT,
            )
        }
    }

    @Test
    fun `refresh accepts additive admin scope upgrades but never shrinks`() {
        val widened = JsonCodec.credentials(
            server = SERVER,
            raw = credentials(),
            expectedDeviceId = DEVICE_ID,
            expectedMode = DeviceMode.ADMIN,
            expectedScopes = listOf("schedule:read"),
        )
        assertEquals(listOf("schedule:read", "schedule:swap"), widened.scopes)

        // Group Overseer devices widened server-side from the legacy pair.
        val groupOverseer = JsonCodec.credentials(
            server = SERVER,
            raw = credentials(
                scopes = """["session:self","territories:cards:read","territories:request",""" +
                    """"territories:complete","field-service:read","field-service:write"]""",
            ),
            expectedDeviceId = DEVICE_ID,
            expectedMode = DeviceMode.ADMIN,
            expectedScopes = listOf("session:self", "territories:cards:read"),
        )
        assertEquals(6, groupOverseer.scopes.size)

        assertRejected {
            JsonCodec.credentials(
                server = SERVER,
                raw = credentials(scopes = """["schedule:read"]"""),
                expectedDeviceId = DEVICE_ID,
                expectedMode = DeviceMode.ADMIN,
                expectedScopes = listOf("schedule:read", "schedule:swap"),
            )
        }
        assertRejected {
            JsonCodec.credentials(
                server = SERVER,
                raw = credentials(scopes = """["schedule:read","unknown:scope"]"""),
                expectedDeviceId = DEVICE_ID,
                expectedMode = DeviceMode.ADMIN,
                expectedScopes = listOf("schedule:read"),
            )
        }
        assertRejected {
            JsonCodec.credentials(
                server = SERVER,
                raw = credentials(
                    mode = "participant",
                    scopes = """["schedule:read","assignments:self","session:self"]""",
                ),
                expectedDeviceId = DEVICE_ID,
                expectedMode = DeviceMode.PARTICIPANT,
                expectedScopes = listOf("schedule:read", "assignments:self"),
            )
        }
    }

    @Test
    fun `secret bearing models and transport envelopes redact their string form`() {
        val session = JsonCodec.credentials(SERVER, credentials())
        val pairing = PairingDetails(SERVER, PAIRING_CODE, DeviceMode.ADMIN)
        val request = MobileHttpRequest(
            url = "$SERVER/pair",
            method = "POST",
            body = """{"pairingCode":"$PAIRING_CODE"}""".toByteArray(),
            headers = mapOf(
                "Authorization" to "Bearer $ACCESS_TOKEN",
                "X-CLM-Signature" to REFRESH_TOKEN,
            ),
        )
        val response = MobileHttpResponse(200, credentials())

        assertRedacted(session.toString(), ACCESS_TOKEN, REFRESH_TOKEN)
        assertRedacted(pairing.toString(), PAIRING_CODE)
        assertRedacted(request.toString(), ACCESS_TOKEN, REFRESH_TOKEN, PAIRING_CODE)
        assertRedacted(response.toString(), ACCESS_TOKEN, REFRESH_TOKEN)
        assertTrue(request.toString().contains("body=<"))
        assertTrue(response.toString().contains("body=<"))
    }

    private fun assertRejected(block: () -> Unit): IllegalArgumentException {
        try {
            block()
            fail("Expected credentials to be rejected")
        } catch (error: IllegalArgumentException) {
            return error
        }
        throw AssertionError("unreachable")
    }

    private fun assertRedacted(rendered: String, vararg secrets: String) {
        assertTrue(rendered.contains("<redacted>") || rendered.contains("body=<"))
        secrets.forEach { secret -> assertFalse(rendered.contains(secret)) }
    }

    private fun credentials(
        deviceId: String = DEVICE_ID,
        mode: String = "admin",
        scopes: String = """["schedule:read","schedule:swap"]""",
        accessToken: String = ACCESS_TOKEN,
        accessExpiresAt: String = "2026-07-30 12:15:00",
        refreshToken: String = REFRESH_TOKEN,
        refreshExpiresAt: String = "2026-08-29 12:00:00",
    ): String = """
        {
          "deviceId":"$deviceId",
          "mode":"$mode",
          "scopes":$scopes,
          "accessToken":"$accessToken",
          "accessExpiresAt":"$accessExpiresAt",
          "refreshToken":"$refreshToken",
          "refreshExpiresAt":"$refreshExpiresAt"
        }
    """.trimIndent()

    private companion object {
        const val SERVER = "https://example.org/wp-json/clm-mobile/v1"
        const val DEVICE_ID = "123e4567-e89b-12d3-a456-426614174000"
        const val ACCESS_TOKEN = "GGGGGGGGGGGGGGGGGGGGGGGGGGGGGGGGGGGGGGGGGGG"
        const val REFRESH_TOKEN = "HHHHHHHHHHHHHHHHHHHHHHHHHHHHHHHHHHHHHHHHHHH"
        const val PAIRING_CODE = "IIIIIIIIIIIIIIIIIIIIIIIIIIIIIIIIIIIIIIIIIII"
    }
}

package za.org.congregationassistant.data

import java.nio.file.Files
import java.nio.file.Path
import org.json.JSONObject
import org.junit.Assert.assertEquals
import org.junit.Test

/**
 * Logins against contracts/fixtures/mobile-login-v1.json, the fixture the
 * plugin's pairing and renewal answers are tested with. Since plugin 0.1.183 a
 * login never expires on its own, so its refresh expiry is always the last
 * time WordPress can store; every app already installed must accept it.
 */
class LoginContractTest {
    private val fixture = JSONObject(Files.readString(findRepositoryFile("contracts/fixtures/mobile-login-v1.json")))
    private val server = fixture.getString("server")
    private val neverExpires = fixture.getString("neverExpires")

    @Test
    fun `a participant login that never expires is accepted and kept as sent`() {
        val login = fixture.getJSONObject("android")

        val session = JsonCodec.credentials(server, login.toString(), expectedMode = DeviceMode.PARTICIPANT)

        assertEquals("9999-12-31 23:59:59", neverExpires)
        assertEquals(neverExpires, session.refreshExpiresAt)
        assertEquals(login.getString("accessExpiresAt"), session.accessExpiresAt)
        assertEquals(login.getString("refreshToken"), session.refreshToken)
    }

    @Test
    fun `an administrator renewal that never expires is accepted for the same phone`() {
        val login = fixture.getJSONObject("admin")
        val scopes = login.getJSONArray("scopes").let { array -> List(array.length()) { array.getString(it) } }

        val session = JsonCodec.credentials(
            server = server,
            raw = login.toString(),
            expectedDeviceId = login.getString("deviceId"),
            expectedMode = DeviceMode.ADMIN,
            expectedScopes = scopes,
        )

        assertEquals(DeviceMode.ADMIN, session.mode)
        assertEquals(neverExpires, session.refreshExpiresAt)
    }

    private fun findRepositoryFile(relativePath: String): Path {
        val start = Path.of(System.getProperty("user.dir")).toAbsolutePath()
        return generateSequence(start) { it.parent }
            .map { it.resolve(relativePath) }
            .firstOrNull { Files.isRegularFile(it) }
            ?: error("Could not find shared contract fixture: $relativePath")
    }
}

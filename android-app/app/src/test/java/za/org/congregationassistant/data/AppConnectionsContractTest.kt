package za.org.congregationassistant.data

import java.nio.file.Files
import java.nio.file.Path
import org.json.JSONArray
import org.json.JSONObject
import org.junit.Assert.assertEquals
import org.junit.Assert.assertFalse
import org.junit.Assert.assertNull
import org.junit.Assert.assertThrows
import org.junit.Assert.assertTrue
import org.junit.Test

/**
 * More > Connect's app connections against contracts/fixtures/mobile-app-connections-v1.json,
 * the fixture the plugin's Mobile::device_connections is tested with.
 */
class AppConnectionsContractTest {
    private val fixture = JSONObject(Files.readString(findRepositoryFile("contracts/fixtures/mobile-app-connections-v1.json")))
    private val answer = fixture.getJSONObject("connections")

    @Test
    fun `every connection the account manages parses with what WordPress shows for it`() {
        val devices = JsonCodec.appConnections(answer.toString()).devices

        assertEquals(
            listOf("device-this-phone", "device-secretary-ipad", "device-jordan", "device-alex-web", "device-old"),
            devices.map(AppConnection::id),
        )
        val phone = devices[0]
        assertTrue(phone.thisDevice)
        assertTrue(phone.administrator)
        assertFalse(phone.web)
        assertEquals("Pixel 8", phone.deviceName)
        assertEquals("Chris Coordinator", phone.ownerName)
        assertEquals("2030-01-09 08:15:00", phone.lastSeenAt)
        assertEquals(AppConnectionStatus.CONNECTED, phone.status)

        val ipad = devices[1]
        assertTrue(ipad.web)
        assertTrue(ipad.administrator)
        assertEquals("Chris Coordinator", ipad.pairedByName)
        assertNull(ipad.participantName)

        assertEquals(
            listOf(
                AppConnectionStatus.CONNECTED,
                AppConnectionStatus.CONNECTED,
                AppConnectionStatus.NEEDS_ATTENTION,
                AppConnectionStatus.DISCONNECTED,
                AppConnectionStatus.EXPIRED,
            ),
            devices.map(AppConnection::status),
        )
        assertNull(devices[2].lastSeenAt)
        assertEquals("", devices[4].deviceName)
        assertEquals(listOf(true, false, false, false, false), devices.map(AppConnection::thisDevice))
    }

    @Test
    fun `the fixture's statuses, routes and limit are the ones the app knows`() {
        val statuses = fixture.getJSONArray("statuses")
        assertEquals(
            AppConnectionStatus.entries.map(AppConnectionStatus::wire).toSet(),
            List(statuses.length()) { statuses.getString(it) }.toSet(),
        )
        val routes = fixture.getJSONObject("routes")
        assertEquals("/clm-mobile/v1/devices", routes.getJSONObject("list").getString("path"))
        assertEquals("/clm-mobile/v1/devices/{deviceId}/revoke", routes.getJSONObject("revoke").getString("path"))
        assertEquals(500, fixture.getJSONObject("limits").getInt("devices"))
        assertEquals("clm_current_device", fixture.getJSONObject("errors").getJSONObject("thisPhone").getString("code"))
    }

    @Test
    fun `an account's display name of up to 250 characters is kept, not dropped`() {
        // wp_users.display_name holds 250; a publisher's name, two of 100, is shorter.
        val longName = "A".repeat(250)
        val changed = JSONObject(answer.toString())
        changed.getJSONArray("devices").getJSONObject(1).put("ownerName", longName).put("pairedByName", longName)
        val ipad = JsonCodec.appConnections(changed.toString()).devices.single { it.id == "device-secretary-ipad" }
        assertEquals(longName, ipad.ownerName)
        assertEquals(longName, ipad.pairedByName)
        // Longer than any account name can be: left out on its own.
        changed.getJSONArray("devices").getJSONObject(1).put("ownerName", "A".repeat(251))
        assertFalse(JsonCodec.appConnections(changed.toString()).devices.any { it.id == "device-secretary-ipad" })
    }

    @Test
    fun `a connection this app can't read is left out on its own`() {
        val changed = JSONObject(answer.toString())
        changed.getJSONArray("devices").getJSONObject(2).put("connectionStatus", "paused")
        changed.getJSONArray("devices").getJSONObject(3).put("id", "bad id/with slash")
        changed.getJSONArray("devices").getJSONObject(4).put("lastSeenAt", "yesterday")

        assertEquals(
            listOf("device-this-phone", "device-secretary-ipad"),
            JsonCodec.appConnections(changed.toString()).devices.map(AppConnection::id),
        )
    }

    @Test
    fun `duplicates, two phones that are this one or another contract are refused`() {
        val first = answer.getJSONArray("devices").getJSONObject(0)
        for (change in listOf<(JSONObject) -> Unit>(
            { it.put("contractVersion", 2) },
            { it.remove("devices") },
            { it.put("devices", JSONArray().put(first).put(first)) },
            { it.put("devices", JSONArray().put(first).put(JSONObject(first.toString()).put("id", "another"))) },
            { it.put("devices", JSONArray().apply { repeat(501) { index -> put(JSONObject(first.toString()).put("id", "d$index").put("thisDevice", false)) } }) },
        )) {
            val changed = JSONObject(answer.toString()).also(change)
            assertThrows(IllegalArgumentException::class.java) { JsonCodec.appConnections(changed.toString()) }
        }
    }

    private fun findRepositoryFile(relativePath: String): Path {
        val start = Path.of(System.getProperty("user.dir")).toAbsolutePath()
        return generateSequence(start) { it.parent }
            .map { it.resolve(relativePath) }
            .firstOrNull { Files.isRegularFile(it) }
            ?: error("Could not find shared contract fixture: $relativePath")
    }
}

package za.org.congregationassistant.notifications.push

import java.nio.file.Files
import java.util.Base64
import org.json.JSONObject
import org.junit.Assert.assertEquals
import org.junit.Assert.assertNotEquals
import org.junit.Assert.assertNotNull
import org.junit.Assert.assertNull
import org.junit.Test
import za.org.congregationassistant.data.MeetingsContractHarness.Companion.findRepositoryFile

class WebPushCryptoTest {
    private val fixture = JSONObject(
        Files.readString(findRepositoryFile("contracts/fixtures/mobile-android-push-v1.json")),
    )
    private val keys = fixture.getJSONObject("keys").let {
        WebPushKeys(it.getString("privateKeyPkcs8"), it.getString("p256dh"), it.getString("auth"))
    }

    private fun bytes(text: String): ByteArray = Base64.getUrlDecoder().decode(text)

    @Test
    fun `opens every push the plugin makes`() {
        val pushes = fixture.getJSONArray("pushes")
        assertEquals(5, pushes.length())
        val kinds = (0 until pushes.length()).map { index ->
            val push = pushes.getJSONObject(index)
            val text = WebPushCrypto.decrypt(keys, bytes(push.getString("body")))
            assertEquals(push.getString("payload"), text)
            PushKind.fromPayload(text)
        }
        assertEquals(listOf(PushKind.MESSAGE, PushKind.INBOX, PushKind.ASSIGNMENT, PushKind.REPORT, null), kinds)
    }

    /** The example of RFC 8291, section 5, with its raw private key put in a PKCS#8 wrapper. */
    @Test
    fun `opens the example of the standard`() {
        val publicKey = "BCVxsr7N_eNgVRqvHtD0zTZsEc6-VV-JvLexhqUzORcxaOzi6-AYWXvTBHm4bjyPjs7Vd8pZGH6SRpkNtoIAiw4"
        val wrapper = bytes("MIGHAgEAMBMGByqGSM49AgEGCCqGSM49AwEHBG0wawIBAQQg") +
            bytes("q1dXpw3UpT5VOmu_cf_v6ih07Aems3njxI-JWgLcM94") +
            byteArrayOf(0xA1.toByte(), 0x44, 0x03, 0x42, 0x00) + bytes(publicKey)
        val example = WebPushKeys(
            privateKey = Base64.getUrlEncoder().withoutPadding().encodeToString(wrapper),
            publicKey = publicKey,
            auth = "BTBZMqHH6r4Tts7J_aSIgg",
        )
        val body = "DGv6ra1nlYgDCS1FRnbzlwAAEABBBP4z9KsN6nGRTbVYI_c7VJSPQTBtkgcy27mlmlMoZIIgDll6e3vCYLocInmYWAmS6Tlz" +
            "AC8wEqKK6PBru3jl7A_yl95bQpu6cVPTpK4Mqgkf1CXztLVBSt2Ks3oZwbuwXPXLWyouBWLVWGNWQexSgSxsj_Qulcy4a-fN"
        assertEquals("When I grow up, I want to be a watermelon", WebPushCrypto.decrypt(example, bytes(body)))
    }

    @Test
    fun `refuses what its keys do not open`() {
        val body = bytes(fixture.getJSONArray("pushes").getJSONObject(0).getString("body"))
        assertNull(WebPushCrypto.decrypt(WebPushCrypto.newKeys(), body))
        assertNull(WebPushCrypto.decrypt(keys, body.copyOf().also { it[it.size - 1] = (it.last() + 1).toByte() }))
        assertNull("A point that is not on the curve", WebPushCrypto.decrypt(keys, body.copyOf().also { it[30] = (it[30] + 1).toByte() }))
        assertNull(WebPushCrypto.decrypt(keys, ByteArray(0)))
        assertNull(WebPushCrypto.decrypt(keys, body.copyOf(90)))
        assertNull(WebPushCrypto.decrypt(keys, ByteArray(5000)))
    }

    @Test
    fun `new keys are whole and never the same`() {
        val first = WebPushCrypto.newKeys()
        assertEquals(65, bytes(first.publicKey).size)
        assertEquals(4, bytes(first.publicKey)[0].toInt())
        assertEquals(16, bytes(first.auth).size)
        assertNotNull(bytes(first.privateKey))
        assertNotEquals(first.privateKey, WebPushCrypto.newKeys().privateKey)
    }
}

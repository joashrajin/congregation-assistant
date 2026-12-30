package za.org.congregationassistant.notifications.push

import java.math.BigInteger
import java.security.KeyFactory
import java.security.KeyPairGenerator
import java.security.SecureRandom
import java.security.interfaces.ECPrivateKey
import java.security.interfaces.ECPublicKey
import java.security.spec.ECGenParameterSpec
import java.security.spec.ECPoint
import java.security.spec.ECPublicKeySpec
import java.security.spec.PKCS8EncodedKeySpec
import java.util.Base64
import javax.crypto.Cipher
import javax.crypto.KeyAgreement
import javax.crypto.Mac
import javax.crypto.spec.GCMParameterSpec
import javax.crypto.spec.SecretKeySpec

/**
 * What a site needs to send this phone an encrypted push (RFC 8291), and the private half
 * that opens it. A push carries only the kind of notice ([PushKind]), never a name or a
 * text, so these keys sit with the app's other private settings rather than in the
 * Keystore: an administrator phone must be able to open a push while it is locked.
 */
internal data class WebPushKeys(
    val privateKey: String,
    val publicKey: String,
    val auth: String,
)

internal object WebPushCrypto {
    private const val POINT_BYTES = 65
    private const val COORDINATE_BYTES = 32
    private const val AUTH_BYTES = 16
    private const val SALT_BYTES = 16
    private const val RECORD_SIZE_BYTES = 4
    private const val HEADER_BYTES = SALT_BYTES + RECORD_SIZE_BYTES + 1
    private const val TAG_BYTES = 16
    private const val MAX_BODY_BYTES = 4096

    fun newKeys(): WebPushKeys {
        val pair = KeyPairGenerator.getInstance("EC")
            .apply { initialize(ECGenParameterSpec("secp256r1")) }
            .generateKeyPair()
        return WebPushKeys(
            privateKey = encode(pair.private.encoded),
            publicKey = encode(point(pair.public as ECPublicKey)),
            auth = encode(ByteArray(AUTH_BYTES).also { SecureRandom().nextBytes(it) }),
        )
    }

    /** The text of one `aes128gcm` push body, or null for anything this phone's keys do not open. */
    fun decrypt(keys: WebPushKeys, body: ByteArray): String? = try {
        open(keys, body)
    } catch (_: java.security.GeneralSecurityException) {
        null
    } catch (_: IllegalArgumentException) {
        null
    }

    private fun open(keys: WebPushKeys, body: ByteArray): String {
        require(body.size in (HEADER_BYTES + POINT_BYTES + TAG_BYTES + 1)..MAX_BODY_BYTES) { "Unexpected push size" }
        val salt = body.copyOfRange(0, SALT_BYTES)
        require(body[HEADER_BYTES - 1].toInt() == POINT_BYTES) { "Unexpected push key" }
        val senderPoint = body.copyOfRange(HEADER_BYTES, HEADER_BYTES + POINT_BYTES)
        require(senderPoint[0].toInt() == 4) { "Unexpected push key" }
        val factory = KeyFactory.getInstance("EC")
        val privateKey = factory.generatePrivate(PKCS8EncodedKeySpec(decode(keys.privateKey))) as ECPrivateKey
        val senderKey = factory.generatePublic(
            ECPublicKeySpec(
                ECPoint(
                    BigInteger(1, senderPoint.copyOfRange(1, 1 + COORDINATE_BYTES)),
                    BigInteger(1, senderPoint.copyOfRange(1 + COORDINATE_BYTES, POINT_BYTES)),
                ),
                privateKey.params,
            ),
        )
        val shared = KeyAgreement.getInstance("ECDH").run {
            init(privateKey)
            doPhase(senderKey, true)
            generateSecret()
        }
        val info = "WebPush: info\u0000".toByteArray(Charsets.US_ASCII) + decode(keys.publicKey) + senderPoint
        val material = hkdf(salt = decode(keys.auth), secret = shared, info = info, length = 32)
        val contentKey = hkdf(salt, material, "Content-Encoding: aes128gcm\u0000".toByteArray(Charsets.US_ASCII), 16)
        val nonce = hkdf(salt, material, "Content-Encoding: nonce\u0000".toByteArray(Charsets.US_ASCII), 12)
        val padded = Cipher.getInstance("AES/GCM/NoPadding").run {
            init(Cipher.DECRYPT_MODE, SecretKeySpec(contentKey, "AES"), GCMParameterSpec(TAG_BYTES * 8, nonce))
            doFinal(body, HEADER_BYTES + POINT_BYTES, body.size - HEADER_BYTES - POINT_BYTES)
        }
        // The text, the last record's delimiter (2), then any padding zeros.
        val delimiter = padded.indexOfLast { it.toInt() != 0 }
        require(delimiter >= 0 && padded[delimiter].toInt() == 2) { "Unexpected push padding" }
        return String(padded, 0, delimiter, Charsets.UTF_8)
    }

    private fun hkdf(salt: ByteArray, secret: ByteArray, info: ByteArray, length: Int): ByteArray =
        hmac(hmac(salt, secret), info + 1).copyOf(length)

    private fun hmac(key: ByteArray, data: ByteArray): ByteArray =
        Mac.getInstance("HmacSHA256").run {
            init(SecretKeySpec(key, "HmacSHA256"))
            doFinal(data)
        }

    private fun point(key: ECPublicKey): ByteArray =
        byteArrayOf(4) + coordinate(key.w.affineX) + coordinate(key.w.affineY)

    private fun coordinate(value: BigInteger): ByteArray {
        val bytes = value.toByteArray()
        val sign = (bytes.size - COORDINATE_BYTES).coerceAtLeast(0)
        return ByteArray((COORDINATE_BYTES - bytes.size).coerceAtLeast(0)) + bytes.copyOfRange(sign, bytes.size)
    }

    private fun encode(bytes: ByteArray): String = Base64.getUrlEncoder().withoutPadding().encodeToString(bytes)

    private fun decode(text: String): ByteArray = Base64.getUrlDecoder().decode(text)
}

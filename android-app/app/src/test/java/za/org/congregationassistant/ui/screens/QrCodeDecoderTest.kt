package za.org.congregationassistant.ui.screens

import com.google.zxing.BarcodeFormat
import com.google.zxing.EncodeHintType
import com.google.zxing.common.BitMatrix
import com.google.zxing.qrcode.QRCodeWriter
import com.google.zxing.qrcode.decoder.ErrorCorrectionLevel
import java.util.Random
import kotlin.math.cos
import kotlin.math.floor
import kotlin.math.sin
import org.junit.Assert.assertArrayEquals
import org.junit.Assert.assertEquals
import org.junit.Assert.assertNull
import org.junit.Test

class QrCodeDecoderTest {
    @Test
    fun `decodes a pairing payload from local luminance bytes`() {
        val payload = "{\"version\":1,\"server\":\"https://example.org/wp-json/clm-mobile/v1\",\"pairingCode\":\"abcdefghijklmnopqrstuvwxyzABCDEFGH123456789\"}"
        val matrix = QRCodeWriter().encode(
            payload,
            BarcodeFormat.QR_CODE,
            480,
            480,
            mapOf(EncodeHintType.MARGIN to 4, EncodeHintType.CHARACTER_SET to "UTF-8"),
        )
        val luminance = ByteArray(matrix.width * matrix.height) { index ->
            val x = index % matrix.width
            val y = index / matrix.width
            if (matrix[x, y]) 0 else 0xff.toByte()
        }

        assertEquals(payload, QrCodeDecoder().decode(luminance, matrix.width, matrix.height))
    }

    @Test
    fun `rotates portrait camera luminance without changing pixel order`() {
        val source = byteArrayOf(1, 2, 3, 4, 5, 6)

        val clockwise = rotateLuminance(source, width = 2, height = 3, rotationDegrees = 90)
        assertEquals(3, clockwise.width)
        assertEquals(2, clockwise.height)
        assertArrayEquals(byteArrayOf(5, 3, 1, 6, 4, 2), clockwise.bytes)

        val counterClockwise = rotateLuminance(source, width = 2, height = 3, rotationDegrees = 270)
        assertArrayEquals(byteArrayOf(2, 4, 6, 1, 3, 5), counterClockwise.bytes)
    }

    @Test
    fun `reads today's codes from a camera frame that is tilted, unevenly lit, grainy and a little damaged`() {
        val code = "abcdefghijklmnopqrstuvwxyzABCDEFGH123456789"
        val server = "https://congregation.example.org/wp-json/clm-mobile/v1"
        listOf(
            "{\"version\":2,\"server\":\"$server\",\"pairingCode\":\"$code\",\"mode\":\"participant\",\"clientType\":\"android\"}",
            "https://congregation.example.org/clm/connect/#c=$code&r=%2Fwp-json%2Fclm-mobile%2Fv1",
        ).forEach { payload ->
            // The sensor lies on its side while the phone is held upright.
            val frame = rotateLuminance(cameraFrame(payload), FRAME_WIDTH, FRAME_HEIGHT, rotationDegrees = 90)

            assertEquals(payload, QrCodeDecoder().decode(frame.bytes, frame.width, frame.height))
        }
    }

    @Test
    fun `a frame without a code gives nothing and the next frame is still read`() {
        val decoder = QrCodeDecoder()
        val grain = Random(7)
        val wall = ByteArray(FRAME_WIDTH * FRAME_HEIGHT) { (150 + grain.nextInt(20)).toByte() }

        assertNull(decoder.decode(wall, FRAME_WIDTH, FRAME_HEIGHT))
        assertEquals("next frame", decoder.decode(cameraFrame("next frame"), FRAME_WIDTH, FRAME_HEIGHT))
    }

    /**
     * [payload] as a phone sees it: a code beside the middle, turned by seven degrees, with light
     * that falls off to one side, grain, and a spot of nine modules that cannot be read.
     */
    private fun cameraFrame(payload: String): ByteArray {
        val symbol: BitMatrix = QRCodeWriter().encode(
            payload,
            BarcodeFormat.QR_CODE,
            0,
            0,
            // Level M, as in the codes that WordPress and the web app draw.
            mapOf(EncodeHintType.MARGIN to 4, EncodeHintType.ERROR_CORRECTION to ErrorCorrectionLevel.M),
        )
        val modulePixels = 320.0 / symbol.width
        val spot = symbol.width / 2..symbol.width / 2 + 2
        val turn = Math.toRadians(7.0)
        val grain = Random(1)
        return ByteArray(FRAME_WIDTH * FRAME_HEIGHT) { index ->
            val x = index % FRAME_WIDTH
            val y = index / FRAME_WIDTH
            val fromMiddleX = x - 350.0
            val fromMiddleY = y - 235.0
            val column = floor((fromMiddleX * cos(turn) + fromMiddleY * sin(turn)) / modulePixels + symbol.width / 2.0).toInt()
            val row = floor((fromMiddleY * cos(turn) - fromMiddleX * sin(turn)) / modulePixels + symbol.height / 2.0).toInt()
            val brightness = when {
                column !in 0 until symbol.width || row !in 0 until symbol.height -> 120
                column in spot && row in spot -> 110
                symbol[column, row] -> 45
                else -> 215
            }
            val light = 1.0 - 0.45 * x / FRAME_WIDTH
            (brightness * light + grain.nextInt(17) - 8).toInt().coerceIn(0, 255).toByte()
        }
    }

    private companion object {
        const val FRAME_WIDTH = 640
        const val FRAME_HEIGHT = 480
    }
}

package za.org.congregationassistant.ui.screens

import com.google.zxing.BarcodeFormat
import com.google.zxing.EncodeHintType
import com.google.zxing.qrcode.QRCodeWriter
import org.junit.Assert.assertArrayEquals
import org.junit.Assert.assertEquals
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
}

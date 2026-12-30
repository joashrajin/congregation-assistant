package za.org.congregationassistant.ui

import android.graphics.Bitmap
import android.graphics.Canvas
import android.graphics.Color
import android.graphics.Paint
import android.graphics.pdf.PdfDocument
import android.media.ExifInterface
import androidx.compose.ui.graphics.ImageBitmap
import androidx.compose.ui.graphics.asAndroidBitmap
import androidx.test.ext.junit.runners.AndroidJUnit4
import androidx.test.platform.app.InstrumentationRegistry
import java.io.ByteArrayOutputStream
import java.io.File
import org.junit.Assert.assertEquals
import org.junit.Assert.assertNull
import org.junit.Assert.assertTrue
import org.junit.Test
import org.junit.runner.RunWith
import za.org.congregationassistant.data.NoticeAttachment

/** What Android itself draws of a notice's file: only a device has its picture and PDF readers. */
@RunWith(AndroidJUnit4::class)
class NoticePreviewDrawingTest {
    private val context = InstrumentationRegistry.getInstrumentation().targetContext
    private val folder = File(context.cacheDir, "notice-preview-test")

    private fun draw(type: String, bytes: ByteArray): ImageBitmap? = try {
        assertTrue(folder.mkdirs())
        drawNoticePreview(NoticeAttachment("f-1", "File", type, bytes.size.toLong()), bytes, folder)
    } finally {
        assertEquals("Nothing of the file stays behind.", emptyList<String>(), folder.list().orEmpty().toList())
        folder.delete()
    }

    /** Red on the left half, blue on the right one. */
    private fun Canvas.halves(width: Float, height: Float) {
        drawRect(0f, 0f, width / 2, height, Paint().apply { color = Color.RED })
        drawRect(width / 2, 0f, width, height, Paint().apply { color = Color.BLUE })
    }

    private fun picture(width: Int, height: Int, format: Bitmap.CompressFormat = Bitmap.CompressFormat.JPEG): ByteArray {
        val bitmap = Bitmap.createBitmap(width, height, Bitmap.Config.ARGB_8888)
        Canvas(bitmap).halves(width.toFloat(), height.toFloat())
        return ByteArrayOutputStream().also { bitmap.compress(format, 95, it) }.toByteArray()
    }

    private fun assertColour(expected: Int, image: ImageBitmap, x: Float, y: Float) {
        val pixel = image.asAndroidBitmap().getPixel((image.width * x).toInt(), (image.height * y).toInt())
        val off = maxOf(
            Math.abs(Color.red(pixel) - Color.red(expected)),
            Math.abs(Color.green(pixel) - Color.green(expected)),
            Math.abs(Color.blue(pixel) - Color.blue(expected)),
        )
        assertTrue("${Integer.toHexString(pixel)} at $x, $y", off < 24)
    }

    @Test
    fun aPictureIsDrawnAsLargeAsAPhoneNeeds() {
        val screenshot = draw("image/jpeg", picture(1_080, 2_400))!!
        assertEquals(720 to 1_600, screenshot.width to screenshot.height)
        assertColour(Color.RED, screenshot, 0.25f, 0.5f)
        assertColour(Color.BLUE, screenshot, 0.75f, 0.5f)

        val small = draw("image/png", picture(300, 200, Bitmap.CompressFormat.PNG))!!
        assertEquals(300 to 200, small.width to small.height)
    }

    @Test
    fun aPhotoIsDrawnTheRightWayUp() {
        val photo = File(context.cacheDir, "notice-photo-test.jpg")
        photo.writeBytes(picture(2_000, 1_000))
        ExifInterface(photo.path).apply {
            setAttribute(ExifInterface.TAG_ORIENTATION, ExifInterface.ORIENTATION_ROTATE_90.toString())
            saveAttributes()
        }
        val image = draw("image/jpeg", photo.readBytes().also { photo.delete() })!!
        assertEquals("Turned a quarter to the right.", 800 to 1_600, image.width to image.height)
        assertColour(Color.RED, image, 0.5f, 0.25f)
        assertColour(Color.BLUE, image, 0.5f, 0.75f)
    }

    @Test
    fun aPdfShowsItsFirstPageOnWhite() {
        val pdf = PdfDocument()
        listOf(595 to 842, 842 to 595).forEachIndexed { index, (width, height) ->
            val page = pdf.startPage(PdfDocument.PageInfo.Builder(width, height, index + 1).create())
            if (index == 0) page.canvas.halves(width.toFloat(), height / 2f)
            pdf.finishPage(page)
        }
        val bytes = ByteArrayOutputStream().also(pdf::writeTo).toByteArray()
        pdf.close()

        val page = draw("application/pdf", bytes)!!
        assertEquals(1_600, page.height)
        assertTrue("${page.width}", page.width in 1_129..1_131)
        assertColour(Color.RED, page, 0.25f, 0.25f)
        assertColour(Color.BLUE, page, 0.75f, 0.25f)
        assertColour(Color.WHITE, page, 0.5f, 0.75f)
    }

    @Test
    fun whatCannotBeDrawnIsLeftOut() {
        val broken = "Not a picture and not a PDF.".toByteArray()
        listOf("image/jpeg", "image/webp", "application/pdf").forEach { assertNull(it, draw(it, broken)) }
        assertNull(draw("application/pdf", ByteArray(0)))
    }
}

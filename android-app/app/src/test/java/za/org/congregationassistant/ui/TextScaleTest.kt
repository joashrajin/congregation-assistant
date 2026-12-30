package za.org.congregationassistant.ui

import androidx.compose.ui.unit.Density
import androidx.compose.ui.unit.Dp
import androidx.compose.ui.unit.TextUnit
import androidx.compose.ui.unit.dp
import androidx.compose.ui.unit.sp
import org.junit.Assert.assertEquals
import org.junit.Assert.assertSame
import org.junit.Test

class TextScaleTest {
    @Test
    fun textScaleConversion_mapsNamesAndScalesCorrectly() {
        assertEquals(TextScale.SMALL, TextScale.fromName("SMALL"))
        assertEquals(TextScale.DEFAULT, TextScale.fromName("DEFAULT"))
        assertEquals(TextScale.LARGE, TextScale.fromName("LARGE"))
        assertEquals(TextScale.EXTRA_LARGE, TextScale.fromName("EXTRA_LARGE"))
        assertEquals(TextScale.DEFAULT, TextScale.fromName("UNKNOWN"))
        assertEquals(TextScale.DEFAULT, TextScale.fromName(null))

        assertEquals(TextScale.SMALL, TextScale.fromScale(0.85f))
        assertEquals(TextScale.DEFAULT, TextScale.fromScale(1.0f))
        assertEquals(TextScale.LARGE, TextScale.fromScale(1.15f))
        assertEquals(TextScale.EXTRA_LARGE, TextScale.fromScale(1.30f))
    }

    @Test
    fun defaultTextScale_keepsThePhonesOwnDensity() {
        val phone = Density(density = 2.75f, fontScale = 2f)
        assertSame(phone, phone.withTextScale(TextScale.DEFAULT))
    }

    @Test
    fun textScale_multipliesThePhonesOwnFontCurve() {
        // Stands in for Android 14's curve: large text grows less than small text.
        val phone = object : Density {
            override val density = 2f
            override val fontScale = 2f
            override fun TextUnit.toDp(): Dp = (if (value >= 20f) value * 1.5f else value * 2f).dp
            override fun Dp.toSp(): TextUnit = (if (value >= 30f) value / 1.5f else value / 2f).sp
        }
        val large = phone.withTextScale(TextScale.LARGE)
        with(large) {
            assertEquals(24f * 1.5f * 1.15f, 24.sp.toDp().value, 0.001f)
            assertEquals(12f * 2f * 1.15f, 12.sp.toDp().value, 0.001f)
            assertEquals(12f, (12f * 2f * 1.15f).dp.toSp().value, 0.001f)
            assertEquals(2f * 1.15f, fontScale, 0.001f)
            assertEquals(2f, density, 0f)
        }
    }
}

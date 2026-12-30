package za.org.congregationassistant.ui

import android.annotation.SuppressLint
import android.content.Context
import androidx.compose.ui.unit.Density
import androidx.compose.ui.unit.Dp
import androidx.compose.ui.unit.TextUnit

enum class TextScale(val scale: Float, val label: String) {
    SMALL(0.85f, "Small"),
    DEFAULT(1.0f, "Default"),
    LARGE(1.15f, "Large"),
    EXTRA_LARGE(1.30f, "Extra large");

    companion object {
        fun fromScale(scale: Float): TextScale =
            entries.minByOrNull { kotlin.math.abs(it.scale - scale) } ?: DEFAULT

        fun fromName(name: String?): TextScale =
            entries.firstOrNull { it.name.equals(name, ignoreCase = true) } ?: DEFAULT
    }
}

/**
 * This density with text [scale] times larger. Sizes still go through the phone's own font
 * curve first (Android 14 and later grow large text less than small text), so [TextScale.DEFAULT]
 * leaves text exactly as Android sizes it.
 */
internal fun Density.withTextScale(scale: TextScale): Density =
    if (scale == TextScale.DEFAULT) this else ScaledTextDensity(this, scale.scale)

private class ScaledTextDensity(
    private val base: Density,
    private val multiplier: Float,
) : Density {
    override val density: Float get() = base.density
    override val fontScale: Float get() = base.fontScale * multiplier

    override fun TextUnit.toDp(): Dp = with(base) { this@toDp.toDp() } * multiplier

    override fun Dp.toSp(): TextUnit = with(base) { (this@toSp / multiplier).toSp() }
}

@SuppressLint("ApplySharedPref", "UseKtx")
internal class TextScalePreferenceStore(context: Context) {
    private val preferences = context.applicationContext.getSharedPreferences(
        PREFERENCES,
        Context.MODE_PRIVATE,
    )

    fun textScale(): TextScale = TextScale.fromName(preferences.getString(TEXT_SCALE, null))

    fun setTextScale(scale: TextScale): Boolean =
        preferences.edit().putString(TEXT_SCALE, scale.name).commit()

    private companion object {
        const val PREFERENCES = "text_scale_pref"
        const val TEXT_SCALE = "text_scale"
    }
}

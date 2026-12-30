package za.org.congregationassistant.ui.theme

import androidx.compose.foundation.isSystemInDarkTheme
import androidx.compose.foundation.layout.fillMaxSize
import androidx.compose.material3.LocalTextStyle
import androidx.compose.material3.MaterialTheme
import androidx.compose.material3.OutlinedTextFieldDefaults
import androidx.compose.material3.ProvideTextStyle
import androidx.compose.material3.Surface
import androidx.compose.material3.TextFieldColors
import androidx.compose.runtime.Composable
import androidx.compose.ui.Modifier
import androidx.compose.ui.text.style.LineBreak

@Composable
fun CongregationAssistantTheme(
    darkTheme: Boolean = isSystemInDarkTheme(),
    content: @Composable () -> Unit,
) {
    val colors = if (darkTheme) DarkColors else LightColors
    MaterialTheme(
        colorScheme = colors,
        typography = AccessibleTypography,
        shapes = AppShapes,
    ) {
        // setContent itself is transparent. A full-screen surface prevents a
        // dark Compose palette from ever being drawn over the activity's light
        // launch window (or the inverse) while Android changes system themes.
        // The background colors here must stay in sync with windowBackground
        // in res/values/themes.xml and res/values-night/themes.xml.
        Surface(
            modifier = Modifier.fillMaxSize(),
            color = colors.background,
            contentColor = colors.onBackground,
        ) {
            // Text fields take this default style. High-quality line breaking would re-flow
            // lines already typed as each word goes in, so typing keeps Android's simple
            // breaking; text that names a typography style still gets NaturalLineBreak.
            ProvideTextStyle(LocalTextStyle.current.copy(lineBreak = LineBreak.Simple), content)
        }
    }
}

/**
 * Text fields are a primary setup path, so their instructions and entered
 * values remain fully opaque in every state instead of using Material's
 * low-emphasis alpha treatment.
 */
@Composable
internal fun accessibleOutlinedTextFieldColors(): TextFieldColors {
    val colors = MaterialTheme.colorScheme
    return OutlinedTextFieldDefaults.colors(
        focusedTextColor = colors.onSurface,
        unfocusedTextColor = colors.onSurface,
        disabledTextColor = colors.onSurfaceVariant,
        errorTextColor = colors.onSurface,
        focusedContainerColor = colors.surface,
        unfocusedContainerColor = colors.surface,
        disabledContainerColor = colors.surfaceVariant,
        errorContainerColor = colors.surface,
        cursorColor = colors.primary,
        errorCursorColor = colors.error,
        focusedBorderColor = colors.primary,
        unfocusedBorderColor = colors.outline,
        disabledBorderColor = colors.outline,
        errorBorderColor = colors.error,
        focusedLabelColor = colors.primary,
        unfocusedLabelColor = colors.onSurfaceVariant,
        disabledLabelColor = colors.onSurfaceVariant,
        errorLabelColor = colors.error,
        focusedPlaceholderColor = colors.onSurfaceVariant,
        unfocusedPlaceholderColor = colors.onSurfaceVariant,
        disabledPlaceholderColor = colors.onSurfaceVariant,
        errorPlaceholderColor = colors.onSurfaceVariant,
        focusedSupportingTextColor = colors.onSurfaceVariant,
        unfocusedSupportingTextColor = colors.onSurfaceVariant,
        disabledSupportingTextColor = colors.onSurfaceVariant,
        errorSupportingTextColor = colors.error,
    )
}

package za.org.congregationassistant.ui.components

import androidx.compose.foundation.layout.Arrangement
import androidx.compose.foundation.layout.BoxWithConstraints
import androidx.compose.foundation.layout.Column
import androidx.compose.foundation.layout.Row
import androidx.compose.foundation.layout.fillMaxWidth
import androidx.compose.foundation.layout.heightIn
import androidx.compose.foundation.layout.padding
import androidx.compose.foundation.selection.selectable
import androidx.compose.foundation.selection.selectableGroup
import androidx.compose.material3.ExperimentalMaterial3Api
import androidx.compose.material3.MaterialTheme
import androidx.compose.material3.RadioButton
import androidx.compose.material3.SegmentedButton
import androidx.compose.material3.SegmentedButtonDefaults
import androidx.compose.material3.SingleChoiceSegmentedButtonRow
import androidx.compose.material3.Text
import androidx.compose.runtime.Composable
import androidx.compose.runtime.remember
import androidx.compose.ui.Alignment
import androidx.compose.ui.Modifier
import androidx.compose.ui.graphics.Color
import androidx.compose.ui.platform.LocalDensity
import androidx.compose.ui.semantics.Role
import androidx.compose.ui.text.TextMeasurer
import androidx.compose.ui.text.TextStyle
import androidx.compose.ui.text.rememberTextMeasurer
import androidx.compose.ui.text.style.TextAlign
import androidx.compose.ui.unit.Constraints
import androidx.compose.ui.unit.dp
import za.org.congregationassistant.ui.theme.Dimens

/**
 * One choice among a few. A segmented row while every label fits its segment
 * in two lines without breaking a word; otherwise (large text on a narrow
 * phone) a list of radio rows, which always fits. Either way each option is
 * one tappable target at least 48dp tall that reads as selected or not, and
 * the selected one is marked by a tick or a filled radio, not colour alone.
 */
@OptIn(ExperimentalMaterial3Api::class)
@Composable
internal fun ChoiceSwitcher(
    options: List<String>,
    selectedIndex: Int,
    onSelect: (Int) -> Unit,
    modifier: Modifier = Modifier,
    /** Whether each option may be chosen now; one left out may. */
    enabledOptions: List<Boolean> = emptyList(),
) {
    BoxWithConstraints(modifier = modifier.fillMaxWidth()) {
        val style = MaterialTheme.typography.labelLarge
        val density = LocalDensity.current
        val textMeasurer = rememberTextMeasurer()
        val segmentWidth = if (constraints.hasBoundedWidth && options.isNotEmpty()) {
            constraints.maxWidth / options.size - with(density) { SEGMENT_CHROME.roundToPx() }
        } else {
            Constraints.Infinity
        }
        val segmented = remember(options, style, segmentWidth, textMeasurer) {
            segmentWidth > 0 && options.all { label -> fitsSegment(textMeasurer, label, style, segmentWidth) }
        }
        if (segmented) {
            SingleChoiceSegmentedButtonRow(modifier = Modifier.fillMaxWidth()) {
                options.forEachIndexed { index, label ->
                    SegmentedButton(
                        selected = index == selectedIndex,
                        onClick = { onSelect(index) },
                        shape = SegmentedButtonDefaults.itemShape(index = index, count = options.size),
                        enabled = enabledOptions.getOrElse(index) { true },
                        modifier = Modifier.heightIn(min = Dimens.minTouchTarget),
                        label = { Text(label, maxLines = MAX_SEGMENT_LINES, textAlign = TextAlign.Center) },
                    )
                }
            }
        } else {
            Column(modifier = Modifier.fillMaxWidth().selectableGroup()) {
                options.forEachIndexed { index, label ->
                    ChoiceRadioRow(
                        label = label,
                        selected = index == selectedIndex,
                        enabled = enabledOptions.getOrElse(index) { true },
                        onSelect = { onSelect(index) },
                    )
                }
            }
        }
    }
}

@Composable
private fun ChoiceRadioRow(
    label: String,
    selected: Boolean,
    enabled: Boolean,
    onSelect: () -> Unit,
) {
    Row(
        modifier = Modifier
            .fillMaxWidth()
            .heightIn(min = Dimens.minTouchTarget)
            .selectable(
                selected = selected,
                enabled = enabled,
                role = Role.RadioButton,
                onClick = onSelect,
            )
            .padding(vertical = Dimens.spaceXs),
        verticalAlignment = Alignment.CenterVertically,
        horizontalArrangement = Arrangement.spacedBy(Dimens.spaceMd),
    ) {
        // Decorative: the row carries the semantics.
        RadioButton(selected = selected, onClick = null, enabled = enabled)
        Text(
            label,
            style = MaterialTheme.typography.bodyLarge,
            color = if (enabled) Color.Unspecified else MaterialTheme.colorScheme.onSurface.copy(alpha = DISABLED_ALPHA),
        )
    }
}

/** Whether [label] fits a segment [width] pixels wide in two lines, breaking no word. */
private fun fitsSegment(measurer: TextMeasurer, label: String, style: TextStyle, width: Int): Boolean {
    if (width == Constraints.Infinity) return true
    val widestWord = label.split(' ').filter(String::isNotEmpty).maxOfOrNull { word ->
        measurer.measure(word, style, softWrap = false, maxLines = 1).size.width
    } ?: 0
    if (widestWord > width) return false
    return measurer.measure(label, style, constraints = Constraints(maxWidth = width)).lineCount <= MAX_SEGMENT_LINES
}

/**
 * What a segment needs besides its label: Material's 12dp padding each side,
 * the 18dp tick and its 8dp gap on the selected one, the 1dp borders, and a
 * little to spare.
 */
private val SEGMENT_CHROME = 56.dp

private const val MAX_SEGMENT_LINES = 2

private const val DISABLED_ALPHA = 0.38f

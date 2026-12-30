package za.org.congregationassistant.ui.screens

import android.content.ActivityNotFoundException
import android.content.ClipData
import android.content.ClipDescription
import android.content.ClipboardManager
import android.content.Context
import android.content.Intent
import android.os.Build
import android.os.PersistableBundle
import android.provider.CalendarContract
import android.widget.Toast
import androidx.compose.foundation.BorderStroke
import androidx.compose.foundation.clickable
import androidx.compose.foundation.layout.Arrangement
import androidx.compose.foundation.layout.Box
import androidx.compose.foundation.layout.Column
import androidx.compose.foundation.layout.FlowRow
import androidx.compose.foundation.layout.fillMaxWidth
import androidx.compose.foundation.layout.heightIn
import androidx.compose.foundation.layout.padding
import androidx.compose.foundation.layout.widthIn
import androidx.compose.foundation.shape.RoundedCornerShape
import androidx.compose.material3.MaterialTheme
import androidx.compose.material3.OutlinedButton
import androidx.compose.material3.Surface
import androidx.compose.material3.Text
import androidx.compose.runtime.Composable
import androidx.compose.runtime.remember
import androidx.compose.ui.Alignment
import androidx.compose.ui.Modifier
import androidx.compose.ui.platform.LocalLocale
import androidx.compose.ui.semantics.Role
import androidx.compose.ui.semantics.clearAndSetSemantics
import androidx.compose.ui.semantics.contentDescription
import androidx.compose.ui.semantics.semantics
import androidx.compose.ui.text.font.FontWeight
import androidx.compose.ui.unit.dp
import androidx.compose.ui.unit.sp
import java.math.BigDecimal
import java.time.LocalDate
import java.time.LocalTime
import java.time.ZoneId
import java.time.ZoneOffset
import java.time.format.DateTimeFormatter
import java.util.Locale
import za.org.congregationassistant.ui.components.InfoPanel
import za.org.congregationassistant.ui.components.InfoPanelSeverity
import za.org.congregationassistant.ui.theme.Dimens

internal const val NOTICE_AUTO_DISMISS_MILLIS = 5_000L

@Composable
fun MessageBanner(
    message: String,
    isError: Boolean,
    onDismiss: () -> Unit,
    modifier: Modifier = Modifier,
    isWarning: Boolean = false,
    actionLabel: String? = null,
    onAction: (() -> Unit)? = null,
    autoDismissMillis: Long? = null,
) {
    InfoPanel(
        message = message,
        severity = when {
            isError -> InfoPanelSeverity.Error
            isWarning -> InfoPanelSeverity.Warning
            else -> InfoPanelSeverity.Success
        },
        title = if (isError || isWarning) "Action needed" else "Done",
        onDismiss = onDismiss,
        live = true,
        autoDismissMillis = autoDismissMillis,
        modifier = modifier,
        extraContent = if (actionLabel != null && onAction != null) {
            {
                OutlinedButton(
                    onClick = onAction,
                    modifier = Modifier.heightIn(min = Dimens.buttonHeight),
                ) {
                    Text(actionLabel)
                }
            }
        } else {
            null
        },
    )
}

fun friendlyDate(value: String): String = try {
    LocalDate.parse(value).format(DateTimeFormatter.ofPattern("EEEE, d MMMM yyyy", Locale.getDefault()))
} catch (_: Exception) {
    value
}

/** "4 Oct 2026", for a date that is only a part of a sentence. */
internal fun shortDate(value: String): String = try {
    LocalDate.parse(value).format(DateTimeFormatter.ofPattern("d MMM yyyy", Locale.getDefault()))
} catch (_: Exception) {
    value
}

internal fun assignedDisplayName(value: String?): String =
    value.orEmpty().ifBlank { "Not assigned" }

fun wireLabel(value: String): String = value
    .replace('_', ' ')
    .replace('-', ' ')
    .trim()
    .split(Regex("\\s+"))
    .joinToString(" ") { word -> word.replaceFirstChar { it.titlecase(Locale.getDefault()) } }

/**
 * Left-aligned calendar date badge for timeline items. Every card that shows one also
 * says its full date in words, so TalkBack skips the badge's own text (it would read the
 * date twice) and only hears that the day is today.
 */
@Composable
internal fun DateBadge(
    date: LocalDate,
    isToday: Boolean,
    modifier: Modifier = Modifier,
) {
    val locale = LocalLocale.current.platformLocale
    val dayFormatter = remember(locale) { DateTimeFormatter.ofPattern("EEE", locale) }
    val dayStr = date.format(dayFormatter).uppercase(locale)
    val numberStr = date.dayOfMonth.toString()

    val containerColor = if (isToday) {
        MaterialTheme.colorScheme.primary
    } else {
        MaterialTheme.colorScheme.surfaceContainerHigh
    }
    val contentColor = if (isToday) {
        MaterialTheme.colorScheme.onPrimary
    } else {
        MaterialTheme.colorScheme.primary
    }

    Surface(
        modifier = modifier
            .widthIn(min = 48.dp)
            .heightIn(min = 50.dp)
            .clearAndSetSemantics { if (isToday) contentDescription = "Today" },
        shape = RoundedCornerShape(14.dp),
        color = containerColor,
        contentColor = contentColor,
    ) {
        Column(
            modifier = Modifier.padding(horizontal = 6.dp, vertical = 4.dp),
            horizontalAlignment = Alignment.CenterHorizontally,
            verticalArrangement = Arrangement.Center,
        ) {
            Text(
                text = dayStr,
                style = MaterialTheme.typography.labelSmall.copy(
                    fontSize = 10.sp,
                    lineHeight = 12.sp,
                    fontWeight = FontWeight.Bold,
                ),
            )
            Text(
                text = numberStr,
                style = MaterialTheme.typography.titleMedium.copy(
                    fontWeight = FontWeight.Bold,
                    fontSize = 18.sp,
                    lineHeight = 22.sp,
                ),
            )
        }
    }
}

/** What the phone's calendar is asked to add: the extras of CalendarContract's insert screen. */
internal data class CalendarEventSpec(
    val title: String,
    val beginMillis: Long,
    val endMillis: Long,
    val allDay: Boolean,
    val location: String?,
)

/**
 * The event for an assignment on [date]. Without a known [startTime] it is an all-day event
 * (Android keeps those at UTC midnights); with one it lasts [durationMinutes] in [zone].
 */
internal fun calendarEventSpec(
    title: String,
    date: LocalDate,
    locationOrContext: String? = null,
    startTime: LocalTime? = null,
    durationMinutes: Long = 60,
    zone: ZoneId = ZoneId.systemDefault(),
): CalendarEventSpec {
    val location = locationOrContext?.trim()?.takeIf(String::isNotEmpty)
    if (startTime == null) {
        return CalendarEventSpec(
            title = title,
            beginMillis = date.atStartOfDay(ZoneOffset.UTC).toInstant().toEpochMilli(),
            endMillis = date.plusDays(1).atStartOfDay(ZoneOffset.UTC).toInstant().toEpochMilli(),
            allDay = true,
            location = location,
        )
    }
    val begin = date.atTime(startTime).atZone(zone)
    return CalendarEventSpec(
        title = title,
        beginMillis = begin.toInstant().toEpochMilli(),
        endMillis = begin.plusMinutes(durationMinutes.coerceAtLeast(1)).toInstant().toEpochMilli(),
        allDay = false,
        location = location,
    )
}

internal fun CalendarEventSpec.toInsertIntent(): Intent =
    Intent(Intent.ACTION_INSERT).apply {
        data = CalendarContract.Events.CONTENT_URI
        putExtra(CalendarContract.EXTRA_EVENT_BEGIN_TIME, beginMillis)
        putExtra(CalendarContract.EXTRA_EVENT_END_TIME, endMillis)
        putExtra(CalendarContract.EXTRA_EVENT_ALL_DAY, allDay)
        putExtra(CalendarContract.Events.TITLE, title)
        location?.let { putExtra(CalendarContract.Events.EVENT_LOCATION, it) }
        addFlags(Intent.FLAG_ACTIVITY_NEW_TASK)
    }

/**
 * Opens the phone's calendar on a new event for an assignment. The congregation's meeting
 * times are not in the app, so it is an all-day event unless [startTime] is known. A phone
 * with no calendar app says so instead.
 */
internal fun addToCalendar(
    context: Context,
    title: String,
    date: LocalDate,
    locationOrContext: String? = null,
    startTime: LocalTime? = null,
) {
    val intent = calendarEventSpec(title, date, locationOrContext, startTime).toInsertIntent()
    try {
        context.startActivity(intent)
    } catch (_: ActivityNotFoundException) {
        Toast.makeText(context, NO_CALENDAR_APP_MESSAGE, Toast.LENGTH_SHORT).show()
    } catch (_: SecurityException) {
        Toast.makeText(context, NO_CALENDAR_APP_MESSAGE, Toast.LENGTH_SHORT).show()
    }
}

internal const val NO_CALENDAR_APP_MESSAGE = "No calendar app on this phone can add the event."

/** Formats a decimal hour count without scientific notation or unnecessary trailing zeros. */
internal fun formatHoursValue(value: BigDecimal): String {
    val stripped = value.stripTrailingZeros()
    return if (stripped.compareTo(BigDecimal.ZERO) == 0) "0" else stripped.toPlainString()
}

/** Adjusts a decimal hours field by [delta] whole hours while preserving fractional minutes. */
internal fun stepHoursValue(currentText: String, delta: Int): String {
    val current = currentText.trim().toBigDecimalOrNull() ?: BigDecimal.ZERO
    val next = current.add(BigDecimal(delta)).coerceAtLeast(BigDecimal.ZERO)
    return formatHoursValue(next)
}

@Composable
internal fun HoursPresetStepperRow(
    hours: String,
    enabled: Boolean,
    onHoursChange: (String) -> Unit,
    modifier: Modifier = Modifier,
) {
    FlowRow(
        modifier = modifier.fillMaxWidth(),
        horizontalArrangement = Arrangement.spacedBy(Dimens.spaceXs),
        verticalArrangement = Arrangement.spacedBy(Dimens.spaceXs),
    ) {
        listOf("15", "30", "50").forEach { preset ->
            Surface(
                modifier = Modifier
                    .heightIn(min = Dimens.minTouchTarget)
                    .clickable(enabled = enabled, role = Role.Button) { onHoursChange(preset) },
                shape = RoundedCornerShape(16.dp),
                border = BorderStroke(1.dp, MaterialTheme.colorScheme.outlineVariant),
                color = MaterialTheme.colorScheme.surfaceContainerHigh,
            ) {
                Box(contentAlignment = Alignment.Center) {
                    Text(
                        "${preset}h preset",
                        style = MaterialTheme.typography.labelSmall,
                        modifier = Modifier.padding(horizontal = 12.dp, vertical = 8.dp),
                    )
                }
            }
        }
        Surface(
            modifier = Modifier
                .heightIn(min = Dimens.minTouchTarget)
                .semantics { contentDescription = "Subtract one hour" }
                .clickable(enabled = enabled, role = Role.Button) {
                    onHoursChange(stepHoursValue(hours, -1))
                },
            shape = RoundedCornerShape(16.dp),
            border = BorderStroke(1.dp, MaterialTheme.colorScheme.outlineVariant),
            color = MaterialTheme.colorScheme.surfaceContainerHigh,
        ) {
            Box(contentAlignment = Alignment.Center) {
                Text(
                    "-1h",
                    style = MaterialTheme.typography.labelSmall,
                    modifier = Modifier.padding(horizontal = 12.dp, vertical = 8.dp).clearAndSetSemantics {},
                )
            }
        }
        Surface(
            modifier = Modifier
                .heightIn(min = Dimens.minTouchTarget)
                .semantics { contentDescription = "Add one hour" }
                .clickable(enabled = enabled, role = Role.Button) {
                    onHoursChange(stepHoursValue(hours, +1))
                },
            shape = RoundedCornerShape(16.dp),
            border = BorderStroke(1.dp, MaterialTheme.colorScheme.outlineVariant),
            color = MaterialTheme.colorScheme.surfaceContainerHigh,
        ) {
            Box(contentAlignment = Alignment.Center) {
                Text(
                    "+1h",
                    style = MaterialTheme.typography.labelSmall,
                    modifier = Modifier.padding(horizontal = 12.dp, vertical = 8.dp).clearAndSetSemantics {},
                )
            }
        }
    }
}

/** ClipDescription.EXTRA_IS_SENSITIVE's value, named only from Android 13. */
internal const val IS_SENSITIVE_EXTRA = "android.content.extra.IS_SENSITIVE"

/**
 * Copies plain text to the clipboard marked sensitive (`ClipDescription.EXTRA_IS_SENSITIVE`,
 * written by its string key below Android 13) so Android hides it from clipboard previews and
 * keyboard suggestions. Returns `false` if the clipboard service is unavailable or throws.
 */
internal fun copySensitiveTextToClipboard(
    context: Context,
    label: String,
    text: String,
): Boolean = try {
    val clipboard = context.getSystemService(Context.CLIPBOARD_SERVICE) as? ClipboardManager
        ?: return false
    val clip = ClipData.newPlainText(label, text).apply {
        description.extras = PersistableBundle().apply {
            if (Build.VERSION.SDK_INT >= Build.VERSION_CODES.TIRAMISU) {
                putBoolean(ClipDescription.EXTRA_IS_SENSITIVE, true)
            } else {
                putBoolean(IS_SENSITIVE_EXTRA, true)
            }
        }
    }
    clipboard.setPrimaryClip(clip)
    true
} catch (_: RuntimeException) {
    false
}

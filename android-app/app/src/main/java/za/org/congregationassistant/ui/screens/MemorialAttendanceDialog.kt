package za.org.congregationassistant.ui.screens

import androidx.compose.foundation.layout.Arrangement
import androidx.compose.foundation.layout.Row
import androidx.compose.foundation.layout.fillMaxWidth
import androidx.compose.foundation.layout.heightIn
import androidx.compose.foundation.layout.size
import androidx.compose.material3.AlertDialog
import androidx.compose.material3.Button
import androidx.compose.material3.ButtonDefaults
import androidx.compose.material3.Icon
import androidx.compose.material3.MaterialTheme
import androidx.compose.material3.OutlinedButton
import androidx.compose.material3.Text
import androidx.compose.material3.TextButton
import androidx.compose.runtime.Composable
import androidx.compose.runtime.getValue
import androidx.compose.runtime.mutableIntStateOf
import androidx.compose.runtime.mutableStateOf
import androidx.compose.runtime.remember
import androidx.compose.runtime.saveable.rememberSaveable
import androidx.compose.runtime.setValue
import androidx.compose.ui.Alignment
import androidx.compose.ui.Modifier
import androidx.compose.ui.platform.testTag
import androidx.compose.ui.semantics.LiveRegionMode
import androidx.compose.ui.semantics.heading
import androidx.compose.ui.semantics.liveRegion
import androidx.compose.ui.semantics.semantics
import java.time.LocalDate
import za.org.congregationassistant.data.MAX_ATTENDANCE_COUNT
import za.org.congregationassistant.data.MemorialAttendance
import za.org.congregationassistant.data.MemorialCounts
import za.org.congregationassistant.data.MemorialOfYear
import za.org.congregationassistant.ui.components.AppCard
import za.org.congregationassistant.ui.components.SectionHeading
import za.org.congregationassistant.ui.theme.AppIcons
import za.org.congregationassistant.ui.theme.Dimens

internal const val MEMORIAL_OPEN_TAG = "memorial-open"
internal const val MEMORIAL_DIALOG_TAG = "memorial-dialog"

/** The way from Attendance to the Memorial held in the week shown. */
@Composable
internal fun MemorialCard(memorial: MemorialOfYear, enabled: Boolean, opening: Boolean, onOpen: () -> Unit) {
    AppCard {
        Text(
            "Memorial ${memorial.year}",
            style = MaterialTheme.typography.titleMedium,
            modifier = Modifier.semantics { heading() },
        )
        memorial.date?.let { AttendanceNote(friendlyDate(it)) }
        OutlinedButton(
            onClick = onOpen,
            enabled = enabled && !opening,
            modifier = Modifier
                .fillMaxWidth()
                .heightIn(min = Dimens.minTouchTarget)
                .testTag(MEMORIAL_OPEN_TAG),
        ) {
            Text(if (opening) "Opening…" else "Memorial attendance")
        }
    }
}

/**
 * What clearing every count removes. A hall attendant is not told the partakers, and WordPress keeps
 * the record when there are any, so an attendant is promised only that their own counts go.
 */
internal fun memorialClearText(memorial: MemorialAttendance): String =
    if (memorial.partakersShown || memorial.canWritePartakers) {
        "All counts are empty. Clearing removes the saved Memorial ${memorial.year} record."
    } else {
        "All counts are empty. Clearing removes the saved attendance for the Memorial ${memorial.year}."
    }

/**
 * Attendance and partakers at one year's Memorial, apart from the midweek and weekend meetings.
 * Whoever has more than an attendant's access also sees the earlier years and the partakers, whose
 * number only the Coordinator and the Secretary enter.
 */
@Composable
internal fun MemorialAttendanceDialog(
    memorial: MemorialAttendance,
    canWrite: Boolean,
    saving: Boolean,
    error: String?,
    onDismiss: () -> Unit,
    onSave: (MemorialCounts) -> Unit,
) {
    val shown = memorial.counts
    var date by rememberSaveable(memorial.year) { mutableStateOf(shown.date) }
    var inPerson by rememberSaveable(memorial.year) { mutableStateOf(shown.inPersonAttendance?.toString().orEmpty()) }
    var online by rememberSaveable(memorial.year) { mutableStateOf(shown.onlineAttendance?.toString().orEmpty()) }
    var partakers by rememberSaveable(memorial.year) { mutableStateOf(shown.partakers?.toString().orEmpty()) }
    var problem by rememberSaveable(memorial.year) { mutableStateOf<String?>(null) }
    var confirmingClear by rememberSaveable(memorial.year) { mutableStateOf(false) }
    var failedTries by remember { mutableIntStateOf(0) }
    val enabled = canWrite && !saving
    val entered = MemorialCounts(
        date = date,
        inPersonAttendance = inPerson.toIntOrNull(),
        onlineAttendance = online.toIntOrNull(),
        partakers = if (memorial.canWritePartakers) partakers.toIntOrNull() else shown.partakers,
    )
    val isClearing = canWrite && memorialIsClearing(entered, shown)

    FormAlertDialog(
        onDismissRequest = { if (!saving) onDismiss() },
        modifier = Modifier.testTag(MEMORIAL_DIALOG_TAG),
        // A tap outside never throws away what was typed.
        dismissOnClickOutside = entered == shown,
        title = { Text("Memorial attendance ${memorial.year}") },
        text = {
            ScrollingDialogBody(problem = problem ?: error, problemTitle = "Not saved", tries = failedTries) {
                if (memorial.dateFromEvent) {
                    Text(friendlyDate(shown.date.orEmpty()), style = MaterialTheme.typography.bodyLarge)
                } else {
                    val latest = memorialLatestDate(memorial)
                    MeetingDateField(
                        label = "Date",
                        date = date?.let(::parseScheduleDateOrNull),
                        earliest = LocalDate.of(memorial.year, 1, 1),
                        latest = latest,
                        enabled = enabled,
                        initial = minOf(latest, LocalDate.of(memorial.year, 4, 1)),
                    ) { date = it.toString() }
                }
                CountPair { countModifier ->
                    CountField(
                        label = "In person",
                        value = inPerson,
                        enabled = enabled && !memorial.inPersonLocked,
                        onValueChange = { inPerson = it },
                        modifier = countModifier,
                    )
                    CountField(
                        label = "Online",
                        value = online,
                        enabled = enabled && !memorial.onlineLocked,
                        onValueChange = { online = it },
                        modifier = countModifier,
                    )
                }
                entered.attendance?.let { Text("Total: $it", style = MaterialTheme.typography.titleSmall) }
                if (memorial.canWritePartakers) {
                    CountField(
                        label = "Partakers",
                        value = partakers,
                        enabled = enabled,
                        onValueChange = { partakers = it },
                        modifier = Modifier.fillMaxWidth(),
                    )
                } else if (memorial.partakersShown) {
                    Text("Partakers: ${shown.partakers ?: "not recorded"}", style = MaterialTheme.typography.titleSmall)
                    AttendanceNote("Only the Coordinator or Secretary can enter the number of partakers.")
                }
                if (memorial.inPersonLocked || memorial.onlineLocked) {
                    AttendanceNote("You cannot change a number that someone else entered.")
                }
                if (isClearing) {
                    AppCard(
                        containerColor = MaterialTheme.colorScheme.errorContainer,
                        contentColor = MaterialTheme.colorScheme.onErrorContainer,
                        modifier = Modifier.semantics(mergeDescendants = true) {
                            liveRegion = LiveRegionMode.Polite
                        },
                    ) {
                        Row(
                            horizontalArrangement = Arrangement.spacedBy(Dimens.itemSpacing),
                            verticalAlignment = Alignment.Top,
                        ) {
                            Icon(
                                imageVector = AppIcons.Warning,
                                contentDescription = null,
                                tint = MaterialTheme.colorScheme.error,
                                modifier = Modifier.size(Dimens.badgeIconSize),
                            )
                            Text(
                                memorialClearText(memorial),
                                style = MaterialTheme.typography.bodyMedium,
                            )
                        }
                    }
                }
                AttendanceNote(
                    "These figures are kept apart from the midweek and weekend meetings and do not change their averages. " +
                        "Leave a box empty if it was not counted.",
                )
                if (memorial.previous.isNotEmpty()) {
                    SectionHeading("Previous years")
                    memorial.previous.forEach { year ->
                        Text(memorialYearText(year), style = MaterialTheme.typography.bodyMedium)
                    }
                }
            }
        },
        confirmButton = {
            if (canWrite) {
                val submit: () -> Unit = {
                    problem = memorialProblem(entered, shown)
                    if (problem == null) {
                        if (isClearing) confirmingClear = true else onSave(entered)
                    } else {
                        failedTries += 1
                    }
                }
                if (isClearing) {
                    Button(
                        enabled = !saving,
                        colors = ButtonDefaults.buttonColors(
                            containerColor = MaterialTheme.colorScheme.error,
                            contentColor = MaterialTheme.colorScheme.onError,
                        ),
                        onClick = submit,
                    ) {
                        Text(if (saving) "Clearing…" else "Clear record")
                    }
                } else {
                    TextButton(
                        enabled = !saving,
                        onClick = submit,
                    ) {
                        Text(if (saving) "Saving…" else "Save")
                    }
                }
            }
        },
        dismissButton = {
            TextButton(enabled = !saving, onClick = onDismiss) {
                Text(if (canWrite) "Cancel" else "Close")
            }
        },
    )

    if (confirmingClear && isClearing) {
        AlertDialog(
            onDismissRequest = { if (!saving) confirmingClear = false },
            properties = secureDialogProperties(),
            title = {
                SecureDialogWindow()
                Text("Clear Memorial ${memorial.year} record?")
            },
            text = {
                Text(
                    memorialClearText(memorial),
                    style = MaterialTheme.typography.bodyMedium,
                )
            },
            confirmButton = {
                TextButton(
                    enabled = !saving,
                    colors = ButtonDefaults.textButtonColors(contentColor = MaterialTheme.colorScheme.error),
                    onClick = {
                        confirmingClear = false
                        onSave(entered)
                    },
                ) {
                    Text("Clear record")
                }
            },
            dismissButton = {
                TextButton(
                    enabled = !saving,
                    onClick = { confirmingClear = false },
                ) {
                    Text("Keep record")
                }
            },
        )
    }
}

/** The Memorial is counted on its day or later: up to today, or the end of an earlier year. */
internal fun memorialLatestDate(memorial: MemorialAttendance): LocalDate {
    val yearEnd = LocalDate.of(memorial.year, 12, 31)
    val today = parseScheduleDateOrNull(memorial.today) ?: return yearEnd
    return maxOf(LocalDate.of(memorial.year, 1, 1), minOf(yearEnd, today))
}

private val MemorialCounts.hasCount: Boolean
    get() = inPersonAttendance != null || onlineAttendance != null || partakers != null

/** True when clearing every editable count will delete a previously saved Memorial record. */
internal fun memorialIsClearing(entered: MemorialCounts, shown: MemorialCounts): Boolean =
    shown.hasCount && !entered.hasCount

/**
 * What is wrong with the numbers, before WordPress is asked; null when they can be sent. Without a
 * count WordPress keeps nothing, so that is only for clearing the ones that were [shown].
 */
internal fun memorialProblem(entered: MemorialCounts, shown: MemorialCounts): String? {
    val total = entered.attendance ?: 0
    return when {
        !entered.hasCount && !shown.hasCount -> "Enter at least one count."
        entered.hasCount && entered.date == null -> "Choose the date of the Memorial."
        total > MAX_ATTENDANCE_COUNT -> "In person and online together cannot be more than $MAX_ATTENDANCE_COUNT."
        (entered.partakers ?: 0) > total -> "There cannot be more partakers than people who attended."
        else -> null
    }
}

/** What a save did. WordPress's answer decides: a number that somebody else entered meanwhile is [kept]. */
internal fun memorialSavedText(entered: MemorialCounts, kept: MemorialCounts): String =
    if (entered.hasCount || kept.hasCount) "Memorial attendance saved." else "Memorial attendance cleared."

/** "Thursday, 2 April 2026: 149 (128 in person, 21 online), 2 partakers". */
internal fun memorialYearText(year: MemorialCounts): String {
    val parts = listOfNotNull(
        year.inPersonAttendance?.let { "$it in person" },
        year.onlineAttendance?.let { "$it online" },
    )
    val counts = year.attendance?.let { "$it (${parts.joinToString()})" } ?: "attendance not recorded"
    val partakers = when (year.partakers) {
        null -> "partakers not recorded"
        1 -> "1 partaker"
        else -> "${year.partakers} partakers"
    }
    return "${friendlyDate(year.date.orEmpty())}: $counts, $partakers"
}

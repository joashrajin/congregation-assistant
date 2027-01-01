package za.org.congregationassistant.ui.screens

import android.os.SystemClock
import android.view.KeyboardShortcutGroup
import android.view.Menu
import android.view.MotionEvent
import android.view.View
import android.view.ViewParent
import android.view.Window
import android.view.WindowManager
import android.widget.Toast
import androidx.activity.compose.LocalActivity
import androidx.compose.foundation.gestures.detectTapGestures
import androidx.compose.foundation.layout.Arrangement
import androidx.compose.foundation.layout.Box
import androidx.compose.foundation.layout.Column
import androidx.compose.foundation.layout.ExperimentalLayoutApi
import androidx.compose.foundation.layout.Row
import androidx.compose.foundation.layout.Spacer
import androidx.compose.foundation.layout.WindowInsets
import androidx.compose.foundation.layout.displayCutout
import androidx.compose.foundation.layout.fillMaxWidth
import androidx.compose.foundation.layout.heightIn
import androidx.compose.foundation.layout.ime
import androidx.compose.foundation.layout.imeAnimationTarget
import androidx.compose.foundation.layout.padding
import androidx.compose.foundation.layout.safeDrawing
import androidx.compose.foundation.layout.size
import androidx.compose.foundation.layout.systemBars
import androidx.compose.foundation.layout.union
import androidx.compose.foundation.layout.width
import androidx.compose.foundation.rememberScrollState
import androidx.compose.foundation.verticalScroll
import androidx.compose.material3.AlertDialog
import androidx.compose.material3.DatePicker
import androidx.compose.material3.DatePickerDialog
import androidx.compose.material3.ExperimentalMaterial3Api
import androidx.compose.material3.Icon
import androidx.compose.material3.MaterialTheme
import androidx.compose.material3.OutlinedButton
import androidx.compose.material3.SelectableDates
import androidx.compose.material3.Text
import androidx.compose.material3.TextButton
import androidx.compose.material3.rememberDatePickerState
import androidx.compose.runtime.Composable
import androidx.compose.runtime.DisposableEffect
import androidx.compose.runtime.getValue
import androidx.compose.runtime.key
import androidx.compose.runtime.mutableIntStateOf
import androidx.compose.runtime.mutableStateOf
import androidx.compose.runtime.remember
import androidx.compose.runtime.rememberUpdatedState
import androidx.compose.runtime.saveable.rememberSaveable
import androidx.compose.runtime.setValue
import androidx.compose.ui.Alignment
import androidx.compose.ui.Modifier
import androidx.compose.ui.composed
import androidx.compose.ui.input.pointer.pointerInput
import androidx.compose.ui.layout.layout
import androidx.compose.ui.platform.LocalView
import androidx.compose.ui.platform.LocalWindowInfo
import androidx.compose.ui.platform.testTag
import androidx.compose.ui.semantics.heading
import androidx.compose.ui.semantics.semantics
import androidx.compose.ui.unit.Constraints
import androidx.compose.ui.unit.dp
import androidx.compose.ui.window.Dialog
import androidx.compose.ui.window.DialogProperties
import androidx.compose.ui.window.DialogWindowProvider
import androidx.compose.ui.window.SecureFlagPolicy
import androidx.core.view.WindowCompat
import java.time.Instant
import java.time.LocalDate
import java.time.ZoneOffset
import za.org.congregationassistant.isObscuredTouch
import za.org.congregationassistant.ui.theme.AppIcons
import za.org.congregationassistant.ui.theme.Dimens

internal const val DIALOG_OBSCURED_TOUCH_MESSAGE =
    "Touch blocked because another app is covering this dialog. Close the overlay and try again."

internal fun secureDialogProperties(
    usePlatformDefaultWidth: Boolean = true,
    /** False keeps a dialog with typed details open when a tap lands just outside it. */
    dismissOnClickOutside: Boolean = true,
    /** False for a dialog that keeps its own fields above the keyboard: see [formDialogProperties]. */
    decorFitsSystemWindows: Boolean = true,
): DialogProperties = DialogProperties(
    dismissOnClickOutside = dismissOnClickOutside,
    // Screenshots are allowed, including of a dialog.
    securePolicy = SecureFlagPolicy.SecureOff,
    usePlatformDefaultWidth = usePlatformDefaultWidth,
    decorFitsSystemWindows = decorFitsSystemWindows,
)

/**
 * A dialog people type into. It stays put while someone types, and sits above
 * the keyboard. [content] is the dialog's card; give it a list or column that
 * scrolls, as it gets only the room the system bars and the keyboard leave.
 *
 * [keepsSizeWithKeyboard]: for a card with parts that stay in place around its
 * list (a pinned result, a Close row). When the keyboard leaves very little (a
 * phone on its side), such a card keeps the size it had without the keyboard
 * and scrolls instead ([formDialogMaxHeight]); squeezed, its list got almost no
 * height. A card whose one list holds its title, fields and buttons scrolls well
 * squeezed, and stays a single scroller (one inside another skips rows for
 * TalkBack's page scroll).
 *
 * A dialog that fits the system windows leaves the keyboard to Android, which
 * slid the whole dialog up to keep the cursor in sight and slid it again as
 * the cursor moved: Add public talk jumped while someone typed, and its title
 * and buttons went off screen. Android 17 doesn't move or shrink it at all, so
 * the keyboard covered the field. So this dialog's window never moves for the
 * keyboard (Compose sets that, every time the dialog changes) and the dialog
 * keeps itself above the keyboard instead ([formDialogFrame]).
 *
 * The window is as tall as the screen. Compose makes it as tall as the dialog
 * and centres it, and then padding it above the keyboard made a short dialog's
 * window taller, which put more of it under the keyboard: it crept up with each
 * key, and on Android 15 its buttons could stay under the keyboard.
 *
 * [usePlatformDefaultWidth] false: the window is as wide as the screen, and the
 * card is centred in the width the system bars leave. [dismissOnClickOutside]
 * false keeps typed details when a tap lands outside.
 */
@Composable
internal fun FormDialog(
    onDismissRequest: () -> Unit,
    usePlatformDefaultWidth: Boolean = true,
    dismissOnClickOutside: Boolean = true,
    keepsSizeWithKeyboard: Boolean = false,
    content: @Composable () -> Unit,
) {
    // Compose gives the window its own height again when the width setting changes, so a
    // change makes a new window, which is made screen-high in turn.
    key(usePlatformDefaultWidth) {
        Dialog(
            onDismissRequest = onDismissRequest,
            properties = formDialogProperties(dismissOnClickOutside, usePlatformDefaultWidth),
        ) {
            SecureDialogWindow()
            ScreenHighDialogWindow()
            Box(
                modifier = Modifier.formDialogFrame(
                    onTapOutside = onDismissRequest.takeIf { dismissOnClickOutside },
                    fillsWindowWidth = !usePlatformDefaultWidth,
                    keepsSizeWithKeyboard = keepsSizeWithKeyboard,
                ),
            ) {
                content()
            }
        }
    }
}

/**
 * An AlertDialog people type into, whose fields scroll ([ScrollingDialogBody]).
 * Like [FormDialog], it stays put while someone types, and sits above the keyboard.
 * Its title and buttons stay in place around its fields, so when the keyboard
 * leaves very little it keeps its size and scrolls ([FormDialog]'s keepsSizeWithKeyboard).
 *
 * [dismissOnClickOutside] false keeps typed details when a tap lands outside.
 */
@Composable
internal fun FormAlertDialog(
    onDismissRequest: () -> Unit,
    confirmButton: @Composable () -> Unit,
    title: @Composable () -> Unit,
    text: @Composable () -> Unit,
    modifier: Modifier = Modifier,
    dismissButton: @Composable (() -> Unit)? = null,
    dismissOnClickOutside: Boolean = true,
) {
    AlertDialog(
        onDismissRequest = onDismissRequest,
        confirmButton = confirmButton,
        modifier = Modifier.formDialogFrame(
            onTapOutside = onDismissRequest.takeIf { dismissOnClickOutside },
            keepsSizeWithKeyboard = true,
        ).then(modifier),
        dismissButton = dismissButton,
        title = {
            SecureDialogWindow()
            ScreenHighDialogWindow()
            title()
        },
        text = text,
        properties = formDialogProperties(dismissOnClickOutside),
    )
}

/**
 * What a date field's calendar does with the field's date once that date can no longer be
 * picked (it is outside the window, or not selectable). Each field keeps the rule it had before
 * the fields were shared, so OK never changes a date to one the person did not see.
 */
internal enum class OutOfWindowDate {
    /**
     * Not selected: the calendar opens inside the window and OK waits for a day to be tapped, so
     * the field keeps its date unless one is (field service meetings).
     */
    Unselected,

    /** Still selected and opened on, but OK waits for a day that can be picked (pioneer hours). */
    SelectedNotConfirmable,

    /**
     * Still selected and opened on, and OK keeps it, so the form can say what is wrong with it
     * when it is saved (away dates).
     */
    Kept,
}

/** How a date field's calendar opens: the day selected (null for none) and a day of the month shown. */
internal data class DatePickerOpening(val selected: LocalDate?, val shownMonth: LocalDate)

/**
 * How [SecureDatePickerField]'s calendar opens for [date], the field's date. [defaultSelected]
 * stands in for it while none is chosen; [initial] is the month shown when neither is set.
 * [allowed] says which days can be picked.
 */
internal fun datePickerOpening(
    date: LocalDate?,
    earliest: LocalDate,
    latest: LocalDate,
    initial: LocalDate?,
    defaultSelected: LocalDate?,
    outOfWindow: OutOfWindowDate,
    allowed: (LocalDate) -> Boolean,
): DatePickerOpening {
    val chosen = date ?: defaultSelected
    return when (outOfWindow) {
        OutOfWindowDate.Unselected -> DatePickerOpening(
            selected = chosen?.takeIf(allowed),
            shownMonth = (chosen ?: initial ?: earliest).coerceIn(earliest, maxOf(earliest, latest)),
        )
        OutOfWindowDate.SelectedNotConfirmable, OutOfWindowDate.Kept -> DatePickerOpening(
            selected = chosen,
            shownMonth = chosen ?: initial ?: earliest,
        )
    }
}

/** Whether OK can be tapped while the calendar has [selected] selected (null for none). */
internal fun datePickerCanConfirm(
    selected: LocalDate?,
    outOfWindow: OutOfWindowDate,
    allowed: (LocalDate) -> Boolean,
): Boolean = when (outOfWindow) {
    OutOfWindowDate.SelectedNotConfirmable -> selected?.let(allowed) == true
    OutOfWindowDate.Unselected, OutOfWindowDate.Kept -> selected != null
}

/** A date field that opens a secure calendar dialog limited to [earliest]..[latest]. */
@OptIn(ExperimentalMaterial3Api::class)
@Composable
internal fun SecureDatePickerField(
    label: String,
    date: LocalDate?,
    earliest: LocalDate,
    latest: LocalDate,
    enabled: Boolean,
    /** The month the calendar opens on while no date is chosen (the congregation's today, say). */
    initial: LocalDate? = null,
    placeholder: String = "Choose a date",
    labelIsHeading: Boolean = true,
    buttonTestTag: String? = null,
    /** The day selected, and opened on, while no date is chosen; null leaves nothing selected until tapped. */
    defaultSelected: LocalDate? = null,
    /** Which days in the window may be picked. */
    selectable: (LocalDate) -> Boolean = { true },
    /** What the calendar does with [date] once it can no longer be picked. */
    outOfWindow: OutOfWindowDate = OutOfWindowDate.Unselected,
    /** Optional callback to clear a selected date; when provided and [date] is non-null, a secondary Clear button is shown. */
    onClear: (() -> Unit)? = null,
    clearButtonTestTag: String? = null,
    onPick: (LocalDate) -> Unit,
) {
    var picking by rememberSaveable { mutableStateOf(false) }
    Column(verticalArrangement = Arrangement.spacedBy(Dimens.spaceXs)) {
        Text(
            label,
            style = MaterialTheme.typography.titleSmall,
            modifier = if (labelIsHeading) Modifier.semantics { heading() } else Modifier,
        )
        Row(
            modifier = Modifier.fillMaxWidth(),
            horizontalArrangement = Arrangement.spacedBy(Dimens.spaceSm),
            verticalAlignment = Alignment.CenterVertically,
        ) {
            OutlinedButton(
                onClick = { picking = true },
                enabled = enabled,
                modifier = Modifier
                    .weight(1f)
                    .heightIn(min = Dimens.minTouchTarget)
                    .then(if (buttonTestTag != null) Modifier.testTag(buttonTestTag) else Modifier),
            ) {
                Icon(
                    imageVector = AppIcons.CalendarToday,
                    contentDescription = null,
                    modifier = Modifier.size(Dimens.badgeIconSize),
                )
                Spacer(modifier = Modifier.width(Dimens.spaceSm))
                Text(date?.let { friendlyDate(it.toString()) } ?: placeholder)
            }
            if (date != null && onClear != null) {
                OutlinedButton(
                    onClick = onClear,
                    enabled = enabled,
                    modifier = Modifier
                        .heightIn(min = Dimens.minTouchTarget)
                        .then(if (clearButtonTestTag != null) Modifier.testTag(clearButtonTestTag) else Modifier),
                ) {
                    Text("Clear")
                }
            }
        }
    }
    if (picking) {
        val allowed: (LocalDate) -> Boolean = { !it.isBefore(earliest) && !it.isAfter(latest) && selectable(it) }
        val opening = datePickerOpening(date, earliest, latest, initial, defaultSelected, outOfWindow, allowed)
        val maxYear = maxOf(earliest.year, latest.year)
        val pickerState = rememberDatePickerState(
            initialSelectedDateMillis = opening.selected?.toUtcMillis(),
            initialDisplayedMonthMillis = opening.shownMonth.toUtcMillis(),
            yearRange = earliest.year..maxYear,
            selectableDates = object : SelectableDates {
                override fun isSelectableDate(utcTimeMillis: Long): Boolean = allowed(utcTimeMillis.toUtcDate())

                override fun isSelectableYear(year: Int): Boolean = year in earliest.year..maxYear
            },
        )
        DatePickerDialog(
            onDismissRequest = { picking = false },
            properties = secureDialogProperties(usePlatformDefaultWidth = false),
            confirmButton = {
                TextButton(
                    onClick = {
                        pickerState.selectedDateMillis?.toUtcDate()
                            ?.takeIf { datePickerCanConfirm(it, outOfWindow, allowed) }
                            ?.let(onPick)
                        picking = false
                    },
                    enabled = datePickerCanConfirm(pickerState.selectedDateMillis?.toUtcDate(), outOfWindow, allowed),
                ) { Text("OK") }
            },
            dismissButton = { TextButton(onClick = { picking = false }) { Text("Cancel") } },
        ) {
            SecureDialogWindow()
            Column(modifier = Modifier.verticalScroll(rememberScrollState())) {
                DatePicker(state = pickerState, title = { Text(label, modifier = Modifier.padding(start = 24.dp, top = 16.dp)) })
            }
        }
    }
}

/** What [FormDialog] and [FormAlertDialog] ask of their window: never moved or resized for the keyboard by Android. */
internal fun formDialogProperties(
    dismissOnClickOutside: Boolean = true,
    usePlatformDefaultWidth: Boolean = true,
): DialogProperties = secureDialogProperties(
    usePlatformDefaultWidth = usePlatformDefaultWidth,
    dismissOnClickOutside = dismissOnClickOutside,
    decorFitsSystemWindows = false,
)

/**
 * Where a form dialog goes in its screen-high window, from top to bottom (or, in
 * a screen-wide window, from left to right): centred in the space the system
 * bars and the keyboard leave free, and no bigger than that space (its fields
 * scroll). [windowSize] and the result are in pixels from the window's edge.
 */
internal fun formDialogOffset(windowSize: Int, dialogSize: Int, freeStart: Int, freeEnd: Int): Int {
    val free = (windowSize - freeStart - freeEnd).coerceAtLeast(0)
    return freeStart + ((free - dialogSize) / 2).coerceAtLeast(0)
}

/**
 * Where a form dialog's top goes while someone types: where it was ([previousTop]),
 * so it doesn't jump when it gets shorter (a search leaves fewer names) or taller
 * (a field gains a line). It moves up only as far as it must to stay above the
 * keyboard, and never above the free space. In pixels from the window's top.
 */
internal fun formDialogTopWhileTyping(previousTop: Int, windowHeight: Int, dialogHeight: Int, freeTop: Int, freeBottom: Int): Int {
    val lowest = maxOf(freeTop, windowHeight - freeBottom - dialogHeight)
    return previousTop.coerceIn(freeTop, lowest)
}

/** The room a form dialog has when it is placed, in pixels. */
internal data class FormDialogSpace(
    val windowHeight: Int,
    /** Taken at the top by the status bar or a camera cut-out. */
    val freeTop: Int,
    /** Taken at the bottom by the navigation bar or the keyboard. */
    val freeBottom: Int,
    /** The keyboard is up, or on its way up or down. */
    val keyboardShown: Boolean,
    /** The keyboard is opening or closing, not just changing its height while it is up. */
    val keyboardOpeningOrClosing: Boolean,
)

/**
 * Where a form dialog's top goes, [dialogHeight] high, given where it was last put
 * ([previousTop], with [previous]'s room) and the room it has [now].
 *
 * While the keyboard stays up its top stays put ([formDialogTopWhileTyping]), also
 * when the keyboard gets taller or shorter (Gboard's top strip, its emoji panel).
 * It is centred in the free space ([formDialogOffset]) when it first shows, as the
 * keyboard opens or closes, and when the window changes (the phone is turned).
 */
internal fun formDialogTop(previousTop: Int, previous: FormDialogSpace?, now: FormDialogSpace, dialogHeight: Int): Int {
    val keepsTop = previous != null &&
        previous.keyboardShown && now.keyboardShown && !now.keyboardOpeningOrClosing &&
        previous.freeTop == now.freeTop && previous.windowHeight == now.windowHeight
    return if (keepsTop) {
        formDialogTopWhileTyping(previousTop, now.windowHeight, dialogHeight, now.freeTop, now.freeBottom)
    } else {
        formDialogOffset(now.windowHeight, dialogHeight, now.freeTop, now.freeBottom)
    }
}

/**
 * How tall a form dialog may be: the free space ([room]), or, while the keyboard leaves
 * less than [shortRoom] (a phone on its side), the space the window has without the
 * keyboard ([roomWithoutKeyboard]). Then the dialog keeps the size it had before the
 * keyboard opened, so nothing in it moves or loses its place, and it scrolls in the free
 * space, keeping the field being typed in in view. Squeezed into the free space instead,
 * a dialog's field could get no height at all.
 *
 * Whether the room is short is decided from [keyboardRoom], the free space worked out
 * from the window's real height. Android measures a dialog window twice per frame, the
 * first time shorter, so deciding from [room] the two measures could disagree near
 * [shortRoom], and the first would lay the dialog out at another height and scroll its
 * lists back each time.
 */
internal fun formDialogMaxHeight(room: Int, keyboardRoom: Int, roomWithoutKeyboard: Int, keyboardShown: Boolean, shortRoom: Int): Int =
    if (keyboardShown && keyboardRoom < shortRoom) maxOf(room, roomWithoutKeyboard) else room

/**
 * What a form dialog's frame remembers of the keyboard from frame to frame, in pixels:
 * its height when it was last [still] (0: it was down), and the [tallest] it has been,
 * or been heading for, since it was last down. Compose's own starting height for a
 * slide isn't used: a back swipe that closes the keyboard leaves it behind, so the next
 * opening looked like a change of height and the dialog wasn't centred above it.
 */
internal data class FormDialogKeyboard(val still: Int = 0, val tallest: Int = 0) {
    /** The keyboard is opening (it slides up from down) or closing, given where it is heading ([target]). */
    fun openingOrClosing(target: Int): Boolean = target == 0 || still == 0

    /**
     * The keyboard height the room is judged from while it is up or sliding: the tallest it
     * has been or is heading for, so the judgement holds for the whole slide (also one cut
     * short on Android 10) and the dialog is never squeezed partway.
     */
    fun heightForRoom(height: Int, target: Int): Int = if (height > 0 || target > 0) maxOf(height, target, tallest) else 0

    /** What to remember once the dialog is placed with the keyboard [height] high, heading for [target]. */
    fun after(height: Int, target: Int): FormDialogKeyboard = FormDialogKeyboard(
        still = if (height == target) height else still,
        tallest = if (height == 0 && target == 0) 0 else maxOf(tallest, height, target),
    )
}

/** Where the frame last put the dialog, and the room it had then. */
private class FormDialogPlacement {
    var space: FormDialogSpace? = null
    var keyboard = FormDialogKeyboard()
    var left = 0
    var top = 0
    var right = 0
    var bottom = 0

    /** How tall the dialog may be laid out ([formDialogMaxHeight]). */
    var maxHeight = Constraints.Infinity

    /** The dialog is taller than the free space and scrolls in it. */
    var scrolls by mutableStateOf(false)

    fun contains(x: Float, y: Float) = x >= left && x < right && y >= top && y < bottom
}

/**
 * Lays the dialog out in its screen-high window ([formDialogOffset]), following
 * the keyboard as it opens and closes, and passes a tap in the empty space around
 * it to [onTapOutside] (null: such a tap does nothing). [fillsWindowWidth]: the
 * window is as wide as the screen, so the dialog is centred across it too.
 *
 * While the keyboard stays up, the dialog's top stays put ([formDialogTop]). With
 * [keepsSizeWithKeyboard], when the keyboard leaves little room, the dialog keeps
 * its size and scrolls in it ([formDialogMaxHeight]).
 */
@OptIn(ExperimentalLayoutApi::class)
private fun Modifier.formDialogFrame(
    onTapOutside: (() -> Unit)?,
    fillsWindowWidth: Boolean = false,
    keepsSizeWithKeyboard: Boolean = false,
): Modifier = composed {
    val free = WindowInsets.safeDrawing
    val withoutKeyboard = WindowInsets.systemBars.union(WindowInsets.displayCutout)
    val screen = LocalWindowInfo.current
    val keyboard = WindowInsets.ime
    val keyboardTo = WindowInsets.imeAnimationTarget
    val tapOutside by rememberUpdatedState(onTapOutside)
    val placed = remember { FormDialogPlacement() }
    val scroll = rememberScrollState()
    pointerInput(Unit) {
        detectTapGestures { at -> if (!placed.contains(at.x, at.y)) tapOutside?.invoke() }
    }.layout { measurable, constraints ->
        // The window is as tall as the screen (ScreenHighDialogWindow), so its height is known.
        val windowHeight = constraints.maxHeight
        // Android measures the window twice per frame, the first time shorter (948, then 1080 px
        // on its side). The window's real height is the same in both. It is state, so a new size
        // measures the dialog again; the activity starts afresh whenever its size changes anyway.
        val realHeight = screen.containerSize.height.takeIf { it > 0 } ?: windowHeight
        val top = free.getTop(this)
        val bottom = free.getBottom(this)
        val room = (windowHeight - top - bottom).coerceAtLeast(0)
        val keyboardNow = keyboard.getBottom(this)
        val keyboardTarget = keyboardTo.getBottom(this)
        // While the keyboard is up or slides, the room is judged from the tallest it has been or
        // is heading for. Judged from its height in each frame, the dialog was squeezed while the
        // keyboard was still low, then given its full size again once it was high, and its lists
        // lost their places.
        val keyboardHeight = placed.keyboard.heightForRoom(keyboardNow, keyboardTarget)
        placed.maxHeight = formDialogMaxHeight(
            room = room,
            keyboardRoom = (realHeight - top - maxOf(bottom, keyboardHeight)).coerceAtLeast(0),
            roomWithoutKeyboard = (realHeight - top - withoutKeyboard.getBottom(this)).coerceAtLeast(0),
            keyboardShown = keepsSizeWithKeyboard && keyboardHeight > 0,
            shortRoom = (FORM_DIALOG_SHORT_ROOM * fontScale.coerceIn(1f, 1.5f)).roundToPx(),
        )
        val scrolls = placed.maxHeight > room
        val windowWidth = if (fillsWindowWidth && constraints.hasBoundedWidth) constraints.maxWidth else null
        val left = if (windowWidth == null) 0 else free.getLeft(this, layoutDirection)
        val right = if (windowWidth == null) 0 else free.getRight(this, layoutDirection)
        val dialog = measurable.measure(
            if (windowWidth == null) {
                constraints.copy(minHeight = 0, maxHeight = room)
            } else {
                Constraints(maxWidth = (windowWidth - left - right).coerceAtLeast(0), maxHeight = room)
            },
        )
        val width = windowWidth ?: dialog.width
        val x = if (windowWidth == null) 0 else formDialogOffset(windowWidth, dialog.width, left, right)
        val space = FormDialogSpace(
            windowHeight = windowHeight,
            freeTop = top,
            freeBottom = bottom,
            keyboardShown = keyboardNow > 0,
            keyboardOpeningOrClosing = placed.keyboard.openingOrClosing(keyboardTarget),
        )
        layout(width, windowHeight) {
            // Decided here, not while measuring: Android may measure the window more than once,
            // at different heights, before it places the dialog once. Kept while measuring,
            // whether it scrolls could flip with each measure and lay the dialog out forever.
            placed.scrolls = scrolls
            val y = formDialogTop(placed.top, placed.space, space, dialog.height)
            placed.space = space
            placed.keyboard = placed.keyboard.after(keyboardNow, keyboardTarget)
            placed.left = x
            placed.top = y
            placed.right = x + dialog.width
            placed.bottom = y + dialog.height
            dialog.place(x, y)
        }
    }.verticalScroll(scroll, enabled = placed.scrolls).layout { measurable, constraints ->
        // The scrolling part leaves the height open; the dialog gets what the frame chose.
        val dialog = measurable.measure(constraints.copy(maxHeight = placed.maxHeight))
        layout(dialog.width, dialog.height) { dialog.place(0, 0) }
    }
}

/**
 * Less free space than this, with the keyboard up, and a form dialog scrolls instead
 * of shrinking ([formDialogMaxHeight]): about a title, a field and the buttons, so
 * more with larger text. A phone held upright usually leaves more.
 */
private val FORM_DIALOG_SHORT_ROOM = 240.dp

/**
 * Makes a form dialog's window as tall as the screen, once, keeping the width
 * Compose chose. Compose sets the height again only when the dialog's width
 * setting changes, and [FormDialog] makes a new window then.
 */
@Composable
private fun ScreenHighDialogWindow() {
    val view = LocalView.current
    DisposableEffect(view) {
        view.findDialogWindow()?.let { window ->
            window.setLayout(window.attributes.width, WindowManager.LayoutParams.MATCH_PARENT)
        }
        onDispose {}
    }
}

/**
 * How many of the app's dialogs are showing. Every dialog calls
 * [SecureDialogWindow] (a unit test checks), so this counts them all, including
 * ones a screen keeps to itself; Android's notification dialog waits while any
 * is open, so a tap meant for one never lands on the other.
 */
internal object OpenAppDialogs {
    var count by mutableIntStateOf(0)
        private set

    internal fun opened() {
        count += 1
    }

    internal fun closed() {
        if (count > 0) count -= 1
    }
}

/**
 * Apply the Activity's overlay posture to a Compose dialog's separate Window.
 * This effect hides overlay windows and drops touches that arrive while another
 * app's window covers the dialog, wholly or in part, before they reach any
 * control. Screenshots are allowed. While it is there, the dialog counts as
 * open ([OpenAppDialogs]), and the status bar's icons keep the colour they have
 * on the screen behind it.
 *
 * Call it once, inside the dialog's content.
 */
@Composable
internal fun SecureDialogWindow() {
    val inputView = LocalView.current
    val screenWindow = LocalActivity.current?.window
    DisposableEffect(inputView) {
        val window = requireNotNull(inputView.findDialogWindow()) {
            "The secure dialog window is unavailable."
        }
        OpenAppDialogs.opened()
        // The dialog's own window has the theme's dark icons, which can't be seen on the Overview's navy.
        screenWindow?.let {
            WindowCompat.getInsetsController(window, inputView).isAppearanceLightStatusBars =
                WindowCompat.getInsetsController(it, it.decorView).isAppearanceLightStatusBars
        }
        // Overlay hiding needs Android 12+. On 10-11 the obscured-touch
        // check below remains the compensating control.
        if (android.os.Build.VERSION.SDK_INT >= android.os.Build.VERSION_CODES.S) {
            window.setHideOverlayWindows(true)
        }

        window.decorView.filterTouchesWhenObscured = true
        val excludeContentCapture =
            android.os.Build.VERSION.SDK_INT >= android.os.Build.VERSION_CODES.R
        val dialogRoot = inputView.findDialogWindowProvider() as? View
        dialogRoot?.apply {
            filterTouchesWhenObscured = true
            importantForAutofill = View.IMPORTANT_FOR_AUTOFILL_NO_EXCLUDE_DESCENDANTS
            if (excludeContentCapture) {
                importantForContentCapture =
                    View.IMPORTANT_FOR_CONTENT_CAPTURE_NO_EXCLUDE_DESCENDANTS
            }
        }
        inputView.apply {
            importantForAutofill = View.IMPORTANT_FOR_AUTOFILL_NO_EXCLUDE_DESCENDANTS
            if (excludeContentCapture) {
                importantForContentCapture =
                    View.IMPORTANT_FOR_CONTENT_CAPTURE_NO_EXCLUDE_DESCENDANTS
            }
        }
        var lastNoticeAt = 0L
        val blocker = ObscuredTouchBlocker(window.callback) {
            val now = SystemClock.elapsedRealtime()
            if (now - lastNoticeAt >= OBSCURED_TOUCH_NOTICE_INTERVAL_MS) {
                lastNoticeAt = now
                Toast.makeText(
                    inputView.context,
                    DIALOG_OBSCURED_TOUCH_MESSAGE,
                    Toast.LENGTH_LONG,
                ).show()
                @Suppress("DEPRECATION")
                inputView.announceForAccessibility(DIALOG_OBSCURED_TOUCH_MESSAGE)
            }
        }
        window.callback = blocker

        onDispose {
            OpenAppDialogs.closed()
            // Only undo this effect's own wrapper; anything set after it stays.
            if (window.callback === blocker) {
                window.callback = blocker.wrapped
            }
        }
    }
}

private const val OBSCURED_TOUCH_NOTICE_INTERVAL_MS = 2_000L

/**
 * Stands in front of a dialog window's own event handling and drops every touch
 * that Android marks as made while another app's window covered the dialog,
 * wholly or in part. [onBlockedPress] runs when such a touch starts.
 *
 * The check has to sit here, on the window. Compose's root view handles touches
 * without asking a touch listener or the view's own obscured-touch filter, so a
 * check placed on that view never runs.
 */
internal class ObscuredTouchBlocker(
    val wrapped: Window.Callback,
    private val onBlockedPress: () -> Unit,
) : Window.Callback by wrapped {
    override fun dispatchTouchEvent(event: MotionEvent): Boolean {
        if (!isObscuredTouch(flags = event.flags, supportsPartialObscuring = true)) {
            return wrapped.dispatchTouchEvent(event)
        }
        if (event.actionMasked == MotionEvent.ACTION_DOWN) {
            onBlockedPress()
        } else if (event.actionMasked != MotionEvent.ACTION_CANCEL) {
            // A fresh event without the obscured flags, which the decor view's
            // filterTouchesWhenObscured would otherwise drop as well.
            val cancel = MotionEvent.obtain(
                event.downTime,
                event.eventTime,
                MotionEvent.ACTION_CANCEL,
                event.x,
                event.y,
                0,
            )
            try {
                wrapped.dispatchTouchEvent(cancel)
            } finally {
                cancel.recycle()
            }
        }
        return true
    }

    // Java default methods are not passed on by `by`, so these two are by hand.
    override fun onProvideKeyboardShortcuts(
        data: MutableList<KeyboardShortcutGroup>?,
        menu: Menu?,
        deviceId: Int,
    ) = wrapped.onProvideKeyboardShortcuts(data, menu, deviceId)

    override fun onPointerCaptureChanged(hasCapture: Boolean) =
        wrapped.onPointerCaptureChanged(hasCapture)
}

private fun View.findDialogWindowProvider(): DialogWindowProvider? {
    if (this is DialogWindowProvider) return this
    var current: ViewParent? = parent
    while (current != null) {
        if (current is DialogWindowProvider) return current
        current = current.parent
    }
    return null
}

private fun View.findDialogWindow(): Window? =
    findDialogWindowProvider()?.window

private fun LocalDate.toUtcMillis(): Long = atStartOfDay(ZoneOffset.UTC).toInstant().toEpochMilli()

private fun Long.toUtcDate(): LocalDate = Instant.ofEpochMilli(this).atZone(ZoneOffset.UTC).toLocalDate()

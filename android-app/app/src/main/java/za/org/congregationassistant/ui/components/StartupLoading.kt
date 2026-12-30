package za.org.congregationassistant.ui.components

import androidx.compose.animation.AnimatedContent
import androidx.compose.animation.ContentTransform
import androidx.compose.animation.EnterExitState
import androidx.compose.animation.EnterTransition
import androidx.compose.animation.ExitTransition
import androidx.compose.animation.core.Animatable
import androidx.compose.animation.core.FastOutSlowInEasing
import androidx.compose.animation.core.LinearEasing
import androidx.compose.animation.core.LinearOutSlowInEasing
import androidx.compose.animation.core.RepeatMode
import androidx.compose.animation.core.animateFloat
import androidx.compose.animation.core.infiniteRepeatable
import androidx.compose.animation.core.rememberInfiniteTransition
import androidx.compose.animation.core.animateFloatAsState
import androidx.compose.animation.core.snap
import androidx.compose.animation.core.tween
import androidx.compose.animation.fadeIn
import androidx.compose.animation.fadeOut
import androidx.compose.animation.togetherWith
import androidx.compose.foundation.layout.Arrangement
import androidx.compose.foundation.layout.Column
import androidx.compose.foundation.layout.WindowInsets
import androidx.compose.foundation.layout.safeDrawing
import androidx.compose.foundation.layout.windowInsetsPadding
import androidx.compose.foundation.layout.Spacer
import androidx.compose.foundation.layout.fillMaxSize
import androidx.compose.foundation.layout.height
import androidx.compose.foundation.layout.padding
import androidx.compose.foundation.layout.size
import androidx.compose.foundation.layout.width
import androidx.compose.foundation.rememberScrollState
import androidx.compose.foundation.verticalScroll
import androidx.compose.material3.LinearProgressIndicator
import androidx.compose.material3.MaterialTheme
import androidx.compose.material3.Surface
import androidx.compose.material3.Text
import androidx.compose.runtime.Composable
import androidx.compose.runtime.LaunchedEffect
import androidx.compose.runtime.staticCompositionLocalOf
import androidx.compose.runtime.SideEffect
import androidx.compose.runtime.getValue
import androidx.compose.runtime.mutableStateOf
import androidx.compose.runtime.remember
import androidx.compose.runtime.rememberCoroutineScope
import androidx.compose.runtime.setValue
import kotlinx.coroutines.delay
import androidx.compose.ui.Alignment
import androidx.compose.ui.Modifier
import androidx.compose.ui.MotionDurationScale
import androidx.compose.ui.draw.drawWithCache
import androidx.compose.ui.geometry.Offset
import androidx.compose.ui.geometry.Size
import androidx.compose.ui.geometry.center
import androidx.compose.ui.graphics.Brush
import androidx.compose.ui.graphics.Color
import androidx.compose.ui.graphics.StrokeCap
import androidx.compose.ui.semantics.ProgressBarRangeInfo
import androidx.compose.ui.semantics.progressBarRangeInfo
import androidx.compose.ui.semantics.semantics
import androidx.compose.ui.graphics.drawscope.Stroke
import androidx.compose.ui.graphics.drawscope.rotate
import androidx.compose.ui.graphics.drawscope.scale
import androidx.compose.ui.graphics.drawscope.translate
import androidx.compose.ui.graphics.painter.Painter
import androidx.compose.ui.platform.testTag
import androidx.compose.ui.res.painterResource
import androidx.compose.ui.text.style.TextAlign
import androidx.compose.ui.unit.dp
import za.org.congregationassistant.R
import za.org.congregationassistant.ui.theme.Dimens

/*
 * The first load after the app opens: the app's own mark, breathing gently inside a soft ring
 * that an arc circles, above the screen's loading line. A start screen shows it while that load
 * has nothing to show. Once the mark has appeared it stays for one full turn of the arc, even if
 * the answer arrives sooner, so a fast open doesn't cut the arc off, and it stays longer while
 * the answer is still on its way. A copy saved on the phone still replaces the plain line at
 * once: the mark never starts, so that wait doesn't hold the screen back. A thin bar under the
 * line shows how far that load has got: the connection, the saved copy, then the schedule and
 * the phone's own assignments, and it fills when the screen is ready. With Android's
 * animations off the mark stands still, the bar does not move on its own, and a ready screen
 * shows at once.
 */

internal const val STARTUP_LOADING_TAG = "startup-loading"
internal const val STARTUP_MARK_TAG = "startup-loading-mark"
internal const val STARTUP_PROGRESS_TAG = "startup-progress"
internal const val OPENING_LOADING_TAG = "opening-loading"

/** The first load's progress, provided around the start screens. */
internal val LocalStartupMeter = staticCompositionLocalOf { StartupMeter() }

/** Shown while the connection itself is still being read. */
internal const val STARTUP_STATUS_CONNECTION = "Checking the connection…"

/** Shown while the copy saved on this phone is still being read. */
internal const val STARTUP_STATUS_SAVED_COPY = "Checking the saved copy…"

/** How the start-up mark moves. */
internal enum class StartupMotion {
    /** It breathes, and an arc circles it. */
    ANIMATED,

    /** Android's animations are off: the mark and its ring, standing still. */
    STILL,
}

/**
 * Android's animator duration scale is 0 when animations are turned off, in Developer options
 * or with Accessibility's "Remove animations"; the start-up mark then stands still.
 */
internal fun startupMotion(animatorDurationScale: Float): StartupMotion =
    if (animatorDurationScale > 0f) StartupMotion.ANIMATED else StartupMotion.STILL

/**
 * The mark's motion as Android's animation setting is now. Compose follows that setting for every
 * animation (its MotionDurationScale), so the mark changes with it, even while it shows.
 */
@Composable
internal fun currentStartupMotion(): StartupMotion {
    val scale = rememberCoroutineScope().coroutineContext[MotionDurationScale]
    return startupMotion(scale?.scaleFactor ?: 1f)
}

/** Where the app's first load is, for a start screen. */
enum class StartupPhase {
    /** No first load is running: screens show as they are. */
    NONE,

    /** The first load runs and the copy saved on this phone is still being read. */
    READING_SAVED_COPY,

    /** The first load runs, and nothing saved on the phone is coming meanwhile. */
    LOADING,
}

/**
 * From the app's state: its first load ([startupLoad]), its saved copy ([savedCopyPending]), and
 * whether a start screen has already shown its own content during that load ([screenShown]): once
 * one has, screens keep showing theirs.
 */
internal fun startupPhase(startupLoad: Boolean, savedCopyPending: Boolean, screenShown: Boolean): StartupPhase =
    when {
        !startupLoad || screenShown -> StartupPhase.NONE
        savedCopyPending -> StartupPhase.READING_SAVED_COPY
        else -> StartupPhase.LOADING
    }

/** What a start screen shows during the app's first load. */
internal enum class StartupView {
    /** The loading line, with the mark's place kept empty while the saved copy is read. */
    WAITING,

    /** The mark and the loading line. */
    MARK,

    /** The screen itself. */
    SCREEN,
}

/**
 * The screen as soon as it has anything to show. From then on the app's phase is NONE (see
 * [startupPhase]), so a card that goes away later in the load never brings the mark back.
 */
internal fun startupView(phase: StartupPhase, nothingToShow: Boolean): StartupView = when {
    phase == StartupPhase.NONE || !nothingToShow -> StartupView.SCREEN
    phase == StartupPhase.READING_SAVED_COPY -> StartupView.WAITING
    else -> StartupView.MARK
}

/**
 * Only the mark fades into the screen. A saved copy that replaces the plain line appears at once,
 * as it did before the mark existed, and the mark appears above a line that stays where it is.
 */
internal fun startupHandOff(from: StartupView, to: StartupView): ContentTransform =
    if (from == StartupView.MARK && to == StartupView.SCREEN) {
        fadeIn(tween(STARTUP_HAND_OFF_IN_MILLIS)) togetherWith fadeOut(tween(STARTUP_HAND_OFF_OUT_MILLIS))
    } else {
        EnterTransition.None togetherWith ExitTransition.None
    }

/**
 * What a start screen shows while the mark is being held for its minimum time.
 * [holdingMinimum] is true only after the mark has appeared, until one turn of the arc has
 * passed, and only while animations are on. A screen that becomes ready in that time keeps the
 * mark; anything else, including a saved copy that arrives before the mark, shows as asked.
 */
internal fun heldStartupView(requested: StartupView, holdingMinimum: Boolean): StartupView =
    if (holdingMinimum && requested == StartupView.SCREEN) StartupView.MARK else requested

/**
 * How far the app's first load has got. [scheduleApplies] and [assignmentsApply] are the pieces
 * this phone's load actually asks for. The connection is ready once a session could be read;
 * the saved copy is settled once that read has finished (or there was nothing to read).
 */
internal data class StartupMeter(
    val connectionReady: Boolean = false,
    val savedCopySettled: Boolean = false,
    val scheduleApplies: Boolean = false,
    val scheduleSettled: Boolean = false,
    val assignmentsApply: Boolean = false,
    val assignmentsSettled: Boolean = false,
)

/**
 * The meter as a new start-up load begins: the connection has been read, and the saved copy is
 * settled only if it is not being read now. Nothing carries over from an earlier load in this run.
 */
internal fun startupMeterAtLoadStart(
    savedCopyPending: Boolean,
    scheduleApplies: Boolean,
    assignmentsApply: Boolean,
): StartupMeter = StartupMeter(
    connectionReady = true,
    savedCopySettled = !savedCopyPending,
    scheduleApplies = scheduleApplies,
    assignmentsApply = assignmentsApply,
)

/**
 * What the start-up bar shows. [fraction] is null when the load has no measurable stage yet
 * (the connection is still being read) or the named stages are finished and only the rest of
 * the load is left: the bar then runs indeterminate. It is 1 once the screen's own content is
 * ready and the mark is only still up for its minimum time. [share] is the part of the load
 * already done, which the bar keeps while [fraction] is null, so it never runs backwards.
 */
internal data class StartupProgress(val fraction: Float?, val status: String?, val share: Float = fraction ?: 0f)

/** Share of the first load the named stages account for. The last share waits for the screen. */
internal fun startupMeterFraction(meter: StartupMeter): Float {
    var total = 3
    var done = 0
    if (meter.connectionReady) done += 1
    if (meter.savedCopySettled) done += 1
    if (meter.scheduleApplies) {
        total += 2
        if (meter.scheduleSettled) done += 2
    }
    if (meter.assignmentsApply) {
        total += 2
        if (meter.assignmentsSettled) done += 2
    }
    return (done.toFloat() / total).coerceIn(0f, 1f)
}

/**
 * The bar for [meter]. [contentReady] means the start screen already has something to show and
 * is only waiting out the mark's minimum time.
 */
internal fun startupDisplayProgress(meter: StartupMeter, contentReady: Boolean): StartupProgress {
    if (contentReady) return StartupProgress(fraction = 1f, status = null)
    if (!meter.connectionReady) return StartupProgress(fraction = null, status = STARTUP_STATUS_CONNECTION)
    val fraction = startupMeterFraction(meter)
    if (!meter.savedCopySettled) return StartupProgress(fraction, STARTUP_STATUS_SAVED_COPY)
    val namedStillRunning =
        meter.scheduleApplies && !meter.scheduleSettled || meter.assignmentsApply && !meter.assignmentsSettled
    return if (namedStillRunning) {
        StartupProgress(fraction, status = null)
    } else {
        // Schedule and assignments have answered, or this phone asked for neither. Whatever
        // else the load still waits for has no stage of its own; the bar keeps what is done.
        StartupProgress(fraction = null, status = null, share = fraction)
    }
}

/** What the app shows as it opens, while it reads the connection saved on the phone. */
internal enum class OpeningView {
    /** The first moments: the plain background, so a quick read flashes nothing. */
    BLANK,

    /** The mark and "Checking the connection…", once the read has taken a moment. */
    LOADING,

    /** The app itself: the locked, pairing or connected screens. */
    APP,
}

/** [reading]: the connection is still being read. [revealed]: the start-up view has appeared. */
internal fun openingView(reading: Boolean, revealed: Boolean): OpeningView = when {
    !reading -> OpeningView.APP
    revealed -> OpeningView.LOADING
    else -> OpeningView.BLANK
}

/**
 * The app as it opens. Reading the connection can take seconds on a cold start (Android's Keystore),
 * and nothing of the app can show before it. MainActivity keeps the first frame back meanwhile, so
 * Android's own start-up screen with the app's icon stays up (Android 12 and later). If the read
 * takes longer than [startupConnectionRevealMillis], this shows the mark with "Checking the connection…"; before that, only the plain background. The
 * moment the connection has been read the app shows: it fades in over that view, or appears at
 * once after a quick read. It is not held for a turn of the arc: a start screen with nothing to
 * show yet carries the mark on itself ([StartupGate]), and one with a saved copy should show it
 * straight away.
 *
 * [revealed] comes from the view model's one clock ([AppViewModel.openingRevealed]), which also ends
 * MainActivity's first-frame hold, so the icon screen hands over to the start-up view with no gap.
 */
@Composable
internal fun OpeningGate(reading: Boolean, revealed: Boolean, content: @Composable () -> Unit) {
    AnimatedContent(
        targetState = openingView(reading = reading, revealed = revealed),
        modifier = Modifier.fillMaxSize(),
        transitionSpec = {
            when {
                initialState == OpeningView.BLANK && targetState == OpeningView.LOADING ->
                    fadeIn(tween(STARTUP_APPEAR_MILLIS)) togetherWith ExitTransition.None
                initialState == OpeningView.LOADING && targetState == OpeningView.APP ->
                    startupHandOff(StartupView.MARK, StartupView.SCREEN)
                else -> EnterTransition.None togetherWith ExitTransition.None
            }
        },
        label = "opening-gate",
    ) { shown ->
        when (shown) {
            OpeningView.APP -> content()
            OpeningView.BLANK -> Surface(modifier = Modifier.fillMaxSize(), color = MaterialTheme.colorScheme.background) {}
            OpeningView.LOADING -> ConnectionCheckLoading()
        }
    }
}

/** The mark with "Checking the connection…", while nothing of the connection may show yet. */
@Composable
internal fun ConnectionCheckLoading() {
    Surface(
        modifier = Modifier.fillMaxSize().testTag(OPENING_LOADING_TAG),
        color = MaterialTheme.colorScheme.background,
    ) {
        StartupLoading(
            message = STARTUP_STATUS_CONNECTION,
            modifier = Modifier.windowInsetsPadding(WindowInsets.safeDrawing),
            progress = StartupProgress(fraction = null, status = STARTUP_STATUS_CONNECTION),
        )
    }
}

/**
 * A start screen during the app's first load: the start-up animation while it has nothing to
 * show ([nothingToShow]), then [content] for good. The app keeps "for good" across a rotation or
 * a trip to another screen: the gate tells it when its content shows ([onScreenShown]), and the
 * phase it gets is NONE from then on.
 *
 * Once the mark has appeared with animations on, it stays for one turn of the arc
 * ([STARTUP_MIN_DISPLAY_MILLIS]) even if [content] is ready sooner, so a fast answer doesn't cut
 * the arc off. It stays longer while there is still nothing to show. A saved copy that arrives
 * before the mark appears is not held. With Android's animations off there is nothing to play
 * out, so a ready screen shows at once.
 */
@Composable
internal fun StartupGate(
    phase: StartupPhase,
    nothingToShow: Boolean,
    message: String,
    modifier: Modifier = Modifier,
    onScreenShown: () -> Unit = {},
    content: @Composable () -> Unit,
) {
    val requested = startupView(phase, nothingToShow)
    val progress = startupDisplayProgress(LocalStartupMeter.current, contentReady = requested == StartupView.SCREEN)
    val motion = currentStartupMotion()
    // Armed when the mark appears, and cleared one turn of the arc later. The timer is keyed
    // only on [holding], so the answer arriving does not cancel the rest of that turn.
    var holding by remember { mutableStateOf(false) }
    LaunchedEffect(requested, motion) {
        if (motion != StartupMotion.ANIMATED) {
            holding = false
            return@LaunchedEffect
        }
        if (requested == StartupView.MARK && !holding) holding = true
    }
    LaunchedEffect(holding) {
        if (!holding) return@LaunchedEffect
        delay(STARTUP_MIN_DISPLAY_MILLIS.toLong())
        holding = false
    }
    val view = heldStartupView(
        requested = requested,
        holdingMinimum = holding && motion == StartupMotion.ANIMATED,
    )
    if (view == StartupView.SCREEN && phase != StartupPhase.NONE) {
        SideEffect { onScreenShown() }
    }
    AnimatedContent(
        targetState = view,
        modifier = modifier.fillMaxSize(),
        transitionSpec = { startupHandOff(initialState, targetState) },
        // The plain line and the mark are one layout, so the line stays put as the mark appears.
        contentKey = { it == StartupView.SCREEN },
        label = "startup-gate",
    ) { shown ->
        when {
            shown == StartupView.SCREEN -> content()
            // The plain line goes at once, so a saved copy never shares a frame with it.
            shown == StartupView.WAITING && transition.targetState == EnterExitState.PostExit -> Unit
            else -> StartupLoading(
                message = message,
                markVisible = shown == StartupView.MARK,
                progress = progress,
            )
        }
    }
}

/**
 * The mark with [message] under it, in the middle of the space it is given. TalkBack reads only
 * [message]; the mark is decoration. Until [markVisible], the mark's place is kept empty so the
 * line doesn't move when it appears. Large text on a short screen scrolls instead of clipping.
 */
@Composable
internal fun StartupLoading(
    message: String,
    modifier: Modifier = Modifier,
    markVisible: Boolean = true,
    motion: StartupMotion = currentStartupMotion(),
    progress: StartupProgress = StartupProgress(fraction = null, status = null),
) {
    val scroll = rememberScrollState()
    Column(
        modifier = modifier
            .fillMaxSize()
            .testTag(STARTUP_LOADING_TAG)
            // Scrolls only when it doesn't fit. maxValue is Int.MAX_VALUE until the first
            // measure, which is no reason to offer scrolling. The scroll keeps the screen's
            // height as the column's minimum, which centres it when it fits.
            .verticalScroll(scroll, enabled = scroll.maxValue in 1 until Int.MAX_VALUE)
            .padding(horizontal = Dimens.screenPadding, vertical = Dimens.screenPaddingVertical),
        verticalArrangement = Arrangement.spacedBy(Dimens.spaceXl, Alignment.CenterVertically),
        horizontalAlignment = Alignment.CenterHorizontally,
    ) {
        StartupMark(visible = markVisible, motion = motion)
        Column(
            horizontalAlignment = Alignment.CenterHorizontally,
            verticalArrangement = Arrangement.spacedBy(Dimens.spaceSm),
        ) {
            Text(message, style = MaterialTheme.typography.bodyLarge, textAlign = TextAlign.Center)
            progress.status?.takeUnless { it == message }?.let { status ->
                Text(
                    status,
                    style = MaterialTheme.typography.bodySmall,
                    color = MaterialTheme.colorScheme.onSurfaceVariant,
                    textAlign = TextAlign.Center,
                )
            }
            // The text above already says what the bar is for, so TalkBack does not read it twice.
            StartupProgressBar(progress = progress, motion = motion)
        }
    }
}

/**
 * A thin bar under the loading line. Determinate while a stage has a known share of the load,
 * and indeterminate when it does not. With animations off it shows the share done and does not
 * travel. Behind an indeterminate bar it keeps the share done, so a ready screen fills from there.
 */
@Composable
private fun StartupProgressBar(progress: StartupProgress, motion: StartupMotion) {
    val known = progress.fraction
    val animate = motion == StartupMotion.ANIMATED
    val shown by animateFloatAsState(
        targetValue = known ?: progress.share,
        animationSpec = if (animate) tween(450, easing = FastOutSlowInEasing) else snap(),
        label = "startup-progress",
    )
    val indeterminate = known == null && animate
    val semantics = Modifier.semantics {
        // The target share, not the animated one, so the semantics don't change on every frame.
        progressBarRangeInfo = if (known == null) {
            ProgressBarRangeInfo.Indeterminate
        } else {
            ProgressBarRangeInfo(known, 0f..1f)
        }
    }
    val bar = Modifier
        .width(STARTUP_PROGRESS_WIDTH)
        .height(STARTUP_PROGRESS_THICKNESS)
        .testTag(STARTUP_PROGRESS_TAG)
        .then(semantics)
    val color = MaterialTheme.colorScheme.primary
    val track = color.copy(alpha = STARTUP_TRACK_ALPHA)
    if (indeterminate) {
        LinearProgressIndicator(modifier = bar, color = color, trackColor = track, strokeCap = StrokeCap.Round)
    } else {
        LinearProgressIndicator(
            progress = { if (animate) shown else known ?: progress.share },
            modifier = bar,
            color = color,
            trackColor = track,
            strokeCap = StrokeCap.Round,
            gapSize = 0.dp,
        )
    }
}

@Composable
private fun StartupMark(visible: Boolean, motion: StartupMotion) {
    // It fades in only when it appears after the first frame, once the phone has turned out to
    // hold no saved copy. Anywhere else (just connected, a rotation, back from another screen)
    // it is there at once.
    val appear = remember { Animatable(if (visible) 1f else 0f) }
    LaunchedEffect(visible) {
        if (visible) appear.animateTo(1f, tween(STARTUP_APPEAR_MILLIS, easing = LinearOutSlowInEasing))
    }
    if (!visible) {
        Spacer(Modifier.size(STARTUP_MARK_SIZE))
        return
    }
    val icon = painterResource(R.drawable.ic_launcher)
    val ringColor = MaterialTheme.colorScheme.primary
    val mark = Modifier.size(STARTUP_MARK_SIZE).testTag(STARTUP_MARK_TAG)
    when (motion) {
        StartupMotion.STILL -> Spacer(
            mark.startupMark(icon, ringColor, spin = null, breath = { 0f }, appear = { appear.value }),
        )
        StartupMotion.ANIMATED -> {
            val transition = rememberInfiniteTransition(label = "startup-mark")
            val spin = transition.animateFloat(
                initialValue = 0f,
                targetValue = 360f,
                animationSpec = infiniteRepeatable(tween(STARTUP_SPIN_MILLIS, easing = LinearEasing)),
                label = "startup-arc",
            )
            val breath = transition.animateFloat(
                initialValue = 0f,
                targetValue = 1f,
                animationSpec = infiniteRepeatable(
                    tween(STARTUP_BREATH_MILLIS, easing = FastOutSlowInEasing),
                    RepeatMode.Reverse,
                ),
                label = "startup-breath",
            )
            // The animated values are read while drawing, so a frame only redraws the mark.
            Spacer(
                mark.startupMark(
                    icon,
                    ringColor,
                    spin = { spin.value },
                    breath = { breath.value },
                    appear = { appear.value },
                ),
            )
        }
    }
}

/** Where the ring and the disc sit in a mark [sizePx] across. */
internal data class StartupMarkGeometry(val ringRadius: Float, val discRadius: Float)

internal fun startupMarkGeometry(sizePx: Float, ringStrokePx: Float, ringGapPx: Float): StartupMarkGeometry {
    val ringRadius = sizePx / 2f - ringStrokePx / 2f
    return StartupMarkGeometry(
        ringRadius = ringRadius,
        discRadius = (ringRadius - ringStrokePx / 2f - ringGapPx).coerceAtLeast(0f),
    )
}

/**
 * Draws the mark: the app's icon [breath] of the way through its swell (0 at rest), inside a faint
 * ring that an arc circles, [spin] degrees round from the top; no arc when [spin] is null. [appear]
 * fades it all in. Everything but those three values is built once for the mark's size.
 */
private fun Modifier.startupMark(
    icon: Painter,
    ringColor: Color,
    spin: (() -> Float)?,
    breath: () -> Float,
    appear: () -> Float,
): Modifier = drawWithCache {
    val stroke = STARTUP_RING_STROKE.toPx()
    val geometry = startupMarkGeometry(size.minDimension, stroke, STARTUP_RING_GAP.toPx())
    val centre = size.center
    val track = Stroke(width = stroke)
    val arc = Stroke(width = stroke, cap = StrokeCap.Butt)
    val head = STARTUP_ARC_SWEEP / 360f
    val clear = ringColor.copy(alpha = 0f)
    // A tail fading up to a round head, so the arc reads as moving one way; clear again from the
    // head on, so the edge where the tail starts shows no seam.
    val arcBrush = Brush.sweepGradient(0f to clear, head to ringColor, head to clear, center = centre)
    val ringTopLeft = Offset(centre.x - geometry.ringRadius, centre.y - geometry.ringRadius)
    val ringSize = Size(geometry.ringRadius * 2f, geometry.ringRadius * 2f)
    val headCentre = Offset(centre.x + geometry.ringRadius, centre.y)
    // The launcher icon's disc fills LAUNCHER_DISC_UNITS of its LAUNCHER_ICON_UNITS.
    val iconSize = geometry.discRadius * 2f * LAUNCHER_ICON_UNITS / LAUNCHER_DISC_UNITS
    val iconOrigin = Offset(centre.x - iconSize / 2f, centre.y - iconSize / 2f)
    onDrawBehind {
        val alpha = appear()
        drawCircle(ringColor, radius = geometry.ringRadius, center = centre, alpha = STARTUP_TRACK_ALPHA * alpha, style = track)
        spin?.let { degrees ->
            rotate(degrees = degrees() - 90f, pivot = centre) {
                drawArc(
                    brush = arcBrush,
                    startAngle = 0f,
                    sweepAngle = STARTUP_ARC_SWEEP,
                    useCenter = false,
                    topLeft = ringTopLeft,
                    size = ringSize,
                    alpha = alpha,
                    style = arc,
                )
                // The round head, at the arc's front.
                rotate(degrees = STARTUP_ARC_SWEEP, pivot = centre) {
                    drawCircle(ringColor, radius = stroke / 2f, center = headCentre, alpha = alpha)
                }
            }
        }
        scale(scale = 1f + STARTUP_BREATH_SWELL * breath(), pivot = centre) {
            translate(left = iconOrigin.x, top = iconOrigin.y) {
                with(icon) { draw(size = Size(iconSize, iconSize), alpha = alpha) }
            }
        }
    }
}

internal val STARTUP_MARK_SIZE = 96.dp
internal val STARTUP_PROGRESS_WIDTH = 168.dp
internal val STARTUP_PROGRESS_THICKNESS = 4.dp
internal val STARTUP_RING_STROKE = 4.dp
internal val STARTUP_RING_GAP = 8.dp

/** The launcher icon (res/drawable/ic_launcher.xml) is 108 units across; its disc fills 100. */
internal const val LAUNCHER_ICON_UNITS = 108f
internal const val LAUNCHER_DISC_UNITS = 100f

/** How strongly the faint ring shows, as a share of the theme's primary colour. */
internal const val STARTUP_TRACK_ALPHA = 0.16f
private const val STARTUP_ARC_SWEEP = 120f

/** How much larger the mark grows at the top of a breath. */
internal const val STARTUP_BREATH_SWELL = 0.04f

/**
 * One turn of the arc. Once the mark has appeared, a start screen keeps it up at least this long
 * so a fast first load plays that turn out instead of cutting it off. One turn is long enough to
 * read as the loading animation and short enough that a phone which already has its answer is
 * not held on the mark for more than that.
 */
internal const val STARTUP_SPIN_MILLIS = 1_400
internal const val STARTUP_MIN_DISPLAY_MILLIS = STARTUP_SPIN_MILLIS
private const val STARTUP_BREATH_MILLIS = 1_200
internal const val STARTUP_APPEAR_MILLIS = 250

/**
 * How long Android's own start-up screen (the app's icon, Android 12 and later) stays up while the
 * connection is read, before the app's start-up view takes over. A faster read shows the app
 * straight away.
 */
internal const val STARTUP_CONNECTION_REVEAL_MILLIS = 2_000

/** Before Android 12 there is no icon screen, only the plain window, so the start-up view comes sooner. */
internal const val STARTUP_CONNECTION_REVEAL_NO_SPLASH_MILLIS = 300

internal fun startupConnectionRevealMillis(androidSplashScreen: Boolean): Int =
    if (androidSplashScreen) STARTUP_CONNECTION_REVEAL_MILLIS else STARTUP_CONNECTION_REVEAL_NO_SPLASH_MILLIS
private const val STARTUP_HAND_OFF_IN_MILLIS = 250
private const val STARTUP_HAND_OFF_OUT_MILLIS = 150

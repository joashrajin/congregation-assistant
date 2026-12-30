package za.org.congregationassistant.ui.components

import androidx.compose.animation.EnterTransition
import androidx.compose.animation.ExitTransition
import org.junit.Assert.assertEquals
import org.junit.Assert.assertNotEquals
import org.junit.Assert.assertTrue
import org.junit.Test

class StartupLoadingTest {
    @Test
    fun `the mark moves unless Android's animations are off`() {
        assertEquals(StartupMotion.ANIMATED, startupMotion(animatorDurationScale = 1f))
        // Developer options' faster and slower scales still animate.
        assertEquals(StartupMotion.ANIMATED, startupMotion(animatorDurationScale = 0.5f))
        assertEquals(StartupMotion.ANIMATED, startupMotion(animatorDurationScale = 10f))
        // "Remove animations" and "Animation off" set the scale to 0.
        assertEquals(StartupMotion.STILL, startupMotion(animatorDurationScale = 0f))
        // A value Android never stores leaves the mark still rather than moving.
        assertEquals(StartupMotion.STILL, startupMotion(animatorDurationScale = -1f))
        assertEquals(StartupMotion.STILL, startupMotion(animatorDurationScale = Float.NaN))
    }

    @Test
    fun `the phase follows the first load, the phone's saved copy and a screen that has shown`() {
        // A reload, a pull to refresh, or no load at all.
        assertEquals(
            StartupPhase.NONE,
            startupPhase(startupLoad = false, savedCopyPending = false, screenShown = false),
        )
        assertEquals(StartupPhase.NONE, startupPhase(startupLoad = false, savedCopyPending = true, screenShown = false))
        assertEquals(
            StartupPhase.READING_SAVED_COPY,
            startupPhase(startupLoad = true, savedCopyPending = true, screenShown = false),
        )
        assertEquals(
            StartupPhase.LOADING,
            startupPhase(startupLoad = true, savedCopyPending = false, screenShown = false),
        )
        // Once a start screen has shown its own content, a card dismissed later, a rotation or a
        // trip to More keeps the screens as they are.
        assertEquals(StartupPhase.NONE, startupPhase(startupLoad = true, savedCopyPending = false, screenShown = true))
        assertEquals(StartupPhase.NONE, startupPhase(startupLoad = true, savedCopyPending = true, screenShown = true))
    }

    @Test
    fun `a start screen shows the mark only while it has nothing to show`() {
        // Outside the first load a screen is just itself.
        assertEquals(StartupView.SCREEN, startupView(StartupPhase.NONE, nothingToShow = true))
        // While the saved copy is read: the line alone, as the copy may show at once.
        assertEquals(StartupView.WAITING, startupView(StartupPhase.READING_SAVED_COPY, nothingToShow = true))
        assertEquals(StartupView.MARK, startupView(StartupPhase.LOADING, nothingToShow = true))
        // Anything to show (a saved copy, a message, a card) is shown.
        assertEquals(StartupView.SCREEN, startupView(StartupPhase.READING_SAVED_COPY, nothingToShow = false))
        assertEquals(StartupView.SCREEN, startupView(StartupPhase.LOADING, nothingToShow = false))
    }

    @Test
    fun `the start-up bar follows the connection, the saved copy, then the fetches`() {
        val fetching = StartupMeter(
            connectionReady = true,
            savedCopySettled = false,
            scheduleApplies = true,
            assignmentsApply = true,
        )
        // The connection is not read yet: nothing to measure, so the bar waits.
        assertEquals(
            StartupProgress(fraction = null, status = STARTUP_STATUS_CONNECTION),
            startupDisplayProgress(StartupMeter(), contentReady = false),
        )
        // The connection is known and the saved copy is still being read.
        val savedCopy = startupDisplayProgress(fetching, contentReady = false)
        assertEquals(STARTUP_STATUS_SAVED_COPY, savedCopy.status)
        assertEquals(1f / 7f, savedCopy.fraction!!, 0.001f)
        // The copy has been read; the schedule and assignments are still out.
        val schedule = fetching.copy(savedCopySettled = true)
        val loadingSchedule = startupDisplayProgress(schedule, contentReady = false)
        assertEquals(null, loadingSchedule.status)
        assertEquals(2f / 7f, loadingSchedule.fraction!!, 0.001f)
        // The schedule has answered. The assignments have not.
        val afterSchedule = startupDisplayProgress(schedule.copy(scheduleSettled = true), contentReady = false)
        assertEquals(4f / 7f, afterSchedule.fraction!!, 0.001f)
        // Both named fetches have answered, and the load still has other work: no share to show,
        // but the bar keeps what is done rather than emptying.
        val tail = startupDisplayProgress(
            schedule.copy(scheduleSettled = true, assignmentsSettled = true),
            contentReady = false,
        )
        assertEquals(null, tail.fraction)
        assertEquals(null, tail.status)
        assertEquals(6f / 7f, tail.share, 0.001f)
        assertEquals(0f, startupDisplayProgress(StartupMeter(), contentReady = false).share, 0f)
        // The screen is ready and the mark is only still up for its minimum time.
        assertEquals(
            StartupProgress(fraction = 1f, status = null),
            startupDisplayProgress(schedule, contentReady = true),
        )
        // A phone that asks for neither still has a connection and a saved-copy check.
        val neither = StartupMeter(connectionReady = true, savedCopySettled = true)
        assertEquals(2f / 3f, startupMeterFraction(neither), 0.001f)
        assertEquals(null, startupDisplayProgress(neither, contentReady = false).fraction)
        assertEquals(2f / 3f, startupDisplayProgress(neither, contentReady = false).share, 0.001f)
    }

    @Test
    fun `a new start-up load's bar starts from its own saved-copy read`() {
        // The copy is still being read (back from a lock, or a new connection): that stage shows.
        val reading = startupMeterAtLoadStart(savedCopyPending = true, scheduleApplies = true, assignmentsApply = true)
        assertEquals(
            StartupMeter(connectionReady = true, scheduleApplies = true, assignmentsApply = true),
            reading,
        )
        assertEquals(STARTUP_STATUS_SAVED_COPY, startupDisplayProgress(reading, contentReady = false).status)
        // Nothing is being read: that stage is done.
        assertEquals(
            true,
            startupMeterAtLoadStart(savedCopyPending = false, scheduleApplies = false, assignmentsApply = true)
                .savedCopySettled,
        )
    }

    @Test
    fun `a fast answer keeps the mark up for one turn of the arc`() {
        // The minimum is one full turn, so the arc finishes instead of being cut off, and no longer.
        assertEquals(STARTUP_SPIN_MILLIS, STARTUP_MIN_DISPLAY_MILLIS)
        // Still loading: the mark, whether or not its turn has finished.
        assertEquals(StartupView.MARK, heldStartupView(StartupView.MARK, holdingMinimum = true))
        assertEquals(StartupView.MARK, heldStartupView(StartupView.MARK, holdingMinimum = false))
        // The answer arrived before the turn finished: keep the mark.
        assertEquals(StartupView.MARK, heldStartupView(StartupView.SCREEN, holdingMinimum = true))
        // The turn has finished and the answer is in: the screen. A saved copy that arrives
        // before the mark ever appears is the same case, and is not held.
        assertEquals(StartupView.SCREEN, heldStartupView(StartupView.SCREEN, holdingMinimum = false))
        // The plain line, while the saved copy is read, is not the mark.
        assertEquals(StartupView.WAITING, heldStartupView(StartupView.WAITING, holdingMinimum = false))
        assertEquals(StartupView.WAITING, heldStartupView(StartupView.WAITING, holdingMinimum = true))
    }

    @Test
    fun `only the mark fades into the screen`() {
        val fromMark = startupHandOff(StartupView.MARK, StartupView.SCREEN)
        assertNotEquals(EnterTransition.None, fromMark.targetContentEnter)
        assertNotEquals(ExitTransition.None, fromMark.initialContentExit)
        // A saved copy read in a moment replaces the plain line at once, as it always did.
        val fromLine = startupHandOff(StartupView.WAITING, StartupView.SCREEN)
        assertEquals(EnterTransition.None, fromLine.targetContentEnter)
        assertEquals(ExitTransition.None, fromLine.initialContentExit)
        // The mark appears above the line where it stands.
        val markAppears = startupHandOff(StartupView.WAITING, StartupView.MARK)
        assertEquals(EnterTransition.None, markAppears.targetContentEnter)
        assertEquals(ExitTransition.None, markAppears.initialContentExit)
    }

    @Test
    fun `the breathing mark never touches its ring`() {
        // The shipped sizes, in dp; the geometry is the same at any density.
        val stroke = STARTUP_RING_STROKE.value
        val size = STARTUP_MARK_SIZE.value
        val geometry = startupMarkGeometry(sizePx = size, ringStrokePx = stroke, ringGapPx = STARTUP_RING_GAP.value)
        val ringInside = geometry.ringRadius - stroke / 2f
        val largestDisc = geometry.discRadius * (1f + STARTUP_BREATH_SWELL)
        assertTrue("At its largest the disc reaches $largestDisc of $ringInside", largestDisc < ringInside)
        // The ring's outside edge is the mark's own edge, so nothing is clipped.
        assertEquals(size / 2f, geometry.ringRadius + stroke / 2f, 0.001f)
        assertTrue("The disc must have room inside the ring", geometry.discRadius > 0f)
    }

    @Test
    fun `as the app opens it shows its background, then the start-up view, then the app`() {
        // The first moments of the read: only the background, so a quick read flashes nothing.
        assertEquals(OpeningView.BLANK, openingView(reading = true, revealed = false))
        // A read that takes a while shows the mark and "Checking the connection…".
        assertEquals(OpeningView.LOADING, openingView(reading = true, revealed = true))
        // Once read, the app at once, whether or not the view appeared.
        assertEquals(OpeningView.APP, openingView(reading = false, revealed = true))
        assertEquals(OpeningView.APP, openingView(reading = false, revealed = false))
    }

    @Test
    fun `the start-up view waits a moment before it appears as the app opens`() {
        // With Android's icon screen (Android 12 and later) the first frame is held that long;
        // without it, the plain window is all there is, so the start-up view comes sooner.
        assertEquals(STARTUP_CONNECTION_REVEAL_MILLIS, startupConnectionRevealMillis(androidSplashScreen = true))
        assertEquals(STARTUP_CONNECTION_REVEAL_NO_SPLASH_MILLIS, startupConnectionRevealMillis(androidSplashScreen = false))
        assertTrue(STARTUP_CONNECTION_REVEAL_MILLIS in 1..3_000)
        assertTrue(STARTUP_CONNECTION_REVEAL_NO_SPLASH_MILLIS < STARTUP_CONNECTION_REVEAL_MILLIS)
    }
}

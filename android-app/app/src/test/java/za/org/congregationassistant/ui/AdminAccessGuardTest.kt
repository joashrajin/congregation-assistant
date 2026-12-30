package za.org.congregationassistant.ui

import java.util.concurrent.CompletableFuture
import java.util.concurrent.Executors
import java.util.concurrent.TimeUnit
import kotlin.coroutines.CoroutineContext
import kotlinx.coroutines.CoroutineDispatcher
import kotlinx.coroutines.CoroutineScope
import kotlinx.coroutines.Job
import kotlinx.coroutines.SupervisorJob
import kotlinx.coroutines.asCoroutineDispatcher
import kotlinx.coroutines.cancel
import kotlinx.coroutines.launch
import kotlinx.coroutines.runBlocking
import kotlinx.coroutines.withContext
import kotlinx.coroutines.withTimeout
import org.junit.After
import org.junit.Assert.assertEquals
import org.junit.Assert.assertFalse
import org.junit.Assert.assertNull
import org.junit.Assert.assertTrue
import org.junit.Test
import za.org.congregationassistant.data.BackgroundCredentialAccessState
import za.org.congregationassistant.data.BackgroundCredentialAccessState.COMPATIBLE
import za.org.congregationassistant.data.BackgroundCredentialAccessState.REPAIR_REQUIRED
import za.org.congregationassistant.data.DeviceMode

/** The guard on its own: one thread stands in for the main thread, another for the key store's. */
class AdminAccessGuardTest {
    @Volatile
    private var mainThread: Thread? = null
    private val mainExecutor = Executors.newSingleThreadExecutor { Thread(it).also { made -> mainThread = made } }
    private val keyStoreExecutor = Executors.newCachedThreadPool()

    /** As the view model's own: what starts on the main thread runs at once, up to its first wait. */
    private val main = object : CoroutineDispatcher() {
        override fun isDispatchNeeded(context: CoroutineContext) = Thread.currentThread() !== mainThread

        override fun dispatch(context: CoroutineContext, block: Runnable) = mainExecutor.execute(block)
    }
    private val scope = CoroutineScope(SupervisorJob() + main)

    /** What the key store last answered, as the message for it. */
    @Volatile
    private var known: String? = null
    private var connection: String? = "phone-1"

    /** One answer for each time the key store is asked; the asker waits until it is given. */
    private val answers = List(4) { CompletableFuture<BackgroundCredentialAccessState>() }
    private val askedOn = mutableListOf<Thread>()

    /** What happened on the main thread, in order. */
    private val events = mutableListOf<String>()

    private val guard = AdminAccessGuard(
        scope = scope,
        message = { mode -> known.takeIf { mode == DeviceMode.ADMIN } },
        ask = {
            val turn = synchronized(askedOn) { askedOn.apply { add(Thread.currentThread()) }.size - 1 }
            answers[turn].get(10, TimeUnit.SECONDS).also {
                known = ADMIN_CREDENTIAL_REPAIR_MESSAGE.takeIf { _ -> it == REPAIR_REQUIRED }
            }
        },
        connection = { connection },
        clear = { events += "cleared: $it" },
        onGoodAfterAll = { events += "good" },
        keyStoreDispatcher = keyStoreExecutor.asCoroutineDispatcher(),
    )

    @After
    fun stop() {
        scope.cancel()
        mainExecutor.shutdownNow()
        keyStoreExecutor.shutdownNow()
    }

    private fun <T> onMain(block: suspend () -> T): T = runBlocking { withTimeout(10_000) { withContext(main) { block() } } }

    /** Waits until the main thread has nothing left to do and the guard has its answer. */
    private fun settle() =
        waitWhile("The guard is still waiting") { onMain { scope.coroutineContext[Job]!!.children.any { it.isActive } } }

    private fun waitWhile(problem: String, busy: () -> Boolean) {
        val deadline = System.nanoTime() + TimeUnit.SECONDS.toNanos(10)
        while (busy()) {
            check(System.nanoTime() < deadline) { problem }
            Thread.sleep(5)
        }
    }

    @Test
    fun `a good answer stops nothing and asks nothing`() {
        assertFalse(onMain { guard.blocks(DeviceMode.ADMIN) })
        assertFalse(onMain { guard.blocksOnceAsked(DeviceMode.ADMIN) })
        assertNull(onMain { guard.reasonOnceAsked(DeviceMode.ADMIN) })
        known = ADMIN_CREDENTIAL_REPAIR_MESSAGE
        assertFalse(onMain { guard.blocks(DeviceMode.PARTICIPANT) })
        assertFalse(onMain { guard.blocks(null) })
        assertEquals(emptyList<Thread>(), askedOn)
        assertEquals(emptyList<String>(), events)
    }

    @Test
    fun `a tap waits hidden for a second answer off the main thread, then goes on`() {
        known = ADMIN_CREDENTIAL_REPAIR_MESSAGE

        // The main thread is free again at once, though the key store has not answered yet.
        assertTrue(onMain { guard.blocks(DeviceMode.ADMIN) { events += "first tap again" } })
        assertTrue(onMain { guard.blocks(DeviceMode.ADMIN) { events += "second tap again" } })
        assertEquals("nothing is cleared before the answer", emptyList<String>(), onMain { events.toList() })
        assertTrue(onMain { guard.hidesScreens })

        answers[0].complete(COMPATIBLE)
        settle()

        assertEquals(listOf("first tap again", "second tap again", "good"), onMain { events.toList() })
        assertFalse(onMain { guard.hidesScreens })
        assertEquals("asked once for both taps", 1, askedOn.size)
        assertFalse(mainThread in askedOn)
        assertFalse(onMain { guard.blocks(DeviceMode.ADMIN) })
    }

    @Test
    fun `keys that are not good a second time block, and every later tap asks again`() {
        known = ADMIN_CREDENTIAL_REPAIR_MESSAGE
        assertTrue(onMain { guard.blocks(DeviceMode.ADMIN) { events += "started again" } })
        answers[0].complete(REPAIR_REQUIRED)
        settle()
        assertEquals(listOf("cleared: $ADMIN_CREDENTIAL_REPAIR_MESSAGE"), onMain { events.toList() })

        // Nothing is left to hide, so Settings can be used to disconnect the phone meanwhile.
        assertTrue(onMain { guard.blocks(DeviceMode.ADMIN) { events += "started again" } })
        assertFalse(onMain { guard.hidesScreens })
        answers[1].complete(COMPATIBLE)
        settle()
        assertEquals(
            listOf("cleared: $ADMIN_CREDENTIAL_REPAIR_MESSAGE", "started again", "good"),
            onMain { events.toList() },
        )

        // What loads from here on is hidden again if the key store has to be asked again.
        assertFalse(onMain { guard.blocks(DeviceMode.ADMIN) })
        known = ADMIN_CREDENTIAL_REPAIR_MESSAGE
        assertTrue(onMain { guard.blocks(DeviceMode.ADMIN) })
        assertTrue(onMain { guard.hidesScreens })
        answers[2].complete(COMPATIBLE)
        settle()
    }

    @Test
    fun `a missing screen lock blocks at once, without the key store`() {
        known = ADMIN_DEVICE_SECURITY_MESSAGE
        assertTrue(onMain { guard.blocks(DeviceMode.ADMIN).also { events += "back" } })
        assertTrue(onMain { guard.blocksOnceAsked(DeviceMode.ADMIN) })
        assertEquals(ADMIN_DEVICE_SECURITY_MESSAGE, onMain { guard.reasonOnceAsked(DeviceMode.ADMIN) })
        val cleared = "cleared: $ADMIN_DEVICE_SECURITY_MESSAGE"
        assertEquals(listOf(cleared, "back", cleared), onMain { events.toList() })
        assertEquals(emptyList<Thread>(), askedOn)
    }

    @Test
    fun `a coroutine waits for the second answer and goes on, or is stopped by it`() {
        known = ADMIN_CREDENTIAL_REPAIR_MESSAGE
        answers[0].complete(COMPATIBLE)
        assertFalse(onMain { guard.blocksOnceAsked(DeviceMode.ADMIN) })
        assertEquals(emptyList<String>(), onMain { events.toList() })

        known = ADMIN_CREDENTIAL_REPAIR_MESSAGE
        answers[1].complete(REPAIR_REQUIRED)
        assertTrue(onMain { guard.blocksOnceAsked(DeviceMode.ADMIN) })
        assertEquals(listOf("cleared: $ADMIN_CREDENTIAL_REPAIR_MESSAGE"), onMain { events.toList() })
    }

    @Test
    fun `a refusal is acted on when the screen that asked has gone`() {
        known = ADMIN_CREDENTIAL_REPAIR_MESSAGE
        val screen = CoroutineScope(SupervisorJob() + main)
        screen.launch { guard.blocksOnceAsked(DeviceMode.ADMIN) }
        waitWhile("The key store was not asked") { synchronized(askedOn) { askedOn.isEmpty() } }
        screen.cancel()
        answers[0].complete(REPAIR_REQUIRED)
        settle()
        assertEquals(listOf("cleared: $ADMIN_CREDENTIAL_REPAIR_MESSAGE"), onMain { events.toList() })
    }

    @Test
    fun `an answer about a connection that has gone does nothing to the next one`() {
        listOf(REPAIR_REQUIRED, COMPATIBLE).forEachIndexed { turn, answer ->
            known = ADMIN_CREDENTIAL_REPAIR_MESSAGE
            assertTrue(onMain { guard.blocks(DeviceMode.ADMIN) { events += "started again" } })
            onMain { connection = "phone-${turn + 2}" }
            answers[turn].complete(answer)
            settle()
        }
        assertEquals(emptyList<String>(), onMain { events.toList() })
    }
}

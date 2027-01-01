package za.org.congregationassistant.data

import kotlinx.coroutines.CompletableDeferred
import kotlinx.coroutines.CoroutineScope
import kotlinx.coroutines.cancelAndJoin
import kotlinx.coroutines.launch
import kotlinx.coroutines.runBlocking
import kotlinx.coroutines.yield
import org.junit.Assert.assertEquals
import org.junit.Test

class RequestPermitsTest {
    private val permits = RequestPermits(2)
    private val started = mutableListOf<String>()
    private val ends = mutableMapOf<String, CompletableDeferred<Unit>>()

    private suspend fun CoroutineScope.ask(name: String, first: Boolean = false) = launch {
        permits.withPermit(first) {
            started += name
            ends.getOrPut(name) { CompletableDeferred() }.await()
        }
    }.also { runCurrent() }

    /** Lets everything run that can. */
    private suspend fun runCurrent() = repeat(50) { yield() }

    private suspend fun end(name: String) {
        ends.getValue(name).complete(Unit)
        runCurrent()
    }

    @Test
    fun `the picture of the pinned notice passes those that wait, all but the next one, and never makes one more`() = runBlocking {
        listOf("a", "b", "c", "d", "e").forEach { ask(it) }
        ask("picture", first = true)
        assertEquals(listOf("a", "b"), started)
        end("a")
        end("b")
        assertEquals(listOf("a", "b", "c", "picture"), started)
        end("picture")
        end("c")
        assertEquals(listOf("a", "b", "c", "picture", "d", "e"), started)
        end("d")
        end("e")
    }

    @Test
    fun `one that is cancelled or fails while it waits or runs leaves its turn to the next`() = runBlocking {
        val running = ask("a")
        ask("b")
        val next = ask("c")
        val later = ask("d")
        ask("e")
        later.cancelAndJoin()
        next.cancelAndJoin()
        running.cancelAndJoin()
        runCurrent()
        assertEquals(listOf("a", "b", "e"), started)
        end("b")
        val lost = runCatching { permits.withPermit(first = true) { error("Lost") } }
        assertEquals("Lost", lost.exceptionOrNull()?.message)
        end("e")
        ask("f")
        ask("g")
        assertEquals(listOf("f", "g"), started.takeLast(2))
        end("f")
        end("g")
    }
}

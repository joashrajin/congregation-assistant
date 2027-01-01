package za.org.congregationassistant.data

import kotlinx.coroutines.sync.Mutex
import kotlinx.coroutines.sync.Semaphore
import kotlinx.coroutines.sync.withLock
import kotlinx.coroutines.sync.withPermit

/**
 * At most [permits] requests at once, in the order in which they came. One that goes `first` passes
 * those that still wait, all but the one whose turn is next: the others queue in front of the permits,
 * not for them.
 */
internal class RequestPermits(permits: Int) {
    private val running = Semaphore(permits)
    private val queue = Mutex()

    suspend fun <T> withPermit(first: Boolean = false, send: suspend () -> T): T {
        if (first) return running.withPermit { send() }
        queue.withLock { running.acquire() }
        return try {
            send()
        } finally {
            running.release()
        }
    }
}

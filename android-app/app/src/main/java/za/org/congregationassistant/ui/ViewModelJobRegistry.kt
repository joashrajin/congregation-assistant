package za.org.congregationassistant.ui

import java.util.EnumMap
import kotlinx.coroutines.Job

/**
 * Typed slots for cancellable background jobs owned by [AppViewModel].
 *
 * Every slot participates automatically in disconnect and ViewModel teardown cancellation, and
 * every slot with [cancelOnAdminLock] enabled participates in admin-lock cancellation.
 */
internal enum class ViewModelJobSlot(
    val cancelOnAdminLock: Boolean = true,
) {
    TERRITORY_DETAIL,
    PUBLIC_TALK_EXPORT,
    AWAY_TALK_EXPORT,
    STUDENT_SLIP_PDF,
    TERRITORY_RECORD,
    FIELD_SERVICE_REPORT,
    HALL_ROTA_PDF,
    NOTICE_FILE,
    OFFLINE_MAPS_SAVE,
    ATTENDANCE_LOAD,
    ATTENDANCE_GRAPH,
    GROUP_VISITS_PDF,
    FIELD_SERVICE_MEETINGS_PDF,
    MAINTENANCE_PDF,
    ADMIN_OVERVIEW,
    REMINDER_STATE_REFRESH,
    REMINDER_SETTINGS_UPDATE,
    ADMIN_CREDENTIAL_ACCESS_REFRESH(cancelOnAdminLock = false),
}

/**
 * Tracks one active [Job] per [ViewModelJobSlot] on the main thread so replacing a job cancels
 * any previous run in the same slot and teardown cancels every registered job in one pass.
 */
internal class ViewModelJobRegistry {
    private val jobs = EnumMap<ViewModelJobSlot, Job>(ViewModelJobSlot::class.java)

    /** Stores [job] in [slot], cancelling any prior job occupying that slot. */
    fun replace(slot: ViewModelJobSlot, job: Job): Job {
        val previous = jobs.put(slot, job)
        if (previous != null && previous !== job) {
            previous.cancel()
        }
        return job
    }

    /** Cancels and clears the job in [slot], if any. */
    fun cancel(slot: ViewModelJobSlot) {
        jobs.remove(slot)?.cancel()
    }

    /** Clears [slot] without cancelling its job, for a running coroutine detaching itself. */
    fun detach(slot: ViewModelJobSlot) {
        jobs.remove(slot)
    }

    /** Whether [slot] currently holds an active job. */
    fun isActive(slot: ViewModelJobSlot): Boolean = jobs[slot]?.isActive == true

    /**
     * Cancels and clears all tracked jobs. When [includeAdminCredentialRefresh] is false, slots
     * with [ViewModelJobSlot.cancelOnAdminLock] disabled remain active.
     */
    fun cancelAll(includeAdminCredentialRefresh: Boolean) {
        val slots = jobs.keys.toList()
        for (slot in slots) {
            if (includeAdminCredentialRefresh || slot.cancelOnAdminLock) {
                jobs.remove(slot)?.cancel()
            }
        }
    }
}

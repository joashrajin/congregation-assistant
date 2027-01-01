package za.org.congregationassistant.ui

import java.nio.file.Files
import java.nio.file.Path
import kotlinx.coroutines.Job
import org.junit.Assert.assertEquals
import org.junit.Assert.assertFalse
import org.junit.Assert.assertTrue
import org.junit.Test

class ViewModelJobRegistryTest {
    @Test
    fun `registry enum covers all seventeen cancellable slots and excludes only admin refresh from admin lock`() {
        assertEquals(17, ViewModelJobSlot.entries.size)
        val excludedFromAdminLock = ViewModelJobSlot.entries.filterNot { it.cancelOnAdminLock }
        assertEquals(listOf(ViewModelJobSlot.ADMIN_CREDENTIAL_ACCESS_REFRESH), excludedFromAdminLock)
    }

    @Test
    fun `replace cancels prior job in the same slot without cancelling other slots`() {
        val registry = ViewModelJobRegistry()
        val first = Job()
        val second = Job()
        val other = Job()

        registry.replace(ViewModelJobSlot.PUBLIC_TALK_EXPORT, first)
        registry.replace(ViewModelJobSlot.GROUP_VISITS_PDF, other)
        assertTrue(registry.isActive(ViewModelJobSlot.PUBLIC_TALK_EXPORT))
        assertTrue(registry.isActive(ViewModelJobSlot.GROUP_VISITS_PDF))

        registry.replace(ViewModelJobSlot.PUBLIC_TALK_EXPORT, second)

        assertTrue(first.isCancelled)
        assertFalse(second.isCancelled)
        assertTrue(registry.isActive(ViewModelJobSlot.PUBLIC_TALK_EXPORT))
        assertFalse(other.isCancelled)
        assertTrue(registry.isActive(ViewModelJobSlot.GROUP_VISITS_PDF))
    }

    @Test
    fun `cancel stops only the requested slot and detach clears it without cancelling`() {
        val registry = ViewModelJobRegistry()
        val cancelledJob = Job()
        val detachedJob = Job()
        val untouchedJob = Job()

        registry.replace(ViewModelJobSlot.ATTENDANCE_LOAD, cancelledJob)
        registry.replace(ViewModelJobSlot.TERRITORY_DETAIL, detachedJob)
        registry.replace(ViewModelJobSlot.ATTENDANCE_GRAPH, untouchedJob)

        registry.cancel(ViewModelJobSlot.ATTENDANCE_LOAD)
        registry.detach(ViewModelJobSlot.TERRITORY_DETAIL)

        assertTrue(cancelledJob.isCancelled)
        assertFalse(registry.isActive(ViewModelJobSlot.ATTENDANCE_LOAD))
        assertFalse(detachedJob.isCancelled)
        assertFalse(registry.isActive(ViewModelJobSlot.TERRITORY_DETAIL))
        assertFalse(untouchedJob.isCancelled)
        assertTrue(registry.isActive(ViewModelJobSlot.ATTENDANCE_GRAPH))
    }

    @Test
    fun `cancelAll with includeAdminCredentialRefresh false preserves admin refresh and cancels all other slots`() {
        val registry = ViewModelJobRegistry()
        val jobsBySlot = ViewModelJobSlot.entries.associateWith { slot ->
            Job().also { registry.replace(slot, it) }
        }

        registry.cancelAll(includeAdminCredentialRefresh = false)

        for ((slot, job) in jobsBySlot) {
            if (slot == ViewModelJobSlot.ADMIN_CREDENTIAL_ACCESS_REFRESH) {
                assertFalse("$slot must remain active during admin lock", job.isCancelled)
                assertTrue(registry.isActive(slot))
            } else {
                assertTrue("$slot must be cancelled during admin lock", job.isCancelled)
                assertFalse(registry.isActive(slot))
            }
        }
    }

    @Test
    fun `cancelAll with includeAdminCredentialRefresh true cancels every registered slot`() {
        val registry = ViewModelJobRegistry()
        val jobsBySlot = ViewModelJobSlot.entries.associateWith { slot ->
            Job().also { registry.replace(slot, it) }
        }

        registry.cancelAll(includeAdminCredentialRefresh = true)

        for ((slot, job) in jobsBySlot) {
            assertTrue("$slot must be cancelled on full teardown", job.isCancelled)
            assertFalse(registry.isActive(slot))
        }
    }

    @Test
    fun `AppViewModel manages all cancellable jobs through ViewModelJobRegistry and keeps non-cancellable cleanup jobs separate`() {
        val source = Files.readString(
            findRepositoryFile("android-app/app/src/main/java/za/org/congregationassistant/ui/AppViewModel.kt"),
        )
        val jobFields = Regex("""private var (\w+): Job\? = null""").findAll(source).map { it.groupValues[1] }.toList()
        assertEquals(listOf("offlineMapsRemoval", "connectionCleanup"), jobFields)

        val clearConnection = source.substringAfter("private fun clearConnectionLocalData() {").substringBefore("\n    }\n")
        assertTrue(clearConnection.contains("jobs.cancelAll(includeAdminCredentialRefresh = true)"))
        assertFalse(clearConnection.contains("?.cancel()"))

        val clearAdmin = source.substringAfter("private fun clearInsecureAdminScreens(message: String) {").substringBefore("\n    }\n")
        assertTrue(clearAdmin.contains("disposeTerritoryDetail(cancelRequest = true)"))
        assertTrue(clearAdmin.contains("jobs.cancelAll(includeAdminCredentialRefresh = false)"))
        assertFalse(clearAdmin.contains("?.cancel()"))
        assertTrue(clearAdmin.contains("if (state.pdfShare != null || isAnyPdfExportBusy()) {"))

        val onCleared = source.substringAfter("override fun onCleared() {").substringBefore("\n    }\n")
        assertTrue(onCleared.contains("jobs.cancelAll(includeAdminCredentialRefresh = true)"))
        assertTrue(onCleared.contains("state.territoryDetail?.mapImage?.fill(0)"))
        assertFalse(onCleared.contains("?.cancel()"))
    }

    private fun findRepositoryFile(relativePath: String): Path {
        var dir: Path? = Path.of(System.getProperty("user.dir")).toAbsolutePath()
        while (dir != null) {
            val candidate = dir.resolve(relativePath)
            if (Files.isRegularFile(candidate)) return candidate
            dir = dir.parent
        }
        error("Could not locate $relativePath from ${System.getProperty("user.dir")}")
    }
}

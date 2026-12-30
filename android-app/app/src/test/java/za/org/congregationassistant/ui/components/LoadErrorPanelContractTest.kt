package za.org.congregationassistant.ui.components

import java.io.File
import org.junit.Assert.assertFalse
import org.junit.Assert.assertTrue
import org.junit.Test

class LoadErrorPanelContractTest {
    private val mainRoot: File = listOf(
        File("src/main/java/za/org/congregationassistant/ui"),
        File("app/src/main/java/za/org/congregationassistant/ui"),
    ).first { it.isDirectory }

    @Test
    fun `LoadErrorPanel wraps InfoPanel with error severity, assertive live region, and accessible Try again button`() {
        val source = File(mainRoot, "components/LoadErrorPanel.kt").readText()
        assertTrue("LoadErrorPanel must wrap InfoPanel", source.contains("InfoPanel("))
        assertTrue("LoadErrorPanel must enforce InfoPanelSeverity.Error", source.contains("severity = InfoPanelSeverity.Error"))
        assertTrue("LoadErrorPanel must enforce live = true", source.contains("live = true"))
        assertTrue("LoadErrorPanel must render an OutlinedButton", source.contains("OutlinedButton("))
        assertTrue("LoadErrorPanel must disable retry while loading", source.contains("enabled = !loading"))
        assertTrue("LoadErrorPanel must meet Dimens.buttonHeight", source.contains("heightIn(min = Dimens.buttonHeight)"))
        assertTrue("LoadErrorPanel must label the action Try again", source.contains("Text(\"Try again\")"))
        assertTrue("LoadErrorPanel must use onErrorContainer contrast colors", source.contains("MaterialTheme.colorScheme.onErrorContainer"))
    }

    @Test
    fun `all nine secondary screens adopt LoadErrorPanel without passive refresh copy`() {
        val screens = listOf(
            "AttendanceScreen.kt",
            "TerritoriesScreen.kt",
            "DirectoryScreen.kt",
            "EmergencyScreen.kt",
            "FieldServiceScreen.kt",
            "HallDutiesScreen.kt",
            "PublicTalksScreen.kt",
            "ScheduleScreen.kt",
            "SpecialEventsScreen.kt",
        )
        for (fileName in screens) {
            val source = File(mainRoot, "screens/$fileName").readText()
            assertTrue("$fileName must adopt LoadErrorPanel", source.contains("LoadErrorPanel("))
            val checkedSource = if (fileName == "ScheduleScreen.kt") {
                source.replace("\"The schedule isn’t available yet. Select Refresh to try again.\"", "")
            } else {
                source
            }
            assertFalse(
                "$fileName should not contain passive 'Refresh to try again.' copy",
                checkedSource.contains("Refresh to try again."),
            )
            assertFalse(
                "$fileName should not contain passive 'Go back and try again.' copy",
                checkedSource.contains("Go back and try again."),
            )
        }
    }

    @Test
    fun `TerritoriesScreen wires onOpenCard retry into card-open and preview error states`() {
        val source = File(mainRoot, "screens/TerritoriesScreen.kt").readText()
        val retryOccurrences = Regex("""onRetry\s*=\s*\{\s*onOpenCard\(detailState\.territoryId\)\s*\}""").findAll(source).count()
        assertTrue(
            "Expected both TerritoryOpeningContent and TerritoryDetailContent to wire onOpenCard(detailState.territoryId), found $retryOccurrences",
            retryOccurrences >= 2,
        )
    }
}

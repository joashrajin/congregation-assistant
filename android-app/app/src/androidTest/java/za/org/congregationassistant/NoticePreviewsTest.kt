package za.org.congregationassistant

import android.app.Application
import android.content.Context
import android.graphics.Bitmap
import android.graphics.Canvas
import android.graphics.Color
import android.graphics.Paint
import android.graphics.pdf.PdfDocument
import android.net.Uri
import androidx.activity.ComponentActivity
import androidx.compose.runtime.getValue
import androidx.compose.runtime.mutableStateOf
import androidx.compose.runtime.setValue
import androidx.compose.ui.test.hasClickAction
import androidx.compose.ui.test.hasContentDescription
import androidx.compose.ui.test.hasText
import androidx.compose.ui.test.junit4.v2.createAndroidComposeRule
import androidx.compose.ui.test.onAllNodesWithTag
import androidx.compose.ui.test.onNodeWithTag
import androidx.compose.ui.test.performClick
import androidx.compose.ui.test.performScrollTo
import androidx.lifecycle.ViewModelProvider
import androidx.lifecycle.ViewModelStore
import androidx.lifecycle.viewModelScope
import androidx.test.ext.junit.runners.AndroidJUnit4
import androidx.test.platform.app.InstrumentationRegistry
import java.io.ByteArrayOutputStream
import java.time.LocalDate
import java.time.ZoneId
import java.util.UUID
import java.util.concurrent.CopyOnWriteArrayList
import kotlinx.coroutines.CompletableDeferred
import kotlinx.coroutines.job
import kotlinx.coroutines.runBlocking
import kotlinx.coroutines.withTimeout
import org.json.JSONArray
import org.json.JSONObject
import org.junit.After
import org.junit.Assert.assertArrayEquals
import org.junit.Assert.assertEquals
import org.junit.Assert.assertTrue
import org.junit.Before
import org.junit.Rule
import org.junit.Test
import org.junit.runner.RunWith
import za.org.congregationassistant.data.DeviceMode
import za.org.congregationassistant.data.MobileApiClient
import za.org.congregationassistant.data.MobileApiProvider
import za.org.congregationassistant.data.MobileBinaryHttpResponse
import za.org.congregationassistant.data.MobileHttpRequest
import za.org.congregationassistant.data.MobileHttpResponse
import za.org.congregationassistant.data.MobileSession
import za.org.congregationassistant.data.OfflineSnapshotStore
import za.org.congregationassistant.notifications.CongregationMessageWorkScheduler
import za.org.congregationassistant.notifications.NotificationPromptStore
import za.org.congregationassistant.notifications.ParticipantNotificationCoordinator
import za.org.congregationassistant.ui.AppViewModel
import za.org.congregationassistant.ui.OfflineCopyPreferenceStore
import za.org.congregationassistant.ui.screens.overviewNoticeTag
import za.org.congregationassistant.ui.theme.CongregationAssistantTheme

/** The real app, connected through a fake server: what it reads of a notice's files to show them. */
@RunWith(AndroidJUnit4::class)
class NoticePreviewsTest {
    @get:Rule
    val composeRule = createAndroidComposeRule<ComponentActivity>()

    private val instrumentation get() = InstrumentationRegistry.getInstrumentation()
    private val context: Context get() = instrumentation.targetContext
    private val store = ViewModelStore()
    private val deviceId = "notice-previews-${UUID.randomUUID().toString().take(8)}"

    /** The files that were asked for, and those the fake server has by their id; it has no other. */
    private val asked = CopyOnWriteArrayList<String>()
    private val files = mapOf("f-picture" to ("image/jpeg" to picture()), "f-pdf" to ("application/pdf" to pdf()))

    /** Files wait here until the test lets them through. */
    @Volatile
    private var gate = CompletableDeferred(Unit)
    private var shown by mutableStateOf<AppViewModel?>(null)
    /** Whether the notice is pinned, as WordPress says it now. */
    @Volatile
    private var pinned = false

    @Volatile
    private var answers = true
    private var reading = 0
    private var mostAtOnce = 0

    @Before
    fun setUp() {
        NotificationPromptStore(context).skipConnectionAsk()
        MobileApiProvider.installInstrumentationInstance(
            MobileApiClient(
                sessionStore = FakeSessionStore(session()),
                keyManager = FakeSigningKey,
                transport = { request -> respond(request) },
                binaryTransport = { request ->
                    val file = Uri.parse(request.url).lastPathSegment.orEmpty()
                    asked += file
                    if (!answers) throw java.net.UnknownHostException("No connection")
                    synchronized(files) { mostAtOnce = maxOf(mostAtOnce, ++reading) }
                    try {
                        gate.await()
                    } finally {
                        synchronized(files) { reading -= 1 }
                    }
                    files[file]?.let { (type, bytes) -> MobileBinaryHttpResponse(200, bytes.copyOf(), type) }
                        ?: MobileBinaryHttpResponse(404, """{"code":"clm_not_found","message":"Gone."}""".toByteArray(), "application/json")
                },
            ),
        )
    }

    @After
    fun tearDown() {
        gate.complete(Unit)
        instrumentation.runOnMainSync {
            shown = null
            store.clear()
        }
        OfflineSnapshotStore(context).clear()
        context.getSharedPreferences(NotificationPromptStore.PREFERENCES_NAME, Context.MODE_PRIVATE)
            .edit().clear().commit()
        ParticipantNotificationCoordinator(context).clearForDisconnect()
        CongregationMessageWorkScheduler.cancel(context)
        MobileApiProvider.clearInstrumentationInstance()
    }

    @Test
    fun anOpenNoticeShowsItsFiles_readOneAtATimeAndOnce_andNoneAfterDisconnecting() {
        gate = CompletableDeferred()
        val viewModel = showApp()
        val notice = composeRule.onNodeWithTag(overviewNoticeTag("n-1"))
        waitFor("the notice") { hasNotice() }
        assertEquals("A closed notice reads nothing.", emptyList<String>(), asked.toList())

        notice.performScrollTo().performClick()
        waitFor("the first file to be asked for") { asked.isNotEmpty() }
        composeRule.onNode(hasText("PDF document") and hasClickAction()).assertExists()
        gate.complete(Unit)
        waitFor("the picture") { isShown("Picture 1") }
        waitFor("the others") { asked.size == 3 }
        composeRule.waitForIdle()
        assertEquals(listOf("f-gone", "f-pdf", "f-picture"), asked.sorted())
        assertEquals("WordPress.com refuses many requests at once.", 1, mostAtOnce)
        assertEquals(setOf("f-picture", "f-pdf"), viewModel.state.noticePreviews.filterValues { it.image != null }.keys)
        // One that did not come is a row, and says nothing of itself.
        composeRule.onNode(hasText("Picture 2") and hasClickAction()).assertExists()
        assertEquals(null, viewModel.state.error)

        // Closed and opened again they are here at once.
        notice.performScrollTo().performClick()
        waitFor("the notice to close") { !isShown("Picture 1") }
        notice.performScrollTo().performClick()
        waitFor("the picture again") { isShown("Picture 1") }
        waitFor("the lost one to be asked for again") { asked.size == 4 }
        composeRule.waitForIdle()
        assertEquals("Only what did not come is asked for again.", listOf("f-gone", "f-gone", "f-pdf", "f-picture"), asked.sorted())

        // To open it, the file is here as well, and stays shown. Without its pages the app hands it to no other app.
        instrumentation.runOnMainSync {
            shown = null
            viewModel.openNoticeFile("n-1", viewModel.state.messages!!.messages.single().attachments.first())
        }
        waitFor("the file to be ready") { viewModel.state.pdfShare != null }
        assertEquals(4, asked.size)
        val opened = context.contentResolver.openInputStream(Uri.parse(viewModel.state.pdfShare!!.uri))!!.use { it.readBytes() }
        assertArrayEquals(files.getValue("f-picture").second, opened)
        assertArrayEquals(opened, viewModel.state.noticePreviews.getValue("f-picture").bytes)

        instrumentation.runOnMainSync { viewModel.disconnect() }
        waitFor("the connection to end") { viewModel.state.session == null }
        assertTrue(viewModel.state.noticePreviews.isEmpty())
    }

    @Test
    fun thePinnedNoticesPicturesAreThereAsSoonAsTheAppOpensAgain_andGoWhenItIsUnpinned() {
        pinned = true
        showApp()
        waitFor("the picture") { isShown("Picture 1") }
        val kept = OfflineSnapshotStore(context)
        waitFor("the files to be kept") { kept.pinnedFile(deviceId, "f-picture") != null && kept.pinnedFile(deviceId, "f-pdf") != null }
        assertArrayEquals(files.getValue("f-picture").second, kept.pinnedFile(deviceId, "f-picture"))
        waitFor("the saved notices") { kept.load(deviceId, OfflineSnapshotStore.Kind.MESSAGES) != null }
        waitFor("the saved assignments") { kept.load(deviceId, OfflineSnapshotStore.Kind.ASSIGNMENTS) != null }

        // The app starts again, and nothing answers.
        asked.clear()
        answers = false
        val again = startAgain()
        waitFor("the saved notices") { again.state.messages != null }
        assertEquals("Together with the notice: the page does not move.", setOf("f-picture", "f-pdf"), again.state.noticePreviews.keys)
        waitFor("the picture without a connection") { isShown("Picture 1") }

        // With a connection they are not read again.
        answers = true
        asked.clear()
        val online = startAgain()
        waitFor("WordPress's notices") { online.state.messages != null && !online.state.messagesFromSavedCopy }
        waitFor("the one that is not here to be asked for") { "f-gone" in asked }
        composeRule.waitForIdle()
        assertEquals("Only what never came.", setOf("f-gone"), asked.toSet())

        pinned = false
        startAgain()
        waitFor("the files to go") { kept.pinnedFile(deviceId, "f-picture") == null && kept.pinnedFile(deviceId, "f-pdf") == null }

        // And with the connection.
        pinned = true
        val last = startAgain()
        waitFor("the files to be kept again") { kept.pinnedFile(deviceId, "f-picture") != null }
        instrumentation.runOnMainSync { last.disconnect() }
        waitFor("the connection to end") { last.state.session == null }
        waitFor("the files to go with it") { kept.sizeBytes() == 0L }
    }

    @Test
    fun thePinnedNoticesFilesComeBackWithTheSavedNotices_andNoneStaysWhileNoCopyIsKept() {
        pinned = true
        val viewModel = showApp()
        val kept = OfflineSnapshotStore(context)
        fun both() = kept.pinnedFile(deviceId, "f-picture") != null && kept.load(deviceId, OfflineSnapshotStore.Kind.MESSAGES) != null
        waitFor("the notice and its files to be kept") { both() }
        waitFor("the first load to end") { !viewModel.state.loading }

        // Deleted in Settings: the next load keeps both again, though the notices are the same.
        instrumentation.runOnMainSync { viewModel.clearSavedCopy() }
        waitFor("the copy to go") { viewModel.state.notice != null }
        instrumentation.runOnMainSync { viewModel.refresh() }
        waitFor("both to be kept again") { both() }

        // Files without their notice are never shown, so the next start takes them away.
        waitFor("the load to end") { !viewModel.state.loading }
        kept.remove(OfflineSnapshotStore.Kind.MESSAGES)
        answers = false
        startAgain()
        waitFor("the files to go") { kept.pinnedFile(deviceId, "f-picture") == null }

        // What was left behind goes at the start when this phone keeps no copy.
        answers = true
        startAgain()
        waitFor("the notice and its files to be kept") { both() }
        val preference = OfflineCopyPreferenceStore(context)
        try {
            assertTrue(preference.setKeepCopy(false))
            val without = startAgain()
            waitFor("everything to go") { kept.sizeBytes() == 0L }
            waitFor("the picture") { "f-picture" in without.state.noticePreviews }
            assertEquals("Shown, and not kept.", 0L, kept.sizeBytes())
        } finally {
            preference.setKeepCopy(true)
        }
    }

    /** As after Android ended the app: what the last start was still writing is done before the next one begins. */
    private fun startAgain(): AppViewModel {
        val last = checkNotNull(shown)
        instrumentation.runOnMainSync {
            shown = null
            store.clear()
        }
        runBlocking { withTimeout(WAIT_MILLIS) { last.viewModelScope.coroutineContext.job.join() } }
        return startApp()
    }

    private fun hasNotice() = composeRule.onAllNodesWithTag(overviewNoticeTag("n-1")).fetchSemanticsNodes().isNotEmpty()

    private fun isShown(picture: String) =
        composeRule.onAllNodes(hasContentDescription(picture) and hasClickAction()).fetchSemanticsNodes().isNotEmpty()

    private fun waitFor(what: String, condition: () -> Boolean) {
        try {
            composeRule.waitUntil(WAIT_MILLIS, condition)
        } catch (timeout: Throwable) {
            throw AssertionError("Timed out waiting for $what", timeout)
        }
    }

    private fun showApp(): AppViewModel {
        composeRule.setContent { CongregationAssistantTheme { shown?.let { CongregationAssistantApp(it) } } }
        return startApp()
    }

    private fun startApp(): AppViewModel {
        lateinit var viewModel: AppViewModel
        instrumentation.runOnMainSync {
            val factory = ViewModelProvider.AndroidViewModelFactory.getInstance(context.applicationContext as Application)
            viewModel = ViewModelProvider(store, factory)[AppViewModel::class.java]
            shown = viewModel
        }
        viewModel.awaitConnectionRead()
        return viewModel
    }

    private fun respond(request: MobileHttpRequest): MobileHttpResponse {
        if (!answers) throw java.net.UnknownHostException("No connection")
        val uri = Uri.parse(request.url)
        val path = uri.path.orEmpty()
        return when {
            path.endsWith("/me") -> MobileHttpResponse(200, profile())
            path.endsWith("/messages") -> MobileHttpResponse(200, notices())
            path.endsWith("/schedule") || path.endsWith("/assignments") -> MobileHttpResponse(
                200,
                JSONObject()
                    .put("contractVersion", 2)
                    .put("congregationName", "Riverside Congregation")
                    .put("from", uri.getQueryParameter("from"))
                    .put("to", uri.getQueryParameter("to"))
                    .put("today", LocalDate.now(SITE_ZONE).toString())
                    .put("timezone", SITE_ZONE.id)
                    .put("canManagePublicTalks", false)
                    .put("canExportPublicTalks", false)
                    .put("terminology", JSONObject())
                    .put("weeks", JSONArray())
                    .put("assignments", JSONArray())
                    .toString(),
            )
            else -> MobileHttpResponse(404, """{"code":"rest_no_route","message":"No route."}""")
        }
    }

    private fun notices(): String {
        fun file(id: String, name: String, type: String) = JSONObject()
            .put("id", id).put("fileName", name).put("mimeType", type).put("byteSize", files[id]?.second?.size ?: 2_048)
        return JSONObject()
            .put("canSend", false)
            .put("version", (if (pinned) "0123456789abcdef" else "fedcba9876543210").repeat(2))
            .put(
                "messages",
                JSONArray().put(
                    JSONObject()
                        .put("id", "n-1").put("title", "Hall cleaning").put("body", "Please see who cleans in January.")
                        .put("category", "general").put("isPinned", pinned).put("isStanding", true)
                        .put("audienceType", "all").put("audienceLabel", "All publishers")
                        .put("authorName", "Sam Secretary").put("mine", false)
                        .put("createdAt", "2026-01-05 08:00:00").put("expiresAt", "2099-01-01 08:00:00")
                        .put(
                            "attachments",
                            JSONArray()
                                .put(file("f-picture", "Screenshot_20260105.jpg", "image/jpeg"))
                                .put(file("f-pdf", "Letter.pdf", "application/pdf"))
                                .put(file("f-gone", "Map.png", "image/png")),
                        ),
                ),
            )
            .toString()
    }

    private fun session() = MobileSession(
        server = "https://example.org/wp-json/clm-mobile/v1",
        deviceId = deviceId,
        mode = DeviceMode.PARTICIPANT,
        scopes = SCOPES,
        accessToken = "access-token",
        accessExpiresAt = "2099-01-01 00:15:00",
        refreshToken = "refresh-token",
        refreshExpiresAt = "2099-01-31 00:00:00",
    )

    private fun profile(): String = JSONObject()
        .put("deviceId", deviceId)
        .put("mode", "participant")
        .put("scopes", JSONArray(SCOPES))
        .put("participant", JSONObject().put("participantId", "p-ruth").put("displayName", "Ruth Reader"))
        .put("accessExpiresAt", "2099-01-01 00:15:00")
        .put("refreshExpiresAt", "2099-01-31 00:00:00")
        .toString()

    private companion object {
        val SCOPES = listOf("assignments:self", "schedule:read")
        val SITE_ZONE: ZoneId = ZoneId.of("Africa/Johannesburg")
        const val WAIT_MILLIS = 20_000L

        fun Canvas.lines(width: Float) {
            val paint = Paint(Paint.ANTI_ALIAS_FLAG).apply { textSize = width / 14 }
            listOf("Hall cleaning", "", "3 January    Group 1", "10 January   Group 2", "17 January   Group 3").forEachIndexed { line, text ->
                drawText(text, width / 10, width / 6 + line * width / 9, paint)
            }
        }

        fun picture(): ByteArray {
            val bitmap = Bitmap.createBitmap(1_080, 1_500, Bitmap.Config.ARGB_8888)
            Canvas(bitmap).apply { drawColor(Color.rgb(214, 232, 220)) }.lines(1_080f)
            return ByteArrayOutputStream().also { bitmap.compress(Bitmap.CompressFormat.JPEG, 85, it) }.toByteArray()
        }

        fun pdf(): ByteArray {
            val document = PdfDocument()
            val page = document.startPage(PdfDocument.PageInfo.Builder(595, 842, 1).create())
            page.canvas.lines(595f)
            document.finishPage(page)
            return ByteArrayOutputStream().also(document::writeTo).also { document.close() }.toByteArray()
        }
    }
}

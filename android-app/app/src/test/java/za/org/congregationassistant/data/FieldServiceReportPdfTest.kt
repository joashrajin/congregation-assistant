package za.org.congregationassistant.data

import java.io.ByteArrayInputStream
import java.io.File
import java.io.IOException
import java.net.ServerSocket
import java.nio.file.Files
import kotlinx.coroutines.runBlocking
import org.json.JSONObject
import org.junit.Assert.assertArrayEquals
import org.junit.Assert.assertEquals
import org.junit.Assert.assertFalse
import org.junit.Assert.assertNull
import org.junit.Assert.assertSame
import org.junit.Assert.assertThrows
import org.junit.Assert.assertTrue
import org.junit.Test

class FieldServiceReportPdfTest {
    private val pdf = "%PDF-1.7\n1 0 obj\n<<>>\nendobj\ntrailer\n%%EOF\n".toByteArray(Charsets.US_ASCII)

    // ---- the signed request ------------------------------------------------

    @Test
    fun `report request is one signed GET on the existing field-service scope route`() = runBlocking {
        val requests = mutableListOf<MobileHttpRequest>()
        val signingKey = CapturingSigningKey()
        val client = client(signingKey, requests) { MobileBinaryHttpResponse(200, pdf.copyOf(), "application/pdf") }

        val report = client.fieldServiceReportPdf(month = 9, year = 2026, groupId = null)

        val request = requests.single()
        assertEquals("GET", request.method)
        assertTrue(request.body.isEmpty())
        assertEquals(
            "https://example.org/wp-json/clm-mobile/v1/field-service/report?month=9&year=2026",
            request.url,
        )
        assertEquals("application/pdf", request.accept)
        assertEquals(MAX_FIELD_SERVICE_REPORT_PDF_BYTES, request.maxResponseBytes)
        assertEquals("Bearer access-token", request.headers["Authorization"])
        assertTrue(request.headers.containsKey("X-CLM-Signature"))
        val canonical = signingKey.signed.single().toString(Charsets.UTF_8).split('\n')
        assertEquals("GET", canonical[1])
        assertEquals("/clm-mobile/v1/field-service/report", canonical[2])
        assertEquals("""{"month":"9","year":"2026"}""", canonical[3])
        assertEquals(CanonicalJson.sha256Hex(ByteArray(0)), canonical[4])
        assertEquals("clm-field-service-2026-09-all-groups.pdf", report.fileName)
        assertArrayEquals(pdf, report.bytes)
    }

    @Test
    fun `one group is named in the signed query and the file name`() = runBlocking {
        val requests = mutableListOf<MobileHttpRequest>()
        val signingKey = CapturingSigningKey()
        val client = client(signingKey, requests) { MobileBinaryHttpResponse(200, pdf.copyOf(), "application/pdf; charset=binary") }

        val report = client.fieldServiceReportPdf(month = 1, year = 2027, groupId = 4)

        assertEquals(
            "https://example.org/wp-json/clm-mobile/v1/field-service/report?groupId=4&month=1&year=2027",
            requests.single().url,
        )
        val canonical = signingKey.signed.single().toString(Charsets.UTF_8).split('\n')
        assertEquals("""{"groupId":"4","month":"1","year":"2027"}""", canonical[3])
        assertEquals("clm-field-service-2027-01-group-4.pdf", report.fileName)
    }

    @Test
    fun `the file is named the way the server named it, after the group label`() = runBlocking {
        val client = client(CapturingSigningKey(), mutableListOf()) {
            // "Group 3" is database id 4: the page says GROUP 3, so the file must say group-3 too.
            MobileBinaryHttpResponse(
                200,
                pdf.copyOf(),
                "application/pdf",
                contentDisposition = "attachment; filename=\"clm-field-service-2026-11-group-3.pdf\"",
            )
        }

        val report = client.fieldServiceReportPdf(month = 11, year = 2026, groupId = 4)

        assertEquals("clm-field-service-2026-11-group-3.pdf", report.fileName)
    }

    @Test
    fun `a server file name that is not a report name is ignored`() {
        val fallback = "clm-field-service-2026-11-group-4.pdf"
        listOf(
            null,
            "",
            "attachment",
            "attachment; filename=\"../../evil.pdf\"",
            "attachment; filename=\"clm-field-service-2026-11-group-3.pdf/../../x\"",
            "attachment; filename=\"clm-field-service-2026-11-Group-3.pdf\"",
            "attachment; filename=\"clm-field-service-2026-11-group-3.exe\"",
            "attachment; filename=\"\"",
            "attachment; filename=clm-field-service-2026-11-group-3.pdf",
        ).forEach { header ->
            assertEquals(header ?: "null", fallback, reportFileNameFromDisposition(header, fallback))
        }
        assertEquals(
            "clm-field-service-2026-11-all-groups.pdf",
            reportFileNameFromDisposition("attachment; filename=\"clm-field-service-2026-11-all-groups.pdf\"", fallback),
        )
        assertEquals(
            "clm-field-service-2026-11-north-group-2.pdf",
            reportFileNameFromDisposition("attachment; filename=\"clm-field-service-2026-11-north-group-2.pdf\"", fallback),
        )
    }

    @Test
    fun `invalid period or group is refused before any request`() = runBlocking {
        var sent = 0
        val client = client(CapturingSigningKey(), mutableListOf()) {
            sent += 1
            MobileBinaryHttpResponse(200, pdf.copyOf(), "application/pdf")
        }

        listOf(
            Triple(0, 2026, null),
            Triple(13, 2026, null),
            Triple(9, 1999, null),
            Triple(9, 2201, null),
            Triple(9, 2026, 0),
            Triple(9, 2026, 70_000),
        ).forEach { (month, year, group) ->
            assertThrows(IllegalArgumentException::class.java) {
                runBlocking { client.fieldServiceReportPdf(month, year, group) }
            }
        }
        assertEquals(0, sent)
    }

    @Test
    fun `the report owns the response bytes without a further copy`() = runBlocking {
        val transportBody = pdf.copyOf()
        val client = client(CapturingSigningKey(), mutableListOf()) { MobileBinaryHttpResponse(200, transportBody, "application/pdf") }

        val report = client.fieldServiceReportPdf(9, 2026, null)

        assertSame("No second copy of the publisher names is made.", transportBody, report.bytes)
        assertArrayEquals(pdf, report.bytes)
        report.bytes.fill(0)
    }

    @Test
    fun `anything that is not a plain PDF is refused and wiped`() = runBlocking {
        val cases = listOf(
            MobileBinaryHttpResponse(200, pdf.copyOf(), null),
            MobileBinaryHttpResponse(200, pdf.copyOf(), "image/jpeg"),
            MobileBinaryHttpResponse(200, pdf.copyOf(), "text/html"),
            MobileBinaryHttpResponse(200, "<html>not a pdf, just long enough</html>".toByteArray(), "application/pdf"),
            MobileBinaryHttpResponse(200, "%PDF-1.7 truncated, never finished".toByteArray(), "application/pdf"),
            MobileBinaryHttpResponse(200, ByteArray(0), "application/pdf"),
            MobileBinaryHttpResponse(206, pdf.copyOf(), "application/pdf"),
        )
        cases.forEach { response ->
            val client = client(CapturingSigningKey(), mutableListOf()) { response }
            val failure = assertThrows(ApiException::class.java) { runBlocking { client.fieldServiceReportPdf(9, 2026, null) } }
            assertTrue(failure.code, failure.code == "local_invalid_report_pdf" || failure.code == "local_unexpected_success_status")
            assertTrue(response.body.all { it == 0.toByte() })
        }
    }

    @Test
    fun `an oversized response is refused`() = runBlocking {
        val response = MobileBinaryHttpResponse(200, ByteArray(MAX_FIELD_SERVICE_REPORT_PDF_BYTES + 1), "application/pdf")
        val client = client(CapturingSigningKey(), mutableListOf()) { response }

        val failure = assertThrows(ApiException::class.java) { runBlocking { client.fieldServiceReportPdf(9, 2026, null) } }

        assertEquals("local_response_too_large", failure.code)
        assertTrue(response.body.all { it == 0.toByte() })
    }

    @Test
    fun `a server refusal keeps its own message`() = runBlocking {
        val body = """{"code":"group_forbidden","message":"You are not allowed to access this group."}""".toByteArray()
        val client = client(CapturingSigningKey(), mutableListOf()) { MobileBinaryHttpResponse(403, body, "application/json; charset=UTF-8") }

        val failure = assertThrows(ApiException::class.java) { runBlocking { client.fieldServiceReportPdf(9, 2026, 3) } }

        assertEquals(403, failure.status)
        assertEquals("group_forbidden", failure.code)
        assertEquals("You are not allowed to access this group.", failure.message)
    }

    @Test
    fun `a plugin without the route reports a missing route`() = runBlocking {
        val body = """{"code":"rest_no_route","message":"No route was found matching the URL and request method."}""".toByteArray()
        val client = client(CapturingSigningKey(), mutableListOf()) { MobileBinaryHttpResponse(404, body, "application/json") }

        val failure = assertThrows(ApiException::class.java) { runBlocking { client.fieldServiceReportPdf(9, 2026, null) } }

        assertEquals(404, failure.status)
        assertEquals("rest_no_route", failure.code)
    }

    @Test
    fun `a report waits longer than a stored image because WordPress renders it first`() {
        val image = MobileHttpRequest("https://example.org/x", "GET", ByteArray(0), emptyMap())
        val report = image.copy(accept = BINARY_ACCEPT_PDF, maxResponseBytes = MAX_FIELD_SERVICE_REPORT_PDF_BYTES)

        assertEquals(20_000, image.readTimeoutMillis)
        assertEquals(90_000, report.readTimeoutMillis)
        assertTrue(report.readTimeoutMillis > image.readTimeoutMillis)
    }

    @Test
    fun `the report request carries the longer read timeout`() = runBlocking {
        val requests = mutableListOf<MobileHttpRequest>()
        val client = client(CapturingSigningKey(), requests) { MobileBinaryHttpResponse(200, pdf.copyOf(), "application/pdf") }

        client.fieldServiceReportPdf(9, 2026, null).bytes.fill(0)

        assertEquals(REPORT_PDF_READ_TIMEOUT_MILLIS, requests.single().readTimeoutMillis)
    }

    @Test
    fun `executeBinary maps an unopened connection failure to MobileRequestNotSentException`() = runBlocking {
        val closedPort = ServerSocket(0).use { it.localPort }
        val client = MobileApiClient(
            sessionStore = FakeSessionStore(
                session().copy(server = "https://127.0.0.1:$closedPort/wp-json/clm-mobile/v1"),
            ),
            keyManager = FakeSigningKey,
            transport = { error("JSON transport must not receive a report PDF") },
        )

        val failure = try {
            client.fieldServiceReportPdf(9, 2026, null)
            throw AssertionError("Expected MobileRequestNotSentException")
        } catch (error: MobileRequestNotSentException) {
            error
        }

        val cause = failure.cause as? IOException
            ?: throw AssertionError("Expected IOException cause, got ${failure.cause}")
        assertTrue(cause.meansConnectionNeverOpened())
    }

    @Test
    fun `the territory card path keeps its own two-megabyte limit and image Accept header`() {
        val request = MobileHttpRequest("https://example.org/x", "GET", ByteArray(0), emptyMap())
        assertEquals(2_000_000, request.maxResponseBytes)
        assertEquals("image/jpeg", request.accept)
        assertEquals(8_000_000, MAX_FIELD_SERVICE_REPORT_PDF_BYTES)
    }

    // ---- the bounded reader --------------------------------------------------

    @Test
    fun `bounded reader accepts the exact report limit and refuses one byte more`() {
        val exact = ByteArray(MAX_FIELD_SERVICE_REPORT_PDF_BYTES) { it.toByte() }
        val read = readTerritoryMapCardBounded(ByteArrayInputStream(exact), -1L, MAX_FIELD_SERVICE_REPORT_PDF_BYTES)
        assertArrayEquals(exact, read)

        val tooBig = ByteArrayInputStream(ByteArray(MAX_FIELD_SERVICE_REPORT_PDF_BYTES + 1))
        val failure = assertThrows(ApiException::class.java) {
            readTerritoryMapCardBounded(tooBig, -1L, MAX_FIELD_SERVICE_REPORT_PDF_BYTES)
        }
        assertEquals("The server response was too large.", failure.message)
        val declared = assertThrows(ApiException::class.java) {
            readTerritoryMapCardBounded(ByteArrayInputStream(byteArrayOf(1)), MAX_FIELD_SERVICE_REPORT_PDF_BYTES + 1L, MAX_FIELD_SERVICE_REPORT_PDF_BYTES)
        }
        assertEquals("The server response was too large.", declared.message)
    }

    @Test
    fun `bounded reader sizes its buffer from the declared length and still reads a longer stream`() {
        val body = ByteArray(300_000) { (it % 251).toByte() }

        assertArrayEquals(body, readTerritoryMapCardBounded(ByteArrayInputStream(body), body.size.toLong(), MAX_FIELD_SERVICE_REPORT_PDF_BYTES))
        assertArrayEquals("No declared length: the buffer grows.", body, readTerritoryMapCardBounded(ByteArrayInputStream(body), -1L, MAX_FIELD_SERVICE_REPORT_PDF_BYTES))
        assertArrayEquals("A declared length that is too small does not truncate.", body, readTerritoryMapCardBounded(ByteArrayInputStream(body), 10L, MAX_FIELD_SERVICE_REPORT_PDF_BYTES))
        val small = "{\"code\":\"x\"}".toByteArray()
        assertArrayEquals(small, readTerritoryMapCardBounded(ByteArrayInputStream(small), small.size.toLong(), MAX_FIELD_SERVICE_REPORT_PDF_BYTES))
        assertEquals(0, readTerritoryMapCardBounded(ByteArrayInputStream(ByteArray(0)), -1L, MAX_FIELD_SERVICE_REPORT_PDF_BYTES).size)
    }

    // ---- names and validation ----------------------------------------------

    @Test
    fun `file names carry the month and the group or all groups`() {
        assertEquals("clm-field-service-2026-09-all-groups.pdf", fieldServiceReportFileName(2026, 9, null))
        assertEquals("clm-field-service-2026-12-group-12.pdf", fieldServiceReportFileName(2026, 12, 12))
        assertEquals("clm-field-service-2200-01-group-65535.pdf", fieldServiceReportFileName(2200, 1, 65_535))
    }

    @Test
    fun `a PDF needs its header and its end marker`() {
        assertTrue(isPdfDocument(pdf))
        val long = "%PDF-1.4\n" + "x".repeat(2_000) + "\n%%EOF\n"
        assertTrue(isPdfDocument(long.toByteArray(Charsets.US_ASCII)))
        assertFalse(isPdfDocument(ByteArray(0)))
        assertFalse(isPdfDocument("%PDF-1.7 no end marker at all here".toByteArray()))
        assertFalse(isPdfDocument("%%EOF but no header at the start of it".toByteArray()))
        assertFalse(isPdfDocument("\u0000%PDF-1.7\n%%EOF\n".toByteArray()))
    }

    @Test
    fun `report bytes and names never print`() {
        val report = FieldServiceReportPdf("clm-field-service-2026-09-all-groups.pdf", pdf.copyOf())
        assertFalse(report.toString().contains("%PDF"))
        assertTrue(report.toString().contains("${pdf.size} bytes"))
    }

    // ---- staging the file for the share sheet --------------------------------

    @Test
    fun `staging writes one file in the report folder and replaces the previous one`() {
        val cache = Files.createTempDirectory("clm-cache").toFile()
        try {
            val first = SharedReportFiles.stage(cache, FieldServiceReportPdf("clm-field-service-2026-08-group-3.pdf", pdf.copyOf()))
            assertEquals(SharedReportFiles.directory(cache), first.parentFile)
            assertArrayEquals(pdf, first.readBytes())

            val second = SharedReportFiles.stage(cache, FieldServiceReportPdf("clm-field-service-2026-09-all-groups.pdf", pdf.copyOf()))

            assertFalse("The earlier report is gone: it holds publisher names.", first.exists())
            assertEquals(listOf(second.name), SharedReportFiles.directory(cache).list()!!.toList())
        } finally {
            cache.deleteRecursively()
        }
    }

    @Test
    fun `staging refuses a name that is not a report file name`() {
        val cache = Files.createTempDirectory("clm-cache").toFile()
        try {
            listOf(
                "../evil.pdf",
                "clm-field-service-2026-09-all-groups.pdf/../../x",
                "report.pdf",
                "clm-field-service-2026-09-group-.pdf",
                "clm-field-service-2026-09-Group-3.pdf",
                "clm-field-service-2026-09-group--3.pdf",
                "clm-field-service-2026-09-group_3.pdf",
                "clm-field-service-2026-09-" + "a".repeat(100) + ".pdf",
                "clm-field-service-2026-09-all-groups.pdf.exe",
                "/clm-field-service-2026-09-all-groups.pdf",
                "",
            ).forEach { name ->
                assertThrows(name, IllegalArgumentException::class.java) {
                    SharedReportFiles.stage(cache, FieldServiceReportPdf(name, pdf.copyOf()))
                }
            }
            assertNull(SharedReportFiles.directory(cache).list())
        } finally {
            cache.deleteRecursively()
        }
    }

    @Test
    fun `purge removes every staged report and is safe when there is none`() {
        val cache = Files.createTempDirectory("clm-cache").toFile()
        try {
            SharedReportFiles.purge(cache)
            SharedReportFiles.stage(cache, FieldServiceReportPdf("clm-field-service-2026-09-group-3.pdf", pdf.copyOf()))
            File(SharedReportFiles.directory(cache), "stray.pdf").writeText("old")

            SharedReportFiles.purge(cache)

            assertEquals(0, SharedReportFiles.directory(cache).list()!!.size)
        } finally {
            cache.deleteRecursively()
        }
    }

    @Test
    fun `discard removes only the one staged file and ignores names the app never gives a file`() {
        val cache = Files.createTempDirectory("clm-cache").toFile()
        try {
            SharedReportFiles.discard(cache, "clm-public-talks-2030-11.pdf")
            val staged = SharedReportFiles.stage(cache, PublicTalkSchedulePdf("clm-public-talks-2030-11-to-2031-01.pdf", pdf.copyOf()))
            val stray = File(SharedReportFiles.directory(cache), "stray.txt").apply { writeText("old") }
            val outside = File(cache, "outside.pdf").apply { writeText("old") }

            SharedReportFiles.discard(cache, "../outside.pdf")
            SharedReportFiles.discard(cache, "stray.txt")
            assertTrue(outside.exists() && stray.exists())

            SharedReportFiles.discard(cache, staged.name)
            assertFalse(staged.exists())
            assertEquals(listOf("stray.txt"), SharedReportFiles.directory(cache).list()!!.toList())
        } finally {
            cache.deleteRecursively()
        }
    }

    @Test
    fun `the provider shares only the report folder`() {
        val root = java.io.File(System.getProperty("user.dir"), "src/main")
        val paths = java.io.File(root, "res/xml/report_file_paths.xml").readText()
        assertTrue(paths.contains("<cache-path"))
        assertTrue(paths.contains("path=\"$SHARED_REPORTS_DIRECTORY/\""))
        assertFalse("No files-path, external-path or root-path may be shared.", Regex("<(files|external|root|external-files|external-cache|external-media)-path").containsMatchIn(paths))

        val manifest = java.io.File(root, "AndroidManifest.xml").readText()
        val provider = manifest.substringAfter("<provider").substringBefore("</provider>")
        assertTrue(provider.contains("androidx.core.content.FileProvider"))
        assertTrue(provider.contains("android:exported=\"false\""))
        assertTrue(provider.contains("android:grantUriPermissions=\"true\""))
        assertTrue(provider.contains("\${applicationId}$SHARED_REPORTS_AUTHORITY_SUFFIX"))
        assertEquals("Only one provider is declared by the app itself.", 1, Regex("<provider").findAll(manifest).count())
    }

    // ---- the hall rota PDF (congregation names only) ---------------------------

    @Test
    fun `hall rota request is one signed GET on the fixture's route`() = runBlocking {
        val requests = mutableListOf<MobileHttpRequest>()
        val signingKey = CapturingSigningKey()
        val client = client(signingKey, requests) { MobileBinaryHttpResponse(200, pdf.copyOf(), "application/pdf") }
        val start = java.nio.file.Path.of(System.getProperty("user.dir")).toAbsolutePath()
        val fixture = org.json.JSONObject(
            Files.readString(
                generateSequence(start) { it.parent }
                    .map { it.resolve("contracts/fixtures/mobile-hall-duties-v2.json") }
                    .first(Files::isRegularFile),
            ),
        ).getJSONObject("routes").getJSONObject("rotaPdf")

        val rota = client.hallRotaPdf(from = "2026-11-16", weeks = 26)

        val request = requests.single()
        assertEquals(fixture.getString("method"), request.method)
        assertEquals("https://example.org/wp-json${fixture.getString("path")}?from=2026-11-16&weeks=26", request.url)
        assertEquals("application/pdf", request.accept)
        val canonical = signingKey.signed.single().toString(Charsets.UTF_8).split('\n')
        assertEquals(fixture.getString("path"), canonical[2])
        assertEquals("""{"from":"2026-11-16","weeks":"26"}""", canonical[3])
        val pattern = Regex(fixture.getString("fileNamePattern"))
        assertEquals("clm-hall-rota-2026-11-16-26-weeks.pdf", rota.fileName)
        assertTrue(pattern.matches(rota.fileName))
        assertTrue(pattern.matches(hallRotaFileName("2026-11-16", 1)))
        assertTrue(isReportFileName("clm-hall-rota-2026-11-16-1-week.pdf"))
        assertFalse(isReportFileName("clm-hall-rota-../x-1-week.pdf"))
        assertArrayEquals(pdf, rota.bytes)
        assertFalse(rota.toString().contains("%PDF"))
        assertThrows(IllegalArgumentException::class.java) { runBlocking { client.hallRotaPdf("2026-11-17", 26) } }
        assertThrows(IllegalArgumentException::class.java) { runBlocking { client.hallRotaPdf("2026-11-16", 61) } }
        Unit
    }

    // ---- the public talk schedule PDF (the same staging and share sheet) ---------

    @Test
    fun `talk schedule request is one signed GET on the existing public-talks route`() = runBlocking {
        val requests = mutableListOf<MobileHttpRequest>()
        val signingKey = CapturingSigningKey()
        val client = client(signingKey, requests) { MobileBinaryHttpResponse(200, pdf.copyOf(), "application/pdf") }

        val schedule = client.publicTalkSchedulePdf(month = 12, year = 2026, months = 2)

        val request = requests.single()
        assertEquals("GET", request.method)
        assertEquals(
            "https://example.org/wp-json/clm-mobile/v1/public-talks/schedule-pdf?month=12&months=2&year=2026",
            request.url,
        )
        assertEquals("application/pdf", request.accept)
        val canonical = signingKey.signed.single().toString(Charsets.UTF_8).split('\n')
        assertEquals("/clm-mobile/v1/public-talks/schedule-pdf", canonical[2])
        assertEquals("""{"month":"12","months":"2","year":"2026"}""", canonical[3])
        // No name from the server: the plugin's own name for those months.
        assertEquals("clm-public-talks-2026-12-to-2027-01.pdf", schedule.fileName)
        assertArrayEquals(pdf, schedule.bytes)
        assertFalse(schedule.toString().contains("%PDF"))
    }

    @Test
    fun `talk schedule keeps the server's name and ignores any other`() = runBlocking {
        val client = client(CapturingSigningKey(), mutableListOf()) {
            MobileBinaryHttpResponse(200, pdf.copyOf(), "application/pdf", contentDisposition = "attachment; filename=\"clm-public-talks-2026-12.pdf\"")
        }
        assertEquals("clm-public-talks-2026-12.pdf", client.publicTalkSchedulePdf(12, 2026, 1).fileName)

        val fallback = publicTalkScheduleFileName(2026, 11, 3)
        assertEquals("clm-public-talks-2026-11-to-2027-01.pdf", fallback)
        assertEquals("clm-public-talks-2026-11.pdf", publicTalkScheduleFileName(2026, 11, 1))
        listOf(
            "attachment; filename=\"../clm-public-talks-2026-12.pdf\"",
            "attachment; filename=\"clm-public-talks-2026-12-to-.pdf\"",
            "attachment; filename=\"clm-public-talks-2026-12.pdf.exe\"",
            "attachment; filename=\"clm-public-talks-26-12.pdf\"",
            "attachment; filename=\"CLM-public-talks-2026-12.pdf\"",
        ).forEach { header ->
            assertEquals(header, fallback, reportFileNameFromDisposition(header, fallback))
        }
        assertEquals(
            "clm-public-talks-2026-11-to-2027-01.pdf",
            reportFileNameFromDisposition("attachment; filename=\"clm-public-talks-2026-11-to-2027-01.pdf\"", "x.pdf"),
        )
    }

    @Test
    fun `invalid talk schedule months are refused before any request`() = runBlocking {
        var sent = 0
        val client = client(CapturingSigningKey(), mutableListOf()) {
            sent += 1
            MobileBinaryHttpResponse(200, pdf.copyOf(), "application/pdf")
        }
        listOf(Triple(0, 2026, 1), Triple(13, 2026, 1), Triple(12, 1999, 1), Triple(12, 2026, 0), Triple(12, 2026, 4), Triple(12, 2026, 6))
            .forEach { (month, year, months) ->
                assertThrows(IllegalArgumentException::class.java) {
                    runBlocking { client.publicTalkSchedulePdf(month, year, months) }
                }
            }
        assertEquals(0, sent)
    }

    @Test
    fun `a talk schedule that is not a PDF is refused and wiped`() = runBlocking {
        val response = MobileBinaryHttpResponse(200, "<html>a login page, not a pdf</html>".toByteArray(), "text/html")
        val client = client(CapturingSigningKey(), mutableListOf()) { response }

        val failure = assertThrows(ApiException::class.java) { runBlocking { client.publicTalkSchedulePdf(12, 2026, 1) } }

        assertEquals("local_invalid_report_pdf", failure.code)
        assertTrue(response.body.all { it == 0.toByte() })
    }

    @Test
    fun `a plugin without the talk schedule reports a missing route`() = runBlocking {
        val body = """{"code":"rest_no_route","message":"No route was found matching the URL and request method."}""".toByteArray()
        val client = client(CapturingSigningKey(), mutableListOf()) { MobileBinaryHttpResponse(404, body, "application/json") }

        val failure = assertThrows(ApiException::class.java) { runBlocking { client.publicTalkSchedulePdf(12, 2026, 1) } }

        assertEquals("rest_no_route", failure.code)
    }

    @Test
    fun `a talk schedule is staged like a report and replaces it`() {
        val cache = Files.createTempDirectory("clm-cache").toFile()
        try {
            val report = SharedReportFiles.stage(cache, FieldServiceReportPdf("clm-field-service-2026-09-group-3.pdf", pdf.copyOf()))
            val schedule = SharedReportFiles.stage(cache, PublicTalkSchedulePdf("clm-public-talks-2026-12-to-2027-02.pdf", pdf.copyOf()))

            assertFalse(report.exists())
            assertEquals(listOf(schedule.name), SharedReportFiles.directory(cache).list()!!.toList())
            assertThrows(IllegalArgumentException::class.java) {
                SharedReportFiles.stage(cache, PublicTalkSchedulePdf("clm-public-talks-2026-12/../x.pdf", pdf.copyOf()))
            }
        } finally {
            cache.deleteRecursively()
        }
    }

    // ---- the field service meetings schedule PDF (plugin 0.1.219) ------------------

    private val meetingsFixture = JSONObject(
        Files.readString(MeetingsContractHarness.findRepositoryFile("contracts/fixtures/mobile-field-service-meetings-v1.json")),
    )

    @Test
    fun `meetings schedule request is one signed GET on the fixture's route with its three keys`() = runBlocking {
        val route = meetingsFixture.getJSONObject("routes").getJSONObject("schedulePdf")
        val example = meetingsFixture.getJSONObject("schedulePdf")
        val query = example.getJSONObject("query")
        val requests = mutableListOf<MobileHttpRequest>()
        val signingKey = CapturingSigningKey()
        val client = client(signingKey, requests) { MobileBinaryHttpResponse(200, pdf.copyOf(), "application/pdf") }

        val schedule = client.fieldServiceMeetingsSchedulePdf(
            month = query.getString("month").toInt(),
            year = query.getString("year").toInt(),
            months = query.getString("months").toInt(),
        )

        val request = requests.single()
        assertEquals(route.getString("method"), request.method)
        assertEquals("https://example.org/wp-json${route.getString("path")}?month=1&months=3&year=2027", request.url)
        assertEquals("application/pdf", request.accept)
        // Exactly the route's query keys, each as the fixture's example has it.
        val sent = request.url.substringAfter("?").split("&").associate { it.substringBefore("=") to it.substringAfter("=") }
        val keys = route.getJSONArray("queryKeys").let { list -> List(list.length()) { list.getString(it) } }
        assertEquals(keys.sorted(), sent.keys.toList())
        assertEquals(query.keys().asSequence().associateWith(query::getString), sent)
        val canonical = signingKey.signed.single().toString(Charsets.UTF_8).split('\n')
        assertEquals(route.getString("path"), canonical[2])
        assertEquals("""{"month":"1","months":"3","year":"2027"}""", canonical[3])
        // The existing scope that reads the meetings: none was added.
        assertEquals("field-service:read", route.getString("scope"))
        assertTrue(route.getString("scope") in session().scopes)
        // No name from the server: the plugin's own name for those months.
        assertEquals(example.getString("fileName"), schedule.fileName)
        assertArrayEquals(pdf, schedule.bytes)
        assertFalse(schedule.toString().contains("%PDF"))
    }

    @Test
    fun `meetings schedule keeps the server's name when it is one the plugin sends`() = runBlocking {
        val example = meetingsFixture.getJSONObject("schedulePdf")
        val pattern = Regex(example.getString("fileNamePattern"))
        val oneMonth = example.getString("fileNameOneMonth")
        val several = example.getString("fileName")
        val client = client(CapturingSigningKey(), mutableListOf()) {
            MobileBinaryHttpResponse(200, pdf.copyOf(), "application/pdf", contentDisposition = "attachment; filename=\"$oneMonth\"")
        }
        // Asked for three months; the server's own name wins.
        assertEquals(oneMonth, client.fieldServiceMeetingsSchedulePdf(1, 2027, 3).fileName)

        // The allow-list is the fixture's pattern, and both of its names pass.
        assertEquals(pattern.pattern, FIELD_SERVICE_MEETINGS_SCHEDULE_FILE_NAME.pattern)
        assertTrue(isReportFileName(oneMonth))
        assertTrue(isReportFileName(several))
        assertEquals("clm-field-service-meetings-2027-01.pdf", oneMonth)
        assertEquals("clm-field-service-meetings-2027-01-to-2027-03.pdf", several)
        // The name the app makes up when the server gives none is one of them too.
        assertEquals(oneMonth, fieldServiceMeetingsScheduleFileName(2027, 1, 1))
        assertEquals(several, fieldServiceMeetingsScheduleFileName(2027, 1, 3))
        assertEquals("clm-field-service-meetings-2026-12-to-2027-01.pdf", fieldServiceMeetingsScheduleFileName(2026, 12, 2))
        listOf(1, 2, 3).forEach { months ->
            assertTrue(pattern.matches(fieldServiceMeetingsScheduleFileName(2026, 11, months)))
            assertTrue(isReportFileName(fieldServiceMeetingsScheduleFileName(2026, 11, months)))
        }
        // It never passes for the group report's names, nor the other way round.
        assertFalse(pattern.matches("clm-field-service-2027-01-group-3.pdf"))
        assertFalse(pattern.matches("clm-field-service-2027-01.pdf"))
        val fallback = fieldServiceMeetingsScheduleFileName(2027, 1, 1)
        listOf(
            "attachment; filename=\"../clm-field-service-meetings-2027-01.pdf\"",
            "attachment; filename=\"clm-field-service-meetings-2027-01-to-.pdf\"",
            "attachment; filename=\"clm-field-service-meetings-2027-01.pdf.exe\"",
            "attachment; filename=\"clm-field-service-meetings-27-01.pdf\"",
            "attachment; filename=\"CLM-field-service-meetings-2027-01.pdf\"",
            "attachment; filename=\"clm-field-service-meetings-2027-01-to-2027-03-to-2027-05.pdf\"",
        ).forEach { header ->
            assertEquals(header, fallback, reportFileNameFromDisposition(header, fallback))
        }
    }

    @Test
    fun `invalid meetings schedule months are refused before any request`() = runBlocking {
        var sent = 0
        val client = client(CapturingSigningKey(), mutableListOf()) {
            sent += 1
            MobileBinaryHttpResponse(200, pdf.copyOf(), "application/pdf")
        }
        listOf(Triple(0, 2027, 1), Triple(13, 2027, 1), Triple(1, 1999, 1), Triple(1, 2201, 1), Triple(1, 2027, 0), Triple(1, 2027, 4))
            .forEach { (month, year, months) ->
                assertThrows(IllegalArgumentException::class.java) {
                    runBlocking { client.fieldServiceMeetingsSchedulePdf(month, year, months) }
                }
            }
        assertEquals(0, sent)
        // The lengths offered are the fixture's.
        assertEquals(listOf(1, 2, 3), meetingsFixture.getJSONObject("schedulePdf").getJSONArray("monthCounts").let { list -> List(list.length()) { list.getInt(it) } })
    }

    @Test
    fun `a plugin without the meetings schedule reports a missing route, and a refusal keeps its code`() = runBlocking {
        val missing = """{"code":"rest_no_route","message":"No route was found matching the URL and request method."}""".toByteArray()
        val older = client(CapturingSigningKey(), mutableListOf()) { MobileBinaryHttpResponse(404, missing, "application/json") }
        assertEquals("rest_no_route", assertThrows(ApiException::class.java) { runBlocking { older.fieldServiceMeetingsSchedulePdf(1, 2027, 1) } }.code)

        val past = meetingsFixture.getJSONObject("schedulePdf").getJSONObject("pastPeriod")
        val sentence = "That period is already past. Choose this month or a later one."
        val body = JSONObject().put("code", "clm_" + past.getString("code")).put("message", sentence).toString().toByteArray()
        val refused = client(CapturingSigningKey(), mutableListOf()) { MobileBinaryHttpResponse(past.getInt("status"), body, "application/json") }
        val failure = assertThrows(ApiException::class.java) { runBlocking { refused.fieldServiceMeetingsSchedulePdf(12, 2026, 1) } }
        assertEquals(400, failure.status)
        assertEquals(sentence, failure.message)
    }

    @Test
    fun `a meetings schedule is staged like a report and replaces it`() {
        val cache = Files.createTempDirectory("clm-cache").toFile()
        try {
            val report = SharedReportFiles.stage(cache, FieldServiceReportPdf("clm-field-service-2026-09-group-3.pdf", pdf.copyOf()))
            val schedule = SharedReportFiles.stage(cache, FieldServiceMeetingsSchedulePdf("clm-field-service-meetings-2027-01-to-2027-03.pdf", pdf.copyOf()))

            assertFalse(report.exists())
            assertEquals(listOf(schedule.name), SharedReportFiles.directory(cache).list()!!.toList())
            assertThrows(IllegalArgumentException::class.java) {
                SharedReportFiles.stage(cache, FieldServiceMeetingsSchedulePdf("clm-field-service-meetings-2027-01/../x.pdf", pdf.copyOf()))
            }
        } finally {
            cache.deleteRecursively()
        }
    }

    // ---- harness ---------------------------------------------------------------

    private fun client(
        signingKey: MobileSigningKey,
        requests: MutableList<MobileHttpRequest>,
        response: suspend (MobileHttpRequest) -> MobileBinaryHttpResponse,
    ): MobileApiClient = MobileApiClient(
        sessionStore = FakeSessionStore(session()),
        keyManager = signingKey,
        transport = { error("JSON transport must not receive a report PDF") },
        binaryTransport = { request ->
            requests += request
            response(request)
        },
    )

    private fun session() = MobileSession(
        server = "https://example.org/wp-json/clm-mobile/v1",
        deviceId = "device-1",
        mode = DeviceMode.ADMIN,
        scopes = listOf("field-service:read"),
        accessToken = "access-token",
        accessExpiresAt = "2030-01-01 00:15:00",
        refreshToken = "refresh-token",
        refreshExpiresAt = "2030-01-31 00:00:00",
    )

    private class FakeSessionStore(private var session: MobileSession?) : MobileSessionStore {
        private var ownerEpoch: Long = if (session == null) 0L else 1L
        private var recoveryReason: MobileRecoveryReason? = null

        override fun save(session: MobileSession) {
            ownerEpoch += 1L
            this.session = session
            recoveryReason = null
        }

        override fun load(): MobileSession? = session

        override fun loadWithOwnership(): MobileSessionOwnership? =
            session?.let { MobileSessionOwnership(it, ownerEpoch) }

        override fun replaceIfOwned(
            ownership: MobileSessionOwnership,
            session: MobileSession,
        ): Boolean {
            if (ownership.epoch != ownerEpoch || ownership.session != this.session) return false
            this.session = session
            return true
        }

        override fun clear(deleteKey: Boolean) {
            ownerEpoch += 1L
            session = null
        }

        override fun clearIfOwned(
            ownership: MobileSessionOwnership,
            deleteKey: Boolean,
        ): OwnedSessionClearResult {
            if (ownership.epoch != ownerEpoch || session == null) {
                return OwnedSessionClearResult(ownershipMatched = false)
            }
            clear(deleteKey)
            return OwnedSessionClearResult(ownershipMatched = true)
        }

        override fun recoveryRequiredReason(): MobileRecoveryReason? = recoveryReason

        override fun markRecoveryRequired(reason: MobileRecoveryReason): Boolean {
            recoveryReason = reason
            return true
        }

        override fun clearRecoveryRequired(reason: MobileRecoveryReason): Boolean {
            if (recoveryReason != reason) return false
            recoveryReason = null
            return true
        }

        override fun markRefreshStarted(
            ownership: MobileSessionOwnership,
        ): Boolean = ownership.epoch == ownerEpoch && ownership.session == session

        override fun cancelRefresh(
            ownership: MobileSessionOwnership,
        ): Boolean = ownership.epoch == ownerEpoch && session != null
    }

    private object FakeSigningKey : MobileSigningKey {
        override fun publicKeyBase64(mode: DeviceMode): String = "unused"

        override fun sign(bytes: ByteArray, mode: DeviceMode): ByteArray =
            ByteArray(64) { bytes.size.toByte() }

        override fun reset() = Unit
    }

    private class CapturingSigningKey : MobileSigningKey {
        val signed = mutableListOf<ByteArray>()

        override fun publicKeyBase64(mode: DeviceMode): String = "unused"

        override fun sign(bytes: ByteArray, mode: DeviceMode): ByteArray {
            signed += bytes.copyOf()
            return ByteArray(64) { bytes.size.toByte() }
        }

        override fun reset() = Unit
    }
}

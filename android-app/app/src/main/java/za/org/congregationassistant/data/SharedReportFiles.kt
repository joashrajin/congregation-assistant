package za.org.congregationassistant.data

import java.io.File
import java.io.IOException

/** Subfolder of the app's cache that the report FileProvider serves; see res/xml/report_file_paths.xml. */
internal const val SHARED_REPORTS_DIRECTORY = "shared-reports"

/** Suffix of the FileProvider authority: "<applicationId>.reportfiles". */
internal const val SHARED_REPORTS_AUTHORITY_SUFFIX = ".reportfiles"

/**
 * Stages a report PDF (field-service reports, the public talk schedule, or an S-13
 * territory record), or a notice's file, in the app's cache so another app can read it.
 *
 * The file holds names (and a report's remarks), so it is kept only as long as the
 * receiving app may need it: every earlier report file is deleted before a new
 * one is written, and again whenever the app starts. Nothing is written anywhere
 * else, and the app's backup rules already exclude all app storage.
 */
internal object SharedReportFiles {
    fun directory(cacheDir: File): File = File(cacheDir, SHARED_REPORTS_DIRECTORY)

    /**
     * Replaces any earlier report with this one and returns the file.
     *
     * @throws IllegalArgumentException when the name is not a report file name built by
     *   [isReportFileName] or [isNoticeFileName] (so a name can never reach outside the folder).
     * @throws IOException when the file cannot be written completely.
     */
    @Synchronized
    fun stage(cacheDir: File, report: SharedPdfFile): File {
        val named = if (report is NoticeFileDownload) isNoticeFileName(report.fileName) else isReportFileName(report.fileName)
        require(named) { "Invalid report file name" }
        val folder = directory(cacheDir)
        purge(cacheDir)
        if (!folder.isDirectory && !folder.mkdirs()) throw IOException("Could not prepare the report folder")
        val file = File(folder, report.fileName)
        try {
            file.outputStream().use { it.write(report.bytes) }
            if (file.length() != report.bytes.size.toLong()) throw IOException("The report file was not written completely")
        } catch (error: Throwable) {
            file.delete()
            throw error
        }
        return file
    }

    /** Deletes one staged report file, if it is there; any other staged file stays. */
    @Synchronized
    fun discard(cacheDir: File, fileName: String) {
        if (!isReportFileName(fileName) && !isNoticeFileName(fileName)) return
        File(directory(cacheDir), fileName).delete()
    }

    /** Deletes every staged report file. Safe to call when there is none. */
    @Synchronized
    fun purge(cacheDir: File) {
        val folder = directory(cacheDir)
        folder.listFiles()?.forEach { it.delete() }
    }
}

# Meeting Workbook import

The authenticated schedule screen accepts Meeting Workbook EPUB files. PDF workbook import is not supported. Import requires the `clm_manage_meeting_program` capability and the same HTTPS, WordPress login, REST-cookie nonce, and no-store response controls as the rest of the overseer API.

## Two-step flow

`POST /wp-json/clm/v1/schedule/import` accepts `multipart/form-data` with exactly one `file` plus:

- `mode=preview` and `year=YYYY`; or
- `mode=commit`, `year=YYYY`, and `expectedSha256=<hash returned by preview>`.

Preview is stateless and writes no rows. Commit re-uploads and re-parses the file, verifies that its SHA-256 is identical to the preview, then rechecks duplicate file and meeting-date conflicts inside a transaction. A short site-wide database advisory lock serializes schedule commits. Any conflict or write/audit failure rolls the whole import back.

The `year` is the calendar year in which the first workbook range starts.
The import window in WordPress fills it in from the file name when that has a
year and a month, such as `mwb_E_202701.epub`, and with this year otherwise.
December-to-January rollover is handled automatically. A week that crosses
into a new year states its years in the heading, for example
"DECEMBER 28, 2026–JANUARY 3, 2027". The stored label leaves the years out
("DECEMBER 31" for a Thursday meeting), but the stated start year must match
the one worked out from `year`; otherwise the import is refused with
`workbook_year_mismatch`, and the message names the `year` to enter instead. Date ranges are
normalized to the configured midweek meeting weekday before conflict checking
and storage. The parser currently supports the official English Meeting
Workbook EPUB structure; meeting weekday configuration does not translate
source headings or add another workbook language.

## File boundary

- EPUB only; maximum 12 MB. PDF schedule export remains available, but PDF files cannot be used as workbook import sources.
- Filename extension, `finfo` MIME result, and file signature must agree.
- EPUB processing is in-memory. It validates the uncompressed `mimetype` first entry, rejects XML entities and unsafe archive paths/special entries, and bounds archive count, entry size, expanded size, compression ratio, spine length, and extracted text.
- Parsers make no network requests and EPUB XML uses `LIBXML_NONET`.
- The PHP upload temporary file is deleted immediately after parsing. It is never moved into WordPress Media, copied to a plugin directory, or retained as an attachment.
- Persistent upload provenance is limited to a generic format label, SHA-256, workbook period, actor, and timestamp. The original filename and source document are not stored.

Each week's numbered parts must be unique. A repeated number means the heading
of the following week was not recognized and its parts ran into the week
before, so the import is refused with `workbook_week_unrecognized` and a
message naming that week, and nothing is saved. Other parser failures answer
`workbook_invalid`. Both are recorded in the audit log as
`schedule.import_parse_failed`, without the file's content. Importing the same file
again does not repair weeks an earlier version saved wrongly: the file is
refused as a duplicate while its import record is kept, and existing meeting
dates are skipped, never changed. Correct such weeks in the schedule editor.

Of each student part (Bible Reading and the parts under Apply Yourself to the
Field Ministry that a student gives) the import also stores the study point, as
the workbook prints it in brackets at the end of the part's line: `th study 10`,
`lmd lesson 1 point 3`. Which brochure it is from is the workbook's own
abbreviation; nothing is looked up or guessed. A reference inside the text
belongs to the topic and is not taken, and a part without a reference at the end
has no study point. The student sees it with the assignment in the Android app
and the web app; the schedule, the S-89 slip and notifications do not have it.

Weeks imported before schema 1.0.87 have no study point, and importing the
workbook again does not add one: existing meeting dates are kept as they are.
Type it in on the schedule board, under "Edit part details". A saved version
holds the assignments only, so restoring one leaves the study points as they
are.

Preview returns normalized weeks, parts, placeholder counts, conflicts, and `canCommit`. Placeholder parts are safe fallbacks from incomplete source text and should be reviewed after import.

The SHA-256 binding prevents a different source from being committed after review; it is not a secret or a signature. Operational backups must protect the custom tables like the rest of the plugin data and must not include temporary uploads.
